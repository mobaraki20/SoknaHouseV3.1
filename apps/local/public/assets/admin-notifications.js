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
const root=document.querySelector('[data-admin-notification-compose]'),box=root?.querySelector('[data-push-sender-setup]');if(!box)return;
const form=box.querySelector('[data-push-sender-form]'),status=box.querySelector('[data-push-sender-status]'),refresh=box.querySelector('[data-push-sender-refresh]'),save=form.querySelector('button[type=submit]');
let busy=false,eligible=false;
function gate(){save.disabled=busy||!eligible;refresh.disabled=busy;}
async function req(input=null){
 const url=new URL(root.dataset.api,document.baseURI);if(input===null)url.searchParams.set('action','push_sender_status');
 const res=await fetch(url,{method:input===null?'GET':'POST',cache:'no-store',credentials:'same-origin',headers:{Accept:'application/json','Content-Type':'application/json'},...(input===null?{}:{body:JSON.stringify({...input,csrf_token:root.dataset.csrf})})});
 const j=await res.json();if(!res.ok||j.success!==true||typeof j.result?.initial_setup_allowed!=='boolean'||typeof j.result?.configuration_present!=='boolean')throw Error(j.message||'وضعیت فرستنده قابل تأیید نیست.');
 return j.result;
}
function render(s){eligible=s.initial_setup_allowed===true;form.hidden=!eligible;status.textContent=s.configuration_present?'تنظیم فرستنده موجود است؛ تحویل واقعی روی گوشی باید جداگانه تأیید شود.':eligible?'فرستنده هنوز تنظیم نشده است.': 'تنظیم قبلی یا اشتراک دستگاه وجود دارد؛ تغییر خودکار برای حفظ اشتراک‌ها مجاز نیست.';gate();}
async function read(){if(busy)return;busy=true;eligible=false;gate();status.textContent='در حال بررسی وضعیت فرستنده…';try{render(await req());}catch(e){form.hidden=true;status.textContent=e.message||'وضعیت فرستنده دریافت نشد.';}finally{busy=false;gate();}}
refresh.addEventListener('click',read);box.addEventListener('toggle',()=>{if(box.open)void read();});
form.addEventListener('submit',async e=>{e.preventDefault();if(busy||!eligible)return;busy=true;eligible=false;gate();const input={action:'initialize_push_sender',bridge_url:form.elements.bridge_url.value.trim(),vapid_public_key:form.elements.vapid_public_key.value.trim(),bridge_token:form.elements.bridge_token.value.trim(),confirm_trusted_sender:form.elements.confirm_trusted_sender.checked};try{render(await req(input));form.reset();}catch(e){status.textContent=e.message||'ثبت تنظیمات تأیید نشد؛ وضعیت را بازخوانی کنید.';}finally{form.elements.bridge_token.value='';busy=false;gate();}});
gate();
})();
