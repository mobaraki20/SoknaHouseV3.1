"""Standalone order UI, real state transition after commit before ACK/readback.
Loopback-only disposable fixture; no LAN, actor contention, or field claim.
"""
import hashlib,json,os,pathlib,subprocess,time,urllib.request,zipfile
from playwright.sync_api import sync_playwright,expect
P=pathlib.Path;H=lambda b:hashlib.sha256(b).hexdigest();r=P(os.environ['RUNNER_TEMP']).resolve();here=P(__file__).parent
assert os.getenv('GITHUB_ACTIONS')=='true' and os.getenv('RUNNER_ENVIRONMENT')=='github-hosted' and os.getenv('SOKNA_QA_DISPOSABLE')=='YES' and os.getenv('SOKNA_QA_C81_SOURCE_ONLY')=='YES'
out=r/'c79-local-receipt';out.mkdir(exist_ok=True)
receipt={'status':'FAIL','scope':'C81 standalone browser loopback; server move or cancellation+close before ACK; fail-closed readback, not automatic terminal reconciliation, LAN or field','checks':{},'production_authorized':False}
def save(): (out/'terminal-readback.json').write_text(json.dumps(receipt,indent=2))
def ck(v,n):
 receipt['checks'][n]=bool(v);save();assert v,n
archive=r/'c81-source/SOKNA-LOCAL-SCM-OPS-C81-SOFTWARE-ONLY.zip'
ck(H(archive.read_bytes())=='0eccbf16fb64a2d98ab54b5aa44e7e2835117f72bafc642d1d809aba43ba1789','exact_C81_export')
root=r/'c79-local';web=root/'Web';web.mkdir(parents=True)
with zipfile.ZipFile(archive) as z:
 names=z.namelist();ck(len(names)==len(set(names))==637 and z.testzip() is None and all(not pathlib.PurePosixPath(n).is_absolute() and '..' not in pathlib.PurePosixPath(n).parts and chr(92) not in n for n in names),'safe_637_file_software_only_input')
 z.extractall(web)
def php(*args):
 p=subprocess.run(['php',str(here/'local-native.php'),str(root),*map(str,args)],capture_output=True,timeout=240)
 if p.returncode: print(p.stderr.decode()[-3000:]);raise RuntimeError('PHP_FIXTURE_FAILED')
 return json.loads(p.stdout)
f=php('install');ck(f['migrations']==100 and not f['public_paired'],'actual_disposable_setup');a,b=[int(t['id']) for t in f['tables'][:2]];item=int(f['item']['id']);base='http://127.0.0.1:18087';proc=None
try:
 with (r/'terminal-readback-http.log').open('wb') as log:
  proc=subprocess.Popen(['php','-S','127.0.0.1:18087','-t',str(web/'public')],cwd=web,stdout=log,stderr=log)
  for _ in range(60):
   try:
    if urllib.request.urlopen(base+'/login.php',timeout=2).status==200:break
   except OSError:pass
   time.sleep(.25)
  else:raise RuntimeError('HTTP_NOT_READY')
  with sync_playwright() as pw:
   browser=pw.chromium.launch(channel='chrome',headless=True)
   def scenario(kind,mobile):
    ctx=browser.new_context(service_workers='block',locale='fa-IR',viewport={'width':390,'height':844} if mobile else {'width':1366,'height':920},is_mobile=mobile,has_touch=mobile)
    page=ctx.new_page();page.set_default_timeout(20000);page.goto(base+'/login.php');page.locator('input[name=password]').fill('C79-disposable-owner-password');page.locator('[data-login-form] button[type=submit]').click();page.wait_for_url(lambda u:'/login.php' not in u)
    page.goto(base+f'/staff/?table_id={a}&item={item}');expect(page.locator('[data-staff-order-route]')).to_be_visible();expect(page.locator('[data-order-search]')).to_be_visible()
    page.wait_for_function('Boolean(window.SoknaStaffRuntime?.adapter("hall")?.orderTransport?.localIntentV1)')
    expect(page.locator(f'[data-order-add="{item}"]')).to_be_visible();csrf=page.locator('[data-staff-order-route]').get_attribute('data-csrf');sent=[];result=[];readbacks=[]
    page.on('response',lambda resp:readbacks.append(resp.url) if 'operator/api.php?action=account' in resp.url and resp.ok else None)
    def op(data):
     rr=ctx.request.post(base+'/operator/api.php',data={**data,'csrf_token':csrf});assert rr.ok,rr.text()[:250];return rr.json()
    def intercept(rt):
     req=rt.request
     if req.method=='POST' and req.post_data_json.get('action')=='draft_finalize_intent':
      sent.append(req.post_data_json['intent_id']);reply=rt.fetch();body=reply.json();assert reply.ok and body['receipt']['state']=='committed';res=body['receipt']['result'];result.append(res)
      # Real canonical server actions, after actual commit but before the original ACK reaches the UI.
      if kind=='moved':
       moved=op({'action':'table_move','table_id':a,'target_table_id':b,'expected_session_id':res['session_id'],'request_id':'qa-terminal-move-01'});assert moved['success'] and int(moved['new_session_id'])!=int(res['session_id'])
      else:
       cancelled=op({'action':'order_cancel','order_id':res['order_id'],'request_id':'qa-terminal-cancel-01','reason':'Synthetic readback QA'});assert cancelled['status']=='cancelled'
       closed=op({'action':'table_close_empty','table_id':a,'expected_session_id':res['session_id'],'request_id':'qa-terminal-close-01'});assert closed['closed']
      rt.fulfill(response=reply);return
     rt.continue_()
    ctx.route('**/staff/api.php**',intercept)
    page.locator(f'[data-order-add="{item}"]').click()
    if mobile:page.locator('.sc-order-mobile-switch [data-order-mobile-pane="cart"]').click()
    finalize=page.locator('[data-order-finalize]:visible').first;expect(finalize).to_be_enabled();finalize.click();page.wait_for_url(lambda u:'/operator/' in u,timeout=30000)
    expect(page.locator(f'[data-order-readback="{a}"]')).to_be_visible(timeout=30000)
    expect(page.locator('[data-hall-view]')).to_be_visible();page.wait_for_function('id=>SoknaStaffRuntime.adapter("hall").orderTransport.pendingFinalizationForTable(id)?.phase==="committed"',arg=a)
    # Wait for a real successful account read and the visible pending-state panel, not just navigation.
    expect(page.locator('.sc-hall-account__empty')).to_contain_text('تسویه تا تأیید حساب مجاز نیست',timeout=30000)
    ck(bool(readbacks),kind+'_real_account_readback_received')
    pending=page.evaluate('id=>SoknaStaffRuntime.adapter("hall").orderTransport.pendingFinalizationForTable(id)',a)
    ck(len(sent)==len(result)==1 and pending['intent_id']==sent[0] and pending['result']['order_id']==result[0]['order_id'],kind+'_one_actual_commit_original_receipt_retained')
    ck(page.locator('[data-account-settle]:enabled').count()==0,kind+'_settlement_not_enabled_from_old_receipt')
    dbA=php('read',a);dbB=php('read',b);oid=int(result[0]['order_id']);rows=dbA['orders']+dbB['orders'];matching=[x for x in rows if int(x['id'])==oid]
    ck(len(matching)==1 and dbA['settlement_count']==0,kind+'_single_real_order_no_financial_mutation')
    if kind=='moved':ck(int(matching[0]['session_id'])!=int(result[0]['session_id']) and any(int(x['id'])==oid for x in dbB['orders']),kind+'_actual_destination_session_preserved')
    else:ck(matching[0]['status']=='cancelled' and dbA['session']['status']=='closed' and dbA['account_state']=='closed_session_409',kind+'_actual_cancelled_order_and_closed_session')
    page.reload();expect(page.locator('.sc-hall-account__empty')).to_contain_text('تسویه تا تأیید حساب مجاز نیست',timeout=30000)
    after=page.evaluate('id=>SoknaStaffRuntime.adapter("hall").orderTransport.pendingFinalizationForTable(id)',a)
    ck(after==pending and len(sent)==1 and page.locator('[data-account-settle]:enabled').count()==0,kind+'_reload_does_not_resubmit_or_reopen_old_account')
    ck(php('read',a)==dbA and php('read',b)==dbB,kind+'_reload_preserves_real_ledger')
    page.screenshot(path=str(out/(kind+'-pending.png')));ctx.close()
   scenario('moved',False)
   scenario('cancelled_closed',True)
   browser.close()
 receipt['status']='PASS_EXACT_C81_TERMINAL_READBACK_FAIL_CLOSED_SCOPE';receipt['automatic_terminal_reconciliation']='NOT_PROVEN';save()
finally:
 if proc:proc.terminate();proc.wait(timeout=10)
