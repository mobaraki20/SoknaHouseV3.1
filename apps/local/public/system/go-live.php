<?php
declare(strict_types=1);
use Sokna\Local\UI\LocalPage;
use Sokna\Local\UI\ProductShell;
use Sokna\Local\UI\WebAction;
use Sokna\Local\UI\LocalUrl;
$core=require dirname(__DIR__).'/_app.php';
$user=LocalPage::requireAdmin($core);$csrf=WebAction::csrfToken();
ProductShell::start($core,$user,'شروع فعالیت واقعی','system','پاکسازی یکبارهٔ داده‌های آزمایشی بدون حذف تنظیمات، منو، تصویر و رسپی.',true);
?>
<section class="sc-workspace sc-stack" data-golive-workspace data-csrf="<?=htmlspecialchars($csrf,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8')?>" data-api="<?=htmlspecialchars(LocalUrl::path('/system/go-live-api.php'),ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8')?>">
  <section class="sc-card"><div class="sc-card__body sc-stack">
    <h1>آماده‌سازی سکنا برای شروع فعالیت</h1>
    <p>فروش‌ها، فاکتورهای آزمایشی، سفارش‌ها، حساب مشتریان، تاریخچه و موجودی تستی Local و Public پاک می‌شود. کاربران، منو، رسپی‌ها، تصاویر، تعریف میزها و تنظیمات ثابت حفظ می‌شود.</p>
    <div class="sc-alert sc-alert--warning">این عملیات غیرقابل‌بازگشت است. مطابق تصمیم مالک، نیازی به نگه‌داشتن داده‌های تستی نیست. ورود سفارش جدید هنگام پاکسازی متوقف می‌شود.</div>
    <div class="sc-actions">
      <button class="sc-button sc-button--secondary" type="button" data-golive-inspect>بررسی آمادگی Local و Public</button>
      <button class="sc-button sc-button--danger" type="button" data-golive-execute disabled>پاکسازی داده‌های آزمایشی و شروع فعالیت</button>
    </div>
    <div class="sc-alert sc-alert--info" data-golive-status role="status" aria-live="polite">ابتدا اتصال و ساختار داده‌های هر دو سامانه بررسی می‌شود.</div>
    <pre class="sc-muted" data-golive-summary hidden style="white-space:pre-wrap"></pre>
  </div></section>
  <a class="sc-button sc-button--secondary" href="<?=htmlspecialchars(LocalUrl::path('/system/?tab=updates'),ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8')?>">بازگشت به پشتیبانی و نگهداری</a>
</section>
<script>
(function(){'use strict';
const root=document.querySelector('[data-golive-workspace]');if(!root)return;
const api=root.dataset.api,csrf=root.dataset.csrf,status=root.querySelector('[data-golive-status]'),go=root.querySelector('[data-golive-execute]'),check=root.querySelector('[data-golive-inspect]'),summary=root.querySelector('[data-golive-summary]');
let running=false,checked=false;
async function request(payload){const config={credentials:'same-origin',cache:'no-store',headers:{'Accept':'application/json'}};
 if(payload){config.method='POST';config.headers['Content-Type']='application/json';config.body=JSON.stringify({...payload,csrf_token:csrf});}
 const response=await fetch(api,config);const result=await response.json().catch(()=>null);
 if(result===null)throw new Error('GOLIVE_NON_JSON_HTTP_'+response.status);
 if(!response.ok||result?.success!==true)throw new Error(result?.code||'GOLIVE_REQUEST_FAILED');return result;}
const setState=(message,good=false)=>{status.textContent=message;status.className='sc-alert '+(good?'sc-alert--success':'sc-alert--info');};
check.addEventListener('click',async()=>{if(running)return;running=true;check.disabled=true;go.disabled=true;checked=false;try{
 setState('در حال شناسایی پایگاه داده و صف‌های Local و Public…');const result=await request();
 const l=result.inspection.local,p=result.inspection.public;
 const count=(x)=>Object.values(x?.counts||{}).filter(y=>y.action==='CLEAR').reduce((a,y)=>a+Number(y.rows||0),0);
 const pending=!!result.inspection.pending;
 const publicLine=p?.counts_verified===false||!p?.counts?'Public: تعداد ردیف‌ها در وضعیت نیمه‌تمام قابل تأیید نیست؛ صفر فرض نمی‌شود.':'Public: '+p.table_count+' جدول | '+count(p)+' ردیف نامزد پاکسازی';
 const phase=result.inspection.phase||'unknown',remote=result.inspection.installation?.authority_state||'نامشخص';
 summary.hidden=false;summary.textContent='Local: '+l.table_count+' جدول | '+count(l)+' ردیف نامزد پاکسازی\n'+publicLine+(pending?'\nمرحله ثبت‌شده: '+phase+' | وضعیت Public: '+remote:'');
 checked=!result.inspection.already_completed;go.disabled=!checked;
 go.textContent=pending?'ادامه امن عملیات نیمه‌تمام':'پاکسازی داده‌های آزمایشی و شروع فعالیت';
 setState(result.inspection.already_completed?'پاکسازی قبلاً به پایان رسیده است. اجرای دوباره مسدود است.':pending?'عملیات نیمه‌تمام شناسایی شد. ادامه فقط از مرحله ثبت‌شده انجام می‌شود و می‌تواند چند درخواست طول بکشد.':'بررسی هر دو سامانه انجام شد. برای پاکسازی از دکمه قرمز استفاده کن.',true);
 }catch(e){setState('پاکسازی مسدود است: '+e.message);}finally{running=false;check.disabled=false;}});
go.addEventListener('click',async()=>{if(running||!checked)return;
 running=true;go.disabled=true;check.disabled=true;
 let accepted=false;
 try{if(typeof window.SoknaUI?.confirm==='function')accepted=(await window.SoknaUI.confirm('شروع فعالیت واقعی','تمام داده‌های آزمایشی Local و Public حذف شوند؟ کاربران، منو و رسپی‌ها محفوظ می‌مانند. این عملیات غیرقابل‌بازگشت است.',true))===true;else setState('پنجره تأیید آماده نیست؛ عملیات انجام نشد. صفحه را دوباره باز کنید.');}catch{setState('تأیید کامل نشد؛ عملیات انجام نشد.');}
 if(!accepted){running=false;go.disabled=!checked;check.disabled=false;return;}
 try{
 setState('پاکسازی مرحله‌ای در حال انجام است. هنگام اجرای هر مرحله، سفارش‌گیری متوقف می‌ماند.');
 let completed=false;
 for(let attempt=0;attempt<150;attempt++){
   const res=await request({action:'go_live_clear_approved_test_data',ack:'CLEAR_TEST_DATA'});
   const reset=res.reset||{};
   if(reset.status==='completed'){
     completed=true;
     setState('پاکسازی تکمیل شد؛ سامانه برای ثبت فروش واقعی آماده است.',true);
     break;
   }
   if(reset.status!=='in_progress')throw new Error('GOLIVE_UNEXPECTED_RESPONSE_STATE');
   setState('پاکسازی مرحله‌ای Local: '+Number(reset.cleared_tables||0)+' از '+Number(reset.total_tables||0)+' جدول بررسی شده؛ '+Number(reset.chunks||0)+' بسته پردازش شده. صفحه را نبند.');
   await new Promise(resolve=>setTimeout(resolve,100));
 }
 if(!completed)setState('پاکسازی هنوز کامل نشده است. با «بررسی آمادگی» وضعیت ثبت‌شده را ببین؛ دکمه ادامه فقط از همان مرحله کار می‌کند.');
 }catch(e){setState('پاکسازی کامل نشده: '+e.message+' — هیچ عملیات تازه‌ای از ابتدا شروع نکن؛ «بررسی آمادگی» وضعیت ثبت‌شده را نشان می‌دهد.');}
 finally{running=false;check.disabled=false;}});
})();
</script>
<?php ProductShell::end(); ?>
