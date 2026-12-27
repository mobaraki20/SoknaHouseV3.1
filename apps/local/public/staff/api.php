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
$readbackReasonCodes=[
    'intent_not_committed','intent_identity_invalid','table_session_mismatch','account_collections_missing',
    'order_round_missing','order_number_mismatch','order_quantity_invalid','snapshot_totals_mismatch',
    'order_round_projection_mismatch','duplicate_order_round','round_totals_mismatch','round_lines_mismatch',
    'pending_order_count_mismatch','finance_account_missing','finance_account_shape_mismatch',
    'finance_collection_mismatch','finance_order_identity_mismatch','finance_order_totals_mismatch',
    'finance_order_mismatch','finance_unrepresented_order_mismatch','finance_snapshot_mismatch','finance_item_mismatch',
    'snapshot_financial_stale','snapshot_remote_stale','intent_storage_unconfirmed','readback_request_failed','readback_unclassified'
];
$trace=static function(string $id,string $stage,int $started=0,?string $reasonCode=null)use($core,$intentNamespace,$readbackReasonCodes):void {
    // Never log raw request ID, payload, order contents, actor or error text.
    $context=[
        'trace_id'=>\Sokna\Local\Domain\LanStaff\LanStaffRealtimeReceiptService::traceId($intentNamespace,$id),
        'elapsed_ms'=>$started>0?max(0,(int)round(microtime(true)*1000)-$started):0,
    ];
    if($stage==='client_readback_failed'&&$reasonCode!==null&&in_array($reasonCode,$readbackReasonCodes,true))$context['reason_code']=$reasonCode;
    try{$core->observability()->logEvent('info','local.order_intent.'.$stage,$context);}catch(\Throwable){}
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
        if($action==='draft_terminal_readback'){
            // A committed receipt can outlive the table/session it originally named.
            // Only the authenticated actor's exact receipt and finalized draft may
            // prove that a later canonical transition resolved that old readback.
            $actor=$core->staffQuickOrders()->assertActor($user);$id=$intentId($_GET['intent_id']??null);
            $tableId=(int)($_GET['table_id']??0);
            $receipt=$publicReceipt($core->lanStaffRealtimeReceipts()->result($intentNamespace,$id));
            $r=$receipt['result']??[];$terminal=null;
            if($tableId>0&&($receipt['state']??'')==='committed'&&($r['order_id']??0)>0&&($r['order_number']??0)>0&&($r['session_id']??0)>0&&($r['draft_id']??0)>0&&($r['draft_version']??0)>0){
                $q=$core->database()->prepare("SELECT o.table_id,o.session_id,o.status,s.table_id AS session_table_id,s.status AS session_status,s.live_table_guard,
                    orig.status AS original_status,orig.ended_reason AS original_ended_reason
                    FROM table_drafts d JOIN orders o ON o.id=d.final_order_id
                    JOIN table_sessions s ON s.id=o.session_id JOIN table_sessions orig ON orig.id=?
                    WHERE d.id=? AND d.state='finalized' AND d.version=? AND d.table_id=? AND d.finalized_by_user_id=?
                    AND o.id=? AND o.business_order_number=? AND o.order_source='staff'");
                $q->execute([$r['session_id'],$r['draft_id'],$r['draft_version'],$tableId,(int)$actor['id'],$r['order_id'],$r['order_number']]);
                $row=$q->fetch(\PDO::FETCH_ASSOC);
                if(is_array($row)){
                    $currentTable=(int)$row['table_id'];$currentSession=(int)$row['session_id'];
                    $coherent=$currentTable>0&&$currentTable===(int)$row['session_table_id'];
                    if($row['status']==='cancelled')$terminal='cancelled';
                    elseif($coherent&&$row['status']==='completed'&&$row['session_status']==='closed'&&$row['live_table_guard']===null)$terminal='closed';
                    elseif($coherent&&$row['status']==='accounted'&&$row['session_status']==='active'&&(int)$row['live_table_guard']===$currentTable&&
                        ($currentTable!==$tableId||$currentSession!==$r['session_id'])&&
                        ($currentSession===$r['session_id']||($row['original_status']==='closed'&&$row['original_ended_reason']==='moved')))$terminal='moved';
                }
            }
            WebAction::json(['success'=>true,'terminal'=>$terminal===null?null:['state'=>$terminal,'intent_id'=>$id,'table_id'=>$tableId,'result'=>$r]]);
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
        $reasonCode=null;
        if($stage==='readback_failed'){
            $candidate=$data['reason_code']??'readback_unclassified';
            $reasonCode=is_string($candidate)&&in_array($candidate,$readbackReasonCodes,true)?$candidate:'readback_unclassified';
        }
        $trace($id,'client_'.$stage,0,$reasonCode);WebAction::json(['success'=>true]);
    }
    if($action==='draft_finalize')WebAction::json($core->tableDrafts()->finalize($data,$user));
    if($action==='draft_cancel')WebAction::json($core->tableDrafts()->cancel($data,$user));
    WebAction::json(['success'=>false,'code'=>'invalid_action','message'=>'عملیات معتبر نیست.'],422);
}catch(\Throwable $e){
    if(property_exists($e,'httpStatus'))WebAction::knownFailure($e);
    error_log('staff web action: '.$e->getMessage());
    WebAction::json(['success'=>false,'code'=>'internal_error','message'=>'عملیات انجام نشد؛ دوباره تلاش کنید.'],500);
}
