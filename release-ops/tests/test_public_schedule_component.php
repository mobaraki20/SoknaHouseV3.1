<?php
declare(strict_types=1);
// Component fixture only. No database or live endpoint writes.
$repo=$argv[1]??__DIR__;
require $repo.'/src/Guest/GuestRuntimeService.php';
require $repo.'/src/Guest/GuestPageRenderer.php';
require $repo.'/src/Shared/IranTime.php';
use Sokna\PublicEdge\Guest\GuestRuntimeService;
use Sokna\PublicEdge\Guest\GuestPageRenderer;
class SchedulePDO extends PDO {
    public array $row=[];
    public function __construct(){}
    public function prepare(string $query,array $options=[]):PDOStatement|false{return new ScheduleStmt($this->row);}
}
class ScheduleStmt extends PDOStatement {
    public function __construct(private array $row){}
    public function execute(?array $params=null):bool{return true;}
    public function fetch(int $mode=PDO::FETCH_DEFAULT,int $cursorOrientation=PDO::FETCH_ORI_NEXT,int $cursorOffset=0):mixed{return $this->row;}
}
$checks=[];function check(string $k,bool $ok):void{global $checks;$checks[$k]=$ok;if(!$ok)throw new RuntimeException($k);}
function view(array $map,array $closed):array{$v=['guest_schedule_closed_ids'=>$closed,'guest_schedule_open_menu_keys'=>array_keys($map),'guest_schedule_menu_item_ids'=>$map];return $v+['guest_schedule_view_version'=>hash('sha256',json_encode($v,JSON_THROW_ON_ERROR))];}
function item(int $id,array $extra=[]):array{return $extra+['id'=>$id,'name'=>"ITEM-$id",'category_id'=>1,'category_name'=>'Food','price'=>10000,'available'=>true];}
$all=[item(1,['featured'=>true]),item(2),item(3,['available'=>false]),item(4,['variant_family_id'=>7,'variant_family_name'=>'Family','variant_members'=>[['item_id'=>4,'label'=>'Small'],['item_id'=>5,'label'=>'Large']]]),item(5,['variant_family_id'=>7,'variant_family_name'=>'Family','variant_members'=>[['item_id'=>4,'label'=>'Small'],['item_id'=>5,'label'=>'Large']]]),item(6,['bundle'=>['components'=>[['item_id'=>7,'mode'=>'fixed','quantity'=>1,'price_delta'=>0]]]]),item(7)];
$cats=[['id'=>1,'name'=>'Food']];$menus=[['menu_key'=>'breakfast','name'=>'Breakfast'],['menu_key'=>'main','name'=>'Main']];
$snapshot=['cafe_name'=>'Fixture','features'=>['table_sessions_enabled'=>true],'tables'=>[['id'=>1,'token'=>'test-table-token','name'=>'T1']],'menus'=>$menus,'catalogs'=>['breakfast'=>['menu'=>$menus[0],'categories'=>$cats,'items'=>[$all[0],$all[1]]],'main'=>['menu'=>$menus[1],'categories'=>$cats,'items'=>array_slice($all,1)]],'categories'=>$cats,'items'=>$all];
$pdo=new SchedulePDO();$runtime=new GuestRuntimeService($pdo);$renderer=new GuestPageRenderer($runtime);
function render(array $snapshot,array $schedule,bool $stale=false,string $menu=''):array{global $pdo,$renderer;$pdo->row=['installation_id'=>'fixture','display_name'=>'Fixture','active'=>1,'remote_enabled'=>1,'order_intake_enabled'=>1,'revision_id'=>'1','snapshot_json'=>json_encode($snapshot),'media_manifest_json'=>'[]','availability_json'=>json_encode($schedule+['items'=>[],'order_acceptance'=>['cafe'=>true,'bar'=>true,'kitchen'=>true]]),'last_sync_at'=>gmdate('c',time()-($stale?300:0)),'heartbeat_at'=>gmdate('c')];$r=$renderer->render('fixture',['menu'=>$menu],['changes'=>'/guest/changes']);check('http_render_'.count($GLOBALS['checks']),$r['status']===200);preg_match_all('/data-sg-item data-item-id="(\d+)"/',$r['body'],$m);preg_match('/<script[^>]*data-sg-items-json[^>]*>(.*?)<\/script>/s',$r['body'],$j);return [array_map('intval',$m[1]),$r['body'],json_decode($j[1]??'[]',true)];}
$before=view(['main'=>[2,3,4,6]],[1,5,7]);$during=view(['breakfast'=>[1,2],'main'=>[2,3,4,5,6]],[7]);$none=view([],[1,2,3,4,5,6,7]);
check('complete_contract',GuestRuntimeService::scheduleView($before)===$before);check('explicit_empty_map',GuestRuntimeService::scheduleView($none)===$none);check('legacy_absent',GuestRuntimeService::scheduleView(['guest_schedule_closed_ids'=>[1]])===null);check('bad_version',GuestRuntimeService::scheduleView(array_replace($before,['guest_schedule_view_version'=>'bad']))===null);check('inconsistent_membership',GuestRuntimeService::scheduleView(array_replace($before,['guest_schedule_closed_ids'=>[2]]))===null);
[$ids,$html,$metadata]=render($snapshot,$before,false,'breakfast');check('closed_menu_fallback_and_shared',in_array(2,$ids,true)&&!in_array(1,$ids,true));check('closed_menu_hidden',!str_contains($html,'data-schedule-menu-key="breakfast"'));check('soldout_visible',in_array(3,$ids,true));check('hidden_variant',!in_array(5,$ids,true));check('bundle_root_visible',in_array(6,$ids,true)&&!in_array(7,$ids,true));$by=array_column($metadata,null,'id');check('bundle_dependency_retained',isset($by[7])&&$by[7]['schedule_visible']===false&&$by[7]['schedule_open']===false);check('soldout_not_orderable',($by[3]['available']??true)===false);check('version_in_html',str_contains($html,$before['guest_schedule_view_version']));
[$ids,$html]=render($snapshot,$during,false,'breakfast');check('breakfast_open',in_array(1,$ids,true)&&in_array(2,$ids,true));check('both_menu_links',str_contains($html,'data-schedule-menu-key="breakfast"')&&str_contains($html,'data-schedule-menu-key="main"'));
[$ids,$html]=render($snapshot,$none);check('no_empty_root_fallback',$ids===[]);check('empty_menus_hidden',!str_contains($html,'data-schedule-menu-key="breakfast"'));
[$ids,$html]=render($snapshot,$before,true,'breakfast');check('stale_retains_restriction',!in_array(1,$ids,true)&&in_array(2,$ids,true));
[$ids,$html]=render($snapshot,['guest_schedule_closed_ids'=>[1]],false,'breakfast');check('legacy_projection_compatible',in_array(1,$ids,true));
$merged=$snapshot;$merged['presentation']['menu_groups_visible']=false;$merged['catalogs']=['breakfast'=>['menu'=>$menus[0],'categories'=>$cats,'items'=>$all]];$merged['menus']=[$menus[0]];
[$ids,$html]=render($merged,$before);check('merged_keeps_other_open_membership',in_array(2,$ids,true)&&in_array(6,$ids,true)&&!in_array(1,$ids,true));
echo json_encode(['status'=>'PASS_PUBLIC_SCHEDULE_RENDERER_COMPONENT_ONLY','checks'=>$checks,'pdo_fixture'=>true,'native_database'=>false,'browser'=>false,'production_authorized'=>false],JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR),"\n";
