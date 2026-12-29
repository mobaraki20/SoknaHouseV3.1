"""Disposable Chromium regression: actual templates and assets, synthetic transport.
Does not constitute real deployment or Public-to-Local transport acceptance."""
import json
import subprocess
import threading
import tempfile
from pathlib import Path
from http.server import ThreadingHTTPServer, SimpleHTTPRequestHandler
from playwright.sync_api import sync_playwright, expect

ROOT=Path.cwd()
EVIDENCE=ROOT/'hall-browser-evidence'
EVIDENCE.mkdir(exist_ok=True)
FIXTURE=r"""
(() => {
 const date=new Date(Date.now()-60000).toISOString();
 const table=(id,kind,session,count=0)=>({id,table_number:id,table_name:'میز '+id,name:'میز '+id,occupancy_kind:kind,session_id:session,pending_order_count:count,pending_order_total:count*200000,started_at:date,account_total:kind==='working'?100000:0});
 const tables=[table(1,'pending_guest',101,1),table(2,'working',102,1),table(3,'free',0),table(4,'pending_guest',104,1)];
 const item=(id,qty)=>({order_item_id:id,item_id:99,name:'قهوه آزمایشی',quantity:qty,ordered_quantity:qty,unit_price:100000,total_amount:qty*100000,line_total:qty*100000,fulfillment_mode:'dine_in',bundle_choice_item_id:0});
 const order=(id,tableId)=>({id,table_id:tableId,order_number:id,order_source:'guest',status:'pending_approval',edit_signature:'a'.repeat(32),created_at:date,total_amount:200000,item_count:1,quantity_count:2,items:[item(id+1000,2)]});
 const pending=[order(11,1),order(12,2),order(14,4)];
 const confirmed={order_id:21,order_number:21,round_index:1,status:'accounted',order_source:'staff',created_at:date,items:[item(1021,1)]};
 window.fixture={tables,pending,confirmedByTable:{2:[confirmed]},ready:true,stale:false,mutations:[]};
 const f=window.fixture;
 const snapshot=()=>({success:true,final_amount_rial:false,default_tender:'cash',tables:f.tables,attention_orders:f.pending.filter(o=>o.table_id!==4),waiter_calls:[],item_totals:[],remote_stale:f.stale,pending_guest_edit_contract:1});
 window.SoknaHallTransport={
   canMutate:()=>true,isStale:()=>f.stale,canEditPendingGuest:()=>f.ready&&!f.stale,
   request:async url=>{
      const u=new URL(url,location.href), action=u.searchParams.get('action'), id=Number(u.searchParams.get('table_id'));
      if(action==='snapshot')return structuredClone(snapshot());
      if(action==='account'&&id){
         const t=f.tables.find(t=>t.id===id);
         return structuredClone({success:true,table:t,order_rounds:f.confirmedByTable[id]||[],lines:(f.confirmedByTable[id]||[]).flatMap(o=>o.items),pending_orders:f.pending.filter(o=>o.table_id===id),price_changes:[],remote_stale:f.stale});
      }
      throw Error('unexpected fixture read '+url);
   },
   mutate:async payload=>{
      f.mutations.push(structuredClone(payload));
      const o=f.pending.find(o=>o.id===payload.order_id);
      if(!o)throw Error('fixture order missing');
      const t=f.tables.find(t=>t.id===o.table_id);
      if(payload.action==='pending_order_edit'){
        if(payload.expected_signature!==o.edit_signature)throw Error('fixture signature mismatch');
        o.items=payload.items.map((row,i)=>({...o.items[i],quantity:row.quantity,ordered_quantity:row.quantity,fulfillment_mode:row.fulfillment_mode,total_amount:row.quantity*100000,line_total:row.quantity*100000,note:row.note}));
        o.edit_signature='b'.repeat(32);
        o.total_amount=o.items.reduce((n,x)=>n+x.line_total,0);
        o.quantity_count=o.items.reduce((n,x)=>n+x.quantity,0);t.pending_order_total=o.total_amount;
      }else if(payload.action==='order_status'){
        if(payload.status==='accounted'){
          const row={...o,order_id:o.id,status:'accounted'};
          f.confirmedByTable[o.table_id]=[...(f.confirmedByTable[o.table_id]||[]),row];
          t.occupancy_kind='working';t.account_total=(t.account_total||0)+o.total_amount;
        }else if(payload.status==='cancelled'){t.occupancy_kind='free';t.session_id=0;}
        else throw Error('fixture status');
        t.pending_order_count=0;t.pending_order_total=0;f.pending.splice(f.pending.indexOf(o),1);
      }else throw Error('unexpected fixture mutation '+payload.action);
      return {success:true,ok:true};
   },
   onConnectionChange:()=>{}
 };
 window.SoknaUI={toast:()=>{},confirm:async()=>true,busy:async(el,fn)=>fn(),showDialog:(d)=>{if(!d.open)d.showModal();return true;}};
})();
"""
def render(root,mode):
    template=root/'resources/shared-staff-ui/hall-workspace.php'
    config={'mode':mode,'can_order':True,'can_cashier':False,'auto_load':True,'api':'/operator/api.php'}
    return subprocess.check_output(['php','-r','$hallConfig=json_decode($argv[2],true);require $argv[1];',str(template),json.dumps(config)],text=True)

def exercise(browser,origin,root,mode,width,height):
    page=browser.new_page(viewport={'width':width,'height':height})
    errors=[]
    page.on('pageerror',lambda err:errors.append(str(err)))
    assets=root/('public/assets' if mode=='local' else 'assets')
    def asset_route(route):
        from urllib.parse import urlparse,unquote
        relative=unquote(urlparse(route.request.url).path).lstrip('/')
        if relative.startswith('assets/'):
            asset=(assets/relative[7:]).resolve()
            if asset.is_relative_to(assets.resolve()) and asset.is_file():
                return route.fulfill(path=str(asset))
        return route.abort()
    page.route('**/assets/**',asset_route)
    page.goto(origin)
    page.set_content('<!doctype html><html lang="fa" dir="rtl"><head><meta name="viewport" content="width=device-width,initial-scale=1"></head><body data-page="operator" data-staff-ui-mode="'+mode+'">'+render(root,mode)+'</body></html>')
    scds=root/'assets/scds'
    for css in (scds/'tokens.css',scds/'components.css',assets/'product-ui.css'):
        page.add_style_tag(path=str(css))
    if mode=='public' and width<=767:
        page.add_style_tag(path=str(scds/'remote-staff.css'))
    page.add_script_tag(path=str(assets/'locale.js'))
    page.add_script_tag(path=str(assets/'order-line-ui.js'))
    page.add_script_tag(content=FIXTURE)
    page.add_script_tag(path=str(assets/'staff-app/hall-workspace.js'))
    tag=f'{mode}-{width}'
    try:
        pending=page.locator('[data-pending-tables] [data-table-id]')
        opened=page.locator('[data-open-tables] [data-table-id]')
        expect(pending).to_have_count(2,timeout=8000)
        expect(opened).to_have_count(1)
        expect(opened.first).to_have_attribute('data-table-id','2')
        expect(page.locator('[data-free-tables] [data-table-id]')).to_have_count(1)
        expect(page.locator('[data-attention-section]')).to_be_hidden()
        page.screenshot(path=str(EVIDENCE/(tag+'-hall.png')))
        pending.first.click()
        expect(page.locator('[data-order-view]')).to_be_hidden()
        expect(page.locator('[data-pending-review-id="11"]')).to_be_visible(timeout=5000)
        expect(page.locator('[data-pending-review-id="11"] [data-account-line-edit]')).to_have_count(1)
        expect(page.locator('[data-pending-approve="11"]')).to_be_enabled()
        expect(page.locator('[data-account-order]')).to_be_disabled()
        if width<=767:
            expect(page.locator('[data-operator-workspace]')).to_have_class(__import__('re').compile('is-mobile-account-open'))
        footer=page.locator('[data-pending-approval]')
        expect(footer).to_be_visible()
        assert page.evaluate("""() => {const a=document.querySelector('[data-pending-review-id="11"]'),b=document.querySelector('[data-pending-approval]');return !!(a.compareDocumentPosition(b)&Node.DOCUMENT_POSITION_FOLLOWING);}""")
        assert page.evaluate("document.documentElement.scrollWidth <= innerWidth+2"),'page overflows horizontally'
        page.screenshot(path=str(EVIDENCE/(tag+'-review.png')))
        page.locator('[data-pending-review-id="11"] [data-account-line-edit]').click()
        expect(page.locator('[data-account-item-edit-dialog]')).to_be_visible()
        page.screenshot(path=str(EVIDENCE/(tag+'-edit.png')))
        page.locator('[data-modal-item-delta="-1"]').click()
        expect(page.locator('[data-account-item-edit-save]')).to_be_enabled()
        page.locator('[data-account-item-edit-save]').click()
        page.wait_for_function("fixture.mutations.length===1 && fixture.pending[0].edit_signature==='b'.repeat(32)")
        expect(page.locator('[data-account-item-edit-dialog]')).to_be_hidden()
        page.wait_for_function("!document.querySelector('[data-account-pane]').hasAttribute('aria-busy')")
        saved=page.evaluate("fixture.mutations[0]")
        assert saved['action']=='pending_order_edit' and saved['order_id']==11 and saved['expected_signature']=='a'*32 and saved['items'][0]['quantity']==1,saved
        expect(page.locator('[data-pending-review-id="11"]')).to_be_visible()
        if mode=='public':
            page.evaluate("fixture.ready=false; fixture.stale=true")
            page.evaluate("SoknaSharedHall.refresh()")
            expect(page.locator('[data-pending-review-id="11"] [data-account-line-edit]')).to_have_count(0,timeout=5000)
            expect(page.locator('[data-pending-approve="11"]')).to_be_disabled()
            assert page.evaluate("fixture.mutations.length")==1
            page.evaluate("fixture.ready=true; fixture.stale=false")
            page.evaluate("SoknaSharedHall.refresh()")
        expect(page.locator('[data-pending-approve="11"]')).to_be_enabled()
        page.locator('[data-pending-approve="11"]').click()
        page.wait_for_function("fixture.mutations.length===2 && !fixture.pending.some(o=>o.id===11)")
        expect(page.locator('[data-pending-review-id="11"]')).to_have_count(0,timeout=5000)
        expect(page.locator('[data-open-tables] [data-table-id="1"]')).to_have_count(1)
        assert page.evaluate("fixture.mutations[1].action==='order_status' && fixture.mutations[1].status==='accounted'")
        expect(page.locator('[data-order-view]')).to_be_hidden()
        assert not errors,errors
        print('PASS',tag,flush=True)
    finally:
        page.screenshot(path=str(EVIDENCE/(tag+'-final.png')))
        page.close()

with tempfile.TemporaryDirectory() as tmp:
    Path(tmp,'index.html').write_text('<html></html>')
    from functools import partial
    server=ThreadingHTTPServer(('127.0.0.1',0),partial(SimpleHTTPRequestHandler,directory=tmp))
    threading.Thread(target=server.serve_forever,daemon=True).start()
    try:
        with sync_playwright() as pw:
            browser=pw.chromium.launch()
            for mode,root in [('local',ROOT/'apps/local'),('public',ROOT/'public-under-test/apps/public')]:
                for width,height in [(1440,900),(390,844)]:
                    exercise(browser,'http://127.0.0.1:'+str(server.server_port),root,mode,width,height)
            browser.close()
    finally:
        server.shutdown()
