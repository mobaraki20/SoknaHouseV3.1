"""C58 native schema3 GUI integration on disposable exact C37 infrastructure.
The same physical lab is re-prepared as a pristine target; retained queue case
has a real SQLite file to archive. This is not a full cross-machine reinstall."""
import os,pathlib,json,zipfile,hashlib,subprocess,secrets,shutil,sqlite3
P=pathlib.Path
assert os.environ.get('GITHUB_ACTIONS')=='true' and os.environ.get('RUNNER_ENVIRONMENT')=='github-hosted'
root=P(os.environ['SOKNA_C50_FIXTURE_ROOT']).resolve();tmp=P(os.environ['RUNNER_TEMP']).resolve()
assert root.is_relative_to(tmp/'c36-clean') and root==P(os.environ['SOKNA_QA_INFRA_ROOT']).resolve()
password=os.environ['SOKNA_C50_FIXTURE_PASSWORD'];assert password.startswith('QaC36') and len(password)==37
sha=lambda p:hashlib.sha256(p.read_bytes()).hexdigest()
candidate=list((P.cwd()/'hn4').rglob('LOCAL-231HN4-CLEAN-WEB-QA-NOT-INSTALL.zip'));assert len(candidate)==1 and sha(candidate[0])=='acba62b4b326fb59e95a03df87ea442efd0e154072a857d8489241897b0a0d74'
web=root/'Web';php=root/'Infrastructure/PHP/php.exe';ini=root/'Infrastructure/PHP/php.ini';out=tmp/'c58-native-receipt';out.mkdir()
with zipfile.ZipFile(candidate[0]) as z:
 assert z.testzip() is None
 for n in z.namelist():assert (web/n).resolve().is_relative_to(web.resolve())
 z.extractall(web)
def php_run(code,args=(),input=None):
 p=subprocess.run([str(php),'-c',str(ini),'-r',code,*map(str,args)],input=input,text=True,capture_output=True,timeout=420)
 if p.returncode:raise RuntimeError('PHP_FIXTURE_FAILED_'+str(p.returncode))
 return p.stdout
def setup(name):
 config={'data_dir':str(root/'Data'),'db':{'host':'127.0.0.1','port':'3306','name':name,'user':'root','pass':password},'create_database':True,'admin_user':'ci-c58-admin','admin_password':secrets.token_urlsafe(24),'cafe_name':'C58 disposable','table_count':3}
 code=r'''require $argv[1].'/bootstrap.php';$x=json_decode(stream_get_contents(STDIN),true,32,JSON_THROW_ON_ERROR);$s=new \Sokna\Local\Setup\BrowserSetupService($argv[2],$argv[1]);echo json_encode($s->installNew($x),JSON_THROW_ON_ERROR);'''
 j=json.loads(php_run(code,(web,root),json.dumps(config)));assert j['success'] and j['health']['migrations_applied']==98
 return j['installation_id']
def query(sql,db):
 exe=list((root/'Infrastructure/MariaDB').rglob('mariadb.exe'));assert len(exe)==1
 p=subprocess.run([str(exe[0]),'--no-defaults','--protocol=tcp','--host=127.0.0.1','--port=3306','--user=root','--batch','--skip-column-names','--database='+db,'--execute='+sql],env=dict(os.environ,MYSQL_PWD=password),capture_output=True,text=True,timeout=90)
 if p.returncode:raise RuntimeError('FIXTURE_SQL_FAILED')
 return p.stdout.strip()
def gui(phase,manifest=''):
 d=out/phase;d.mkdir()
 env=dict(os.environ,SOKNA_C58_NATIVE='YES',SOKNA_C58_PHASE=phase,SOKNA_C58_QA_MANIFEST=manifest,SOKNA_C58_QA_BACKUP_PASSWORD=passphrase)
 exe=tmp/'c58-ui/SoknaSetupUi.exe';p=subprocess.run([str(exe),'--c58-disaster-gui-native',str(d)],env=env,timeout=1100)
 if p.returncode:raise RuntimeError('C58_NATIVE_GUI_EXIT_'+str(p.returncode))
 j=json.loads((d/'gui-receipt.json').read_text(encoding='utf-8-sig'));assert j['status']=='PASS' and all(j['checks'].values()) and not j['operational_ready']
 return d
passphrase='fixture-'+secrets.token_urlsafe(24)
source='sokna_ci_c58_source';target='sokna_ci_c58_target'
# Establish the exact clean Web using the existing HTTP setup contract on
# the already running native prerequisite services. Independent clean receipt.
import urllib.request,http.cookiejar
infra=json.loads((root/'Infrastructure/infrastructure-state.json').read_text(encoding='utf-8-sig'))
origin=infra['endpoints']['local_web']['origin']
session=urllib.request.build_opener(urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar()))
def api(action,body=None):
 req=urllib.request.Request(origin+'/setup/api.php?action='+action,data=None if body is None else json.dumps(body).encode(),headers={'Content-Type':'application/json'})
 with session.open(req,timeout=420) as response:return json.load(response)
s=api('status');assert s['success'] and s['preflight']['ok'] and s['setup']['state']=='new'
config=dict(csrf=s['csrf'],data_dir=str(root/'Data'),db=dict(host='127.0.0.1',port='3306',name=source,user='root',password=password,**{'pass':password}),create_database=True,admin_user='ci-c59-admin',admin_password=secrets.token_urlsafe(24),cafe_name='C59 disposable',table_count=3)
res=api('install_new',config);assert res['success'] and res['state']=='installed' and res['health']['migrations_applied']==98
source_id=json.loads((root/'install.lock').read_text(encoding='utf-8-sig'))['installation_id']
s=api('status');assert s['setup']['installed'] and s['setup']['binding_current']
with session.open(origin+'/login.php',timeout=30) as resp:
 assert resp.status==200 and resp.headers.get('X-Sokna-Build')=='3.0.0-g6.2-workspace.231hn4-disaster-recovery-20261217'
assert query('SELECT COUNT(*) FROM schema_migrations',source)=='98'
assert query("SELECT COUNT(*) FROM users WHERE username='ci-c59-admin' AND role='admin'",source)=='1'
(out/'clean-web-receipt.json').write_text(json.dumps({'status':'PASS_EXACT_HN4_CLEAN_WEB_HTTP_SETUP','web_sha256':sha(candidate[0]),'native_windows':True,'actual_http_setup':True,'actual_mariadb':True,'actual_apache':True,'migration_count':98,'binding_current':True,'login_readback':True,'synthetic_fixture':True,'full_services_composition_tested':False,'production_authorized':False},indent=2))
query("INSERT INTO settings(setting_key,setting_value) VALUES('qa.c58.restore.marker','preserve-5817'); INSERT INTO print_jobs(public_token,idempotency_key,job_type,destination_key,status,payload_json,content_sha256,entity_type) VALUES(REPEAT('8',32),'qa-c58-old-print','test','prep_shared','pending','{}',SHA2('{}',256),'test');",source)
d=gui('export');manifest=(d/'manifest-path.txt').read_text(encoding='utf-8-sig').strip();assert P(manifest).is_file()
(d/'manifest-path.txt').unlink()
# Keep all source data/identity in the disposable fixture, do not erase it.
archive=tmp/'c58-source-app-retained';archive.mkdir()
for name in ('config.php','install.lock'):
 shutil.move(root/name,archive/name)
shutil.move(web/'.sokna-installation.json',archive/'.sokna-installation.json')
for p in (root/'Data').iterdir():
 if p.name.casefold()=='mariadb':continue
 shutil.move(p,archive/p.name)
target_id=setup(target);assert target_id!=source_id
data=P(os.environ['ProgramData'])/'SOKNA';q=data/'print-worker'
mode=os.environ['SOKNA_C58_FIXTURE'];assert mode in ('fresh','retained-queue')
assert not q.exists()
queue_pin=None
if mode=='retained-queue':
 q.mkdir(parents=True)
 with sqlite3.connect(q/'queue.db') as c:
  c.execute('CREATE TABLE local_jobs(attempt_id INTEGER PRIMARY KEY,state TEXT,local_receipt_id TEXT)')
  c.execute("INSERT INTO local_jobs VALUES(5817,'Unknown','disposable-old-receipt')");c.commit();c.execute('PRAGMA wal_checkpoint(TRUNCATE)')
 queue_pin=sha(q/'queue.db')
# Compare the direct exact CLI call with the GUI transport using the same
# fixture. Never output a passphrase or decrypted backup content.
diag=r'''$argv=array_slice($argv,1);$argc=count($argv);$_SERVER['argv']=$argv;$_SERVER['argc']=$argc;try{require $argv[0];}catch(Throwable $e){$c=$e instanceof \Sokna\Local\Domain\Recovery\RecoveryException?$e->errorCode:'inspect_uncaught';fwrite(STDERR,'SOKNA_DIAG '.json_encode(['code'=>$c,'kind'=>get_class($e),'file'=>basename($e->getFile()),'line'=>$e->getLine()]).PHP_EOL);exit(1);}'''
import re
sourcefile=manifest.removesuffix('.recovery.json')+'.skbf'
p=subprocess.run([str(php),'-c',str(ini),'-d','display_errors=stderr','-r',diag,'--',str(web/'tools/business-backup.php'),'inspect','--passphrase-stdin','--input='+sourcefile],input=passphrase,text=True,capture_output=True,timeout=240)
report={'exit':p.returncode}
for line in p.stderr.splitlines():
 if line.startswith('SOKNA_DIAG '):
  try:
   obj=json.loads(line[11:]);report['diagnostic']={k:v for k,v in obj.items() if k in ('code','kind','file','line') and (isinstance(v,int) or re.fullmatch(r'[A-Za-z0-9_.\\-]{1,100}',str(v)))}
  except ValueError:pass
if p.returncode==0:
 try:
  obj=json.loads(p.stdout);report.update(stream_verified=obj.get('stream_verified'),target_ready=obj.get('target_ready'),target_issue=(obj.get('target_issue') or {}).get('code'))
 except ValueError:report['json_valid']=False
(out/'direct-inspect-receipt.json').write_text(json.dumps(report,indent=2))
gui('restore',manifest)
assert query("SELECT setting_value FROM settings WHERE setting_key='qa.c58.restore.marker'",target)=='preserve-5817'
assert query("SELECT COUNT(*) FROM print_jobs WHERE idempotency_key='qa-c58-old-print' AND recovery_archived_at IS NOT NULL AND status='pending'",target)=='1'
assert query("SELECT COUNT(*) FROM print_jobs WHERE idempotency_key='qa-c58-old-print' AND recovery_archived_at IS NULL",source)=='1'
assert query("SELECT setting_value FROM settings WHERE setting_key='installation.id'",target)==target_id
assert query('SELECT COUNT(*) FROM schema_migrations',target)=='98'
assert not q.exists()
jd=data/'Installer/disaster-v1/current.json';j=json.loads(jd.read_text(encoding='utf-8-sig'))
assert j['Phase']=='local_restore_committed_pairing_pending'
if queue_pin:assert sha(P(j['ArchivePath'])/'queue.db')==queue_pin
def state(name):
 r=subprocess.check_output(['powershell','-NoProfile','-NonInteractive','-Command',f"(Get-Service {name}).Status.ToString()"],text=True).strip();return r
assert state('SoknaApache')=='Stopped' and state('SoknaMariaDB')=='Running'
assert subprocess.check_output(['powershell','-NoProfile','-NonInteractive','-Command',"(Get-ItemProperty 'HKLM:\\SYSTEM\\CurrentControlSet\\Services\\SoknaApache').Start"],text=True).strip()=='4'
(out/'integrated-receipt.json').write_text(json.dumps({'status':'PASS_C58_PREPARED_TARGET_GUI_SCHEMA3','scenario':mode,'native_windows':True,'actual_hn4_web_sha256':sha(candidate[0]),'real_gui_export':True,'real_gui_restore':True,'real_mariadb':True,'source_unchanged':True,'target_identity_preserved':True,'source_print_pending_unchanged':True,'target_print_history_archived':True,'physical_sqlite_preserved':bool(queue_pin),'apache_fenced':True,'database_running':True,'pristine_target_only':True,'same_machine_fixture':True,'old_agent_native_pairing_tested':False,'full_offline_kit':False,'operational_ready':False,'production_authorized':False},indent=2))
