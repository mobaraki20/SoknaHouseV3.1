(()=>{'use strict';
const root=document.querySelector('[data-public-invoices]');if(!root)return;
const find=s=>root.querySelector(s),list=find('[data-invoice-list]'),detail=find('[data-invoice-detail]');
const form=find('[data-invoice-history-form]'),scope=find('[data-invoice-scope]'),error=find('[data-invoice-error]'),more=find('[data-invoice-more]');
const fmt=n=>new Intl.NumberFormat('fa-IR').format(Number(n)||0),money=n=>fmt(n)+' تومان';
const wrap=(tag,cls='',str='')=>{const n=document.createElement(tag);if(cls)n.className=cls;n.textContent=str;return n};
const date=s=>{const d=String(s||'');return d?(window.SoknaLocale?.date?.(d)||d.replace(/-/g,'/').replace(/[0-9]/g,x=>'۰۱۲۳۴۵۶۷۸۹'[Number(x)])):'—'};
const fail=m=>{error.hidden=false;error.textContent=m};
const clear=()=>{error.textContent='';error.hidden=true};
let page=0,hasMore=false,loading=false,filters={},seq=0,detailSeq=0;
const updateMore=()=>{more.hidden=!hasMore;more.disabled=loading};
const query=(action,other={})=>{const url=new URL(root.dataset.api,location.href);url.searchParams.set('action',action);Object.entries(other).forEach(([k,v])=>{if(v!==undefined&&v!==''&&v!==null)url.searchParams.set(k,String(v))});return url};
async function loadApi(action,args){const response=await fetch(query(action,args),{credentials:'same-origin',cache:'no-store',headers:{'Accept':'application/json'}});const j=await response.json();if(!response.ok||j.success===false)throw new Error(j.message||'دریافت اطلاعات مالی انجام نشد.');return j;}
const statusLabel=r=>window.SoknaStaffDataPanels.invoiceState(r);
const documentMoney=r=>window.SoknaStaffDataPanels.invoiceFinal(r);
function renderRow(r){const b=wrap('button','sc-invoice-history__row');b.type='button';b.dataset.invoiceId=String(r.id);const top=wrap('span','sc-invoice-history__head');top.append(wrap('strong','sc-canonical-id','فاکتور '+(r.invoice_number||r.id)),wrap('span','sc-invoice-history__badge',statusLabel(r)));b.append(top);const bottom=wrap('span','sc-invoice-history__body');bottom.append(wrap('small','',String(r.table_name||'میز نامشخص')+' · '+date(r.receipt_business_date)),wrap('strong','',documentMoney(r)));b.append(bottom);b.addEventListener('click',()=>showDetail(Number(r.id)));return b}
async function load(reset=true){if(!reset&&(loading||!hasMore))return;const token=++seq;clear();
 if(reset){page=0;hasMore=false;filters=Object.fromEntries(new FormData(form).entries());list.replaceChildren();detailSeq++;detail.hidden=true;detail.replaceChildren();scope.textContent='در حال دریافت محدوده اسناد…'}
 const requestedPage=page+1;loading=true;updateMore();list.setAttribute('aria-busy','true');
 try{const j=await loadApi('invoice_history',{...filters,page:requestedPage});if(token!==seq)return;const data=j.invoice_history||{},rows=data.rows||[],cov=data.coverage||{};scope.setAttribute('role','status');scope.textContent=`پوشش همگام‌شده: ${date(cov.from)} تا ${date(cov.to)}${cov.truncated?' · فقط اسناد جدیدتر منتقل شده‌اند؛ فهرست کامل نیست.':' · این آرشیو فقط محدوده نمایش‌داده‌شده را پوشش می‌دهد.'}${cov.historical_only?' · نسخه تاریخی فقط‌خواندنی؛ تغییرات بعدی تأیید نشده‌اند.':''}${cov.last_sync_at?' · آخرین همگام‌سازی: '+(window.SoknaLocale?.instantDateTime?.(cov.last_sync_at)||cov.last_sync_at):''}`;
 if(!rows.length&&reset)list.append(wrap('div','sc-empty',cov.truncated?'در بخش منتقل‌شده موردی یافت نشد؛ به علت محدودیت تعداد اسناد، نبود فاکتور در Local تأیید نمی‌شود.':'در محدوده اسناد همگام‌شده مطابق این فیلتر موردی پیدا نشد.'));
 rows.forEach(r=>list.append(renderRow(r)));page=requestedPage;hasMore=data.pagination?.has_more===true;
 }catch(e){if(token===seq){if(reset){scope.textContent=e.message;scope.setAttribute('role','alert');}else fail(e.message);}}
 finally{if(token===seq){loading=false;updateMore();list.removeAttribute('aria-busy')}}
}
async function showDetail(id){const token=++detailSeq;clear();detail.hidden=false;detail.replaceChildren(wrap('p','sc-muted','در حال دریافت سند…'));detail.scrollIntoView({behavior:'smooth',block:'nearest'});
 try{const j=await loadApi('invoice_detail',{id});if(token!==detailSeq)return;const r=j.invoice||{};if(Number(r.id)!==id)throw new Error('شناسه سند دریافت‌شده با درخواست مطابقت ندارد.');detail.replaceChildren();
 const destination=({direct:'پرداخت مستقیم',subscriber:'حساب مشتری',accommodation:'اقامتگاه'})[r.destination]||'';
 let notice='';if(r.status==='reversal'){
  const kind=r.reversal_kind==='order_partial'?'برگشت مبلغ نوبت سفارش':r.reversal_kind==='item_partial'?'برگشت بخشی از تعداد پرداخت‌شده':'برگشت کامل فاکتور';
  const source=Number(r.reversal_source_id||r.reverses_settlement_id||0),order=Number(r.cancelled_order_id||0);
  notice=kind+(source>0?' · شناسه سند اصلی: '+fmt(source):'')+(r.reversal_kind==='order_partial'&&order>0?' · نوبت: '+fmt(order):'')+(r.total!==null&&r.total!==undefined&&r.total!==''&&Number(r.total)===0?' · بدون بازپرداخت وجه؛ تعداد اقلام در گزارش فروش اصلاح شده است.':Number(r.total)>0?' · مبلغ از فروش خالص کسر شده است.':' · مبلغ برگشت در این نما نامشخص است.');
 }
 const cov=j.coverage||{},notes=[];
 if(cov.historical_only)notes.push('سند تاریخی همگام‌شده؛ تازگی و تغییرات بعدی تأیید نشده‌اند.');
 if(cov.truncated)notes.push('آرشیو محدود به اسناد جدیدتر است؛ سابقه کامل در Local قرار دارد.');
 if(r.item_lines_complete!==true)notes.push('جزئیات اقلام کامل نیست؛ مبلغ ثبت‌شده سند با جمع اقلام ناقص جایگزین نمی‌شود.');
 if(cov.last_sync_at)notes.push('آخرین همگام‌سازی: '+(window.SoknaLocale?.instantDateTime?.(cov.last_sync_at)||cov.last_sync_at));
 if(notes.length)notice=[notice,...notes].filter(Boolean).join(' · ');
 const box=window.SoknaStaffDataPanels.renderInvoiceDocument({...r,destination_label:destination},{notice,tenders:r.destination==='direct'?[]:null,tenderNote:'روش پرداخت در آرشیو همگام‌شده موجود نیست.'});
 const close=wrap('button','sc-button sc-button--secondary sc-invoice-standard__close','بستن');close.type='button';close.setAttribute('aria-label','بستن جزئیات فاکتور');close.addEventListener('click',()=>{detailSeq++;detail.hidden=true;detail.replaceChildren()});box.querySelector('.sc-invoice-standard__end').append(close);detail.append(box);
 }catch(e){if(token===detailSeq)detail.replaceChildren(wrap('div','sc-alert sc-alert--warning',e.message+' برای سابقه کامل‌تر، سیستم اصلی کافه را بررسی کنید.'))}}
form.addEventListener('submit',e=>{e.preventDefault();load(true)});
more.addEventListener('click',()=>load(false));
load(true);
const invoiceId=new URL(location.href).searchParams.get('invoice_id');if(invoiceId&&/^[1-9][0-9]{0,12}$/.test(invoiceId)){const tab=document.querySelector('a[href="#report-invoices"]');tab?.click();showDetail(Number(invoiceId))}
})();
