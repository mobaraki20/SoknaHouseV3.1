<?php
declare(strict_types=1);
use Sokna\Local\UI\LocalPage;use Sokna\Local\UI\ProductShell;
$core=require dirname(__DIR__).'/_app.php';$user=LocalPage::requireAny($core,['cashier_accounts','shift_supervision']);
$historyId=max(0,(int)($_GET['order_id']??0));
ProductShell::start($core,$user,$historyId>0?'جزئیات سفارش تاریخی':'گزارش و تحلیل','reports',$historyId>0?'نمای فقط‌خواندنیِ سفارش و اسناد پرداخت مرتبط.':'فروش، عملکرد و روندهای مجموعه را در یک نمای مدیریتی بررسی کن.');$historyAllowed=(string)($user['role']??'')==='admin'||$core->auth()->hasCapability('cashier_accounts',$user)||$core->auth()->hasCapability('shift_supervision',$user);
// Reviewing an order and opening cashier finance are distinct permissions.
$canOpenFinance=(string)($user['role']??'')==='admin'||$core->auth()->hasCapability('cashier_accounts',$user);
$historyOrder=null;$historyError=null;
if($historyId>0&&$historyAllowed){try{$historyOrder=$core->reporting()->historicalOrder($historyId);}catch(\Throwable $e){$historyError=($e instanceof \Sokna\Local\Domain\Reporting\ReportingException)?$e->getMessage():'جزئیات سفارش فعلاً در دسترس نیست.';}}
if($historyId>0){
    $esc=static fn($v):string=>htmlspecialchars((string)$v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
    $fmt=static fn($v):string=>\Sokna\Local\UI\MoneyDisplay::money((int)$v);
    $digits=static fn($v):string=>\Sokna\Local\UI\MoneyDisplay::digits((string)$v);
    $orderStateLabel=static fn($v):string=>match((string)$v){'pending_approval'=>'در انتظار تأیید','new'=>'جدید','accounted'=>'ثبت و تأییدشده','completed'=>'تکمیل‌شده','cancelled'=>'لغوشده',default=>'وضعیت نامشخص'};
    $receiptStateLabel=static fn($v):string=>match((string)$v){'completed'=>'تسویه‌شده','reversal'=>'برگشت وجه',default=>'وضعیت نامشخص'};
    echo '<section id="order-history" class="sc-card sc-history-order" aria-labelledby="sc-history-order-title"><div class="sc-card__body">';
    if(!$historyAllowed){
        echo '<div class="sc-section-head"><div><h2 id="sc-history-order-title">سابقه سفارش</h2><p>مشاهدهٔ اسناد مالی فقط برای کاربران دارای مجوز حسابداری یا سرپرستی مجاز است.</p></div></div>';
        echo '<div class="sc-alert sc-alert--warning" role="alert">مجوز مشاهدهٔ سند تاریخی را ندارید.</div>';
    }elseif($historyError!==null){
        echo '<div class="sc-section-head"><div><h2 id="sc-history-order-title">سابقه سفارش</h2></div></div>';
        echo '<div class="sc-alert sc-alert--warning" role="alert">'.$esc($historyError).'</div>';
    }elseif(is_array($historyOrder)){
        $o=$historyOrder['order'];$id=(int)$o['id'];
        echo '<header class="sc-section-head sc-history-order__header"><div><p class="sc-history-order__eyebrow">سوابق حساب و سفارش</p><h2 id="sc-history-order-title">جزئیات سفارش شماره '.$digits($o['business_order_number']??$id).'</h2><p>نمای فقط‌خواندنی؛ هیچ اطلاعات مالی از این صفحه تغییر نمی‌کند.</p></div><a class="sc-button sc-button--secondary" href="'.$esc(\Sokna\Local\UI\LocalUrl::path('/reports/')).'">بازگشت به گزارش‌ها</a></header>';
        echo '<dl class="sc-history-order__facts">';
        foreach([
          'میز'=>(string)($o['table_name']??'—'),
          'روز کاری'=>\Sokna\Local\Domain\Reporting\PersianReportExport::day($o['business_date']??null),
          'وضعیت سفارش'=>$orderStateLabel($o['status']??''),
          'شناسه حساب'=>(string)($o['session_id']??'—'),
        ] as $key=>$value)echo '<div><dt>'.$esc($key).'</dt><dd>'.$esc($digits($value)).'</dd></div>';
        echo '</dl><div class="sc-section-head sc-history-order__section-head"><div><h3>اقلام سفارش</h3><p>قیمت‌ها به تومان و مطابق سند تاریخی‌اند.</p></div></div>';
        echo '<div class="sc-table-wrap sc-history-order__table-wrap"><table class="sc-table sc-history-order__table"><thead><tr><th>کالا</th><th>تعداد</th><th>قیمت واحد</th><th>جمع ردیف</th></tr></thead><tbody>';
        foreach($historyOrder['items'] as $item){
            echo '<tr><td data-label="کالا"><strong>'.$esc($item['item_name']).'</strong>'.(!empty($item['item_note'])?'<small class="sc-history-order__note">'.$esc($item['item_note']).'</small>':'').'</td>';
            echo '<td data-label="تعداد">'.$digits((int)$item['quantity']).'</td><td data-label="قیمت واحد">'.$esc($fmt($item['unit_price'])).'</td><td data-label="جمع ردیف">'.$esc($fmt($item['line_total'])).'</td></tr>';
        }
        if(!$historyOrder['items'])echo '<tr><td colspan="4">قلمی برای این سفارش ثبت نشده است.</td></tr>';
        echo '</tbody></table></div>';
        if(!empty($o['customer_note']))echo '<p class="sc-history-order__customer-note"><strong>یادداشت مهمان:</strong> '.$esc($o['customer_note']).'</p>';
        echo '<div class="sc-section-head sc-history-order__section-head"><div><h3>اسناد پرداخت مرتبط</h3><p>هر پرداخت مستقل ثبت شده و فقط قابل مشاهده است.</p></div></div>';
        if(!empty($historyOrder['invoices'])){
            echo '<div class="sc-history-order__invoices">';
            foreach($historyOrder['invoices'] as $invoice){
                $href=\Sokna\Local\UI\LocalUrl::path('/finance/?tab=receipts&invoice_id='.(int)$invoice['id']);
                // Supervisors without cashier rights receive a read-only summary, not an inaccessible link.
                $tag=$canOpenFinance?'a':'div';
                $link=$canOpenFinance?' href="'.$esc($href).'"':'';
                echo '<'.$tag.' class="sc-history-order__invoice"'.$link.'><span><strong>'.$esc($digits($invoice['invoice_number'])).'</strong><small>'.$esc(\Sokna\Shared\IranTime::display((string)($invoice['settled_at']??''))).'</small></span><span class="sc-history-order__invoice-state">'.$esc($receiptStateLabel($invoice['status']??'')).'</span></'.$tag.'>';
            }
            echo '</div>';
            if(!$canOpenFinance)echo '<p class="sc-muted">جزئیات اسناد در صفحه مالی نیازمند مجوز حسابداری است؛ خلاصهٔ پرداخت‌ها در همین نمای فقط‌خواندنی محفوظ است.</p>';
        }else echo '<p class="sc-empty">هنوز سند پرداخت مرتبطی ثبت نشده است.</p>';
    }else{
        echo '<div class="sc-section-head"><div><h2 id="sc-history-order-title">سابقه سفارش</h2></div></div>';
        echo '<p class="sc-empty">سفارشی با این شناسه در سوابق قابل‌دسترسی پیدا نشد.</p>';
    }
    echo '</div></section>';
}
if($historyId===0){
    // Give the shared workspace its complete host contract. Previously the
    // report API, navigation state and capability flags were not initialized.
    $canAudit=(string)($user['role']??'')==='admin'||$core->auth()->hasCapability('shift_supervision',$user);
    $canActivityDetail=$canAudit;$reportUsesSplitDayBasis=true;$canInvoiceHistory=false;
    $canExpenseDocument=$canAudit&&((string)($user['role']??'')==='admin'||$core->auth()->hasCapability('expenses_record',$user));
    $canInventoryDocument=$canAudit&&((string)($user['role']??'')==='admin'||$core->auth()->hasCapability('inventory_view',$user));
    $canInventoryCost=$canInventoryDocument&&((string)($user['role']??'')==='admin'||$core->auth()->hasCapability('inventory_cost_view',$user));
    $canStaffConsumptionDocument=$canAudit&&((string)($user['role']??'')==='admin'||$core->auth()->hasCapability('staff_consumption_reports',$user));
    $pricingEnabled=$canAudit&&((string)($user['role']??'')==='admin'||$core->auth()->hasCapability('inventory_cost_view',$user));
    $focus=trim((string)($_GET['focus']??''));
    $to=(string)(($_GET['to']??'')?:$core->time()->civilDate());$from=(string)(($_GET['from']??'')?:$to);
    $workspaceApi=\Sokna\Local\UI\LocalUrl::path('/reports/api.php');
    $workspaceAsset=static fn(string $asset):string=>\Sokna\Local\UI\AssetUrl::asset($asset);
    $workspaceExportCurrent=\Sokna\Local\UI\LocalUrl::path('/reports/export.php');
    $workspaceExportAnalytical=$pricingEnabled?\Sokna\Local\UI\LocalUrl::path('/reports/export-analytical.php'):'';
    echo '<p><a class="sc-button sc-button--secondary" href="'.htmlspecialchars(\Sokna\Local\UI\LocalUrl::path('/reports/department.php'),ENT_QUOTES,'UTF-8').'">فروش به تفکیک بخش</a></p>';
    require dirname(__DIR__,2).'/resources/shared-staff-ui/reports-workspace.php';
}
ProductShell::end();
