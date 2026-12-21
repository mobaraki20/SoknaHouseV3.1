"""Assemble only from successful same-run exact 1.0.30 receipts and immutable kit.
Input index is recorded from GitHub Actions artifact metadata and job readback.
No simulated receipt, no rebuilding or modifying executable/dependencies.
"""
import hashlib,json,pathlib,zipfile,shutil,sys,re,os
P=pathlib.Path
BASE=P(os.environ.get('SOKNA_RELEASE_INPUT_DIR','/mnt/data'))
EXE='SOKNA-Prerequisites-Setup-1.0.30.exe'; OFFLINE='SOKNA-Prerequisites-1.0.30-OFFLINE.zip'
LOCK='59ed1ba9e83023ff0ddba0ba2cbe17dd644d91fa2f74f1927618a5d465984229'
VENDORS={
 'php-8.5.13-Win32-vs17-x64.zip':'792fe1553895ee98f9bc3c9d50c539910f7d0066676a6523207ca91429d4d475',
 'httpd-2.4.72-261209-Win64-VS18.zip':'12940ba85884332b3cbf6c0e3b03dd74819087df6bc42032b4105b7d847c61a2',
 'mariadb-11.4.14-winx64.msi':'a5ce9558d2af6fd960185719a2b0659a2dd9dc91ef0ef772d22b7ce241a72c3c',
 'VC_redist.x64.exe':'843068991daaa1f73ad9f6239bce4d0f6a07a51f18c37ea2a867e9beca71295c'}
ORIGINS={
 '1.0.22':'4212f12621044139c702f46750659c469eb9846d12e2da838e93c3413a6c6139',
 '1.0.22-qa.1':'1853c6cba2ca6e12fa48e2deaa6612804babb15ccbcaeca34c0fbc090e698d6a',
 '1.0.23':'c9119b1d48fcee3cf4cfead0b4a21e0dcffbd3ed4745c9435ee7363391c7ba00',
 '1.0.24':'cac4fd52e70df696453f3ce2520d2da0dfbf395cf9411698765a278e584728dd',
 '1.0.25':'452cd175b17c4c648515323f1cd5721326545573acde27203638ce8fa5966ee0'}
KIT='SOKNA-PREREQUISITES-1.0.30-F09-split-QA-NOT-INSTALL'
UP='SCM-OPS-F09-1030-split-RECEIPTS'; CLEAN='SCM-OPS-F09-EXACT-1030-OFFLINE-CLEAN-RECEIPTS'; CUSTOM='SCM-OPS-F09-EXACT-1030-CUSTOM-FOLDER-RECEIPTS'; PREFIX='SCM-OPS-F09-LEGACY-ADMISSION-'
ONLINE='SCM-OPS-F09-EXACT-1030-ONLINE-ACQUISITION-RECEIPTS'
EXPECTED={KIT,UP,CLEAN,CUSTOM,ONLINE,*[PREFIX+v for v in ORIGINS]}
def h(b):return hashlib.sha256(b).hexdigest()
def hf(p):
 with p.open('rb') as f:return hashlib.file_digest(f,'sha256').hexdigest()
def need(condition,message):
 if not condition:raise ValueError(message)
def check_flags(r,keys):
 need(isinstance(r.get('checks'),dict) and bool(r['checks']) and all(v is True for v in r['checks'].values()),'failed or absent checks')
 need(all(r['checks'].get(k) is True for k in keys),'required check absent')
def write_bytes(z,name,data,level=5):
 info=zipfile.ZipInfo(name,date_time=(2026,12,21,0,0,0));info.create_system=3;info.external_attr=0o100644<<16;info.compress_type=zipfile.ZIP_DEFLATED
 z.writestr(info,data,compress_type=zipfile.ZIP_DEFLATED,compresslevel=level)
def read_json(z,n):return json.loads(z.read(n).decode('utf-8-sig'))
def same_source(r,commit):need(r.get('source_commit')==commit and r.get('production_authorized') is False,'receipt scope')
def assemble(index,out):
 commit=index['commit']; run=index['run_id']; need(re.fullmatch('[0-9a-f]{40}',commit),'commit identity')
 need(index.get('run_conclusion')=='success' and len(index['jobs'])==9 and all(j['conclusion']=='success' for j in index['jobs']),'native job completion required')
 records=index['artifacts']; byname={a['name']:a for a in records}; need(set(byname)==EXPECTED and len(records)==len(EXPECTED),'complete exact artifact inventory required')
 files={}
 for name,a in byname.items():
  p=BASE/f"github-actions-artifact-{a['id']}.zip"; need(p.is_file() and p.stat().st_size==a['size_in_bytes'] and 'sha256:'+hf(p)==a['digest'],f'archive identity {name}')
  with zipfile.ZipFile(p) as z:need(z.testzip() is None,f'CRC {name}')
  files[name]=p
 with zipfile.ZipFile(files[KIT]) as z:
  m=read_json(z,'kit-manifest.json');same_source(m,commit)
  need(m['version']=='1.0.30' and m['status']=='QA_ONLY_NOT_INSTALL' and len(m['files'])==8,'kit scope')
  member_names={EXE,'README_FA.md','release-lock.json','artifact-index.json',*VENDORS}
  need(set(z.namelist())==member_names|{'kit-manifest.json'} and {f['file'] for f in m['files']}==member_names,'kit inventory')
  for f in m['files']:
   data=z.read(f['file']);need(len(data)==f['size'] and h(data)==f['sha256'],'member pin '+f['file'])
  exe_hash=h(z.read(EXE));need(h(z.read('release-lock.json'))==LOCK,'lock pin')
  idx=read_json(z,'artifact-index.json');need(idx['version']=='1.0.30' and idx['file']==EXE and idx['sha256']==exe_hash,'installer index')
  lock=read_json(z,'release-lock.json');need({a['filename']:a['sha256'] for a in lock['artifacts']}==VENDORS,'four vendor pins')
  for a in lock['artifacts']:need(len(z.read(a['filename']))==a['size'] and h(z.read(a['filename']))==a['sha256'],'vendor bytes')
  need(lock['artifacts'][0]['source_url']=='https://downloads.php.net/~windows/releases/archives/php-8.5.13-Win32-vs17-x64.zip' and lock['artifacts'][2]['source_url']=='https://archive.mariadb.org/mariadb-11.4.14/winx64-packages/mariadb-11.4.14-winx64.msi' and 'https://mirror.ontdb.com/mariadb/mariadb-11.4.14/winx64-packages/mariadb-11.4.14-winx64.msi' in lock['artifacts'][2]['fallback_urls'],'corrected vendor URLs')
  guide=z.read('README_FA.md').decode('utf-8-sig');need('1.0.30' in guide and '1.0.22-qa.1' in guide,'guide identity')
 with zipfile.ZipFile(files[UP]) as z:
  u=read_json(z,'c76-f09-proof/c29-native-transaction-receipt.json');same_source(u,commit);need(u['status']=='PASS_F09_FIELD_FIX_NATIVE_UI_UPGRADE' and u['split_root'] is True and u['target_shell']=='1.0.30' and u['exact_installed_1030_helper'] and not u['release_lock_changed'] and not u['qa_lock_overlay_only'],'native upgrade scope')
  helper=u['helper_sha256'];need(re.fullmatch('[0-9a-f]{64}',helper),'helper pin');check_flags(u,['exact_1029_field_error_reproduced','registered_split_shell_upgrade','split_root_missing_registration_recovered','missing_uninstall_recovered_from_running_real_scm','missing_lock_actionable_report_and_no_mutation','database_account_grant_and_row_preserved','actual_ui_success_notice_and_readback','full_data_and_config_preserved','no_parallel_default_root','web_pointer_preserved','lan_policy_preserved'])
  d=z.read('c76-f09-proof/preflight-diagnostic.txt').decode('utf-8-sig');need('راهکار:' in d and 'release-lock.json' in d,'actionable diagnostic')
 with zipfile.ZipFile(files[CLEAN]) as z:
  c=read_json(z,'c72-vc-native-receipt.json');same_source(c,commit);need(c['status']=='PASS_F09_EXACT_1030_NATIVE_DISCONNECTED_NETWORK' and c['installer_sha256']==exe_hash and c['helper_sha256']==helper and c['lock_sha256']==LOCK and c['physical_network_disconnected'] is True and c['vc_compatible_preserved'] is True and c['vc_missing_at_start'] is False and c['harness_preinstalled_vc'] is False and c['vc_vendor_process_executed'] is False,'exact native offline scope');check_flags(c,['native_service_health','native_http_php','native_db_login','original_shell_installed','confirmed_real_ui_install'])
 with zipfile.ZipFile(files[CUSTOM]) as z:
  r=read_json(z,'custom-folder-receipt.json');same_source(r,commit);need(r['status']=='PASS_F09_EXACT_1030_CUSTOM_FOLDER_UI' and r['product_source']==commit and r['installer_sha256']==exe_hash and r['helper_sha256']==helper and r['actual_service_registration'] is True and r['services_started'] is False and r['database_upgrade_tested'] is False,'exact custom folder scope');check_flags(r,['native_service_registrations','unknown_location_silent_safe_refusal','actual_folder_dialog_selected_custom_path','existing_folder_confirmation_exact','exact_custom_shell_upgrade_and_no_mutation'])
 with zipfile.ZipFile(files[ONLINE]) as z:
  o=read_json(z,'online-acquisition-receipt.json');same_source(o,commit);need(o['status']=='PASS_F09_EXACT_1030_NATIVE_ONLINE_ACQUISITION' and o['installer_sha256']==exe_hash and o['helper_sha256']==helper and o['lock_sha256']==LOCK,'exact online scope');check_flags(o,['initial_cache_empty','all_four_exact_downloads','vendor_signatures_valid','no_local_import','no_services_created'])
 for origin,old in ORIGINS.items():
  with zipfile.ZipFile(files[PREFIX+origin]) as z:
   lr=read_json(z,'legacy-admission-receipt.json');same_source(lr,commit);need(lr['status']=='PASS_F09_LEGACY_SPLIT_SHELL_ADMISSION' and lr['origin']==origin and lr['origin_helper_sha256']==old and lr['target_exe_sha256']==exe_hash and lr['target_helper_sha256']==helper and lr['infrastructure_upgrade_tested'] is False and lr['services_started'] is False,'legacy exact admission '+origin);check_flags(lr,['native_service_registrations','wrong_label_refused_without_mutation','exact_original_shell_upgraded_no_parallel_root'])
 # A failed check must never leave a directory labeled final.
 need(not out.exists(),'refusing to overwrite previous output')
 tmp=out.with_name(out.name+'.assembling');need(not tmp.exists(),'stale temporary output');tmp.mkdir()
 try:
  members=tmp/'OFFLINE';members.mkdir()
  with zipfile.ZipFile(files[KIT]) as z:
   for name in sorted(member_names):(members/name).write_bytes(z.read(name))
  shutil.copyfile(members/EXE,tmp/EXE)
  with zipfile.ZipFile(tmp/OFFLINE,'w',zipfile.ZIP_DEFLATED,compresslevel=5) as z:
   for f in sorted(members.iterdir()):write_bytes(z,f.name,f.read_bytes())
  with zipfile.ZipFile(tmp/OFFLINE) as z:
   need(z.testzip() is None and set(z.namelist())==member_names and h(z.read(EXE))==exe_hash,'offline archive')
   for name in member_names:need(h(z.read(name))==hf(members/name),'archive member '+name)
  notes=f'''# SOKNA Prerequisites 1.0.30 — نسخه اصلاحی\n\nاین بسته مستقل پیش‌نیازهای ویندوز سامانه کافه سکنا است. جایگزین 1.0.29 در مسیر ارتقا است.\n\n**نصب آنلاین:** فایل `{EXE}` را اجرا کنید.\n**نصب آفلاین:** فایل `{OFFLINE}` را کامل در یک پوشه استخراج کنید و EXE را از همان پوشه اجرا کنید. در صورت دریافت فایل‌های جداگانه Drive، همه چهار وابستگی را کنار EXE نگه دارید.\n\n## موارد اصلاح‌شده\nتشخیص مستقل ریشه سرویس و محل برنامه، حفظ مسیرهای سفارشی، بازیابی ثبت نصب مفقود، کنترل هویت نسخه‌های قدیمی شناخته‌شده، انتخاب پوشه قبلی در صورت فقدان ثبت، پیام فارسی همراه راهکار و گزارش تشخیصی. از حذف نصب قبلی، سرویس یا داده خودداری کنید. در صورت توقف، علت و راهکار نمایش‌داده‌شده را بررسی کنید؛ گزارش را نگه دارید. قبل از ارتقا پشتیبان معتبر لازم است.\n\n## شواهد و حدود پذیرش\nسورس: `{commit}`؛ اجرای ویندوز: https://github.com/mobaraki20/SoknaHouseV3.1/actions/runs/{run}\n- {len(u['checks'])} کنترل واقعی ارتقا از 1.0.26 با PHP 8.2.34 به 8.5.13 و MariaDB 11.4.12 به 11.4.14؛ Apache 2.4.72 ثابت؛ داده، حساب، تنظیمات، مسیر Web و LAN حفظ شدند.\n- {len(c['checks'])} کنترل نصب تمیز آفلاین با قطع واقعی شبکه؛ VC سازگار موجود حفظ شد.\n- انتخاب پوشه سفارشی واقعی و ارتقای پوسته از 1.0.26، بدون تغییر سرویس یا داده؛ پنج مبدأ 1.0.22، 1.0.22-qa.1، 1.0.23، 1.0.24، 1.0.25 در محدوده ارتقای خود نصاب و حفظ مسیر و توقف امن بررسی شدند، نه ارتقای کامل زیرساخت هر مبدأ.\n- آزمون ویندوز واقعاً فاقد VC Runtime به دلیل محدودیت محیط قبلی با تصمیم صریح مالک معوق است؛ ارتقای Apache تاریخی 2.4.71 و نصب عملیاتی روی دستگاه واقعی مالک نیز تأیید نشده‌اند. این بسته مجوز نصب خودکار روی سیستم واقعی توسط عامل نیست.\n- مسیر آنلاین از همان EXE در ویندوز، بدون فایل محلی یا Cache قبلی، هر چهار وابستگی را با SHA256 دقیق دریافت کرد؛ امضای ناشر برای MariaDB و VC معتبر بود. نشانی PHP به آرشیو رسمی و MariaDB به آرشیو رسمی با مسیر جایگزین احرازشده اصلاح شده است. این آزمون صرفاً دریافت فایل است؛ نصب تمیز با همان نصاب در آزمون آفلاین مستقل تأیید شد.\n\nSHA256 نصاب: `{exe_hash}`\nSHA256 برنامه داخل نصاب: `{helper}`\nSHA256 بسته آفلاین: `{hf(tmp/OFFLINE)}`\n'''
  (tmp/'RELEASE-NOTES-FA.md').write_text(notes,encoding='utf-8')
  with zipfile.ZipFile(tmp/'RELEASE-EVIDENCE.zip','w',zipfile.ZIP_DEFLATED) as z:
   write_bytes(z,'github-verified-input-index.json',json.dumps(index,indent=2,sort_keys=True).encode());
   for name,p in sorted(files.items()):
    if name==KIT:
     with zipfile.ZipFile(p) as k:write_bytes(z,'original-kit-manifest.json',k.read('kit-manifest.json'))
    else:write_bytes(z,p.name,p.read_bytes())
  for folder in (members,tmp):
   names=[f for f in sorted(folder.iterdir()) if f.is_file() and f.name not in {'SHA256SUMS.txt','RELEASE-EVIDENCE.zip'}]
   (folder/'SHA256SUMS.txt').write_text(''.join(f'{hf(f)}  {f.name}\n' for f in names),encoding='ascii')
  tmp.rename(out)
 except BaseException:
  shutil.rmtree(tmp,ignore_errors=True);raise
 print(json.dumps({'status':'EXACT_FINAL_ASSEMBLY','commit':commit,'run':run,'installer_sha':exe_hash,'helper_sha':helper,'offline_sha':hf(out/OFFLINE),'files':{f.name:{'bytes':f.stat().st_size,'sha256':hf(f)} for f in out.iterdir() if f.is_file()}},indent=2))
if __name__=='__main__':
 if len(sys.argv)!=3:raise SystemExit('usage: finalize-exact1030.py <verified index.json> <output dir>')
 assemble(json.loads(P(sys.argv[1]).read_text()),P(sys.argv[2]))
