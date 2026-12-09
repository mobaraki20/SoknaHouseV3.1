(()=>{'use strict';
const root=document.querySelector('[data-printing-workspace]');if(!root)return;
const printTabs=[...root.querySelectorAll('[data-print-tab]')];
const activatePrintTab=key=>{const tab=printTabs.find(x=>x.dataset.printTab===key);if(tab)tab.click()};
printTabs.forEach(tab=>tab.addEventListener('click',()=>{const key=String(tab.dataset.printTab||'devices');const url=new URL(location.href);if(key==='devices')url.searchParams.delete('tab');else url.searchParams.set('tab',key);history.replaceState(null,'',url.pathname+url.search+url.hash)}));
const initialPrintTab=new URLSearchParams(location.search).get('tab');if(['queue','templates','history'].includes(initialPrintTab||''))requestAnimationFrame(()=>activatePrintTab(initialPrintTab));
const api=root.dataset.api,csrf=root.dataset.csrf;
const toast=(m,tone='success',title='')=>window.SoknaUI?.toast?.(m,{tone,title});
const L=window.SoknaLocale||{dateTime:v=>'—',integer:v=>new Intl.NumberFormat('fa-IR').format(Number(v||0)),canonical:v=>String(v??'')};
const $=(s,c=root)=>c.querySelector(s);let snap=null,printingReadValid=false,printingReadSeq=0,quickPreferences={preparation:true,direct:true,itemized:true,subscriber:true,accommodation:true};
const el=(t,c,txt)=>{const x=document.createElement(t);if(c)x.className=c;if(txt!==undefined)x.textContent=txt;return x};
const status=(m='')=>{const x=$('[data-status]');if(!x)return;x.textContent=m||'';x.hidden=!m};
const sectionState=(message,bad=false)=>{const x=$('[data-printing-state]');if(!x)return;x.textContent=message;x.classList.toggle('sc-error',bad);x.classList.toggle('sc-muted',!bad)};
const tableEmpty=(body,cols,text)=>{const tr=el('tr','sc-table-empty-row'),td=el('td','',text);td.colSpan=cols;tr.append(td);body.append(tr)};
const badge=(t,tone='neutral')=>el('span','sc-badge'+(tone==='neutral'?'':' sc-badge--'+tone),t);
const button=(t,fn,v='secondary')=>{const b=el('button','sc-button'+(v==='primary'?'':' sc-button--'+v),t);b.type='button';b.addEventListener('click',fn);return b};
const sleep=ms=>new Promise(r=>setTimeout(r,ms));

async function request(url,opt={}){const r=await fetch(url,{cache:'no-store',credentials:'same-origin',...opt});let j;try{j=await r.json()}catch{throw new Error('پاسخ سرور قابل خواندن نیست.')}if(!r.ok||j.success===false)throw new Error((j.message||'عملیات انجام نشد.')+(j.support_id?` · کد پیگیری ${j.support_id}`:''));return j}
async function post(payload){if(!printingReadValid)throw new Error('ابتدا وضعیت معتبر چاپ را دریافت کنید.');return request(api,{method:'POST',headers:{'Content-Type':'application/json','X-CSRF-Token':csrf},body:JSON.stringify({...payload,csrf_token:csrf})})}

let printTestBusy=false,quickPreferenceBusy=false;const PRINT_TEST_PENDING='sokna:printing:test:pending:v1';
let printQueueExpanded=false;const PRINT_QUEUE_INITIAL=8;
const jobLabels={pending:'در انتظار دریافت',reserved:'رزرو برای دستگاه',claimed:'دریافت‌شده',started:'در حال ارسال به ویندوز',submitted:'تحویل صف ویندوز',failed:'ناموفق',cancelled:'لغوشده',blocked:'متوقف',unknown:'نیازمند بررسی',recovery_hold:'نیازمند بررسی'};
const typeLabels={receipt:'رسید',customer_receipt:'رسید مشتری',customer_test:'تست فیش مشتری',preparation:'برگه آماده‌سازی',preparation_reprint:'چاپ مجدد آماده‌سازی',customer_receipt_reprint:'چاپ مجدد فیش مشتری',preparation_test:'تست آماده‌سازی',test:'چاپ آزمایشی'};
const reasonLabels={destination_not_ready:'مقصد چاپ هنگام ایجاد این درخواست آماده نبوده است.',agent_never_connected:'سرویس چاپ هنوز به سیستم اصلی کافه متصل نشده است.',agent_stale:'ارتباط سرویس چاپ قدیمی است.',printer_queue_not_reported:'صف چاپ انتخاب‌شده در ویندوز گزارش نشده است.',printer_queue_not_automation_capable:'این چاپگر برای چاپ خودکار قابل استفاده نیست.',printer_offline:'چاپگر آفلاین است.',printer_paused:'صف چاپ در ویندوز متوقف است.',printer_paper_out:'کاغذ چاپگر تمام شده است.',printer_error:'چاپگر در ویندوز خطا دارد.'};
function printStatusLabel(v){return jobLabels[v]||'وضعیت نامشخص'}
function printJobTypeLabel(v){return typeLabels[v]||'چاپ'}
function agentLabel(a){const state=String(a.connection_status||'');if(Number(a.active)!==1)return['غیرفعال','neutral'];if(state==='never_connected')return['هرگز متصل نشده','warning'];if(state==='stale')return['ارتباط قدیمی','warning'];if(state!=='connected')return['وضعیت ارتباط نامشخص','warning'];if(!a.version_compatible)return['نسخه ناسازگار','warning'];if(String(a.sqlite_health||'')!=='ok')return['صف داخلی ناسالم','warning'];return['متصل','success']}
function jobDetail(j){if(j.blocked_reason)return reasonLabels[j.blocked_reason]||`متوقف: ${j.blocked_reason}`;if(j.last_error)return j.last_error;if(j.last_error_code)return reasonLabels[j.last_error_code]||j.last_error_code;if(j.status==='pending'&&Number(j.attempt_count||0)===0&&Number(j.age_seconds||0)>60)return'بیش از یک دقیقه است که هیچ سرویس چاپی این کار را دریافت نکرده است.';if(j.status==='pending')return'در سامانه ثبت شده و منتظر دریافت سرویس چاپ است.';if(j.status==='reserved')return'برای سرویس چاپ رزرو شده است.';if(j.status==='claimed')return'سرویس چاپ دریافت کار را تأیید کرده است.';if(j.status==='started')return'سرویس چاپ در حال تحویل سند به صف چاپ ویندوز است.';if(j.status==='submitted')return'به صف چاپ ویندوز تحویل شده است؛ سامانه خروج فیزیکی کاغذ را نمی‌تواند اثبات کند.';if(['unknown','recovery_hold'].includes(j.status))return'برای جلوگیری از چاپ تکراری، تصمیم انسانی لازم است.';return'—'}
function printerMeta(p){const parts=[];if(p.driver)parts.push(p.driver);if(p.port)parts.push(`پورت ${p.port}`);parts.push(`${L.integer(p.jobs||0)} کار ویندوز`);return parts.join(' · ')}

function capturePrintDetails(box){return new Set([...box.querySelectorAll('[data-print-detail-key][open]')].map(d=>d.dataset.printDetailKey))}
function renderAgents(p){const box=$('[data-agent-list]'),open=capturePrintDetails(box);box.replaceChildren();p.agents.forEach(a=>{const card=el('article','sc-list-item sc-print-service-item'),h=el('div','sc-list-item__head'),[label,tone]=agentLabel(a);h.append(el('strong','',a.name),badge(label,tone));card.append(h);const meta=a.last_heartbeat_at?`آخرین ارتباط ${L.dateTime(a.last_heartbeat_at)}`:'هنوز ارتباطی از سرویس چاپ ثبت نشده است.';card.append(el('div','sc-list-item__meta',`شناسه ${L.integer(a.id)} · نسخه ${a.agent_version||'—'} · ${meta}`));if(a.last_error)card.append(el('p','sc-error',String(a.last_error)));const printers=Array.isArray(a.printers)?a.printers:[];if(printers.length){const details=el('details','sc-print-technical'),summary=el('summary','','چاپگرهای شناسایی‌شده');details.dataset.printDetailKey='agent:'+a.id;details.open=open.has(details.dataset.printDetailKey);details.append(summary);const list=el('div','sc-print-technical__list');printers.forEach(pr=>{const row=el('div','sc-print-printer-row'),copy=el('div');copy.append(el('strong','',pr.name||'چاپگر بدون نام'),el('small','sc-muted',printerMeta(pr)));row.append(copy,badge(pr.readiness_label||'نامشخص',pr.ready?'success':'warning'));list.append(row)});details.append(list);card.append(details)}else card.append(el('p','sc-muted','چاپگری از این دستگاه گزارش نشده است.'));box.append(card)});if(!p.agents.length)box.append(el('div','sc-empty','سرویس چاپ متصل نشده است. از «اتصال سرویس‌های ویندوز» شروع کن.'))}

function renderPdfTestAgentOptions(p){const select=$('[data-pdf-test-agent]');if(!select)return;const previous=select.value;select.replaceChildren();const ready=(p.agents||[]).filter(a=>a.preview_ready&&a.version_compatible);if(!ready.length){const o=document.createElement('option');o.value='';o.textContent='سرویس چاپ آماده برای تنظیم PDF پیدا نشد';select.append(o);select.disabled=true;invalidatePdfConfig('سرویس چاپ آماده‌ای پیدا نشد.');return}select.disabled=false;ready.forEach(a=>{const o=document.createElement('option');o.value=String(a.id);o.textContent=`${a.name} · نسخه ${a.agent_version||'—'}`;select.append(o)});if(previous&&ready.some(a=>String(a.id)===previous))select.value=previous;if(select.value!==previous)invalidatePdfConfig('برای این دستگاه ابتدا تنظیم فعلی را بخوان.');}
function pdfTestLocalState(message,tone='neutral'){const badgeEl=$('[data-pdf-test-state]'),detail=$('[data-pdf-test-detail]');if(detail)detail.textContent=message||'';if(badgeEl){badgeEl.textContent=tone==='success'?'فعال':tone==='danger'?'خطا':tone==='warning'?'نیازمند بررسی':'غیرفعال';badgeEl.className='sc-badge'+(tone==='neutral'?'':` sc-badge--${tone}`)}}
async function pdfTestBridge(agentId){const j=await post({action:'pdf_test_bridge',agent_id:Number(agentId||0)}),b=j.result||{};if(b.origin&&b.origin!==location.origin)throw new Error('اتصال سرویس چاپ این دستگاه معتبر نیست.');return b}
async function pdfTestBridgeCall(b,payload){let response;try{response=await fetch(`http://127.0.0.1:${Number(b.port)}/v1/test-print-config`,{method:'POST',headers:{'Content-Type':'application/json','X-Sokna-Bridge-Pairing':b.pairing_id},body:JSON.stringify({protocol_version:1,...payload})})}catch{throw new Error('ارتباط با سرویس محلی چاپ برای تنظیم PDF تستی برقرار نشد.')}let data={};try{data=await response.json()}catch{}if(!response.ok||data.success!==true)throw new Error(data.message||'سرویس چاپ این تنظیم را نپذیرفت.');return data}
let pdfConfigGeneration=0,pdfConfigReadyAgent='';
function lockPdfConfig(){pdfConfigReadyAgent='';for(const selector of ['[data-pdf-test-save]','[data-pdf-test-output]','[data-pdf-test-enabled]']){const c=$(selector);if(c)c.disabled=true;}const out=$('[data-pdf-test-output]'),enabled=$('[data-pdf-test-enabled]'),help=$('[data-pdf-test-path-help]');if(out)out.value='';if(enabled)enabled.checked=false;if(help)help.textContent='ابتدا تنظیم همین دستگاه را بخوان.';}
function invalidatePdfConfig(message){++pdfConfigGeneration;lockPdfConfig();pdfTestLocalState(message,'warning');}
function readyPdfConfig(agentId){pdfConfigReadyAgent=agentId;for(const selector of ['[data-pdf-test-save]','[data-pdf-test-output]','[data-pdf-test-enabled]']){const c=$(selector);if(c)c.disabled=false;}}
async function loadPdfTestConfig(){const seq=++pdfConfigGeneration;lockPdfConfig();const agentId=$('[data-pdf-test-agent]')?.value;if(!agentId){pdfTestLocalState('سرویس چاپ آماده‌ای برای تنظیم مقصد تست PDF وجود ندارد.','warning');return}pdfTestLocalState('در حال خواندن تنظیم سرویس چاپ…','neutral');try{const b=await pdfTestBridge(agentId),data=await pdfTestBridgeCall(b,{type:'print.test-config.get'}),enabled=$('[data-pdf-test-enabled]'),output=$('[data-pdf-test-output]'),help=$('[data-pdf-test-path-help]');if(seq!==pdfConfigGeneration||$('[data-pdf-test-agent]')?.value!==agentId)return;if(enabled)enabled.checked=Boolean(data.enabled);if(output)output.value=String(data.output_directory||'');readyPdfConfig(agentId);if(help)help.textContent=data.default_output_directory?`مسیر پیش‌فرض: ${data.effective_output_directory||'ProgramData\\TestPrints'}`:`مسیر مؤثر: ${data.effective_output_directory||data.output_directory||'—'}`;pdfTestLocalState(data.enabled?'مقصد تست PDF فعال است و پس از به‌روزرسانی وضعیت، در فهرست چاپگرها دیده می‌شود.':'مقصد تست PDF خاموش است.','success')}catch(e){if(seq===pdfConfigGeneration&&$('[data-pdf-test-agent]')?.value===agentId)pdfTestLocalState(e.message||'تنظیم PDF تستی خوانده نشد.','danger')}}
async function savePdfTestConfig(){const agentId=$('[data-pdf-test-agent]')?.value;if(!agentId||agentId!==pdfConfigReadyAgent||!printingReadValid){pdfTestLocalState('ابتدا تنظیم معتبر همین دستگاه را بخوان.','warning');return}const seq=++pdfConfigGeneration;const save=$('[data-pdf-test-save]');if(save)save.disabled=true;const enabled=Boolean($('[data-pdf-test-enabled]')?.checked),output=String($('[data-pdf-test-output]')?.value||'').trim();pdfTestLocalState('در حال بررسی مسیر و ذخیره تنظیم روی سرویس چاپ…','neutral');try{const b=await pdfTestBridge(agentId),data=await pdfTestBridgeCall(b,{type:'print.test-config.set',enabled,output_directory:output}),help=$('[data-pdf-test-path-help]');if(seq!==pdfConfigGeneration||$('[data-pdf-test-agent]')?.value!==agentId)return;if(help)help.textContent=data.default_output_directory?`مسیر پیش‌فرض: ${data.effective_output_directory||'ProgramData\\TestPrints'}`:`مسیر مؤثر: ${data.effective_output_directory||'—'}`;pdfTestLocalState(data.enabled?'ذخیره شد؛ سرویس چاپ تنظیم را تازه می‌کند و «Sokna PDF Test» در فهرست چاپگرها ظاهر می‌شود.':'ذخیره شد؛ مقصد تست PDF غیرفعال است.','success');setTimeout(()=>refresh(),1800)}catch(e){if(seq===pdfConfigGeneration&&$('[data-pdf-test-agent]')?.value===agentId)pdfTestLocalState(e.message||'ذخیره تنظیم PDF تستی انجام نشد.','danger')}finally{if(seq===pdfConfigGeneration&&agentId===pdfConfigReadyAgent&&printingReadValid&&save)save.disabled=false;}}
function renderDestinations(p){const box=$('[data-destination-list]'),open=capturePrintDetails(box);box.replaceChildren();p.destinations.forEach(d=>{const card=el('article','sc-list-item sc-print-destination-item'),h=el('div','sc-list-item__head');const ready=Boolean(d.operational),active=Number(d.active)===1;h.append(el('strong','',d.label),badge(active?(ready?'آماده':'نیازمند بررسی'):'غیرفعال',ready?'success':(active?'warning':'neutral')));card.append(h);card.append(el('div','sc-list-item__meta',`${d.agent_name||'دستگاه انتخاب نشده'} · ${d.windows_queue_name||'چاپگر انتخاب نشده'}`));if(d.using_fallback)card.append(el('p','sc-muted','مسیر پشتیبان در حال استفاده است.'));if(active&&!ready)card.append(el('p','sc-error',d.readiness_label||'این مقصد آماده چاپ نیست.'));const actions=el('div','sc-actions');actions.append(button('تنظیم',()=>openDestination(d),'secondary'));if(active&&ready)actions.append(button('چاپ آزمایشی',()=>printTest(d.destination_key),'primary'));else if(active){const test=button('چاپ آزمایشی',()=>{},'secondary');test.disabled=true;test.title=d.readiness_label||'این مقصد هنوز آماده چاپ نیست.';actions.append(test)}card.append(actions);const tech=el('details','sc-print-technical'),ts=el('summary','','جزئیات مسیر');tech.dataset.printDetailKey='destination:'+d.destination_key;tech.open=open.has(tech.dataset.printDetailKey);tech.append(ts);const parts=[];if(d.fallback_agent_id)parts.push(`پشتیبان: ${d.fallback_agent_name||'دستگاه'} · ${d.fallback_windows_queue_name||'چاپگر انتخاب نشده'}`);parts.push(Number(d.required_for_operation)===1?'مقصد ضروری':'مقصد اختیاری');parts.push(`کاغذ ${L.integer(d.paper_width_mm)} میلی‌متر`);tech.append(el('div','sc-muted',parts.join(' · ')));card.append(tech);box.append(card)});if(!p.destinations.length)box.append(el('div','sc-empty','هنوز مقصد چاپی تعریف نشده است.'))}
function printDocumentReference(j){
 const human=v=>L.humanDigits?L.humanDigits(String(v)):String(v);const refs=[];
 if(j.business_order_number!=null&&Number.isSafeInteger(Number(j.business_order_number))&&Number(j.business_order_number)>0){refs.push('سفارش '+L.integer(j.business_order_number)+(j.order_business_date?' · '+(L.date?L.date(j.order_business_date):human(j.order_business_date)):''));}
 if(typeof j.invoice_number==='string'&&j.invoice_number.trim())refs.push('فاکتور '+human(j.invoice_number));
 if(!refs.length&&['account_preview','session_preparation_reprint'].includes(j.entity_type)&&j.entity_id)refs.push('حساب میز '+human(j.entity_id));
 if(j.entity_id&&j.entity_type!=='print_test')refs.push('شناسه مرجع '+human(j.entity_id));
 return refs.join(' · ');
}
function validPrintJobPage(r){if(!r||!Array.isArray(r.rows)||r.rows.length>25||!['page','pages','total'].every(k=>Number.isSafeInteger(r[k]))||r.page<1||r.pages<1||r.total<0||r.page>r.pages||r.pages!==Math.max(1,Math.ceil(r.total/25)))return false;const expected=Math.min(25,Math.max(0,r.total-(r.page-1)*25));return r.rows.length===expected&&r.rows.every(j=>Number.isSafeInteger(Number(j?.id))&&Number(j.id)>0)&&new Set(r.rows.map(j=>String(j.id))).size===r.rows.length;}
function renderJobRows(body,jobs,{interactive=false,empty='هنوز کاری ثبت نشده است.'}={}){
 body.replaceChildren();for(const j of jobs){const tr=el('tr','sc-print-job-row');tr.dataset.printJobId=String(j.id);
 const columns=[['شناسه و زمان',`#${L.integer(j.id)} · ${L.dateTime(j.created_at)}${printDocumentReference(j)?' · '+printDocumentReference(j):''}`],['مقصد',j.destination_label||j.destination_key],['نوع',printJobTypeLabel(j.job_type)],['وضعیت',printStatusLabel(j.status)],['توضیح',jobDetail(j)]];
 for(const [label,value] of columns){const td=document.createElement('td');td.dataset.label=label;td.textContent=String(value);if(label==='توضیح'){td.className='sc-print-job-detail';td.title=String(value)}tr.append(td)}
 const action=document.createElement('td');action.dataset.label='عملیات';action.className='sc-print-job-actions';
 if(interactive){if(['unknown','recovery_hold'].includes(j.status))action.append(button('تعیین وضعیت',()=>resolvePrint(j),'secondary'));
 else if(['pending','failed','blocked'].includes(j.status)){action.append(button('لغو',()=>cancelPrintJob(j),'secondary'));if(['failed','blocked'].includes(j.status))action.append(button('رسیدگی',()=>managePrintJob(j),'secondary'))}
 else action.append(badge('در اختیار دستگاه','neutral'))}
 if(action.children.length){const actions=el('div','sc-actions');while(action.firstChild)actions.append(action.firstChild);action.append(actions)}tr.append(action);body.append(tr)}if(!jobs.length)tableEmpty(body,6,empty)
}
const jobPages={active:{page:1,seq:0,open:false,q:'',status:''},history:{page:1,seq:0,open:false,q:'',status:''}};
async function loadJobPage(scope,page=1){const state=jobPages[scope];if(!state||!printingReadValid)return;const seq=++state.seq;state.open=true;if(scope==='active')$('[data-print-queue-more]').hidden=true;const body=$(scope==='active'?'[data-print-queue-jobs]':'[data-print-history-jobs]'),nav=$(`[data-print-page-nav="${scope}"]`);body.replaceChildren();tableEmpty(body,6,'در حال دریافت…');nav.replaceChildren(el('span','sc-muted','در حال دریافت…'));try{const params=new URLSearchParams({action:'print_jobs',scope,page:String(page),q:state.q,status:state.status});const j=await request(`${api}?${params}`);if(seq!==state.seq||!printingReadValid)return;const r=j.result;if(!validPrintJobPage(r))throw new Error('پاسخ فهرست چاپ معتبر نیست.');state.page=r.page;renderJobRows(body,r.rows,{interactive:scope==='active',empty:state.q||state.status?'کار چاپی مطابق فیلتر پیدا نشد.':'کار چاپی در این فهرست وجود ندارد.'});const prev=button('صفحه قبل',()=>loadJobPage(scope,r.page-1)),next=button('صفحه بعد',()=>loadJobPage(scope,r.page+1));prev.disabled=r.page<=1;next.disabled=r.page>=r.pages;nav.replaceChildren(prev,el('span','sc-muted',`صفحه ${L.integer(r.page)} از ${L.integer(r.pages)} · ${L.integer(r.total)} کار`),next);}catch(e){if(seq!==state.seq)return;body.replaceChildren();tableEmpty(body,6,'فهرست چاپ قابل تأیید نیست.');nav.replaceChildren(el('span','sc-error',e.message),button('تلاش مجدد',()=>loadJobPage(scope,page)))}}
function renderJobs(p){const active=Array.isArray(p.active_jobs)?p.active_jobs:(p.recent_jobs||[]).filter(j=>['pending','reserved','claimed','started','failed','blocked','unknown','recovery_hold'].includes(j.status)),history=Array.isArray(p.history_jobs)?p.history_jobs:(p.recent_jobs||[]).filter(j=>['submitted','cancelled'].includes(j.status));
 const sorted=active.slice().sort((a,b)=>{const attention=x=>['failed','blocked','unknown','recovery_hold'].includes(x.status)?0:1;return attention(a)-attention(b)||Number(b.id)-Number(a.id)});
 if(jobPages.active.open)loadJobPage('active',jobPages.active.page);else renderJobRows($('[data-print-queue-jobs]'),printQueueExpanded?sorted:sorted.slice(0,PRINT_QUEUE_INITIAL),{interactive:true,empty:'هیچ چاپ باز یا نیازمند رسیدگی وجود ندارد.'});
 if(jobPages.history.open)loadJobPage('history',jobPages.history.page);else renderJobRows($('[data-print-history-jobs]'),history.slice(0,15),{empty:'هنوز چاپ پایان‌یافته‌ای ثبت نشده است.'});
 const counts=p.server_queue?.counts||{};const n=Object.keys(counts).length?['pending','reserved','claimed','started','failed','blocked','unknown','recovery_hold'].reduce((sum,k)=>sum+Number(counts[k]||0),0):active.length;
 const more=$('[data-print-queue-more]');if(more){more.hidden=jobPages.active.open||sorted.length<=PRINT_QUEUE_INITIAL;more.textContent=printQueueExpanded?'نمایش خلاصه':`نمایش بیشتر (${L.integer(Math.max(0,sorted.length-PRINT_QUEUE_INITIAL))})`;more.setAttribute('aria-expanded',String(printQueueExpanded))}
 $('[data-print-queue-summary]').textContent=`${L.integer(n)} کار باز`;$('[data-print-queue-badge]').textContent=L.integer(n);$('[data-print-queue-badge]').className='sc-badge'+(n?' sc-badge--warning':' sc-badge--success');
}
function renderQuickPreferences(){root.querySelectorAll('[data-print-quick]').forEach(input=>{const key=String(input.dataset.printQuick||'');input.checked=Boolean(quickPreferences[key])})}
function validQuickPreferences(p){return !!p&&typeof p==='object'&&!Array.isArray(p)&&['preparation','direct','itemized','subscriber','accommodation'].every(k=>typeof p[k]==='boolean');}
async function saveQuickPreference(input){const key=String(input?.dataset.printQuick||'');if(!printingReadValid||!Object.prototype.hasOwnProperty.call(quickPreferences,key)||quickPreferenceBusy){renderQuickPreferences();return}quickPreferenceBusy=true;const next=Boolean(input.checked);root.querySelectorAll('[data-print-quick]').forEach(x=>x.disabled=true);const state=$('[data-print-quick-state]');if(state)state.textContent='در حال ذخیره…';try{const j=await post({action:'print_quick_preferences_update',[key]:next});if(j.success!==true||!validQuickPreferences(j.preferences)||j.preferences[key]!==next)throw Error('رسید ذخیره تنظیم قابل تأیید نیست.');++printingReadSeq;root.removeAttribute('aria-busy');quickPreferences={...j.preferences};if(snap)snap.quick_preferences={...quickPreferences};renderQuickPreferences();if(state)state.textContent='ذخیره شد؛ این رفتار از این پس در عملیات سفارش و تسویه استفاده می‌شود.'}catch(e){++printingReadSeq;root.removeAttribute('aria-busy');renderQuickPreferences();invalidatePrintingRead('نتیجه ذخیره تنظیم قابل تأیید نیست؛ بازخوانی لازم است.');if(state)state.textContent='نتیجه ذخیره نامشخص است؛ قبل از تغییر دوباره، وضعیت را بازخوانی کنید.';toast(e.message||'نتیجه ذخیره تنظیم قابل تأیید نیست.','warning','رفتار خودکار چاپ')}finally{quickPreferenceBusy=false;root.querySelectorAll('[data-print-quick]').forEach(x=>x.disabled=!printingReadValid)}}
root.querySelectorAll('[data-print-full-list]').forEach(b=>b.addEventListener('click',()=>loadJobPage(b.dataset.printFullList,1)));
root.querySelectorAll('[data-print-job-filter]').forEach(form=>{const scope=form.dataset.printJobFilter,state=jobPages[scope];if(!state)return;const q=form.elements.namedItem('q'),statusField=form.elements.namedItem('status');form.addEventListener('submit',e=>{e.preventDefault();if(!printingReadValid)return;state.q=q.value.trim();state.status=statusField.value;loadJobPage(scope,1)});form.addEventListener('reset',()=>{state.q='';state.status='';state.page=1;state.seq++;if(printingReadValid)loadJobPage(scope,1)});});
function validPrintingSnapshot(p){return !!p&&typeof p==='object'&&Array.isArray(p.agents)&&Array.isArray(p.destinations)&&Array.isArray(p.active_jobs)&&Array.isArray(p.history_jobs)&&p.server_queue&&['backlog_count','attention_count','stalled_unclaimed_count'].every(k=>Number.isSafeInteger(p.server_queue[k])&&p.server_queue[k]>=0)&&p.server_queue.counts&&Object.keys(jobLabels).every(k=>Number.isSafeInteger(p.server_queue.counts[k])&&p.server_queue.counts[k]>=0)&&p.templates&&Array.isArray(p.templates.packages)&&validQuickPreferences(p.quick_preferences)}
function invalidatePrintingRead(message){printingReadValid=false;snap=null;invalidatePdfConfig('وضعیت چاپ قابل تأیید نیست.');for(const state of Object.values(jobPages))state.seq++;root.querySelectorAll('[data-print-metric]').forEach(x=>x.textContent='—');for(const selector of ['[data-destination-list]','[data-agent-list]','[data-print-queue-jobs]','[data-print-history-jobs]','[data-print-template-list]','[data-print-page-nav="active"]','[data-print-page-nav="history"]'])$(selector)?.replaceChildren();for(const kind of ['agents','queues','destinations']){const x=$(`[data-print-readiness-copy="${kind}"]`);if(x)x.textContent='وضعیت تأیید نشده است.'}const summary=$('[data-print-queue-summary]'),b=$('[data-print-queue-badge]'),more=$('[data-print-queue-more]');if(summary)summary.textContent='وضعیت صف نامشخص است';if(b){b.textContent='—';b.className='sc-badge sc-badge--warning'}if(more)more.hidden=true;root.querySelectorAll('[data-print-quick]').forEach(x=>x.disabled=true);sectionState(message||'اطلاعات چاپ دریافت نشد؛ دوباره تازه‌سازی کن.',true)}
function renderPrinting(){const p=snap||{agents:[],destinations:[],recent_jobs:[],active_jobs:[],history_jobs:[],quick_preferences:{},templates:{packages:[]},server_queue:{}},error=snap?._error||null,activeAgents=p.agents.filter(a=>Number(a.active)===1),connected=activeAgents.filter(a=>a.operational).length,reportedQueues=activeAgents.reduce((n,a)=>n+Number(a.printer_count??(a.printers||[]).length),0),readyQueues=activeAgents.reduce((n,a)=>n+Number(a.ready_printer_count??(a.printers||[]).filter(x=>x.ready).length),0),queue=p.server_queue||{},activeDestinations=p.destinations.filter(d=>Number(d.active)===1),readyDestinations=activeDestinations.filter(d=>d.operational).length,unreadyDestinations=activeDestinations.length-readyDestinations,unreadyAgents=activeAgents.filter(a=>!a.operational).length,queueGap=connected>0&&readyQueues===0?1:0;const attention=Number(queue.attention_count||0)+Number(queue.stalled_unclaimed_count||0)+unreadyDestinations+unreadyAgents+queueGap;const operational=connected>0&&readyQueues>0&&readyDestinations>0;sectionState(error?(error.message||'وضعیت چاپ فعلاً در دسترس نیست.'):(operational?(attention>0?'بخشی از مسیرهای چاپ آماده است؛ موارد نیازمند رسیدگی در پایین مشخص شده‌اند.':'سرویس، صف چاپگر و مقصد عملیاتی آماده‌اند.'):!connected?'سرویس چاپ ویندوز هنوز آماده نیست.':!readyQueues?'سرویس متصل است، اما صف چاپگر آماده‌ای گزارش نشده است.':'چاپگر آماده است، اما هنوز مقصد عملیاتی کامل نشده است.'),Boolean(error)||attention>0);if(error){invalidatePrintingRead(error.message);return}$('[data-print-metric="agents"]').textContent=activeAgents.length?`${L.integer(connected)} از ${L.integer(activeAgents.length)}`:'۰';$('[data-print-metric="queues"]').textContent=reportedQueues?`${L.integer(readyQueues)} از ${L.integer(reportedQueues)}`:'۰';$('[data-print-metric="destinations"]').textContent=activeDestinations.length?`${L.integer(readyDestinations)} از ${L.integer(activeDestinations.length)}`:'۰';const serviceCopy=$('[data-print-readiness-copy="agents"]'),queueCopy=$('[data-print-readiness-copy="queues"]'),destinationCopy=$('[data-print-readiness-copy="destinations"]');if(serviceCopy)serviceCopy.textContent=connected?'سرویس در ارتباط است.':'سرویس چاپ متصل و سالم نیست.';if(queueCopy)queueCopy.textContent=readyQueues?'حداقل یک صف چاپگر آماده است.':reportedQueues?'چاپگر گزارش شده اما آماده نیست.':'هنوز چاپگر ویندوزی گزارش نشده است.';if(destinationCopy)destinationCopy.textContent=readyDestinations?'حداقل یک مقصد واقعاً قابل چاپ است.':activeDestinations.length?'مقصد فعال وجود دارد اما عملیاتی نیست.':'هنوز مقصد فعالی تعریف نشده است.';$('[data-print-metric="unknown"]').textContent=L.integer(attention);$('[data-print-metric="backlog"]').textContent=L.integer(Number(queue.backlog_count||0));if(!quickPreferenceBusy){if(!quickPreferenceBusy){quickPreferences={...p.quick_preferences};renderQuickPreferences();}root.querySelectorAll('[data-print-quick]').forEach(x=>x.disabled=quickPreferenceBusy)};renderAgents(p);renderPdfTestAgentOptions(p);renderDestinations(p);renderJobs(p);renderPrintTemplates(p);const destinationOpen=$('[data-dialog="destination"]')?.open,oldPrimary=$('[data-printer-select]')?.value||'',oldFallback=$('[data-fallback-printer-select]')?.value||'';for(const [selector,allowEmpty] of [['[data-agent-select]',false],['[data-fallback-agent-select]',true]]){const sel=$(selector);if(!sel)continue;const old=sel.value;sel.replaceChildren();const none=document.createElement('option');none.value='';none.textContent=allowEmpty?'بدون مسیر پشتیبان':'انتخاب دستگاه چاپ…';sel.append(none);activeAgents.forEach(a=>{const o=document.createElement('option');o.value=String(a.id);const [label]=agentLabel(a);o.textContent=`${label} · شناسه ${L.integer(a.id)} · ${a.agent_version||'—'} · ${a.name}`;sel.append(o)});if(old&&![...sel.options].some(o=>o.value===old)&&destinationOpen){const stale=document.createElement('option');stale.value=old;stale.textContent=`دستگاه ${L.integer(old)} دیگر در فهرست فعال نیست؛ دوباره انتخاب کن`;stale.disabled=true;sel.append(stale)}sel.value=[...sel.options].some(o=>o.value===old)?old:''}if(destinationOpen){renderPrinterOptions(oldPrimary,'primary',false);renderPrinterOptions(oldFallback,'fallback',false)}}

function templateDestination(p,row){return p.destinations.find(d=>d.destination_type===row.document_kind&&Number(d.agent_id||0)>0)||p.destinations.find(d=>d.destination_type===row.document_kind)||null}
const templateSectionLabels={brand:'برند',status:'وضعیت',meta:'مشخصات',items:'اقلام',notes:'یادداشت‌ها',summary:'جمع‌ها',settlement:'تسویه',footer:'پایان'};
const templateLabelLabels={adjustment:'اصلاح',discount:'تخفیف',note:'یادداشت',reprint:'چاپ مجدد',settlement:'روش تسویه',subtotal:'جمع جزء',takeaway:'بیرون‌بر',tax:'مالیات',taxable:'مشمول مالیات',ticket_title:'عنوان فیش',total:'مبلغ نهایی',order:'شماره سفارش',actor:'ثبت‌کننده',description:'شرح کالا',quantity:'تعداد',unit_price:'قیمت واحد',amount:'مبلغ',previous:'قبلی',new:'جدید',payment_card:'شماره کارت مجموعه',pre_invoice:'حساب تسویه‌نشده'};
let templateEditorBase=null,templateSectionOrder=[],templateSectionEnabled=new Set();
function activeTemplateForKind(p,kind){return p.templates?.active?.[kind]||null}
// Template library: active and newly saved versions stay visible; older versions live in a collapsed archive.
// The archive state is preserved when the snapshot refreshes after preview/edit/activation.
const printTemplateArchiveUi={open:false,query:'',kind:'all'};
function renderPrintTemplates(p){
  const box=$('[data-print-template-list]');if(!box)return;
  box.replaceChildren();
  const rows=Array.isArray(p.templates?.packages)?p.templates.packages:[];
  if(!rows.length){box.append(el('div','sc-empty','هنوز قالب چاپی اضافه نشده است. از قالب‌های استاندارد سکنا یا یک فایل .soknaprint شروع کن.'));return}
  const kindLabel=r=>r.document_kind==='preparation'?'آماده‌سازی':'فیش مشتری';
  const active=rows.filter(r=>Number(r.active)===1);
  const byKey=new Map();
  rows.forEach(r=>{const k=String(r.template_key||r.document_kind||'');const ids=byKey.get(k)||[];ids.push(r);byKey.set(k,ids)});
  const pending=[],archived=[];
  byKey.forEach(group=>{
    const current=group.find(r=>Number(r.active)===1);
    const others=group.filter(r=>Number(r.active)!==1).sort((a,b)=>Number(b.id)-Number(a.id));
    if(!current&&others.length){pending.push(others.shift())}
    else if(current){for(const row of [...others]){
      if(Number(row.id)>Number(current.id)){pending.push(row);others.splice(others.indexOf(row),1)}
    }}
    archived.push(...others);
  });
  const byRecency=(a,b)=>Number(b.id)-Number(a.id);
  pending.sort(byRecency);archived.sort(byRecency);
  const heading=(title,description)=>{const head=el('div','sc-print-template-group-heading');head.append(el('strong','',title));if(description)head.append(el('p','sc-muted',description));box.append(head)};
  const renderRow=(r,mode)=>{
    const card=el('article',`sc-list-item sc-print-template-version is-${mode}`),head=el('div','sc-list-item__head'),copy=el('div','sc-print-template-version__copy');
    const name=el('strong','',r.display_name||r.name||'قالب چاپ');
    const meta=el('div','sc-list-item__meta',`${kindLabel(r)} · نسخه ${r.version||'—'} · ${r.created_at?L.dateTime(r.created_at):'—'}`);
    copy.append(name,meta);head.append(copy,badge(mode==='active'?'فعال':mode==='pending'?'نسخه ذخیره‌شده':'نسخه قدیمی',mode==='active'?'success':mode==='pending'?'warning':'neutral'));card.append(head);
    if(mode!=='archive'&&r.description)card.append(el('p','sc-muted',r.description));
    const actions=el('div','sc-actions sc-print-template-version__actions'),dest=templateDestination(p,r),current=activeTemplateForKind(p,r.document_kind);
    if(mode!=='archive')actions.append(button('ویرایش به نسخه جدید',()=>openTemplateEditor(r.id),'secondary'));
    if(mode==='pending')actions.append(button('فعال‌سازی این نسخه',()=>activatePrintTemplate(r.id),'primary'));
    if(mode==='archive'){
      if(current&&current.template_key===r.template_key)actions.append(button('بازگردانی نسخه',()=>rollbackPrintTemplate(r),'secondary'));
      else actions.append(button('فعال‌سازی',()=>activatePrintTemplate(r.id),'secondary'));
    }
    actions.append(button('پیش‌نمایش',()=>previewPrintTemplate(r,dest,'pdf'),'secondary'));
    if(mode==='active'){
      if(dest&&Number(dest.active)===1&&dest.operational)actions.append(button('چاپ آزمایشی',()=>printTest(dest.destination_key,Number(r.id)),'secondary'));
      else if(dest){const disabled=button('چاپ آزمایشی',()=>{},'secondary');disabled.disabled=true;disabled.title=dest.readiness_label||'این مقصد آماده چاپ نیست.';actions.append(disabled)}
    }
    card.append(actions);
    if(mode==='archive'){
      const more=el('details','sc-print-template-destructive'),summary=el('summary','','گزینه‌های بیشتر');
      const deleteButton=button('حذف دائمی نسخه',()=>deletePrintTemplate(r),'secondary');
      more.append(summary,deleteButton);card.append(more);
    }
    return card;
  };
  heading('قالب‌های فعال','این نسخه‌ها در عملیات واقعی چاپ استفاده می‌شوند.');
  const activeGroup=el('div','sc-print-template-current');
  for(const kind of ['preparation','customer']){
    const group=active.filter(r=>r.document_kind===kind);
    if(!group.length){const stub=el('div','sc-print-template-empty-kind',`${kind==='preparation'?'آماده‌سازی':'فیش مشتری'}: هنوز قالب فعالی انتخاب نشده است.`);activeGroup.append(stub)}
    else group.forEach(r=>activeGroup.append(renderRow(r,'active')));
  }
  box.append(activeGroup);
  if(pending.length){
    heading('نسخه‌های ذخیره‌شده و فعال‌نشده','این نسخه‌ها ثبت شده‌اند، اما در چاپ واقعی استفاده نمی‌شوند.');
    const pendingGroup=el('div','sc-print-template-pending');pending.forEach(r=>pendingGroup.append(renderRow(r,'pending')));box.append(pendingGroup);
  }
  if(!archived.length)return;
  const archive=el('details','sc-history-archive sc-print-template-archive');archive.open=printTemplateArchiveUi.open;
  const title=el('summary','',`آرشیو نسخه‌های قبلی (${L.integer(archived.length)})`);title.setAttribute('aria-label','باز کردن فهرست نسخه‌های قدیمی قالب چاپ');
  archive.addEventListener('toggle',()=>{printTemplateArchiveUi.open=archive.open});archive.append(title);
  const body=el('div','sc-history-archive__body'),toolbar=el('div','sc-print-template-archive-tools');
  const label=el('label','sc-field'),labelText=el('span','sc-field__label','جست‌وجو در آرشیو'),search=el('input','sc-control');
  search.type='search';search.autocomplete='off';search.value=printTemplateArchiveUi.query;search.placeholder='نام قالب یا شماره نسخه';search.setAttribute('aria-label','جست‌وجو در نسخه‌های آرشیوی');label.append(labelText,search);
  const selectLabel=el('label','sc-field'),selectText=el('span','sc-field__label','نوع فیش'),selector=el('select','sc-control');
  for(const [value,text] of [['all','همه قالب‌ها'],['preparation','آماده‌سازی'],['customer','فیش مشتری']]){
    const option=el('option','',text);option.value=value;selector.append(option)
  }
  selector.value=printTemplateArchiveUi.kind;selector.setAttribute('aria-label','فیلتر آرشیو بر اساس نوع فیش');selectLabel.append(selectText,selector);
  toolbar.append(label,selectLabel);body.append(toolbar);
  const matches=el('div','sc-print-template-archive-rows'),note=el('p','sc-muted sc-print-template-filter-result');
  const updateArchive=()=>{
    matches.replaceChildren();const normalize=v=>(L.canonical?L.canonical(v):String(v??'')).trim().toLocaleLowerCase('fa');const q=normalize(printTemplateArchiveUi.query);
    const filtered=archived.filter(r=>(printTemplateArchiveUi.kind==='all'||r.document_kind===printTemplateArchiveUi.kind)&&[r.display_name,r.version,r.template_key,r.description].some(s=>normalize(s).includes(q)));
    filtered.forEach(r=>matches.append(renderRow(r,'archive')));
    if(!filtered.length)matches.append(el('p','sc-empty','نسخه‌ای مطابق جست‌وجو پیدا نشد.'));
    note.textContent=`${L.integer(filtered.length)} نسخه از ${L.integer(archived.length)} نسخه آرشیوی نمایش داده می‌شود.`;
  };
  search.addEventListener('input',()=>{printTemplateArchiveUi.query=search.value;updateArchive()});
  selector.addEventListener('change',()=>{printTemplateArchiveUi.kind=selector.value;updateArchive()});
  body.append(note,matches);archive.append(body);box.append(archive);updateArchive();
}
async function deletePrintTemplate(row){
 const ok=await SoknaUI.confirm('حذف دائمی قالب چاپ',`نسخه ${row.version} از «${row.display_name}» برای همیشه حذف شود؟ این عملیات برگشت‌پذیر نیست و فقط برای نسخه غیرفعال مجاز است.`);
 if(!ok)return;
 try{await post({action:'print_template_delete',package_id:Number(row.id)});await refresh('نسخه غیرفعال قالب چاپ حذف شد.')}catch(e){sectionState(e.message||'حذف قالب چاپ انجام نشد.',true)}
}
async function importPrintTemplate(file){if(!file)return;if(file.size>65536){sectionState('بسته چاپ باید کمتر از ۶۴ کیلوبایت باشد.',true);$('[data-print-template-file]').value='';return}try{const raw=await file.text();status('در حال وارد کردن قالب چاپ…');const j=await post({action:'print_template_import',package_json:raw});await refresh(j.result.deduplicated?'این نسخه از قبل وجود داشت.':'قالب چاپ ذخیره شد.')}catch(e){sectionState(e.message||'وارد کردن قالب چاپ انجام نشد.',true)}finally{$('[data-print-template-file]').value=''}}
async function installStandardTemplate(kind){try{const j=await post({action:'print_template_standard_install',document_kind:kind});await refresh(j.result.deduplicated?'قالب استاندارد از قبل ثبت شده بود.':'قالب استاندارد سکنا اضافه شد.');activatePrintTab('templates')}catch(e){sectionState(e.message||'افزودن قالب استاندارد انجام نشد.',true)}}
async function activatePrintTemplate(id){try{await post({action:'print_template_activate',package_id:Number(id)});await refresh('قالب چاپ فعال شد.')}catch(e){sectionState(e.message||'فعال‌سازی قالب چاپ انجام نشد.',true)}}
async function rollbackPrintTemplate(row){const ok=await SoknaUI.confirm('بازگردانی نسخه قالب',`نسخه ${row.version} از «${row.display_name}» دوباره فعال شود؟ نسخه فعلی حذف نمی‌شود.`);if(!ok)return;try{await post({action:'print_template_rollback',package_id:Number(row.id)});await refresh('نسخه انتخاب‌شده دوباره فعال شد.')}catch(e){sectionState(e.message||'بازگردانی نسخه قالب انجام نشد.',true)}}
function editorValidation(message=''){const box=$('[data-template-editor-validation]');if(!box)return;box.textContent=message;box.hidden=!message}
function setEditorValue(form,name,value=''){if(form.elements[name])form.elements[name].value=value??''}
function setTriState(form,name,template){if(!form.elements[name])return;form.elements[name].value=Object.prototype.hasOwnProperty.call(template,name)?(template[name]?'1':'0'):''}
function renderTemplateSectionOrder(){const box=$('[data-template-section-order]'),custom=$('[data-template-custom-order]');if(!box||!custom)return;box.replaceChildren();const enabled=custom.checked;box.classList.toggle('is-disabled',!enabled);templateSectionOrder.forEach((key,index)=>{const row=el('div','sc-print-template-section-row'),label=el('label','sc-inline'),check=document.createElement('input');check.type='checkbox';check.checked=templateSectionEnabled.has(key);check.disabled=!enabled;check.addEventListener('change',()=>{if(check.checked)templateSectionEnabled.add(key);else templateSectionEnabled.delete(key);renderTemplateDraftPreview()});label.append(check,document.createTextNode(' '+(templateSectionLabels[key]||key)));const actions=el('div','sc-actions'),up=button('↑',()=>moveTemplateSection(index,-1),'secondary'),down=button('↓',()=>moveTemplateSection(index,1),'secondary');up.setAttribute('aria-label',`انتقال بخش «${templateSectionLabels[key]||key}» به بالا`);down.setAttribute('aria-label',`انتقال بخش «${templateSectionLabels[key]||key}» به پایین`);up.dataset.sectionMove='up';down.dataset.sectionMove='down';up.disabled=!enabled||index===0;down.disabled=!enabled||index===templateSectionOrder.length-1;actions.append(up,down);row.append(label,actions);box.append(row)})}
function moveTemplateSection(index,delta){const next=index+delta;if(next<0||next>=templateSectionOrder.length)return;[templateSectionOrder[index],templateSectionOrder[next]]=[templateSectionOrder[next],templateSectionOrder[index]];renderTemplateSectionOrder();renderTemplateDraftPreview();const direction=delta<0?'up':'down',row=$('[data-template-section-order]')?.children[next];const preferred=row?.querySelector(`[data-section-move="${direction}"]`),fallback=row?.querySelector(`[data-section-move="${direction==='up'?'down':'up'}"]`);const target=preferred&&!preferred.disabled?preferred:fallback;if(target&&!target.disabled)requestAnimationFrame(()=>{if(target.isConnected)target.focus({preventScroll:true})})}
function renderTemplateLabels(contract,values={}){const box=$('[data-template-labels]');box.replaceChildren();(contract.label_fields||[]).forEach(key=>{const label=el('label','sc-field'),span=el('span','sc-field__label',templateLabelLabels[key]||key),input=document.createElement('input');input.className='sc-control';input.name='label_'+key;input.maxLength=80;input.value=values?.[key]??'';label.append(span,input);box.append(label)})}

// Source-based interactive map: a printed value stays read-only; selecting it opens the correct template control.
const previewEditMap={
 title:{font:'title_font_size',field:'header_title',label:'عنوان اصلی'},
 subtitle:{font:'header_subtitle_font_size',field:'header_subtitle',label:'زیرعنوان'},
 order:{font:'meta_font_size',field:'show_order_number',label:'شماره سفارش'},
 time:{font:'meta_font_size',field:'show_time',label:'زمان ثبت'},
 actor:{font:'meta_font_size',field:'show_actor',label:'ثبت‌کننده'},
 section:{field:'show_section_titles',label:'عنوان بخش اقلام'},
 columns:{field:'item_layout',label:'چیدمان ستون‌های اقلام'},
 items:{font:'table_font_size',field:'table_font_size',label:'اندازه نوشته اقلام'},
 note:{font:'notes_font_size',field:'notes_font_size',label:'اندازه یادداشت‌های اقلام'},
 total:{font:'totals_font_size',field:'totals_font_size',label:'اندازه جمع حساب'},
 settlement:{font:'settlement_font_size',field:'show_settlement_label',label:'سطر روش پرداخت'},
 footer:{font:'footer_font_size',field:'footer',label:'متن انتهای فیش'},
 card:{font:'footer_font_size',field:'merchant_card_number',label:'شماره کارت مجموعه'}
};
let selectedPreviewPart='';
function previewFontControl(){
 const target=previewEditMap[selectedPreviewPart],form=$('[data-template-editor-form]');
 const field=target?.font&&form?.elements.namedItem(target.font);
 const node=$('[data-template-live-preview]')?.querySelector(`[data-preview-edit="${selectedPreviewPart}"]`);
 if(!field||!node||!node.style.fontSize)return null;
 const size=Math.round(parseFloat(node.style.fontSize)*2),min=Number(field.getAttribute('min')),max=Number(field.getAttribute('max'));
 return Number.isFinite(size)&&min>0&&max>=min?{field,size,min,max}:null;
}
function renderPreviewSelection(){
 const target=previewEditMap[selectedPreviewPart],panel=$('[data-template-preview-controls]'),hint=$('[data-template-preview-selected]');
 if(!panel||!hint)return;
 hint.textContent=target?'انتخاب: '+target.label:'برای تنظیم، روی نوشته فیش بزنید.';
 panel.hidden=!target;
 const font=previewFontControl(),size=$('[data-template-preview-font]'),edit=$('[data-template-preview-edit-field]');
 size.hidden=!font;
 if(font){$('[data-template-preview-font-value]').textContent=L.integer(font.size);$('[data-template-preview-font-minus]').disabled=font.size<=font.min;$('[data-template-preview-font-plus]').disabled=font.size>=font.max;}
 const label=$('[data-template-editor-form]')?.elements.namedItem(target?.field||'')?.closest('label')?.querySelector('.sc-field__label')?.textContent;
 edit.textContent=target&&['title','subtitle','footer','card'].includes(selectedPreviewPart)?'ویرایش متن':'تنظیم بخش';
 edit.setAttribute('aria-label',label?'تنظیم «'+label+'»':'تنظیم بخش');edit.title=label||'';
}
function stepPreviewFont(delta){
 const font=previewFontControl();if(!font)return;
 const value=Math.max(font.min,Math.min(font.max,font.size+delta));
 const stage=$('[data-template-live-preview]'),before=stage?.querySelector(`[data-preview-edit="${selectedPreviewPart}"]`),offset=before?.getBoundingClientRect().top;
 font.field.value=String(value);font.field.dispatchEvent(new Event('input',{bubbles:true}));
 const after=stage?.querySelector(`[data-preview-edit="${selectedPreviewPart}"]`);
 if(after&&Number.isFinite(offset)&&stage.scrollHeight>stage.clientHeight)stage.scrollTop+=after.getBoundingClientRect().top-offset;
 revealSelectedPreviewPart();
}

function revealSelectedPreviewPart(){
 const stage=$('[data-template-live-preview]'),node=stage?.querySelector(`[data-preview-edit="${selectedPreviewPart}"]`);
 if(!node||stage.scrollHeight<=stage.clientHeight)return;
 const frame=stage.getBoundingClientRect(),r=node.getBoundingClientRect();
 if(r.bottom>frame.bottom-4)stage.scrollTop+=r.bottom-frame.bottom+4;
 else if(r.top<frame.top+4)stage.scrollTop+=r.top-frame.top-4;
}
function markPreviewPart(node,key){
 const target=previewEditMap[key];if(!node||!target)return node;
 node.dataset.previewEdit=key;node.tabIndex=0;node.setAttribute('role','button');
 node.setAttribute('aria-label','ویرایش '+target.label+(key==='items'||key==='note'?'؛ '+node.textContent.trim().slice(0,48):''));node.title='برای ویرایش «'+target.label+'» انتخاب کنید';
 node.classList.add('sc-print-preview-target');
 if(key===selectedPreviewPart)node.classList.add('is-selected');
 return node;
}
function selectPreviewPart(key,focus=true){
 const target=previewEditMap[key],form=$('[data-template-editor-form]');
 if(!target||!form)return false;
 const field=form.elements.namedItem(target.field);
 if(!field||typeof field.focus!=='function')return false;
 selectedPreviewPart=key;
 const group=field.closest('details');if(group)group.open=true;
 const area=$('[data-template-live-preview]');area?.querySelectorAll('[data-preview-edit]').forEach(node=>node.classList.toggle('is-selected',node.dataset.previewEdit===key));
 renderPreviewSelection();
 if(focus){field.scrollIntoView({block:'center',behavior:'auto'});requestAnimationFrame(()=>{if(selectedPreviewPart===key&&field.isConnected)field.focus({preventScroll:true});});}
 return true;
}
function previewPartFromEvent(event){
 const area=$('[data-template-live-preview]');
 const target=event.target?.closest?.('[data-preview-edit]');
 if(!target||!area?.contains(target))return;
 if(event.type==='keydown'&&!['Enter',' '].includes(event.key))return;
 event.preventDefault();
 selectPreviewPart(target.dataset.previewEdit,false);
 revealSelectedPreviewPart();
}
// Numeric fields are displayed in Persian; the draft preview is not a submit event.
function templateNumericText(value){return L.canonical(value).trim().replace(/[\s,٬\u061c\u200e\u200f]/g,'');}
function renderTemplateDraftPreview(){
 const form=$('[data-template-editor-form]'),area=$('[data-template-live-preview]');if(!form||!area||!templateEditorBase)return;
 const f=form.elements,base=templateEditorBase.package?.template||{},design=base.design||{},kind=templateEditorBase.package?.document_kind||'customer';
 const sample=el('div','sc-template-live-paper sc-print-r318-paper');sample.dir='rtl';area.replaceChildren(sample);
 const paper=String($('[data-template-preview-paper]')?.value||'80');sample.dataset.paper=paper;
 const textValue=(key)=>String(f[key]?.value??'');
 const appendSection=(node,section)=>{node.dataset.previewSection=section;sample.append(node);return node};
 const number=(key,defaultValue,min,max)=>{const t=templateNumericText(textValue(key));const n=t!==''?Number(t):Number(base[key]??defaultValue);return Number.isFinite(n)?Math.max(min,Math.min(max,n)):defaultValue};
 const font=number('base_font_size',24,18,42),titleFont=number('title_font_size',32,22,60),itemFont=number('table_font_size',28,24,72);
 const subtitleFont=number('header_subtitle_font_size',Math.max(12,font-6),12,60),noteFont=number('notes_font_size',font-2,14,72);
 const footerFont=number('footer_font_size',font-5,14,72),totalFont=number('totals_font_size',font,14,72),settleFont=number('settlement_font_size',font-3,14,72),metaFont=number('meta_font_size',Math.max(14,font-5),14,72),spacing=number('line_spacing',5,2,20);
 const scale=.5;sample.style.fontSize=(font*scale)+'px';sample.style.lineHeight=(1.22+spacing*.045).toFixed(2);
 sample.style.setProperty('--sc-draft-item-size',itemFont*scale+'px');sample.style.setProperty('--sc-draft-notes-size',noteFont*scale+'px');sample.style.setProperty('--sc-draft-row-gap',Math.max(1,spacing*.35)+'px');
 const setting=(key,fallback)=>textValue(key)||design[key]||fallback;
 const layout=setting('item_layout','columnar'),stationOrder=setting('preparation_station_order','default'),alignment=setting('header_alignment','right');
 const density=setting('density','comfortable'),separator=setting('separator_style','solid');
 sample.classList.toggle('is-compact',density==='compact');sample.classList.toggle('is-dashed',separator==='dashed');sample.classList.toggle('is-minimal',separator==='minimal');sample.classList.toggle('is-two-line',layout==='two-line');sample.classList.toggle('is-single-line',layout==='single-line');
 const visible=(key,otherwise=true)=>{const raw=textValue(key);if(raw==='1')return true;if(raw==='0')return false;return Object.prototype.hasOwnProperty.call(base,key)?base[key]!==false:otherwise};
 const label=(k,fallback)=>textValue('label_'+k).trim()||String(design.labels?.[k]??'')||fallback;
 const titleText=textValue('header_title').trim()||String(snap?.venue_title||'مجموعه').trim()||'مجموعه';
 if(titleText.trim()){const heading=el('h4','sc-print-r318-title',titleText);heading.style.fontSize=(titleFont*scale)+'px';heading.style.textAlign=alignment==='center'?'center':'right';appendSection(markPreviewPart(heading,'title'),kind==='preparation'?'status':'brand')}
 const subtitle=textValue('header_subtitle');if(subtitle.trim()){const sub=el('p','sc-print-r318-subtitle',subtitle);sub.style.fontSize=(subtitleFont*scale)+'px';sub.style.textAlign=alignment==='center'?'center':'right';appendSection(markPreviewPart(sub,'subtitle'),kind==='preparation'?'status':'brand')}
 const line=(a,b,cls='',part='')=>{const node=el('div','sc-template-live-row '+cls);node.append(el('span','',a),el('span','',b));const isMeta=['order','time','actor'].includes(part);if(isMeta)node.style.fontSize=(metaFont*scale)+'px';appendSection(part?markPreviewPart(node,part):node,isMeta?'meta':part==='total'?'summary':part==='settlement'?'settlement':'items');return node};
 if(visible('show_order_number'))line('سفارش','۱۲۳','sc-template-live-meta','order');if(visible('show_time'))line('زمان','۱۲:۳۰','sc-template-live-meta','time');if(visible('show_actor'))line('ثبت‌کننده','پرسنل','sc-template-live-meta','actor');
 const money=kind==='customer'&&visible('show_prices',true);
 let rows=kind==='preparation'?[{name:'چای ساده',station:'hot_bar',qty:'۲',note:'کم‌رنگ',i:0},{name:'پیتزا',station:'kitchen',qty:'۱',note:'بدون پیاز',i:1},{name:'لیموناد',station:'cold_bar',qty:'۱',note:'',i:2}]:[{name:'قهوه دمی',qty:'۱',price:'۱۵۰٬۰۰۰',line:'۱۵۰٬۰۰۰',note:'',i:0},{name:'چای',qty:'۲',price:'۱۰۰٬۰۰۰',line:'۲۰۰٬۰۰۰',note:'',i:1}];
 if(kind==='preparation'&&['bar_first','kitchen_first'].includes(stationOrder)){
   const group=(x)=>x.station==='kitchen'?0:['bar','hot_bar','cold_bar'].includes(x.station)?1:2;
   rows=rows.slice().sort((a,b)=>{const A=group(a),B=group(b);if(stationOrder==='bar_first'){const rank=v=>v===1?0:v===0?1:2;return rank(A)-rank(B)||a.i-b.i}return A-B||a.i-b.i});
 }
 if(visible('show_section_titles')){const h=el('h5','sc-print-r318-items-heading',kind==='preparation'?'اقلام آماده‌سازی':'اقلام فیش');appendSection(markPreviewPart(h,'section'),'items')}
 const noteVisible=true; // Item notes belong to the item; section_order.notes only controls order-level notes.
 const three=kind==='preparation'&&layout==='columnar-notes'&&paper==='80';
 const column=kind==='preparation'&&['columnar','columnar-compact','columnar-notes','responsive-receipt'].includes(layout);
 if(column){const header=el('div','sc-print-r318-columns'+(three?' is-three':''));header.append(el('strong','','شرح'),el('strong','','تعداد'));if(three)header.append(el('strong','','یادداشت'));appendSection(markPreviewPart(header,'columns'),'items')}
 for(const r of rows){
   if(column){const row=el('div','sc-print-r318-columns sc-print-r318-item'+(three?' is-three':''));row.style.fontSize=(itemFont*scale)+'px';row.append(el('span','',r.name),el('span','',r.qty));if(three){const n=el('span','sc-template-live-note',r.note);n.style.fontSize=(noteFont*scale)+'px';row.append(markPreviewPart(n,'note'))}appendSection(markPreviewPart(row,'items'),'items')}
   else{const compact=layout==='single-line';const title=compact?(r.qty+' × '+r.name):r.name;const amount=compact?(money?((r.line||r.price)+' تومان'):''):(r.qty+' ×'+(money?' · '+r.price:''));const row=line(title,amount,'sc-print-r318-item','items');row.style.fontSize=(itemFont*scale)+'px'}
   if(r.note&&!three&&noteVisible){const noteText=kind==='preparation'?`${r.name}: ${r.note}`:r.note;const n=el('p','sc-template-live-note',noteText);n.style.fontSize=(noteFont*scale)+'px';appendSection(markPreviewPart(n,'note'),'items')}
 }
 if(kind==='customer'){
   const totals=line(label('total','جمع حساب'),'۳۵۰٬۰۰۰ تومان','sc-template-live-total','total');totals.style.fontSize=(totalFont*scale)+'px';
   if(visible('show_settlement_label')){const x=line(label('settlement','روش پرداخت'),'کارت‌خوان','sc-template-live-settle','settlement');x.style.fontSize=(settleFont*scale)+'px'}
 }
 const merchantCard=textValue('merchant_card_number').replace(/[^0-9۰-۹٠-٩]/g,'');if(kind==='customer'&&merchantCard.length===16){const grouped=merchantCard.match(/.{1,4}/g)?.join(' ')||merchantCard;const cardLine=el('p','sc-template-live-footer',label('payment_card','شماره کارت مجموعه')+': '+grouped);cardLine.style.fontSize=(footerFont*scale)+'px';appendSection(markPreviewPart(cardLine,'card'),'footer')}
 const footer=textValue('footer');if(footer.trim()){const foot=el('p','sc-template-live-footer',footer);foot.style.fontSize=(footerFont*scale)+'px';appendSection(markPreviewPart(foot,'footer'),'footer')}
 // The sample is intentionally approximate, but it must reflect the selected
 // section order and disabled sections instead of always showing fixed order.
 if($('[data-template-custom-order]')?.checked){
   const groups=new Map();for(const node of [...sample.children]){const section=node.dataset.previewSection||'items';if(!groups.has(section))groups.set(section,[]);groups.get(section).push(node)}
   const ordered=[];const required=new Set(kind==='preparation'?['status','items']:['brand','items','summary']);for(const section of templateSectionOrder){if(templateSectionEnabled.has(section)||required.has(section))ordered.push(...(groups.get(section)||[]))}for(const section of required){if(!templateSectionOrder.includes(section))ordered.push(...(groups.get(section)||[]))}
   sample.replaceChildren(...ordered);
 }
 if(selectedPreviewPart&&!sample.querySelector(`[data-preview-edit="${selectedPreviewPart}"]`))selectedPreviewPart='';
 renderPreviewSelection();
}

function fillTemplateEditor(details){templateEditorBase=structuredClone(details);selectedPreviewPart='';const selection=$('[data-template-preview-selected]');if(selection)selection.textContent='بخشی انتخاب نشده است.';const form=$('[data-template-editor-form]'),pkg=details.package||{},template=pkg.template||{},design=template.design||{},contract=details.contract||{};form.reset();editorValidation();setEditorValue(form,'name',pkg.name||'');setEditorValue(form,'version',details.suggested_version||'');setEditorValue(form,'description',pkg.description||'');$('[data-template-kind]').value=pkg.document_kind==='preparation'?'آماده‌سازی':'فیش مشتری';for(const key of ['base_font_size','title_font_size','header_subtitle_font_size','table_font_size','notes_font_size','footer_font_size','totals_font_size','settlement_font_size','meta_font_size','line_spacing','margin'])setEditorValue(form,key,Object.prototype.hasOwnProperty.call(template,key)?template[key]:'');for(const key of ['show_actor','show_time','show_order_number','show_section_titles','show_prices','show_settlement_label'])setTriState(form,key,template);for(const key of ['header_title','header_subtitle','footer','merchant_card_number'])setEditorValue(form,key,Object.prototype.hasOwnProperty.call(template,key)?template[key]:'');for(const key of ['density','header_alignment','separator_style','item_layout','preparation_station_order'])setEditorValue(form,key,Object.prototype.hasOwnProperty.call(design,key)?design[key]:'');const allowed=[...(contract.sections?.[pkg.document_kind]||[])],saved=Array.isArray(design.section_order)?design.section_order:[];templateSectionOrder=[...saved,...allowed.filter(x=>!saved.includes(x))];templateSectionEnabled=new Set(saved.length?saved:allowed);$('[data-template-custom-order]').checked=saved.length>0;renderTemplateSectionOrder();renderTemplateLabels(contract,design.labels||{});root.querySelectorAll('[data-template-preparation-field]').forEach(x=>x.hidden=pkg.document_kind!=='preparation');root.querySelectorAll('[data-template-customer-field]').forEach(x=>x.hidden=pkg.document_kind==='preparation');$('[data-template-editor-context]').textContent=`مبنا: ${pkg.name||'قالب'} · نسخه ${pkg.version||'—'} · ذخیره فقط نسخه جدید می‌سازد.`;renderTemplateDraftPreview()}
let templateEditorGeneration=0;async function openTemplateEditor(id){const seq=++templateEditorGeneration;try{status('در حال دریافت نسخه قالب…');const j=await request(`${api}?action=print_template_details&package_id=${encodeURIComponent(Number(id))}`);if(seq!==templateEditorGeneration)return;if(!j.result||Number(j.result.package_id)!==Number(id))throw new Error('هویت نسخه قالب با انتخاب شما مطابقت ندارد.');fillTemplateEditor(j.result);{const d=$('[data-dialog="template-editor"]');if(!window.SoknaUI?.showDialog?.(d,{focusTitle:true}))d?.showModal?.()};status('')}catch(e){if(seq!==templateEditorGeneration)return;sectionState(e.message||'جزئیات قالب چاپ دریافت نشد.',true);status('')}}
function buildTemplateEditorPackage(){const form=$('[data-template-editor-form]'),template={},design={};for(const key of ['base_font_size','title_font_size','header_subtitle_font_size','table_font_size','notes_font_size','footer_font_size','totals_font_size','settlement_font_size','meta_font_size','line_spacing','margin']){const value=templateNumericText(form.elements[key]?.value??'');if(value!==''){if(!/^[0-9]+$/.test(value))throw new Error('مقدار عددی قالب معتبر نیست.');const number=Number(value);if(!Number.isSafeInteger(number))throw new Error('مقدار عددی قالب معتبر نیست.');template[key]=number}}for(const key of ['show_actor','show_time','show_order_number','show_section_titles','show_prices','show_settlement_label']){const value=String(form.elements[key]?.value??'');if(value!=='')template[key]=value==='1'}for(const key of ['header_title','header_subtitle','footer'])template[key]=String(form.elements[key]?.value??'');if(templateEditorBase?.package?.document_kind==='customer')template.merchant_card_number=String(form.elements.merchant_card_number?.value??'');for(const key of ['density','header_alignment','separator_style','item_layout','preparation_station_order']){const value=String(form.elements[key]?.value||'');if(value!=='')design[key]=value}if($('[data-template-custom-order]').checked){const order=templateSectionOrder.filter(key=>templateSectionEnabled.has(key));if(!order.length)throw new Error('برای ترتیب سفارشی حداقل یک بخش را فعال نگه دار.');design.section_order=order}const labels={};for(const key of templateEditorBase?.contract?.label_fields||[]){const value=String(form.elements['label_'+key]?.value||'').trim();if(value!=='')labels[key]=value}if(Object.keys(labels).length)design.labels=labels;if(Object.keys(design).length)template.design=design;return{name:String(form.elements.name.value||'').trim(),version:String(form.elements.version.value||'').trim(),description:String(form.elements.description.value||'').trim(),template}}
async function saveTemplateVersion(e){e.preventDefault();const form=e.currentTarget;if(!(e.submitter instanceof HTMLButtonElement)||e.submitter.value!=='submit'){form.closest('dialog').close();return}if(!form.reportValidity())return;editorValidation();let packageData;try{packageData=buildTemplateEditorPackage()}catch(err){editorValidation(err.message||'تنظیمات قالب کامل نیست.');return}await SoknaUI.busy(form,async()=>{try{const j=await post({action:'print_template_version_save',base_package_id:Number(templateEditorBase?.package_id||0),package:packageData});form.closest('dialog').close();await refresh(j.result.deduplicated?'همین نسخه قبلاً ثبت شده است؛ قالب فعال تغییر نکرد.':'نسخه جدید ذخیره شد اما هنوز فعال نیست؛ پس از بررسی پیش‌نمایش، آن را فعال کن.');activatePrintTab('templates')}catch(err){editorValidation(err.message||'ذخیره نسخه جدید قالب انجام نشد.')}})}
let previewContext=null,previewBlobUrl='',previewGeneration=0;
function clearPreviewArtifact(){const frame=$('[data-preview-pdf]'),img=$('[data-preview-image]');if(previewBlobUrl){URL.revokeObjectURL(previewBlobUrl);previewBlobUrl=''}if(frame){frame.hidden=true;frame.removeAttribute('src')}if(img){img.hidden=true;img.removeAttribute('src')}}
function base64BlobUrl(base64,type){const raw=atob(base64),bytes=new Uint8Array(raw.length);for(let i=0;i<raw.length;i++)bytes[i]=raw.charCodeAt(i);return URL.createObjectURL(new Blob([bytes],{type}))}
function legacyPreviewCapabilities(){return{negotiated:false,preview_formats:['png'],preview_default_format:'png'}}
async function bridgePreviewCapabilities(b){const fallback=legacyPreviewCapabilities();let response;try{response=await fetch(`http://127.0.0.1:${Number(b.port)}/v1/capabilities`,{method:'POST',headers:{'Content-Type':'application/json','X-Sokna-Bridge-Pairing':b.pairing_id},body:JSON.stringify({type:'print.capabilities',protocol_version:1})})}catch{throw new Error('ارتباط با سرویس محلی پیش‌نمایش چاپ برقرار نشد.')}if(response.status===404||response.status===405)return fallback;let data={};try{data=await response.json()}catch{}if(!response.ok||data.success!==true)throw new Error('امکانات پیش‌نمایش سرویس چاپ قابل دریافت نیست.');const formats=Array.isArray(data.preview_formats)?data.preview_formats.filter(x=>x==='png'||x==='pdf'):[];if(!formats.includes('png'))formats.unshift('png');return{negotiated:true,preview_formats:[...new Set(formats)],preview_default_format:data.preview_default_format==='pdf'&&formats.includes('pdf')?'pdf':'png'}}
function applyPreviewCapabilityUi(caps,requested,detail){const formats=caps.preview_formats||['png'];root.querySelectorAll('[data-preview-format]').forEach(b=>{const f=String(b.dataset.previewFormat||'png'),supported=formats.includes(f);b.disabled=!supported;b.setAttribute('aria-disabled',String(!supported));b.title=supported?'':(f==='pdf'?'پیش‌نمایش PDF روی سرویس چاپ این دستگاه در دسترس نیست.':'این فرمت توسط سرویس چاپ این دستگاه پشتیبانی نمی‌شود.')});const effective=formats.includes(requested)?requested:(formats.includes(caps.preview_default_format)?caps.preview_default_format:'png');root.querySelectorAll('[data-preview-format]').forEach(b=>b.setAttribute('aria-pressed',String(b.dataset.previewFormat===effective)));if(requested==='pdf'&&effective!=='pdf'&&detail)detail.textContent=caps.negotiated?'سرویس چاپ این دستگاه پیش‌نمایش PDF ندارد؛ پیش‌نمایش تصویری همان قالب چاپ نمایش داده می‌شود.':'سرویس چاپ این دستگاه از نسخه قدیمی پیش‌نمایش استفاده می‌کند؛ PDF غیرفعال است و پیش‌نمایش تصویری نمایش داده می‌شود.';return effective}
async function previewPrintTemplate(row,dest=null,format='pdf',draftPackage=null){const dialog=$('[data-dialog="preview"]'),img=$('[data-preview-image]'),frame=$('[data-preview-pdf]'),empty=$('[data-preview-empty]'),detail=$('[data-preview-detail]'),generation=++previewGeneration;previewContext={row,dest,draftPackage};clearPreviewArtifact();empty.hidden=false;empty.textContent=format==='pdf'?'در حال بررسی قابلیت PDF و ساخت پیش‌نمایش…':'در حال ساخت پیش‌نمایش تصویری…';$('[data-preview-meta]').textContent=`${row.display_name} · ${dest?.label||'پروفایل استاندارد ۸۰mm'}`;if(detail)detail.textContent='';if(!dialog.open&&!window.SoknaUI?.showDialog?.(dialog,{focusTitle:true}))dialog.showModal();try{const j=await post(draftPackage?{action:'print_template_draft_preview',base_package_id:Number(templateEditorBase?.package_id||0),package:draftPackage,destination_key:dest?.destination_key||'',output_format:format}:{action:'print_template_preview',package_id:Number(row.id),destination_key:dest?.destination_key||'',output_format:format});if(generation!==previewGeneration||!dialog.open)return;const r=j.result,b=r.bridge;if(b.origin&&b.origin!==location.origin)throw new Error('پیش‌نمایش روی این دستگاه در دسترس نیست.');const caps=await bridgePreviewCapabilities(b);if(generation!==previewGeneration||!dialog.open)return;const effective=applyPreviewCapabilityUi(caps,format,detail);r.preview.output_format=effective;empty.textContent=effective==='pdf'?'در حال ساخت PDF با قالب واقعی چاپ…':'در حال ساخت پیش‌نمایش تصویری…';const response=await fetch(`http://127.0.0.1:${Number(b.port)}/v1/preview`,{method:'POST',headers:{'Content-Type':'application/json','X-Sokna-Bridge-Pairing':b.pairing_id},body:JSON.stringify(r.preview)});let data={};try{data=await response.json()}catch{}if(generation!==previewGeneration||!dialog.open)return;if(!response.ok||data.success!==true)throw new Error('پیش‌نمایش ساخته نشد.');if(effective==='pdf'&&data.pdf_base64){previewBlobUrl=base64BlobUrl(data.pdf_base64,'application/pdf');frame.src=previewBlobUrl;frame.hidden=false}else if(data.image_base64){img.src='data:image/png;base64,'+data.image_base64;img.hidden=false;if(effective==='pdf'&&detail)detail.textContent='سرویس چاپ به‌جای PDF تصویر برگرداند؛ همان پیش‌نمایش تصویری نمایش داده شد.'}else throw new Error(effective==='pdf'?'PDF پیش‌نمایش دریافت نشد.':'تصویر پیش‌نمایش دریافت نشد.');empty.hidden=true;$('[data-preview-meta]').textContent=`${row.display_name} · ${r.profile_label||dest?.label||'پروفایل استاندارد ۸۰mm'}`;if(detail&&!detail.textContent)detail.textContent=`موتور چاپ ${data.renderer_version||'—'} · ${data.font_family||'—'} · ${(data.output_format||effective).toUpperCase()} · شناسه ${(data.pdf_sha256||data.png_sha256||'').slice(0,12)}…`}catch(e){if(generation!==previewGeneration||!dialog.open)return;clearPreviewArtifact();empty.textContent=e.message||'پیش‌نمایش ساخته نشد.';empty.hidden=false}}


function selectedAgent(kind='primary'){const selector=kind==='fallback'?'[data-fallback-agent-select]':'[data-agent-select]',id=Number($(selector)?.value||0);return snap?.agents?.find(a=>Number(a.id)===id)||null}
function renderPrinterOptions(current='',kind='primary',chooseDefault=true){const fallback=kind==='fallback',select=$(fallback?'[data-fallback-printer-select]':'[data-printer-select]'),help=$(fallback?'[data-fallback-printer-help]':'[data-printer-help]'),agent=selectedAgent(kind),agentHelp=$(fallback?'[data-print-fallback-choice]':'[data-print-agent-choice]');if(agentHelp)agentHelp.textContent=agent?`${agent.name} · شناسه ${L.integer(agent.id)} · نسخه ${agent.agent_version||'—'}`:'';if(!select)return;select.replaceChildren();{const none=document.createElement('option');none.value='';none.textContent=fallback?'بدون چاپگر پشتیبان':'انتخاب چاپگر…';select.append(none)}const printers=Array.isArray(agent?.printers)?agent.printers:[];if(!printers.length){if(!fallback){select.replaceChildren();const o=document.createElement('option');o.value='';o.textContent=agent?'هیچ چاپگری از این دستگاه گزارش نشده است':'ابتدا دستگاه چاپ را انتخاب کن';select.append(o)}select.disabled=!fallback;if(help)help.textContent=agent?'سرویس چاپ باید ابتدا وضعیت و فهرست چاپگرهای ویندوز را دریافت کند.':(fallback?'مسیر پشتیبان اختیاری است.':'ابتدا دستگاه چاپ را انتخاب کن.');return}select.disabled=false;const exists=printers.some(p=>String(p.name||'').toLowerCase()===String(current||'').toLowerCase());if(current&&!exists){const old=document.createElement('option');old.value=current;old.textContent=`${current} — گزارش نشده؛ یک چاپگر واقعی انتخاب کن`;old.disabled=true;old.selected=true;select.append(old)}printers.forEach(p=>{const o=document.createElement('option');o.value=String(p.name||'');o.textContent=`${p.name} — ${p.readiness_label||'نامشخص'}`;o.disabled=!p.automation_capable;if(String(p.name||'').toLowerCase()===String(current||'').toLowerCase())o.selected=true;select.append(o)});if(!select.value&&!fallback&&chooseDefault){const first=[...select.options].find(o=>!o.disabled&&o.value);if(first)select.value=first.value}const chosen=printers.find(p=>String(p.name||'')===select.value);if(help)help.textContent=chosen?`${chosen.name} · ${chosen.readiness_label} · ${printerMeta(chosen)}`:(fallback?'مسیر پشتیبان فقط هنگام خرابی مسیر اصلی استفاده می‌شود.':'چاپگر واقعی را از فهرست انتخاب کن.')}
function openDestination(d){const dialog=$('[data-dialog="destination"]'),form=$('[data-form="destination"]');form.elements.destination_key.value=d.destination_key;form.elements.agent_id.value=d.agent_id||'';form.elements.fallback_agent_id.value=d.fallback_agent_id||'';form.elements.copies.value=d.copies||1;form.elements.paper_width_mm.value=d.paper_width_mm||80;form.elements.printable_width_mm.value=d.printable_width_mm||72.1;form.elements.required_for_operation.checked=Number(d.required_for_operation)===1;form.elements.active.checked=Number(d.active)===1;$('[data-destination-label]').textContent=`${d.label}${d.readiness_label?` · ${d.readiness_label}`:''}`;renderPrinterOptions(d.windows_queue_name||'','primary');renderPrinterOptions(d.fallback_windows_queue_name||'','fallback');if(!window.SoknaUI?.showDialog?.(dialog,{focusTitle:true}))dialog.showModal()}

// Advisory wake for test jobs only. Durable queue is authoritative, polling stays the fallback.
async function wakePrintTestAgent(key,jobId){
 try{
  if(!Number.isSafeInteger(jobId)||jobId<1)return false;
  const dest=(snap?.destinations||[]).find(d=>d.destination_key===key);
  const agentId=Number(dest?.agent_id||0);
  if(!Number.isSafeInteger(agentId)||agentId<1)return false;
  const bridge=await pdfTestBridge(agentId),port=Number(bridge.port);
  if(!Number.isInteger(port)||port<1||port>65535||!bridge.pairing_id)return false;
  const wake={type:'print.wake',protocol_version:1,request_id:'test-wake-'+crypto.randomUUID(),job_ids:[jobId],expires_at:new Date(Date.now()+30000).toISOString()};
  const response=await fetch(`http://127.0.0.1:${port}/v1/wake`,{method:'POST',headers:{'Content-Type':'application/json','X-Sokna-Bridge-Pairing':bridge.pairing_id},body:JSON.stringify(wake),signal:AbortSignal.timeout(1500)});
  if(!response.ok)return false;
  const data=await response.json().catch(()=>null);
  return data?.success===true&&data?.accepted===true;
 }catch{return false}
}
async function printTest(key,packageId=null){if(printTestBusy)return;printTestBusy=true;try{const target={destination_key:String(key),package_id:packageId?Number(packageId):null};let pending=null;try{const raw=sessionStorage.getItem(PRINT_TEST_PENDING);if(raw)pending=JSON.parse(raw)}catch{throw new Error('حافظه پیگیری چاپ در دسترس نیست؛ چاپ آزمایشی متوقف شد.')}if(pending){if(pending.destination_key!==target.destination_key||pending.package_id!==target.package_id||!/^webtest-[a-f0-9]{32}$/.test(String(pending.request_id)))throw new Error('یک تست چاپ تعیین‌تکلیف‌نشده وجود دارد؛ ابتدا همان مقصد و قالب را بررسی کنید.');if(!await SoknaUI.confirm('پیگیری همان تست','نتیجه ثبت قبلی تأیید نشده است. فقط همان شناسه درخواست دوباره بررسی شود؟'))return;}else{pending={...target,request_id:'webtest-'+crypto.randomUUID().replaceAll('-','')};sessionStorage.setItem(PRINT_TEST_PENDING,JSON.stringify(pending));if(sessionStorage.getItem(PRINT_TEST_PENDING)!==JSON.stringify(pending))throw new Error('ثبت شناسه تست ممکن نشد.');}status('در حال بررسی مسیر چاپ آزمایشی…');const j=await post({action:'print_test',destination_key:pending.destination_key,request_id:pending.request_id,...(pending.package_id?{package_id:pending.package_id}:{})});const id=Number(j.result?.job_id||0);if(!Number.isSafeInteger(id)||id<1)throw new Error('رسید کار چاپ معتبر نیست.');sessionStorage.removeItem(PRINT_TEST_PENDING);if(j.result.duplicate!==true)void wakePrintTestAgent(key,id);status('درخواست آزمایشی ثبت شد؛ وضعیت سرویس چاپ را بررسی می‌کنیم.');await waitForJob(id)}catch(e){sectionState(e.message||'نتیجه چاپ آزمایشی نامعلوم است؛ همان درخواست را پیگیری کنید.',true);status('')}finally{printTestBusy=false}}
async function waitForJob(jobId){for(let i=0;i<8;i++){await sleep(i===0?500:1200);const detail=await request(`${api}?action=print_job&id=${encodeURIComponent(jobId)}`);const job=detail.result;if(!job||Number(job.id)!==Number(jobId))throw new Error('رسید پیگیری چاپ معتبر نیست.');status(`چاپ آزمایشی: ${printStatusLabel(job.status)} — ${jobDetail(job)}`);if(job.status==='submitted'){status('چاپ به صف ویندوز تحویل شد؛ خروج کاغذ را روی چاپگر بررسی کن.');return}if(['failed','blocked','unknown','recovery_hold','cancelled'].includes(job.status)){sectionState(jobDetail(job),true);return}}sectionState('نتیجه چاپ هنوز تأیید نشده است؛ برای جلوگیری از چاپ تکراری ابتدا همان کار را در صف بررسی کن.',true)}
async function cancelPrintJob(j){
 if(!['pending','failed','blocked'].includes(j.status)){sectionState('وضعیت این چاپ تغییر کرده است؛ قبل از تصمیم دوباره تازه‌سازی کن.',true);return}
 const ok=await SoknaUI.confirm('لغو درخواست چاپ',`چاپ ${printJobTypeLabel(j.job_type)} برای ${j.destination_label||j.destination_key} لغو شود؟ این اقدام فقط تا قبل از تحویل قطعی به دستگاه مجاز است.`,true);
 if(!ok)return;
 try{await post({action:'print_job_control',job_id:Number(j.id),job_action:'cancel',reason:'لغو توسط مدیر قبل از چاپ'});await refresh('درخواست چاپ لغو شد و دیگر در صف ارسال نیست.')}catch(e){sectionState(e.message||'لغو انجام نشد؛ وضعیت چاپ ممکن است تغییر کرده باشد.',true);await refresh()}
}
async function managePrintJob(j){const options=[];if(['failed','blocked'].includes(j.status))options.push({label:'تلاش دوباره',value:'retry'});options.push({label:'انتقال به مقصد دیگر',value:'reroute'});const action=await SoknaUI.choose('رسیدگی به کار چاپ',options,{message:'فقط کارهایی که هنوز وارد مرحله مبهم چاپ نشده‌اند از این مسیر تغییر می‌کنند.'});if(!action)return;let destination_key=null;if(action==='reroute'){const choices=(snap?.destinations||[]).filter(d=>d.operational&&d.destination_key!==j.destination_key).map(d=>({label:`${d.label} — ${d.readiness_label||'آماده'}`,value:d.destination_key}));if(!choices.length){toast('مقصد آمادهٔ دیگری برای انتقال این چاپ وجود ندارد.','warning','انتقال چاپ');return}destination_key=await SoknaUI.choose('مقصد جدید چاپ',choices);if(!destination_key)return}const reason=await SoknaUI.prompt('دلیل اقدام',{label:'توضیح'});if(!reason)return;try{await post({action:'print_job_control',job_id:Number(j.id),job_action:action,reason,destination_key});await refresh(action==='cancel'?'کار چاپ لغو شد.':action==='reroute'?'کار چاپ به مقصد جدید منتقل شد.':'کار چاپ دوباره در صف قرار گرفت.')}catch(e){toast(e.message||'رسیدگی به کار چاپ انجام نشد.','danger','رسیدگی به چاپ')}}

async function resolvePrint(j){const resolution=await SoknaUI.choose('تعیین وضعیت چاپ',[{label:'ارسال دوباره',value:'retry'},{label:'تحویل‌شده در نظر بگیر',value:'submitted'},{label:'لغو',value:'cancelled',kind:'danger'}],{message:'برای جلوگیری از چاپ تکراری، وضعیت واقعی چاپگر را بررسی کن و بعد تصمیم بگیر.'});if(!resolution)return;const reason=await SoknaUI.prompt('توضیح تصمیم',{label:'دلیل'});if(!reason)return;try{await post({action:'print_resolve',job_id:Number(j.id),resolution,reason});await refresh('وضعیت چاپ ثبت شد.')}catch(e){sectionState(e.message||'ثبت وضعیت چاپ انجام نشد.',true)}}
async function refresh(done=''){const seq=++printingReadSeq;root.setAttribute('aria-busy','true');status('');try{const j=await request(api);if(seq!==printingReadSeq)return;if(j.error||!validPrintingSnapshot(j.snapshot)){invalidatePrintingRead(j.error?.message||'پاسخ وضعیت چاپ کامل نیست.');if(done)status(done+' · بازخوانی وضعیت نیازمند بررسی است.');return}printingReadValid=true;snap=j.snapshot;const restore=window.SoknaUI?.captureScroll?.(root);renderPrinting();restore?.();if(done)status(done)}catch(e){if(seq!==printingReadSeq)return;invalidatePrintingRead('اطلاعات چاپ دریافت نشد؛ دوباره تازه‌سازی کن.');status((done?done+' · ':'')+(e.message||'دریافت اطلاعات چاپ انجام نشد.'))}finally{if(seq===printingReadSeq)root.removeAttribute('aria-busy')}}

$('[data-refresh]').addEventListener('click',()=>refresh());
$('[data-print-queue-more]')?.addEventListener('click',()=>{printQueueExpanded=!printQueueExpanded;if(printingReadValid&&snap)renderJobs(snap)});
root.querySelectorAll('[data-print-quick]').forEach(input=>input.addEventListener('change',()=>saveQuickPreference(input)));
$('[data-pdf-test-load]')?.addEventListener('click',()=>loadPdfTestConfig());
$('[data-pdf-test-save]')?.addEventListener('click',()=>savePdfTestConfig());
$('[data-pdf-test-agent]')?.addEventListener('change',()=>loadPdfTestConfig());
$('[data-print-template-file]').addEventListener('change',e=>importPrintTemplate(e.target.files?.[0]||null));
root.querySelectorAll('[data-install-standard]').forEach(b=>b.addEventListener('click',()=>installStandardTemplate(String(b.dataset.installStandard||''))));
$('[data-template-custom-order]')?.addEventListener('change',()=>{if($('[data-template-custom-order]').checked&&!templateSectionEnabled.size)templateSectionEnabled=new Set(templateSectionOrder);renderTemplateSectionOrder();renderTemplateDraftPreview()});
$('[data-template-editor-reset]')?.addEventListener('click',()=>{if(templateEditorBase)fillTemplateEditor(templateEditorBase)});
$('[data-template-preview-paper]')?.addEventListener('change',renderTemplateDraftPreview);
$('[data-template-preview-font-minus]')?.addEventListener('click',()=>stepPreviewFont(-1));
$('[data-template-preview-font-plus]')?.addEventListener('click',()=>stepPreviewFont(1));
$('[data-template-preview-edit-field]')?.addEventListener('click',()=>selectPreviewPart(selectedPreviewPart));
$('[data-template-live-preview]')?.addEventListener('pointerdown',event=>{if(event.target?.closest?.('[data-preview-edit]'))event.preventDefault()});
$('[data-template-live-preview]')?.addEventListener('click',previewPartFromEvent);
$('[data-template-live-preview]')?.addEventListener('keydown',previewPartFromEvent);
$('[data-dialog="template-editor"]')?.addEventListener('close',()=>{++templateEditorGeneration});
$('[data-template-editor-form]')?.addEventListener('focusin',event=>{
 const name=event.target?.name;
 const found=Object.entries(previewEditMap).find(([key,value])=>key===selectedPreviewPart&&(value.field===name||value.font===name))||Object.entries(previewEditMap).find(([key,value])=>value.field===name||value.font===name);
 if(found)selectPreviewPart(found[0],false);
});$('[data-template-editor-form]')?.addEventListener('submit',saveTemplateVersion);$('[data-template-editor-form]')?.addEventListener('input',renderTemplateDraftPreview);$('[data-template-editor-form]')?.addEventListener('change',renderTemplateDraftPreview);
$('[data-preview-close]').addEventListener('click',()=>{++previewGeneration;previewContext=null;clearPreviewArtifact();$('[data-dialog="preview"]').close()});
$('[data-dialog="preview"]').addEventListener('close',()=>{++previewGeneration;previewContext=null;clearPreviewArtifact()});
$('[data-template-draft-preview]')?.addEventListener('click',()=>{try{if(!templateEditorBase||!$('[data-template-editor-form]').reportValidity())return;const draft=buildTemplateEditorPackage();previewPrintTemplate({id:templateEditorBase.package_id,display_name:draft.name+' — پیش‌نویس'},null,'pdf',draft)}catch(err){editorValidation(err.message||'پیش‌نویس معتبر نیست.')}});
root.querySelectorAll('[data-preview-format]').forEach(b=>b.addEventListener('click',()=>{if(previewContext)previewPrintTemplate(previewContext.row,previewContext.dest,String(b.dataset.previewFormat||'pdf'),previewContext.draftPackage)}));
$('[data-agent-select]').addEventListener('change',()=>renderPrinterOptions('','primary'));$('[data-fallback-agent-select]').addEventListener('change',()=>renderPrinterOptions('','fallback'));
$('[data-printer-select]').addEventListener('change',()=>renderPrinterOptions($('[data-printer-select]').value));
$('[data-fallback-printer-select]').addEventListener('change',()=>renderPrinterOptions($('[data-fallback-printer-select]').value,'fallback'));
const form=$('[data-form="destination"]');form.addEventListener('submit',async e=>{e.preventDefault();await SoknaUI.busy(e.currentTarget,async()=>{if(!(e.submitter instanceof HTMLButtonElement)||e.submitter.value!=='submit'){form.closest('dialog').close();return}const d=Object.fromEntries(new FormData(form).entries());if(form.elements.active.checked&&(!selectedAgent('primary')||!d.windows_queue_name||form.elements.windows_queue_name.selectedOptions[0]?.disabled)){sectionState('برای فعال‌کردن مقصد، دستگاه و چاپگر گزارش‌شده معتبر انتخاب کن.',true);return}if(form.elements.fallback_agent_id.value&&(!selectedAgent('fallback')||!d.fallback_windows_queue_name||form.elements.fallback_windows_queue_name.selectedOptions[0]?.disabled)){sectionState('مسیر پشتیبان دیگر معتبر نیست؛ دوباره انتخاب کن یا آن را صریحاً حذف کن.',true);return}if(d.fallback_agent_id&&d.fallback_agent_id===d.agent_id){sectionState('دستگاه پشتیبان باید با دستگاه اصلی متفاوت باشد.',true);return}try{await post({action:'print_destination_configure',...d,active:form.elements.active.checked,required_for_operation:form.elements.required_for_operation.checked});form.closest('dialog').close();await refresh('مقصد چاپ ذخیره شد.')}catch(err){sectionState(err.message||'ذخیره مقصد چاپ انجام نشد.',true)}})});
refresh();
})();
