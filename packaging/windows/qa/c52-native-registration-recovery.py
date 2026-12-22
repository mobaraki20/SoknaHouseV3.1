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
# Direct negative controls for the changed subtree exception. The actual
# retained UI/Host must refuse explicit servicing and ordinary-user writers.
if f09 and os.environ.get('SOKNA_F09_SAME_RUN')=='YES':
 target=root/'Runtime'
 def quote(s):return "'"+str(s).replace("'","''")+"'"
 literal=quote(target)
 baseline=ps("$a=Get-Acl -LiteralPath "+literal+"; $a.Sddl")
 for label,sid in (('explicit_servicing_child','S-1-5-80-956008885-3418522649-1831038044-1853292631-2271478464'),('ordinary_child_writer','S-1-5-32-545')):
  try:
   ps("$p="+literal+"; $a=Get-Acl -LiteralPath $p; $r=[Security.AccessControl.FileSystemAccessRule]::new([Security.Principal.SecurityIdentifier]::new("+quote(sid)+"),'WriteData','None','None','Allow'); $a.AddAccessRule($r); Set-Acl -LiteralPath $p -AclObject $a; if(-not @( (Get-Acl -LiteralPath $p).GetAccessRules($true,$false,[Security.Principal.SecurityIdentifier]) | Where-Object {$_.IdentityReference.Value-eq"+quote(sid)+"-and($_.FileSystemRights-band[Security.AccessControl.FileSystemRights]::WriteData)}).Count){throw 'NEGATIVE_ACE_NOT_APPLIED'}")
   neg=execute(False,label)
   assert neg['summary']=='RECOVERY_ACL_UNTRUSTED_WRITER' and neg['diagnostic']['created_count']==0 and not services()
  finally:
   ps("$p="+literal+"; $a=Get-Acl -LiteralPath $p; $a.SetSecurityDescriptorSddlForm("+quote(baseline)+"); Set-Acl -LiteralPath $p -AclObject $a")
  assert ps("$a=Get-Acl -LiteralPath "+literal+"; $a.Sddl")==baseline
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
