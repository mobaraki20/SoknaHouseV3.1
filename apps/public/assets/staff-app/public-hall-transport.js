(()=>{'use strict';
const R=window.SoknaStaffRuntime||null,body=document.body,base=(body?.dataset.appBase||body?.dataset.basePath||'').replace(/\/$/,'');
const u=p=>base+'/'+String(p||'').replace(/^\//,'');
const browserBase=()=>{const href=typeof location==='object'&&location&&typeof location.href==='string'?String(location.href):'';if(href&&href!=='null'&&!href.startsWith('null:'))return href;const docBase=typeof document==='object'&&document&&typeof document.baseURI==='string'?String(document.baseURI):'';if(docBase&&docBase!=='null'&&!docBase.startsWith('null:'))return docBase;throw Object.assign(new Error('Browser origin is unavailable.'),{code:'browser_origin_unavailable'});};
const absolute=v=>new URL(String(v||''),browserBase());
const uid=(p='staff')=>`${p}-${Date.now().toString(36)}-${Math.random().toString(16).slice(2,10)}`;
const now=()=>window.SoknaLocale.nowInstant(),later=(s=120)=>new Date(Date.parse(window.SoknaLocale.nowInstant())+s*1000).toISOString(),sleep=ms=>new Promise(resolve=>setTimeout(resolve,ms));
const TEST=window.__SOKNA_STAFF_TRANSPORT_TEST__||{},OFFLINE_LAN_BOOTSTRAP=body?.dataset.lanOfflineBootstrap==='1',REQUEST_TIMEOUT_MS=Number(TEST.requestTimeoutMs||7000),RESULT_TIMEOUT_MS=Number(TEST.resultTimeoutMs||4500),WORKFLOW_DEADLINE_MS=Number(TEST.workflowDeadlineMs||12000),POLL_INTERVAL_MS=Number(TEST.pollIntervalMs||350),LEDGER_TTL_MS=Number(TEST.ledgerTtlMs||7*24*60*60*1000),LEDGER_MAX=Number(TEST.ledgerMax||100),WATCH_TIMEOUT_MS=Number(TEST.watchTimeoutMs||10500),VISIBILITY_POLL_MS=Number(TEST.visibilityPollMs||1200),LAN_READY_READ_PREFERENCE_MS=Number(TEST.lanReadyReadPreferenceMs||140),LAN_READY_MUTATION_PREFERENCE_MS=Number(TEST.lanReadyMutationPreferenceMs||100);
let stale=true,lastSync='',publicCommandReady=false,publicWatchRevalidationRequired=false,correctionContractReady=false,correctionTerminalReady=false,previewPrintContractReady=false,houseContractReady=false,houseIdentityContract=false,pendingGuestEditContractReady=false;
const readModelMeta=new Map();
const houseMutations=new Set(['settlement.accommodation_prepare','settlement.accommodation_charge','settlement.accommodation_recover','settlement.accommodation_finalize']);
const isHouseMutation=kind=>houseMutations.has(kind);
const isHouseKind=kind=>String(kind).startsWith('settlement.accommodation_');
function houseTrace(phase,kind='',route='',requestId='',extra={}){
 document.dispatchEvent(new CustomEvent('sokna:house-transport-trace',{detail:{phase,kind,route,correlation:requestId?hashText128(requestId):'',...extra}}));
}
const modelMetaFor=key=>readModelMeta.get(key)||{stale:true,last_sync_at:'',transport:'unknown'};
function commandReadyFromConnectivity(connectivity){const c=connectivity&&typeof connectivity==='object'?connectivity:{};return c.local_fresh===true&&c.active!==false&&c.remote_enabled!==false}
// A public read/health response cannot re-authorize writes after a failed/paused Watch.
// Only a subsequent successful Watch carrying explicit connectivity can renew that proof.
function setPublicCommandReady(value,detail=''){if(value===true&&detail==='public_watch')publicWatchRevalidationRequired=false;const next=value===true&&!publicWatchRevalidationRequired;if(publicCommandReady===next)return;publicCommandReady=next;document.dispatchEvent(new CustomEvent('sokna:staff-mutation-readiness',{detail:{ready:liveMutationReady(),public_ready:publicCommandReady,lan_ready:lanState==='ready',detail:String(detail||'')}}))}
const lanToken=String(body?.dataset.lanToken||''),lanTokenExpiresAt=String(body?.dataset.lanTokenExpiresAt||'');
function normalizedLanBase(value){try{const x=new URL(String(value||''),browserBase());if(x.protocol!=='https:'||x.username||x.password||x.search||x.hash)return '';const current=new URL(browserBase());if(x.origin===current.origin)return '';x.pathname=x.pathname.replace(/\/+$/,'');return x.toString().replace(/\/$/,'')}catch{return ''}}
const lanBase=normalizedLanBase(body?.dataset.lanBaseUrl||'');
let lanState=lanBase?(body?.dataset.lanPrevalidated==='1'?'ready':'unknown'):'disabled',lanDisabledUntil=0,lanProbePromise=null,lanRealtimeKinds=null,lanFailureStreak=0,lanLastLatency=0,lanLastFailure='',lanLastBackoff=0;
function lanConfigured(){if(!lanBase||!lanToken)return false;const exp=Date.parse(lanTokenExpiresAt||'');return !Number.isFinite(exp)||exp>Date.now()+30000}
function lanEndpoint(action,params={}){const x=new URL('lan-staff/api.php',lanBase.replace(/\/?$/,'/') );x.searchParams.set('action',action);Object.entries(params).forEach(([k,v])=>x.searchParams.set(k,String(v)));return x.toString()}
function lanDiagnostics(){let origin='';try{origin=lanBase?new URL(lanBase).origin:''}catch{}return {state:lanState,configured:lanConfigured(),origin,latency_ms:lanLastLatency||0,failure_streak:lanFailureStreak,last_failure:lanLastFailure||'',backoff_ms:lanLastBackoff||0,retry_at:lanDisabledUntil?new Date(lanDisabledUntil).toISOString():''}}
function setLanState(state,detail=''){lanState=state;document.dispatchEvent(new CustomEvent('sokna:lan-transport',{detail:{...lanDiagnostics(),detail:String(detail||'')}}));document.dispatchEvent(new CustomEvent('sokna:staff-mutation-readiness',{detail:{ready:liveMutationReady(),public_ready:publicCommandReady,lan_ready:lanState==='ready',detail:String(detail||'')}}))}
function nextLanBackoff(minimumMs=0){const exp=Math.min(60000,2000*(2**Math.min(5,Math.max(0,lanFailureStreak-1)))),jitter=Math.floor(exp*(0.15+Math.random()*0.2));return Math.max(Number(minimumMs||0),Math.min(60000,exp+jitter))}
function suspendLan(detail='unreachable',minimumMs=0){lanFailureStreak=Math.min(8,lanFailureStreak+1);lanLastFailure=String(detail||'unreachable');if(detail==='unauthorized')lanRealtimeKinds=null;const delay=nextLanBackoff(detail==='unauthorized'?Math.max(60000,minimumMs):minimumMs);lanLastBackoff=delay;lanDisabledUntil=Date.now()+delay;setLanState(detail==='unauthorized'?'auth_invalid':'unavailable',detail)}
function resetLanCircuit(reason='network_change'){lanFailureStreak=0;lanLastFailure='';lanLastBackoff=0;lanDisabledUntil=0;if(lanConfigured()&&lanState!=='ready')setLanState('unknown',reason)}
function lanSupportsRealtime(kind){return lanRealtimeKinds===null||lanRealtimeKinds.has(String(kind||''))}
async function lanJson(action,{method='GET',params={},body:payload=null,timeoutMs=1100}={}){
 if(!lanConfigured())throw requestError('lan_not_configured');const controller=new AbortController(),timer=setTimeout(()=>controller.abort('deadline'),Math.max(250,timeoutMs));
 try{let r;try{r=await fetch(lanEndpoint(action,params),{method,mode:'cors',credentials:'omit',cache:'no-store',headers:{Accept:'application/json','Content-Type':'application/json','X-Sokna-Lan-Token':lanToken},body:payload===null?undefined:JSON.stringify(payload),signal:controller.signal})}catch(err){const e=requestError(controller.signal.aborted?'request_timeout':'lan_unreachable');e.unknown_outcome=method!=='GET';throw e}let j={};try{j=await r.json()}catch{const e=requestError('lan_invalid_response');e.unknown_outcome=method!=='GET';throw e}if(!r.ok||!j||typeof j!=='object'||Array.isArray(j)||j.ok!==true){const validError=!r.ok&&j&&typeof j==='object'&&!Array.isArray(j);const e=requestError(validError?String(j.error||'lan_failed'):'lan_invalid_response');e.http_status=r.status;e.unknown_outcome=method!=='GET'&&(r.ok||r.status>=500||[408,425,429].includes(r.status));throw e}return j}
 finally{clearTimeout(timer)}
}
async function probeLan(force=false){
 if(!lanConfigured())return false;if(!force&&lanState==='ready')return true;if(!force&&Date.now()<lanDisabledUntil)return false;if(lanProbePromise)return lanProbePromise;
 lanProbePromise=(async()=>{const started=performance.now?performance.now():Date.now();try{const j=await lanJson('health',{timeoutMs:700});if(j.mode!=='local_lan'||typeof j.projection_id!=='string'||j.projection_id!==actorScope)throw requestError('lan_identity_mismatch');const kinds=j?.transport?.realtime_kinds;lanRealtimeKinds=Array.isArray(kinds)?new Set(kinds.map(String)):null;lanLastLatency=Math.max(0,Math.round((performance.now?performance.now():Date.now())-started));lanFailureStreak=0;lanLastFailure='';lanLastBackoff=0;lanDisabledUntil=0;setLanState('ready','health_ok');return true}catch(e){lanLastLatency=Math.max(0,Math.round((performance.now?performance.now():Date.now())-started));suspendLan(Number(e?.http_status)===401?'unauthorized':String(e?.code||'unreachable'),Number(e?.http_status)===401?60000:0);return false}finally{lanProbePromise=null}})();return lanProbePromise;
}
function kickLanProbe(force=false){if(!lanConfigured())return;void probeLan(force).then(ok=>{if(ok)document.dispatchEvent(new CustomEvent('sokna:lan-ready'))}).catch(()=>{})}
function liveMutationReady(){return publicCommandReady||lanState==='ready'}
function humanError(code){return ({print_request_in_progress:'چاپ قبلی هنوز در حال پیگیری است یا به‌تازگی ثبت شده؛ وضعیت چاپ را بررسی کنید.',local_unavailable:'ارتباط زنده با سامانه محلی برقرار نیست؛ عملیات حساس موقتاً غیرفعال است.',stale_projection:'نسخه اطلاعات این عملیات با وضعیت فعلی هم‌خوان نیست؛ اطلاعات را تازه کنید و دوباره بررسی کنید.',forbidden:'برای انجام این کار دسترسی ندارید.',session_changed:'جلسه میز تغییر کرده است؛ اطلاعات را تازه کنید.',version_conflict:'اطلاعات از زمان آخرین مشاهده تغییر کرده است؛ دوباره بارگذاری کنید.',prices_changed:'قیمت یکی از آیتم‌ها تغییر کرده است؛ اطلاعات را تازه کنید.',request_pending:'درخواست ثبت شده یا نتیجه آن هنوز نامشخص است؛ وضعیت همان درخواست دوباره بررسی می‌شود.',request_timeout:'پاسخ شبکه در مهلت تعیین‌شده نرسید؛ نتیجه درخواست دوباره بررسی می‌شود.'}[String(code||'')]||'عملیات انجام نشد؛ دوباره تلاش کنید.');}
function requestError(code,message=''){const e=new Error(message||humanError(code));e.code=String(code||'request_failed');return e;}
async function json(url,opt={}){
 const cfg={...opt},timeoutMs=Number(cfg.timeoutMs||REQUEST_TIMEOUT_MS),externalSignal=cfg.signal||null,method=String(cfg.method||'GET').toUpperCase(),mutating=!['GET','HEAD','OPTIONS'].includes(method);delete cfg.timeoutMs;delete cfg.signal;
 const controller=new AbortController(),timer=setTimeout(()=>controller.abort('deadline'),Math.max(250,timeoutMs));let abortForward=null;
 if(externalSignal){abortForward=()=>controller.abort(externalSignal.reason||'cancelled');if(externalSignal.aborted)abortForward();else externalSignal.addEventListener('abort',abortForward,{once:true});}
 try{
  let r;try{r=await fetch(url,{credentials:'same-origin',cache:'no-store',headers:{Accept:'application/json','Content-Type':'application/json',...(cfg.headers||{})},...cfg,signal:controller.signal})}
  catch(err){if(controller.signal.aborted){const e=requestError('request_timeout');e.unknown_outcome=mutating;throw e}const m=window.SoknaUI?.errorText?.(err,'ارتباط با وب عمومی برقرار نشد. دوباره تلاش کنید.')||'ارتباط با وب عمومی برقرار نشد. دوباره تلاش کنید.';const e=requestError('request_failed',m);e.unknown_outcome=mutating;throw e}
  let j={};try{j=await r.json()}catch{const timedOut=controller.signal.aborted,e=requestError(timedOut?'request_timeout':'invalid_response',timedOut?humanError('request_timeout'):'پاسخ وب عمومی قابل خواندن نیست. نتیجه درخواست باید با همان شناسه پیگیری شود.');e.http_status=r.status;e.unknown_outcome=mutating;throw e}
  if(r.status===401){location.href=u('/staff/login');throw requestError('unauthorized','نشست شما پایان یافته است.')}
  if(!r.ok||j.ok===false||j.success===false){const code=String(j.error||j.code||'request_failed'),e=requestError(code,String(j.message||humanError(code)));e.details=j.details||{};e.http_status=r.status;e.unknown_outcome=mutating&&(r.status>=500||[408,425,429].includes(r.status));throw e}
  return j;
 }finally{clearTimeout(timer);if(externalSignal&&abortForward)externalSignal.removeEventListener('abort',abortForward);}
}
function stableValue(v){if(Array.isArray(v))return v.map(stableValue);if(v&&typeof v==='object'){const out={};Object.keys(v).sort().forEach(k=>{out[k]=stableValue(v[k])});return out}return v}
const actorScope=String(body?.dataset.projectionId||'unknown'),ledgerKey=`sokna:staff-command-ledger:v1:${base||'/'}:${actorScope}`;
// Remember when a write fell back to sessionStorage; otherwise a stale
// localStorage entry wins every subsequent read and can resurrect old request IDs.
const storageFallbackMarker=key=>`sokna:staff-storage-fallback:v1:${key}`;
function storageSet(key,value){
 try{localStorage.setItem(key,value);try{sessionStorage.removeItem(key);sessionStorage.removeItem(storageFallbackMarker(key))}catch{}return true}catch{}
 try{sessionStorage.setItem(key,value);sessionStorage.setItem(storageFallbackMarker(key),'1');return true}
 catch{try{sessionStorage.removeItem(key);sessionStorage.removeItem(storageFallbackMarker(key))}catch{}return false}
}
function storageGet(key){
 try{if(sessionStorage.getItem(storageFallbackMarker(key))==='1')return sessionStorage.getItem(key)}catch{}
 try{const v=localStorage.getItem(key);if(v!==null)return v}catch{}
 try{return sessionStorage.getItem(key)}catch{return null}
}
function storageRemove(key){try{localStorage.removeItem(key)}catch{}try{sessionStorage.removeItem(key);sessionStorage.removeItem(storageFallbackMarker(key))}catch{}}
let ledgerCorrupt=false;
function readLedger(){try{const raw=JSON.parse(storageGet(ledgerKey)||'[]'),t=Date.now();if(!Array.isArray(raw))throw new Error('ledger_shape');for(const row of raw)if(String(row?.kind||'').startsWith('deferred:')&&(!row.payload||!row.deferred_kind||row.fingerprint!==commandFingerprint(row.kind,row.payload)))throw new Error('deferred_identity');return raw.filter(x=>x&&(['table_draft.finalize_atomic','settlement.commit','settlement.account_preview_print','settlement.receipt_reprint'].includes(x.kind)||Number(x.keep_until||0)>t))}catch{ledgerCorrupt=true;return []}}
function writeLedger(rows){const value=JSON.stringify(rows);if(!rows.length){storageRemove(ledgerKey);return true}return storageSet(ledgerKey,value)}
function hashText128(value){const seeds=[2166136261,3339675911,2246822519,3266489917],parts=seeds.map(seed=>{let h=seed>>>0;for(let i=0;i<value.length;i++){h^=value.charCodeAt(i);h=Math.imul(h,16777619)}return (h>>>0).toString(16).padStart(8,'0')});return parts.join('')}
function commandFingerprint(kind,payload){return hashText128(JSON.stringify(stableValue({kind,payload})))}
function preparationReprintResource(p){const scope=String(p?.scope||'round');if(scope==='all'&&Number(p?.session_id)>0&&Number(p?.table_id)>0)return 'all:'+Number(p.session_id)+':'+Number(p.table_id);if(scope==='round'&&Number(p?.order_id)>0)return 'round:'+Number(p.order_id);return '';}
function pendingPreparationReprint(p){const key=preparationReprintResource(p);return key?readLedger().find(row=>row.kind==='hall.order_reprint'&&row.prep_resource===key&&row.prep_payload)||null:null;}
function pendingCommand(kind,payload){const fp=commandFingerprint(kind,payload),rows=readLedger(),row=[...rows].reverse().find(x=>x.fingerprint===fp);return {fingerprint:fp,row,rows}}
// A pending finalize fences the whole table, not just an identical cart fingerprint.
function pendingFinalizationForTable(tableId){const id=Number(tableId||0);if(id<0)return null;return readLedger().find(row=>row.kind==='table_draft.finalize_atomic'&&(Number(row.table_id||0)===id||Number(row.table_id||0)===0))||null;}
function pendingCorrectionForSession(sessionId){const id=Number(sessionId||0);return readLedger().find(row=>row.kind==='settlement.discount_correction'&&(Number(row.session_id||0)===id||!Number(row.session_id||0)))||null;}
function correctionSupported(){const m=modelMetaFor('operations');return correctionContractReady&&!m.stale&&(publicCommandReady||(lanState==='ready'&&lanRealtimeKinds!==null&&['settlement.discount_correction_preview','settlement.discount_correction','settlement.discount_correction_status'].every(k=>lanRealtimeKinds.has(k))));}
function correctionTerminalSupported(){return correctionTerminalReady&&correctionSupported()&&(publicCommandReady||(lanState==='ready'&&lanSupportsRealtime('settlement.discount_correction_abandon')));}
function canCorrectDiscount(sessionId){return correctionSupported()&&!pendingCorrectionForSession(sessionId)&&!ledgerCorrupt;}
const previewKind='settlement.account_preview_print';
const reprintKind='settlement.receipt_reprint',isCustomerPrint=kind=>kind===previewKind||kind===reprintKind;
function pendingReprint(settlementId){return readLedger().find(row=>row.kind===reprintKind&&(Number(row.settlement_id||0)===Number(settlementId)||!Number(row.settlement_id||0)))||null;}
function pendingPreviewForSession(sessionId){const id=Number(sessionId||0);return readLedger().find(row=>row.kind===previewKind&&(Number(row.session_id||0)===id||!Number(row.session_id||0)))||null;}
function canEditPendingGuest(){return pendingGuestEditContractReady&&!modelMetaFor('operations').stale&&!ledgerCorrupt&&(publicCommandReady||(lanState==='ready'&&lanRealtimeKinds!==null&&lanRealtimeKinds.has('hall.pending_order_edit')));}
function canPrintOpenAccount(){return previewPrintContractReady&&!modelMetaFor('operations').stale&&!ledgerCorrupt&&(publicCommandReady||(lanState==='ready'&&lanRealtimeKinds!==null&&lanRealtimeKinds.has(previewKind)));}
function pendingSettlementForSession(sessionId){const id=Number(sessionId||0);return readLedger().find(row=>row.kind==='settlement.commit'&&(Number(row.session_id||0)===id||!Number(row.session_id||0)))||null;}
const activeCommands=new Set();
// Do not mistake an unreadable/corrupt durable command ledger for an empty one.
// A malformed or still-live entry fences reload until the operator can reconcile.
function hasUnresolvedMutations(){
 if(activeCommands.size>0)return true;
 try{
  const raw=storageGet(ledgerKey);
  if(raw===null)return false;
  const rows=JSON.parse(raw);
  return !Array.isArray(rows)||rows.some(x=>!x||typeof x!=='object'||!Number.isFinite(Number(x.keep_until))||['table_draft.finalize_atomic','settlement.commit','settlement.account_preview_print','settlement.receipt_reprint'].includes(x.kind)||Number(x.keep_until)>Date.now());
 }catch{return true}
}
function rememberCommand(kind,payload,clockEpoch=null){const found=pendingCommand(kind,payload);if(ledgerCorrupt){const e=requestError('command_identity_storage_unavailable','سوابق پیگیری این دستگاه قابل اعتماد نیست؛ ثبت تازه متوقف است.');e.blocked_before_send=true;throw e}if(found.row)return {record:found.row,reused:true};if(found.rows.length>=LEDGER_MAX){const e=requestError('command_recovery_ledger_full','چند درخواست قبلی هنوز تعیین تکلیف نشده‌اند؛ برای جلوگیری از ثبت تکراری، عملیات تازه موقتاً متوقف شد.');e.blocked_before_send=true;throw e}const correctionId=kind==='settlement.discount_correction'?String(payload?.request_id||''):'';if(kind==='settlement.discount_correction'&&(!/^[A-Za-z0-9._:-]{8,96}$/.test(correctionId)||found.rows.some(r=>String(r.request_id)===correctionId)))throw requestError('correction_request_conflict');const row={request_id:correctionId||uid(kind.replace(/[^a-z0-9]+/ig,'-')),kind,session_id:Number(payload?.session_id||payload?.expected_session_id||0),table_id:kind==='table_draft.finalize_atomic'?Number(payload?.table_id||0):0,fingerprint:found.fingerprint,created_at:clockEpoch===null?now():new Date(clockEpoch).toISOString(),expires_at:clockEpoch===null?later(180):new Date(clockEpoch+180000).toISOString(),keep_until:['settlement.commit','settlement.discount_correction','table_draft.finalize_atomic','settlement.account_preview_print','settlement.receipt_reprint'].includes(kind)?Number.MAX_SAFE_INTEGER:Date.now()+LEDGER_TTL_MS};if(kind==='hall.order_reprint')Object.assign(row,{prep_resource:preparationReprintResource(payload),prep_payload:JSON.parse(JSON.stringify(payload)),keep_until:Number.MAX_SAFE_INTEGER});if(kind===reprintKind)row.settlement_id=Number(payload?.settlement_id||0);if(kind==='settlement.commit')row.settlement_destination=String(payload?.destination||'');if(kind==='table_draft.finalize_atomic')Object.assign(row,{route_history_v:1,lan_attempted:false,public_attempted:false});if(kind.startsWith('deferred:'))Object.assign(row,{payload:JSON.parse(JSON.stringify(payload)),deferred_kind:kind.slice(9),resource:deferredResource(kind.slice(9),payload),keep_until:Number.MAX_SAFE_INTEGER});found.rows.push(row);if(!writeLedger(found.rows)){const e=requestError('command_identity_storage_unavailable','شناسه پایدار این عملیات روی دستگاه قابل ذخیره نیست؛ برای جلوگیری از ارسال تکراری عملیات انجام نشد.');e.blocked_before_send=true;throw e}return {record:row,reused:false}}
function forgetCommand(requestId){writeLedger(readLedger().filter(x=>String(x.request_id)!==String(requestId)))}
function notifyCommandSettled(row,result=null,error=null){const detail={request_id:String(row.request_id),kind:row.kind,session_id:Number(row.session_id||0),table_id:Number(row.table_id||0),result,error_code:error?.code||'',error_message:error?.message||'',handled:false};document.dispatchEvent(new CustomEvent('sokna:staff-command-settled',{detail}));if(row.kind==='settlement.commit'&&!detail.handled){window.SoknaUI?.toast?.(result?'نتیجهٔ پرداخت قبلی دریافت شد؛ تسویه ثبت شده است.':detail.error_message||'نتیجهٔ پرداخت قبلی دریافت شد؛ تسویه ثبت نشد.',{tone:result?'success':'warning'});}if(isCustomerPrint(row.kind)&&!detail.handled){const blocked=result?.status==='blocked';window.SoknaUI?.toast?.(result?(blocked?'درخواست چاپ قبلی ثبت شده ولی مقصد آماده نیست.':'نتیجه درخواست چاپ قبلی دریافت شد؛ کار چاپ ثبت شده است.'):detail.error_message||'نتیجه درخواست چاپ قبلی: ثبت نشد.',{tone:result&&!blocked?'success':'warning'});}}

const reconciliations=new Map();
async function reconcileCommand(row){
 if(!row)return {state:'none'};const id=String(row.request_id);if(activeCommands.has(id))return {state:'pending',request_id:id};if(reconciliations.has(id))return reconciliations.get(id);
 const task=(async()=>{try{const result=await readCommandResult(id,'',Date.now()+Math.min(RESULT_TIMEOUT_MS,4000),String(row.route||'public'),row.kind);if(result){notifyCommandSettled(row,result,null);if(!['settlement.discount_preview','settlement.discount_correction_preview','settlement.discount_correction_status'].includes(row.kind))refreshProjectedSurface();return {state:'committed',result}}return {state:'pending',request_id:id}}catch(e){
 if(readLedger().some(r=>String(r.request_id)===id))return {state:'pending',request_id:id};
 notifyCommandSettled(row,null,e);return {state:'rejected',request_id:id,error_code:String(e?.code||'request_failed')};
 }} )().finally(()=>reconciliations.delete(id));reconciliations.set(id,task);return task;
}
async function reconcileFinalization(tableId){return reconcileCommand(pendingFinalizationForTable(tableId));}
// Result recovery only issues GETs. Unknown settlement must never become a second payment POST.
let recoveryRunning=false;const recoverySchedule=new Map();
async function recoverPendingCommands(){
 if(recoveryRunning||document.hidden)return;recoveryRunning=true;
 try{const rows=readLedger().filter(r=>['table_draft.finalize_atomic','settlement.commit','settlement.discount_correction','settlement.discount_correction_abandon','settlement.account_preview_print','settlement.receipt_reprint','hall.order_reprint'].includes(r.kind)&&!activeCommands.has(String(r.request_id)));
 const live=new Set(rows.map(r=>String(r.request_id)));for(const id of recoverySchedule.keys())if(!live.has(id))recoverySchedule.delete(id);
 const due=rows.filter(r=>(recoverySchedule.get(String(r.request_id))?.next||0)<=Date.now()).sort((a,b)=>(recoverySchedule.get(String(a.request_id))?.last||0)-(recoverySchedule.get(String(b.request_id))?.last||0));
 const row=due[0];if(!row)return;const id=String(row.request_id),previous=recoverySchedule.get(id)||{failures:0};
 const result=await reconcileCommand(row);if(result.state==='pending'){const failures=Math.min(5,previous.failures+1);recoverySchedule.set(id,{failures,last:Date.now(),next:Date.now()+Math.min(30000,2000*(2**(failures-1)))});}else recoverySchedule.delete(id);
 }finally{recoveryRunning=false;}
}
setInterval(()=>{void recoverPendingCommands()},5000);document.addEventListener('visibilitychange',()=>{if(!document.hidden)void recoverPendingCommands()});window.addEventListener('online',()=>{void recoverPendingCommands()});queueMicrotask(()=>{void recoverPendingCommands()});
function markCommandRoute(requestId,route,kind=''){const rows=readLedger(),row=rows.find(x=>String(x.request_id)===String(requestId));if(!row){if(kind==='table_draft.finalize_atomic'||isHouseMutation(kind)){const e=requestError('command_identity_storage_unavailable');e.blocked_before_send=true;throw e;}return String(route||'');}row.route=String(route||'');if(row.kind==='table_draft.finalize_atomic'||isHouseMutation(row.kind)){if(route==='lan')row.lan_attempted=true;if(route==='public')row.public_attempted=true;row.keep_until=Number.MAX_SAFE_INTEGER;try{const value=JSON.stringify(rows);localStorage.setItem(ledgerKey,value);if(localStorage.getItem(ledgerKey)!==value)throw new Error('ledger_readback');sessionStorage.removeItem(ledgerKey);sessionStorage.removeItem(storageFallbackMarker(ledgerKey));}catch{const e=requestError('command_identity_storage_unavailable');e.blocked_before_send=true;throw e;}const saved=readLedger().find(x=>String(x.request_id)===String(requestId));if(!saved||saved.route!==route||saved[route+'_attempted']!==true){const e=requestError('command_identity_storage_unavailable');e.blocked_before_send=true;throw e;}}else writeLedger(rows);return row.route;}
function traceResult(r,requestId,initialTrace=''){const traceId=String(r?.trace_id||initialTrace||'');if(traceId)document.dispatchEvent(new CustomEvent('sokna:trace',{detail:{trace_id:traceId,request_id:requestId,state:String(r?.state||''),trace:r?.trace||null}}));return traceId}
const committedTables=new Map();
function rememberCommittedTables(result){
 const patch=result?.committed_table_states,seq=Number(patch?.sequence||0);
 if(patch?.format!=='sokna-committed-table-states-v1'||!Number.isSafeInteger(seq)||seq<1||!Array.isArray(patch.rows)||patch.rows.length>8)return;
 for(const row of patch.rows){const id=Number(row?.id||0);if(!Number.isSafeInteger(id)||id<1)continue;const old=committedTables.get(id);if(!old||seq>old.sequence)committedTables.set(id,{sequence:seq,row:{...row},until:Date.now()+120000});}
}
function committedHall(h,j){
 const cursor=Number(j?.freshness?.public_cursor_sequence||0),rows=new Map((h.tables||[]).map(row=>[Number(row.id),row]));let pending=false;
 for(const [id,patch] of committedTables){if(cursor>=patch.sequence){committedTables.delete(id);continue;}if(rows.has(id)){rows.set(id,{...rows.get(id),...patch.row});pending=true;}}
 if(!pending)return h;
 const tables=[...rows.values()];return {...h,tables,metrics:{...(h.metrics||{}),open_tables:tables.filter(t=>t.occupancy_kind!=='free').length,draft_tables:tables.filter(t=>t.has_draft).length},committed_display_pending:true};
}
function committedResult(r,requestId,initialTrace='',kind=''){if(!['settlement.discount_preview','settlement.discount_correction_preview','settlement.discount_correction_status'].includes(kind)){rememberCommittedTables(r?.result);refreshProjectedSurface();}const traceId=traceResult(r,requestId,initialTrace),pending=String(r?.visibility?.state||'not_required')==='pending';if(pending){window.SoknaUI?.toast?.('عملیات در کافه ثبت شد؛ نمایش عمومی در پس‌زمینه تازه می‌شود.',{tone:'warning',title:'همگام‌سازی'});document.dispatchEvent(new CustomEvent('sokna:public-visibility-pending',{detail:{request_id:requestId,visibility:r.visibility||null}}));trackVisibility(requestId,traceId)}return {...(r?.result||{success:true}),_visibility:r?.visibility||{state:'not_required',visible:true},_visibility_pending:pending,_trace_id:traceId,_trace:r?.trace||null};}
async function trackVisibility(requestId,initialTrace=''){const until=Date.now()+60000;while(Date.now()<until){await sleep(VISIBILITY_POLL_MS);try{const remaining=until-Date.now();if(remaining<=0)return;const r=await json(u('/api/staff/realtime/result')+'?request_id='+encodeURIComponent(requestId),{timeoutMs:Math.min(RESULT_TIMEOUT_MS,remaining)});traceResult(r,requestId,initialTrace);if(String(r?.visibility?.state||'not_required')!=='pending'){document.dispatchEvent(new CustomEvent('sokna:public-visibility-settled',{detail:{request_id:requestId,visibility:r.visibility||null}}));refreshProjectedSurface();return}}catch(e){if(['forbidden','unauthorized','not_found'].includes(String(e?.code||'')))return}}}
// Finalize has one Local-owned atomic receipt across both transports. A Public
// queue expiry is not evidence that a possibly attempted LAN command failed.
// Legacy ledger rows have no reliable route history; treat them as ambiguous.
function finalizationPublicOnly(row){return row?.route_history_v===1&&row.lan_attempted===false&&row.public_attempted===true;}
function finalizationCommitted(r){return r?.state==='committed'&&r?.result?.atomic===true&&r.result.success===true&&Number.isSafeInteger(Number(r.result.order_id))&&Number(r.result.order_id)>0;}
function finalizationLocalRejected(r){const t=r?.result?._transport_trace;return r?.state==='rejected'&&r?.result?.success===false&&String(r.error_code||'')!==''&&String(r.error_code)!=='request_id_conflict'&&t?.local_state==='rejected'&&typeof t.trace_id==='string'&&t.trace_id.startsWith('skt1-')&&(!r.trace_id||r.trace_id===t.trace_id);}
function finalizationView(row){return {...row.confirmed_result,_finalization_request_id:String(row.request_id),_finalization_fingerprint:String(row.fingerprint),_finalization_table_id:Number(row.table_id||0)};}
function recordFinalizationCommit(requestId,r){
 const rows=readLedger(),row=rows.find(x=>x.kind==='table_draft.finalize_atomic'&&String(x.request_id)===requestId);
 if(!row||!finalizationCommitted(r))return null;
 const result=r.result;row.confirmed_result={success:true,atomic:true,order_id:Number(result.order_id),order_number:Number(result.order_number||0),session_id:Number(result.session_id||0),draft_id:Number(result.draft_id||0),draft_version:Number(result.draft_version||0)};
 row.keep_until=Number.MAX_SAFE_INTEGER;
 if(!writeLedger(rows))return null;
 const saved=readLedger().find(x=>String(x.request_id)===requestId);
 if(!saved||!finalizationCommitted({state:'committed',result:saved.confirmed_result})||saved.confirmed_result.order_id!==row.confirmed_result.order_id)return null;
 return {...result,...finalizationView(saved)};
}
function finalizationFingerprint(payload){const p={...payload};delete p.action;return commandFingerprint('table_draft.finalize_atomic',p);}
function acknowledgeFinalization(requestId,fingerprint){
 const row=readLedger().find(x=>x.kind==='table_draft.finalize_atomic'&&String(x.request_id)===String(requestId));
 if(!row||String(row.fingerprint)!==String(fingerprint)||!finalizationCommitted({state:'committed',result:row.confirmed_result}))return false;
 forgetCommand(requestId);return !ledgerCorrupt&&!readLedger().some(x=>String(x.request_id)===String(requestId));
}
function finalizationReject(r,requestId){forgetCommand(requestId);const code=String(r.error_code||'request_failed'),e=requestError(code,String(r.result?.message||humanError(code)));e.details=r.result?.details||{};e.terminal_result=true;throw e;}
async function readFinalizationResult(requestId,initialTrace,deadlineAt){
 while(Date.now()<deadlineAt){
  const row=readLedger().find(x=>x.kind==='table_draft.finalize_atomic'&&String(x.request_id)===requestId);
  if(!row)return null;
  if(finalizationCommitted({state:'committed',result:row.confirmed_result}))return finalizationView(row);
  // Probe the original LAN owner even after the recorded route changed to Public.
  if(lanConfigured()&&(lanState==='ready'||Date.now()>=lanDisabledUntil)){
   try{
    const ready=lanState==='ready'||await probeLan(false);
    if(ready&&Date.now()<deadlineAt){
     const r=await lanJson('realtime_result',{params:{request_id:requestId},timeoutMs:Math.min(900,deadlineAt-Date.now())});
     if(String(r.request_id||'')===requestId){
      if(finalizationCommitted(r)){const result=recordFinalizationCommit(requestId,r);if(result){refreshProjectedSurface();return {...result,_transport:'lan',_trace_id:initialTrace};}return null;}
      if(finalizationLocalRejected(r))finalizationReject(r,requestId);
     }
    }
   }catch(e){if(e?.terminal_result)throw e;if(Number(e?.http_status)===401)suspendLan('unauthorized',60000);}
  }
  if(!OFFLINE_LAN_BOOTSTRAP&&Date.now()<deadlineAt){
   try{
    const r=await json(u('/api/staff/realtime/result')+'?request_id='+encodeURIComponent(requestId),{timeoutMs:Math.min(RESULT_TIMEOUT_MS,deadlineAt-Date.now())});
    traceResult(r,requestId,initialTrace);
    if(finalizationCommitted(r)){const result=recordFinalizationCommit(requestId,r);if(result)return {...committedResult(r,requestId,initialTrace,'table_draft.finalize_atomic'),...result};return null;}
    if(finalizationLocalRejected(r)||(finalizationPublicOnly(row)&&r.state==='expired'&&r.error_code==='command_expired_before_claim'))finalizationReject(r,requestId);
   }catch(e){if(e?.terminal_result)throw e;}
  }
  const remaining=deadlineAt-Date.now();if(remaining>0)await sleep(Math.min(POLL_INTERVAL_MS,remaining));
 }
 return null;
}
function requireSettlementReceipt(r,requestId,kind,directReply=false){
 if(kind===reprintKind){
  const row=readLedger().find(x=>x.kind===kind&&String(x.request_id)===String(requestId)),item=r?.result?.local??r?.result;
  if(!row||(r?.request_id!==undefined&&String(r.request_id)!==String(requestId))||!item||!Number.isSafeInteger(item.job_id)||item.job_id<1||!Number.isSafeInteger(item.settlement_id)||item.settlement_id<1||(Number(row.settlement_id||0)>0&&item.settlement_id!==Number(row.settlement_id))||item.request_id!==requestId||typeof item.status!=='string'||!item.status){const e=requestError('request_pending','رسید قطعی چاپ مجدد معتبر نیست؛ دوباره ارسال نکنید.');e.unknown_outcome=true;e.request_id=requestId;e.terminal_result=true;throw e;}return;
 }
 if(kind===previewKind){
  const row=readLedger().find(x=>x.kind===kind&&String(x.request_id)===String(requestId)),item=r?.result?.local??r?.result;
  if(!row||(!directReply&&String(r?.request_id||'')!==String(requestId))||!item||!Number.isSafeInteger(item.job_id)||item.job_id<1||item.document_role!=='account_preview'||Number(item.session_id)!==Number(row.session_id)||typeof item.status!=='string'||!item.status){const e=requestError('request_pending','رسید قطعی چاپ معتبر نیست؛ درخواست تازه ارسال نشد.');e.unknown_outcome=true;e.request_id=requestId;e.terminal_result=true;throw e;}return;
 }
 if(kind!=='settlement.commit')return;
 const row=readLedger().find(x=>x.kind===kind&&String(x.request_id)===String(requestId)),outer=r?.result,item=outer?.local??outer;
 const ok=row&&(String(r?.request_id||'')===String(requestId)||(directReply&&r?.request_id===undefined))&&item&&typeof item==='object'&&!Array.isArray(item)&&Number.isSafeInteger(item.settlement_id)&&item.settlement_id>0&&Number.isSafeInteger(item.session_id)&&item.session_id>0&&item.session_id===Number(row.session_id)&&typeof item.invoice_number==='string'&&item.invoice_number.trim()!==''&&typeof item.closes_session==='boolean'&&['direct','subscriber','accommodation'].includes(item.destination)&&(!row.settlement_destination||row.settlement_destination===item.destination);
 if(!ok){const e=requestError('request_pending','رسید قطعی تسویه معتبر نیست؛ پرداخت تازه ارسال نکنید. شناسه: '+requestId);e.unknown_outcome=true;e.request_id=requestId;e.terminal_result=true;throw e;}
}
async function readCommandResult(requestId,initialTrace='',deadlineAt=Date.now()+WORKFLOW_DEADLINE_MS,routeHint='',kind=''){if(kind==='table_draft.finalize_atomic')return readFinalizationResult(requestId,initialTrace,deadlineAt);while(Date.now()<deadlineAt){const remaining=deadlineAt-Date.now();if(remaining<=0)break;
 if((lanState==='ready'||(isHouseMutation(kind)&&routeHint==='lan'&&lanConfigured()))&&routeHint!=='public'){try{const lr=await lanJson('realtime_result',{params:{request_id:requestId},timeoutMs:Math.min(900,remaining)});const state=String(lr.state||'');if(isHouseMutation(kind))houseTrace('receipt',kind,'lan',requestId,{state});if(['committed','rejected','needs_review','unknown_review','expired','cancelled'].includes(state)){if(state==='committed'){requireSettlementReceipt(lr,requestId,kind);forgetCommand(requestId);if(!['settlement.discount_preview','settlement.discount_correction_preview','settlement.discount_correction_status'].includes(kind))refreshProjectedSurface();return {...(lr.result||{success:true}),_transport:'lan',_trace_id:initialTrace}}if(state==='unknown_review'||state==='needs_review'){const e=requestError('request_pending','نتیجه عملیات نامطمئن است و نیاز به بررسی مسئول دارد؛ دوباره ارسال نکنید.');e.unknown_outcome=true;e.request_id=requestId;e.terminal_result=true;throw e;}if(state==='rejected'||state==='expired'||state==='cancelled'){forgetCommand(requestId);const e=requestError(String(lr.error_code||'request_failed'),String(lr.result?.message||humanError(lr.error_code)));e.details=lr.result?.details||{};e.terminal_result=true;throw e}}}catch(e){if(e?.terminal_result===true)throw e;if(!['not_found','request_timeout','request_failed','lan_failed','lan_invalid_response'].includes(String(e?.code||''))){if(Number(e?.http_status)===401)suspendLan('unauthorized',60000)}}}
 if(!OFFLINE_LAN_BOOTSTRAP&&!((isCustomerPrint(kind)||isHouseMutation(kind))&&routeHint==='lan')){try{const r=await json(u('/api/staff/realtime/result')+'?request_id='+encodeURIComponent(requestId),{timeoutMs:Math.min(RESULT_TIMEOUT_MS,remaining)});traceResult(r,requestId,initialTrace);const state=String(r.state||'');if(r.terminal||['committed','rejected','needs_review','unknown_review','expired','cancelled'].includes(state)){if(state==='committed'){requireSettlementReceipt(r,requestId,kind);forgetCommand(requestId);return committedResult(r,requestId,initialTrace,kind)}if(state==='unknown_review'||state==='needs_review'||!['rejected','expired','cancelled'].includes(state)){const e=requestError('request_pending','نتیجه درخواست نیاز به بررسی دارد؛ ثبت مجدد همان سفارش ممنوع است.');e.unknown_outcome=true;e.request_id=requestId;throw e;}forgetCommand(requestId);const code=String(r.error_code||'request_failed'),e=requestError(code,String(r.result?.message||humanError(code)));e.details=r.result?.details||{};throw e}}catch(e){if(String(e?.code||'')!=='not_found'&&String(e?.code||'')!=='request_timeout'&&String(e?.code||'')!=='request_failed')throw e}}const after=deadlineAt-Date.now();if(after<=0)break;await sleep(Math.min(POLL_INTERVAL_MS,after))}return null}
// A 200 response is not evidence of a usable read model. Missing required
// projections must retain the previously painted Hall/Staff data, not become zeros.
function requireReadModelShape(key,j){
 const p=j?.payload,record=p&&typeof p==='object'&&!Array.isArray(p);
 const arrayField=k=>Array.isArray(p?.[k]);
 // Local serializes no active drafts as [] and a table-ID-keyed map as a JSON object.
 const draftField=p?.drafts,validDraftMap=Array.isArray(draftField)||(draftField!==null&&typeof draftField==='object');
 const shape=record&&(
  key==='operations'?p.hall&&typeof p.hall==='object'&&!Array.isArray(p.hall)&&Array.isArray(p.hall.tables)&&typeof p.hall.final_amount_rial==='boolean'&&arrayField('orders')&&arrayField('waiter_calls'):
  key==='table_draft_context'?arrayField('tables')&&validDraftMap&&arrayField('catalog'):
  key==='preparation'?arrayField('orders'):
  key==='inventory'?arrayField('items'):
  key==='subscribers'?arrayField('rows'):
  key==='deferred_context'?arrayField('subscribers')&&arrayField('supply_groups'):
  key==='notifications'?arrayField('items'):
  key==='reports'?p.dashboard&&typeof p.dashboard==='object'&&p.archive&&typeof p.archive==='object':true
 );
 if(!shape)throw requestError('incomplete_read_model','اطلاعات همگام‌شده این بخش کامل نیست؛ آخرین اطلاعات معتبر حفظ می‌شود.');
 return j;
}
async function publicModelRaw(key,signal=null){return requireReadModelShape(key,await json(u('/api/staff/read')+'?model='+encodeURIComponent(key),{timeoutMs:9000,signal}));}
function acceptPublicModel(key,j){const meta={stale:!!j.stale,last_sync_at:String(j.last_sync_at||''),transport:'public'};readModelMeta.set(key,meta);if(key==='operations'||key==='table_draft_context'){stale=meta.stale;lastSync=meta.last_sync_at;}setPublicCommandReady(commandReadyFromConnectivity(j.connectivity),'public_model');document.dispatchEvent(new CustomEvent('sokna:staff-read-meta',{detail:{model:key,...meta,connectivity:j.connectivity||null,mutation_ready:liveMutationReady()}}));return j;}
async function publicModel(key,signal=null){return acceptPublicModel(key,await publicModelRaw(key,signal));}
async function lanModelRaw(key){return requireReadModelShape(key,await lanJson('read',{params:{model:key},timeoutMs:1200}));}
function acceptLanModel(key,j){const meta={stale:false,last_sync_at:String(j.last_sync_at||j.generated_at||now()),transport:'lan'};readModelMeta.set(key,meta);if(key==='operations'||key==='table_draft_context'){stale=false;lastSync=meta.last_sync_at;}document.dispatchEvent(new CustomEvent('sokna:staff-read-meta',{detail:{model:key,...meta,connectivity:j.connectivity||{local_fresh:true,mode:'local_lan'},mutation_ready:true}}));return j;}
async function lanModel(key){return acceptLanModel(key,await lanModelRaw(key));}
async function raceModelRoute(key,{preferLanMs=0}={}){
 const startedAt=Date.now(),publicAbort=new AbortController();
 const publicAttempt=publicModelRaw(key,publicAbort.signal).then(value=>({route:'public',ok:true,value}),error=>({route:'public',ok:false,error}));
 const lanAttempt=(async()=>{if(lanState!=='ready'){const ok=await probeLan(false);if(!ok)throw requestError('lan_unreachable')}return lanModelRaw(key)})().then(value=>({route:'lan',ok:true,value}),error=>{if(lanState==='ready')suspendLan(Number(error?.http_status)===401?'unauthorized':String(error?.code||'read_failed'),Number(error?.http_status)===401?60000:15000);return {route:'lan',ok:false,error}});
 const accept=result=>result.route==='lan'?{route:'lan',value:acceptLanModel(key,result.value)}:{route:'public',value:acceptPublicModel(key,result.value)};
 const first=await Promise.race([publicAttempt,lanAttempt]);
 if(first.ok&&first.route==='lan'){publicAbort.abort('lan_won');return accept(first)}
 if(first.ok&&first.route==='public'){
  const elapsed=Date.now()-startedAt,graceMs=first.value?.stale===true?Math.max(0,900-elapsed):Math.max(0,Number(preferLanMs||0)-elapsed);
  if(graceMs>0){const grace=await Promise.race([lanAttempt,sleep(graceMs).then(()=>null)]);if(grace?.ok){publicAbort.abort(first.value?.stale===true?'lan_won_after_stale_public':'lan_won_with_ready_preference');return accept(grace)}}
  return accept(first);
 }
 const second=await (first.route==='public'?lanAttempt:publicAttempt);if(second.ok){if(second.route==='lan')publicAbort.abort('lan_won_after_public_failure');return accept(second)}throw (first.route==='public'?first.error:second.error);
}
async function model(key){
 if(OFFLINE_LAN_BOOTSTRAP){
  const unavailable=()=>requestError('local_unavailable','Local از این شبکه در دسترس نیست؛ در حالت بدون اینترنت fallback عمومی ممکن نیست.');
  // A failed LAN read after a successful health probe must never recursively
  // probe/read forever. Limit this path to one health revalidation and two GETs.
  if(Date.now()<lanDisabledUntil)throw unavailable();
  if(lanState==='ready'){
   try{return await lanModel(key)}
   catch(e){
    const unauthorized=Number(e?.http_status)===401;
    suspendLan(unauthorized?'unauthorized':String(e?.code||'read_failed'),unauthorized?60000:15000);
    if(unauthorized)throw unavailable();
   }
  }
  const ok=await probeLan(true);
  if(ok){
   try{return await lanModel(key)}
   catch(e){const unauthorized=Number(e?.http_status)===401;suspendLan(unauthorized?'unauthorized':String(e?.code||'read_failed'),unauthorized?60000:15000);}
  }
  throw unavailable();
 }
 if(lanConfigured()&&(lanState==='unknown'||lanState==='ready')&&Date.now()>=lanDisabledUntil){const raced=await raceModelRoute(key,{preferLanMs:lanState==='ready'?LAN_READY_READ_PREFERENCE_MS:0});return raced.value}
 kickLanProbe(false);return publicModel(key);
}
// The page's canonical display clock can lag after sleep or cached bootstrap.
// Fetch an authenticated fresh instant before minting a NEW finalize envelope.
// Never restamp a persisted request: both routes hash the original timestamps.
async function freshFinalizationClock(kind="table_draft.finalize_atomic"){
 const parse=v=>typeof v==='string'&&/(?:Z|[+-]\d{2}:?\d{2})$/i.test(v)?Date.parse(v):NaN;
 if(!OFFLINE_LAN_BOOTSTRAP){
  const nonce=uid('clock');
  try{const j=await json(u('/api/staff/realtime/clock')+'?nonce='+encodeURIComponent(nonce),{timeoutMs:2500});const t=parse(j.server_time);if(j.nonce===nonce&&j.projection_id===actorScope&&Number.isFinite(t))return t;}catch{}
 }
 if(lanConfigured()){
  try{const j=await lanJson('health',{timeoutMs:1200});const t=parse(j.server_time);if(j.mode==='local_lan'&&j.projection_id===actorScope&&Number.isFinite(t))return t;}catch{}
 }
 const e=requestError('command_clock_unavailable',kind==='hall.order_reprint'?'زمان معتبر سامانه دریافت نشد؛ درخواست چاپ ارسال نشده است. ارتباط را بررسی و دوباره اقدام کنید.':'زمان معتبر سامانه دریافت نشد؛ سفارش ارسال نشده است. ارتباط را بررسی و دوباره اقدام کنید.');e.blocked_before_send=true;throw e;
}
async function realtime(kind,payload={}){
 if(isCustomerPrint(kind)){
  const pending=kind===previewKind?pendingPreviewForSession(payload.session_id):pendingReprint(payload.settlement_id);
  if(pending){const recovered=await reconcileCommand(pending);if(recovered.state==='committed')return recovered.result;if(recovered.state==='rejected')throw requestError(recovered.error_code||'request_failed');const e=requestError('request_pending','نتیجه چاپ قبلی هنوز قطعی نیست؛ چاپ دوباره ارسال نشد. شناسه: '+pending.request_id);e.request_id=pending.request_id;e.unknown_outcome=true;e.blocked_before_send=true;throw e;}
  if(kind===previewKind&&!canPrintOpenAccount())throw requestError('local_unavailable','مسیر چاپ صورتحساب اولیه در نسخه فعلی آماده نیست.');
 }
 if(kind==='settlement.discount_correction'){const pending=pendingCorrectionForSession(payload.session_id);if(pending){const e=requestError('request_pending','نتیجه اصلاحیه قبلی هنوز قطعی نیست؛ درخواست تازه ارسال نشد. شناسه: '+pending.request_id);e.request_id=pending.request_id;e.unknown_outcome=true;e.blocked_before_send=true;throw e;}if(!canCorrectDiscount(payload.session_id))throw requestError('local_unavailable','مسیر اصلاح تخفیف مانده تأیید نشده است.');}
 if(kind==='settlement.commit'){
  const pending=pendingSettlementForSession(payload.session_id||payload.expected_session_id);
  if(pending){const recovered=await reconcileCommand(pending);if(recovered.state==='committed')return recovered.result;if(recovered.state==='rejected')throw requestError(recovered.error_code||'request_failed');
   const e=requestError('request_pending','نتیجه تسویه قبلی در حال بررسی است؛ پرداخت تازه ارسال نشده است.');e.request_id=pending.request_id;e.unknown_outcome=true;e.blocked_before_send=true;throw e;}
 }

 // Never issue another finalization for a table while a prior one is unresolved,
 // even if the operator edited the cart in the meantime.
 if(kind==='table_draft.finalize_atomic'&&pendingFinalizationForTable(payload?.table_id)){const pending=pendingFinalizationForTable(payload?.table_id);await reconcileFinalization(payload.table_id);const e=requestError('request_pending','سفارش قبلی این میز هنوز تعیین تکلیف نشده است. نتیجه همان درخواست را بررسی کنید؛ سفارش جدید ارسال نشده است.');e.request_id=pending.request_id;e.unknown_outcome=true;e.blocked_before_send=true;throw e;}
 // New preparation reprints also need a fresh authenticated clock.
 // Persisted requests keep their original identity and TTL during recovery.
 if(kind==='hall.order_reprint'){const pending=pendingPreparationReprint(payload);if(pending)payload=pending.prep_payload;}
 const freshReprint=kind==='hall.order_reprint'&&!pendingCommand(kind,payload).row;
 const clockEpoch=(kind==='table_draft.finalize_atomic'||freshReprint)?await freshFinalizationClock(kind):null;
 if(kind==='table_draft.finalize_atomic'&&pendingFinalizationForTable(payload?.table_id)){
  const e=requestError('request_pending');e.blocked_before_send=true;e.unknown_outcome=true;throw e;
 }
 // Do not persist a phantom command when no public or LAN write route can accept it.
 if(kind==='hall.order_reprint'){const pending=pendingPreparationReprint(payload);if(pending)payload=pending.prep_payload;}
 const remembered=rememberCommand(kind,payload,clockEpoch),record=remembered.record,requestId=String(record.request_id),deadlineAt=Date.now()+WORKFLOW_DEADLINE_MS,envelope={request_id:requestId,kind,created_at:record.created_at||now(),expires_at:record.expires_at||later(180),payload};
 if(kind==='hall.order_reprint'&&remembered.reused&&activeCommands.has(requestId)){const e=requestError('request_pending');e.request_id=requestId;e.unknown_outcome=true;e.blocked_before_send=true;throw e;}
 activeCommands.add(requestId);try{
 let routeHint=String(record.route||''),recovered=null,correctionLanAttempted=false,previewLanAttempted=false,houseLanAttempted=false;
 if(remembered.reused){recovered=await readCommandResult(requestId,'',Math.min(deadlineAt,Date.now()+900),routeHint,kind);if(recovered)return recovered;if(isHouseMutation(kind)&&routeHint){const e=requestError('request_pending');e.unknown_outcome=true;e.request_id=requestId;throw e;}}
 if(isHouseKind(kind)){if(lanConfigured()&&lanState!=='ready'&&Date.now()>=lanDisabledUntil)await probeLan(false);routeHint=lanState==='ready'&&lanRealtimeKinds!==null&&lanRealtimeKinds.has(kind)?'lan':'public';}

 if(!isHouseKind(kind)&&!OFFLINE_LAN_BOOTSTRAP&&lanConfigured()&&Date.now()>=lanDisabledUntil&&(lanState==='ready'||(stale&&lanState==='unknown'))){try{routeHint=(await raceModelRoute('operations',{preferLanMs:lanState==='ready'?LAN_READY_MUTATION_PREFERENCE_MS:0})).route}catch{}}
 kickLanProbe(false);if(routeHint!=='public'&&lanState==='ready'&&lanSupportsRealtime(kind)){markCommandRoute(requestId,'lan',kind);routeHint='lan';if(isHouseMutation(kind)){houseLanAttempted=true;houseTrace('send',kind,'lan',requestId,{prepare_ref:hashText128(String(payload.prepare_request_id||'')),transfer_ref:hashText128(String(payload.transfer_id||0))});}if(isCustomerPrint(kind))previewLanAttempted=true;if(['settlement.discount_correction','settlement.discount_correction_abandon'].includes(kind))correctionLanAttempted=true;try{const direct=await lanJson('realtime',{method:'POST',body:envelope,timeoutMs:Math.min(1600,Math.max(400,deadlineAt-Date.now()))}),state=String(direct.state||'');if(state==='committed'&&(kind!=='table_draft.finalize_atomic'||finalizationCommitted(direct))){requireSettlementReceipt(direct,requestId,kind,true);let result=direct.result||{success:true};if(kind==='table_draft.finalize_atomic'){result=recordFinalizationCommit(requestId,direct);if(!result){const e=requestError('request_pending');e.unknown_outcome=true;e.blocked_before_send=true;throw e;}}else forgetCommand(requestId);stale=false;if(!['settlement.discount_preview','settlement.discount_correction_preview','settlement.discount_correction_status'].includes(kind))refreshProjectedSurface();return {...result,_transport:'lan'};}if(state==='rejected'&&(kind!=='table_draft.finalize_atomic'||finalizationLocalRejected(direct))){forgetCommand(requestId);const e=requestError(String(direct.error_code||'request_failed'),String(direct.result?.message||humanError(direct.error_code)));e.details=direct.result?.details||{};e.definitive=true;throw e}}catch(e){const status=Number(e?.http_status||0),code=String(e?.code||'');if(e?.definitive){forgetCommand(requestId);throw e}if(e?.blocked_before_send||(e?.terminal_result&&e?.unknown_outcome))throw e;if(status===401)suspendLan('unauthorized',60000);else if(code==='unsupported_kind'&&status===422){if(lanRealtimeKinds)lanRealtimeKinds.delete(kind);if(kind==='settlement.discount_correction'){forgetCommand(requestId);throw e;}}else if(!e?.blocked_before_send&&!(isHouseMutation(kind)&&e?.unknown_outcome))suspendLan(code||'write_failed',3000);if(!isCustomerPrint(kind)&&!isHouseMutation(kind)&&kind!=='table_draft.finalize_atomic'&&code!=='unsupported_kind'&&!e?.unknown_outcome&&status>=400&&status<500&&status!==401){forgetCommand(requestId);throw e}}}
 if(houseLanAttempted){
  houseTrace('reconcile',kind,'lan',requestId);
  const existing=await readCommandResult(requestId,'',deadlineAt,'lan',kind);
  if(existing)return existing;
  const e=requestError('request_pending','نتیجه انتقال در شبکه داخلی نامعلوم است؛ تنها وضعیت همان شناسه بررسی شود.');
  e.request_id=requestId;e.unknown_outcome=true;throw e;
 }
 if(isCustomerPrint(kind)&&previewLanAttempted){const existing=await readCommandResult(requestId,'',Math.min(deadlineAt,Date.now()+2200),'lan',kind);if(existing)return existing;const e=requestError('request_pending','نتیجه چاپ در شبکه داخلی نامعلوم است؛ درخواست جدید ارسال نشد.');e.request_id=requestId;e.unknown_outcome=true;throw e;}
 if(['settlement.discount_correction','settlement.discount_correction_abandon'].includes(kind)&&correctionLanAttempted){const existing=await readCommandResult(requestId,'',Math.min(deadlineAt,Date.now()+2200),'lan',kind);if(existing)return existing;const e=requestError('request_pending','نتیجه اصلاحیه در شبکه داخلی نامعلوم است؛ درخواست جدید ارسال نشد.');e.request_id=requestId;e.unknown_outcome=true;throw e;}
 if(['settlement.discount_correction','settlement.discount_correction_abandon'].includes(kind)&&!correctionLanAttempted&&(OFFLINE_LAN_BOOTSTRAP||!publicCommandReady)){forgetCommand(requestId);throw requestError('local_unavailable');}
 if(OFFLINE_LAN_BOOTSTRAP){const recoveredLan=await readCommandResult(requestId,'',Math.min(deadlineAt,Date.now()+2200),'lan',kind);if(recoveredLan)return recoveredLan;const e=requestError('request_pending','نتیجه عملیات LAN هنوز قطعی نشده است؛ همان درخواست با همان شناسه دوباره بررسی می‌شود.');e.request_id=requestId;e.unknown_outcome=true;throw e;}
 if(!publicCommandReady){if(!remembered.reused&&routeHint!=='lan')forgetCommand(requestId);throw requestError('local_unavailable');}
 markCommandRoute(requestId,'public',kind);routeHint='public';if(isHouseMutation(kind))houseTrace('send',kind,'public',requestId,{prepare_ref:hashText128(String(payload.prepare_request_id||'')),transfer_ref:hashText128(String(payload.transfer_id||0))});let initialTrace='';try{const remaining=deadlineAt-Date.now();if(remaining<=0)throw requestError('request_timeout');const accepted=await json(u('/api/staff/realtime'),{method:'POST',timeoutMs:Math.min(REQUEST_TIMEOUT_MS,remaining),body:JSON.stringify(envelope)});initialTrace=String(accepted.trace_id||'')}
 catch(e){if(!e?.unknown_outcome&&!['request_timeout','request_failed'].includes(String(e?.code||''))){if(kind!=='table_draft.finalize_atomic'||(finalizationPublicOnly(readLedger().find(x=>String(x.request_id)===requestId))&&Number(e.http_status)>=400&&Number(e.http_status)<500&&e.code!=='request_id_conflict'))forgetCommand(requestId);throw e}}
 recovered=await readCommandResult(requestId,initialTrace,deadlineAt,routeHint,kind);if(recovered)return recovered;
 const e=requestError('request_pending');e.request_id=requestId;e.unknown_outcome=true;document.dispatchEvent(new CustomEvent('sokna:staff-command-unknown',{detail:{request_id:requestId,kind}}));throw e;
 }catch(e){if(readLedger().some(row=>String(row.request_id)===requestId)){e.unknown_outcome=true;e.request_id=requestId;}throw e;}finally{activeCommands.delete(requestId);}
}
function caps(){return {order:body?.dataset.canOrder==='1',cashier:body?.dataset.canCashier==='1',supervise:body?.dataset.canSupervise==='1'};}
async function operations(){const j=await model('operations');requireReadModelShape('operations',j);const p=j.payload,h=committedHall(p.hall,j);pendingGuestEditContractReady=j.stale!==true&&h.pending_guest_edit_contract===1;correctionContractReady=j.stale!==true&&p.finance_projection?.status==='ready'&&p.finance_projection?.remaining_discount_correction_contract===1;correctionTerminalReady=correctionContractReady&&p.finance_projection?.remaining_discount_correction_terminal_contract===1;previewPrintContractReady=j.stale!==true&&p.finance_projection?.status==='ready'&&p.finance_projection?.account_preview_print_contract===1;houseIdentityContract=p.finance_projection?.accommodation_itemized_contract===1;houseContractReady=j.stale!==true&&p.finance_projection?.status==='ready'&&houseIdentityContract&&h.accommodation_enabled===true;houseTrace('model','operations',modelMetaFor('operations').transport,'',{finance_state:String(p.finance_projection?.status||''),contract:houseIdentityContract,ready:houseContractReady,stale:j.stale===true});return {j,p,h};}
function validatedProjectedAccount(j,p,sessionId){
 const unavailable=()=>requestError('finance_projection_unavailable','اطلاعات مالی معتبر و تازه برای این حساب در دسترس نیست؛ تا همگام‌سازی و بررسی سامانه اصلی، تسویه آنلاین غیرفعال است.');
 if(!Number.isSafeInteger(sessionId)||sessionId<1||j.stale!==false||p.finance_projection?.status!=='ready')throw unavailable();
 if([...committedTables].some(([id,patch])=>Number(patch.row.session_id||0)===sessionId||(p.hall?.tables||[]).some(t=>Number(t.id)===id&&Number(t.session_id||0)===sessionId)))throw requestError('request_pending','وضعیت تازه ثبت شده است؛ جزئیات مالی در حال تازه‌شدن است.');
 const matches=(Array.isArray(p.settlement_accounts)?p.settlement_accounts:[]).filter(x=>Number(x?.session_id||0)===sessionId);
 if(matches.length!==1)throw unavailable();
 const a=matches[0],account=a.account;
 if(!account||typeof account!=='object'||Number(account.session?.id||0)!==sessionId||!Number.isSafeInteger(a.remaining_total)||a.remaining_total<0||!['remaining_subtotal','remaining_discount','remaining_tax','remaining_total','paid_total'].every(k=>Number.isSafeInteger(account[k])&&account[k]>=0)||account.remaining_total!==a.remaining_total||typeof a.signature!=='string'||!a.signature.trim()||account.signature!==a.signature||!Array.isArray(account.receipts))throw unavailable();
 return account;
}
async function financeAccount(sessionId){const {j,p}=await operations();return {account:validatedProjectedAccount(j,p,sessionId)};}
function financialCardRows(j,p,h,c){return (h.tables||[]).map(row=>{
 const t={...row};delete t.account_remaining_total;delete t.account_paid_total;delete t.account_itemized_partial;
 const sid=Number(t.session_id||0);if(!c.cashier||!Number.isSafeInteger(sid)||sid<1)return t;
 t.account_remaining_total=null;t.account_paid_total=null;t.account_itemized_partial=null;
 if(Number(t.pending_order_count||0)>0||committedTables.has(Number(t.id)))return t;
 try{const a=validatedProjectedAccount(j,p,sid);if(!Array.isArray(a.items)||a.items.some(x=>!Number.isSafeInteger(x?.paid_quantity)||x.paid_quantity<0||!Number.isSafeInteger(x?.remaining_quantity)||x.remaining_quantity<0))return t;t.account_remaining_total=a.remaining_total;t.account_paid_total=a.paid_total;t.account_itemized_partial=a.items.some(x=>Number(x.paid_quantity)>0)&&a.items.some(x=>Number(x.remaining_quantity)>0);}catch{/* stale, unavailable, mismatched, or pending */}
 return t;
});}
async function hallRequest(url,opt={}){const parsed=absolute(url),action=String(parsed.searchParams.get('action')||'');if(parsed.pathname.includes('finance')&&action==='account')return financeAccount(Number(parsed.searchParams.get('session_id')||0));if(parsed.pathname.includes('finance')&&action==='discount_correction_status')return correctionStatus(parsed);if(action==='snapshot'){const {j,p,h}=await operations(),c=caps();return {...h,tables:financialCardRows(j,p,h,c),success:true,permissions:{orders_floor:c.order,cashier_accounts:c.cashier,shift_supervision:c.supervise},waiter_calls:Array.isArray(h.waiter_calls)?h.waiter_calls:(p.waiter_calls||[]),remote_stale:!!j.stale,last_sync_at:j.last_sync_at||'',order_acceptance:h.order_acceptance??null,print_quick_preferences:h.print_quick_preferences??null,accommodation_enabled:houseContractReady,hall_settings_available:h.hall_settings_available===true,final_amount_rial:h.final_amount_rial===true,can_manage_connections:false};}if(action==='account'){const id=Number(parsed.searchParams.get('table_id')||0),{j,h}=await operations(),a=h.accounts?.[String(id)]||h.accounts?.[id];if(committedTables.has(id))throw requestError('request_pending','وضعیت میز ثبت شده است؛ جزئیات حساب در حال تازه‌شدن است.');if(!a)throw new Error('حساب این میز در اطلاعات همگام‌شده موجود نیست.');const c=caps();return {...a,remote_stale:!!j.stale,permissions:{orders_floor:c.order,cashier_accounts:c.cashier,shift_supervision:c.supervise}};}if(action==='search'||action==='settlement_search'){const j=await model('subscribers'),q=String(parsed.searchParams.get('q')||'').trim().toLocaleLowerCase('fa-IR').replace(/ي/g,'ی').replace(/ك/g,'ک');return {success:true,rows:(j.payload?.rows||[]).filter(r=>Number(r.active)===1&&String((r.name||'')+' '+(r.mobile||'')).toLocaleLowerCase('fa-IR').replace(/ي/g,'ی').replace(/ك/g,'ک').includes(q)).slice(0,20)}};throw new Error('این عملیات در دسترسی راه‌دور فعال نیست.');}
// Status-only reconciliation for a Hall move. Never issues a second command POST.
// The public transport envelope request ID is distinct from the business payload ID;
// find the former by the persisted command fingerprint, then GET the existing receipt.
async function hallMoveStatus(details={}){
 const payload={table_id:Number(details.table_id||0),target_table_id:Number(details.target_table_id||0),expected_session_id:Number(details.expected_session_id||0),expected_draft_id:Number(details.expected_draft_id||0),expected_draft_version:Number(details.expected_draft_version||0),request_id:String(details.request_id||'')};
 const row=pendingCommand('hall.table_move',payload).row;
 if(!row||row.kind!=='hall.table_move')return {success:true,state:'unconfirmed'};
 const r=await reconcileCommand(row);
 if(r.state==='committed')return {success:true,state:'committed',result:r.result};
 if(r.state==='rejected')return {success:true,state:'rejected',error_code:r.error_code||'request_failed'};
 return {success:true,state:'unconfirmed'};
}
async function hallMutate(payload={}){const action=String(payload.action||''),p={...payload};delete p.action;if(action==='order_acceptance_update')return realtime('hall.acceptance_update',p);if(action==='order_status')return realtime('order.staff_status',p);if(action==='waiter_status')return realtime('hall.waiter_status',p);if(action==='table_move')return realtime('hall.table_move',p);if(action==='order_reprint')return realtime('hall.order_reprint',p);if(action==='order_item_adjust')return realtime('hall.order_item_adjust',p);if(action==='pending_order_edit'){if(!canEditPendingGuest())throw requestError('local_unavailable','مسیر ویرایش سفارش مهمان در نسخه فعلی آماده نیست.');return realtime('hall.pending_order_edit',p);}throw new Error('این عملیات در دسترسی راه‌دور فعال نیست.');}
const orderTransport={
 canMutate:()=>caps().order&&liveMutationReady(),
 get:async(action,params={})=>{if(action==='workspace'){const j=await model('table_draft_context');return j.payload||{tables:[],drafts:{},catalog:[],catalog_groups:[]};}if(action==='draft'){const tableId=Number(params.table_id||0),j=await model('table_draft_context'),ctx=j.payload||{},draft=ctx.drafts?.[String(tableId)]||ctx.drafts?.[tableId]||null;return {success:true,draft};}throw new Error('عملیات سفارش معتبر نیست.');},
 post:async(payload={})=>{const action=String(payload.action||''),p={...payload};delete p.action;if(action==='draft_save')return realtime(Number(p.expected_version||0)>0?'table_draft.edit':'table_draft.create',p);if(action==='draft_finalize')return realtime('table_draft.finalize',p);if(action==='draft_cancel')return realtime('table_draft.cancel',p);throw new Error('عملیات سفارش معتبر نیست.');},
 finalizeAtomic:async(payload={})=>{const p={...payload};delete p.action;return realtime('table_draft.finalize_atomic',p)},
 pendingFinalizationForTable,finalizationFingerprint,acknowledgeFinalization,
 reconcilePendingFinalization:reconcileFinalization
};
async function correctionStatus(parsed){const session_id=Number(parsed.searchParams.get('session_id')||0),request_id=String(parsed.searchParams.get('request_id')||'');if(!correctionSupported()||session_id<1||!/^[A-Za-z0-9._:-]{8,96}$/.test(request_id))throw requestError('local_unavailable','استعلام اصلاحیه در دسترس نیست.');const result=await realtime('settlement.discount_correction_status',{session_id,request_id});return {success:true,result};}
async function authorizeHouse(kind,fresh){
 if(!caps().cashier)throw requestError('forbidden');
 if(fresh){await operations();if(!houseContractReady)throw requestError('local_unavailable','مسیر اقامتگاه برای ثبت تازه آماده نیست.');}
 else if(!houseIdentityContract){try{await operations()}catch{/* A live authenticated advertised LAN capability can independently authorize status. */}}
 if(!fresh&&lanConfigured()&&lanState!=='ready')await probeLan(true);
 const lanAuthorized=lanState==='ready'&&lanRealtimeKinds!==null&&lanRealtimeKinds.has(kind);
 if((!fresh&&!houseIdentityContract&&!lanAuthorized)||!liveMutationReady()||(!publicCommandReady&&!lanAuthorized))throw requestError('local_unavailable','مسیر پیگیری انتقال در دسترس نیست؛ شناسه قبلی محفوظ است.');
}
async function financeRequest(url,opt={}){const parsed=absolute(url),action=String(parsed.searchParams.get('action')||'');
 if(['reservation_search','accommodation_transfer_status'].includes(action)){
  await authorizeHouse(action==='reservation_search'?'settlement.accommodation_search':'settlement.accommodation_status',action==='reservation_search');
  if(action==='reservation_search'){const r=await realtime('settlement.accommodation_search',{q:String(parsed.searchParams.get('q')||''),client_read:uid('house-read')});return {success:true,rows:r.rows||[]};}
  const p={session_id:Number(parsed.searchParams.get('session_id')||0),prepare_request_id:String(parsed.searchParams.get('prepare_request_id')||''),client_read:uid('house-read')};
  if(parsed.searchParams.has('transfer_id'))p.transfer_id=Number(parsed.searchParams.get('transfer_id'));
  return {success:true,result:await realtime('settlement.accommodation_status',p)};
 }if(parsed.origin===location.origin&&parsed.pathname.endsWith('/staff/subscribers-adapter')&&action==='settlement_search'&&caps().cashier)return hallRequest(url,opt);if(action==='account')return financeAccount(Number(parsed.searchParams.get('session_id')||0));if(action==='discount_correction_status')return correctionStatus(parsed);throw new Error('این خواندن مالی در دسترسی راه‌دور فعال نیست.');}
async function financePost(url,payload={}){const p={...payload};delete p.csrf_token;const action=String(p.action||'');delete p.action;
 if(['accommodation_prepare','accommodation_charge','accommodation_recover','accommodation_finalize'].includes(action)){
  await authorizeHouse('settlement.'+action,action==='accommodation_prepare');
  if(action==='accommodation_prepare'){p.prepare_request_id=String(p.request_id||'');delete p.request_id;}
  if(!/^[A-Za-z0-9._:-]{8,96}$/.test(String(p.prepare_request_id||''))||!Number.isSafeInteger(Number(p.session_id))||Number(p.session_id)<1)throw requestError('invalid_request_id');
  // New transport command only; the business transfer identity and immutable financial
  // payload are held by the modal and verified independently by the Local domain.
  p.client_attempt=uid('house-explicit');const result=await realtime('settlement.'+action,p);
  if(result.success===false)throw requestError(result.code||'request_pending',result.message);
  return {success:true,result};
 }
 if(action==='late_served_catalog'){const result=await realtime('settlement.late_catalog',p);return {success:true,...result}}if(action==='late_served_commit'){const result=await realtime('settlement.late_commit',p);return {success:true,result}}if(action==='review'){const review=await realtime('settlement.review',p);return {success:true,review};}if(action==='discount_correction_abandon'){if(!correctionTerminalSupported())throw requestError('local_unavailable','تعیین تکلیف در نسخه فعلی سامانه اصلی در دسترس نیست.');const result=await realtime('settlement.discount_correction_abandon',p);return {success:true,result};}if(action==='discount_correction_preview'||action==='discount_correction'){if(!canCorrectDiscount(p.session_id))throw requestError('request_pending','مسیر اصلاح تخفیف مانده آماده نیست یا اصلاحیه قبلی تعیین تکلیف نشده است.');const result=await realtime('settlement.'+action,p);return {success:true,result};}if(action==='discount_preview'){const result=await realtime('settlement.discount_preview',p);return {success:true,result};}if(action==='settle'){const result=await realtime('settlement.commit',p);return {success:true,result};}if(action==='discount'){const result=await realtime('settlement.discount',p);return {success:true,result};}if(action==='account_preview_print'){delete p.request_id;const result=await realtime(previewKind,p);return {success:true,result};}if(action==='receipt_reprint'){delete p.request_id;const result=await realtime(reprintKind,p);return {success:true,result};}if(action==='followup_detach'){const result=await realtime('settlement.followup_detach',p);return {success:true,result};}if(action==='followup_destination'){const result=await realtime('settlement.followup_destination',p);return {success:true,result};}throw new Error('این عملیات مالی در دسترسی راه‌دور فعال نیست.');}
const financeAdapter={host:'public',request:financeRequest,post:financePost,pendingSettlementForSession,reconcileSettlement:sessionId=>reconcileCommand(pendingSettlementForSession(sessionId))};
const hallAdapter={host:'public',request:hallRequest,mutate:hallMutate,moveStatus:hallMoveStatus,financeMutate:payload=>financePost('',payload),canPrintOpenAccount,canEditPendingGuest,canCorrectDiscount,canResolveCorrection:correctionSupported,canAbandonCorrection:correctionTerminalSupported,pendingCorrectionForSession,confirmCorrectionStatus:(sessionId,requestId)=>{const row=pendingCorrectionForSession(sessionId);if(row&&String(row.request_id)===String(requestId))forgetCommand(requestId);},orderTransport,canMutate:()=>liveMutationReady(),isStale:()=>modelMetaFor('operations').stale,lastSync:()=>lastSync,hasUnresolvedMutations};
const preparationAdapter={host:'public',load:async()=>{const j=await model('preparation');return j.payload},mutate:async payload=>{const p={...payload};if(String(p.action||'')==='claim')p.action='claim_order_area';return realtime('preparation.mutate',p)},normalizeAction:action=>String(action||'')==='claim'?'claim_order_area':String(action||''),canMutate:()=>liveMutationReady(),isStale:()=>modelMetaFor('preparation').stale,lastSync:()=>modelMetaFor('preparation').last_sync_at,meta:()=>({...modelMetaFor('preparation'),connectivity:null,mutation_ready:liveMutationReady()})};
let watchCursor='',watchStopped=false,watchRunning=false,watchAbort=null,projectionRefreshTimer=0,watchFailureStreak=0;
function refreshProjectedSurface(){clearTimeout(projectionRefreshTimer);projectionRefreshTimer=setTimeout(()=>{if(document.hidden)return;window.SoknaSharedHall?.refresh?.();if(body?.dataset.page==='preparation')window.SoknaStaffPreparation?.load?.();},60)}
function stopWatcher(){watchStopped=true;if(watchAbort){try{watchAbort.abort('lifecycle')}catch{}}}
// A failed public watch invalidates its live-write proof and public-backed
// read freshness. Keep the canonical LAN route usable when independently ready.
function invalidatePublicWatch(reason='public_watch_unavailable'){
 publicWatchRevalidationRequired=true;
 setPublicCommandReady(false,reason);
 for(const [key,meta] of readModelMeta){if(meta.transport==='public'&&!meta.stale)readModelMeta.set(key,{...meta,stale:true});}
 if(lanState!=='ready')stale=true;
 document.dispatchEvent(new CustomEvent('sokna:hall-financial-freshness'));
}
function pauseWatcherBackoff(delay,signal){return new Promise(resolve=>{if(signal.aborted){resolve();return;}let timer=0,done=false;const finish=()=>{if(done)return;done=true;if(timer)clearTimeout(timer);signal.removeEventListener('abort',finish);resolve();};signal.addEventListener('abort',finish,{once:true});timer=setTimeout(finish,delay);if(signal.aborted)finish();});}
async function watchModels(){
 if(watchStopped||watchRunning||document.hidden)return;watchRunning=true;const controller=new AbortController();watchAbort=controller;const models=['operations','table_draft_context','preparation'];
 try{while(!watchStopped&&!document.hidden&&!controller.signal.aborted){try{const qs=new URLSearchParams({models:models.join(','),cursor:watchCursor,wait_ms:'9000'}),r=await json(u('/api/staff/read/watch')+'?'+qs.toString(),{signal:controller.signal,timeoutMs:WATCH_TIMEOUT_MS});if(controller.signal.aborted||watchStopped||document.hidden)break;const next=String(r.cursor||''),changed=r.changed===true&&watchCursor!=='',reconnected=watchFailureStreak>0;watchFailureStreak=0;watchCursor=next||watchCursor;if(r.connectivity&&typeof r.connectivity==='object')setPublicCommandReady(commandReadyFromConnectivity(r.connectivity),'public_watch');document.dispatchEvent(new CustomEvent('sokna:public-watch-meta',{detail:r.watch||{}}));if(changed)document.dispatchEvent(new CustomEvent('sokna:public-projection-changed',{detail:r}));if(changed||reconnected){refreshProjectedSurface();}else{const retry=Math.max(0,Math.min(1500,Number(r.watch?.retry_after_ms||0)));if(retry)await sleep(retry);}}catch(e){if(controller.signal.aborted||watchStopped||document.hidden)break;invalidatePublicWatch('public_watch_failed');watchFailureStreak=Math.min(6,watchFailureStreak+1);const base=lanState==='ready'?1500:800,delay=Math.min(15000,base*(2**Math.min(4,watchFailureStreak-1)));document.dispatchEvent(new CustomEvent('sokna:public-watch-backoff',{detail:{failures:watchFailureStreak,delay_ms:delay,lan_ready:lanState==='ready'}}));await pauseWatcherBackoff(delay,controller.signal)}}}
 finally{if(watchAbort===controller)watchAbort=null;watchRunning=false;if(!watchStopped&&!document.hidden)queueMicrotask(()=>watchModels())}
}
function resumeWatcher(revalidate=false){watchStopped=false;if(revalidate){watchCursor='';stale=true;invalidatePublicWatch('projection_revalidate');if(watchAbort){try{watchAbort.abort('projection_revalidate')}catch{}}model('operations').then(()=>refreshProjectedSurface()).catch(()=>{});}watchModels()}
let lastNetworkRecoveryAt=0;
function recoverVisibleProjection(){if(OFFLINE_LAN_BOOTSTRAP||document.hidden)return;const t=Date.now();if(t-lastNetworkRecoveryAt<3000)return;lastNetworkRecoveryAt=t;resumeWatcher(true);}
document.addEventListener('visibilitychange',()=>{if(document.hidden){if(watchAbort){try{watchAbort.abort('hidden')}catch{}}}else{resumeWatcher(true);resetLanCircuit('visible');kickLanProbe(true)}},{passive:true});
window.addEventListener('online',()=>{resetLanCircuit('online');kickLanProbe(true);recoverVisibleProjection()},{passive:true});window.addEventListener('offline',()=>{invalidatePublicWatch('browser_offline');if(watchAbort){try{watchAbort.abort('browser_offline')}catch{}}if(lanConfigured())setLanState(lanState,'offline_event')},{passive:true});window.addEventListener('pagehide',()=>{invalidatePublicWatch('pagehide');stopWatcher()});window.addEventListener('pageshow',e=>{if(!OFFLINE_LAN_BOOTSTRAP)resumeWatcher(true);resetLanCircuit('pageshow');kickLanProbe(true)});try{navigator.connection?.addEventListener?.('change',()=>{resetLanCircuit('network_change');kickLanProbe(true)},{passive:true})}catch{}kickLanProbe(false);if(OFFLINE_LAN_BOOTSTRAP){setInterval(()=>{if(document.hidden||lanState!=='ready')return;refreshProjectedSurface();window.SoknaStaffPreparation?.load?.()},5000)}else watchModels();
R?.register?.('hall',hallAdapter);R?.register?.('finance',financeAdapter);R?.register?.('preparation',preparationAdapter);
window.SoknaFinanceTransport=financeAdapter;window.SoknaHallTransport=hallAdapter;
// Deferred uses the existing actor-scoped command ledger. Queue acceptance is
// never a business commit; recovery probes issue GET only.
const deferredActive=new Map();
const deferredRows=()=>readLedger().filter(r=>String(r.kind).startsWith('deferred:'));
function deferredResource(kind,p){return kind==='subscriber.payment'?'subscriber:'+Number(p.subscriber_id||0):'supply:'+String(p.group_key||p.inventory_item_id||p.item_id||p.free_name||'batch')}
function persistDeferred(row){const rows=readLedger(),i=rows.findIndex(x=>x.request_id===row.request_id);if(i<0)throw requestError('deferred_identity_missing');rows[i]=row;if(!writeLedger(rows)||!readLedger().some(x=>x.request_id===row.request_id&&x.fingerprint===row.fingerprint&&x.payload))throw requestError('command_identity_storage_unavailable');}
function deferredPending(row,state='pending_sync') {const e=requestError('deferred_pending',state==='needs_review'?'این ثبت برای بررسی مسئول نگه داشته شده؛ دوباره ثبت نکنید.':'درخواست محفوظ است و منتظر ثبت قطعی در لوکال است؛ نتیجه همین درخواست را بررسی کنید.');e.unknown_outcome=true;e.request_id=row.request_id;e.deferred_state=state;return e}
async function probeDeferred(row){const r=await json(u('/api/staff/deferred/result')+'?request_id='+encodeURIComponent(row.request_id));if(String(r.request_id)!==String(row.request_id)||String(r.kind)!==String(row.deferred_kind))throw requestError('deferred_receipt_mismatch');row.state=String(r.state||'pending_sync');row.result=r.result||{};row.error_code=String(r.error_code||'');persistDeferred(row);return r}
function consumeDeferred(row,r){if(r.state==='committed'){forgetCommand(row.request_id);refreshProjectedSurface();return r.result||{success:true}}if(r.state==='rejected'){forgetCommand(row.request_id);const e=requestError(r.error_code||'request_failed',humanError(r.error_code));e.terminal_result=true;throw e}throw deferredPending(row,r.state)}
async function deferred(kind,payload={}){
 if(!['subscriber.payment','operations.daily'].includes(kind))throw requestError('unsupported_kind');
 const p=JSON.parse(JSON.stringify(payload));for(const k of ['csrf_token','request_id','request_token','batch_token','source_request_id','operation_id','operation_created_at'])delete p[k];
 const resource=deferredResource(kind,p),fingerprint=commandFingerprint('deferred:'+kind,p),prior=deferredRows().find(r=>r.resource===resource);
 if(prior&&prior.fingerprint!==fingerprint)throw deferredPending(prior,prior.state);
 const remembered=rememberCommand('deferred:'+kind,p),row=remembered.record;
 if(!row.payload){row.payload=p;row.deferred_kind=kind;row.resource=resource;row.keep_until=Number.MAX_SAFE_INTEGER;persistDeferred(row)}
 persistDeferred(row);
 if(deferredActive.has(row.request_id))return deferredActive.get(row.request_id);
 const task=(async()=>{try{
   if(remembered.reused){try{return consumeDeferred(row,await probeDeferred(row))}catch(e){if(e.code!=='not_found')throw e}}
   // Reuse the original immutable envelope even after a lost POST response.
   const envelope={request_id:row.request_id,kind:row.deferred_kind,created_at:row.created_at,occurred_at:row.payload.occurred_at||row.created_at,payload:row.payload};
   let accepted;try{accepted=await json(u('/api/staff/deferred'),{method:'POST',body:JSON.stringify(envelope)})}catch(e){if(Number(e.http_status)>=400&&Number(e.http_status)<500&&e.code!=='request_id_conflict'){forgetCommand(row.request_id);e.terminal_result=true;if(e.code==='resource_pending')e.message='برای این حساب یا خرید، درخواست قبلی هنوز تعیین تکلیف نشده است.';}throw e}
   if(accepted.state==='committed'||accepted.state==='rejected')return consumeDeferred(row,accepted);
   row.state=accepted.state||'pending_sync';persistDeferred(row);
   try{return consumeDeferred(row,await probeDeferred(row))}catch(e){if(e.code==='not_found')throw deferredPending(row);throw e}
 }finally{deferredActive.delete(row.request_id);document.dispatchEvent(new CustomEvent('sokna:deferred-updated'))}})();deferredActive.set(row.request_id,task);return task;
}
function mountDeferred(root){
 const box=document.createElement('div');box.className='sc-alert sc-alert--warning';box.setAttribute('role','status');box.setAttribute('aria-live','polite');root.prepend(box);let busy=false;
 const render=()=>{box.replaceChildren();const rows=deferredRows();box.hidden=!rows.length;for(const row of rows){const line=document.createElement('div'),text=document.createElement('span');text.textContent=(row.deferred_kind==='subscriber.payment'?'پرداخت مشتری: ':'ثبت خرید: ')+({committed:'ثبت قطعی در لوکال تأیید شد.',rejected:'ثبت انجام نشد؛ نتیجه را بررسی کنید.',needs_review:'در انتظار بررسی مسئول؛ ثبت مجدد نکنید.'}[row.state]||'درخواست محفوظ است؛ نتیجه قطعی هنوز دریافت نشده است.');line.append(text);const button=document.createElement('button');button.type='button';button.className='sc-button sc-button--secondary';button.textContent=['committed','rejected'].includes(row.state)?'تأیید مشاهده نتیجه':'بررسی نتیجه';button.addEventListener('click',async()=>{if(busy)return;busy=true;button.disabled=true;try{if(['committed','rejected'].includes(row.state)){forgetCommand(row.request_id);refreshProjectedSurface();render();return}await probeDeferred(row);render()}catch(e){text.textContent=e.message||'بررسی نتیجه انجام نشد.'}finally{busy=false;button.disabled=false}});line.append(button);box.append(line)}};
 document.addEventListener('sokna:deferred-updated',render);render();
 const timer=setInterval(async()=>{if(!root.isConnected){clearInterval(timer);return}if(busy||document.hidden)return;busy=true;try{for(const row of deferredRows())if(!['committed','rejected'].includes(row.state))try{await probeDeferred(row)}catch{}}finally{busy=false;render()}},5000);
}

window.SoknaPublicRealtime={model,realtime,deferred,mountDeferred,canQueryLive:()=>liveMutationReady(),isStale:()=>stale,lastSync:()=>lastSync,lanState:()=>lanState,lanConfigured,lanDiagnostics};
})();
