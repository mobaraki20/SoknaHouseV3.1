(()=>{'use strict';
const root=document.querySelector('[data-preparation-workspace]');if(!root)return;
const runtime=window.SoknaStaffRuntime||null,adapter=runtime?.adapter?.('preparation')||null;
const appPath=v=>(runtime?.appPath?runtime.appPath(v):(window.SoknaURL?.path?window.SoknaURL.path(v):(window.SoknaAssets?.path?window.SoknaAssets.path(v):v)));
const api=root.dataset.api||appPath('/waiter/api.php');
const csrf=root.dataset.csrf||'',status=root.querySelector('[data-status]'),summary=root.querySelector('[data-preparation-summary]');
const L=window.SoknaLocale||{time:v=>'—',integer:v=>new Intl.NumberFormat('fa-IR').format(Number(v||0)),humanDigits:v=>String(v??''),localWallAgeMinutes:()=>null};
const make=(tag,value,cls)=>{const el=document.createElement(tag);if(value!==undefined)el.textContent=value;if(cls)el.className=cls;return el};
const toast=(m,tone='success',title='')=>window.SoknaUI?.toast?.(m,{tone,title});
const setStatus=(m,t='neutral')=>{if(!status)return;const text=String(m||'');status.textContent=text;status.hidden=!text;status.className='sc-alert'+(t==='danger'?' sc-alert--danger':t==='warning'?' sc-alert--warning':'')};
const actionError=(err,title='عملیات انجام نشد')=>{setStatus('');toast(err?.message||'عملیات انجام نشد.','danger',title)};
const ageMinutes=value=>{const n=typeof L.localWallAgeMinutes==='function'?L.localWallAgeMinutes(value):null;if(Number.isFinite(n))return Number(n);const raw=String(value||'').trim();if(!raw)return null;const d=new Date(raw.includes('T')?raw:raw.replace(' ','T')+'Z');if(Number.isNaN(d.getTime()))return null;return Math.max(0,Math.floor((Date.now()-d.getTime())/60000))};
const ageCopy=value=>{const mins=ageMinutes(value);if(mins===null)return '';if(mins<1)return 'همین حالا';if(mins<60)return `${L.integer(mins)} دقیقه انتظار`;const h=Math.floor(mins/60),m=mins%60;return `${L.integer(h)} ساعت${m?` و ${L.integer(m)} دقیقه`:''} انتظار`};
let stale=false,lastSyncAt='',lastSuccessfulRead=null;let preparationTab='pending',areaFilter='all',lastPreparationData=null;
async function fetchJson(url,opt={}){if(runtime?.json)return runtime.json(url,opt);const r=await fetch(url,{credentials:'same-origin',cache:'no-store',headers:{Accept:'application/json','Content-Type':'application/json',...(opt.headers||{})},...opt});let d=null;try{d=await r.json()}catch{}if(!r.ok||!d||typeof d!=='object'||d.success===false||d.ok===false)throw new Error(d?.message||'پاسخ معتبر صف دریافت نشد.');return d}
function validPreparationData(data){if(!data||typeof data!=='object'||Array.isArray(data)||data.success===false||data.ok===false||!Array.isArray(data.orders)||!data.permissions||typeof data.permissions!=='object'||Array.isArray(data.permissions)||!Array.isArray(data.permissions.visible_preparation_areas))throw new Error('پاسخ معتبر صف دریافت نشد.');return data}
async function loadData(){if(adapter?.load){const data=validPreparationData(await adapter.load({root}));const nextStale=adapter.isStale?.()===true,nextSync=String(adapter.lastSync?.()||'');return {data,nextStale,nextSync,meta:adapter.meta?.()||{stale:nextStale,last_sync_at:nextSync,connectivity:null}}}return {data:validPreparationData(await fetchJson(api)),nextStale:false,nextSync:'',meta:null}}
function acceptPreparationRead(result){stale=result.nextStale;lastSyncAt=result.nextSync;root.dataset.stale=stale?'1':'0';if(result.meta)runtime?.emitMeta?.('preparation',result.meta);return result.data}
async function mutate(payload){if(adapter?.mutate)return adapter.mutate(payload,{root});return fetchJson(api,{method:'POST',body:JSON.stringify({...payload,csrf_token:csrf})})}
// A stale polling response must never repaint "گرفتم" while an operation is being
// committed. The server remains authoritative for concurrent operators; this lock
// prevents duplicate client submission and revalidates after a competing claim.
let preparationMutationGeneration=0,preparationMutationsInFlight=0,preparationRefreshDeferred=false;
const preparationPendingActions=new Set();
async function preparationAction(key,payload,button,errorTitle,allowManager=false){
 if(preparationMutationsInFlight||preparationPendingActions.has(key))return;
 if(stale||(!allowManager&&typeof canMutate==='function'&&!canMutate()))return;
 preparationPendingActions.add(key);preparationMutationsInFlight++;preparationMutationGeneration++;preparationRenderedKey=null;
 button.disabled=true;
 root.querySelectorAll('[data-preparation-action]').forEach(b=>{b.disabled=true});
 try{await mutate(payload)}catch(e){actionError(e,errorTitle)}finally{
   preparationPendingActions.delete(key);preparationMutationsInFlight--;
   // A failed mutation may mean another operator already claimed/acknowledged it.
   // Refresh from the server rather than restoring the out-of-date button.
   preparationRefreshDeferred=false;
   await load();
 }
}
async function claim(orderId,area,button){return preparationAction('claim:'+String(orderId)+':'+String(area),{action:adapter?.normalizeAction?.('claim')||'claim',order_id:orderId,area},button,'دریافت سفارش انجام نشد')}
async function acknowledge(adjustmentId,button){return preparationAction('ack:'+String(adjustmentId),{action:'ack_adjustment',adjustment_id:adjustmentId},button,'تأیید اصلاح انجام نشد')}
function serviceLabel(v){return String(v||'dine_in')==='takeaway'?'بیرون‌بر':'داخل کافه'}
function adjustmentCopy(a){const delta=Number(a.delta_quantity||0),parts=[];if(delta!==0)parts.push(`${L.integer(a.from_quantity||0)} ← ${L.integer(a.to_quantity||0)}${delta>0?` · ${L.integer(delta)} عدد اضافه`:` · ${L.integer(Math.abs(delta))} عدد کم`}`);const fd=a.from_fulfillment_quantities||null,td=a.to_fulfillment_quantities||null,hasDistribution=fd&&td&&(Number(fd.dine_in||0)!==Number(td.dine_in||0)||Number(fd.takeaway||0)!==Number(td.takeaway||0));if(hasDistribution)parts.push(`داخل کافه ${L.integer(fd.dine_in||0)} ← ${L.integer(td.dine_in||0)} · بیرون‌بر ${L.integer(fd.takeaway||0)} ← ${L.integer(td.takeaway||0)}`);else if(a.from_fulfillment_mode&&a.to_fulfillment_mode&&a.from_fulfillment_mode!==a.to_fulfillment_mode)parts.push(`${serviceLabel(a.from_fulfillment_mode)} ← ${serviceLabel(a.to_fulfillment_mode)}`);if(String(a.from_item_note||'')!==String(a.to_item_note||''))parts.push('یادداشت آماده‌سازی تغییر کرد');return `${a.item_name}: ${parts.join(' · ')||'اصلاح سفارش'}`}
function adjustmentHint(a){if(a.inventory_effect==='preserve_consumption_after_claim')return 'کاهش بعد از دریافت سفارش ثبت شده؛ مصرف قبلی موجودی خودکار برنگشته است.';if(Number(a.delta_quantity||0)>0)return 'مقدار اضافه را آماده کن و سپس این اصلاح را تأیید کن.';if(a.adjustment_kind==='fulfillment'||a.adjustment_kind==='note'||a.adjustment_kind==='combined')return 'تغییر آماده‌سازی را بررسی کن و سپس اصلاح را تأیید کن.';return 'اصلاح تعداد را بررسی و تأیید کن.'}
const areaNeedsAction=area=>Boolean((area.adjustments||[]).length)||!Boolean(area.claim&&area.claim.current);
const isCancelled=order=>order.status==='cancelled';
const orderNeedsAction=order=>!isCancelled(order)&&(order.adjustment_only?(order.areas||[]).some(a=>(a.adjustments||[]).length>0):(order.areas||[]).some(areaNeedsAction));
// Tab counts describe visible orders. The summary separately counts only orders
// actionable by this actor; read-only monitors therefore report zero.
let carryoverDialogOpen=false;
async function closeOldOrderFollowups(orderId,button){
  const eligible=()=>lastPreparationData?.permissions?.can_manage_carryover&&!stale&&!preparationMutationsInFlight&&(lastPreparationData.orders||[]).find(o=>Number(o.id)===Number(orderId)&&o.adjustment_only&&o.account_closed===true&&orderNeedsAction(o));
  const order=eligible();if(!order||carryoverDialogOpen)return;
  carryoverDialogOpen=true;
  try{
    const reason=await SoknaUI.prompt('بستن پیگیری سفارش قدیمی',{message:`${order.table_name||''} · سفارش ${L.integer(order.order_number)}. این کار فقط پیگیری اصلاحات را می‌بندد؛ تأیید آماده‌سازی یا تأیید به نام کارکنان ثبت نمی‌شود.`,label:'دلیل بستن پیگیری',maxLength:300,required:true});
    if(reason===null||!String(reason).trim()||!eligible())return;
    await preparationAction('close-old:'+orderId,{action:'close_old_followups',order_id:orderId,reason:String(reason).trim()},button,'بستن پیگیری قدیمی انجام نشد',true);
  }finally{carryoverDialogOpen=false}
}
function renderSummary(orders){if(!summary)return;summary.replaceChildren();summary.hidden=false;const label=lastSuccessfulRead?new Intl.DateTimeFormat('fa-IR',{hour:'2-digit',minute:'2-digit',second:'2-digit',timeZone:'Asia/Tehran'}).format(lastSuccessfulRead):'—';summary.append(make('small',`آخرین دریافت موفق: ${label}${stale?' · داده‌ها قدیمی‌اند':''}`,'sc-muted'));const count=orders.filter(o=>!isCancelled(o)&&(o.areas||[]).some(a=>a.actionable===true&&(o.adjustment_only?(a.adjustments||[]).length>0:areaNeedsAction(a)))).length;const own=make('small',stale?'قابل اقدام برای شما: —':`قابل اقدام برای شما: ${L.integer(count)}`,'sc-muted');own.dataset.preparationActionableCount=stale?'':String(count);summary.append(own)}
function renderOrder(order,monitor,canManageCarryover=false){const card=document.createElement('article');card.className='sc-preparation-order'+(orderNeedsAction(order)?' is-attention':' is-handled');card.dataset.preparationState=orderNeedsAction(order)?'attention':'handled';card.dataset.preparationOrder=String(order.id);const head=make('header',undefined,'sc-preparation-order__head'),copy=make('div',undefined,'sc-preparation-order__copy');copy.append(make('h3',`${L.humanDigits?L.humanDigits(order.table_name):order.table_name} · سفارش ${L.integer(order.order_number)}`));const meta=make('div',undefined,'sc-preparation-order__meta');meta.append(make('span',L.time?L.time(order.created_at):String(order.created_at||'')));if(order.adjustment_only)meta.append(make('span','اصلاح باقی‌مانده از روز کاری '+(L.date?L.date(order.business_date):L.humanDigits(order.business_date)),'sc-badge sc-badge--warning'));const age=orderNeedsAction(order)?ageCopy(order.created_at):'';if(age){const clock=make('span',age,'sc-preparation-age');clock.dataset.preparationAge=String(order.created_at||'');meta.append(clock);}if(order.adjustment_only&&canManageCarryover){if(order.account_closed===true){const close=make('button','بستن پیگیری بدون تأیید','sc-button sc-button--secondary');close.type='button';close.dataset.preparationAction='close-old:'+String(order.id);close.disabled=stale||preparationMutationsInFlight;close.addEventListener('click',()=>closeOldOrderFollowups(Number(order.id),close));meta.append(close)}else{meta.append(make('small','حساب هنوز بسته نشده؛ پیگیری باز می‌ماند.','sc-muted'))}}copy.append(meta);head.append(copy);card.append(head);const areas=make('div',undefined,'sc-preparation-order__areas');for(const area of order.areas||[]){const adjustments=Array.isArray(area.adjustments)?area.adjustments.slice().sort((a,b)=>Number(a.id||0)-Number(b.id||0)):[],box=make('section',undefined,'sc-preparation-area'+(areaNeedsAction(area)?' is-attention':' is-handled')),ah=make('div',undefined,'sc-preparation-area__head');ah.append(make('strong',area.label||({kitchen:'آشپزخانه',bar:'بار'}[area.area]||area.area||'بخش')));const current=Boolean(area.claim&&area.claim.current),claimState=adjustments.length?`${L.integer(adjustments.length)} اصلاح منتظر تأیید`:(current?(area.claim.claimed_by?`گرفته‌شده توسط ${area.claim.claimed_by}`:'دریافت‌شده'):'نیازمند دریافت');ah.append(make('span',claimState,adjustments.length?'sc-badge sc-badge--warning':(current?'sc-badge sc-badge--success':'sc-badge sc-badge--warning')));box.dataset.preparationArea=String(area.area);box.append(ah);for(const [adjustmentIndex,a] of adjustments.entries()){const note=make('div',undefined,'sc-preparation-adjustment');note.append(make('strong',adjustmentCopy(a)));note.append(make('small',adjustmentHint(a)));if(adjustmentIndex>0)note.append(make('small','پس از تأیید اصلاح قبلی قابل تأیید است.'));if(adjustmentIndex===0&&area.actionable&&!monitor&&!stale&&!preparationMutationsInFlight){const b=make('button','اصلاح را دیدم','sc-button sc-button--secondary');b.type='button';b.dataset.preparationAction='ack:'+String(a.id);b.addEventListener('click',()=>acknowledge(Number(a.id),b));note.append(b)}box.append(note)}if(order.adjustment_only){areas.append(box);continue}const hasItemNotes=(area.items||[]).some(item=>Boolean(item.fulfillment_mode)||String(item.item_note||'').trim()!=='');const items=make('div',undefined,'sc-preparation-items'+(hasItemNotes?'':' sc-preparation-items--no-notes'));const columns=make('div',undefined,'sc-preparation-items__head');columns.append(make('span','آیتم'),make('span','تعداد'));if(hasItemNotes)columns.append(make('span','نوع سرو / توضیح'));items.append(columns);for(const item of area.items||[]){const row=make('div',undefined,'sc-preparation-item'),name=make('strong',item.item_name||'—'),qty=make('b',L.integer(item.quantity||0),'sc-preparation-item__qty'),note=make('small',[item.fulfillment_mode?serviceLabel(item.fulfillment_mode):'',String(item.item_note||'').trim()].filter(Boolean).join(' · '),'sc-preparation-item__note');row.append(name,qty);if(hasItemNotes)row.append(note);items.append(row)}box.append(items);if(area.actionable&&!monitor&&!adjustments.length&&!current&&!stale&&!preparationMutationsInFlight){const b=make('button','گرفتم','sc-button');b.type='button';b.dataset.preparationAction='claim:'+String(order.id)+':'+String(area.area);b.addEventListener('click',()=>claim(order.id,area.area,b));box.append(b)}areas.append(box)}card.append(areas);return card}
function groupBlock(_title,_copy,orders,monitor,kind,canManageCarryover=false){
 const section=make('section',undefined,'sc-preparation-group sc-preparation-group--'+kind);
 const list=make('div',undefined,'sc-preparation-group__list');
 for(const order of orders)list.append(renderOrder(order,monitor,canManageCarryover));
 section.append(list);return section;
}
function render(data){
 const wrap=root.querySelector('[data-preparation-list]');if(!wrap)return;
 const focusTab=root.contains(document.activeElement)?document.activeElement?.closest?.('[role="tab"]')?.dataset.preparationTab:null;
 const focusedAction=root.contains(document.activeElement)?document.activeElement?.closest?.('[data-preparation-action]')?.dataset.preparationAction:null;
 const focusedFilter=document.activeElement?.matches('[data-preparation-area-filter]')&&root.contains(document.activeElement);const previousScroll=wrap.scrollTop;
 lastPreparationData=data;wrap.replaceChildren();
 const allowed=Array.isArray(data.permissions?.visible_preparation_areas)?data.permissions.visible_preparation_areas:[];const filterable=allowed.includes('bar')&&allowed.includes('kitchen');if(!filterable)areaFilter='all';const allOrders=Array.isArray(data.orders)?data.orders:[],orders=areaFilter==='all'?allOrders:allOrders.map(o=>({...o,areas:(o.areas||[]).filter(a=>a.area===areaFilter)})).filter(o=>o.areas.length),monitor=data.permissions?.monitor_only===true,canManageCarryover=data.permissions?.can_manage_carryover===true;
 renderSummary(orders);
 const chronological=(a,b)=>String(b.created_at||'').localeCompare(String(a.created_at||''))||Number(b.id||0)-Number(a.id||0);const carryover=orders.filter(o=>o.adjustment_only&&orderNeedsAction(o)).sort(chronological),pending=orders.filter(o=>!o.adjustment_only&&orderNeedsAction(o)).sort(chronological),received=orders.filter(o=>!isCancelled(o)&&!o.adjustment_only&&!orderNeedsAction(o)).sort(chronological);
 const tabsBar=make('div',undefined,'sc-toolbar sc-local-nav sc-preparation-nav');
 const tabs=make('div',undefined,'sc-tabs sc-preparation-tabs');tabs.setAttribute('role','tablist');tabs.setAttribute('aria-label','وضعیت سفارش‌های آماده‌سازی');
 const tabRows=[['pending','در انتظار',pending],...(carryover.length?[['carryover','روزهای قبل',carryover]]:[]),['received','دریافت‌شده',received]];if(!tabRows.some(row=>row[0]===preparationTab))preparationTab='pending';for(const [key,label,rows] of tabRows){
  const button=make('button',undefined,'sc-tab sc-preparation-tab'+(preparationTab===key?' is-current':''));button.type='button';button.setAttribute('role','tab');button.setAttribute('aria-selected',preparationTab===key?'true':'false');button.setAttribute('tabindex',preparationTab===key?'0':'-1');button.dataset.preparationTab=key;button.id='sc-preparation-tab-'+key;button.setAttribute('aria-controls','sc-preparation-active-panel');button.append(make('span',label),make('b',L.integer(rows.length)));
  button.addEventListener('click',()=>{preparationTab=key;render(lastPreparationData);root.querySelector(`[data-preparation-tab="${key}"]`)?.focus({preventScroll:true})});
  button.addEventListener('keydown',e=>{if(!['ArrowRight','ArrowLeft','Home','End'].includes(e.key))return;
    e.preventDefault();const keys=tabRows.map(row=>row[0]),index=keys.indexOf(preparationTab),next=e.key==='Home'?keys[0]:e.key==='End'?keys[keys.length-1]:keys[(index+(e.key==='ArrowRight'?1:-1)+keys.length)%keys.length];
    preparationTab=next;render(lastPreparationData);root.querySelector(`[data-preparation-tab="${next}"]`)?.focus({preventScroll:true});
  });tabs.append(button);
 }
 tabsBar.append(tabs);if(filterable){const label=make('label',undefined,'sc-preparation-area-filter');label.append(make('span','بخش','sc-muted'));const select=make('select',undefined,'sc-control');select.setAttribute('aria-label','فیلتر نمایشی بخش آماده‌سازی');select.dataset.preparationAreaFilter='';for(const [v,t] of [['all','همه بخش‌ها'],['bar','بار'],['kitchen','آشپزخانه']]){const opt=make('option',t);opt.value=v;select.append(opt)}select.value=areaFilter;select.addEventListener('change',()=>{areaFilter=select.value;render(lastPreparationData);root.querySelector('[data-preparation-area-filter]')?.focus({preventScroll:true})});label.append(select);tabsBar.append(label)}if(summary)tabsBar.append(summary);wrap.append(tabsBar);
 const allNotices=Array.isArray(data.cancellations)?data.cancellations:[],cancelled=allNotices.map(o=>({...o,areas:(o.areas||[]).filter(a=>allowed.includes(a.area)&&(areaFilter==='all'||a.area===areaFilter))})).filter(o=>o.areas.length).sort((a,b)=>String(b.cancelled_at||'').localeCompare(String(a.cancelled_at||''))||Number(b.id||0)-Number(a.id||0));
 if(cancelled.length){const notices=make('section',undefined,'sc-preparation-group');notices.dataset.preparationCancellations='';notices.setAttribute('aria-label','لغوهای روز کاری');
  for(const o of cancelled){const notice=make('div',undefined,'sc-alert sc-alert--danger');notice.dataset.preparationCancelled=String(o.id);notice.append(make('strong',`لغو کل سفارش ${L.integer(o.order_number)} · ${L.humanDigits?L.humanDigits(o.table_name):o.table_name}`),make('div',`آماده نکنید · ${(o.areas||[]).map(a=>a.label||a.area).join('، ')} · ${L.time?L.time(o.cancelled_at):L.humanDigits(o.cancelled_at||'')}`));notices.append(notice)}wrap.append(notices);
 }
 const visible=preparationTab==='received'?received:(preparationTab==='carryover'?carryover:pending);
 const panel=make('div',undefined,'sc-preparation-tab-panel');panel.id='sc-preparation-active-panel';panel.setAttribute('role','tabpanel');panel.setAttribute('aria-labelledby','sc-preparation-tab-'+preparationTab);
 if(visible.length){const title=preparationTab==='carryover'?'پیگیری‌های باقی‌مانده از روزهای قبل':(preparationTab==='pending'?'در انتظار دریافت':'دریافت‌شده امروز'),copy=preparationTab==='carryover'?'اصلاحات سفارش‌های مختومه روزهای قبل؛ مدیر می‌تواند پیگیری را بدون ثبت تأیید آماده‌سازی ببندد.':(preparationTab==='pending'?'سفارش‌های امروز که هنوز دریافت نشده‌اند یا اصلاح تأییدنشده دارند.':'سوابق دریافت‌شده؛ بدون شلوغ‌کردن صف اصلی.');panel.append(groupBlock(title,copy,visible,monitor,preparationTab==='pending'?'active':(preparationTab==='carryover'?'carryover':'handled'),canManageCarryover))}
 else panel.append(make('div',preparationTab==='carryover'?'موردی از روزهای قبل باقی نمانده است.':(preparationTab==='pending'?'سفارش منتظر دریافت وجود ندارد.':'هنوز سفارشی دریافت نشده است.'),'sc-empty sc-preparation-empty'));
 wrap.append(panel);wrap.scrollTop=previousScroll;if(focusedFilter)root.querySelector('[data-preparation-area-filter]')?.focus({preventScroll:true});if(focusTab)root.querySelector(`[data-preparation-tab="${focusTab}"]`)?.focus({preventScroll:true});if(focusedAction)Array.from(root.querySelectorAll('[data-preparation-action]')).find(el=>el.dataset.preparationAction===focusedAction&&!el.disabled)?.focus({preventScroll:true});
 if(stale)setStatus('اطلاعات راه‌دور قدیمی است؛ تا تازه‌شدن ارتباط، اقدام‌های آماده‌سازی غیرفعال‌اند.','warning');else if(monitor)setStatus('حالت پایش: مشاهده مجاز است، اقدام عملیاتی برای این حساب فعال نیست.');else setStatus('');
}
// Polling is suspended while a mutation is pending and responses from the
// previous generation are discarded even if they finish out of order.
let preparationLoading=null,preparationRefreshQueued=false,preparationRenderedKey=null;
function preparationReadKey(data){return JSON.stringify([data.orders,data.cancellations||[],data.permissions,stale,typeof canMutate==='function'?canMutate():!stale]);}
function refreshPreparationClocks(data){const all=data.orders||[],orders=areaFilter==='all'?all:all.map(o=>({...o,areas:(o.areas||[]).filter(a=>a.area===areaFilter)})).filter(o=>o.areas.length);renderSummary(orders);root.querySelectorAll('[data-preparation-age]').forEach(n=>{n.textContent=ageCopy(n.dataset.preparationAge)})}
function acceptPreparationRender(data){const key=preparationReadKey(data);if(key===preparationRenderedKey){refreshPreparationClocks(data);return;}render(data);preparationRenderedKey=key;}
function pollPreparation(){if(document.hidden||root.closest('[hidden]')||preparationLoading||preparationMutationsInFlight)return;void load();}
async function load(){
 if(preparationMutationsInFlight){preparationRefreshDeferred=true;return}
 if(preparationLoading){preparationRefreshQueued=true;return preparationLoading}
 // This fresh read fulfills any queued request from before it started.
 preparationRefreshQueued=false;preparationRefreshDeferred=false;
 const requestedGeneration=preparationMutationGeneration;
 preparationLoading=(async()=>{
   root.setAttribute('aria-busy','true');
   try{
     const result=await loadData();
     if(requestedGeneration!==preparationMutationGeneration||preparationMutationsInFlight){preparationRefreshQueued=true;return}
     const data=acceptPreparationRead(result);
     if(!stale)lastSuccessfulRead=new Date();acceptPreparationRender(data)
   }catch(e){
     if(requestedGeneration===preparationMutationGeneration&&!preparationMutationsInFlight){stale=true;preparationRenderedKey=null;root.dataset.stale='1';renderSummary([]);root.querySelectorAll('[data-preparation-action]').forEach(b=>b.disabled=true);setStatus(e.message+'؛ اطلاعات قبلی است و اقدام تا دریافت موفق متوقف شد.','danger');}
     else preparationRefreshQueued=true;
   }finally{root.removeAttribute('aria-busy')}
 })();
 try{await preparationLoading}finally{
   preparationLoading=null;
   if(!preparationMutationsInFlight&&(preparationRefreshQueued||preparationRefreshDeferred)){
     preparationRefreshQueued=false;preparationRefreshDeferred=false;void load();
   }
 }
}
root.querySelector('[data-refresh]')?.addEventListener('click',()=>load());
const apiObject={load,activate:load,mode:()=>String(adapter?.host||document.body?.dataset.staffUiMode||'local'),isStale:()=>stale};window.SoknaStaffPreparation=apiObject;
if(root.dataset.autoLoad!=='0')load();
const timer=setInterval(pollPreparation,8000);window.addEventListener('beforeunload',()=>clearInterval(timer));
})();
