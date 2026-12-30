"""Exact historical 38G -> 38H, ordinary paired Local publisher, isolated CI only."""
import base64, hashlib, json, os, pathlib, pwd, re, socket, subprocess, sys, tempfile, time, zipfile
import requests

def h(b): return hashlib.sha256(b).hexdigest()
def digest(m): return h(b''.join(k.encode()+b'\0'+v.encode()+b'\n' for k,v in sorted(m.items())))
def php(code,*args,cert=None):
    cmd=['php']
    if cert: cmd+=['-d','openssl.cafile='+str(cert)]
    return subprocess.check_output(cmd+['-r',code,*map(str,args)],text=True,timeout=240)
def put(root,name,blob):
    p=root/name;p.parent.mkdir(parents=True,exist_ok=True);p.write_bytes(blob)
def jwrite(p,value): p.write_text(json.dumps(value),encoding='utf-8')
def check(name,ok):
    assert ok,name
    print('PASS',name,flush=True)
origin,g,hzip,local,receipt=map(pathlib.Path,sys.argv[1:6])
new_candidate_receipt=pathlib.Path(sys.argv[6]) if len(sys.argv)==7 else None
assert len(sys.argv) in (6,7)
assert os.geteuid()==0 and os.environ.get('SOKNA_QA_DISPOSABLE')=='YES'
assert h(origin.read_bytes())=='080d62d0288afa345754bd891a0f356b437bf8839bd1c1949a2b7cebc5756cae'
baseline_sha=h(g.read_bytes())
if new_candidate_receipt:
    build=json.loads(new_candidate_receipt.read_bytes())
    assert build['version']=='3.1.1-g3.6-workspace.38i' and build['package']==hzip.name and not build['production_authorized'] and not build['installation_authorized']
    assert h(hzip.read_bytes())==build['package_sha256']
    assert baseline_sha in ('33048f0c5be75e3b9548371d39bd80562bd293725b7cfcdfd85756a8f58be86f','69c44aec6c03c2990cc8a93a10b97733d90abf630bd7a02cbd9332f220ca7ed3')
else:
    assert baseline_sha=='33048f0c5be75e3b9548371d39bd80562bd293725b7cfcdfd85756a8f58be86f'
    assert h(hzip.read_bytes())=='69c44aec6c03c2990cc8a93a10b97733d90abf630bd7a02cbd9332f220ca7ed3'
suffix=('\n# php -- BEGIN cPanel-generated handler, do not edit\n'
'# Set the “ea-php82” package as the default “PHP” programming language.\n'
'<IfModule mime_module>\n  AddHandler application/x-httpd-ea-php82 .php .php8 .phtml\n</IfModule>\n'
'# php -- END cPanel-generated handler, do not edit\n').encode()
def manifest(z): return json.loads(z.read('manifest.json'))
def payload(z):
    m=manifest(z);blobs={}
    for f in m['files']:
        p=f['path'];b=z.read('payload/'+p)
        assert len(b)==f['size'] and h(b)==f['sha256']
        blobs[p]=b
    assert digest({k:h(v) for k,v in blobs.items()})==m['target_managed_tree_sha256']
    blobs['.htaccess']+=suffix
    return m,blobs
with zipfile.ZipFile(g) as z: gm,gb=payload(z)
with zipfile.ZipFile(hzip) as z: hm,hb=payload(z)
rawg=digest({k:h(v) for k,v in gb.items()});rawh=digest({k:h(v) for k,v in hb.items()})
expected_raw={'3.0.0-g3.6-workspace.38g':'987166462aee2a6e05092a01860be50bfea47c123c779ce0e4389f85f55588ec','3.1.0-g3.6-workspace.38h':'016360a8dfe2ba243af09675130b53367d2d29c49cf3a4f4b75fe50be543c680'}
check('exact baseline package bytes and reconstructed cPanel tree',rawg==expected_raw[gm['version']])
if new_candidate_receipt:
    assert hm['version']==build['version'] and hm['target_managed_tree_sha256']==build['target_tree_sha256']
    assert any(b['version']==gm['version'] and b['managed_tree_sha256']==gm['target_managed_tree_sha256'] for b in hm['compatibility']['supported_baselines'])
with tempfile.TemporaryDirectory(prefix='sokna-ordinary38g-') as td:
    t=pathlib.Path(td);t.chmod(0o755)
    root=t/'web';root.mkdir();storage=t/'private';storage.mkdir(mode=0o700)
    for name in ['emergency','routine-update-v2']:(storage/name).mkdir(mode=0o700)
    (storage/'public-update-lifecycle.lock').touch()
    for n,b in gb.items():put(root,n,b)
    with zipfile.ZipFile(origin) as z:
        identity=json.loads(z.read('tools/clean-install-identity-v1.json'))
        preserved={}
        for f in identity['protected_files']:
            n=f['path'];b=z.read(n);assert h(b)==f['sha256'];preserved[n]=b
        for n in ['resources/H297_MENU_PRODUCT_MODEL_V2.json','resources/MAINTENANCE_V4_S7E5D1B2A_OWNER_HOOKS.json','resources/MAINTENANCE_V4_S7E5D1B_SHARED_OWNER_PROTOCOL.json']:preserved[n]=z.read(n)
        for n,b in preserved.items():
            assert n not in gb;put(root,n,b)
    with socket.socket() as sock:sock.bind(('127.0.0.1',0));port=sock.getsockname()[1]
    url=f'https://127.0.0.1:{port}'
    cfg={'app':{'storage_dir':str(storage),'base_path':'','base_url':url,'default_installation_id':'fixture-installation'},'db':{'host':'127.0.0.1','port':'33306','name':'scm_first_hop_qa','user':'scm_first_hop_qa','pass':'scm-fixture-only-password','charset':'utf8mb4'},'relay':{'secret_encryption_key_base64':base64.b64encode(b'Q'*32).decode()}}
    (root/'config.php').write_text('<?php return '+php('echo var_export(json_decode($argv[1],true),true);',json.dumps(cfg))+';')
    jwrite(root/'install.lock',{'format':'sokna-public-install-lock-v1','public_instance_id':'fixture-ordinary'})
    pw=php('echo password_hash($argv[1],PASSWORD_DEFAULT);','fixture-only-emergency-not-used')
    jwrite(storage/'emergency/access.json',{'format':'sokna-public-emergency-access-v1','password_hash':pw})
    init=r'''
$root=$argv[1];require $root.'/src/Core/Config.php';require $root.'/src/Core/Database.php';require $root.'/src/Core/Migrations.php';
$c=\Sokna\PublicEdge\Core\Config::fromArray(require $root.'/config.php');$db=\Sokna\PublicEdge\Core\Database::connect($c);
$m=new \Sokna\PublicEdge\Core\Migrations($db,$root.'/database/migrations');$m->migrate();if(count($m->verifiedAppliedVersions())!==13)throw new RuntimeException('fixture schema');
$db->exec("INSERT INTO installations(installation_id,display_name) VALUES('fixture-installation','fixture sentinel')");
require $root.'/src/Emergency/PublicUpdateException.php';require $root.'/src/Emergency/PairingSecretStore.php';
$pair=new \Sokna\PublicEdge\Emergency\PairingSecretStore($db,$c->string('relay.secret_encryption_key_base64'));$pair->put('fixture-installation',str_repeat('P',48));
echo hash('sha256',(string)$db->query("SELECT secret_ciphertext FROM installation_pairing_secrets WHERE installation_id='fixture-installation'")->fetchColumn());
'''
    pairsha=php(init,root)
    ld=php(r'''$root=$argv[1];require $root.'/src/Update/RoutinePublicUpdateService.php';$s=new \Sokna\PublicEdge\Update\RoutinePublicUpdateService($root,$argv[2],$root.'/resources/update-trust-v1.json');if($s->managedTreeDigest()!==$argv[3])throw new RuntimeException('fixture managed tree mismatch');echo (new ReflectionMethod($s,'legacyRecoveryDigest'))->invoke($s);''',root,storage,rawg)
    state=storage/'routine-update-v2/state.json'
    jwrite(state,{'format':'sokna-public-routine-update-state-v2','schema_version':2,'managed_tree_policy':'sokna-public-runtime-excluded-v1','active_version':gm['version'],'active_product_tree_sha256':rawg,'active_managed_tree_sha256':ld,'active_recovery_sha256':h((root/'src/Recovery/StableRecoveryService.php').read_bytes()),'previous_version':'','lkg_recovery_id':'','db_forward_fence':None,'pending_verification':None,'activation_journal':None,'staged':None,'history':[]})
    before={n:h((root/n).read_bytes()) for n in [*preserved,'config.php','install.lock']}
    sess=t/'sessions';sess.mkdir(mode=0o700)
    u=pwd.getpwnam('www-data')
    for p in [root,*root.rglob('*'),storage,*storage.rglob('*'),sess]:os.chown(p,u.pw_uid,u.pw_gid)
    cert=t/'cert.pem';key=t/'key.pem'
    subprocess.run(['openssl','req','-x509','-newkey','rsa:2048','-nodes','-days','1','-subj','/CN=localhost','-addext','subjectAltName=DNS:localhost,IP:127.0.0.1','-keyout',str(key),'-out',str(cert)],check=True,capture_output=True)
    mods={'mpm_prefork':'mpm_prefork_module','authz_core':'authz_core_module','dir':'dir_module','rewrite':'rewrite_module','headers':'headers_module','ssl':'ssl_module','socache_shmcb':'socache_shmcb_module','mime':'mime_module','env':'env_module'}
    ver=php('echo PHP_MAJOR_VERSION.".".PHP_MINOR_VERSION;')
    log=t/'error.log';conf=t/'httpd.conf'
    conf.write_text('ServerRoot /etc/apache2\nServerName localhost\n'+''.join(f'LoadModule {mod} /usr/lib/apache2/modules/mod_{name}.so\n' for name,mod in mods.items())+f'''LoadModule php_module /usr/lib/apache2/modules/libphp{ver}.so
PidFile {t}/httpd.pid
ErrorLog {log}
LogLevel warn
User www-data
Group www-data
TypesConfig /etc/mime.types
Listen 127.0.0.1:{port}
<VirtualHost 127.0.0.1:{port}>
DocumentRoot "{root}"
<Directory "{root}">
AllowOverride All
Require all granted
</Directory>
<FilesMatch "\\.php$">
SetHandler application/x-httpd-php
</FilesMatch>
php_value session.save_path "{sess}"
php_flag opcache.enable Off
php_value openssl.cafile "{cert}"
SSLEngine on
SSLCertificateFile {cert}
SSLCertificateKeyFile {key}
</VirtualHost>
''')
    subprocess.run(['apache2','-f',str(conf),'-t'],check=True,capture_output=True)
    srv=subprocess.Popen(['apache2','-f',str(conf),'-DFOREGROUND'],stdout=subprocess.DEVNULL,stderr=subprocess.DEVNULL,start_new_session=True)
    try:
        for i in range(60):
            try:
                with socket.create_connection(('127.0.0.1',port),timeout=.1):break
            except OSError:time.sleep(.1)
        p=requests.get(url+'/health',verify=str(cert),timeout=10)
        check('old receiver health over verified HTTPS',p.status_code==200 and p.json().get('ok') is True)
        # Actual Local sender and signed wire client, no HTTP mocks. Projection builder
        # is deliberately uninitialized: no guest projection methods are used by update.
        sender=r'''
require $argv[1].'/apps/local/bootstrap.php';
$c=\Sokna\Local\Core\Config::fromArray(['installation'=>['id'=>'fixture-installation'],'public'=>['base_url'=>$argv[2],'shared_secret'=>str_repeat('P',48)],'app'=>['data_dir'=>$argv[4]]]);
$o=new \Sokna\Local\Core\Observability($argv[4]);
$db=new PDO('sqlite::memory:');
$b=(new ReflectionClass(\Sokna\Local\Domain\PublicEdge\PublicProjectionBuilder::class))->newInstanceWithoutConstructor();
$client=new \Sokna\Local\Domain\PublicEdge\PublicEdgeSyncClient($c,null,$o);
$p=new \Sokna\Local\Domain\PublicEdge\PublicEdgePublisherService($db,$client,$b,$o,$argv[6]);
try {
$s=$p->updateStatus();if(($s['routine_update']['active_version']??'')!==$argv[5])throw new RuntimeException('old active version mismatch');
$p->stageUpdate($argv[3]);fwrite(STDERR,"PASS actual Local stage\n");
$a=$p->activateUpdate();fwrite(STDERR,"PASS actual Local activate and Commit\n");
$end=$p->updateStatus();echo json_encode(['result'=>$a,'final'=>$end],JSON_THROW_ON_ERROR);
}catch(Throwable $e){fwrite(STDERR,get_class($e).': '.$e->getMessage()."\n");if($e instanceof \Sokna\Local\Domain\PublicEdge\PublicEdgeSyncException)fwrite(STDERR,$e->errorCode."\n");throw $e;}
'''
        data=t/'local-data';data.mkdir()
        result=json.loads(php(sender,local,url,hzip,data,gm['version'],'3.1.9' if new_candidate_receipt else '3.1.8',cert=cert))
        after=json.loads(state.read_text())
        check('actual ordinary Commit exact new active version and tree',after['active_version']==hm['version'] and after['active_product_tree_sha256']==rawh)
        check('no pending activation or stage',all(after.get(k) is None for k in ['pending_verification','activation_journal','staged','db_forward_fence']))
        check('exact target managed bytes including cPanel suffix',all((root/n).read_bytes()==b for n,b in hb.items()))
        check('protected runtime files and config preserved',all(h((root/n).read_bytes())==v for n,v in before.items()))
        pairafter=php(r'''$root=$argv[1];require $root.'/src/Core/Config.php';require $root.'/src/Core/Database.php';require $root.'/src/Core/Migrations.php';$c=\Sokna\PublicEdge\Core\Config::fromArray(require $root.'/config.php');$db=\Sokna\PublicEdge\Core\Database::connect($c);$m=new \Sokna\PublicEdge\Core\Migrations($db,$root.'/database/migrations');if(count($m->verifiedAppliedVersions())!==13)throw new RuntimeException('schema');echo hash('sha256',(string)$db->query("SELECT secret_ciphertext FROM installation_pairing_secrets WHERE installation_id='fixture-installation'")->fetchColumn());''',root)
        check('pairing ciphertext and all 13 migrations preserved',pairafter==pairsha)
        end=result['final']['routine_update'];check('signed final status clear',end['active_version']==hm['version'] and end.get('maintenance_release_pending',False) is False)
        receipt.parent.mkdir(parents=True,exist_ok=True)
        jwrite(receipt,{'scope':'disposable exact ordinary '+gm['version']+' to '+hm['version']+'; actual Local sender, HTTPS Apache PHP '+ver+' MariaDB; synthetic pairing and ledger; not production','baseline_version':gm['version'],'target_version':hm['version'],'source_package_sha256':h(g.read_bytes()),'target_package_sha256':h(hzip.read_bytes()),'baseline_raw_tree':rawg,'target_raw_tree':rawh,'active_version':after['active_version'],'stage_activate_commit':'PASS','migration_count':13,'pairing_preserved':True,'protected_preserved':True,'maintenance_clear':True})
    finally:
        srv.terminate()
        try:srv.wait(timeout=10)
        except subprocess.TimeoutExpired:srv.kill();srv.wait()
        if log.exists():print(log.read_text(errors='replace')[-10000:],flush=True)
