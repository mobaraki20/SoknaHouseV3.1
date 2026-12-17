<?php
declare(strict_types=1);
/*
 * Offline recovery of the original, already-issued Print Agent lease on a
 * different Windows machine. No issuance, reset, retry, report, or service
 * start. Uses the restored Local authoritative claim snapshot and same
 * installation/agent; raw tokens stay only in local process memory.
 * This candidate must be qualified before operator delivery.
 */
ini_set('display_errors','0');
ini_set('log_errors','0');
error_reporting(E_ALL);
function need(bool $ok,string $code):void{if(!$ok)throw new RuntimeException($code);}
function obj(string $p):array{
 $raw=file_get_contents($p);need(is_string($raw),'JSON_READ');
 // The accepted Windows PowerShell lifecycle emits UTF-8 BOM state.
 if(str_starts_with($raw,"\xEF\xBB\xBF"))$raw=substr($raw,3);
 $v=json_decode($raw,true,512,JSON_THROW_ON_ERROR);
 need(is_array($v),'JSON_OBJECT');return $v;
}
function hex64(string $s):bool{return preg_match('/^[a-f0-9]{64}$/D',$s)===1;}
function same(mixed $a,mixed $b):bool{return (string)$a===(string)$b;}
function native(string $script,array $input):array{
 $exe=getenv('SystemRoot').'\\System32\\WindowsPowerShell\\v1.0\\powershell.exe';
 $pipes=[];
 $proc=proc_open([$exe,'-NoLogo','-NoProfile','-NonInteractive','-Command',$script],[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes,null,null,['bypass_shell'=>true]);
 need(is_resource($proc),'NATIVE_PROCESS');
 try{
  fwrite($pipes[0],json_encode($input,JSON_THROW_ON_ERROR));fclose($pipes[0]);unset($pipes[0]);
  $stdout=stream_get_contents($pipes[1]);fclose($pipes[1]);unset($pipes[1]);
  // Discard raw errors: native messages may include sensitive process input.
  stream_get_contents($pipes[2]);fclose($pipes[2]);unset($pipes[2]);
  $exit=proc_close($proc);$proc=null;
  need($exit===0,'NATIVE_DPAPI_OR_SCOPE_REFUSED');
  $v=json_decode($stdout,true,512,JSON_THROW_ON_ERROR);need(is_array($v),'NATIVE_RESULT');return $v;
 }finally{foreach($pipes as $pipe)if(is_resource($pipe))fclose($pipe);if(is_resource($proc))proc_terminate($proc);}
}
$guard=<<<'PS'
$ErrorActionPreference='Stop'
$null=Import-Module -Name (Join-Path $PSHOME 'Modules\Microsoft.PowerShell.Utility\Microsoft.PowerShell.Utility.psd1') -ErrorAction Stop
$null=Add-Type -AssemblyName System.ServiceProcess
$principal=[Security.Principal.WindowsPrincipal]::new([Security.Principal.WindowsIdentity]::GetCurrent())
if(!$principal.IsInRole([Security.Principal.WindowsBuiltInRole]::Administrator)){throw 'ADMIN_REQUIRED'}
$inputObject=[Console]::In.ReadToEnd()|ConvertFrom-Json
$trusted=@('S-1-5-18','S-1-5-32-544',[Security.Principal.WindowsIdentity]::GetCurrent().User.Value)
foreach($name in @('SoknaRuntime','SoknaPrintWorker','SoknaMaintenanceSupervisor')){
 $svc=[ServiceProcess.ServiceController]::new($name)
 try{if($svc.Status-ne'Stopped'){throw 'SERVICE_NOT_QUIESCENT'}}finally{$svc.Dispose()}
}
foreach($name in @('SoknaRuntimeService','Sokna.PrintAgent.Service','Sokna.PrintAgent.Worker','SoknaMaintenanceSupervisor','SoknaMaintenanceUpdateEngine')){
 if([Diagnostics.Process]::GetProcessesByName($name).Length){throw 'COMPONENT_PROCESS_RUNNING'}
}
$base=[IO.Path]::GetFullPath([string]$inputObject.queue_root)
if(!$base.Equals((Join-Path ([Environment]::GetFolderPath('CommonApplicationData')) 'SOKNA\print-worker'),[StringComparison]::OrdinalIgnoreCase)){throw 'QUEUE_ROOT_SCOPE'}
$paths=@($base,(Join-Path $base 'queue.db'),(Join-Path $base 'config.json'),(Join-Path $base 'secret.dat'))
foreach($n in @('queue.db-wal','queue.db-shm')){if([IO.File]::Exists((Join-Path $base $n))){$paths+=@(Join-Path $base $n)}}
$write=[Security.AccessControl.FileSystemRights]'WriteData,AppendData,WriteExtendedAttributes,WriteAttributes,DeleteSubdirectoriesAndFiles,Delete,ChangePermissions,TakeOwnership'
foreach($p in $paths){
 for($q=$p;$q;){if(([IO.File]::GetAttributes($q)-band[IO.FileAttributes]::ReparsePoint)-ne0){throw 'REPARSE_REFUSED'};$parent=[IO.Path]::GetDirectoryName($q);if(!$parent-or$parent-eq$q){break};$q=$parent}
 $acl=if([IO.Directory]::Exists($p)){[IO.Directory]::GetAccessControl($p)}else{[IO.File]::GetAccessControl($p)}
 if($acl.GetOwner([Security.Principal.SecurityIdentifier]).Value-notin$trusted-or!$acl.AreAccessRulesCanonical){throw 'OWNER_REFUSED'}
 foreach($r in $acl.GetAccessRules($true,$true,[Security.Principal.SecurityIdentifier])){
  if($r.AccessControlType-eq'Allow'-and$r.IdentityReference.Value-notin$trusted-and($r.PropagationFlags-band[Security.AccessControl.PropagationFlags]::InheritOnly)-eq0-and($r.FileSystemRights-band$write)-ne0){throw 'UNTRUSTED_WRITER'}
 }
}
[Console]::Write('{"ok":true}')
PS;
$dpapi=<<<'PS'
$ErrorActionPreference='Stop'
$null=Import-Module -Name (Join-Path $PSHOME 'Modules\Microsoft.PowerShell.Utility\Microsoft.PowerShell.Utility.psd1') -ErrorAction Stop
$null=Add-Type -AssemblyName System.Security
$inputObject=[Console]::In.ReadToEnd()|ConvertFrom-Json
$entropy=[Text.Encoding]::UTF8.GetBytes('Sokna.PrintAgent.v6.DPAPI')
$out=@()
foreach($r in @($inputObject.rows)){
 $token=[string]$r.lease
 if($token-notmatch'^[a-f0-9]{64}$'){throw 'LEASE_SHAPE'}
 $old=[Convert]::FromBase64String([string]$r.cipher)
 $oldText=$null
 try{$oldText=[Text.Encoding]::UTF8.GetString([Security.Cryptography.ProtectedData]::Unprotect($old,$entropy,[Security.Cryptography.DataProtectionScope]::LocalMachine))}
 catch{if($_.Exception.GetBaseException() -isnot [Security.Cryptography.CryptographicException]){throw}}
 if($null-ne$oldText){
  if($oldText-cne$token){throw 'CURRENT_MACHINE_LEASE_MISMATCH'}
  $out+=@([ordered]@{id=[int]$r.id;cipher=[string]$r.cipher;changed=$false})
 }else{
  $bytes=[Security.Cryptography.ProtectedData]::Protect([Text.Encoding]::UTF8.GetBytes($token),$entropy,[Security.Cryptography.DataProtectionScope]::LocalMachine)
  $check=[Text.Encoding]::UTF8.GetString([Security.Cryptography.ProtectedData]::Unprotect($bytes,$entropy,[Security.Cryptography.DataProtectionScope]::LocalMachine))
  if($check-cne$token){throw 'DPAPI_READBACK_MISMATCH'}
  $out+=@([ordered]@{id=[int]$r.id;cipher=[Convert]::ToBase64String($bytes);changed=$true})
 }
}
[Console]::Write((ConvertTo-Json -InputObject @{rows=$out} -Depth 4 -Compress))
PS;
$phase='input';$tx=false;$sqlite=null;$pdo=null;$serverTx=false;
try{
 need(PHP_SAPI==='cli'&&PHP_OS_FAMILY==='Windows','WINDOWS_CLI_REQUIRED');
 $settle=$argc===8&&$argv[6]==='--settle-cancelled-expired-reservation'&&ctype_digit($argv[7])&&(int)$argv[7]>0;
 need($argc===6||$settle,'USAGE_LOCAL_ROOT_BINDING_HASH_CONFIG_HASH_AGENT_ID_PUBLIC_ID_OPTIONAL_SETTLE_ATTEMPT');
 $target=$settle?(int)$argv[7]:null;
 $root=realpath($argv[1]);need($root!==false&&is_dir($root),'LOCAL_ROOT');
 [$bindHash,$configHash,$agentId,$publicId]=array_slice($argv,2,4);
 need(hex64($bindHash)&&hex64($configHash)&&ctype_digit($agentId)&&(int)$agentId>0&&strlen($publicId)<=128,'EXPECTED_IDENTITY_REQUIRED');
 need(hash_equals($bindHash,hash_file('sha256',$root.'/Web/.sokna-installation.json'))&&hash_equals($configHash,hash_file('sha256',$root.'/config.php')),'LOCAL_BACKUP_IDENTITY_MISMATCH');
 need(trim(file_get_contents($root.'/Web/VERSION.txt'))==='3.0.0-g6.2-workspace.231hn3-scm-ops-c44-pdo-qa-20261215','EXACT_HN3_REQUIRED');
 $cfg=require $root.'/config.php';
 need(($cfg['db']['host']??null)==='127.0.0.1','LOCAL_DB_ONLY');
 $queueRoot=getenv('ProgramData').'/SOKNA/print-worker';
 $phase='protected_quiesced_queue';need((native($guard,['queue_root'=>$queueRoot])['ok']??false)===true,'QUEUE_SCOPE');
 $phase='read_retained_state';
 $state=obj(getenv('ProgramData').'/SOKNA/setup/windows-services-state.json');
 $agentConfig=obj($queueRoot.'/config.json');
 $phase='exact_component_and_origin';
 $install=getenv('ProgramFiles').'/SOKNA Windows Services';
 need(($state['package_version']??'')==='1.1.32'&&strcasecmp(str_replace('\\','/',$state['install_root']),str_replace('\\','/',$install))===0,'EXACT_INSTALL_ROOT');
 need(hash_file('sha256',$install.'/PrintAgent/Service/Sokna.PrintAgent.Service.exe')==='22b35ade1053dc5b3b9e9a8cf10c0897c4f5b6ffb536d6a160f6ba1cc7370995'&&hash_file('sha256',$install.'/PrintAgent/Worker/Sokna.PrintAgent.Worker.exe')==='6363bd24aeee396efeda150954e17f496024451e256bfa850002386dc1e7c419','EXACT_PRINT_6213');
 $base=rtrim((string)($agentConfig['server_base_url']??''),'/');
 need(preg_match('~^https?://(?:127\\.0\\.0\\.1|localhost):[0-9]{4,5}$~Di',$base)===1&&rtrim((string)($state['local_base_url']??''),'/')===$base&&($state['paired']??false)===true,'LOCAL_ORIGIN_SCOPE');
 $scope='url:'.substr(hash('sha256',strtolower($base)),0,24);
 require $root.'/Web/bootstrap.php';
 $core=sokna_local_bootstrap($cfg);$status=$core->windowsServicesPairing()->status();
 need(($status['association_active']??false)===true&&(int)$status['confirmed_agent_id']===(int)$agentId&&(string)$core->publicEdgeSyncClient()->installationId()===$publicId,'SAME_AGENT_PUBLIC_IDENTITY');
 $pdo=$core->database();
 $active=$pdo->prepare('SELECT COUNT(*) FROM print_agents WHERE id=? AND active=1 AND retired_at IS NULL');$active->execute([(int)$agentId]);need((int)$active->fetchColumn()===1,'AGENT_ACTIVE');
 $phase='sqlite_inventory';
 $sqlite=new PDO('sqlite:'.$queueRoot.'/queue.db',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
 $sqlite->exec('PRAGMA busy_timeout=5000');
 need($sqlite->query('PRAGMA quick_check')->fetchColumn()==='ok','QUEUE_INTEGRITY');
 $meta=$sqlite->query('SELECT key,value FROM agent_meta')->fetchAll(PDO::FETCH_KEY_PAIR);
 need(($meta['schema_version']??'')==='4'&&($meta['server_scope_binding_v1']??'')===$scope,'QUEUE_SCHEMA_OR_SCOPE');
 $all=$sqlite->query('SELECT * FROM local_jobs ORDER BY attempt_id')->fetchAll();
 $rows=[];$phase='authoritative_claim_match';
 if($settle){$pdo->beginTransaction();$serverTx=true;}
 $select=$pdo->prepare('SELECT a.id,a.agent_id,a.job_id,a.attempt_no,a.state,a.claim_request_id,a.lease_token_hash,a.local_receipt_id,a.destination_snapshot_json,j.status job_status,j.content_sha256,j.payload_json,c.response_snapshot_json,c.attempt_ids_json FROM print_attempts a JOIN print_jobs j ON a.job_id=j.id JOIN print_claim_requests c ON c.agent_id=a.agent_id AND c.request_id=a.claim_request_id WHERE a.id=? AND a.agent_id=?'.($settle?' FOR UPDATE':''));
 foreach($all as $row){
  if($settle&&(int)$row['attempt_id']!==$target)continue;
  if($row['state']==='Resolved')continue;
  // Do not infer the meaning of any unqualified state in this exact tool.
  need(in_array($row['state'],$settle?['Reserved','RecoveryHold']:['Reserved','Unknown'],true)&&$row['server_scope']===$scope,'UNSUPPORTED_QUEUE_STATE_OR_SCOPE');
  $select->execute([(int)$row['attempt_id'],(int)$agentId]);$a=$select->fetch(PDO::FETCH_ASSOC);
  need(is_array($a)&&$select->fetch()===false,'UNIQUE_AUTHORITATIVE_ATTEMPT');
  need(same($a['job_id'],$row['server_job_id'])&&same($a['attempt_no'],$row['attempt_no'])&&hash_equals((string)$a['content_sha256'],(string)$row['content_sha256'])&&hash_equals((string)$row['content_sha256'],hash('sha256',(string)$row['payload_json']))&&$a['payload_json']===$row['payload_json'],'EXACT_ATTEMPT_PAYLOAD');
  if($settle){
   // A narrow repair for a cancelled, never-accepted reservation only.
   // Preserve the server's expired attempt and admin decision. No server
   // mutation, no new print, no acceptance of an unmatched receipt.
   $q=$pdo->prepare("SELECT a.state,a.outcome,a.error_code,a.finished_at,a.lease_expires_at<NOW() AS lease_expired,a.local_receipt_id,a.accepted_at,a.started_at,a.submitted_at,a.spooler_job_id,a.accept_request_id,a.accept_request_hash,a.start_request_id,a.start_request_hash,a.report_request_id,a.report_request_hash,j.status,j.resolution_state,j.resolved_at,j.resolved_by_user_id,j.resolution_note,j.accepted_at AS job_accepted_at,j.local_receipt_id AS job_receipt,j.submitted_at AS job_submitted_at,j.attempt_count FROM print_attempts a JOIN print_jobs j ON j.id=a.job_id WHERE a.id=? AND a.agent_id=? FOR UPDATE");
   $q->execute([$target,(int)$agentId]);$t=$q->fetch(PDO::FETCH_ASSOC);
   need(is_array($t)&&$t['state']==='expired'&&$t['outcome']==='expired'&&$t['error_code']==='lease_expired_before_accept'&&(int)$t['lease_expired']===1&&!empty($t['finished_at']),'AUTHORITATIVE_EXPIRED_BEFORE_ACCEPT');
   foreach(['local_receipt_id','accepted_at','started_at','submitted_at','spooler_job_id','accept_request_id','accept_request_hash','start_request_id','start_request_hash','report_request_id','report_request_hash','job_accepted_at','job_receipt','job_submitted_at'] as $k)need($t[$k]===null,'NO_SERVER_ACCEPT_START_OR_REPORT');
   need($t['status']==='cancelled'&&$t['resolution_state']==='manual_cancelled'&&!empty($t['resolved_at'])&&(int)$t['resolved_by_user_id']>0&&!empty($t['resolution_note'])&&(int)$t['attempt_count']===(int)$row['attempt_no'],'OFFICIAL_CANCELLED_JOB_REQUIRED');
   $q=$pdo->prepare('SELECT MAX(attempt_no) FROM print_attempts WHERE job_id=?');$q->execute([(int)$row['server_job_id']]);need((int)$q->fetchColumn()===(int)$row['attempt_no'],'NO_NEWER_ATTEMPT');
   $q=$pdo->prepare("SELECT details_json FROM audit_log WHERE entity_type='print_job' AND entity_id=? AND action='printing.job_controlled' AND actor_user_id=? ORDER BY id DESC LIMIT 1");
   $q->execute([(string)$row['server_job_id'],(int)$t['resolved_by_user_id']]);$audit=json_decode((string)$q->fetchColumn(),true,512,JSON_THROW_ON_ERROR);
   need(($audit['action']??null)==='cancel'&&($audit['from_status']??null)==='pending'&&($audit['reason']??null)===$t['resolution_note'],'OFFICIAL_CANCELLATION_AUDIT');
   need($row['spooler_job_id']===null&&$row['worker_launching_at']===null,'NO_LOCAL_WORKER_EVIDENCE');
   foreach(['report_outbox','attempt_outcomes'] as $table){$q=$sqlite->prepare('SELECT COUNT(*) FROM '.$table.' WHERE attempt_id=?');$q->execute([$target]);$count=(int)$q->fetchColumn();$q->closeCursor();$q=null;need($count===0,'NO_LOCAL_OUTCOME_OR_REPORT');}
   foreach(['start_request:','start_request_v2:','renew_request_v2:'] as $key)need(!isset($meta[$key.$target]),'NO_DURABLE_START_OR_RENEW');
   // Accept request metadata (if present) stays as audit evidence; an
   // authenticated server attempt proves it was never accepted.
  }elseif($row['state']==='Reserved'){
   need($a['state']==='reserved'&&$a['job_status']==='reserved'&&empty($a['local_receipt_id'])&&empty($row['spooler_job_id'])&&empty($row['worker_launching_at']),'RESERVED_NOT_PROVEN');
  }else{
   need($a['state']==='unknown'&&$a['job_status']==='unknown'&&$row['local_receipt_id']!==''&&hash_equals((string)$a['local_receipt_id'],(string)$row['local_receipt_id']),'UNKNOWN_RECEIPT_MISMATCH');
  }
  $snap=json_decode($a['response_snapshot_json'],true,512,JSON_THROW_ON_ERROR);
  $ids=json_decode($a['attempt_ids_json'],true,512,JSON_THROW_ON_ERROR);
  need(($snap['success']??false)===true&&($snap['request_id']??null)===$a['claim_request_id']&&in_array((int)$row['attempt_id'],$ids,true),'CLAIM_REQUEST_IDENTITY');
  $found=array_values(array_filter($snap['jobs'],fn($j)=>(int)($j['attempt']['id']??0)===(int)$row['attempt_id']));
  need(count($found)===1,'CLAIM_SNAPSHOT_UNIQUE');$item=$found[0];
  $lease=(string)$item['attempt']['lease_token'];
  need(hex64($lease)&&hash_equals((string)$a['lease_token_hash'],hash('sha256',$lease))&&same($item['attempt']['attempt_no'],$row['attempt_no'])&&same($item['job']['id'],$row['server_job_id'])&&$item['job']['payload_json']===$row['payload_json']&&$item['job']['content_sha256']===$row['content_sha256']&&strtotime($item['attempt']['lease_expires_at'])===strtotime($row['lease_expires_at']),'EXACT_ORIGINAL_LEASE');
  $dest=json_decode($a['destination_snapshot_json'],true,512,JSON_THROW_ON_ERROR);
  foreach(['destination_key'=>'destination_key','windows_queue_name'=>'queue_name','copies'=>'copies','layout_mode'=>'layout_mode'] as $k=>$col)need(same($dest[$k],$row[$col])&&same($item['destination'][$k],$row[$col]),'DESTINATION_IDENTITY');
  foreach(['paper_width_mm','printable_width_mm'] as $k)need(abs((float)$dest[$k]-(float)$row[$k])<0.0001&&abs((float)$item['destination'][$k]-(float)$row[$k])<0.0001,'DESTINATION_DIMENSIONS');
  $rows[]=['id'=>(int)$row['attempt_id'],'lease'=>$lease,'cipher'=>(string)$row['protected_lease_token']];
 }
 need(count($rows)>0&&(!$settle||count($rows)===1),'NO_ADMITTED_NONEMPTY_QUEUE');
 $phase='new_machine_protection';
 $new=native($dpapi,['rows'=>$rows])['rows']??null;
 need(is_array($new)&&count($new)===count($rows),'DPAPI_RESULT_COUNT');
 $updates=[];
 foreach($new as $n){$match=array_values(array_filter($rows,fn($r)=>$r['id']===$n['id']));need(count($match)===1&&!isset($updates[$n['id']])&&is_bool($n['changed'])&&is_string($n['cipher'])&&base64_decode($n['cipher'],true)!==false,'DPAPI_RESULT_IDENTITY');$updates[$n['id']]=['old'=>$match[0]['cipher'],'new'=>$n['cipher'],'changed'=>$n['changed']];}
 if($settle)need(isset($updates[$target])&&$updates[$target]['changed']===false,'SETTLEMENT_REQUIRES_CURRENT_MACHINE_DPAPI');
 unset($rows,$lease,$new,$snap,$item,$a,$found);
 // Recheck stopped services and protected root immediately before backup and mutation.
 need((native($guard,['queue_root'=>$queueRoot])['ok']??false)===true,'QUEUE_SCOPE_RECHECK');
 $phase=$settle?'backup_and_atomic_terminal_settlement':'backup_and_atomic_ciphertext_only';
 $backup=$queueRoot.'/queue-pre-cross-machine-recovery-'.bin2hex(random_bytes(8)).'.db';
 need(!file_exists($backup),'BACKUP_EXISTS');
 $sqlite->exec('VACUUM INTO '.$sqlite->quote($backup));
 $verify=new PDO('sqlite:'.$backup,null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
 need($verify->query('PRAGMA quick_check')->fetchColumn()==='ok'&&$verify->query('SELECT * FROM local_jobs ORDER BY attempt_id')->fetchAll()===$all,'INDEPENDENT_QUEUE_BACKUP');
 $beforeOther=[];foreach(['agent_meta','report_outbox','attempt_outcomes','sqlite_sequence'] as $t){$beforeOther[$t]=$sqlite->query('SELECT * FROM '.$t.' ORDER BY rowid')->fetchAll();need($verify->query('SELECT * FROM '.$t.' ORDER BY rowid')->fetchAll()===$beforeOther[$t],'INDEPENDENT_QUEUE_BACKUP_TABLES');}
 $verify=null;
 $sqlite->exec('BEGIN IMMEDIATE');$tx=true;
 need($sqlite->query('SELECT * FROM local_jobs ORDER BY attempt_id')->fetchAll()===$all,'QUEUE_CHANGED_BEFORE_COMMIT');
 $stmt=$sqlite->prepare('UPDATE local_jobs SET protected_lease_token=? WHERE attempt_id=? AND protected_lease_token=?');
 $changed=0;
 foreach($updates as $id=>$u)if($u['changed']){$stmt->execute([$u['new'],$id,$u['old']]);need($stmt->rowCount()===1,'CIPHER_COMPARE_SWAP');$changed++;}
 $settlementReason='Settled by authoritative server terminal resolution (cancelled; lease expired before Accept).';
 $settledAt=gmdate('Y-m-d\TH:i:s\Z');
 if($settle){
  // Same local terminal state used by Agent's official settlement method;
  // stronger preconditions here address the never-issued server receipt.
  $stmt=$sqlite->prepare("UPDATE local_jobs SET state='Resolved',last_error=?,updated_at=? WHERE attempt_id=? AND state IN ('Reserved','RecoveryHold') AND worker_launching_at IS NULL AND spooler_job_id IS NULL");
  $stmt->execute([$settlementReason,$settledAt,$target]);need($stmt->rowCount()===1,'TERMINAL_COMPARE_SWAP');
 }
 $after=$sqlite->query('SELECT * FROM local_jobs ORDER BY attempt_id')->fetchAll();
 foreach($after as $i=>$row){$id=(int)$row['attempt_id'];$expected=$all[$i];if(isset($updates[$id]))$expected['protected_lease_token']=$updates[$id]['new'];if($settle&&$id===$target){$expected['state']='Resolved';$expected['last_error']=$settlementReason;$expected['updated_at']=$settledAt;}need($row===$expected,'UNRELATED_QUEUE_MUTATION');}
 foreach($beforeOther as $t=>$v)need($sqlite->query('SELECT * FROM '.$t.' ORDER BY rowid')->fetchAll()===$v,'UNRELATED_QUEUE_TABLE_MUTATION');
 need($sqlite->query('PRAGMA quick_check')->fetchColumn()==='ok','QUEUE_AFTER_INTEGRITY');
 $sqlite->exec('COMMIT');$tx=false;
 if($serverTx){$pdo->commit();$serverTx=false;}
 if($settle){echo json_encode(['status'=>'PASS_CANCELLED_EXPIRED_RESERVATION_LOCAL_SETTLEMENT','attempt_id'=>$target,'backup_sha256'=>hash_file('sha256',$backup),'official_cancellation_audit'=>true,'expired_before_accept'=>true,'same_current_dpapi'=>true,'server_mutated'=>false,'other_queue_rows_and_tables_unchanged'=>true,'print_or_retry'=>false,'production_authorized'=>false],JSON_THROW_ON_ERROR).PHP_EOL;exit(0);}
 echo json_encode(['status'=>'PASS_EXACT_EXISTING_LEASE_REPROTECTION_SCOPE','rows_verified'=>count($updates),'rows_reprotected'=>$changed,'backup_sha256'=>hash_file('sha256',$backup),'same_agent_and_public_identity'=>true,'no_state_or_other_table_change'=>true,'service_activation'=>false,'production_authorized'=>false],JSON_THROW_ON_ERROR).PHP_EOL;
}catch(Throwable $e){
 if($tx&&$sqlite!==null){try{$sqlite->exec('ROLLBACK');}catch(Throwable){}}
 if($serverTx&&$pdo!==null){try{$pdo->rollBack();}catch(Throwable){}}
 $safe=$e instanceof RuntimeException&&preg_match('/^[A-Z0-9_]{1,100}$/D',$e->getMessage())?$e->getMessage():'UNCLASSIFIED';
 fwrite(STDERR,json_encode(['status'=>'REFUSED','phase'=>$phase,'code'=>$safe,'type'=>(new ReflectionClass($e))->getShortName(),'line'=>$e->getLine(),'sqlstate'=>$e instanceof PDOException&&preg_match('/^[A-Z0-9]{5}$/D',(string)$e->getCode())?(string)$e->getCode():null,'driver_code'=>$e instanceof PDOException&&is_numeric($e->errorInfo[1]??null)?(int)$e->errorInfo[1]:null]).PHP_EOL);
 exit(2);
}
