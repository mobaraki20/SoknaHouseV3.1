<?php
declare(strict_types=1);
use Sokna\Local\UI\LocalPage;
use Sokna\Local\UI\ProductShell;
use Sokna\Local\UI\LocalUrl;
$core=require dirname(__DIR__).'/_app.php';$user=LocalPage::user($core);
ProductShell::start($core,$user,'راهنمای سکنا','help','راهنمای کوتاهِ کارهای روزانه؛ هر بخش مستقیم به همان فضای کاری وصل است.');
function help_e(string $v): string{return htmlspecialchars($v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');}
function help_url(string $v): string{return help_e(LocalUrl::path($v));}
function help_any($core,array $user,array $caps): bool{if((string)($user['role']??'')==='admin')return true;foreach($caps as $cap)if($core->auth()->hasCapability($cap,$user))return true;return false;}
$sections=[];
if(help_any($core,$user,['orders_floor','cashier_accounts','shift_supervision']))$sections[]=['title'=>'سالن و سفارش','text'=>'برای دیدن میزهای در سرویس، حساب باز و ثبت سفارش از سالن شروع کن.','links'=>array_merge([['سالن و میزها','/operator/']],help_any($core,$user,['orders_floor'])?[['ثبت سفارش','/staff/']]:[])];
if(help_any($core,$user,['preparation','shift_supervision']))$sections[]=['title'=>'آماده‌سازی','text'=>'صف آشپزخانه و بار، دریافت آیتم و وضعیت آماده‌سازی در این بخش است.','links'=>[['باز کردن آماده‌سازی','/waiter/']]];
if(help_any($core,$user,['inventory_view','inventory_cost_view','inventory_operations','inventory_finalize','inventory_manage','preparation','shift_supervision']))$sections[]=['title'=>'انبار و تأمین','text'=>'موجودی، شمارش، ضایعات و خریدهای تأمین را از یک فضای عملیاتی مدیریت کن.','links'=>[['رفتن به انبار و تأمین','/operations/']]];
if(help_any($core,$user,['cashier_accounts','shift_supervision']))$sections[]=['title'=>'مالی و گزارش','text'=>'تسویه و گزارش فروش را در بخش‌های مالی و گزارش ببین. فاکتورهای مشتری از حساب همان مشتری قابل بررسی‌اند.','links'=>array_merge(help_any($core,$user,['cashier_accounts'])?[['مالی','/finance/']]:[],[['گزارش و تحلیل','/reports/']])];
if(help_any($core,$user,['cashier_accounts']))$sections[]=['title'=>'حساب مشتری و فاکتور','text'=>'مشتری را انتخاب کن؛ فاکتورها، تاریخ روز کاری و گردش حساب همان مشتری را ببین. در وب عمومی، تاریخچه ممکن است کامل یا تازه نباشد.','links'=>[['حساب مشتریان','/subscribers/']]];
if(help_any($core,$user,['staff_consumption_self','staff_consumption_proxy','staff_benefit_manage','staff_account_manage','staff_consumption_reports']))$sections[]=['title'=>'مصرف پرسنل','text'=>'مصرف، مزایا و حساب پرسنل از این مسیر انجام می‌شود.','links'=>[['مصرف پرسنل','/staff-consumption/']]];
if(help_any($core,$user,['catalog_manage']))$sections[]=['title'=>'کاتالوگ','text'=>'آیتم‌ها، دسته‌بندی‌ها و منوها را در کاتالوگ مدیریت کن.','links'=>[['کاتالوگ','/catalog/']]];
if((string)($user['role']??'')==='admin')$sections[]=['title'=>'کمپین و رویداد','text'=>'پیشنهادها و رویدادها را در فضای مدیریت کمپین بررسی کن.','links'=>[['کمپین و رویداد','/marketing/']]];
if((string)($user['role']??'')==='admin')$sections[]=['title'=>'منوی مهمان','text'=>'رنگ و ترتیب بخش‌ها را پیش‌نمایش کن؛ پس از ذخیره، تغییرات منوی مهمان به‌صورت خودکار برای انتشار ارسال می‌شوند.','links'=>[['تنظیم منوی مهمان','/guest-content/']]];
if((string)($user['role']??'')==='admin')$sections[]=['title'=>'مدیریت و اتصال‌ها','text'=>'اعضای تیم، امکانات، اتصال وب عمومی، چاپ و نگهداری سامانه در این بخش‌ها هستند.','links'=>[['مدیریت','/admin/'],['اتصال‌ها','/integrations/'],['چاپ','/printing/'],['پشتیبانی و نگهداری','/system/']]];
?>
<section class="sc-workspace sc-help-workspace">
  <section class="sc-card sc-help-intro"><div class="sc-card__body sc-stack"><h2>از کجا شروع کنم؟</h2><p>راهنما فقط مسیر کار را روشن می‌کند؛ هر دکمه تو را به همان بخش واقعی سامانه می‌برد. برای پیدا کردن یک مشتری، میز، آیتم یا تنظیم هم می‌توانی از جست‌وجوی سراسری بالای صفحه استفاده کنی.</p></div></section>
  <div class="sc-help-grid">
    <?php foreach($sections as $section): ?>
    <article class="sc-card"><div class="sc-card__body sc-stack"><h2><?=help_e($section['title'])?></h2><p class="sc-muted"><?=help_e($section['text'])?></p><div class="sc-actions"><?php foreach($section['links'] as [$label,$href]): ?><a class="sc-button sc-button--secondary" href="<?=help_url($href)?>"><?=help_e($label)?></a><?php endforeach; ?></div></div></article>
    <?php endforeach; ?>
  </div>
  <section class="sc-card"><div class="sc-card__body sc-stack"><h2>اگر چیزی درست کار نکرد</h2><p class="sc-muted">اگر مشکل ادامه داشت، مدیر از «پشتیبانی و نگهداری» روی «دریافت بسته پشتیبانی» بزند و همان فایل دانلودشده را ارسال کند. هویت نسخه، وضعیت اتصال‌ها، خطاهای اخیر و شواهد در دسترس داخل فایل ثبت می‌شوند؛ نیازی به جمع‌آوری دستی اطلاعات فنی نیست. اگر بخشی از شواهد در دسترس نباشد، فایل آن را نامعلوم گزارش می‌کند، نه سالم.</p><?php if((string)($user['role']??'')==='admin'): ?><div class="sc-actions"><a class="sc-button sc-button--secondary" href="<?=help_url('/system/')?>">باز کردن پشتیبانی و نگهداری</a></div><?php endif; ?></div></section>
</section>
<?php ProductShell::end(); ?>
