"""C52 native real packed UI/Host rebind. Synthetic retained data only."""
import os,sys,time,json,hashlib,subprocess,sqlite3
from pathlib import Path
from pywinauto import Desktop
assert os.environ.get('GITHUB_ACTIONS')=='true' and os.environ.get('RUNNER_ENVIRONMENT')=='github-hosted'
root=Path(os.environ['C52_FIXTURE_INSTALL']).resolve()
data=Path(os.environ['C52_FIXTURE_DATA']).resolve()
f09=os.environ.get('SOKNA_F09_REBIND')=='YES'
assert root==Path(os.environ['ProgramFiles'])/('SOKNA F09 Custom Program' if f09 else 'SOKNA Windows Services') and data==Path(os.environ['ProgramData'])/('SOKNA F09 Custom Data' if f09 else 'SOKNA')
out=Path(os.environ['RUNNER_TEMP'])/'c52-native-rebind-proof';out.mkdir(exist_ok=True)
def sha(p):
 with open(p,'rb') as f:return hashlib.file_digest(f,'sha256').hexdigest()
def ps(script):
 return subprocess.check_output(['powershell.exe','-NoProfile','-NonInteractive','-Command',script],text=True).strip()
def services():
 s=ps("ConvertTo-Json -Compress -InputObject @(Get-CimInstance Win32_Service | Where-Object { $_.Name -in @('SoknaRuntime','SoknaPrintWorker','SoknaMaintenanceSupervisor','SoknaPrintAgent6') } | Select-Object Name,State,PathName,StartName,StartMode)")
 return {x['Name']:x for x in json.loads(s)}
assert not services()
manifest=json.loads((root/'payload-manifest.json').read_text(encoding='utf-8-sig'))
assert manifest['package_version']==('1.1.34' if f09 else '1.1.33') and len(manifest['components'])==5
assert next(r['sha256'] for r in manifest['files'] if r['path']=='setup-windows-components-core-v5.ps1')==('2e6ba88e8325f6e064c725ea05830ca2fe61b75c4e5ef958349cbe78c7a91095' if f09 else 'f9432e052458b61a700075412bb21243e8db924abd075044f10a310e09027960')
files={}
for p in (root/'Runtime',root/'PrintAgent',root/'Maintenance'):
 for f in p.rglob('*'):
  if f.is_file():files[f]=sha(f)
assert len(files)==16
for p in (data/'setup/windows-services-state.json',data/'runtime',data/'Maintenance/secrets',data/'print-worker'):
 if p.is_file():files[p]=sha(p)
 else:
  for f in p.rglob('*'):
   if f.is_file():files[f]=sha(f)
def unchanged():
 assert all(p.exists() and sha(p)==h for p,h in files.items()),'RETAINED_FILE_DRIFT'
 with sqlite3.connect(data/'print-worker/queue.db') as c:
  assert c.execute('PRAGMA quick_check').fetchone()==('ok',)
  assert c.execute('select * from local_jobs').fetchall()==[(991,'Reserved','synthetic-retained-receipt')]
desk=Desktop(backend='win32')
logs=data/'Installer/logs'
dash=desk.window(title='سکنا | مدیریت سرویس‌های ویندوز')
env=dict(os.environ)
# Match ordinary Windows desktop launch rather than inheriting pwsh 7 module paths.
env.pop('PSModulePath',None)
proc=subprocess.Popen([str(root/'SoknaSetupUi.exe')],env=env)
dash.wait('exists ready',timeout=120)
button=dash.child_window(title='بازیابی ثبت سرویس‌ها')
def execute(expect_success,name):
 before=set(logs.glob('*/install-result.json'))
 button.wait('exists visible enabled',timeout=90)
 button.wrapper_object().post_message(0x00F5)
 plan=desk.window(title='بازیابی ثبت سرویس‌ها')
 plan.wait('exists ready',timeout=60)
 plan.child_window(title='اجرای برنامه').wait('exists visible enabled',timeout=30)
 plan.child_window(title='اجرای برنامه').wrapper_object().post_message(0x00F5)
 success=desk.window(title='نتیجه عملیات');failure=desk.window(title='عملیات کامل نشد')
 until=time.monotonic()+240
 while time.monotonic()<until:
  if success.exists(timeout=1) and success.is_visible():break
  if failure.exists(timeout=1) and failure.is_visible():break
  time.sleep(1)
 resultpaths=set(logs.glob('*/install-result.json'))-before
 assert resultpaths,'RECEIPT_MISSING'
 p=max(resultpaths,key=lambda f:f.stat().st_mtime)
 rec=json.loads(p.read_text(encoding='utf-8-sig'))
 # Store only sanitized result; no raw credential or pairing files.
 (out/(name+'.json')).write_text(json.dumps(rec,ensure_ascii=False,indent=2),encoding='utf-8')
 print(name,rec.get('status'),rec.get('summary'),json.dumps(rec.get('diagnostic')),flush=True)
 for log in ('powershell-stderr.log','powershell-stdout.log'):
  if (p.parent/log).exists():
   (out/(name+'-'+log)).write_text((p.parent/log).read_text(encoding='utf-8-sig',errors='replace')[-10000:],encoding='utf-8')
 if rec.get('status')=='failed':
  assert isinstance(rec.get('diagnostic'),dict) and rec['diagnostic'].get('phase') and rec['diagnostic'].get('exception_type') and rec['diagnostic'].get('script_line',0)>0,'SAFE_DIAGNOSTIC_MISSING'
 assert (rec.get('status')=='completed' and rec.get('exit_code')==0)==expect_success,'UNEXPECTED_RECOVERY_OUTCOME'
 dlg=success if expect_success else failure
 assert dlg.exists(timeout=1) and dlg.is_visible(),'RESULT_DIALOG_MISSING'
 dlg.child_window(title='بستن').wrapper_object().post_message(0x00F5)
 dlg.wait_not('exists visible',timeout=20)
 unchanged()
 return rec
# Test the exact installed Host with synthetic explicit ACLs only.
if f09:
 target=root/'Runtime'
 native=Path(os.environ['SystemRoot'])/'System32/WindowsPowerShell/v1.0/powershell.exe'
 command=r'''
$ErrorActionPreference='Stop'
if($env:RUNNER_ENVIRONMENT-ne'github-hosted'){throw 'DISPOSABLE_ONLY'}
$p=Join-Path $env:ProgramFiles 'SOKNA F09 Custom Program\Runtime'
if([IO.File]::GetAttributes($p)-band[IO.FileAttributes]::ReparsePoint){throw 'REPARSE'}
$section=[Security.AccessControl.AccessControlSections]::Access
$a=[IO.Directory]::GetAccessControl($p,$section)
switch($env:C52_ACL_ACTION){
 'read' {$a.GetSecurityDescriptorSddlForm($section);break}
 'inject' {
  if($env:C52_ACL_SID-notin@('S-1-5-32-545','S-1-5-80-956008885-3418522649-1831038044-1853292631-2271478464')){throw 'SID'}
  $sid=[Security.Principal.SecurityIdentifier]::new($env:C52_ACL_SID)
  $right=[Security.AccessControl.FileSystemRights]::WriteData
  $r=[Security.AccessControl.FileSystemAccessRule]::new($sid,$right,[Security.AccessControl.InheritanceFlags]::None,[Security.AccessControl.PropagationFlags]::None,[Security.AccessControl.AccessControlType]::Allow)
  $a.AddAccessRule($r);[IO.Directory]::SetAccessControl($p,$a)
  $a=[IO.Directory]::GetAccessControl($p,$section)
  $proof=@($a.GetAccessRules($true,$false,[Security.Principal.SecurityIdentifier])|Where-Object{$_.IdentityReference.Value-eq$sid.Value-and-not$_.IsInherited-and$_.AccessControlType-eq'Allow'-and($_.FileSystemRights-band$right)})
  if(!$proof.Count){throw 'NEGATIVE_ACE_NOT_APPLIED'}
  'INJECTED';break
 }
 'restore' {
  if([string]::IsNullOrWhiteSpace($env:C52_ACL_BASELINE)){throw 'BASELINE_REQUIRED'}
  $a.SetSecurityDescriptorSddlForm($env:C52_ACL_BASELINE,$section)
  [IO.Directory]::SetAccessControl($p,$a)
  if([IO.Directory]::GetAccessControl($p,$section).GetSecurityDescriptorSddlForm($section)-cne$env:C52_ACL_BASELINE){throw 'RESTORE_MISMATCH'}
  'RESTORED';break
 }
 default {throw 'ACTION'}
}
'''
 def acl(action,sid='',baseline=''):
  env=dict(os.environ,C52_ACL_ACTION=action,C52_ACL_SID=sid,C52_ACL_BASELINE=baseline)
  env['PSModulePath']=str(native.parent/'Modules')
  r=subprocess.run([str(native),'-NoProfile','-NonInteractive','-Command',command],env=env,text=True,capture_output=True,timeout=60)
  assert r.returncode==0,'C52_NATIVE_ACL_'+action.upper()+'_FAILED'
  return r.stdout.strip()
 baseline=acl('read')
 assert baseline.startswith('D:'),'C52_ACL_BASELINE_INVALID'
 for label,sid in (('explicit_servicing_child','S-1-5-80-956008885-3418522649-1831038044-1853292631-2271478464'),('ordinary_child_writer','S-1-5-32-545')):
  try:
   assert acl('inject',sid)=='INJECTED'
   neg=execute(False,label)
   assert neg['summary']=='RECOVERY_ACL_UNTRUSTED_WRITER' and neg['diagnostic']['created_count']==0 and not services()
  finally:
   assert acl('restore',baseline=baseline)=='RESTORED'
  assert acl('read')==baseline
  unchanged()
# Positive paths preserve the naturally inherited program-tree DACL.
r=execute(True,'all_missing_positive')
assert r['registration_only'] and not r['service_activation_performed'] and not r['binary_replacement'] and not r['state_replacement']
actions={x['component_id']:x['action'] for x in r['components']}
assert actions=={'runtime':'REBIND','print-agent':'REBIND','maintenance':'REBIND','maintenance-update-engine':'KEEP','maintenance-recovery-console':'KEEP'}
srv=services()
assert set(srv)=={'SoknaRuntime','SoknaPrintWorker','SoknaMaintenanceSupervisor'}
expected={'SoknaRuntime':'"'+str(root/'Runtime/SoknaRuntimeService.exe')+'" --config "'+str(data/'runtime/runtime-config.json')+'"','SoknaPrintWorker':'"'+str(root/'PrintAgent/Service/Sokna.PrintAgent.Service.exe')+'"','SoknaMaintenanceSupervisor':'"'+str(root/'Maintenance/App/SoknaMaintenanceSupervisor.exe')+'"'}
if f09: expected['SoknaMaintenanceSupervisor']+=' --data-root "'+str(data/'Maintenance')+'"'
# Windows canonicalizes separators; compare actual commands, not path substrings.
for n,s in srv.items():
 assert s['PathName'].casefold()==expected[n].casefold() and s['StartName']=='LocalSystem' and s['State']=='Stopped' and s['StartMode']=='Manual'
# Actual partial loss on the disposable fixture, no real customer services.
subprocess.run(['sc.exe','delete','SoknaPrintWorker'],check=True,capture_output=True)
for _ in range(50):
 if 'SoknaPrintWorker' not in services():break
 time.sleep(.2)
assert 'SoknaPrintWorker' not in services()
dash.child_window(title='تازه‌سازی').wait('exists visible enabled',timeout=60)
dash.child_window(title='تازه‌سازی').wrapper_object().post_message(0x00F5)
r=execute(True,'one_missing_positive')
assert {x['component_id']:x['action'] for x in r['components']}=={'runtime':'KEEP','print-agent':'REBIND','maintenance':'KEEP','maintenance-update-engine':'KEEP','maintenance-recovery-console':'KEEP'}
assert services()==srv,'PARTIAL_RECOVERY_CHANGED_EXISTING_REGISTRATIONS'
unchanged()
# This readback is not a full Windows restore or paired activation.
rec=dict(status=('PASS_F09_EXACT_1134_CUSTOM_ROOTS_PACKED_UI_HOST_SCM_REBIND' if f09 else 'PASS_C83_EXACT_1133_PACKED_UI_HOST_POSITIVE_SCM_REGISTRATION_RECOVERY'),installer_sha256=os.environ['C52_EXACT_INSTALLER_SHA'],component_files=16,retained_file_hashes=len(files),prior_negative_refusal_separate=True,all_three_absent_registered=True,partial_one_absent_registered=True,existing_two_unchanged=True,all_created_stopped_manual=True,synthetic_pairing_state_preserved=True,synthetic_reserved_sqlite_witness_preserved=True,actual_ui_host=True,independent_custom_program_data_roots=f09,activation=False,fresh_windows_full_restore=False,paired_upgrade=False,production_authorized=False)
(out/'receipt.json').write_text(json.dumps(rec,indent=2),encoding='utf-8')
print(rec['status'],flush=True)
