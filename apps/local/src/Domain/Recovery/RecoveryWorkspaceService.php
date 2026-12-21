<?php
declare(strict_types=1);
namespace Sokna\Local\Domain\Recovery;
use Sokna\Local\Core\Observability;
use Sokna\Local\Domain\Update\LocalUpdateException;
final class RecoveryWorkspaceService
{
    public function __construct(private readonly BusinessBackupService $backup,private readonly Observability $observability){}
    public function snapshot(): array
    {
        $manual=$this->backupPage('manual');$uploaded=$this->backupPage('uploaded');
        return ['backups'=>$manual['rows'],'manual_history'=>$manual,'uploaded_history'=>$uploaded,'last_disaster_content_verification'=>$this->lastDisasterVerification($manual['rows']),'machine_identity_excluded'=>['runtime_machine_secret','print_agent_identity','tls_private_key'],'takeover_status'=>'G3_PUBLIC_REENROLLMENT_PENDING'];
    }
    /** Cursor is the immutable stored ID, not a mutable offset or upload filename. */
    public function backupPage(string $kind,?string $before=null): array
    {
        $prefix=match($kind){'manual'=>'business-','uploaded'=>'uploaded-',default=>throw new RecoveryException('invalid_backup_kind','نوع تاریخچه معتبر نیست.',422)};
        $valid=static fn(string $id):bool=>str_starts_with($id,$prefix)&&preg_match('/^[A-Za-z0-9._-]{6,80}$/D',$id)===1;
        if($before!==null&&!$valid($before))throw new RecoveryException('invalid_backup_cursor','شناسه ادامه تاریخچه معتبر نیست.',422);
        $dir=$this->dir();if(!is_readable($dir))throw new RecoveryException('recovery_storage','فهرست فایل‌های پشتیبان در دسترس نیست.',503);$paths=glob($dir.'/'.$prefix.'*.skbf');
        if($paths===false)throw new RecoveryException('recovery_storage','فهرست فایل‌های پشتیبان در دسترس نیست.',503);
        $ids=[];foreach($paths as $path){$id=basename($path,'.skbf');if($valid($id)&&($before===null||strcmp($id,$before)<0)&&!is_link($path)&&is_file($path))$ids[]=$id;}
        rsort($ids,SORT_STRING);$rows=[];
        foreach($ids as $id){$path=$dir.'/'.$id.'.skbf';clearstatcache(true,$path);if(is_link($path)||!is_file($path))continue;$size=@filesize($path);$mtime=@filemtime($path);if($size===false||$mtime===false)continue;
            $rows[]=['id'=>$id,'kind'=>$kind,'size_bytes'=>$size,'modified_at'=>gmdate('c',$mtime),'verification'=>'not_verified','source_installation_id'=>null];if(count($rows)===21)break;}
        $more=count($rows)>20;if($more)array_pop($rows);
        return ['kind'=>$kind,'rows'=>$rows,'has_more'=>$more,'next_before'=>$more?$rows[count($rows)-1]['id']:null];
    }
    public function create(string $passphrase,int $actorId,bool $disaster=false): array{$id='business-'.gmdate('Ymd-His').'-'.bin2hex(random_bytes(3));$path=$this->dir().'/'.$id.'.skbf';$meta=$this->backup->createEncrypted($path,$passphrase,$actorId,$disaster);$verified=null;
        if($disaster){
            $inspection=$this->backup->inspectEncrypted($path,$passphrase);
            if(($inspection['stream_verified']??false)!==true||($inspection['schema_version']??0)!==3||($inspection['target_issue']['code']??null)==='disaster_contract_incompatible'||hash_file('sha256',$path)!==$meta['sha256'])throw new RecoveryException('backup_integrity','احراز محتوای پشتیبان حادثه ناموفق بود.',409);
            $verified=gmdate('c');
        }
        $set=['format'=>'sokna-recovery-set-v1','created_at'=>$meta['created_at'],'business_backup'=>['path'=>basename($path),'sha256'=>$meta['sha256']],'source_installation_id'=>$meta['source_installation_id'],'excluded_machine_identity'=>$meta['excluded_machine_identity'],'schema_version'=>$meta['schema_version'],'content_verified_at'=>$verified,'operational_ready'=>false];file_put_contents($this->dir().'/'.$id.'.recovery.json',json_encode($set,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR)."\n",LOCK_EX);return ['id'=>$id,'size_bytes'=>$meta['size'],'sha256'=>$meta['sha256'],'download'=>'/system/recovery-download.php?id='.rawurlencode($id),'content_verified_at'=>$verified,'schema_version'=>$meta['schema_version'],'operational_ready'=>false];}
    private function lastDisasterVerification(array $rows): ?array
    {
        foreach($rows as $row){
            $id=$row['id'];$path=$this->dir().'/'.$id.'.recovery.json';
            if(!is_file($path)||is_link($path)||filesize($path)>65536)continue;
            $m=json_decode((string)file_get_contents($path),true);
            if(!is_array($m)||($m['format']??null)!=='sokna-recovery-set-v1'||($m['schema_version']??0)!==3||!is_string($m['content_verified_at']??null)||($m['business_backup']['path']??null)!==$id.'.skbf'||!preg_match('/^[a-f0-9]{64}$/D',(string)($m['business_backup']['sha256']??'')))continue;
            // A historical verification event is NOT a fresh read or a restore drill.
            return ['id'=>$id,'verified_at'=>$m['content_verified_at'],'sha256'=>$m['business_backup']['sha256'],'current_content_verified'=>false,'operational_ready'=>false];
        }
        return null;
    }
    public function inspect(string $id,string $passphrase): array{return $this->backup->inspectEncrypted($this->path($id),$passphrase);}
    public function restore(string $id,string $passphrase,int $actorId): array{return $this->backup->restoreEncryptedToEmptyTarget($this->path($id),$passphrase,$actorId);}
    public function path(string $id): string{if(!preg_match('/^(?:business-)?[A-Za-z0-9._-]{6,80}$/',$id))throw new RecoveryException('invalid_backup','شناسه پشتیبان معتبر نیست.',422);$p=$this->dir().'/'.$id.(str_ends_with($id,'.skbf')?'':'.skbf');if(is_link($p)||!is_file($p))throw new RecoveryException('backup_missing','فایل پشتیبان پیدا نشد.',404);return $p;}
    public function incomingDir(): string{$p=$this->dir().'/incoming';if(!is_dir($p))@mkdir($p,0700,true);return $p;}
    public function registerIncoming(string $tmp,string $name): array{$id='uploaded-'.gmdate('Ymd-His').'-'.bin2hex(random_bytes(3));$dst=$this->dir().'/'.$id.'.skbf';if(!@rename($tmp,$dst))throw new RecoveryException('upload_failed','ذخیره فایل بازیابی انجام نشد.',500);@chmod($dst,0600);return ['id'=>$id,'file_name'=>$name,'size_bytes'=>(int)filesize($dst),'sha256'=>hash_file('sha256',$dst)];}
    private function dir(): string{$p=$this->observability->dataRoot().'/recovery/business';if(!is_dir($p)&&!@mkdir($p,0700,true)&&!is_dir($p))throw new RecoveryException('recovery_storage','فضای بازیابی آماده نیست.',500);return $p;}
}
