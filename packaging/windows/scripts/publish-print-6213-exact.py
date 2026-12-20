"""Publish the two previously accepted exact Print Agent packages, never rebuild.
Only the existing GitHub factory invokes publish; local staging is network-free.
"""
import argparse, hashlib, json, os, pathlib, shutil, subprocess, zipfile

REPO = 'mobaraki20/SoknaHouseV3.1'
TAG = 'sokna-print-agent-v6.2.13'
TARGET = '798e5d9b830440c74457e52be4e4ba56ff312afe'
SPECS = [
    dict(origin='1.1.27', repo='mobaraki20/SoknaCafeV3', run=48954214945,
         artifact=16607813739, name='SCM-OPS-C05-PRINT-6213-CONTROLLED-INDEPENDENT-UPDATE',
         head='b9e4824aec9d025a22904ea387e8d0af15bec9bb', archive_sha='ceca85653f3f208075c83a71ec12751cbad5a0ebe6c5503649033595cdebb8d5',
         file='SOKNA-PrintAgent-6.2.13-Independent-Update.zip', size=97399154,
         sha='73db185eb97a7647aa67d0386510f5e941505da3ed32bf3ea6e4aa36d97d2cf7',
         origin_sha='1e4aa93fd5a53036fa91085f74bceebf24fdb68a8f82b0d406256a47d3ead5f4'),
    dict(origin='1.1.30', repo=REPO, run=49744644228,
         artifact=16974490790, name='SOKNA-C51-PRINT-6213-1130-ORIGIN-CONTROLLED',
         head='798e5d9b830440c74457e52be4e4ba56ff312afe', archive_sha='02dcb1e1fb6c3b9dcfc06f46c8b094637b8def4e3ddcb7d7f011dc8a6fb07049',
         file='SOKNA-PrintAgent-6.2.13-Independent-Update-1130-Origin.zip', size=97399428,
         sha='b34219f2d80204c88e9db7008340549d15a0fe5f0218bc9a9a281abc153cad05',
         origin_sha='1ee2e8aa52cb42dc7f2e5c0976c74e67f63e7ed7758a85ba91d2cd0d149fe8da'),
]

def need(ok, code):
    if not ok: raise RuntimeError(code)

def digest(path):
    with open(path, 'rb') as f: return hashlib.file_digest(f, 'sha256').hexdigest()

def gh(*args):
    return subprocess.check_output(['gh', *args], text=True)

def api(path): return json.loads(gh('api', path))

def verify_run(spec):
    prefix='repos/'+spec['repo']+'/actions/'
    run=api(prefix+'runs/'+str(spec['run']))
    need(run['status']=='completed' and run['conclusion']=='success' and run['head_sha']==spec['head'], 'PRODUCER_RUN_MISMATCH')
    a=api(prefix+'artifacts/'+str(spec['artifact']))
    need(a['id']==spec['artifact'] and a['name']==spec['name'] and not a['expired'] and a['digest']=='sha256:'+spec['archive_sha'] and a['workflow_run']['id']==spec['run'] and a['workflow_run']['head_sha']==spec['head'], 'PRODUCER_ARTIFACT_MISMATCH')

def validate_package(path,spec):
    need(path.is_file() and path.stat().st_size==spec['size'] and digest(path)==spec['sha'], 'EXACT_ACCEPTED_PACKAGE_MISMATCH_'+spec['origin'])
    with zipfile.ZipFile(path) as z:
        names=z.namelist();need(len(names)==len(set(names)), 'ZIP_DUPLICATE')
        qualification=json.loads(z.read('qualification.json')); origin=json.loads(z.read('origin.json'))
        need(qualification['result']=='PASS' and qualification['actual_windows_service'] is True and qualification['actual_exclusive_lock_failure'] is True and qualification['automatic_original_recovery'] is True and qualification['automatic_journal_rollback'] is True and qualification['manual_rollback'] is True and qualification['queue_reserved_record_preserved'] is True and qualification['config_preserved'] is True and qualification['work_evidence_preserved'] is True and qualification['target']=='6.2.13' and qualification['live_host_verified'] is False and qualification['physical_print_verified'] is False, 'QUALIFICATION_SCOPE_MISMATCH')
        need(origin['installer_sha256']==spec['origin_sha'] and origin['version']=='6.2.11' and len(origin['files'])==9, 'ORIGIN_MISMATCH')
        m=json.loads(z.read('component-manifest.json'))
        need(m['version']=='6.2.13' and m['component']=='print-agent' and len(m['files'])==8 and z.read('component-manifest.json')==z.read('payload/component-manifest.json'), 'COMPONENT_MANIFEST_MISMATCH')
        return {'component_manifest_sha256':hashlib.sha256(z.read('component-manifest.json')).hexdigest(), 'qualification_sha256':hashlib.sha256(z.read('qualification.json')).hexdigest(), 'origin_sha256':hashlib.sha256(z.read('origin.json')).hexdigest()}

def stage(inputs,out,remote):
    out.mkdir(parents=True,exist_ok=False)
    results=[]
    for spec,src in zip(SPECS,inputs,strict=True):
        if remote: verify_run(spec)
        path=src/spec['file'];proof=validate_package(path,spec)
        shutil.copyfile(path,out/spec['file']); need(digest(out/spec['file'])==spec['sha'],'COPY_DRIFT')
        results.append({**spec,**proof})
    need(results[0]['component_manifest_sha256']==results[1]['component_manifest_sha256'],'DESTINATION_COMPONENTS_DIFFER')
    acceptance=dict(status='EXACT_ORIGIN_NATIVE_ACCEPTANCE_REUSED',version='6.2.13',scope='independent update only; exact origin admission required',origin_packages=results,physical_print_verified=False,actual_field_host_verified=False,production_install_authorized=False)
    (out/'RELEASE-ACCEPTANCE.json').write_text(json.dumps(acceptance,ensure_ascii=False,indent=2)+'\n',encoding='utf-8')
    notes='''# SOKNA Print Agent 6.2.13 — ارتقای مستقل

دو بسته رسمی با بایت‌های قبلاً پذیرفته‌شده، برای مبدأهای دقیق Windows Services 1.1.27 و 1.1.30 (Print Agent 6.2.11). نسخهٔ عددی به‌تنهایی کافی نیست؛ کنترل مبدأ و fingerprint در بسته الزامی است. اگر 6.2.13 سالم است نیازی به نصب مجدد نیست. برای سایر مبدأها این بسته مجوز ارتقا نیست.

پذیرش آزمایشگاهی: سرویس واقعی Windows، قفل انحصاری، بازیابی خودکار نسخه اصلی، rollback و حفظ صف، تنظیمات و شواهد کار. چاپ فیزیکی و میزبان واقعی در این پذیرش احراز نشده‌اند. این انتشار مجوز نصب روی میزبان عملیاتی نیست. بسته نصب تمیز یا نصاب یونیورسال نیست.

شواهد: C05 Run 48954214945 و C51 Run 49744644228. دو ZIP بدون تغییر از Artifactهای پذیرفته‌شده دریافت شده‌اند؛ SHA256SUMS و RELEASE-ACCEPTANCE همراه انتشار هستند.
'''
    (out/'RELEASE-NOTES-FA.md').write_text(notes,encoding='utf-8')
    files=sorted(out.iterdir());(out/'SHA256SUMS.txt').write_text(''.join(f'{digest(p)}  {p.name}\n' for p in files),encoding='utf-8')
    print('PASS exact staged packages and origin qualification',flush=True)

def publish(out):
    need(os.environ.get('GITHUB_ACTIONS')=='true' and os.environ.get('GITHUB_REPOSITORY')==REPO,'FACTORY_ONLY')
    prefix='repos/'+REPO
    need(not any(r['tag_name']==TAG for r in api(prefix+'/releases?per_page=100')),'EXISTING_RELEASE_REFUSED')
    files=sorted(out.iterdir())
    subprocess.run(['gh','release','create',TAG,'--repo',REPO,'--target',TARGET,'--draft','--latest=false','--title','SOKNA Print Agent 6.2.13 — independent exact-origin update','--notes-file',str(out/'RELEASE-NOTES-FA.md'),*[str(p) for p in files]],check=True)
    def verify(draft):
        rs=[r for r in api(prefix+'/releases?per_page=100') if r['tag_name']==TAG]
        need(len(rs)==1 and rs[0]['draft'] is draft and rs[0]['prerelease'] is False,'RELEASE_STATE_MISMATCH')
        assets=api(prefix+'/releases/'+str(rs[0]['id'])+'/assets?per_page=100')
        by={a['name']:a for a in assets};need(len(by)==len(assets)==len(files) and set(by)=={p.name for p in files},'RELEASE_ASSET_SET_MISMATCH')
        for p in files:
            a=by[p.name];need(a['state']=='uploaded' and a['size']==p.stat().st_size and a['digest']=='sha256:'+digest(p),'RELEASE_ASSET_DIGEST_MISMATCH')
        return rs[0]['html_url']
    verify(True)
    subprocess.run(['gh','release','edit',TAG,'--repo',REPO,'--draft=false','--latest=false'],check=True)
    print('PASS published and verified release '+verify(False),flush=True)

if __name__=='__main__':
    p=argparse.ArgumentParser();p.add_argument('--origin-1127',type=pathlib.Path,required=True);p.add_argument('--origin-1130',type=pathlib.Path,required=True);p.add_argument('--output',type=pathlib.Path,required=True);p.add_argument('--publish',action='store_true');a=p.parse_args()
    stage([a.origin_1127,a.origin_1130],a.output,a.publish)
    if a.publish: publish(a.output)
