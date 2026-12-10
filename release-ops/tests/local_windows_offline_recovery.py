"""Exercise the shipped offline backup and restore commands on an isolated Windows runner."""
import hashlib
import json
import os
from pathlib import Path
import secrets
import shutil
import socket
import subprocess
import tempfile
import time
import urllib.error
import urllib.request
import zipfile

ROOT = Path(__file__).resolve().parents[2]
FIXTURE = Path(__file__).with_name('local_offline_fixture.php')
PINNED = {
    'tools/business-backup.php': '13e335e5e839e551f8cb246234c61472a95927069661fcb5cc3319b9da653da7',
    'tools/restore-business-backup.php': '9fed2a2a36202d976a827426f72d79f50892ed2c9be6492af32ea1998c70a11f',
    'src/Domain/Recovery/BusinessBackupService.php': 'ba4a73cd00d005d24dd478b386ccff4a33513183abd94437a695ba9240082f8c',
    'src/Setup/BrowserSetupService.php': '762becd3775f94ff42f76e8498f1a085b7900fbc32a8dabd342c3722b819c70f',
}
CATALOG = '7417c4b8ca8b719cd4bc178bbf17a954e9bf49c6c96c6a125aafc46ee6c60237'


def require(value, message):
    if not value:
        raise RuntimeError(message)


def digest(path):
    with path.open('rb') as stream:
        return hashlib.file_digest(stream, 'sha256').hexdigest()


def php(*args, data=None):
    result = subprocess.run(['php', *args], input=data, capture_output=True, encoding='utf-8', errors='replace', timeout=240)
    if result.returncode:
        # Errors from the product are useful, credentials and setup input never belong in the log.
        raise RuntimeError(f'{Path(args[0]).name} failed: {result.stderr[-1100:]}')
    return json.loads(result.stdout) if result.stdout.strip() else None


def portable_db(work):
    lock = json.loads((ROOT/'platform/windows/release-lock.json').read_text(encoding='utf-8'))
    dep = next(x for x in lock['artifacts'] if x['id'] == 'mariadb-11.4.12-x64')
    msi = work/dep['filename']
    for url in [dep['source_url'], *dep.get('fallback_urls', [])]:
        try:
            with urllib.request.urlopen(url, timeout=90) as response, msi.open('wb') as out:
                shutil.copyfileobj(response, out)
            if msi.stat().st_size == dep['size'] and digest(msi) == dep['sha256']:
                break
        except (urllib.error.URLError, OSError):
            pass
    else:
        raise RuntimeError('No verified MariaDB MSI available from the release-lock sources')
    install = work/'portable'
    install.mkdir()
    subprocess.run(['msiexec.exe','/a',str(msi),'/qn',f'TARGETDIR={install}'], check=True, timeout=150)
    for name in ('mariadb-install-db.exe', 'mysql_install_db.exe'):
        initializer = next(install.rglob(name), None)
        if initializer is not None:
            return initializer
    raise RuntimeError('Database initializer missing from verified MSI')


def exercise(work, port, password):
    archive = work/'software.zip'
    subprocess.run(['git','-C',str(ROOT),'-c','core.autocrlf=false','archive','--format=zip',f'--output={archive}','HEAD:apps/local'],check=True)
    identities = []
    for side in ('source','target'):
        web = work/side/'web'
        web.mkdir(parents=True)
        with zipfile.ZipFile(archive) as source:
            source.extractall(web)
        for path, expected in PINNED.items():
            require(digest(web/path) == expected, f'Packaged code changed: {path}')
        files = sorted((web/'database/migrations').glob('*.sql'))
        inventory = ''.join(f'database/migrations/{f.name} {digest(f)}\n' for f in files)
        require(len(files) == 94 and hashlib.sha256(inventory.encode()).hexdigest() == CATALOG, 'Migration catalog differs')
        inputs = {'data_dir': str(work/side/'data'), 'db': {'host':'127.0.0.1','port':port,'name':f'offline_{side}','user':'root','pass':password}, 'admin_user':f'fixture_{side}','admin_password':secrets.token_hex(24),'cafe_name':'CI disposable '+side,'table_count':3}
        identities.append(php(FIXTURE,'setup',web,data=json.dumps(inputs))['id'])
    require(identities[0] != identities[1], 'Two independently provisioned identities expected')
    source = work/'source/web'
    target = work/'target/web'
    php(FIXTURE,'activity',source)
    before = php(FIXTURE,'snapshot',source)
    clean = php(FIXTURE,'snapshot',target)
    require(before['queued'] > 0 and before['linked_print'] > 0, 'Need a real pending print reference in synthetic source')
    require(before['expense'] == 17400 and min(before['cash'],before['pos']) > 0 and before['cash']+before['pos'] == before['due'], 'Source finance fixture incomplete')
    require(all(row[0] > 0 for row in before['business'].values()) and len(before['media']) > 0,'Business/media fixture empty')
    key = work/'fixture-passphrase'
    key.write_text(secrets.token_hex(32), encoding='ascii')
    backup = work/'business.skbf'
    receipt = php(source/'tools/business-backup.php','create',f'--output={backup}',f'--passphrase-file={key}')
    sha = digest(backup)
    require(receipt['sha256'] == sha and receipt['source_installation_id'] == identities[0],'Wrong backup identity or hash')
    outcome = php(target/'tools/restore-business-backup.php','restore','--confirm-services-stopped',f'--target-installation={identities[1]}',f'--input={backup}',f'--sha256={sha}',f'--passphrase-file={key}')
    require(outcome['restored'] and outcome['target_installation_id'] == identities[1] and outcome['source_sha256'] == sha and outcome['operational_ready'] is False,'Missing genuine offline receipt')
    after = php(FIXTURE,'snapshot',target)
    require(before == php(FIXTURE,'snapshot',source), 'Source changed during backup or restore')
    for k in ('business','media','ledger','due','cash','pos','expense'):
        require(after[k] == before[k], f'Round-trip mismatch: {k}')
    require(after['identity'] == identities[1] and after['ledger'] == 94 and after['queued'] == clean['queued'] and after['linked_print'] == 0,'Destination identity, queue or migration ledger mismatch')
    result = outcome['recovery']
    require(result['media_file_count'] == len(after['media']), 'Archived media count differs from independently hashed files')
    print(f"Verified both offline CLI commands, {after['ledger']} migrations, {len(after['business'])} business-table digests, {result['table_count']} restored tables, {result['row_count']} restored rows and {result['media_file_count']} media files on native Windows.", flush=True)
    print('Independent recovery fixture. No HTTP application, installed Maintenance panel, or Local update ZIP was executed.', flush=True)


def main():
    require(os.name == 'nt' and os.environ.get('GITHUB_ACTIONS') == 'true' and os.environ.get('RUNNER_OS') == 'Windows','Disposable Windows Actions runner required')
    work = Path(tempfile.mkdtemp(prefix='sokna-offline-',dir=os.environ['RUNNER_TEMP']))
    initializer = portable_db(work)
    bins = initializer.parent
    data = work/'db'
    password = secrets.token_hex(24)
    with socket.socket() as sock:
        sock.bind(('127.0.0.1',0))
        port = sock.getsockname()[1]
    init = subprocess.run([initializer,f'--datadir={data}',f'--port={port}',f'--password={password}','--silent'],capture_output=True,timeout=90)
    require(init.returncode == 0, f'Isolated MariaDB initialization failed ({init.returncode})')
    env = dict(os.environ, MYSQL_PWD=password)
    cli = bins/'mariadb.exe' if (bins/'mariadb.exe').is_file() else bins/'mysql.exe'
    client = [cli,'--no-defaults','--host=127.0.0.1',f'--port={port}','--user=root','--protocol=tcp','--batch','--skip-column-names']
    binary = bins/'mariadbd.exe' if (bins/'mariadbd.exe').exists() else bins/'mysqld.exe'
    with (work/'db.log').open('wb') as log:
        proc = subprocess.Popen([binary,'--no-defaults',f'--basedir={bins.parent}',f'--datadir={data}','--bind-address=127.0.0.1',f'--port={port}','--console'],stdout=log,stderr=subprocess.STDOUT)
        try:
            for _ in range(60):
                ping = subprocess.run([*client,'--connect-timeout=2','-e','SELECT VERSION()'],capture_output=True,env=env)
                if ping.returncode == 0:
                    require(b'11.4.12' in ping.stdout,'Unexpected database engine version')
                    break
                require(proc.poll() is None,'Isolated MariaDB exited during startup')
                time.sleep(1)
            else:
                raise RuntimeError('Isolated MariaDB did not become ready')
            subprocess.run([*client,'-e','CREATE DATABASE offline_source CHARACTER SET utf8mb4; CREATE DATABASE offline_target CHARACTER SET utf8mb4'],env=env,check=True)
            exercise(work,port,password)
        finally:
            if proc.poll() is None:
                subprocess.run([*client,'-e','SHUTDOWN'],env=env,timeout=10,capture_output=True)
                proc.wait(timeout=30)


if __name__ == '__main__':
    main()
