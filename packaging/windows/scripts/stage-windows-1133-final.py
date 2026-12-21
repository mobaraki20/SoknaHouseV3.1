"""Stage already accepted exact Windows Services and Prerequisites bytes.
No installer build, no live installation, no QA package renamed as final.
Run only after exact acceptance receipts are present.
"""
from pathlib import Path
import argparse, hashlib, json, shutil, zipfile, io, re

VERSION='1.1.33'
EXE=f'SOKNA-Windows-Services-Setup-{VERSION}.exe'
KIT='SOKNA-Prerequisites-1.0.29-OFFLINE.zip'
KIT_SHA='4c06f0a15e2d57be16fe980177d0e54fe296c1db29abeef2679ac42dc8e58e70'
PREREQ_EXE_SHA='48241d69eaa63e31456f57c2c349822ab3e589d78217ea194d21f9de07db2828'
R5_EXE='80588aa66a9d14b78eea9afa3653b7a58665d8001836313d55b22d534441af94'
R5_SOURCE='bf5f3a65575eeaef259b1cf134249911b8208a8f'
CORE_SHA='d6f8c0db60e1834f4d6ba1616e2cb4bd0e59d0938dbf459b78d1d59e547b6f8b'
PREREQ_FINAL_SHA='7ee5a61f19eff5693fb8beeb6fd2bc0da75b5c82b4e739dbea318c359e3a25e3'
COMPONENTS={
 'runtime':'514772f637aaee832c4f1e03ce3ecbf5dabad7c0e041863ed4d5da9f95ad28ca',
 'print-agent':'22b35ade1053dc5b3b9e9a8cf10c0897c4f5b6ffb536d6a160f6ba1cc7370995',
 'maintenance':'357d2dfd9b40c3925a8143d1f476f476efed56a658125788794b9e3713170001',
 'maintenance-update-engine':'e781be1e8d4cd5c1d3036f11bf6f2d14a30b291e1dcd678667c1eda63db64a04',
 'maintenance-recovery-console':'9de81a7d36470692249967dd92dcdad9dc2d45ccf8c41e32f60a12f1f19f2024',
}

def need(ok,why):
 if not ok: raise RuntimeError(why)
def sha(p):
 with p.open('rb') as f:return hashlib.file_digest(f,'sha256').hexdigest()
def member_sha(z,n):
 with z.open(n) as f:return hashlib.file_digest(f,'sha256').hexdigest()
def j(p):return json.loads(p.read_text(encoding='utf-8-sig'))
def exact_one(root,name):
 files=list(root.rglob(name));need(len(files)==1,f'MISSING_OR_AMBIGUOUS_{name}');return files[0]
def check_true(d,names):
 need(all(d.get(k) is True for k in names), 'ACCEPTANCE_SCOPE_MISMATCH_'+','.join(k for k in names if d.get(k) is not True))
def safe_names(z):
 names=z.namelist();need(len(names)==len(set(names)) and all(re.fullmatch(r'[A-Za-z0-9_.\-/]+',n) and not n.startswith('/') and '..' not in n.split('/') for n in names),'UNSAFE_ARCHIVE')
 return names

def stage(build,prereq,recovery,rebind,upgrade,rollback,out,source,installer_sha):
 need(re.fullmatch('[a-f0-9]{40}',source) and re.fullmatch('[a-f0-9]{64}',installer_sha),'SOURCE_PIN_INVALID')
 exe=exact_one(build,EXE);idx=j(exact_one(build,'INSTALLER_BUILD.json'));composition=j(exact_one(build,'COMPOSITION-QA.json'));manifest=j(exact_one(build,'payload-manifest.json'))
 need(sha(exe)==installer_sha==idx['distributable_sha256']==composition['installer_sha256'] and exe.stat().st_size==idx['distributable_size_bytes'],'INSTALLER_HASH_MISMATCH')
 need(idx['source_git_sha']==source==composition['source']==manifest['source_git_sha'] and idx['package_version']==VERSION==composition['version'] and composition['status']=='QA_CANDIDATE_NOT_INSTALL' and composition['production_authorized'] is False,'INSTALLER_PROVENANCE_MISMATCH')
 need(sha(exact_one(build,'payload-manifest.json'))==idx['shell_manifest_sha256'],'MANIFEST_HASH_MISMATCH')
 need(composition['old_installer_sha256']==R5_EXE and composition['changed_files']==['setup-windows-components-core-v5.ps1'] and composition['core_sha256']==CORE_SHA and composition['all_component_binaries_exact'] is True,'SCOPE_CHANGED')
 need({r['component_id']:r['primary_sha256'] for r in manifest['components']}==COMPONENTS,'COMPONENT_DRIFT')
 need(len(manifest['files'])==36 and next(r['sha256'] for r in manifest['files'] if r['path']=='setup-windows-components-core-v5.ps1')==CORE_SHA,'CORE_HASH_MISMATCH')
 rec=j(exact_one(recovery,'c82-activation-receipt.json'));install=j(exact_one(recovery,'c82-exact-install.json'));cross=j(exact_one(recovery,'cross-machine-receipt.json'))
 need(rec['status']=='PASS_C81_PACKED_RECOVERY_LOCAL_ACTIVATION' and install['installer_sha256']==R5_EXE and rec['production_authorized'] is False,'RECOVERY_IDENTITY_MISMATCH')
 check_true(rec,['actual_packed_ui','actual_windows_scm','actual_mariadb','wrong_admin_refused','same_agent_reconnected','apache_fenced_until_explicit_activation','old_queue_unchanged','business_fingerprints_preserved','old_jobs_archived','local_http_health'])
 check_true(cross,['distinct_machine','corrupt_stream_refused','media_preserved','settings_preserved','target_identity_preserved','agent_identity_destination_preserved','old_token_invalidated','old_jobs_attempts_archived','old_local_queue_absent'])
 reb=j(exact_one(rebind,'receipt.json'));need(reb['status']=='PASS_C83_EXACT_1133_PACKED_UI_HOST_POSITIVE_SCM_REGISTRATION_RECOVERY' and reb['installer_sha256']==R5_EXE and reb['production_authorized'] is False,'REBIND_IDENTITY_MISMATCH')
 check_true(reb,['all_three_absent_registered','partial_one_absent_registered','existing_two_unchanged','all_created_stopped_manual','synthetic_pairing_state_preserved','synthetic_reserved_sqlite_witness_preserved','actual_ui_host'])
 up=j(exact_one(upgrade,'existing-services-1133-paired.json'))
 need(up['status']=='PASS_EXACT_PAIRED_HN3_KD_1129_TO_1133' and up['target_shell_sha256']==installer_sha and up['production_authorized'] is False,'UPGRADE_IDENTITY_MISMATCH')
 check_true(up,['kept_binary_hashes_verified','maintenance_pair_verified','db_marker_preserved','web_identity_preserved','paired','print_6213','queue_quick_check','linux_public_wsl1','public_kd_exact','public_identity_preserved','runtime_heartbeat_after_upgrade','keys_config_media_preserved','print_restart_fence_verified','runtime_pid_preserved'])
 need(up['component_actions']=={'runtime':'KEEP','print-agent':'UPDATE','maintenance':'UPDATE','maintenance-update-engine':'UPDATE','maintenance-recovery-console':'KEEP'} and all(s=='Running' for s in up['service_states'].values()),'UPGRADE_ACTION_SCOPE_MISMATCH')
 rb=j(exact_one(rollback,'c83-print-lock-rollback.json'))
 need(rb['status']=='PASS_C83_EXACT_PRINT_LOCK_ROLLBACK' and rb['target_shell_sha256']==installer_sha and rb['production_authorized'] is False,'ROLLBACK_IDENTITY_MISMATCH')
 check_true(rb,['actual_exclusive_write_refusal','rollback_complete','original_startup_preserved','runtime_pid_preserved','original_print_tree_preserved','keys_config_media_preserved','queue_preserved','paired_identity_preserved'])
 kit=exact_one(prereq,KIT);need(sha(kit)==KIT_SHA,'PREREQUISITES_KIT_DRIFT')
 prereq_exe=exact_one(prereq,'SOKNA-Prerequisites-Setup-1.0.29.exe');need(sha(prereq_exe)==PREREQ_EXE_SHA,'PREREQUISITES_EXE_DRIFT')
 notes=exact_one(prereq,'RELEASE-NOTES-FA.md').read_text(encoding='utf-8-sig');need('Visual C++ Runtime' in notes and '۲۱ دسامبر ۲۰۲۶' in notes,'PREREQUISITES_LIMITATION_MISSING')
 out.mkdir(parents=True,exist_ok=False)
 shutil.copyfile(exe,out/EXE)
 acceptance=dict(format='sokna-windows-services-release-acceptance-v1',version=VERSION,source_git_sha=source,installer_sha256=installer_sha,components=manifest['components'],recovery_and_registration_evidence_reused_from_r5={'source_git_sha':R5_SOURCE,'installer_sha256':R5_EXE,'recovery_run':50757752851,'rebind_run':50760196628,'reason':'exact UI, Host, pairing, adapter, components and first-install branch unchanged; only existing Print Worker stop/rollback changed'},paired_upgrade=up,print_lock_rollback=rb,prerequisites={'version':'1.0.29','offline_kit_sha256':KIT_SHA,'installer_sha256':PREREQ_EXE_SHA,'native_absent_vc_runtime_deferred_by_owner':True},physical_print_verified=False,public_reenrollment_after_disaster_verified=False,field_installation_verified=False,production_install_authorized=False)
 (out/'RELEASE-ACCEPTANCE.json').write_text(json.dumps(acceptance,ensure_ascii=False,indent=2)+'\n',encoding='utf-8')
 readme='''# مجموعه آفلاین سرویس‌های ویندوز سکنا — 1.1.33

این مجموعه شامل نصاب اصلی Windows Services 1.1.33 و کیت کامل Prerequisites 1.0.29 است. دو نصاب گرافیکی استاندارد در یک ZIP هستند؛ نصاب یا موتور موازی ساخته نشده است. بسته Local Web یا Public در این مجموعه نیست.

## برای سیستم دارای نصب موجود
- قبل از تغییر، پشتیبان مستقل و معتبر از داده و تنظیمات تهیه کنید. Local و عملیات چاپ فعال را در زمان نگهداری مجاز بررسی کنید.
- اگر تنها سرویس‌های ویندوز نیاز به ارتقا دارند، نصاب Windows Services را اجرا کنید. اجزای سالم و سازگار KEEP می‌شوند؛ پیش‌نمایش مسیر، نسخه و عملیات را بررسی کنید. اگر هویت نصب مبهم یا عملیات پیشنهادی غیرمنتظره بود، تأیید نکنید و گزارش پشتیبانی خود ابزار را تهیه کنید.
- اگر Prerequisites هم نیاز به ارتقا یا تعمیر دارد، ابتدا پوشه Prerequisites را کامل استخراج کرده، EXE همان پوشه را اجرا و گزینه «انتخاب پوشه آفلاین» را روی همان پوشه بگذارید. چهار ورودی vendor از قبل موجودند؛ هیچ MSI یا Runtime را دستی اجرا یا حذف نکنید. فقط حالت مناسب نصب موجود را از خود ابزار انتخاب کنید.

## برای نصب جدید یا بازیابی
- پوشه Prerequisites برای نصب/تعمیر/بازیابی زیرساخت و نصاب Windows Services برای مدیریت مؤلفه‌ها و بازیابی سرویس‌هاست. مراحل را از رابط اصلی و با حفظ Web و Data انجام دهید؛ Local Web و پشتیبان معتبر به صورت مستقل لازم‌اند. نصب جدید روی Data موجود یا جایگزینی دستی فایل‌های فیزیکی MariaDB انجام ندهید.
- بازیابی حادثه و اتصال مجدد عامل چاپ، سپس فعال‌سازی Local با تأیید صریح مدیر انجام می‌شود. در بازیابی، اتصال مجدد Public مستقل است. نتیجه بازیابی را پیش از بازکردن عملیات کافه بررسی کنید.

## دامنه پذیرش
- نصب پنج مؤلفه، بازیابی واقعی روی ویندوز دیگر، حفظ اطلاعات و آرشیو و همان Agent، فعال‌سازی Local و ثبت مجدد سرویس‌های مفقود در آزمایشگاه پذیرفته شده‌اند. شواهد R5 برای بخش‌های byte-identical استفاده شده‌اند. ارتقای مستقیم 1.1.29 به 1.1.33 با اتصال واقعی آزمایشگاهی HN3/KD، حفظ Runtime و Recovery و هویت، و سلامت SQLite صف (بدون attempt فعال در fixture)، روی بایت نهایی آزموده شده است. خطای واقعی قفل فایل در مسیر ارتقا و rollback و حفظ تنظیم راه‌اندازی قبلی نیز با همان بسته تأیید شده است.
- Runtime 1.0.7، Print Agent 6.2.13، Maintenance Supervisor و Update Engine 0.3.31 R2، Recovery Console 0.1.7؛ همه از مؤلفه‌های قبلاً پذیرفته‌شده‌اند. اصلاح هسته نصب، توقف موقت و کنترل‌شده Print Worker را از نظارت Runtime جدا می‌کند.
- Prerequisites شامل PHP 8.5.13، Apache 2.4.72، MariaDB 11.4.14 LTS و VC Runtime x64 14.51.36247.0 است. مطابق تصمیم صریح مالک، آزمون نصب خودکار روی Windows فاقد کامل VC Runtime به پذیرش میدانی موکول شده است.
- این پذیرش مجوز نصب عملیاتی یا تأیید چاپ فیزیکی نیست. آزمون حفظ آرشیو و Reserved witness در بازیابی و Rebind جداگانه انجام شده است. پذیرش میزبان واقعی و بازاتصال Public پس از خرابی کامل مستقل‌اند. راهنمای اصلی Prerequisites در همان پوشه موجود است. وضعیت انتشار رسمی از metadata واقعی GitHub احراز می‌شود.
'''
 (out/'RELEASE-NOTES-FA.md').write_text(readme,encoding='utf-8')
 bundle=out/f'SOKNA-Windows-Services-{VERSION}-OFFLINE-SUITE.zip'
 with zipfile.ZipFile(kit) as kz:
  names=safe_names(kz);need(len(names)==9 and kz.testzip() is None,'KIT_CRC_OR_MEMBER_COUNT')
  need(member_sha(kz,prereq_exe.name)==PREREQ_EXE_SHA,'KIT_EXE_MISMATCH')
  lock=json.loads(kz.read('release-lock.json').decode('utf-8-sig'))
  for a in lock['artifacts']:
   need(a['filename'] in names and kz.getinfo(a['filename']).file_size==a['size'] and member_sha(kz,a['filename'])==a['sha256'],'VENDOR_LOCK_MISMATCH')
  sums=[]
  def zi(n):
   i=zipfile.ZipInfo(n,date_time=(2026,12,21,0,0,0));i.create_system=3;i.external_attr=0o100644<<16;i.compress_type=zipfile.ZIP_STORED;return i
  with zipfile.ZipFile(bundle,'w',compression=zipfile.ZIP_STORED,allowZip64=True) as z:
   for f in [out/EXE,out/'RELEASE-ACCEPTANCE.json',out/'RELEASE-NOTES-FA.md']:
    with f.open('rb') as src,z.open(zi(f.name),'w',force_zip64=True) as dst:shutil.copyfileobj(src,dst,1024*1024)
    sums.append((f.name,sha(f)))
   for n in names:
    rel='Prerequisites/'+n
    with kz.open(n) as src,z.open(zi(rel),'w',force_zip64=True) as dst:shutil.copyfileobj(src,dst,1024*1024)
    sums.append((rel,member_sha(kz,n)))
   z.writestr(zi('SHA256SUMS.txt'),''.join(f'{h}  {n}\n' for n,h in sorted(sums)))
 with zipfile.ZipFile(bundle) as z:
  need(z.testzip() is None and len(z.namelist())==len(sums)+1,'BUNDLE_CRC')
  for n,h in sums:need(member_sha(z,n)==h,'BUNDLE_MEMBER_DRIFT_'+n)
 files=sorted(out.iterdir());(out/'SHA256SUMS.txt').write_text(''.join(f'{sha(p)}  {p.name}\n' for p in files),encoding='utf-8')
 print('PASS exact offline suite staged and readback verified',flush=True)

if __name__=='__main__':
 p=argparse.ArgumentParser()
 for n in ['build','prereq','recovery','rebind','upgrade','rollback','out']:p.add_argument('--'+n,type=Path,required=True)
 p.add_argument('--source',required=True);p.add_argument('--installer-sha',required=True)
 a=p.parse_args();stage(a.build,a.prereq,a.recovery,a.rebind,a.upgrade,a.rollback,a.out,a.source,a.installer_sha)
