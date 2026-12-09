<?php
declare(strict_types=1);
use Sokna\Local\UI\WebAction;
use Sokna\Local\Domain\Reporting\ActivityFilterInput;
$core=require dirname(__DIR__).'/_app.php';
try{
    if(($_SERVER['REQUEST_METHOD']??'GET')!=='GET')WebAction::json(['success'=>false,'code'=>'method_not_allowed','message'=>'روش معتبر نیست.'],405);
    $action=(string)($_GET['action']??'report');
    if($action==='order_history'){
        WebAction::requireAny($core,['cashier_accounts','shift_supervision']);
        $raw=(string)($_GET['order_id']??'');
        if(!preg_match('/^[1-9][0-9]{0,15}$/D',$raw))WebAction::json(['success'=>false,'code'=>'invalid_order_id','message'=>'شناسه سفارش معتبر نیست.'],422);
        WebAction::json(['success'=>true,'historical_order'=>$core->reporting()->historicalOrder((int)$raw)]);
    }
    if($action==='settlement_history'){
        WebAction::requireAny($core,['shift_supervision']);
        $raw=(string)($_GET['settlement_id']??'');
        if(!preg_match('/^[1-9][0-9]{0,15}$/D',$raw))WebAction::json(['success'=>false,'code'=>'invalid_settlement_id','message'=>'شناسه سند معتبر نیست.'],422);
        WebAction::json(['success'=>true,'historical_settlement'=>$core->reporting()->historicalSettlement((int)$raw)]);
    }
    if($action==='accommodation_transfer_history'){
        WebAction::requireAny($core,['shift_supervision']);
        $raw=(string)($_GET['transfer_id']??'');
        if(!preg_match('/^[1-9][0-9]{0,15}$/D',$raw))WebAction::json(['success'=>false,'code'=>'invalid_transfer_id','message'=>'شناسه انتقال معتبر نیست.'],422);
        WebAction::json(['success'=>true,'historical_accommodation_transfer'=>$core->reporting()->historicalAccommodationTransfer((int)$raw)]);
    }
    if($action==='staff_ledger_history'){
        $viewer=WebAction::requireAny($core,['shift_supervision']);
        if((string)($viewer['role']??'')!=='admin'&&!$core->auth()->hasCapability('staff_consumption_reports',$viewer))WebAction::json(['success'=>false,'code'=>'forbidden','message'=>'مجوز گزارش حساب پرسنل فعال نیست.'],403);
        $raw=(string)($_GET['entry_id']??'');
        if(!preg_match('/^[1-9][0-9]{0,15}$/D',$raw))WebAction::json(['success'=>false,'code'=>'invalid_ledger_id','message'=>'شناسه سند حساب پرسنل معتبر نیست.'],422);
        WebAction::json(['success'=>true,'historical_staff_ledger'=>$core->reporting()->historicalStaffLedgerEntry((int)$raw)]);
    }
    if($action==='order_adjustment_history'){
        WebAction::requireAny($core,['shift_supervision']);
        $raw=(string)($_GET['adjustment_id']??'');
        if(!preg_match('/^[1-9][0-9]{0,15}$/D',$raw))WebAction::json(['success'=>false,'code'=>'invalid_adjustment_id','message'=>'شناسه اصلاح سفارش معتبر نیست.'],422);
        WebAction::json(['success'=>true,'historical_order_adjustment'=>$core->reporting()->historicalOrderAdjustment((int)$raw)]);
    }
    if($action==='print_job_history'){
        WebAction::requireAny($core,['shift_supervision']);
        $raw=(string)($_GET['job_id']??'');
        if(!preg_match('/^[1-9][0-9]{0,15}$/D',$raw))WebAction::json(['success'=>false,'code'=>'invalid_print_job_id','message'=>'شناسه کار چاپ معتبر نیست.'],422);
        WebAction::json(['success'=>true,'historical_print_job'=>$core->reporting()->historicalPrintJob((int)$raw)]);
    }
    if($action==='staff_consumption_history'){
        $viewer=WebAction::requireAny($core,['shift_supervision']);
        if((string)($viewer['role']??'')!=='admin'&&!$core->auth()->hasCapability('staff_consumption_reports',$viewer))WebAction::json(['success'=>false,'code'=>'forbidden','message'=>'مجوز گزارش مصرف پرسنل فعال نیست.'],403);
        $raw=(string)($_GET['consumption_id']??'');
        if(!preg_match('/^[1-9][0-9]{0,15}$/D',$raw))WebAction::json(['success'=>false,'code'=>'invalid_consumption_id','message'=>'شناسه سند مصرف پرسنل معتبر نیست.'],422);
        WebAction::json(['success'=>true,'historical_staff_consumption'=>$core->reporting()->historicalStaffConsumption((int)$raw)]);
    }
    if($action==='purchase_price_event_history'){
        $viewer=WebAction::requireAny($core,['shift_supervision']);
        $isAdmin=(string)($viewer['role']??'')==='admin';
        if(!$isAdmin&&(!$core->auth()->hasCapability('inventory_view',$viewer)||!$core->auth()->hasCapability('inventory_cost_view',$viewer)))WebAction::json(['success'=>false,'code'=>'forbidden','message'=>'مجوز مشاهده بهای انبار فعال نیست.'],403);
        $raw=(string)($_GET['event_id']??'');
        if(!preg_match('/^[1-9][0-9]{0,15}$/D',$raw))WebAction::json(['success'=>false,'code'=>'invalid_price_event_id','message'=>'شناسه تغییر قیمت خرید معتبر نیست.'],422);
        WebAction::json(['success'=>true,'historical_purchase_price_event'=>$core->reporting()->historicalPurchasePriceEvent((int)$raw)]);
    }
    if($action==='expense_history'){
        $viewer=WebAction::requireAny($core,['shift_supervision']);
        if((string)($viewer['role']??'')!=='admin'&&!$core->auth()->hasCapability('expenses_record',$viewer))WebAction::json(['success'=>false,'code'=>'forbidden','message'=>'مجوز مشاهده سند هزینه فعال نیست.'],403);
        $raw=(string)($_GET['expense_id']??'');
        if(!preg_match('/^[1-9][0-9]{0,15}$/D',$raw))WebAction::json(['success'=>false,'code'=>'invalid_expense_id','message'=>'شناسه سند هزینه معتبر نیست.'],422);
        WebAction::json(['success'=>true,'historical_expense'=>$core->reporting()->historicalExpense((int)$raw)]);
    }
    if($action==='inventory_movement_history'){
        $viewer=WebAction::requireAny($core,['shift_supervision']);
        $isAdmin=(string)($viewer['role']??'')==='admin';
        if(!$isAdmin&&!$core->auth()->hasCapability('inventory_view',$viewer))WebAction::json(['success'=>false,'code'=>'forbidden','message'=>'مجوز مشاهده انبار فعال نیست.'],403);
        $raw=(string)($_GET['movement_id']??'');
        if(!preg_match('/^[1-9][0-9]{0,15}$/D',$raw))WebAction::json(['success'=>false,'code'=>'invalid_movement_id','message'=>'شناسه حرکت انبار معتبر نیست.'],422);
        $canSeeCost=$isAdmin||$core->auth()->hasCapability('inventory_cost_view',$viewer);
        WebAction::json(['success'=>true,'historical_inventory_movement'=>$core->reporting()->historicalInventoryMovement((int)$raw,$canSeeCost)]);
    }
    if($action==='inventory_supply_receipt_history'){
        $viewer=WebAction::requireAny($core,['shift_supervision']);
        $isAdmin=(string)($viewer['role']??'')==='admin';
        if(!$isAdmin&&!$core->auth()->hasCapability('inventory_view',$viewer))WebAction::json(['success'=>false,'code'=>'forbidden','message'=>'مجوز مشاهده انبار فعال نیست.'],403);
        $raw=(string)($_GET['receipt_id']??'');
        if(!preg_match('/^[1-9][0-9]{0,15}$/D',$raw))WebAction::json(['success'=>false,'code'=>'invalid_receipt_id','message'=>'شناسه رسید انبار معتبر نیست.'],422);
        $canSeeCost=$isAdmin||$core->auth()->hasCapability('inventory_cost_view',$viewer);
        WebAction::json(['success'=>true,'historical_supply_receipt'=>$core->reporting()->historicalSupplyReceipt((int)$raw,$canSeeCost)]);
    }
    if($action==='inventory_count_history'){
        $viewer=WebAction::requireAny($core,['shift_supervision']);
        if((string)($viewer['role']??'')!=='admin'&&!$core->auth()->hasCapability('inventory_view',$viewer))WebAction::json(['success'=>false,'code'=>'forbidden','message'=>'مجوز مشاهده انبار فعال نیست.'],403);
        $raw=(string)($_GET['count_id']??'');
        if(!preg_match('/^[1-9][0-9]{0,15}$/D',$raw))WebAction::json(['success'=>false,'code'=>'invalid_count_id','message'=>'شناسه شمارش انبار معتبر نیست.'],422);
        WebAction::json(['success'=>true,'historical_inventory_count'=>$core->reporting()->historicalInventoryCount((int)$raw)]);
    }
    if($action==='table_session_history'){
        WebAction::requireAny($core,['shift_supervision']);
        $raw=(string)($_GET['session_id']??'');
        if(!preg_match('/^[1-9][0-9]{0,15}$/D',$raw))WebAction::json(['success'=>false,'code'=>'invalid_session_id','message'=>'شناسه حساب معتبر نیست.'],422);
        WebAction::json(['success'=>true,'historical_table_session'=>$core->reporting()->historicalTableSession((int)$raw)]);
    }
    if($action==='item_lookup'){
        WebAction::requireAny($core,['cashier_accounts','shift_supervision']);
        WebAction::json(['success'=>true,'items'=>$core->reporting()->itemSalesLookup((string)($_GET['q']??''))]);
    }
    if($action==='item_groups'){
        WebAction::requireAny($core,['cashier_accounts','shift_supervision']);
        WebAction::json(['success'=>true,'groups'=>$core->reporting()->itemSalesGroups()]);
    }
    if($action==='item_sales_group'){
        WebAction::requireAny($core,['cashier_accounts','shift_supervision']);
        $type=(string)($_GET['group_type']??'');$groupId=filter_var($_GET['group_id']??'',FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
        if(!in_array($type,['category','family'],true)||$groupId===false)WebAction::json(['success'=>false,'code'=>'invalid_group','message'=>'دسته یا خانواده نامعتبر است.'],422);
        WebAction::json(['success'=>true,'item_sales'=>$core->reporting()->itemSalesGroupReport((string)($_GET['from']??''),(string)($_GET['to']??''),$type,(int)$groupId)]);
    }
    if($action==='item_sales_keyword'){
        WebAction::requireAny($core,['cashier_accounts','shift_supervision']);
        WebAction::json(['success'=>true,'item_sales'=>$core->reporting()->itemSalesKeywordReport((string)($_GET['from']??''),(string)($_GET['to']??''),(string)($_GET['q']??''))]);
    }
    if($action==='item_sales'){
        WebAction::requireAny($core,['cashier_accounts','shift_supervision']);
        $idsRaw=trim((string)($_GET['ids']??''));
        if($idsRaw===''||!preg_match('/^\d+(,\d+){0,29}$/D',$idsRaw))WebAction::json(['success'=>false,'code'=>'invalid_ids','message'=>'از ۱ تا ۳۰ محصول را انتخاب کنید.'],422);
        WebAction::json(['success'=>true,'item_sales'=>$core->reporting()->itemSalesReport((string)($_GET['from']??''),(string)($_GET['to']??''),explode(',',$idsRaw))]);
    }
    if($action==='pricing'){
        $viewer=WebAction::requireAny($core,['shift_supervision']);
        if(!$core->auth()->hasCapability('inventory_cost_view',$viewer))WebAction::json(['success'=>false,'code'=>'forbidden','message'=>'دسترسی مشاهده هزینه مواد فعال نیست.'],403);
        WebAction::json(['success'=>true,'pricing'=>$core->reporting()->catalogPricingReport()]);
    }
    if($action==='activity'){
        WebAction::requireAny($core,['shift_supervision']);
        $actorId=ActivityFilterInput::actorId($_GET['actor_id']??null);
        WebAction::json(['success'=>true,'activity'=>$core->reporting()->activityReport((string)($_GET['from']??''),(string)($_GET['to']??''),$actorId,ActivityFilterInput::family($_GET['family']??null),(string)($_GET['q']??''),ActivityFilterInput::pagination($_GET['limit']??null,'limit',40),ActivityFilterInput::pagination($_GET['offset']??null,'offset',0))]);
    }
    $viewer=WebAction::requireAny($core,['cashier_accounts','shift_supervision']);
    $report=$core->reporting()->report((string)($_GET['from']??''),(string)($_GET['to']??''));
    if(!$core->auth()->hasCapability('inventory_cost_view',$viewer))$report=\Sokna\Local\Domain\Reporting\ReportingService::restrictCostReport($report);
    WebAction::json(['success'=>true,'report'=>$report]);
}catch(Throwable $e){if(property_exists($e,'httpStatus'))WebAction::knownFailure($e);error_log('reports api: '.$e->getMessage());WebAction::json(['success'=>false,'code'=>'internal_error','message'=>'گزارش ساخته نشد.'],500);}
