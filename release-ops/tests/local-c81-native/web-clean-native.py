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
    'local-r13-web-clean': ('SCM-OPS-LOCAL-C82-R13-SOFTWARE-ONLY-20261223', '3.0.0-g6.2-workspace.232r13qa-qa', 'LOCAL-232R13QA-CLEAN-WEB-QA-NOT-INSTALL.zip', '9ecf34c327f6b3f80c74495130e017610fd87c29935840853befbab7bfd0034f', '7e55fe7da9d4bc65dc1e45cf8c47ae468818450235dabe95d251f8861f17fb7c', 'PASS_EXACT_R13_WEB_QA_BROWSER_SETUP_SCOPE'),
    'local-r14-web-clean': ('SCM-OPS-LOCAL-C82-R14-SOFTWARE-ONLY-20261224', '3.0.0-g6.2-workspace.232r14qa-qa', 'LOCAL-232R14QA-CLEAN-WEB-QA-NOT-INSTALL.zip', '58ff375d66eb911776aa1c164995a6c536194bc66819e3dc1ddbbf6f6eef2a44', '6d83ca2c825e544cb36f9bb63869d7b653e40d9a5abf56c199572b7816d86699', 'PASS_EXACT_R14_WEB_QA_BROWSER_SETUP_SCOPE'),
}
if request['route'] == 'local-r15b-web-clean':
    checkpoint = 'SCM-OPS-LOCAL-C82-R15B-SOFTWARE-ONLY-20261225'
    version = '3.0.0-g6.2-workspace.232r15bqa-qa'
    filename = 'LOCAL-232R15BQA-CLEAN-WEB-QA-NOT-INSTALL.zip'
    source_digest = 'bbe2510fa6a7b9f70ab1add02520380f2cf38c8732b4fb1ec1b36769050bf92f'
    digest = '20affbd42c050c45ac743413482871186f534d543efb72e39637b9d6497a9fed'
    pass_status = 'PASS_EXACT_R15B_WEB_QA_PREVIEW_SCOPE'
elif request['route'] == 'local-r15c-web-clean':
    checkpoint = 'SCM-OPS-LOCAL-C82-R15C-GUEST-RENDERER-FIX-20261226'
    version = '3.0.0-g6.2-workspace.232r15dqa-qa'
    filename = 'LOCAL-232R15DQA-CLEAN-WEB-QA-NOT-INSTALL.zip'
    source_register = json.loads((P(__file__).resolve().parents[2] / 'source-register.json').read_text())
    source_digest = source_register['checkpoints'][checkpoint]['sources']['local']['zip_sha256']
    digest = None
    pass_status = 'PASS_EXACT_R15C_GUEST_RENDERER_WEB_QA_BROWSER_SETUP_SCOPE'
elif request['route'] == 'local-r15-web-clean':
    checkpoint = 'SCM-OPS-LOCAL-C82-R15-SOFTWARE-ONLY-20261225'
    version = '3.0.0-g6.2-workspace.232r15qa-qa'
    filename = 'LOCAL-232R15QA-CLEAN-WEB-QA-NOT-INSTALL.zip'
    source_register = json.loads((P(__file__).resolve().parents[2] / 'source-register.json').read_text())
    source_digest = source_register['checkpoints'][checkpoint]['sources']['local']['zip_sha256']
    digest = None
    pass_status = 'PASS_EXACT_R15_WEB_QA_BROWSER_SETUP_SCOPE'
elif request['route'] == 'local-r19-web-clean':
    checkpoint = 'SCM-OPS-LOCAL-R19-UX-READBACK-20261227'
    version = '3.1.2-g6.2-workspace.232r19cqa-qa'
    filename = 'LOCAL-232R19CQA-CLEAN-WEB-QA-NOT-INSTALL.zip'
    source_register = json.loads((P(__file__).resolve().parents[2] / 'source-register.json').read_text())
    source_digest = source_register['checkpoints'][checkpoint]['sources']['local']['zip_sha256']
    digest = None
    pass_status = 'PASS_EXACT_R19_WEB_QA_BROWSER_SETUP_SCOPE'
elif request['route'] == 'local-r20-web-clean':
    checkpoint = 'SCM-OPS-LOCAL-R20-GUEST-UI-PARITY-20261227'
    version = '3.1.3-g6.2-workspace.232r20cqa-qa'
    filename = 'LOCAL-232R20CQA-CLEAN-WEB-QA-NOT-INSTALL.zip'
    source_register = json.loads((P(__file__).resolve().parents[2] / 'source-register.json').read_text())
    source_digest = source_register['checkpoints'][checkpoint]['sources']['local']['zip_sha256']
    digest = None
    pass_status = 'PASS_EXACT_R20_WEB_QA_BROWSER_SETUP_SCOPE'
else:
    checkpoint, version, filename, digest, source_digest, pass_status = profiles[request['route']]
assert request['scope'] == 'QA_ONLY_NOT_INSTALL' and request['production_authorized'] is False
assert request['checkpoint'] == checkpoint == proof['checkpoint'] and proof['version'] == version
assert proof['source_sha256'] == result['source_sha256'] == source_digest
if request['route'] == 'local-r20-web-clean':
    receipt['reused_prior_evidence'] = {'local_guest_ui_parity': {'run_id': 52144830694, 'job_id': 161241886252, 'source_tree_sha': '66c1187455ab153d40559adf55f099578839c378', 'result': 'PASS'}}
    save()
archive = build / 'web-qa' / filename
check(result['status'] == 'BLOCKED' and result['web_qa_status'] == 'PASS_STATIC_QA_NOT_INSTALL' and result['production_authorized'] is False, 'factory_full_clean_still_blocked')
if request['route'] in ('local-r15-web-clean','local-r15b-web-clean','local-r15c-web-clean','local-r19-web-clean','local-r20-web-clean'):
    check(proof['web_file'] == filename == result['web_qa_file'], 'exact_registered_r15_web_filename')
    check(proof['source_sha256'] == result['source_sha256'] == source_digest, 'exact_registered_r15_source_zip_sha256')
    if digest is None:
        digest = proof['web_sha256']
check(H(archive.read_bytes()) == digest == proof['web_sha256'] == result['web_qa_sha256'], 'exact_preexisting_QA_web_bytes')
check(proof['functional_source_drift'] == 0 and proof['native_acceptance'] == 'NOT_RUN' and proof['production_authorized'] is False and proof['operator_authorized'] is False, 'original_proof_not_promoted')
receipt.update(web_sha256=digest, target=proof['target'], source_sha256=proof['source_sha256'])
root = r / 'c81-clean-fixture'
web = root / 'Web'
web.mkdir(parents=True)
with zipfile.ZipFile(archive) as z:
    names = z.namelist()
    expected_files = 641 if request['route'] in ('local-r19-web-clean','local-r20-web-clean') else (640 if request['route'] in ('local-r15-web-clean','local-r15b-web-clean','local-r15c-web-clean') else 639)
    check(len(names) == len(set(names)) == expected_files and z.testzip() is None and all(not P(n).is_absolute() and '..' not in pathlib.PurePosixPath(n).parts and '\\' not in n for n in names), 'exact_safe_managed_file_archive')
    check(not any(n in names for n in ('resources/H297_MENU_PRODUCT_MODEL_V2.json','config.php','install.lock')), 'no_private_or_installed_state')
    pins = {n: H(z.read(n)) for n in names}
    inv = json.loads(z.read('resources/local-managed-files-v1.json'))
    ident = json.loads(z.read('resources/release-identity-v1.json'))
    check(set(inv['files']) == set(names) and ident['version'] == version and ident['source']['managed_file_count'] == len(names), 'packaged_metadata_identity')
    z.extractall(web)
expected_migrations = sorted(P(n).stem for n in pins if n.startswith('database/migrations/') and n.endswith('.sql'))
expected_migration_count = 101 if request['route'] in ('local-r15-web-clean','local-r15b-web-clean','local-r15c-web-clean','local-r19-web-clean','local-r20-web-clean') else 100
check(len(expected_migrations) == expected_migration_count, 'exact_migration_catalog')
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
            check(health['migrations_applied'] == health['migration_files'] == expected_migration_count and all(health[k]=='ok' for k in ('database','admin','installation_identity','default_content')), f'setup_final_health_{expected_migration_count}')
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
            if request['route'] in ('local-r19-web-clean','local-r20-web-clean'):
                # Clean-install UI smoke on the exact registered R19/R20 package. Screenshots are
                # evidence only; page-level horizontal overflow is a hard failure.
                ui_prefix = 'r20' if request['route'] == 'local-r20-web-clean' else 'r19'
                def no_page_overflow():
                    return page.evaluate("() => document.documentElement.scrollWidth <= window.innerWidth + 2")
                page.goto(base+'/staff-consumption/')
                staff=page.locator('[data-staff-consumption-workspace]')
                expect(staff).to_be_visible(timeout=60000)
                history_tab=staff.locator('.sc-staff-daily-nav [data-tab="history"]')
                expect(history_tab).to_be_visible()
                history_tab.click()
                expect(staff.locator('[data-history-filters]')).to_be_visible()
                expect(staff.locator('[data-history-scroll]')).to_be_visible()
                check(no_page_overflow(),'r19_staff_consumption_history_no_horizontal_page_overflow_desktop')
                page.screenshot(path=str(out/f'{ui_prefix}-staff-consumption-history-desktop.png'),full_page=True)
                page.set_viewport_size({'width':390,'height':844})
                check(no_page_overflow(),'r19_staff_consumption_history_no_horizontal_page_overflow_mobile')
                page.screenshot(path=str(out/f'{ui_prefix}-staff-consumption-history-mobile.png'),full_page=True)
                page.set_viewport_size({'width':1366,'height':920})
                page.wait_for_timeout(250)  # let the shell's 200 ms drawer transition settle before geometry capture
                staff.locator('.sc-tabs [data-tab="reports"]').click()
                expect(staff.locator('[data-panel="reports"]')).to_be_visible(timeout=60000)
                expect(staff.locator('[data-report-load]')).to_be_visible()
                page.screenshot(path=str(out/f'{ui_prefix}-staff-consumption-report-desktop.png'),full_page=True)
                report_shell_geometry = page.evaluate("""() => {
                  const box = (el) => { if (!el) return null; const r = el.getBoundingClientRect(); const s = getComputedStyle(el); return {left:r.left,right:r.right,top:r.top,bottom:r.bottom,width:r.width,height:r.height,position:s.position,zIndex:s.zIndex,display:s.display,visibility:s.visibility,transform:s.transform,leftInset:s.left,rightInset:s.right,inlineStart:s.insetInlineStart,inlineEnd:s.insetInlineEnd}; };
                  return {
                    viewport:window.innerWidth,
                    document:document.documentElement.scrollWidth,
                    body:document.body.scrollWidth,
                    client:document.documentElement.clientWidth,
                    navCompact:document.body.classList.contains('sc-nav-compact'),
                    shell:box(document.querySelector('.sc-shell')),
                    nav:box(document.querySelector('[data-product-nav]')),
                    main:box(document.querySelector('.sc-shell__main')),
                    content:box(document.querySelector('.sc-shell__content')),
                    topbar:box(document.querySelector('[data-product-topbar]'))
                  };
                }""")
                receipt[f'{ui_prefix}_staff_consumption_report_shell_geometry'] = report_shell_geometry
                save()
                report_desktop_geometry = {k:report_shell_geometry[k] for k in ('viewport','document','body','client')}
                receipt[f'{ui_prefix}_staff_consumption_report_desktop_geometry'] = report_desktop_geometry
                save()
                check(report_desktop_geometry['document'] <= report_desktop_geometry['viewport'] + 2, f'{ui_prefix}_staff_consumption_report_no_horizontal_page_overflow_desktop')
                page.set_viewport_size({'width':390,'height':844})
                page.wait_for_timeout(250)
                page.screenshot(path=str(out/f'{ui_prefix}-staff-consumption-report-mobile.png'),full_page=True)
                report_mobile_geometry = page.evaluate("() => ({viewport:window.innerWidth, document:document.documentElement.scrollWidth, body:document.body.scrollWidth, client:document.documentElement.clientWidth})")
                receipt[f'{ui_prefix}_staff_consumption_report_mobile_geometry'] = report_mobile_geometry
                save()
                check(report_mobile_geometry['document'] <= report_mobile_geometry['viewport'] + 2, f'{ui_prefix}_staff_consumption_report_no_horizontal_page_overflow_mobile')
                page.set_viewport_size({'width':1366,'height':920})
                page.wait_for_timeout(250)
                page.goto(base+'/reports/')
                reports=page.locator('[data-reports]')
                expect(reports).to_be_visible(timeout=60000)
                expect(reports.locator('[data-report-form]')).to_be_visible()
                expect(reports.locator('[data-report-section-nav]')).to_be_visible()
                expect(reports.locator('[data-summary]')).to_be_visible()
                check(no_page_overflow(),'r19_reports_overview_no_horizontal_page_overflow_desktop')
                page.screenshot(path=str(out/f'{ui_prefix}-reports-overview-desktop.png'),full_page=True)
                page.locator('#report-tab-operations').click()
                expect(page.locator('[data-operations-report]')).to_be_visible()
                page.set_viewport_size({'width':390,'height':844})
                page.wait_for_timeout(250)
                check(no_page_overflow(),'r19_reports_operations_no_horizontal_page_overflow_mobile')
                page.screenshot(path=str(out/f'{ui_prefix}-reports-operations-mobile.png'),full_page=True)
                receipt[f'{ui_prefix}_clean_ui_smoke_tested']=True
                receipt[f'{ui_prefix}_clean_ui_screenshots']=[
                    f'{ui_prefix}-staff-consumption-history-desktop.png',
                    f'{ui_prefix}-staff-consumption-history-mobile.png',
                    f'{ui_prefix}-staff-consumption-report-desktop.png',
                    f'{ui_prefix}-staff-consumption-report-mobile.png',
                    f'{ui_prefix}-reports-overview-desktop.png',
                    f'{ui_prefix}-reports-operations-mobile.png'
                ]
                save()
                if request['route'] == 'local-r20-web-clean':
                    # Expanded UX audit capture: every staff-consumption workspace and every
                    # report section, at desktop and mobile widths. No business actions are submitted.
                    audit_screenshots = []
                    audit_steps = []

                    def capture_audit_screen(name, viewport_name):
                        page.wait_for_timeout(300)
                        geometry = page.evaluate("() => ({viewport:window.innerWidth, document:document.documentElement.scrollWidth, body:document.body.scrollWidth})")
                        check(geometry['document'] <= geometry['viewport'] + 2, f'r20_audit_{name}_{viewport_name}_no_horizontal_overflow')
                        filename = f'r20-audit-{name}-{viewport_name}.png'
                        page.screenshot(path=str(out/filename), full_page=True)
                        audit_screenshots.append(filename)
                        audit_steps.append({'step':name,'viewport':viewport_name,'document_width':geometry['document'],'body_width':geometry['body'],'viewport_width':geometry['viewport']})

                    def capture_audit_both(name):
                        page.set_viewport_size({'width':1366,'height':920})
                        capture_audit_screen(name,'desktop')
                        page.set_viewport_size({'width':390,'height':844})
                        capture_audit_screen(name,'mobile')
                        page.set_viewport_size({'width':1366,'height':920})

                    page.goto(base+'/staff-consumption/')
                    staff=page.locator('[data-staff-consumption-workspace]')
                    expect(staff).to_be_visible(timeout=60000)
                    expect(staff.locator('[data-panel="daily"]')).to_be_visible()
                    daily_subtabs = staff.locator('.sc-staff-daily-nav [data-tab]').evaluate_all("(nodes) => nodes.map(node => node.getAttribute('data-tab'))")
                    for daily_key in daily_subtabs:
                        tab=staff.locator(f'.sc-staff-daily-nav [data-tab="{daily_key}"]')
                        tab.click()
                        expect(staff.locator(f'[data-panel="{daily_key}"]')).to_be_visible(timeout=30000)
                        capture_audit_both('staff-daily-'+daily_key)

                    for main_key in ('management','accounts','reports'):
                        main_tab=staff.locator(f'.sc-tabs [data-tab="{main_key}"]')
                        if main_tab.count()==0:
                            continue
                        main_tab.click()
                        expect(staff.locator(f'[data-panel="{main_key}"]')).to_be_visible(timeout=30000)
                        if main_key == 'management':
                            benefit_keys=staff.locator('[data-benefit-tab]').evaluate_all("(nodes) => nodes.map(node => node.getAttribute('data-benefit-tab'))")
                            benefit_form_screenshots = []
                            for benefit_key in benefit_keys:
                                benefit_tab=staff.locator(f'[data-benefit-tab="{benefit_key}"]')
                                benefit_tab.click()
                                expect(benefit_tab).to_have_attribute('aria-selected','true')
                                new_button=staff.locator(f'[data-benefit-new="{benefit_key}"]')
                                expect(new_button).to_be_visible()
                                new_button.click()
                                editor=staff.locator(f'[data-benefit-editor="{benefit_key}"]')
                                expect(editor).to_be_visible(timeout=30000)
                                capture_audit_both('staff-benefits-form-'+benefit_key)
                                benefit_form_screenshots.extend([
                                    f'{ui_prefix}-audit-staff-benefits-form-{benefit_key}-desktop.png',
                                    f'{ui_prefix}-audit-staff-benefits-form-{benefit_key}-mobile.png'
                                ])
                                cancel=editor.locator('[data-benefit-editor-cancel]')
                                cancel.click()
                                expect(editor).to_be_hidden(timeout=30000)
                        else:
                            capture_audit_both('staff-'+main_key)

                    page.goto(base+'/reports/')
                    reports=page.locator('[data-reports]')
                    expect(reports).to_be_visible(timeout=60000)
                    report_tab_ids=reports.locator('[data-report-section-nav] a').evaluate_all("(nodes) => nodes.map(node => node.id)")
                    report_sections=[]
                    for tab_id in report_tab_ids:
                        report_tab=page.locator('#'+tab_id)
                        href=report_tab.get_attribute('href') or ''
                        section_id=href.lstrip('#')
                        if not section_id:
                            continue
                        report_tab.click()
                        expect(report_tab).to_have_attribute('aria-selected','true',timeout=30000)
                        expect(page.locator('#'+section_id)).to_be_visible(timeout=60000)
                        report_sections.append(section_id)
                        capture_audit_both('reports-'+section_id.replace('report-',''))

                    page.set_viewport_size({'width':1366,'height':920})
                    page.goto(base+'/staff-consumption/')
                    staff=page.locator('[data-staff-consumption-workspace]')
                    expect(staff).to_be_visible(timeout=60000)
                    staff.locator('.sc-tabs [data-tab="reports"]').click()
                    expect(staff.locator('[data-panel="reports"]')).to_be_visible(timeout=60000)
                    kpi_grid=staff.locator('.sc-staff-report-panel .sc-summary-grid').evaluate("""el => {
                        const style=getComputedStyle(el), cards=[...el.children].map(card=>{const r=card.getBoundingClientRect();return {left:r.left,right:r.right,width:r.width,top:r.top,bottom:r.bottom}});
                        return {columns:style.gridTemplateColumns.split(' ').length,gap:style.gap,width:el.getBoundingClientRect().width,cards};
                    }""")
                    receipt['r20_staff_report_kpi_grid_geometry_before_fix']=kpi_grid
                    receipt['r20_full_ui_audit']={
                        'status':'CAPTURED',
                        'scope':'all visible staff-consumption main/subtabs and every available report section',
                        'viewports':[{'width':1366,'height':920},{'width':390,'height':844}],
                        'staff_consumption_steps':[
                            'staff-daily-self','staff-daily-proxy','staff-daily-history',
                            'staff-benefits-policy','staff-benefits-rule','staff-benefits-profile','staff-benefits-override',
                            'staff-accounts','staff-reports'
                        ],
                        'reports_sections':report_sections,
                        'benefit_editor_forms':benefit_keys,
                        'benefit_form_screenshots':benefit_form_screenshots,
                        'screenshot_count':len(audit_screenshots),
                        'screenshots':audit_screenshots,
                        'geometry_checks':audit_steps,
                        'notes':['Screenshots use a clean QA database; empty states are real and populated-data density is not inferred from them.','No consumption, payment, waiver, benefit, or report mutation was submitted during capture.']
                    }
                    save()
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
            if request['route'] in ('local-r13-web-clean','local-r14-web-clean'):
                # Seed only the disposable installed database via its canonical services.
                # Exercise the actual authenticated editor and network save/readback.
                seed = r'''require $argv[1].'/Web/bootstrap.php';$c=require $argv[1].'/config.php';$core=sokna_local_bootstrap($c);$p=$core->database();$a=$p->query("SELECT id,role FROM users WHERE username='c81-clean-owner'")->fetch(PDO::FETCH_ASSOC);$s=$core->catalogAdmin();$m=(int)$s->saveMenu(['name'=>'R13 UI Breakfast','status'=>'active','daily_start'=>'07:00','daily_end'=>'12:00'],$a)['id'];$cat=(int)$s->saveCategory(['name'=>'R13 UI Category','lifecycle_status'=>'active','guest_visible'=>true,'staff_visible'=>true,'menu_ids'=>[$m]],$a)['id'];$i=(int)$s->saveItem(['category_id'=>$cat,'name'=>'R13 UI Item','price'=>18000,'lifecycle_status'=>'active','available'=>true,'guest_visible'=>true,'staff_visible'=>true,'menu_ids'=>[$m],'preparation_station'=>'kitchen','sellable_kind'=>'menu_item'],$a)['id'];echo json_encode($i);'''
                item_id = json.loads(subprocess.check_output(['php','-r',seed,str(root)],timeout=30))
                def open_editor():
                    page.goto(base+'/catalog/')
                    row=page.locator('[data-search-target="item:'+str(item_id)+'"]')
                    expect(row).to_be_visible(timeout=60000)
                    row.get_by_role('button',name='ویرایش',exact=True).click()
                    page.locator('[data-open-full-from-quick]').click()
                    form=page.locator('[data-item-form]')
                    expect(form).to_be_visible()
                    section=form.locator('[data-item-schedule-advanced]')
                    if section.get_attribute('open') is None:
                        section.locator(':scope > summary').click()
                    return form
                def save_item(form):
                    with page.expect_response(lambda res: '/catalog/api.php' in res.url and res.request.method=='POST' and res.request.post_data_json.get('action')=='item_full_save',timeout=90000) as ev:
                        form.locator('button[type=submit][value=submit]').click()
                    response=ev.value
                    check(response.ok and response.json().get('result',{}).get('atomic') is True,'actual_admin_save_'+str(len(receipt['checks'])))
                    expect(form).not_to_be_visible(timeout=60000)
                    sent=response.request.post_data_json['item']
                    receipt.setdefault('schedule_sent_values',[]).append({k:sent.get(k) for k in ('daily_start','daily_end','schedule_start','schedule_end')})
                    save()
                    return sent
                def hhmm(value):
                    # HTML time controls may serialize zero seconds explicitly.
                    s=str(value)
                    return s[:5] if len(s)==5 or (len(s)==8 and s[5:]==':00') else s
                form=open_editor()
                dates=form.locator('[data-item-date-range]')
                check(dates.get_attribute('open') is None and not form.locator('[name=schedule_start]').input_value() and not form.locator('[name=schedule_end]').input_value(),'optional_dates_initially_empty_and_collapsed')
                def pick_time(name,hour):
                    control=form.locator('[name='+name+'] + .sc-time-control .sc-time-trigger')
                    expect(control).to_be_visible()
                    control.click()
                    picker=page.locator('dialog.sc-time-picker[open]')
                    picker.locator('[data-time-hour]').select_option(hour)
                    picker.locator('[data-time-minute]').select_option('00')
                    picker.locator('[data-time-apply]').click()
                    expect(picker).not_to_be_visible()
                    expect(form.locator('[name='+name+']')).to_have_value(hour+':00')
                pick_time('daily_start','07')
                pick_time('daily_end','12')
                check(form.locator('[name=schedule_date_start]').get_attribute('type')=='date' and form.locator('[name=schedule_start]').get_attribute('type')=='datetime-local','scoped_native_dates_not_reenhanced')
                sent=save_item(form)
                check(hhmm(sent['daily_start'])=='07:00' and hhmm(sent['daily_end'])=='12:00' and sent['schedule_start']==sent['schedule_end']=='','actual_daily_save_without_dates')
                form=open_editor()
                check(hhmm(form.locator('[name=daily_start]').input_value())=='07:00' and hhmm(form.locator('[name=daily_end]').input_value())=='12:00' and not form.locator('[name=schedule_start]').input_value(),'actual_daily_persisted_after_reload')
                dates=form.locator('[data-item-date-range]')
                if dates.get_attribute('open') is None:
                    dates.locator(':scope > summary').click()
                form.locator('[name=schedule_date_start]').fill('2026-12-23')
                form.locator('[name=schedule_date_end]').fill('2026-12-24')
                sent=save_item(form)
                check(sent['schedule_start'] in ('2026-12-23T00:00','2026-12-23T00:00:00') and sent['schedule_end']=='2026-12-24T23:59:59','actual_date_only_full_day_bounds')
                form=open_editor()
                check(form.locator('[name=schedule_date_start]').input_value()=='2026-12-23' and form.locator('[name=schedule_date_end]').input_value()=='2026-12-24' and form.locator('[name=schedule_end]').input_value()=='2026-12-24T23:59:59','actual_date_only_readback')
                advanced=form.locator('[data-item-exact-dates]')
                if advanced.get_attribute('open') is None:
                    advanced.locator(':scope > summary').click()
                form.locator('[name=schedule_start]').fill('2026-12-23T09:15:12')
                form.locator('[name=schedule_end]').fill('2026-12-24T11:16:23')
                sent=save_item(form)
                check(sent['schedule_start']=='2026-12-23T09:15:12' and sent['schedule_end']=='2026-12-24T11:16:23','actual_advanced_seconds_preserved_in_save')
                form=open_editor()
                check(form.locator('[name=schedule_start]').input_value()=='2026-12-23T09:15:12' and form.locator('[name=schedule_end]').input_value()=='2026-12-24T11:16:23','actual_advanced_seconds_readback')
                # Save again without touching the advanced values; no shared enhancement may truncate them.
                sent=save_item(form)
                check(sent['schedule_start']=='2026-12-23T09:15:12' and sent['schedule_end']=='2026-12-24T11:16:23','actual_noop_resave_preserves_seconds')
                form=open_editor()
                form.locator('[name=schedule_date_start]').fill('')
                form.locator('[name=schedule_date_end]').fill('')
                sent=save_item(form)
                check(sent['schedule_start']==sent['schedule_end']=='' and hhmm(sent['daily_start'])=='07:00' and hhmm(sent['daily_end'])=='12:00','actual_clear_dates_preserves_daily')
                form=open_editor()
                check(not form.locator('[name=schedule_start]').input_value() and not form.locator('[name=schedule_end]').input_value() and hhmm(form.locator('[name=daily_start]').input_value())=='07:00','actual_cleared_dates_readback')
                page.screenshot(path=str(out/'schedule-editor.png'))
                receipt['http_schedule_editor_tested']=True
                save()
            if request['route'] in ('local-r15-web-clean','local-r15c-web-clean','local-r19-web-clean','local-r20-web-clean'):
                # Real owner UI archive/restore flow plus the canonical ledger-write guard.
                page.goto(base+'/subscribers/')
                workspace=page.locator('[data-subscriber-workspace]')
                expect(workspace).to_be_visible(timeout=60000)
                page.locator('[data-new-subscriber]').click()
                editor=page.locator('[data-subscriber-form]')
                editor.locator('[data-form-name]').fill('R15 Archive Fixture')
                editor.locator('[data-form-mobile]').fill('09123456780')
                with page.expect_response(lambda res: '/subscribers/api.php' in res.url and res.request.method=='POST' and res.request.post_data_json.get('action')=='create',timeout=90000) as ev:
                    editor.locator('button[type=submit]').click()
                created=ev.value
                check(created.ok and created.json().get('success') is True,'actual_admin_customer_create')
                subscriber_id=int(created.json()['result']['id'])
                row=page.locator('[data-subscriber-list] [data-subscriber-id="'+str(subscriber_id)+'"]')
                expect(row).to_be_visible(timeout=60000)
                row.click()
                detail=page.locator('[data-subscriber-detail]')
                expect(detail).to_be_visible(timeout=60000)
                archive_button=detail.get_by_role('button',name='انتقال به آرشیو',exact=True)
                expect(archive_button).to_be_visible()
                with page.expect_response(lambda res: '/subscribers/api.php' in res.url and res.request.method=='POST' and res.request.post_data_json.get('action')=='archive',timeout=90000) as ev:
                    archive_button.click()
                    confirm=page.get_by_role('dialog').get_by_role('button',name='تأیید',exact=True)
                    confirm.click()
                archived=ev.value
                check(archived.ok and archived.json().get('result',{}).get('archived') is True,'actual_admin_customer_archive')
                guard = r'''require $argv[1].'/Web/bootstrap.php';$c=require $argv[1].'/config.php';$core=sokna_local_bootstrap($c);$p=$core->database();$u=$p->prepare('SELECT id FROM users WHERE username=?');$u->execute(['c81-clean-owner']);$actor=(int)$u->fetchColumn();$id=(int)$argv[2];$p->beginTransaction();try{$core->subscribers()->insertLedgerTx($id,'invoice',1000,$actor,1,null,null,'R15 archive guard','R15 QA',null,'r15-archived-ledger-guard');$p->rollBack();echo json_encode(['blocked'=>false]);}catch(Throwable $e){$blocked=property_exists($e,'httpStatus')&&(int)$e->httpStatus===409;if($p->inTransaction())$p->rollBack();echo json_encode(['blocked'=>$blocked,'http_status'=>property_exists($e,'httpStatus')?(int)$e->httpStatus:null]);}'''
                guard_result=json.loads(subprocess.check_output(['php','-r',guard,str(root),str(subscriber_id)],timeout=30))
                check(guard_result.get('blocked') is True and guard_result.get('http_status')==409,'archived_customer_financial_write_blocked')
                page.locator('[data-status-filter]').select_option('archived')
                archived_row=page.locator('[data-subscriber-list] [data-subscriber-id="'+str(subscriber_id)+'"]')
                expect(archived_row).to_be_visible(timeout=60000)
                archived_row.click()
                expect(detail).to_be_visible(timeout=60000)
                restore_button=detail.get_by_role('button',name='بازگردانی از آرشیو',exact=True)
                expect(restore_button).to_be_visible()
                with page.expect_response(lambda res: '/subscribers/api.php' in res.url and res.request.method=='POST' and res.request.post_data_json.get('action')=='restore',timeout=90000) as ev:
                    restore_button.click()
                    page.get_by_role('dialog').get_by_role('button',name='تأیید',exact=True).click()
                restored=ev.value
                check(restored.ok and restored.json().get('result',{}).get('archived') is False,'actual_admin_customer_restore')
                expect(archived_row).to_have_count(0,timeout=60000)
                page.locator('[data-status-filter]').select_option('all')
                restored_row=page.locator('[data-subscriber-list] [data-subscriber-id="'+str(subscriber_id)+'"]')
                expect(restored_row).to_be_visible(timeout=60000)
                final_state = r'''require $argv[1].'/Web/bootstrap.php';$c=require $argv[1].'/config.php';$p=sokna_local_bootstrap($c)->database();$q=$p->prepare('SELECT s.active,s.archived_at,(SELECT COUNT(*) FROM subscriber_ledger l WHERE l.subscriber_id=s.id) ledger_count FROM subscribers s WHERE s.id=?');$q->execute([(int)$argv[2]]);echo json_encode($q->fetch(PDO::FETCH_ASSOC));'''
                state=json.loads(subprocess.check_output(['php','-r',final_state,str(root),str(subscriber_id)],timeout=30))
                check(int(state['active'])==1 and state['archived_at'] is None and int(state['ledger_count'])==0,'restored_customer_state_and_history_preserved')
                page.screenshot(path=str(out/'subscriber-archive.png'))
                receipt['http_subscriber_archive_tested']=True
                save()

                # Manager-only closeout of an old preparation follow-up. The adjustment
                # remains pending; only the separate follow-up is closed.
                prep_seed = r'''require $argv[1].'/Web/bootstrap.php';$c=require $argv[1].'/config.php';$core=sokna_local_bootstrap($c);$p=$core->database();$u=$p->prepare('SELECT id,role FROM users WHERE username=?');$u->execute(['c81-clean-owner']);$actor=$u->fetch(PDO::FETCH_ASSOC);$tables=array_map('intval',$p->query('SELECT id FROM cafe_tables WHERE active=1 ORDER BY table_number,id LIMIT 2')->fetchAll(PDO::FETCH_COLUMN));if(count($tables)<2)throw new RuntimeException('FOLLOWUP_FIXTURE_NEEDS_TWO_ACTIVE_TABLES');$openTable=$tables[0];$completedOpenTable=$tables[1];$menu=(int)$core->catalogAdmin()->saveMenu(['name'=>'R15C Followup Breakfast','status'=>'active','daily_start'=>'00:00','daily_end'=>'23:59'],$actor)['id'];$cat=(int)$core->catalogAdmin()->saveCategory(['name'=>'R15C Followup Category','audience'=>'both','lifecycle_status'=>'active','guest_visible'=>true,'staff_visible'=>true,'menu_ids'=>[$menu]],$actor)['id'];$item=(int)$core->catalogAdmin()->saveItem(['category_id'=>$cat,'name'=>'R15C Followup Item','price'=>18000,'lifecycle_status'=>'active','available'=>true,'guest_visible'=>true,'staff_visible'=>true,'menu_ids'=>[$menu],'preparation_station'=>'kitchen','sellable_kind'=>'menu_item'],$actor)['id'];$clock=$core->businessClock()->assignment();$oldAt=(new DateTimeImmutable($clock['business_date'].' 12:00:00',new DateTimeZone('Asia/Tehran')))->modify('-1 day')->format('Y-m-d H:i:s');$makeOld=function(string $token,int $tableId,string $state) use($core,$p,$actor,$item,$oldAt):array{$order=$core->staffQuickOrders()->commit(['request_token'=>'R15C-'.$token.'-'.bin2hex(random_bytes(6)),'table_id'=>$tableId,'occurred_at'=>$oldAt,'items'=>[['id'=>$item,'quantity'=>1,'fulfillment_mode'=>'dine_in','note'=>'']]],$actor);$sessionId=(int)$order['session_id'];if($sessionId<1)throw new RuntimeException('FOLLOWUP_FIXTURE_SESSION_MISSING');if($state==='completed_open'){$p->prepare("UPDATE orders SET status='completed' WHERE id=?")->execute([(int)$order['order_id']]);$p->prepare("INSERT INTO order_status_history(order_id,from_status,to_status,actor_user_id) VALUES(?,'accounted','completed',?)")->execute([(int)$order['order_id'],(int)$actor['id']]);}elseif($state!=='accounted_open')throw new RuntimeException('FOLLOWUP_FIXTURE_STATE_INVALID');$adj=$p->prepare('INSERT INTO order_item_adjustments(request_id,order_id,order_item_id,area_key,from_quantity,to_quantity,delta_quantity,preparation_claimed_before,preparation_ack_status,inventory_quantity_delta,inventory_effect,actor_user_id) VALUES(?,?,?,?,?,?,?,?,?,?,?,?)');$adj->execute([$token.'-adjustment-'.bin2hex(random_bytes(6)),(int)$order['order_id'],(int)$order['lines'][0]['order_item_id'],'kitchen',1,2,1,1,'pending',0,'preserve_consumption_after_claim',(int)$actor['id']]);return ['order_id'=>(int)$order['order_id'],'adjustment_id'=>(int)$p->lastInsertId(),'session_id'=>$sessionId,'business_date'=>$order['business_date']];};$open=$makeOld('accounted-open',$openTable,'accounted_open');$completedOpen=$makeOld('completed-open',$completedOpenTable,'completed_open');$older=$core->orders()->commit(['client_token'=>'r15c-preparation-older-'.bin2hex(random_bytes(6)),'source'=>'staff','actor_user_id'=>(int)$actor['id'],'table_id'=>$completedOpenTable,'order_context'=>'table_service','status'=>'accounted','items'=>[['id'=>$item,'quantity'=>1,'fulfillment_mode'=>'dine_in','note'=>'']]]);$newer=$core->orders()->commit(['client_token'=>'r15c-preparation-newer-'.bin2hex(random_bytes(6)),'source'=>'staff','actor_user_id'=>(int)$actor['id'],'table_id'=>$completedOpenTable,'order_context'=>'table_service','status'=>'accounted','items'=>[['id'=>$item,'quantity'=>2,'fulfillment_mode'=>'dine_in','note'=>'']]]);$p->prepare('UPDATE orders SET created_at=DATE_SUB(NOW(),INTERVAL 2 MINUTE) WHERE id=?')->execute([(int)$older['order_id']]);$p->prepare('UPDATE orders SET created_at=DATE_SUB(NOW(),INTERVAL 1 MINUTE) WHERE id=?')->execute([(int)$newer['order_id']]);echo json_encode(['open_order_id'=>$open['order_id'],'open_adjustment_id'=>$open['adjustment_id'],'open_session_id'=>$open['session_id'],'open_business_date'=>$open['business_date'],'completed_open_order_id'=>$completedOpen['order_id'],'completed_open_adjustment_id'=>$completedOpen['adjustment_id'],'completed_open_session_id'=>$completedOpen['session_id'],'completed_open_business_date'=>$completedOpen['business_date'],'current_business_date'=>$clock['business_date'],'older_order_id'=>(int)$older['order_id'],'newer_order_id'=>(int)$newer['order_id'],'older_business_date'=>$older['business_date'],'newer_business_date'=>$newer['business_date']]);''' 
                prep_fixture=json.loads(subprocess.check_output(['php','-r',prep_seed,str(root)],timeout=60))
                check(prep_fixture['open_business_date'] < prep_fixture['current_business_date'] and prep_fixture['completed_open_business_date'] < prep_fixture['current_business_date'],'old_business_date_followup_fixtures')
                page.goto(base+'/waiter/')
                prep_root=page.locator('[data-preparation-workspace]')
                expect(prep_root).to_be_visible(timeout=60000)
                page.locator('[data-preparation-tab="carryover"]').click()
                open_card=page.locator('[data-preparation-order="'+str(prep_fixture['open_order_id'])+'"]')
                completed_open_card=page.locator('[data-preparation-order="'+str(prep_fixture['completed_open_order_id'])+'"]')
                for card in (open_card,completed_open_card):expect(card).to_be_visible(timeout=60000)
                for card in (open_card,completed_open_card):
                    expect(card.locator('[data-preparation-action^="close-old:"]')).to_have_count(0)
                    expect(card).to_contain_text('حساب هنوز بسته نشده؛ پیگیری باز می‌ماند.')
                check(True,'open_and_unsettled_followups_stay_visible_without_close_action')
                guard = r'''require $argv[1].'/Web/bootstrap.php';$c=require $argv[1].'/config.php';$core=sokna_local_bootstrap($c);$p=$core->database();$u=$p->prepare('SELECT id,role FROM users WHERE username=?');$u->execute(['c81-clean-owner']);$actor=$u->fetch(PDO::FETCH_ASSOC);$blocked=false;try{$core->preparation()->closeOldOrderFollowups(['order_id'=>(int)$argv[2],'reason'=>'آزمون جلوگیری از بستن حساب باز'],$actor);}catch(Throwable $e){$blocked=property_exists($e,'httpStatus')&&(int)$e->httpStatus===409;}$q=$p->prepare('SELECT COUNT(*) FROM order_preparation_adjustment_followups WHERE adjustment_id=?');$q->execute([(int)$argv[3]]);echo json_encode(['blocked'=>$blocked,'followups'=>(int)$q->fetchColumn()]);'''
                open_guard=json.loads(subprocess.check_output(['php','-r',guard,str(root),str(prep_fixture['open_order_id']),str(prep_fixture['open_adjustment_id'])],timeout=30))
                completed_open_guard=json.loads(subprocess.check_output(['php','-r',guard,str(root),str(prep_fixture['completed_open_order_id']),str(prep_fixture['completed_open_adjustment_id'])],timeout=30))
                check(open_guard['blocked'] is True and open_guard['followups']==0,'accounted_open_session_backend_guard_409')
                check(completed_open_guard['blocked'] is True and completed_open_guard['followups']==0,'completed_order_open_session_backend_guard_409')
                page.screenshot(path=str(out/'preparation-carryover-open-guard.png'))
                checkout = r'''require $argv[1].'/Web/bootstrap.php';$c=require $argv[1].'/config.php';$core=sokna_local_bootstrap($c);$p=$core->database();$u=$p->prepare('SELECT id,role FROM users WHERE username=?');$u->execute(['c81-clean-owner']);$actor=$u->fetch(PDO::FETCH_ASSOC);$sessionId=(int)$argv[2];$orderId=(int)$argv[3];$account=$core->settlements()->accountTx($sessionId);$amount=(int)$account['remaining_total'];if($amount<1)throw new RuntimeException('FOLLOWUP_FIXTURE_SETTLEMENT_AMOUNT_INVALID');$core->settlements()->settle(['session_id'=>$sessionId,'request_id'=>'r15c-followup-real-checkout-'.bin2hex(random_bytes(6)),'destination'=>'direct','mode'=>'full','expected_session_id'=>$sessionId,'expected_remaining_total'=>$amount,'expected_signature'=>(string)$account['signature'],'tenders'=>[['type'=>'cash','amount'=>$amount]],'print_receipt'=>false],$actor);$q=$p->prepare("SELECT o.status order_status,ts.status session_status,ts.ended_reason,(SELECT COUNT(*) FROM settlement_records sr WHERE sr.session_id=ts.id AND sr.status='completed') settlement_count FROM orders o JOIN table_sessions ts ON ts.id=o.session_id WHERE o.id=?");$q->execute([$orderId]);$state=$q->fetch(PDO::FETCH_ASSOC);if(!is_array($state)||(string)$state['order_status']!=='completed'||(string)$state['session_status']!=='closed'||(string)$state['ended_reason']!=='checkout'||(int)$state['settlement_count']<1)throw new RuntimeException('REAL_SETTLEMENT_CHECKOUT_STATE_NOT_PROVEN');echo json_encode($state);'''
                checkout_state=json.loads(subprocess.check_output(['php','-r',checkout,str(root),str(prep_fixture['open_session_id']),str(prep_fixture['open_order_id'])],timeout=60))
                check(checkout_state['order_status']=='completed' and checkout_state['session_status']=='closed' and checkout_state['ended_reason']=='checkout' and int(checkout_state['settlement_count'])>=1,'real_settlement_produces_closed_checkout_state')
                receipt['real_settlement_checkout_path_tested']=True
                save()
                page.screenshot(path=str(out/'preparation-carryover-real-checkout.png'))
                page.reload()
                page.locator('[data-preparation-tab="carryover"]').click()
                open_card=page.locator('[data-preparation-order="'+str(prep_fixture['open_order_id'])+'"]')
                completed_open_card=page.locator('[data-preparation-order="'+str(prep_fixture['completed_open_order_id'])+'"]')
                expect(open_card).to_be_visible(timeout=60000)
                expect(completed_open_card).to_be_visible(timeout=60000)
                close_button=open_card.locator('[data-preparation-action="close-old:'+str(prep_fixture['open_order_id'])+'"]')
                expect(close_button).to_be_visible()
                expect(close_button).to_be_enabled()
                expect(completed_open_card.locator('[data-preparation-action^="close-old:"]')).to_have_count(0)
                close_button.click()
                prompt_dialog=page.locator('dialog[data-app-dialog][open]')
                expect(prompt_dialog).to_be_visible()
                reason_input=prompt_dialog.locator('[data-dialog-field] input')
                expect(reason_input).to_be_visible()
                reason_input.fill('آزمون بستن پیگیری در محیط آزمایشگاهی')
                with page.expect_response(lambda res: res.request.method=='POST' and 'close_old_followups' in (res.request.post_data or ''),timeout=90000) as ev:
                    prompt_dialog.locator('[data-dialog-role="primary"]').click()
                closed_response=ev.value
                check(closed_response.ok and closed_response.json().get('success') is True and closed_response.json().get('closed_count')==1 and closed_response.json().get('status')=='closed_without_ack','actual_manager_close_old_preparation_followup_after_real_settlement')
                expect(open_card).to_have_count(0,timeout=60000)
                expect(completed_open_card).to_be_visible()
                prep_readback = r'''require $argv[1].'/Web/bootstrap.php';$c=require $argv[1].'/config.php';$p=sokna_local_bootstrap($c)->database();$q=$p->prepare('SELECT f.reason,f.actor_user_id,a.preparation_ack_status,a.acknowledged_by_user_id,a.acknowledged_at FROM order_preparation_adjustment_followups f JOIN order_item_adjustments a ON a.id=f.adjustment_id WHERE f.adjustment_id=?');$q->execute([(int)$argv[2]]);echo json_encode($q->fetch(PDO::FETCH_ASSOC));'''
                prep_state=json.loads(subprocess.check_output(['php','-r',prep_readback,str(root),str(prep_fixture['open_adjustment_id'])],timeout=30))
                check(bool(prep_state['reason']) and int(prep_state['actor_user_id'])>0 and prep_state['preparation_ack_status']=='pending' and prep_state['acknowledged_by_user_id'] is None and prep_state['acknowledged_at'] is None,'followup_close_preserves_pending_acknowledgement')
                page.screenshot(path=str(out/'preparation-carryover-close.png'))
                receipt['http_preparation_carryover_close_tested']=True
                save()

                check(prep_fixture['older_business_date']==prep_fixture['current_business_date']==prep_fixture['newer_business_date'],'new_preparation_orders_current_business_day')
                page.goto(base+'/waiter/')
                prep_root=page.locator('[data-preparation-workspace]')
                expect(prep_root).to_be_visible(timeout=60000)
                prep_cards=page.locator('#sc-preparation-active-panel [data-preparation-order]')
                expect(prep_cards).to_have_count(2,timeout=60000)
                displayed_order_ids=[int(card.get_attribute('data-preparation-order')) for card in prep_cards.all()]
                check(displayed_order_ids==[prep_fixture['newer_order_id'],prep_fixture['older_order_id']],'new_preparation_orders_render_newest_first_without_sorting')
                page.screenshot(path=str(out/'preparation-newest-first.png'))
                receipt['new_preparation_orders_sorted_newest_first_tested']=True
                save()

                # The actual report workspace receives 45 top items; verify 20-row
                # client pagination, including the short final page.
                def top_fixture(route):
                    if 'action=' in route.request.url:
                        route.continue_()
                        return
                    response=route.fetch()
                    payload=response.json()
                    if isinstance(payload.get('report'),dict):
                        payload['report']['top_items']=[
                            {'item_name':'R15 Top Item '+str(i).zfill(2),'quantity':i,'net_sales':i*1000,'item_id':i}
                            for i in range(1,46)
                        ]
                    route.fulfill(response=response,json=payload)
                page.route('**/reports/api.php*',top_fixture)
                page.goto(base+'/reports/?focus=top')
                top_rows=page.locator('[data-top] .sc-report-rank-row')
                expect(top_rows).to_have_count(20,timeout=60000)
                top_pager=page.locator('[data-top-pager]')
                expect(top_pager).to_be_visible()
                expect(top_pager).to_contain_text('۴۵ قلم')
                expect(top_pager).to_contain_text('۱ از ۳')
                top_pager.get_by_role('button',name='بعدی',exact=True).click()
                expect(top_rows).to_have_count(20)
                check(top_rows.first.locator('.sc-report-rank-row__rank').inner_text()=='۲۱','top_items_page_two_starts_at_21')
                expect(top_pager).to_contain_text('۲۱ تا ۴۰')
                top_pager.get_by_role('button',name='بعدی',exact=True).click()
                expect(top_rows).to_have_count(5)
                check(top_rows.first.locator('.sc-report-rank-row__rank').inner_text()=='۴۱','top_items_last_page_starts_at_41')
                expect(top_pager).to_contain_text('۴۱ تا ۴۵')
                top_pager.get_by_role('button',name='قبلی',exact=True).click()
                expect(top_rows).to_have_count(20)
                check(top_rows.first.locator('.sc-report-rank-row__rank').inner_text()=='۲۱','top_items_previous_page_restores_21')
                page.screenshot(path=str(out/'reports-top-pagination.png'))
                page.unroute('**/reports/api.php*')
                receipt['http_top_items_20_row_pagination_tested']=True
                save()

                # Execute the exact banner navigation block from the packaged guest.js
                # against a minimal RTL carousel fixture; no duplicated test implementation.
                guest_source=(web/'public/assets/scds/guest.js').read_text(encoding='utf-8')
                banner_start=guest_source.index("qa('[data-sg-banner-rail]')")
                banner_end=guest_source.index("  document.addEventListener('keydown'",banner_start)
                banner_block=guest_source[banner_start:banner_end]
                banner_html="""<main data-sg-app><section class="sg-marketing-strip" role="region">
                <div class="sg-marketing-strip__rail" data-sg-banner-rail tabindex="0" dir="rtl">
                  <a class="sg-marketing-strip__item" data-sg-banner-slide>اول</a>
                  <a class="sg-marketing-strip__item" data-sg-banner-slide>دوم</a>
                  <a class="sg-marketing-strip__item" data-sg-banner-slide>سوم</a>
                </div>
                <div data-sg-banner-controls>
                  <button type="button" data-sg-banner-prev disabled>قبلی</button>
                  <button type="button" data-sg-banner-index="0" aria-current="true">۱</button>
                  <button type="button" data-sg-banner-index="1">۲</button>
                  <button type="button" data-sg-banner-index="2">۳</button>
                  <button type="button" data-sg-banner-next>بعدی</button>
                </div>
                </section></main>
                <style>.sg-marketing-strip__rail{display:flex;direction:rtl;overflow:auto;width:300px}.sg-marketing-strip__item{display:block;flex:0 0 300px;height:40px}</style>"""
                page.goto(base+'/login.php')
                page.set_content(banner_html)
                page.add_script_tag(content="HTMLElement.prototype.scrollIntoView=function(){};\nconst qa=(selector,scope=document)=>Array.from(scope.querySelectorAll(selector));\n"+banner_block)
                rail=page.locator('[data-sg-banner-rail]')
                expect(rail).to_be_visible()
                section=page.locator('.sg-marketing-strip')
                check(section.get_attribute('data-active-banner-index')=='0','banner_initial_index')
                page.locator('[data-sg-banner-next]').click()
                expect(page.locator('[data-sg-banner-index="1"]')).to_have_attribute('aria-current','true')
                check(section.get_attribute('data-active-banner-index')=='1' and not page.locator('[data-sg-banner-prev]').is_disabled(),'banner_next_button')
                rail.focus()
                rail.press('ArrowRight')
                expect(page.locator('[data-sg-banner-index="0"]')).to_have_attribute('aria-current','true')
                check(section.get_attribute('data-active-banner-index')=='0','banner_rtl_arrow_right_moves_previous')
                rail.press('End')
                expect(page.locator('[data-sg-banner-index="2"]')).to_have_attribute('aria-current','true')
                check(section.get_attribute('data-active-banner-index')=='2' and page.locator('[data-sg-banner-next]').is_disabled(),'banner_end_key_and_last_button_state')
                page.locator('[data-sg-banner-index="1"]').click()
                expect(page.locator('[data-sg-banner-index="1"]')).to_have_attribute('aria-current','true')
                rail.press('Home')
                expect(page.locator('[data-sg-banner-index="0"]')).to_have_attribute('aria-current','true')
                page.screenshot(path=str(out/'guest-banner-manual-controls.png'))
                receipt['guest_banner_manual_rtl_keyboard_tested']=True
                save()
            if request['route'] in ('local-r15b-web-clean','local-r19-web-clean','local-r20-web-clean'):
                # New preview-only native coverage. Prior archive/preparation and report/rail
                # fixture checks remain scoped to R15; only setup and changed surfaces repeat.
                seed = r'''require $argv[1].'/Web/bootstrap.php';$c=require $argv[1].'/config.php';$core=sokna_local_bootstrap($c);$p=$core->database();$a=$p->query("SELECT id,role FROM users WHERE username='c81-clean-owner'")->fetch(PDO::FETCH_ASSOC);$s=$core->catalogAdmin();$m=(int)$s->saveMenu(['name'=>'R15B Preview Menu','status'=>'active'],$a)['id'];$cat=(int)$s->saveCategory(['name'=>'R15B Sizes','lifecycle_status'=>'active','guest_visible'=>true,'staff_visible'=>true,'menu_ids'=>[$m]],$a)['id'];$members=[];foreach([[100000,false],[235000,true],[290000,true]] as $i=>$pair){$id=(int)$s->saveItem(['category_id'=>$cat,'name'=>'R15B Size '.($i+1),'price'=>$pair[0],'available'=>$pair[1],'lifecycle_status'=>'active','guest_visible'=>true,'staff_visible'=>true,'menu_ids'=>[$m],'preparation_station'=>'kitchen','sellable_kind'=>'menu_item'],$a)['id'];$members[]=['item_id'=>$id,'label'=>'Size '.($i+1)];}$s->saveVariantFamily(['name'=>'R15B Family','category_id'=>$cat,'featured'=>true,'members'=>$members],$a);for($i=0;$i<6;$i++){$cid=(int)$s->saveCategory(['name'=>'R15B Category '.$i,'lifecycle_status'=>'active','guest_visible'=>true,'staff_visible'=>true,'menu_ids'=>[$m]],$a)['id'];$s->saveItem(['category_id'=>$cid,'name'=>'R15B Special '.$i,'price'=>18000,'available'=>true,'featured'=>true,'lifecycle_status'=>'active','guest_visible'=>true,'staff_visible'=>true,'menu_ids'=>[$m],'preparation_station'=>'kitchen','sellable_kind'=>'menu_item'],$a);}$core->marketing()->saveCampaign(['name'=>'R15B Campaign','headline'=>'R15B Real Campaign','status'=>'active','public_visible'=>true,'request_id'=>bin2hex(random_bytes(16))],$a);echo json_encode(['menu_id'=>$m]);'''
                fixture=json.loads(subprocess.check_output(['php','-r',seed,str(root)],timeout=60))
                page.goto(base+'/guest-content/')
                ready=page.locator('[data-guest-content]')
                expect(ready).to_have_attribute('data-content-ready','true',timeout=60000)
                api_reply=page.request.get(base+'/guest-content/api.php?action=preview_catalog')
                catalog=api_reply.json()['catalog']
                fixture_families=[x for x in catalog['variant_families'] if x['name']=='R15B Family']
                receipt['preview_fixture_counts']={'all_families':len(catalog['variant_families']),'matching_family':len(fixture_families),'featured':len(catalog['featured_order']),'campaigns':len(catalog['campaigns']),'matching_campaign':sum(x['headline']=='R15B Real Campaign' for x in catalog['campaigns'])}
                check(api_reply.ok and len(fixture_families)==1 and len(fixture_families[0]['members'])==3 and len(catalog['featured_order'])>=7 and receipt['preview_fixture_counts']['matching_campaign']==1,'actual_preview_api_uses_real_catalog_and_campaign')
                selector=page.locator('[data-theme-preview-menu]')
                selector.select_option(str(fixture['menu_id']))
                frame=page.frame_locator('[data-theme-preview]')
                family=frame.locator('.sg-catalog .sg-item').filter(has_text='R15B Family')
                expect(family).to_have_count(1,timeout=60000)
                expect(family.locator('.sg-item-meta>strong')).to_have_text('۲۳۵٬۰۰۰ تا ۲۹۰٬۰۰۰ تومان')
                check(family.locator('.sg-item-meta>strong').inner_text()=='۲۳۵٬۰۰۰ تا ۲۹۰٬۰۰۰ تومان','actual_preview_family_only_real_price_range')
                check(frame.locator('.sg-catalog .sg-item').filter(has_text='R15B Size 1').count()==0,'actual_preview_no_duplicate_size_card')
                expect(frame.locator('.sg-featured-card')).to_have_count(5,timeout=60000)
                check(frame.locator('.sg-featured-card').count()==5,'actual_preview_five_featured_cards')
                expect(frame.locator('.sg-marketing-strip__title').filter(has_text='R15B Real Campaign')).to_have_count(1)
                check(frame.locator('.sg-promo-card').count()==0 and 1<=frame.locator('.sg-marketing-strip__item').count()<=3,'actual_preview_compact_real_campaign_not_placeholder')
                page.screenshot(path=str(out/'guest-theme-preview.png'))
                receipt['http_guest_preview_tested']=True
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
