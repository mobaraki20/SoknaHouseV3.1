"""C58 native schema3 GUI integration on disposable exact C37 infrastructure.
The same physical lab is re-prepared as a pristine target; retained queue case
has a real SQLite file to archive. This is not a full cross-machine reinstall."""
import os,pathlib,json,zipfile,hashlib,subprocess,secrets,shutil,sqlite3
P=pathlib.Path
assert os.environ.get('GITHUB_ACTIONS')=='true' and os.environ.get('RUNNER_ENVIRONMENT')=='github-hosted'
tmp=P(os.environ['RUNNER_TEMP']).resolve()
DURABLE_INSTALL_ONLY=os.environ.get('SOKNA_F09_DURABLE_INSTALL_ONLY')=='YES'
sha=lambda p:hashlib.sha256(p.read_bytes()).hexdigest()
def safe_visible_windows(process_id=None):
 from pywinauto.findwindows import find_windows,WindowNotFoundError
 from pywinauto.controls.hwndwrapper import HwndWrapper,InvalidWindowHandle
 try:
  handles=find_windows(process=process_id) if process_id is not None else find_windows()
 except WindowNotFoundError:
  return []
 windows=[]
 for handle in handles:
  try:
   window=HwndWrapper(handle)
   if window.is_visible():windows.append(window)
  except InvalidWindowHandle:
   continue
 return windows
F09_CUSTOM=os.environ.get('SOKNA_F09_CUSTOM_RECOVERY')=='YES'
F10_DUAL_ROOT=os.environ.get('SOKNA_F10_DUAL_ROOT')=='YES'
ACTUAL_DATA_ROOT=None
ACTUAL_PRINT_DATA_ROOT=None
F09_RECOVERY=os.environ.get('SOKNA_F09_RECOVERY')=='YES'
TARGET_VERSION='1.1.36' if F10_DUAL_ROOT else ('1.1.34' if F09_RECOVERY else '1.1.33')
# F10 target-only retest pins the rebuilt 1.1.36 host and the exact 1.0.32 prerequisite.
WINDOWS_DATA=P(os.environ['ProgramData'])/('SOKNA F09 Disaster Data' if F09_CUSTOM else 'SOKNA')
WINDOWS_PROGRAM=P(os.environ['ProgramFiles'])/('SOKNA F09 Disaster Program' if F09_CUSTOM else 'SOKNA Windows Services')
out=tmp/'c58-native-receipt';out.mkdir()
if DURABLE_INSTALL_ONLY:
 assert os.environ.get('SOKNA_F09_RECOVERY')=='YES' and os.environ.get('SOKNA_C82_TARGET_ONLY')=='YES'
 # Native Windows PowerShell must not inherit PowerShell 7 module paths.
 os.environ.pop('PSModulePath',None)
else:
 root=P(os.environ['SOKNA_C50_FIXTURE_ROOT']).resolve()
 assert root.is_relative_to(tmp/'c36-clean') and root==P(os.environ['SOKNA_QA_INFRA_ROOT']).resolve()
 password=os.environ['SOKNA_C50_FIXTURE_PASSWORD'];assert password.startswith('QaC36') and len(password)==37
 hn5=os.environ.get('SOKNA_C65_HN5')=='YES'
 source_web_sha='acba62b4b326fb59e95a03df87ea442efd0e154072a857d8489241897b0a0d74'
 target_web_sha='612c8de0a9f928b1e759019035090773bf33fa21c6c1668086889e32db644475' if hn5 else source_web_sha
 candidate=list((P.cwd()/'hn4').rglob('LOCAL-231HN5-CLEAN-WEB-QA-NOT-INSTALL.zip' if hn5 else 'LOCAL-231HN4-CLEAN-WEB-QA-NOT-INSTALL.zip'));assert len(candidate)==1 and sha(candidate[0])==target_web_sha
 web=root/'Web';php=root/'Infrastructure/PHP/php.exe';ini=root/'Infrastructure/PHP/php.ini'
 with zipfile.ZipFile(candidate[0]) as z:
  assert z.testzip() is None
  for n in z.namelist():assert (web/n).resolve().is_relative_to(web.resolve())
  z.extractall(web)
 def php_run(code,args=(),input=None):
  p=subprocess.run([str(php),'-c',str(ini),'-r',code,*map(str,args)],input=input,text=True,capture_output=True,timeout=420)
  if p.returncode:raise RuntimeError('PHP_FIXTURE_FAILED_'+str(p.returncode))
  return p.stdout
# C82 uses the exact packed C81 product. Existing C53 normal install UI sequence,
# not a handwritten service installer. Only disposable hosted runner is admitted.
def c82_install():
 import time
 from pywinauto import Desktop
 Path=P
 f09=os.environ.get('SOKNA_F09_RECOVERY')=='YES'
 version=TARGET_VERSION
 shells=list((P.cwd()/'exact1133').rglob(f'SOKNA-Windows-Services-Setup-{version}.exe'))
 assert len(shells)==1
 shell=shells[0]
 comp=json.loads((shell.parent/'COMPOSITION-QA.json').read_text(encoding='utf-8-sig'))
 if os.environ.get('SOKNA_C82_TARGET_ONLY')=='YES':
  assert comp['source']==os.environ['SOKNA_C82_BUILD_SHA']
  idx=json.loads((shell.parent/'INSTALLER_BUILD.json').read_text(encoding='utf-8-sig'))
  assert idx['package_version']==version and idx['distributable_sha256']==sha(shell)
  if F10_DUAL_ROOT:
   assert f09 and F09_CUSTOM and comp['source']==os.environ['SOKNA_C82_BUILD_SHA']
   assert version=='1.1.36' and sha(shell)==comp['installer_sha256']
   assert comp['core_sha256']=='65e5ee48d21fc825497f9bad60338856034a0c6d4c8898a9d282cc2dd2725711' and comp['wrapper_sha256']=='bf3f80e5e2c0d1a92b4e3416c73840802c122277c6beae56aa157b48c044ace8'
   assert comp['f10_tested_core_reused'] is True and comp['all_component_binaries_exact'] is True
  if f09 and not F09_CUSTOM and not DURABLE_INSTALL_ONLY:
   expected_shell='be98a073dc72530731fe9e8d9b77615a0860d5c958be7a4bf084d61de2954c2e' if os.environ.get('SOKNA_F09_R32_RETEST')=='YES' else '2d725914f234ce7eeb3b1925ca3391093aa5c66f79ff85379e845f1f47126989'
   assert sha(shell)==expected_shell
  if F09_CUSTOM and comp['source']=='ae4f2d323c92313776c3fdf8135662205f93f194':assert sha(shell)=='021bbb79a84b7ba77addbf019c65e4876c990d311769a865b9300ddc7c93b701'
  if F09_CUSTOM and comp['source']=='6122850a41df0062cce33e3a097844cdbebed9a6':assert sha(shell)=='d548f250a16b215bb43a43da2b219b9eb7b5b5ccf52aa2ec7219ed8e4f32685b'
  assert idx['shell_manifest_sha256']==sha(shell.parent/'payload-manifest.json')
 else:
  assert sha(shell)=='5a85801369e4cba23eba6169841fbe3a5216590688e2f4d89a3bd460643c62d5'
  assert comp['source']=='6b9e02d7b0874e66e3c3885713aaf06e00f2d056'
 assert comp['installer_sha256']==sha(shell) and comp['status']=='QA_CANDIDATE_NOT_INSTALL'
 if os.environ.get('SOKNA_F09_PREREQ_1032')=='YES':
  assert F09_CUSTOM and f09 and not DURABLE_INSTALL_ONLY
  if F10_DUAL_ROOT:
   assert comp['source']==os.environ['SOKNA_C82_BUILD_SHA'] and sha(shell)==comp['installer_sha256']
   assert comp['core_sha256']=='65e5ee48d21fc825497f9bad60338856034a0c6d4c8898a9d282cc2dd2725711' and comp['wrapper_sha256']=='bf3f80e5e2c0d1a92b4e3416c73840802c122277c6beae56aa157b48c044ace8'
  elif os.environ.get('SOKNA_F09_R32_RETEST')=='YES':
   assert comp['source']=='f30596dc50743002021800f24ada74e46a632788'
   assert sha(shell)=='be98a073dc72530731fe9e8d9b77615a0860d5c958be7a4bf084d61de2954c2e'
   assert comp['core_sha256']=='5e742874b484a28b4f845cfc331c981ad2cf09f815fd57573425197747138463'
  else:
   assert comp['source']=='3757aada8a3254a188dba0fe55772c8a7cdcb3c5'
   assert sha(shell)=='8c489d93265b45640a099789c83a7fd4d91b0aa5125e36151070d9bc82fdf545'
   assert comp['core_sha256']=='72fbeda1b5734e082b6fb637ae01f88b66ab12b2519bb91182e507803ef43b1e'
  assert comp['wrapper_sha256']=='bf3f80e5e2c0d1a92b4e3416c73840802c122277c6beae56aa157b48c044ace8'
  native=json.loads((shell.parent/'durable-evidence-qa.json').read_text(encoding='utf-8-sig'))
  assert native['status']=='PASS_F09_DURABLE_EVIDENCE_NATIVE_ONLY' and all(native['checks'].values())
  baseline=json.loads((tmp/'c36-proof/baseline-receipt.json').read_text(encoding='utf-8-sig'))
  assert baseline['prerequisites_version']=='1.0.32'
  assert baseline['installer_sha256']=='9441b18921355d5da3f453aa54d094c31807cbf4b4d532550092b2e21aebedb8'
  assert baseline['installed_helper_sha256']=='345df37b3d6f64dbe238342bbe5ecb3f0663fb8daf885adc0221247dc12f4809'
  (out/'f09-integrated-input-receipt.json').write_text(json.dumps({'status':'EXACT_F10_AND_1032_INPUTS_VERIFIED' if F10_DUAL_ROOT else ('EXACT_R32_AND_1032_INPUTS_VERIFIED' if os.environ.get('SOKNA_F09_R32_RETEST')=='YES' else 'EXACT_R26_AND_1032_INPUTS_VERIFIED'),'services_installer_sha256':sha(shell),'services_source':comp['source'],'prerequisites':baseline,'production_authorized':False},indent=2))
 if DURABLE_INSTALL_ONLY:
  assert comp['source']==os.environ['SOKNA_C82_BUILD_SHA'] and comp['durable_evidence_qa'] is True
  if os.environ.get('SOKNA_F09_MARKER_RETEST')=='YES':
   assert comp['source']=='463eeac213ba6fa7569d17befa4ae479002f8819' and sha(shell)=='69d5e7e692c56e0cbec6efa45aeafe3611be43229581deb8e5648e014c409302','MARKER_RETEST_EXACT_PACKAGE'
  if os.environ.get('SOKNA_F09_R22_RETEST')=='YES':
   assert comp['source']=='36c8ffc94e9d20569f50d9e6ba60f7cad3b301ce' and sha(shell)=='c4a23522df07eb8d99cf86f68a129bb79b8c5a5cea60904af80ca722f7ec914d','R22_RETEST_EXACT_PACKAGE'
  if os.environ.get('SOKNA_F09_RETAINED_CUT')=='YES':
   assert comp['source']=='7496e36017b08607c50d3a89ee2dc1644617aa59' and sha(shell)=='36a0eab9459c8c4b1d54fdb86700647705978f2215e5e3447b71a0b09154494d'
  if os.environ.get('SOKNA_F09_RUNTIME106_CUT')=='YES':
   assert comp['source']=='3757aada8a3254a188dba0fe55772c8a7cdcb3c5' and sha(shell)=='8c489d93265b45640a099789c83a7fd4d91b0aa5125e36151070d9bc82fdf545'
  expected_core='65e5ee48d21fc825497f9bad60338856034a0c6d4c8898a9d282cc2dd2725711' if F10_DUAL_ROOT else ('5e742874b484a28b4f845cfc331c981ad2cf09f815fd57573425197747138463' if os.environ.get('SOKNA_F09_R32_RETEST')=='YES' else ('105c8a93567ab830ca2a04d0a1d293fcaea7c320dabf10b2414f984414776469' if os.environ.get('SOKNA_F09_MARKER_RETEST')=='YES' or os.environ.get('SOKNA_F09_R22_RETEST')=='YES' else '72fbeda1b5734e082b6fb637ae01f88b66ab12b2519bb91182e507803ef43b1e'))
  assert comp['core_sha256']==expected_core
  assert comp['wrapper_sha256']=='bf3f80e5e2c0d1a92b4e3416c73840802c122277c6beae56aa157b48c044ace8'
  native=json.loads((shell.parent/'durable-evidence-qa.json').read_text(encoding='utf-8-sig'))
  assert native['status']=='PASS_F09_DURABLE_EVIDENCE_NATIVE_ONLY' and all(native['checks'].values())

 data=WINDOWS_DATA
 logs=data/'Installer'/'logs'
 userlogs=Path(os.environ['LOCALAPPDATA'])/'SOKNA'/'Installer'/'logs'
 log_roots=[logs,P(os.environ['ProgramData'])/'SOKNA'/'Installer'/'logs',userlogs]
 for candidate in P(os.environ['ProgramData']).glob('SOKNA*/Installer/logs'):
  if candidate not in log_roots:log_roots.append(candidate)
 log_roots=list(dict.fromkeys(log_roots))
 before_by_root={root:set(root.glob('*/install-result.json')) for root in log_roots}
 before=before_by_root[logs]
 if F09_CUSTOM:
  assert not WINDOWS_PROGRAM.exists() and not WINDOWS_DATA.exists()
  assert not (P(os.environ['ProgramFiles'])/'SOKNA Windows Services').exists(),'F09_DEFAULT_PROGRAM_ROOT_EXISTS'
  # Fresh hosted fixture only: persist the same machine-wide root contract
  # used by the real Print Agent; never redirect an existing operator agent.
  import winreg
  kpath=r'SOFTWARE\Sokna\Local\PrintWorker'
  try:
   with winreg.OpenKey(winreg.HKEY_LOCAL_MACHINE,kpath,0,winreg.KEY_READ|winreg.KEY_WOW64_64KEY):pass
  except FileNotFoundError:pass
  else:raise RuntimeError('F09_CUSTOM_PRINT_REGISTRY_ALREADY_EXISTS')
  with winreg.CreateKeyEx(winreg.HKEY_LOCAL_MACHINE,kpath,0,winreg.KEY_WRITE|winreg.KEY_WOW64_64KEY) as key:
   winreg.SetValueEx(key,'DataRoot',0,winreg.REG_SZ,str(WINDOWS_DATA/'print-worker'))
  WINDOWS_DATA.mkdir()
  subprocess.run(['icacls',str(WINDOWS_DATA),'/inheritance:r','/grant:r','*S-1-5-18:(OI)(CI)F','*S-1-5-32-544:(OI)(CI)F'],check=True,capture_output=True)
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
  custom_path_selected=False
  for i in range(12):
   if dash.exists(timeout=1):break
   if not wizard.exists(timeout=1):break
   w=wizard.wrapper_object()
   # Inno English default controls; preserve default install choices.
   buttons=[b for b in w.descendants() if b.class_name()=='TNewButton' and b.is_visible() and b.is_enabled()]
   actions=[b for b in buttons if b.window_text().replace('&','').strip() in ('Next >','Next','Install','Finish')]
   if len(actions)!=1:raise RuntimeError('INNO_WIZARD_ACTION_NOT_UNIQUE:'+str(len(actions)))
   if F09_CUSTOM:
    import win32gui,win32con
    default=str(P(os.environ['ProgramFiles'])/'SOKNA Windows Services')
    # Inno's directory input can be a TNewPathEdit rather than TNewEdit.
    # Match only the visible editable control containing the known fresh path.
    visible_edits=[e for e in w.descendants() if 'edit' in e.class_name().casefold() and e.is_visible() and e.is_enabled()]
    edits=[e for e in visible_edits if e.window_text().strip().rstrip('\\').casefold()==default.casefold()]
    if edits:
     assert len(edits)==1 and not custom_path_selected,'F09_CUSTOM_PROGRAM_EDIT_NOT_UNIQUE'
     win32gui.SendMessage(edits[0].handle,win32con.WM_SETTEXT,0,str(WINDOWS_PROGRAM))
     assert edits[0].window_text()==str(WINDOWS_PROGRAM),'F09_CUSTOM_PROGRAM_EDIT_READBACK'
     custom_path_selected=True
     print('F09_CUSTOM_PROGRAM_SELECTED',edits[0].class_name(),flush=True)
   b=actions[0]
   caption=b.window_text().replace('&','').strip()
   if F09_CUSTOM and caption=='Install':
    assert custom_path_selected,'F09_CUSTOM_PROGRAM_PATH_NOT_SELECTED'
   print('INNO_ACTION',caption,flush=True)
   b.click()
   if caption=='Finish':break
   if caption=='Install':
    wizard.child_window(title_re=r'^&?Finish',class_name='TNewButton').wait('exists visible enabled',timeout=180)
   else:time.sleep(1)
  dash.wait('exists ready',timeout=180)
  print('INTEGRATION_DASHBOARD_READY',flush=True)
  if F09_CUSTOM:
   assert custom_path_selected,'F09_CUSTOM_PROGRAM_PATH_NOT_SELECTED'
   pid=int(dash.wrapper_object().process_id())
   actual=subprocess.check_output(['powershell','-NoProfile','-NonInteractive','-Command',f"(Get-CimInstance Win32_Process -Filter 'ProcessId={pid}').ExecutablePath"],text=True).strip()
   assert actual and P(actual).resolve()==(WINDOWS_PROGRAM/'SoknaSetupUi.exe').resolve(),'F09_CUSTOM_DASHBOARD_ROOT_MISMATCH'
   assert not (P(os.environ['ProgramFiles'])/'SOKNA Windows Services').exists(),'F09_DEFAULT_PROGRAM_ROOT_CREATED'
   print('F09_CUSTOM_DASHBOARD_ROOT_VERIFIED',flush=True)
 except Exception:
  bootstrap_summary()
  classes=[]
  for window in safe_visible_windows():
   try:classes.append(window.class_name())
   except Exception:continue
  print('INTEGRATION_WINDOW_CLASSES',json.dumps(classes),flush=True)
  print('BOOTSTRAP_EXIT',proc.poll(),flush=True)
  raise
 bootstrap_summary()
 deadline=time.monotonic()+60
 ready=False
 while time.monotonic()<deadline:
  w=dash.wrapper_object()
  labels=[c.window_text() for c in w.descendants() if c.is_visible()]
  blocked='ادامه نصب ایمن نیست' in labels
  ready='برنامه تغییرات آماده است' in labels
  modal=False
  for x in safe_visible_windows(w.process_id()):
   try:
    if x.handle!=w.handle and x.process_id()==w.process_id():modal=True;break
   except Exception:continue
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
 if os.environ.get('SOKNA_F09_CUT_PRECOMMIT')=='YES':
  data.mkdir(exist_ok=True)
  sentinel=data/'qa-preexisting-data-preserve.bin'
  assert not sentinel.exists();sentinel.write_bytes(b'F09 synthetic preexisting data must survive')
 proceed.wrapper_object().post_message(0x00F5)
 if os.environ.get('SOKNA_F09_CUT_PRECOMMIT')=='YES':
  dash=f09_cut_initial_host(logs,dash,desktop,comp,shell,sentinel)
  # Retry through the normal installed Dashboard, no manual file placement.
  button=dash.child_window(title='نصب اجزای لازم')
  button.wait('exists visible enabled',timeout=120);button.wrapper_object().post_message(0x00F5)
  plan=desktop.window(title='برنامه نصب و به‌روزرسانی');plan.wait('exists ready',timeout=60)
  proceed=plan.child_window(title='اجرای برنامه');proceed.wait('exists visible enabled',timeout=30)
  proceed.wrapper_object().post_message(0x00F5)
 if os.environ.get('SOKNA_F09_CUT_COMMIT')=='YES':
  f09_cut_committed_host(logs,dash,desktop,comp,shell)
  return None
 result=desktop.window(title='نتیجه عملیات')
 failure=desktop.window(title='عملیات کامل نشد')
 deadline=time.monotonic()+600
 while time.monotonic()<deadline:
  if result.exists(timeout=1) and result.is_visible():break
  if failure.exists(timeout=1) and failure.is_visible():break
  time.sleep(1)
 rows=set()
 for root in log_roots:rows.update(set(root.glob('*/install-result.json'))-before_by_root.get(root,set()))
 if not rows:
  labels=[]
  try:
   if failure.exists(timeout=1) and failure.is_visible():
    labels=[x.window_text() for x in failure.wrapper_object().descendants() if x.is_visible() and x.window_text().strip()]
  except Exception:pass
  print('INSTALL_FAILURE_DIALOG_LABELS',json.dumps(labels[:40],ensure_ascii=True),flush=True)
  for root in log_roots:
   plans=sorted(root.glob('*/update-plan.json'),key=lambda x:x.stat().st_mtime)
   print('INSTALL_LOG_ROOT',root.name,'exists',root.exists(),'transactions',len(list(root.glob('*/wrapper-intent.json'))),'plans',len(plans),flush=True)
   for plan_path in plans[-2:]:
    try:
     plan_row=json.loads(plan_path.read_text(encoding='utf-8-sig'))
     print('INSTALL_PLAN_SUMMARY',plan_row.get('transaction_id'),plan_row.get('package_version'),flush=True)
     event_path=plan_path.parent/'system-events.jsonl'
     if event_path.exists():
      event_rows=[]
      for line in event_path.read_text(encoding='utf-8-sig').splitlines():
       if not line.strip():continue
       event=json.loads(line);detail=event.get('data') or {};raw=str(detail.get('error',''));code=raw.split(':',1)[0].strip()
       event_rows.append((event.get('event_name'),event.get('result'),event.get('component'),event.get('phase'),code if code.isascii() and code.isupper() and '_' in code else ''))
      print('INSTALL_EVENT_SUMMARY',json.dumps(event_rows[-30:],ensure_ascii=True),flush=True)
    except Exception as exc:print('INSTALL_LOG_PARSE_FAILED',type(exc).__name__,flush=True)
  bootstrap_summary()
  # A disposable runner may reproduce a pre-core refusal once using the
  # exact original plan and installed host to capture a symbolic reason.
  # This is diagnostic only; the original GUI failure remains a failure.
  if F10_DUAL_ROOT and os.environ.get('RUNNER_ENVIRONMENT')=='github-hosted':
   try:
    import re
    plans=sorted(userlogs.glob('*/update-plan.json'),key=lambda p:p.stat().st_mtime)
    if plans:
     pp=plans[-1];pr=json.loads(pp.read_text(encoding='utf-8-sig'));tx=pr['transaction_id']
     assert re.fullmatch(r'ins-[0-9]{8}T[0-9]{6}Z-[a-f0-9]{10}',tx)
     assert P(pr['install_root']).resolve()==WINDOWS_PROGRAM.resolve() and pr['package_version']==TARGET_VERSION
     sd=P(pr['data_root'])/'Installer'/'logs'/tx
     assert not sd.exists(),'DIAGNOSTIC_TRANSACTION_EXISTS'
     host=WINDOWS_PROGRAM/'SoknaSetupHost.exe'
     assert host.is_file()
     q=subprocess.run([str(host),'--plan-file',str(pp)],capture_output=True,timeout=90)
     combined=(q.stdout+q.stderr).decode('utf-8',errors='replace')
     codes=sorted(set(re.findall(r'\b(?:DATA_ROOT|INSTALL|LIFECYCLE|WINDOWS_OPERATION|RECOVERY|PAIRING)_[A-Z0-9_]{3,110}\b',combined)))
     evidence={'result':'DIAGNOSTIC_ONLY','exit_code':q.returncode,'codes':codes,'original_gui_failed':True,'production_authorized':False}
     (out/'f10-fresh-host-refusal.json').write_text(json.dumps(evidence,indent=2))
     print('F10_FRESH_HOST_REFUSAL '+json.dumps(evidence),flush=True)
   except Exception as exc:print('F10_FRESH_HOST_DIAGNOSTIC_FAILED',type(exc).__name__,flush=True)
  raise AssertionError('INSTALL_RESULT_MISSING')
 receipt_path=max(rows,key=lambda x:x.stat().st_mtime)
 receipt=json.loads(receipt_path.read_text(encoding='utf-8-sig'))
 global ACTUAL_DATA_ROOT,ACTUAL_PRINT_DATA_ROOT
 plan_path=receipt_path.parent/'update-plan.json'
 assert plan_path.exists(),'C82_INSTALL_PLAN_MISSING'
 plan_row=json.loads(plan_path.read_text(encoding='utf-8-sig'))
 data_value=plan_row.get('data_root') or receipt.get('data_root')
 print_value=plan_row.get('print_data_root') or receipt.get('print_data_root')
 assert data_value and print_value,'C82_INSTALL_ROOT_BINDINGS_MISSING'
 ACTUAL_DATA_ROOT=P(data_value).resolve()
 ACTUAL_PRINT_DATA_ROOT=P(print_value).resolve()
 print('C82_ACTUAL_DATA_ROOT',ACTUAL_DATA_ROOT.name,flush=True)
 print('C82_ACTUAL_PRINT_DATA_ROOT',ACTUAL_PRINT_DATA_ROOT.name,flush=True)
 print('INTEGRATION_LIFECYCLE_STATUS',receipt.get('status'),receipt.get('exit_code'),receipt.get('failed_component'),receipt.get('failed_phase'),flush=True)
 events=[json.loads(line) for line in (receipt_path.parent/'system-events.jsonl').read_text(encoding='utf-8-sig').splitlines() if line.strip()]
 print('INTEGRATION_LIFECYCLE_EVENTS',json.dumps([(e.get('event_name'),e.get('result'),e.get('component'),e.get('phase')) for e in events],ensure_ascii=True),flush=True)
 if receipt.get('status')!='completed':
  # Only stable symbolic error codes, never arbitrary exception text or paths.
  errors=[]
  for event in events:
   if event.get('result')!='failed':continue
   code=str((event.get('data') or {}).get('error','')).split(':',1)[0].strip()
   if code.isascii() and code.isidentifier() and code.isupper() and 4<=len(code)<=100:errors.append(code)
  print('INTEGRATION_LIFECYCLE_ERROR_CODES',json.dumps(errors),flush=True)
 assert receipt['status']=='completed' and receipt['exit_code']==0,'LIFECYCLE_NOT_COMPLETED'
 assert result.exists(timeout=1) and result.is_visible(),'SUCCESS_RESULT_DIALOG_MISSING'
 actions={x['component_id']:x['action'] for x in receipt['components']}
 assert actions=={x:'INSTALL' for x in ('runtime','print-agent','maintenance','maintenance-update-engine','maintenance-recovery-console')},'NOT_ALL_FIRST_INSTALL'
 initial=[e for e in events if e.get('event_name')=='recovery_initial_provision_completed' and e.get('result')=='completed']
 assert len(initial)==1 and initial[0]['data']['existing_recovery_mutation'] is False,'FIRST_RECOVERY_PROVISION_UNVERIFIED'
 assert initial[0]['data']['after_sha256']=='9de81a7d36470692249967dd92dcdad9dc2d45ccf8c41e32f60a12f1f19f2024'
 installroot=WINDOWS_PROGRAM
 pins=json.loads((shell.parent/'payload-manifest.json').read_text(encoding='utf-8-sig'))
 mapping={r['path']:r['sha256'] for r in pins['files']}
 for name in ('SoknaSetupUi.exe','SoknaSetupHost.exe','recovery-pairing-bridge.php','pair-windows-services.ps1','setup-windows-components-core-v5.ps1','setup-windows-components-v4.ps1'):
  assert sha(installroot/name)==mapping[name],'C82_INSTALLED_SHELL_HASH'
 components=json.loads((shell.parent/'windows-services-component-manifest-v2.json').read_text(encoding='utf-8-sig'))
 for item in components['components']:
  assert sha(installroot/item['installed_primary'])==mapping[item['payload_primary']],'C82_COMPONENT_HASH'
 if DURABLE_INSTALL_ONLY:
  txdir=receipt_path.parent
  def load(name):return json.loads((txdir/name).read_text(encoding='utf-8-sig'))
  tx=txdir.name
  plan_sha=sha(txdir/'update-plan.json')
  w=load('wrapper-intent.json');c=load('core-intent.json');commit=load('state-commit-intent.json')
  assert all(x['transaction_id']==tx and x['correlation_id']==receipt['correlation_id'] for x in (w,c,commit))
  assert w['plan_sha256']==c['plan_sha256']==plan_sha and w['core_sha256']==comp['core_sha256']
  assert w['legacy_snapshot'] is None and c['old_state_exists'] is False and c['first_recovery_provision'] is True
  assert P(c['install_root']).resolve()==WINDOWS_PROGRAM and P(c['data_root']).resolve()==WINDOWS_DATA
  ids=['recovery-initial','runtime','print-agent','maintenance']
  for sequence,name in enumerate(ids):
   snap=load('rollback/'+name+'.snapshot.json')
   assert snap['format']=='sokna-windows-component-snapshot-v1' and snap['transaction_id']==tx and snap['sequence']==sequence and snap['component_id']==name
   assert snap['existed'] is False and snap['was_installed'] is False and snap['tree']=={'exists':False,'rows':[]}
   assert P(snap['root']).resolve().is_relative_to(WINDOWS_PROGRAM) and P(snap['backup']).resolve()==txdir/'rollback'/name
  for name in ('recovery-initial-intent.json','maintenance-copy-intent.json'):
   stage=load(name)
   assert stage['transaction_id']==tx and P(stage['stage']).resolve().is_relative_to(WINDOWS_PROGRAM) and P(stage['target']).resolve().is_relative_to(WINDOWS_PROGRAM)
   assert stage['source_tree']['exists'] is True and stage['source_tree']['rows']
  assert commit['target_sha256']==sha(txdir/'rollback/windows-services-state.target.json')==sha(WINDOWS_DATA/'setup/windows-services-state.json')
  assert load('wrapper-core-exited.json')['exit_code']==0 and load('legacy-retirement-completed.json')['completed'] is True
  verified=[e for e in events if e.get('event_name')=='powershell_lifecycle_completed']
  assert len(verified)==1 and verified[0]['data']['receipt_verified'] is True
  env=dict(os.environ,SOKNA_TEST_TX=str(txdir))
  native=P(os.environ['SystemRoot'])/'System32/WindowsPowerShell/v1.0/powershell.exe'
  env['PSModulePath']=str(native.parent/'Modules')
  command="$ErrorActionPreference='Stop'; $a=[IO.Directory]::GetAccessControl($env:SOKNA_TEST_TX,[Security.AccessControl.AccessControlSections]'Owner,Access'); $trusted=@([Security.Principal.WindowsIdentity]::GetCurrent().User.Value,'S-1-5-18','S-1-5-32-544'); if(-not$a.AreAccessRulesProtected-or-not$a.AreAccessRulesCanonical-or$a.GetOwner([Security.Principal.SecurityIdentifier]).Value-notin$trusted-or@($a.GetAccessRules($true,$true,[Security.Principal.SecurityIdentifier])|Where-Object{$_.AccessControlType-eq'Allow'-and$_.IdentityReference.Value-notin$trusted}).Count){throw 'TRANSACTION_ACL'}; 'PRIVATE'"
  assert subprocess.check_output([str(native),'-NoProfile','-NonInteractive','-Command',command],env=env,text=True,timeout=30).strip()=='PRIVATE'
  (out/'f09-durable-install-receipt.json').write_text(json.dumps({'status':'PASS_F09_EXACT_PACKED_DURABLE_INSTALL','source':comp['source'],'installer_sha256':sha(shell),'core_sha256':comp['core_sha256'],'wrapper_sha256':comp['wrapper_sha256'],'custom_roots':F09_CUSTOM,'four_snapshot_intents':True,'exact_plan_and_target_state':True,'private_transaction_acl':True,'wrapper_and_core_receipts_verified':True,'actual_lifecycle_cut_recovery':False,'production_authorized':False},indent=2))
  print('PASS_F09_EXACT_PACKED_DURABLE_INSTALL',F09_CUSTOM,flush=True)
  if os.environ.get('SOKNA_F09_CUT_PRECOMMIT')=='YES':
   pre=out/'f09-precommit-cut-receipt.json'
   evidence=json.loads(pre.read_text());evidence['checks']['normal_dashboard_retry_completed']=True
   assert sentinel.read_bytes()==b'F09 synthetic preexisting data must survive'
   evidence['checks']['preexisting_data_preserved_after_retry']=True
   evidence['status']='PASS_F09_ACTUAL_PRECOMMIT_CUT_AND_RETRY'
   pre.write_text(json.dumps(evidence,indent=2))
   print('PASS_F09_ACTUAL_PRECOMMIT_CUT_AND_RETRY',json.dumps(evidence['checks']),flush=True)
 result.wrapper_object().close()
 dash.wrapper_object().close()
 (out/'c82-exact-install.json').write_text(json.dumps({'status':'PASS_EXACT_C81_NORMAL_INSTALL','installer_sha256':sha(shell),'component_actions':actions,'installed_shell_and_five_components_verified':True,'production_authorized':False},indent=2))
 return installroot/'SoknaSetupUi.exe'
def f09_cut_initial_host(logs,dash,desktop,comp,shell,sentinel):
 # Real installed Host -> wrapper -> core. Only these exact processes on a
 # disposable runner are interrupted. No production fault flag exists.
 import time,psutil,winreg
 assert DURABLE_INSTALL_ONLY and os.environ.get('RUNNER_ENVIRONMENT')=='github-hosted'
 assert not (WINDOWS_DATA/'setup/windows-services-state.json').exists()
 host_exe=WINDOWS_PROGRAM/'SoknaSetupHost.exe';ui=WINDOWS_PROGRAM/'SoknaSetupUi.exe'
 state=WINDOWS_DATA/'setup/windows-services-state.json'
 txdir=None;host=None;wrapper=None;core=None
 deadline=time.monotonic()+120
 while time.monotonic()<deadline:
  intents=list(logs.glob('ins-*/wrapper-intent.json'))
  if len(intents)==1:
   txdir=intents[0].parent
   rows=[]
   for line in (txdir/'system-events.jsonl').read_text(encoding='utf-8-sig').splitlines():
    try:rows.append(json.loads(line))
    except ValueError:pass
   starts=[x for x in rows if x.get('event_name')=='setup_host_started']
   if len(starts)==1:
    host=psutil.Process(int(starts[0]['data']['process_id']))
    assert P(host.exe()).resolve()==host_exe.resolve()
    # Check exact paths AND the direct parent/child relation. No arbitrary
    # PowerShell process is terminated by name.
    for child in host.children():
     try:
      cmd=child.cmdline()
      if any(P(x).name.casefold()=='setup-windows-components-v4.ps1' for x in cmd) and str(txdir/'update-plan.json') in cmd:
       assert P(child.exe()).name.casefold()=='powershell.exe'
       wrapper=child
       for sub in child.children():
        argv=sub.cmdline()
        if any(P(x).name.casefold()=='setup-windows-components-core-v5.ps1' for x in argv) and str(txdir/'update-plan.json') in argv:
         assert P(sub.exe()).name.casefold()=='powershell.exe'
         core=sub
     except (psutil.NoSuchProcess,psutil.AccessDenied):pass
    if core is not None:break
  time.sleep(.025)
 assert txdir is not None and host is not None and wrapper is not None and core is not None,'F09_PRECOMMIT_PROCESSES_UNVERIFIED'
 boundary=txdir/'rollback'/('print-agent.snapshot.json' if F09_CUSTOM else 'runtime.snapshot.json')
 deadline=time.monotonic()+60
 while time.monotonic()<deadline and not boundary.exists():
  assert core.is_running() and not state.exists(),'F09_PRECOMMIT_BOUNDARY_MISSED'
  time.sleep(.005)
 assert boundary.exists() and not state.exists(),'F09_PRECOMMIT_SNAPSHOT_NOT_REACHED'
 core.suspend()
 try:
  wrapper.suspend();host.suspend()
  assert not state.exists() and not (txdir/'state-commit-intent.json').exists() and not (txdir/'install-result.json').exists(),'F09_PRECOMMIT_ALREADY_COMMITTED'
  assert (WINDOWS_PROGRAM/'Maintenance/Recovery/SoknaMaintenanceRecoveryConsole.exe').exists(),'F09_PRECOMMIT_NO_ACTUAL_MUTATION'
  assert not (WINDOWS_DATA/'Maintenance').exists(),'F09_PRECOMMIT_LATE_DATA_MUTATION'
  # Only the three verified processes; stop the old GUI separately below.
  host.kill();wrapper.kill();core.kill()
  for p in (host,wrapper,core):p.wait(timeout=20)
 finally:
  for p in (core,wrapper,host):
   try:
    if p.is_running():p.resume()
   except psutil.NoSuchProcess:pass
 print('F09_ACTUAL_PRECOMMIT_CORE_CUT',boundary.name,flush=True)
 pid=int(dash.wrapper_object().process_id());old=psutil.Process(pid)
 assert P(old.exe()).resolve()==ui.resolve();old.kill();old.wait(timeout=20)
 # Let any already launched transient SCM utility settle. No forced kill
 # outside the exact Host/wrapper/core/GUI process identities.
 time.sleep(2)
 assert not state.exists() and not (txdir/'install-result.json').exists()
 saved={p.relative_to(txdir).as_posix():p.read_bytes() for p in [txdir/'update-plan.json',txdir/'wrapper-intent.json',txdir/'core-intent.json',*sorted((txdir/'rollback').glob('*.snapshot.json'))]}
 old_events=(txdir/'system-events.jsonl').read_bytes()
 probe=tmp/'f09-precommit-probe';probe.mkdir();shutil.copy2(host_exe,probe/host_exe.name)
 def inspect(expected):
  p=subprocess.run([str(probe/host_exe.name),'--inspect-installation',str(WINDOWS_PROGRAM),'admit'],capture_output=True,timeout=120)
  r=json.loads((probe/'sokna-admission.json').read_text(encoding='utf-8-sig'))
  print('F09_PRECOMMIT_ADMISSION',r['code'],[x for x in r['evidence'] if x.startswith('INSTALL_INITIAL_')],flush=True)
  assert r['code']==expected and p.returncode==(0 if expected=='OK' else 64),'F09_PRECOMMIT_ADMISSION_UNEXPECTED'
  return r
 def rollback():
  p=subprocess.run([str(host_exe),'--rollback-interrupted-initial-install',str(WINDOWS_PROGRAM)],capture_output=True,timeout=330)
  print('F09_PRECOMMIT_HOST_EXIT',p.returncode,flush=True)
  return p.returncode
 # Unknown content must not be deleted even though it is in a new program
 # directory. Also tamper with a protected immutable snapshot in the fixture.
 unknown=WINDOWS_PROGRAM/'Maintenance/Recovery/qa-unrelated-file.bin'
 assert not unknown.exists()
 unknown.write_bytes(b'F09 unrelated synthetic file')
 try:
  inspect('INSTALL_INTERRUPTED_TRANSACTION')
  assert rollback()!=0 and unknown.read_bytes()==b'F09 unrelated synthetic file' and not state.exists()
 finally:unknown.unlink()
 snapshot=txdir/'rollback/recovery-initial.snapshot.json';original=snapshot.read_bytes()
 try:
  row=json.loads(original.decode('utf-8-sig'));row['existed']=True;snapshot.write_text(json.dumps(row),encoding='utf-8')
  inspect('INSTALL_INTERRUPTED_TRANSACTION')
  assert rollback()!=0 and not state.exists()
 finally:snapshot.write_bytes(original)
 # Exercise actual interrupted-copy bytes as a distinct synthetic control.
 # The original failure itself was a real process cut; do not claim that it
 # happened to land inside an individual file copy.
 partial=WINDOWS_PROGRAM/'Maintenance/Recovery/SoknaMaintenanceRecoveryConsole.exe'
 original_size=partial.stat().st_size
 with partial.open('r+b') as f:f.truncate(original_size//2)
 assert partial.stat().st_size<original_size
 inspect('INSTALL_INITIAL_ROLLBACK_AVAILABLE')
 proc=subprocess.Popen([str(ui)])
 try:
  d=desktop.window(title='سکنا | مدیریت سرویس‌های ویندوز',process=proc.pid);d.wait('exists ready',timeout=120)
  btn=d.child_window(title='بازگشت نصب نیمه‌تمام');btn.wait('exists visible enabled',timeout=120);btn.wrapper_object().post_message(0x00F5)
  c=desktop.window(title='بازگشت نصب نیمه‌تمام',process=proc.pid);c.wait('exists ready',timeout=30)
  yes=c.child_window(control_id=6);yes.wait('exists enabled',timeout=30);yes.wrapper_object().post_message(0x00F5)
  deadline=time.monotonic()+300;ack=False
  while time.monotonic()<deadline:
   for w in desktop.windows(process=proc.pid):
    if not w.is_visible() or w.window_text()!='بازگشت نصب نیمه‌تمام' or w.class_name()!='#32770':continue
    children=w.descendants()
    if not any('نصب نیمه‌تمام به وضعیت پیش از نصب اجزا بازگشت.' in x.window_text() for x in children):continue
    buttons=[x for x in children if x.class_name()=='Button' and x.is_visible() and x.is_enabled()]
    if len(buttons)!=1:continue
    buttons[0].post_message(0x00F5);ack=True;break
   if ack:break
   time.sleep(.25)
  assert ack,'F09_PRECOMMIT_GUI_ROLLBACK_FAILED'
 except:
  if proc.poll() is None:proc.terminate();proc.wait(timeout=20)
  raise
 receipt=txdir/'initial-rollback-reconciled.json'
 assert receipt.exists() and not state.exists()
 r=json.loads(receipt.read_text(encoding='utf-8-sig'));assert r['rollback_complete'] is True and r['original_host_exit_unknown'] is True
 assert all(not (WINDOWS_PROGRAM/x).exists() for x in ('Runtime','PrintAgent','Maintenance'))
 for name in ('SoknaRuntime','SoknaPrintWorker','SoknaMaintenanceSupervisor'):
  try:
   with winreg.OpenKey(winreg.HKEY_LOCAL_MACHINE,r'SYSTEM\CurrentControlSet\Services'+'\\'+name):pass
  except FileNotFoundError:continue
  raise RuntimeError('F09_PRECOMMIT_SERVICE_RETAINED')
 assert sentinel.read_bytes()==b'F09 synthetic preexisting data must survive'
 assert all((txdir/path).read_bytes()==value for path,value in saved.items()) and (txdir/'system-events.jsonl').read_bytes().startswith(old_events)
 assert inspect('OK')['existing'] is False
 before=receipt.read_bytes();assert rollback()!=0 and receipt.read_bytes()==before
 checks={'actual_core_wrapper_host_cut_before_commit':True,'unknown_program_file_refused':True,'tampered_snapshot_refused':True,'synthetic_partial_payload_prefix_recovered':True,'native_dashboard_reused_rollback':True,'program_roots_and_scm_returned_to_absence':True,'original_plan_and_snapshots_preserved':True,'preexisting_data_preserved':True,'repeat_rollback_refused':True}
 (out/'f09-precommit-cut-receipt.json').write_text(json.dumps({'status':'PASS_F09_PRECOMMIT_ROLLBACK_BEFORE_RETRY','source':comp['source'],'installer_sha256':sha(shell),'custom_roots':F09_CUSTOM,'checks':checks,'retained_upgrade_cut_recovery':False,'actual_power_loss':False,'production_authorized':False},indent=2))
 print('PASS_F09_PRECOMMIT_ROLLBACK_BEFORE_RETRY',json.dumps(checks),flush=True)
 return d

def f09_cut_committed_host(logs,dash,desktop,comp,shell,retained=None):
 # Actual packed Host is suspended after it has launched its actual wrapper.
 # The actual core and wrapper complete; Host is then killed before its
 # final receipt event. No production fault-injection flag is added.
 import ctypes,time,winreg
 from ctypes import wintypes
 assert DURABLE_INSTALL_ONLY and os.environ.get('RUNNER_ENVIRONMENT')=='github-hosted'
 state=WINDOWS_DATA/'setup/windows-services-state.json'
 host=WINDOWS_PROGRAM/'SoknaSetupHost.exe'
 native=P(os.environ['SystemRoot'])/'System32/WindowsPowerShell/v1.0/powershell.exe'
 k32=ctypes.WinDLL('kernel32',use_last_error=True);nt=ctypes.WinDLL('ntdll')
 k32.OpenProcess.argtypes=[wintypes.DWORD,wintypes.BOOL,wintypes.DWORD];k32.OpenProcess.restype=wintypes.HANDLE
 k32.QueryFullProcessImageNameW.argtypes=[wintypes.HANDLE,wintypes.DWORD,wintypes.LPWSTR,ctypes.POINTER(wintypes.DWORD)];k32.QueryFullProcessImageNameW.restype=wintypes.BOOL
 k32.TerminateProcess.argtypes=[wintypes.HANDLE,wintypes.UINT];k32.TerminateProcess.restype=wintypes.BOOL
 k32.WaitForSingleObject.argtypes=[wintypes.HANDLE,wintypes.DWORD];k32.WaitForSingleObject.restype=wintypes.DWORD
 k32.CloseHandle.argtypes=[wintypes.HANDLE];k32.CloseHandle.restype=wintypes.BOOL
 nt.NtSuspendProcess.argtypes=[wintypes.HANDLE];nt.NtSuspendProcess.restype=ctypes.c_long
 nt.NtResumeProcess.argtypes=[wintypes.HANDLE];nt.NtResumeProcess.restype=ctypes.c_long
 def events(txdir):
  # A writer can be between appends; ignore an incomplete last line only
  # during the live polling stage, never during final receipt verification.
  rows=[]
  for line in (txdir/'system-events.jsonl').read_text(encoding='utf-8-sig',errors='strict').splitlines():
   if not line.strip():continue
   try:rows.append(json.loads(line))
   except ValueError:pass
  return rows
 def process_handle(pid,expected):
  h=k32.OpenProcess(0x00100000|0x1000|0x0800|0x0001,False,pid)
  assert h,'F09_CUT_OPEN_PROCESS'
  buf=ctypes.create_unicode_buffer(32768);n=wintypes.DWORD(len(buf))
  assert k32.QueryFullProcessImageNameW(h,0,buf,ctypes.byref(n)) and P(buf.value).resolve()==expected.resolve(),'F09_CUT_PROCESS_IDENTITY'
  return h
 deadline=time.monotonic()+120
 txdir=None
 while time.monotonic()<deadline:
  intents=[p for p in logs.glob('ins-*/wrapper-intent.json') if retained is None or p not in retained['old_tx']]
  if len(intents)==1:
   txdir=intents[0].parent;break
  time.sleep(.05)
 assert txdir is not None,'F09_CUT_WRAPPER_NOT_STARTED'
 rows=events(txdir)
 started=[e for e in rows if e.get('event_name')=='setup_host_started']
 assert len(started)==1 and (not state.exists() if retained is None else state.read_bytes()==retained['state']),'F09_CUT_HOST_BOUNDARY_MISSED'
 pid=int(started[0]['data']['process_id'])
 h=process_handle(pid,host)
 suspended=False;killed=False
 try:
  assert nt.NtSuspendProcess(h)==0,'F09_CUT_SUSPEND_FAILED';suspended=True
  print('F09_ACTUAL_HOST_SUSPENDED',flush=True)
  result=txdir/'install-result.json'
  deadline=time.monotonic()+480
  while time.monotonic()<deadline:
   if result.exists() and state.exists():
    try:
     final=json.loads(result.read_text(encoding='utf-8-sig'))
     if final.get('status')=='completed' and final.get('post_install_local_adoption',{}).get('windows_components_committed') is True:break
    except ValueError:pass
   time.sleep(.2)
  else:raise RuntimeError('F09_CUT_CORE_WRAPPER_NOT_COMPLETED')
  env=dict(os.environ,SOKNA_CUT_PLAN=str(txdir/'update-plan.json'));env['PSModulePath']=str(native.parent/'Modules')
  command="$ErrorActionPreference='Stop'; $p=@(Get-CimInstance Win32_Process -Filter \"Name='powershell.exe' OR Name='pwsh.exe'\" | Where-Object { $_.ProcessId -ne $PID -and $_.CommandLine -and $_.CommandLine.IndexOf($env:SOKNA_CUT_PLAN,[StringComparison]::OrdinalIgnoreCase)-ge0 }); if($p.Count){'ACTIVE'}else{'DONE'}"
  deadline=time.monotonic()+60
  while time.monotonic()<deadline:
   if subprocess.check_output([str(native),'-NoProfile','-NonInteractive','-Command',command],env=env,text=True,timeout=20).strip()=='DONE':break
   time.sleep(.5)
  else:raise RuntimeError('F09_CUT_WRAPPER_STILL_ACTIVE')
  assert not any(e.get('event_name')=='powershell_lifecycle_completed' for e in events(txdir))
  assert k32.TerminateProcess(h,197) and k32.WaitForSingleObject(h,20000)==0,'F09_CUT_TERMINATE_FAILED'
  killed=True
  print('F09_ACTUAL_HOST_KILLED_AFTER_COMMIT',flush=True)
 finally:
  if suspended and not killed:nt.NtResumeProcess(h)
  k32.CloseHandle(h)
 # The old Dashboard may display the killed Host's failure. Terminate
 # only that exact disposable GUI, not SCM services or other processes.
 ui=WINDOWS_PROGRAM/'SoknaSetupUi.exe'
 dh=process_handle(dash.wrapper_object().process_id(),ui)
 try:
  assert k32.TerminateProcess(dh,198) and k32.WaitForSingleObject(dh,20000)==0
 finally:k32.CloseHandle(dh)
 original_state=state.read_bytes()
 original_result=result.read_bytes()
 original_events=(txdir/'system-events.jsonl').read_bytes()
 assert original_state==(txdir/'rollback/windows-services-state.target.json').read_bytes()
 assert not any(e.get('event_name')=='powershell_lifecycle_completed' for e in events(txdir))
 witness=txdir/'host-reconciled.json';assert not witness.exists()
 probe=tmp/'f09-cut-probe';probe.mkdir();shutil.copy2(host,probe/host.name)
 def inspect(expected):
  p=subprocess.run([str(probe/host.name),'--inspect-installation',str(WINDOWS_PROGRAM),'admit'],capture_output=True,timeout=120)
  r=json.loads((probe/'sokna-admission.json').read_text(encoding='utf-8-sig'))
  print('F09_CUT_ADMISSION',r['code'],[x for x in r['evidence'] if x.startswith('INSTALL_')],flush=True)
  assert r['code']==expected and p.returncode==(0 if expected=='OK' else 64)
  return r
 def reconcile():
  p=subprocess.run([str(host),'--reconcile-install-commit',str(WINDOWS_PROGRAM)],capture_output=True,timeout=120)
  print('F09_CUT_RECONCILE_EXIT',p.returncode,flush=True)
  return p.returncode
 def scm():
  rows={}
  for n in ('SoknaRuntime','SoknaPrintWorker','SoknaMaintenanceSupervisor'):
   with winreg.OpenKey(winreg.HKEY_LOCAL_MACHINE,r'SYSTEM\CurrentControlSet\Services'+'\\'+n) as key:
    row={}
    for field in ('ImagePath','Start','ObjectName','DelayedAutoStart'):
     try:row[field]=winreg.QueryValueEx(key,field)
     except FileNotFoundError:row[field]=None
    rows[n]=row
  return rows
 before_scm=scm()
 installed=json.loads((WINDOWS_PROGRAM/'windows-services-component-manifest-v2.json').read_text(encoding='utf-8-sig'))
 hashes={x['installed_primary']:sha(WINDOWS_PROGRAM/x['installed_primary']) for x in installed['components']}
 checks={'actual_host_suspended_and_killed':True,'actual_core_and_wrapper_completed':True}
 try:
  result.write_bytes(original_result.replace(b'"completed"',b'"failed"',1))
  assert result.read_bytes()!=original_result
  inspect('INSTALL_COMMIT_UNVERIFIED')
  assert reconcile()!=0 and not witness.exists()
 finally:result.write_bytes(original_result)
 checks['contradictory_result_refused']=True
 inspect('INSTALL_COMMIT_RECONCILABLE')
 # Reuse actual UI, including operator confirmation and result dialog.
 proc=subprocess.Popen([str(ui)])
 try:
  d=desktop.window(title='سکنا | مدیریت سرویس‌های ویندوز',process=proc.pid)
  d.wait('exists ready',timeout=120)
  btn=d.child_window(title='تکمیل تأیید تراکنش');btn.wait('exists visible enabled',timeout=120);btn.wrapper_object().post_message(0x00F5)
  c=desktop.window(title='تکمیل تأیید تراکنش',process=proc.pid);c.wait('exists ready',timeout=30)
  y=c.child_window(control_id=6);y.wait('exists enabled',timeout=30);y.wrapper_object().post_message(0x00F5)
  deadline=time.monotonic()+180;ack=False
  while time.monotonic()<deadline:
   for w in desktop.windows(process=proc.pid):
    if not w.is_visible() or w.window_text()!='تکمیل تأیید تراکنش' or w.class_name()!='#32770':continue
    children=w.descendants()
    if not any('تأیید نهایی همان تراکنش بدون تغییر سرویس یا فایل ثبت شد.' in x.window_text() for x in children):continue
    buttons=[x for x in children if x.class_name()=='Button' and x.is_visible() and x.is_enabled()]
    if len(buttons)!=1:continue
    buttons[0].post_message(0x00F5);ack=True;break
   if ack:break
   time.sleep(.25)
  assert ack and witness.exists(),'F09_CUT_GUI_RECONCILE_FAILED'
 finally:
  if proc.poll() is None:proc.terminate();proc.wait(timeout=20)
 inspect('OK')
 checks['native_dashboard_reconciled_actual_cut']=True
 r=json.loads(witness.read_text(encoding='utf-8-sig'))
 assert r['receipt_verified'] is True and r['original_host_exit_unknown'] is True and r['result_sha256']==sha(result) and r['state_sha256']==sha(state)
 before=witness.read_bytes()
 assert reconcile()!=0 and witness.read_bytes()==before
 assert state.read_bytes()==original_state and result.read_bytes()==original_result and (txdir/'system-events.jsonl').read_bytes()==original_events
 assert scm()==before_scm and all(sha(WINDOWS_PROGRAM/n)==h for n,h in hashes.items())
 checks['original_state_result_events_and_services_unchanged']=True
 checks['idempotent_refusal_no_receipt_overwrite']=True
 if retained is None:
  # Same recovered initial transaction remains the exact marker authority.
  state.unlink()
  inspect('INSTALL_STATE_RECOVERABLE')
  p=subprocess.run([str(host),'--restore-install-state',str(WINDOWS_PROGRAM)],capture_output=True,timeout=120)
  assert p.returncode==0 and state.read_bytes()==original_state
  inspect('OK')
  checks['subsequent_exact_marker_restore']=True
  status='PASS_F09_ACTUAL_POSTCOMMIT_HOST_CUT'
 else:
  prior=json.loads(retained['state'].decode('utf-8-sig'));now=json.loads(original_state.decode('utf-8-sig'))
  assert now['paired'] is True and now['transaction_id']!=prior['transaction_id']
  for key in ('local_base_url','paired_at_utc','pairing_lifecycle','pairing_phase','last_pairing_id','print_data_root'):
   assert now.get(key)==prior.get(key),'F09_RETAINED_COMMIT_IDENTITY_CHANGED'
  assert (txdir/'rollback/windows-services-state.before.json').read_bytes()==retained['state']
  assert all(sha(P(p))==h for p,h in retained['credentials'].items())
  assert retained['witness_path'].read_bytes()==retained['witness']
  assert retained['sentinel'].read_bytes()==b'F09 synthetic retained commit data'
  assert (retained['ticket']['exchange'],retained['ticket']['confirm'])==retained['pair_counts']
  assert inspect('OK')['paired'] is True
  checks['prior_pairing_and_credentials_preserved']=True
  checks['exact_prior_and_committed_markers_preserved']=True
  status='PASS_F09_ACTUAL_RETAINED_POSTCOMMIT_HOST_CUT'
 (out/'f09-postcommit-cut-receipt.json').write_text(json.dumps({'status':status,'source':comp['source'],'installer_sha256':sha(shell),'custom_roots':F09_CUSTOM,'checks':checks,'retained_paired_repair':retained is not None,'actual_local_business_db':False,'precommit_partial_rollback':False,'actual_power_loss':False,'production_authorized':False},indent=2))
 print(status,json.dumps(checks),flush=True)

def f09_initial_marker_recovery(exe):
 # Exact installed package only; every mutation is confined to a fresh
 # synthetic hosted fixture. No real installation or business data.
 import time,winreg
 from pywinauto import Desktop
 assert DURABLE_INSTALL_ONLY and os.environ.get('RUNNER_ENVIRONMENT')=='github-hosted'
 assert exe.resolve()==(WINDOWS_PROGRAM/'SoknaSetupUi.exe').resolve()
 state=WINDOWS_DATA/'setup/windows-services-state.json'
 before=state.read_bytes()
 doc=json.loads(before.decode('utf-8-sig'))
 assert doc['paired'] is False
 txdir=WINDOWS_DATA/'Installer/logs'/doc['transaction_id']
 saved=txdir/'rollback/windows-services-state.target.json'
 assert saved.read_bytes()==before
 host=WINDOWS_PROGRAM/'SoknaSetupHost.exe'
 native=P(os.environ['SystemRoot'])/'System32/WindowsPowerShell/v1.0/powershell.exe'
 # An extracted copy exercises exactly the same read-only Inno admission.
 probe=tmp/'f09-marker-readonly-host';probe.mkdir()
 shutil.copy2(host,probe/host.name)
 def inspect(expected):
  p=subprocess.run([str(probe/host.name),'--inspect-installation',str(WINDOWS_PROGRAM),'admit'],capture_output=True,timeout=120)
  result=json.loads((probe/'sokna-admission.json').read_text(encoding='utf-8-sig'))
  print('F09_MARKER_ADMISSION',result['code'],[x for x in result['evidence'] if x.startswith('INSTALL_INITIAL_STATE_PROOF_')],flush=True)
  assert result['code']==expected and p.returncode==(0 if expected=='OK' else 64),'F09_MARKER_ADMISSION_UNEXPECTED'
  return result
 def restore():
  p=subprocess.run([str(host),'--restore-install-state',str(WINDOWS_PROGRAM)],capture_output=True,timeout=120)
  print('F09_MARKER_HOST_EXIT',p.returncode,flush=True)
  return p.returncode
 def scm():
  result={}
  for name in ('SoknaRuntime','SoknaPrintWorker','SoknaMaintenanceSupervisor'):
   with winreg.OpenKey(winreg.HKEY_LOCAL_MACHINE,r'SYSTEM\CurrentControlSet\Services'+'\\'+name) as k:
    vals={}
    for field in ('ImagePath','Start','ObjectName','DelayedAutoStart'):
     try:vals[field]=winreg.QueryValueEx(k,field)
     except FileNotFoundError:vals[field]=None
    result[name]=vals
  return result
 before_scm=scm()
 payload=json.loads((WINDOWS_PROGRAM/'payload-manifest.json').read_text(encoding='utf-8-sig'))
 pins={row['path']:row['sha256'] for row in payload['files']}
 checks={}
 # Existing marker must never be replaced, even by an identical witness.
 assert restore()!=0 and state.read_bytes()==before
 checks['existing_marker_not_overwritten']=True
 state.unlink()
 # Tamper with the exact committed state evidence. It remains invalid even
 # if the JSON is syntactically valid and the altered field is whitespace.
 try:
  saved.write_bytes(before+b' ')
  inspect('INSTALL_STATE_MISSING_WITH_EVIDENCE')
  assert restore()!=0 and not state.exists()
 finally:saved.write_bytes(before)
 checks['tampered_target_refused']=True
 # Credential witness is synthetic only. No pairing or token rotation.
 cred=WINDOWS_DATA/'runtime/runtime-token.private'
 assert not cred.exists()
 cred.parent.mkdir(parents=True,exist_ok=True)
 try:
  cred.write_bytes(b'F09 synthetic non-credential evidence')
  inspect('INSTALL_STATE_MISSING_WITH_EVIDENCE')
  assert restore()!=0 and not state.exists()
 finally:cred.unlink()
 checks['credential_evidence_refused']=True
 # A second transaction cannot be silently selected by timestamp.
 ambiguous=txdir.parent/'ins-20990101T000000Z-0123456789'
 assert not ambiguous.exists();ambiguous.mkdir()
 try:
  (ambiguous/'update-plan.json').write_text('{}')
  inspect('INSTALL_STATE_MISSING_WITH_EVIDENCE')
  assert restore()!=0 and not state.exists()
 finally:shutil.rmtree(ambiguous)
 checks['ambiguous_history_refused']=True
 result=inspect('INSTALL_STATE_RECOVERABLE')
 assert result['install_root'].casefold()==str(WINDOWS_PROGRAM).casefold() and result['data_root'].casefold()==str(WINDOWS_DATA).casefold()
 # Exercise the actual installed Dashboard confirmation, not a direct
 # write of the marker by the harness.
 p=subprocess.Popen([str(exe)])
 desktop=Desktop(backend='win32')
 try:
  dash=desktop.window(title='سکنا | مدیریت سرویس‌های ویندوز',process=p.pid)
  dash.wait('exists ready',timeout=120)
  repair=dash.child_window(title='بازگردانی نشانگر نصب')
  repair.wait('exists visible enabled',timeout=120)
  repair.wrapper_object().post_message(0x00F5)
  confirm=desktop.window(title='بازگردانی نشانگر نصب',process=p.pid)
  confirm.wait('exists ready',timeout=30)
  yes=confirm.child_window(control_id=6)
  yes.wait('exists enabled',timeout=30)
  yes.wrapper_object().post_message(0x00F5)
  deadline=time.monotonic()+180
  while time.monotonic()<deadline and not state.exists():time.sleep(.25)
  assert state.exists() and state.read_bytes()==before,'F09_EXACT_MARKER_NOT_RESTORED'
  # Both confirmation and completion have the same title. A title-only
  # WindowSpecification can bind the old dialog or a disabled owner.
  # Require the actual completion message and its single enabled button.
  deadline=time.monotonic()+120
  acknowledged=False
  while time.monotonic()<deadline:
   for window in desktop.windows(process=p.pid):
    if not window.is_visible() or window.window_text()!='بازگردانی نشانگر نصب' or window.class_name()!='#32770':continue
    children=window.descendants()
    if not any('اطلاعات نصب با همان بایت‌های قبلی بازگردانده شد.' in c.window_text() for c in children):continue
    buttons=[c for c in children if c.class_name()=='Button' and c.is_visible() and c.is_enabled()]
    if len(buttons)!=1:continue
    buttons[0].post_message(0x00F5)
    acknowledged=True
    print('F09_MARKER_SUCCESS_DIALOG_ACKNOWLEDGED',flush=True)
    break
   if acknowledged:break
   time.sleep(.25)
  assert acknowledged,'F09_MARKER_SUCCESS_DIALOG_UNVERIFIED'
  checks['native_dashboard_restore']=True
  assert inspect('OK')['paired'] is False
  assert scm()==before_scm and all(sha(WINDOWS_PROGRAM/n)==h for n,h in pins.items())
  assert saved.read_bytes()==before and state.read_bytes()==before
  checks['exact_marker_and_original_evidence']=True
  checks['service_registration_and_shell_unchanged']=True
 finally:
  if p.poll() is None:p.terminate();p.wait(timeout=20)
 (out/'f09-initial-marker-recovery-receipt.json').write_text(json.dumps({'status':'PASS_F09_EXACT_INITIAL_MARKER_RESTORE','custom_roots':F09_CUSTOM,'checks':checks,'paired_marker_recovery':False,'actual_lifecycle_cut_recovery':False,'production_authorized':False},indent=2))
 print('PASS_F09_EXACT_INITIAL_MARKER_RESTORE',json.dumps(checks),flush=True)

def f09_inno_marker_recovery(exe):
 # Exercise the actual packed bootstrap and Inno PrepareToInstall recovery,
 # not the installed Dashboard's marker button. No second lifecycle is run.
 import time,winreg
 from pywinauto import Desktop
 assert DURABLE_INSTALL_ONLY and os.environ.get('RUNNER_ENVIRONMENT')=='github-hosted'
 data=WINDOWS_DATA;state=data/'setup/windows-services-state.json'
 original=state.read_bytes();doc=json.loads(original.decode('utf-8-sig'));assert doc['paired'] is False
 txdir=data/'Installer/logs'/doc['transaction_id']
 original_receipt=(txdir/'install-result.json').read_bytes()
 before_tx=set((data/'Installer/logs').glob('ins-*/update-plan.json'))
 payload=json.loads((WINDOWS_PROGRAM/'payload-manifest.json').read_text(encoding='utf-8-sig'))
 pins={r['path']:r['sha256'] for r in payload['files']}
 components=json.loads((WINDOWS_PROGRAM/'windows-services-component-manifest-v2.json').read_text(encoding='utf-8-sig'))
 installed={r['installed_primary']:sha(WINDOWS_PROGRAM/r['installed_primary']) for r in components['components']}
 shells=list((P.cwd()/'exact1133').rglob(f'SOKNA-Windows-Services-Setup-{TARGET_VERSION}.exe'));assert len(shells)==1
 shell=shells[0];composition=json.loads((shell.parent/'COMPOSITION-QA.json').read_text(encoding='utf-8-sig'));assert composition['installer_sha256']==sha(shell)
 userlogs=P(os.environ['LOCALAPPDATA'])/'SOKNA/Installer/logs'
 before_logs=set(userlogs.glob('*/inno-elevated.log'))
 def scm():
  out={}
  for n in ('SoknaRuntime','SoknaPrintWorker','SoknaMaintenanceSupervisor'):
   with winreg.OpenKey(winreg.HKEY_LOCAL_MACHINE,r'SYSTEM\CurrentControlSet\Services'+'\\'+n) as key:
    row={}
    for field in ('ImagePath','Start','ObjectName','DelayedAutoStart'):
     try:row[field]=winreg.QueryValueEx(key,field)
     except FileNotFoundError:row[field]=None
    out[n]=row
  return out
 before_scm=scm()
 desktop=Desktop(backend='win32')
 deadline=time.monotonic()+30
 while time.monotonic()<deadline and desktop.window(title='سکنا | مدیریت سرویس‌های ویندوز').exists(timeout=.2):time.sleep(.2)
 assert not desktop.window(title='سکنا | مدیریت سرویس‌های ویندوز').exists(timeout=.2),'F09_INNO_OLD_DASHBOARD_OPEN'
 state.unlink()
 proc=subprocess.Popen([str(shell)])
 wizard=desktop.window(class_name='TWizardForm')
 wizard.wait('exists visible enabled',timeout=120)
 approved=False;finished=False
 try:
  for _ in range(12):
   w=wizard.wrapper_object()
   actions=[b for b in w.descendants() if b.class_name()=='TNewButton' and b.is_visible() and b.is_enabled() and b.window_text().replace('&','').strip() in ('Next >','Next','Install','Finish')]
   assert len(actions)==1,'F09_INNO_WIZARD_ACTION_NOT_UNIQUE'
   button=actions[0];caption=button.window_text().replace('&','').strip()
   if caption=='Install':
    assert not approved and not state.exists()
    button.post_message(0x00F5)
    deadline=time.monotonic()+120
    while time.monotonic()<deadline:
     for modal in safe_visible_windows(wizard.wrapper_object().process_id()):
      try:
       if modal.class_name()!='#32770':continue
       children=modal.descendants()
       if not any('نشانگر نصب از شواهد معتبر قابل بازگردانی است.' in c.window_text() for c in children):continue
       yes=[c for c in children if c.class_name()=='Button' and c.is_visible() and c.is_enabled() and (c.control_id()==6 or c.window_text().replace('&','').strip().casefold()=='yes')]
       if len(yes)!=1:continue
       assert not state.exists() and all(sha(WINDOWS_PROGRAM/n)==h for n,h in pins.items())
       yes[0].post_message(0x00F5);approved=True
       print('F09_INNO_MARKER_EXPLICIT_CONSENT',flush=True);break
      except Exception:continue
     if approved:break
     time.sleep(.25)
    assert approved,'F09_INNO_RECOVERY_CONFIRMATION_NOT_FOUND'
    deadline=time.monotonic()+120
    while time.monotonic()<deadline and not state.exists():time.sleep(.2)
    assert state.exists() and state.read_bytes()==original,'F09_INNO_EXACT_STATE_NOT_RESTORED'
    wizard.child_window(title_re=r'^&?Finish',class_name='TNewButton').wait('exists visible enabled',timeout=180)
   else:
    button.click()
    if caption=='Finish':finished=True;break
    time.sleep(.6)
  assert approved and finished
  dash=desktop.window(title='سکنا | مدیریت سرویس‌های ویندوز');dash.wait('exists ready',timeout=120)
  dash.wrapper_object().close()
  assert proc.wait(timeout=60)==0,'F09_INNO_BOOTSTRAP_NOT_COMPLETED'
  new_logs=set(userlogs.glob('*/inno-elevated.log'))-before_logs
  assert len(new_logs)==1
  log=new_logs.pop().read_text(encoding='utf-8-sig',errors='replace')
  a=log.rfind('SOKNA_INSTALLATION_ADMISSION_EXIT=64');b=log.rfind('SOKNA_INSTALLATION_ADMISSION_EXIT=0');c=log.find('Starting the installation process')
  print('F09_INNO_PREFLIGHT_LOG_ORDER',a,b,c,flush=True)
  assert 0<=a<b<c,'F09_INNO_RECOVERY_NOT_BEFORE_COPY'
  assert state.read_bytes()==original and (txdir/'install-result.json').read_bytes()==original_receipt
  assert set((data/'Installer/logs').glob('ins-*/update-plan.json'))==before_tx
  assert scm()==before_scm and all(sha(WINDOWS_PROGRAM/n)==h for n,h in pins.items()) and all(sha(WINDOWS_PROGRAM/n)==h for n,h in installed.items())
  checks={'actual_packed_inno_explicit_consent':True,'exact_marker_recovered_before_copy':True,'no_new_component_lifecycle':True,'original_receipt_services_and_installed_bytes_preserved':True}
  (out/'f09-inno-marker-receipt.json').write_text(json.dumps({'status':'PASS_F09_EXACT_INNO_MARKER_RECOVERY','custom_roots':F09_CUSTOM,'installer_sha256':sha(shell),'checks':checks,'production_authorized':False},indent=2))
  print('PASS_F09_EXACT_INNO_MARKER_RECOVERY',json.dumps(checks),flush=True)
 finally:
  if proc.poll() is None:proc.terminate();proc.wait(timeout=20)

def f09_retained_runtime_actual_cut(exe, endpoint, ticket, creds, state, witness, older=False):
 # Real installed package + real pairing/SCM; loopback server is synthetic.
 # Force repair of the identical accepted runtime binary; the distinct-byte
 # replacement/ACL behavior was separately proven by the native Core test.
 import time,psutil,winreg
 from pywinauto import Desktop
 assert DURABLE_INSTALL_ONLY and os.environ.get('RUNNER_ENVIRONMENT')=='github-hosted'
 assert exe.resolve()==(WINDOWS_PROGRAM/'SoknaSetupUi.exe').resolve()
 host=WINDOWS_PROGRAM/'SoknaSetupHost.exe';logs=WINDOWS_DATA/'Installer/logs'
 runtime=WINDOWS_PROGRAM/'Runtime/SoknaRuntimeService.exe'
 target=WINDOWS_PROGRAM/'_payload/runtime/SoknaRuntimeService.exe'
 after_swap=older and os.environ.get('SOKNA_F09_RUNTIME106_SWAP_CUT')=='YES'
 if older:
  assert sha(runtime)=='fbeccf2524c960f6c1ce36c6c41cbfcfe4a289b7066e8632f84ae27e74f9907b' and sha(target)=='514772f637aaee832c4f1e03ce3ecbf5dabad7c0e041863ed4d5da9f95ad28ca'
 original_state=state.read_bytes();original_witness=witness.read_bytes()
 original_files={str(p):sha(p) for p in [runtime,*creds]}
 native=P(os.environ['SystemRoot'])/'System32/WindowsPowerShell/v1.0/powershell.exe'
 def scm():
  rows={}
  for n in ('SoknaRuntime','SoknaPrintWorker','SoknaMaintenanceSupervisor'):
   with winreg.OpenKey(winreg.HKEY_LOCAL_MACHINE,r'SYSTEM\CurrentControlSet\Services'+'\\'+n) as key:
    row={}
    for field in ('ImagePath','Start','ObjectName','DelayedAutoStart'):
     try:row[field]=winreg.QueryValueEx(key,field)
     except FileNotFoundError:row[field]=None
    rows[n]=row
  return rows
 before_scm=scm()
 old_tx=set(logs.glob('ins-*/wrapper-intent.json'))
 old_counts=(ticket['exchange'],ticket['confirm'])
 sentinel=WINDOWS_DATA/'qa-retained-runtime-preserve.bin'
 assert not sentinel.exists();sentinel.write_bytes(b'F09 synthetic retained data')
 desktop=Desktop(backend='win32')
 proc=subprocess.Popen([str(exe)])
 workers=[];txdir=None;cut=False
 try:
  dash=desktop.window(title='سکنا | مدیریت سرویس‌های ویندوز',process=proc.pid)
  dash.wait('exists ready',timeout=120)
  repair=dash.child_window(title='اجرای به‌روزرسانی' if older else 'تعمیر نصب')
  repair.wait('exists visible enabled',timeout=120);repair.wrapper_object().post_message(0x00F5)
  plan=desktop.window(title='برنامه نصب و به‌روزرسانی',process=proc.pid)
  plan.wait('exists ready',timeout=60)
  proceed=plan.child_window(title='اجرای برنامه')
  proceed.wait('exists visible enabled',timeout=30);proceed.wrapper_object().post_message(0x00F5)
  deadline=time.monotonic()+120
  core=None
  while time.monotonic()<deadline:
   new=set(logs.glob('ins-*/wrapper-intent.json'))-old_tx
   if len(new)==1:
    txdir=new.pop().parent
    rows=[]
    for line in (txdir/'system-events.jsonl').read_text(encoding='utf-8-sig').splitlines():
     try:rows.append(json.loads(line))
     except ValueError:pass
    starts=[e for e in rows if e.get('event_name')=='setup_host_started']
    if len(starts)==1:
     h=psutil.Process(int(starts[0]['data']['process_id']))
     assert P(h.exe()).resolve()==host.resolve()
     for w in h.children():
      try:
       cmd=w.cmdline()
       if not any(P(x).name.casefold()=='setup-windows-components-v4.ps1' for x in cmd) or str(txdir/'update-plan.json') not in cmd:continue
       assert P(w.exe()).name.casefold()=='powershell.exe'
       for c in w.children():
        argv=c.cmdline()
        if any(P(x).name.casefold()=='setup-windows-components-core-v5.ps1' for x in argv) and str(txdir/'update-plan.json') in argv:
         assert P(c.exe()).name.casefold()=='powershell.exe'
         core=c;workers=[h,w,c];break
      except (psutil.NoSuchProcess,psutil.AccessDenied):pass
      if core is not None:break
   if core is not None:break
   time.sleep(.015)
  assert core is not None and txdir is not None,'F09_RETAINED_CUT_PROCESS_IDENTITY'
  if older:
   planned=json.loads((txdir/'update-plan.json').read_text(encoding='utf-8-sig'))
   actions={r['component_id']:r['action'] for r in planned['components']}
   assert planned['mode']=='install' and actions=={x:('UPDATE' if x=='runtime' else 'KEEP') for x in ('runtime','print-agent','maintenance','maintenance-update-engine','maintenance-recovery-console')},'F09_106_UPDATE_PLAN_NOT_EXACT'
  stage=runtime.with_name(runtime.name+'.__sokna-'+txdir.name)
  intent=txdir/'retained-runtime-cut-intent.json'
  late=txdir/'runtime-registration-intent.json'
  deadline=time.monotonic()+90
  # The 68 MB stage is written with WriteThrough. Observe the actual
  # staging file and suspend the exact writer before registration changes.
  stage_seen=False
  while time.monotonic()<deadline:
   assert core.is_running() and not late.exists(),'F09_RETAINED_CUT_BOUNDARY_MISSED'
   try:
    exists=stage.exists()
    stage_seen=stage_seen or exists
    # The stage disappears when ReplaceFile atomically installs its bytes.
    # The Core performs two full hash readbacks before registration intent.
    ready=(stage_seen and not exists and runtime.exists()) if after_swap else (exists and (not older or stage.stat().st_size>0))
   except FileNotFoundError:ready=False
   if ready:
    core.suspend()
    break
   time.sleep(.002)
  else:raise RuntimeError('F09_RETAINED_CUT_STAGE_NOT_OBSERVED')
  try:
   workers[1].suspend();workers[0].suspend()
   assert intent.exists() and (not stage.exists() if after_swap else stage.exists()) and not late.exists()
   assert not (txdir/'state-commit-intent.json').exists()
   live_scm=scm()['SoknaRuntime']
   old_marker=state.read_bytes()==original_state
   backup_marker=(txdir/'rollback/windows-services-state.before.json').read_bytes()==original_state
   print('F09_RETAINED_CUT_FENCE_DIAGNOSTIC',json.dumps({'marker_exact':old_marker,'backup_marker_exact':backup_marker,'startup_before':before_scm['SoknaRuntime']['Start'],'startup_now':live_scm['Start'],'image_exact':live_scm['ImagePath']==before_scm['SoknaRuntime']['ImagePath']}),flush=True)
   assert old_marker and backup_marker,'F09_RETAINED_CUT_PRIOR_STATE_CHANGED'
   assert live_scm['Start']==(4,winreg.REG_DWORD),'F09_RETAINED_CUT_STARTUP_FENCE_LOST'
   size=0 if after_swap else stage.stat().st_size
   if after_swap:
    assert sha(runtime)==sha(target) and sha(runtime)!=original_files[str(runtime)],'F09_106_ATOMIC_REPLACEMENT_NOT_PROVEN'
    print('F09_ACTUAL_RETAINED_RUNTIME_AFTER_ATOMIC_SWAP_CUT',flush=True)
   else:
    assert (0<size<=target.stat().st_size if older else 0<=size<=runtime.stat().st_size)
    print('F09_ACTUAL_RETAINED_RUNTIME_STAGE_CUT',size,flush=True)
   for p in workers:p.kill()
   for p in workers:p.wait(timeout=20)
   cut=True
  finally:
   if not cut:
    for p in reversed(workers):
     try:
      if p.is_running():p.resume()
     except psutil.NoSuchProcess:pass
 finally:
  if proc.poll() is None:proc.terminate();proc.wait(timeout=20)
 assert cut and txdir is not None
 time.sleep(2)
 assert not late.exists() and not (txdir/'install-result.json').exists()
 saved={p.name:p.read_bytes() for p in (txdir/'update-plan.json',intent,txdir/'core-intent.json',txdir/'wrapper-intent.json')}
 snap=txdir/'rollback/runtime.snapshot.json';snap_bytes=snap.read_bytes()
 probe=tmp/'f09-retained-cut-probe';probe.mkdir();shutil.copy2(host,probe/host.name)
 def inspect(expected):
  p=subprocess.run([str(probe/host.name),'--inspect-installation',str(WINDOWS_PROGRAM),'admit'],capture_output=True,timeout=120)
  r=json.loads((probe/'sokna-admission.json').read_text(encoding='utf-8-sig'))
  print('F09_RETAINED_CUT_ADMISSION',r['code'],[x for x in r['evidence'] if x.startswith('INSTALL_')],flush=True)
  assert r['code']==expected and p.returncode==(0 if expected=='OK' else 64),'F09_RETAINED_CUT_ADMISSION_UNEXPECTED'
  return r
 def rollback():
  p=subprocess.run([str(host),'--rollback-interrupted-initial-install',str(WINDOWS_PROGRAM)],capture_output=True,timeout=330)
  print('F09_RETAINED_CUT_HOST_EXIT',p.returncode,flush=True)
  return p.returncode
 # Verify the exact staged prefix and refusal of unrelated content without
 # allowing the harness to modify an actual operational installation.
 unknown=runtime.parent/'qa-unrelated-file.bin';assert not unknown.exists()
 unknown.write_bytes(b'F09 synthetic unrelated retained file')
 try:
  inspect('INSTALL_INTERRUPTED_TRANSACTION')
  assert rollback()!=0 and unknown.exists() and state.read_bytes()==original_state
 finally:unknown.unlink()
 inspect('INSTALL_RETAINED_RUNTIME_ROLLBACK_AVAILABLE')
 proc=subprocess.Popen([str(exe)])
 try:
  d=desktop.window(title='سکنا | مدیریت سرویس‌های ویندوز',process=proc.pid);d.wait('exists ready',timeout=120)
  b=d.child_window(title='بازگشت نصب نیمه‌تمام');b.wait('exists visible enabled',timeout=120);b.wrapper_object().post_message(0x00F5)
  c=desktop.window(title='بازگشت نصب نیمه‌تمام',process=proc.pid);c.wait('exists ready',timeout=30)
  yes=c.child_window(control_id=6);yes.wait('exists enabled',timeout=30);yes.wrapper_object().post_message(0x00F5)
  deadline=time.monotonic()+300;ack=False
  while time.monotonic()<deadline:
   for win in desktop.windows(process=proc.pid):
    if not win.is_visible() or win.window_text()!='بازگشت نصب نیمه‌تمام' or win.class_name()!='#32770':continue
    children=win.descendants()
    if not any('Runtime قبلی و وضعیت سرویس بازگردانی شدند.' in x.window_text() for x in children):continue
    buttons=[x for x in children if x.class_name()=='Button' and x.is_visible() and x.is_enabled()]
    if len(buttons)!=1:continue
    buttons[0].post_message(0x00F5);ack=True;break
   if ack:break
   time.sleep(.25)
  assert ack,'F09_RETAINED_CUT_DASHBOARD_ROLLBACK'
 finally:
  if proc.poll() is None:proc.terminate();proc.wait(timeout=20)
 receipt=txdir/'initial-rollback-reconciled.json'
 r=json.loads(receipt.read_text(encoding='utf-8-sig'))
 assert r['retained_runtime'] is True and r['rollback_complete'] is True
 assert inspect('OK')['paired'] is True
 assert not stage.exists() and state.read_bytes()==original_state and witness.read_bytes()==original_witness
 assert all(sha(P(p))==h for p,h in original_files.items()) and scm()==before_scm
 assert (ticket['exchange'],ticket['confirm'])==old_counts
 assert sentinel.read_bytes()==b'F09 synthetic retained data'
 assert all((txdir/n).read_bytes()==v for n,v in saved.items()) and snap.read_bytes()==snap_bytes
 b=receipt.read_bytes();assert rollback()!=0 and receipt.read_bytes()==b
 checks={'actual_runtime_stage_writer_cut_before_registration':True,'unknown_file_refused':True,'native_dashboard_recovered':True,'prior_pairing_credentials_and_scm_preserved':True,'data_and_original_evidence_preserved':True,'closed_rollback_refused':True}
 status='PASS_F09_ACTUAL_RETAINED_RUNTIME_REPAIR_CUT'
 if older:
  # Resume through the normal update button. Nothing is manually replaced
  # after the actual interruption; the genuine old bytes must be restored
  # by the product, then the ordinary upgrade must install the target.
  assert sha(runtime)=='fbeccf2524c960f6c1ce36c6c41cbfcfe4a289b7066e8632f84ae27e74f9907b'
  checks['authentic_older_runtime_restored']=True
  before=set(logs.glob('ins-*/install-result.json'))
  proc=subprocess.Popen([str(exe)])
  try:
   d=desktop.window(title='سکنا | مدیریت سرویس‌های ویندوز',process=proc.pid);d.wait('exists ready',timeout=120)
   btn=d.child_window(title='اجرای به‌روزرسانی');btn.wait('exists visible enabled',timeout=120);btn.wrapper_object().post_message(0x00F5)
   dlg=desktop.window(title='برنامه نصب و به‌روزرسانی',process=proc.pid);dlg.wait('exists ready',timeout=60)
   b=dlg.child_window(title='اجرای برنامه');b.wait('exists visible enabled',timeout=30);b.wrapper_object().post_message(0x00F5)
   result=desktop.window(title='نتیجه عملیات',process=proc.pid)
   failure=desktop.window(title='عملیات کامل نشد',process=proc.pid)
   deadline=time.monotonic()+360
   while time.monotonic()<deadline:
    if result.exists(timeout=1) and result.is_visible():break
    if failure.exists(timeout=1) and failure.is_visible():break
    time.sleep(.5)
   rows=set(logs.glob('ins-*/install-result.json'))-before
   assert len(rows)==1,'F09_106_RETRY_RECEIPT_MISSING'
   rr=json.loads(rows.pop().read_text(encoding='utf-8-sig'))
   print('F09_106_RETRY_RESULT',rr.get('status'),rr.get('exit_code'),rr.get('failed_component'),rr.get('failed_phase'),flush=True)
   assert rr['status']=='completed' and rr['exit_code']==0 and result.exists(timeout=1) and result.is_visible()
   assert {r['component_id']:r['action'] for r in rr['components']}==actions
  finally:
   if proc.poll() is None:proc.terminate();proc.wait(timeout=20)
  prior=json.loads(original_state.decode('utf-8-sig'));now=json.loads(state.read_text(encoding='utf-8-sig'))
  assert now['paired'] is True and now['transaction_id']!=prior['transaction_id']
  for key in ('local_base_url','paired_at_utc','pairing_lifecycle','pairing_phase','last_pairing_id','print_data_root'):
   assert now.get(key)==prior.get(key),'F09_106_RETRY_IDENTITY_CHANGED'
  assert sha(runtime)==sha(target)=='514772f637aaee832c4f1e03ce3ecbf5dabad7c0e041863ed4d5da9f95ad28ca'
  assert all(sha(p)==original_files[str(p)] for p in creds) and sentinel.read_bytes()==b'F09 synthetic retained data'
  assert inspect('OK')['paired'] is True and (ticket['exchange'],ticket['confirm'])==old_counts
  checks['standard_retry_updated_only_runtime']=True
  checks['retry_preserved_pairing_and_data']=True
  status='PASS_F09_AUTHENTIC_RUNTIME106_TO_107_CUT_AND_RETRY'
  if after_swap:
   checks['atomic_target_bytes_present_before_cut']=True
   status='PASS_F09_AUTHENTIC_RUNTIME106_TO_107_POST_SWAP_CUT_AND_RETRY'
 (out/'f09-retained-runtime-cut-receipt.json').write_text(json.dumps({'status':status,'custom_roots':F09_CUSTOM,'checks':checks,'same_runtime_bytes':not older,'staged_bytes_at_cut':size,'atomic_replacement_completed_before_cut':after_swap,'historical_runtime_fixture':older,'full_historical_installer_upgrade':False,'actual_local_business_db':False,'later_component_cut_recovery':False,'production_authorized':False},indent=2))
 print(status,json.dumps(checks),flush=True)

def f09_paired_marker_recovery(exe):
 # Use the already existing loopback pairing fixture. The real shipped
 # pairing script, DPAPI, Windows SCM and installed Host are exercised.
 # This test does not claim acceptance against actual Local business DB.
 import importlib.util,time,winreg
 from pywinauto import Desktop
 spec=importlib.util.spec_from_file_location('c80_pair_fixture',P.cwd()/'packaging/windows/qa/c80-native-pairing-resume.py')
 fixture=importlib.util.module_from_spec(spec);spec.loader.exec_module(fixture)
 endpoint=fixture.PairEndpoint()
 host=WINDOWS_PROGRAM/'SoknaSetupHost.exe'
 state=WINDOWS_DATA/'setup/windows-services-state.json'
 directory=WINDOWS_DATA/'setup/pairing-resume-v1'
 witness=directory/'confirmed-state.json'
 checkpoint=directory/'checkpoint.dpapi'
 native=P(os.environ['SystemRoot'])/'System32/WindowsPowerShell/v1.0/powershell.exe'
 probe=tmp/'f09-paired-marker-admission';probe.mkdir()
 shutil.copy2(host,probe/host.name)
 checks={}
 def inspect(expected):
  proc=subprocess.run([str(probe/host.name),'--inspect-installation',str(WINDOWS_PROGRAM),'admit'],capture_output=True,timeout=120)
  r=json.loads((probe/'sokna-admission.json').read_text(encoding='utf-8-sig'))
  print('F09_PAIRED_MARKER_ADMISSION',r['code'],[x for x in r['evidence'] if x.startswith('INSTALL_INITIAL_STATE_PROOF_')],flush=True)
  assert r['code']==expected and proc.returncode==(0 if expected=='OK' else 64),'F09_PAIRED_MARKER_ADMISSION_UNEXPECTED'
  return r
 def restore():
  p=subprocess.run([str(host),'--restore-install-state',str(WINDOWS_PROGRAM)],capture_output=True,timeout=150)
  print('F09_PAIRED_MARKER_HOST_EXIT',p.returncode,flush=True)
  return p.returncode
 def scm():
  result={}
  for name in ('SoknaRuntime','SoknaPrintWorker','SoknaMaintenanceSupervisor'):
   with winreg.OpenKey(winreg.HKEY_LOCAL_MACHINE,r'SYSTEM\CurrentControlSet\Services'+'\\'+name) as k:
    vals={}
    for field in ('ImagePath','Start','ObjectName','DelayedAutoStart'):
     try:vals[field]=winreg.QueryValueEx(k,field)
     except FileNotFoundError:vals[field]=None
    result[name]=vals
  return result
 try:
  assert not witness.exists() and not checkpoint.exists()
  if os.environ.get('SOKNA_F09_RUNTIME106_CUT')=='YES':
   # Mixed-version fixture only: use exact older official executable, on
   # the newly installed, unpaired disposable runner. Pairing itself is
   # performed by the unmodified shipped script against the real old bytes.
   import psutil
   assert DURABLE_INSTALL_ONLY and os.environ.get('RUNNER_ENVIRONMENT')=='github-hosted'
   origin=P.cwd()/'runtime106-origin'
   receipt=json.loads((origin/'runtime-origin-receipt.json').read_text(encoding='utf-8-sig'))
   old=origin/'SoknaRuntimeService.exe';installed=WINDOWS_PROGRAM/'Runtime/SoknaRuntimeService.exe'
   assert receipt['status']=='EXACT_HISTORICAL_RUNTIME_106_ORIGIN_NOT_INSTALL' and receipt['source_artifact_id']==12316872552 and receipt['runtime_version']=='1.0.6' and receipt['native_services_mutated'] is False
   assert sha(old)==receipt['runtime_sha256']=='fbeccf2524c960f6c1ce36c6c41cbfcfe4a289b7066e8632f84ae27e74f9907b'
   assert sha(installed)=='514772f637aaee832c4f1e03ce3ecbf5dabad7c0e041863ed4d5da9f95ad28ca'
   assert psutil.win_service_get('SoknaRuntime').status()=='stopped'
   shutil.copyfile(old,installed)
   assert sha(installed)==sha(old)
   print('F09_AUTHENTIC_RUNTIME106_FIXTURE_READY',flush=True)
  code,t=endpoint.issue('')
  pairplan=tmp/'f09-paired-marker-plan.json'
  pairplan.write_text(json.dumps(dict(format='sokna-windows-services-pair-plan-v1',schema_version=1,install_root=str(WINDOWS_PROGRAM),data_root=str(WINDOWS_DATA),pairing_base_url=endpoint.origin,pairing_code=code,start_when_paired=False)),encoding='utf-8')
  env=dict(os.environ);env['PSModulePath']=str(native.parent/'Modules')
  p=subprocess.run([str(native),'-NoProfile','-NonInteractive','-ExecutionPolicy','Bypass','-File',str(WINDOWS_PROGRAM/'pair-windows-services.ps1'),'-PlanFile',str(pairplan)],env=env,capture_output=True,timeout=180)
  if p.returncode:raise RuntimeError('F09_PAIRED_WITNESS_CREATE_FAILED:'+fixture.safe_error(p.stderr))
  final=state.read_bytes();doc=json.loads(final.decode('utf-8-sig'))
  assert doc['paired'] is True and doc['pairing_phase']=='confirmed' and doc['last_pairing_id']==t['id']
  assert witness.exists() and not checkpoint.exists(),'F09_PAIRED_WITNESS_MISSING'
  original=witness.read_bytes()
  w=json.loads(original.decode('utf-8-sig'))
  import base64
  assert base64.b64decode(w['state_base64'])==final and w['state_sha256']==sha(state)
  assert w['pairing_id']==t['id'] and w['transaction_id']==doc['transaction_id']
  assert 'pairing_code' not in w and 'bundle' not in w and t['confirmed']
  creds=[WINDOWS_DATA/x for x in ('runtime/runtime-config.json','runtime/runtime-token.private','runtime/local-token.private','print-worker/config.json','print-worker/secret.dat')]
  if os.environ.get('SOKNA_F09_RETAINED_POSTCOMMIT')=='YES':
   logs=WINDOWS_DATA/'Installer/logs'
   sentinel=WINDOWS_DATA/'qa-retained-postcommit-preserve.bin'
   assert not sentinel.exists();sentinel.write_bytes(b'F09 synthetic retained commit data')
   context={'old_tx':set(logs.glob('ins-*/wrapper-intent.json')),'state':state.read_bytes(),
    'credentials':{str(x):sha(x) for x in creds},'witness_path':witness,'witness':witness.read_bytes(),
    'sentinel':sentinel,'ticket':t,'pair_counts':(t['exchange'],t['confirm'])}
   shells=list((P.cwd()/'exact1133').rglob(f'SOKNA-Windows-Services-Setup-{TARGET_VERSION}.exe'));assert len(shells)==1
   shell=shells[0];comp=json.loads((shell.parent/'COMPOSITION-QA.json').read_text(encoding='utf-8-sig'))
   assert comp['source']==os.environ['SOKNA_C82_BUILD_SHA'] and comp['installer_sha256']==sha(shell)
   desktop=Desktop(backend='win32')
   proc=subprocess.Popen([str(exe)])
   try:
    dash=desktop.window(title='سکنا | مدیریت سرویس‌های ویندوز',process=proc.pid);dash.wait('exists ready',timeout=120)
    b=dash.child_window(title='تعمیر نصب');b.wait('exists visible enabled',timeout=120);b.wrapper_object().post_message(0x00F5)
    plan=desktop.window(title='برنامه نصب و به‌روزرسانی',process=proc.pid);plan.wait('exists ready',timeout=60)
    b=plan.child_window(title='اجرای برنامه');b.wait('exists visible enabled',timeout=30);b.wrapper_object().post_message(0x00F5)
    f09_cut_committed_host(logs,dash,desktop,comp,shell,context)
   finally:
    if proc.poll() is None:proc.terminate();proc.wait(timeout=20)
   return
  if os.environ.get('SOKNA_F09_RETAINED_CUT')=='YES' or os.environ.get('SOKNA_F09_RUNTIME106_CUT')=='YES':
   f09_retained_runtime_actual_cut(exe,endpoint,t,creds,state,witness,older=os.environ.get('SOKNA_F09_RUNTIME106_CUT')=='YES')
   return
  hashes={str(x):sha(x) for x in creds}
  service_before=scm()
  exchange_before=t['exchange'];confirm_before=t['confirm']
  checks['real_pairing_created_exact_private_witness']=True
  assert restore()!=0 and state.read_bytes()==final
  state.unlink()
  # A historical paired installation with no confirmed witness cannot be
  # reconstructed just from service/credential presence.
  displaced=directory/'qa-witness-displaced.json'
  witness.rename(displaced)
  try:
   inspect('INSTALL_STATE_MISSING_WITH_EVIDENCE')
   assert restore()!=0 and not state.exists()
  finally:displaced.rename(witness)
  checks['legacy_paired_without_witness_refused']=True
  try:
   w['state_sha256']='0'*64
   witness.write_text(json.dumps(w),encoding='utf-8')
   inspect('INSTALL_STATE_MISSING_WITH_EVIDENCE')
   assert restore()!=0 and not state.exists()
  finally:witness.write_bytes(original)
  checks['tampered_witness_refused']=True
  token=creds[1];old=token.read_bytes()
  try:
   token.write_bytes(b'F09 synthetic altered runtime credential')
   inspect('INSTALL_STATE_MISSING_WITH_EVIDENCE')
   assert restore()!=0 and not state.exists()
  finally:token.write_bytes(old)
  checks['changed_credentials_refused']=True
  inspect('INSTALL_STATE_RECOVERABLE')
  # Credential authorization must still be active on the original origin.
  # Only the existing fixture server authorization is changed here.
  with endpoint.lock:endpoint.active=None
  try:
   assert restore()!=0 and not state.exists()
  finally:
   with endpoint.lock:endpoint.active=t
  checks['revoked_live_print_token_refused']=True
  probe_before=t['probe']
  proc=subprocess.Popen([str(exe)])
  desktop=Desktop(backend='win32')
  try:
   dash=desktop.window(title='سکنا | مدیریت سرویس‌های ویندوز',process=proc.pid)
   dash.wait('exists ready',timeout=120)
   repair=dash.child_window(title='بازگردانی نشانگر نصب')
   repair.wait('exists visible enabled',timeout=120)
   repair.wrapper_object().post_message(0x00F5)
   confirm=desktop.window(title='بازگردانی نشانگر نصب',process=proc.pid)
   confirm.wait('exists ready',timeout=30)
   yes=confirm.child_window(control_id=6);yes.wait('exists enabled',timeout=30)
   yes.wrapper_object().post_message(0x00F5)
   deadline=time.monotonic()+180
   acknowledged=False
   while time.monotonic()<deadline:
    for window in desktop.windows(process=proc.pid):
     if not window.is_visible() or window.window_text()!='بازگردانی نشانگر نصب' or window.class_name()!='#32770':continue
     children=window.descendants()
     if not any('اطلاعات نصب با همان بایت‌های قبلی بازگردانده شد.' in c.window_text() for c in children):continue
     buttons=[c for c in children if c.class_name()=='Button' and c.is_visible() and c.is_enabled()]
     if len(buttons)!=1:continue
     buttons[0].post_message(0x00F5);acknowledged=True;break
    if acknowledged:break
    time.sleep(.25)
   assert acknowledged and state.exists() and state.read_bytes()==final,'F09_PAIRED_MARKER_GUI_RESTORE_FAILED'
   assert inspect('OK')['paired'] is True
   checks['native_dashboard_restored_exact_paired_marker']=True
  finally:
   if proc.poll() is None:proc.terminate();proc.wait(timeout=20)
  assert t['probe']>probe_before and t['exchange']==exchange_before and t['confirm']==confirm_before
  assert all(sha(P(x))==h for x,h in hashes.items()) and scm()==service_before and witness.read_bytes()==original
  checks['read_only_probe_without_exchange_or_confirm']=True
  checks['credentials_and_service_registration_unchanged']=True
  (out/'f09-paired-marker-recovery-receipt.json').write_text(json.dumps({'status':'PASS_F09_EXACT_PAIRED_MARKER_SYNTHETIC_HTTP_ONLY','custom_roots':F09_CUSTOM,'checks':checks,'actual_scm':True,'actual_dpapi':True,'actual_local_business_db':False,'actual_lifecycle_cut_recovery':False,'production_authorized':False},indent=2))
  print('PASS_F09_EXACT_PAIRED_MARKER_SYNTHETIC_HTTP_ONLY',json.dumps(checks),flush=True)
 finally:
  endpoint.close()

if DURABLE_INSTALL_ONLY:
 installed_ui=c82_install()
 if os.environ.get('SOKNA_F09_CUT_COMMIT')=='YES':raise SystemExit(0)
 if os.environ.get('SOKNA_F09_INITIAL_MARKER')=='YES':f09_initial_marker_recovery(installed_ui)
 if os.environ.get('SOKNA_F09_INNO_MARKER')=='YES':f09_inno_marker_recovery(installed_ui)
 if os.environ.get('SOKNA_F09_PAIRED_MARKER')=='YES':f09_paired_marker_recovery(installed_ui)
 raise SystemExit(0)
def f09_acl_diagnostic():
 # Read-only ACL diagnosis on the disposable host; no security changes.
 command=r'''
$ErrorActionPreference='Stop'
if($env:RUNNER_ENVIRONMENT-ne'github-hosted'){throw 'DISPOSABLE_RUNNER_REQUIRED'}
$program=Join-Path $env:ProgramFiles 'SOKNA F09 Disaster Program'
$data=Join-Path $env:ProgramData 'SOKNA F09 Disaster Data'
$trusted=@([Security.Principal.WindowsIdentity]::GetCurrent().User.Value,'S-1-5-18','S-1-5-32-544')
$ancestors=$trusted+@('S-1-5-80-956008885-3418522649-1831038044-1853292631-2271478464')
$replace=[Security.AccessControl.FileSystemRights]'DeleteSubdirectoriesAndFiles,Delete,ChangePermissions,TakeOwnership'
$write=$replace-bor[Security.AccessControl.FileSystemRights]'WriteData,AppendData,WriteExtendedAttributes,WriteAttributes'
$paths=[ordered]@{program=$program;data=$data;ui=(Join-Path $program 'SoknaSetupUi.exe');manifest=(Join-Path $program 'payload-manifest.json');pair=(Join-Path $program 'pair-windows-services.ps1');bridge=(Join-Path $program 'recovery-pairing-bridge.php');state=(Join-Path $data 'setup\windows-services-state.json')}
foreach($rel in @('setup','runtime','Installer','Installer\disaster-v1','print-worker','Maintenance')){
 $p=Join-Path $data $rel
 if(Test-Path -LiteralPath $p){$paths["data:$rel"]=$p}
}
$rows=@()
foreach($key in $paths.Keys){
 $p=$paths[$key];$depth=0
 while($p){
  $attributes=[IO.File]::GetAttributes($p)
  if($attributes-band[IO.FileAttributes]::ReparsePoint){throw 'F09_DIAGNOSTIC_REPARSE_REFUSED'}
  $sections=[Security.AccessControl.AccessControlSections]'Owner,Access'
  $acl=if($attributes-band[IO.FileAttributes]::Directory){[IO.Directory]::GetAccessControl($p,$sections)}else{[IO.File]::GetAccessControl($p,$sections)}
  $allow=if($depth){$ancestors}else{$trusted}
  $mask=if($depth){$replace}else{$write}
  $owner=$acl.GetOwner([Security.Principal.SecurityIdentifier]).Value
  $violations=@(foreach($rule in $acl.GetAccessRules($true,$true,[Security.Principal.SecurityIdentifier])){
   if($rule.AccessControlType-eq'Allow' -and $rule.IdentityReference.Value-notin$allow -and !($rule.PropagationFlags-band[Security.AccessControl.PropagationFlags]::InheritOnly) -and ($rule.FileSystemRights-band$mask)){
    $sid=$rule.IdentityReference.Value
    [ordered]@{sid=$(if($sid-match'^S-1-(?:3-0|5-(?:11|18|32-\d+|80-956008885-3418522649-1831038044-1853292631-2271478464)|15-2-\d+)$'){$sid}else{'OTHER_SID'});rights=[string]$rule.FileSystemRights;matched_rights=[string]($rule.FileSystemRights-band$mask);inherited=$rule.IsInherited;propagation=[string]$rule.PropagationFlags}
   }
  })
  $rows+=@([ordered]@{label=$key;depth=$depth;owner_trusted=($owner-in$allow);canonical=$acl.AreAccessRulesCanonical;protected=$acl.AreAccessRulesProtected;violations=$violations})
  $depth++;$p=[IO.Path]::GetDirectoryName($p)
 }
}
[ordered]@{scope='READ_ONLY_DISPOSABLE_FIXTURE';rows=$rows;production_authorized=$false}|ConvertTo-Json -Depth 8 -Compress
'''
 native=P(os.environ['SystemRoot'])/'System32/WindowsPowerShell/v1.0/powershell.exe'
 raw=subprocess.check_output([str(native),'-NoProfile','-NonInteractive','-Command',command],text=True,timeout=90)
 evidence=json.loads(raw)
 assert evidence['scope']=='READ_ONLY_DISPOSABLE_FIXTURE' and evidence['production_authorized'] is False
 (out/'f09-recovery-acl-diagnostic.json').write_text(json.dumps(evidence,indent=2))
 failed=[x for x in evidence['rows'] if not x['owner_trusted'] or not x['canonical'] or x['violations']]
 print('F09_RECOVERY_ACL_VIOLATIONS',json.dumps(failed),flush=True)
 return failed
def f09_negative_acl_checks(exe):
 # Only fresh, synthetic, hosted fixture roots. No system ancestor ACL change.
 import time,re
 from pywinauto import Desktop
 assert F09_CUSTOM and os.environ.get('RUNNER_ENVIRONMENT')=='github-hosted'
 assert exe.resolve()==(WINDOWS_PROGRAM/'SoknaSetupUi.exe').resolve()
 paths={'program':WINDOWS_PROGRAM,'data':WINDOWS_DATA}
 pins={str(p):sha(p) for p in (exe,WINDOWS_PROGRAM/'payload-manifest.json',WINDOWS_DATA/'setup/windows-services-state.json')}
 native=P(os.environ['SystemRoot'])/'System32/WindowsPowerShell/v1.0/powershell.exe'
 command=r'''
$ErrorActionPreference='Stop'
if($env:RUNNER_ENVIRONMENT-ne'github-hosted'){throw 'F09_DISPOSABLE_REQUIRED'}
$path=if($env:F09_ACL_TARGET-eq'program'){Join-Path $env:ProgramFiles 'SOKNA F09 Disaster Program'}elseif($env:F09_ACL_TARGET-eq'data'){Join-Path $env:ProgramData 'SOKNA F09 Disaster Data'}else{throw 'F09_ACL_TARGET_INVALID'}
if([IO.File]::GetAttributes($path)-band[IO.FileAttributes]::ReparsePoint){throw 'F09_ACL_REPARSE'}
$section=[Security.AccessControl.AccessControlSections]::Access
$acl=[IO.Directory]::GetAccessControl($path,$section)
switch($env:F09_ACL_ACTION){
 'read' { $acl.GetSecurityDescriptorSddlForm($section);break }
 'inject' {
  if($env:F09_ACL_SID-notin@('S-1-5-32-545','S-1-5-80-956008885-3418522649-1831038044-1853292631-2271478464')){throw 'F09_ACL_SID_INVALID'}
  $sid=[Security.Principal.SecurityIdentifier]::new($env:F09_ACL_SID)
  $right=[Security.AccessControl.FileSystemRights]::WriteData
  $rule=[Security.AccessControl.FileSystemAccessRule]::new($sid,$right,[Security.AccessControl.InheritanceFlags]::None,[Security.AccessControl.PropagationFlags]::None,[Security.AccessControl.AccessControlType]::Allow)
  $acl.AddAccessRule($rule)
  [IO.Directory]::SetAccessControl($path,$acl)
  $acl=[IO.Directory]::GetAccessControl($path,$section)
  $proof=@($acl.GetAccessRules($true,$false,[Security.Principal.SecurityIdentifier])|Where-Object{$_.IdentityReference.Value-eq$sid.Value-and-not$_.IsInherited-and$_.AccessControlType-eq'Allow'-and($_.FileSystemRights-band$right)})
  if(!$proof.Count){throw 'F09_EXPLICIT_ACE_NOT_PRESENT'}
  'INJECTED';break
 }
 'restore' {
  if([string]::IsNullOrWhiteSpace($env:F09_ACL_ORIGINAL)){throw 'F09_ACL_ORIGINAL_REQUIRED'}
  $acl.SetSecurityDescriptorSddlForm($env:F09_ACL_ORIGINAL,$section)
  [IO.Directory]::SetAccessControl($path,$acl)
  $actual=[IO.Directory]::GetAccessControl($path,$section).GetSecurityDescriptorSddlForm($section)
  if($actual-cne$env:F09_ACL_ORIGINAL){throw 'F09_ACL_RESTORE_MISMATCH'}
  'RESTORED';break
 }
 default {throw 'F09_ACL_ACTION_INVALID'}
}
'''
 def acl(target,action,sid='',original=''):
  # SDDL stays in memory, not console, receipt or disk.
  env=dict(os.environ,F09_ACL_TARGET=target,F09_ACL_ACTION=action,F09_ACL_SID=sid,F09_ACL_ORIGINAL=original)
  env['PSModulePath']=str(native.parent/'Modules')
  p=subprocess.run([str(native),'-NoProfile','-NonInteractive','-Command',command],env=env,text=True,capture_output=True,timeout=60)
  assert p.returncode==0,'F09_ACL_TEST_'+action.upper()+'_FAILED'
  return p.stdout.strip()
 def entry(should_refuse):
  p=subprocess.Popen([str(exe),'--disaster-recovery'])
  try:
   desktop=Desktop(backend='win32')
   blocked=desktop.window(title='بازیابی مسدود شد',process=p.pid)
   dlg=desktop.window(title='سکنا | پشتیبان و بازیابی حادثه',process=p.pid)
   deadline=time.monotonic()+45
   while time.monotonic()<deadline:
    if blocked.exists(timeout=0.2):
     labels=[x.window_text() for x in blocked.wrapper_object().descendants() if x.is_visible()]
     codes={m for label in labels for m in re.findall(r'\b(?:RECOVERY|INSTALL|WINDOWS|DISASTER)_[A-Z_]{2,85}\b',label)}
     assert should_refuse and codes=={'RECOVERY_CUSTOM_UNTRUSTED_WRITER'},'F09_ACL_REFUSAL_UNEXPECTED'
     return
    if dlg.exists(timeout=0.2) and dlg.is_visible() and dlg.is_enabled():
     assert not should_refuse,'F09_UNTRUSTED_WRITER_ACCEPTED'
     return
    if p.poll() is not None:raise RuntimeError('F09_ACL_ENTRY_EXIT_'+str(p.returncode))
    time.sleep(0.25)
   raise RuntimeError('F09_ACL_ENTRY_TIMEOUT')
  finally:
   if p.poll() is None:
    # No operation is started; only the admission screen is examined.
    p.terminate();p.wait(timeout=15)
 servicing='S-1-5-80-956008885-3418522649-1831038044-1853292631-2271478464'
 cases=[('ordinary_user_program_writer','program','S-1-5-32-545'),('explicit_servicing_program_writer','program',servicing),('explicit_servicing_data_writer','data',servicing)]
 checks={}
 entry(False)
 for label,target,sid in cases:
  original=acl(target,'read')
  assert original.startswith(('D:','D:P')),'F09_ACL_ORIGINAL_INVALID'
  try:
   assert acl(target,'inject',sid)=='INJECTED'
   entry(True)
  finally:
   assert acl(target,'restore',original=original)=='RESTORED'
  entry(False)
  checks[label]=True
 assert all(sha(P(p))==h for p,h in pins.items()),'F09_ACL_TEST_FILES_CHANGED'
 assert not (WINDOWS_DATA/'Installer/disaster-v1/current.json').exists()
 checks['restored_acl_positive_entry']=True
 checks['installed_files_unchanged']=True
 (out/'f09-negative-acl-receipt.json').write_text(json.dumps({'status':'PASS_EXACT_INSTALLED_RECOVERY_ACL_NEGATIVE','checks':checks,'production_authorized':False},indent=2))
 print('F09_ACL_NEGATIVE_PASS',json.dumps(checks),flush=True)

def c82_scm():
 raw=subprocess.check_output(['powershell','-NoProfile','-NonInteractive','-Command',"Get-CimInstance Win32_Service | Where-Object { $_.Name -in @('SoknaRuntime','SoknaPrintWorker','SoknaMaintenanceSupervisor','SoknaApache','SoknaMariaDB') } | Select-Object Name,State,StartMode | ConvertTo-Json -Compress"],text=True)
 return {x['Name']:x for x in json.loads(raw)}
def c82_database_diagnostic(audit_hi,projection_hi):
 # Disposable synthetic DB only, no row contents or hashes leave the runner.
 code=r'''
$cfg=require $argv[1].'/config.php';$d=$cfg['db'];
if($d['name']!=='sokna_ci_c58_target'||!in_array($d['host'],['127.0.0.1','localhost'],true)||(string)$d['port']!=='3306')exit(4);
$pdo=new PDO('mysql:host=127.0.0.1;port=3306;dbname='.$d['name'].';charset=utf8mb4',$d['user'],$d['pass'],[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$a=(string)$argv[2];$o=(string)$argv[3];foreach([$a,$o] as $n)if(!preg_match('/^(0|[1-9][0-9]{0,18})$/D',$n))exit(5);
$pdo->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');$pdo->exec('START TRANSACTION READ ONLY');
$tables=$pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN);sort($tables,SORT_STRING);$out=[];
foreach($tables as $t){
 if(!preg_match('/^[A-Za-z0-9_]+$/D',$t))exit(6);
 $cols=$pdo->query("SHOW COLUMNS FROM `$t`")->fetchAll(PDO::FETCH_COLUMN);
 $pk=$pdo->query("SHOW KEYS FROM `$t` WHERE Key_name='PRIMARY'")->fetchAll(PDO::FETCH_ASSOC);usort($pk,static fn($a,$b)=>(int)$a['Seq_in_index']<=>(int)$b['Seq_in_index']);
 $order=$pk?array_column($pk,'Column_name'):$cols;foreach($cols as $c)if(!preg_match('/^[A-Za-z0-9_]+$/D',$c))exit(7);
 $where=$t==='audit_log'?' WHERE id<='.$a:($t==='public_projection_outbox'?' WHERE sequence_id<='.$o:'');
 $q=$pdo->query("SELECT * FROM `$t`".$where.' ORDER BY `'.implode('`,`',$order).'`');
 $hashes=[];foreach($cols as $c)$hashes[$c]=hash_init('sha256');$count=0;
 while($r=$q->fetch(PDO::FETCH_ASSOC)){foreach($r as $k=>$v)hash_update($hashes[$k],serialize($v)."\n");$count++;}
 $q->closeCursor();$out[$t]=['count'=>$count,'cols'=>array_map('hash_final',$hashes)];
}
$pdo->exec('ROLLBACK');echo json_encode($out,JSON_THROW_ON_ERROR);
'''
 return json.loads(php_run(code,(root,audit_hi,projection_hi)))

def c82_report_delta(before,after_wrong,after_correct):
 def delta(a,b):
  result={}
  for name in sorted(set(a)|set(b)):
   old=a.get(name,{'count':-1,'cols':{}});new=b.get(name,{'count':-1,'cols':{}})
   cols=[c for c in sorted(set(old['cols'])|set(new['cols'])) if old['cols'].get(c)!=new['cols'].get(c)]
   if old['count']!=new['count'] or cols:result[name]={'before_rows':old['count'],'after_rows':new['count'],'changed_columns':cols}
  return result
 j={'status':'DIAGNOSTIC_ONLY','wrong_admin_delta':delta(before,after_wrong),'correct_admin_delta':delta(after_wrong,after_correct),'total_delta':delta(before,after_correct),'production_authorized':False}
 (out/'c82-database-delta.json').write_text(json.dumps(j,indent=2))
 print('C82_DATABASE_DELTA '+json.dumps(j),flush=True)

def c82_child_failure_diagnostic(exe):
 # Diagnostic only, after the exact shipped GUI has refused. No acceptance
 # is granted by a retry; retain the original failure and never copy secrets.
 import ctypes,ctypes.wintypes as wt,uuid
 assert ACTUAL_DATA_ROOT is not None and ACTUAL_PRINT_DATA_ROOT is not None,'C82_DIAGNOSTIC_ROOTS_UNVERIFIED'
 data=ACTUAL_DATA_ROOT
 d=data/'Installer/disaster-v1'
 j=json.loads((d/'current.json').read_text(encoding='utf-8-sig'))
 assert j['Phase']=='activation_pairing'
 tx=j['Transaction'];assert len(tx)==32 and all(c in '0123456789abcdef' for c in tx)
 assert P(j['ArchivePath']).resolve()==(d/tx/'print-worker').resolve()
 k=ctypes.WinDLL('kernel32',use_last_error=True)
 k.CreateFileW.argtypes=[wt.LPCWSTR,wt.DWORD,wt.DWORD,ctypes.c_void_p,wt.DWORD,wt.DWORD,wt.HANDLE]
 k.CreateFileW.restype=wt.HANDLE;k.CloseHandle.argtypes=[wt.HANDLE];k.CloseHandle.restype=wt.BOOL
 handle=k.CreateFileW(str(d/'operation.lock'),0xC0000000,0,None,3,0x80,None)
 assert handle not in (None,ctypes.c_void_p(-1).value),'C82_DIAG_COORDINATOR_LOCK'
 plan=d/tx/('diagnostic-plan-'+uuid.uuid4().hex+'.json')
 try:
  with plan.open('x',encoding='utf-8') as f:
   json.dump(dict(format='sokna-windows-services-pair-plan-v1',schema_version=1,install_root=str(exe.parent),data_root=str(data),print_data_root=str(ACTUAL_PRINT_DATA_ROOT),pairing_base_url='',pairing_code='',start_when_paired=True,recovery_transaction=tx),f)
  # Run the identical installed script. Only stable exception code, type,
  # line number and numeric HResult can leave the disposable runner.
  command=r'''$ErrorActionPreference='Stop';try{& $env:C82_DIAG_SCRIPT -PlanFile $env:C82_DIAG_PLAN | Out-Null;@{result='RETRY_RETURNED_WITHOUT_EXCEPTION';acceptance=$false}|ConvertTo-Json -Compress}catch{$e=$_.Exception;$chain=@();while($null-ne$e){$m=[string]$e.Message;$chain+=@{type=$e.GetType().Name;hresult=$e.HResult;code=$(if($m-match'^[A-Z][A-Z0-9_]{2,100}$'){$m}else{'NON_ALLOWLISTED_MESSAGE'})};$e=$e.InnerException};@{result='PAIRING_DIAGNOSTIC_ONLY';line=[int]$_.InvocationInfo.ScriptLineNumber;chain=$chain;acceptance=$false}|ConvertTo-Json -Depth 6 -Compress}'''
  native=P(os.environ['SystemRoot'])/'System32/WindowsPowerShell/v1.0/powershell.exe'
  result=subprocess.run([str(native),'-NoProfile','-NonInteractive','-Command',command],env=dict(os.environ,C82_DIAG_SCRIPT=str(exe.parent/'pair-windows-services.ps1'),C82_DIAG_PLAN=str(plan)),capture_output=True,text=True,timeout=240)
  # Do not publish stdout/stderr wholesale; parse a single strict JSON receipt.
  safe=json.loads(result.stdout.strip())
  assert safe['result'] in ('RETRY_RETURNED_WITHOUT_EXCEPTION','PAIRING_DIAGNOSTIC_ONLY') and safe['acceptance'] is False
  for x in safe.get('chain',[]):
   assert x['code']=='NON_ALLOWLISTED_MESSAGE' or all(c.isupper() or c.isdigit() or c=='_' for c in x['code'])
  (out/'c82-pairing-child-diagnostic.json').write_text(json.dumps(safe,indent=2))
  print('C82_PAIRING_CHILD_DIAGNOSTIC '+json.dumps(safe),flush=True)
 finally:
  plan.unlink(missing_ok=True)
  k.CloseHandle(handle)

def c82_custom_acl_snapshot(exe):
 # Read-only ACL snapshot of the exact paths checked by the recovery pairing child.
 # It reports only SID, rights, owner and inheritance metadata; no SDDL or secrets.
 import os,subprocess
 assert ACTUAL_DATA_ROOT is not None and ACTUAL_PRINT_DATA_ROOT is not None,'C82_ACL_ROOTS_UNVERIFIED'
 install=P(exe).resolve().parent
 command=r'''
$ErrorActionPreference='Stop'
$service='S-1-5-80-956008885-3418522649-1831038044-1853292631-2271478464'
$trusted=@('S-1-5-18','S-1-5-32-544',[Security.Principal.WindowsIdentity]::GetCurrent().User.Value) | Select-Object -Unique
$ancestors=@($trusted + $service) | Select-Object -Unique
$write=[Security.AccessControl.FileSystemRights]::WriteData -bor [Security.AccessControl.FileSystemRights]::AppendData -bor [Security.AccessControl.FileSystemRights]::WriteAttributes -bor [Security.AccessControl.FileSystemRights]::WriteExtendedAttributes -bor [Security.AccessControl.FileSystemRights]::Delete -bor [Security.AccessControl.FileSystemRights]::DeleteSubdirectoriesAndFiles -bor [Security.AccessControl.FileSystemRights]::ChangePermissions -bor [Security.AccessControl.FileSystemRights]::TakeOwnership
$replace=[Security.AccessControl.FileSystemRights]::Delete -bor [Security.AccessControl.FileSystemRights]::DeleteSubdirectoriesAndFiles -bor [Security.AccessControl.FileSystemRights]::ChangePermissions -bor [Security.AccessControl.FileSystemRights]::TakeOwnership
$targets=@(
 @{role='install';path=$env:C82_ACL_INSTALL},
 @{role='data';path=$env:C82_ACL_DATA},
 @{role='state_file';path=(Join-Path $env:C82_ACL_DATA 'setup\windows-services-state.json')},
 @{role='pair_script';path=(Join-Path $env:C82_ACL_INSTALL 'pair-windows-services.ps1')},
 @{role='bridge';path=(Join-Path $env:C82_ACL_INSTALL 'recovery-pairing-bridge.php')},
 @{role='print_data_root';path=$env:C82_ACL_PRINT}
)
$rows=New-Object System.Collections.Generic.List[object]
foreach($target in $targets){
 $path=[IO.Path]::GetFullPath([string]$target.path)
 if(-not (Test-Path -LiteralPath $path)){ $rows.Add(@{role=$target.role;exists=$false}); continue }
 $item=Get-Item -LiteralPath $path -Force;$depth=0
 while($null -ne $item){
  $acl=Get-Acl -LiteralPath $item.FullName
  try{$ownerSid=(New-Object Security.Principal.NTAccount($acl.Owner)).Translate([Security.Principal.SecurityIdentifier]).Value}catch{$ownerSid=[string]$acl.Owner}
  $leaf=($depth -eq 0);$allowed=if($leaf){$trusted}else{$ancestors};$mask=if($leaf){$write}else{$replace}
  $bad=@()
  foreach($ace in $acl.Access){
   try{$sid=$ace.IdentityReference.Translate([Security.Principal.SecurityIdentifier]).Value}catch{$sid=[string]$ace.IdentityReference}
   if($ace.AccessControlType -eq 'Allow' -and $sid -notin $allowed -and $ace.PropagationFlags -ne 'InheritOnly' -and (($ace.FileSystemRights -band $mask) -ne 0)){
    $bad+=@{sid=$sid;rights=$ace.FileSystemRights.ToString();inherited=[bool]$ace.IsInherited;inheritance=$ace.InheritanceFlags.ToString();propagation=$ace.PropagationFlags.ToString()}
   }
  }
  $rows.Add(@{role=$target.role;depth=$depth;path_role=$(if($leaf){'leaf'}else{'ancestor'});owner_sid=$ownerSid;owner_untrusted=($ownerSid -notin $allowed);protected=$acl.AreAccessRulesProtected;canonical=$acl.AreAccessRulesCanonical;untrusted_writers=$bad})
  $item=$item.Parent;$depth++
 }
}
ConvertTo-Json -InputObject ($rows.ToArray()) -Depth 8 -Compress
'''
 env=dict(os.environ,C82_ACL_INSTALL=str(install),C82_ACL_DATA=str(ACTUAL_DATA_ROOT),C82_ACL_PRINT=str(ACTUAL_PRINT_DATA_ROOT))
 native=P(os.environ['SystemRoot'])/'System32/WindowsPowerShell/v1.0/powershell.exe'
 p=subprocess.run([str(native),'-NoProfile','-NonInteractive','-Command',command],env=env,capture_output=True,text=True,timeout=90)
 assert p.returncode==0,'C82_ACL_SNAPSHOT_FAILED'
 result=json.loads(p.stdout.strip())
 (out/'c82-custom-acl-snapshot.json').write_text(json.dumps({'status':'READ_ONLY_DIAGNOSTIC_ONLY','rows':result,'production_authorized':False},indent=2))
 print('C82_CUSTOM_ACL_SNAPSHOT '+json.dumps(result),flush=True)
 return result


def c82_click(exe,manifest,action,user='',pwd='',expected='',refusal=False,backup_pass=None):
 import time
 from pywinauto import Desktop
 p=subprocess.Popen([str(exe),'--disaster-recovery'])
 try:
  desktop=Desktop(backend='win32')
  dlg=desktop.window(title='سکنا | پشتیبان و بازیابی حادثه',process=p.pid)
  # Distinguish an entry refusal from a missing or delayed GUI.
  import re
  blocked=desktop.window(title='بازیابی مسدود شد',process=p.pid)
  deadline=time.monotonic()+90
  while time.monotonic()<deadline:
   if blocked.exists(timeout=0.2):
    labels=[x.window_text() for x in blocked.wrapper_object().descendants() if x.is_visible()]
    codes=sorted({m for label in labels for m in re.findall(r'\b(?:RECOVERY|INSTALL|WINDOWS|DISASTER)_[A-Z_]{2,85}\b',label)})
    print('F09_RECOVERY_ENTRY_REFUSED',json.dumps(codes),flush=True)
    if F09_CUSTOM and 'RECOVERY_CUSTOM_UNTRUSTED_WRITER' in codes:f09_acl_diagnostic()
    raise RuntimeError('RECOVERY_ENTRY_REFUSED_'+('_'.join(codes) if codes else 'NO_SYMBOLIC_CODE'))
   if p.poll() is not None:raise RuntimeError('RECOVERY_ENTRY_EXIT_'+str(p.returncode))
   if dlg.exists(timeout=0.2) and dlg.is_visible() and dlg.is_enabled():break
   time.sleep(0.25)
  else:
   print('F09_RECOVERY_ENTRY_WINDOW_CLASSES',json.dumps([x.class_name() for x in desktop.windows(process=p.pid) if x.is_visible()]),flush=True)
   raise RuntimeError('RECOVERY_ENTRY_WINDOW_TIMEOUT')
  editors=[x for x in dlg.wrapper_object().descendants() if x.friendly_class_name()=='Edit' and x.is_visible() and x.is_enabled()]
  editors.sort(key=lambda x:(x.rectangle().top,x.rectangle().left))
  assert len(editors)>=5,'C82_GUI_INPUTS_MISSING'
  for editor,value in zip(editors,(str(root),str(manifest),passphrase if backup_pass is None else backup_pass,user,pwd)):
   editor.set_edit_text(value)
  names={'pair':('اتصال عامل بازیابی‌شده','اتصال بازیابی'),'activate':('فعال‌سازی Local','فعال‌سازی Local'),'inspect':('احراز پشتیبان',''),'restore':('بازیابی مقصد آماده','تأیید بازیابی حادثه'),'pending':('احراز مرحله اتصال مجدد','احراز مرحله اتصال مجدد')}
  button,title=names[action]
  dlg.child_window(title=button).wrapper_object().post_message(0x00F5)
  if title:
   confirm=desktop.window(title=title,process=p.pid)
   confirm.wait('exists ready',timeout=30)
   yes=[b for b in confirm.wrapper_object().descendants() if b.friendly_class_name()=='Button' and b.is_enabled() and b.is_visible() and b.window_text().replace('&','')=='Yes']
   assert len(yes)==1,'C82_CONFIRM_NOT_UNIQUE'
   yes[0].post_message(0x00F5)
  deadline=time.monotonic()+900
  while time.monotonic()<deadline:
   labels=[x.window_text() for x in dlg.wrapper_object().descendants() if x.is_visible() and x.friendly_class_name()!='Edit']
   failed=[s for s in labels if s.startswith('عملیات تأیید نشد:')]
   if failed:
    if refusal and expected in failed[0]:return
    codes=sorted(set(re.findall(r'\bRECOVERY_[A-Z_]{2,85}\b',failed[0])))
    print('C82_ACTIVATION_FAILURE_CODES',json.dumps(codes),flush=True)
    raise RuntimeError('C82_ACTIVATION_FAILED: '+failed[0].splitlines()[0])
   if not refusal and any(s.startswith(expected) for s in labels):return
   if refusal and any(s.startswith('عامل بازیابی‌شده و سرویس‌ها احراز شدند.') for s in labels):raise RuntimeError('C82_WRONG_PASSWORD_ACCEPTED')
   time.sleep(1)
  raise RuntimeError('C82_ACTION_TIMEOUT')
 finally:
  if p.poll() is None:
   try:dlg.wrapper_object().close();p.wait(timeout=15)
   except Exception:p.kill();p.wait(timeout=15)

def setup(name):
 config={'data_dir':str(root/'Data'),'db':{'host':'127.0.0.1','port':'3306','name':name,'user':'root','pass':password},'create_database':True,'admin_user':'ci-c58-admin','admin_password':('C82-synthetic-admin-'+os.environ['GITHUB_RUN_ID'] if os.environ.get('SOKNA_C82_ACTIVATION')=='YES' else secrets.token_urlsafe(24)),'cafe_name':'C58 disposable','table_count':3}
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
 if F09_CUSTOM:
  # Use normal installed UI, including explicit confirmation, rather than a
  # self-test shortcut that defaults to the conventional Windows root.
  if phase=='corrupt-cross':
   c82_click(installed_ui,manifest,'inspect',expected='BACKUP_ENGINE_INSPECT_EXIT_',refusal=True)
  elif phase=='restore-cross':
   c82_click(installed_ui,manifest,'inspect',expected='محتوا و رمز schema3 احراز شد؛ مقصد آماده است.')
   c82_click(installed_ui,manifest,'restore',expected='داده Local بازیابی شد.')
  elif phase=='pairing-pending-proof':
   c82_click(installed_ui,manifest,'pending',expected='بازیابی ثبت‌شده و هویت مقصد دوباره احراز شد.')
   c82_click(installed_ui,manifest,'pending',expected='BACKUP_AUTH_FAILED',refusal=True,backup_pass='wrong-fixture-passphrase')
   c82_click(installed_ui,manifest,'pending',expected='بازیابی ثبت‌شده و هویت مقصد دوباره احراز شد.')
  else:raise RuntimeError('F09_CUSTOM_UNEXPECTED_PHASE')
  (d/'gui-receipt.json').write_text(json.dumps({'status':'PASS','phase':phase,'normal_installed_gui':True,'custom_roots':True,'production_authorized':False},indent=2))
  return d
 env=dict(os.environ,SOKNA_C58_NATIVE='YES',SOKNA_C58_PHASE=phase,SOKNA_C58_QA_MANIFEST=manifest,SOKNA_C58_QA_BACKUP_PASSWORD=passphrase)
 exe=installed_ui if os.environ.get('SOKNA_C82_ACTIVATION')=='YES' and cross=='target' else tmp/'c58-ui/SoknaSetupUi.exe'
 p=subprocess.run([str(exe),'--c58-disaster-gui-native',str(d)],env=env,timeout=1100)
 if p.returncode:raise RuntimeError('C58_NATIVE_GUI_EXIT_'+str(p.returncode))
 j=json.loads((d/'gui-receipt.json').read_text(encoding='utf-8-sig'));assert j['status']=='PASS' and all(j['checks'].values()) and not j['operational_ready']
 return d
# Reuse this exact native fixture for a two-runner schema3 transfer. The
# transfer contains ONLY encrypted synthetic test data and redacted fingerprints.
cross=os.environ.get('SOKNA_C59_CROSS_MACHINE','')
if cross:
 assert cross in ('source','target') and os.environ['GITHUB_RUN_ID'].isdigit()
 source_run=os.environ.get('SOKNA_C59_CROSS_SOURCE_RUN_ID',os.environ['GITHUB_RUN_ID'])
 assert source_run.isdigit() and (cross=='target' or source_run==os.environ['GITHUB_RUN_ID'])
 passphrase='C59-synthetic-cross-machine-only-'+source_run
 source='sokna_ci_c58_source';target='sokna_ci_c58_target'
 machine=subprocess.check_output(['powershell','-NoProfile','-NonInteractive','-Command',"(Get-ItemProperty 'HKLM:\\SOFTWARE\\Microsoft\\Cryptography').MachineGuid"],text=True).strip()
 assert len(machine)>15
 machine_pin=hashlib.sha256(machine.encode()).hexdigest()
 media=root/'Data/guest-media/qa-c59-proof.txt'
 # Use the actual C58 financial fixture contract and product settlement service,
 # adding a historical agent and destination through the existing DB schema.
 common=r'''$root=$argv[1];$cfg=require $root.'/config.php';require $root.'/Web/bootstrap.php';$core=sokna_local_bootstrap($cfg);$pdo=$core->database();if(!in_array($cfg['db']['name'],['sokna_ci_c58_source','sokna_ci_c58_target'],true))exit(4);'''
 seed=common+r'''
$actor=$pdo->query("SELECT id,role FROM users WHERE username='ci-c58-admin'")->fetch(PDO::FETCH_ASSOC);
$clock=$core->businessClock()->assignment();
$table=(int)$pdo->query('SELECT id FROM cafe_tables ORDER BY id LIMIT 1')->fetchColumn();
$pdo->prepare("INSERT INTO table_sessions(public_token,table_id,status,live_table_guard,business_date,business_shift_key,business_shift_label,business_cutoff_snapshot) VALUES(?,?,'active',?,?,?,?,?)")->execute(['qa-c59-session',$table,$table,$clock['business_date'],$clock['shift_key'],$clock['shift_label'],$clock['cutoff']]);
$sid=(int)$pdo->lastInsertId();
$pdo->exec("INSERT INTO categories(category_key,name) VALUES('qa-c59-cat','QA C59 category')");
$cat=(int)$pdo->lastInsertId();
$pdo->prepare("INSERT INTO items(item_code,category_id,name,price) VALUES('QA-C59-ITEM',?,'QA C59 item',100000)")->execute([$cat]);$item=(int)$pdo->lastInsertId();
$pdo->prepare("INSERT INTO orders(public_code,client_token,table_id,session_id,order_source,status,total_amount,business_order_number,business_date,business_shift_key,business_shift_label,business_cutoff_snapshot) VALUES('qa-c59-order','qa-c59-token',?,?,'staff','accounted',200000,70001,?,?,?,?)")->execute([$table,$sid,$clock['business_date'],$clock['shift_key'],$clock['shift_label'],$clock['cutoff']]);$oid=(int)$pdo->lastInsertId();
$pdo->prepare("INSERT INTO order_items(order_id,item_id,item_name,unit_price,quantity,ordered_quantity,preparation_station,line_total) VALUES(?,?,'QA C59 item',100000,2,2,'hot_bar',200000)")->execute([$oid,$item]);$line=(int)$pdo->lastInsertId();
$core->tax()->setEnabled(false,$actor);
$a=$core->settlements()->account($sid);
$args=['session_id'=>$sid,'expected_session_id'=>$sid,'expected_remaining_total'=>$a['remaining_total'],'expected_signature'=>$a['signature'],'mode'=>'itemized','destination'=>'direct','selection'=>[['order_item_id'=>$line,'quantity'=>1]],'request_id'=>'qa-c59-settle','print_receipt'=>false];
$r=$core->settlements()->review($args,$actor);$args['tenders']=[['type'=>'cash','amount'=>$r['total']]];$r=$core->settlements()->settle($args,$actor);
if((int)($r['settlement_id']??0)<1)throw new RuntimeException('C59_REAL_FINANCE_FIXTURE');
$t=$core->windowsServicesPairing()->create($actor,'C59 synthetic historical agent');
$pair=$core->windowsServicesPairing()->exchange($t['pairing_code'],'127.0.0.1');
$token=$pair['bundle']['print_agent_token'];$core->windowsServicesPairing()->confirm($t['pairing_code'],'127.0.0.1');
$print=$core->printing();$agent=$print->authenticate($token);
$print->heartbeat($agent,['agent_version'=>'6.2.13','sqlite_health'=>'ok','printers'=>[['name'=>'C59-NO-SPOOL','automation_capable'=>true,'driver'=>'C59 synthetic','port'=>'DISPOSABLE_NO_SPOOL']]]);
$print->configureDestination('prep_shared',['agent_id'=>(int)$agent['id'],'windows_queue_name'=>'C59-NO-SPOOL','active'=>true],$actor);
$print->enqueueTest('prep_shared','c59-old-01',$actor);
$print->enqueueTest('prep_shared','c59-old-02',$actor);
$claim=$print->claim($agent,['request_id'=>'c59-old-claim','agent_version'=>'6.2.13','protocol_version'=>4,'limit'=>1,'ready_destination_keys'=>['prep_shared']]);
if(count($claim['jobs'])!==1)throw new RuntimeException('C59_OLD_ATTEMPT');
$pdo->exec("INSERT INTO settings(setting_key,setting_value) VALUES('qa.c59.cross.marker','preserve-5917')");
echo json_encode(['agent_id'=>(int)$agent['id'],'old_token_hash'=>hash('sha256',$token),'old_attempt_id'=>(int)$claim['jobs'][0]['attempt']['id']],JSON_THROW_ON_ERROR);
'''
 fingerprint=common+r'''
$tables=['users','table_sessions','orders','order_items','settlement_records','settlement_record_lines','settlement_tender_allocations','subscriber_ledger','categories','items','print_destinations'];
$out=[];foreach($tables as $t){$rows=$pdo->query('SELECT * FROM '.chr(96).$t.chr(96))->fetchAll(PDO::FETCH_NUM);$lines=[];foreach($rows as $row)$lines[]=json_encode($row,JSON_THROW_ON_ERROR);sort($lines,SORT_STRING);$out[$t]=['count'=>count($lines),'sha256'=>hash('sha256',implode("\n",$lines))];}
echo json_encode($out,JSON_THROW_ON_ERROR);
'''
 transfer=tmp/'c59-transfer'
 if cross=='source':
  source_id=setup(source)
  seeded=json.loads(php_run(seed,(root,)))
  media.parent.mkdir(parents=True,exist_ok=True);media.write_bytes(b'C59 synthetic private media witness 20261217')
  before=json.loads(php_run(fingerprint,(root,)))
  assert before['orders']['count']>0 and before['settlement_records']['count']>0 and before['settlement_tender_allocations']['count']>0
  d=gui('export');manifest=P((d/'manifest-path.txt').read_text(encoding='utf-8-sig').strip());(d/'manifest-path.txt').unlink()
  stream=manifest.with_name(manifest.name.removesuffix('.recovery.json')+'.skbf')
  transfer.mkdir(exist_ok=False);shutil.copy2(manifest,transfer/manifest.name);shutil.copy2(stream,transfer/stream.name)
  proof={'status':'SOURCE_SYNTHETIC_EXPORT_ONLY','source_machine_sha256':machine_pin,'source_id':source_id,'source_web_sha256':sha(candidate[0]),'manifest':manifest.name,'manifest_sha256':sha(manifest),'stream_sha256':sha(stream),'fingerprints':before,'media_sha256':sha(media),'agent':seeded,'source_unchanged':json.loads(php_run(fingerprint,(root,)))==before}
  proof['activation_admin_fixture']=os.environ.get('SOKNA_C82_ACTIVATION')=='YES'
  assert proof['source_unchanged'];(transfer/'source-receipt.json').write_text(json.dumps(proof,indent=2));(out/'cross-source-receipt.json').write_text(json.dumps(proof,indent=2))
  raise SystemExit(0)
 transfer=P.cwd()/'cross-transfer';proof=json.loads((transfer/'source-receipt.json').read_text(encoding='utf-8-sig'))
 checks={'source_receipt_status':proof['status']=='SOURCE_SYNTHETIC_EXPORT_ONLY','distinct_machine_guid_sha256':proof['source_machine_sha256']!=machine_pin,'exact_source_web_sha256':proof['source_web_sha256']==source_web_sha,'exact_target_web_sha256':sha(candidate[0])==target_web_sha,'source_preserved':proof['source_unchanged'] is True}
 if F09_CUSTOM and os.environ.get('SOKNA_C82_ACTIVATION')=='YES':
  checks['activation_admin_fixture']=proof.get('activation_admin_fixture') is True
 if hn5:
  expected_receipt='3b3ad931babb162d09ee2dd0c3bddba253cee94a3aa26c5efe4fca871617965a'
  if os.environ.get('SOKNA_C82_TARGET_ONLY')=='YES' and source_run!=os.environ['GITHUB_RUN_ID']:
   if F10_DUAL_ROOT and source_run=='51701779531':
    expected_receipt='bc3f61e57d9c406300bb4fe5aa8e154790eff38ed62862ef12572494271cc6f4'
   else:
    assert source_run==('51015751859' if F09_CUSTOM else '50745759567')
    expected_receipt='17e3b4352ca888f5bf3f4f1b2b18b886521b57ad6588c62448e8affb91fcfc34' if F09_CUSTOM else '333a4555e5283a111347c0e76134df59ff56672bba5127e0521cf7bf00e640b7'
   assert os.environ['SOKNA_C70_SOURCE_RECEIPT_SHA256']==expected_receipt
  elif os.environ.get('SOKNA_C70_PAIRING_PROOF')=='YES' and source_run==os.environ['GITHUB_RUN_ID']:
   expected_receipt=os.environ['SOKNA_C70_SOURCE_RECEIPT_SHA256']
   assert len(expected_receipt)==64 and all(c in '0123456789abcdef' for c in expected_receipt)
  checks['exact_source_receipt_sha256']=sha(transfer/'source-receipt.json')==expected_receipt
 (out/'cross-admission-receipt.json').write_text(json.dumps({'checks':checks,'source_machine_sha256':proof['source_machine_sha256'],'target_machine_sha256':machine_pin,'target_web_sha256':sha(candidate[0]),'source_web_sha256':proof['source_web_sha256'],'production_authorized':False},indent=2))
 for k,v in checks.items():
  if not v:raise RuntimeError('C65_ADMISSION_'+k.upper())
 manifest=transfer/proof['manifest'];stream=manifest.with_name(manifest.name.removesuffix('.recovery.json')+'.skbf')
 assert sha(manifest)==proof['manifest_sha256'] and sha(stream)==proof['stream_sha256']
 if source_run=='50055281555':
  assert sha(manifest)=='09d452930ac426edafdbea6f002036cbb4e99c79c938410e5b5261580183b0f1' and sha(stream)=='2f2c5d0563e689faf3689549081cb845e7dd6b3c21fdc575440423fe3ddfc988'
 if hn5:
  import urllib.request,http.cookiejar
  infra=json.loads((root/'Infrastructure/infrastructure-state.json').read_text(encoding='utf-8-sig'))
  base='http://127.0.0.1:'+str(infra['endpoints']['local_web']['port'])
  session=urllib.request.build_opener(urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar()))
  def api(action,body=None):
   req=urllib.request.Request(base+'/setup/api.php?action='+action,data=None if body is None else json.dumps(body).encode(),headers={'Content-Type':'application/json'})
   with session.open(req,timeout=420) as response:return json.load(response)
  st=api('status');assert st['success'] and st['preflight']['ok'] and st['setup']['state']=='new'
  config=dict(csrf=st['csrf'],data_dir=str(root/'Data'),db=dict(host='127.0.0.1',port='3306',name=target,user='root',password=password,**{'pass':password}),create_database=True,admin_user='ci-c65-admin',admin_password=secrets.token_urlsafe(24),cafe_name='C65 disposable',table_count=3)
  res=api('install_new',config);assert res['success'] and res['state']=='installed' and res['health']['migrations_applied']==98
  target_id=json.loads((root/'install.lock').read_text(encoding='utf-8-sig'))['installation_id']
  st=api('status');assert st['setup']['installed'] and st['setup']['binding_current']
  with session.open(base+'/login.php',timeout=30) as resp:
   assert resp.status==200 and resp.headers.get('X-Sokna-Build')=='3.0.0-g6.2-workspace.231hn5-bound-recovery-20261218'
  (out/'hn5-clean-receipt.json').write_text(json.dumps({'status':'PASS_EXACT_HN5_CLEAN_WEB_HTTP_SETUP','web_sha256':target_web_sha,'native_windows':True,'actual_http_setup':True,'migration_count':98,'binding_current':True,'login_readback':True,'production_authorized':False},indent=2))
 else:target_id=setup(target)
 assert target_id!=proof['source_id']
 data=WINDOWS_DATA;q=WINDOWS_DATA/'print-worker';assert not q.exists()
 c82=os.environ.get('SOKNA_C82_ACTIVATION')=='YES'
 if c82:
  assert hn5 and cross=='target'
  installed_ui=c82_install()
  # The installed GUI and its pairing child enforce the real ACL policy.
  # The extra read-only ACL snapshot is diagnostic only; it is not an
  # independently implemented acceptance gate that can reject valid roots.
  if not F10_DUAL_ROOT:
   acl_rows=c82_custom_acl_snapshot(installed_ui)
   if not isinstance(acl_rows,list): acl_rows=[acl_rows]
   checked_roles={'data','state_file','pair_script','bridge'}
   acl_violations=[r for r in acl_rows if r.get('role') in checked_roles and (r.get('owner_untrusted') or r.get('untrusted_writers'))]
   acl_preflight={'status':'BLOCKED' if acl_violations else 'PASS','violations':acl_violations,'production_authorized':False}
   (out/'c82-custom-acl-preflight.json').write_text(json.dumps(acl_preflight,indent=2))
   print('C82_CUSTOM_ACL_PREFLIGHT '+json.dumps(acl_preflight),flush=True)
   if acl_violations: raise RuntimeError('C82_CUSTOM_ROOT_ACL_UNTRUSTED')
  # Resolve the independent roots only from the completed installer transaction plan.
  assert ACTUAL_DATA_ROOT is not None and ACTUAL_PRINT_DATA_ROOT is not None,'C82_ACTUAL_ROOTS_UNVERIFIED'
  data=ACTUAL_DATA_ROOT;q=ACTUAL_PRINT_DATA_ROOT
  if F10_DUAL_ROOT:
   assert data== (P(os.environ['ProgramData'])/'SOKNA').resolve(),'C82_MAIN_ROOT_MISMATCH'
   assert q==(WINDOWS_DATA/'print-worker').resolve() and q!=data,'C82_PRINT_ROOT_MISMATCH'
  if os.environ.get('SOKNA_F09_ACL_ONLY')=='YES':
   f09_negative_acl_checks(installed_ui)
   raise SystemExit(0)
 # A bit-flipped authenticated ciphertext with a corrected outer hash MUST fail
 # cryptographic inspection, not just the preflight checksum.
 bad=tmp/'c59-corrupt';bad.mkdir();shutil.copy2(stream,bad/stream.name)
 bs=bad/stream.name
 with bs.open('r+b') as f:
  f.seek(-1,2);v=f.read(1);f.seek(-1,2);f.write(bytes([v[0]^1]))
 bm=json.loads(manifest.read_text(encoding='utf-8-sig'));bm['business_backup']['sha256']=sha(bs);(bad/manifest.name).write_text(json.dumps(bm))
 # Native backup preflight also requires the declared size to agree (unchanged).
 gui('corrupt-cross',str(bad/manifest.name))
 assert query("SELECT COUNT(*) FROM settings WHERE setting_key='qa.c59.cross.marker'",target)=='0'
 gui('restore-cross',str(manifest))
 after=json.loads(php_run(fingerprint,(root,)))
 journal=data/'Installer/disaster-v1/current.json'
 assert journal.exists(),'HN5_RECOVERY_JOURNAL_NOT_FOUND'
 assert after==proof['fingerprints'],'BUSINESS_FINGERPRINT_MISMATCH'
 assert sha(media)==proof['media_sha256']
 assert query("SELECT setting_value FROM settings WHERE setting_key='installation.id'",target)==target_id
 assert query("SELECT setting_value FROM settings WHERE setting_key='qa.c59.cross.marker'",target)=='preserve-5917'
 agent=int(proof['agent']['agent_id']);assert agent>0
 assert query(f"SELECT COUNT(*) FROM print_agents WHERE id={agent} AND active=1 AND retired_at IS NULL AND last_error='disaster_reenrollment_required' AND token_hash<>'{proof['agent']['old_token_hash']}'",target)=='1'
 assert query(f"SELECT COUNT(*) FROM print_destinations WHERE destination_key='prep_shared' AND agent_id={agent} AND windows_queue_name='C59-NO-SPOOL'",target)=='1'
 assert query("SELECT COUNT(*) FROM print_jobs WHERE recovery_archived_at IS NOT NULL AND destination_key='prep_shared'",target)=='2'
 # Migration 0098 archives the parent jobs and claim requests, not attempt rows.
 old_attempt=int(proof['agent']['old_attempt_id']);assert old_attempt>0
 assert query(f"SELECT COUNT(*) FROM print_attempts a JOIN print_jobs j ON j.id=a.job_id WHERE a.id={old_attempt} AND a.agent_id={agent} AND j.recovery_archived_at IS NOT NULL AND a.state='reserved'",target)=='1'
 assert query("SELECT COUNT(*) FROM print_claim_requests WHERE recovery_archived_at IS NOT NULL AND response_snapshot_json IS NULL",target)=='1'
 if hn5:
  jr=json.loads(journal.read_text(encoding='utf-8-sig'));assert jr['CommitProtocol']=='sokna-bound-disaster-commit-v1' and len(jr['RestoreOperation'])==16 and jr['SourceSha']==sha(stream)
  (out/'hn5-bound-commit-receipt.json').write_text(json.dumps({'status':'PASS_HN5_NATIVE_GUI_BOUND_COMMIT','target_web_sha256':target_web_sha,'source_web_sha256':source_web_sha,'source_sha256':sha(stream),'transaction_id':jr['Transaction'],'restore_operation':jr['RestoreOperation'],'operational_ready':False,'production_authorized':False},indent=2))
 assert not q.exists()
 j=json.loads(journal.read_text(encoding='utf-8-sig'));assert j['Phase']=='local_restore_committed_pairing_pending'
 (out/'cross-machine-receipt.json').write_text(json.dumps({'status':'PASS_DISTINCT_WINDOWS_SCHEMA3_GUI_FINANCE_MEDIA','source_machine_sha256':proof['source_machine_sha256'],'target_machine_sha256':machine_pin,'distinct_machine':True,'exact_web_sha256':sha(candidate[0]),'encrypted_transfer_sha256':sha(stream),'corrupt_stream_refused':True,'source_unchanged':True,'business_fingerprints_preserved':after,'media_preserved':True,'settings_preserved':True,'target_identity_preserved':True,'agent_identity_destination_preserved':True,'old_token_invalidated':True,'old_jobs_attempts_archived':True,'old_local_queue_absent':True,'native_pairing_tested':False,'operational_ready':False,'production_authorized':False},indent=2))
 if os.environ.get('SOKNA_C70_PAIRING_PROOF')=='YES':
  assert hn5 and cross=='target'
  before_journal=sha(journal)
  gui('pairing-pending-proof',str(manifest))
  assert sha(journal)==before_journal and not q.exists()
  assert query("SELECT COUNT(*) FROM print_jobs WHERE recovery_archived_at IS NOT NULL AND destination_key='prep_shared'",target)=='2'
  assert after==json.loads(php_run(fingerprint,(root,)))
  (out/'c70-pairing-admission-receipt.json').write_text(json.dumps({'status':'PASS_NATIVE_RECOVERY_PAIRING_ADMISSION_ONLY','journal_sha256':before_journal,'journal_preserved':True,'business_fingerprints_preserved':True,'active_queue_absent':True,'old_jobs_archived':True,'scm_activation_tested':False,'native_pairing_tested':False,'operational_ready':False,'production_authorized':False},indent=2))
 if c82:
  pre=json.loads(journal.read_text(encoding='utf-8-sig'))
  archive=P(pre['ArchivePath'])
  archived={name:sha(archive/name) for name in pre['QueueFiles']}
  assert archived==pre['QueueFiles'] and not q.exists()
  fenced=c82_scm()
  assert all(fenced[n]['State']=='Stopped' and fenced[n]['StartMode']=='Disabled' for n in ('SoknaApache','SoknaMaintenanceSupervisor','SoknaRuntime','SoknaPrintWorker'))
  token_before=query(f'SELECT token_hash FROM print_agents WHERE id={agent}',target)
  audit_hi=int(query('SELECT COALESCE(MAX(id),0) FROM audit_log',target))
  projection_hi=int(query('SELECT COALESCE(MAX(sequence_id),0) FROM public_projection_outbox',target))
  db_before=c82_database_diagnostic(audit_hi,projection_hi)
  c82_click(installed_ui,manifest,'pair','ci-c58-admin','wrong-disposable-admin-password','BACKUP_ENGINE_EXPORT_EXIT_1',True)
  assert query(f'SELECT token_hash FROM print_agents WHERE id={agent}',target)==token_before
  assert c82_scm()['SoknaApache']['State']=='Stopped'
  db_wrong=c82_database_diagnostic(audit_hi,projection_hi)
  try:
   c82_click(installed_ui,manifest,'pair','ci-c58-admin','C82-synthetic-admin-'+source_run,'عامل بازیابی‌شده و سرویس‌ها احراز شدند.')
  except RuntimeError as err:
   c82_report_delta(db_before,db_wrong,c82_database_diagnostic(audit_hi,projection_hi))
   if 'RECOVERY_PAIRING_CHILD_REFUSED' in str(err) or 'RECOVERY_REFUSED_OR_FAILED' in str(err):
    try:
     c82_child_failure_diagnostic(installed_ui)
     child=json.loads((out/'c82-pairing-child-diagnostic.json').read_text(encoding='utf-8-sig'))
     if any(x.get('code')=='RECOVERY_CUSTOM_UNTRUSTED_WRITER' for x in child.get('chain',[])):
      c82_custom_acl_snapshot(installed_ui)
    except Exception as diagnostic:
     (out/'c82-pairing-child-diagnostic-failure.json').write_text(json.dumps({'type':type(diagnostic).__name__,'acceptance':False}))
   raise
  c82_report_delta(db_before,db_wrong,c82_database_diagnostic(audit_hi,projection_hi))
  paired=json.loads(journal.read_text(encoding='utf-8-sig'))
  assert paired['Phase']=='activation_ready' and paired['ActivationAgentId']==agent
  assert paired['ActivationAuditHighwater']==str(audit_hi) and paired['ActivationProjectionHighwater']==str(projection_hi)
  assert query(f"SELECT COUNT(*) FROM audit_log WHERE id>{audit_hi} AND entity_type='print_agent' AND entity_id='{agent}' AND action IN ('printing.agent_token_rotation_prepared','printing.agent_token_rotated')",target)=='2'
  assert query(f"SELECT COUNT(*) FROM audit_log WHERE id>{audit_hi}",target)=='2'
  assert query(f"SELECT COUNT(*) FROM public_projection_outbox WHERE sequence_id>{projection_hi} AND event_type='audit_log.insert' AND aggregate_type='audit_log' AND aggregate_id='*' AND model_keys='reports' AND attempt_count=0 AND delivered_at IS NULL AND last_attempt_at IS NULL",target)=='2'
  assert query(f"SELECT COUNT(*) FROM public_projection_outbox WHERE sequence_id>{projection_hi}",target)=='2'
  assert query(f"SELECT COUNT(*) FROM public_projection_model_targets t JOIN public_projection_outbox o ON t.last_sequence=o.sequence_id WHERE t.model_key='reports' AND o.sequence_id=(SELECT MAX(sequence_id) FROM public_projection_outbox WHERE sequence_id>{projection_hi}) AND t.updated_at=o.created_at",target)=='1'
  assert query(f"SELECT COUNT(*) FROM print_agents WHERE id={agent} AND active=1 AND retired_at IS NULL AND token_hash<>'{token_before}'",target)=='1'
  services=c82_scm()
  assert services['SoknaApache']['State']=='Stopped' and services['SoknaMaintenanceSupervisor']['State']=='Stopped'
  assert all(services[n]['State']=='Running' for n in ('SoknaRuntime','SoknaPrintWorker','SoknaMariaDB'))
  c82_click(installed_ui,manifest,'activate',expected='Local فعال شد.')
  receipt=json.loads((archive.parent/'activation-receipt.json').read_text(encoding='utf-8-sig'))
  assert receipt['Phase']=='activation_complete' and receipt['ActivationAgentId']==agent and not journal.exists()
  if F09_CUSTOM:
   for item in (pre,paired,receipt):
    assert P(item['WindowsInstallRoot']).resolve()==WINDOWS_PROGRAM.resolve()
    assert P(item['WindowsDataRoot']).resolve()==ACTUAL_DATA_ROOT
   assert not journal.exists() and ACTUAL_DATA_ROOT.resolve()!=ACTUAL_PRINT_DATA_ROOT.resolve()
   assert ACTUAL_PRINT_DATA_ROOT.resolve()==(WINDOWS_DATA/'print-worker').resolve()
   assert not (P(os.environ['ProgramData'])/'SOKNA'/'print-worker').exists()
   assert not (P(os.environ['ProgramFiles'])/'SOKNA Windows Services'/'SoknaSetupUi.exe').exists()
   (out/'f09-custom-roots-recovery.json').write_text(json.dumps({'status':'PASS_CUSTOM_PROGRAM_AND_PRINT_ROOTS_ACTUAL_GUI_RECOVERY','program_root_bound':True,'main_data_root_bound':True,'print_data_root_bound':True,'journal_consumed_after_activation':True,'default_print_root_not_used':True,'actual_installed_gui':True,'production_authorized':False},indent=2))
  assert all(s['State']=='Running' for s in c82_scm().values())
  assert {name:sha(archive/name) for name in archived}==archived
  assert after==json.loads(php_run(fingerprint,(root,)))
  assert sha(media)==proof['media_sha256']
  assert query("SELECT COUNT(*) FROM print_jobs WHERE recovery_archived_at IS NOT NULL AND destination_key='prep_shared'",target)=='2'
  assert query(f"SELECT COUNT(*) FROM print_attempts a JOIN print_jobs j ON j.id=a.job_id WHERE a.id={old_attempt} AND a.agent_id={agent} AND j.recovery_archived_at IS NOT NULL AND a.state='reserved'",target)=='1'
  (out/'c82-activation-receipt.json').write_text(json.dumps({'status':'PASS_C81_PACKED_RECOVERY_LOCAL_ACTIVATION','actual_packed_ui':True,'actual_windows_scm':True,'actual_mariadb':True,'wrong_admin_refused':True,'same_agent_reconnected':True,'apache_fenced_until_explicit_activation':True,'old_queue_unchanged':True,'business_fingerprints_preserved':True,'old_jobs_archived':True,'local_http_health':True,'public_reenrollment_tested':False,'physical_print_tested':False,'production_authorized':False},indent=2))
 if os.environ.get('SOKNA_C69_ACTIVATION')=='YES':
  assert hn5 and cross=='target' and j['Phase']=='local_restore_committed_pairing_pending'
  # Native PHP/MariaDB boundary only. No writer activation and no spool assertion.
  rotation=common+r'''
$agentId=(int)$argv[2];$pairing=$core->windowsServicesPairing();$printing=$core->printing();
$actor=$pdo->query("SELECT id,role FROM users WHERE role='admin' ORDER BY id LIMIT 1")->fetch(PDO::FETCH_ASSOC);
if(!$actor)throw new RuntimeException('C69_NO_RESTORED_ADMIN');
$before=$pdo->query("SELECT token_hash FROM print_agents WHERE id=".$agentId)->fetchColumn();
$count=(int)$pdo->query("SELECT COUNT(*) FROM print_agents")->fetchColumn();
$ticket=$pairing->createRotation($actor,$agentId,'C69 recovery reconnect');
$code=$ticket['pairing_code'];
$first=$pairing->exchange($code,'127.0.0.1');
$again=$pairing->exchange($code,'127.0.0.1');
$token=$first['bundle']['print_agent_token'];
if($again['pairing_id']!==$first['pairing_id']||$again['bundle']['print_agent_token']!==$token)throw new RuntimeException('C69_EXCHANGE_RETRY');
if($pdo->query("SELECT token_hash FROM print_agents WHERE id=".$agentId)->fetchColumn()!==$before)throw new RuntimeException('C69_PRECONFIRM_MUTATION');
try{$printing->authenticate($token);throw new RuntimeException('C69_PRECONFIRM_AUTH_ALLOWED');}catch(\Sokna\Local\Domain\Printing\PrintException $e){}
$confirm=$pairing->confirm($code,'127.0.0.1');
$retry=$pairing->confirm($code,'127.0.0.1');
if(!$confirm['confirmed']||$confirm['idempotent']||!$retry['confirmed']||!$retry['idempotent']||$retry['pairing_id']!==$confirm['pairing_id'])throw new RuntimeException('C69_CONFIRM_RETRY');
$agent=$printing->authenticate($token);
if((int)$agent['id']!==$agentId||(int)$pdo->query("SELECT COUNT(*) FROM print_agents")->fetchColumn()!==$count)throw new RuntimeException('C69_AGENT_IDENTITY');
if($pdo->query("SELECT token_hash FROM print_agents WHERE id=".$agentId)->fetchColumn()!==hash('sha256',$token))throw new RuntimeException('C69_TOKEN_BINDING');
$args=['request_id'=>'c59-old-claim','agent_version'=>'6.2.13','protocol_version'=>4,'limit'=>1,'ready_destination_keys'=>['prep_shared']];
try{$printing->claim($agent,$args);throw new RuntimeException('C69_ARCHIVED_CLAIM_REPLAYED');}catch(\Sokna\Local\Domain\Printing\PrintException $e){if($e->errorCode!=='disaster_print_archived')throw $e;}
$args['request_id']='c69-empty-after-restore';$empty=$printing->claim($agent,$args);
if(count($empty['jobs'])!==0)throw new RuntimeException('C69_OLD_JOBS_VISIBLE');
$printing->heartbeat($agent,['agent_version'=>'6.2.13','sqlite_health'=>'ok','printers'=>[['name'=>'C59-NO-SPOOL','automation_capable'=>true,'driver'=>'C69 synthetic','port'=>'DISPOSABLE_NO_SPOOL']]]);
$job=$printing->enqueueTest('prep_shared','c69-new-test',$actor);
$args['request_id']='c69-new-claim';$new=$printing->claim($agent,$args);
if(count($new['jobs'])!==1||!isset($new['jobs'][0]['attempt']['id']))throw new RuntimeException('C69_NEW_CLAIM');
$attempt=(int)$new['jobs'][0]['attempt']['id'];$st=$pdo->prepare("SELECT COUNT(*) FROM print_attempts a JOIN print_jobs j ON j.id=a.job_id WHERE a.id=? AND j.id=? AND j.recovery_archived_at IS NULL AND a.agent_id=?");$st->execute([$attempt,(int)$job['job_id'],$agentId]);if((int)$st->fetchColumn()!==1)throw new RuntimeException('C69_NEW_JOB_IDENTITY');
$again=$printing->claim($agent,$args);
if(!$again['idempotent']||(int)$again['jobs'][0]['attempt']['id']!==$attempt)throw new RuntimeException('C69_NEW_CLAIM_RETRY');
echo json_encode(['status'=>'PASS_NATIVE_RESTORED_DB_PAIRING_AND_CLAIM_BOUNDARY','same_agent'=>true,'preconfirm_token_rejected'=>true,'exchange_retry'=>true,'confirm_retry'=>true,'old_claim_rejected'=>true,'old_jobs_invisible'=>true,'new_test_claim_idempotent'=>true,'actual_spool'=>false,'scm_activation'=>false,'operational_ready'=>false,'production_authorized'=>false],JSON_THROW_ON_ERROR);
'''
  result=json.loads(php_run(rotation,(root,str(agent))))
  assert result['status']=='PASS_NATIVE_RESTORED_DB_PAIRING_AND_CLAIM_BOUNDARY'
  assert json.loads((data/'Installer/disaster-v1/current.json').read_text(encoding='utf-8-sig'))==j
  assert subprocess.check_output(['powershell','-NoProfile','-NonInteractive','-Command',"(Get-Service SoknaApache).Status.ToString()"],text=True).strip()=='Stopped'
  result.update(native_windows=True,real_mariadb=True,target_web_sha256=target_web_sha,restore_transaction=j['Transaction'],writer_fence_preserved=True)
  (out/'c69-pairing-claim-receipt.json').write_text(json.dumps(result,indent=2))
 raise SystemExit(0)

passphrase='fixture-'+secrets.token_urlsafe(24)
source='sokna_ci_c58_source';target='sokna_ci_c58_target'
source_id=setup(source)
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
data=WINDOWS_DATA;q=data/'print-worker'
mode=os.environ['SOKNA_C58_FIXTURE'];assert mode in ('fresh','retained-queue')
assert not q.exists()
queue_pin=None
if mode=='retained-queue':
 q.mkdir(parents=True)
 # sqlite3.Connection.__exit__ commits/rolls back, but does NOT close.
 # Match the real quiesced print-worker boundary before attempting Directory.Move.
 from contextlib import closing
 with closing(sqlite3.connect(q/'queue.db')) as c:
  with c:
   c.execute('CREATE TABLE local_jobs(attempt_id INTEGER PRIMARY KEY,state TEXT,local_receipt_id TEXT)')
   c.execute("INSERT INTO local_jobs VALUES(5817,'Unknown','disposable-old-receipt')")
  c.execute('PRAGMA wal_checkpoint(TRUNCATE)').fetchall()
  assert c.execute('PRAGMA quick_check').fetchone()==('ok',)
 queue_pin=sha(q/'queue.db')
 # Exercise the actual Windows rename boundary before the product action.
 # No byte changes and no old queue is dropped.
 probe=q.with_name('print-worker-c59-preflight')
 assert not probe.exists()
 q.rename(probe);probe.rename(q)
 assert sha(q/'queue.db')==queue_pin
# Deliberate native lock only in the disposable retained-queue test.
# Hold a file handle without FILE_SHARE_DELETE so the actual archive move fails.
import ctypes
from ctypes import wintypes
k=ctypes.WinDLL('kernel32',use_last_error=True)
k.CreateFileW.argtypes=[wintypes.LPCWSTR,wintypes.DWORD,wintypes.DWORD,wintypes.LPVOID,wintypes.DWORD,wintypes.DWORD,wintypes.HANDLE]
k.CreateFileW.restype=wintypes.HANDLE
k.CloseHandle.argtypes=[wintypes.HANDLE]
k.CloseHandle.restype=wintypes.BOOL
h=k.CreateFileW(str(q/'queue.db'),0x80000000,3,None,3,0x80,None)
assert h not in (None,ctypes.c_void_p(-1).value)
try:
 gui('archive-blocked',manifest)
finally:
 assert k.CloseHandle(h)
jd=data/'Installer/disaster-v1/current.json'
blocked=json.loads(jd.read_text(encoding='utf-8-sig'))
assert blocked['Phase']=='archive_planned' and sha(q/'queue.db')==queue_pin
assert not P(blocked['ArchivePath']).exists()
assert query("SELECT COUNT(*) FROM settings WHERE setting_key='qa.c58.restore.marker'",target)=='0'
assert subprocess.check_output(['powershell','-NoProfile','-NonInteractive','-Command',"(Get-Service SoknaApache).Status.ToString()"],text=True).strip()=='Stopped'
gui('resume',manifest)
resumed=json.loads(jd.read_text(encoding='utf-8-sig'))
assert resumed['Transaction']==blocked['Transaction'] and resumed['ArchivePath']==blocked['ArchivePath']
(out/'resume-receipt.json').write_text(json.dumps({'status':'PASS_NATIVE_ARCHIVE_FAILURE_AND_EXPLICIT_RESUME','actual_windows_sharing_violation':True,'old_queue_unchanged_before_resume':True,'target_not_mutated_before_resume':True,'writers_fenced':True,'same_transaction':True,'new_gui_confirmation':True,'operational_ready':False},indent=2))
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
