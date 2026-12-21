#!/usr/bin/env python3
"""Exact-byte release assembly; explicit owner authorization can defer only the absent-runtime test."""
import hashlib
import json
from pathlib import Path
import sys
import zipfile

SOURCE = '873800d0fb6f5fee8fbd633939b3cfe19ea37102'
NETWORK_SOURCE = '29586940fb665d4f186a4872a636765f62caed5f'
EXE = 'SOKNA-Prerequisites-Setup-1.0.29.exe'
EXE_HASH = '48241d69eaa63e31456f57c2c349822ab3e589d78217ea194d21f9de07db2828'
LOCK_HASH = 'd710676304b95094af6d45ad651fd04460437abd5dcf48485eb90da8869dad7d'
HELPER = 'ee951dc20a29b752bc50417088752ecd32746b5c186db6a49ccb250d79f222bb'
MANIFEST_HASH = 'afdc2ed2a9ad094bef69ed9a283df4c77a969eef2ec0b6ab54dccd775c13b9a6'
UPGRADE_HASH = 'ab1ba5f28e7cf7c17758079d9b22d3668d56e3ffb6a387a87d1ad6b303eab274'
NETWORK_HASH = '08d200dbea4313a86e06107a6f7a111f6f4b12d699026a53f9c549fa6a3c4a6c'
GUIDE_BLOB = '25c32915d9ce65dbf4d50f065b8e1195285b24c6'
CLEAN_CHECKS = ('exact_c34_input_bytes','vc_original_bytes','vendor_signatures_valid','initial_cache_empty','harness_vc_install_skipped','original_shell_installed','confirmed_real_ui_install','native_service_health','native_http_php','native_db_login','maria_loopback_owned','local_import_all_three','cache_exact_three')
UPGRADE_CHECKS = ('missing_uninstall_recovered_from_running_real_scm','no_parallel_default_root','database_account_grant_and_row_preserved','exact_four_local_vendor_inputs','exact_offline_kit_inputs_composed','lan_policy_preserved','maintenance_service_remained_stopped','confirmed_real_ui_upgrade','actual_ui_success_notice_and_readback','infrastructure_state_preserved_identity','full_data_and_config_preserved','web_pointer_preserved','actual_cafe_http_after_forward_resume','no_online_vendor_acquisition')

def need(ok, reason):
    if not ok:
        raise ValueError(reason)

def read(p):
    return json.loads(p.read_text(encoding='utf-8-sig'))

def sha(p):
    with p.open('rb') as f:
        return hashlib.file_digest(f, 'sha256').hexdigest()

def one(root, name):
    matches = list(root.rglob(name))
    need(len(matches) == 1 and matches[0].is_file(), 'missing/ambiguous receipt: '+name)
    return matches[0]

def exact_flags(r, names):
    checks=r.get('checks', {})
    return all(checks.get(n) is True for n in names) and all(v is True for v in checks.values())

def clean(r, case, source):
    need(r['status']=='PASS_C77_EXACT_1029_NATIVE_DISCONNECTED_NETWORK' and r['test_case']==case and r['source_commit']==source, 'C77 identity')
    need((r['installer_sha256'],r['helper_sha256'],r['lock_sha256'])==(EXE_HASH,HELPER,LOCK_HASH), 'C77 exact bytes')
    need(r['production_authorized'] is False and r['physical_network_disconnected'] is True and r['harness_preinstalled_vc'] is False and exact_flags(r,CLEAN_CHECKS), 'C77 acceptance scope')
    version=lambda s: tuple(int(n) for n in s.split('.'))
    before,after=version(r['vc_before']),version(r['vc_after'])
    need(len(before)==len(after)==4 and after>=(14,51,36247,0) and after>=before,'VC version readback')
    if case=='absent-runtime':
        need(r['vc_missing_at_start'] is True and r['vc_vendor_process_executed'] is True and r['vc_compatible_preserved'] is False and r['vc_before']=='0.0.0.0', 'actual absent runtime not proven')
    else:
        need(r['vc_missing_at_start'] is False and r['vc_compatible_preserved'] is True and r['vc_vendor_process_executed'] is False and before==after, 'network-only scope')

def verify(kit, upgrade, network, absent, current_source, guide, out, owner_deferred=False):
    need(sha(kit/'kit-manifest.json')==MANIFEST_HASH and sha(upgrade)==UPGRADE_HASH and sha(network)==NETWORK_HASH,'immutable prior evidence')
    guide_bytes=guide.read_bytes()
    need(hashlib.sha1(b'blob '+str(len(guide_bytes)).encode()+b'\0'+guide_bytes).hexdigest()==GUIDE_BLOB,'approved guide blob')
    manifest=read(kit/'kit-manifest.json')
    need(manifest['format']=='sokna-prerequisites-offline-kit-qa-v1' and manifest['version']=='1.0.29' and manifest['source_commit']==SOURCE and manifest['status']=='QA_ONLY_NOT_INSTALL' and manifest['production_authorized'] is False,'original manifest scope')
    need(sha(kit/EXE)==EXE_HASH and sha(kit/'release-lock.json')==LOCK_HASH,'installer/lock pin')
    lock=read(kit/'release-lock.json')
    deps=lock['artifacts']
    need(len(deps)==4 and {a['dependency'] for a in deps}=={'php','apache','mariadb','vc_runtime'},'four dependencies')
    expected={EXE,'artifact-index.json','release-lock.json','README_FA.md'}|{a['filename'] for a in deps}
    entries=manifest['files']
    need(len(entries)==8 and len(expected)==8 and {e['file'] for e in entries}==expected,'kit exact membership')
    need({p.name for p in kit.iterdir()}==expected|{'kit-manifest.json'},'unexpected kit member')
    for e in entries:
        n=e['file']; need(n==Path(n).name and '/' not in n and '\\' not in n,'unsafe member')
        p=kit/n;need(p.is_file() and not p.is_symlink() and p.stat().st_size==e['size'] and sha(p)==e['sha256'],'manifest pin: '+n)
    for a in deps:
        p=kit/a['filename'];need(p.stat().st_size==a['size'] and sha(p)==a['sha256'],'vendor lock pin')
    u=read(upgrade)
    need(u['status']=='PASS_C76_REAL_SCM_MISSING_METADATA_AND_UI_UPGRADE_FROM_1026' and u['source_commit']==SOURCE and u['origin_shell']=='1.0.26' and u['target_shell']=='1.0.29' and u['helper_sha256']==HELPER and u['exact_installed_1029_helper'] is True and u['release_lock_changed'] is False and u['qa_lock_overlay_only'] is False and u['production_authorized'] is False and exact_flags(u,UPGRADE_CHECKS),'C76 acceptance')
    clean(read(network),'network-only',NETWORK_SOURCE)
    if owner_deferred:
        need(absent is None, 'owner-deferred mode cannot accept a purported absent-runtime receipt')
    else:
        need(absent is not None, 'actual absent runtime receipt required')
        clean(read(absent),'absent-runtime',current_source)
    out.mkdir(parents=True,exist_ok=False)
    # Preserve the original QA manifest and receipts separately, never rewrite their statuses.
    evidence={'ORIGINAL-QA-KIT-MANIFEST.json':kit/'kit-manifest.json','ORIGINAL-QA-README_FA.md':kit/'README_FA.md','C76-UPGRADE.json':upgrade,'C77-NETWORK.json':network}
    scope={'version':'1.0.29','installer_sha256':EXE_HASH,'source_commit':SOURCE,'release_factory_commit':current_source,'release_status':'FINAL_INDEPENDENT_RELEASE','native_upgrade':'PASS_C76_1026_TO_1029','native_offline_compatible_runtime':'PASS_C77_NETWORK_ONLY','native_absent_runtime':'NOT_RUN_FIXTURE_BLOCKED_OWNER_ACCEPTED' if owner_deferred else 'PASS','owner_release_exception':owner_deferred,'owner_decision_date':'2026-12-21' if owner_deferred else None,'last_absent_fixture_run':50594388213 if owner_deferred else None,'last_absent_fixture_error':'VC_RUNTIME_NOT_GENUINELY_ABSENT' if owner_deferred else None,'owner_machine_acceptance':'NOT_RUN','historical_apache_2_4_71_upgrade':'NOT_RUN','live_install_performed':False,'original_qa_receipts_modified':False}
    if absent is not None:
        evidence['C77-ABSENT-RUNTIME.json']=absent
    with zipfile.ZipFile(out/'RELEASE-EVIDENCE.zip','w',zipfile.ZIP_DEFLATED) as z:
        for n,p in evidence.items(): z.write(p,n)
        z.writestr('RELEASE-SCOPE.json',json.dumps(scope,indent=2)+'\n')
    (out/EXE).write_bytes((kit/EXE).read_bytes())
    vc_note = ('نصب خودکار Visual C++ Runtime روی ویندوز واقعاً فاقد آن در محیط GitHub قابل اثبات نبود؛ آخرین اجرا پیش از شروع نصب در پیش‌شرط محیط متوقف شد. مالک در ۲۱ دسامبر ۲۰۲۶ صریحاً انتشار نهایی با این محدودیت و آزمون میدانی بعدی را مجاز کرد. این سناریو موفق اعلام نمی‌شود.' if owner_deferred else 'نصب خودکار Visual C++ Runtime روی ویندوز واقعاً فاقد آن نیز طبق رسید واقعی همراه پذیرفته شده است.')
    notes = (
        '# SOKNA Prerequisites 1.0.29 — انتشار مستقل نهایی\n\n'
        '## دو مسیر نصب با یک نصاب یکسان\n'
        '- آنلاین: فایل SOKNA-Prerequisites-Setup-1.0.29.exe را اجرا کنید. دریافت وابستگی‌ها، بررسی هش و امضای لازم از داخل رابط اصلی انجام می‌شود. در صورت عدم دسترسی به منابع دانلود، از بسته آفلاین استفاده کنید.\n'
        '- آفلاین: SOKNA-Prerequisites-1.0.29-OFFLINE.zip را کامل در یک پوشه استخراج کنید؛ EXE را اجرا و همان پوشه را در گزینه «انتخاب پوشه آفلاین» معرفی کنید. هر چهار وابستگی کنار نصاب هستند؛ نصب دستی جداگانه لازم نیست.\n\n'
        '## اصلاحات و دامنه پذیرش\n'
        'نسخه 1.0.29، PHP 8.5.13، Apache 2.4.72، MariaDB 11.4.14 LTS و VC Runtime x64 14.51.36247.0. ارتقای واقعی مستقیم 1.0.26 به 1.0.29 با مسیر سفارشی، اطلاعات Uninstall حذف‌شده، مالکیت واقعی SCM و حفظ داده، تنظیمات، حساب و مجوز DB، مسیر Web و LAN در آزمایشگاه موفق بوده است. مسیر پیش‌فرض موازی ایجاد نشده است. نصب جدید با شبکه قطع‌شده و Runtime سازگار موجود نیز موفق بوده و Runtime جدیدتر حفظ شده است.\n\n'
        + vc_note + '\n\n'
        'پذیرش میدانی روی سیستم مالک، علت دقیق خطای تشخیص نسخه روی آن دستگاه و ارتقای تاریخی Apache 2.4.71 هنوز احراز نشده‌اند. شواهد مراحل قدیمی تعمیر، بازیابی، rollback و resume محفوظ‌اند؛ همه سناریوها با بایت نهایی 1.0.29 تکرار نشده‌اند. انتشار به معنای اجرای نصب روی سیستم واقعی نیست.\n\n'
        '## پیش از ارتقا\n'
        'نسخه پشتیبان معتبر و مستقل از اطلاعات و تنظیمات را حفظ کنید. در پیش‌نمایش، ریشه نصب واقعی، نسخه‌های موجود و مقصد و عملیات پیشنهادی را کنترل کنید. اگر ریشه یا هویت نامشخص است یا ابزار نصب جدید را برای سیستم دارای داده پیشنهاد می‌کند، تأیید نکنید؛ گزارش پشتیبانی را از خود ابزار تهیه کنید. نصب قبلی، سرویس، رجیستری یا دیتابیس را دستی پاک یا تغییر ندهید. کنترل عدم downgrade و تشخیص تعارض حفظ شده است.\n\n'
        'اصل بایت‌های نصاب و چهار وابستگی تغییر نکرده است. رسیدهای قبلی و دامنه دقیق در RELEASE-EVIDENCE.zip و هش فایل‌ها در SHA256SUMS.txt قرار دارند. README_FA.md راهنمای فنی چهار وابستگی است؛ وضعیت انتشار و پذیرش میدانی را همین یادداشت مشخص می‌کند.\n'
    )
    (out/'RELEASE-NOTES-FA.md').write_text(notes,encoding='utf-8')
    with zipfile.ZipFile(out/'SOKNA-Prerequisites-1.0.29-OFFLINE.zip','w',zipfile.ZIP_DEFLATED) as z:
        for n in sorted(expected-{'README_FA.md'}): z.write(kit/n,n)
        z.writestr('README_FA.md',guide_bytes)
        z.writestr('RELEASE-NOTES-FA.md',notes.encode('utf-8'))
    (out/'SHA256SUMS.txt').write_text(''.join(f'{sha(p)}  {p.name}\n' for p in sorted(out.iterdir())),encoding='utf-8')

if __name__=='__main__':
    need(len(sys.argv) in (5,6), 'usage: verify-1029-release.py INPUT SOURCE GUIDE OUTPUT [--owner-defer-absent-runtime]')
    deferred=len(sys.argv)==6
    need(not deferred or sys.argv[5]=='--owner-defer-absent-runtime', 'unknown release authorization')
    root=Path(sys.argv[1])
    need(not deferred or not (root/'absent').exists(), 'unexpected absent-runtime input in deferred mode')
    absent=None if deferred else one(root/'absent','c72-vc-native-receipt.json')
    verify(root/'kit',one(root/'upgrade','c29-native-transaction-receipt.json'),one(root/'network','c72-vc-native-receipt.json'),absent,sys.argv[2],Path(sys.argv[3]),Path(sys.argv[4]),deferred)
