"""Actual Windows PHP/MariaDB dependency smoke test for current software-only Local.
No production host, installed services, private input, Apache or full installer claim.
"""
import hashlib,json,os,pathlib,secrets,shutil,socket,subprocess,sys,time,zipfile
P=pathlib.Path
def H(p):
    with p.open('rb') as f:return hashlib.file_digest(f,'sha256').hexdigest()
def need(ok,msg):
    if not ok: raise RuntimeError(msg)
need(os.name=='nt' and os.getenv('GITHUB_ACTIONS')=='true' and os.getenv('RUNNER_ENVIRONMENT')=='github-hosted' and os.getenv('SOKNA_QA_DISPOSABLE')=='YES','disposable Windows hosted runner required')
r=P(os.environ['RUNNER_TEMP']).resolve();kit=P(sys.argv[1]).resolve();out=r/'vendor-runtime-receipt';out.mkdir(exist_ok=True)
work=r/'vendor-runtime-local';work.mkdir();root=work/'fixture';web=root/'Web';web.mkdir(parents=True)
def pinned(name,digest,size=None):
    matches=[p for p in kit.rglob(name) if p.is_file() and not p.is_symlink()]
    need(len(matches)==1,'unique original input required '+name);p=matches[0]
    need(H(p)==digest and (size is None or p.stat().st_size==size),'vendor input drift '+name);return p
lock=pinned('release-lock.json','59ed1ba9e83023ff0ddba0ba2cbe17dd644d91fa2f74f1927618a5d465984229')
exe=pinned('SOKNA-Prerequisites-Setup-1.0.32.exe','9441b18921355d5da3f453aa54d094c31807cbf4b4d532550092b2e21aebedb8',35883819)
expected={'php':('8.5.13','792fe1553895ee98f9bc3c9d50c539910f7d0066676a6523207ca91429d4d475'),'mariadb':('11.4.14','a5ce9558d2af6fd960185719a2b0659a2dd9dc91ef0ef772d22b7ce241a72c3c')}
entries={x['dependency']:x for x in json.loads(lock.read_text(encoding='utf-8-sig'))['artifacts']};vendors={}
for k,(v,digest) in expected.items():
    e=entries[k];need((e['version'],e['sha256'])==(v,digest),'vendor lock version drift');vendors[k]=pinned(e['filename'],digest,e['size'])
source=r/'vendor-runtime-source/SOKNA-LOCAL-SCM-OPS-C82-R6-SOFTWARE-ONLY.zip';source_sha='fa395922b01bee8fbbe6c731caa90e65b8233edbb9441a363c9efca8201d9f62'
need(H(source)==source_sha,'source archive pin')
def extract(archive,dest,expected_count=None):
    with zipfile.ZipFile(archive) as z:
        names=z.namelist();need(len(names)==len(set(names)) and z.testzip() is None,'archive integrity')
        if expected_count is not None:need(len(names)==expected_count,'source archive count')
        need(all(not pathlib.PurePosixPath(n).is_absolute() and '..' not in pathlib.PurePosixPath(n).parts and '\\' not in n for n in names),'archive path')
        z.extractall(dest)
extract(source,web,637);need(not (web/'resources/H297_MENU_PRODUCT_MODEL_V2.json').exists(),'software-only scope')
phpdir=work/'php';phpdir.mkdir();extract(vendors['php'],phpdir);php=phpdir/'php.exe';need(php.is_file(),'PHP exe')
ini=work/'php.ini';ini.write_text('extension_dir="'+str(phpdir/'ext').replace('\\','/')+'"\n'+'\n'.join('extension='+n for n in ('pdo_mysql','mbstring','gd','curl','zip','sodium','openssl','fileinfo'))+'\ndate.timezone=UTC\nmemory_limit=256M\ndisplay_errors=stderr\nerror_reporting=E_ALL\n',encoding='ascii')
def php_run(*args, data=None):
    q=subprocess.run([str(php),'-c',str(ini),*map(str,args)],input=data,encoding='utf-8',errors='replace',capture_output=True,timeout=300)
    need(q.returncode==0,'actual PHP execution failed (exit '+str(q.returncode)+')');return q
pinfo=php_run('-r','echo json_encode([PHP_VERSION,PHP_ZTS,PHP_INT_SIZE]);');need(json.loads(pinfo.stdout)==['8.5.13',True,8],'exact Windows PHP TS runtime')
# Same administrative extraction and private portable DB pattern as existing Windows offline QA.
portable=work/'portable';portable.mkdir()
subprocess.run(['msiexec.exe','/a',str(vendors['mariadb']),'/qn',f'TARGETDIR={portable}'],check=True,timeout=180)
initializer=next((p for n in ('mariadb-install-db.exe','mysql_install_db.exe') for p in portable.rglob(n)),None);need(initializer is not None,'vendor DB initializer')
bins=initializer.parent;data=work/'database';password=secrets.token_hex(24)
with socket.socket() as s:s.bind(('127.0.0.1',0));port=s.getsockname()[1]
q=subprocess.run([str(initializer),f'--datadir={data}',f'--port={port}',f'--password={password}','--silent'],capture_output=True,timeout=120);need(q.returncode==0,'isolated database initialization')
cli=bins/('mariadb.exe' if (bins/'mariadb.exe').exists() else 'mysql.exe');server=bins/('mariadbd.exe' if (bins/'mariadbd.exe').exists() else 'mysqld.exe')
client=[str(cli),'--no-defaults','--host=127.0.0.1',f'--port={port}','--user=root','--protocol=tcp','--batch','--skip-column-names'];env=dict(os.environ,MYSQL_PWD=password)
with (work/'db.log').open('wb') as log:
    proc=subprocess.Popen([str(server),'--no-defaults',f'--basedir={bins.parent}',f'--datadir={data}','--bind-address=127.0.0.1',f'--port={port}','--console'],stdout=log,stderr=subprocess.STDOUT)
    try:
        for _ in range(60):
            ping=subprocess.run([*client,'--connect-timeout=2','-e','SELECT VERSION()'],capture_output=True,env=env,timeout=8)
            if ping.returncode==0:need(ping.stdout.startswith(b'11.4.14'),'exact MariaDB version');break
            need(proc.poll() is None,'isolated MariaDB exited');time.sleep(1)
        else:raise RuntimeError('isolated MariaDB not ready')
        settings={'data_dir':str(root/'Data'),'db':{'host':'127.0.0.1','port':str(port),'name':'c82_vendor_runtime','user':'root','pass':password},'admin_user':'vendor-owner','admin_password':secrets.token_hex(24),'cafe_name':'Disposable QA Cafe','table_count':2}
        result=php_run(P(__file__).with_suffix('.php'),root,data=json.dumps(settings));receipt=json.loads(result.stdout)
        need(receipt['status']=='PASS_EXACT_VENDOR_RUNTIME_BUSINESS_SMOKE_SCOPE' and all(x is True for x in receipt['checks'].values()),'business runtime smoke scope')
        receipt.update(source_sha256=source_sha,prerequisites_exe_sha256=H(exe),dependency_lock_sha256=H(lock),vendor_pins={k:expected[k][1] for k in expected},php_diagnostic_lines=len([x for x in (pinfo.stderr+'\n'+result.stderr).splitlines() if x.strip()]),apache_http_tested=False,full_installer_tested=False)
        (out/'receipt.json').write_text(json.dumps(receipt,indent=2)+'\n',encoding='utf-8')
        print(receipt['status'],len(receipt['checks']),'business checks; actual PHP TS and MariaDB vendor bytes')
    finally:
        if proc.poll() is None:
            subprocess.run([*client,'-e','SHUTDOWN'],env=env,capture_output=True,timeout=12)
            try:proc.wait(timeout=30)
            except subprocess.TimeoutExpired:proc.terminate();proc.wait(timeout=10)
