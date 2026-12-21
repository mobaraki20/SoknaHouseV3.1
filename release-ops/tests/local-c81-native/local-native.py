import os,sys,pathlib,subprocess,json,time,zipfile,hashlib,urllib.request
from playwright.sync_api import sync_playwright,expect
from ledger_checks import full_cash_checks, replay_checks
P=pathlib.Path;H=lambda b:hashlib.sha256(b).hexdigest();r=P(os.environ['RUNNER_TEMP']);here=P(__file__).parent
assert os.getenv('GITHUB_ACTIONS')=='true' and os.getenv('RUNNER_ENVIRONMENT')=='github-hosted' and os.getenv('SOKNA_QA_DISPOSABLE')=='YES'
out=r/'c79-local-receipt';out.mkdir(exist_ok=True);receipt={'status':'FAIL','checks':{},'production_authorized':False,'installer_created':False,'scope':'C82-R1 adapted source-only input; registered exact C81 software code, actual unpaired browser and DB; API settlement; private Clean/field/Windows NOT tested'}
def save(): (out/'receipt.json').write_text(json.dumps(receipt,indent=2))
def ck(v,n):
 receipt['checks'][n]=bool(v);save();assert v,n
root=r/'c79-local';web=root/'Web';web.mkdir(parents=True)
# Distinct software-only source QA route. No private Clean archive or release identity is used.
# The original C82-R1 exact 232B+overlay path remains immutable in the private Library.
assert os.getenv('SOKNA_QA_C81_SOURCE_ONLY')=='YES'
archive=r/'c81-source'/'SOKNA-LOCAL-SCM-OPS-C81-SOFTWARE-ONLY.zip'
ck(archive.is_file(),'software_only_input_present')
ck(H(archive.read_bytes())=='0eccbf16fb64a2d98ab54b5aa44e7e2835117f72bafc642d1d809aba43ba1789','software_only_export_sha256')
manifest=json.loads((here/'manifest.json').read_text())
with zipfile.ZipFile(archive) as z:
 names=z.namelist();ck(len(names)==len(set(names))==637,'software_only_file_count')
 ck(all(not pathlib.PurePosixPath(n).is_absolute() and '..' not in pathlib.PurePosixPath(n).parts and '\\' not in n for n in names),'source_paths_safe')
 ck(not any(n in names for n in ('resources/H297_MENU_PRODUCT_MODEL_V2.json','resources/build-provenance.json','resources/release-identity-v1.json','config.php','install.lock')),'private_and_generated_paths_absent')
 tree=H(''.join(n+':'+H(z.read(n))+'\n' for n in sorted(names)).encode())
 ck(tree=='fcbab5b37af0651d7b39d9ac388e0e6d3f57e5b5ef5185ca3bf6624d3bf4d5fd','software_only_source_tree_sha256')
 ck(sum(n.startswith('database/migrations/') and n.endswith('.sql') for n in names)==100,'source_migrations_100')
 ck(all(H(z.read(n))==v['after'] for n,v in manifest['cumulative_changes'].items()),'C81_cumulative_product_code_exact')
 z.extractall(web)
receipt['source_scope']='REGISTERED_C81_SOFTWARE_ONLY_637_FILES; exact private 232B Clean and final installer NOT TESTED';save()
def php(*a):
 p=subprocess.run(['php',str(here/'local-native.php'),str(root),*map(str,a)],capture_output=True,timeout=240)
 if p.returncode: print(p.stderr.decode()[-3500:],flush=True);raise RuntimeError('PHP_FAILED')
 return json.loads(p.stdout)
f=php('install');ck(f['migrations']==100 and not f['public_paired'],'actual_install_unpaired')
tid=int(f['tables'][0]['id']);base='http://127.0.0.1:18087';proc=None
try:
 with (r/'c79-local-http.log').open('wb') as log:
  proc=subprocess.Popen(['php','-S','127.0.0.1:18087','-t',str(web/'public')],stdout=log,stderr=log,cwd=web)
  for _ in range(60):
   try:
    if urllib.request.urlopen(base+'/login.php',timeout=2).status==200:break
   except OSError:pass
   time.sleep(.25)
  else:raise RuntimeError('HTTP_NOT_READY')
  with sync_playwright() as pw:
   browser=pw.chromium.launch(channel='chrome',headless=True);ctx=browser.new_context(service_workers='block',locale='fa-IR',viewport={'width':1366,'height':920});page=ctx.new_page();page.set_default_timeout(12000)
   page.goto(base+'/login.php');page.locator('input[name=password]').fill('C79-disposable-owner-password');page.locator('[data-login-form] button[type=submit]').click();page.wait_for_url(lambda u:'/login.php' not in u);page.goto(base+'/operator/');expect(page.locator(f'[data-table-id="{tid}"]')).to_be_visible()
   captured=[];flags={'drop':False,'block_readback':False};item_id=int(f['item']['id'])
   def route(rt):
    req=rt.request
    if req.method=='POST':
     d=req.post_data_json
     if d.get('action')=='draft_finalize_intent':
      response=rt.fetch();body=response.json();captured.append((d,body));assert response.ok and body['receipt']['state']=='committed',str(body)[:500]
      if flags['drop']:flags['drop']=False;rt.abort('failed');return
      rt.fulfill(response=response);return
    rt.continue_()
   def account_route(rt):
    if flags['block_readback'] and 'action=account' in rt.request.url:rt.abort('failed');return
    rt.continue_()
   ctx.route('**/staff/api.php**',route);ctx.route('**/finance/api.php**',account_route);ctx.route('**/operator/api.php**',account_route)
   def place(qty=1):
    page.evaluate('(id)=>window.SoknaSharedHall.openOrder(id,"account")',tid)
    expect(page.locator('[data-order-search]')).to_be_visible()
    if not page.locator(f'[data-order-add="{item_id}"]').is_visible():page.locator('[data-order-search]').fill(f['item']['name'])
    for _ in range(qty):page.locator(f'[data-order-add="{item_id}"]').click()
    page.locator('[data-order-finalize]').first.click()
   def verified(n):
    page.wait_for_function('(id)=>SoknaStaffRuntime.adapter("hall").orderTransport.pendingFinalizationForTable(id)===null && !document.querySelector("[data-hall-view]").hidden',arg=tid,timeout=20000)
    expect(page.locator('[data-account-settle]')).to_be_enabled(timeout=20000)
    db=php('read',tid);ck(len(db['orders'])==n and len(db['receipts'])==n and all(x['state']=='committed' for x in db['receipts']),f'real_db_{n}_orders_receipts')
    expect(page.locator('[data-order-round]')).to_have_count(n)
    ck(sum(int(x['line_total']) for x in db['items'])==sum(int(x['total_amount']) for x in db['orders']),f'db_totals_{n}')
    card=page.locator(f'[data-table-id="{tid}"] .sc-hall-table-amount strong').inner_text().translate(str.maketrans('۰۱۲۳۴۵۶۷۸۹','0123456789')).replace('٬','').replace('،','').replace(',','').strip()
    ck(int(card)==int(db['account']['remaining_total']),f'dom_card_db_account_{n}')
    return db
   # Native identity case: two authenticated browser pages sharing the session.
   page2=ctx.new_page();page2.goto(base+'/operator/');expect(page2.locator(f'[data-table-id="{tid}"]')).to_be_visible()
   def staff_post(p,body):
    return p.request.post(base+'/staff/api.php',data={**body,'csrf_token':p.locator('[data-operator-workspace]').get_attribute('data-csrf')})
   payload={'action':'draft_save','table_id':tid,'expected_session_id':0,'expected_version':0,'expected_draft_id':0,'items':[{'id':item_id,'quantity':1,'expected_price':int(f['item']['price'])}]}
   response=staff_post(page,payload);assert response.ok,response.text();first=response.json()['draft']
   cancel={'action':'draft_cancel','table_id':tid,'expected_version':int(first['version']),'expected_draft_id':int(first['id'])}
   assert staff_post(page2,cancel).ok
   response=staff_post(page2,payload);assert response.ok,response.text();second=response.json()['draft']
   ck(first['id']!=second['id'] and first['version']==second['version'],'replacement_same_version_distinct_identity')
   ck(staff_post(page,cancel).status==409,'stale_cancel_rejected_native')
   ck(staff_post(page,{**payload,'expected_draft_id':int(first['id']),'expected_version':int(first['version'])}).status==409,'stale_save_rejected_native')
   rd=page2.request.get(base+'/staff/api.php',params={'action':'draft','table_id':tid}).json()['draft'];ck(rd['id']==second['id'] and rd['version']==second['version'],'replacement_preserved_native')
   assert staff_post(page2,{**cancel,'expected_draft_id':int(second['id']),'expected_version':int(second['version'])}).ok
   ck(php('read',tid)['orders']==[],'draft_identity_no_order_writes');page2.close();page.reload()
   place(2);db1=verified(1);ck(sum(int(x['quantity']) for x in db1['items'])==2,'first_order_quantity');page.screenshot(path=str(out/'first-order.png'))
   # The actual server commits and replies. Only that successful response is discarded.
   flags['drop']=True;flags['block_readback']=True;place();page.wait_for_function('(id)=>SoknaStaffRuntime.adapter("hall").orderTransport.pendingFinalizationForTable(id)!==null',arg=tid)
   for _ in range(60):
    if len(captured)>=2 and not flags['drop']:break
    page.wait_for_timeout(100)
   db2=php('read',tid);ck(len(db2['orders'])==2 and len(db2['receipts'])==2,'actual_commit_before_ack_loss');receipt['observed_intents_before_reload']=[d['intent_id'] for d,b in captured];save();ck(len(captured)==2,'single_post_before_reload')
   page.reload();page.evaluate('(id)=>SoknaSharedHall.refresh()',tid);flags['block_readback']=False;page.evaluate('(id)=>SoknaSharedHall.refresh()',tid);page.wait_for_timeout(500)
   # Selecting the original table recovers the actual durable receipt after reload.
   if page.evaluate('(id)=>SoknaStaffRuntime.adapter("hall").orderTransport.pendingFinalizationForTable(id)!==null',tid):page.locator(f'[data-table-id="{tid}"]').click();page.evaluate('SoknaSharedHall.refresh()')
   db2=verified(2);ck(len(captured)==2,'ack_recovery_no_second_post')
   d,b=captured[-1];response=ctx.request.post(base+'/staff/api.php',data=d);ck(response.ok and response.json()['receipt']==b['receipt'],'same_intent_replay_identical_receipt');db3=php('read',tid);ck(db3['orders']==db2['orders'] and db3['items']==db2['items'],'replay_no_duplicate_or_ledger_change')
   old=db1['account'];csrf=page.locator('[data-operator-workspace]').get_attribute('data-csrf');response=ctx.request.post(base+'/finance/api.php',data={'action':'review','mode':'full','session_id':int(old['session']['id']),'expected_session_id':int(old['session']['id']),'expected_remaining_total':int(old['remaining_total']),'expected_signature':old['signature'],'csrf_token':csrf});ck(response.status==409,'stale_financial_review_refused');ck(php('read',tid)['settlement_count']==0,'no_settlement_written');page.screenshot(path=str(out/'recovered-account.png'))
   current=db2['account'];sid=int(current['session']['id']);total=int(current['remaining_total']);assert total>0
   settlement={'action':'settle','mode':'full','destination':'direct','session_id':sid,'expected_session_id':sid,'expected_remaining_total':total,'expected_signature':current['signature'],'request_id':'c81-fixture-settlement-0001','tenders':[{'type':'cash','amount':total}],'print_receipt':False,'csrf_token':csrf}
   response=ctx.request.post(base+'/finance/api.php',data=settlement);ck(response.ok,'actual_full_settlement');paid=response.json()['result'];after=php('read',tid)
   for label,value in full_cash_checks(db3,after,paid,settlement).items():ck(value,label)
   response=ctx.request.post(base+'/finance/api.php',data=settlement);ck(response.ok,'settlement_replay_http');replayed=response.json()['result'];after_replay=php('read',tid)
   for label,value in replay_checks(after,after_replay,paid,replayed).items():ck(value,label)
   # A new request identifier must not charge the already closed account again.
   response=ctx.request.post(base+'/finance/api.php',data={**settlement,'request_id':'c81-fixture-settlement-0002'});ck(response.status==409,'closed_account_new_request_refused');ck(php('read',tid)==after_replay,'closed_account_no_mutation');browser.close()
 receipt['status']='PASS_ACTUAL_C81_SOFTWARE_ONLY_BROWSER_DB_SCOPE';save()
finally:
 if proc:proc.terminate();proc.wait(timeout=10)
