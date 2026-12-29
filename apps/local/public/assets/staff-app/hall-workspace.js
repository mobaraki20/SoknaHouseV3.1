(()=>{'use strict';
const root=document.querySelector('[data-operator-workspace]');if(!root)return;
const transport=window.SoknaStaffRuntime?.adapter?.('hall')||window.SoknaHallTransport||null,autoLoad=root.dataset.autoLoad!=='0';
const appPath=v=>(window.SoknaURL?.path?window.SoknaURL.path(v):v),assetPath=v=>(window.SoknaAssets?.path?window.SoknaAssets.path(v):appPath(v)),api=root.dataset.api||appPath('/operator/api.php'),orderApi=root.dataset.orderApi||appPath('/staff/api.php'),financeApi=root.dataset.financeApi||appPath('/finance/api.php'),subscriberApi=root.dataset.subscriberApi||appPath('/subscribers/api.php'),csrf=root.dataset.csrf||'',canOrder=root.dataset.canOrder==='1',canCashier=root.dataset.canCashier==='1',canSupervise=root.dataset.canSupervise==='1',canAdmin=root.dataset.canAdmin==='1',featureTableMove=root.dataset.featureTableMove!=='0',featureCommittedAdjust=root.dataset.featureCommittedAdjust!=='0',featureReprint=root.dataset.featureReprint!=='0',featureDiscount=root.dataset.featureDiscount!=='0',featureSettlement=root.dataset.featureSettlement!=='0',featureWaiterResponse=root.dataset.featureWaiterResponse!=='0';
const mutationsAllowed=()=>!transport?.canMutate||transport.canMutate();
// A refreshed card is a new button. Serialize actions by immutable call ID, not by DOM button.
const waiterActionFlights=new Map();
const pendingOrderActionFlights=new Map();
// Transfer is committed in Local before Public's read model catches up.
let tableMovePending=null;
let tableMoveUncertainSessionId=0;
let tableMoveUncertainTransfer=null;
let tableMoveSubmitting=false;
// A committed move can outlive a Public projection refresh or a page reload.
// Store table/session IDs only (no account contents) and scope to this API endpoint.
const tableMoveStorageKey='sokna.hall.move-state.v1:'+api;
const validMoveState=v=>v&&typeof v==='object'&&['committed','unknown'].includes(v.phase)&&
 [v.sourceTableId,v.targetTableId].every(n=>Number.isSafeInteger(n)&&n>0)&&
 Number.isSafeInteger(v.sourceSessionId)&&v.sourceSessionId>=0&&
 (v.sourceSessionId>0||(Number.isSafeInteger(v.sourceDraftId)&&v.sourceDraftId>0))&&
 v.sourceTableId!==v.targetTableId&&Number.isSafeInteger(v.savedAt)&&v.savedAt>0&&
 typeof v.requestId==='string'&&/^hall-move-[a-zA-Z0-9-]{8,90}$/.test(v.requestId)&&
 (v.phase!=='committed'||(v.sourceSessionId>0?
   (Number.isSafeInteger(v.newSessionId)&&v.newSessionId>0):
   (v.newSessionId===0&&v.movedDraftId===v.sourceDraftId)));
const storeMoveState=v=>{try{if(v)localStorage.setItem(tableMoveStorageKey,JSON.stringify(v));else localStorage.removeItem(tableMoveStorageKey)}catch{}};
const readMoveState=()=>{try{const raw=localStorage.getItem(tableMoveStorageKey);if(!raw)return null;const saved=JSON.parse(raw);if(validMoveState(saved)&&Date.now()-saved.savedAt>=0&&Date.now()-saved.savedAt<86400000)return saved;localStorage.removeItem(tableMoveStorageKey)}catch{}return null};
const applyMoveState=v=>{tableMovePending=v?.phase==='committed'?v:null;tableMoveUncertainTransfer=v?.phase==='unknown'?v:null;tableMoveUncertainSessionId=tableMoveUncertainTransfer?.sourceSessionId||0};
const rememberMoveState=v=>{applyMoveState(v);storeMoveState(v)};
applyMoveState(readMoveState());

document.addEventListener('sokna:staff-mutation-readiness',()=>{syncHallFreshnessStatus();renderAttention()});
const L=window.SoknaLocale||{time:v=>'—',integer:v=>new Intl.NumberFormat('fa-IR').format(Number(v||0)),moneyNumber:v=>new Intl.NumberFormat('fa-IR').format(Number(v||0)),money:v=>`${new Intl.NumberFormat('fa-IR').format(Number(v||0))} تومان`,humanDigits:v=>String(v??'').replace(/\d/g,d=>'۰۱۲۳۴۵۶۷۸۹'[Number(d)])},moneyNumber=v=>L.moneyNumber?L.moneyNumber(v):L.integer(v),money=v=>L.money(v),finalMoney=v=>L.money(v),payableMoney=v=>window.SoknaFinalAmountCurrency?.format(v,root.dataset.finalAmountRial==='1')??(root.dataset.finalAmountRial==='1'?'—':finalMoney(v)),human=v=>L.humanDigits?L.humanDigits(v):String(v??'').replace(/\d/g,d=>'۰۱۲۳۴۵۶۷۸۹'[Number(d)]);
const numericValue=v=>{if(typeof L.numericValue==='function')return Number(L.numericValue(v,{decimal:true})||0);const x=String(v??'').replace(/[۰-۹]/g,d=>String('۰۱۲۳۴۵۶۷۸۹'.indexOf(d))).replace(/[٠-٩]/g,d=>String('٠١٢٣٤٥٦٧٨٩'.indexOf(d))).replace(/[^\d.-]/g,'');return Number(x||0)};
const esc=v=>String(v??'').replace(/[&<>"']/g,c=>({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
const uiIcon=name=>`<svg class="sc-ui-icon" aria-hidden="true" focusable="false"><use href="${assetPath('/assets/ui-sprite.svg')}#icon-${name}"></use></svg>`;
const LineUI=window.SoknaOrderLineUI;if(!LineUI)throw new Error('Shared order line UI is unavailable.');
const hallView=root.querySelector('[data-hall-view]'),orderView=root.querySelector('[data-order-view]'),accountPane=root.querySelector('[data-account-pane]'),status=root.querySelector('[data-status]');
const initialParams=new URLSearchParams(location.search),initialView=initialParams.get('view')||'';const pref=(key,fallback)=>{try{return localStorage.getItem(key)||fallback}catch{return fallback}},savePref=(key,value)=>{try{localStorage.setItem(key,value)}catch{}const map={'sokna.hall.sort':'hall_sort','sokna.hall.density':'hall_density'},prefKey=map[key];if(prefKey)document.dispatchEvent(new CustomEvent('sokna:ui-preference-intent',{detail:{key:prefKey,value}}))};let snap=null,zone='all',selectedTableId=Number(initialParams.get('table_id')||0),account=null,financeAccount=null,financeError='',orderController=null,hallScrollTop=0,orderExitTarget=0,orderAcceptance={cafe:true,kitchen:true,bar:true},printQuickPreferences={preparation:true,direct:true,itemized:true,subscriber:true,accommodation:true},accountEditingItemId=0,accountAdjustmentDrafts=new Map(),accountAdjustmentReasons=new Map(),accountAdjustmentNotes=new Map(),accountAdjustmentModes=new Map(),accountServiceDistributionDrafts=new Map(),accountItemNoteDrafts=new Map(),accountEditFeedback=null,accountBillScrollTop=0,totalsMode='all',discountOpen=false,discountDraftType='percent',discountDraftValue='',hallSort=['number','time','priority'].includes(pref('sokna.hall.sort','number'))?pref('sokna.hall.sort','number'):'number',hallDensity=['normal','compact','overview'].includes(pref('sokna.hall.density','normal'))?pref('sokna.hall.density','normal'):'normal',lastHallLoadAt=0,settlementRecoveryBySession=new Map(),lastTableDomSignature='',hallTouchUntil=0,hallTouchRenderTimer=null;
const adjustmentReasons=[['customer','درخواست مشتری'],['entry','اشتباه ثبت'],['quantity','اصلاح تعداد'],['other','سایر']];
const adjustmentReason=id=>String(accountAdjustmentReasons.get(Number(id))||'customer');
const adjustmentReasonLabel=id=>adjustmentReasons.find(([key])=>key===adjustmentReason(id))?.[1]||'درخواست مشتری';
const request=async(url,opt={})=>{if(transport?.request)return transport.request(url,opt,{api,orderApi,financeApi,subscriberApi,csrf});let r;try{r=await fetch(url,{credentials:'same-origin',cache:'no-store',headers:{Accept:'application/json','Content-Type':'application/json',...(opt.headers||{})},...opt})}catch(e){const m=window.SoknaUI?.errorText?.(e,'ارتباط با سامانه برقرار نشد. دوباره تلاش کنید.')||'ارتباط با سامانه برقرار نشد. دوباره تلاش کنید.';if(!m)return {success:false,aborted:true};const failure=new Error(m);if(String(opt.method||'GET').toUpperCase()!=='GET')failure.unknown_outcome=true;throw failure}let j={};try{j=await r.json()}catch{const failure=new Error('پاسخ سامانه قابل خواندن نیست. نتیجه عملیات را بررسی کنید.');if(String(opt.method||'GET').toUpperCase()!=='GET')failure.unknown_outcome=true;throw failure}if(!r.ok||j.success===false){const failure=new Error(j.message||'عملیات انجام نشد.');failure.code=String(j.code||j.error_code||'');failure.http_status=r.status;failure.definitive_response=true;throw failure}return j};
const mutate=p=>{if(transport?.mutate)return transport.mutate(p);return request(api,{method:'POST',body:JSON.stringify({...p,csrf_token:csrf})})};
const financeMutate=p=>{if(transport?.financeMutate)return transport.financeMutate(p);return request(financeApi,{method:'POST',body:JSON.stringify({...p,csrf_token:csrf})})};
const clientRequestId=prefix=>{const c=globalThis.crypto||null;if(c&&typeof c.randomUUID==='function')return `${prefix}-${c.randomUUID()}`;let tail='';if(c&&typeof c.getRandomValues==='function'){const a=new Uint32Array(2);c.getRandomValues(a);tail=Array.from(a,x=>x.toString(16).padStart(8,'0')).join('')}else tail=`${Date.now().toString(36)}${Math.random().toString(36).slice(2,12)}`;return `${prefix}-${tail}`};
const setStatus=(m,t='neutral')=>{status.textContent=m;status.dataset.tone=t;delete status.dataset.hallFreshness;delete status.dataset.orderReadback};
// Keep connection feedback current when the transport changes readiness between polls.
// Do not mask action failures or another explicitly displayed operational message.
function syncHallFreshnessStatus(){
 if(!snap?.remote_stale){if(status.dataset.hallFreshness==='1')setStatus('');return}
 if(status.dataset.hallFreshness!=='1'&&String(status.textContent||'').trim())return;
 setStatus(mutationsAllowed()?'اطلاعات سالن از آخرین همگام‌سازی است؛ نتیجهٔ عملیات هنگام ثبت بررسی می‌شود.':'اطلاعات سالن قدیمی است؛ ثبت تغییرات تا برقراری ارتباط غیرفعال است.','warning');
 status.dataset.hallFreshness='1';
}const toast=(m,tone='success',title='',routine=false)=>window.SoknaUI?.toast?.(m,{tone,title,routine});const actionError=(err,title='عملیات انجام نشد')=>{setStatus('');toast(err?.message||'عملیات انجام نشد.','danger',title)};
const ageMinutes=s=>{const n=typeof L.localWallAgeMinutes==='function'?L.localWallAgeMinutes(s):null;return Number.isFinite(n)?Number(n):null};
const duration=s=>{const mins=ageMinutes(s);return !Number.isFinite(mins)||mins<0?'مدت نامشخص':normalCardDuration(mins)};
const normalCardDuration=mins=>{mins=Math.max(0,Math.round(Number(mins)||0));if(mins<60)return `${L.integer(mins)} دقیقه`;const h=Math.floor(mins/60),m=mins%60;if(h<24)return m?`${L.integer(h)} ساعت و ${L.integer(m)} دقیقه`:`${L.integer(h)} ساعت`;const d=Math.floor(h/24),rh=h%24;return rh?`${L.integer(d)} روز و ${L.integer(rh)} ساعت`:`${L.integer(d)} روز`};
const digitalElapsed=mins=>{mins=Math.max(0,Math.round(Number(mins)||0));const h=Math.floor(mins/60),m=mins%60;return `${L.integer(h)}:${L.integer(String(m).padStart(2,'0'))}`};
const compactCardDuration=mins=>{mins=Math.max(0,Math.round(Number(mins)||0));const h=Math.floor(mins/60);if(h<24)return digitalElapsed(mins);const d=Math.floor(h/24),rh=h%24;return rh?`${L.integer(d)} روز و ${L.integer(rh)} ساعت`:`${L.integer(d)} روز`};
const overviewCardDuration=mins=>{mins=Math.max(0,Math.round(Number(mins)||0));const h=Math.floor(mins/60);if(h<24)return digitalElapsed(mins);return `${L.integer(Math.floor(h/24))} روز`};
const tableCardDuration=t=>{const mins=ageMinutes(t.started_at||t.draft_created_at||t.draft_updated_at);if(!Number.isFinite(mins)||mins<0)return 'مدت نامشخص';return hallDensity==='normal'?normalCardDuration(mins):(hallDensity==='compact'?compactCardDuration(mins):overviewCardDuration(mins))};
const tableStateLabel=(st,density=hallDensity)=>{if(density==='overview'||density==='compact')return st.short||st.label||'';if(st.key==='overdue')return 'طولانی';if(st.key==='aging')return 'توجه';if(st.key==='pending')return st.short||st.label||'';return st.label||''};
const hallClockIcon=()=>`<svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="12" r="8" fill="none" stroke="currentColor" stroke-width="2"/><path d="M12 7v5l3 2" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg>`;

const ago=s=>{const mins=ageMinutes(s);if(mins===null)return '—';if(mins<1)return 'همین حالا';if(mins<60)return `${L.integer(mins)} دقیقه پیش`;const h=Math.floor(mins/60);return `${L.integer(h)} ساعت پیش`};
function zoneOf(t){return String(t.zone_label||'').trim()}
function acceptanceState(a=orderAcceptance){if(!a.cafe)return {key:'off',label:'متوقف',tone:'danger',hint:'ثبت سفارش تازه مهمان متوقف است.'};if(!a.kitchen||!a.bar){const paused=[!a.kitchen?'آشپزخانه':'',!a.bar?'بار':''].filter(Boolean).join(' و ');return {key:'limited',label:'محدود',tone:'warning',hint:`${paused} سفارش تازه نمی‌پذیرد.`}}return {key:'on',label:'فعال',tone:'success',hint:'همه بخش‌ها سفارش تازه می‌پذیرند.'}}
function renderOrderAcceptance(){if(!canSupervise)return;const button=root.querySelector('[data-order-acceptance-open]'),badge=root.querySelector('[data-order-acceptance-badge]');if(!button||!badge)return;const st=acceptanceState();badge.textContent=st.label;badge.dataset.tone=st.tone;badge.className=`sc-badge sc-badge--${st.tone}`;button.title=st.hint;button.dataset.acceptanceState=st.key}
function syncAcceptanceDialogState(dialog=root.querySelector('[data-order-acceptance-dialog]')){if(!dialog)return;const cafe=Boolean(dialog.querySelector('[name="cafe"]')?.checked),children=dialog.querySelector('[data-order-acceptance-children]');children?.classList.toggle('is-paused',!cafe);children?.setAttribute('data-parent-state',cafe?'active':'paused');const note=dialog.querySelector('[data-order-acceptance-note]');if(note)note.textContent=cafe?'می‌توانید پذیرش آشپزخانه و بار را جداگانه تنظیم کنید.':'تنظیم آشپزخانه و بار حفظ می‌شود و پس از فعال‌کردن دوباره سفارش‌گیری اعمال خواهد شد.'}function fillAcceptanceDialog(){const dialog=root.querySelector('[data-order-acceptance-dialog]');if(!dialog)return;for(const scope of ['cafe','kitchen','bar']){const input=dialog.querySelector(`[name="${scope}"]`);if(input)input.checked=Boolean(orderAcceptance[scope])}syncAcceptanceDialogState(dialog);const feedback=dialog.querySelector('[data-order-acceptance-feedback]');if(feedback){feedback.hidden=true;feedback.textContent='';feedback.className='sc-alert'}}
async function saveOrderAcceptance(form){const payload={action:'order_acceptance_update'};for(const scope of ['cafe','kitchen','bar'])payload[scope]=Boolean(form.elements[scope]?.checked);const j=await mutate(payload);orderAcceptance={...orderAcceptance,...(j.order_acceptance||payload)};renderOrderAcceptance();if(snap)snap.order_acceptance={...orderAcceptance};const dialog=root.querySelector('[data-order-acceptance-dialog]');dialog?.close();if(j.public_sync_pending){const id=String(j.public_sync?.support_id||'');toast(`تنظیم در سیستم اصلی کافه ذخیره شد، اما وب عمومی هنوز تأیید نکرده${id?` · کد پیگیری ${id}`:''}. از «اتصال‌ها» وضعیت را بررسی کن.`,'warning','همگام‌سازی وب عمومی عقب است')}else if(j.public_sync?.degraded){toast('پذیرش سفارش در وب عمومی به‌روز شد؛ همگام‌سازی تصاویر ممکن است هنوز در حال تکمیل باشد.','warning','تنظیم ذخیره شد')}else toast('پذیرش سفارش آنلاین در Local و وب عمومی به‌روز شد.','success','',true)}
function filtered(){return (snap?.tables||[]).filter(t=>zone==='all'||zoneOf(t)===zone)}
function tableNumberValue(t){const raw=String(t?.table_number??t?.id??'');const fa=raw.replace(/[۰-۹]/g,d=>String('۰۱۲۳۴۵۶۷۸۹'.indexOf(d))).replace(/[٠-٩]/g,d=>String('٠١٢٣٤٥٦٧٨٩'.indexOf(d))),m=fa.match(/\d+(?:\.\d+)?/);return m?Number(m[0]):Number(t?.id||0)}
// Priority is purely a display preference: it never mutates orders or waiter calls.
function hallPriority(t){const calls=Number(t.active_waiter_count||0),pending=Number(t.pending_order_count||0);if(calls>0)return 0;if(String(t.occupancy_kind||'')==='pending_guest'||pending>0)return 1;if(t.has_draft||Number(t.draft_id||0)>0)return 2;if(tableTimeWarning(t))return 3;return 4}
function sortTables(rows,{open=false}={}){const out=[...rows];if(open&&hallSort==='priority')return out.sort((a,b)=>hallPriority(a)-hallPriority(b)||tableNumberValue(a)-tableNumberValue(b)||Number(a.id||0)-Number(b.id||0));if(open&&hallSort==='time')return out.sort((a,b)=>{const aa=ageMinutes(a.started_at||a.draft_created_at||a.draft_updated_at),bb=ageMinutes(b.started_at||b.draft_created_at||b.draft_updated_at),av=Number.isFinite(aa)?aa:-1,bv=Number.isFinite(bb)?bb:-1;return bv-av||tableNumberValue(a)-tableNumberValue(b)});return out.sort((a,b)=>tableNumberValue(a)-tableNumberValue(b)||Number(a.id||0)-Number(b.id||0))}
function syncHallDisplayControls(){root.dataset.hallDensity=hallDensity;const sort=root.querySelector('[data-hall-sort]');if(sort)sort.value=hallSort;root.querySelectorAll('[data-hall-density]').forEach(b=>{const on=String(b.dataset.hallDensity)===hallDensity;b.classList.toggle('is-active',on);b.setAttribute('aria-pressed',on?'true':'false')})}
function updateUrl(){if(!/^https?:/i.test(String(location.href||'')))return;const u=new URL(location.href);if(selectedTableId)u.searchParams.set('table_id',String(selectedTableId));else u.searchParams.delete('table_id');history.replaceState(history.state,'',u.pathname+u.search+u.hash)}
// R106 mobile-only account overlay and unified Back handling. The desktop rail is unchanged.
const mobileHall=()=>Boolean(window.matchMedia?.('(max-width:820px)').matches);
let mobileView='hall',mobileHandlingBack=false,completedMoveSource=0;
function markMobileStep(view,{replace=false}={}){
  if(!mobileHall()||!/^https?:/i.test(String(location.href||'')))return;
  mobileView=view;
  const state={...(history.state&&typeof history.state==='object'?history.state:{}),soknaHallMobile:view};
  if(replace)history.replaceState(state,'',location.href);else history.pushState(state,'',location.href);
}
function showMobileAccount({record=true}={}){
  if(!mobileHall())return;
  root.classList.add('is-mobile-account-open');
  root.querySelector('.sc-hall-account')?.setAttribute('role','dialog');
  root.querySelector('.sc-hall-account')?.setAttribute('aria-modal','true');
  root.querySelector('.sc-hall-account')?.setAttribute('aria-label','حساب میز انتخاب‌شده');
  if(record&&!mobileHandlingBack)markMobileStep('account');else mobileView='account';
  requestAnimationFrame(()=>accountPane.querySelector('[data-account-close]')?.focus({preventScroll:true}));
}
function hideMobileAccount({record=true}={}){
  root.classList.remove('is-mobile-account-open');
  root.querySelector('.sc-hall-account')?.removeAttribute('aria-modal');
  root.querySelector('.sc-hall-account')?.removeAttribute('role');
  if(mobileHall()){
    mobileView='hall';
    if(record&&!mobileHandlingBack)markMobileStep('hall',{replace:true});
    requestAnimationFrame(()=>{
      const sc=root.querySelector('[data-hall-scroll]');
      if(sc)sc.scrollTop=hallScrollTop;
      root.querySelector('[data-hall-scroll] [data-table-id].is-selected')?.focus?.({preventScroll:true});
    });
  }
}
function closeSelectedAccount({record=true}={}){
  hideMobileAccount({record});selectedTableId=0;account=null;financeAccount=null;financeError='';
  accountEditingItemId=0;accountAdjustmentDrafts.clear();accountAdjustmentReasons.clear();accountAdjustmentNotes.clear();
  accountAdjustmentModes.clear();accountServiceDistributionDrafts.clear();accountItemNoteDrafts.clear();
  accountEditFeedback=null;accountBillScrollTop=0;discountOpen=false;
  updateUrl();renderTables();renderAttention();renderAccountEmpty();
}
async function mobileStepBack(){
  if(mobileHandlingBack||!mobileHall())return;
  mobileHandlingBack=true;
  try{
    // Settlement is a <div role=dialog>, not a native <dialog>.
    // Back must close the topmost settlement before the underlying account.
    if(root.querySelector('[data-settlement-mount] .sui-settlement-overlay')){
      window.SoknaHallSettlement?.close?.();
      // Native Back consumed the account entry while closing settlement.
      // Restore that entry so the next Back returns to the Hall, not the previous page.
      markMobileStep('account');
      return;
    }
    const dialog=[...root.querySelectorAll('dialog[open]')].at(-1);
    if(dialog){dialog.close();return}
    if(!orderView.hidden){
      const result=await orderController?.requestBack?.();
      if(result===false){markMobileStep('order',{replace:false});return}
      if(result==='menu'){mobileView='order';markMobileStep('order',{replace:true});return}
      if(root.classList.contains('is-mobile-account-open'))mobileView='account';else mobileView='hall';
      markMobileStep(mobileView,{replace:true});return;
    }
    if(root.classList.contains('is-mobile-account-open')){closeSelectedAccount({record:false});markMobileStep('hall',{replace:true})}
  }finally{mobileHandlingBack=false}
}
window.addEventListener('popstate',()=>{if(!mobileHall()||!hallView.closest('[data-operator-workspace]'))return;void mobileStepBack()});
function syncHallSelectionState(){
 root.dataset.hallSelection=selectedTableId>0?'selected':'empty';
 // Selecting a table must NOT destroy/rebuild the unrelated table buttons.
 root.querySelectorAll('[data-open-tables] [data-table-id],[data-pending-tables] [data-table-id],[data-free-tables] [data-table-id]').forEach(b=>{
  const selected=Number(b.dataset.tableId||0)===selectedTableId;
  b.classList.toggle('is-selected',selected);
  if(selected)b.setAttribute('aria-current','true');else b.removeAttribute('aria-current');
 });
}
function renderZones(){const box=root.querySelector('[data-zone-tabs]');const zones=[...new Set((snap?.tables||[]).map(zoneOf).filter(Boolean))];if(zone!=='all'&&!zones.includes(zone))zone='all';box.replaceChildren();box.hidden=zones.length<=1;if(zones.length<=1)return;const add=(value,label)=>{const b=document.createElement('button');b.type='button';b.className=value===zone?'is-active':'';b.textContent=label;b.addEventListener('click',()=>{const sc=root.querySelector('[data-hall-scroll]');if(sc)hallScrollTop=sc.scrollTop;zone=value;renderTables()});box.append(b)};add('all','همه');zones.forEach(z=>add(z,z))}
function tableOperationalState(t){const calls=Number(t.active_waiter_count||0),pending=Number(t.pending_order_count||0),hasDraft=Boolean(t.has_draft||Number(t.draft_id)>0),pendingGuest=String(t.occupancy_kind||'')==='pending_guest',hasConfirmedAccount=Number(t.session_id||0)>0||String(t.occupancy_kind||'')==='account';if(pendingGuest)return {key:'pending-guest',label:'منتظر تأیید',short:'منتظر تأیید',hint:'سفارش مهمان هنوز تأیید یا رد نشده است'};if(pending>0&&!hasConfirmedAccount)return {key:'pending',label:pending>1?`سفارش منتظر · ${L.integer(pending)}`:'سفارش منتظر',short:pending>1?`منتظر · ${L.integer(pending)}`:'منتظر',hint:'نیازمند بررسی'};if(hasDraft)return {key:'draft',label:'موقت',short:'موقت',hint:'سفارش ذخیره شده و هنوز به آماده‌سازی ارسال نشده است'};if(String(t.session_status||'')==='pending')return {key:'session-pending',label:'در انتظار شروع',short:'انتظار',hint:'نشست هنوز فعال نشده'};return {key:'open',label:'',short:'',hint:'در سرویس'}}
function tableTimeWarning(t){const mins=ageMinutes(t.started_at);if(Number.isFinite(mins)&&mins>=120)return {key:'overdue',label:'حضور طولانی',short:'طولانی'};if(Number.isFinite(mins)&&mins>=60)return {key:'aging',label:'زمان حضور نیازمند توجه',short:'توجه'};return null}
function hallCardBalance(t){
 if(pendingOrderIntent(t.id))return {amount:null,label:'در انتظار بازخوانی',unit:'مانده'};
 const session=Number(t.session_id)>0,pendingOnly=String(t.occupancy_kind||'')==='pending_guest';
 if(pendingOnly)return {amount:Number(t.pending_order_total||0),label:'جمع سفارش تأییدنشده',unit:'تومان'};
 if(!session)return {amount:Number(t.draft_total||0),label:'جمع سفارش موقت',unit:'تومان'};
 if(!canCashier)return {amount:Number(t.account_total||0),label:'جمع سفارش ثبت‌شده',unit:'جمع · تومان'};
 const n=t.account_remaining_total;
 if(snap?.financial_stale===true||Number(t.pending_order_count||0)>0||!Number.isSafeInteger(n)||n<0)return {amount:null,label:'مانده نامشخص',unit:'مانده'};
 const paid=Number.isSafeInteger(t.account_paid_total)&&t.account_paid_total>=0?t.account_paid_total:null;
 return {amount:n,label:'مانده قابل پرداخت',unit:'مانده · تومان',paid,partial:t.account_itemized_partial===true};
}
function tableCard(t,open,pendingOrder=null){
 const b=document.createElement('button');b.type='button';b.dataset.tableId=String(t.id);b.className=open?'sc-hall-open-table sui-table-card':'sc-hall-free-table sui-free-card';if(Number(t.id)===selectedTableId)b.classList.add('is-selected');
 if(open){const st=tableOperationalState(t),exception=st.key!=='open',draft=Boolean(t.has_draft||Number(t.draft_id)>0),session=Number(t.session_id)>0,pendingOnly=String(t.occupancy_kind||'')==='pending_guest',timeText=tableCardDuration(t),timeWarning=tableTimeWarning(t),balance=pendingOrder?{amount:Number(pendingOrder.total_amount||0),label:'جمع سفارش تأییدنشده',unit:'تومان'}:hallCardBalance(t),pendingAmount=Number(t.pending_order_total||0),amount=balance.amount,stateText=tableStateLabel(st),paidText=balance.paid!==null&&balance.paid!==undefined&&(balance.paid>0||balance.partial)?`${balance.partial?'تسویه آیتمی · ':''}پرداخت قبلی: ${money(balance.paid)}`:'',pendingMeta=!pendingOnly&&pendingAmount>0?`<small class="sc-hall-pending-meta">منتظر تأیید: ${money(pendingAmount)}</small>`:'';b.dataset.tableState=st.key;if(timeWarning)b.dataset.timeState=timeWarning.key;if(st.key==='call')b.classList.add('has-call');else if(st.key==='draft')b.classList.add('has-draft');else if(['pending','pending-guest','session-pending','aging','overdue'].includes(st.key))b.classList.add('has-pending');b.setAttribute('aria-label',`میز ${L.integer(t.table_number||t.id)}، ${pendingOrder?`سفارش ${L.integer(pendingOrder.order_number||pendingOrder.id)} منتظر تأیید`:(pendingOnly?'سفارش مهمان منتظر تأیید':(exception?st.label:'در سرویس'))}، ${timeText}، ${balance.label}${amount===null?'':` ${money(amount)}`}${paidText?'، '+paidText:''}`);if(pendingOrder)b.dataset.pendingOrderId=String(pendingOrder.id||'');b.innerHTML=`<span class="sc-hall-open-table__accent"></span><span class="sc-hall-open-table__number sui-table-number"><small>میز</small><strong>${L.integer(t.table_number||t.id)}</strong></span><span class="sc-hall-open-table__main sui-table-main">${exception?`<span class="sc-hall-table-state sui-status" title="${esc(st.label)}"><i></i>${esc(stateText)}</span>`:''}<span class="sc-hall-table-time">${hallClockIcon()}<b>${esc(timeText)}</b>${timeWarning?`<em class="sc-hall-time-warning" title="هشدار مدت حضور">${esc(timeWarning.short||timeWarning.label)}</em>`:''}</span>${pendingOrder&&hallDensity==='normal'?`<small class="sc-hall-draft-meta">سفارش ${L.integer(pendingOrder.order_number||pendingOrder.id)} · ${L.integer(pendingOrder.item_count||0)} قلم · ${L.integer(pendingOrder.quantity_count||0)} عدد</small>`:(pendingOnly&&hallDensity==='normal'?`<small class="sc-hall-draft-meta">${L.integer(t.pending_item_count||0)} قلم · ${L.integer(t.pending_quantity_count||0)} عدد</small>`:(draft&&hallDensity==='normal'?`<small class="sc-hall-draft-meta">${L.integer(t.draft_item_count||0)} قلم · ${L.integer(t.draft_quantity_count||0)} عدد · ارسال‌نشده</small>`:pendingMeta))}${paidText?`<small class="sc-hall-paid-meta" data-hall-paid title="${esc(paidText)}">${esc(paidText)}</small>`:''}</span><span class="sc-hall-table-amount sui-money"><strong>${amount===null?'—':moneyNumber(amount)}</strong><small>${balance.unit}</small></span>`}
 else{b.dataset.tableState='free';b.setAttribute('aria-label',`میز ${L.integer(t.table_number||t.id)}، آزاد، آماده ثبت سفارش`);b.innerHTML=`<strong>${L.integer(t.table_number||t.id)}</strong>`}
 // Badge shares the exact source arrays used by the attention inbox, not the account-state calculation.
 const needsCall=(snap?.waiter_calls||[]).some(c=>Number(c.table_id)===Number(t.id));
 const needsOrder=!pendingOrder&&(snap?.attention_orders||[]).some(o=>Number(o.table_id)===Number(t.id));
 if(needsCall||needsOrder){b.classList.add('has-attention');const badge=document.createElement('span');badge.className='sc-hall-attention-mark'+(needsCall?' is-call':'');badge.setAttribute('aria-hidden','true');if(mobileHall())badge.innerHTML=needsCall?uiIcon('bell'):uiIcon('ticket');else badge.textContent='!';b.append(badge);b.setAttribute('aria-label',b.getAttribute('aria-label')+(needsCall&&needsOrder?'، سفارش جدید و فراخوان باز':needsCall?'، فراخوان باز':'، سفارش منتظر رسیدگی'))}
 if((tableMovePending&&[tableMovePending.sourceTableId,tableMovePending.targetTableId].includes(Number(t.id)))||(tableMoveUncertainTransfer&&[tableMoveUncertainTransfer.sourceTableId,tableMoveUncertainTransfer.targetTableId].includes(Number(t.id)))){
  b.disabled=true;b.dataset.tableMoveSync='1';const label=tableMoveUncertainTransfer?'نتیجه انتقال نامشخص است؛ ابتدا حساب‌ها را بررسی کن':'انتقال ثبت شد؛ منتظر همگام‌سازی وضعیت میز';b.title=label;
  b.setAttribute('aria-label',`میز ${L.integer(t.table_number||t.id)}، ${label}`);
  const note=document.createElement('small');note.className='sc-hall-move-sync sc-badge';note.textContent=tableMoveUncertainTransfer?'نیازمند بررسی':'در حال همگام‌سازی';b.append(note)
 }
 b.addEventListener('click',()=>pendingOrder?reviewAttentionTable(t.id,Number(pendingOrder.id||0)):selectTable(t));return b
}
function pendingOrderCard(order){const table=attentionTable(order.table_id);if(!table)return null;const cardTable={...table,occupancy_kind:'pending_guest',started_at:order.created_at||table.started_at,pending_order_count:1,pending_order_total:Number(order.total_amount||0),pending_item_count:Number(order.item_count||0),pending_quantity_count:Number(order.quantity_count||0)};return tableCard(cardTable,true,Number(order.id)>0?order:null)}
function renderTables(){if(!snap)return;
if(window.matchMedia('(max-width:820px)').matches&&Date.now()<hallTouchUntil){
 if(hallTouchRenderTimer===null)hallTouchRenderTimer=setTimeout(()=>{hallTouchRenderTimer=null;renderTables()},Math.max(80,hallTouchUntil-Date.now()+40));
 return;
}syncHallSelectionState();renderZones();syncHallDisplayControls();const rows=filtered(),isPending=t=>String(t.occupancy_kind||'')==='pending_guest',isWorking=t=>String(t.occupancy_kind||'')?(!['free','pending_guest','call','waiter_call'].includes(String(t.occupancy_kind))):(Number(t.session_id)>0||Boolean(t.has_draft||Number(t.draft_id)>0)),pendingOrders=Array.isArray(snap?.attention_orders)?snap.attention_orders.filter(o=>rows.some(t=>Number(t.id)===Number(o.table_id)&&isPending(t))):[],open=sortTables(rows.filter(isWorking),{open:true}),free=sortTables(rows.filter(t=>!isPending(t)&&!isWorking(t)));for(const t of rows.filter(isPending)){if(!pendingOrders.some(o=>Number(o.table_id)===Number(t.id)))pendingOrders.push({table_id:t.id,id:0,created_at:t.started_at,total_amount:t.pending_order_total,item_count:t.pending_item_count,quantity_count:t.pending_quantity_count})}const pendingSection=root.querySelector('[data-hall-pending-section]'),freeSection=root.querySelector('[data-hall-free-section]'),openSection=root.querySelector('[data-hall-open-section]'),pendingHeading=pendingSection?.querySelector('.sc-panel-title-inline strong'),pendingDescription=pendingSection?.querySelector('.sc-panel-title-inline p');if(pendingHeading&&pendingHeading.textContent!=='سفارش‌های در انتظار تأیید')pendingHeading.textContent='سفارش‌های در انتظار تأیید';if(pendingDescription&&pendingDescription.textContent!=='سفارش مهمان تا تعیین تکلیف در این بخش نمایش داده می‌شود')pendingDescription.textContent='سفارش مهمان تا تعیین تکلیف در این بخش نمایش داده می‌شود';if(pendingSection)pendingSection.hidden=pendingOrders.length===0;if(freeSection)freeSection.hidden=initialView==='open';if(openSection)openSection.hidden=false;const os=root.querySelector('[data-open-summary]'),fs=root.querySelector('[data-free-summary]');if(os)os.textContent=L.integer(open.length);if(fs)fs.textContent=L.integer(free.length);const pc=root.querySelector('[data-pending-count]');if(pc)pc.textContent=L.integer(pendingOrders.length);root.querySelector('[data-open-count]').textContent=L.integer(open.length);root.querySelector('[data-free-count]').textContent=L.integer(free.length);root.dataset.hallAutoDense='0';const pg=root.querySelector('[data-pending-tables]'),og=root.querySelector('[data-open-tables]'),fg=root.querySelector('[data-free-tables]');const tableDomSignature=JSON.stringify([snap?.financial_stale===true,snap?.remote_stale===true,transport?.isStale?.()===true,zone,hallDensity,hallSort,Math.floor(Date.now()/60000),pendingOrders.map(o=>[o.id,o.table_id,o.order_number,o.status,o.total_amount,o.item_count,o.quantity_count,o.created_at]),open,free,localOrderIntent?rows.map(t=>[t.id,pendingOrderIntent(t.id)?.phase||'']):null,tableMovePending?.sourceSessionId||0,tableMovePending?.targetTableId||0,tableMoveUncertainTransfer?.sourceSessionId||0,tableMoveUncertainTransfer?.targetTableId||0,(snap?.attention_orders||[]).map(x=>[x.id,x.table_id]),(snap?.waiter_calls||[]).map(x=>[x.id,x.table_id,x.status])]);
if(tableDomSignature===lastTableDomSignature)return;
lastTableDomSignature=tableDomSignature;
const mobileViewport=window.matchMedia('(max-width:820px)').matches;
const beforeDocumentScroll=mobileViewport?window.scrollY:0;
const active=document.activeElement,activeTable=active?.closest?.('[data-table-id]');
if(pg)pg.replaceChildren(...pendingOrders.map(pendingOrderCard).filter(Boolean));og.replaceChildren(...open.map(t=>tableCard(t,true)));fg.replaceChildren(...free.map(t=>tableCard(t,false)));
if(mobileViewport&&Math.abs(window.scrollY-beforeDocumentScroll)>2)window.scrollTo({top:beforeDocumentScroll,behavior:'instant'});
if(activeTable){const id=activeTable.getAttribute('data-table-id');const replacement=id?root.querySelector(`[data-table-id="${CSS.escape(id)}"]`):null;if(replacement&&document.activeElement===document.body)replacement.focus({preventScroll:true})}if(!open.length){const e=document.createElement('div');e.className='sc-empty';e.textContent='در این بخش حساب تأییدشده یا سفارش موقتی وجود ندارد.';og.append(e)}if(!free.length){const e=document.createElement('div');e.className='sc-hall-free-empty';e.textContent='در حال حاضر میز آزادی وجود ندارد.';fg.append(e)}const sc=root.querySelector('[data-hall-scroll]');if(sc){if(!window.matchMedia('(max-width:820px)').matches)sc.scrollTop=hallScrollTop;sc.onscroll=()=>{hallScrollTop=sc.scrollTop}}}
function actionButton(label,fn,kind='secondary'){const b=document.createElement('button');b.type='button';b.className=`sc-button${kind==='primary'?'':kind==='danger'?' sc-button--danger':' sc-button--secondary'}`;b.textContent=label;b.addEventListener('click',async()=>{b.disabled=true;try{await fn()}catch(e){actionError(e)}finally{b.disabled=false}});return b}
function attentionTable(tableId){return (snap?.tables||[]).find(t=>Number(t.id)===Number(tableId))||null}
async function reviewAttentionTable(tableId,orderId=0){const t=attentionTable(tableId);if(!t)return;if(Number(t.id)!==Number(selectedTableId)){accountBillScrollTop=0;selectedTableId=Number(t.id);updateUrl();renderTables();renderAttention();}if(!root.classList.contains('is-mobile-account-open'))showMobileAccount();await loadAccount(Number(t.id));requestAnimationFrame(()=>{const card=orderId?accountPane.querySelector(`[data-pending-review-id="${Number(orderId)}"]`):null;(card||accountPane)?.focus?.({preventScroll:true});card?.scrollIntoView?.({block:'nearest',behavior:'smooth'})})}
async function setPendingOrderStatus(order,status){
 if(!canOrder||!mutationsAllowed())return;
 const id=Number(order?.id||0),tableId=Number(order?.table_id||selectedTableId||0);
 if(!Number.isSafeInteger(id)||id<1||!Number.isSafeInteger(tableId)||tableId<1||!['accounted','cancelled'].includes(status))return;
 // Re-rendered account cards are new DOM buttons. One in-flight decision per order ID.
 if(pendingOrderActionFlights.has(id))return pendingOrderActionFlights.get(id);
 const task=(async()=>{
  // Always re-read before approval; do not trust a stale screen or Public projection.
  const latest=await request(`${api}?action=account&table_id=${encodeURIComponent(tableId)}`);
  if(Number(account?.table?.id||0)!==tableId)return;
  const pending=(latest.pending_orders||[]).find(o=>Number(o.id)===id&&['pending_approval','new'].includes(o.status));
  if(!pending||!Array.isArray(pending.items)||!pending.items.some(line=>Number(line.quantity||0)>0)){toast('سفارش تغییر کرده یا جزئیات آن در دسترس نیست. دوباره بررسی کنید.','warning','سفارش منتظر');await load();return}
  if(status==='cancelled'){
   const ok=await SoknaUI.confirm('رد سفارش',`سفارش ${L.integer(pending.order_number||id)} با ${L.integer(pending.items.length)} قلم رد شود؟`,true);
   if(!ok)return;
  }
  // Another table may have been selected while the read or confirmation was open.
  if(Number(account?.table?.id||0)!==tableId||!mutationsAllowed())return;
  try{await mutate({action:'order_status',order_id:id,status})}
  catch(e){
   if(e?.unknown_outcome===true||['request_pending','deferred_pending','request_timeout'].includes(String(e?.code||''))){
    toast('نتیجه تأیید یا رد سفارش مشخص نیست؛ ابتدا وضعیت سفارش را دوباره بررسی کنید.','warning');
    await load();return;
   }
   throw e;
  }
  await load();
 })();
 pendingOrderActionFlights.set(id,task);
 try{return await task}finally{pendingOrderActionFlights.delete(id)}
}
async function setWaiterCallStatus(call,target){
 const id=Number(call?.id||0);
 if(!canOrder||!featureWaiterResponse||!Number.isSafeInteger(id)||id<1||!['accepted','completed'].includes(target))return;
 if(waiterActionFlights.has(id))return waiterActionFlights.get(id);
 const current=(snap?.waiter_calls||[]).find(c=>Number(c.id)===id);
 if(!current||!['new','accepted'].includes(String(current.status))||(target==='accepted'&&current.status!=='new')){
  toast('وضعیت فراخوان تغییر کرده است؛ دوباره بررسی کنید.','warning');return;
 }
 if(!mutationsAllowed()){toast('ارتباط برای ثبت تغییر وضعیت فراخوان آماده نیست.','warning');return}
 const task=(async()=>{
  try{await mutate({action:'waiter_status',call_id:id,status:target})}
  catch(e){
   const code=String(e?.code||'');
   if(e?.unknown_outcome===true||['request_pending','deferred_pending','request_timeout'].includes(code)){
    toast('نتیجه تغییر فراخوان مشخص نیست؛ پیش از ثبت مجدد، وضعیت را بررسی کنید.','warning');
    await load();return;
   }
   if(['already_accepted','call_closed','table_closed'].includes(code)){
    toast('این فراخوان توسط همکار دیگری تغییر کرده است؛ وضعیت تازه را بررسی کنید.','warning');
    await load();return;
   }
   throw e;
  }
  // Mutation commitment is independent of refresh/projection freshness.
  await load();
 })();
 waiterActionFlights.set(id,task);renderAttention();
 try{return await task}finally{waiterActionFlights.delete(id);renderAttention()}
}
let attentionOpen=false,attentionFilter='all';
const attentionOverlay=root.querySelector('[data-attention-overlay]'),attentionOpenButton=root.querySelector('[data-attention-open]');
const closeAttentionDrawer=()=>{if(!attentionOpen)return;attentionOpen=false;if(attentionOverlay)attentionOverlay.hidden=true;attentionOpenButton?.setAttribute('aria-expanded','false');attentionOpenButton?.focus({preventScroll:true})};
const openAttentionDrawer=()=>{if(!attentionOverlay||attentionOverlay.hidden===false)return;attentionOpen=true;attentionOverlay.hidden=false;attentionOpenButton?.setAttribute('aria-expanded','true');attentionOverlay.querySelector('[data-attention-close]:not(.sc-hall-attention-shade)')?.focus({preventScroll:true})};
attentionOpenButton?.addEventListener('click',openAttentionDrawer);
attentionOverlay?.querySelectorAll('[data-attention-close]').forEach(button=>button.addEventListener('click',closeAttentionDrawer));
attentionOverlay?.querySelectorAll('[data-attention-filter]').forEach(button=>button.addEventListener('click',()=>{attentionFilter=button.dataset.attentionFilter||'all';renderAttention()}));
attentionOverlay?.addEventListener('keydown',e=>{if(e.key==='Escape'){e.preventDefault();closeAttentionDrawer();return}if(e.key!=='Tab')return;const tabbable=[...attentionOverlay.querySelectorAll('button:not([disabled])')].filter(x=>x.getClientRects().length);if(!tabbable.length)return;const first=tabbable[0],last=tabbable[tabbable.length-1];if(e.shiftKey&&document.activeElement===first){e.preventDefault();last.focus()}else if(!e.shiftKey&&document.activeElement===last){e.preventDefault();first.focus()}});
function renderAttention(){
 const section=root.querySelector('[data-attention-section]'),box=root.querySelector('[data-attention-list]'),caption=root.querySelector('[data-attention-caption]');
 const calls=(snap?.waiter_calls||[]).map(c=>({kind:'call',tableId:Number(c.table_id||0),tone:c.status==='accepted'?'warning':'danger',title:`${human(c.table_name)} · فراخوان مهمان`,meta:c.status==='accepted'?(c.accepted_by?`پذیرفته‌شده توسط ${c.accepted_by}`:'پذیرفته‌شده؛ منتظر رسیدگی'):`${ago(c.created_at)} بدون پاسخ`,data:c}));
 const attentionRank=x=>x.kind==='call'?(x.data?.status==='accepted'?2:0):1;
 const attentionStamp=x=>{const v=Date.parse(String(x.data?.created_at||''));return Number.isFinite(v)?v:0};
 const items=[...calls].sort((a,b)=>attentionRank(a)-attentionRank(b)||attentionStamp(a)-attentionStamp(b)||Number(b.tableId===selectedTableId)-Number(a.tableId===selectedTableId)||a.tableId-b.tableId||Number(a.data?.id||0)-Number(b.data?.id||0));
 const count=items.length,tableCount=new Set(items.map(item=>item.tableId)).size,orderCount=0,callCount=calls.length;
 section.hidden=count===0;
 if(count===0&&attentionOpen)closeAttentionDrawer();
 root.querySelector('[data-attention-count]').textContent=L.integer(count);
 if(caption)caption.textContent=`${L.integer(tableCount)} میز`;
 for(const [attr,value] of [['attention-order-count',orderCount],['attention-call-count',callCount],['attention-all-count',count],['attention-order-filter-count',orderCount],['attention-call-filter-count',callCount]]){const el=root.querySelector(`[data-${attr}]`);if(el)el.textContent=L.integer(value)}
 const summary=root.querySelector('[data-attention-drawer-summary]');if(summary)summary.textContent=`${L.integer(tableCount)} میز · ${L.integer(count)} درخواست باز`;
 for(const b of root.querySelectorAll('[data-attention-filter]'))b.setAttribute('aria-pressed',String(b.dataset.attentionFilter===attentionFilter));
 const visibleItems=attentionFilter==='all'?items:items.filter(item=>item.kind===attentionFilter);
 // The poll runs every few seconds. Preserve the live DOM and keyboard focus when
 // neither the visible data nor the available actions have changed.
 const signature=JSON.stringify([attentionFilter,selectedTableId,Boolean(snap?.permissions?.orders_floor),Boolean(featureWaiterResponse),Boolean(mutationsAllowed()),items.map(item=>[item.kind,item.tableId,item.tone,item.title,item.meta,item.data?.id??item.data?.order_id??item.data?.call_id??null,item.data?.status??null,item.kind==='call'&&waiterActionFlights.has(Number(item.data?.id||0))])]);
 if(box.dataset.attentionSignature===signature)return;
 const focused=document.activeElement;
 const priorRow=focused?.closest?.('[data-attention-key]');
 const focusedKey=priorRow&&box.contains(priorRow)?priorRow.dataset.attentionKey:null;
 const focusedAction=focusedKey?String(focused?.dataset?.attentionAction||''):'';
 const priorScrollTop=box.scrollTop,priorScrollLeft=box.scrollLeft;
 box.replaceChildren();
 const grouped=new Map();
 for(const item of visibleItems){if(!grouped.has(item.tableId))grouped.set(item.tableId,[]);grouped.get(item.tableId).push(item)}
 if(!visibleItems.length){const empty=document.createElement('div');empty.className='sc-hall-attention-empty';empty.textContent='در این بخش درخواست بازی وجود ندارد.';box.append(empty)}
 for(const [tableId,groupItems] of grouped){
  const group=document.createElement('section');group.className='sc-hall-attention-group';
  const heading=document.createElement('header');heading.className='sc-hall-attention-group__header';
  const title=document.createElement('strong');const table=(snap?.tables||[]).find(t=>Number(t.id)===tableId);
  title.textContent=`میز ${L.integer(table?.table_number||tableId)}`;
  const detail=document.createElement('small');detail.textContent=`${L.integer(groupItems.length)} درخواست`;
  heading.append(title,detail);group.append(heading);box.append(group);
  for(const [itemIndex,item] of groupItems.entries()){
  const row=document.createElement('article');row.className=`sc-attention-item ${item.tone==='danger'?'is-danger':item.tone==='warning'?'is-warning':'is-info'}${item.tableId===selectedTableId?' is-context':''}`;
  row.tabIndex=-1;row.dataset.attentionPriority=String(attentionRank(item));
  row.dataset.attentionKey=`${item.kind}:${item.tableId}:${item.data?.id??item.data?.call_id??item.data?.order_id??item.data?.order_number??itemIndex}`;
  const icon=document.createElement('span');icon.className='sc-attention-item__icon';icon.textContent=item.kind==='call'?'!':'▤';
  const copy=document.createElement('div');copy.className='sc-attention-item__copy';copy.innerHTML=`<strong>${esc(item.title)}</strong><small>${esc(item.meta)}</small>`;
  const acts=document.createElement('div');acts.className='sc-attention-item__actions';
  const addAction=(key,label,fn,kind='secondary',mutation=false)=>{const invoke=()=>{if(key==='order-review'||key==='call-review')closeAttentionDrawer();return fn()};const btn=actionButton(label,invoke,kind,mutation);btn.dataset.attentionAction=key;acts.append(btn)};
  if(snap.permissions?.orders_floor){
   if(item.kind==='order'){
    const o=item.data;
    addAction('order-review','بررسی سفارش',()=>reviewAttentionTable(item.tableId,Number(o.id)),'primary');
   }else{
    const c=item.data;
    if(featureWaiterResponse&&mutationsAllowed()){
      if(waiterActionFlights.has(Number(c.id))){
        addAction('call-in-flight','در حال بررسی…',()=>{},'secondary');
        acts.lastElementChild.disabled=true;
      }else{
        if(c.status==='new')addAction('call-accept','پذیرفتم',()=>setWaiterCallStatus(c,'accepted'),'primary');
        addAction('call-complete','انجام شد',()=>setWaiterCallStatus(c,'completed'),c.status==='accepted'?'primary':'secondary');
      }
    }
    addAction('call-review','بررسی',()=>reviewAttentionTable(item.tableId),'secondary');
   }
  }
  row.append(icon,copy,acts);group.append(row)
 }
 }
 box.dataset.attentionSignature=signature;
 box.scrollTop=priorScrollTop;box.scrollLeft=priorScrollLeft;
 if(focusedKey){const row=[...box.querySelectorAll('[data-attention-key]')].find(x=>x.dataset.attentionKey===focusedKey);const replacement=focusedAction?[...row?.querySelectorAll('button')||[]].find(x=>x.dataset.attentionAction===focusedAction&&!x.disabled):null;(replacement||row)?.focus({preventScroll:true})}
}
function renderTotals(){const b=root.querySelector('[data-item-totals]'),tabs=root.querySelector('[data-item-total-tabs]');b.replaceChildren();const rows=Array.isArray(snap?.item_totals)?snap.item_totals:[],areas=[...new Set(rows.map(r=>String(r.area||'other')))];if(totalsMode!=='all'&&!areas.includes(totalsMode))totalsMode='all';if(tabs){tabs.replaceChildren();const labels={kitchen:'آشپزخانه',bar:'بار',other:'سایر'};for(const key of ['all',...areas]){const bt=document.createElement('button');bt.type='button';bt.textContent=key==='all'?'همه':(labels[key]||key);bt.className=totalsMode===key?'is-active':'';bt.dataset.itemTotalMode=key;bt.addEventListener('click',()=>{totalsMode=key;renderTotals()});tabs.append(bt)}}const visible=totalsMode==='all'?rows:rows.filter(r=>String(r.area||'other')===totalsMode);if(!visible.length){const tr=document.createElement('tr');const td=document.createElement('td');td.colSpan=3;td.textContent='قلمی در این بخش وجود ندارد.';tr.append(td);b.append(tr);return}for(const r of visible){const tr=document.createElement('tr');[['آیتم',r.name],['تعداد',L.integer(r.quantity)],['جمع',money(r.line_total)]].forEach(([label,val])=>{const td=document.createElement('td');td.dataset.label=label;td.textContent=val;tr.append(td)});b.append(tr)}}
function renderAccountEmpty(message='یک میز در سرویس را انتخاب کنید تا حساب همان میز اینجا باز شود.'){syncHallSelectionState();accountPane.innerHTML=`<div class="sc-hall-account__empty"><span class="sc-hall-account__empty-icon" aria-hidden="true">▧</span><strong>حساب میز</strong><p>${esc(message)}</p></div>`}
function roundState(status){const s=String(status||'accounted');if(s==='accounted')return 'ثبت‌شده';if(s==='pending_approval'||s==='new')return 'منتظر تأیید';if(s==='cancelled')return 'لغوشده';return 'ثبت‌شده'}
function accountLine(l,editable=false){
 const changed=Number(l.ordered_quantity??l.quantity)!==Number(l.quantity),id=Number(l.order_item_id||0),actual=Number(l.quantity||0),paid=Math.max(0,Number(l.paid_quantity||0)),currentMode=String(l.fulfillment_mode||'dine_in')==='takeaway'?'takeaway':'dine_in',hasNote=Boolean(String(l.note||'').trim()),takeaway=currentMode==='takeaway',originalQuantity=Number(l.ordered_quantity??l.quantity),priceChanged=Boolean(l.price_changed)&&Number.isFinite(Number(l.current_price))&&Number(l.current_price)!==Number(l.unit_price),badges=[String(l.accounting_origin||'')==='late_served'?LineUI.badge('قبلاً تحویل‌شده'):'' ,paid>0?LineUI.badge(`تسویه‌شده ${L.integer(paid)} · مانده ${L.integer(Math.max(0,actual-paid))}`):'',takeaway?LineUI.badge('بیرون‌بر'):'',hasNote?LineUI.badge('یادداشت','is-note'):'',changed?LineUI.badge('اصلاح‌شده','is-warning'):'',changed?`<small class="sc-order-line__original">ابتدا ${L.integer(originalQuantity)}</small>`:'',].filter(Boolean).join(''),feedback=accountEditFeedback?.id===id?`<div class="sc-hall-item-feedback" data-tone="${esc(accountEditFeedback.tone||'success')}">${esc(accountEditFeedback.message||'')}</div>`:'',actionHtml=editable?`<button type="button" class="sc-icon-button sc-account-line-edit-button" data-account-line-edit="${id}" aria-label="ویرایش ${esc(l.name)}" title="ویرایش">${uiIcon('edit')}</button>`:'';
 return LineUI.renderLine({rootAttrs:{'data-account-line':id,'data-price-changed':priceChanged?'1':'0'},toggleAttrs:{'aria-disabled':'true','tabindex':'-1'},name:l.name,badges:badges+(actual>1&&l.unit_price!==null&&l.unit_price!==undefined&&Number.isFinite(Number(l.unit_price))?`<small class="sc-account-unit-price">قیمت واحد ${esc(money(Number(l.unit_price)))}</small>`:''),quantity:actual,amount:moneyNumber(Number(l.line_total||0)),actionHtml,feedbackHtml:feedback,classes:'sc-account-order-line'});
}
function pendingOrderLine(id){for(const order of (account?.pending_orders||[])){const item=(order.items||[]).find(x=>Number(x.order_item_id||0)===Number(id));if(item)return {order,line:{...item,order_id:Number(order.id||0),order_number:Number(order.order_number||0),order_source:String(order.order_source||'guest'),order_status:String(order.status||''),created_at:String(order.created_at||''),accounting_origin:'regular',pending_order_id:Number(order.id||0),pending_order_signature:String(order.edit_signature||'')}}}return null}
function accountEditorLine(id){const confirmed=(account?.lines||[]).find(x=>Number(x.order_item_id||0)===Number(id));if(confirmed)return confirmed;return pendingOrderLine(id)?.line||null}
function accountEditorGroup(id){
 const pendingInfo=pendingOrderLine(id),anchor=accountEditorLine(id);if(!anchor)return null;
 const pendingOrder=pendingInfo?.order||null,source=pendingOrder?(pendingOrder.items||[]).map(x=>({...x,order_id:Number(pendingOrder.id||0),order_number:Number(pendingOrder.order_number||0),order_source:String(pendingOrder.order_source||'guest'),order_status:String(pendingOrder.status||''),created_at:String(pendingOrder.created_at||''),accounting_origin:'regular'})):(account?.lines||[]);
 const anchorOrderId=Number(anchor.order_id||0),anchorOrderNumber=Number(anchor.order_number||0),anchorItemId=Number(anchor.item_id||0),anchorName=String(anchor.name||''),anchorPrice=Number(anchor.unit_price||0),anchorNote=String(anchor.note||''),anchorStation=String(anchor.preparation_station||'');
 const lines=source.filter(x=>{const anchorCreatedAt=String(anchor.created_at||''),sameOrder=pendingOrder?Number(x.order_id||0)===Number(pendingOrder.id||0):(anchorOrderId>0?Number(x.order_id||0)===anchorOrderId:(Number(x.order_item_id||0)===id||(anchorCreatedAt!==''&&Number(x.order_number||0)===anchorOrderNumber&&String(x.created_at||'')===anchorCreatedAt)));if(!sameOrder)return false;const anchorBundle=Number(anchor.bundle_group_id||0),rowBundle=Number(x.bundle_group_id||0);if(anchorBundle||rowBundle){if(!(anchorBundle>0&&anchorBundle===rowBundle))return false;if(!pendingOrder)return true;return Number(x.item_id||0)===anchorItemId&&Number(x.bundle_choice_item_id||0)===Number(anchor.bundle_choice_item_id||0)&&Number(x.unit_price||0)===anchorPrice&&String(x.note||'')===anchorNote&&String(x.preparation_station||'')===anchorStation}const itemId=Number(x.item_id||0),sameItem=anchorItemId>0?itemId===anchorItemId:(itemId===0&&String(x.name||'')===anchorName);if(!sameItem||String(x.name||'')!==anchorName||Number(x.unit_price||0)!==anchorPrice||String(x.note||'')!==anchorNote||(pendingOrder&&Number(x.bundle_choice_item_id||0)!==Number(anchor.bundle_choice_item_id||0)))return false;return String(x.preparation_station||'')===anchorStation});
 const distribution={dine_in:0,takeaway:0},paidDistribution={dine_in:0,takeaway:0};let total=0,paidTotal=0;for(const row of lines){const q=Math.max(0,Number(row.quantity||0)),paid=Math.max(0,Number(row.paid_quantity||0)),mode=String(row.fulfillment_mode||'dine_in')==='takeaway'?'takeaway':'dine_in';distribution[mode]+=q;paidDistribution[mode]+=paid;total+=q;paidTotal+=paid}
 return {anchor,lines,total,distribution,paidDistribution,paidTotal,note:anchorNote,pendingOrderId:pendingOrder?Number(pendingOrder.id||0):0,pendingOrder};
}
const serviceDistributionEqual=(a,b)=>Number(a?.dine_in||0)===Number(b?.dine_in||0)&&Number(a?.takeaway||0)===Number(b?.takeaway||0);
function reconcileServiceDistribution(dist,total,preferred='dine_in',paid={dine_in:0,takeaway:0}){
 const floor={dine_in:Math.max(0,Number(paid?.dine_in||0)),takeaway:Math.max(0,Number(paid?.takeaway||0))},out={dine_in:Math.max(floor.dine_in,Number(dist?.dine_in||0)),takeaway:Math.max(floor.takeaway,Number(dist?.takeaway||0))},target=Math.max(floor.dine_in+floor.takeaway,Math.min(99,Number(total||0))),other=preferred==='takeaway'?'dine_in':'takeaway';let sum=out.dine_in+out.takeaway;
 if(sum<target)out[preferred]+=target-sum;else if(sum>target){let remove=sum-target,cut=Math.min(out[preferred]-floor[preferred],remove);out[preferred]-=cut;remove-=cut;if(remove>0)out[other]=Math.max(floor[other],out[other]-remove)}return out
}
function transferServiceDistribution(dist,total,mode,delta,paid={dine_in:0,takeaway:0}){const target=Math.max(0,Math.min(99,Number(total||0))),other=mode==='takeaway'?'dine_in':'takeaway',out=reconcileServiceDistribution(dist,target,mode,paid);if(delta>0&&out[other]>Number(paid[other]||0)){out[mode]++;out[other]--}else if(delta<0&&out[mode]>Number(paid[mode]||0)){out[mode]--;out[other]++}return out}
function closeAccountItemEditor(){const d=root.querySelector('[data-account-item-edit-dialog]');if(d?.open)d.close();accountEditingItemId=0}
function renderAccountItemEditor(){
 const d=root.querySelector('[data-account-item-edit-dialog]'),body=d?.querySelector('[data-account-item-edit-body]'),title=d?.querySelector('[data-account-item-edit-title]'),save=d?.querySelector('[data-account-item-edit-save]');if(!d||!body)return;
 const id=Number(accountEditingItemId||0),group=accountEditorGroup(id);if(!group){closeAccountItemEditor();return}const line=group.anchor,pendingEdit=Number(group.pendingOrderId||0)>0,actual=Number(group.total||0),draft=accountAdjustmentDrafts.has(id)?Number(accountAdjustmentDrafts.get(id)):actual,currentDist=group.distribution,preferredMode=String(line.fulfillment_mode||'dine_in')==='takeaway'?'takeaway':'dine_in',targetDist=accountServiceDistributionDrafts.has(id)?reconcileServiceDistribution(accountServiceDistributionDrafts.get(id),draft,preferredMode,(draft<group.paidTotal&&canCashier)?undefined:group.paidDistribution):reconcileServiceDistribution(currentDist,draft,preferredMode,(draft<group.paidTotal&&canCashier)?undefined:group.paidDistribution),currentNote=human(group.note),targetNote=accountItemNoteDrafts.has(id)?String(accountItemNoteDrafts.get(id)):currentNote,qtyChanged=draft!==actual,serviceChanged=!serviceDistributionEqual(targetDist,currentDist),noteChanged=targetNote.trim()!==currentNote.trim(),changed=qtyChanged||serviceChanged||noteChanged,reasonKey=adjustmentReason(id),reasonButtons=adjustmentReasons.map(([key,label])=>`<button type="button" class="sc-order-adjust-reason ${reasonKey===key?'is-selected':''}" data-modal-adjust-reason="${key}" aria-pressed="${reasonKey===key?'true':'false'}">${label}</button>`).join(''),reasonNote=human(accountAdjustmentNotes.get(id)||''),unitPrice=Number(line.unit_price||0),currentPrice=Number(line.current_price||0),priceChanged=Boolean(line.price_changed)&&Number.isFinite(currentPrice)&&currentPrice!==unitPrice,maxQuantity=priceChanged||(pendingEdit&&(line.current_price===null||line.current_price===undefined))?actual:99,currentTotal=Math.max(0,unitPrice*actual),nextTotal=Math.max(0,unitPrice*draft),delta=nextTotal-currentTotal,impactTone=delta<0?'is-decrease':delta>0?'is-increase':'is-neutral',impactLabel=delta<0?`− ${money(Math.abs(delta))}`:delta>0?`+ ${money(delta)}`:'بدون تغییر مبلغ';
 if(title)title.textContent=pendingEdit?'ویرایش آیتم سفارش':'ویرایش آیتم حساب';
 const serviceRow=(mode,label)=>{const other=mode==='dine_in'?'takeaway':'dine_in',min=pendingEdit?0:(draft<group.paidTotal?targetDist[mode]:group.paidDistribution[mode]),max=pendingEdit?Math.min(50,Math.max(0,draft-targetDist[other])):(draft<group.paidTotal?targetDist[mode]:draft-group.paidDistribution[other]);return `<div class="sc-account-service-split__row"><div><strong>${label}</strong><small>${mode==='dine_in'?'سرو داخل کافه':'بسته‌بندی بیرون‌بر'}</small></div>${LineUI.stepper({value:targetDist[mode],min,max,label:`تعداد ${label}`,minus:{'data-modal-service-mode':mode,'data-modal-service-delta':'-1'},plus:{'data-modal-service-mode':mode,'data-modal-service-delta':'1'}})}</div>`};
 const priceLock=priceChanged?`<div class="sc-account-price-snapshot-lock" role="note"><div><strong>قیمت این آیتم تغییر کرده است.</strong><span><b>قیمت زمان ثبت</b> ${money(unitPrice)} · <b>قیمت فعلی</b> ${money(currentPrice)}</span><p>تعداد ثبت‌شده با قیمت زمان ثبت حفظ می‌شود. برای افزایش، قیمت زمان ثبت حفظ می‌شود و افزایش این ردیف مجاز نیست.</p></div>${pendingEdit?'':'<button class="sc-button sc-button--secondary" type="button" data-price-add-order>افزودن سفارش با قیمت فعلی</button>'}</div>`:(pendingEdit&&(line.current_price===null||line.current_price===undefined)?`<div class="sc-account-price-snapshot-lock" role="note"><strong>این محصول دیگر قیمت فعال ندارد.</strong><p>کاهش تعداد و ویرایش یادداشت مجاز است؛ افزایش تعداد تا فعال‌شدن دوباره محصول ممکن نیست.</p></div>`:'');
 // Keep keyboard focus and the open note section across +/- and service rerenders.
 // Replacing innerHTML without this loses the active stepper and hides unsaved notes.
 const priorFocused=body.contains(document.activeElement)?document.activeElement:null;
 const focusKeys=['modalItemDelta','modalServiceMode','modalServiceDelta','modalAdjustReason','modalAdjustNote','modalItemNote'];
 const priorFocusSignature=priorFocused?focusKeys.filter(k=>priorFocused.dataset[k]!==undefined).map(k=>[k,priorFocused.dataset[k]]):[];
 const priorFocusTop=priorFocusSignature.length?priorFocused.getBoundingClientRect().top:null;
 const priorNoteDisclosure=body.querySelector('details.is-note');
 const priorNoteOpen=priorNoteDisclosure?priorNoteDisclosure.open:null;
 const priorScrollTop=body.scrollTop,previousNote=body.querySelector('.sc-account-item-editor__section.is-note'),noteWasOpen=previousNote?previousNote.open:Boolean(currentNote);
 body.innerHTML=`${group.paidTotal>0?`<div class="sc-account-price-snapshot-lock" role="note"><strong>پرداخت ثبت‌شده: ${L.integer(group.paidTotal)} عدد</strong><p>کاهش سهم پرداخت‌شده فقط با تأیید مبلغ برگشت وجه توسط صندوقدار ثبت می‌شود.</p></div>`:''}<div class="sc-account-item-editor__summary"><div><strong>${esc(line.name)}</strong><small>${priceChanged?`قیمت زمان ثبت ${money(unitPrice)}`:`قیمت واحد ${money(unitPrice)}`}</small></div><span>${L.integer(actual)} عدد ثبت‌شده</span></div>${priceLock}<section class="sc-account-item-editor__section is-quick"><div class="sc-account-item-editor__section-head"><strong>تعداد</strong><small>${priceChanged?'افزایش این ردیف مجاز نیست':`${L.integer(actual)} ثبت‌شده`}</small></div>${LineUI.stepper({value:draft,min:canCashier?0:group.paidTotal,max:maxQuantity,label:`تعداد ${line.name}`,minus:{'data-modal-item-delta':'-1'},plus:{'data-modal-item-delta':'1'}})}</section><div class="sc-account-item-impact ${impactTone}" aria-live="polite"><div><span>مبلغ فعلی این آیتم</span><strong>${money(currentTotal)}</strong></div><div><span>مبلغ پس از تغییر</span><strong>${money(nextTotal)}</strong></div><div class="is-delta"><span>اثر روی حساب</span><strong>${impactLabel}</strong></div></div>${draft===0?`<div class="sc-account-item-remove-warning" role="status"><strong>${pendingEdit?'این قلم از سفارش منتظر حذف می‌شود.':'این آیتم از حساب حذف می‌شود.'}</strong><span>پس از ثبت، تعداد این آیتم صفر خواهد شد.</span></div>`:''}${qtyChanged?`<section class="sc-account-item-editor__section is-reason"><div class="sc-account-item-editor__section-head"><strong>دلیل اصلاح تعداد</strong><small>${L.integer(actual)} ← ${L.integer(draft)}</small></div><div class="sc-order-adjust-reasons" role="group" aria-label="دلیل اصلاح">${reasonButtons}</div>${reasonKey==='other'?`<input class="sc-control sc-order-adjust-note" type="text" maxlength="160" value="${esc(reasonNote)}" data-modal-adjust-note placeholder="توضیح کوتاه دلیل (اختیاری)">`:''}</section>`:''}<section class="sc-account-item-editor__section is-service"><div class="sc-account-item-editor__section-head"><strong>نحوه سرو</strong><small>جمع: ${L.integer(draft)}</small></div><div class="sc-account-service-split" role="group" aria-label="تفکیک تعداد داخل کافه و بیرون‌بر">${serviceRow('dine_in','داخل کافه')}${serviceRow('takeaway','بیرون‌بر')}</div><p class="sc-account-service-split__hint">تعداد هر دو ردیف با هم برابر تعداد کل آیتم است.</p></section><details class="sc-account-item-editor__section sc-disclosure is-note" ${noteWasOpen?'open':''}><summary>یادداشت آماده‌سازی${currentNote?' · دارد':''}</summary><div class="sc-account-item-editor__note"><input class="sc-control" type="text" maxlength="500" value="${esc(targetNote)}" data-modal-item-note placeholder="مثلاً بدون شکر"></div></details>`;
 // A new reason section must scroll inside the dialog, not squash other rows.
 const noteDisclosure=body.querySelector('details.is-note');
 if(noteDisclosure&&priorNoteOpen!==null)noteDisclosure.open=priorNoteOpen;
 body.scrollTop=priorScrollTop;
 if(priorFocusSignature.length){
  const sameControl=[...body.querySelectorAll('button,input')].find(el=>priorFocusSignature.every(([k,value])=>el.dataset[k]===value));
  // Selecting Other reveals a reason input; let the operator type immediately.
  const otherReason=priorFocusSignature.some(([k,value])=>k==='modalAdjustReason'&&value==='other');
  const focusTarget=(otherReason?body.querySelector('[data-modal-adjust-note]'):null)||(sameControl&&!sameControl.disabled?sameControl:null);
  if(focusTarget){
   focusTarget.focus({preventScroll:true});
   if(priorFocusTop!==null&&!otherReason)body.scrollTop+=focusTarget.getBoundingClientRect().top-priorFocusTop;
  }
 }
 const removesAllPendingItems=pendingEdit&&draft===0&&(group.pendingOrder?.items||[]).filter(x=>Number(x.quantity||0)>0).length<=group.lines.length;if(save){save.disabled=!changed||removesAllPendingItems;save.textContent=draft===0?(pendingEdit?'حذف قلم':'حذف آیتم از حساب'):'ثبت تغییرات';save.title=removesAllPendingItems?'برای حذف همه اقلام، سفارش را رد کنید.':'';save.classList.toggle('sc-button--danger',draft===0)};
 body.querySelector('[data-price-add-order]')?.addEventListener('click',()=>{closeAccountItemEditor();openOrder(Number(selectedTableId||account?.table?.id||0),'account')});
 body.querySelectorAll('[data-modal-item-delta]').forEach(b=>b.addEventListener('click',()=>{const step=Number(b.dataset.modalItemDelta||0),current=accountAdjustmentDrafts.has(id)?Number(accountAdjustmentDrafts.get(id)):actual,next=Math.max(canCashier?0:group.paidTotal,Math.min(maxQuantity,current+step)),dist=accountServiceDistributionDrafts.has(id)?accountServiceDistributionDrafts.get(id):currentDist;accountAdjustmentDrafts.set(id,next);accountServiceDistributionDrafts.set(id,reconcileServiceDistribution(dist,next,preferredMode,(next<group.paidTotal&&canCashier)?undefined:group.paidDistribution));accountEditFeedback=null;renderAccountItemEditor()}));
 body.querySelectorAll('[data-modal-service-mode]').forEach(b=>b.addEventListener('click',()=>{const mode=String(b.dataset.modalServiceMode||'dine_in'),step=Number(b.dataset.modalServiceDelta||0),dist=accountServiceDistributionDrafts.has(id)?accountServiceDistributionDrafts.get(id):currentDist;accountServiceDistributionDrafts.set(id,transferServiceDistribution(dist,draft,mode,step,group.paidDistribution));accountEditFeedback=null;renderAccountItemEditor()}));
 body.querySelector('[data-modal-item-note]')?.addEventListener('input',e=>{e.target.value=human(e.target.value);accountItemNoteDrafts.set(id,e.target.value);const latestDist=accountServiceDistributionDrafts.has(id)?reconcileServiceDistribution(accountServiceDistributionDrafts.get(id),Number(accountAdjustmentDrafts.get(id)??actual),preferredMode,group.paidDistribution):currentDist;if(save)save.disabled=((Number(accountAdjustmentDrafts.get(id)??actual)===actual)&&serviceDistributionEqual(latestDist,currentDist)&&e.target.value.trim()===currentNote.trim())||(pendingEdit&&Number(accountAdjustmentDrafts.get(id)??actual)===0&&(group.pendingOrder?.items||[]).filter(x=>Number(x.quantity||0)>0).length<=group.lines.length)});
 body.querySelectorAll('[data-modal-adjust-reason]').forEach(b=>b.addEventListener('click',()=>{accountAdjustmentReasons.set(id,String(b.dataset.modalAdjustReason||'customer'));if(String(b.dataset.modalAdjustReason||'')!=='other')accountAdjustmentNotes.delete(id);renderAccountItemEditor()}));body.querySelector('[data-modal-adjust-note]')?.addEventListener('input',e=>{e.target.value=human(e.target.value);accountAdjustmentNotes.set(id,e.target.value)});
}
function openAccountItemEditor(id){const group=accountEditorGroup(id);if(!group)return;const line=group.anchor,preferredMode=String(line.fulfillment_mode||'dine_in')==='takeaway'?'takeaway':'dine_in';accountEditingItemId=Number(id);accountAdjustmentDrafts.set(id,Number(group.total||0));accountServiceDistributionDrafts.set(id,reconcileServiceDistribution(group.distribution,group.total,preferredMode,group.paidDistribution));accountItemNoteDrafts.set(id,human(group.note));accountEditFeedback=null;renderAccountItemEditor();const d=root.querySelector('[data-account-item-edit-dialog]');if(!window.SoknaUI?.showDialog?.(d,{focusTitle:true}))d?.showModal?.()}
function pendingOrderEditable(order){if(!order||!String(order.edit_signature||''))return false;const items=Array.isArray(order.items)?order.items:[];if(!items.length||items.length>30||items.some(item=>Number(item.item_id||0)<1||Number(item.quantity||0)<0||Number(item.quantity||0)>50))return false;const seen=new Set();for(const item of items){const key=Number(item.item_id||0)+'|'+String(item.fulfillment_mode||'dine_in')+'|'+Number(item.bundle_choice_item_id||0);if(seen.has(key))return false;seen.add(key)}return true}
function accountRound(r,index,total){
 const latest=index===total-1,items=Array.isArray(r.items)?r.items:[],state=roundState(r.status),time=L.time(r.created_at),orderId=Number(r.order_id||0),pendingGuest=['pending_approval','new'].includes(String(r.status||''))&&String(r.order_source||'')==='guest',registered=String(r.status||'accounted')==='accounted'?'ثبت‌شده':state,editable=pendingGuest?(canOrder&&mutationsAllowed()&&String(root.dataset.staffUiMode||'local')==='local'&&pendingOrderEditable(r)):(canOrder&&featureCommittedAdjust&&mutationsAllowed()&&String(r.status||'accounted')==='accounted'&&String(r.accounting_origin||'regular')!=='late_served');
 const title=pendingGuest?`سفارش مهمان ${L.integer(r.order_number||orderId)}`:`نوبت ${L.integer(r.round_index||index+1)}`;
 return `<section class="sc-hall-order-round${latest?' is-latest':''}${pendingGuest?' is-pending-approval':''}" data-order-round="${orderId}" data-round-state="${esc(String(r.status||'accounted'))}" ${pendingGuest?`data-pending-review-id="${orderId}"`:''}><header class="sc-hall-round-divider"><span aria-hidden="true"></span><strong>${title}</strong><small>${esc(registered)} · ${esc(time)}</small><span aria-hidden="true"></span></header>${r.customer_note? `<div class="sc-hall-round-note">${esc(r.customer_note)}</div>`:''}<div class="sc-hall-round-lines">${items.filter(l=>Number(l.quantity||0)>0).map(l=>accountLine({...l,order_id:orderId,order_number:r.order_number,order_source:r.order_source,order_status:r.status,created_at:r.created_at},editable)).join('')||'<div class="sc-empty">اقلام قابل نمایش برای این سفارش وجود ندارد.</div>'}</div></section>`
}
function pendingApprovalFooter(){
 const pending=(Array.isArray(account?.pending_orders)?account.pending_orders:[]).filter(o=>['pending_approval','new'].includes(String(o.status||'')));if(!pending.length)return '';
 const tableId=Number(account?.table?.id||0);
 const rows=pending.map(o=>{const id=Number(o.id||0),lines=(o.items||[]).filter(x=>Number(x.quantity||0)>0),inFlight=pendingOrderActionFlights.has(id),disabled=!canOrder||!mutationsAllowed()||!lines.length||inFlight,signatureReady=String(o.order_source||'guest')==='guest'&&pendingOrderEditable(o);
 return `<div class="sc-hall-pending-approval__row" data-pending-approval-order="${id}"><div class="sc-hall-pending-approval__copy"><strong>سفارش ${L.integer(o.order_number||id)}</strong><small>${L.integer(lines.length)} قلم · ${L.integer(lines.reduce((n,x)=>n+Number(x.quantity||0),0))} عدد · ${money(o.total_amount||0)}</small></div><div class="sc-hall-pending-approval__actions"><button type="button" class="sc-button" data-pending-approve="${id}" data-pending-table="${tableId}" ${disabled?'disabled':''}>تأیید سفارش</button><button type="button" class="sc-button sc-button--secondary" data-pending-reject="${id}" data-pending-table="${tableId}" ${disabled?'disabled':''}>رد سفارش</button></div>${signatureReady?'':'<small class="sc-hall-pending-approval__hint">ویرایش این سفارش در دسترس نیست؛ وضعیت آن را بررسی کنید.</small>'}</div>`
 }).join('');
 return `<section class="sc-hall-pending-account sc-hall-pending-approval" data-pending-approval><header class="sc-pending-review-heading"><strong>تعیین تکلیف سفارش مهمان</strong><small>پس از بررسی اقلام بالا، سفارش را تأیید یا رد کنید.</small><b>${L.integer(pending.length)} سفارش</b></header>${rows}</section>`
}
function accountPriceChangeRows(){
 // Local already projects price changes by item_id and historical/current prices.
 // Do not collapse distinct SKUs or sizes solely because their display names match.
 const raw=Array.isArray(account?.price_changes)?account.price_changes:[],grouped=new Map();
 for(const row of raw){
  const itemId=Number(row.item_id||0),name=String(row.name||'').trim()||'محصول',recorded=Number(row.recorded_price),current=Number(row.current_price),quantity=Number(row.quantity||0);
  if(!Number.isSafeInteger(recorded)||recorded<0||!Number.isSafeInteger(current)||current<0||recorded===current||!Number.isSafeInteger(quantity)||quantity<=0)continue;
  const identity=itemId>0?`item:${itemId}`:`legacy:${name}`;
  const key=JSON.stringify([identity,recorded,current]),prior=grouped.get(key);
  if(prior)prior.quantity+=quantity;
  else grouped.set(key,{item_id:itemId,name,recorded_price:recorded,current_price:current,quantity});
 }
 return [...grouped.values()];
}
function accountPriceChangeSummary(){
 const changes=accountPriceChangeRows();if(!changes.length)return '';
 const count=new Set(changes.map(x=>x.item_id>0?`item:${x.item_id}`:`legacy:${x.name}`)).size;
 return `<section class="sc-hall-account-price-change" data-account-price-change><div><strong>قیمت ${L.integer(count)} محصول پس از ثبت حساب تغییر کرده است.</strong><small>اقلام موجود با قیمت زمان ثبت باقی می‌مانند.</small></div><button type="button" class="sc-button sc-button--secondary" data-price-details>جزئیات تغییر قیمت</button></section>`;
}
function openAccountPriceChanges(){
 const changes=accountPriceChangeRows();if(!changes.length)return;
 const dialog=document.createElement('dialog');dialog.className='sc-price-review-dialog';dialog.setAttribute('aria-label','تغییر قیمت اقلام حساب');
 dialog.innerHTML=`<div class="sc-price-review-head"><strong>تغییرات قیمت · میز ${L.integer(account?.table?.table_number||account?.table?.id||0)}</strong><button type="button" class="sc-icon-button" data-price-close aria-label="بستن">×</button></div><p class="sc-price-review-note">قیمت سفارش ثبت‌شده تغییر نمی‌کند. سفارش جدید با قیمت فعلی ثبت می‌شود.</p><div class="sc-price-review-rows">${changes.map(x=>`<div class="sc-price-review-row"><strong>${esc(x.name)}</strong><small>${L.integer(x.quantity||0)} عدد</small><span>هنگام ثبت: <b>${money(x.recorded_price)}</b></span><span>اکنون: <b>${money(x.current_price)}</b></span></div>`).join('')}</div><button type="button" class="sc-button" data-price-close>بستن</button>`;
 document.body.append(dialog);dialog.addEventListener('close',()=>dialog.remove(),{once:true});dialog.querySelectorAll('[data-price-close]').forEach(btn=>btn.addEventListener('click',()=>dialog.close()));
 if(window.SoknaUI?.showDialog)window.SoknaUI.showDialog(dialog,{focusTitle:true});else dialog.showModal();
}

function accountNotices(){const html=accountPriceChangeSummary();return html?`<div class="sc-hall-account-notices">${html}</div>`:''}

// Cancellation stays one modal and one POST; all safety rules are server-owned.
// Public is currently projection/read-only; do not display a control that cannot commit.
const cancelUiAvailable=()=>canOrder&&mutationsAllowed()&&String(root.dataset.staffUiMode||'local')==='local';
const cancellationCandidates=()=>{
 const out=[];const seen=new Set();
 for(const [index,r] of (Array.isArray(account?.order_rounds)?account.order_rounds:[]).entries()){
  const id=Number(r.order_id||0),status=String(r.status||'accounted');
  if(!Number.isSafeInteger(id)||id<1||seen.has(id)||!['accounted','new','pending_approval'].includes(status)||String(r.accounting_origin||'regular')==='late_served')continue;
  seen.add(id);out.push({id,label:`نوبت ${L.integer(r.round_index||index+1)}`});
 }
 for(const p of (Array.isArray(account?.pending_orders)?account.pending_orders:[])){
  const id=Number(p.id||p.order_id||0),status=String(p.status||'pending_approval');
  if(!Number.isSafeInteger(id)||id<1||seen.has(id)||!['new','pending_approval'].includes(status))continue;
  seen.add(id);out.push({id,label:`سفارش منتظر تأیید · ${L.integer(id)}`});
 }
 return out;
};
const cancelDialog=root.querySelector('[data-account-cancel-dialog]'),cancelForm=cancelDialog?.querySelector('[data-account-cancel-form]'),cancelRound=cancelDialog?.querySelector('[data-account-cancel-round]'),cancelStatus=cancelDialog?.querySelector('[data-account-cancel-status]'),cancelSubmit=cancelDialog?.querySelector('[data-account-cancel-submit]');
let cancellationSubmitting=false,cancellationUncertain=false;
function cancelStatusMessage(message){if(!cancelStatus)return;cancelStatus.textContent=message;cancelStatus.hidden=!message;}
function cancelScopeChanged(){const one=cancelDialog?.querySelector('input[name="hall_cancel_scope"][value="round"]')?.checked;if(cancelRound){cancelRound.disabled=!one;cancelRound.closest('label').hidden=!one;}}
function openCancellationDialog(){
 if(!cancelUiAvailable())return;
 const sessionId=Number(account?.table?.session_id||0),rows=cancellationCandidates();if(!sessionId||!rows.length)return;
 cancellationUncertain=false;cancelStatusMessage('');if(cancelSubmit)cancelSubmit.disabled=false;
 cancelDialog.dataset.sessionId=String(sessionId);cancelDialog.dataset.tableId=String(Number(account?.table?.id||0));
 cancelDialog.dataset.expectedIds=rows.map(x=>x.id).join(',');
 if(cancelRound)cancelRound.innerHTML=rows.map(x=>`<option value="${x.id}">${esc(x.label)}</option>`).join('');
 const one=cancelDialog.querySelector('input[name="hall_cancel_scope"][value="round"]');if(one)one.checked=true;
 cancelScopeChanged();const reason=cancelDialog.querySelector('[data-account-cancel-reason]');if(reason)reason.value='';
 if(window.SoknaUI?.showDialog)window.SoknaUI.showDialog(cancelDialog,{focusTitle:true});else cancelDialog?.showModal?.();
}
async function submitCancellation(){
 if(cancellationSubmitting||cancellationUncertain||!cancelUiAvailable())return;
 const sessionId=Number(cancelDialog?.dataset.sessionId||0),tableId=Number(cancelDialog?.dataset.tableId||0);
 if(!sessionId||sessionId!==Number(account?.table?.session_id||0)||tableId!==Number(account?.table?.id||0)){
  cancelStatusMessage('حساب میز تغییر کرده است؛ پنجره را ببندید و دوباره باز کنید.');return;
 }
 const scope=cancelDialog.querySelector('input[name="hall_cancel_scope"]:checked')?.value||'round';
 const orderId=Number(cancelRound?.value||0),expectedIds=(cancelDialog.dataset.expectedIds||'').split(',').map(Number).filter(x=>x>0),fresh=cancellationCandidates().map(x=>x.id);
 if(fresh.length!==expectedIds.length||fresh.some(x=>!expectedIds.includes(x))){cancelStatusMessage('نوبت‌های سفارش تغییر کرده‌اند؛ پنجره را دوباره باز کنید.');return;}
 const selected=scope==='round'?[orderId]:expectedIds;
 if(!selected.length||selected.some(x=>!expectedIds.includes(x))){cancelStatusMessage('نوبت معتبر انتخاب نشده است.');return;}
 const reason=String(cancelDialog.querySelector('[data-account-cancel-reason]')?.value||'').trim();
 const requestId=clientRequestId('cancel-selection');cancellationSubmitting=true;
 if(cancelSubmit)cancelSubmit.disabled=true;cancelStatusMessage('در حال ثبت لغو…');
 try{
  const response=await mutate({action:'order_cancel_selection',session_id:sessionId,scope,order_id:scope==='round'?orderId:0,expected_order_ids:expectedIds,request_id:requestId,reason});
  const cancelled=(Array.isArray(response?.cancelled_order_ids)?response.cancelled_order_ids:[]).map(Number);
  if(response?.success!==true||response?.status!=='cancelled'||Number(response.session_id)!==sessionId||
     selected.length!==cancelled.length||selected.some(id=>!cancelled.includes(id)))throw new Error('رسید لغو با درخواست مطابقت ندارد؛ وضعیت حساب را بررسی کنید.');
  cancelDialog.close();await load();
  const failed=(response.results||[]).some(x=>['failed','blocked','unavailable'].includes(String(x.preparation_notice_status||'')));
  toast(failed?'لغو ثبت شد؛ فیش لغو آماده‌سازی ارسال نشده یا نیازمند بررسی است. در صورت نیاز به ایستگاه اطلاع دهید.':`لغو ${L.integer(cancelled.length)} نوبت انجام شد.`,failed?'warning':'success','لغو سفارش',!failed);
 }catch(err){
  if(err?.unknown_outcome&&!err?.definitive_response){
   cancellationUncertain=true;cancelStatusMessage('نتیجه ارسال نامشخص است. برای جلوگیری از لغو دوباره، درخواست تکرار نمی‌شود؛ وضعیت حساب را تازه و بررسی کنید.');
   try{await load()}catch{}
  }else {cancelStatusMessage(err?.message||'لغو سفارش انجام نشد.');if(cancelSubmit)cancelSubmit.disabled=false;}
 }finally{cancellationSubmitting=false;}
}
cancelForm?.addEventListener('submit',e=>{e.preventDefault();void submitCancellation()});
cancelDialog?.querySelectorAll('input[name="hall_cancel_scope"]').forEach(x=>x.addEventListener('change',cancelScopeChanged));
cancelDialog?.querySelectorAll('[data-account-cancel-close]').forEach(x=>x.addEventListener('click',()=>{if(!cancellationSubmitting)cancelDialog.close()}));
cancelDialog?.addEventListener('cancel',e=>{if(cancellationSubmitting)e.preventDefault()});
function accountDisplayCounts(){
 const confirmedLines=Array.isArray(account?.lines)?account.lines:[],pending=(Array.isArray(account?.pending_orders)?account.pending_orders:[]).filter(o=>['pending_approval','new'].includes(String(o.status||''))),pendingLines=pending.flatMap(o=>(o.items||[]).filter(x=>Number(x.quantity||0)>0));
 return {lines:confirmedLines.length+pendingLines.length,quantity:confirmedLines.reduce((n,l)=>n+Number(l.quantity||0),0)+pendingLines.reduce((n,l)=>n+Number(l.quantity||0),0),rounds:(Array.isArray(account?.order_rounds)?account.order_rounds.length:0)+pending.length}
}
function accountRounds(){
 const confirmed=Array.isArray(account?.order_rounds)?account.order_rounds:[],pending=(Array.isArray(account?.pending_orders)?account.pending_orders:[]).filter(o=>['pending_approval','new'].includes(String(o.status||''))).map(o=>({round_index:0,order_id:Number(o.id||0),order_number:Number(o.order_number||0),status:String(o.status||''),order_source:String(o.order_source||'guest'),accounting_origin:'regular',created_at:String(o.created_at||''),total_amount:Number(o.total_amount||0),customer_note:String(o.note||''),items:Array.isArray(o.items)?o.items:[],edit_signature:String(o.edit_signature||'')}));
 const rounds=[...confirmed,...pending].sort((a,b)=>String(a.created_at||'').localeCompare(String(b.created_at||''))||Number(a.order_id||0)-Number(b.order_id||0));
 if(rounds.length)return rounds.map((r,i)=>accountRound({...r,round_index:i+1},i,rounds.length)).join('');
 return account?.lines?.length?`<div class="sc-hall-bill-flat-fallback">${account.lines.map(accountLine).join('')}</div>`:'<div class="sc-empty">هنوز قلم تأییدشده‌ای وارد حساب نشده است.</div>'
}
let moveStatusChecking=false,lastMoveStatusCheckAt=0;
// One read-only check per recovery window, never during a normal Hall refresh.
async function reconcileUnknownTableMove(){
 const pending=tableMoveUncertainTransfer;
 if(!pending||moveStatusChecking||Date.now()-lastMoveStatusCheckAt<12000)return;
 lastMoveStatusCheckAt=Date.now();moveStatusChecking=true;
 try{
  const query={request_id:pending.requestId,table_id:pending.sourceTableId,target_table_id:pending.targetTableId,expected_session_id:pending.sourceSessionId,expected_draft_id:pending.sourceDraftId||0,expected_draft_version:pending.sourceDraftVersion||0};
  const result=transport?.moveStatus?await transport.moveStatus(query):await request(`${api}?${new URLSearchParams({action:'table_move_status',...query})}`);
  // Another tab or request may have changed the pending operation while GET was in flight.
  if(!tableMoveUncertainTransfer||tableMoveUncertainTransfer.requestId!==pending.requestId)return;
  if(result?.state!=='committed')return; // absent/rejected/invalid are NEVER guessed into success.
  const proof=result.result||{};
  if(Number(proof.source_table_id)!==pending.sourceTableId||
     Number(proof.target_table_id)!==pending.targetTableId||
     Number(proof.source_session_id)!==pending.sourceSessionId||
     (pending.sourceSessionId>0?Number(proof.new_session_id||0)<1:
       Number(proof.new_session_id)!==0||Number(proof.moved_draft_id||0)!==pending.sourceDraftId)||
     String(proof.request_id||'')!==pending.requestId)return;
  rememberMoveState({...pending,phase:'committed',newSessionId:Number(proof.new_session_id),movedDraftId:Number(proof.moved_draft_id||0)});
  selectedTableId=pending.targetTableId;account=null;financeAccount=null;financeError='';updateUrl();
  setStatus('رسید انتقال تأیید شد؛ منتظر نمایش نشست جدید میز مقصد هستیم.','warning');
  await load();
 }catch(e){
  // A failed GET cannot safely release the guard or trigger a new POST.
  if(tableMoveUncertainTransfer?.requestId===pending.requestId)
   setStatus('استعلام نتیجهٔ انتقال فعلاً در دسترس نیست؛ انتقال دیگری ثبت نکن.','warning');
 }finally{moveStatusChecking=false}
}
function moveTargets(t){const locked=[...(tableMovePending?[tableMovePending.sourceTableId,tableMovePending.targetTableId]:[]),...(tableMoveUncertainTransfer?[tableMoveUncertainTransfer.sourceTableId,tableMoveUncertainTransfer.targetTableId]:[])];return (snap?.tables||[]).filter(x=>Number(x.id)!==Number(t.id)&&x.transfer_eligible===true&&!locked.includes(Number(x.id)))}
function chooseMoveTarget(t,targets){const d=root.querySelector('[data-table-move-dialog]'),grid=d?.querySelector('[data-table-move-grid]'),title=d?.querySelector('[data-table-move-title]'),copy=d?.querySelector('[data-table-move-copy]'),context=d?.querySelector('[data-table-move-context]'),confirm=d?.querySelector('[data-table-move-confirm]');if(!d||!grid||!confirm)return Promise.resolve(null);const sourceAmount=Number(t.session_id?financeAccount?.remaining_total??t.account_total??0:t.draft_total??0),sourceZone=String(t.zone_label||'').trim();title&&(title.textContent='انتقال حساب به میز دیگر');copy&&(copy.textContent='یک میز آزاد را انتخاب کنید؛ انتقال فقط پس از تأیید نهایی انجام می‌شود.');if(context)context.innerHTML=`<div><span>مبدأ</span><strong>میز ${L.integer(t.table_number||t.id)}</strong>${sourceZone?`<small>${esc(sourceZone)}</small>`:''}</div><div><span>مانده حساب</span><strong>${money(sourceAmount)}</strong></div><div><span>میزهای آزاد</span><strong>${L.integer(targets.length)}</strong></div>`;grid.replaceChildren();grid.dataset.moveCount=String(targets.length);grid.classList.toggle('is-many',targets.length>15);grid.classList.toggle('is-crowded',targets.length>20);d.dataset.moveCount=String(targets.length);let selected=0;const updateSelection=id=>{selected=Number(id||0);grid.querySelectorAll('[data-move-target]').forEach(btn=>{const on=Number(btn.dataset.moveTarget||0)===selected;btn.classList.toggle('is-selected',on);btn.setAttribute('aria-pressed',on?'true':'false')});const target=targets.find(x=>Number(x.id)===selected);confirm.disabled=!target;confirm.textContent=target?`انتقال به میز ${L.integer(target.table_number||target.id)}`:'انتخاب میز مقصد'};for(const x of targets){const b=document.createElement('button');b.type='button';b.className='sc-table-move-card';b.dataset.moveTarget=String(x.id);b.setAttribute('aria-pressed','false');b.setAttribute('aria-label',`انتخاب میز ${L.integer(x.table_number||x.id)}${x.zone_label?`، ${x.zone_label}`:''}`);b.innerHTML=`<small>میز آزاد</small><strong>${L.integer(x.table_number||x.id)}</strong><span>${x.zone_label?esc(x.zone_label):'بدون بخش'}</span>`;b.addEventListener('click',()=>updateSelection(x.id));grid.append(b)}return new Promise(resolve=>{let done=false;const finish=value=>{if(done)return;done=true;d.removeEventListener('close',closed);if(d.open)d.close();resolve(value)};const closed=()=>{if(!done){done=true;resolve(null)}};d.addEventListener('close',closed,{once:true});confirm.onclick=()=>selected&&finish(selected);d.querySelectorAll('[data-table-move-close]').forEach(b=>b.onclick=()=>finish(null));if(!window.SoknaUI?.showDialog?.(d,{focusTitle:true}))d.showModal()})}
async function moveTable(t){
 const sid=Number(t.session_id||0),draftId=Number(t.draft_id||0),draftVersion=Number(t.draft_version||0);
 if(!sid&&(!draftId||!draftVersion)){setStatus('ثبت موقت این میز نیاز به تازه‌سازی دارد.','warning');return}
 if(Number(t.pending_order_count||0)>0){setStatus('ابتدا سفارش‌های منتظر تأیید این میز را تعیین تکلیف کن.','warning');return}
 if(tableMoveSubmitting||(tableMovePending&&[tableMovePending.sourceTableId,tableMovePending.targetTableId].includes(Number(t.id)))||(tableMoveUncertainTransfer&&[tableMoveUncertainTransfer.sourceTableId,tableMoveUncertainTransfer.targetTableId].includes(Number(t.id)))||(tableMoveUncertainSessionId>0&&tableMoveUncertainSessionId===sid)){setStatus('نتیجه انتقال قبلی هنوز در حال بررسی است. ابتدا وضعیت حساب را تازه کن؛ انتقال دیگری ثبت نکن.','warning');return}
 if(!mutationsAllowed()){setStatus('ارتباط ثبت عملیات آماده نیست؛ انتقال میز ارسال نشد.','warning');return}
 const targets=moveTargets(t);
 if(!targets.length){setStatus('میز آزادی برای انتقال وجود ندارد.','warning');return}
 const picked=await chooseMoveTarget(t,targets);if(!picked)return;
 const target=targets.find(x=>Number(x.id)===Number(picked));if(!target)return;
 if(tableMoveSubmitting)return;
 if(!mutationsAllowed()){setStatus('ارتباط ثبت عملیات قطع شد؛ انتقال میز ارسال نشد.','warning');return}
 const requestId=clientRequestId('hall-move');
 const moveIdentity={sourceTableId:Number(t.id),sourceSessionId:sid,sourceDraftId:draftId,sourceDraftVersion:draftVersion,targetTableId:Number(target.id),requestId,savedAt:Date.now()};
 let result;tableMoveSubmitting=true;
 try{
  result=await mutate({action:'table_move',table_id:Number(t.id),target_table_id:Number(target.id),expected_session_id:sid,expected_draft_id:draftId,expected_draft_version:draftVersion,request_id:requestId});
 }catch(e){
  if(e?.unknown_outcome===true||String(e?.code||'')==='request_pending'||(!e?.definitive_response&&!e?.code)){
   rememberMoveState({...moveIdentity,phase:'unknown'});
   setStatus('نتیجه انتقال میز هنوز قطعی نیست. پیش از درخواست مجدد، وضعیت میز مبدأ و مقصد را تازه کن.','warning');
   toast('نتیجه انتقال نامشخص است؛ انتقال دیگری ثبت نکن.','warning','تغییر میز');return {state:'unknown'};
  }
  throw e;
 }finally{tableMoveSubmitting=false}
 const targetId=Number(result?.target_table_id||0),newSessionId=Number(result?.new_session_id||0),movedDraftId=Number(result?.moved_draft_id||0);
 if(targetId!==Number(target.id)||(sid>0?newSessionId<1:(newSessionId!==0||movedDraftId!==draftId))){
  // Never treat an incomplete/malformed ACK as a confirmed move.
  rememberMoveState({...moveIdentity,phase:'unknown'});
  setStatus('پاسخ انتقال کامل نیست؛ وضعیت واقعی میزها را بررسی کن و دوباره انتقال نفرست.','warning');
  toast('پاسخ انتقال کامل نیست؛ نتیجه انتقال نیازمند بررسی است.','warning','تغییر میز');
  return {state:'unknown'};
 }
 // Do not present an old Public projection as a fresh account after a committed transfer.
 rememberMoveState({...moveIdentity,phase:'committed',targetTableId:targetId,newSessionId,movedDraftId});
 completedMoveSource=Number(t.table_number||t.id);selectedTableId=targetId;account=null;financeAccount=null;financeError='';updateUrl();
  showMobileAccount({record:true});
 await load();
 if(tableMovePending){setStatus('انتقال در لوکال ثبت شد؛ نمایش حساب میز مقصد منتظر همگام‌سازی پابلیک است.','warning');toast('انتقال ثبت شد؛ منتظر به‌روزرسانی نمایش میز مقصد هستیم.','warning','تغییر میز')}
 else toast(result.message||'حساب به میز جدید منتقل شد.','success','تغییر میز',true);
 return {state:'committed',targetTableId:targetId};
}


function stageOrderItem(button){const id=Number(button?.dataset.itemId||0),actual=Number(button?.dataset.itemActual||0),delta=Number(button?.dataset.itemStageDelta||0);if(id<1)return;const current=accountAdjustmentDrafts.has(id)?Number(accountAdjustmentDrafts.get(id)):actual,next=Math.max(0,Math.min(99,current+delta));accountAdjustmentDrafts.set(id,next);accountEditFeedback=null;renderAccountItemEditor()}
async function commitPendingGuestOrderEdit(orderItemId,group,next,nextDist,nextNote){
 const order=group?.pendingOrder;if(!order||!Number(order.id||0)||!String(order.edit_signature||'')){toast('نسخه سفارش برای ویرایش معتبر نیست؛ حساب را تازه کنید.','warning','ویرایش سفارش مهمان');await load();return}
 if(String(root.dataset.staffUiMode||'local')!=='local'||!canOrder||!mutationsAllowed())return;
 const groupIds=new Set((group.lines||[]).map(x=>Number(x.order_item_id||0))),items=[];let emitted=false;
 for(const source of (order.items||[])){
  const sourceId=Number(source.order_item_id||0);
  if(groupIds.has(sourceId)){
   if(emitted)continue;emitted=true;
   for(const mode of ['dine_in','takeaway']){const quantity=Number(nextDist?.[mode]||0);if(quantity>0)items.push({id:Number(source.item_id||0),quantity,expected_price:Number(source.unit_price||0),note:nextNote,fulfillment_mode:mode,bundle_choice_item_id:Number(source.bundle_choice_item_id||0)})}
   continue;
  }
  const quantity=Number(source.quantity||0);if(quantity>0)items.push({id:Number(source.item_id||0),quantity,expected_price:Number(source.unit_price||0),note:String(source.note||''),fulfillment_mode:String(source.fulfillment_mode||'dine_in'),bundle_choice_item_id:Number(source.bundle_choice_item_id||0)});
 }
 if(!items.length){toast('برای حذف همه اقلام، از دکمه «رد سفارش» استفاده کنید.','warning','ویرایش سفارش مهمان');return}
 if(items.length>30||items.some(x=>x.id<1||x.quantity<1||x.quantity>50)){toast('تعداد یا ساختار اقلام برای ذخیره معتبر نیست.','warning','ویرایش سفارش مهمان');return}
 const key=adjustmentReason(orderItemId),label=adjustmentReasonLabel(orderItemId),extra=String(accountAdjustmentNotes.get(orderItemId)||'').trim(),reason=(key==='other'&&extra)?`${label} — ${extra}`:label;
 const payload={action:'pending_order_edit',order_id:Number(order.id),expected_signature:String(order.edit_signature),items,reason};
 let result;try{result=await mutate(payload)}catch(error){if(error?.code==='order_changed'){toast('سفارش هم‌زمان تغییر کرده است؛ اطلاعات تازه بارگذاری شد. دوباره بررسی کنید.','warning','ویرایش سفارش مهمان');await load();return}throw error}
 accountAdjustmentDrafts.delete(orderItemId);accountAdjustmentReasons.delete(orderItemId);accountAdjustmentNotes.delete(orderItemId);accountAdjustmentModes.delete(orderItemId);accountServiceDistributionDrafts.delete(orderItemId);accountItemNoteDrafts.delete(orderItemId);accountEditingItemId=0;closeAccountItemEditor();await load();toast(result.message||'تغییرات سفارش منتظر تأیید ذخیره شد.','success','سفارش مهمان');
}
async function commitOrderItemAdjustment(button){
 const orderItemId=Number(button?.dataset.itemAdjustApply||0),group=accountEditorGroup(orderItemId),line=group?.anchor,current=Number(group?.total??button?.dataset.itemActual??0),name=String(line?.name||button?.dataset.itemName||'قلم سفارش'),next=accountAdjustmentDrafts.has(orderItemId)?Number(accountAdjustmentDrafts.get(orderItemId)):current,preferredMode=String(line?.fulfillment_mode||'dine_in')==='takeaway'?'takeaway':'dine_in',currentDist=group?.distribution||{dine_in:current,takeaway:0},nextDist=accountServiceDistributionDrafts.has(orderItemId)?reconcileServiceDistribution(accountServiceDistributionDrafts.get(orderItemId),next,preferredMode,(group&&next<group.paidTotal&&canCashier)?undefined:group?.paidDistribution):reconcileServiceDistribution(currentDist,next,preferredMode,(group&&next<group.paidTotal&&canCashier)?undefined:group?.paidDistribution),currentNote=human(String(group?.note||line?.note||'')),nextNote=accountItemNoteDrafts.has(orderItemId)?String(accountItemNoteDrafts.get(orderItemId)).trim():currentNote.trim();
 if(orderItemId<1||(next===current&&serviceDistributionEqual(nextDist,currentDist)&&nextNote===currentNote.trim()))return;
 if(Number(group?.pendingOrderId||0)>0){await commitPendingGuestOrderEdit(orderItemId,group,next,nextDist,nextNote);return}
 if(group&&!canCashier&&(next<group.paidTotal||nextDist.dine_in<group.paidDistribution.dine_in||nextDist.takeaway<group.paidDistribution.takeaway)){toast('برگشت وجه فقط با دسترسی صندوق مجاز است.','warning','اصلاح سفارش');return;}
 const key=adjustmentReason(orderItemId),label=adjustmentReasonLabel(orderItemId),extra=String(accountAdjustmentNotes.get(orderItemId)||'').trim(),reason=(key==='other'&&extra)?`${label} — ${extra}`:label;
 const payload={action:'order_item_adjust',order_item_id:orderItemId,quantity:next,fulfillment_quantities:{dine_in:Number(nextDist.dine_in||0),takeaway:Number(nextDist.takeaway||0)},item_note:nextNote,reason,request_id:clientRequestId('order-adjust')};
 let result;try{result=await mutate(payload)}catch(e){if(e.code!=='refund_confirmation_required'||!canCashier||!e.details?.quote)throw e;
 const tenderLabels={cash:'نقد',pos:'کارت‌خوان',bank_transfer:'انتقال بانکی'},split=Object.entries(e.details.tenders||{}).map(([k,v])=>`${tenderLabels[k]||k}: ${finalMoney(v)}`).join('، ');
 const ok=await SoknaUI.confirm('تأیید برگشت وجه',`مبلغ برگشت بر اساس رسید اصلی: ${finalMoney(e.details.amount)}${split?' ('+split+')':''}. فقط پس از بازگرداندن وجه، ثبت را تأیید کنید.` ,true);if(!ok)return;
 result=await mutate({...payload,request_id:clientRequestId('order-refund'),refund_confirmed:true,refund_quote:e.details.quote});}

 accountAdjustmentDrafts.delete(orderItemId);accountAdjustmentReasons.delete(orderItemId);accountAdjustmentNotes.delete(orderItemId);accountAdjustmentModes.delete(orderItemId);accountServiceDistributionDrafts.delete(orderItemId);accountItemNoteDrafts.delete(orderItemId);const feedbackId=Number(result.display_order_item_id||orderItemId);accountEditingItemId=next>0?feedbackId:0;
 let tone='success',message='اصلاح سفارش ثبت شد.';if(result.preparation_ack_required){tone='warning';message='اصلاح ثبت شد؛ بخش آماده‌سازی باید تغییر را تأیید کند.'}else if(Number(result.correction_print_job_id||0)>0){if(String(result.correction_print_status||'')==='blocked'){tone='warning';message='اصلاح ثبت شد؛ اصلاحیه چاپ ثبت شده اما مقصد چاپ آماده نیست.'}else message='اصلاح ثبت شد؛ اصلاحیه آماده‌سازی در صف چاپ قرار گرفت.'}
 accountEditFeedback=next>0?{id:feedbackId,tone,message}:null;closeAccountItemEditor();await load()
}
async function reprintPreparationRound(orderId){if(orderId<1)return;const result=await mutate({action:'order_reprint',order_id:orderId,request_id:clientRequestId('prep-reprint')});const status=String(result.status||'');if(status==='pending'||status==='reserved'||status==='claimed'||status==='started'){toast('چاپ مجدد در صف چاپ قرار گرفت.','success','فیش آماده‌سازی');return}if(status==='blocked'){toast('درخواست ثبت شد اما مقصد چاپ آماده نیست؛ وضعیت چاپ را بررسی کن.','warning','فیش آماده‌سازی');return}toast('وضعیت درخواست چاپ: '+(status||'ثبت‌شده'),'info','فیش آماده‌سازی')}
async function reprintPreparationFromMenu(){
 // Use only accounted orders from this open table session; never silently choose the last round.
 const selectedSessionId=Number(account?.table?.session_id||0),selectedTableId=Number(account?.table?.id||0);
 const rounds=(Array.isArray(account?.order_rounds)?account.order_rounds:[])
   .filter(r=>Number(r.order_id)>0&&String(r.status||'accounted')==='accounted'&&String(r.accounting_origin||'regular')!=='late_served')
   .filter(r=>!Array.isArray(r.items)||r.items.some(i=>Number(i.quantity||0)>0&&String(i.preparation_station||'other')!=='none'))
   .sort((a,b)=>Number(a.round_index||0)-Number(b.round_index||0)||Number(a.order_id)-Number(b.order_id));
 if(!rounds.length||selectedSessionId<1||selectedTableId<1){toast('فیش آماده‌سازی قابل چاپی برای این حساب باز وجود ندارد.','warning','چاپ مجدد');return}
 if(rounds.length===1){
   if(Number(account?.table?.session_id||0)!==selectedSessionId||Number(account?.table?.id||0)!==selectedTableId)return;
   await reprintPreparationRound(Number(rounds[0].order_id));return;
 }
 const choices=[{label:'چاپ کل فیش · همه نوبت‌های حساب باز',value:'all'},
   ...rounds.map(r=>({label:`نوبت ${L.integer(r.round_index||1)} · سفارش ${L.integer(r.order_number||r.order_id)}`,value:String(r.order_id)}))];
 const picked=await SoknaUI.choose('فیش آماده‌سازی',choices,{message:'«چاپ کل فیش» یک فیش یکپارچه می‌سازد؛ یا فقط یک نوبت را انتخاب کنید.',layout:'list'});
 if(picked===null)return;
 // A table can be closed, transferred or replaced while the chooser is open.
 if(Number(account?.table?.session_id||0)!==selectedSessionId||Number(account?.table?.id||0)!==selectedTableId){toast('حساب میز تغییر کرده است؛ دوباره انتخاب کنید.','warning','چاپ مجدد');return}
 if(picked==='all'){
   const result=await mutate({action:'order_reprint',scope:'all',session_id:selectedSessionId,table_id:selectedTableId,request_id:clientRequestId('prep-reprint-all')});
   const printStatus=String(result.status||'');
   if(printStatus==='blocked')toast('درخواست کل فیش ثبت شد اما مقصد چاپ آماده نیست؛ وضعیت چاپ را بررسی کنید.','warning','فیش آماده‌سازی');
   else if(['pending','reserved','claimed','started'].includes(printStatus))toast('چاپ کل فیش در یک کار در صف چاپ قرار گرفت.','success','فیش آماده‌سازی');
   else toast('وضعیت درخواست چاپ کل فیش: '+(printStatus||'ثبت‌شده'),'info','فیش آماده‌سازی');
   return;
 }
 const orderId=Number(picked);
 if(!rounds.some(r=>Number(r.order_id)===orderId))return;
 await reprintPreparationRound(orderId);
}
async function reprintCustomerReceiptFromMenu(){const receipts=Array.isArray(financeAccount?.receipts)?financeAccount.receipts:[];if(!receipts.length){toast('هنوز فیش مشتری ثبت‌شده‌ای برای چاپ مجدد وجود ندارد.','warning','چاپ مجدد');return}let settlementId=Number(receipts[0].id||0);if(receipts.length>1){const picked=await SoknaUI.choose('فیش مشتری',receipts.map(r=>({label:`${r.invoice_number||'فیش مشتری'} · ${money(r.total||0)}`,value:String(r.id)})),{message:'کدام سند دوباره چاپ شود؟'});if(picked===null)return;settlementId=Number(picked||0)}if(settlementId<1)return;const j=await financeMutate({action:'receipt_reprint',settlement_id:settlementId,request_id:clientRequestId('receipt-reprint')});const st=String(j.result?.status||'');if(st==='blocked')toast('درخواست ثبت شد اما مقصد چاپ آماده نیست؛ وضعیت چاپ را بررسی کن.','warning','فیش مشتری');else toast('فیش مشتری برای چاپ مجدد ارسال شد.','success','فیش مشتری')}
// One customer receipt action: before settlement use preview (no invoice/settlement),
// after settlement reprint the existing financial receipt.
async function printCustomerReceiptFromMenu(){
 const pending=Number(financeAccount?.remaining_total||0)>0;
 if(pending){await printOpenAccountFromMenu();return}
 await reprintCustomerReceiptFromMenu();
}
async function printOpenAccountFromMenu(){
 const sessionId=Number(account?.table?.session_id||0),a=financeAccount;
 if(!canCashier||!featureSettlement||!mutationsAllowed()||sessionId<1||!a||Number(a.session?.id||0)!==sessionId){toast('حساب مالی به‌روز نیست؛ ابتدا حساب را دوباره باز کنید.','warning','صورتحساب اولیه');return}
 if(Number(a.remaining_total||0)<1){toast('این حساب مانده پرداخت‌نشده ندارد.','warning','صورتحساب اولیه');return}
 const j=await financeMutate({action:'account_preview_print',session_id:sessionId,expected_session_id:sessionId,expected_remaining_total:Number(a.remaining_total),expected_signature:String(a.signature||''),request_id:clientRequestId('account-preview')});
 const status=String(j.result?.status||'');
 if(status==='blocked')toast('صورتحساب اولیه ثبت شد اما مقصد چاپ آماده نیست. وضعیت چاپ را بررسی کنید.','warning','صورتحساب اولیه');
 else toast('صورتحساب اولیه (بدون ثبت تسویه) برای چاپ ارسال شد.','success','صورتحساب اولیه');
}
function closePrintMenu(){const menu=accountPane.querySelector('[data-account-print-menu]'),toggle=accountPane.querySelector('[data-account-print-toggle]');if(menu)menu.hidden=true;if(toggle)toggle.setAttribute('aria-expanded','false')}
// Rare and destructive cancellation actions stay out of the normal round header.
// This only controls visibility: permission, receipts, refund and station safeguards remain server-side.
function closeRoundActions(returnFocus=false){
 const open=accountPane.querySelector('[data-round-actions-menu]:not([hidden])');
 if(!open)return;
 open.hidden=true;
 const toggle=accountPane.querySelector(`[data-round-actions-toggle="${Number(open.closest('[data-order-round]')?.dataset.orderRound||0)}"]`);
 toggle?.setAttribute('aria-expanded','false');
 if(returnFocus)toggle?.focus({preventScroll:true});
}
let accountLoadSeq=0,hallLoadSeq=0,accountDraftScope='',hallBackgroundInFlight=false;
const localOrderIntent=transport?.orderTransport?.localIntentV1===true?transport.orderTransport:null;
const pendingOrderIntent=id=>localOrderIntent?.pendingFinalizationForTable(Number(id))||null;
let localAccountFresh=false;
const localFinanceReady=()=>!localOrderIntent||(localAccountFresh&&!pendingOrderIntent(selectedTableId));
function invalidateLocalFinance(){
 if(!localOrderIntent)return;localAccountFresh=false;
 for(const b of accountPane.querySelectorAll('[data-account-settle],[data-account-discount],[data-account-print-customer],[data-account-followup-open]'))b.disabled=true;
}
function showOrderReadbackStatus(id){
 if(!localOrderIntent||Number(id)!==Number(selectedTableId))return;
 const pending=pendingOrderIntent(id);
 if(pending){
   setStatus(pending.phase==='committed'?'سفارش ثبت شد؛ در انتظار بازخوانی همان سفارش و حساب میز.':'نتیجه ثبت قبلی هنوز مشخص نیست؛ همان ثبت را پیگیری کنید.','warning');
   status.dataset.orderReadback=String(id);
 }else if(status.dataset.orderReadback===String(id)){setStatus('');delete status.dataset.orderReadback}
}
function exactOrderReadbackFailure(pending,latest,snapshotTable,financial,requireFinance){
 if(pending?.phase!=='committed')return 'intent_not_committed';
 const r=pending.result||{},oid=Number(r.order_id),sid=Number(r.session_id);
 if(!Number.isSafeInteger(oid)||oid<1||!Number.isSafeInteger(sid)||sid<1)return 'intent_identity_invalid';
 if(Number(latest?.table?.id)!==Number(pending.table_id)||Number(latest.table.session_id)!==sid||Number(snapshotTable?.session_id)!==sid)return 'table_session_mismatch';
 if(!Array.isArray(latest.order_rounds)||!Array.isArray(latest.lines))return 'account_collections_missing';
 const rounds=latest.order_rounds,lines=latest.lines;
 const round=rounds.find(x=>Number(x.order_id)===oid&&String(x.status||'accounted')==='accounted');
 // The identity is immutable, but a legitimate subsequent adjustment can change its amount.
 // Verify the current coherent bill, rather than freezing the historical ACK amount.
 if(!round)return 'order_round_missing';
 if(Number(round.order_number)!==Number(r.order_number))return 'order_number_mismatch';
 if(!Number.isSafeInteger(Number(round.quantity_count))||Number(round.quantity_count)<1)return 'order_quantity_invalid';
 if(Number(snapshotTable.account_total)!==Number(latest.table.account_total)||Number(snapshotTable.order_round_count)!==Number(latest.table.order_round_count))return 'snapshot_totals_mismatch';
 const roundCount=Number(latest.table.order_round_count);
 // The Hall display omits accounted orders whose every item has been reduced to zero.
 // They still exist in the financial account; only positive-value rounds are rendered.
 if(!Number.isSafeInteger(roundCount)||roundCount<rounds.length)return 'order_round_projection_mismatch';
 if(new Set(rounds.map(x=>Number(x.order_id))).size!==rounds.length)return 'duplicate_order_round';
 if(rounds.reduce((sum,x)=>sum+Number(x.total_amount),0)!==Number(latest.table.account_total))return 'round_totals_mismatch';
 if(rounds.some(x=>{const ls=lines.filter(l=>Number(l.order_id)===Number(x.order_id));return ls.length!==Number(x.item_count)||ls.reduce((n,l)=>n+Number(l.quantity),0)!==Number(x.quantity_count)||ls.reduce((n,l)=>n+Number(l.line_total),0)!==Number(x.total_amount)}))return 'round_lines_mismatch';
 // A concurrent guest order legitimately makes finance unavailable until approval.
 // Keep approval visible, while the separate financial guard keeps settlement disabled.
 const guestCount=Number(latest.table.pending_order_count||0);
 if(guestCount!==Number(snapshotTable.pending_order_count||0))return 'pending_order_count_mismatch';
 if(requireFinance&&guestCount===0){
   if(!financial)return 'finance_account_missing';
   if(Number(financial.session?.id)!==sid||!String(financial.signature||'')||!Array.isArray(financial.orders)||!Array.isArray(financial.items))return 'finance_account_shape_mismatch';
   if(financial.orders.length!==roundCount||financial.items.length!==lines.length)return 'finance_collection_mismatch';
   if(new Set(financial.orders.map(o=>Number(o.id))).size!==financial.orders.length)return 'finance_order_identity_mismatch';
   if(financial.orders.reduce((sum,o)=>sum+Number(o.total_amount),0)!==Number(latest.table.account_total))return 'finance_order_totals_mismatch';
   const representedOrders=new Set(rounds.map(x=>Number(x.order_id)));
   if(rounds.some(x=>!financial.orders.some(o=>Number(o.id)===Number(x.order_id)&&Number(o.total_amount)===Number(x.total_amount))))return 'finance_order_mismatch';
   if(financial.orders.some(o=>!representedOrders.has(Number(o.id))&&(Number(o.total_amount)!==0||!Array.isArray(o.items)||o.items.length!==0)))return 'finance_unrepresented_order_mismatch';
   if(!Number.isSafeInteger(snapshotTable.account_remaining_total)||snapshotTable.account_remaining_total!==Number(financial.remaining_total)||Number(financial.subtotal)!==Number(latest.table.account_total))return 'finance_snapshot_mismatch';
   if(lines.some(l=>!financial.items.some(f=>Number(f.order_item_id??f.id)===Number(l.order_item_id)&&Number(f.order_id)===Number(l.order_id)&&Number(f.quantity)===Number(l.quantity)&&Number(f.line_total)===Number(l.line_total)&&Number(f.paid_quantity||0)===Number(l.paid_quantity||0))))return 'finance_item_mismatch';
 }
 return null;
}

// Drafts belong to one table session, not merely one reusable table number.
function accountScope(tableId,sessionId){const table=Number(tableId),session=Number(sessionId);return Number.isSafeInteger(table)&&table>0&&Number.isSafeInteger(session)&&session>0?`${table}:${session}`:''}
function resetAccountEditorForSession(){
 closeAccountItemEditor();closeDiscountDialog();
 accountAdjustmentDrafts.clear();accountAdjustmentReasons.clear();accountAdjustmentNotes.clear();accountAdjustmentModes.clear();
 accountServiceDistributionDrafts.clear();accountItemNoteDrafts.clear();accountEditFeedback=null;
 discountOpen=false;discountDraftType='percent';discountDraftValue='';accountBillScrollTop=0;
}

async function loadFinanceAccount(sessionId,loadSeq=accountLoadSeq){
    financeAccount=null;financeError='';
    if(!canCashier||sessionId<1)return;
    const pending=Array.isArray(account?.pending_orders)?account.pending_orders.length:Number(account?.table?.pending_order_count||0);
    if(pending>0){financeError='ابتدا سفارش تازه را تأیید یا رد کنید.';return;}
    // A fully refunded account can have no visible lines but still needs financial closure.
    try{
        const j=await request(`${financeApi}?action=account&session_id=${encodeURIComponent(sessionId)}`);
        if(loadSeq!==accountLoadSeq||Number(account?.table?.id)!==Number(selectedTableId)||Number(account?.table?.session_id)!==sessionId)return;
        const candidate=j.account||null;
        // Do not display or settle a cached/replayed financial account for another session.
        if(!candidate||Number(candidate.session?.id||0)!==sessionId)throw new Error('پاسخ مالی با نشست این میز تطبیق ندارد؛ اطلاعات را دوباره دریافت کنید.');
        financeAccount=candidate;
    }catch(e){
        if(loadSeq===accountLoadSeq&&Number(account?.table?.id)===Number(selectedTableId)&&Number(account?.table?.session_id)===sessionId)financeError=e.message||'حساب مالی آماده نیست.';
    }
}

// QA10: append-only correction of an existing unpaid-only grant. The server
// verifies administrator role, frozen unpaid cohort, receipt watermark and
// account signature. No receipt is edited and no payment is automatically refunded.
const correctionDialog=root.querySelector('[data-hall-correction-dialog]'),correctionForm=root.querySelector('[data-hall-correction-form]');
let correctionPreviewSeq=0,correctionPreviewTimer=0,correctionPreviewSnapshot=null,correctionUnknown=false;
const correctionNode=key=>correctionDialog?.querySelector(`[data-correction-${key}]`);
// Persist only the identity and expected amounts of an unresolved correction.
// A separate key per intent avoids losing another tab's pending record.
const correctionStoragePrefix='sokna.hall.discount-correction.v1:'+financeApi+':';
const correctionSessionId=()=>Number(financeAccount?.session?.id||0);
const correctionStorageKey=(sid,id)=>correctionStoragePrefix+sid+':'+id;
function correctionPending(sid){
 if(!canAdmin||!canCashier||!Number.isSafeInteger(sid)||sid<1)return [];
 const prefix=correctionStoragePrefix+sid+':',pending=[];
 try{
  for(let i=0;i<localStorage.length;i++){
   const k=localStorage.key(i);if(!k?.startsWith(prefix))continue;
   const v=JSON.parse(localStorage.getItem(k)),r=v?.request,x=v?.expected;
   if(!v||!r||!x||r.session_id!==sid||k!==correctionStorageKey(sid,v.id)||!/^remaining-discount-correction-[a-zA-Z0-9-]{8,90}$/.test(v.id)||
    !Number.isSafeInteger(r.grant_id)||r.grant_id<1||![null,'fixed','percent'].includes(r.discount_type)||
    ![r.discount_value,x.discount,x.total].every(n=>Number.isSafeInteger(n)&&n>=0))return null;
   pending.push(v);
  }
  return pending;
 }catch{return null}
}
function rememberCorrection(id,r,x){
 const pending=correctionPending(r.session_id);
 if(pending===null||pending.length)throw new Error('ابتدا نتیجه اصلاحیه قبلی را پیگیری کنید؛ ثبت جدید انجام نشد.');
 const key=correctionStorageKey(r.session_id,id),record={id,request:{session_id:r.session_id,grant_id:r.grant_id,discount_type:r.discount_type,discount_value:r.discount_value},expected:{discount:x.discount,total:x.total}};
 try{localStorage.setItem(key,JSON.stringify(record));if(!localStorage.getItem(key))throw Error('storage');}
 catch{throw new Error('ذخیره شناسه پیگیری ممکن نیست؛ اصلاحیه ارسال نشد.');}
 return record;
}
function forgetCorrection(record){
 // Do not clear any other unresolved intent.
 localStorage.removeItem(correctionStorageKey(record.request.session_id,record.id));
}
async function followCorrection(){
 const sid=correctionSessionId(),pending=correctionPending(sid);
 if(pending===null)throw new Error('خواندن شناسه پیگیری ممکن نیست؛ بررسی مالی لازم است.');
 if(!pending.length)return;
 let remaining=0,abandoned=0;
 for(const entry of pending){
  try{
   let checked=await reconcileCorrectionRequest(entry.id,entry.request,entry.expected);
   if(checked.state==='unconfirmed'&&correctionSessionId()===sid){
    const confirmed=await SoknaUI.confirm('تعیین تکلیف اصلاحیه','نتیجه هنوز مشخص نیست. سرور ابتدا ثبت قبلی را بررسی می‌کند؛ اگر ثبت نشده باشد، همان درخواست را برای همیشه لغو می‌کند. هیچ مبلغی تغییر نمی‌کند. تعیین تکلیف شود؟');
    if(confirmed&&correctionSessionId()===sid){
     const response=await financeMutate({action:'discount_correction_abandon',session_id:sid,request_id:entry.id});
     checked=verifyCorrectionState(response?.result||{},entry.id,entry.request,entry.expected);
    }
   }
   if(checked.state==='committed'||checked.state==='abandoned'){forgetCorrection(entry);if(checked.state==='abandoned')abandoned++;}else remaining++;
  }catch{remaining++}
 }
 if(correctionSessionId()!==sid)return;
 if(remaining){setStatus('نتیجه اصلاحیه هنوز تأیید نشده است. ثبت مجدد انجام ندهید؛ دوباره پیگیری کنید.','warning');return;}
 correctionUnknown=false;closeCorrectionDialog();await loadAccount(selectedTableId);
 toast(abandoned?'درخواست ثبت‌نشده تعیین تکلیف شد؛ مانده و رسیدها تغییر نکردند.':'نتیجه اصلاحیه قبلی تأیید شد؛ رسیدهای قبلی بدون تغییر هستند.','success');
}

function correctionInput(){
 const type=String(correctionNode('type')?.value||'percent'),input=correctionNode('value');
 const raw=type==='none'?0:(type==='fixed'
  ?window.SoknaFinalAmountCurrency?.parseInput?.(input?.value||'',false):numericValue(input?.value||0));
 const value=raw===null||!Number.isSafeInteger(raw)?-1:Number(raw);
 return {session_id:Number(financeAccount?.session?.id||0),discount_type:type==='none'?null:type,
  discount_value:value,expected_signature:String(financeAccount?.signature||''),
  grant_id:Number(financeAccount?.session?.remaining_discount_grant?.id||0),
  previous_discount_amount:Number(financeAccount?.session?.remaining_discount_grant?.amount||0)};
}
function correctionKey(r){return [r.session_id,r.discount_type??'none',r.discount_value,r.expected_signature,r.grant_id,r.previous_discount_amount].join('|')}
function correctionValid(r){return canAdmin&&canCashier&&r.session_id>0&&r.grant_id>0&&/^[a-f0-9]{64}$/.test(r.expected_signature)&&
 (r.discount_type===null?r.discount_value===0:r.discount_type==='percent'?Number.isInteger(r.discount_value)&&r.discount_value>=1&&r.discount_value<=100:
 r.discount_type==='fixed'&&Number.isSafeInteger(r.discount_value)&&r.discount_value>0)}
function verifyCorrectionPreview(data,r){
 const x=data?.result||data||{};
 const number=k=>Number.isSafeInteger(Number(x[k]))?Number(x[k]):NaN;
 const subtotal=number('subtotal'),discount=number('discount_amount'),net=number('net'),tax=number('tax'),total=number('total');
 if(number('session_id')!==r.session_id||number('replaces_grant_id')!==r.grant_id||number('previous_discount_amount')!==r.previous_discount_amount||
  (x.discount_type??null)!==r.discount_type||number('discount_value')!==r.discount_value||
  String(x.expected_signature||'')!==r.expected_signature||![subtotal,discount,net,tax,total].every(Number.isFinite)||
  subtotal<=0||discount<0||discount>subtotal||net!==subtotal-discount||tax<0||total!==net+tax||
  (r.discount_type===null&&discount!==0)||(r.discount_type==='fixed'&&discount!==r.discount_value))
  throw new Error('پیش‌نمایش اصلاحیه با سند یا مانده فعلی تطبیق ندارد؛ حساب را تازه‌سازی کنید.');
 return {subtotal,discount,net,tax,total};
}
function closeCorrectionDialog(){clearTimeout(correctionPreviewTimer);correctionPreviewSeq++;correctionPreviewSnapshot=null;
 if(correctionDialog?.open)correctionDialog.close();if(correctionUnknown&&account?.table)renderAccount()}
function correctionPreview(){
 if(!correctionDialog||!financeAccount||correctionUnknown)return;
 const r=correctionInput(),seq=++correctionPreviewSeq,valid=correctionValid(r),remove=r.discount_type===null;
 const valueRow=correctionNode('value-row'),valueLabel=correctionNode('value-label'),input=correctionNode('value'),apply=correctionNode('apply'),status=correctionNode('status');
 if(valueRow)valueRow.hidden=remove;if(input)input.required=!remove;
 if(valueLabel)valueLabel.textContent=r.discount_type==='percent'?'درصد جدید':`مبلغ جدید (تومان)`;
 if(input){if(r.discount_type==='fixed')input.dataset.moneyInput='1';else delete input.dataset.moneyInput;}
 correctionPreviewSnapshot=null;if(apply)apply.disabled=true;clearTimeout(correctionPreviewTimer);
 for(const k of ['base','amount','tax','total']){const node=correctionNode(k);if(node)node.textContent='—'}
 if(status)status.textContent=!valid?'برای اصلاح، شناسه حساب معتبر و مقدار تخفیف صحیح لازم است.':'در حال دریافت پیش‌نمایش مستقل از سرور…';
 if(!valid||correctionUnknown)return;
 correctionPreviewTimer=setTimeout(async()=>{
  try{const data=await financeMutate({action:'discount_correction_preview',session_id:r.session_id,discount_type:r.discount_type,discount_value:r.discount_value});
   if(seq!==correctionPreviewSeq||correctionKey(correctionInput())!==correctionKey(r))return;
   const v=verifyCorrectionPreview(data,r);
   for(const [key,moneyValue] of [['base',v.subtotal],['amount',v.discount],['tax',v.tax],['total',v.total]]){const n=correctionNode(key);if(n)n.textContent=finalMoney(moneyValue)}
   correctionPreviewSnapshot={key:correctionKey(r),values:v};
   if(status)status.textContent='پیش‌نمایش معتبر است؛ برای ثبت، دلیل اصلاح را وارد کنید.';
   const reason=String(correctionNode('reason')?.value||'').trim();if(apply)apply.disabled=[...reason].length<4;
  }catch(e){if(seq!==correctionPreviewSeq)return;if(status)status.textContent=e?.message||'پیش‌نمایش اصلاحیه دریافت نشد.';if(apply)apply.disabled=true}
 },180);
}
function openCorrectionDialog(){
 if(!canAdmin||!canCashier||!correctionDialog||!financeAccount?.session?.remaining_discount_grant||!mutationsAllowed())return;
 const pending=correctionPending(correctionSessionId());if(pending===null||pending.length){setStatus('ابتدا نتیجه اصلاحیه قبلی را پیگیری کنید.','warning');renderAccount();return;}
 correctionUnknown=false;correctionPreviewSnapshot=null;correctionNode('type').value='percent';correctionNode('value').value='';correctionNode('reason').value='';
 correctionNode('previous').textContent=finalMoney(Number(financeAccount.session.remaining_discount_grant.amount||0));
 correctionPreview();if(!window.SoknaUI?.showDialog?.(correctionDialog,{initialFocus:'[data-correction-value]'}))correctionDialog.showModal();
}
/** A lost POST response is not permission to submit another financial correction.
 * GET status is read-only; "unconfirmed" may still mean a pending commit.
 */
async function reconcileCorrectionRequest(requestId,request,expected){
 const q=new URLSearchParams({action:'discount_correction_status',session_id:String(request.session_id),request_id:requestId});
 const response=await requestJsonCorrectionStatus(q);
 return verifyCorrectionState(response?.result||{},requestId,request,expected);
}
function verifyCorrectionState(payload,requestId,request,expected){
 const saved=payload?.result||{};
 if(payload.state==='abandoned'){
  if(Number(payload.session_id)!==request.session_id||String(payload.request_id)!==requestId||payload.retry_safe!==false)throw new Error('نتیجه لغو درخواست با شناسه پیگیری مطابقت ندارد.');
  return {state:'abandoned'};
 }
 if(payload.state!=='committed')return {state:'unconfirmed'};
 if(Number(payload.session_id)!==request.session_id||Number(saved.grant_id)!==request.grant_id||
   Number(saved.revision_id)<1||!Number.isSafeInteger(Number(saved.revision_id))||
   (saved.discount_type??null)!==request.discount_type||Number(saved.discount_value)!==request.discount_value||
   Number(saved.discount_amount)!==expected.discount||Number(saved.remaining_total_at_correction)!==expected.total)
   throw new Error('سند پیدا شد اما مشخصات آن با اصلاحیه مورد انتظار یکسان نیست؛ بررسی مالی لازم است.');
 return {state:'committed',saved};
}
async function requestJsonCorrectionStatus(q){return request(`${financeApi}?${q.toString()}`)}
async function applyCorrection(){
 if(!canAdmin||!canCashier||!correctionDialog||correctionUnknown)throw new Error('امکان ثبت اصلاحیه در این نشست وجود ندارد.');
 const r=correctionInput(),reason=String(correctionNode('reason')?.value||'').trim(),prior=correctionPreviewSnapshot;
 if([...reason].length<4)throw new Error('دلیل اصلاح حداقل چهار حرف لازم دارد.');
 if(!correctionValid(r)||!prior||prior.key!==correctionKey(r))throw new Error('پیش‌نمایش معتبر اصلاحیه موجود نیست.');
 const fresh=verifyCorrectionPreview(await financeMutate({action:'discount_correction_preview',session_id:r.session_id,discount_type:r.discount_type,discount_value:r.discount_value}),r);
 if(prior.key!==correctionKey(correctionInput())||fresh.total!==prior.values.total||fresh.tax!==prior.values.tax||fresh.discount!==prior.values.discount)
  throw new Error('پیش‌نمایش حساب تغییر کرد؛ اصلاحیه ارسال نشد.');
 const confirm=await SoknaUI.confirm('تأیید ثبت اصلاحیه مالی',`مبلغ تخفیف مانده از ${finalMoney(r.previous_discount_amount)} به ${finalMoney(fresh.discount)} تغییر می‌کند. رسیدهای قبلی ثابت می‌مانند و هیچ وجهی بازپرداخت نمی‌شود. ثبت شود؟`);
 if(!confirm)return;
 if(prior.key!==correctionKey(correctionInput()))throw new Error('حساب یا ورودی اصلاحیه تغییر کرده است؛ ثبت انجام نشد.');
 const requestId=clientRequestId('remaining-discount-correction');
 const pendingRecord=rememberCorrection(requestId,r,fresh);
 correctionPreviewSnapshot=null;correctionUnknown=true;const submit=correctionNode('apply');if(submit)submit.disabled=true;
 let result;
 try{
  result=await financeMutate({action:'discount_correction',session_id:r.session_id,discount_type:r.discount_type,
   discount_value:r.discount_value,expected_signature:r.expected_signature,reason,request_id:requestId});
  const saved=result?.result||result||{};
  if(!Number.isSafeInteger(Number(saved.revision_id))||Number(saved.revision_id)<1||Number(saved.grant_id)!==r.grant_id||
    Number(saved.discount_amount)!==fresh.discount||Number(saved.remaining_total_at_correction??saved.remaining_total)!==fresh.total)
   throw new Error('نتیجه ثبت با پیش‌نمایش تطبیق ندارد.');
 }catch(e){
  // Only an explicit application-level rejection that guarantees no commit may release the fence.
  const rejected=e?.definitive_response===true&&[403,409,422].includes(e.http_status)&&[
   'discount_correction_abandoned','discount_correction_forbidden','discount_correction_reason_required','discount_preview_required','discount_account_changed',
   'discount_cohort_changed','remaining_discount_missing','discount_legacy_correction_review','paid_after_discount_grant','nothing_remaining','discount_readback_mismatch'
  ].includes(e.code);
  if(rejected){forgetCorrection(pendingRecord);correctionUnknown=false;if(correctionSessionId()===r.session_id){closeCorrectionDialog();await loadAccount(selectedTableId);}throw e;}
  try{const checked=await reconcileCorrectionRequest(requestId,r,fresh);if(checked.state==='committed')result={result:checked.saved};else result=null;}
  catch{result=null;}
  if(!result){
   const message='نتیجه اصلاحیه تأیید نشده است. ثبت مجدد نکنید؛ پس از بستن پنجره، «پیگیری اصلاحیه» را انتخاب کنید.';
   if(correctionSessionId()===r.session_id){if(correctionNode('status'))correctionNode('status').textContent=message;setStatus(message,'warning');renderAccount();}
   return;
  }
 }
 forgetCorrection(pendingRecord);correctionUnknown=false;
 if(correctionSessionId()===r.session_id){closeCorrectionDialog();await loadAccount(selectedTableId);}
 toast('اصلاحیه مستقل مانده ثبت شد. رسیدهای قبلی تغییر نکردند.','success');
}
if(correctionDialog){
 correctionDialog.querySelectorAll('[data-correction-close]').forEach(b=>b.addEventListener('click',closeCorrectionDialog));
 correctionNode('type')?.addEventListener('change',()=>{correctionNode('value').value='';correctionPreview()});
 correctionNode('value')?.addEventListener('input',e=>{e.target.value=human(e.target.value);correctionPreview()});
 correctionNode('reason')?.addEventListener('input',()=>{const r=correctionInput(),reason=String(correctionNode('reason')?.value||'').trim();const b=correctionNode('apply');if(b)b.disabled=!correctionPreviewSnapshot||correctionPreviewSnapshot.key!==correctionKey(r)||[...reason].length<4||correctionUnknown});
 correctionForm?.addEventListener('submit',e=>{e.preventDefault();const b=correctionNode('apply');if(b)SoknaUI.busy(b,applyCorrection).catch(err=>actionError(err,'اصلاح تخفیف مانده انجام نشد')).finally(()=>{if(correctionUnknown)b.disabled=true})});
}

const discountDialog=root.querySelector('[data-hall-discount-dialog]'),discountForm=root.querySelector('[data-hall-discount-form]');let discountPreviewTimer=0,discountPreviewSeq=0,discountPreviewValid=false,discountPreviewSnapshot=null;
/* R277 FIN-20261118-001: never apply a discount from a stale or unit-mismatched preview.
   The server owns money; no inferred x10 rial/toman conversion is permitted. */
function discountRequest(){
 const sessionId=Number(financeAccount?.session?.id||0),type=String(discountDraftType||'percent'),input=discountDialog?.querySelector('[data-discount-value]');
 // Hall discounts use canonical toman; card-terminal conversion is confined to settlement.
 const fixedAmount=type==='fixed';
 let value=fixedAmount?window.SoknaFinalAmountCurrency?.parseInput?.(input?.value||'',false):numericValue(input?.value||0);
 if(value===null||!Number.isSafeInteger(value))value=-1;
 value=value<0?-1:(type==='percent'?(value>100?-1:value):Math.max(0,Math.trunc(value)));
 const partial=Number(financeAccount?.receipt_count||0)>0;
 const base=Math.max(0,Number(partial?Number(financeAccount?.remaining_subtotal||0)-Number(financeAccount?.remaining_discount||0):financeAccount?.subtotal)||0);
 const expectedSignature=partial?String(financeAccount?.signature||''):'';
 return {session_id:sessionId,discount_type:type,discount_value:value,subtotal:base,
   expected_signature:expectedSignature,preview_authority_valid:!partial||/^[0-9a-f]{64}$/.test(expectedSignature)};
}
function discountRequestKey(req){return [req.session_id,req.discount_type,req.discount_value,req.subtotal,req.expected_signature].join('|')}
function verifyDiscountResponse(raw,req){
 const r=raw?.result||raw||{},actual=(v)=>Number.isSafeInteger(Number(v))?Number(v):NaN;
 const session=actual(r.session_id),value=actual(r.discount_value),subtotal=actual(r.subtotal),discount=actual(r.discount_amount),net=actual(r.net),tax=actual(r.tax),total=actual(r.total);
 if(session!==req.session_id||String(r.discount_type||'')!==req.discount_type||value!==req.discount_value||subtotal!==req.subtotal||
    (req.expected_signature&&String(r.expected_signature||'')!==req.expected_signature)||![discount,net,tax,total].every(Number.isFinite)||discount<0||discount>subtotal||net!==subtotal-discount||tax<0||total!==net+tax||(req.discount_type==='fixed'&&discount!==req.discount_value))
  throw new Error('پیش‌نمایش با مبلغ واردشده یا حساب فعلی مطابقت ندارد؛ تخفیف اعمال نشد. اطلاعات حساب را تازه‌سازی کنید.');
 return {session_id:session,discount_type:req.discount_type,discount_value:value,subtotal,discount_amount:discount,net,tax,total};
}
function discountPreview(){
 if(!discountDialog||!financeAccount)return;
 const req=discountRequest(),{discount_type:type,discount_value:value,subtotal:base}=req;
 const input=discountDialog.querySelector('[data-discount-value]'),label=discountDialog.querySelector('[data-discount-input-label]'),apply=discountDialog.querySelector('[data-discount-apply]'),baseEl=discountDialog.querySelector('[data-discount-base]'),amountEl=discountDialog.querySelector('[data-discount-amount]'),taxEl=discountDialog.querySelector('[data-discount-tax]'),taxRow=discountDialog.querySelector('[data-discount-tax-row]'),netEl=discountDialog.querySelector('[data-discount-net]'),statusEl=discountDialog.querySelector('[data-discount-preview-status]');
 discountDialog.querySelectorAll('[data-discount-type]').forEach(b=>{const on=String(b.dataset.discountType)===type;b.classList.toggle('is-active',on);b.setAttribute('aria-pressed',on?'true':'false')});
 if(label)label.textContent=type==='percent'?'درصد تخفیف':`مبلغ تخفیف (تومان)`;
 if(input){input.placeholder=type==='percent'?'مثلاً ۱۰':`مبلغ به تومان`;if(type==='percent')delete input.dataset.moneyInput;else input.dataset.moneyInput='1';L.humanizeNumericInput?.(input)}
 if(baseEl)baseEl.textContent=finalMoney(base);if(amountEl)amountEl.textContent='—';if(taxRow)taxRow.hidden=true;if(taxEl)taxEl.textContent='—';if(netEl)netEl.textContent=value>0?'در حال محاسبه…':'—';
 if(statusEl){statusEl.hidden=value===0&&req.preview_authority_valid;statusEl.textContent=!req.preview_authority_valid?'امضای حساب مالی موجود نیست؛ حساب را تازه‌سازی کنید.':value<0?(type==='percent'?'درصد تخفیف باید عدد صحیح بین ۱ تا ۱۰۰ باشد.':'مبلغ تخفیف باید عدد صحیح معتبر به تومان باشد.'):value>0?'در حال محاسبه مبلغ نهایی…':''}
 discountPreviewValid=false;discountPreviewSnapshot=null;if(apply)apply.disabled=true;clearTimeout(discountPreviewTimer);const seq=++discountPreviewSeq;if(value<=0||req.session_id<=0||!req.preview_authority_valid)return;
 discountPreviewTimer=setTimeout(async()=>{try{
   const j=await financeMutate({action:'discount_preview',session_id:req.session_id,discount_type:type,discount_value:value});
   if(seq!==discountPreviewSeq)return;
   const r=verifyDiscountResponse(j,req);
   if(discountRequestKey(discountRequest())!==discountRequestKey(req))throw new Error('ورودی یا اطلاعات حساب هنگام دریافت پیش‌نمایش تغییر کرد؛ محاسبه را تکرار کنید.');
   if(baseEl)baseEl.textContent=finalMoney(r.subtotal);if(amountEl)amountEl.textContent=`− ${finalMoney(r.discount_amount)}`;
   if(taxRow)taxRow.hidden=false;if(taxEl)taxEl.textContent=finalMoney(r.tax);if(netEl)netEl.textContent=finalMoney(r.total);
   if(statusEl){statusEl.hidden=true;statusEl.textContent=''}
   discountPreviewSnapshot={key:discountRequestKey(req),response:r};discountPreviewValid=true;if(apply)apply.disabled=false;
  }catch(e){if(seq!==discountPreviewSeq)return;if(netEl)netEl.textContent='—';if(amountEl)amountEl.textContent='—';if(statusEl){statusEl.hidden=false;statusEl.textContent=e?.message||'محاسبه مبلغ نهایی انجام نشد.'}discountPreviewValid=false;discountPreviewSnapshot=null;if(apply)apply.disabled=true}
 },160);
}
function openDiscountDialog(){if(!discountDialog||!financeAccount||!localFinanceReady())return;
 if(financeAccount.session?.remaining_discount_grant){toast('تخفیف مانده قبلاً ثبت شده است؛ برای اصلاح آن به مسئول مالی مراجعه کنید.','warning');return;}const partial=Number(financeAccount.receipt_count||0)>0;const currentType=String(financeAccount.session?.discount_type||''),currentValue=Number(financeAccount.session?.discount_value||0),hasCurrent=Boolean(currentType&&currentValue>0);discountDraftType=partial?'percent':(currentType||'percent');discountDraftValue=partial?'':(hasCurrent?String(currentValue):'');const input=discountDialog.querySelector('[data-discount-value]'),current=discountDialog.querySelector('[data-discount-current]'),currentLabel=discountDialog.querySelector('[data-discount-current-label]');if(input)input.value=partial?'':human(discountDraftValue);if(current)current.hidden=!hasCurrent;if(currentLabel&&hasCurrent)currentLabel.textContent=currentType==='percent'?`${L.integer(currentValue)}٪`:`${finalMoney(currentValue)}`;
 const baseCaption=discountDialog.querySelector('[data-discount-base]')?.previousElementSibling;
 if(baseCaption)baseCaption.textContent=partial?'مانده خالص اقلام پرداخت‌نشده (قبل از مالیات)':'جمع سفارش‌ها';
 const description=discountDialog.querySelector('.sc-hall-discount-head p');
 if(description)description.textContent=partial?'تخفیف جدید فقط از مانده خالص پرداخت‌نشده کسر می‌شود؛ تخفیف قبلی و رسیدها ثابت می‌مانند.':'مبلغ قابل پرداخت را پیش از ثبت بررسی کنید.';
 const remove=discountDialog.querySelector('[data-discount-remove]');
 if(remove)remove.hidden=partial||!hasCurrent;
 discountPreview();if(!window.SoknaUI?.showDialog?.(discountDialog,{initialFocus:'[data-discount-value]'}))discountDialog.showModal()}
function closeDiscountDialog(){clearTimeout(discountPreviewTimer);discountPreviewSeq++;discountPreviewValid=false;discountPreviewSnapshot=null;if(discountDialog?.open)discountDialog.close()}
async function applyHallDiscount(){
 if(!financeAccount||!discountDialog)return;
 const req=discountRequest();if(!Number.isSafeInteger(req.discount_value)||req.discount_value<=0)throw new Error('مقدار تخفیف معتبر را با واحد انتخاب‌شده وارد کنید.');
 const expected=discountPreviewSnapshot;
 if(!discountPreviewValid||!expected||expected.key!==discountRequestKey(req))throw new Error('پیش‌نمایش معتبر همین مبلغ موجود نیست؛ دوباره محاسبه کنید.');
 // Require fresh server confirmation immediately before posting, to block an old response
 // that belongs to another amount, tax state, session, or payment state.
 const fresh=verifyDiscountResponse(await financeMutate({action:'discount_preview',session_id:req.session_id,discount_type:req.discount_type,discount_value:req.discount_value}),req);
 if(discountRequestKey(discountRequest())!==expected.key||fresh.discount_amount!==expected.response.discount_amount||fresh.total!==expected.response.total||fresh.tax!==expected.response.tax)
  throw new Error('پیش‌نمایش حساب تغییر کرد؛ تخفیف اعمال نشد. ابتدا حساب را تازه‌سازی کنید.');
 discountPreviewValid=false;discountPreviewSnapshot=null;
 const result=await financeMutate({action:'discount',session_id:req.session_id,discount_type:req.discount_type,discount_value:req.discount_value,
   expected_signature:req.expected_signature});
 const applied=result?.result||result||{};
 discountDraftType=req.discount_type;discountDraftValue=String(req.discount_value);
 closeDiscountDialog();await loadAccount(selectedTableId);
 // The write has happened, so do not retry it implicitly even if readback differs.
 if(Number(applied.discount_value)!==req.discount_value||String(applied.discount_type||'')!==req.discount_type||Number(applied.discount_amount)!==fresh.discount_amount)
  throw new Error('پاسخ ثبت تخفیف با پیش‌نمایش یکسان نیست؛ حساب تازه‌سازی شد. قبل از دریافت وجه، نتیجه را بررسی کنید.');
 /* Updated account total and discount are visible; do not repeat as a toast. */
}
async function removeHallDiscount(){if(!financeAccount)return;
 if(Number(financeAccount.receipt_count||0)>0)throw new Error('پس از ثبت پرداخت، حذف تخفیف فقط با سند مالی اصلاحی مجاز است.');await financeMutate({action:'discount',session_id:Number(financeAccount.session.id),discount_type:null,discount_value:0});discountDraftType='percent';discountDraftValue='';closeDiscountDialog();await loadAccount(selectedTableId);/* Visible total already confirms discount removal. */}
async function chooseSubscriber(){const q=await SoknaUI.prompt('حساب مشتری',{label:'نام یا موبایل مشتری'});if(!q)return 0;const j=await request(`${subscriberApi}?action=search&q=${encodeURIComponent(q)}`);const rows=Array.isArray(j.rows)?j.rows:[];if(!rows.length)throw new Error('مشتری پیدا نشد.');const picked=await SoknaUI.choose('انتخاب مشتری',rows.slice(0,8).map(r=>({label:`${r.name}${r.mobile?` · ${r.mobile}`:''}${r.balance!=null?` · مانده ${money(r.balance)}`:''}`,value:String(r.id)})),{message:'مشتری موردنظر را انتخاب کنید.'});return Number(picked||0)}
async function settleHallAccount(){if(!financeAccount||!featureSettlement||!mutationsAllowed()||!localFinanceReady())return;const sessionId=Number(financeAccount.session?.id||0);if(transport?.settleAccount){await transport.settleAccount(financeAccount,{table:account?.table||null});settlementRecoveryBySession.delete(sessionId);account=null;financeAccount=null;financeError='';selectedTableId=0;updateUrl();await load();return}if(!window.SoknaHallSettlement?.open)throw new Error('پنجره تسویه آماده نیست.');window.SoknaHallSettlement.open(financeAccount,{printPreferences:printQuickPreferences,accommodationEnabled:Boolean(snap?.accommodation_enabled),canManageConnections:Boolean(snap?.can_manage_connections),onRecoveryState:info=>{if(info)settlementRecoveryBySession.set(sessionId,info);else settlementRecoveryBySession.delete(sessionId);renderAccount()},onDetachFollowup:async info=>{await detachAccountForFollowup(info);},onComplete:async({closes})=>{settlementRecoveryBySession.delete(sessionId);account=null;financeAccount=null;financeError='';if(closes){selectedTableId=0;updateUrl()}await load()}})}
async function detachAccountForFollowup(recovery=null){if(!financeAccount||!mutationsAllowed()||!recovery)return;const s=financeAccount.session,defaultReason=String(recovery?.message||'').trim(),reason=defaultReason||await SoknaUI.prompt('آزاد کردن میز و پیگیری حساب',{label:'دلیل یا یادداشت پیگیری',value:'',placeholder:'مثلاً ارتباط اقامتگاه در دسترس نیست'});if(reason===null)return;const ok=await SoknaUI.confirm('آزاد کردن میز و پیگیری حساب','میز همین حالا آزاد می‌شود، اما حساب و مانده آن در بخش مالی باز می‌ماند تا بعداً تعیین تکلیف شود.');if(!ok)return;await financeMutate({action:'settlement_recovery_required',session_id:Number(s.id),destination:String(recovery.destination||''),code:String(recovery.code||'network_failed'),message:String(recovery.message||''),status:Number(recovery.status||0)});await financeMutate({action:'followup_detach',session_id:Number(s.id),reason:String(reason||''),destination:String(recovery?.destination||''),expected_session_id:Number(s.id),expected_remaining_total:Number(financeAccount.remaining_total||0),expected_signature:String(financeAccount.signature||'')});settlementRecoveryBySession.delete(Number(s.id));window.SoknaHallSettlement?.close?.();account=null;financeAccount=null;financeError='';selectedTableId=0;updateUrl();await load();/* The updated hall already shows the released table; no duplicate success toast. */}
function financeSummary(t){if(!financeAccount)return {label:'جمع سفارش‌های تأییدشده',amount:Number(t.account_total||0),gross:Number(t.account_total||0),discount:0,discountLabel:'',paid:0,tax:0};const a=financeAccount,type=String(a.session?.discount_type||''),value=Number(a.session?.discount_value||0),discount=Number(a.remaining_discount||0),gross=Number(a.remaining_subtotal||0),tax=Number(a.remaining_tax||0),paid=Number(a.paid_total||0),discountLabel=discount>0?(type==='percent'?`${L.integer(value)}٪`:'مبلغ'):'';return {label:'قابل پرداخت',amount:Number(a.remaining_total||0),gross,discount,discountLabel,paid,tax}}
async function closeEmptyTable(t){
 const tableId=Number(t?.id||0),sessionId=Number(t?.session_id||0);
 if(!tableId||!sessionId||!mutationsAllowed()){setStatus('ارتباط یا حساب میز آماده بستن نیست.','warning');return}
 const ok=await SoknaUI.confirm('بستن میز خالی','حساب این میز بدون سفارش و بدون ثبت پرداخت بسته می‌شود. ادامه می‌دهی؟');if(!ok)return;
 try{
  const result=await mutate({action:'table_close_empty',table_id:tableId,expected_session_id:sessionId,request_id:clientRequestId('empty-close')});
  if(result?.success!==true||Number(result.session_id)!==sessionId)throw new Error('نتیجه بستن حساب تأیید نشد؛ وضعیت میز را تازه کن.');
  toast('میز خالی بسته شد.','success','',true);selectedTableId=0;account=null;financeAccount=null;await load();
 }catch(err){actionError(err,'بستن میز خالی انجام نشد؛ وضعیت فعلی را تازه کن و بدون بررسی درخواست را تکرار نکن.');await load()}
}
// HALL-20261126-DISCOUNT-UI-02: one stable discount action, existing permission gates.
function renderDiscountAction(ready,lockedHint,financial){
 const pending=correctionPending(correctionSessionId());
 if(pending===null)return `<button class="sc-button sc-button--secondary sui-account-action" type="button" data-account-discount disabled title="خواندن شناسه پیگیری ممکن نیست؛ بررسی مالی لازم است.">${uiIcon('tag')}<span>بررسی اصلاحیه</span></button>`;
 if(pending.length)return `<button class="sc-button sc-button--secondary sui-account-action has-discount" type="button" data-account-discount data-account-discount-followup ${ready?'':'disabled'} title="استعلام و تعیین تکلیف درخواست قبلی؛ بدون ارسال مجدد">${uiIcon('tag')}<span>پیگیری اصلاحیه</span></button>`;
 const grant=financeAccount?.session?.remaining_discount_grant,canCorrect=Boolean(grant&&canAdmin&&canCashier&&ready);
 const hasGrant=Boolean(grant),disabled=!ready||(hasGrant&&!canCorrect),type=String(financeAccount?.session?.discount_type||''),value=Number(financeAccount?.session?.discount_value||0);
 const label=hasGrant?(canCorrect?'اصلاح تخفیف':'تخفیف ثبت‌شده'):(financial.discount>0?(type==='percent'&&value>0?`تخفیف ${L.integer(value)}٪`:'تخفیف‌دار'):'تخفیف');
 const hint=!ready?lockedHint:(hasGrant&&!canCorrect?'اصلاح تخفیف مانده در اختیار مدیر مالی است.':(hasGrant?'اصلاح تخفیف مانده':'تخفیف'));
 return `<button class="sc-button sc-button--secondary sui-account-action ${financial.discount>0||hasGrant?'has-discount':''}" type="button" data-account-discount ${canCorrect?'data-account-discount-correct':''} ${disabled?'disabled':''} title="${esc(hint)}">${uiIcon('tag')}<span>${esc(label)}</span></button>`;
}
function renderAccount(){if(pendingOrderIntent(selectedTableId)){renderPendingOrderAccount(selectedTableId);return}const currentBill=accountPane.querySelector('.sc-hall-bill-lines');if(currentBill)accountBillScrollTop=currentBill.scrollTop;if(!account?.table){renderAccountEmpty();return}const t=account.table,displayCounts=accountDisplayCounts(),pendingOrderActionRequired=(Array.isArray(account?.pending_orders)?account.pending_orders:[]).some(o=>['pending_approval','new'].includes(String(o.status||'')))||Number(t.pending_order_count||0)>0;if(!Number(t.session_id)){renderAccountEmpty(canOrder?'این میز آزاد است؛ با انتخاب «ثبت سفارش» حساب آن باز می‌شود.':'این میز آزاد است.');if(canOrder){const b=actionButton('ثبت سفارش',()=>openOrder(t.id,'hall-free'),'primary');accountPane.querySelector('.sc-hall-account__empty').append(b)}return}const emptyClosable=!financeAccount?.fully_credited_empty&&canOrder&&mutationsAllowed()&&!(account.lines||[]).length&&!(account.order_rounds||[]).length&&!(account.pending_orders||[]).length&&Number(t.pending_order_count||0)===0&&!Number(t.draft_id||0);const lastOrder=t.last_order_at?`آخرین سفارش ${ago(t.last_order_at)}`:'هنوز سفارش تأییدشده‌ای ندارد',hasAccounted=Boolean((account.order_rounds||[]).length||(account.lines||[]).length||financeAccount?.fully_credited_empty),canMove=canOrder&&featureTableMove&&!tableMovePending&&tableMoveUncertainSessionId!==Number(t.session_id||0)&&Number(t.pending_order_count||0)===0&&mutationsAllowed()&&moveTargets(t).length>0,financial=financeSummary(t),financeReady=canCashier&&featureSettlement&&mutationsAllowed()&&localFinanceReady()&&Boolean(financeAccount)&&hasAccounted,lockedHint=financeError||'حساب مالی آماده نیست.',prepAvailable=featureReprint&&canOrder&&(account.order_rounds||[]).some(r=>Number(r.order_id)>0&&String(r.status||'accounted')==='accounted'),customerAvailable=featureReprint&&canCashier&&Array.isArray(financeAccount?.receipts)&&financeAccount.receipts.length>0,accountPreviewAvailable=canCashier&&featureSettlement&&mutationsAllowed()&&localFinanceReady()&&Boolean(financeAccount)&&Number(financeAccount.remaining_total||0)>0&&hasAccounted,canCancelAccount=cancelUiAvailable()&&cancellationCandidates().length>0,showPrint=(featureReprint&&(canOrder||canCashier))||accountPreviewAvailable,liveTable=(snap?.tables||[]).find(x=>Number(x.id)===Number(t.id))||t,st=tableOperationalState(liveTable),recovery=settlementRecoveryBySession.get(Number(t.session_id||0))||null,alert=canCashier&&financeError?`<div class="sc-alert sc-alert--warning" role="status">حساب مالی اکنون قابل تأیید نیست؛ مبلغ اقلام زیر، مانده قطعی تسویه نیست. ${esc(financeError)}</div>`:'',summary=`<div class="sc-hall-payable sui-account-summary${financial.discount>0?' is-discounted':''}">${financial.discount>0||financial.tax>0?`<div class="sc-hall-summary-row"><span>${financial.paid>0?'مانده اقلام':'جمع اقلام'}</span><b>${money(financial.gross)}</b></div>`:''}${financial.discount>0?`<div class="sc-hall-summary-row is-discount"><span>تخفیف ${esc(financial.discountLabel)}</span><b>− ${money(financial.discount)}</b></div>`:''}${financial.tax>0?`<div class="sc-hall-summary-row is-tax"><span>مالیات</span><b>+ ${money(financial.tax)}</b></div>`:''}<div class="sc-hall-summary-row is-payable"><span>${esc(financial.label)}</span><strong class="sc-hall-payable-rial">${payableMoney(financial.amount)}</strong></div>${financial.paid>0?`<div class="sc-hall-summary-row is-paid"><span>پرداخت‌شده تا این لحظه</span><b>${money(financial.paid)}</b></div>`:''}</div>`,discountType=String(discountDraftType||financeAccount?.session?.discount_type||'percent'),discountValue=Number(financeAccount?.session?.discount_value||0),discountPopover='';accountPane.innerHTML=`<div class="sc-hall-account-card sui-account-panel"><header class="sc-hall-account-head sui-account-head is-selected"><div class="sc-hall-account-number sui-account-table-badge"><small>میز</small><strong>${L.integer(t.table_number||t.id)}</strong></div><div class="sc-hall-account-copy sui-account-identity"><strong class="sc-hall-account-title">حساب میز</strong><div class="sc-hall-account-context sui-account-meta">${String(t.zone_label||'').trim()?`<span>${esc(t.zone_label)}</span><i></i>`:''}<span class="is-emphasis">${esc(duration(t.started_at))}</span></div></div><div class="sc-hall-account-head-actions">${canCancelAccount?'<button class="sc-icon-button sc-hall-account-more" type="button" data-account-cancel-open aria-label="گزینه‌های لغو سفارش" title="گزینه‌های لغو سفارش">⋯</button>':''}${canMove?'<button class="sc-button sc-button--secondary sc-hall-context-action" type="button" data-account-move>تغییر میز</button>':''}${showPrint?`<div class="sc-hall-print-control" data-account-print-control><button class="sc-icon-button sc-hall-print-trigger" type="button" data-account-print-toggle aria-label="چاپ صورتحساب و فیش" aria-haspopup="menu" aria-expanded="false">${uiIcon('print')}</button><div class="sc-hall-print-menu" data-account-print-menu role="menu" hidden><button type="button" role="menuitem" data-account-print-preparation ${prepAvailable?'':'disabled'}><span>فیش آماده‌سازی</span><small>چاپ مجدد فیش ثبت‌شده</small></button><button type="button" role="menuitem" data-account-print-customer ${(accountPreviewAvailable||customerAvailable)?'':'disabled'}><span>فیش مشتری</span><small>${accountPreviewAvailable?'پیش از تسویه · بدون صدور فاکتور':customerAvailable?'چاپ مجدد فیش ثبت‌شده':'حساب آماده چاپ نیست'}</small></button></div></div>`:''}<button class="sc-icon-button" type="button" data-account-close aria-label="بستن حساب">×</button></div></header>${alert}${accountNotices()}<section class="sc-hall-bill sui-account-content"><div class="sc-hall-bill-head sui-account-section-head"><strong>نوبت‌های سفارش</strong><span>${L.integer(displayCounts.lines)} قلم · ${L.integer(displayCounts.quantity)} عدد${displayCounts.rounds?` · ${L.integer(displayCounts.rounds)} نوبت`:''}</span></div><div class="sc-order-cart__columns sc-account-columns" aria-hidden="true"><span>آیتم</span><span>تعداد</span><span>مبلغ</span></div><div class="sc-hall-bill-lines">${accountRounds()}</div></section>${pendingApprovalFooter()}<footer class="sc-hall-checkout sui-account-footer">${summary}${discountPopover}<div class="sc-hall-account-actions sui-account-actions">${canCashier&&featureSettlement?`<button class="sc-button sui-account-action is-primary" type="button" data-account-settle ${financeReady?'':`disabled title="${esc(lockedHint)}"`}>${uiIcon('ticket')}<span>تسویه</span></button>`:''}${canCashier&&featureDiscount?renderDiscountAction(financeReady,lockedHint,financial):''}${emptyClosable?'<button class="sc-button sc-button--secondary sui-account-action" type="button" data-account-close-empty>بستن میز خالی</button>':''}${canOrder?`<button class="sc-button sc-button--secondary sui-account-action is-soft" type="button" data-account-order ${pendingOrderActionRequired?'disabled title="ابتدا سفارش مهمان را تأیید یا رد کنید."':''}>${uiIcon('add')}<span>افزودن سفارش</span></button>`:''}</div>${financeReady&&recovery?`<div class="sc-hall-settlement-recovery"><div><strong>تسویه نیازمند پیگیری است</strong><small>${esc(recovery.message||'تلاش قبلی کامل نشد.')}</small></div><button class="sc-button sc-button--secondary" type="button" data-account-followup-open>ادامه پیگیری</button></div>`:''}</footer></div>`;accountPane.querySelector('[data-account-close]')?.addEventListener('click',()=>closeSelectedAccount());accountPane.querySelectorAll('[data-pending-approve],[data-pending-reject]').forEach(b=>b.addEventListener('click',e=>{const oid=Number(e.currentTarget.dataset.pendingApprove||e.currentTarget.dataset.pendingReject||0),tid=Number(e.currentTarget.dataset.pendingTable||0),order=(account?.pending_orders||[]).find(o=>Number(o.id)===oid);if(!order||tid!==Number(account?.table?.id||0))return;SoknaUI.busy(e.currentTarget,()=>setPendingOrderStatus({...order,table_id:tid},e.currentTarget.hasAttribute('data-pending-reject')?'cancelled':'accounted')).catch(err=>actionError(err,'تعیین تکلیف سفارش انجام نشد'))}));accountPane.querySelector('[data-price-details]')?.addEventListener('click',openAccountPriceChanges);accountPane.querySelector('[data-account-cancel-open]')?.addEventListener('click',openCancellationDialog);accountPane.querySelector('[data-account-move]')?.addEventListener('click',e=>SoknaUI.busy(e.currentTarget,()=>moveTable(t)).catch(err=>actionError(err,'تغییر میز انجام نشد')));accountPane.querySelector('[data-account-order]')?.addEventListener('click',()=>openOrder(t.id,'account'));accountPane.querySelector('[data-account-close-empty]')?.addEventListener('click',e=>SoknaUI.busy(e.currentTarget,()=>closeEmptyTable(t)));accountPane.querySelectorAll('[data-account-line-edit]').forEach(b=>b.addEventListener('click',e=>{e.stopPropagation();openAccountItemEditor(Number(b.dataset.accountLineEdit||0))}));accountPane.querySelectorAll('[data-account-line]').forEach(row=>row.addEventListener('dblclick',e=>{if(e.target.closest('button,input,select,textarea,a'))return;const id=Number(row.dataset.accountLine||0);if(id>0&&row.querySelector('[data-account-line-edit]'))openAccountItemEditor(id)}));accountPane.querySelectorAll('[data-item-stage-delta]').forEach(b=>b.addEventListener('click',e=>{e.stopPropagation();stageOrderItem(e.currentTarget)}));accountPane.querySelectorAll('[data-item-adjust-cancel]').forEach(b=>b.addEventListener('click',e=>{e.stopPropagation();{const id=Number(e.currentTarget.dataset.itemAdjustCancel||0);accountAdjustmentDrafts.delete(id);accountAdjustmentReasons.delete(id);accountAdjustmentNotes.delete(id);accountAdjustmentModes.delete(id);accountServiceDistributionDrafts.delete(id);accountItemNoteDrafts.delete(id);}accountEditFeedback=null;renderAccount()}));accountPane.querySelectorAll('[data-item-adjust-reason]').forEach(b=>b.addEventListener('click',e=>{e.stopPropagation();const id=Number(b.dataset.itemId||0),reason=String(b.dataset.itemAdjustReason||'customer');if(id<1)return;accountAdjustmentReasons.set(id,reason);if(reason!=='other')accountAdjustmentNotes.delete(id);renderAccount()}));accountPane.querySelectorAll('[data-item-adjust-note]').forEach(input=>input.addEventListener('input',e=>{e.stopPropagation();const id=Number(e.target.dataset.itemAdjustNote||0);e.target.value=human(e.target.value);if(id>0)accountAdjustmentNotes.set(id,e.target.value)}));accountPane.querySelectorAll('[data-item-adjust-mode]').forEach(b=>b.addEventListener('click',e=>{e.stopPropagation();const id=Number(b.dataset.itemId||0),mode=String(b.dataset.itemAdjustMode||'dine_in');if(id<1||!['dine_in','takeaway'].includes(mode))return;accountAdjustmentModes.set(id,mode);accountEditFeedback=null;renderAccount()}));accountPane.querySelectorAll('[data-item-prep-note]').forEach(input=>{input.addEventListener('click',e=>e.stopPropagation());input.addEventListener('input',e=>{e.stopPropagation();const id=Number(e.target.dataset.itemPrepNote||0);e.target.value=human(e.target.value);if(id>0)accountItemNoteDrafts.set(id,e.target.value);accountEditFeedback=null})});accountPane.querySelectorAll('[data-item-adjust-note]').forEach(input=>input.addEventListener('click',e=>e.stopPropagation()));accountPane.querySelectorAll('[data-item-adjust-apply]').forEach(b=>b.addEventListener('click',e=>{e.stopPropagation();SoknaUI.busy(e.currentTarget,()=>commitOrderItemAdjustment(e.currentTarget)).catch(err=>actionError(err,'اصلاح سفارش انجام نشد'))}));accountPane.querySelectorAll('[data-round-actions-toggle]').forEach(b=>b.addEventListener('click',e=>{e.stopPropagation();const menu=accountPane.querySelector(`[id="sc-round-actions-${Number(b.dataset.roundActionsToggle||0)}"]`);if(!menu)return;const open=menu.hidden;closeRoundActions();closePrintMenu();menu.hidden=!open;b.setAttribute('aria-expanded',open?'true':'false');if(open)menu.querySelector('button:not(:disabled)')?.focus({preventScroll:true})}));accountPane.querySelectorAll('[data-round-actions-menu]').forEach(menu=>menu.addEventListener('click',e=>e.stopPropagation()));const printToggle=accountPane.querySelector('[data-account-print-toggle]'),printMenu=accountPane.querySelector('[data-account-print-menu]');printToggle?.addEventListener('click',e=>{e.stopPropagation();closeRoundActions();discountOpen=false;const next=Boolean(printMenu?.hidden);if(printMenu)printMenu.hidden=!next;printToggle.setAttribute('aria-expanded',next?'true':'false')});printMenu?.addEventListener('click',e=>e.stopPropagation());accountPane.querySelector('[data-account-print-preparation]')?.addEventListener('click',e=>SoknaUI.busy(e.currentTarget,async()=>{closePrintMenu();try{await reprintPreparationFromMenu()}catch(err){toast(err?.message||'درخواست چاپ مجدد انجام نشد.','danger','فیش آماده‌سازی')}}));accountPane.querySelector('[data-account-print-customer]')?.addEventListener('click',e=>SoknaUI.busy(e.currentTarget,async()=>{closePrintMenu();try{await printCustomerReceiptFromMenu()}catch(err){toast(err?.message||'درخواست چاپ انجام نشد.','danger','فیش مشتری')}}));accountPane.querySelector('[data-account-discount]')?.addEventListener('click',e=>{e.stopPropagation();closePrintMenu();if(e.currentTarget.hasAttribute('data-account-discount-followup'))SoknaUI.busy(e.currentTarget,followCorrection).catch(err=>actionError(err,'پیگیری اصلاحیه'));else if(e.currentTarget.hasAttribute('data-account-discount-correct'))openCorrectionDialog();else openDiscountDialog()});accountPane.querySelector('[data-account-settle]')?.addEventListener('click',()=>{discountOpen=false;settleHallAccount()});accountPane.querySelector('[data-account-followup-open]')?.addEventListener('click',()=>settleHallAccount());const bill=accountPane.querySelector('.sc-hall-bill-lines');if(bill){bill.scrollTop=accountBillScrollTop;bill.addEventListener('scroll',()=>{accountBillScrollTop=bill.scrollTop},{passive:true})}}
function renderPendingOrderAccount(id,reasonCode=''){
 renderAccountEmpty('نتیجه ثبت یا بازخوانی حساب در حال پیگیری است؛ تسویه تا تأیید حساب مجاز نیست.');
 const box=accountPane.querySelector('.sc-hall-account__empty');if(!box)return;
 const pending=pendingOrderIntent(id);
 if(pending?.phase==='committed')localOrderIntent.traceReadback(id,'readback_failed',reasonCode||'readback_unclassified');
 if(canOrder&&pending?.phase==='pending')box.append(actionButton('پیگیری همان ثبت',()=>openOrder(id,'account'),'primary'));
 else box.append(actionButton('تازه‌سازی حساب',()=>load(),'secondary'));
 showOrderReadbackStatus(id);
}
function hallReadSignature(value){if(!value||typeof value!=='object')return value;const {generated_at,...stable}=value;return stable;}
function accountReadSignature(){return JSON.stringify([hallReadSignature(account),hallReadSignature(financeAccount),financeError]);}
async function loadAccount(id,{background=false,preserveDom=false}={}){
    const before=background&&preserveDom?accountReadSignature():null;
    const wasFresh=localAccountFresh,hadPending=Boolean(pendingOrderIntent(id));
    const guardedControls=before!==null&&localOrderIntent&&wasFresh&&!hadPending?[...accountPane.querySelectorAll('[data-account-settle],[data-account-discount],[data-account-print-customer],[data-account-followup-open]')].map(b=>[b,b.disabled]):[];
    const desired=Number(id);
    if(desired<1||desired!==Number(selectedTableId))return;
    const loadSeq=++accountLoadSeq;
    const snapshotSeq=hallLoadSeq;
    invalidateLocalFinance();
    const previousTableId=Number(account?.table?.id||0);
    if((previousTableId&&previousTableId!==desired)||(accountDraftScope&&!accountDraftScope.startsWith(desired+':'))){
        // Never display the previous table's bill while the newly selected table loads.
        closeAccountItemEditor();closeDiscountDialog();
        account=null;financeAccount=null;financeError='';renderAccountEmpty('در حال دریافت حساب میز…');
    }
    if(!background)accountPane.setAttribute('aria-busy','true');
    try{
        if(pendingOrderIntent(desired)?.phase==='pending'){
            try{await localOrderIntent.recoverFinalization(desired,false)}catch(e){if(!e.order_intent_rejected&&loadSeq===accountLoadSeq&&desired===Number(selectedTableId)){account=null;financeAccount=null;renderPendingOrderAccount(desired);return}}
        }
        if(loadSeq!==accountLoadSeq||desired!==Number(selectedTableId)||snapshotSeq!==hallLoadSeq)return;
        const latest=await request(`${api}?action=account&table_id=${encodeURIComponent(desired)}`);
        if(loadSeq!==accountLoadSeq||desired!==Number(selectedTableId)||snapshotSeq!==hallLoadSeq)return;
        if(Number(latest?.table?.id)!==desired)throw new Error('پاسخ حساب با میز انتخاب‌شده تطبیق ندارد؛ دوباره تازه‌سازی کنید.');
        const incomingSession=Number(latest?.table?.session_id||0),incomingScope=accountScope(desired,incomingSession);
        const snapshotTable=(snap?.tables||[]).find(row=>Number(row.id)===desired);
        // The snapshot and detail must name the same session. A lagging Public
        // projection cannot silently reopen a settled/previous session.
        if(snapshotTable&&Object.prototype.hasOwnProperty.call(snapshotTable,'session_id')&&
           Number(snapshotTable.session_id||0)!==incomingSession)throw new Error('نشست حساب با وضعیت فعلی میز یکسان نیست؛ نمایش اطلاعات قدیمی متوقف شد.');
        if(accountDraftScope!==incomingScope){
            resetAccountEditorForSession();accountDraftScope=incomingScope;
        }
        account=latest;financeAccount=null;financeError='';
        if(Number(account?.table?.session_id)>0)await loadFinanceAccount(Number(account.table.session_id),loadSeq);
        if(loadSeq!==accountLoadSeq||desired!==Number(selectedTableId)||snapshotSeq!==hallLoadSeq)return;
        if(localOrderIntent){
            const pending=pendingOrderIntent(desired);
            if(pending){
                const readbackFailure=exactOrderReadbackFailure(pending,latest,snapshotTable,financeAccount,canCashier);
                const readbackFailureReason=readbackFailure||(snap?.financial_stale===true?'snapshot_financial_stale':(snap?.remote_stale===true?'snapshot_remote_stale':''));
                if(readbackFailureReason){
                    // A terminal proof is distinct from a fresh financial account.
                    // Do not settle using the snapshot obtained before this proof.
                    if(pending.phase==='committed'&&snapshotTable&&!snap?.financial_stale&&!snap?.remote_stale&&
                       (incomingSession!==Number(pending.result.session_id)||!(latest.order_rounds||[]).some(x=>Number(x.order_id)===Number(pending.result.order_id)&&String(x.status||'accounted')==='accounted'))&&
                       typeof localOrderIntent.completeTerminalReadback==='function'){
                        const terminal=await localOrderIntent.completeTerminalReadback(desired,pending);
                        if(loadSeq!==accountLoadSeq||desired!==Number(selectedTableId)||snapshotSeq!==hallLoadSeq)return;
                        if(terminal&&!pendingOrderIntent(desired)){
                            account=null;financeAccount=null;invalidateLocalFinance();
                            showOrderReadbackStatus(desired);renderTables();renderAccountEmpty('در حال دریافت وضعیت فعلی میز…');
                            const messages={moved:'به حساب دیگری منتقل شده است.',cancelled:'لغو شده است.',closed:'در حساب بسته‌شده قرار دارد.'};
                            toast(`سفارش ${L.integer(pending.result.order_number||0)} ${messages[terminal]} وضعیت فعلی میز را بررسی کنید.`, 'info','پیگیری سفارش',true);
                            await load();return;
                        }
                    }
                    account=null;financeAccount=null;renderPendingOrderAccount(desired,readbackFailureReason);return;
                }
                const cleared=await localOrderIntent.completeReadback(desired,pending.result.order_id,pending.result.session_id,pending.intent_id);
                if(loadSeq!==accountLoadSeq||desired!==Number(selectedTableId)||snapshotSeq!==hallLoadSeq)return;
                if(!cleared||pendingOrderIntent(desired)){
                    account=null;financeAccount=null;renderPendingOrderAccount(desired,'intent_storage_unconfirmed');return;
                }
                showOrderReadbackStatus(desired);renderTables();
                toast(`سفارش ${L.integer(pending.result.order_number||0)} در حساب میز ثبت شد.`, 'success','ثبت سفارش',true);
            }
            // No settlement from a previously rendered or inconsistent snapshot.
            localAccountFresh=Boolean(snapshotTable&&Number(snapshotTable.session_id||0)===incomingSession&&Number(snapshotTable.account_total)===Number(latest.table.account_total)&&Number(snapshotTable.order_round_count)===Number(latest.table.order_round_count)&&(!canCashier||(financeAccount&&Number(financeAccount.session?.id)===incomingSession&&String(financeAccount.signature||'')&&Number.isSafeInteger(snapshotTable.account_remaining_total)&&snapshotTable.account_remaining_total===Number(financeAccount.remaining_total)))&&!snap?.financial_stale&&!snap?.remote_stale);
            if(canCashier&&financeAccount&&!localAccountFresh){financeAccount=null;financeError='حساب مالی با وضعیت تازه سالن تطبیق ندارد؛ دوباره تازه‌سازی کنید.'}
        }
        // On unchanged passive reads keep the existing DOM, including print menu and focus.
        const unchanged=before!==null&&before===accountReadSignature()&&accountPane.children.length&&(!localOrderIntent||(wasFresh&&localAccountFresh&&!hadPending&&!pendingOrderIntent(desired)));
        if(!unchanged)renderAccount();else for(const [b,disabled] of guardedControls){if(accountPane.contains(b))b.disabled=disabled;}
    }catch(e){
        if(loadSeq!==accountLoadSeq||desired!==Number(selectedTableId)||snapshotSeq!==hallLoadSeq)return;
        account=null;financeAccount=null;financeError='';if(pendingOrderIntent(desired))renderPendingOrderAccount(desired,'readback_request_failed');else renderAccountEmpty(e.message);
    }finally{
        if(!background&&loadSeq===accountLoadSeq)accountPane.removeAttribute('aria-busy');
    }
}
async function selectTable(t){if(localOrderIntent&&pendingOrderIntent(t.id)){selectedTableId=Number(t.id);updateUrl();renderTables();showMobileAccount();await load();return}if((tableMovePending&&[tableMovePending.sourceTableId,tableMovePending.targetTableId].includes(Number(t.id)))||(tableMoveUncertainTransfer&&[tableMoveUncertainTransfer.sourceTableId,tableMoveUncertainTransfer.targetTableId].includes(Number(t.id)))){setStatus('انتقال ثبت شده است؛ برای نمایش نتیجه همگام‌سازی را بررسی کن.','warning');return}if(Number(t.id)!==Number(selectedTableId))accountBillScrollTop=0;const sc=root.querySelector('[data-hall-scroll]');if(sc)hallScrollTop=sc.scrollTop;if(Number(t.pending_order_count||0)===0&&String(t.occupancy_kind||'')!=='pending_guest'){if(Boolean(t.has_draft||Number(t.draft_id)>0)&&canOrder){await openOrder(t.id,'hall-draft');return}if(!Number(t.session_id)&&canOrder){await openOrder(t.id,'hall-free');return}}selectedTableId=Number(t.id);updateUrl();renderTables();renderAttention();showMobileAccount();await loadAccount(t.id)}
function showHall(tableId=0,clearSelection=false){document.body.classList.remove('sc-shell-order-mode');orderView.hidden=true;hallView.hidden=false;if(tableId){selectedTableId=Number(tableId);updateUrl();renderTables();renderAttention();showMobileAccount();loadAccount(selectedTableId);return}if(clearSelection){hideMobileAccount({record:false});selectedTableId=0;account=null;financeAccount=null;financeError='';updateUrl();renderTables();renderAttention();renderAccountEmpty();return}if(selectedTableId)loadAccount(selectedTableId)}
async function openOrder(tableId=0,origin='global'){if(!canOrder)return;closeAttentionDrawer();
  const wasAccountOpen=Boolean(root.classList.contains('is-mobile-account-open'));
  if(mobileHall()&&!mobileHandlingBack)markMobileStep('order');else mobileView='order';
  if(wasAccountOpen)root.classList.remove('is-mobile-account-open');
  orderExitTarget=origin==='account'?Number(selectedTableId||tableId||0):0;const returnLabel=origin==='account'?'بازگشت به حساب میز':'بازگشت به سالن';hallView.hidden=true;orderView.hidden=false;document.body.classList.add('sc-shell-order-mode');if(!orderController){orderController=window.SoknaOrderWorkspace.mount(orderView.querySelector('[data-order-workspace-host]'),{api:orderApi,csrf,tableId,entryKind:origin,returnLabel,transport:transport?.orderTransport||null,onPaneChange:pane=>{if(mobileHall()&&!mobileHandlingBack)markMobileStep(pane==='cart'?'cart':'order',{replace:pane==='menu'})},onTransferDraft:async info=>{const original=(snap?.tables||[]).find(t=>Number(t.id)===Number(info.sourceTableId));if(!original)return null;const result=await moveTable({...original,draft_id:info.expectedDraftId,draft_version:info.expectedDraftVersion,session_id:Number(original.session_id||0)});if(result?.state==='committed'){orderExitTarget=result.targetTableId;return result}if(result?.state==='unknown'){orderExitTarget=0;return result}return null},onExit:async({reason=''}={})=>{
   document.body.classList.remove('sc-shell-order-mode');orderView.hidden=true;hallView.hidden=false;
   if(reason==='draft_saved'){orderExitTarget=0;selectedTableId=0;account=null;financeAccount=null;financeError='';updateUrl();hideMobileAccount({record:false});}
   else if(orderExitTarget){selectedTableId=Number(orderExitTarget);updateUrl();showMobileAccount({record:false})}
   else{selectedTableId=0;account=null;financeAccount=null;financeError='';updateUrl();hideMobileAccount({record:false})}
   renderAccountEmpty('در حال به‌روزرسانی وضعیت سالن…');await load();
   if(reason==='draft_saved')toast('ثبت موقت ذخیره شد و هنوز ارسال نشده است.','success','ثبت موقت');
   if(mobileHall()&&!mobileHandlingBack)markMobileStep(root.classList.contains('is-mobile-account-open')?'account':'hall',{replace:true});
 },onFinalized:async({tableId:id,result}={})=>{
   selectedTableId=Number(id);updateUrl();document.body.classList.remove('sc-shell-order-mode');orderView.hidden=true;hallView.hidden=false;
   renderTables();renderAttention();renderAccountEmpty('در حال به‌روزرسانی حساب میز…');
   if(mobileHall())showMobileAccount({record:false});
   if(localOrderIntent){
     account=null;financeAccount=null;invalidateLocalFinance();
     localOrderIntent.traceReadback(id,'readback_pending');showOrderReadbackStatus(id);
     if(mobileHall())markMobileStep('account',{replace:true});
     await load();return;
   }
   await load();
   if(account?.table&&Number(account.table.id)===Number(id)&&Number(account.table.session_id)>0){
     if(mobileHall())markMobileStep('account',{replace:true});
     toast(`سفارش ${L.integer(result?.order_number||0)} در حساب میز ثبت شد.`, 'success','ثبت سفارش',true);
   }else setStatus('سفارش تأیید شد، اما حساب هنوز تازه نشده است. وضعیت میز را بررسی کن.','warning');
 }})}else{if(typeof orderController.open==='function')await orderController.open(tableId,{kind:origin,returnLabel});else{orderController.setEntryContext({kind:origin,returnLabel});await orderController.setTable(tableId)}}}
function hallInteractionActive(){
    const active=document.activeElement;
    return document.hidden||!orderView.hidden||!hallHostVisible()||discountOpen||accountEditingItemId>0||tableMoveSubmitting||
        Date.now()<hallTouchUntil||root.getAttribute('aria-busy')==='true'||accountPane.getAttribute('aria-busy')==='true'||
        Boolean(document.querySelector('dialog[open],.sui-settlement-overlay'))||
        Boolean(root.querySelector('[data-account-print-menu]:not([hidden]),[data-hall-tools-menu]:not([hidden]),[data-round-actions-menu]:not([hidden]),[aria-busy="true"]'))||
        Boolean(active&&root.contains(active)&&active.matches('input,textarea,select,[contenteditable="true"],button:focus-visible,a:focus-visible'));
}
async function load(options={}){
    const background=options?.background===true;
    if(discountDialog?.open)return; // Never replace the financial snapshot during discount input/confirmation.
    if(background&&(hallBackgroundInFlight||hallInteractionActive()))return;
    if(background)hallBackgroundInFlight=true;
    const loadSeq=++hallLoadSeq,initialAccountSeq=accountLoadSeq,initialTable=Number(selectedTableId);
    if(!background){invalidateLocalFinance();root.setAttribute('aria-busy','true');if(!pendingOrderIntent(selectedTableId))setStatus('');else showOrderReadbackStatus(selectedTableId);}

    try{
        const incomingSnapshot=await request(`${api}?action=snapshot`);
        if(loadSeq!==hallLoadSeq)return;
        if(background&&(hallInteractionActive()||initialAccountSeq!==accountLoadSeq||initialTable!==Number(selectedTableId)))return;
        if(typeof incomingSnapshot?.final_amount_rial!=='boolean')throw new Error('تنظیم واحد پول حساب میز در اطلاعات سامانه معتبر نیست. حساب را تسویه نکنید و همگام‌سازی را بررسی کنید.');
        const previousSnapshot=snap;
        const sameSnapshot=background&&JSON.stringify(hallReadSignature(previousSnapshot))===JSON.stringify(hallReadSignature(incomingSnapshot));
        if(background&&!sameSnapshot)invalidateLocalFinance();
        snap=incomingSnapshot;
        root.dataset.finalAmountRial=snap.final_amount_rial===true?'1':'0';
        root.dataset.defaultTender=['pos','cash','bank_transfer','none'].includes(String(snap.default_tender))?String(snap.default_tender):'none';
        // A successful command and a published projection are distinct events.
        // Check the exact new session id; target-table occupancy alone is not proof.
        const targetReadback=tableMovePending?(snap?.tables||[]).find(x=>Number(x.id)===tableMovePending.targetTableId):null;
        const sourceReadback=tableMovePending?(snap?.tables||[]).find(x=>Number(x.id)===tableMovePending.sourceTableId):null;
        if(tableMovePending&&sourceReadback&&targetReadback&&
           (tableMovePending.sourceSessionId>0?
             (Number(sourceReadback.session_id||0)!==tableMovePending.sourceSessionId&&
              Number(targetReadback.session_id||0)===tableMovePending.newSessionId):
             (Number(sourceReadback.draft_id||0)!==tableMovePending.sourceDraftId&&
              Number(targetReadback.draft_id||0)===tableMovePending.movedDraftId))){
            rememberMoveState(null);
            if(completedMoveSource){toast(`حساب از میز ${L.integer(completedMoveSource)} منتقل شد.`, 'success','انتقال میز',true);completedMoveSource=0}
        }
        // An unknown POST result cannot be inferred from a stale snapshot.
        // Keep it explicit across refreshes; never resend using a new request ID.
        if(tableMoveUncertainTransfer){
            void reconcileUnknownTableMove();
            const source=(snap?.tables||[]).find(x=>Number(x.id)===tableMoveUncertainTransfer.sourceTableId);
            const target=(snap?.tables||[]).find(x=>Number(x.id)===tableMoveUncertainTransfer.targetTableId);
            if(source&&target){
                // Only an explicit committed ACK can prove the outcome; an unknown
                // outcome remains flagged even when a projection changes.
                setStatus('نتیجه تغییر میز نامشخص است؛ با رسید عملیات یا بررسی مستقیم حساب آن را تعیین تکلیف کن.','warning');
            }
        }
        lastHallLoadAt=Date.now();syncHallFreshnessStatus();if(snap?.order_acceptance)orderAcceptance={...orderAcceptance,...snap.order_acceptance};if(snap?.print_quick_preferences)printQuickPreferences={...printQuickPreferences,...snap.print_quick_preferences};renderOrderAcceptance();renderTables();
        if(!sameSnapshot)renderAttention();
        if(!background||JSON.stringify(previousSnapshot?.item_totals)!==JSON.stringify(snap?.item_totals))renderTotals();
        if(tableMovePending||(tableMoveUncertainTransfer&&[tableMoveUncertainTransfer.sourceTableId,tableMoveUncertainTransfer.targetTableId].includes(Number(selectedTableId)))){
            account=null;financeAccount=null;financeError='';
            renderAccountEmpty(tableMovePending?
                'انتقال ثبت شد؛ حساب میز مقصد هنوز در اطلاعات همگام‌شده نمایش داده نشده است. لطفاً منتظر تازه‌شدن اطلاعات بمانید.':
                'نتیجه انتقال هنوز مشخص نیست. برای جلوگیری از انتقال دوباره، حساب میز مبدأ و مقصد باید بررسی شود.');
            setStatus(tableMovePending?'انتقال ثبت شد؛ نمایش سالن هنوز در حال همگام‌سازی است.':
                'نتیجه انتقال نامشخص است؛ انتقال جدید نفرست.','warning');
            return;
        }
        const selected=(snap?.tables||[]).find(t=>Number(t.id)===Number(selectedTableId));if(selectedTableId&&selected){await loadAccount(selectedTableId,{background,preserveDom:sameSnapshot})}else if(selectedTableId){selectedTableId=0;account=null;financeAccount=null;financeError='';updateUrl();renderAccountEmpty()}else{const hadAccount=Boolean(account||financeAccount||financeError);account=null;financeAccount=null;financeError='';if(!background||hadAccount||!accountPane.children.length)renderAccountEmpty()}
    }catch(e){if(loadSeq===hallLoadSeq){invalidateLocalFinance();if(snap){snap={...snap,financial_stale:true};renderTables()}if(pendingOrderIntent(selectedTableId))showOrderReadbackStatus(selectedTableId);else setStatus(e.message,'danger')}}
    finally{if(background)hallBackgroundInFlight=false;else if(loadSeq===hallLoadSeq)root.removeAttribute('aria-busy')}
}
const hallTools=root.querySelector('[data-hall-tools]'),hallToolsToggle=root.querySelector('[data-hall-tools-toggle]'),hallToolsMenu=root.querySelector('[data-hall-tools-menu]'),hallSortControl=root.querySelector('[data-hall-sort]');syncHallDisplayControls();hallSortControl?.addEventListener('change',()=>{hallSort=['number','time','priority'].includes(hallSortControl.value)?hallSortControl.value:'number';savePref('sokna.hall.sort',hallSort);renderTables()});root.querySelectorAll('[data-hall-density]').forEach(b=>b.addEventListener('click',()=>{const next=String(b.dataset.hallDensity||'normal');if(!['normal','compact','overview'].includes(next))return;hallDensity=next;savePref('sokna.hall.density',hallDensity);syncHallDisplayControls();renderTables()}));const closeHallTools=()=>{if(hallToolsMenu)hallToolsMenu.hidden=true;if(hallToolsToggle)hallToolsToggle.setAttribute('aria-expanded','false')};hallToolsToggle?.addEventListener('click',()=>{const open=Boolean(hallToolsMenu?.hidden);if(hallToolsMenu)hallToolsMenu.hidden=!open;hallToolsToggle.setAttribute('aria-expanded',open?'true':'false')});hallToolsMenu?.addEventListener('click',()=>closeHallTools());root.querySelector('[data-refresh]')?.addEventListener('click',()=>load());document.addEventListener('click',e=>{if(!e.target.closest('[data-hall-tools]'))closeHallTools();if(!e.target.closest('[data-account-print-control]'))closePrintMenu();if(!e.target.closest('[data-round-actions-menu],[data-round-actions-toggle]'))closeRoundActions()});document.addEventListener('keydown',e=>{if(e.key==='Escape'){closePrintMenu();closeRoundActions(true)}});
discountDialog?.querySelectorAll('[data-hall-discount-close]').forEach(b=>b.addEventListener('click',()=>closeDiscountDialog()));discountDialog?.querySelectorAll('[data-discount-type]').forEach(b=>b.addEventListener('click',()=>{discountDraftType=String(b.dataset.discountType||'percent');discountDraftValue='';const input=discountDialog.querySelector('[data-discount-value]');if(input)input.value='';discountPreview();queueMicrotask(()=>input?.focus({preventScroll:true}))}));discountDialog?.querySelector('[data-discount-value]')?.addEventListener('input',e=>{e.target.value=human(e.target.value);discountDraftValue=e.target.value;discountPreview()});discountForm?.addEventListener('submit',e=>{e.preventDefault();const apply=discountDialog?.querySelector('[data-discount-apply]');if(apply)SoknaUI.busy(apply,applyHallDiscount).catch(err=>actionError(err,'تخفیف اعمال نشد'))});discountDialog?.querySelector('[data-discount-remove]')?.addEventListener('click',e=>SoknaUI.busy(e.currentTarget,removeHallDiscount).catch(err=>actionError(err,'حذف تخفیف انجام نشد')));
root.querySelector('[data-item-totals-open]')?.addEventListener('click',()=>{const d=root.querySelector('[data-item-totals-dialog]');if(!window.SoknaUI?.showDialog?.(d,{focusTitle:true}))d?.showModal?.()});
if(canSupervise){const acceptanceDialog=root.querySelector('[data-order-acceptance-dialog]'),acceptanceForm=root.querySelector('[data-order-acceptance-form]');root.querySelector('[data-order-acceptance-open]')?.addEventListener('click',()=>{fillAcceptanceDialog();if(!window.SoknaUI?.showDialog?.(acceptanceDialog,{focusTitle:true}))acceptanceDialog?.showModal?.()});root.querySelectorAll('[data-order-acceptance-close]').forEach(b=>b.addEventListener('click',()=>acceptanceDialog?.close()));acceptanceForm?.addEventListener('submit',e=>{e.preventDefault();const save=acceptanceForm.querySelector('[data-order-acceptance-save]');SoknaUI.busy(save,()=>saveOrderAcceptance(acceptanceForm)).catch(err=>actionError(err,'پذیرش آنلاین ذخیره نشد'))})}
const accountEditDialog=root.querySelector('[data-account-item-edit-dialog]');root.querySelectorAll('[data-account-item-edit-close]').forEach(b=>b.addEventListener('click',()=>closeAccountItemEditor()));root.querySelector('[data-account-item-edit-save]')?.addEventListener('click',e=>{const id=Number(accountEditingItemId||0);if(id<1)return;const proxy={dataset:{itemAdjustApply:String(id),itemActual:String(accountEditorGroup(id)?.total||0),itemName:String(accountEditorLine(id)?.name||'قلم سفارش')}};SoknaUI.busy(e.currentTarget,()=>commitOrderItemAdjustment(proxy)).catch(err=>actionError(err,'اصلاح سفارش انجام نشد'))});accountEditDialog?.addEventListener('close',()=>{accountEditingItemId=0});const cafeAcceptance=root.querySelector('[data-order-acceptance-dialog] [name="cafe"]');cafeAcceptance?.addEventListener('change',()=>syncAcceptanceDialogState());
document.querySelectorAll('[data-global-order],[data-staff-order],[data-mobile-new-order]').forEach(globalOrder=>{if(!canOrder)return;globalOrder.addEventListener('click',e=>{e.preventDefault();if(!orderView.hidden)return;openOrder(0,'global')})});
const hallScrollEl=root.querySelector('[data-hall-scroll]');
if(hallScrollEl){
 const protect=()=>{hallTouchUntil=Date.now()+600};
 hallScrollEl.addEventListener('touchstart',protect,{passive:true});
 hallScrollEl.addEventListener('touchmove',protect,{passive:true});
 hallScrollEl.addEventListener('touchend',()=>{hallTouchUntil=Date.now()+400},{passive:true});
 hallScrollEl.addEventListener('touchcancel',()=>{hallTouchUntil=0},{passive:true});
}
window.addEventListener('storage',event=>{
    if(localOrderIntent&&localOrderIntent.isIntentStorageKey?.(event.key,selectedTableId)){
        // Another tab can invalidate this table even after its pending intent is cleared.
        // Do not let a previously verified financial snapshot become actionable again.
        invalidateLocalFinance();accountLoadSeq++;
        if(snap){renderTables();showOrderReadbackStatus(selectedTableId)}
        if(!document.hidden&&orderView.hidden&&hallHostVisible())void load();
        return;
    }
    if(event.key!==tableMoveStorageKey)return;
    // Do not erase an active pending operation based solely on another tab's
    // deletion; each tab must verify exact source + destination session IDs.
    if(event.newValue){const saved=readMoveState();if(saved){applyMoveState(saved);if(snap){renderTables();renderAttention()}refreshVisibleHall()}}
});
const hallHostVisible=()=>!root.closest('[hidden]');if(autoLoad)load().then(()=>{if(initialView==='order'&&canOrder&&orderView.hidden)openOrder(0,'global')});const refreshVisibleHall=()=>{if(document.hidden||!orderView.hidden||!hallHostVisible())return;if(Date.now()-lastHallLoadAt<1200)return;void load({background:true})};let timer=setInterval(()=>{if(document.hidden||!orderView.hidden||!hallHostVisible())return;void load({background:true})},8000);document.addEventListener('visibilitychange',()=>{if(!document.hidden)refreshVisibleHall()});window.addEventListener('focus',refreshVisibleHall);window.addEventListener('beforeunload',()=>clearInterval(timer));
window.SoknaSharedHall={refresh:load,showHall,openOrder,isRemote:()=>Boolean(transport)};
})();
