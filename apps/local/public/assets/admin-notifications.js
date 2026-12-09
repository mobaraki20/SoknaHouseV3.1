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
