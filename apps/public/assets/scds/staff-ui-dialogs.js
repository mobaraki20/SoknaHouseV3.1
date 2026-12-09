(()=>{
  'use strict';
  let dialog=null;
  const ensure=()=>{
    if(dialog)return dialog;
    dialog=document.createElement('dialog');dialog.className='sc-dialog sc-app-dialog';dialog.dataset.appDialog='';dialog.setAttribute('aria-labelledby','soknaDialogTitle');
    dialog.innerHTML=`<form method="dialog" class="sc-app-dialog__panel"><div class="sc-app-dialog__head"><span class="sc-app-dialog__icon" aria-hidden="true">!</span><div><h2 id="soknaDialogTitle" data-dialog-title tabindex="-1"></h2><p data-dialog-message></p></div></div><div class="sc-app-dialog__body" data-dialog-body><div data-dialog-field></div><div class="sc-app-dialog__choices" data-dialog-choices></div></div><div class="sc-app-dialog__actions" data-dialog-actions><div class="sc-app-dialog__action-main" data-dialog-action-main></div><div class="sc-app-dialog__action-safe" data-dialog-action-safe></div></div></form>`;
    document.body.append(dialog);return dialog;
  };
  const button=(label,value,kind='secondary',role='choice')=>{const b=document.createElement('button');b.type='submit';b.value=value;b.dataset.dialogRole=role;b.className=`sc-button ${kind==='primary'?'':kind==='danger'?'sc-button--danger':'sc-button--secondary'}`;b.textContent=label;return b};

  // One global modal contract: when any native dialog is open, the page behind it
  // must not move. Keeping the scrollbar gutter stable prevents the horizontal
  // jump that used to happen when opening settlement/admin dialogs.
  const syncDialogLock=()=>{
    const open=Boolean(document.querySelector('dialog[open]'));
    document.documentElement.classList.toggle('sc-dialog-open',open);
    document.body?.classList.toggle('sc-dialog-open',open);
  };
  const dialogObserver=new MutationObserver(records=>{if(records.some(r=>r.type==='attributes'&&r.attributeName==='open'||r.type==='childList'))queueMicrotask(syncDialogLock)});
  dialogObserver.observe(document.documentElement,{subtree:true,childList:true,attributes:true,attributeFilter:['open']});
  document.addEventListener('close',()=>queueMicrotask(syncDialogLock),true);
  document.addEventListener('cancel',()=>queueMicrotask(syncDialogLock),true);
  queueMicrotask(syncDialogLock);

  let toastRegion=null;
  const ensureToastRegion=()=>{
    // A body-level toast sits behind a native <dialog> because dialogs live in
    // the browser top layer. Route feedback into the open dialog so errors are
    // never hidden by the blurred backdrop.
    const dialogs=[...document.querySelectorAll('dialog[open]')],active=dialogs.at(-1)||null;
    if(active){
      let local=active.querySelector(':scope > [data-dialog-toast-region]');
      if(!local){local=document.createElement('div');local.className='sc-toast-region sc-toast-region--dialog';local.dataset.dialogToastRegion='';local.setAttribute('aria-live','polite');local.setAttribute('aria-atomic','false');active.append(local)}
      return local;
    }
    if(toastRegion?.isConnected)return toastRegion;
    toastRegion=document.createElement('div');
    toastRegion.className='sc-toast-region';
    toastRegion.dataset.toastRegion='';
    toastRegion.setAttribute('aria-live','polite');
    toastRegion.setAttribute('aria-atomic','false');
    document.body.append(toastRegion);
    return toastRegion;
  };
  // One transient message at a time. Never stack three notices over operational controls.
  // A different action may replace a low-priority notice; duplicate events coalesce.
  const toastRegistry=new Map(),toastDedupeWindowMs=4000;
  let activeToast=null;
  const toast=(message,{tone='success',title='',duration=null,actionLabel='',onAction=null,key=''}={})=>{
    const textValue=String(message||'').trim();if(!textValue)return null;
    const safeTone=['success','info','warning','danger'].includes(tone)?tone:'info';
    const identity=String(key||`${safeTone}\u001f${String(title||'')}\u001f${textValue}`),now=Date.now();
    const ttl=duration===null?(safeTone==='danger'?7000:safeTone==='warning'?5500:4200):Math.max(0,Number(duration)||0);
    const previous=toastRegistry.get(identity);
    if(activeToast?.identity===identity&&activeToast.item.isConnected){
      activeToast.at=now;
      if(activeToast.timer)clearTimeout(activeToast.timer);
      if(ttl>0)activeToast.timer=setTimeout(()=>activeToast?.identity===identity&&activeToast?.dismiss?.(),ttl);
      return activeToast.item;
    }
    // A second source reporting the same event a moment later must not flash a new toast.
    if(previous!==undefined&&now-previous<toastDedupeWindowMs)return activeToast?.item||null;
    if(activeToast?.item.isConnected&&activeToast.tone==='danger'&&['info','success'].includes(safeTone))return activeToast.item;
    const region=ensureToastRegion();
    activeToast?.dismiss?.();
    // Some pages previously wrote into different regions (dialog and page body).
    // Remove any orphaned toast in the selected region too.
    region.querySelectorAll(':scope > .sc-toast').forEach(node=>node.remove());
    const item=document.createElement('div');item.className=`sc-toast sc-toast--${safeTone}`;item.dataset.toastKey=identity;
    item.setAttribute('role',safeTone==='danger'?'alert':'status');
    const icon=document.createElement('span');icon.className='sc-toast__icon';icon.setAttribute('aria-hidden','true');icon.textContent=safeTone==='success'?'✓':safeTone==='warning'?'!':safeTone==='danger'?'×':'i';
    const copy=document.createElement('div');copy.className='sc-toast__copy';
    if(title){const strong=document.createElement('strong');strong.textContent=title;copy.append(strong)}
    const label=document.createElement('span');label.textContent=textValue;copy.append(label);item.append(icon,copy);
    const entry={identity,item,at:now,tone:safeTone,timer:null,dismiss:null};
    entry.dismiss=()=>{if(entry.timer)clearTimeout(entry.timer);item.remove();if(activeToast===entry)activeToast=null;};
    if(actionLabel&&typeof onAction==='function'){
      const action=document.createElement('button');action.type='button';action.className='sc-toast__action';action.textContent=actionLabel;
      action.addEventListener('click',()=>{try{onAction()}finally{entry.dismiss()}});item.append(action);
    }
    const close=document.createElement('button');close.type='button';close.className='sc-toast__close';close.setAttribute('aria-label','بستن اعلان');close.textContent='×';close.addEventListener('click',entry.dismiss);item.append(close);
    region.append(item);activeToast=entry;toastRegistry.set(identity,now);
    // Keep the dedupe ledger small even in multi-hour café shifts.
    if(toastRegistry.size>80)for(const [k,t] of toastRegistry)if(now-t>toastDedupeWindowMs)toastRegistry.delete(k);
    requestAnimationFrame(()=>item.classList.add('is-visible'));
    if(ttl>0)entry.timer=setTimeout(entry.dismiss,ttl);
    return item;
  };
  addEventListener('sokna:toast',event=>{const d=event.detail||{};toast(d.message||'',d)});
  const open=({title,message='',field=null,actions=[],focus='safe',choiceLayout='auto'})=>{
    const d=ensure();
    // Duplicate clicks must never try to open the shared dialog twice. The second
    // request is treated as a cancelled duplicate rather than throwing InvalidStateError.
    if(d.open)return Promise.resolve({value:'cancel',input:''});
    return new Promise(resolve=>{
    const titleEl=d.querySelector('[data-dialog-title]'),msg=d.querySelector('[data-dialog-message]'),fieldBox=d.querySelector('[data-dialog-field]'),choicesBox=d.querySelector('[data-dialog-choices]'),actionBox=d.querySelector('[data-dialog-actions]'),mainBox=d.querySelector('[data-dialog-action-main]'),safeBox=d.querySelector('[data-dialog-action-safe]');
    titleEl.textContent=title;msg.textContent=message;msg.hidden=!message;fieldBox.replaceChildren();choicesBox.replaceChildren();mainBox.replaceChildren();safeBox.replaceChildren();choicesBox.dataset.layout=choiceLayout;
    let input=null;
    if(field){const label=document.createElement('label');label.className='sc-field';const span=document.createElement('span');span.className='sc-field__label';span.textContent=field.label||'';input=document.createElement(field.type==='textarea'?'textarea':'input');input.className='sc-control';if(input instanceof HTMLInputElement)input.type=field.type||'text';const preserveAscii=Boolean(field.preserveAscii||field.readOnly),humanize=!preserveAscii&&field.humanDigits!==false;input.value=humanize?(window.SoknaLocale?.humanDigits?.(field.value??'')??String(field.value??'')):(field.value||'');input.placeholder=field.placeholder||'';input.dir=field.dir||'auto';if(field.inputMode)input.inputMode=field.inputMode;if(field.maxLength)input.maxLength=field.maxLength;if(field.readOnly)input.readOnly=true;if(humanize&&!field.readOnly)input.addEventListener('input',()=>{const start=input.selectionStart,end=input.selectionEnd,next=window.SoknaLocale?.humanDigits?.(input.value)??input.value;if(next!==input.value){input.value=next;try{input.setSelectionRange(start,end)}catch{}}});label.append(span,input);fieldBox.append(label)}
    actions.forEach(a=>{const role=a.role||'choice',b=button(a.label,a.value,a.kind,role);if(role==='cancel')safeBox.append(b);else if(role==='choice')choicesBox.append(b);else mainBox.append(b)});
    choicesBox.hidden=!choicesBox.children.length;actionBox.hidden=!mainBox.children.length&&!safeBox.children.length;
    const bodyBox=d.querySelector('[data-dialog-body]'),hasBody=Boolean(input||choicesBox.children.length);
    bodyBox.hidden=!hasBody;d.classList.toggle('is-simple',!hasBody);
    const onClose=()=>{d.removeEventListener('close',onClose);const value=d.returnValue;resolve({value,input:input?.value??''})};d.addEventListener('close',onClose);d.showModal();queueMicrotask(()=>{if(input){input.focus();if(input.readOnly)input.select?.();return}const safe=safeBox.querySelector('button'),primary=mainBox.querySelector('[data-dialog-role="primary"]'),fallback=mainBox.querySelector('button');const target=focus==='primary'?(primary||fallback||safe):(safe||primary||fallback);(target||titleEl).focus()});
    });
  };

  const feedback=(target,message,{tone='info',busy=false}={})=>{
    const node=typeof target==='string'?document.querySelector(target):target;
    if(!(node instanceof HTMLElement))return null;
    const valid=['success','info','warning','danger'].includes(tone)?tone:'info';
    node.textContent=String(message||'');
    node.hidden=!message;
    node.className=`sc-alert sc-event-feedback sc-alert--${valid}`;
    node.setAttribute('role',valid==='danger'?'alert':'status');
    node.setAttribute('aria-live',valid==='danger'?'assertive':'polite');
    if(busy)node.setAttribute('aria-busy','true');else node.removeAttribute('aria-busy');
    return node;
  };
  feedback.clear=target=>{
    const node=typeof target==='string'?document.querySelector(target):target;
    if(!(node instanceof HTMLElement))return;
    node.textContent='';node.hidden=true;node.removeAttribute('aria-busy');
  };

  const busy=async(target,task)=>{
    if(!(target instanceof HTMLElement)||typeof task!=='function')return await task?.();
    if(target.dataset.soknaBusy==='1')return null;
    target.dataset.soknaBusy='1';target.setAttribute('aria-busy','true');
    const controls=target instanceof HTMLFormElement?[...target.querySelectorAll('button[type=\"submit\"],input[type=\"submit\"]')]:[target];
    const state=controls.map(control=>[control,control.disabled]);controls.forEach(control=>{control.disabled=true});
    try{return await task()}finally{state.forEach(([control,disabled])=>{control.disabled=disabled});target.removeAttribute('aria-busy');delete target.dataset.soknaBusy}
  };
  window.SoknaUI={
    toast,busy,feedback,
    async confirm(title,message='',danger=false){const r=await open({title,message,focus:'safe',actions:[{label:'تأیید',value:'ok',kind:danger?'danger':'primary',role:'primary'},{label:'انصراف',value:'cancel',role:'cancel'}]});return r.value==='ok'},
    async prompt(title,{message='',label='توضیح',value='',placeholder='',maxLength=500,required=true,dir='auto',inputMode='',humanNumeric=false,humanDigits=true,preserveAscii=false}={}){const r=await open({title,message,field:{label,value,placeholder,maxLength,dir,inputMode,humanNumeric,humanDigits,preserveAscii},actions:[{label:'تأیید',value:'ok',kind:'primary',role:'primary'},{label:'انصراف',value:'cancel',role:'cancel'}]});if(r.value!=='ok')return null;const v=r.input.trim();return required&&!v?null:v},
    async choose(title,choices,{message='',layout='auto'}={}){const actions=[...choices.map(c=>({label:c.label,value:c.value,kind:c.kind||'secondary',role:'choice'})),{label:'انصراف',value:'cancel',role:'cancel'}];const r=await open({title,message,actions,choiceLayout:layout});return r.value==='cancel'?null:r.value},
    async reveal(title,value,{message='این مقدار فقط همین‌بار نمایش داده می‌شود.'}={}){const r=await open({title,message,field:{label:'مقدار',value,dir:'ltr',readOnly:true,preserveAscii:true},actions:[{label:'بستن',value:'ok',kind:'primary',role:'primary'}]});return r.value==='ok'}
  };
})();
