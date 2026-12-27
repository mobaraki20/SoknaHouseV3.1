(()=>{'use strict';
const R=window.SoknaStaffRuntime;if(!R)return;
const root=()=>document.querySelector('[data-operator-workspace]');
const prepRoot=()=>document.querySelector('[data-preparation-workspace]');
const cfg=()=>{const n=root(),staff=document.querySelector('[data-staff-order-route]');return {api:n?.dataset.api||R.appPath('/operator/api.php'),orderApi:n?.dataset.orderApi||R.appPath('/staff/api.php'),financeApi:n?.dataset.financeApi||R.appPath('/finance/api.php'),subscriberApi:n?.dataset.subscriberApi||R.appPath('/subscribers/api.php'),csrf:n?.dataset.csrf||staff?.dataset.csrf||''}};
const request=(url,opt={})=>R.json(url,opt);
const hall={host:'local',request,mutate:async p=>{const c=cfg();return R.json(c.api,{method:'POST',body:JSON.stringify({...p,csrf_token:c.csrf})})},financeMutate:async p=>{const c=cfg();return R.json(c.financeApi,{method:'POST',body:JSON.stringify({...p,csrf_token:c.csrf})})},canMutate:()=>true};
// A Local web finalize uses the same durable transaction receipt as LAN realtime.
// Store the exact pending envelope before sending; after commit retain only identifiers
// until Hall verifies the account. Never regenerate an unresolved operation ID.
const actor=()=>String(document.body?.dataset.projectionId||'');
const intentPrefix=()=>`sokna.local.order-intent.v1:${new URL(cfg().orderApi,document.baseURI).href}:${actor()}:`;
const intentKey=id=>intentPrefix()+Number(id);
const validId=id=>typeof id==='string'&&/^local-order-[a-f0-9]{32}$/.test(id);
const blocked=()=>({phase:'blocked'});
function pendingFinalizationForTable(id){
 if(!Number.isSafeInteger(Number(id))||Number(id)<1)return null;
 if(!/^user:[1-9]\d*$/.test(actor()))return blocked();
 try{
  const raw=localStorage.getItem(intentKey(id));if(raw===null)return null;
  const v=JSON.parse(raw);
  if(!v||v.v!==1||!validId(v.intent_id)||Number(v.table_id)!==Number(id)||v.actor!==actor())return blocked();
  if(v.phase==='pending'&&v.envelope?.intent_id===v.intent_id&&Number(v.envelope?.payload?.table_id)===Number(id))return v;
  if(v.phase==='committed'&&validReceipt(v.result))return v;
  return blocked();
 }catch{return blocked()}
}
const validReceipt=r=>r&&['order_id','session_id','draft_id','draft_version'].every(k=>Number.isSafeInteger(Number(r[k]))&&Number(r[k])>0)&&Number.isSafeInteger(Number(r.total_amount))&&Number(r.total_amount)>=0;
function storeIntent(id,value){
 const key=intentKey(id);localStorage.setItem(key,JSON.stringify(value));
 if(localStorage.getItem(key)!==JSON.stringify(value))throw new Error('ذخیره شناسه پیگیری ثبت سفارش ممکن نیست.');
}
const intentError=message=>Object.assign(new Error(message),{order_intent_pending:true});
const unknown=()=>intentError('نتیجه ثبت سفارش هنوز مشخص نیست؛ فقط همان ثبت قبلی را پیگیری کنید.');
const competingIntent=()=>Object.assign(new Error('ثبت دیگری برای این میز در حال پیگیری است. این سفارش ارسال نشد؛ پس از تعیین نتیجه قبلی، حساب را تازه کنید.'),{code:'version_conflict',order_intent_competing:true});
const get=async(action,params={})=>{const c=cfg();const q=Object.entries(params).map(([k,v])=>`&${encodeURIComponent(k)}=${encodeURIComponent(v)}`).join('');return R.json(`${c.orderApi}?action=${encodeURIComponent(action)}${q}`)};
const post=async payload=>{const c=cfg();return R.json(c.orderApi,{method:'POST',body:JSON.stringify({...payload,csrf_token:c.csrf})})};
const intentFlights=new Map();
function serializedIntent(id,work,join=true){
 const k=intentKey(id);if(intentFlights.has(k))return join?intentFlights.get(k):Promise.reject(competingIntent());
 const promise=Promise.resolve().then(work).finally(()=>intentFlights.delete(k));
 intentFlights.set(k,promise);return promise;
}
// All compare/write/remove steps use one browser-origin mutex. Web Locks are
// not available on plain HTTP LAN. An IndexedDB readwrite transaction gives
// that path an exclusive, automatically released critical section as well.
// The store is only a mutex; the existing durable envelope remains in localStorage.
// Never hold a storage lock across a network request or use a timed lease.
const coordinationUnavailable=()=>intentError('هماهنگی امن ثبت سفارش در این مرورگر در دسترس نیست؛ ثبت تازه انجام نشد.');
let coordinationDb;
function openCoordinationDb(){
 if(coordinationDb)return coordinationDb;
 const opening=new Promise((resolve,reject)=>{
  if(!globalThis.indexedDB){reject(coordinationUnavailable());return;}
  let request;try{request=indexedDB.open('sokna-local-order-coordination-v1',1)}catch{reject(coordinationUnavailable());return;}
  let failed=false;
  const fail=()=>{failed=true;reject(coordinationUnavailable())};
  request.onupgradeneeded=()=>{if(!request.result.objectStoreNames.contains('mutex'))request.result.createObjectStore('mutex')};
  request.onblocked=fail;request.onerror=fail;
  request.onsuccess=()=>{const db=request.result;if(failed){db.close();return;}db.onversionchange=()=>{db.close();coordinationDb=undefined};db.onclose=()=>{coordinationDb=undefined};resolve(db)};
 });
 coordinationDb=opening;opening.catch(()=>{if(coordinationDb===opening)coordinationDb=undefined});return opening;
}
async function withIntentStorage(id,work){
 if(navigator.locks?.request)return navigator.locks.request(intentKey(id),work);
 const db=await openCoordinationDb();
 return new Promise((resolve,reject)=>{
  let tx,req,result,failure;
  try{tx=db.transaction('mutex','readwrite');req=tx.objectStore('mutex').get(intentKey(id));}catch{reject(coordinationUnavailable());return;}
  // The synchronous localStorage comparison and mutation execute while the
  // readwrite transaction is exclusive, including across independent tabs.
  req.onsuccess=()=>{try{result=work()}catch(e){failure=e}};
  tx.oncomplete=()=>failure?reject(failure):resolve(result);
  tx.onabort=()=>reject(coordinationUnavailable());
  tx.onerror=()=>reject(coordinationUnavailable());
 });
}
function clearDeviceDraftAfterCommit(id){
 const key=`sokna:staff-order-draft:v1:${actor()}:${Number(id)}`;
 localStorage.removeItem(key);try{sessionStorage.removeItem(key)}catch{}
}
async function consumeReceipt(id,pending,receipt){
 if(!receipt)return null;
 return withIntentStorage(id,()=>{
  const current=pendingFinalizationForTable(id);
  if(current?.intent_id!==pending.intent_id)throw unknown();
  // An older reply must never roll back a newer durable state or clear a cart twice.
  if(current.phase==='committed')return current.result;
  if(receipt.state==='committed'&&validReceipt(receipt.result)){
   const r={...receipt.result,success:true};
   clearDeviceDraftAfterCommit(id);
   storeIntent(id,{v:1,actor:actor(),table_id:Number(id),intent_id:pending.intent_id,phase:'committed',result:r});
   return r;
  }
  if(receipt.state==='rejected'&&receipt.error_code&&receipt.error_code!=='request_id_conflict'){
   localStorage.removeItem(intentKey(id));
   throw Object.assign(new Error(receipt.result?.message||'ثبت سفارش انجام نشد.'),{code:receipt.error_code,order_intent_rejected:true});
  }
  throw unknown();
 });
}
async function recoverIntent(id,allowSameSend=false){
 const saved=pendingFinalizationForTable(id);
 if(!saved)return null;
 if(saved.phase==='blocked')throw intentError('شناسه پیگیری قابل خواندن نیست؛ ثبت تازه مجاز نیست.');
 if(saved.phase==='committed')return saved.result;
 let response;try{response=await get('draft_finalize_receipt',{intent_id:saved.intent_id})}catch{throw unknown()}
 if(response.receipt)return consumeReceipt(id,saved,response.receipt);
 if(!allowSameSend)throw unknown();
 // A missing receipt is not a negative result: re-send only the exact original envelope.
 try{response=await post(saved.envelope)}catch{throw unknown()}
 const r=await consumeReceipt(id,saved,response.receipt);if(!r)throw unknown();return r;
}
const recoverFinalization=(id,allowSameSend=false)=>serializedIntent(id,()=>recoverIntent(id,allowSameSend));
async function finalizeAtomic(payload){
 const id=Number(payload.table_id);
 return serializedIntent(id,async()=>{
  if(!Number.isSafeInteger(id)||id<1||!/^user:[1-9]\d*$/.test(actor()))throw intentError('هویت پیگیری معتبر نیست.');
  const saved=await withIntentStorage(id,()=>{
   if(pendingFinalizationForTable(id))throw competingIntent();
   const bytes=new Uint8Array(16);globalThis.crypto.getRandomValues(bytes);
   const intent_id='local-order-'+Array.from(bytes,x=>x.toString(16).padStart(2,'0')).join('');
   const envelope={action:'draft_finalize_intent',intent_id,expires_at:new Date(Date.now()+300000).toISOString(),payload};
   const record={v:1,actor:actor(),table_id:id,intent_id,phase:'pending',envelope};
   // A failed storage write must not permit even the first business mutation.
   storeIntent(id,record);return record;
  });
  let response;try{response=await post(saved.envelope)}catch{throw unknown()}
  const r=await consumeReceipt(id,saved,response.receipt);if(!r)throw unknown();return r;
 },false);
}
const readbackTraceSent=new Set();
function traceReadback(id,stage,reasonCode=''){
 const saved=pendingFinalizationForTable(id);if(saved?.phase!=='committed')return;
 const reason=stage==='readback_failed'&&typeof reasonCode==='string'&&/^[a-z][a-z0-9_]{0,79}$/.test(reasonCode)?reasonCode:'';
 const key=saved.intent_id+':'+stage+':'+reason;if(readbackTraceSent.has(key))return;
 if(readbackTraceSent.size>=256)readbackTraceSent.delete(readbackTraceSent.values().next().value);
 readbackTraceSent.add(key);
 const payload={action:'draft_readback_trace',intent_id:saved.intent_id,stage};if(reason)payload.reason_code=reason;
 void post(payload).catch(()=>{});
}
async function completeReadback(id,orderId,sessionId,intentId){
 try{return await withIntentStorage(id,()=>{
  const saved=pendingFinalizationForTable(id);
  if(saved?.phase!=='committed'||saved.intent_id!==intentId||Number(saved.result.order_id)!==Number(orderId)||Number(saved.result.session_id)!==Number(sessionId))return false;
  traceReadback(id,'readback_verified');
  localStorage.removeItem(intentKey(id));return true;
 })}catch{return false}
}
// Terminal reconciliation is read-only on the server; it never resends a
// committed order or treats a missing receipt as a negative result.
async function completeTerminalReadback(id,pending){
 if(pending?.phase!=='committed')return null;
 try{
  const response=await get('draft_terminal_readback',{table_id:id,intent_id:pending.intent_id});
  const proof=response?.terminal,keys=['order_id','order_number','session_id','draft_id','draft_version'];
  if(response?.success!==true||!['moved','cancelled','closed'].includes(proof?.state)||proof.intent_id!==pending.intent_id||Number(proof.table_id)!==Number(id)||
     !keys.every(k=>Number.isSafeInteger(Number(proof.result?.[k]))&&Number(proof.result[k])>0&&Number(proof.result[k])===Number(pending.result[k])))return null;
  return await withIntentStorage(id,()=>{
   const saved=pendingFinalizationForTable(id);
   if(saved?.phase!=='committed'||saved.intent_id!==pending.intent_id||!keys.every(k=>Number(saved.result[k])===Number(proof.result[k])))return null;
   traceReadback(id,'readback_verified');localStorage.removeItem(intentKey(id));return proof.state;
  });
 }catch{return null}
}
hall.orderTransport={localIntentV1:true,canMutate:()=>true,get,post,finalizeAtomic,pendingFinalizationForTable,recoverFinalization,traceReadback,completeReadback,completeTerminalReadback,isIntentStorageKey:(key,id)=>key===intentKey(id)};
const finance={host:'local',request,post:async(url,payload={})=>{const c=cfg();return R.json(url,{method:'POST',body:JSON.stringify({...payload,csrf_token:c.csrf})})}};
const preparation={host:'local',load:async()=>{const n=prepRoot();return R.json(n?.dataset.api||R.appPath('/waiter/api.php'))},mutate:async payload=>{const n=prepRoot(),csrf=n?.dataset.csrf||'';return R.json(n?.dataset.api||R.appPath('/waiter/api.php'),{method:'POST',body:JSON.stringify({...payload,csrf_token:csrf})})},normalizeAction:action=>String(action||''),isStale:()=>false,lastSync:()=>'',meta:()=>({stale:false,last_sync_at:'',connectivity:null})};
R.register('hall',hall);R.register('finance',finance);R.register('preparation',preparation);
window.SoknaHallTransport=hall;window.SoknaFinanceTransport=finance;
})();
