(()=>{'use strict';
const root=document.querySelector('[data-subscriber-workspace]');if(!root)return;
const api=root.dataset.api,csrf=root.dataset.csrf,isAdmin=root.dataset.admin==='1',canPayment=root.dataset.canPayment!=='0';
const L=window.SoknaLocale||{integer:v=>new Intl.NumberFormat('fa-IR').format(Number(v||0)),money:v=>new Intl.NumberFormat('fa-IR').format(Number(v||0))+' تومان',phone:v=>String(v??'').replace(/\d/g,d=>'۰۱۲۳۴۵۶۷۸۹'[Number(d)]),humanDigits:v=>String(v??'').replace(/\d/g,d=>'۰۱۲۳۴۵۶۷۸۹'[Number(d)]),dateTime:v=>String(v??''),canonical:v=>String(v??''),numericValue:v=>Number(v||0)};
const $=(s,c=root)=>c.querySelector(s),money=n=>L.money(n),el=(t,c,txt)=>{const x=document.createElement(t);if(c)x.className=c;if(txt!==undefined)x.textContent=txt;return x};
const toast=(m,tone='success',title='')=>window.SoknaUI?.toast?.(m,{tone,title});
const status=(m,b=false)=>{const x=$('[data-status]');x.textContent=m||'';x.hidden=!m;x.className='sc-alert'+(b?' sc-alert--danger':'')};
const actionError=(err,title='عملیات انجام نشد')=>{status('');toast(err?.message||'عملیات انجام نشد.','danger',title)};
window.SoknaPublicRealtime?.mountDeferred?.(root);
const requestId=prefix=>prefix+(globalThis.crypto?.randomUUID?.()||`${Date.now()}-${Math.random().toString(16).slice(2)}`);
async function req(url,opt={}){let r;try{r=await fetch(url,{cache:'no-store',...opt})}catch(e){if(e?.name==='AbortError')throw e;throw new Error('ارتباط با سامانه برقرار نشد. دوباره تلاش کنید.')}let j={};try{j=await r.json()}catch{throw new Error('پاسخ سامانه قابل خواندن نیست.')}if(!r.ok||j.success===false)throw new Error(j.message||'عملیات انجام نشد.');if(j.staff_meta)window.SoknaStaffRuntime?.emitMeta?.('subscribers',j.staff_meta);return j}
async function post(p){
 if(!canPayment||p.action!=='payment')throw new Error('ثبت پرداخت برای این حساب فعال نیست.');
 const subscriber=current?.subscriber;
 if(!subscriber||Number(subscriber.id)!==Number(p.subscriber_id))throw new Error('حساب مشتری را دوباره باز کنید.');
 const payload={subscriber_id:Number(p.subscriber_id),amount:Number(p.amount),expected_balance:Number(subscriber.balance),reference:String(p.reference||''),reason:'پرداخت از فضای کاری پابلیک'};
 const result=await window.SoknaPublicRealtime.deferred('subscriber.payment',payload);return {success:true,result};
}
let current=null,currentId=0,rowsById=new Map(),searchSeq=0,searchController=null,detailSeq=0,directoryOffset=0,directoryPage=null,ledgerOffset=0;
const normalizedQuery=value=>L.canonical(String(value??'')).replace(/ي/g,'ی').replace(/ك/g,'ک').trim();
const normalizeMobile=value=>{let d=L.canonical(String(value??'')).replace(/\D+/g,'');if(d.startsWith('0098'))d='0'+d.slice(4);else if(d.startsWith('98'))d='0'+d.slice(2);else if(d.length===10&&d.startsWith('9'))d='0'+d;return d};const validMobile=value=>/^09\d{9}$/.test(normalizeMobile(value));
const formFeedback=(message='')=>{const x=$('[data-form-feedback]');if(!x)return;x.textContent=message;x.hidden=!message};
async function search(selectRequested=false,keepOffset=false){
  if(!keepOffset)directoryOffset=0;
  const list=$('[data-subscriber-list]'),count=$('[data-result-count]'),seq=++searchSeq;
  searchController?.abort?.();searchController=new AbortController();
  list?.setAttribute('aria-busy','true');if(count)count.textContent='در حال جست‌وجو…';status('');
  try{
    const q=normalizedQuery($('[data-search]').value),st=$('[data-status-filter]').value,debt=$('[data-debt-only]').checked?'1':'0';
    const j=await req(`${api}?action=search&q=${encodeURIComponent(q)}&status=${encodeURIComponent(st)}&debt=${debt}&offset=${directoryOffset}`,{signal:searchController.signal});
    if(seq!==searchSeq)return;
    if(!Array.isArray(j.rows))throw new Error('پاسخ فهرست مشتریان معتبر نیست.');directoryPage=j.pagination||null;directoryOffset=Number(directoryPage?.offset||0);renderList(j.rows);renderDirectoryPager();
    if(selectRequested){const requested=Number(new URLSearchParams(location.search).get('subscriber')||0);if(requested>0)await detail(requested)}
  }catch(e){if(e?.name!=='AbortError'&&seq===searchSeq){renderList([]);directoryPage=null;renderDirectoryPager();list?.replaceChildren(el('div','sc-empty','فهرست مشتریان در دسترس نیست.'));status(e.message,true);if(count)count.textContent='خطا در جست‌وجو'}}
  finally{if(seq===searchSeq)list?.removeAttribute('aria-busy')}
}
function renderDirectoryPager(){const box=$('[data-directory-pager]');if(!box)return;box.replaceChildren();const p=directoryPage;if(!p)return;const scope=p.scope==='projected_only'?' مشتری در نسخه همگام‌شده':' مشتری';const count=$('[data-result-count]');if(count)count.textContent=`${L.integer(p.total)}${scope} · ${L.integer(rowsById.size)} نمایش`;if(p.offset>0)box.append(button('صفحه قبل',()=>{directoryOffset=Math.max(0,p.offset-p.limit);return search(false,true)}));if(p.has_more)box.append(button('صفحه بعد',()=>{directoryOffset=p.offset+p.limit;return search(false,true)}));}
function paymentContext(s){return {id:Number(s?.id||0),balance:Number(s?.balance||0),generation:detailSeq}}
function paymentContextCurrent(c){return !!c&&c.id>0&&c.generation===detailSeq&&Number(current?.subscriber?.id||0)===c.id&&Number(current?.subscriber?.balance)===c.balance;}
function invalidatePaymentEditor(){paymentSubject=null;if(paymentDialog?.open)paymentDialog.close();}
function showDetailPending(message){invalidatePaymentEditor();const d=$('[data-subscriber-detail]');d.classList.remove('sc-hidden');d.replaceChildren(el('div','sc-empty',message));current=null;}
function renderList(rows){const b=$('[data-subscriber-list]');rowsById=new Map((rows||[]).map(r=>[Number(r.id),r]));const count=$('[data-result-count]');if(count)count.textContent=`${L.integer(rows.length)} مشتری`;const P=window.SoknaStaffDataPanels;if(P){P.renderCustomerList(b,rows,{selectedId:currentId,onSelect:id=>selectCustomer(id),showMobile:true});return}b.replaceChildren();if(!rows.length){b.append(el('div','sc-empty','مشتری پیدا نشد.'));return}rows.forEach(r=>{const c=el('button','sc-card sc-subscriber-card'+(Number(r.id)===currentId?' is-selected':''));c.type='button';c.dataset.subscriberId=String(r.id);c.setAttribute('aria-pressed',Number(r.id)===currentId?'true':'false');const head=el('div','sc-subscriber-card__head');head.append(el('strong','',r.name),el('span','sc-money',Number(r.balance)===0?'بدون مانده':money(r.balance)));c.append(head,el('span','sc-muted sc-phone',L.phone(r.mobile)),el('small','sc-muted',r.last_activity?`آخرین فعالیت ${L.dateTime(r.last_activity)}`:'هنوز گردش حسابی ندارد'));c.addEventListener('click',()=>selectCustomer(Number(r.id)));b.append(c)})}
async function selectCustomer(id){await detail(id);if(Number(currentId)===Number(id)&&matchMedia('(max-width:980px)').matches){const target=$('[data-subscriber-detail]');target?.scrollIntoView({block:'start',behavior:'instant'});}}
function syncSelection(){root.querySelectorAll('[data-subscriber-id]').forEach(c=>{const on=Number(c.dataset.subscriberId)===currentId;c.classList.toggle('is-selected',on);c.setAttribute('aria-pressed',on?'true':'false')})}
async function detail(id){id=Number(id);const seq=++detailSeq;currentId=id;syncSelection();showDetailPending('در حال دریافت حساب انتخاب‌شده…');try{const j=await req(`${api}?action=detail&id=${id}`);if(seq!==detailSeq)return;if(Number(j.detail?.subscriber?.id)!==id)throw new Error('هویت حساب دریافت‌شده مطابقت ندارد.');current=j.detail;currentId=Number(id);renderDetail();syncSelection();status('')}catch(e){if(seq===detailSeq){showDetailPending('حساب دریافت نشد؛ برای تلاش دوباره بازخوانی کنید.');status(e.message,true)}}}
function button(txt,fn,v='secondary'){const b=el('button','sc-button'+(v==='primary'?'':' sc-button--'+v),txt);b.type='button';b.addEventListener('click',async()=>{if(b.disabled)return;b.disabled=true;try{await fn()}finally{b.disabled=false}});return b}
function renderDetail(){const d=$('[data-subscriber-detail]');d.replaceChildren();d.classList.remove('sc-hidden');const s=current.subscriber;const body=el('div','sc-card__body sc-stack sc-subscriber-account');const head=el('header','sc-subscriber-account__head');const identity=el('div','sc-subscriber-account__identity');identity.append(el('small','sc-muted','حساب مشتری'),el('h2','',s.name),el('p','sc-muted sc-phone',L.phone(s.mobile)));const balance=el('div','sc-subscriber-account__balance');balance.append(el('span','',Number(s.balance)>0?'مانده قابل دریافت':Number(s.balance)<0?'اعتبار مشتری':'وضعیت حساب'),el('strong','sc-money',Number(s.balance)!==0?money(Math.abs(Number(s.balance))):'بدون مانده'));head.append(identity,balance);body.append(head);
const lastInvoice=(current.ledger||[]).find(x=>x.entry_type==='invoice');const meta=el('div','sc-subscriber-account__meta');meta.append(metaItem('وضعیت مشتری',Number(s.active)===1?'فعال':'غیرفعال'),metaItem('آخرین فعالیت',s.last_activity?L.dateTime(s.last_activity):'هنوز ثبت نشده'),metaItem('آخرین خرید',lastInvoice?.created_at?L.dateTime(lastInvoice.created_at):(current.coverage?.ledger_complete===true?'هنوز خریدی ثبت نشده':'در گردش همگام‌شده فاکتوری دیده نشد')),metaItem('تعداد اسناد',L.integer(current.coverage?.ledger_total??(current.ledger||[]).length)));body.append(meta);
const acts=el('div','sc-actions sc-subscriber-account__actions');if(Number(s.balance)>0&&canPayment){acts.append(button('تسویه کامل مانده',()=>payFull(s),'primary'),button('پرداخت جزئی',()=>openPayment(s),'secondary'))}else if(Number(s.balance)>0){acts.append(el('span','sc-badge sc-badge--warning','پرداخت از راه دور در این نما فعال نیست'))}if(isAdmin)acts.append(button('ویرایش',()=>openForm(s),'secondary'));body.append(acts);
const section=el('section','sc-subscriber-ledger');section.append(el('div','sc-section-head',''));const sh=section.firstElementChild;const shCopy=el('div');shCopy.append(el('h3','','گردش حساب'),el('p','','فاکتور، پرداخت و اسناد برگشت به‌ترتیب جدیدترین ثبت نمایش داده می‌شوند.'));sh.append(shCopy,el('span','sc-badge',`${L.integer(current.ledger.length)} ثبت`));const list=el('div','sc-list');if(!current.ledger.length)list.append(el('div','sc-empty','هنوز گردش حسابی برای این مشتری ثبت نشده است.'));current.ledger.forEach(l=>{const row=el('div','sc-list-item'),cp=el('div');cp.append(el('strong','',label(l.entry_type)),el('div','sc-list-item__meta',`${L.dateTime(l.created_at)} · مانده ${money(l.balance_after)}${l.reference?' · '+l.reference:''}`));row.append(cp,el('strong','sc-money',signed(l.amount_delta)));list.append(row)});if(current.coverage?.ledger_complete===false||current.projection_stale) section.append(el('p','sc-alert sc-alert--warning','گردش دریافتی ممکن است کامل یا به‌روز نباشد؛ برای سوابق کامل به Local مراجعه کنید.'));section.append(list);body.append(section);if(Array.isArray(current.invoices))renderPublicInvoiceDocuments(body);d.append(body)}
function renderPublicInvoiceDocuments(body){
 const section=el('section','sc-stack sc-subscriber-invoices');
 section.append(el('h3','','فاکتورهای مرتبط'));
 const coverage=current.coverage||{},docs=Array.isArray(current.invoices)?current.invoices:[];
 const asOf=current.as_of?(L.instantDateTime||L.dateTime)(current.as_of):'نامشخص';
 section.append(el('p','sc-muted','اطلاعات قطعی همگام‌شده تا '+asOf));
 if(current.projection_stale===true)section.append(el('p','sc-alert sc-alert--warning','مدل مشتریان قدیمی است؛ نتیجه جست‌وجو ممکن است کامل نباشد.'));
 if(coverage.available===false||coverage.invoices_complete!==true){
  section.append(el('p','sc-alert sc-alert--warning','نمای پابلیک فقط فاکتورهای اخیر همگام‌شده را جست‌وجو می‌کند؛ برای تاریخچه کامل، لوکال را بررسی کنید.'));
 }
 const form=el('form','sc-form-grid sc-subscriber-invoice-filters'),query=el('input','sc-control');
 query.type='search';query.maxLength=60;query.placeholder='شماره فاکتور';query.setAttribute('aria-label','جست‌وجوی شماره فاکتور');
 const queryLabel=el('label','sc-field');queryLabel.append(el('span','sc-field__label','شماره فاکتور'),query);form.append(queryLabel);
 const dates=[];
 for(const [name,title] of [['from','از تاریخ'],['to','تا تاریخ']]){
  const input=el('input','sc-control');input.type='date';input.name=name;input.setAttribute('aria-label',title);dates.push(input);
  const label=el('label','sc-field');label.append(el('span','sc-field__label',title),input);form.append(label);
 }
 const apply=el('button','sc-button','جست‌وجو');apply.type='submit';form.append(apply);
 const clear=el('button','sc-button sc-button--secondary','پاک‌کردن');clear.type='button';form.append(clear);
 section.append(form);
 const list=el('div','sc-stack');
 const refresh=()=>{
  list.replaceChildren();
  const fold=v=>L.canonical(String(v??'')).toLowerCase();
  const q=fold(query.value.trim()),from=dates[0].value,to=dates[1].value;
  if(from&&to&&from>to){list.append(el('p','sc-alert sc-alert--warning','تاریخ شروع بعد از تاریخ پایان است.'));return;}
  let unknownBusinessDays=0;
  const shown=docs.filter(d=>{const number=fold(d.invoice_number);
   if(q&&!number.includes(q))return false;
   const businessDay=String(d.business_date||'').slice(0,10);
   const m=/^(\d{4})-(\d{2})-(\d{2})$/.exec(businessDay);
   const y=m?Number(m[1]):0,mo=m?Number(m[2]):0,day=m?Number(m[3]):0;
   const dt=m?new Date(Date.UTC(y,mo-1,day)):null;
   const valid=!!m&&y>=100&&y<=9999&&dt.getUTCFullYear()===y&&dt.getUTCMonth()===mo-1&&dt.getUTCDate()===day;
   if((from||to)&&!valid){unknownBusinessDays++;return false;}
   return (!from||businessDay>=from)&&(!to||businessDay<=to);
  });
  if(unknownBusinessDays)list.append(el('p','sc-alert sc-alert--warning',L.integer(unknownBusinessDays)+' سند بدون تاریخ روز کاری است؛ نتیجه تاریخ کامل نیست.'));
  if(!shown.length)list.append(el('p','sc-empty','در بخش همگام‌شده، فاکتوری مطابق این فیلتر دیده نشد؛ این نتیجه اثبات نبود سابقه در لوکال نیست.'));
  for(const d of shown)list.append(window.SoknaStaffDataPanels.renderInvoiceDisclosure({...d,party:current.subscriber?.name,destination_label:'حساب مشتری'}));
 };
 form.addEventListener('submit',e=>{e.preventDefault();refresh()});
 clear.addEventListener('click',()=>{query.value='';dates.forEach(d=>d.value='');refresh()});
 refresh();section.append(list);body.append(section);
}
function metaItem(labelText,value){const item=el('div');item.append(el('span','',labelText),el('strong','',value));return item}
const label=t=>({invoice:'فاکتور',payment:'پرداخت',invoice_reversal:'برگشت فاکتور',payment_reversal:'برگشت پرداخت'})[t]||'ثبت حساب';const signed=n=>(Number(n)>0?'+':'')+money(n);
async function payFull(s){const context=paymentContext(s),balance=context.balance;if(!paymentContextCurrent(context)||balance<1)return;if(!await SoknaUI.confirm('تسویه کامل حساب',`کل مانده ${money(balance)} به‌عنوان پرداخت ثبت شود؟`))return;if(!paymentContextCurrent(context)){actionError(new Error('حساب یا مانده تغییر کرده است؛ دوباره بررسی کنید.'));return}try{await post({action:'payment',subscriber_id:Number(s.id),amount:balance,reference:'',request_id:requestId('subpay-')});if(currentId===Number(s.id))await detail(Number(s.id));await search(false,true);void 0}catch(e){actionError(e,'ثبت تسویه کامل انجام نشد')}}
let paymentSubject=null;const paymentDialog=$('[data-payment-dialog]');function paymentFeedback(message=''){const x=$('[data-payment-feedback]');if(!x)return;x.textContent=message;x.hidden=!message}function updatePaymentPreview(){if(!paymentSubject)return;const balance=Number(paymentSubject.balance||0),amount=Math.max(0,L.numericValue($('[data-payment-amount]')?.value||'',{decimal:false})||0),after=Math.max(0,balance-amount);const a=$('[data-payment-preview-amount]'),n=$('[data-payment-preview-after]');if(a)a.textContent=amount>0?money(amount):'—';if(n)n.textContent=money(after)}
function openPayment(s){if(!paymentDialog)return;const context=paymentContext(s);if(!paymentContextCurrent(context))return;paymentSubject=context;paymentFeedback();$('[data-payment-customer]').textContent=`${s.name} · ${L.phone(s.mobile)}`;$('[data-payment-balance]').textContent=`مانده ${money(s.balance)}`;$('[data-payment-amount]').value='';$('[data-payment-amount]').max=String(Math.max(0,Number(s.balance||0)));$('[data-payment-reference]').value='';updatePaymentPreview();if(!window.SoknaUI?.showDialog?.(paymentDialog,{initialFocus:'[data-payment-amount]'}))paymentDialog.showModal()}
$('[data-payment-cancel]')?.addEventListener('click',()=>paymentDialog?.close());$('[data-payment-amount]')?.addEventListener('input',updatePaymentPreview);$('[data-payment-form]')?.addEventListener('submit',async e=>{e.preventDefault();if(!paymentContextCurrent(paymentSubject)){paymentFeedback('حساب یا مانده تغییر کرده است؛ فرم را دوباره باز کنید.');return}const s=paymentSubject,amount=L.numericValue($('[data-payment-amount]').value,{decimal:false}),balance=Number(s.balance||0);paymentFeedback();if(amount<1){paymentFeedback('مبلغ پرداخت را وارد کن.');return}if(amount>balance){paymentFeedback('مبلغ پرداخت نمی‌تواند از مانده حساب بیشتر باشد.');return}const submit=e.submitter;await SoknaUI.busy(submit,async()=>{try{await post({action:'payment',subscriber_id:Number(s.id),amount,reference:$('[data-payment-reference]').value.trim(),request_id:requestId('subpay-')});paymentDialog.close();if(currentId===Number(s.id))await detail(Number(s.id));await search(false,true);void 0}catch(err){paymentFeedback(err.message||'ثبت پرداخت انجام نشد.')}})});
const dialog=$('[data-subscriber-dialog]');function openForm(s=null){if(!isAdmin||!dialog)return;formFeedback();$('[data-form-id]').value=s?.id||'';$('[data-form-name]').value=s?.name||'';$('[data-form-mobile]').value=s?.mobile?L.humanDigits(normalizeMobile(s.mobile)):'';$('[data-form-active]').checked=s?Number(s.active)===1:true;$('[data-form-title]').textContent=s?'ویرایش مشتری':'مشتری جدید';if(!window.SoknaUI?.showDialog?.(dialog,{initialFocus:'[data-form-name]'}))dialog.showModal()}
if(isAdmin){$('[data-new-subscriber]').addEventListener('click',()=>openForm());$('[data-close-dialog]').addEventListener('click',()=>dialog.close());$('[data-subscriber-form]').addEventListener('submit',async e=>{e.preventDefault();const busy=e.currentTarget;await SoknaUI.busy(busy,async()=>{const id=Number($('[data-form-id]').value||0);try{const mobile=normalizeMobile($('[data-form-mobile]').value),name=$('[data-form-name]').value.trim();formFeedback();if(!name){formFeedback('نام یا عنوان مشتری را وارد کنید.');$('[data-form-name]')?.focus();return}if(!validMobile(mobile)){formFeedback('شماره موبایل باید به شکل 09xxxxxxxxx باشد.');$('[data-form-mobile]')?.focus();return}const payload={action:id?'update':'create',subscriber_id:id,name,mobile,active:$('[data-form-active]').checked};const j=await post(payload);dialog.close();await search();await detail(Number(j.result.id));void 0}catch(err){actionError(err)}})})}

$('[data-form-mobile]')?.addEventListener('input',e=>{const input=e.currentTarget,normalized=normalizeMobile(input.value);input.value=L.humanDigits(normalized);formFeedback()});
let timer;$('[data-search]').addEventListener('input',()=>{clearTimeout(timer);timer=setTimeout(()=>search(),180)});$('[data-status-filter]').addEventListener('change',()=>search());$('[data-debt-only]').addEventListener('change',()=>search());$('[data-refresh]').addEventListener('click',async()=>{const id=currentId;const refreshDetail=id>0?detail(id):Promise.resolve();await Promise.all([search(false,true),refreshDetail])});const params=new URLSearchParams(location.search),initialQ=params.get('q');if(initialQ)$('[data-search]').value=initialQ;search(true);
})();
