(()=>{'use strict';
const L=window.SoknaLocale||{integer:v=>new Intl.NumberFormat('fa-IR').format(Number(v||0)),money:v=>`${new Intl.NumberFormat('fa-IR').format(Number(v||0))} تومان`,humanDigits:v=>String(v??'').replace(/\d/g,d=>'۰۱۲۳۴۵۶۷۸۹'[Number(d)])};
const money=v=>L.money(v);
const human=v=>L.humanDigits?L.humanDigits(v):String(v??'').replace(/\d/g,d=>'۰۱۲۳۴۵۶۷۸۹'[Number(d)]);
const bareMoney=v=>L.moneyNumber?L.moneyNumber(Number(v||0)):(L.integer?L.integer(Number(v||0)):new Intl.NumberFormat('fa-IR').format(Number(v||0)));
const orderIcon=name=>`<svg class="sc-ui-icon" aria-hidden="true"><use href="${assetPath('/assets/ui-sprite.svg')}#icon-${name}"></use></svg>`;
const esc=v=>String(v??'').replace(/[&<>"']/g,c=>({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
const normalize=v=>String(v||'').toLocaleLowerCase('fa').replace(/[يى]/g,'ی').replace(/ك/g,'ک').replace(/[أإ]/g,'ا').replace(/ة/g,'ه').replace(/\u200c/g,' ').replace(/[\s\-_/]+/g,' ').trim();
const assetPath=v=>(window.SoknaAssets?.path?window.SoknaAssets.path(v):(window.SoknaURL?.path?window.SoknaURL.path(v):v));
const searchIcon=()=>`<svg class="sc-ui-icon" aria-hidden="true"><use href="${assetPath('/assets/ui-sprite.svg')}#icon-search"></use></svg>`;
const Picker=window.SoknaSellablePicker,LineUI=window.SoknaOrderLineUI;if(!Picker)throw new Error('Shared sellable picker is unavailable.');if(!LineUI)throw new Error('Shared order line UI is unavailable.');
function mount(host,options={}){
 if(!host)throw new Error('Order workspace host is required.');
 const api=options.api||((window.SoknaURL?.path&&window.SoknaURL.path('/staff/api.php'))||'/staff/api.php'),csrf=options.csrf||'',transport=options.transport&&typeof options.transport==='object'?options.transport:null,onExit=typeof options.onExit==='function'?options.onExit:()=>{},onTransferDraft=typeof options.onTransferDraft==='function'?options.onTransferDraft:null,onFinalized=typeof options.onFinalized==='function'?options.onFinalized:()=>{};
 let initialItemId=Number.isSafeInteger(Number(options.itemId))&&Number(options.itemId)>0?Number(options.itemId):0;
 let workspace={tables:[],catalog:[],catalog_groups:[]},draft=null,cart=new Map(),tableId=Number(options.tableId||0),groupId=0,category='all',query='',selectedItem='',busy=false,dirty=false,orderNote='',orderNoteOpen=false,conflict=null,draftSaved=false,draftSavedTimer=0,entryContext={kind:String(options.entryKind||'global'),returnLabel:String(options.returnLabel||'بازگشت به سالن')},serviceEditorItemId=0,noteEditorKey='',noteDraft='',mobilePane='menu';
 // A per-unit selection ledger preserves true LIFO when identical rows merge.
 // It never goes into the server order payload; only the device draft may retain it.
 const mobileDraftDecrease=true;
 let selectionHistory=[];
 function reconcileSelectionHistory(){
   if(!mobileDraftDecrease)return;
   const remaining=new Map([...cart].map(([key,row])=>[key,Math.max(0,Math.min(50,Math.trunc(Number(row.quantity)||0)))]));
   selectionHistory=selectionHistory.filter(key=>{const q=remaining.get(key)||0;if(q<1)return false;remaining.set(key,q-1);return true});
   for(const [key,n] of remaining)for(let i=0;i<n;i++)selectionHistory.push(key);
 }
 function latestDraftSelection(ids){
   reconcileSelectionHistory();const members=new Set(ids.map(Number));
   for(let i=selectionHistory.length-1;i>=0;i--){const key=selectionHistory[i],row=cart.get(key);if(row&&Number(row.quantity)>0&&members.has(Number(row.id)))return {key,row,index:i}}
   return null;
 }
 function decreaseLabel(ids){const x=latestDraftSelection(ids);return x?`کاهش یک عدد ${x.row.name}${x.row.bundle_choice_name?' · '+x.row.bundle_choice_name:''}${x.row.fulfillment_mode==='takeaway'?' · بیرون‌بر':''}`:'کاهش یک عدد از سفارش جاری'}
 const deviceDraftOwner=String(options.draftScope||document.body?.dataset?.projectionId||'').trim(),deviceDraftPrefix='sokna:staff-order-draft:v1',deviceDraftMaxAgeMs=6*60*60*1000,deviceFreeDraftMaxAgeMs=30*60*1000;
 const lastMenuStorageKey=`sokna:staff-order-last-group:v1:${deviceDraftOwner||'default'}`;
 const readLastMenu=()=>{try{const n=Number(sessionStorage.getItem(lastMenuStorageKey)||0);return Number.isSafeInteger(n)&&n>0?n:0}catch{return 0}};
 const saveLastMenu=()=>{try{sessionStorage.setItem(lastMenuStorageKey,String(groupId))}catch{}};
 groupId=readLastMenu();
 const deviceDraftKey=(id=tableId)=>deviceDraftOwner&&Number(id)>0?`${deviceDraftPrefix}:${deviceDraftOwner}:${Number(id)}`:'';
 const clearDeviceDraft=(id=tableId)=>{const key=deviceDraftKey(id);if(!key)return;try{localStorage.removeItem(key)}catch{}try{sessionStorage.removeItem(key)}catch{}};
 const readDeviceDraft=(id=tableId)=>{const key=deviceDraftKey(id);if(!key)return null;let value=null;try{value=JSON.parse(localStorage.getItem(key)||'null');if(!value){value=JSON.parse(sessionStorage.getItem(key)||'null');if(value){try{localStorage.setItem(key,JSON.stringify(value))}catch{}}}}catch{try{value=JSON.parse(sessionStorage.getItem(key)||'null')}catch{value=null}}if(!value||typeof value!=='object'||value.v!==1||String(value.owner||'')!==deviceDraftOwner||Number(value.table_id||0)!==Number(id)||Number(value.expires_at||0)<=Date.now()||!Array.isArray(value.items)){clearDeviceDraft(id);return null}return value};
 const persistDeviceDraft=()=>{reconcileSelectionHistory();const key=deviceDraftKey(),t=table();if(!key||!t)return false;const items=cartRows().filter(x=>Number(x.quantity||0)>0).map(x=>({id:Number(x.id||0),name:String(x.name||''),price:Number(x.price||0),quantity:Number(x.quantity||0),note:String(x.note||''),fulfillment_mode:String(x.fulfillment_mode||'dine_in')==='takeaway'?'takeaway':'dine_in',category_id:Number(x.category_id||0),category_name:String(x.category_name||''),takeaway_allowed:x.takeaway_allowed!==false,bundle_choice_item_id:Number(x.bundle_choice_item_id||0),bundle_choice_name:String(x.bundle_choice_name||'')})),note=String(orderNote||'');if(!items.length&&!note.trim()){clearDeviceDraft();return true}const now=Date.now(),sessionId=Number(t.session_id||0),ttl=sessionId>0?deviceDraftMaxAgeMs:deviceFreeDraftMaxAgeMs,value={v:1,owner:deviceDraftOwner,table_id:Number(tableId),session_id:sessionId,server_draft_id:Number(draft?.id||0),server_draft_version:Number(draft?.version||0),updated_at:now,expires_at:now+ttl,note,items,selection_history:[...selectionHistory]},encoded=JSON.stringify(value);try{localStorage.setItem(key,encoded);try{sessionStorage.removeItem(key)}catch{}return true}catch{try{sessionStorage.setItem(key,encoded);return true}catch{return false}}};
 const markDirty=()=>{dirty=true;persistDeviceDraft()};
 const restoreDeviceDraft=async(serverDraft,isCurrent=()=>true)=>{const saved=readDeviceDraft(),t=table();if(!saved||!t)return false;const sessionId=Number(t.session_id||0);if(Number(saved.session_id||0)!==sessionId){clearDeviceDraft();notify('پیش‌نویس این دستگاه کنار گذاشته شد چون حساب میز تغییر کرده است.','warning');return false}const sameBase=Number(saved.server_draft_id||0)===Number(serverDraft?.id||0)&&Number(saved.server_draft_version||0)===Number(serverDraft?.version||0);if(!sameBase){if(typeof window.SoknaUI?.choose!=='function'){return false}const choice=await window.SoknaUI.choose('پیش‌نویس بازیابی‌شده',[{label:'ادامه پیش‌نویس این دستگاه',value:'local',kind:'primary'},{label:'نسخه ذخیره‌شده میز',value:'server'}],{message:'ثبت موقت میز از زمان ذخیره پیش‌نویس این دستگاه تغییر کرده است. کدام نسخه را ادامه می‌دهید؟',cancelLabel:'نسخه ذخیره‌شده میز'});if(!isCurrent())return false;if(choice!=='local'){clearDeviceDraft();return false}}if(!isCurrent())return false;draft=serverDraft||null;cart.clear();selectionHistory=[];for(const row of saved.items){const id=Number(row?.id||0),qty=Math.max(1,Math.min(50,Number(row?.quantity||0)));if(!id||!qty)continue;const item={id,name:String(row.name||catalogItem(id)?.name||`آیتم ${id}`),price:Math.max(0,Number(row.price||0)),quantity:qty,note:String(row.note||'').slice(0,500),fulfillment_mode:String(row.fulfillment_mode||'')==='takeaway'?'takeaway':'dine_in',category_id:Number(row.category_id||0),category_name:String(row.category_name||''),takeaway_allowed:row.takeaway_allowed!==false,bundle_choice_item_id:Number(row.bundle_choice_item_id||0),bundle_choice_name:String(row.bundle_choice_name||'')};cart.set(rowKey(item.id,item.fulfillment_mode,item.price,item.bundle_choice_item_id),item)}selectionHistory=Array.isArray(saved.selection_history)?saved.selection_history.filter(x=>typeof x==='string'):[];reconcileSelectionHistory();orderNote=human(saved.note||'');orderNoteOpen=Boolean(String(orderNote).trim());dirty=true;conflict=null;persistDeviceDraft();notify('پیش‌نویس ارسال‌نشده این دستگاه بازیابی شد؛ قبل از ثبت بررسی‌اش کنید.','success');return true};
 const beforeUnload=e=>{if(!dirty)return;e.preventDefault();e.returnValue='';};window.addEventListener('beforeunload',beforeUnload);
 const req=async(url=api,opt={})=>{let r;try{r=await fetch(url,{credentials:'same-origin',cache:'no-store',headers:{Accept:'application/json','Content-Type':'application/json',...(opt.headers||{})},...opt})}catch(err){const m=window.SoknaUI?.errorText?.(err,'ارتباط با سامانه برقرار نشد. دوباره تلاش کنید.')||'ارتباط با سامانه برقرار نشد. دوباره تلاش کنید.';if(!m)return {success:false,aborted:true};throw new Error(m)}let j={};try{j=await r.json()}catch{throw new Error('پاسخ سامانه قابل خواندن نیست. دوباره تلاش کنید.')}if(!r.ok||j.success===false){const e=new Error(j.message||'عملیات انجام نشد.');e.code=String(j.code||'');e.details=j.details&&typeof j.details==='object'?j.details:{};e.httpStatus=Number(r.status||0);throw e}return j};
 const post=p=>req(api,{method:'POST',body:JSON.stringify({...p,csrf_token:csrf})});
 const getAction=(action,params={})=>transport&&typeof transport.get==='function'?transport.get(action,params):req(`${api}?action=${encodeURIComponent(action)}${Object.entries(params).map(([k,v])=>`&${encodeURIComponent(k)}=${encodeURIComponent(v)}`).join('')}`);
 const postAction=payload=>transport&&typeof transport.post==='function'?transport.post(payload):post(payload);
 const canMutate=()=>transport&&typeof transport.canMutate==='function'?transport.canMutate()!==false:true;
 const localIntent=transport?.localIntentV1===true;
 const pendingIntent=()=>localIntent?transport.pendingFinalizationForTable(tableId):null;
 let draftLoadSequence=0;
  let lastMutationReady=canMutate();
 const syncMutationReadiness=()=>{const next=canMutate();if(next===lastMutationReady)return;lastMutationReady=next;if(!tableId)return;if(!busy)rerender();if(next)setStatus('');else setStatus('ارتباط ثبت سفارش در حال بازیابی است؛ اقلام شما روی دستگاه حفظ می‌شوند.','warning');};
 document.addEventListener('sokna:staff-mutation-readiness',syncMutationReadiness);
 document.addEventListener('sokna:lan-ready',syncMutationReadiness);
 const table=()=>workspace.tables.find(x=>Number(x.id)===Number(tableId))||null;
 const groups=()=>Array.isArray(workspace.catalog_groups)?workspace.catalog_groups:[];
 const normalizeGroupSelection=(resetCategory=false)=>{const state={groupId,category,query};const group=Picker.normalizeSelection(groups(),state,resetCategory);groupId=state.groupId;category=state.category;return group};
 const rows=()=>Picker.visibleRows(workspace.catalog,groups(),{groupId,category,query});
 const rowKey=(id,mode='dine_in',price=0,choice=0)=>`${Number(id)}|${mode==='takeaway'?'takeaway':'dine_in'}|${Math.max(0,Number(price||0))}|${Math.max(0,Number(choice||0))}`;
 const modeSegments=(id,mode,choice=0)=>[...cart.entries()].filter(([,row])=>Number(row.id)===Number(id)&&Number(row.bundle_choice_item_id||0)===Number(choice||0)&&String(row.fulfillment_mode||'dine_in')===mode);
 const modeQty=(id,mode,choice=0)=>modeSegments(id,mode,choice).reduce((n,[,row])=>n+Number(row.quantity||0),0);
 const serviceGroup=row=>`${Number(row?.id||0)}|${Number(row?.bundle_choice_item_id||0)}`;
 const catalogItem=id=>workspace.catalog.find(x=>Number(x.id)===Number(id))||null;
 const bundleComponents=item=>Array.isArray(item?.bundle_components)?item.bundle_components:[];
 const bundleFixedDelta=item=>bundleComponents(item).filter(x=>String(x.mode)==='fixed').reduce((n,x)=>n+Number(x.price_delta||0),0);
 const bundleChoices=item=>bundleComponents(item).filter(x=>String(x.mode)==='choice'&&x.available!==false);
 const catalogPrice=(id,choiceId=0)=>{const item=catalogItem(id);if(!item)return 0;let total=Number(item.price||0)+bundleFixedDelta(item);if(Number(choiceId)>0){const choice=bundleComponents(item).find(x=>String(x.mode)==='choice'&&Number(x.item_id)===Number(choiceId));if(choice)total+=Number(choice.price_delta||0)}return Math.max(0,total)};
 const priceChanges=()=>cartRows().filter(row=>Number(row.price)!==catalogPrice(row.id,row.bundle_choice_item_id||0)).map(row=>({...row,current_price:catalogPrice(row.id,row.bundle_choice_item_id||0)}));
 const cartRows=()=>[...cart.values()];
 const productQty=id=>cartRows().filter(x=>Number(x.id)===Number(id)).reduce((n,x)=>n+Number(x.quantity||0),0);
 const cartQty=()=>cartRows().reduce((n,x)=>n+Number(x.quantity||0),0);
 const cartCountLabel=()=>{const lines=cart.size,units=cartQty();return lines===units?`${L.integer(lines)} قلم`:`${L.integer(lines)} قلم · ${L.integer(units)} عدد`};
 const cartTotal=()=>cartRows().reduce((n,x)=>n+Number(x.price||0)*Number(x.quantity||0),0);
 const payloadItems=()=>cartRows().filter(x=>x.quantity>0).map(x=>({id:x.id,quantity:x.quantity,expected_price:x.price,note:x.note||'',fulfillment_mode:x.fulfillment_mode||'dine_in',bundle_choice_item_id:Number(x.bundle_choice_item_id||0)}));
 const numberInput=v=>Number(String(v??'').replace(/[۰-۹]/g,d=>String('۰۱۲۳۴۵۶۷۸۹'.indexOf(d))).replace(/[٠-٩]/g,d=>String('٠١٢٣٤٥٦٧٨٩'.indexOf(d))).replace(/[^0-9]/g,''));
 const setBusy=v=>{busy=v;host.toggleAttribute('aria-busy',v)};
 const setStatus=(msg,tone='neutral')=>{const text=String(msg||''),live=host.querySelector('[data-order-live]');if(live)live.textContent=text;const el=host.querySelector('[data-order-status]');if(!el)return;const visible=Boolean(text)&&['danger','warning'].includes(tone);el.textContent=visible?text:'';el.dataset.tone=tone;el.hidden=!visible};
 const notify=(msg,tone='success')=>window.SoknaUI?.toast?.(msg,{tone});
 const focusSoon=selector=>queueMicrotask(()=>{const el=host.querySelector(selector);if(el&&typeof el.focus==='function')el.focus({preventScroll:true})});
 const captureViewport=()=>({cart:Number(host.querySelector('[data-order-cart]')?.scrollTop||0),products:Number(host.querySelector('[data-order-products]')?.scrollTop||0)});
 const restoreViewport=(v,focusSelector='')=>queueMicrotask(()=>{const c=host.querySelector('[data-order-cart]'),p=host.querySelector('[data-order-products]');if(c)c.scrollTop=Number(v?.cart||0);if(p)p.scrollTop=Number(v?.products||0);if(focusSelector){const el=host.querySelector(focusSelector);if(el&&typeof el.focus==='function')el.focus({preventScroll:true})}});
 const rerender=(focusSelector='')=>{flushActiveItemNote();const v=captureViewport();renderOrder();restoreViewport(v,focusSelector)};
 const isConflict=e=>['session_changed','version_conflict'].includes(String(e?.code||''));
 const returnLabel=()=>entryContext.returnLabel||'بازگشت به سالن';
 const orderTitle=t=>Boolean(t?.has_draft||Number(t?.draft_id)>0)?'ادامه سفارش موقت':(Number(t?.session_id)>0?'افزودن سفارش':'ثبت اولین سفارش');
 const orderContext=t=>Boolean(t?.has_draft||Number(t?.draft_id)>0)?`ثبت موقت · ارسال‌نشده${Number(t?.session_id)>0?` · حساب باز ${money(t.account_total)}`:''}`:(Number(t?.session_id)>0?`نوبت ${L.integer(Number(t.order_round_count||0)+1)} · حساب باز ${money(t.account_total)}`:'با ثبت این سفارش حساب میز باز می‌شود');
 const backButtonHtml=()=>`<button class="sc-order-back-action" type="button" data-order-exit aria-label="${esc(returnLabel())}">${orderIcon('chevron-right')}<span>${esc(returnLabel())}</span></button>`;
 const mobileSwitchHtml=()=>`<nav class="sc-order-mobile-switch" aria-label="نمایش سفارش"><button type="button" data-order-mobile-pane="menu" aria-pressed="${mobilePane==='menu'?'true':'false'}" class="${mobilePane==='menu'?'is-active':''}">منو</button><button type="button" data-order-mobile-pane="cart" aria-pressed="${mobilePane==='cart'?'true':'false'}" class="${mobilePane==='cart'?'is-active':''}">سفارش <span>${L.integer(cartQty())}</span></button></nav>`;
 const setMobilePane=pane=>{const priorPane=mobilePane;mobilePane=pane==='cart'?'cart':'menu';if(mobilePane!==priorPane)options.onPaneChange?.(mobilePane);const layout=host.querySelector('.sc-order-layout');if(layout){layout.classList.toggle('is-mobile-menu',mobilePane==='menu');layout.classList.toggle('is-mobile-cart',mobilePane==='cart')}host.querySelectorAll('[data-order-mobile-pane]').forEach(b=>{const active=String(b.dataset.orderMobilePane||'')===mobilePane;b.classList.toggle('is-active',active);if(b.closest('.sc-order-mobile-switch'))b.setAttribute('aria-pressed',active?'true':'false')});};
function renderPicker(){
   const working=t=>String(t.occupancy_kind||'')?String(t.occupancy_kind)!=='free':(Number(t.session_id)>0||Boolean(t.has_draft||Number(t.draft_id)>0)||Number(t.active_waiter_count||0)>0),free=workspace.tables.filter(t=>!working(t)),open=workspace.tables.filter(working);
   const freeSection=free.length?`<section class="sc-order-picker__section ${free.length>15?'is-dense':''}"><header><div><strong>میزهای آزاد</strong><small>سفارش تازه</small></div><span>${L.integer(free.length)}</span></header><div class="sc-order-picker__grid">${free.map(tableButton).join('')}</div></section>`:'';
   const openSection=open.length?`<section class="sc-order-picker__section ${open.length>15?'is-dense':''}"><header><div><strong>حساب‌های باز</strong><small>افزودن سفارش</small></div><span class="is-open">${L.integer(open.length)}</span></header><div class="sc-order-picker__grid">${open.map(tableButton).join('')}</div></section>`:'<div class="sc-order-picker__empty"><strong>حساب بازی وجود ندارد</strong><small>برای شروع، یک میز آزاد را انتخاب کنید.</small></div>';
   host.innerHTML=`<section class="sc-order-workspace sc-order-picker-shell"><header class="sc-order-head sc-order-picker-head">${backButtonHtml()}<div><h2>ثبت سفارش</h2><p>میز آزاد برای سفارش تازه؛ حساب باز برای افزودن نوبت جدید.</p></div></header><div class="sr-only" aria-live="polite" data-order-live>میز موردنظر را انتخاب کنید.</div><div class="sc-order-status" role="alert" data-order-status hidden></div><div class="sc-order-picker sc-order-picker__body ${freeSection&&open.length?'is-split':'is-single'}">${freeSection}${openSection}</div></section>`;
   bindCommon();host.querySelectorAll('[data-pick-table]').forEach(b=>b.addEventListener('click',()=>selectTable(Number(b.dataset.pickTable))));
 }
function tableButton(t){
   const session=Boolean(t.session_id),draft=Boolean(t.has_draft||Number(t.draft_id)>0),waiter=Number(t.active_waiter_count||0)>0,occupancy=String(t.occupancy_kind||''),open=occupancy?occupancy!=='free':session||draft||waiter,pending=Number(t.pending_order_count||0),label=human(String(t.table_number||t.name||t.id).replace(/^میز\s*/,'')),pendingOnly=occupancy==='pending_guest',amount=pendingOnly?Number(t.pending_order_total||0):(session?Number(t.account_total||0):Number(t.draft_total||0)),state=draft?'موقت · ارسال‌نشده':pendingOnly?'منتظر تأیید':session?'حساب باز':waiter?'فراخوان فعال':'آزاد';
   return `<button type="button" class="sc-order-picker__table ${draft?'is-draft':open?'is-open':'is-free'}" data-pick-table="${Number(t.id)}"><span class="sc-order-picker__number"><small>میز</small><strong>${esc(label)}</strong></span><span class="sc-order-picker__state">${state}</span><small class="sc-order-picker__zone">${esc(t.zone_label||'')}</small>${session||draft?`<span class="sc-order-picker__amount">${bareMoney(amount)}</span>`:''}${pending>0?`<span class="sc-order-badge is-warning">${L.integer(pending)} منتظر</span>`:''}</button>`
 }
function renderOrder(){
   const t=table();if(!t){tableId=0;renderPicker();return}
   reconcileSelectionHistory();const state={groupId,category,query},leadingHtml=backButtonHtml();const picked=Picker.render({mobileDraftDecrease,decreaseLabel,decreaseDisabled:Boolean(conflict||transport?.pendingFinalizationForTable?.(tableId)),catalog:workspace.catalog,groups:groups(),state,prefix:'order',quantity:i=>productQty(Number(i.id)),money:bareMoney,addVerb:'افزودن',targetLabel:'سفارش',showCategoryLabel:false,categoryIcons:true,showAddControl:false,showFamilyFromPrice:false,integratedHeader:true,leadingHtml});groupId=state.groupId;category=state.category;const catalogBody=picked.html;
   const statusMarkup=conflict?`<div class="sc-order-status is-actionable" role="alert" data-order-status data-tone="danger"><span>${esc(conflict.message||'حساب این میز تغییر کرده است.')}</span><button class="sc-button sc-button--secondary sc-refresh-action" type="button" data-order-conflict-refresh aria-label="بازخوانی حساب میز" title="بازخوانی حساب میز"><svg class="sc-ui-icon" viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path d="M20 11a8 8 0 0 0-14.1-5.2L4 8m0-5v5h5M4 13a8 8 0 0 0 14.1 5.2L20 16m0 5v-5h-5" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/></svg></button></div>`:`<div class="sc-order-status" role="alert" data-order-status hidden></div>`;const changedPrices=priceChanges(),changedProducts=[...new Set(changedPrices.map(x=>Number(x.id)))],priceMarkup=changedPrices.length?`<div class="sc-order-price-change" data-order-price-change><div><strong>قیمت ${L.integer(changedProducts.length)} قلم از زمان ثبت موقت تغییر کرده است.</strong><small>اقلام قبلی با قیمت زمان ثبت محاسبه می‌شوند؛ مقدار تازه با قیمت فعلی اضافه می‌شود.</small></div><details><summary>مشاهده تغییرات</summary><div>${changedPrices.map(x=>`<p><span class="sc-order-price-change__item"><strong>${esc(x.name)}</strong></span><span class="sc-order-price-change__values"><b><small>قیمت زمان ثبت</small>${bareMoney(x.price)}</b><b><small>قیمت فعلی</small>${bareMoney(x.current_price)}</b></span></p>`).join('')}</div></details></div>`:'';
   host.innerHTML=`<section class="sc-order-workspace sc-order-workspace-v107"><div class="sr-only" aria-live="polite" data-order-live>${draft?'ثبت موقت مشترک بارگذاری شد.':'سفارش آماده ثبت است.'}</div>${statusMarkup}${priceMarkup}<div class="sc-order-layout is-mobile-${mobilePane}">${mobileSwitchHtml()}<aside class="sc-order-cart"><header class="sc-order-context"><div class="sc-order-head__context"><strong>${esc(human(t.name))}</strong><small>${esc(orderContext(t))}</small></div><button class="sc-button sc-button--secondary sc-order-change" type="button" data-order-change>انتخاب میز دیگر</button></header><div class="sc-order-cart__head"><strong>سفارش</strong><span class="sc-order-count">${cartCountLabel()}</span><div class="sc-order-cart__head-actions"><button class="sc-order-note-toggle ${orderNoteOpen||orderNote?'is-active':''}" type="button" data-order-note-toggle aria-expanded="${orderNoteOpen?'true':'false'}" title="یادداشت سفارش">${orderIcon('message')}</button><button class="sc-order-clear" type="button" data-order-clear title="${draft?'لغو ثبت موقت و پاک کردن سفارش':'پاک کردن سفارش'}" ${(!canMutate()||(!cart.size&&!draft&&!String(orderNote).trim()))?'disabled':''}>${orderIcon('trash')}</button></div></div>${orderNoteOpen?`<label class="sc-field sc-order-note"><span class="sc-field__label">یادداشت سفارش</span><textarea class="sc-control" rows="2" maxlength="500" data-order-note placeholder="یادداشت کل سفارش…">${esc(orderNote)}</textarea></label>`:''}<div class="sc-order-cart__lines" data-order-cart>${cart.size?`<div class="sc-order-cart__columns" aria-hidden="true"><span>آیتم</span><span>تعداد</span><span>مبلغ</span><span></span></div>${renderCart()}`:renderCart()}</div><footer class="sc-order-cart__footer"><div class="sc-order-total"><span>جمع سفارش</span><div><strong>${bareMoney(cartTotal())}</strong><small>تومان</small></div></div><div class="sc-order-actions"><button class="sc-button" type="button" data-order-finalize ${canMutate()&&cart.size&&!conflict?'':'disabled'}>ثبت سفارش</button><button class="sc-button sc-order-draft-action ${draftSaved?'is-saved':''}" type="button" data-order-save ${canMutate()&&cart.size&&!conflict?'':'disabled'}>${draftSaved?'ذخیره شد':'ثبت موقت'}</button></div></footer></aside><main class="sc-order-catalog">${catalogBody}</main></div><div class="sc-order-mobile-dock" data-order-mobile-dock><button class="sc-button" type="button" data-order-finalize ${canMutate()&&cart.size&&!conflict?'':'disabled'}>ثبت سفارش</button><button class="sc-button sc-order-draft-action ${draftSaved?'is-saved':''}" type="button" data-order-save ${canMutate()&&cart.size&&!conflict?'':'disabled'}>${draftSaved?'ذخیره شد':'ثبت موقت'}</button><button class="sc-order-mobile-summary ${mobilePane==='cart'?'is-active':''}" type="button" data-order-mobile-pane="cart" aria-label="مشاهده سفارش"><small>جمع سفارش</small><strong class="sc-order-mobile-amount"><span class="sc-order-mobile-amount-number">${bareMoney(cartTotal())}</span><span class="sc-order-mobile-amount-unit">تومان</span></strong></button></div></section>`;
   bindCommon();host.querySelectorAll('[data-order-mobile-pane]').forEach(b=>b.addEventListener('click',()=>setMobilePane(String(b.dataset.orderMobilePane||'menu'))));host.querySelector('[data-order-conflict-refresh]')?.addEventListener('click',recoverConflict);
   host.querySelectorAll('[data-order-change]').forEach(b=>b.addEventListener('click',async()=>{
     if(!(await guardLeave('table')))return;
     // This is the actual operator-loaded workspace, not the legacy staff-page copy.
     // The existing table-change action invokes the canonical Hall move for a saved draft.
     if(draft?.id&&onTransferDraft){
       try{
         const sourceTableId=Number(tableId);
         const outcome=await onTransferDraft({sourceTableId,expectedDraftId:Number(draft.id),expectedDraftVersion:Number(draft.version)});
         if(outcome?.state==='committed'){clearDeviceDraft(sourceTableId);dirty=false;await onExit({tableId:outcome.targetTableId});}
         else if(outcome?.state==='unknown'){dirty=false;await onExit({tableId:sourceTableId});}
       }catch(e){setStatus(e?.message||'تغییر میز انجام نشد.','danger');}
       return;
     }
     draftLoadSequence++;tableId=0;draft=null;cart.clear();selectionHistory=[];selectedItem='';orderNote='';orderNoteOpen=false;dirty=false;renderPicker();
   }));
   host.querySelector('[data-order-note-toggle]')?.addEventListener('click',()=>{orderNoteOpen=!orderNoteOpen;rerender(orderNoteOpen?'[data-order-note]':'[data-order-note-toggle]')});
   host.querySelector('[data-order-note]')?.addEventListener('input',e=>{orderNote=LineUI.humanizeInput(e.target);dirty=true});
   host.querySelectorAll('[data-order-group]').forEach(b=>b.addEventListener('click',()=>{groupId=Number(b.dataset.orderGroup||0);normalizeGroupSelection(true);saveLastMenu();renderOrder()}));
   host.querySelector('[data-order-search]')?.addEventListener('input',e=>{query=e.target.value;const v=captureViewport();renderOrder();queueMicrotask(()=>{const n=host.querySelector('[data-order-search]');if(n){n.focus({preventScroll:true});n.setSelectionRange(n.value.length,n.value.length)}const c=host.querySelector('[data-order-cart]'),p=host.querySelector('[data-order-products]');if(c)c.scrollTop=v.cart;if(p)p.scrollTop=v.products})});
   host.querySelectorAll('[data-order-category]').forEach(b=>b.addEventListener('click',()=>{query='';category=b.dataset.orderCategory||'all';renderOrder()}));
   host.querySelectorAll('[data-order-decrease]').forEach(b=>b.addEventListener('click',e=>{e.preventDefault();e.stopPropagation();decreaseFromCard(String(b.dataset.orderDecrease||''))}));
   host.querySelectorAll('[data-order-add]').forEach(b=>b.addEventListener('click',()=>addItem(Number(b.dataset.orderAdd))));
   host.querySelectorAll('[data-order-bundle]').forEach(b=>b.addEventListener('click',()=>chooseBundle(Number(b.dataset.orderBundle)).catch(()=>{})));
   host.querySelectorAll('[data-order-row]').forEach(b=>b.addEventListener('click',()=>{const key=String(b.dataset.orderRow||'');selectedItem=selectedItem===key?'':key;rerender(`[data-order-row=\"${CSS.escape(key)}\"]`)}));
   host.querySelectorAll('[data-order-delta]').forEach(b=>b.addEventListener('click',e=>{e.stopPropagation();changeQty(String(b.dataset.orderKey||''),Number(b.dataset.orderDelta))}));
   host.querySelectorAll('[data-order-note-item]').forEach(b=>b.addEventListener('click',e=>{e.stopPropagation();const key=String(b.dataset.orderNoteItem||''),row=cart.get(key);if(!row)return;flushActiveItemNote();if(noteEditorKey===key){noteEditorKey='';noteDraft='';rerender(`[data-order-note-item=\"${CSS.escape(key)}\"]`)}else{selectedItem=key;noteEditorKey=key;noteDraft=human(row.note||'');rerender(`[data-order-note-input=\"${CSS.escape(key)}\"]`)}}));
   const confirmItemNote=key=>{const row=cart.get(key);if(!row||noteEditorKey!==key)return;row.note=String(noteDraft||'').trim().slice(0,500);cart.set(key,row);noteEditorKey='';noteDraft='';markDirty();rerender(`[data-order-note-item=\"${CSS.escape(key)}\"]`)};
   host.querySelectorAll('[data-order-note-input]').forEach(input=>{input.addEventListener('input',e=>{e.stopPropagation();noteDraft=LineUI.humanizeInput(e.target);dirty=true});input.addEventListener('keydown',e=>{if(e.isComposing||e.keyCode===229)return;const key=String(e.currentTarget.dataset.orderNoteInput||'');if(!key||key!==noteEditorKey)return;if(e.key==='Enter'){e.preventDefault();e.stopPropagation();confirmItemNote(key)}else if(e.key==='Escape'){e.preventDefault();e.stopPropagation();noteEditorKey='';noteDraft='';rerender(`[data-order-note-item=\"${CSS.escape(key)}\"]`)}})});
   host.querySelectorAll('[data-order-note-confirm]').forEach(b=>b.addEventListener('click',e=>{e.stopPropagation();confirmItemNote(String(b.dataset.orderNoteConfirm||''))}));
   host.querySelectorAll('[data-order-service-toggle]').forEach(b=>b.addEventListener('click',e=>{e.stopPropagation();const id=String(b.dataset.orderServiceToggle||'');const mobileKey=String(b.dataset.orderServiceLine||'');if(mobileKey)selectedItem=mobileKey;serviceEditorItemId=String(serviceEditorItemId)===id?0:id;rerender(`[data-order-service-toggle=\"${CSS.escape(id)}\"]`)}));
   host.querySelectorAll('[data-order-service-delta]').forEach(b=>b.addEventListener('click',e=>{e.stopPropagation();changeServiceSplit(Number(b.dataset.orderServiceItem||0),String(b.dataset.orderServiceMode||'dine_in'),Number(b.dataset.orderServiceDelta||0),Number(b.dataset.orderServiceChoice||0))}));
   host.querySelectorAll('[data-order-remove]').forEach(b=>b.addEventListener('click',e=>{e.stopPropagation();removeItem(String(b.dataset.orderRemove||''))}));
   host.querySelectorAll('[data-order-save]').forEach(b=>b.addEventListener('click',()=>parkDraft().catch(()=>{})));host.querySelectorAll('[data-order-finalize]').forEach(b=>b.addEventListener('click',()=>finalize().catch(()=>{})));host.querySelector('[data-order-clear]')?.addEventListener('click',cancelDraft);
 }
 function bindCommon(){host.querySelector('[data-order-exit]')?.addEventListener('click',async()=>{if(await guardLeave('exit'))await onExit({tableId})})}
 function renderProduct(i){const q=productQty(Number(i.id)),showCategory=Boolean(query)||category==='all';return `<button type="button" class="sc-order-product ${q?'is-selected':''}" data-order-add="${Number(i.id)}" aria-label="افزودن ${esc(i.name)} به سفارش"><span class="sc-order-product__copy"><strong>${esc(i.name)}</strong>${showCategory?`<small>${esc(i.category_name)}</small>`:''}</span><span class="sc-order-product__footer"><span class="sc-order-product__price">${bareMoney(i.price)}</span><span class="sc-order-product__add" aria-hidden="true">+</span></span>${q?`<b class="sc-order-product__count">${L.integer(q)}</b>`:''}</button>`}
 function serviceSplitPanel(row){const id=Number(row.id),choice=Number(row.bundle_choice_item_id||0),dine=modeQty(id,'dine_in',choice),take=modeQty(id,'takeaway',choice),total=dine+take;if(total<1)return '';const lane=(mode,label,q)=>`<div class="sc-order-service-lane ${mode==='takeaway'?'is-takeaway':''}"><span>${label}</span><div class="sc-order-service-stepper"><button type="button" data-order-service-delta="-1" data-order-service-item="${id}" data-order-service-choice="${choice}" data-order-service-mode="${mode}" ${q<=0?'disabled':''} aria-label="کاهش ${label}">−</button><output>${L.integer(q)}</output><button type="button" data-order-service-delta="1" data-order-service-item="${id}" data-order-service-choice="${choice}" data-order-service-mode="${mode}" ${q>=total?'disabled':''} aria-label="افزایش ${label}">+</button></div></div>`;return `<div class="sc-order-service-split"><div class="sc-order-service-split__head"><strong>نحوه سرو</strong><small>قیمت هر بخش هنگام جابه‌جایی حفظ می‌شود</small></div><div class="sc-order-service-lanes">${lane('dine_in','داخل کافه',dine)}${lane('takeaway','بیرون‌بر',take)}</div></div>`}
 function renderCart(){
   if(!cart.size)return `<div class="sc-order-empty">${orderIcon('receipt')}<strong>سفارش خالی است</strong><small>یک آیتم از منو انتخاب کنید.</small></div>`;
   return [...cart.entries()].map(([key,row])=>{
     const selected=selectedItem===key,takeaway=row.fulfillment_mode==='takeaway',hasNote=Boolean(String(row.note||'').trim()),noteOpen=noteEditorKey===key,serviceOpen=String(serviceEditorItemId)===serviceGroup(row)&&selected,splitService=modeQty(row.id,takeaway?'dine_in':'takeaway',row.bundle_choice_item_id||0)>0;
     const currentPrice=catalogPrice(row.id,row.bundle_choice_item_id||0),priceChanged=Number(row.price)!==currentPrice,badges=[takeaway?LineUI.badge('بیرون‌بر'):splitService?LineUI.badge('داخل کافه','is-dine'):'',row.bundle_choice_name?LineUI.badge(row.bundle_choice_name,'is-choice'):'',priceChanged?LineUI.badge('قیمت قبلی','is-warning'):'',hasNote?LineUI.badge('یادداشت','is-note'):''].filter(Boolean).join('');
     const tools=`<div class="sc-order-line__tools"><button type="button" class="sc-text-button ${noteOpen||hasNote?'is-active':''}" data-order-note-item="${esc(key)}" aria-expanded="${noteOpen?'true':'false'}">${hasNote?'ویرایش یادداشت':'یادداشت'}</button>${row.takeaway_allowed?`<button type="button" class="sc-text-button ${serviceOpen?'is-active':''}" data-order-service-toggle="${esc(serviceGroup(row))}" aria-expanded="${serviceOpen?'true':'false'}">نحوه سرو</button>`:''}</div>`;
     const noteHtml=noteOpen?LineUI.noteEditor({value:noteDraft,inputAttrs:{'data-order-note-input':key},confirmAttrs:{'data-order-note-confirm':key},label:`یادداشت ${row.name}`}):hasNote?`<div class="sc-order-line__note-preview"><span>یادداشت آیتم</span><p>${esc(row.note)}</p></div>`:'';
     const editHtml=`${LineUI.stepper({value:row.quantity,min:1,max:priceChanged?row.quantity:50,label:`تعداد ${row.name}`,minus:{'data-order-delta':'-1','data-order-key':key},plus:{'data-order-delta':'1','data-order-key':key}})}${Number(row.quantity)>1?`<span class="sc-order-unit-price">قیمت واحد <b>${bareMoney(row.price)}</b></span>`:''}${priceChanged?`<span class="sc-order-price-snapshot-note">ثبت‌شده ${bareMoney(row.price)} · قیمت فعلی ${bareMoney(currentPrice)}</span>`:''}${tools}${serviceOpen?serviceSplitPanel(row):''}${noteHtml}`;
     const mobileControls=`<div class="sc-order-mobile-quick-actions"><button type="button" class="sc-order-mobile-icon is-remove" data-order-remove="${esc(key)}" aria-label="حذف ${esc(row.name)} از سفارش" title="حذف">${orderIcon('trash')}</button><button type="button" class="sc-order-mobile-icon ${noteOpen||hasNote?'is-active':''}" data-order-note-item="${esc(key)}" aria-label="${hasNote?'ویرایش یادداشت':'یادداشت'} ${esc(row.name)}" title="یادداشت">${orderIcon('message')}</button>${row.takeaway_allowed?`<button type="button" class="sc-order-mobile-icon ${serviceOpen?'is-active':''}" data-order-service-toggle="${esc(serviceGroup(row))}" data-order-service-line="${esc(key)}" aria-label="نحوه سرو ${esc(row.name)}" title="نحوه سرو">${orderIcon('coffee')}</button>`:''}</div>${LineUI.stepper({value:row.quantity,min:1,max:priceChanged?row.quantity:50,label:`تعداد ${row.name}`,minus:{'data-order-delta':'-1','data-order-key':key},plus:{'data-order-delta':'1','data-order-key':key}})}`;
      const removeAction=`<button type="button" class="sc-order-line__remove-icon" data-order-remove="${esc(key)}" aria-label="حذف ${esc(row.name)} از سفارش" title="حذف">${orderIcon('trash')}</button>`;
     return LineUI.renderLine({rootAttrs:{'data-order-line':key},open:selected,toggleAttrs:{'data-order-row':key},name:row.name,badges,quantity:row.quantity,amount:bareMoney(row.price*row.quantity),actionHtml:removeAction,editHtml,mobileHtml:mobileControls});
   }).join('')
 }
 function decreaseFromCard(token){
   if(!mobileDraftDecrease||!window.matchMedia('(max-width:820px)').matches)return;
   if(busy||conflict||transport?.pendingFinalizationForTable?.(tableId)){setStatus('ابتدا وضعیت سفارش جاری را بررسی کنید.','warning');return;}
   const ids=token.split(',').map(Number).filter(id=>Number.isSafeInteger(id)&&id>0),hit=latestDraftSelection(ids);if(!hit)return;
   flushActiveItemNote();const {key,row,index}=hit;
   selectionHistory.splice(index,1);
   if(Number(row.quantity)>1){row.quantity=Number(row.quantity)-1;cart.set(key,row)}else{
     cart.delete(key);if(selectedItem===key)selectedItem='';if(noteEditorKey===key){noteEditorKey='';noteDraft=''}
     if(String(serviceEditorItemId)===serviceGroup(row)&&!cartRows().some(x=>serviceGroup(x)===serviceGroup(row)))serviceEditorItemId=0;
   }
   markDirty();const remains=ids.some(id=>productQty(id)>0);
   rerender(remains?`[data-order-decrease="${CSS.escape(token)}"]`:`[data-order-add="${row.id}"], [data-order-bundle="${row.id}"]`);
   setStatus(`${row.name} · یک عدد از سفارش جاری کم شد.`,'success');
 }
 function addItem(id,choiceId=0){const item=catalogItem(id);if(!item)return;const choice=Number(choiceId||0),price=catalogPrice(id,choice),choiceRow=bundleComponents(item).find(x=>String(x.mode)==='choice'&&Number(x.item_id)===choice),key=rowKey(id,'dine_in',price,choice),row=cart.get(key)||{...item,price,quantity:0,note:'',fulfillment_mode:'dine_in',bundle_choice_item_id:choice,bundle_choice_name:choiceRow?.name||''};if(Number(row.quantity)<50){row.quantity=Number(row.quantity)+1;cart.set(key,row);selectionHistory.push(key)}selectedItem=key;markDirty();rerender(choice?`[data-order-bundle="${id}"]`:`[data-order-add="${id}"]`);setStatus(`${item.name}${choiceRow?.name?` · ${choiceRow.name}`:''} اضافه شد.`,'success')}
 async function chooseBundle(id){const item=catalogItem(id);if(!item)return;const choices=bundleChoices(item);if(!choices.length){setStatus('هیچ انتخاب قابل سفارشی برای این ترکیب باقی نمانده است.','warning');return}const opts=choices.map(c=>({label:`${c.name}${Number(c.price_delta||0)?` · ${bareMoney(catalogPrice(id,c.item_id))}`:''}`,value:String(c.item_id),kind:'primary'}));const selected=await SoknaUI.choose(item.bundle_choice_label||'یک انتخاب',opts,{message:'برای این ترکیب یک گزینه انتخاب کنید.',cancelLabel:'انصراف'});if(selected===null)return;addItem(id,Number(selected||0))}
 function changeQty(key,d){const row=cart.get(key);if(!row)return;const previous=Number(row.quantity);row.quantity=Math.max(1,Math.min(50,previous+d));cart.set(key,row);if(row.quantity>previous)for(let i=previous;i<row.quantity;i++)selectionHistory.push(key);else if(row.quantity<previous){for(let i=selectionHistory.length-1,removed=previous-row.quantity;i>=0&&removed>0;i--)if(selectionHistory[i]===key){selectionHistory.splice(i,1);removed--;}}markDirty();rerender(`[data-order-line="${CSS.escape(key)}"]`)}
 function removeItem(key){const row=cart.get(key);if(!row)return;cart.delete(key);if(selectedItem===key)selectedItem='';if(!productQty(row.id))serviceEditorItemId=0;markDirty();rerender(`[data-order-add="${row.id}"]`)}
 function changeServiceSplit(id,mode,delta,choice=0){if(id<1||!delta)return;const total=modeQty(id,'dine_in',choice)+modeQty(id,'takeaway',choice),base=cartRows().find(x=>Number(x.id)===id&&Number(x.bundle_choice_item_id||0)===Number(choice||0));if(!base||!base.takeaway_allowed||total<1)return;let from='',to='';if(mode==='takeaway'){from=delta>0?'dine_in':'takeaway';to=delta>0?'takeaway':'dine_in'}else{from=delta>0?'takeaway':'dine_in';to=delta>0?'dine_in':'takeaway'}const candidates=modeSegments(id,from,choice).sort((a,b)=>Number(Number(b[1].price)===catalogPrice(id,choice))-Number(Number(a[1].price)===catalogPrice(id,choice)));if(!candidates.length)return;const [sourceKey,source]=candidates[0],price=Number(source.price||0),targetKey=rowKey(id,to,price,source.bundle_choice_item_id||0),target=cart.get(targetKey);if(Number(source.quantity||0)<=1)cart.delete(sourceKey);else{source.quantity=Number(source.quantity)-1;cart.set(sourceKey,source)}if(target){target.quantity=Math.min(50,Number(target.quantity||0)+1);cart.set(targetKey,target)}else cart.set(targetKey,{...source,quantity:1,fulfillment_mode:to,price});selectedItem=targetKey;serviceEditorItemId=serviceGroup(source);markDirty();rerender(`[data-order-service-toggle="${CSS.escape(serviceGroup(source))}"]`)}
 async function selectTable(id){draftLoadSequence++;setBusy(false);tableId=id;mobilePane='menu';groupId=readLastMenu();category='all';query='';selectedItem='';serviceEditorItemId=0;noteEditorKey='';noteDraft='';cart.clear();selectionHistory=[];draft=null;orderNote='';orderNoteOpen=false;dirty=false;conflict=null;draftSaved=false;normalizeGroupSelection(true);renderOrder();await loadDraft()}
  async function guardLeave(intent='exit'){
    if(busy){setStatus('عملیات قبلی هنوز کامل نشده است؛ پس از دریافت نتیجه دوباره تلاش کنید.','warning');return false}
    if(pendingIntent())return intent==='exit'; // leave without clearing or editing the unresolved intent
    if(!dirty)return true;
    const choosingTable=intent==='table',title=choosingTable?'انتخاب میز دیگر':'بازگشت از سفارش';
    const choices=choosingTable?[{label:'ثبت موقت و انتخاب میز دیگر',value:'save',kind:'primary'},{label:'رها کردن تغییرات و انتخاب میز دیگر',value:'discard',kind:'danger'}]:[{label:'ثبت موقت و بازگشت',value:'save',kind:'primary'},{label:'رها کردن تغییرات و بازگشت',value:'discard',kind:'danger'}];
    const message=choosingTable?'تغییرات این سفارش هنوز ثبت نشده‌اند. می‌توانید آن را موقت ذخیره کنید یا فقط تغییرات ثبت‌نشده را رها کنید.':'تغییرات این سفارش هنوز ثبت نشده‌اند. قبل از بازگشت وضعیت سفارش را مشخص کنید.';
    const originalTableId=Number(tableId);
    const choice=await SoknaUI.choose(title,choices,{message,cancelLabel:'ادامه ویرایش'});
    if(choice===null||originalTableId!==Number(tableId))return false;
    if(choice==='save'){
      if(!cart.size){setStatus('برای ثبت موقت حداقل یک آیتم لازم است.','warning');return false}
      let saved;
      try{saved=await saveDraft({renderSaved:false})}catch{return false}
      if(!saved?.draft||Number(saved.draft.table_id||0)!==originalTableId){
        setStatus('ثبت موقت تأیید نشد؛ برای جلوگیری از حذف اقلام از این صفحه خارج نمی‌شویم.','warning');
        return false;
      }
    }
    if(choice==='discard'){dirty=false;clearDeviceDraft()}
    return true;
  }
 function applyDraft(d){draft=d||null;cart.clear();selectionHistory=[];orderNote=human(draft?.note||'');orderNoteOpen=Boolean(String(orderNote).trim());if(draft){for(const item of draft.items||[]){const c=workspace.catalog.find(x=>Number(x.id)===Number(item.id)),mode=item.fulfillment_mode==='takeaway'?'takeaway':'dine_in',choice=Number(item.bundle_choice_item_id||0),price=Number(item.unit_price??catalogPrice(item.id,choice)??c?.price??0),choiceRow=bundleComponents(c).find(x=>String(x.mode)==='choice'&&Number(x.item_id)===choice),key=rowKey(item.id,mode,price,choice);cart.set(key,{id:Number(item.id),name:item.name||c?.name||`آیتم ${item.id}`,price,quantity:Number(item.quantity||0),note:human(item.note||''),fulfillment_mode:mode,category_id:c?.category_id||0,category_name:c?.category_name||'',takeaway_allowed:c?.takeaway_allowed!==false,bundle_choice_item_id:choice,bundle_choice_name:item.bundle_choice_label||choiceRow?.name||''})}}}
 function applyInitialItem(){if(!initialItemId)return;const id=initialItemId;initialItemId=0;const item=workspace.catalog.find(x=>Number(x.id)===id),group=groups().find(g=>Array.isArray(g.categories)&&g.categories.some(c=>Array.isArray(c.item_ids)&&c.item_ids.some(i=>Number(i)===id)));if(!item||!group){notify('آیتم انتخاب‌شده دیگر در منوی قابل سفارش نیست.','warning');return;}groupId=Number(group.id);category='all';query=String(item.name||'');renderOrder();queueMicrotask(()=>{const target=host.querySelector(`[data-order-add="${id}"],[data-order-bundle="${id}"]`);target?.scrollIntoView({block:'nearest'});target?.focus({preventScroll:true})});}
  async function loadDraft(){
    if(!tableId)return;
    const requestedTableId=Number(tableId),sequence=++draftLoadSequence;
    const isCurrent=()=>sequence===draftLoadSequence&&Number(tableId)===requestedTableId;
    setBusy(true);setStatus('در حال دریافت ثبت موقت میز…');
    try{
      if(pendingIntent()){
        try{const receipt=await transport.recoverFinalization(requestedTableId,false);if(receipt&&isCurrent()){await finishFinalized(receipt,requestedTableId);return}}
        catch(e){if(!isCurrent())return;if(!e.order_intent_rejected){renderPendingIntent(e.message);return}}
        if(!isCurrent())return;
      }
      const d=await getAction('draft',{table_id:requestedTableId});
      if(!isCurrent())return;
      const serverDraft=d.draft||null;
      // A malformed or mismatched server response must not replace this table's cart.
      if(serverDraft&&(!Number.isSafeInteger(Number(serverDraft.table_id))||Number(serverDraft.table_id)!==requestedTableId)){
        setStatus('ثبت موقت دریافتی به میز انتخاب‌شده تعلق ندارد؛ اطلاعات فعلی حفظ شد.','danger');
        return;
      }
      applyDraft(serverDraft);dirty=false;conflict=null;
      await restoreDeviceDraft(serverDraft,isCurrent);
      if(!isCurrent())return;
      renderOrder();applyInitialItem();setStatus('');
    }catch(e){if(isCurrent())setStatus(e.message,'danger')}
    finally{if(isCurrent())setBusy(false)}
  }
 // Persist an item note even when staff press Save/Finalize without the checkmark.
 // The selected editor input is the authoritative value while the field is focused.
 function flushActiveItemNote(){
   const input=host.querySelector('[data-order-note-input]');
   const key=String(input?.dataset?.orderNoteInput||'');
   if(!key||key!==String(noteEditorKey||''))return false;
   const row=cart.get(key);if(!row)return false;
   const value=String(input.value??noteDraft??'').trim().slice(0,500);
   if(String(row.note||'')===value)return false;
   row.note=value;cart.set(key,row);noteDraft=value;dirty=true;
   persistDeviceDraft();return true;
 }
 function savePayload(){flushActiveItemNote();const t=table();if(!t)throw new Error('اول یک میز را انتخاب کنید.');return {action:'draft_save',table_id:t.id,expected_version:draft?.version||0,...(localIntent?{expected_draft_id:Number(draft?.id||0)}:{}),expected_session_id:t.session_id||0,note:orderNote,items:payloadItems()}}
 function cancelPayload(target){return {action:'draft_cancel',table_id:target.table_id,expected_version:target.version,...(localIntent?{expected_draft_id:Number(target.id||0)}:{})}}
 function showConflict(e){conflict={code:String(e?.code||''),message:String(e?.message||'حساب این میز تغییر کرده است؛ اطلاعات را تازه کنید.')};renderOrder()}
 async function recoverConflict(){if(busy)return;if(pendingIntent()){setStatus('ابتدا نتیجه ثبت قبلی را از سالن تعیین کنید؛ این سفارش ارسال نشده است.','warning');return;}const localItems=[...cart.values()].map(x=>({...x})),localHistory=[...selectionHistory],localNote=orderNote,localOpen=orderNoteOpen,localDirty=dirty||localItems.length>0||Boolean(String(localNote).trim());let keepLocal=localDirty;setBusy(true);try{workspace=await getAction('workspace');normalizeGroupSelection(false);const t=table();if(!t){conflict=null;tableId=0;renderPicker();return}const d=await getAction('draft',{table_id:tableId}),serverDraft=d.draft||null,currentSession=Number(t.session_id||0),draftSession=Number(serverDraft?.expected_session_id||0);if(serverDraft&&draftSession!==currentSession){const choice=await SoknaUI.choose('حساب میز تغییر کرده',[{label:'حفظ سفارش من',value:'keep',kind:'primary'},{label:'بازگشت به سالن',value:'exit'}],{message:'ثبت موقت قبلی به حساب قبلی این میز مربوط است. برای ادامه باید ثبت موقت قدیمی حذف شود؛ سفارش فعلی روی صفحه حفظ می‌شود.'});if(choice==='exit'){dirty=false;conflict=null;onExit({tableId});return}if(choice!=='keep')return;await postAction(cancelPayload(serverDraft));draft=null;keepLocal=true}else if(serverDraft&&localDirty){const choice=await SoknaUI.choose('ثبت موقت هم‌زمان تغییر کرده',[{label:'سفارش من',value:'local',kind:'primary'},{label:'نسخه ذخیره‌شده',value:'server'}],{message:'یک ثبت موقت تازه برای این میز وجود دارد. کدام نسخه ادامه پیدا کند؟'});if(choice===null)return;if(choice==='server'){applyDraft(serverDraft);dirty=false;clearDeviceDraft();keepLocal=false}else{draft=serverDraft;keepLocal=true}}else if(!serverDraft&&localDirty){draft=null;keepLocal=true}else{applyDraft(serverDraft);dirty=false;keepLocal=false}if(keepLocal){cart.clear();selectionHistory=[];for(const item of localItems)cart.set(rowKey(item.id,item.fulfillment_mode,item.price,item.bundle_choice_item_id||0),item);selectionHistory=localHistory;reconcileSelectionHistory();orderNote=localNote;orderNoteOpen=localOpen;dirty=true}conflict=null;renderOrder();setStatus(keepLocal?'حساب تازه شد؛ سفارش فعلی حفظ شد.':'آخرین ثبت موقت میز بارگذاری شد.','success')}catch(e){if(isConflict(e))showConflict(e);else setStatus(e.message,'danger')}finally{setBusy(false)}}
  async function saveDraft(options={}){
    if(busy||pendingIntent()||!cart.size||conflict||!canMutate() )return;
    const renderSaved=options.renderSaved!==false;
    const requestedTableId=Number(tableId),requestSequence=draftLoadSequence;
    const isCurrent=()=>Number(tableId)===requestedTableId&&draftLoadSequence===requestSequence;
    setBusy(true);setStatus('در حال ثبت موقت…');
    try{
      const payload=savePayload(),d=await postAction(payload);
      // The user may have switched tables while the network response was pending.
      if(!isCurrent())return null;
      const confirmed=d?.draft;
      if(d?.success===false||!confirmed||Number(confirmed.id||0)<1||
         Number(confirmed.version||0)<1||Number(confirmed.table_id||0)!==Number(payload.table_id)){
        throw new Error('تأیید معتبر ذخیره پیش‌نویس دریافت نشد؛ سفارش را روی صفحه نگه دارید و نتیجه را بررسی کنید.');
      }
      draft=confirmed;dirty=false;clearDeviceDraft();conflict=null;
      clearTimeout(draftSavedTimer);
      if(renderSaved){draftSaved=true;renderOrder();setStatus('');
        draftSavedTimer=setTimeout(()=>{draftSaved=false;if(tableId)rerender('[data-order-save]')},1800)
      }else{draftSaved=false;setStatus('')}
      return d;
    }catch(e){if(!isCurrent())return null;if(isConflict(e))showConflict(e);else setStatus(e.message,'danger');throw e}
    finally{if(isCurrent())setBusy(false)}
  }
 async function parkDraft(){if(busy||!cart.size||conflict)return;const saved=await saveDraft({renderSaved:false});if(saved){dirty=false;await Promise.resolve(onExit({tableId,reason:'draft_saved',draft:saved.draft||draft}))}return saved}
 // The ACK and Hall projection are separate outcomes. Once committed, no
 // exception in rendering/readback may restore the cart or resend the mutation.
 async function finishFinalized(d,finishedTable){
   if(!d||d.success===false||Number(d.order_id||0)<1||(localIntent&&Number(d.session_id||0)<1))throw new Error('رسید معتبر ثبت سفارش دریافت نشد.');
   // The Local adapter has already cleared the shared draft under its intent lock.
   // Do not remove a newer shared draft when a delayed reply reaches this tab.
   if(localIntent){try{sessionStorage.removeItem(deviceDraftKey(finishedTable))}catch{}}else clearDeviceDraft(finishedTable);
   cart.clear();selectionHistory=[];draft=null;selectedItem='';serviceEditorItemId=0;noteEditorKey='';noteDraft='';orderNote='';dirty=false;conflict=null;
   setStatus(`سفارش ${L.integer(d.order_number||0)} ثبت شد.`);
   try{await onFinalized({tableId:finishedTable,result:d})}catch{if(localIntent)renderPendingIntent('سفارش ثبت شد؛ نمایش حساب هنوز آماده نیست.');else setStatus('سفارش ثبت شد؛ نمایش حساب را تازه کنید.','warning')}
   return d;
 }
 function renderPendingIntent(message=''){
   const pending=pendingIntent();if(!pending)return;
   const committed=pending.phase==='committed',blocked=pending.phase==='blocked';
   const text=message||(committed?'سفارش ثبت شده است؛ حساب میز باید بازخوانی شود.':'نتیجه ثبت قبلی هنوز مشخص نیست. تا دریافت رسید، سفارش تازه ارسال نمی‌شود.');
   host.innerHTML=`<section class="sc-order-workspace"><div class="sc-alert sc-alert--warning" role="status" data-order-status>${esc(text)}</div><button class="sc-button" type="button" data-order-intent-recover ${blocked?'disabled':''}>${committed?'بازخوانی حساب':'پیگیری همان ثبت'}</button> <button class="sc-button sc-button--secondary" type="button" data-order-intent-exit>بازگشت به سالن</button></section>`;
   host.querySelector('[data-order-intent-exit]')?.addEventListener('click',()=>{if(!busy)onExit({tableId,reason:'intent_pending'})});
   host.querySelector('[data-order-intent-recover]')?.addEventListener('click',async()=>{
     if(busy)return;const id=Number(tableId);setBusy(true);
     try{const result=await transport.recoverFinalization(id,true);if(result&&Number(tableId)===id)await finishFinalized(result,id)}
     catch(e){if(Number(tableId)!==id)return;if(e.order_intent_rejected){setBusy(false);await loadDraft();setStatus(e.message,'warning')}else renderPendingIntent(e.message)}
     finally{setBusy(false)}
   });
 }
 async function finalize(){
   if(busy||pendingIntent()||!cart.size||conflict||!canMutate())return;
   const finishedTable=Number(tableId);setBusy(true);setStatus('در حال ثبت سفارش…');
   try{
     let d;
     if(transport&&typeof transport.finalizeAtomic==='function'){
       const payload=savePayload();
       d=await transport.finalizeAtomic(payload);
     }else{
       const saved=await postAction(savePayload());draft=saved.draft||draft;if(!draft?.id)throw new Error('ثبت موقت معتبر نیست.');
       d=await postAction({action:'draft_finalize',draft_id:draft.id,expected_version:draft.version});
     }
     return await finishFinalized(d,finishedTable);
   }catch(e){if(e.order_intent_competing)showConflict(e);else if(pendingIntent())renderPendingIntent(e.message);else if(isConflict(e))showConflict(e);else setStatus(e.message,'danger');throw e}
   finally{setBusy(false)}
 }
 async function cancelDraft(){if(busy||pendingIntent()||!canMutate())return;const requestedTable=Number(tableId),requestSequence=draftLoadSequence,target=draft,hasDraft=Boolean(target),title=hasDraft?'لغو ثبت موقت':'پاک کردن سفارش',message=hasDraft?'ثبت موقت ذخیره‌شده و اقلام فعلی این میز پاک شوند؟':'همه اقلام فعلی از سبد پاک شوند؟';const ok=await SoknaUI.confirm(title,message,true);if(!ok||busy||pendingIntent()||!canMutate()||Number(tableId)!==requestedTable||draftLoadSequence!==requestSequence||draft!==target)return;const isCurrent=()=>Number(tableId)===requestedTable&&draftLoadSequence===requestSequence;setBusy(true);try{if(target)await postAction(cancelPayload(target));if(!isCurrent())return;clearDeviceDraft();cart.clear();selectionHistory=[];draft=null;selectedItem='';serviceEditorItemId=0;noteEditorKey='';noteDraft='';orderNote='';orderNoteOpen=false;dirty=false;conflict=null;renderOrder();setStatus(hasDraft?'ثبت موقت لغو شد.':'سبد پاک شد.','success')}catch(e){if(!isCurrent())return;if(isConflict(e))showConflict(e);else setStatus(e.message,'danger')}finally{if(isCurrent())setBusy(false)}}
 async function load(){setBusy(true);host.innerHTML='<div class="sc-order-loading">در حال دریافت میزها و منو…</div>';try{workspace=await getAction('workspace');normalizeGroupSelection(true);if(tableId&&!workspace.tables.some(t=>Number(t.id)===tableId))tableId=0;if(tableId){renderOrder();await loadDraft()}else renderPicker()}catch(e){host.innerHTML=`<div class="sc-alert sc-alert--danger">${esc(e.message)}</div>`}finally{setBusy(false)}}
 const resetForTable=id=>{if(busy&&pendingIntent())throw new Error('نتیجه ثبت قبلی هنوز مشخص نیست.');draftLoadSequence++;setBusy(false);tableId=Number(id||0);mobilePane='menu';cart.clear();selectionHistory=[];draft=null;groupId=readLastMenu();category='all';query='';selectedItem='';serviceEditorItemId=0;noteEditorKey='';noteDraft='';orderNote='';orderNoteOpen=false;dirty=false;conflict=null;draftSaved=false;normalizeGroupSelection(true)};
 const controller={load,requestBack:async()=>{
   if(mobilePane==='cart'&&window.matchMedia?.('(max-width:820px)').matches){setMobilePane('menu');return 'menu'}
   if(!(await guardLeave('exit')))return false;
   await Promise.resolve(onExit({tableId,reason:'back'}));return 'exit';
 },setEntryContext:ctx=>{entryContext={...entryContext,...(ctx||{})}},open:async(id,ctx={})=>{entryContext={...entryContext,...(ctx||{})};resetForTable(id);await load()},setTable:async id=>{resetForTable(id);if(tableId){renderOrder();await loadDraft()}else renderPicker()},getTableId:()=>tableId};
 load();return controller;
}
window.SoknaOrderWorkspace={mount};
})();
