<?php
declare(strict_types=1);
/**
 * Internal recovery-only adapter for the existing Maintenance/Setup flow.
 * All inputs (including the short-lived scoped credential) come from trusted
 * Maintenance STDIN, never from user CLI args, URL, or browser JavaScript.
 * Downloads an ENCRYPTED backup; never decrypts or restores an active database.
 */
if(PHP_SAPI!=='cli'){http_response_code(404);exit(1);}
ini_set('display_errors','0');
function recovery_fetch_fail(string $code): never {
    echo json_encode(['format'=>'sokna-remote-recovery-fetch-v1','state'=>'BLOCKED','code'=>$code],JSON_THROW_ON_ERROR)."\n";
    exit(2);
}
$raw=stream_get_contents(STDIN,8193);
if(!is_string($raw)||strlen($raw)>8192||$raw==='')recovery_fetch_fail('RECOVERY_REQUEST_INVALID');
try{$body=json_decode($raw,true,16,JSON_THROW_ON_ERROR);}catch(JsonException){recovery_fetch_fail('RECOVERY_REQUEST_INVALID');}
if(!is_array($body))recovery_fetch_fail('RECOVERY_REQUEST_INVALID');
$endpoint=$body['vault_endpoint']??null;$bearer=$body['vault_bearer']??null;
$id=$body['backup_id']??null;$dir=$body['recovery_directory']??null;
if(!is_string($endpoint)||!is_string($bearer)||!is_string($id)||!is_string($dir)
  ||strlen($dir)>1000||!preg_match('/^(?:[A-Za-z]:[\\\\\/]|\/)/D',$dir))recovery_fetch_fail('RECOVERY_REQUEST_INVALID');
try {
    require_once dirname(__DIR__).'/src/Domain/Recovery/RecoveryException.php';
    require_once dirname(__DIR__).'/src/Domain/Recovery/RemoteVaultDownloadClient.php';
    require_once dirname(__DIR__).'/src/Domain/Recovery/RemoteVaultDownloadHttpTransport.php';
    $transport=new \Sokna\Local\Domain\Recovery\RemoteVaultDownloadHttpTransport($endpoint,$bearer);
    $client=new \Sokna\Local\Domain\Recovery\RemoteVaultDownloadClient($dir);
    $result=$client->download($id,$transport);
    echo json_encode([
        'format'=>'sokna-remote-recovery-fetch-v1','state'=>'REMOTE_RECOVERY_READY',
        'backup_id'=>$result['backup_id'],'sha256'=>$result['sha256'],
        'size_bytes'=>$result['size_bytes'],'remote_receipt_id'=>$result['remote_receipt_id'],
        'path'=>$result['path'],'database_mutated'=>false,
        'next_action'=>'inspect_encryption_then_recover_to_empty_target',
    ],JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR)."\n";
} catch(Throwable) {
    recovery_fetch_fail('REMOTE_RECOVERY_DOWNLOAD_UNVERIFIED');
}
