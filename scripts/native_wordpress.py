"""Run trusted connector test steps in a fresh WordPress installation on PHP CLI."""
import hashlib
import json
import os
from pathlib import Path
import re
import subprocess
import tempfile
from urllib.request import urlopen
from zipfile import ZipFile

SQLITE_SHA256 = '931fb6767b8296e69eb6e681725f4b194cc7faabb9b0976150553d14277bf798'


def distributions(folder, version):
    core = folder / 'core.zip'
    sqlite = folder / 'sqlite.zip'
    for destination, url in (
        (core, f'https://wordpress.org/wordpress-{version}.zip'),
        (sqlite, 'https://downloads.wordpress.org/plugin/sqlite-database-integration.3.2.1.zip'),
    ):
        with urlopen(url, timeout=90) as response:
            destination.write_bytes(response.read())
    return core, sqlite


CONFIG = """<?php
$_SERVER['HTTP_HOST'] = $_SERVER['SERVER_NAME'] = 'connector.example';
$_SERVER['SERVER_PROTOCOL'] = 'HTTP/1.1';
$_SERVER['REQUEST_URI'] = '/';
$_SERVER['REQUEST_METHOD'] = 'GET';
$_SERVER['HTTPS'] = 'on';
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
define('DB_NAME', 'fixture');
define('DB_USER', 'fixture');
define('DB_PASSWORD', '');
define('DB_HOST', 'localhost');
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
wp_install('Fixture', 'admin', 'admin@example.com', false, '', wp_generate_password());
if ($wp_version !== getenv('CWC_TEST_WORDPRESS')) throw new Exception('Wrong WordPress version');
"""

START = "<?php require '/wordpress/wp-load.php'; wp_set_current_user(1);"


def run_native(blueprint, folder, core, sqlite, mounts, check_output):
    """Only the bundled, local subset of steps used by the connector is supported."""
    expected = os.environ['CWC_PHP_PATCH']
    if subprocess.check_output(['php', '-r', 'echo PHP_VERSION;'], text=True) != expected:
        raise ValueError(f'Native PHP must be {expected}')
    if hashlib.sha256(sqlite.read_bytes()).hexdigest() != SQLITE_SHA256:
        raise ValueError('Unexpected SQLite package')
    with tempfile.TemporaryDirectory(prefix='connector-native-') as directory:
        root = Path(directory).resolve()
        wp = root / 'wordpress'
        content = wp / 'wp-content'
        with ZipFile(core) as archive:
            archive.extractall(root)
        with ZipFile(sqlite) as archive:
            archive.extractall(root)
        driver = root / 'sqlite-database-integration'
        dropin = (driver / 'db.copy').read_text()
        (content / 'db.php').write_text(dropin.replace('{SQLITE_IMPLEMENTATION_FOLDER_PATH}', str(driver)))
        (wp / 'wp-config.php').write_text(CONFIG)
        (content / 'mu-plugins').mkdir(exist_ok=True)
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

        execute(INSTALL)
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
