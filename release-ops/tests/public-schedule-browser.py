import json,os,pathlib,subprocess,time
from playwright.sync_api import sync_playwright,expect
r=pathlib.Path(os.environ['RUNNER_TEMP']);root=pathlib.Path(os.environ['SOKNA_SCHEDULE_PUBLIC_ROOT']);f=json.loads((r/'schedule-input.json').read_text());out=r/'schedule-proof';checks={};errors=[]
script=pathlib.Path(__file__).with_name('public-schedule-native.php').resolve()
server=subprocess.Popen(['php','-S','127.0.0.1:18881','-t',str(root),str(script)],stdout=(out/'server.log').open('w'),stderr=subprocess.STDOUT)
try:
    import urllib.request
    url='http://127.0.0.1:18881/menu?menu='+f['keys']['breakfast']
    for i in range(40):
        try: urllib.request.urlopen(url,timeout=2).close();break
        except Exception:time.sleep(.25)
    else: raise RuntimeError('fixture router did not start')
    with sync_playwright() as pw:
        browser=pw.chromium.launch(channel='chrome',headless=True)
        page=browser.new_page();page.on('pageerror',lambda e:errors.append(str(e)));page.goto(url,wait_until='domcontentloaded')
        card=lambda i:page.locator('[data-sg-item][data-item-id="'+str(i)+'"]')
        expect(card(f['ids']['breakfast'])).to_be_visible();checks['real_browser_breakfast_open']=True
        expect(card(f['ids']['shared'])).to_be_visible();checks['real_browser_shared_open']=True
        expect(page.locator('[data-sg-app]')).to_have_attribute('data-schedule-view-version',f['open']['guest_schedule_view_version']);checks['browser_initial_view_exact']=True
        # Native change without changing guest-operational cursor. No fake browser response.
        subprocess.run(['php',str(script),'close'],check=True)
        expect(page.locator('[data-sg-app]')).to_have_attribute('data-schedule-view-version',f['closed']['guest_schedule_view_version'],timeout=30000);checks['browser_watch_reload_without_read_model_cursor_change']=True
        expect(card(f['ids']['breakfast'])).to_have_count(0);checks['closed_breakfast_card_removed']=True
        # Navigate to the explicit cafe tab; shared and soldout remain visible.
        page.goto('http://127.0.0.1:18881/menu?menu='+f['keys']['cafe'],wait_until='domcontentloaded')
        expect(card(f['ids']['shared'])).to_be_visible();expect(card(f['ids']['sold'])).to_be_visible();checks['shared_and_soldout_visible_in_cafe']=True
        expect(page.locator('a[data-schedule-menu-key="'+f['keys']['breakfast']+'"]')).to_have_count(0);checks['closed_menu_hidden']=True
        assert not errors,errors;checks['no_browser_script_error']=True
        browser.close()
finally:
    server.terminate();server.wait(timeout=10)
    (out/'browser.json').write_text(json.dumps({'scope':'REAL_CHROME_HTTP_FIXTURE_ROUTER_PRODUCT_SERVICES_NOT_FIELD','checks':checks,'page_errors':errors,'production_authorized':False},indent=2))
print('PASS',len(checks),'browser controls')
