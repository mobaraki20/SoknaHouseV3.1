<?php
declare(strict_types=1);

$root=dirname(__DIR__,2);
$publicRendererPath=$root.'/apps/public/src/Guest/GuestPageRenderer.php';
$localRendererPath=$root.'/apps/local/src/Domain/GuestLan/GuestLanPageRenderer.php';
if(is_file($publicRendererPath))require_once $publicRendererPath;
if(is_file($localRendererPath))require_once $localRendererPath;

function requireCondition(bool $ok,string $reason):void
{
    if(!$ok){fwrite(STDERR,"FAIL ".$reason."\n");exit(1);}
}
function ids(array $items):array
{
    return array_values(array_map(static fn(array $item):int=>(int)($item['id']??0),$items));
}
$breakfast=['menu_key'=>'breakfast','categories'=>[['id'=>1,'name'=>'صبحانه']],'items'=>[
    ['id'=>101,'category_id'=>1,'category_name'=>'صبحانه','name'=>'آیتم صبحانه','available'=>true,'featured'=>false],
]];
$coffee=['menu_key'=>'coffee','categories'=>[['id'=>2,'name'=>'قهوه']],'items'=>[
    ['id'=>202,'category_id'=>2,'category_name'=>'قهوه','name'=>'آیتم قهوه','available'=>true,'featured'=>true],
]];
$lunch=['menu_key'=>'lunch','categories'=>[['id'=>3,'name'=>'پیتزا']],'items'=>[
    ['id'=>301,'category_id'=>3,'category_name'=>'پیتزا','name'=>'خانواده پیتزا','available'=>true,'featured'=>false,
     'variant_family_id'=>77,'variant_family_name'=>'پیتزای خانواده','variant_family_featured'=>true,
     'variant_members'=>[['item_id'=>301,'label'=>'کوچک'],['item_id'=>302,'label'=>'بزرگ']]],
    ['id'=>302,'category_id'=>3,'category_name'=>'پیتزا','name'=>'پیتزای بزرگ','price'=>250,'available'=>true,'featured'=>false,
     'variant_family_id'=>77,'variant_family_name'=>'پیتزای خانواده','variant_family_featured'=>true,
     'variant_members'=>[['item_id'=>301,'label'=>'کوچک'],['item_id'=>302,'label'=>'بزرگ']]],
]];
$snapshot=['presentation'=>['menu_groups_visible'=>true],'catalogs'=>['breakfast'=>$breakfast,'coffee'=>$coffee,'lunch'=>$lunch,'dinner'=>$lunch],'featured_order'=>[202,302]];
$availability=['items'=>['101'=>['available'=>true],'202'=>['available'=>true],'301'=>['available'=>true],'302'=>['available'=>true]]];

$publicClass='Sokna\\PublicEdge\\Guest\\GuestPageRenderer';
requireCondition(class_exists($publicClass),'PUBLIC_RENDERER_LOADS');
requireCondition(method_exists($publicClass,'featuredItemsAcrossMenus'),'PUBLIC_GLOBAL_FEATURED_HELPER_EXISTS');
requireCondition(method_exists($publicClass,'catalogRowsAcrossMenus'),'PUBLIC_CATALOG_ROWS_HELPER_EXISTS');
if(class_exists($publicClass)&&method_exists($publicClass,'featuredItemsAcrossMenus')){
    $public=(new ReflectionClass($publicClass))->newInstanceWithoutConstructor();
    $publicFeatured=(new ReflectionMethod($publicClass,'featuredItemsAcrossMenus'))->invoke($public,$snapshot,$availability,true,null,false,[202,302],$breakfast);
    requireCondition(ids($publicFeatured)===[202,301],'PUBLIC_FEATURED_GLOBAL_MENU_ORDER_AND_FAMILY_DEDUP');
    $publicRows=(new ReflectionMethod($publicClass,'catalogRowsAcrossMenus'))->invoke($public,$snapshot,$breakfast);
    $publicRowsIds=ids($publicRows);sort($publicRowsIds);
    requireCondition($publicRowsIds===[101,202,301,302],'PUBLIC_CLIENT_ITEM_MAP_CONTAINS_ALL_ACTIVE_MENU_ROWS');
    $publicSelected=(new ReflectionMethod($publicClass,'categoriesWithItems'))->invoke($public,$breakfast,$availability,true,null,[202,302]);
    requireCondition(ids(array_merge(...array_map(static fn(array $category):array=>$category['items']??[],$publicSelected)))===[101],'PUBLIC_SELECTED_MENU_BODY_STAYS_SCOPED');
    $publicJs=file_get_contents($root.'/apps/public/assets/scds/guest.js');
    requireCondition(is_string($publicJs)&&str_contains($publicJs,"const key = 'sokna:featured-rotation:v1:' + String(root.dataset.installationId || '');"),'PUBLIC_FEATURED_ROTATION_STATE_IS_PER_INSTALLATION');
}

$localClass='Sokna\\Local\\Domain\\GuestLan\\GuestLanPageRenderer';
requireCondition(class_exists($localClass),'LOCAL_RENDERER_LOADS');
requireCondition(method_exists($localClass,'featuredItemsAcrossMenus'),'LOCAL_GLOBAL_FEATURED_HELPER_EXISTS');
requireCondition(method_exists($localClass,'catalogRowsAcrossMenus'),'LOCAL_CATALOG_ROWS_HELPER_EXISTS');
if(class_exists($localClass)&&method_exists($localClass,'featuredItemsAcrossMenus')){
    $local=(new ReflectionClass($localClass))->newInstanceWithoutConstructor();
    $localFeatured=(new ReflectionMethod($localClass,'featuredItemsAcrossMenus'))->invoke($local,$snapshot,$availability,[202,302],$breakfast);
    requireCondition(ids($localFeatured)===[202,301],'LOCAL_FEATURED_GLOBAL_MENU_ORDER_AND_FAMILY_DEDUP');
    $localRows=(new ReflectionMethod($localClass,'catalogRowsAcrossMenus'))->invoke($local,$snapshot,$breakfast);
    $localRowsIds=ids($localRows);sort($localRowsIds);
    requireCondition($localRowsIds===[101,202,301,302],'LOCAL_CLIENT_ITEM_MAP_CONTAINS_ALL_ACTIVE_MENU_ROWS');
    $localSelected=(new ReflectionMethod($localClass,'categoriesWithItems'))->invoke($local,$breakfast,$availability,null,[202,302]);
    requireCondition(ids(array_merge(...array_map(static fn(array $category):array=>$category['items']??[],$localSelected)))===[101],'LOCAL_SELECTED_MENU_BODY_STAYS_SCOPED');
}

$scheduled=$availability+['guest_schedule_view_version'=>'fixture-v1','guest_schedule_menu_item_ids'=>['breakfast'=>[101],'coffee'=>[],'lunch'=>[301,302],'dinner'=>[301,302]]];
$publicClass='Sokna\\PublicEdge\\Guest\\GuestPageRenderer';
if(class_exists($publicClass)&&method_exists($publicClass,'featuredItemsAcrossMenus')){
    $public=(new ReflectionClass($publicClass))->newInstanceWithoutConstructor();
    $publicScheduled=(new ReflectionMethod($publicClass,'featuredItemsAcrossMenus'))->invoke($public,$snapshot,$scheduled,true,$scheduled,false,[202,302],$breakfast);
    requireCondition(ids($publicScheduled)===[301],'PUBLIC_GLOBAL_FEATURED_RESPECTS_PER_MENU_SCHEDULE');
}
if(class_exists($localClass)&&method_exists($localClass,'featuredItemsAcrossMenus')){
    $local=(new ReflectionClass($localClass))->newInstanceWithoutConstructor();
    $localScheduled=(new ReflectionMethod($localClass,'featuredItemsAcrossMenus'))->invoke($local,$snapshot,$scheduled,[202,302],$breakfast);
    requireCondition(ids($localScheduled)===[301],'LOCAL_GLOBAL_FEATURED_RESPECTS_PER_MENU_SCHEDULE');
}

$preview=file_get_contents($root.'/apps/local/public/assets/guest-content-workspace.js');
requireCondition(is_string($preview)&&str_contains($preview,'featuredItems:[...featuredItemMap.values()].sort(sortRows)'),'LOCAL_PREVIEW_FEATURED_ITEMS_ARE_GLOBAL');
$localJsPath=$root.'/apps/local/public/assets/scds/guest.js';
if(is_file($localJsPath)){
    $localJs=file_get_contents($localJsPath);
    requireCondition(is_string($localJs)&&str_contains($localJs,"const key='sokna:featured-rotation:v1:'+String(root.dataset.installationId||'');"),'LOCAL_FEATURED_ROTATION_STATE_IS_PER_INSTALLATION');
}
echo "PASS guest featured rail spans active menus; selected menu body remains scoped; family de-duplication, global order, per-menu schedules and Local preview verified\n";
