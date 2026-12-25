<?php
declare(strict_types=1);
use Sokna\Local\Domain\PublicEdge\PublicEdgeSyncException;
use Sokna\Local\UI\WebAction;
$core=require dirname(__DIR__).'/_app.php';$user=WebAction::requireAny($core,[]);
try{
    $service=$core->guestContent();$publisher=$core->publicEdgePublisher();
    if(($_SERVER['REQUEST_METHOD']??'GET')==='GET'){
        $action=(string)($_GET['action']??'snapshot');
        if($action==='theme_history'){
            $before=$_GET['before']??null;
            if($before!==null&&(!is_string($before)||filter_var($before,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]])===false))WebAction::json(['success'=>false,'message'=>'شناسه صفحه تاریخچه معتبر نیست.'],422);
            WebAction::json(['success'=>true,'result'=>$service->themeHistoryPage($user,$before===null?null:(int)$before)]);
        }
        if($action==='preview_catalog'){
            $catalog=$core->catalogAdmin()->snapshot($user);
            WebAction::json(['success'=>true,'catalog'=>[
                'menus'=>$catalog['menus']??[],
                'categories'=>$catalog['categories']??[],
                'items'=>$catalog['items']??[],
                'guest_schedule_view'=>$catalog['guest_schedule_view']??$core->orderCatalog()->guestScheduleView(),
                'variant_families'=>$catalog['variant_families']??[],
                'featured_order'=>$catalog['featured_order']??[],
                'campaigns'=>$core->marketing()->publicFeed()['campaigns']??[],
            ]]);
        }
        $snapshot=$service->snapshot($user);$snapshot['public_sync']=$publisher->guestPublicationState();
        WebAction::json(['success'=>true,'snapshot'=>$snapshot]);
    }
    $data=WebAction::requireMutation();$action=(string)($data['action']??'');
    // A successful Save is also a Local publication. Public delivery is attempted
    // immediately but an outage cannot undo the saved Local change.
    $saveAndPublish=static function (callable $save) use ($service,$publisher,$core,$user): never {
        $saved=$save();
        try{$local=$service->publishDraft($user);}
        catch(Throwable $e){
            $supportId=substr($core->observability()->correlationId(),0,12);
            $core->observability()->logEvent('error','guest.auto_publish_local_failed',['exception'=>get_class($e)],$supportId);
            WebAction::json(['success'=>true,'result'=>$saved,'publication'=>[
                'local_saved'=>true,'published'=>false,'status'=>'local_publish_error',
                'message'=>'تغییر در لوکال ذخیره شد، اما انتشار محلی کامل نشد؛ خطا را بررسی کنید.',
                'support_id'=>$supportId,
            ]]);
        }
        $state=$publisher->syncGuestAfterSave(2);
        WebAction::json(['success'=>true,'result'=>$saved,'publication'=>[
            'local_saved'=>true,'published'=>true,'revision'=>(int)($local['revision']??0),
            'status'=>(string)($state['status']??'pending'),'message'=>(string)($state['message']??''),
        ],'public_sync'=>$state]);
    };
    $syncAfterSave=static function(callable $save) use($publisher): never {
        $saved=$save();$state=$publisher->syncGuestAfterSave(2);
        WebAction::json(['success'=>true,'result'=>$saved,'publication'=>[
            'local_saved'=>true,'published'=>true,'status'=>(string)($state['status']??'pending'),
        ],'public_sync'=>$state]);
    };
    if($action==='theme_save')$saveAndPublish(fn()=> $service->saveThemeDraft($data,$user));
    if($action==='theme_rollback')$saveAndPublish(fn()=> $service->rollbackThemeRevision((int)($data['revision']??0),$user));
    if($action==='copy_save')$saveAndPublish(fn()=> $service->saveCopyDraft($data,$user));
    if($action==='public_settings_save')$saveAndPublish(fn()=> $service->savePublicSettingsDraft($data,$user));
    if($action==='identity_save')$saveAndPublish(fn()=> $service->saveBrandIdentityDraft((string)($data['media_key']??''),is_array($data['variants']??null)?$data['variants']:[],$user));
    if($action==='identity_reset')$saveAndPublish(fn()=> $service->resetBrandIdentityDraft($user));
    // Retain the old action for backward-compatible API clients and operator recovery.
    if($action==='publish')$saveAndPublish(static fn():array=>['existing_draft'=>true]);
    if($action==='public_sync')WebAction::json(['success'=>true,'public_sync'=>$publisher->syncGuestPublication()]);
    if($action==='media_assign')$syncAfterSave(fn()=> $service->assignMediaToItem((int)($data['item_id']??0),(string)($data['media_key']??''),$user));
    if($action==='media_focal')$syncAfterSave(fn()=> $service->updateFocal((string)($data['media_key']??''),(float)($data['focal_x']??0.5),(float)($data['focal_y']??0.5),$user));
    if($action==='media_alt')$syncAfterSave(fn()=> $service->updateAlt((string)($data['media_key']??''),(string)($data['alt_text']??''),$user));
    if($action==='media_archive')$syncAfterSave(fn()=> $service->archiveMedia((string)($data['media_key']??''),$user));
    if($action==='media_gc')WebAction::json(['success'=>true,'result'=>$service->garbageCollect($user,(bool)($data['dry_run']??true))]);
    WebAction::json(['success'=>false,'code'=>'invalid_action','message'=>'عملیات معتبر نیست.'],422);
}catch(Throwable $e){if(property_exists($e,'httpStatus'))WebAction::knownFailure($e);WebAction::unexpected($core,$e,'guest.content_api_failed','عملیات محتوای مهمان انجام نشد.');}
