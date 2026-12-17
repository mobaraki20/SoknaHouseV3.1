import os,sys,json,time,secrets,subprocess
from pathlib import Path
assert os.environ.get('GITHUB_ACTIONS')=='true' and os.environ.get('RUNNER_ENVIRONMENT')=='github-hosted'
fixture_run=os.environ.get('C54_SOURCE_RUN_ID',os.environ['GITHUB_RUN_ID'])
if fixture_run!=os.environ['GITHUB_RUN_ID']:assert fixture_run=='49930364824' and os.environ['C54_MODE']=='target'
root=Path(os.environ['SOKNA_C50_FIXTURE_ROOT']).resolve()
assert root.is_relative_to(Path(os.environ['RUNNER_TEMP']).resolve()/'c36-clean') and root.name==('Sokna-Infra-QA-'+fixture_run) and root==Path(os.environ['SOKNA_QA_INFRA_ROOT']).resolve() and root.drive.casefold()!=os.environ['SystemDrive'].casefold()
password=os.environ.pop('SOKNA_C50_FIXTURE_PASSWORD')
assert password.startswith('QaC36') and len(password)==37
evidence=Path(os.environ['RUNNER_TEMP'])/'clean-integration'
d=json.loads((root/'Infrastructure'/'infrastructure-state.json').read_text(encoding='utf-8-sig'))
assert d['last_operation']=='install'
def ps(script):
 return subprocess.check_output(['powershell','-NoProfile','-NonInteractive','-Command',script],text=True).strip()
def query(sql):
 candidates=list((root/'Infrastructure'/'MariaDB').rglob('mariadb.exe'))
 assert len(candidates)==1,'MariaDB client ambiguous'
 env=dict(os.environ,MYSQL_PWD=password)
 return subprocess.check_output([str(candidates[0]),'--no-defaults','--protocol=tcp','--host=127.0.0.1','--port=3306','--user=root','--batch','--skip-column-names','-e',sql],env=env,text=True).strip()
import hashlib,zipfile,urllib.request,urllib.error,http.cookiejar
from pywinauto import Desktop
def sha(p):
 with open(p,'rb') as f:return hashlib.file_digest(f,'sha256').hexdigest()
temp=Path(os.environ['RUNNER_TEMP'])
hh=list((temp/'web-package').rglob('LOCAL-231HN3-DIRECT-HH-N08-QA-NOT-INSTALL.zip'))
assert len(hh)==1 and sha(hh[0])=='a5dfd76a0f6e48a6caa5e04e4201b13cb8b26b8e182d7a539e29b578ea8fcaca'
web_zip=temp/'c50-hh-exact-web.zip'
with zipfile.ZipFile(hh[0]) as z:
 web_zip.write_bytes(z.read('artifacts/local/web.zip'))
shell=temp/'services-1132'/'SOKNA-Windows-Services-Setup-1.1.32.exe'
assert sha(web_zip)=='b81af521fb8010fce3f3ff4c34a6946c375f02c9c5c401250bb15b4928827bfd'
assert sha(shell)=='4344d81aec24d9e6b984b2266a392d8998083a31c0de567c516692773f900e23'
web=root/'Web'
with zipfile.ZipFile(web_zip) as z: exact_version=z.read('VERSION.txt').decode().strip()
assert exact_version=='3.0.0-g6.2-workspace.231hn3-scm-ops-c44-pdo-qa-20261215'
with zipfile.ZipFile(web_zip) as z:
 for n in z.namelist():
  assert (web/n).resolve().is_relative_to(web.resolve())
 z.extractall(web)
port=int(d['endpoints']['local_web']['port'])
origin=f'http://127.0.0.1:{port}'
session=urllib.request.build_opener(urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar()))
def api(action,body=None):
 data=None if body is None else json.dumps(body).encode()
 req=urllib.request.Request(origin+'/setup/api.php?action='+action,data=data,headers={'Content-Type':'application/json'})
 with session.open(req,timeout=360) as r:return json.load(r)

import shutil,sqlite3,base64,datetime
mode=os.environ['C54_MODE'];assert mode in ('source','target')
out=temp/'c54-receipt';out.mkdir(exist_ok=True)
bundle=temp/'c54-disposable-transfer' if mode=='source' else Path.cwd()/'c54-transfer'
report={'status':'FAIL','mode':mode,'installer_sha256':sha(shell),'web_sha256':sha(web_zip),'production_authorized':False,'fixture_data_only':True,'checks':{}}
def check(ok,key):
 report['checks'][key]=bool(ok)
 (out/'receipt.json').write_text(json.dumps(report,indent=2))
 if not ok:raise RuntimeError('C54_'+key)
def phase(v):
 report['phase']=v;(out/'receipt.json').write_text(json.dumps(report,indent=2))
def safe_failure(kind,value,tb):
 import traceback,re
 frames=traceback.extract_tb(tb)
 report['failure']={'type':kind.__name__,'line':frames[-1].lineno if frames else None,'file':Path(frames[-1].filename).name if frames else None,'winerror':getattr(value,'winerror',None),'errno':getattr(value,'errno',None),'caller_line':frames[-2].lineno if len(frames)>1 else None,'code':str(value) if re.fullmatch(r'[A-Z0-9_]{1,120}',str(value)) else 'UNCLASSIFIED'}
 (out/'receipt.json').write_text(json.dumps(report,indent=2))
 print('SAFE_RESTORE_FAILURE',json.dumps(report['failure']),flush=True)
sys.excepthook=safe_failure
def machine():
 return hashlib.sha256(ps("(Get-ItemProperty 'HKLM:\\SOFTWARE\\Microsoft\\Cryptography').MachineGuid").encode()).hexdigest()
def native_ps(cmd,stdin=None):
 env=dict(os.environ);env.pop('PSModulePath',None)
 r=subprocess.run(['powershell.exe','-NoProfile','-NonInteractive','-Command',cmd],input=stdin,text=True,capture_output=True,env=env,timeout=180)
 if r.returncode:raise RuntimeError('C54_NATIVE_POWERSHELL_'+str(r.returncode))
 return r.stdout.strip()
def set_services(names,start):
 for n in names:
  native_ps("$ErrorActionPreference='Stop'; "+("Start-Service" if start else "Stop-Service")+" -Name "+n+"; (Get-Service "+n+").WaitForStatus('"+("Running" if start else "Stopped")+"',[TimeSpan]::FromSeconds(60))")
def state(name):return ps("(Get-Service "+name+").Status.ToString()")
def snapshot_tree(path):
 return {f.relative_to(path).as_posix():sha(f) for f in path.rglob('*') if f.is_file()}
def dbtool(name,args,source=None,dest=None):
 found=list((root/'Infrastructure'/'MariaDB').rglob(name+'.exe'))
 assert len(found)==1
 env=dict(os.environ,MYSQL_PWD=password)
 base=[str(found[0]),'--no-defaults','--protocol=tcp','--host=127.0.0.1','--port=3306','--user=root']
 if source is not None:
  with source.open('rb') as f:r=subprocess.run(base+args,stdin=f,stdout=subprocess.PIPE,stderr=subprocess.PIPE,env=env,timeout=240)
 elif dest is not None:
  with dest.open('wb') as f:r=subprocess.run(base+args,stdout=f,stderr=subprocess.PIPE,env=env,timeout=240)
 else:r=subprocess.run(base+args,capture_output=True,env=env,timeout=240)
 if r.returncode:raise RuntimeError('C54_DB_TOOL_'+name+'_'+str(r.returncode))
 return r.stdout
def queue_rows(queue):
 with sqlite3.connect(queue) as c:
  check(c.execute('PRAGMA quick_check').fetchone()==('ok',),'queue_integrity')
  return c.execute('SELECT attempt_id,server_job_id,local_receipt_id,state,content_sha256,protected_lease_token FROM local_jobs ORDER BY attempt_id').fetchall()
def queue_identity(rows):return [list(x[:3])+[x[4]] for x in rows]
def dpapi(mode,value):
 script="$ErrorActionPreference='Stop'; Add-Type -AssemblyName System.Security; $v=[Console]::In.ReadToEnd().Trim(); $e=[Text.Encoding]::UTF8.GetBytes('Sokna.PrintAgent.v6.DPAPI'); "
 if mode=='protect':script+="[Convert]::ToBase64String([Security.Cryptography.ProtectedData]::Protect([Text.Encoding]::UTF8.GetBytes($v),$e,[Security.Cryptography.DataProtectionScope]::LocalMachine))"
 elif mode=='unprotect':script+="[Text.Encoding]::UTF8.GetString([Security.Cryptography.ProtectedData]::Unprotect([Convert]::FromBase64String($v),$e,[Security.Cryptography.DataProtectionScope]::LocalMachine))"
 else:raise RuntimeError('DPAPI_MODE')
 return native_ps(script,value)
def seed_queue(queue):
 # Use the actual Local domain contract with the already-paired agent;
 # the synthetic queue name is deliberately absent from Windows. No spooler call.
 token=dpapi('unprotect',base64.b64encode((queue.parent/'secret.dat').read_bytes()).decode())
 jobs=local_call('seed-queue',token);del token
 assert len(jobs)==2
 with sqlite3.connect(queue) as c:
  assert c.execute('SELECT COUNT(*) FROM local_jobs').fetchone()[0]==0
  scope=c.execute("SELECT value FROM agent_meta WHERE key='server_scope_binding_v1'").fetchone()
  if not scope:
   candidates=[r[0] for r in c.execute('SELECT value FROM agent_meta') if isinstance(r[0],str) and (r[0].startswith('url:') or r[0].startswith('instance:'))]
   assert len(set(candidates))==1,'SCOPE_BINDING_MISSING'
   scope=(candidates[0],)
  now=datetime.datetime.now(datetime.timezone.utc).isoformat()
  for item in jobs:
   j=item['job'];a=item['attempt'];d=item['destination']
   assert hashlib.sha256(j['payload_json'].encode()).hexdigest()==j['content_sha256']
   c.execute('INSERT INTO local_jobs(attempt_id,server_job_id,attempt_no,destination_key,queue_name,paper_width_mm,printable_width_mm,copies,layout_mode,payload_json,content_sha256,local_receipt_id,protected_lease_token,lease_expires_at,state,created_at,updated_at,server_scope) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)',(a['id'],j['id'],a['attempt_no'],d['destination_key'],d['windows_queue_name'],d['paper_width_mm'],d['printable_width_mm'],d['copies'],d['layout_mode'],j['payload_json'],j['content_sha256'],item['receipt'],dpapi('protect',a['lease_token']),a['lease_expires_at'],item['local_state'],now,now,scope[0]))
  c.commit()
  c.execute('PRAGMA wal_checkpoint(TRUNCATE)')
 check({x[3] for x in queue_rows(queue)}=={'Reserved','Unknown'},'source_nonempty_actual_schema_queue')
 check(query("SELECT GROUP_CONCAT(state ORDER BY state) FROM sokna_ci_integrated_windows.print_attempts")=='reserved,unknown','source_server_attempt_states')
def protect_root(path):
 # Reuse the C53 fixture ACL technique. This is lab-only, never an owner
 # recovery script. Protect the exact scoped roots, not their ancestors.
 assert path.resolve().is_relative_to(root.resolve()) or path.resolve().is_relative_to(Path(os.environ['ProgramFiles']).resolve()/'SOKNA Windows Services') or path.resolve()==Path(os.environ['ProgramData']).resolve()/'SOKNA'
 assert not path.resolve().is_relative_to((root/'Data/MariaDB').resolve())
 cmd=r"""$ErrorActionPreference='Stop'
 $base='__FIXTURE_PATH__'
 $trustedIds=@('S-1-5-18','S-1-5-32-544',[Security.Principal.WindowsIdentity]::GetCurrent().User.Value)|Select-Object -Unique
 $acl=Get-Acl -LiteralPath $base
 $acl.SetAccessRuleProtection($true,$false)
 foreach($rule in @($acl.Access)){[void]$acl.RemoveAccessRuleSpecific($rule)}
 $inherit=if([IO.Directory]::Exists($base)){'ContainerInherit,ObjectInherit'}else{'None'}
 foreach($id in $trustedIds){
  $sid=[Security.Principal.SecurityIdentifier]::new($id)
  $rule=[Security.AccessControl.FileSystemAccessRule]::new($sid,'FullControl',$inherit,'None','Allow')
  $acl.AddAccessRule($rule)
 }
 Set-Acl -LiteralPath $base -AclObject $acl
 if([IO.Directory]::Exists($base)){
  foreach($item in Get-ChildItem -LiteralPath $base -Recurse -Force){
   $acl=Get-Acl -LiteralPath $item.FullName
   $acl.SetAccessRuleProtection($false,$false)
   foreach($rule in @($acl.Access|Where-Object {!$_.IsInherited})){[void]$acl.RemoveAccessRuleSpecific($rule)}
   Set-Acl -LiteralPath $item.FullName -AclObject $acl
  }
 }
 """.replace('__FIXTURE_PATH__',str(path).replace("'","''"))
 native_ps(cmd)

if mode=='target':
 phase('restore_native_local_database_and_files')
 info=json.loads((bundle/'source.json').read_text())
 check(info['fixture_only'] is True,'fixture_only')
 check(info['run_id']==fixture_run,'exact_source_run')
 report['machine_guid_hash_different']=info['machine_sha256']!=machine()
 check(report['machine_guid_hash_different'],'distinct_machine_guid')
 check(Path(info['root'])==root,'retained_absolute_root')
 check(all(sha(bundle/k)==h for k,h in info['files'].items()),'source_transfer_hashes')
 # The source decrypted this exact ciphertext to seed the real attempts.
 # Prove actual distinct machine protection before any restore; cloned GUID
 # equality alone is not proof of a shared DPAPI machine key.
 source_secret=base64.b64encode((bundle/'state/print-worker/secret.dat').read_bytes()).decode()
 try:dpapi('unprotect',source_secret)
 except RuntimeError:check(True,'fresh_machine_dpapi_boundary_before_restore')
 else:check(False,'fresh_machine_dpapi_boundary_before_restore')
 del source_secret
 check(query("SELECT COUNT(*) FROM information_schema.SCHEMATA WHERE SCHEMA_NAME='sokna_ci_integrated_windows'")=='0','fresh_database_empty')
 set_services(['SoknaApache'],False)
 phase('logical_sql_import_and_independent_integrity')
 dbtool('mariadb',['--binary-mode'],source=bundle/'local.sql')
 check(query('SELECT COUNT(*) FROM sokna_ci_integrated_windows.schema_migrations')=='97','restored_97_migrations')
 check(query('SELECT value FROM sokna_ci_integrated_windows.qa_preserve_marker')=='540017','restored_business_marker')
 check(query("SELECT GROUP_CONCAT(state ORDER BY state) FROM sokna_ci_integrated_windows.print_attempts")=='reserved,unknown','restored_server_attempt_states')
 check(query("SELECT COUNT(*) FROM sokna_ci_integrated_windows.print_agents WHERE active=1 AND retired_at IS NULL")=='1','restored_single_active_agent')
 # Compare a logical re-export before any application writer starts.
 redump=temp/'c55-restore-verification.sql'
 dbtool('mariadb-dump',['--single-transaction','--routines','--events','--triggers','--hex-blob','--databases','sokna_ci_integrated_windows'],dest=redump)
 def canonical_dump(path):
  return b'\n'.join(line for line in path.read_bytes().splitlines() if not line.startswith(b'-- Dump completed on '))
 check(canonical_dump(redump)==canonical_dump(bundle/'local.sql'),'logical_sql_roundtrip_exact')
 redump.unlink()
 tables=query("SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA='sokna_ci_integrated_windows' AND TABLE_TYPE='BASE TABLE'").splitlines()
 check(bool(tables) and all(t.replace('_','').isalnum() for t in tables),'database_table_names_admitted')
 result=query('CHECK TABLE '+','.join('sokna_ci_integrated_windows.'+t for t in tables))
 rows=[line.split('\t') for line in result.splitlines()]
 check(len(rows)==len(tables) and all(len(r)==4 and r[2]=='status' and r[3]=='OK' for r in rows),'all_database_tables_integrity')
 report['database_table_count']=len(tables)
 phase('application_data_restore_excluding_physical_datadir')
 for name in ('config.php','install.lock'):
  shutil.copy2(bundle/'local'/name,root/name)
 shutil.copy2(bundle/'local'/'.sokna-installation.json',web/'.sokna-installation.json')
 # The active datadir belongs solely to MariaDB. Never copy or chmod it.
 datadir=Path(query('SELECT @@datadir')).resolve()
 data_root=(root/'Data').resolve()
 check(datadir==data_root/'MariaDB' and datadir.is_dir(),'actual_native_datadir_boundary')
 tool=Path.cwd()/'packaging/windows/scripts/restore-application-data-c55.ps1'
 proc=subprocess.run(['powershell.exe','-NoProfile','-NonInteractive','-File',str(tool),'-BackupRoot',str(bundle.resolve()),'-ManifestSha256',sha(bundle/'source.json'),'-LocalRoot',str(root),'-Apply'],capture_output=True,text=True,timeout=240)
 try:receipt=json.loads(proc.stdout)
 except ValueError:receipt={'status':'NO_JSON'}
 report['application_tool_receipt']=receipt
 check(proc.returncode==0 and receipt.get('status')=='PASS_SCOPED_APPLICATION_FILE_RESTORE' and receipt.get('physical_db_written') is False,'operator_application_restore')
 scoped={'application':{},'excluded':{},'restored_top_level':set()}
 for k,v in info['files'].items():
  if not k.startswith('local/Data/'):continue
  rel=k.removeprefix('local/Data/')
  top=rel.split('/')[0]
  if top.casefold()=='mariadb':scoped['excluded'][rel]=v
  else:
   scoped['application'][rel]=v
   scoped['restored_top_level'].add(top)
 check(receipt['application_files']==len(scoped['application']) and receipt['physical_database_files_excluded']==len(scoped['excluded']),'operator_inventory_matches_source')
 report['application_files_restored']=len(scoped['application'])
 report['physical_db_files_excluded']=len(scoped['excluded'])
 check(bool(scoped['excluded']) and 'c54-retained-media-witness.dat' in scoped['application'],'scoped_restore_inventory')
 # ACL only on files/trees explicitly restored. Never recursively ACL Data.
 for name in scoped['restored_top_level']:
  report['acl_scope']=name
  protect_root(data_root/name)
 report.pop('acl_scope',None)
 for k,v in scoped['application'].items():
  report['readback_scope']=k.split('/')[0]
  try:
   if sha(data_root/k)!=v:raise RuntimeError('C55_APPLICATION_READBACK_HASH')
  except OSError:
   report['readback_acl']=json.loads(native_ps("$a=Get-Acl -LiteralPath '"+str(data_root/k).replace("'","''")+"'; @($a.GetAccessRules($true,$true,[Security.Principal.SecurityIdentifier])|ForEach-Object{@{trusted=($_.IdentityReference.Value-in@('S-1-5-18','S-1-5-32-544',[Security.Principal.WindowsIdentity]::GetCurrent().User.Value));rights=[string]$_.FileSystemRights;type=[string]$_.AccessControlType}})|ConvertTo-Json -Compress"))
   raise
 report.pop('readback_scope',None)
 check(True,'local_data_media_exact_before_activation')
 check(query('SELECT value FROM sokna_ci_integrated_windows.qa_preserve_marker')=='540017','db_healthy_after_application_restore')
 check(sha(root/'config.php')==sha(bundle/'local/config.php') and sha(root/'install.lock')==sha(bundle/'local/install.lock') and sha(web/'.sokna-installation.json')==sha(bundle/'local/.sokna-installation.json'),'local_identity_files_exact')

 set_services(['SoknaApache'],True)
 status=api('status')
 check(status['setup']['installed'] and status['setup']['binding_current'],'restored_web_binding')
else:
 phase('source_exact_clean_install')
 status=api('status')
 print('INTEGRATION_PREFLIGHT '+json.dumps([(c['id'],c['ok']) for c in status['preflight']['checks']]),flush=True)
 assert status['success'] and status['preflight']['ok'] and status['setup']['state']=='new','INTEGRATION_SETUP_PREFLIGHT'
 ap=list((root/'Infrastructure').rglob('httpd.exe'))
 assert len(ap)==1,'APACHE_PATH_AMBIGUOUS'
 conf=ap[0].parent.parent/'conf'/'httpd.conf'
 modules=subprocess.run([str(ap[0]),'-M','-f',str(conf)],capture_output=True,text=True,cwd=str(ap[0].parent),timeout=30)
 assert modules.returncode==0 and 'rewrite_module' in modules.stdout+modules.stderr,'ACTUAL_REWRITE_MODULE_MISSING'
 assert next(c for c in status['preflight']['checks'] if c['id']=='ext_zip')['ok'],'ACTUAL_PHP_ZIP_MISSING'
 admin=secrets.token_urlsafe(24)
 body=dict(csrf=status['csrf'],data_dir=str(root/'Data'),db=dict(host='127.0.0.1',port='3306',name='sokna_ci_integrated_windows',user='root',password=password,**{'pass':password}),create_database=True,admin_user='ci-admin',admin_password=admin,cafe_name='DISPOSABLE CI',table_count=5)
 res=api('install_new',body)
 assert res['success'] and res['state']=='installed' and res['health']['migrations_applied']==97,'INTEGRATION_WEB_SETUP'
 status=api('status')
 assert status['setup']['installed'] and status['setup']['binding_current']
 print('INTEGRATION_WEB_PASS',flush=True)

# Exercise the shipped bootstrap -> existing Dashboard -> SetupHost,
# not a handwritten service installer.
data=Path(os.environ['ProgramData'])/'SOKNA'
logs=data/'Installer'/'logs'
before=set(logs.glob('*/install-result.json'))
proc=subprocess.Popen([str(shell)])
desktop=Desktop(backend='win32')
dash=desktop.window(title='سکنا | مدیریت سرویس‌های ویندوز')
# The shipped Inno core is interactive; complete its normal wizard
# before waiting for the Dashboard. Never approve unknown dialogs.
import time
wizard=desktop.window(title_re=r'^سکنا \| .*$',class_name='TWizardForm')
userlogs=Path(os.environ['LOCALAPPDATA'])/'SOKNA'/'Installer'/'logs'
def bootstrap_summary():
 for f in sorted(userlogs.glob('*/bootstrap-events.jsonl'),key=lambda p:p.stat().st_mtime)[-1:]:
  for line in f.read_text(encoding='utf-8-sig').splitlines():
   try:
    e=json.loads(line)
    print('BOOTSTRAP_EVENT',e.get('event_name'),e.get('result'),flush=True)
   except ValueError: pass
 for f in sorted(userlogs.glob('*/inno-elevated.log'),key=lambda p:p.stat().st_mtime)[-1:]:
  content=f.read_text(encoding='utf-8-sig',errors='replace')
  for marker in ('SOKNA_INSTALL_MODE=','Starting the installation process','Installation process succeeded','Setup exit code:'):
   print('INNO_MARKER',marker,marker in content,flush=True)
try:
 wizard.wait('exists visible enabled',timeout=90)
 print('INTEGRATION_INNO_WIZARD_VISIBLE',flush=True)
 for i in range(12):
  if dash.exists(timeout=1):break
  if not wizard.exists(timeout=1):break
  w=wizard.wrapper_object()
  # Inno English default controls; preserve default install choices.
  buttons=[b for b in w.descendants() if b.class_name()=='TNewButton' and b.is_visible() and b.is_enabled()]
  actions=[b for b in buttons if b.window_text().replace('&','').strip() in ('Next >','Next','Install','Finish')]
  if len(actions)!=1:raise RuntimeError('INNO_WIZARD_ACTION_NOT_UNIQUE:'+str(len(actions)))
  b=actions[0]
  caption=b.window_text().replace('&','').strip()
  print('INNO_ACTION',caption,flush=True)
  b.click()
  if caption=='Finish':break
  if caption=='Install':
   wizard.child_window(title_re=r'^&?Finish',class_name='TNewButton').wait('exists visible enabled',timeout=180)
  else:time.sleep(1)
 dash.wait('exists ready',timeout=180)
 print('INTEGRATION_DASHBOARD_READY',flush=True)
except Exception:
 bootstrap_summary()
 print('INTEGRATION_WINDOW_CLASSES',json.dumps([w.class_name() for w in desktop.windows() if w.is_visible()]),flush=True)
 print('BOOTSTRAP_EXIT',proc.poll(),flush=True)
 raise
bootstrap_summary()
installroot=Path(os.environ['ProgramFiles'])/'SOKNA Windows Services'
if mode=='source':
 deadline=time.monotonic()+60
 ready=False
 while time.monotonic()<deadline:
  w=dash.wrapper_object()
  labels=[c.window_text() for c in w.descendants() if c.is_visible()]
  blocked='ادامه نصب ایمن نیست' in labels
  ready='برنامه تغییرات آماده است' in labels
  modal=any(x.handle!=w.handle and x.is_visible() and x.process_id()==w.process_id() for x in desktop.windows())
  if blocked or ready or modal:break
  time.sleep(0.5)
 print('INTEGRATION_PLAN_CLASSIFICATION',blocked,ready,modal,flush=True)
 assert ready and not blocked and not modal,'FRESH_INSTALL_PLAN_NOT_READY'
 button=dash.child_window(title='نصب اجزای لازم')
 button.wait('exists visible enabled',timeout=90)
 button.wrapper_object().post_message(0x00F5)
 plan=desktop.window(title='برنامه نصب و به‌روزرسانی')
 plan.wait('exists ready',timeout=60)
 proceed=plan.child_window(title='اجرای برنامه')
 proceed.wait('exists visible enabled',timeout=30)
 print('INTEGRATION_PLAN_READY',flush=True)
 proceed.wrapper_object().post_message(0x00F5)
 result=desktop.window(title='نتیجه عملیات')
 failure=desktop.window(title='عملیات کامل نشد')
 deadline=time.monotonic()+600
 while time.monotonic()<deadline:
  if result.exists(timeout=1) and result.is_visible():break
  if failure.exists(timeout=1) and failure.is_visible():break
  time.sleep(1)
 rows=set(logs.glob('*/install-result.json'))-before
 assert rows,'INSTALL_RESULT_MISSING'
 receipt_path=max(rows,key=lambda x:x.stat().st_mtime)
 receipt=json.loads(receipt_path.read_text(encoding='utf-8-sig'))
 print('INTEGRATION_LIFECYCLE_STATUS',receipt.get('status'),receipt.get('exit_code'),receipt.get('failed_component'),receipt.get('failed_phase'),flush=True)
 events=[json.loads(line) for line in (receipt_path.parent/'system-events.jsonl').read_text(encoding='utf-8-sig').splitlines() if line.strip()]
 print('INTEGRATION_LIFECYCLE_EVENTS',json.dumps([(e.get('event_name'),e.get('result'),e.get('component'),e.get('phase')) for e in events],ensure_ascii=True),flush=True)
 assert receipt['status']=='completed' and receipt['exit_code']==0,'LIFECYCLE_NOT_COMPLETED'
 assert result.exists(timeout=1) and result.is_visible(),'SUCCESS_RESULT_DIALOG_MISSING'
 actions={x['component_id']:x['action'] for x in receipt['components']}
 assert actions=={x:'INSTALL' for x in ('runtime','print-agent','maintenance','maintenance-update-engine','maintenance-recovery-console')},'NOT_ALL_FIRST_INSTALL'
 initial=[e for e in events if e.get('event_name')=='recovery_initial_provision_completed' and e.get('result')=='completed']
 assert len(initial)==1 and initial[0]['data']['existing_recovery_mutation'] is False,'FIRST_RECOVERY_PROVISION_UNVERIFIED'
 assert initial[0]['data']['after_sha256']=='9de81a7d36470692249967dd92dcdad9dc2d45ccf8c41e32f60a12f1f19f2024'
 # Independent readback of registered service paths and installed bytes.
 srv=json.loads(ps("Get-CimInstance Win32_Service | Where-Object { $_.Name -in @('SoknaRuntime','SoknaPrintWorker','SoknaMaintenanceSupervisor') } | Select-Object Name,State,PathName | ConvertTo-Json -Compress"))
 assert len(srv)==3,'INTEGRATED_SERVICE_COUNT'
 import re
 by={x['Name']:x for x in srv}
 def binary(name):
  x=by[name]['PathName']
  if x.startswith('"'):return Path(x.split('"')[1])
  return Path(re.match(r'^.*?\\.exe',x,re.I).group(0))
 sup=binary('SoknaMaintenanceSupervisor')
 assert sha(sup)=='357d2dfd9b40c3925a8143d1f476f476efed56a658125788794b9e3713170001'
 assert sha(sup.with_name('SoknaMaintenanceUpdateEngine.exe'))=='e781be1e8d4cd5c1d3036f11bf6f2d14a30b291e1dcd678667c1eda63db64a04'
 assert sha(sup.parent.parent/'Recovery'/'SoknaMaintenanceRecoveryConsole.exe')=='9de81a7d36470692249967dd92dcdad9dc2d45ccf8c41e32f60a12f1f19f2024'
 assert sha(binary('SoknaRuntime'))=='514772f637aaee832c4f1e03ce3ecbf5dabad7c0e041863ed4d5da9f95ad28ca'
 assert sha(binary('SoknaPrintWorker'))=='22b35ade1053dc5b3b9e9a8cf10c0897c4f5b6ffb536d6a160f6ba1cc7370995'
 assert by['SoknaMaintenanceSupervisor']['State']=='Running' and by['SoknaPrintWorker']['State']=='Running'
 # Unpaired Runtime is allowed by its shipped policy.
 with session.open(origin+'/login.php',timeout=30) as resp:
  assert resp.status==200 and resp.headers['X-Sokna-Build']==exact_version
 assert query('SELECT COUNT(*) FROM sokna_ci_integrated_windows.schema_migrations')=='97'
 assert query('SELECT COUNT(*) FROM sokna_ci_integrated_windows.users')=='1'
 evidence.mkdir(parents=True,exist_ok=True)
 (evidence/'clean-integration.json').write_text(json.dumps(dict(status='PASS',prerequisite_sha256='7cc82e5e03cba623ecbe3f64dbf13579f09bd7a28f7a8a1873e3a98db222b3e3',rewrite_module_loaded=True,php_zip_loaded=True,shell_sha256=sha(shell),web_sha256=sha(web_zip),actual_bootstrap_dashboard_setuphost=True,initial_recovery_provision_verified=True,all_five_initial_actions_verified=True,service_file_hashes_verified=True,maintenance_running=True,print_running=True,runtime_state=by['SoknaRuntime']['State'],pairing_tested=False,web_http_setup=True,migrations=97,admin_only=True,operator_authorized=False,production_approved=False),indent=2))

else:
 phase('restore_exact_retained_components_and_state')
 dash.wrapper_object().close();dash.wait_not('exists visible',timeout=40)
 for name in ('Runtime','Maintenance','PrintAgent'):
  check(not (installroot/name).exists(),'empty_component_'+name)
  shutil.copytree(bundle/'components'/name,installroot/name)
 for name in ('runtime','Maintenance','print-worker','setup'):
  shutil.copytree(bundle/'state'/name,data/name,dirs_exist_ok=True)
 protect_root(installroot);protect_root(data)
 check(snapshot_tree(installroot/'Runtime')==snapshot_tree(bundle/'components/Runtime') and snapshot_tree(installroot/'Maintenance')==snapshot_tree(bundle/'components/Maintenance') and snapshot_tree(installroot/'PrintAgent')==snapshot_tree(bundle/'components/PrintAgent'),'retained_component_trees')
 check(all(snapshot_tree(data/n)==snapshot_tree(bundle/'state'/n) for n in ('runtime','Maintenance','print-worker','setup')),'retained_state_exact_before_rebind')
 check(queue_identity(queue_rows(data/'print-worker/queue.db'))==info['queue_identity'],'nonempty_queue_before_rebind')
 env=dict(os.environ);env.pop('PSModulePath',None)
 before=set(logs.glob('*/install-result.json'))
 subprocess.Popen([str(installroot/'SoknaSetupUi.exe')],env=env)
 dash.wait('exists ready',timeout=120)
 button=dash.child_window(title='بازیابی ثبت سرویس‌ها');button.wait('exists visible enabled',timeout=90);button.wrapper_object().post_message(0x00F5)
 plan=desktop.window(title='بازیابی ثبت سرویس‌ها');plan.wait('exists ready',timeout=60)
 plan.child_window(title='اجرای برنامه').wrapper_object().post_message(0x00F5)
 result=desktop.window(title='نتیجه عملیات');failure=desktop.window(title='عملیات کامل نشد')
 until=time.monotonic()+240
 while time.monotonic()<until:
  if result.exists(timeout=1) and result.is_visible():break
  if failure.exists(timeout=1) and failure.is_visible():break
  time.sleep(1)
 rows=set(logs.glob('*/install-result.json'))-before
 check(bool(rows),'rebind_receipt_present')
 rr=json.loads(max(rows,key=lambda x:x.stat().st_mtime).read_text(encoding='utf-8-sig'))
 report['rebind_diagnostic']=rr.get('diagnostic')
 check(rr.get('status')=='completed' and rr.get('registration_only') and not rr.get('service_activation_performed'),'actual_rebind_on_fresh_windows')
 check(all(state(n)=='Stopped' for n in ('SoknaRuntime','SoknaPrintWorker','SoknaMaintenanceSupervisor')),'all_rebound_stopped')
 check(queue_identity(queue_rows(data/'print-worker/queue.db'))==info['queue_identity'],'nonempty_queue_after_rebind')
 if os.environ.get('C54_LOCAL_ONLY')=='1':
  # This is deliberately not integrated acceptance. The old WSL preflight
  # did not qualify Windows 2022 for the Linux fixture. Retain all services stopped.
  check(sha(root/'Data'/'c54-retained-media-witness.dat')==sha(bundle/'local/Data/c54-retained-media-witness.dat'),'restored_media')
  report.update(status='PASS_C54_LOCAL_RESTORE_BEFORE_AGENT_ROTATION_AND_PUBLIC',queue_rows=len(queue_rows(data/'print-worker/queue.db')),full_windows_restore=False,agent_activation=False,public_heartbeat_tested=False,production_authorized=False)
  (out/'receipt.json').write_text(json.dumps(report,indent=2))
  print(report['status'],flush=True)
  sys.exit(0)
env=dict(os.environ);env.pop('PSModulePath',None)
native=Path(os.environ['SystemRoot'])/'System32'/'WindowsPowerShell'/'v1.0'/'powershell.exe'
sup=installroot/'Maintenance/App/SoknaMaintenanceSupervisor.exe'
phase('linux_public_fixture')
# Reuse C52's exact Linux userspace and KD, on loopback only.
import atexit
kd=temp/'exact-kd'/'PUBLIC-35KD-PREP-CLEAN-QA-NOT-INSTALL.zip'
assert sha(kd)=='ba331122eada5935e374ddb878807bf36fdcd850e24f6cd833d3e9f4c0573422'
fixture=Path.cwd()/'linux-fixture'
archive=fixture/'rootfs.tar.gz'
assert sha(archive)==(fixture/'SHA256SUMS').read_text().split()[0],'ROOTFS_DIGEST'
distro='SoknaC53-'+os.environ['GITHUB_RUN_ID']+'-'+os.environ['GITHUB_RUN_ATTEMPT']
owned=temp/distro
assert not owned.exists()
owned.mkdir()
subprocess.run(['wsl.exe','--import',distro,str(owned),str(archive),'--version','1'],check=True,capture_output=True,timeout=180)
def cleanup():
 subprocess.run(['wsl.exe','--terminate',distro],capture_output=True,timeout=30)
 subprocess.run(['wsl.exe','--unregister',distro],capture_output=True,timeout=30)
atexit.register(cleanup)
# Keep the isolated WSL1 instance alive across short commands on Server 2022.
# The same exact accepted Linux rootfs is used; no Windows/Public product change.
anchorproc=subprocess.Popen(['wsl.exe','-d',distro,'-u','root','--','sleep','1800'],stdout=subprocess.DEVNULL,stderr=subprocess.DEVNULL)
def wsl(*args,stdin=None):
 r=subprocess.run(['wsl.exe','-d',distro,'-u','root','--',*args],input=stdin,capture_output=True,timeout=120)
 if r.returncode:
  print('WSL_FIXTURE_COMMAND_FAILED',args[0],r.returncode,flush=True)
  raise RuntimeError('WSL_FIXTURE_FAILED')
 return r.stdout.decode('utf-8',errors='replace').strip()
def linux_path(path):
 return wsl('wslpath','-a',str(path).replace('\\','/'))
script=temp/'c53-wsl-kd-fixture.sh'
linux_script=(Path.cwd()/'packaging/windows/qa/c53-wsl-kd-fixture.sh').read_text()
if mode=='target':
 # Do not start Public before restoring its state. Keep the existing database
 # initialization and exact KD extraction; omit only the final PHP launch.
 line='nohup php -S 127.0.0.1:18081 -t . /tmp/c52-router.php >/tmp/c52-php.log 2>&1 </dev/null &'
 assert linux_script.count(line)==1
 linux_script=linux_script.replace(line,'# Public starts only after offline logical restore.')
script.write_text(linux_script,encoding='utf-8',newline='\n')
assert wsl('php','-r','echo PHP_VERSION;').startswith('8.3.')
wsl('bash',linux_path(script),linux_path(kd))
phps=list((root/'Infrastructure').rglob('php.exe'));assert len(phps)==1
php=phps[0];helper=Path.cwd()/'packaging/windows/qa/c54-fresh-restore.php'
pub=urllib.request.build_opener(urllib.request.ProxyHandler({}),urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar()))
def public_api(action,body=None):
 url='http://127.0.0.1:18081/setup/api.php?action='+action
 try:
  with pub.open(urllib.request.Request(url,data=None if body is None else json.dumps(body).encode(),headers={'Content-Type':'application/json'}),timeout=120) as resp:return json.load(resp)
 except urllib.error.HTTPError as ex:
  try:
   err=json.load(ex);code=err.get('code','unknown')
   if not isinstance(code,str) or not code.replace('_','').isalnum():code='unknown'
   print('PUBLIC_API_REFUSAL',action,ex.code,code,flush=True)
  except (ValueError,TypeError,AttributeError):print('PUBLIC_API_REFUSAL',action,ex.code,'unstructured',flush=True)
  raise RuntimeError('PUBLIC_API_'+action+'_REFUSED') from None

if mode=='source':
 for i in range(60):
  try:pubstatus=public_api('status');break
  except OSError:time.sleep(.5)
 else:raise RuntimeError('KD_HTTP_NOT_READY')
 assert pubstatus['success'] and not pubstatus['setup']['installed'],'KD_NOT_FRESH'
 setup=dict(csrf=pubstatus['csrf'],storage_dir='/opt/sokna-c52-lab/private',db=dict(host='127.0.0.1',port=3307,name='sokna_c52_lab',user='c52lab',**{'pass':'disposable-fixture-only-c52'}),create_database=False,routing_probe_ok=True,owner_password='DisposableC53Owner-123',emergency_password='DisposableC53Emergency-123')
 pr=public_api('install',setup)
 assert pr['success'] and pr['installed'] and not pr['paired']

else:
 # Same logical Public host, transferred offline only to this isolated WSL lab.
 phase('linux_public_offline_files_and_sql')
 # A new isolated distro has no Public writer yet. Refuse an unexpected PHP
 # process rather than killing an unrelated process or ignoring its presence.
 probe=subprocess.run(['wsl.exe','-d',distro,'-u','root','--','pgrep','-f','^php -S 127.0.0.1:18081'],capture_output=True,timeout=30)
 check(probe.returncode==1,'public_php_stopped_before_restore')
 check('alive' in wsl('mariadb-admin','--socket=/run/mysqld/mysqld.sock','ping'),'linux_db_alive_before_restore')
 import tarfile
 with tarfile.open(bundle/'public-files.tar.gz','r:gz') as arc:
  check(all(m.name.split('/')[0] in ('public','private') and '..' not in m.name.split('/') and not m.name.startswith('/') and (m.isfile() or m.isdir()) for m in arc.getmembers()),'public_archive_scope')
 wsl('tar','-xzf',linux_path(bundle/'public-files.tar.gz'),'-C','/opt/sokna-c52-lab')
 wsl('mariadb','--socket=/run/mysqld/mysqld.sock',stdin=(bundle/'public.sql').read_bytes())
 public_dump=temp/'c55-public-restored.sql'
 with public_dump.open('wb') as stream:
  dump=subprocess.run(['wsl.exe','-d',distro,'-u','root','--','mariadb-dump','--socket=/run/mysqld/mysqld.sock','--single-transaction','--routines','--events','--triggers','--hex-blob','--databases','sokna_c52_lab'],stdout=stream,stderr=subprocess.PIPE,timeout=180)
 check(dump.returncode==0 and canonical_dump(public_dump)==canonical_dump(bundle/'public.sql'),'public_logical_sql_roundtrip_exact')
 public_dump.unlink()
 phase('linux_public_start_restored')
 publiclog=(temp/'c55-linux-public-http.log').open('wb')
 publicproc=subprocess.Popen(['wsl.exe','-d',distro,'-u','root','--','php','-S','127.0.0.1:18081','-t','/opt/sokna-c52-lab/public','/tmp/c52-router.php'],stdout=publiclog,stderr=publiclog)
 for i in range(60):
  try:
   pubstatus=public_api('status');break
  except OSError:time.sleep(.5)
 else:raise RuntimeError('RESTORED_PUBLIC_HTTP_NOT_READY')
 check(pubstatus['success'] and pubstatus['setup']['installed'],'restored_public_installed')
def public_query(sql):
 return wsl('mariadb','--socket=/run/mysqld/mysqld.sock','-N','-B',stdin=(sql+';\n').encode('utf-8'))
def local_call(mode,stdin=None):
 cp=subprocess.run([str(php),'-c',str(php.parent/'php.ini'),'-d','display_errors=stderr',str(helper),str(root),mode],input=stdin,capture_output=True,text=True,timeout=120)
 if cp.returncode:
  for line in cp.stderr.splitlines():
   try: d=json.loads(line)
   except (ValueError,TypeError): continue
   if isinstance(d,dict) and set(d)=={'stage','type','code','line'} and all(isinstance(d[k],str) and d[k].replace('_','').isalnum() and len(d[k])<=80 for k in ('stage','type','code')) and isinstance(d['line'],int): print('SAFE_PAIR_DIAGNOSTIC',json.dumps(d),flush=True)
  raise RuntimeError('PAIR_MODE_'+mode+'_EXIT_'+str(cp.returncode))
 return json.loads(cp.stdout)

if mode=='source':
 phase('source_pair_and_quiesce')
 lp=local_call('public',pr['pairing_code'])
 del pr,setup
 assert lp['paired'] and lp['id'],'PUBLIC_PAIR_FAILED'
 publicid=lp['id']
 assert public_query('SELECT COUNT(*) FROM sokna_c52_lab.installations')=='1'
 def heartbeat():
  return int(public_query('SELECT COALESCE(MAX(UNIX_TIMESTAMP(last_seen_at)),0) FROM sokna_c52_lab.installation_heartbeats'))
 def newer_heartbeat(before):
  deadline=time.monotonic()+120
  while time.monotonic()<deadline:
   if heartbeat()>before:return
   time.sleep(2)
  raise RuntimeError('RUNTIME_PUBLIC_HEARTBEAT_NOT_ADVANCED')
 initial_heartbeat=heartbeat();assert initial_heartbeat>0
 ticket=local_call('windows')
 installroot=sup.parent.parent.parent
 pair_script=installroot/'pair-windows-services.ps1'
 assert pair_script.exists()
 pairplan=temp/'c51-disposable-pair-plan.json'
 pairplan.write_text(json.dumps(dict(format='sokna-windows-services-pair-plan-v1',schema_version=1,install_root=str(installroot),data_root=str(data),pairing_base_url=origin+'/',pairing_code=ticket['code'],start_when_paired=True)),encoding='utf-8')
 pair_result=subprocess.run([str(native),'-NoProfile','-NonInteractive','-File',str(pair_script),'-PlanFile',str(pairplan)],capture_output=True,text=True,timeout=180,env=env)
 assert pair_result.returncode==0,'SHIPPED_PAIR_SCRIPT_FAILED'
 assert not pairplan.exists(),'PAIR_PLAN_NOT_REMOVED'
 status=local_call('status')
 assert status['paired'] and status['public'] and status['agent']==ticket['agent_id'] and status['id']==publicid
 del ticket
 assert ps("(Get-Service SoknaRuntime).Status.ToString()")=='Running'
 newer_heartbeat(initial_heartbeat)
 print('ACTUAL_LOCAL_PUBLIC_AND_WINDOWS_PAIRING_READY',flush=True)
 (evidence/'paired-predecessor-ready.json').write_text(json.dumps(dict(status='PASS_ACTUAL_HN3_KD_AND_WINDOWS_INITIAL_PAIRING_SCOPE',web_sha256=sha(web_zip),public_sha256=sha(kd),predecessor_sha256=sha(shell),actual_public_installation_count=1,signed_sync=True,actual_windows_pairing=True,runtime_running=True,heartbeat_advanced=True,production_authorized=False),indent=2))

 check(local_call('status')['paired'],'source_actual_pair')
 # All writers stop before capturing the source installation. The artificial
 # queue contains actual server attempts but deliberately no physical printer.
 set_services(['SoknaRuntime','SoknaPrintWorker','SoknaMaintenanceSupervisor'],False)
 queue=data/'print-worker/queue.db';check(queue.exists(),'source_real_agent_queue_exists')
 seed_queue(queue)
 # Local configuration and media witnesses are captured with full application DB.
 query('CREATE TABLE sokna_ci_integrated_windows.qa_preserve_marker (value INT NOT NULL); INSERT INTO sokna_ci_integrated_windows.qa_preserve_marker VALUES (540017)')
 media=root/'Data'/'c54-retained-media-witness.dat';media.write_bytes(b'C54 synthetic retained media witness')
 phase('source_quiesced_backup')
 set_services(['SoknaApache'],False)
 bundle.mkdir()
 (bundle/'local').mkdir()
 dbtool('mariadb-dump',['--single-transaction','--routines','--events','--triggers','--hex-blob','--databases','sokna_ci_integrated_windows'],dest=bundle/'local.sql')
 for name in ('config.php','install.lock'):shutil.copy2(root/name,bundle/'local'/name)
 shutil.copy2(web/'.sokna-installation.json',bundle/'local'/'.sokna-installation.json')
 shutil.copytree(root/'Data',bundle/'local'/'Data')
 for name in ('Runtime','Maintenance','PrintAgent'):shutil.copytree(installroot/name,bundle/'components'/name)
 for name in ('runtime','Maintenance','print-worker','setup'):shutil.copytree(data/name,bundle/'state'/name)
 # Separate binary transfers prevent Windows shell quoting and text conversion.
 wsl('pkill','-TERM','-f','^php -S 127.0.0.1:18081')
 def export_wsl(args,dest):
  with dest.open('wb') as stream:
   r=subprocess.run(['wsl.exe','-d',distro,'-u','root','--',*args],stdout=stream,stderr=subprocess.PIPE,timeout=180)
  print('PUBLIC_EXPORT',args[0],r.returncode,dest.stat().st_size,flush=True)
  check(r.returncode==0 and dest.stat().st_size>0,'public_export_'+args[0].replace('-','_'))
 export_wsl(['mariadb-dump','--socket=/run/mysqld/mysqld.sock','--single-transaction','--routines','--events','--triggers','--hex-blob','--databases','sokna_c52_lab'],bundle/'public.sql')
 export_wsl(['tar','-czf','-','-C','/opt/sokna-c52-lab','public','private'],bundle/'public-files.tar.gz')
 import tarfile
 with tarfile.open(bundle/'public-files.tar.gz','r:gz') as t:
  check(len(t.getmembers())>0,'public_tar_valid')
 # The cross-run artifact contains only generated disposable fixture data,
 # including ephemeral loopback-only credentials; no customer or production material.
 (bundle/'fixture-password.txt').write_text(password)
 info=dict(fixture_only=True,run_id=os.environ['GITHUB_RUN_ID'],machine_sha256=machine(),root=str(root),queue_identity=queue_identity(queue_rows(queue)),local_public= status,heartbeat=int(public_query('SELECT COALESCE(MAX(UNIX_TIMESTAMP(last_seen_at)),0) FROM sokna_c52_lab.installation_heartbeats')),files=snapshot_tree(bundle))
 (bundle/'source.json').write_text(json.dumps(info,indent=2))
 report.update(status='PASS_C54_QUIESCED_SOURCE_FIXTURE',queue_rows=2,source_machine_sha256=info['machine_sha256'])
 (out/'receipt.json').write_text(json.dumps(report,indent=2))
else:
 phase('fresh_windows_same_agent_rotation_and_activation')
 st=local_call('status')
 check(st['paired'] and st['public'] and st['agent']==info['local_public']['agent'] and st['id']==info['local_public']['id'],'restored_same_local_public_agent')
 check(public_query('SELECT COUNT(*) FROM sokna_c52_lab.installations')=='1','restored_single_public_installation')
 queue=data/'print-worker/queue.db';oldrows=queue_rows(queue)
 oldsecret=sha(queue.parent/'secret.dat')
 oldcipher=base64.b64encode((queue.parent/'secret.dat').read_bytes()).decode()
 try:dpapi('unprotect',oldcipher)
 except RuntimeError:check(True,'actual_old_machine_agent_secret_refused')
 else:check(False,'actual_old_machine_agent_secret_refused')
 phase('exact_original_lease_reprotection_before_agent_activation')
 args=[str(php),'-c',str(php.parent/'php.ini')]
 drv=subprocess.run(args+['-r','echo implode(",",PDO::getAvailableDrivers());'],capture_output=True,text=True,timeout=30)
 check(drv.returncode==0,'native_php_pdo_drivers')
 if 'sqlite' not in drv.stdout.split(','):args+=['-d','extension=pdo_sqlite']
 helper_recovery=Path.cwd()/'packaging/windows/scripts/recover-print-lease-c55.php'
 lint=subprocess.run(args+['-l',str(helper_recovery)],capture_output=True,text=True,timeout=30)
 check(lint.returncode==0,'lease_recovery_php_syntax')
 cp=subprocess.run(args+[str(helper_recovery),str(root),info['files']['local/.sokna-installation.json'],info['files']['local/config.php'],str(st['agent']),str(st['id'])],capture_output=True,text=True,timeout=180)
 if cp.returncode:
  try:
   diag=json.loads(cp.stderr)
   if set(diag)=={'status','phase','code','type','line'}:report['lease_recovery_diagnostic']=diag
  except ValueError:pass
  check(False,'authoritative_lease_recovery')
 lease_receipt=json.loads(cp.stdout)
 report['lease_recovery']=lease_receipt
 check(lease_receipt['status']=='PASS_EXACT_EXISTING_LEASE_REPROTECTION_SCOPE' and lease_receipt['rows_verified']==2 and lease_receipt['rows_reprotected']==2 and lease_receipt['no_state_or_other_table_change'],'authoritative_lease_recovery')
 newrows=queue_rows(queue)
 check(queue_identity(newrows)==info['queue_identity'] and [x[3] for x in newrows]==[x[3] for x in oldrows] and all(x[5]!=y[5] for x,y in zip(oldrows,newrows)),'original_attempts_and_states_preserved_new_dpapi')
 ticket=local_call('rotate',str(st['agent']))
 check(ticket['agent_id']==st['agent'],'rotation_same_agent_id')
 pairplan=temp/'c54-pair-plan.json'
 pairplan.write_text(json.dumps(dict(format='sokna-windows-services-pair-plan-v1',schema_version=1,install_root=str(installroot),data_root=str(data),pairing_base_url=origin+'/',pairing_code=ticket['code'],start_when_paired=True)),encoding='utf-8')
 q=subprocess.run([str(native),'-NoProfile','-NonInteractive','-File',str(installroot/'pair-windows-services.ps1'),'-PlanFile',str(pairplan)],capture_output=True,text=True,timeout=180,env=env)
 check(q.returncode==0 and not pairplan.exists(),'official_same_agent_rotation')
 del ticket
 check(sha(queue.parent/'secret.dat')!=oldsecret,'new_machine_secret_changed')
 set_services(['SoknaMaintenanceSupervisor'],True)
 deadline=time.monotonic()+120
 while time.monotonic()<deadline:
  h=int(public_query('SELECT COALESCE(MAX(UNIX_TIMESTAMP(last_seen_at)),0) FROM sokna_c52_lab.installation_heartbeats'))
  if h>info['heartbeat']:break
  time.sleep(2)
 check(h>info['heartbeat'],'restored_runtime_public_heartbeat')
 check(local_call('status')==st,'same_public_and_agent_identity_after_rotation')
 check(all(state(n)=='Running' for n in ('SoknaRuntime','SoknaPrintWorker','SoknaMaintenanceSupervisor')),'all_recovered_services_running')
 # Capture actual queue and authenticated server state with the old lease
 # ciphertext. Do not delete, forge a new attempt or infer printing.
 phase('retained_print_queue_reconciliation_observation')
 time.sleep(12)
 rows=queue_rows(queue)
 check(all(x in queue_identity(rows) for x in info['queue_identity']),'all_old_attempt_identity_preserved')
 check(query("SELECT COUNT(*) FROM sokna_ci_integrated_windows.print_attempts")=='2','no_duplicate_attempt')
 check(query("SELECT COUNT(*) FROM sokna_ci_integrated_windows.print_jobs WHERE status='submitted'")=='0','no_assumed_print_submission')
 check(query("SELECT COUNT(*) FROM sokna_ci_integrated_windows.print_agents WHERE active=1 AND retired_at IS NULL")=='1','same_agent_only')
 check(sha(root/'Data'/'c54-retained-media-witness.dat')==sha(bundle/'local/Data/c54-retained-media-witness.dat'),'media_after_activation')
 report['queue_states']=[x[3] for x in rows]
 report['server_attempt_states']=query('SELECT GROUP_CONCAT(state ORDER BY id) FROM sokna_ci_integrated_windows.print_attempts').split(',')
 report['server_job_states']=query('SELECT GROUP_CONCAT(status ORDER BY id) FROM sokna_ci_integrated_windows.print_jobs').split(',')
 report['runtime_instance_preserved']=json.loads((data/'runtime/runtime-config.json').read_text(encoding='utf-8-sig'))['instanceId']==json.loads((bundle/'state/runtime/runtime-config.json').read_text(encoding='utf-8-sig'))['instanceId']
 check(report['runtime_instance_preserved'],'same_runtime_instance_after_rotation')
 check(all(sha(installroot/n/rel)==h for n in ('Runtime','Maintenance','PrintAgent') for rel,h in snapshot_tree(bundle/'components'/n).items()),'component_binaries_after_activation')
 report['old_lease_ciphertexts_retained']=all(x[5]==y[5] for x,y in zip(oldrows,rows))
 phase('official_fixture_queue_disposition')
 # Only the synthetic source jobs have a proven no-printer witness.
 # Real Unknown jobs require an actual human decision; never auto-cancel.
 token=dpapi('unprotect',base64.b64encode((queue.parent/'secret.dat').read_bytes()).decode())
 decision=local_call('resolve-fixture-queue',token);del token
 report['official_disposition']=decision
 check(decision.get('status')=='PASS_OFFICIAL_SYNTHETIC_QUEUE_CANCELLATION','server_queue_disposition')
 check(query("SELECT GROUP_CONCAT(status ORDER BY id) FROM sokna_ci_integrated_windows.print_jobs")=='cancelled,cancelled','both_server_jobs_cancelled')
 check(query("SELECT GROUP_CONCAT(state ORDER BY id) FROM sokna_ci_integrated_windows.print_attempts")=='unknown,expired','attempt_outcome_history_preserved')
 deadline=time.monotonic()+70
 while time.monotonic()<deadline:
  rows=queue_rows(queue)
  if all(x[3]=='Resolved' for x in rows):break
  time.sleep(2)
 report['queue_states_after_official_disposition']=[x[3] for x in rows]
 report['server_attempt_states_after_disposition']=query('SELECT GROUP_CONCAT(state ORDER BY id) FROM sokna_ci_integrated_windows.print_attempts').split(',')
 report['server_job_states_after_disposition']=query('SELECT GROUP_CONCAT(status ORDER BY id) FROM sokna_ci_integrated_windows.print_jobs').split(',')
 check(queue_identity(rows)==info['queue_identity'],'original_queue_identity_after_disposition')
 check(query("SELECT COUNT(*) FROM sokna_ci_integrated_windows.print_attempts")=='2','no_duplicate_after_disposition')
 check(query("SELECT COUNT(*) FROM sokna_ci_integrated_windows.print_jobs WHERE status='submitted'")=='0','no_false_submission_after_disposition')
 check([x[3] for x in rows]==['Resolved','Reserved'] or [x[3] for x in rows]==['Resolved','RecoveryHold'],'native_reserved_receipt_gap_reproduced')
 phase('offline_cancelled_expired_reservation_settlement')
 set_services(['SoknaRuntime','SoknaPrintWorker','SoknaMaintenanceSupervisor'],False)
 # Independent negative: Unknown's already-resolved attempt cannot enter
 # the narrowly scoped never-accepted reservation settlement path.
 current_status=local_call('status')
 command=args+[str(helper_recovery),str(root),info['files']['local/.sokna-installation.json'],info['files']['local/config.php'],str(current_status['agent']),str(current_status['id']),'--settle-cancelled-expired-reservation']
 before_settlement=queue_rows(queue)
 refusal=subprocess.run(command+[str(before_settlement[0][0])],capture_output=True,text=True,timeout=180)
 check(refusal.returncode!=0 and queue_rows(queue)==before_settlement,'settlement_refuses_non_reserved_attempt')
 cp=subprocess.run(command+[str(before_settlement[1][0])],capture_output=True,text=True,timeout=180)
 if cp.returncode:
  try:report['settlement_diagnostic']=json.loads(cp.stderr)
  except ValueError:pass
  check(False,'expired_reservation_local_settlement')
 settlement=json.loads(cp.stdout)
 report['settlement_receipt']=settlement
 check(settlement.get('status')=='PASS_CANCELLED_EXPIRED_RESERVATION_LOCAL_SETTLEMENT' and settlement.get('server_mutated') is False and settlement.get('print_or_retry') is False,'expired_reservation_local_settlement')
 rows=queue_rows(queue)
 check(queue_identity(rows)==info['queue_identity'] and [x[3] for x in rows]==['Resolved','Resolved'],'both_original_attempts_terminal')
 phase('restart_after_terminal_queue_settlement')
 set_services(['SoknaMaintenanceSupervisor','SoknaPrintWorker','SoknaRuntime'],True)
 deadline=time.monotonic()+120
 while time.monotonic()<deadline:
  h2=int(public_query('SELECT COALESCE(MAX(UNIX_TIMESTAMP(last_seen_at)),0) FROM sokna_c52_lab.installation_heartbeats'))
  if h2>h:break
  time.sleep(2)
 check(h2>h and local_call('status')==st,'same_public_and_agent_after_terminal_restart')
 check(all(state(n)=='Running' for n in ('SoknaRuntime','SoknaPrintWorker','SoknaMaintenanceSupervisor')),'all_services_running_after_terminal_restart')
 rows=queue_rows(queue)
 check(queue_identity(rows)==info['queue_identity'] and [x[3] for x in rows]==['Resolved','Resolved'],'terminal_queue_persists_after_restart')
 check(query("SELECT COUNT(*) FROM sokna_ci_integrated_windows.print_attempts")=='2','no_duplicate_after_terminal_restart')
 check(query("SELECT COUNT(*) FROM sokna_ci_integrated_windows.print_jobs WHERE status='submitted'")=='0','no_false_submission_after_terminal_restart')
 check(query("SELECT GROUP_CONCAT(status ORDER BY id) FROM sokna_ci_integrated_windows.print_jobs")=='cancelled,cancelled','server_disposition_unchanged_after_terminal_restart')
 report['local_queue_terminal']=True
 report['queue_states_final']=[x[3] for x in rows]
 # Full acceptance requires resolving old-machine lease protection for both
 # Reserved and Unknown; a running service alone is insufficient.
 report['status']='PASS_C55_INTEGRATED_RESTORE_AND_QUEUE_DISPOSITION' if report['local_queue_terminal'] else 'PARTIAL_C55_SERVER_DISPOSITION_LOCAL_QUEUE_NOT_TERMINAL'
 (out/'receipt.json').write_text(json.dumps(report,indent=2))
 print(report['status'],flush=True)
