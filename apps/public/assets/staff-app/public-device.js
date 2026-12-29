(()=>{'use strict';
if(document.body?.dataset.staffUiMode!=='public')return;
const body=document.body,base=(body.dataset.appBase||'').replace(/\/$/,'');
const u=p=>base+'/'+String(p||'').replace(/^\//,'');
const absolute=p=>new URL(u(p),location.href).href;
const wait=ms=>new Promise(r=>setTimeout(r,ms));
const terminal=new Set(['committed','rejected','expired','cancelled','needs_review','unknown_review']);
const badTerminal=new Set(['rejected','expired','cancelled','needs_review','unknown_review']);
const msg={pending:'ثبت در سیستم اصلی کافه هنوز نهایی نشده است.',notOwned:'اشتراک مرورگر برای این حساب در سیستم اصلی کافه فعال نیست.',active:'اشتراک اعلان این دستگاه ثبت است؛ دریافت اعلان آزمایشی هنوز تأیید نشده است.'};
// Present domain errors as Persian actions, never as backend implementation codes.
// Do not retry a POST with a new request id after a potentially committed response.
const errorMessages={local_unavailable:'ارتباط با سیستم اصلی کافه برقرار نیست. وضعیت اتصال را بررسی کن و سپس همین درخواست را پیگیری کن.',request_failed:'پاسخ سامانه دریافت نشد. وضعیت ثبت را پیش از ارسال مجدد بررسی کن.',rejected:'درخواست پذیرفته نشد. تنظیمات و مجوز حساب را بررسی کن.',expired:'مهلت درخواست تمام شد. نتیجه را در سامانه بررسی کن.',needs_review:'این درخواست نیازمند بررسی مسئول سامانه است.',unknown_review:'نتیجه درخواست نامشخص است؛ دوباره ثبت نکن.',unauthorized:'نشست شما معتبر نیست؛ دوباره وارد سامانه شو.',forbidden:'برای این عملیات مجوز کافی وجود ندارد.',push_registration_pending:'ثبت اعلان در سیستم اصلی کافه هنوز قطعی نشده است. نتیجه همان درخواست را بررسی کن.',offline_store_unavailable:'حافظه امن دستگاه در دسترس نیست؛ برای جلوگیری از ثبت تکراری درخواست جدید ارسال نشد.',device_session_changed:'حساب یا نصب سامانه تغییر کرده است. صفحه را تازه کنید و فقط با حساب اصلی درخواست قبلی را پیگیری کنید.',push_intent_invalid:'اطلاعات درخواست قبلی معتبر نیست؛ قبل از ثبت دوباره نیاز به بررسی دارد.'};
const humanError=(e,fallback='عملیات کامل نشد. وضعیت را بررسی کن.')=>{const code=String(e?.code||e?.message||'').trim();return errorMessages[code]||(/[^\x00-\x7f]/.test(code)&&!/[A-Za-z_]{3,}/.test(code)?code:fallback)};
const bindingKey='sokna:public-binding:v1',bindingValue=location.origin+(base||'');
const OFFLINE_DB='sokna-staff-offline-v1',OFFLINE_STORE='bootstrap',OFFLINE_LEGACY_KEY='current',OFFLINE_KEY='current:'+encodeURIComponent(bindingValue);
let busy=false,swReady=null,deferredInstallPrompt=null,installedThisSession=false;
const transitionId=/^rebind-[a-f0-9]{24}$/.test(String(body.dataset.originTransition||''))?String(body.dataset.originTransition):'';
function offlineDb(){return new Promise((resolve,reject)=>{const r=indexedDB.open(OFFLINE_DB,1);r.onupgradeneeded=()=>{const db=r.result;if(!db.objectStoreNames.contains(OFFLINE_STORE))db.createObjectStore(OFFLINE_STORE)};r.onsuccess=()=>resolve(r.result);r.onerror=()=>reject(r.error||new Error('offline_store_unavailable'))})}
// Keep each installation's LAN token isolated even when several Public paths share an origin.
// A legacy singleton belongs to us only when its recorded binding matches this app.
async function offlinePut(value){const db=await offlineDb();try{await new Promise((resolve,reject)=>{const tx=db.transaction(OFFLINE_STORE,'readwrite'),store=tx.objectStore(OFFLINE_STORE);store.put(value,OFFLINE_KEY);const old=store.get(OFFLINE_LEGACY_KEY);old.onsuccess=()=>{if(old.result?.binding===bindingValue)store.delete(OFFLINE_LEGACY_KEY)};tx.oncomplete=()=>resolve();tx.onerror=()=>reject(tx.error||new Error('offline_store_write_failed'));tx.onabort=()=>reject(tx.error||new Error('offline_store_write_aborted'))})}finally{db.close()}}
async function offlineClear(){try{const db=await offlineDb();await new Promise((resolve,reject)=>{const tx=db.transaction(OFFLINE_STORE,'readwrite'),store=tx.objectStore(OFFLINE_STORE);store.delete(OFFLINE_KEY);const old=store.get(OFFLINE_LEGACY_KEY);old.onsuccess=()=>{if(old.result?.binding===bindingValue)store.delete(OFFLINE_LEGACY_KEY)};tx.oncomplete=()=>resolve();tx.onerror=()=>reject(tx.error||new Error('offline_store_clear_failed'));tx.onabort=()=>reject(tx.error||new Error('offline_store_clear_aborted'))});db.close()}catch{}}
function decodeLanToken(token){try{const parts=String(token||'').split('.');if(parts.length!==3||parts[0]!=='v1')return null;const raw=atob(parts[1].replace(/-/g,'+').replace(/_/g,'/')+'='.repeat((4-parts[1].length%4)%4));const j=JSON.parse(raw);return j&&j.format==='sokna-lan-staff-token-v1'?j:null}catch{return null}}
function normalizedLan(value){try{const x=new URL(String(value||''));if(x.protocol!=='https:'||x.username||x.password||x.search||x.hash||x.origin===location.origin)return '';x.pathname=x.pathname.replace(/\/+$/,'');return x.toString().replace(/\/$/,'')}catch{return ''}}
async function persistOfflineBootstrap(){if(!window.isSecureContext||!('indexedDB'in window)){await offlineClear();return false;}const lan=normalizedLan(body.dataset.lanBaseUrl||''),token=String(body.dataset.lanToken||''),claims=decodeLanToken(token),projection=String(body.dataset.projectionId||''),tokenExpires=String(body.dataset.lanTokenExpiresAt||''),sessionExpires=String(body.dataset.publicSessionExpiresAt||'');const tokenExp=Date.parse(tokenExpires||''),sessionExp=Date.parse(sessionExpires||'');if(!lan||!claims||String(claims.projection_id||'')!==projection||!Number.isFinite(tokenExp)||!Number.isFinite(sessionExp)){await offlineClear();return false}const maxUntil=Math.min(tokenExp,sessionExp,Date.now()+8*60*60*1000);if(maxUntil<=Date.now()+60000){await offlineClear();return false}await offlinePut({version:1,binding:bindingValue,lan_base_url:lan,lan_token:token,lan_token_expires_at:tokenExpires,public_session_expires_at:sessionExpires,projection_id:projection,installation_id:String(claims.installation_id||''),saved_at:new Date().toISOString(),max_until:maxUntil});return true}
async function signalOfflineWorker(type){if(!('serviceWorker'in navigator))return;try{const reg=await navigator.serviceWorker.ready;for(const worker of [reg.active,reg.waiting,reg.installing])try{worker?.postMessage?.({type})}catch{}}catch{}}
function uid(){return `push-${Date.now().toString(36)}-${Math.random().toString(16).slice(2,10)}`}
function isoPlus(sec){return new Date(Date.parse(window.SoknaLocale.nowInstant())+sec*1000).toISOString()}
async function req(url,opt={},timeout=12000){const c=new AbortController(),t=setTimeout(()=>c.abort(),timeout);try{const r=await fetch(url,{cache:'no-store',credentials:'same-origin',headers:{Accept:'application/json','Content-Type':'application/json',...(opt.headers||{})},...opt,signal:c.signal});let j={};try{j=await r.json()}catch{}if(!r.ok||j.ok===false){const e=new Error(j.message||j.error||'request_failed');e.code=String(j.error||'request_failed');e.http_status=r.status;throw e}return j}finally{clearTimeout(t)}}
async function model(){const owner=pushOwner();return req(u('/api/staff/read')+'?model=notifications&expected_installation_id='+encodeURIComponent(owner.installation)+'&expected_projection_id='+encodeURIComponent(owner.projection))}
async function hashEndpoint(endpoint){const bytes=new TextEncoder().encode(endpoint),digest=await crypto.subtle.digest('SHA-256',bytes);return [...new Uint8Array(digest)].map(x=>x.toString(16).padStart(2,'0')).join('')}
// Durable intent for this installation in this browser (IndexedDB is origin scoped).
// Never retain a subscription endpoint, encryption/auth keys or session token.
function pushOwner(){const installation=String(body.dataset.installationId||''),projection=String(body.dataset.projectionId||'');if(!installation||!projection)throw new Error('device_session_changed');return {installation,projection}}
const pushIntentKey=owner=>'push-intent:v1:'+encodeURIComponent(owner.installation);
function pushIntentOwned(row,owner=pushOwner()){return row?.installation===owner.installation&&row?.projection===owner.projection}
function validPushIntent(row,owner){return row&&row.version===1&&row.installation===owner.installation&&typeof row.projection==='string'&&row.projection!==''&&typeof row.binding==='string'&&/^push-[a-f0-9-]{36}$/.test(row.request_id)&&['notification.push.subscribe','notification.push.unsubscribe'].includes(row.kind)&&/^[a-f0-9]{64}$/.test(row.endpoint_hash)&&/^[a-f0-9]{64}$/.test(row.payload_hash)&&Number.isFinite(Date.parse(row.created_at))&&Date.parse(row.expires_at)>Date.parse(row.created_at)}
async function pushIntentStore(action,row=null){
  const owner=pushOwner(),key=pushIntentKey(owner),db=await offlineDb();
  try{return await new Promise((resolve,reject)=>{
    const tx=db.transaction(OFFLINE_STORE,action==='read'?'readonly':'readwrite'),store=tx.objectStore(OFFLINE_STORE),get=store.get(key);let result=null,problem=null;
    get.onsuccess=()=>{try{
      const current=get.result??null;
      if(current&&!validPushIntent(current,owner))throw new Error('push_intent_invalid');
      if(action==='read'){result=current;return}
      if(!validPushIntent(row,owner)||!pushIntentOwned(row,owner))throw new Error('device_session_changed');
      if(action==='reserve'){if(current)throw new Error('push_registration_pending');store.add(row,key);result=row;return}
      if(action==='clear'){if(current&&current.request_id===row.request_id&&pushIntentOwned(current,owner)){store.delete(key);result=true}else result=false;return}
      throw new Error('push_intent_invalid');
    }catch(e){problem=e;tx.abort()}};
    tx.oncomplete=()=>resolve(result);tx.onerror=()=>reject(problem||tx.error||new Error('offline_store_unavailable'));tx.onabort=()=>reject(problem||tx.error||new Error('offline_store_unavailable'));
  })}finally{db.close()}
}
function pushCanonical(value){if(Array.isArray(value))return value.map(pushCanonical);if(value&&typeof value==='object')return Object.fromEntries(Object.keys(value).sort().map(k=>[k,pushCanonical(value[k])]));return value}
async function pushPayloadHash(payload){return hashEndpoint(JSON.stringify(pushCanonical(payload)))}
function pushEndpoint(kind,payload){return String(kind==='notification.push.subscribe'?payload?.subscription?.endpoint||'':payload?.endpoint||'')}
function pushPendingMessage(row){return !pushIntentOwned(row)?'یک درخواست اعلان حل‌نشده از حساب دیگری روی این دستگاه باقی مانده است. با همان حساب نتیجه را بررسی کنید.':'نتیجه درخواست قبلی اعلان هنوز قطعی نیست؛ همین دکمه فقط همان درخواست را پیگیری می‌کند.'}
async function pushPendingState(){const row=await pushIntentStore('read');appUx.pushPending=!!row;return row}
function pushEnvelope(row,payload){return {request_id:row.request_id,kind:row.kind,created_at:row.created_at,expires_at:row.expires_at,payload,expected_installation_id:row.installation,expected_projection_id:row.projection}}
function pushResultUrl(row){return u('/api/staff/realtime/result')+'?request_id='+encodeURIComponent(row.request_id)+'&expected_installation_id='+encodeURIComponent(row.installation)+'&expected_projection_id='+encodeURIComponent(row.projection)}
async function postPushIntent(row,payload){if(!pushIntentOwned(row)||row.binding!==bindingValue||await pushPayloadHash(payload)!==row.payload_hash)throw new Error('push_registration_pending');return req(u('/api/staff/realtime'),{method:'POST',body:JSON.stringify(pushEnvelope(row,payload))},12000)}
async function pollPushIntent(row){
  if(!pushIntentOwned(row))throw new Error('device_session_changed');
  const deadline=Date.now()+20000;
  while(Date.now()<deadline){
    let r;try{r=await req(pushResultUrl(row),{},8000)}catch(e){if(e.http_status===404&&e.code==='not_found')return {missing:true};throw e}
    if(r.ok!==true||r.request_id!==row.request_id)throw new Error('push_registration_pending');
    const state=String(r.state||'');
    if(terminal.has(state)){
      if(state==='unknown_review'||state==='needs_review')throw new Error(state);
      if(r.terminal!==true)throw new Error('push_registration_pending');
      if(badTerminal.has(state)){await pushIntentStore('clear',row);await pushPendingState();throw new Error(state)}
      return r;
    }
    await wait(500);
  }
  throw new Error('push_registration_pending');
}
async function startPushIntent(kind,payload){
  const owner=pushOwner(),endpoint=pushEndpoint(kind,payload);if(!endpoint)throw new Error('push_registration_pending');
  const created_at=window.SoknaLocale.nowInstant(),row={version:1,installation:owner.installation,projection:owner.projection,binding:bindingValue,request_id:'push-'+crypto.randomUUID(),kind,created_at,expires_at:new Date(Date.parse(created_at)+120000).toISOString(),endpoint_hash:await hashEndpoint(endpoint),payload_hash:await pushPayloadHash(payload)};
  // Atomic reservation across tabs and reloads must commit BEFORE any POST.
  try{await pushIntentStore('reserve',row)}catch(e){await pushPendingState();throw e}
  appUx.pushPending=true;syncAppCenter();
  // A lost POST response is ambiguous. Reconcile this ID rather than creating another.
  try{await postPushIntent(row,payload)}catch{}
  const result=await pollPushIntent(row);if(result.missing)throw new Error('push_registration_pending');return {row,result};
}
async function reconcilePushIntent(row){
  if(!pushIntentOwned(row))throw new Error('device_session_changed');
  let result=await pollPushIntent(row);
  if(result.missing){
    // Only an explicit check may replay the exact original envelope after an
    // authoritative not_found. Never invent a new ID, timestamp or payload.
    if(row.binding!==bindingValue)throw new Error('push_registration_pending');
    const reg=await ensureSwLifecycle(),sub=await reg.pushManager.getSubscription();
    if(!sub||await hashEndpoint(String(sub.endpoint||''))!==row.endpoint_hash)throw new Error('push_registration_pending');
    const payload=row.kind==='notification.push.subscribe'?{subscription:sub.toJSON()}:{endpoint:String(sub.endpoint||'')};
    if(await pushPayloadHash(payload)!==row.payload_hash)throw new Error('push_registration_pending');
    try{await postPushIntent(row,payload)}catch{}
    result=await pollPushIntent(row);if(result.missing)throw new Error('push_registration_pending');
  }
  return {row,result};
}
async function command(kind,payload){
  if(kind==='notification.push.subscribe'||kind==='notification.push.unsubscribe')return startPushIntent(kind,payload);
  // Existing account preferences are independent of device registration.
  const request_id=uid(),envelope={request_id,kind,created_at:window.SoknaLocale.nowInstant(),expires_at:isoPlus(120),payload};await req(u('/api/staff/realtime'),{method:'POST',body:JSON.stringify(envelope)},12000);const deadline=Date.now()+20000;while(Date.now()<deadline){const r=await req(u('/api/staff/realtime/result')+'?request_id='+encodeURIComponent(request_id),{},8000);const state=String(r.state||'');if(terminal.has(state)){if(badTerminal.has(state))throw new Error(r.message||state);return r}await wait(500)}throw new Error('push_registration_pending');
}
function isSoknaStaffRegistration(reg){try{const worker=reg.active||reg.waiting||reg.installing;if(!worker?.scriptURL)return false;const x=new URL(worker.scriptURL);return x.origin===location.origin&&x.pathname.endsWith('/staff/sw.js')}catch{return false}}
async function reconcileBinding(){
  if(!('serviceWorker'in navigator))return;
  const currentScope=absolute('/staff/');
  // Coexisting Home/Cafe installations may share an origin. Never infer that
  // another staff scope is stale just because it is on that origin.
  const installation=String(decodeLanToken(body.dataset.lanToken||'')?.installation_id||'');
  const ownerKey=installation?'sokna:staff-scope:v1:'+encodeURIComponent(installation):'';
  let previousScope='';try{if(ownerKey)previousScope=String(localStorage.getItem(ownerKey)||'')}catch{}
  let previousValid=false;try{const parsed=new URL(previousScope);previousValid=parsed.origin===location.origin&&parsed.pathname.endsWith('/staff/')}catch{}
  if(previousValid&&previousScope!==currentScope){
    let regs=[];try{regs=await navigator.serviceWorker.getRegistrations()}catch{}
    for(const reg of regs){if(reg.scope!==previousScope||!isSoknaStaffRegistration(reg))continue;let sub=null;try{sub=await reg.pushManager.getSubscription()}catch{}if(sub){const endpoint=String(sub.endpoint||'');try{await Promise.race([command('notification.push.unsubscribe',{endpoint}),wait(1200)])}catch{}try{await sub.unsubscribe()}catch{}}try{await reg.unregister()}catch{}}
  }
  try{if(ownerKey)localStorage.setItem(ownerKey,currentScope);localStorage.setItem(bindingKey,bindingValue)}catch{}
}
async function sw(){if(!('serviceWorker'in navigator))throw new Error('امکان استفاده از اعلان‌ها و امکانات آفلاین در این مرورگر وجود ندارد.');if(!swReady)swReady=(async()=>{await reconcileBinding();return navigator.serviceWorker.register(u('/staff/sw.js'),{scope:u('/staff/')})})().catch(e=>{swReady=null;throw e});return swReady}
function vapidBytes(s){const pad='='.repeat((4-s.length%4)%4),raw=atob((s+pad).replace(/-/g,'+').replace(/_/g,'/'));return Uint8Array.from([...raw].map(c=>c.charCodeAt(0)))}
function pushReadiness(model){
  const cfg=model?.payload?.push;
  if(!cfg||model?.stale===true)return {ready:false,reason:'وضعیت زیرساخت اعلان هنوز از سیستم اصلی تأیید نشده است؛ اتصال را تازه بررسی کنید.'};
  if(cfg.origin_rebind_pending===true)return {ready:false,reason:'انتقال آدرس وب عمومی هنوز تکمیل نشده است؛ پس از تکمیل، اعلان را بررسی کنید.'};
  const key=String(cfg.vapid_public_key||'').trim();
  let validKey=false;
  try{const b=vapidBytes(key);validKey=/^[A-Za-z0-9_+\/-]{87}=?$/.test(key)&&b.length===65&&b[0]===4;}catch{}
  if(cfg.bridge_configured!==true||!validKey)return {ready:false,reason:'زیرساخت ارسال اعلان گوشی در سیستم اصلی کافه تنظیم نشده است؛ فرستنده و کلید ارسال باید آماده باشند.'};
  if(cfg.binding_ready!==true)return {ready:false,reason:'اتصال اعلان به آدرس فعلی وب عمومی هنوز تأیید نشده است.'};
  return {ready:true,reason:''};
}
const isStandalone=()=>installedThisSession||window.matchMedia?.('(display-mode: standalone)').matches||window.navigator.standalone===true;
const isIOS=()=>/iphone|ipad|ipod/i.test(navigator.userAgent)||(navigator.platform==='MacIntel'&&navigator.maxTouchPoints>1);
const sprite=u('/assets/ui-sprite.svg');
const svg=name=>`<svg class="sc-ui-icon" viewBox="0 0 24 24" aria-hidden="true"><use href="${sprite}#icon-${name}"></use></svg>`;
const appUx={dialog:null,opener:null,transition:null,offlineReady:false,transport:'',stale:false,update:'current',updateWorker:null,updateToastShown:false,swBound:new WeakSet(),reloading:false,reloadDeferred:false,pushActive:false,pushPending:false,pushPermissionReady:false,pushText:'در حال بررسی اعلان‌ها…',notificationPrefs:null,notificationPrefBusy:false};
const installSuggestKey=`sokna:pwa-install-suggest:v2:${location.origin}`,INSTALL_SUGGEST_COOLDOWN=14*24*60*60*1000,INSTALL_SUGGEST_DELAY=30000;
function installGuide(){return isIOS()?'در مرورگر، گزینه اشتراک‌گذاری و سپس «افزودن به صفحه اصلی» را بزن. اگر گزینه «باز کردن به‌صورت برنامه» را دیدی، آن را فعال نگه دار.':'از منوی مرورگر گزینه «نصب برنامه» را انتخاب کن.'}
function markInstallSuggestion(){try{localStorage.setItem(installSuggestKey,String(Date.now()))}catch{}}
function installSuggestionDue(){try{const at=Number(localStorage.getItem(installSuggestKey)||0);return !Number.isFinite(at)||at<=0||Date.now()-at>=INSTALL_SUGGEST_COOLDOWN}catch{return true}}
function compactBuild(){const raw=String(body.dataset.buildVersion||'');const m=raw.match(/workspace\.([^\s-]+)/);return m?m[1]:raw.replace(/^3\.0\.0-?/,'')||'—'}
function transportLabel(){if(!navigator.onLine)return 'بدون اینترنت';if(appUx.transport==='lan')return 'شبکه کافه';if(appUx.transport==='public')return appUx.stale?'اینترنت · در حال همگام‌سازی':'اینترنت';return 'آنلاین'}
function transitionCopy(t){const cross=String(t?.transition_kind||'')==='cross_origin';if(cross)return 'آدرس عمومی سامانه تغییر کرده است. روی آدرس جدید، ورود و سرویس‌های دستگاه به‌صورت مستقل بررسی می‌شوند.';return 'مسیر سامانه روی همین دامنه تغییر کرده است. هویت اپ حفظ شده و مسیر جدید در حال تطبیق است.'}
function closeUserMenu(){const menu=document.querySelector('[data-user-menu-panel]'),toggle=document.querySelector('[data-theme-menu-toggle]');if(menu)menu.hidden=true;if(toggle)toggle.setAttribute('aria-expanded','false')}
// Critical device-setting errors stay beside the control after the toast fades.
// Do not create a dialog just to report a background/periodic failure.
function pwaInlineError(section,message){
  const d=appUx.dialog;if(!d?.isConnected)return;
  const slot=d.querySelector(`[data-pwa-error-for="${section}"]`);if(!slot)return;
  slot.textContent=String(message||'');slot.hidden=!message;
  if(message)slot.closest('details')?.setAttribute('open','');
}
function ensureAppDialog(){
  if(appUx.dialog?.isConnected)return appUx.dialog;
  const d=document.createElement('dialog');d.className='sc-pwa-center';d.dataset.publicPwaCenter='';d.setAttribute('aria-labelledby','soknaPwaCenterTitle');d.setAttribute('aria-describedby','soknaPwaCenterDesc');
  d.innerHTML=`<section class="sc-pwa-center__panel">
    <header class="sc-pwa-center__head"><img class="sc-pwa-center__icon" src="${u('/staff/icon-192.png')}" alt=""><div><h2 id="soknaPwaCenterTitle">اپ سکنا</h2><p id="soknaPwaCenterDesc">وضعیت دستگاه، Push گوشی، به‌روزرسانی و اتصال شبکه</p></div><button type="button" class="sc-icon-button sc-pwa-center__close" data-pwa-close aria-label="بستن">${svg('close')}</button></header>
    <div class="sc-pwa-center__overview" aria-live="polite"><span class="sc-pwa-chip" data-pwa-mode-chip></span><span class="sc-pwa-chip" data-pwa-route-chip></span><span class="sc-pwa-chip" data-pwa-update-chip></span></div>
    <div class="sc-pwa-transition" data-pwa-transition hidden><strong>تغییر آدرس سامانه</strong><p data-pwa-transition-copy></p></div>
    <div class="sc-pwa-settings">
      <article class="sc-pwa-setting" data-pwa-install-row><span class="sc-pwa-setting__icon">${svg('device')}</span><div class="sc-pwa-setting__copy"><strong>نصب روی دستگاه</strong><small data-pwa-install-state></small></div><button type="button" class="sc-button sc-button--secondary" data-pwa-install-action></button></article>
      <div class="sc-pwa-guide" data-pwa-install-guide hidden></div>
      <article class="sc-pwa-setting" data-pwa-update-row><span class="sc-pwa-setting__icon">${svg('refresh')}</span><div class="sc-pwa-setting__copy"><strong>به‌روزرسانی اپ</strong><small data-pwa-update-state></small><small class="sc-pwa-inline-error" role="alert" data-pwa-error-for="update" hidden></small></div><button type="button" class="sc-button sc-button--secondary" data-pwa-update-action>بررسی</button></article>
      <article class="sc-pwa-setting" data-pwa-push-row><span class="sc-pwa-setting__icon">${svg('bell')}</span><div class="sc-pwa-setting__copy"><strong>اعلان‌های این گوشی</strong><small data-pwa-push-state>در حال بررسی…</small><small class="sc-pwa-inline-error" role="alert" data-pwa-error-for="push" hidden></small></div><button type="button" class="sc-button sc-button--secondary" data-pwa-push-action>بررسی</button></article>
      <article class="sc-pwa-setting sc-pwa-notification-prefs" data-pwa-notification-prefs><span class="sc-pwa-setting__icon">${svg('settings')}</span><div class="sc-pwa-setting__copy"><details class="sc-pwa-pref-details" data-pwa-pref-details><summary><strong>تنظیمات ارسال به گوشی‌ها</strong><small data-pwa-pref-summary>در حال دریافت وضعیت…</small></summary><div class="sc-pwa-pref-controls"><small>ابتدا ارسال اعلان و دسته مورد نیاز حساب را روشن کنید؛ سپس از ردیف بالا مجوز گوشی و ثبت دستگاه را انجام دهید. زنگوله مستقل است.</small><label class="sc-pwa-toggle"><input type="checkbox" data-pwa-pref-master><span>ارسال اعلان به گوشی‌های این حساب</span></label><label class="sc-pwa-toggle"><input type="checkbox" data-pwa-pref-operations><span>سفارش، فراخوان و آماده‌سازی</span></label><label class="sc-pwa-toggle"><input type="checkbox" data-pwa-pref-management><span>مدیریت، مالی و تغییر قیمت</span></label><small data-pwa-pref-state></small><small class="sc-pwa-inline-error" role="alert" data-pwa-error-for="prefs" hidden></small></div></details></div></article>
      <article class="sc-pwa-setting" data-pwa-offline-row><span class="sc-pwa-setting__icon">${svg('archive')}</span><div class="sc-pwa-setting__copy"><strong>کار هنگام قطع اینترنت</strong><small data-pwa-offline-state></small><small class="sc-pwa-inline-error" role="alert" data-pwa-error-for="offline" hidden></small></div><button type="button" class="sc-button sc-button--secondary" data-pwa-offline-action>بررسی دوباره</button></article>
    </div>
    <footer class="sc-pwa-center__foot"><span>نسخه ${compactBuild()}</span><span>تنظیمات اتصال این دستگاه به‌صورت خودکار انجام می‌شود.</span></footer>
  </section>`;
  d.querySelector('[data-pwa-close]')?.addEventListener('click',()=>d.close());
  d.querySelector('[data-pwa-install-action]')?.addEventListener('click',()=>void requestInstall());
  d.querySelector('[data-pwa-update-action]')?.addEventListener('click',()=>void requestUpdate());
  d.querySelector('[data-pwa-push-action]')?.addEventListener('click',()=>void handlePushAction());
  for(const el of d.querySelectorAll('[data-pwa-pref-master],[data-pwa-pref-operations],[data-pwa-pref-management]'))el.addEventListener('change',()=>{
    // First activation has one reasonable default: operational notifications.
    // The user explicitly turned on Push; never silently turn on management alerts.
    const master=d.querySelector('[data-pwa-pref-master]'),ops=d.querySelector('[data-pwa-pref-operations]'),management=d.querySelector('[data-pwa-pref-management]');
    if(el===master&&master.checked&&!ops.checked&&!management.checked)ops.checked=true;
    void saveNotificationPreferences();
  });
  d.querySelector('[data-pwa-offline-action]')?.addEventListener('click',()=>void refreshOfflineReadiness(true));
  d.addEventListener('click',e=>{if(e.target===d)d.close()});
  d.addEventListener('close',()=>{const o=appUx.opener;appUx.opener=null;if(o?.isConnected)queueMicrotask(()=>o.focus?.({preventScroll:true}))});
  document.body.append(d);appUx.dialog=d;return d;
}
function openAppCenter(){const d=ensureAppDialog();appUx.opener=document.activeElement instanceof HTMLElement?document.activeElement:null;closeUserMenu();syncAppCenter();if(!d.open)d.showModal();queueMicrotask(()=>d.querySelector('[data-pwa-close]')?.focus?.({preventScroll:true}));void status().catch(e=>pwaInlineError('push',humanError(e,'وضعیت اعلان‌های این دستگاه دریافت نشد.')));void refreshOfflineReadiness(false);void ensureSwLifecycle().catch(()=>{})}
function ensureUi(){
  const panel=document.querySelector('[data-user-menu-panel]');if(!panel)return;
  panel.querySelector('[data-public-pwa-install]')?.remove();panel.querySelector('[data-public-push]')?.remove();
  let wrap=panel.querySelector('[data-public-pwa-entry]');
  if(!wrap){wrap=document.createElement('div');wrap.className='sc-user-menu__section sc-pwa-menu-section';wrap.dataset.publicPwaEntry='';wrap.innerHTML=`<button type="button" class="sc-pwa-menu-entry" data-public-pwa-center-open><span class="sc-pwa-menu-entry__icon">${svg('device')}</span><span class="sc-pwa-menu-entry__copy"><strong>اپ سکنا</strong><small data-public-pwa-menu-summary>وضعیت دستگاه و اعلان‌ها</small></span><span class="sc-pwa-menu-entry__state" data-public-pwa-menu-state aria-hidden="true"></span>${svg('chevron-left')}</button>`;const logout=panel.querySelector('.sc-user-menu__link--logout');panel.insertBefore(wrap,logout);wrap.querySelector('[data-public-pwa-center-open]')?.addEventListener('click',openAppCenter)}
  syncAppCenter();
}
function syncAppCenter(){
  ensureUiShallow();const d=appUx.dialog;
  const standalone=isStandalone(),online=navigator.onLine,updateReady=appUx.update==='ready';
  const summary=document.querySelector('[data-public-pwa-menu-summary]'),dot=document.querySelector('[data-public-pwa-menu-state]');
  if(summary)summary.textContent=updateReady?'نسخه جدید آماده است':standalone?(appUx.pushActive?'نصب‌شده · اعلان فعال':'نصب‌شده روی این دستگاه'):'نصب و تنظیمات دستگاه';
  if(dot){dot.dataset.tone=updateReady?'warning':standalone?'success':'neutral'}
  if(!d)return;
  const mode=d.querySelector('[data-pwa-mode-chip]'),route=d.querySelector('[data-pwa-route-chip]'),up=d.querySelector('[data-pwa-update-chip]');
  if(mode){mode.textContent=standalone?'نصب‌شده':'در مرورگر';mode.dataset.tone=standalone?'success':'neutral'}
  if(route){route.textContent=transportLabel();route.dataset.tone=!online||appUx.stale?'warning':appUx.transport==='lan'?'success':'neutral'}
  if(up){up.textContent=updateReady?'نسخه جدید':'به‌روز';up.dataset.tone=updateReady?'warning':'success'}
  const installState=d.querySelector('[data-pwa-install-state]'),installAction=d.querySelector('[data-pwa-install-action]');
  if(installState&&installAction){const guide=d.querySelector('[data-pwa-install-guide]');if(standalone){installState.textContent='از آیکن دستگاه و بدون نوار مرورگر اجرا می‌شود.';installAction.textContent='نصب شده';installAction.disabled=true;if(guide)guide.hidden=true}else if(deferredInstallPrompt){installState.textContent='مرورگر آماده است اپ سکنا را روی این دستگاه نصب کند.';installAction.textContent='نصب روی دستگاه';installAction.disabled=false}else if(isIOS()){installState.textContent='از Share به صفحه اصلی اضافه می‌شود؛ در iOS 26 حالت Web App پیش‌فرض است.';installAction.textContent='راهنمای نصب';installAction.disabled=false}else{installState.textContent='اگر مرورگر نصب مستقیم ارائه نکند، از منوی مرورگر استفاده کنید.';installAction.textContent='راهنمای نصب';installAction.disabled=false}}
  const updateState=d.querySelector('[data-pwa-update-state]'),updateAction=d.querySelector('[data-pwa-update-action]');
  if(updateState&&updateAction){if(appUx.reloadDeferred){updateState.textContent='نسخه جدید فعال شده؛ بازخوانی صفحه تا تعیین تکلیف سفارش یا پرداخت به تعویق افتاده است.';updateAction.textContent='بازخوانی امن';updateAction.disabled=false}else if(appUx.update==='ready'){updateState.textContent='نسخه جدید دانلود شده؛ با تأیید شما فعال می‌شود تا وسط کار صفحه ناگهانی reload نشود.';updateAction.textContent='به‌روزرسانی';updateAction.disabled=false}else if(appUx.update==='checking'){updateState.textContent='در حال بررسی نسخه جدید…';updateAction.textContent='در حال بررسی…';updateAction.disabled=true}else if(appUx.update==='activating'){updateState.textContent='نسخه جدید در حال فعال‌شدن است…';updateAction.textContent='در حال فعال‌سازی…';updateAction.disabled=true}else{updateState.textContent='به‌روزرسانی در پس‌زمینه بررسی می‌شود و بدون اجازه وسط عملیات reload نمی‌شود.';updateAction.textContent='بررسی';updateAction.disabled=false}}
  const off=d.querySelector('[data-pwa-offline-state]');if(off)off.textContent=appUx.offlineReady?'این دستگاه برای کار محدود در قطعی کوتاه اینترنت آماده است؛ اعتبار دسترسی محدود و امنیتی است.':'برای قطعی کوتاه اینترنت هنوز bootstrap امن این دستگاه آماده نیست.';
  const ps=d.querySelector('[data-pwa-push-state]');if(ps)ps.textContent=appUx.pushText;
  const pushAction=d.querySelector('[data-pwa-push-action]');
  if(pushAction){pushAction.disabled=busy;pushAction.textContent=appUx.pushPending?'بررسی درخواست اعلان':appUx.pushActive?'خاموش‌کردن روی این گوشی':appUx.pushPermissionReady?'اجازه اعلان گوشی':'فعال‌کردن روی این گوشی';}
  const prefs=appUx.notificationPrefs,master=d.querySelector('[data-pwa-pref-master]'),operations=d.querySelector('[data-pwa-pref-operations]'),management=d.querySelector('[data-pwa-pref-management]'),prefState=d.querySelector('[data-pwa-pref-state]'),prefSummary=d.querySelector('[data-pwa-pref-summary]');
  if(master&&operations&&management){
    const known=!!prefs,loading=appUx.notificationPrefsLoading===true,missing=appUx.notificationPrefsMissing===true;
    if(prefSummary)prefSummary.textContent=appUx.notificationPrefBusy?'در حال ذخیره…':loading?'در حال دریافت…':missing?'هنوز تنظیم نشده':!known?'در دسترس نیست':prefs.push_enabled===true?'روشن · همه گوشی‌ها':'خاموش';
    // When the account has no settings record yet, allow an explicit first save;
    // never silently enable notifications or assume that a missing record is true.
    if(!appUx.notificationPrefBusy){master.checked=known&&prefs.push_enabled===true;operations.checked=known&&prefs.push_operations_enabled===true;management.checked=known&&prefs.push_management_enabled===true;}
    const enabled=!loading&&(known||missing)&&!appUx.notificationPrefBusy;
    master.disabled=!enabled;operations.disabled=!enabled||!master.checked;management.disabled=!enabled||!master.checked;
    if(prefState)prefState.textContent=appUx.notificationPrefBusy?'در حال ذخیره…':loading?'در حال دریافت وضعیت حساب…':missing?'تنظیمات این حساب هنوز ثبت نشده است؛ برای شروع ارسال Push، گزینه‌ها را روشن کنید.':!known?'تنظیمات از سرور دریافت نشد؛ اتصال را بررسی کنید.':master.checked?'این انتخاب برای همه گوشی‌های این حساب است.':'ارسال Push خاموش است؛ زنگوله و پیام‌های خطا همچنان مستقل‌اند.';
  }
  const tr=d.querySelector('[data-pwa-transition]'),tc=d.querySelector('[data-pwa-transition-copy]');if(tr&&tc){tr.hidden=!appUx.transition;if(appUx.transition)tc.textContent=transitionCopy(appUx.transition)+(appUx.transition.pwa_reinstall_required?' نصب روی آدرس جدید را از همین صفحه انجام دهید.':'')+(appUx.transition.push_resubscribe_required?' اعلان‌ها را نیز روی آدرس جدید دوباره بررسی کنید.':'')}
}
function ensureUiShallow(){const panel=document.querySelector('[data-user-menu-panel]');if(!panel)return;if(!panel.querySelector('[data-public-pwa-entry]'))ensureUi()}
function showInstallGuide(){const d=ensureAppDialog(),g=d.querySelector('[data-pwa-install-guide]');if(!g)return;if(isIOS())g.innerHTML='<strong>نصب روی iPhone / iPad</strong><ol><li>منوی Share / اشتراک‌گذاری مرورگر را باز کنید.</li><li>«Add to Home Screen / افزودن به صفحه اصلی» را انتخاب کنید.</li><li>اگر «Open as Web App» نمایش داده شد، روشن بماند و سپس Add را بزنید.</li></ol>';else g.innerHTML='<strong>نصب از مرورگر</strong><p>در منوی مرورگر گزینه «Install app / نصب برنامه» یا «Add to Home Screen» را انتخاب کنید. اگر این گزینه دیده نمی‌شود، مرورگر فعلی نصب مستقیم PWA را ارائه نمی‌کند.</p>';g.hidden=false}
async function requestInstall(){ensureUi();if(isStandalone()){syncAppCenter();return}markInstallSuggestion();if(deferredInstallPrompt){const prompt=deferredInstallPrompt;deferredInstallPrompt=null;try{await prompt.prompt();const result=await prompt.userChoice;if(result?.outcome==='accepted')installedThisSession=true;}catch{showInstallGuide()}syncAppCenter();return}showInstallGuide();syncAppCenter()}
function maybeSuggestInstall(){if(isStandalone()||!installSuggestionDue())return;if(body.dataset.page!=='home'||document.visibilityState!=='visible'||document.querySelector('dialog[open]'))return;if(!deferredInstallPrompt&&!isIOS())return;markInstallSuggestion();syncAppCenter(); /* The menu already offers installation; never interrupt the shift. */}
function bindServiceWorkerRegistration(reg){
  if(!reg||appUx.swBound.has(reg))return;
  appUx.swBound.add(reg);
  const inspect=worker=>{
    if(!worker)return;
    worker.addEventListener('statechange',()=>{
      if(worker.state!=='installed'||!navigator.serviceWorker.controller)return;
      appUx.update='ready';appUx.updateWorker=reg.waiting||worker;syncAppCenter();
      if(!appUx.updateToastShown){
        appUx.updateToastShown=true;
        window.SoknaUI?.toast?.('نسخه جدید اپ آماده است. هر زمان مناسب بود آن را فعال کنید.',{tone:'info',title:'به‌روزرسانی اپ',duration:8000,actionLabel:'بررسی',onAction:openAppCenter,key:'sokna-pwa-update-ready'});
      }
    });
  };
  if(reg.waiting&&navigator.serviceWorker.controller){appUx.update='ready';appUx.updateWorker=reg.waiting}
  if(reg.installing)inspect(reg.installing);
  reg.addEventListener('updatefound',()=>inspect(reg.installing));
  syncAppCenter();
}
async function ensureSwLifecycle(){const reg=await sw();bindServiceWorkerRegistration(reg);return reg}
// E01/OPS-06: A worker takeover must never throw away an unacknowledged order,
// unfinished draft or unresolved financial command. The check is synchronous so
// controllerchange cannot race with a delayed confirmation dialog.
function unsafeForReload(){
  try{
    const intent=new Event('sokna:pwa-before-reload',{cancelable:true});
    document.dispatchEvent(intent);
    if(intent.defaultPrevented)return true;
    if(window.SoknaHallTransport?.hasUnresolvedMutations?.()===true)return true;
  }catch{return true} // fail closed when the state cannot be checked
  return false;
}
function deferUnsafeReload(){
  appUx.reloading=false;appUx.reloadDeferred=true;appUx.update='ready';syncAppCenter();
  window.SoknaUI?.toast?.('به‌روزرسانی تا تعیین تکلیف سفارش یا پرداخت فعلی عقب افتاد. پس از بررسی نتیجه دوباره از منوی اپ اقدام کنید.',{tone:'warning',title:'به‌روزرسانی اپ',duration:9000});
}
async function requestUpdate(){
  if(appUx.reloading||appUx.update==='activating')return;
  if(appUx.reloadDeferred){
    if(unsafeForReload()){deferUnsafeReload();return}
    appUx.reloadDeferred=false;location.reload();return;
  }
  if(unsafeForReload()){appUx.update='ready';syncAppCenter();window.SoknaUI?.toast?.('پیش از فعال‌سازی نسخه جدید، سفارش یا پرداخت نامطمئن را تعیین تکلیف کنید.',{tone:'warning',title:'به‌روزرسانی اپ'});return}
  try{
    const reg=await ensureSwLifecycle();
    // Re-evaluate after awaiting service worker readiness; work may have started.
    if(unsafeForReload()){appUx.update=reg.waiting?'ready':'current';syncAppCenter();return}
    if(reg.waiting&&navigator.serviceWorker.controller){
      appUx.update='activating';appUx.updateWorker=reg.waiting;appUx.reloading=true;syncAppCenter();
      reg.waiting.postMessage({type:'sokna:activate-update'});return;
    }
    appUx.update='checking';syncAppCenter();await reg.update();await wait(350);
    if(reg.waiting&&navigator.serviceWorker.controller){appUx.update='ready';appUx.updateWorker=reg.waiting; /* The update row already shows this status. */}
    else{appUx.update='current';syncAppCenter(); /* Current version is already shown: avoid redundant success toast. */}
  }catch(e){appUx.reloading=false;appUx.update='current';pwaInlineError('update',humanError(e,'بررسی به‌روزرسانی انجام نشد.'))}
  finally{syncAppCenter()}
}
function onControllerChange(){
  if(appUx.reloading){
    if(unsafeForReload()){deferUnsafeReload();return}
    appUx.reloading=false;location.reload();return;
  }
  if(appUx.reloadDeferred){appUx.update='ready';syncAppCenter();return}
  appUx.update='current';syncAppCenter();
}
async function refreshOfflineReadiness(showFeedback=false){let ok=false;try{ok=await persistOfflineBootstrap();if(ok)await signalOfflineWorker('sokna:warm-offline')}catch{}appUx.offlineReady=ok;syncAppCenter();if(ok)pwaInlineError('offline','');if(showFeedback){pwaInlineError('offline',ok?'':'آمادگی شبکه داخلی کامل نیست؛ اتصال امن شبکه کافه و دسترسی همین دستگاه را بررسی کنید.');/* The readiness status is already displayed in this row; no duplicate success toast. */}return ok}
async function renderTransition(){if(!transitionId)return;let t=null;try{t=await req(u('/api/staff/deployment-transition')+'?rebind_id='+encodeURIComponent(transitionId),{},8000)}catch{return}appUx.transition=t;syncAppCenter();try{const x=new URL(location.href);x.searchParams.delete('origin_transition');history.replaceState(history.state,'',x.pathname+(x.searchParams.toString()?'?'+x.searchParams.toString():'')+x.hash)}catch{}window.SoknaUI?.toast?.(transitionCopy(t),{tone:'warning',title:'تغییر آدرس سامانه',duration:9000,actionLabel:'بررسی',onAction:openAppCenter,key:'sokna-origin-transition'})}
async function loadNotificationPreferences(existingModel=null,force=false){
  if(appUx.notificationPrefBusy&&!force)return appUx.notificationPrefs;
  if(!existingModel){appUx.notificationPrefsLoading=true;syncAppCenter();}
  try{
    const m=existingModel||await model(),raw=m?.payload?.push?.preferences||null;
    if(appUx.notificationPrefBusy&&!force)return appUx.notificationPrefs;
    appUx.notificationPrefsMissing=!raw||typeof raw!=='object';
    appUx.notificationPrefs=appUx.notificationPrefsMissing?null:{
      in_app_enabled:Number(raw.in_app_enabled??1)===1,
      push_enabled:Number(raw.push_enabled??0)===1,
      push_operations_enabled:Number(raw.push_operations_enabled??1)===1,
      push_management_enabled:Number(raw.push_management_enabled??0)===1
    };
    pwaInlineError('prefs','');
    return appUx.notificationPrefs;
  }finally{appUx.notificationPrefsLoading=false;syncAppCenter();}
}
async function saveNotificationPreferences(){
  if(appUx.notificationPrefBusy||appUx.notificationPrefsLoading)return;
  const d=ensureAppDialog(),master=d.querySelector('[data-pwa-pref-master]'),operations=d.querySelector('[data-pwa-pref-operations]'),management=d.querySelector('[data-pwa-pref-management]');
  if(!master||!operations||!management)return;
  const before=appUx.notificationPrefs,missing=appUx.notificationPrefsMissing===true;
  const next={in_app_enabled:before?.in_app_enabled!==false,push_enabled:master.checked,
    push_operations_enabled:operations.checked,push_management_enabled:management.checked};
  appUx.notificationPrefBusy=true;appUx.notificationPrefs=next;appUx.notificationPrefsMissing=false;
  pwaInlineError('prefs','');syncAppCenter();
  try{
    await command('notification.preferences.save',next);
    // Confirm the server result, instead of treating a committed command as
    // proof that the changed read-model is already synchronized.
    const confirmed=await loadNotificationPreferences(null,true);
    if(!confirmed||['push_enabled','push_operations_enabled','push_management_enabled'].some(key=>confirmed[key]!==next[key]))
      throw new Error('تنظیمات ارسال شد ولی همگام‌سازی آن هنوز تأیید نشده است. دوباره درخواست نفرستید؛ وضعیت را تازه بررسی کنید.');
    pwaInlineError('prefs','');pwaInlineError('push','');
    /* No redundant success toast: checkboxes and summary already reflect the result. */
    void status().catch(e=>pwaInlineError('push',humanError(e,'وضعیت اعلان این دستگاه دریافت نشد.')));
  }catch(e){appUx.notificationPrefs=before;appUx.notificationPrefsMissing=missing;
    pwaInlineError('prefs',humanError(e,'ذخیره تنظیمات اعلان قطعی نشد؛ قبل از تکرار نتیجه را بررسی کنید.'));
  }finally{appUx.notificationPrefBusy=false;syncAppCenter();}
}
function ui(text,active=false){ensureUi();appUx.pushActive=active;appUx.pushText=String(text||'');const d=appUx.dialog,b=d?.querySelector('[data-pwa-push-action]');if(b){b.disabled=busy;b.textContent=appUx.pushPending?'بررسی درخواست اعلان':active?'خاموش‌کردن روی این گوشی':appUx.pushPermissionReady?'اجازه اعلان گوشی':'فعال‌کردن روی این گوشی'}syncAppCenter()}
async function status(){
  appUx.pushPermissionReady=false;
  ensureUi();
  if(isIOS()&&!isStandalone()){
    ui('در آیفون یا آیپد، پس از افزودن برنامه به صفحه اصلی می‌توان اعلان‌ها را فعال کرد.');
    return {active:false,installRequired:true};
  }
  if(!window.isSecureContext||!('serviceWorker'in navigator)||!('PushManager'in window)||!('Notification'in window)||!crypto?.subtle){
    ui('اعلان گوشی در این مرورگر یا اتصال در دسترس نیست.');
    return {active:false,unsupported:true};
  }
  const reg=await ensureSwLifecycle();
  const sub=await reg.pushManager.getSubscription();
  const pending=await pushPendingState();
  // Read account preferences and the Public/Local push configuration even on a
  // FIRST-TIME device. Returning early for !sub previously left the toggle
  // without prefEnabled/categoryEnabled and blocked every new subscription.
  const m=await model();
  await loadNotificationPreferences(m);
  const push=m?.payload?.push||{};
  const rows=Array.isArray(push.subscriptions)?push.subscriptions:[];
  const bindingReady=push.binding_ready===true;
  const readiness=pushReadiness(m),ready=readiness.ready;
  const permission=Notification.permission==='granted';
  const prefEnabled=appUx.notificationPrefs?.push_enabled===true;
  const categoryEnabled=!!(appUx.notificationPrefs?.push_operations_enabled||appUx.notificationPrefs?.push_management_enabled);
  appUx.pushPermissionReady=!appUx.pushPending&&ready&&prefEnabled&&categoryEnabled&&Notification.permission==='default';
  const base={active:false,sub,reg,model:m,ready,bindingReady,readinessReason:readiness.reason,permission,prefEnabled,categoryEnabled,pending,rows};
  if(!sub){
    const reason=Notification.permission==='denied'?'مجوز اعلان در تنظیمات مرورگر یا سیستم مسدود است.':
      !ready?readiness.reason:
      !prefEnabled?'اعلان گوشی برای حساب خاموش است؛ ابتدا تنظیمات حساب را فعال کن.':
      !categoryEnabled?'نوع اعلان انتخاب نشده؛ عملیات یا مدیریت را فعال کن.':
      appUx.pushPermissionReady?'ابتدا اجازه اعلان گوشی را بده؛ سپس ثبت این دستگاه را انجام بده.':'اعلان روی این دستگاه ثبت نشده است؛ برای فعال‌سازی انتخاب کن.';
    ui(pending?pushPendingMessage(pending):reason);
    return {...base,owned:false,hash:''};
  }
  const h=await hashEndpoint(String(sub.endpoint||''));
  const owned=rows.some(x=>String(x.endpoint_hash||'')===h);
  const active=owned&&ready&&permission&&prefEnabled&&categoryEnabled&&!pending;
  ui(pending?pushPendingMessage(pending):active?msg.active:
    !permission?(appUx.pushPermissionReady?'ابتدا اجازه اعلان گوشی را بده؛ سپس ثبت دستگاه را بررسی کن.':'مجوز اعلان مرورگر فعال نیست.'):
    !ready?readiness.reason:
    !prefEnabled?'ارسال Push برای این حساب خاموش است؛ از «اعلان‌های حساب» روشنش کن.':
    !categoryEnabled?'هیچ نوع اعلانی انتخاب نشده؛ اعلان‌های عملیات یا مدیریت را فعال کن.':
    msg.notOwned,active);
  return {...base,active,owned,hash:h};
}
async function handlePushAction(){
  if(busy)return;
  if(isIOS()&&!isStandalone()){showInstallGuide();syncAppCenter();return}
  if(appUx.pushPending)return toggle();
  // Permission must be requested directly from the explicit user gesture, not after network awaits.
  if(appUx.pushPermissionReady&&Notification.permission==='default'){
    busy=true;appUx.pushPermissionReady=false;pwaInlineError('push','');syncAppCenter();
    try{const permission=await Notification.requestPermission();if(permission!=='granted'){ui('مجوز اعلان روی این گوشی فعال نشده است.');return}await status();}
    catch(e){pwaInlineError('push',humanError(e,'مجوز یا وضعیت اعلان گوشی دریافت نشد.'));}
    finally{busy=false;syncAppCenter();}return;
  }
  return toggle();
}
async function settlePushIntent(done){
  const {row,result}=done;
  if(!pushIntentOwned(row)||result.state!=='committed'||result.request_id!==row.request_id||result.terminal!==true)throw new Error('push_registration_pending');
  // A committed unsubscribe must remove only the exact old browser subscription,
  // never a replacement endpoint or another account's pending request.
  if(row.kind==='notification.push.unsubscribe'&&row.binding===bindingValue){
    const reg=await ensureSwLifecycle(),sub=await reg.pushManager.getSubscription();
    if(sub&&await hashEndpoint(String(sub.endpoint||''))===row.endpoint_hash){
      await sub.unsubscribe();const after=await reg.pushManager.getSubscription();
      if(after&&await hashEndpoint(String(after.endpoint||''))===row.endpoint_hash)throw new Error('push_registration_pending');
    }
  }
  // Wait for the actual read-model, not merely a committed receipt. A retired
  // endpoint need not remain present after a browser/device change; its visible
  // terminal receipt still settles the original request, not the new device.
  const st=await status();
  if(st.unsupported||st.installRequired||!Array.isArray(st.rows))throw new Error('push_registration_pending');
  const present=st.rows.some(x=>String(x.endpoint_hash||'')===row.endpoint_hash);
  const visible=result.visibility?.visible===true;
  const same=!!st.sub&&st.hash===row.endpoint_hash&&row.binding===bindingValue;
  const confirmed=row.kind==='notification.push.subscribe'?(present||(!same&&visible)):!present;
  if(!visible||!confirmed||st.model?.stale===true){ui('نتیجه درخواست ثبت شده، اما همگام‌سازی هنوز تأیید نشده است؛ همین درخواست را دوباره بررسی کنید.');return}
  await pushIntentStore('clear',row);await status();
}
async function toggle(){
  if(busy)return;
  busy=true;pwaInlineError('push','');ui('در حال بررسی…');
  try{
    // Reconcile before any new action, including after reload, loss of browser
    // permission or a changed account. A check never becomes a new mutation.
    const previous=await pushPendingState();
    if(previous){if(!pushIntentOwned(previous)){ui(pushPendingMessage(previous));return}await settlePushIntent(await reconcilePushIntent(previous));return;}
    const st=await status();if(st.unsupported||st.installRequired)return;
    if(st.pending){ui(pushPendingMessage(st.pending));return;}
    if(st.sub&&st.active){
      await settlePushIntent(await command('notification.push.unsubscribe',{endpoint:String(st.sub.endpoint||'')}));return;
    }
    if(!st.prefEnabled||!st.categoryEnabled){
      const message=!st.prefEnabled?'ارسال Push حساب خاموش است؛ ابتدا در «تنظیمات ارسال به گوشی‌ها» روشنش کنید.':'نوع اعلانی برای گوشی انتخاب نشده است؛ حداقل یک دسته را فعال کنید.';
      ui(message);pwaInlineError('push',message);
      appUx.dialog?.querySelector('[data-pwa-pref-details]')?.setAttribute('open','');return;
    }
    if(!st.ready){
      const message=st.readinessReason||'وضعیت زیرساخت ارسال اعلان هنوز تأیید نشده است.';
      ui(message);pwaInlineError('push',message);return;
    }
    if(Notification.permission!=='granted'){const message=Notification.permission==='denied'?'مجوز اعلان دستگاه مسدود است؛ آن را در تنظیمات مرورگر یا سیستم‌عامل فعال کنید.':appUx.pushPermissionReady?'برای ادامه دکمه «اجازه اعلان گوشی» را بزن.':'مجوز اعلان روی این گوشی فعال نشده است.';ui(message);if(Notification.permission==='denied')pwaInlineError('push',message);return;}
    let sub=st.sub;
    if(!sub){
      const cfg=st.model?.payload?.push||{};
      sub=await st.reg.pushManager.subscribe({userVisibleOnly:true,applicationServerKey:vapidBytes(String(cfg.vapid_public_key))});
    }
    await settlePushIntent(await command('notification.push.subscribe',{subscription:sub.toJSON()}));
  }catch(e){const message=humanError(e,'فعال‌سازی اعلان کامل نشد. وضعیت درخواست را بررسی کنید.');
    ui(message);pwaInlineError('push',message);
  }finally{busy=false;syncAppCenter();}
}
async function detachBeforeLogout(link){if(busy)return;busy=true;try{await offlineClear();await signalOfflineWorker('sokna:purge-offline');if('serviceWorker'in navigator){const reg=await navigator.serviceWorker.getRegistration(u('/staff/'));const sub=reg?await reg.pushManager.getSubscription():null;if(sub){const endpoint=String(sub.endpoint||'');try{await Promise.race([command('notification.push.unsubscribe',{endpoint}),wait(1200)])}catch{}try{await sub.unsubscribe()}catch{}}}}finally{location.href=link.href}}
document.addEventListener('click',e=>{const a=e.target.closest('a.sc-user-menu__link--logout, .sc-shell__footer a');if(!a||!a.href||!a.href.includes('/staff/logout'))return;e.preventDefault();detachBeforeLogout(a)});
window.addEventListener('beforeinstallprompt',e=>{e.preventDefault();deferredInstallPrompt=e;ensureUi();syncAppCenter()},{passive:false});
window.addEventListener('appinstalled',()=>{deferredInstallPrompt=null;installedThisSession=true;markInstallSuggestion();syncAppCenter();/* Installation status is shown in the device menu; do not duplicate it as a toast. */});
window.addEventListener('online',()=>{syncAppCenter();void refreshOfflineReadiness(false)},{passive:true});
window.addEventListener('offline',syncAppCenter,{passive:true});
document.addEventListener('sokna:staff-read-meta',e=>{const d=e.detail||{};appUx.transport=String(d.transport||'');appUx.stale=d.stale===true;syncAppCenter()});
if('serviceWorker'in navigator)navigator.serviceWorker.addEventListener('controllerchange',onControllerChange);
ensureUi();void renderTransition(); /* Push status is fetched only when the device settings are opened. */
void refreshOfflineReadiness(false);
setTimeout(()=>{void ensureSwLifecycle().then(reg=>reg.update()).catch(()=>{})},8000);
setTimeout(maybeSuggestInstall,INSTALL_SUGGEST_DELAY);
window.addEventListener('pageshow',()=>{syncAppCenter();void refreshOfflineReadiness(false);void ensureSwLifecycle().catch(()=>{})},{passive:true});
window.SoknaPublicDeviceDiagnostics={binding:bindingValue,staffScope:absolute('/staff/'),staffWorker:absolute('/staff/sw.js'),offlineBootstrap:'bounded-lan-v1',installOwner:'public-device-v2',appCenter:'pwa-experience-v1',originTransition:transitionId||''};
})();
