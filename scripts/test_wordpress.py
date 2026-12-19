#!/usr/bin/env python3
"""Install the release ZIP and exercise the native WordPress updater using native PHP or supplementary Playground."""
import argparse
import hashlib
import json
import os
import re
import shutil
import subprocess
import sys
import tempfile
from pathlib import Path
from urllib.request import urlopen
from zipfile import ZipFile

ROOT = Path(__file__).resolve().parents[1]
SLUG = 'church-website-connector'


def latest_php():
    """Resolve only the stable 8.5 branch, even after later branches ship."""
    with urlopen('https://www.php.net/releases/index.php?json&version=8.5', timeout=30) as response:
        version = json.load(response)['version']
    if not re.fullmatch(r'8\.5\.\d+', version):
        raise ValueError('Unexpected PHP release from php.net')
    return version


def check_php(version):
    # Release runs set this once for all private test processes.
    expected = os.environ.get('CWC_PHP_PATCH')
    if not re.fullmatch(r'8\.5\.\d+', version) or (expected and version != expected):
        raise ValueError(f"Expected PHP {expected or '8.5.x'}, got {version}")


def check_diagnostics(output):
    """Catch plain PHP CLI messages and HTML-formatted Playground diagnostics."""
    diagnostic = re.search(r'(?:PHP )?(?:<b>)?(?:Deprecated|Notice|Warning|Fatal error|Parse error)(?:</b>)?:[^\n]*', output)
    if diagnostic:
        raise RuntimeError(diagnostic[0][:500])


def latest_wordpress():
    with urlopen('https://api.wordpress.org/core/version-check/1.7/', timeout=30) as response:
        offers = json.load(response)['offers']
    return next(offer['current'] for offer in offers if offer.get('response') in ('upgrade', 'latest')
                and re.fullmatch(r'[0-9]+\.[0-9]+(?:\.[0-9]+)?', offer.get('current', '')))


def future_zip(archive, target, version, future_version):
    with ZipFile(archive) as current, ZipFile(target, 'w') as future:
        for name in current.namelist():
            data = current.read(name)
            if name.endswith('/church-website-connector.php'):
                data = data.replace(f'Version: {version}'.encode(), f'Version: {future_version}'.encode())
                pattern = rb"(const VERSION\s*=\s*')" + re.escape(version.encode()) + rb"(')"
                data, changed = re.subn(pattern, lambda m: m[1] + future_version.encode() + m[2], data)
                if changed != 1:
                    raise ValueError('Could not prepare the future version fixture')
            elif name.endswith('/readme.txt'):
                data = data.replace(f'Stable tag: {version}'.encode(), f'Stable tag: {future_version}'.encode())
            future.writestr(name, data)


def revision_steps(tests):
    """Load each fixed limit before WordPress sets its own default."""
    saves = (tests / 'revision-limits.php').read_text()
    steps = [{'step': 'runPHP', 'code': saves.replace('__FIXED_LIMIT__', limit)}
             for limit in ('false', '0', '10')]
    steps.append({'step': 'runPHP', 'code': (tests / 'revision-retention.php').read_text()})
    return steps


def revision_report(reports):
    cleanup = json.loads((reports / 'revision-retention.json').read_text())
    saves = {limit: json.loads((reports / f'revision-limit-{limit}.json').read_text())
             for limit in ('false', '0', '10')}
    if cleanup['checks'] != len(cleanup['cases']) or cleanup['checks'] < 35 or any(len(cases) < 14 for cases in saves.values()):
        raise RuntimeError('Incomplete revision retention tests')
    return {'cleanup': cleanup, 'saves': saves}


def upgrade_steps(tests, version, future):
    code = (tests / 'updates-integration.php').read_text().replace('__CURRENT_VERSION__', version).replace('__FUTURE_VERSION__', future)
    return [{'step': 'runPHP', 'code': code.replace('__UPGRADE_PHASE__', phase)}
            for phase in ('reject_header', 'mcp_checks', 'install', 'read_back')]


def check_native_output(code, output, expected=()):
    # WordPress emits a core notice for deliberately executing a denied ability.
    # Require the exact message and count for those negative tests only.
    if 'function maintenance_check(' in code:
        expected = ['An administrator must read connection status.'] * 2
    elif "$phase = 'mcp_checks';" in code:
        expected = ['This action requires an administrator with permission to update plugins on the verified website.'] * 10
    pattern = re.compile(r'^Notice: Function WP_Ability::execute was called <strong>incorrectly</strong>\. '
                         r'(.*?) Please see <a href="https://developer\.wordpress\.org/advanced-administration/debug/debug-wordpress/">'
                         r'Debugging in WordPress</a> for more information\. \(This message was added in version 6\.9\.0\.\) '
                         r'in [^\n]+/wp-includes/functions\.php on line \d+$', re.M)
    if pattern.findall(output) != list(expected):
        raise RuntimeError('Unexpected ability diagnostics: ' + output[-1800:])
    check_diagnostics(pattern.sub('', output))


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--php-version', choices=['8.5'], default='8.5')
    parser.add_argument('--cli', help='Run supplementary Playground checks instead of the native release check')
    parser.add_argument('--editor-chrome', help='Check saved PDF blocks in this Chrome or Chromium executable')
    args = parser.parse_args()
    wp = latest_wordpress()
    os.environ['CWC_PHP_PATCH'] = latest_php()
    header = (ROOT / (SLUG + '.php')).read_text()
    version = re.search(r"const VERSION\s*=\s*'(\d+\.\d+\.\d+)';", header)[1]
    prefix, patch = version.rsplit('.', 1)
    future = f'{prefix}.{int(patch) + 1}'
    stem = f'{SLUG}-{version}'
    archive = ROOT / 'dist' / (stem + '.zip')
    metadata = json.loads((ROOT / 'dist' / (stem + '.json')).read_text())
    digest = hashlib.sha256(archive.read_bytes()).hexdigest()
    if metadata['sha256'] != digest or metadata['version'] != version:
        raise ValueError('Release ZIP and metadata differ')
    with tempfile.TemporaryDirectory(prefix='connector-release-check-') as directory:
        tmp = Path(directory).resolve()
        reports, updates = tmp / 'reports', tmp / 'updates'
        reports.mkdir()
        updates.mkdir()
        shutil.copyfile(archive, tmp / archive.name)
        future_zip(archive, updates / 'future.zip', version, future)
        tests = ROOT / 'tests'
        template = (tests / 'wordpress-blueprint.json').read_text()
        blueprint = json.loads(template.replace('__CONNECTOR_VERSION__', version)
                               .replace('__CONNECTOR_ZIP_SHA256__', digest))
        blueprint['preferredVersions'] = {'wp': wp, 'php': args.php_version}
        blueprint['steps'][2:2] = revision_steps(tests)
        for name in ['page-cache-integration.php', 'styled-overlay.php', 'publication-guards.php', 'pdf-editor-integration.php', 'metadata-guards.php', 'discussion.php', 'settings-safety.php', 'used-css-grants.php', 'maintenance-integration.php']:
            code = (tests / name).read_text().replace('__CURRENT_VERSION__', version).replace('__FUTURE_VERSION__', future)
            if name == 'used-css-grants.php':
                code = code.replace('<?php', "<?php define('CWC_TEST_USED_CSS_GRANTS', true);", 1)
            blueprint['steps'].insert(-1, {'step': 'runPHP', 'code': code})
        # The REST tests remove the fixture's settings. Establish the administrator's
        # site binding before the next request initialises its abilities registry.
        blueprint['steps'].append({'step': 'runPHP', 'code': r"""<?php
require '/wordpress/wp-load.php';
wp_set_current_user( 1 );
$flags = array_merge( ChurchWebsiteConnector\settings(), array( 'enabled' => true, 'generatepress_bridge' => true ) );
if ( true !== ChurchWebsiteConnector\configure( $flags ) ) {
    throw new RuntimeException( 'Could not bind the site for the Connector update checks.' );
}
"""})
        blueprint['steps'].extend(upgrade_steps(tests, version, future))
        path = tmp / 'blueprint.json'
        path.write_text(json.dumps(blueprint))
        if args.cli:
            core = Path.home() / '.wordpress-playground' / f'{wp}.zip'
            result = subprocess.run([args.cli, 'run-blueprint', '--wp=' + wp, '--php=' + args.php_version,
                            '--site-url=https://connector.example', '--define-bool', 'WP_DEBUG', 'true',
                            '--define-bool', 'WP_DEBUG_DISPLAY', 'true', '--define-bool', 'WP_DISABLE_FATAL_ERROR_HANDLER', 'true',
                            '--mount=' + str(reports) + ':/reports', '--mount=' + str(updates) + ':/update-fixtures',
                            '--blueprint=' + str(path), '--blueprint-may-read-adjacent-files'], capture_output=True, text=True, timeout=300)
            check_diagnostics(result.stdout + result.stderr)
            if result.returncode:
                raise RuntimeError((result.stdout + result.stderr)[-5000:])
        else:
            from native_wordpress import distributions, run_native
            core, sqlite = distributions(tmp, wp)
            run_native(blueprint, tmp, core, sqlite, {'/reports': reports, '/update-fixtures': updates},
                       check_native_output)
        if args.editor_chrome:
            subprocess.run([sys.executable, str(tests / 'validate-file-editor.py'),
                            str(core),
                            str(reports / 'pdf-editor-cases.json'), '--chrome', args.editor_chrome], check=True)
        def report(name):
            return json.loads((reports / (name + '.json')).read_text())
        revision_report(reports)
        install, status, admin, updater, rest = map(report, ['installation', 'status', 'maintenance', 'github-updates', 'rest-tools'])
        def version_parts(value):
            parts = value.split('.')
            return parts if len(parts) == 3 else parts + ['0']
        if version_parts(install['wordpress']) != version_parts(wp):
            raise ValueError(f"Requested WordPress {wp}, booted {install['wordpress']}")
        if args.cli:
            print(f"Supplementary Playground PHP {install['php']}, required native PHP {os.environ['CWC_PHP_PATCH']}")
            if not re.fullmatch(r'8\.5\.\d+', install['php']):
                raise ValueError('Playground must use PHP 8.5')
        else:
            check_php(install['php'])
        with ZipFile(updates / 'future.zip') as future_archive:
            if updater['installed_files_verified'] != len(future_archive.namelist()):
                raise ValueError('Incomplete update archive comparison')
        if not (install['minimum_php_header'] == metadata['requires_php'] == '8.5' and install['admin_html_rendered'] and install['zip_sha256'] == digest
                and install['minimum_wp_header'] == metadata['requires'] == '7.2' and install['older_wordpress_rejected']
                and report('discussion')['checks'] and status['anonymous_status_denied'] and admin['read_only_views'] and admin['admin_permissions']
                and updater['native_upgrade_completed'] and updater['tampered_package_rejected'] and updater['verified_after_shutdown']
                and updater['settings_and_grants_preserved'] and rest['permissions_preserved'] and report('styled-overlay')['published']):
            raise RuntimeError('Required native checks did not pass')
        metadata_guards = report('metadata-guards')
        if not metadata_guards['checks'] or metadata_guards['checks'] != len(metadata_guards['cases']):
            raise RuntimeError('Metadata, schedule and audit regressions are incomplete')
        settings = report('settings-safety')
        if not settings['checks'] or settings['checks'] != len(settings['cases']):
            raise RuntimeError('Settings and timezone regression results are incomplete')
        update_tools = report('connector-update-tools')
        if update_tools['checks'] < 17:
            raise RuntimeError('Administrator update tool checks are incomplete')
        cache = report('page-cache')
        if not (cache['checks'] == len(cache['assertions']) > 0 and cache['php'] == install['php']
                and cache['wordpress'] == install['wordpress']):
            raise RuntimeError('Single-page cache regression results are incomplete')
        grants = report('used-css-grants')
        if not grants['checks'] or grants['checks'] != len(grants['cases']):
            raise RuntimeError('Used CSS capability regression checks are incomplete')
        print(f"Passed on WordPress {install['wordpress']} and PHP {install['php']}. "
              f"{cache['checks']} single-page cache, {grants['checks']} Used CSS grant, {settings['checks']} settings and timezone, {admin['checks']} maintenance, {updater['checks']} updater, {rest['checks']} REST checks. ZIP SHA-256 {digest}")


if __name__ == '__main__':
    main()
