<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'||getenv('GITHUB_ACTIONS')!=='true'||getenv('RUNNER_ENVIRONMENT')!=='github-hosted'||getenv('SOKNA_QA_DISPOSABLE')!=='YES')exit(2);
$root=realpath($argv[1]);$tmp=realpath((string)getenv('RUNNER_TEMP'));if($root===false||$tmp===false||!str_starts_with($root,$tmp.DIRECTORY_SEPARATOR))exit(2);
require $root.'/Web/bootstrap.php';$cfg=require $root.'/config.php';$core=sokna_local_bootstrap($cfg);$p=$core->database();
$actor=$p->query("SELECT id,role FROM users WHERE username='c79-owner'")->fetch(PDO::FETCH_ASSOC);if(!$actor)throw new RuntimeException('fixture admin missing');
$admin=$core->catalogAdmin();$builder=$core->publicProjectionBuilder();$guest=$core->guestContent();
function menu($admin,array $actor,string $name,array $extra=[]):int{return (int)$admin->saveMenu($extra+['name'=>$name,'status'=>'active','sort_order'=>990],$actor)['id'];}
function item($admin,array $actor,int $cat,array $menus,string $name,array $extra=[]):int{return (int)$admin->saveItem($extra+['category_id'=>$cat,'name'=>$name,'price'=>18000,'lifecycle_status'=>'active','available'=>true,'guest_visible'=>true,'staff_visible'=>true,'menu_ids'=>$menus,'preparation_station'=>'kitchen','sellable_kind'=>'menu_item'],$actor)['id'];}
function menuKey(PDO $p,int $id):string{$q=$p->prepare('SELECT menu_key FROM menus WHERE id=?');$q->execute([$id]);return (string)$q->fetchColumn();}
function clockAt(PDO $p,string $local):void{$epoch=(new DateTimeImmutable($local,new DateTimeZone('Asia/Tehran')))->getTimestamp();$p->exec('SET timestamp = '.$epoch);if($p->query('SELECT NOW()')->fetchColumn()!==$local)throw new RuntimeException('fixture Iran clock mismatch');}
$b=menu($admin,$actor,'QA breakfast',['daily_start'=>'07:00','daily_end'=>'12:00']);$c=menu($admin,$actor,'QA cafe');
$cat=(int)$admin->saveCategory(['name'=>'QA category','lifecycle_status'=>'active','guest_visible'=>true,'staff_visible'=>true,'menu_ids'=>[$b,$c]],$actor)['id'];
$breakfast=item($admin,$actor,$cat,[$b],'QA breakfast only');$shared=item($admin,$actor,$cat,[$b,$c],'QA shared');$sold=item($admin,$actor,$cat,[$c],'QA sold out',['available'=>false]);
$theme=$guest->snapshot($actor);$guest->saveThemeDraft(['theme_package_id'=>$theme['draft_theme']['package_id'],'settings'=>['menu_groups_visible'=>true,'staff_menu_groups_visible'=>true]],$actor);$guest->publishDraft($actor);
try{clockAt($p,'2026-12-23 07:00:00');$publish=$builder->guestPublish();$open=$builder->availability();clockAt($p,'2026-12-23 12:00:00');$closed=$builder->availability();}finally{$p->exec('SET timestamp = DEFAULT');}
$bk=menuKey($p,$b);$ck=menuKey($p,$c);
if(!in_array($breakfast,$open['guest_schedule_menu_item_ids'][$bk]??[],true)||isset($closed['guest_schedule_menu_item_ids'][$bk])||!in_array($shared,$closed['guest_schedule_menu_item_ids'][$ck]??[],true))throw new RuntimeException('Local boundary input mismatch');
file_put_contents($argv[2],json_encode(['publish'=>$publish,'open'=>$open,'closed'=>$closed,'ids'=>['breakfast'=>$breakfast,'shared'=>$shared,'sold'=>$sold],'keys'=>['breakfast'=>$bk,'cafe'=>$ck]],JSON_THROW_ON_ERROR));
echo 'PASS actual R13 projection boundary inputs',"\n";
