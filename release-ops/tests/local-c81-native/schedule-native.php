<?php
declare(strict_types=1);
// Disposable MariaDB fixture only, no network/operational system/real customer data.
if(PHP_SAPI!=='cli'||getenv('GITHUB_ACTIONS')!=='true'||getenv('RUNNER_ENVIRONMENT')!=='github-hosted'||getenv('SOKNA_QA_DISPOSABLE')!=='YES')exit(2);
$root=realpath($argv[1]);$tmp=realpath((string)getenv('RUNNER_TEMP'));if($root===false||$tmp===false||!str_starts_with($root,$tmp.DIRECTORY_SEPARATOR))exit(2);
require $root.'/Web/bootstrap.php';require_once $root.'/Web/src/Domain/GuestLan/GuestLanRuntimeService.php';require_once $root.'/Web/src/Domain/GuestLan/GuestLanPageRenderer.php';$cfg=require $root.'/config.php';$core=sokna_local_bootstrap($cfg);$p=$core->database();
$actor=$p->query("SELECT id,role FROM users WHERE username='c79-owner'")->fetch(PDO::FETCH_ASSOC);if(!$actor)throw new RuntimeException('fixture admin missing');
$admin=$core->catalogAdmin();$order=$core->orderCatalog();$builder=$core->publicProjectionBuilder();$guest=$core->guestContent();$checks=[];
function verify(string $n,bool $v):void{global $checks;$checks[$n]=$v;if(!$v)throw new RuntimeException($n);}
function clockAt(PDO $p,string $local):void{$epoch=(new DateTimeImmutable($local,new DateTimeZone('Asia/Tehran')))->getTimestamp();$p->exec('SET timestamp = '.$epoch);if($p->query('SELECT NOW()')->fetchColumn()!==$local)throw new RuntimeException('fixture Iran clock mismatch');}
function menu($admin,array $actor,string $name,array $extra=[]):int{return (int)$admin->saveMenu($extra+['name'=>$name,'status'=>'active','sort_order'=>990],$actor)['id'];}
function item($admin,array $actor,int $cat,array $menus,string $name,array $extra=[]):int{return (int)$admin->saveItem($extra+['category_id'=>$cat,'name'=>$name,'price'=>18000,'lifecycle_status'=>'active','available'=>true,'guest_visible'=>true,'staff_visible'=>true,'menu_ids'=>$menus,'preparation_station'=>'kitchen','sellable_kind'=>'menu_item'],$actor)['id'];}
function menuKey(PDO $p,int $id):string{$q=$p->prepare('SELECT menu_key FROM menus WHERE id=?');$q->execute([$id]);return (string)$q->fetchColumn();}
function visible(array $state,string $key,int $id):bool{return in_array($id,$state['guest_schedule_menu_item_ids'][$key]??[],true);}
function state($order):array{$s=$order->guestScheduleView();verify('same_canonical_closed_ids_'.$GLOBALS['case'], $s['guest_schedule_closed_ids']===$order->guestScheduleClosedItemIds());return $s;}
function allowed(PDO $p,$order,int $id,string $source):bool{$p->beginTransaction();try{$order->snapshotRowsTx($order->normalizeRows([['id'=>$id,'quantity'=>1]]),$source);return true;}catch(\Sokna\Local\Domain\Orders\OrderCommitException $e){if($e->errorCode!=='item_unavailable')throw $e;return false;}finally{if($p->inTransaction())$p->rollBack();}}
function groupSetting($guest,array $actor,bool $on):void{$s=$guest->snapshot($actor);$guest->saveThemeDraft(['theme_package_id'=>$s['draft_theme']['package_id'],'settings'=>['menu_groups_visible'=>$on,'staff_menu_groups_visible'=>true]],$actor);$guest->publishDraft($actor);}
function card(string $html,int $id):bool{return str_contains($html,'data-sg-item data-item-id="'.$id.'"');}
function render($builder,string $key):string{$r=new \Sokna\Local\Domain\GuestLan\GuestLanPageRenderer(new \Sokna\Local\Domain\GuestLan\GuestLanRuntimeService($builder,'qa-schedule'));$result=$r->render('qa-schedule',['menu'=>$key],['transport_mode'=>'local_lan']);if($result['status']!==200)throw new RuntimeException('renderer HTTP status');return $result['body'];}
try{
 $breakfast=menu($admin,$actor,'R13 Breakfast',['daily_start'=>'07:00','daily_end'=>'12:00']);
 $cafe=menu($admin,$actor,'R13 Cafe');
 $night=menu($admin,$actor,'R13 Overnight',['schedule_days'=>[4],'daily_start'=>'22:00','daily_end'=>'02:00']);
 $empty=menu($admin,$actor,'R13 Empty');
 $cat=(int)$admin->saveCategory(['name'=>'R13 Guest Category','lifecycle_status'=>'active','guest_visible'=>true,'staff_visible'=>true,'menu_ids'=>[$breakfast,$cafe,$night]],$actor)['id'];
 $b=item($admin,$actor,$cat,[$breakfast],'R13 breakfast');$shared=item($admin,$actor,$cat,[$breakfast,$cafe],'R13 shared');
 $special=item($admin,$actor,$cat,[$breakfast],'R13 special',['daily_start'=>'08:00','daily_end'=>'10:00']);
 $sold=item($admin,$actor,$cat,[$breakfast],'R13 sold out',['available'=>false]);
 $date=item($admin,$actor,$cat,[$cafe],'R13 dated',['schedule_start'=>'2026-12-23T00:00:00','schedule_end'=>'2026-12-23T23:59:59']);
 $exact=item($admin,$actor,$cat,[$cafe],'R13 exact dates',['schedule_start'=>'2026-12-23T09:15:12','schedule_end'=>'2026-12-23T09:16:23']);
 $n=item($admin,$actor,$cat,[$night],'R13 night');$staff=item($admin,$actor,$cat,[$cafe],'R13 staff',['guest_visible'=>false]);
 $bk=menuKey($p,$breakfast);$ck=menuKey($p,$cafe);$nk=menuKey($p,$night);$ek=menuKey($p,$empty);
 groupSetting($guest,$actor,true);
 $case='before';clockAt($p,'2026-12-23 06:59:59');$before=state($order);verify('before_breakfast_closed',!isset($before['guest_schedule_menu_item_ids'][$bk])&&in_array($b,$before['guest_schedule_closed_ids'],true));verify('shared_visible_in_cafe_before',visible($before,$ck,$shared)&&!in_array($shared,$before['guest_schedule_closed_ids'],true));verify('guest_refused_before_staff_allowed',!allowed($p,$order,$b,'guest')&&allowed($p,$order,$b,'staff'));
 $case='start';clockAt($p,'2026-12-23 07:00:00');$start=state($order);verify('start_inclusive',visible($start,$bk,$b)&&allowed($p,$order,$b,'guest'));verify('item_intersection_not_yet_open',!visible($start,$bk,$special));verify('sold_out_visible_but_not_orderable',visible($start,$bk,$sold)&&!allowed($p,$order,$sold,'guest'));verify('empty_and_staff_only_excluded',!isset($start['guest_schedule_menu_item_ids'][$ek])&&!visible($start,$ck,$staff));
 $html=render($builder,$bk);verify('renderer_open_and_sold_out',card($html,$b)&&card($html,$sold)&&!card($html,$special));verify('renderer_uses_canonical_view',str_contains($html,'data-schedule-view-version="'.$start['guest_schedule_view_version'].'"'));
 $case='during';clockAt($p,'2026-12-23 08:00:00');$during=state($order);verify('special_visible_at_own_start',visible($during,$bk,$special)&&allowed($p,$order,$special,'guest'));
 $case='exact_date';clockAt($p,'2026-12-23 09:15:12');$exactState=state($order);verify('exact_old_datetime_seconds_preserved',visible($exactState,$ck,$exact));clockAt($p,'2026-12-23 09:16:24');verify('exact_date_end_refuses',!visible($order->guestScheduleView(),$ck,$exact));
 $case='item_end';clockAt($p,'2026-12-23 10:00:00');$endSpecial=state($order);verify('exclusive_item_end',!visible($endSpecial,$bk,$special)&&!allowed($p,$order,$special,'guest'));
 $case='last_second';clockAt($p,'2026-12-23 11:59:59');$last=state($order);verify('last_second_open',visible($last,$bk,$b));
 $case='menu_end';clockAt($p,'2026-12-23 12:00:00');$after=state($order);verify('exclusive_menu_end',!isset($after['guest_schedule_menu_item_ids'][$bk])&&!allowed($p,$order,$b,'guest')&&allowed($p,$order,$b,'staff'));verify('shared_membership_preserved',visible($after,$ck,$shared)&&allowed($p,$order,$shared,'guest'));verify('semantic_version_changes_at_boundary',$last['guest_schedule_view_version']!==$after['guest_schedule_view_version']&&$after['guest_schedule_view_version']===$order->guestScheduleView()['guest_schedule_view_version']);
 $av=$builder->availability();verify('existing_availability_channel_carries_view',$av['guest_schedule_view_version']===$after['guest_schedule_view_version']&&$av['guest_schedule_menu_item_ids']===$after['guest_schedule_menu_item_ids']);$hashState=$av;unset($hashState['version'],$hashState['generated_at']);verify('existing_availability_integrity_hash',\Sokna\Local\Domain\PublicEdge\PublicProjectionBuilder::hash($hashState)===$av['version']);
 $html=render($builder,$bk);verify('closed_menu_fallback_and_no_closed_cards',!card($html,$b)&&!card($html,$special)&&!str_contains($html,'data-schedule-menu-key="'.$bk.'"'));
 groupSetting($guest,$actor,false);$html=render($builder,$bk);verify('merged_view_has_shared_and_no_closed_breakfast',card($html,$shared)&&!card($html,$b));groupSetting($guest,$actor,true);
 $staffRows=$order->staffCatalogRows();verify('staff_still_sees_breakfast',in_array($b,array_column($staffRows,'id'),true));
 $case='night_start';clockAt($p,'2026-12-23 22:00:00');$nightState=state($order);verify('overnight_start_day_open',visible($nightState,$nk,$n));
 $case='night_next_day';clockAt($p,'2026-12-24 01:59:59');$nightState=state($order);verify('overnight_previous_day_open',visible($nightState,$nk,$n));verify('dated_product_next_day_hidden',!visible($nightState,$ck,$date));
 $case='night_end';clockAt($p,'2026-12-24 02:00:00');$nightState=state($order);verify('overnight_exclusive_end',!visible($nightState,$nk,$n));
 $case='wrong_day';clockAt($p,'2026-12-24 22:00:00');$nightState=state($order);verify('overnight_unselected_day_closed',!visible($nightState,$nk,$n));
 $status='PASS';
}catch(Throwable $e){$status='FAIL';$error=get_class($e).': '.$e->getMessage();}finally{try{$p->exec('SET timestamp = DEFAULT');}catch(Throwable){}}
$receipt=['scope'=>'NATIVE_DISPOSABLE_MARIADB_SCHEDULE_AND_ACTUAL_PHP_RENDER_NOT_LAN_OR_FIELD','status'=>$status,'checks'=>$checks,'production_authorized'=>false,'installation_authorized'=>false,'browser_or_public_pair_tested'=>false];if(isset($error))$receipt['error']=$error;
file_put_contents($argv[2],json_encode($receipt,JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR));echo json_encode($receipt,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR),"\n";exit($status==='PASS'?0:1);
