<?php
declare(strict_types=1);

namespace Sokna\Local\Domain\Recovery;

use PDO;
use Sokna\Local\Core\Observability;
use Sokna\Local\Domain\PublicEdge\PublicAuthorityStateService;
use Sokna\Local\Domain\PublicEdge\PublicEdgeSyncClient;
use Throwable;

final class BusinessBackupService
{
    private const MAGIC="SOKNA-SKB1\n";
    private const FORMAT='sokna-business-backup-v1';
    private const DISASTER_COMMIT_KEY='recovery.disaster.commit_v1';
    private const CHUNK=1048576;
    private const LEGACY_TRANSPORT_TABLES=[
        'public_projection_outbox','public_projection_model_delivery',
        'public_projection_model_targets','public_sync_state',
    ];
    private const DISASTER_PRINT_TABLES=['print_agents','print_destinations','print_jobs','print_attempts','print_claim_requests','print_claim_reconciliations'];
    private const EXCLUDED_TABLES=[
        'schema_migrations','schema_migration_statements',
        'runtime_trigger_receipts','public_authority_state','public_auth_snapshot_clock',
        'print_agents','print_destinations','print_jobs','print_attempts','print_claim_requests','print_claim_reconciliations',
        ...self::LEGACY_TRANSPORT_TABLES,
    ];
    private const EMPTY_TARGET_MARKERS=['users','orders','inventory_items','expenses','settlement_records','subscriber_ledger','accommodation_transfers',
        'subscribers','cafe_tables','table_sessions','table_drafts','table_draft_items','waiter_calls','order_items',
        'inventory_balances','inventory_movements','inventory_count_sessions','inventory_supply_needs','inventory_supply_purchases','inventory_supply_receipts',
        'staff_consumptions','staff_consumption_corrections','staff_account_ledger','staff_benefit_profiles','staff_benefit_policies','marketing_campaigns','marketing_events','financial_periods','settlement_tender_allocations'];
    private const EXCLUDED_MACHINE_IDENTITY=['runtime_machine_secret','print_agent_identity','tls_private_key'];

    public function __construct(
        private readonly PDO $pdo,
        private readonly Observability $observability,
        private readonly string $sourceInstallationId,
        private readonly ?PublicAuthorityStateService $authorityState=null,
        private readonly ?PublicEdgeSyncClient $publicClient=null,
        private readonly ?string $configuredMediaDataRoot=null,
    ) {}

    public function createEncrypted(string $destination,string $passphrase,int $actorUserId=0,bool $disaster=false): array
    {
        self::requireSodium();
        self::validatePassphrase($passphrase);
        $destination=$this->safeDestination($destination);
        $scratch=$this->acquireReadScratch($destination);$tmp=null;
        try{
            $tmp=$scratch['dir'].DIRECTORY_SEPARATOR.'business-backup-'.bin2hex(random_bytes(16)).'.ndjson.gz';
            $mediaLock=$this->acquireMediaWriteLock();
            try{$manifest=$this->writeSnapshot($tmp,$actorUserId,$disaster);}finally{fclose($mediaLock);}
            $this->encryptFile($tmp,$destination,$passphrase);
            @chmod($destination,0600);
            return [
                'format'=>'sokna-secure-business-backup-v1','path'=>$destination,
                'sha256'=>hash_file('sha256',$destination),'size'=>(int)filesize($destination),
                'source_installation_id'=>$manifest['source_installation_id'],
                'excluded_machine_identity'=>$manifest['excluded_machine_identity'],
                'schema_versions'=>$manifest['schema_versions'],'created_at'=>$manifest['created_at'],'schema_version'=>$manifest['schema_version'],
            ];
        }finally{ if($tmp!==null)@unlink($tmp);fclose($scratch['lock']); }
    }

    public function restoreEncryptedToEmptyTarget(string $source,string $passphrase,int $actorUserId=0,bool $disaster=false,?array $binding=null): array
    {
        self::requireSodium();
        self::validatePassphrase($passphrase);
        if($binding!==null)self::assertCommitBinding($binding,$this->sourceInstallationId,$disaster);
        if(!is_file($source))throw new RecoveryException('backup_missing','فایل پشتیبان پیدا نشد.',404);
        $lock=$this->acquireRecoveryLock();$tmp=null;$mediaLock=null;
        try{
            $tmp=$this->tempPath('business-restore','.ndjson.gz');
            $actualSourceSha=$this->decryptFile($source,$tmp,$passphrase);
            if($binding!==null&&!hash_equals($binding['source_sha256'],$actualSourceSha))throw new RecoveryException('restore_source_binding_mismatch','هش پشتیبان با عملیات بازیابی یکسان نیست.',409);
            $mediaLock=$this->acquireMediaWriteLock();
            return $this->restoreSnapshot($tmp,$actorUserId,$disaster,$binding);
        }finally{ if(is_resource($mediaLock))fclose($mediaLock);if($tmp!==null)@unlink($tmp);fclose($lock); }
    }

    public function inspectEncrypted(string $source,string $passphrase): array
    {
        self::requireSodium();self::validatePassphrase($passphrase);
        $scratch=$this->acquireReadScratch($source);$tmp=null;
        try{$tmp=$scratch['dir'].DIRECTORY_SEPARATOR.'business-inspect-'.bin2hex(random_bytes(16)).'.ndjson.gz';$this->decryptFile($source,$tmp,$passphrase);
            $manifest=$this->readManifest($tmp);
            $schema=$manifest['schema_version']??0;
            if(!in_array($schema,[1,2,3],true))throw new RecoveryException('backup_contract','فرمت پشتیبان پشتیبانی نمی‌شود.',422);
            $tables=array_values(array_map('strval',(array)($manifest['tables']??[])));
            if(!$tables||count($tables)!==count(array_unique($tables)))throw new RecoveryException('backup_contract','فهرست جدول‌های پشتیبان معتبر نیست.',422);
            $footer=$this->verifyRestoreStream($tmp,$tables);
            if($schema===1&&self::legacyHasMedia($footer))throw new RecoveryException('legacy_backup_missing_media','این پشتیبان قدیمی شامل فایل‌های تصاویر خصوصی نیست.',409);
            $manifest['stream_verified']=true;
            $manifest['target_ready']=false;
            $manifest['target_issue']=null;
            try{
                $targetVersions=array_map('strval',$this->pdo->query('SELECT version FROM schema_migrations ORDER BY version')->fetchAll(PDO::FETCH_COLUMN));
                foreach((array)($manifest['schema_versions']??[]) as $version)if(!in_array((string)$version,$targetVersions,true))throw new RecoveryException('schema_incompatible','نسخه دیتابیس مقصد از پشتیبان قدیمی‌تر است.',409);
                $this->assertDisasterContract($manifest,$targetVersions);
                $allowed=array_flip($this->businessTables($schema===3));
                $restoreTables=array_values(array_filter($tables,static fn(string $table):bool=>!in_array($table,self::LEGACY_TRANSPORT_TABLES,true)));
                if(!$restoreTables)throw new RecoveryException('backup_contract','فهرست جدول‌های پشتیبان خالی است.',422);
                foreach($restoreTables as $table)if(!isset($allowed[$table]))throw new RecoveryException('table_not_allowed','پشتیبان شامل جدول غیرمجاز است.',422);
                $this->assertTransactionalBackupTables($restoreTables);
                $proof=$this->targetProof($restoreTables,$schema,array_map('strval',(array)($manifest['schema_versions']??[])));
                $manifest['target_kind']=$proof===null?'empty':'verified_fresh_seed';
                $manifest['target_ready']=true;
            }catch(RecoveryException $e){$manifest['target_issue']=['code'=>$e->errorCode,'message'=>$e->getMessage()];}
            return $manifest;}finally{if($tmp!==null)@unlink($tmp);fclose($scratch['lock']);}
    }

    /**
     * Create a business export from ONE InnoDB MVCC read view.
     * Never silently fall back to per-table live reads if the database cannot
     * supply a consistent snapshot. A backup created during schema migration
     * must be blocked by the Maintenance backup scheduler as well.
     */
    private function writeSnapshot(string $path,int $actorUserId,bool $disaster): array
    {
        if($this->pdo->inTransaction())
            throw new RecoveryException('backup_transaction_busy','پشتیبان‌گیری باید در تراکنش مستقل انجام شود.',409);
        $started=false;$gz=false;$counts=[];$hashes=[];
        try{
            // SET TRANSACTION affects only the next transaction, not pooled sessions.
            $this->pdo->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
            $this->pdo->exec('START TRANSACTION WITH CONSISTENT SNAPSHOT, READ ONLY');
            $started=true;
            $tables=$this->businessTables($disaster);
            $this->assertTransactionalBackupTables($tables);
            $versions=array_map('strval',$this->pdo->query('SELECT version FROM schema_migrations ORDER BY version')->fetchAll(PDO::FETCH_COLUMN));
            $mediaFiles=MediaSnapshotCodec::inventory($this->observability->dataRoot(),$this->pdo,$tables);
            $manifest=[
                'format'=>self::FORMAT,'schema_version'=>$disaster?3:2,'created_at'=>gmdate('c'),
                'source_installation_id'=>$this->sourceInstallationId!==''?$this->sourceInstallationId:'unknown-installation',
                'schema_versions'=>$versions,'tables'=>$tables,
                'snapshot_consistency'=>'innodb-repeatable-read-single-transaction-v1',
                'media_format'=>'guest-media-encrypted-stream-v1','media_files'=>$mediaFiles,
                'excluded_tables'=>$disaster?array_values(array_diff(self::EXCLUDED_TABLES,self::DISASTER_PRINT_TABLES)):self::EXCLUDED_TABLES,'excluded_machine_identity'=>self::EXCLUDED_MACHINE_IDENTITY,
            ];
            if($disaster){
                $manifest['recovery_profile']='disaster-no-print-replay-v1';
                $this->assertDisasterContract($manifest,$versions);
            }
            $gz=@gzopen($path,'wb9');
            if($gz===false)throw new RecoveryException('backup_write_failed','فایل موقت پشتیبان قابل ایجاد نیست.',500);
            $this->gzLine($gz,['kind'=>'manifest','value'=>$manifest]);
            foreach($tables as $table){
                $columns=$this->columns($table);$counts[$table]=0;$ctx=hash_init('sha256');
                $this->gzLine($gz,['kind'=>'table','name'=>$table,'columns'=>$columns]);
                $stmt=$this->pdo->query('SELECT * FROM `'.str_replace('`','``',$table).'` ORDER BY '.$this->stableOrder($table,$columns));
                while($row=$stmt->fetch(PDO::FETCH_ASSOC)){
                    if($table==='settings'&&in_array($row['setting_key']??'',[PublicAuthorityStateService::RESTORE_SOURCE_KEY,self::DISASTER_COMMIT_KEY],true))continue;
                    if(!$disaster&&$table==='settlement_records'&&array_key_exists('final_print_job_id',$row))$row['final_print_job_id']=null;
                    if($disaster&&$table==='print_claim_requests')$row['response_snapshot_json']=null;
                    $payload=['kind'=>'row','table'=>$table,'value'=>$row];$json=self::json($payload);
                    hash_update($ctx,$json."\n");$this->gzRawLine($gz,$json);$counts[$table]++;
                }
                $hashes[$table]=hash_final($ctx);
            }
            $this->gzLine($gz,['kind'=>'footer','table_counts'=>$counts,'table_hashes'=>$hashes]);
            // Media bytes are part of the SAME encrypted artifact, not a sidecar that can be lost.
            MediaSnapshotCodec::write($gz,$mediaFiles,$this->observability->dataRoot());
            if(!gzclose($gz))throw new RecoveryException('backup_write_failed','خروجی پشتیبان کامل نوشته نشد.',500);
            $gz=false;
            $this->pdo->exec('COMMIT');
            $started=false;
        }catch(Throwable $e){
            if($started){try{$this->pdo->exec('ROLLBACK');}catch(Throwable){}}
            @unlink($path);
            throw $e;
        }finally{
            if(is_resource($gz))gzclose($gz);
        }
        $this->observability->logEvent('info','recovery.backup_created',[
            'actor_user_id'=>$actorUserId,'table_count'=>count($tables),'row_count'=>array_sum($counts),
            'snapshot_consistency'=>'innodb-repeatable-read-single-transaction-v1',
            'excluded_machine_identity'=>self::EXCLUDED_MACHINE_IDENTITY,
        ]);
        return $manifest;
    }

    /** Confirm every exported table has transactional InnoDB semantics. */
    private function assertTransactionalBackupTables(array $tables): void
    {
        $records=$this->pdo->query("SELECT TABLE_NAME,ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_TYPE='BASE TABLE'")->fetchAll(PDO::FETCH_ASSOC);
        $engines=[];
        foreach($records as $row)$engines[(string)($row['TABLE_NAME']??'')]=strtoupper((string)($row['ENGINE']??''));
        foreach($tables as $table){
            if(($engines[$table]??'')!=='INNODB')
                throw new RecoveryException('backup_engine_not_transactional','جدول غیرتراکنشی مانع تهیه بکاپ سازگار است.',409,['table'=>$table,'engine'=>$engines[$table]??'missing']);
        }
    }

    private function restoreSnapshot(string $path,int $actorUserId,bool $disaster,?array $binding=null): array
    {
        $targetVersions=array_map('strval',$this->pdo->query('SELECT version FROM schema_migrations ORDER BY version')->fetchAll(PDO::FETCH_COLUMN));
        $gz=@gzopen($path,'rb');if($gz===false)throw new RecoveryException('backup_read_failed','محتوای پشتیبان قابل خواندن نیست.',422);
        $manifestLine=$this->readGzJsonLine($gz);$manifest=is_array($manifestLine['value']??null)?$manifestLine['value']:[];
        if(($manifestLine['kind']??'')!=='manifest'||($manifest['format']??'')!==self::FORMAT||!in_array($manifest['schema_version']??0,[1,2,3],true)){gzclose($gz);throw new RecoveryException('backup_contract','فرمت پشتیبان پشتیبانی نمی‌شود.',422);}
        if(($manifest['schema_version']===3)!==$disaster){gzclose($gz);throw new RecoveryException('disaster_mode_required','نوع بازیابی باید با قرارداد پشتیبان یکسان باشد.',409);}
        try{$this->assertDisasterContract($manifest,$targetVersions);}catch(Throwable $e){gzclose($gz);throw $e;}
        $sourceVersions=array_map('strval',(array)($manifest['schema_versions']??[]));
        foreach($sourceVersions as $version)if(!in_array($version,$targetVersions,true)){gzclose($gz);throw new RecoveryException('schema_incompatible','نسخه دیتابیس مقصد از پشتیبان قدیمی‌تر است.',409,['missing_version'=>$version]);}
        $tables=array_values(array_map('strval',(array)($manifest['tables']??[])));
        $allowed=array_flip($this->businessTables($disaster));
        // Historical backups contained disposable Public transport tables. Validate their
        // bytes, but never reinsert their rows into the newly restored machine.
        foreach($tables as $table)if(!isset($allowed[$table])&&!in_array($table,self::LEGACY_TRANSPORT_TABLES,true)){gzclose($gz);throw new RecoveryException('table_not_allowed','پشتیبان شامل جدول غیرمجاز است.',422,['table'=>$table]);}
        // Validate the complete decrypted stream and destination engines BEFORE any
        // DELETE. A non-transactional target cannot guarantee rollback on failure.
        $restoreTables=array_values(array_filter($tables,static fn(string $table):bool=>!in_array($table,self::LEGACY_TRANSPORT_TABLES,true)));
        if(!$restoreTables)
            throw new RecoveryException('backup_contract','فهرست جدول‌های پشتیبان خالی است.',422);
        if(count($restoreTables)!==count(array_unique($restoreTables)))
            throw new RecoveryException('backup_contract','فهرست جدول‌های پشتیبان تکراری است.',422);
        try{
            $this->assertTransactionalBackupTables($restoreTables);
            $validatedFooter=$this->verifyRestoreStream($path,$tables);
            if(($manifest['schema_version']??0)===1 && self::legacyHasMedia($validatedFooter))
                throw new RecoveryException('legacy_backup_missing_media','این پشتیبان قدیمی شامل فایل‌های تصاویر خصوصی نیست و انتقال کامل را تضمین نمی‌کند.',409);
            $proof=$this->targetProof($restoreTables,(int)$manifest['schema_version'],$sourceVersions);
        }catch(Throwable $e){gzclose($gz);throw $e;}

        // Extract and verify media in a private staging directory BEFORE any database mutation.
        // Version 1 backups remain restorable, but explicitly do not contain image bytes.
        $schema=(int)$manifest['schema_version'];$mediaFiles=(array)($manifest['media_files']??[]);
        if(!preg_match('/^business-restore-([a-f0-9]{16})\.ndjson\.gz$/D',basename($path),$op)){gzclose($gz);throw new RecoveryException('restore_operation_invalid','شناسه عملیات بازیابی معتبر نیست.',500);}
        $operation=$op[1];
        try{$mediaStage=in_array($schema,[2,3],true)?MediaSnapshotCodec::stage($path,$mediaFiles,$this->observability->dataRoot(),$proof!==null,$operation):null;}
        catch(Throwable $e){gzclose($gz);throw $e;}
        $counts=[];$hashCtx=[];$current='';$footer=null;$mediaPromoted=false;$promotedStage=null;$seedHold=null;$usedReceipt=null;$emptyProof=null;$emptyReceiptWritten=false;
        try{
            if($this->pdo->inTransaction())throw new RecoveryException('restore_transaction_busy','بازیابی باید در تراکنش مستقل انجام شود.',409);
            $this->pdo->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
            $this->pdo->beginTransaction();
        }catch(Throwable $e){gzclose($gz);MediaSnapshotCodec::discard($mediaStage);throw $e;}
        try{
            // Repeat the emptiness proof using locking current reads before the first DELETE.
            // On InnoDB under REPEATABLE READ the empty scans protect the searched gaps.
            // This is deliberately fail-closed; a complete pristine seed baseline is still required.
            $lockedProof=$this->targetProof($restoreTables,$schema,$sourceVersions,true);
            if($lockedProof!==$proof)throw new RecoveryException('target_changed','وضعیت مقصد تغییر کرده است؛ بازیابی متوقف شد.',409);
            if($proof!==null){
                // Consume the private receipt before mutation; a crash cannot authorize a second restore.
                $receipt=$this->freshReceiptPath();
                $used=$receipt.'.used-'.$operation;
                if(!@rename($receipt,$used))throw new RecoveryException('target_changed','شاهد نصب تازه دیگر معتبر نیست.',409);
                $usedReceipt=$used;
                $seedHold=$this->holdSeedMedia($proof['media'],$operation);
            }else{
                // The empty-target path needs the same durable interruption fence.
                // The original locked proof covers every table, not merely the business markers.
                $emptyProof=$this->seedProof(true);
                if($emptyProof['media']!==[])throw new RecoveryException('target_changed','تصاویر مقصد تغییر کرده‌اند.',409);
                $usedReceipt=$this->freshReceiptPath().'.used-'.$operation;
                $record=$emptyProof;
                $record['format']='sokna-empty-restore-v1';
                // On the ordinary full-DB path a successful commit necessarily inserts the
                // target installation ID into originally empty settings. Otherwise do not
                // infer a rollback solely from matching rows after an uncertain commit.
                $record['commit_distinguished']=$this->sourceInstallationId!==''&&in_array('settings',$restoreTables,true)&&($emptyProof['tables']['settings']['count']??-1)===0;
                $out=@fopen($usedReceipt,'xb');
                if($out===false)throw new RecoveryException('restore_interrupted','ثبت شاهد عملیات بازیابی ممکن نیست.',409);
                try{@chmod($usedReceipt,0600);self::writeAll($out,self::json($record));if(!fflush($out)||(function_exists('fsync')&&!fsync($out)))throw new RecoveryException('restore_interrupted','ثبت پایدار شاهد بازیابی کامل نشد.',500);}finally{fclose($out);}
                $emptyReceiptWritten=true;
            }
            $this->pdo->exec('SET FOREIGN_KEY_CHECKS=0');
            foreach(array_reverse($restoreTables) as $table)$this->pdo->exec('DELETE FROM `'.str_replace('`','``',$table).'`');
            while(!gzeof($gz)){
                $raw=gzgets($gz);if($raw===false)break;$trim=trim($raw);if($trim==='')continue;
                $entry=json_decode($trim,true,64,JSON_THROW_ON_ERROR);$kind=(string)($entry['kind']??'');
                if($kind==='table'){
                    $current=(string)($entry['name']??'');if(!in_array($current,$tables,true))throw new RecoveryException('backup_contract','جدول پشتیبان معتبر نیست.',422);
                    $counts[$current]=0;$hashCtx[$current]=hash_init('sha256');continue;
                }
                if($kind==='row'){
                    $table=(string)($entry['table']??'');$row=$entry['value']??null;
                    if($table===''||$table!==$current||!is_array($row))throw new RecoveryException('backup_contract','ترتیب رکوردهای پشتیبان معتبر نیست.',422);
                    hash_update($hashCtx[$table],$trim."\n");
                    if(!in_array($table,self::LEGACY_TRANSPORT_TABLES,true)&&!($table==='settings'&&in_array($row['setting_key']??'',[PublicAuthorityStateService::RESTORE_SOURCE_KEY,self::DISASTER_COMMIT_KEY],true)))$this->insertRow($table,$row);
                    $counts[$table]++;continue;
                }
                if($kind==='footer'){$footer=$entry;break;}
                throw new RecoveryException('backup_contract','رکورد ناشناخته در پشتیبان وجود دارد.',422);
            }
            if(!is_array($footer))throw new RecoveryException('backup_truncated','پشتیبان ناقص است.',422);
            foreach($tables as $table){
                $expectedCount=(int)(($footer['table_counts']??[])[$table]??-1);
                $expectedHash=(string)(($footer['table_hashes']??[])[$table]??'');
                $actualHash=hash_final($hashCtx[$table]??hash_init('sha256'));
                if(($counts[$table]??0)!==$expectedCount||!preg_match('/^[a-f0-9]{64}$/',$expectedHash)||!hash_equals($expectedHash,$actualHash))
                    throw new RecoveryException('backup_integrity','یکپارچگی داده پشتیبان تأیید نشد.',422,['table'=>$table]);
            }
            if($disaster){
                // Atomic with the business restore. Do not assign a false submitted,
                // failed or cancelled status to historical work. No old credentials
                // or cached response can become a current printer identity.
                $this->pdo->exec('UPDATE print_jobs SET recovery_archived_at=COALESCE(recovery_archived_at,NOW()),updated_at=updated_at');
                $this->pdo->exec('UPDATE print_claim_requests SET recovery_archived_at=COALESCE(recovery_archived_at,NOW()),response_snapshot_json=NULL');
                $agents=$this->pdo->query('SELECT id FROM print_agents ORDER BY id')->fetchAll(PDO::FETCH_COLUMN);
                $retire=$this->pdo->prepare("UPDATE print_agents SET token_hash=?,token_hint='recovery',last_error=CASE WHEN active=1 AND retired_at IS NULL THEN 'disaster_reenrollment_required' ELSE last_error END,last_heartbeat_at=NULL,last_seen_at=NULL,bridge_protocol_version=0,bridge_port=0,bridge_pairing_id=NULL,bridge_origin=NULL,bridge_runtime_seen_at=NULL,sqlite_health=NULL,health_json=NULL,uptime_seconds=NULL,local_backlog_count=0,local_unknown_count=0,disk_free_mb=NULL,updated_at=updated_at WHERE id=?");
                foreach($agents as $agent)$retire->execute([hash('sha256',random_bytes(32)),$agent]);
            }
            // The business backup identifies its source, but the receiving installation
            // owns its machine identity. Keep its DB binding aligned with its private
            // config and install.lock, atomically with the restored business rows.
            if(in_array('settings',$restoreTables,true)&&$this->sourceInstallationId!==''){
                $identity=$this->pdo->prepare("INSERT INTO settings(setting_key,setting_value) VALUES('installation.id',?) ON DUPLICATE KEY UPDATE setting_value=VALUES(setting_value)");
                $identity->execute([$this->sourceInstallationId]);
            }
            // A14: a business restore is a new authority event. Never let restored
            // transport cursors/outbox become current Public authority. Fence communication
            // in the SAME transaction, then require explicit credential+epoch re-enrollment.
            foreach(['public_projection_outbox','public_projection_model_delivery','public_projection_model_targets','public_sync_state'] as $transportTable){
                try{$this->pdo->exec('DELETE FROM `'.$transportTable.'`');}catch(Throwable){}
            }
            if($this->authorityState!==null){
                if(in_array('settings',$restoreTables,true))$this->authorityState->markBusinessRestoreRequired((string)($manifest['source_installation_id']??''),$operation);
                else $this->authorityState->markRestoreRequired('business_restore');
            }
            $this->pdo->exec('SET FOREIGN_KEY_CHECKS=1');
            // The target must be empty; never overwrite pre-existing media on a different machine.
            if($mediaStage!==null){
                $promotedStage=$mediaStage;MediaSnapshotCodec::promote($mediaStage,$this->observability->dataRoot());
                $mediaStage=null;$mediaPromoted=true;
            }
            // New bound disaster path: record an exact durable witness IN the restore transaction.
            // Legacy unbound restores remain unchanged and cannot acquire this proof retroactively.
            if($binding!==null)$this->recordDisasterCommit($binding,$operation,$manifest,$validatedFooter,$restoreTables,$usedReceipt);
            if(!$this->pdo->commit())throw new RecoveryException('restore_commit_failed','ثبت نهایی بازیابی انجام نشد.',500);
        }catch(Throwable $e){
            try{$this->pdo->exec('SET FOREIGN_KEY_CHECKS=1');}catch(Throwable){}
            $rolledBack=false;
            if($this->pdo->inTransaction()){
                try{$rolledBack=$this->pdo->rollBack();}catch(Throwable){}
            }
            // Only retract media if the database rollback was PROVEN. If commit
            // outcome is indeterminate, preserve files for operator recovery.
            if($mediaPromoted&&$rolledBack&&$promotedStage!==null){
                MediaSnapshotCodec::retract($this->observability->dataRoot(),$promotedStage);
                $mediaStage=$promotedStage;
            }
            if($seedHold!==null&&$rolledBack){
                $target=$this->observability->dataRoot().DIRECTORY_SEPARATOR.'guest-media';
                if(file_exists($target)||is_link($target)||!@rename($seedHold.DIRECTORY_SEPARATOR.'guest-media',$target))
                    throw new RecoveryException('restore_media_rollback_failed','تصاویر اولیه در پوشه حفاظت‌شده باقی مانده‌اند؛ بازیابی دستی لازم است.',500);
            }
            // Re-arm only after a proven rollback AND a new locked exact proof.
            // A killed process or uncertain commit must keep the used receipt.
            if($rolledBack&&$usedReceipt!==null){
                if($proof!==null)$this->rearmFreshReceipt($usedReceipt,$proof);
                elseif($emptyProof!==null&&$emptyReceiptWritten)$this->rearmFreshReceipt($usedReceipt,$emptyProof,true);
            }
            throw $e;
        }finally{gzclose($gz);MediaSnapshotCodec::discard($mediaStage);}
        // The used receipt is an interruption sentinel until a known commit.
        // Preserve it if finalization fails; do not report an unsuccessful DB restore.
        $receiptFinalizationPending=$usedReceipt!==null&&!@rename($usedReceipt,$this->freshReceiptPath().'.completed-'.substr($usedReceipt,strlen($this->freshReceiptPath().'.used-')));
        $publicFenceConfirmed=false;$publicFenceError='';
        if(!$disaster&&$this->publicClient!==null&&$this->publicClient->configured()){
            try{
                $fence=$this->publicClient->fenceAuthorityAfterRestore(5);$status=(int)($fence['status']??0);$body=is_array($fence['body']??null)?$fence['body']:[];
                $publicFenceConfirmed=($status>=200&&$status<300&&($body['ok']??false)===true)||($status===409&&in_array((string)($body['error']??''),['authority_reenrollment_required'],true));
                if(!$publicFenceConfirmed)$publicFenceError=(string)($body['error']??'authority_fence_failed');
            }catch(Throwable $e){$publicFenceError=$e instanceof \Sokna\Local\Domain\PublicEdge\PublicEdgeSyncException?$e->errorCode:'authority_fence_unreachable';}
        }else{$publicFenceError=$disaster?'explicit_public_reenrollment_required':'public_not_configured';}
        $this->observability->logEvent($publicFenceConfirmed?'warning':'error','recovery.business_restored',[
            'actor_user_id'=>$actorUserId,'source_installation_id'=>$manifest['source_installation_id']??'',
            'table_count'=>count($restoreTables),'row_count'=>array_sum(array_intersect_key($counts,array_flip($restoreTables))),'machine_identity_reprovision_required'=>true,'public_authority_fence_confirmed'=>$publicFenceConfirmed,'public_authority_fence_error'=>$publicFenceError,'recovery_receipt_finalization_pending'=>$receiptFinalizationPending,
        ]);
        return [
            'restored'=>true,'source_installation_id'=>(string)($manifest['source_installation_id']??''),
            'table_count'=>count($restoreTables),'row_count'=>array_sum(array_intersect_key($counts,array_flip($restoreTables))),
            'excluded_machine_identity'=>(array)($manifest['excluded_machine_identity']??[]),
            'machine_identity_reprovision_required'=>true,'public_authority_fence_confirmed'=>$publicFenceConfirmed,'public_authority_fence_error'=>$publicFenceError,
            'fresh_seed_media_preserved'=>$seedHold!==null,
            'recovery_receipt_finalization_pending'=>$receiptFinalizationPending,
            'media_included'=>in_array($schema,[2,3],true),'media_file_count'=>in_array($schema,[2,3],true)?count($mediaFiles):0,'disaster_print_archive'=>$disaster,'operational_ready'=>false,
            'media_warning'=>$schema===1?'legacy_database_only_no_private_media':null,
        ];
    }

    /** Full streaming integrity preflight, with no database mutations. */
    /** Bound commit proof is local/offline only; it is never imported as business data. */
    private static function assertCommitBinding(array $binding,string $target,bool $disaster): void
    {
        if(PHP_SAPI!=='cli'||!$disaster||$target===''||count($binding)!==3||
            !is_string($binding['transaction_id']??null)||!preg_match('/^[a-f0-9]{32}$/D',$binding['transaction_id'])||
            !is_string($binding['source_sha256']??null)||!preg_match('/^[a-f0-9]{64}$/D',$binding['source_sha256'])||
            ($binding['target_installation_id']??null)!==$target)
            throw new RecoveryException('restore_commit_binding_invalid','هویت عملیات بازیابی معتبر نیست.',409);
    }

    /** Exact post-restore row witness; excludes only the witness itself to avoid recursion.
     * Uses the existing snapshot row serialization and deterministic table ordering. */
    private function restoredTableDigest(array $tables): string
    {
        $digests=[];
        foreach($tables as $table){
            $columns=$this->columns($table);$ctx=hash_init('sha256');$count=0;
            $q=$this->pdo->query('SELECT * FROM `'.str_replace('`','``',$table).'` ORDER BY '.$this->stableOrder($table,$columns));
            while($row=$q->fetch(PDO::FETCH_ASSOC)){
                if($table==='settings'&&($row['setting_key']??'')===self::DISASTER_COMMIT_KEY)continue;
                hash_update($ctx,self::json($row)."\n");$count++;
            }
            $q->closeCursor();$digests[$table]=['count'=>$count,'sha256'=>hash_final($ctx)];
        }
        return hash('sha256',self::json($digests));
    }

    /** Pre-pairing must still be a no-replay, credential-invalidated target. */
    private function assertDisasterCommitFence(): void
    {
        if((int)$this->pdo->query('SELECT COUNT(*) FROM print_jobs WHERE recovery_archived_at IS NULL')->fetchColumn()!==0||
            (int)$this->pdo->query('SELECT COUNT(*) FROM print_claim_requests WHERE recovery_archived_at IS NULL OR response_snapshot_json IS NOT NULL')->fetchColumn()!==0||
            (int)$this->pdo->query("SELECT COUNT(*) FROM print_agents WHERE active=1 AND retired_at IS NULL AND (last_error IS NULL OR last_error<>'disaster_reenrollment_required' OR last_heartbeat_at IS NOT NULL OR token_hint IS NULL OR token_hint<>'recovery')")->fetchColumn()!==0)
            throw new RecoveryException('restore_commit_print_fence_unproven','محافظت صف چاپ پس از بازیابی احراز نشد.',409);
    }

    private function recordDisasterCommit(array $binding,string $operation,array $manifest,array $footer,array $tables,?string $usedReceipt): void
    {
        if(!$this->pdo->inTransaction()||($manifest['schema_version']??null)!==3||!in_array('settings',$tables,true)||$usedReceipt===null||
            !is_file($usedReceipt)||is_link($usedReceipt)||$usedReceipt!==$this->freshReceiptPath().'.used-'.$operation)
            throw new RecoveryException('restore_commit_witness_unavailable','ثبت شاهد قطعی بازیابی امکان‌پذیر نیست.',409);
        $identity=$this->authorityState?->restoredSourceIdentity();
        if(($identity['restore_operation']??null)!==$operation||($identity['target_installation_id']??null)!==$this->sourceInstallationId||($identity['source_installation_id']??null)!==($manifest['source_installation_id']??null))
            throw new RecoveryException('restore_commit_witness_identity','هویت ثبت بازیابی قابل احراز نیست.',409);
        $this->assertDisasterCommitFence();
        $media=MediaSnapshotCodec::inventory($this->observability->dataRoot(),$this->pdo,$tables);
        if($media!==($manifest['media_files']??null))throw new RecoveryException('restore_commit_witness_media','محتوای تصاویر بازیابی‌شده یکسان نیست.',409);
        $seedHash=hash_file('sha256',$usedReceipt);
        if(!is_string($seedHash))throw new RecoveryException('restore_commit_witness_unavailable','شاهد نصب مقصد قابل خواندن نیست.',409);
        $witness=['format'=>'sokna-bound-disaster-commit-v1','transaction_id'=>$binding['transaction_id'],'restore_operation'=>$operation,
            'source_installation_id'=>$identity['source_installation_id'],'target_installation_id'=>$this->sourceInstallationId,'source_sha256'=>$binding['source_sha256'],
            'manifest_sha256'=>hash('sha256',self::json($manifest)),'footer_sha256'=>hash('sha256',self::json($footer)),
            'target_rows_sha256'=>$this->restoredTableDigest($tables),'media_sha256'=>hash('sha256',self::json($media)),'seed_receipt_sha256'=>$seedHash];
        // No UPSERT: a conflicting witness is an error, not authorization to overwrite evidence.
        $q=$this->pdo->prepare('INSERT INTO settings(setting_key,setting_value) VALUES(?,?)');$q->execute([self::DISASTER_COMMIT_KEY,self::json($witness)]);
    }

    /** Positive verification of ONE bound commit, not a retry or restore.
     * Caller must keep every application writer stopped; no pairing or activation is performed. */
    public function verifyCommittedDisasterRestoreOffline(string $source,string $passphrase,array $binding): array
    {
        self::assertCommitBinding($binding,$this->sourceInstallationId,true);self::requireSodium();self::validatePassphrase($passphrase);
        if($this->pdo->inTransaction())throw new RecoveryException('restore_transaction_busy','عملیات دیگری در جریان است.',409);
        $lock=$this->acquireRecoveryLock();$mediaLock=null;$scratch=null;$tmp=null;
        try{
            $mediaLock=$this->acquireMediaWriteLock();$scratch=$this->acquireReadScratch($source);
            $tmp=$scratch['dir'].DIRECTORY_SEPARATOR.'business-inspect-'.bin2hex(random_bytes(16)).'.ndjson.gz';
            if(!hash_equals($binding['source_sha256'],$this->decryptFile($source,$tmp,$passphrase)))throw new RecoveryException('restore_source_binding_mismatch','هش پشتیبان با عملیات بازیابی یکسان نیست.',409);
            $manifest=$this->readManifest($tmp);$tables=$manifest['tables']??[];
            if(($manifest['schema_version']??null)!==3||!is_array($tables)||!$tables||count($tables)!==count(array_unique($tables)))throw new RecoveryException('disaster_mode_required','پشتیبان حادثه معتبر لازم است.',409);
            $footer=$this->verifyRestoreStream($tmp,$tables);
            $this->pdo->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');$this->pdo->beginTransaction();
            try{
                $versions=array_map('strval',$this->pdo->query('SELECT version FROM schema_migrations ORDER BY version')->fetchAll(PDO::FETCH_COLUMN));
                $this->assertDisasterContract($manifest,$versions);$this->assertTransactionalBackupTables($tables);
                $q=$this->pdo->prepare('SELECT setting_value FROM settings WHERE setting_key=? FOR UPDATE');$q->execute([self::DISASTER_COMMIT_KEY]);$raw=$q->fetchColumn();$q->closeCursor();
                $w=is_string($raw)&&strlen($raw)<=4096?json_decode($raw,true,32,JSON_THROW_ON_ERROR):null;
                $identity=$this->authorityState?->restoredSourceIdentity();$operation=$w['restore_operation']??null;
                if(!is_array($w)||($w['format']??null)!=='sokna-bound-disaster-commit-v1'||!is_string($operation)||!preg_match('/^[a-f0-9]{16}$/D',$operation)||
                    ($w['transaction_id']??null)!==$binding['transaction_id']||($w['target_installation_id']??null)!==$this->sourceInstallationId||($w['source_sha256']??null)!==$binding['source_sha256']||
                    ($w['source_installation_id']??null)!==($manifest['source_installation_id']??null)||($identity['restore_operation']??null)!==$operation||
                    ($identity['source_installation_id']??null)!==$w['source_installation_id']||($identity['target_installation_id']??null)!==$this->sourceInstallationId||
                    ($w['manifest_sha256']??null)!==hash('sha256',self::json($manifest))||($w['footer_sha256']??null)!==hash('sha256',self::json($footer))||
                    ($w['target_rows_sha256']??null)!==$this->restoredTableDigest($tables))
                    throw new RecoveryException('restore_commit_not_proven','نتیجه قطعی عملیات بازیابی احراز نشد.',409);
                $this->assertDisasterCommitFence();
                $media=MediaSnapshotCodec::inventory($this->observability->dataRoot(),$this->pdo,$tables);
                if($media!==($manifest['media_files']??null)||($w['media_sha256']??null)!==hash('sha256',self::json($media)))throw new RecoveryException('restore_commit_witness_media','تصاویر مقصد با شاهد بازیابی یکسان نیست.',409);
                $p=$this->freshReceiptPath();$used=$p.'.used-'.$operation;$complete=$p.'.completed-'.$operation;
                $entries=scandir(dirname($p));$pending=is_array($entries)?array_values(array_filter($entries,static fn($e)=>str_starts_with($e,basename($p).'.used-'))):null;
                if(!is_array($pending)||is_link($p)||file_exists($p)||is_link($used)||is_link($complete)||
                    (is_file($used)===is_file($complete))||($pending!==[]&&$pending!==[basename($used)])||
                    (file_exists($used)&&!is_file($used))||(file_exists($complete)&&!is_file($complete)))
                    throw new RecoveryException('restore_commit_receipt_ambiguous','شاهد فایل عملیات مبهم است.',409);
                $current=is_file($used)?$used:$complete;
                if(($w['seed_receipt_sha256']??null)!==hash_file('sha256',$current))throw new RecoveryException('restore_commit_receipt_mismatch','شاهد مقصد با عملیات ثبت‌شده یکسان نیست.',409);
                if(!$this->pdo->commit())throw new RecoveryException('restore_commit_not_proven','تأیید نهایی ممکن نشد.',409);
            }catch(Throwable $e){if($this->pdo->inTransaction())$this->pdo->rollBack();throw $e;}
            // Never replace another witness; finalization is allowed only after the positive proof.
            if($current===$used&&(file_exists($complete)||is_link($complete)||!@rename($used,$complete)))throw new RecoveryException('restore_commit_receipt_pending','نهایی‌سازی شاهد بازیابی کامل نشد.',409);
            return ['success'=>true,'commit_proven'=>true,'transaction_id'=>$binding['transaction_id'],'restore_operation'=>$operation,
                'source_sha256'=>$binding['source_sha256'],'target_installation_id'=>$this->sourceInstallationId,'media_verified'=>true,'rows_verified'=>true,'pairing_pending'=>true,'operational_ready'=>false];
        }finally{if($tmp!==null)@unlink($tmp);if(is_array($scratch)&&is_resource($scratch['lock']))fclose($scratch['lock']);if(is_resource($mediaLock))fclose($mediaLock);fclose($lock);}
    }

    private function verifyRestoreStream(string $path,array $tables): array
    {
        $in=@gzopen($path,'rb');
        if($in===false)throw new RecoveryException('backup_read_failed','خواندن پشتیبان ممکن نیست.',422);
        try{
            $first=$this->readGzJsonLine($in);
            if(($first['kind']??'')!=='manifest'||($first['value']['format']??'')!==self::FORMAT)
                throw new RecoveryException('backup_contract','مانیفست بازیابی معتبر نیست.',422);
            $source=(array)($first['value']['tables']??[]);
            if($source!==$tables)throw new RecoveryException('backup_contract','فهرست جدول‌های بازیابی تغییر کرده است.',422);
            $counts=[];$hashes=[];$active=null;$index=0;$footer=null;
            $mediaFiles=(array)($first['value']['media_files']??[]);
            $knownMedia=[];
            foreach($mediaFiles as $file){[$rel,$bytes,$sha]=MediaSnapshotCodec::entry($file);$knownMedia[$rel]=[$bytes,$sha];}
            while(!gzeof($in)){
                $line=gzgets($in);
                if($line===false)break;
                $trim=trim($line);
                if($trim==='')continue;
                try{$entry=json_decode($trim,true,64,JSON_THROW_ON_ERROR);}
                catch(\JsonException){throw new RecoveryException('backup_contract','رکورد بازیابی نامعتبر است.',422);}
                if(!is_array($entry))throw new RecoveryException('backup_contract','رکورد بازیابی نامعتبر است.',422);
                $kind=$entry['kind']??'';
                if($kind==='table'){
                    if($index>=count($tables)||($entry['name']??null)!==$tables[$index])
                        throw new RecoveryException('backup_contract','ترتیب جدول‌ها نامعتبر است.',422);
                    $active=$tables[$index++];$counts[$active]=0;$hashes[$active]=hash_init('sha256');
                    continue;
                }
                if($kind==='row'){
                    if($active===null||($entry['table']??null)!==$active||!is_array($entry['value']??null))
                        throw new RecoveryException('backup_contract','ردیف بازیابی نامعتبر است.',422);
                    if(in_array($first['value']['schema_version']??0,[2,3],true) && in_array($active,['guest_media_assets','guest_media_derivatives'],true)){
                        $row=(array)($entry['value']??[]);
                        $rel=(string)($row[$active==='guest_media_assets'?'original_relpath':'path_relpath']??'');
                        $check=$knownMedia[$rel]??null;
                        if($check===null||$check[0]!==((int)($row['byte_size']??-1))||$check[1]!==strtolower((string)($row['sha256']??'')))
                            throw new RecoveryException('backup_media_integrity','اطلاعات تصویر با فایل پشتیبان مطابقت ندارد.',422);
                    }
                    hash_update($hashes[$active],$trim."\n");$counts[$active]++;
                    continue;
                }
                if($kind==='footer'){$footer=$entry;break;}
                throw new RecoveryException('backup_contract','نوع رکورد بازیابی نامعتبر است.',422);
            }
            if($index!==count($tables)||!is_array($footer))
                throw new RecoveryException('backup_truncated','بکاپ فاقد جدول یا پایان معتبر است.',422);
            foreach($tables as $table){
                $expectedCount=$footer['table_counts'][$table]??null;
                $expectedHash=$footer['table_hashes'][$table]??null;
                if(!is_int($expectedCount)||$counts[$table]!==$expectedCount
                    ||!is_string($expectedHash)||!preg_match('/^[a-f0-9]{64}$/D',$expectedHash)
                    ||!hash_equals($expectedHash,hash_final($hashes[$table])))
                    throw new RecoveryException('backup_integrity','هش یا تعداد ردیف‌های پشتیبان ناسازگار است.',422);
            }
            // Schema 2 stores media AFTER the SQL footer, inside the same ciphertext.
            $schema=(int)($first['value']['schema_version']??0);
            if(in_array($schema,[2,3],true))MediaSnapshotCodec::consume($in,(array)($first['value']['media_files']??[]),null);
            // The stream MUST terminate after expected media; never ignore trailing records.
            while(!gzeof($in)){
                $extra=gzgets($in);
                if($extra===false)break;
                if(trim($extra)!=='')throw new RecoveryException('backup_contract','داده اضافه پس از پایان پشتیبان وجود دارد.',422);
            }
            return $footer;
        }finally{gzclose($in);}
    }

    private function businessTables(bool $disaster=false): array
    {
        $tables=array_map('strval',$this->pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN));
        $exclude=array_flip($disaster?array_diff(self::EXCLUDED_TABLES,self::DISASTER_PRINT_TABLES):self::EXCLUDED_TABLES);
        $out=[];foreach($tables as $table)if(!isset($exclude[$table]))$out[]=$table;
        sort($out,SORT_STRING);return $out;
    }

    private function assertDisasterContract(array $manifest,array $targetVersions): void
    {
        if(($manifest['schema_version']??0)!==3)return;
        $versions=(array)($manifest['schema_versions']??[]);sort($versions);sort($targetVersions);
        if(($manifest['recovery_profile']??null)!=='disaster-no-print-replay-v1'||$versions!==$targetVersions||!in_array('0098_disaster_print_archive',$versions,true)||($manifest['tables']??null)!==$this->businessTables(true)||array_diff(self::DISASTER_PRINT_TABLES,(array)$manifest['tables']))
            throw new RecoveryException('disaster_contract_incompatible','ساختار یا پوشش پشتیبان حادثه معتبر نیست.',409);
        foreach(['print_jobs','print_claim_requests'] as $table)if(!in_array('recovery_archived_at',$this->columns($table),true))throw new RecoveryException('disaster_contract_incompatible','ستون بایگانی چاپ موجود نیست.',409);
    }

    private function columns(string $table): array
    {
        $rows=$this->pdo->query('SHOW COLUMNS FROM `'.str_replace('`','``',$table).'`')->fetchAll(PDO::FETCH_ASSOC);
        return array_map(static fn(array $r):string=>(string)$r['Field'],$rows);
    }

    private function stableOrder(string $table,array $columns): string
    {
        $pk=$this->pdo->query('SHOW KEYS FROM `'.str_replace('`','``',$table).'` WHERE Key_name=\'PRIMARY\'')->fetchAll(PDO::FETCH_ASSOC);
        usort($pk,static fn(array $a,array $b):int=>(int)($a['Seq_in_index']??0)<=>(int)($b['Seq_in_index']??0));
        $order=[];foreach($pk as $row)$order[]='`'.str_replace('`','``',(string)$row['Column_name']).'`';
        if(!$order&&$columns)$order[]='`'.str_replace('`','``',$columns[0]).'`';
        return $order?implode(',',$order):'1';
    }

    private function insertRow(string $table,array $row): void
    {
        if(!$row)return;$cols=array_keys($row);$quoted=array_map(static fn(string $c):string=>'`'.str_replace('`','``',$c).'`',$cols);
        $stmt=$this->pdo->prepare('INSERT INTO `'.str_replace('`','``',$table).'`('.implode(',',$quoted).') VALUES('.implode(',',array_fill(0,count($cols),'?')).')');
        try {$stmt->execute(array_values($row));}
        catch (\PDOException $error) {
            // Redact customer and business row contents from restore errors.
            throw new RecoveryException('restore_row_conflict','بازیابی داده جدول '.$table.' کامل نشد.',409,
                ['table'=>$table,'sqlstate'=>(string)$error->getCode()]);
        }
    }

    private function freshReceiptPath(): string
    {
        return rtrim($this->observability->dataRoot(),"\\/").DIRECTORY_SEPARATOR.'recovery-fresh-seed-v1.json';
    }

    /** Internal fresh setup only. Caller must have verified the original schema and media were empty. */
    public function recordFreshSetupSeed(): void
    {
        if($this->sourceInstallationId===''||$this->pdo->inTransaction())throw new RecoveryException('fresh_seed_unavailable','ثبت شاهد نصب تازه ممکن نیست.',409);
        $path=$this->freshReceiptPath();
        $this->pdo->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        $this->pdo->beginTransaction();
        try{
            $proof=$this->seedProof(true);
            $out=@fopen($path,'xb');
            if($out===false)throw new RecoveryException('fresh_seed_unavailable','شاهد نصب تازه قابل ثبت نیست.',409);
            try{@chmod($path,0600);self::writeAll($out,self::json($proof));if(!fflush($out)||(function_exists('fsync')&&!fsync($out)))throw new RecoveryException('fresh_seed_unavailable','ذخیره شاهد نصب تازه کامل نشد.',500);}finally{fclose($out);}
            $this->pdo->commit();
        }catch(Throwable $e){if($this->pdo->inTransaction())$this->pdo->rollBack();throw $e;}
    }

    private function seedProof(bool $lock,?array $expected=null,?string $mediaRoot=null): array
    {
        $tables=array_map('strval',$this->pdo->query("SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_TYPE='BASE TABLE' ORDER BY TABLE_NAME")->fetchAll(PDO::FETCH_COLUMN));
        sort($tables,SORT_STRING);$this->assertTransactionalBackupTables($tables);
        if($expected!==null&&array_keys($expected)!==$tables)throw new RecoveryException('target_not_empty','ساختار مقصد با نصب تازه یکسان نیست.',409);
        $digests=[];
        foreach($tables as $table){
            $quoted='`'.str_replace('`','``',$table).'`';
            $limit=$expected===null?100001:((int)$expected[$table]['count']+1);
            if($limit<1||$limit>100001)throw new RecoveryException('target_not_empty','شاهد مقصد معتبر نیست.',409);
            $q=$this->pdo->query('SELECT * FROM '.$quoted.' LIMIT '.$limit.($lock?' FOR UPDATE':''));$rows=[];
            while($row=$q->fetch(PDO::FETCH_ASSOC))$rows[]=hash('sha256',self::json($row));
            $q->closeCursor();sort($rows,SORT_STRING);
            if(count($rows)>100000)throw new RecoveryException('target_not_empty','مقصد دارای اطلاعات است.',409);
            $digests[$table]=['count'=>count($rows),'sha256'=>hash('sha256',implode("\n",$rows))];
            if($expected!==null&&$digests[$table]!==$expected[$table])throw new RecoveryException('target_not_empty','داده‌های مقصد پس از نصب تغییر کرده‌اند.',409,['table'=>$table]);
        }
        return ['format'=>'sokna-fresh-seed-v1','installation_id'=>$this->sourceInstallationId,'database'=>(string)$this->pdo->query('SELECT DATABASE()')->fetchColumn(),'tables'=>$digests,'media'=>MediaSnapshotCodec::scan($mediaRoot??$this->observability->dataRoot())];
    }

    private static function legacyHasMedia(array $footer): bool
    {
        return (int)($footer['table_counts']['guest_media_assets']??0)>0
            ||(int)($footer['table_counts']['guest_media_derivatives']??0)>0;
    }

    /** Only a transaction with a known rollback and exact unchanged seed may be retried. */
    private function rearmFreshReceipt(string $used,array $proof,bool $empty=false): void
    {
        $path=$this->freshReceiptPath();
        $dest=$empty?$path.'.rolledback-'.substr($used,strlen($path.'.used-')):$path;
        if($this->pdo->inTransaction()||!is_file($used)||is_link($used)||file_exists($path)||is_link($path))return;
        try{
            $this->pdo->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
            $this->pdo->beginTransaction();
            if($this->seedProof(true,$proof['tables'])===$proof&&!file_exists($path)&&!is_link($path)&&!file_exists($dest)&&!is_link($dest)){
                // Do not overwrite a receipt or reconstruct one from user input.
                // targetProof still repeats the full proof on every subsequent attempt.
                @rename($used,$dest);
            }
            $this->pdo->commit();
        }catch(Throwable){if($this->pdo->inTransaction())try{$this->pdo->rollBack();}catch(Throwable){}}
    }

    private function targetProof(array $restoreTables,int $schema,array $sourceVersions,bool $lock=false): ?array
    {
        $path=$this->freshReceiptPath();
        $entries=@scandir(dirname($path));
        if($entries===false||array_filter($entries,static fn(string $entry):bool=>str_starts_with($entry,basename($path).'.used-'))!==[])throw new RecoveryException('restore_interrupted','نتیجه بازیابی قبلی نیازمند بررسی است. فایل‌های محافظت‌شده را حذف نکنید و بازیابی را دوباره اجرا نکنید.',409);
        if(!is_file($path)||is_link($path)){
            $this->assertEmptyTarget($lock);
            // Every table to be overwritten must also be empty, not merely known markers.
            $tables=$restoreTables;sort($tables,SORT_STRING);
            foreach($tables as $table){$q=$this->pdo->query('SELECT 1 FROM `'.str_replace('`','``',$table).'` LIMIT 1'.($lock?' FOR UPDATE':''));$has=$q->fetchColumn()!==false;$q->closeCursor();if($has)throw new RecoveryException('target_not_empty','مقصد دارای اطلاعات است.',409,['table'=>$table]);}
            if(MediaSnapshotCodec::scan($this->observability->dataRoot()))throw new RecoveryException('restore_media_not_empty','پوشه تصاویر مقصد باید خالی باشد.',409);
            return null;
        }
        try{$size=filesize($path);if($size===false||$size>4194304)throw new \RuntimeException();$proof=json_decode((string)file_get_contents($path),true,64,JSON_THROW_ON_ERROR);}catch(Throwable){throw new RecoveryException('target_not_empty','شاهد نصب تازه معتبر نیست.',409);}
        if(!is_array($proof)||($proof['format']??'')!=='sokna-fresh-seed-v1'||$this->sourceInstallationId===''||($proof['installation_id']??'')!==$this->sourceInstallationId||!is_array($proof['tables']??null)||!is_array($proof['media']??null))throw new RecoveryException('target_not_empty','شاهد نصب تازه معتبر نیست.',409);
        $targetVersions=array_map('strval',$this->pdo->query('SELECT version FROM schema_migrations ORDER BY version')->fetchAll(PDO::FETCH_COLUMN));
        sort($sourceVersions,SORT_STRING);sort($targetVersions,SORT_STRING);sort($restoreTables,SORT_STRING);
        if(!in_array($schema,[2,3],true)||$sourceVersions!==$targetVersions||$restoreTables!==$this->businessTables($schema===3))throw new RecoveryException('schema_incompatible','بازیابی روی نصب تازه دارای داده اولیه به پشتیبان کامل با ساختار یکسان نیاز دارد.',409);
        $actual=$this->seedProof($lock,$proof['tables']);
        if($actual!==$proof)throw new RecoveryException('target_not_empty','وضعیت مقصد پس از نصب تغییر کرده است.',409);
        return $proof;
    }

    /** Serialize restore and offline reconciliation on this installation. Never remove the lock file. */
    /** The same stable lock used by GuestContentService; hold before DB snapshot or restore. */
    private function acquireMediaWriteLock()
    {
        // A log/data-root override must never silently lock or snapshot a different media tree.
        if($this->configuredMediaDataRoot!==null){
            $actual=realpath($this->observability->dataRoot());$configured=realpath($this->configuredMediaDataRoot);
            if($actual===false||$configured===false||$actual!==$configured)throw new RecoveryException('media_root_mismatch','مسیر داده پشتیبان با مسیر واقعی رسانه یکسان نیست؛ عملیات انجام نشد.',409);
        }
        $path=rtrim($this->observability->dataRoot(),"\\/").DIRECTORY_SEPARATOR.'.guest-media-write.lock';
        if(is_link($path))throw new RecoveryException('media_lock_unavailable','قفل رسانه معتبر نیست.',409);
        $handle=@fopen($path,'c+b');
        if($handle===false)throw new RecoveryException('media_lock_unavailable','قفل رسانه در دسترس نیست.',409);
        if(!flock($handle,LOCK_EX|LOCK_NB)){fclose($handle);throw new RecoveryException('media_busy','عملیات دیگری روی رسانه در جریان است؛ دوباره تلاش کنید.',409);}
        return $handle;
    }

    private function acquireRecoveryLock()
    {
        $path=$this->observability->dataRoot().DIRECTORY_SEPARATOR.'recovery-operation.lock';
        if(is_link($path))throw new RecoveryException('restore_lock_unavailable','قفل بازیابی معتبر نیست.',409);
        $handle=@fopen($path,'c+b');
        if($handle===false)throw new RecoveryException('restore_lock_unavailable','قفل بازیابی در دسترس نیست.',409);
        @chmod($path,0600);
        if(!flock($handle,LOCK_EX|LOCK_NB)){fclose($handle);throw new RecoveryException('restore_transaction_busy','عملیات بازیابی دیگری در جریان است.',409);}
        return $handle;
    }

    /**
     * Explicit offline operator action for a bound interrupted seeded or empty restore.
     * The immutable original proof must match EVERY table and original image byte.
     * Never infer commit outcome from a marker. If the original database and held
     * seed match exactly, quarantine (never delete) the promoted tree before
     * restoring the original seed. Never clear an ambiguous or unbound operation.
     */
    public function reconcileInterruptedSeedOffline(): array
    {
        if(PHP_SAPI!=='cli'||$this->pdo->inTransaction())throw new RecoveryException('restore_offline_required','بررسی عملیات ناتمام فقط در حالت نگهداری مستقل مجاز است.',409);
        $lock=$this->acquireRecoveryLock();$mediaLock=null;
        try{
            $mediaLock=$this->acquireMediaWriteLock();
            $receipt=$this->freshReceiptPath();$root=dirname($receipt);
            $entries=@scandir($root);$used=[];
            if($entries!==false)foreach($entries as $entry)if(str_starts_with($entry,basename($receipt).'.used-'))$used[]=$entry;
            if($entries===false||count($used)!==1||!preg_match('/\.used-([a-f0-9]{16})$/D',$used[0],$match)||file_exists($receipt)||is_link($receipt))
                throw new RecoveryException('restore_interrupted','شاهد یکتای عملیات قابل تطبیق نیست؛ فایل‌ها را حفظ کنید.',409);
            $id=$match[1];$pending=$root.DIRECTORY_SEPARATOR.$used[0];
            if(!is_file($pending)||is_link($pending)||filesize($pending)>4194304)throw new RecoveryException('restore_interrupted','شاهد عملیات معتبر نیست.',409);
            try{$proof=json_decode((string)file_get_contents($pending),true,64,JSON_THROW_ON_ERROR);}catch(Throwable){throw new RecoveryException('restore_interrupted','شاهد عملیات قابل خواندن نیست.',409);}
            $empty=is_array($proof)&&($proof['format']??'')==='sokna-empty-restore-v1';
            if($empty){
                if(($proof['commit_distinguished']??false)!==true||($proof['tables']['settings']['count']??-1)!==0||($proof['media']??null)!==[])throw new RecoveryException('restore_interrupted','نتیجه عملیات به‌طور قطعی قابل تشخیص نیست؛ فایل‌ها محفوظ هستند.',409);
                unset($proof['commit_distinguished']);$proof['format']='sokna-fresh-seed-v1';
            }
            if(!is_array($proof)||($proof['format']??'')!=='sokna-fresh-seed-v1'||$this->sourceInstallationId===''||($proof['installation_id']??'')!==$this->sourceInstallationId||!is_array($proof['tables']??null)||!is_array($proof['media']??null)||($proof['database']??'')!==(string)$this->pdo->query('SELECT DATABASE()')->fetchColumn())
                throw new RecoveryException('restore_interrupted','هویت یا محتوای شاهد عملیات معتبر نیست.',409);
            $active=$root.DIRECTORY_SEPARATOR.'guest-media';$hold=$root.DIRECTORY_SEPARATOR.'recovery-seed-hold-'.$id;$held=$hold.DIRECTORY_SEPARATOR.'guest-media';
            $tmp=$root.DIRECTORY_SEPARATOR.'recovery-tmp';$plain=$tmp.DIRECTORY_SEPARATOR.'business-restore-'.$id.'.ndjson.gz';$stage=$tmp.DIRECTORY_SEPARATOR.'guest-media-stage-'.$id;
            $quarantine=$root.DIRECTORY_SEPARATOR.'recovery-promoted-hold-'.$id;$quarantined=$quarantine.DIRECTORY_SEPARATOR.'guest-media';
            if(is_link($root)||is_link($hold)||is_link($held)||is_link($active)||is_link($tmp)||is_link($plain)||is_link($stage)||is_link($quarantine)||is_link($quarantined))throw new RecoveryException('restore_interrupted','مسیر عملیات معتبر نیست؛ فایل‌ها محفوظ هستند.',409);
            if((file_exists($quarantine)&&!is_dir($quarantine))||(file_exists($quarantined)&&!is_dir($quarantined)))throw new RecoveryException('restore_interrupted','مسیر حفاظت تصاویر معتبر نیست؛ فایل‌ها محفوظ هستند.',409);
            $this->pdo->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');$this->pdo->beginTransaction();
            try{
                // Prove the original DB and original seed bytes BEFORE moving any tree.
                // The proof includes all tables, not only business markers. A committed
                // restore or changed seed is refused, even if its media looks plausible.
                $heldExists=is_dir($held);$activeExists=is_dir($active);
                if((file_exists($active)&&!$activeExists)||(file_exists($held)&&!$heldExists))throw new RecoveryException('restore_interrupted','وضعیت تصاویر مبهم است؛ هیچ تصویری جابه‌جا نشد.',409);
                if($empty&&$heldExists)throw new RecoveryException('restore_interrupted','شاهد تصاویر مقصد خالی با عملیات مطابقت ندارد.',409);
                $mediaRoot=$empty?$hold:($heldExists?$hold:$root);
                if($this->seedProof(true,$proof['tables'],$mediaRoot)!==$proof)throw new RecoveryException('restore_interrupted','اطلاعات مقصد با شاهد نصب تازه مطابقت ندارد.',409);
                if($activeExists&&($heldExists||($empty&&MediaSnapshotCodec::scan($root)!==[]))){
                    // A promoted tree can coexist with the original held seed after
                    // rollback. Preserve it in a separate private, operation-bound
                    // directory; never replace an existing quarantine or delete bytes.
                    if(file_exists($quarantined)||is_link($quarantined)||file_exists($stage)||is_link($stage))throw new RecoveryException('restore_interrupted','وضعیت تصاویر عملیات مبهم است؛ هیچ تصویری جابه‌جا نشد.',409);
                    $promotedProof=MediaSnapshotCodec::scan($root);
                    if(!is_dir($quarantine)&&!@mkdir($quarantine,0700))throw new RecoveryException('restore_media_rollback_failed','پوشه حفاظت تصاویر قابل ایجاد نیست.',500);
                    if(is_link($quarantine)||count(scandir($quarantine)?:['.','..','unreadable'])!==2||!@rename($active,$quarantined))throw new RecoveryException('restore_media_rollback_failed','تصاویر بازیابی‌شده به پوشه حفاظت منتقل نشدند.',500);
                    if(MediaSnapshotCodec::scan($quarantine)!==$promotedProof)throw new RecoveryException('restore_media_rollback_failed','تطبیق تصاویر حفاظت‌شده کامل نشد؛ فایل‌ها محفوظ هستند.',500);
                }
                // Re-entry after quarantine rename is safe: the exact held seed is
                // still required, and the quarantined tree is never touched.
                if($heldExists&&!@rename($held,$active))throw new RecoveryException('restore_media_rollback_failed','بازگرداندن تصاویر حفاظت‌شده ممکن نشد.',500);
                if($this->seedProof(true,$proof['tables'])!==$proof)throw new RecoveryException('restore_interrupted','تطبیق نهایی مقصد موفق نبود.',409);
                // Remove only the decrypted scratch objects bound to THIS operation.
                // Never delete the encrypted input, other temporary files or held seed.
                if(file_exists($plain)&&(!is_file($plain)||!@unlink($plain)))throw new RecoveryException('restore_cleanup_pending','پاک‌سازی فایل موقت عملیات کامل نشد.',500);
                if(file_exists($stage)){
                    if(!is_dir($stage))throw new RecoveryException('restore_cleanup_pending','مسیر موقت تصاویر معتبر نیست.',500);
                    MediaSnapshotCodec::discard($stage);
                    if(file_exists($stage)||is_link($stage))throw new RecoveryException('restore_cleanup_pending','پاک‌سازی تصاویر موقت کامل نشد.',500);
                }
                if(file_exists($receipt)||is_link($receipt))throw new RecoveryException('restore_interrupted','شاهد مقصد در حین بررسی تغییر کرد.',409);
                // This transaction contains only locking reads; no business row mutation.
                if(!$this->pdo->commit())throw new RecoveryException('restore_interrupted','تأیید نهایی قفل مقصد انجام نشد.',409);
                $destination=$empty?$receipt.'.rolledback-'.$id:$receipt;
                if(file_exists($destination)||is_link($destination)||!@rename($pending,$destination))throw new RecoveryException('restore_interrupted','ثبت نتیجه بررسی عملیات کامل نشد.',409);
                return ['reconciled'=>true,'target_matches_original_seed'=>!$empty,'target_matches_original_empty'=>$empty,'media_restored'=>$heldExists,'promoted_media_preserved'=>is_dir($quarantined),'retry_requires_new_confirmation'=>true];
            }catch(Throwable $e){if($this->pdo->inTransaction())$this->pdo->rollBack();throw $e;}
        }finally{if(is_resource($mediaLock))fclose($mediaLock);fclose($lock);}
    }

    /** Never delete the seed images. Keep them in a private, distinct directory even on success. */
    private function holdSeedMedia(array $expected,string $operation): ?string
    {
        $root=$this->observability->dataRoot();$target=$root.DIRECTORY_SEPARATOR.'guest-media';
        if(!file_exists($target)&&!is_link($target)){if($expected!==[])throw new RecoveryException('target_changed','تصاویر مقصد تغییر کرده‌اند.',409);return null;}
        if(is_link($target)||!is_dir($target))throw new RecoveryException('target_changed','پوشه تصاویر مقصد معتبر نیست.',409);
        $hold=$root.DIRECTORY_SEPARATOR.'recovery-seed-hold-'.$operation;
        if(!@mkdir($hold,0700)||!@rename($target,$hold.DIRECTORY_SEPARATOR.'guest-media'))throw new RecoveryException('restore_media_write','حفاظت تصاویر اولیه ممکن نشد.',500);
        try{if(MediaSnapshotCodec::scan($hold)!==$expected)throw new RecoveryException('target_changed','تصاویر مقصد حین بازیابی تغییر کرده‌اند؛ فایل‌ها محفوظ هستند.',409);}
        catch(Throwable $e){if(!file_exists($target)&&!is_link($target))@rename($hold.DIRECTORY_SEPARATOR.'guest-media',$target);throw $e;}
        return $hold;
    }

    private function assertEmptyTarget(bool $lock=false): void
    {
        $markers=self::EMPTY_TARGET_MARKERS;sort($markers,SORT_STRING);
        if($lock){
            if(!$this->pdo->inTransaction())throw new RecoveryException('restore_transaction_busy','قفل بازیابی نیازمند تراکنش مستقل است.',409);
            $existing=array_values(array_filter($markers,fn(string $table):bool=>$this->tableExists($table)));
            $this->assertTransactionalBackupTables($existing);
        }
        foreach($markers as $table){
            if(!$this->tableExists($table))continue;
            $q=$this->pdo->query($lock?'SELECT 1 FROM `'.$table.'` LIMIT 1 FOR UPDATE':'SELECT 1 FROM `'.$table.'` LIMIT 1');
            $nonempty=$q->fetchColumn()!==false;$q->closeCursor();
            if($nonempty)
                throw new RecoveryException('target_not_empty','بازیابی فقط روی نصب خالی مجاز است.',409,['table'=>$table]);
        }
    }

    private function tableExists(string $table): bool
    {
        $stmt=$this->pdo->prepare('SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? LIMIT 1');$stmt->execute([$table]);return $stmt->fetchColumn()!==false;
    }

    private function readManifest(string $path): array
    {
        $gz=@gzopen($path,'rb');if($gz===false)throw new RecoveryException('backup_read_failed','محتوای پشتیبان قابل خواندن نیست.',422);
        try{$line=$this->readGzJsonLine($gz);}finally{gzclose($gz);}
        $manifest=is_array($line['value']??null)?$line['value']:[];
        if(($line['kind']??'')!=='manifest'||($manifest['format']??'')!==self::FORMAT)throw new RecoveryException('backup_contract','فرمت پشتیبان پشتیبانی نمی‌شود.',422);
        return $manifest;
    }

    private function encryptFile(string $source,string $destination,string $passphrase): void
    {
        $salt=random_bytes(SODIUM_CRYPTO_PWHASH_SALTBYTES);$ops=SODIUM_CRYPTO_PWHASH_OPSLIMIT_MODERATE;$mem=SODIUM_CRYPTO_PWHASH_MEMLIMIT_MODERATE;
        $key=sodium_crypto_pwhash(SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_KEYBYTES,$passphrase,$salt,$ops,$mem,SODIUM_CRYPTO_PWHASH_ALG_ARGON2ID13);
        [$state,$header]=sodium_crypto_secretstream_xchacha20poly1305_init_push($key);sodium_memzero($key);
        $meta=self::json(['format'=>'sokna-skb1','kdf'=>'argon2id13','salt'=>base64_encode($salt),'opslimit'=>$ops,'memlimit'=>$mem]);
        // Publish only a fully written ciphertext; never expose a partial .skbf.
        $partial=$destination.'.'.bin2hex(random_bytes(8)).'.part';
        $in=null;$out=null;
        try{
            $in=fopen($source,'rb');$out=fopen($partial,'xb');
            if(!$in||!$out)throw new RecoveryException('backup_write_failed','فایل پشتیبان قابل ایجاد نیست.',500);
            @chmod($partial,0600);
            self::writeAll($out,self::MAGIC);self::writeAll($out,strlen($meta)."\n");self::writeAll($out,$meta);self::writeAll($out,$header);
            $remaining=filesize($source);
            if($remaining===false||$remaining<1)throw new RecoveryException('backup_read_failed','فایل موقت قابل خواندن نیست.',500);
            while($remaining>0){$plain=fread($in,min(self::CHUNK,$remaining));if($plain===false||$plain==='')throw new RecoveryException('backup_read_failed','فایل موقت قابل خواندن نیست.',500);$remaining-=strlen($plain);$tag=$remaining===0?SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL:SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_MESSAGE;$cipher=sodium_crypto_secretstream_xchacha20poly1305_push($state,$plain,'',$tag);self::writeAll($out,pack('N',strlen($cipher)));self::writeAll($out,$cipher);}
            if(!fflush($out)||(function_exists('fsync')&&!fsync($out)))throw new RecoveryException('backup_write_failed','ذخیره پشتیبان کامل نشد.',500);
            fclose($out);$out=null;
            if(!rename($partial,$destination))throw new RecoveryException('backup_write_failed','انتشار فایل پشتیبان کامل نشد.',500);
        }finally{if(is_resource($in))fclose($in);if(is_resource($out))fclose($out);if(is_file($partial))@unlink($partial);}
    }

    private static function writeAll($stream,string $bytes): void
    {
        $offset=0;$length=strlen($bytes);
        while($offset<$length){$n=fwrite($stream,substr($bytes,$offset));if($n===false||$n===0)throw new RecoveryException('backup_write_failed','نوشتن فایل پشتیبان کامل نشد.',500);$offset+=$n;}
    }

    private function decryptFile(string $source,string $destination,string $passphrase): string
    {
        $in=fopen($source,'rb');if(!$in)throw new RecoveryException('backup_missing','فایل پشتیبان قابل خواندن نیست.',404);
        $out=null;$created=false;$inputHash=hash_init('sha256');
        try{
            $magic=fread($in,strlen(self::MAGIC));if($magic!==self::MAGIC)throw new RecoveryException('backup_contract','فرمت فایل پشتیبان معتبر نیست.',422);
            hash_update($inputHash,$magic);
            $lenLine=fgets($in);if(!is_string($lenLine))throw new RecoveryException('backup_truncated','پشتیبان ناقص است.',422);hash_update($inputHash,$lenLine);$len=(int)trim($lenLine);if($len<20||$len>4096)throw new RecoveryException('backup_contract','هدر فایل پشتیبان معتبر نیست.',422);
            $metaBytes=fread($in,$len);if(!is_string($metaBytes)||strlen($metaBytes)!==$len)throw new RecoveryException('backup_truncated','پشتیبان ناقص است.',422);hash_update($inputHash,$metaBytes);
            $meta=json_decode($metaBytes,true,32,JSON_THROW_ON_ERROR);$salt=base64_decode((string)($meta['salt']??''),true);
            if(($meta['format']??'')!=='sokna-skb1'||($meta['kdf']??'')!=='argon2id13'||!is_string($salt)||strlen($salt)!==SODIUM_CRYPTO_PWHASH_SALTBYTES)throw new RecoveryException('backup_contract','هدر امنیتی پشتیبان معتبر نیست.',422);
            $header=fread($in,SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_HEADERBYTES);if(strlen($header)!==SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_HEADERBYTES)throw new RecoveryException('backup_truncated','پشتیبان ناقص است.',422);
            hash_update($inputHash,$header);
            $ops=$meta['opslimit']??null;$mem=$meta['memlimit']??null;if(!is_int($ops)||!is_int($mem)||$ops<1||$mem<8192||$ops>SODIUM_CRYPTO_PWHASH_OPSLIMIT_MODERATE||$mem>SODIUM_CRYPTO_PWHASH_MEMLIMIT_MODERATE)throw new RecoveryException('backup_contract','پارامتر امنیتی پشتیبان معتبر نیست.',422);
            $key=sodium_crypto_pwhash(SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_KEYBYTES,$passphrase,$salt,$ops,$mem,SODIUM_CRYPTO_PWHASH_ALG_ARGON2ID13);
            $state=sodium_crypto_secretstream_xchacha20poly1305_init_pull($header,$key);sodium_memzero($key);$out=fopen($destination,'xb');if(!$out)throw new RecoveryException('backup_write_failed','فایل موقت بازیابی قابل ایجاد نیست.',500);$created=true;@chmod($destination,0600);
            $final=false;
            while(!feof($in)){$sizeRaw=fread($in,4);if($sizeRaw==='')break;if(strlen($sizeRaw)!==4)throw new RecoveryException('backup_truncated','پشتیبان ناقص است.',422);$size=unpack('N',$sizeRaw)[1];hash_update($inputHash,$sizeRaw);if($size<1||$size>self::CHUNK+256)throw new RecoveryException('backup_contract','اندازه فریم پشتیبان معتبر نیست.',422);$cipher='';while(strlen($cipher)<$size){$part=fread($in,$size-strlen($cipher));if($part===false||$part==='')throw new RecoveryException('backup_truncated','پشتیبان ناقص است.',422);$cipher.=$part;}hash_update($inputHash,$cipher);$pulled=sodium_crypto_secretstream_xchacha20poly1305_pull($state,$cipher);if($pulled===false)throw new RecoveryException('backup_auth_failed','رمز نادرست است یا فایل پشتیبان دست‌کاری شده است.',422);[$plain,$tag]=$pulled;if($final)throw new RecoveryException('backup_trailing_data','پس از فریم پایانی داده اضافی وجود دارد.',422);self::writeAll($out,$plain);if($tag===SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL)$final=true;}
            if(!$final)throw new RecoveryException('backup_truncated','فریم پایانی پشتیبان وجود ندارد.',422);
            return hash_final($inputHash);
        }catch(RecoveryException $e){if(is_resource($out))fclose($out);if($created)@unlink($destination);throw $e;}catch(Throwable $e){if(is_resource($out))fclose($out);if($created)@unlink($destination);throw new RecoveryException('backup_auth_failed','رمز نادرست است یا فایل پشتیبان معتبر نیست.',422);}
        finally{if(is_resource($in))fclose($in);if(is_resource($out))fclose($out);}
    }

    private function safeDestination(string $path): string
    {
        $path=trim($path);if($path===''||str_contains($path,"\0"))throw new RecoveryException('invalid_path','مسیر فایل پشتیبان معتبر نیست.',422);
        $dir=dirname($path);if(!is_dir($dir)&&!@mkdir($dir,0700,true)&&!is_dir($dir))throw new RecoveryException('backup_write_failed','پوشه پشتیبان قابل ایجاد نیست.',500);
        return $path;
    }

    /** Dedicated, versioned scratch namespace for pre-mutation operations only.
     * Never sweep recovery-tmp, restore journals, or user backup destinations.
     * After a killed process, the next holder of the stable lock removes only
     * abandoned scratch files in this namespace. This is not secure erase.
     */
    private function acquireReadScratch(string $externalPath): array
    {
        $root=realpath($this->observability->dataRoot());
        if($root===false||!is_dir($root))throw new RecoveryException('temp_unavailable','فضای موقت پشتیبان آماده نیست.',500);
        $dir=$root.DIRECTORY_SEPARATOR.'recovery-read-scratch-v1';
        if(is_link($dir)||(!is_dir($dir)&&!@mkdir($dir,0700)&&!is_dir($dir)))throw new RecoveryException('temp_unavailable','فضای موقت پشتیبان آماده نیست.',500);
        $canonical=static function(string $p):string{$p=rtrim(str_replace('\\','/',$p),'/');return PHP_OS_FAMILY==='Windows'?strtolower($p):$p;};
        $actual=realpath($dir);
        if($actual===false||$canonical($actual)!==$canonical($dir)||is_link($dir))throw new RecoveryException('temp_unavailable','مسیر موقت پشتیبان معتبر نیست.',500);
        if(PHP_OS_FAMILY!=='Windows'&&((fileperms($dir)&0077)!==0))throw new RecoveryException('temp_unavailable','مجوز فضای موقت پشتیبان معتبر نیست.',500);
        $external=realpath($externalPath);
        if($external===false){$parent=realpath(dirname($externalPath));if($parent!==false)$external=$parent.DIRECTORY_SEPARATOR.basename($externalPath);}
        if($external!==false&&($canonical($external)===$canonical($dir)||str_starts_with($canonical($external),$canonical($dir).'/')))throw new RecoveryException('invalid_path','مسیر موقت داخلی برای فایل پشتیبان مجاز نیست.',422);
        $lockPath=$dir.DIRECTORY_SEPARATOR.'.scratch.lock';
        if(is_link($lockPath)||(file_exists($lockPath)&&!is_file($lockPath)))throw new RecoveryException('temp_unavailable','قفل فضای موقت معتبر نیست.',500);
        $lock=@fopen($lockPath,'c+b');
        if(!$lock)throw new RecoveryException('temp_unavailable','قفل فضای موقت در دسترس نیست.',500);
        try{
            if(!flock($lock,LOCK_EX|LOCK_NB))throw new RecoveryException('backup_scratch_busy','عملیات دیگری روی پشتیبان در جریان است.',409);
            clearstatcache(true,$lockPath);
            $ls=@lstat($lockPath);$fs=fstat($lock);
            if(is_link($lockPath)||!is_array($ls)||!is_array($fs)||$ls['ino']!==$fs['ino']||$ls['dev']!==$fs['dev']||$ls['nlink']!==1)throw new RecoveryException('temp_unavailable','قفل فضای موقت معتبر نیست.',500);
            @chmod($lockPath,0600);
            $entries=@scandir($dir);
            if($entries===false)throw new RecoveryException('temp_unavailable','فضای موقت قابل بررسی نیست.',500);
            // Validate every candidate before removing anything. Never follow links.
            $orphans=[];
            foreach($entries as $entry){
                if(!preg_match('/^business-(?:backup|inspect)-[a-f0-9]{32}\.ndjson\.gz$/D',$entry))continue;
                $file=$dir.DIRECTORY_SEPARATOR.$entry;$st=@lstat($file);
                if(!is_array($st)||is_link($file)||!is_file($file)||$st['nlink']!==1||$canonical((string)realpath($file))!==$canonical($file))throw new RecoveryException('backup_scratch_cleanup_pending','فایل موقت نامعتبر است؛ نیازمند بررسی.',409);
                $orphans[]=$file;
            }
            foreach($orphans as $file)if(!@unlink($file))throw new RecoveryException('backup_scratch_cleanup_pending','پاک‌سازی فایل موقت کامل نشد.',500);
            return ['dir'=>$dir,'lock'=>$lock];
        }catch(Throwable $e){fclose($lock);throw $e;}
    }

    private function tempPath(string $prefix,string $suffix): string
    {
        $dir=$this->observability->dataRoot().DIRECTORY_SEPARATOR.'recovery-tmp';if(!is_dir($dir)&&!@mkdir($dir,0700,true)&&!is_dir($dir))throw new RecoveryException('temp_unavailable','فضای موقت بازیابی آماده نیست.',500);
        return $dir.DIRECTORY_SEPARATOR.$prefix.'-'.bin2hex(random_bytes(8)).$suffix;
    }

    private function readGzJsonLine($gz): array
    {
        $raw=gzgets($gz);if($raw===false)throw new RecoveryException('backup_truncated','پشتیبان ناقص است.',422);$decoded=json_decode(trim($raw),true,64,JSON_THROW_ON_ERROR);if(!is_array($decoded))throw new RecoveryException('backup_contract','رکورد پشتیبان معتبر نیست.',422);return $decoded;
    }
    private function gzLine($gz,array $value): void{$this->gzRawLine($gz,self::json($value));}
    private function gzRawLine($gz,string $json): void{if(gzwrite($gz,$json."\n")!==strlen($json)+1)throw new RecoveryException('backup_write_failed','نوشتن پشتیبان کامل نشد.',500);}
    private static function json(array $value): string{return json_encode($value,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_PRESERVE_ZERO_FRACTION|JSON_THROW_ON_ERROR);}
    private static function validatePassphrase(string $passphrase): void{if(strlen($passphrase)<12||strlen($passphrase)>1024)throw new RecoveryException('weak_passphrase','رمز بازیابی باید حداقل ۱۲ کاراکتر باشد.',422);}
    private static function requireSodium(): void{if(!function_exists('sodium_crypto_secretstream_xchacha20poly1305_init_push'))throw new RecoveryException('sodium_unavailable','رمزنگاری امن پشتیبان روی این PHP فعال نیست.',500);}
}

/**
 * Source-of-truth private guest-media snapshot. This is intentionally embedded
 * in the SKBF ciphertext: a detached image ZIP would not travel with the
 * existing recovery download and remote backup vault.
 *
 * Guardrails: no links, no absolute/traversal paths, finite sizes, exact bytes
 * and SHA-256 on both export and restore, empty destination only. This code is
 * staged QA until the MariaDB/Windows backup and recovery gate passes.
 */
final class MediaSnapshotCodec
{
    private const CHUNK=131072;
    private const MAX_FILES=20000;
    private const MAX_BYTES=8589934592; // 8 GiB, fail closed rather than exceed backup budget

    public static function inventory(string $dataRoot,PDO $pdo,array $tables): array
    {
        $files=self::scan($dataRoot);
        if(in_array('guest_media_assets',$tables,true)){
            $expected=$pdo->query('SELECT original_relpath media_path,sha256,byte_size FROM guest_media_assets '
                .'UNION ALL SELECT path_relpath media_path,sha256,byte_size FROM guest_media_derivatives')->fetchAll(PDO::FETCH_ASSOC);
            $known=[];foreach($files as $f)$known[$f['path']]=$f;
            foreach($expected as $row){
                $path=(string)($row['media_path']??'');$sha=strtolower((string)($row['sha256']??''));$size=(int)($row['byte_size']??-1);
                if(!isset($known[$path])||$known[$path]['sha256']!==$sha||$known[$path]['bytes']!==$size)
                    throw new RecoveryException('backup_media_incomplete','تصویر ثبت‌شده در کاتالوگ ناقص است؛ پشتیبان کامل ساخته نشد.',409,['media_path'=>$path]);
            }
        }
        return $files;
    }

    public static function scan(string $dataRoot): array
    {
        $root=rtrim($dataRoot,"\\/").DIRECTORY_SEPARATOR.'guest-media';
        if(!file_exists($root))return [];
        if(is_link($root)||!is_dir($root)||!is_readable($root))throw new RecoveryException('backup_media_unavailable','پوشه تصاویر خصوصی معتبر نیست.',409);
        $files=[];$total=0;
        $iterator=new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root,\FilesystemIterator::SKIP_DOTS));
        foreach($iterator as $entry){
            if($entry->isLink()||!$entry->isFile()||!$entry->isReadable())
                throw new RecoveryException('backup_media_link','فایل یا پیوند ناامن در تصاویر خصوصی وجود دارد.',409);
            $rel=substr($entry->getPathname(),strlen($root)+1);$rel=str_replace('\\','/',$rel);
            self::validatePath($rel);
            $size=$entry->getSize();$total+=$size;
            if($size<0||$total>self::MAX_BYTES||count($files)>=self::MAX_FILES)
                throw new RecoveryException('backup_media_limit','حجم یا تعداد فایل‌های تصویری از حد ایمن پشتیبان بیشتر است.',409);
            $sha=hash_file('sha256',$entry->getPathname());
            if(!is_string($sha))throw new RecoveryException('backup_media_unreadable','هش تصویر قابل خواندن نیست.',409);
            $files[]=['path'=>$rel,'bytes'=>$size,'sha256'=>$sha];
        }
        usort($files,static fn(array $a,array $b):int=>strcmp($a['path'],$b['path']));
        return $files;
    }

    public static function write($gz,array $files,string $dataRoot): void
    {
        $root=rtrim($dataRoot,"\\/").DIRECTORY_SEPARATOR.'guest-media';
        foreach($files as $f){
            [$rel,$size,$expected]=self::validatedEntry($f);
            $path=$root.DIRECTORY_SEPARATOR.str_replace('/',DIRECTORY_SEPARATOR,$rel);
            if(is_link($path)||!is_file($path))throw new RecoveryException('backup_media_changed','تصویر هنگام پشتیبان‌گیری حذف یا تغییر کرد.',409);
            self::line($gz,['kind'=>'media_file','path'=>$rel,'bytes'=>$size,'sha256'=>$expected]);
            $in=@fopen($path,'rb');if($in===false)throw new RecoveryException('backup_media_unreadable','تصویر قابل خواندن نیست.',409);
            try{
                $ctx=hash_init('sha256');$offset=0;
                while($offset<$size){
                    $binary=fread($in,min(self::CHUNK,$size-$offset));
                    if(!is_string($binary)||$binary==='')throw new RecoveryException('backup_media_changed','تصویر حین پشتیبان‌گیری کوتاه شد.',409);
                    hash_update($ctx,$binary);
                    self::line($gz,['kind'=>'media_chunk','path'=>$rel,'offset'=>$offset,'data'=>base64_encode($binary)]);
                    $offset+=strlen($binary);
                }
                if(fread($in,1)!==''||!hash_equals($expected,hash_final($ctx)))
                    throw new RecoveryException('backup_media_changed','تصویر حین پشتیبان‌گیری تغییر کرد.',409);
            }finally{fclose($in);}
            self::line($gz,['kind'=>'media_end','path'=>$rel]);
        }
    }

    public static function stage(string $gzipPath,array $files,string $dataRoot,bool $verifiedSeed=false,?string $operation=null): ?string
    {
        if(!$files&&!$verifiedSeed)return null;
        $target=rtrim($dataRoot,"\\/").DIRECTORY_SEPARATOR.'guest-media';
        if(is_link($target)||(!$verifiedSeed&&is_dir($target)&&self::nonEmpty($target))||file_exists($target)&&!is_dir($target))
            throw new RecoveryException('restore_media_not_empty','پوشه تصاویر مقصد باید خالی باشد.',409);
        $tmp=rtrim($dataRoot,"\\/").DIRECTORY_SEPARATOR.'recovery-tmp';
        if(!is_dir($tmp)&&!@mkdir($tmp,0700,true)&&!is_dir($tmp))
            throw new RecoveryException('temp_unavailable','فضای موقت تصاویر آماده نیست.',500);
        if($operation!==null&&!preg_match('/^[a-f0-9]{16}$/D',$operation))throw new RecoveryException('restore_operation_invalid','شناسه عملیات بازیابی معتبر نیست.',500);
        $stage=$tmp.DIRECTORY_SEPARATOR.'guest-media-stage-'.($operation??bin2hex(random_bytes(10)));
        if(!@mkdir($stage,0700))throw new RecoveryException('temp_unavailable','فضای موقت تصاویر قابل ایجاد نیست.',500);
        $gz=@gzopen($gzipPath,'rb');if($gz===false){self::discard($stage);throw new RecoveryException('backup_read_failed','پشتیبان قابل خواندن نیست.',422);}
        try{
            while(!gzeof($gz)){
                $raw=gzgets($gz);
                if($raw===false)break;
                try{$line=json_decode($raw,true,64,JSON_THROW_ON_ERROR);}catch(\JsonException){throw new RecoveryException('backup_contract','رکورد داده پیش از تصاویر نامعتبر است.',422);}
                if(is_array($line)&&($line['kind']??'')==='footer')break;
            }
            self::consume($gz,$files,$stage);
            while(!gzeof($gz)){if(trim((string)gzgets($gz))!=='')throw new RecoveryException('backup_contract','رکورد اضافی در تصاویر وجود دارد.',422);}
        }catch(Throwable $e){self::discard($stage);throw $e;}
        finally{gzclose($gz);}
        return $stage;
    }

    public static function consume($gz,array $files,?string $stage): void
    {
        if(count($files)>self::MAX_FILES)throw new RecoveryException('backup_media_limit','تعداد فایل‌های تصاویر معتبر نیست.',422);
        $total=0;$seen=[];
        foreach($files as $f){
            [$rel,$size,$expected]=self::validatedEntry($f);
            $total+=$size;if($total>self::MAX_BYTES||isset($seen[$rel]))throw new RecoveryException('backup_media_limit','فهرست تصاویر نامعتبر است.',422);
            $seen[$rel]=true;
            $head=self::read($gz);
            if(($head['kind']??'')!=='media_file'||($head['path']??null)!==$rel||($head['bytes']??null)!==$size||($head['sha256']??null)!==$expected)
                throw new RecoveryException('backup_media_contract','سربرگ تصویر در پشتیبان معتبر نیست.',422);
            $out=null;
            if($stage!==null){
                $path=$stage.DIRECTORY_SEPARATOR.str_replace('/',DIRECTORY_SEPARATOR,$rel);$dir=dirname($path);
                if(!is_dir($dir)&&!@mkdir($dir,0700,true)&&!is_dir($dir))throw new RecoveryException('restore_media_write','پوشه تصویر قابل ایجاد نیست.',500);
                $out=@fopen($path,'xb');if($out===false)throw new RecoveryException('restore_media_write','تصویر قابل بازگردانی نیست.',500);
            }
            try{
                $ctx=hash_init('sha256');$offset=0;
                while($offset<$size){
                    $chunk=self::read($gz);$b64=$chunk['data']??null;
                    if(($chunk['kind']??'')!=='media_chunk'||($chunk['path']??null)!==$rel||($chunk['offset']??null)!==$offset||!is_string($b64)||strlen($b64)>self::CHUNK*2)
                        throw new RecoveryException('backup_media_contract','ترتیب دادهٔ تصویر معتبر نیست.',422);
                    $binary=base64_decode($b64,true);
                    if(!is_string($binary)||$binary===''||strlen($binary)>self::CHUNK||$offset+strlen($binary)>$size)
                        throw new RecoveryException('backup_media_contract','دادهٔ تصویر آسیب دیده است.',422);
                    hash_update($ctx,$binary);
                    if($out!==null&&fwrite($out,$binary)!==strlen($binary))throw new RecoveryException('restore_media_write','نوشتن تصویر کامل نشد.',500);
                    $offset+=strlen($binary);
                }
                if(!hash_equals($expected,hash_final($ctx)))throw new RecoveryException('backup_media_integrity','هش تصویر بازیابی مطابقت ندارد.',422);
            }finally{if(is_resource($out))fclose($out);}
            $end=self::read($gz);
            if(($end['kind']??'')!=='media_end'||($end['path']??null)!==$rel)
                throw new RecoveryException('backup_media_contract','پایان تصویر معتبر نیست.',422);
        }
    }

    public static function promote(string $stage,string $dataRoot): void
    {
        $target=rtrim($dataRoot,"\\/").DIRECTORY_SEPARATOR.'guest-media';
        if(is_link($target)||file_exists($target)&&(!is_dir($target)||self::nonEmpty($target)))
            throw new RecoveryException('restore_media_not_empty','پوشه تصاویر مقصد خالی نیست.',409);
        if(is_dir($target)&&!@rmdir($target))throw new RecoveryException('restore_media_write','پوشه مقصد قابل جابه‌جایی نیست.',500);
        if(!@rename($stage,$target))throw new RecoveryException('restore_media_write','انتقال تصاویر بازیابی‌شده موفق نشد.',500);
    }

    public static function retract(string $dataRoot,string $stage): void
    {
        $target=rtrim($dataRoot,"\\/").DIRECTORY_SEPARATOR.'guest-media';
        if(!str_starts_with(basename($stage),'guest-media-stage-')||is_link($target)||!is_dir($target)||file_exists($stage)||!@rename($target,$stage))
            throw new RecoveryException('restore_media_rollback_failed','بازگرداندن تصاویر پس از شکست تراکنش کامل نشد؛ نیازمند بازیابی دستی است.',500);
    }

    public static function discard(?string $stage): void
    {
        if($stage===null||!is_dir($stage)||!str_starts_with(basename($stage),'guest-media-stage-'))return;
        $it=new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($stage,\FilesystemIterator::SKIP_DOTS),\RecursiveIteratorIterator::CHILD_FIRST);
        foreach($it as $entry){$p=$entry->getPathname();if($entry->isDir()&&!$entry->isLink())@rmdir($p);else @unlink($p);}
        @rmdir($stage);
    }

    public static function entry(array $entry): array{return self::validatedEntry($entry);}

    private static function validatedEntry(array $entry): array
    {
        $path=$entry['path']??null;$size=$entry['bytes']??null;$sha=$entry['sha256']??null;
        if(!is_string($path)||!is_int($size)||$size<0||$size>self::MAX_BYTES||!is_string($sha)||!preg_match('/^[a-f0-9]{64}$/D',$sha))
            throw new RecoveryException('backup_media_contract','فهرست تصاویر نامعتبر است.',422);
        self::validatePath($path);return [$path,$size,$sha];
    }

    private static function validatePath(string $path): void
    {
        if(strlen($path)<1||strlen($path)>1000||!preg_match('/^[A-Za-z0-9._-]+(?:\/[A-Za-z0-9._-]+)*$/D',$path)
            ||preg_match('/(^|\/)\.{1,2}(\/|$)/D',$path))
            throw new RecoveryException('backup_media_path','مسیر تصویر غیرمجاز است.',422);
    }

    private static function nonEmpty(string $dir): bool
    {
        $h=@opendir($dir);if($h===false)throw new RecoveryException('restore_media_unavailable','پوشه مقصد قابل بررسی نیست.',409);
        try{while(($f=readdir($h))!==false){if($f!=='.'&&$f!=='..')return true;}}finally{closedir($h);}
        return false;
    }

    private static function read($gz): array
    {
        $line=gzgets($gz,self::CHUNK*3);
        if($line===false||!str_ends_with($line,"\n"))throw new RecoveryException('backup_truncated','رکورد تصویر ناقص است.',422);
        try{$x=json_decode($line,true,32,JSON_THROW_ON_ERROR);}catch(\JsonException){throw new RecoveryException('backup_media_contract','رکورد تصویر نامعتبر است.',422);}
        if(!is_array($x))throw new RecoveryException('backup_media_contract','رکورد تصویر نامعتبر است.',422);
        return $x;
    }

    private static function line($gz,array $entry): void
    {
        $json=json_encode($entry,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR);
        if(gzwrite($gz,$json."\n")!==strlen($json)+1)throw new RecoveryException('backup_write_failed','نوشتن تصویر کامل نشد.',500);
    }
}
