<?php
declare(strict_types=1);

use Sokna\Local\UI\WebAction;

$core=require dirname(__DIR__).'/_app.php';
$user=WebAction::requireAny($core,['catalog_manage']);
try{
    $catalog=$core->catalogAdmin();
    if(($_SERVER['REQUEST_METHOD']??'GET')==='GET'){
        $action=(string)($_GET['action']??'snapshot');

        if($action==='snapshot'){
            // The catalog master-data is the primary surface. Guest media and Inventory recipe
            // enrichment are optional and must never blank the whole Catalog workspace when one
            // secondary module is unavailable or mid-upgrade.
            $snapshot=$catalog->snapshot($user);
            $guard=$core->snapshotGuard();
            $media=$guard->capture('catalog','media',[],'تصاویر کاتالوگ فعلاً در دسترس نیستند؛ آیتم‌ها و دسته‌بندی‌ها همچنان قابل مدیریت‌اند.',fn():array=>$core->guestContent()->mediaLibrary($user));
            $recipe=$guard->capture('catalog','inventory_recipe',['inventory_items'=>[],'recipes'=>[]],'اطلاعات دستور مصرف انبار فعلاً در دسترس نیست؛ مدیریت کاتالوگ متوقف نشده است.',fn():array=>$core->inventoryOrders()->recipeEditorSnapshot($user));
            $snapshot['media']=$media['value'];
            $snapshot['inventory_recipe']=$recipe['value'];
            // Publication status is read-only and must not block Local catalog use.
            $publication=$guard->capture('catalog','public_sync',[],
                'وضعیت همگام‌سازی وب عمومی فعلاً قابل بررسی نیست.',
                fn():array=>$core->publicEdgePublisher()->guestPublicationState());
            $snapshot['public_sync']=array_intersect_key($publication['value'],array_flip(['status','message','last_ack_at','support_id']));
            $snapshot['errors']=[];
            if($publication['error']!==null)$snapshot['errors']['public_sync']=$publication['error'];
            if($media['error']!==null)$snapshot['errors']['media']=$media['error'];
            if($recipe['error']!==null)$snapshot['errors']['inventory_recipe']=$recipe['error'];
            WebAction::json(['success'=>true,'snapshot'=>$snapshot]);
        }
        if($action==='export')WebAction::json(['success'=>true,'bundle'=>$catalog->exportBundle($user)]);
        if($action==='category_delete_preview')WebAction::json(['success'=>true,'preview'=>$catalog->categoryDeletePreview((int)($_GET['id']??0),$user)]);
        WebAction::json(['success'=>false,'code'=>'invalid_action','message'=>'عملیات معتبر نیست.'],422);
    }
    $data=WebAction::requireMutation();$action=(string)($data['action']??'');
    $autoSync=static function(callable $write) use($core): never {
        $result=$write();
        // Existing periodic syncAutomaticProjection retries if the immediate request fails.
        try{$state=$core->publicEdgePublisher()->syncGuestAfterSave(2);}
        catch(\Throwable $e){
            // The Local write already committed. A failure to build or read the
            // publisher must not tell the operator that the Local write failed.
            $state=['status'=>'unknown','message'=>'تغییر در لوکال ذخیره شد؛ تأیید وب عمومی فعلاً قابل بررسی نیست.'];
            try{$id=substr($core->observability()->correlationId(),0,12);
                $core->observability()->logEvent('warning','catalog.public_sync_unavailable',['exception'=>get_class($e)],$id);
                $state['support_id']=$id;
            }catch(\Throwable){}
        }
        WebAction::json(['success'=>true,'result'=>$result,'public_sync'=>$state]);
    };

    if($action==='menu_save')$autoSync(fn()=>$catalog->saveMenu($data,$user));
    if($action==='category_save')$autoSync(fn()=>$catalog->saveCategory($data,$user));
    if($action==='item_full_save')$autoSync(fn()=>$catalog->saveCompleteItem($data,$user,$core->inventoryOrders()));
    if($action==='item_save')$autoSync(fn()=>$catalog->saveItem($data,$user));
    if($action==='recipe_save')WebAction::json(['success'=>true,'result'=>$core->inventoryOrders()->saveRecipeEditor((int)($data['menu_item_id']??0),is_array($data['components']??null)?$data['components']:[],$user,(bool)($data['reviewed']??true),(bool)($data['complete']??true))]);
    if($action==='tag_save')WebAction::json(['success'=>true,'result'=>$catalog->saveTag($data,$user)]);
    if($action==='item_state')$autoSync(fn()=>$catalog->setItemState((int)($data['id']??0),(string)($data['field']??''),(bool)($data['enabled']??false),$user));
    if($action==='item_lifecycle')$autoSync(fn()=>$catalog->setItemLifecycleState((int)($data['id']??0),(bool)($data['enabled']??false),$user));
    if($action==='item_retire')$autoSync(fn()=>$catalog->retireItem((int)($data['id']??0),isset($data['note'])?(string)$data['note']:null,$user));
    if($action==='item_restore')$autoSync(fn()=>$catalog->restoreItem((int)($data['id']??0),$user));
    if($action==='category_retire')$autoSync(fn()=>$catalog->retireCategory((int)($data['id']??0),isset($data['note'])?(string)$data['note']:null,$user));
    if($action==='category_restore')$autoSync(fn()=>$catalog->restoreCategory((int)($data['id']??0),$user));
    if($action==='category_permanent_delete')$autoSync(fn()=>$catalog->permanentlyDeleteArchivedCategory((int)($data['id']??0),(string)($data['expected_name']??''),$user));
    if($action==='featured_reorder')$autoSync(fn()=>$catalog->reorderFeaturedItems(is_array($data['ordered_ids']??null)?$data['ordered_ids']:[],$user));
    if($action==='variant_family_save')$autoSync(fn()=>$catalog->saveVariantFamily($data,$user));
    if($action==='variant_family_remove')$autoSync(fn()=>$catalog->removeVariantFamily((int)($data['id']??0),$user));
    if($action==='suggestions_save')$autoSync(fn()=>$catalog->saveSuggestions((int)($data['source_item_id']??0),is_array($data['suggested_item_ids']??null)?$data['suggested_item_ids']:[],$user));
    if($action==='bundle_save')$autoSync(fn()=>$catalog->saveBundle($data,$user));
    if($action==='bundle_remove')$autoSync(fn()=>$catalog->removeBundle((int)($data['bundle_item_id']??0),$user));
    if($action==='item_copy')$autoSync(fn()=>$catalog->copyItem((int)($data['id']??0),$user));
    if($action==='item_bulk')$autoSync(fn()=>$catalog->bulkUpdateItems($data,$user));
    if($action==='category_reorder')$autoSync(fn()=>$catalog->reorderCategoriesForMenu((int)($data['menu_id']??0),(array)($data['ordered_ids']??[]),$user));
    if($action==='item_reorder')$autoSync(fn()=>$catalog->reorderItemsForCategory((int)($data['category_id']??0),(array)($data['ordered_ids']??[]),$user));
    if($action==='media_assign_item')$autoSync(fn()=>$core->guestContent()->assignMediaToItem((int)($data['item_id']??0),(string)($data['media_key']??''),$user));
    if($action==='media_assign_category')$autoSync(fn()=>$core->guestContent()->assignMediaToCategory((int)($data['category_id']??0),(string)($data['media_key']??''),$user));
    if($action==='import_preview')WebAction::json(['success'=>true,'preview'=>$catalog->previewImport(is_array($data['bundle']??null)?$data['bundle']:[],$user)]);
    if($action==='import_apply')$autoSync(fn()=>$catalog->applyImport(is_array($data['bundle']??null)?$data['bundle']:[],$user));
    WebAction::json(['success'=>false,'code'=>'invalid_action','message'=>'عملیات معتبر نیست.'],422);
}catch(\Throwable $e){
    if(property_exists($e,'httpStatus'))WebAction::knownFailure($e);
    WebAction::unexpected($core,$e,'catalog_admin_failed','عملیات کاتالوگ انجام نشد.');
}
