"""Exact software-only Web QA ZIP: clean browser setup, identity, health.
Runs only on the disposable hosted CI with a new empty MariaDB fixture.
No private source archive, Windows service install, upgrade or field claim.
"""
import hashlib
import json
import os
import pathlib
import subprocess
import time
import urllib.request
import zipfile
from playwright.sync_api import sync_playwright, expect

P = pathlib.Path
H = lambda b: hashlib.sha256(b).hexdigest()
assert os.getenv('GITHUB_ACTIONS') == 'true' and os.getenv('RUNNER_ENVIRONMENT') == 'github-hosted' and os.getenv('SOKNA_QA_DISPOSABLE') == 'YES'
r = P(os.environ['RUNNER_TEMP']).resolve()
out = r / 'c81-web-clean-receipt'
out.mkdir(exist_ok=True)
receipt = dict(status='FAIL', scope='EXACT_SOFTWARE_ONLY_WEB_QA_ZIP_BROWSER_SETUP', checks={},
               production_authorized=False, installation_authorized=False, windows_clean_installer_tested=False)

def save():
    (out / 'receipt.json').write_text(json.dumps(receipt, indent=2))

def check(value, name):
    receipt['checks'][name] = bool(value)
    save()
    assert value, name

build = r / 'c81-web-factory'
result = json.loads((build / 'factory-result.json').read_text())
proof = json.loads((build / 'web-qa/factory-build-receipt.json').read_text())
request = json.loads((P(__file__).resolve().parents[2] / 'factory-request.json').read_text())
profiles = {
    'local-c81-web-clean': ('SCM-OPS-LOCAL-C81-SOFTWARE-ONLY-20261221', '3.0.0-g6.2-workspace.232cqa-qa', 'LOCAL-232CQA-CLEAN-WEB-QA-NOT-INSTALL.zip', 'a67d18e28c9b3d2ded9936b17abbe2c3a035ef1c4ba10a5f3bfde65e668e1e44', '0eccbf16fb64a2d98ab54b5aa44e7e2835117f72bafc642d1d809aba43ba1789', 'PASS_EXACT_C81_WEB_QA_BROWSER_SETUP_SCOPE'),
    'local-r6-web-clean': ('SCM-OPS-LOCAL-C82-R6-SOFTWARE-ONLY-20261222', '3.0.0-g6.2-workspace.232r6qa-qa', 'LOCAL-232R6QA-CLEAN-WEB-QA-NOT-INSTALL.zip', '93c35e32123214b3dd1d352ea5be81c01f3302bd4ac7c8caa1ee084457e2fef4', 'fa395922b01bee8fbbe6c731caa90e65b8233edbb9441a363c9efca8201d9f62', 'PASS_EXACT_R6_WEB_QA_BROWSER_SETUP_SCOPE'),
    'local-r11-web-clean': ('SCM-OPS-LOCAL-C82-R11-SOFTWARE-ONLY-20261223', '3.0.0-g6.2-workspace.232r11qa-qa', 'LOCAL-232R11QA-CLEAN-WEB-QA-NOT-INSTALL.zip', 'd382f335a75afabe2528fb562a91e7c0db891011fd75971da33c59a68de52897', '7e354c742a5aaeef52811d3e6804b550e98ae4667644f242c21ab17df90a3c65', 'PASS_EXACT_R11_WEB_QA_BROWSER_SETUP_SCOPE'),
}
checkpoint, version, filename, digest, source_digest, pass_status = profiles[request['route']]
assert request['scope'] == 'QA_ONLY_NOT_INSTALL' and request['production_authorized'] is False
assert request['checkpoint'] == checkpoint == proof['checkpoint'] and proof['version'] == version
assert proof['source_sha256'] == result['source_sha256'] == source_digest
archive = build / 'web-qa' / filename
check(result['status'] == 'BLOCKED' and result['web_qa_status'] == 'PASS_STATIC_QA_NOT_INSTALL' and result['production_authorized'] is False, 'factory_full_clean_still_blocked')
check(H(archive.read_bytes()) == digest == proof['web_sha256'] == result['web_qa_sha256'], 'exact_preexisting_QA_web_bytes')
check(proof['functional_source_drift'] == 0 and proof['native_acceptance'] == 'NOT_RUN' and proof['production_authorized'] is False and proof['operator_authorized'] is False, 'original_proof_not_promoted')
receipt.update(web_sha256=digest, target=proof['target'], source_sha256=proof['source_sha256'])
root = r / 'c81-clean-fixture'
web = root / 'Web'
web.mkdir(parents=True)
with zipfile.ZipFile(archive) as z:
    names = z.namelist()
    check(len(names) == len(set(names)) == 639 and z.testzip() is None and all(not P(n).is_absolute() and '..' not in pathlib.PurePosixPath(n).parts and '\\' not in n for n in names), 'exact_safe_639_file_archive')
    check(not any(n in names for n in ('resources/H297_MENU_PRODUCT_MODEL_V2.json','config.php','install.lock')), 'no_private_or_installed_state')
    pins = {n: H(z.read(n)) for n in names}
    inv = json.loads(z.read('resources/local-managed-files-v1.json'))
    ident = json.loads(z.read('resources/release-identity-v1.json'))
    check(set(inv['files']) == set(names) and ident['version'] == version and ident['source']['managed_file_count'] == len(names), 'packaged_metadata_identity')
    z.extractall(web)
expected_migrations = sorted(P(n).stem for n in pins if n.startswith('database/migrations/') and n.endswith('.sql'))
check(len(expected_migrations) == 100, 'catalog_100')
base = 'http://127.0.0.1:18087'
proc = None
try:
    with (r / 'c81-clean-http.log').open('wb') as log:
        proc = subprocess.Popen(['php','-S','127.0.0.1:18087','-t',str(web/'public')], cwd=web, stdout=log, stderr=log)
        for _ in range(60):
            try:
                if urllib.request.urlopen(base+'/setup/', timeout=2).status == 200:
                    break
            except OSError:
                pass
            time.sleep(.25)
        else:
            raise RuntimeError('SETUP_HTTP_NOT_READY')
        with sync_playwright() as pw:
            browser = pw.chromium.launch(channel='chrome', headless=True)
            ctx = browser.new_context(service_workers='block', locale='fa-IR', viewport={'width':1366,'height':920})
            page = ctx.new_page()
            page.set_default_timeout(20000)
            page.goto(base+'/setup/')
            expect(page.locator('[data-setup-root]')).to_have_attribute('data-setup-version', version)
            expect(page.locator('[data-preflight] .sc-setup__check').first).to_be_visible()
            check(page.locator('[data-preflight] .is-bad').count() == 0, 'actual_UI_preflight_pass')
            page.locator('[data-data-dir]').fill(str(root/'Data'))
            for key,val in {'host':'127.0.0.1','port':'3306','name':'c81_web_clean','user':'root','pass':'fixture-db-only'}.items():
                page.locator(f'[data-db="{key}"]').fill(val)
            page.locator('[data-create-db]').check()
            with page.expect_response(lambda res: 'action=test_database' in res.url, timeout=60000) as ev:
                page.locator('[data-action="test-db"]').click()
            dbres = ev.value
            check(dbres.ok and dbres.json()['database']['compatible'], 'actual_UI_MariaDB_connection')
            page.locator('[data-admin="user"]').fill('c81-clean-owner')
            page.locator('[data-admin="password"]').fill('C81-clean-fixture-password')
            page.locator('[data-field="cafe_name"]').fill('C81 QA Cafe')
            page.locator('[data-field="table_count"]').fill('2')
            with page.expect_response(lambda res: 'action=install_new' in res.url, timeout=360000) as ev:
                page.locator('[data-action="install"]').click()
            res = ev.value
            payload = res.json()
            check(res.ok and payload.get('success') is True and payload.get('state') == 'installed', 'actual_UI_clean_setup_success')
            health = payload['health']
            check(health['migrations_applied'] == health['migration_files'] == 100 and all(health[k]=='ok' for k in ('database','admin','installation_identity','default_content')), 'setup_final_health_100')
            page.wait_for_url('**/login.php', timeout=60000)
            status = page.request.get(base+'/setup/api.php?action=status').json()['setup']
            check(status['state']=='installed' and status['binding_valid'] and status['binding_current'] and status['locked'] and status['upgrade_required'] is False, 'installed_state_and_version_binding')
            binding = json.loads((web/'.sokna-installation.json').read_text())
            lock = json.loads((root/'install.lock').read_text())
            check(binding['installation_id']==lock['installation_id']==payload['installation_id'] and binding['web_version']==version, 'binding_lock_identity_matches')
            page.locator('input[name=password]').fill('C81-clean-fixture-password')
            page.locator('[data-login-form] button[type=submit]').click()
            page.wait_for_url(lambda u:'/login.php' not in u)
            page.goto(base+'/operator/')
            expect(page.locator('[data-table-id]').first).to_be_visible()
            check(page.locator('[data-table-id]').count() >= 2, 'installed_owner_login_and_hall')
            page.screenshot(path=str(out/'installed-hall.png'))
            if request['route'] == 'local-r11-web-clean':
                # Real authenticated form, actual HTTP POST and fresh DB-backed readback.
                # No intercepted requests, forced checkbox state or simulated publication.
                page.goto(base+'/guest-content/')
                ready=page.locator('[data-guest-content]')
                expect(ready).to_have_attribute('data-content-ready','true',timeout=60000)
                form=page.locator('[data-theme-form]')
                guest=form.locator('[data-menu-groups-visible]')
                staff=form.locator('[data-staff-menu-groups-visible]')
                expect(guest).to_be_checked()
                expect(staff).to_be_checked()
                check(guest.is_enabled() and staff.is_enabled(), 'actual_admin_both_flags_initially_editable')
                for g,s,name in ((True,False,'staff_off'),(False,False,'both_off'),(False,True,'guest_off'),(True,True,'both_on')):
                    for control,wanted in ((guest,g),(staff,s)):
                        if control.is_checked()!=wanted:
                            control.locator('..').locator('strong').click()
                        assert control.is_checked()==wanted, name+'_label_click'
                    with page.expect_response(lambda res: '/guest-content/api.php' in res.url and res.request.method=='POST' and res.request.post_data_json.get('action')=='theme_save', timeout=90000) as ev:
                        form.locator('button[type=submit]').click()
                    response=ev.value
                    sent=response.request.post_data_json['settings']
                    published=response.json()
                    check(response.ok and sent['menu_groups_visible'] is g and sent['staff_menu_groups_visible'] is s and published.get('success') is True and published['publication']['local_saved'] is True and published['publication']['published'] is True,'actual_admin_'+name+'_save_publish')
                    page.reload()
                    expect(ready).to_have_attribute('data-content-ready','true',timeout=60000)
                    snap=page.request.get(base+'/guest-content/api.php?action=snapshot').json()['snapshot']
                    check(guest.is_checked()==g and staff.is_checked()==s and snap['draft_theme']['menu_groups_visible'] is g and snap['published_theme']['menu_groups_visible'] is g and snap['staff_menu_groups_visible'] is s,'actual_admin_'+name+'_fresh_readback')
                receipt['http_admin_form_tested']=True
                save()
            browser.close()
        # Read only the disposable database ledger through the real PDO connection.
        php = "require $argv[1].'/Web/bootstrap.php'; $c=require $argv[1].'/config.php'; $p=sokna_local_bootstrap($c)->database(); echo json_encode($p->query('SELECT version FROM schema_migrations ORDER BY version')->fetchAll(PDO::FETCH_COLUMN));"
        rows = json.loads(subprocess.check_output(['php','-r',php,str(root)], timeout=30))
        check(rows == expected_migrations, 'exact_migration_IDs_in_database')
        check(all(H((web/n).read_bytes()) == h for n,h in pins.items()), 'all_managed_package_bytes_unchanged_after_install')
    receipt['status'] = pass_status
    save()
finally:
    if proc:
        proc.terminate()
        proc.wait(timeout=10)
