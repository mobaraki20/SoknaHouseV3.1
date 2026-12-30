"""C50 exact real existing services transition, disposable hosted runner only.
C37 exact 1.0.26 environment is a fixture prerequisite, not requalification."""
import os,sys,json,time,secrets,subprocess
from pathlib import Path
assert os.environ.get('GITHUB_ACTIONS')=='true' and os.environ.get('RUNNER_ENVIRONMENT')=='github-hosted'
root=Path(os.environ['SOKNA_C50_FIXTURE_ROOT']).resolve()
assert root.is_relative_to(Path(os.environ['RUNNER_TEMP']).resolve()/'c36-clean') and root.name==('Sokna-Infra-QA-'+os.environ['GITHUB_RUN_ID']) and root==Path(os.environ['SOKNA_QA_INFRA_ROOT']).resolve() and root.drive.casefold()!=os.environ['SystemDrive'].casefold()
password=os.environ.pop('SOKNA_C50_FIXTURE_PASSWORD')
assert password.startswith('QaC36') and len(password)==37
evidence=Path(os.environ['RUNNER_TEMP'])/'clean-integration'
d=json.loads((root/'Infrastructure'/'infrastructure-state.json').read_text(encoding='utf-8-sig'))
assert d['last_operation']=='install'
def ps(script):
 return subprocess.check_output(['powershell','-NoProfile','-NonInteractive','-Command',script],text=True).strip()
def stop_service_settled(name):
 assert name=='SoknaPrintWorker','UNEXPECTED_SERVICE_STOP_REQUEST'
 script=r"""
$ErrorActionPreference='Stop'
$name='SoknaPrintWorker'
$key='HKLM:\SYSTEM\CurrentControlSet\Services\SoknaPrintWorker'
$s=Get-CimInstance Win32_Service -Filter "Name='SoknaPrintWorker'"
if($null-eq$s){throw 'PRINT_STOP_SERVICE_MISSING'}
$beforeState=[string]$s.State;$beforePid=[uint32]$s.ProcessId;$image=[string]$s.PathName
$reg=Get-ItemProperty -LiteralPath $key -ErrorAction Stop
$priorStart=[int]$reg.Start;$priorDelayed=$null
if($reg.PSObject.Properties.Name-contains'DelayedAutoStart'){$priorDelayed=[int]$reg.DelayedAutoStart}
if($priorStart-notin@(2,3,4)){throw 'PRINT_STOP_STARTUP_UNVERIFIED'}
$startTicks=$null
if($beforePid-gt0){try{$startTicks=(Get-Process -Id $beforePid -ErrorAction Stop).StartTime.ToUniversalTime().Ticks}catch{}}
$stopError='';$failureCode='';$restoreError=''
try{
 if($priorStart-ne4){Set-Service -Name $name -StartupType Disabled -ErrorAction Stop}
 $f=Get-ItemProperty -LiteralPath $key -ErrorAction Stop
 $s=Get-CimInstance Win32_Service -Filter "Name='SoknaPrintWorker'"
 if([int]$f.Start-ne4-or$s.PathName-cne$image){throw 'PRINT_STOP_FENCE_UNVERIFIED'}
 if($s.State-ne'Stopped'){
  try{
   Stop-Service -Name $name -ErrorAction Stop
   $g=Get-Service -Name $name -ErrorAction Stop
   try{$g.WaitForStatus('Stopped',[TimeSpan]::FromSeconds(30))}finally{$g.Dispose()}
  }catch{
   $stopError=$_.Exception.GetType().Name
   $deadline=[DateTime]::UtcNow.AddSeconds(18)
   while([DateTime]::UtcNow-lt$deadline){
    $s=Get-CimInstance Win32_Service -Filter "Name='SoknaPrintWorker'"
    if($s.State-eq'Stopped'-and[uint32]$s.ProcessId-eq0){break}
    if($beforePid-gt0-and[uint32]$s.ProcessId-gt0-and[uint32]$s.ProcessId-ne$beforePid){throw 'PRINT_STOP_RESTART_OBSERVED'}
    Start-Sleep -Milliseconds 250
   }
  }
 }
 $s=Get-CimInstance Win32_Service -Filter "Name='SoknaPrintWorker'"
 if($s.State-ne'Stopped'-or[uint32]$s.ProcessId-ne0){throw 'PRINT_STOP_RECONCILIATION_FAILED'}
 $alive=$false
 if($beforePid-gt0-and$null-ne$startTicks){try{$p=Get-Process -Id $beforePid -ErrorAction Stop;$alive=($p.StartTime.ToUniversalTime().Ticks-eq$startTicks)}catch{}}
 if($alive){throw 'PRINT_STOP_OWNED_PROCESS_STILL_RUNNING'}
}catch{$failureCode=$_.Exception.Message}
finally{
 try{
  $mode=switch($priorStart){2{'Automatic'};3{'Manual'};4{'Disabled'};default{throw 'PRINT_STOP_STARTUP_INVALID'}}
  Set-Service -Name $name -StartupType $mode -ErrorAction Stop
  if($null-ne$priorDelayed){Set-ItemProperty -LiteralPath $key -Name DelayedAutoStart -Type DWord -Value ([int]$priorDelayed) -ErrorAction Stop}
  elseif((Get-ItemProperty -LiteralPath $key -ErrorAction Stop).PSObject.Properties.Name-contains'DelayedAutoStart'){Remove-ItemProperty -LiteralPath $key -Name DelayedAutoStart -ErrorAction Stop}
 }catch{$restoreError=$_.Exception.GetType().Name}
}
$reg=Get-ItemProperty -LiteralPath $key -ErrorAction Stop
$s=Get-CimInstance Win32_Service -Filter "Name='SoknaPrintWorker'"
$afterDelayed=$null;if($reg.PSObject.Properties.Name-contains'DelayedAutoStart'){$afterDelayed=[int]$reg.DelayedAutoStart}
$valid=([int]$reg.Start-eq$priorStart)-and($afterDelayed-eq$priorDelayed)-and($s.PathName-ceq$image)-and($s.State-eq'Stopped')-and([uint32]$s.ProcessId-eq0)
if($restoreError-ne''){$failureCode='PRINT_STOP_STARTUP_RESTORE_FAILED'}
if(-not$valid-and$failureCode-eq''){$failureCode='PRINT_STOP_RECONCILIATION_INVALID'}
$row=[ordered]@{status=$(if($failureCode-eq''){'STOPPED'}else{'FAILED'});code=$failureCode;before_state=$beforeState;before_pid=[int]$beforePid;after_state=[string]$s.State;after_pid=[int]$s.ProcessId;stop_error_type=$stopError;startup_restored=($restoreError-eq'');startup_type_restored=([int]$reg.Start-eq$priorStart);delayed_restored=($afterDelayed-eq$priorDelayed);image_unchanged=($s.PathName-ceq$image)}
$row|ConvertTo-Json -Compress
if($failureCode-eq''){exit 0}else{exit 64}
"""
 result=subprocess.run(['powershell','-NoProfile','-NonInteractive','-Command',script],text=True,capture_output=True,timeout=100)
 if not result.stdout.strip():raise RuntimeError('PRINT_STOP_RECONCILIATION_NO_RECEIPT '+str(result.returncode))
 row=json.loads(result.stdout.strip().splitlines()[-1])
 if result.returncode!=0 or row.get('status')!='STOPPED':raise RuntimeError('PRINT_STOP_RECONCILIATION_FAILED '+json.dumps({'exit_code':result.returncode,'observation':row},sort_keys=True))
 print('PRINT_STOP_RECONCILED',json.dumps(row,sort_keys=True),flush=True)

def query(sql):
 candidates=list((root/'Infrastructure'/'MariaDB').rglob('mariadb.exe'))
 assert len(candidates)==1,'MariaDB client ambiguous'
 env=dict(os.environ,MYSQL_PWD=password)
 return subprocess.check_output([str(candidates[0]),'--no-defaults','--protocol=tcp','--host=127.0.0.1','--port=3306','--user=root','--batch','--skip-column-names','-e',sql],env=env,text=True).strip()
import hashlib,zipfile,urllib.request,urllib.error,http.cookiejar
from pywinauto import Desktop
def sha(p):
 with open(p,'rb') as f:return hashlib.file_digest(f,'sha256').hexdigest()
def read_text_retry(path,encoding='utf-8-sig',timeout=15):
 deadline=time.monotonic()+timeout
 while True:
  try:return path.read_text(encoding=encoding)
  except PermissionError:
   if time.monotonic()>=deadline:raise
   time.sleep(.01)
temp=Path(os.environ['RUNNER_TEMP'])
hh=list((temp/'web-package').rglob('LOCAL-231HN3-DIRECT-HH-N08-QA-NOT-INSTALL.zip'))
assert len(hh)==1 and sha(hh[0])=='a5dfd76a0f6e48a6caa5e04e4201b13cb8b26b8e182d7a539e29b578ea8fcaca'
web_zip=temp/'c50-hh-exact-web.zip'
with zipfile.ZipFile(hh[0]) as z:
 web_zip.write_bytes(z.read('artifacts/local/web.zip'))
origin1127=os.environ.get('SOKNA_F09_DIRECT_1127')=='YES'
f10=os.environ.get('SOKNA_F10_DUAL_ROOT')=='YES'
f10_push=os.environ.get('SOKNA_F10_RUNTIME_PUSH')=='YES'
assert not f10_push or f10,'F10_PUSH_REQUIRES_SPLIT_ROOT'
source1136=f10_push
origin1127=origin1127 and not source1136
assert not f10 or origin1127 or source1136,'F10_REQUIRES_EXACT_ORIGIN'
source_manifest=None;source_components={}
if origin1127:
 source_dir=temp/'services-1127'
 shell=source_dir/'SOKNA-Windows-Services-Setup-1.1.27.exe'
 source_manifest_path=source_dir/'windows-services-component-manifest-v2.json'
 raw_manifest=source_manifest_path.read_bytes()
 git_blob=hashlib.sha1(b'blob '+str(len(raw_manifest)).encode('ascii')+b'\0'+raw_manifest).hexdigest()
 assert git_blob=='265f48619c6a455158093bc6214cd9b8268fdb96','1127_SOURCE_MANIFEST_GIT_BLOB'
 source_manifest=json.loads(raw_manifest)
 assert source_manifest['format']=='sokna-windows-component-manifest-v2' and source_manifest['package_version']=='1.1.27','1127_SOURCE_MANIFEST_IDENTITY'
 source_components={x['component_id']:x for x in source_manifest['components']}
 expected_versions={'runtime':'1.0.7','print-agent':'6.2.11','maintenance':'0.3.18','maintenance-update-engine':'0.3.18','maintenance-recovery-console':'0.1.3'}
 assert {k:v['version'] for k,v in source_components.items()}==expected_versions,'1127_SOURCE_COMPONENT_VERSIONS'
 assert shell.stat().st_size==280286326 and sha(shell)=='1e4aa93fd5a53036fa91085f74bceebf24fdb68a8f82b0d406256a47d3ead5f4','1127_SOURCE_INSTALLER_PIN'
elif source1136:
 source_dir=temp/'services-1136-delivered'
 shell=source_dir/'SOKNA-Windows-Services-Setup-1.1.36.exe'
 assert sha(shell)=='23abd21c9923f55113f05807d87b13f9e39df1af8efffb238fcf2efa0d3eb7e6','1136_EXACT_SOURCE_EXE'
 cm=source_dir/'windows-services-component-manifest-v2.json';pm=source_dir/'payload-manifest.json'
 assert sha(cm)=='6759fd2f78db5ba99f09d8dff4afe5343b9856a36f63a4d7a52617a36138f790' and sha(pm)=='e4dfc1644a474b38b28399ceb84ae66f5742df46d77b5c26270d403a77f21a98','1136_EXACT_SOURCE_MANIFEST'
 source_manifest=json.loads(cm.read_text(encoding='utf-8-sig'))
 assert source_manifest['package_version']=='1.1.36'
 source_components={x['component_id']:x for x in source_manifest['components']}
 source_fixture_versions={k:v['version'] for k,v in source_components.items()}
 assert source_fixture_versions=={'runtime':'1.0.7','print-agent':'6.2.13','maintenance':'0.3.31','maintenance-update-engine':'0.3.31','maintenance-recovery-console':'0.1.7'}
 source_files={x['path']:x for x in json.loads(pm.read_text(encoding='utf-8-sig'))['files']}
 source_fixture_hashes={k:source_files[v['payload_primary']]['sha256'] for k,v in source_components.items()}
else:
 shell=temp/'services'/'SOKNA-Windows-Services-Setup-1.1.29.exe'
 assert sha(shell)=='68474463891078bb7c73130890279ab1be9bddaa492ec22e1a7d49f0ea1d9326'
assert sha(web_zip)=='b81af521fb8010fce3f3ff4c34a6946c375f02c9c5c401250bb15b4928827bfd'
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
wizard=desktop.window(title='سکنا | نصب جدید',class_name='TWizardForm')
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
if source1136:
 # Verify the exact delivered source's extracted payload before any component action.
 source_shell_root=Path(os.environ['ProgramFiles'])/'SOKNA Windows Services'
 assert sha(source_shell_root/'payload-manifest.json')==sha(pm)
 assert sha(source_shell_root/'windows-services-component-manifest-v2.json')==sha(cm)
 for rel,row in source_files.items():
  p=source_shell_root/rel
  assert p.resolve().is_relative_to(source_shell_root.resolve()) and not p.is_symlink() and p.is_file() and p.stat().st_size==row['size'] and sha(p)==row['sha256'],'1136_SOURCE_PAYLOAD_DRIFT'
if origin1127:
 # Historical 1.1.27 deliberately cannot install its frozen Recovery on a
 # blank machine. Construct ONLY that prerequisite for the disposable
 # existing-install fixture using the independently archived frozen 0.1.1. Do not patch
 # the installer or its admission checks, and do not claim clean acceptance.
 import shutil
 source_shell_root=Path(os.environ['ProgramFiles'])/'SOKNA Windows Services'
 assert source_shell_root.is_dir() and not source_shell_root.is_symlink(),'1127_SHELL_ROOT'
 source_index_path=source_dir/'artifact-index.json'
 assert sha(source_index_path)=='b8283a248772fb4b037cf1ef484e5886e3ddc3cd9613d28919a4d9a33f83161e','1127_INDEX_HASH'
 published=json.loads(source_index_path.read_text(encoding='utf-8-sig'))
 assert published['package_version']=='1.1.27' and published['windows_services']['sha256']==sha(shell),'1127_INDEX_IDENTITY'
 pm=source_shell_root/'payload-manifest.json'
 cm=source_shell_root/'windows-services-component-manifest-v2.json'
 assert sha(pm)==published['shell_manifest_sha256'] and sha(cm)==published['component_manifest_sha256'],'1127_PUBLISHED_MANIFEST_DRIFT'
 payload_doc=json.loads(pm.read_text(encoding='utf-8-sig'))
 shipped_doc=json.loads(cm.read_text(encoding='utf-8-sig'))
 assert payload_doc['package_version']==shipped_doc['package_version']=='1.1.27'
 shipped_components={x['component_id']:x for x in shipped_doc['components']}
 assert {k:v['version'] for k,v in shipped_components.items()}==expected_versions
 files={x['path']:x for x in payload_doc['files']}
 assert len(files)==len(payload_doc['files'])
 for rel,row in files.items():
  f=source_shell_root/rel
  assert f.resolve().is_relative_to(source_shell_root.resolve()) and not f.is_symlink() and f.is_file() and f.stat().st_size==row['size'] and sha(f)==row['sha256'],'1127_PUBLISHED_PAYLOAD_DRIFT'
 source_payload_hashes={k:files[v['payload_primary']]['sha256'] for k,v in shipped_components.items()}
 print('EXACT_1127_PUBLISHED_PAYLOAD_HASHES',json.dumps(source_payload_hashes),flush=True)
 assert ps("@(Get-Service -ErrorAction Stop | Where-Object Name -in @('SoknaRuntime','SoknaPrintWorker','SoknaMaintenanceSupervisor')).Count")=='0','1127_FIXTURE_ALREADY_HAS_SERVICES'
 rec=shipped_components['maintenance-recovery-console']
 rec_src=temp/'recovery-011'/'SoknaMaintenanceRecoveryConsole.exe'
 frozen_hash='368ea590a52b895d409d0bbc23926eebd58f512ac73a75dffac8163e5dc682dd'
 assert rec_src.is_file() and sha(rec_src)==frozen_hash,'1127_FROZEN_RECOVERY_PIN'
 assert frozen_hash in rec['accepted_installed_sha256'],'1127_FROZEN_RECOVERY_NOT_ALLOWLISTED'
 source_fixture_hashes=dict(source_payload_hashes,**{'maintenance-recovery-console':frozen_hash})
 source_fixture_versions=dict(expected_versions,**{'maintenance-recovery-console':'0.1.1'})
 rec_dst=source_shell_root/rec['installed_primary']
 assert rec_dst.resolve().is_relative_to(source_shell_root.resolve()) and not rec_dst.exists() and not rec_dst.parent.exists(),'1127_FIXTURE_RECOVERY_NOT_ABSENT'
 # The fixture has no prior service or Recovery state. It models the
 # already-installed Recovery prerequisite, never a production installation.
 dash.wrapper_object().close()
 dash.wait_not('exists visible',timeout=30)
 rec_dst.parent.mkdir(parents=True,exist_ok=False)
 shutil.copy2(rec_src,rec_dst)
 assert sha(rec_dst)==source_fixture_hashes['maintenance-recovery-console']
 evidence.mkdir(parents=True,exist_ok=True)
 (evidence/'1127-existing-origin-fixture.json').write_text(json.dumps(dict(status='EXACT_PUBLISHED_RECOVERY_PREREQUISITE_FIXTURE_ONLY',source_installer_sha256=sha(shell),source_index_sha256=sha(source_index_path),source_component_manifest_sha256=sha(cm),source_shell_manifest_sha256=sha(pm),payload_hashes=source_payload_hashes,fixture_hashes=source_fixture_hashes,fixture_versions=source_fixture_versions,full_field_binary_match_not_claimed=True,existing_services_before=False,only_recovery_seeded=True,old_clean_install_accepted=False,production_authorized=False),indent=2),encoding='utf-8')
 proc=subprocess.Popen([str(source_shell_root/'SoknaSetupUi.exe')])
 dash.wait('exists ready',timeout=60)
 print('1127_EXISTING_RECOVERY_FIXTURE_READY',flush=True)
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
if origin1127 and (blocked or not ready or modal):
 evidence.mkdir(parents=True,exist_ok=True)
 row=dict(status='SOURCE_1127_EXISTING_FIXTURE_PLAN_BLOCKED_NO_SERVICES_MUTATION' if blocked else 'SOURCE_1127_EXISTING_FIXTURE_PLAN_UNCLASSIFIED_NO_SERVICES_MUTATION',source_release_tag='windows-services-v1.1.27-print-stop-rc.1',source_release_prerelease=True,source_shell_sha256=sha(shell),source_manifest_git_blob_sha1='265f48619c6a455158093bc6214cd9b8268fdb96',source_component_versions=source_fixture_versions,fresh_install_blocked=blocked,fresh_install_ready=ready,unexpected_modal=modal,visible_dashboard_labels=labels[:120],windows_services_mutation_started=False,production_authorized=False)
 (evidence/'f09-direct-1127-source-preflight.json').write_text(json.dumps(row,indent=2),encoding='utf-8')
 print('DIRECT_1127_SOURCE_PREFLIGHT_RESULT',json.dumps(row,ensure_ascii=True),flush=True)
 if f10:raise RuntimeError('F10_SOURCE_FIXTURE_NOT_READY')
 sys.exit(0)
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
expected_actions={x:'INSTALL' for x in ('runtime','print-agent','maintenance','maintenance-update-engine','maintenance-recovery-console')}
if origin1127:expected_actions['maintenance-recovery-console']='KEEP'
assert actions==expected_actions,'SOURCE_ACTIONS_UNEXPECTED'
initial=[e for e in events if e.get('event_name')=='recovery_initial_provision_completed' and e.get('result')=='completed']
if origin1127:
 assert not initial and sha(rec_dst)==source_fixture_hashes['maintenance-recovery-console'],'1127_FIXTURE_RECOVERY_CHANGED'
else:
 assert len(initial)==1 and initial[0]['data']['existing_recovery_mutation'] is False,'FIRST_RECOVERY_PROVISION_UNVERIFIED'
 assert initial[0]['data']['after_sha256']==(source_fixture_hashes['maintenance-recovery-console'] if source1136 else '6d3f6af078b8b7c484d03b32c5376891216c06f9ec038b12939ae26691508f69')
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
recovery=sup.parent.parent/'Recovery'/'SoknaMaintenanceRecoveryConsole.exe'
identity=data/'Maintenance'/'installed-release-identity.json'
if origin1127 or source1136:
 source_component_paths={'runtime':binary('SoknaRuntime'),'print-agent':binary('SoknaPrintWorker'),'maintenance':sup,'maintenance-update-engine':sup.with_name('SoknaMaintenanceUpdateEngine.exe'),'maintenance-recovery-console':recovery}
 source_component_hashes={k:sha(v) for k,v in source_component_paths.items()}
 for component_id,component_hash in source_component_hashes.items():
  assert component_hash==source_fixture_hashes[component_id],'EXACT_SOURCE_COMPONENT_HASH_'+component_id.upper().replace('-','_')
 print('EXACT_SOURCE_COMPONENTS',json.dumps({'versions':source_fixture_versions,'hashes':source_component_hashes}),flush=True)
else:
 assert sha(sup)=='5d19ef53ff8d75cb1af66f75b496ba40dd83dadcd59871b5e95da9eff6281bad'
 assert sha(sup.with_name('SoknaMaintenanceUpdateEngine.exe'))=='2ca47985c0f493299cea68bad89b2b4e5ba8bd30f31d0ca1b926145baa8bd660'
 assert sha(recovery)=='6d3f6af078b8b7c484d03b32c5376891216c06f9ec038b12939ae26691508f69'
 assert sha(binary('SoknaRuntime'))=='514772f637aaee832c4f1e03ce3ecbf5dabad7c0e041863ed4d5da9f95ad28ca'
 assert sha(binary('SoknaPrintWorker'))=='48b9e78c1d4786843625d9cb1e80e2377b76d7a2c2ae92b3db48809d959bb08e'
assert by['SoknaMaintenanceSupervisor']['State']=='Running' and by['SoknaPrintWorker']['State']=='Running'
# Unpaired Runtime is allowed by its shipped policy.
with session.open(origin+'/login.php',timeout=30) as resp:
 assert resp.status==200 and resp.headers['X-Sokna-Build']==exact_version
assert query('SELECT COUNT(*) FROM sokna_ci_integrated_windows.schema_migrations')=='97'
assert query('SELECT COUNT(*) FROM sokna_ci_integrated_windows.users')=='1'
evidence.mkdir(parents=True,exist_ok=True)
(evidence/'clean-integration.json').write_text(json.dumps(dict(status=('PASS_1127_EXISTING_ORIGIN_FIXTURE_ONLY' if origin1127 else 'PASS'),prerequisite_sha256='7cc82e5e03cba623ecbe3f64dbf13579f09bd7a28f7a8a1873e3a98db222b3e3',rewrite_module_loaded=True,php_zip_loaded=True,shell_sha256=sha(shell),source_shell_version=('1.1.36' if source1136 else '1.1.27' if origin1127 else '1.1.29'),source_manifest_git_blob_sha1=('265f48619c6a455158093bc6214cd9b8268fdb96' if origin1127 else None),source_component_versions=(source_fixture_versions if (origin1127 or source1136) else None),source_component_hashes=(source_component_hashes if (origin1127 or source1136) else None),web_sha256=sha(web_zip),actual_bootstrap_dashboard_setuphost=True,initial_recovery_provision_verified=(not origin1127),all_five_initial_actions_verified=(not origin1127),existing_origin_fixture_only=origin1127,service_file_hashes_verified=True,maintenance_running=True,print_running=True,runtime_state=by['SoknaRuntime']['State'],pairing_tested=False,web_http_setup=True,migrations=97,admin_only=True,operator_authorized=False,production_approved=False),indent=2))
recovery=sup.parent.parent/'Recovery'/'SoknaMaintenanceRecoveryConsole.exe'
identity=data/'Maintenance'/'installed-release-identity.json'
if not (origin1127 or source1136):
 # Real existing installation is the prerequisite, not a second clean
 # acceptance claim. Change only Recovery using the dedicated owner.
 backup=recovery.with_name(recovery.name+'.before-017')
 proof=recovery.parent/'recovery-transition-013-017.json'
 old_recovery='6d3f6af078b8b7c484d03b32c5376891216c06f9ec038b12939ae26691508f69'
 target_recovery='9de81a7d36470692249967dd92dcdad9dc2d45ccf8c41e32f60a12f1f19f2024'
 source=Path.cwd()/'packaging'/'windows'/'scripts'/'invoke-recovery-017-independent.ps1'
 payload=temp/'recovery-017'
 assert sha(payload/'SoknaMaintenanceRecoveryConsole.exe')==target_recovery
 query('CREATE TABLE sokna_ci_integrated_windows.qa_preserve_marker (value INT NOT NULL); INSERT INTO sokna_ci_integrated_windows.qa_preserve_marker VALUES (13017)')
 before_hashes={str(p):sha(p) for p in (sup,sup.with_name('SoknaMaintenanceUpdateEngine.exe'),binary('SoknaRuntime'),binary('SoknaPrintWorker'))}
 before_identity=sha(identity) if identity.exists() else None
 def assert_preserved():
  assert all(sha(Path(p))==h for p,h in before_hashes.items()),'NON_RECOVERY_BINARY_DRIFT'
  assert (sha(identity) if identity.exists() else None)==before_identity,'IDENTITY_DRIFT'
  assert query('SELECT value FROM sokna_ci_integrated_windows.qa_preserve_marker')=='13017'
  assert query('SELECT COUNT(*) FROM sokna_ci_integrated_windows.schema_migrations')=='97'
 def invoke():
  # Use the native Windows PowerShell module search defaults, not
  # the inherited PowerShell 7 runner module path.
  env=dict(os.environ)
  env.pop('PSModulePath',None)
  native=Path(os.environ['SystemRoot'])/'System32'/'WindowsPowerShell'/'v1.0'/'powershell.exe'
  p=subprocess.run([str(native),'-NoProfile','-NonInteractive','-File',str(source),'-PayloadRoot',str(payload)],env=env,capture_output=True,text=True,timeout=120)
  print('RECOVERY_TRANSITION_EXIT',p.returncode,flush=True)
  print('RECOVERY_TRANSITION_OUTPUT',p.stdout[-1000:],flush=True)
  if p.returncode:print('RECOVERY_TRANSITION_FAILURE',p.stderr[-2000:],flush=True)
  return p
 # Separate, explicitly quiescent ACL migration on the exact CI
 # predecessor. Never run this script on a customer machine.
 env=dict(os.environ)
 env.pop('PSModulePath',None)
 native=Path(os.environ['SystemRoot'])/'System32'/'WindowsPowerShell'/'v1.0'/'powershell.exe'
 transition_root=Path.cwd()
 acl_script=transition_root/'release-ops'/'tests'/'test-installed-maintenance-state-acl-v1.ps1'
 acl_receipt=evidence/'state-acl-installed-qa.json'
 secured=subprocess.run([str(native),'-NoProfile','-NonInteractive','-File',str(acl_script),'-RepoRoot',str(transition_root),'-FixtureInfraRoot',str(root),'-ExpectedSupervisor',str(sup),'-Output',str(acl_receipt)],env=env,capture_output=True,text=True,timeout=240)
 print('STATE_ACL_MIGRATION_EXIT',secured.returncode,flush=True)
 print(secured.stdout[-1500:],flush=True)
 if secured.returncode:print(secured.stderr[-2500:],flush=True)
 assert secured.returncode==0 and acl_receipt.exists(),'EXACT_PREDECESSOR_ACL_LAB_FAILED'
 acl_result=json.loads(acl_receipt.read_text(encoding='utf-8-sig'))
 assert acl_result['status']=='PASS_EXACT_PREDECESSOR_ACL_LAB' and acl_result['protected_descendants_preserved'] and acl_result['post_restart_state_protected'] and not acl_result['production_approved']
 assert_preserved()
 completed=invoke()
 assert completed.returncode==0 and sha(recovery)==target_recovery and sha(backup)==old_recovery and proof.exists(),'RECOVERY_FIXTURE_TRANSITION_FAILED'
 assert_preserved()
 
else:
 old_recovery=sha(recovery)
 assert old_recovery==source_fixture_hashes['maintenance-recovery-console'],'EXACT_RECOVERY_BASELINE_NOT_ACCEPTED'
 query('CREATE TABLE sokna_ci_integrated_windows.qa_preserve_marker (value INT NOT NULL); INSERT INTO sokna_ci_integrated_windows.qa_preserve_marker VALUES (13017)')
 print('DIRECT_1127_RECOVERY_AND_MAINTENANCE_BASELINE_HELD',json.dumps({'maintenance_sha256':sha(sup),'engine_sha256':sha(sup.with_name('SoknaMaintenanceUpdateEngine.exe')),'recovery_sha256':old_recovery}),flush=True)
print('EXACT_EXISTING_PREDECESSOR_READY',flush=True)

# Reuse C52's exact Linux userspace and KD, on loopback only.
if origin1127 or source1136:
 env=dict(os.environ);env.pop('PSModulePath',None)
 native=Path(os.environ['SystemRoot'])/'System32'/'WindowsPowerShell'/'v1.0'/'powershell.exe'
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
def wsl(*args,stdin=None):
 r=subprocess.run(['wsl.exe','-d',distro,'-u','root','--',*args],input=stdin,capture_output=True,timeout=120)
 if r.returncode:
  print('WSL_FIXTURE_COMMAND_FAILED',args[0],r.returncode,flush=True)
  raise RuntimeError('WSL_FIXTURE_FAILED')
 return r.stdout.decode('utf-8',errors='replace').strip()
def linux_path(path):
 return wsl('wslpath','-a',str(path).replace('\\','/'))
script=temp/'c53-wsl-kd-fixture.sh'
script.write_text((Path.cwd()/'packaging/windows/qa/c53-wsl-kd-fixture.sh').read_text(),encoding='utf-8',newline='\n')
assert wsl('php','-r','echo PHP_VERSION;').startswith('8.3.')
wsl('bash',linux_path(script),linux_path(kd))
phps=list((root/'Infrastructure').rglob('php.exe'));assert len(phps)==1
php=phps[0];helper=Path.cwd()/'packaging/windows/qa/c53-paired-native.php'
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
for i in range(360):
 try:pubstatus=public_api('status');break
 except OSError as exc:
  if i%30==0:print('KD_HTTP_WAIT',i//2,type(exc).__name__,flush=True)
  time.sleep(.5)
else:raise RuntimeError('KD_HTTP_NOT_READY_AFTER_180S')
assert pubstatus['success'] and not pubstatus['setup']['installed'],'KD_NOT_FRESH'
setup=dict(csrf=pubstatus['csrf'],storage_dir='/opt/sokna-c52-lab/private',db=dict(host='127.0.0.1',port=3307,name='sokna_c52_lab',user='c52lab',**{'pass':'disposable-fixture-only-c52'}),create_database=False,routing_probe_ok=True,owner_password='DisposableC53Owner-123',emergency_password='DisposableC53Emergency-123')
pr=public_api('install',setup)
assert pr['success'] and pr['installed'] and not pr['paired']
def public_query(sql):
 return wsl('mariadb','--socket=/run/mysqld/mysqld.sock','-N','-B',stdin=(sql+';\n').encode('utf-8'))
def local_call(mode,stdin=None,helper_path=None):
 cp=subprocess.run([str(php),'-c',str(php.parent/'php.ini'),'-d','display_errors=stderr',str(helper_path or helper),str(root),mode],input=stdin,capture_output=True,text=True,timeout=120)
 if cp.returncode:
  for line in cp.stderr.splitlines():
   try: d=json.loads(line)
   except (ValueError,TypeError): continue
   if isinstance(d,dict) and set(d)=={'stage','type','code','line'} and all(isinstance(d[k],str) and d[k].replace('_','').isalnum() and len(d[k])<=80 for k in ('stage','type','code')) and isinstance(d['line'],int): print('SAFE_PAIR_DIAGNOSTIC',json.dumps(d),flush=True)
  raise RuntimeError('PAIR_MODE_'+mode+'_EXIT_'+str(cp.returncode))
 return json.loads(cp.stdout)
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
print_data=data/'print-worker'
if f10:
 # Fixture construction only, using the exact already-paired 1.1.27 origin
 # and its real encrypted print data. The runner is disposable, not the café.
 import winreg,shutil,sqlite3
 assert data.drive.casefold()!=root.drive.casefold(),'F10_FIXTURE_REQUIRES_DISTINCT_VOLUMES'
 assert print_data.is_dir() and not print_data.is_symlink(),'F10_SOURCE_PRINT_ROOT'
 legacy_root=root/'F10-legacy-data'
 assert not legacy_root.exists(),'F10_LEGACY_ROOT_EXISTS'
 legacy_root.mkdir()
 target_print=legacy_root/'print-worker'
 stop_service_settled('SoknaPrintWorker')
 for marker in ('config.json','secret.dat','queue.db'):assert (print_data/marker).is_file()
 c=sqlite3.connect(print_data/'queue.db')
 try:
  assert c.execute('PRAGMA quick_check').fetchone()==('ok',)
  assert c.execute('PRAGMA wal_checkpoint(TRUNCATE)').fetchone()[0]==0,'F10_FIXTURE_QUEUE_CHECKPOINT_BUSY'
 finally:c.close()
 source_files={str(x.relative_to(print_data)):sha(x) for x in print_data.rglob('*') if x.is_file()}
 copied=subprocess.run(['robocopy',str(print_data),str(target_print),'/E','/COPYALL','/DCOPY:DAT','/R:1','/W:1','/XJ','/NFL','/NDL','/NJH','/NJS','/NP'],capture_output=True,timeout=120)
 assert copied.returncode<8,'F10_FIXTURE_PRINT_COPY_FAILED'
 assert {str(x.relative_to(target_print)):sha(x) for x in target_print.rglob('*') if x.is_file()}==source_files,'F10_FIXTURE_PRINT_COPY_DRIFT'
 reg_key=r'SOFTWARE\Sokna\Local\PrintWorker'
 def read_print_root():
  with winreg.OpenKey(winreg.HKEY_LOCAL_MACHINE,reg_key,0,winreg.KEY_READ|winreg.KEY_WOW64_64KEY) as key:return winreg.QueryValueEx(key,'DataRoot')
 with winreg.CreateKeyEx(winreg.HKEY_LOCAL_MACHINE,reg_key,0,winreg.KEY_READ|winreg.KEY_WRITE|winreg.KEY_WOW64_64KEY) as key:
  try: old_root,old_type=winreg.QueryValueEx(key,'DataRoot')
  except FileNotFoundError: old_root,old_type=str(print_data),winreg.REG_SZ
  assert Path(os.path.expandvars(old_root)).resolve()==print_data.resolve(),'F10_FIXTURE_SOURCE_BINDING_CONFLICT'
  assert old_type in (winreg.REG_SZ,winreg.REG_EXPAND_SZ),'F10_FIXTURE_SOURCE_BINDING_TYPE'
  winreg.SetValueEx(key,'DataRoot',0,winreg.REG_SZ,str(target_print))
 # Reject other durable bindings rather than changing them to make the test pass.
 for keyname,view in ((reg_key,winreg.KEY_WOW64_32KEY),(r'SOFTWARE\Sokna\PrintAgent',winreg.KEY_WOW64_64KEY),(r'SOFTWARE\Sokna\PrintAgent',winreg.KEY_WOW64_32KEY)):
  try:
   with winreg.OpenKey(winreg.HKEY_LOCAL_MACHINE,keyname,0,winreg.KEY_READ|view) as key:other,_=winreg.QueryValueEx(key,'DataRoot')
  except FileNotFoundError:continue
  assert not other or Path(os.path.expandvars(other)).resolve()==target_print.resolve(),'F10_FIXTURE_OTHER_REGISTRY_CONFLICT'
 for name in ('SOKNA_PRINT_WORKER_DATA_ROOT','SOKNA_PRINT_AGENT_DATA_ROOT'):
  assert ps("[Environment]::GetEnvironmentVariable('"+name+"','Machine')")=='' ,'F10_FIXTURE_MACHINE_ENV_PRESENT'
 default_print=print_data
 shutil.rmtree(default_print)
 assert not default_print.exists()
 print_data=target_print
 state_path=data/'setup/windows-services-state.json'
 active=json.loads(state_path.read_text(encoding='utf-8-sig'))
 assert active.get('format')==('sokna-windows-services-install-state-v2' if source1136 else 'sokna-windows-services-install-state-v1') and active.get('package_version')==('1.1.36' if source1136 else '1.1.27') and active.get('paired') is True,'F10_FIXTURE_ACTIVE_STATE_V1'
 if active.get('print_data_root'):
  assert Path(active['print_data_root']).resolve()==default_print.resolve(),'F10_FIXTURE_ACTIVE_PRINT_BINDING'
  active['print_data_root']=str(print_data)
  state_path.write_text(json.dumps(active,ensure_ascii=False),encoding='utf-8')
 f10_state_before=state_path.read_bytes()
 legacy_state=legacy_root/'setup/windows-services-state.json'
 legacy_state.parent.mkdir()
 legacy_state.write_text(json.dumps(dict(format='sokna-windows-services-install-state-v1',package_version='1.0.17',install_root=str(installroot),data_root=str(legacy_root),paired=True,pairing_phase='',pending_pairing_id='')),encoding='utf-8')
 legacy_runtime=legacy_root/'runtime/runtime-config.json'
 legacy_runtime.parent.mkdir()
 legacy_runtime.write_text('{"fixture":"historical runtime witness; not active"}',encoding='utf-8')
 legacy_hash=sha(legacy_state)
 reg_before=read_print_root()
 assert Path(reg_before[0]).resolve()==print_data.resolve()
 health_path=print_data/'health.json'
 health_before=health_path.stat().st_mtime_ns if health_path.exists() else 0
 ps("$ErrorActionPreference='Stop'; Start-Service SoknaPrintWorker; (Get-Service SoknaPrintWorker).WaitForStatus('Running',[TimeSpan]::FromSeconds(60))")
 deadline=time.monotonic()+60
 while time.monotonic()<deadline:
  if health_path.exists() and health_path.stat().st_mtime_ns>health_before:break
  time.sleep(1)
 else:raise RuntimeError('F10_OLD_PRINT_SERVICE_D_ROOT_HEALTH_NOT_UPDATED')
 assert not default_print.exists() and read_print_root()==reg_before,'F10_OLD_PRINT_SERVICE_FALLBACK_OR_BINDING_DRIFT'
 assert local_call('status')==status,'F10_PREDECESSOR_PAIRING_DRIFT'
 print('F10_ACTUAL_PAIRED_SPLIT_ROOT_FIXTURE_READY',flush=True)
 (evidence/'f10-split-root-origin-fixture.json').write_text(json.dumps(dict(status=('PASS_F10_PAIRED_1136_SPLIT_ROOT_FIXTURE' if source1136 else 'PASS_F10_PAIRED_1127_SPLIT_ROOT_FIXTURE'),actual_source_binaries=True,actual_local_public=True,distinct_volumes=True,actual_print_service_health_in_custom_root=True,historical_state_version='1.0.17',active_state_version=('1.1.36' if source1136 else '1.1.27'),real_pairing=True,full_field_binary_match_not_claimed=True,production_authorized=False),indent=2))
preserved={str(p):sha(p) for p in [root/'config.php',data/'runtime/runtime-config.json',data/'runtime/runtime-token.private',data/'runtime/local-token.private',*(data/'Maintenance/secrets').glob('*.key')] if p.is_file()}
assert len(preserved)>=7,'EXPECTED_KEYS_NOT_PRESENT'
if f10:
 for p in (legacy_state,legacy_runtime):preserved[str(p)]=sha(p)
media=root/'Data'/'c51-retained-media-witness.dat';media.write_bytes(b'c51-synthetic-media-retained')
preserved[str(media)]=sha(media)
paired_before=local_call('status');heartbeat_before=heartbeat()

# A new acceptance test starts here. The prior installation and
# independent Recovery step are fixture construction, not new release gates.
result.wrapper_object().close()
result.wait_not('exists visible',timeout=30)
dash.wrapper_object().close()
dash.wait_not('exists visible',timeout=45)
f09=os.environ.get('SOKNA_F09_PAIRED')=='YES'
target_version='1.1.37' if f10_push else ('1.1.36' if f10 else ('1.1.34' if f09 else '1.1.33'))
matches=list((temp/'services-1132').rglob(f'SOKNA-Windows-Services-Setup-{target_version}.exe'))
assert len(matches)==1,'1130_ARTIFACT_AMBIGUOUS'
shell1130=matches[0]
composition=json.loads((shell1130.parent/'COMPOSITION-QA.json').read_text(encoding='utf-8-sig'))
assert composition['source']==os.environ['SOKNA_C83_BUILD_SHA'] and composition['status']=='QA_CANDIDATE_NOT_INSTALL' and not composition['production_authorized'] and sha(shell1130)==composition['installer_sha256'],'1133_PIN_MISMATCH'
target_manifest=None
if origin1127 or source1136:
 target_manifest=json.loads((shell1130.parent/'windows-services-component-manifest-v2.json').read_text(encoding='utf-8-sig'))
patched=os.environ.get('SOKNA_C83_PATCHED_CORE')=='YES'
idx=json.loads((shell1130.parent/'INSTALLER_BUILD.json').read_text(encoding='utf-8-sig'))
assert idx['source_git_sha']==composition['source'] and idx['distributable_sha256']==sha(shell1130)
metadata_test=os.environ.get('SOKNA_F09_METADATA')=='YES'
r26=os.environ.get('SOKNA_F09_R26_PAIRED')=='YES'
r27print=os.environ.get('SOKNA_F09_R27_PRINT_CUT')=='YES'
r28queue=os.environ.get('SOKNA_F09_R28_NONEMPTY_QUEUE')=='YES'
r29forward=os.environ.get('SOKNA_F09_R29_FORWARD')=='YES'
r30maintenance=os.environ.get('SOKNA_F09_R30_MAINTENANCE_CUT')=='YES'
r30mode=os.environ.get('SOKNA_F09_R30_MAINTENANCE_MODE','rollback').casefold()
if f10_push:assert not (r27print or r28queue or r29forward or r30maintenance or r26 or metadata_test),'F10_PUSH_POSITIVE_UPGRADE_ONLY'
if r29forward:assert r27print and r28queue
if r30maintenance:assert r27print and r28queue and r30mode in ('rollback','forward','error') and not r29forward
if r30maintenance:
 for path in (recovery,backup,proof):
  assert path.is_file()
  preserved[str(path)]=sha(path)
# F10 R29 reruns the real print-activation cut and same-transaction forward recovery on the exact 1.1.36 C/D split-root package.
# Admission proof is pinned to the rebuilt host from the exact 1.1.36 composition artifact.
if r27print:
 assert f09 and not metadata_test and (composition['version']=='1.1.36' if f10 else composition['version']=='1.1.34')
 if f10:
  assert origin1127 and r29forward and r28queue
  assert composition['source']==os.environ['SOKNA_C83_BUILD_SHA'] and sha(shell1130)==composition['installer_sha256']
  assert composition['f10_tested_core_reused'] is True and composition['core_sha256']=='65e5ee48d21fc825497f9bad60338856034a0c6d4c8898a9d282cc2dd2725711'
  assert set(composition['changed_files'])=={'pair-windows-services.ps1','setup-windows-components-core-v5.ps1','setup-windows-components-v4.ps1','SoknaSetupHost.exe','SoknaSetupUi.exe','WINDOWS_SERVICES_VERSION.txt','windows-services-component-manifest-v2.json','recover-retained-windows-services.ps1','collect-support-v2-core.ps1','collect-support-v2.ps1'}
  assert target_manifest['package_version']=='1.1.36'
 else:
  if r28queue and not r29forward and not r30maintenance:
   assert composition['source']=='34085a54aa76cfbbd5bbc6be3c5bd171a9d646d5' and sha(shell1130)=='e5693a3b93d4fc7ce4ec86e219957ebcd9f81583bf1aa1c0c18682dabdde5fd0' and idx['shell_manifest_sha256']=='a00c87242d03e4740f53fe9f984e9e6d688f71501a10e7fe0b6ce0653d704453'
  if os.environ.get('SOKNA_F09_R27_PRINT_RETRY')=='YES':
   assert composition['source']=='fa2324f7fca71d4f82bfbc54665fa47dbfd9875b' and sha(shell1130)=='b73794b035aedd8123d0acf8575acedbb73270ec3c86cc7c432a3ddf825bbf22' and idx['shell_manifest_sha256']=='7882900e473ed1133ab501b3196d4b07503e34f026eb5f502e1204f009294e3c'
 expected_core='65e5ee48d21fc825497f9bad60338856034a0c6d4c8898a9d282cc2dd2725711' if f10 else ('5e742874b484a28b4f845cfc331c981ad2cf09f815fd57573425197747138463' if r30maintenance else '6497fc17defe9478f8a6929650caa133d3f89082f050c4dc9aa936c2d64a926e')
 assert composition['all_component_binaries_exact'] is True and composition['core_unchanged'] is False and composition['core_sha256']==expected_core and composition['wrapper_sha256']=='bf3f80e5e2c0d1a92b4e3416c73840802c122277c6beae56aa157b48c044ace8'
 assert idx['shell_manifest_sha256']==sha(shell1130.parent/'payload-manifest.json')
 native=json.loads((shell1130.parent/'durable-evidence-qa.json').read_text(encoding='utf-8-sig'))
 assert native['status']=='PASS_F09_DURABLE_EVIDENCE_NATIVE_ONLY' and all(native['checks'].values())
elif r26:
 assert f09 and not metadata_test and composition['source']=='3757aada8a3254a188dba0fe55772c8a7cdcb3c5'
 assert sha(shell1130)=='8c489d93265b45640a099789c83a7fd4d91b0aa5125e36151070d9bc82fdf545'
 assert composition['version']=='1.1.34' and set(composition['changed_files'])=={'pair-windows-services.ps1','setup-windows-components-core-v5.ps1','setup-windows-components-v4.ps1','SoknaSetupHost.exe','SoknaSetupUi.exe','WINDOWS_SERVICES_VERSION.txt','windows-services-component-manifest-v2.json','recover-retained-windows-services.ps1'}
 assert composition['all_component_binaries_exact'] is True and composition['core_unchanged'] is False and composition['core_sha256']=='72fbeda1b5734e082b6fb637ae01f88b66ab12b2519bb91182e507803ef43b1e' and composition['wrapper_sha256']=='bf3f80e5e2c0d1a92b4e3416c73840802c122277c6beae56aa157b48c044ace8'
 assert idx['shell_manifest_sha256']==sha(shell1130.parent/'payload-manifest.json')=='e7dc5ac82432509fd94e8c70d2d686719fecf45baa7fd9eba182931d66236300'
 native=json.loads((shell1130.parent/'durable-evidence-qa.json').read_text(encoding='utf-8-sig'))
 assert native['status']=='PASS_F09_DURABLE_EVIDENCE_NATIVE_ONLY' and all(native['checks'].values())
elif f10_push:
 assert f09 and source1136 and not metadata_test
 assert composition['source']==os.environ['SOKNA_C83_BUILD_SHA']=='d322b468eb9098b83d4b4e93aaba4cbd2a0df4a1'
 assert sha(shell1130)=='d723fcab09cbd6dc8d2d03e5b883791bdf40cdd24de6bbcb6bd7b28d40801a22' and composition['version']==target_version
 assert composition['other_component_binaries_exact'] is True and composition['core_unchanged'] is True and composition['core_sha256']=='65e5ee48d21fc825497f9bad60338856034a0c6d4c8898a9d282cc2dd2725711'
 assert composition['runtime_sha256']=='f3fa647fac88249be3083f7c65582350e1e9cbaf2de980f7ae67f9467b91760b'
 assert idx['shell_manifest_sha256']==sha(shell1130.parent/'payload-manifest.json')=='2fb79fe8acf94fd29909d8884c33434a471aa254176910a25ad5ccf0a3a2d0ca'
 assert target_manifest['package_version']==target_version and sha(shell1130.parent/'windows-services-component-manifest-v2.json')=='2860fb3ba986036c5b61aa0f866fe6ede5f043455d17b5f36eb462913410a8ec'
 assert set(composition['changed_files'])=={'_payload/runtime/SoknaRuntimeService.exe','SoknaSetupHost.exe','SoknaSetupUi.exe','WINDOWS_SERVICES_VERSION.txt','windows-services-component-manifest-v2.json'}
elif f10:
 assert f09 and origin1127 and not metadata_test
 assert composition['source']==os.environ['SOKNA_C83_BUILD_SHA'] and composition['version']=='1.1.36'
 assert composition['all_component_binaries_exact'] is True and composition['f10_tested_core_reused'] is True
 assert composition['core_sha256']=='65e5ee48d21fc825497f9bad60338856034a0c6d4c8898a9d282cc2dd2725711' and composition['wrapper_sha256']=='bf3f80e5e2c0d1a92b4e3416c73840802c122277c6beae56aa157b48c044ace8'
 assert idx['shell_manifest_sha256']==sha(shell1130.parent/'payload-manifest.json')
 assert target_manifest['package_version']==target_version
 assert set(composition['changed_files'])=={'pair-windows-services.ps1','setup-windows-components-core-v5.ps1','setup-windows-components-v4.ps1','SoknaSetupHost.exe','SoknaSetupUi.exe','WINDOWS_SERVICES_VERSION.txt','windows-services-component-manifest-v2.json','recover-retained-windows-services.ps1','collect-support-v2-core.ps1','collect-support-v2.ps1'}
elif origin1127:
 assert f09 and not metadata_test and composition['source']=='f30596dc50743002021800f24ada74e46a632788'
 assert sha(shell1130)=='be98a073dc72530731fe9e8d9b77615a0860d5c958be7a4bf084d61de2954c2e'
 assert composition['version']=='1.1.34' and set(composition['changed_files'])=={'pair-windows-services.ps1','setup-windows-components-core-v5.ps1','setup-windows-components-v4.ps1','SoknaSetupHost.exe','SoknaSetupUi.exe','WINDOWS_SERVICES_VERSION.txt','windows-services-component-manifest-v2.json','recover-retained-windows-services.ps1'}
 assert composition['all_component_binaries_exact'] is True and composition['core_unchanged'] is False and composition['core_sha256']=='5e742874b484a28b4f845cfc331c981ad2cf09f815fd57573425197747138463'
 assert idx['shell_manifest_sha256']==sha(shell1130.parent/'payload-manifest.json')
 assert target_manifest['package_version']=='1.1.34'
elif f09:
 assert sha(shell1130)==('2d725914f234ce7eeb3b1925ca3391093aa5c66f79ff85379e845f1f47126989' if metadata_test else 'b8c906f840df9b227f45236518f42bc8c564e81866e249495824658dc6345014')
 assert composition['version']=='1.1.34' and set(composition['changed_files'])=={'pair-windows-services.ps1','setup-windows-components-core-v5.ps1','SoknaSetupHost.exe','SoknaSetupUi.exe','WINDOWS_SERVICES_VERSION.txt','windows-services-component-manifest-v2.json','recover-retained-windows-services.ps1'}
 assert composition['all_component_binaries_exact'] is True and composition['core_unchanged'] is False and composition['core_sha256']=='985e1fc022a679ccea602b1b2f735baa9034f1ed0545e266bb8db6d8003caa49'
elif patched:
 assert composition['changed_files']==['setup-windows-components-core-v5.ps1'] and composition['core_unchanged'] is False and composition['all_component_binaries_exact'] is True and composition['core_sha256']=='d6f8c0db60e1834f4d6ba1616e2cb4bd0e59d0938dbf459b78d1d59e547b6f8b'
else:
 assert sha(shell1130)=='80588aa66a9d14b78eea9afa3653b7a58665d8001836313d55b22d534441af94'
if f09:
 state_path=data/'setup/windows-services-state.json'
 before_state=json.loads(state_path.read_text(encoding='utf-8-sig'))
 assert before_state.get('paired') is True
 protected_state_keys=('paired','pairing_phase','installation_id','local_installation_id','agent_id','print_agent_id','pairing_id','last_pairing_id','local_base_url','pairing_lifecycle','paired_at_utc','print_data_root') if (r26 or r27print or f10) else ('paired','pairing_phase','installation_id','local_installation_id','agent_id','print_agent_id','pairing_id','paired_at_utc')
 old_pairing_fields={k:before_state[k] for k in protected_state_keys if k in before_state}
printconfig=print_data/'config.json';printsecret=print_data/'secret.dat';queue=print_data/'queue.db'
assert printconfig.is_file() and printsecret.is_file() and queue.is_file()
preserved[str(printconfig)]=sha(printconfig);preserved[str(printsecret)]=sha(printsecret)
import sqlite3
if r28queue:
 # Reuse the C54 real Local-domain queue helper on the already-paired
 # predecessor. No schema migration, plaintext credential export or spooler call.
 import base64,datetime
 assert r27print and os.environ.get('RUNNER_ENVIRONMENT')=='github-hosted'
 assert ps("@(Get-CimInstance Win32_Printer | Where-Object Name -eq 'C54-DISPOSABLE-NO-SPOOL').Count")=='0'
 assert query('SELECT COUNT(*) FROM sokna_ci_integrated_windows.print_attempts')=='0'
 def dpapi(mode,value):
  command="$ErrorActionPreference='Stop'; Add-Type -AssemblyName System.Security; $v=[Console]::In.ReadToEnd().Trim(); $e=[Text.Encoding]::UTF8.GetBytes('Sokna.PrintAgent.v6.DPAPI'); "
  if mode=='protect':command+="[Convert]::ToBase64String([Security.Cryptography.ProtectedData]::Protect([Text.Encoding]::UTF8.GetBytes($v),$e,[Security.Cryptography.DataProtectionScope]::LocalMachine))"
  elif mode=='unprotect':command+="[Text.Encoding]::UTF8.GetString([Security.Cryptography.ProtectedData]::Unprotect([Convert]::FromBase64String($v),$e,[Security.Cryptography.DataProtectionScope]::LocalMachine))"
  else:raise RuntimeError('R28_QUEUE_DPAPI_MODE')
  native_ps_exe=Path(os.environ['SystemRoot'])/'System32/WindowsPowerShell/v1.0/powershell.exe'
  assert native_ps_exe.is_file(),'R28_QUEUE_NATIVE_POWERSHELL_UNAVAILABLE'
  native_env=dict(os.environ);native_env.pop('PSModulePath',None)
  result_dp=subprocess.run([str(native_ps_exe),'-NoProfile','-NonInteractive','-Command',command],input=value,text=True,capture_output=True,env=native_env,timeout=60)
  assert result_dp.returncode==0,'R28_QUEUE_DPAPI_FAILED'
  return result_dp.stdout.strip()
 assert ps("(Get-Service SoknaPrintWorker).Status.ToString()")=='Running'
 stop_service_settled('SoknaPrintWorker')
 try:
  with sqlite3.connect(queue) as conn:
   assert conn.execute('SELECT COUNT(*) FROM local_jobs').fetchone()[0]==0
   fields={x[1] for x in conn.execute('PRAGMA table_info(local_jobs)')}
   base_fields=('attempt_id','server_job_id','attempt_no','destination_key','queue_name','paper_width_mm','printable_width_mm','copies','layout_mode','payload_json','content_sha256','local_receipt_id','protected_lease_token','lease_expires_at','state','created_at','updated_at')
   assert set(base_fields)<=fields,'R28_PREDECESSOR_QUEUE_SCHEMA_UNSUPPORTED'
   scope=None
   if 'server_scope' in fields:
    scope=conn.execute("SELECT value FROM agent_meta WHERE key='server_scope_binding_v1'").fetchone()
    if not scope:
     candidates=[r[0] for r in conn.execute('SELECT value FROM agent_meta') if isinstance(r[0],str) and (r[0].startswith('url:') or r[0].startswith('instance:'))]
     assert len(set(candidates))==1,'R28_PREDECESSOR_SCOPE_UNPROVEN'
     scope=(candidates[0],)
   token=dpapi('unprotect',base64.b64encode(printsecret.read_bytes()).decode())
   jobs=local_call('seed-queue',token,Path.cwd()/'packaging/windows/qa/c54-fresh-restore.php')
   del token
   assert len(jobs)==2
   now=datetime.datetime.now(datetime.timezone.utc).isoformat()
   cols=base_fields+(('server_scope',) if scope is not None else ())
   sql='INSERT INTO local_jobs('+','.join(cols)+') VALUES('+','.join('?' for _ in cols)+')'
   for item in jobs:
    job=item['job'];attempt=item['attempt'];dest=item['destination']
    assert dest['windows_queue_name']=='C54-DISPOSABLE-NO-SPOOL' and hashlib.sha256(job['payload_json'].encode()).hexdigest()==job['content_sha256']
    vals=(attempt['id'],job['id'],attempt['attempt_no'],dest['destination_key'],dest['windows_queue_name'],dest['paper_width_mm'],dest['printable_width_mm'],dest['copies'],dest['layout_mode'],job['payload_json'],job['content_sha256'],item['receipt'],dpapi('protect',attempt['lease_token']),attempt['lease_expires_at'],item['local_state'],now,now)
    conn.execute(sql,vals+((scope[0],) if scope is not None else ()))
   del jobs,item,job,attempt,dest,vals
   conn.commit()
   conn.execute('PRAGMA wal_checkpoint(TRUNCATE)')
   assert {x[0] for x in conn.execute('SELECT state FROM local_jobs')}=={'Reserved','Unknown'}
   seeded_content=conn.execute('SELECT attempt_id,server_job_id,local_receipt_id,content_sha256 FROM local_jobs ORDER BY attempt_id').fetchall()
  assert query("SELECT GROUP_CONCAT(state ORDER BY state) FROM sokna_ci_integrated_windows.print_attempts")=='reserved,unknown'
 finally:
  ps("$ErrorActionPreference='Stop'; Start-Service SoknaPrintWorker; (Get-Service SoknaPrintWorker).WaitForStatus('Running',[TimeSpan]::FromSeconds(60))")
 assert len(seeded_content)==2
 print('R28_REAL_NONEMPTY_PREDECESSOR_QUEUE_READY',flush=True)
 def verify_nonempty_queue():
  with sqlite3.connect(queue) as c:
   assert c.execute('PRAGMA quick_check').fetchone()==('ok',)
   actual=c.execute('SELECT attempt_id,server_job_id,local_receipt_id,content_sha256 FROM local_jobs ORDER BY attempt_id').fetchall()
   assert actual==seeded_content,'R28_REAL_QUEUE_CONTENT_OR_IDENTITY_DRIFT'
  assert query('SELECT COUNT(*) FROM sokna_ci_integrated_windows.print_attempts')=='2','R28_DUPLICATE_OR_MISSING_SERVER_ATTEMPT'
 verify_nonempty_queue()
with sqlite3.connect(queue) as conn:
 assert conn.execute('PRAGMA quick_check').fetchone()==('ok',)
 before_queue_count=conn.execute('SELECT COUNT(*) FROM local_jobs').fetchone()[0]
 before_queue_keys=conn.execute('SELECT attempt_id,local_receipt_id FROM local_jobs ORDER BY attempt_id').fetchall()
conn.close()
if r28queue:assert before_queue_count==2
old_identity=json.loads(identity.read_text(encoding='utf-8-sig')) if identity.exists() else None
runtime=binary('SoknaRuntime');printing=binary('SoknaPrintWorker')
if f10_push:
 import winreg
 def f10_print_scm():
  with winreg.OpenKey(winreg.HKEY_LOCAL_MACHINE,r'SYSTEM\\CurrentControlSet\\Services\\SoknaPrintWorker') as key:
   values={}
   for field in ('ImagePath','Start','ObjectName','DelayedAutoStart'):
    try:values[field]=winreg.QueryValueEx(key,field)
    except FileNotFoundError:values[field]=None
   return values
 print_scm_before=f10_print_scm()
 print_pid_before=ps("(Get-CimInstance Win32_Service -Filter \"Name='SoknaPrintWorker'\").ProcessId")
 assert int(print_pid_before)>0
kept={str(p):sha(p) for p in ((recovery,printing,sup,sup.with_name('SoknaMaintenanceUpdateEngine.exe')) if source1136 else (recovery,) if f10_push else (runtime,recovery))}
runtime_pid_before=ps("(Get-CimInstance Win32_Service -Filter \"Name='SoknaRuntime'\").ProcessId")
assert int(runtime_pid_before)>0
rollback_only=os.environ.get('SOKNA_C83_ROLLBACK_ONLY')=='YES'
lock_handle=None
if rollback_only:
 import ctypes,ctypes.wintypes as wt
 print_root=printing.parent.parent
 original_print_tree={str(x.relative_to(print_root)):sha(x) for x in print_root.rglob('*') if x.is_file()}
 startup_before=ps("Get-ItemProperty 'HKLM:\\SYSTEM\\CurrentControlSet\\Services\\SoknaPrintWorker' | Select-Object Start,DelayedAutoStart,ImagePath | ConvertTo-Json -Compress")
 locked=printing.parent/'e_sqlite3.dll'
 assert locked.is_file() and len(original_print_tree)>=8
 k=ctypes.WinDLL('kernel32',use_last_error=True)
 k.CreateFileW.argtypes=[wt.LPCWSTR,wt.DWORD,wt.DWORD,ctypes.c_void_p,wt.DWORD,wt.DWORD,wt.HANDLE]
 k.CreateFileW.restype=wt.HANDLE;k.CloseHandle.argtypes=[wt.HANDLE];k.CloseHandle.restype=wt.BOOL
 # Read-sharing permits the original snapshot, but denies the updater's
 # exclusive read/write preflight. Only the disposable installed fixture.
 lock_handle=k.CreateFileW(str(locked),0x80000000,1,None,3,0x80,None)
 assert lock_handle not in (None,ctypes.c_void_p(-1).value),'C83_INJECTED_LOCK_NOT_ACQUIRED'
before=set(logs.glob('*/install-result.json'))
if r27print:
 import psutil,winreg,shutil
 assert os.environ.get('RUNNER_ENVIRONMENT')=='github-hosted'
 print_root=printing.parent.parent
 original_print_tree={str(x.relative_to(print_root)):sha(x) for x in print_root.rglob('*') if x.is_file()}
 original_marker=state_path.read_bytes()
 old_intents=set(logs.glob('ins-*/wrapper-intent.json'))
 def print_scm():
  with winreg.OpenKey(winreg.HKEY_LOCAL_MACHINE,r'SYSTEM\CurrentControlSet\Services\SoknaPrintWorker') as key:
   values={}
   for field in ('ImagePath','Start','ObjectName','DelayedAutoStart'):
    try:values[field]=winreg.QueryValueEx(key,field)
    except FileNotFoundError:values[field]=None
   return values
 old_print_scm=print_scm()
 if r30maintenance:
  old_maint_root=installroot/'Maintenance'/'App'
  old_maint_tree={x.relative_to(old_maint_root).as_posix():sha(x) for x in old_maint_root.rglob('*') if x.is_file()}
  def maint_scm():
   with winreg.OpenKey(winreg.HKEY_LOCAL_MACHINE,r'SYSTEM\CurrentControlSet\Services\SoknaMaintenanceSupervisor') as key:
    result={}
    for field in ('ImagePath','Start','ObjectName','DelayedAutoStart'):
     try:result[field]=winreg.QueryValueEx(key,field)
     except FileNotFoundError:result[field]=None
    return result
  old_maint_scm=maint_scm()
 assert psutil.win_service_get('SoknaPrintWorker').status()=='running'
proc=subprocess.Popen([str(shell1130)])
wizard=desktop.window(title_re=r'^سکنا \| .*'+re.escape(target_version)+r'.*$',class_name='TWizardForm')
wizard.wait('exists visible enabled',timeout=90)
for i in range(12):
 if dash.exists(timeout=1):break
 if not wizard.exists(timeout=1):break
 w=wizard.wrapper_object()
 buttons=[b for b in w.descendants() if b.class_name()=='TNewButton' and b.is_visible() and b.is_enabled()]
 actions=[b for b in buttons if b.window_text().replace('&','').strip() in ('Next >','Next','Install','Finish')]
 assert len(actions)==1,'1130_INNO_ACTION_NOT_UNIQUE'
 btn=actions[0];caption=btn.window_text().replace('&','').strip()
 btn.click()
 if caption=='Finish':break
 if caption=='Install':wizard.child_window(title_re=r'^&?Finish',class_name='TNewButton').wait('exists visible enabled',timeout=180)
 else:time.sleep(1)
dash.wait('exists ready',timeout=180)
deadline=time.monotonic()+60
ready=False
while time.monotonic()<deadline:
 w=dash.wrapper_object()
 labels=[c.window_text() for c in w.descendants() if c.is_visible()]
 blocked='ادامه نصب ایمن نیست' in labels
 ready='برنامه تغییرات آماده است' in labels
 modal=any(x.handle!=w.handle and x.is_visible() and x.process_id()==w.process_id() for x in desktop.windows())
 if blocked or ready or modal:break
 time.sleep(.5)
print('EXISTING_PLAN',blocked,ready,modal,flush=True)
if origin1127 and (blocked or not ready or modal):
 row=dict(status=('DIRECT_1127_BLOCKED_NO_MUTATION' if blocked else 'DIRECT_1127_UNCLASSIFIED_NO_MUTATION'),source_shell_sha256=sha(shell),source_component_versions=source_fixture_versions,source_component_hashes=source_component_hashes,target_version=target_version,target_shell_sha256=sha(shell1130),dashboard_ready=ready,dashboard_blocked=blocked,unexpected_modal=modal,dashboard_labels=labels[:100],mutation_started=False,production_authorized=False)
 (evidence/'f09-direct-1127-preflight.json').write_text(json.dumps(row,indent=2),encoding='utf-8')
 print('DIRECT_1127_PREFLIGHT_RESULT',json.dumps(row,ensure_ascii=True),flush=True)
 if f10:raise RuntimeError('F10_TARGET_PREFLIGHT_NOT_READY')
 sys.exit(0)
assert ready and not blocked and not modal,'1130_EXISTING_PLAN_NOT_READY'
button=dash.child_window(title='اجرای به‌روزرسانی')
button.wait('exists visible enabled',timeout=90)
button.wrapper_object().post_message(0x00F5)
plan=desktop.window(title='برنامه نصب و به‌روزرسانی')
plan.wait('exists ready',timeout=60)
proceed=plan.child_window(title='اجرای برنامه')
proceed.wait('exists visible enabled',timeout=30)
if f10:target_health_start_ns=time.time_ns()
proceed.wrapper_object().post_message(0x00F5)
if r27print:
 host=installroot/'SoknaSetupHost.exe';exe=installroot/'SoknaSetupUi.exe'
 old_ui=psutil.Process(int(dash.wrapper_object().process_id()))
 assert Path(old_ui.exe()).resolve()==exe.resolve()
 workers=[];txdir=None;cut=False;core=None
 deadline=time.monotonic()+120
 while time.monotonic()<deadline:
  new=set(logs.glob('ins-*/wrapper-intent.json'))-old_intents
  if len(new)==1:
   txdir=new.pop().parent
   rows=[]
   for line in read_text_retry(txdir/'system-events.jsonl').splitlines():
    try:rows.append(json.loads(line))
    except ValueError:pass
   starts=[e for e in rows if e.get('event_name')=='setup_host_started']
   if len(starts)==1:
    h=psutil.Process(int(starts[0]['data']['process_id']))
    assert Path(h.exe()).resolve()==host.resolve()
    for w in h.children():
     try:
      cmd=w.cmdline()
      if not any(Path(x).name.casefold()=='setup-windows-components-v4.ps1' for x in cmd) or str(txdir/'update-plan.json') not in cmd:continue
      assert Path(w.exe()).name.casefold()=='powershell.exe'
      for c in w.children():
       argv=c.cmdline()
       if any(Path(x).name.casefold()=='setup-windows-components-core-v5.ps1' for x in argv) and str(txdir/'update-plan.json') in argv:
        assert Path(c.exe()).name.casefold()=='powershell.exe'
        core=c;workers=[h,w,c];break
     except (psutil.NoSuchProcess,psutil.AccessDenied):pass
     if core is not None:break
  if core is not None:break
  time.sleep(.015)
 assert core is not None and txdir is not None,'R27_PRINT_CUT_PROCESS_IDENTITY'
 planned=json.loads((txdir/'update-plan.json').read_text(encoding='utf-8-sig'))
 assert {r['component_id']:r['action'] for r in planned['components']}=={'runtime':'KEEP','print-agent':'UPDATE','maintenance':'UPDATE','maintenance-update-engine':'UPDATE','maintenance-recovery-console':'KEEP'}
 intent=txdir/'retained-print-cut-intent.json';late=txdir/'print-registration-intent.json'
 deadline=time.monotonic()+120
 if r29forward:
  # Qualify forward recovery on the exact 1.1.27 -> 1.1.36 paired upgrade package.
  # No artificial delay or edited product. Suspend the actual Core after
  # Print completion and before any later maintenance component action.
  # A preflight maintenance snapshot may already exist; it is not activation.
  while time.monotonic()<deadline:
   assert core.is_running(),'R29_CORE_EXITED_BEFORE_PRINT_COMPLETION'
   events=[]
   for line in read_text_retry(txdir/'system-events.jsonl').splitlines():
    try:events.append(json.loads(line))
    except ValueError:pass
   maintenance_started=any(e.get('event_name')=='component_action_started' and e.get('component') in ('maintenance','maintenance-update-engine') for e in events)
   assert not maintenance_started,'R29_MAINTENANCE_ACTION_STARTED_BEFORE_PRINT_CUT'
   if any(e.get('event_name')=='component_action_completed' and e.get('component')=='print-agent' and e.get('result')=='completed' for e in events):
    core.suspend()
    break
   time.sleep(.002)
  else:raise RuntimeError('R29_PRINT_COMPLETION_NOT_OBSERVED')
  try:
   workers[1].suspend();workers[0].suspend()
   assert intent.exists() and late.exists() and not (txdir/'state-commit-intent.json').exists()
   assert state_path.read_bytes()==original_marker and (txdir/'rollback/windows-services-state.before.json').read_bytes()==original_marker
   assert list((txdir/'rollback').glob('*.snapshot.json'))==[txdir/'rollback/print-agent.snapshot.json']
   assert print_scm()==old_print_scm and psutil.win_service_get('SoknaPrintWorker').status()=='running'
   assert sha(printing)=='22b35ade1053dc5b3b9e9a8cf10c0897c4f5b6ffb536d6a160f6ba1cc7370995'
   assert not list(print_root.rglob('*.__sokna-'+txdir.name))
   print_pid_after_activation=ps("(Get-CimInstance Win32_Service -Filter \"Name='SoknaPrintWorker'\").ProcessId")
   assert int(print_pid_after_activation)>0
   print('R29_ACTUAL_PRINT_COMPLETED_CUT',flush=True)
   for p in workers:p.kill()
   for p in workers:p.wait(timeout=20)
   cut=True
  finally:
   if not cut:
    for p in reversed(workers):
     try:
      if p.is_running():p.resume()
     except psutil.NoSuchProcess:pass
  assert cut
  old_ui.kill();old_ui.wait(timeout=20)
  time.sleep(2)
  assert not (txdir/'install-result.json').exists()
  activated_print_tree={str(x.relative_to(print_root)):sha(x) for x in print_root.rglob('*') if x.is_file()}
  saved={p:p.read_bytes() for p in (txdir/'update-plan.json',intent,late,txdir/'core-intent.json',txdir/'wrapper-intent.json',txdir/'system-events.jsonl',txdir/'rollback/print-agent.snapshot.json')}
 elif r30maintenance and r30mode=='error':
  # Real caught failure on this disposable machine: add an unexpected file
  # to the actual Maintenance stage after Print activation, then resume Core.
  copy_path=txdir/'maintenance-copy-intent.json'
  activation_path=txdir/'maintenance-registration-intent.json'
  stage=None
  while time.monotonic()<deadline:
   assert core.is_running() and not activation_path.exists(),'R31_CAUGHT_ERROR_BOUNDARY_MISSED'
   if copy_path.exists():
    copy_info=json.loads(copy_path.read_text(encoding='utf-8-sig'))
    stage=Path(copy_info['stage'])
    assert stage.parent.resolve()==(installroot/'Maintenance').resolve()
    try:copied=any(x.is_file() and x.stat().st_size>0 for x in stage.rglob('*'))
    except FileNotFoundError:copied=False
    if copied:core.suspend();break
   time.sleep(.002)
  else:raise RuntimeError('R31_ACTUAL_STAGE_NOT_OBSERVED')
  try:
   assert late.exists() and not activation_path.exists() and stage.is_dir()
   assert state_path.read_bytes()==original_marker
   assert psutil.win_service_get('SoknaPrintWorker').status()=='running'
   print_pid_after_activation=ps("(Get-CimInstance Win32_Service -Filter \"Name='SoknaPrintWorker'\").ProcessId")
   activated_print_tree={str(x.relative_to(print_root)):sha(x) for x in print_root.rglob('*') if x.is_file()}
   foreign=stage/'qa-unrelated-file.bin'
   with foreign.open('xb') as f:f.write(b'disposable R31 unexpected maintenance stage content')
   print('R31_ACTUAL_MAINTENANCE_CAUGHT_ERROR_INJECTED',flush=True)
  finally:
   if core.is_running():core.resume()
  workers[0].wait(timeout=180)
  result_row=json.loads((txdir/'install-result.json').read_text(encoding='utf-8-sig'))
  assert result_row['status']=='failed' and result_row['rollback_complete'] is False
  events=[json.loads(line) for line in (txdir/'system-events.jsonl').read_text(encoding='utf-8-sig').splitlines() if line.strip()]
  assert any(e.get('event_name')=='rollback_deferred_after_activation' and e.get('result')=='blocked' for e in events)
  assert not any(e.get('event_name') in ('rollback_started','rollback_step','install_state_rollback') for e in events)
  assert not activation_path.exists() and not (txdir/'state-commit-intent.json').exists()
  assert (stage/'qa-unrelated-file.bin').read_bytes()==b'disposable R31 unexpected maintenance stage content'
  assert {x.relative_to(old_maint_root).as_posix():sha(x) for x in old_maint_root.rglob('*') if x.is_file()}==old_maint_tree
  assert state_path.read_bytes()==original_marker
  assert sha(printing)=='22b35ade1053dc5b3b9e9a8cf10c0897c4f5b6ffb536d6a160f6ba1cc7370995'
  assert {str(x.relative_to(print_root)):sha(x) for x in print_root.rglob('*') if x.is_file()}==activated_print_tree
  assert print_scm()==old_print_scm and ps("(Get-CimInstance Win32_Service -Filter \"Name='SoknaPrintWorker'\").ProcessId")==print_pid_after_activation
  assert ps("(Get-CimInstance Win32_Service -Filter \"Name='SoknaRuntime'\").ProcessId")==runtime_pid_before
  assert all(sha(Path(x))==h for x,h in preserved.items()) and local_call('status')==paired_before
  verify_nonempty_queue()
  assert query('SELECT value FROM sokna_ci_integrated_windows.qa_preserve_marker')=='13017'
  probe=evidence.parent/'r31-activation-error-probe';probe.mkdir();shutil.copy2(host,probe/host.name)
  observed=subprocess.run([str(probe/host.name),'--inspect-installation',str(installroot),'admit'],capture_output=True,timeout=120)
  admission=json.loads((probe/'sokna-admission.json').read_text(encoding='utf-8-sig'))
  assert observed.returncode==64 and admission['code']=='INSTALL_INTERRUPTED_TRANSACTION'
  for cmd in ('--rollback-interrupted-initial-install','--reconcile-install-commit'):
   assert subprocess.run([str(host),cmd,str(installroot)],capture_output=True,timeout=120).returncode!=0
  assert (stage/'qa-unrelated-file.bin').exists()
  assert state_path.read_bytes()==original_marker
  (evidence/'r31-activated-prefix-caught-error.json').write_text(json.dumps(dict(status='PASS_R31_ACTIVATED_PREFIX_CAUGHT_ERROR_REFUSED_DOWNGRADE',actual_caught_error=True,original_state_preserved=True,print_target_and_pid_preserved=True,runtime_pid_preserved=True,nonempty_queue_preserved=True,foreign_file_preserved=True,normal_install_blocked=True,production_authorized=False),indent=2))
  print('PASS_R31_ACTIVATED_PREFIX_CAUGHT_ERROR_REFUSED_DOWNGRADE',flush=True)
  if old_ui.is_running():old_ui.kill();old_ui.wait(timeout=20)
  sys.exit(0)
 elif r30maintenance:
  maintenance_intent=txdir/'maintenance-copy-intent.json'
  maintenance_activation=txdir/'maintenance-registration-intent.json'
  maintenance_root=installroot/'Maintenance'
  stage=None
  while time.monotonic()<deadline:
   assert core.is_running(),'R30_MAINTENANCE_CORE_EXITED_EARLY'
   if not maintenance_intent.exists():time.sleep(.002);continue
   copy_row=json.loads(maintenance_intent.read_text(encoding='utf-8-sig'))
   stage=Path(copy_row['stage'])
   assert stage.parent.resolve()==maintenance_root.resolve(),'R30_MAINTENANCE_STAGE_ESCAPE'
   if r30mode=='rollback':
    if maintenance_activation.exists():raise RuntimeError('R30_ROLLBACK_CUT_MISSED_ACTIVATION')
    try:
     copied=any(p.is_file() and p.stat().st_size>0 for p in stage.rglob('*'))
    except FileNotFoundError:copied=False
    if copied:core.suspend();break
    time.sleep(.002);continue
   if maintenance_activation.exists():
    try:
     service=psutil.win_service_get('SoknaMaintenanceSupervisor')
     service_pid=service.pid()
     if service.status()=='running' and service_pid>0:
      core.suspend();break
    except psutil.Error:pass
   time.sleep(.002)
  else:raise RuntimeError('R30_MAINTENANCE_CUT_NOT_OBSERVED')
  try:
   workers[1].suspend();workers[0].suspend()
   assert intent.exists() and late.exists() and maintenance_intent.exists() and not (txdir/'state-commit-intent.json').exists()
   assert state_path.read_bytes()==original_marker and (txdir/'rollback/windows-services-state.before.json').read_bytes()==original_marker
   assert set((txdir/'rollback').glob('*.snapshot.json'))=={txdir/'rollback/print-agent.snapshot.json',txdir/'rollback/maintenance.snapshot.json'}
   assert print_scm()==old_print_scm and psutil.win_service_get('SoknaPrintWorker').status()=='running'
   print_pid_after_activation=ps("(Get-CimInstance Win32_Service -Filter \"Name='SoknaPrintWorker'\").ProcessId")
   assert int(print_pid_after_activation)>0
   if r30mode=='rollback':
    assert not maintenance_activation.exists()
    assert psutil.win_service_get('SoknaMaintenanceSupervisor').status()=='stopped'
    assert stage.exists() and maint_scm()['Start']==(4,winreg.REG_DWORD)
    if stage.exists():
     stage_files=[x for x in stage.rglob('*') if x.is_file()]
     assert stage_files,'R30_EMPTY_MAINTENANCE_STAGE'
     sample=stage_files[0];rel=sample.relative_to(stage).as_posix()
     source=installroot/'_payload/maintenance/app'/rel
     assert source.is_file() and sample.stat().st_size<=source.stat().st_size
   else:
    assert maintenance_activation.exists() and not stage.exists()
    assert psutil.win_service_get('SoknaMaintenanceSupervisor').status()=='running'
    maintenance_pid_after_activation=ps("(Get-CimInstance Win32_Service -Filter \"Name='SoknaMaintenanceSupervisor'\").ProcessId")
    assert int(maintenance_pid_after_activation)>0
   print('R30_MAINTENANCE_'+r30mode.upper()+'_CUT',flush=True)
   for p in workers:p.kill()
   for p in workers:p.wait(timeout=20)
   cut=True
  finally:
   if not cut:
    for p in reversed(workers):
     try:
      if p.is_running():p.resume()
     except psutil.NoSuchProcess:pass
  assert cut
  old_ui.kill();old_ui.wait(timeout=20);time.sleep(2)
  assert late.exists() and not (txdir/'install-result.json').exists()
  if r30mode=='rollback' and stage.exists():
   for staged in [x for x in stage.rglob('*') if x.is_file()]:
    rel=staged.relative_to(stage).as_posix();source=installroot/'_payload/maintenance/app'/rel
    assert source.is_file() and staged.stat().st_size<=source.stat().st_size
    with source.open('rb') as f:assert f.read(staged.stat().st_size)==staged.read_bytes()
  activated_print_tree={str(x.relative_to(print_root)):sha(x) for x in print_root.rglob('*') if x.is_file()}
  saved_paths=[txdir/'update-plan.json',intent,late,txdir/'core-intent.json',txdir/'wrapper-intent.json',
   txdir/'rollback/print-agent.snapshot.json',txdir/'rollback/maintenance.snapshot.json',maintenance_intent]
  if maintenance_activation.exists():saved_paths.append(maintenance_activation)
  saved={p:p.read_bytes() for p in saved_paths}
  saved_events=(txdir/'system-events.jsonl').read_bytes()
 else:
  stage=None
  while time.monotonic()<deadline:
   assert core.is_running() and not late.exists(),'R27_PRINT_CUT_BOUNDARY_MISSED'
   for p in print_root.rglob('*.__sokna-'+txdir.name):
    try:
     if p.is_file() and p.stat().st_size>0:stage=p;break
    except FileNotFoundError:pass
   if stage is not None:
    core.suspend()
    break
   time.sleep(.002)
  else:raise RuntimeError('R27_PRINT_CUT_STAGE_NOT_OBSERVED')
  try:
   workers[1].suspend();workers[0].suspend()
   assert intent.exists() and stage.exists() and not late.exists() and not (txdir/'state-commit-intent.json').exists()
   assert state_path.read_bytes()==original_marker and (txdir/'rollback/windows-services-state.before.json').read_bytes()==original_marker
   assert print_scm()['Start']==(4,winreg.REG_DWORD) and print_scm()['ImagePath']==old_print_scm['ImagePath']
   assert psutil.win_service_get('SoknaPrintWorker').status()=='stopped'
   assert list((txdir/'rollback').glob('*.snapshot.json'))==[txdir/'rollback/print-agent.snapshot.json']
   size=stage.stat().st_size
   assert size>0
   rel=stage.relative_to(print_root).as_posix().rsplit('.__sokna-',1)[0]
   source=installroot/'_payload/print-worker'/rel
   print('R27_ACTUAL_PRINT_STAGE_CUT',size,flush=True)
   for p in workers:p.kill()
   for p in workers:p.wait(timeout=20)
   cut=True
  finally:
   if not cut:
    for p in reversed(workers):
     try:
      if p.is_running():p.resume()
     except psutil.NoSuchProcess:pass
  assert cut
  old_ui.kill();old_ui.wait(timeout=20)
  time.sleep(2)
  assert not late.exists() and not (txdir/'install-result.json').exists()
  with source.open('rb') as f:assert f.read(stage.stat().st_size)==stage.read_bytes()
  saved={p:p.read_bytes() for p in (txdir/'update-plan.json',intent,txdir/'core-intent.json',txdir/'wrapper-intent.json',txdir/'rollback/print-agent.snapshot.json')}
 prior_cut_tx=txdir.name;prior_cut_corr=planned['correlation_id']
 source_plan=Path(os.environ['LOCALAPPDATA'])/'SOKNA/Installer/logs'/prior_cut_tx/'update-plan.json'
 assert source_plan.is_file() and source_plan.read_bytes()==saved[txdir/'update-plan.json'],'R28_OLD_SOURCE_PLAN_NOT_BOUND'
 source_plan_bytes=source_plan.read_bytes()
 probe=evidence.parent/'r27-print-cut-probe';probe.mkdir();shutil.copy2(host,probe/host.name)
 def inspect_print(expected):
  p=subprocess.run([str(probe/host.name),'--inspect-installation',str(installroot),'admit'],capture_output=True,timeout=120)
  r=json.loads((probe/'sokna-admission.json').read_text(encoding='utf-8-sig'))
  # Record only structured proof codes; paths and raw diagnostic text stay local.
  diagnostics=[x for x in r.get('evidence',[]) if isinstance(x,str) and re.fullmatch(r'INSTALL_[A-Z_]+(?:[0-9]+|[A-Za-z]+Exception)?',x)]
  print('R27_PRINT_CUT_ADMISSION',r['code'],json.dumps(diagnostics),flush=True)
  if r30maintenance:
   rows_path=evidence/f'r30-{r30mode}-admission-observations.json'
   rows=json.loads(rows_path.read_text()) if rows_path.exists() else []
   rows.append(dict(expected=expected,observed=r['code'],exit_code=p.returncode,diagnostics=diagnostics))
   rows_path.write_text(json.dumps(rows,indent=2))
  assert r['code']==expected and p.returncode==(0 if expected=='OK' else 64)
  return r
 def rollback_print():
  return subprocess.run([str(host),'--rollback-interrupted-initial-install',str(installroot)],capture_output=True,timeout=330).returncode
 def reconcile_print():
  return subprocess.run([str(host),'--reconcile-install-commit',str(installroot)],capture_output=True,timeout=120).returncode
 unknown=(installroot/'Maintenance'/'App'/'qa-unrelated-file.bin') if r30maintenance else print_root/'qa-unrelated-file.bin';assert not unknown.exists()
 unknown.write_bytes(b'R27 synthetic unrelated retained file')
 try:
  inspect_print('INSTALL_INTERRUPTED_TRANSACTION')
  assert rollback_print()!=0 and unknown.exists() and state_path.read_bytes()==original_marker
  if r29forward or r30maintenance:assert reconcile_print()!=0 and unknown.exists()
 finally:unknown.unlink()
 expected_cut_code = ('INSTALL_RETAINED_MAINTENANCE_FORWARD_AVAILABLE' if r30mode=='forward' else 'INSTALL_RETAINED_MAINTENANCE_ROLLBACK_AVAILABLE') if r30maintenance else ('INSTALL_RETAINED_PRINT_FORWARD_AVAILABLE' if r29forward else 'INSTALL_RETAINED_PRINT_ROLLBACK_AVAILABLE')
 inspect_print(expected_cut_code)
 if r29forward or (r30maintenance and r30mode=='forward'):assert rollback_print()!=0
 recovery_ui=subprocess.Popen([str(exe)])
 dash=desktop.window(title='سکنا | مدیریت سرویس‌های ویندوز',process=recovery_ui.pid);dash.wait('exists ready',timeout=120)
 caption='ادامه ارتقای نیمه‌تمام' if (r29forward or (r30maintenance and r30mode=='forward')) else ('بازگشت Maintenance نیمه‌تمام' if r30maintenance else 'بازگشت نصب نیمه‌تمام')
 b=dash.child_window(title=caption);b.wait('exists visible enabled',timeout=120);b.wrapper_object().post_message(0x00F5)
 c=desktop.window(title=caption,process=recovery_ui.pid);c.wait('exists ready',timeout=30)
 yes=c.child_window(control_id=6);yes.wait('exists enabled',timeout=30);yes.wrapper_object().post_message(0x00F5)
 deadline=time.monotonic()+300;ack=False
 while time.monotonic()<deadline:
  for win in desktop.windows(process=recovery_ui.pid):
   if not win.is_visible() or win.window_text()!=caption or win.class_name()!='#32770':continue
   children=win.descendants()
   expected_ack=('وضعیت Maintenance و Update Engine تأیید شد.' if r30maintenance and r30mode=='forward' else 'Maintenance قبلی بازگردانی شد؛ عامل چاپ و صف آن بدون تغییر باقی ماندند.' if r30maintenance else 'مرحله تکمیل‌شده عامل چاپ تأیید شد.' if r29forward else 'عامل چاپ قبلی و وضعیت سرویس بازگردانی شدند.')
   if not any(expected_ack in x.window_text() for x in children):continue
   buttons=[x for x in children if x.class_name()=='Button' and x.is_visible() and x.is_enabled()]
   if len(buttons)!=1:continue
   buttons[0].post_message(0x00F5);ack=True;break
  if ack:break
  time.sleep(.25)
 if not ack:
  observations=[]
  for d in txdir.glob('initial-rollback-diagnostic-*.json'):
   row=json.loads(d.read_text(encoding='utf-8-sig'))
   if row.get('format')=='sokna-windows-initial-cut-diagnostic-v1':
    code=row.get('code','')
    if re.fullmatch(r'[A-Z_]{1,90}',code):observations.append(dict(code=code))
  print('RECOVERY_FAILURE_DIAGNOSTICS',json.dumps(observations),flush=True)
  (evidence/'r31-recovery-diagnostics.json').write_text(json.dumps(dict(codes=observations,maintenance_receipt=(txdir/'maintenance-recovery-reconciled.json').is_file(),prefix_receipt=(txdir/'retained-prefix-reconciled.json').is_file()),indent=2))
 assert ack,'R27_PRINT_CUT_DASHBOARD_ROLLBACK'
 cut_receipt=txdir/('retained-prefix-reconciled.json' if (r29forward or (r30maintenance and r30mode=='forward')) else 'initial-rollback-reconciled.json')
 rr=json.loads(cut_receipt.read_text(encoding='utf-8-sig'))
 if r30maintenance:
  if r30mode=='forward':
   assert rr['retained_component']=='maintenance' and rr['maintenance_mode']=='forward' and rr['remaining_upgrade_required'] is True
   assert rr['original_host_exit_unknown'] is True and not (txdir/'initial-rollback-reconciled.json').exists()
   assert ps("(Get-CimInstance Win32_Service -Filter \"Name='SoknaMaintenanceSupervisor'\").ProcessId")==maintenance_pid_after_activation
  else:
   assert rr['retained_maintenance'] is True and rr['rollback_complete'] is True
   assert {x.relative_to(old_maint_root).as_posix():sha(x) for x in old_maint_root.rglob('*') if x.is_file()}==old_maint_tree
   assert maint_scm()==old_maint_scm and psutil.win_service_get('SoknaMaintenanceSupervisor').status()=='running'
 elif r29forward:
  assert rr['retained_component']=='print-agent' and rr['remaining_upgrade_required'] is True and rr['original_host_exit_unknown'] is True
  assert not (txdir/'initial-rollback-reconciled.json').exists() and not (txdir/'install-result.json').exists()
  assert sha(printing)=='22b35ade1053dc5b3b9e9a8cf10c0897c4f5b6ffb536d6a160f6ba1cc7370995'
  assert ps("(Get-CimInstance Win32_Service -Filter \"Name='SoknaPrintWorker'\").ProcessId")==print_pid_after_activation
 else:assert rr['retained_print'] is True and rr['rollback_complete'] is True
 assert inspect_print('OK')['paired'] is True
 assert {str(x.relative_to(print_root)):sha(x) for x in print_root.rglob('*') if x.is_file()}==(activated_print_tree if (r29forward or r30maintenance) else original_print_tree)
 assert state_path.read_bytes()==original_marker and print_scm()==old_print_scm and psutil.win_service_get('SoknaPrintWorker').status()=='running'
 if r30maintenance:
  assert ps("(Get-CimInstance Win32_Service -Filter \"Name='SoknaPrintWorker'\").ProcessId")==print_pid_after_activation
  assert (txdir/'system-events.jsonl').read_bytes().startswith(saved_events)
 assert all(sha(Path(x))==h for x,h in preserved.items()) and all(p.read_bytes()==v for p,v in saved.items())
 assert ps("(Get-CimInstance Win32_Service -Filter \"Name='SoknaRuntime'\").ProcessId")==runtime_pid_before
 with sqlite3.connect(queue) as conn:
  assert conn.execute('PRAGMA quick_check').fetchone()==('ok',)
  keys=conn.execute('SELECT attempt_id,local_receipt_id FROM local_jobs ORDER BY attempt_id').fetchall()
  assert all(row in keys for row in before_queue_keys)
 assert local_call('status')==paired_before
 if r28queue:verify_nonempty_queue()
 rb=cut_receipt.read_bytes();assert rollback_print()!=0 and cut_receipt.read_bytes()==rb
 if r30maintenance:
  assert reconcile_print()!=0 and cut_receipt.read_bytes()==rb
  print('R30_MAINTENANCE_'+r30mode.upper()+'_RECOVERY_VERIFIED',flush=True)
 elif r29forward:
  assert reconcile_print()!=0 and cut_receipt.read_bytes()==rb
  print('R29_FORWARD_PREFIX_VERIFIED',flush=True)
 else:
  (evidence/'r27-print-cut-receipt.json').write_text(json.dumps(dict(status='PASS_R27_ACTUAL_PRINT_CUT_BEFORE_RETRY',staged_bytes_at_cut=size,actual_local_public=True,unknown_file_refused=True,original_tree_state_scm_queue_preserved=True,runtime_pid_preserved=True,original_evidence_preserved=True,closed_rollback_refused=True,production_authorized=False),indent=2))
  print('PASS_R27_ACTUAL_PRINT_CUT_BEFORE_RETRY',flush=True)
 button=dash.child_window(title='ثبت اطلاعات نسخه' if (r30maintenance and r30mode=='forward') else 'اجرای به‌روزرسانی')
 button.wait('exists visible enabled',timeout=120);button.wrapper_object().post_message(0x00F5)
 plan_title='ثبت اطلاعات نسخه' if (r30maintenance and r30mode=='forward') else 'برنامه نصب و به‌روزرسانی'
 plan=desktop.window(title=plan_title,process=recovery_ui.pid);plan.wait('exists ready',timeout=60)
 proceed=plan.child_window(title='اجرای برنامه');proceed.wait('exists visible enabled',timeout=30);proceed.wrapper_object().post_message(0x00F5)
 result=desktop.window(title='نتیجه عملیات',process=recovery_ui.pid);failure=desktop.window(title='عملیات کامل نشد',process=recovery_ui.pid)
deadline=time.monotonic()+600
while time.monotonic()<deadline:
 if result.exists(timeout=1) and result.is_visible():break
 if failure.exists(timeout=1) and failure.is_visible():break
 time.sleep(1)
rows=set(logs.glob('*/install-result.json'))-before
if r27print:
 assert source_plan.read_bytes()==source_plan_bytes,'R28_OLD_SOURCE_PLAN_OVERWRITTEN'
 assert all(p.read_bytes()==v for p,v in saved.items()) and cut_receipt.read_bytes()==rb,'R28_OLD_PRIVILEGED_EVIDENCE_CHANGED'
 if not rows:
  print('R28_RETRY_RECEIPT_MISSING',json.dumps({'new_plans':len(set(logs.glob('ins-*/wrapper-intent.json'))-old_intents),'old_source_plan_intact':True}),flush=True)
assert rows,'1130_EXISTING_RECEIPT_MISSING'
latest=max(rows,key=lambda x:x.stat().st_mtime)
receipt=json.loads(latest.read_text(encoding='utf-8-sig'))
if isinstance(receipt.get('components'),list):
 actions={x['component_id']:x['action'] for x in receipt['components']}
else:
 # Early rollback/refusal receipts intentionally contain no completed components;
 # recover the planned actions from the immutable transaction plan instead.
 plan_for_actions=json.loads((latest.parent/'update-plan.json').read_text(encoding='utf-8-sig'))
 actions={x['component_id']:x['action'] for x in plan_for_actions['components']}
if lock_handle is not None:
 assert k.CloseHandle(lock_handle),'C83_INJECTED_LOCK_RELEASE_FAILED'
 lock_handle=None
print('EXISTING_ACTIONS',json.dumps(actions),receipt.get('status'),receipt.get('exit_code'),flush=True)
# Read the exact Host receipt before any assertion, export only structured allowlisted
# codes and stage identities, never messages, paths, credentials or raw event data.
def safe_tag(v):
 if v is None:return None
 return v if isinstance(v,str) and re.fullmatch(r'[A-Za-z0-9_ .:-]{1,100}',v) and not re.search(r'(?i)secret|token|password|credential|private',v) else 'REDACTED'
def safe_codes(v):
 if not isinstance(v,str):return []
 return sorted(set(re.findall(r'(?<![A-Z0-9_])[A-Z][A-Z0-9]*(?:_[A-Z0-9]+){1,12}(?![A-Z0-9_])',v)))[:30]
latest=max(rows,key=lambda x:x.stat().st_mtime)
if r27print:
 retry_plan=json.loads((latest.parent/'update-plan.json').read_text(encoding='utf-8-sig'))
 assert latest.parent.name!=prior_cut_tx and retry_plan['transaction_id']==latest.parent.name and retry_plan['correlation_id']!=prior_cut_corr,'R28_REUSED_TRANSACTION'
 print('R28_FRESH_TRANSACTION_AND_PRIOR_EVIDENCE_VERIFIED',flush=True)
safe_events=[]
for line in (latest.parent/'system-events.jsonl').read_text(encoding='utf-8-sig').splitlines():
 if not line.strip():continue
 e=json.loads(line);d=e.get('data') or {}
 tags={k:safe_tag(e.get(k)) for k in ('event_name','result','component','phase')}
 tags['codes']=safe_codes(str(d.get('code','')))+safe_codes(str(d.get('error_code','')))+safe_codes(str(d.get('error','')))+safe_codes(str(d.get('summary','')))+safe_codes(str(d.get('message','')))
 tags['receipt_verified']=d.get('receipt_verified') if e.get('event_name')=='powershell_lifecycle_completed' else None
 safe_events.append(tags)
event_codes=sorted({code for event in safe_events for code in event['codes']})
rollback_error_codes=sorted({code for event in safe_events if event['event_name']=='rollback_step' for code in event['codes']})
diag=dict(status=receipt.get('status'),exit_code=receipt.get('exit_code'),failed_component=safe_tag(receipt.get('failed_component')),failed_phase=safe_tag(receipt.get('failed_phase')),rollback_complete=receipt.get('rollback_complete'),summary_codes=safe_codes(receipt.get('summary')),event_codes=event_codes,rollback_error_codes=rollback_error_codes,actions=actions,events=safe_events,production_authorized=False)
(evidence/'paired-upgrade-safe-diagnostic.json').write_text(json.dumps(diag,indent=2))
print('PAIRED_UPGRADE_SAFE_DIAGNOSTIC',json.dumps(diag),flush=True)
if rollback_only:
 assert receipt['status']=='failed' and receipt['exit_code']==2 and receipt['rollback_complete'] is True and 'PRINT_AGENT_LOCK_OR_FILE_ACL' in diag['event_codes'],'C83_EXPECTED_LOCK_ROLLBACK_MISMATCH'
 event_names={e['event_name'] for e in safe_events if e['result']=='completed'}
 assert {'print_stop_restart_fenced','print_stop_startup_restored','print_rollback_original_registration_preserved','rollback_completed'}<=event_names,'C83_ROLLBACK_FENCE_PROOF_MISSING'
 assert any(e['event_name']=='powershell_lifecycle_completed' and e.get('receipt_verified') is True for e in safe_events),'C83_HOST_RECEIPT_NOT_VERIFIED'
 assert not any(e['event_name']=='powershell_lifecycle_result_unverified' for e in safe_events),'C83_HOST_REJECTED_LIFECYCLE_RECEIPT'
 assert ps("Get-ItemProperty 'HKLM:\\SYSTEM\\CurrentControlSet\\Services\\SoknaPrintWorker' | Select-Object Start,DelayedAutoStart,ImagePath | ConvertTo-Json -Compress")==startup_before,'C83_ORIGINAL_STARTUP_DRIFT'
 assert ps("(Get-CimInstance Win32_Service -Filter \"Name='SoknaRuntime'\").ProcessId")==runtime_pid_before,'C83_RUNTIME_RESTARTED'
 assert ps("(Get-Service SoknaPrintWorker).Status")=='Running','C83_PRINT_NOT_RESTORED'
 assert {str(x.relative_to(print_root)):sha(x) for x in print_root.rglob('*') if x.is_file()}==original_print_tree,'C83_PRINT_TREE_DRIFT'
 assert all(sha(Path(x))==h for x,h in preserved.items()),'C83_RETAINED_DATA_DRIFT'
 with sqlite3.connect(queue) as c:
  assert c.execute('PRAGMA quick_check').fetchone()==('ok',)
  keys=c.execute('SELECT attempt_id,local_receipt_id FROM local_jobs ORDER BY attempt_id').fetchall()
  assert all(row in keys for row in before_queue_keys)
 assert query('SELECT value FROM sokna_ci_integrated_windows.qa_preserve_marker')=='13017'
 assert local_call('status')==paired_before
 if f10:
  assert state_path.read_bytes()==f10_state_before,'F10_ROLLBACK_STATE_BYTES_DRIFT'
  assert read_print_root()==reg_before and not default_print.exists(),'F10_ROLLBACK_PRINT_ROOT_BINDING_DRIFT'
  assert sha(legacy_state)==legacy_hash,'F10_ROLLBACK_LEGACY_STATE_DRIFT'
  core_receipt=json.loads((latest.parent/'core-intent.json').read_text(encoding='utf-8-sig'))
  assert Path(core_receipt['print_data_root']).resolve()==print_data.resolve(),'F10_ROLLBACK_TRANSACTION_PRINT_ROOT_DRIFT'
  assert core_receipt['legacy_print_state_sha256']==legacy_hash,'F10_ROLLBACK_TRANSACTION_LEGACY_STATE_PROOF'
  print('PASS_F10_ROLLBACK_PRESERVES_SPLIT_ROOT_AND_LEGACY_STATE',flush=True)
 newer_heartbeat(heartbeat_before)
 assert public_query('SELECT COUNT(*) FROM sokna_c52_lab.installations')=='1'
 (evidence/'c83-print-lock-rollback.json').write_text(json.dumps(dict(status='PASS_C83_EXACT_PRINT_LOCK_ROLLBACK',target_shell_sha256=sha(shell1130),actual_exclusive_write_refusal=True,rollback_complete=True,original_startup_preserved=True,runtime_pid_preserved=True,original_print_tree_preserved=True,keys_config_media_preserved=True,queue_preserved=True,paired_identity_preserved=True,production_authorized=False),indent=2))
 print('PASS_C83_EXACT_PRINT_LOCK_ROLLBACK',flush=True)
 sys.exit(0)
assert receipt['status']=='completed' and receipt['exit_code']==0,'1133_EXISTING_LIFECYCLE_FAILED'
if patched:
 if not source1136 and not r29forward and not r30maintenance:assert any(e['event_name']=='print_stop_restart_fenced' and e['result']=='completed' and e['data'].get('startup_disabled') is True for e in [json.loads(l) for l in (latest.parent/'system-events.jsonl').read_text(encoding='utf-8-sig').splitlines() if l.strip()])
 if not f10_push:assert ps("(Get-CimInstance Win32_Service -Filter \"Name='SoknaRuntime'\").ProcessId")==runtime_pid_before,'RUNTIME_RESTARTED'
 assert ps("(Get-ItemProperty 'HKLM:\\SYSTEM\\CurrentControlSet\\Services\\SoknaPrintWorker').Start")=='2','PRINT_STARTUP_NOT_RESTORED'
assert actions.get('maintenance-recovery-console')=='KEEP','KEPT_RECOVERY_CHANGED'
if f10_push:
 assert actions.get('runtime')=='UPDATE' and sha(binary('SoknaRuntime'))=='f3fa647fac88249be3083f7c65582350e1e9cbaf2de980f7ae67f9467b91760b','RUNTIME_108_EXACT_UPGRADE'
 runtime_pid_after=ps("(Get-CimInstance Win32_Service -Filter \"Name='SoknaRuntime'\").ProcessId")
 assert int(runtime_pid_after)>0 and runtime_pid_after!=runtime_pid_before,'RUNTIME_108_RESTART_NOT_VERIFIED'
else:assert actions.get('runtime')=='KEEP','KEPT_RUNTIME_CHANGED'
assert actions.get('print-agent')==('KEEP' if (source1136 or r29forward or r30maintenance) else 'UPDATE') and sha(printing)=='22b35ade1053dc5b3b9e9a8cf10c0897c4f5b6ffb536d6a160f6ba1cc7370995','PRINT_6213_UPDATE'
expected_maintenance_action='KEEP' if source1136 or (r30maintenance and r30mode=='forward') else 'UPDATE'
assert actions.get('maintenance')==expected_maintenance_action and actions.get('maintenance-update-engine')==expected_maintenance_action,'PAIR_NOT_UPDATED'
assert all(sha(Path(p))==h for p,h in kept.items()),'KEPT_BINARY_DRIFT'
assert sha(sup)=='357d2dfd9b40c3925a8143d1f476f476efed56a658125788794b9e3713170001','SUPERVISOR_PIN'
assert sha(sup.with_name('SoknaMaintenanceUpdateEngine.exe'))=='e781be1e8d4cd5c1d3036f11bf6f2d14a30b291e1dcd678667c1eda63db64a04','ENGINE_PIN'
assert query('SELECT value FROM sokna_ci_integrated_windows.qa_preserve_marker')=='13017'
assert query('SELECT COUNT(*) FROM sokna_ci_integrated_windows.schema_migrations')=='97'
assert query('SELECT COUNT(*) FROM sokna_ci_integrated_windows.users')=='1'
if old_identity is not None:
 assert identity.exists(),'IDENTITY_LOST'
 now_identity=json.loads(identity.read_text(encoding='utf-8-sig'))
 assert now_identity.get('local')==old_identity.get('local'),'LOCAL_IDENTITY_DRIFT'
with session.open(origin+'/login.php',timeout=30) as resp:
 assert resp.status==200 and resp.headers['X-Sokna-Build']==exact_version
current=json.loads(ps("Get-CimInstance Win32_Service | Where-Object { $_.Name -in @('SoknaRuntime','SoknaPrintWorker','SoknaMaintenanceSupervisor') } | Select-Object Name,State,PathName | ConvertTo-Json -Compress"))
state={x['Name']:x['State'] for x in current}
assert state.get('SoknaMaintenanceSupervisor')=='Running' and state.get('SoknaPrintWorker')=='Running' and state.get('SoknaRuntime')=='Running'
assert all(sha(Path(p))==h for p,h in preserved.items()),'PAIRING_CONFIG_KEY_MEDIA_DRIFT'
with sqlite3.connect(queue) as conn:
 assert conn.execute('PRAGMA quick_check').fetchone()==('ok',)
 after_queue_keys=conn.execute('SELECT attempt_id,local_receipt_id FROM local_jobs ORDER BY attempt_id').fetchall()
 assert all(row in after_queue_keys for row in before_queue_keys),'QUEUE_ATTEMPT_IDENTITY_LOST'
assert local_call('status')==paired_before,'PAIRING_ASSOCIATION_DRIFT'
newer_heartbeat(heartbeat_before)
assert public_query('SELECT COUNT(*) FROM sokna_c52_lab.installations')=='1'
if f09:
 after_state=json.loads(state_path.read_text(encoding='utf-8-sig'))
 assert after_state['package_version']==target_version and after_state.get('paired') is True,'F09_STATE_COMMIT'
 assert all(after_state.get(k)==v for k,v in old_pairing_fields.items()),'F09_PAIRING_STATE_DRIFT'
 assert Path(after_state['install_root']).resolve()==installroot.resolve() and Path(after_state['data_root']).resolve()==data.resolve(),'F09_ROOTS_DRIFT'
 if r26 or r27print or f10:
  txdir=latest.parent
  prior=txdir/'rollback/windows-services-state.before.json';target=txdir/'rollback/windows-services-state.target.json'
  assert json.loads(prior.read_text(encoding='utf-8-sig'))==before_state
  assert target.read_bytes()==state_path.read_bytes()
  plan_sha=sha(txdir/'update-plan.json');commit=json.loads((txdir/'state-commit-intent.json').read_text(encoding='utf-8-sig'))
  core=json.loads((txdir/'core-intent.json').read_text(encoding='utf-8-sig'));wrapper=json.loads((txdir/'wrapper-intent.json').read_text(encoding='utf-8-sig'))
  assert commit['before_sha256']==sha(prior)==core['old_state_sha256'] and commit['target_sha256']==sha(target)
  assert wrapper['core_sha256']==composition['core_sha256'] and wrapper['plan_sha256']==core['plan_sha256']==plan_sha
  assert all(x['transaction_id']==txdir.name for x in (commit,core,wrapper))
  assert json.loads((txdir/'wrapper-core-exited.json').read_text(encoding='utf-8-sig'))['exit_code']==0
  if not (r30maintenance and r30mode=='forward'):
   assert json.loads((txdir/'legacy-retirement-completed.json').read_text(encoding='utf-8-sig'))['completed'] is True
  if r30maintenance:
   assert actions['print-agent']=='KEEP' and print_scm()==old_print_scm
   assert ps("(Get-CimInstance Win32_Service -Filter \"Name='SoknaPrintWorker'\").ProcessId")==print_pid_after_activation
   first_events=[json.loads(line) for line in (logs/prior_cut_tx/'system-events.jsonl').read_text(encoding='utf-8-sig').splitlines() if line.strip()]
   assert any(e['event_name']=='print_registration_preserved' and e['result']=='completed' for e in first_events)
   if r30mode=='forward':
    assert actions['maintenance']=='KEEP' and actions['maintenance-update-engine']=='KEEP'
    assert ps("(Get-CimInstance Win32_Service -Filter \"Name='SoknaMaintenanceSupervisor'\").ProcessId")==maintenance_pid_after_activation
   else:
    assert actions['maintenance']=='UPDATE' and actions['maintenance-update-engine']=='UPDATE'
   verify_nonempty_queue()
   assert all(p.read_bytes()==v for p,v in saved.items()) and cut_receipt.read_bytes()==rb
   (evidence/f'r30-maintenance-{r30mode}.json').write_text(json.dumps(dict(status='PASS_R30_MAINTENANCE_'+r30mode.upper(),actual_local_public=True,maintenance_recovery=True,print_pid_preserved=True,maintenance_pid_preserved=(r30mode=='forward'),nonempty_queue_preserved=True,prior_transaction_evidence_preserved=True,remaining_components_completed=True,actions=actions,production_authorized=False),indent=2))
   print('PASS_R30_MAINTENANCE_'+r30mode.upper(),flush=True)
  elif r29forward:
   assert actions['print-agent']=='KEEP' and not any(e['event_name'] in ('component_action_started','print_registration_preserved') and e['component']=='print-agent' for e in safe_events)
   assert ps("(Get-CimInstance Win32_Service -Filter \"Name='SoknaPrintWorker'\").ProcessId")==print_pid_after_activation
   assert print_scm()==old_print_scm
   verify_nonempty_queue()
   assert all(p.read_bytes()==v for p,v in saved.items()) and cut_receipt.read_bytes()==rb
   (evidence/'r29-print-forward-and-retry.json').write_text(json.dumps(dict(status='PASS_R29_ACTIVATED_PRINT_FORWARD_AND_RETRY',actual_local_public=True,print_target_retained=True,print_pid_preserved=True,nonempty_queue_preserved=True,prior_transaction_evidence_preserved=True,remaining_components_completed=True,actions=actions,production_authorized=False),indent=2))
   print('PASS_R29_ACTIVATED_PRINT_FORWARD_AND_RETRY',flush=True)
   if f10:
    assert Path(after_state['print_data_root']).resolve()==print_data.resolve(),'F10_R29_STATE_PRINT_ROOT'
    assert read_print_root()==reg_before and not default_print.exists(),'F10_R29_PRINT_BINDING_OR_DEFAULT_ROOT_DRIFT'
    assert sha(legacy_state)==legacy_hash and core['legacy_print_state_sha256']==legacy_hash,'F10_R29_LEGACY_STATE_DRIFT'
    assert all(Path(x['print_data_root']).resolve()==print_data.resolve() for x in (core,commit)),'F10_R29_TRANSACTION_ROOT_DRIFT'
    first_events=[json.loads(line) for line in (logs/prior_cut_tx/'system-events.jsonl').read_text(encoding='utf-8-sig').splitlines() if line.strip()]
    assert any(e['event_name']=='print_registration_preserved' and e['result']=='completed' for e in first_events),'F10_R29_PRINT_REGISTRATION_PROOF'
    deadline=time.monotonic()+60
    while time.monotonic()<deadline:
     if health_path.is_file() and health_path.stat().st_mtime_ns>target_health_start_ns:break
     time.sleep(1)
    else:raise RuntimeError('F10_R29_TARGET_PRINT_HEALTH_NOT_AT_CUSTOM_ROOT')
    (evidence/'f10-r29-forward-split-root.json').write_text(json.dumps(dict(status='PASS_F10_R29_FORWARD_RECOVERY_SPLIT_ROOT',target_shell_sha256=sha(shell1130),core_sha256=composition['core_sha256'],actual_paired_upgrade=True,actual_cut_after_print_activation=True,forward_recovery_same_transaction=True,remaining_components_completed=True,print_pid_preserved=True,nonempty_queue_preserved=True,legacy_state_preserved=True,independent_print_root_preserved=True,registry_binding_preserved=True,default_print_root_absent=True,target_print_health_updated=True,prior_transaction_evidence_preserved=True,full_field_binary_match_not_claimed=True,production_authorized=False),indent=2))
    print('PASS_F10_R29_FORWARD_RECOVERY_SPLIT_ROOT',flush=True)
  elif r27print:
   assert any(e['event_name']=='print_registration_preserved' and e['result']=='completed' for e in safe_events)
   assert print_scm()==old_print_scm
   if r28queue:
    verify_nonempty_queue()
    (evidence/'r28-nonempty-print-cut-and-retry.json').write_text(json.dumps(dict(status='PASS_R28_REAL_NONEMPTY_PRINT_QUEUE_CUT_AND_RETRY',original_attempts=2,local_content_identity_preserved=True,server_attempts_exactly_two=True,no_physical_printer=True,actual_local_public=True,installer_sha256=sha(shell1130),production_authorized=False),indent=2))
    print('PASS_R28_REAL_NONEMPTY_PRINT_QUEUE_CUT_AND_RETRY',flush=True)
   (evidence/'r27-print-cut-and-retry.json').write_text(json.dumps(dict(status='PASS_R27_ACTUAL_PRINT_CUT_AND_STANDARD_RETRY',actual_local_public=True,actions=actions,prior_state_and_exact_commit_verified=True,print_registration_preserved=True,queue_pairing_keys_media_preserved=True,runtime_process_preserved=True,fresh_transaction_and_prior_evidence_verified=True,production_authorized=False),indent=2))
   print('PASS_R27_ACTUAL_PRINT_CUT_AND_STANDARD_RETRY',flush=True)
  # Positive Runtime 1.0.8 paired upgrade uses registration-fence proof, not the legacy print-recovery event.
  elif f10_push:
   assert Path(after_state['print_data_root']).resolve()==print_data.resolve(),'F10_PUSH_STATE_PRINT_ROOT'
   assert read_print_root()==reg_before and not default_print.exists(),'F10_PUSH_PRINT_BINDING_OR_DEFAULT_ROOT_DRIFT'
   assert sha(legacy_state)==legacy_hash and core['legacy_print_state_sha256']==legacy_hash,'F10_PUSH_LEGACY_STATE_DRIFT'
   assert all(Path(x['print_data_root']).resolve()==print_data.resolve() for x in (core,commit)),'F10_PUSH_TRANSACTION_ROOT_DRIFT'
   assert f10_print_scm()==print_scm_before,'F10_PUSH_PRINT_REGISTRATION_DRIFT'
   assert ps("(Get-CimInstance Win32_Service -Filter \"Name='SoknaPrintWorker'\").ProcessId")==print_pid_before,'F10_PUSH_KEPT_PRINT_PROCESS_DRIFT'
   deadline=time.monotonic()+60
   while time.monotonic()<deadline:
    if health_path.is_file() and health_path.stat().st_mtime_ns>target_health_start_ns:break
    time.sleep(1)
   else:raise RuntimeError('F10_PUSH_TARGET_PRINT_HEALTH_NOT_AT_CUSTOM_ROOT')
   adoption=[e for e in safe_events if e.get('event_name')=='local_adoption_queue_recorded']
   adoption_status='DEFERRED_LOCAL_BASELINE_NOT_ALLOWLISTED' if adoption else 'NO_ADOPTION_REQUEST_REQUIRED'
   (evidence/'f10-runtime-push-paired-upgrade.json').write_text(json.dumps(dict(status='PASS_F10_RUNTIME_108_PAIRED_1136_TO_1137_SPLIT_ROOT',source_shell_sha256=sha(shell),target_shell_sha256=sha(shell1130),core_sha256=composition['core_sha256'],source_component_hashes=source_component_hashes,actions=actions,actual_packed_ui=True,actual_scm=True,actual_local_public=True,distinct_volumes=True,runtime_108_exact_upgrade=True,runtime_pid_changed=True,legacy_state_preserved=True,actual_print_root_preserved=True,print_service_registration_preserved=True,pairing_keys_queue_media_preserved=True,prior_state_and_exact_commit_verified=True,db_marker_preserved=True,local_adoption_status=adoption_status,full_field_binary_match_not_claimed=True,production_authorized=False),indent=2))
   print('PASS_F10_RUNTIME_108_PAIRED_1136_TO_1137_SPLIT_ROOT',flush=True)
  elif f10:
   assert Path(after_state['print_data_root']).resolve()==print_data.resolve(),'F10_STATE_PRINT_ROOT'
   assert read_print_root()==reg_before and not default_print.exists(),'F10_PRINT_BINDING_OR_DEFAULT_ROOT_DRIFT'
   assert sha(legacy_state)==legacy_hash and core['legacy_print_state_sha256']==legacy_hash,'F10_LEGACY_STATE_DRIFT'
   assert all(Path(x['print_data_root']).resolve()==print_data.resolve() for x in (core,commit)),'F10_TRANSACTION_ROOT_DRIFT'
   assert any(e['event_name']=='print_registration_preserved' and e['result']=='completed' for e in safe_events),'F10_PRINT_REGISTRATION_PROOF'
   deadline=time.monotonic()+60
   while time.monotonic()<deadline:
    if health_path.is_file() and health_path.stat().st_mtime_ns>target_health_start_ns:break
    time.sleep(1)
   else:raise RuntimeError('F10_TARGET_PRINT_HEALTH_NOT_AT_CUSTOM_ROOT')
   (evidence/'f10-actual-split-root-paired-upgrade.json').write_text(json.dumps(dict(status=('PASS_F10_ACTUAL_PAIRED_1127_TO_1137_RUNTIME_PUSH_SPLIT_ROOT' if f10_push else 'PASS_F10_ACTUAL_PAIRED_1127_FROZEN_011_TO_1136_SPLIT_ROOT'),source_shell_sha256=sha(shell),target_shell_sha256=sha(shell1130),core_sha256=composition['core_sha256'],source_component_hashes=source_component_hashes,actions=actions,actual_packed_ui=True,actual_scm=True,actual_local_public=True,distinct_volumes=True,legacy_state_preserved=True,actual_print_root_preserved=True,pairing_keys_queue_media_preserved=True,prior_state_and_exact_commit_verified=True,runtime_pid_preserved=not f10_push,runtime_108_exact_upgrade=f10_push,db_marker_preserved=True,full_field_binary_match_not_claimed=True,production_authorized=False),indent=2))
   print('PASS_F10_ACTUAL_PAIRED_1127_TO_1137_RUNTIME_PUSH_SPLIT_ROOT' if f10_push else 'PASS_F10_ACTUAL_PAIRED_1127_FROZEN_011_TO_1136_SPLIT_ROOT',flush=True)
  else:
   (evidence/'r26-exact-paired-upgrade.json').write_text(json.dumps({'status':'PASS_R26_FULL_PAIRED_1129_TO_1134','source_shell_sha256':sha(shell),'target_shell_sha256':sha(shell1130),'actions':actions,'actual_local_public':True,'prior_state_and_exact_commit_verified':True,'runtime_process_preserved':True,'pairing_keys_queue_media_preserved':True,'production_authorized':False},indent=2))
 if not f10:(evidence/'f09-exact-paired-upgrade.json').write_text(json.dumps(dict(status=('PASS_F09_PAIRED_1127_FROZEN_011_TO_1134' if origin1127 else 'PASS_F09_EXACT_PAIRED_1129_TO_1134'),source_component_versions=(source_fixture_versions if origin1127 else None),source_component_hashes=(source_component_hashes if origin1127 else None),full_field_binary_match_not_claimed=origin1127,source_shell_sha256=sha(shell),target_shell_sha256=sha(shell1130),component_actions=actions,actual_packed_ui=True,actual_scm=True,actual_local_public=True,paired_state_preserved=True,component_binaries_verified=True,keys_config_media_preserved=True,db_marker_preserved=True,queue_quick_check=True,queue_retained_attempts=before_queue_count,standard_path_only=True,production_authorized=False),indent=2))
else:
 (evidence/'existing-services-1133-paired.json').write_text(json.dumps(dict(status='PASS_EXACT_PAIRED_HN3_KD_1129_TO_1133',source_shell_sha256=sha(shell),target_shell_sha256=sha(shell1130),component_actions=actions,kept_binary_hashes_verified=True,maintenance_pair_verified=True,db_marker_preserved=True,migrations=97,web_identity_preserved=True,service_states=state,paired=True,print_6213=True,queue_quick_check=True,queue_retained_attempts=before_queue_count,linux_public_wsl1=True,fresh_windows_full_restore=False,public_kd_exact=True,public_identity_preserved=True,runtime_heartbeat_after_upgrade=True,keys_config_media_preserved=True,print_restart_fence_verified=patched,runtime_pid_preserved=patched,production_authorized=False),indent=2))
print('PASS PAIRED EXISTING NATIVE SERVICES '+('1136' if source1136 else '1127 FROZEN 011' if origin1127 else '1129')+' TO '+target_version.replace('.','')+' HN3 KD LINUX',flush=True)

# Verify the new UI action on a real, already paired healthy installation.
# Only the version field is removed in this disposable fixture. Never erase
# pairing identity or a complete state marker to manufacture a successful case.
if metadata_test:
 assert f09 and not rollback_only
 result.wrapper_object().close()
 result.wait_not('exists visible',timeout=30)
 before_marker=json.loads(state_path.read_text(encoding='utf-8-sig'))
 assert before_marker['package_version']=='1.1.34' and before_marker['paired'] is True
 def service_identity():
  return json.loads(ps("Get-CimInstance Win32_Service | Where-Object { $_.Name -in @('SoknaRuntime','SoknaPrintWorker','SoknaMaintenanceSupervisor') } | Sort-Object Name | Select-Object Name,State,PathName,ProcessId,StartMode,StartName | ConvertTo-Json -Compress"))
 services_before=service_identity()
 component_tree={str(f):sha(f) for d in ('Runtime','PrintAgent','Maintenance') for f in (installroot/d).rglob('*') if f.is_file()}
 missing=dict(before_marker); del missing['package_version']
 state_path.write_text(json.dumps(missing,ensure_ascii=False),encoding='utf-8-sig')
 before_receipts=set(logs.glob('*/install-result.json'))
 dash.child_window(title='تازه‌سازی').wait('exists visible enabled',timeout=60)
 dash.child_window(title='تازه‌سازی').wrapper_object().post_message(0x00F5)
 btn=dash.child_window(title='ثبت اطلاعات نسخه');btn.wait('exists visible enabled',timeout=90)
 btn.wrapper_object().post_message(0x00F5)
 plan=desktop.window(title='ثبت اطلاعات نسخه');plan.wait('exists ready',timeout=60)
 proceed=plan.child_window(title='اجرای برنامه');proceed.wait('exists visible enabled',timeout=30);proceed.wrapper_object().post_message(0x00F5)
 deadline=time.monotonic()+240
 while time.monotonic()<deadline:
  if result.exists(timeout=1) and result.is_visible():break
  if failure.exists(timeout=1) and failure.is_visible():break
  time.sleep(1)
 rows=set(logs.glob('*/install-result.json'))-before_receipts
 assert rows,'F09_METADATA_RECEIPT_MISSING'
 metadata_receipt=json.loads(max(rows,key=lambda x:x.stat().st_mtime).read_text(encoding='utf-8-sig'))
 metadata_actions={x['component_id']:x['action'] for x in metadata_receipt.get('components',[])}
 print('F09_METADATA_DIAGNOSTIC',metadata_receipt.get('status'),metadata_receipt.get('exit_code'),safe_codes(metadata_receipt.get('summary')),metadata_actions,flush=True)
 assert metadata_receipt.get('status')=='completed' and metadata_receipt.get('exit_code')==0 and set(metadata_actions)==set(actions) and all(a=='KEEP' for a in metadata_actions.values()),'F09_METADATA_NOT_KEEP'
 marker=json.loads(state_path.read_text(encoding='utf-8-sig'))
 assert marker['package_version']=='1.1.34' and all(marker.get(k)==v for k,v in old_pairing_fields.items()),'F09_METADATA_IDENTITY_DRIFT'
 assert Path(marker['install_root']).resolve()==installroot.resolve() and Path(marker['data_root']).resolve()==data.resolve()
 assert services_before==service_identity(),'F09_METADATA_SERVICE_DRIFT'
 assert all(sha(Path(p))==h for p,h in component_tree.items()),'F09_METADATA_COMPONENT_TREE_DRIFT'
 assert all(sha(Path(p))==h for p,h in preserved.items()),'F09_METADATA_RETAINED_DATA_DRIFT'
 assert local_call('status')==paired_before and query('SELECT value FROM sokna_ci_integrated_windows.qa_preserve_marker')=='13017'
 with sqlite3.connect(queue) as conn:
  assert conn.execute('PRAGMA quick_check').fetchone()==('ok',)
  assert all(row in conn.execute('SELECT attempt_id,local_receipt_id FROM local_jobs ORDER BY attempt_id').fetchall() for row in before_queue_keys)
 (evidence/'f09-exact-version-metadata.json').write_text(json.dumps(dict(status='PASS_F09_EXACT_KEEP_ONLY_VERSION_METADATA',installer_sha256=sha(shell1130),missing_version_field_restored=True,component_actions=metadata_actions,service_identity_and_processes_preserved=True,component_tree_preserved=True,paired_identity_and_data_preserved=True,queue_quick_check=True,production_authorized=False),indent=2))
 print('PASS_F09_EXACT_KEEP_ONLY_VERSION_METADATA',flush=True)
