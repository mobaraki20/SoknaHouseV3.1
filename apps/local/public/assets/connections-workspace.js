(()=>{'use strict';const root=document.querySelector('[data-connections-workspace]');if(!root)return;const api=root.dataset.api,csrf=root.dataset.csrf,$=(s,c=root)=>c.querySelector(s),$$=(s,c=root)=>[...c.querySelectorAll(s)],L=window.SoknaLocale||{dateTime:v=>'—',instantDateTime:v=>'—',integer:v=>String(v??'')};let snap=null,originRebindPreview=null,replacementPreflight=null,refreshGeneration=0,connectionReadValid=false,windowsSecretId="",windowsSecretTimer=null;const dirty=new Set(),formRevision={accommodation:0,lan:0};const toast=(m,tone='success',title='')=>window.SoknaUI?.toast?.(m,{tone,title});
const elapsed=v=>{if(v==null||!Number.isFinite(Number(v))||Number(v)<0)return 'نامشخص';const n=Number(v);return n<60?`${L.integer(Math.round(n))} ثانیه`:n<3600?`${L.integer(Math.round(n/60))} دقیقه`:n<86400?`${L.integer(Math.round(n/3600))} ساعت`:`${L.integer(Math.round(n/86400))} روز`};
const status=m=>{const x=$('[data-status]');if(!x)return;x.textContent=m||'';x.hidden=!m};const feedback=(scope,m='',bad=true)=>{const x=$(`[data-${scope}-feedback]`);if(!x)return;x.textContent=m;x.hidden=!m;x.classList.remove('sc-alert--danger','sc-alert--success','sc-alert--warning','sc-alert--info');x.classList.add(bad===true?'sc-alert--danger':typeof bad==='string'?'sc-alert--'+bad:'sc-alert--info')};const badge=(el,text,tone='neutral')=>{if(!el)return;el.textContent=text;el.className='sc-badge'+(tone==='neutral'?'':` sc-badge--${tone}`)};
async function request(url,opt={}){let r;try{r=await fetch(url,{cache:'no-store',credentials:'same-origin',...opt})}catch{throw new Error('ارتباط با سامانه برقرار نشد.')}let j={};try{j=await r.json()}catch{throw new Error('پاسخ سامانه قابل خواندن نیست.')}if(!r.ok||j.success===false)throw new Error((j.message||'عملیات انجام نشد.')+(j.support_id?` · کد پیگیری ${j.support_id}`:''));return j}const post=async payload=>{const action=String(payload.action||''),readOnly=['public_move_status','public_move_source_queue'].includes(action);if(!readOnly&&!connectionReadValid)throw new Error('ابتدا وضعیت معتبر اتصال‌ها را بازخوانی کن.');const scope=action.startsWith('windows_services_')?'windows_services':action.startsWith('public_')?'public_edge':action.startsWith('accommodation_')?'accommodation':action.startsWith('lan_staff_')?'lan_staff':'';if(!readOnly&&scope&&snap?.errors?.[scope]&&!action.startsWith('public_move_'))throw new Error('اطلاعات این اتصال در دسترس نیست؛ ابتدا آن را بازخوانی کن.');return request(api,{method:'POST',headers:{'Content-Type':'application/json','X-CSRF-Token':csrf},body:JSON.stringify({...payload,csrf_token:csrf})})};
function accommodationProbe(){const a=snap?.accommodation;if(!connectionReadValid||snap?.errors?.accommodation||dirty.has('accommodation')||a?.enabled!==true||a.configured!==true||typeof a.base_url!=='string'||!a.base_url||!/^([a-f0-9]{12})$/.test(a.key_fingerprint||''))return null;return {revision:formRevision.accommodation,generation:refreshGeneration,base:a.base_url,fingerprint:a.key_fingerprint};}
function accommodationProbeCurrent(probe){const now=accommodationProbe();return now!==null&&now.revision===probe.revision&&now.generation===probe.generation&&now.base===probe.base&&now.fingerprint===probe.fingerprint;}
function updateAccommodationTestAvailability(){const test=$('[data-accommodation-test]');if(test)test.disabled=accommodationProbe()===null||test.dataset.soknaBusy==='1';}
function renderAccommodation(){if(!$('[data-accommodation-form]'))return;const a=snap.accommodation||{},err=snap.errors?.accommodation;badge($('[data-accommodation-badge]'),err?'در دسترس نیست':a.enabled?(a.configured?'تنظیم‌شده':'ناقص'):'غیرفعال',err?'danger':a.enabled&&a.configured?'neutral':a.enabled?'warning':'neutral');if(!dirty.has('accommodation')){$('[data-accommodation-url]').value=a.base_url||'';}$('[data-accommodation-key-state]').textContent=a.credential_saved?'کلید اتصال ذخیره شده است؛ برای حفظ آن فیلد را خالی بگذار.':'کلیدی ذخیره نشده است.';const fp=$('[data-accommodation-fingerprint]');if(fp){const value=String(a.key_fingerprint||'');fp.textContent=value?`اثر انگشت کلید: ${value}`:'';fp.hidden=!value}updateAccommodationTestAvailability();if(err)feedback('accommodation',err.message||'وضعیت اتصال در دسترس نیست.',true);else if(dirty.has('accommodation'))feedback('accommodation','ابتدا تغییرات را ذخیره کن؛ آزمایش روی تنظیمات ذخیره‌شده انجام می‌شود.',false);else feedback('accommodation','',true)}
function publicLabel(s){return ({ok:'متصل',configured_unprobed:'تنظیم‌شده',attention:'نیازمند بررسی',not_configured:'متصل نیست',unavailable:'در دسترس نیست'})[s]||'در حال بررسی'}
const publicChannelLabels={installation:'اعتماد اتصال',auth:'ورود کارکنان',guest_publish:'محتوای منو',availability:'قابلیت سفارش و موجودی',guest_media:'تصاویر منو',read_models:'پنل راه‌دور',heartbeat:'ارتباط زنده'};
const shortVersion=v=>{const raw=String(v||'').trim(),sem=raw.match(/^v?(\d+\.\d+\.\d+)(?:$|[-+])/),build=raw.match(/(?:^|[-+])workspace\.([0-9]+[a-z]+[0-9]*)(?:[-+.]|$)/i);return sem?sem[1]:build?build[1].toUpperCase():raw||'—'};
function renderPublicChannels(p){const body=$('[data-public-channels]');if(!body)return;body.replaceChildren();const rows=(Array.isArray(p.sync_channels)?p.sync_channels:[]).filter(row=>Object.hasOwn(publicChannelLabels,String(row.channel||'')));if(!rows.length){const tr=document.createElement('tr');const td=document.createElement('td');td.colSpan=4;td.textContent='هنوز سابقه همگام‌سازی ثبت نشده است.';tr.append(td);body.append(tr);return}rows.forEach(row=>{const tr=document.createElement('tr'),detail=row.detail||{},media=row.channel==='guest_media',superseded=row.superseded===true,ok=row.status==='ok'&&!superseded,pending=media&&ok&&detail.complete===false,error=row.status==='error'&&!superseded;const section=document.createElement('td');section.dataset.label='بخش';section.textContent=publicChannelLabels[row.channel]||row.channel;const state=document.createElement('td');state.dataset.label='وضعیت';const stateBadge=document.createElement('span');stateBadge.className='sc-badge '+(pending?'sc-badge--warning':ok?'sc-badge--success':error?'sc-badge--danger':'');stateBadge.textContent=superseded?'جایگزین‌شده':pending?'در حال تکمیل':ok?'به‌روز':error?(media?'نیازمند تلاش دوباره':'خطا'):'—';state.append(stateBadge);const success=document.createElement('td');success.dataset.label='آخرین موفقیت';success.textContent=row.last_success_at?(L.instantDateTime||L.dateTime)(row.last_success_at):'—';const detailCell=document.createElement('td');detailCell.dataset.label='جزئیات';detailCell.textContent=superseded?'Transport V2 فعال است؛ این مسیر قدیمی دیگر معیار سلامت نیست.':pending?`${L.integer(detail.missing_count||0)} تصویر باقی مانده`:detail.code?`کد ${detail.code}${detail.support_id?` · پیگیری ${detail.support_id}`:''}`:ok?'تأیید شده':'—';if(row.last_http_status)detailCell.title=`HTTP ${row.last_http_status}`;tr.append(section,state,success,detailCell);body.append(tr)})}
function setPublicSignal(key,value,helper=''){const a=$(`[data-public-signal="${key}"]`),b=$(`[data-public-signal-help="${key}"]`);if(a)a.textContent=value;if(b)b.textContent=helper||'—'}
function relayStatusLabel(v){return ({ok:'تأیید شده',pending:'در حال اجرا',stale:'قدیمی',failed:'ناموفق',not_seen:'هنوز مشاهده نشده'})[String(v||'')]||'نامشخص'}
function relayCountsKnown(relay){return !!relay&&!relay.error&&['queued','claimed','claimed_stale','expired_due'].every(k=>Number.isSafeInteger(relay[k])&&relay[k]>=0)}
function renderPublic(){
  const p=snap.public_edge||{},err=snap.errors?.public_edge,state=err?'unavailable':String(p.status||'not_configured');
  badge($('[data-public-badge]'),publicLabel(state),state==='ok'?'success':state==='attention'||state==='unavailable'?'warning':'neutral');
  $('[data-public-url]').textContent=p.base_url||p.base_origin||'—';$('[data-public-sync-at]').textContent=p.last_sync_at?(L.instantDateTime||L.dateTime)(p.last_sync_at):'—';
  const version=$('[data-public-version]');version.textContent=err?'—':shortVersion(p.version);version.title=err?'نسخه زنده تأیید نشده است.':(p.version||'');const source=$('[data-public-version-source]');if(source)source.textContent=err||!p.version?'نسخه تأیید نشده':p.version_source==='live'?'نسخه زنده مقصد':'آخرین نسخه خوانده‌شده از همین اتصال';renderPublicChannels(p);
  const paired=!!String(p.base_url||'').trim()&&state!=='not_configured';
  const authority=snap.public_authority||{},phase=String(authority.phase||'unknown'),authorityKnown=!snap.errors?.public_authority&&['active','reenroll_required','resync_required'].includes(phase),initialAllowed=authorityKnown&&phase==='active'&&!paired&&!err;
  const initialCard=$('[data-public-initial-pair-card]');if(initialCard)initialCard.hidden=!initialAllowed;const sync=$('[data-public-sync]'),probe=$('[data-public-probe]');if(sync)sync.disabled=!paired||!!err||!authorityKnown||phase==='reenroll_required';if(probe)probe.disabled=!paired||!!err||!authorityKnown||phase!=='active';
  const initial=$('[data-public-pair]');if(initial){initial.disabled=!initialAllowed;initial.title=initialAllowed?'':'اتصال اولیه در وضعیت فعلی مجاز نیست.';}
  const pairCode=$('[data-public-pair-code]');if(pairCode)pairCode.disabled=!initialAllowed;
  const takeover=authority.device_takeover||{},takeoverCard=$('[data-device-takeover-card]'),takeoverStart=$('[data-device-takeover-start]'),takeoverResume=$('[data-device-takeover-resume]');
  const canStart=authorityKnown&&!err&&phase==='reenroll_required'&&takeover.available===true,canResume=authorityKnown&&!err&&takeover.pending===true;
  if(takeoverCard)takeoverCard.hidden=!(canStart||canResume);
  if(takeoverStart)takeoverStart.disabled=!canStart;
  if(takeoverResume){takeoverResume.hidden=!canResume;takeoverResume.disabled=!canResume;}
  const takeoverForm=$('[data-device-takeover-form]');if(takeoverForm)takeoverForm.hidden=!canStart;
  const takeoverPending=$('[data-device-takeover-pending]');if(takeoverPending)takeoverPending.hidden=!canResume;
  const takeoverIds=$('[data-device-takeover-identities]');if(takeoverIds){const hint=takeover.restored_source||{};takeoverIds.textContent=hint.source_installation_id&&hint.target_installation_id?`${hint.source_installation_id} → ${hint.target_installation_id}`:'';}
  const moveSurface=$('[data-public-move-surface]');if(moveSurface)moveSurface.hidden=!authorityKnown||(!paired&&authority.configured!==true)||takeover.pending===true||takeover.other_recovery_pending===true;
  const recovery=$('[data-public-device-recovery]'),message=$('[data-public-device-recovery-message]'),guide=$('[data-public-device-recovery-guide]');
  if(recovery)recovery.hidden=authorityKnown&&phase==='active';
  if(message)message.textContent=!authorityKnown?'وضعیت بازیابی تأیید نشده است؛ ابتدا اطلاعات اتصال را بازخوانی کنید.':phase==='resync_required'?'اعتبار اتصال ثبت شده است؛ همگام‌سازی و پذیرش نهایی هنوز لازم است.':paired?'بازیابی اعتبار اتصال لازم است؛ ابزارهای بازیابی کنترل‌شده را بررسی کنید.':'اطلاعات بازیابی شده‌اند اما اعتبار اتصال هنوز ثبت نشده است. انتقال شناسه دستگاه به مسیر کنترل‌شده نیاز دارد؛ اتصال اولیه را انجام ندهید.';
  if(guide)guide.hidden=!authorityKnown||!paired||!!err||phase!=='reenroll_required';
  if(!authorityKnown||phase!=='active')badge($('[data-public-badge]'),!authorityKnown?'وضعیت بازیابی نامشخص':phase==='resync_required'?'همگام‌سازی بازیابی لازم است':'بازیابی اتصال لازم است','warning');
  const a=p.automatic_relay||{},relay=p.relay||{},queued=Number(relay.queued||0),expired=Number(relay.expired_due||0),claimed=Number(relay.claimed||0),staleClaimed=Number(relay.claimed_stale||0),age=p.relay_oldest_queued_age_seconds;
  const outboundOk=Number(p.sync_error_count||0)===0&&!!p.last_sync_at,outboundLabel=!p.last_sync_at?'هنوز ثبت نشده':Number(p.sync_error_count||0)>0?'نیازمند بررسی':'آخرین ارسال موفق';
  setPublicSignal('outbound',outboundLabel,p.last_sync_at?`آخرین همگام‌سازی ${(L.instantDateTime||L.dateTime)(p.last_sync_at)}`:'سابقه‌ای ثبت نشده');
  setPublicSignal('relay',relayStatusLabel(a.status),`${a.trigger_key?`مسیر ${a.trigger_key}`:'Runtime relay'}${a.age_seconds!=null?` · ${elapsed(a.age_seconds)} قبل`:''}${a.correlation_id?` · پیگیری ${String(a.correlation_id).slice(0,16)}`:''}`);
  setPublicSignal('heartbeat',p.edge_local_fresh===true?'تازه':p.edge_local_fresh===false?'تازه نشده':'نامشخص',p.edge_heartbeat_age_seconds!=null?`${elapsed(p.edge_heartbeat_age_seconds)} از آخرین ارتباط`:'زمان آخرین ارتباط در دسترس نیست');
  const active=queued+claimed+staleClaimed,queueKnown=!err&&p.relay_known===true&&relayCountsKnown(relay),queueFresh=queueKnown&&p.relay_fresh===true;setPublicSignal('queue',!queueKnown?'نامشخص':!queueFresh?'آخرین وضعیت ثبت‌شده':active?`${L.integer(active)} درخواست فعال`:'صف خالی',!queueKnown?'اطلاعات معتبر صف دریافت نشده است.':`${!queueFresh?'اطلاعات غیرزنده · ':''}${L.integer(active)} درخواست فعال · ${L.integer(staleClaimed)} lease قابل بازیابی · ${L.integer(expired)} منقضی${age!=null?` · قدیمی‌ترین ${elapsed(age)}`:''}`);

  // Automatic relay, heartbeat freshness and explicit outbound sync are independent signals.
  // Only a concrete actionable failure owns the red feedback area; degraded evidence stays in
  // the status cards above so a successful manual sync is never presented as a contradiction.
  let issue=err?.message||'';
  if(!issue&&queueFresh&&p.relay_queue_stalled)issue=`صف برگشتی Public متوقف مانده · ${L.integer(active)} درخواست فعال${age!=null?` · قدیمی‌ترین ${elapsed(age)}`:''}.`;
  else if(!issue&&Number(p.sync_error_count||0)>0)issue=`${L.integer(p.sync_error_count)} کانال همگام‌سازی خطا دارد.`;
  else if(!issue&&p.probe_error)issue=`آزمایش زنده Public کامل نشد · ${p.probe_error}`;
  feedback('public',issue,true);
  const detail=$('[data-public-relay-detail]');if(detail){const kinds=(Array.isArray(relay.queue_by_kind)?relay.queue_by_kind:[]).filter(x=>Number(x.queued||0)+Number(x.expired_due||0)+Number(x.claimed||0)+Number(x.claimed_stale||0)>0).slice(0,5);const parts=[`صف: ${L.integer(queued)} در انتظار`,`در حال پردازش: ${L.integer(claimed)}`,`lease قابل بازیابی: ${L.integer(staleClaimed)}`,`منقضی: ${L.integer(expired)}`];if(kinds.length)parts.push('ترکیب: '+kinds.map(x=>`${x.kind}: ${L.integer(Number(x.queued||0)+Number(x.claimed||0)+Number(x.claimed_stale||0))} فعال${Number(x.expired_due||0)>0?` / ${L.integer(x.expired_due)} منقضی`:''}`).join(' · '));if(a.exception_fingerprint)parts.push(`اثر خطا: ${a.exception_fingerprint}`);detail.textContent=queueKnown?parts.join(' — '):'اطلاعات صف هنوز تأیید نشده است.';detail.hidden=state==='not_configured'}
}
function renderOriginTransition(){const t=snap.public_origin_transition||{},active=t.active===true&&String(t.old_origin_grace_state||'')==='active',box=$('[data-public-origin-transition]'),detail=$('[data-public-origin-transition-detail]'),close=$('[data-public-origin-transition-close]'),badgeEl=$('[data-public-origin-transition-badge]');if(badgeEl)badge(badgeEl,active?'انتقال باز':t.status_unavailable?'نامشخص':'آماده',active?'warning':t.status_unavailable?'warning':'success');if(box)box.hidden=!active;if(detail&&active){const kind=String(t.transition_kind||'')==='cross_origin'?'تغییر دامنه/origin':'تغییر مسیر روی همان origin';const effects=[];if(t.reauthentication_required)effects.push('ورود دوباره');if(t.pwa_reinstall_required)effects.push('نصب/انتقال PWA');if(t.push_resubscribe_required)effects.push('فعال‌سازی دوباره Push');detail.textContent=`${kind} · از ${t.current_base_url||'—'} به ${t.target_base_url||'—'}${effects.length?` · نیازمند: ${effects.join('، ')}`:''}`;}const retry=$('[data-public-origin-transition-complete]'),pending=t.push_rebind_pending===true||String(t.phase||'')==='committed';if(retry){retry.hidden=!active||!pending;retry.disabled=!active||!['committed','finalized'].includes(String(t.phase||''))}if(close)close.disabled=!active||pending||String(t.phase||'')!=='finalized';const target=$('[data-public-origin-target]'),current=String(snap.public_edge?.base_url||snap.public_edge?.base_origin||'');if(target&&!target.value.trim()&&current)target.value=current;}
function showOriginPreview(r){const box=$('[data-public-origin-preview]');if(!box)return;if(!r){box.hidden=true;box.textContent='';return}const kind=String(r.transition_kind||'')==='cross_origin'?'تغییر origin/domain':'همان origin با مسیر جدید',needs=[];if(r.reauthentication_required)needs.push('ورود دوباره');if(r.pwa_reinstall_required)needs.push('انتقال/نصب PWA');if(r.push_resubscribe_required)needs.push('Push جدید');if(r.service_worker_reconcile_required)needs.push('Service Worker reconciliation');box.textContent=`پیش‌بررسی موفق: ${kind}. مقصد همان Public instance و Health/PWA سالم است.${needs.length?` اثرها: ${needs.join('، ')}.`:''} تا پایان تأیید، مسیر قدیمی برای انتقال نگه داشته می‌شود.`;box.hidden=false;}
function renderLanStaff(){const l=snap.lan_staff||{},err=snap.errors?.lan_staff,enabled=!!l.enabled,configured=!!l.configured;badge($('[data-lan-staff-badge]'),err?'در دسترس نیست':enabled?(configured?'تنظیم‌شده':'ناقص'):'غیرفعال',err?'danger':enabled&&configured?'neutral':enabled?'warning':'neutral');if(!dirty.has('lan')){$('[data-lan-staff-enabled]').checked=enabled;$('[data-lan-staff-url]').value=l.base_url||'';}const detail=$('[data-lan-staff-detail]');if(detail){const parts=[];parts.push('همکاران: اولویت شبکه داخلی، جایگزین خودکار وب عمومی');parts.push('مهمان: اولویت وب عمومی');if(enabled&&configured)parts.push('اتصال واقعی گوشی هنوز از این صفحه تأیید نمی‌شود');if(l.allowed_origin)parts.push(`Origin مجاز: ${l.allowed_origin}`);if(l.source)parts.push(`منبع تنظیم: ${l.source}`);detail.textContent=parts.join(' · ')}let issue=err?.message||'';if(!issue&&enabled&&!configured){if(l.error_code)issue=`تنظیم LAN معتبر نیست · ${l.error_code}`;else if(l.separate_from_public===false)issue='آدرس LAN باید از origin وب عمومی جدا باشد.';else issue='برای فعال‌کردن LAN، یک آدرس داخلی معتبر لازم است.'}feedback('lan-staff',issue,true)}
function windowsLabel(state){return ({not_created:'کدی ساخته نشده',issued:'کد ساخته شده',exchanged:'در حال تکمیل',confirmed:'راه‌اندازی کامل',canceled:'لغو شده',cancelled:'لغو شده',expired:'منقضی',superseded:'جایگزین شده',retired:'بازنشسته',unavailable:'در دسترس نیست'})[state]||'در حال بررسی'}function componentStateLabel(state){return ({observed_recently:'متصل و فعال',ok:'متصل و فعال',running:'در حال اجرا',starting:'در حال راه‌اندازی',degraded:'نیازمند بررسی',observed_stale:'ارتباط قدیمی',unavailable:'در دسترس نیست',not_seen:'هنوز دیده نشده'})[state]||'در حال بررسی'}
function agentState(a){if(Number(a.active)!==1)return ['بازنشسته','neutral'];const s=String(a.connection_status||'');if(s==='connected')return ['متصل','success'];if(s==='stale')return ['ارتباط قدیمی','warning'];if(s==='never_connected')return ['هنوز متصل نشده','warning'];return ['نیازمند بررسی','warning']}
function renderWindowsConnections(agents){const box=$('[data-windows-connections]');if(!box)return;box.replaceChildren();if(!agents.length){const e=document.createElement('div');e.className='sc-empty';e.textContent='هنوز Print Agent ثبت نشده است.';box.append(e);return}const active=agents.filter(a=>Number(a.active)===1&&!a.retired_at),archived=agents.filter(a=>Number(a.active)!==1||a.retired_at),history=document.createElement('details');history.className='sc-history-archive';const archivedBox=document.createElement('div');archivedBox.className='sc-history-archive__body';active.concat(archived).forEach(a=>{const row=document.createElement('article');row.className='sc-list-item';const head=document.createElement('div');head.className='sc-list-item__head';const title=document.createElement('strong');title.textContent=a.name||`Agent ${a.id}`;const st=document.createElement('span'),[label,tone]=agentState(a);badge(st,label,tone);head.append(title,st);const meta=document.createElement('div');meta.className='sc-list-item__meta';const parts=[`شناسه ${L.integer(a.id||0)}`];if(a.hostname)parts.push(a.hostname);if(a.agent_version)parts.push(`نسخه ${a.agent_version}`);if(a.last_heartbeat_at)parts.push(`آخرین ارتباط ${(L.instantDateTime||L.dateTime)(a.last_heartbeat_at)}`);if(a.retired_at)parts.push(`بازنشسته ${(L.instantDateTime||L.dateTime)(a.retired_at)}`);meta.textContent=parts.join(' · ');row.append(head,meta);if(Number(a.active)===1){const actions=document.createElement('div');actions.className='sc-actions';const b=document.createElement('button');b.type='button';b.className='sc-button sc-button--secondary';b.dataset.windowsRetireAgent=String(a.id);b.textContent=String(a.connection_status||'')==='connected'?'قطع و بازنشسته‌کردن':'حذف اتصال قدیمی';actions.append(b);row.append(actions)}(Number(a.active)===1&&!a.retired_at?box:archivedBox).append(row)});if(archived.length){const label=document.createElement('summary');label.textContent=`آرشیو سرویس‌های قبلی (${L.integer(archived.length)})`;history.append(label,archivedBox);box.append(history)}}
function renderWindowsHistory(w){const box=$('[data-windows-pairing-history]');if(!box)return;box.replaceChildren();const rows=Array.isArray(w.history)?w.history:[];if(!rows.length){const e=document.createElement('div');e.className='sc-empty';e.textContent='سابقه Pairing ثبت نشده است.';box.append(e);return}const current=rows.filter(t=>!['retired','superseded','canceled','cancelled','expired'].includes(String(t.state||''))),archived=rows.filter(t=>['retired','superseded','canceled','cancelled','expired'].includes(String(t.state||''))),archive=document.createElement('details'),body=document.createElement('div');archive.className='sc-history-archive';body.className='sc-history-archive__body';current.concat(archived).forEach(t=>{const row=document.createElement('div');row.className='sc-list-item';const h=document.createElement('div');h.className='sc-list-item__head';const title=document.createElement('strong');title.textContent=t.display_name||`Agent ${t.print_agent_id||'—'}`;const st=document.createElement('span');badge(st,windowsLabel(String(t.state||'')),String(t.state||'')==='confirmed'?'success':['issued','exchanged'].includes(String(t.state||''))?'warning':'neutral');h.append(title,st);const meta=document.createElement('div');meta.className='sc-list-item__meta';const parts=[t.mode==='token_rotation'?'اتصال مجدد / تعویض توکن':'اتصال اولیه'];if(Number.isSafeInteger(Number(t.print_agent_id))&&Number(t.print_agent_id)>0)parts.push(`شناسه Agent ${L.integer(t.print_agent_id)}`);const pairing=String(t.pairing_id||'');if(/^wsp-[a-f0-9]{24}$/.test(pairing))parts.push(`شناسه اتصال ${pairing.slice(-8)}`);if(t.created_at)parts.push((L.instantDateTime||L.dateTime)(t.created_at));if(t.retired_at)parts.push(`بازنشسته ${(L.instantDateTime||L.dateTime)(t.retired_at)}`);meta.textContent=parts.join(' · ');row.append(h,meta);(archived.includes(t)?body:box).append(row)});if(archived.length){const summary=document.createElement('summary');summary.textContent=`آرشیو سوابق اتصال (${L.integer(archived.length)})`;archive.append(summary,body);box.append(archive)}}
function windowsTicketActive(w){return !!w&&['issued','exchanged'].includes(w.state)&&w.active===true&&typeof w.pairing_id==='string'&&w.pairing_id.length>0&&Number.isFinite(w.seconds_remaining)&&w.seconds_remaining>0}
function hideWindowsSecret(){windowsSecretId='';if(windowsSecretTimer!==null)clearTimeout(windowsSecretTimer);windowsSecretTimer=null;const secret=$('[data-windows-secret]'),code=$('[data-windows-code]');if(secret)secret.hidden=true;if(code)code.textContent='';}
function renderWindows(){const w=snap.windows_services||{},runtime=snap.windows_runtime||{},err=snap.errors?.windows_services,runtimeErr=snap.errors?.windows_runtime,state=err?'unavailable':String(w.state||'not_created');$('[data-windows-url]').textContent=w.local_base_url||'—';const provision=$('[data-windows-provisioning]');if(provision)provision.textContent=windowsLabel(state);const expiry=$('[data-windows-expiry]');if(expiry)expiry.textContent=['issued','exchanged'].includes(state)&&w.expires_at?`اعتبار تا ${(L.instantDateTime||L.dateTime)(w.expires_at)}`:state==='confirmed'?'کد مصرف شده؛ اتصال زنده جداگانه سنجیده می‌شود.':state==='retired'?'این اتصال قدیمی غیرفعال شده است.':'—';const rv=String(runtime.runtime_version||'').trim();$('[data-windows-runtime-version]').textContent=rv||'—';const runtimeState=runtimeErr?'unavailable':String(runtime.status||runtime.service_health?.status||'unavailable'),runtimeAge=runtime.scheduler?.cycle_age_seconds;$('[data-windows-runtime-state]').textContent=`${componentStateLabel(runtimeState)}${runtimeAge!=null?` · آخرین چرخه ${L.integer(runtimeAge)} ثانیه پیش`:''}${runtime.contract_version?` · نسخه قرارداد ${L.integer(runtime.contract_version)}`:''}`;const agents=Array.isArray(snap.print_agents)?snap.print_agents:[],activeAgents=agents.filter(a=>Number(a.active)===1),connected=activeAgents.filter(a=>a.connection_status==='connected'),versions=[...new Set(connected.map(a=>String(a.agent_version||'').trim()).filter(Boolean))];$('[data-windows-print-version]').textContent=versions.length===1?versions[0]:versions.length>1?versions.join(' / '):'—';$('[data-windows-print-state]').textContent=connected.length?`${L.integer(connected.length)} Agent زنده${connected[0]?.hostname?` · ${connected[0].hostname}`:''}`:activeAgents.length?'سرویس چاپ ثبت شده، اما ارتباط اخیر ندارد.':'سرویس چاپ فعالی ثبت نشده است.';const runtimeLive=['observed_recently','ok','running'].includes(runtimeState),transient=!err&&windowsTicketActive(w);if(err||!transient||String(w.pairing_id||'')!==windowsSecretId)hideWindowsSecret();let overall='متصل نیست',tone='neutral';if(err||runtimeErr){overall='نیازمند بررسی';tone='warning'}else if(runtimeLive&&connected.length){overall='متصل';tone='success'}else if(transient){overall='در حال اتصال';tone='warning'}else if(runtimeLive||activeAgents.length||w.association_active){overall='بخشی متصل';tone='warning'}badge($('[data-windows-badge]'),overall,tone);const select=$('[data-windows-agent]'),old=select.value;select.replaceChildren();if(!activeAgents.length){const o=document.createElement('option');o.value='';o.textContent='Agent فعالی پیدا نشد';select.append(o)}else activeAgents.forEach(a=>{const o=document.createElement('option');o.value=String(a.id);const v=String(a.agent_version||'').trim(),s=agentState(a)[0];o.textContent=`${a.name||`Agent ${a.id}`}${a.hostname?` · ${a.hostname}`:''}${v?` · ${v}`:''} · ${s}`;select.append(o)});if([...select.options].some(o=>o.value===old))select.value=old;else if(old)select.value='';const initial=$('[data-windows-initial]'),reconnect=$('[data-windows-reconnect]');if(initial){initial.hidden=activeAgents.length>0;initial.disabled=!!err}if(reconnect){reconnect.hidden=activeAgents.length===0;reconnect.disabled=!!err||activeAgents.length===0||!select.value}$('[data-windows-cancel]').disabled=!!err||!transient;renderWindowsConnections(agents);renderWindowsHistory(w);feedback('windows',err?.message||runtimeErr?.message||'',true)}
function render(){if(!snap)return;renderAccommodation();renderPublic();renderOriginTransition();renderLanStaff();renderWindows()}
function setConnectionStale(stale){root.dataset.connectionStale=stale?'1':'0';for(const button of $$('[data-panel] button')){if(stale&&!button.disabled){button.dataset.connectionStaleDisabled='1';button.disabled=true}else if(!stale&&button.dataset.connectionStaleDisabled==='1'){delete button.dataset.connectionStaleDisabled;button.disabled=false}}if(stale){hideWindowsSecret();for(const key of ['public','windows','accommodation','lan-staff'])badge($(`[data-${key}-badge]`),'وضعیت قبلی؛ تأیید نشده','warning')}}
async function refresh(done='',livePublic=false){const generation=++refreshGeneration;connectionReadValid=false;setConnectionStale(true);updateAccommodationTestAvailability();root.setAttribute('aria-busy','true');status(livePublic?'در حال بررسی زنده ارتباط؛ اطلاعات قبلی تا دریافت پاسخ نمایش داده می‌شود.':snap?'در حال بازخوانی وضعیت اتصال‌ها…':'در حال خواندن وضعیت اتصال‌ها از سیستم اصلی…');try{const j=await request(livePublic?api+'?public_probe=1':api);if(generation!==refreshGeneration)return;if(!j.snapshot||typeof j.snapshot!=='object')throw new Error('پاسخ وضعیت اتصال‌ها معتبر نیست.');snap=j.snapshot;connectionReadValid=true;setConnectionStale(false);const restore=window.SoknaUI?.captureScroll?.(root);render();restore?.();status(done||'')}catch(e){if(generation!==refreshGeneration)return;connectionReadValid=false;setConnectionStale(true);status((e.message||'دریافت وضعیت اتصال‌ها انجام نشد.')+'؛ اطلاعات نمایش‌داده‌شده قدیمی است و اقدام تا بازخوانی موفق متوقف شد.');toast(e.message||'دریافت وضعیت اتصال‌ها انجام نشد.','warning','اتصال‌ها')}finally{if(generation===refreshGeneration)root.removeAttribute('aria-busy')}}
for(const [key,selector] of [['accommodation','[data-accommodation-form]'],['lan','[data-lan-staff-form]']]){const form=$(selector);const mark=()=>{dirty.add(key);formRevision[key]++;if(key==='accommodation'){const test=$('[data-accommodation-test]');if(test)test.disabled=true;feedback('accommodation','ابتدا تغییرات را ذخیره کن؛ آزمایش روی تنظیمات ذخیره‌شده انجام می‌شود.',false)}};form?.addEventListener('input',mark);form?.addEventListener('change',mark);}
$('[data-refresh]').addEventListener('click',()=>refresh('',!!$('[data-tab="public"][aria-selected="true"]')));$('[data-accommodation-form]')?.addEventListener('submit',async e=>{e.preventDefault();const b=e.submitter;await SoknaUI.busy(b,async()=>{feedback('accommodation');try{const revision=formRevision.accommodation;await post({action:'accommodation_config_save',base_url:$('[data-accommodation-url]').value.trim(),api_key:$('[data-accommodation-key]').value.trim()});if(revision===formRevision.accommodation){dirty.delete('accommodation');$('[data-accommodation-key]').value=''}await refresh('تنظیمات اتصال اقامتگاه ذخیره شد.')}catch(err){feedback('accommodation',err.message||'ذخیره تنظیمات انجام نشد.')}})});$('[data-accommodation-test]')?.addEventListener('click',async e=>{const target=e.currentTarget;try{await SoknaUI.busy(target,async()=>{const probe=accommodationProbe();if(!probe){feedback('accommodation','ابتدا تنظیمات معتبر ذخیره‌شده را بازخوانی کن.',true);return;}feedback('accommodation','در حال آزمایش تنظیمات ذخیره‌شده…',false);try{const j=await post({action:'accommodation_test',expected_base_url:probe.base,expected_key_fingerprint:probe.fingerprint});if(!accommodationProbeCurrent(probe))return;const r=j.result;if(j.success!==true||r?.success!==true||r.code!=='connection_ok'||r.base_url!==probe.base||r.key_fingerprint!==probe.fingerprint||typeof r.checked_at!=='string'||!Number.isFinite(Date.parse(r.checked_at)))throw new Error('نتیجه آزمایش تنظیمات فعلی قابل تأیید نیست.');feedback('accommodation',`اتصال اقامتگاه با موفقیت تأیید شد. · ${L.instantDateTime?L.instantDateTime(r.checked_at):L.dateTime(r.checked_at)}`,false)}catch(err){if(accommodationProbeCurrent(probe))feedback('accommodation',err.message||'آزمایش اتصال اقامتگاه انجام نشد.',true)}});}finally{updateAccommodationTestAvailability();}});
$('[data-lan-staff-preflight]')?.addEventListener('click',async e=>SoknaUI.busy(e.currentTarget,async()=>{feedback('lan-staff');const enabled=$('[data-lan-staff-enabled]').checked,url=$('[data-lan-staff-url]').value.trim();if(!enabled){feedback('lan-staff','LAN غیرفعال است؛ برای پیش‌بررسی ابتدا آن را فعال کن.',false);return}try{const j=await post({action:'lan_staff_preflight',enabled,base_url:url}),r=j.lan_staff_preflight||{},ips=(r.resolved_private_addresses||[]).join('، ');feedback('lan-staff',`پیش‌بررسی موفق · DNS خصوصی: ${ips||'تأیید'} · CORS/PNA: تأیید · Health: ${r.health_quorum||'—'} · میانه تأخیر: ${r.median_latency_ms??'—'} ms`,false)}catch(err){feedback('lan-staff',err.message||'پیش‌بررسی مسیر LAN انجام نشد.')}}));
$('[data-lan-staff-form]')?.addEventListener('submit',async e=>{e.preventDefault();const b=$('[data-lan-staff-save]');await SoknaUI.busy(b,async()=>{feedback('lan-staff');const enabled=$('[data-lan-staff-enabled]').checked,url=$('[data-lan-staff-url]').value.trim();if(enabled&&!url){feedback('lan-staff','برای فعال‌کردن LAN، آدرس داخلی Local لازم است.');return}try{const revision=formRevision.lan;await post({action:'lan_staff_config_save',enabled,base_url:url});if(revision===formRevision.lan)dirty.delete('lan');await refresh(enabled?'مسیر LAN پس از پیش‌بررسی ذخیره شد.':'مسیر LAN کارکنان غیرفعال شد.')}catch(err){feedback('lan-staff',err.message||'ذخیره مسیر LAN انجام نشد.')}})});
// R260: replace an unreachable Public with a fresh empty one. The OLD host
// is optional; pairing, catalog and images use existing Local transport.
let moveTab=null,movePending=null,moveNeedsResume=false,moveFinishInFlight=false;
function encodeChallenge(challenge){
 const raw=new TextEncoder().encode(JSON.stringify(challenge));
 let text='';for(const byte of raw)text+=String.fromCharCode(byte);
 return btoa(text).replace(/\+/g,'-').replace(/\//g,'_').replace(/=+$/,'');
}
function moveUi(state){
 moveNeedsResume=state==='sync_pending';
 const surface=$('[data-public-move-surface]');if(surface&&['sync_pending','awaiting_owner','completed','support_required'].includes(state))surface.open=true;
 const resume=$('[data-public-move-resume]'),cancel=$('[data-public-move-cancel]');
 if(resume)resume.hidden=!moveNeedsResume;
 if(cancel)cancel.hidden=state!=='awaiting_owner';
}
async function finishSimpleMove(){
 if(moveFinishInFlight)return;moveFinishInFlight=true;let result={};try{
 // The normal publisher intentionally sends images in small batches. Continue
 // those batches automatically, keeping each individual HTTP request bounded.
 for(let attempt=0;attempt<6;attempt++){
  const response=await post({action:'public_move_finish'});result=response.move||{};
  if(result.completed===true){
   movePending=null;moveUi('completed');
   badge($('[data-public-badge]'),'در حال تأیید مقصد','neutral');
   feedback('public-move','انتقال تکمیل شد؛ منو، تصاویر و سفارش‌گیری مقصد آماده‌اند. '+(result.source_retirement==='fenced'?'توقف سفارش‌گیری مبدأ تأیید شد؛ مسیر قبلی را به مقصد هدایت کنید.':'توقف سفارش‌گیری مبدأ تأیید نشده است؛ اگر در دسترس است، مسیر قبلی را ببندید و مشتریان را به مقصد هدایت کنید.'),'success');
   await refresh('',true);
   if(!connectionReadValid||snap?.public_edge?.status!=='ok')feedback('public-move','انتقال ثبت شد؛ تأیید زنده سلامت مقصد هنوز کامل نشده است. وضعیت اتصال را دوباره بررسی کنید.','warning');
   return;
  }
  if(result.auto_retry!==true)break;
  feedback('public-move','در حال همگام‌سازی تصاویر باقی‌مانده… ('+
    String(result.media_remaining||0)+' تصویر)',false);
 }
 moveUi('sync_pending');
 const labels={installation:'اعتماد اتصال',auth:'ورود کارکنان',guest_publish:'منو',availability:'موجودی',guest_media:'تصاویر',read_models:'اطلاعات پنل',heartbeat:'ارتباط زنده'};
 const failed=(Array.isArray(result.failed_channels)?result.failed_channels:[]).filter(k=>Object.hasOwn(labels,k)).map(k=>labels[k]);
 const detail=(failed.length?' بخش نیازمند بررسی: '+failed.join('، ')+'.':'')+(Number(result.media_remaining)>0?' تصاویر باقی‌مانده: '+L.integer(result.media_remaining)+'.':'')+(result.support_id?' کد پیگیری: '+result.support_id:'');
 feedback('public-move','همگام‌سازی یا تأیید نهایی هنوز کامل نشده است. «ادامهٔ اتصال» همان عملیات را دنبال می‌کند؛ تکمیل سفارش‌گیری مقصد هنوز تأیید نشده است.'+detail,'warning');
 }finally{moveFinishInFlight=false;}
}
$('[data-public-move-form]')?.addEventListener('submit',async e=>{
 e.preventDefault();
 const target=$('[data-public-move-target]').value.trim(),button=$('[data-public-move-check]');
 if(moveNeedsResume){await SoknaUI.busy(button,finishSimpleMove);return;}
 const ownerRecovery=!!movePending && movePending.target===target &&
   movePending.phase==='awaiting_owner_offer';
 feedback('public-move');
 if(!target){feedback('public-move','آدرس مقصد را وارد کنید.');return;}
 // Open on the actual user gesture, before asynchronous requests.
 const popup=window.open('about:blank','_blank');
 if(!popup){feedback('public-move','بازشدن پنجرهٔ تأیید را برای سامانه مجاز کنید.');return;}
 moveTab=popup;
 await SoknaUI.busy(button,async()=>{
  try{
   const inspected=await post({action:'public_move_inspect',base_url:target});
   const decision=inspected.public_move||{};
   if(decision.route==='same_destination'){
     popup.close();feedback('public-move','همین آدرس اکنون متصل است.',false);return;
   }
   if(decision.route==='ready_for_review'){
     popup.close();
     if(!await SoknaUI.confirm('تغییر آدرس وب عمومی',
       'مقصد همان نصب قبلی است. تغییر آدرس را تأیید می‌کنید؟',true))return;
     await post({action:'public_origin_rebind_execute',base_url:target});
     await refresh();feedback('public-move','آدرس وب عمومی با موفقیت تغییر کرد.',false);return;
   }
   if(decision.route!=='awaiting_owner'){
     popup.close();feedback('public-move',String(decision.message||'مقصد معتبر نیست.'));return;
   }
   const started=await post({action:'public_move_begin',base_url:target}),flow=started.move||{};
   if(!flow.challenge||!flow.operation_id)throw new Error('درخواست اتصال ثبت نشد.');
   const url=new URL(String(flow.challenge.target_base_url).replace(/\/$/,'')+'/move/approve');
   const sameConfirmedOperation=ownerRecovery&&movePending.operation===flow.operation_id;
   url.hash=new URLSearchParams({challenge:encodeChallenge(flow.challenge),return_origin:location.origin,
     minimum_next_epoch:String(flow.minimum_next_epoch||0),
     resume_after_local_confirmed:sameConfirmedOperation?'1':'0'}).toString();
   movePending={operation:flow.operation_id,target:flow.challenge.target_base_url,
     handling:false,phase:sameConfirmedOperation?'awaiting_owner_offer':'awaiting_owner'};
   moveUi('awaiting_owner');
   popup.location.href=url.href;
   feedback('public-move','پنجرهٔ مقصد باز شد؛ مدیر Public جدید باید مالکیت آن را تأیید کند.',false);
  }catch(err){
   try{popup.close()}catch{}
   feedback('public-move',err.message||'بررسی مقصد کامل نشد. Local بدون تغییر باقی ماند.');
  }
 });
});
function sourceQueueWarningText(q){
 const unknown='وضعیت درخواست‌های ورودی Public قبلی نامشخص است؛ ممکن است درخواست منتقل‌نشده وجود داشته باشد.';
 if(q?.state!=='observed'||!Number.isSafeInteger(q.active)||q.active<0||!Number.isSafeInteger(q.expired)||q.expired<0)return unknown;
 const active=q.active?`در آخرین استعلام صف ورودی Public قبلی، ${L.integer(q.active)} درخواست فعال مشاهده شد.`:'در آخرین استعلام صف ورودی Public قبلی، درخواست فعالی مشاهده نشد.';
 const expired=q.expired?` ${L.integer(q.expired)} درخواست منقضی نیز ثبت شده است.`:'';
 return active+expired+' این وضعیت لحظه‌ای است و شامل همه داده‌های Public نیست.';
}
async function moveConfirmationText(){
 let q=null;
 try{q=(await post({action:'public_move_source_queue'})).source_queue}catch{}
 return sourceQueueWarningText(q)+' اطلاعات و تصاویر از Local دوباره ارسال می‌شوند. سفارش‌هایی که فقط در Public قدیمی بوده و به Local نرسیده‌اند، ممکن است بازیابی نشوند. اتصال جدید را تأیید می‌کنید؟';
}
window.addEventListener('message',async event=>{
 const pending=movePending;
 if(!pending||pending.handling||event.source!==moveTab)return;
 let expected='';try{expected=new URL(pending.target).origin}catch{return}
 if(event.origin!==expected)return;
 const message=event.data;
 if(message?.type==='sokna-public-move-owner-ready-v1'&&
    pending.phase==='awaiting_owner_offer'&&
    message.operation_id===pending.operation &&
    message.target_base_url===pending.target){
   // Check durable server-side Local approval after a browser refresh.
   // A forged popup message alone cannot authorize any authority offer.
   pending.handling=true;
   try{
     const status=await post({action:'public_move_status'});
     if(status.move?.status!=='awaiting_owner_offer'||
        status.move?.operation_id!==pending.operation)
       throw Error('تأیید ثبت‌شدهٔ مدیر Local قابل بازیابی نیست.');
     moveTab?.postMessage({type:'sokna-public-move-local-confirmed-v1',
       operation_id:pending.operation,
       minimum_next_epoch:Number(status.move.minimum_next_epoch)||0},expected);
     feedback('public-move','تأیید قبلی بازیابی شد؛ در حال دریافت مجوز مالک مقصد…',false);
   }catch(err){feedback('public-move',err.message||'تأیید قبلی قابل بازیابی نیست.',true)}
   finally{pending.handling=false}
   return;
 }
 if(message?.type==='sokna-public-move-owner-offer-v1'&&
    pending.phase==='awaiting_owner_offer'&&
    message.operation_id===pending.operation&&
    message.target_base_url===pending.target&&
    /^[A-F0-9]{8}(?:-[A-F0-9]{8}){2}$/.test(message.owner_authority_code||'')){
   pending.handling=true;
   try{
     const result=await post({action:'public_move_existing_owner_offer_execute',
       move_kind:'existing_paired',owner_authority_code:message.owner_authority_code,
       owner_next_epoch:Number(message.owner_next_epoch)||0});
     if(result.move?.status!=='sync_pending')throw Error('آماده‌سازی اتصال کامل نشد.');
     try{moveTab?.close()}catch{}
     movePending=null;moveUi('sync_pending');
     feedback('public-move','اعتبار مقصد تأیید شد؛ همگام‌سازی کامل پیش از تغییر آدرس…',false);
     await finishSimpleMove();
   }catch(err){
     const status=await post({action:'public_move_status'}).catch(()=>({}));
     if(status.move?.status==='sync_pending'){
       moveUi('sync_pending');
       feedback('public-move','تأیید اعتبار مقصد نامطمئن است. «ادامهٔ اتصال» ابتدا همان اعتبار را بررسی می‌کند؛ کد دیگری نسازید.',true);
     }else{
       pending.handling=false;
       moveUi('awaiting_owner');
       feedback('public-move','انتقال هنوز شروع نشده است: '+String(err.message||'')+'؛ اطلاعات اتصال قبلی حفظ شد.',true);
     }
   }
   return;
 }
 if(!message||message.type!=='sokna-public-move-owner-approved-v1'||
    message.operation_id!==pending.operation||
    message.target_base_url!==pending.target||
    !message.attestation||!message.receipt_envelope||
    !['fresh_unpaired','existing_paired'].includes(message.move_kind||'fresh_unpaired')||
    (message.move_kind!=='existing_paired'&&
      !/^[A-F0-9]{8}(?:-[A-F0-9]{8}){2}$/.test(message.pairing_code||'')))return;
 pending.handling=true;
 try{
   const confirmationText=await moveConfirmationText();
   if(movePending!==pending)return;
   if(!await SoknaUI.confirm('اتصال به Public جدید',
      confirmationText,true)) {
     pending.handling=false;return;
   }
   if(movePending!==pending)return;
   const j=await post({action:'public_move_confirm',
     attestation:message.attestation,
     receipt_envelope:message.receipt_envelope,
     pairing_code:message.pairing_code,
     move_kind:message.move_kind||'fresh_unpaired'});
   if(message.move_kind==='existing_paired'){
     if(j.move?.status!=='awaiting_owner_offer')
       throw new Error('تأیید مستقل مدیر Local ثبت نشد.');
     pending.phase='awaiting_owner_offer';
     pending.handling=false;
     moveTab?.postMessage({type:'sokna-public-move-local-confirmed-v1',
       operation_id:pending.operation,
       minimum_next_epoch:Number(j.move.minimum_next_epoch)||0},expected);
     feedback('public-move','تأیید مدیر Local ثبت شد؛ در حال دریافت مجوز مالک Public موجود…',false);
     return;
   }
   if((j.move||{}).status!=='sync_pending')throw new Error('اتصال اولیهٔ Public جدید کامل نشد.');
   try{moveTab?.close()}catch{}
   movePending=null;moveUi('sync_pending');
   feedback('public-move','مالکیت و اتصال امن تأیید شد. در حال بازنشر اطلاعات از Local…',false);
   await finishSimpleMove();
 }catch(err){
   const status=await post({action:'public_move_status'}).catch(()=>({}));
   if(status.move?.status==='sync_pending')moveUi('sync_pending');
   else moveUi('awaiting_owner');
   pending.handling=false;
   feedback('public-move',err.message||'اتصال هنوز کامل نشده؛ وضعیت Public جدید را بررسی کنید.',true);
 }
});
$('[data-public-move-resume]')?.addEventListener('click',async e=>SoknaUI.busy(e.currentTarget,async()=>{
 try{await finishSimpleMove()}catch(err){feedback('public-move',err.message||'همگام‌سازی هنوز کامل نشده است.',true)}
}));
$('[data-public-move-cancel]')?.addEventListener('click',async e=>SoknaUI.busy(e.currentTarget,async()=>{
 try{
  await post({action:'public_move_cancel'});
  movePending=null;try{moveTab?.close()}catch{}
  moveUi('none');feedback('public-move','درخواست اتصال لغو شد. Local بدون تغییر باقی ماند.',false);
 }catch(err){feedback('public-move',err.message||'لغو درخواست کامل نشد.');}
}));
post({action:'public_move_status'}).then(data=>{
 if(data.move?.status==='sync_pending'){
  moveUi('sync_pending');
  feedback('public-move',data.move?.resume_kind==='probe_existing_authority'
    ?'پاسخ مقصد نامطمئن است؛ «ادامهٔ اتصال» اعتبار قبلی را با امضای همان نشست بررسی می‌کند. کد تازه نسازید.'
    :'اتصال Public جدید نیمه‌تمام است. «ادامهٔ اتصال» را بزنید.',false);
 }else if(['awaiting_owner','awaiting_owner_offer'].includes(data.move?.status)){
  movePending={operation:data.move.operation_id,target:data.move.target_base_url,
    phase:data.move.status,handling:false};
  const input=$('[data-public-move-target]');
  if(input)input.value=data.move.target_base_url;
  moveUi('awaiting_owner');
  feedback('public-move',data.move.status==='awaiting_owner_offer'
    ?'تأیید قبلی مدیر ثبت شده است؛ برای ادامهٔ ایمن، دوباره «بررسی و انتقال» را بزنید و در مقصد وارد شوید.'
    :'درخواست قبلی هنوز معتبر است؛ برای ادامهٔ تأیید مالک، دوباره «بررسی و انتقال» را بزنید.',false);
 }else if(data.move?.status==='support_required'){
  moveUi('support_required');feedback('public-move','تأیید اتصال مقصد نامشخص است؛ بدون پاک‌کردن داده‌ها، ابتدا وضعیت نصب Public جدید را بررسی کنید.',true);
 }
}).catch(()=>{});
$('[data-public-origin-target]')?.addEventListener('input',()=>{originRebindPreview=null;$('[data-public-origin-execute]').disabled=true;showOriginPreview(null);feedback('public-origin')});
$('[data-public-origin-preflight]')?.addEventListener('click',async e=>SoknaUI.busy(e.currentTarget,async()=>{feedback('public-origin');const url=$('[data-public-origin-target]').value.trim();if(!url){feedback('public-origin','آدرس مقصد لازم است.');return}try{const j=await post({action:'public_origin_rebind_preflight',base_url:url}),r=j.origin_rebind||{};originRebindPreview={url,result:r};showOriginPreview(r);$('[data-public-origin-execute]').disabled=false}catch(err){originRebindPreview=null;$('[data-public-origin-execute]').disabled=true;showOriginPreview(null);feedback('public-origin',err.message||'پیش‌بررسی تغییر آدرس انجام نشد.')}}));
$('[data-public-origin-execute]')?.addEventListener('click',async e=>{const b=e.currentTarget,url=$('[data-public-origin-target]').value.trim();if(!originRebindPreview||originRebindPreview.url!==url){feedback('public-origin','ابتدا برای همین آدرس پیش‌بررسی موفق انجام بده.');return}const r=originRebindPreview.result||{},kind=String(r.transition_kind||'')==='cross_origin'?'دامنه/origin عوض می‌شود؛ کاربران ممکن است نیاز به ورود دوباره، PWA و Push جدید داشته باشند.':'origin ثابت می‌ماند؛ مسیر، Service Worker و در صورت نیاز نشست reconcile می‌شوند.';if(!await SoknaUI.confirm('اعمال تغییر آدرس Public',`${kind} مسیر قدیمی تا تأیید مهاجرت باز می‌ماند و تغییر بعدی تا بستن آن مجاز نیست.`,true))return;await SoknaUI.busy(b,async()=>{try{const result=await post({action:'public_origin_rebind_execute',base_url:url}),transfer=result.origin_rebind||{};originRebindPreview=null;showOriginPreview(null);await refresh();if(transfer.finalize_pending||transfer.push_rebind_pending){feedback('public-origin','آدرس جدید ثبت شد؛ تکمیل انتقال یا Push هنوز نیازمند رسیدگی است. مسیر انتقال قدیمی را تا تأیید دستگاه‌ها نگه دارید.',true);toast('تکمیل انتقال هنوز تأیید نشده است.','warning','تغییر آدرس')}else toast('آدرس جدید ثبت و انتقال تأیید شد؛ مسیر قدیمی را پس از مهاجرت کاربران ببند.','success','تغییر آدرس')}catch(err){feedback('public-origin',err.message||'تغییر آدرس Public کامل نشد.');await refresh().catch(()=>{})}})});
$('[data-public-origin-transition-complete]')?.addEventListener('click',async e=>SoknaUI.busy(e.currentTarget,async()=>{const id=String(snap?.public_origin_transition?.rebind_id||'');if(!id)return;try{await post({action:'public_origin_transition_complete',rebind_id:id});await refresh();toast('تکمیل انتقال تأیید شد؛ فعال‌سازی Push دستگاه‌ها را بررسی کنید.','success','تغییر آدرس')}catch(err){feedback('public-origin',err.message||'تکمیل انتقال انجام نشد.');await refresh().catch(()=>{})}}));
$('[data-public-origin-transition-close]')?.addEventListener('click',async e=>{const b=e.currentTarget,t=snap?.public_origin_transition||{},id=String(t.rebind_id||'');if(!id)return;if(!await SoknaUI.confirm('بستن مسیر انتقال قدیمی','فقط وقتی کاربران/دستگاه‌های لازم به آدرس جدید منتقل شده‌اند، مسیر قدیمی بازنشسته شود.',true))return;await SoknaUI.busy(b,async()=>{try{await post({action:'public_origin_transition_close',rebind_id:id});await refresh();toast('مسیر انتقال قدیمی بازنشسته شد.','success','تغییر آدرس')}catch(err){feedback('public-origin',err.message||'بستن مسیر انتقال انجام نشد.')}})});
$('[data-public-replacement-preflight]')?.addEventListener('click',async e=>{
    await SoknaUI.busy(e.currentTarget,async()=>{
      feedback('public-replacement');replacementPreflight=null;
      $('[data-public-replacement-details]').hidden=true;
      try{const j=await post({action:'public_replacement_preflight'});const r=j.replacement||{};replacementPreflight=r;
        $('[data-public-replacement-id]').textContent=String(r.installation_id||'—');
        $('[data-public-replacement-epoch]').textContent=L.integer(r.minimum_next_epoch||0);
        const link=$('[data-public-replacement-console]');link.href=String(r.recovery_console_url||'#');
        const resume=$('[data-public-replacement-resume]');if(resume)resume.style.display=r.pending_recovery?'':'none';
        $('[data-public-replacement-details]').hidden=false;
        feedback('public-replacement','پیش‌بررسی موفق بود. پس از دریافت کد یک‌بارمصرف از کنسول پابلیک، بازیابی را با تأیید صریح آغاز کن.',false);
      }catch(err){feedback('public-replacement',err.message||'بازیابی قابل شروع نیست.');}
    });
  });
  $('[data-public-replacement-confirm]')?.addEventListener('input',e=>{
    $('[data-public-replacement-execute]').disabled=!replacementPreflight||e.currentTarget.value.trim()!=='REPLACE_PUBLIC';
  });
  $('[data-public-replacement-resume]')?.addEventListener('click',async e=>{
    if(!replacementPreflight?.pending_recovery)return;
    await SoknaUI.busy(e.currentTarget,async()=>{
      try{const j=await post({action:'public_replacement_resume'});
        feedback('public-replacement','بازیابی قبلی با اثبات امضاشده تکمیل شد. همگام‌سازی مجدد تا فعال‌شدن سفارش‌گیری لازم است.',false);
        replacementPreflight=null;await refresh();
      }catch(err){feedback('public-replacement',err.message||'تطبیق امن اتصال قبلی انجام نشد؛ کد جدید نسازید.');}
    });
  });
  $('[data-public-replacement-execute]')?.addEventListener('click',async e=>{
    const button=e.currentTarget;if(!replacementPreflight||$('[data-public-replacement-confirm]').value.trim()!=='REPLACE_PUBLIC')return;
    if(!await SoknaUI.confirm('بازیابی نصب تازه پابلیک','همگام‌سازی تا تأیید نسل جدید و بازنشر داده‌ها مسدود خواهد ماند. از وجود نسخه پشتیبان مطمئن شو.',true))return;
    const before=window.scrollY;
    await SoknaUI.busy(button,async()=>{
      try{const j=await post({action:'public_replacement_execute',base_url:replacementPreflight.base_url,
          expected_epoch:replacementPreflight.current_epoch,
          enrollment_code:$('[data-public-replacement-code]').value.trim(),
          confirmation:'REPLACE_PUBLIC',display_name:$('[data-public-pair-name]').value.trim()});
        $('[data-public-replacement-code]').value='';replacementPreflight=null;
        feedback('public-replacement','اعتبار تازه ثبت شد. تا زمانی که همگام‌سازی مجدد و تأیید سلامت پایان نیافته، اتصال را آماده سفارش‌گیری فرض نکن.',false);
        await refresh().catch(()=>{});window.scrollTo(0,before);
      }catch(err){feedback('public-replacement',err.message||'بازیابی کامل نشد؛ تا بررسی وضعیت مجدد کد جدید نسازید.');window.scrollTo(0,before);}
    });
  });
  $('[data-public-pair-form]').addEventListener('submit',async e=>{e.preventDefault();const b=$('[data-public-pair]');if(!connectionReadValid||b.disabled||snap?.errors?.public_authority||snap?.public_authority?.phase!=='active'){feedback('public','اتصال اولیه در وضعیت بازیابی یا وضعیت نامشخص مجاز نیست.');return;}await SoknaUI.busy(b,async()=>{feedback('public');const url=$('[data-public-pair-url]').value.trim(),code=$('[data-public-pair-code]').value.trim();if(!url||!code){feedback('public','آدرس وب عمومی و کد اتصال هر دو لازم‌اند.');return}try{await post({action:'public_pair',base_url:url,pairing_code:code,display_name:$('[data-public-pair-name]').value.trim()});$('[data-public-pair-code]').value='';await refresh('اتصال وب عمومی ثبت شد.')}catch(err){feedback('public',err.message||'اتصال وب عمومی انجام نشد.')}})});$('[data-public-sync]').addEventListener('click',async e=>SoknaUI.busy(e.currentTarget,async()=>{feedback('public');try{const j=await post({action:'public_sync'}),r=j.public_sync||{};await refresh();const auto=snap?.public_edge?.automatic_relay||{};if(r.success&&r.degraded){toast(r.guest_publication?.message||'منو و سفارش به‌روز شد؛ بخشی از تصاویر هنوز در حال همگام‌سازی است.','warning','همگام‌سازی ناقص')}else if(r.success&&auto.status==='ok'){toast('ارسال Local → Public و مسیر برگشت خودکار Public → Local هر دو تأیید شدند.','success','همگام‌سازی')}else if(r.success){toast('ارسال Local → Public موفق بود؛ مسیر برگشت خودکار Public → Local هنوز تأیید نشده است.','warning','همگام‌سازی خروجی موفق')}else{const failed=(r.critical_failed_channels||r.failed_channels||[]).map(x=>publicChannelLabels[x]||x).join('، ');feedback('public',failed?`همگام‌سازی بخش‌های ضروری کامل نشد: ${failed}`:'همگام‌سازی کامل نشد.')}}catch(err){feedback('public',window.SoknaUI?.errorText?.(err,'همگام‌سازی انجام نشد.')||'همگام‌سازی انجام نشد.')}}));$('[data-public-probe]')?.addEventListener('click',async e=>SoknaUI.busy(e.currentTarget,async()=>{feedback('public');try{const j=await post({action:'public_probe'}),r=j.probe||{},p=r.status||{},rt=r.roundtrip||{},fresh=p.edge_local_fresh===true,heartbeat=r.heartbeat?.success===true,auto=p.automatic_relay?.status==='ok';await refresh();if(fresh&&heartbeat&&rt.success===true&&auto){const ms=Number(rt.latency_ms||0),id=String(rt.correlation_id||'').slice(0,16);feedback('public',`آزمایش کامل رفت‌وبرگشت موفق بود${ms?` · ${L.integer(ms)} ms`:''}${id?` · کد پیگیری ${id}`:''}.`,false);toast('مسیر Local ↔ Public واقعاً تأیید شد.','success','آزمایش ارتباط کامل')}else{const hop=rt.hop||(!heartbeat?'heartbeat':!auto?'runtime_trigger':'status'),code=rt.error_code||p.automatic_relay?.error_code||p.probe_error||p.edge_runtime_status||p.status||'unknown';const cid=String(rt.correlation_id||p.automatic_relay?.correlation_id||'').slice(0,16);feedback('public',`ارتباط کامل تأیید نشد · مرحله: ${hop} · کد: ${code}${cid?` · پیگیری: ${cid}`:''}`,true);toast('حداقل یک بخش از مسیر واقعی ارتباط مشکل دارد.','warning','آزمایش ارتباط')}}catch(err){await refresh().catch(()=>{});feedback('public',err.message||'آزمایش ارتباط انجام نشد.',true)}}));
$('[data-public-device-recovery-guide]')?.addEventListener('click',()=>{const panel=$('[data-public-recovery-advanced]');if(panel){panel.open=true;$('[data-public-replacement-preflight]')?.focus();}});
async function revealWindows(result,msg){++refreshGeneration;root.removeAttribute('aria-busy');hideWindowsSecret();snap.windows_services=result||snap.windows_services;renderWindows();const code=String(result?.pairing_code||''),id=String(result?.pairing_id||''),seconds=Number(result?.seconds_remaining||0);if(code&&id&&windowsTicketActive(result)){windowsSecretId=id;$('[data-windows-code]').textContent=code;$('[data-windows-secret]').hidden=false;windowsSecretTimer=setTimeout(hideWindowsSecret,Math.min(seconds,3600)*1000)}toast(msg,'success','سرویس‌های ویندوز')}
async function createWindowsInitial(allowAdditional=false){feedback('windows');const payload={action:'windows_services_pairing_create',display_name:$('[data-windows-name]').value.trim(),allow_additional:!!allowAdditional};const j=await post(payload);await revealWindows(j.windows_services,allowAdditional?'کد اتصال دستگاه جدید ساخته شد.':'کد اتصال اولیه ساخته شد.')}
async function createWindowsRotation(id,displayName){if(id<1){feedback('windows','Print Agent فعالی برای اتصال مجدد انتخاب نشده است.');return}const j=await post({action:'windows_services_print_token_rotation_create',agent_id:id,display_name:displayName});await revealWindows(j.windows_services,'کد اتصال مجدد ساخته شد؛ شناسه Agent و مقصدهای چاپ حفظ می‌شوند.')}
$('[data-windows-agent]')?.addEventListener('change',()=>{const b=$('[data-windows-reconnect]');if(b)b.disabled=!connectionReadValid||!!snap?.errors?.windows_services||!$('[data-windows-agent]').value});
$('[data-windows-initial]')?.addEventListener('click',async e=>SoknaUI.busy(e.currentTarget,async()=>{try{await createWindowsInitial(false)}catch(err){feedback('windows',err.message||'ساخت کد اتصال اولیه انجام نشد.')}}));
$('[data-windows-create]')?.addEventListener('click',async e=>{const b=e.currentTarget;if(!await SoknaUI.confirm('افزودن دستگاه ویندوز جدید','این عملیات یک Print Agent مستقل جدید می‌سازد. اگر همین رایانه قبلاً متصل بوده، از «اتصال مجدد» استفاده کن.',true))return;await SoknaUI.busy(b,async()=>{try{await createWindowsInitial(true)}catch(err){feedback('windows',err.message||'ساخت کد دستگاه جدید انجام نشد.')}})});
$('[data-windows-reconnect]')?.addEventListener('click',async e=>{const b=e.currentTarget,id=Number($('[data-windows-agent]').value||0),displayName=$('[data-windows-name]').value.trim();if(id<1){feedback('windows','دستگاه را انتخاب کن.');return}if(!await SoknaUI.confirm('اتصال مجدد همین دستگاه','توکن فعلی تا تکمیل اتصال جدید معتبر می‌ماند و سپس با توکن جدید جایگزین می‌شود. شناسه Agent و مقصدهای چاپ حفظ می‌شوند.'))return;await SoknaUI.busy(b,async()=>{try{await createWindowsRotation(id,displayName)}catch(err){feedback('windows',err.message||'ساخت کد اتصال مجدد انجام نشد.')}})});
$('[data-windows-cancel]')?.addEventListener('click',async e=>{const b=e.currentTarget;if(!await SoknaUI.confirm('لغو کد اتصال','فقط کد کوتاه‌عمر فعال لغو شود؟ اتصال confirmed قبلی حذف نمی‌شود.'))return;await SoknaUI.busy(b,async()=>{try{const j=await post({action:'windows_services_pairing_cancel'});++refreshGeneration;root.removeAttribute('aria-busy');hideWindowsSecret();snap.windows_services=j.windows_services;renderWindows();toast('کد اتصال فعال لغو شد.','success','سرویس‌های ویندوز')}catch(err){feedback('windows',err.message||'لغو کد انجام نشد.')}})});
$('[data-windows-connections]')?.addEventListener('click',async e=>{const b=e.target.closest('[data-windows-retire-agent]');if(!b)return;const id=Number(b.dataset.windowsRetireAgent||0),agents=Array.isArray(snap?.print_agents)?snap.print_agents:[],agent=agents.find(a=>Number(a.id)===id);if(id<1||!agent)return;const connected=String(agent.connection_status||'')==='connected',title=connected?'قطع و بازنشسته‌کردن اتصال':'حذف اتصال قدیمی',message=connected?'Credential چاپ این Agent غیرفعال می‌شود؛ Runtime ویندوز مسیر مستقلی دارد و با این عمل متوقف یا revoke نمی‌شود. اگر مقصد چاپ فعالی به Agent وابسته باشد، مسیر پشتیبان معتبر ارتقا پیدا می‌کند و در غیر این صورت مقصد غیرفعال می‌شود.':'این Agent از فهرست فعال خارج می‌شود و سابقه Audit باقی می‌ماند. مقصدهای چاپ وابسته نیز به‌صورت امن reconcile می‌شوند.';if(!await SoknaUI.confirm(title,message,true))return;await SoknaUI.busy(b,async()=>{try{const j=await post({action:'windows_services_agent_retire',agent_id:id,reason:connected?'operator_disconnected':'operator_removed_stale'});snap.windows_services=j.windows_services||snap.windows_services;hideWindowsSecret();await refresh(connected?'اتصال بازنشسته شد.':'اتصال قدیمی از فهرست فعال خارج شد.')}catch(err){feedback('windows',err.message||'بازنشسته‌کردن اتصال انجام نشد.')}})});
$('[data-windows-copy]')?.addEventListener('click',async()=>{const code=$('[data-windows-code]').textContent.trim();if(!windowsSecretId||$('[data-windows-secret]').hidden||!code)return;try{await navigator.clipboard.writeText(code);toast('کد اتصال کپی شد.')}catch{feedback('windows','کپی خودکار ممکن نبود؛ کد را دستی کپی کن.')}});
$('[data-device-takeover-form]')?.addEventListener('submit',async e=>{
 e.preventDefault();const b=$('[data-device-takeover-start]');if(!connectionReadValid||b.disabled||snap?.public_authority?.device_takeover?.available!==true)return;
 await SoknaUI.busy(b,async()=>{const code=$('[data-device-takeover-code]');try{await post({action:'public_device_takeover_start',base_url:$('[data-device-takeover-url]').value.trim(),enrollment_code:code.value.trim(),confirmation:$('[data-device-takeover-confirm]').value.trim()});await refresh('اعتبار دستگاه ثبت شد؛ همگام‌سازی کامل هنوز لازم است.');}catch(err){await refresh();feedback('device-takeover',err.message||'انتقال تأیید نشد.');}finally{code.value='';$('[data-device-takeover-confirm]').value='';}});
});
$('[data-device-takeover-resume]')?.addEventListener('click',async e=>{const b=e.currentTarget;if(!connectionReadValid||b.disabled||snap?.public_authority?.device_takeover?.pending!==true)return;await SoknaUI.busy(b,async()=>{try{await post({action:'public_device_takeover_resume'});await refresh('اعتبار دستگاه ثبت شد؛ همگام‌سازی کامل هنوز لازم است.');}catch(err){await refresh();feedback('device-takeover',err.message||'ادامه انتقال تأیید نشد.');}});});
const requestedTab=new URLSearchParams(location.search).get('tab');if(['accommodation','public','windows'].includes(requestedTab||''))$(`[data-tab="${requestedTab}"]`)?.click();refresh().then(()=>{if(connectionReadValid&&!snap?.public_edge?.version&&snap?.public_edge?.base_url&&$('[data-tab="public"][aria-selected="true"]'))void refresh('',true)});})();
