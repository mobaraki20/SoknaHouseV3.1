#!/usr/bin/env python3
"""Focused HTTPS/Apache test of the temporary first-hop adapter, not an upgrade.
Run in disposable Linux workspace with root for Apache fixture provisioning only.
The web entry itself runs unprivileged and does not use CLI/root/DB.
"""
import argparse
import base64
import fcntl
import hashlib
import json
import os
import pathlib
import pwd
import re
import shutil
import socket
import subprocess
import tempfile
import time
import zipfile
import requests

CANON = '020ebe96301bb7a0367f082529fcdf220fe31723c2ba0c28f44f298484faa652'
VERSION = '3.0.0-g3.6-workspace.35jx-n06-correction-qa-20261207'
PASS = 'fixture-owner-only-strong-password'
# Apache fixture uses mod_php; classifier-only handler tests use a separate
# synthetic comment-free mod_php suffix so PHP remains executable.
MODPHP_SUFFIX = b'\n<IfModule mime_module>\n  AddHandler application/x-httpd-php .php\n</IfModule>\n'


def port():
    with socket.socket() as s:
        s.bind(('127.0.0.1', 0))
        return s.getsockname()[1]


def tree(root):
    return {str(p.relative_to(root)): hashlib.sha256(p.read_bytes()).hexdigest()
            for p in root.rglob('*') if p.is_file()}


def jsonwrite(p, x):
    p.write_text(json.dumps(x), encoding='utf-8')


def run(origin, launcher, out, browser_ui=False, target_cases=None, expect_missing_zip=False, private_stage=False, database_preflight=False, repo=None):
    if os.geteuid() != 0:
        raise SystemExit('disposable Apache fixture provisioning requires root')
    assert hashlib.sha256(origin.read_bytes()).hexdigest() == '080d62d0288afa345754bd891a0f356b437bf8839bd1c1949a2b7cebc5756cae'
    user = pwd.getpwnam('www-data')
    results = []
    with tempfile.TemporaryDirectory(prefix='sokna-first-hop-') as td:
        t = pathlib.Path(td); t.chmod(0o755)
        doc=t/'web'; doc.mkdir(); child=doc/'public'; child.mkdir()
        # Two separate vhosts (root and subdirectory placement), no cross-scope data.
        doc2=t/'rootweb'; doc2.mkdir()
        fixtures=[]
        for root, base, webroot in [(child,'/public',doc),(doc2,'',doc2)]:
            with zipfile.ZipFile(origin) as z: z.extractall(root)
            storage=t/('private-child' if base else 'private-root'); storage.mkdir(mode=0o700)
            (storage/'emergency').mkdir(mode=0o700)
            (storage/'routine-update-v2').mkdir(mode=0o700)
            (storage/'public-update-lifecycle.lock').touch()
            cfg={'app': {'storage_dir':str(storage),'base_path':base}}
            if database_preflight and not expect_missing_zip and base:
                # CI-only synthetic DB provisioned by this job, no owner data.
                cfg['db']={'host':'127.0.0.1','port':'33306','name':'scm_first_hop_qa','user':'scm_first_hop_qa','pass':'scm-fixture-only-password','charset':'utf8mb4'}
                cfg['relay']={'secret_encryption_key_base64':base64.b64encode(b'Q'*32).decode()}
            (root/'config.php').write_text('<?php return '+subprocess.check_output(['php','-r','echo var_export(json_decode($argv[1],true),true);',json.dumps(cfg)],text=True)+';')
            if database_preflight and not expect_missing_zip and base:
                bootstrap=r'''$root=$argv[1];require $root.'/src/Core/Config.php';require $root.'/src/Core/Database.php';require $root.'/src/Core/Migrations.php';$c=\Sokna\PublicEdge\Core\Config::fromArray(require $root.'/config.php');$db=\Sokna\PublicEdge\Core\Database::connect($c);$m=new \Sokna\PublicEdge\Core\Migrations($db,$root.'/database/migrations');$m->migrate();if(count($m->verifiedAppliedVersions())!==13)throw new RuntimeException('fixture schema');$db->exec("INSERT INTO installations(installation_id,display_name) VALUES('fixture-installation','fixture sentinel')");'''
                subprocess.run(['php','-r',bootstrap,str(root)],check=True)
            jsonwrite(root/'install.lock',{'format':'sokna-public-install-lock-v1','public_instance_id':'fixture-'+('child' if base else 'root')})
            state=storage/'routine-update-v2/state.json'
            jsonwrite(state,{'format':'sokna-public-routine-update-state-v2','managed_tree_policy':'sokna-public-runtime-excluded-v1','active_version':VERSION,'active_product_tree_sha256':CANON,'active_managed_tree_sha256':CANON,'db_forward_fence':None,'pending_verification':None,'activation_journal':None,'staged':None})
            h=subprocess.check_output(['php','-r','echo password_hash($argv[1],PASSWORD_DEFAULT);',PASS],text=True)
            jsonwrite(storage/'emergency/access.json',{'format':'sokna-public-emergency-access-v1','password_hash':h})
            shutil.copyfile(launcher,root/'sokna-first-hop.php')
            for p in [root,*root.rglob('*'),storage,*storage.rglob('*')]: os.chown(p,user.pw_uid,user.pw_gid)
            fixtures.append((root,base,webroot,storage,state))
        sess=t/'sessions';sess.mkdir(mode=0o700);os.chown(sess,user.pw_uid,user.pw_gid)
        cert=t/'cert.pem';key=t/'key.pem'
        subprocess.run(['openssl','req','-x509','-newkey','rsa:2048','-nodes','-days','1','-subj','/CN=localhost','-addext','subjectAltName=DNS:localhost,IP:127.0.0.1','-keyout',str(key),'-out',str(cert)],check=True,stdout=subprocess.DEVNULL,stderr=subprocess.DEVNULL,start_new_session=True)
        tls, tls2, plain=port(),port(),port()
        modules={'mpm_prefork':'mpm_prefork_module','authz_core':'authz_core_module','dir':'dir_module','rewrite':'rewrite_module','headers':'headers_module','ssl':'ssl_module','socache_shmcb':'socache_shmcb_module','mime':'mime_module','env':'env_module'}
        conf=t/'httpd.conf';log=t/'error.log'
        text='ServerRoot /etc/apache2\nServerName localhost\n'+''.join(f'LoadModule {mod} /usr/lib/apache2/modules/mod_{name}.so\n' for name,mod in modules.items())
        php_version=subprocess.check_output(['php','-r','echo PHP_MAJOR_VERSION.".".PHP_MINOR_VERSION;'],text=True).strip()
        text+=f'LoadModule php_module /usr/lib/apache2/modules/libphp{php_version}.so\n'+f'PidFile {t}/httpd.pid\nErrorLog {log}\nLogLevel warn\nUser www-data\nGroup www-data\nTypesConfig /etc/mime.types\nServerTokens Prod\n'
        for p in [tls,tls2,plain]:text+=f'Listen 127.0.0.1:{p}\n'
        for p,dr,secure in [(tls,doc,True),(tls2,doc2,True),(plain,doc,False)]:
            text+=f'<VirtualHost 127.0.0.1:{p}>\nServerName localhost\nDocumentRoot "{dr}"\n<Directory "{dr}">\nAllowOverride All\nRequire all granted\n</Directory>\n<FilesMatch "\\.php$">\nSetHandler application/x-httpd-php\n</FilesMatch>\nphp_value session.save_path "{sess}"\nphp_flag opcache.enable Off\n'
            if secure:text+=f'SSLEngine on\nSSLCertificateFile {cert}\nSSLCertificateKeyFile {key}\n'
            text+='</VirtualHost>\n'
        conf.write_text(text)
        subprocess.run(['apache2','-f',str(conf),'-t'],check=True,capture_output=True)
        server=subprocess.Popen(['apache2','-f',str(conf),'-DFOREGROUND'],stdout=subprocess.DEVNULL,stderr=subprocess.DEVNULL,start_new_session=True)
        try:
            for _ in range(50):
                try:
                    with socket.create_connection(('127.0.0.1',tls),timeout=.1):break
                except OSError:time.sleep(.1)
            def check(name, cond):
                if not cond: raise AssertionError(name)
                results.append(name);print('PASS',name,flush=True)
            def client():
                s=requests.Session();s.verify=str(cert);s.trust_env=False;return s
            def get(s,url):
                r=s.get(url,timeout=10);assert r.status_code==200,(r.status_code,r.text[:300]);return re.search(r'name="csrf" value="([a-f0-9]{64})"',r.text).group(1),r
            def post(s,url,code=PASS,csrf=None,action=None):
                if csrf is None:csrf,_=get(s,url)
                data={'csrf':csrf,'password':code}
                if action is not None:data['action']=action
                r=s.post(url,data=data,timeout=10)
                try: j=r.json()
                except ValueError: raise AssertionError((r.status_code,r.text[:300]))
                return r,j
            if database_preflight:
                assert target_cases is not None
                root,base,_,storage,state=fixtures[0]
                url=f'https://127.0.0.1:{tls}{base}/sokna-first-hop.php';s=client()
                before=tree(root);statebytes=state.read_bytes()
                r,j=post(s,url,action='preflight',csrf='0'*64);check('preflight CSRF rejected',r.status_code==403 and j['code']=='csrf_invalid')
                r,j=post(s,url,action='preflight',code='wrong');check('preflight credential rejected',r.status_code==403 and j['code']=='access_denied')
                r,j=post(s,url,action='preflight')
                if expect_missing_zip:
                    check('preflight fails before ZIP or DB when ZipArchive unavailable',r.status_code==409 and j['code']=='zip_unavailable')
                else:
                    check('preflight requires exact prepared stage',r.status_code==409 and j['code']=='first_hop_stage_required')
                    r,j=post(s,url,action='prepare');check('private stage prepared for changed shared wiring',r.status_code==200 and j['preparation']['private_stage_verified'])
                    r,j=post(s,url,action='preflight')
                    if r.status_code!=200:raise AssertionError((r.status_code,j))
                    checks={c['check_id']:c for c in j['preflight']['environment']['checks']}
                    check('actual HTTP preflight accepts only exact temporary route and owner',all(checks[n]['status']=='pass' for n in ('document_root','request_route','https','private_storage','filesystem_atomic')))
                    check('actual MariaDB profile, grants and isolated namespace readiness',all(checks[n]['status']=='pass' for n in ('database_profile','db_write_grants','db_restore_target')) and checks['database_profile']['observed']['restore_target_mode']=='isolated_namespace')
                    check('read-only preflight not a verified restore or mutation license',checks['database_profile']['observed']['restore_verified'] is False and j['mutation_authorized'] is False and j['preflight']['mutation_authorized'] is False)
                    # No product/ledger mutation and no backup artifacts created by preflight.
                    check('preflight made no backup or activation journal',not (storage/'maintenance-v4/public-db-recovery-v1').exists() and not (storage/'routine-update-v2/activation.lock').exists())
                    # Independently exercise the exact shared provider using an explicit
                    # disposable lab transaction, NOT a new public backup endpoint.
                    # Provision the existing writer marker only in this test fixture.
                    assert repo is not None
                    target=repo/'apps/public/src';ctx=json.loads((target_cases/'expectations.json').read_text());tx='20261221-120000-0123456789'
                    context={'transaction_id':tx,'source_version':VERSION,'target_version':ctx['target_version'],'source_tree':CANON,'target_tree':ctx['target_tree'],'package_sha256':ctx['cases']['valid']['sha256'],'file_recovery_id':'fixture-recovery','restore_proof_required':True}
                    marker=storage/'routine-update-v2/activation.lock';jsonwrite(marker,{'transaction_id':tx});os.chown(marker,user.pw_uid,user.pw_gid)
                    script=r'''$src=$argv[1];$root=$argv[2];$storage=$argv[3];$ctx=json_decode($argv[4],true,32,JSON_THROW_ON_ERROR);foreach(['Core/Config','Core/Database','Core/Migrations','Maintenance/MaintenanceException','Maintenance/PublicMaintenanceStorage','Backup/PublicDatabaseWriteGate','Backup/PublicDatabaseRecovery','Backup/PublicBackupEnvelope','Backup/ActivationBackupReceipt','Backup/PublicRestoreNamespace','Backup/PublicUpdateDbBackupProvider'] as $name)require_once $src.'/'.$name.'.php';$c=\Sokna\PublicEdge\Core\Config::fromArray(require $root.'/config.php');\Sokna\PublicEdge\Core\PublicLifecycleAdmission::enter($storage,true,true);$out=\Sokna\PublicEdge\Core\PublicLifecycleAdmission::owner($storage,function()use($root,$storage,$c,$ctx){$p=\Sokna\PublicEdge\Backup\PublicUpdateDbBackupProvider::fromInstallation($root,$storage,$c);return $p->drain($ctx['transaction_id'],function()use($p,$c,$ctx){$p->prepare($ctx);$p->verify($ctx);$proof=$p->inspect(['source_version'=>$ctx['source_version']]);$db=\Sokna\PublicEdge\Core\Database::connect($c);$proof['fixture_data_preserved']=$db->query("SELECT display_name FROM installations WHERE installation_id='fixture-installation'")->fetchColumn()==='fixture sentinel';return $proof;});});echo json_encode($out,JSON_THROW_ON_ERROR);'''
                    try:
                        # GitHub checkout is not necessarily traversable by www-data.
                        # Copy exact class bytes into a read-only traversable test path.
                        runtime=t/'trusted-target-src';shutil.copytree(target,runtime);runtime.chmod(0o755)
                        proof=json.loads(subprocess.check_output(['runuser','-u','www-data','--','php','-r',script,str(runtime),str(root),str(storage),json.dumps(context)],text=True,timeout=120))
                        check('existing shared provider creates and verifies real encrypted isolated restore',proof['restore_verified'] is True and re.fullmatch('[a-f0-9]{64}',proof['restore_proof_sha256']) is not None)
                        check('source fixture row preserved and shadow namespace removed',proof['fixture_data_preserved'] is True and proof['ok'] is True)
                        check('private authenticated backup receipt retained', (storage/'maintenance-v4/public-db-recovery-v1'/f'{tx}.receipt').is_file())
                    finally:marker.unlink()
                check('preflight and lab DB proof leave live product and JX ledger unchanged',before==tree(root) and statebytes==state.read_bytes() and not (storage/'routine-update-v2/activation.lock').exists())
            elif private_stage:
                assert target_cases is not None
                expected=json.loads((target_cases/'expectations.json').read_text())
                root,base,_,storage,state=fixtures[0]
                url=f'https://127.0.0.1:{tls}{base}/sokna-first-hop.php';s=client()
                statebytes=state.read_bytes();original=tree(root)
                staged=storage/'routine-update-v2/staged'/expected['target_version']/expected['cases']['valid']['sha256']
                def prepare(status,expected_code,**kw):
                    r,j=post(s,url,action='prepare',**kw)
                    check(expected_code,r.status_code==status and j['code']==expected_code and j['mutation_authorized'] is False)
                    return j
                prepare(403,'csrf_invalid',csrf='0'*64)
                prepare(403,'access_denied',code='wrong')
                if expect_missing_zip:
                    prepare(409,'zip_unavailable')
                    check('no private stage or ledger write without ZIP',not staged.exists() and statebytes==state.read_bytes() and original==tree(root))
                else:
                    # Model a process cut during extraction, not a successful stage.
                    incomplete=staged.with_name(staged.name+'.staging-first-hop')
                    (incomplete/'payload').mkdir(parents=True,mode=0o700)
                    (incomplete/'payload'/'partial').write_bytes(b'incomplete fixture')
                    for d in [staged.parent.parent,staged.parent,incomplete,incomplete/'payload',incomplete/'payload'/'partial']:
                        if d.is_dir():d.chmod(0o700)
                        os.chown(d,user.pw_uid,user.pw_gid)
                    j=prepare(200,'private_stage_prepared')['preparation']
                    check('interrupted private extraction discarded and rebuilt',not incomplete.exists() and not (staged/'payload'/'partial').exists())
                    check('private stage only; no activation pointer',j['private_stage_verified'] and not j['reused'] and not j['activation_pointer_published'] and not j['mutation_authorized'])
                    check('existing Routine hash-keyed stage with original package',staged.is_dir() and hashlib.sha256((staged/'package.zip').read_bytes()).hexdigest()==expected['cases']['valid']['sha256'])
                    manifest=json.loads((staged/'manifest.json').read_text());binding=json.loads((staged/'package.json').read_text())
                    check('exact private source identity bound',binding['source_state_sha256']==hashlib.sha256(statebytes).hexdigest() and binding['launcher_sha256']==expected['cases']['valid']['entry_sha256'] and binding['format']=='sokna-first-hop-private-stage-v1')
                    check('every staged member matches its delta manifest',all(hashlib.sha256((staged/'payload'/e['path']).read_bytes()).hexdigest()==e['sha256'] for e in manifest['files']))
                    stagebytes=tree(staged)
                    j=prepare(200,'private_stage_prepared')['preparation'];check('idempotent repeat',j['reused'] and tree(staged)==stagebytes)
                    # Changed private member must be rejected, never silently rebuilt.
                    member=staged/'payload'/manifest['files'][0]['path'];old=member.read_bytes();member.write_bytes(old+b'bad')
                    prepare(409,'staged_integrity_failed');check('tampered stage not replaced',member.read_bytes()==old+b'bad');member.write_bytes(old)
                    # Source state byte binding is stricter than logical equivalence.
                    state.write_bytes(statebytes+b'\n');prepare(409,'first_hop_stage_changed');state.write_bytes(statebytes)
                    with (storage/'public-update-lifecycle.lock').open('rb') as f:
                        fcntl.flock(f,fcntl.LOCK_EX|fcntl.LOCK_NB)
                        r,j=post(s,url,action='prepare');check('busy lifecycle lock rejected',r.status_code==409 and j['mutation_authorized'] is False)
                    check('live product and original ledger untouched',tree(root)==original and state.read_bytes()==statebytes and not (storage/'routine-update-v2/activation.lock').exists())
                    check('no package scratch remains',not list(storage.glob('.first-hop-inspect-*')))
            elif target_cases is not None:
                expected=json.loads((target_cases/'expectations.json').read_text())
                root,base,_,storage,state=fixtures[0]
                url=f'https://127.0.0.1:{tls}{base}/sokna-first-hop.php';s=client()
                statebytes=state.read_bytes()
                def select(name):
                    shutil.copyfile(target_cases/name/'sokna-first-hop.php',root/'sokna-first-hop.php')
                    assert hashlib.sha256((root/'sokna-first-hop.php').read_bytes()).hexdigest()==expected['cases'][name]['entry_sha256']
                def attempt(name, status, code, cond=lambda j:True):
                    select(name);before=tree(root);r,j=post(s,url)
                    check(name+': '+code,r.status_code==status and j['code']==code and j['mutation_authorized'] is False and cond(j))
                    check(name+': product, ledger and stage untouched',before==tree(root) and statebytes==state.read_bytes() and not list(storage.glob('.first-hop-inspect-*')) and {p.name for p in (storage/'routine-update-v2').iterdir()}=={'state.json'})
                if expect_missing_zip:
                    attempt('valid',409,'zip_unavailable')
                    attempt('wrong-pin',409,'installation_or_lifecycle_unqualified')
                else:
                    def positive(j,raw,drift):
                        p=j['target'];return (p['package_sha256']==expected['cases']['valid']['sha256'] and p['target_version']==expected['target_version'] and p['target_canonical_tree_sha256']==expected['target_tree'] and p['target_raw_tree_sha256']==raw and p['recovery_entry_change_planned'] is True and p['mutation_authorized'] is False and p['deleted_count']==expected['deletes'] and p['origin']['ledger_matches_raw'] is not drift)
                    attempt('valid',200,'target_inspected',lambda j:positive(j,expected['target_tree'],False))
                    ht=root/'.htaccess';orig=ht.read_bytes();ht.write_bytes(orig+MODPHP_SUFFIX)
                    try:attempt('valid',200,'target_inspected',lambda j:positive(j,expected['target_raw_handler_tree'],True))
                    finally:ht.write_bytes(orig)
                    for name,code in [('bad-baseline','host_handler_source_not_qualified'),('no-host-policy','first_hop_host_contract_required'),('bad-target-tree','target_tree_contract_mismatch'),('bad-recovery','first_hop_recovery_entry_invalid'),('protected-path','stable_path_forbidden'),('bad-member','hash_mismatch'),('special-member','first_hop_archive_layout'),('wrong-pin','installation_or_lifecycle_unqualified')]:
                        attempt(name,409,code)
                select('valid');token,_=get(s,url);before=tree(root)
                r=s.post(url,data={'csrf':token,'password':PASS,'package_sha256':'0'*64},timeout=10)
                check('request cannot select package or pin',r.status_code==400 and r.json()['code']=='request_fields_unqualified' and before==tree(root) and state.read_bytes()==statebytes)
            else:
                root,base,webroot,storage,state=fixtures[0]
                url=f'https://127.0.0.1:{tls}{base}/sokna-first-hop.php'
                s=client();token,r=get(s,url)
                check('GET only form, secure scoped cookie, no inventory', 'origin_qualified' not in r.text and all(x in r.headers.get('Set-Cookie','').lower() for x in ('secure','httponly','samesite=strict','path=/public/sokna-first-hop.php')))
                r,j=post(s,url,csrf='0'*64);check('CSRF rejected',r.status_code==403 and j['code']=='csrf_invalid')
                r,j=post(s,url,code='incorrect');check('wrong existing password rejected',r.status_code==403 and j['code']=='access_denied')
                before=tree(root); statebytes=state.read_bytes()
                token,_=get(s,url);r,j=post(s,url,csrf=token)
                check('authenticated exact JX origin and no mutation authority',r.status_code==200 and j['origin']['origin_qualified'] and j['origin']['ledger_matches_raw'] and j['mutation_authorized'] is False and j['origin']['managed_count']==261 and j['origin']['protected_count']==6)
                check('product and lifecycle bytes unchanged',before==tree(root) and statebytes==state.read_bytes())
                r,j=post(s,url,csrf=token);check('single-use CSRF replay rejected',r.status_code==403 and j['code']=='csrf_invalid')
                r=s.get(url+'?action=activate',timeout=10);check('unrecognized action/route rejected',r.status_code==404)
                r=s.get(f'http://127.0.0.1:{plain}{base}/sokna-first-hop.php',headers={'X-Forwarded-Proto':'https'},timeout=10);check('spoofed HTTPS rejected',r.status_code==403)
                with (storage/'public-update-lifecycle.lock').open('rb') as f:
                    fcntl.flock(f,fcntl.LOCK_EX|fcntl.LOCK_NB)
                    r,j=post(s,url);check('busy lifecycle lock rejected',r.status_code==409)
                ht=root/'.htaccess';old=ht.read_bytes();ht.write_bytes(old+MODPHP_SUFFIX)
                r,j=post(s,url);check('recognized host handler accepted without adopting ledger',r.status_code==200 and j['origin']['host_handler_classification']=='candidate_handler_only' and j['origin']['ledger_matches_raw'] is False and state.read_bytes()==statebytes)
                ht.write_bytes(old+b'\n# unknown rule\n');r,j=post(s,url);check('unknown htaccess drift rejected',r.status_code==409 and j['code']=='first_hop_origin_unqualified');ht.write_bytes(old)
                extra=root/'unexpected.php';extra.write_text('<?php // not part of product');r,j=post(s,url);check('unknown extra PHP not silently ignored',r.status_code==409 and j['code']=='first_hop_origin_unqualified');extra.unlink()
                # Five persisted failures then lock, including a correct subsequent password.
                for _ in range(5):
                    r,j=post(s,url,code='wrong');assert r.status_code==403,(r.status_code,j)
                r,j=post(s,url);check('existing emergency throttle persists and locks',r.status_code==429 and j['code']=='access_locked')
                root,base,_,storage,state=fixtures[1];url=f'https://127.0.0.1:{tls2}/sokna-first-hop.php';s=client()
                r,j=post(s,url);check('document-root placement also authenticates exact JX',r.status_code==200 and j['origin']['origin_qualified'])
                with zipfile.ZipFile(origin) as original:
                    paths={name for name in original.namelist() if not name.endswith('/')}
                check('only one temporary public file added', set(tree(root))-paths=={'config.php','install.lock','sokna-first-hop.php'})
                # If the shared throttle cannot record an attempt, not even a correct
                # password may proceed. Restore fixture permissions before UI test.
                (storage/'emergency').chmod(0o500)
                try:
                    r,j=post(s,url);check('failed throttle persistence denies authentication',r.status_code==409 and j['mutation_authorized'] is False)
                finally:(storage/'emergency').chmod(0o700)
                if browser_ui:
                    # Real browser form flow over TLS, with only the disposable cert's
                    # public-key fingerprint allowed (not a general TLS bypass).
                    from playwright.sync_api import sync_playwright
                    pub=subprocess.check_output(['openssl','x509','-in',str(cert),'-pubkey','-noout'])
                    der=subprocess.check_output(['openssl','pkey','-pubin','-outform','DER'],input=pub)
                    spki=base64.b64encode(hashlib.sha256(der).digest()).decode('ascii')
                    with sync_playwright() as pw:
                        browser=pw.chromium.launch(executable_path='/usr/bin/chromium',args=['--no-sandbox','--ignore-certificate-errors-spki-list='+spki])
                        try:
                            page=browser.new_page();page.goto(url,wait_until='domcontentloaded');page.locator('input[name=password]').fill(PASS)
                            with page.expect_navigation(wait_until='domcontentloaded') as navigation:page.locator('button[type=submit]').click()
                            reply=navigation.value;check('actual Chromium form authentication over HTTPS',reply is not None and reply.status==200 and reply.json()['origin']['origin_qualified'] and reply.json()['mutation_authorized'] is False)
                        finally:browser.close()

        except Exception:
            print(log.read_text(errors='replace')[-6000:]);raise
        finally:
            server.terminate()
            try:server.wait(timeout=5)
            except subprocess.TimeoutExpired:server.kill();server.wait()
    jsonwrite(out,{'scope':('shared runtime DB preflight and disposable isolated restore; no activation' if database_preflight else 'private Routine stage only; no activation' if private_stage else 'HTTPS pinned target plan; native ZIP unavailable/fail closed' if expect_missing_zip else 'HTTPS pinned target plan with native ZIP, no DB/activation/release') if target_cases is not None else 'HTTPS browser origin inspection only, no DB/activation/release','passed':len(results),'checks':results,'browser_ui_tested':browser_ui,'entry_sha256':hashlib.sha256(launcher.read_bytes()).hexdigest(),'release_ready':False,'mutation_authorized':False})


if __name__=='__main__':
    p=argparse.ArgumentParser();p.add_argument('--origin',type=pathlib.Path,required=True);p.add_argument('--entry',type=pathlib.Path,required=True);p.add_argument('--out',type=pathlib.Path,required=True);p.add_argument('--browser-ui',action='store_true');p.add_argument('--target-cases',type=pathlib.Path);p.add_argument('--expect-missing-zip',action='store_true');p.add_argument('--private-stage',action='store_true');p.add_argument('--database-preflight',action='store_true');p.add_argument('--repo',type=pathlib.Path);a=p.parse_args();run(a.origin,a.entry,a.out,a.browser_ui,a.target_cases,a.expect_missing_zip,a.private_stage,a.database_preflight,a.repo)
