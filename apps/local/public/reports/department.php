<?php
declare(strict_types=1);
use Sokna\Local\UI\LocalPage;
use Sokna\Local\UI\LocalUrl;
use Sokna\Local\UI\ProductShell;
use Sokna\Local\UI\MoneyDisplay;
use Sokna\Local\Domain\Reporting\ReportingException;
use Sokna\Local\Domain\Reporting\PersianReportExport;

$core=require dirname(__DIR__).'/_app.php';
$user=LocalPage::requireAny($core,['cashier_accounts','shift_supervision']);
header('Cache-Control: no-store');
if(($_SERVER['REQUEST_METHOD']??'GET')!=='GET'){http_response_code(405);exit;}

$labels=[
    'kitchen'=>'آشپزخانه',
    'hot_bar'=>'بار گرم',
    'cold_bar'=>'بار سرد',
    'none'=>'بدون بخش آماده‌سازی',
    'other'=>'سایر',
    'unknown'=>'نامشخص',
];
$mixedLabel='فروش ترکیبی';
$to=is_string($_GET['to']??null)&&$_GET['to']!==''?$_GET['to']:$core->time()->civilDate();
$from=is_string($_GET['from']??null)&&$_GET['from']!==''?$_GET['from']:$to;
$sections=$_GET['sections']??[];
if(($_GET['clear_sections']??'')==='1')$sections=[];
$sectionsValid=is_array($sections)&&count($sections)<=7;
if($sectionsValid){
    // "mixed" is a result bucket, not a selectable preparation section.
    $sections=array_values(array_filter($sections,static fn($s)=>$s!=='mixed'));
    $sectionsValid=count($sections)<=count($labels)&&array_filter($sections,static fn($s)=>!is_string($s)||!isset($labels[$s]))===[];
}
$validDay=static function(string $value):bool{
    if(!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/',$value,$m))return false;
    return checkdate((int)$m[2],(int)$m[3],(int)$m[1]);
};
$dateErrors=['from'=>'','to'=>''];
if(!$validDay($from))$dateErrors['from']='تاریخ شروع معتبر نیست.';
if(!$validDay($to))$dateErrors['to']='تاریخ پایان معتبر نیست.';
if($dateErrors['from']===''&&$dateErrors['to']===''){
    if($from>$to)$dateErrors['to']='تاریخ پایان نباید پیش از تاریخ شروع باشد.';
    else{
        $a=new DateTimeImmutable($from);$b=new DateTimeImmutable($to);
        if($a->diff($b)->days>365)$dateErrors['to']='حداکثر بازه مجاز ۳۶۶ روز است.';
    }
}
$report=null;$error=null;
try{
    if(!$sectionsValid)throw new ReportingException('invalid_department','بخش فروش معتبر نیست.',422);
    if($dateErrors['from']!==''||$dateErrors['to']!=='')throw new ReportingException('invalid_range',$dateErrors['from']?:$dateErrors['to'],422);
    $report=$core->reporting()->departmentSalesReport($from,$to,$sections);
    $from=$report['range']['from'];$to=$report['range']['to'];$sections=$report['selected'];
}catch(ReportingException $e){http_response_code(422);$error=$e->getMessage();if(!$sectionsValid)$sections=[];}
catch(Throwable $e){http_response_code(500);error_log('department report failed: '.$e->getMessage());$error='ساخت گزارش انجام نشد.';}

if(($_GET['export']??'')==='csv'&&$report){
    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="sokna-department-sales-'.$from.'-to-'.$to.'.csv"');
    header('X-Content-Type-Options: nosniff');
    $out=fopen('php://output','wb');fwrite($out,"\xEF\xBB\xBF");
    fputcsv($out,['از',$from,'تا',$to,'واحد','تومان','مبنا','روز کاری شروع حساب، اسناد تسویه و برگشت'],',','"','');
    fputcsv($out,['بخش','تعداد خالص','فروش ناخالص','تخفیف','مالیات','فروش نهایی'],',','"','');
    foreach($report['groups'] as $g)fputcsv($out,[$labels[$g['section']]??$mixedLabel,$g['quantity'],$g['gross'],$g['discount'],$g['tax'],$g['net_sales']],',','"','');
    $g=$report['totals'];fputcsv($out,['جمع انتخاب بدون دوباره‌شماری',$g['quantity'],$g['gross'],$g['discount'],$g['tax'],$g['net_sales']],',','"','');
    fclose($out);exit;
}
$e=static fn($v)=>htmlspecialchars((string)$v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
$path=LocalUrl::path('/reports/department.php');
$effectiveFrom=$report['range']['from']??$from;
$effectiveTo=$report['range']['to']??$to;
$backHref=LocalUrl::path('/reports/').'?'.http_build_query(['from'=>$effectiveFrom,'to'=>$effectiveTo]).'#report-item-sales';
ProductShell::start($core,$user,'فروش به تفکیک بخش','reports','اسناد قطعی فروش و برگشت، بدون دوباره‌شماری بسته‌های ترکیبی.');
?>

<section class="sc-card" aria-labelledby="department-title"><div class="sc-card__body">
<header class="sc-section-head"><div><h2 id="department-title">فروش بخش‌ها</h2><p>بستهٔ ترکیبی مرتبط فقط یک بار با کل مبلغ فروش نمایش داده می‌شود. مبلغ آن سهم اختصاصی هیچ بخش نیست.</p></div><a class="sc-button sc-button--secondary" href="<?= $e($backHref) ?>">بازگشت به گزارش‌ها</a></header>
<form class="sc-form sc-stack" method="get" action="<?= $e($path) ?>">
<div class="sc-form-grid">
  <label class="sc-field"><span class="sc-field__label">تاریخ شروع</span><input id="department-from" class="sc-control" name="from" type="date" value="<?= $e($from) ?>" required aria-describedby="department-from-hint department-from-error" <?= $dateErrors['from']!==''?'aria-invalid="true"':'' ?>><small id="department-from-hint" class="sc-field__hint">روز کاری شروع حساب</small><span id="department-from-error" class="sc-field__error" role="alert" <?= $dateErrors['from']===''?'hidden':'' ?>><?= $e($dateErrors['from']) ?></span></label>
  <label class="sc-field"><span class="sc-field__label">تاریخ پایان</span><input id="department-to" class="sc-control" name="to" type="date" value="<?= $e($to) ?>" required aria-describedby="department-to-hint department-to-error" <?= $dateErrors['to']!==''?'aria-invalid="true"':'' ?>><small id="department-to-hint" class="sc-field__hint">روز کاری پایان حساب</small><span id="department-to-error" class="sc-field__error" role="alert" <?= $dateErrors['to']===''?'hidden':'' ?>><?= $e($dateErrors['to']) ?></span></label>
</div>
<fieldset class="sc-field sc-department-section-filter"><legend>بخش‌های فروش (بدون انتخاب: همه)</legend><p class="sc-muted">فروش ترکیبی در صورت وجود، جداگانه در نتیجه نمایش داده می‌شود و فیلتر مستقل نیست.</p><div class="sc-check-grid">
<?php foreach($labels as $key=>$label): ?><label class="sc-check"><input type="checkbox" name="sections[]" value="<?= $e($key) ?>" <?= in_array($key,$sections,true)?'checked':'' ?>><span><?= $e($label) ?></span></label><?php endforeach; ?>
</div></fieldset>
<div class="sc-actions"><button class="sc-button" type="submit">نمایش گزارش</button><button class="sc-button sc-button--secondary" type="submit" name="clear_sections" value="1">پاک‌کردن انتخاب‌ها؛ نمایش همه</button><?php if($report): ?><button class="sc-button sc-button--secondary" type="submit" name="export" value="csv">دریافت CSV همین بازه</button><?php endif; ?></div>
</form>
<?php if($error!==null): ?><p role="alert" class="sc-alert sc-alert--warning"><?= $e($error) ?></p><?php endif; ?>
<?php if($report!==null): ?>
<div class="sc-report-result-meta" role="status" aria-live="polite">
  <strong>بازه مؤثر:</strong> <?= $e(PersianReportExport::day($effectiveFrom)) ?> تا <?= $e(PersianReportExport::day($effectiveTo)) ?>.
  <span>مبنای روز کاری: تاریخ کاری نشست میز (business_date)؛ اسناد تسویه و برگشت بر اساس روز شروع نشست محاسبه می‌شوند.</span>
</div>
<p id="department-table-hint" class="sc-muted sc-department-table-hint">برای مشاهده همه ستون‌ها، جدول را افقی جابه‌جا کنید.</p>
<div class="sc-table-wrap sc-department-table-wrap" tabindex="0" role="region" aria-label="جدول فروش به تفکیک بخش" aria-describedby="department-table-hint">
<table class="sc-table" data-department-report><thead><tr><th>بخش</th><th>تعداد خالص</th><th>فروش ناخالص</th><th>تخفیف</th><th>مالیات</th><th>فروش نهایی</th></tr></thead><tbody>
<?php foreach($report['groups'] as $g): ?><tr data-section="<?= $e($g['section']) ?>"><th><?= $e($labels[$g['section']]??$mixedLabel) ?></th><td><?= $e($g['quantity']) ?></td><?php foreach(['gross','discount','tax','net_sales'] as $k): ?><td data-field="<?= $e($k) ?>" data-value="<?= $e($g[$k]) ?>"><?= $e(MoneyDisplay::money($g[$k])) ?></td><?php endforeach; ?></tr><?php endforeach; ?>
<?php if(!$report['groups']): ?><tr><td colspan="6">در این بازه فروش ثبت نشده است.</td></tr><?php endif; ?>
</tbody><tfoot><tr data-section="total"><th>جمع انتخاب بدون دوباره‌شماری</th><td><?= $e($report['totals']['quantity']) ?></td><?php foreach(['gross','discount','tax','net_sales'] as $k): ?><td data-field="<?= $e($k) ?>" data-value="<?= $e($report['totals'][$k]) ?>"><?= $e(MoneyDisplay::money($report['totals'][$k])) ?></td><?php endforeach; ?></tr></tfoot></table>
</div>
<?php endif; ?>
</div></section>
<?php ProductShell::end();