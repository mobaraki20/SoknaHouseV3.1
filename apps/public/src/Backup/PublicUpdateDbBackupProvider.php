<?php
declare(strict_types=1);
namespace Sokna\PublicEdge\Backup;
use Closure;
use PDO;
use RuntimeException;
use Sokna\PublicEdge\Maintenance\PublicMaintenanceStorage;
use Sokna\PublicEdge\Core\Config;
use Sokna\PublicEdge\Core\Database;
use Sokna\PublicEdge\Core\Migrations;
/** Activation/Commit owner holds the drain and lifecycle locks. */
final class PublicUpdateDbBackupProvider
{
    private ?array $verifiedRestore=null;
    public function __construct(
        private readonly PublicDatabaseWriteGate $gate,
        private readonly PublicMaintenanceStorage $storage,
        private readonly Closure $connection,
        private readonly Closure $profile,
        private readonly Closure $key,
        private readonly int $archiveLimit=536870912,
        private readonly ?Closure $restoreTarget=null,
        private readonly bool $allowNamespace=false,
    ) {
        if ($archiveLimit<1024 || $archiveLimit>536870912)
            throw new RuntimeException('db_update_backup_limit_invalid');
    }
    /** Shared owner wiring for normal Routine, Emergency and the temporary entry.
     * Explicit roots refer to the installed source, never to the bundled PHP file. */
    public static function fromInstallation(string $root,string $storage,Config $config):self
    {
        $lock=$storage.'/routine-update-v2';
        $profile=function(array $ctx)use($root,$config):array {
            $profilePath=$root.'/resources/public-db-backup-profile-v1.json';
            if(is_link($profilePath)||!is_file($profilePath)||filesize($profilePath)>65536)throw new \RuntimeException('db_update_backup_catalog_not_qualified');
            $p=json_decode((string)file_get_contents($profilePath),true,64,JSON_THROW_ON_ERROR);
            if(($p['format']??null)!=='sokna-public-db-backup-profile-v1'||!is_array($p['tables']??null)||!is_array($p['sql_sha256']??null)||
               trim((string)file_get_contents($root.'/VERSION.txt'))!==($ctx['source_version']??null))throw new \RuntimeException('db_update_backup_source_unqualified');
            $migrations=new Migrations(Database::connect($config),$root.'/database/migrations');
            $versions=$migrations->verifiedAppliedVersions();$catalog=$migrations->catalog();$sha=$p['sql_sha256'];ksort($sha,SORT_STRING);
            if(array_keys($catalog)!==array_keys($sha)||$versions!==array_keys($sha))throw new \RuntimeException('db_update_backup_catalog_mismatch');
            foreach($catalog as $version=>$file){
                if(is_link($file)||!is_string($sha[$version])||!hash_equals($sha[$version],(string)hash_file('sha256',$file)))throw new \RuntimeException('db_update_backup_sql_pin_mismatch');
            }
            return ['tables'=>$p['tables'],'versions'=>$versions,'migration_directory'=>$root.'/database/migrations','sql_sha256'=>$sha];
        };
        return new self(
            new \Sokna\PublicEdge\Backup\PublicDatabaseWriteGate($lock.'/writer.lock',$lock.'/activation.lock'),
            new \Sokna\PublicEdge\Maintenance\PublicMaintenanceStorage($root,$storage),
            fn(): PDO=>Database::connect($config),$profile,
            function()use($config):string {
                // Derive a separate archive key from the existing persistent encryption root.
                // A missing root fails closed. Never generate a replacement on a resumed transaction.
                $bytes=base64_decode($config->requiredString('relay.secret_encryption_key_base64'),true);
                if(!is_string($bytes)||strlen($bytes)!==32)throw new \RuntimeException('db_update_backup_key_unavailable');
                try{return hash_hkdf('sha256',$bytes,32,'sokna-public-db-update-backup-v1');}
                finally{if(function_exists('sodium_memzero'))sodium_memzero($bytes);}
            },
            restoreTarget: $config->string('db.restore_scratch_name')===''?null:function()use($config,$storage):PDO {
                // The deployment must already own an exclusive, private, empty
                // scratch schema on the SAME endpoint and principal. No CREATE
                // DATABASE privilege, guessing, alternate host or request input.
                $scratch=$config->requiredString('db.restore_scratch_name');
                if($scratch===$config->requiredString('db.name')||!preg_match('/\\A(?:[A-Za-z0-9_]+_)?sokna_restore_[a-f0-9]{16}\\z/D',$scratch))throw new \RuntimeException('db_restore_scratch_invalid');
                return Database::connect(Config::fromArray(['app'=>['storage_dir'=>$storage],'db'=>[
                    'host'=>$config->requiredString('db.host'),'port'=>$config->string('db.port','3306'),
                    'name'=>$scratch,'charset'=>$config->string('db.charset','utf8mb4'),
                    'user'=>$config->requiredString('db.user'),'pass'=>$config->string('db.pass')]]));
            },
            allowNamespace: true
        );
    }
    public function drain(string $transaction, callable $work): mixed
    {
        return $this->gate->withDrainedWriters($transaction,$work);
    }
    private static function transaction(array $context): string
    {
        $tx=$context['transaction_id']??null;
        if(!is_string($tx)||!preg_match('/\A[0-9]{8}-[0-9]{6}-[a-f0-9]{10}\z/',$tx))
            throw new RuntimeException('db_update_backup_identity_invalid');
        return $tx;
    }
    public function inspect(array $context):array
    {
        $profile=($this->profile)($context);
        if(!is_array($profile)||!is_array($profile['tables']??null)||!is_array($profile['versions']??null))throw new RuntimeException('db_update_backup_catalog_not_qualified');
        $pdo=($this->connection)();if(!$pdo instanceof PDO)throw new RuntimeException('db_update_backup_connection_invalid');
        // Database metadata and backup-key readiness are separate admission
        // facts. A missing encryption root must never hide an otherwise valid
        // read-only DB profile, but it must remain a hard activation blocker.
        $key=null;$keyVerified=false;
        try{$key=$this->loadKey();$keyVerified=true;}
        catch(\Throwable){$keyVerified=false;}
        finally{if(is_string($key)&&function_exists('sodium_memzero'))sodium_memzero($key);}

        $meta=PublicDatabaseRecovery::inspect($pdo,$profile['tables'],$profile['versions']);
        $meta['backup_key_verified']=$keyVerified;
        $meta['restore_target_ready']=false;
        if($this->restoreTarget!==null){
            try{$scratch=($this->restoreTarget)();if($scratch instanceof PDO){PublicDatabaseRecovery::assertScratch($pdo,$scratch);$meta['restore_target_ready']=true;}}catch(\Throwable){}
        }
        elseif($this->allowNamespace&&$meta['write_grants_verified']){
            try{PublicRestoreNamespace::compile($profile,'sr_'.str_repeat('0',16).'_');$meta['restore_target_ready']=true;$meta['restore_target_mode']='isolated_namespace';}catch(\Throwable){}
        }
        $proof=$this->verifiedRestore;
        $meta['restore_verified']=is_array($proof)&&($proof['source_version']??null)===($context['source_version']??null)&&hash_equals($meta['schema_observed_sha256'],(string)($proof['proof']['schema_sha256']??''));
        if($meta['restore_verified'])$meta['restore_proof_sha256']=hash('sha256',json_encode($proof['proof'],JSON_THROW_ON_ERROR));
        return $meta;
    }
    public function prepare(array $context): void
    {
        $this->verifiedRestore=null;
        $requireRestore=($context['restore_proof_required']??false)===true;unset($context['restore_proof_required']);
        $tx=self::transaction($context);
        $profile=($this->profile)($context);
        if(!is_array($profile)||!is_array($profile['tables']??null)||!is_array($profile['versions']??null)
            ||$profile['tables']===[]||$profile['versions']===[])
            throw new RuntimeException('db_update_backup_catalog_not_qualified');
        $pdo=($this->connection)();
        if(!$pdo instanceof PDO||$pdo->inTransaction())throw new RuntimeException('db_update_backup_connection_invalid');
        $key=$this->loadKey();
        try{
            $proof=null;$scratch=null;$meta=null;$namespace=false;
            if($requireRestore){
                $meta=PublicDatabaseRecovery::inspect($pdo,$profile['tables'],$profile['versions']);
                if(!$meta['write_grants_verified']||($this->restoreTarget===null&&!$this->allowNamespace))throw new RuntimeException('db_update_restore_target_or_grants_unverified');
                if($this->restoreTarget!==null){$scratch=($this->restoreTarget)();if(!$scratch instanceof PDO)throw new RuntimeException('db_update_restore_target_invalid');PublicDatabaseRecovery::assertScratch($pdo,$scratch);}
                else{$namespace=true;PublicRestoreNamespace::compile($profile,'sr_'.str_repeat('0',16).'_');$scratch=($this->connection)();if(!$scratch instanceof PDO||$scratch===$pdo)throw new RuntimeException('db_update_restore_target_invalid');}
            }
            $archive=PublicDatabaseRecovery::create($pdo,$this->storage,$tx,$key,$profile['tables'],$profile['versions'],$this->archiveLimit);
            $dir=$this->archiveDir();
            self::syncDir($dir);
            self::syncDir(dirname($dir));
            if($requireRestore)$proof=PublicDatabaseRecovery::restoreIsolated($pdo,$scratch,$dir.'/'.$archive['artifact'],$tx,$key,$profile,$archive,$meta,$namespace?$context:null);
            $wire=ActivationBackupReceipt::seal($dir,$context,$archive,$key,$proof);
            self::publish($dir,$tx.'.receipt',$wire);
        }finally{
            if(function_exists('sodium_memzero'))sodium_memzero($key);
        }
    }
    /** Abort only an interrupted pre-apply shadow operation while writers are
     * still drained. No live-table DDL, no archive deletion or receipt reuse. */
    public function abortRestore(array $context,bool $drained):void
    {
        unset($context['restore_proof_required']);self::transaction($context);
        $dir=$this->storage->basePath().'/public-db-recovery-v1';
        if(!PublicRestoreNamespace::pending($dir,$context)){
            // A legacy configured schema has no durable per-table ownership.
            // Never reopen the writer gate with unverified orphaned objects.
            if($this->restoreTarget!==null){$pdo=($this->connection)();$scratch=($this->restoreTarget)();if(!$pdo instanceof PDO||!$scratch instanceof PDO)throw new RuntimeException('restore_destination_invalid');PublicDatabaseRecovery::assertScratch($pdo,$scratch);}
            return;
        }
        if(!$drained)throw new RuntimeException('restore_namespace_drain_required');
        $profile=($this->profile)($context);$pdo=($this->connection)();
        if(!$pdo instanceof PDO||!is_array($profile))throw new RuntimeException('restore_namespace_recovery_unavailable');
        $key=$this->loadKey();try{PublicRestoreNamespace::recover($pdo,$dir,$context,$key,$profile);}
        finally{if(function_exists('sodium_memzero'))sodium_memzero($key);}
    }
    public function verify(array $context): void
    {
        $this->verifiedRestore=null;
        $requireRestore=($context['restore_proof_required']??false)===true;unset($context['restore_proof_required']);
        $tx=self::transaction($context);
        $dir=$this->archiveDir();$path=$dir.'/'.$tx.'.receipt';
        clearstatcache(true,$path);$disk=@lstat($path);
        if(!$disk||($disk['mode']&0170000)!==0100000||($disk['mode']&0077)!==0||$disk['size']<1||$disk['size']>8192)
            throw new RuntimeException('db_update_backup_receipt_missing');
        $f=@fopen($path,'rb');if(!$f)throw new RuntimeException('db_update_backup_receipt_missing');
        try{
            $open=fstat($f);$wire=stream_get_contents($f,8193);
            if(!$open||$open['dev']!==$disk['dev']||$open['ino']!==$disk['ino']||!is_string($wire)||strlen($wire)!==$disk['size'])
                throw new RuntimeException('db_update_backup_receipt_changed');
        }finally{fclose($f);}
        $key=$this->loadKey();
        try{$proof=ActivationBackupReceipt::verify($dir,$context,$wire,$key,$requireRestore);if($proof!==null)$this->verifiedRestore=['source_version'=>$context['source_version'],'transaction_id'=>$tx,'proof'=>$proof];}
        finally{if(function_exists('sodium_memzero'))sodium_memzero($key);}
    }
    private function archiveDir(): string
    {
        $dir=$this->storage->ensureBase().'/public-db-recovery-v1';
        clearstatcache(true,$dir);
        if(is_link($dir)||realpath($dir)!==$dir||!is_dir($dir)||(fileperms($dir)&0077)!==0)
            throw new RuntimeException('db_update_backup_storage_invalid');
        return $dir;
    }
    private function loadKey(): string
    {
        $key=($this->key)();
        if(!is_string($key)||strlen($key)!==32)
            throw new RuntimeException('db_update_backup_key_unavailable');
        return $key;
    }
    private static function syncDir(string $dir): void
    {
        $d=@fopen($dir,'rb');if(!$d)throw new RuntimeException('db_update_backup_directory_unavailable');
        try{if(!@fsync($d))throw new RuntimeException('db_update_backup_directory_sync_failed');}
        finally{fclose($d);}
    }
    private static function publish(string $dir,string $name,string $wire): void
    {
        $tmp=$dir.'/'.bin2hex(random_bytes(12)).'.receipt.part';
        $path=$dir.'/'.$name;
        $f=@fopen($tmp,'xb');if(!$f)throw new RuntimeException('db_update_backup_receipt_create_failed');
        try{
            if(!chmod($tmp,0600)||fwrite($f,$wire)!==strlen($wire)||!fflush($f)||!fsync($f))
                throw new RuntimeException('db_update_backup_receipt_write_failed');
            fclose($f);$f=null;
            if(!@link($tmp,$path))throw new RuntimeException('db_update_backup_receipt_exists_or_unavailable');
            self::syncDir($dir);
        }finally{
            if(is_resource($f))fclose($f);
            @unlink($tmp);
        }
    }
}
