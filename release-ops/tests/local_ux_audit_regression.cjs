const fs=require('node:fs');
const path=require('node:path');
const vm=require('node:vm');
const assert=require('node:assert/strict');

const root=path.resolve(__dirname,'../../');
const read=p=>fs.readFileSync(path.join(root,p),'utf8');
const staffPage=read('apps/local/public/staff-consumption/index.php');
const staffJs=read('apps/local/public/assets/staff-consumption-workspace.js');
const staffService=read('apps/local/src/Domain/StaffConsumption/StaffConsumptionWorkspaceService.php');
const staffDbTest=read('release-ops/tests/local_staff_ux_mariadb.php');
const reportsMarkup=read('apps/local/resources/shared-staff-ui/reports-workspace.php');
const reportsJs=read('apps/local/public/assets/reports-workspace.js');
const department=read('apps/local/public/reports/department.php');
const pricingJs=read('apps/local/public/assets/foodcost-pricing.js');
const jalali=read('apps/local/public/assets/jalali-fields.js');
const uxCss=read('apps/local/public/assets/local-workspace-ux.css');
const tokens=read('apps/local/assets/scds/tokens.css');
const normalizer=read('apps/local/src/Search/SearchNormalizer.php');

function pass(id,label,condition){
  assert.ok(condition,id+' '+label);
  console.log('PASS '+id+' '+label);
}
function contrast(a,b){
  const lum=h=>{
    const v=h.replace('#','');
    const rgb=[0,2,4].map(i=>parseInt(v.slice(i,i+2),16)/255);
    const lin=x=>x<=0.04045?x/12.92:Math.pow((x+0.055)/1.055,2.4);
    return 0.2126*lin(rgb[0])+0.7152*lin(rgb[1])+0.0722*lin(rgb[2]);
  };
  const values=[lum(a),lum(b)].sort((x,y)=>y-x);
  return (values[0]+0.05)/(values[1]+0.05);
}
function token(block,name){
  const match=block.match(new RegExp(name+':\\s*(#[0-9a-f]{6})','i'));
  assert.ok(match,'missing token '+name);
  return match[1];
}

pass('SC-UI-001','history table is keyboard-scrollable and mobile details remain available',
  staffPage.includes('data-history-scroll tabindex="0" role="region"') &&
  uxCss.includes('overflow-x: auto;') && uxCss.includes('min-inline-size: 1120px') &&
  staffJs.includes('data-history-mobile-hidden') && staffJs.includes('historyDetails(r)'));

pass('SC-UI-002','history uses bounded pages, total counts and stale-request protection',
  staffJs.includes("limit:'30',offset:String(offset)") &&
  staffJs.includes("renderPager('[data-history-pager]'") &&
  staffJs.includes('historyRequestSeq') && staffJs.includes('page.total') &&
  staffService.includes('pagination'));

pass('SC-UI-003','optional history dates expose hints, invalid state and inline errors',
  staffPage.includes('data-history-from aria-describedby="staff-history-from-hint staff-history-from-error"') &&
  staffPage.includes('data-history-to aria-describedby="staff-history-to-hint staff-history-to-error"') &&
  staffJs.includes('function validateHistoryRange()') &&
  staffJs.includes("display.placeholder='اختیاری'"));

pass('SC-UI-004','mobile cart jump links target focusable cart panels',
  staffPage.includes('href="#staff-cart-self"') &&
  staffPage.includes('id="staff-cart-self" tabindex="-1"') &&
  staffPage.includes('href="#staff-cart-proxy"') &&
  uxCss.includes('display: inline-flex;'));

pass('SC-UI-005','benefit editor has sticky actions, guarded Escape and focus restoration',
  uxCss.includes('form[data-benefit-editor]:not([hidden])') &&
  uxCss.includes('position: sticky;') &&
  staffJs.includes('function requestCloseBenefitEditor()') &&
  staffJs.includes("event.key!=='Escape'") &&
  staffJs.includes('target.focus({preventScroll:true})'));

pass('SC-UI-006','account picker auto-loads the selected identity and guards empty selection',
  staffPage.includes('data-account-load disabled') &&
  staffJs.includes('function syncAccountLoadButton()') &&
  staffJs.includes('if(Number(select.value||0)>0)loadAccount()') &&
  staffJs.includes('data-account-empty-title'));

pass('SC-UI-007','history filters and detail cards have compact mobile disclosure',
  staffPage.includes('data-history-filter-disclosure') &&
  staffPage.includes('data-history-filter-summary') &&
  staffJs.includes('historyDisclosure.open=window.innerWidth>760') &&
  staffJs.includes("details.className='sc-history-card-details'"));

pass('RP-UI-001','department report and return link preserve the applied report range',
  reportsJs.includes('const applied=new URLSearchParams(loadedRangeKey)') &&
  department.includes("$_GET['from']") && department.includes("$_GET['to']") &&
  department.includes("http_build_query(['from'=>$effectiveFrom,'to'=>$effectiveTo])"));

pass('RP-UI-002','report section navigation wraps and supports arrow, Home and End keys',
  reportsMarkup.includes('role="tablist"') &&
  uxCss.includes('grid-template-columns:repeat(4,minmax(0,1fr))') &&
  reportsJs.includes("['ArrowRight','ArrowLeft','Home','End']"));

pass('RP-UI-003','item-sales filters clear stale results and disable export until rerun',
  reportsJs.includes('function invalidateItemSalesScope') &&
  reportsJs.includes("category?.addEventListener('change'") &&
  reportsJs.includes("family?.addEventListener('change'") &&
  reportsJs.includes("keyword?.addEventListener('input'") &&
  reportsJs.includes("exportButton.setAttribute('aria-disabled','true')"));

pass('RP-UI-004','department filters explain all-sections and keep mixed sales outside selection',
  department.includes('<legend>بخش‌های فروش (بدون انتخاب: همه)</legend>') &&
  department.includes('فروش ترکیبی در صورت وجود، جداگانه در نتیجه نمایش داده می‌شود و فیلتر مستقل نیست.') &&
  department.includes('aria-label="جدول فروش به تفکیک بخش"') &&
  department.includes('data-department-report'));

pass('RP-UI-005','export choices name XLSX files and surface JSON error messages',
  reportsMarkup.includes('Excel گزارش بازه (.xlsx)') &&
  reportsMarkup.includes('Excel همراه فعالیت‌ها (.xlsx)') &&
  reportsMarkup.includes('Excel تحلیلی کامل (.xlsx)') &&
  reportsJs.includes('application/vnd.openxmlformats-officedocument.spreadsheetml.sheet') &&
  reportsJs.includes("type.includes('application/json')"));

pass('RP-UI-006','KPI details close on Escape and restore focus to the trigger',
  reportsJs.includes('function closeKpiDrilldown(restoreFocus=true)') &&
  reportsJs.includes("document.addEventListener('keydown'") &&
  reportsJs.includes("event.key!=='Escape'") &&
  reportsJs.includes('trigger.focus({preventScroll:true})'));

pass('RP-UI-007','pricing rows are paginated and table headers remain reachable',
  pricingJs.includes('const pageSize=25') &&
  pricingJs.includes('function renderPager(total)') &&
  pricingJs.includes('data-pricing-count') &&
  uxCss.includes('.sc-pricing-table-wrap') &&
  uxCss.includes('position: sticky;'));

pass('SC-FA-001','Persian search normalization and real MariaDB regression are present',
  normalizer.includes("'ي'=>'ی'") && normalizer.includes("'ك'=>'ک'") &&
  normalizer.includes('"\\\\u{200C}"=>') &&
  staffDbTest.includes('Arabic letters and ZWNJ normalize without changing snapshot') &&
  staffDbTest.includes('literal LIKE escape and leading zero'));

const light=tokens.slice(tokens.indexOf(':root{'),tokens.indexOf(':root[data-theme="dark"]'));
const dark=tokens.slice(tokens.indexOf(':root[data-theme="dark"]'));
const lightRatio=contrast(token(light,'--sc-muted-strong'),token(light,'--sc-surface'));
const darkRatio=contrast(token(dark,'--sc-muted-strong'),token(dark,'--sc-surface'));
pass('SC-FA-002','helper contrast exceeds 4.5:1 in light and dark themes',
  lightRatio>=4.5 && darkRatio>=4.5);
console.log('INFO SC-FA-002 contrast light='+lightRatio.toFixed(2)+':1 dark='+darkRatio.toFixed(2)+':1');

pass('SC-FA-003','account empty title and explanation render as separate blocks',
  staffPage.includes('<strong data-account-empty-title>') &&
  staffPage.includes('<small data-account-empty-description>') &&
  uxCss.includes('[data-account-empty] strong') &&
  uxCss.includes('[data-account-empty] small'));

pass('RP-FA-001','report date controls stack into one column below 350px',
  uxCss.includes('@media (max-width: 350px)') &&
  uxCss.includes('grid-template-columns: minmax(0,1fr) !important;'));

pass('RP-FA-002','long KPI amounts use full-width cards and non-wrapping tabular values',
  uxCss.includes('grid-column: 1 / -1;') &&
  uxCss.includes('white-space: nowrap;') &&
  uxCss.includes('font-variant-numeric: tabular-nums;'));

pass('RP-FA-003','live report intro exposes semantic name and description with punctuation',
  reportsMarkup.includes('aria-labelledby="report-current-title"') &&
  reportsMarkup.includes('aria-describedby="report-current-description"') &&
  reportsMarkup.includes('id="report-current-title"') &&
  reportsMarkup.includes('id="report-current-description"') &&
  reportsJs.includes('heading.textContent=') && reportsJs.includes('guide[0]'));

const start=jalali.indexOf('function dateFieldName(');
const end=jalali.indexOf('\nfunction fieldLabel(',start);
assert.ok(start>=0&&end>start,'dateFieldName source function exists');
const context=vm.createContext({});
vm.runInContext(jalali.slice(start,end)+'\nglobalThis.resolveDateFieldName=dateFieldName;',context);
const resolve=context.resolveDateFieldName;
assert.equal(resolve('از'),'تاریخ شروع');
assert.equal(resolve('تا'),'تاریخ پایان');
assert.equal(resolve('از روز کاری دریافت'),'تاریخ شروع روز کاری دریافت');
assert.equal(resolve('تا روز کاری دریافت'),'تاریخ پایان روز کاری دریافت');
assert.equal(resolve('تاریخ شروع'),'تاریخ شروع');
pass('RP-UI-006','Jalali calendar labels resolve leading from/to to clear Persian names',
  jalali.includes('function dateFieldName(') &&
  jalali.includes('accessibleLabel') &&
  jalali.includes('label:accessibleLabel'));

console.log('PASS all 20 audited UX findings and Persian UI addendum contracts');
