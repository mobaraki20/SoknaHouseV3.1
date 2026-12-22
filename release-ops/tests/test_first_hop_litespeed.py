#!/usr/bin/env python3
"""Native LiteSpeed Enterprise fence capability only, never a release receipt.
Uses official disposable trial image, synthetic routes and pinned JX rules.
No actual cafe config, credentials, files or database. No Apache emulation.
"""
import argparse, hashlib, json, os, pathlib, subprocess, tempfile, time, zipfile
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

if __name__=='__main__':
    p=argparse.ArgumentParser();p.add_argument('--repo',type=pathlib.Path,required=True);p.add_argument('--origin',type=pathlib.Path,required=True);p.add_argument('--out',type=pathlib.Path,required=True);a=p.parse_args();run(a.repo,a.origin,a.out)
