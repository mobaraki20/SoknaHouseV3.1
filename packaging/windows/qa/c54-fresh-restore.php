<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'||getenv('RUNNER_ENVIRONMENT')!=='github-hosted'||getenv('GITHUB_ACTIONS')!=='true')exit(2);
$fixtureRun=getenv('C54_SOURCE_RUN_ID')?:getenv('GITHUB_RUN_ID');
if($fixtureRun!==getenv('GITHUB_RUN_ID')&&($fixtureRun!=='49930364824'||getenv('C54_MODE')!=='target'))exit(3);
$r=realpath($argv[1]??'');
if($r===false||basename($r)!=='Sokna-Infra-QA-'.$fixtureRun||stripos($r,realpath(getenv('RUNNER_TEMP'))) !== 0)exit(3);
$cfg=require $r.'/config.php';
if(($cfg['db']['host']??null)!=='127.0.0.1'||($cfg['db']['name']??null)!=='sokna_ci_integrated_windows')exit(4);
require $r.'/Web/bootstrap.php';
$core=sokna_local_bootstrap($cfg);$pdo=$core->database();
$actor=$pdo->query("SELECT id,role,username FROM users WHERE username='ci-admin' AND active=1")->fetch(PDO::FETCH_ASSOC);
if(!is_array($actor)||$actor['role']!=='admin'||(int)$pdo->query('SELECT COUNT(*) FROM schema_migrations')->fetchColumn()!==97)exit(5);
$mode=$argv[2]??'';
$stage='dispatch';
try {
if($mode==='public'){
 $stage='initial_pair';
 if($core->publicEdgeSyncClient()->configured())exit(6);
 $code=trim(stream_get_contents(STDIN));
 $o=$core->publicReenrollment()->initialPair('http://127.0.0.1:18081',$code,'C53 disposable paired native upgrade',(int)$actor['id']);
 if(!($o['ok']??false))exit(7);
 $stage='reload_config';
 if(($o['reload_required']??false)!==true)exit(10);
 $core=sokna_local_bootstrap(require $r.'/config.php');
 if(!$core->publicEdgeSyncClient()->configured())exit(11);
 $stage='signed_sync';
 $v=$core->publicEdgePublisher()->syncAll(10);
 foreach(['installation','auth','heartbeat'] as $k)if(!($v['channels'][$k]['ok']??false)){
  $safe=$v['channels'][$k]['code']??'channel_failed';
  if(!is_string($safe)||!preg_match('/^[a-zA-Z0-9_]{1,80}$/D',$safe))$safe='unstructured';
  fwrite(STDERR,json_encode(['stage'=>'signed_sync_'.$k,'type'=>'ChannelRefusal','code'=>$safe,'line'=>__LINE__]).PHP_EOL);exit(8);
 }
 echo json_encode(['paired'=>true,'id'=>$core->publicEdgeSyncClient()->installationId()],JSON_THROW_ON_ERROR);
}elseif($mode==='windows'){
 $t=$core->windowsServicesPairing()->create($actor,'C53 disposable Windows');
 echo json_encode(['code'=>$t['pairing_code'],'agent_id'=>$t['print_agent_id']],JSON_THROW_ON_ERROR);
}elseif($mode==='rotate'){
 $stage='same_agent_rotation';
 $id=(int)trim(stream_get_contents(STDIN));
 $t=$core->windowsServicesPairing()->createRotation($actor,$id,'C54 disposable restored Windows');
 echo json_encode(['code'=>$t['pairing_code'],'agent_id'=>$t['print_agent_id']],JSON_THROW_ON_ERROR);
}elseif($mode==='seed-queue'){
 $stage='seed_real_print_attempts';
 $print=$core->printing();
 $agent=$print->authenticate(trim(stream_get_contents(STDIN)));
 $q='C54-DISPOSABLE-NO-SPOOL';
 $print->heartbeat($agent,['agent_version'=>'6.2.13','sqlite_health'=>'ok','printers'=>[['name'=>$q,'automation_capable'=>true,'driver'=>'C54 synthetic queue witness','port'=>'DISPOSABLE_NO_SPOOL']]]);
 $print->configureDestination('prep_shared',['agent_id'=>(int)$agent['id'],'windows_queue_name'=>$q,'active'=>true],$actor);
 $print->enqueueTest('prep_shared','c54-disposable-test-01',$actor);
 $print->enqueueTest('prep_shared','c54-disposable-test-02',$actor);
 $claim=$print->claim($agent,['request_id'=>'c54-disposable-claim-01','agent_version'=>'6.2.13','protocol_version'=>4,'limit'=>2,'ready_destination_keys'=>['prep_shared']]);
 if(count($claim['jobs'])!==2)throw new RuntimeException('c54_claim_count');
 $items=$claim['jobs'];
 foreach($items as $i=>&$item){
  $receipt='c54-retained-receipt-'.$i;
  $item['receipt']=$receipt;$item['local_state']=$i===0?'Unknown':'Reserved';
  if($i===0){
   $a=$item['attempt'];
   $base=['attempt_id'=>$a['id'],'lease_token'=>$a['lease_token'],'local_receipt_id'=>$receipt,'content_sha256'=>$item['job']['content_sha256'],'protocol_version'=>4,'agent_version'=>'6.2.13'];
   $print->accept($agent,$base+['request_id'=>'c54-disposable-accept-01']);
   $print->start($agent,$base+['request_id'=>'c54-disposable-start-01']);
   $print->report($agent,$base+['request_id'=>'c54-disposable-report-01','status'=>'unknown','retryable'=>false,'error_code'=>'c54_synthetic_uncertain','error_message'=>'Disposable recovery witness; no physical submission']);
  }
 }unset($item);
 echo json_encode($items,JSON_THROW_ON_ERROR);
}elseif($mode==='resolve-fixture-queue'){
 // Only the two synthetic source attempts created by seed-queue, with
 // deliberate no-spool destination and explicit test-owner cancellation.
 $stage='fixture_terminal_decisions';
 if(getenv('C54_MODE')!=='target'||$fixtureRun!=='49930364824')exit(21);
 $print=$core->printing();
 $agent=$print->authenticate(trim(stream_get_contents(STDIN)));
 $rows=$pdo->query("SELECT a.id,a.agent_id,a.job_id,a.state,a.local_receipt_id,a.accepted_at,a.started_at,a.spooler_job_id,j.status job_status,j.destination_key FROM print_attempts a JOIN print_jobs j ON j.id=a.job_id ORDER BY a.id")->fetchAll(PDO::FETCH_ASSOC);
 if(count($rows)!==2||$rows[0]['destination_key']!=='prep_shared'||$rows[1]['destination_key']!=='prep_shared'||(int)$rows[0]['agent_id']!==(int)$agent['id']||(int)$rows[1]['agent_id']!==(int)$agent['id'])throw new RuntimeException('fixture_scope');
 if($rows[0]['state']!=='unknown'||$rows[0]['job_status']!=='unknown'||$rows[0]['local_receipt_id']!=='c54-retained-receipt-0'||$rows[0]['spooler_job_id']!==null)throw new RuntimeException('fixture_unknown_identity');
 if($rows[1]['state']!=='reserved'||$rows[1]['job_status']!=='reserved'||$rows[1]['local_receipt_id']!==null||$rows[1]['accepted_at']!==null||$rows[1]['started_at']!==null||$rows[1]['spooler_job_id']!==null)throw new RuntimeException('fixture_reserved_identity');
 $stage='release_expired_reservation_no_claim';
 $claim=$print->claim($agent,['request_id'=>'c55-disposable-empty-claim','agent_version'=>'6.2.13','protocol_version'=>4,'limit'=>1,'ready_destination_keys'=>[]]);
 if(!($claim['success']??false)||count($claim['jobs'])!==0)throw new RuntimeException('empty_claim_not_empty');
 $a=$pdo->query("SELECT a.state,j.status FROM print_attempts a JOIN print_jobs j ON j.id=a.job_id WHERE a.id=".(int)$rows[1]['id'])->fetch(PDO::FETCH_NUM);
 if($a!==['expired','pending'])throw new RuntimeException('reserved_expiry_not_proven');
 $stage='official_cancel_pending_never_accepted';
 $print->controlJob((int)$rows[1]['job_id'],'cancel','Disposable C55 fixture: verified expired before Accept; no physical print', $actor);
 $stage='official_unknown_cancel';
 $print->resolveAmbiguous((int)$rows[0]['job_id'],'cancelled','Disposable C55 fixture: no physical printer or submission; explicit test cancellation', $actor);
 echo json_encode(['status'=>'PASS_OFFICIAL_SYNTHETIC_QUEUE_CANCELLATION','empty_claim'=>true,'expired_before_accept'=>true,'unknown_admin_resolution'=>true,'no_retry'=>true],JSON_THROW_ON_ERROR);
}elseif($mode==='status'){
 $s=$core->windowsServicesPairing()->status();
 echo json_encode(['paired'=>$s['association_active'],'agent'=>$s['confirmed_agent_id'],'public'=>$core->publicEdgeSyncClient()->configured(),'id'=>$core->publicEdgeSyncClient()->installationId()],JSON_THROW_ON_ERROR);
}else exit(9);
} catch (Throwable $e) {
 $kind=(new ReflectionClass($e))->getShortName();
 $code=$e instanceof \Sokna\Local\Domain\PublicEdge\PublicEdgeSyncException ? $e->errorCode : 'unexpected';
 if(!is_string($code)||!preg_match('/^[a-zA-Z0-9_]{1,80}$/D',$code))$code='unstructured';
 fwrite(STDERR,json_encode(['stage'=>$stage,'type'=>$kind,'code'=>$code,'line'=>$e->getLine()]).PHP_EOL);
 exit(20);
}

