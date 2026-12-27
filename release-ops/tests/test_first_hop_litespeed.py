#!/usr/bin/env python3
"""Native LiteSpeed Enterprise fence capability only, never a release receipt.
Uses official disposable trial image, synthetic routes and pinned JX rules.
No actual cafe config, credentials, files or database. No Apache emulation.
"""
import argparse, hashlib, json, os, pathlib, re, subprocess, tempfile, time, zipfile
import requests

IMAGE='litespeedtech/litespeed:6.3.2-lsphp83'
ORIGIN='080d62d0288afa345754bd891a0f356b437bf8839bd1c1949a2b7cebc5756cae'
TOKEN='d'*48
H=lambda b:hashlib.sha256(b).hexdigest()

def run(repo, origin, out):
    assert H(origin.read_bytes())==ORIGIN
    with zipfile.ZipFile(origin) as z:
        baseline=z.read('.htaccess');setup=z.read('setup/.htaccess')
    assert H(baseline)=='82d438b07ca26f4a70afc9537464035bb8754e30b716b361d4d6ec21b4c8e335'
    suffix=('\n# php -- BEGIN cPanel-generated handler, do not edit\n# Set the “ea-php83” package as the default “PHP” programming language.\n<IfModule mime_module>\n  AddHandler application/x-httpd-ea-php83 .php .php8 .phtml\n</IfModule>\n# php -- END cPanel-generated handler, do not edit\n').encode()
    result={'scope':'disposable real LiteSpeed capability, no install or release','image':IMAGE,'runtime':None,'profiles':{},'native_product_transaction_run':False,'release_ready':False,'errors':[]}
    out.parent.mkdir(parents=True,exist_ok=True)
    name='scm-f10-lsapi-capability'
    try:
        with tempfile.TemporaryDirectory(prefix='scm-lsapi-') as td:
            t=pathlib.Path(td);t.chmod(0o755);site=t/'site';site.mkdir()
            for rel in ('setup','assets','src/Core'):(site/rel).mkdir(parents=True,exist_ok=True)
            for rel in ('index.php','emergency.php','emergency-next.php','recovery.php','setup/index.php','setup/api.php','src/Core/Database.php'):
                (site/rel).write_text('<?php echo "SYNTHETIC-ROUTE";')
            (site/'assets/product-ui.css').write_text('/* SYNTHETIC-ASSET */')
            (site/'setup/.htaccess').write_bytes(setup)
            (site/'.user.ini').write_text('opcache.enable=0\nopcache.preload=\n')
            (site/'sokna-first-hop.php').write_text('<?php header("Content-Type: application/json");echo json_encode(["php"=>PHP_VERSION,"sapi"=>PHP_SAPI,"server"=>$_SERVER["SERVER_SOFTWARE"]??"","https"=>$_SERVER["HTTPS"]??"","cache"=>ini_get("opcache.enable"),"preload"=>ini_get("opcache.preload")]);')
            (site/'.htaccess').write_bytes(baseline+suffix)
            # Real synthetic recovery sibling, not just a nonexistent URL.
            sensitive_marker='SCM-PRIVATE-SIBLING-'+TOKEN
            sensitive_sibling=site/'.htaccess.sokna-v2-aabbcc'
            sensitive_sibling.write_text(sensitive_marker)
            for p in [site,*site.rglob('*')]:os.chown(p,1000,1000)
            cert=t/'cert.pem';key=t/'key.pem'
            subprocess.run(['openssl','req','-x509','-newkey','rsa:2048','-nodes','-days','1','-subj','/CN=localhost','-addext','subjectAltName=DNS:localhost,IP:127.0.0.1','-keyout',str(key),'-out',str(cert)],check=True,capture_output=True)
            subprocess.run(['docker','pull',IMAGE],check=True,timeout=180)
            result['image_id']=subprocess.check_output(['docker','image','inspect','--format','{{.Id}}',IMAGE],text=True).strip()
            subprocess.run(['docker','run','-d','--name',name,'-p','127.0.0.1:18443:443','-v',str(site)+':/var/www/vhosts/localhost/html','-v',str(cert)+':/usr/local/lsws/admin/conf/webadmin.crt:ro','-v',str(key)+':/usr/local/lsws/admin/conf/webadmin.key:ro',IMAGE],check=True,timeout=90)
            url='https://127.0.0.1:18443';session=requests.Session();session.trust_env=False;session.verify=str(cert);session.headers.update({'Cache-Control':'no-cache','Connection':'close'})
            result['transport_retries']=[]
            def get(path):
                # A transport failure is never a fence witness. Retry only
                # idempotent GET, with a fresh connection and bounded attempts.
                for attempt in range(3):
                    try:
                        return session.get(url+path,timeout=(3,8),allow_redirects=False)
                    except (requests.exceptions.Timeout, requests.exceptions.ConnectionError) as e:
                        result['transport_retries'].append({'path':path.split('?')[0],'attempt':attempt+1,'error':type(e).__name__})
                        session.close()
                        if attempt==2:raise
                        time.sleep(0.5)
            for _ in range(60):
                try:
                    q=get('/sokna-first-hop.php');rt=q.json()
                    if q.status_code==200 and rt.get('sapi')=='litespeed':break
                except (requests.RequestException,ValueError):pass
                time.sleep(1)
            else:raise RuntimeError('native TLS/LSAPI with representative cPanel handler unavailable')
            result['runtime']=rt
            assert rt['sapi']=='litespeed' and rt['php'].startswith('8.3.') and 'LiteSpeed' in rt['server'] and str(rt['https']).lower() in ('on','1','true'),rt
            assert get('/index.php').text=='SYNTHETIC-ROUTE'
            sensitive_paths=('/.htaccess','/.htaccess.sokna-v2-aabbcc')
            def private_denial(path):
                r=get(path+'?scm_private_probe='+str(time.monotonic_ns()))
                return {'status':r.status_code,'leaked':sensitive_marker in r.text or 'cPanel-generated handler' in r.text}
            result['independent_private_denial_before']={p:private_denial(p) for p in sensitive_paths}
            assert all(r['status']==403 and not r['leaked'] for r in result['independent_private_denial_before'].values())
            # Compute the current production fence using the actual engine method.
            src=repo/'apps/public/src';php=r'''require $argv[1].'/Emergency/PublicUpdateException.php';require $argv[1].'/Update/RoutinePublicUpdateService.php';$_SERVER['SCRIPT_NAME']='/sokna-first-hop.php';$r=new \Sokna\PublicEdge\Update\RoutinePublicUpdateService('/fixture','/fixture-private','/fixture-private/trust');echo (new ReflectionMethod($r,'firstHopFenceBytes'))->invoke($r,file_get_contents($argv[2]),['first_hop_web_fence'=>['token'=>str_repeat('d',48),'base_path'=>'']]);'''
            original=baseline+suffix
            old=subprocess.check_output(['php','-r',php,str(src),str(site/'.htaccess')])
            # Alternative based on documented LiteSpeed L semantics; deliberately
            # not enabled in product until the real witness and transaction pass.
            proposed=(f'# SOKNA temporary transaction fence\nErrorDocument 503 "SOKNA-FENCE-{TOKEN}"\n<IfModule LiteSpeed>\nCacheLookup public off\n</IfModule>\n<IfModule mod_rewrite.c>\nRewriteEngine On\nRewriteRule ^ - [E=Cache-Control:no-cache]\nRewriteCond %{{REQUEST_URI}} !^/sokna-first-hop\\.php$\nRewriteRule ^ - [R=503,L]\n</IfModule>\n').encode()+original
            paths=['/','/index.php','/health','/emergency.php','/emergency.php?ui=managed','/emergency-next.php','/recovery.php','/setup/index.php','/setup/api.php','/assets/product-ui.css','/src/Core/Database.php','/.htaccess','/.htaccess.sokna-v2-aabbcc']
            def install(raw):
                target=site/'.htaccess'
                previous=int(target.stat().st_mtime)
                # Avoid same-second mtime ambiguity, without restarting the server.
                while int(time.time())<=previous:time.sleep(0.2)
                tmp=site/'.htaccess.probe-replacement';tmp.write_bytes(raw);os.chown(tmp,1000,1000);os.chmod(tmp,0o644);os.replace(tmp,target)
                return int(target.stat().st_mtime)
            def wait_status(path,status,token=None):
                observed=[]
                for _ in range(13):
                    q=get(path+'?scm_probe='+str(time.monotonic_ns()))
                    observed.append({'status':q.status_code,'token':token is not None and token in q.text})
                    if q.status_code==status and (token is None or token in q.text):return observed
                    time.sleep(1)
                return observed
            # Reuse the independently successful reload witness and the
            # existing engine's rules; no alternate profile or unrelated repeat.
            for label,raw in [('current_apache_fence',old)]:
                profile={'sha256':H(raw),'probes':[],'passed':False,'source_restored':False}
                result['profiles'][label]=profile
                try:
                    profile['mtime']=install(raw)
                    profile['reload_observations']=wait_status('/index.php',503,'SOKNA-FENCE-'+TOKEN)
                    # The preceding witness measured a real 6-second reload
                    # interval, with mixed responses immediately afterwards.
                    # Test whether a stable interval actually resolves ALL routes.
                    time.sleep(12)
                    for round_id in (1,2):
                        for path in paths:
                            for variant in (path,path+('&' if '?' in path else '?')+'sokna_fence_probe='+str(time.monotonic_ns())):
                                try:
                                    r=get(variant);profile['probes'].append({'round':round_id,'path':variant,'status':r.status_code,'token':('SOKNA-FENCE-'+TOKEN) in r.text,'leaked':sensitive_marker in r.text or 'cPanel-generated handler' in r.text})
                                except requests.RequestException:profile['probes'].append({'round':round_id,'path':variant,'status':0,'token':False,'leaked':False})
                        if round_id==1:time.sleep(2)
                    q=get('/sokna-first-hop.php');profile['launcher_survives']=q.status_code==200 and q.json()['sapi']=='litespeed'
                    profile['passed']=profile['launcher_survives'] and all(r['status']==503 and r['token'] for r in profile['probes'])
                    # Report independent server denial separately. Do NOT change
                    # current product's gate or mark it qualified from this test.
                    profile['active_route_witness']=all(r['status']==503 and r['token'] for r in profile['probes'] if r['path'].split('?')[0] not in sensitive_paths)
                    profile['private_route_denial']=all(r['status']==403 and not r.get('leaked',True) for r in profile['probes'] if r['path'].split('?')[0] in sensitive_paths)
                    profile['synthetic_private_file_unchanged']=sensitive_sibling.read_text()==sensitive_marker
                finally:
                    install(original)
                    profile['restore_observations']=wait_status('/index.php',200)
                    q=get('/index.php');profile['source_restored']=q.status_code==200 and q.text=='SYNTHETIC-ROUTE' and (site/'.htaccess').read_bytes()==original
            result['independent_private_denial_after']={p:private_denial(p) for p in sensitive_paths}
            result['separate_witness_observed']=len(result['profiles'])==1 and all(p.get('active_route_witness') and p.get('private_route_denial') and p.get('synthetic_private_file_unchanged') and p.get('source_restored') and p.get('launcher_survives') for p in result['profiles'].values()) and all(r['status']==403 and not r['leaked'] for r in result['independent_private_denial_after'].values())
            if not result['separate_witness_observed']:raise RuntimeError('separate active route fence and private-file denial not proved')
    except Exception as e:
        result['errors'].append(type(e).__name__+':'+str(e)[:300]);raise
    finally:
        subprocess.run(['docker','logs','--tail','80',name],check=False,timeout=15)
        subprocess.run(['docker','rm','-f',name],check=False,timeout=30)
        out.write_text(json.dumps(result,indent=2,sort_keys=True)+'\n')

def run_product(repo, origin, cases, out, single_browser_only=False):
    """Exercise the exact existing launcher/package with native LSAPI and DB.
    All server settings, credentials, interruption, and repair are disposable.
    """
    import base64, re, shutil, socket, fcntl, threading, time, xml.etree.ElementTree as ET
    import prepare_first_hop_target as producer
    assert H(origin.read_bytes())==ORIGIN
    exp=json.loads((cases/'expectations.json').read_text())
    launcher=cases/'valid/sokna-first-hop.php';package=cases/'valid/qa-target.zip'
    assert H(launcher.read_bytes())==exp['cases']['valid']['entry_sha256']
    assert H(package.read_bytes())==exp['cases']['valid']['sha256']
    V='3.0.0-g3.6-workspace.35jx-n06-correction-qa-20261207'
    CANON='020ebe96301bb7a0367f082529fcdf220fe31723c2ba0c28f44f298484faa652'
    PASS='fixture-owner-only-strong-password'
    suffix=('\n# php -- BEGIN cPanel-generated handler, do not edit\n# Set the “ea-php82” package as the default “PHP” programming language.\n<IfModule mime_module>\n  AddHandler application/x-httpd-ea-php82 .php .php8 .phtml\n</IfModule>\n# php -- END cPanel-generated handler, do not edit\n').encode()
    name='scm-f10-lsapi-product';results=[];runtime=None
    ini_drift=os.environ.get('SOKNA_QA_LSAPI_INI_DRIFT')=='1'
    result={'scope':'exact native LiteSpeed product transaction, internal QA only','runtime_fixture':'litespeed-lsapi','entry_sha256':H(launcher.read_bytes()),'package_sha256':H(package.read_bytes()),'source_commit':exp['source_commit'],'native_product_transaction_run':True,'ini_added_after_commit_fixture':ini_drift,'passed':0,'checks':results,'operator_hash_transition_fixture':False,'release_ready':False,'mutation_authorized':False,'errors':[]}
    out.parent.mkdir(parents=True,exist_ok=True)
    def check(n,c):
        if not c:raise AssertionError(n)
        results.append(n);print('PASS',n,flush=True)
    def snapshot(p):return {f.relative_to(p).as_posix():H(f.read_bytes()) for f in p.rglob('*') if f.is_file()}
    def js(p,x):p.write_text(json.dumps(x),encoding='utf-8')
    try:
      with tempfile.TemporaryDirectory(prefix='scm-native-lsapi-') as td:
        t=pathlib.Path(td);t.chmod(0o755);root=t/'site';root.mkdir();storage=t/'private';storage.mkdir(mode=0o700)
        with zipfile.ZipFile(origin) as z:
            z.extractall(root);ref=json.loads(z.read('tools/clean-install-identity-v1.json'));old={r['path']:z.read(r['path']) for r in ref['files']}
        assert producer.tree(old)==CANON
        preserved_runtime={n:H(old[n]) for n in producer.PRESERVED_RUNTIME_FILES}
        assert len(preserved_runtime)==3
        check('exact JX host-owned resources present before native LSAPI transition',all(n in old for n in preserved_runtime))
        # Reproduce the cPanel-generated 8.2 slot with actual LSAPI 8.3.
        # The old product prefix and handler bytes must remain intact.
        (root/'.htaccess').write_bytes(old['.htaccess']+suffix)
        result['configured_php_slot']='82'
        result['source_htaccess_sha256']=H((root/'.htaccess').read_bytes())
        # Representative cPanel runtime ini; no owner paths or actual data.
        runtime_ini=b'; cPanel-generated php ini directives, do not edit\nlog_errors = On\n'
        (root/'.user.ini').write_bytes(runtime_ini)
        (storage/'emergency').mkdir(mode=0o700);(storage/'routine-update-v2').mkdir(mode=0o700);(storage/'sessions').mkdir(mode=0o700);(storage/'public-update-lifecycle.lock').touch()
        # Avoid ephemeral runner services and privileged default listener races.
        with socket.socket() as hp,socket.socket() as sp:
            hp.bind(('127.0.0.1',0));sp.bind(('127.0.0.1',0))
            http_port=hp.getsockname()[1];https_port=sp.getsockname()[1]
        url='https://127.0.0.1:'+str(https_port)
        result['fixture_listener_ports']={'http':http_port,'https':https_port}
        cfg={'app':{'storage_dir':'/scm-private','base_path':'','base_url':url},'db':{'host':'127.0.0.1','port':'33306','name':'scm_first_hop_qa','user':'scm_first_hop_qa','pass':'scm-fixture-only-password','charset':'utf8mb4'},'relay':{'secret_encryption_key_base64':base64.b64encode(b'Q'*32).decode()}}
        (root/'config.php').write_text('<?php return '+subprocess.check_output(['php','-r','echo var_export(json_decode($argv[1],true),true);',json.dumps(cfg)],text=True)+';')
        js(root/'install.lock',{'format':'sokna-public-install-lock-v1','public_instance_id':'fixture-lsapi-root'})
        state=storage/'routine-update-v2/state.json';marker=storage/'routine-update-v2/activation.lock'
        js(state,{'format':'sokna-public-routine-update-state-v2','managed_tree_policy':'sokna-public-runtime-excluded-v1','active_version':V,'active_product_tree_sha256':CANON,'active_managed_tree_sha256':CANON if ini_drift else producer.tree(old|{'.user.ini':runtime_ini}),'db_forward_fence':None,'pending_verification':None,'activation_journal':None,'staged':None})
        h=subprocess.check_output(['php','-r','echo password_hash($argv[1],PASSWORD_DEFAULT);',PASS],text=True);js(storage/'emergency/access.json',{'format':'sokna-public-emergency-access-v1','password_hash':h})
        bootstrap=r'''$root=$argv[1];require $root.'/src/Core/Config.php';require $root.'/src/Core/Database.php';require $root.'/src/Core/Migrations.php';$c=\Sokna\PublicEdge\Core\Config::fromArray(require $root.'/config.php');$db=\Sokna\PublicEdge\Core\Database::connect($c);$m=new \Sokna\PublicEdge\Core\Migrations($db,$root.'/database/migrations');$m->migrate();if(count($m->verifiedAppliedVersions())!==13)throw new RuntimeException('fixture schema');$db->exec("INSERT INTO installations(installation_id,display_name) VALUES('fixture-installation','fixture sentinel')");require $root.'/src/Emergency/PublicUpdateException.php';require $root.'/src/Emergency/PairingSecretStore.php';$pair=new \Sokna\PublicEdge\Emergency\PairingSecretStore($db,$c->string('relay.secret_encryption_key_base64'));$pair->put('fixture-installation',str_repeat('P',48));echo hash('sha256',(string)$db->query("SELECT secret_ciphertext FROM installation_pairing_secrets WHERE installation_id='fixture-installation'")->fetchColumn());'''
        pairing_sha=subprocess.check_output(['php','-r',bootstrap,str(root)],text=True,timeout=60).strip();assert re.fullmatch('[a-f0-9]{64}',pairing_sha)
        def pairing_exact():
            script=r'''$root=$argv[1];require $root.'/src/Core/Config.php';require $root.'/src/Core/Database.php';require $root.'/src/Emergency/PublicUpdateException.php';require $root.'/src/Emergency/PairingSecretStore.php';$c=\Sokna\PublicEdge\Core\Config::fromArray(require $root.'/config.php');$db=\Sokna\PublicEdge\Core\Database::connect($c);$pair=new \Sokna\PublicEdge\Emergency\PairingSecretStore($db,$c->string('relay.secret_encryption_key_base64'));if($pair->secret('fixture-installation')!==str_repeat('P',48))exit(2);echo hash('sha256',(string)$db->query("SELECT secret_ciphertext FROM installation_pairing_secrets WHERE installation_id='fixture-installation'")->fetchColumn());'''
            return subprocess.check_output(['php','-r',script,str(root)],text=True,timeout=30)==pairing_sha
        # Native process config is verified via a temporary lab-only probe,
        # removed before exact source inspection. No production probe is used.
        probe=root/'scm-runtime-fixture.php';probe.write_text('<?php header("Content-Type: application/json");echo json_encode(["php"=>PHP_VERSION,"sapi"=>PHP_SAPI,"server"=>$_SERVER["SERVER_SOFTWARE"]??"","https"=>$_SERVER["HTTPS"]??"","cache"=>ini_get("opcache.enable"),"preload"=>ini_get("opcache.preload"),"ini"=>php_ini_loaded_file(),"scan"=>php_ini_scanned_files(),"uid"=>posix_geteuid(),"gid"=>posix_getegid(),"extensions"=>get_loaded_extensions(),"cafile"=>ini_get("openssl.cafile")]);')
        cert=t/'cert.pem';key=t/'key.pem'
        subprocess.run(['openssl','req','-x509','-newkey','rsa:2048','-nodes','-days','1','-subj','/CN=localhost','-addext','subjectAltName=DNS:localhost,IP:127.0.0.1','-keyout',str(key),'-out',str(cert)],check=True,capture_output=True)
        for p in [root,*root.rglob('*')]:os.chown(p,1000,1000)
        subprocess.run(['docker','pull',IMAGE],check=True,timeout=180)
        result['image_id']=subprocess.check_output(['docker','image','inspect','--format','{{.Id}}',IMAGE],text=True).strip()
        # Prepare host-owned PHP override before the first server startup,
        # using the documented native PHP Handler ID, not a product edit.
        subprocess.run(['docker','create','--name',name,'--network','host','-v',str(root)+':/var/www/vhosts/localhost/html','-v',str(storage)+':/scm-private','-v',str(cert)+':/usr/local/lsws/admin/conf/webadmin.crt:ro','-v',str(key)+':/usr/local/lsws/admin/conf/webadmin.key:ro','-v',str(cert)+':/scm-ca.crt:ro',IMAGE],check=True,timeout=90)
        config_path='/usr/local/lsws/conf/httpd_config.xml'
        config_file=t/'httpd_config.xml'
        subprocess.run(['docker','cp',name+':'+config_path,str(config_file)],check=True,timeout=30)
        config=ET.parse(config_file);server=config.getroot()
        assert server.tag=='httpServerConfig'
        listeners=server.findall('./listenerList/listener')
        assert len([x for x in listeners if x.findtext('name')=='HTTPS'])==1
        assert len([x for x in listeners if x.findtext('name')=='HTTP'])==1
        for listener in listeners:
            lname=listener.findtext('name')
            if lname not in ('HTTP','HTTPS'):continue
            listener.find('address').text='*:'+str(https_port if lname=='HTTPS' else http_port)
            rp=listener.find('reusePort')
            if rp is None:rp=ET.SubElement(listener,'reusePort')
            rp.text='0'
        php=server.find('phpConfig')
        if php is None:php=ET.SubElement(server,'phpConfig')
        # Native server logs show AddHandler ea-php82 resolves to the MIME
        # application/x-httpd-php82. Register that normalized handler ID.
        aliases=[x for x in php.findall('phpHandler') if x.findtext('id')=='php82']
        assert len(aliases)<=1
        alias=aliases[0] if aliases else ET.SubElement(php,'phpHandler')
        if not aliases:ET.SubElement(alias,'id').text='php82'
        cmd=alias.find('command')
        if cmd is None:cmd=ET.SubElement(alias,'command')
        cmd.text='/usr/local/lsws/lsphp83/bin/lsphp'
        config.write(config_file,encoding='utf-8',xml_declaration=True)
        subprocess.run(['docker','cp',str(config_file),name+':'+config_path],check=True,timeout=30)
        result['fixture_mime_alias']={'suffix':'ea-php82','normalized_handler_id':'php82','type':'lsapi','command':cmd.text,'scope':'disposable container only'}
        assert H((root/'.htaccess').read_bytes())==result['source_htaccess_sha256']
        subprocess.run(['docker','start',name],check=True,timeout=45)
        entry=url+'/sokna-first-hop.php';console=url+'/emergency.php?ui=managed';recovery_url=url+'/recovery.php'
        def client():
            s=requests.Session();s.trust_env=False;s.verify=str(cert);s.headers.update({'Cache-Control':'no-cache','Connection':'close'});return s
        def wait_get(s,where,predicate,seconds=40):
            until=time.monotonic()+seconds;last=None;last_error=None
            while time.monotonic()<until:
                try:
                    last=s.get(where,timeout=(3,6),allow_redirects=False)
                    if predicate(last):return last
                except (requests.RequestException,ValueError) as e:last_error=type(e).__name__+':'+str(e)[:300]
                time.sleep(1)
            raise AssertionError(('GET did not converge',where.split('?')[0],last.status_code if last is not None else None,last.text[:300] if last is not None else last_error))
        s=client();q=wait_get(s,url+'/scm-runtime-fixture.php',lambda r:r.status_code==200 and r.json().get('sapi')=='litespeed');rt=q.json();result['runtime_before']=rt
        assert rt['php'].startswith('8.3.') and rt['ini'].startswith('/usr/local/lsws/') and rt['uid']>0
        for p in [root,*root.rglob('*'),storage,*storage.rglob('*')]:os.chown(p,rt['uid'],rt['gid'])
        # Only configure this disposable container to the observed owner cache
        # contract. Restart it before any actual product transaction.
        ini='\nopcache.enable=0\nopcache.preload=\nopenssl.cafile=/scm-ca.crt\nsession.save_path=/scm-private/sessions\nerror_log=/scm-private/php-test.log\nlog_errors=On\nallow_url_fopen=On\nmemory_limit=256M\nmax_execution_time=120\npost_max_size=16M\nupload_max_filesize=16M\n'
        if ini_drift: ini=ini.replace('memory_limit=256M','memory_limit=128M')
        scanned=[p.strip() for p in (rt['scan'] or '').split(',') if p.strip()];target_ini=(str(pathlib.PurePosixPath(scanned[-1]).parent/'zzzz-scm-fixture.ini') if scanned else rt['ini']);assert target_ini.startswith('/usr/local/lsws/') and '..' not in target_ini
        subprocess.run(['docker','exec','-i',name,'sh','-c','cat >> "$1"','sh',target_ini],input=ini.encode(),check=True,timeout=30)
        subprocess.run(['docker','restart',name],check=True,timeout=45)
        s=client();q=wait_get(s,url+'/scm-runtime-fixture.php',lambda r:r.status_code==200 and r.json().get('cache')=='0');rt=q.json();result['runtime']=rt
        check('native PHP 8.3 LSAPI HTTPS cache disabled and exact TLS trust',rt['php'].startswith('8.3.') and rt['sapi']=='litespeed' and rt['cache']=='0' and rt['preload']=='' and rt['cafile']=='/scm-ca.crt' and str(rt['https']).lower() in ('1','on','true'))
        check('stale configured 8.2 MIME slot does not override real PHP 8.3 qualification',result['configured_php_slot']=='82' and b'ea-php82' in (root/'.htaccess').read_bytes() and rt['php'].startswith('8.3.'))
        check('required actual native PHP extensions',set(['pdo_mysql','zip','sodium','openssl','session']).issubset({e.lower() for e in rt['extensions']}))
        probe.unlink();shutil.copyfile(launcher,root/'sokna-first-hop.php');os.chown(root/'sokna-first-hop.php',rt['uid'],rt['gid']);before=snapshot(root);statebytes=state.read_bytes()
        check('native LSAPI fixture retains exact preserved JX resource hashes',all(before.get(n)==h for n,h in preserved_runtime.items()))
        def csrf(page):return re.search(r'name="csrf" value="([a-f0-9]+)"',page.text).group(1)
        def post(s,action,expected=200,password=PASS,token=None,human=False):
            page=wait_get(s,entry,lambda r:r.status_code==200 and 'name="csrf"' in r.text)
            q=s.post(entry,headers={'Accept':'text/html' if human else 'application/json'},data={'csrf':token if token is not None else csrf(page),'password':password,'action':action},timeout=180,allow_redirects=False)
            if q.status_code!=expected:raise AssertionError((action,q.status_code,q.text[:2500],json.loads(state.read_text()).get('activation_journal',{}).get('phase') if json.loads(state.read_text()).get('activation_journal') else None))
            return q if human else q.json()
        if single_browser_only:
            # No network mocks, injected responses, or direct calls to the
            # mutation endpoints. Exercise the original exact launcher UI.
            from playwright.sync_api import sync_playwright
            pub=subprocess.check_output(['openssl','x509','-in',str(cert),'-pubkey','-noout'])
            der=subprocess.check_output(['openssl','pkey','-pubin','-outform','DER'],input=pub)
            spki=base64.b64encode(hashlib.sha256(der).digest()).decode('ascii')
            result['browser_single_click']=False
            with sync_playwright() as pw:
                chrome=shutil.which('google-chrome') or shutil.which('chromium')
                assert chrome, 'native Chromium unavailable'
                browser=pw.chromium.launch(executable_path=chrome,args=['--no-sandbox','--ignore-certificate-errors-spki-list='+spki])
                try:
                    page=browser.new_page();errors=[];requests_seen=[];responses_seen=[]
                    page.on('pageerror',lambda e:errors.append(str(e)))
                    page.on('request',lambda r:requests_seen.append([r.method,r.url.split('?')[0]]))
                    page.on('response',lambda r:responses_seen.append([r.request.method,r.url.split('?')[0],r.status]))
                    page.goto(entry,wait_until='domcontentloaded',timeout=45000)
                    check('exact browser UI shows one enabled action',page.locator('button').count()==1 and page.locator('#start').is_enabled())
                    page.locator('input[name=password]').fill(PASS)
                    with (storage/'public-update-lifecycle.lock').open('rb') as lease:
                        fcntl.flock(lease,fcntl.LOCK_SH)
                        release=threading.Timer(2.5,lambda:fcntl.flock(lease,fcntl.LOCK_UN));release.start()
                        try:page.locator('#start').click()
                        finally:release.join()
                    # Native locator polling only: CSP stays intact. The browser
                    # forbids string evaluation by design; do not inject JS.
                    page.locator('#start:enabled, #status:has-text("ارتقا با موفقیت انجام شد")').first.wait_for(state='visible',timeout=240000)
                    status=page.locator('#status').inner_text();result['browser_status']=status;result['browser_errors']=errors;result['browser_requests']=requests_seen;result['browser_responses']=responses_seen
                    st=json.loads(state.read_text());result['browser_end_state']={'phase':(st.get('activation_journal') or {}).get('phase'),'active_version':st.get('active_version'),'pending':st.get('pending_verification') is not None,'marker':marker.exists(),'live_rules_sha256':H((root/'.htaccess').read_bytes())}
                    with zipfile.ZipFile(package) as z:result['browser_end_state']['expected_rules_sha256']=H(z.read('payload/.htaccess')+suffix)
                    page.screenshot(path=str(out.parent/'single-click-final.png'))
                    check('one actual browser click completes native database and file transition','ارتقا با موفقیت انجام شد' in status and not errors)
                    check('password removed from form and no second owner gesture',page.locator('input[name=password]').input_value()=='' and page.locator('#start').is_disabled())
                finally:browser.close()
            target=exp['target_version'];st=json.loads(state.read_text())
            with zipfile.ZipFile(package) as z:target_files={r['path']:z.read('payload/'+r['path']) for r in json.loads(z.read('manifest.json'))['files']}
            expected=producer.tree(target_files|{'.htaccess':target_files['.htaccess']+suffix})
            check('single click committed exact target and removed launcher and writer marker',st['active_version']==target and st['active_product_tree_sha256']==expected and st['activation_journal'] is None and st['pending_verification'] is None and st['staged'] is None and not marker.exists() and not (root/'sokna-first-hop.php').exists())
            check('single click retained original settings and encrypted pairing',(root/'.htaccess').read_bytes()==target_files['.htaccess']+suffix and all(snapshot(root)[n]==before[n] for n in ('config.php','install.lock','emergency.php','.user.ini')) and all(snapshot(root).get(n)==h for n,h in preserved_runtime.items()) and pairing_exact())
            q=wait_get(client(),url+'/health',lambda r:r.status_code==200 and r.json().get('version')==target);h=q.json()
            check('single click fresh health verifies migration catalog',h['ok'] and h['database']=='ready' and h['pending_migrations']==0)
            result['browser_single_click']=True;result['completed']=True;return
        page=s.get(entry,headers={'Accept':'text/html'},timeout=30)
        check('one browser action for initial transition',page.status_code==200 and 'id="transition-form"' in page.text and page.text.count('<button')==1)
        q=post(s,'advance',expected=403,token='0'*64,human=True);check('advance CSRF and no product mutation',snapshot(root)==before and state.read_bytes()==statebytes)
        marker.write_bytes(b'foreign fixture marker');os.chown(marker,rt['uid'],rt['gid'])
        j=post(s,'advance',expected=409);check('foreign maintenance marker not bypassed',j['reason']=='first_hop_other_lifecycle' and marker.read_bytes()==b'foreign fixture marker' and state.read_bytes()==statebytes)
        marker.unlink()
        with (storage/'public-update-lifecycle.lock').open('rb') as lease:
            fcntl.flock(lease,fcntl.LOCK_SH)
            release=threading.Timer(1.5,lambda:fcntl.flock(lease,fcntl.LOCK_UN));release.start()
            began=time.monotonic()
            try:j=post(s,'advance')
            finally:release.join()
            check('actual shared writer waits and automatically advances',time.monotonic()-began>=1 and j['code']=='readiness_inspected')
        check('combined initial readiness exact package, stale slot, DB and no persistent mutation',j['preflight']['environment']['ok'] and j['runtime']['qualified'] and snapshot(root)==before and state.read_bytes()==statebytes and not marker.exists())
        j=post(s,'prepare');check('private stage exact bound ZIP',j['preparation']['private_stage_verified'])
        j=post(s,'preflight');check('real metadata preflight does not claim restore proof',j['preflight']['environment']['ok'] and not marker.exists())
        def backup_apply(s):
            j=post(s,'backup');st=json.loads(state.read_text());check('actual native DB backup and restore proof',j['result']['backup_verified'] and j['result']['restore_verified'] and st['activation_journal']['lab_db_backup_verified'] and marker.exists())
            j=post(s,'advance');check('actual LSAPI applies exact bytes under retained fence',j['result']['files_applied'] and marker.exists() and json.loads(state.read_text())['activation_journal']['phase']=='first_hop_applied')
        def handoff(s):
            j=post(s,'advance');check('native handoff retains writer marker and exact pending journal',j['result']['target_ready_for_installed_owner'] and marker.exists() and json.loads(state.read_text())['activation_journal']['phase']=='pending_external_verification')
        backup_apply(s)
        # Real process/container restart after file apply while fence retained;
        # no replay of the interrupted request or manual journal alteration.
        subprocess.run(['docker','restart',name],check=True,timeout=45);s=client();wait_get(s,entry,lambda r:r.status_code==200 and 'name="csrf"' in r.text)
        check('fenced transaction survives real LSAPI restart',marker.exists() and json.loads(state.read_text())['activation_journal']['phase']=='first_hop_applied')
        handoff(s);wait_get(s,console,lambda r:r.status_code==200 and 'name="csrf"' in r.text)
        q=s.get(url+'/menu',timeout=30);check('ordinary writer remains blocked at handoff',q.status_code==503 and marker.exists())
        j=post(s,'rollback');wait_get(s,url+'/health',lambda r:r.status_code==200 and r.json().get('version')==V)
        check('native rollback restores exact JX files, ledger and pairing',snapshot(root)==before and state.read_bytes()==statebytes and not marker.exists() and pairing_exact())
        backup_apply(s);handoff(s)
        normal=client();target=exp['target_version'];pending=state.read_bytes()
        def owner_view(seconds=45):
            return wait_get(normal,console,lambda r:r.status_code==200 and 'name="csrf"' in r.text and ('id="emergency_password"' in r.text or 'action="?ui=managed&amp;action=commit"' in r.text),seconds=seconds)
        def pending_transaction():
            current=json.loads(state.read_text());journal=current.get('activation_journal') or {}
            return state.read_bytes()==pending and current.get('active_version')==V and journal.get('phase')=='pending_external_verification' and marker.exists()
        transient=(502,503,504)

        # A stale LiteSpeed rewrite response is reconciled by a fresh owner GET
        # before retrying. No POST is replayed unless the journal still proves
        # the exact pending transaction and the owner view remains unauthenticated.
        unauth_deadline=time.monotonic()+45;unauth_denied=False
        while True:
            remaining=unauth_deadline-time.monotonic()
            if remaining<=0:raise AssertionError('Unauthenticated owner check did not converge within its bounded budget.')
            page=owner_view(remaining)
            if 'id="emergency_password"' not in page.text:raise AssertionError('Fresh Emergency owner unexpectedly authenticated before login.')
            q=normal.post(console+'&action=commit',data={'csrf':csrf(page),'confirmation':'commit'},timeout=30)
            if q.status_code in transient:
                if not pending_transaction():raise AssertionError(('Unauthenticated Commit changed or lost the pending transaction',q.status_code))
                continue
            unauth_denied=q.status_code==403 or (q.status_code==200 and 'id="emergency_password"' in q.text)
            break
        check('unauthenticated Commit cannot mutate ledger',unauth_denied and pending_transaction())

        # Login is also reconciled by a new read-only GET after any transient
        # response. If the session became authenticated, do not repeat login.
        login_deadline=time.monotonic()+45
        while True:
            remaining=login_deadline-time.monotonic()
            if remaining<=0:raise AssertionError('Managed Emergency login did not converge within its bounded budget.')
            page=owner_view(remaining)
            if 'id="emergency_password"' not in page.text:break
            q=normal.post(console+'&action=login',data={'csrf':csrf(page),'emergency_password':PASS},timeout=30)
            if q.status_code in transient:
                if not pending_transaction():raise AssertionError(('Login response was transient but transaction state changed',q.status_code))
                continue
            if q.status_code!=200:raise AssertionError(('Managed Emergency login failed',q.status_code,q.text[:500]))
            page=owner_view(max(1,login_deadline-time.monotonic()))
            if 'id="emergency_password"' in page.text:raise AssertionError('Managed Emergency login did not establish the authenticated owner session.')
            break
        check('installed Emergency login establishes authenticated owner view','id="emergency_password"' not in page.text and 'name="csrf"' in page.text)

        # Invalid CSRF must be rejected by the application, not accidentally
        # counted as a pass because LiteSpeed's temporary fence returned 503.
        csrf_deadline=time.monotonic()+45
        while True:
            remaining=csrf_deadline-time.monotonic()
            if remaining<=0:raise AssertionError('Invalid-CSRF route did not converge within its bounded budget.')
            page=owner_view(remaining)
            if 'id="emergency_password"' in page.text or 'action="?ui=managed&amp;action=commit"' not in page.text:raise AssertionError('Authenticated Commit view is unavailable for CSRF rejection proof.')
            q=normal.post(console+'&action=commit',data={'csrf':'0'*48,'confirmation':'commit'},timeout=30)
            if q.status_code in transient:
                if not pending_transaction():raise AssertionError(('Invalid-CSRF attempt changed or lost the pending transaction',q.status_code))
                continue
            break
        check('installed Commit rejects invalid CSRF',q.status_code==200 and 'csrf_failed' in q.text and pending_transaction())

        # Valid Commit is retried only after a fresh owner GET proves the exact
        # transaction is still pending. If a response was lost after success,
        # the state readback ends the loop without replaying the POST.
        commit_deadline=time.monotonic()+45;page=None
        while True:
            remaining=commit_deadline-time.monotonic()
            if remaining<=0:raise AssertionError('Installed Emergency Commit did not converge within its bounded budget.')
            page=owner_view(remaining);st=json.loads(state.read_text());journal=st.get('activation_journal') or {}
            committed=(st.get('active_version')==target and journal=={} and st.get('pending_verification') is None and not marker.exists() and not (root/'sokna-first-hop.php').exists())
            if committed:break
            if not pending_transaction():raise AssertionError(('Commit reconciliation found an unexpected lifecycle state',st.get('active_version'),journal.get('phase')))
            if 'action="?ui=managed&amp;action=commit"' not in page.text:raise AssertionError('Fresh authenticated Commit form is unavailable.')
            q=normal.post(console+'&action=commit',data={'csrf':csrf(page),'confirmation':'commit'},timeout=180)
            st=json.loads(state.read_text());journal=st.get('activation_journal') or {}
            committed=(st.get('active_version')==target and journal=={} and st.get('pending_verification') is None and not marker.exists() and not (root/'sokna-first-hop.php').exists())
            if committed:page=q;break
            if q.status_code in transient:
                if not pending_transaction():raise AssertionError(('Transient Commit response did not preserve the exact pending transaction',q.status_code,journal.get('phase')))
                continue
            raise AssertionError(('Native Commit did not commit the exact target',q.status_code,q.text[-1000:],journal.get('phase')))
        st=json.loads(state.read_text())
        with zipfile.ZipFile(package) as z:target_files={r['path']:z.read('payload/'+r['path']) for r in json.loads(z.read('manifest.json'))['files']}
        target_tree=producer.tree(target_files|{'.htaccess':target_files['.htaccess']+suffix})
        if st.get('active_version')!=target:raise AssertionError(('native commit',page.status_code,page.text[-2000:],st.get('activation_journal')))
        check('native exact committed target, launcher cleanup and no pending work',st['active_product_tree_sha256']==target_tree and st['activation_journal'] is None and st['pending_verification'] is None and st['staged'] is None and not marker.exists() and not (root/'sokna-first-hop.php').exists())
        check('native commit preserves cPanel rules, ini, original config and pairing',(root/'.htaccess').read_bytes()==target_files['.htaccess']+suffix and all(snapshot(root)[n]==before[n] for n in ('config.php','install.lock','emergency.php','.user.ini')) and all(snapshot(root).get(n)==h for n,h in preserved_runtime.items()) and pairing_exact())
        q=wait_get(normal,url+'/health',lambda r:r.status_code==200 and r.json().get('version')==target);h=q.json();check('fresh target health on native LSAPI',h['ok'] and h['database']=='ready' and h['pending_migrations']==0)
        repair=root/'src/Recovery/StableRecoveryService.php';good=repair.read_bytes();committed=state.read_bytes();repair.write_bytes(b'<?php invalid fixture;');rescue=client()
        page=rescue.get(recovery_url,timeout=30);assert page.status_code==200;page=rescue.post(recovery_url+'?action=login',data={'csrf':csrf(page),'password':PASS},timeout=30)
        if page.status_code!=200 or '?action=repair' not in page.text:
            safe=re.sub(r'value="[^"]+"','value="[redacted]"',page.text[:3000])
            print('LSAPI_RECOVERY_LOGIN_DIAGNOSTIC',page.status_code,safe,flush=True)
            raise AssertionError('Recovery login did not establish authenticated repair form.')
        page=rescue.post(recovery_url+'?action=repair',data={'csrf':csrf(page),'confirm':'REPAIR'},timeout=30);repair_ok=page.status_code==200 and repair.read_bytes()==good and state.read_bytes()==committed and not marker.exists()
        if not repair_ok:
            safe_repair=re.sub(r'value=\"[^\"]+\"','value=\"[redacted]\"',page.text[:5000])
            print('LSAPI_RECOVERY_REPAIR_DIAGNOSTIC',page.status_code,safe_repair,'repair_restored',repair.read_bytes()==good,'state_unchanged',state.read_bytes()==committed,'marker',marker.exists(),flush=True)
        check('native independent recovery repairs exact file',repair_ok)
        check('native independent recovery retains exact JX host-owned resources',all(H((root/n).read_bytes())==h for n,h in preserved_runtime.items()))
        successor=exp['successor'];sp=cases/'qa-successor.zip';assert H(sp.read_bytes())==successor['package_sha256']
        page=normal.get(console,timeout=30);token=csrf(page)
        with sp.open('rb') as f:page=normal.post(console+'&action=stage',data={'csrf':token},files={'package':('qa-successor.zip',f,'application/zip')},timeout=120)
        st=json.loads(state.read_text());check('native ordinary successor binds exact committed source',isinstance(st['staged'],dict) and st['staged']['base_tree_sha256']==target_tree and st['staged']['package_sha256']==successor['package_sha256'])
        page=normal.post(console+'&action=activate',data={'csrf':csrf(page),'confirmation':'activate'},timeout=180);st=json.loads(state.read_text());check('native ordinary successor uses real backup and shared journal',isinstance(st['pending_verification'],dict) and st['pending_verification']['version']==successor['version'] and st['activation_journal']['lab_db_backup_verified'] and marker.exists())
        page=normal.post(console+'&action=commit',data={'csrf':csrf(page),'confirmation':'commit'},timeout=180);st=json.loads(state.read_text())
        with zipfile.ZipFile(sp) as z:dest={r['path']:z.read('payload/'+r['path']) for r in json.loads(z.read('manifest.json'))['files']}
        next_tree=producer.tree(dest|{'.htaccess':dest['.htaccess']+suffix})
        check('native ordinary successor exact commit and marker cleanup',st['active_version']==successor['version'] and st['active_product_tree_sha256']==next_tree and not marker.exists() and st['activation_journal'] is None and st['pending_verification'] is None)
        q=wait_get(normal,url+'/health',lambda r:r.status_code==200 and r.json().get('version')==successor['version']);h=q.json();check('native successor migrates additive schema and preserves pairing',h['ok'] and h['pending_migrations']==0 and h['applied_migrations']==14 and h['catalog_migrations']==14 and pairing_exact())
        check('native successor preserves exact runtime ini and cPanel suffix',(root/'.htaccess').read_bytes()==dest['.htaccess']+suffix and (root/'.user.ini').read_bytes()==runtime_ini and all(snapshot(root).get(n)==h for n,h in preserved_runtime.items()))
        result['completed']=True
    except Exception as e:
        result['errors'].append(type(e).__name__+':'+str(e)[:2000]);raise
    finally:
        subprocess.run(['docker','logs','--tail','80',name],check=False,timeout=15)
        subprocess.run(['docker','exec',name,'sh','-c','tail -n 100 /usr/local/lsws/logs/error.log /usr/local/lsws/logs/stderr.log 2>/dev/null || true'],check=False,timeout=20)
        subprocess.run(['docker','rm','-f',name],check=False,timeout=30)
        result['passed']=len(results);out.write_text(json.dumps(result,indent=2,sort_keys=True)+'\n')


if __name__=='__main__':
    p=argparse.ArgumentParser();p.add_argument('--repo',type=pathlib.Path,required=True);p.add_argument('--origin',type=pathlib.Path,required=True);p.add_argument('--out',type=pathlib.Path,required=True);p.add_argument('--product-cases',type=pathlib.Path);p.add_argument('--single-browser-only',action='store_true');a=p.parse_args();run_product(a.repo,a.origin,a.product_cases,a.out,a.single_browser_only) if a.product_cases is not None else run(a.repo,a.origin,a.out)
