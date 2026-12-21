<?php
declare(strict_types=1);
use Sokna\Local\UI\WebAction;

$core=require dirname(__DIR__).'/_app.php';
$user=WebAction::requireAny($core,['orders_floor']);
// Separate namespace from paired installations; derive actor only from Local authentication.
$intentNamespace='local-web-order-v1:user:'.(int)$user['id'];
$intentId=static function(mixed $value):string {
    if(!is_string($value)||preg_match('/^local-order-[a-f0-9]{32}$/D',$value)!==1)
        throw new \Sokna\Local\Domain\Orders\TableDraftException('invalid_intent','شناسه ثبت سفارش معتبر نیست.',422);
    return $value;
};
$trace=static function(string $id,string $stage,int $started=0)use($core,$intentNamespace):void {
    // Never log raw request ID, payload, order contents, actor or error text.
    try{$core->observability()->logEvent('info','local.order_intent.'.$stage,[
        'trace_id'=>\Sokna\Local\Domain\LanStaff\LanStaffRealtimeReceiptService::traceId($intentNamespace,$id),
        'elapsed_ms'=>$started>0?max(0,(int)round(microtime(true)*1000)-$started):0,
    ]);}catch(\Throwable){}
};
$publicReceipt=static function(?array $receipt):?array {
    if($receipt===null)return null;
    $state=(string)($receipt['state']??'unknown_review');$result=(array)($receipt['result']??[]);
    if(($receipt['error_code']??'')==='request_id_conflict')$state='unknown_review';
    $safe=[];
    if($state==='committed')foreach(['order_id','order_number','session_id','draft_id','draft_version','total_amount'] as $key)$safe[$key]=(int)($result[$key]??0);
    if($state==='rejected')$safe=['code'=>(string)($receipt['error_code']??''),'message'=>(string)($result['message']??'ثبت سفارش انجام نشد.')];
    return ['state'=>$state,'result'=>$safe,'error_code'=>(string)($receipt['error_code']??'')];
};
try{
    if(($_SERVER['REQUEST_METHOD']??'GET')==='GET'){
        $action=(string)($_GET['action']??'workspace');
        if($action==='workspace')WebAction::json($core->orderWorkspace()->staffWorkspace($user));
        if($action==='draft_finalize_receipt'){
            $core->staffQuickOrders()->assertActor($user);$id=$intentId($_GET['intent_id']??null);
            $receipt=$core->lanStaffRealtimeReceipts()->result($intentNamespace,$id);
            $trace($id,$receipt===null?'receipt_missing':(($receipt['state']??'')==='committed'?'receipt_recovered':'receipt_checked'));
            WebAction::json(['success'=>true,'receipt'=>$publicReceipt($receipt)]);
        }
        if($action==='draft')WebAction::json($core->tableDrafts()->get((int)($_GET['table_id']??0),$user));
        WebAction::json(['success'=>false,'code'=>'invalid_action','message'=>'عملیات معتبر نیست.'],422);
    }
    $data=WebAction::requireMutation();$action=(string)($data['action']??'');
    if($action==='quick_order')WebAction::json($core->staffQuickOrders()->commit($data,$user));
    if($action==='draft_save')WebAction::json($core->tableDrafts()->save($data,$user));
    if($action==='draft_finalize_intent'){
        $core->staffQuickOrders()->assertActor($user);$id=$intentId($data['intent_id']??null);
        $expires=$data['expires_at']??null;$payload=$data['payload']??null;
        if(!is_string($expires)||preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\.\d{3}Z$/D',$expires)!==1||!is_array($payload)||!isset($payload['expected_draft_id']))
            WebAction::json(['success'=>false,'code'=>'invalid_intent','message'=>'درخواست ثبت معتبر نیست.'],422);
        // Bound the admission deadline without modifying the original replay envelope.
        if((strtotime($expires)?:0)>time()+900)WebAction::json(['success'=>false,'code'=>'invalid_intent_deadline','message'=>'ساعت دستگاه و سامانه را بررسی کنید.'],422);
        $envelope=['request_id'=>$id,'kind'=>'table_draft.finalize_atomic','actor_projection_id'=>'user:'.(int)$user['id'],'expires_at'=>$expires,'payload'=>$payload];
        $started=(int)round(microtime(true)*1000);$trace($id,'received');
        try{
            $receipt=$core->lanStaffRealtimeReceipts()->dispatchAtomic($intentNamespace,$envelope,static fn():array=>$core->tableDraftRealtime()->dispatch($envelope));
        }catch(\Throwable $e){$trace($id,'outcome_unknown',$started);throw $e;}
        $trace($id,($receipt['state']??'')==='committed'?'committed':(($receipt['state']??'')==='rejected'?'rejected':'outcome_unknown'),$started);
        WebAction::json(['success'=>true,'receipt'=>$publicReceipt($receipt)]);
    }
    if($action==='draft_readback_trace'){
        $core->staffQuickOrders()->assertActor($user);$id=$intentId($data['intent_id']??null);
        $stage=(string)($data['stage']??'');$receipt=$core->lanStaffRealtimeReceipts()->result($intentNamespace,$id);
        if(!in_array($stage,['readback_pending','readback_failed','readback_verified'],true)||($receipt['state']??'')!=='committed')
            WebAction::json(['success'=>false,'code'=>'trace_not_eligible','message'=>'رسید معتبر نیست.'],409);
        // Client-observed evidence, not an authoritative database or settlement result.
        $trace($id,'client_'.$stage);WebAction::json(['success'=>true]);
    }
    if($action==='draft_finalize')WebAction::json($core->tableDrafts()->finalize($data,$user));
    if($action==='draft_cancel')WebAction::json($core->tableDrafts()->cancel($data,$user));
    WebAction::json(['success'=>false,'code'=>'invalid_action','message'=>'عملیات معتبر نیست.'],422);
}catch(\Throwable $e){
    if(property_exists($e,'httpStatus'))WebAction::knownFailure($e);
    error_log('staff web action: '.$e->getMessage());
    WebAction::json(['success'=>false,'code'=>'internal_error','message'=>'عملیات انجام نشد؛ دوباره تلاش کنید.'],500);
}
