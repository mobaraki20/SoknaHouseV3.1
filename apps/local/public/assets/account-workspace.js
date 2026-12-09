(()=>{'use strict';
const root=document.querySelector('[data-account]');if(!root)return;
const $=(s,r=root)=>r.querySelector(s),api=root.dataset.api,csrf=root.dataset.csrf,status=$('[data-status]');
const roleLabel=r=>({admin:'مدیر',operator:'اپراتور',waiter:'همکار سالن'}[r]||'کاربر');
const toast=(m,tone='success',title='',routine=false)=>window.SoknaUI?.toast?.(m,{tone,title,routine});
function message(text,bad=false){status.textContent=text||'';status.hidden=!text;status.classList.toggle('sc-alert--danger',bad);status.classList.toggle('sc-alert--info',!bad)}
const profileForm=$('[data-profile-form]');let profileReady=false;function setProfileReady(ready){profileReady=ready;profileForm.elements.display_name.disabled=!ready;profileForm.querySelector('button[type=submit]').disabled=!ready;}setProfileReady(false);
function actionError(err,title='عملیات انجام نشد'){message('');toast(err?.message||'عملیات انجام نشد.','danger',title)}
async function request(url,options={}){let res;try{res=await fetch(url,{cache:'no-store',...options})}catch{throw new Error('ارتباط با سامانه برقرار نشد. دوباره تلاش کنید.')}let json;try{json=await res.json()}catch{throw new Error('پاسخ سامانه قابل خواندن نیست.')}if(!res.ok||json.success===false)throw new Error(json.message||'درخواست انجام نشد.');return json}
async function load(){root.setAttribute('aria-busy','true');message('');try{const j=await request(api),a=j.account,f=profileForm;if(!a||typeof a.display_name!=='string'||typeof a.username!=='string'||!a.username||typeof a.role!=='string')throw new Error('اطلاعات حساب کامل نیست. صفحه را تازه کنید.');f.elements.display_name.value=a.display_name||'';f.elements.username.value=a.username||'';f.elements.role_label.value=roleLabel(a.role);setProfileReady(true)}catch(e){message(e.message,true)}finally{root.removeAttribute('aria-busy')}}
async function post(payload){return request(api,{method:'POST',headers:{'Content-Type':'application/json','X-CSRF-Token':csrf},body:JSON.stringify({...payload,csrf_token:csrf})})}
$('[data-profile-form]').addEventListener('submit',async e=>{e.preventDefault();if(!profileReady)return;const f=e.currentTarget;await SoknaUI.busy(f,async()=>{try{await post({action:'profile_save',display_name:f.elements.display_name.value});message('');toast('نام نمایشی ذخیره شد.','success','',true);window.setTimeout(()=>location.reload(),650)}catch(err){actionError(err)}})});
$('[data-password-form]').addEventListener('submit',async e=>{e.preventDefault();const f=e.currentTarget;await SoknaUI.busy(f,async()=>{try{await post({action:'password_change',current_password:f.elements.current_password.value,new_password:f.elements.new_password.value,confirm_password:f.elements.confirm_password.value});f.reset();message('');toast('رمز عبور با موفقیت تغییر کرد.')}catch(err){actionError(err)}})});

const notifRoot=$('[data-notification-preferences]');
if(notifRoot){
  const notifApi=notifRoot.dataset.api,notifCsrf=notifRoot.dataset.csrf,form=notifRoot.querySelector('[data-notification-pref-form]'),pushState=notifRoot.querySelector('[data-notification-push-state]');let notificationSnapshot={},preferencesReady=false;const prefFields=['in_app_enabled','push_enabled','push_operations_enabled','push_management_enabled'];function setPreferencesReady(ready){preferencesReady=ready;for(const name of prefFields)form.elements[name].disabled=!ready;form.querySelector('button[type=submit]').disabled=!ready;if(ready){const enabled=form.elements.push_enabled.checked;form.elements.push_operations_enabled.disabled=!enabled;form.elements.push_management_enabled.disabled=!enabled}}setPreferencesReady(false);pushState.textContent='در حال دریافت تنظیم اعلان…';
  async function notifReq(opt={}){let r;try{r=await fetch(notifApi,{cache:'no-store',credentials:'same-origin',headers:{Accept:'application/json','Content-Type':'application/json'},...opt})}catch{throw new Error('ارتباط با سامانه برقرار نشد. دوباره تلاش کنید.')}let j={};try{j=await r.json()}catch{throw new Error('پاسخ سامانه قابل خواندن نیست.')}if(!r.ok||j.success===false)throw new Error(j.message||'عملیات اعلان انجام نشد.');return j}
  const notifPost=d=>notifReq({method:'POST',body:JSON.stringify({...d,csrf_token:notifCsrf})});
  function renderNotificationPreferences(){const p=notificationSnapshot.preferences||{};form.elements.in_app_enabled.checked=Number(p.in_app_enabled)!==0;form.elements.push_enabled.checked=Number(p.push_enabled)===1;form.elements.push_operations_enabled.checked=Number(p.push_operations_enabled)!==0;form.elements.push_management_enabled.checked=Number(p.push_management_enabled)!==0;const enabled=form.elements.push_enabled.checked;form.elements.push_operations_enabled.disabled=!enabled;form.elements.push_management_enabled.disabled=!enabled;const push=notificationSnapshot.push||{};
    const environment=push.origin_rebind_pending?'انتقال دامنه پابلیک کامل نشده و ارسال دستگاه موقتاً متوقف است.':!push.binding_ready?'اتصال اعلان به دامنه پابلیک هنوز آماده نیست.':!push.bridge_configured?'مسیر ارسال اعلان دستگاه تنظیم نشده است.':!push.vapid_public_key?'کلید امن اعلان دستگاه تنظیم نشده است.':Number(push.subscriptions||0)===0?'هیچ دستگاه فعالی برای این حساب ثبت نشده؛ ثبت دستگاه از «اپ سکنا» انجام می‌شود.':`${Number(push.subscriptions)} دستگاه برای اعلان ثبت شده است.`;
    pushState.textContent=(enabled?'دریافت اعلان دستگاه برای حساب روشن است. ':'اعلان دستگاه برای این حساب خاموش است. ')+environment}
  async function loadNotificationPreferences(){try{const next=(await notifReq()).snapshot;if(!next||!next.preferences||!prefFields.every(name=>Object.hasOwn(next.preferences,name)&&[0,1,'0','1',false,true].includes(next.preferences[name])))throw new Error('پاسخ تنظیم اعلان کامل نیست. صفحه را تازه کنید.');notificationSnapshot=next;renderNotificationPreferences();setPreferencesReady(true)}catch(e){pushState.textContent=e.message||'وضعیت اعلان‌ها دریافت نشد.'}}
  form.addEventListener('submit',async e=>{e.preventDefault();if(!preferencesReady)return;await SoknaUI.busy(form,async()=>{try{await notifPost({action:'preferences',in_app_enabled:form.elements.in_app_enabled.checked,push_enabled:form.elements.push_enabled.checked,push_operations_enabled:form.elements.push_operations_enabled.checked,push_management_enabled:form.elements.push_management_enabled.checked});await loadNotificationPreferences();toast('تنظیم دریافت اعلان ذخیره شد.','success','',true)}catch(err){actionError(err,'تنظیم اعلان ذخیره نشد')}})});
  // A change is an unsaved user choice: never render the last server snapshot over it.
  // Only switch the dependent category controls; hydrate checkboxes after a fresh GET/save.
  form.elements.push_enabled.addEventListener('change',()=>{if(!preferencesReady)return;
    const enabled=form.elements.push_enabled.checked;
    form.elements.push_operations_enabled.disabled=!enabled;
    form.elements.push_management_enabled.disabled=!enabled;
    pushState.textContent=enabled?'اعلان دستگاه برای حساب انتخاب شد؛ برای ثبت، «ذخیره تنظیم دریافت» را بزن.':'اعلان دستگاه خاموش می‌شود؛ برای ثبت، «ذخیره تنظیم دریافت» را بزن.';
  });
  loadNotificationPreferences();
  if(new URLSearchParams(location.search).get('section')==='notifications')requestAnimationFrame(()=>notifRoot.scrollIntoView({block:'start'}));
}

const toastForm=$('[data-toast-pref-form]'),toastCfg=window.__SOKNA_UI_PREFERENCES__;
if(toastForm&&toastCfg?.mode==='local'&&toastCfg.endpoint){
  const field=toastForm.elements.toast_routine_enabled,submit=toastForm.querySelector('button[type=submit]'),feedback=toastForm.querySelector('[data-toast-pref-status]');
  let requested=null;
  const lock=busy=>{field.disabled=busy;submit.disabled=busy;};
  const show=(m,bad=false)=>{feedback.textContent=m;feedback.hidden=!m;feedback.classList.toggle('sc-alert--danger',bad);};
  field.checked=toastCfg.values?.toast_routine_enabled===true;lock(false);
  toastForm.addEventListener('submit',e=>{e.preventDefault();if(requested!==null)return;requested=field.checked;lock(true);show('در حال ذخیره تنظیم نمایش…');document.dispatchEvent(new CustomEvent('sokna:ui-preference-intent',{detail:{key:'toast_routine_enabled',value:requested}}));});
  document.addEventListener('sokna:ui-preferences-saved',e=>{if(requested===null||e.detail?.patch?.toast_routine_enabled!==requested)return;field.checked=e.detail?.values?.toast_routine_enabled===true;requested=null;lock(false);show('تنظیم نمایش ذخیره شد. در تب‌های دیگر، صفحه را تازه کنید.');});
  document.addEventListener('sokna:ui-preferences-sync-failed',()=>{if(requested===null)return;requested=null;field.checked=toastCfg.values?.toast_routine_enabled===true;lock(false);show('ذخیره تنظیم نمایش تأیید نشد؛ پیش از تغییر دوباره، تنظیمات را بازخوانی کنید.',true);});
}
load();
})();
