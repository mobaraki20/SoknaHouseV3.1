(()=>{'use strict';const root=document.querySelector('[data-admin-notification-compose]');if(!root)return;const form=root.querySelector('[data-admin-notification-form]'),api=root.dataset.api,csrf=root.dataset.csrf,toast=(m,tone='success',title='')=>window.SoknaUI?.toast?.(m,{tone,title});async function post(d){let r;try{r=await fetch(api,{method:'POST',cache:'no-store',credentials:'same-origin',headers:{Accept:'application/json','Content-Type':'application/json'},body:JSON.stringify({...d,csrf_token:csrf})})}catch{throw new Error('ارتباط با سامانه برقرار نشد. دوباره تلاش کنید.')}let j={};try{j=await r.json()}catch{throw new Error('پاسخ سامانه قابل خواندن نیست.')}if(!r.ok||j.success!==true||!Number.isSafeInteger(j.result?.recipients)||!Number.isSafeInteger(j.result?.queued)||typeof j.result?.event_key!=='string')throw new Error(j.message||'نتیجه ارسال قابل تأیید نیست؛ دوباره همان درخواست را ارسال کنید.');return j}let requestId='';const nextId=()=>Array.from(crypto.getRandomValues(new Uint8Array(16)),b=>b.toString(16).padStart(2,'0')).join('');const preview=root.querySelector('[data-notification-draft-preview]');function renderPreview(){if(!preview)return;const field=n=>form.elements[n],set=(n,v)=>{const el=preview.querySelector(`[data-notification-preview-${n}]`);if(el)el.textContent=v;};set('role',field('role').selectedOptions[0]?.textContent||'');set('title',field('title').value.trim()||'عنوان اعلان');set('body',field('body').value.trim()||'متن اعلان');const target=preview.querySelector('[data-notification-preview-target]'),value=field('target_url').value.trim();target.hidden=!value;target.textContent=value?'صفحه مرتبط: '+value:'';}const countNode=preview?.querySelector('[data-notification-preview-count]');let countSeq=0,countAbort=null;
async function refreshRecipientCount(){
 const seq=++countSeq;countAbort?.abort();countAbort=null;
 if(!countNode||root.hidden)return;
 const role=String(form.elements.role.value),controller=new AbortController();countAbort=controller;
 countNode.textContent='در حال بررسی تعداد گیرندگان…';
 try{const u=new URL(api,document.baseURI);u.searchParams.set('action','compose_preview');u.searchParams.set('role',role);
 const r=await fetch(u,{method:'GET',cache:'no-store',credentials:'same-origin',headers:{Accept:'application/json'},signal:controller.signal});const j=await r.json();
 if(seq!==countSeq||root.hidden||form.elements.role.value!==role)return;
 if(!r.ok||j.success!==true||j.result?.role!==role||!Number.isSafeInteger(j.result?.recipients)||j.result.recipients<0)throw Error('invalid preview');
 const n=window.SoknaLocale?.integer?.(j.result.recipients)??String(j.result.recipients);
 countNode.textContent=`${n} کاربر فعال در این گروه؛ تعداد نهایی هنگام ثبت محاسبه می‌شود.`;
 }catch{if(seq===countSeq&&!root.hidden)countNode.textContent='تعداد گیرندگان قابل تأیید نیست؛ تعداد نهایی هنگام ثبت محاسبه می‌شود.';}
 finally{if(seq===countSeq)countAbort=null;}
}
form.addEventListener('input',renderPreview);form.addEventListener('change',renderPreview);
form.elements.role.addEventListener('change',refreshRecipientCount);
form.addEventListener('reset',()=>{requestId='';queueMicrotask(()=>{renderPreview();refreshRecipientCount()})});
new MutationObserver(()=>refreshRecipientCount()).observe(root,{attributes:true,attributeFilter:['hidden']});
renderPreview();refreshRecipientCount();form.addEventListener('submit',async e=>{e.preventDefault();await SoknaUI.busy(form,async()=>{const d=Object.fromEntries(new FormData(form));d.action='compose';try{d.request_id=requestId||(requestId=nextId());const j=await post(d);form.reset();toast(`${j.result.recipients} دریافت‌کننده؛ ${j.result.queued} درخواست در صف ثبت شد. تحویل به گوشی هنوز تأیید نشده است.`,'info','اعلان در صف')}catch(err){toast(err.message||'ارسال اعلان انجام نشد.','danger','عملیات انجام نشد')}})})})();

;(()=>{'use strict';
const root=document.querySelector('[data-push-sender-setup]');if(!root)return;
const compose=document.querySelector('[data-admin-notification-compose]');if(!compose)return;
const api=compose.dataset.api,csrf=compose.dataset.csrf;
const status=root.querySelector('[data-push-sender-status]'),init=root.querySelector('[data-push-sender-initialize]'),refresh=root.querySelector('[data-push-sender-refresh]');
let busy=false;
const toast=(message,tone='info')=>window.SoknaUI?.toast?.(message,{tone,title:'اعلان گوشی'});
async function readStatus(){
 const url=new URL(api,document.baseURI);url.searchParams.set('action','push_sender_status');
 const response=await fetch(url,{method:'GET',cache:'no-store',credentials:'same-origin',headers:{Accept:'application/json'}});
 let data={};try{data=await response.json()}catch{throw new Error('پاسخ وضعیت فرستنده قابل خواندن نیست.')}
 if(!response.ok||data.success!==true||!data.result||typeof data.result!=='object')throw new Error(data.message||'وضعیت فرستنده دریافت نشد.');
 return data.result;
}
function render(s){
 if(s.sender_configured===true){
  status.textContent=(s.legacy_credentials_reused===true?'کلید معتبر نسخه قبلی پیدا و بدون تغییر استفاده می‌شود. ':'فرستنده مستقیم Local آماده است. ')
   +(Number(s.legacy_subscription_rows||0)>0?'اشتراک‌های جدول قدیمی هنوز به ساختار فعلی منتقل نشده‌اند؛ دریافت اعلان روی آن دستگاه‌ها تأیید نیست. ':'')
   +'آمادگی کلید به معنی تحویل واقعی نیست؛ دریافت روی گوشی باید جداگانه آزمایش شود.';
  init.hidden=true;init.disabled=true;return;
 }
 if(s.provisioning_allowed===true){
  status.textContent='کلید فرستنده هنوز وجود ندارد. با یک‌بار راه‌اندازی، کلید VAPID داخل تنظیمات Local ساخته می‌شود؛ هیچ کلید یا آدرس سرویس خارجی لازم نیست.';
  init.hidden=false;init.disabled=busy;return;
 }
 const messages={
  public_binding_unavailable:'اتصال امن Local و Public هنوز آماده نیست؛ کلید جدید ساخته نشد.',
  legacy_subscription_audit_unavailable:'بررسی داده‌های اشتراک قدیمی کامل نشد؛ برای جلوگیری از قطع دستگاه‌ها کلید جدید ساخته نشد.',
  existing_subscriptions_require_keypair_recovery:'اشتراک‌های فعلی یا قدیمی وجود دارند؛ برای جلوگیری از قطع آن‌ها کلید جدید ساخته نشد.',
  incomplete_key_material_requires_review:'اطلاعات کلید قبلی به‌صورت ناقص وجود دارد؛ هیچ کلیدی جایگزین نشد.'
 };
 status.textContent=messages[s.reason]||'وضعیت قبلی فرستنده برای ساخت امن کلید کافی نیست؛ هیچ تغییری انجام نشد.';
 init.hidden=false;init.disabled=true;
}
async function refreshStatus(){
 if(busy)return;refresh.disabled=true;
 try{render(await readStatus())}catch(e){status.textContent=e.message||'وضعیت فرستنده دریافت نشد.';init.hidden=false;init.disabled=true}
 finally{refresh.disabled=false}
}
init.addEventListener('click',async()=>{
 if(busy||init.disabled)return;
 busy=true;init.disabled=true;refresh.disabled=true;status.textContent='در حال ساخت و ثبت امن کلید داخلی…';
 try{
  const response=await fetch(api,{method:'POST',cache:'no-store',credentials:'same-origin',headers:{Accept:'application/json','Content-Type':'application/json'},body:JSON.stringify({action:'initialize_push_sender',csrf_token:csrf})});
  let data={};try{data=await response.json()}catch{throw new Error('پاسخ راه‌اندازی قابل خواندن نیست.')}
  if(!response.ok||data.success!==true||!data.result)throw new Error(data.message||'راه‌اندازی فرستنده انجام نشد.');
  render(await readStatus());toast('کلید داخلی ثبت شد. همگام‌سازی Public از مسیر معمول سامانه انجام می‌شود.','success');
 }catch(e){status.textContent=e.message||'راه‌اندازی فرستنده انجام نشد.';toast(status.textContent,'danger')}
 finally{busy=false;refresh.disabled=false;await refreshStatus()}
});
refresh.addEventListener('click',refreshStatus);
refreshStatus();
})();
