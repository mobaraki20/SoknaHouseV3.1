<?php
declare(strict_types=1);
// Adapted C57 disaster fixture (95dfb19097e304d4513ac4aac378cbf8df0081e0).
// Exact R15C Web, independent encrypted recovery and Local service pairing; no package admission or Windows service install.
if(getenv('GITHUB_ACTIONS')!=='true'||getenv('RUNNER_OS')!=='Linux'||getenv('SOKNA_QA_DISPOSABLE')!=='YES'||PHP_SAPI!=='cli')exit(2);
$phase=$argv[1];$root=realpath($argv[2]);$db=$argv[3];$backup=$argv[4];$pass='C57-disposable-strong-passphrase';
$temp=realpath((string)getenv('RUNNER_TEMP'));
if(!in_array($phase,['source','target'],true)||!$root||!$temp||!str_starts_with($root,$temp.DIRECTORY_SEPARATOR)||$db!=='sokna_r15c_disaster_'.$phase||dirname($backup)!==dirname($root))exit(2);
set_exception_handler(static function(Throwable $e):void{
    $class=(new ReflectionClass($e))->getShortName();
    $code=property_exists($e,'errorCode')?(string)$e->errorCode:'';
    if($code===''&&$e instanceof RuntimeException&&preg_match('/^[A-Z0-9_]+$/D',$e->getMessage()))$code=$e->getMessage();
    fwrite(STDERR,'SAFE_FAILURE '.preg_replace('/[^A-Za-z0-9_]/','_',$class).' '.preg_replace('/[^A-Za-z0-9_]/','_',$code).PHP_EOL);exit(1);
});
function ok(bool $v,string $why):void{if(!$v)throw new RuntimeException($why);echo "PASS $why\n";}
require $root.'/Web/bootstrap.php';
$setup=new \Sokna\Local\Setup\BrowserSetupService($root,$root.'/Web');
$setup->installNew(['data_dir'=>$root.'/Data','db'=>['host'=>'127.0.0.1','port'=>'3306','name'=>$db,'user'=>'root','pass'=>'fixture-db-only'],'admin_user'=>'c57-owner','admin_password'=>'C57-disposable-owner-password','cafe_name'=>'C57 Cafe','table_count'=>2]);
$cfg=require $root.'/config.php';
$core=sokna_local_bootstrap($cfg);$pdo=$core->database();$service=$core->businessBackup();
ok((int)$pdo->query("SELECT COUNT(*) FROM schema_migrations")->fetchColumn()===101,'EXACT_R15C_LEDGER_101');
ok((bool)$pdo->query("SELECT COUNT(*) FROM schema_migrations WHERE version='0098_disaster_print_archive'")->fetchColumn(),'MIGRATION_98');
$actor=$pdo->query("SELECT id,role FROM users WHERE role='admin' ORDER BY id LIMIT 1")->fetch(PDO::FETCH_ASSOC);
$pair=$core->windowsServicesPairing();
if($phase==='source'){
    $ticket=$pair->create($actor,'Historical printer');
    $code=$ticket['pairing_code'];
    try{$pair->exchange($code,'192.0.2.1');throw new RuntimeException('NON_LOOPBACK_PAIRING_ACCEPTED');}catch(\Sokna\Local\Domain\System\WindowsServicesPairingException $e){ok($e->errorCode==='pairing_loopback_required','NON_LOOPBACK_PAIRING_REFUSED');}
    $bundle=$pair->exchange($code,'127.0.0.1')['bundle'];$token=$bundle['print_agent_token'];
    $confirmed=$pair->confirm($code,'127.0.0.1');$agent=(int)$confirmed['print_agent_id'];
    ok($confirmed['confirmed']&&$pair->status()['association_active']&&$pair->status()['confirmed_agent_id']===$agent,'LOCAL_REAL_PAIRING_CONFIRMED');
    ok($pair->confirm($code,'127.0.0.1')['idempotent']===true,'LOCAL_PAIRING_CONFIRM_IDEMPOTENT');
    $customer=$core->subscribers()->create(['name'=>'R15C recovery synthetic','mobile'=>'09000000151','active'=>true],$actor);
    $issued=$core->financialPeriods()->issueDocumentNumber(gmdate('Y-m-d H:i:s'),(int)$actor['id']);
    $pdo->beginTransaction();try{
      $entry=$core->subscribers()->insertLedgerTx((int)$customer['id'],'invoice',235000,(int)$actor['id'],(int)$issued['period']['id'],null,null,'Synthetic recovery witness',null,null,'r15c-disaster-balance');
      $pdo->commit();
    }catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();throw $e;}
    ok($entry['balance_after']===235000,'SYNTHETIC_CUSTOMER_LEDGER_CREATED');
    $pdo->prepare("UPDATE print_destinations SET agent_id=?,windows_queue_name='C57 kitchen',active=1 WHERE destination_key='prep_shared'")->execute([$agent]);
    $st=$pdo->prepare("INSERT INTO print_jobs(public_token,idempotency_key,job_type,destination_key,status,payload_json,content_sha256,entity_type) VALUES(?,?,'test','prep_shared',?,'{}',?,'test')");
    foreach(['pending','submitted','reserved'] as $n=>$status)$st->execute([str_pad((string)($n+1),32,'0',STR_PAD_LEFT),'c57-original-'.$n,$status,hash('sha256','{}')]);
    $old=$core->printing()->authenticate($token);
    $claim=$core->printing()->claim($old,['request_id'=>'c57-old-request','agent_version'=>'6.2.13','protocol_version'=>4,'limit'=>1,'ready_destination_keys'=>['prep_shared']]);
    ok(count($claim['jobs'])===1,'NORMAL_SOURCE_CLAIM_WORKS');
    $oldAttempt=(int)$claim['jobs'][0]['attempt']['id'];
    $pdo->prepare("UPDATE print_attempts SET lease_expires_at=DATE_SUB(NOW(),INTERVAL 5 MINUTE) WHERE id=?")->execute([$oldAttempt]);
    file_put_contents(dirname($backup).'/old-attempt.json',json_encode(['agent'=>$agent,'attempt'=>$oldAttempt,'lease'=>$claim['jobs'][0]['attempt']['lease_token'],'old_token'=>$token]));

    ok((int)$pdo->query('SELECT COUNT(*) FROM print_jobs WHERE recovery_archived_at IS NOT NULL')->fetchColumn()===0,'NORMAL_SOURCE_NOT_ARCHIVED');
    $meta=$core->recoveryWorkspace()->create($pass,1,true);
    $created=$core->recoveryWorkspace()->path($meta['id']);
    ok(copy($created,$backup)&&hash_file('sha256',$backup)===$meta['sha256'],'EXISTING_ADMIN_WORKSPACE_EXPORT');
    $history=$core->recoveryWorkspace()->snapshot()['last_disaster_content_verification'];
    ok($meta['content_verified_at']!==null&&$history['id']===$meta['id']&&$history['current_content_verified']===false&&$history['operational_ready']===false,'HISTORICAL_VERIFICATION_WITHOUT_FALSE_READINESS');
    $i=$service->inspectEncrypted($backup,$pass);
    ok($meta['schema_version']===3&&$i['stream_verified']===true&&$i['target_ready']===false,'AUTHENTICATED_BACKUP_ON_LIVE_SOURCE');
    ok((int)$pdo->query('SELECT COUNT(*) FROM print_jobs WHERE recovery_archived_at IS NOT NULL')->fetchColumn()===0,'BACKUP_DOES_NOT_ARCHIVE_SOURCE');
    ok($pair->status()['association_active']&&$pair->status()['confirmed_agent_id']===$agent,'BACKUP_PRESERVES_SOURCE_PAIRING');
    ok((int)$pdo->query("SELECT balance_after FROM subscriber_ledger WHERE idempotency_key='r15c-disaster-balance'")->fetchColumn()===235000,'BACKUP_PRESERVES_SOURCE_FINANCE');
}else{
    $i=$service->inspectEncrypted($backup,$pass);
    ok($i['target_ready']===true&&$i['stream_verified']===true,'FRESH_SEED_AND_STREAM_VERIFIED');
    try{$service->restoreEncryptedToEmptyTarget($backup,$pass,0);throw new RuntimeException('DEFAULT_ACCEPTED_DISASTER');}catch(\Sokna\Local\Domain\Recovery\RecoveryException $e){ok($e->errorCode==='disaster_mode_required','DEFAULT_MODE_REFUSES_DISASTER');}
    try{$service->restoreEncryptedToEmptyTarget($backup,'wrong-C57-disposable-passphrase',0,true);throw new RuntimeException('WRONG_PASSPHRASE_ACCEPTED');}catch(\Sokna\Local\Domain\Recovery\RecoveryException $e){ok(true,'WRONG_PASSPHRASE_REJECTED');}
    ok($service->inspectEncrypted($backup,$pass)['target_ready']===true,'FAILED_RESTORE_PRESERVED_FRESH_SEED');
    $out=$service->restoreEncryptedToEmptyTarget($backup,$pass,0,true);
    ok(($out['restored']??false)===true&&$out['disaster_print_archive']===true&&$out['operational_ready']===false,'DISASTER_TRANSACTION_RESTORED');
    ok((int)$pdo->query("SELECT COUNT(*) FROM print_jobs WHERE recovery_archived_at IS NOT NULL")->fetchColumn()===3,'ALL_OLD_JOBS_ARCHIVED');
    ok($pdo->query("SELECT status FROM print_jobs WHERE idempotency_key='c57-original-2'")->fetchColumn()==='reserved','NO_FALSE_TERMINAL_STATUS');
    ok((int)$pdo->query("SELECT COUNT(*) FROM print_claim_requests WHERE recovery_archived_at IS NOT NULL AND response_snapshot_json IS NULL")->fetchColumn()===1,'OLD_CLAIM_ARCHIVED_NO_CACHED_LEASE');
    // The later approved HN5 recovery contract retains the same active agent
    // and destination identity but fences its credential and runtime presence.
    $agentRow=$pdo->query("SELECT id,active,retired_at,token_hint,last_error,last_heartbeat_at,bridge_pairing_id FROM print_agents WHERE name='Historical printer'")->fetchAll(PDO::FETCH_ASSOC);
    ok(count($agentRow)===1&&(int)$agentRow[0]['active']===1&&$agentRow[0]['retired_at']===null&&$agentRow[0]['token_hint']==='recovery'&&$agentRow[0]['last_error']==='disaster_reenrollment_required'&&$agentRow[0]['last_heartbeat_at']===null&&$agentRow[0]['bridge_pairing_id']===null,'IDENTITY_RETAINED_CREDENTIAL_FENCED');
    ok($pdo->query("SELECT windows_queue_name FROM print_destinations WHERE destination_key='prep_shared'")->fetchColumn()==='C57 kitchen','PRINTER_MAPPING_RETAINED');
    ok($pdo->query("SELECT setting_value FROM settings WHERE setting_key='installation.id'")->fetchColumn()===$cfg['installation']['id'],'TARGET_IDENTITY_RETAINED');
    ok($out['public_authority_fence_error']==='explicit_public_reenrollment_required','NO_PUBLIC_REMOTE_MUTATION');
    $printing=$core->printing();
    $old=json_decode(file_get_contents(dirname($backup).'/old-attempt.json'),true,512,JSON_THROW_ON_ERROR);
    try{$printing->authenticate($old['old_token']);throw new RuntimeException('OLD_BEARER_ACCEPTED');}catch(\Sokna\Local\Domain\Printing\PrintException $e){ok($e->errorCode==='unauthorized','OLD_BEARER_REJECTED');}
    ok((int)$pdo->query("SELECT balance_after FROM subscriber_ledger WHERE idempotency_key='r15c-disaster-balance'")->fetchColumn()===235000,'RECOVERY_PRESERVES_CUSTOMER_LEDGER');
    ok((int)$pdo->query("SELECT COUNT(*) FROM subscribers WHERE mobile_normalized='09000000151' AND active=1 AND archived_at IS NULL")->fetchColumn()===1,'RECOVERY_PRESERVES_CUSTOMER_STATE');
    ok(!$pair->status()['association_active'],'OLD_MACHINE_PAIRING_NOT_RESTORED');
    $oldAgent=['id'=>$old['agent']];
    try{$printing->claim($oldAgent,['request_id'=>'c57-old-request','agent_version'=>'6.2.13','protocol_version'=>4,'limit'=>1,'ready_destination_keys'=>['prep_shared']]);throw new RuntimeException('OLD_CLAIM_REPLAYED');}catch(\Sokna\Local\Domain\Printing\PrintException $e){ok($e->errorCode==='disaster_print_archived','OLD_CLAIM_REFUSED_EVEN_AT_SERVICE_BOUNDARY');}
    try{$printing->attemptStatus($oldAgent,['attempt_id'=>$old['attempt'],'lease_token'=>$old['lease']]);throw new RuntimeException('OLD_ATTEMPT_ACTIVE');}catch(\Sokna\Local\Domain\Printing\PrintException $e){ok($e->errorCode==='disaster_print_archived','OLD_ATTEMPT_REFUSED');}
    $admin=$pdo->query("SELECT id,role FROM users WHERE role='admin' ORDER BY id LIMIT 1")->fetch(PDO::FETCH_ASSOC);
    ok((int)$agentRow[0]['id']===(int)$old['agent'],'SAME_AGENT_ID_RETAINED');
    try{$pair->create($admin,'Unexpected replacement');throw new RuntimeException('DUPLICATE_AGENT_ALLOWED');}catch(\Sokna\Local\Domain\System\WindowsServicesPairingException $e){ok($e->errorCode==='pairing_existing_agent_requires_reconnect','DUPLICATE_AGENT_REFUSED');}
    $ticket=$pair->createRotation($admin,(int)$old['agent'],'Historical printer');$bundle=$pair->exchange($ticket['pairing_code'],'127.0.0.1')['bundle'];
    ok($bundle['print_agent_token']!==$old['old_token'],'NEW_CREDENTIAL_DISTINCT');
    try{$printing->authenticate($bundle['print_agent_token']);throw new RuntimeException('UNCONFIRMED_TOKEN_ACCEPTED');}catch(\Sokna\Local\Domain\Printing\PrintException $e){ok($e->errorCode==='unauthorized','ROTATION_NOT_ACTIVE_BEFORE_CONFIRM');}
    $new=$pair->confirm($ticket['pairing_code'],'127.0.0.1');$agent=$printing->authenticate($bundle['print_agent_token']);
    ok($new['confirmed']&&(int)$new['print_agent_id']===(int)$old['agent']&&$pair->status()['association_active']&&$pair->status()['confirmed_agent_id']===(int)$new['print_agent_id'],'LOCAL_NEW_PAIRING_AFTER_DISASTER');
    ok((int)$pdo->query('SELECT COUNT(*) FROM print_agents')->fetchColumn()===1,'NO_DUPLICATE_AGENT_AFTER_REENROLLMENT');
    try{$printing->authenticate($old['old_token']);throw new RuntimeException('OLD_TOKEN_REACTIVATED');}catch(\Sokna\Local\Domain\Printing\PrintException $e){ok($e->errorCode==='unauthorized','OLD_CREDENTIAL_REMAINS_REVOKED');}
    $new['agent_id']=$new['print_agent_id'];
    $printing->heartbeat($agent,['agent_version'=>'6.2.13','sqlite_health'=>'ok','printers'=>[['name'=>'C57 kitchen','automation_capable'=>true]]]);
    $printing->configureDestination('prep_shared',['agent_id'=>$new['agent_id'],'windows_queue_name'=>'C57 kitchen','active'=>true],$admin);
    $pdo->beginTransaction();$newJob=$printing->enqueueTx('preparation_test','prep_shared',['schema'=>'sokna-print-document-v2','document_kind'=>'preparation','sections'=>[]],'print_test','c57-new',$admin['id'],'c57-new-print',false);$pdo->commit();
    $claim=$printing->claim($agent,['request_id'=>'c57-new-request','agent_version'=>'6.2.13','protocol_version'=>4,'limit'=>5,'ready_destination_keys'=>['prep_shared']]);
    ok(count($claim['jobs'])===1&&$claim['jobs'][0]['job']['id']===(int)$newJob['job_id'],'NEW_AGENT_CLAIMS_ONLY_NEW_JOB');
    ok($pdo->query("SELECT state FROM print_attempts WHERE id=".(int)$old['attempt'])->fetchColumn()==='reserved','EXPIRED_ARCHIVED_ATTEMPT_NOT_REQUEUED');
    ok((int)$pdo->query("SELECT COUNT(*) FROM print_jobs WHERE recovery_archived_at IS NOT NULL")->fetchColumn()===3,'ARCHIVE_UNCHANGED_AFTER_NEW_CLAIM');
    $snap=$core->printManagement()->snapshot();
    ok(count($snap['active_jobs'])===1&&count($snap['history_jobs'])===3,'ACTIVE_HISTORY_SEPARATED');
    unlink(dirname($backup).'/old-attempt.json');

}
