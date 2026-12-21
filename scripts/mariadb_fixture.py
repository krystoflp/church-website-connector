"""Disposable MariaDB for trusted local and CI WordPress tests."""
from contextlib import contextmanager
import json
import os
from pathlib import Path
import re
import shutil
import subprocess
import time
from urllib.request import urlopen

API = 'https://downloads.mariadb.org/rest-api/mariadb/'


def release_data(path):
    with urlopen(API + path, timeout=30) as response:
        return json.load(response)


def latest_release():
    branches = release_data('')['major_releases']
    if not any(b['release_id'] == '12.3' and b['release_status'] == 'Stable' for b in branches):
        raise ValueError('MariaDB 12.3 is not listed as stable')
    releases = release_data('12.3/')['releases']
    version = max((v for v in releases if re.fullmatch(r'12\.3\.\d+', v)),
                  key=lambda v: int(v.split('.')[-1]))
    return version, releases[version]


def install_linux(destination):
    """Install the official x86-64 distribution in the CI runner's temporary directory."""
    import hashlib
    version, release = latest_release()
    name = f'mariadb-{version}-linux-systemd-x86_64.tar.gz'
    package = next(f for f in release['files'] if f['file_name'] == name)
    destination.mkdir(mode=0o700)
    archive = destination / name
    subprocess.run(['curl', '--fail', '--location', '--proto', '=https', '--retry', '3',
                    '-o', archive, API + version + '/' + name], check=True)
    with archive.open('rb') as stream:
        if hashlib.file_digest(stream, 'sha256').hexdigest() != package['checksum']['sha256sum']:
            raise ValueError('Unexpected MariaDB archive digest')
    subprocess.run(['tar', '-xzf', archive, '--strip-components=1', '-C', destination], check=True)
    archive.unlink()


@contextmanager
def database(root, base=None):
    expected, _ = latest_release()
    base = base or os.environ.get('CWC_MARIADB_BASE')
    if not base:
        server = shutil.which('mariadbd')
        if not server:
            raise RuntimeError('Set CWC_MARIADB_BASE to a MariaDB 12.3 installation')
        base = Path(server).resolve().parents[1]
    base = Path(base).resolve()
    binary = base / 'bin/mariadbd'
    version = subprocess.check_output([binary, '--no-defaults', '--version'], text=True)
    if not re.search(r'\b' + re.escape(expected) + r'-MariaDB\b', version):
        raise ValueError(f'Require MariaDB {expected}, found {version}')
    installer = base / 'scripts/mariadb-install-db'
    if not installer.exists():
        installer = base / 'bin/mariadb-install-db'
    socket = root / 'mysql.sock'
    data = root / 'data'
    data.mkdir(mode=0o700)
    options = ['--no-defaults', f'--basedir={base}', f'--datadir={data}', f'--tmpdir={root}']
    subprocess.run([installer, *options, '--auth-root-authentication-method=normal', '--skip-test-db'],
                   check=True, timeout=90, stdout=subprocess.DEVNULL, cwd=root, env=dict(os.environ, TMPDIR=str(root)))
    server = [binary, *options, f'--socket={socket}', f'--pid-file={root}/mysql.pid',
              '--skip-networking', '--skip-log-bin', '--skip-name-resolve',
              '--innodb-lock-wait-timeout=15', '--default-storage-engine=InnoDB',
              '--character-set-server=utf8mb4', '--collation-server=utf8mb4_unicode_ci']
    client = [base / 'bin/mariadb', '--no-defaults', '--protocol=socket', f'--socket={socket}',
              '--user=root', '--batch', '--skip-column-names', '--execute']
    log = root / 'mariadb.log'
    with log.open('w') as output:
        process = subprocess.Popen(server, stdout=output, stderr=subprocess.STDOUT)
    try:
        deadline = time.monotonic() + 45
        while process.poll() is None and time.monotonic() < deadline:
            if socket.exists():
                probe = subprocess.run([*client, 'SELECT VERSION(), @@default_storage_engine, @@character_set_server'],
                                       capture_output=True, text=True, timeout=5)
                if not probe.returncode:
                    break
            time.sleep(0.1)
        else:
            raise RuntimeError('Disposable MariaDB did not start: ' + log.read_text()[-1500:])
        actual, engine, charset = probe.stdout.strip().split('\t')
        if not actual.startswith(expected + '-MariaDB') or (engine, charset) != ('InnoDB', 'utf8mb4'):
            raise RuntimeError('Unexpected server: ' + probe.stdout)
        subprocess.run([*client, 'CREATE DATABASE cwc_test CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci'],
                       check=True, timeout=15)
        yield dict(mariadb=actual, expected_mariadb=expected, engine=engine, charset=charset)
    finally:
        if process.poll() is None:
            process.terminate()
            try:
                process.wait(timeout=30)
            except subprocess.TimeoutExpired:
                process.kill()
                process.wait()
                raise
