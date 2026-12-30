#!/usr/bin/env python3
"""Focused HTTPS/Apache test of the temporary first-hop adapter, not an upgrade.
Run in disposable Linux workspace with root for Apache fixture provisioning only.
The web entry itself runs unprivileged and does not use CLI/root/DB.
"""
import argparse
import base64
import fcntl
import hashlib
import hmac
import json
import os
import pathlib
import pwd
import re
import shutil
import socket
import signal
import threading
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
FPM_SUFFIX = b'\n# php -- BEGIN cPanel-generated handler, do not edit\n<IfModule mime_module>\n  AddHandler application/x-httpd-ea-php83 .php .php8 .phtml\n</IfModule>\n# php -- END cPanel-generated handler, do not edit\n'


def port():
    with socket.socket() as s:
        s.bind(('127.0.0.1', 0))
        return s.getsockname()[1]


def tree(root):
    return {str(p.relative_to(root)): hashlib.sha256(p.read_bytes()).hexdigest()
            for p in root.rglob('*') if p.is_file()}


def jsonwrite(p, x):
    p.write_text(json.dumps(x), encoding='utf-8')


def run(origin, launcher, out, browser_ui=False, target_cases=None, expect_missing_zip=False, private_stage=False, database_preflight=False, repo=None, file_apply=False, handoff=False, runtime_proof=False, fpm=False, cleanup_cut=False, active_cache=False, foundation_transition=False, operator_hash_transition=False, legacy_utf8mb3_database=False):
    assert not (foundation_transition and operator_hash_transition)
    if os.geteuid() != 0:
        raise SystemExit('disposable Apache fixture provisioning requires root')
    assert hashlib.sha256(origin.read_bytes()).hexdigest() == '080d62d0288afa345754bd891a0f356b437bf8839bd1c1949a2b7cebc5756cae'
    assert not (fpm and cleanup_cut), 'cut witness runs in disposable mod_php worker only'
    if active_cache: assert runtime_proof and database_preflight and not fpm and repo is not None
    if fpm or cleanup_cut: assert runtime_proof and handoff and file_apply and database_preflight
    user = pwd.getpwnam('www-data')
    results = []
    runtime_report = {}
    expected=json.loads((target_cases/'expectations.json').read_bytes()) if target_cases is not None else {}
    preserved_runtime=expected.get('preserved_runtime_files',{})
    php82_ini_drift=os.environ.get('SOKNA_QA_PHP82_INI_DRIFT')=='1'
    local_successor=os.environ.get('SOKNA_QA_LOCAL_SUCCESSOR')=='1'
    if local_successor: assert php82_ini_drift and not foundation_transition and not operator_hash_transition
    if php82_ini_drift: assert database_preflight and file_apply and handoff and runtime_proof and not fpm
    if legacy_utf8mb3_database: assert database_preflight and file_apply and handoff and runtime_proof and not expect_missing_zip and not fpm
    with tempfile.TemporaryDirectory(prefix='sokna-first-hop-') as td:
        t = pathlib.Path(td); t.chmod(0o755)
        if foundation_transition:
            # Fixture keys in memory; no operational authority, no private key on disk.
            import prepare_first_hop_target as producer
            import importlib.util
            ks=[json.loads(subprocess.check_output(['php','-r','$k=sodium_crypto_sign_keypair();echo json_encode([base64_encode(sodium_crypto_sign_publickey($k)),base64_encode(sodium_crypto_sign_secretkey($k))]);'],text=True)) for _ in range(3)]
            def trust(i):return producer.J({'signature_policy':'required','active_key_id':'fixture-key-'+str(i+1),'foundation_epoch':i+1,'ed25519_public_keys':{'fixture-key-'+str(i+1):ks[i][0]}})
            target_zip=target_cases/'valid/qa-target.zip'
            genesis={'format':'sokna-first-hop-publisher-genesis-v1','package_sha256':producer.H(target_zip.read_bytes()),'source_commit':'a'*40,'approval_receipt_sha256':producer.H(b'disposable fixture approval only; not production authority'),'trust_base64':base64.b64encode(trust(0)).decode()}
            spec=importlib.util.spec_from_file_location('fixture_genesis_builder',repo/'release-ops/first-hop/build_browser_entry.py');builder=importlib.util.module_from_spec(spec);spec.loader.exec_module(builder)
            entry_dir=t/'genesis-entry';entry_dir.mkdir();launcher=entry_dir/'sokna-first-hop.php';builder.build(repo,origin,launcher,target_zip,genesis)
        actual_entry_sha=hashlib.sha256(launcher.read_bytes()).hexdigest()
        doc=t/'web'; doc.mkdir(); child=doc/'public'; child.mkdir()
        # Two separate vhosts (root and subdirectory placement), no cross-scope data.
        doc2=t/'rootweb'; doc2.mkdir()
        tls, tls2, plain=port(),port(),port()
        fixtures=[]
        for root, base, webroot in [(child,'/public',doc),(doc2,'',doc2)]:
            with zipfile.ZipFile(origin) as z: z.extractall(root)
            storage=t/('private-child' if base else 'private-root'); storage.mkdir(mode=0o700)
            (storage/'emergency').mkdir(mode=0o700)
            (storage/'routine-update-v2').mkdir(mode=0o700)
            (storage/'public-update-lifecycle.lock').touch()
            cfg={'app': {'storage_dir':str(storage),'base_path':base,'base_url':f'https://127.0.0.1:{tls if base else tls2}{base}'}}
            if file_apply and base:
                ht=root/'.htaccess';ht.write_bytes(ht.read_bytes()+(FPM_SUFFIX if fpm else MODPHP_SUFFIX))
            if database_preflight and not expect_missing_zip and (base or runtime_proof):
                # CI-only synthetic DB provisioned by this job, no owner data.
                cfg['db']={'host':'127.0.0.1','port':'33306','name':'scm_first_hop_qa','user':'scm_first_hop_qa','pass':'scm-fixture-only-password','charset':'utf8mb4'}
                cfg['relay']={'secret_encryption_key_base64':base64.b64encode(b'Q'*32).decode()}
            (root/'config.php').write_text('<?php return '+subprocess.check_output(['php','-r','echo var_export(json_decode($argv[1],true),true);',json.dumps(cfg)],text=True)+';')
            if database_preflight and not expect_missing_zip and base:
                bootstrap=r'''$root=$argv[1];require $root.'/src/Core/Config.php';require $root.'/src/Core/Database.php';require $root.'/src/Core/Migrations.php';$c=\Sokna\PublicEdge\Core\Config::fromArray(require $root.'/config.php');$db=\Sokna\PublicEdge\Core\Database::connect($c);$legacy=($argv[2]??'')==='utf8mb3';if($legacy){$db->exec("ALTER DATABASE scm_first_hop_qa CHARACTER SET utf8mb3 COLLATE utf8mb3_unicode_ci");}$m=new \Sokna\PublicEdge\Core\Migrations($db,$root.'/database/migrations');$m->migrate();if(count($m->verifiedAppliedVersions())!==13)throw new RuntimeException('fixture schema');$schema=$db->query("SELECT DEFAULT_CHARACTER_SET_NAME FROM information_schema.SCHEMATA WHERE SCHEMA_NAME=DATABASE()")->fetchColumn();if($legacy&&$schema!=='utf8mb3')throw new RuntimeException('fixture legacy charset');$db->exec("INSERT INTO installations(installation_id,display_name) VALUES('fixture-installation','fixture sentinel')");require $root.'/src/Emergency/PublicUpdateException.php';require $root.'/src/Emergency/PairingSecretStore.php';$pair=new \Sokna\PublicEdge\Emergency\PairingSecretStore($db,$c->string('relay.secret_encryption_key_base64'));$pair->put('fixture-installation',str_repeat('P',48));echo hash('sha256',(string)$db->query("SELECT secret_ciphertext FROM installation_pairing_secrets WHERE installation_id='fixture-installation'")->fetchColumn());'''
                pairing_args=['php','-r',bootstrap,str(root)]
                if legacy_utf8mb3_database: pairing_args.append('utf8mb3')
                pairing_sha=subprocess.check_output(pairing_args,text=True,timeout=60).strip();assert re.fullmatch('[a-f0-9]{64}',pairing_sha)
            jsonwrite(root/'install.lock',{'format':'sokna-public-install-lock-v1','public_instance_id':'fixture-'+('child' if base else 'root')})
            state=storage/'routine-update-v2/state.json'
            jsonwrite(state,{'format':'sokna-public-routine-update-state-v2','managed_tree_policy':'sokna-public-runtime-excluded-v1','active_version':VERSION,'active_product_tree_sha256':CANON,'active_managed_tree_sha256':CANON,'db_forward_fence':None,'pending_verification':None,'activation_journal':None,'staged':None})
            if php82_ini_drift and base:
                # A recognized host logging INI appeared after the historical
                # no-INI ledger commit; no real host path or data is used.
                (root/'.user.ini').write_text('; synthetic host logging only\nlog_errors=On\nerror_log=/tmp/scm-fixture-only.log\n')
            h=subprocess.check_output(['php','-r','echo password_hash($argv[1],PASSWORD_DEFAULT);',PASS],text=True)
            jsonwrite(storage/'emergency/access.json',{'format':'sokna-public-emergency-access-v1','password_hash':h})
            shutil.copyfile(launcher,root/'sokna-first-hop.php')
            for p in [root,*root.rglob('*'),storage,*storage.rglob('*')]: os.chown(p,user.pw_uid,user.pw_gid)
            fixtures.append((root,base,webroot,storage,state))
        sess=t/'sessions';sess.mkdir(mode=0o700);os.chown(sess,user.pw_uid,user.pw_gid)
        cert=t/'cert.pem';key=t/'key.pem'
        subprocess.run(['openssl','req','-x509','-newkey','rsa:2048','-nodes','-days','1','-subj','/CN=localhost','-addext','subjectAltName=DNS:localhost,IP:127.0.0.1','-keyout',str(key),'-out',str(cert)],check=True,stdout=subprocess.DEVNULL,stderr=subprocess.DEVNULL,start_new_session=True)
        modules={'mpm_prefork':'mpm_prefork_module','authz_core':'authz_core_module','dir':'dir_module','rewrite':'rewrite_module','headers':'headers_module','ssl':'ssl_module','socache_shmcb':'socache_shmcb_module','mime':'mime_module','env':'env_module'}
        if fpm: modules.update({'proxy':'proxy_module','proxy_fcgi':'proxy_fcgi_module'})
        conf=t/'httpd.conf';log=t/'error.log';fpm_server=None;cache_server=None
        text='ServerRoot /etc/apache2\nServerName localhost\n'+''.join(f'LoadModule {mod} /usr/lib/apache2/modules/mod_{name}.so\n' for name,mod in modules.items())
        php_version=subprocess.check_output(['php','-r','echo PHP_MAJOR_VERSION.".".PHP_MINOR_VERSION;'],text=True).strip()
        if php82_ini_drift: assert php_version=='8.2',php_version
        if not fpm:text+=f'LoadModule php_module /usr/lib/apache2/modules/libphp{php_version}.so\n'
        text+=f'PidFile {t}/httpd.pid\nErrorLog {log}\nLogLevel warn\nUser www-data\nGroup www-data\nTypesConfig /etc/mime.types\nServerTokens Prod\n'
        separate_cache=runtime_proof and not fpm
        base_conf=text
        for p in ([tls,plain] if separate_cache else [tls,tls2,plain]):text+=f'Listen 127.0.0.1:{p}\n'
        cache_vhost=None
        for p,dr,secure in [(tls,doc,True),(tls2,doc2,True),(plain,doc,False)]:
            parent=text;text='';text+=f'<VirtualHost 127.0.0.1:{p}>\nServerName localhost\nDocumentRoot "{dr}"\n<Directory "{dr}">\nAllowOverride All\nRequire all granted\n</Directory>\n<FilesMatch "\\.php$">\n'
            if fpm:text+=f'SetHandler "proxy:unix:{t}/fpm.sock|fcgi://localhost"\n</FilesMatch>\n'
            else:
                cache='On' if runtime_proof and p==tls2 else 'Off'
                cache_line='' if active_cache and p!=tls2 else f'php_flag opcache.enable {cache}\n'
                text+=f'SetHandler application/x-httpd-php\n</FilesMatch>\nphp_value session.save_path "{sess}"\n{cache_line}php_value openssl.cafile "{cert}"\n'
            if secure:text+=f'SSLEngine on\nSSLCertificateFile {cert}\nSSLCertificateKeyFile {key}\n'
            text+='</VirtualHost>\n'
            if separate_cache and p==tls2:cache_vhost=text.replace('php_flag opcache.enable On\n','');text=parent
            else:text=parent+text
        if separate_cache:
            cache_conf=t/'cache-httpd.conf';cache_log=t/'cache-error.log'
            # Native runner may ship a global cache-disable ini. Set the cache
            # at startup in this isolated Apache process, never per request.
            cache_scan=t/'cache-ini';cache_scan.mkdir();native_scan=pathlib.Path('/etc/php')/php_version/'apache2/conf.d'
            for ini in sorted(native_scan.glob('*.ini')):shutil.copyfile(ini,cache_scan/ini.name)
            (cache_scan/'zzzz-scm-cache-fixture.ini').write_text('opcache.enable=1\nopcache.preload=\nopcache.file_cache=\nopcache.validate_timestamps=1\nopcache.revalidate_freq=2\n')
            cache_env=os.environ.copy();cache_env['PHP_INI_SCAN_DIR']=str(cache_scan)
            cache_conf.write_text(base_conf.replace(str(t/'httpd.pid'),str(t/'cache-httpd.pid')).replace(str(log),str(cache_log))+f'Listen 127.0.0.1:{tls2}\n'+cache_vhost)
            subprocess.run(['apache2','-f',str(cache_conf),'-t'],check=True,capture_output=True)
        if fpm:
            fc=t/'fpm.conf';fc.write_text(f'''[global]
error_log = {t}/fpm.log
pid = {t}/fpm.pid
daemonize = no
[fixture]
user = www-data
group = www-data
listen = {t}/fpm.sock
listen.owner = www-data
listen.group = www-data
listen.mode = 0660
pm = static
pm.max_children = 5
catch_workers_output = yes
php_admin_flag[opcache.enable] = off
php_admin_value[session.save_path] = {sess}
php_admin_value[openssl.cafile] = {cert}
''')
            binary=f'/usr/sbin/php-fpm{php_version}'
            subprocess.run([binary,'-y',str(fc),'-t'],check=True,capture_output=True)
            fpm_server=subprocess.Popen([binary,'-y',str(fc),'-F'],stdout=subprocess.DEVNULL,stderr=subprocess.DEVNULL,start_new_session=True)
            for _ in range(100):
                if (t/'fpm.sock').is_socket():break
                if fpm_server.poll() is not None:raise AssertionError((t/'fpm.log').read_text())
                time.sleep(.05)
            assert (t/'fpm.sock').is_socket()
        conf.write_text(text)
        subprocess.run(['apache2','-f',str(conf),'-t'],check=True,capture_output=True)
        apache_env=os.environ.copy();cut_control=None;cut_witness=None
        if active_cache:
            # Positive fixture: configure an actual independent cache at startup,
            # never change the host/product ini or temporarily enable the cache.
            active_scan=t/'active-cache-ini';active_scan.mkdir()
            for ini in sorted((pathlib.Path('/etc/php')/php_version/'apache2/conf.d').glob('*.ini')):shutil.copyfile(ini,active_scan/ini.name)
            (active_scan/'zzzz-scm-active-cache-fixture.ini').write_text('opcache.enable=1\nopcache.validate_timestamps=1\nopcache.revalidate_freq=0\nopcache.preload=\nopcache.file_cache=\nopcache.file_cache_only=0\nopcache.enable_file_override=0\nopcache.use_cwd=1\nopcache.restrict_api=\nopcache.file_update_protection=0\n')
            apache_env['PHP_INI_SCAN_DIR']=str(active_scan)
        if cleanup_cut:
            cut_dir=t/'cut-witness';cut_dir.mkdir(mode=0o700);os.chown(cut_dir,user.pw_uid,user.pw_gid)
            cut_control=cut_dir/'control';cut_witness=cut_dir/'witness';so=t/'cut-unlink.so'
            subprocess.run(['cc','-shared','-fPIC','-O2','-Wall','-Wextra','-Werror','-o',str(so),str(repo/'release-ops/tests/first_hop_cut_unlink.c'),'-ldl'],check=True)
            apache_env.update(LD_PRELOAD=str(so),SCM_QA_CUT_CONTROL=str(cut_control),SCM_QA_CUT_WITNESS=str(cut_witness))
        server=subprocess.Popen(['apache2','-f',str(conf),'-DFOREGROUND'],stdout=subprocess.DEVNULL,stderr=subprocess.DEVNULL,start_new_session=True,env=apache_env)
        try:
            if separate_cache:cache_server=subprocess.Popen(['apache2','-f',str(cache_conf),'-DFOREGROUND'],stdout=subprocess.DEVNULL,stderr=subprocess.DEVNULL,start_new_session=True,env=cache_env)
            for _ in range(50):
                try:
                    with socket.create_connection(('127.0.0.1',tls),timeout=.1):break
                except OSError:time.sleep(.1)
            if separate_cache:
                for _ in range(50):
                    try:
                        with socket.create_connection(('127.0.0.1',tls2),timeout=.1):break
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
                r=s.post(url,data=data,timeout=120 if action in ('backup','abort','apply','rollback','handoff') else 10)
                try: j=r.json()
                except ValueError: raise AssertionError((r.status_code,r.text[:300]))
                return r,j
            if database_preflight:
                assert target_cases is not None
                root,base,_,storage,state=fixtures[0]
                url=f'https://127.0.0.1:{tls}{base}/sokna-first-hop.php';s=client()
                if fpm:
                    # Observe the actual FastCGI route variables in the synthetic
                    # vhost, before the pinned source-tree test. No production probe.
                    probe=root/'scm-fixture-route.php';probe.write_text('<?php header("Content-Type: application/json");echo json_encode(array_intersect_key($_SERVER,array_flip(["SCRIPT_NAME","SCRIPT_FILENAME","REQUEST_URI","DOCUMENT_ROOT","PATH_INFO","HTTPS"])));')
                    try:
                        q=s.get(url.rsplit('/',1)[0]+'/scm-fixture-route.php',timeout=10);print('FPM fixture route:',q.status_code,q.text[:1000],flush=True)
                    finally:probe.unlink()
                before=tree(root);statebytes=state.read_bytes()
                check('exact JX host-owned resources present before transition',all(before.get(n)==v['sha256'] for n,v in preserved_runtime.items()))
                # Browser HTML is only a presentation of the same authenticated read-only result.
                if runtime_proof:
                    hs=client();page=hs.get(url,headers={'Accept':'text/html'},timeout=10)
                    check('human first-hop page has exactly one initial action',page.status_code==200 and 'id="transition-form"' in page.text and page.text.count('<button')==1 and 'شروع یا ادامه ارتقا' in page.text)
                    reply=hs.post(url,headers={'Accept':'text/html'},data={'csrf':'0'*64,'password':PASS,'action':'inspect'},timeout=10)
                    check('human response rejects CSRF without changing product',reply.status_code==403 and 'عملیات متوقف شد' in reply.text and before==tree(root) and statebytes==state.read_bytes())
                    token,_=get(hs,url)
                    reply=hs.post(url,headers={'Accept':'text/html'},data={'csrf':token,'password':PASS,'action':'readiness'},timeout=30)
                    readiness_ok=reply.status_code==200 and 'value="prepare"' in reply.text and 'بررسی نصب، بسته و پیش‌نیازها موفق بود' in reply.text and before==tree(root) and statebytes==state.read_bytes()
                    if not readiness_ok:
                        safe_body=re.sub(r'(value=")[^"]+',r'\\1[redacted]',reply.text[:5000])
                        print('FIRST_HOP_READINESS_DIAGNOSTIC',reply.status_code,reply.headers.get('Content-Type'),safe_body,flush=True)
                        try:
                            rr,rj=post(s,url,action='runtime')
                            print('FIRST_HOP_RUNTIME_DIAGNOSTIC',rr.status_code,rj.get('runtime'),rj.get('code'),flush=True)
                        except Exception as diagnostic_error:
                            print('FIRST_HOP_RUNTIME_DIAGNOSTIC_ERROR',type(diagnostic_error).__name__,flush=True)
                    check('authenticated browser inspection exposes clear next step without mutation',readiness_ok)
                    r,j=post(s,url,action='runtime');rt=j.get('runtime',{});runtime_report=rt
                    phpv=tuple(map(int,str(rt.get('php_version','0.0')).split('.')[:2]))
                    check('authenticated real web runtime report',r.status_code==200 and rt.get('qualified') is True and phpv>=(8,2) and rt.get('sapi')==('fpm-fcgi' if fpm else 'apache2handler') and rt.get('opcache_disabled') is (not active_cache) and rt.get('cache_mode')==('validate_every_request' if active_cache else 'disabled') and before==tree(root) and statebytes==state.read_bytes())
                    if php82_ini_drift:check('actual web PHP 8.2 runtime accepted for full transaction',str(rt.get('php_version','')).startswith('8.2.') and rt.get('qualified') is True and rt.get('sapi')=='apache2handler')
                    if active_cache:
                        # Real warmed opcodes, actual production atomic replace
                        # helpers, and a request that ends just after rename.
                        # This fixture is outside the product, not an operator route.
                        cache_dir=doc/'scm-cache-component';cache_dir.mkdir();product=cache_dir/'product';product.mkdir();private=t/'cache-component-private';private.mkdir(mode=0o700)
                        live=product/'cached.php';live.write_text('<?php echo "old-opcode";');old_stamp=int(time.time());os.utime(live,(old_stamp,old_stamp))
                        source=private/'next.php';source.write_text('<?php echo "new-opcode";')
                        rollback=private/'rollback.php';rollback.write_text('<?php echo "restored-opcode";')
                        for d in (cache_dir,product,private,live,source,rollback):os.chown(d,user.pw_uid,user.pw_gid)
                        def php_str(v):return "'"+str(v).replace("'","\\'")+"'"
                        # Keep CI checkout private. Copy the exact component sources into
                        # the disposable fixture, outside the web document root.
                        src=private/'component-src';shutil.copytree(repo/'apps/public/src',src)
                        probe=cache_dir/'probe.php';probe.write_text('<?php declare(strict_types=1);header("Content-Type: application/json");'+''.join('require '+php_str(src/f)+';' for f in ('Emergency/PublicUpdateException.php','Update/PublicUpdatePreflight.php','Update/RoutinePublicUpdateService.php','Recovery/StableRecoveryService.php'))+r'''
$root='''+php_str(product)+r''';$private='''+php_str(private)+r''';$dst=$root.'/cached.php';$r=new \Sokna\PublicEdge\Update\RoutinePublicUpdateService($root,$private,$root.'/unused-trust.json');$a=$_GET['action']??'';clearstatcache(true,$dst);$before=filemtime($dst);$cached=opcache_is_script_cached($dst);
if($a==='replace'){$tx='20261221-000000-0123456789';$reserved=(new ReflectionMethod($r,'transactionTemporaryPath'))->invoke($r,'cached.php',$tx);(new ReflectionMethod($r,'replaceFileWithRetry'))->invoke($r,$private.'/next.php',$dst,420,'apply_replace','cached.php',$tx,$reserved);}
elseif($a==='restore-before-post-invalidation'){$tmp=$root.'/cached.php.scm-fixture';if(!copy($private.'/rollback.php',$tmp))throw new RuntimeException('fixture copy');$active=\Sokna\PublicEdge\Recovery\sr_prepare_code_replacement($tmp,$dst);if(!$active||!rename($tmp,$dst))throw new RuntimeException('fixture rename');/* End this request at the exact pre-invalidation boundary. */}
elseif($a!=='status')throw new RuntimeException('fixture action');clearstatcache(true,$dst);echo json_encode(['before'=>$before,'after'=>filemtime($dst),'cached_before'=>$cached,'policy'=>\Sokna\PublicEdge\Update\PublicUpdatePreflight::codeCachePolicy(),'pid'=>getmypid()],JSON_THROW_ON_ERROR);
''')
                        cbase=f'https://127.0.0.1:{tls}/scm-cache-component';live_url=cbase+'/product/cached.php';probe_url=cbase+'/probe.php'
                        check('real active cache executes original PHP opcode',client().get(live_url,timeout=10).text=='old-opcode')
                        q=client().get(probe_url+'?action=status',timeout=10);status=q.json();check('real old PHP opcode is present in cache',q.status_code==200 and status['cached_before'] and status['policy']['cache_mode']=='validate_every_request')
                        q=client().get(probe_url+'?action=replace',timeout=10);replaced=q.json();check('actual Routine atomic replacement changes same-second PHP cache identity',q.status_code==200 and replaced['cached_before'] and replaced['after']>replaced['before'])
                        check('fresh HTTPS requests execute only replacement PHP',all(client().get(live_url,timeout=10).text=='new-opcode' for _ in range(6)))
                        q=client().get(probe_url+'?action=restore-before-post-invalidation',timeout=10);restored=q.json();check('independent Recovery replacement has distinct timestamp before second invalidation',q.status_code==200 and restored['after']>restored['before'])
                        check('fresh HTTPS executes restored PHP after rename-only request',all(client().get(live_url,timeout=10).text=='restored-opcode' for _ in range(6)))
                        shutil.rmtree(cache_dir);shutil.rmtree(private)
                        check('cache component test never changes product tree or ledger',before==tree(root) and statebytes==state.read_bytes())
                    if not fpm:
                        other,_,_,other_storage,other_state=fixtures[1];other_url=f'https://127.0.0.1:{tls2}/sokna-first-hop.php';sc=client();orig_other=tree(other);orig_other_state=other_state.read_bytes()
                        r,j=post(sc,other_url,action='runtime');rt=j.get('runtime',{})
                        check('actual active OPcache is identified, not accepted',r.status_code==200 and rt.get('sapi')=='apache2handler' and rt.get('opcache_disabled') is False and rt.get('qualified') is False)
                        if not expect_missing_zip:
                            r,j=post(sc,other_url,action='prepare');assert r.status_code==200,(r.status_code,j)
                            r,j=post(sc,other_url,action='preflight');checks={c['check_id']:c for c in j['preflight']['environment']['checks']}
                            check('active OPcache rejected in read-only preflight',r.status_code==409 and checks['first_hop_file_runtime']['status']=='fail' and checks['database_profile']['status']=='unknown')
                            r,j=post(sc,other_url,action='backup');check('unsupported cache cannot open backup journal or marker',r.status_code==409 and j['code']=='public_update_preflight_failed' and not (other_storage/'routine-update-v2/activation.lock').exists() and not (other_storage/'maintenance-v4/public-db-recovery-v1').exists())
                        check('cache rejection preserves source and ledger',orig_other==tree(other) and orig_other_state==other_state.read_bytes())
                r,j=post(s,url,action='preflight',csrf='0'*64);check('preflight CSRF rejected',r.status_code==403 and j['code']=='csrf_invalid')
                r,j=post(s,url,action='preflight',code='wrong');check('preflight credential rejected',r.status_code==403 and j['code']=='access_denied')
                r,j=post(s,url,action='preflight')
                if expect_missing_zip:
                    check('preflight fails before ZIP or DB when ZipArchive unavailable',r.status_code==409 and j['code']=='zip_unavailable')
                    r,j=post(s,url,action='backup');check('backup without ZIP fails closed',r.status_code==409 and j['code']=='zip_unavailable')
                    if handoff:
                        r,j=post(s,url,action='handoff',csrf='0'*64);check('handoff CSRF rejected',r.status_code==403 and j['code']=='csrf_invalid')
                        r,j=post(s,url,action='handoff',code='wrong');check('handoff credential rejected',r.status_code==403 and j['code']=='access_denied')
                        r,j=post(s,url,action='handoff');check('handoff without applied transaction rejected',r.status_code==409 and j['code']=='first_hop_preapply_unqualified')
                    if file_apply and not handoff:
                        r,j=post(s,url,action='apply');check('no application without authenticated prepared transaction',r.status_code==409 and j['code']=='first_hop_preapply_unqualified')
                        # Exercise the actual rule generator and probe on Apache
                        # in Workspace; this is a fixture-only modification, not
                        # execution of the protected activation operation.
                        php=r'''require $argv[1].'/apps/public/src/Update/RoutinePublicUpdateService.php';$r=new \Sokna\PublicEdge\Update\RoutinePublicUpdateService($argv[2],$argv[3],$argv[2].'/resources/update-trust-v1.json');$_SERVER['SCRIPT_NAME']='/public/sokna-first-hop.php';$j=['first_hop_web_fence'=>['token'=>str_repeat('a',48),'base_path'=>'/public']];$m=new ReflectionMethod($r,'firstHopFenceBytes');echo $m->invoke($r,file_get_contents($argv[2].'/.htaccess'),$j);'''
                        ht=root/'.htaccess';orig=ht.read_bytes();fence=subprocess.check_output(['php','-r',php,str(repo),str(root),str(storage)])
                        try:
                            ht.write_bytes(fence)
                            for path in ('/','/index.php','/health','/emergency.php','/recovery.php','/setup/index.php','/setup/api.php','/assets/product-ui.css','/src/Core/Database.php','/.htaccess','/.htaccess.sokna-v2-test'):
                                q=s.get(url.rsplit('/',1)[0]+path,timeout=10);check('real Apache fence '+path,q.status_code==503 and 'SOKNA-FENCE-'+'a'*48 in q.text)
                            get(s,url);check('temporary entry remains accessible while fence active',True)
                            probe=r'''require $argv[1].'/apps/public/src/Update/RoutinePublicUpdateService.php';$r=new \Sokna\PublicEdge\Update\RoutinePublicUpdateService($argv[2],$argv[3],$argv[2].'/resources/update-trust-v1.json');$_SERVER['HTTP_HOST']=$argv[4];$j=['first_hop_web_fence'=>['token'=>str_repeat('a',48),'base_path'=>'/public']];$m=new ReflectionMethod($r,'firstHopProbeFence');$m->invoke($r,'https://'.$argv[4].'/public',$j,['temporary_paths'=>['.htaccess'=>'.htaccess.sokna-v2-test']]);'''
                            subprocess.run(['php','-d','openssl.cafile='+str(cert),'-r',probe,str(repo),str(root),str(storage),f'127.0.0.1:{tls}'],check=True,timeout=60)
                            check('actual PHP TLS self-probe verifies every denied route',True)
                        finally:ht.write_bytes(orig)

                else:
                    check('preflight requires exact prepared stage',r.status_code==409 and j['code']=='first_hop_stage_required')
                    r,j=post(s,url,action='prepare');check('private stage prepared for changed shared wiring',r.status_code==200 and j['preparation']['private_stage_verified'])
                    r,j=post(s,url,action='preflight')
                    if r.status_code!=200:raise AssertionError((r.status_code,j))
                    checks={c['check_id']:c for c in j['preflight']['environment']['checks']}
                    check('actual HTTP preflight accepts only exact temporary route and owner',all(checks[n]['status']=='pass' for n in ('document_root','request_route','https','private_storage','filesystem_atomic')))
                    if runtime_proof:check('first-hop preflight explicitly qualifies the actual SAPI before backup',checks['first_hop_file_runtime']['status']=='pass' and checks['first_hop_file_runtime']['observed']['sapi']==('fpm-fcgi' if fpm else 'apache2handler'))
                    check('actual MariaDB profile, grants, archive key and isolated namespace readiness',all(checks[n]['status']=='pass' for n in ('database_profile','db_backup_key','db_write_grants','db_restore_target')) and checks['database_profile']['observed']['restore_target_mode']=='isolated_namespace')
                    # Exercise the candidate provider and safe PDO classification directly; do not mutate config or invalidate the prepared stage.
                    diagnostic = r'''$root=$argv[1];$storage=$argv[2];$repo=$argv[3];
                    foreach(['src/Core/PublicLifecycleAdmission.php','src/Core/CanonicalJson.php','src/Core/Config.php','src/Core/Database.php','src/Core/ResumablePublicSchema.php','src/Core/Migrations.php','src/Emergency/PublicUpdateException.php','src/Maintenance/MaintenanceException.php','src/Maintenance/PublicMaintenanceStorage.php','src/Backup/PublicDatabaseWriteGate.php','src/Backup/PublicBackupEnvelope.php','src/Backup/ActivationBackupReceipt.php','src/Backup/PublicDatabaseRecovery.php','src/Backup/PublicRestoreNamespace.php','src/Backup/PublicUpdateDbBackupProvider.php','src/Update/PublicUpdatePreflight.php'] as $f)require_once $repo.'/apps/public/'.$f;
                    $raw=require $root.'/config.php';$raw['relay']['secret_encryption_key_base64']='invalid';
                    $config=\Sokna\PublicEdge\Core\Config::fromArray($raw);
                    $provider=\Sokna\PublicEdge\Backup\PublicUpdateDbBackupProvider::fromInstallation($root,$storage,$config);
                    $meta=$provider->inspect(['source_version'=>trim((string)file_get_contents($root.'/VERSION.txt'))]);
                    $m=new ReflectionMethod(\Sokna\PublicEdge\Update\PublicUpdatePreflight::class,'databaseFailureCode');$m->setAccessible(true);
                    $e=new PDOException('Access denied for user fixture_user using password fixture-secret');$e->errorInfo=['28000',1045,'Access denied for user fixture_user'];
                    echo json_encode(['database_ok'=>$meta['ok']??false,'backup_key_verified'=>$meta['backup_key_verified']??null,'write_grants_verified'=>$meta['write_grants_verified']??false,'restore_target_ready'=>$meta['restore_target_ready']??false,'reason_code'=>$m->invoke(null,$e)]);
                    '''
                    diag=json.loads(subprocess.check_output(['php','-r',diagnostic,str(root),str(storage),str(repo)],text=True,timeout=60))
                    check('missing archive key leaves read-only DB profile visible but unqualified',diag['database_ok'] is True and diag['backup_key_verified'] is False and diag['write_grants_verified'] is True and diag['restore_target_ready'] is True)
                    check('PDO failure diagnostics expose only SQLSTATE code',diag['reason_code']=='pdo_sqlstate_28000' and 'fixture-secret' not in json.dumps(diag) and 'fixture_user' not in json.dumps(diag))
                    check('read-only preflight not a verified restore or mutation license',checks['database_profile']['observed']['restore_verified'] is False and j['mutation_authorized'] is False and j['preflight']['mutation_authorized'] is False)
                    # No product/ledger mutation and no backup artifacts created by preflight.
                    check('preflight made no backup or activation journal',not (storage/'maintenance-v4/public-db-recovery-v1').exists() and not (storage/'routine-update-v2/activation.lock').exists())
                    marker=storage/'routine-update-v2/activation.lock'
                    def pairing_exact():
                        script=r'''$root=$argv[1];require $root.'/src/Core/Config.php';require $root.'/src/Core/Database.php';require $root.'/src/Emergency/PublicUpdateException.php';require $root.'/src/Emergency/PairingSecretStore.php';$c=\Sokna\PublicEdge\Core\Config::fromArray(require $root.'/config.php');$db=\Sokna\PublicEdge\Core\Database::connect($c);$pair=new \Sokna\PublicEdge\Emergency\PairingSecretStore($db,$c->string('relay.secret_encryption_key_base64'));if($pair->secret('fixture-installation')!==str_repeat('P',48))exit(2);echo hash('sha256',(string)$db->query("SELECT secret_ciphertext FROM installation_pairing_secrets WHERE installation_id='fixture-installation'")->fetchColumn());'''
                        return subprocess.check_output(['php','-r',script,str(root)],text=True,timeout=30)==pairing_sha
                    r,j=post(s,url,action='backup')
                    if r.status_code!=200:raise AssertionError((r.status_code,j))
                    result=j['result'];tx=result['transaction_id'];rid=result['recovery_id'];opened=state.read_bytes();journal=json.loads(opened)['activation_journal']
                    check('HTTPS real journal-bound backup and restore verified',result['backup_verified'] is True and result['restore_verified'] is True and journal['lab_db_backup_verified'] is True and journal['phase']=='db_backup_prepare')
                    recovery=storage/'routine-update-v2/recovery-points'/rid
                    check('exact JX ledger and protected recovery entry preimages retained', (recovery/'origin-state.json').read_bytes()==statebytes and hashlib.sha256((recovery/'manifest.json').read_bytes()).hexdigest()==journal['recovery_owner_manifest_sha256'] and all((recovery/'payload'/p).read_bytes()==(root/p).read_bytes() for p in ('.htaccess','recovery.php','src/Recovery/StableRecoveryService.php')))
                    recovery_manifest=json.loads((recovery/'manifest.json').read_bytes());origin_proof=recovery_manifest['first_hop_v1']['origin']
                    check('recovery digest and origin binding retain all three JX resources',recovery_manifest['managed_tree_sha256']==origin_proof['raw_legacy_tree_sha256'] and all(origin_proof['preserved_runtime_files'].get(n)==v['sha256'] for n,v in preserved_runtime.items()))
                    if php82_ini_drift:
                        # Runtime INI is excluded from differential writes; the
                        # preimage digest, not a mutable backup entry, binds it.
                        manifest=json.loads((recovery/'manifest.json').read_bytes())
                        with zipfile.ZipFile(origin) as z: origin_reference=json.loads(z.read('tools/clean-install-identity-v1.json'))
                        legacy={row['path']:before[row['path']] for row in origin_reference['files']}
                        legacy['.user.ini']=before['.user.ini']
                        digest=hashlib.sha256(b''.join(k.encode()+b'\0'+v.encode()+b'\n' for k,v in sorted(legacy.items()))).hexdigest()
                        proof=manifest['first_hop_v1']['origin']
                        check('raw legacy recovery identity binds unchanged host INI',proof['legacy_ini_added_after_commit'] is True and proof['raw_legacy_tree_sha256']==digest==manifest['managed_tree_sha256'] and not (recovery/'payload/.user.ini').exists() and tree(root)['.user.ini']==before['.user.ini'])
                    check('real backup receipt and owned marker retained', (storage/'maintenance-v4/public-db-recovery-v1'/f'{tx}.receipt').is_file() and json.loads(marker.read_text())['transaction_id']==tx)
                    check('preapply product untouched and original identity retained',before==tree(root) and all(json.loads(opened)[k]==json.loads(statebytes)[k] for k in ('active_version','active_product_tree_sha256','active_managed_tree_sha256')))
                    if handoff:
                        r,j=post(s,url,action='handoff');check('unapplied transaction cannot hand off',r.status_code==409 and j['code']=='first_hop_handoff_unqualified')
                        r,j=post(s,url,action='apply');assert r.status_code==200,(r.status_code,j)
                        r,j=post(s,url,action='handoff',csrf='0'*64);check('handoff CSRF rejected',r.status_code==403 and j['code']=='csrf_invalid')
                        r,j=post(s,url,action='handoff',code='wrong');check('handoff credential rejected',r.status_code==403 and j['code']=='access_denied')
                        r,j=post(s,url,action='handoff');assert r.status_code==200,(r.status_code,j,state.read_text()[-3000:])
                        hs=json.loads(state.read_text());check('handoff pending keeps owner marker and original active ledger',hs['activation_journal']['phase']=='pending_external_verification' and hs['pending_verification']['transaction_id']==tx and hs['active_version']==VERSION and marker.exists() and (root/'sokna-first-hop.php').is_file())
                        r,j=post(s,url,action='handoff');check('handoff repeat idempotent',r.status_code==200 and hs==json.loads(state.read_text()))
                        q=s.get(url.rsplit('/',1)[0]+'/menu',timeout=10);check('ordinary app route remains fenced by existing marker',q.status_code==503)
                        q=s.get(url.rsplit('/',1)[0]+'/recovery.php',timeout=10);check('independent recovery does not select historical owner during first-hop handoff',q.status_code==503 and hs==json.loads(state.read_text()) and marker.exists())
                        r,j=post(s,url,action='rollback');assert r.status_code==200,(r.status_code,j)
                        check('authenticated handoff rollback restores original bytes',before==tree(root) and statebytes==state.read_bytes() and not marker.exists())
                        if php82_ini_drift: check('host INI exact after rollback',tree(root)['.user.ini']==before['.user.ini'])
                        r,j=post(s,url,action='backup');assert r.status_code==200,(r.status_code,j)
                        r,j=post(s,url,action='apply');assert r.status_code==200,(r.status_code,j)
                        r,j=post(s,url,action='handoff');assert r.status_code==200,(r.status_code,j)
                        exp=json.loads((target_cases/'expectations.json').read_text());target=exp['target_version'];target_tree=exp['target_fpm_handler_tree' if fpm else 'target_raw_handler_tree'];pending=json.loads(state.read_text())
                        console=url.rsplit('/',1)[0]+'/emergency.php?ui=managed';normal=client()
                        deadline=time.monotonic()+30
                        while True:
                            page=normal.get(console,timeout=10)
                            if page.status_code==200:break
                            if page.status_code not in (502,503,504) or time.monotonic()>=deadline:
                                raise AssertionError(('installed Emergency did not converge after handoff response',page.status_code,page.text[:500]))
                            time.sleep(1.5)
                        check('installed Emergency becomes reachable after handoff releases lifecycle lease',page.status_code==200 and 'id="emergency_password"' in page.text)
                        direct=normal.get(url.rsplit('/',1)[0]+'/emergency-next.php',timeout=10)
                        check('side-by-side Emergency remains blocked from direct access',direct.status_code in (403,404))
                        csrf=re.search(r'name="csrf" value="([a-f0-9]+)"',page.text).group(1)
                        denied=normal.post(console+'&action=commit',data={'csrf':csrf,'confirmation':'commit'},timeout=30)
                        check('unauthenticated installed Commit cannot change ledger',json.loads(state.read_text())==pending and marker.exists())
                        login_deadline=time.monotonic()+45
                        while True:
                            page=normal.post(console+'&action=login',data={'csrf':csrf,'emergency_password':PASS},timeout=30)
                            if page.status_code==200:break
                            if page.status_code not in (502,503,504) or time.monotonic()>=login_deadline:
                                raise AssertionError(('managed login did not converge after a fresh owner view',page.status_code,page.text[:500]))
                            time.sleep(1.5)
                            page=normal.get(console,timeout=30)
                            while page.status_code in (502,503,504) and time.monotonic()<login_deadline:
                                time.sleep(1.5);page=normal.get(console,timeout=30)
                            if page.status_code!=200:
                                raise AssertionError(('managed owner GET failed while reconciling login',page.status_code,page.text[:500]))
                            if 'id="emergency_password"' not in page.text:
                                break
                            csrf=re.search(r'name="csrf" value="([a-f0-9]+)"',page.text).group(1)
                        assert page.status_code==200,(page.status_code,page.text[:500])
                        csrf=re.search(r'name="csrf" value="([a-f0-9]+)"',page.text).group(1)
                        form=re.search(r'<form[^>]+action="\?ui=managed&amp;action=commit"[^>]*>.*?</form>',page.text,re.S);assert form, page.text[-1500:]
                        check('existing managed Emergency offers Commit',not re.search(r'<button[^>]*disabled',form.group(0)))
                        bad=normal.post(console+'&action=commit',data={'csrf':'0'*48,'confirmation':'commit'},timeout=30)
                        check('installed Commit CSRF rejected',json.loads(state.read_text())==pending and marker.exists())
                        changed=root/'assets/product-ui.css';saved=changed.read_bytes();changed.write_bytes(saved+b'\n/* fixture tamper */\n')
                        try:
                            denied=normal.post(console+'&action=commit',data={'csrf':csrf,'confirmation':'commit'},timeout=60)
                            check('installed Commit rejects target drift and retains launcher',json.loads(state.read_text())==pending and marker.exists() and (root/'sokna-first-hop.php').exists())
                        finally:changed.write_bytes(saved)
                        if cleanup_cut:
                            def cut_commit(path,point):
                                nonlocal normal,csrf
                                cut_witness.unlink(missing_ok=True);cut_control.write_text(point+'\n'+str(path));cut_control.chmod(0o644)
                                err=[]
                                def send():
                                    try:normal.post(console+'&action=commit',data={'csrf':csrf,'confirmation':'commit'},timeout=45)
                                    except requests.RequestException as e:err.append(type(e).__name__)
                                thread=threading.Thread(target=send,daemon=True);thread.start();pid=None
                                try:
                                    until=time.monotonic()+40
                                    while time.monotonic()<until:
                                        if cut_witness.is_file():
                                            v=cut_witness.read_text().strip()
                                            if v.isdigit():
                                                candidate=int(v);children=pathlib.Path(f'/proc/{server.pid}/task/{server.pid}/children').read_text().split()
                                                status=pathlib.Path(f'/proc/{candidate}/status').read_text()
                                                if str(candidate) in children and re.search(r'^State:\s*T',status,re.M):pid=candidate;break
                                        if not thread.is_alive():break
                                        time.sleep(.005)
                                    assert pid is not None,('no exact native unlink cut',point,str(path),state.read_text()[-1200:],log.read_text()[-1200:])
                                    os.kill(pid,signal.SIGKILL)
                                finally:cut_control.unlink(missing_ok=True)
                                thread.join(timeout=10);assert not thread.is_alive()
                                # New authenticated request, not replay of the dead worker/session.
                                normal=client();page=normal.get(console,timeout=30);csrf=re.search(r'name="csrf" value="([a-f0-9]+)"',page.text).group(1)
                                page=normal.post(console+'&action=login',data={'csrf':csrf,'emergency_password':PASS},timeout=30);assert page.status_code==200
                                csrf=re.search(r'name="csrf" value="([a-f0-9]+)"',page.text).group(1)
                            launcher_path=root/'sokna-first-hop.php'
                            cut_commit(launcher_path,'before');st=json.loads(state.read_text())
                            check('actual worker killed before launcher deletion',st['activation_journal']['phase']=='first_hop_cleanup' and launcher_path.exists() and marker.exists() and st['active_version']==VERSION)
                            cut_commit(launcher_path,'after');st=json.loads(state.read_text())
                            check('actual worker killed after launcher deletion',st['activation_journal']['phase']=='first_hop_cleanup' and not launcher_path.exists() and marker.exists() and st['active_version']==VERSION)
                            cut_commit(marker,'before');st=json.loads(state.read_text())
                            check('actual worker killed after committed ledger before marker release',st['active_version']==target and st['activation_journal'] is None and st.get('lab_db_backup_unlock_tx') and marker.exists() and not launcher_path.exists())
                            cut_commit(marker,'after');st=json.loads(state.read_text())
                            check('actual worker killed after marker deletion before final receipt clear',st['active_version']==target and st.get('lab_db_backup_unlock_tx') and not marker.exists() and not launcher_path.exists())
                        page=normal.post(console+'&action=commit',data={'csrf':csrf,'confirmation':'commit'},timeout=120)
                        final=json.loads(state.read_text())
                        if final.get('active_version')!=target or marker.exists():
                            errors=re.findall(r'<(?:div|p)[^>]*class="error"[^>]*>.*?</(?:div|p)>',page.text,re.S)
                            raise AssertionError(('installed Commit did not finish',page.status_code,errors[:3],final.get('activation_journal',{}).get('phase') if final.get('activation_journal') else None,log.read_text()[-2000:]))
                        check('real installed owner commits exact target and removes launcher',final['active_version']==target and final['previous_version']==VERSION and final['active_product_tree_sha256']==target_tree and final['pending_verification'] is None and final['activation_journal'] is None and final['staged'] is None and not marker.exists() and not (root/'sokna-first-hop.php').exists())
                        check('first-hop commit preserves all JX host-owned resources byte-for-byte',all(tree(root).get(n)==v['sha256'] for n,v in preserved_runtime.items()))
                        check('first-hop preserves exact encrypted pairing and usable secret',pairing_exact())
                        check('retained Recovery implementation pin exact',final['active_recovery_sha256']==hashlib.sha256((root/'src/Recovery/StableRecoveryService.php').read_bytes()).hexdigest() and final['lkg_recovery_id']=='')
                        check('original installation config and identity preserved',all(tree(root)[n]==before[n] for n in ('config.php','install.lock','emergency.php')))
                        check('commit health has no pending migrations or maintenance',not final.get('lab_db_backup_unlock_tx') and not final.get('lab_db_backup_unlock') and final['db_forward_fence'] is None)
                        q=normal.get(url.rsplit('/',1)[0]+'/health',timeout=30);assert q.status_code==200,(q.status_code,q.text[:500]);h=q.json()
                        check('fresh actual public health after reopening',h['ok'] and h['version']==target and h['database']=='ready' and h['pending_migrations']==0 and h['routine_update']['active_version']==target and not h['routine_update']['pending_verification'])
                        q=normal.get(url,timeout=10);check('temporary entry no longer executable',not (root/'sokna-first-hop.php').exists() and q.status_code in (404,403))
                        # Prove the exact committed Recovery owner can load its
                        # retained copy and repair one corrupted live file.
                        repair=root/'src/Recovery/StableRecoveryService.php';good=repair.read_bytes();committed=state.read_bytes();recover_url=url.rsplit('/',1)[0]+'/recovery.php';rescue=client()
                        repair.write_bytes(b'<?php invalid fixture;')
                        page=rescue.get(recover_url,timeout=30);assert page.status_code==200,(page.status_code,page.text[:500])
                        token=re.search(r'name="csrf" value="([a-f0-9]+)"',page.text).group(1)
                        page=rescue.post(recover_url+'?action=login',data={'csrf':token,'password':PASS},timeout=30);assert page.status_code==200 and '?action=repair' in page.text,(page.status_code,page.text[:500])
                        token=re.search(r'name="csrf" value="([a-f0-9]+)"',page.text).group(1)
                        page=rescue.post(recover_url+'?action=repair',data={'csrf':token,'confirm':'REPAIR'},timeout=30);repair_ok=page.status_code==200 and repair.read_bytes()==good and state.read_bytes()==committed and not marker.exists()
                        if not repair_ok:
                            safe_repair=re.sub(r'value="[^"]+"','value="[redacted]"',page.text[:5000])
                            print('RECOVERY_REPAIR_DIAGNOSTIC',page.status_code,safe_repair,flush=True)
                        check('independent exact repair from committed first-hop stage',repair_ok)
                        check('independent recovery retains exact JX host-owned resources',all(hashlib.sha256((root/n).read_bytes()).hexdigest()==v['sha256'] for n,v in preserved_runtime.items()))
                        if not (foundation_transition or operator_hash_transition):
                            # No first-hop route or special owner is used by this
                            # real subsequent update. Upload the ordinary full ZIP.
                            successor=exp['successor'];sp=target_cases/'qa-successor.zip';assert hashlib.sha256(sp.read_bytes()).hexdigest()==successor['package_sha256']
                            if local_successor:
                                # Exact existing signed Local wire protocol and
                                # encrypted fixture pairing, through real HTTPS.
                                lc=client()
                                def local(action,body,valid=True):
                                    path='/api/v1/local/update/'+action
                                    raw=json.dumps(body|{'authority_epoch':1},separators=(',',':')).encode()
                                    timestamp=str(int(time.time()));nonce=os.urandom(16).hex()
                                    signed='\n'.join(('sokna-relay-v1','POST',path,timestamp,nonce,hashlib.sha256(raw).hexdigest())).encode()
                                    signature=hmac.new(b'P'*48,signed,hashlib.sha256).hexdigest() if valid else '0'*64
                                    return lc.post(url.rsplit('/',1)[0]+path,data=raw,headers={'Content-Type':'application/json','X-Sokna-Installation':'fixture-installation','X-Sokna-Timestamp':timestamp,'X-Sokna-Nonce':nonce,'X-Sokna-Signature':signature},timeout=120)
                                frozen=state.read_bytes()
                                q=local('v3/upload/start',{'sha256':successor['package_sha256'],'size_bytes':sp.stat().st_size},False)
                                check('Local wrong pairing signature denied without updater mutation',q.status_code==401 and state.read_bytes()==frozen)
                                q=local('status',{});assert q.status_code==200,(q.status_code,q.text[-1000:])
                                check('Local discovers guarded v3 and exact committed target',q.json()['protocols']['public_multi_baseline_exact_v1'] and q.json()['routine_update']['active_version']==target)
                                q=local('v3/upload/start',{'sha256':successor['package_sha256'],'size_bytes':sp.stat().st_size});assert q.status_code==200,(q.status_code,q.text[-1000:]);upload=q.json()['upload'];uid=upload['upload_id'];offset=upload['received_bytes'];assert offset==0
                                with sp.open('rb') as f:
                                    while chunk:=f.read(262144):
                                        q=local('v3/upload/chunk',{'upload_id':uid,'offset':offset,'chunk_base64':base64.b64encode(chunk).decode(),'chunk_sha256':hashlib.sha256(chunk).hexdigest()})
                                        assert q.status_code==200,(q.status_code,q.text[-1000:]);offset+=len(chunk);assert q.json()['upload']['received_bytes']==offset
                                check('Local signed chunk transport transfers exact successor',offset==sp.stat().st_size and q.json()['upload']['complete'])
                                page=local('v3/upload/finish',{'upload_id':uid});assert page.status_code==200,(page.status_code,page.text[-1000:])
                            else:
                                page=normal.get(console,timeout=30);csrf=re.search(r'name="csrf" value="([a-f0-9]+)"',page.text).group(1)
                                with sp.open('rb') as f:page=normal.post(console+'&action=stage',data={'csrf':csrf},files={'package':('qa-successor.zip',f,'application/zip')},timeout=120)
                            staged=json.loads(state.read_text()).get('staged');assert isinstance(staged,dict),(page.status_code,page.text[-2000:]);check('ordinary successor ZIP stage binds exact committed source',staged['version']==successor['version'] and staged['package_sha256']==successor['package_sha256'] and staged['base_version']==target and staged['base_tree_sha256']==target_tree and 'first_hop_v1' not in staged)
                            if local_successor:
                                page=local('v3/activate',{});assert page.status_code==200,(page.status_code,page.text[-1000:])
                            else:
                                csrf=re.search(r'name="csrf" value="([a-f0-9]+)"',page.text).group(1);page=normal.post(console+'&action=activate',data={'csrf':csrf,'confirmation':'activate'},timeout=120)
                            next_state=json.loads(state.read_text());assert isinstance(next_state.get('pending_verification'),dict),(page.status_code,page.text[-2000:],log.read_text()[-2000:]);check('ordinary successor activates with shared journal and DB backup',next_state['pending_verification']['version']==successor['version'] and next_state['activation_journal']['lab_db_backup_verified'] and marker.exists() and 'first_hop_v1' not in next_state['activation_journal'])
                            if local_successor:
                                q=lc.get(url.rsplit('/',1)[0]+'/health',timeout=30);h=q.json()
                                check('Local verifies actual target health before signed Commit',q.status_code==200 and h['ok'] and h['database']=='ready' and h['version']==successor['version'] and h['routine_update']['pending_verification'])
                                page=local('v3/commit',{});assert page.status_code==200,(page.status_code,page.text[-1000:])
                            else:
                                csrf=re.search(r'name="csrf" value="([a-f0-9]+)"',page.text).group(1);page=normal.post(console+'&action=commit',data={'csrf':csrf,'confirmation':'commit'},timeout=120)
                            next_state=json.loads(state.read_text());assert next_state.get('active_version')==successor['version'],(page.status_code,page.text[-2000:],log.read_text()[-2000:]);check('ordinary successor commits exact new raw tree',next_state['previous_version']==target and next_state['active_product_tree_sha256']==successor['target_fpm_handler_tree' if fpm else 'target_raw_handler_tree'] and next_state['pending_verification'] is None and next_state['activation_journal'] is None and next_state['staged'] is None and not marker.exists())
                            q=normal.get(url.rsplit('/',1)[0]+'/health',timeout=30);h=q.json();check('ordinary successor fresh health and original installation identity',q.status_code==200 and h['ok'] and h['database']=='ready' and h['version']==successor['version'] and h['pending_migrations']==0 and all(tree(root)[n]==before[n] for n in ('config.php','install.lock','emergency.php')) and all(tree(root).get(n)==v['sha256'] for n,v in preserved_runtime.items()))
                            check('successor has actual additive schema and applied exact catalog',h['applied_migrations']==14 and h['catalog_migrations']==14 and next_state['last_db_forward_commit']['version']==successor['version'])
                            page=normal.get(console,timeout=30);check('new Routine and managed Emergency executable behavior',page.status_code==200 and 'qa_successor_routine_contract' in page.text and 'qa_successor_emergency_contract' in page.text)
                            page=rescue.get(recover_url,timeout=30);check('new exact Recovery implementation actually executes',page.status_code==200 and 'qa_successor_recovery_contract' in page.text and next_state['active_recovery_sha256']==hashlib.sha256(repair.read_bytes()).hexdigest())
                            check('functional successor preserves exact encrypted pairing and usable secret',pairing_exact())
                            script=r'''$r=$argv[1];require $r.'/src/Maintenance/MaintenanceException.php';require $r.'/src/Maintenance/PublicMaintenanceStorage.php';require $r.'/src/Maintenance/PublicMaintenanceKernel.php';$s=new \Sokna\PublicEdge\Maintenance\PublicMaintenanceStorage($r,$argv[2],$argv[3]);$k=new \Sokna\PublicEdge\Maintenance\PublicMaintenanceKernel($r,$s);echo json_encode($k->health(),JSON_THROW_ON_ERROR);'''
                            mh=json.loads(subprocess.check_output(['php','-r',script,str(root),str(storage),str(doc)],text=True,timeout=30));check('successor installed Maintenance kernel executes its updated protocol',mh['protocol_minor']==5 and mh['public_version']==successor['version'] and mh['storage']['ready'])
                            check('functional successor preserves immutable independent loaders',all(tree(root)[n]==before[n] for n in ('emergency.php','src/Emergency/EmergencyAccessService.php','src/Emergency/PairingSecretStore.php','src/Emergency/PublicUpdateException.php')))
                        if foundation_transition or operator_hash_transition:
                            # Disposable publisher genesis ONLY. This is not a release signer or
                            # provisioning of an operational installation. Keys stay in process memory.
                            import prepare_first_hop_target as producer
                            H=producer.H;J=producer.J;digest=producer.tree
                            trust_path='resources/update-trust-v1.json'
                            def stable(n):return n in ('emergency.php',trust_path,*producer.PRESERVED_RUNTIME_FILES) or n.startswith('src/Emergency/')
                            def protected(n):return stable(n) or n=='recovery.php' or n.startswith('src/Recovery/')
                            def source_files():
                                d={}
                                for path in root.rglob('*'):
                                    if not path.is_file():continue
                                    n=path.relative_to(root).as_posix()
                                    if n.lower() in ('config.php','install.lock','php.ini','.user.ini') or n in ('README.md','manifest.json') or n.startswith(('storage/','tools/','Q3_P1_')):continue
                                    d[n]=path.read_bytes()
                                return d
                            def managed(d):return {n:b for n,b in d.items() if not stable(n)}
                            def protected_files(d):return {n:b for n,b in d.items() if protected(n)}
                            def signed(raw,i):
                                # Send keys over anonymous stdin, not command-line arguments, logs or files.
                                data=json.dumps([base64.b64encode(raw).decode(),ks[i][1],ks[i+1][1]])
                                sig=json.loads(subprocess.check_output(['php','-r','$a=json_decode(stream_get_contents(STDIN),true);$m=base64_decode($a[0]);echo json_encode([base64_encode(sodium_crypto_sign_detached($m,base64_decode($a[1]))),base64_encode(sodium_crypto_sign_detached($m,base64_decode($a[2])))]);'],input=data,text=True))
                                return J({'algorithm':'ed25519','key_id':'fixture-key-'+str(i+1),'signature_base64':sig[0],'next_key_id':'fixture-key-'+str(i+2),'next_signature_base64':sig[1]})
                            origin=source_files();gs=json.loads(state.read_text())
                            check('foundation successor retains exact JX host-owned resources',all(H(origin[n])==expected['preserved_runtime_files'][n]['sha256'] for n in producer.PRESERVED_RUNTIME_FILES))
                            if operator_hash_transition:
                                check('first-hop commits without introducing publisher trust',trust_path not in origin and 'active_foundation_v1' not in gs and digest(managed(origin))==gs['active_product_tree_sha256'])
                                with zipfile.ZipFile(target_cases/'valid/qa-target.zip') as z: canonical_ht=z.read('payload/.htaccess')
                            else:
                                check('first-hop commits exact fixture genesis without direct trust or ledger writes',origin[trust_path]==trust(0) and digest(managed(origin))==gs['active_product_tree_sha256'] and gs['active_foundation_v1']=={'epoch':1,'key_id':'fixture-key-1','trust_sha256':H(origin[trust_path]),'protected_tree_sha256':digest(protected_files(origin))} and gs['publisher_genesis_evidence_v1']=={k:genesis[k] for k in ('source_commit','approval_receipt_sha256','package_sha256')})
                                # Ordinary successor contains a protected Recovery change, which must
                                # now be rejected because the committed genesis already exists.
                                page=normal.get(console,timeout=30);csrf=re.search(r'name="csrf" value="([a-f0-9]+)"',page.text).group(1)
                                with (target_cases/'qa-successor.zip').open('rb') as f:page=normal.post(console+'&action=stage',data={'csrf':csrf},files={'package':('qa-successor.zip',f,'application/zip')},timeout=120)
                                check('ordinary protected change rejected after first-hop genesis',source_files()==origin and json.loads(state.read_text())==gs and not marker.exists())
                            def require_page(page,cond,what):
                                if not cond:
                                    errors=re.findall(r'<(?:div|p)[^>]*class="error"[^>]*>.*?</(?:div|p)>',page.text,re.S)
                                    raise AssertionError((what,page.status_code,errors[:4],page.text[-700:],log.read_text()[-2500:]))
                            for i in range(2):
                                origin=source_files();st=json.loads(state.read_text());old_state=state.read_bytes();dest=origin.copy();next_codes={'3.0.0-g3.6-workspace.38f':('38g','38h'),'3.0.0-g3.6-workspace.38e':('38f','38g'),'3.0.0-g3.6-workspace.38d':('38e','38f'),'3.0.0-g3.6-workspace.38c':('38d','38e'),'3.0.0-g3.6-workspace.37z':('38c','38d'),'3.0.0-g3.6-workspace.37y':('38a','38b'),'3.0.0-g3.6-workspace.37u':('37w','37x'),'3.0.0-g3.6-workspace.37q':('37s','37t'),'3.0.0-g3.6-workspace.37m':('37o','37p')};v=('3.1.1-g3.6-workspace.'+('38j','38k')[i] if target=='3.1.1-g3.6-workspace.38i' else '3.1.0-g3.6-workspace.'+('38i','38j')[i] if target=='3.1.0-g3.6-workspace.38h' else '3.0.0-g3.6-workspace.'+next_codes.get(target,('36q','36r'))[i])+'-signed-owner-qa'
                                dest['VERSION.txt']=(v+'\n').encode()
                                if not operator_hash_transition: dest[trust_path]=trust(i+1)
                                # Executable protected changes: verify the independent loader,
                                # AccessService and Recovery entry really run the new generation.
                                tag=str(i+2).encode();oldtag=str(i+1).encode();a='src/Emergency/EmergencyAccessService.php'
                                if i==0:
                                    anchor=b'final class EmergencyAccessService\n{';assert dest[a].count(anchor)==1;dest[a]=dest[a].replace(anchor,anchor+b"\n    public static function qaPublisherGeneration():string{return '2';}\n")
                                    anchor=b"require_once $root.'/src/Emergency/EmergencyAccessService.php';";assert dest['emergency.php'].count(anchor)==1;dest['emergency.php']=dest['emergency.php'].replace(anchor,anchor+b"\nheader('X-Sokna-QA-Foundation: '.\\Sokna\\PublicEdge\\Emergency\\EmergencyAccessService::qaPublisherGeneration());")
                                    anchor=b'declare(strict_types=1);';assert dest['recovery.php'].count(anchor)==1;dest['recovery.php']=dest['recovery.php'].replace(anchor,anchor+b"\nheader('X-Sokna-QA-Recovery: 2');")
                                else:
                                    dest[a]=dest[a].replace(b"qaPublisherGeneration():string{return '2';}",b"qaPublisherGeneration():string{return '3';}");dest['recovery.php']=dest['recovery.php'].replace(b'X-Sokna-QA-Recovery: 2',b'X-Sokna-QA-Recovery: 3')
                                a='src/Recovery/StableRecoveryService.php';anchor=b"'format'=>'sokna-stable-recovery-snapshot-v1'," if i==0 else b"'qa_successor_recovery_contract'=>'signed-2',";assert dest[a].count(anchor)==1;dest[a]=dest[a].replace(anchor,(anchor if i==0 else b'')+b"'qa_successor_recovery_contract'=>'signed-"+tag+b"',")
                                a='src/Update/emergency-owner-v1.json';o=json.loads(dest[a]);o['release_version']=v;dest[a]=J(o)
                                a='resources/release-identity-v1.json';o=json.loads(dest[a]);o['version']=v;o['release_set_id']='scm-qa-signed-owner-'+tag.decode();o['baseline']['source_versions']=[st['active_version']];ex=set(o['source']['digest_excludes']);md=managed(dest);o['source'].update(canonical_tree_sha256=producer.canon(md,ex),canonical_file_count=len(set(md)-ex),managed_file_count=len(md));dest[a]=J(o)
                                a='resources/build-provenance.json';bp=json.loads(dest[a]);bp.update(version=v,release_set_id=o['release_set_id'],consolidated_source_sha256=o['source']['canonical_tree_sha256'],scope='disposable signed owner fixture only');dest[a]=J(bp)
                                if operator_hash_transition:
                                    payload=dest.copy();payload['.htaccess']=canonical_ht;canonical_origin=origin.copy();canonical_origin['.htaccess']=canonical_ht
                                    m={'format':'sokna-component-package-v1','schema_version':1,'component':'public-edge','version':v,'target_managed_tree_sha256':digest(managed(payload)),'files':producer.rows(payload),'contracts':{'local_public_contract':1,'public_managed_tree_policy':'sokna-public-runtime-excluded-v1'},'foundation_transition_v1':{'authority_mode':'operator_hash_v1','source_version':st['active_version'],'source_product_tree_sha256':digest(managed(canonical_origin)),'source_protected_tree_sha256':digest(protected_files(origin)),'target_protected_tree_sha256':digest(protected_files(dest)),'host_handler_policy':'sokna-public-host-handler-v1','product_htaccess_base64':base64.b64encode(canonical_ht).decode(),'source_commit':'a'*40,'issued_at':int(time.time())-10,'expires_at':int(time.time())+3600}}
                                    raw=J(m);package=t/('operator-owner-'+tag.decode()+'.zip');pin=producer.pack(package,{'manifest.json':raw}|{'payload/'+n:b for n,b in payload.items()})
                                else:
                                    f=st['active_foundation_v1'];m={'format':'sokna-component-package-v1','schema_version':1,'component':'public-edge','version':v,'target_managed_tree_sha256':digest(managed(dest)),'files':producer.rows(dest),'contracts':{'local_public_contract':1,'public_managed_tree_policy':'sokna-public-runtime-excluded-v1'},'foundation_transition_v1':{'source_version':st['active_version'],'source_product_tree_sha256':st['active_product_tree_sha256'],'source_protected_tree_sha256':f['protected_tree_sha256'],'source_trust_sha256':f['trust_sha256'],'source_epoch':i+1,'target_epoch':i+2,'target_trust_sha256':H(dest[trust_path]),'target_protected_tree_sha256':digest(protected_files(dest)),'source_commit':'a'*40,'issued_at':int(time.time())-10,'expires_at':int(time.time())+3600}}
                                    raw=J(m);package=t/('signed-owner-'+tag.decode()+'.zip');pin=producer.pack(package,{'manifest.json':raw,'signature.json':signed(raw,i)}|{'payload/'+n:b for n,b in dest.items()})
                                def admit():
                                    page=normal.get(console,timeout=30);csrf=re.search(r'name="csrf" value="([a-f0-9]+)"',page.text).group(1)
                                    fields={'csrf':csrf,'foundation_transition':'1'}
                                    if operator_hash_transition:fields['approved_package_sha256']=pin
                                    with package.open('rb') as f:page=normal.post(console+'&action=stage',data=fields,files={'package':('owner.zip',f,'application/zip')},timeout=120)
                                    j=json.loads(state.read_text()).get('activation_journal');require_page(page,isinstance(j,dict) and 'foundation_v1' in j,'signed normal upload');check(('operator hash owner ' if operator_hash_transition else 'signed owner ')+tag.decode()+' creates one durable authenticated transaction',j['phase']=='db_backup_prepare' and marker.exists() and (root/'sokna-first-hop.php').is_file() and H((root/'sokna-first-hop.php').read_bytes())==j['foundation_launcher_sha256'])
                                def actions():
                                    owner=client();r,j=post(owner,url,action='backup');assert r.status_code==200,(r.status_code,j,log.read_text()[-2500:]);check(('operator hash owner ' if operator_hash_transition else 'signed owner ')+tag.decode()+' verified real database backup',j['result']['backup_verified'] and json.loads(state.read_text())['activation_journal']['lab_db_backup_verified'])
                                    r,j=post(owner,url,action='apply');assert r.status_code==200,(r.status_code,j,log.read_text()[-2500:]);check(('operator hash owner ' if operator_hash_transition else 'signed owner ')+tag.decode()+' actually replaces protected bytes under fence',marker.exists() and (not (root/trust_path).exists() if operator_hash_transition else (root/trust_path).read_bytes()==dest[trust_path]) and all((root/n).read_bytes()==b for n,b in protected_files(dest).items()))
                                    r,j=post(owner,url,action='handoff');assert r.status_code==200,(r.status_code,j,log.read_text()[-2500:]);check(('operator hash owner ' if operator_hash_transition else 'signed owner ')+tag.decode()+' hands off exact target with writers locked',j['result']['target_ready_for_installed_owner'] and marker.exists())
                                    return owner
                                if operator_hash_transition and i==0:
                                    for badpin in ('','0'*64):
                                        page=normal.get(console,timeout=30);csrf=re.search(r'name="csrf" value="([a-f0-9]+)"',page.text).group(1)
                                        with package.open('rb') as f:page=normal.post(console+'&action=stage',data={'csrf':csrf,'foundation_transition':'1','approved_package_sha256':badpin},files={'package':('owner.zip',f,'application/zip')},timeout=120)
                                        check('operator upload rejects missing/wrong independent SHA '+str(bool(badpin)),state.read_bytes()==old_state and source_files()==origin and not marker.exists())
                                admit();owner=actions()
                                if i==0:
                                    r,j=post(owner,url,action='rollback');assert r.status_code==200,(r.status_code,j,log.read_text()[-2500:]);check('actual protected owner rollback restores exact source and ledger',j['result']['source_restored'] and state.read_bytes()==old_state and source_files()==origin and not marker.exists() and pairing_exact());admit();owner=actions()
                                page=normal.get(console,timeout=30);csrf=re.search(r'name="csrf" value="([a-f0-9]+)"',page.text).group(1)
                                if i==0 and cleanup_cut:
                                    entry=root/'sokna-first-hop.php'
                                    cut_commit(entry,'before');paused=json.loads(state.read_text())
                                    check('protected native cut before launcher deletion',paused['activation_journal']['phase']=='foundation_cleanup' and entry.exists() and marker.exists() and paused['active_version']==st['active_version'])
                                    cut_commit(entry,'after');paused=json.loads(state.read_text())
                                    check('protected native cut after launcher deletion',paused['activation_journal']['phase']=='foundation_cleanup' and not entry.exists() and marker.exists() and paused['active_version']==st['active_version'])
                                    cut_commit(marker,'before');paused=json.loads(state.read_text())
                                    check('protected native cut after committed trust before writer release',paused['active_version']==v and paused['activation_journal'] is None and (('active_foundation_v1' not in paused and paused['active_foundation_package_sha256']==pin) if operator_hash_transition else paused['active_foundation_v1']['trust_sha256']==H(dest[trust_path])) and paused.get('lab_db_backup_unlock_tx') and marker.exists() and not entry.exists())
                                    cut_commit(marker,'after');paused=json.loads(state.read_text())
                                    check('protected native cut after writer release before receipt clear',paused['active_version']==v and paused.get('lab_db_backup_unlock_tx') and not marker.exists() and not entry.exists())
                                page=normal.post(console+'&action=commit',data={'csrf':csrf,'confirmation':'commit'},timeout=120)
                                final=json.loads(state.read_text());require_page(page,final.get('active_version')==v and final.get('activation_journal') is None,'signed installed Commit');check(('operator hash owner ' if operator_hash_transition else 'signed owner ')+tag.decode()+' commits exact authorized target and cleans owner',(('active_foundation_v1' not in final and final['active_foundation_package_sha256']==pin and not (root/trust_path).exists()) if operator_hash_transition else final['active_foundation_v1']['epoch']==i+2 and final['active_foundation_v1']['trust_sha256']==H(dest[trust_path])) and final['active_product_tree_sha256']==digest(managed(dest)) and source_files()==dest and not marker.exists())
                                q=normal.get(url.rsplit('/',1)[0]+'/emergency.php',timeout=30);r=rescue.get(recover_url,timeout=30);h=normal.get(url.rsplit('/',1)[0]+'/health',timeout=30)
                                assert q.headers.get('X-Sokna-QA-Foundation')==tag.decode(),('independent emergency execution',q.status_code,q.headers.get('X-Sokna-QA-Foundation'))
                                assert r.status_code==200 and r.headers.get('X-Sokna-QA-Recovery')==tag.decode() and 'signed-'+tag.decode() in r.text,('independent recovery execution',r.status_code,r.headers.get('X-Sokna-QA-Recovery'),r.text[-400:])
                                assert h.status_code==200 and h.json()['version']==v and h.json()['pending_migrations']==0,('fresh health',h.status_code,h.text[:500])
                                check(('operator hash owner ' if operator_hash_transition else 'signed owner ')+tag.decode()+' executes protected generation and health',pairing_exact())
                    elif file_apply:
                        r,j=post(s,url,action='apply',csrf='0'*64);check('apply CSRF rejected',r.status_code==403 and j['code']=='csrf_invalid')
                        r,j=post(s,url,action='apply',code='wrong');check('apply existing credential required',r.status_code==403 and j['code']=='access_denied')
                        r,j=post(s,url,action='apply')
                        if r.status_code!=200:raise AssertionError((r.status_code,j,state.read_text()[-3000:]))
                        result=j['result'];journal=json.loads(state.read_text())['activation_journal'];check('actual fenced file application completed',result['files_applied'] and journal['phase']=='first_hop_applied' and marker.exists())
                        exp=json.loads((target_cases/'expectations.json').read_text());check('exact target with preserved host handler',result['target_tree_without_temporary_fence']==exp['target_raw_handler_tree'])
                        with zipfile.ZipFile(target_cases/'valid/qa-target.zip') as z:
                            manifest=json.loads(z.read('manifest.json'));check('every target payload member actually installed except fenced host rules',all((root/e['path']).read_bytes()==z.read('payload/'+e['path']) for e in manifest['files'] if e['path']!='.htaccess'))
                        for path in ('/','/health','/emergency.php','/recovery.php','/setup/index.php','/assets/product-ui.css'):
                            q=s.get(url.rsplit('/',1)[0]+path,timeout=10);check('fenced target route '+path,q.status_code==503 and 'SOKNA-FENCE-' in q.text)
                        check('existing configuration and installation identity remain exact',all(tree(root)[n]==before[n] for n in ('config.php','install.lock','emergency.php')))
                        r,j=post(s,url,action='apply');check('applied transaction not replayed',r.status_code==409 and j['code']=='first_hop_apply_unqualified')
                        r,j=post(s,url,action='rollback',code='wrong');check('rollback requires owner credential',r.status_code==403 and marker.exists())
                        r,j=post(s,url,action='rollback')
                        if r.status_code!=200:raise AssertionError((r.status_code,j,state.read_text()[-3000:]))
                        check('actual full file apply rollback restores exact JX bytes and handler',j['result']['rolled_back'] and tree(root)==before and state.read_bytes()==statebytes and not marker.exists())
                        # A real worker termination while a subsequent application
                        # is in progress, not an edited journal fixture. Apache
                        # parent and database remain alive; only disposable workers
                        # are terminated. Observe phase and at least one changed file.
                        r,j=post(s,url,action='backup');assert r.status_code==200,(r.status_code,j)
                        sj=json.loads(state.read_text());rid=sj['activation_journal']['recovery_id'];rec=json.loads((storage/'routine-update-v2/recovery-points'/rid/'manifest.json').read_text());staged=storage/'routine-update-v2/staged'/sj['staged']['version']/sj['staged']['package_sha256'];delta=json.loads((staged/'manifest.json').read_text());first=next(e['path'] for e in delta['files'] if e['path'] not in ('.htaccess','index.php','bootstrap.php','src/Core/Bootstrap.php','src/Update/RoutinePublicUpdateService.php'))
                        cut=[]
                        def cut_worker():
                            until=time.monotonic()+80
                            while time.monotonic()<until:
                                try:
                                    j=json.loads(state.read_text())['activation_journal'];p=root/first
                                    if j['phase']=='first_hop_apply' and p.is_file() and hashlib.sha256(p.read_bytes()).hexdigest()!=before.get(first):
                                        workers=pathlib.Path(f'/proc/{server.pid}/task/{server.pid}/children').read_text().split()
                                        for pid in workers:
                                            try:os.kill(int(pid),signal.SIGKILL)
                                            except ProcessLookupError:pass
                                        cut.append(True);return
                                except (OSError,ValueError,TypeError,KeyError):pass
                                time.sleep(.001)
                        monitor=threading.Thread(target=cut_worker,daemon=True);monitor.start()
                        try:post(s,url,action='apply')
                        except (requests.RequestException,AssertionError):pass
                        monitor.join(timeout=85)
                        check('actual Apache worker cut observed during file application',cut==[True] and json.loads(state.read_text())['activation_journal']['phase']=='first_hop_apply' and marker.exists())
                        check('interrupted tree differs from original while web fence persists',tree(root)!=before and 'SOKNA-FENCE-' in (root/'.htaccess').read_text())
                        # New HTTP session after process death. It may have left
                        # its PHP session file locked; the OS releases worker locks.
                        s=client();r,j=post(s,url,action='rollback')
                        if r.status_code!=200:raise AssertionError((r.status_code,j,state.read_text()[-3000:]))
                        check('authenticated recovery after actual worker cut restores exact JX bytes and ledger',j['result']['rolled_back'] and tree(root)==before and state.read_bytes()==statebytes and not marker.exists())
                    else:
                        r,j=post(s,url,action='abort',code='wrong');check('abort requires existing credential',r.status_code==403 and state.read_bytes()==opened and marker.exists())
                        r,j=post(s,url,action='abort');check('authenticated abort restores byte-identical JX ledger',r.status_code==200 and j['result']['aborted'] is True and state.read_bytes()==statebytes and not marker.exists())
                    script=r'''$root=$argv[1];require $root.'/src/Core/Config.php';require $root.'/src/Core/Database.php';$c=\Sokna\PublicEdge\Core\Config::fromArray(require $root.'/config.php');$db=\Sokna\PublicEdge\Core\Database::connect($c);echo $db->query("SELECT display_name FROM installations WHERE installation_id='fixture-installation'")->fetchColumn();'''
                    check('database sentinel preserved after transaction',subprocess.check_output(['php','-r',script,str(root)],text=True,timeout=30)=='fixture sentinel')

                if not handoff or expect_missing_zip:check('preapply and abort leave live product and JX ledger unchanged',before==tree(root) and statebytes==state.read_bytes() and not (storage/'routine-update-v2/activation.lock').exists())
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
                        p=j['target'];return (p['package_sha256']==expected['cases']['valid']['sha256'] and p['target_version']==expected['target_version'] and p['target_canonical_tree_sha256']==expected['target_tree'] and p['target_raw_tree_sha256']==raw and p['recovery_entry_change_planned'] is True and p['mutation_authorized'] is False and p['deleted_count']==expected['deletes'] and p['origin']['ledger_matches_raw'] is not drift and p['origin']['canonical_tree_sha256']==expected['origin_managed_tree_sha256'] and p['origin']['preserved_runtime_count']==len(preserved_runtime) and all(p['origin']['preserved_runtime_files'].get(n)==v['sha256'] for n,v in preserved_runtime.items()))
                    attempt('valid',200,'target_inspected',lambda j:positive(j,expected['target_tree'],False))
                    ht=root/'.htaccess';orig=ht.read_bytes();ht.write_bytes(orig+MODPHP_SUFFIX)
                    try:attempt('valid',200,'target_inspected',lambda j:positive(j,expected['target_raw_handler_tree'],True))
                    finally:ht.write_bytes(orig)
                    for name,code in [('bad-baseline','host_handler_source_not_qualified'),('no-host-policy','first_hop_host_contract_required'),('bad-target-tree','target_tree_contract_mismatch'),('bad-recovery','first_hop_recovery_entry_invalid'),('protected-path','stable_path_forbidden'),('preserved-runtime-path','stable_path_forbidden'),('bad-member','hash_mismatch'),('special-member','first_hop_archive_layout'),('wrong-pin','installation_or_lifecycle_unqualified')]:
                        attempt(name,409,code)
                    for preserved_path in preserved_runtime:
                        preserved_file=root/preserved_path;original=preserved_file.read_bytes();preserved_file.write_bytes(original+b'\\n/* fixture tamper */\\n')
                        try:attempt('valid',409,'first_hop_origin_unqualified')
                        finally:preserved_file.write_bytes(original)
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
                check('authenticated exact JX origin and no mutation authority',r.status_code==200 and j['origin']['origin_qualified'] and j['origin']['ledger_matches_raw'] and j['origin']['canonical_tree_sha256']==expected['origin_managed_tree_sha256'] and j['mutation_authorized'] is False and j['origin']['managed_count']==expected['legacy_origin_file_count']-len(preserved_runtime) and j['origin']['protected_count']==6 and j['origin']['preserved_runtime_count']==len(preserved_runtime) and all(j['origin']['preserved_runtime_files'].get(n)==v['sha256'] for n,v in preserved_runtime.items()))
                check('product and lifecycle bytes unchanged',before==tree(root) and statebytes==state.read_bytes())
                r,j=post(s,url,csrf=token);check('single-use CSRF replay rejected',r.status_code==403 and j['code']=='csrf_invalid')
                r=s.get(url+'?action=activate',timeout=10);check('unrecognized action/route rejected',r.status_code==404)
                r=s.get(f'http://127.0.0.1:{plain}{base}/sokna-first-hop.php',headers={'X-Forwarded-Proto':'https'},timeout=10);check('spoofed HTTPS rejected',r.status_code==403)
                with (storage/'public-update-lifecycle.lock').open('rb') as f:
                    fcntl.flock(f,fcntl.LOCK_EX|fcntl.LOCK_NB)
                    r,j=post(s,url);check('busy lifecycle lock rejected',r.status_code==409)
                ht=root/'.htaccess';old=ht.read_bytes();ht.write_bytes(old+MODPHP_SUFFIX)
                r,j=post(s,url);check('recognized host handler accepted without adopting ledger',r.status_code==200 and j['origin']['host_handler_classification']=='candidate_handler_only' and j['origin']['ledger_matches_raw'] is False and j['origin']['canonical_tree_sha256']==expected['origin_managed_tree_sha256'] and state.read_bytes()==statebytes)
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
                            check('actual Chromium single-action form rendered over HTTPS',page.locator('#transition-form button').count()==1 and page.locator('#start').is_enabled())
                        finally:browser.close()

        except Exception:
            print(log.read_text(errors='replace')[-6000:]);
            if separate_cache and cache_log.exists():print(cache_log.read_text(errors='replace')[-3000:])
            if fpm and (t/'fpm.log').exists():print((t/'fpm.log').read_text(errors='replace')[-3000:])
            raise
        finally:
            server.terminate()
            try:server.wait(timeout=5)
            except subprocess.TimeoutExpired:server.kill();server.wait()
            if cache_server is not None:
                cache_server.terminate()
                try:cache_server.wait(timeout=5)
                except subprocess.TimeoutExpired:cache_server.kill();cache_server.wait()
            if fpm_server is not None:
                fpm_server.terminate()
                try:fpm_server.wait(timeout=5)
                except subprocess.TimeoutExpired:fpm_server.kill();fpm_server.wait()
    successor_route=('local' if local_successor else 'emergency') if handoff and file_apply and target_cases is not None and not expect_missing_zip and not (foundation_transition or operator_hash_transition) else None
    successor_receipt=expected.get('successor',{})
    successor_commit_verified='ordinary successor commits exact new raw tree' in results
    jsonwrite(out,{'scope':('actual installed-owner handoff, rollback, Commit, independent repair and ordinary successor; internal QA only' if handoff and not expect_missing_zip else 'local handoff fail-closed without ZIP' if handoff else 'actual fenced file apply and rollback; no commit or release' if file_apply and not expect_missing_zip else 'local actual Apache fence and fail-closed apply without native ZIP' if file_apply else 'real journal-bound DB preapply and abort; no live activation' if database_preflight else 'private Routine stage only; no activation' if private_stage else 'HTTPS pinned target plan; native ZIP unavailable/fail closed' if expect_missing_zip else 'HTTPS pinned target plan with native ZIP, no DB/activation/release') if target_cases is not None else 'HTTPS browser origin inspection only, no DB/activation/release','passed':len(results),'checks':results,'browser_ui_tested':browser_ui,'runtime_fixture':'php82-mod-php' if php82_ini_drift else ('apache-fpm' if fpm else 'apache-mod_php'),'runtime':runtime_report,'native_product_transaction_run':bool(handoff and file_apply and database_preflight and not expect_missing_zip),'completed':True,'native_cleanup_cuts':cleanup_cut,'active_cache_fixture':active_cache,'foundation_transition_fixture':foundation_transition,'operator_hash_transition_fixture':operator_hash_transition,'entry_sha256':actual_entry_sha,'php82_ini_drift_fixture':php82_ini_drift,'local_signed_successor_fixture':local_successor,'legacy_utf8mb3_database':legacy_utf8mb3_database,'successor_route':successor_route,'successor_package_sha256':successor_receipt.get('package_sha256') if successor_route is not None else None,'successor_target_tree_sha256':successor_receipt.get('target_tree') if successor_route is not None else None,'successor_commit_verified':successor_commit_verified,'release_ready':False,'mutation_authorized':False})


if __name__=='__main__':
    p=argparse.ArgumentParser();p.add_argument('--origin',type=pathlib.Path,required=True);p.add_argument('--entry',type=pathlib.Path,required=True);p.add_argument('--out',type=pathlib.Path,required=True);p.add_argument('--browser-ui',action='store_true');p.add_argument('--target-cases',type=pathlib.Path);p.add_argument('--expect-missing-zip',action='store_true');p.add_argument('--private-stage',action='store_true');p.add_argument('--database-preflight',action='store_true');p.add_argument('--repo',type=pathlib.Path);p.add_argument('--file-apply',action='store_true');p.add_argument('--handoff',action='store_true');p.add_argument('--runtime-proof',action='store_true');p.add_argument('--fpm',action='store_true');p.add_argument('--cleanup-cut',action='store_true');p.add_argument('--active-cache',action='store_true');p.add_argument('--foundation-transition',action='store_true');p.add_argument('--operator-hash-transition',action='store_true');p.add_argument('--legacy-utf8mb3-database',action='store_true');a=p.parse_args();run(a.origin,a.entry,a.out,a.browser_ui,a.target_cases,a.expect_missing_zip,a.private_stage,a.database_preflight,a.repo,a.file_apply,a.handoff,a.runtime_proof,a.fpm,a.cleanup_cut,a.active_cache,a.foundation_transition,a.operator_hash_transition,a.legacy_utf8mb3_database)
