<?php
declare(strict_types=1);
// Existing disposable native Local fixture; no installed system or external network access.
if(PHP_SAPI!=='cli'||getenv('GITHUB_ACTIONS')!=='true'||getenv('RUNNER_ENVIRONMENT')!=='github-hosted'||getenv('SOKNA_QA_DISPOSABLE')!=='YES')exit(2);
$root=realpath($argv[1]);$tmp=realpath((string)getenv('RUNNER_TEMP'));if($root===false||$tmp===false||!str_starts_with($root,$tmp.DIRECTORY_SEPARATOR))exit(2);
require $root.'/Web/bootstrap.php';$cfg=require $root.'/config.php';$core=sokna_local_bootstrap($cfg);$p=$core->database();
$actor=$p->query("SELECT id,role FROM users WHERE username='c79-owner'")->fetch(PDO::FETCH_ASSOC);if(!$actor)throw new RuntimeException('fixture admin missing');
$cat=$core->catalogAdmin();$guest=$core->guestContent();$checks=[];
function verify(string $name,bool $ok):void{global $checks;$checks[$name]=$ok;if(!$ok)throw new RuntimeException($name);}
function groupsContain(array $groups,int $item):bool{foreach($groups as $g)foreach($g['categories'] as $c)if(in_array($item,$c['item_ids'],true))return true;return false;}
function publishedIds(array $snapshot):array{$ids=[];foreach($snapshot['catalogs'] as $catalog)foreach($catalog['items'] as $item)$ids[]=(int)$item['id'];return $ids;}
function publishSettings($guest,array $actor,array $settings):array{$before=$guest->snapshot($actor);$guest->saveThemeDraft(['theme_package_id'=>$before['draft_theme']['package_id'],'settings'=>$settings],$actor);$guest->publishDraft($actor);return $guest->snapshot($actor);}
try{
 $day=(int)$p->query('SELECT DAYOFWEEK(NOW())')->fetchColumn();$otherDay=$day%7+1;
 $m=(int)$cat->saveMenu(['name'=>'R11 Staff Breakfast','status'=>'active','sort_order'=>991,'schedule_days'=>[$otherDay]],$actor)['id'];
 $c=(int)$cat->saveCategory(['name'=>'R11 Staff Category','lifecycle_status'=>'active','guest_visible'=>false,'staff_visible'=>true,'menu_ids'=>[$m]],$actor)['id'];
 $base=['category_id'=>$c,'name'=>'R11 Breakfast Item','price'=>18000,'lifecycle_status'=>'active','available'=>true,'guest_visible'=>false,'staff_visible'=>true,'menu_ids'=>[$m],'preparation_station'=>'kitchen','sellable_kind'=>'menu_item'];
 $i=(int)$cat->saveItem($base,$actor)['id'];
 $m2=(int)$cat->saveMenu(['name'=>'R11 Guest Sold Out','status'=>'active','sort_order'=>992],$actor)['id'];
 $c2=(int)$cat->saveCategory(['name'=>'R11 Guest Category','lifecycle_status'=>'active','guest_visible'=>true,'staff_visible'=>true,'menu_ids'=>[$m2]],$actor)['id'];
 $i2=(int)$cat->saveItem(['category_id'=>$c2,'name'=>'R11 Guest Sold Out Item','price'=>12000,'lifecycle_status'=>'active','available'=>false,'guest_visible'=>true,'staff_visible'=>true,'menu_ids'=>[$m2],'preparation_station'=>'cold_bar','sellable_kind'=>'menu_item'],$actor)['id'];
 $key=$p->query('SELECT menu_key FROM menus WHERE id='.$m)->fetchColumn();$key2=$p->query('SELECT menu_key FROM menus WHERE id='.$m2)->fetchColumn();
 $s=publishSettings($guest,$actor,['menu_groups_visible'=>true,'staff_menu_groups_visible'=>true]);
 verify('both_flags_on_readback',$s['draft_theme']['menu_groups_visible']===true&&$s['published_theme']['menu_groups_visible']===true&&$s['staff_menu_groups_visible']===true);
 $on=$core->orderWorkspace()->staffWorkspace($actor);verify('staff_breakfast_outside_schedule_grouped',in_array($m,array_column($on['catalog_groups'],'id'),true)&&groupsContain($on['catalog_groups'],$i)&&$otherDay!==$day);
 $snap=$core->publicProjectionBuilder()->guestPublish()['snapshot'];verify('staff_only_group_absent_from_guest',!in_array($key,array_column($snap['menus'],'menu_key'),true)&&!isset($snap['catalogs'][$key])&&!in_array($i,publishedIds($snap),true));
 verify('guest_sold_out_group_retained',isset($snap['catalogs'][$key2])&&in_array($i2,publishedIds($snap),true)&&($snap['catalogs'][$key2]['items'][0]['available']??null)===false);
 $s=publishSettings($guest,$actor,['menu_groups_visible'=>true,'staff_menu_groups_visible'=>false]);
 verify('staff_false_persisted_guest_true',$s['staff_menu_groups_visible']===false&&$s['published_theme']['menu_groups_visible']===true&&$p->query("SELECT setting_value FROM settings WHERE setting_key='staff.order_menu_groups_visible'")->fetchColumn()==='0');
 $off=$core->orderWorkspace()->staffWorkspace($actor);verify('staff_off_retains_all_catalog',count($off['catalog_groups'])===1&&$off['menu_groups_visible']===false&&$off['catalog']===$on['catalog']&&groupsContain($off['catalog_groups'],$i));
 $union=[];foreach($off['catalog_groups'][0]['categories'] as $cc)foreach($cc['item_ids'] as $ii)$union[]=$ii;$catalogIds=array_column($off['catalog'],'id');sort($union);sort($catalogIds);verify('staff_off_no_duplicate_or_lost_items',$union===$catalogIds);
 // Reuse standard order commit on the fixture while the selected menu is outside service days.
 $table=(int)$off['tables'][0]['id'];$order=$core->staffQuickOrders()->commit(['table_id'=>$table,'expected_session_id'=>0,'request_token'=>'r11-menu-fixture-order','items'=>[['id'=>$i,'quantity'=>1]]],$actor);verify('staff_order_with_groups_off_and_outside_hours',(int)($order['session_id']??0)>0);
 $s=publishSettings($guest,$actor,['menu_groups_visible'=>false,'staff_menu_groups_visible'=>true]);
 verify('guest_false_persisted_staff_true',$s['staff_menu_groups_visible']===true&&$s['draft_theme']['menu_groups_visible']===false&&$s['published_theme']['menu_groups_visible']===false);
 $snap=$core->publicProjectionBuilder()->guestPublish()['snapshot'];verify('guest_off_one_visible_group_no_staff_leak',count($snap['menus'])===1&&in_array($i2,publishedIds($snap),true)&&!in_array($i,publishedIds($snap),true));
 $s=publishSettings($guest,$actor,['menu_groups_visible'=>false,'staff_menu_groups_visible'=>false]);verify('both_off_persisted',$s['staff_menu_groups_visible']===false&&$s['published_theme']['menu_groups_visible']===false);
 $s=publishSettings($guest,$actor,[]);verify('omitted_flags_preserve_explicit_off',$s['staff_menu_groups_visible']===false&&$s['published_theme']['menu_groups_visible']===false);
 $s=publishSettings($guest,$actor,['menu_groups_visible'=>true,'staff_menu_groups_visible'=>true]);verify('both_reenabled',$s['staff_menu_groups_visible']===true&&$s['published_theme']['menu_groups_visible']===true&&in_array($m,array_column($core->orderWorkspace()->staffWorkspace($actor)['catalog_groups'],'id'),true));
 $status='PASS';
}catch(Throwable $e){$status='FAIL';$error=get_class($e).': '.$e->getMessage();}
$receipt=['scope'=>'NATIVE_DISPOSABLE_MARIADB_SERVICE_AND_ORDER_COMMIT_NOT_FIELD','status'=>$status,'checks'=>$checks,'production_authorized'=>false,'installation_authorized'=>false,'http_admin_form_tested'=>false];if(isset($error))$receipt['error']=$error;
file_put_contents($argv[2],json_encode($receipt,JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR));echo json_encode($receipt,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR),"\n";exit($status==='PASS'?0:1);
