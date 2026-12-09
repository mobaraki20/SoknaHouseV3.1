<?php
declare(strict_types=1);
/** BK-2b two-phase child protocol (proposed Local owner merge; never web-facing).
 * prepare: only creates local ciphertext; Windows journals immutable identity BEFORE upload.
 * reconcile: checks exact remote backup_id + SHA + installation/receipt, never creates data.
 * upload: resumes the SAME artifact using existing idempotent Vault upload client.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit(1); }
ini_set('display_errors', '0'); error_reporting(E_ERROR);
function bk_result(string $state, string $code, array $data = [], int $exit = 0): never {
    echo json_encode(array_merge(['format'=>'sokna-maintenance-backup-job-result-v2','state'=>$state,'code'=>$code], $data), JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES)."\n";
    exit($exit);
}
function bk_fail(string $code): never { bk_result('UNKNOWN',$code,[],2); }
$raw=stream_get_contents(STDIN, 16385);
if(!is_string($raw)||strlen($raw)>16384||$raw==='')bk_fail('BACKUP_REQUEST_INVALID');
try {$r=json_decode($raw,true,16,JSON_THROW_ON_ERROR);}catch (JsonException){bk_fail('BACKUP_REQUEST_INVALID');}
if(!is_array($r))bk_fail('BACKUP_REQUEST_INVALID');
$mode=(string)($r['mode']??'');
$pass=$r['recovery_passphrase']??null;
$bearer=$r['vault_bearer']??null;
$endpoint=$r['vault_endpoint']??null;
$install=$r['source_installation_id']??null;
$release=$r['source_release']??null;
$keyId=$r['protection_key_id']??null;
if(!in_array($mode,['prepare','upload','reconcile'],true)
 ||!is_string($pass)||strlen($pass)<12||strlen($pass)>1024
 ||!is_string($bearer)||!preg_match('/^vlt_[a-f0-9]{24}\.[A-Za-z0-9_-]{32,96}$/D',$bearer)
 ||!is_string($endpoint)||!is_string($install)||!preg_match('/^[A-Za-z0-9._:-]{1,96}$/D',$install)
 ||!is_array($release)||!is_string($release['version']??null)
 ||!preg_match('/^[a-f0-9]{64}$/D',(string)($release['managed_tree_sha256']??''))
 ||$keyId!=='user-held-recovery-passphrase-v1')bk_fail('BACKUP_REQUEST_INVALID');
if($mode!=='prepare'){
 $id=(string)($r['backup_id']??'');$expectedSha=(string)($r['sha256']??'');$expectedSize=$r['size']??null;
 if(!preg_match('/^business-[A-Za-z0-9._-]{8,100}$/D',$id)||!preg_match('/^[a-f0-9]{64}$/D',$expectedSha)
    ||!is_int($expectedSize)||$expectedSize<64)bk_fail('BACKUP_ARTIFACT_IDENTITY_INVALID');
}
$webRoot=dirname(__DIR__);
$configPath=dirname($webRoot).DIRECTORY_SEPARATOR.'config.php';
if(!is_file($configPath))bk_fail('LOCAL_CONFIG_UNAVAILABLE');
try {
 require_once $webRoot.'/bootstrap.php';
 $config=require $configPath;
 if(!is_array($config))bk_fail('LOCAL_CONFIG_UNAVAILABLE');
 $core=sokna_local_bootstrap($config);
 $root=$core->observability()->dataRoot().'/recovery/business';
 if($mode==='prepare'){
  $backup=$core->recoveryWorkspace()->create($pass,0);
  $id=(string)($backup['id']??'');
  if(!preg_match('/^business-[A-Za-z0-9._-]{8,100}$/D',$id))bk_fail('BACKUP_ARTIFACT_INVALID');
 }
 $manifestPath=$root.'/'.$id.'.recovery.json';$artifact=$root.'/'.$id.'.skbf';
 if(!is_file($manifestPath)||is_link($manifestPath)||!is_file($artifact)||is_link($artifact))bk_fail('BACKUP_ARTIFACT_MISSING');
 $manifest=json_decode((string)file_get_contents($manifestPath),true,24,JSON_THROW_ON_ERROR);
 $sha=hash_file('sha256',$artifact);$size=filesize($artifact);
 if(!is_string($sha)||!is_int($size)||$size<64||!is_array($manifest)
   ||($manifest['format']??'')!=='sokna-recovery-set-v1'
   ||($manifest['source_installation_id']??'')!==$install
   ||($manifest['business_backup']['path']??'')!==$id.'.skbf'
   ||($manifest['business_backup']['sha256']??'')!==$sha)bk_fail('BACKUP_ARTIFACT_MANIFEST_MISMATCH');
 if($mode!=='prepare'&&(!hash_equals($expectedSha,$sha)||$expectedSize!==$size))bk_fail('BACKUP_ARTIFACT_CHANGED');
 $identity=['backup_id'=>$id,'sha256'=>$sha,'size'=>$size,'source_installation_id'=>$install];
 if($mode==='prepare')bk_result('PREPARED','BACKUP_LOCAL_ARTIFACT_PREPARED',$identity);
 $remote=new \Sokna\Local\Domain\Recovery\RemoteVaultHttpTransport($endpoint,$bearer);
 $validateReceipt=static function(array $response)use($identity):array{
  $receipt=$response['receipt']??null;
  if(!is_array($receipt)||($response['state']??'')!=='REMOTE_VERIFIED'
      ||($receipt['format']??'')!=='sokna-remote-backup-vault-receipt-v1'
      ||($receipt['backup_id']??'')!==$identity['backup_id']
      ||($receipt['artifact_size']??null)!==$identity['size']
      ||!is_string($receipt['artifact_sha256']??null)
      ||!hash_equals($identity['sha256'],$receipt['artifact_sha256'])
      ||($receipt['metadata']['source_installation_id']??'')!==$identity['source_installation_id']
      ||!preg_match('/^rct_[a-f0-9]{40}$/D',(string)($receipt['remote_receipt_id']??'')))bk_fail('BACKUP_REMOTE_RECEIPT_MISMATCH');
  return ['remote_receipt_id'=>$receipt['remote_receipt_id']];
 };
 if($mode==='reconcile'){
   try{$status=$remote->status($id);}catch(\Sokna\Local\Domain\Recovery\RemoteVaultUploadNotFound){bk_result('REMOTE_NOT_FOUND','REMOTE_ARTIFACT_ABSENT',$identity);}
   $state=(string)($status['state']??'');
   if($state==='REMOTE_VERIFIED')bk_result('REMOTE_VERIFIED','BACKUP_REMOTE_VERIFIED',array_merge($identity,$validateReceipt($status)));
   // Refuse partial transfers with missing/ambiguous remote artifact identity.
   // Public must prove immutable digest, size and installation before allowing resume.
   if($state==='REMOTE_UPLOADING' && ($status['expected_size']??null)===$size
      &&is_string($status['expected_sha256']??null)
      &&hash_equals($sha,$status['expected_sha256'])
      &&($status['source_installation_id']??'')===$install)
      bk_result('REMOTE_UPLOADING','REMOTE_TRANSFER_RESUMABLE',$identity);
   bk_fail('BACKUP_REMOTE_IDENTITY_MISMATCH');
 }
 $transfer=new \Sokna\Local\Domain\Recovery\RemoteVaultUploadClient(
      $root,$core->observability()->dataRoot().'/recovery/remote-vault-ledger');
 $result=$transfer->transfer($id,[
   'source_installation_id'=>$install,'source_release'=>$release,
   'created_at'=>(string)($manifest['created_at']??gmdate('c')),'completed_at'=>gmdate('c'),
   'protection'=>['encrypted'=>true,'suite'=>'sokna-skb1-argon2id13-secretstream-xchacha20poly1305','key_id'=>$keyId]
 ],$remote);
 if(($result['state']??'')!=='REMOTE_VERIFIED'||($result['sha256']??'')!==$sha
   ||($result['size']??null)!==$size||($result['installation_id']??'')!==$install
   ||!preg_match('/^rct_[a-f0-9]{40}$/D',(string)($result['remote_receipt_id']??'')))bk_fail('BACKUP_REMOTE_RECEIPT_MISMATCH');
 bk_result('REMOTE_VERIFIED','BACKUP_REMOTE_VERIFIED',array_merge($identity,['remote_receipt_id'=>$result['remote_receipt_id']]));
}catch(Throwable){bk_fail('BACKUP_JOB_OUTCOME_UNKNOWN');}
