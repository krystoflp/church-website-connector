"""Run trusted connector test steps in a fresh WordPress installation on PHP CLI."""
import hashlib
from io import BytesIO
import json
import os
from pathlib import Path
import re
import subprocess
import sys
import tempfile
from urllib.request import urlopen
from zipfile import ZipFile

from .mariadb_fixture import database


def language_digest(version):
    reviewed = {'7.2': '1e9c6f1d024589d427449a90c43ba25270bdb28592d70aaa2cc68a38aea6c1e0'}
    if version not in reviewed:
        raise ValueError(f'Review the English (UK) catalogue for WordPress {version} before testing')
    return reviewed[version]


def uk_catalogue(version):
    """Fail closed when core or its UK catalogue changes."""
    expected = language_digest(version)
    with urlopen(f'https://downloads.wordpress.org/translation/core/{version}/en_GB.zip', timeout=30) as response:
        with ZipFile(BytesIO(response.read())) as archive:
            catalogue = archive.read('en_GB.mo')
    if hashlib.sha256(catalogue).hexdigest() != expected:
        raise ValueError('Review the updated UK language catalogue')
    return catalogue


def distributions(folder, version):
    core = folder / 'core.zip'
    with urlopen(f'https://wordpress.org/wordpress-{version}.zip', timeout=90) as response:
        core.write_bytes(response.read())
    return core


CONFIG = """<?php
if (PHP_SAPI === 'cli') {
$_SERVER['HTTP_HOST'] = $_SERVER['SERVER_NAME'] = 'connector.example';
$_SERVER['SERVER_PROTOCOL'] = 'HTTP/1.1';
$_SERVER['REQUEST_URI'] = '/';
$_SERVER['REQUEST_METHOD'] = 'GET';
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
}
$_SERVER['HTTPS'] = 'on';
define('DB_NAME', 'cwc_test');
define('DB_USER', 'root');
define('DB_PASSWORD', '');
define('DB_HOST', 'localhost:' . dirname(__DIR__) . '/mysql.sock');
define('DB_CHARSET', 'utf8mb4');
define('DB_COLLATE', '');
define('WP_DEBUG', true);
define('WP_DEBUG_DISPLAY', true);
define('WP_DISABLE_FATAL_ERROR_HANDLER', true);
define('DISABLE_WP_CRON', true);
define('WP_HTTP_BLOCK_EXTERNAL', true);
define('FS_METHOD', 'direct');
$table_prefix = 'wp_';
require __DIR__ . '/wp-settings.php';
"""

INSTALL = """<?php
define('WP_INSTALLING', true);
require 'wordpress/wp-load.php';
require_once ABSPATH . 'wp-admin/includes/upgrade.php';
add_filter('pre_wp_mail', '__return_true');
if ($wpdb->get_var('SELECT VERSION()') !== getenv('CWC_DB_VERSION')) throw new Exception('Wrong MariaDB version');
wp_install('Fixture', 'admin', 'admin@example.com', false, '', wp_generate_password());
if ($wp_version !== getenv('CWC_TEST_WORDPRESS')) throw new Exception('Wrong WordPress version');
"""

START = "<?php require '/wordpress/wp-load.php'; wp_set_current_user(1);"


def run_native(blueprint, folder, core, mounts, check_output, after_steps=None):
    """Only the bundled, local subset of steps used by the connector is supported."""
    expected = os.environ['CWC_PHP_PATCH']
    actual = subprocess.check_output(['php', '-r', 'echo PHP_VERSION;'], text=True)
    if actual != expected:
        raise ValueError(f'Native PHP must be {expected}')
    version = blueprint['preferredVersions']['wp']
    catalogue = uk_catalogue(version)
    with tempfile.TemporaryDirectory(prefix='cwc-wp-', dir='/tmp') as directory, database(Path(directory).resolve()) as info:
        root = Path(directory).resolve()
        wp = root / 'wordpress'
        content = wp / 'wp-content'
        with ZipFile(core) as archive:
            archive.extractall(root)
        (wp / 'wp-config.php').write_text(CONFIG)
        (content / 'mu-plugins').mkdir(exist_ok=True)
        (content / 'languages').mkdir(exist_ok=True)
        (content / 'languages/en_GB.mo').write_bytes(catalogue)
        paths = {**mounts, '/wordpress': wp, '/tmp/cache-fixture': root / 'cache-fixture'}
        pattern = re.compile(r"""(?<=['"])(""" + '|'.join(map(re.escape, paths)) + r""")(?=/|['"])""")
        env = dict(os.environ, TMPDIR=str(root), CWC_TEST_WORDPRESS=blueprint['preferredVersions']['wp'])

        def execute(code):
            script = root / 'step.php'
            script.write_text(pattern.sub(lambda m: str(paths[m[1]]), code))
            result = subprocess.run(['php', '-d', 'upload_max_filesize=64M', '-d', 'post_max_size=80M',
                                     '-d', 'memory_limit=512M', '-d', 'display_errors=1', '-d', 'log_errors=0',
                                     '-d', 'error_reporting=-1', script], cwd=root, env=env, text=True,
                                    stdout=subprocess.PIPE, stderr=subprocess.STDOUT, timeout=180)
            if result.returncode:
                raise RuntimeError(result.stdout[-3000:])
            check_output(code, result.stdout)

        info.update(php=actual, expected_php=expected)
        env['CWC_DB_VERSION'] = info['mariadb']
        execute(INSTALL + "update_option('WPLANG', 'en_GB');")
        execute(START + """
if (get_locale() !== 'en_GB' || get_option('WPLANG') !== 'en_GB' ||
    !in_array('en_GB', get_available_languages(), true)) throw new Exception('UK site language');
""")
        info.update(site_language='en_GB', catalogue_sha256=language_digest(version))
        print(json.dumps(info), file=sys.stderr, flush=True)
        if '/reports' in mounts:
            (mounts['/reports'] / 'runtime.json').write_text(json.dumps(info))
        for step in blueprint['steps']:
            action = step['step']
            if action == 'runPHP':
                execute(step['code'])
            elif action == 'setSiteOptions':
                options = json.dumps(step['options']).replace("'", "\\'")
                execute(START + f"foreach(json_decode('{options}', true) as $k=>$v) update_option($k,$v);")
            elif action == 'writeFile':
                path = Path(step['path'])
                if str(path.parent) != '/wordpress/wp-content/mu-plugins':
                    raise ValueError('Unexpected fixture path')
                (content / 'mu-plugins' / path.name).write_text(step['data'])
            elif action in ('installPlugin', 'installTheme'):
                theme = action == 'installTheme'
                package = step['themeData' if theme else 'pluginData']
                if package['resource'] != 'bundled' or not step['options']['activate']:
                    raise ValueError('Expected an active bundled fixture')
                with ZipFile(folder / package['path']) as archive:
                    slug = archive.namelist()[0].split('/')[0]
                    if not re.fullmatch('[a-zA-Z0-9_-]+', slug):
                        raise ValueError('Invalid package directory')
                    archive.extractall(content / ('themes' if theme else 'plugins'))
                if theme:
                    execute(START + f"switch_theme('{slug}');")
                else:
                    execute(START + """
                        require_once ABSPATH . 'wp-admin/includes/plugin.php';
                        $plugins = get_plugins('/%s');
                        if (count($plugins) !== 1) throw new Exception('Expected one plugin');
                        $result = activate_plugin('%s/' . array_key_first($plugins));
                        if (is_wp_error($result)) throw new Exception($result->get_error_message());
                    """ % (slug, slug))
            else:
                raise ValueError('Unsupported step: ' + action)
        if after_steps:
            after_steps(root, info)
        return info
