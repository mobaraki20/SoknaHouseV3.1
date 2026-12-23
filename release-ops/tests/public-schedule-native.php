<?php
declare(strict_types=1);
// Disposable test router; product services, database and JS are real; NOT production router or signed WAN acceptance.
if(getenv('GITHUB_ACTIONS')!=='true'||getenv('RUNNER_ENVIRONMENT')!=='github-hosted'||getenv('SOKNA_QA_DISPOSABLE')!=='YES')exit(2);
$root=realpath((string)getenv('SOKNA_SCHEDULE_PUBLIC_ROOT'));$tmp=realpath((string)getenv('RUNNER_TEMP'));if($root===false||$tmp===false||!str_starts_with($root,$tmp.DIRECTORY_SEPARATOR))exit(2);
if(PHP_SAPI!=='cli'&&str_starts_with((string)$_SERVER['REQUEST_URI'],'/assets/'))return false;
require $root.'/bootstrap.php';
use Sokna\PublicEdge\Core\Migrations;
use Sokna\PublicEdge\Core\CanonicalJson;
use Sokna\PublicEdge\Guest\GuestAvailabilityService;
use Sokna\PublicEdge\Guest\GuestPublishService;
use Sokna\PublicEdge\Guest\GuestMediaStore;
use Sokna\PublicEdge\Guest\GuestPageRenderer;
use Sokna\PublicEdge\Guest\GuestRuntimeService;
use Sokna\PublicEdge\Guest\GuestCompatibilityService;
use Sokna\PublicEdge\Connectivity\ConnectivityService;
use Sokna\PublicEdge\Remote\RemoteReadModelService;
use Sokna\PublicEdge\Realtime\RealtimeService;
$fixture=json_decode(file_get_contents($tmp.'/schedule-input.json'),true,128,JSON_THROW_ON_ERROR);
$id='schedule-fixture';$action=$argv[1]??'';
if(PHP_SAPI==='cli'&&$action==='init'){$sql=new PDO('mysql:host=127.0.0.1;port=3306','root','fixture-db-only',[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);$sql->exec('CREATE DATABASE schedule_public');}
$p=new PDO('mysql:host=127.0.0.1;port=3306;dbname=schedule_public;charset=utf8mb4','root','fixture-db-only',[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);$p->exec("SET time_zone='+00:00'");
$r=new GuestRuntimeService($p);$renderer=new GuestPageRenderer($r);$conn=new ConnectivityService($p);$models=new RemoteReadModelService($p,$conn);$service=new GuestCompatibilityService($r,new RealtimeService($p,$conn,$models),$models);$av=new GuestAvailabilityService($p);
function assertOk(bool $condition,string $message):void{if(!$condition)throw new RuntimeException($message);}
if(PHP_SAPI==='cli'){
 if($action==='init'){
  assertOk(count((new Migrations($p,$root.'/database/migrations'))->migrate())===13,'13 native Public migrations');
  $p->prepare('INSERT INTO installations(installation_id,display_name) VALUES(?,?)')->execute([$id,'Schedule fixture']);
  $p->prepare('INSERT INTO installation_heartbeats(installation_id,last_seen_at) VALUES(?,UTC_TIMESTAMP())')->execute([$id]);
  $publish=(new GuestPublishService($p,new GuestMediaStore($tmp.'/schedule-media')))->publish($id,$fixture['publish']);assertOk($publish['status']===200,'exact R13 publish accepted: '.json_encode($publish));
  $payload=['fixture'=>true];$res=$models->sync($id,['models'=>[['format'=>'sokna-remote-read-v1','model_key'=>'guest_operational','source_version'=>CanonicalJson::sha256($payload),'generated_at'=>gmdate('c'),'payload'=>$payload]]]);assertOk(($res['body']['synced']??0)===1,'native guest read-model fixture');
  $checks=[];$ok=static function(string $k,bool $v)use(&$checks){$checks[$k]=$v;assertOk($v,$k);};
  $ok('exact_local_open_integrity_accepted',$av->sync($id,$fixture['open'])['status']===200);
  $a=$service->changes($id,['cursor'=>'','wait_ms'=>0])['body'];$ok('watch_returns_fresh_exact_local_map',$a['guest_schedule_view_version']===$fixture['open']['guest_schedule_view_version']&&$a['guest_schedule_menu_item_ids']===$fixture['open']['guest_schedule_menu_item_ids']);
  $bad=$fixture['open'];$bad['guest_schedule_closed_ids'][]=$fixture['ids']['breakfast'];$ok('changed_payload_without_hash_refused',$av->sync($id,$bad)['status']===422);
  $ok('exact_local_closed_integrity_accepted',$av->sync($id,$fixture['closed'])['status']===200);
  $b=$service->changes($id,['cursor'=>$a['cursor'],'wait_ms'=>0])['body'];$ok('schedule_changes_without_read_model_cursor_change',$b['cursor']===$a['cursor']&&$b['changed']===false&&$b['guest_schedule_view_version']===$fixture['closed']['guest_schedule_view_version']);
  $ok('closed_map_exact',$b['guest_schedule_menu_item_ids']===$fixture['closed']['guest_schedule_menu_item_ids']&&$b['guest_schedule_closed_ids']===$fixture['closed']['guest_schedule_closed_ids']);
  $p->prepare('UPDATE guest_availability_state SET last_sync_at=UTC_TIMESTAMP()-INTERVAL 5 MINUTE WHERE installation_id=?')->execute([$id]);
  $stale=$service->changes($id,['cursor'=>$a['cursor'],'wait_ms'=>0])['body'];$ok('stale_watch_does_not_reopen_or_publish_map',!isset($stale['guest_schedule_view_version'])&&$stale['guest_schedule_closed_ids']===null);
  $html=$renderer->render($id,['menu'=>$fixture['keys']['breakfast']],['changes'=>'/changes'])['body'];$ok('stale_initial_render_keeps_last_restriction',!str_contains($html,'data-sg-item data-item-id="'.$fixture['ids']['breakfast'].'"'));
  $ok('restore_open_for_browser',$av->sync($id,$fixture['open'])['status']===200);
  file_put_contents($tmp.'/schedule-proof/native.json',json_encode(['scope'=>'NATIVE_ACTUAL_LOCAL_R13_PROJECTION_PUBLIC_SERVICES_NOT_SIGNED_ROUTER','checks'=>$checks,'production_authorized'=>false],JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR));echo 'PASS ',count($checks),' native schedule transport service controls',"\n";exit;
 }
 if($action==='close'){assertOk($av->sync($id,$fixture['closed'])['status']===200,'close fixture via product service');exit;}
 throw new RuntimeException('invalid fixture action');
}
$path=parse_url((string)$_SERVER['REQUEST_URI'],PHP_URL_PATH);
if($path==='/changes'&&$_SERVER['REQUEST_METHOD']==='POST'){$result=$service->changes($id,json_decode(file_get_contents('php://input'),true,64,JSON_THROW_ON_ERROR));http_response_code($result['status']);header('Content-Type: application/json');echo json_encode($result['body'],JSON_THROW_ON_ERROR);return;}
if($path==='/menu'&&$_SERVER['REQUEST_METHOD']==='GET'){$result=$renderer->render($id,$_GET,['changes'=>'/changes']);http_response_code($result['status']);foreach($result['headers'] as $k=>$v)header($k.': '.$v);echo $result['body'];return;}
http_response_code(404);
