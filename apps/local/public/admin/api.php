<?php
declare(strict_types=1);

use Sokna\Local\UI\WebAction;

$core=require dirname(__DIR__).'/_app.php';
$user=WebAction::requireAny($core,[]);
try{
    if(($_SERVER['REQUEST_METHOD']??'GET')==='GET'){
        $action=(string)($_GET['action']??'snapshot');
        if($action==='snapshot'){$snapshot=$core->adminControls()->snapshot($user);$snapshot['qr_public_base_url']=$core->publicEdgeSyncClient()->publicBaseUrl();$ac=$core->snapshotGuard()->capture('admin','accommodation_module',null,'وضعیت امکان اقامتگاه در دسترس نیست.',fn():array=>$core->integrationSettings()->accommodationModuleSnapshot($core->database()));if(is_array($ac['value']))$snapshot['modules'][]=$ac['value'];elseif($ac['error']!==null)$snapshot['errors']['modules']=$ac['error'];WebAction::json(['success'=>true,'snapshot'=>$snapshot]);}
        WebAction::json(['success'=>false,'code'=>'invalid_action','message'=>'عملیات معتبر نیست.'],422);
    }
    $data=WebAction::requireMutation();$action=(string)($data['action']??'');
    if($action==='team_member_save')WebAction::json(['success'=>true,'result'=>$core->adminControls()->saveTeamMember($data,$user)]);
    if($action==='user_save')WebAction::json(['success'=>true,'result'=>$core->adminControls()->saveUser($data,$user)]);
    if($action==='personnel_save')WebAction::json(['success'=>true,'result'=>$core->adminControls()->savePersonnel($data,$user)]);
    if($action==='settings_save')WebAction::json(['success'=>true,'result'=>$core->adminControls()->saveSettings($data,$user)]);
    if($action==='module_toggle'){
        $key=(string)($data['module_key']??'');$enabled=(bool)($data['enabled']??false);
        if($key==='accommodation'){if(($user['role']??'')!=='admin')WebAction::json(['success'=>false,'code'=>'forbidden','message'=>'مدیریت امکانات فقط برای مدیر مجاز است.'],403);$result=$core->integrationSettings()->setAccommodationEnabled($enabled,$core->database());}
        else $result=$key==='tax'?$core->tax()->setEnabled($enabled,$user):$core->adminControls()->setModule($key,$enabled,$user);
        WebAction::json(['success'=>true,'result'=>$result]);
    }
    if($action==='table_save')WebAction::json(['success'=>true,'result'=>$core->adminControls()->saveTable($data,$user)]);
    if($action==='tables_bulk_create')WebAction::json(['success'=>true,'result'=>$core->adminControls()->bulkCreateTables($data,$user)]);
    if($action==='qr_rotate')WebAction::json(['success'=>true,'result'=>$core->adminControls()->rotateQr((int)($data['table_id']??0),$user,false,isset($data['expected_access_token'])?(string)$data['expected_access_token']:null)]);
    if($action==='qr_restore')WebAction::json(['success'=>true,'result'=>$core->adminControls()->rotateQr((int)($data['table_id']??0),$user,true,isset($data['expected_access_token'])?(string)$data['expected_access_token']:null)]);
    WebAction::json(['success'=>false,'code'=>'invalid_action','message'=>'عملیات معتبر نیست.'],422);
}catch(\Throwable $e){
    if(property_exists($e,'httpStatus'))WebAction::knownFailure($e);
    WebAction::unexpected($core,$e,'admin.web_action_failed','عملیات مدیریتی کامل نشد.');
}
