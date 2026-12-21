<?php
declare(strict_types=1);
// Explicit local operator recovery. Existing Browser Setup and BusinessBackupService remain authoritative.
if(PHP_SAPI!=='cli'){http_response_code(404);exit(2);}
if(!in_array(($argv[1]??''),['restore','restore-disaster','verify-disaster-commit'],true)||!in_array('--confirm-services-stopped',$argv,true)){
    fwrite(STDERR,"Offline recovery only. Stop all application writers and pass --confirm-services-stopped.\n");exit(2);
}
function offline_arg(array $args,string $name):string{
    $matches=array_values(array_filter($args,static fn($a)=>str_starts_with($a,$name.'=')));
    if(count($matches)!==1)return '';
    return substr($matches[0],strlen($name)+1);
}
function offline_fail(string $code,int $exit=2):never{
    fwrite(STDERR,json_encode(['success'=>false,'code'=>$code],JSON_THROW_ON_ERROR).PHP_EOL);exit($exit);
}
$target=offline_arg($argv,'--target-installation');$source=offline_arg($argv,'--input');$sha=strtolower(offline_arg($argv,'--sha256'));$passFile=offline_arg($argv,'--passphrase-file');$transaction=offline_arg($argv,'--restore-transaction');
if(($argv[1]==='verify-disaster-commit'&&$transaction==='')||($transaction!==''&&($argv[1]==='restore'||!preg_match('/^[a-f0-9]{32}$/D',$transaction)))||($transaction===''&&count(array_filter($argv,static fn($a)=>str_starts_with($a,'--restore-transaction=')))!==0)||count(array_filter($argv,static fn($a)=>str_starts_with($a,'--restore-transaction=')))>1)offline_fail('recovery_transaction_invalid');
$stdin=count(array_filter($argv,static fn($a)=>$a==='--passphrase-stdin'));$fileArgs=count(array_filter($argv,static fn($a)=>str_starts_with($a,'--passphrase-file=')));
if($target===''||!preg_match('/^[a-f0-9]{64}$/D',$sha)||$source===''||($stdin===1?($transaction===''||$fileArgs!==0):($stdin!==0||$fileArgs!==1||$passFile==='')))offline_fail('recovery_arguments_invalid');
if(is_link($source)||!is_file($source)||!is_readable($source)||($stdin===0&&(is_link($passFile)||!is_file($passFile)||!is_readable($passFile)||realpath($source)===realpath($passFile))))offline_fail('recovery_file_invalid');
$passRaw=$stdin===1?stream_get_contents(STDIN,1027):file_get_contents($passFile,false,null,0,1027);if(!is_string($passRaw)||strlen($passRaw)>1026)offline_fail('recovery_passphrase_invalid');$pass=rtrim($passRaw,"\r\n");unset($passRaw);if(strlen($pass)<12||strlen($pass)>1024)offline_fail('recovery_passphrase_invalid');
$web=dirname(__DIR__);$root=dirname($web);$configPath=$root.'/config.php';$lockPath=$root.'/install.lock';$bindingPath=$web.'/.sokna-installation.json';
try{
    foreach([$configPath,$lockPath,$bindingPath] as $path)if(!is_file($path)||is_link($path))offline_fail('recovery_target_not_bound');
    $config=require $configPath;$lock=json_decode((string)file_get_contents($lockPath),true,32,JSON_THROW_ON_ERROR);$binding=json_decode((string)file_get_contents($bindingPath),true,32,JSON_THROW_ON_ERROR);$version=trim((string)file_get_contents($web.'/VERSION.txt'));
    if(!is_array($config)||!is_array($lock)||!is_array($binding)||$version===''||($config['installation']['id']??'')!==$target||($lock['format']??'')!=='sokna-install-lock-v3'||($lock['installation_id']??'')!==$target||($binding['format']??'')!=='sokna-local-installation-binding-v1'||($binding['installation_id']??'')!==$target||($binding['web_version']??'')!==$version)offline_fail('recovery_target_not_bound');
    if(!hash_equals($sha,(string)hash_file('sha256',$source)))offline_fail('recovery_source_hash_mismatch');
    require_once $web.'/bootstrap.php';$core=sokna_local_bootstrap($config);$data=(string)($config['app']['data_dir']??'');
    if($data===''||realpath($data)===false||realpath($core->observability()->dataRoot())!==realpath($data))offline_fail('recovery_data_root_mismatch');
    $db=$core->database();$q=$db->prepare("SELECT setting_value FROM settings WHERE setting_key='installation.id'");$q->execute();if($q->fetchColumn()!==$target)offline_fail('recovery_database_identity_mismatch');$q->closeCursor();
    // No migration, reset, delete or bypass here. The existing engine proves pristine target,
    // validates the authenticated stream, and owns transaction, media and authority fencing.
    $binding=$transaction===''?null:['transaction_id'=>$transaction,'source_sha256'=>$sha,'target_installation_id'=>$target];
    if($argv[1]==='verify-disaster-commit'){
        $result=$core->businessBackup()->verifyCommittedDisasterRestoreOffline($source,$pass,$binding);unset($pass);
        echo json_encode($result,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR).PHP_EOL;exit(0);
    }
    $result=$core->businessBackup()->restoreEncryptedToEmptyTarget($source,$pass,0,$argv[1]==='restore-disaster',$binding);
    unset($pass);
    if(($result['restored']??false)!==true)offline_fail('recovery_outcome_unverified',1);
    echo json_encode(['success'=>true,'restored'=>true,'target_installation_id'=>$target,'source_sha256'=>$sha,'operational_ready'=>false,'next_action'=>'verify_recovery_receipt_and_reenroll_public_before_intake','recovery'=>$result],JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR).PHP_EOL;
}catch(\Sokna\Local\Domain\Recovery\RecoveryException $e){fwrite(STDERR,json_encode(['success'=>false,'code'=>$e->errorCode,'message'=>$e->getMessage()],JSON_UNESCAPED_UNICODE).PHP_EOL);exit(1);}catch(Throwable){offline_fail('recovery_outcome_unverified_preserve_files',1);}
