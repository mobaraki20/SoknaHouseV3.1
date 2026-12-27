(()=>{
'use strict';
const root=document.querySelector('[data-reports] [data-foodcost-pricing]');if(!root)return;
const reports=document.querySelector('[data-reports]');
const api=String(reports?.dataset.api||'');
const $=selector=>root.querySelector(selector);
const L=window.SoknaLocale||{integer:n=>new Intl.NumberFormat('fa-IR').format(n),money:n=>`${new Intl.NumberFormat('fa-IR').format(n)} تومان`};
const pageSize=25;
let rows=[],loading=false,loaded=false,page=1;
const labels={known:'محاسبه کامل',estimated:'برآوردی',partial:'هزینه یا دستور مصرف ناقص',missing_recipe:'بدون دستور مصرف',bundle_needs_review:'ترکیب نیازمند بررسی'};
const formatCount=n=>L.integer(Number(n)||0);
function cell(tr,label,value){
  const td=document.createElement('td');td.dataset.label=label;td.textContent=String(value??'—');tr.append(td);return td;
}
function status(message){
  const el=$('[data-pricing-status]');if(!el)return;el.hidden=!message;el.textContent=message||'';
}
function normalizeText(value){
  return String(value??'').toLocaleLowerCase('fa-IR').replace(/[ي]/g,'ی').replace(/[ك]/g,'ک')
    .replace(/[۰-۹٠-٩]/g,x=>String(x.charCodeAt(0)-(x.charCodeAt(0)>=1776?1776:1632)))
    .replace(/[\u200c\-_]/g,' ').replace(/\s+/g,' ').trim();
}
function filtered(){
  const q=normalizeText($('[data-pricing-search]')?.value||''),filter=$('[data-pricing-filter]')?.value||'all',sort=$('[data-pricing-sort]')?.value||'ratio';
  const result=rows.filter(r=>{
    const text=normalizeText(`${r.name} ${r.sku} ${r.variant_label} ${r.category_name}`);
    if(q&&!text.includes(q))return false;
    if(filter==='known'&&r.cost_status!=='known')return false;
    if(filter==='estimated'&&r.cost_status!=='estimated')return false;
    if(filter==='needs_review'&&['known','estimated'].includes(r.cost_status))return false;
    return true;
  });
  result.sort((a,b)=>sort==='name'?String(a.name).localeCompare(String(b.name),'fa')
    :sort==='price'?Number(b.price||0)-Number(a.price||0)
    :((b.food_cost_percent===null?-1:Number(b.food_cost_percent))-(a.food_cost_percent===null?-1:Number(a.food_cost_percent)))||String(a.name).localeCompare(String(b.name),'fa'));
  return result;
}
function money(n){return n===null||n===undefined?'—':L.money(n)}
function renderOverview(){
  const box=$('[data-pricing-overview]');if(!box)return;box.replaceChildren();
  const known=rows.filter(x=>x.cost_status==='known').length,estimated=rows.filter(x=>x.cost_status==='estimated').length,missing=rows.length-known-estimated;
  for(const [label,number,note] of [['هزینه کامل',known,'برآورد هزینه با اطلاعات فعلی امکان‌پذیر است'],['برآوردی',estimated,'دادهٔ هزینه یا مقدار نیاز به بررسی دارد'],['ناقص یا نامشخص',missing,'ابتدا مواد مصرفی و هزینهٔ خرید را کامل کنید']]){
    const item=document.createElement('div');item.className='sc-pricing-overview__item';
    const small=document.createElement('small');small.textContent=label;
    const strong=document.createElement('strong');strong.textContent=formatCount(number);
    const help=document.createElement('span');help.textContent=note;item.append(small,strong,help);box.append(item);
  }
}
function renderPager(total){
  const pager=$('[data-pricing-pager]');if(!pager)return;pager.replaceChildren();
  const pages=Math.max(1,Math.ceil(total/pageSize));
  if(total<=pageSize){pager.hidden=true;return}
  pager.hidden=false;
  const previous=document.createElement('button');previous.type='button';previous.className='sc-button sc-button--secondary';
  previous.textContent='صفحه قبل';previous.setAttribute('aria-label','رفتن به صفحه قبل');previous.disabled=page<=1;
  previous.addEventListener('click',()=>{if(page>1){page--;render()}});
  const current=document.createElement('span');current.className='sc-badge';current.setAttribute('aria-current','page');current.setAttribute('aria-live','polite');
  current.textContent=`صفحه ${formatCount(page)} از ${formatCount(pages)}`;
  const next=document.createElement('button');next.type='button';next.className='sc-button sc-button--secondary';
  next.textContent='صفحه بعد';next.setAttribute('aria-label','رفتن به صفحه بعد');next.disabled=page>=pages;
  next.addEventListener('click',()=>{if(page<pages){page++;render()}});
  pager.append(previous,current,next);
}
function render(){
  renderOverview();const body=$('[data-pricing-rows]');if(!body)return;body.replaceChildren();
  const list=filtered(),pages=Math.max(1,Math.ceil(list.length/pageSize));page=Math.min(page,pages);
  const start=(page-1)*pageSize,visible=list.slice(start,start+pageSize),end=start+visible.length,count=$('[data-pricing-count]');
  if(count)count.textContent=list.length?`نمایش ${formatCount(start+1)} تا ${formatCount(end)} از ${formatCount(list.length)} ردیف`:`۰ ردیف مطابق فیلترها از ${formatCount(rows.length)} ردیف فعال`;
  if(!list.length){
    const tr=document.createElement('tr'),td=document.createElement('td');td.colSpan=7;td.textContent='محصولی با این فیلتر پیدا نشد.';tr.append(td);body.append(tr);
    renderPager(0);return;
  }
  for(const item of visible){
    const tr=document.createElement('tr');
    cell(tr,'محصول / سایز',[item.name,item.variant_label,item.sku].filter(Boolean).join(' · '));
    cell(tr,'قیمت فروش',money(item.price));
    cell(tr,'هزینه مواد',money(item.ingredient_cost));
    cell(tr,'سهم هزینه مواد',item.food_cost_percent===null?'—':`${new Intl.NumberFormat('fa-IR',{maximumFractionDigits:1}).format(Number(item.food_cost_percent))}٪`);
    cell(tr,'فاصله',money(item.price_minus_ingredients));
    cell(tr,'کیفیت داده',labels[item.cost_status]||'نامشخص');
    cell(tr,'تاریخ مبنا',item.oldest_cost_updated_at?(L.date?.(String(item.oldest_cost_updated_at).slice(0,10))||'—'):'—');
    body.append(tr);
  }
  renderPager(list.length);
}
async function refresh(){
  if(loading||root.hidden)return;loading=true;loaded=false;page=1;
  const exportButton=$('[data-pricing-export]');if(exportButton)exportButton.disabled=true;
  status('در حال دریافت قیمت‌گذاری…');
  try{
    const u=new URL(api,location.href);u.searchParams.set('action','pricing');
    const res=await fetch(u.toString(),{method:'GET',credentials:'same-origin',cache:'no-store'});
    if(!res.ok)throw Error(res.status===403?'برای گزارش قیمت‌گذاری دسترسی کافی ندارید.':'خطا در دریافت قیمت‌گذاری');
    const j=await res.json();if(j.success!==true||!Array.isArray(j.pricing?.items))throw Error('داده قیمت‌گذاری نامعتبر است.');
    rows=j.pricing.items;loaded=true;status('');
    const restore=window.SoknaUI?.captureScroll?.(root);render();restore?.();
    const btn=$('[data-pricing-export]');if(btn)btn.disabled=false;
  }catch(e){
    status(e.message||'دریافت گزارش فعلاً ممکن نیست.');rows=[];loaded=false;
    $('[data-pricing-overview]')?.replaceChildren();$('[data-pricing-rows]')?.replaceChildren();
    const count=$('[data-pricing-count]');if(count)count.textContent='اطلاعات قابل تأیید نیست';
    const pager=$('[data-pricing-pager]');if(pager){pager.replaceChildren();pager.hidden=true}
    const btn=$('[data-pricing-export]');if(btn)btn.disabled=true;
  }finally{loading=false}
}
function exportCsv(){
  if(!loaded||loading||root.hidden)return;
  const header=['کد','محصول','سایز','دسته','قیمت فروش','بهای مواد','سهم هزینه مواد (درصد)','فاصله قیمت و مواد','وضعیت','مبنای هزینه'],list=filtered();
  const f=v=>{let s=String(v??'');if(/^[\s\u200b-\u200f\ufeff]*[=+\-@]/.test(s)||/^[\t\r]/.test(s))s="'"+s;return '"'+s.replaceAll('"','""')+'"'};
  const lines=[header,...list.map(r=>[r.sku,r.name,r.variant_label,r.category_name,r.price,r.ingredient_cost,r.food_cost_percent,r.price_minus_ingredients,labels[r.cost_status]||r.cost_status,r.oldest_cost_updated_at])];
  const blob=new Blob(['\uFEFF',lines.map(row=>row.map(f).join(',')).join('\r\n')],{type:'text/csv;charset=utf-8'});
  const href=URL.createObjectURL(blob),a=document.createElement('a');a.href=href;a.download='sokna-current-catalog-food-cost.csv';a.hidden=true;
  document.body.append(a);a.click();a.remove();setTimeout(()=>URL.revokeObjectURL(href),3000);
}
$('[data-pricing-search]')?.addEventListener('input',()=>{page=1;if(loaded&&!loading)render()});
$('[data-pricing-filter]')?.addEventListener('change',()=>{page=1;if(loaded&&!loading)render()});
$('[data-pricing-sort]')?.addEventListener('change',()=>{page=1;if(loaded&&!loading)render()});
$('[data-pricing-export]')?.addEventListener('click',exportCsv);
$('[data-pricing-refresh]')?.addEventListener('click',refresh);
function ensurePricingLoaded(){if(!root.hidden&&!loaded&&!loading)void refresh()}
reports.addEventListener('sokna:report-section-visible',ensurePricingLoaded);
const exportButton=$('[data-pricing-export]');if(exportButton)exportButton.disabled=true;
const pager=$('[data-pricing-pager]');if(pager)pager.hidden=true;
ensurePricingLoaded();
})();