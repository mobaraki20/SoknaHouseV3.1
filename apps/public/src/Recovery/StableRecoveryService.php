<?php
declare(strict_types=1);

namespace Sokna\PublicEdge\Recovery;

use RuntimeException;
use Throwable;
use RecursiveIteratorIterator;
use RecursiveDirectoryIterator;
use FilesystemIterator;
use ZipArchive;

/**
 * Stable, DB-independent recovery owner for the Public Edge routine updater.
 *
 * This class deliberately does not depend on Bootstrap, Database, the normal
 * front controller, or src/Emergency/PublicUpdateService.php. It is installed
 * independently of the active product; a complete successor can replace
 * this implementation using its existing pinned pre-image and fixed entry.
 */
final class StableRecoveryService
{
    private const ROUTINE_STATE_FORMAT='sokna-public-routine-update-state-v2';
    private const ROUTINE_RECOVERY_V2='sokna-public-routine-recovery-v2';
    private const ROUTINE_RECOVERY_V3='sokna-public-routine-recovery-v3-differential';
    private const EMERGENCY_RECOVERY_V1='sokna-public-recovery-point-v1';
    private const OLD_STABLE_PREFIXES=['emergency.php','src/Emergency/','resources/update-trust-v1.json'];
    private array $reservedPaths=[];
    private array $ownerReplacementPaths=[];
    private const RECOVERY_SERVICE='src/Recovery/StableRecoveryService.php';
    private const RECOVERY_OWNER_PREFIXES=['recovery.php','src/Recovery/'];

    public function __construct(
        private readonly string $componentRoot,
        private readonly string $storageRoot,
    ){}

    public function snapshot(): array
    {
        $state=$this->readJson($this->routineRoot().'/state.json');
        $journal=is_array($state['activation_journal']??null)?$state['activation_journal']:null;
        $pending=is_array($state['pending_verification']??null)?$state['pending_verification']:null;
        return [
            'format'=>'sokna-stable-recovery-snapshot-v1',
            'generated_at'=>gmdate('c'),
            'current_version'=>$this->currentVersion(),
            'routine_state'=>$this->redactState($state),
            'maintenance_locked'=>is_file($this->maintenanceLockPath()),
            'maintenance'=>$this->redactState($this->readJson($this->maintenanceLockPath())),
            'activation_journal'=>$this->redactState($journal??[]),
            'pending_verification'=>$this->redactState($pending??[]),
            'recommended_recovery_id'=>$this->recommendedRecoveryId($state),
            'recoveries'=>$this->recoveryCatalog(),
            'critical_files'=>$this->criticalFiles(),
        ];
    }

    public function diagnostics(): array
    {
        $snap=$this->snapshot();
        $snap['storage_root']=$this->storageRoot;
        $snap['component_root']=$this->componentRoot;
        $snap['php_version']=PHP_VERSION;
        $snap['sapi']=PHP_SAPI;
        $snap['free_space_bytes']=@disk_free_space($this->storageRoot)?:null;
        return $snap;
    }

    /** @return array<string,mixed> */
    public function recover(string $selector='',string $actor='stable-recovery',$entryLease=null): array
    {
        // The independent entrypoint must coordinate with the same OS lock as Routine.
        $path=rtrim($this->storageRoot,"\\/").'/public-update-lifecycle.lock';
        $this->mkdir(dirname($path),0700);
        if(is_resource($entryLease)){
            clearstatcache(true,$path);$a=@lstat($path);$b=fstat($entryLease);
            if(!$a||!$b||($a['mode']&0170000)!==0100000||$a['nlink']!==1||$a['ino']!==$b['ino']||$a['dev']!==$b['dev']||!flock($entryLease,LOCK_EX|LOCK_NB))throw new RuntimeException('Independent entry lifecycle lease mismatch.');
            return $this->recoverUnderLock($selector,$actor);
        }
        $handle=@fopen($path,'c+');
        if(!is_resource($handle))throw new RuntimeException('Shared Public lifecycle lock unavailable.');
        try{
            if(!@flock($handle,LOCK_EX|LOCK_NB))throw new RuntimeException('Another Public update is active.');
            return $this->recoverUnderLock($selector,$actor);
        }finally{@flock($handle,LOCK_UN);fclose($handle);}
    }

    private function recoverUnderLock(string $selector,string $actor): array
    {
        [$owner,$id]=$this->resolveRecoverySelector($selector);
        // A crash after the state commit but before the fence removal must not
        // turn an already completed recovery into an unrecoverable idle state.
        $finished=$this->finishCommittedRecovery($owner,$id);
        if($finished!==null)return $finished;
        $manifest=$this->assertPreDatabaseRecovery($owner,$id);
        $from=(string)$this->readJson($this->routineRoot().'/state.json')['activation_journal']['version'];
        $identity=$this->completionIdentity($manifest);
        $marker=$this->readJson($this->maintenanceLockPath());
        if(($marker['owner']??null)==='stable-recovery-v1'&&(($marker['format']??null)!=='sokna-public-update-lock-v2'||($marker['recovery_identity']??null)!==$identity))throw new RuntimeException('Interrupted recovery identity disagrees with durable manifest.');
        $this->writeJson($this->maintenanceLockPath(),[
            'format'=>'sokna-public-update-lock-v2','version'=>'recovery','actor_hint'=>substr($actor,0,120),'started_at'=>gmdate('c'),'owner'=>'stable-recovery-v1','recovery_identity'=>$identity
        ]);
        try{
            $manifest=$owner==='routine'?$this->restoreRoutine($id):$this->restoreEmergencyV1($id);
            $to=trim((string)($manifest['version']??$this->currentVersion()));
            $this->healthCheck();
            $this->reconcileRoutineState($to,$from,$owner.':'.$id,$identity);
            $this->clearMaintenance();
            $this->appendAudit('stable_recovery_success',['owner'=>$owner,'recovery_id'=>$id,'from'=>$from,'to'=>$to]);
            return ['ok'=>true,'owner'=>$owner,'recovery_id'=>$id,'from'=>$from,'to'=>$to,'current_version'=>$this->currentVersion()];
        }catch(Throwable $e){
            $this->appendAudit('stable_recovery_failed',['owner'=>$owner,'recovery_id'=>$id,'from'=>$from,'error'=>get_class($e),'message'=>$e->getMessage()]);
            // Intentionally keep maintenance locked after a failed restore.
            throw $e;
        }
    }

    /** @return array<int,array<string,mixed>> */
    public function recoveryCatalog(): array
    {
        $out=[];
        foreach([
            ['routine',$this->routineRoot().'/recovery-points'],
            ['emergency',$this->emergencyUpdateRoot().'/recovery-points'],
        ] as [$owner,$root]){
            if(!is_dir($root))continue;
            foreach(array_values(array_filter(glob($root.'/*')?:[],'is_dir')) as $dir){
                $m=$this->readJson($dir.'/manifest.json');$format=(string)($m['format']??'');
                $valid=$owner==='routine'?in_array($format,[self::ROUTINE_RECOVERY_V2,self::ROUTINE_RECOVERY_V3],true):$format===self::EMERGENCY_RECOVERY_V1;
                if(!$valid||isset($m['foundation_v1']))continue;
                $out[]=['selector'=>$owner.':'.basename($dir),'owner'=>$owner,'id'=>basename($dir),'format'=>$format,'version'=>(string)($m['version']??''),'created_at'=>(string)($m['created_at']??''),'reason'=>(string)($m['reason']??''),'transaction_id'=>(string)($m['transaction_id']??'')];
            }
        }
        usort($out,static fn(array $a,array $b):int=>strcmp((string)$b['created_at'],(string)$a['created_at']));
        return array_slice($out,0,12);
    }

    /** Without a DB connection, only an exact, still-open pre-DB Routine transaction is provable. */
    private function assertPreDatabaseRecovery(string $owner,string $id): array
    {
        $this->assertSafeFilePath($this->routineRoot(),'state.json',true);$this->assertSafeFilePath($this->routineRoot(),'activation.lock');
        $state=$this->readJson($this->routineRoot().'/state.json');
        if(($state['format']??'')!==self::ROUTINE_STATE_FORMAT || !array_key_exists('db_forward_fence',$state))
            throw new RuntimeException('Routine lifecycle evidence is missing or invalid.');
        if($state['db_forward_fence']!==null||array_key_exists('lab_db_backup_unlock_tx',$state)||array_key_exists('lab_db_backup_unlock',$state))
            throw new RuntimeException('DB-forward recovery required; rollback is forbidden.');
        $ep=$this->emergencyUpdateRoot().'/state.json';
        if(file_exists($ep)||is_link($ep)){
            $es=$this->readJson($ep);
            if(($es['format']??'')!=='sokna-public-update-state-v1'||($es['recovery_required']??null)!==null)
                throw new RuntimeException('Emergency recovery evidence is unresolved.');
        }
        $journal=$state['activation_journal']??null;$pending=$state['pending_verification']??null;
        if(isset($journal['first_hop_v1'])||isset($state['staged']['first_hop_v1'])||isset($journal['foundation_v1'])||isset($state['staged']['foundation_v1']))throw new RuntimeException('First-hop recovery must use its authenticated transaction owner.');
        if($owner!=='routine'||!is_array($journal)||!in_array($journal['phase']??null,['apply','health','rollback_failed','pending_external_verification'],true))
            throw new RuntimeException('Historical recovery requires independent database compatibility proof.');
        $tx=$journal['transaction_id']??null;$previous=$journal['previous_version']??null;$target=$journal['version']??null;
        if(!is_string($tx)||!preg_match('/^[0-9]{8}-[0-9]{6}-[a-f0-9]{10}$/D',$tx)||!is_string($previous)||$previous===''||!is_string($target)||$target===''||$target===$previous||($journal['recovery_id']??null)!==$id||($state['active_version']??null)!==$previous)
            throw new RuntimeException('Recovery is not bound to the open Routine transaction.');
        if(($journal['phase']??null)==='pending_external_verification' && !is_array($pending))
            throw new RuntimeException('Pending verification evidence is missing.');
        if($pending!==null){
            if(!is_array($pending))throw new RuntimeException('Pending verification evidence is invalid.');
            foreach(['transaction_id','recovery_id','previous_version','version','target_tree_sha256'] as $key)
                if(!isset($journal[$key],$pending[$key])||$journal[$key]!==$pending[$key])throw new RuntimeException('Routine transaction evidence disagrees.');
        }
        $this->assertSafeFilePath($this->routineRoot(),'recovery-points/'.$id.'/manifest.json',true);
        $dir=$this->routineRoot().'/recovery-points/'.$id;$m=$this->readJson($dir.'/manifest.json');
        if(isset($m['foundation_v1']))throw new RuntimeException('Protected recovery must use its authenticated transaction owner.');
        $want=$m['managed_tree_sha256']??null;
        if(($m['format']??null)!==self::ROUTINE_RECOVERY_V3||($m['id']??null)!==$id||($m['transaction_id']??null)!==$tx||($m['version']??null)!==$previous||!is_string($want)||!preg_match('/^[a-f0-9]{64}$/D',$want)||!is_array($m['entries']??null)||$m['entries']===[])
            throw new RuntimeException('Recovery manifest does not prove the pre-DB transaction.');
        $expected=$state['active_managed_tree_sha256']??'';
        if($expected!==''&&$expected!==$want)throw new RuntimeException('Recovery baseline identity disagrees with lifecycle state.');
        if(!is_string($m['product_tree_sha256']??null)||!preg_match('/^[a-f0-9]{64}$/D',$m['product_tree_sha256'])||($state['active_product_tree_sha256']??null)!==$m['product_tree_sha256'])throw new RuntimeException('Recovery product identity disagrees with lifecycle state.');
        $this->ownerReplacementPaths=$this->recoveryOwnerPaths($m,$journal,$dir);
        // Validate every pre-image and the entire simulated tree BEFORE any write.
        $map=$this->managedFileMap($this->componentRoot,false);$seen=[];
        foreach($m['entries'] as $entry){
            if(!is_array($entry)||!is_string($entry['path']??null)||!is_bool($entry['existed']??null))throw new RuntimeException('Invalid recovery entry.');
            $rel=$this->safeRelative($entry['path']);$this->assertRecoverable($rel);
            if(isset($seen[$rel])||$rel!==$entry['path'])throw new RuntimeException('Duplicate or invalid recovery path.');
            $seen[$rel]=true;
            $this->assertSafeFilePath($this->componentRoot,$rel);
            if($entry['existed']){
                $this->assertSafeFilePath($dir.'/payload',$rel,true);
                $src=$dir.'/payload/'.$rel;$sha=$entry['sha256']??null;$size=$entry['size']??null;
                if(!is_string($sha)||!preg_match('/^[a-f0-9]{64}$/D',$sha)||!is_int($size)||!is_file($src)||is_link($src)||filesize($src)!==$size||!hash_equals($sha,(string)hash_file('sha256',$src)))throw new RuntimeException('Recovery pre-image integrity failed.');
                $map[$rel]=$sha;
            }else{
                if(($entry['absent_before']??null)!==true)throw new RuntimeException('Recovery absence evidence missing.');
                unset($map[$rel]);
            }
        }
        if(!isset($map['VERSION.txt'])||!hash_equals(hash('sha256', $previous),$map['VERSION.txt'])&&!hash_equals(hash('sha256', $previous."\n"),$map['VERSION.txt'])&&!hash_equals(hash('sha256', $previous."\r\n"),$map['VERSION.txt']))
            throw new RuntimeException('Recovery version identity mismatch.');
        if(!hash_equals($want,$this->treeDigest($map)))throw new RuntimeException('Recovery tree cannot be proven before mutation.');
        // R4 manifest already provides durable absence evidence. New owner is
        // installed only by an idle, authorized transition, never on an open
        // older transaction. Do not guess ownership of an unreserved sibling.
        $this->reservedPaths=$this->validatedReservations($m);
        return $m;
    }

    private function recoveryOwnerPaths(array $m,array $journal,string $dir): array
    {
        $rel=self::RECOVERY_SERVICE;$entries=array_column($m['entries'],null,'path');
        if(!isset($entries[$rel]))return [];
        $pin=$journal['recovery_owner_manifest_sha256']??null;
        $tmp=$rel.'.sokna-v2-'.substr(hash('sha256',$m['transaction_id']."\0".$rel),0,24);
        if(!is_string($pin)||!preg_match('/^[a-f0-9]{64}$/D',$pin)||!hash_equals($pin,(string)hash_file('sha256',$dir.'/manifest.json'))||($m['temporary_paths'][$rel]??null)!==$tmp||($entries[$rel]['existed']??null)!==true||($entries[$tmp]['existed']??null)!==false||($entries[$tmp]['absent_before']??null)!==true)throw new RuntimeException('Recovery implementation manifest or reservation is not pinned.');
        return [$rel=>true,$tmp=>true];
    }

    private function validatedReservations(array $m): array
    {
        $paths=$m['temporary_paths']??null;$entries=[];$absent=[];$reserved=[];
        if(!is_array($paths)||$paths===[])throw new RuntimeException('Durable replacement reservations are missing.');
        foreach($m['entries'] as $entry){$rel=$entry['path'];$entries[$rel]=$entry;if($entry['existed']===false&&($entry['absent_before']??null)===true)$absent[$rel]=true;}
        foreach($paths as $rel=>$tmp){
            if(!is_string($rel)||!is_string($tmp)||!isset($entries[$rel]))throw new RuntimeException('Invalid replacement reservation.');
            $expected=$rel.'.sokna-v2-'.substr(hash('sha256',$m['transaction_id']."\0".$rel),0,24);
            if($tmp!==$expected||!isset($absent[$tmp])||isset($paths[$tmp])||in_array($tmp,$reserved,true))throw new RuntimeException('Replacement absence or transaction proof failed.');
            $this->assertRecoverable($tmp);$this->assertSafeFilePath($this->componentRoot,$tmp);$reserved[$rel]=$tmp;
        }
        foreach($entries as $rel=>$entry)if($entry['existed']&&!isset($reserved[$rel]))throw new RuntimeException('Replacement reservation is missing.');
        return $reserved;
    }

    // lstat every existing ancestor; never follow a link or remove a foreign
    // inode at a reserved pathname. Missing parent directories are allowed.
    private function assertSafeFilePath(string $root,string $rel,bool $required=false): void
    {
        if($this->safeRelative($rel)!==$rel||preg_match('#(^|/)\.(/|$)#',$rel)||str_contains($rel,'//'))throw new RuntimeException('Unsafe recovery path.');
        $parts=explode('/',$rel);$p=rtrim($root,'/');
        foreach($parts as $i=>$part){$p.='/'.$part;clearstatcache(true,$p);$st=@lstat($p);$last=$i===count($parts)-1;
            if($st===false){if($required)throw new RuntimeException('Recovery pre-image is missing.');return;}
            if($last){if(($st['mode']&0170000)!==0100000||$st['nlink']!==1)throw new RuntimeException('Recovery path is not a single regular file.');}
            elseif(($st['mode']&0170000)!==0040000)throw new RuntimeException('Recovery path ancestor is not a directory.');
        }
    }

    private function completionIdentity(array $m): array
    {
        $p=$this->routineRoot().'/recovery-points/'.$m['id'].'/manifest.json';
        return ['transaction_id'=>$m['transaction_id'],'recovery_id'=>$m['id'],'version'=>$m['version'],'managed_tree_sha256'=>$m['managed_tree_sha256'],'product_tree_sha256'=>$m['product_tree_sha256'],'manifest_sha256'=>(string)hash_file('sha256',$p)];
    }

    private function finishCommittedRecovery(string $owner,string $id): ?array
    {
        $s=$this->readJson($this->routineRoot().'/state.json');$lock=$this->readJson($this->maintenanceLockPath());
        if($owner!=='routine'||($s['activation_journal']??null)!==null||($lock['owner']??null)!=='stable-recovery-v1'||!isset($lock['recovery_identity']))return null;
        $this->assertSafeFilePath($this->routineRoot(),'activation.lock',true);$this->assertSafeFilePath($this->routineRoot(),'recovery-points/'.$id.'/manifest.json',true);
        $identity=$lock['recovery_identity'];$history=$s['history']??[];$last=is_array($history)?end($history):false;
        $m=$this->readJson($this->routineRoot().'/recovery-points/'.$id.'/manifest.json');
        if(!is_array($identity)||($lock['format']??null)!=='sokna-public-update-lock-v2'||array_key_exists('lab_db_backup_unlock_tx',$s)||array_key_exists('lab_db_backup_unlock',$s)||($m['format']??null)!==self::ROUTINE_RECOVERY_V3||($m['id']??null)!==$id||($identity['recovery_id']??null)!==$id||($s['format']??null)!==self::ROUTINE_STATE_FORMAT||!array_key_exists('db_forward_fence',$s)||$s['db_forward_fence']!==null||!array_key_exists('activation_journal',$s)||!array_key_exists('pending_verification',$s)||$s['pending_verification']!==null||!array_key_exists('staged',$s)||$s['staged']!==null||!is_array($last)||($last['action']??null)!=='stable_recovery'||($last['result']??null)!=='success'||($last['recovery_identity']??null)!==$identity||$identity!==$this->completionIdentity($m)||($s['active_version']??null)!==$m['version']||($s['active_managed_tree_sha256']??null)!==$m['managed_tree_sha256']||($s['active_product_tree_sha256']??null)!==($m['product_tree_sha256']??null)||$this->currentVersion()!==$m['version']||!hash_equals($m['managed_tree_sha256'],$this->treeDigest($this->managedFileMap($this->componentRoot,false))))throw new RuntimeException('Committed recovery fence cannot be proven.');
        $ep=$this->emergencyUpdateRoot().'/state.json';if(file_exists($ep)||is_link($ep)){$es=$this->readJson($ep);if(($es['format']??null)!=='sokna-public-update-state-v1'||($es['recovery_required']??null)!==null)throw new RuntimeException('Emergency recovery evidence is unresolved.');}
        $this->healthCheck();$this->clearMaintenance();$this->appendAudit('stable_recovery_completion_resumed',['owner'=>$owner,'recovery_id'=>$id,'transaction_id'=>$identity['transaction_id']]);
        return ['ok'=>true,'owner'=>$owner,'recovery_id'=>$id,'from'=>$last['from'],'to'=>$m['version'],'current_version'=>$this->currentVersion()];
    }

    private function restoreRoutine(string $id): array
    {
        $this->assertRecoveryId($id);$dir=$this->routineRoot().'/recovery-points/'.$id;$m=$this->readJson($dir.'/manifest.json');$format=(string)($m['format']??'');
        if(isset($m['foundation_v1']))throw new RuntimeException('Protected recovery must use its authenticated transaction owner.');
        if(!in_array($format,[self::ROUTINE_RECOVERY_V2,self::ROUTINE_RECOVERY_V3],true))throw new RuntimeException('Routine recovery point is invalid.');
        if($format===self::ROUTINE_RECOVERY_V2){
            $this->verifyLegacyPayload($dir.'/payload',(array)($m['files']??[]));
            $this->restoreLegacyTree($dir.'/payload');
        }else{
            foreach((array)($m['entries']??[]) as $entry){
                if(!is_array($entry))throw new RuntimeException('Differential recovery manifest is invalid.');
                $rel=$this->safeRelative((string)($entry['path']??''));$this->assertRecoverable($rel);$dst=$this->componentRoot.'/'.$rel;
                if((bool)($entry['existed']??false)){
                    $src=$dir.'/payload/'.$rel;$wantSize=(int)($entry['size']??-1);$wantHash=strtolower((string)($entry['sha256']??''));
                    if(!is_file($src)||(int)filesize($src)!==$wantSize||!preg_match('/^[a-f0-9]{64}$/D',$wantHash)||!hash_equals($wantHash,(string)hash_file('sha256',$src)))throw new RuntimeException('Differential recovery integrity failed for '.$rel);
                    $this->replaceFile($src,$dst,(int)($entry['mode']??420),'routine-v3-restore',$rel);
                }elseif(is_file($dst)||is_link($dst))$this->deleteFile($dst,'routine-v3-remove-new',$rel);
            }
        }
        $this->verifyRecoveryTree($m);
        return $m;
    }

    private function restoreEmergencyV1(string $id): array
    {
        $this->assertRecoveryId($id);$dir=$this->emergencyUpdateRoot().'/recovery-points/'.$id;$m=$this->readJson($dir.'/manifest.json');
        if(($m['format']??'')!==self::EMERGENCY_RECOVERY_V1)throw new RuntimeException('Emergency legacy recovery point is invalid.');
        $this->verifyLegacyPayload($dir.'/payload',(array)($m['files']??[]));
        $this->restoreLegacyTree($dir.'/payload');
        return $m;
    }

    private function restoreLegacyTree(string $source): void
    {
        $incoming=$this->managedFileMap($source,false);$current=$this->managedFileMap($this->componentRoot,false);
        foreach($incoming as $rel=>$hash){
            if($this->recoveryOwner($rel))continue;
            $src=$source.'/'.$rel;$dst=$this->componentRoot.'/'.$rel;$this->replaceFile($src,$dst,is_executable($src)?493:420,'legacy-restore',$rel);
        }
        foreach(array_diff(array_keys($current),array_keys($incoming)) as $rel){
            if($this->recoveryOwner($rel))continue;
            $this->assertRecoverable($rel);$dst=$this->componentRoot.'/'.$rel;if(is_file($dst)||is_link($dst))$this->deleteFile($dst,'legacy-delete',$rel);
        }
    }

    private function verifyLegacyPayload(string $root,array $files): void
    {
        foreach($files as $entry){
            if(!is_array($entry))throw new RuntimeException('Legacy recovery manifest is invalid.');
            $rel=$this->safeRelative((string)($entry['path']??''));$p=$root.'/'.$rel;$wantSize=(int)($entry['size']??-1);$wantHash=strtolower((string)($entry['sha256']??''));
            if(!is_file($p)||(int)filesize($p)!==$wantSize||!preg_match('/^[a-f0-9]{64}$/D',$wantHash)||!hash_equals($wantHash,(string)hash_file('sha256',$p)))throw new RuntimeException('Legacy recovery integrity failed for '.$rel);
        }
    }

    private function verifyRecoveryTree(array $manifest): void
    {
        $want=trim((string)($manifest['managed_tree_sha256']??''));if($want==='')return;
        $actual=$this->treeDigest($this->managedFileMap($this->componentRoot,false));
        if(hash_equals($want,$actual))return;
        // Recovery owner may have been installed after an older recovery point.
        $legacyComparable=$this->treeDigest($this->managedFileMap($this->componentRoot,true));
        if(hash_equals($want,$legacyComparable))return;
        throw new RuntimeException('Recovered managed tree does not match the recovery manifest.');
    }

    private function reconcileRoutineState(string $to,string $from,string $selector,array $identity): void
    {
        $path=$this->routineRoot().'/state.json';$s=$this->readJson($path);
        if(($s['format']??'')!==self::ROUTINE_STATE_FORMAT)$s=['format'=>self::ROUTINE_STATE_FORMAT,'schema_version'=>2,'history'=>[]];
        $s['active_version']=$to;$s['active_managed_tree_sha256']=$this->treeDigest($this->managedFileMap($this->componentRoot,false));$s['previous_version']=$from;$s['pending_verification']=null;$s['activation_journal']=null;$s['staged']=null;
        $s['history'][]=['at'=>gmdate('c'),'action'=>'stable_recovery','version'=>$to,'actor_hint'=>'stable-recovery','result'=>'success','recovery_selector'=>$selector,'from'=>$from,'recovery_identity'=>$identity];
        $s['history']=array_slice((array)$s['history'],-100);$this->writeJson($path,$s);
    }

    private function resolveRecoverySelector(string $selector): array
    {
        $selector=trim($selector);if($selector!==''){
            if(!preg_match('/^(routine|emergency):([0-9]{8}-[0-9]{6}-[a-f0-9]{8})$/D',$selector,$m))throw new RuntimeException('Recovery selector is invalid.');
            return [$m[1],$m[2]];
        }
        $state=$this->readJson($this->routineRoot().'/state.json');$recommended=$this->recommendedRecoveryId($state);
        if($recommended!=='')return ['routine',$recommended];
        $catalog=$this->recoveryCatalog();if($catalog===[])throw new RuntimeException('No recovery point is available.');
        return [(string)$catalog[0]['owner'],(string)$catalog[0]['id']];
    }

    private function recommendedRecoveryId(array $state): string
    {
        foreach([(array)($state['pending_verification']??[]),(array)($state['activation_journal']??[])] as $r){$id=(string)($r['recovery_id']??'');if($this->validRecoveryId($id)&&is_file($this->routineRoot().'/recovery-points/'.$id.'/manifest.json'))return $id;}
        $id=(string)($state['lkg_recovery_id']??'');return $this->validRecoveryId($id)&&is_file($this->routineRoot().'/recovery-points/'.$id.'/manifest.json')?$id:'';
    }

    private function currentVersion(): string{$raw=@file_get_contents($this->componentRoot.'/VERSION.txt');return is_string($raw)&&trim($raw)!==''?trim($raw):'unknown';}
    private function routineRoot(): string{return rtrim($this->storageRoot,"\\/").'/routine-update-v2';}
    private function emergencyUpdateRoot(): string{return rtrim($this->storageRoot,"\\/").'/emergency/update';}
    private function maintenanceLockPath(): string{return $this->routineRoot().'/activation.lock';}
    private function auditPath(): string{return rtrim($this->storageRoot,"\\/").'/recovery/stable-recovery.log';}

    private function criticalFiles(): array
    {
        $out=[];foreach(['VERSION.txt','bootstrap.php','index.php','emergency.php','recovery.php','src/Recovery/StableRecoveryService.php'] as $rel){$p=$this->componentRoot.'/'.$rel;$out[$rel]=['exists'=>is_file($p),'readable'=>is_readable($p),'sha256'=>is_file($p)?(string)@hash_file('sha256',$p):''];}return $out;
    }
    private function healthCheck(): void{foreach(['VERSION.txt','bootstrap.php','index.php','emergency.php','recovery.php','src/Recovery/StableRecoveryService.php'] as $rel)if(!is_file($this->componentRoot.'/'.$rel))throw new RuntimeException('Critical recovery file is missing: '.$rel);}

    /** @return array<string,string> */
    private function managedFileMap(string $root,bool $excludeRecoveryOwner): array
    {
        $out=[];if(!is_dir($root))return $out;$prefixLen=strlen(rtrim($root,"\\/"))+1;$it=new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root,\FilesystemIterator::SKIP_DOTS));
        foreach($it as $f)if($f->isFile()){$rel=str_replace('\\','/',substr($f->getPathname(),$prefixLen));if($this->oldStable($rel)||$this->runtimeExcluded($rel)||$this->sourceExcluded($rel)||($excludeRecoveryOwner&&$this->recoveryOwner($rel)))continue;$out[$this->safeRelative($rel)]=(string)hash_file('sha256',$f->getPathname());}
        ksort($out,SORT_STRING);return $out;
    }
    private function treeDigest(array $map): string{$h=hash_init('sha256');ksort($map,SORT_STRING);foreach($map as $rel=>$digest){hash_update($h,$rel);hash_update($h,"\0");hash_update($h,$digest);hash_update($h,"\n");}return hash_final($h);}

    private function replaceFile(string $src,string $dst,int $mode,string $phase,string $rel): void
    {
        $this->assertRecoverable($rel);$this->assertSafeFilePath($this->componentRoot,$rel);
        $reserved=$this->reservedPaths[$rel]??null;if(!is_string($reserved))throw new RuntimeException('Replacement reservation is missing.');
        $tmp=$this->componentRoot.'/'.$reserved;$this->mkdir(dirname($dst),0755);$this->assertSafeFilePath($this->componentRoot,$reserved);
        if(@lstat($tmp)!==false)$this->deleteFile($tmp,'reserved-recovery-cleanup',$reserved);
        $in=@fopen($src,'rb');if(!is_resource($in))throw new RuntimeException('Recovery pre-image open failed.');
        $out=@fopen($tmp,'xb');if(!is_resource($out)){fclose($in);throw new RuntimeException('Exclusive recovery reservation failed.');}
        // A partial copy is owned by this exact transaction; retry will verify
        // its manifest and remove only this single regular reserved file.
        try{if(!@chmod($tmp,0600))throw new RuntimeException('Recovery temporary mode failed.');$n=stream_copy_to_stream($in,$out);if($n!==filesize($src)||!fflush($out)||!fsync($out))throw new RuntimeException('Recovery copy flush failed.');}
        finally{fclose($in);fclose($out);}
        if(!hash_equals((string)hash_file('sha256',$src),(string)hash_file('sha256',$tmp)))throw new RuntimeException('Recovery replacement hash mismatch.');
        if(!@chmod($tmp,$mode===493?0755:0644))throw new RuntimeException('Recovery replacement mode failed.');
        $cache=sr_prepare_code_replacement($tmp,$dst);
        $this->renameFile($tmp,$dst,$phase,$rel);sr_verify_code_replacement($dst,$cache);
    }
    private function copyFile(string $src,string $dst,string $phase,string $rel,int $mode=0644): void{$this->mkdir(dirname($dst),0755);for($i=1;$i<=4;$i++){clearstatcache(true,$src);if(is_file($src)&&@copy($src,$dst)){@chmod($dst,$mode);return;}if($i<4)usleep(75000*$i);}throw new RuntimeException($phase.' copy failed: '.$rel);}
    private function renameFile(string $src,string $dst,string $phase,string $rel): void{for($i=1;$i<=4;$i++){if(@rename($src,$dst))return;if($i<4)usleep(75000*$i);}throw new RuntimeException($phase.' atomic replace failed: '.$rel);}
    private function deleteFile(string $path,string $phase,string $rel): void{$this->assertRecoverable($rel);for($i=1;$i<=4;$i++){if(!file_exists($path)&&!is_link($path))return;if(sr_code_cache_active($path)&&!@opcache_invalidate($path,true))throw new RuntimeException('Recovery cache invalidation unavailable.');if(@unlink($path)){clearstatcache(true,$path);return;}if($i<4)usleep(75000*$i);}throw new RuntimeException($phase.' delete failed: '.$rel);}
    private function clearMaintenance(): void{$p=$this->maintenanceLockPath();for($i=1;$i<=4;$i++){if(!is_file($p)&&!is_link($p))return;if(@unlink($p))return;if($i<4)usleep(75000*$i);}throw new RuntimeException('Maintenance lock could not be cleared.');}

    private function appendAudit(string $action,array $details): void
    {
        try{$p=$this->auditPath();$this->mkdir(dirname($p),0700);$safe=[];foreach($details as $k=>$v)$safe[$k]=preg_match('/pass|secret|token|code/i',(string)$k)?'[redacted]':$v;@file_put_contents($p,json_encode(['at'=>gmdate('c'),'action'=>$action,'details'=>$safe],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES)."\n",FILE_APPEND|LOCK_EX);@chmod($p,0600);}catch(Throwable){}
    }

    private function readJson(string $path): array{$raw=@file_get_contents($path);if(!is_string($raw)||$raw==='')return [];try{$v=json_decode($raw,true,64,JSON_THROW_ON_ERROR);return is_array($v)?$v:[];}catch(Throwable){return [];}}
    private function writeJson(string $path,array $value): void{$this->mkdir(dirname($path),0700);$raw=json_encode($value,JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR)."\n";for($i=1;$i<=4;$i++){$tmp=$path.'.tmp-'.bin2hex(random_bytes(4));if($this->writeDurable($tmp,$raw)&&@rename($tmp,$path)){@chmod($path,0600);return;}@unlink($tmp);if($i<4)usleep(75000*$i);}throw new RuntimeException('Recovery state could not be written.');}
    private function writeDurable(string $path,string $raw): bool
    {
        $f=@fopen($path,'xb');if(!is_resource($f))return false;
        try{return @chmod($path,0600)&&fwrite($f,$raw)===strlen($raw)&&fflush($f)&&fsync($f);}finally{fclose($f);}
    }
    private function mkdir(string $path,int $mode): void{if(!is_dir($path)&&!@mkdir($path,$mode,true)&&!is_dir($path))throw new RuntimeException('Recovery storage is unavailable.');}

    private function redactState(array $value): array{foreach($value as $k=>$v){if(preg_match('/password|passphrase|secret|token|cookie|authorization|csrf|ciphertext|key/i',(string)$k))$value[$k]='[redacted]';elseif(is_array($v))$value[$k]=$this->redactState($v);}return $value;}
    private function safeRelative(string $rel): string{$rel=str_replace('\\','/',trim($rel));if($rel===''||str_starts_with($rel,'/')||preg_match('#(^|/)\.\.(/|$)#',$rel)||str_contains($rel,"\0"))throw new RuntimeException('Unsafe recovery path.');return $rel;}
    private function oldStable(string $rel): bool{foreach(self::OLD_STABLE_PREFIXES as $p)if($rel===$p||(str_ends_with($p,'/')&&str_starts_with($rel,$p)))return true;return false;}
    private function recoveryOwner(string $rel): bool{foreach(self::RECOVERY_OWNER_PREFIXES as $p)if($rel===$p||(str_ends_with($p,'/')&&str_starts_with($rel,$p)))return true;return false;}
    private function runtimeExcluded(string $rel): bool{return in_array($rel,['config.php','install.lock'],true)||str_starts_with($rel,'storage/');}
    private function sourceExcluded(string $rel): bool{return in_array($rel,['README.md','manifest.json'],true)||str_starts_with($rel,'Q3_P1_')||str_starts_with($rel,'tools/');}
    private function assertRecoverable(string $rel): void{if(!isset($this->ownerReplacementPaths[$rel])&&($this->oldStable($rel)||$this->recoveryOwner($rel)||$this->runtimeExcluded($rel)||$this->sourceExcluded($rel)))throw new RuntimeException('Recovery cannot mutate protected path: '.$rel);}
    private function validRecoveryId(string $id): bool{return preg_match('/^[0-9]{8}-[0-9]{6}-[a-f0-9]{8}$/D',$id)===1;}
    private function assertRecoveryId(string $id): void{if(!$this->validRecoveryId($id))throw new RuntimeException('Recovery id is invalid.');}

    public function renderPage(string $error,string $notice): void
    {
$snap=$this->snapshot();$recoveries=(array)($snap['recoveries']??[]);$recommended=(string)($snap['recommended_recovery_id']??'');
?><!doctype html><html lang="fa" dir="rtl"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>بازیابی پایدار سکنا</title><style>:root{--a:#0f6b66;--ink:#17231f;--m:#61706a;--line:#d9d3c9;--bg:#f4f2ed}*{box-sizing:border-box}body{margin:0;background:var(--bg);color:var(--ink);font-family:Tahoma,Arial,sans-serif}.shell{max-width:1050px;margin:auto;padding:28px 18px 50px}.top{display:flex;justify-content:space-between;gap:14px;align-items:start}.card{background:#fff;border:1px solid var(--line);border-radius:16px;padding:18px;margin-top:15px}.grid{display:grid;grid-template-columns:repeat(3,1fr);gap:10px}.metric{background:#f7f7f4;border-radius:12px;padding:12px}.metric small{display:block;color:var(--m);margin-bottom:5px}.metric strong{direction:ltr;display:block;text-align:left;overflow-wrap:anywhere}.notice{background:#e9f7f0;border:1px solid #b9dfcd;padding:11px;border-radius:10px}.error{background:#fff0ed;border:1px solid #efc3b9;padding:11px;border-radius:10px;color:#8d3026}.row{display:grid;grid-template-columns:1fr 1fr;gap:12px}select,input,button{width:100%;min-height:44px;border-radius:10px;border:1px solid var(--line);padding:9px;font:inherit}button{background:var(--a);color:#fff;border:0;font-weight:700;cursor:pointer}.secondary{background:#eeeae2;color:var(--ink)}table{width:100%;border-collapse:collapse;font-size:12px}th,td{text-align:right;padding:9px;border-bottom:1px solid #eee8df}.ltr{direction:ltr;text-align:left}pre{direction:ltr;text-align:left;white-space:pre-wrap;overflow:auto;background:#171b19;color:#eef4f1;padding:12px;border-radius:11px;font-size:11px}@media(max-width:700px){.grid,.row{grid-template-columns:1fr}.top{display:block}}</style></head><body><main class="shell"><div class="top"><div><small>SOKNA PUBLIC EDGE · STABLE RECOVERY</small><h1>بازیابی پایدار</h1><p>این owner بدون دیتابیس و بدون Front Controller، Recovery Pointهای Routine را بازیابی می‌کند.</p></div><form method="post" action="?action=logout"><input type="hidden" name="csrf" value="<?=sr_e(sr_csrf())?>"><button class="secondary">خروج</button></form></div><?php if($notice!==''):?><div class="notice"><?=sr_e($notice)?></div><?php endif;?><?php if($error!==''):?><div class="error"><?=sr_e($error)?></div><?php endif;?><section class="grid"><div class="metric"><small>نسخه فعلی</small><strong><?=sr_e($snap['current_version']??'—')?></strong></div><div class="metric"><small>Maintenance Lock</small><strong><?=!empty($snap['maintenance_locked'])?'فعال':'آزاد'?></strong></div><div class="metric"><small>Recovery پیشنهادی</small><strong><?=sr_e($recommended?:'—')?></strong></div></section><section class="card"><h2>بازگشت به Recovery Point</h2><p>در خرابی activation یا mixed-state استفاده شود. بازیابی پیش از Commit فقط به تراکنش باز و معتبر محدود است. پس از Commit از ترمیم دقیق نسخه فعال استفاده کنید.</p><form method="post" action="?action=recover" class="row"><input type="hidden" name="csrf" value="<?=sr_e(sr_csrf())?>"><select name="selector" required><?php foreach($recoveries as $r):$sel=(string)($r['selector']??'');?><option value="<?=sr_e($sel)?>"><?=sr_e(($r['owner']??'').' · '.($r['version']??'').' · '.($r['created_at']??''))?></option><?php endforeach;?></select><input name="confirm" placeholder="برای تأیید RECOVER بنویسید" autocomplete="off" required><button type="submit" <?=(!$recoveries?'disabled':'')?>>اجرای بازیابی</button><a href="?action=diagnostics" style="display:grid;place-items:center;min-height:44px;border:1px solid var(--line);border-radius:10px;text-decoration:none;color:var(--ink)">دانلود Diagnostics مستقل</a></form></section><section class="card"><h2>ترمیم نسخه فعال</h2><p>بدون تغییر نسخه یا دیتابیس، فقط پیاده‌سازی Recovery را از بسته ثبت‌شده همان نسخه ترمیم می‌کند.</p><?php sr_repair_form();?></section><section class="card"><h2>Recovery Pointهای موجود</h2><?php if(!$recoveries):?><p>Recovery Point معتبری پیدا نشد.</p><?php else:?><div style="overflow:auto"><table><thead><tr><th>مالک</th><th>نسخه</th><th>زمان UTC</th><th>فرمت</th></tr></thead><tbody><?php foreach($recoveries as $r):?><tr><td><?=sr_e($r['owner']??'')?></td><td class="ltr"><?=sr_e($r['version']??'')?></td><td class="ltr"><?=sr_e($r['created_at']??'')?></td><td class="ltr"><?=sr_e($r['format']??'')?></td></tr><?php endforeach;?></tbody></table></div><?php endif;?></section><details class="card"><summary>جزئیات فنی</summary><pre><?=sr_e(json_encode($snap,JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES))?></pre></details></main></body></html>

<?php
    }

    public function serve($lease,string $implementation): void
    {
$root=$this->componentRoot;$storage=$this->storageRoot;
if(function_exists('header_remove'))header_remove('X-Powered-By');

header('Cache-Control: no-store, max-age=0');
header('Pragma: no-cache');
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header('Referrer-Policy: no-referrer');
header("Permissions-Policy: camera=(), microphone=(), geolocation=()");
header("Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; form-action 'self'; base-uri 'none'; frame-ancestors 'none'");

sr_session();
$service=$this;$error='';$notice='';$action=(string)($_GET['action']??'');$method=(string)($_SERVER['REQUEST_METHOD']??'GET');
try{
    if($action==='login'&&$method==='POST'&&($_SESSION['ok']??false)!==true){try{sr_check_csrf();if(!sr_https()&&!sr_local())throw new RuntimeException('ورود بازیابی فقط روی HTTPS مجاز است.');$t=sr_throttle($storage);if(!$t['allowed'])throw new RuntimeException('ورود موقتاً قفل شده است.');$pass=(string)($_POST['password']??'');$hash=sr_access_hash($storage);if($hash===''||$pass===''||!password_verify($pass,$hash)){sr_throttle($storage,true,false);throw new RuntimeException('رمز اضطراری صحیح نیست.');}sr_throttle($storage,false,true);session_regenerate_id(true);$_SESSION['ok']=true;$_SESSION['csrf']=bin2hex(random_bytes(24));sr_redirect();}catch(Throwable $e){$error=$e->getMessage();}}
    if($action==='logout'&&$method==='POST'&&($_SESSION['ok']??false)===true){sr_check_csrf();$_SESSION=[];session_destroy();sr_redirect();}
    if(($_SESSION['ok']??false)!==true){$configured=sr_access_hash($storage)!=='';?><!doctype html><html lang="fa" dir="rtl"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>بازیابی پایدار سکنا</title><style>body{margin:0;background:#f4f2ed;color:#1c2825;font-family:Tahoma,Arial,sans-serif}.box{max-width:430px;margin:12vh auto;background:white;border:1px solid #ddd7cd;border-radius:18px;padding:26px;box-shadow:0 18px 55px #0001}h1{font-size:22px}p{line-height:1.9;color:#63706c}input,button{box-sizing:border-box;width:100%;min-height:46px;border-radius:10px;border:1px solid #cfc8bd;padding:10px;font:inherit}button{margin-top:12px;background:#0f6b66;color:white;border:0;font-weight:700}.warn{background:#fff5dd;border:1px solid #eedca6;padding:10px;border-radius:10px}</style></head><body><main class="box"><h1>بازیابی پایدار Public Edge</h1><p>این مسیر مستقل از دیتابیس و Front Controller است و فقط برای خرابی Update/Recovery استفاده می‌شود.</p><?php if($error!==''):?><div class="warn"><?=sr_e($error)?></div><?php endif;?><?php if(!$configured):?><div class="warn">رمز اضطراری هنوز provision نشده است.</div><?php else:?><form method="post" action="?action=login"><input type="hidden" name="csrf" value="<?=sr_e(sr_csrf())?>"><label>رمز اضطراری<input name="password" type="password" autocomplete="current-password" required autofocus></label><button type="submit">ورود به بازیابی</button></form><?php endif;?></main></body></html><?php exit;}
    if($action==='repair'&&$method==='POST'){
        sr_check_csrf();if(!((($_SERVER['HTTPS']??'')!==''&&strtolower((string)$_SERVER['HTTPS'])!=='off'&&($_SERVER['HTTPS']??'')!=='0')||(int)($_SERVER['SERVER_PORT']??0)===443||(sr_local()&&in_array((string)($_SERVER['REMOTE_ADDR']??''),['127.0.0.1','::1'],true))))throw new RuntimeException('ترمیم فقط از اتصال امن مجاز است.');if((string)($_POST['confirm']??'')!=='REPAIR')throw new RuntimeException('عبارت REPAIR را برای تأیید وارد کنید.');
        sr_repair_committed($root,$storage,$implementation);sr_redirect();
    }
    if($action==='diagnostics'&&$method==='GET'&&($_SESSION['ok']??false)===true){header('Content-Type: application/json; charset=utf-8');header('Content-Disposition: attachment; filename="sokna-public-recovery-diagnostics.json"');echo json_encode($service->diagnostics(),JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);exit;}
    if($action==='recover'&&$method==='POST'){sr_check_csrf();if((string)($_POST['confirm']??'')!=='RECOVER')throw new RuntimeException('عبارت RECOVER را برای تأیید وارد کنید.');$r=$service->recover((string)($_POST['selector']??''),'stable-recovery',$lease);$notice='بازیابی انجام شد: '.($r['from']??'').' → '.($r['to']??'');}
}catch(Throwable $e){$error=$e->getMessage();}
// Never render recovery state to an unauthenticated session, even after an exceptional path.
if(($_SESSION['ok']??false)!==true){http_response_code(403);echo 'دسترسی مجاز نیست.';exit;}
$service->renderPage($error,$notice);

    }
}

function sr_e(mixed $v): string{return htmlspecialchars((string)$v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');}
function sr_https(): bool{return (($_SERVER['HTTPS']??'')!==''&&strtolower((string)$_SERVER['HTTPS'])!=='off')||(int)($_SERVER['SERVER_PORT']??0)===443||strtolower(trim(explode(',',(string)($_SERVER['HTTP_X_FORWARDED_PROTO']??''))[0]??''))==='https';}
function sr_local(): bool{$h=strtolower((string)($_SERVER['HTTP_HOST']??''));$h=preg_replace('/:\d+$/','',$h)??$h;return in_array($h,['localhost','127.0.0.1','::1'],true);}
function sr_session(): void{if(session_status()===PHP_SESSION_ACTIVE)return;session_name('sokna_public_stable_recovery');session_set_cookie_params(['lifetime'=>0,'path'=>'/','secure'=>sr_https(),'httponly'=>true,'samesite'=>'Strict']);ini_set('session.use_strict_mode','1');ini_set('session.use_only_cookies','1');session_start();if(!isset($_SESSION['csrf']))$_SESSION['csrf']=bin2hex(random_bytes(24));}
function sr_csrf(): string{return (string)($_SESSION['csrf']??'');}
function sr_check_csrf(): void{$v=(string)($_POST['csrf']??'');if($v===''||!hash_equals(sr_csrf(),$v))throw new RuntimeException('درخواست امنیتی معتبر نیست.');}
function sr_access_hash(string $storage): string{$p=rtrim($storage,"\\/").'/emergency/access.json';if(!is_file($p))return '';try{$x=json_decode((string)file_get_contents($p),true,16,JSON_THROW_ON_ERROR);return is_array($x)?(string)($x['password_hash']??''):'';}catch(Throwable){return '';}}
function sr_client(): string{return hash('sha256','sokna-stable-recovery|'.trim((string)($_SERVER['REMOTE_ADDR']??'unknown')));}
function sr_throttle_path(string $storage): string{return rtrim($storage,"\\/").'/recovery/login-throttle.json';}
function sr_throttle(string $storage,bool $fail=false,bool $success=false): array{
    $p=sr_throttle_path($storage);$all=[];try{$x=json_decode((string)@file_get_contents($p),true);if(is_array($x))$all=$x;}catch(Throwable){}$k=sr_client();$now=time();$r=is_array($all[$k]??null)?$all[$k]:[];$until=(int)($r['lock_until']??0);$f=array_values(array_filter(array_map('intval',(array)($r['failures']??[])),fn($t)=>$t>=$now-600));
    if($success){unset($all[$k]);}
    elseif($fail){$f[]=$now;if(count($f)>=5){$until=$now+900;$f=[];}$all[$k]=['failures'=>$f,'lock_until'=>$until,'updated_at'=>$now];}
    if($success||$fail){@mkdir(dirname($p),0700,true);$tmp=$p.'.tmp-'.bin2hex(random_bytes(3));@file_put_contents($tmp,json_encode($all,JSON_UNESCAPED_SLASHES),LOCK_EX);@chmod($tmp,0600);@rename($tmp,$p);}
    return ['allowed'=>$until<=$now,'retry_after'=>max(0,$until-$now)];
}

function sr_repair_form(): void{?>
<form method="post" action="?action=repair"><input type="hidden" name="csrf" value="<?=sr_e(sr_csrf())?>"><input name="confirm" placeholder="REPAIR" required autocomplete="off"><button type="submit">ترمیم دقیق نسخه فعال Recovery</button></form><?php }
function sr_repair_committed(string $root,string $storage,string $source): void{
    // Same lock is already owned by the independent entry. Do not repair
    // inside an unresolved update/forward boundary, even if bytes are known.
    $root=realpath($root);$private=realpath($storage);
    if($root===false||$private===false)throw new RuntimeException('Repair root unavailable.');
    $base=$private.'/routine-update-v2';$state=$base.'/state.json';
    $raw=sr_read_exact($state,4194304);$s=json_decode($raw,true,64,JSON_THROW_ON_ERROR);
    if(($s['format']??null)!=='sokna-public-routine-update-state-v2'||($s['managed_tree_policy']??null)!=='sokna-public-runtime-excluded-v1')throw new RuntimeException('Committed baseline unavailable.');
    foreach(['activation_journal','pending_verification','db_forward_fence','staged'] as $k)if(!array_key_exists($k,$s)||$s[$k]!==null)throw new RuntimeException('Unresolved transaction; use its recovery.');
    if(array_key_exists('lab_db_backup_unlock_tx',$s)||array_key_exists('lab_db_backup_unlock',$s)||($s['bridge_unlock_pending']??false)!==false||@lstat($base.'/activation.lock')!==false)throw new RuntimeException('Unresolved maintenance fence.');
    $legacy=$private.'/emergency/update/state.json';if(@lstat($legacy)!==false){$es=json_decode(sr_read_exact($legacy,4194304),true,64,JSON_THROW_ON_ERROR);if(($es['format']??null)!=='sokna-public-update-state-v1'||($es['recovery_required']??null)!==null)throw new RuntimeException('Unresolved Emergency state.');}
    $v=$s['active_version']??null;$tree=$s['active_product_tree_sha256']??null;
    if(!is_string($v)||!preg_match('/^[0-9A-Za-z][0-9A-Za-z._+-]{0,63}$/D',$v)||!is_string($tree)||!preg_match('/^[a-f0-9]{64}$/D',$tree)||trim(sr_read_exact($root.'/VERSION.txt',512))!==$v)throw new RuntimeException('Committed version mismatch.');
    $ownerHash=$s['active_recovery_sha256']??null;if(!is_string($ownerHash)||!preg_match('/^[a-f0-9]{64}$/D',$ownerHash))throw new RuntimeException('Committed Recovery identity unavailable.');
    $rel='src/Recovery/StableRecoveryService.php';$dst=$root.'/'.$rel;$parent=dirname($dst);
    if(realpath($parent)!==$parent)throw new RuntimeException('Unsafe Recovery destination.');
    $st=@lstat($dst);if($st!==false&&(($st['mode']&0170000)!==0100000||$st['nlink']!==1||realpath($dst)!==$dst))throw new RuntimeException('Unsafe Recovery destination.');
    // The existing committed raw tree is the authority, not the name of the
    // stage, its self-reported manifest, or an uploaded arbitrary PHP file.
    // The active product tree excludes the three JX resources that remain
    // host-owned. Prove them separately against the committed legacy tree pin.
    $preservedPaths=['resources/H297_MENU_PRODUCT_MODEL_V2.json','resources/MAINTENANCE_V4_S7E5D1B2A_OWNER_HOOKS.json','resources/MAINTENANCE_V4_S7E5D1B_SHARED_OWNER_PROTOCOL.json'];
    $readMap=static function()use($root,$rel,$preservedPaths):array{
    $map=[];$it=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::SELF_FIRST);
    foreach($it as $f){$r=substr($f->getPathname(),strlen($root)+1);if(in_array(strtolower($r),['config.php','install.lock','php.ini','.user.ini'],true)||in_array($r,['emergency.php','resources/update-trust-v1.json','README.md','manifest.json'],true)||in_array($r,$preservedPaths,true)||str_starts_with($r,'src/Emergency/')||str_starts_with($r,'storage/')||$r==='storage'||str_starts_with($r,'tools/')||$r==='tools'||str_starts_with($r,'Q3_P1_'))continue;
        if($f->isLink())throw new RuntimeException('Unexpected linked product path.');if($f->isDir())continue;
        if(!$f->isFile()||realpath($f->getPathname())!==$f->getPathname()||(@lstat($f->getPathname())['nlink']??0)!==1)throw new RuntimeException('Unexpected product path.');
        if($r!==$rel)$map[$r]=(string)hash_file('sha256',$f->getPathname());
    }
    return $map;};
    $readRuntime=static function()use($root,$preservedPaths):array{
        $map=[];$present=0;
        foreach($preservedPaths as $r){
            $p=$root.'/'.$r;clearstatcache(true,$p);
            if(!file_exists($p)&&!is_link($p))continue;
            $st=@lstat($p);
            if(!is_array($st)||($st['mode']&0170000)!==0100000||$st['nlink']!==1||realpath($p)!==$p)throw new RuntimeException('Preserved runtime resource is unavailable or unsafe.');
            $sha=hash_file('sha256',$p);if(!is_string($sha))throw new RuntimeException('Preserved runtime resource is unreadable.');
            $map[$r]=$sha;$present++;
        }
        if($present!==0&&$present!==count($preservedPaths))throw new RuntimeException('Preserved runtime resource inventory is incomplete.');
        foreach(['php.ini','.user.ini'] as $r){
            $p=$root.'/'.$r;clearstatcache(true,$p);
            if(!file_exists($p)&&!is_link($p))continue;
            $st=@lstat($p);
            if(!is_array($st)||($st['mode']&0170000)!==0100000||$st['nlink']!==1||realpath($p)!==$p)throw new RuntimeException('Host PHP configuration is unavailable or unsafe.');
            $sha=hash_file('sha256',$p);if(!is_string($sha))throw new RuntimeException('Host PHP configuration is unreadable.');
            $map[$r]=$sha;
        }
        return $map;
    };
    $map=$readMap();
    $digest=static function(array $m):string{ksort($m,SORT_STRING);$h=hash_init('sha256');foreach($m as $r=>$sha)hash_update($h,$r."\0".$sha."\n");return hash_final($h);};
    $legacyTree=$s['active_managed_tree_sha256']??null;
    if(!is_string($legacyTree)||!preg_match('/^[a-f0-9]{64}$/D',$legacyTree))throw new RuntimeException('Committed preserved-resource identity unavailable.');
    $verifyTrees=static function(array $productMap)use($rel,$ownerHash,$tree,$legacyTree,$digest,$readRuntime):void{
        $expected=$productMap;$expected[$rel]=$ownerHash;
        if(!hash_equals($tree,$digest($expected)))throw new RuntimeException('Exact active product cannot be proved.');
        $legacy=$expected+$readRuntime();
        if(!hash_equals($legacyTree,$digest($legacy)))throw new RuntimeException('Preserved host-owned resources cannot be proved.');
    };
    if($st!==false){$current=$map;$current[$rel]=(string)hash_file('sha256',$dst);if(hash_equals($ownerHash,$current[$rel])){$verifyTrees($map);return;}}
    // The entry already selected a verified copy of THIS implementation.
    // Reuse it instead of searching and trusting a second candidate.
    $suffix='/payload/'.$rel;$zipSuffix='#payload/'.$rel;
    if(str_starts_with($source,'zip://')&&str_ends_with($source,$zipSuffix)){
        $zip=substr($source,6,-strlen($zipSuffix));$stage=dirname($zip);
        if(basename($zip)!=='package.zip')throw new RuntimeException('Invalid repair source.');
        $stZip=@lstat($zip);if(!$stZip||($stZip['mode']&0170000)!==0100000||$stZip['nlink']!==1||$stZip['size']>134217728||realpath($zip)!==$zip||!hash_equals(basename($stage),(string)hash_file('sha256',$zip)))throw new RuntimeException('Invalid retained package.');
        $z=new \ZipArchive();if($z->open($zip,\ZipArchive::RDONLY)!==true)throw new RuntimeException('Retained package unavailable.');
        try{$zi=$z->statName('payload/'.$rel);if(!$zi||$zi['size']<1||$zi['size']>1048576)throw new RuntimeException('Invalid repair member.');$bytes=$z->getFromName('payload/'.$rel);}finally{$z->close();}
    }elseif(str_ends_with($source,$suffix)){
        $stage=substr($source,0,-strlen($suffix));$bytes=sr_read_exact($source,1048576);
    }else throw new RuntimeException('Exact committed Recovery stage unavailable.');
    if(dirname($stage)!==$base.'/staged/'.$v||realpath($stage)!==$stage||!preg_match('/^[a-f0-9]{64}$/D',basename($stage))||!is_string($bytes)||strlen($bytes)<1||strlen($bytes)>1048576||!hash_equals($ownerHash,hash('sha256',$bytes)))throw new RuntimeException('Repair source identity differs.');
    $verifyTrees($map);
    token_get_all($bytes,TOKEN_PARSE);
    // Copy to private storage on the SAME filesystem; only the final rename
    // changes live bytes. An interruption before rename leaves no live orphan.
    // No additional transaction or ledger is needed for a single-file repair.
    $ds=stat($stage);$ps=stat($parent);if(!$ds||!$ps||$ds['dev']!==$ps['dev'])throw new RuntimeException('Private atomic replacement filesystem unavailable.');
    $tmp=tempnam($stage,'repair-');if(!is_string($tmp)||dirname($tmp)!==$stage)throw new RuntimeException('Private temporary file unavailable.');
    try{$h=fopen($tmp,'wb');if(!is_resource($h))throw new RuntimeException('Temporary file unavailable.');try{if(!chmod($tmp,0600)||fwrite($h,$bytes)!==strlen($bytes)||!fflush($h)||!fsync($h))throw new RuntimeException('Repair write failed.');}finally{fclose($h);}
        if(!hash_equals(hash('sha256',$bytes),(string)hash_file('sha256',$tmp))||!hash_equals($raw,sr_read_exact($state,4194304))||!chmod($tmp,0644))throw new RuntimeException('Atomic repair failed.');
        $cache=sr_prepare_code_replacement($tmp,$dst);if(!rename($tmp,$dst))throw new RuntimeException('Atomic repair failed.');sr_verify_code_replacement($dst,$cache);
        clearstatcache(true,$dst);$actual=$readMap();$actual[$rel]=(string)hash_file('sha256',$dst);$verifyTrees($actual);if(!hash_equals($raw,sr_read_exact($state,4194304)))throw new RuntimeException('Repair readback differs.');
    }finally{if(is_file($tmp))@unlink($tmp);}
}

// Independent Recovery intentionally cannot import a potentially damaged
// product preflight class. Keep this small cache guard equivalent to the
// Routine policy, without introducing another dependency or global reset.
function sr_code_cache_active(string $path):bool{
    if(PHP_SAPI==='cli'||PHP_SAPI==='phpdbg'||!preg_match('/\.(?:php[0-9]*|phtml)$/iD',$path))return false;
    $b=static fn(string $n):?bool=>filter_var(ini_get($n),FILTER_VALIDATE_BOOLEAN,FILTER_NULL_ON_FAILURE);
    if((string)ini_get('opcache.preload')!=='')throw new RuntimeException('Recovery cache preload is unsupported.');
    if(!extension_loaded('Zend OPcache')||(ini_get('opcache.enable')!==false&&$b('opcache.enable')===false))return false;
    $s=function_exists('opcache_get_status')?@opcache_get_status(false):false;
    if(!is_array($s)||($s['opcache_enabled']??false)!==true||($s['restart_pending']??true)!==false||($s['restart_in_progress']??true)!==false||$b('opcache.validate_timestamps')!==true||(string)ini_get('opcache.revalidate_freq')!=='0'||(string)ini_get('opcache.file_cache')!==''||$b('opcache.file_cache_only')!==false||$b('opcache.enable_file_override')!==false||$b('opcache.use_cwd')!==true||(string)ini_get('opcache.restrict_api')!==''||!function_exists('opcache_invalidate'))throw new RuntimeException('Recovery PHP cache is not qualified.');
    return true;
}
function sr_prepare_code_replacement(string $tmp,string $dst):bool{
    if(!sr_code_cache_active($dst))return false;
    clearstatcache(true,$dst);$old=@lstat($dst);$now=time();
    if($old!==false&&(($old['mode']&0170000)!==0100000||$old['nlink']!==1||$old['mtime']>$now+120||!@opcache_invalidate($dst,true)))throw new RuntimeException('Previous Recovery opcode invalidation failed.');
    $stamp=max($now,$old===false?$now:$old['mtime']+1);if(!@touch($tmp,$stamp))throw new RuntimeException('Recovery timestamp update failed.');
    clearstatcache(true,$tmp);if(@filemtime($tmp)!==$stamp)throw new RuntimeException('Recovery timestamp verification failed.');
    $f=@fopen($tmp,'rb');if(!is_resource($f))throw new RuntimeException('Recovery cache sync failed.');try{if(!fsync($f))throw new RuntimeException('Recovery cache sync failed.');}finally{fclose($f);}
    return true;
}
function sr_verify_code_replacement(string $dst,bool $active):void{clearstatcache(true,$dst);if($active&&!@opcache_invalidate($dst,true))throw new RuntimeException('Recovery replacement cache invalidation failed.');}

function sr_redirect(): never{header('Location: '.((string)($_SERVER['SCRIPT_NAME']??'/recovery.php')),true,303);exit;}

