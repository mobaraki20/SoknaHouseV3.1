<?php
declare(strict_types=1);
use Sokna\Local\UI\LocalPage;
use Sokna\Local\UI\LocalUrl;
use Sokna\Local\UI\ProductShell;
use Sokna\Local\UI\MoneyDisplay;
use Sokna\Local\Domain\Reporting\ReportingException;
$core=require dirname(__DIR__).'/_app.php';
$user=LocalPage::requireAny($core,['cashier_accounts','shift_supervision']);
header('Cache-Control: no-store');
if(($_SERVER['REQUEST_METHOD']??'GET')!=='GET'){http_response_code(405);exit;}
$labels=['kitchen'=>'آشپزخانه','hot_bar'=>'بار گرم','cold_bar'=>'بار سرد','none'=>'بدون بخش آماده‌سازی','other'=>'سایر','unknown'=>'نامشخص','mixed'=>'فروش ترکیبی مرتبط (کل مبلغ، نه سهم بخش)'];
$from=is_string($_GET['from']??null)?$_GET['from']:$core->time()->civilDate();
$to=is_string($_GET['to']??null)?$_GET['to']:$from;
$sections=$_GET['sections']??[];
$report=null;$error=null;
try{
    if(!is_array($sections)||count($sections)>7||array_filter($sections,static fn($s)=>!is_string($s)||!isset($labels[$s])))throw new ReportingException('invalid_department','بخش فروش معتبر نیست.',422);
    $report=$core->reporting()->departmentSalesReport($from,$to,$sections);
    $from=$report['range']['from'];$to=$report['range']['to'];$sections=$report['selected'];
}catch(ReportingException $e){http_response_code(422);$error=$e->getMessage();$sections=[];}
catch(Throwable $e){http_response_code(500);error_log('department report failed: '.$e->getMessage());$error='ساخت گزارش انجام نشد.';$sections=[];}
if(($_GET['export']??'')==='csv'&&$report){
    header('Content-Type: text/csv; charset=UTF-8');header('Content-Disposition: attachment; filename="sokna-department-sales.csv"');header('X-Content-Type-Options: nosniff');
    $out=fopen('php://output','wb');fwrite($out,"\xEF\xBB\xBF");
    fputcsv($out,['از',$from,'تا',$to,'واحد','تومان','مبنا','روز کاری شروع حساب، اسناد تسویه و برگشت'],',','"','');
    fputcsv($out,['بخش','تعداد خالص','فروش ناخالص','تخفیف','مالیات','فروش نهایی'],',','"','');
    foreach($report['groups'] as $g)fputcsv($out,[$labels[$g['section']],$g['quantity'],$g['gross'],$g['discount'],$g['tax'],$g['net_sales']],',','"','');
    $g=$report['totals'];fputcsv($out,['جمع انتخاب بدون دوباره‌شماری',$g['quantity'],$g['gross'],$g['discount'],$g['tax'],$g['net_sales']],',','"','');
    fclose($out);exit;
}
$e=static fn($v)=>htmlspecialchars((string)$v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
$path=LocalUrl::path('/reports/department.php');
ProductShell::start($core,$user,'فروش به تفکیک بخش','reports','اسناد قطعی فروش و برگشت، بدون دوباره‌شماری بسته‌های ترکیبی.');
?>
<section class="sc-card" aria-labelledby="department-title"><div class="sc-card__body">
<header class="sc-section-head"><div><h2 id="department-title">فروش بخش‌ها</h2><p>بستهٔ ترکیبی مرتبط فقط یک بار با کل مبلغ فروش نمایش داده می‌شود. مبلغ آن سهم اختصاصی هیچ بخش نیست.</p></div><a class="sc-button sc-button--secondary" href="<?= $e(LocalUrl::path('/reports/')) ?>">بازگشت</a></header>
<form class="sc-form sc-stack" method="get" action="<?= $e($path) ?>">
<div class="sc-form-grid"><label class="sc-field"><span class="sc-field__label">از روز کاری</span><input class="sc-control" name="from" type="date" value="<?= $e($from) ?>" required></label><label class="sc-field"><span class="sc-field__label">تا روز کاری</span><input class="sc-control" name="to" type="date" value="<?= $e($to) ?>" required></label></div>
<fieldset class="sc-field"><legend>بخش‌های فروش (بدون انتخاب: همه)</legend><div class="sc-check-grid">
<?php foreach($labels as $key=>$label): ?><label class="sc-check"><input type="checkbox" name="sections[]" value="<?= $e($key) ?>" <?= in_array($key,$sections,true)?'checked':'' ?>><span><?= $e($label) ?></span></label><?php endforeach; ?>
</div></fieldset>
<div class="sc-actions"><button class="sc-button" type="submit">نمایش گزارش</button>
<button class="sc-button sc-button--secondary" type="submit" name="export" value="csv">دریافت CSV</button></div>
</form>
<?php if($error!==null): ?><p role="alert" class="sc-alert sc-alert--warning"><?= $e($error) ?></p><?php endif; ?>
<?php if($report!==null): ?>
<p>بازه بر اساس روز کاری شروع حساب؛ تعداد و مبلغ خالص از اسناد تسویه پس از کسر برگشت‌ها محاسبه شده‌اند. همه مبالغ به تومان هستند.</p>
<div class="sc-table-wrap"><table class="sc-table" data-department-report><thead><tr><th>بخش</th><th>تعداد خالص</th><th>فروش ناخالص</th><th>تخفیف</th><th>مالیات</th><th>فروش نهایی</th></tr></thead><tbody>
<?php foreach($report['groups'] as $g): ?><tr data-section="<?= $e($g['section']) ?>"><th><?= $e($labels[$g['section']]) ?></th><td><?= $e($g['quantity']) ?></td><?php foreach(['gross','discount','tax','net_sales'] as $k): ?><td data-field="<?= $e($k) ?>" data-value="<?= $e($g[$k]) ?>"><?= $e(MoneyDisplay::money($g[$k])) ?></td><?php endforeach; ?></tr><?php endforeach; ?>
<?php if(!$report['groups']): ?><tr><td colspan="6">در این بازه فروش ثبت نشده است.</td></tr><?php endif; ?>
</tbody><tfoot><tr data-section="total"><th>جمع انتخاب بدون دوباره‌شماری</th><td><?= $e($report['totals']['quantity']) ?></td><?php foreach(['gross','discount','tax','net_sales'] as $k): ?><td data-field="<?= $e($k) ?>" data-value="<?= $e($report['totals'][$k]) ?>"><?= $e(MoneyDisplay::money($report['totals'][$k])) ?></td><?php endforeach; ?></tr></tfoot></table></div>
<?php endif; ?>
</div></section>
<?php ProductShell::end();
