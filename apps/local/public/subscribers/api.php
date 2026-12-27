<?php
declare(strict_types=1);
use Sokna\Local\UI\WebAction;
$core=require dirname(__DIR__).'/_app.php';$user=WebAction::requireAny($core,['cashier_accounts']);
try{
    if(($_SERVER['REQUEST_METHOD']??'GET')==='GET'){
        $action=(string)($_GET['action']??'search');
        if($action==='search'){$status=(string)($_GET['status']??'all');if($status==='archived'&&($user['role']??'')!=='admin')WebAction::json(['success'=>false,'code'=>'forbidden','message'=>'دسترسی به آرشیو مشتریان مجاز نیست.'],403);WebAction::json(['success'=>true]+$core->financeWorkspace()->subscriberDirectoryPage((string)($_GET['q']??''),$status,($_GET['debt']??'0')==='1',50,(int)($_GET['offset']??0)));}
        if($action==='settlement_search')WebAction::json(['success'=>true,'rows'=>$core->subscribers()->search((string)($_GET['q']??''),20)]);
        if($action==='detail'){$detail=$core->financeWorkspace()->subscriberDetail((int)($_GET['id']??0),80,['invoice_q'=>(string)($_GET['invoice_q']??''),'from'=>(string)($_GET['from']??''),'to'=>(string)($_GET['to']??''),'offset'=>(int)($_GET['offset']??0),'ledger_offset'=>(int)($_GET['ledger_offset']??0),'timeline'=>($_GET['timeline']??'0')==='1','ledger_type'=>(string)($_GET['ledger_type']??'all')]);if(!empty($detail['subscriber']['archived_at'])&&($user['role']??'')!=='admin')WebAction::json(['success'=>false,'code'=>'forbidden','message'=>'دسترسی به پرونده آرشیوشده مجاز نیست.'],403);WebAction::json(['success'=>true,'detail'=>$detail]);}
        if($action==='payment_status')WebAction::json(['success'=>true,'result'=>$core->subscriberAccounts()->paymentStatus((int)($_GET['subscriber_id']??0),(string)($_GET['request_id']??''),$user)]);
        WebAction::json(['success'=>false,'code'=>'invalid_action','message'=>'عملیات معتبر نیست.'],422);
    }
    $data=WebAction::requireMutation();$action=(string)($data['action']??'');
    if($action==='payment')WebAction::json(['success'=>true,'result'=>$core->subscriberAccounts()->payment($data,$user)]);
    if($action==='create')WebAction::json(['success'=>true,'result'=>$core->subscribers()->create($data,$user)]);
    if($action==='update')WebAction::json(['success'=>true,'result'=>$core->subscribers()->update((int)($data['subscriber_id']??0),$data,$user)]);
    if($action==='archive')WebAction::json(['success'=>true,'result'=>$core->subscribers()->archive((int)($data['subscriber_id']??0),$user)]);
    if($action==='restore')WebAction::json(['success'=>true,'result'=>$core->subscribers()->restore((int)($data['subscriber_id']??0),$user)]);
    if($action==='reverse_payment')WebAction::json(['success'=>true,'result'=>$core->subscriberAccounts()->reversePayment($data,$user)]);
    WebAction::json(['success'=>false,'code'=>'invalid_action','message'=>'عملیات معتبر نیست.'],422);
}catch(\Throwable $e){if(property_exists($e,'httpStatus'))WebAction::knownFailure($e);error_log('subscriber web action: '.$e->getMessage());WebAction::json(['success'=>false,'code'=>'internal_error','message'=>'عملیات حساب مشتری انجام نشد.'],500);}
