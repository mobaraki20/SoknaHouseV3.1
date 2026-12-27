(()=>{'use strict';
const root=document.querySelector('[data-staff-consumption-workspace]');if(!root)return;
const appPath=v=>(window.SoknaURL?.path?window.SoknaURL.path(v):v),api=root.dataset.api||appPath('/staff-consumption/api.php'),csrf=root.dataset.csrf||'';
const $=(s,c=root)=>c.querySelector(s),$$=(s,c=root)=>[...c.querySelectorAll(s)];const L=window.SoknaLocale||{date:v=>'—',dateTime:v=>'—',integer:v=>new Intl.NumberFormat('fa-IR').format(Number(v||0)),money:v=>`${new Intl.NumberFormat('fa-IR').format(Number(v||0))} تومان`,percent:v=>`${new Intl.NumberFormat('fa-IR',{maximumFractionDigits:2}).format(Number(v||0))}٪`,humanDigits:v=>String(v??''),numericValue:v=>Number(String(v??'').replace(/[۰-۹]/g,d=>'۰۱۲۳۴۵۶۷۸۹'.indexOf(d)))};const money=n=>L.money(n),Picker=window.SoknaSellablePicker,LineUI=window.SoknaOrderLineUI;if(!Picker||!LineUI)throw new Error('Shared picker/cart controls unavailable.');
const el=(t,c,txt)=>{const x=document.createElement(t);if(c)x.className=c;if(txt!==undefined)x.textContent=txt;return x};
let snap=null,account=null,accountRequestSeq=0,historyRequestSeq=0,benefitSnapshotFresh=false,snapshotRequestSeq=0,benefitEditorReturnFocus=null;
const toast=(m,tone='success',title='')=>window.SoknaUI?.toast?.(m,{tone,title});const setStatus=(m,bad=false)=>{const x=$('[data-status]');x.textContent=m||'';x.hidden=!m;x.className='sc-alert'+(bad?' sc-alert--danger':'')};const actionError=(err,title='عملیات انجام نشد')=>{setStatus('');toast(err?.message||'عملیات انجام نشد.','danger',title)};
async function request(url,opt={}){const r=await fetch(url,{cache:'no-store',credentials:'same-origin',headers:{Accept:'application/json',...(opt.headers||{})},...opt});let j=null;try{j=await r.json()}catch{}if(!r.ok||!j||j.success===false){const supportId=String(j?.support_id||'').trim(),message=j?.message||(!j?'پاسخ معتبری از سرور دریافت نشد.':'عملیات انجام نشد.'),err=new Error(message+(supportId?` · کد پیگیری ${supportId}`:''));if(j!==null)err.status=r.status;err.code=j?.code;err.supportId=supportId;err.definitive=!!(r.ok&&j?.success===false)||['quote_required','quote_changed','price_changed','item_unavailable','bundle_unavailable','bundle_price_invalid'].includes(err.code);throw err}return j}
async function post(payload){if(['policy_save','rule_save','profile_save','override_save'].includes(payload.action)&&!benefitSnapshotFresh)throw new Error('ابتدا اطلاعات مزایا را بازخوانی کن.');return request(api,{method:'POST',headers:{'Content-Type':'application/json','X-CSRF-Token':csrf},body:JSON.stringify({...payload,csrf_token:csrf})})}
function td(v,label=''){const x=document.createElement('td');x.textContent=String(v??'—');if(label)x.dataset.label=label;return x}
function button(txt,fn,variant='secondary'){const b=el('button','sc-button'+(variant==='primary'?'':' sc-button--'+variant),txt);b.type='button';b.addEventListener('click',async()=>{if(b.disabled)return;b.disabled=true;try{await fn(b)}finally{b.disabled=false}});return b}
// Only definite client rejections release an idempotency key. Unknown outcomes must
// reuse the exact original request on a deliberate second click, not silently retry.
function retryGuard(field){let pending=null;return {
  prepare(payload){const fingerprint=JSON.stringify(payload);if(pending&&pending.fingerprint!==fingerprint)throw new Error('نتیجه ثبت قبلی نامشخص است. ابتدا سابقه را بررسی کنید؛ تا آن زمان جزئیات درخواست را تغییر ندهید.');if(!pending)pending={fingerprint,token:crypto.randomUUID()};return {...payload,[field]:pending.token}},
  success(){pending=null},
  failure(err){if(err?.definitive||(Number.isInteger(err?.status)&&err.status>=400&&err.status<500&&![408,409,425,429].includes(err.status)))pending=null},
  unresolved(){return !!pending}
}}
function badge(txt,tone='neutral'){return el('span','sc-badge'+(tone==='neutral'?'':' sc-badge--'+tone),txt)}
function tableEmpty(body,cols,text){if(!body||body.children.length)return;const tr=document.createElement('tr');tr.className='sc-table-empty-row';const cell=td(text,'وضعیت');cell.colSpan=cols;cell.removeAttribute('data-label');cell.append();tr.append(cell);body.append(tr)}
function bool(v){return v===true||v===1||v==='1'}
function dtLocalToSql(v){v=String(v||'').trim();if(!v)return null;return v.replace('T',' ')+(v.length===16?':00':'')}
function sqlToLocal(v){v=String(v||'').trim();return v?v.slice(0,16).replace(' ','T'):''}
function access(cap){return !!snap?.access?.[cap]}
function personnelOptions(select,includeAll=false,historical=false){if(!select||!snap)return;const current=select.value;select.replaceChildren();const first=el('option','',includeAll?'همه پرسنل':'انتخاب پرسنل');first.value=includeAll?'0':'';select.append(first);for(const p of (historical?snap.historical_personnel:snap.personnel)||[]){const o=el('option','',`${p.display_name}${p.job_title?` · ${p.job_title}`:''}${p.linked_user_id?'':' · بدون ورود'}${bool(p.historical_only)?' · سابق / غیرفعال':''}`);o.value=String(p.id);select.append(o)}if([...select.options].some(o=>o.value===current))select.value=current}
function policyOptions(select,allowNone=false){if(!select||!snap?.benefits)return;const current=select.value;select.replaceChildren();if(allowNone){const o=el('option','','بدون مزیت (صریح)');o.value='0';select.append(o)}for(const p of snap.benefits.policies||[]){const o=el('option','',`${p.name}${bool(p.active)?'':' · غیرفعال'}`);o.value=String(p.id);select.append(o)}if([...select.options].some(o=>o.value===current))select.value=current}
function managementTargetOptions(select,scope,current=''){if(!select||!snap?.benefits)return;select.replaceChildren();if(scope==='all'){const o=el('option','','همه اقلام');o.value='0';select.append(o);return}const rows=scope==='category'?(snap.benefits.scope_targets?.categories||[]):snap.benefits.scope_targets?.items||[];for(const row of rows){const o=el('option','',`${row.name}${bool(row.active)?'':' · غیرفعال'}`);o.value=String(row.id);select.append(o)}if([...select.options].some(o=>o.value===String(current)))select.value=String(current)}
function runtimeTargetOptions(panel){const scope=panel.querySelector('[data-runtime-scope]'),target=panel.querySelector('[data-runtime-target]');if(!scope||!target||!snap)return;const current=target.value;target.replaceChildren();if(scope.value==='all'){const o=el('option','','همه اقلام');o.value='0';target.append(o);return}let rows=[];if(scope.value==='category'){const seen=new Map();for(const i of snap.catalog||[])if(!seen.has(i.category_id))seen.set(i.category_id,{id:i.category_id,name:i.category_name});rows=[...seen.values()]}else rows=(snap.catalog||[]).map(i=>({id:i.id,name:i.name}));for(const r of rows){const o=el('option','',r.name);o.value=String(r.id);target.append(o)}if([...target.options].some(o=>o.value===current))target.value=current}
function syncRuntimeBenefit(panel){const box=panel.querySelector('[data-runtime-override]');if(!box)return;const type=box.querySelector('[data-runtime-type]').value,enabled=snap?.module_enabled!==false;for(const [selector,show] of [['[data-runtime-percent]',type==='percent'],['[data-runtime-fixed]',type==='fixed']]){const input=box.querySelector(selector);input.closest('label').hidden=!show;input.disabled=!show||!enabled;}}
function runtimeOverride(panel){const box=panel.querySelector('[data-runtime-override]');if(!box)return null;const type=box.querySelector('[data-runtime-type]').value;if(!type)return null;const scope=box.querySelector('[data-runtime-scope]').value;const id=Number(box.querySelector('[data-runtime-target]').value||0);const reason=box.querySelector('[data-runtime-reason]').value.trim();const out={scope_type:scope,scope_id:scope==='all'?null:id,benefit_type:type,reason};if(type==='percent')out.percent_bps=Math.round(L.numericValue(box.querySelector('[data-runtime-percent]').value,{decimal:true,signed:false})*100);if(type==='fixed')out.fixed_amount=Math.max(0,L.numericValue(box.querySelector('[data-runtime-fixed]').value,{decimal:false,signed:false}));return out}
function bindConsumePanel(panel){
  const mode=panel.dataset.mode,cart=new Map(),pickerHost=panel.querySelector('[data-consume-picker]'),cartEl=panel.querySelector('[data-cart]'),total=panel.querySelector('[data-menu-total]'),quoteEl=panel.querySelector('[data-quote]'),quoteState=panel.querySelector('[data-quote-state]'),personnel=panel.querySelector('[data-personnel-select]'),pickerState={groupId:0,category:'all',query:''};
  const postGuard=retryGuard('request_token');let quoteRevision=0,confirmedQuote=null,pendingQuote=null,noteEditingKey='',noteDraft='',searchComposing=false;const caption=panel.querySelector('[data-consumer-caption]');const runtimeScope=panel.querySelector('[data-runtime-scope]');runtimeScope?.addEventListener('change',()=>runtimeTargetOptions(panel));panel.querySelector('[data-runtime-type]')?.addEventListener('change',()=>syncRuntimeBenefit(panel));
  // Each bundle selection is a distinct priced cart line, as required by
  // OrderCatalogService::normalizeRows / bundleSelectionTx. No pricing is trusted on posting.
  const bundleComponents=item=>Array.isArray(item?.bundle_components)?item.bundle_components:[];
  const fixedComponents=item=>bundleComponents(item).filter(c=>String(c.mode)==='fixed');
  const choices=item=>bundleComponents(item).filter(c=>String(c.mode)==='choice');
  const lineKey=(id,choice=0)=>`${Number(id)}|${Number(choice)}`;
  const priceFor=(item,choice=0)=>{
    const extra=fixedComponents(item).reduce((n,c)=>n+Number(c.price_delta||0),0);
    const selected=choice?choices(item).find(c=>Number(c.item_id)===Number(choice)):null;
    return Number(item.price||0)+extra+Number(selected?.price_delta||0);
  };
  const itemQuantity=id=>[...cart.values()].filter(r=>Number(r.id)===Number(id)).reduce((n,r)=>n+Number(r.quantity||0),0);
  function items(){return [...cart.values()].map(x=>({id:x.id,quantity:x.quantity,expected_price:x.price,note:String(x.note||'').trim().slice(0,500),fulfillment_mode:'dine_in',bundle_choice_item_id:x.bundle_choice_item_id||0}))}
  function consumerReady(){if(mode==='self')return !!snap?.self_personnel;return Number(personnel?.value||0)>0}
  function addItem(id,choice=0){
    if(!consumerReady()){setStatus(mode==='self'?'برای این حساب پرسنل فعال متصل نشده است.':'اول مصرف‌کننده را انتخاب کنید.',true);return false}
    const item=(snap?.catalog||[]).find(x=>Number(x.id)===Number(id));if(!item)return false;
    const fixed=fixedComponents(item),availableChoices=choices(item).filter(c=>c.available!==false);
    if(fixed.some(c=>c.available===false)){setStatus('یکی از اجزای ثابت «'+item.name+'» موجود نیست.',true);return false}
    if(choices(item).length&&(!choice||!availableChoices.some(c=>Number(c.item_id)===Number(choice)))){setStatus('برای ترکیب «'+item.name+'» یکی از گزینه‌های موجود را انتخاب کنید.',true);return false}
    if(!choices(item).length&&Number(choice)!==0){setStatus('این ترکیب انتخاب جداگانه ندارد.',true);return false}
    const price=priceFor(item,choice);if(!Number.isSafeInteger(price)||price<0){setStatus('قیمت ترکیب معتبر نیست؛ مورد را بررسی کنید.',true);return false}
    const key=lineKey(item.id,choice),chosen=availableChoices.find(c=>Number(c.item_id)===Number(choice));
    const row=cart.get(key)||{id:Number(item.id),name:String(item.name),price,quantity:0,note:'',bundle_choice_item_id:Number(choice),choice_name:chosen?String(chosen.name||'انتخاب ترکیب'):''};
    if(row.quantity>=50){setStatus('حداکثر تعداد این قلم ۵۰ عدد است.',true);return false}
    if(!cart.has(key)&&cart.size>=30){setStatus('حداکثر ۳۰ ردیف مصرف مجاز است.',true);return false}
    if([...cart.values()].reduce((n,r)=>n+r.quantity,0)>=100){setStatus('حداکثر ۱۰۰ عدد در یک ثبت مجاز است.',true);return false}
    // Keep the priced segment frozen until quote/post; server revalidates it.
    row.quantity++;cart.set(key,row);setStatus('');renderCart();clearQuote();renderPicker();return true
  }
  function showBundleChoice(id,trigger){
    const item=(snap?.catalog||[]).find(x=>Number(x.id)===Number(id));if(!item)return;
    if(!consumerReady()){setStatus('ابتدا مصرف‌کننده را مشخص کنید.',true);return}
    if(fixedComponents(item).some(c=>c.available===false)){setStatus('یکی از اجزای ثابت این ترکیب ناموجود است.',true);return}
    const offered=choices(item).filter(c=>c.available!==false);
    if(!offered.length){setStatus('گزینهٔ قابل انتخابی برای این ترکیب موجود نیست.',true);return}
    const dialog=el('dialog','sc-consumption-bundle-dialog');dialog.setAttribute('aria-label',`انتخاب اجزای ${item.name}`);
    const box=el('div','sc-consumption-bundle-box');
    const head=el('div','sc-consumption-bundle-head');head.append(el('strong','',item.name),el('small','',item.bundle_choice_label||'یکی از گزینه‌ها را انتخاب کنید'));
    const list=el('div','sc-consumption-bundle-options');
    for(const choice of offered){const b=el('button','sc-consumption-bundle-option');b.type='button';b.dataset.choiceId=String(choice.item_id);const title=el('strong','',String(choice.name||'انتخاب'));const label=el('small','',money(priceFor(item,choice.item_id)));b.append(title,label);b.addEventListener('click',()=>{if(addItem(id,choice.item_id))dialog.close('selected')});list.append(b)}
    const footer=el('div','sc-consumption-bundle-foot');const cancel=el('button','sc-button sc-button--secondary','انصراف');cancel.type='button';cancel.addEventListener('click',()=>dialog.close('cancel'));footer.append(cancel);box.append(head,list,footer);dialog.append(box);
    dialog.addEventListener('close',()=>{dialog.remove();const focusTarget=trigger?.isConnected?trigger:pickerHost.querySelector(`[data-consume-bundle="${Number(id)}"]`);focusTarget?.focus?.({preventScroll:true})},{once:true});
    panel.append(dialog);dialog.showModal();list.querySelector('button')?.focus();
  }
  // Retain keyboard position across local redraws. Never rebuild a live IME composition.
  const focusAttrs=['data-consume-add','data-consume-bundle','data-consume-group','data-consume-category','data-consume-delta','data-consume-line-key','data-consume-toggle','data-consume-note-toggle','data-consume-note-input','data-consume-note-confirm'];
  function captureFocus(host){const a=document.activeElement;if(!a||!host.contains(a))return null;if(a.matches('[data-consume-search]'))return {search:true,start:a.selectionStart,end:a.selectionEnd,direction:a.selectionDirection};const attrs=focusAttrs.filter(k=>a.hasAttribute(k)).map(k=>[k,a.getAttribute(k)]);return attrs.length?{attrs}:null}
  function restoreFocus(host,state){if(!state)return;const node=state.search?host.querySelector('[data-consume-search]'):[...host.querySelectorAll('button,input,textarea')].find(x=>state.attrs.every(([k,v])=>x.getAttribute(k)===v));if(!node||node.disabled)return;node.focus({preventScroll:true});if(state.search)node.setSelectionRange(state.start??node.value.length,state.end??node.value.length,state.direction||'none')}
  function renderPicker(){
    if(!pickerHost||searchComposing)return;
    const focus=captureFocus(pickerHost);
    const view=Picker.render({catalog:snap?.catalog||[],groups:snap?.catalog_groups||[],state:pickerState,prefix:'consume',quantity:i=>itemQuantity(i.id),money,addVerb:'افزودن',targetLabel:'سبد مصرف',itemLabel:'آیتم قابل انتخاب',integratedHeader:true,showCategoryLabel:false,categoryIcons:true});
    pickerHost.innerHTML=view.html;
    for(const button of pickerHost.querySelectorAll('[data-consume-add]')){const item=(snap?.catalog||[]).find(x=>Number(x.id)===Number(button.dataset.consumeAdd));if(!item||!bundleComponents(item).length)continue;const options=choices(item),offered=options.filter(c=>c.available!==false),priceNode=button.querySelector('.sc-order-product__price');if(options.length){button.dataset.consumeBundle=button.dataset.consumeAdd;delete button.dataset.consumeAdd;button.setAttribute('aria-label',`انتخاب ترکیب ${item.name}`);const control=button.querySelector('.sc-order-product__add');if(control)control.textContent='انتخاب';const prices=offered.map(c=>priceFor(item,c.item_id));if(priceNode)priceNode.textContent=prices.length?`${Math.min(...prices)===Math.max(...prices)?'':'از '}${money(Math.min(...prices))}`:'ناموجود';}else if(priceNode){priceNode.textContent=money(priceFor(item));}}

    pickerHost.querySelectorAll('[data-consume-group]').forEach(b=>b.addEventListener('click',()=>{pickerState.groupId=Number(b.dataset.consumeGroup||0);Picker.normalizeSelection(snap?.catalog_groups||[],pickerState,true);renderPicker()}));
    pickerHost.querySelectorAll('[data-consume-category]').forEach(b=>b.addEventListener('click',()=>{pickerState.category=b.dataset.consumeCategory||'all';renderPicker()}));
    const search=pickerHost.querySelector('[data-consume-search]');
    search?.addEventListener('compositionstart',()=>{searchComposing=true});
    search?.addEventListener('compositionend',e=>{searchComposing=false;pickerState.query=e.target.value;renderPicker()});
    search?.addEventListener('input',e=>{pickerState.query=e.target.value;if(e.isComposing||searchComposing)return;renderPicker()});
    pickerHost.querySelectorAll('[data-consume-add]').forEach(b=>b.addEventListener('click',()=>addItem(Number(b.dataset.consumeAdd))));
    pickerHost.querySelectorAll('[data-consume-bundle]').forEach(b=>b.addEventListener('click',()=>showBundleChoice(Number(b.dataset.consumeBundle),b)));
    restoreFocus(pickerHost,focus);
  }
  function renderCart(){
    const focus=captureFocus(cartEl);const quantity=[...cart.values()].reduce((n,row)=>n+Math.max(0,Number(row.quantity)||0),0),jump=panel.querySelector('[data-cart-jump]'),count=jump?.querySelector('[data-cart-count]');if(count)count.textContent=L.integer(quantity);if(jump)jump.setAttribute('aria-label',`رفتن به سبد مصرف؛ ${quantity?`${L.integer(quantity)} عدد`:'سبد خالی'}`);cartEl.replaceChildren();let sum=0;
    if(!cart.size)cartEl.append(el('div','sc-empty','با انتخاب آیتم، به سبد اضافه می‌شود.'));
    // Use the same actual order-line renderer and stepper as hall ordering,
    // not a visual imitation of sc-cart-line/sc-quantity.
    for(const [key,row] of cart){
      sum+=row.price*row.quantity;
      const article=el('div','sc-consumption-order-line');
      const editingNote=noteEditingKey===key;
      const noteTool=`<button type="button" class="sc-text-button${editingNote||row.note?' is-active':''}" data-consume-note-toggle="${LineUI.esc(key)}" aria-expanded="${editingNote?'true':'false'}">${row.note?'ویرایش یادداشت':'یادداشت آیتم'}</button>`;
      const noteContent=editingNote?LineUI.noteEditor({value:noteDraft,label:`یادداشت ${row.name}`,inputAttrs:{'data-consume-note-input':key},confirmAttrs:{'data-consume-note-confirm':key}})
        :row.note?`<div class="sc-order-line__note-preview"><span>یادداشت</span><p>${LineUI.esc(row.note)}</p></div>`:'';
      article.innerHTML=LineUI.renderLine({
        rootAttrs:{'data-consume-line':key},toggleAttrs:{'data-consume-toggle':key},name:row.name,
        badges:row.choice_name?LineUI.badge(row.choice_name,'is-choice'):'',
        quantity:row.quantity,amount:money(row.price*row.quantity),
        open:true,
        editHtml:LineUI.stepper({value:row.quantity,min:0,max:50,label:`تعداد ${row.name}`,minus:{'data-consume-delta':'-1','data-consume-line-key':key},plus:{'data-consume-delta':'1','data-consume-line-key':key}})
          +`<span class="sc-order-unit-price">قیمت واحد <b>${money(row.price)}</b></span><div class="sc-order-line__tools">${noteTool}${noteContent}</div>`,
      });
      const confirmNote=()=>{if(noteEditingKey!==key)return;row.note=String(noteDraft||'').trim().slice(0,500);cart.set(key,row);noteEditingKey='';noteDraft='';clearQuote();renderCart();};
      article.querySelector('[data-consume-note-toggle]')?.addEventListener('click',()=>{if(noteEditingKey===key){noteEditingKey='';noteDraft='';}else{noteEditingKey=key;noteDraft=row.note||'';}renderCart();if(noteEditingKey===key)cartEl.querySelector('[data-consume-note-input]')?.focus();});
      article.querySelector('[data-consume-note-input]')?.addEventListener('input',e=>{noteDraft=LineUI.humanizeInput(e.currentTarget)});
      article.querySelector('[data-consume-note-input]')?.addEventListener('keydown',e=>{if(e.isComposing||e.keyCode===229)return;if(e.key==='Enter'){e.preventDefault();confirmNote()}else if(e.key==='Escape'){e.preventDefault();noteEditingKey='';noteDraft='';renderCart()}});
      article.querySelector('[data-consume-note-confirm]')?.addEventListener('click',confirmNote);
      article.querySelectorAll('[data-consume-delta]').forEach(b=>b.addEventListener('click',()=>change(key,Number(b.dataset.consumeDelta))));
      article.querySelector('[data-consume-toggle]')?.addEventListener('click',e=>{
        const line=e.currentTarget.closest('.sc-order-line'),editor=line?.querySelector('.sc-order-line__edit');
        if(!line||!editor)return;const open=e.currentTarget.getAttribute('aria-expanded')==='true';
        e.currentTarget.setAttribute('aria-expanded',open?'false':'true');line.classList.toggle('is-open',!open);editor.hidden=open;
      });
      cartEl.append(article);
    }
    total.textContent=money(sum);restoreFocus(cartEl,focus);
  }
  function change(key,d){const row=cart.get(key);if(!row)return;if(d>0&&[...cart.values()].reduce((n,r)=>n+r.quantity,0)>=100){setStatus('حداکثر ۱۰۰ عدد در یک ثبت مجاز است.',true);return}row.quantity=Math.max(0,Math.min(50,row.quantity+d));if(!row.quantity){cart.delete(key);if(noteEditingKey===key){noteEditingKey='';noteDraft='';}}renderCart();clearQuote();renderPicker()}
  function clearQuote(){++quoteRevision;confirmedQuote=null;quoteEl.replaceChildren();quoteState.textContent='مزایا هنوز محاسبه نشده';quoteState.className='sc-badge'}
  function renderQuote(q){quoteEl.replaceChildren();const rows=[['ارزش منویی',q.menu_value_amount],['مزیت',q.benefit_amount],['تخفیف',q.discount_amount],['قابل پرداخت',q.payable_amount]];for(const [k,v] of rows){const x=el('div','sc-money-row');x.append(el('span','',k),el('strong','',money(v)));quoteEl.append(x)}for(const line of q.lines||[]){for(const a of line.daily_allocations||[]){const x=el('div','sc-money-row');const r=a.resolution||{};x.append(el('span','',`${line.item_name} · ${L.integer(a.quantity)} واحد · ${benefitTypeLabel(r.benefit_type)}${r.source_id?' · قانون '+L.integer(r.source_id):''}${a.remaining_daily_quantity!==null?' · باقی‌مانده '+L.integer(a.remaining_daily_quantity):''}`),el('strong','',money(a.benefit_amount)));quoteEl.append(x)}}quoteState.textContent=q.payable_amount===0?'رایگان طبق مزایا':'محاسبه شد';quoteState.className='sc-badge '+(q.payable_amount===0?'sc-badge--success':'')}
  function payload(action){const p={action,items:items(),note:panel.querySelector('[data-note]').value||''};if(mode==='proxy')p.personnel_id=Number(personnel.value||0);const ro=runtimeOverride(panel);if(ro)p.runtime_override=ro;return p}
  async function quote(){if(postGuard.unresolved())throw new Error('ابتدا نتیجه ثبت قبلی را با همان درخواست بررسی کنید.');clearQuote();if(!cart.size)throw new Error('حداقل یک آیتم انتخاب کنید.');if(!consumerReady())throw new Error(mode==='self'?'برای این حساب پرسنل فعال متصل نشده است.':'مصرف‌کننده را انتخاب کنید.');setStatus('');const p=payload(mode==='self'?'quote_self':'quote_proxy'),signature=JSON.stringify(p),revision=++quoteRevision;const j=await post(p);if(revision!==quoteRevision||JSON.stringify(payload(mode==='self'?'quote_self':'quote_proxy'))!==signature)return;if(!j.quote||!/^[a-f0-9]{64}$/.test(j.quote.confirmation_signature||'')||!['menu_value_amount','benefit_amount','discount_amount','payable_amount'].every(k=>Number.isSafeInteger(j.quote[k])&&j.quote[k]>=0)||j.quote.menu_value_amount-j.quote.benefit_amount-j.quote.discount_amount!==j.quote.payable_amount)throw new Error('نتیجه محاسبه معتبر نیست.');confirmedQuote={signature,token:j.quote.confirmation_signature};renderQuote(j.quote)}
  async function submit(){if(noteEditingKey)throw new Error('یادداشت قلم را تأیید کنید یا ویرایش آن را ببندید.');if(!cart.size)throw new Error('حداقل یک آیتم انتخاب کنید.');if(!consumerReady())throw new Error(mode==='self'?'برای این حساب پرسنل فعال متصل نشده است.':'مصرف‌کننده را انتخاب کنید.');const quotePayload=payload(mode==='self'?'quote_self':'quote_proxy'),chosen=postGuard.unresolved()?pendingQuote:confirmedQuote;if(!chosen||chosen.signature!==JSON.stringify(quotePayload))throw new Error(postGuard.unresolved()?'برای بررسی ثبت قبلی، سبد و مشخصات همان درخواست را بازگردانید.':'ابتدا مزایا را محاسبه و مبلغ را بررسی کنید.');const p=postGuard.prepare({...quotePayload,action:mode==='self'?'post_self':'post_proxy',confirmation_signature:chosen.token});pendingQuote=chosen;setStatus('');const controls=[...panel.querySelectorAll('input,select,textarea,button')],disabled=controls.map(x=>x.disabled);controls.forEach(x=>x.disabled=true);let j;try{j=await post(p);if(j.success!==true||!Number.isSafeInteger(j.consumption_id)||j.consumption_id<1||typeof j.public_code!=='string'||!j.public_code||!Number.isSafeInteger(j.payable_amount)||j.payable_amount<0)throw new Error('رسید ثبت قابل تأیید نیست.')}catch(err){postGuard.failure(err);if(!postGuard.unresolved())pendingQuote=null;if(['quote_changed','quote_required','price_changed','item_unavailable','bundle_unavailable','bundle_price_invalid'].includes(err?.code))clearQuote();if(postGuard.unresolved())throw new Error('نتیجه ثبت مصرف نامشخص است. بدون تغییر سبد، برای بررسی همان درخواست دوباره «ثبت مصرف» را بزنید؛ ثبت تازه نسازید.');throw err}finally{controls.forEach((x,i)=>{if(x.isConnected)x.disabled=disabled[i]})}postGuard.success();pendingQuote=null;cart.clear();noteEditingKey='';noteDraft='';renderCart();clearQuote();renderPicker();panel.querySelector('[data-note]').value='';toast(`مصرف ${j.public_code} ثبت شد · قابل پرداخت ${money(j.payable_amount)}`);try{if(await loadSnapshot(false)&&Number($('[data-account-personnel]')?.value||0)>0)await loadAccount()}catch(err){toast('مصرف ثبت شد، اما تازه‌سازی اطلاعات انجام نشد؛ برای مشاهده مانده، صفحه را تازه کنید.','warning')}}
  panel.querySelector('[data-quote-button]').addEventListener('click',async e=>{const b=e.currentTarget,feedback=panel.querySelector('[data-consume-feedback]');b.disabled=true;if(feedback){feedback.hidden=true;feedback.textContent='';}try{await quote()}catch(err){if(feedback){feedback.textContent=err?.message||'محاسبه مزایا انجام نشد.';feedback.hidden=false;}else actionError(err)}finally{b.disabled=false}});panel.querySelector('[data-post-button]').addEventListener('click',async e=>{const b=e.currentTarget;b.disabled=true;try{await submit();const feedback=panel.querySelector('[data-consume-feedback]');if(feedback){feedback.hidden=true;feedback.textContent='';}}catch(err){const feedback=panel.querySelector('[data-consume-feedback]');if(feedback){feedback.textContent=err?.message||'ثبت مصرف انجام نشد.';feedback.hidden=false;}else actionError(err);}finally{b.disabled=false}});personnel?.addEventListener('change',clearQuote);panel.addEventListener('input',e=>{if(e.target.closest?.('[data-runtime-override],[data-note]'))clearQuote()});panel.addEventListener('change',e=>{if(e.target.closest?.('[data-runtime-override],[data-note]'))clearQuote()});
  return {render(){if(!postGuard.unresolved())clearQuote();if(mode==='self'&&caption){caption.textContent=snap.self_personnel?`${snap.self_personnel.display_name}${snap.self_personnel.job_title?` · ${snap.self_personnel.job_title}`:''}`:'برای این حساب پرسنل فعال متصل نشده است.'}if(personnel)personnelOptions(personnel,false);renderPicker();runtimeTargetOptions(panel);renderCart()}};
}
const consumePanels=$$('[data-consume-panel]').map(bindConsumePanel);
async function cancelUnconsumed(r){if(!await SoknaUI.confirm('ابطال سند مصرف','فقط اگر این مصرف انجام نشده و مواد قابل بازگشت هستند تأیید کنید. سندهای دارای وضعیت نامطمئن آماده‌سازی یا اسناد وابسته بعدی پذیرفته نمی‌شوند.',true))return;const reason=await SoknaUI.prompt('دلیل ابطال',{label:'دلیل ابطال مصرف',maxLength:200});if(!reason)return;try{const result=await post({action:'cancel_unconsumed',consumption_id:Number(r.id),personnel_id:Number(r.consumer_personnel_id),reason,request_id:'staff-void-web:'+r.id,confirm_not_consumed:true});if(result.status!=='reversed'||Number(result.consumption_id)!==Number(r.id))throw new Error('رسید ابطال معتبر نیست؛ سابقه را بررسی کنید.');await loadSnapshot(false);if(account&&Number(account.personnel_id)===Number(r.consumer_personnel_id))await loadAccount();toast('سند مصرف ابطال شد.')}catch(e){actionError(e)}}
const correctionGuards=new Map();
const payableView=r=>Number(r.corrected_payable_amount??r.payable_amount)===Number(r.payable_amount)?money(r.payable_amount):`${money(r.corrected_payable_amount)} (اولیه ${money(r.payable_amount)})`;
async function showCorrections(r){try{const j=await request(`${api}?action=corrections&consumption_id=${Number(r.id)}`);if(Number(j.consumption_id)!==Number(r.id)||!Array.isArray(j.rows))throw new Error('سابقه اصلاح معتبر نیست.');const details=j.rows.map(c=>`${L.dateTime(c.occurred_at)} · ${c.disposition==='wasted'?'ضایعات':'مصرف واقعی'} · ${money(c.previous_payable_amount)} ← ${money(c.corrected_payable_amount)} · ${c.reason} · ${c.actor_name}`).join('\n');await SoknaUI.confirm('سابقه اصلاح سند',details||'اصلاحی ثبت نشده است.',false)}catch(e){actionError(e)}}
async function correctConsumed(r){try{
 const disposition=await SoknaUI.choose('وضعیت واقعی همین اقلام',[{label:'مصرف انجام شده',value:'consumed'},{label:'ضایعات؛ مواد قبلاً مصرف شده‌اند',value:'wasted'}],{message:'فقط همین شخص، اقلام و تعداد اولیه؛ برگشت مواد یا تغییر سهمیه انجام نمی‌شود.'});if(disposition===null)return;
 const raw=await SoknaUI.prompt('مبلغ صحیح پرداختنی',{label:'مبلغ اصلاح‌شده (تومان)',value:String(r.corrected_payable_amount??r.payable_amount),dir:'ltr',inputMode:'numeric',humanNumeric:true,money:true});if(raw===null)return;if(String(raw).trim()==='')throw new Error('مبلغ صحیح لازم است.');
 const amount=L.numericValue(raw,{decimal:false,signed:false});if(!Number.isSafeInteger(amount)||amount<0||amount>Number(r.menu_value_amount))throw new Error('مبلغ اصلاحی معتبر نیست.');
 const reason=await SoknaUI.prompt('دلیل اصلاح',{label:'دلیل روشن اصلاح',maxLength:200});if(!reason)return;
 if(!await SoknaUI.confirm('ثبت اصلاح مصرف واقعی',`پرداختنی ${money(r.corrected_payable_amount??r.payable_amount)} ← ${money(amount)}. سابقه اولیه، موجودی، چاپ و سهمیه تغییر نمی‌کنند.`,true))return;
 const id=Number(r.id);let guard=correctionGuards.get(id);if(!guard){guard=retryGuard('request_id');correctionGuards.set(id,guard)}
 const payload=guard.prepare({action:'correct_consumed',consumption_id:id,personnel_id:Number(r.consumer_personnel_id),expected_correction_id:Number(r.correction_id||0),corrected_payable_amount:amount,disposition,reason,confirm_same_items_no_stock_return:true});
 let result;try{result=await post(payload)}catch(e){guard.failure(e);throw e}
 if(Number(result.consumption_id)!==id||Number(result.corrected_payable_amount)!==amount||Number(result.correction_id)<1)throw new Error('رسید اصلاح معتبر نیست؛ سابقه را بررسی کنید.');guard.success();correctionGuards.delete(id);
 await loadSnapshot(false);if(account&&Number(account.personnel_id)===Number(r.consumer_personnel_id))await loadAccount();toast('سند اصلاحی ثبت شد.');
 }catch(e){actionError(e)}}
const voidReasons={reversed:'باطل‌شده',corrected:'دارای اصلاح',inactive_personnel:'پرسنل غیرفعال',order_unavailable:'وضعیت سفارش نامعتبر',later_dependency:'سند وابسته بعدی در همان روز',external_settlement:'تسویه مستقل',preparation_claimed:'آماده‌سازی آغاز شده',preparation_uncertain:'وضعیت چاپ یا آماده‌سازی نامطمئن',eligibility_unavailable:'کنترل وضعیت آماده‌سازی/تسویه در دسترس نیست؛ ابطال غیرفعال است',review_required:'نیازمند تأیید عدم مصرف و کنترل نهایی سرور'};
function historyStatus(message,tone='info'){
  const box=$('[data-history-feedback]');if(!box)return;
  box.textContent=message||'';box.hidden=!message;box.dataset.tone=tone;box.className=`sc-alert ${tone==='info'?'sc-alert--info':'sc-alert--warning'}`;
}
function setHistoryStale(stale){
  const body=$('[data-history]');if(body){body.dataset.stale=stale?'1':'0';body.querySelectorAll('button').forEach(button=>button.disabled=stale)}
  const pager=$('[data-history-pager]');pager?.querySelectorAll('button').forEach(button=>button.disabled=stale);
}
function historyMessage(message){
  const body=$('[data-history]');if(!body)return;
  body.replaceChildren();tableEmpty(body,11,message);
  $('[data-history-pager]')?.replaceChildren();historyStatus(message);setHistoryStale(true);
}
function historyDetails(r){
  const details=document.createElement('details');details.className='sc-history-card-details';
  details.append(el('summary','','اقلام و مبالغ'));
  const list=document.createElement('dl');list.className='sc-history-card-details__list';
  const values=[
    ['مصرف‌کننده',r.consumer_name_snapshot||'—'],
    ['ثبت‌کننده',r.recorder_name||'—'],
    ['اقلام',r.items_summary||'—'],
    ['ارزش منویی',money(r.menu_value_amount)],
    ['مزیت',money(r.benefit_amount)],
    ['قابل پرداخت',payableView(r)],
    ['هزینه شناخته‌شده',money(r.known_cost_amount)]
  ];
  for(const [label,value] of values){const row=document.createElement('div');row.append(el('dt','',label),el('dd','',value));list.append(row)}
  details.append(list);return details;
}
function syncHistoryMobileCells(scope=root){
  const mobile=window.matchMedia?.('(max-width:760px)').matches===true;
  scope.querySelectorAll('[data-history-mobile-hidden]').forEach(cell=>{
    if(mobile)cell.style.setProperty('display','none','important');else cell.style.removeProperty('display');
  });
}
const historyMobileMedia=window.matchMedia?.('(max-width:760px)');
historyMobileMedia?.addEventListener?.('change',()=>syncHistoryMobileCells());
function renderHistory(rows=snap?.history||[]){
  const body=$('[data-history]');if(!body)return;body.replaceChildren();
  if(!rows.length){tableEmpty(body,11,'سابقه‌ای مطابق فیلتر وجود ندارد.');return}
  for(const r of rows){
    const tr=document.createElement('tr');tr.dataset.consumptionId=r.id;
    const doc=td('','سند'),actions=td('','وضعیت و عملیات'),code=el('bdi','sc-canonical-id',r.public_code);
    code.dir='auto';code.style.overflowWrap='anywhere';doc.append(code);
    const canManage=access('staff_consumption_proxy')&&access('staff_account_manage')&&access('staff_consumption_reports');
    actions.append(badge(r.status==='reversed'?'باطل‌شده':r.correction_id?'اصلاح‌شده':'ثبت‌شده',r.status==='reversed'?'danger':'neutral'));
    if(r.status==='posted'&&canManage){
      const prep={claimed:'آماده‌سازی آغاز شده',uncertain:'چاپ یا آماده‌سازی نامطمئن',no_dispatch_evidence:'نشانه‌ای از ارسال به آماده‌سازی نیست',unknown:'وضعیت آماده‌سازی نامشخص'};
      actions.append(el('small','sc-muted',prep[r.preparation_state]||prep.unknown));
      const reason=voidReasons[r.void_precheck]||'وضعیت ابطال قابل تأیید نیست؛ بازخوانی کنید.';
      actions.append(el('small','sc-muted',reason));
      if(r.void_precheck==='review_required'&&!r.correction_id){
        const v=button('بررسی ابطال مصرف',()=>cancelUnconsumed(r),'danger');v.dataset.consumptionVoid='1';actions.append(v);
      }
    }
    const consumer=td(r.consumer_name_snapshot,'مصرف‌کننده');consumer.dataset.historyMobileHidden='1';
    const recorder=td(r.recorder_name,'ثبت‌کننده');recorder.dataset.historyMobileHidden='1';
    const items=td(r.items_summary,'اقلام');items.dataset.historyMobileHidden='1';
    const menu=td(money(r.menu_value_amount),'ارزش منویی');menu.dataset.historyMobileHidden='1';
    const benefit=td(money(r.benefit_amount),'مزیت');benefit.dataset.historyMobileHidden='1';
    const payable=td(payableView(r),'قابل پرداخت');payable.dataset.historyMobileHidden='1';
    const cost=td(r.known_cost_amount===null?'—':money(r.known_cost_amount),'هزینه شناخته‌شده');cost.dataset.historyMobileHidden='1';
    const date=td(L.date(r.business_date),'تاریخ');
    const details=td('','جزئیات');details.dataset.historyMobileDetails='1';details.append(historyDetails(r));
    tr.append(doc,actions,consumer,recorder,items,menu,benefit,payable,cost,date,details);body.append(tr);
  }
  syncHistoryMobileCells(body);
}
function historyFilters(){return {personnel_id:Number($('[data-history-personnel]')?.value||0),q:$('[data-history-query]')?.value.trim()||'',status:$('[data-history-status]')?.value||'all',from:$('[data-history-from]')?.value||'',to:$('[data-history-to]')?.value||''}}
function updateHistoryFilterSummary(){
  const target=$('[data-history-filter-summary]');if(!target)return;
  const filters=historyFilters(),person=$('[data-history-personnel]')?.selectedOptions?.[0]?.textContent||'همه پرسنل';
  const status=({all:'همه وضعیت‌ها',posted:'ثبت‌شده',reversed:'باطل‌شده',corrected:'دارای اصلاح'})[filters.status]||'همه وضعیت‌ها';
  const query=filters.q?`جست‌وجو: ${filters.q}`:'بدون جست‌وجو';
  const range=filters.from||filters.to?`${filters.from?L.date(filters.from):'ابتدا'} تا ${filters.to?L.date(filters.to):'امروز'}`:'همه تاریخ‌ها';
  target.textContent=[person,status,query,range].join(' · ');
}
function historyDateDisplay(name){
  const source=$(`[data-history-${name}]`);return source?.nextElementSibling?.querySelector('.sc-jalali-date')||null;
}
function setHistoryDateError(name,message=''){
  const source=$(`[data-history-${name}]`),error=$(`[data-history-${name}-error]`),display=historyDateDisplay(name);
  if(error){error.textContent=message||'';error.hidden=!message}
  const ids=`staff-history-${name}-hint staff-history-${name}-error`;
  source?.setAttribute('aria-describedby',ids);
  if(message)source?.setAttribute('aria-invalid','true');else source?.removeAttribute('aria-invalid');
  if(display){display.setAttribute('aria-describedby',ids);if(message)display.setAttribute('aria-invalid','true');else display.removeAttribute('aria-invalid')}
}
function syncHistoryDateA11y(){
  for(const name of ['from','to']){
    const source=$(`[data-history-${name}]`),display=historyDateDisplay(name);
    source?.setAttribute('aria-describedby',`staff-history-${name}-hint staff-history-${name}-error`);
    if(source)source.placeholder='اختیاری';
    if(display){display.placeholder='اختیاری';display.setAttribute('aria-describedby',`staff-history-${name}-hint staff-history-${name}-error`)}
  }
}
function validHistoryIsoDate(value){
  const m=/^(\d{4})-(\d{2})-(\d{2})$/.exec(String(value||''));if(!m)return false;
  const y=Number(m[1]),month=Number(m[2]),day=Number(m[3]),d=new Date(Date.UTC(y,month-1,day));
  return d.getUTCFullYear()===y&&d.getUTCMonth()===month-1&&d.getUTCDate()===day;
}
function validateHistoryRange(){
  let valid=true;const values={from:$('[data-history-from]')?.value||'',to:$('[data-history-to]')?.value||''};
  for(const name of ['from','to']){
    const display=historyDateDisplay(name),raw=display?.value?.trim()||'',iso=values[name];
    const message=raw&&display&&!display.checkValidity()?(display.validationMessage||'تاریخ شمسی معتبر نیست.'):iso&&!validHistoryIsoDate(iso)?'تاریخ معتبر نیست.':'';
    setHistoryDateError(name,message);if(message)valid=false;
  }
  if(valid&&values.from&&values.to&&values.from>values.to){setHistoryDateError('to','تاریخ پایان نباید پیش از تاریخ شروع باشد.');valid=false}
  return valid;
}
function historyPage(rows,page){
  renderHistory(rows);renderPager('[data-history-pager]',page,loadHistory);
  setHistoryStale(false);historyStatus('');updateHistoryFilterSummary();
}
async function loadHistory(offset=0){
  if(!$('[data-history]'))return;
  const filters=historyFilters();
  if(!validateHistoryRange()){setHistoryStale(true);historyStatus('تاریخ‌های فیلتر را اصلاح کنید.','warning');return}
  const signature=JSON.stringify(filters),seq=++historyRequestSeq,q=new URLSearchParams({action:'history',limit:'30',offset:String(offset),...filters}),body=$('[data-history]');
  if(!body.querySelector('tr[data-consumption-id]')){body.replaceChildren();tableEmpty(body,11,'در حال دریافت سابقه…')}
  setHistoryStale(true);historyStatus('در حال دریافت سابقه…');updateHistoryFilterSummary();
  try{
    const j=await request(`${api}?${q}`);
    if(seq!==historyRequestSeq||JSON.stringify(historyFilters())!==signature)return;
    if(!Array.isArray(j.rows)||!j.pagination)throw new Error('پاسخ سابقه معتبر نیست.');
    historyPage(j.rows,j.pagination);
  }catch(e){
    if(seq!==historyRequestSeq)return;
    const hasRows=!!body.querySelector('tr[data-consumption-id]');
    if(!hasRows){body.replaceChildren();tableEmpty(body,11,'سابقه دریافت نشد؛ دوباره تلاش کنید.');renderPager('[data-history-pager]',{total:0,offset:0,limit:30,has_more:false},loadHistory)}
    setHistoryStale(true);
    historyStatus(hasRows?'دریافت ناموفق بود؛ نتایج قبلی برای فیلتر قبلی‌اند.':'سابقه دریافت نشد؛ دوباره تلاش کنید.','danger');
    throw e;
  }
}
function invalidateHistory(){
  ++historyRequestSeq;updateHistoryFilterSummary();const valid=validateHistoryRange();setHistoryStale(true);
  historyStatus(valid?'فیلتر تغییر کرد؛ نتایج قبلی مربوط به فیلتر پیشین‌اند. برای اعمال، «نمایش» را بزنید.':'تاریخ را اصلاح کنید؛ نتایج قبلی مربوط به فیلتر پیشین‌اند.',valid?'warning':'danger');
}
function resetHistoryFromSnapshot(){
  ++historyRequestSeq;if(!$('[data-history]'))return;
  const panel=$('[data-panel="history"]');
  if(panel&&!panel.hidden&&snap){void loadHistory().catch(e=>actionError(e,'دریافت سابقه انجام نشد'));return}
  historyMessage('برای مشاهده سوابق، تب «سوابق مصرف» را باز کنید.');updateHistoryFilterSummary();
}
function benefitTypeLabel(t){return ({none:'بدون مزیت',free:'رایگان',percent:'درصدی',fixed:'مبلغ ثابت'})[t]||'مزیت'}
function renderBenefits(){if(!snap?.benefits)return;$$('select[name="policy_id"]').forEach(s=>policyOptions(s,s.closest('[data-profile-form]')!==null));$$('select[name="personnel_id"]').forEach(s=>personnelOptions(s,false));const ruleForm=$('[data-rule-form]'),overrideForm=$('[data-override-form]');if(ruleForm)managementTargetOptions(ruleForm.elements.scope_id,ruleForm.elements.scope_type.value,ruleForm.elements.scope_id.value);if(overrideForm)managementTargetOptions(overrideForm.elements.scope_id,overrideForm.elements.scope_type.value,overrideForm.elements.scope_id.value);const pbody=$('[data-policy-list]');pbody?.replaceChildren();for(const p of snap.benefits.policies||[]){const tr=document.createElement('tr');tr.append(td(p.name,'طرح'),td(L.integer(p.priority),'ترتیب اعمال'),td(bool(p.is_default)?'بله':'خیر','پیش‌فرض'),td(L.integer(p.rule_count),'تعداد قوانین'),td(bool(p.active)?'فعال':'غیرفعال','وضعیت'));const a=document.createElement('td');a.dataset.label='عملیات';a.append(button('ویرایش',opener=>fillPolicy(p,opener)));tr.append(a);pbody.append(tr)}tableEmpty(pbody,6,'هنوز طرح مزایایی ثبت نشده است.');const rbody=$('[data-rule-list]');rbody?.replaceChildren();for(const r of snap.benefits.rules||[]){const value=r.benefit_type==='percent'?L.percent(Number(r.percent_bps)/100):r.benefit_type==='fixed'?money(r.fixed_amount):r.benefit_type==='free'?'رایگان':'بدون مزیت';const tr=document.createElement('tr');tr.append(td(r.name||'قانون مزایا','قانون'),td(r.policy_name,'طرح'),td(r.scope_label,'محدوده'),td(benefitTypeLabel(r.benefit_type),'نوع مزیت'),td(value+(r.daily_quantity_limit!=null?' · '+L.integer(r.daily_quantity_limit)+' واحد در روز':'')+(r.requires_rule_id!=null?' · پس از قانون '+L.integer(r.requires_rule_id):''),'مقدار'),td(bool(r.active)?'فعال':'غیرفعال','وضعیت'));const a=document.createElement('td');a.dataset.label='عملیات';a.append(button('ویرایش',opener=>fillRule(r,opener)));tr.append(a);rbody.append(tr)}tableEmpty(rbody,7,'هنوز قانون مزایایی ثبت نشده است.');const prb=$('[data-profile-list]');prb?.replaceChildren();for(const p of snap.benefits.profiles||[]){const tr=document.createElement('tr');tr.append(td(p.personnel_name,'پرسنل'),td(p.policy_name||'بدون مزیت','طرح مزایا'),td(`${p.valid_from?L.dateTime(p.valid_from):'—'} تا ${p.valid_until?L.dateTime(p.valid_until):'—'}`,'بازه'),td(bool(p.active)?'فعال':'غیرفعال','وضعیت'));const act=document.createElement('td');act.dataset.label='عملیات';act.append(button('ویرایش اختصاص',opener=>fillProfile(p,opener)));tr.append(act);prb.append(tr)}tableEmpty(prb,5,'هنوز طرحی به پرسنل اختصاص داده نشده است.');const ob=$('[data-override-list]');ob?.replaceChildren();for(const o of snap.benefits.overrides||[]){const value=o.benefit_type==='percent'?L.percent(Number(o.percent_bps)/100):o.benefit_type==='fixed'?money(o.fixed_amount):o.benefit_type==='free'?'رایگان':'بدون مزیت';const tr=document.createElement('tr');tr.append(td(o.personnel_name,'پرسنل'),td(o.scope_label,'محدوده'),td(`${benefitTypeLabel(o.benefit_type)} · ${value}`,'نوع'),td(`${o.valid_from?L.dateTime(o.valid_from):'—'} تا ${o.valid_until?L.dateTime(o.valid_until):'—'}`,'بازه'),td(o.reason||'—','دلیل'),td(bool(o.active)?'فعال':'غیرفعال','وضعیت'));const a=document.createElement('td');a.dataset.label='عملیات';a.append(button('ویرایش',opener=>fillOverride(o,opener)));tr.append(a);ob.append(tr)}tableEmpty(ob,7,'استثنای شخصی ثبت نشده است.')}
function activeBenefitEditor(){return $$('[data-benefit-editor]').find(form=>!form.hidden)||null}
function closeBenefitEditor(){
  const shell=$('[data-benefit-editor-shell]');if(shell)shell.hidden=true;
  $$('[data-benefit-editor]').forEach(f=>{f.hidden=true;f.dataset.dirty='0'});
  const target=benefitEditorReturnFocus;benefitEditorReturnFocus=null;
  if(target?.isConnected&&!target.disabled&&target.getClientRects().length)target.focus({preventScroll:true});
}
async function requestCloseBenefitEditor(){
  const form=activeBenefitEditor();
  if(form?.dataset.dirty==='1'){
    const confirm=window.SoknaUI?.confirm?await window.SoknaUI.confirm('بستن فرم مزایا','تغییرات ذخیره‌نشده کنار گذاشته شوند؟',true):window.confirm('تغییرات ذخیره‌نشده کنار گذاشته شوند؟');
    if(!confirm)return false;
  }
  closeBenefitEditor();return true;
}
function openBenefitEditor(name,opener=document.activeElement){
  const current=activeBenefitEditor();
  if(current?.dataset.dirty==='1'){actionError(new Error('فرم فعلی تغییرات ذخیره‌نشده دارد؛ ابتدا آن را ذخیره یا لغو کنید.'));return null}
  if(current)closeBenefitEditor();
  benefitEditorReturnFocus=opener;setBenefitView(name,true);
  const shell=$('[data-benefit-editor-shell]'),f=$(`[data-benefit-editor="${name}"]`);if(!shell||!f)return null;
  $$('[data-benefit-editor]').forEach(x=>x.hidden=true);shell.hidden=false;f.hidden=false;f.dataset.dirty='0';
  queueMicrotask(()=>{if(f.hidden)return;const first=Array.from(f.querySelectorAll('input:not([type=hidden]):not(:disabled),select:not(:disabled),textarea:not(:disabled)')).find(control=>control.getClientRects().length&&!control.closest('[hidden]'));first?.focus();});return f;
}
function fillPolicy(p,opener){const f=openBenefitEditor('policy',opener);if(!f)return;f.elements.id.value=p.id;f.elements.policy_key.value=p.policy_key;f.elements.name.value=p.name;f.elements.description.value=p.description||'';f.elements.priority.value=L.humanDigits(p.priority);f.elements.is_default.checked=bool(p.is_default);f.elements.active.checked=bool(p.active);f.scrollIntoView({block:'nearest'})}
function syncBenefitAmount(f){if(!f?.elements.benefit_type)return;const type=f.elements.benefit_type.value;for(const [name,show] of [['percent',type==='percent'],['fixed_amount',type==='fixed']]){const input=f.elements[name];if(input){input.closest('label').hidden=!show;input.disabled=!show;input.required=show}}}
function dailyRuleOptions(f,value=''){const target=f.elements.requires_rule_id;if(!target)return;target.replaceChildren(new Option('بدون پیش‌نیاز',''));for(const r of snap?.benefits?.rules||[]){if(Number(r.policy_id)===Number(f.elements.policy_id.value)&&String(r.id)!==String(f.elements.id.value))target.append(new Option(`${r.scope_label} · ${benefitTypeLabel(r.benefit_type)} · ${L.integer(r.id)}`,String(r.id)))}target.value=String(value||'')}
function fillRule(r,opener){const f=openBenefitEditor('rule',opener);if(!f)return;f.elements.id.value=r.id;f.elements.policy_id.value=r.policy_id;f.elements.scope_type.value=r.scope_type;managementTargetOptions(f.elements.scope_id,r.scope_type,r.scope_id||0);f.elements.benefit_type.value=r.benefit_type;f.elements.percent.value=r.percent_bps!==null&&r.percent_bps!==undefined?L.humanDigits(Number(r.percent_bps)/100):'';f.elements.fixed_amount.value=r.fixed_amount!==null&&r.fixed_amount!==undefined?L.humanDigits(r.fixed_amount):'';f.elements.priority.value=L.humanDigits(r.priority);f.elements.daily_quantity_limit.value=r.daily_quantity_limit??'';dailyRuleOptions(f,r.requires_rule_id);f.elements.active.checked=bool(r.active);syncBenefitAmount(f);f.scrollIntoView({block:'nearest'})}
function fillOverride(o,opener){const f=openBenefitEditor('override',opener);if(!f)return;f.elements.id.value=o.id;f.elements.personnel_id.value=o.personnel_id;f.elements.scope_type.value=o.scope_type;managementTargetOptions(f.elements.scope_id,o.scope_type,o.scope_id||0);f.elements.benefit_type.value=o.benefit_type;f.elements.percent.value=o.percent_bps!==null&&o.percent_bps!==undefined?L.humanDigits(Number(o.percent_bps)/100):'';f.elements.fixed_amount.value=o.fixed_amount!==null&&o.fixed_amount!==undefined?L.humanDigits(o.fixed_amount):'';f.elements.valid_from.value=sqlToLocal(o.valid_from);f.elements.valid_until.value=sqlToLocal(o.valid_until);f.elements.reason.value=o.reason||'';f.elements.active.checked=bool(o.active);syncBenefitAmount(f);f.scrollIntoView({block:'nearest'})}
function fillProfile(p,opener){const f=openBenefitEditor('profile',opener);if(!f)return;f.reset();f.elements.personnel_id.value=String(p.personnel_id);f.elements.policy_id.value=String(p.policy_id||0);f.elements.valid_from.value=String(p.valid_from||'').slice(0,10);f.elements.valid_until.value=String(p.valid_until||'').slice(0,10);f.elements.notes.value=p.notes||'';f.elements.active.checked=bool(p.active);f.dataset.profileOwner=String(p.personnel_id);f.elements.personnel_id.disabled=true;$('[data-profile-title]').textContent='ویرایش اختصاص '+(p.personnel_name||'پرسنل');$('[data-profile-hint]').textContent='برای غیرفعال کردن همین اختصاص، گزینه فعال را بردار و ذخیره کن. تغییر پرسنل از مسیر اختصاص جدید انجام می‌شود.';window.SoknaJalali?.sync?.(f);f.scrollIntoView({block:'nearest'})}
function formReset(name){const f=$(`[data-${name}-form]`);if(!f)return;f.reset();f.dataset.dirty='0';if(name==='profile'){delete f.dataset.profileOwner;f.elements.personnel_id.disabled=false;$('[data-profile-title]').textContent='اختصاص طرح به پرسنل';$('[data-profile-hint]').textContent='برای هر پرسنل یک اختصاص ثبت می‌شود. برای تغییر اختصاص موجود، از ردیف همان پرسنل وارد شوید.'}if(f.elements.id)f.elements.id.value='';if(f.elements.priority)f.elements.priority.value=L.humanDigits(100);if(f.elements.active)f.elements.active.checked=true;if(name==='rule'||name==='override'){managementTargetOptions(f.elements.scope_id,'all');syncBenefitAmount(f);if(name==='rule')dailyRuleOptions(f)}}
function newBenefit(name,opener){formReset(name);openBenefitEditor(name,opener)}
async function afterBenefitSave(message){toast(message);try{await loadSnapshot(false)}catch(e){setStatus('ذخیره انجام شد؛ بازخوانی اطلاعات ناموفق بود. پیش از تغییر مجدد بازخوانی کن.',true)}}
for(const f of [$('[data-rule-form]'),$('[data-override-form]')])f?.elements.benefit_type.addEventListener('change',()=>syncBenefitAmount(f));
async function submitPolicy(e){e.preventDefault();const f=e.currentTarget;const id=Number(f.elements.id.value||0);const key=f.elements.policy_key.value||`benefit-${Date.now()}`;await post({action:'policy_save',id,policy_key:key,name:f.elements.name.value,description:f.elements.description.value,priority:L.numericValue(f.elements.priority.value||100),is_default:f.elements.is_default.checked,active:f.elements.active.checked});formReset('policy');closeBenefitEditor();await afterBenefitSave('طرح مزایا ذخیره شد.')}
function benefitDefinition(f){const type=f.elements.benefit_type.value,out={scope_type:f.elements.scope_type.value,scope_id:Number(f.elements.scope_id.value||0),benefit_type:type,priority:L.numericValue(f.elements.priority?.value||100),active:f.elements.active.checked};if(type==='percent')out.percent_bps=Math.round(L.numericValue(f.elements.percent.value||0)*100);if(type==='fixed')out.fixed_amount=L.numericValue(f.elements.fixed_amount.value||0);return out}
async function submitRule(e){e.preventDefault();const f=e.currentTarget;await post({action:'rule_save',id:Number(f.elements.id.value||0),policy_id:Number(f.elements.policy_id.value||0),...benefitDefinition(f),daily_quantity_limit:f.elements.daily_quantity_limit.value===''?null:Number(f.elements.daily_quantity_limit.value),requires_rule_id:f.elements.requires_rule_id.value===''?null:Number(f.elements.requires_rule_id.value)});formReset('rule');closeBenefitEditor();await afterBenefitSave('قانون مزایا ذخیره شد.')}
async function submitProfile(e){e.preventDefault();const f=e.currentTarget;if(f.dataset.profileOwner&&f.elements.personnel_id.value!==f.dataset.profileOwner)throw new Error('پرسنل این اختصاص دیگر در فهرست معتبر نیست؛ دوباره بازخوانی کن.');await post({action:'profile_save',personnel_id:Number(f.dataset.profileOwner||f.elements.personnel_id.value||0),policy_id:Number(f.elements.policy_id.value||0),valid_from:f.elements.valid_from.value||null,valid_until:f.elements.valid_until.value||null,notes:f.elements.notes.value,active:f.elements.active.checked});closeBenefitEditor();await afterBenefitSave('طرح مزایا برای پرسنل ذخیره شد.')}
async function submitOverride(e){e.preventDefault();const f=e.currentTarget;await post({action:'override_save',id:Number(f.elements.id.value||0),personnel_id:Number(f.elements.personnel_id.value||0),valid_from:dtLocalToSql(f.elements.valid_from.value),valid_until:dtLocalToSql(f.elements.valid_until.value),reason:f.elements.reason.value,...benefitDefinition(f)});formReset('override');closeBenefitEditor();await afterBenefitSave('استثنای شخصی ذخیره شد.')}
function renderPager(selector,page,load){const box=$(selector);if(!box)return;box.replaceChildren();if(!page)return;const first=page.total?Math.min(page.offset+1,page.total):0,last=Math.min(page.offset+page.limit,page.total),count=el('span','sc-badge',`${L.integer(first)} تا ${L.integer(last)} از ${L.integer(page.total)} سند`);count.setAttribute('aria-live','polite');box.append(count);if(page.offset>0)box.append(button('صفحه قبل',()=>load(Math.max(0,page.offset-page.limit)).catch(e=>actionError(e))));if(page.has_more)box.append(button('صفحه بعد',()=>load(page.offset+page.limit).catch(e=>actionError(e))));}
function setAccountEmpty(title,description=''){
  const box=$('[data-account-empty]'),heading=box?.querySelector('[data-account-empty-title]'),help=box?.querySelector('[data-account-empty-description]');
  if(heading)heading.textContent=title;
  if(help){help.textContent=description;help.hidden=!description}
}
function syncAccountLoadButton(){
  const button=$('[data-account-load]'),id=Number($('[data-account-personnel]')?.value||0);
  if(button)button.disabled=id<1||button.dataset.loading==='1';
}
async function loadAccount(offset=0){
  const id=Number($('[data-account-personnel]')?.value||0),button=$('[data-account-load]');
  if(id<1){setAccountEmpty('یک نفر را انتخاب کنید','بعد از انتخاب، مانده، گردش حساب و عملیات مالی همان پرسنل نمایش داده می‌شود.');syncAccountLoadButton();return}
  const seq=++accountRequestSeq;
  if(button){button.dataset.loading='1';button.disabled=true}
  account=null;resetAccountConsumption('در حال دریافت حساب…');$('[data-account-detail]').hidden=true;$('[data-account-empty]').hidden=false;$('[data-account-balance]').textContent='—';
  setAccountEmpty('در حال دریافت حساب…','اطلاعات حساب پرسنل در حال دریافت است.');
  try{
    const j=await request(`${api}?action=account&personnel_id=${id}&limit=150&offset=${Math.max(0,Number(offset)||0)}`);
    if(seq!==accountRequestSeq||Number($('[data-account-personnel]')?.value||0)!==id)return;
    if(Number(j.account?.personnel_id)!==id||!Array.isArray(j.account?.history))throw new Error('پاسخ حساب متعلق به پرسنل انتخاب‌شده نیست یا ناقص است.');
    account=j.account;renderAccount();
  }catch(e){
    if(seq===accountRequestSeq){setAccountEmpty('حساب دریافت نشد','برای تلاش دوباره، «بازخوانی حساب» را بزنید.');throw e}
  }finally{
    if(seq===accountRequestSeq){if(button)button.dataset.loading='0';syncAccountLoadButton()}
  }
  if(seq===accountRequestSeq&&$('[data-account-consumption-panel]'))await loadAccountConsumption(0);
}
function resetAccountView(){
  accountRequestSeq++;account=null;resetAccountConsumption();
  const empty=$('[data-account-empty]'),detail=$('[data-account-detail]');
  if(empty){empty.hidden=false;setAccountEmpty('یک نفر را انتخاب کنید','بعد از انتخاب، مانده، گردش حساب و عملیات مالی همان پرسنل نمایش داده می‌شود.')}
  if(detail)detail.hidden=true;
  $('[data-account-balance]')&&($('[data-account-balance]').textContent='—');
  $('[data-account-person-name]')&&($('[data-account-person-name]').textContent='—');
  const button=$('[data-account-load]');if(button)button.dataset.loading='0';syncAccountLoadButton();
}
function entryLabel(t){return ({charge:'بدهی مصرف',payment:'پرداخت',waiver:'بخشودگی',charge_reversal:'برگشت بدهی',payment_reversal:'برگشت پرداخت',waiver_reversal:'برگشت بخشودگی',adjustment:'اصلاح مالی مصرف'})[t]||t}
function renderAccount(){if(!account)return;const sel=$('[data-account-personnel]'),empty=$('[data-account-empty]'),detail=$('[data-account-detail]');if(empty)empty.hidden=true;if(detail)detail.hidden=false;$('[data-account-person-name]').textContent=sel?.selectedOptions?.[0]?.textContent?.replace(' · بدون ورود','')||'پرسنل';$('[data-account-balance]').textContent=money(account.balance);const b=$('[data-account-history]');b.replaceChildren();for(const r of account.history||[]){const tr=document.createElement('tr');tr.append(td(entryLabel(r.entry_type),'نوع'),td(money(r.amount_delta),'تغییر'),td(money(r.balance_after),'مانده'),td([r.reference,r.reason].filter(Boolean).join(' · ')||'—','مرجع/دلیل'),td(r.actor_display_name,'ثبت‌کننده'),td(L.dateTime(r.occurred_at||r.created_at),'زمان'));const a=document.createElement('td');a.dataset.label='عملیات';if(bool(r.reversed))a.append(badge('برگشت‌خورده'));else if(['charge','payment','waiver'].includes(r.entry_type))a.append(button('برگشت',async()=>{const reason=await SoknaUI.prompt('برگشت سند',{label:'دلیل برگشت',placeholder:'دلیل را کوتاه و روشن بنویس'});if(!reason||Number(account?.personnel_id)!==Number(r.personnel_id)||Number(sel.value)!==Number(r.personnel_id))return;try{await post({action:'account_reverse',entry_id:Number(r.id),reason,request_id:`web-rev-${crypto.randomUUID()}`});await loadAccount();toast('سند برگشتی ثبت شد.')}catch(e){actionError(e)}},'danger'));tr.append(a);b.append(tr)}if(!(account.history||[]).length){const tr=document.createElement('tr'),x=td('گردش حسابی وجود ندارد.');x.colSpan=7;tr.append(x);b.append(tr)}renderPager('[data-account-pager]',account.page,loadAccount)}
// Reuse the same authorized reporting endpoint and its business-day facts.
// This is read-only and never creates a zero-value ledger entry.
let accountConsumptionSeq=0,accountConsumptionReport=null;
function resetAccountConsumption(message='بازه تغییر کرده است؛ گزارش مصرف را دریافت کنید.'){
  ++accountConsumptionSeq;accountConsumptionReport=null;
  $('[data-account-consumption-rows]')?.replaceChildren();$('[data-account-consumption-pager]')?.replaceChildren();
  const st=$('[data-account-consumption-status]'),ex=$('[data-account-consumption-export]');if(st)st.textContent=message;if(ex)ex.disabled=true;
}
async function loadAccountConsumption(offset=0){
  const form=$('[data-account-consumption-filter]');if(!form)return;
  const id=Number($('[data-account-personnel]')?.value||0),from=form.elements.from.value,to=form.elements.to.value;
  resetAccountConsumption('در حال دریافت مصرف…');const seq=accountConsumptionSeq;
  const st=$('[data-account-consumption-status]'),body=$('[data-account-consumption-rows]'),ex=$('[data-account-consumption-export]');
  const current=()=>seq===accountConsumptionSeq&&id===Number(account?.personnel_id)&&id===Number($('[data-account-personnel]')?.value||0)&&from===form.elements.from.value&&to===form.elements.to.value;
  if(!id||id!==Number(account?.personnel_id)||!from||!to||from>to){st.textContent='حساب یا بازه معتبر نیست.';return;}
  try{
    const query=new URLSearchParams({action:'report',personnel_id:String(id),from,to,limit:'100',offset:String(Math.max(0,Number(offset)||0))});
    const j=await request(`${api}?${query}`);if(!current())return;
    if(Number(j.range?.personnel_id)!==id||j.range?.from!==from||j.range?.to!==to||!Array.isArray(j.rows)||!j.summary||!j.page)throw new Error('پاسخ مصرف با حساب و بازه انتخاب‌شده مطابقت ندارد.');
    const sum=j.summary;st.textContent=`${L.integer(sum.document_count)} سند ثبت‌شده · ارزش منو ${money(sum.menu_value_amount)} · مزیت ${money(sum.benefit_amount)} · تخفیف ${money(sum.discount_amount)} · پرداختنی اصلاح‌شده ${money(sum.corrected_payable_amount??sum.payable_amount)} · اولیه ${money(sum.payable_amount)} (نه مانده جاری)`;
    for(const r of j.rows){const tr=document.createElement('tr');tr.append(td(r.public_code,'سند'),td(L.date(r.business_date),'روز کاری'),td(r.items_summary||'—','اقلام'),td(r.recorder_name,'ثبت‌کننده'),td(money(r.menu_value_amount),'ارزش منو'),td(money(r.benefit_amount),'مزیت'),td(money(r.discount_amount),'تخفیف'),td(Number(r.corrected_payable_amount??r.payable_amount)===0&&Number(r.payable_amount)===0?'بدون بدهی از این مصرف':payableView(r),'پرداختنی سند'));body.append(tr)}
    tableEmpty(body,8,'مصرف ثبت‌شده‌ای در این بازه وجود ندارد.');renderPager('[data-account-consumption-pager]',j.page,loadAccountConsumption);
    // Export exactly this visible page, never imply all pages are included.
    accountConsumptionReport=j;ex.disabled=false;
  }catch(e){if(current()){st.textContent=e.message||'دریافت مصرف انجام نشد.';accountConsumptionReport=null;ex.disabled=true;}}
}
const accountConsumptionForm=$('[data-account-consumption-filter]');
if(accountConsumptionForm){
  accountConsumptionForm.addEventListener('submit',e=>{e.preventDefault();loadAccountConsumption(0)});
  for(const event of ['input','change'])accountConsumptionForm.addEventListener(event,()=>resetAccountConsumption());
  $('[data-account-consumption-export]').addEventListener('click',()=>{
    const j=accountConsumptionReport;if(!j||Number(j.range.personnel_id)!==Number(account?.personnel_id))return;
    const csvCell=v=>{let s=String(v??'');if(/^[=+@\-\t\r]/.test(s)&&typeof v!=='number')s="'"+s;return '"'+s.replace(/"/g,'""')+'"'};
    const rows=[['پرسنل',j.range.personnel_id,'از',j.range.from,'تا',j.range.to,'صفحه',j.page.offset+1,'تعداد کل',j.page.total],['سند','روز کاری','اقلام','ثبت‌کننده','ارزش منو','مزیت','تخفیف','پرداختنی اولیه','پرداختنی اصلاح‌شده','وضعیت اصلاح'],...j.rows.map(r=>[r.public_code,r.business_date,r.items_summary,r.recorder_name,Number(r.menu_value_amount),Number(r.benefit_amount),Number(r.discount_amount),Number(r.payable_amount),Number(r.corrected_payable_amount??r.payable_amount),r.disposition==='wasted'?'ضایعات':r.correction_id?'اصلاح‌شده':''])];
    const url=URL.createObjectURL(new Blob(['\ufeff'+rows.map(r=>r.map(csvCell).join(',')).join('\r\n')],{type:'text/csv;charset=utf-8'}));const a=document.createElement('a');a.href=url;a.download=`staff-consumption-${j.range.personnel_id}-${j.range.from}-${j.range.to}-page-${j.page.offset}.csv`;a.click();setTimeout(()=>URL.revokeObjectURL(url),1000);
  });
}
const accountFormGuards=new WeakMap();let lastAccountSelection="";
function accountForms(){return [$('[data-payment-form]'),$('[data-waiver-form]')].filter(Boolean)}
function accountDraftPending(){return accountForms().some(f=>accountFormGuards.get(f)?.unresolved()||f.getAttribute('aria-busy')==='true')}
function resetAccountForms(){for(const f of accountForms()){f.reset();f.closest('details')?.removeAttribute('open')}}
async function submitAccountForm(e,type){e.preventDefault();const id=Number($('[data-account-personnel]')?.value||0);if(id<1||Number(account?.personnel_id)!==id)throw new Error('ابتدا حساب معتبر پرسنل را دریافت کنید.');const f=e.currentTarget,p={action:type==='payment'?'account_payment':'account_waiver',personnel_id:id,amount:L.numericValue(f.elements.amount.value||0),reference:f.elements.reference?.value||'',reason:f.elements.reason?.value||''};if(type==='payment')p.payment_method=f.elements.payment_method.value;let guard=accountFormGuards.get(f);if(!guard){guard=retryGuard('request_id');accountFormGuards.set(f,guard)}const requestPayload=guard.prepare(p);
 // A server acknowledgement belongs to the original form/person, not to a new draft
 // which the operator may have opened while the response was in flight.
 const sameDraft=()=>Number($('[data-account-personnel]')?.value||0)===id
   &&L.numericValue(f.elements.amount.value||0)===p.amount
   &&String(f.elements.reference?.value||'')===String(p.reference)
   &&String(f.elements.reason?.value||'')===String(p.reason)
   &&(type!=='payment'||String(f.elements.payment_method.value)===String(p.payment_method));
 try{await post(requestPayload)}catch(err){guard.failure(err);if(guard.unresolved())throw new Error('نتیجه ثبت حساب نامشخص است. بدون تغییر مبلغ و فرد، همان درخواست را دوباره ثبت کنید؛ یا سابقه حساب را بررسی کنید.');throw err}
 guard.success();const unchanged=sameDraft();
 if(unchanged){f.reset();f.closest('details')?.removeAttribute('open')}
 toast(type==='payment'?'پرداخت ثبت شد.':'بخشودگی ثبت شد.');
 if(Number($('[data-account-personnel]')?.value||0)===id){try{await loadAccount()}catch(e){toast('ثبت انجام شد، ولی تازه‌سازی مانده حساب ناموفق بود.','warning')}}}
function renderReport(j){const s=j.summary||{};$('[data-report-metric="menu"]').textContent=money(s.menu_value_amount);$('[data-report-metric="benefit"]').textContent=money(s.benefit_amount);$('[data-report-metric="payable"]').textContent=payableView(s);$('[data-report-metric="waiver"]').textContent=money(s.waiver_amount);$('[data-report-metric="cost"]').textContent=money(s.known_cost_amount);const cb=$('[data-report-consumers]');cb.replaceChildren();for(const r of j.by_consumer||[]){const tr=document.createElement('tr');tr.append(td(r.consumer_name,'پرسنل'),td(L.integer(r.document_count),'سند'),td(money(r.menu_value_amount),'ارزش'),td(money(r.benefit_amount),'مزیت'),td(payableView(r),'قابل پرداخت'),td(money(r.known_cost_amount),'هزینه'));cb.append(tr)}const rb=$('[data-report-recorders]');rb.replaceChildren();for(const r of j.by_recorder||[]){const tr=document.createElement('tr');tr.append(td(r.recorder_name,'ثبت‌کننده'),td(L.integer(r.document_count),'سند'),td(money(r.menu_value_amount),'ارزش'),td(money(r.benefit_amount),'مزیت'),td(payableView(r),'قابل پرداخت'));rb.append(tr)}const rows=$('[data-report-rows]');rows.replaceChildren();for(const r of j.rows||[]){const tr=document.createElement('tr');tr.append(td(r.public_code,'سند'),td(r.consumer_name,'مصرف‌کننده'),td(r.recorder_name,'ثبت‌کننده'),td(r.items_summary||'—','اقلام'),td(money(r.menu_value_amount),'ارزش'),td(money(r.benefit_amount),'مزیت'),td(payableView(r),'قابل پرداخت'),td(money(r.known_cost_amount),'هزینه'),td(L.date(r.business_date),'تاریخ'));rows.append(tr)}tableEmpty(cb,6,'مصرف‌کننده‌ای در این بازه ثبت نشده است.');tableEmpty(rb,5,'ثبت‌کننده‌ای در این بازه وجود ندارد.');tableEmpty(rows,9,'سندی در این بازه وجود ندارد.');renderPager('[data-report-pager]',j.page,loadReport)}
let reportRequestSeq=0;
function clearReport(message='برای بازه انتخابی گزارش بگیر.'){++reportRequestSeq;$('[data-report-pager]')?.replaceChildren();$$('[data-report-metric]').forEach(x=>x.textContent='—');for(const [selector,cols] of [['[data-report-consumers]',6],['[data-report-recorders]',5],['[data-report-rows]',9]]){const b=$(selector);if(b){b.replaceChildren();tableEmpty(b,cols,message)}}}
clearReport();
for(const selector of ['[data-report-from]','[data-report-to]','[data-report-personnel]'])$(selector)?.addEventListener('change',()=>clearReport());
async function loadReport(offset=0){const from=$('[data-report-from]').value,to=$('[data-report-to]').value,id=Number($('[data-report-personnel]').value||0);if(!from||!to||from>to){clearReport();throw new Error('بازه تاریخ معتبر نیست.')}const seq=++reportRequestSeq;let j;try{j=await request(`${api}?action=report&limit=250&offset=${Math.max(0,Number(offset)||0)}&from=${encodeURIComponent(from)}&to=${encodeURIComponent(to)}&personnel_id=${id}`)}catch(e){if(seq!==reportRequestSeq)return;clearReport('دریافت گزارش انجام نشد؛ دوباره تلاش کنید.');throw e}if(seq!==reportRequestSeq||String($('[data-report-from]').value)!==from||String($('[data-report-to]').value)!==to||Number($('[data-report-personnel]').value||0)!==id)return;renderReport(j);setStatus('')}
function applyModuleState(){const enabled=snap?.module_enabled!==false,notice=$('[data-module-notice]');if(notice)notice.hidden=enabled;$$('[data-consume-panel]').forEach(panel=>{panel.setAttribute('aria-disabled',enabled?'false':'true');$$('input,select,textarea,button',panel).forEach(c=>c.disabled=!enabled)});for(const form of ['[data-policy-form]','[data-rule-form]','[data-profile-form]','[data-override-form]']){const f=$(form);if(f)$$('input,select,textarea,button',f).forEach(c=>c.disabled=!enabled)}$$('[data-benefit-new]').forEach(b=>b.disabled=!enabled);if(!enabled)closeBenefitEditor();else for(const f of [$('[data-rule-form]'),$('[data-override-form]')])syncBenefitAmount(f)}
// Retain the native select as the account identity and no-JS fallback. The shared
// combobox supplies search, and must reflect any account-draft guard rejection.
function refreshAccountPicker(select){const box=$('[data-account-picker]');if(!select||!box||!window.SoknaInteractions?.setupComboboxes)return;const input=box.querySelector('[data-combobox-input]'),value=box.querySelector('[data-combobox-value]'),list=box.querySelector('[data-combobox-list]');const sync=(preserveQuery=false)=>{value.value=select.value;const label=select.value?select.selectedOptions[0]?.textContent||'':'';if(!preserveQuery||select.value){input.value=label;if(label)input.dataset.selectedLabel=label;else delete input.dataset.selectedLabel}};list.replaceChildren();for(const item of select.options){if(!item.value)continue;const option=el('button','sc-combobox__option',item.textContent);option.type='button';option.dataset.comboboxOption='';option.dataset.value=item.value;option.dataset.label=item.textContent;option.dataset.searchText=item.textContent;option.setAttribute('role','option');list.append(option)}if(!box.dataset.accountPickerBound){box.dataset.accountPickerBound='1';value.addEventListener('change',()=>{const requested=value.value;select.value=requested;select.dispatchEvent(new Event('change',{bubbles:true}));sync(!select.value&&!requested)});select.addEventListener('change',()=>{if(value.value!==select.value)sync()})}sync(!select.value&&!list.hidden);window.SoknaInteractions.setupComboboxes(root);box.hidden=false;select.hidden=true;}
function renderSnapshot(){personnelOptions($('[data-history-personnel]'),true,access('staff_consumption_reports'));const accountSelect=$('[data-account-personnel]');const oldAccount=accountSelect?.value||'';personnelOptions(accountSelect,false,false);refreshAccountPicker(accountSelect);if(accountSelect&&oldAccount!==accountSelect.value){resetAccountView();if(!accountDraftPending())resetAccountForms();}lastAccountSelection=accountSelect?.value||'';personnelOptions($('[data-report-personnel]'),true,access('staff_consumption_reports'));consumePanels.forEach(x=>x.render());resetHistoryFromSnapshot();renderBenefits();if($('[data-report-from]')&&!$('[data-report-from]').value){$('[data-report-from]').value=snap.report_defaults.from;$('[data-report-to]').value=snap.report_defaults.to}applyModuleState();$$('[data-consume-panel]').forEach(syncRuntimeBenefit)}
async function loadSnapshot(showBusy=true){const seq=++snapshotRequestSeq;if(showBusy){root.setAttribute('aria-busy','true');setStatus('')}try{const j=await request(`${api}?action=snapshot`);if(seq!==snapshotRequestSeq)return false;snap=j;benefitSnapshotFresh=true;const restore=window.SoknaUI?.captureScroll?.(root);renderSnapshot();restore?.();return true}catch(e){if(seq!==snapshotRequestSeq)return false;benefitSnapshotFresh=false;throw e}finally{if(seq===snapshotRequestSeq)root.removeAttribute('aria-busy')}}
async function refreshWorkspace(){resetAccountView();try{if(await loadSnapshot(true)&&Number($('[data-account-personnel]')?.value||0)>0)await loadAccount()}catch(e){setStatus(e.message,true)}}
$('[data-refresh]').addEventListener('click',refreshWorkspace);
root.querySelector('[data-tab="history"]')?.addEventListener('click',()=>{if(snap)loadHistory().catch(e=>actionError(e,'دریافت سابقه انجام نشد'))});
$('[data-history-filters]')?.addEventListener('submit',e=>{e.preventDefault();loadHistory().catch(e=>actionError(e,'دریافت سابقه انجام نشد'))});
$('[data-history-filters]')?.addEventListener('input',invalidateHistory);
$('[data-history-filters]')?.addEventListener('change',invalidateHistory);
syncHistoryDateA11y();updateHistoryFilterSummary();
const historyDisclosure=$('[data-history-filter-disclosure]');
if(historyDisclosure){historyDisclosure.open=window.innerWidth>760;window.addEventListener('resize',()=>{if(window.innerWidth>760)historyDisclosure.open=true},{passive:true})}
$('[data-account-load]')?.addEventListener('click',()=>loadAccount().catch(e=>actionError(e,'دریافت حساب انجام نشد')));
$('[data-report-load]')?.addEventListener('click',()=>loadReport().catch(e=>actionError(e,'دریافت گزارش انجام نشد')));
$('[data-policy-form]')?.addEventListener('submit',e=>SoknaUI.busy(e.currentTarget,()=>submitPolicy(e)).catch(x=>actionError(x)));$('[data-rule-form]')?.addEventListener('submit',e=>SoknaUI.busy(e.currentTarget,()=>submitRule(e)).catch(x=>actionError(x)));$('[data-profile-form]')?.addEventListener('submit',e=>SoknaUI.busy(e.currentTarget,()=>submitProfile(e)).catch(x=>actionError(x)));$('[data-override-form]')?.addEventListener('submit',e=>SoknaUI.busy(e.currentTarget,()=>submitOverride(e)).catch(x=>actionError(x)));$('[data-payment-form]')?.addEventListener('submit',e=>SoknaUI.busy(e.currentTarget,()=>submitAccountForm(e,'payment')).catch(x=>actionError(x)));$('[data-waiver-form]')?.addEventListener('submit',e=>SoknaUI.busy(e.currentTarget,()=>submitAccountForm(e,'waiver')).catch(x=>actionError(x)));
function setBenefitView(name,preserveEditor=false){$$('[data-benefit-tab]').forEach(b=>{const on=b.dataset.benefitTab===name;b.classList.toggle('is-active',on);b.setAttribute('aria-selected',on?'true':'false')});$$('[data-benefit-view]').forEach(v=>{v.hidden=v.dataset.benefitView!==name});if(!preserveEditor)closeBenefitEditor()}
async function switchBenefitView(name,buttonEl){if(!(await requestCloseBenefitEditor()))return;setBenefitView(name,true);buttonEl?.focus()}
$$('[data-benefit-editor]').forEach(f=>{f.dataset.dirty='0';f.addEventListener('input',()=>{f.dataset.dirty='1'});f.addEventListener('change',()=>{f.dataset.dirty='1'})});
$$('[data-benefit-tab]').forEach(b=>b.addEventListener('click',()=>void switchBenefitView(b.dataset.benefitTab,b)));
$$('[data-benefit-new]').forEach(b=>b.addEventListener('click',()=>newBenefit(b.dataset.benefitNew,b)));
$$('[data-benefit-editor-cancel]').forEach(b=>b.addEventListener('click',()=>void requestCloseBenefitEditor()));
document.addEventListener('keydown',event=>{
  if(event.key!=='Escape'||event.defaultPrevented)return;
  const form=activeBenefitEditor();if(!form)return;
  if(event.target?.closest?.('dialog[open]')||document.querySelector('dialog[open]'))return;
  event.preventDefault();void requestCloseBenefitEditor();
},true);$('[data-account-personnel]')?.addEventListener('change',()=>{
  const select=$('[data-account-personnel]');if(accountDraftPending()){select.value=lastAccountSelection;syncAccountLoadButton();actionError(new Error('ابتدا نتیجه ثبت قبلی را مشخص کنید.'));return}
  lastAccountSelection=select.value;resetAccountForms();resetAccountView();syncAccountLoadButton();
  if(Number(select.value||0)>0)loadAccount().catch(e=>actionError(e,'دریافت حساب انجام نشد'));
});$('[data-rule-form]')?.elements.policy_id.addEventListener('change',e=>dailyRuleOptions(e.target.form));$('[data-rule-form]')?.elements.scope_type.addEventListener('change',e=>managementTargetOptions($('[data-rule-form]').elements.scope_id,e.target.value));$('[data-override-form]')?.elements.scope_type.addEventListener('change',e=>managementTargetOptions($('[data-override-form]').elements.scope_id,e.target.value));


function activateStaffArea(view){const group=({self:'daily',proxy:'daily',history:'daily',benefits:'management'})[view]||view,parent=root.querySelector(`.sc-local-nav [data-tab="${group}"]`);parent?.click();if(['self','proxy','history'].includes(view)){const child=root.querySelector(`[data-panel="daily"] [data-tab="${view}"]`);child?.click()}}
const staffParams=new URLSearchParams(location.search),staffTab=staffParams.get('tab');if(staffTab)requestAnimationFrame(()=>activateStaffArea(staffTab));

loadSnapshot(true).catch(e=>setStatus(e.message,true));
})();
