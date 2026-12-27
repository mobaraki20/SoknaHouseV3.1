(()=>{'use strict';
const root=document.querySelector('[data-reports]');if(!root)return;const $=s=>root.querySelector(s),$$=s=>[...root.querySelectorAll(s)],api=root.dataset.api;
const L=window.SoknaLocale||{integer:v=>new Intl.NumberFormat('fa-IR').format(Number(v||0)),number:v=>new Intl.NumberFormat('fa-IR').format(Number(v||0)),money:v=>new Intl.NumberFormat('fa-IR').format(Number(v||0))+' تومان',date:v=>'—',civilDateNow:()=>''};
const field=(form,name)=>form?.elements?.namedItem?.(name)||null;
const displayMoney=v=>L.money?L.money(v):`${L.integer(v)} تومان`;
// Money and counts in a remote report must be observed, not inferred from missing keys.
// SQL/JSON financial fields are integer toman; whitespace, booleans, fractions and
// unsafe numbers are not reliable ledger amounts.
function reportInteger(v){if(typeof v==='number')return Number.isSafeInteger(v)?v:null;if(typeof v!=='string'||!/^-?\d+$/.test(v))return null;const n=Number(v);return Number.isSafeInteger(n)?n:null}
function reportNumber(row,key){return row&&Object.prototype.hasOwnProperty.call(row,key)?reportInteger(row[key]):null}
function reportCount(row,key){const n=reportNumber(row,key);return n!==null&&n>=0?n:null}
function reportMoney(row,key){const n=reportNumber(row,key);return n===null?'—':displayMoney(n)}
function invoiceAverageText(summary){const count=reportCount(summary,'invoice_count');return count!==null&&count>0?reportMoney(summary,'avg_ticket'):'—'}
let reportSectionKey='overview',reportAvailableSections=null,reportInvalid=true,reportRequestId=0,loadedRangeKey='',kpiDrilldownTrigger=null;const reportHiddenBefore=new WeakMap();
function reportSectionFromLocation(){const hash=String(location.hash||'').match(/^#report-([a-z-]+)$/)?.[1];if(hash&&$$('[data-report-section]').some(x=>x.dataset.reportSection===hash))return hash;const f=String(root.dataset.focus||'').trim(),map={sales:'overview',orders:'overview',avg_ticket:'overview',overview:'overview',operations:'operations',inventory:'inventory',margin:'margin',financial:'financial',activity:'activity',tenders:'tenders',trend:'trends',top:'trends',item_sales:'item-sales'};const key=map[f]||'';return key&&root.querySelector(`[data-report-section="${key}"]`)?key:'overview'}
const reportSectionGuide={overview:['خلاصه عملکرد','فروش نهایی، تخفیف و تعداد سفارش‌ها در یک نگاه'],operations:['عملیات و کیفیت سرویس','زمان پذیرش، وضعیت سفارش‌ها و فراخوان گارسون'],inventory:['انبار و بهای مصرف','مصرف مواد و تغییر قیمت‌های خرید در بازه انتخابی'],margin:['حاشیه مشارکت','درآمد و هزینه مواد هر محصول؛ نه سود خالص کسب‌وکار'],pricing:['قیمت‌گذاری محصولات','بررسی فاصله قیمت فروش و هزینه مواد اولیه'],financial:['حساب مشتری و اقامتگاه','سندهای مشتریان و نقل‌وانتقال‌های اقامتگاه'],activity:['فعالیت کاربران','ردیابی عملیات ثبت‌شده بدون نمایش اطلاعات محرمانه'],tenders:['روش‌های پرداخت','تطبیق دریافتی‌های نقدی، کارتخوان و انتقال بانکی'],trends:['روند و آیتم‌های برتر','مقایسه روزهای فروش و محصولات پرفروش'],'item-sales':['فروش محصولات انتخابی','تعداد و مبلغ خالص یک یا چند محصول دلخواه در بازه گزارش'],invoices:['تاریخچه فاکتورها','فهرست اسناد مالی فقط‌خواندنی در محدودهٔ همگام‌شده']};
function applyReportSection(key=reportSectionKey,{scroll=false,historyMode=false}={}){const sections=$$('[data-report-section]'),links=$$('[data-report-section-nav] a');if(!sections.length)return;const existing=sections.some(x=>x.dataset.reportSection===key);reportSectionKey=existing?key:'overview';const guide=reportSectionGuide[reportSectionKey]||reportSectionGuide.overview;const heading=$('[data-report-current-title]'),description=$('[data-report-current-description]');if(heading)heading.textContent=`${guide[0]}.`;if(description)description.textContent=guide[1];sections.forEach(x=>{const active=x.dataset.reportSection===reportSectionKey;x.hidden=!active||reportInvalid;x.setAttribute('aria-hidden',active&&!reportInvalid?'false':'true')});links.forEach(a=>{const active=a.getAttribute('href')===`#report-${reportSectionKey}`;if(active)a.setAttribute('aria-current','true');else a.removeAttribute('aria-current');a.setAttribute('aria-selected',active?'true':'false');a.tabIndex=active?0:-1});const active=links.find(a=>a.getAttribute('href')===`#report-${reportSectionKey}`),nav=$('[data-report-section-nav]');if(active&&nav){const item=active.getBoundingClientRect(),box=nav.getBoundingClientRect(),margin=8;const dx=item.left<box.left+margin?item.left-box.left-margin:item.right>box.right-margin?item.right-box.right+margin:0;if(dx)nav.scrollBy({left:dx,behavior:'auto'})}if(historyMode){const url=new URL(location.href);url.hash=`report-${reportSectionKey}`;if(url.hash!==location.hash){const method=historyMode==='push'?'pushState':'replaceState';history[method](history.state,'',url.pathname+url.search+url.hash);}}if(scroll)sections.find(x=>x.dataset.reportSection===reportSectionKey)?.scrollIntoView?.({block:'start'});if(!reportInvalid&&reportSectionKey==='activity')ensureActivityLoaded();if(!reportInvalid&&reportSectionKey==='pricing')root.dispatchEvent(new Event('sokna:report-section-visible'))}
function setupReportSections(){
  reportSectionKey=reportSectionFromLocation();
  const links=$$('[data-report-section-nav] a'),sections=$$('[data-report-section]');
  sections.forEach(panel=>{
    const key=panel.dataset.reportSection,link=links.find(a=>a.getAttribute('href')===`#report-${key}`);
    if(!panel.id)panel.id=`report-${key}`;
    panel.setAttribute('role','tabpanel');
    if(link){if(!link.id)link.id=`report-tab-${key}`;link.setAttribute('role','tab');link.setAttribute('aria-controls',panel.id);panel.setAttribute('aria-labelledby',link.id)}
  });
  applyReportSection(reportSectionKey);
  links.forEach((a,index)=>{
    a.addEventListener('click',e=>{
      const key=String(a.getAttribute('href')||'').replace('#report-','');
      if(!root.querySelector(`[data-report-section="${key}"]`))return;
      e.preventDefault();applyReportSection(key,{historyMode:'push'});
    });
    a.addEventListener('keydown',e=>{
      if(!['ArrowRight','ArrowLeft','Home','End'].includes(e.key))return;
      e.preventDefault();let next=index;
      if(e.key==='Home')next=0;else if(e.key==='End')next=links.length-1;
      else next=(index+(e.key==='ArrowLeft'?1:-1)+links.length)%links.length;
      links[next]?.focus({preventScroll:true});links[next]?.click();
    });
  });
  window.addEventListener('popstate',()=>applyReportSection(reportSectionFromLocation()));
  window.addEventListener('hashchange',()=>applyReportSection(reportSectionFromLocation()));
}

const el=(t,c,txt)=>{const x=document.createElement(t);if(c)x.className=c;if(txt!==undefined)x.textContent=txt;return x};
function metric(label,value,help,tone=''){const e=el('article','sc-card sc-report-metric'+(tone?' sc-report-metric--'+tone:''));const b=el('div','sc-card__body');b.append(el('span','sc-muted',label),el('strong','sc-number',value),el('small','sc-muted',help));e.append(b);return e}
function status(message,bad=false){const e=$('[data-status]'),key='reports-range-status-'+(bad?'error-':'info-')+String(message||'');e.textContent=message||'';e.hidden=!message;e.className='sc-alert'+(bad?' sc-alert--danger':'');const previous=document.querySelector('[data-toast-key^="reports-range-status-"]');if(!message){previous?.querySelector('.sc-toast__close')?.click();return}if(previous&&previous.dataset.toastKey!==key)previous.querySelector('.sc-toast__close')?.click();if(window.SoknaUI?.toast){e.hidden=true;window.SoknaUI.toast(message,{tone:bad?'danger':'info',title:'گزارش‌ها',duration:bad?0:4500,key,routine:!bad})}}
async function request(q,{emitMeta=true}={}){let r;try{r=await fetch(api+'?'+q,{cache:'no-store',credentials:'same-origin'})}catch{throw new Error('ارتباط با سامانه برقرار نشد. دوباره تلاش کنید.')}let j;try{j=await r.json()}catch{throw new Error('پاسخ سامانه قابل خواندن نیست.')}if(!r.ok||j.success===false)throw new Error(j.message||'دریافت گزارش انجام نشد.');if(emitMeta&&j.staff_meta)window.SoknaStaffRuntime?.emitMeta?.('reports',j.staff_meta);return j}
function renderSettlementReconcile(s){
 const parent=$('[data-summary]');if(!parent)return;
 let panel=$('[data-finance-reconcile]');if(!panel){panel=el('section','sc-report-reconcile sc-alert sc-alert--info');panel.dataset.financeReconcile='';parent.after(panel)}
 const keys=['net_sales','sales_without_tax','net_tax_amount','completed_amount','reversed_amount'];
 if(!keys.every(key=>reportNumber(s,key)!==null)){
   panel.className='sc-report-reconcile sc-alert sc-alert--info';panel.textContent='جزئیات لازم برای تطبیق مبالغ این گزارش کامل نیست؛ نبود اطلاعات به معنی مغایرت مالی نیست.';return;
 }
 const sale=reportNumber(s,'net_sales'),saleExTax=reportNumber(s,'sales_without_tax'),tax=reportNumber(s,'net_tax_amount');
 const cashPaid=reportNumber(s,'completed_amount'),cashRefund=reportNumber(s,'reversed_amount');
 const split=s.sales_date_basis==='table_session_open_business_date';
 const cashNet=split?reportNumber(s,'cash_net_payment_day'):sale;
 const salesValid=Number.isSafeInteger(saleExTax+tax)&&sale===saleExTax+tax;
 const cashValid=cashNet!==null&&Number.isSafeInteger(cashPaid-cashRefund)&&cashNet===cashPaid-cashRefund;
 const valid=salesValid&&cashValid;
 panel.className='sc-report-reconcile '+(valid?'sc-report-reconcile--compact':'sc-alert sc-alert--warning');panel.replaceChildren();
 if(!valid){panel.append(el('strong','','مغایرت در تطبیق مبالغ'));panel.append(el('p','', 'اجزای فروش یا جمع پرداخت‌های ثبت‌شده با مبنای خود تطبیق ندارند؛ پیش از تصمیم مالی باید بررسی شوند.'));return}
 const disclosure=el('details','sc-report-math-disclosure'),summary=el('summary','','تطبیق مبالغ و روز کاری');disclosure.append(summary);panel.append(disclosure);
 disclosure.append(el('p','',`فروش روز کاری: ${displayMoney(sale)} = فروش بدون مالیات ${displayMoney(saleExTax)} + مالیات ${displayMoney(tax)}.`));
 disclosure.append(el('p','',`خالص اسناد تسویه در روز ثبت (همه مقصدها): ${displayMoney(cashNet)} = پرداخت ${displayMoney(cashPaid)} − برگشت ${displayMoney(cashRefund)}.`));
 const note=split?'تعلق فروش بر اساس تاریخ شروع حساب میز است؛ اسناد تسویه بر اساس روز ثبت، شامل حساب مشتری و اقامتگاه؛ برای وجه دریافتی به بخش روش‌های پرداخت رجوع کنید. اختلاف این دو برای میزهای بین‌روزی الزاماً مغایرت نیست. میانگین فاکتور بر اساس کل خالص حساب‌های نهایی‌شده محاسبه می‌شود.':'این ارقام از اسناد مالی ثبت‌شده محاسبه می‌شوند.';
 disclosure.append(el('small','',note));
}
function renderDaily(rows){const box=$('[data-daily]');box.replaceChildren();if(!rows.length){box.append(el('div','sc-empty','در این بازه داده‌ای برای روند روزانه وجود ندارد.'));return}
 const max=Math.max(1,...rows.map(r=>Math.abs(reportNumber(r,'net_sales')??0)));
 rows.forEach(r=>{const amount=reportNumber(r,'net_sales'),count=reportCount(r,'settlement_count');const row=el('div','sc-report-trend-row'),date=el('div','sc-report-trend-row__date'),bar=el('div','sc-report-trend-row__bar'),fill=el('span'),value=el('div','sc-report-trend-row__value sc-number');
 date.append(el('strong','',L.date(r.business_date||r.date||'')),el('small','sc-muted',count===null?'تعداد تسویه نامشخص':`${L.integer(count)} تسویه`));const dailyDiscount=reportNumber(r,'discount_total'),gross=reportNumber(r,'gross_sales');if(dailyDiscount!==null&&gross!==null)date.append(el('small','sc-muted',`جمع اقلام ${displayMoney(gross)} · تخفیف ${displayMoney(dailyDiscount)}`));
 fill.style.inlineSize=`${amount===null?0:Math.min(100,Math.max(0,Math.abs(amount)/max*100))}%`;
 if(amount===null){row.classList.add('is-missing');row.setAttribute('aria-label','مبلغ این روز در گزارش موجود نیست')}else if(amount<0){row.classList.add('is-negative');fill.style.background='var(--sc-danger, #b13a3a)';fill.setAttribute('aria-label','فروش خالص منفی پس از برگشت')}
 bar.append(fill);value.textContent=amount===null?'مبلغ نامشخص':displayMoney(amount);row.append(date,bar,value);box.append(row)})}
function setupItemSales(){
 const input=$('[data-item-sales-search]'),opts=$('[data-item-sales-options]'),selected=$('[data-item-sales-selection]'),
   run=$('[data-item-sales-run]'),exportButton=$('[data-item-sales-export]'),out=$('[data-item-sales-results]'),info=$('[data-item-sales-status]');
 if(!input||!opts||!selected||!run||!out)return;
 const items=new Map();let searchToken=0,reportToken=0,currentReport=null,lookupTimer=0;
 const category=$('[data-item-sales-category]'),family=$('[data-item-sales-family]'),groupRun=$('[data-item-sales-group-run]');
 const keyword=$('[data-item-sales-keyword]'),keywordRun=$('[data-item-sales-keyword-run]');
 let groups={categories:[],families:[]};

 // Compare two independently obtained reports with the *same* settled SKU
 // scope. Never coerce missing totals to zero or calculate a percentage from a
 // non-positive reference period (refund-only and no-sales periods differ).
 const compareRun=$('[data-item-sales-compare-run]'),compareFrom=$('[data-item-sales-compare-from]'),compareTo=$('[data-item-sales-compare-to]'),compareStatus=$('[data-item-sales-compare-status]'),compareOut=$('[data-item-sales-compare-results]');
 let lastScope=null,compareToken=0;
 const validDay=value=>{if(!/^\d{4}-\d{2}-\d{2}$/.test(value))return false;const d=new Date(value+'T00:00:00Z');return Number.isFinite(d.getTime())&&d.toISOString().slice(0,10)===value};
 const nextDay=(day,delta)=>{const d=new Date(day+'T00:00:00Z');d.setUTCDate(d.getUTCDate()+delta);return d.toISOString().slice(0,10)};
 function invalidateItemSalesScope(message='فیلتر محصولات تغییر کرد؛ گزارش قبلی معتبر نیست. برای مشاهده نتیجه تازه، گزارش را دوباره اجرا کنید.'){
    reportToken++;currentReport=null;resetComparison('فیلتر کالا تغییر کرده است؛ برای مقایسه، ابتدا گزارش جدید را دریافت کنید.');
    if(exportButton){exportButton.disabled=true;exportButton.setAttribute('aria-disabled','true')}
    if(out)out.replaceChildren();
    statusText(message);
  }
  function resetComparison(message='ابتدا گزارش یک دسته، خانواده یا محصول را دریافت کنید.'){
   lastScope=null;compareToken++;if(compareRun)compareRun.disabled=true;
   if(compareOut)compareOut.replaceChildren();if(compareStatus)compareStatus.textContent=message;
 }
 function rememberReportScope(q){
   lastScope=new URLSearchParams(q);compareToken++;
   if(compareOut)compareOut.replaceChildren();
   if(compareRun)compareRun.disabled=false;
   if(compareStatus)compareStatus.textContent='بازه مقایسه را انتخاب کنید؛ همان محصولات و مبنای گزارش قبلی حفظ می‌شود.';
   const from=lastScope.get('from')||'',to=lastScope.get('to')||'';
   if(compareFrom&&compareTo&&validDay(from)&&validDay(to)&&from<=to){
     const days=Math.round((new Date(to+'T00:00:00Z')-new Date(from+'T00:00:00Z'))/86400000)+1;
     if(days>0&&days<=366){compareTo.value=nextDay(from,-1);compareFrom.value=nextDay(from,-days);}
   }
 }
 function renderPeriodComparison(previous,current,previousFrom,previousTo){
   const rowsA=Array.isArray(previous.rows)?previous.rows:[],rowsB=Array.isArray(current.rows)?current.rows:[];
   const previousMap=new Map(rowsA.map(r=>[Number(r.item_id),r]));
   const currentMap=new Map(rowsB.map(r=>[Number(r.item_id),r]));
   if(previousMap.size!==rowsA.length||currentMap.size!==rowsB.length||previousMap.size!==currentMap.size
      ||[...previousMap.keys()].some(k=>!Number.isSafeInteger(k)||!currentMap.has(k)))
     throw new Error('عضویت محصولات میان دو گزارش یکسان نیست؛ گزارش را دوباره دریافت کنید.');
   if(previous.basis!==current.basis||previous.currency!==current.currency)
     throw new Error('مبنای حسابداری یا واحد دو گزارش یکسان نیست؛ مقایسه قابل اتکا نیست.');
   const money=n=>n===null?'مبلغ نامشخص':displayMoney(n);
   const diff=(a,b)=>a===null||b===null||!Number.isSafeInteger(a-b)?null:a-b;
   const percent=(a,b)=>a===null||b===null?'نامشخص':b<=0?'— (مبنای صفر یا منفی)':`${L.number(Math.round((a-b)/b*1000)/10)}٪`;
   const t=el('table','sc-item-sales-table'),head=el('thead'),hdr=el('tr');
   const compareColumns=['محصول','بازه مقایسه','بازه اصلی','تغییر مبلغ','تغییر درصد'];
   compareColumns.forEach(label=>hdr.append(el('th','',label)));head.append(hdr);t.append(head);
   const body=el('tbody');
   for(const [id,row] of currentMap){
     const before=reportInteger(previousMap.get(id).net_sales),now=reportInteger(row.net_sales);
     const tr=el('tr');
     [String(row.name||`کالا ${id}`),money(before),money(now),money(diff(now,before)),percent(now,before)]
       .forEach((cell,index)=>{const td=el('td','',cell);td.dataset.label=compareColumns[index];tr.append(td)});
     body.append(tr);
   }
   t.append(body);
   const beforeTotal=reportNumber(previous.totals,'net_sales'),nowTotal=reportNumber(current.totals,'net_sales');
   const total=el('div','sc-item-sales-total',`خالص کل: ${money(beforeTotal)} ← ${money(nowTotal)} · تغییر ${money(diff(nowTotal,beforeTotal))} · ${percent(nowTotal,beforeTotal)}`);
   const qtyA=reportNumber(previous.totals,'quantity'),qtyB=reportNumber(current.totals,'quantity');
   const countNote=el('p','sc-muted',`تعداد خالص: ${qtyA===null?'نامشخص':L.number(qtyA)} ← ${qtyB===null?'نامشخص':L.number(qtyB)}. تغییر درصد از مبنای صفر یا منفی محاسبه نمی‌شود.`);
   const scope=el('p','sc-muted',`بازه مقایسه: ${L.date(previousFrom)} تا ${L.date(previousTo)} · بازه اصلی: ${L.date(lastScope.get('from'))} تا ${L.date(lastScope.get('to'))}`);
   const scroll=el('div','sc-table-scroll');scroll.style.overflowX='auto';scroll.append(t);
   compareOut.replaceChildren(scope,scroll,total,countNote);
 }
 compareRun?.addEventListener('click',async()=>{
   if(!lastScope||!compareFrom||!compareTo||!compareOut)return;
   const from=compareFrom.value,to=compareTo.value;
   if(!validDay(from)||!validDay(to)||from>to){if(compareStatus)compareStatus.textContent='تاریخ‌های بازه مقایسه معتبر نیستند.';return;}
   const currentFrom=lastScope.get('from')||'',currentTo=lastScope.get('to')||'';
   if(!validDay(currentFrom)||!validDay(currentTo)||currentFrom>currentTo){if(compareStatus)compareStatus.textContent='بازه اصلی گزارش معتبر نیست؛ گزارش را دوباره دریافت کنید.';return;}
   const dayCount=(start,end)=>Math.round((new Date(end+'T00:00:00Z')-new Date(start+'T00:00:00Z'))/86400000)+1;
   if(dayCount(currentFrom,currentTo)!==dayCount(from,to)){
     if(compareStatus)compareStatus.textContent='برای جلوگیری از مقایسه گمراه‌کننده، تعداد روزهای دو بازه باید یکسان باشد.';
     if(compareOut)compareOut.replaceChildren();return;
   }
   const token=++compareToken,reportAtClick=reportToken,primary=new URLSearchParams(lastScope),secondary=new URLSearchParams(lastScope);
   secondary.set('from',from);secondary.set('to',to);
   compareRun.disabled=true;compareOut.replaceChildren();if(compareStatus)compareStatus.textContent='در حال بررسی دو بازه با همان محصولات…';
   try{
     const [main,old]=await Promise.all([request(primary,{emitMeta:false}),request(secondary,{emitMeta:false})]);
     if(token!==compareToken||reportAtClick!==reportToken)return;
     const current=main.item_sales||{},previous=old.item_sales||{};
     const a=main.staff_meta?.generated_at||'',b=old.staff_meta?.generated_at||'';
     if(a&&b&&a!==b)throw new Error('اطلاعات Public در میان دو درخواست به‌روزرسانی شد؛ مقایسه را تکرار کنید.');
     renderPeriodComparison(previous,current,from,to);
     if(compareStatus)compareStatus.textContent='مقایسه بر اساس فروش خالص اسناد تسویه و برگشت تهیه شد؛ مبنای گروه، عضویت فعلی کاتالوگ است.';
   }catch(error){if(token===compareToken&&reportAtClick===reportToken){compareOut.replaceChildren();if(compareStatus)compareStatus.textContent=error.message||'مقایسه دو دوره معتبر نبود.';}}
   finally{if(token===compareToken)compareRun.disabled=!lastScope;}
 });
 compareFrom?.addEventListener('change',()=>{compareToken++;if(compareOut)compareOut.replaceChildren()});
 compareTo?.addEventListener('change',()=>{compareToken++;if(compareOut)compareOut.replaceChildren()});

 const groupOption=(value,label)=>{const option=document.createElement('option');option.value=String(value);option.textContent=label;return option};
 function updateGroups(){if(!category||!family||!groupRun)return;
   const selectedCategory=Number(category.value||0),oldFamily=family.value;
   family.replaceChildren(groupOption('','تمام کالاهای دسته'));
   for(const f of groups.families||[]){if(Number(f.category_id)!==selectedCategory)continue;family.append(groupOption(f.id,`${f.name} · ${L.integer(f.item_count)} کالا`))}
   if([...family.options].some(o=>o.value===oldFamily))family.value=oldFamily;
   groupRun.disabled=!selectedCategory;
 }
 const groupStatus=$('[data-item-groups-status]'),groupRetry=$('[data-item-groups-retry]');
 let groupsLoading=false;
 function groupFeedback(message,retry=false){if(groupStatus){groupStatus.textContent=message;groupStatus.hidden=!message;}if(groupRetry){groupRetry.hidden=!retry;groupRetry.disabled=groupsLoading;}}
 async function loadGroups(){if(!category||groupsLoading)return;groupsLoading=true;
   category.disabled=true;if(family)family.disabled=true;if(groupRun)groupRun.disabled=true;
   groupFeedback('در حال دریافت فهرست دسته‌ها…');
   try{
     const j=await request(new URLSearchParams({action:'item_groups'}),{emitMeta:false});
     if(!j.groups||!Array.isArray(j.groups.categories)||!Array.isArray(j.groups.families))throw new Error('invalid groups');
     groups=j.groups;const old=category.value;category.replaceChildren(groupOption('','انتخاب دسته'));
     for(const c of groups.categories)category.append(groupOption(c.id,`${c.name} · ${L.integer(c.item_count)} کالا`));
     if([...category.options].some(o=>o.value===old))category.value=old;
     category.disabled=!groups.categories.length;if(family)family.disabled=!groups.categories.length;
     updateGroups();groupFeedback(groups.categories.length?'':'هنوز دسته‌ای برای گزارش فروش موجود نیست.');
   }catch(e){groups={categories:[],families:[]};category.replaceChildren(groupOption('','انتخاب دسته'));updateGroups();groupFeedback('فهرست دسته‌ها در دسترس نیست؛ جست‌وجوی محصول تکی همچنان فعال است.',true);}
   finally{groupsLoading=false;if(groupRetry)groupRetry.disabled=false;}
 }
 groupRetry?.addEventListener('click',()=>void loadGroups());
 category?.addEventListener('change',()=>{invalidateItemSalesScope('فیلتر دسته تغییر کرد؛ نتیجه قبلی دیگر معتبر نیست. برای دریافت نتیجه جدید، گزارش فروش محصولات را دوباره اجرا کنید.');updateGroups()});
 family?.addEventListener('change',()=>{invalidateItemSalesScope('فیلتر خانواده محصول تغییر کرد؛ گزارش را دوباره اجرا کنید.');if(groupRun)groupRun.disabled=!Number(category?.value||0)});
 groupRun?.addEventListener('click',async()=>{const cat=Number(category?.value||0),fam=Number(family?.value||0);if(!cat)return;
   const token=++reportToken,form=$('[data-report-form]');resetComparison('در حال دریافت گزارش گروه…');groupRun.disabled=true;out.replaceChildren();exportButton.disabled=true;exportButton.setAttribute('aria-disabled','true');
   statusText('در حال محاسبه فروش کل گروه…');
   const q=new URLSearchParams({action:'item_sales_group',group_type:fam?'family':'category',group_id:String(fam||cat),from:form.elements.from.value,to:form.elements.to.value});
   try{const j=await request(q,{emitMeta:false});if(token!==reportToken)return;
     const report=j.item_sales||{};currentReport=report;renderItemSaleRows(report);rememberReportScope(q);
     statusText(`گزارش ${report.group?.name||'گروه'}: ${L.integer(report.group?.count||0)} کالا بر مبنای عضویت فعلی کاتالوگ؛ فروش فقط از اسناد پرداخت/برگشت محاسبه شده است.`);
     exportButton.disabled=false;exportButton.setAttribute('aria-disabled','false');
   }catch(e){if(token===reportToken)statusText(e.message||'گزارش گروه آماده نشد.',true)}finally{if(token===reportToken)groupRun.disabled=!Number(category?.value||0)}
 });
 keyword?.addEventListener('input',()=>{invalidateItemSalesScope('عبارت جست‌وجو تغییر کرد؛ گزارش قبلی دیگر معتبر نیست.');if(keywordRun)keywordRun.disabled=keyword.value.trim().length<2});
 keywordRun?.addEventListener('click',async()=>{
   const qtext=keyword?.value.trim()||'';if(qtext.length<2)return;
   const token=++reportToken,form=$('[data-report-form]');resetComparison('در حال دریافت گزارش عبارت مشترک…');keywordRun.disabled=true;out.replaceChildren();exportButton.disabled=true;exportButton.setAttribute('aria-disabled','true');
   statusText('در حال محاسبه مجموع کالاها در همه دسته‌ها…');
   const q=new URLSearchParams({action:'item_sales_keyword',q:qtext,from:form.elements.from.value,to:form.elements.to.value});
   try{const j=await request(q,{emitMeta:false});if(token!==reportToken)return;
     const report=j.item_sales||{};currentReport=report;renderItemSaleRows(report);rememberReportScope(q);
     statusText(`گروه موقت: ${L.integer(report.group?.count||0)} محصول با عبارت «${qtext}» در نام، در تمام دسته‌ها. اقلام پوشش‌داده‌شده در جدول آمده‌اند.`);
     exportButton.disabled=false;exportButton.setAttribute('aria-disabled','false');
   }catch(e){if(token===reportToken)statusText(e.message||'این گزارش آماده نشد.',true)}
   finally{if(token===reportToken)keywordRun.disabled=(keyword?.value.trim().length||0)<2}
 });
 const groupLoad=loadGroups();

 function renderItemSaleHierarchy(report){
   const rows=Array.isArray(report?.rows)?report.rows:[];
   if(!rows.length||!rows.some(r=>r&&Object.hasOwn(r,'category_id')))return null;
   const rootNode=el('section','sc-item-sales-hierarchy');
   rootNode.append(el('h3','', 'دسته ← خانواده ← محصول'),el('p','sc-muted','گروه‌بندی بر مبنای عضویت فعلی کاتالوگ است؛ تغییر تاریخی دسته یا خانواده به گذشته تعمیم داده نمی‌شود. هر محصول در جمع فقط یک‌بار شمرده می‌شود.'));
   const categories=new Map();
   for(const r of rows){
     const categoryKey=Number.isSafeInteger(Number(r.category_id))&&Number(r.category_id)>0?`c:${r.category_id}`:'missing';
     const categoryName=categoryKey==='missing'?'بدون دسته فعلی / محصول حذف‌شده':String(r.category_name||`دسته ${r.category_id}`);
     const families=Array.isArray(r.variant_families)?r.variant_families.filter(f=>Number.isSafeInteger(Number(f.id))&&Number(f.id)>0):[];
     const family= families.length===1?families[0]:null;
     const familyKey=family?`f:${family.id}`:families.length>1?'multiple':'ungrouped';
     const familyName=family?String(family.name||`خانواده ${family.id}`):families.length>1?'چند خانواده (بدون تکرار فروش)':'بدون خانواده';
     if(!categories.has(categoryKey))categories.set(categoryKey,{name:categoryName,families:new Map()});
     const cat=categories.get(categoryKey);
     if(!cat.families.has(familyKey))cat.families.set(familyKey,{name:familyName,rows:[]});
     cat.families.get(familyKey).rows.push(r);
   }
   const sumSafe=(rows,key)=>{let total=0;for(const r of rows){const n=reportInteger(r[key]);if(n===null||!Number.isSafeInteger(total+n))return null;total+=n;}return total};
   const summaryAmount=(rows)=>{const total=sumSafe(rows,'net_sales');return total===null?'مبلغ نامشخص':displayMoney(total)};
   for(const cat of categories.values()){
     const entries=[...cat.families.values()].flatMap(g=>g.rows);
     const outer=el('details','sc-item-sales-category');
     outer.append(el('summary','',`${cat.name} · ${L.integer(entries.length)} کالا · ${summaryAmount(entries)}`));
     for(const group of cat.families.values()){
       const details=el('details','sc-item-sales-family');
       details.append(el('summary','',`${group.name} · ${L.integer(group.rows.length)} کالا · ${summaryAmount(group.rows)}`));
       const list=el('ul','sc-item-sales-family-items');
       for(const row of group.rows){
         const name=String(row.name||`محصول ${row.item_id}`);
         const families=Array.isArray(row.variant_families)?row.variant_families:[];
         const extra=families.length>1?` · ${families.map(f=>String(f.name||'')).join('، ')}`:'';
         list.append(el('li','',`${name}${extra} · ${L.number(row.quantity??0)} عدد · ${reportInteger(row.net_sales)===null?'مبلغ نامشخص':displayMoney(row.net_sales)}`));
       }
       details.append(list);outer.append(details);
     }
     rootNode.append(outer);
   }
   return rootNode;
 }
 function renderItemSaleRows(report){
   const t=document.createElement('table');t.className='sc-item-sales-table';t.innerHTML='<thead><tr><th>محصول</th><th>تعداد خالص</th><th>تخفیف</th><th>فروش خالص</th></tr></thead><tbody></tbody>';
   const columns=['محصول','تعداد خالص','تخفیف','فروش خالص'];
   const safeCount=v=>{const n=reportInteger(v);return n===null?'—':L.number(n)};
   const safeAmount=v=>{const n=reportInteger(v);return n===null?'مبلغ نامشخص':displayMoney(n)};
   for(const row of report.rows||[]){const tr=document.createElement('tr');const values=[String(row.name||`محصول ${row.item_id}`),safeCount(row.quantity),safeAmount(row.discount),safeAmount(row.net_sales)];for(let i=0;i<values.length;i++){const td=document.createElement('td');td.textContent=values[i];td.dataset.label=columns[i];
    if(i===0){
      const historicCategories=Array.isArray(row.historical_categories)?row.historical_categories:[];
      const historicVariants=Array.isArray(row.historical_variants)?row.historical_variants:[];
      if(historicCategories.length||historicVariants.length){
        const detail=el('div','sc-item-sales-identity');
        detail.append(el('strong','',String(row.name||`محصول ${row.item_id}`)));
        if(historicCategories.length){
          const snapshots=historicCategories.map(cat=>{const q=String(cat.snapshot_quality||'unknown'),name=q==='unknown'?'دسته نامشخص':String(cat.category_name||'دسته نامشخص');return name+(q==='exact_order'?' (ثبت‌شده هنگام سفارش)':q==='migrated_current'?' (بازسازی‌شده؛ غیرقطعی)':' (تاریخچه ناقص)')});
          detail.append(el('small','sc-muted',`دسته تاریخی: ${snapshots.join('؛ ')}`));
        }
        if(historicVariants.length){
          const snapshots=historicVariants.map(variant=>{
            const q=String(variant.snapshot_quality||'unknown');
            if(q==='not_applicable')return 'بدون واریانت در زمان سفارش';
            if(q==='unknown')return 'خانواده / واریانت تاریخی نامشخص';
            const label=`${String(variant.family_name||'خانواده نامشخص')} / ${String(variant.variant_label||'واریانت نامشخص')}`;
            return label+(q==='exact_order'?' (ثبت‌شده هنگام سفارش)':' (بازسازی‌شده؛ غیرقطعی)');
          });
          detail.append(el('small','sc-muted',`خانواده و واریانت تاریخی: ${snapshots.join('؛ ')}`));
        }
        td.replaceChildren(detail);
      }
    }
    tr.append(td)}t.tBodies[0].append(tr)}
   const total=document.createElement('div');total.className='sc-item-sales-total';total.textContent=`جمع ${report.group?.name||'محصولات انتخابی'}: ${safeCount(report.totals?.quantity)} عدد · ${safeAmount(report.totals?.net_sales)}`;
   const hierarchy=renderItemSaleHierarchy(report);
   if(hierarchy)out.replaceChildren(hierarchy,t,total);else out.replaceChildren(t,total);
 }

 const htmlSafe=v=>String(v??'').replaceAll('&','&amp;').replaceAll('<','&lt;').replaceAll('>','&gt;').replaceAll('"','&quot;');
 function statusText(msg,error=false){info.textContent=msg;info.className='sc-alert '+(error?'sc-alert--warning':'sc-alert--info')}
 function display(){reportToken++;resetComparison();selected.replaceChildren();for(const item of items.values()){
   const b=document.createElement('button');b.type='button';b.className='sc-button sc-button--secondary sc-item-sales-chip';b.textContent=`${item.name} ×`;b.title='حذف از انتخاب';b.addEventListener('click',()=>{items.delete(item.id);display()});selected.append(b);
 }run.disabled=!items.size;exportButton.disabled=true;exportButton.setAttribute('aria-disabled','true');currentReport=null;out.replaceChildren();}
 root.addEventListener('sokna:report-view-capture',e=>{
   e.detail.items=[...items.values()].map(v=>({id:v.id,name:v.name}));
   const filters=e.detail.filters||{};
   if(Number(category?.value||0)>0)filters.category_id=Number(category.value);
   if(Number(family?.value||0)>0)filters.family_id=Number(family.value);
   if(keyword?.value?.trim())filters.keyword=keyword.value.trim();
   // Only the last successfully executed, still-current scope may auto-run.
   const action=lastScope?.get('action'),form=$('[data-report-form]');
   const sameRange=lastScope&&lastScope.get('from')===form.elements.from.value&&lastScope.get('to')===form.elements.to.value;
   filters.item_sales_mode=sameRange?({item_sales:'individual',item_sales_group:lastScope.get('group_type')==='family'?'family':'category',item_sales_keyword:'keyword'}[action]||'none'):'none';
   // Preferences contain filter choices, never cached financial data.
   e.detail.filters=filters;
 });
 root.addEventListener('sokna:report-view-restore',async e=>{
   invalidateSales();
   clearTimeout(lookupTimer);++searchToken;input.value='';opts.replaceChildren();
   items.clear();for(const item of e.detail?.items||[]){const id=Number(item.id),name=String(item.name||'');if(Number.isSafeInteger(id)&&id>0&&name.trim()&&items.size<30)items.set(id,{id,name})}display();
   const restoreToken=reportToken,filters=e.detail?.filters||{};
   if(keyword){keyword.value=String(filters.keyword||'');keywordRun.disabled=keyword.value.trim().length<2;}
   await groupLoad;
   // An older asynchronous restore must not replace a more recent selection.
   if(restoreToken!==reportToken)return;
   if(category&&filters.category_id&&[...category.options].some(o=>o.value===String(filters.category_id))){category.value=String(filters.category_id);updateGroups();}
   else if(category){category.value='';updateGroups();}
   if(family){family.value=filters.family_id&&[...family.options].some(o=>o.value===String(filters.family_id))?String(filters.family_id):'';}
   if(reportSectionKey!=='item-sales')return;
   const mode=filters.item_sales_mode||'none';
   if(mode==='individual'&&items.size){run.click();return;}
   if(mode==='keyword'&&keyword?.value?.trim().length>=2&&keywordRun){keywordRun.click();return;}
   if(mode==='category'&&category?.value&&!category.disabled&&groupRun){if(family)family.value='';groupRun.click();return;}
   if(mode==='family'&&category?.value&&!category.disabled&&family?.value&&groupRun){groupRun.click();return;}
   // Legacy or unavailable scopes must never silently become another report.
   statusText(mode==='none'?'انتخاب‌های نما بازیابی شد؛ نوع گزارش را انتخاب و اجرا کنید.':'محدوده گزارش ذخیره‌شده در دسترس نیست؛ انتخاب‌ها را بررسی کنید.',mode!=='none');
 });
 input.addEventListener('input',()=>{clearTimeout(lookupTimer);const token=++searchToken;opts.replaceChildren();const q=input.value.trim();if(!q)return;lookupTimer=setTimeout(async()=>{
    try{const j=await request(new URLSearchParams({action:'item_lookup',q}),{emitMeta:false});if(token!==searchToken)return;
      opts.replaceChildren();const found=(j.items||[]).filter(r=>!items.has(Number(r.id)));
      if(!found.length){opts.textContent='محصول دیگری مطابق جست‌وجو پیدا نشد.';return;}
      for(const item of found){const button=document.createElement('button');button.type='button';button.className='sc-item-sales-option';button.textContent=item.name+(item.item_code?' · '+item.item_code:'');button.addEventListener('click',()=>{if(items.size>=30){statusText('حداکثر ۳۰ محصول قابل انتخاب است.',true);return;}items.set(Number(item.id),{id:Number(item.id),name:String(item.name)});display();button.remove()});opts.append(button)}
    }catch(e){if(token===searchToken)statusText(e.message||'جست‌وجو انجام نشد.',true)}
   },230);
 });
 run.addEventListener('click',async()=>{if(!items.size)return;const token=++reportToken;resetComparison('در حال دریافت گزارش محصولات انتخابی…');run.disabled=true;statusText('در حال دریافت فروش ثبت‌شده…');out.replaceChildren();
   const form=$('[data-report-form]');const q=new URLSearchParams({action:'item_sales',from:form.elements.from.value,to:form.elements.to.value,ids:[...items.keys()].join(',')});
   try{const j=await request(q,{emitMeta:false});if(token!==reportToken)return;const report=j.item_sales||{};currentReport=report;
     renderItemSaleRows(report);rememberReportScope(q);statusText('فقط اقلام ثبت‌شده در اسناد تسویه و برگشت شمرده شده‌اند؛ سفارش بازِ پرداخت‌نشده لحاظ نمی‌شود.');exportButton.disabled=false;exportButton.setAttribute('aria-disabled','false');
   }catch(e){if(token===reportToken)statusText(e.message||'گزارش آماده نشد.',true)}finally{if(token===reportToken)run.disabled=!items.size}
 });

 // Named analytical groups: immutable IDs, per-account server persistence.
 // Financial figures are never cached in user preferences.
 function setupAnalyticalGroups(){
   const list=$('[data-analytic-group-list]'),name=$('[data-analytic-group-name]'),save=$('[data-analytic-group-save]'),execute=$('[data-analytic-group-run]'),remove=$('[data-analytic-group-delete]'),feedback=$('[data-analytic-group-status]');
   if(!list||!name||!save||!execute||!remove||!feedback)return;
   let cfg=window.__SOKNA_UI_PREFERENCES__;
   if(!cfg){try{cfg=JSON.parse(document.getElementById('sokna-ui-preferences-config')?.textContent||'{}')}catch{cfg={}}}
   if(!cfg?.endpoint){list.closest('[data-analytic-groups]').hidden=true;return;}
   let named=[],busy=false;
   const note=(s,invalid=false)=>{feedback.textContent=s;feedback.classList.toggle('sc-text-danger',invalid)};
   const draw=(picked='')=>{list.replaceChildren(new Option('انتخاب گروه…',''));for(const group of named)list.append(new Option(group.name,group.name));list.value=named.some(x=>x.name===picked)?picked:'';execute.disabled=busy||!list.value;remove.disabled=busy||!list.value};
   const lock=v=>{busy=v;save.disabled=v;list.disabled=v;name.disabled=v;draw(list.value)};
   const load=async()=>{
     const response=await fetch(cfg.endpoint,{credentials:'same-origin',cache:'no-store',headers:{Accept:'application/json'}});
     if(!response.ok)throw new Error('دریافت گروه‌های تحلیلی از سرور انجام نشد.');
     const result=await response.json();if(!result?.success||result.preferences?.analytic_groups!==undefined&&!Array.isArray(result.preferences.analytic_groups))throw new Error('پاسخ گروه‌ها معتبر نیست.');
     return Array.isArray(result.preferences?.analytic_groups)?result.preferences.analytic_groups:[];
   };
   const persist=async groups=>{
     const body={preferences:{analytic_groups:groups}};if(cfg.csrf)body.csrf_token=cfg.csrf;
     const response=await fetch(cfg.endpoint,{method:'POST',credentials:'same-origin',cache:'no-store',headers:{'Content-Type':'application/json',Accept:'application/json'},body:JSON.stringify(body)});
     if(!response.ok)throw new Error('ذخیره گروه تحلیلی روی سرور انجام نشد.');
     const result=await response.json();if(!result?.success||!Array.isArray(result.preferences?.analytic_groups))throw new Error('سرور ذخیره گروه را تأیید نکرد.');
     named=result.preferences.analytic_groups;return named;
   };
   save.addEventListener('click',async()=>{
     if(busy)return;
     const label=name.value.trim().replace(/\s+/g,' ');
     if(!label||[...label].length>48){note('نام گروه باید بین ۱ تا ۴۸ نویسه باشد.',true);return;}
     if(!items.size){note('برای ساخت گروه ابتدا دست‌کم یک محصول را انتخاب کنید.',true);return;}
     lock(true);try{
       named=await load();const others=named.filter(g=>g.name!==label);
       if(others.length>=12)throw new Error('حداکثر ۱۲ گروه تحلیلی قابل ذخیره است؛ یک گروه قبلی را حذف کنید.');
       await persist([...others,{name:label,items:[...items.values()].map(x=>({id:x.id,name:x.name}))}]);
       if(!named.some(g=>g.name===label))throw new Error('نام گروه روی سرور پذیرفته نشد.');
       draw(label);note('گروه تحلیلی به‌طور مستقل از دسته منو روی سرور ذخیره شد.');
     }catch(error){note(error.message||'ذخیره گروه انجام نشد.',true)}finally{lock(false)}
   });
   remove.addEventListener('click',async()=>{
     if(busy||!list.value)return;
     const label=list.value;lock(true);try{
       named=await load();if(!named.some(g=>g.name===label))throw new Error('گروه انتخاب‌شده در سرور پیدا نشد.');
       await persist(named.filter(g=>g.name!==label));if(named.some(g=>g.name===label))throw new Error('سرور حذف گروه را ثبت نکرد.');
       draw('');name.value='';note('گروه تحلیلی حذف شد؛ محصولات منو و اسناد مالی دست‌نخورده‌اند.');
     }catch(error){note(error.message||'حذف گروه انجام نشد.',true)}finally{lock(false)}
   });
   list.addEventListener('change',()=>{const g=named.find(x=>x.name===list.value);name.value=g?.name||'';draw(list.value)});
   execute.addEventListener('click',async()=>{
     if(busy||!list.value)return;
     const label=list.value;lock(true);try{
       named=await load();const group=named.find(g=>g.name===label);
       if(!group||!Array.isArray(group.items)||!group.items.length)throw new Error('گروه ذخیره‌شده قابل بازیابی نیست.');
       items.clear();for(const item of group.items){const id=Number(item.id);if(Number.isSafeInteger(id)&&id>0&&items.size<30)items.set(id,{id,name:String(item.name||`محصول ${id}`)});}
       if(!items.size)throw new Error('این گروه هیچ شناسه محصول معتبری ندارد.');
       if(category){category.value='';updateGroups()}if(keyword){keyword.value='';if(keywordRun)keywordRun.disabled=true}
       display();
       const form=$('[data-report-form]'),q=new URLSearchParams({action:'item_sales',from:form.elements.from.value,to:form.elements.to.value,ids:[...items.keys()].join(',')});
       const token=++reportToken;resetComparison('در حال دریافت فروش تازه گروه…');run.disabled=true;statusText('در حال محاسبه فروش محصولات گروه تحلیلی…');
       const result=await request(q,{emitMeta:false});if(token!==reportToken)return;
       const report=result.item_sales||{};report.group={type:'personal_analytic',name:label,count:items.size};
       currentReport=report;renderItemSaleRows(report);rememberReportScope(q);exportButton.disabled=false;exportButton.setAttribute('aria-disabled','false');
       statusText(`فروش گروه «${label}» از اسناد تسویه و برگشت محاسبه شد؛ عضویت این گروه مستقل از دسته منوست.`);
       note('گروه بارگذاری شد؛ نتیجه از API مالی تازه خوانده شد.');
     }catch(error){note(error.message||'بازیابی گروه انجام نشد.',true)}finally{run.disabled=!items.size;lock(false)}
   });
   load().then(rows=>{named=rows;draw('')}).catch(error=>note(error.message||'دریافت گروه‌ها انجام نشد.',true));
 }
 setupAnalyticalGroups();
 const rangeForm=$('[data-report-form]');
 const invalidateSales=()=>{resetComparison('بازه اصلی تغییر کرده است؛ گزارش را دوباره دریافت کنید.');reportToken++;currentReport=null;out.replaceChildren();exportButton.disabled=true;exportButton.setAttribute('aria-disabled','true');statusText('بازه تغییر کرده است؛ برای مشاهده فروش جدید دوباره دکمه گزارش را بزنید.');};rangeForm?.addEventListener('input',invalidateSales);rangeForm?.addEventListener('change',invalidateSales);root.addEventListener('sokna:report-range-invalidated',invalidateSales);
 exportButton.addEventListener('click',()=>{if(!currentReport)return;const csv=[['کد','محصول','تعداد خالص','تخفیف تومان','فروش خالص تومان'],...(currentReport.rows||[]).map(r=>[r.item_id,r.name,r.quantity,r.discount,r.net_sales])].map(row=>row.map(reportCsvCell).join(',')).join('\r\n');const blob=new Blob(['\ufeff'+csv],{type:'text/csv;charset=utf-8'});const url=URL.createObjectURL(blob);const a=document.createElement('a');a.href=url;a.download=currentReport.group?'sokna-group-item-sales.csv':'sokna-selected-item-sales.csv';a.click();setTimeout(()=>URL.revokeObjectURL(url),1000)});
}
function reportCsvCell(value){
 let text=String(value??'');
 // Quoting is not enough: Excel/LibreOffice can evaluate spreadsheet formulas
 // embedded in user-defined product names or imported catalog data.
 const numeric=typeof value==='number'&&Number.isSafeInteger(value)||/^-?\d+(?:\.\d+)?$/.test(text.trim());
 if(!numeric&&/^[\uFEFF\s]*[=+\-@]/u.test(text))text="'"+text;
 return '"'+text.replaceAll('"','""')+'"';
}
function renderTop(rows){
 const box=$('[data-top]'),pager=$('[data-top-pager]');if(!box)return;box.replaceChildren();if(pager){pager.replaceChildren();pager.hidden=true;}
 const all=Array.isArray(rows)?rows:[];if(!all.length){box.append(el('div','sc-empty','در این بازه آیتمی برای رتبه‌بندی وجود ندارد.'));return;}
 const pageSize=20;let page=1;const max=Math.max(1,...all.map(r=>Math.abs(reportNumber(r,'net_sales')??0)));
 const duplicateNames=new Map();all.forEach(r=>{const name=String(r.item_name||'');duplicateNames.set(name,(duplicateNames.get(name)||0)+1)});
 const draw=()=>{
  box.replaceChildren();const start=(page-1)*pageSize,visible=all.slice(start,start+pageSize);
  visible.forEach((r,offset)=>{const amount=reportNumber(r,'net_sales'),quantity=reportNumber(r,'quantity'),row=el('div','sc-report-rank-row'),rank=el('span','sc-report-rank-row__rank',L.integer(start+offset+1)),copy=el('div'),bar=el('div','sc-report-rank-row__bar'),fill=el('span'),val=el('div','sc-report-rank-row__value sc-number');
   const disambiguation=duplicateNames.get(String(r.item_name||''))>1?(reportCount(r,'item_id')!==null?' · شناسه '+L.integer(r.item_id):' · شناسهٔ قدیمی نامشخص'):'';
   copy.append(el('strong','',r.item_name),el('small','sc-muted',(quantity===null?'تعداد نامشخص':L.number(quantity)+' عدد')+disambiguation));fill.style.inlineSize=(amount===null?0:Math.min(100,Math.max(0,Math.abs(amount)/max*100)))+'%';
   if(amount===null)row.classList.add('is-missing');else if(amount<0){row.classList.add('is-negative');fill.style.background='var(--sc-danger, #b13a3a)'}
   bar.append(fill);val.textContent=amount===null?'مبلغ نامشخص':displayMoney(amount);row.append(rank,copy,val,bar);box.append(row);
  });
  if(!pager)return;pager.replaceChildren();const pages=Math.ceil(all.length/pageSize);if(pages<=1){pager.hidden=true;return;}pager.hidden=false;
  pager.append(el('span','sc-muted','نمایش '+L.integer(start+1)+' تا '+L.integer(Math.min(start+pageSize,all.length))+' از '+L.integer(all.length)+' قلم · صفحه '+L.integer(page)+' از '+L.integer(pages)));
  const previous=el('button','sc-button sc-button--secondary','قبلی');previous.type='button';previous.disabled=page<=1;previous.addEventListener('click',()=>{page=Math.max(1,page-1);draw()});
  const next=el('button','sc-button sc-button--secondary','بعدی');next.type='button';next.disabled=page>=pages;next.addEventListener('click',()=>{page=Math.min(pages,page+1);draw()});pager.append(previous,next);
 };draw();
}
function compactStat(label,value,help=''){const e=el('article','sc-report-compact-stat');e.append(el('span','',label),el('strong','sc-number',value));if(help)e.append(el('small','sc-muted',help));return e}
function renderOrderMix(s){const box=$('[data-order-mix]');box.replaceChildren(compactStat('سفارش مهمان',L.integer(s.guest_orders||0)),compactStat('سفارش پرسنل',L.integer(s.staff_orders||0)),compactStat('سفارش لغوشده',L.integer(s.cancelled_orders||0)),compactStat('فراخوان گارسون',L.integer(s.waiter_calls||0),`${L.integer(s.completed_waiter_calls||0)} تکمیل‌شده`))}
function destinationLabel(v){return v==='direct'?'پرداخت مستقیم':v==='subscriber'?'حساب مشتری':v==='accommodation'?'حساب اقامتگاه':String(v||'نامشخص')}
function renderDestinations(rows){const box=$('[data-destinations]');box.replaceChildren();if(!rows?.length){box.append(el('div','sc-empty','در این بازه سند تسویه‌ای برای تفکیک مقصد وجود ندارد.'));return}
 (rows||[]).forEach(r=>{const count=reportCount(r,'settlement_count'),row=el('article','sc-report-destination-row'),copy=el('div');copy.append(el('strong','',destinationLabel(r.destination)),el('small','sc-muted',count===null?'تعداد اسناد نامشخص':`${L.integer(count)} سند`));row.append(copy,el('strong','sc-number',reportMoney(r,'net_sales')));box.append(row)})}
function tenderLabel(type){return type==='cash'?'نقدی':type==='pos'?'کارتخوان':type==='bank_transfer'?'کارت‌به‌کارت':String(type||'—')}
function renderTenderAxis(selector,rows,civil=false){
 const box=$(selector);box.replaceChildren();const available=Array.isArray(rows);
 const map=new Map();
 if(available)rows.forEach(r=>{
  const type=String(r.type||'');if(!['cash','pos','bank_transfer'].includes(type))return;
  if(!map.has(type))map.set(type,{net_amount:0,document_count:0});
  const previous=map.get(type),amount=reportNumber(r,'net_amount'),count=reportCount(r,'document_count');
  previous.net_amount=previous.net_amount===null||amount===null||!Number.isSafeInteger(previous.net_amount+amount)?null:previous.net_amount+amount;
  previous.document_count=previous.document_count===null||count===null||!Number.isSafeInteger(previous.document_count+count)?null:previous.document_count+count;
 });
 ['cash','pos','bank_transfer'].forEach(type=>{
  // Missing report payload is unknown, whereas an absent method in a valid
  // zero-transaction result is a real zero. Never silently convert null to 0.
  const r=available?(map.get(type)||{net_amount:0,document_count:0}):null;
  const card=el('article','sc-report-tender-total'+(type==='pos'&&civil?' is-bank-anchor':'')),copy=el('div');
  const count=r?reportCount(r,'document_count'):null;
  copy.append(el('span','',tenderLabel(type)),el('small','sc-muted',type==='pos'&&civil?'مبنای تطبیق واریز کارتخوان':(count===null?'تعداد سند نامشخص':`${L.integer(count)} تخصیص سند`)));
  card.append(copy,el('strong','sc-number',r?reportMoney(r,'net_amount'):'—'));box.append(card);
 });
}
function renderTenderBreakdown(selector,rows,keyOf,labelOf){
 const box=$(selector);box.replaceChildren();
 if(!Array.isArray(rows)){box.append(el('div','sc-report-cross-day__empty','اطلاعات روش پرداخت در این بازه کامل نیست.'));return}
 const groups=new Map();
 rows.forEach(r=>{
  const key=keyOf(r),type=String(r.type||'');
  if(!groups.has(key))groups.set(key,{sample:r,amounts:{cash:0,pos:0,bank_transfer:0}});
  const sums=groups.get(key).amounts;if(!Object.prototype.hasOwnProperty.call(sums,type))return;
  const amount=reportNumber(r,'net_amount'),previous=sums[type];
  // Duplicate partitions must be aggregated rather than last-row-wins.
  // Missing/overflowing ledger values must remain visibly unknown.
  sums[type]=amount===null||previous===null||!Number.isSafeInteger(previous+amount)?null:previous+amount;
 });
 if(!groups.size){box.append(el('div','sc-report-cross-day__empty','داده‌ای در این بازه ثبت نشده است.'));return}
 for(const g of groups.values()){
  const row=el('div','sc-report-tender-breakdown-row'),copy=el('div');copy.append(el('strong','',labelOf(g.sample)));
  const amounts=el('div','sc-report-tender-breakdown-row__amounts');
  ['cash','pos','bank_transfer'].forEach(type=>{const x=el('span');x.append(el('small','sc-muted',tenderLabel(type)),el('b','sc-number',g.amounts[type]===null?'—':displayMoney(g.amounts[type])));amounts.append(x)});
  row.append(copy,amounts);box.append(row);
 }
}
function durationText(seconds,samples=1){const n=Math.max(0,Math.round(Number(seconds||0)));if(!samples)return '—';if(n<60)return `${L.integer(n)} ثانیه`;if(n<3600){const m=Math.floor(n/60),r=n%60;return `${L.integer(m)} دقیقه${r?` و ${L.integer(r)} ثانیه`:''}`}const h=Math.floor(n/3600),m=Math.floor((n%3600)/60);return `${L.integer(h)} ساعت${m?` و ${L.integer(m)} دقیقه`:''}`}
function orderStatusLabel(v){return v==='pending_approval'?'در انتظار تأیید':v==='new'?'جدید':v==='accounted'?'تأیید و ثبت':v==='completed'?'تکمیل‌شده':v==='cancelled'?'لغوشده':String(v||'نامشخص')}
function serviceMetric(label,value,help){const e=el('article','sc-report-service-metric');e.append(el('span','',label),el('strong','sc-number',value),el('small','sc-muted',help));return e}
function renderOperations(o){o=o||{};const orders=o.orders||{},sessions=o.sessions||{},waiter=o.waiter||{},metrics=$('[data-service-metrics]');metrics.replaceChildren(serviceMetric('پذیرش سفارش مهمان',durationText(orders.avg_guest_accept_seconds,orders.acceptance_samples),`${L.integer(orders.acceptance_samples||0)} سفارش با زمان پذیرش · ${L.integer(orders.guest_non_cancelled||0)} مهمان غیرلغوشده`),serviceMetric('مدت نشست میز',durationText(sessions.avg_duration_seconds,sessions.duration_samples),`${L.integer(sessions.duration_samples||0)} نشست بسته قابل‌محاسبه · ${L.integer(sessions.open||0)} نشست باز`),serviceMetric('پاسخ فراخوان',durationText(waiter.avg_response_seconds,waiter.response_samples),`${L.integer(waiter.response_samples||0)} فراخوان دارای زمان پذیرش از ${L.integer(waiter.total||0)}`),serviceMetric('تکمیل فراخوان',durationText(waiter.avg_completion_seconds,waiter.completion_samples),`${L.integer(waiter.completion_samples||0)} تکمیل دارای زمان معتبر · ${L.integer(waiter.cancelled||0)} لغوشده`));const statuses=$('[data-order-statuses]');statuses.replaceChildren();const statusRows=orders.statuses||[];if(!statusRows.length)statuses.append(el('div','sc-empty','در این بازه سفارشی ثبت نشده است.'));else statusRows.forEach(r=>{const row=el('div','sc-report-status-row');row.append(el('span','',orderStatusLabel(r.status)),el('strong','sc-number',L.integer(r.count||0)));statuses.append(row)});const shifts=$('[data-operation-shifts]');shifts.replaceChildren();const shiftRows=o.shifts||[];if(!shiftRows.length){shifts.append(el('div','sc-empty','داده شیفتی در این بازه ثبت نشده است.'));return}shiftRows.forEach(r=>{const row=el('article','sc-report-operation-shift'),head=el('div','sc-report-operation-shift__head'),stats=el('div','sc-report-operation-shift__stats');head.append(el('strong','',`${L.date(r.date)} · ${r.shift_label||'خارج از شیفت'}`));stats.append(compactStat('سفارش',L.integer(r.orders||0),`${L.integer(r.guest_orders||0)} مهمان · ${L.integer(r.staff_orders||0)} پرسنل`),compactStat('لغو',L.integer(r.cancelled_orders||0)),compactStat('نشست میز',L.integer(r.sessions||0),`${L.integer(r.closed_sessions||0)} بسته`),compactStat('فراخوان',L.integer(r.waiter_calls||0),`${L.integer(r.completed_waiter_calls||0)} تکمیل`));row.append(head,stats);shifts.append(row)})}
let purchasePriceData={summary:{},rows:[],items:[],categories:[],suppliers:[]};
function purchaseNumber(value){return (typeof value==='number'||(typeof value==='string'&&value.trim()!==''))&&Number.isFinite(Number(value))?Number(value):null}
function purchasePriceCost(value,baseUnit){const n=purchaseNumber(value);if(n===null||!['g','ml','count'].includes(baseUnit))return '—';const mult=['g','ml'].includes(baseUnit)?1000:1,unit=baseUnit==='g'?'کیلوگرم':baseUnit==='ml'?'لیتر':'عدد';return `${displayMoney(Math.round(n*mult))} / ${unit}`}
function purchasePricePct(value){const n=purchaseNumber(value);if(n===null)return '—';return `${n>=0?'+':''}${L.number(n,{maximumFractionDigits:1})}٪`}
function purchaseDateCompare(a,b){return String(b.purchase_occurred_at).localeCompare(String(a.purchase_occurred_at))||Number(b.id)-Number(a.id)}
function filteredPurchaseEvents(rows,{item='',category='',supplier='',direction='',sort=''}){const result=rows.filter(r=>(!item||String(r.inventory_item_id)===item)&&(!category||String(r.category_key||'')===category)&&(!supplier||String(r.supplier||'').trim()===supplier)&&(!direction||String(r.direction)===direction));const percent=r=>{const n=purchaseNumber(r.delta_last_percent)??purchaseNumber(r.delta_average_percent);return n===null?null:Math.abs(n)},impact=r=>{const n=[purchaseNumber(r.impact_vs_last),purchaseNumber(r.impact_vs_average)].filter(v=>v!==null);return n.length?Math.max(...n.map(Math.abs)):null};if(sort!=='percent'&&sort!=='impact')return result.sort(purchaseDateCompare);const value=sort==='percent'?percent:impact;return result.map(row=>({row,value:value(row)})).sort((a,b)=>{const x=a.value,y=b.value;return x===null?(y===null?purchaseDateCompare(a.row,b.row):1):y===null?-1:y-x||purchaseDateCompare(a.row,b.row)}).map(entry=>entry.row)}
function purchaseImpactSummary(rows){const values=rows.map(r=>purchaseNumber(r.impact_vs_last)).filter(v=>v!==null);return {covered:values.length,total:values.length?values.reduce((a,b)=>a+b,0):null};}
function keepPurchaseSelection(field,prior){if(prior&&!Array.from(field.options).some(o=>o.value===prior))field.append(new Option(prior+' · خارج از بازه فعلی',prior));field.value=prior;}
function renderPurchasePriceChanges(data,refreshOptions=true){purchasePriceData=data;const form=$('[data-purchase-price-filters]'),body=$('[data-purchase-price-rows]'),summary=$('[data-purchase-price-summary]'),stats=$('[data-purchase-price-item-stats]');if(!form||!body||!summary||!stats)return;const itemField=field(form,'inventory_item_id'),categoryField=field(form,'category'),supplierField=field(form,'supplier'),directionField=field(form,'direction'),sortField=field(form,'sort');if(!itemField||!categoryField||!supplierField||!directionField||!sortField)throw new Error('purchase_price_filter_contract');if(!Array.isArray(data?.rows)||!Array.isArray(data?.items)||!Array.isArray(data?.categories)||!Array.isArray(data?.suppliers)){summary.replaceChildren();stats.replaceChildren();body.replaceChildren();const row=el('tr'),cell=el('td','sc-empty','اطلاعات تغییر قیمت خرید در دسترس نیست.');cell.colSpan=7;row.append(cell);body.append(row);for(const f of [itemField,categoryField,supplierField,directionField,sortField])f.disabled=true;return}for(const f of [itemField,categoryField,supplierField,directionField,sortField])f.disabled=false;const rows=data.rows;if(refreshOptions){const itemCurrent=itemField.value,categoryCurrent=categoryField.value,supplierCurrent=supplierField.value;itemField.replaceChildren(new Option('همه کالاها',''));(purchasePriceData.items||[]).forEach(x=>itemField.append(new Option(x.item_name,String(x.inventory_item_id))));categoryField.replaceChildren(new Option('همه دسته‌ها',''));(purchasePriceData.categories||[]).forEach(x=>categoryField.append(new Option(x.category_name,String(x.category_key))));supplierField.replaceChildren(new Option('همه تأمین‌کننده‌ها',''));(purchasePriceData.suppliers||[]).forEach(x=>supplierField.append(new Option(x,x)));keepPurchaseSelection(itemField,itemCurrent);keepPurchaseSelection(categoryField,categoryCurrent);keepPurchaseSelection(supplierField,supplierCurrent)}
const filtered=filteredPurchaseEvents(rows,{item:itemField.value,category:categoryField.value,supplier:supplierField.value,direction:directionField.value,sort:sortField.value});const increases=filtered.filter(r=>r.direction==='increase').length,decreases=filtered.filter(r=>r.direction==='decrease').length,notified=filtered.filter(r=>['standard','high'].includes(r.notification_level)).length,impact= purchaseImpactSummary(filtered);summary.replaceChildren(serviceMetric('رخداد قیمت',L.integer(filtered.length),`${L.integer(increases)} افزایش · ${L.integer(decreases)} کاهش`),serviceMetric('اعلان‌شده',L.integer(notified),'تغییرهای عبورکرده از آستانه'),serviceMetric('اثر پوشش‌دار نسبت به خرید قبلی',impact.total===null?'—':displayMoney(impact.total),`${L.integer(impact.covered)} رخداد دارای مبنای مقایسه از ${L.integer(filtered.length)} رخداد این فیلتر`));
body.replaceChildren();const td=(tr,label,text)=>{const c=document.createElement('td');c.dataset.label=label;c.textContent=String(text??'—');tr.append(c);return c};if(!filtered.length){const tr=document.createElement('tr'),c=document.createElement('td');c.colSpan=7;c.className='sc-empty';c.textContent='در این بازه و فیلتر، تغییر قیمت ثبت‌شده‌ای وجود ندارد.';tr.append(c);body.append(tr)}else filtered.forEach(r=>{const tr=document.createElement('tr');if(new URLSearchParams(location.search).get('purchase_price_event')===String(r.id))tr.classList.add('sc-command-target');td(tr,'زمان',L.dateTime?L.dateTime(r.purchase_occurred_at):String(r.purchase_occurred_at));const item=td(tr,'کالا',r.item_name);if(r.supplier)item.textContent+=` · ${r.supplier}`;td(tr,'قیمت جدید',purchasePriceCost(r.normalized_unit_cost,r.base_unit));td(tr,'نسبت به خرید قبلی',r.last_unit_cost===null?'مبنای قبلی ندارد':`${purchasePricePct(r.delta_last_percent)} · ${purchasePriceCost(r.last_unit_cost,r.base_unit)}`);td(tr,'نسبت به میانگین',r.weighted_average_before===null?'میانگین قبلی ندارد':`${purchasePricePct(r.delta_average_percent)} · ${purchasePriceCost(r.weighted_average_before,r.base_unit)}`);td(tr,'اثر ریالی',purchaseNumber(r.impact_vs_last)===null?'—':displayMoney(Number(r.impact_vs_last)));const receipt=document.createElement('td');receipt.dataset.label='رسید';const a=document.createElement('a');a.className='sc-button sc-button--ghost';a.href=new URL(`operations/?workflow=receive&receipt_id=${encodeURIComponent(r.receipt_id)}#receipt-${encodeURIComponent(r.receipt_id)}`,document.baseURI).href;a.textContent=`رسید #${L.integer(r.receipt_id)}`;receipt.append(a);tr.append(receipt);body.append(tr)});
stats.replaceChildren();const byItem=new Map();for(const r of [...filtered].sort((a,b)=>String(b.purchase_occurred_at).localeCompare(String(a.purchase_occurred_at))||Number(b.id)-Number(a.id))){const id=Number(r.inventory_item_id),cost=purchaseNumber(r.normalized_unit_cost);if(cost===null||!['g','ml','count'].includes(r.base_unit))continue;const key=id+':'+r.base_unit;let x=byItem.get(key);if(!x){x={inventory_item_id:id,item_name:r.item_name,base_unit:r.base_unit,events:0,latest_unit_cost:cost,min_unit_cost:cost,max_unit_cost:cost,oldest_unit_cost:cost};byItem.set(key,x)}x.events++;x.oldest_unit_cost=cost;x.min_unit_cost=Math.min(x.min_unit_cost,cost);x.max_unit_cost=Math.max(x.max_unit_cost,cost)}let itemStats=[...byItem.values()].map(x=>({...x,range_change_percent:x.oldest_unit_cost>0?(x.latest_unit_cost-x.oldest_unit_cost)/x.oldest_unit_cost*100:null}));stats.append(el('p','sc-muted','خلاصه کالاها بر اساس ردیف‌های همین فیلتر (حداکثر ۸ کالا).'));itemStats.slice(0,8).forEach(x=>{const row=el('div','sc-report-status-row'),copy=el('div');copy.append(el('strong','',x.item_name),el('small','sc-muted',`${L.integer(x.events)} رخداد · بازه ${purchasePriceCost(x.min_unit_cost,x.base_unit)} تا ${purchasePriceCost(x.max_unit_cost,x.base_unit)} · روند بازه ${purchasePricePct(x.range_change_percent)}`));row.append(copy,el('strong','sc-number',purchasePriceCost(x.latest_unit_cost,x.base_unit)));stats.append(row)});const highlighted=body.querySelector('.sc-command-target');if(highlighted)requestAnimationFrame(()=>highlighted.scrollIntoView({block:'center'}))}
function renderInventory(i){i=i||{};const recipe=i.recipe_consumption||{},waste=i.waste||{},purchase=i.purchases||{},count=i.count_variance||{},stock=i.current_stock||{},ready=i.recipe_readiness||{},master=i.masterdata_readiness||{},supply=i.supply_status||{},ctx=i.count_context||{},recon=i.count_reconciliation||{},analysis=i.analysis_readiness||{},box=$('[data-inventory-metrics]');const money=v=>reportNumber({value:v},'value')===null?'—':displayMoney(v),covered=(v,total,known)=>{const n=reportNumber({value:total},'value'),k=reportNumber({value:known},'value');return n===null||k===null||(n>0&&k===0)?'—':money(v)};box.replaceChildren(serviceMetric('بهای مصرف پوشش‌دار',covered(recipe.covered_cost,recipe.movements,Number(recipe.known_samples||0)+Number(recipe.estimated_samples||0)),`${L.integer(recipe.exact_basis_samples||0)} نمونه با مبنای قطعی · ${L.integer(recipe.estimated_basis_samples||0)} نمونه برآوردی/طبقه‌بندی‌نشده`),serviceMetric('بهای ضایعات',covered(waste.covered_cost,waste.movements,Number(waste.known_samples||0)+Number(waste.estimated_samples||0)),`${L.integer(waste.movements||0)} رخداد · ${L.integer(waste.unknown_samples||0)} بدون هزینه`),serviceMetric('خرید تحویل‌شده',covered(purchase.recorded_spend,purchase.receipts,purchase.costed_receipts),`${L.integer(purchase.costed_receipts||0)} رسید هزینه‌دار از ${L.integer(purchase.receipts||0)} · اختلاف برنامه مانع ثبت نیست`),serviceMetric('ارزش خالص مغایرت شمارش',covered(count.net_value_delta,count.movements,Number(count.known_samples||0)+Number(count.estimated_samples||0)),`${L.integer(count.movements||0)} اصلاح · قدرمطلق ${covered(count.absolute_value_delta,count.movements,Number(count.known_samples||0)+Number(count.estimated_samples||0))}`),serviceMetric('ارزش پوشش‌دار موجودی فعلی',covered(stock.covered_value,stock.items,reportNumber(stock,'unknown_items')===null?null:Math.max(0,Number(stock.items)-Number(stock.unknown_items))),`${L.integer(stock.known_cost_percent||0)}٪ اقلام با هزینه قطعی · اطلاعات فعلی موجودی`),serviceMetric('آمادگی رسپی کاتالوگ',`${L.integer(ready.reviewed_coverage_percent||0)}٪`,`${L.integer(ready.reviewed_recipes||0)} بازبینی‌شده · ${L.integer(ready.partial_recipes||0)} ناقص · ${L.integer(ready.provisional_recipes||0)} موقت · ${L.integer(ready.without_recipe||0)} بدون رسپی`),serviceMetric('زمینه شمارش کامل',ctx.two_sided_full_count_context?'دو سوی بازه موجود':'ناکافی',`${L.integer(ctx.full_counts_in_range||0)} شمارش کامل داخل بازه`),serviceMetric('بهای مصرف بین دو شمارش',recon.status==='exact'||recon.status==='estimated'?money(recon.reconciled_cogs):recon.status==='incomplete'?'ناقص':'بدون لنگر',recon.status==='exact'?'مبنای قطعی':recon.status==='estimated'?'دارای برآورد ارزش موجودی':recon.status==='incomplete'?'هزینه نامعلوم در شمارش/خرید':'نیازمند دو شمارش کامل'));const coverage=$('[data-inventory-coverage]'),notes=[];if(Number(recipe.unknown_samples||0)>0)notes.push(`${L.integer(recipe.unknown_samples)} حرکت مصرف هزینه نامعلوم دارد و از بهای پوشش‌دار حذف شده است.`);if(Number(recipe.estimated_basis_samples||0)>0)notes.push(`${L.integer(recipe.estimated_basis_samples)} حرکت مصرف از نظر هزینه یا رسپی مبنای برآوردی دارد؛ این بخش «قطعی» نیست.`);if(Number(recipe.provisional_recipe_samples||0)>0)notes.push(`${L.integer(recipe.provisional_recipe_samples)} حرکت از رسپی نیازمند بازبینی آمده است.`);if(Number(recipe.estimated_quantity_samples||0)>0)notes.push(`${L.integer(recipe.estimated_quantity_samples)} حرکت مقدار رسپی برآوردی دارد.`);if(Number(recipe.incomplete_recipe_samples||0)>0)notes.push(`${L.integer(recipe.incomplete_recipe_samples)} حرکت از رسپی ناقص/نامشخص آمده و از حاشیه مشارکت کامل حذف می‌شود.`);if(Number(recipe.unclassified_provenance_samples||0)>0)notes.push(`${L.integer(recipe.unclassified_provenance_samples)} حرکت قدیمی اطلاعات منشأ دستور مصرف آن کامل نیست و قطعی طبقه‌بندی نمی‌شود.`);if(Number(waste.unknown_samples||0)>0)notes.push(`${L.integer(waste.unknown_samples)} رخداد ضایعات هزینه نامعلوم دارد.`);if(Number(purchase.missing_cost_receipts||0)>0)notes.push(`${L.integer(purchase.missing_cost_receipts)} رسید خرید بدون مبلغ ثبت شده است.`);const purchaseVariance=Number(purchase.over_plan_receipts||0)+Number(purchase.under_plan_receipts||0);if(purchaseVariance>0)notes.push(`${L.integer(purchaseVariance)} رسید خرید با مقدار برنامه متفاوت ثبت شده؛ این اختلاف طبق سیاست عملیات فقط ثبت/ممیزی می‌شود و مانع ثبت نیست.`);if(Number(count.unknown_samples||0)>0)notes.push(`${L.integer(count.unknown_samples)} مغایرت شمارش هزینه نامعلوم دارد.`);const balanceUnknown=Number(stock.unknown_items||0)+Number(stock.partial_items||0);if(balanceUnknown>0)notes.push(`${L.integer(balanceUnknown)} قلم موجودی فعلی پوشش هزینه کامل ندارد.`);if(Number(stock.negative_items||0)>0)notes.push(`${L.integer(stock.negative_items)} قلم موجودی سیستمی منفی است؛ این وضعیت عملیات را متوقف نمی‌کند اما برای تطبیق ورودهای جاافتاده/ترتیب ثبت باید بررسی شود.`);if(Number(supply.open_needs||0)>0)notes.push(`${L.integer(supply.open_needs)} نیاز تأمین باز است؛ ${L.integer(supply.preparing_needs||0)} مورد در حال خرید و ${L.integer(supply.uncommitted_needs||0)} مورد هنوز بدون تعهد خرید است.`);if(Number(ready.without_recipe||0)>0)notes.push(`${L.integer(ready.without_recipe)} آیتم فعال منو هنوز رسپی فعال ندارد.`);if(Number(ready.partial_recipes||0)>0)notes.push(`${L.integer(ready.partial_recipes)} رسپی هنوز از نظر پوشش مواد ناقص است و تا تکمیل، وارد حاشیه مشارکت نمی‌شود.`);if(Number(ready.provisional_recipes||0)>0||Number(ready.recipes_with_estimated_components||0)>0)notes.push(`${L.integer(ready.provisional_recipes||0)} رسپی موقت و ${L.integer(ready.recipes_with_estimated_components||0)} رسپی دارای جزء برآوردی هنوز برای تحلیل قطعی نیازمند بازبینی‌اند.`);if(Number(master.items_needing_review||0)>0||Number(master.units_needing_review||0)>0)notes.push(`${L.integer(master.items_needing_review||0)} کالای انبار و ${L.integer(master.units_needing_review||0)} واحد خرید نیازمند بازبینی اطلاعات پایه هستند.`);if(!ctx.two_sided_full_count_context)notes.push('برای ادعای مصرف واقعی/بهای مصرف دوره، شمارش کامل در دو سوی بازه موجود نیست؛ خرید ثبت‌شده معادل بهای مصرف فرض نمی‌شود.');if(recon.status&&recon.status!=='not_anchored'){const rf=String(recon.interval_from||'').slice(0,16),rt=String(recon.interval_to||'').slice(0,16);notes.push(`تطبیق بهای مصرف مستقل از بازه انتخابی و بین دو شمارش کامل ${rf} تا ${rt} محاسبه می‌شود.`);if(recon.status==='estimated')notes.push('بهای مصرف بین دو شمارش فعلی برآوردی است چون بخشی از ارزش موجودی برآوردی یا قدیمی است.');if(recon.status==='incomplete')notes.push('بهای مصرف بین دو شمارش منتشر نمی‌شود چون حداقل یک ارزش موجودی یا رسید خرید هزینه نامعلوم دارد.');if(recon.other_or_unexplained_cost_gap!==null&&recon.other_or_unexplained_cost_gap!==undefined)notes.push(`تفاوت بهای مصرف محاسبه‌شده با مصرف رسپی+ضایعات پوشش‌دار ${money(recon.other_or_unexplained_cost_gap)} است؛ این تفاوت می‌تواند از مصرف ثبت‌نشده، اصلاحات، زمان‌بندی یا سایر علل باشد و به‌تنهایی «کسری» محسوب نمی‌شود.`);}if(String(analysis.net_profit_status||'')==='not_claimed')notes.push('این گزارش سود خالص کسب‌وکار را ادعا نمی‌کند؛ سود خالص به موجودی ابتدا/انتها، پوشش هزینه و ثبت کامل هزینه‌های عملیاتی نیاز دارد.');coverage.hidden=!notes.length;coverage.replaceChildren();if(notes.length){const details=el('details','sc-report-coverage-disclosure'),title=el('summary','',`کیفیت و پوشش داده · ${L.integer(notes.length)} نکته`),list=el('ul');for(const note of notes)list.append(el('li','',note));details.append(title,list);coverage.append(details);}renderPurchasePriceChanges(i.purchase_price_changes||{}) }
function renderMargin(m){m=m||{};const s=m.summary||{},box=$('[data-margin-metrics]'),money=v=>v===null||v===undefined?'—':displayMoney(v),covered=(value,count)=>Number(count||0)>0?money(value):'—';if(!box)return;box.replaceChildren(serviceMetric('حاشیه مشارکت پوشش‌دار',covered(s.gross_margin,s.margin_available),`${L.integer(s.margin_available||0)} ردیف از ${L.integer(s.order_items||0)} · ${L.integer(s.coverage_percent||0)}٪ پوشش`),serviceMetric('حاشیه با مبنای قطعی',covered(s.exact_gross_margin,s.exact_margin_rows),`${L.integer(s.exact_margin_rows||0)} ردیف · ${L.integer(s.exact_coverage_percent||0)}٪ کل سفارش‌های این بازه`),serviceMetric('حاشیه برآوردی',covered(s.estimated_gross_margin,s.estimated_margin_rows),`${L.integer(s.estimated_margin_rows||0)} ردیف با هزینه/رسپی برآوردی`),serviceMetric('درآمد خالص پوشش‌دار',covered(s.covered_revenue,s.margin_available),'فقط آیتم‌های مالیِ کامل'),serviceMetric('بهای مصرف پوشش‌دار',covered(s.covered_cost,s.margin_available),`${L.integer(s.exact_cost_rows||0)} قطعی · ${L.integer(s.estimated_cost_rows||0)} برآوردی`),serviceMetric('ردیف ناقص',L.integer((s.order_items||0)-(s.margin_available||0)),`${L.integer(s.incomplete_cost_rows||0)} هزینه/مصرف ناقص`));const coverage=$('[data-margin-coverage]'),notes=[];if(Number(s.estimated_margin_rows||0)>0)notes.push(`${L.integer(s.estimated_margin_rows)} ردیف حاشیه مشارکت برآوردی است؛ با عدد قطعی جمع زده شده اما جداگانه برچسب دارد.`);if(Number(s.provisional_recipe_rows||0)>0)notes.push(`${L.integer(s.provisional_recipe_rows)} ردیف از رسپی موقت/نیازمند بازبینی استفاده کرده است.`);if(Number(s.estimated_quantity_rows||0)>0)notes.push(`${L.integer(s.estimated_quantity_rows)} ردیف دارای مقدار رسپی برآوردی است.`);if(Number(s.incomplete_recipe_rows||0)>0)notes.push(`${L.integer(s.incomplete_recipe_rows)} ردیف به‌دلیل ناقص/نامشخص بودن پوشش رسپی از حاشیه مشارکت حذف شده است.`);if(Number(s.unclassified_provenance_rows||0)>0)notes.push(`${L.integer(s.unclassified_provenance_rows)} ردیف تاریخی اطلاعات منشأ دستور مصرف آن کامل نیست و قطعی محسوب نشده است.`);if(Number(s.incomplete_cost_rows||0)>0)notes.push(`${L.integer(s.incomplete_cost_rows)} ردیف به‌دلیل هزینه یا مصرف نامعلوم از حاشیه مشارکت حذف شده است.`);if(Number(s.financially_complete||0)<Number(s.order_items||0))notes.push(`${L.integer(Number(s.order_items||0)-Number(s.financially_complete||0))} ردیف هنوز تسویه مالی کامل ندارد.`);if(Number(s.migrated_category_rows||0)>0)notes.push(`${L.integer(s.migrated_category_rows)} ردیف قدیمی فقط دستهٔ فعلیِ بازیابی‌شده دارد؛ برای تحلیل تاریخی دسته قطعی نیست.`);notes.push('حاشیه مشارکت سفارش‌ها سود خالص کافه نیست؛ اجاره، حقوق، هزینه‌های ثابت و تغییر موجودی دوره در این عدد قرار ندارند.');coverage.hidden=!notes.length;coverage.replaceChildren();if(notes.length){const disclaimer=notes.pop();coverage.append(el('p','',disclaimer));if(notes.length){const details=el('details','sc-report-coverage-disclosure'),title=el('summary','',`جزئیات کیفیت داده · ${L.integer(notes.length)} نکته`),list=el('ul');for(const note of notes)list.append(el('li','',note));details.append(title,list);coverage.append(details);}}const items=$('[data-margin-items]'),cats=$('[data-margin-categories]');items.replaceChildren();const ir=m.items||[];if(!ir.length)items.append(el('div','sc-empty','برای این بازه آیتم دارای دادهٔ حاشیه مشارکت وجود ندارد.'));else ir.slice(0,10).forEach(r=>{const row=el('div','sc-report-status-row'),copy=el('div'),quality=String(r.cost_quality||'incomplete')==='known'?'قطعی':String(r.cost_quality||'')==='estimated'?'برآوردی':'ناقص';copy.append(el('strong','',r.item_name||'آیتم'),el('small','sc-muted',`${L.integer(r.margin_rows||0)} ردیف پوشش‌دار · ${quality}${Number(r.incomplete_rows||0)>0?` · ${L.integer(r.incomplete_rows)} ناقص`:''}`));row.append(copy,el('strong','sc-number',covered(r.gross_margin,r.margin_rows)));items.append(row)});cats.replaceChildren();const cr=m.categories||[];if(!cr.length)cats.append(el('div','sc-empty','برای این بازه دسته‌بندی قابل نمایش وجود ندارد.'));else cr.slice(0,10).forEach(r=>{const row=el('div','sc-report-status-row'),copy=el('div'),classification=Number(r.migrated_classification_rows||0)>0||Number(r.unknown_classification_rows||0)>0?'طبقه‌بندی تاریخی کامل نیست':'snapshot سفارش',estimated=Number(r.estimated_margin_rows||0)>0?` · ${L.integer(r.estimated_margin_rows)} برآوردی`:'';copy.append(el('strong','',r.category_name||'نامشخص'),el('small','sc-muted',`${L.integer(r.margin_rows||0)} ردیف${estimated} · ${classification}`));row.append(copy,el('strong','sc-number',covered(r.gross_margin,r.margin_rows)));cats.append(row)})}
function renderFinancialContext(f){f=f||{};const sub=f.subscriber||{},acc=f.accommodation||{},box=$('[data-financial-context]'),money=v=>reportNumber({value:v},'value')===null?'—':displayMoney(v),count=v=>reportNumber({value:v},'value')===null?'—':L.integer(v);const showAccommodation=f.accommodation_enabled!==false||Object.values(acc).some(v=>Number(v)!==0);box.replaceChildren(serviceMetric('خالص اسناد حساب مشتری',money(sub.net_charged),`${count(sub.documents)} سند · ${count(sub.customers)} مشتری`),...(showAccommodation?[serviceMetric('خالص اسناد اقامتگاه',money(acc.net_charged),`${count(acc.documents)} سند · ${count(acc.reservations)} رزرو`),serviceMetric('انتقال اقامتگاه موفق',count(acc.posted),`${count(acc.transfers)} انتقال مرتبط · ${count(acc.pending)} در انتظار`),serviceMetric('موارد نیازمند پیگیری',`${count(acc.failed)} خطا / ${count(acc.attention)} پرچم`,`${count(acc.failed)} ناموفق · ${count(acc.attention)} پرچم پیگیری · ${count(acc.voided)} برگشت‌خورده`)]:[]));const note=$('[data-accommodation-attention]'),parts=[];if(Number(acc.failed||0)>0)parts.push(`${L.integer(acc.failed)} انتقال اقامتگاه در وضعیت خطا/برگشت ناموفق است.`);if(Number(acc.attention||0)>0)parts.push(`${L.integer(acc.attention)} انتقال دارای پاسخ مشکوک یا نهایی‌سازی/برگشت محلی معلق است.`);note.hidden=!parts.length;note.textContent=parts.join(' ')}
const activityFamilyLabels={settlement:'مالی و تسویه',order:'سفارش',preparation:'آماده‌سازی',waiter_call:'فراخوان گارسون',inventory:'انبار',supply:'خرید و تأمین',expense:'هزینه',catalog:'منو و کاتالوگ',account:'حساب کاربری',user:'کاربر',team_member:'تیم',personnel:'پرسنل',printing:'چاپ',accommodation:'اقامتگاه',guest:'محتوای مهمان',tax:'مالیات',financial_period:'دوره مالی',staff_account:'حساب پرسنل',staff_benefit:'مزایای پرسنل',staff_consumption:'مصرف پرسنل',table:'میز',table_draft:'پیش‌نویس میز',module:'امکانات',settings:'تنظیمات',setup:'راه‌اندازی'};
const activityActionLabels={'settlement.completed':'تسویه ثبت شد','settlement.reversed':'تسویه برگشت خورد','settlement.receipt_reprint_requested':'چاپ مجدد فیش مشتری','order.status_changed':'وضعیت سفارش تغییر کرد','order.item_quantity_adjusted':'تعداد آیتم سفارش اصلاح شد','order.item_preparation_adjusted':'جزئیات آماده‌سازی سفارش اصلاح شد','order.preparation_reprint_requested':'چاپ مجدد فیش آماده‌سازی','preparation.claimed':'آماده‌سازی دریافت شد','preparation.adjustment_acknowledged':'اصلاح سفارش دیده شد','waiter_call.accepted':'فراخوان پذیرفته شد','waiter_call.completed':'فراخوان تکمیل شد','waiter_call.cancelled':'فراخوان لغو شد','expense.created':'هزینه ثبت شد','expense.corrected':'هزینه اصلاح شد','expense.reversed':'هزینه برگشت خورد','account.profile_updated':'پروفایل به‌روزرسانی شد','account.password_changed':'رمز عبور تغییر کرد','team_member.updated':'عضو تیم به‌روزرسانی شد','user.access_updated':'دسترسی کاربر تغییر کرد','table.admin_updated':'میز به‌روزرسانی شد','table.bulk_created':'میزها گروهی ساخته شدند','financial_period.closed':'دوره مالی بسته شد'};
function activityFamilyLabel(v){return activityFamilyLabels[String(v||'')]||'سایر فعالیت‌ها'}
const activityEntityLabels={table:'میز',table_session:'حساب میز',order:'سفارش',order_item:'قلم سفارش',settlement:'تسویه',settlement_record:'سند مالی',subscriber:'مشتری',accommodation_transfer:'انتقال اقامتگاه',inventory_item:'کالای انبار',inventory_movement:'حرکت انبار',inventory_supply_receipt:'رسید تأمین انبار',inventory_count_session:'شمارش انبار',purchase:'خرید',expense:'هزینه',user:'کاربر',personnel:'پرسنل',guest_content:'محتوای مهمان',category:'دسته‌بندی',menu_item:'آیتم منو',print_job:'کار چاپ'};
function activityActionLabel(v,f){const raw=String(v||''),mapped=activityActionLabels[raw];if(mapped)return mapped;const suffix=raw.split('.').pop()||'';const verb=suffix.includes('created')||suffix.includes('added')?'ثبت شد':suffix.includes('deleted')||suffix.includes('removed')?'حذف شد':suffix.includes('failed')?'ناموفق بود':suffix.includes('reversed')||suffix.includes('voided')?'برگشت خورد':suffix.includes('updated')||suffix.includes('changed')||suffix.includes('saved')?'به‌روزرسانی شد':'رویداد ثبت شد';return `${activityFamilyLabel(f)} · ${verb}`}
function activityEntityLabel(type,id){const label=activityEntityLabels[String(type||'')]||activityFamilyLabel(String(type||''));return id?`${label} · شناسه ${L.integer(id)}`:label}
function activityTime(v){return L.dateTime(v)}
let activityState={offset:0,loading:false,initialized:false,requestId:0};
function activityOptions(select,rows,valueKey,labelKey,first){const current=select.value;select.replaceChildren();const o=document.createElement('option');o.value='';o.textContent=first;select.append(o);(rows||[]).forEach(r=>{const x=document.createElement('option');x.value=String(r[valueKey]);x.textContent=`${r[labelKey]} · ${L.integer(r.event_count||0)}`;select.append(x)});select.value=current}
function renderActivitySummary(a){const s=a.summary||{},box=$('[data-activity-summary]');if(!box)return;box.replaceChildren(compactStat('رخداد',L.integer(s.events||0)),compactStat('کاربر فعال',L.integer(s.actors||0)),compactStat('رخداد سیستمی',L.integer(s.system_events||0)))}
let activityDetailRequest=0;
function closeActivityDetail(){++activityDetailRequest;const pane=$('[data-activity-detail]'),body=$('[data-activity-detail-body]');if(pane)pane.hidden=true;if(body)body.replaceChildren()}
function activityDocumentTarget(r){const id=String(r?.entity_id??'');if(!/^[1-9][0-9]{0,15}$/.test(id))return null;if(r.entity_type==='order')return {action:'order_history',key:'order_id',id};if(r.entity_type==='accommodation_transfer')return {action:'accommodation_transfer_history',key:'transfer_id',id};if(r.entity_type==='staff_account_ledger'&&root.dataset.canStaffConsumptionDocument==='1')return {action:'staff_ledger_history',key:'entry_id',id};if(r.entity_type==='order_item_adjustment')return {action:'order_adjustment_history',key:'adjustment_id',id};if(r.entity_type==='table_session')return {action:'table_session_history',key:'session_id',id};if(r.entity_type==='settlement_record'||r.entity_type==='settlement')return {action:'settlement_history',key:'settlement_id',id};if(r.entity_type==='expense'&&root.dataset.canExpenseDocument==='1')return {action:'expense_history',key:'expense_id',id};if(r.entity_type==='inventory_movement'&&root.dataset.canInventoryDocument==='1')return {action:'inventory_movement_history',key:'movement_id',id};if(r.entity_type==='inventory_supply_receipt'&&root.dataset.canInventoryDocument==='1')return {action:'inventory_supply_receipt_history',key:'receipt_id',id};if(r.entity_type==='inventory_count_session'&&root.dataset.canInventoryDocument==='1')return {action:'inventory_count_history',key:'count_id',id};if(r.entity_type==='print_job')return {action:'print_job_history',key:'job_id',id};if(r.entity_type==='staff_consumption'&&root.dataset.canStaffConsumptionDocument==='1')return {action:'staff_consumption_history',key:'consumption_id',id};if(r.entity_type==='inventory_purchase_price_event'&&root.dataset.canInventoryDocument==='1'&&root.dataset.canInventoryCost==='1')return {action:'purchase_price_event_history',key:'event_id',id};return null}
function activityDetailFact(label,value){const d=el('div');d.append(el('small','sc-muted',label),el('strong','',String(value??'—')));return d}
async function showActivityDocument(r){
 const target=activityDocumentTarget(r);if(!target)return;
 const token=++activityDetailRequest,pane=$('[data-activity-detail]'),body=$('[data-activity-detail-body]');if(!pane||!body)return;
 pane.hidden=false;body.replaceChildren(el('p','sc-muted','در حال خواندن سند اصلی…'));pane.scrollIntoView?.({block:'nearest'});
 try{
  const q=new URLSearchParams({action:target.action,[target.key]:target.id});const j=await request(q,{emitMeta:false});if(token!==activityDetailRequest)return;
  const isOrder=target.action==='order_history',isExpense=target.action==='expense_history',isInventory=target.action==='inventory_movement_history',isInventoryCount=target.action==='inventory_count_history',isSupplyReceipt=target.action==='inventory_supply_receipt_history',isTableSession=target.action==='table_session_history',archive=isOrder?j.historical_order:isExpense?j.historical_expense:isInventory?j.historical_inventory_movement:isInventoryCount?j.historical_inventory_count:isSupplyReceipt?j.historical_supply_receipt:isTableSession?j.historical_table_session:target.action==='print_job_history'?j.historical_print_job:target.action==='staff_consumption_history'?j.historical_staff_consumption:target.action==='purchase_price_event_history'?j.historical_purchase_price_event:target.action==='accommodation_transfer_history'?j.historical_accommodation_transfer:target.action==='staff_ledger_history'?j.historical_staff_ledger:target.action==='order_adjustment_history'?j.historical_order_adjustment:j.historical_settlement,document=isOrder?archive?.order:archive?.document;
  if(!document||String(document.id)!==target.id||archive?.read_only!==true)throw new Error('شناسه یا وضعیت فقط‌خواندنی سند با درخواست مطابقت ندارد.');
  const facts=el('div','sc-report-activity-detail__facts');
  if(isOrder){
   [['شناسه سفارش',L.integer(document.id)],['میز',document.table_name],['روز کاری',L.date(document.business_date)],['وضعیت سفارش',({completed:'تکمیل‌شده',accounted:'ثبت‌شده',cancelled:'لغوشده',accepted:'تأییدشده',new:'جدید'})[String(document.status)]||'ثبت‌شده'],['وضعیت حساب میز',document.session_status],['مبلغ ثبت سفارش',displayMoney(document.total_amount)]].forEach(([k,v])=>facts.append(activityDetailFact(k,v)));
  }else if(isTableSession){
   const state=({active:'باز',closed:'بسته',cancelled:'لغوشده',settled:'تسویه‌شده'})[String(document.current_status)]||'وضعیت فعلی ثبت‌شده';
   const destination=({direct:'پرداخت مستقیم',subscriber:'حساب مشتری',accommodation:'حساب اقامتگاه'})[String(document.current_followup_destination)]||'ثبت‌نشده';
   [['شناسه ثابت حساب',L.integer(document.id)],['نام فعلی میز',document.current_table_name||'نامشخص'],['روز کاری افتتاح',L.date(document.business_date)],['وضعیت فعلی',state],['شروع حساب',L.dateTime(document.started_at)],['زمان پایان',document.ended_at?L.dateTime(document.ended_at):'—'],['آزادشدن میز',document.service_detached_at?L.dateTime(document.service_detached_at):'—'],['مقصد فعلی پیگیری',destination]].forEach(([k,v])=>facts.append(activityDetailFact(k,v)));
  }else if(isExpense){
   [['شناسه هزینه',L.integer(document.id)],['دسته هزینه',document.category_name],['دوره مالی',document.period_title],['زمان وقوع',L.dateTime(document.occurred_at)],['وضعیت',document.status==='reversal'?'سند برگشت':'ثبت‌شده'],[document.status==='reversal'?'مبلغ برگشتی':'مبلغ هزینه',displayMoney(document.amount)],['شناسه هزینه اصلی',document.reverses_expense_id?L.integer(document.reverses_expense_id):'—']].forEach(([k,v])=>facts.append(activityDetailFact(k,v)));
  }else if(isInventory){
   const unit=({g:'گرم',ml:'میلی‌لیتر',count:'عدد'})[String(document.base_unit)]||'واحد نامشخص';
   const moveLabel=({opening_balance:'موجودی اولیه',purchase_receive:'تحویل خرید',manual_receive:'ورود دستی',recipe_consumption:'مصرف دستور',waste:'ضایعات',count_adjustment:'اصلاح شمارش',purchase_return:'برگشت خرید',quantity_correction:'اصلاح مقدار',cost_adjustment:'اصلاح هزینه',reversal:'برگشت حرکت'})[String(document.movement_type)]||'حرکت موجودی';
   const dept=({bar:'بار',kitchen:'آشپزخانه',shared:'مشترک'})[String(document.department)]||'ثبت‌نشده';
   [['شناسه حرکت',L.integer(document.id)],['نام فعلی کالای انبار',document.current_item_name],['شناسه کالا',L.integer(document.inventory_item_id)],['نوع حرکت',moveLabel],['مقدار تغییر',`${L.integer(document.quantity_base)} ${unit}`],['بخش',dept],['زمان وقوع',L.dateTime(document.occurred_at)],['اصلاح سند',document.correction_of_id?L.integer(document.correction_of_id):'—'],['برگشت سند',document.reversal_of_id?L.integer(document.reversal_of_id):'—']].forEach(([k,v])=>facts.append(activityDetailFact(k,v)));
   if(archive.cost_visible===true&&root.dataset.canInventoryCost==='1'){
    const cost=document.total_cost_delta===null?'نامشخص':displayMoney(document.total_cost_delta);
    [['تغییر هزینه',cost],['کیفیت بهای ثبت‌شده',({known:'قطعی',estimated:'برآوردی',unknown:'نامشخص'})[String(document.cost_status)]||'نامشخص']].forEach(([k,v])=>facts.append(activityDetailFact(k,v)));
   }
  }else if(isSupplyReceipt){
   [['شناسه رسید',L.integer(document.id)],['نام فعلی کالای انبار',document.current_item_name],['شناسه کالا',L.integer(document.inventory_item_id)],['مقدار تحویل',L.integer(document.received_quantity_base)],['مقدار درخواست‌شدهٔ ثبت‌شده',L.integer(document.requested_quantity_snapshot)],['واحد خرید زمان ثبت',document.purchase_unit_name_snapshot||'ثبت‌نشده'],['زمان تحویل',L.dateTime(document.received_at)],['شناسه حرکت انبار',L.integer(document.movement_id)]].forEach(([k,v])=>facts.append(activityDetailFact(k,v)));
   if(archive.cost_visible===true&&root.dataset.canInventoryCost==='1')facts.append(activityDetailFact('مبلغ رسید',document.total_cost===null?'نامشخص':displayMoney(document.total_cost)));
  }else if(target.action==='print_job_history'){
   const state=({pending:'در صف',reserved:'رزرو',claimed:'دریافت‌شده',started:'شروع‌شده',submitted:'ارسال‌شده به چاپگر',failed:'ناموفق',cancelled:'لغوشده',unknown:'نتیجه نامعلوم',recovery_hold:'متوقف برای بررسی'})[String(document.current_status)]||'وضعیت ثبت‌شده';
   [['شناسه کار چاپ',L.integer(document.id)],['نوع کار',document.job_type],['مقصد چاپ',document.destination_key],['وضعیت فعلی',state],['تعداد تلاش',L.integer(document.attempt_count)],['چرخه تلاش مجدد',L.integer(document.retry_cycle)],['چاپ مجدد سند',document.reprint_of_id?L.integer(document.reprint_of_id):'—'],['ایجاد',L.dateTime(document.created_at)],['تحویل به چاپگر',document.submitted_at?L.dateTime(document.submitted_at):'—'],['تکمیل',document.completed_at?L.dateTime(document.completed_at):'—']].forEach(([k,v])=>facts.append(activityDetailFact(k,v)));
  }else if(target.action==='staff_consumption_history'){
   [['شناسه مصرف',L.integer(document.id)],['شناسه سفارش مرتبط',L.integer(document.order_id)],['وضعیت فعلی',document.current_status==='reversed'?'برگشت خورده':'ثبت‌شده'],['روز کاری',L.date(document.business_date)],['ارزش منو',displayMoney(document.menu_value_amount)],['مزایا',displayMoney(document.benefit_amount)],['تخفیف',displayMoney(document.discount_amount)],['پرداختنی اولیه',displayMoney(document.payable_amount)],['پرداختنی اصلاح‌شده',displayMoney(document.corrected_payable_amount??document.payable_amount)],['اصلاح مصرف',document.disposition==='wasted'?'ضایعات':document.correction_id?'مصرف واقعی اصلاح‌شده':'—']].forEach(([k,v])=>facts.append(activityDetailFact(k,v)));
  }else if(target.action==='purchase_price_event_history'){
   [['شناسه تغییر قیمت',L.integer(document.id)],['کالا هنگام ثبت',document.item_name_snapshot],['دسته هنگام ثبت',document.category_name_snapshot],['شناسه رسید',L.integer(document.receipt_id)],['مقدار خرید',L.integer(document.received_quantity_base)],['هزینه خرید',displayMoney(document.raw_total_cost)],['بهای واحد مبنا',document.normalized_unit_cost],['تغییر نسبت به خرید قبلی',document.delta_last_percent===null?'نامشخص':`${document.delta_last_percent}٪`],['تغییر نسبت به میانگین',document.delta_average_percent===null?'نامشخص':`${document.delta_average_percent}٪`],['زمان خرید',L.dateTime(document.purchase_occurred_at)]].forEach(([k,v])=>facts.append(activityDetailFact(k,v)));
  }else if(target.action==='accommodation_transfer_history'){
   const states={pending:'در انتظار',posted:'ثبت‌شده',failed:'ناموفق',void_pending:'برگشت در انتظار',void_failed:'برگشت ناموفق',voided:'برگشت‌خورده'};
   [['شناسه انتقال',L.integer(document.id)],['شناسه حساب میز',L.integer(document.session_id)],['مبلغ',displayMoney(document.amount)],['وضعیت فعلی',states[document.current_status]||'نامشخص'],['تعداد تلاش',L.integer(document.attempt_count)],['نیازمند پیگیری',document.attention_required?'بله':'خیر'],['ایجاد',L.dateTime(document.created_at)],['ثبت راه‌دور',document.posted_at?L.dateTime(document.posted_at):'—'],['برگشت',document.voided_at?L.dateTime(document.voided_at):'—']].forEach(([k,v])=>facts.append(activityDetailFact(k,v)));
  }else if(target.action==='staff_ledger_history'){
   const types={charge:'بدهکار',payment:'پرداخت',waiver:'بخشودگی',charge_reversal:'برگشت بدهکار',payment_reversal:'برگشت پرداخت',waiver_reversal:'برگشت بخشودگی',adjustment:'اصلاح'};
   [['شناسه ردیف حساب',L.integer(document.id)],['دوره مالی',L.integer(document.financial_period_id)],['نوع سند',types[document.entry_type]||'ثبت‌شده'],['تغییر مانده',displayMoney(document.amount_delta)],['مانده پس از ثبت',displayMoney(document.balance_after)],['مصرف مرتبط',document.consumption_id?L.integer(document.consumption_id):'—'],['ردیف مرجع',document.related_entry_id?L.integer(document.related_entry_id):'—'],['زمان وقوع',L.dateTime(document.occurred_at)]].forEach(([k,v])=>facts.append(activityDetailFact(k,v)));
  }else if(target.action==='order_adjustment_history'){
   const acks={not_required:'نیاز ندارد',pending:'در انتظار تأیید',acknowledged:'تأییدشده'};
   [['شناسه اصلاح',L.integer(document.id)],['سفارش',L.integer(document.order_id)],['قلم سفارش',L.integer(document.order_item_id)],['بخش',document.area_key==='bar'?'بار':document.area_key==='kitchen'?'آشپزخانه':'ثبت‌نشده'],['تعداد قبلی',L.integer(document.from_quantity)],['تعداد جدید',L.integer(document.to_quantity)],['تغییر',L.integer(document.delta_quantity)],['وضعیت فعلی دریافت',acks[document.current_ack_status]||'نامشخص'],['تغییر موجودی',L.integer(document.inventory_quantity_delta)],['ثبت',L.dateTime(document.created_at)]].forEach(([k,v])=>facts.append(activityDetailFact(k,v)));
  }else if(isInventoryCount){
   const type=({opening:'موجودی اولیه',periodic:'دوره‌ای'})[String(document.session_type)]||'نامشخص';
   const scope=({full:'همه انبار',category:'دسته مشخص'})[String(document.scope_type)]||'نامشخص';
   const state=({draft:'در جریان',finalized:'نهایی‌شده',cancelled:'لغوشده'})[String(document.current_status)]||'نامشخص';
   [['شناسه شمارش',L.integer(document.id)],['نوع شمارش',type],['محدوده',scope],['وضعیت فعلی',state],['شروع شمارش',L.dateTime(document.snapshot_at)],['زمان نهایی‌سازی',document.finalized_at?L.dateTime(document.finalized_at):'—'],['تعداد ردیف',L.integer(document.line_count)],['اقلام شمرده‌شده',L.integer(document.counted_lines)],['ردیف دارای اختلاف',L.integer(document.difference_lines)]].forEach(([k,v])=>facts.append(activityDetailFact(k,v)));
  }else{
   [['شماره فاکتور',document.invoice_number||L.integer(document.id)],['میز',document.table_name],['روز کاری دریافت',L.date(document.business_date)],['وضعیت سند',document.status==='reversal'?'برگشتی':'تسویه‌شده'],[document.status==='reversal'?'مبلغ برگشتی':'مبلغ سند',displayMoney(document.total)],['تخفیف',displayMoney(document.discount)]].forEach(([k,v])=>facts.append(activityDetailFact(k,v)));
  }
  body.replaceChildren(el('h3','',isOrder?'سفارش ثبت‌شده':isTableSession?'حساب میز ثبت‌شده':isExpense?'سند هزینه ثبت‌شده':isInventory?'حرکت انبار ثبت‌شده':isInventoryCount?'سند شمارش انبار':isSupplyReceipt?'رسید تأمین انبار':target.action==='print_job_history'?'کار چاپ ثبت‌شده':target.action==='staff_consumption_history'?'مصرف ثبت‌شدهٔ پرسنل':target.action==='purchase_price_event_history'?'سند تغییر قیمت خرید':target.action==='accommodation_transfer_history'?'سند انتقال اقامتگاه':target.action==='staff_ledger_history'?'سند حساب پرسنل':target.action==='order_adjustment_history'?'سند اصلاح سفارش':'سند تسویه ثبت‌شده'),facts);
  if(isExpense||isInventory||isInventoryCount||isSupplyReceipt||isTableSession||['print_job_history','staff_consumption_history','purchase_price_event_history','accommodation_transfer_history','staff_ledger_history','order_adjustment_history'].includes(target.action)){body.append(el('p','sc-muted',target.action==='print_job_history'?'وضعیت فعلی کار چاپ نمایش داده می‌شود؛ متن چاپ، توکن، شناسه ایجنت و جزئیات خطا منتشر نمی‌شود.':target.action==='staff_consumption_history'?'مبالغ ثبت‌شده و وضعیت فعلی مصرف نمایش داده می‌شود؛ نام پرسنل، توکن و اطلاعات شخصی منتشر نمی‌شود.':target.action==='purchase_price_event_history'?'سند تاریخی خرید فقط برای دارندگان مجوز بهای انبار نمایش داده می‌شود؛ نام تأمین‌کننده، هویت ثبت‌کننده و یادداشت‌ها منتشر نمی‌شوند.':target.action==='accommodation_transfer_history'?'فقط وضعیت فعلی انتقال نمایش داده می‌شود؛ نام مهمان، شماره رزرو، اتاق، اطلاعات تماس، شناسه راه‌دور و خطاها نمایش داده نمی‌شوند.':target.action==='staff_ledger_history'?'ردیف مالیِ ثبت‌شده نمایش داده می‌شود؛ هویت پرسنل، روش پرداخت، علت آزاد و ارجاع بانکی نمایش داده نمی‌شود.':target.action==='order_adjustment_history'?'مقدار تغییر ثبت‌شده و وضعیت فعلی تأیید مشاهده می‌شود؛ شناسه درخواست، کاربر و یادداشت آزاد نمایش داده نمی‌شود.':isTableSession?'این سند فقط وضعیت فعلی حساب را نشان می‌دهد، نه وضعیت لحظهٔ رخداد. هیچ دادهٔ مالی، یادداشت آزاد یا شناسهٔ دسترسی افشا نمی‌شود.':isInventoryCount?'این نمای فقط‌خواندنی، وضعیت فعلی شمارش را نشان می‌دهد، نه وضعیت آن در لحظهٔ ثبت رخداد. یادداشت‌های آزاد و داده‌های خام منتشر نمی‌شوند.':isSupplyReceipt?'این رسید از شناسهٔ ثابت تأمین خوانده می‌شود؛ نام کالا نام فعلی است و توکن، نام تأمین‌کننده، یادداشت و داده‌های خام نمایش داده نمی‌شوند.':isInventory?'نمای فقط‌خواندنی حرکت انبار است؛ نام کالا نام فعلی است و یادداشت‌ها، داده‌های خام و شناسهٔ منبع نمایش داده نمی‌شوند.':'فقط مشخصات حسابداری سند نمایش داده می‌شود؛ توضیحات آزاد و داده‌های حساس منتشر نمی‌شوند.'));return}
  const lines=isOrder?archive.items:archive.lines;
  const list=el('div','sc-report-activity-detail__lines');list.append(el('h4','','اقلام ثبت‌شده'));
  (Array.isArray(lines)?lines:[]).slice(0,100).forEach(line=>{const x=el('div','sc-report-activity-detail__line');x.append(el('span','',String(isOrder?line.item_name:line.name||'آیتم')),el('span','',`${L.integer(line.quantity||0)} × ${displayMoney(isOrder?line.unit_price:line.unit_price)}`));list.append(x)});
  if(!lines?.length)list.append(el('p','sc-muted','برای این سند ریز قلمی ثبت نشده است.'));
  if(archive.lines_complete===false)list.append(el('p','sc-muted','نمایش فقط ۱۰۰ ردیف اول؛ برای بررسی کامل به سند اصلی مراجعه کنید.'));
  body.append(list,el('p','sc-muted','نمایش فقط‌خواندنی و از داده اصلی سامانه؛ هیچ تغییری در سند انجام نمی‌شود.'));
 }catch(error){if(token===activityDetailRequest)body.replaceChildren(el('p','sc-alert sc-alert--warning',error.message||'دریافت سند مرتبط ممکن نشد.'))}
}
$('[data-activity-detail-close]')?.addEventListener('click',closeActivityDetail);
function renderActivityRows(rows,append=false){const box=$('[data-activity-list]');if(!box)return;if(!append)box.replaceChildren();if(!append&&!rows.length){box.append(el('div','sc-empty','برای این فیلتر رخداد قابل نمایش وجود ندارد.'));return}(rows||[]).forEach(r=>{const row=el('article','sc-report-activity-row'),main=el('div','sc-report-activity-row__main'),meta=el('div','sc-report-activity-row__meta');main.append(el('strong','',activityActionLabel(r.action,r.family)),el('small','sc-muted',activityFamilyLabel(r.family)));meta.append(el('span','',r.actor_name||'سامانه'),el('span','sc-muted',activityTime(r.created_at_local)));if(r.entity_type){main.append(el('small','sc-muted',activityEntityLabel(r.entity_type,r.entity_id)))}if(activityDocumentTarget(r)){const open=el('button','sc-button sc-button--secondary sc-report-activity-link','مشاهده سند اصلی');open.type='button';open.addEventListener('click',()=>showActivityDocument(r));main.append(open)}row.append(main,meta);box.append(row)})}
function ensureActivityLoaded(){if(!activityState.initialized&&!activityState.loading&&!activityState.filtersDirty&&$('[data-activity-form]'))void loadActivity(true)}
async function loadActivity(reset=true){
 const form=$('[data-activity-form]');
 if(!form||(!reset&&activityState.loading))return;
 const range=$('[data-report-form]');
 if(reset){activityState.offset=0;activityState.initialized=false;activityState.filtersDirty=false;closeActivityDetail();}
 const q=new URLSearchParams({action:'activity',from:range.elements.from.value,to:range.elements.to.value,limit:'12',offset:String(activityState.offset)});
 if(form.elements.actor_id.value)q.set('actor_id',form.elements.actor_id.value);
 if(form.elements.family.value)q.set('family',form.elements.family.value);
 if(form.elements.q.value.trim())q.set('q',form.elements.q.value.trim());
 const scope=new URLSearchParams(q);scope.delete('limit');scope.delete('offset');const key=scope.toString();if(!reset&&activityState.scope!==key){loadActivity(true);return}if(reset)activityState.scope=key;
 const requestId=++activityState.requestId;
 activityState.loading=true;
 const err=$('[data-activity-error]'),more=$('[data-activity-more]');
 err.hidden=true;
 if(reset)more.hidden=true;
 try{
  const j=await request(q,{emitMeta:false});
  if(requestId!==activityState.requestId)return;
  if(j.staff_meta)window.SoknaStaffRuntime?.emitMeta?.('reports',j.staff_meta);
  const a=j.activity||{};
  if(reset){
   activityOptions(form.elements.actor_id,a.actors||[],'id','name','همه کاربران');
   activityOptions(form.elements.family,a.families||[],'key','key','همه حوزه‌ها');
   [...form.elements.family.options].slice(1).forEach(o=>o.textContent=`${activityFamilyLabel(o.value)} · ${o.textContent.split(' · ').pop()}`);
   renderActivitySummary(a);
  }
  renderActivityRows(a.rows||[],!reset);
  activityState.offset=Number(a.pagination?.next_offset||0);
  more.hidden=!a.pagination?.has_more;
  activityState.initialized=true;
 }catch(e){
  if(requestId!==activityState.requestId)return;
  console.error('[reports:activity]',e);
  err.textContent='دریافت فعالیت کاربران انجام نشد. دوباره تلاش کنید.';
  err.hidden=false;
  if(reset)$('[data-activity-list]').replaceChildren();
 }finally{
  if(requestId===activityState.requestId)activityState.loading=false;
 }
}
function renderTenders(t){t=t||{};renderTenderAxis('[data-tender-business]',t.business?.totals||[],false);renderTenderAxis('[data-tender-civil]',t.civil?.totals||[],true);renderTenderBreakdown('[data-tender-shifts]',t.business?.shifts||[],r=>`${r.date}|${r.shift_key}`,r=>`${L.date(r.date)} · ${r.shift_label||'خارج از شیفت'}`);renderTenderBreakdown('[data-tender-civil-daily]',t.civil?.daily||[],r=>String(r.date),r=>L.date(r.date));const coverage=$('[data-tender-coverage]'),legacy=t.coverage?.legacy_missing||{},missingCivil=t.coverage?.recorded_missing_civil||{},notes=[];if(Number(legacy.document_count||0)>0)notes.push(`${L.integer(legacy.document_count)} سند قدیمی/راه‌دور با مبلغ خالص ${displayMoney(legacy.net_amount)} روش پرداخت ثبت‌شده ندارد و نباید به‌عنوان نقدی فرض شود.`);if(Number(missingCivil.document_count||0)>0)notes.push(`${L.integer(missingCivil.document_count)} سند دارای روش پرداخت، snapshot روز بانکی ندارد و از جمع روز بانکی حذف شده است.`);coverage.hidden=!notes.length;coverage.textContent=notes.join(' ');const cross=$('[data-tender-cross-day]'),rows=t.cross_day;cross.replaceChildren();if(!Array.isArray(rows)){cross.append(el('div','sc-report-cross-day__empty','اطلاعات اختلاف دو مبنای تاریخ در دسترس نیست.'));return}if(!rows.length){cross.append(el('div','sc-report-cross-day__empty','در این بازه اختلافی بین روز کاری و روز بانکی ثبت نشده است.'));return}cross.append(el('h3','','اختلاف روز کاری و روز بانکی'),el('p','sc-muted','هر تخصیص با ورود حداقل یکی از دو تاریخ به بازه نمایش داده می‌شود؛ این فهرست جمع سوم نیست.'));rows.forEach(r=>{const row=el('div','sc-report-cross-day__row'),copy=el('div');copy.append(el('strong','',`${L.date(r.business_date)} ← روز کاری`),el('small','sc-muted',`${L.date(r.civil_date)} روز بانکی · ${tenderLabel(r.type)} · ${L.integer(r.document_count)} تخصیص`));const membership=r.in_business_range===true?(r.in_civil_range===true?'هر دو تاریخ در بازه':'فقط روز کاری در بازه'):r.in_civil_range===true?'فقط روز بانکی در بازه':'عضویت بازه تأیید نشده';copy.append(el('small','sc-muted',membership));row.append(copy,el('strong','sc-number',reportMoney(r,'net_amount')));cross.append(row)})}
// Drilldown uses facts already returned for the selected date range; never
// infer a day-level value when the report did not return it.
function reportKpiDetailRows(key,report){const s=report?.summary||{},days=Array.isArray(report?.daily)?report.daily:[],count=v=>{const n=reportInteger(v);return n===null?'—':L.integer(n)},sum=v=>{const n=reportInteger(v);return n===null?'—':displayMoney(n)};switch(key){
 case 'gross_sales':return {title:'جمع اقلام قبل از تخفیف',note:'جمع مبالغ اقلام پس از کسر برگشت اسناد.',columns:['روز کاری','جمع اقلام'],rows:days.map(x=>[L.date(x.business_date||x.date),sum(x.gross_sales)])};
 case 'net_sales':return {title:'فروش نهایی با مالیات',note:'مبلغ اسناد فروش پس از تخفیف و برگشت، شامل مالیات؛ این رقم لزوماً دریافتی نقدی نیست.',columns:['روز کاری','جمع اقلام','تخفیف','فروش نهایی'],rows:days.map(x=>[L.date(x.business_date||x.date),sum(x.gross_sales),sum(x.discount_total),sum(x.net_sales)])};
 case 'discount_total':return {title:'تخفیف روزانه',note:'تخفیف اسناد تسویه‌شده، پس از کسر برگشت اسناد.',columns:['روز کاری','تخفیف'],rows:days.map(x=>[L.date(x.business_date||x.date),sum(x.discount_total)])};
 case 'avg_ticket':return {title:'میانگین فاکتور',note:'هر حساب نهایی‌شده یک فاکتور است، حتی با چند پرداخت آیتمی؛ میانگین از خالص همان حساب پس از برگشت محاسبه می‌شود.',columns:['شاخص','مقدار'],rows:[['میانگین فاکتور نهایی',invoiceAverageText(s)],['تعداد فاکتورهای نهایی',reportCount(s,'invoice_count')===null?'—':L.integer(reportCount(s,'invoice_count'))],['تعداد عملیات پرداخت',reportCount(s,'completed_settlements')===null?'—':L.integer(reportCount(s,'completed_settlements'))]]};
 case 'completed_settlements':return {title:'عملیات پرداخت',note:'هر پرداخت آیتمی یک عملیات است؛ این عدد الزاماً تعداد فاکتورهای نهایی نیست.',columns:['شاخص','مقدار'],rows:[['عملیات پرداخت ثبت‌شده',reportCount(s,'completed_settlements')===null?'—':L.integer(reportCount(s,'completed_settlements'))],['تعداد فاکتورهای نهایی',reportCount(s,'invoice_count')===null?'—':L.integer(reportCount(s,'invoice_count'))],['برگشت سند',reportCount(s,'reversals')===null?'—':L.integer(reportCount(s,'reversals'))]]};
 case 'order_count':return {title:'سفارش',note:'سفارش‌های مصرف پرسنل از سفارش مشتری جدا هستند؛ تعداد مهمان و پرسنل مطابق خلاصه گزارش است.',columns:['شاخص','تعداد'],rows:[['کل سفارش مشتری',count(s.order_count)],['مهمان',count(s.guest_orders)],['پرسنل',count(s.staff_orders)],['لغوشده',count(s.cancelled_orders)]]};
 case 'net_expenses':return {title:'هزینه خالص',note:'این عدد بر اساس تاریخ وقوع هزینه (نه لزوماً روز کاری تسویه) و پس از برگشت هزینه محاسبه می‌شود. جزئیات اسناد هزینه در این پاسخ موجود نیست.',columns:['شاخص','مقدار'],rows:[['هزینه خالص بازه',sum(s.net_expenses)]]};
 case 'reversals':return {title:'برگشت سند',note:'تعداد اسناد برگشتی مالی در بازه انتخابی؛ این عدد با تعداد لغو سفارش یکسان نیست.',columns:['شاخص','تعداد'],rows:[['برگشت سند',count(s.reversals)],['سفارش لغوشده',count(s.cancelled_orders)]]};
 default:return null}}
function closeKpiDrilldown(restoreFocus=true){
  const panel=$('[data-kpi-drilldown]'),summary=$('[data-summary]');
  if(panel){panel.hidden=true;panel.dataset.kpi=''}
  for(const card of summary?.querySelectorAll('[data-report-kpi]')||[])card.setAttribute('aria-expanded','false');
  const trigger=kpiDrilldownTrigger;kpiDrilldownTrigger=null;
  if(restoreFocus&&trigger?.isConnected&&trigger.getClientRects().length)trigger.focus({preventScroll:true});
}
function renderKpiDrilldown(key,report){
  const summary=$('[data-summary]');if(!summary)return;
  const trigger=summary.querySelector(`[data-report-kpi="${key}"]`);
  let panel=$('[data-kpi-drilldown]');
  if(!panel){panel=el('section','sc-card sc-report-kpi-details');panel.dataset.kpiDrilldown='';panel.id='sc-report-kpi-details';panel.tabIndex=-1;panel.hidden=true;panel.setAttribute('role','region');panel.setAttribute('aria-live','polite');summary.after(panel)}
  if(panel.dataset.kpi===key&&!panel.hidden){closeKpiDrilldown();return}
  const detail=reportKpiDetailRows(key,report);if(!detail)return;
  closeKpiDrilldown(false);kpiDrilldownTrigger=trigger;
  const form=$('[data-report-form]'),dates=form?`${L.date(form.elements.from.value)} تا ${L.date(form.elements.to.value)}`:'بازه انتخابی';
  panel.replaceChildren();panel.dataset.kpi=key;panel.setAttribute('aria-label',`جزئیات ${detail.title}`);
  const body=el('div','sc-card__body'),heading=el('div','sc-section-head'),copy=el('div'),close=el('button','sc-button sc-button--secondary','بستن جزئیات');
  close.type='button';close.addEventListener('click',()=>closeKpiDrilldown());
  copy.append(el('h2','',detail.title),el('p','',`بازه ${dates}`));heading.append(copy,close);
  body.append(heading,el('p','sc-muted',detail.note));
  const wrap=el('div','sc-table-wrap'),table=el('table','sc-table sc-table--responsive'),head=el('thead'),hr=el('tr'),tbody=el('tbody');
  detail.columns.forEach(h=>hr.append(el('th','',h)));head.append(hr);
  if(detail.rows.length){
    for(const row of detail.rows){const tr=el('tr');row.forEach((value,i)=>{const td=el('td','',value);td.dataset.label=detail.columns[i];tr.append(td)});tbody.append(tr)}
  }else{
    const tr=el('tr'),td=el('td','','در این بازه ردیفی برای نمایش وجود ندارد.');td.colSpan=detail.columns.length;tr.append(td);tbody.append(tr);
  }
  table.append(head,tbody);wrap.append(table);body.append(wrap);panel.append(body);panel.hidden=false;
  for(const card of summary.querySelectorAll('[data-report-kpi]')){card.setAttribute('aria-expanded',card.dataset.reportKpi===key?'true':'false');card.setAttribute('aria-controls',panel.id)}
  panel.focus({preventScroll:true});
}
document.addEventListener('keydown',event=>{
  if(event.key!=='Escape'||event.defaultPrevented||document.querySelector('dialog[open]'))return;
  const panel=$('[data-kpi-drilldown]');if(!panel||panel.hidden)return;
  event.preventDefault();closeKpiDrilldown();
},true);
let initialFocusApplied=false;const focusTarget=()=>{const f=String(root.dataset.focus||'').trim();if(!f)return null;const map={sales:'overview',orders:'overview',avg_ticket:'overview',overview:'overview',operations:'operations',inventory:'inventory',margin:'margin',financial:'financial',activity:'activity',tenders:'tenders',trend:'trends',top:'trends',item_sales:'item-sales'};return map[f]||null};function applyInitialFocus(){if(initialFocusApplied)return;initialFocusApplied=true;/* Initial URL/focus resolved by setupReportSections; keep any later tab selection. */}
function renderSafe(key,fn,failures){if(reportAvailableSections&&['operations','inventory','margin','financial','tenders'].includes(key)&&!reportAvailableSections.includes(key))return true;try{fn();return true}catch(e){console.error(`[reports:${key}]`,e);failures.push(key);return false}}
async function load(){
  const f=$('[data-report-form]');if(!f)return;
  const requestId=++reportRequestId;
  if(!validateReportRange()){
    reportInvalid=true;loadedRangeKey='';applyReportSection();updateExportHref();
    status('تاریخ‌های گزارش را اصلاح کنید.',true);root.removeAttribute('aria-busy');
    const invalid=reportDateDisplay('from')?.getAttribute('aria-invalid')==='true'?reportDateDisplay('from'):reportDateDisplay('to');
    invalid?.focus();return;
  }
  const q=new URLSearchParams({from:f.elements.from.value,to:f.elements.to.value});
  reportInvalid=true;loadedRangeKey='';applyReportSection();updateExportHref();closeKpiDrilldown(false);
  if($('[data-activity-form]')){
    ++activityState.requestId;activityState.loading=false;activityState.offset=0;activityState.initialized=false;activityState.filtersDirty=false;closeActivityDetail();
    $('[data-activity-list]')?.replaceChildren();$('[data-activity-summary]')?.replaceChildren();
    const more=$('[data-activity-more]');if(more)more.hidden=true;
  }
  root.setAttribute('aria-busy','true');status('');
  try{
    const j=await request(q,{emitMeta:false});if(requestId!==reportRequestId)return;
    if(j.staff_meta)window.SoknaStaffRuntime?.emitMeta?.('reports',j.staff_meta);
    const x=j.report||{},summary=x.summary||{},box=$('[data-summary]'),P=window.SoknaStaffDataPanels,failures=[];
    reportInvalid=false;loadedRangeKey=q.toString();reportAvailableSections=x.available_sections||null;reportCoverage(x,j.staff_meta);
    renderSafe('summary',()=>{
      if(P)P.renderReportMetrics(box,x,{onDrilldown:key=>renderKpiDrilldown(key,x)});
      else box.replaceChildren(metric('فروش خالص',displayMoney(summary.net_sales),'پس از تخفیف و برگشت','success'),metric('میانگین فاکتور',invoiceAverageText(summary),'خالص هر فاکتور نهایی'),metric('عملیات پرداخت',reportCount(summary,'completed_settlements')===null?'—':L.integer(reportCount(summary,'completed_settlements')),'اسناد پرداخت','info'),metric('سفارش',L.integer(summary.order_count),'سفارش ثبت‌شده'),metric('هزینه خالص',displayMoney(summary.net_expenses),'هزینه ثبت‌شده','warning'),metric('برگشت سند',L.integer(summary.reversals||0),'اسناد برگشتی'));
    },failures);
    renderSafe('settlement_reconciliation',()=>renderSettlementReconcile(summary),failures);
    renderSafe('order_mix',()=>renderOrderMix(summary),failures);
    renderSafe('destinations',()=>renderDestinations(x.destinations||[]),failures);
    renderSafe('operations',()=>renderOperations(x.operations||{}),failures);
    renderSafe('inventory',()=>renderInventory(x.inventory||{}),failures);
    renderSafe('margin',()=>renderMargin(x.margin||{}),failures);
    renderSafe('financial',()=>renderFinancialContext(x.financial_context||{}),failures);
    renderSafe('tenders',()=>renderTenders(x.tenders||{}),failures);
    renderSafe('daily',()=>renderDaily(x.daily||[]),failures);
    renderSafe('top_items',()=>renderTop(x.top_items||[]),failures);
    if(requestId!==reportRequestId)return;
    applyInitialFocus();applyReportSection();updateExportHref();
    if(failures.length)status('بخشی از گزارش کامل نمایش داده نشد. دوباره «نمایش گزارش» را بزنید.',true);
  }catch(e){
    if(requestId!==reportRequestId)return;
    console.error('[reports:load]',e);reportInvalid=true;loadedRangeKey='';applyReportSection();updateExportHref();
    status(e.message||'گزارش دریافت نشد. دوباره تلاش کنید.',true);
  }finally{if(requestId===reportRequestId)root.removeAttribute('aria-busy')}
}
function iso(d){const y=d.getFullYear(),m=String(d.getMonth()+1).padStart(2,'0'),day=String(d.getDate()).padStart(2,'0');return `${y}-${m}-${day}`}
function validReportDate(v){return /^\d{4}-\d{2}-\d{2}$/.test(v)&&Number.isFinite(Date.parse(v+'T12:00:00Z'))&&new Date(v+'T12:00:00Z').toISOString().slice(0,10)===v;}
function reportDateDisplay(name){const source=field($('[data-report-form]'),name);return source?.nextElementSibling?.querySelector('.sc-jalali-date')||null}
function setReportDateError(name,message=''){
  const form=$('[data-report-form]'),source=field(form,name),display=reportDateDisplay(name),error=$(`[data-report-date-error="${name}"]`),ids=`report-range-${name}-hint report-range-${name}-error`;
  if(error){error.textContent=message||'';error.hidden=!message}
  source?.setAttribute('aria-describedby',ids);
  if(message)source?.setAttribute('aria-invalid','true');else source?.removeAttribute('aria-invalid');
  if(display){display.setAttribute('aria-describedby',ids);if(message)display.setAttribute('aria-invalid','true');else display.removeAttribute('aria-invalid')}
}
function syncReportDateA11y(){
  const form=$('[data-report-form]');if(!form)return;
  for(const name of ['from','to']){const source=field(form,name),display=reportDateDisplay(name),ids=`report-range-${name}-hint report-range-${name}-error`;source?.setAttribute('aria-describedby',ids);display?.setAttribute('aria-describedby',ids)}
}
function rangeValuesValid(from,to){
  if((from&&!validReportDate(from))||(to&&!validReportDate(to)))return false;
  if(from&&to){if(from>to)return false;const days=(Date.parse(to+'T12:00:00Z')-Date.parse(from+'T12:00:00Z'))/86400000;if(!Number.isInteger(days)||days>365)return false}
  return true;
}
function validateReportRange(){
  const form=$('[data-report-form]');if(!form)return true;
  const values={from:String(form.elements.from.value||''),to:String(form.elements.to.value||'')};let valid=true;
  for(const name of ['from','to']){
    const display=reportDateDisplay(name),raw=display?.value?.trim()||'',value=values[name];
    const message=raw&&display&&!display.checkValidity()?(display.validationMessage||'تاریخ شمسی معتبر نیست.'):value&&!validReportDate(value)?'تاریخ معتبر نیست.':'';
    setReportDateError(name,message);if(message)valid=false;
  }
  if(valid&&values.from&&values.to&&values.from>values.to){setReportDateError('to','تاریخ پایان نباید پیش از تاریخ شروع باشد.');valid=false}
  if(valid&&values.from&&values.to){
    const days=(Date.parse(values.to+'T12:00:00Z')-Date.parse(values.from+'T12:00:00Z'))/86400000;
    if(!Number.isInteger(days)||days>365){setReportDateError('to','حداکثر بازه مجاز ۳۶۶ روز است.');valid=false}
  }
  return valid;
}
function reportCivilToday(){const v=String(L.civilDateNow?.('Asia/Tehran')||'');return validReportDate(v)?v:'';}
function syncReportRangePreset(){const f=$('[data-report-form]');if(!f)return;const from=String(f.elements.from.value||''),to=String(f.elements.to.value||''),today=reportCivilToday();let days=0;if(today&&to===today&&validReportDate(from)){const delta=(Date.parse(to+'T12:00:00Z')-Date.parse(from+'T12:00:00Z'))/86400000;if(Number.isInteger(delta)&&delta>=0)days=delta+1;}$$('[data-range-days]').forEach(b=>{const active=days>0&&days===Number(b.dataset.rangeDays);b.classList.toggle('is-active',active);b.setAttribute('aria-pressed',String(active));});}
function setRange(days,button){const f=$('[data-report-form]'),endText=reportCivilToday();if(!endText||![1,7,30].includes(days)){status('تاریخ تقویمی امروز قابل تأیید نیست.',true);return;}const end=new Date(endText+'T12:00:00Z'),start=new Date(end);start.setUTCDate(end.getUTCDate()-days+1);f.elements.to.value=endText;f.elements.from.value=start.toISOString().slice(0,10);root.dispatchEvent(new Event('sokna:report-range-invalidated'));syncReportRangePreset();updateExportHref();load()}
setupItemSales();$('[data-report-form]').addEventListener('submit',e=>{e.preventDefault();syncReportRangePreset();load()});$$('[data-range-days]').forEach(b=>b.addEventListener('click',()=>setRange(Number(b.dataset.rangeDays||7),b)));const rangeForm=$('[data-report-form]');function invalidateRange(){syncReportRangePreset();const valid=validateReportRange();++reportRequestId;reportInvalid=true;loadedRangeKey='';++activityState.requestId;activityState.loading=false;activityState.offset=0;activityState.initialized=false;closeActivityDetail();root.removeAttribute('aria-busy');applyReportSection();updateExportHref();status(valid?'بازه تغییر کرده است؛ برای نمایش و دریافت خروجی، گزارش جدید را دریافت کنید.':'تاریخ‌های گزارش را اصلاح کنید.',!valid);}rangeForm.addEventListener('input',invalidateRange);rangeForm.addEventListener('change',invalidateRange);syncReportDateA11y();syncReportRangePreset();const af=$('[data-activity-form]');if(af){af.addEventListener('submit',e=>{e.preventDefault();if(!reportInvalid)loadActivity(true)});const invalidateActivity=()=>{++activityState.requestId;activityState.loading=false;activityState.offset=0;activityState.initialized=false;activityState.filtersDirty=true;activityState.scope='';const more=$('[data-activity-more]'),err=$('[data-activity-error]');if(more)more.hidden=true;$('[data-activity-list]')?.replaceChildren();$('[data-activity-summary]')?.replaceChildren();if(err){err.textContent='فیلتر فعالیت تغییر کرده است؛ گزارش فعالیت را دوباره دریافت کنید.';err.hidden=false}};af.addEventListener('input',invalidateActivity);af.addEventListener('change',invalidateActivity);}const more=$('[data-activity-more]');if(more)more.addEventListener('click',()=>loadActivity(false));const exportBtn=$('[data-export-current]'),auditExportBtn=$('[data-export-with-activity]'),analyticalBtn=$('[data-export-analytical]'),exportLinks=[exportBtn,auditExportBtn,analyticalBtn].filter(Boolean),exportOrigins=new Map(exportLinks.map(b=>[b,b.getAttribute('href')||''])),departmentLinks=$$('[data-report-department]'),departmentOrigins=new Map(departmentLinks.map(link=>[link,link.dataset.baseHref||link.getAttribute('href')||'']));
function updateExportHref(){
  const f=$('[data-report-form]'),from=String(f.elements.from.value||''),to=String(f.elements.to.value||''),base=new URLSearchParams({from,to}),ready=!reportInvalid&&loadedRangeKey===base.toString(),valid=validateReportRange()&&rangeValuesValid(from,to);
  for(const link of departmentLinks){
    if(!valid||!ready){link.removeAttribute('href');link.setAttribute('aria-disabled','true');link.tabIndex=-1;link.title=!valid?'تاریخ‌های گزارش را اصلاح کنید.':'ابتدا گزارش همین بازه را دریافت کنید.';continue}
    const applied=new URLSearchParams(loadedRangeKey),appliedFrom=applied.get('from')||'',appliedTo=applied.get('to')||'';
    const url=new URL(departmentOrigins.get(link),document.baseURI);url.search='?'+applied.toString();link.href=url.href;
    link.removeAttribute('aria-disabled');link.tabIndex=0;link.removeAttribute('title');
    link.setAttribute('aria-label',`فروش بخش‌ها؛ بازه ${appliedFrom?L.date(appliedFrom):'پیش‌فرض'} تا ${appliedTo?L.date(appliedTo):'پیش‌فرض'}`);
  }
  for(const b of exportLinks){
    b.setAttribute('aria-disabled',ready?'false':'true');b.tabIndex=ready?0:-1;b.title=ready?'':'ابتدا گزارش همین بازه را دریافت کنید.';
    if(!ready){b.removeAttribute('href');continue}
    const q=new URLSearchParams(base);
    if(b===exportBtn)q.set('include_activity','0');
    if(b===auditExportBtn){q.set('include_activity','1');const af=$('[data-activity-form]');if(af){if(af.elements.actor_id.value)q.set('actor_id',af.elements.actor_id.value);if(af.elements.family.value)q.set('family',af.elements.family.value);if(af.elements.q.value.trim())q.set('q',af.elements.q.value.trim())}}
    const url=new URL(exportOrigins.get(b),document.baseURI);url.search=q.toString();b.href=url.href;
  }
}
let exportInFlight=false;
async function downloadReport(b){if(b.getAttribute('aria-disabled')==='true'||!b.href){status('ابتدا گزارش همین بازه را دریافت کنید.',true);return}if(exportInFlight)return;exportInFlight=true;b.setAttribute('aria-busy','true');try{const res=await fetch(b.href,{credentials:'same-origin',cache:'no-store'});const type=res.headers.get('content-type')||'';if(!res.ok||!type.includes('application/vnd.openxmlformats-officedocument.spreadsheetml.sheet')){let message='دریافت فایل انجام نشد. دوباره تلاش کنید.';if(type.includes('application/json')){const body=await res.json();if(typeof body.message==='string')message=body.message;}throw new Error(message)}const blob=await res.blob(),disposition=res.headers.get('content-disposition')||'',name=(disposition.match(/filename="?([a-zA-Z0-9_.-]+\.xlsx)"?/i)||[])[1]||'sokna-report.xlsx',url=URL.createObjectURL(blob),link=document.createElement('a');link.href=url;link.download=name;document.body.append(link);link.click();link.remove();setTimeout(()=>URL.revokeObjectURL(url),60000)}catch(e){status(e.message||'دریافت فایل انجام نشد.',true)}finally{exportInFlight=false;b.removeAttribute('aria-busy')}}
if(exportLinks.length){for(const b of exportLinks)b.addEventListener('click',e=>{e.preventDefault();void downloadReport(b)});root.addEventListener('input',e=>{if(e.target.closest('[data-report-form],[data-activity-form]'))updateExportHref()});root.addEventListener('change',e=>{if(e.target.closest('[data-report-form],[data-activity-form]'))updateExportHref()});}updateExportHref();const ppf=$('[data-purchase-price-filters]');if(ppf)ppf.addEventListener('change',()=>renderPurchasePriceChanges(purchasePriceData,false));
function reportCoverage(x,meta){let notice=$('[data-remote-report-coverage]');if(!notice){notice=el('div','sc-alert sc-alert--info');notice.dataset.remoteReportCoverage='';notice.setAttribute('role','status');(root.querySelector('[data-report-section-nav]')||root.firstElementChild)?.before(notice)}
// Public read models carry independent replication/freshness evidence. A HTTP 200
// with stale model bytes is not proof that the chosen date range is current.
const at=meta?.generated_at||x.generated_at||'';
const freshness=meta?.freshness||{},reason=String(freshness.reason||'');
const lag=meta?.stale===true||freshness.stale===true;
let diagnostic='';
if(lag){
  if(reason==='replication_lag')diagnostic='تغییرات ثبت‌شده در سیستم اصلی کافه هنوز به نسخه آنلاین نرسیده‌اند؛ مبالغ این صفحه ممکن است ناقص باشند.';
  else if(reason==='local_heartbeat_stale')diagnostic='ارتباط با سیستم اصلی کافه به‌روز نیست؛ آخرین گزارش ذخیره‌شده نمایش داده می‌شود.';
  else diagnostic='تازگی گزارش تأیید نشده است؛ داده‌های نمایشی ممکن است مربوط به قبل باشند.';
}else if(meta&&freshness.mode==='projection_cursor_v1'&&reason==='replication_verified'){
  diagnostic='شمارهٔ همگام‌سازی گزارش با وضعیت ثبت‌شده در سیستم اصلی کافه تطبیق دارد.';
}
// Replication of report data is independent of the general connection dot.
// Never describe unmeasured, pending operations as if they actually exist.
const coverage=x.coverage||{};
const coverageIncomplete=coverage.complete===false||coverage.partial===true||coverage.stale===true;
const verified=!lag&&!coverageIncomplete&&Boolean(meta)&&freshness.mode==='projection_cursor_v1'&&reason==='replication_verified';
const needsAttention=lag||coverageIncomplete;
notice.hidden=!meta&&!x.coverage;
notice.className='sc-alert '+(needsAttention?'sc-alert--warning':'sc-alert--info');
notice.dataset.reportSyncState=needsAttention?'stale':(verified?'verified':'unverified');
notice.setAttribute('role',needsAttention?'alert':'status');
const details=[diagnostic,at?`زمان تولید گزارش در سیستم اصلی کافه: ${L.instantDateTime?L.instantDateTime(at):at}`:'',coverage.message||''].filter(Boolean).join(' ');
notice.replaceChildren();
if(needsAttention){
  // A stale/partial financial report is a visible warning, never folded away.
  notice.textContent=details||'پوشش داده‌های گزارش کامل یا به‌روز نیست؛ ارقام را قطعی تلقی نکنید.';
}else{
  // A normal informational banner occupies one compact row on ALL screen sizes.
  // The detail is still reachable by touch, mouse and keyboard.
  const disclosure=el('details','sc-report-coverage-detail');
  const title=verified?'ⓘ داده‌های گزارش همگام است':(meta?'ⓘ وضعیت تازگی گزارش نیازمند بررسی است':'ⓘ وضعیت پوشش داده‌های گزارش');
  const summary=el('summary','',title);
  const body=el('p','',details||'جزئیات پوشش بیشتری برای این گزارش ثبت نشده است.');
  disclosure.append(summary,body);notice.append(disclosure);
}

for(const section of $$('[data-report-section]')){const supported=!reportAvailableSections||reportAvailableSections.includes(section.dataset.reportSection);let message=section.querySelector('[data-report-unavailable]');if(!supported&&!message){message=el('div','sc-alert sc-alert--info',(x.restricted_sections||[]).includes(section.dataset.reportSection)?'مجوز مشاهده بهای مواد و حاشیه مشارکت فعال نیست.':'تحلیل تفصیلی این بازه همگام نشده است. خلاصه فروش و روند را می‌توانی ببینی.');message.dataset.reportUnavailable='';section.prepend(message)}if(message){message.hidden=supported;if(!supported)message.textContent=(x.restricted_sections||[]).includes(section.dataset.reportSection)?'مجوز مشاهده بهای مواد و حاشیه مشارکت فعال نیست.':'تحلیل تفصیلی این بازه همگام نشده است. خلاصه فروش و روند را می‌توانی ببینی.';}for(const child of [...section.children]){if(child===message)continue;if(!supported){if(!reportHiddenBefore.has(child))reportHiddenBefore.set(child,child.hidden);child.hidden=true}else if(reportHiddenBefore.has(child)){child.hidden=reportHiddenBefore.get(child);reportHiddenBefore.delete(child)}}}}


// Named report views are stored server-side, scoped by the authenticated user identity.
// Rendering a view never grants reporting capabilities or caches financial results.
function setupNamedReportViews(){
 const panel=$('[data-report-saved-views]'),list=$('[data-report-view-list]'),nameField=$('[data-report-view-name]'),save=$('[data-report-view-save]'),remove=$('[data-report-view-delete]'),feedback=$('[data-report-view-status]');
 if(!panel||!list||!nameField||!save||!remove)return;
 let cfg=window.__SOKNA_UI_PREFERENCES__;
 if(!cfg){try{cfg=JSON.parse(document.getElementById('sokna-ui-preferences-config')?.textContent||'{}')}catch{cfg={}}}
 if(!cfg?.endpoint){(panel.closest('.sc-report-view-disclosure')||panel).hidden=true;return}
 const dateIsValid=v=>/^\d{4}-\d{2}-\d{2}$/.test(v)&&Number.isFinite(Date.parse(v+'T00:00:00Z'))&&new Date(v+'T00:00:00Z').toISOString().slice(0,10)===v;
 const sections=new Set($$('[data-report-section]').map(x=>x.dataset.reportSection));
 let views=[],busy=false;
 const note=(text,error=false)=>{feedback.textContent=text;feedback.classList.toggle('sc-text-danger',error)};
 const render=selected=>{list.replaceChildren(new Option('انتخاب نما…',''));for(const v of views)list.append(new Option(v.name,v.name));list.value=views.some(v=>v.name===selected)?selected:'';remove.disabled=!list.value||busy};
 const setBusy=v=>{busy=v;save.disabled=v;remove.disabled=v||!list.value;list.disabled=v;nameField.disabled=v};
 const read=async()=>{const r=await fetch(cfg.endpoint,{credentials:'same-origin',cache:'no-store',headers:{Accept:'application/json'}});if(!r.ok)throw new Error('دریافت نماها از سرور انجام نشد.');const j=await r.json();if(!j?.success||!Array.isArray(j.preferences?.report_views)&&j.preferences?.report_views!==undefined)throw new Error('پاسخ سرور نامعتبر است.');return Array.isArray(j.preferences?.report_views)?j.preferences.report_views:[]};
 const persist=async next=>{
   const body={preferences:{report_views:next}};if(cfg.csrf)body.csrf_token=cfg.csrf;
   const r=await fetch(cfg.endpoint,{method:'POST',credentials:'same-origin',cache:'no-store',headers:{'Content-Type':'application/json',Accept:'application/json'},body:JSON.stringify(body)});
   if(!r.ok)throw new Error(r.status===401||r.status===403?'نشست یا مجوز تغییر تنظیمات معتبر نیست.':'ذخیره نما روی سرور انجام نشد.');
   const j=await r.json();if(!j?.success||!Array.isArray(j.preferences?.report_views))throw new Error('تأیید ذخیره از سرور دریافت نشد.');
   views=j.preferences.report_views;return views;
 };
 const current=()=>{
   const form=$('[data-report-form]'),from=String(form?.elements.from.value||''),to=String(form?.elements.to.value||'');
   if(!dateIsValid(from)||!dateIsValid(to)||from>to)throw new Error('بازه تاریخ گزارش معتبر نیست.');
   const section=sections.has(reportSectionKey)?reportSectionKey:'overview';
   const af=$('[data-activity-form]'),filters={};
   if(af){if(af.elements.actor_id?.value)filters.activity_actor_id=Number(af.elements.actor_id.value);if(af.elements.family?.value)filters.activity_family=af.elements.family.value;if(af.elements.q?.value?.trim())filters.activity_q=af.elements.q.value.trim();}
   const detail={items:[],filters};root.dispatchEvent(new CustomEvent('sokna:report-view-capture',{detail}));
   return {from,to,section,items:Array.isArray(detail.items)?detail.items.slice(0,30):[],filters:detail.filters};
 };
 const update=async(action)=>{if(busy)return;setBusy(true);try{
   views=await read();
   if(action==='save'){
     const name=nameField.value.trim().replace(/\s+/g,' ');
     if(!name||[...name].length>48)throw new Error('نام نما باید بین ۱ تا ۴۸ نویسه باشد.');
     const content=current();
     const next=views.filter(v=>v.name!==name);
     if(next.length>=12)throw new Error('حداکثر ۱۲ نمای نام‌دار می‌توان ذخیره کرد. ابتدا یک نما را حذف کنید.');
     next.push({name,...content});await persist(next);
     if(!views.some(v=>v.name===name))throw new Error('سرور نمای جدید را نپذیرفت.');
     render(name);note('نما روی سرور ذخیره شد؛ می‌توانید از مرورگر دیگری با همین حساب بازیابی کنید.');
   }else if(action==='delete'){
     const target=list.value;if(!target||!views.some(v=>v.name===target))throw new Error('ابتدا یک نمای معتبر انتخاب کنید.');
     await persist(views.filter(v=>v.name!==target));
     if(views.some(v=>v.name===target))throw new Error('حذف نما در سرور ثبت نشد.');
     render('');note('نمای انتخابی از سرور حذف شد.');
   }
 }catch(error){note(error.message||'عملیات نما انجام نشد.',true)}finally{setBusy(false)}};
 save.addEventListener('click',()=>update('save'));
 remove.addEventListener('click',()=>update('delete'));
 list.addEventListener('change',()=>{
   remove.disabled=!list.value;const v=views.find(x=>x.name===list.value);if(!v)return;
   if(!dateIsValid(v.from)||!dateIsValid(v.to)||v.from>v.to||!sections.has(v.section)){note('نمای ذخیره‌شده برای دسترسی فعلی معتبر نیست.',true);return}
   const form=$('[data-report-form]');form.elements.from.value=v.from;form.elements.to.value=v.to;
   nameField.value=v.name;
   reportInvalid=true;syncReportRangePreset();updateExportHref();applyReportSection(v.section,{historyMode:true});
   const af=$('[data-activity-form]'),filters=v.filters||{};
   if(af){if(af.elements.actor_id){af.elements.actor_id.value=filters.activity_actor_id?String(filters.activity_actor_id):'';}if(af.elements.family)af.elements.family.value=filters.activity_family||'';if(af.elements.q)af.elements.q.value=filters.activity_q||'';}
   root.dispatchEvent(new CustomEvent('sokna:report-view-restore',{detail:{items:v.items||[],filters}}));
   load();note('نما بازیابی شد؛ گزارش به‌روز از سرور خوانده می‌شود.');
 });
 read().then(rows=>{views=rows;render('')}).catch(error=>note(error.message||'نماها دریافت نشدند.',true));
}

setupReportSections();setupNamedReportViews();load();
})();
