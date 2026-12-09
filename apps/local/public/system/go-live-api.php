<?php
declare(strict_types=1);
use Sokna\Local\UI\WebAction;
use Sokna\Local\Domain\System\GoLiveResetCoordinator;
$core=require dirname(__DIR__).'/_app.php';
$user=WebAction::requireAny($core,[]);
if(($user['role']??'')!=='admin')WebAction::json(['success'=>false,'code'=>'forbidden'],403);
require_once dirname(__DIR__,2).'/src/Domain/System/GoLiveResetEngine.php';
require_once dirname(__DIR__,2).'/src/Domain/System/GoLiveResetCoordinator.php';
try{
    $coordinator=new GoLiveResetCoordinator($core);
    if(($_SERVER['REQUEST_METHOD']??'GET')==='GET'){
        WebAction::json(['success'=>true,'inspection'=>$coordinator->inspect()]);
    }
    $req=WebAction::requireMutation();
    if(($req['action']??'')!=='go_live_clear_approved_test_data'||($req['ack']??'')!=='CLEAR_TEST_DATA')
        WebAction::json(['success'=>false,'code'=>'GOLIVE_ACTION_INVALID'],422);
    @set_time_limit(150);
    $result=$coordinator->execute();
    WebAction::json(['success'=>true,'reset'=>$result]);
}catch(Throwable $error){
    $code=$error instanceof \RuntimeException?$error->getMessage():'GOLIVE_UNEXPECTED_ERROR';
    if(!preg_match('/^GOLIVE_[A-Z0-9_]+$/D',$code))$code='GOLIVE_UNEXPECTED_ERROR';
    WebAction::json(['success'=>false,'code'=>$code,'message'=>'پاکسازی کامل نشده است. وضعیت دقیق همین مرحله ثبت شد؛ داده‌های ثابت نباید تغییر کرده باشند.'],409);
}
