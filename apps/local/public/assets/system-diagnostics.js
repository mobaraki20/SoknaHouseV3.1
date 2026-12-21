(()=>{'use strict';
const root=document.querySelector('[data-system-workspace]');if(!root)return;
const $=s=>root.querySelector(s),$$=s=>[...root.querySelectorAll(s)],appPath=v=>(window.SoknaURL?.path?window.SoknaURL.path(v):v),api=root.dataset.api,csrf=root.dataset.csrf,L=window.SoknaLocale||{integer:v=>new Intl.NumberFormat('fa-IR').format(Number(v||0)),date:v=>'—',time:v=>'—',dateTime:v=>'—',instantDateTime:v=>'—'};let backupOutcomeUnknown=false,restoreOutcomeUnknown=false,restoreBusy=false,restoreChecked=false,restoreComplete=false,restoreFileName='',restoreEpoch=0,recoveryGeneration=0;let maintenanceReadinessCode='',maintenanceReadinessState='checking',displayVersions={local:'',public:''};let updatePartialErrors={};let snap={components:{},checks:[],health_groups:[],issues:[],summary:{status:'checking'}},updates=null,recovery=null,automaticBackup=null,sectionErrors={},legacyLocalBlocked=true,maintenanceReady=false,maintenanceVerifyReady=false,publicLiveRefresh=null;const healthDone=new Set(),healthPartErrors=new Map();let healthGeneration=0;
const statusLabels={operational:'عملیاتی',degraded:'آماده با محدودیت',action_required:'نیاز به اقدام',checking:'در حال بررسی',unknown:'تأیید نشده',ok:'سالم',warning:'نیاز به توجه',critical:'نیاز به رسیدگی',attention:'نیاز به بررسی',observed_recently:'سالم و فعال',observed_stale:'شواهد قدیمی',not_seen:'هنوز متصل نشده',not_configured:'تنظیم نشده',configured_unprobed:'تنظیم شده',starting:'در حال شروع',running:'در حال اجرا',maintenance_paused:'متوقف برای نگهداری',failed:'خطا',stopped:'متوقف',disabled:'غیرفعال',unauthorized:'عدم احراز هویت',contract_mismatch:'ناسازگاری قرارداد',invalid_response:'پاسخ نامعتبر',unreachable:'عدم دسترسی',configuration_error:'خطای پیکربندی',http_error:'خطای ارتباط',unavailable:'در دسترس نیست',error:'خطا',not_created:'کدی ساخته نشده',issued:'منتظر اتصال',exchanged:'در حال اتصال',confirmed:'متصل',canceled:'لغو شده',expired:'منقضی شده',superseded:'جایگزین شده'};
const checkLabels={setup_lock:'نصب سامانه کامل است',data_dir:'محل نگهداری داده آماده است',pdo_mysql:'ارتباط با دیتابیس آماده است',migrations:'ساختار اطلاعات به‌روز است',database_version:'دیتابیس سازگار است',runtime_delivery:'Scheduler و اجرای jobهای Local سالم‌اند',print_required_destinations:'مسیرهای ضروری چاپ آماده‌اند',print_agent_version_compatibility:'نسخه Print Agent با Local Web سازگار است',public_edge_connectivity:'اتصال زنده و heartbeat وب عمومی آماده است',php_zip:'امکان نصب فایل به‌روزرسانی آماده است',update_chunk_transport:'بارگذاری بسته‌های بزرگ به‌روزرسانی آماده است',stable_recovery:'مسیر بازیابی اضطراری آماده است',clock_alignment:'ساعت سرور و دیتابیس هم‌راستا است'};
function badge(v){return statusLabels[v]||'نیاز به بررسی'}function badgeTone(v){return ['operational','ok','observed_recently','running','confirmed'].includes(String(v))?'sc-badge--success':['action_required','critical','failed','unavailable','error'].includes(String(v))?'sc-badge--danger':['degraded','warning','attention','unknown','observed_stale','not_seen','not_configured','configured_unprobed','starting','maintenance_paused','stopped'].includes(String(v))?'sc-badge--warning':'sc-badge--info'}function el(t,c='',x){const e=document.createElement(t);if(c)e.className=c;if(x!==undefined)e.textContent=String(x);return e}function shortVersion(v){const raw=String(v||'').trim(),b=raw.match(/(?:^|[-+])workspace\.([0-9]+[a-z]+[0-9]*)(?:[-+.]|$)/i),m=raw.match(/^v?(\d+\.\d+\.\d+)(?:$|[-+])/);return b?b[1].toUpperCase():m?m[1]:raw||'—'}function setEmergencyLink(link,url=''){if(!link)return;if(url){link.href=url;link.setAttribute('aria-disabled','false');link.removeAttribute('tabindex')}else{link.removeAttribute('href');link.setAttribute('aria-disabled','true');link.tabIndex=-1}}function setStatus(m,bad=false){const e=$('[data-status]');if(window.SoknaUI?.feedback)return SoknaUI.feedback(e,m,{tone:bad?'danger':'info'});e.textContent=m||'';e.hidden=!m;e.className='sc-alert '+(bad?'sc-alert--danger':'sc-alert--info')}function eventFeedback(sel,m,tone='info',busy=false){const e=$(sel);if(sel==='[data-local-update-feedback]'&&legacyLocalBlocked){if(m)maintenanceUploadMessage(m,tone);return}if(window.SoknaUI?.feedback)return SoknaUI.feedback(e,m,{tone,busy});if(!e)return;e.textContent=m||'';e.hidden=!m;e.className='sc-alert sc-event-feedback sc-alert--'+tone}function renderUpdateFailure(failure,currentIssue=false){const box=$('[data-local-update-last-failure]');if(!box)return;if(!failure||typeof failure!=='object'){box.hidden=true;box.replaceChildren();return}box.hidden=false;box.classList.toggle('is-history',!currentIssue);box.classList.toggle('sc-alert--danger',currentIssue);box.setAttribute('role',currentIssue?'alert':'note');box.replaceChildren();box.append(el('strong','',currentIssue?(failure.operation==='repair'?'ترمیم نیازمند پیگیری است':'نصب نیازمند پیگیری است'):'آخرین خطای نصب · سوابق'));const summary=el('div','',`${failure.failure_stage_label||'مرحله نامشخص'}: ${failure.cause_message||'علت ثبت نشده است.'}`);box.append(summary);const details=el('details','sc-maintenance-card__details');details.append(el('summary','','جزئیات خطا'));if(failure.cause_code)details.append(el('small','',`کد خطا: ${failure.cause_code}`));const d=failure.cause_details||{};if(d.migration)details.append(el('small','',`Migration: ${d.migration}${d.statement?` · statement ${L.integer(d.statement)}`:''}`));if(d.mysql_errno)details.append(el('small','',`MySQL: ${d.mysql_errno}${d.sql_state?` · SQLSTATE ${d.sql_state}`:''}`));const rb=failure.rollback||{};if(rb.retained_web===true)details.append(el('small','',`حالت بازیابی: فایل‌های نسخه جدید نگه داشته شدند؛ مسیر عادی سامانه تا نصب بسته اصلاحی مسدود است.`));else if(rb.ok===true)details.append(el('small','',`بازگشت خودکار: موفق${rb.restored_version?` · ${shortVersion(rb.restored_version)}`:''}`));else if(rb.ok===false)details.append(el('small','',`بازگشت خودکار: ناموفق${rb.error?.message?` · ${rb.error.message}`:''}`));if(Array.isArray(failure.forward_migrations)&&failure.forward_migrations.length)details.append(el('small','',`Migrationهای اجراشده قبل از توقف: ${failure.forward_migrations.join('، ')}`));if(failure.support_id)details.append(el('small','',`کد پیگیری: ${failure.support_id}`));box.append(details)}function toast(m,tone='success',title=''){window.SoknaUI?.toast?.(m,{tone,title})}function versionBadge(sel,raw){const node=$(sel);if(!node)return;node.textContent=shortVersion(raw);node.title=String(raw||'');}function resetPackageForm(sel){const form=$(sel);if(!form)return;form.reset();const name=form.querySelector('[data-file-name]');if(name)name.textContent='فایلی انتخاب نشده است';}
function sectionError(key){return sectionErrors?.[key]||null}
function sectionErrorText(key,fallback){const e=sectionError(key);if(!e)return '';return `${e.message||fallback}${e.support_id?` · کد پیگیری ${e.support_id}`:''}`}
function localUnavailable(host,key,fallback){if(!host)return;host.replaceChildren(el('div','sc-empty sc-section-unavailable',sectionErrorText(key,fallback)))}
function controlsDisabled(selectors,disabled){selectors.forEach(sel=>$$(sel).forEach(x=>x.disabled=disabled))}
function friendlyError(j,status=0){const readable=(value,fallback)=>window.SoknaUI?.errorText?.({message:String(value||'')},fallback)||fallback;const code=String(j?.code||'');const serverMessage=String(j?.message||'').trim();if((code==='activation_failed'||code==='activation_failed_recovery_mode'||code==='activation_failed_rollback_failed'||code==='repair_failed'||code==='repair_failed_recovery_mode'||code==='repair_failed_rollback_failed')&&j?.details?.failure)return readable(serverMessage||j.details.failure.cause_message,'نصب کامل نشد. از بخش پشتیبانی گزارش بگیر.');const direct=new Set(['upload_server_limit','upload_interrupted','upload_missing','upload_storage_unavailable','upload_blocked','upload_chunk_size','upload_offset_conflict','upload_incomplete','package_size','public_package_size','backup_size']);if(direct.has(code)&&serverMessage)return readable(serverMessage,'فایل انتخاب‌شده قابل دریافت نبود. دوباره تلاش کن.');const map={signature_required:'این فایل برای نصب معتبر نیست.',invalid_zip:'فایل انتخاب‌شده قابل استفاده نیست.',manifest_missing:'ساختار فایل به‌روزرسانی معتبر نیست.',manifest_contract:'ساختار فایل به‌روزرسانی معتبر نیست.',invalid_version:'نسخه فایل به‌روزرسانی معتبر نیست.',invalid_file_count:'محتوای فایل به‌روزرسانی معتبر نیست.',package_too_large:'حجم فایل به‌روزرسانی بیش از حد مجاز است.',staged_integrity_failed:'بررسی سلامت فایل به‌روزرسانی کامل نشد.',payload_set_mismatch:'محتوای فایل به‌روزرسانی تغییر کرده است.',immutable_version_conflict:'برای این نسخه قبلاً فایل دیگری آماده شده است.',no_recovery_point:'نسخه سالم قبلی برای بازگشت پیدا نشد.',csrf_expired:'نشست صفحه منقضی شده است؛ صفحه را تازه کن.',public_url_invalid:'آدرس وب عمومی معتبر نیست. آدرس HTTPS کامل را وارد کن.',pairing_code_required:'کد اتصال لازم است.',public_unreachable:'ارتباط با وب عمومی برقرار نشد. آدرس و اتصال امن را بررسی کن.',public_not_configured:'اتصال وب عمومی هنوز ثبت نشده است.',schema_downgrade_unsupported:'این بسته با ساختار اطلاعات نسخه فعلی سازگار نیست و نصب متوقف شد.',migration_history_unverifiable:'تاریخچه اطلاعات این نصب قابل تأیید نیست؛ نصب مستقیم متوقف شد.',migration_history_changed:'تاریخچه تغییرات نصب فعلی با بسته جدید یکسان نیست.',database_preflight_failed:'بررسی سازگاری اطلاعات پیش از نصب کامل نشد.',migration_failed:'تغییرات لازم برای اطلاعات نسخه جدید کامل نشد.',migration_incomplete:'آماده‌سازی اطلاعات نسخه جدید کامل نشد.',upgrade_contract_missing:'این بسته قرارداد لازم برای ارتقای مستقیم را ندارد.',incompatible_release_line:'این بسته متعلق به خط انتشار دیگری است.',database_policy_missing:'این بسته شرایط ایمنی لازم برای اطلاعات را ندارد.',database_contract_invalid:'فهرست تغییرات لازم برای اطلاعات معتبر نیست.',database_catalog_mismatch:'تغییرات اعلام‌شده با فایل‌های بسته یکسان نیست.'};return map[code]||readable(serverMessage,status>=500?'عملیات کامل نشد. اگر مشکل ادامه داشت بسته پشتیبانی تهیه کن.':'درخواست قابل انجام نیست. اطلاعات واردشده را بررسی کن و دوباره تلاش کن.')}async function request(url,opt={}){let r;try{r=await fetch(url,{cache:'no-store',credentials:'same-origin',...opt})}catch{const err=new Error('ارتباط با سامانه هنگام انجام عملیات قطع شد. دوباره تلاش کن.');err.code='transport_unreachable';throw err}let j={};try{j=await r.json()}catch{const err=new Error('پاسخ سامانه قابل خواندن نبود.');err.code='response_unreadable';err.status=r.status;throw err}if(!r.ok||!j.success){const sid=String(j.support_id||j?.details?.failure?.support_id||'').trim(),code=String(j?.code||'').trim(),baseMsg=friendlyError(j,r.status),msg=baseMsg;const err=new Error(msg+(sid&&!msg.includes(sid)?` · کد پیگیری ${sid}`:''));err.payload=j;err.code=code;err.status=r.status;throw err}return j}async function post(data){return request(api,{method:'POST',headers:{'Content-Type':'application/json','X-CSRF-Token':csrf},body:JSON.stringify({...data,csrf_token:csrf})})}
async function chunkPost(data){return request(appPath('/system/update-chunk.php'),{method:'POST',headers:{'Content-Type':'application/json','X-CSRF-Token':csrf},body:JSON.stringify({...data,csrf_token:csrf})})}
function lifecyclePost(data){if(legacyLocalBlocked)return Promise.reject(new Error('به‌روزرسانی این نسخه فقط از مسیر نگهداری سامانه امکان‌پذیر است.'));return request(appPath('/local-update-runner.php'),{method:'POST',headers:{'Content-Type':'application/json','X-CSRF-Token':csrf},body:JSON.stringify({...data,csrf_token:csrf})})}
const sleep=ms=>new Promise(resolve=>setTimeout(resolve,ms));
async function reconcileAmbiguousActivation(targetVersion){
 targetVersion=String(targetVersion||'').trim();if(!targetVersion)return null;
 for(const wait of [150,350,700,1200]){if(wait)await sleep(wait);try{const j=await request(`${api}?section=updates`),u=j.update_center||{},active=String(u.active_version||u.current_version||'').trim(),staged=String(u.staged?.version||'').trim();if(active===targetVersion&&staged==='')return {success:true,reconciled:true,update_center:u};if(u.last_failure&&String(u.last_failure.target_version||u.last_failure.version||'').trim()===targetVersion)return null}catch{}}
 return null
}
async function uploadLocalPackage(file,onProgress=()=>{}){const init=await chunkPost({action:'init',name:file.name,size:file.size}),id=init.upload.id,chunkSize=Number(init.upload.chunk_size||1048576);let offset=Number(init.upload.received||0);try{while(offset<file.size){const end=Math.min(file.size,offset+chunkSize),blob=file.slice(offset,end),j=await request(appPath(`/system/update-chunk.php?action=chunk&id=${encodeURIComponent(id)}&offset=${offset}`),{method:'PUT',headers:{'Content-Type':'application/octet-stream','X-CSRF-Token':csrf},body:blob});offset=Number(j.upload.received||end);onProgress(Math.min(1,offset/file.size))}return await chunkPost({action:'finalize',id})}catch(err){try{await chunkPost({action:'abort',id})}catch{}throw err}}
function ageText(value){const n=Number(value);if(!Number.isFinite(n)||n<0)return 'نامشخص';if(n<60)return `${L.integer(Math.round(n))} ثانیه پیش`;if(n<3600)return `${L.integer(Math.round(n/60))} دقیقه پیش`;if(n<86400)return `${L.integer(Math.round(n/3600))} ساعت پیش`;return `${L.integer(Math.round(n/86400))} روز پیش`}
function healthCard(title,state,description,lines=[]){const card=el('article','sc-maintenance-card'),head=el('div','sc-maintenance-card__head');head.append(el('h3','',title),el('span',`sc-badge ${badgeTone(state)}`,badge(state)));card.append(head,el('p','',description));const values=lines.filter(v=>String(v||'').trim()!=='');if(values.length){const details=el('div','sc-maintenance-card__details');values.forEach(v=>details.append(el('small','',v)));card.append(details)}return card}
function healthEvidenceText(i){const checked=i.last_checked?(L.instantDateTime||L.dateTime)(i.last_checked):'ثبت نشده',success=i.last_success?L.dateTime(i.last_success):'ثبت نشده';return `آخرین بررسی: ${checked} · آخرین موفقیت: ${success}`}
function healthDimensionState(states,complete){if(states.includes('action_required'))return 'action_required';if(states.some(x=>['degraded','not_configured'].includes(x)))return 'degraded';if(states.some(x=>x!=='operational'&&x!=='ok'))return complete?'unknown':'checking';return 'operational'}
function renderHealth(){
 const c=snap?.components||{},box=$('[data-components]');box.replaceChildren();
 const rt=c.runtime||null,pa=c.print_agent||null,pe=c.public_edge||null,db=c.database||null,lw=c.local_web||null,tm=c.time||null;
 if(lw)box.append(healthCard('سامانه محلی',lw.status,'صفحات و داده‌های محلی برای کار روزانه.',[`نسخه: ${shortVersion(lw.version)}`,`PHP: ${lw.php_version||'نامشخص'}`,lw.disk_free_mb!=null?`فضای آزاد Data: ${L.integer(lw.disk_free_mb)} MB`:'' ]));
 if(db)box.append(healthCard('اطلاعات و دیتابیس',db.status,'دسترسی به اطلاعات و ساختار موردنیاز سامانه.',[`MariaDB: ${db.server_version||'در دسترس نیست'}`,db.status==='error'||Number(db.pending_migrations)<0||Number(db.unexpected_migrations)<0||db.unexpected_migrations==null?'وضعیت ساختار دیتابیس تأیید نشده است':Number(db.pending_migrations)>0||Number(db.unexpected_migrations)>0?`${L.integer(db.pending_migrations)} تغییر در انتظار · ${L.integer(db.unexpected_migrations)} مهاجرت خارج از فهرست`:'ساختار دیتابیس به‌روز است']));
 if(tm)box.append(healthCard('زمان سامانه',tm.status||'warning','زمان فنی، روز کاری و روز تقویمی ایران از یک مرجع واحد محاسبه می‌شوند.',[tm.iran_local?`زمان ایران: ${(L.instantDateTime||L.dateTime)(tm.server_utc||tm.iran_local)}`:'',tm.business_date?`روز کاری: ${(L.date||String)(tm.business_date)}${tm.business_cutoff?` · مرز ${(L.time||String)(tm.business_cutoff)}`:''}`:'',tm.civil_date?`روز تقویمی/بانکی: ${(L.date||String)(tm.civil_date)}`:'',tm.shift_label?`شیفت: ${tm.shift_label}`:'',tm.database_server_skew_seconds!=null?`اختلاف ساعت DB و سرور: ${L.integer(Math.abs(Number(tm.database_server_skew_seconds)))} ثانیه`:(tm.alignment_evidence==='unavailable'?'تطبیق ساعت دیتابیس قابل تأیید نیست.':'') ]));
 if(rt){const latestRt=(rt.instances||[])[0]||{},exec=rt.execution||{},execLabel=({completed:'آخرین job کامل شده',running:'job در حال اجرا',stalled:'job پذیرفته‌شده متوقف مانده',failed:'آخرین job ناموفق',not_seen:'هنوز job اجرا نشده'})[String(exec.state||'not_seen')]||String(exec.state||'نامشخص'),schedulerOk=rt.scheduler?.healthy===true&&rt.scheduler?.fresh===true;box.append(healthCard('سرویس‌های دستگاه',rt.status,'Scheduler، اجرای job در Local و انتقال کسب‌وکاری Public جداگانه سنجیده می‌شوند؛ پذیرفته‌شدن trigger به معنی پایان worker نیست.',[rt.runtime_version?`نسخه Runtime: ${rt.runtime_version}`:'',rt.service_health?.status?`وضعیت سرویس: ${badge(rt.service_health.status)}`:'',rt.probe?.status?`Probe: ${badge(rt.probe.status)}`:'',rt.runtime_instance_id?`Instance زنده Runtime: ${rt.runtime_instance_id}`:'',`Scheduler: ${schedulerOk?'فعال و تازه':'نیازمند بررسی'}${rt.scheduler?.last_cycle_at?` · ${ageText(rt.scheduler.cycle_age_seconds)}`:''}`,`اجرای Local job: ${execLabel}${Number(exec.pending_count||0)>0?` · ${L.integer(exec.pending_count)} در انتظار/در حال اجرا`:''}`,exec.last_completed_at?`آخرین job کامل: ${L.instantDateTime?L.instantDateTime(exec.last_completed_at):L.dateTime(exec.last_completed_at)}`:'',exec.last_failed_at?`آخرین job ناموفق: ${L.instantDateTime?L.instantDateTime(exec.last_failed_at):L.dateTime(exec.last_failed_at)}`:'',latestRt.runtime_instance_id?`آخرین Instance در Local: ${latestRt.runtime_instance_id}`:'هنوز triggerی در Local ثبت نشده است',latestRt.age_seconds!=null?`آخرین تحویل trigger: ${ageText(latestRt.age_seconds)}`:'',Number(latestRt.recent_failed_count)>0?`${L.integer(latestRt.recent_failed_count)} خطای worker در ۱۵ دقیقه اخیر`:'']));}
 if(pa){const connectedAgents=(pa.agents||[]).filter(a=>Number(a.active)===1&&a.connection_status==='connected'),versionRows=connectedAgents.map(a=>{const v=String(a.agent_version||'').trim()||'نامشخص',host=String(a.hostname||a.name||'').trim();return `Print Agent ${v}${host?` · ${host}`:''}`});const versionSummary=versionRows.length?versionRows:[`نسخه Print Agent: ${pa.agent_version||'هنوز Agent متصل نشده است'}`];box.append(healthCard('چاپ',pa.status,'آمادگی چاپ در سه لایه سرویس، صف چاپگر و مقصد عملیاتی سنجیده می‌شود.',[...versionSummary,`Protocol: v${L.integer(pa.protocol_version||0)} · نسخه پیشنهادی: ${pa.recommended_agent_version||'—'}`,`سرویس متصل: ${L.integer(pa.connected_agents||0)} از ${L.integer(pa.active_agents||0)}`,`صف چاپگر آماده: ${L.integer(pa.ready_printer_queues||0)} از ${L.integer(pa.reported_printer_queues||0)}`,`مقصد عملیاتی: ${L.integer(pa.ready_destinations||0)} از ${L.integer(pa.active_destinations||0)}`,`صف باز Local: ${L.integer(pa.server_backlog_count||0)} · بدون Claim: ${L.integer(pa.stalled_unclaimed_count||0)}`,`صف داخلی Windows Agent: ${L.integer(pa.local_backlog_count||0)}`]));}
 if(pe){const failedChannels=(pe.sync_channels||[]).filter(x=>x.status==='error').map(x=>`${x.channel}${x.last_http_status?` (HTTP ${x.last_http_status})`:''}`).join('، ');box.append(healthCard('وب عمومی',pe.status,'سلامت Edge از دید Local و heartbeat ثبت‌شده در خود Edge.',[(pe.base_url||pe.base_origin)?`نشانی: ${pe.base_url||pe.base_origin}`:'هنوز Pair نشده است',pe.last_sync_age_seconds!=null?`آخرین Sync موفق: ${ageText(pe.last_sync_age_seconds)}`:'Sync موفق ثبت نشده است',pe.edge_heartbeat_age_seconds!=null?`Heartbeat دیده‌شده در Edge: ${ageText(pe.edge_heartbeat_age_seconds)}`:'',pe.edge_runtime_status?`Runtime گزارش‌شده به Edge: ${badge(pe.edge_runtime_status)}`:'',failedChannels?`کانال خطادار: ${failedChannels}`:'',pe.probe_error?`Probe: ${pe.probe_error}`:'']));}
 if(!box.children.length)box.append(el('div','sc-empty','جزئیات فنی هر بخش پس از پایان همان بررسی نمایش داده می‌شود.'));
 const checks=$('[data-checks]');checks.replaceChildren();(snap?.checks||[]).forEach(c=>{const card=el('article','sc-card'),body=el('div','sc-card__body'),head=el('div','sc-section-head');head.append(el('strong','',checkLabels[c.id]||'بررسی ضروری'),el('span',`sc-badge ${c.ok?'sc-badge--success':c.severity==='critical'?'sc-badge--danger':'sc-badge--warning'}`,c.ok?'آماده':'نیاز به بررسی'));body.append(head);card.append(body);checks.append(card)});
 const issues=[...(snap?.issues||[])].sort((a,b)=>(a.severity==='action_required'?0:1)-(b.severity==='action_required'?0:1)),issueBox=$('[data-health-issues]');issueBox.replaceChildren();
 issues.forEach(i=>{const row=el('article','sc-system-action-item'),head=el('div','sc-system-action-item__main'),title=el('strong','',i.label||'نیاز به بررسی'),impact=el('p','sc-muted',i.impact||'این بخش نیاز به بررسی دارد.');head.append(title,impact);const meta=el('small','sc-muted',healthEvidenceText(i));head.append(meta);row.append(head);if(i.action_url){const a=el('a','sc-button sc-button--secondary',i.action_label||'بررسی');a.href=appPath(i.action_url);row.append(a)}issueBox.append(row)});
 const complete=healthDone.size>=4,action=issues.filter(i=>i.severity==='action_required').length,degraded=issues.filter(i=>i.severity==='degraded').length,groups=snap?.health_groups||[],groupMap=new Map(groups.map(g=>[g.id,g]));
 const combine=ids=>healthDimensionState(ids.map(id=>groupMap.get(id)?.status),complete);
 const dimensions=[
  {label:'دردسترس‌بودن سامانه',status:combine(['local_db']),detail:'هسته محلی و دیتابیس'},
  {label:'آمادگی وابستگی‌ها',status:combine(['windows_runtime','canonical_time','recovery']),detail:'سرویس‌های دستگاه، زمان و بازیابی'},
  {label:'قابل‌اجرا بودن گردش‌کارها',status:combine(['public_guest','printing']),detail:'وب عمومی و چاپ'},
 ],dimBox=$('[data-health-dimensions]');if(dimBox){dimBox.replaceChildren();dimensions.forEach(d=>{const row=el('article','sc-readiness-item'),label=el('span','',d.label),value=el('strong','',badge(d.status)),detail=el('small','',d.detail);value.className=`sc-badge ${badgeTone(d.status)}`;row.append(label,value,detail);dimBox.append(row)})}
 const coreState=groupMap.get('local_db')?.status,coreBlocked=coreState==='action_required',coreKnown=coreState==='operational'||coreState==='ok';let overall=coreBlocked?'action_required':!coreKnown?(complete?'unknown':'checking'):((action||degraded||dimensions.some(d=>['action_required','degraded'].includes(d.status)))?'degraded':(complete?(dimensions.every(d=>d.status==='operational')?'operational':'unknown'):'checking'));const overallLabel=overall==='operational'?'سامانه در دسترس':overall==='degraded'?'سامانه در دسترس · با محدودیت':overall==='action_required'?'هسته سامانه نیازمند اقدام':overall==='unknown'?'وضعیت کامل تأیید نشده':'در حال بررسی';$('[data-overall]').textContent=overallLabel;$('[data-overall]').className='sc-badge '+badgeTone(overall);
 const summary=$('[data-health-summary-copy]');if(summary)summary.textContent=coreBlocked?'هسته محلی یا دیتابیس روی کار روزانه اثر می‌گذارد و باید بررسی شود.':!coreKnown?'دسترسی به هسته محلی هنوز تأیید نشده است.':action?`سامانه محلی در دسترس است؛ ${L.integer(action)} بخش جانبی نیاز به اقدام دارد.`:degraded?`سامانه محلی در دسترس است؛ ${L.integer(degraded)} بخش با محدودیت کار می‌کند.`:overall==='operational'?'سامانه برای کار روزانه آماده است؛ جزئیات فنی در بخش پایین قابل مشاهده است.':complete?'بررسی‌ها پایان یافته‌اند؛ ارتباط بعضی بخش‌ها هنوز تأیید نشده و به معنی قطع بودن آن‌ها نیست.':'نتیجه هر بخش به‌محض آماده‌شدن نمایش داده می‌شود؛ بررسی‌های دیگر منتظر آن نمی‌مانند.';
 if(!issues.length){const e=el('div','sc-empty',complete?(overall==='unknown'?'بررسی کامل تأیید نشده؛ نبود مورد ثبت‌شده به معنی سلامت قطعی نیست.':'مورد نیازمند اقدام وجود ندارد.'):'تا این لحظه مورد نیازمند اقدام پیدا نشده است.');issueBox.append(e)}
 const probe=$('[data-health-probe-state]');if(probe)probe.textContent=`${L.integer(healthDone.size)} از ۴ بررسی پایان یافته است.${healthPartErrors.size?` ${L.integer(healthPartErrors.size)} بررسی با خطا پایان یافته است.`:''}`;
}
function mergeHealthPart(part,key){
 const incoming=part||{},groups=incoming.health_groups||[],groupIds=new Set(groups.map(x=>x.id));snap.components={...(snap.components||{}),...(incoming.components||{})};
 const checks=new Map((snap.checks||[]).map(x=>[x.id,x]));(incoming.checks||[]).forEach(x=>checks.set(x.id,x));snap.checks=[...checks.values()];
 const groupMap=new Map((snap.health_groups||[]).map(x=>[x.id,x]));groups.forEach(x=>groupMap.set(x.id,x));snap.health_groups=[...groupMap.values()];
 const issueMap=new Map((snap.issues||[]).filter(x=>!groupIds.has(x.group)).map(x=>[x.id,x]));(incoming.issues||[]).forEach(x=>issueMap.set(x.id,x));snap.issues=[...issueMap.values()];healthDone.add(key);healthPartErrors.delete(key);renderHealth();
}
async function loadHealthPart(section,key,generation){try{const j=await request(`${api}?section=${encodeURIComponent(section)}`);if(generation!==healthGeneration)return;if(!j.health_component||!Array.isArray(j.health_component.health_groups)||!j.health_component.health_groups.length)throw new Error('پاسخ بررسی سلامت معتبر نیست.');mergeHealthPart(j.health_component,key)}catch(e){if(generation!==healthGeneration)return;healthDone.add(key);healthPartErrors.set(key,e.message);const id=`probe_${key}`,severity=['runtime','public'].includes(key)?'action_required':'degraded';snap.issues=[...(snap.issues||[]).filter(x=>x.id!==id),{id,group:id,severity,label:`بررسی ${key==='public'?'وب عمومی':key==='runtime'?'سرویس‌های ویندوز':key==='printing'?'چاپ':'سامانه محلی'} کامل نشد`,impact:e.message,action_label:'دوباره بررسی کن',action_url:'/system/?tab=health',last_checked:new Date().toISOString()}];renderHealth()}}
async function loadHealth(){const generation=++healthGeneration;healthDone.clear();healthPartErrors.clear();snap={components:{},checks:[],health_groups:[],issues:[],summary:{status:'checking'}};renderHealth();await Promise.allSettled([loadHealthPart('health_core','core',generation),loadHealthPart('health_runtime','runtime',generation),loadHealthPart('health_printing','printing',generation),loadHealthPart('health_public','public',generation)])}
// R122: maintain one user-picked ZIP across the legacy/Maintenance form switch.
// File objects remain only in memory, never in sessionStorage or localStorage.
let selectedLocalUpdateFile=null;
function updateLocalPackageSelection(input){
  selectedLocalUpdateFile=input.files?.[0]||null;
  syncLocalUpdateFile();
}
function syncLocalUpdateFile(){
  for(const formName of ['[data-update-upload]','[data-maintenance-upload]']){
    const form=$(formName),input=form?.querySelector('input[type=file]'),label=form?.querySelector('[data-file-name]');
    if(!input)continue;
    if(selectedLocalUpdateFile && input.files?.[0]!==selectedLocalUpdateFile && typeof DataTransfer!=='undefined'){
      try{const transfer=new DataTransfer();transfer.items.add(selectedLocalUpdateFile);input.files=transfer.files}catch{}
    }
    if(label)label.textContent=selectedLocalUpdateFile?.name||'فایلی انتخاب نشده است';
  }
}
for(const key of ['[data-update-upload]','[data-maintenance-upload]']){
  $(key)?.querySelector('input[type=file]')?.addEventListener('change',event=>updateLocalPackageSelection(event.currentTarget));
}
function renderUpdatePartial(errors){const box=$('[data-updates-partial]');if(!box)return;const entries=Object.values(errors||{}).filter(e=>e&&typeof e==='object');box.replaceChildren();box.hidden=!entries.length;if(!entries.length)return;box.append(el('strong','','بخشی از وضعیت به‌روزرسانی تأیید نشده است.'));for(const e of entries)box.append(el('div','',`${e.message||'اطلاعات این بخش در دسترس نیست.'}${e.support_id?` · کد پیگیری ${e.support_id}`:''}`));}
function validEvidenceInstant(value){
 if(typeof value!=='string')return null;const m=value.match(/^(\d{4})-(\d{2})-(\d{2})T(\d{2}):(\d{2}):(\d{2})(?:\.\d{1,9})?(Z|[+-]\d{2}:\d{2})$/);if(!m)return null;
 const [y,mo,d,h,mi,sec]=m.slice(1,7).map(Number);if(y<1970||mo<1||mo>12||d<1||d>new Date(Date.UTC(y,mo,0)).getUTCDate()||h>23||mi>59||sec>59)return null;
 const n=Date.parse(value);return Number.isFinite(n)?n:null;
}
function renderPublicVersionEvidence(cached,probe,live,sectionFailed=false){
 const n=$('[data-public-version-evidence]'),v=$('[data-public-current-version]');if(!n||!v)return;
 const observed=publicObservedIdentity(probe);const source=sectionFailed?'unknown':live?'live':observed?'observed':cached?'cached':'unknown';v.dataset.versionSource=source;
 const checked=validEvidenceInstant(probe?.captured_at)!==null?(L.instantDateTime||L.dateTime)(probe.captured_at):'ثبت نشده';
 const reason=sectionFailed?'وضعیت مرکز بروزرسانی در دسترس نیست':live?'نسخه و هش ثبت‌شده تأیید شد':observed?(probe.routine_update.managed_tree_matches_expected===false?'نسخه زنده خوانده شد؛ مغایرت هش نصب نیازمند بررسی است':'نسخه زنده خوانده شد؛ مبنای نصب باید با بسته معتبر تطبیق داده شود'):probe?.status==='checking'?'در حال استعلام؛ هنوز تأیید نشده':probe?.status==='fresh'?'پاسخ زنده دریافت شد اما هویت یا نسخه قابل تأیید نیست':'استعلام زنده ناموفق یا ناموجود است';
 const code=typeof probe?.error_code==='string'&&/^[a-zA-Z0-9_:-]{1,80}$/.test(probe.error_code)?` · علت: ${probe.error_code}`:'';
 n.textContent=`${source==='live'||source==='observed'?'نسخه زنده مقصد':source==='cached'?'آخرین نسخه خوانده‌شده؛ وضعیت زنده تأیید نشده':'نسخه تأییدنشده'} · ${reason} · زمان استعلام: ${checked}${code}`;
}
function publicObservedIdentity(probe){
 const r=probe?.routine_update||{},active=String(r.active_version||'').trim(),current=String(r.current_version||'').trim();
 return probe?.status==='fresh'&&Number(r.protocol)===2&&/^[a-zA-Z0-9._+:-]{1,160}$/.test(active)&&active!=='unknown'&&active===current&&/^[a-f0-9]{64}$/.test(String(r.managed_tree_sha256||''));
}
function publicFirstStageIdentity(probe){
 const r=probe?.routine_update||{},s=r.staged||{};
 // A freshly installed host has no committed-tree history. Only an exact server-validated
 // stage can authorize its FIRST forward install; the receiver rechecks baseline and payload.
 return publicObservedIdentity(probe)&&r.format==='sokna-public-delta-v2'&&r.managed_tree_matches_expected===null&&r.expected_managed_tree_sha256===''&&r.previous_version===''&&r.lkg_recovery_id===''&&Array.isArray(r.history)&&r.history.every(h=>h?.action==='stage'||h?.event==='stage'||h?.type==='stage')&&s.base_version===r.current_version&&s.version!==r.current_version&&/^[a-zA-Z0-9._+:-]{1,160}$/.test(String(s.version||''))&&s.base_tree_sha256===r.managed_tree_sha256&&/^[a-f0-9]{64}$/.test(String(s.package_sha256||''))&&/^[a-f0-9]{64}$/.test(String(s.target_tree_sha256||''))&&!r.pending_verification&&!r.activation_journal&&!r.db_forward_fence&&!r.interrupted_activation&&!r.emergency_state_reconciliation_pending&&(r.maintenance_release_pending??false)===false;
}
function publicPendingResumeIdentity(probe){
 const r=probe?.routine_update;
 if(probe?.status!=='fresh'||!r||r.protocol!==2||r.format!=='sokna-public-delta-v2'||(r.interrupted_activation??false)!==false||(r.emergency_state_reconciliation_pending??false)!==false||(r.bridge_unlock_pending??false)!==false)return null;
 const p=r.pending_verification,j=r.activation_journal,s=r.staged,record=x=>x!==null&&typeof x==='object'&&!Array.isArray(x),id=x=>typeof x==='string'&&x.trim()===x&&/^[a-zA-Z0-9._+:-]{1,160}$/.test(x),hash=x=>typeof x==='string'&&x.length===64&&/^[a-f0-9]{64}$/.test(x);
 if((r.maintenance_release_pending??false)!==false){
  const q=r.maintenance_release_resume;
  if(r.maintenance_release_pending!==true||r.managed_tree_policy!=='sokna-public-runtime-excluded-v1'||r.managed_tree_matches_expected!==false||r.interrupted_activation!==false||r.emergency_state_reconciliation_pending!==false||r.bridge_unlock_pending!==false||![p,j,s,r.db_forward_fence].every(x=>x===null)||!record(q)||Object.keys(q).length!==5||typeof q.strict_multibaseline_v1!=='boolean')return null;
  const v=q.version,tree=q.tree,pkg=q.package_sha256;
  if(typeof q.transaction_id!=='string'||q.transaction_id.length!==26||!/^\d{8}-\d{6}-[a-f0-9]{10}$/.test(q.transaction_id)||!id(v)||!hash(tree)||!hash(pkg)||!id(r.previous_version)||r.previous_version===v||r.current_version!==v||r.active_version!==v||r.managed_tree_sha256!==tree||r.expected_managed_tree_sha256!==tree)return null;
  return {transaction_id:q.transaction_id,version:v,tree,package_sha256:pkg};
 }
 if(!record(p)||!record(j)||!record(s))return null;
 for(const k of ['transaction_id','version','previous_version','recovery_id'])if(!id(p[k])||j[k]!==p[k])return null;
 const v=p.version,tree=p.target_tree_sha256,pkg=s.package_sha256,prior=p.previous_version;
 if(v===prior||!hash(tree)||!hash(pkg)||!hash(s.base_tree_sha256)||j.target_tree_sha256!==tree||s.target_tree_sha256!==tree||s.version!==v||s.base_version!==prior||r.current_version!==v||r.active_version!==prior||r.managed_tree_sha256!==tree||typeof p.strict_multibaseline_v1!=='boolean'||s.strict_multibaseline_v1!==p.strict_multibaseline_v1)return null;
 const f=r.db_forward_fence??null;if(!['pending_external_verification','migration_failed','db_forward_started'].includes(j.phase)||(f!==null&&(!record(f)||f.transaction_id!==p.transaction_id||f.schema_owner_version!==v))||(j.phase==='db_forward_started'&&f===null))return null;
 return {transaction_id:p.transaction_id,version:v,tree,package_sha256:pkg};
}
function publicLiveIdentity(probe){
 const r=probe?.routine_update||{},active=String(r.active_version||'').trim(),current=String(r.current_version||'').trim(),tree=String(r.managed_tree_sha256||'').trim(),expected=String(r.expected_managed_tree_sha256||'').trim();
 return probe?.status==='fresh'&&Number(r.protocol)===2&&!!active&&!!current&&active===current&&r.managed_tree_matches_expected===true&&!!tree&&tree===expected&&(r.maintenance_release_pending??false)===false;
}
function renderEarlyPublicVersion(cached){
 const live=publicLiveIdentity(publicLiveRefresh),raw=publicObservedIdentity(publicLiveRefresh)?publicLiveRefresh.routine_update.active_version:cached;
 versionBadge('[data-public-current-version]',raw);renderPublicVersionEvidence(cached,publicLiveRefresh,live);
}
function renderUpdates(){renderUpdatePartial(updatePartialErrors);const staged=$('[data-staged]'),ps=$('[data-public-staged]');staged.hidden=legacyLocalBlocked;staged.inert=legacyLocalBlocked;const legacyForm=$('[data-update-upload]'),maintenanceForm=$('[data-maintenance-upload]'),legacyActions=$('[data-legacy-local-actions]');if(legacyForm){legacyForm.hidden=legacyLocalBlocked;legacyForm.inert=legacyLocalBlocked}if(maintenanceForm)maintenanceForm.hidden=!legacyLocalBlocked;if(legacyActions){legacyActions.hidden=legacyLocalBlocked;legacyActions.inert=legacyLocalBlocked}syncLocalUpdateFile();if(sectionError('updates')){versionBadge('[data-local-current-version]',displayVersions.local);renderEarlyPublicVersion(displayVersions.public);staged.textContent=sectionErrorText('updates','وضعیت به‌روزرسانی‌ها در دسترس نیست.');ps.textContent=sectionErrorText('updates','وضعیت به‌روزرسانی‌ها در دسترس نیست.');controlsDisabled(['[data-activate]','[data-repair]','[data-rollback]','[data-public-activate]','[data-public-repair]','[data-public-rollback]','[data-public-emergency-code]'],true);controlsDisabled(['[data-update-upload] button','[data-update-upload] input'],legacyLocalBlocked);controlsDisabled(['[data-maintenance-upload] input','[data-maintenance-upload] button[type=submit]','[data-maintenance-upload] [data-file-trigger]','[data-maintenance-activate]'],true);setEmergencyLink($('[data-public-emergency-link]'),'');return}controlsDisabled(['[data-update-upload] button','[data-update-upload] input','[data-public-update-upload] button','[data-public-update-upload] input'],false);const local=updates?.local||{},localVersion=shortVersion(local.current_version),recoveryRequired=local.recovery_mode?.required===true;versionBadge('[data-local-current-version]',updatePartialErrors.update_center?displayVersions.local:local.current_version||displayVersions.local);const pendingMigrations=Number(local.staged?.database_preflight?.pending_count||0);if(recoveryRequired)eventFeedback('[data-local-update-feedback]','سامانه در حالت بازیابی به‌روزرسانی است. مسیرهای کاری موقتاً مسدود شده‌اند؛ بسته اصلاحی بعدی را همین‌جا انتخاب و نصب کن.','warning');staged.textContent=local.staged?.version?(local.staged?.status==='failed'?`نصب بسته ${shortVersion(local.staged.version)} ناموفق بوده و Stage برای تشخیص/بازیابی نگه داشته شده است.`:`بسته ${shortVersion(local.staged.version)} بررسی شده و آماده نصب است.${pendingMigrations>0?` ${L.integer(pendingMigrations)} تغییر ساختار داده نیز هنگام نصب اعمال می‌شود.`:''}`):'فایلی برای نصب آماده نشده است.';$('[data-activate]').disabled=!local.staged?.version||local.staged.version===local.current_version;$('[data-repair]').disabled=recoveryRequired||!local.staged?.version||local.staged.version!==local.current_version;const discard=$('[data-discard-staged]');if(discard)discard.disabled=!local.staged?.version;if(updatePartialErrors.update_center){staged.textContent='وضعیت بسته آماده‌شده تأیید نشده است.';controlsDisabled(['[data-activate]','[data-repair]','[data-discard-staged]'],true);}const rollbackSafety=local.rollback||{},rollbackReady=!recoveryRequired&&Boolean(local.lkg_recovery_id)&&rollbackSafety.allowed!==false;$('[data-rollback]').disabled=!rollbackReady||!!updatePartialErrors.update_center;const localRollbackState=$('[data-local-rollback-state]');if(localRollbackState){const hasPoint=Boolean(local.lkg_recovery_id),blocked=recoveryRequired||(hasPoint&&rollbackSafety.allowed===false);localRollbackState.querySelector('span').textContent=updatePartialErrors.update_center?'وضعیت نقطه بازگشت قابل تأیید نیست.':recoveryRequired?'دیتابیس ممکن است رو‌به‌جلو تغییر کرده باشد؛ بازگرداندن کد قدیمی عمداً مسدود است و بازیابی با بسته اصلاحی از همین صفحه انجام می‌شود.':blocked?'نقطهٔ بازگشت فایل موجود است، اما چون migration رو‌به‌جلو اجرا شده بازگردانی کد به نسخه قبلی ایمن نیست.':hasPoint?'یک نقطهٔ بازگشت سالم و قابل‌استفاده آماده است.':'هنوز نقطهٔ بازگشت سالمی وجود ندارد؛ هنگام نصب نسخهٔ بعدی به‌صورت خودکار ساخته می‌شود.';$('[data-rollback]').title=recoveryRequired?'در حالت بازیابی، rollback کد قدیمی مجاز نیست':blocked?'Rollback پس از migrationهای رو‌به‌جلو مسدود است':hasPoint?'بازگردانی به آخرین وضعیت سالم':'نقطهٔ بازگشت سالمی موجود نیست'}
controlsDisabled(['[data-maintenance-upload] input','[data-maintenance-upload] button[type=submit]','[data-maintenance-upload] [data-file-trigger]'],!maintenanceVerifyReady);if(legacyLocalBlocked){staged.hidden=true;const activation=$('[data-maintenance-activate]');if(activation)activation.disabled=!(maintenanceReady&&stageDisplayReady()&&!trackedMaintenanceKey());controlsDisabled(['[data-update-upload] button','[data-update-upload] input','[data-activate]','[data-repair]','[data-discard-staged]','[data-rollback]'],true);renderUnifiedUpdaterReadiness({ready:maintenanceReady,verification_ready:maintenanceVerifyReady,panel_bound:maintenanceReady,code:maintenanceReadinessCode,state:maintenanceReadinessState});if(stageDisplayReady()&&!trackedMaintenanceKey())maintenanceUploadMessage(stageIdentityText(maintenanceEvidence),'info');}
renderUpdateFailure(local.last_failure||null,recoveryRequired||local.staged?.status==='failed');
const pc=(updates?.components||[]).find(x=>x.id==='public-edge')||{},pr=publicLiveRefresh||{},ru=pr.routine_update||{},legacy=pr.update||{},active=String(ru.active_version||'').trim(),current=String(ru.current_version||'').trim(),tree=String(ru.managed_tree_sha256||'').trim(),expectedTree=String(ru.expected_managed_tree_sha256||'').trim(),publicLive=publicLiveIdentity(pr),fence=ru.db_forward_fence&&typeof ru.db_forward_fence==='object',pending=!!ru.pending_verification||!!ru.activation_journal||ru.interrupted_activation===true||(ru.maintenance_release_pending??false)!==false,stagedVersion=String(ru.staged?.version||'').trim(),routineHasRecovery=!!String(ru.lkg_recovery_id||'').trim(),publicCanMutate=publicLive&&!pending&&!fence,firstStage=publicFirstStageIdentity(pr),resume=publicPendingResumeIdentity(pr),canInstall=!!resume||((publicCanMutate||firstStage)&&!!stagedVersion&&stagedVersion!==active),canRepair=publicCanMutate&&!fence&&!!stagedVersion&&stagedVersion===active,canRollback=publicCanMutate&&!fence&&routineHasRecovery;const cachedPublic=pc.current_version||displayVersions.public;versionBadge('[data-public-current-version]',publicObservedIdentity(pr)?active:cachedPublic);renderPublicVersionEvidence(cachedPublic,pr,publicLive);ps.textContent=resume?(ru.maintenance_release_pending===true?`نسخه ${shortVersion(resume.version)} ثبت شده است؛ فقط پایان حالت نگهداری باقی مانده. ادامه تأیید همین عملیات، بدون نصب مجدد.`:`بسته ${shortVersion(resume.version)} فعال شده ولی تأیید نهایی ناتمام است؛ ادامه تأیید همین عملیات از اینجا امکان‌پذیر است.`):pending?'عملیات قبلی هنوز نهایی نشده است. تا تأیید هویت دقیق عملیات، نصب بسته جدید مجاز نیست.':firstStage?`بسته ${shortVersion(stagedVersion)} با نسخه و هش مبنای نصب تازه تطبیق دارد؛ آماده نصب است.`:!publicLive?(pr.status==='fresh'?(publicObservedIdentity(pr)&&ru.managed_tree_matches_expected!==false?'نسخه زنده خوانده شد. برای نخستین به‌روزرسانی، فایل سازگار را بررسی کن؛ نصب فقط پس از تطبیق دقیق نسخه و هش مبنا فعال می‌شود.':'پاسخ زنده نامعتبر است؛ نصب تا احراز هویت مقصد مسدود است.'):pr.status==='checking'?'در حال بررسی نسخه زنده وب عمومی… انتخاب فایل فعال است.':'وضعیت زنده Public فعلاً دریافت نشد. بررسی فایل را می‌توان دوباره انجام داد؛ نصب تا اتصال موفق فعال نمی‌شود.'):stagedVersion?`بسته ${shortVersion(stagedVersion)} در Public گزارش شده است.${pending?' یک عملیات قبلی هنوز نهایی نشده است.':''}`:'فایل جدیدی انتخاب کن تا به‌روزرسانی بعدی بررسی شود.';ps.hidden=publicLive&&!stagedVersion&&!pending;controlsDisabled(['[data-public-update-upload] button','[data-public-update-upload] input'],pending||!!fence);const publicInstall=$('[data-public-activate]');publicInstall.disabled=!canInstall;publicInstall.textContent=resume?'ادامه تأیید نصب':'نصب به‌روزرسانی';$('[data-public-repair]').disabled=!canRepair;$('[data-public-rollback]').disabled=!canRollback;const publicRollbackState=$('[data-public-rollback-state]');if(publicRollbackState){const message=resume?'فقط ادامه تأیید همین عملیات مجاز است؛ بازگشت یا تعویض بسته از این پنل مسدود است.':!publicLive?(publicObservedIdentity(pr)?'نقطه بازگشت ثبت‌شده تأیید نشده است؛ نصب فقط با بسته سازگار و تأیید مبنای دقیق مجاز است.':'هویت زنده وب عمومی قابل تأیید نیست؛ عملیات مسدود است.'):fence?'به‌علت فنس دیتابیس Forward-only، بازگشت کد قدیمی مجاز نیست.':pending?'چرخه نصب Public ناتمام است؛ بازگشت باید از موتور مالک بررسی شود.':routineHasRecovery?'نقطه بازیابی Routine شناسایی شده است.':'نقطه بازگشت معتبر Routine یافت نشد؛ سابقه قدیمی Emergency کافی نیست.';publicRollbackState.querySelector('span').textContent=message;$('[data-public-rollback]').title=message;}const publicBase=snap?.components?.public_edge?.base_url||snap?.components?.public_edge?.base_origin||'',link=$('[data-public-emergency-link]');setEmergencyLink(link,publicBase?publicBase.replace(/\/$/,'')+'/emergency.php':'')}
function renderAutomaticBackupStatus(){
 const e=$('[data-auto-backup-status]');if(!e)return;
 const a=automaticBackup||{};let tone='warning',message='وضعیت بکاپ خودکار از Windows Maintenance تأیید نشده است. ساخت و دانلود دستی همچنان در دسترس است.';
 if(a.available===true){
  if(['FAILED','BLOCKED'].includes(a.state)){message='آخرین تلاش پشتیبان‌گیری خودکار ناموفق یا مسدود است.'+(a.last_remote_verified_at_utc?` آخرین بکاپ تأییدشده: ${L.dateTime(a.last_remote_verified_at_utc)}`:'');}
  else if(a.state==='UNKNOWN'||a.state==='EVIDENCE_UNAVAILABLE'||a.state==='RUNNING'){
   message=a.state==='RUNNING'?'عملیات پشتیبان‌گیری در حال انجام است؛ نتیجه آف‌سایت هنوز تأیید نشده است.':'نتیجه عملیات قبلی نامعلوم است؛ تا بررسی، بکاپ تازه خودکار آغاز نمی‌شود.';
  }else if(a.policy_enabled!==true){
   message='پشتیبان‌گیری خودکار هنوز فعال نشده است. در حال حاضر می‌توانی نسخه پشتیبان دستی بگیری.';
  }else if(a.vault_credential_expires_at_utc&&Number.isFinite(Date.parse(a.vault_credential_expires_at_utc))&&Date.parse(a.vault_credential_expires_at_utc)<Date.now()+3*86400000){
   message='اعتبارنامه آپلود بکاپ نزدیک انقضاست یا منقضی شده؛ مدیر باید آن را از اتصال امن تمدید کند.';
  }else if(a.worker_enabled!==true){
   message='بکاپ خودکار آماده اجرا نیست؛ ابتدا باید حفاظت رمز بازیابی و اتصال آف‌سایت تأیید شوند.';
  }else if(a.release_qualified!==true){
   message='موتور بکاپ خودکار هنوز آزمون نهایی ویندوز را نگذرانده است؛ وضعیت عملیاتی تأیید نشده است.';
  }else if(a.state==='REMOTE_VERIFIED'&&a.has_remote_receipt===true&&a.last_remote_verified_at_utc){
    const checked=validEvidenceInstant(a.last_remote_verified_at_utc),age=Date.now()-checked;
    if(checked===null||age<0){message='زمان رسید بکاپ آف‌سایت معتبر نیست؛ تازگی تأیید نشده است.';}
    else if(age>=24*60*60*1000){message=`آخرین بکاپ آف‌سایت تأیید شده، اما بیش از یک دوره روزانه گذشته است: ${(L.instantDateTime||L.dateTime)(a.last_remote_verified_at_utc)}؛ وضعیت تازه تأیید نشده است.`;}
    else{tone='success';message=`آخرین بکاپ تأییدشده در فضای آف‌سایت: ${(L.instantDateTime||L.dateTime)(a.last_remote_verified_at_utc)}`;}
  }else{
   message='زمان‌بند بکاپ فعال است، اما هنوز رسید معتبرِ بکاپ آف‌سایت ثبت نشده است.';
  }
 }
 const qualified=a.available===true&&a.release_qualified===true;
 const pending=['RUNNING','UNKNOWN','PREPARED','UPLOADING','EVIDENCE_UNAVAILABLE'].includes(a.state);
 const canConfigure=qualified&&!pending;
 const canRenew=qualified&&!pending&&a.policy_enabled===true;
 const configure=$('[data-auto-configure]'),renew=$('[data-auto-renew]'),disable=$('[data-auto-disable]');
 if(configure)configure.disabled=!canConfigure;
 if(renew)renew.disabled=!canRenew;
 if(disable)disable.disabled=a.available!==true||a.policy_enabled!==true;
 e.className=`sc-alert sc-alert--${tone}`;e.textContent=message;
}
const backupHistories={manual:{rows:[],next:null,sequence:0},uploaded:{rows:[],next:null,sequence:0}};
function validBackupPage(page,kind,before=null){
 if(!page||page.kind!==kind||!Array.isArray(page.rows)||page.rows.length>20||typeof page.has_more!=='boolean')return false;
 const prefix=kind==='manual'?'business-':'uploaded-';let last=before;
 for(const row of page.rows){if(typeof row?.id!=='string'||!row.id.startsWith(prefix)||!/^[A-Za-z0-9._-]{6,80}$/.test(row.id)||(last!==null&&row.id>=last)||row.kind!==kind||!Number.isSafeInteger(row.size_bytes)||row.size_bytes<0||typeof row.modified_at!=='string'||!Number.isFinite(Date.parse(row.modified_at))||row.verification!=='not_verified'||row.source_installation_id!==null)return false;last=row.id;}
 return page.has_more?page.rows.length===20&&page.next_before===last:page.next_before===null;
}
function paintBackupHistory(kind,message=''){
 const state=backupHistories[kind],body=$(kind==='manual'?'[data-backups]':'[data-uploaded-backups]'),more=$(`[data-backup-history-more="${kind}"]`),notice=$(`[data-backup-history-status="${kind}"]`);if(!body||!more||!notice)return;
 body.replaceChildren();for(const b of state.rows){const tr=el('tr');tr.dataset.backupId=b.id;const name=el('td');name.dataset.label='شناسه فایل';const id=el('strong','',b.id);id.dir='ltr';name.append(id,el('div','sc-muted',(L.instantDateTime||L.dateTime)(b.modified_at)),el('small','sc-muted',`${kind==='manual'?'ساخته‌شده در سامانه':'بارگذاری‌شده'} · بررسی و مبدأ فایل تأیید نشده`));const size=el('td','',`${L.integer(b.size_bytes)} بایت`);size.dataset.label='حجم';const action=el('td');action.dataset.label='عمل';const a=el('a','sc-button sc-button--secondary','دانلود');a.href=appPath(`/system/recovery-download.php?id=${encodeURIComponent(b.id)}`);const inspect=el('button','sc-button sc-button--secondary','بررسی فایل');inspect.type='button';inspect.dataset.backupSelect=b.id;inspect.disabled=restoreBusy||restoreComplete||!!sectionError('recovery');inspect.addEventListener('click',()=>selectHistoryBackup(b.id));action.append(a,inspect);tr.append(name,size,action);body.append(tr);}
 if(!state.rows.length){const tr=el('tr'),td=el('td','sc-empty',message||'فایلی در این فهرست نیست.');td.colSpan=3;tr.append(td);body.append(tr);}
 notice.textContent=message||`${L.integer(state.rows.length)} فایل · ${state.next?'ادامه موجود است':'پایان فهرست'}`;more.hidden=!state.next;more.disabled=false;
}
function resetBackupHistory(kind,page){const state=backupHistories[kind];state.sequence++;state.rows=[];state.next=null;if(!validBackupPage(page,kind)){paintBackupHistory(kind,'فهرست فایل‌ها قابل تأیید نیست.');return;}state.rows=page.rows.slice();state.next=page.next_before;paintBackupHistory(kind);}
async function loadMoreBackupHistory(kind){const state=backupHistories[kind],cursor=state.next,more=$(`[data-backup-history-more="${kind}"]`);if(!cursor||!more||more.disabled||sectionError('recovery'))return;const seq=++state.sequence;more.disabled=true;try{const params=new URLSearchParams({section:'backup_history',kind,before:cursor});const j=await request(`${api}?${params}`);if(seq!==state.sequence)return;if(j.success!==true||!validBackupPage(j.backup_history,kind,cursor))throw Error('invalid history');state.rows.push(...j.backup_history.rows);state.next=j.backup_history.next_before;paintBackupHistory(kind);}catch(e){if(seq===state.sequence)paintBackupHistory(kind,'دریافت ادامه فهرست ناموفق بود؛ دوباره تلاش کنید.');}finally{if(seq===state.sequence)more.disabled=false;}}
function renderRecovery(){renderAutomaticBackupStatus();const dv=$('[data-disaster-verification]'),de=recovery?.last_disaster_content_verification;if(dv)dv.textContent=de?.verified_at&&!sectionError('recovery')?'آخرین احراز محتوای پشتیبان حادثه: '+(L.instantDateTime||L.dateTime)(de.verified_at)+' · '+de.id+' · سلامت فعلی فایل و آمادگی کامل بازیابی نیازمند بررسی مجدد است.':'شاهد احراز محتوای پشتیبان حادثه در فهرست فعلی موجود نیست.';const selectors=['[data-backup-create]','[data-recovery-upload] button','[data-recovery-upload] input','[data-backup-inspect]','[data-backup-restore]'];if(sectionError('recovery')){controlsDisabled(selectors,true);syncRestoreControls();resetBackupHistory('manual',null);resetBackupHistory('uploaded',null);return;}controlsDisabled(selectors,false);syncRestoreControls();resetBackupHistory('manual',recovery?.manual_history);resetBackupHistory('uploaded',recovery?.uploaded_history);}
for(const kind of ['manual','uploaded'])$(`[data-backup-history-more="${kind}"]`)?.addEventListener('click',()=>void loadMoreBackupHistory(kind));
// Read-only recovery of the SAME durable request after Apache reload or
// browser refresh. Never infer success from a disconnected POST.
const maintenanceTrackKey='sokna-maintenance-pending-v1';
const maintenanceSourceKey='sokna-maintenance-pending-source-v1';
const maintenanceTargetKey='sokna-maintenance-pending-target-v1';
let maintenanceProgressPoll=null,maintenanceProgressRead=false,maintenanceActivationPosting=false,maintenanceReadFailures=0;
const maintenanceCompletedKey='sokna-maintenance-completed-v1';
function trackedMaintenanceKey(){try{const k=sessionStorage.getItem(maintenanceTrackKey)||'';return /^[a-zA-Z0-9._:-]{16,128}$/.test(k)?k:''}catch{return ''}}
function rememberMaintenanceKey(key){if(!/^[a-zA-Z0-9._:-]{16,128}$/.test(key))return;try{sessionStorage.setItem(maintenanceTrackKey,key);sessionStorage.removeItem(maintenanceCompletedKey)}catch{}if(!maintenanceActivationPosting)void refreshMaintenanceProgress()}
async function refreshMaintenanceProgress(){
 const host=$('[data-maintenance-progress]'),message=$('[data-maintenance-progress-message]'),button=$('[data-maintenance-progress-refresh]');
 if(!host||!message||maintenanceProgressRead||maintenanceActivationPosting)return;
 const key=trackedMaintenanceKey();
 if(!key){host.hidden=true;return}
 maintenanceProgressRead=true;
 host.hidden=false;for(const sel of ['[data-maintenance-upload-message]','[data-unified-updater-readiness]']){const box=$(sel);if(box)box.hidden=true}
 if(button){button.disabled=true;button.hidden=true;button.setAttribute('aria-busy','true');}if(!message.textContent.trim())message.textContent='در حال دریافت آخرین وضعیت عملیات…';
 let inFlight=true;
 try{
   const v=await request(`${api}?section=maintenance_operation&idempotency_key=${encodeURIComponent(key)}`);
   if(trackedMaintenanceKey()!==key)return;
   maintenanceReadFailures=0;
   const op=v.maintenance_operation||{};
   const code=String(op.result_code||'');
   const phase=String(op.state||'unknown');
   const id=String(op.operation_id||'');const details=$('[data-maintenance-operation-detail]');if(details)details.textContent=[phase,code,id].filter(Boolean).join(' · ');
   if(op.requires_recovery_console===true){
     message.className='sc-alert sc-alert--warning';
     message.textContent='نصب نیاز به بازیابی دارد؛ بسته پشتیبانی سرویس‌های ویندوز را دریافت کن.';
     inFlight=false;
   }else if(phase==='committed'){
     message.className='sc-alert sc-alert--info';
     message.textContent='عملیات ثبت نهایی شده است؛ در حال تطبیق نسخه فعال و وضعیت سلامت. بررسی مجدد، نصب را تکرار نمی‌کند.';
     inFlight=false;
     // A committed journal alone is not live installation proof. Clear the
     // completed request only after a fresh normal snapshot proves a changed
     // running release and the signed host/install readiness gates pass.
     let target=null;try{target=JSON.parse(sessionStorage.getItem(maintenanceTargetKey)||'null')}catch{}
     if(validMaintenanceTarget(target)){
       const fresh=await request(`${api}?section=updates`);
       const active=String(fresh.update_center?.local?.current_version||'').trim();
       if(trackedMaintenanceKey()===key&&maintenanceCommitMatches(fresh,target)){ 
         try{sessionStorage.removeItem(maintenanceTrackKey);sessionStorage.removeItem(maintenanceSourceKey);sessionStorage.removeItem('sokna-maintenance-v4-stage-id');sessionStorage.removeItem(maintenanceTargetKey);sessionStorage.removeItem(maintenanceStageEvidenceKey)}catch{}
         try{sessionStorage.setItem(maintenanceCompletedKey,JSON.stringify({version:active,verified_at:Date.now()}))}catch{}
         message.className='sc-alert sc-alert--success';message.textContent=`نسخهٔ فعال ${shortVersion(active)} با موفقیت نصب و تأیید شد.`;location.reload();
       }
     }
   }else if(op.terminal===true){
     message.className='sc-alert sc-alert--warning';
     message.textContent='نصب کامل نشد؛ بسته پشتیبانی سرویس‌های ویندوز را دریافت کن.';
     inFlight=false;
     // A failed pre-mutation attempt is history, not a forever-pending request.
     // Only explicit server proof plus fresh capabilities releases the UI lock.
     // No POST is retried here; another install still needs user confirmation.
     if(op.safe_to_start_new_attempt===true){
       const fresh=await request(`${api}?section=updates`);
       if(fresh.maintenance_updater?.ready===true&&fresh.maintenance_panel_bound===true&&trackedMaintenanceKey()===key){
         try{sessionStorage.removeItem(maintenanceTrackKey);sessionStorage.removeItem(maintenanceSourceKey);sessionStorage.removeItem(maintenanceStageStoreKey);sessionStorage.removeItem(maintenanceTargetKey);sessionStorage.removeItem(maintenanceStageEvidenceKey)}catch{}
         verifiedMaintenanceStage='';
         await loadUpdates();
         message.textContent='تلاش قبلی پیش از تغییر نسخه متوقف شد؛ فایل را دوباره بررسی کن.';
       }
     }
   }else{
     message.className='sc-alert sc-alert--info';
     const phases={queued:'در صف',accepted:'پذیرفته‌شده',preflight:'بررسی اولیه',staged:'آماده‌سازی',activating:'در حال فعال‌سازی',verifying:'تأیید پس از نصب',running:'در حال اجرا'};
     message.textContent=phase==='accepted'?'درخواست نصب ثبت شد؛ آماده‌سازی نسخه جدید در جریان است.':`وضعیت نصب: ${phases[phase]||'در حال بررسی'}. بررسی خودکار ادامه دارد.`;
   }
 }catch(e){
   // Failed read is NOT missing operation and never authorizes retry.
   if(trackedMaintenanceKey()!==key)return;
   maintenanceReadFailures++;
   message.className='sc-alert sc-alert--'+(maintenanceReadFailures>2?'warning':'info');
   message.textContent='ارتباط با سرویس موقتاً برقرار نیست؛ نتیجه نصب هنوز تأیید نشده است. بررسی خودکار ادامه دارد؛ نصب را تکرار نکن.';
   if(button)button.hidden=false;
 }
 finally{
   maintenanceProgressRead=false;
   if(button){button.disabled=false;button.removeAttribute('aria-busy');}
   if(maintenanceProgressPoll!==null){clearTimeout(maintenanceProgressPoll);maintenanceProgressPoll=null}
   if(activeTab()==='updates'&&(inFlight||trackedMaintenanceKey()))maintenanceProgressPoll=setTimeout(refreshMaintenanceProgress,inFlight?3000:7000);
 }
}
$('[data-maintenance-progress-refresh]')?.addEventListener('click',refreshMaintenanceProgress);
root.addEventListener('sokna:maintenance-operation-started',event=>{
 const key=String(event?.detail?.idempotency_key||'');rememberMaintenanceKey(key);
});
// Existing Update Center, independent Public route unchanged. A package is
// not installed by uploading it: signed preflight + Stage + explicit confirm
// and Supervisor's installed readback are separate mandatory checks.
// Stage IDs are non-secret references. Keep them across a harmless browser refresh;
// Supervisor rechecks the real operator, receipts, active host and capability.
const maintenanceStageStoreKey='sokna-maintenance-v4-stage-id';
function restoreMaintenanceStage(){try{const id=sessionStorage.getItem(maintenanceStageStoreKey)||'';return /^[a-fA-F0-9]{32}$/.test(id)?id:''}catch{return ''}}
function persistMaintenanceStage(id){try{if(/^[a-fA-F0-9]{32}$/.test(id))sessionStorage.setItem(maintenanceStageStoreKey,id);else sessionStorage.removeItem(maintenanceStageStoreKey)}catch{}}
const maintenanceStageEvidenceKey='sokna-maintenance-v4-stage-evidence-v1';
function validMaintenanceTarget(t){return !!t&&typeof t.version==='string'&&/^[a-zA-Z0-9._+:-]{1,160}$/.test(t.version)&&/^[a-f0-9]{64}$/.test(t.tree||'')&&/^[a-f0-9]{64}$/.test(t.sha||'')&&/^[a-zA-Z0-9._:-]{1,160}$/.test(t.release||'')&&/^[a-fA-F0-9]{32}$/.test(t.id||'');}
function readMaintenanceEvidence(){try{const t=JSON.parse(sessionStorage.getItem(maintenanceStageEvidenceKey)||'null');return validMaintenanceTarget(t)&&t.id===restoreMaintenanceStage()?t:null}catch{return null}}
function setMaintenanceEvidence(t){try{if(validMaintenanceTarget(t))sessionStorage.setItem(maintenanceStageEvidenceKey,JSON.stringify(t));else sessionStorage.removeItem(maintenanceStageEvidenceKey)}catch{}}
function maintenanceCommitMatches(fresh,target){const local=fresh?.update_center?.local||{};return validMaintenanceTarget(target)&&!fresh.nonfatal_errors?.core&&!fresh.nonfatal_errors?.update_center&&fresh.maintenance_updater?.ready===true&&fresh.maintenance_panel_bound===true&&local.current_version===target.version&&local.active_version===target.version&&local.managed_tree_sha256===target.tree&&local.recovery_mode?.required===false&&!local.activation_journal;}
let verifiedMaintenanceStage=restoreMaintenanceStage();
let maintenanceEvidence=readMaintenanceEvidence();
function stageDisplayReady(){return validMaintenanceTarget(maintenanceEvidence)&&maintenanceEvidence.id===verifiedMaintenanceStage;}
function stageIdentityText(t){const detail=$('[data-maintenance-target-detail]');if(detail)detail.textContent=`نسخه کامل: ${t.version} · شناسه انتشار: ${t.release} · SHA-256: ${t.sha}`;return `نسخه مقصد: ${shortVersion(t.version)}`;}

const hexBytes=bytes=>Array.from(bytes,b=>b.toString(16).padStart(2,'0')).join('');
// SHA-256 for LAN HTTP origins where crypto.subtle is unavailable. Same bytes
// and digest as WebCrypto; HMAC/credentials remain server-side only.
function sha256Fallback(input){
 const k=Uint32Array.from([
  0x428a2f98,0x71374491,0xb5c0fbcf,0xe9b5dba5,0x3956c25b,0x59f111f1,0x923f82a4,0xab1c5ed5,
  0xd807aa98,0x12835b01,0x243185be,0x550c7dc3,0x72be5d74,0x80deb1fe,0x9bdc06a7,0xc19bf174,
  0xe49b69c1,0xefbe4786,0x0fc19dc6,0x240ca1cc,0x2de92c6f,0x4a7484aa,0x5cb0a9dc,0x76f988da,
  0x983e5152,0xa831c66d,0xb00327c8,0xbf597fc7,0xc6e00bf3,0xd5a79147,0x06ca6351,0x14292967,
  0x27b70a85,0x2e1b2138,0x4d2c6dfc,0x53380d13,0x650a7354,0x766a0abb,0x81c2c92e,0x92722c85,
  0xa2bfe8a1,0xa81a664b,0xc24b8b70,0xc76c51a3,0xd192e819,0xd6990624,0xf40e3585,0x106aa070,
  0x19a4c116,0x1e376c08,0x2748774c,0x34b0bcb5,0x391c0cb3,0x4ed8aa4a,0x5b9cca4f,0x682e6ff3,
  0x748f82ee,0x78a5636f,0x84c87814,0x8cc70208,0x90befffa,0xa4506ceb,0xbef9a3f7,0xc67178f2
 ]);
 const h=Uint32Array.from([0x6a09e667,0xbb67ae85,0x3c6ef372,0xa54ff53a,0x510e527f,0x9b05688c,0x1f83d9ab,0x5be0cd19]);
 const r=(x,n)=>(x>>>n)|(x<<(32-n)),w=new Uint32Array(64),length=input.length;
 const size=Math.ceil((length+9)/64)*64,bits=length*8;
 for(let start=0;start<size;start+=64){
   for(let n=0;n<16;n++){
     let word=0;
     for(let byte=0;byte<4;byte++){
       const i=start+n*4+byte;
       const b=i<length?input[i]:i===length?128:i>=size-8
         ? i<size-4? (Math.floor(bits/4294967296) >>> ((size-5-i)*8))&255
                     : ((bits>>>0) >>> ((size-1-i)*8))&255 :0;
       word=(word<<8)|b;
     }
     w[n]=word>>>0;
   }
   for(let n=16;n<64;n++){
     const a=w[n-15],b=w[n-2];
     w[n]=(w[n-16]+(r(a,7)^r(a,18)^(a>>>3))+w[n-7]+(r(b,17)^r(b,19)^(b>>>10)))>>>0;
   }
   let [a,b,c,d,e,f,g,q]=h;
   for(let n=0;n<64;n++){
     const t1=(q+(r(e,6)^r(e,11)^r(e,25))+((e&f)^(~e&g))+k[n]+w[n])>>>0;
     const t2=((r(a,2)^r(a,13)^r(a,22))+((a&b)^(a&c)^(b&c)))>>>0;
     q=g;g=f;f=e;e=(d+t1)>>>0;d=c;c=b;b=a;a=(t1+t2)>>>0;
   }
   h[0]=(h[0]+a)>>>0;h[1]=(h[1]+b)>>>0;h[2]=(h[2]+c)>>>0;h[3]=(h[3]+d)>>>0;
   h[4]=(h[4]+e)>>>0;h[5]=(h[5]+f)>>>0;h[6]=(h[6]+g)>>>0;h[7]=(h[7]+q)>>>0;
 }
 return Array.from(h,x=>x.toString(16).padStart(8,'0')).join('');
}
async function sha256ForMaintenance(arrayBuffer){
 if(globalThis.crypto?.subtle)return hexBytes(new Uint8Array(await crypto.subtle.digest('SHA-256',arrayBuffer)));
 return sha256Fallback(new Uint8Array(arrayBuffer));
}
const newMaintenanceId=()=>hexBytes(crypto.getRandomValues(new Uint8Array(16)));
function safeB64(bytes){let raw='';for(let i=0;i<bytes.length;i+=8192)
 raw+=String.fromCharCode(...bytes.subarray(i,Math.min(i+8192,bytes.length)));
 return btoa(raw)}
// Browser-only preliminary ZIP check. Never substitutes for the signed Maintenance gate.
async function inspectMaintenanceReleaseFile(data){
 const reject=message=>({ok:false,message});
 if(!(data instanceof Uint8Array)||data.length<22)return reject('فایل انتخاب‌شده ZIP قابل بررسی نیست.');
 const view=new DataView(data.buffer,data.byteOffset,data.byteLength);
 let end=-1;
 for(let p=data.length-22;p>=Math.max(0,data.length-65557);p--){
  if(view.getUint32(p,true)===0x06054b50&&p+22+view.getUint16(p+20,true)===data.length){end=p;break}
 }
 if(end<0)return reject('ساختار ZIP معتبر نیست. فقط فایل مستقل به‌روزرسانی را انتخاب کن.');
 const count=view.getUint16(end+10,true),offset=view.getUint32(end+16,true),centralSize=view.getUint32(end+12,true);
 if(!count||count===65535||offset===0xffffffff||centralSize===0xffffffff||offset+centralSize>end)
  return reject('ساختار ZIP این بسته قابل شناسایی نیست؛ فایل مستقل مناسب سامانه لازم است.');
 const decoder=new TextDecoder('utf-8');let at=offset,manifest=null,nested=0;
 for(let i=0;i<count;i++){
  if(at+46>end||view.getUint32(at,true)!==0x02014b50)return reject('فهرست داخلی ZIP معتبر نیست.');
  const nameLength=view.getUint16(at+28,true),extra=view.getUint16(at+30,true),comment=view.getUint16(at+32,true);
  const next=at+46+nameLength+extra+comment;
  if(next>end)return reject('ساختار ورودی‌های ZIP ناقص است.');
  const name=decoder.decode(data.subarray(at+46,at+46+nameLength));
  if(name.endsWith('.zip'))nested++;
  if(name==='release-set.json'){
   if(manifest)return reject('فایل به‌روزرسانی چند مانفیست تکراری دارد.');
   manifest={method:view.getUint16(at+10,true),compressed:view.getUint32(at+20,true),uncompressed:view.getUint32(at+24,true),localOffset:view.getUint32(at+42,true)};
  }
  at=next;
 }
 if(!manifest)return reject(nested
  ?'این فایل مجموعه چند بسته است، نه بسته نصب مستقل. ZIP مخصوص Local را جدا انتخاب کن.'
  :'این فایل بسته نصب Local نیست؛ release-set.json در ریشه آن وجود ندارد.');
 if(manifest.uncompressed>2097152||manifest.compressed>2097152)return reject('مانفیست به‌روزرسانی بیش از حد مجاز است.');
 if(typeof DecompressionStream!=='function')return {ok:true,policyChecked:false};
 try{
  const p=manifest.localOffset;
  if(p+30>data.length||view.getUint32(p,true)!==0x04034b50)throw Error('local zip header');
  const start=p+30+view.getUint16(p+26,true)+view.getUint16(p+28,true);
  if(start+manifest.compressed>data.length)throw Error('local zip size');
  const compressed=data.slice(start,start+manifest.compressed);
  const raw=manifest.method===0?compressed:
   manifest.method===8?new Uint8Array(await new Response(new Blob([compressed]).stream().pipeThrough(new DecompressionStream('deflate-raw'))).arrayBuffer()):null;
  if(!raw||raw.length!==manifest.uncompressed)throw Error('zip method or size');
  const policy=JSON.parse(decoder.decode(raw));
  const bad=policy.for_install!==true||policy.production_pass!==true||
   /(?:^|[_\-\s])(?:UAT|NOT[_\-]?PRODUCTION|TEST[_\-]?ONLY|ENGINEERING|DESIGN)(?:$|[_\-\s])/i.test(String(policy.status||''))||
   policy.qualification?.real_windows!==true||policy.qualification?.real_mariadb!==true;
  if(bad)return reject('این بسته فقط آزمون/سورس است یا تأیید نصب ندارد. بررسی فایل به معنی اجازه نصب نیست؛ این فایل را بارگذاری نکن.');
  if(policy.release_type!=='local_only')return reject('این فایل به‌روزرسانی مستقل Local نیست.');
  const target=policy.targets?.local,version=String(target?.version||''),tree=String(target?.managed_tree_sha256||''),release=String(policy.release_set_id||'');
  if(!/^[a-zA-Z0-9._+:-]{1,160}$/.test(version)||!/^[a-f0-9]{64}$/.test(tree)||!/^[a-zA-Z0-9._:-]{1,160}$/.test(release))return reject('هویت نسخه مقصد در مانفیست معتبر نیست.');
  return {ok:true,policyChecked:true,version,tree,release};
 }catch{
  // Browser ZIP inspection is advisory; never infer installation readiness.
  return {ok:true,policyChecked:false};
 }
}


function maintenanceUploadMessage(text,tone='info'){const readiness=$('[data-unified-updater-readiness]');if(readiness)readiness.hidden=true;const n=$('[data-maintenance-upload-message]');if(!n)return;
 n.hidden=!text;n.className='sc-alert sc-alert--'+tone;n.textContent=text}
$('[data-maintenance-upload]')?.addEventListener('submit',async e=>{
 e.preventDefault();const form=e.currentTarget,button=form.querySelector('[type=submit]');
 const file=form.querySelector('input[type=file]')?.files?.[0]||selectedLocalUpdateFile;
 if(!maintenanceVerifyReady){maintenanceUploadMessage('بررسی فایل در Maintenance هنوز آماده نیست.','warning');return}
 if(!file||file.size<128||file.size>268435456){maintenanceUploadMessage('فایل ZIP یا حجم بسته معتبر نیست.','warning');return}
 // HTTP LAN is supported using the pure JS SHA-256 fallback.
 button.disabled=true;verifiedMaintenanceStage='';persistMaintenanceStage('');maintenanceEvidence=null;setMaintenanceEvidence(null);$('[data-maintenance-activate]').disabled=true;
 try{
   maintenanceUploadMessage('در حال بررسی فایل…');
   const arrayBuffer=await file.arrayBuffer(),data=new Uint8Array(arrayBuffer);
   const early=await inspectMaintenanceReleaseFile(data);
   if(!early.ok)throw new Error(early.message);
   if(!early.policyChecked)throw new Error('خواندن هویت نسخه از فایل ممکن نبود؛ از مرورگر به‌روز استفاده کن. هیچ نصب جدیدی شروع نشده است.');
   const sha=await sha256ForMaintenance(arrayBuffer);
   const uploadId=newMaintenanceId();let last=null;
   for(let offset=0;offset<data.length;offset+=131072){
     const end=Math.min(offset+131072,data.length);
     // Upload is idempotent only for byte-identical chunks. Never retry Activate.
     const requestPayload={action:'maintenance_inbox_chunk',upload_id:uploadId,sha256:sha,
       total_bytes:data.length,offset,chunk_base64:safeB64(data.subarray(offset,end))};
     last=await post(requestPayload);
     if(Number(last.upload?.received_bytes||-1)!==end)throw new Error('Windows دریافت کامل قطعه را تأیید نکرد.');
     maintenanceUploadMessage(`انتقال فایل: ${L.integer(Math.round(end*100/data.length))}٪`);
   }
   if(last?.upload?.complete!==true||last?.upload?.content_sha256_verified!==true||
       last?.upload?.release_signature_verified!==false||last?.upload?.package_ref!==sha+'.zip')
     throw new Error('بررسی نهایی فایل در Inbox تأیید نشد.');
   maintenanceUploadMessage('فایل دریافت شد؛ در حال بررسی سازگاری…');
   const pre=await post({action:'maintenance_local_preflight',package_ref:sha+'.zip',
       idempotency_key:'pref-'+newMaintenanceId()});
   if(pre.operator_preflight_verified!==true||!/^[a-fA-F0-9]{32}$/.test(pre.preflight_operation_id||''))
     throw new Error('مدرک بررسی Preflight دریافت نشد.');
   maintenanceUploadMessage('فایل تأیید شد؛ در حال آماده‌سازی نصب…');
   const stage=await post({action:'maintenance_local_stage',preflight_operation_id:pre.preflight_operation_id,
       idempotency_key:'stage-'+newMaintenanceId()});
   if(stage.operator_stage_verified!==true||!/^[a-fA-F0-9]{32}$/.test(stage.stage_operation_id||''))
     throw new Error('مدرک Stage دریافت نشد.');
    const proof=stage.stage_identity||{};
    if(proof.stage_operation_id!==stage.stage_operation_id||proof.package_sha256!==sha||proof.release_set_id!==early.release||!/^[a-f0-9]{64}$/.test(proof.manifest_sha256||''))throw new Error('هویت بسته آماده‌شده با فایل انتخابی تطبیق ندارد.');
    maintenanceEvidence={id:stage.stage_operation_id,version:early.version,tree:early.tree,sha,release:early.release};
    verifiedMaintenanceStage=stage.stage_operation_id;persistMaintenanceStage(verifiedMaintenanceStage);setMaintenanceEvidence(maintenanceEvidence);
    // Preflight can perform an operator-uploaded exact physical identity rebind. Previous
    // capabilities are stale: only a fresh server-side signed Supervisor
    // readback may enable Activate after this exact signed Stage.
    maintenanceReady=false; // Never reuse pre-rebind readiness.
    const fresh=await request(`${api}?section=updates`);
    maintenanceReady=fresh.maintenance_updater?.ready===true&&fresh.maintenance_panel_bound===true&&!fresh.nonfatal_errors?.core&&!fresh.nonfatal_errors?.update_center&&!trackedMaintenanceKey();
    maintenanceVerifyReady=fresh.maintenance_updater?.verification_ready===true&&fresh.maintenance_verification_bound===true&&!fresh.nonfatal_errors?.core&&!fresh.nonfatal_errors?.update_center;
    renderUnifiedUpdaterReadiness({...fresh.maintenance_updater,panel_bound:fresh.maintenance_panel_bound===true});
    $('[data-maintenance-activate]').disabled=!maintenanceReady;
    maintenanceUploadMessage(maintenanceReady
      ?`فایل تأیید شد؛ «نصب به‌روزرسانی» را بزن. ${stageIdentityText(maintenanceEvidence)}`
      :'فایل آماده شد؛ آمادگی سرویس برای نصب هنوز تأیید نشده است.','info');
  }catch(error){$('[data-maintenance-activate]').disabled=true;
    // A successful Stage remains durable even if the capability readback fails.
    // Never forget its ID or use stale permission for Activate.
    if(!/^[a-fA-F0-9]{32}$/.test(verifiedMaintenanceStage))verifiedMaintenanceStage='';
    maintenanceReady=false;
    maintenanceUploadMessage(verifiedMaintenanceStage
      ?'فایل آماده شد؛ برای بررسی آمادگی نصب دکمه بازخوانی با آیکون چرخش را بزن.'
      :String(error.message||'بررسی فایل انجام نشد؛ بسته پشتیبانی سرویس‌های ویندوز را دریافت کن.'),'warning')}
 finally{button.disabled=!maintenanceVerifyReady}
});
$('[data-maintenance-activate]')?.addEventListener('click',async e=>{
 // DOM currentTarget is cleared when dispatch ends. Keep the button before
 // awaiting the dialog; otherwise confirmation fails before sending the POST.
 const button=e.currentTarget;
 if(!maintenanceReady||!stageDisplayReady()||trackedMaintenanceKey()){maintenanceUploadMessage('ابتدا هویت دقیق فایل را بررسی کن.','warning');return}
 const target=maintenanceEvidence,stageId=verifiedMaintenanceStage;
 if(!await SoknaUI.confirm('نصب نسخه Local',`${stageIdentityText(target)}. این عملیات ممکن است Apache را موقتاً متوقف کند. ادامه می‌دهی؟`))return;
 if(!maintenanceReady||!stageDisplayReady()||maintenanceEvidence!==target||stageId!==verifiedMaintenanceStage||trackedMaintenanceKey())return;
 const idem='activate-'+newMaintenanceId();
 button.disabled=true;maintenanceReady=false;
 try{sessionStorage.setItem(maintenanceSourceKey,String(updates?.local?.current_version||''));sessionStorage.setItem(maintenanceTargetKey,JSON.stringify(target))}catch{}
 maintenanceActivationPosting=true;maintenanceReadFailures=0;rememberMaintenanceKey(idem); // Durable identity BEFORE the potentially disruptive POST.
 for(const sel of ['[data-maintenance-upload-message]','[data-unified-updater-readiness]']){const box=$(sel);if(box)box.hidden=true}
 const progress=$('[data-maintenance-progress]'),progressMessage=$('[data-maintenance-progress-message]');if(progress)progress.hidden=false;if(progressMessage){progressMessage.className='sc-alert sc-alert--info';progressMessage.textContent='در حال ثبت درخواست نصب…'}
 try{
   const result=await post({action:'maintenance_local_activate',stage_operation_id:stageId,idempotency_key:idem});
   if(result.success===true&&result.accepted===true&&result.activation_committed===false)
     progressMessage.textContent='درخواست نصب ثبت شد؛ آماده‌سازی نسخه جدید در جریان است.';
   else if(result.success===true&&result.activation_committed===true)
     progressMessage.textContent='نصب ثبت نهایی شد؛ در حال تأیید سلامت و نسخه فعال.';
   else throw new Error('تأیید معتبر پذیرش یا نتیجه نصب دریافت نشد.');
 }catch(err){if(progressMessage){progressMessage.className='sc-alert sc-alert--info';progressMessage.textContent='نتیجهٔ ثبت درخواست هنوز تأیید نشده؛ بررسی خودکار ادامه دارد. نصب را تکرار نکن.';}const details=$('[data-maintenance-operation-detail]');if(details)details.textContent=String(err.message||'پاسخ نصب دریافت نشد.');}
 finally{maintenanceActivationPosting=false;void refreshMaintenanceProgress()}
});
// Connection diagnostics are read-only. A fresh normal updates snapshot then
// refreshes controls through the existing server gates; diagnostics alone never
// authorize activation, start operations or expose secrets.
const connectionLabels={
  maintenance_descriptor_missing:'شناسه کشف سرویس موجود نیست.',
  maintenance_descriptor_unreadable:'وب محلی اجازه خواندن اطلاعات اتصال سرویس را ندارد.',
  maintenance_descriptor_invalid:'قرارداد کشف سرویس معتبر نیست.',
  maintenance_web_adapter_key_missing:'کلید داخلی ارتباط پنل و سرویس ساخته یا نصب نشده است.',
  maintenance_web_adapter_key_unreadable:'وب محلی به کلید داخلی ارتباط سرویس دسترسی ندارد.',
  maintenance_web_adapter_key_invalid:'قالب کلید داخلی سرویس نامعتبر است.',
  maintenance_php_http_transport_disabled:'اتصال HTTP در تنظیمات PHP محلی غیرفعال است.',
  maintenance_http_timeout:'سرویس در زمان مقرر پاسخ HTTP نداد.',
  maintenance_http_connection_refused:'اتصال محلی HTTP توسط مقصد رد شد.',
  maintenance_http_access_denied:'دسترسی به مسیر HTTP محلی رد شد.',
  maintenance_unreachable:'سرویس در درخواست HTTP محلی پاسخ نداد.',
  maintenance_http_0:'پاسخ HTTP از سرویس دریافت نشد.',
  maintenance_unauthorized:'تأیید امضای داخلی ارتباط پذیرفته نشد.',
  maintenance_descriptor_identity_mismatch:'هویت سرویس با اطلاعات کشف‌شده یکسان نیست.',
  CAPABILITIES_CONTRACT_MISMATCH:'قرارداد قابلیت به‌روزرسانی ناسازگار است.',
  FOUNDATION_UPDATE_REQUIRED:'قابلیت نصب در سرویس یا نسخه نصب‌شده هنوز آماده نیست.'
};
$('[data-maintenance-connection-check]')?.addEventListener('click',async()=>{
  const button=$('[data-maintenance-connection-check]'),msg=$('[data-maintenance-connection-result]');
  button.disabled=true;
  eventFeedback('[data-maintenance-connection-result]','در حال بررسی امضاشدهٔ مسیر اتصال (بدون انجام نصب)…','info');
  try{
    const j=await request(`${api}?section=maintenance_connection`);
    const d=j.maintenance_connection||{},code=String(d.error_code||'MAINTENANCE_UNKNOWN');
    const stage=d.signed_health==='valid'?'HTTP امضاشده برقرار است':d.discovery!=='valid'?'کشف سرویس':d.web_adapter_key!=='available'?'دسترسی داخلی':'ارتباط HTTP';
    // Re-run the normal bound capability checks before changing any controls.
    // A green diagnostic alone must not leave stale disabled controls behind.
    await loadUpdates();
    const ready=d.update_ready===true&&maintenanceReady;
    const message=ready?'اتصال و قابلیت نصب از پنل تأیید شد.':
       d.update_ready===true?'اتصال برقرار است، اما بررسی تازهٔ آمادگی نصب تأیید نشد؛ دکمه‌ها طبق همان بررسی تنظیم شدند.':
       `${stage} · ${connectionLabels[code]||'جزئیات اتصال نیازمند بررسی است.'} · کد: ${code}${Number.isInteger(d.http_status)?` · HTTP ${d.http_status}`:''}`;
    eventFeedback('[data-maintenance-connection-result]',message,ready?'success':'warning');
  }catch(err){maintenanceReady=false;maintenanceVerifyReady=false;renderUnifiedUpdaterReadiness({ready:false,verification_ready:false,panel_bound:false});renderUpdates();eventFeedback('[data-maintenance-connection-result]',`آزمایش اتصال انجام نشد: ${String(err.message||'خطای ارتباط')}`,'warning')}
  finally{button.disabled=false}
});
function renderUnifiedUpdaterReadiness(v){
 const n=$('[data-unified-updater-readiness]');if(!n)return;maintenanceReadinessCode=String(v?.code||'');maintenanceReadinessState=String(v?.state||'unknown');const activeNotice=$('[data-maintenance-upload-message]');n.hidden=!legacyLocalBlocked||activeNotice?.hidden===false||!!trackedMaintenanceKey();
 const ready=v?.ready===true&&v?.panel_bound===true;
 n.className='sc-alert '+(ready?'sc-alert--success':maintenanceReadinessState==='checking'?'sc-alert--info':'sc-alert--warning');
 n.textContent=maintenanceReadinessState==='checking'?'در حال بررسی آمادگی سرویس به‌روزرسانی…':ready?'آماده بررسی و نصب به‌روزرسانی.':maintenanceReadinessCode==='LOCAL_INSTALLED_IDENTITY_REBIND_REQUIRED'?'نسخه نصب‌شده نیاز به تطبیق دارد؛ «بررسی فایل» را بزن.':v?.verification_ready===true?'بررسی فایل در دسترس است؛ آمادگی نصب پس از بررسی مشخص می‌شود.':maintenanceReadinessState==='foundation_required'?'شرایط نصب به‌روزرسانی تأیید نشد؛ جزئیات را بررسی کن.':'آمادگی نصب هنوز تأیید نشده است؛ جزئیات ارتباط را بررسی کن.';
}
let publicProbeGeneration=0;
async function loadDisplayVersions(generation,fullCompleted){
 try{
  const j=await request(`${api}?section=updates_versions`);
  if(generation!==publicProbeGeneration||fullCompleted())return;
  const v=j.update_versions||{};
  displayVersions={local:String(v.local||''),public:String(v.public||'')};
  versionBadge('[data-local-current-version]',displayVersions.local);
  renderEarlyPublicVersion(displayVersions.public);
 }catch{/* The full authenticated snapshot remains independent and authoritative. */}
}
let publicProbeInFlight=null;
function loadPublicUpdateProbe(generation,fullReady){if(publicProbeInFlight?.generation===generation)return publicProbeInFlight.promise;const promise=runPublicUpdateProbe(generation,fullReady).finally(()=>{if(publicProbeInFlight?.promise===promise)publicProbeInFlight=null});publicProbeInFlight={generation,promise};return promise;}
async function runPublicUpdateProbe(generation,fullReady){
 try{
  const j=await request(`${api}?section=updates_public_probe`);
  if(generation!==publicProbeGeneration)return;
  publicLiveRefresh=j.public_update_refresh||{status:'failed'};
  if(publicLiveRefresh.status==='fresh'){
   const r=publicLiveRefresh.routine_update||{};
   if(r.active_version||r.current_version)eventFeedback('[data-public-update-feedback]','','info');
  }else if(publicLiveRefresh.status==='failed'){
   eventFeedback('[data-public-update-feedback]','نسخه وب عمومی فعلاً قابل تأیید نیست. بررسی و انتخاب فایل همچنان در دسترس است؛ نصب فقط پس از تأیید ارتباط ممکن است.','warning');
  }
  if(fullReady())renderUpdates();else renderEarlyPublicVersion(displayVersions.public);
 }catch(error){
  if(generation!==publicProbeGeneration)return;
  publicLiveRefresh={status:'failed',captured_at:new Date().toISOString(),error_code:'client_probe_failed'};
  eventFeedback('[data-public-update-feedback]','بررسی اتصال وب عمومی انجام نشد. می‌توانی فایل را انتخاب کنی و دوباره وضعیت را بررسی کنی.','warning');
  if(fullReady())renderUpdates();else renderEarlyPublicVersion(displayVersions.public);
 }
}
async function loadUpdates(msg=''){
 const generation=++publicProbeGeneration;
 publicLiveRefresh={status:'checking',captured_at:publicLiveRefresh?.captured_at||null};
 const cached=(updates?.components||[]).find(x=>x.id==='public-edge')?.current_version||displayVersions.public;versionBadge('[data-public-current-version]',cached);renderPublicVersionEvidence(cached,publicLiveRefresh,false);
 legacyLocalBlocked=true;maintenanceReady=false;maintenanceVerifyReady=false;
 for(const sel of ['[data-update-upload]','[data-legacy-local-actions]','[data-staged]']){const el=$(sel);if(el){el.hidden=true;el.inert=true}}
 const normal=$('[data-maintenance-upload]');if(normal)normal.hidden=false;
 renderUnifiedUpdaterReadiness({ready:false,verification_ready:false,panel_bound:false,state:'checking'});
 controlsDisabled(['[data-public-activate]','[data-public-repair]','[data-public-rollback]','[data-maintenance-activate]','[data-maintenance-upload] input','[data-maintenance-upload] button[type=submit]','[data-maintenance-upload] [data-file-trigger]','[data-activate]','[data-repair]','[data-rollback]','[data-discard-staged]'],true);
 let fullCompleted=false;
 void loadDisplayVersions(generation,()=>fullCompleted);
 // The signed Public version probe also runs independently of Maintenance.
 // Before the full snapshot completes it may update version text, never controls.
 void loadPublicUpdateProbe(generation,()=>fullCompleted&&!sectionError('updates'));
 root.setAttribute('aria-busy','true');
 try{
  const j=await request(`${api}?section=updates`);
  if(generation!==publicProbeGeneration)return;
  fullCompleted=true;updates=j.update_center;updatePartialErrors=j.nonfatal_errors&&typeof j.nonfatal_errors==='object'?j.nonfatal_errors:{};
  legacyLocalBlocked=j.legacy_local_blocked!==false||!!updatePartialErrors.core||!!updatePartialErrors.update_center;
  maintenanceReady=j.maintenance_updater?.ready===true&&j.maintenance_panel_bound===true&&!updatePartialErrors.core&&!updatePartialErrors.update_center&&!trackedMaintenanceKey();
  maintenanceVerifyReady=j.maintenance_updater?.verification_ready===true&&j.maintenance_verification_bound===true&&!updatePartialErrors.core&&!updatePartialErrors.update_center;
  renderUnifiedUpdaterReadiness({...j.maintenance_updater,panel_bound:j.maintenance_panel_bound===true});
  if(j.snapshot?.components)snap.components={...(snap.components||{}),...j.snapshot.components};
  if(!updatePartialErrors.update_center&&updates?.local?.current_version)displayVersions.local=String(updates.local.current_version);
  const recordedPublic=(updates?.components||[]).find(x=>x.id==='public-edge')?.current_version;
  if(recordedPublic)displayVersions.public=String(recordedPublic);
  sectionErrors.updates=null;renderUpdates();
  if(trackedMaintenanceKey())void refreshMaintenanceProgress();else {let done=null;try{done=JSON.parse(sessionStorage.getItem(maintenanceCompletedKey)||'null')}catch{}if(done?.version&&done.version===updates?.local?.current_version&&maintenanceReady&&Date.now()-Number(done.verified_at)<86400000){const host=$('[data-maintenance-progress]'),msg=$('[data-maintenance-progress-message]');if(host&&msg){host.hidden=false;msg.className='sc-alert sc-alert--success';msg.textContent=`نسخهٔ فعال ${shortVersion(done.version)} با موفقیت نصب و تأیید شد.`}}}
  setStatus('');if(msg)toast(msg);
  // The independent Public probe may already have completed; renderUpdates used its latest evidence.
 }catch(error){
  if(generation!==publicProbeGeneration)return;
  maintenanceReady=false;maintenanceVerifyReady=false;
  renderUnifiedUpdaterReadiness({ready:false,verification_ready:false,panel_bound:false});
  fullCompleted=false;updatePartialErrors={};sectionErrors.updates={message:error.message};
  renderUpdates();setStatus(error.message,true);
 }finally{if(generation===publicProbeGeneration)root.removeAttribute('aria-busy');}
}
async function loadRecovery(msg=''){const generation=++recoveryGeneration;for(const kind of ['manual','uploaded']){backupHistories[kind].sequence++;const more=$(`[data-backup-history-more="${kind}"]`);if(more)more.disabled=true;}root.setAttribute('aria-busy','true');try{const j=await request(`${api}?section=recovery`);if(generation!==recoveryGeneration)return;recovery=j.recovery;automaticBackup=j.automatic_backup||null;sectionErrors.recovery=null;renderRecovery();setStatus('');if(msg)toast(msg)}catch(e){if(generation!==recoveryGeneration)return;automaticBackup=null;sectionErrors.recovery={message:e.message};renderRecovery();setStatus(e.message,true)}finally{if(generation===recoveryGeneration)root.removeAttribute('aria-busy')}}
function forceTab(name){if(name==='maintenance')name='updates';if(!['health','updates','recovery'].includes(name))return;$$('[data-tab]').forEach(b=>b.setAttribute('aria-selected',b.dataset.tab===name?'true':'false'));$$('[data-panel]').forEach(p=>p.hidden=p.dataset.panel!==name)}const requestedTab=new URLSearchParams(location.search).get('tab');if(requestedTab)forceTab(requestedTab);
function activeTab(){return root.querySelector('[data-tab][aria-selected="true"]')?.dataset.tab||'health'}
async function refresh(msg=''){const tab=activeTab();if(tab==='updates')return loadUpdates(msg);if(tab==='recovery')return loadRecovery(msg);setStatus('');await loadHealth();setStatus('');if(msg)toast(msg)}

$('[data-refresh]')?.addEventListener('click',()=>refresh());
async function downloadSupportBundle(bundle){const box=$('[data-support-download]'),url=appPath(bundle?.download||''),name=String(bundle?.file_name||'support-bundle.json.gz');if(!url)throw new Error('مسیر دانلود بسته پشتیبانی آماده نشد.');if(box){box.hidden=false;box.replaceChildren();box.append(document.createTextNode('بسته پشتیبانی آماده است. '));const direct=el('a','sc-link','دانلود مستقیم');direct.href=url;direct.download=name;box.append(direct)}let r;try{r=await fetch(url,{cache:'no-store',credentials:'same-origin'})}catch{throw new Error('بسته ساخته شد، اما دانلود خودکار برقرار نشد؛ از «دانلود مستقیم» استفاده کن.')}if(!r.ok)throw new Error('بسته ساخته شد، اما دریافت فایل کامل نشد؛ از «دانلود مستقیم» استفاده کن.');const blob=await r.blob();if(!blob.size)throw new Error('فایل بسته پشتیبانی خالی بود؛ از «دانلود مستقیم» استفاده کن.');const objectUrl=URL.createObjectURL(blob),a=document.createElement('a');a.href=objectUrl;a.download=name;a.hidden=true;document.body.append(a);a.click();a.remove();setTimeout(()=>URL.revokeObjectURL(objectUrl),30000)}
$('[data-support]')?.addEventListener('click',async()=>{const b=$('[data-support]');b.disabled=true;try{const j=await post({action:'support_bundle'});setStatus('');await downloadSupportBundle(j.bundle)}catch(e){toast('مسیر اصلی عیب‌یابی در دسترس نبود؛ بسته مستقل بازیابی باز می‌شود.','warning','عیب‌یابی مستقل');window.location.assign(appPath('/update-rescue.php?download=diagnostics'))}finally{b.disabled=false}});
$('[data-update-upload] input[type="file"]')?.addEventListener('change',e=>{const file=e.currentTarget.files?.[0];eventFeedback('[data-local-update-feedback]',file?'فایل انتخاب شد؛ برای بررسی روی «بررسی فایل» بزن.':'','info')});
$('[data-update-upload]')?.addEventListener('submit',async e=>{e.preventDefault();const form=e.currentTarget,b=form.querySelector('button'),file=form.querySelector('input[type="file"]')?.files?.[0]||selectedLocalUpdateFile;if(!file){eventFeedback('[data-local-update-feedback]','ابتدا فایل به‌روزرسانی را انتخاب کن.','warning');return}b.disabled=true;eventFeedback('[data-local-update-feedback]','در حال بارگذاری بسته… ۰٪','info',true);try{const j=await uploadLocalPackage(file,p=>eventFeedback('[data-local-update-feedback]',`در حال بارگذاری بسته… ${L.integer(Math.round(p*100))}٪`,'info',true));await refresh();const version=shortVersion(j.staged?.version);eventFeedback('[data-local-update-feedback]','','info');toast(`بسته ${version} آماده نصب است.`,'success','به‌روزرسانی')}catch(err){eventFeedback('[data-local-update-feedback]',err.message,'danger');toast(err.message,'danger','بررسی بسته انجام نشد')}finally{b.disabled=false}});
$('[data-activate]')?.addEventListener('click',async e=>{const b=e.currentTarget;if(!await SoknaUI.confirm('نصب به‌روزرسانی','پیش از نصب، امکان بازگشت خودکار آماده می‌شود.'))return;const target=String(updates?.staged?.version||'').trim();await SoknaUI.busy(b,async()=>{eventFeedback('[data-local-update-feedback]','در حال نصب به‌روزرسانی…','info',true);try{await lifecyclePost({action:'update_activate'});location.reload()}catch(err){if(['transport_unreachable','response_unreadable'].includes(String(err?.code||''))){eventFeedback('[data-local-update-feedback]','پاسخ نهایی نصب مبهم است؛ در حال تطبیق وضعیت واقعی…','warning',true);const confirmed=await reconcileAmbiguousActivation(target);if(confirmed){toast('نصب انجام شد؛ وضعیت نهایی سامانه تأیید شد.','success','به‌روزرسانی');location.reload();return}}renderUpdateFailure(err?.payload?.details?.failure||null,true);const msg=String(err?.message||'نصب کامل نشد.');eventFeedback('[data-local-update-feedback]',msg,String(err?.code||'')==='activation_failed_recovery_mode'?'warning':'danger');toast(msg,String(err?.code||'')==='activation_failed_recovery_mode'?'warning':'danger','نصب انجام نشد');if(String(err?.code||'')==='activation_failed_recovery_mode')setTimeout(()=>location.assign(appPath('/system/?tab=updates&recovery=1')),250)}})});
$('[data-repair]')?.addEventListener('click',async e=>{const b=e.currentTarget;if(!await SoknaUI.confirm('ترمیم نصب','فایل‌های برنامه دوباره اعمال می‌شوند و اطلاعات کسب‌وکار حفظ می‌شود.'))return;await SoknaUI.busy(b,async()=>{eventFeedback('[data-local-update-feedback]','در حال ترمیم نصب…','info',true);try{await lifecyclePost({action:'update_repair'});location.reload()}catch(err){renderUpdateFailure(err?.payload?.details?.failure||null,true);eventFeedback('[data-local-update-feedback]',err.message,'danger')}})});
$('[data-discard-staged]')?.addEventListener('click',async e=>{const b=e.currentTarget;if(!await SoknaUI.confirm('لغو بسته آماده‌شده','فقط فایل Stage کنار گذاشته می‌شود؛ نسخه فعال و اطلاعات کسب‌وکار تغییر نمی‌کنند.'))return;await SoknaUI.busy(b,async()=>{try{await post({action:'update_discard'});await refresh('بسته آماده‌شده کنار گذاشته شد.')}catch(err){eventFeedback('[data-local-update-feedback]',err.message,'danger');toast(err.message,'danger','لغو Stage انجام نشد')}})});
$('[data-rollback]')?.addEventListener('click',async e=>{const b=e.currentTarget;if(!await SoknaUI.confirm('بازگشت به آخرین وضعیت سالم','وضعیت فعلی کنار گذاشته می‌شود و آخرین حالت سالم سامانه برمی‌گردد.',true))return;await SoknaUI.busy(b,async()=>{eventFeedback('[data-local-update-feedback]','در حال بازگشت به آخرین وضعیت سالم…','warning',true);try{await lifecyclePost({action:'update_rollback'});location.reload()}catch(err){eventFeedback('[data-local-update-feedback]',err.message,'danger')}})});
$('[data-public-update-upload] input[type="file"]')?.addEventListener('change',e=>{const file=e.currentTarget.files?.[0];eventFeedback('[data-public-update-feedback]',file?'فایل انتخاب شد؛ برای بررسی روی «بررسی فایل» بزن.':'','info')});
$('[data-public-update-upload]')?.addEventListener('submit',async e=>{e.preventDefault();const form=e.currentTarget,b=form.querySelector('button'),file=form.querySelector('input[type="file"]')?.files?.[0];if(!file){eventFeedback('[data-public-update-feedback]','ابتدا فایل وب عمومی را انتخاب کن.','warning');return}b.disabled=true;eventFeedback('[data-public-update-feedback]','در حال بارگذاری و بررسی بسته وب عمومی…','info',true);try{const j=await request(appPath('/system/public-update-upload.php'),{method:'POST',body:new FormData(form)}),u=j?.public_update||{},stagedVersion=String(u?.routine_update?.staged?.version||u?.update?.staged?.version||u?.staged?.version||'').trim();if(!stagedVersion){const x=new Error('Public Edge تأیید نکرد که بسته برای نصب Stage شده است. نصب شروع نمی‌شود.');x.code='public_stage_unconfirmed';throw x}await refresh();await loadPublicUpdateProbe(publicProbeGeneration,()=>!sectionError('updates'));const live=publicLiveRefresh||{},remoteStage=String(live?.routine_update?.staged?.version||live?.update?.staged?.version||'').trim();if(remoteStage!==stagedVersion){eventFeedback('[data-public-update-feedback]',`بسته ${shortVersion(stagedVersion)} روی Public آماده شد. برای فعال شدن دکمه نصب، دکمه بازخوانی با آیکون چرخش را بزن تا وضعیت زنده دوباره خوانده شود.`,'warning');toast('بسته روی Public آماده شد؛ وضعیت پنل نیاز به تازه‌سازی دارد.','warning','به‌روزرسانی وب عمومی');return}eventFeedback('[data-public-update-feedback]',`بسته ${shortVersion(stagedVersion)} روی Public بررسی و آماده شد.`,'success');toast(`بسته ${shortVersion(stagedVersion)} آماده نصب است.`,'success','به‌روزرسانی وب عمومی')}catch(err){eventFeedback('[data-public-update-feedback]',err.message,'danger');toast(err.message,'danger','بررسی بسته انجام نشد')}finally{b.disabled=false}});
for(const [sel,action,title,msg,danger] of [['[data-public-activate]','public_update_activate','نصب به‌روزرسانی وب عمومی','نسخه آماده‌شده روی وب عمومی فعال شود؟',false],['[data-public-repair]','public_update_repair','ترمیم وب عمومی','فایل‌های وب عمومی دوباره اعمال شوند؟',false],['[data-public-rollback]','public_update_rollback','بازگشت وب عمومی','وب عمومی به آخرین نسخه سالم برگردد؟',true]]){$(sel)?.addEventListener('click',async e=>{const b=e.currentTarget;if(b.disabled)return;const resume=action==='public_update_activate'?publicPendingResumeIdentity(publicLiveRefresh):null;if(!await SoknaUI.confirm(resume?'ادامه تأیید نصب وب عمومی':title,resume?`تأیید نهایی همان بسته ${shortVersion(resume.version)} ادامه پیدا کند؟`:msg,danger))return;let outcome=null;await SoknaUI.busy(b,async()=>{try{await post(resume?{action,expected_resume:resume}:{action});outcome={ok:true}}catch(err){outcome={ok:false,message:err.message}}});if(!outcome)return;b.disabled=true;if(outcome.ok){resetPackageForm('[data-public-update-upload]');eventFeedback('[data-public-update-feedback]','','info');await refresh('عملیات وب عمومی انجام شد.')}else{await refresh();eventFeedback('[data-public-update-feedback]',outcome.message,'danger')}})}
$('[data-public-emergency-code]')?.addEventListener('click',async e=>{await SoknaUI.busy(e.currentTarget,async()=>{try{const j=await post({action:'public_emergency_code_rotate'}),box=$('[data-public-emergency-secret]');box.classList.remove('sc-hidden');box.textContent=j.emergency.emergency_code||'';if(j.emergency.emergency_url)setEmergencyLink($('[data-public-emergency-link]'),j.emergency.emergency_url)}catch(err){toast(err.message,'danger','عملیات انجام نشد')}})});
function clearAutoSecrets(){['[data-auto-recovery-pass]','[data-auto-recovery-repeat]','[data-auto-public-admin-pass]'].forEach(sel=>{const e=$(sel);if(e)e.value='';});}
async function submitAutoBackup(button,action,payload){
 if(button.disabled)return;
 await SoknaUI.busy(button,async()=>{
  try{
   const response=await post({action,...payload});
   const result=response.backup_automation||{};
   eventFeedback('[data-auto-backup-action-message]',result.disabled?'زمان‌بند غیرفعال شد.':
    'درخواست ثبت شد؛ وضعیت واقعی و تأیید انتشار باید جدا بررسی شود.','info');
   await loadRecovery();
  }catch(error){eventFeedback('[data-auto-backup-action-message]',error.message,'danger');}
  finally{clearAutoSecrets();}
 });
}
$('[data-auto-configure]')?.addEventListener('click',async e=>{
 const pass=$('[data-auto-recovery-pass]').value,repeated=$('[data-auto-recovery-repeat]').value;
 const ack=$('[data-auto-recovery-ack]').checked;
 if(!ack||pass.length<16||pass!==repeated){toast('رمز بازیابی و نسخه مستقل نزد مالک باید تأیید شوند.','warning','پشتیبان‌گیری');return;}
 await submitAutoBackup(e.currentTarget,'backup_automation_configure',{
  recovery_passphrase:pass,recovery_passphrase_repeat:repeated,
  recovery_copy_confirmed:ack,public_admin_password:$('[data-auto-public-admin-pass]').value,
 });
});
$('[data-auto-renew]')?.addEventListener('click',async e=>{
 await submitAutoBackup(e.currentTarget,'backup_automation_renew',{
  public_admin_password:$('[data-auto-public-admin-pass]').value,
 });
});
$('[data-auto-disable]')?.addEventListener('click',async e=>{
 if(!await SoknaUI.confirm('غیرفعال‌سازی بکاپ خودکار','زمان‌بند متوقف می‌شود؛ بکاپ‌های تأییدشده پاک نمی‌شوند. ادامه می‌دهی؟',true))return;
 await submitAutoBackup(e.currentTarget,'backup_automation_disable',{});
});
$('[data-backup-create]')?.addEventListener('click',async e=>{if(backupOutcomeUnknown){toast('نتیجه ساخت بکاپ قبلی نامطمئن است؛ ابتدا تاریخچه نسخه‌های پشتیبان را بررسی کنید.','danger','نیاز به بررسی');return;}await SoknaUI.busy(e.currentTarget,async()=>{const pass=$('[data-backup-pass]').value;try{const disaster=$('[data-backup-disaster]')?.checked===true;const j=await post({action:'backup_create',passphrase:pass,disaster}),b=j?.backup;if(j?.success!==true||!b||typeof b.id!=='string'||!/^business-[A-Za-z0-9._-]{1,70}$/.test(b.id)||!Number.isSafeInteger(b.size_bytes)||b.size_bytes<1||typeof b.sha256!=='string'||!/^[a-f0-9]{64}$/.test(b.sha256)||b.download!=='/system/recovery-download.php?id='+encodeURIComponent(b.id))throw new Error('اطلاعات معتبر فایل پشتیبان دریافت نشد.');if(disaster&&(b.schema_version!==3||!b.content_verified_at||b.operational_ready!==false))throw new Error('احراز محتوای پشتیبان حادثه تأیید نشد.');$('[data-backup-pass]').value='';await refresh(disaster?'محتوای پشتیبان حادثه بررسی شد؛ فایل را خارج از دستگاه نگه دار.':'نسخه پشتیبان ساخته شد.');location.href=appPath(b.download)}catch(err){const rejected=err.status===422&&err.code==='weak_passphrase'&&err.payload?.success===false;backupOutcomeUnknown=!rejected;toast(rejected?err.message:'نتیجه ساخت بکاپ تأیید نشد؛ پیش از ساخت دوباره، تاریخچه را بررسی و سپس صفحه را تازه کنید. '+err.message,'danger','نیاز به بررسی');}})});
// History rows are not verification receipts. Select a stored ID, then require
// fresh password/stream verification; never reuse an old target-ready result.
function selectHistoryBackup(id){
 if(restoreBusy||restoreComplete||restoreOutcomeUnknown||sectionError('recovery')||typeof id!=='string'||!/^(?:business|uploaded)-[A-Za-z0-9._-]{1,70}$/.test(id))return;
 ++restoreEpoch;restoreChecked=false;restoreFileName=id;
 const input=$('[data-recovery-upload] input[type=file]');if(input)input.value='';
 $('[data-restore-id]').value=id;$('[data-restore-pass]').value='';
 restoreMessage(`فایل ${id} انتخاب شد. رمز را وارد کن و محتوا را بررسی کن.`);syncRestoreControls();$('[data-restore-pass]')?.focus();
}
function verifiedBackupMessage(m,id){
 if(m.stream_verified!==true)return 'اعتبار کامل فایل تأیید نشد.';if(m.schema_version===3)return 'محتوای فایل حادثه احراز شد. بازیابی این قرارداد از مرورگر مجاز نیست؛ نیازمند مسیر مستقل حادثه و جداسازی صف چاپ است.';
 const source=typeof m.source_installation_id==='string'&&/^[a-zA-Z0-9._:-]{1,128}$/.test(m.source_installation_id)?m.source_installation_id:'در مانفیست قابل تأیید نیست';
 const created=validEvidenceInstant(m.created_at)!==null?(L.instantDateTime||L.dateTime)(m.created_at):'نامعلوم';
 const result=m.target_ready===true?'محتوای فایل و بررسی اولیه مقصد تأیید شد. شرایط مقصد هنگام بازیابی دوباره بررسی می‌شود.':'محتوای فایل تأیید شد، اما مقصد آماده نیست. '+(m.target_issue?.message||'');
 return `${result} · فایل: ${id} · مبدأ در مانفیست رمزگشایی‌شده: ${source} · تاریخ ایجاد: ${created}`;
}
function syncRestoreControls(){
 const blocked=restoreBusy||restoreComplete||restoreOutcomeUnknown||!!sectionError('recovery');
 const id=$('[data-restore-id]')?.value||'',pass=$('[data-restore-pass]')?.value||'';
 controlsDisabled(['[data-recovery-upload] button','[data-recovery-upload] input','[data-restore-pass]','[data-backup-create]','[data-backup-select]'],blocked);
 if($('[data-backup-inspect]'))$('[data-backup-inspect]').disabled=blocked||!id||!pass;
 if($('[data-backup-restore]'))$('[data-backup-restore]').disabled=blocked||!id||!pass||!restoreChecked;
}
function restoreMessage(message,tone='info'){const box=$('[data-backup-manifest]');if(!box)return;box.className=`sc-alert sc-alert--${tone}`;box.textContent=message;}
$('[data-recovery-upload] input[type=file]')?.addEventListener('change',()=>{++restoreEpoch;restoreChecked=false;restoreFileName='';$('[data-restore-id]').value='';$('[data-restore-pass]').value='';restoreMessage('فایل جدید را بارگذاری کن.');syncRestoreControls()});
$('[data-restore-pass]')?.addEventListener('input',()=>{++restoreEpoch;restoreChecked=false;restoreMessage($('[data-restore-id]').value?'رمز را وارد کن و فایل را بررسی کن.':'ابتدا فایل را بارگذاری کن.');syncRestoreControls()});
$('[data-recovery-upload]')?.addEventListener('submit',async e=>{e.preventDefault();if(restoreBusy||restoreComplete||restoreOutcomeUnknown)return;const form=e.currentTarget,body=new FormData(form),epoch=++restoreEpoch;restoreChecked=false;restoreFileName='';$('[data-restore-id]').value='';restoreBusy=true;syncRestoreControls();restoreMessage('در حال بارگذاری فایل…');try{const j=await request(appPath('/system/recovery-upload.php'),{method:'POST',headers:{'X-CSRF-Token':csrf},body});if(epoch!==restoreEpoch)return;$('[data-restore-id]').value=j.backup.id;restoreFileName=j.backup.file_name||j.backup.id;restoreMessage('فایل بارگذاری شد. رمز را وارد کن و فایل را بررسی کن.');if(activeTab()==='recovery')void loadRecovery();}catch(err){if(epoch===restoreEpoch)restoreMessage(err.status===413?'حجم فایل از سقف بارگذاری بیشتر است.':err.message,'danger')}finally{restoreBusy=false;syncRestoreControls()}});
$('[data-backup-inspect]')?.addEventListener('click',async()=>{if(restoreBusy||restoreComplete||restoreOutcomeUnknown||!$('[data-restore-id]').value||!$('[data-restore-pass]').value)return;const epoch=++restoreEpoch;restoreChecked=false;restoreBusy=true;syncRestoreControls();restoreMessage('در حال بررسی رمز، محتوا و سازگاری مقصد…');try{const id=$('[data-restore-id]').value;const j=await post({action:'backup_inspect',id,passphrase:$('[data-restore-pass]').value});if(epoch!==restoreEpoch||id!==$('[data-restore-id]').value)return;const m=j.manifest||{};restoreChecked=m.schema_version!==3&&m.stream_verified===true&&m.target_ready===true;restoreMessage(verifiedBackupMessage(m,id),restoreChecked?'success':'warning')}catch(err){if(epoch===restoreEpoch)restoreMessage(err.message,'danger')}finally{restoreBusy=false;syncRestoreControls()}});
$('[data-backup-restore]')?.addEventListener('click',async()=>{if(restoreBusy||restoreComplete||restoreOutcomeUnknown||!restoreChecked)return;const epoch=restoreEpoch,id=$('[data-restore-id]').value;restoreBusy=true;syncRestoreControls();try{if(!await SoknaUI.confirm('بازیابی اطلاعات',`فایل ${restoreFileName} روی مقصد تأییدشده بازیابی می‌شود. ادامه می‌دهی؟`,true)||epoch!==restoreEpoch||!restoreChecked)return;restoreChecked=false;restoreMessage('در حال بازیابی اطلاعات…');const j=await post({action:'backup_restore',id,passphrase:$('[data-restore-pass]').value}),r=j?.restore;if(j?.success!==true||!r||r.restored!==true||typeof r.source_installation_id!=='string'||!r.source_installation_id.trim()||!Number.isSafeInteger(r.table_count)||r.table_count<1||!Number.isSafeInteger(r.row_count)||r.row_count<0||r.machine_identity_reprovision_required!==true||typeof r.public_authority_fence_confirmed!=='boolean'||typeof r.recovery_receipt_finalization_pending!=='boolean')throw new Error('رسید معتبر بازیابی دریافت نشد. فایل: '+id);if(r.recovery_receipt_finalization_pending){restoreOutcomeUnknown=true;restoreMessage('داده‌ها بازیابی شده‌اند اما نهایی‌سازی رسید کامل نیست؛ بازیابی را تکرار نکنید و از بخش پشتیبانی پیگیری کنید. فایل: '+id,'danger');return;}restoreComplete=true;$('[data-restore-pass]').value='';restoreMessage('اطلاعات بازیابی شد. هویت دستگاه باید دوباره تنظیم شود. '+(r.public_authority_fence_confirmed?'محدودیت اتصال وب عمومی تأیید شد.':'محدودیت اتصال وب عمومی تأیید نشده؛ اتصال را بررسی کن.')+(r.media_warning?' این نسخه قدیمی شامل فایل تصاویر خصوصی نیست.':''),'warning');const link=el('a','sc-button sc-button--secondary','ورود مجدد');link.href=appPath('/logout.php?restored=1');$('[data-backup-manifest]').append(document.createElement('br'),link)}catch(err){const rejected=err.payload?.success===false&&err.status>=400&&err.status<500&&['weak_passphrase','backup_missing','invalid_backup','schema_incompatible','target_changed'].includes(err.code);restoreOutcomeUnknown=!rejected;restoreChecked=false;restoreMessage(rejected?err.message:'نتیجه بازیابی قطعی نیست؛ بازیابی را تکرار نکنید. وضعیت مقصد را از مسیر پشتیبانی بررسی کنید. فایل: '+id+' · '+err.message,'danger')}finally{restoreBusy=false;syncRestoreControls()}});
syncRestoreControls();
root.addEventListener('sokna:tabchange',event=>{const tab=event.detail?.tab;if(tab!=='recovery'&&!restoreComplete&&!restoreOutcomeUnknown){++restoreEpoch;restoreChecked=false;restoreFileName='';const id=$('[data-restore-id]');if(id)id.value='';const pass=$('[data-restore-pass]');if(pass)pass.value='';restoreMessage('برای بازیابی دوباره فایل را بارگذاری و بررسی کن.');syncRestoreControls()}if(tab==='updates')loadUpdates();else if(tab==='recovery')loadRecovery();else if(tab==='health')loadHealth()});
if(activeTab()==='updates')loadUpdates();else if(activeTab()==='recovery')loadRecovery();else loadHealth();
})();
