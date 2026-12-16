<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'||getenv('RUNNER_ENVIRONMENT')!=='github-hosted'||getenv('GITHUB_ACTIONS')!=='true')exit(2);
$r=realpath($argv[1]??'');
if($r===false||basename($r)!=='Sokna-Infra-QA-'.getenv('GITHUB_RUN_ID')||stripos($r,realpath(getenv('RUNNER_TEMP'))) !== 0)exit(3);
$cfg=require $r.'/config.php';
if(($cfg['db']['host']??null)!=='127.0.0.1'||($cfg['db']['name']??null)!=='sokna_ci_integrated_windows')exit(4);
require $r.'/Web/bootstrap.php';
$core=sokna_local_bootstrap($cfg);$pdo=$core->database();
$actor=$pdo->query("SELECT id,role,username FROM users WHERE username='ci-admin' AND active=1")->fetch(PDO::FETCH_ASSOC);
if(!is_array($actor)||$actor['role']!=='admin'||(int)$pdo->query('SELECT COUNT(*) FROM schema_migrations')->fetchColumn()!==94)exit(5);
$mode=$argv[2]??'';
if($mode==='public'){
 if($core->publicEdgeSyncClient()->configured())exit(6);
 $code=trim(stream_get_contents(STDIN));
 $o=$core->publicReenrollment()->initialPair('http://127.0.0.1:18081',$code,'C51 disposable paired native upgrade',(int)$actor['id']);
 if(!($o['ok']??false))exit(7);
 $v=$core->publicEdgePublisher()->syncAll(10);
 foreach(['installation','auth','heartbeat'] as $k)if(!($v['channels'][$k]['ok']??false))exit(8);
 echo json_encode(['paired'=>true,'id'=>$core->publicEdgeSyncClient()->installationId()],JSON_THROW_ON_ERROR);
}elseif($mode==='windows'){
 $t=$core->windowsServicesPairing()->create($actor,'C51 disposable Windows');
 echo json_encode(['code'=>$t['pairing_code'],'agent_id'=>$t['print_agent_id']],JSON_THROW_ON_ERROR);
}elseif($mode==='status'){
 $s=$core->windowsServicesPairing()->status();
 echo json_encode(['paired'=>$s['association_active'],'agent'=>$s['confirmed_agent_id'],'public'=>$core->publicEdgeSyncClient()->configured(),'id'=>$core->publicEdgeSyncClient()->installationId()],JSON_THROW_ON_ERROR);
}else exit(9);
