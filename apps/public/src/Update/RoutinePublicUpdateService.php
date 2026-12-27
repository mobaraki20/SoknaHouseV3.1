<?php
declare(strict_types=1);
namespace Sokna\PublicEdge\Update;

use Sokna\PublicEdge\Emergency\PublicUpdateException;
use Throwable;
use ZipArchive;

/**
 * Common Public updater used by authenticated Routine and managed Emergency.
 * The independent recovery entry remains outside this engine.
 */
final class RoutinePublicUpdateService
{
    private const FORMAT='sokna-public-delta-v2';
    private const STATE_FORMAT='sokna-public-routine-update-state-v2';
    private const MANAGED_TREE_POLICY='sokna-public-runtime-excluded-v1';
    private const LEGACY_ORIGIN='3.0.0-g3.6-workspace.35jo-disaster-recovery-qa-20261202';
    private const LEGACY_PRODUCT_TREE='3accb530e773450296e4c8bfbb668774bb9fe0974919015ef894cb54f054c253';
    private const MAX_FILES=12000;
    private const MAX_EXPANDED=536870912;
    private const MAX_PACKAGE=67108864;
    private const MAX_CHUNK=524288;
    private const STABLE_PREFIXES=['emergency.php','src/Emergency/','resources/update-trust-v1.json','resources/H297_MENU_PRODUCT_MODEL_V2.json','resources/MAINTENANCE_V4_S7E5D1B2A_OWNER_HOOKS.json','resources/MAINTENANCE_V4_S7E5D1B_SHARED_OWNER_PROTOCOL.json'];
    /** Legacy JX business/maintenance resources retained byte-for-byte, never replaced by the new release. */
    private const PRESERVED_RUNTIME_FILES=['resources/H297_MENU_PRODUCT_MODEL_V2.json','resources/MAINTENANCE_V4_S7E5D1B2A_OWNER_HOOKS.json','resources/MAINTENANCE_V4_S7E5D1B_SHARED_OWNER_PROTOCOL.json'];
    private const RECOVERY_OWNER_PREFIXES=['recovery.php','src/Recovery/'];
    /** @var null|callable */ private $health;
    /** @var null|callable */ private $migrate;
    /** @var null|callable */ private $migrationPending;
    private const RECOVERY_SERVICE='src/Recovery/StableRecoveryService.php';

    public function __construct(
        private readonly string $componentRoot,
        private readonly string $storageRoot,
        private readonly string $trustFile,
        ?callable $health=null,
        ?callable $migrate=null,
        ?callable $ownerHook=null,
        ?callable $migrationPending=null,
        private readonly ?\Closure $labDrain=null,
        private readonly ?\Closure $labBackup=null,
        private readonly ?\Closure $labVerify=null,
        private readonly ?\Closure $environmentPreflight=null,
        private readonly ?\Closure $labAbortRestore=null,
        private readonly ?array $firstHopPublisherGenesis=null,
    ){$this->health=$health;$this->migrate=$migrate;$this->migrationPending=$migrationPending;
        // Keep the historical positional argument for existing callers, but never
        // introduce an external lifecycle owner: the shared journal is authoritative.
        if($ownerHook!==null)throw new \InvalidArgumentException('external lifecycle owner is not supported');
        $hooks=(int)($this->labDrain!==null)+(int)($this->labBackup!==null)+(int)($this->labVerify!==null);
        if($hooks!==0&&$hooks!==3)throw new \InvalidArgumentException('complete lab hooks required');
    }

    /** Same runtime wiring for the ordinary and first-hop owners. The optional
     * launcher pin grants only preflight route recognition, not mutation rights. */
    public static function fromInstallation(string $root,string $storage,\Sokna\PublicEdge\Core\Config $config,\Sokna\PublicEdge\Backup\PublicUpdateDbBackupProvider $provider,callable $health,callable $migrate,callable $pending,?string $firstHopEntrySha=null,?array $firstHopPublisherGenesis=null):self
    {
        return new self($root,$storage,$root.'/resources/update-trust-v1.json',$health,$migrate,null,$pending,
            labDrain:fn(string $tx,callable $work):mixed=>\Sokna\PublicEdge\Core\PublicLifecycleAdmission::owner($storage,fn()=> $provider->drain($tx,$work)),
            labBackup:fn(array $ctx):mixed=>\Sokna\PublicEdge\Core\PublicLifecycleAdmission::owner($storage,fn()=> $provider->prepare($ctx)),
            labVerify:fn(array $ctx):mixed=>\Sokna\PublicEdge\Core\PublicLifecycleAdmission::owner($storage,fn()=> $provider->verify($ctx)),
            environmentPreflight:function(string $phase,int $bytes,array $files,array $deletes,string $source)use($root,$storage,$provider,$config,$firstHopEntrySha):array {
                if(!class_exists(PublicUpdatePreflight::class,false))require_once $root.'/src/Update/PublicUpdatePreflight.php';
                return PublicUpdatePreflight::inspect($root,$storage,$config->string('app.base_path'),$phase,$bytes,$files,$deletes,fn():array=>$provider->inspect(['source_version'=>$source]),$firstHopEntrySha);
            },
            labAbortRestore:fn(array $ctx,bool $drained):mixed=>\Sokna\PublicEdge\Core\PublicLifecycleAdmission::owner($storage,fn()=> $provider->abortRestore($ctx,$drained)),
            firstHopPublisherGenesis:$firstHopPublisherGenesis);
    }

    /** Only the fresh Setup path may establish an initial ledger. The manifest
     * is emitted by the clean release factory, not generated from host files.
     * JX-era host-owned resources may still be listed in its old managed group;
     * preserve those exact bytes while moving them outside the new managed tree. */
    public function verifyFreshInstallBaseline(): string
    {
        $root=rtrim($this->componentRoot,"\\/");
        $p=$root.'/tools/clean-install-identity-v1.json';$raw=@file_get_contents($p);
        if(is_link($p)||!is_string($raw)||strlen($raw)>1000000)throw new PublicUpdateException('clean_identity_missing','Clean package identity is missing or unreadable.',409);
        try{$m=json_decode($raw,true,64,JSON_THROW_ON_ERROR);}catch(Throwable){throw new PublicUpdateException('clean_identity_invalid','Clean package identity is malformed.',409);}
        $version=$this->currentVersion();
        if(!is_array($m)||($m['format']??'')!=='sokna-public-clean-install-identity-v1'||($m['managed_tree_policy']??null)!==self::MANAGED_TREE_POLICY||($m['component']??'')!=='public-edge'||($m['version']??'')!==$version||$version==='unknown'||!is_array($m['files']??null)||!is_array($m['protected_files']??null))throw new PublicUpdateException('clean_identity_invalid','Clean package identity does not match the installed release.',409);
        $seen=[];$expected=[];$legacyFiles=[];$protected=[];$preservedRuntime=[];
        foreach(['files','protected_files'] as $group){
            foreach($m[$group] as $entry){
                if(!is_array($entry)||!is_string($entry['path']??null)||!is_string($entry['sha256']??null)||!is_int($entry['size']??null))throw new PublicUpdateException('clean_identity_invalid','Invalid clean file record.',409);
                $rel=$this->safeRelative($entry['path']);$full=$root.'/'.$rel;$isPreserved=in_array($rel,self::PRESERVED_RUNTIME_FILES,true);
                $groupMismatch=(($group==='protected_files')!==$this->stable($rel));
                if($rel!==$entry['path']||isset($seen[$rel])||$this->runtimeExcluded($rel)||$this->sourceExcluded($rel)||($groupMismatch&&!($group==='files'&&$isPreserved))||!preg_match('/^[a-f0-9]{64}$/D',$entry['sha256'])||$entry['size']<0)throw new PublicUpdateException('clean_identity_invalid','Invalid or duplicate clean file record.',409);
                $real=realpath($full);
                if($real===false||$real!==$full||is_link($full)||!is_file($full)||(int)filesize($full)!==$entry['size']||!hash_equals($entry['sha256'],(string)hash_file('sha256',$full)))throw new PublicUpdateException('clean_identity_mismatch','Clean package file differs from its manifest.',409,['path'=>$rel]);
                $seen[$rel]=true;
                if($group==='files'){$legacyFiles[$rel]=$entry['sha256'];if($isPreserved)$preservedRuntime[$rel]=$entry['sha256'];else $expected[$rel]=$entry['sha256'];}
                else $protected[$rel]=$entry['sha256'];
            }
        }
        ksort($expected,SORT_STRING);ksort($legacyFiles,SORT_STRING);ksort($protected,SORT_STRING);ksort($preservedRuntime,SORT_STRING);
        $actual=$this->managedFileMap($root);$tree=$this->treeDigest($actual);
        if($expected!==$actual||!hash_equals((string)($m['managed_tree_sha256']??''),$this->treeDigest($legacyFiles)))throw new PublicUpdateException('clean_identity_mismatch','Clean managed tree differs from the package.',409);
        $actualProtected=[];$it=new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root,\FilesystemIterator::SKIP_DOTS));
        foreach($it as $f){if(!$f->isFile())continue;$rel=str_replace('\\','/',substr($f->getPathname(),strlen($root)+1));if($this->stable($rel))$actualProtected[$rel]=(string)hash_file('sha256',$f->getPathname());}
        $protectedInventory=$protected+$preservedRuntime;ksort($protectedInventory,SORT_STRING);ksort($actualProtected,SORT_STRING);
        if($protected===[]||$actualProtected!==$protectedInventory)throw new PublicUpdateException('clean_identity_mismatch','Clean protected and preserved file inventory differs from the package.',409);
        $identity=$this->readJson($root.'/resources/release-identity-v1.json');$prov=$this->readJson($root.'/resources/build-provenance.json');$canon=hash_init('sha256');$count=0;
        foreach($legacyFiles as $rel=>$digest){if(in_array($rel,['resources/build-provenance.json','resources/release-identity-v1.json'],true))continue;$count++;hash_update($canon,$rel."\0".(string)filesize($root.'/'.$rel)."\0".$digest."\n");}
        if(($identity['component']??'')!=='public-edge'||($identity['version']??'')!==$version||($prov['version']??'')!==$version||($identity['release_set_id']??'')!==($prov['release_set_id']??null)||($identity['source']['managed_file_count']??null)!==count($legacyFiles)||($identity['source']['canonical_file_count']??null)!==$count||!hash_equals((string)($identity['source']['canonical_tree_sha256']??''),hash_final($canon)))throw new PublicUpdateException('clean_identity_mismatch','Clean release metadata differs from verified source.',409);
        return $tree;
    }

    public function initializeFreshInstallBaseline(string $verifiedTree): void
    {
        $this->withSharedLifecycleLock(function()use($verifiedTree){
            $root=rtrim($this->componentRoot,"\\/");$storage=rtrim($this->storageRoot,"\\/");$state=$this->root().'/state.json';
            foreach([$root.'/install.lock',$state,$storage.'/emergency/update/state.json',$this->maintenanceLockPath()] as $path){if(file_exists($path)||is_link($path))throw new PublicUpdateException('clean_baseline_existing_state','Existing installation or lifecycle evidence cannot be replaced by Setup.',409);}
            // Never adopt existing staged/recovery state, even if its state.json vanished.
            if(count(array_diff(scandir($this->root())?:[],['.','..']))!==0)throw new PublicUpdateException('clean_baseline_existing_state','Existing Routine artifacts cannot be adopted by fresh Setup.',409);
            $tree=$this->verifyFreshInstallBaseline();if(!hash_equals($verifiedTree,$tree))throw new PublicUpdateException('clean_identity_mismatch','Package changed during fresh installation.',409);
            $s=$this->state();$s['active_product_tree_sha256']=$tree;$s['active_managed_tree_sha256']=$this->legacyRecoveryDigest();$s['active_recovery_sha256']=(string)hash_file('sha256',$this->componentRoot.'/'.self::RECOVERY_SERVICE);$this->event($s,'clean_install_baseline',$this->currentVersion(),'setup',['managed_tree_sha256'=>$tree]);$this->save($s);
        });
    }

    /** Advertised only by Public owners that strictly enforce the multi-baseline contract. */
    public function supportsStrictMultiBaselineV1(): bool { return true; }

    public function snapshot(): array
    {
        return $this->snapshotFromState($this->state());
    }

    /** Existing Emergency console presentation only. The actual committed ledger
     * remains unchanged; a continuation still verifies the original receipt. */
    public function snapshotForEmergencyConsole(): array
    {
        $s=$this->state();$view=$this->snapshotFromState($s);
        if(!$this->hasLabPendingUnlock($s))return $view;
        $identity=$this->maintenanceReleaseIdentity($s,$view);
        $view['pending_verification']=['transaction_id'=>$identity['transaction_id'],'version'=>$identity['version'],
            'previous_version'=>$s['previous_version'],'target_tree_sha256'=>$identity['tree'],'recovery_id'=>$identity['recovery_id'],
            'strict_multibaseline_v1'=>$identity['strict_multibaseline_v1'],'maintenance_release_pending'=>true];
        return $view;
    }

    /** Same exact read-only identity for the Local and frozen Emergency presentation. */
    private function maintenanceReleaseIdentity(array $s,array $view): array
    {
        $tx=$s['lab_db_backup_unlock_tx']??null;$u=$s['lab_db_backup_unlock']??null;
        $c=is_array($u)?($u['context']??null):null;
        $strict=is_array($u)?($u['strict_multibaseline_v1']??null):null;
        if(!is_string($tx)||!preg_match('/\A[0-9]{8}-[0-9]{6}-[a-f0-9]{10}\z/',$tx)
            ||!is_array($c)||!is_bool($strict)||($c['transaction_id']??null)!==$tx
            ||!is_bool($u['external_readback_required']??null)
            ||($s['managed_tree_policy']??null)!==self::MANAGED_TREE_POLICY
            ||$s['pending_verification']!==null||$s['activation_journal']!==null||$s['staged']!==null||$s['db_forward_fence']!==null)
            throw new \RuntimeException('lab_backup_postcommit_state_invalid');
        $target=$c['target_version']??null;$source=$c['source_version']??null;
        $tree=$c['target_tree']??null;$hash=$c['package_sha256']??null;$rid=$c['file_recovery_id']??null;
        if(!is_string($target)||!preg_match('/\A[A-Za-z0-9][A-Za-z0-9._+-]{0,95}\z/',$target)
            ||!is_string($source)||$source===$target||!is_string($tree)||!preg_match('/\A[a-f0-9]{64}\z/',$tree)
            ||!is_string($hash)||!preg_match('/\A[a-f0-9]{64}\z/',$hash)
            ||!is_string($rid)||!preg_match('/\A[0-9]{8}-[0-9]{6}-[a-f0-9]{8}\z/',$rid)
            ||($s['active_version']??null)!==$target||($s['previous_version']??null)!==$source
            ||$view['current_version']!==$target||$view['managed_tree_sha256']!==$tree
            ||($s['active_product_tree_sha256']??null)!==$tree
            ||($s['active_managed_tree_sha256']??null)!==$this->legacyRecoveryDigest())
            throw new \RuntimeException('lab_backup_postcommit_target_unproven');
        $package=$this->stageDir($target,$hash).'/package.zip';
        if(!is_file($package)||is_link($package)||!hash_equals($hash,(string)hash_file('sha256',$package)))
            throw new \RuntimeException('lab_backup_changed_stage');
        // Validate ownership if the original marker is still present. An absent
        // marker is a supported post-commit interruption, not evidence of success.
        $this->labOwnedMarker($tx);
        return ['transaction_id'=>$tx,'version'=>$target,'tree'=>$tree,'package_sha256'=>$hash,
            'strict_multibaseline_v1'=>$strict,'recovery_id'=>$rid];
    }

    private function snapshotFromState(array $s): array
    {
        $bridge=($s['managed_tree_policy']??null)!==self::MANAGED_TREE_POLICY;$managed=$bridge?$this->legacyRecoveryDigest():$this->managedTreeDigest();$expected=trim((string)($s[$bridge?'active_managed_tree_sha256':'active_product_tree_sha256']??''));
        $diskVersion=$this->currentVersion();
        $emergencyState=$this->readJson(rtrim($this->storageRoot,"\\/").'/emergency/update/state.json');
        $emergencyVersion=trim((string)($emergencyState['active_version']??''));
        $externalPending=$emergencyVersion!==''&&hash_equals($emergencyVersion,$diskVersion)
            &&(!hash_equals((string)($s['active_version']??''),$diskVersion)||$expected===''||!hash_equals($expected,$managed));
        $view=[
            'protocol'=>2,
            'format'=>self::FORMAT,
            'managed_tree_policy'=>$bridge?null:self::MANAGED_TREE_POLICY,
            'legacy_bridge_commit'=>$s['legacy_bridge_commit']??null,
            'current_version'=>$this->currentVersion(),
            'managed_tree_sha256'=>$managed,
            'expected_managed_tree_sha256'=>$expected,
            'managed_tree_matches_expected'=>(($s['bridge_unlock_pending']??false)===true||$this->hasLabPendingUnlock($s))?false:($expected===''?null:hash_equals($expected,$managed)),
            'bridge_unlock_pending'=>($s['bridge_unlock_pending']??false)===true,
            'maintenance_release_pending'=>$this->hasLabPendingUnlock($s),
            'active_version'=>(string)($s['active_version']??$this->currentVersion()),
            'previous_version'=>(string)($s['previous_version']??''),
            'lkg_recovery_id'=>(string)($s['lkg_recovery_id']??''),
            'staged'=>$s['staged']??null,
            'pending_verification'=>$s['pending_verification']??null,
            'activation_journal'=>$s['activation_journal']??null,
            'db_forward_fence'=>$s['db_forward_fence']??null,
            'interrupted_activation'=>is_array($s['activation_journal']??null)&&!is_array($s['pending_verification']??null),
            'history'=>array_slice(array_reverse((array)($s['history']??[])),0,30),
            'upload'=>['max_package_bytes'=>self::MAX_PACKAGE,'max_chunk_bytes'=>self::MAX_CHUNK,'resumable'=>true],
            'lifecycle'=>['version'=>3,'recovery'=>'differential-preimage','stage_identity'=>'version+package_sha256','bounded_io_retries'=>true,'stable_recovery_owner'=>'/recovery.php'],
            'unified_package_format'=>'sokna-component-package-v1',
            'unified_full_v1_supported'=>true,
            'emergency_state_reconciliation_pending'=>$externalPending,
            'emergency_active_version'=>$emergencyVersion,
            'signature_policy'=>'not_required_for_operator_upload',
        ];
        $view['maintenance_release_resume']=null;
        if($view['maintenance_release_pending']){
            try{
                $identity=$this->maintenanceReleaseIdentity($s,$view);
                unset($identity['recovery_id']);
                $view['maintenance_release_resume']=$identity;
            }catch(\RuntimeException){/* Keep pending visible, but do not authorize an unproven continuation. */}
        }
        return $view;
    }

    /** Real HTTP owners must supply the production inspector. Existing isolated
     * CLI fixtures without a production factory do not qualify web operation. */
    private function requireEnvironment(string $phase,int $size,array $files=[],array $deletes=[]):?array
    {
        $http=PHP_SAPI!=='cli'&&PHP_SAPI!=='phpdbg';
        if($this->environmentPreflight===null){
            if($http)throw new PublicUpdateException('public_update_preflight_missing','Update environment inspector is unavailable.',503);
            return null;
        }
        if(!class_exists(PublicUpdatePreflight::class,false))require_once __DIR__.'/PublicUpdatePreflight.php';
        $receipt=($this->environmentPreflight)($phase,$size,$files,$deletes,$this->currentVersion());
        if(!is_array($receipt))throw new PublicUpdateException('public_update_preflight_missing','Update environment receipt is unavailable.',503);
        PublicUpdatePreflight::assertReady($receipt);
        return $receipt;
    }

    /** @return array{upload_id:string,received_bytes:int,size_bytes:int,complete:bool} */
    public function beginUpload(string $packageSha256,int $sizeBytes,string $actor='local'): array
    {
        $this->requireNoLabPendingUnlock($this->readJson($this->root().'/state.json'));
        $sha=strtolower(trim($packageSha256));
        if(!preg_match('/^[a-f0-9]{64}$/D',$sha))throw new PublicUpdateException('invalid_package_hash','Package SHA256 is invalid.',422);
        if($sizeBytes<100||$sizeBytes>self::MAX_PACKAGE)throw new PublicUpdateException('package_too_large','Package size is invalid or exceeds the routine update limit.',413);
        $this->requireEnvironment('upload_start',$sizeBytes);
        $this->cleanupUploads();
        $id=$sha;
        $metaPath=$this->uploadMeta($id);$part=$this->uploadPart($id);
        $meta=$this->readJson($metaPath);
        if($meta!==[]&&((string)($meta['sha256']??'')!==$sha||(int)($meta['size_bytes']??0)!==$sizeBytes)){
            @unlink($part);@unlink($metaPath);$meta=[];
        }
        if($meta===[]){
            $this->mkdir(dirname($part));
            if(file_put_contents($part,'',LOCK_EX)===false)throw new PublicUpdateException('upload_storage_failed','Update upload storage is unavailable.',500);
            @chmod($part,0600);
            $meta=['format'=>'sokna-public-upload-v2','upload_id'=>$id,'sha256'=>$sha,'size_bytes'=>$sizeBytes,'created_at'=>gmdate('c'),'updated_at'=>gmdate('c'),'actor_hint'=>substr($actor,0,120)];
            $this->writeJson($metaPath,$meta);
        }
        clearstatcache(true,$part);
        $received=is_file($part)?(int)filesize($part):0;
        if($received>$sizeBytes){@unlink($part);@unlink($metaPath);throw new PublicUpdateException('upload_state_invalid','Stored upload exceeds declared size.',409);}
        return ['upload_id'=>$id,'received_bytes'=>$received,'size_bytes'=>$sizeBytes,'complete'=>$received===$sizeBytes];
    }

    /** @return array{upload_id:string,received_bytes:int,size_bytes:int,complete:bool} */
    public function appendUploadChunk(string $uploadId,int $offset,string $chunkBase64,string $chunkSha256): array
    {
        $this->requireNoLabPendingUnlock($this->readJson($this->root().'/state.json'));
        $id=$this->safeUploadId($uploadId);$meta=$this->readJson($this->uploadMeta($id));$part=$this->uploadPart($id);
        if(($meta['format']??'')!=='sokna-public-upload-v2'||!is_file($part))throw new PublicUpdateException('upload_missing','Routine update upload was not started.',404);
        $size=(int)($meta['size_bytes']??0);$bytes=base64_decode($chunkBase64,true);
        if(!is_string($bytes)||$bytes==='')throw new PublicUpdateException('invalid_chunk','Upload chunk is invalid.',422);
        $len=strlen($bytes);if($len>self::MAX_CHUNK)throw new PublicUpdateException('chunk_too_large','Upload chunk exceeds the allowed size.',413);
        $want=strtolower(trim($chunkSha256));if(!preg_match('/^[a-f0-9]{64}$/D',$want)||!hash_equals($want,hash('sha256',$bytes)))throw new PublicUpdateException('chunk_hash_mismatch','Upload chunk hash does not match.',422);
        if($offset<0||$offset+$len>$size)throw new PublicUpdateException('chunk_range_invalid','Upload chunk range is invalid.',422);
        clearstatcache(true,$part);
        $current=(int)filesize($part);
        if($offset<$current){
            // Idempotent retry after a lost response: accept only if the exact
            // bytes already stored at this offset match this chunk.
            if($offset+$len>$current)throw new PublicUpdateException('upload_offset_mismatch','Upload must resume at the server offset.',409,['expected_offset'=>$current]);
            $fh=fopen($part,'rb');if(!is_resource($fh))throw new PublicUpdateException('upload_read_failed','Stored upload cannot be read.',500);
            fseek($fh,$offset);$existing=(string)fread($fh,$len);fclose($fh);
            if(!hash_equals($want,hash('sha256',$existing)))throw new PublicUpdateException('upload_offset_conflict','Retried chunk differs from stored bytes.',409,['expected_offset'=>$current]);
            return ['upload_id'=>$id,'received_bytes'=>$current,'size_bytes'=>$size,'complete'=>$current===$size];
        }
        if($offset!==$current)throw new PublicUpdateException('upload_offset_mismatch','Upload must resume at the server offset.',409,['expected_offset'=>$current]);
        $fh=fopen($part,'ab');if(!is_resource($fh))throw new PublicUpdateException('upload_write_failed','Stored upload cannot be extended.',500);
        $next=$offset+$len;
        try{
            if(flock($fh,LOCK_EX)!==true)throw new PublicUpdateException('upload_write_failed','Upload chunk could not be stored.',500);
            $written=fwrite($fh,$bytes);if($written!==$len||fflush($fh)!==true)throw new PublicUpdateException('upload_write_failed','Upload chunk could not be stored.',500);
            $stat=fstat($fh);$stored=is_array($stat)?(int)($stat['size']??-1):-1;
            if($stored!==$next)throw new PublicUpdateException('upload_write_size_mismatch','Stored upload size did not advance as expected.',500,['expected_offset'=>$next,'stored_size'=>$stored]);
        }finally{@flock($fh,LOCK_UN);fclose($fh);}
        clearstatcache(true,$part);
        $meta['updated_at']=gmdate('c');$this->writeJson($this->uploadMeta($id),$meta);
        return ['upload_id'=>$id,'received_bytes'=>$next,'size_bytes'=>$size,'complete'=>$next===$size];
    }

    public function finishUpload(string $uploadId,string $actor='local',?bool $requireStrictMultiBaseline=null): array
    {
        $this->requireNoLabPendingUnlock($this->readJson($this->root().'/state.json'));
        $id=$this->safeUploadId($uploadId);$meta=$this->readJson($this->uploadMeta($id));$part=$this->uploadPart($id);
        if(($meta['format']??'')!=='sokna-public-upload-v2'||!is_file($part))throw new PublicUpdateException('upload_missing','Routine update upload is missing.',404);
        $size=(int)($meta['size_bytes']??0);clearstatcache(true,$part);$received=(int)filesize($part);if($received!==$size)throw new PublicUpdateException('upload_incomplete','Routine update upload is incomplete.',409,['received_bytes'=>$received,'size_bytes'=>$size]);
        $want=(string)($meta['sha256']??'');$got=hash_file('sha256',$part);if(!is_string($got)||!hash_equals($want,$got))throw new PublicUpdateException('package_hash_mismatch','Uploaded package SHA256 does not match.',422);
        try{$staged=$this->stageUploadedDeltaZip($part,$actor,$requireStrictMultiBaseline);}finally{@unlink($part);@unlink($this->uploadMeta($id));}
        return $staged;
    }

    public function stageUploadedDeltaZip(string $zipPath,string $actor='local',?bool $requireStrictMultiBaseline=null): array
    {
        return $this->withSharedLifecycleLock(function() use ($zipPath,$actor,$requireStrictMultiBaseline) {
        $this->requireNewActivationAllowed($this->state());
        if(PHP_VERSION_ID<80200||!class_exists(ZipArchive::class))$this->requireEnvironment('stage',max(0,(int)@filesize($zipPath)));
        $meta=$this->verifyZip($zipPath);$m=(array)$meta['manifest'];$version=(string)$m['version'];
        $isStrict=(bool)(($m['provenance']??[])['strict_multibaseline_v1']??false);
        // An authenticated old v2 transport is still not the universal-v3 protocol.
        // Reject BEFORE publishing a stage, even when source/tree and signature match.
        if($requireStrictMultiBaseline!==null && $requireStrictMultiBaseline!==$isStrict)
            throw new PublicUpdateException('public_update_protocol_mismatch',
                'This Public update must use its declared routine transport protocol.',409);
        $this->assertBaseline($m);
        $preflight=$this->requireEnvironment('stage',(int)filesize($zipPath),(array)$m['files'],(array)$m['deletes']);
        $hash=hash_file('sha256',$zipPath);$target=$this->stageDir($version,$hash);
        if(!is_dir($target)){
            $tmp=$target.'.staging-'.bin2hex(random_bytes(4));$this->removeTree($tmp);$this->mkdir($tmp.'/payload');
            $this->extractPayload($zipPath,$tmp.'/payload',(array)($m['files']??[]),(array)($meta['payload_overrides']??[]));
            $this->copyFileWithRetry($zipPath,$tmp.'/package.zip','stage_package','package.zip',0600);
            $this->writeJson($tmp.'/manifest.json',$m);$this->writeJson($tmp.'/package.json',['package_sha256'=>$hash,'signature_status'=>$meta['signature_status'],'staged_at'=>gmdate('c')]);
            $this->verifyDirectory($tmp.'/payload',(array)($m['files']??[]));
            $this->renameWithRetry($tmp,$target,'stage_publish',$version);
        }else{
            $old=$this->readJson($target.'/package.json');
            if(in_array($old['format']??null,['sokna-first-hop-private-stage-v1','sokna-foundation-private-stage-v1'],true))throw new PublicUpdateException('first_hop_stage_not_ordinary','Private first-hop preparation is not an ordinary staged update.',409);
            if(($old['package_sha256']??'')!==$hash)throw new PublicUpdateException('staged_hash_identity_mismatch','Hash-keyed routine stage identity is inconsistent.',500,['version'=>$version,'package_sha256'=>$hash]);
            if(isset($m['provenance']['host_handler_v1'])||$this->recoveryServiceChanges((array)$m['files'])){
                if($this->readJson($target.'/manifest.json')!==$m)throw new PublicUpdateException('host_handler_stage_mismatch','Staged successor differs from the original package.',409);
                $this->verifyDirectory($target.'/payload',(array)$m['files']);
            }
        }
        $s=$this->state();$s['staged']=['version'=>$version,'base_version'=>(string)(($m['base']??[])['version']??''),'base_tree_sha256'=>(string)(($m['base']??[])['managed_tree_sha256']??''),'target_tree_sha256'=>(string)(($m['target']??[])['managed_tree_sha256']??''),'package_sha256'=>$hash,'stage_key'=>$version.'/'.$hash,'signature_status'=>$meta['signature_status'],
            'strict_multibaseline_v1'=>(bool)(($m['provenance']??[])['strict_multibaseline_v1']??false),
            'staged_at'=>gmdate('c')];
        if(isset($m['provenance']['host_handler_v1']))$s['staged']['host_handler_v1']=$m['provenance']['host_handler_v1'];
        if($preflight!==null)$s['staged']['environment_preflight']=$preflight;
        $this->event($s,'stage',$version,$actor,['package_sha256'=>$hash]);$this->save($s);return $s['staged'];
        });
    }

    private function requireNewActivationAllowed(array $s): void
    {
        $this->requireNoLabPendingUnlock($s);
        if(is_array($s['db_forward_fence']??null))
            throw new PublicUpdateException('db_forward_recovery_required','Existing DB-forward protection must be resolved before staging.',409);
        if(($s['bridge_unlock_pending']??false)===true)throw new PublicUpdateException('legacy_bridge_unlock_pending','Committed bridge maintenance release is pending.',409);
        if(is_array($s['pending_verification']??null)||is_array($s['activation_journal']??null))
            throw new PublicUpdateException('routine_activation_in_progress','Existing activation must finish before staging a new package.',409);
    }

    /** Apply staged delta while keeping the public maintenance gate closed. */
    public function activateStaged(string $actor='local'): array
    {
        return $this->withSharedLifecycleLock(function() use ($actor) {

        $s=$this->state();
        if(isset($s['activation_journal']['first_hop_v1'])||isset($s['staged']['first_hop_v1']))throw new PublicUpdateException('first_hop_owner_required','Use the exact authenticated first-hop entry.',409);
        $this->assertNoFoundationFileTransaction($s);
        $this->requireNoLabPendingUnlock($s);
        if(\Sokna\PublicEdge\Core\PublicLifecycleAdmission::isHttp()&&$this->labDrain===null)throw new \RuntimeException('db_update_backup_provider_required');
        if($this->labDrain!==null&&($s['managed_tree_policy']??null)!==self::MANAGED_TREE_POLICY)throw new \RuntimeException('lab_backup_requires_managed_baseline');
        if(is_array($s['db_forward_fence']??null))throw new PublicUpdateException('db_forward_recovery_required','Existing DB-forward protection must be resolved before activation.',409);
        if(is_array($s['pending_verification']??null))throw new PublicUpdateException('verification_pending','A Public update is awaiting Local verification.',409);
        $journal=(array)($s['activation_journal']??[]);
        if($journal!==[]){
            $phase=(string)($journal['phase']??'');
            $rid=(string)($journal['recovery_id']??'');
            // A crash during recovery preparation cannot have mutated the live
            // component tree. Clear that stale pre-mutation journal and retry.
            if($phase==='recovery_prepare'&&$rid===''){$s['activation_journal']=null;$this->save($s);}
            elseif($phase==='db_backup_prepare')$this->reconcileLabPreapply($actor);
            else throw new PublicUpdateException('activation_recovery_required','An interrupted Public activation must be rolled back before another activation.',409,['journal'=>$journal]);
        }
        $s=$this->state();$staged=(array)($s['staged']??[]);$version=(string)($staged['version']??'');if($version==='')throw new PublicUpdateException('nothing_staged','No routine Public delta is staged.',409);
        if($version===$this->currentVersion())throw new PublicUpdateException('same_version_not_delta_upgrade','Routine delta activation requires a new target version.',409);
        $hash=(string)($staged['package_sha256']??'');$dir=$this->resolveStageDir($version,$hash);$m=$this->readJson($dir.'/manifest.json');$this->assertBaseline($m);$this->verifyDirectory($dir.'/payload',(array)($m['files']??[]));
        // Re-derive the composed bytes from the original operator-selected ZIP;
        // never accept a staged host override on its own authority.
        if(isset($staged['host_handler_v1'])||isset($m['provenance']['host_handler_v1'])||$this->recoveryServiceChanges((array)$m['files'])){
            if(!hash_equals($hash,(string)hash_file('sha256',$dir.'/package.zip')))throw new PublicUpdateException('staged_hash_identity_mismatch','Original staged package hash differs.',409);
            $wire=$this->verifyZip($dir.'/package.zip');
            if($wire['manifest']!==$m||($m['provenance']['host_handler_v1']??null)!==($staged['host_handler_v1']??null)||($m['target']['managed_tree_sha256']??null)!==($staged['target_tree_sha256']??null))throw new PublicUpdateException('host_handler_stage_mismatch','Staged successor differs from the verified original package.',409);
        }
        $preflight=$this->requireEnvironment('activate_prepare',(int)filesize($dir.'/package.zip'),(array)$m['files'],(array)$m['deletes']);
        $old=$this->currentVersion();$targetTree=(string)(($m['target']??[])['managed_tree_sha256']??'');$tx=gmdate('Ymd-His').'-'.bin2hex(random_bytes(5));
        $s=$this->state();$s['active_managed_tree_sha256']=$this->legacyRecoveryDigest();$s['activation_journal']=['transaction_id'=>$tx,'version'=>$version,'previous_version'=>$old,'target_tree_sha256'=>$targetTree,'recovery_id'=>'','phase'=>'recovery_prepare','started_at'=>gmdate('c')];$this->save($s);
        try{
            $recovery=$this->createRecoveryPoint('before_activate_'.$version,$actor,(array)($m['files']??[]),(array)($m['deletes']??[]),$tx);
        }catch(Throwable $e){
            $s=$this->state();$s['activation_journal']=null;$this->event($s,'recovery_prepare_failed',$version,$actor,['transaction_id'=>$tx,'error_code'=>$e instanceof PublicUpdateException?$e->errorCode:'exception']);$this->save($s);
            if($e instanceof PublicUpdateException)throw $e;throw new PublicUpdateException('recovery_preflight_failed','Routine recovery preparation failed before any live mutation.',500,['transaction_id'=>$tx]);
        }
        $s=$this->state();if(!hash_equals((string)$s['active_managed_tree_sha256'],(string)$recovery['managed_tree_sha256']))throw new PublicUpdateException('legacy_recovery_runtime_drift','Host configuration changed during recovery preparation.',409);if($preflight!==null)$s['activation_journal']['environment_preflight']=$preflight;$s['activation_journal']['recovery_id']=(string)$recovery['id'];if($this->recoveryServiceChanges((array)$m['files'])){
            $recoveryDir=$this->root().'/recovery-points/'.$recovery['id'];$pin=hash_file('sha256',$recoveryDir.'/manifest.json');$oldEntry=array_column($recovery['entries'],null,'path')[self::RECOVERY_SERVICE]??[];
            if(!is_string($pin)||($oldEntry['existed']??null)!==true||!hash_equals((string)($oldEntry['sha256']??''),(string)hash_file('sha256',$this->componentRoot.'/'.self::RECOVERY_SERVICE)))throw new PublicUpdateException('recovery_owner_preimage_mismatch','Recovery implementation pre-image differs from the active source.',409);
            $s['activation_journal']['recovery_owner_manifest_sha256']=$pin;
        }$s['activation_journal']['phase']=$this->labDrain===null?'apply':'db_backup_prepare';$s['activation_journal']['recovery_ready_at']=gmdate('c');$this->save($s);
        if($this->labDrain!==null){
            $s['activation_journal']['lab_db_backup_required']=true;if($this->environmentPreflight!==null)$s['activation_journal']['restore_proof_required']=true;$this->save($s);
            $this->beginMaintenance($version,$actor,$tx);
        }else{
            $this->beginMaintenance($version,$actor);
        }
        $apply=function() use($tx,$version,$dir,$m,$actor,$recovery,$old,$targetTree,$staged){
        if($this->labDrain!==null){
            $s=$this->state();$ctx=$this->labBackupContext($s['activation_journal'],$staged);
            ($this->labBackup)($ctx);
            ($this->labVerify)($ctx);
            $finalPreflight=$this->requireEnvironment('activate',(int)filesize($dir.'/package.zip'),(array)$m['files'],(array)$m['deletes']);
            if($finalPreflight!==null)$s['activation_journal']['environment_preflight']=$finalPreflight;
            if(isset($m['provenance']['host_handler_v1'])||$this->recoveryServiceChanges((array)$m['files']))$this->assertBaseline($m);
            $s['activation_journal']['lab_db_backup_verified']=true;
            $s['activation_journal']['phase']='apply';$this->save($s);
        }
        try{
            $this->applyDelta($dir.'/payload',(array)($m['files']??[]),(array)($m['deletes']??[]),$tx,$recovery['temporary_paths']);
            $s=$this->state();$s['activation_journal']['phase']='health';$this->save($s);
            $actual=$this->managedTreeDigest();if(!hash_equals($targetTree,$actual))throw new PublicUpdateException('target_tree_mismatch','Activated tree does not match the target manifest.',500,['expected'=>$targetTree,'actual'=>$actual,'transaction_id'=>$tx]);
            $this->healthCheck();
        }catch(Throwable $e){
            try{
                $this->restoreRecoveryPoint((string)$recovery['id']);
            }catch(Throwable $rollbackError){
                // Do not pretend recovery succeeded and do not clear the
                // maintenance gate. A stable rescue path must be able to see
                // this exact journal and retry the same recovery point.
                $s=$this->state();$s['activation_journal']['phase']='rollback_failed';$s['activation_journal']['activation_error']=$e instanceof PublicUpdateException?$e->errorCode:'exception';$s['activation_journal']['rollback_error']=$rollbackError instanceof PublicUpdateException?$rollbackError->errorCode:'exception';$s['activation_journal']['rollback_failed_at']=gmdate('c');$this->save($s);
                throw new PublicUpdateException('activation_rollback_failed','Routine Public activation failed and automatic rollback also failed; maintenance remains locked for recovery.',500,['transaction_id'=>$tx,'recovery_id'=>(string)$recovery['id'],'activation_error'=>$e instanceof PublicUpdateException?$e->errorCode:'exception','rollback_error'=>$rollbackError instanceof PublicUpdateException?$rollbackError->errorCode:'exception']);
            }
            $s=$this->state();$s['activation_journal']=null;$s['pending_verification']=null;$this->event($s,'rollback_auto',$version,$actor,['transaction_id'=>$tx,'error_code'=>$e instanceof PublicUpdateException?$e->errorCode:'exception']);$this->save($s);$this->clearMaintenance();
            if($e instanceof PublicUpdateException)throw $e;throw new PublicUpdateException('activation_failed','Routine Public activation failed and was rolled back.',500,['transaction_id'=>$tx]);
        }
        $s=$this->state();$s['pending_verification']=['transaction_id'=>$tx,'version'=>$version,'previous_version'=>$old,'target_tree_sha256'=>$targetTree,'recovery_id'=>(string)$recovery['id'],
            'strict_multibaseline_v1'=>(bool)($staged['strict_multibaseline_v1']??false),
            'activated_at'=>gmdate('c')];$s['activation_journal']['phase']='pending_external_verification';$s['activation_journal']['applied_at']=gmdate('c');
        if($this->labDrain!==null)$s['pending_verification']['lab_db_backup_required']=true;
        $this->event($s,'activate_pending_verification',$version,$actor,['transaction_id'=>$tx,'previous'=>$old,'recovery_id'=>$recovery['id']]);$this->save($s);
        return $this->snapshot();
        };
        return $this->labDrain===null?$apply():($this->labDrain)($tx,$apply);
        });
    }

    /** Local calls this only after a fresh remote /health verifies target runtime. */
    public function commitActivation(string $actor='local',?callable $postMigrationReadback=null,?bool $requiredStrictMultiBaseline=null,?array $expectedReleaseResume=null): array
    {
        return $this->withSharedLifecycleLock(function() use ($actor,$postMigrationReadback,$requiredStrictMultiBaseline,$expectedReleaseResume) {

        $s=$this->state();
        $foundation=isset($s['activation_journal']['foundation_v1'])||isset($s['staged']['foundation_v1']);
        $foundationEvidence=null;
        if($foundation){
            if($postMigrationReadback===null||$requiredStrictMultiBaseline!==true||$expectedReleaseResume!==null)throw new PublicUpdateException('foundation_owner_required','Use the installed managed Emergency owner to verify signed Commit.',409);
            $foundationEvidence=$this->foundationCommitEvidence($s);
        }else $this->assertNoFoundationFileTransaction($s);
        $firstHop=isset($s['activation_journal']['first_hop_v1'])||isset($s['staged']['first_hop_v1']);
        $firstHopTree=null;
        if($firstHop){
            if($postMigrationReadback===null||$requiredStrictMultiBaseline!==true||$expectedReleaseResume!==null)throw new PublicUpdateException('first_hop_owner_required','Use the installed managed Emergency owner to verify first-hop Commit.',409);
            $firstHopTree=$this->firstHopCommitEvidence($s);
        }
        if(!$firstHop&&!$foundation)$this->assertOrdinaryFoundationPreserved($s);
        if($expectedReleaseResume!==null){
            $actual=$this->snapshotFromState($s)['maintenance_release_resume']??null;
            if(!is_array($actual)||count($expectedReleaseResume)!==4||$requiredStrictMultiBaseline!==$actual['strict_multibaseline_v1'])
                throw new PublicUpdateException('public_resume_identity_mismatch','The original final-release transaction must still be pending.',409);
            foreach(['transaction_id','version','tree','package_sha256'] as $key)
                if(($expectedReleaseResume[$key]??null)!==$actual[$key])throw new PublicUpdateException('public_resume_identity_mismatch','The final-release transaction identity changed.',409);
        }
        if($this->hasLabPendingUnlock($s))return $this->resumeLabPostcommit($actor,$postMigrationReadback,$requiredStrictMultiBaseline);
        $p=(array)($s['pending_verification']??[]);$version=(string)($p['version']??'');if($version==='')throw new PublicUpdateException('nothing_pending','No routine Public activation is awaiting verification.',409);
        $bridge=($s['managed_tree_policy']??null)!==self::MANAGED_TREE_POLICY;$tree=(string)($p['target_tree_sha256']??'');if($version!==$this->currentVersion()||$tree===''||!hash_equals($tree,$foundation?$foundationEvidence['tree']:($firstHop?$firstHopTree:($bridge?$this->legacyRecoveryDigest():$this->managedTreeDigest()))))throw new PublicUpdateException('post_activate_identity_mismatch','Public target identity changed before commit.',409);
        $guarded=($s['activation_journal']['lab_db_backup_required']??false)===true||
            ($p['lab_db_backup_required']??false)===true;
        if($guarded&&$this->labDrain===null)throw new \RuntimeException('lab_backup_providers_required');
        $finish=function()use($guarded,$s,$p,$version,$bridge,$tree,$actor,$postMigrationReadback,$firstHop,$foundation,$foundationEvidence){
        $labContext=null;
        if($guarded){
            $j=(array)$s['activation_journal'];
            if(($j['lab_db_backup_required']??false)!==true||($p['lab_db_backup_required']??false)!==true
                ||($j['lab_db_backup_verified']??false)!==true||!hash_equals((string)($p['transaction_id']??''),(string)($j['transaction_id']??'')))
                throw new \RuntimeException('lab_backup_missing_receipt');
            $labContext=$this->labBackupContext($j,(array)$s['staged']);
            ($this->labVerify)($labContext);
        }
        // The target code is now active, so this request is the first safe point at which
        // the target migration catalog can be executed. Keep maintenance + recovery identity
        // until migrations and internal health both succeed. Routine upgrades previously never
        // ran migrations, which allowed source/schema drift (e.g. 35bn shipped migration 0004
        // while the live database still reported only 3 applied migrations).
        // Before the first potentially irreversible MariaDB DDL, persist a
        // fail-closed forward-only fence. It survives restart and activation
        // retries; no previous-code recovery can cross this schema boundary.
        $pending=[];
        if($bridge&&(!is_callable($this->health)||!is_callable($this->migrate)||!is_callable($this->migrationPending)||($this->migrationPending)()!==[]))throw new PublicUpdateException('legacy_bridge_schema_unproven','Bridge requires real unchanged migration and internal health providers.',409);
        if (is_callable($this->migrate)) {
            if (!is_callable($this->migrationPending)) {
                throw new PublicUpdateException('migration_preflight_unavailable', 'Public migration inventory is required before committing an update.', 503);
            }
            $pending = ($this->migrationPending)();
            if (is_array($s['db_forward_fence']??null)) {
                $fence=$s['db_forward_fence'];
                $sameTransaction=hash_equals((string)($p['transaction_id']??''),(string)($fence['transaction_id']??''))
                    &&hash_equals($version,(string)($fence['schema_owner_version']??''));
                if($sameTransaction){
                    // Resume ONLY the very same activation, not a different
                    // schema owner. The catalog already applied is immutable;
                    // new pending IDs must be a subset of the durable first plan.
                    $original=$fence['pending_at_boundary']??null;
                    if(!is_array($pending)||!array_is_list($pending)||
                        !is_array($original)||!array_is_list($original)||
                        array_diff($pending,$original)!==[])
                        throw new PublicUpdateException('db_forward_resume_mismatch',
                            'Pending migrations exceed this transaction’s original schema plan.',409);
                }elseif(!is_array($pending)||!array_is_list($pending)||$pending!==[]){
                    throw new PublicUpdateException('db_forward_recovery_required',
                        'A different DB-forward fence exists; no new schema change is allowed.',409);
                }
            }
            if (!is_array($pending)) {
                throw new PublicUpdateException('migration_preflight_invalid', 'Public migration inventory returned an invalid result.', 503);
            }
            $pending = array_values(array_map('strval', $pending));
            if(($firstHop||$foundation)&&$pending!==[])throw new PublicUpdateException('first_hop_schema_change','First-hop Commit cannot execute migrations.',409);
            if($bridge&&$pending!==[])throw new PublicUpdateException('legacy_bridge_schema_unproven','Bridge cannot execute a migration.',409);
            if ($pending !== []) {
                $s = $this->state();
                if (!is_array($s['db_forward_fence'] ?? null)) {
                    $s['db_forward_fence'] = [
                        'transaction_id' => (string)($p['transaction_id'] ?? ''),
                        'schema_owner_version' => $version,
                        'pending_at_boundary' => $pending,
                        'started_at' => gmdate('c'),
                        'policy' => 'forward_recovery_only',
                    ];
                }
                if (is_array($s['activation_journal'] ?? null)) {
                    $s['activation_journal']['phase'] = 'db_forward_started';
                }
                $this->save($s); // MUST complete before executing the first DDL
            }
        }
        $migrations=[];
        try{
            if(is_callable($this->migrate)&&$pending!==[]){
                $result=($this->migrate)();$migrations=is_array($result)?array_values(array_map('strval',$result)):[];
                if(($this->migrationPending)()!==[])
                    throw new PublicUpdateException('migration_incomplete','Public migration plan was not fully applied.',409);
            }
            $this->healthCheck();
            if($postMigrationReadback!==null){
                // Critical: the independent host health check runs while the
                // lifecycle lock/maintenance gate are STILL held. Never mark
                // a migrated release committed before this readback succeeds.
                $verified=$postMigrationReadback($version);
                if(!is_array($verified)||($verified['ok']??null)!==true||
                   ($verified['database']??null)!=='ready'||
                   (int)($verified['pending_migrations']??-1)!==0||
                   !hash_equals($version,(string)($verified['version']??'')))
                    throw new PublicUpdateException('post_migration_readback_failed',
                        'Live target version/schema health was not proven before Commit.',503);
            }
        }catch(Throwable $e){
            $s=$this->state();
            if(is_array($s['activation_journal']??null)){
                $s['activation_journal']=$this->failedCommitJournal($s['activation_journal'],$bridge,$e);
            }
            $this->save($s);
            if($e instanceof PublicUpdateException)throw $e;
            throw new PublicUpdateException('migration_failed','Public database migration failed; use forward recovery, not old-code rollback.',500,['version'=>$version,'exception'=>get_class($e)]);
        }

        // Release maintenance only after target schema + internal health are proven. If lock
        // removal is transiently blocked, pending_verification stays persisted and commit is
        // safely retryable without losing recovery identity.
        $s=$this->state();
        if($firstHop||$foundation){
            if($foundation?$this->foundationCommitEvidence($s)!==$foundationEvidence:$this->firstHopCommitEvidence($s)!==$tree)throw new PublicUpdateException('first_hop_handoff_unqualified','Target changed before Commit.',409);
            // Durable forward-completion boundary: the installed target has
            // passed fresh health with the writer marker held. A killed request
            // after unlink retries Commit from this same exact journal.
            $s['activation_journal']['phase']=$foundation?'foundation_cleanup':'first_hop_cleanup';$this->firstHopSaveState($s);
            $launcher=$this->componentRoot.'/sokna-first-hop.php';clearstatcache(true,$launcher);
            if(file_exists($launcher)||is_link($launcher)){
                $pin=$foundation?$s['activation_journal']['foundation_launcher_sha256']:$s['activation_journal']['first_hop_v1']['launcher_sha256'];
                if(!hash_equals($pin,hash('sha256',$this->firstHopExactBytes($launcher,12582912))))throw new PublicUpdateException('first_hop_entry_changed','Temporary entry changed before cleanup.',409);
                $this->deleteFileWithRetry($launcher,'first_hop_cleanup','sokna-first-hop.php',$p['transaction_id']);
            }
            $this->firstHopSyncDirectory($this->componentRoot);
            if($this->managedTreeDigest()!==$tree)throw new PublicUpdateException('first_hop_handoff_unqualified','Target tree differs after cleanup.',409);
        }
        $committedFence=$s['db_forward_fence']??null;
        $didMigrate=is_array($committedFence)&&hash_equals((string)($p['transaction_id']??''),(string)($committedFence['transaction_id']??''));
        $retainedPriorFence=is_array($committedFence)&&!$didMigrate;
        // Re-evaluate the migration plan after target health and before state commit.
        // In particular, never treat unavailable/changed DB evidence as safe.
        if($retainedPriorFence) {
            if(!is_callable($this->migrate)||!is_callable($this->migrationPending))
                throw new PublicUpdateException('migration_preflight_unavailable','A prior DB-forward fence requires real migration inventory.',503);
            $verifiedPending=($this->migrationPending)();
            if(!is_array($verifiedPending)||!array_is_list($verifiedPending)||$verifiedPending!==[])
                throw new PublicUpdateException('db_forward_recovery_required','Prior DB-forward fence remains and database verification is not clean.',409);
        }
        if($bridge){$s=$this->legacyTransition($s);$s['legacy_bridge_commit']=['version'=>$version,'transaction_id'=>$p['transaction_id'],'legacy_target_tree_sha256'=>$tree,'product_target_tree_sha256'=>$this->managedTreeDigest(),'package_sha256'=>$s['staged']['package_sha256']];$s['managed_tree_policy']=self::MANAGED_TREE_POLICY;$s['bridge_unlock_pending']=true;}
        else unset($s['legacy_bridge_commit']);
        $s['previous_version']=(string)($p['previous_version']??'');$s['active_version']=$version;$s['active_product_tree_sha256']=$this->managedTreeDigest();$s['active_managed_tree_sha256']=$this->legacyRecoveryDigest();$s['active_recovery_sha256']=(string)hash_file('sha256',$this->componentRoot.'/'.self::RECOVERY_SERVICE);
        if($foundation){if($foundationEvidence['pin']!==null)$s['active_foundation_v1']=$foundationEvidence['pin'];$s['active_foundation_package_sha256']=$s['staged']['package_sha256'];}
        if($firstHop&&($genesis=$this->firstHopGenesis($s['activation_journal']['first_hop_v1'],$s['staged']['package_sha256']))!==null){[, $protected]=$this->foundationInventory();if(($protected['resources/update-trust-v1.json']??null)!==$genesis['sha256']||isset($s['active_foundation_v1']))throw new PublicUpdateException('first_hop_publisher_genesis_invalid','Cannot commit unqualified publisher genesis.',409);$s['active_foundation_v1']=['epoch'=>1,'key_id'=>$genesis['key_id'],'trust_sha256'=>$genesis['sha256'],'protected_tree_sha256'=>$this->treeDigest($protected)];$s['publisher_genesis_evidence_v1']=['source_commit'=>$s['activation_journal']['first_hop_v1']['publisher_genesis_v1']['source_commit'],'approval_receipt_sha256'=>$s['activation_journal']['first_hop_v1']['publisher_genesis_v1']['approval_receipt_sha256'],'package_sha256'=>$s['staged']['package_sha256']];}
        // For legacy handoff retain maintenance until the new ledger is durable.
        if(!$bridge&&!$guarded)$this->clearMaintenance();
        // Any DB-forward fence forbids restoring an older code recovery point.
        // An owner-changing recovery point remains a pre-commit recovery only;
        // never advertise an idle historical owner rollback without an open proof.
        $ownerChanged=isset($s['activation_journal']['recovery_owner_manifest_sha256']);
        $s['lkg_recovery_id']=($didMigrate||$retainedPriorFence||$ownerChanged)?'':(string)($p['recovery_id']??'');
        if($didMigrate){
            $s['last_db_forward_commit']=['transaction_id'=>(string)$p['transaction_id'],'version'=>$version,'at'=>gmdate('c')];
            $s['db_forward_fence']=null;
        }
        $s['pending_verification']=null;$s['activation_journal']=null;$s['staged']=null;
        $this->event($s,'activate_commit',$version,$actor,['recovery_id'=>$s['lkg_recovery_id'],'migrations'=>$migrations,'prior_db_forward_fence_retained'=>$retainedPriorFence]);if($guarded){
            $s['lab_db_backup_unlock_tx']=$p['transaction_id'];
            $s['lab_db_backup_unlock']=['context'=>$labContext,'external_readback_required'=>$postMigrationReadback!==null,'strict_multibaseline_v1'=>($p['strict_multibaseline_v1']??false)===true];
        }
        if($firstHop||$foundation)$this->firstHopSaveState($s);else $this->save($s);
        if($bridge){$this->clearMaintenance();$s['bridge_unlock_pending']=false;$this->save($s);}
        if($guarded){
            $this->callLabUnlockCheckpoint('postcommit_state_saved');
            if(!$this->labOwnedMarker((string)$p['transaction_id']))
                throw new \RuntimeException('lab_backup_postcommit_marker_missing');
            $this->clearMaintenance();
            $this->callLabUnlockCheckpoint('postcommit_marker_cleared');
            unset($s['lab_db_backup_unlock_tx'],$s['lab_db_backup_unlock']);if($firstHop||$foundation){$this->firstHopSyncDirectory($this->root());$this->firstHopSaveState($s);}else $this->save($s);
        }
        $this->pruneLifecycle((string)$s['lkg_recovery_id']);return $this->snapshot();
        };
        return $guarded?($this->labDrain)((string)$p['transaction_id'],$finish):$finish();
        });
    }

    private function hasLabPendingUnlock(array $state): bool
    {
        return array_key_exists('lab_db_backup_unlock_tx',$state)||array_key_exists('lab_db_backup_unlock',$state);
    }

    private function requireNoLabPendingUnlock(array $state): void
    {
        if($this->hasLabPendingUnlock($state))throw new \RuntimeException('lab_backup_unlock_reconciliation_required');
    }

    private function callLabUnlockCheckpoint(string $phase): void
    {
        // No production interruption injection.
    }

    /** Caller owns the existing lifecycle lock; this path never runs DDL or restores files. */
    private function resumeLabPostcommit(string $actor,?callable $postMigrationReadback,?bool $requiredStrictMultiBaseline): array
    {
        if($this->labDrain===null||$this->labVerify===null||$this->migrationPending===null||$this->health===null)
            throw new \RuntimeException('lab_backup_providers_required');
        $s=$this->state();$tx=$s['lab_db_backup_unlock_tx']??null;
        if(!is_string($tx)||!preg_match('/\A[0-9]{8}-[0-9]{6}-[a-f0-9]{10}\z/',$tx))
            throw new \RuntimeException('lab_backup_postcommit_state_invalid');
        $hasMarker=$this->labOwnedMarker($tx);
        $finish=function()use($actor,$tx,$hasMarker,$postMigrationReadback,$requiredStrictMultiBaseline):array{
            $s=$this->state();$u=$s['lab_db_backup_unlock']??null;
            $ctx=is_array($u)?($u['context']??null):null;
            $readback=is_array($u)?($u['external_readback_required']??null):null;
            if(($s['lab_db_backup_unlock_tx']??null)!==$tx||!is_array($ctx)||!is_bool($readback)
                ||($ctx['transaction_id']??null)!==$tx||($s['managed_tree_policy']??null)!==self::MANAGED_TREE_POLICY
                ||$s['pending_verification']!==null||$s['activation_journal']!==null||$s['db_forward_fence']!==null||$s['staged']!==null)
                throw new \RuntimeException('lab_backup_postcommit_state_invalid');
            $strict=$u['strict_multibaseline_v1']??null;
            if(!is_bool($strict))throw new \RuntimeException('lab_backup_postcommit_transport_unproven');
            if($requiredStrictMultiBaseline!==null&&$strict!==$requiredStrictMultiBaseline)
                throw new PublicUpdateException($strict?'public_update_v3_required':'public_update_protocol_mismatch',
                    'Commit must retain the activation transport.',409);
            $version=$ctx['target_version']??null;$tree=$ctx['target_tree']??null;
            if(!is_string($version)||!is_string($tree)||($s['active_version']??null)!==$version
                ||($s['previous_version']??null)!==($ctx['source_version']??null)
                ||($s['active_product_tree_sha256']??null)!==$tree||$this->currentVersion()!==$version
                ||!hash_equals($tree,$this->managedTreeDigest())
                ||!hash_equals((string)($s['active_managed_tree_sha256']??''),$this->legacyRecoveryDigest())
                ||($this->migrationPending)()!==[])
                throw new \RuntimeException('lab_backup_postcommit_target_unproven');
            $packageSha=(string)($ctx['package_sha256']??'');
            if(!preg_match('/\A[0-9A-Za-z][0-9A-Za-z._+-]{0,95}\z/',$version)||!preg_match('/\A[a-f0-9]{64}\z/',$packageSha))
                throw new \RuntimeException('lab_backup_postcommit_stage_unproven');
            $package=$this->stageDir($version,$packageSha).'/package.zip';
            if(!is_file($package)||is_link($package)||!hash_equals($packageSha,(string)hash_file('sha256',$package)))
                throw new \RuntimeException('lab_backup_changed_stage');
            ($this->labVerify)($ctx);
            $this->healthCheck();
            if($readback&&$postMigrationReadback===null)
                throw new \RuntimeException('lab_backup_postcommit_readback_required');
            if($postMigrationReadback!==null){
                $verified=$postMigrationReadback($version);
                if(!is_array($verified)||($verified['ok']??null)!==true||($verified['database']??null)!=='ready'
                    ||(int)($verified['pending_migrations']??-1)!==0||($verified['version']??null)!==$version)
                    throw new \RuntimeException('lab_backup_postcommit_readback_unproven');
            }
            if($this->labOwnedMarker($tx)!==$hasMarker)
                throw new \RuntimeException('lab_backup_postcommit_marker_changed');
            if($hasMarker)$this->clearMaintenance();
            unset($s['lab_db_backup_unlock_tx'],$s['lab_db_backup_unlock']);
            $this->event($s,'db_backup_postcommit_unlocked',$version,$actor,['transaction_id'=>$tx]);
            $this->save($s);
            $this->pruneLifecycle((string)$s['lkg_recovery_id']);
            return $this->snapshotFromState($s);
        };
        return $hasMarker?($this->labDrain)($tx,$finish):$finish();
    }

    /** Preserve the original pre-DB phase for a code-only bridge health failure. */
    private function failedCommitJournal(array $journal,bool $bridge,Throwable $e): array
    {
        if(!$bridge&&!isset($journal['first_hop_v1'])&&!isset($journal['foundation_v1']))$journal['phase']='migration_failed';
        $journal['migration_error']=$e instanceof PublicUpdateException?$e->errorCode:get_class($e);
        $journal['migration_failed_at']=gmdate('c');return $journal;
    }

    public function rollback(string $actor='local'): array
    {
        return $this->withSharedLifecycleLock(function() use ($actor) {

        $firstHopState=$this->state();if(isset($firstHopState['activation_journal']['first_hop_v1'])||isset($firstHopState['staged']['first_hop_v1']))throw new PublicUpdateException('first_hop_owner_required','Use the exact authenticated first-hop entry.',409);
        $this->assertNoFoundationFileTransaction($firstHopState);
        $this->requireNoLabPendingUnlock($firstHopState);
        if(($firstHopState['activation_journal']['phase']??null)==='db_backup_prepare')
            throw new \RuntimeException('lab_backup_prepare_requires_readonly_reconciliation');
        $s = $this->state();
        if (is_array($s['db_forward_fence'] ?? null)) {
            throw new PublicUpdateException('db_forward_rollback_forbidden', 'Database schema may have advanced; recovering older application code is forbidden.', 409, ['fence' => $s['db_forward_fence']]);
        }
        $s=$this->state();$pending=(array)($s['pending_verification']??[]);$journal=(array)($s['activation_journal']??[]);$id=(string)($pending['recovery_id']??$journal['recovery_id']??$s['lkg_recovery_id']??'');if($id==='')throw new PublicUpdateException('no_recovery_point','No routine LKG recovery point exists.',409);
        $from=$this->currentVersion();$m=$this->restoreRecoveryPoint($id);$to=(string)($m['version']??'unknown');$s['active_version']=$to;$s['active_managed_tree_sha256']=$this->legacyRecoveryDigest();
        // If the restored code is the old owner, persist its own ledger contract.
        // Leaving the new policy in the old ledger makes a second bridge impossible.
        if($to===self::LEGACY_ORIGIN){unset($s['managed_tree_policy'],$s['active_product_tree_sha256'],$s['active_recovery_sha256'],$s['bridge_unlock_pending']);$s['lkg_recovery_id']='';}
        else{$s['managed_tree_policy']=self::MANAGED_TREE_POLICY;$s['active_product_tree_sha256']=(string)$m['product_tree_sha256'];$s['bridge_unlock_pending']=false;$s['active_recovery_sha256']=(string)hash_file('sha256',$this->componentRoot.'/'.self::RECOVERY_SERVICE);}
        unset($s['legacy_bridge_commit']);$s['previous_version']=$from;$s['pending_verification']=null;$s['activation_journal']=null;$s['staged']=null;$this->event($s,'rollback',$to,$actor,['from'=>$from,'recovery_id'=>$id]);$this->save($s);$this->clearMaintenance();$this->pruneLifecycle($id);return $this->snapshotFromState($s);
    
        });
    }

    /**
     * Reconcile Routine state after a successful stable Emergency full-snapshot activation.
     *
     * Emergency and Routine deliberately have separate lifecycle stores. A stable Emergency
     * activation can therefore replace the mutable Public tree without mutating Routine state.
     * Reconciliation is allowed only when there is no in-progress Routine activation and the
     * stable Emergency state explicitly records the same version that is present on disk.
     * Pending DB migrations are applied before Routine state is advanced.
     */
    public function reconcileExternalEmergencyActivation(string $actor='local'): array
    {
        return $this->withSharedLifecycleLock(function() use ($actor) {

        $releaseState=$this->state();
        if($this->hasLabPendingUnlock($releaseState)){
            // Signed status must stay available, but never finalize a v3
            // transaction on the unversioned status route or run migrations.
            return ['reconciled'=>false,'reason'=>'maintenance_release_pending',
                'version'=>$this->currentVersion(),'maintenance_release_pending'=>true,'migrations'=>[]];
        }
        // Emergency and Routine are separate lifecycle owners. A full-snapshot Emergency activation
        // can replace application bytes without advancing Routine v2 state, so reconcile that
        // split state exactly once under an OS lock before Routine status is exposed again.
        $lockPath=$this->root().'/external-emergency-reconcile.lock';$this->mkdir(dirname($lockPath));
        $lock=@fopen($lockPath,'c+');if(!is_resource($lock))throw new PublicUpdateException('external_reconcile_lock_failed','Public update reconciliation lock is unavailable.',500);
        try{
            if(!@flock($lock,LOCK_EX))throw new PublicUpdateException('external_reconcile_lock_failed','Public update reconciliation lock could not be acquired.',500);
            $diskVersion=$this->currentVersion();$diskTree=$this->managedTreeDigest();$s=$this->state();
            if(($s['bridge_unlock_pending']??false)===true){
                $proof=$s['legacy_bridge_commit']??null;$lock=$this->readJson($this->maintenanceLockPath());
                if(!is_array($proof)||($proof['version']??null)!==$diskVersion||($s['active_version']??null)!==$diskVersion||($proof['product_target_tree_sha256']??null)!==$diskTree||($s['active_product_tree_sha256']??null)!==$diskTree||$s['staged']!==null||$s['pending_verification']!==null||$s['activation_journal']!==null||$s['db_forward_fence']!==null||!is_callable($this->health)||!is_callable($this->migrationPending)||($this->migrationPending)()!==[]||(is_file($this->maintenanceLockPath())&&(($lock['format']??null)!=='sokna-public-update-lock-v2'||($lock['version']??null)!==$diskVersion)))throw new PublicUpdateException('legacy_bridge_unlock_unproven','Committed bridge cannot release maintenance without exact proof.',409);
                $this->healthCheck();$this->clearMaintenance();$s['bridge_unlock_pending']=false;$this->save($s);
            }

            $active=trim((string)($s['active_version']??''));$expected=trim((string)($s['active_product_tree_sha256']??''));
            if($active===$diskVersion&&$expected!==''&&hash_equals($expected,$diskTree)){if($s['activation_journal']===null)$this->assertOrdinaryFoundationPreserved($s);return ['reconciled'=>false,'reason'=>'already_aligned','version'=>$diskVersion,'managed_tree_sha256'=>$diskTree,'migrations'=>[]];}
            if(is_array($s['pending_verification']??null)||is_array($s['activation_journal']??null))return ['reconciled'=>false,'reason'=>'routine_activation_in_progress','version'=>$diskVersion,'managed_tree_sha256'=>$diskTree,'migrations'=>[]];
            if(array_key_exists('active_foundation_v1',$s))throw new PublicUpdateException('foundation_signed_transition_required','Legacy external adoption is not permitted after publisher trust is committed.',409);
            $emergency=$this->readJson(rtrim($this->storageRoot,"\\/").'/emergency/update/state.json');$emergencyActive=trim((string)($emergency['active_version']??''));
            if($diskVersion===''||$diskVersion==='unknown'||$emergencyActive===''||!hash_equals($diskVersion,$emergencyActive))return ['reconciled'=>false,'reason'=>'no_matching_emergency_activation','version'=>$diskVersion,'managed_tree_sha256'=>$diskTree,'migrations'=>[]];
            // The old reconcile flow ran target migrations without setting the DB-forward
            // fence. Persist the same fence used by Routine commit BEFORE any DDL.
            // Never replay uncertain migrations under an existing forward fence.
            $priorFence=$s['db_forward_fence']??null;
            $externalTx='external_emergency_'.$diskVersion;
            if(is_array($priorFence) && (!hash_equals($externalTx,(string)($priorFence['transaction_id']??''))
                || !hash_equals($diskVersion,(string)($priorFence['schema_owner_version']??''))
                || !hash_equals($diskTree,(string)($priorFence['target_tree_sha256']??''))
                || ($priorFence['policy']??'')!=='forward_recovery_only'
                || !is_callable($this->migrate)||!is_callable($this->migrationPending)))
                throw new PublicUpdateException('db_forward_recovery_required','External reconciliation requires the exact original transaction and target tree.',409);
            $pending=[];
            if(is_callable($this->migrate)){
                if(!is_callable($this->migrationPending))
                    throw new PublicUpdateException('migration_preflight_unavailable','Migration inventory is required before Emergency reconciliation.',503);
                try{$pending=($this->migrationPending)();}
                catch(Throwable $e){throw new PublicUpdateException('migration_preflight_failed','Cannot establish the current Public migration plan.',503);}
                if(!is_array($pending)||!array_is_list($pending))
                    throw new PublicUpdateException('migration_preflight_invalid','Public migration inventory is invalid.',503);
                foreach($pending as $migration)if(!is_string($migration)||$migration==='')
                    throw new PublicUpdateException('migration_preflight_invalid','Public migration inventory contains an invalid ID.',503);
            }
            if($this->labDrain!==null&&$pending!==[])throw new PublicUpdateException('db_update_backup_required','External legacy migration is not qualified without the original bound database backup.',409);
            $migrations=[];
            if(is_array($priorFence)){
                $original=$priorFence['pending_at_boundary']??null;
                if(!is_array($original)||!array_is_list($original)||$original===[]||array_diff($pending,$original)!==[])
                    throw new PublicUpdateException('db_forward_resume_mismatch','External migration plan exceeds the original fence.',409);
            }elseif($pending!==[]){
                $s['db_forward_fence']=[
                    'transaction_id'=>$externalTx,
                    'target_tree_sha256'=>$diskTree,
                    'schema_owner_version'=>$diskVersion,
                    'pending_at_boundary'=>$pending,
                    'started_at'=>gmdate('c'),
                    'policy'=>'forward_recovery_only',
                ];
                $this->save($s); // Must be durable before target migration code starts.
            }
            try{
                if($pending!==[]) {
                    $migrations=(array)call_user_func($this->migrate);
                    // Incomplete migration application must keep the forward-only fence.
                    if(($this->migrationPending)()!==[])
                        throw new PublicUpdateException('external_reconcile_migrations_incomplete','Public migrations are not fully applied.',409);
                }
                if(is_callable($this->health)&&!(bool)call_user_func($this->health))
                    throw new PublicUpdateException('external_reconcile_health_failed','Public health check failed after Emergency reconciliation.',500,['version'=>$diskVersion]);
            }
            catch(PublicUpdateException $e){throw $e;}
            catch(Throwable $e){throw new PublicUpdateException('external_reconcile_migration_failed','Public database migration failed while reconciling Emergency activation.',500,['version'=>$diskVersion,'exception'=>get_class($e)]);}
            // Re-read while still holding the lock so a lifecycle action that arrived during a slow
            // migration cannot be overwritten by the reconciliation state write.
            $latest=$this->state();if(is_array($latest['pending_verification']??null)||is_array($latest['activation_journal']??null))return ['reconciled'=>false,'reason'=>'routine_activation_in_progress','version'=>$diskVersion,'managed_tree_sha256'=>$diskTree,'migrations'=>$migrations];
            $latestActive=trim((string)($latest['active_version']??$active));$latestExpected=trim((string)($latest['active_product_tree_sha256']??''));
            if($latestActive===$diskVersion&&$latestExpected!==''&&hash_equals($latestExpected,$diskTree))return ['reconciled'=>false,'reason'=>'already_aligned','version'=>$diskVersion,'managed_tree_sha256'=>$diskTree,'migrations'=>$migrations];
            $previous=$latestActive!==''?$latestActive:$active;$latest['previous_version']=$previous!==''&&!hash_equals($previous,$diskVersion)?$previous:(string)($latest['previous_version']??'');$latest['active_version']=$diskVersion;$latest['active_product_tree_sha256']=$diskTree;$latest['active_managed_tree_sha256']=$this->legacyRecoveryDigest();$latest['active_recovery_sha256']=(string)hash_file('sha256',$this->componentRoot.'/'.self::RECOVERY_SERVICE);$latest['staged']=null;$latest['pending_verification']=null;$latest['activation_journal']=null;$latest['lkg_recovery_id']='';
            if($pending!==[]||is_array($priorFence)){
                $fence=$latest['db_forward_fence']??null;
                if(!is_array($fence)||!hash_equals($externalTx,(string)($fence['transaction_id']??''))||!hash_equals($diskTree,(string)($fence['target_tree_sha256']??'')))
                    throw new PublicUpdateException('db_forward_recovery_required','External migration fence was changed before final reconciliation.',409);
                $latest['last_db_forward_commit']=['transaction_id'=>(string)$fence['transaction_id'],'version'=>$diskVersion,'at'=>gmdate('c')];
                $latest['db_forward_fence']=null;
            }
            $this->event($latest,'external_emergency_reconcile',$diskVersion,$actor,['previous'=>$previous,'managed_tree_sha256'=>$diskTree,'migrations'=>$migrations]);$this->save($latest);$this->pruneLifecycle('');
            return ['reconciled'=>true,'reason'=>'emergency_activation','version'=>$diskVersion,'managed_tree_sha256'=>$diskTree,'previous_version'=>$previous,'migrations'=>$migrations];
        }finally{if(is_resource($lock)){@flock($lock,LOCK_UN);fclose($lock);}}
    
        });
    }

    /** One OS lock for the existing Routine and Emergency live-tree mutation paths. */
    private function withSharedLifecycleLock(callable $work): mixed
    {
        require_once dirname(__DIR__).'/Core/PublicLifecycleAdmission.php';
        if (\Sokna\PublicEdge\Core\PublicLifecycleAdmission::hasScope() || \Sokna\PublicEdge\Core\PublicLifecycleAdmission::isHttp())
            return \Sokna\PublicEdge\Core\PublicLifecycleAdmission::owner($this->storageRoot,$work);
        $path=rtrim($this->storageRoot,"\\/").'/public-update-lifecycle.lock';
        $this->mkdir(dirname($path));
        $fh=@fopen($path,'c+');
        if(!is_resource($fh))throw new PublicUpdateException('shared_update_lock_unavailable','Public updater coordination lock cannot be opened.',503);
        try{
            if(!@flock($fh,LOCK_EX|LOCK_NB))throw new PublicUpdateException('shared_update_busy','Another Public update is changing the installation.',409);
            return $work();
        }finally{@flock($fh,LOCK_UN);@fclose($fh);}
    }

    public function currentVersion(): string
    {
        $f=@file_get_contents($this->componentRoot.'/VERSION.txt');return is_string($f)&&trim($f)!==''?trim($f):'unknown';
    }

    public function managedTreeDigest(): string{return $this->treeDigest($this->managedFileMap($this->componentRoot));}

    /** Admin/support evidence only: excludes persistent/runtime/source-owned paths by the same rules as the routine tree digest. */
    public function managedInventory(): array
    {
        $map=$this->managedFileMap($this->componentRoot);$rows=[];
        foreach($map as $rel=>$digest){$p=$this->componentRoot.'/'.$rel;$rows[]=['path'=>$rel,'size_bytes'=>is_file($p)?(int)filesize($p):0,'sha256'=>$digest];}
        return ['count'=>count($rows),'managed_tree_sha256'=>$this->treeDigest($map),'files'=>$rows];
    }
    /** First-hop admission evidence only. No adoption, writes, locks or execution
     * of installed PHP. The trusted release must supply the pinned JX reference
     * bytes, not a manifest/hash uploaded by an unauthenticated caller.
     * Repeat under the existing exclusive lifecycle fence before any mutation.
     */
    public function inspectFirstHopOrigin(string $reference, string $baselineHtaccess, ?string $temporaryEntrySha=null): array
    {
        return $this->inspectFirstHopOriginState($reference,$baselineHtaccess,$temporaryEntrySha,null);
    }

    /** The optional open state is derived from the exact private recovery
     * preimage, never from HTTP parameters. Keep the public idle probe strict. */
    private function inspectFirstHopOriginState(string $reference,string $baselineHtaccess,?string $temporaryEntrySha,?array $openState):array
    {
        $reject=static function(string $reason): never {
            throw new PublicUpdateException('first_hop_origin_unqualified',$reason,409);
        };
        $canonical='020ebe96301bb7a0367f082529fcdf220fe31723c2ba0c28f44f298484faa652';
        $version='3.0.0-g3.6-workspace.35jx-n06-correction-qa-20261207';
        $baselineSha='82d438b07ca26f4a70afc9537464035bb8754e30b716b361d4d6ec21b4c8e335';
        if(!hash_equals('14a5035cefc222c1f33e3508a9d4b15cceef62b06bb40e83f0b49456c44a4b89',hash('sha256',$reference))||!hash_equals($baselineSha,hash('sha256',$baselineHtaccess)))$reject('Trusted JX reference mismatch.');
        $manifest=json_decode($reference,true,64,JSON_THROW_ON_ERROR);
        $root=rtrim($this->componentRoot,'/\\');$storage=rtrim($this->storageRoot,'/\\');
        foreach([$root,$storage] as $dir)if(realpath($dir)!==$dir||!is_dir($dir)||is_link($dir))$reject('Invalid installation or storage path.');
        $regular=static function(string $p)use($reject): array {
            clearstatcache(true,$p);$st=@lstat($p);
            if(!is_array($st)||($st['mode']&0170000)!==0100000||$st['nlink']!==1||realpath($p)!==$p||!is_readable($p))$reject('Unsafe or missing regular file.');
            return $st;
        };
        // Only the executing, exact one-file browser transition may be omitted
        // from this READ-ONLY inventory. This is not a trusted package pin or
        // a general managed-tree exclusion; normal stage/activation still sees it.
        $entry=$root.'/sokna-first-hop.php';
        if($temporaryEntrySha!==null){
            if(!preg_match('/\A[a-f0-9]{64}\z/D',$temporaryEntrySha)||PHP_SAPI==='cli'||PHP_SAPI==='phpdbg'||($_SERVER['SCRIPT_FILENAME']??null)!==$entry)$reject('Invalid temporary inspection entry.');
            $regular($entry);
            if(!hash_equals($temporaryEntrySha,(string)hash_file('sha256',$entry)))$reject('Temporary inspection entry changed.');
        }
        $read=static function(string $p,int $max)use($regular,$reject): string {
            $st=$regular($p);if($st['size']>$max)$reject('Evidence exceeds size limit.');
            $raw=@file_get_contents($p,false,null,0,$st['size']+1);
            if(!is_string($raw)||strlen($raw)!==$st['size'])$reject('Evidence changed or is unreadable.');return $raw;
        };
        $decode=static function(string $p)use($read,$reject): array {
            try{$data=json_decode($read($p,4000000),true,64,JSON_THROW_ON_ERROR);}catch(Throwable){$reject('Invalid existing installation evidence.');}
            if(!is_array($data)||array_is_list($data))$reject('Invalid existing installation evidence.');return $data;
        };
        $absent=static function(string $p): bool {clearstatcache(true,$p);return !file_exists($p)&&!is_link($p);};
        $stateDir=$storage.'/routine-update-v2';
        $state=$decode($stateDir.'/state.json');$install=$decode($root.'/install.lock');$regular($root.'/config.php');
        if(($install['format']??null)!=='sokna-public-install-lock-v1'||!is_string($install['public_instance_id']??null)||trim($install['public_instance_id'])==='')$reject('Existing installation identity missing.');
        if(($state['format']??null)!==self::STATE_FORMAT||($state['managed_tree_policy']??null)!==self::MANAGED_TREE_POLICY||($state['active_version']??null)!==$version||trim($read($root.'/VERSION.txt',512))!==$version)$reject('Existing JX ledger or version mismatch.');
        foreach(['db_forward_fence','pending_verification'] as $field)if(!array_key_exists($field,$state)||$state[$field]!==null)$reject('Existing lifecycle work must be resolved first.');
        if(($state['bridge_unlock_pending']??false)!==false||$this->hasLabPendingUnlock($state))$reject('Existing maintenance fence must be resolved first.');
        if($openState===null){
            foreach(['activation_journal','staged'] as $field)if(!array_key_exists($field,$state)||$state[$field]!==null)$reject('Existing lifecycle work must be resolved first.');
            if(!$absent($stateDir.'/activation.lock'))$reject('Existing maintenance fence must be resolved first.');
        }else{
            \Sokna\PublicEdge\Core\PublicLifecycleAdmission::owner($storage,static fn()=>true);
            $journal=$state['activation_journal']??null;$staged=$state['staged']??null;
            if($temporaryEntrySha===null||$state!==$openState||!is_array($journal)||!is_array($staged)||($journal['phase']??null)!=='db_backup_prepare'||($journal['first_hop_v1']??null)!==($staged['first_hop_v1']??null)||($journal['first_hop_v1']['launcher_sha256']??null)!==$temporaryEntrySha)$reject('Open first-hop transaction is not qualified.');
            if(!$absent($stateDir.'/activation.lock')&&!$this->labOwnedMarker((string)$journal['transaction_id']))$reject('Open first-hop maintenance fence changed.');
        }
        $ep=$storage.'/emergency/update/state.json';
        if(!$absent($ep)){$em=$decode($ep);if(($em['format']??null)!=='sokna-public-update-state-v1'||!array_key_exists('staged',$em)||$em['staged']!==null||($em['active_version']??null)!==$version)$reject('Emergency lifecycle must be resolved first.');}
        try{$host=PublicHostHandler::classify($baselineHtaccess,$baselineSha,$read($root.'/.htaccess',4096));}catch(Throwable $e){$reason=$e->getMessage();if(in_array($reason,['host_handler_baseline_invalid','host_handler_product_rules_changed','host_handler_unrecognized','host_handler_php_slot_below_minimum'],true))$reject($reason);$reject('Unqualified host handler or changed product rules.');}
        $expected=[];$legacyExpected=[];$protected=[];$preservedRuntime=[];
        foreach(['files','protected_files'] as $group)foreach($manifest[$group] as $row){
            if(!is_array($row)||!is_string($row['path']??null)||!is_string($row['sha256']??null)||!is_int($row['size']??null))$reject('Invalid trusted reference file record.');
            $rel=$row['path'];$isPreserved=in_array($rel,self::PRESERVED_RUNTIME_FILES,true);$groupMismatch=(($group==='protected_files')!==$this->stable($rel));
            if($rel!==$this->safeRelative($rel)||$this->runtimeExcluded($rel)||$this->sourceExcluded($rel)||($groupMismatch&&!($group==='files'&&$isPreserved))||!preg_match('/\A[a-f0-9]{64}\z/D',$row['sha256'])||$row['size']<0)$reject('Invalid trusted reference inventory.');
            $st=$regular($root.'/'.$rel);$digest=hash_file('sha256',$root.'/'.$rel);
            if($rel==='.htaccess'){if($digest!==$host['actual_sha256'])$reject('Host rules changed during inspection.');}
            elseif($st['size']!==$row['size']||$digest!==$row['sha256'])$reject('Installed reference file mismatch: '.$rel);
            if($group==='files'){$legacyExpected[$rel]=$digest;if($isPreserved)$preservedRuntime[$rel]=$digest;else $expected[$rel]=$digest;}
            else $protected[$rel]=$digest;
        }
        $actual=[];$actualProtected=[];
        $walk=function(string $dir,string $prefix='')use(&$walk,&$actual,&$actualProtected,$regular,$reject,$temporaryEntrySha): void {
            foreach(new \FilesystemIterator($dir,\FilesystemIterator::SKIP_DOTS) as $entry){
                $rel=$prefix.$entry->getFilename();$p=$entry->getPathname();
                if($rel==='sokna-first-hop.php'&&$temporaryEntrySha!==null){
                    $regular($p);if(!hash_equals($temporaryEntrySha,(string)hash_file('sha256',$p)))$reject('Temporary inspection entry changed.');continue;
                }
                if($rel==='storage'||$this->runtimeExcluded($rel)||$this->sourceExcluded($rel)||$rel==='tools')continue;
                if($entry->isLink())$reject('Aliased product path.');
                if($entry->isDir()){$walk($p,$rel.'/');continue;}
                $regular($p);$hash=hash_file('sha256',$p);if(!is_string($hash))$reject('Unreadable product path.');
                if($this->stable($rel))$actualProtected[$rel]=$hash;else $actual[$rel]=$hash;
            }
        };
        $walk($root);ksort($expected,SORT_STRING);ksort($legacyExpected,SORT_STRING);ksort($protected,SORT_STRING);ksort($preservedRuntime,SORT_STRING);ksort($actual,SORT_STRING);ksort($actualProtected,SORT_STRING);
        $protectedInventory=$protected+$preservedRuntime;ksort($protectedInventory,SORT_STRING);
        if($actual!==$expected||$actualProtected!==$protectedInventory)$reject('Unexpected or changed product paths.');
        $raw=$this->treeDigest($actual);$canonicalMap=$actual;$canonicalMap['.htaccess']=$baselineSha;$canonicalTree=$this->treeDigest($canonicalMap);
        $legacyRaw=$this->treeDigest($legacyExpected);$legacyCanonicalMap=$legacyExpected;$legacyCanonicalMap['.htaccess']=$baselineSha;$legacyCanonical=$this->treeDigest($legacyCanonicalMap);
        if(!hash_equals($canonical,$legacyCanonical))$reject('Canonical JX tree mismatch.');
        $pin=$state['active_product_tree_sha256']??null;
        if(!in_array($pin,[$raw,$canonicalTree,$legacyRaw,$legacyCanonical],true))$reject('Existing ledger does not identify this origin.');
        $legacy=$legacyExpected;$legacy['.htaccess']=in_array($pin,[$canonicalTree,$legacyCanonical],true)?$baselineSha:$host['actual_sha256'];
        $runtime=[];
        foreach(new \FilesystemIterator($root,\FilesystemIterator::SKIP_DOTS) as $entry){
            $rel=$entry->getFilename();if(!in_array(strtolower($rel),['php.ini','.user.ini'],true))continue;
            if(!in_array($rel,['php.ini','.user.ini'],true))$reject('Unqualified host ini filename.');
            $bytes=$read($entry->getPathname(),1048576);$runtime[$rel]=$bytes;$legacy[$rel]=hash('sha256',$bytes);
        }
        $legacyPin=$state['active_managed_tree_sha256']??null;$legacyMatches=$legacyPin===$this->treeDigest($legacy);
        if(!$legacyMatches){
            if($legacyPin!==$pin||$runtime===[])$reject('Existing recovery ledger differs from origin/runtime evidence.');
            foreach($runtime as $bytes)if(!self::firstHopLoggingOnlyIni($bytes))$reject('Unqualified host ini drift.');
        }
        $rawLegacy=$legacyExpected;foreach($runtime as $rel=>$bytes)$rawLegacy[$rel]=hash('sha256',$bytes);
        return ['origin_qualified'=>true,'mutation_authorized'=>false,'version'=>$version,'canonical_tree_sha256'=>$canonicalTree,'raw_tree_sha256'=>$raw,'legacy_raw_tree_sha256'=>$legacyRaw,'legacy_canonical_tree_sha256'=>$legacyCanonical,'raw_legacy_tree_sha256'=>$this->treeDigest($rawLegacy),'legacy_ini_added_after_commit'=>!$legacyMatches,'ledger_matches_raw'=>$pin===$legacyRaw,'host_handler_classification'=>$host['classification'],'managed_count'=>count($expected),'protected_count'=>count($protected),'preserved_runtime_files'=>$preservedRuntime,'preserved_runtime_count'=>count($preservedRuntime)];
    }

    /** The exception is intentionally limited to the observed class of host
     * change: logging directives, not arbitrary ini or executable PHP hooks. */
    private static function firstHopLoggingOnlyIni(string $bytes):bool
    {
        $seen=[];
        foreach(preg_split('/\r\n|\n|\r/',$bytes) as $line){
            $line=trim($line);if($line===''||str_starts_with($line,';'))continue;
            if(!preg_match('/\A(error_log|log_errors)\s*=\s*(.+)\z/iD',$line,$m))return false;
            $key=strtolower($m[1]);if(isset($seen[$key]))return false;$seen[$key]=true;
            $value=trim($m[2]);
            if($key==='log_errors'){if(!in_array(strtolower($value),['on','off','1','0','true','false','yes','no'],true))return false;continue;}
            if(strlen($value)>=2&&$value[0]==='"'&&str_ends_with($value,'"'))$value=substr($value,1,-1);
            // No wrappers, variables, executable extension or traversal.
            if(!preg_match('~\A/[A-Za-z0-9_./-]+\.log\z~D',$value)||preg_match('~(?:^|/)\.{1,2}(?:/|$)~',$value))return false;
        }
        return $seen!==[];
    }

    /** Inspect a byte-pinned, private full target package under the existing
     * owner lease. The caller must obtain the pin from the trusted launcher,
     * never from a request. No stage, journal, ledger or live product writes. */
    public function inspectFirstHopPackage(string $reference,string $baselineHtaccess,string $entrySha,string $package,string $trustedSha): array
    {
        return \Sokna\PublicEdge\Core\PublicLifecycleAdmission::owner($this->storageRoot,function()use($reference,$baselineHtaccess,$entrySha,$package,$trustedSha):array {
            [$proof]=$this->firstHopPackageWire($reference,$baselineHtaccess,$entrySha,$package,$trustedSha);
            return $proof;
        });
    }

    /** Internal verifier shared by read-only admission and private preparation.
     * Its caller owns the same exclusive request-lifetime lifecycle lease. */
    /** An independently approved distributor may embed only public epoch-one
     * trust in the already trusted, manually placed first-hop executable.
     * The receipt digest is a binding, NOT proof of external approval; this
     * method cannot establish the publisher or authorize a release. */
    private function firstHopGenesis(array $binding,string $packageSha):?array
    {
        $g=$binding['publisher_genesis_v1']??null;if($g===null)return null;
        $reject=static function():never{throw new PublicUpdateException('first_hop_publisher_genesis_invalid','Embedded publisher genesis is not qualified.',409);};
        if(!is_array($g)||array_keys($g)!==['format','package_sha256','source_commit','approval_receipt_sha256','trust_base64']||$g['format']!=='sokna-first-hop-publisher-genesis-v1'||$g['package_sha256']!==$packageSha||!is_string($g['source_commit'])||!preg_match('/\A[a-f0-9]{40}\z/D',$g['source_commit'])||!is_string($g['approval_receipt_sha256'])||!preg_match('/\A[a-f0-9]{64}\z/D',$g['approval_receipt_sha256'])||!is_string($g['trust_base64'])||strlen($g['trust_base64'])>87384||!extension_loaded('sodium'))$reject();
        $raw=base64_decode($g['trust_base64'],true);if(!is_string($raw)||strlen($raw)>65536||base64_encode($raw)!==$g['trust_base64'])$reject();
        try{$trust=json_decode($raw,true,32,JSON_THROW_ON_ERROR);}catch(\Throwable){$reject();}
        if(!is_array($trust)||count($trust)!==4||($trust['signature_policy']??null)!=='required'||($trust['foundation_epoch']??null)!==1)$reject();
        $id=$trust['active_key_id']??null;$keys=$trust['ed25519_public_keys']??null;
        if(!is_string($id)||!preg_match('/\A[A-Za-z0-9][A-Za-z0-9._-]{0,63}\z/D',$id)||!is_array($keys)||array_keys($keys)!==[$id]||!is_string($keys[$id]))$reject();
        $pub=base64_decode($keys[$id],true);if(!is_string($pub)||strlen($pub)!==SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES||base64_encode($pub)!==$keys[$id])$reject();
        return ['raw'=>$raw,'sha256'=>hash('sha256',$raw),'key_id'=>$id];
    }

    private function firstHopFilesWithGenesis(array $files,array $binding):array
    {
        $g=$this->firstHopGenesis($binding,$binding['package_sha256']);
        if($g!==null)$files[]=['path'=>'resources/update-trust-v1.json','size'=>strlen($g['raw']),'sha256'=>$g['sha256']];
        return $files;
    }

    private function firstHopPackageWire(string $reference,string $baselineHtaccess,string $entrySha,string $package,string $trustedSha): array
    {
        $reject=static function(string $code):never{throw new PublicUpdateException($code,'First-hop package is not qualified.',409);};
        if(!class_exists(ZipArchive::class))$reject('zip_unavailable');
        if(!preg_match('/\A[a-f0-9]{64}\z/D',$trustedSha)||!str_starts_with($package,rtrim($this->storageRoot,'/\\').'/')||realpath($package)!==$package)$reject('first_hop_package_path');
        $st=@lstat($package);if(!is_array($st)||($st['mode']&0170000)!==0100000||$st['nlink']!==1||($st['mode']&0077)!==0||$st['size']<1||$st['size']>self::MAX_PACKAGE)$reject('first_hop_package_path');
        if(!hash_equals($trustedSha,(string)hash_file('sha256',$package)))$reject('first_hop_package_hash');
        $origin=$this->inspectFirstHopOrigin($reference,$baselineHtaccess,$entrySha);
        $z=new ZipArchive();if($z->open($package,ZipArchive::RDONLY)!==true)$reject('invalid_zip');
        try{
            $stat=$z->statName('manifest.json');if(!is_array($stat)||$stat['size']<1||$stat['size']>4194304)$reject('first_hop_manifest_invalid');
            $raw=$z->getFromName('manifest.json');if(!is_string($raw))$reject('first_hop_manifest_invalid');
            $full=json_decode($raw,true,64,JSON_THROW_ON_ERROR);
            if(!is_array($full)||($full['format']??null)!=='sokna-component-package-v1')$reject('first_hop_manifest_invalid');
            $wire=$this->verifyUnifiedFullZip($z,$full,$raw,['entry_sha256'=>$entrySha,'origin'=>$origin]);
        }finally{$z->close();}
        clearstatcache(true,$package);
        if(!hash_equals($trustedSha,(string)hash_file('sha256',$package))||$this->inspectFirstHopOrigin($reference,$baselineHtaccess,$entrySha)!==$origin)$reject('first_hop_evidence_changed');
        $m=$wire['manifest'];$host=$m['provenance']['host_handler_v1'];
        $proof=['origin'=>$origin,'package_sha256'=>$trustedSha,'target_version'=>$m['version'],
            'target_canonical_tree_sha256'=>$host['target_canonical_tree_sha256'],'target_raw_tree_sha256'=>$m['target']['managed_tree_sha256'],
            'changed_count'=>count($m['files']),'deleted_count'=>count($m['deletes']),
            'recovery_entry_change_planned'=>in_array('recovery.php',array_column($m['files'],'path'),true),
            'mutation_authorized'=>false,'scope'=>'target_plan_only'];
        if($this->firstHopPublisherGenesis!==null){$proof['publisher_genesis_v1']=$this->firstHopPublisherGenesis;$this->firstHopGenesis($proof,$trustedSha);if(@lstat($this->componentRoot.'/resources/update-trust-v1.json')!==false)$reject('first_hop_publisher_already_provisioned');}
        return [$proof,$wire];
    }

    /** Prepare the existing hash-keyed Routine stage, without publishing an
     * activation pointer. The exact original JX ledger stays byte-identical.
     * Ordinary Routine/Emergency cannot activate this unpublished preparation.
     * Re-entering with the same trusted launcher verifies rather than replaces it. */
    public function prepareFirstHopStage(string $reference,string $baselineHtaccess,string $entrySha,string $package,string $trustedSha): array
    {
        return \Sokna\PublicEdge\Core\PublicLifecycleAdmission::owner($this->storageRoot,function()use($reference,$baselineHtaccess,$entrySha,$package,$trustedSha):array {
            $reject=static function(string $code):never{throw new PublicUpdateException($code,'First-hop private preparation is not qualified.',409);};
            [$proof,$wire]=$this->firstHopPackageWire($reference,$baselineHtaccess,$entrySha,$package,$trustedSha);
            $m=$wire['manifest'];$version=$m['version'];
            if(!is_string($version)||!preg_match('/\A[A-Za-z0-9][A-Za-z0-9._+-]{0,63}\z/D',$version))$reject('first_hop_stage_version');
            $safeDir=static function(string $p)use($reject):void{
                clearstatcache(true,$p);$st=@lstat($p);
                if(!is_array($st)||($st['mode']&0170000)!==0040000||($st['mode']&0077)!==0||realpath($p)!==$p)$reject('first_hop_stage_path');
            };
            $pinFile=static function(string $p)use($reject):string{
                clearstatcache(true,$p);$st=@lstat($p);
                if(!is_array($st)||($st['mode']&0170000)!==0100000||$st['nlink']!==1||realpath($p)!==$p)$reject('first_hop_stage_evidence');
                $sha=hash_file('sha256',$p);if(!is_string($sha))$reject('first_hop_stage_evidence');return $sha;
            };
            $bind=function()use($pinFile,$entrySha,$trustedSha,$proof):array{return [
                'format'=>'sokna-first-hop-private-stage-v1','launcher_sha256'=>$entrySha,'package_sha256'=>$trustedSha,
                'source_state_sha256'=>$pinFile($this->root().'/state.json'),
                'config_sha256'=>$pinFile($this->componentRoot.'/config.php'),
                'install_lock_sha256'=>$pinFile($this->componentRoot.'/install.lock'),
                'origin'=>$proof['origin'],'target_version'=>$proof['target_version'],
                'target_raw_tree_sha256'=>$proof['target_raw_tree_sha256']]+(isset($proof['publisher_genesis_v1'])?['publisher_genesis_v1'=>$proof['publisher_genesis_v1']]:[]);};
            $binding=$bind();$target=$this->stageDir($version,$trustedSha);
            // Never follow aliases, or open a shared staging directory. Both
            // parent directories and every prepared member must be private/regular.
            foreach([$this->root(),$this->root().'/staged',dirname($target)] as $dir){
                if(!file_exists($dir)&&!is_link($dir))$this->mkdir($dir);$safeDir($dir);
            }
            $verify=function(string $dir)use($m,$binding,$pinFile,$safeDir,$trustedSha,$reject):void{
                $safeDir($dir);$safeDir($dir.'/payload');
                foreach(['manifest.json','package.json','package.zip'] as $name)$pinFile($dir.'/'.$name);
                $entries=array_values(array_diff(scandir($dir)?:[],['.','..']));sort($entries,SORT_STRING);
                if($entries!==['manifest.json','package.json','package.zip','payload']||$this->readJson($dir.'/manifest.json')!==$m||$this->readJson($dir.'/package.json')!==$binding||!hash_equals($trustedSha,$pinFile($dir.'/package.zip')))$reject('first_hop_stage_changed');
                $it=new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir.'/payload',\FilesystemIterator::SKIP_DOTS),\RecursiveIteratorIterator::SELF_FIRST);
                foreach($it as $e){if($e->isLink())$reject('first_hop_stage_path');if($e->isDir())$safeDir($e->getPathname());else $pinFile($e->getPathname());}
                $this->verifyDirectory($dir.'/payload',(array)$m['files']);
            };
            $reused=file_exists($target)||is_link($target);
            if($reused)$verify($target);
            else{
                $bytes=(int)filesize($package);foreach($m['files'] as $e)$bytes+=(int)$e['size'];
                $free=@disk_free_space(dirname($target));if(!is_float($free)||$free<$bytes+16777216)$reject('first_hop_stage_space');
                // The exact hash-keyed scratch belongs only to this private
                // preparation under the exclusive lease. After a process cut,
                // discard incomplete bytes rather than trusting/reusing them.
                $tmp=$target.'.staging-first-hop';
                if(file_exists($tmp)||is_link($tmp)){
                    $safeDir($tmp);
                    foreach(array_diff(scandir($tmp)?:[],['.','..']) as $n){
                        if(!in_array($n,['payload','package.zip','manifest.json','package.json'],true)&&!preg_match('/\A(?:manifest|package)\.json\.tmp-[a-f0-9]{8}\z/D',$n))$reject('first_hop_stage_path');
                    }
                    $it=new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($tmp,\FilesystemIterator::SKIP_DOTS),\RecursiveIteratorIterator::SELF_FIRST);
                    foreach($it as $e){if($e->isLink())$reject('first_hop_stage_path');if($e->isDir())$safeDir($e->getPathname());else $pinFile($e->getPathname());}
                    $this->removeTree($tmp);clearstatcache(true,$tmp);
                    if(file_exists($tmp)||is_link($tmp))$reject('first_hop_stage_cleanup');
                }
                $this->mkdir($tmp.'/payload');
                try{
                    $this->extractPayload($package,$tmp.'/payload',(array)$m['files'],(array)($wire['payload_overrides']??[]));
                    $this->copyFileWithRetry($package,$tmp.'/package.zip','stage_package','package.zip',0600);
                    $this->writeJson($tmp.'/manifest.json',$m);$this->writeJson($tmp.'/package.json',$binding);
                    $verify($tmp);
                    if($bind()!==$binding||$this->inspectFirstHopOrigin($reference,$baselineHtaccess,$entrySha)!==$proof['origin'])$reject('first_hop_evidence_changed');
                    $this->renameWithRetry($tmp,$target,'stage_publish',$version);
                }finally{if(is_dir($tmp)&&!is_link($tmp))$this->removeTree($tmp);}
                $verify($target);
            }
            if($bind()!==$binding||$this->inspectFirstHopOrigin($reference,$baselineHtaccess,$entrySha)!==$proof['origin'])$reject('first_hop_evidence_changed');
            return ['target'=>$proof,'stage_key'=>$version.'/'.$trustedSha,'private_stage_verified'=>true,'reused'=>$reused,
                'activation_pointer_published'=>false,'mutation_authorized'=>false,'scope'=>'private_stage_only'];
        });
    }

    private function firstHopFileRuntimeQualified():bool
    {
        if(!class_exists(PublicUpdatePreflight::class,false))require_once $this->componentRoot.'/src/Update/PublicUpdatePreflight.php';
        return PublicUpdatePreflight::firstHopFileRuntime()['qualified']===true;
    }

    /** Initial combined readiness: exact embedded package + original JX +
     * environment and DB metadata, before creating a persistent private stage.
     * Same engine and checks as the existing pre-activation inspector.
     */
    public function inspectFirstHopReadiness(string $reference,string $baselineHtaccess,string $entrySha,string $package,string $trustedSha):array
    {
        return \Sokna\PublicEdge\Core\PublicLifecycleAdmission::owner($this->storageRoot,function()use($reference,$baselineHtaccess,$entrySha,$package,$trustedSha):array {
            [$proof,$wire]=$this->firstHopPackageWire($reference,$baselineHtaccess,$entrySha,$package,$trustedSha);
            $m=$wire['manifest'];
            if($this->environmentPreflight===null)throw new PublicUpdateException('public_update_preflight_missing','Update environment inspector is unavailable.',503);
            $receipt=($this->environmentPreflight)('activate_prepare',(int)filesize($package),$this->firstHopFilesWithGenesis((array)$m['files'],$proof),(array)$m['deletes'],$this->currentVersion());
            if(!is_array($receipt))throw new PublicUpdateException('public_update_preflight_missing','Update environment receipt is unavailable.',503);
            if($this->inspectFirstHopOrigin($reference,$baselineHtaccess,$entrySha)!==$proof['origin'])throw new PublicUpdateException('first_hop_evidence_changed','Origin changed during environment inspection.',409);
            return ['environment'=>$receipt,'target'=>$proof,'mutation_authorized'=>false,'scope'=>'initial_readiness_only','release_ready'=>false];
        });
    }

    /** Pre-activation environment receipt. This is intentionally read-only:
     * an idle, exact private stage and successful DB inspection are not a
     * verified backup, a writer fence or a license to activate. */
    public function inspectFirstHopActivationEnvironment(string $reference,string $baselineHtaccess,string $entrySha,string $package,string $trustedSha):array
    {
        return \Sokna\PublicEdge\Core\PublicLifecycleAdmission::owner($this->storageRoot,function()use($reference,$baselineHtaccess,$entrySha,$package,$trustedSha):array {
            [$proof,$wire]=$this->firstHopPackageWire($reference,$baselineHtaccess,$entrySha,$package,$trustedSha);
            $m=$wire['manifest'];$stage=$this->stageDir($m['version'],$trustedSha);
            // Prepare is idempotent on a completed stage; refuse to create a stage here.
            if(!is_file($stage.'/package.json'))throw new PublicUpdateException('first_hop_stage_required','Prepare the exact private package first.',409);
            $prepared=$this->prepareFirstHopStage($reference,$baselineHtaccess,$entrySha,$package,$trustedSha);
            if(($prepared['reused']??false)!==true)throw new PublicUpdateException('first_hop_stage_required','Prepare the exact private package first.',409);
            if($this->environmentPreflight===null)throw new PublicUpdateException('public_update_preflight_missing','Update environment inspector is unavailable.',503);
            $receipt=($this->environmentPreflight)('activate_prepare',(int)filesize($package),$this->firstHopFilesWithGenesis((array)$m['files'],$proof),(array)$m['deletes'],$this->currentVersion());
            if(!is_array($receipt))throw new PublicUpdateException('public_update_preflight_missing','Update environment receipt is unavailable.',503);
            if($this->inspectFirstHopOrigin($reference,$baselineHtaccess,$entrySha)!==$proof['origin'])throw new PublicUpdateException('first_hop_evidence_changed','Origin changed during environment inspection.',409);
            return ['environment'=>$receipt,'target'=>$proof,'mutation_authorized'=>false,'scope'=>'activation_environment_only','release_ready'=>false];
        });
    }

    /** Open the existing Routine transaction and obtain its real backup and
     * isolated-restore receipt before any product mutation. The exact launcher
     * remains the only owner of this pre-apply phase. No activate authority. */
    public function prepareFirstHopActivation(string $reference,string $baselineHtaccess,string $entrySha,string $package,string $trustedSha):array
    {
        return \Sokna\PublicEdge\Core\PublicLifecycleAdmission::owner($this->storageRoot,function()use($reference,$baselineHtaccess,$entrySha,$package,$trustedSha):array {
            if($this->labDrain===null||$this->labBackup===null||$this->labVerify===null||$this->labAbortRestore===null||$this->migrationPending===null||$this->environmentPreflight===null)throw new PublicUpdateException('first_hop_runtime_unqualified','Shared backup and recovery runtime is required.',409);
            $prepared=$this->prepareFirstHopStage($reference,$baselineHtaccess,$entrySha,$package,$trustedSha);
            $proof=$prepared['target'];$version=$proof['target_version'];$dir=$this->stageDir($version,$trustedSha);
            $m=$this->readJson($dir.'/manifest.json');$binding=$this->readJson($dir.'/package.json');
            $preflight=$this->requireEnvironment('activate_prepare',(int)filesize($package),$this->firstHopFilesWithGenesis((array)$m['files'],$binding),(array)$m['deletes']);
            $statePath=$this->root().'/state.json';$raw=$this->firstHopExactBytes($statePath,8388608);
            if(!hash_equals($binding['source_state_sha256'],hash('sha256',$raw))||$this->inspectFirstHopOrigin($reference,$baselineHtaccess,$entrySha)!==$proof['origin'])throw new PublicUpdateException('first_hop_evidence_changed','Origin changed before recovery preparation.',409);
            $original=json_decode($raw,true,64,JSON_THROW_ON_ERROR);$s=$original;$tx=gmdate('Ymd-His').'-'.bin2hex(random_bytes(5));
            // Include the real host rules preimage even if the successor would
            // otherwise leave .htaccess unchanged. No fence or live writes here.
            $files=$this->firstHopFilesWithGenesis((array)$m['files'],$binding);if(!in_array('.htaccess',array_column($files,'path'),true))$files[]=['path'=>'.htaccess'];
            $recovery=$this->createRecoveryPoint('before_first_hop_'.$version,'first-hop',$files,(array)$m['deletes'],$tx,$binding,$raw);
            $rid=$recovery['id'];$rd=$this->root().'/recovery-points/'.$rid;$pin=hash_file('sha256',$rd.'/manifest.json');
            if(!is_string($pin)||$this->inspectFirstHopOrigin($reference,$baselineHtaccess,$entrySha)!==$proof['origin']||!hash_equals($binding['source_state_sha256'],hash('sha256',$this->firstHopExactBytes($statePath,8388608))))throw new PublicUpdateException('first_hop_evidence_changed','Origin changed during recovery preparation.',409);
            $s['staged']=['version'=>$version,'base_version'=>$m['base']['version'],'base_tree_sha256'=>$m['base']['managed_tree_sha256'],'target_tree_sha256'=>$m['target']['managed_tree_sha256'],'package_sha256'=>$trustedSha,'stage_key'=>$version.'/'.$trustedSha,'signature_status'=>'embedded_pinned_package','strict_multibaseline_v1'=>true,'staged_at'=>gmdate('c'),'host_handler_v1'=>$m['provenance']['host_handler_v1'],'first_hop_v1'=>$binding];
            $s['activation_journal']=['transaction_id'=>$tx,'version'=>$version,'previous_version'=>$original['active_version'],'target_tree_sha256'=>$m['target']['managed_tree_sha256'],'recovery_id'=>$rid,'phase'=>'db_backup_prepare','started_at'=>gmdate('c'),'recovery_ready_at'=>gmdate('c'),'recovery_owner_manifest_sha256'=>$pin,'first_hop_v1'=>$binding,'first_hop_stage_manifest_sha256'=>hash_file('sha256',$dir.'/manifest.json'),'environment_preflight'=>$preflight,'lab_db_backup_required'=>true,'restore_proof_required'=>true];
            // Publish the existing journal before its existing marker. A cut at
            // either boundary can be reconciled by abortFirstHopPreparation.
            $this->firstHopSaveState($s);
            $this->beginMaintenance($version,'first-hop',$tx);$this->firstHopSyncFile($this->maintenanceLockPath());$this->firstHopSyncDirectory($this->root());
            return ($this->labDrain)($tx,function()use($reference,$baselineHtaccess,$entrySha,$trustedSha,$dir,$m,$tx,$rid):array {
                [$state,$journal,$binding,$recovery,$raw]=$this->firstHopPreapplyEvidence($reference,$baselineHtaccess,$entrySha,$trustedSha);
                if(!$this->labOwnedMarker($tx))throw new PublicUpdateException('first_hop_marker_missing','First-hop maintenance marker is missing.',409);
                $ctx=$this->labBackupContext($journal,$state['staged']);
                ($this->labBackup)($ctx);($this->labVerify)($ctx);
                $final=$this->requireEnvironment('activate',(int)filesize($dir.'/package.zip'),$this->firstHopFilesWithGenesis((array)$m['files'],$binding),(array)$m['deletes']);
                [$state,$journal]=$this->firstHopPreapplyEvidence($reference,$baselineHtaccess,$entrySha,$trustedSha);
                $state['activation_journal']['environment_preflight']=$final;$state['activation_journal']['lab_db_backup_verified']=true;$state['activation_journal']['backup_verified_at']=gmdate('c');$this->firstHopSaveState($state);
                return ['transaction_id'=>$tx,'recovery_id'=>$rid,'backup_verified'=>true,'restore_verified'=>true,'phase'=>'db_backup_prepare','live_product_mutation_authorized'=>false,'scope'=>'existing_transaction_preapply_only'];
            });
        });
    }

    /** Abort only the same pre-apply transaction, restoring the exact original
     * ledger bytes after the existing provider reconciles its shadow objects.
     * Never restore or delete any live product/DB data in this phase. */
    public function abortFirstHopPreparation(string $reference,string $baselineHtaccess,string $entrySha,string $trustedSha):array
    {
        return \Sokna\PublicEdge\Core\PublicLifecycleAdmission::owner($this->storageRoot,function()use($reference,$baselineHtaccess,$entrySha,$trustedSha):array {
            if($this->labDrain===null||$this->labAbortRestore===null||$this->migrationPending===null)throw new PublicUpdateException('first_hop_runtime_unqualified','Shared backup runtime is required.',409);
            [$state,$journal]=$this->firstHopPreapplyEvidence($reference,$baselineHtaccess,$entrySha,$trustedSha);
            $tx=$journal['transaction_id'];$hasMarker=$this->labOwnedMarker($tx);
            $finish=function()use($reference,$baselineHtaccess,$entrySha,$trustedSha,$tx,$hasMarker):array {
                [$state,$journal,$binding,$recovery,$raw]=$this->firstHopPreapplyEvidence($reference,$baselineHtaccess,$entrySha,$trustedSha);
                if($journal['transaction_id']!==$tx||$this->labOwnedMarker($tx)!==$hasMarker||($this->migrationPending)()!==[])throw new PublicUpdateException('first_hop_abort_unqualified','First-hop pre-apply identity changed.',409);
                $ctx=$this->labBackupContext($journal,$state['staged']);($this->labAbortRestore)($ctx,$hasMarker);
                if($hasMarker){$this->clearMaintenance();$this->firstHopSyncDirectory($this->root());}
                $this->firstHopWriteDurable($this->root().'/state.json',$raw);
                if(!hash_equals($binding['source_state_sha256'],hash('sha256',$this->firstHopExactBytes($this->root().'/state.json',8388608)))||$this->inspectFirstHopOrigin($reference,$baselineHtaccess,$entrySha)!==$binding['origin'])throw new PublicUpdateException('first_hop_abort_unproven','Original installation state was not proven.',409);
                return ['transaction_id'=>$tx,'aborted'=>true,'source_state_restored'=>true,'live_product_mutation_authorized'=>false];
            };
            return $hasMarker?($this->labDrain)($tx,$finish):$finish();
        });
    }

    /** Derive the entire pre-apply authority from the pinned recovery manifest,
     * original ledger, original ZIP and live inventory. No new state engine. */
    private function firstHopPreapplyEvidence(string $reference,string $baselineHtaccess,string $entrySha,string $trustedSha,bool $allowFenced=false,bool $allowHandoff=false,bool $targetOnly=false):array
    {
        $reject=static function():never{throw new PublicUpdateException('first_hop_preapply_unqualified','First-hop pre-apply transaction cannot be proven.',409);};
        $s=$this->state();$j=$s['activation_journal']??null;$st=$s['staged']??null;$b=$j['first_hop_v1']??null;
        $phases=$allowFenced?['db_backup_prepare','first_hop_fence','first_hop_apply','first_hop_applied','first_hop_rollback']:['db_backup_prepare'];
        if($allowHandoff)$phases=array_merge($phases,['first_hop_handoff','first_hop_handoff_rollback','pending_external_verification','first_hop_cleanup']);
        if(!is_array($j)||!is_array($st)||!is_array($b)||!in_array($j['phase']??null,$phases,true)||($j['lab_db_backup_required']??null)!==true||($j['restore_proof_required']??null)!==true||($st['first_hop_v1']??null)!==$b||($b['format']??null)!=='sokna-first-hop-private-stage-v1'||($b['launcher_sha256']??null)!==$entrySha||($b['package_sha256']??null)!==$trustedSha||($st['package_sha256']??null)!==$trustedSha||$s['db_forward_fence']!==null)$reject();
        $genesis=$this->firstHopGenesis($b,$trustedSha);
        if(!$targetOnly&&($b['publisher_genesis_v1']??null)!==$this->firstHopPublisherGenesis)$reject();
        $pendingPhase=in_array($j['phase'],['pending_external_verification','first_hop_cleanup'],true);
        if($pendingPhase?(!$allowHandoff||$s['pending_verification']!==$this->firstHopPending($j,$st)):$s['pending_verification']!==null)$reject();
        if($targetOnly&&!$pendingPhase)$reject();
        $tx=$j['transaction_id']??null;$rid=$j['recovery_id']??null;$v=$j['version']??null;
        if(!is_string($tx)||!preg_match('/\A[0-9]{8}-[0-9]{6}-[a-f0-9]{10}\z/D',$tx)||!is_string($rid)||!preg_match('/\A[0-9]{8}-[0-9]{6}-[a-f0-9]{8}\z/D',$rid)||!is_string($v)||$v!==($b['target_version']??null)||$v!==($st['version']??null))$reject();
        $dir=$this->stageDir($v,$trustedSha);$rd=$this->root().'/recovery-points/'.$rid;
        $stageRaw=$this->firstHopExactBytes($dir.'/manifest.json',4194304);$manifest=json_decode($stageRaw,true,64,JSON_THROW_ON_ERROR);
        $recoveryRaw=$this->firstHopExactBytes($rd.'/manifest.json',4194304);$recovery=json_decode($recoveryRaw,true,64,JSON_THROW_ON_ERROR);
        $raw=$this->firstHopExactBytes($rd.'/origin-state.json',8388608);$original=json_decode($raw,true,64,JSON_THROW_ON_ERROR);
        if(!hash_equals((string)($j['first_hop_stage_manifest_sha256']??''),hash('sha256',$stageRaw))||!hash_equals((string)($j['recovery_owner_manifest_sha256']??''),hash('sha256',$recoveryRaw))||!hash_equals($b['source_state_sha256'],hash('sha256',$raw))||($recovery['first_hop_v1']??null)!==$b||($recovery['id']??null)!==$rid||($recovery['transaction_id']??null)!==$tx||($recovery['product_tree_sha256']??null)!==$b['origin']['raw_tree_sha256']||($manifest['target']['managed_tree_sha256']??null)!==$b['target_raw_tree_sha256']||($j['target_tree_sha256']??null)!==$b['target_raw_tree_sha256']||($st['target_tree_sha256']??null)!==$b['target_raw_tree_sha256']||($j['previous_version']??null)!==$b['origin']['version']||($recovery['version']??null)!==$b['origin']['version'])$reject();
        $current=$s;$current['staged']=null;$current['activation_journal']=null;$current['pending_verification']=null;if($current!==$original||($original['staged']??null)!==null||($original['activation_journal']??null)!==null)$reject();
        foreach(['config.php'=>'config_sha256','install.lock'=>'install_lock_sha256'] as $path=>$key)if(!hash_equals($b[$key],hash('sha256',$this->firstHopExactBytes($this->componentRoot.'/'.$path,1048576))))$reject();
        if(!hash_equals($trustedSha,$this->firstHopExactHash($dir.'/package.zip',self::MAX_PACKAGE))||$this->readJson($dir.'/package.json')!==$b)$reject();
        $fenced=($j['phase']??null)!=='db_backup_prepare';
        if(!$fenced&&$this->inspectFirstHopOriginState($reference,$baselineHtaccess,$entrySha,$s)!==$b['origin'])$reject();
        if($fenced){
            if(!$allowFenced||!$this->labOwnedMarker($tx))$reject();
            $launcher=$this->componentRoot.'/sokna-first-hop.php';clearstatcache(true,$launcher);
            if(!$targetOnly&&($_SERVER['SCRIPT_FILENAME']??null)!==$launcher)$reject();
            if(file_exists($launcher)||is_link($launcher)){
                if(!hash_equals($entrySha,hash('sha256',$this->firstHopExactBytes($launcher,12582912))))$reject();
            }elseif(!$targetOnly||$j['phase']!=='first_hop_cleanup')$reject();
            $this->firstHopMixedInventory($reference,$baselineHtaccess,$j,$b,$recovery,$manifest,$entrySha,$targetOnly);
        }
        $existing=[];foreach($recovery['entries'] as $e){
            $rel=$this->safeRelative($e['path']);$path=$this->componentRoot.'/'.$rel;
            if($e['existed']===true){$existing[]=$e;if(!hash_equals($e['sha256'],$this->firstHopExactHash($rd.'/payload/'.$rel,self::MAX_EXPANDED))||(!$fenced&&!hash_equals($e['sha256'],$this->firstHopExactHash($path,self::MAX_EXPANDED))))$reject();}
            elseif(($e['absent_before']??null)!==true||(!$fenced&&(file_exists($path)||is_link($path))))$reject();
        }
        $this->verifyDirectory($rd.'/payload',$existing);$this->verifyDirectory($dir.'/payload',(array)$manifest['files']);
        foreach($manifest['files'] as $e)if(!hash_equals($e['sha256'],$this->firstHopExactHash($dir.'/payload/'.$e['path'],self::MAX_EXPANDED)))$reject();
        return [$s,$j,$b,$recovery,$raw];
    }

    /** Temporary web fence derived only from the exact original host rules.
     * It is part of the existing activation journal, never a new lifecycle. */
    private function firstHopFenceBytes(string $original,array $journal):string
    {
        $f=$journal['first_hop_web_fence']??null;
        if(!is_array($f)||!is_string($f['token']??null)||!preg_match('/\A[a-f0-9]{48}\z/D',$f['token'])||!is_string($f['base_path']??null)||!preg_match('~\A(?:/[A-Za-z0-9_-]+)*\z~D',$f['base_path'])||($f['base_path'].'/sokna-first-hop.php')!==($_SERVER['SCRIPT_NAME']??null))throw new PublicUpdateException('first_hop_fence_unqualified','Temporary web fence identity is invalid.',409);
        $path=$f['base_path'].'/sokna-first-hop\.php';
        // No redirect target, user data or credential. The random response is
        // only an instance-specific witness that the server used these rules.
        return "# SOKNA temporary transaction fence\nErrorDocument 503 \"SOKNA-FENCE-".$f['token']."\"\n<IfModule mod_rewrite.c>\nRewriteEngine On\nRewriteOptions InheritDownBefore\nRewriteCond %{REQUEST_URI} !^".$path."$\nRewriteRule ^ - [R=503,END]\n</IfModule>\n".$original;
    }

    /** Test the real HTTPS server, not a PHP flag or an inferred .htaccess
     * capability. Use only the already-installed base_url and verify TLS.
     * A host that cannot self-probe must stop before any product apply. */
    private function firstHopProbeFence(string $baseUrl,array $journal,array $recovery):void
    {
        $f=$journal['first_hop_web_fence'];$this->firstHopProbeOrigin($baseUrl,$f['base_path']);
        $runtime=PublicUpdatePreflight::firstHopFileRuntime();
        $lsapi=$runtime['qualified']&&$runtime['server']==='litespeed'&&$runtime['handler']==='lsapi';
        $paths=['/','/index.php','/health','/emergency.php','/recovery.php','/setup/index.php','/setup/api.php','/assets/product-ui.css','/src/Core/Database.php','/.htaccess'];
        $temp=$recovery['temporary_paths']['.htaccess']??null;
        if(!is_string($temp)||$temp!==$this->transactionTemporaryPath('.htaccess',(string)$journal['transaction_id']))throw new PublicUpdateException('first_hop_fence_unqualified','Fence recovery reservation is missing.',409);
        $paths[]='/'.$temp;
        if($lsapi)$paths[]='/emergency-next.php';
        $private=['/.htaccess','/'.$temp];$privateBytes=[];
        if($lsapi){
            foreach($private as $p){$file=$this->componentRoot.$p;if(@lstat($file)!==false)$privateBytes[$p]=$this->firstHopExactBytes($file,16384);}
        }
        // Apache retains its immediate exact witness. LSAPI caches rewritten
        // rules briefly; require convergence and two complete fresh rounds.
        // The journal and writer fence stay held; no product write on timeout.
        $deadline=microtime(true)+24;$stable=0;$failed='/';
        if($lsapi){
            clearstatcache(true,$this->componentRoot.'/.htaccess');$mtime=@filemtime($this->componentRoot.'/.htaccess');
            if(!is_int($mtime)||$mtime>time()+120)throw new PublicUpdateException('first_hop_fence_unqualified','Web fence timestamp is not qualified.',409);
            $delay=max(0,$mtime+12-microtime(true));
            if($delay>15)throw new PublicUpdateException('first_hop_fence_unqualified','Web fence timestamp is not qualified.',409);
            if($delay>0)usleep((int)ceil($delay*1000000));
        }
        do{
            $round=true;
            foreach($paths as $p){
                $remaining=$deadline-microtime(true);if($lsapi&&$remaining<=0){$failed=$p;$round=false;break;}
                $ctx=stream_context_create(['http'=>['method'=>'GET','timeout'=>$lsapi?min(4.0,max(0.1,$remaining)):4,'ignore_errors'=>true,'follow_location'=>0,'max_redirects'=>0,'header'=>"Cache-Control: no-cache\r\nConnection: close\r\n"],'ssl'=>['verify_peer'=>true,'verify_peer_name'=>true,'allow_self_signed'=>false]]);
                unset($http_response_header);$body=@file_get_contents($baseUrl.$p.'?sokna_fence_probe='.bin2hex(random_bytes(8)),false,$ctx,0,65536);
                $status=(string)($http_response_header[0]??'');
                if(!$this->firstHopFenceResponseQualified($status,$body,$f['token'],$lsapi&&in_array($p,$private,true),$privateBytes[$p]??'')){$failed=$p;$round=false;break;}
            }
            if($round){if(!$lsapi||++$stable===2)return;}else $stable=0;
            if(!$lsapi||microtime(true)>=$deadline)break;
            usleep(1000000);
        }while(microtime(true)<$deadline);
        throw new PublicUpdateException('first_hop_web_fence_unverified','Actual HTTPS route did not prove the temporary fence.',409,['route'=>$failed]);
    }

    private function firstHopFenceResponseQualified(string $status,string|false $body,string $token,bool $privateDenial,string $raw):bool
    {
        if(!is_string($body))return false;
        if(preg_match('~\AHTTP/\d(?:\.\d)? 503(?: |$)~D',$status)&&str_contains($body,'SOKNA-FENCE-'.$token))return true;
        // Only the two exact reserved dotfile URLs may use independent server
        // denial. No arbitrary 403, redirect, timeout or stale 200 is a witness.
        if(!$privateDenial||!preg_match('~\AHTTP/\d(?:\.\d)? 403(?: |$)~D',$status)||strlen($body)>8192||$body==='')return false;
        if(str_contains($body,'SOKNA temporary transaction fence')||str_contains($body,'cPanel-generated handler'))return false;
        foreach(preg_split('/\r?\n/',$raw)?:[] as $line){$line=trim($line);if(strlen($line)>=12&&str_contains($body,$line))return false;}
        return true;
    }

    /** Verify the restored target rules have displaced the temporary SOKNA-FENCE.
     * LiteSpeed may cache rewrite rules after the file rename; the handoff is not
     * complete until the existing Emergency managed view is actually reachable. */
    private function firstHopProbeInstalledOwner(string $baseUrl,array $journal):void
    {
        $f=$journal['first_hop_web_fence']??null;
        if(!is_array($f)||!is_string($f['base_path']??null))throw new PublicUpdateException('first_hop_handoff_unqualified','Installed Emergency route identity is missing.',409);
        $this->firstHopProbeOrigin($baseUrl,$f['base_path']);
        $runtime=PublicUpdatePreflight::firstHopFileRuntime();
        $lsapi=($runtime['qualified']??false)===true&&($runtime['server']??'')==='litespeed'&&($runtime['handler']??'')==='lsapi';
        $htaccess=$this->componentRoot.'/.htaccess';
        $deadline=microtime(true)+30;$stable=0;$failed='/emergency.php?ui=managed';
        if($lsapi){
            clearstatcache(true,$htaccess);$mtime=@filemtime($htaccess);
            if(!is_int($mtime)||$mtime>time()+120)throw new PublicUpdateException('first_hop_handoff_unqualified','Restored host-rules timestamp is not qualified.',409);
            $delay=max(0,$mtime+12-microtime(true));
            if($delay>15)throw new PublicUpdateException('first_hop_handoff_unqualified','Restored host-rules timestamp is not qualified.',409);
            if($delay>0)usleep((int)ceil($delay*1000000));
        }
        $cookie='';$probeObservations=[];
        do{
            $round=true;
            foreach([
                ['/emergency.php?ui=managed','managed'],
                ['/emergency-next.php','direct'],
            ] as [$path,$kind]){
                $remaining=$deadline-microtime(true);
                if($lsapi&&$remaining<=0){$failed=$path;$round=false;break;}
                $headers="Cache-Control: no-cache, max-age=0\r\nPragma: no-cache\r\nConnection: close\r\n";
                if($cookie!=='')$headers.="Cookie: ".$cookie."\r\n";
                $ctx=stream_context_create(['http'=>['method'=>'GET','timeout'=>$lsapi?min(4.0,max(0.1,$remaining)):4,'ignore_errors'=>true,'follow_location'=>0,'max_redirects'=>0,'header'=>$headers],'ssl'=>['verify_peer'=>true,'verify_peer_name'=>true,'allow_self_signed'=>false]]);
                if(function_exists('error_clear_last'))error_clear_last();
                unset($http_response_header);$body=@file_get_contents($baseUrl.$path,false,$ctx,0,65536);$status=(string)($http_response_header[0]??'');
                foreach($http_response_header??[] as $header){if(stripos($header,'Set-Cookie:')===0){$pair=trim(explode(';',substr($header,11),2)[0]);if($pair!=='')$cookie=$pair;break;}}
                $statusCode=preg_match('~\\AHTTP/\\d(?:\\.\\d)? (\\d{3})(?: |$)~D',$status,$statusMatch)===1?(int)$statusMatch[1]:0;
                $transportError='';
                if(!is_string($body)){
                    $last=error_get_last();$message=strtolower(is_array($last)?(string)($last['message']??''):'');
                    $transportError=(str_contains($message,'ssl')||str_contains($message,'certificate'))?'tls':((str_contains($message,'timed out'))?'timeout':((str_contains($message,'connection')||str_contains($message,'failed to open stream'))?'transport':'read'));
                }
                $probeObservations[]=['route'=>$kind,'status'=>$statusCode,'body_read'=>is_string($body),'body_bytes'=>is_string($body)?strlen($body):0,'login_form'=>is_string($body)&&str_contains($body,'action="?ui=managed&amp;action=login"'),'password_field'=>is_string($body)&&str_contains($body,'id="emergency_password"'),'fence_marker'=>is_string($body)&&str_contains($body,'SOKNA-FENCE-'),'transport_error'=>$transportError];
                if(count($probeObservations)>4)array_shift($probeObservations);
                $qualified=$kind==='managed'?$this->firstHopManagedOwnerResponseQualified($status,$body):$this->firstHopDirectManagedResponseQualified($status,$body);
                if(!$qualified){$failed=$path;$round=false;break;}
            }
            if($round){if(!$lsapi||++$stable===2)return;}else $stable=0;
            if(!$lsapi||microtime(true)>=$deadline)break;
            usleep(1000000);
        }while(microtime(true)<$deadline);
        throw new PublicUpdateException('first_hop_handoff_unverified','Installed Emergency route did not converge after restoring target host rules.',409,['route'=>$failed,'probe'=>$probeObservations]);
    }

    private function firstHopManagedOwnerResponseQualified(string $status,string|false $body):bool
    {
        return is_string($body)
            && preg_match('~\\AHTTP/\\d(?:\\.\\d)? 200(?: |$)~D',$status)===1
            && !str_contains($body,'SOKNA-FENCE-')
            && str_contains($body,'action="?ui=managed&amp;action=login"')
            && str_contains($body,'id="emergency_password"');
    }

    private function firstHopDirectManagedResponseQualified(string $status,string|false $body):bool
    {
        return is_string($body)
            && preg_match('~\\AHTTP/\\d(?:\\.\\d)? (?:403|404)(?: |$)~D',$status)===1
            && !str_contains($body,'SOKNA-FENCE-');
    }

    private function firstHopProbeOrigin(string $baseUrl,string $basePath):void
    {
        $u=parse_url($baseUrl);
        $host=is_array($u)?($u['host']??''):'';
        $authority=$host.(isset($u['port'])?':'.$u['port']:'');
        if(!is_array($u)||($u['scheme']??null)!=='https'||!is_string($host)||!preg_match('/\A[A-Za-z0-9.-]+\z/D',$host)||isset($u['user'])||isset($u['pass'])||isset($u['query'])||isset($u['fragment'])||($u['path']??'')!==$basePath||strcasecmp($authority,(string)($_SERVER['HTTP_HOST']??''))!==0||$baseUrl!=='https://'.$authority.$basePath||!filter_var(ini_get('allow_url_fopen'),FILTER_VALIDATE_BOOLEAN))throw new PublicUpdateException('first_hop_https_probe_unqualified','Installed HTTPS origin cannot be independently probed.',409);
    }

    /** Verify every live product path against the exact JX reference, the
     * pinned target delta and the transaction's reserved sibling paths. Only
     * an interrupted atomic replacement may leave an incomplete sibling. */
    private function firstHopMixedInventory(string $reference,string $baselineHtaccess,array $journal,array $binding,array $recovery,array $manifest,string $entrySha,bool $targetOnly=false):array
    {
        $reject=static function():never{throw new PublicUpdateException('first_hop_mixed_tree_unqualified','Live paths do not match the pinned transaction.',409);};
        if(!hash_equals('14a5035cefc222c1f33e3508a9d4b15cceef62b06bb40e83f0b49456c44a4b89',hash('sha256',$reference))||!hash_equals('82d438b07ca26f4a70afc9537464035bb8754e30b716b361d4d6ec21b4c8e335',hash('sha256',$baselineHtaccess)))$reject();
        $ref=json_decode($reference,true,64,JSON_THROW_ON_ERROR);$legacyOrigin=array_column($ref['files'],'sha256','path');$preservedRuntime=[];
        foreach(self::PRESERVED_RUNTIME_FILES as $rel){if(!isset($legacyOrigin[$rel]))$reject();$preservedRuntime[$rel]=$legacyOrigin[$rel];unset($legacyOrigin[$rel]);}
        $origin=$legacyOrigin;$protected=array_column($ref['protected_files'],'sha256','path');
        $dir=$this->root().'/recovery-points/'.$recovery['id'];$old=$this->firstHopExactBytes($dir.'/payload/.htaccess',4096);
        if(!class_exists(PublicHostHandler::class,false))require_once __DIR__.'/PublicHostHandler.php';
        $host=PublicHostHandler::classify($baselineHtaccess,hash('sha256',$baselineHtaccess),$old);$origin['.htaccess']=$host['actual_sha256'];$legacyOrigin['.htaccess']=$host['actual_sha256'];
        if($this->treeDigest($origin)!==$binding['origin']['raw_tree_sha256'])$reject();
        $target=$origin;foreach($manifest['deletes'] as $rel)unset($target[$rel]);foreach($manifest['files'] as $e)$target[$e['path']]=$e['sha256'];
        if($this->treeDigest($target)!==$binding['target_raw_tree_sha256'])$reject();
        $fence=$targetOnly?'':hash('sha256',$this->firstHopFenceBytes($old,$journal));$temps=array_fill_keys(array_values($recovery['temporary_paths']),true);
        $handoff=in_array($journal['phase']??null,['first_hop_handoff','first_hop_handoff_rollback','pending_external_verification','first_hop_cleanup'],true);
        $actual=[];$seenProtected=[];$seenPreservedRuntime=[];$foundTemps=[];$genesisPresent=false;$genesis=$this->firstHopGenesis($binding,$binding['package_sha256']);
        $walk=function(string $dir,string $prefix='')use(&$walk,&$actual,&$seenProtected,&$seenPreservedRuntime,&$foundTemps,&$genesisPresent,$genesis,$entrySha,$reject,$temps,$origin,$target,$protected,$preservedRuntime,$fence,$targetOnly,$handoff):void{
            foreach(new \FilesystemIterator($dir,\FilesystemIterator::SKIP_DOTS) as $entry){
                $rel=$prefix.$entry->getFilename();$path=$entry->getPathname();
                if($rel==='storage'||$this->runtimeExcluded($rel)||$this->sourceExcluded($rel)||$rel==='tools')continue;
                if($entry->isLink())$reject();
                if($entry->isDir()){$walk($path,$rel.'/');continue;}
                $hash=$this->firstHopExactHash($path,self::MAX_EXPANDED);
                if($rel==='sokna-first-hop.php'){if($hash!==$entrySha)$reject();continue;}
                if(isset($temps[$rel])){$foundTemps[]=$rel;continue;}
                if($rel==='resources/update-trust-v1.json'&&$genesis!==null){if($hash!==$genesis['sha256'])$reject();$genesisPresent=true;continue;}
                if(isset($preservedRuntime[$rel])){if($hash!==$preservedRuntime[$rel])$reject();$seenPreservedRuntime[$rel]=$hash;continue;}
                if(isset($protected[$rel])){if($hash!==$protected[$rel])$reject();$seenProtected[$rel]=$hash;continue;}
                if($rel==='.htaccess'){if(!in_array($hash,$targetOnly?[$target[$rel]]:($handoff?[$origin[$rel],$target[$rel],$fence]:[$origin[$rel],$fence]),true))$reject();}
                elseif(!in_array($hash,[$origin[$rel]??null,$target[$rel]??null],true))$reject();
                $actual[$rel]=$hash;
            }
        };
        $walk($this->componentRoot);ksort($seenProtected);ksort($protected);ksort($seenPreservedRuntime);ksort($preservedRuntime);
        if($seenProtected!==$protected||$seenPreservedRuntime!==$preservedRuntime)$reject();
        foreach($origin as $rel=>$h)if(isset($target[$rel])&&!isset($actual[$rel]))$reject();
        if(!isset($actual['.htaccess']))$reject();
        if($targetOnly){ksort($actual,SORT_STRING);ksort($target,SORT_STRING);if($foundTemps!==[]||$actual!==$target||($genesis!==null&&!$genesisPresent))$reject();}
        // Recovery identity is the original JX inventory plus recognized host INI.
        $legacy=$legacyOrigin+$preservedRuntime;
        foreach(['php.ini','.user.ini'] as $rel){$p=$this->componentRoot.'/'.$rel;if(file_exists($p)||is_link($p))$legacy[$rel]=hash('sha256',$this->firstHopExactBytes($p,1048576));}
        if($this->treeDigest($legacy)!==$recovery['managed_tree_sha256']||($binding['origin']['raw_legacy_tree_sha256']??null)!==$recovery['managed_tree_sha256'])$reject();
        return ['actual'=>$actual,'origin'=>$origin,'target'=>$target,'fence_sha256'=>$fence,'temporaries'=>$foundTemps,'genesis_present'=>$genesisPresent,'preserved_runtime_files'=>$preservedRuntime];
    }

    /** Apply the existing delta under a real web fence and verified DB backup.
     * Keep the fence and the existing journal until fresh target acceptance.
     * This internal revision does not commit, migrate or authorize release. */
    public function applyFirstHopFiles(string $reference,string $baselineHtaccess,string $entrySha,string $trustedSha,string $baseUrl,string $basePath):array
    {
        return \Sokna\PublicEdge\Core\PublicLifecycleAdmission::owner($this->storageRoot,function()use($reference,$baselineHtaccess,$entrySha,$trustedSha,$baseUrl,$basePath):array{
            // Require the observed handler's conservative cache contract.
            // No host ini change or global cache reset is attempted.
            if(!$this->firstHopFileRuntimeQualified()||$this->labDrain===null||$this->labVerify===null||$this->migrationPending===null)throw new PublicUpdateException('first_hop_runtime_unqualified','File activation requires qualified cache and writer runtime.',409);
            $this->firstHopProbeOrigin($baseUrl,$basePath);
            [$s,$j,$binding,$rec]=$this->firstHopPreapplyEvidence($reference,$baselineHtaccess,$entrySha,$trustedSha,true);
            if(!in_array($j['phase'],['db_backup_prepare','first_hop_fence'],true)||($j['lab_db_backup_verified']??false)!==true||!$this->labOwnedMarker($j['transaction_id']))throw new PublicUpdateException('first_hop_apply_unqualified','Only a verified pre-apply transaction may apply files.',409);
            $tx=$j['transaction_id'];$dir=$this->stageDir($j['version'],$trustedSha);$m=$this->readJson($dir.'/manifest.json');$rd=$this->root().'/recovery-points/'.$rec['id'];
            // This exact JX first-hop target is code-only; subsequent normal
            // updates retain their own migration and DB-forward policy.
            foreach(array_merge(array_column($m['files'],'path'),$m['deletes']) as $rel)if(str_starts_with($rel,'database/migrations/'))throw new PublicUpdateException('first_hop_schema_change','First-hop file activation cannot change the migration catalog.',409);
            return ($this->labDrain)($tx,function()use($reference,$baselineHtaccess,$entrySha,$trustedSha,$baseUrl,$basePath,$dir,$m,$rd,$tx):array{
                [$s,$j,$b,$rec]=$this->firstHopPreapplyEvidence($reference,$baselineHtaccess,$entrySha,$trustedSha,true);
                ($this->labVerify)($this->labBackupContext($j,$s['staged']));
                if(($this->migrationPending)()!==[])throw new PublicUpdateException('first_hop_schema_change','Existing migration state is not idle.',409);
                $final=$this->requireEnvironment('activate',(int)filesize($dir.'/package.zip'),$this->firstHopFilesWithGenesis($m['files'],$b),$m['deletes']);
                $old=$this->firstHopExactBytes($rd.'/payload/.htaccess',4096);
                if($j['phase']==='db_backup_prepare'){
                    $s['activation_journal']['first_hop_web_fence']=['token'=>bin2hex(random_bytes(24)),'base_path'=>$basePath];
                    $s['activation_journal']['phase']='first_hop_fence';$s['activation_journal']['environment_preflight']=$final;$this->firstHopSaveState($s);$j=$s['activation_journal'];
                }
                $bytes=$this->firstHopFenceBytes($old,$j);$current=$this->firstHopExactBytes($this->componentRoot.'/.htaccess',16384);
                if($current!==$bytes){
                    if($current!==$old)throw new PublicUpdateException('first_hop_fence_unqualified','Host rules changed before fencing.',409);
                    $this->firstHopWriteDurable($rd.'/first-hop-fence.htaccess',$bytes);
                    $this->replaceFileWithRetry($rd.'/first-hop-fence.htaccess',$this->componentRoot.'/.htaccess',0644,'recovery_restore','.htaccess',$tx,$this->requiredTemporaryPath($rec['temporary_paths'],'.htaccess',$tx));
                    $this->firstHopSyncDirectory($this->componentRoot);
                }
                if($this->firstHopExactBytes($this->componentRoot.'/.htaccess',16384)!==$bytes)throw new PublicUpdateException('first_hop_fence_unqualified','Web fence bytes differ.',409);
                $this->firstHopProbeFence($baseUrl,$j,$rec);
                [$s,$j,$b,$rec]=$this->firstHopPreapplyEvidence($reference,$baselineHtaccess,$entrySha,$trustedSha,true);
                $inv=$this->firstHopMixedInventory($reference,$baselineHtaccess,$j,$b,$rec,$m,$entrySha);$a=$inv['actual'];$a['.htaccess']=$inv['origin']['.htaccess'];
                if($inv['temporaries']!==[]||$inv['genesis_present']||$this->treeDigest($a)!==$b['origin']['raw_tree_sha256'])throw new PublicUpdateException('first_hop_origin_unqualified','Source changed before apply.',409);
                $s['activation_journal']['phase']='first_hop_apply';$s['activation_journal']['web_fence_verified_at']=gmdate('c');$this->firstHopSaveState($s);
                $files=array_values(array_filter($m['files'],static fn(array $e):bool=>$e['path']!=='.htaccess'));
                $this->applyDelta($dir.'/payload',$files,$m['deletes'],$tx,$rec['temporary_paths'],true);
                $genesis=$this->firstHopGenesis($b,$trustedSha);
                if($genesis!==null){$rel='resources/update-trust-v1.json';if(@lstat($this->componentRoot.'/'.$rel)!==false)throw new PublicUpdateException('first_hop_publisher_already_provisioned','Publisher trust appeared before activation.',409);$this->firstHopWriteDurable($rd.'/publisher-genesis.json',$genesis['raw']);$this->replaceFileWithRetry($rd.'/publisher-genesis.json',$this->componentRoot.'/'.$rel,0644,'first_hop_publisher_genesis',$rel,$tx,$this->requiredTemporaryPath($rec['temporary_paths'],$rel,$tx));$this->firstHopSyncDirectory($this->componentRoot.'/resources');}
                $inv=$this->firstHopMixedInventory($reference,$baselineHtaccess,$s['activation_journal'],$b,$rec,$m,$entrySha);$a=$inv['actual'];$a['.htaccess']=$inv['target']['.htaccess'];
                if($inv['temporaries']!==[]||($genesis!==null&&!$inv['genesis_present'])||$this->treeDigest($a)!==$b['target_raw_tree_sha256'])throw new PublicUpdateException('target_tree_mismatch','Fenced target files differ from their exact plan.',409);
                if($this->firstHopExactBytes($this->componentRoot.'/.htaccess',16384)!==$bytes)throw new PublicUpdateException('first_hop_fence_unqualified','Web fence changed during apply.',409);
                $this->firstHopProbeFence($baseUrl,$s['activation_journal'],$rec);$this->healthCheck();
                $s['activation_journal']['phase']='first_hop_applied';$s['activation_journal']['applied_at']=gmdate('c');$this->firstHopSaveState($s);
                return ['transaction_id'=>$tx,'files_applied'=>true,'web_fence_retained'=>true,'target_tree_without_temporary_fence'=>$b['target_raw_tree_sha256'],'commit_authorized'=>false];
            });
        });
    }

    private function firstHopPending(array $j,array $st):array
    {
        return ['transaction_id'=>$j['transaction_id'],'version'=>$j['version'],'previous_version'=>$j['previous_version'],
            'target_tree_sha256'=>$j['target_tree_sha256'],'recovery_id'=>$j['recovery_id'],
            'strict_multibaseline_v1'=>($st['strict_multibaseline_v1']??false)===true,
            'activated_at'=>$j['applied_at'],'lab_db_backup_required'=>true];
    }

    /** The fully applied target can open its ordinary maintenance routes while
     * its original writer marker remains held. The embedded entry is retained
     * until the installed authenticated owner verifies health and commits. */
    public function handoffFirstHopFiles(string $reference,string $baselineHtaccess,string $entrySha,string $trustedSha,string $baseUrl):array
    {
        return \Sokna\PublicEdge\Core\PublicLifecycleAdmission::owner($this->storageRoot,function()use($reference,$baselineHtaccess,$entrySha,$trustedSha,$baseUrl):array{
            if(!$this->firstHopFileRuntimeQualified()||$this->labDrain===null||$this->labVerify===null||$this->migrationPending===null)throw new PublicUpdateException('first_hop_runtime_unqualified','Shared runtime required.',409);
            [$s,$j]=$this->firstHopPreapplyEvidence($reference,$baselineHtaccess,$entrySha,$trustedSha,true,true);
            if(!in_array($j['phase'],['first_hop_applied','first_hop_handoff','pending_external_verification'],true)||($j['lab_db_backup_verified']??false)!==true)throw new PublicUpdateException('first_hop_handoff_unqualified','Only an exact applied transaction can be handed off.',409);
            return ($this->labDrain)($j['transaction_id'],function()use($reference,$baselineHtaccess,$entrySha,$trustedSha,$baseUrl):array{
                [$s,$j,$b,$rec]=$this->firstHopPreapplyEvidence($reference,$baselineHtaccess,$entrySha,$trustedSha,true,true);
                ($this->labVerify)($this->labBackupContext($j,$s['staged']));
                if(($this->migrationPending)()!==[])throw new PublicUpdateException('first_hop_schema_change','Existing migration state is not idle.',409);
                $tx=$j['transaction_id'];$dir=$this->stageDir($j['version'],$trustedSha);$rd=$this->root().'/recovery-points/'.$rec['id'];$m=$this->readJson($dir.'/manifest.json');
                $inv=$this->firstHopMixedInventory($reference,$baselineHtaccess,$j,$b,$rec,$m,$entrySha);$actual=$inv['actual'];$actual['.htaccess']=$inv['target']['.htaccess'];
                $reserved=$this->requiredTemporaryPath($rec['temporary_paths'],'.htaccess',$tx);
                if(array_diff($inv['temporaries'],[$reserved])!==[]||($this->firstHopGenesis($b,$trustedSha)!==null&&!$inv['genesis_present'])||$this->treeDigest($actual)!==$b['target_raw_tree_sha256'])throw new PublicUpdateException('first_hop_handoff_unqualified','Target not exact before handoff.',409);
                if($j['phase']==='first_hop_applied'){
                    if($inv['actual']['.htaccess']!==$inv['fence_sha256']||$inv['temporaries']!==[])throw new PublicUpdateException('first_hop_handoff_unqualified','Applied fence not exact.',409);
                    $this->firstHopProbeFence($baseUrl,$j,$rec);
                    // Preserve the pinned historical bytes for the installed owner;
                    // it must independently verify the complete target inventory.
                    $this->firstHopWriteDurable($rd.'/first-hop-reference.json',$reference);
                    $this->firstHopWriteDurable($rd.'/first-hop-baseline.htaccess',$baselineHtaccess);
                    $s['activation_journal']['phase']='first_hop_handoff';$this->firstHopSaveState($s);$j=$s['activation_journal'];
                }
                if($this->firstHopExactBytes($rd.'/first-hop-reference.json',4194304)!==$reference||$this->firstHopExactBytes($rd.'/first-hop-baseline.htaccess',4096)!==$baselineHtaccess)throw new PublicUpdateException('first_hop_handoff_unqualified','Handoff reference differs.',409);
                $this->firstHopProbeOrigin($baseUrl,$j['first_hop_web_fence']['base_path']);
                $targetRules=in_array('.htaccess',array_column($m['files'],'path'),true)?$dir.'/payload/.htaccess':$rd.'/payload/.htaccess';
                if(!hash_equals($inv['target']['.htaccess'],hash('sha256',$this->firstHopExactBytes($targetRules,16384))))throw new PublicUpdateException('first_hop_handoff_unqualified','Target rules differ.',409);
                if($inv['actual']['.htaccess']!==$inv['target']['.htaccess']||$inv['temporaries']!==[]){
                    if($j['phase']!=='first_hop_handoff'||$inv['actual']['.htaccess']!==$inv['fence_sha256'])throw new PublicUpdateException('first_hop_handoff_unqualified','Cannot open unqualified rules.',409);
                    $this->replaceFileWithRetry($targetRules,$this->componentRoot.'/.htaccess',0644,'recovery_restore','.htaccess',$tx,$reserved);
                    $this->firstHopSyncDirectory($this->componentRoot);
                }
                $this->firstHopMixedInventory($reference,$baselineHtaccess,$j,$b,$rec,$m,$entrySha,true);
                $this->healthCheck();
                // LiteSpeed can retain the temporary 503 rewrite after the on-disk
                // .htaccess has been restored. Do not hand off to Emergency until
                // the installed managed route is freshly observable over HTTPS.
                $this->firstHopProbeInstalledOwner($baseUrl,$j);
                if($j['phase']!=='pending_external_verification'){
                    $s['activation_journal']['phase']='pending_external_verification';
                    $s['pending_verification']=$this->firstHopPending($s['activation_journal'],$s['staged']);
                    $this->firstHopSaveState($s);
                }
                return ['transaction_id'=>$tx,'target_ready_for_installed_owner'=>true,'maintenance_locked'=>true,'launcher_retained'=>true,'commit_url'=>$j['first_hop_web_fence']['base_path'].'/emergency.php?ui=managed','release_ready'=>false];
            });
        });
    }

    /** No ordinary owner may adopt the special journal before handoff. This
     * assertion is called only by Commit, after the installed owner authenticates.
     * It never normalizes the ledger or grants mutation to a supplied hash. */
    private function firstHopCommitEvidence(array $s):string
    {
        $j=$s['activation_journal']??null;$st=$s['staged']??null;$b=$j['first_hop_v1']??null;
        $reject=static function():never{throw new PublicUpdateException('first_hop_owner_required','Exact authenticated installed-owner handoff is required.',409);};
        if(!is_array($j)||!is_array($st)||!is_array($b)||($st['first_hop_v1']??null)!==$b||!in_array($j['phase']??null,['pending_external_verification','first_hop_cleanup'],true)||($j['lab_db_backup_verified']??false)!==true||!$this->labOwnedMarker((string)($j['transaction_id']??''))||$this->labDrain===null||$this->labVerify===null||$this->migrationPending===null||$this->health===null||!$this->firstHopFileRuntimeQualified())$reject();
        if(!\Sokna\PublicEdge\Core\PublicLifecycleAdmission::isHttp()||($_SERVER['REQUEST_METHOD']??null)!=='POST'||($_GET['action']??null)!=='commit'||!in_array(realpath((string)($_SERVER['SCRIPT_FILENAME']??'')),[$this->componentRoot.'/emergency.php',$this->componentRoot.'/emergency-next.php'],true))$reject();
        $rid=$j['recovery_id']??null;if(!is_string($rid)||!preg_match('/\A[0-9]{8}-[0-9]{6}-[a-f0-9]{8}\z/D',$rid))$reject();
        $rd=$this->root().'/recovery-points/'.$rid;
        $ref=$this->firstHopExactBytes($rd.'/first-hop-reference.json',4194304);$ht=$this->firstHopExactBytes($rd.'/first-hop-baseline.htaccess',4096);
        [$actual,$journal,$binding]=$this->firstHopPreapplyEvidence($ref,$ht,$b['launcher_sha256'],$b['package_sha256'],true,true,true);
        if($actual!==$s||($this->migrationPending)()!==[]||$binding['target_version']!==$this->currentVersion())$reject();
        return $binding['target_raw_tree_sha256'];
    }

    /** Reconcile an interrupted or completed file-only apply by the existing
     * differential recovery point. Do not remove the web fence until the exact
     * source has been restored; no DB migration has been authorized. */
    public function rollbackFirstHopFiles(string $reference,string $baselineHtaccess,string $entrySha,string $trustedSha,string $baseUrl):array
    {
        return \Sokna\PublicEdge\Core\PublicLifecycleAdmission::owner($this->storageRoot,function()use($reference,$baselineHtaccess,$entrySha,$trustedSha,$baseUrl):array{
            if(!$this->firstHopFileRuntimeQualified()||$this->labDrain===null||$this->labAbortRestore===null||$this->migrationPending===null||$this->labVerify===null)throw new PublicUpdateException('first_hop_runtime_unqualified','Shared recovery and cache runtime required.',409);
            [$s,$j,$binding,$rec,$raw]=$this->firstHopPreapplyEvidence($reference,$baselineHtaccess,$entrySha,$trustedSha,true,true);
            if(!in_array($j['phase'],['first_hop_fence','first_hop_apply','first_hop_applied','first_hop_rollback','first_hop_handoff','first_hop_handoff_rollback','pending_external_verification'],true)||!$this->labOwnedMarker($j['transaction_id']))throw new PublicUpdateException('first_hop_rollback_unqualified','No exact fenced transaction to recover.',409);
            return ($this->labDrain)($j['transaction_id'],function()use($reference,$baselineHtaccess,$entrySha,$trustedSha,$baseUrl):array{
                [$s,$j,$b,$rec,$raw]=$this->firstHopPreapplyEvidence($reference,$baselineHtaccess,$entrySha,$trustedSha,true,true);
                $tx=$j['transaction_id'];$ctx=$this->labBackupContext($j,$s['staged']);($this->labVerify)($ctx);
                $dir=$this->stageDir($j['version'],$trustedSha);$m=$this->readJson($dir.'/manifest.json');$inv=$this->firstHopMixedInventory($reference,$baselineHtaccess,$j,$b,$rec,$m,$entrySha);
                if(in_array($j['phase'],['first_hop_handoff','first_hop_handoff_rollback','pending_external_verification'],true)){
                    $rd=$this->root().'/recovery-points/'.$rec['id'];$reserved=$this->requiredTemporaryPath($rec['temporary_paths'],'.htaccess',$tx);
                    $a=$inv['actual'];$a['.htaccess']=$inv['target']['.htaccess'];
                    if(array_diff($inv['temporaries'],[$reserved])!==[]||$this->treeDigest($a)!==$b['target_raw_tree_sha256'])throw new PublicUpdateException('first_hop_rollback_unqualified','Handoff target is not exact.',409);
                    $this->firstHopProbeOrigin($baseUrl,$j['first_hop_web_fence']['base_path']);
                    $s['activation_journal']['phase']='first_hop_handoff_rollback';$s['pending_verification']=null;$this->firstHopSaveState($s);$j=$s['activation_journal'];
                    $bytes=$this->firstHopFenceBytes($this->firstHopExactBytes($rd.'/payload/.htaccess',4096),$j);
                    if($inv['actual']['.htaccess']!==$inv['fence_sha256']||$inv['temporaries']!==[]){
                        $this->firstHopWriteDurable($rd.'/first-hop-fence.htaccess',$bytes);
                        $this->replaceFileWithRetry($rd.'/first-hop-fence.htaccess',$this->componentRoot.'/.htaccess',0644,'recovery_restore','.htaccess',$tx,$reserved);$this->firstHopSyncDirectory($this->componentRoot);
                    }
                    $this->firstHopProbeFence($baseUrl,$j,$rec);
                    $inv=$this->firstHopMixedInventory($reference,$baselineHtaccess,$j,$b,$rec,$m,$entrySha);
                }
                $actual=$inv['actual'];$fenced=$actual['.htaccess']===$inv['fence_sha256'];$actual['.htaccess']=$inv['origin']['.htaccess'];$alreadySource=!$inv['genesis_present']&&$this->treeDigest($actual)===$b['origin']['raw_tree_sha256'];
                // If rules were never installed (or source restoration already
                // completed), no mixed product mutation is necessary.
                if(!$alreadySource&&!$fenced)throw new PublicUpdateException('first_hop_web_fence_unverified','Cannot recover a mixed tree without its exact web fence.',409);
                if(!$alreadySource)$this->firstHopProbeFence($baseUrl,$j,$rec);
                $s['activation_journal']['phase']='first_hop_rollback';$this->firstHopSaveState($s);
                $this->restoreRecoveryPoint($rec['id'],['binding'=>$b,'already_source'=>$alreadySource,'fenced'=>$fenced]);
                if(($this->migrationPending)()!==[])throw new PublicUpdateException('first_hop_schema_change','Original migration state differs.',409);
                ($this->labAbortRestore)($ctx,true);
                // Restore original exact ledger and remove the owned marker.
                // The next authenticated abort can finish if interrupted after
                // clearing the marker; the source inventory must still match.
                $s=$this->state();$s['activation_journal']['phase']='db_backup_prepare';unset($s['activation_journal']['first_hop_web_fence']);$this->firstHopSaveState($s);
                $this->clearMaintenance();$this->firstHopSyncDirectory($this->root());$this->firstHopWriteDurable($this->root().'/state.json',$raw);
                if($this->inspectFirstHopOrigin($reference,$baselineHtaccess,$entrySha)!==$b['origin'])throw new PublicUpdateException('first_hop_abort_unproven','Recovered source does not match the exact JX installation.',409);
                return ['transaction_id'=>$tx,'rolled_back'=>true,'source_state_restored'=>true,'release_ready'=>false];
            });
        });
    }

    private function firstHopExactBytes(string $path,int $limit):string
    {return $this->firstHopReadEvidence($path,$limit,false);}
    private function firstHopExactHash(string $path,int $limit):string
    {return $this->firstHopReadEvidence($path,$limit,true);}

    /** PHP 8.2 allocates the requested read length, even for small files.
     * Read only the verified size; stream large hash-only evidence instead. */
    private function firstHopReadEvidence(string $path,int $limit,bool $hashOnly):string
    {
        $reject=static function():never{throw new PublicUpdateException('first_hop_evidence_path','First-hop evidence path or bytes are not qualified.',409);};
        clearstatcache(true,$path);$st=@lstat($path);
        if(!is_array($st)||($st['mode']&0170000)!==0100000||$st['nlink']!==1||realpath($path)!==$path||$st['size']<0||$st['size']>$limit)$reject();
        $same=static function($other)use($st):bool{
            if(!is_array($other))return false;
            foreach(['dev','ino','mode','nlink','size','mtime','ctime'] as $k)if($other[$k]!==$st[$k])return false;
            return true;
        };
        $f=@fopen($path,'rb');if(!is_resource($f))$reject();
        try{
            if(!$same(fstat($f)))$reject();
            if($hashOnly){$ctx=hash_init('sha256');$count=hash_update_stream($ctx,$f,$st['size']+1);if($count!==$st['size'])$reject();$result=hash_final($ctx);}
            else{$result=stream_get_contents($f,$st['size']+1);if(!is_string($result)||strlen($result)!==$st['size'])$reject();}
            clearstatcache(true,$path);if(!$same(fstat($f))||!$same(@lstat($path))||realpath($path)!==$path)$reject();
            return $result;
        }finally{fclose($f);}
    }
    private function firstHopSyncFile(string $path):void
    {
        $f=@fopen($path,'rb');if(!is_resource($f))throw new PublicUpdateException('first_hop_sync_failed','First-hop durable file sync failed.',500);
        try{if(!function_exists('fsync')||!@fsync($f))throw new PublicUpdateException('first_hop_sync_failed','First-hop durable file sync failed.',500);}finally{fclose($f);}
    }
    private function firstHopSyncDirectory(string $path):void{$this->firstHopSyncFile($path);}
    private function firstHopSyncRecovery(string $dir):void
    {
        $it=new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir,\FilesystemIterator::SKIP_DOTS),\RecursiveIteratorIterator::CHILD_FIRST);
        foreach($it as $e){if($e->isLink())throw new PublicUpdateException('first_hop_evidence_path','Aliased recovery evidence.',409);$this->firstHopSyncFile($e->getPathname());}
        $this->firstHopSyncDirectory($dir);$this->firstHopSyncDirectory(dirname($dir));$this->firstHopSyncDirectory($this->root());
    }
    private function firstHopWriteDurable(string $path,string $raw):void
    {
        $tmp=$path.'.tmp-'.bin2hex(random_bytes(8));$old=umask(0077);try{$f=@fopen($tmp,'xb');}finally{umask($old);}if(!is_resource($f))throw new PublicUpdateException('first_hop_sync_failed','First-hop durable write failed.',500);
        try{if(!@chmod($tmp,0600)||fwrite($f,$raw)!==strlen($raw)||!fflush($f)||!function_exists('fsync')||!fsync($f))throw new PublicUpdateException('first_hop_sync_failed','First-hop durable write failed.',500);fclose($f);$f=null;$this->renameWithRetry($tmp,$path,'first_hop_state',basename($path));$this->firstHopSyncDirectory(dirname($path));}finally{if(is_resource($f))fclose($f);if(is_file($tmp))@unlink($tmp);}
    }
    private function firstHopSaveState(array $s):void{$this->firstHopWriteDurable($this->root().'/state.json',json_encode($s,JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR)."\n");}

    public function maintenanceLockPath(): string{return $this->root().'/activation.lock';}

    private function verifyZip(string $path): array
    {
        if(!class_exists(ZipArchive::class))throw new PublicUpdateException('zip_unavailable','PHP ZipArchive is unavailable.',500);if(!is_file($path))throw new PublicUpdateException('package_missing','Routine update package is missing.',404);
        $z=new ZipArchive();if($z->open($path)!==true)throw new PublicUpdateException('invalid_zip','Invalid routine update ZIP.');
        try{
            $raw=$z->getFromName('manifest.json');if(!is_string($raw))throw new PublicUpdateException('manifest_missing','manifest.json is required.');$m=json_decode($raw,true,64,JSON_THROW_ON_ERROR);
            // Unified Public package: one FULL ZIP is consumed both by the
            // unchanged standalone Emergency owner and by Routine/Local.
            // Routine converts the authenticated full snapshot to a minimal
            // in-memory delta, then uses its existing journal, differential
            // recovery, readback and external commit. Never deploy the full
            // snapshot directly from Routine.
            if(is_array($m)&&($m['format']??'')==='sokna-component-package-v1'){
                return $this->verifyUnifiedFullZip($z,$m,$raw);
            }
            if(!is_array($m)||($m['format']??'')!==self::FORMAT||(int)($m['schema_version']??0)!==2||(string)($m['component']??'')!=='public-edge')throw new PublicUpdateException('manifest_contract','Routine Public delta manifest is invalid.');
            $version=trim((string)($m['version']??''));if(!preg_match('/^[0-9A-Za-z][0-9A-Za-z._+-]{0,95}$/D',$version))throw new PublicUpdateException('invalid_version','Routine target version is invalid.');
            $base=(array)($m['base']??[]);$target=(array)($m['target']??[]);foreach([['base',$base],['target',$target]] as [$label,$node]){if(!preg_match('/^[a-f0-9]{64}$/D',(string)($node['managed_tree_sha256']??'')))throw new PublicUpdateException('manifest_contract',ucfirst($label).' managed tree digest is invalid.');}
            if(!preg_match('/^[0-9A-Za-z][0-9A-Za-z._+-]{0,95}$/D',(string)($base['version']??'')))throw new PublicUpdateException('manifest_contract','Base version is invalid.');
            $contracts=(array)($m['contracts']??[]);if(($contracts['public_managed_tree_policy']??null)!==self::MANAGED_TREE_POLICY)throw new PublicUpdateException('managed_tree_policy_mismatch','Public package ownership contract is not supported.',409);if((int)($contracts['local_public_contract']??0)!==1||(int)($contracts['routine_update_protocol']??0)!==2)throw new PublicUpdateException('incompatible_contract','Routine Local/Public update contract is incompatible.',409);
            $files=(array)($m['files']??[]);$deletes=(array)($m['deletes']??[]);if(count($files)>self::MAX_FILES||count($deletes)>self::MAX_FILES)throw new PublicUpdateException('invalid_file_count','Routine delta file count is invalid.');
            $expected=[];$expanded=0;foreach($files as $e){if(!is_array($e))throw new PublicUpdateException('manifest_contract','Routine file record is invalid.');$rel=$this->safeRelative((string)($e['path']??''));$this->assertMutable($rel);$size=(int)($e['size']??-1);$hash=strtolower((string)($e['sha256']??''));if($size<0||!preg_match('/^[a-f0-9]{64}$/D',$hash)||isset($expected[$rel]))throw new PublicUpdateException('manifest_contract','Routine file record is invalid.');$mode=(int)($e['mode']??420);if(!in_array($mode,[420,493],true))throw new PublicUpdateException('manifest_contract','Routine file mode is invalid.');$expected[$rel]=[$size,$hash,$mode];$expanded+=$size;if($expanded>self::MAX_EXPANDED)throw new PublicUpdateException('package_too_large','Expanded routine delta exceeds limit.',413);}
            $seenDelete=[];foreach($deletes as $rel){$r=$this->safeRelative((string)$rel);$this->assertMutable($r);if(isset($expected[$r])||isset($seenDelete[$r]))throw new PublicUpdateException('manifest_contract','Delete path conflicts with delta payload.');$seenDelete[$r]=true;}
            $actual=[];for($i=0;$i<$z->numFiles;$i++){$name=(string)$z->getNameIndex($i);if($name==='manifest.json'||$name==='signature.json'||str_ends_with($name,'/'))continue;if(!str_starts_with($name,'payload/'))throw new PublicUpdateException('unexpected_entry','Unexpected routine ZIP entry.');$rel=$this->safeRelative(substr($name,8));if(isset($actual[$rel])||!isset($expected[$rel]))throw new PublicUpdateException('unexpected_entry','Routine ZIP entry is undeclared or duplicated.');$actual[$rel]=true;[$size,$hash]=$expected[$rel];$stream=$z->getStream($name);if(!is_resource($stream))throw new PublicUpdateException('read_failed','Routine ZIP entry cannot be read.',500);$ctx=hash_init('sha256');$read=0;while(!feof($stream)){$buf=fread($stream,1048576);if($buf===false)break;$read+=strlen($buf);hash_update($ctx,$buf);}fclose($stream);if($read!==$size||!hash_equals($hash,hash_final($ctx)))throw new PublicUpdateException('hash_mismatch','Routine delta file hash mismatch.');}
            if(count($actual)!==count($expected))throw new PublicUpdateException('payload_set_mismatch','Routine delta payload set is incomplete.');
            return ['manifest'=>$m,'signature_status'=>$this->verifySignature($z,$raw)];
        }catch(PublicUpdateException $e){throw $e;}catch(Throwable){throw new PublicUpdateException('package_invalid','Routine Public delta package is invalid.');}finally{$z->close();}
    }

    /**
     * Full Public v1 is the common wire format for Emergency and Local.
     * Keep Emergency's v1 schema/verification intact. The Routine owner
     * computes the changed/add/delete set only after verifying EVERY full
     * snapshot member and the target identity, including unchanged files.
     */
    private function verifyUnifiedFullZip(ZipArchive $z,array $full,string $raw,?array $firstHopInspection=null): array
    {
        if((int)($full['schema_version']??0)!==1||($full['component']??'')!=='public-edge')
            throw new PublicUpdateException('manifest_contract','Unified Public snapshot manifest is invalid.',422);
        $version=trim((string)($full['version']??''));
        if(!preg_match('/^[0-9A-Za-z][0-9A-Za-z._+-]{0,63}$/D',$version))
            throw new PublicUpdateException('invalid_version','Unified Public version is invalid.',422);
        if((int)(($full['contracts']??[])['local_public_contract']??0)!==1)
            throw new PublicUpdateException('incompatible_contract','Local/Public snapshot contract is incompatible.',409);
        if(($full['contracts']['public_managed_tree_policy']??null)!==self::MANAGED_TREE_POLICY)throw new PublicUpdateException('managed_tree_policy_mismatch','Public package ownership contract is not supported.',409);
        $rows=(array)($full['files']??[]);
        if($firstHopInspection!==null&&(!is_array($full['files']??null)||!array_is_list($rows)))throw new PublicUpdateException('manifest_contract','First-hop snapshot must enumerate files.',422);
        if($rows===[]||count($rows)>self::MAX_FILES)
            throw new PublicUpdateException('invalid_file_count','Unified Public file count is invalid.',422);
        $expected=[];$expanded=0;
        foreach($rows as $entry){
            if(!is_array($entry))throw new PublicUpdateException('manifest_contract','Invalid full snapshot member.',422);
            $rel=$this->safeRelative((string)($entry['path']??''));
            if($firstHopInspection!==null&&(!is_string($entry['path']??null)||$entry['path']!==$rel||preg_match('/[\x00-\x1f\x7f:]/',$rel)||!is_int($entry['size']??null)||!is_string($entry['sha256']??null)||!preg_match('/\A[a-f0-9]{64}\z/D',$entry['sha256'])))throw new PublicUpdateException('manifest_contract','Non-canonical first-hop file record.',422);
            // Emergency v1 rejects these paths too; never allow a package
            // through Local that Emergency would treat differently.
            if($this->stable($rel)||$this->runtimeExcluded($rel)||$this->sourceExcluded($rel))
                throw new PublicUpdateException('stable_path_forbidden','Unified ZIP contains a protected/runtime/source path.',422,['path'=>$rel]);
            $size=(int)($entry['size']??-1);$sha=strtolower((string)($entry['sha256']??''));
            if($size<0||!preg_match('/^[a-f0-9]{64}$/D',$sha)||isset($expected[$rel]))
                throw new PublicUpdateException('manifest_contract','Unified snapshot file record is invalid.',422);
            $expanded+=$size;if($expanded>self::MAX_EXPANDED)
                throw new PublicUpdateException('package_too_large','Unified snapshot exceeds expanded size limit.',413);
            $expected[$rel]=['path'=>$rel,'size'=>$size,'sha256'=>$sha,'mode'=>420];
        }
        // Stream and hash the entire package, not only paths that differ.
        $seen=[];
        if($firstHopInspection!==null){
            // Do not admit aliases, duplicate metadata, symlinks or special
            // entries at the new File Manager boundary. No extraction occurs.
            $all=[];
            for($i=0;$i<$z->numFiles;$i++){
                $name=$z->getNameIndex($i);$opsys=0;$attr=0;
                if(!is_string($name)||isset($all[$name])||str_ends_with($name,'/')||str_contains($name,'\\')||!$z->getExternalAttributesIndex($i,$opsys,$attr))throw new PublicUpdateException('first_hop_archive_layout','Unsafe or duplicate first-hop ZIP entry.',422);
                $all[$name]=true;$mode=($attr>>16)&0170000;
                if($opsys===ZipArchive::OPSYS_UNIX&&$mode!==0&&$mode!==0100000)throw new PublicUpdateException('first_hop_archive_layout','Special first-hop ZIP entry.',422);
                if($name!=='manifest.json'){
                    if(!str_starts_with($name,'payload/')||$this->safeRelative(substr($name,8))!==substr($name,8))throw new PublicUpdateException('first_hop_archive_layout','Unqualified first-hop ZIP path.',422);
                    $stat=$z->statIndex($i);$row=$expected[substr($name,8)]??null;
                    if(!is_array($stat)||!is_array($row)||$stat['size']!==$row['size'])throw new PublicUpdateException('first_hop_archive_layout','First-hop member size differs from its manifest.',422);
                }
            }
            if(!isset($all['manifest.json'])||count($all)!==count($expected)+1)throw new PublicUpdateException('first_hop_archive_layout','First-hop ZIP entry count differs.',422);
            if(isset($expected['sokna-first-hop.php']))throw new PublicUpdateException('first_hop_archive_layout','Temporary entry cannot be part of the target product.',422);
        }
        for($i=0;$i<$z->numFiles;$i++){
            $name=(string)$z->getNameIndex($i);
            if($name==='manifest.json'||$name==='signature.json'||str_ends_with($name,'/'))continue;
            if(!str_starts_with($name,'payload/'))throw new PublicUpdateException('unexpected_entry','Unexpected unified ZIP entry.',422);
            $rel=$this->safeRelative(substr($name,8));
            if(!isset($expected[$rel])||isset($seen[$rel]))throw new PublicUpdateException('unexpected_entry','Undeclared or duplicate unified ZIP member.',422);
            $seen[$rel]=true;$e=$expected[$rel];$stream=$z->getStream($name);
            if(!is_resource($stream))throw new PublicUpdateException('read_failed','Unified ZIP member cannot be read.',500);
            $h=hash_init('sha256');$read=0;
            while(!feof($stream)){$buf=fread($stream,1048576);if($buf===false)break;$read+=strlen($buf);hash_update($h,$buf);}
            fclose($stream);
            if($read!==$e['size']||!hash_equals($e['sha256'],hash_final($h)))
                throw new PublicUpdateException('hash_mismatch','Unified Public file hash mismatch.',422,['path'=>$rel]);
        }
        if(count($seen)!==count($expected))throw new PublicUpdateException('payload_set_mismatch','Unified snapshot is incomplete.',422);
        $sig=$this->verifySignature($z,$raw);
        $present=$this->managedFileMap($this->componentRoot);
        if($firstHopInspection!==null){
            // No persistent exclusions. In the read-only plan alone, omit the
            // authenticated temporary entry whose bytes the origin probe checked.
            if(($present['sokna-first-hop.php']??null)!==$firstHopInspection['entry_sha256'])
                throw new PublicUpdateException('first_hop_entry_changed','Temporary first-hop entry changed.',409);
            unset($present['sokna-first-hop.php']);
        }
        $baseVersion=$this->currentVersion();$baseTree=$this->treeDigest($present);
        if($firstHopInspection!==null&&($baseVersion!==$firstHopInspection['origin']['version']||!hash_equals($firstHopInspection['origin']['raw_tree_sha256'],$baseTree)))
            throw new PublicUpdateException('first_hop_source_changed','Source changed after first-hop inspection.',409);
        // The full payload can target many hosts, but never an unknown or newer host.
        // A qualified publisher enumerates exact baselines; legacy one-baseline
        // manifests remain supported. Missing fields are NOT wildcard matches.
        $compat=(array)($full['compatibility']??[]);
        $overrides=[];$hostProof=null;
        if($firstHopInspection!==null&&!array_key_exists('host_handler_policy',$compat))
            throw new PublicUpdateException('first_hop_host_contract_required','First-hop package requires explicit host handler contract.',409);
        if(array_key_exists('host_handler_policy',$compat)){
            [$canonicalSourceTree,$composed,$hostProof]=$this->qualifiedHostHandler($z,$full,$compat,$present,$expected,$baseVersion,$version,$firstHopInspection);
            $this->assertUnifiedFullSourceCompatibility($compat,$baseVersion,$canonicalSourceTree,$version);
            $expected['.htaccess']['sha256']=hash('sha256',$composed);$expected['.htaccess']['size']=strlen($composed);
            $overrides['.htaccess']=$composed;
        }else $this->assertUnifiedFullSourceCompatibility($compat,$baseVersion,$baseTree,$version);
        $this->assertOrdinaryFoundationPreserved($this->state(),array_values($expected),array_keys(array_diff_key($present,$expected)));
        $delta=[];$target=[];
        foreach($expected as $rel=>$e){
            $target[$rel]=$e['sha256'];
            if(($present[$rel]??'')===$e['sha256'])continue;
            // A complete, exact newer snapshot may replace the recovery implementation
            // (never the independent entrypoint or trust root). Its previous bytes
            // are retained in the ordinary transaction's pre-image.
            if($rel===self::RECOVERY_SERVICE){
                if(!isset($present[$rel])||!is_array($compat['supported_baselines']??null)||!preg_match('/^[a-f0-9]{64}$/D',(string)($full['target_managed_tree_sha256']??'')))throw new PublicUpdateException('recovery_owner_upgrade_contract','Recovery implementation requires an exact complete successor.',409);
                $bytes=$z->getFromName('payload/'.$rel);
                if(!is_string($bytes)||strlen($bytes)>1048576)throw new PublicUpdateException('recovery_owner_upgrade_contract','Recovery implementation is unreadable.',422);
                try{token_get_all($bytes,TOKEN_PARSE);}catch(\ParseError){throw new PublicUpdateException('recovery_owner_syntax','Recovery implementation has invalid PHP syntax.',422);}
            }elseif($firstHopInspection!==null&&$rel==='recovery.php'){
                // Planning a change to the entry is NOT permission to stage,
                // apply, or recover it. The ordinary mutation guard remains.
                if(!isset($present[$rel]))throw new PublicUpdateException('first_hop_recovery_entry_missing','Recovery entry must exist in JX.',409);
                $bytes=$z->getFromName('payload/'.$rel);
                if(!is_string($bytes)||strlen($bytes)>1048576)throw new PublicUpdateException('first_hop_recovery_entry_invalid','Target Recovery entry is unreadable.',422);
                try{token_get_all($bytes,TOKEN_PARSE);}catch(\ParseError){throw new PublicUpdateException('first_hop_recovery_entry_invalid','Target Recovery entry has invalid PHP syntax.',422);}
            }else $this->assertMutable($rel);
            $delta[]=$e;
        }
        $deletes=[];
        foreach($present as $rel=>$sha)if(!isset($expected[$rel])){
            $this->assertMutable($rel);
            $deletes[]=$rel;
        }
        $tree=$this->treeDigest($target);
        if($hostProof===null&&isset($full['target_managed_tree_sha256'])&&!hash_equals((string)$full['target_managed_tree_sha256'],$tree))
            throw new PublicUpdateException('target_tree_contract_mismatch','Unified target managed tree does not match its manifest.',422);
        // The normalized representation is stored only in Routine's private
        // staging area. The upload/package SHA remains that of the ORIGINAL
        // unified ZIP; the Emergency path receives those identical bytes.
        $normalized=[
            'format'=>self::FORMAT,'schema_version'=>2,'mode'=>'unified-full-v1',
            'component'=>'public-edge','version'=>$version,
            'base'=>['version'=>$baseVersion,'managed_tree_sha256'=>$baseTree],
            'target'=>['managed_tree_sha256'=>$tree],
            'contracts'=>['local_public_contract'=>1,'routine_update_protocol'=>2,'public_managed_tree_policy'=>self::MANAGED_TREE_POLICY],
            'files'=>$delta,'deletes'=>$deletes,
            'provenance'=>['input_format'=>'sokna-component-package-v1','file_count'=>count($expected),
                'strict_multibaseline_v1'=>array_key_exists('supported_baselines',$compat)],
        ];
        if($hostProof!==null){$normalized['provenance']['host_handler_v1']=$hostProof;}
        if($firstHopInspection===null){
            $this->assertBaseline($normalized); // unchanged exact raw committed Ledger requirement
        }else{
            // Prove the result of the delta in memory only. Do not reconcile or
            // rewrite either ledger, or return an admissible stage manifest.
            $sim=$present;
            foreach($deletes as $rel)unset($sim[$rel]);
            foreach($delta as $e)$sim[$e['path']]=$e['sha256'];
            if(!hash_equals($tree,$this->treeDigest($sim)))throw new PublicUpdateException('target_tree_contract_mismatch','First-hop plan cannot produce its target tree.',422);
        }
        return ['manifest'=>$normalized,'signature_status'=>$sig,'payload_overrides'=>$overrides];
    }

    /** Versioned full-package contract. Only a strictly recognized suffix on
     * the exact committed raw tree may be retained. No hash exclusions or
     * source adoption; canonical and raw identities are separately proved. */
    private function qualifiedHostHandler(ZipArchive $z,array $full,array $compat,array $present,array $expected,string $baseVersion,string $version,?array $firstHopInspection=null):array
    {
        if(!class_exists(PublicHostHandler::class,false))require_once __DIR__.'/PublicHostHandler.php';
        $reject=static function(string $code):never{throw new PublicUpdateException($code,'Host handler contract or committed source is not qualified.',409);};
        if(($compat['host_handler_policy']??null)!=='sokna-public-host-handler-v1'||!is_array($compat['supported_baselines']??null)||!array_is_list($compat['supported_baselines'])||count($compat['supported_baselines'])<1||count($compat['supported_baselines'])>64||!isset($present['.htaccess'],$expected['.htaccess']))$reject('host_handler_contract_invalid');
        // The raw tree must already be committed. A host edit, even a recognized
        // handler, cannot be used to manufacture a new source authorization.
        $state=$this->state();$rawTree=$this->treeDigest($present);
        if(($state['active_version']??null)!==$baseVersion)$reject('managed_baseline_unverified');
        if($firstHopInspection===null){
            if(!hash_equals((string)($state['active_product_tree_sha256']??''),$rawTree))$reject('managed_baseline_unverified');
        }else{
            // A fresh exact JX proof admits ONLY a read-only target plan. The
            // on-disk ledger is never adopted or edited by this branch.
            $origin=$firstHopInspection['origin'];$pin=$state['active_product_tree_sha256']??null;
            $acceptedPins=[$rawTree,$origin['canonical_tree_sha256'],$origin['legacy_raw_tree_sha256']??null,$origin['legacy_canonical_tree_sha256']??null];
            if(($origin['origin_qualified']??false)!==true||($origin['mutation_authorized']??null)!==false||$origin['raw_tree_sha256']!==$rawTree||!in_array($pin,$acceptedPins,true))$reject('managed_baseline_unverified');
        }
        $path=$this->componentRoot.'/.htaccess';$st=@lstat($path);
        if(!is_array($st)||($st['mode']&0170000)!==0100000||$st['nlink']!==1||$st['size']>16896)$reject('host_handler_source_invalid');
        $actual=@file_get_contents($path,false,null,0,16897);
        if(!is_string($actual)||!hash_equals($present['.htaccess'],hash('sha256',$actual)))$reject('host_handler_source_invalid');
        $targetBytes=$z->getFromName('payload/.htaccess',16385);
        if(!is_string($targetBytes)||strlen($targetBytes)>16384||!hash_equals($expected['.htaccess']['sha256'],hash('sha256',$targetBytes)))$reject('host_handler_target_invalid');
        $canonicalTarget=[];foreach($expected as $rel=>$e)$canonicalTarget[$rel]=$e['sha256'];
        $canonicalTargetTree=$this->treeDigest($canonicalTarget);
        if(!is_string($full['target_managed_tree_sha256']??null)||!hash_equals($full['target_managed_tree_sha256'],$canonicalTargetTree))$reject('target_tree_contract_mismatch');
        $matches=[];
        foreach($compat['supported_baselines'] as $row){
            if(!is_array($row)||!is_string($row['product_htaccess_base64']??null)||strlen($row['product_htaccess_base64'])>21848)$reject('host_handler_contract_invalid');
            $base=base64_decode($row['product_htaccess_base64'],true);
            if(!is_string($base)||$base===''||strlen($base)>16384||base64_encode($base)!==$row['product_htaccess_base64']||!str_ends_with($base,"\n"))$reject('host_handler_contract_invalid');
            if(($row['version']??null)!==$baseVersion)continue;
            $baseSha=hash('sha256',$base);$map=$present;$map['.htaccess']=$baseSha;$canon=$this->treeDigest($map);
            if(!hash_equals((string)($row['managed_tree_sha256']??''),$canon))continue;
            try{$proof=PublicHostHandler::compose($base,$baseSha,$actual,$targetBytes,$expected['.htaccess']['sha256']);}catch(Throwable){continue;}
            $matches[]=[$canon,$proof['bytes'],['policy'=>'sokna-public-host-handler-v1','source_canonical_tree_sha256'=>$canon,'source_raw_tree_sha256'=>$rawTree,'source_product_htaccess_sha256'=>$baseSha,'source_raw_htaccess_sha256'=>$present['.htaccess'],'target_canonical_tree_sha256'=>$canonicalTargetTree,'target_product_htaccess_sha256'=>$expected['.htaccess']['sha256'],'target_raw_htaccess_sha256'=>$proof['raw_sha256'],'classification'=>$proof['classification']]];
        }
        if(count($matches)!==1)$reject('host_handler_source_not_qualified');
        if($firstHopInspection!==null&&$matches[0][0]!==$firstHopInspection['origin']['canonical_tree_sha256'])$reject('host_handler_source_not_qualified');
        return $matches[0];
    }

    /** Exact ownership inventory shared by publisher admission and ordinary
     * transitions after a publisher identity has actually been committed. */
    private function foundationInventory():array
    {
        $reject=static function(string $code):never{throw new PublicUpdateException($code,'Protected Public inventory is not qualified.',409);};
        $root=$this->componentRoot;
        if(realpath($root)!==$root)$reject('foundation_inventory_invalid');
        $managed=[];$protected=[];
        $walk=function(string $dir,string $prefix='')use(&$walk,&$managed,&$protected,$reject):void{
            $entries=scandir($dir);if(!is_array($entries))$reject('foundation_inventory_invalid');
            foreach($entries as $name){if($name==='.'||$name==='..')continue;$rel=$prefix.$name;$p=$dir.'/'.$name;
                if($rel==='storage'||$rel==='tools'||$this->runtimeExcluded($rel)||$this->sourceExcluded($rel))continue;
                if($this->safeRelative($rel)!==$rel||preg_match('/[\x00-\x1f\x7f:]/',$rel))$reject('foundation_inventory_invalid');
                clearstatcache(true,$p);$st=@lstat($p);if(!is_array($st)||realpath($p)!==$p)$reject('foundation_inventory_invalid');
                if(($st['mode']&0170000)===0040000){$walk($p,$rel.'/');continue;}
                if(($st['mode']&0170000)!==0100000||$st['nlink']!==1)$reject('foundation_inventory_invalid');
                $h=hash_file('sha256',$p);if(!is_string($h))$reject('foundation_inventory_invalid');
                if(!$this->stable($rel))$managed[$rel]=$h;if($this->stable($rel)||$this->recoveryOwner($rel))$protected[$rel]=$h;
                if(count($managed+$protected)>self::MAX_FILES)$reject('foundation_inventory_invalid');
            }
        };$walk($root);
        ksort($managed,SORT_STRING);ksort($protected,SORT_STRING);
        return [$managed,$protected];
    }

    private function assertNoFoundationFileTransaction(array $s):void
    {
        if(isset($s['activation_journal']['foundation_v1'])||isset($s['staged']['foundation_v1']))throw new PublicUpdateException('foundation_owner_required','Ordinary lifecycle cannot operate a signed protected transaction.',409);
    }

    /** The historical keyless Recovery implementation exception is retained
     * for installations without a committed foundation identity. Once a key
     * is provisioned, ordinary packages must preserve every protected byte. */
    private function assertOrdinaryFoundationPreserved(array $state,array $files=[],array $deletes=[]):void
    {
        if(!array_key_exists('active_foundation_v1',$state))return;
        $pin=$state['active_foundation_v1'];
        if(!is_array($pin)||!is_string($pin['trust_sha256']??null)||!is_string($pin['protected_tree_sha256']??null)||!preg_match('/\A[a-f0-9]{64}\z/D',$pin['trust_sha256'])||!preg_match('/\A[a-f0-9]{64}\z/D',$pin['protected_tree_sha256']))throw new PublicUpdateException('foundation_genesis_missing','Committed publisher identity is invalid.',409);
        [, $protected]=$this->foundationInventory();
        if(($protected['resources/update-trust-v1.json']??null)!==$pin['trust_sha256']||!hash_equals($pin['protected_tree_sha256'],$this->treeDigest($protected)))throw new PublicUpdateException('foundation_source_drift','Committed protected code or trust differs.',409);
        foreach($files as $row){$rel=$this->safeRelative((string)($row['path']??''));if(($this->stable($rel)||$this->recoveryOwner($rel))&&($protected[$rel]??null)!==($row['sha256']??null))throw new PublicUpdateException('foundation_signed_transition_required','Changing a committed protected component requires its publisher-signed transition.',409,['path'=>$rel]);}
        foreach($deletes as $rel){$rel=$this->safeRelative((string)$rel);if($this->stable($rel)||$this->recoveryOwner($rel))throw new PublicUpdateException('foundation_signed_transition_required','Protected deletion is not an ordinary update.',409,['path'=>$rel]);}
    }

    /** Read-only publisher authorization for a future protected-owner handoff.
     * Uses the existing Ed25519 manifest signature and trust-file vocabulary.
     * Genesis must be installed by an independently authorized release and
     * pinned in the SAME committed lifecycle ledger; never adopt trust on read.
     * This method neither prepares a stage nor permits protected path writes.
     * The ordinary operator-upload path remains unchanged and rejects signed ZIPs.
     */
    public function inspectFoundationTransitionAuthority(string $manifestRaw,string $signatureRaw,string $targetTrustRaw):array
    {
        return \Sokna\PublicEdge\Core\PublicLifecycleAdmission::owner($this->storageRoot,function()use($manifestRaw,$signatureRaw,$targetTrustRaw):array{
            $reject=static function(string $code):never{throw new PublicUpdateException($code,'Protected Public transition authority is not qualified.',409);};
            $root=$this->componentRoot;$statePath=rtrim($this->storageRoot,'/\\').'/routine-update-v2/state.json';$trustPath=$root.'/resources/update-trust-v1.json';
            if(realpath($root)!==$root||$this->trustFile!==$trustPath||!is_file($statePath)||!is_file($trustPath))$reject('foundation_genesis_missing');
            if(@lstat(dirname($statePath).'/activation.lock')!==false)$reject('foundation_lifecycle_busy');
            $stateRaw=$this->firstHopExactBytes($statePath,8388608);$trustRaw=$this->firstHopExactBytes($trustPath,65536);
            [$managed,$protected]=$this->foundationInventory();
            $proof=$this->verifyFoundationAuthorityEvidence($manifestRaw,$signatureRaw,$targetTrustRaw,$stateRaw,$trustRaw,$managed,$protected,$this->currentVersion(),time());
            if($this->firstHopExactBytes($statePath,8388608)!==$stateRaw||$this->firstHopExactBytes($trustPath,65536)!==$trustRaw||@lstat(dirname($statePath).'/activation.lock')!==false)$reject('foundation_evidence_changed');
            return $proof;
        });
    }

    /** Cryptographic check over a complete committed source identity, not live
     * files. Callers must separately authenticate their source evidence. The
     * historical time argument is PRIVATE; fresh public admission always uses
     * the present time. A successful result grants no lifecycle authority. */
    private function verifyFoundationAuthorityEvidence(string $manifestRaw,string $signatureRaw,string $targetTrustRaw,string $stateRaw,string $trustRaw,array $managed,array $protected,string $sourceVersion,int $admittedAt):array
    {
        $reject=static function(string $code):never{throw new PublicUpdateException($code,'Protected Public transition authority is not qualified.',409);};
        $digest=static fn(mixed $v):bool=>is_string($v)&&preg_match('/\A[a-f0-9]{64}\z/D',$v)===1;
        $json=static function(string $raw,int $limit)use($reject):array{
            if(strlen($raw)<2||strlen($raw)>$limit)$reject('foundation_contract_invalid');
            try{$a=json_decode($raw,true,32,JSON_THROW_ON_ERROR);}catch(\Throwable){$reject('foundation_contract_invalid');}
            if(!is_array($a)||array_is_list($a))$reject('foundation_contract_invalid');return $a;
        };
        $key=static function(array $trust)use($reject):array{
            $id=$trust['active_key_id']??null;$epoch=$trust['foundation_epoch']??null;$keys=$trust['ed25519_public_keys']??null;
            if(($trust['signature_policy']??null)!=='required'||!is_string($id)||!preg_match('/\A[A-Za-z0-9][A-Za-z0-9._-]{0,63}\z/D',$id)||!is_int($epoch)||$epoch<1||$epoch>=PHP_INT_MAX||!is_array($keys)||array_keys($keys)!==[$id]||!is_string($keys[$id]))$reject('foundation_trust_invalid');
            $pub=base64_decode($keys[$id],true);if(!is_string($pub)||strlen($pub)!==SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES||base64_encode($pub)!==$keys[$id])$reject('foundation_trust_invalid');
            return [$id,$epoch,$pub];
        };
        if(!extension_loaded('sodium'))$reject('foundation_signature_unavailable');
        $s=$json($stateRaw,8388608);$pin=$s['active_foundation_v1']??null;
        if(($s['format']??null)!==self::STATE_FORMAT||($s['managed_tree_policy']??null)!==self::MANAGED_TREE_POLICY||!is_array($pin)||!$digest($pin['trust_sha256']??null)||!$digest($pin['protected_tree_sha256']??null)||!is_int($pin['epoch']??null)||!is_string($pin['key_id']??null))$reject('foundation_genesis_missing');
        foreach(['staged','activation_journal','pending_verification','db_forward_fence'] as $name)if(!array_key_exists($name,$s)||$s[$name]!==null)$reject('foundation_lifecycle_busy');
        if(!hash_equals($pin['trust_sha256'],hash('sha256',$trustRaw)))$reject('foundation_trust_drift');
        [$currentKey,$epoch,$pub]=$key($json($trustRaw,65536));
        if($pin['epoch']!==$epoch||$pin['key_id']!==$currentKey)$reject('foundation_trust_drift');
        $m=$json($manifestRaw,4194304);$sig=$json($signatureRaw,65536);$f=$m['foundation_transition_v1']??null;
        if(($m['format']??null)!=='sokna-component-package-v1'||($m['schema_version']??null)!==1||($m['component']??null)!=='public-edge'||($m['contracts']['public_managed_tree_policy']??null)!==self::MANAGED_TREE_POLICY||($m['contracts']['local_public_contract']??null)!==1||!is_array($f)||($sig['algorithm']??null)!=='ed25519'||($sig['key_id']??null)!==$currentKey)$reject('foundation_contract_invalid');
        $verify=static function(mixed $encoded,string $pub)use($manifestRaw,$reject):void{
            if(!is_string($encoded))$reject('foundation_signature_invalid');$raw=base64_decode($encoded,true);
            if(!is_string($raw)||strlen($raw)!==SODIUM_CRYPTO_SIGN_BYTES||base64_encode($raw)!==$encoded||!sodium_crypto_sign_verify_detached($raw,$manifestRaw,$pub))$reject('foundation_signature_invalid');
        };
        $verify($sig['signature_base64']??null,$pub);
        $source=$f['source_version']??null;$target=$m['version']??null;
        if(!is_string($source)||!is_string($target)||!preg_match('/\A[0-9A-Za-z][0-9A-Za-z._+-]{0,63}\z/D',$target)||$source!==($s['active_version']??null)||$source!==$sourceVersion||self::compareWorkspaceBuilds($target,$source)<=0)$reject('foundation_source_or_order_invalid');
        $issued=$f['issued_at']??null;$expires=$f['expires_at']??null;$now=$admittedAt;
        if(!is_int($issued)||!is_int($expires)||$issued<1||$issued>$now||$expires<=$now||$expires-$issued>604800||!is_string($f['source_commit']??null)||!preg_match('/\A[a-f0-9]{40}\z/D',$f['source_commit']))$reject('foundation_authority_expired_or_invalid');
        if(($f['source_epoch']??null)!==$epoch||($f['source_trust_sha256']??null)!==$pin['trust_sha256']||($f['source_protected_tree_sha256']??null)!==$pin['protected_tree_sha256']||!$digest($s['active_product_tree_sha256']??null)||($f['source_product_tree_sha256']??null)!==$s['active_product_tree_sha256'])$reject('foundation_source_or_order_invalid');
        // Verify both ownership sets against the committed origin.
        if($this->treeDigest($managed)!==$s['active_product_tree_sha256']||$this->treeDigest($protected)!==$pin['protected_tree_sha256'])$reject('foundation_source_drift');
        $targetTrustSha=hash('sha256',$targetTrustRaw);if(($f['target_trust_sha256']??null)!==$targetTrustSha)$reject('foundation_target_trust_invalid');
        [$nextKey,$nextEpoch,$nextPub]=$key($json($targetTrustRaw,65536));
        $rotates=$targetTrustSha!==$pin['trust_sha256'];
        if(($f['target_epoch']??null)!==$nextEpoch)$reject('foundation_target_trust_invalid');
        if($rotates){
            if($nextEpoch!==$epoch+1||$nextKey===$currentKey||hash_equals($pub,$nextPub)||($sig['next_key_id']??null)!==$nextKey)$reject('foundation_rotation_invalid');
            $verify($sig['next_signature_base64']??null,$nextPub);
        }elseif($nextEpoch!==$epoch||$nextKey!==$currentKey||isset($sig['next_key_id'])||isset($sig['next_signature_base64']))$reject('foundation_rotation_invalid');
        $this->validateFoundationTarget($m,$f,$protected,$pin['protected_tree_sha256'],$targetTrustRaw,$targetTrustSha,$reject,$digest);
        return ['publisher_signature_verified'=>true,'manifest_sha256'=>hash('sha256',$manifestRaw),'source_version'=>$source,'target_version'=>$target,'source_epoch'=>$epoch,'target_epoch'=>$nextEpoch,'rotation_verified'=>$rotates,'target_protected_tree_sha256'=>$f['target_protected_tree_sha256'],'scope'=>'publisher_manifest_authority_only','payload_verified'=>false,'mutation_authorized'=>false];
    }

    /** Shared exact snapshot rules; null trust means no trust file may enter the package. */
    private function validateFoundationTarget(array $m,array $f,array $protected,string $sourceProtectedSha,?string $targetTrustRaw,?string $targetTrustSha,callable $reject,callable $digest):void
    {
        $files=$m['files']??null;if(!is_array($files)||!array_is_list($files)||$files===[]||count($files)>self::MAX_FILES)$reject('foundation_target_manifest_invalid');
        $targetManaged=[];$targetProtected=[];$seen=[];$expanded=0;
        foreach($files as $row){if(!is_array($row))$reject('foundation_target_manifest_invalid');$rel=$row['path']??null;$h=$row['sha256']??null;$size=$row['size']??null;
            if(!is_string($rel)||$this->safeRelative($rel)!==$rel||preg_match('/[\x00-\x1f\x7f:]/',$rel)||$this->runtimeExcluded($rel)||$this->sourceExcluded($rel)||in_array($rel,['storage','tools','sokna-first-hop.php'],true)||!in_array($row['mode']??420,[420,493],true)||isset($seen[$rel])||!$digest($h)||!is_int($size)||$size<0||$size>self::MAX_EXPANDED)$reject('foundation_target_manifest_invalid');
            $expanded+=$size;if($expanded>self::MAX_EXPANDED)$reject('foundation_target_manifest_invalid');$seen[$rel]=true;
            if(!$this->stable($rel))$targetManaged[$rel]=$h;if($this->stable($rel)||$this->recoveryOwner($rel))$targetProtected[$rel]=$h;
            if($rel==='resources/update-trust-v1.json'&&($targetTrustRaw===null||$h!==$targetTrustSha||$size!==strlen($targetTrustRaw)))$reject('foundation_target_trust_invalid');
        }
        foreach(array_keys($seen) as $path){$parent=dirname($path);while($parent!=='.'){if(isset($seen[$parent]))$reject('foundation_target_manifest_invalid');$parent=dirname($parent);}}
        // No implicit deletion of any protected path. A separate exact
        // lifecycle plan must still verify ZIP bytes, backup and handoff.
        if(array_diff_key($protected,$targetProtected)!==[]||($targetProtected['resources/update-trust-v1.json']??null)!==$targetTrustSha||$this->treeDigest($targetProtected)!==($f['target_protected_tree_sha256']??null)||$this->treeDigest($targetManaged)!==($m['target_managed_tree_sha256']??null)||$this->treeDigest($targetProtected)===$sourceProtectedSha)$reject('foundation_target_manifest_invalid');
    }

    /** Operator-approved exact ZIP: the independently supplied archive digest
     * binds this manifest and its source/target inventories. This is NOT a
     * signature or an automatic trust mechanism. Never downgrade an installation
     * that has any committed publisher authority or an existing trust file. */
    private function verifyOperatorFoundationEvidence(string $manifestRaw,string $stateRaw,array $managed,array $protected,string $sourceVersion,int $admittedAt,?string $hostRaw=null):array
    {
        $reject=static function(string $code):never{throw new PublicUpdateException($code,'Operator-approved protected transition is not qualified.',409);};
        $digest=static fn(mixed $v):bool=>is_string($v)&&preg_match('/\A[a-f0-9]{64}\z/D',$v)===1;
        if(strlen($manifestRaw)>4194304||strlen($stateRaw)>8388608)$reject('foundation_contract_invalid');
        try{$s=json_decode($stateRaw,true,64,JSON_THROW_ON_ERROR);$m=json_decode($manifestRaw,true,32,JSON_THROW_ON_ERROR);}catch(\Throwable){$reject('foundation_contract_invalid');}
        if(!is_array($s)||!is_array($m)||array_key_exists('active_foundation_v1',$s)||array_key_exists('publisher_genesis_evidence_v1',$s)||isset($protected['resources/update-trust-v1.json']))$reject('foundation_signature_required');
        if(($s['format']??null)!==self::STATE_FORMAT||($s['managed_tree_policy']??null)!==self::MANAGED_TREE_POLICY)$reject('foundation_contract_invalid');
        foreach(['staged','activation_journal','pending_verification','db_forward_fence'] as $name)if(!array_key_exists($name,$s)||$s[$name]!==null)$reject('foundation_lifecycle_busy');
        $f=$m['foundation_transition_v1']??null;
        if(($m['format']??null)!=='sokna-component-package-v1'||($m['schema_version']??null)!==1||($m['component']??null)!=='public-edge'||($m['contracts']['public_managed_tree_policy']??null)!==self::MANAGED_TREE_POLICY||($m['contracts']['local_public_contract']??null)!==1||!is_array($f)||($f['authority_mode']??null)!=='operator_hash_v1')$reject('foundation_contract_invalid');
        foreach(['source_epoch','target_epoch','source_trust_sha256','target_trust_sha256'] as $field)if(array_key_exists($field,$f))$reject('foundation_contract_invalid');
        $source=$f['source_version']??null;$target=$m['version']??null;
        if(!is_string($source)||!is_string($target)||!preg_match('/\A[0-9A-Za-z][0-9A-Za-z._+-]{0,63}\z/D',$target)||$source!==($s['active_version']??null)||$source!==$sourceVersion||self::compareWorkspaceBuilds($target,$source)<=0)$reject('foundation_source_or_order_invalid');
        $issued=$f['issued_at']??null;$expires=$f['expires_at']??null;
        if(!is_int($issued)||!is_int($expires)||$issued<1||$issued>$admittedAt||$expires<=$admittedAt||$expires-$issued>604800||!is_string($f['source_commit']??null)||!preg_match('/\A[a-f0-9]{40}\z/D',$f['source_commit']))$reject('foundation_authority_expired_or_invalid');
        $sourceProtectedSha=$this->treeDigest($protected);$rawTree=$this->treeDigest($managed);$canonical=$managed;$hostSha=null;
        if(!$digest($s['active_product_tree_sha256']??null)||$rawTree!==$s['active_product_tree_sha256']||($f['source_protected_tree_sha256']??null)!==$sourceProtectedSha)$reject('foundation_source_drift');
        $this->validateFoundationTarget($m,$f,$protected,$sourceProtectedSha,null,null,$reject,$digest);
        // Reuse the exact same host-handler grammar as ordinary full upgrades.
        // The protected code-only transaction preserves the actual rules byte
        // for byte. The ZIP carries canonical rules, not per-host configuration.
        if(array_key_exists('host_handler_policy',$f)){
            if(($f['host_handler_policy']??null)!=='sokna-public-host-handler-v1'||!is_string($f['product_htaccess_base64']??null)||strlen($f['product_htaccess_base64'])>21848||!is_string($hostRaw))$reject('host_handler_contract_invalid');
            $base=base64_decode($f['product_htaccess_base64'],true);
            if(!is_string($base)||$base===''||strlen($base)>16384||!str_ends_with($base,"\n")||base64_encode($base)!==$f['product_htaccess_base64'])$reject('host_handler_contract_invalid');
            $baseSha=hash('sha256',$base);$hostSha=hash('sha256',$hostRaw);
            if(($managed['.htaccess']??null)!==$hostSha)$reject('host_handler_source_invalid');
            if(!class_exists(PublicHostHandler::class,false))require_once __DIR__.'/PublicHostHandler.php';
            try{PublicHostHandler::classify($base,$baseSha,$hostRaw);}catch(Throwable){$reject('host_handler_source_not_qualified');}
            $canonical['.htaccess']=$baseSha;
            $rows=array_column($m['files'],null,'path');if(($rows['.htaccess']['sha256']??null)!==$baseSha||($rows['.htaccess']['size']??null)!==strlen($base))$reject('foundation_code_only_required');
        }elseif(array_key_exists('product_htaccess_base64',$f))$reject('host_handler_contract_invalid');
        if(($f['source_product_tree_sha256']??null)!==$this->treeDigest($canonical))$reject('foundation_source_drift');
        $target=[];foreach($m['files'] as $row)if(!$this->stable($row['path']))$target[$row['path']]=$row['sha256'];
        if($hostSha!==null)$target['.htaccess']=$hostSha;
        return ['publisher_signature_verified'=>false,'operator_hash_verified'=>true,'manifest_sha256'=>hash('sha256',$manifestRaw),'source_version'=>$source,'target_version'=>$m['version'],'source_raw_tree_sha256'=>$rawTree,'target_raw_tree_sha256'=>$this->treeDigest($target),'preserved_host_sha256'=>$hostSha,'target_protected_tree_sha256'=>$f['target_protected_tree_sha256'],'scope'=>'operator_manifest_bound_to_approved_zip','payload_verified'=>false,'mutation_authorized'=>false];
    }

    private function inspectOperatorFoundationAuthority(string $raw):array
    {
        $statePath=$this->root().'/state.json';$trustPath=$this->componentRoot.'/resources/update-trust-v1.json';
        if(@lstat($trustPath)!==false||@lstat(dirname($statePath).'/activation.lock')!==false)throw new PublicUpdateException('foundation_signature_required','Keyless admission requires an idle installation without publisher trust.',409);
        $stateRaw=$this->firstHopExactBytes($statePath,8388608);[$managed,$protected]=$this->foundationInventory();
        $proof=$this->verifyOperatorFoundationEvidence($raw,$stateRaw,$managed,$protected,$this->currentVersion(),time(),isset($managed['.htaccess'])?$this->firstHopExactBytes($this->componentRoot.'/.htaccess',16896):null);
        if($this->firstHopExactBytes($statePath,8388608)!==$stateRaw||@lstat($trustPath)!==false||@lstat(dirname($statePath).'/activation.lock')!==false)throw new PublicUpdateException('foundation_evidence_changed','Admission evidence changed.',409);
        return $proof;
    }

    /** Verify the exact signed full ZIP in private storage. This uses the same
     * manifest/file/hash convention as ordinary Public packages but never
     * grants the ordinary stage/activation methods a protected exception.
     * Future handoff must independently persist and verify this exact evidence.
     */
    public function inspectFoundationTransitionPackage(string $package,string $expectedSha,bool $operatorApproved=false):array
    {
        return \Sokna\PublicEdge\Core\PublicLifecycleAdmission::owner($this->storageRoot,function()use($package,$expectedSha,$operatorApproved):array{
            $reject=static function(string $code):never{throw new PublicUpdateException($code,'Protected Public ZIP admission failed.',409);};
            if(!class_exists(ZipArchive::class))$reject('zip_unavailable');
            clearstatcache(true,$package);$st=@lstat($package);
            if(!preg_match('/\A[a-f0-9]{64}\z/D',$expectedSha)||!str_starts_with($package,rtrim($this->storageRoot,'/\\').'/')||realpath($package)!==$package||!is_array($st)||($st['mode']&0170000)!==0100000||($st['mode']&0077)!==0||$st['nlink']!==1||$st['size']<1||$st['size']>self::MAX_PACKAGE)$reject('foundation_package_path');
            if(!hash_equals($expectedSha,(string)hash_file('sha256',$package)))$reject('foundation_package_hash');
            $z=new ZipArchive();if($z->open($package,ZipArchive::RDONLY)!==true)$reject('invalid_zip');
            try{
                if($z->numFiles<4||$z->numFiles>self::MAX_FILES+2)$reject('foundation_archive_layout');
                $seen=[];
                for($i=0;$i<$z->numFiles;$i++){
                    $n=$z->getNameIndex($i);$os=0;$attr=0;
                    if(!is_string($n)||isset($seen[$n])||str_ends_with($n,'/')||str_contains($n,'\\')||!$z->getExternalAttributesIndex($i,$os,$attr))$reject('foundation_archive_layout');
                    if($os===ZipArchive::OPSYS_UNIX&&(($attr>>16)&0170000)!==0100000&&(($attr>>16)&0170000)!==0)$reject('foundation_archive_layout');
                    $seen[$n]=$i;
                }
                $read=static function(string $n,int $limit)use($z,$seen,$reject):string{
                    if(!isset($seen[$n]))$reject('foundation_archive_layout');$stat=$z->statIndex($seen[$n]);
                    if(!is_array($stat)||$stat['size']<1||$stat['size']>$limit)$reject('foundation_archive_layout');
                    $raw=$z->getFromIndex($seen[$n],$limit+1);if(!is_string($raw)||strlen($raw)!==$stat['size'])$reject('foundation_archive_layout');return $raw;
                };
                $raw=$read('manifest.json',4194304);$m=json_decode($raw,true,32,JSON_THROW_ON_ERROR);
                $keyless=($m['foundation_transition_v1']['authority_mode']??null)==='operator_hash_v1';
                if($keyless){if(!$operatorApproved||isset($seen['signature.json'])||isset($seen['payload/resources/update-trust-v1.json']))$reject('foundation_operator_hash_required');$proof=$this->inspectOperatorFoundationAuthority($raw);$expected=['manifest.json'=>true];}
                else{$sig=$read('signature.json',65536);$trust=$read('payload/resources/update-trust-v1.json',65536);$proof=$this->inspectFoundationTransitionAuthority($raw,$sig,$trust);$expected=['manifest.json'=>true,'signature.json'=>true];}
                foreach($m['files'] as $row){$n='payload/'.$row['path'];$expected[$n]=true;
                    if(!isset($seen[$n]))$reject('foundation_payload_missing');$stat=$z->statIndex($seen[$n]);if(!is_array($stat)||$stat['size']!==$row['size'])$reject('foundation_payload_hash');
                    $stream=$z->getStream($n);if(!is_resource($stream))$reject('foundation_payload_hash');
                    $ctx=hash_init('sha256');$count=0;
                    try{while(!feof($stream)){$part=fread($stream,1048576);if($part===false||($part===''&&!feof($stream)))$reject('foundation_payload_hash');$count+=strlen($part);if($count>$row['size'])$reject('foundation_payload_hash');hash_update($ctx,$part);}}finally{fclose($stream);}
                    if($count!==$row['size']||!hash_equals($row['sha256'],hash_final($ctx)))$reject('foundation_payload_hash');
                }
                if(array_diff_key($seen,$expected)!==[]||array_diff_key($expected,$seen)!==[])$reject('foundation_archive_layout');
                if(trim($read('payload/VERSION.txt',4096))!==$proof['target_version'])$reject('foundation_target_version_mismatch');
            }finally{$z->close();}
            clearstatcache(true,$package);
            if(!hash_equals($expectedSha,(string)hash_file('sha256',$package))||($keyless?$this->inspectOperatorFoundationAuthority($raw):$this->inspectFoundationTransitionAuthority($raw,$sig,$trust))!==$proof)$reject('foundation_evidence_changed');
            $proof['payload_verified']=true;$proof['package_sha256']=$expectedSha;$proof['scope']=$keyless?'operator_approved_protected_zip_inspection_only':'signed_protected_zip_inspection_only';return $proof;
        });
    }


    /** Derive the exact protected-owner delta from the already authenticated
     * full snapshot. This is a private plan, never ordinary activation authority.
     * Owner replacement is code-only; schema work stays in Routine's existing
     * separately verified migration lifecycle. Host rules are retained exactly. */
    private function foundationTransitionPlan(array $manifest,array $authority):array
    {
        [$managed,$protected]=$this->foundationInventory();
        return $this->foundationPlanFromOrigin($manifest,$authority,$managed,$protected);
    }

    private function foundationPlanFromOrigin(array $manifest,array $authority,array $managed,array $protected):array
    {
        $reject=static function(string $code):never{throw new PublicUpdateException($code,'Protected Public transaction plan is not qualified.',409);};
        $source=$managed+$protected;ksort($source,SORT_STRING);
        $f=$manifest['foundation_transition_v1'];
        if($this->treeDigest($managed)!==($authority['source_raw_tree_sha256']??$f['source_product_tree_sha256'])||$this->treeDigest($protected)!==$f['source_protected_tree_sha256']||($authority['payload_verified']??false)!==true)$reject('foundation_source_drift');
        $target=[];$rows=[];$delta=[];$deletes=[];$protectedChanges=[];
        foreach($manifest['files'] as $row){$rel=$row['path'];$target[$rel]=$row['sha256'];$rows[$rel]=$row;}
        if(is_string($authority['preserved_host_sha256']??null)){$hostSha=$authority['preserved_host_sha256'];if(($source['.htaccess']??null)!==$hostSha||!isset($rows['.htaccess']))$reject('host_handler_source_invalid');$target['.htaccess']=$hostSha;$rows['.htaccess']['sha256']=$hostSha;}
        if($this->treeDigest(array_filter($target,fn($p)=>!$this->stable($p),ARRAY_FILTER_USE_KEY))!==($authority['target_raw_tree_sha256']??$manifest['target_managed_tree_sha256']))$reject('foundation_target_manifest_invalid');
        ksort($target,SORT_STRING);ksort($rows,SORT_STRING);
        foreach($source+$target as $rel=>$h){
            if(preg_match('/\.sokna-v2-[a-f0-9]+$/D',$rel)||$rel==='sokna-first-hop.php')$reject('foundation_reserved_path');
            $parent=dirname($rel);while($parent!=='.'){if(isset($source[$parent])||isset($target[$parent]))$reject('foundation_path_type_conflict');$parent=dirname($parent);}
        }
        foreach($rows as $rel=>$row){
            $row['mode']=$row['mode']??420;
            if(($source[$rel]??null)===$row['sha256'])continue;
            if($rel==='.htaccess'||str_starts_with($rel,'database/migrations/'))$reject('foundation_code_only_required');
            if($this->stable($rel)||$this->recoveryOwner($rel))$protectedChanges[$rel]=['before'=>$source[$rel]??null,'after'=>$row['sha256']];
            $delta[]=$row;
        }
        foreach(array_diff_key($source,$target) as $rel=>$h){
            if($rel==='.htaccess'||str_starts_with($rel,'database/migrations/'))$reject('foundation_code_only_required');
            $this->assertMutable($rel);$deletes[]=$rel;
        }
        if($protectedChanges===[])$reject('foundation_target_manifest_invalid');
        return ['format'=>'sokna-foundation-exact-delta-v1','source'=>$source,'target'=>$target,'files'=>$delta,'deletes'=>$deletes,'protected_changes'=>$protectedChanges];
    }

    /** Prepare the exact signed full package in the EXISTING private stage.
     * This intentionally publishes no ordinary activation pointer. The next
     * owner must requalify the same signed evidence before opening a journal.
     */
    public function prepareFoundationTransitionStage(string $package,string $expectedSha,bool $operatorApproved=false):array
    {
        return \Sokna\PublicEdge\Core\PublicLifecycleAdmission::owner($this->storageRoot,function()use($package,$expectedSha,$operatorApproved):array{
            $reject=static function(string $code):never{throw new PublicUpdateException($code,'Protected Public private stage is not qualified.',409);};
            $proof=$this->inspectFoundationTransitionPackage($package,$expectedSha,$operatorApproved);
            $safeDir=static function(string $p)use($reject):void{
                clearstatcache(true,$p);$st=@lstat($p);
                if(!is_array($st)||($st['mode']&0170000)!==0040000||($st['mode']&0077)!==0||realpath($p)!==$p)$reject('foundation_stage_path');
            };
            $safeFile=static function(string $p,bool $private=false)use($reject):string{
                clearstatcache(true,$p);$st=@lstat($p);
                if(!is_array($st)||($st['mode']&0170000)!==0100000||$st['nlink']!==1||realpath($p)!==$p||($private&&($st['mode']&0077)!==0))$reject('foundation_stage_path');
                $h=hash_file('sha256',$p);if(!is_string($h))$reject('foundation_stage_path');return $h;
            };
            $safeDir($this->storageRoot);$safeDir($this->root());
            $readManifest=function(string $zip)use($proof,$reject):array{
                $z=new ZipArchive();if($z->open($zip,ZipArchive::RDONLY)!==true)$reject('foundation_stage_changed');
                try{$raw=$z->getFromName('manifest.json',4194305);if(!is_string($raw)||strlen($raw)>4194304||!hash_equals($proof['manifest_sha256'],hash('sha256',$raw)))$reject('foundation_stage_changed');return [json_decode($raw,true,32,JSON_THROW_ON_ERROR),$raw];}finally{$z->close();}
            };
            [$signedManifest]=$readManifest($package);
            $bind=function()use($safeFile,$proof,$signedManifest):array{return ['format'=>'sokna-foundation-private-stage-v1','authority'=>$proof,
                'source_state_sha256'=>$safeFile($this->root().'/state.json'),
                'config_sha256'=>$safeFile($this->componentRoot.'/config.php'),
                'install_lock_sha256'=>$safeFile($this->componentRoot.'/install.lock'),
                'plan'=>$this->foundationTransitionPlan($signedManifest,$proof)];};
            $binding=$bind();$version=$proof['target_version'];$target=$this->stageDir($version,$expectedSha);
            foreach([$this->root().'/staged',dirname($target)] as $dir){if(@lstat($dir)===false)$this->mkdir($dir);$safeDir($dir);}
            $walk=function(string $dir)use($safeDir,$safeFile,$reject):void{
                $safeDir($dir);$it=new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir,\FilesystemIterator::SKIP_DOTS),\RecursiveIteratorIterator::SELF_FIRST);
                foreach($it as $e){if($e->isLink())$reject('foundation_stage_path');if($e->isDir())$safeDir($e->getPathname());else $safeFile($e->getPathname());}
            };
            $verify=function(string $dir)use($safeDir,$safeFile,$walk,$binding,$expectedSha,$proof,$readManifest,$reject,$operatorApproved):void{
                $safeDir($dir);$names=array_values(array_diff(scandir($dir)?:[],['.','..']));sort($names,SORT_STRING);
                if($names!==['manifest.json','package.json','package.zip','payload'])$reject('foundation_stage_changed');
                foreach(['manifest.json','package.json','package.zip'] as $name)$safeFile($dir.'/'.$name,true);
                if(!hash_equals($expectedSha,$safeFile($dir.'/package.zip',true))||$this->readJson($dir.'/package.json')!==$binding)$reject('foundation_stage_changed');
                if($this->inspectFoundationTransitionPackage($dir.'/package.zip',$expectedSha,$operatorApproved)!==$proof)$reject('foundation_stage_changed');
                [$m,$raw]=$readManifest($dir.'/package.zip');
                if($this->firstHopExactBytes($dir.'/manifest.json',4194304)!==$raw)$reject('foundation_stage_changed');
                $walk($dir.'/payload');$this->verifyDirectory($dir.'/payload',$m['files']);
            };
            clearstatcache(true,$target);$reused=@lstat($target)!==false;
            if(!$reused){
                [$m,$raw]=$readManifest($package);$bytes=(int)filesize($package);foreach($m['files'] as $e)$bytes+=$e['size'];
                $free=@disk_free_space(dirname($target));if(!is_float($free)||$free<$bytes+16777216)$reject('foundation_stage_space');
                $tmp=$target.'.staging-foundation';clearstatcache(true,$tmp);
                if(@lstat($tmp)!==false){$walk($tmp);$this->removeTree($tmp);clearstatcache(true,$tmp);if(@lstat($tmp)!==false)$reject('foundation_stage_cleanup');}
                $this->mkdir($tmp.'/payload');
                try{
                    $this->copyFileWithRetry($package,$tmp.'/package.zip','stage_package','package.zip',0600);
                    if($this->inspectFoundationTransitionPackage($tmp.'/package.zip',$expectedSha,$operatorApproved)!==$proof)$reject('foundation_stage_changed');
                    $this->extractPayload($tmp.'/package.zip',$tmp.'/payload',$m['files']);
                    $this->firstHopWriteDurable($tmp.'/manifest.json',$raw);
                    $this->firstHopWriteDurable($tmp.'/package.json',json_encode($binding,JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR)."\n");
                    $verify($tmp);if($bind()!==$binding)$reject('foundation_stage_changed');
                    $this->firstHopSyncRecovery($tmp);$this->renameWithRetry($tmp,$target,'stage_publish',$version);$this->firstHopSyncDirectory(dirname($target));
                }finally{if(is_dir($tmp)&&!is_link($tmp))$this->removeTree($tmp);}
            }
            $verify($target);if($bind()!==$binding)$reject('foundation_stage_changed');
            return ['stage_key'=>$version.'/'.$expectedSha,'authority'=>$proof,'private_stage_verified'=>true,'reused'=>$reused,'protected_delta_count'=>count($binding['plan']['protected_changes']),'changed_count'=>count($binding['plan']['files']),'deleted_count'=>count($binding['plan']['deletes']),'activation_pointer_published'=>false,'mutation_authorized'=>false];
        });
    }

    /** Prepare the existing differential recovery format for a signed stage.
     * This is not a DB backup, journal publication, or permission to replace
     * a protected owner. The next actual activation must bind this exact
     * recovery identity and verified restore receipt before any live write. */
    public function prepareFoundationTransitionRecovery(string $package,string $expectedSha,bool $operatorApproved=false):array
    {
        return \Sokna\PublicEdge\Core\PublicLifecycleAdmission::owner($this->storageRoot,function()use($package,$expectedSha,$operatorApproved):array{
            $prepared=$this->prepareFoundationTransitionStage($package,$expectedSha,$operatorApproved);
            $dir=$this->stageDir($prepared['authority']['target_version'],$expectedSha);$binding=$this->readJson($dir.'/package.json');
            $raw=$this->firstHopExactBytes($this->root().'/state.json',8388608);
            if(($binding['authority']??null)!==$prepared['authority']||hash('sha256',$raw)!==$binding['source_state_sha256'])throw new PublicUpdateException('foundation_recovery_unqualified','Signed private stage differs.',409);
            $plan=$binding['plan'];$files=$plan['files'];
            if(isset($plan['source']['.htaccess']))$files[]=['path'=>'.htaccess'];
            $tx=gmdate('Ymd-His').'-'.bin2hex(random_bytes(5));
            $recovery=$this->createRecoveryPoint('before_signed_foundation_'.$prepared['authority']['target_version'],'foundation',$files,$plan['deletes'],$tx,null,$raw,$binding);
            $rd=$this->root().'/recovery-points/'.$recovery['id'];$pin=hash('sha256',$this->firstHopExactBytes($rd.'/manifest.json',8388608));
            if($this->firstHopExactBytes($this->root().'/state.json',8388608)!==$raw||$this->prepareFoundationTransitionStage($package,$expectedSha,$operatorApproved)['reused']!==true)throw new PublicUpdateException('foundation_recovery_unqualified','Source changed after signed recovery preparation.',409);
            $this->verifyFoundationPreparedEvidence($prepared['authority']['target_version'],$expectedSha,$recovery['id'],$pin,time());
            return ['recovery_id'=>$recovery['id'],'transaction_id'=>$tx,'recovery_manifest_sha256'=>$pin,'protected_preimages'=>count($plan['protected_changes']),'private_recovery_verified'=>true,'db_backup_verified'=>false,'activation_pointer_published'=>false,'mutation_authorized'=>false];
        });
    }

    /** Recheck a private signed stage and recovery from the ORIGINAL committed
     * identity. Not a public operation or authority to mutate. A future durable
     * journal must pin both the recovery manifest and its admission timestamp.
     * A mixed live tree is deliberately not consulted for publisher authority. */
    private function verifyFoundationPreparedEvidence(string $version,string $packageSha,string $rid,string $recoveryPin,int $admittedAt):array
    {
        $reject=static function(string $code='foundation_recovery_unqualified'):never{throw new PublicUpdateException($code,'Saved protected transition evidence is not qualified.',409);};
        if(!class_exists(ZipArchive::class)||!preg_match('/\A[0-9A-Za-z][0-9A-Za-z._+-]{0,63}\z/D',$version)||!preg_match('/\A[0-9]{8}-[0-9]{6}-[a-f0-9]{8}\z/D',$rid)||!preg_match('/\A[a-f0-9]{64}\z/D',$recoveryPin)||$admittedAt<1||$admittedAt>time())$reject();
        $dir=$this->stageDir($version,$packageSha);$rd=$this->root().'/recovery-points/'.$rid;
        $safeDir=static function(string $p)use($reject):void{clearstatcache(true,$p);$st=@lstat($p);if(!is_array($st)||($st['mode']&0170000)!==0040000||($st['mode']&0077)!==0||realpath($p)!==$p)$reject();};
        foreach([$this->storageRoot,$this->root(),$dir,$rd,$dir.'/payload',$rd.'/payload'] as $d)$safeDir($d);
        $raw=$this->firstHopExactBytes($rd.'/manifest.json',8388608);
        if(!hash_equals($recoveryPin,hash('sha256',$raw)))$reject();
        $r=json_decode($raw,true,64,JSON_THROW_ON_ERROR);$b=$r['foundation_v1']??null;
        $tx=$r['transaction_id']??null;
        if(($r['format']??null)!=='sokna-public-routine-recovery-v3-differential'||($r['id']??null)!==$rid||($r['managed_tree_policy']??null)!==self::MANAGED_TREE_POLICY||!is_array($b)||($b['format']??null)!=='sokna-foundation-private-stage-v1'||!is_string($tx)||!preg_match('/\A[0-9]{8}-[0-9]{6}-[a-f0-9]{10}\z/D',$tx)||$this->readJson($dir.'/package.json')!==$b)$reject();
        $originRaw=$this->firstHopExactBytes($rd.'/origin-state.json',8388608);$keyless=($b['authority']['operator_hash_verified']??false)===true;$oldTrust=$keyless?null:$this->firstHopExactBytes($rd.'/origin-trust.json',65536);
        $plan=$b['plan']??null;$source=$plan['source']??null;
        if(!is_array($source)||!is_array($plan)||hash('sha256',$originRaw)!==($b['source_state_sha256']??null)||($keyless?(isset($source['resources/update-trust-v1.json'])||@lstat($rd.'/origin-trust.json')!==false):hash('sha256',$oldTrust)!==($source['resources/update-trust-v1.json']??null)))$reject();
        $managed=[];$protected=[];
        foreach($source as $rel=>$h){if(!is_string($rel)||$this->safeRelative($rel)!==$rel||!is_string($h)||!preg_match('/\A[a-f0-9]{64}\z/D',$h)||$this->runtimeExcluded($rel)||$this->sourceExcluded($rel)||in_array($rel,['storage','tools','sokna-first-hop.php'],true))$reject();if(!$this->stable($rel))$managed[$rel]=$h;if($this->stable($rel)||$this->recoveryOwner($rel))$protected[$rel]=$h;}
        if(($r['product_tree_sha256']??null)!==$this->treeDigest($managed))$reject();
        $zip=$dir.'/package.zip';clearstatcache(true,$zip);$st=@lstat($zip);
        if(!is_array($st)||($st['mode']&0170000)!==0100000||($st['mode']&0077)!==0||$st['nlink']!==1||realpath($zip)!==$zip||$st['size']<1||$st['size']>self::MAX_PACKAGE||!hash_equals($packageSha,(string)hash_file('sha256',$zip)))$reject();
        $mraw=$this->firstHopExactBytes($dir.'/manifest.json',4194304);$m=json_decode($mraw,true,32,JSON_THROW_ON_ERROR);
        $z=new ZipArchive();if($z->open($zip,ZipArchive::RDONLY)!==true)$reject();
        try{
            $wire=$z->getFromName('manifest.json',4194305);$sig=$z->getFromName('signature.json',65537);$trust=$z->getFromName('payload/resources/update-trust-v1.json',65537);
            if($wire!==$mraw)$reject();
            if($keyless){if($sig!==false||$trust!==false)$reject();$proof=$this->verifyOperatorFoundationEvidence($mraw,$originRaw,$managed,$protected,(string)$r['version'],$admittedAt,isset($managed['.htaccess'])?$this->firstHopExactBytes($rd.'/payload/.htaccess',16896):null);}
            else{if(!is_string($sig)||!is_string($trust)||strlen($sig)>65536||strlen($trust)>65536)$reject();$proof=$this->verifyFoundationAuthorityEvidence($mraw,$sig,$trust,$originRaw,$oldTrust,$managed,$protected,(string)$r['version'],$admittedAt);}
            $proof['payload_verified']=true;$proof['package_sha256']=$packageSha;$proof['scope']=$keyless?'operator_approved_protected_zip_inspection_only':'signed_protected_zip_inspection_only';
            if($proof!==($b['authority']??null)||$proof['target_version']!==$version||$this->foundationPlanFromOrigin($m,$proof,$managed,$protected)!==$plan)$reject();
            // Every staged byte must still match the signed full snapshot.
            // Check ZIP identity again below; the original ZIP admission has
            // already verified the full archive membership and byte content.
            $this->verifyDirectory($dir.'/payload',$m['files']);
            foreach($m['files'] as $e)if($this->firstHopExactHash($dir.'/payload/'.$e['path'],self::MAX_EXPANDED)!==$e['sha256'])$reject();
        }finally{$z->close();}
        $expected=[];foreach($plan['files'] as $row)$expected[$row['path']]=true;foreach($plan['deletes'] as $rel)$expected[$rel]=true;if(isset($source['.htaccess']))$expected['.htaccess']=true;
        $reserved=[];foreach(array_keys($expected) as $rel)$reserved[$rel]=$this->transactionTemporaryPath($rel,$tx);
        $recorded=$r['temporary_paths']??null;if(!is_array($recorded)||count($recorded)!==count($reserved))$reject();foreach($reserved as $rel=>$tmp)if(($recorded[$rel]??null)!==$tmp)$reject();
        $absent=array_fill_keys(array_values($reserved),true);$wanted=$expected+$absent;$seen=[];$existing=[];
        foreach($r['entries']??[] as $e){$rel=$e['path']??null;if(!is_string($rel)||!isset($wanted[$rel])||isset($seen[$rel]))$reject();$seen[$rel]=true;
            if(isset($expected[$rel])&&isset($source[$rel])){
                if(($e['existed']??null)!==true||($e['sha256']??null)!==$source[$rel]||!is_int($e['size']??null)||!in_array($e['mode']??null,[420,493],true)||$this->firstHopExactHash($rd.'/payload/'.$rel,self::MAX_EXPANDED)!==$source[$rel])$reject();$existing[]=$e;
            }elseif(($e['existed']??null)!==false||($e['absent_before']??null)!==true)$reject();
        }
        if(count($seen)!==count($wanted))$reject();$this->verifyDirectory($rd.'/payload',$existing);
        foreach(['config.php'=>'config_sha256','install.lock'=>'install_lock_sha256'] as $rel=>$key)if(hash('sha256',$this->firstHopExactBytes($this->componentRoot.'/'.$rel,1048576))!==($b[$key]??null))$reject();
        if(!hash_equals($packageSha,(string)hash_file('sha256',$zip))||$this->firstHopExactBytes($rd.'/manifest.json',8388608)!==$raw||$this->firstHopExactBytes($rd.'/origin-state.json',8388608)!==$originRaw||($keyless?@lstat($rd.'/origin-trust.json')!==false:$this->firstHopExactBytes($rd.'/origin-trust.json',65536)!==$oldTrust))$reject();
        return ['binding'=>$b,'recovery'=>$r,'origin_state_raw'=>$originRaw,'source_authority_verified'=>true,'mutation_authorized'=>false];
    }

    /** Exact mixed-tree check for the signed owner. Unlike ordinary managed
     * tree verification this includes every protected byte. The temporary
     * launcher and fence may be omitted only by an exact transaction pin. */
    private function foundationMixedTree(array $proof,?string $entrySha=null,?string $fenceSha=null):array
    {
        $reject=static function():never{throw new PublicUpdateException('foundation_mixed_tree_unqualified','Signed transaction does not account for the live file tree.',409);};
        $b=$proof['binding'];$p=$b['plan'];$source=$p['source'];$target=$p['target'];$r=$proof['recovery'];
        [$managed,$protected]=$this->foundationInventory();$actual=$managed+$protected;$temps=[];
        if($entrySha!==null){if(($actual['sokna-first-hop.php']??null)!==$entrySha)$reject();unset($actual['sokna-first-hop.php']);}
        foreach($r['temporary_paths'] as $tmp)if(isset($actual[$tmp])){$temps[]=$tmp;unset($actual[$tmp]);}
        if($fenceSha!==null){if(($actual['.htaccess']??null)!==$fenceSha||!isset($source['.htaccess'])||$source['.htaccess']!==($target['.htaccess']??null))$reject();$actual['.htaccess']=$source['.htaccess'];}
        foreach($actual as $rel=>$h)if(!in_array($h,[$source[$rel]??null,$target[$rel]??null],true))$reject();
        foreach(array_intersect_key($source,$target) as $rel=>$h)if(!isset($actual[$rel]))$reject();
        ksort($actual,SORT_STRING);ksort($source,SORT_STRING);ksort($target,SORT_STRING);
        return ['origin_exact'=>$actual===$source&&$temps===[],'target_exact'=>$actual===$target&&$temps===[],'temporaries'=>$temps,'actual'=>$actual];
    }

    /** Scoped file phase only, shared atomic writer and differential preimages.
     * This is not an entry point: only an authenticated, drained, fenced owner
     * may call it after verifying the durable journal, DB backup, and the
     * independent runner. The caller retains the fence throughout. The
     * component tests use disposable files; no production route calls this
     * until the independent owner handoff is qualified. */
    private function writeFoundationFilePhase(array $proof,string $stage,string $recoveryDir,bool $restore,?string $entrySha,?string $fenceSha):void
    {
        $reject=static function():never{throw new PublicUpdateException('foundation_file_phase_unqualified','Protected file phase is not qualified.',409);};
        $b=$proof['binding'];$p=$b['plan'];$r=$proof['recovery'];$tx=$r['transaction_id'];
        if(($proof['source_authority_verified']??null)!==true||($b['authority']['payload_verified']??null)!==true||$stage!==$this->stageDir($b['authority']['target_version'],$b['authority']['package_sha256'])||$recoveryDir!==$this->root().'/recovery-points/'.$r['id'])$reject();
        $inv=$this->foundationMixedTree($proof,$entrySha,$fenceSha);
        if(!$restore&&!$inv['origin_exact'])$reject();
        $write=function(array $e,string $dir,string $phase)use($p,$r,$tx,$reject):void{
            $rel=$this->safeRelative($e['path']);if($rel==='.htaccess')$reject();
            // No general protected exception: one exact path in the signed
            // plan and one exact hash from that side of the transition.
            if($this->stable($rel)||$this->recoveryOwner($rel)){
                $change=$p['protected_changes'][$rel]??null;$side=$phase==='recovery_restore'?'before':'after';
                if(!is_array($change)||($change[$side]??null)!==($e['sha256']??null))$reject();
            }else $this->assertMutable($rel);
            $tmp=$this->transactionTemporaryPath($rel,$tx);if(($r['temporary_paths'][$rel]??null)!==$tmp)$reject();
            $src=$dir.'/payload/'.$rel;$dst=$this->componentRoot.'/'.$rel;
            if($this->firstHopExactHash($src,self::MAX_EXPANDED)!==$e['sha256'])$reject();
            $this->replaceFileWithRetry($src,$dst,(int)$e['mode'],$phase,$rel,$tx,$tmp);
            if($this->firstHopExactHash($dst,self::MAX_EXPANDED)!==$e['sha256'])$reject();
            $this->firstHopSyncFile($dst);$this->firstHopSyncDirectory(dirname($dst));
        };
        $remove=function(string $rel)use($p,$tx,$reject):void{
            $rel=$this->safeRelative($rel);
            if($this->stable($rel)||$this->recoveryOwner($rel)){
                $change=$p['protected_changes'][$rel]??null;
                if(!is_array($change)||!array_key_exists('before',$change)||$change['before']!==null)$reject();
            }else $this->assertMutable($rel);
            $dst=$this->componentRoot.'/'.$rel;clearstatcache(true,$dst);
            if(@lstat($dst)!==false){$this->deleteFileWithRetry($dst,'foundation_remove',$rel,$tx);$this->firstHopSyncDirectory(dirname($dst));}
        };
        if($restore){
            // A cut may leave a reserved sibling; only exact recorded
            // absent-before paths may be removed (including protected ones).
            foreach($inv['temporaries'] as $tmp){$path=$this->componentRoot.'/'.$tmp;$this->deleteFileWithRetry($path,'recovery_reserved_temp_remove',$tmp,$tx);$this->firstHopSyncDirectory(dirname($path));}
            foreach($r['entries'] as $e){$rel=$e['path'];if($rel==='.htaccess'||in_array($rel,$r['temporary_paths'],true))continue;
                if($e['existed'])$write($e,$recoveryDir,'recovery_restore');else $remove($rel);
            }
        }else{
            $late=['VERSION.txt'=>true,'emergency.php'=>true,'recovery.php'=>true,'index.php'=>true,'bootstrap.php'=>true,'src/Core/Bootstrap.php'=>true,'src/Update/RoutinePublicUpdateService.php'=>true];$ordered=[];$last=[];
            foreach($p['files'] as $e){if(isset($late[$e['path']]))$last[]=$e;else $ordered[]=$e;}
            foreach(array_merge($ordered,$last) as $e)$write($e,$stage,'apply_replace');
            foreach($p['deletes'] as $rel)$remove($rel);
        }
        $final=$this->foundationMixedTree($proof,$entrySha,$fenceSha);
        if(($final[$restore?'origin_exact':'target_exact']??false)!==true)$reject();
    }

    /** Signed file-phase owner, deliberately not exposed by the ordinary or
     * first-hop HTTP operations. Recheck the existing durable journal, old
     * authority, exact independent runner, DB backup and real HTTPS fence.
     * Never commits or reopens the gate in the same request as a file write. */
    private function runFoundationFilePhase(string $entrySha,string $baseUrl,bool $restore):array
    {
        return \Sokna\PublicEdge\Core\PublicLifecycleAdmission::owner($this->storageRoot,function()use($entrySha,$baseUrl,$restore):array{
            $reject=static function():never{throw new PublicUpdateException('foundation_owner_required','An authenticated independent protected transaction owner is required.',409);};
            $s=$this->state();$j=$s['activation_journal']??null;$st=$s['staged']??null;
            if(!is_array($j)||!is_array($st)||!is_array($j['foundation_v1']??null)||($st['foundation_v1']??null)!==$j['foundation_v1']||($j['foundation_launcher_sha256']??null)!==$entrySha||!preg_match('/\A[a-f0-9]{64}\z/D',$entrySha)||($j['lab_db_backup_required']??null)!==true||($j['lab_db_backup_verified']??null)!==true||($j['restore_proof_required']??null)!==true||$s['pending_verification']!==null||$s['db_forward_fence']!==null||!in_array($j['phase']??null,$restore?['foundation_fence','foundation_apply','foundation_applied','foundation_rollback']:['foundation_fence'],true))$reject();
            $tx=$j['transaction_id'];$version=$j['version'];$sha=$st['package_sha256'];$rid=$j['recovery_id'];$pin=$j['recovery_owner_manifest_sha256'];$at=$j['foundation_admitted_at']??null;
            $entry=$this->componentRoot.'/sokna-first-hop.php';
            if(!is_int($at)||($_SERVER['SCRIPT_FILENAME']??null)!==$entry||hash('sha256',$this->firstHopExactBytes($entry,12582912))!==$entrySha||!$this->firstHopFileRuntimeQualified()||$this->labDrain===null||$this->labVerify===null||$this->migrationPending===null||!$this->labOwnedMarker($tx))$reject();
            $proof=$this->verifyFoundationPreparedEvidence($version,$sha,$rid,$pin,$at);$b=$proof['binding'];$r=$proof['recovery'];$origin=json_decode($proof['origin_state_raw'],true,64,JSON_THROW_ON_ERROR);
            $previous=$s;$previous['staged']=null;$previous['activation_journal']=null;$previous['pending_verification']=null;
            if($previous!==$origin||$j['foundation_v1']!==$b||$r['transaction_id']!==$tx||($st['version']??null)!==$version||($j['previous_version']??null)!==$b['authority']['source_version'])$reject();
            $stage=$this->stageDir($version,$sha);$rd=$this->root().'/recovery-points/'.$rid;$old=$this->firstHopExactBytes($rd.'/payload/.htaccess',4096);$fenceSha=hash('sha256',$this->firstHopFenceBytes($old,$j));
            $manifest=$this->readJson($stage.'/manifest.json');
            if(($j['target_tree_sha256']??null)!==($b['authority']['target_raw_tree_sha256']??$manifest['target_managed_tree_sha256']??null)||($st['target_tree_sha256']??null)!==$j['target_tree_sha256'])$reject();
            return ($this->labDrain)($tx,function()use($s,$j,$st,$tx,$version,$sha,$rid,$pin,$at,$proof,$entrySha,$baseUrl,$fenceSha,$stage,$rd,$restore,$reject):array{
                if($this->state()!==$s||!$this->labOwnedMarker($tx)||$this->verifyFoundationPreparedEvidence($version,$sha,$rid,$pin,$at)!==$proof||($this->migrationPending)()!==[])$reject();
                ($this->labVerify)($this->labBackupContext($j,$st));$this->firstHopProbeFence($baseUrl,$j,$proof['recovery']);
                $this->foundationMixedTree($proof,$entrySha,$fenceSha);
                $s['activation_journal']['phase']=$restore?'foundation_rollback':'foundation_apply';$this->firstHopSaveState($s);
                $this->writeFoundationFilePhase($proof,$stage,$rd,$restore,$entrySha,$fenceSha);
                $this->firstHopProbeFence($baseUrl,$j,$proof['recovery']);$this->healthCheck();
                $s['activation_journal']['phase']=$restore?'foundation_rolled_back':'foundation_applied';$this->firstHopSaveState($s);
                return ['transaction_id'=>$tx,'files_exact'=>true,'restored'=>$restore,'fence_retained'=>true,'commit_authorized'=>false];
            });
        });
    }


    /** Compile a temporary, independent owner from the exact already-installed
     * generation. It is not a second updater or a payload supplied by a caller. */
    private function foundationLauncherBytes(array $proof):string
    {
        $parts=['Emergency/PublicUpdateException.php','Emergency/EmergencyAccessService.php','Core/PublicLifecycleAdmission.php','Maintenance/MaintenanceException.php','Maintenance/PublicMaintenanceStorage.php','Core/Config.php','Core/Database.php','Core/ResumablePublicSchema.php','Core/Migrations.php','Backup/PublicDatabaseWriteGate.php','Backup/PublicDatabaseRecovery.php','Backup/PublicBackupEnvelope.php','Backup/ActivationBackupReceipt.php','Backup/PublicRestoreNamespace.php','Backup/PublicUpdateDbBackupProvider.php','Update/PublicHostHandler.php','Update/PublicUpdatePreflight.php','Update/RoutinePublicUpdateService.php','Update/TransitionBrowserEntry.php'];
        $out="<?php\ndeclare(strict_types=1);\n";
        foreach($parts as $name){$rel='src/'.$name;$raw=$this->firstHopExactBytes($this->componentRoot.'/'.$rel,4194304);
            if(hash('sha256',$raw)!==($proof['binding']['plan']['source'][$rel]??null)||str_contains($raw,'?'.'>'))throw new PublicUpdateException('foundation_launcher_source_unqualified','Independent owner source differs from the signed origin.',409);
            $body=preg_replace('/\A<\?php\s*declare\(strict_types=1\);\s*(?=namespace\s)/','',$raw,1,$count);
            if($count!==1||!is_string($body)||!str_starts_with($body,'namespace '))throw new PublicUpdateException('foundation_launcher_source_unqualified','Independent owner source cannot be bundled.',409);
            $out.=rtrim($body)."\n";
        }
        $out.="\\Sokna\\PublicEdge\\FirstHop\\BrowserEntry::serve('','',null,null,true);\n";
        if(strlen($out)>12582912)throw new PublicUpdateException('foundation_launcher_source_unqualified','Independent owner exceeds its bound.',409);
        try{token_get_all($out,TOKEN_PARSE);}catch(\ParseError){throw new PublicUpdateException('foundation_launcher_source_unqualified','Independent owner PHP is invalid.',409);}
        return $out;
    }

    /** Standard authenticated Emergency upload. Private exact stage and old
     * owner snapshot first, then a durable journal reserves the temporary entry.
     * No publisher trust is adopted here and no target code is executed. */
    public function beginFoundationTransition(string $uploaded,string $baseUrl,string $basePath,?string $approvedSha=null):array
    {
        return \Sokna\PublicEdge\Core\PublicLifecycleAdmission::owner($this->storageRoot,function()use($uploaded,$baseUrl,$basePath,$approvedSha):array{
            $this->requireFoundationInstalledRequest('stage');
            if(!is_uploaded_file($uploaded)||!$this->firstHopFileRuntimeQualified()||$this->labDrain===null||$this->labBackup===null||$this->labVerify===null||$this->labAbortRestore===null||$this->migrationPending===null||$this->environmentPreflight===null)throw new PublicUpdateException('foundation_runtime_unqualified','Qualified installed runtime is required.',409);
            $this->firstHopProbeOrigin($baseUrl,$basePath);
            $s=$this->state();$this->requireNoLabPendingUnlock($s);$this->assertNoFoundationFileTransaction($s);
            $path=$this->storageRoot.'/.foundation-upload-'.bin2hex(random_bytes(16)).'.zip';
            if((int)@filesize($uploaded)<1||(int)@filesize($uploaded)>self::MAX_PACKAGE)throw new PublicUpdateException('foundation_package_path','Signed package size is invalid.',409);
            try{
                $this->copyFileWithRetry($uploaded,$path,'foundation_upload','package.zip',0600);
                $sha=hash_file('sha256',$path);if(!is_string($sha))throw new PublicUpdateException('foundation_package_hash','Signed upload cannot be hashed.',409);
                if($approvedSha!==null&&(!preg_match('/\A[a-f0-9]{64}\z/D',$approvedSha)||!hash_equals($approvedSha,$sha)))throw new PublicUpdateException('foundation_package_hash','Uploaded package differs from the independently approved SHA-256.',409);
                $stage=$this->prepareFoundationTransitionStage($path,$sha,$approvedSha!==null);$version=$stage['authority']['target_version'];$dir=$this->stageDir($version,$sha);$binding=$this->readJson($dir.'/package.json');
                $plan=$binding['plan'];$preflight=$this->requireEnvironment('activate_prepare',(int)filesize($path),$plan['files'],$plan['deletes']);
                if(($this->migrationPending)()!==[])throw new PublicUpdateException('foundation_schema_change','Protected transition requires an idle schema.',409);
                $rec=$this->prepareFoundationTransitionRecovery($path,$sha,$approvedSha!==null);$rid=$rec['recovery_id'];$tx=$rec['transaction_id'];$pin=$rec['recovery_manifest_sha256'];$at=time();
                $proof=$this->verifyFoundationPreparedEvidence($version,$sha,$rid,$pin,$at);$raw=$proof['origin_state_raw'];
                if($this->firstHopExactBytes($this->root().'/state.json',8388608)!==$raw||!$this->foundationMixedTree($proof)['origin_exact'])throw new PublicUpdateException('foundation_source_drift','Original committed source changed.',409);
                $rd=$this->root().'/recovery-points/'.$rid;$runner=$this->foundationLauncherBytes($proof);$entrySha=hash('sha256',$runner);$this->firstHopWriteDurable($rd.'/foundation-launcher.php',$runner);
                $tmp=$this->transactionTemporaryPath('sokna-first-hop.php',$tx);foreach(['sokna-first-hop.php',$tmp] as $rel){clearstatcache(true,$this->componentRoot.'/'.$rel);if(@lstat($this->componentRoot.'/'.$rel)!==false)throw new PublicUpdateException('foundation_launcher_collision','Temporary owner path is occupied.',409);}
                $m=$this->readJson($dir.'/manifest.json');$s=json_decode($raw,true,64,JSON_THROW_ON_ERROR);
                $s['staged']=['version'=>$version,'base_version'=>$binding['authority']['source_version'],'base_tree_sha256'=>$binding['authority']['source_raw_tree_sha256']??$m['foundation_transition_v1']['source_product_tree_sha256'],'target_tree_sha256'=>$binding['authority']['target_raw_tree_sha256']??$m['target_managed_tree_sha256'],'package_sha256'=>$sha,'stage_key'=>$version.'/'.$sha,'signature_status'=>(($binding['authority']['operator_hash_verified']??false)===true?'operator_approved_sha256':'publisher_ed25519_verified'),'strict_multibaseline_v1'=>true,'staged_at'=>gmdate('c'),'foundation_v1'=>$binding];
                $s['activation_journal']=['transaction_id'=>$tx,'version'=>$version,'previous_version'=>$binding['authority']['source_version'],'target_tree_sha256'=>$binding['authority']['target_raw_tree_sha256']??$m['target_managed_tree_sha256'],'recovery_id'=>$rid,'phase'=>'db_backup_prepare','started_at'=>gmdate('c'),'recovery_ready_at'=>gmdate('c'),'recovery_owner_manifest_sha256'=>$pin,'foundation_v1'=>$binding,'foundation_launcher_sha256'=>$entrySha,'foundation_launcher_temp'=>$tmp,'foundation_admitted_at'=>$at,'first_hop_web_fence'=>['token'=>bin2hex(random_bytes(24)),'base_path'=>$basePath],'environment_preflight'=>$preflight,'lab_db_backup_required'=>true,'restore_proof_required'=>true];
                $this->firstHopSaveState($s);
                return $this->publishFoundationLauncher($baseUrl,$basePath);
            }finally{if(is_file($path)&&!is_link($path))@unlink($path);}
        });
    }

    private function requireFoundationInstalledRequest(string $action):void
    {
        if(!\Sokna\PublicEdge\Core\PublicLifecycleAdmission::isHttp()||($_SERVER['REQUEST_METHOD']??null)!=='POST'||($_GET['action']??null)!==$action||!in_array(realpath((string)($_SERVER['SCRIPT_FILENAME']??'')),[$this->componentRoot.'/emergency.php',$this->componentRoot.'/emergency-next.php'],true)||!in_array(strtolower((string)($_SERVER['HTTPS']??'')),['on','1','true'],true))throw new PublicUpdateException('foundation_owner_required','Installed authenticated Emergency owner required.',409);
    }

    /** Resume publication of exactly the already admitted independent owner.
     * A cut before publication can be retried from the installed Activate route. */
    public function resumeFoundationLauncher(string $baseUrl,string $basePath):array
    {
        return \Sokna\PublicEdge\Core\PublicLifecycleAdmission::owner($this->storageRoot,function()use($baseUrl,$basePath):array{$this->requireFoundationInstalledRequest('activate');return $this->publishFoundationLauncher($baseUrl,$basePath);});
    }

    private function foundationJournalEvidence():array
    {
        $reject=static function():never{throw new PublicUpdateException('foundation_journal_unqualified','Saved signed transaction identity is not qualified.',409);};
        $s=$this->state();$j=$s['activation_journal']??null;$st=$s['staged']??null;
        if(!is_array($j)||!is_array($st)||!is_array($j['foundation_v1']??null)||($st['foundation_v1']??null)!==$j['foundation_v1']||($j['lab_db_backup_required']??null)!==true||($j['restore_proof_required']??null)!==true||$s['db_forward_fence']!==null||$this->hasLabPendingUnlock($s))$reject();
        $tx=$j['transaction_id']??null;$at=$j['foundation_admitted_at']??null;$entry=$j['foundation_launcher_sha256']??null;
        if(!is_string($tx)||!is_int($at)||!is_string($entry)||!preg_match('/\A[a-f0-9]{64}\z/D',$entry)||($j['foundation_launcher_temp']??null)!==$this->transactionTemporaryPath('sokna-first-hop.php',$tx))$reject();
        $proof=$this->verifyFoundationPreparedEvidence($j['version'],$st['package_sha256'],$j['recovery_id'],$j['recovery_owner_manifest_sha256'],$at);$b=$proof['binding'];$r=$proof['recovery'];$origin=json_decode($proof['origin_state_raw'],true,64,JSON_THROW_ON_ERROR);
        $previous=$s;$previous['staged']=null;$previous['activation_journal']=null;$previous['pending_verification']=null;
        $dir=$this->stageDir($j['version'],$st['package_sha256']);$rd=$this->root().'/recovery-points/'.$j['recovery_id'];$m=$this->readJson($dir.'/manifest.json');
        if($previous!==$origin||$j['foundation_v1']!==$b||$r['transaction_id']!==$tx||($st['version']??null)!==$j['version']||($j['previous_version']??null)!==$b['authority']['source_version']||($j['target_tree_sha256']??null)!==($b['authority']['target_raw_tree_sha256']??$m['target_managed_tree_sha256']??null)||($st['target_tree_sha256']??null)!==$j['target_tree_sha256']||hash('sha256',$this->firstHopExactBytes($rd.'/foundation-launcher.php',12582912))!==$entry)$reject();
        if(in_array($j['phase'],['pending_external_verification','foundation_cleanup'],true)){if($s['pending_verification']!==$this->firstHopPending($j,$st))$reject();}elseif($s['pending_verification']!==null)$reject();
        return [$s,$j,$st,$proof,$dir,$rd];
    }

    private function publishFoundationLauncher(string $baseUrl,string $basePath):array
    {
        [$s,$j,$st,$proof,$dir,$rd]=$this->foundationJournalEvidence();$tx=$j['transaction_id'];$pin=$j['foundation_launcher_sha256'];$tmp=$j['foundation_launcher_temp'];$entry=$this->componentRoot.'/sokna-first-hop.php';
        if($j['phase']!=='db_backup_prepare'||$j['first_hop_web_fence']['base_path']!==$basePath||!$this->firstHopFileRuntimeQualified())throw new PublicUpdateException('foundation_launcher_unqualified','Temporary owner publication is not pending.',409);
        $this->firstHopProbeOrigin($baseUrl,$basePath);
        // Only the journal-reserved absence may be reconciled after a cut.
        [$managed,$protected]=$this->foundationInventory();$actual=$managed+$protected;
        if(isset($actual['sokna-first-hop.php'])){if($actual['sokna-first-hop.php']!==$pin)throw new PublicUpdateException('foundation_launcher_collision','Temporary owner differs.',409);unset($actual['sokna-first-hop.php']);}
        unset($actual[$tmp]);ksort($actual,SORT_STRING);
        if($actual!==$proof['binding']['plan']['source']||hash('sha256',$this->foundationLauncherBytes($proof))!==$pin)throw new PublicUpdateException('foundation_source_drift','Original source differs before launcher publication.',409);
        if(!$this->labOwnedMarker($tx)){$this->beginMaintenance($j['version'],'foundation',$tx);$this->firstHopSyncFile($this->maintenanceLockPath());$this->firstHopSyncDirectory($this->root());}
        if(isset($managed[$tmp])){$this->deleteFileWithRetry($this->componentRoot.'/'.$tmp,'foundation_launcher_temp_cleanup',$tmp,$tx);$this->firstHopSyncDirectory($this->componentRoot);}
        if(!isset($managed['sokna-first-hop.php']))$this->replaceFileWithRetry($rd.'/foundation-launcher.php',$entry,0644,'recovery_restore','sokna-first-hop.php',$tx,$tmp);
        $this->firstHopSyncDirectory($this->componentRoot);
        if(hash('sha256',$this->firstHopExactBytes($entry,12582912))!==$pin||!$this->foundationMixedTree($proof,$pin)['origin_exact'])throw new PublicUpdateException('foundation_launcher_unqualified','Published independent owner differs.',409);
        return ['transaction_id'=>$tx,'version'=>$j['version'],'launcher_url'=>$basePath.'/sokna-first-hop.php','maintenance_locked'=>true,'files_applied'=>false];
    }

    private function reconcileFoundationRuleSibling(array $proof,string $entrySha,?string $fenceSha,string $side,string $reserved,string $tx):bool
    {
        $i=$this->foundationMixedTree($proof,$entrySha,$fenceSha);
        if($i['actual']!==$proof['binding']['plan'][$side]||($i['temporaries']!==[]&&$i['temporaries']!==[$reserved]))return false;
        if($i['temporaries']!==[]){$this->deleteFileWithRetry($this->componentRoot.'/'.$reserved,'recovery_reserved_temp_remove',$reserved,$tx);$this->firstHopSyncDirectory($this->componentRoot);}
        return $this->foundationMixedTree($proof,$entrySha,$fenceSha)[$side==='source'?'origin_exact':'target_exact'];
    }

    /** The same temporary browser adapter authenticates each request, with its
     * old source generation retained independent of files being replaced. */
    public function continueFoundationTransition(string $entrySha,string $baseUrl,string $basePath,string $action):array
    {
        return \Sokna\PublicEdge\Core\PublicLifecycleAdmission::owner($this->storageRoot,function()use($entrySha,$baseUrl,$basePath,$action):array{
            [$s,$j,$st,$proof,$dir,$rd]=$this->foundationJournalEvidence();$tx=$j['transaction_id'];$entry=$this->componentRoot.'/sokna-first-hop.php';$phase=$j['phase'];$plan=$proof['binding']['plan'];
            if(($_SERVER['REQUEST_METHOD']??null)!=='POST'||($_SERVER['SCRIPT_FILENAME']??null)!==$entry||($_SERVER['REQUEST_URI']??null)!==$basePath.'/sokna-first-hop.php'||$j['foundation_launcher_sha256']!==$entrySha||hash('sha256',$this->firstHopExactBytes($entry,12582912))!==$entrySha||$j['first_hop_web_fence']['base_path']!==$basePath||!$this->firstHopFileRuntimeQualified()||!$this->labOwnedMarker($tx)||$this->labDrain===null||$this->labBackup===null||$this->labVerify===null||$this->labAbortRestore===null||$this->migrationPending===null)throw new PublicUpdateException('foundation_owner_required','Exact authenticated independent owner required.',409);
            $this->firstHopProbeOrigin($baseUrl,$basePath);
            $old=$this->firstHopExactBytes($rd.'/payload/.htaccess',16384);$fence=$this->firstHopFenceBytes($old,$j);$fenceSha=hash('sha256',$fence);$reserved=$this->requiredTemporaryPath($proof['recovery']['temporary_paths'],'.htaccess',$tx);
            if($action==='backup'){
                if($phase!=='db_backup_prepare'||!$this->foundationMixedTree($proof,$entrySha)['origin_exact']||($this->migrationPending)()!==[])throw new PublicUpdateException('foundation_backup_unqualified','Only exact preapply source can be backed up.',409);
                return ($this->labDrain)($tx,function()use($s,$j,$st,$proof,$dir,$plan):array{
                    $this->requireEnvironment('activate_prepare',(int)filesize($dir.'/package.zip'),$plan['files'],$plan['deletes']);$ctx=$this->labBackupContext($j,$st);($this->labBackup)($ctx);($this->labVerify)($ctx);
                    $s['activation_journal']['environment_preflight']=$this->requireEnvironment('activate',(int)filesize($dir.'/package.zip'),$plan['files'],$plan['deletes']);$s['activation_journal']['lab_db_backup_verified']=true;$s['activation_journal']['backup_verified_at']=gmdate('c');$this->firstHopSaveState($s);return ['backup_verified'=>true,'restore_verified'=>true];
                });
            }
            if($action==='apply'){
                if(!in_array($phase,['db_backup_prepare','foundation_fence'],true)||($j['lab_db_backup_verified']??false)!==true)throw new PublicUpdateException('foundation_apply_unqualified','Verified backup is required before protected writes.',409);
                ($this->labDrain)($tx,function()use($s,$j,$st,$proof,$dir,$rd,$plan,$entrySha,$tx,$phase,$old,$fence,$fenceSha,$reserved,$baseUrl):void{
                    ($this->labVerify)($this->labBackupContext($j,$st));if(($this->migrationPending)()!==[])throw new PublicUpdateException('foundation_schema_change','Schema is not idle.',409);
                    $current=$this->firstHopExactBytes($this->componentRoot.'/.htaccess',16384);
                    if($current===$old){$this->requireEnvironment('activate',(int)filesize($dir.'/package.zip'),$plan['files'],$plan['deletes']);if(!$this->reconcileFoundationRuleSibling($proof,$entrySha,null,'source',$reserved,$tx))throw new PublicUpdateException('foundation_source_drift','Origin is not exact.',409);$s['activation_journal']['phase']='foundation_fence';$this->firstHopSaveState($s);$this->firstHopWriteDurable($rd.'/foundation-fence.htaccess',$fence);$this->replaceFileWithRetry($rd.'/foundation-fence.htaccess',$this->componentRoot.'/.htaccess',0644,'recovery_restore','.htaccess',$tx,$reserved);$this->firstHopSyncDirectory($this->componentRoot);}
                    elseif($current!==$fence||$phase!=='foundation_fence')throw new PublicUpdateException('foundation_fence_unqualified','Rules differ from the reserved fence.',409);
                    $this->firstHopProbeFence($baseUrl,$s['activation_journal'],$proof['recovery']);
                });
                return $this->runFoundationFilePhase($entrySha,$baseUrl,false);
            }
            if($action==='rollback'&&in_array($phase,['foundation_handoff','pending_external_verification','foundation_refence'],true)){
                ($this->labDrain)($tx,function()use($s,$j,$st,$proof,$entrySha,$rd,$old,$fence,$fenceSha,$reserved,$tx,$baseUrl):void{
                    ($this->labVerify)($this->labBackupContext($j,$st));$current=$this->firstHopExactBytes($this->componentRoot.'/.htaccess',16384);
                    if(!in_array($current,[$old,$fence],true)||!$this->reconcileFoundationRuleSibling($proof,$entrySha,$current===$fence?$fenceSha:null,'target',$reserved,$tx)||($this->migrationPending)()!==[])throw new PublicUpdateException('foundation_rollback_unqualified','Exact target and unchanged schema required for rollback.',409);
                    $s['pending_verification']=null;$s['activation_journal']['phase']='foundation_refence';$this->firstHopSaveState($s);
                    if($current!==$fence){$this->firstHopWriteDurable($rd.'/foundation-fence.htaccess',$fence);$this->replaceFileWithRetry($rd.'/foundation-fence.htaccess',$this->componentRoot.'/.htaccess',0644,'recovery_restore','.htaccess',$tx,$reserved);$this->firstHopSyncDirectory($this->componentRoot);}
                    $this->firstHopProbeFence($baseUrl,$s['activation_journal'],$proof['recovery']);$s['activation_journal']['phase']='foundation_rollback';$this->firstHopSaveState($s);
                });[$s,$j,$st,$proof,$dir,$rd]=$this->foundationJournalEvidence();$phase=$j['phase'];
            }
            if($action==='rollback'&&$phase==='foundation_fence'&&$this->firstHopExactBytes($this->componentRoot.'/.htaccess',16384)===$old){
                ($this->labDrain)($tx,function()use($s,$j,$st,$proof,$entrySha,$reserved,$tx):void{
                    ($this->labVerify)($this->labBackupContext($j,$st));if(!$this->reconcileFoundationRuleSibling($proof,$entrySha,null,'source',$reserved,$tx)||($this->migrationPending)()!==[])throw new PublicUpdateException('foundation_rollback_unqualified','Exact pre-fence origin required.',409);
                    $s['activation_journal']['phase']='foundation_rolled_back';$this->firstHopSaveState($s);
                });[$s,$j,$st,$proof,$dir,$rd]=$this->foundationJournalEvidence();$phase=$j['phase'];
            }
            if($action==='rollback'&&in_array($phase,['foundation_fence','foundation_apply','foundation_applied','foundation_rollback'],true)){
                $this->runFoundationFilePhase($entrySha,$baseUrl,true);[$s,$j,$st,$proof,$dir,$rd]=$this->foundationJournalEvidence();$phase=$j['phase'];
            }
            if(in_array($action,['abort','rollback'],true)&&$phase==='foundation_abort_cleanup')return $this->finishFoundationAbort();
            if(($action==='abort'&&$phase==='db_backup_prepare')||($action==='rollback'&&$phase==='foundation_rolled_back')){
                return ($this->labDrain)($tx,function()use($s,$j,$st,$proof,$rd,$entrySha,$entry,$tx,$phase,$old,$fence,$fenceSha,$reserved):array{
                    $current=$this->firstHopExactBytes($this->componentRoot.'/.htaccess',16384);$fenced=$current===$fence;
                    if(!$fenced&&$current!==$old||!$this->reconcileFoundationRuleSibling($proof,$entrySha,$fenced?$fenceSha:null,'source',$reserved,$tx)||($this->migrationPending)()!==[])throw new PublicUpdateException('foundation_rollback_unqualified','Exact origin not proven.',409);
                    ($this->labAbortRestore)($this->labBackupContext($j,$st),true);
                    if($fenced){$this->replaceFileWithRetry($rd.'/payload/.htaccess',$this->componentRoot.'/.htaccess',0644,'recovery_restore','.htaccess',$tx,$reserved);$this->firstHopSyncDirectory($this->componentRoot);}
                    // Keep the journal and marker until source files are exact.
                    // Launcher cleanup continuation is handled by the installed
                    // owner if a request is interrupted at this final boundary.
                    $s['activation_journal']['phase']='foundation_abort_cleanup';$this->firstHopSaveState($s);return $this->finishFoundationAbort();
                });
            }
            if($action==='handoff'&&in_array($phase,['foundation_applied','foundation_handoff','pending_external_verification'],true)){
                return ($this->labDrain)($tx,function()use($s,$j,$st,$proof,$rd,$entrySha,$tx,$phase,$old,$fence,$fenceSha,$reserved,$basePath):array{
                    ($this->labVerify)($this->labBackupContext($j,$st));$current=$this->firstHopExactBytes($this->componentRoot.'/.htaccess',16384);$fenced=$current===$fence;
                    if(!$fenced&&$current!==$old||!$this->reconcileFoundationRuleSibling($proof,$entrySha,$fenced?$fenceSha:null,'target',$reserved,$tx)||($this->migrationPending)()!==[])throw new PublicUpdateException('foundation_handoff_unqualified','Exact target is not proven.',409);
                    if($phase==='foundation_applied'){$s['activation_journal']['phase']='foundation_handoff';$s['activation_journal']['applied_at']=gmdate('c');$this->firstHopSaveState($s);}
                    if($fenced){$this->replaceFileWithRetry($rd.'/payload/.htaccess',$this->componentRoot.'/.htaccess',0644,'recovery_restore','.htaccess',$tx,$reserved);$this->firstHopSyncDirectory($this->componentRoot);}
                    if(!$this->foundationMixedTree($proof,$entrySha)['target_exact'])throw new PublicUpdateException('foundation_handoff_unqualified','Target changed after restoring rules.',409);
                    $s['activation_journal']['phase']='pending_external_verification';$s['pending_verification']=$this->firstHopPending($s['activation_journal'],$st);$this->firstHopSaveState($s);
                    return ['target_ready_for_installed_owner'=>true,'maintenance_locked'=>true,'commit_url'=>$basePath.'/emergency.php?ui=managed'];
                });
            }
            throw new PublicUpdateException('foundation_action_unqualified','Action is not valid for this signed transaction phase.',409);
        });
    }


    private function foundationCommitEvidence(array $state):array
    {
        $this->requireFoundationInstalledRequest('commit');
        [$s,$j,$st,$proof,$dir,$rd]=$this->foundationJournalEvidence();
        $reject=static function():never{throw new PublicUpdateException('foundation_commit_unqualified','Signed target and installed owner are not qualified.',409);};
        if($s!==$state||!in_array($j['phase'],['pending_external_verification','foundation_cleanup'],true)||($j['lab_db_backup_verified']??false)!==true||!$this->labOwnedMarker($j['transaction_id'])||$this->labDrain===null||$this->labVerify===null||$this->migrationPending===null||$this->health===null||!$this->firstHopFileRuntimeQualified())$reject();
        $entry=$this->componentRoot.'/sokna-first-hop.php';clearstatcache(true,$entry);$pin=$j['foundation_launcher_sha256'];
        $exists=@lstat($entry)!==false;if(!$exists&&$j['phase']!=='foundation_cleanup')$reject();
        if(!$this->foundationMixedTree($proof,$exists?$pin:null)['target_exact']||$this->currentVersion()!==$j['version']||($this->migrationPending)()!==[])$reject();
        $m=$this->readJson($dir.'/manifest.json');$f=$m['foundation_transition_v1'];
        if(($proof['binding']['authority']['operator_hash_verified']??false)===true){if(array_key_exists('active_foundation_v1',$s)||@lstat($this->componentRoot.'/resources/update-trust-v1.json')!==false)$reject();return ['tree'=>$j['target_tree_sha256'],'pin'=>null];}
        $trust=json_decode($this->firstHopExactBytes($this->componentRoot.'/resources/update-trust-v1.json',65536),true,32,JSON_THROW_ON_ERROR);
        if(hash('sha256',$this->firstHopExactBytes($this->componentRoot.'/resources/update-trust-v1.json',65536))!==$f['target_trust_sha256']||($trust['foundation_epoch']??null)!==$f['target_epoch'])$reject();
        return ['tree'=>$j['target_tree_sha256'],'pin'=>['epoch'=>$f['target_epoch'],'key_id'=>$trust['active_key_id'],'trust_sha256'=>$f['target_trust_sha256'],'protected_tree_sha256'=>$f['target_protected_tree_sha256']]];
    }

    /** Source cleanup is resumable even after the temporary entry is gone.
     * Only after the old files are exact and restore scratch was reconciled. */
    public function resumeFoundationAbort():array
    {
        return \Sokna\PublicEdge\Core\PublicLifecycleAdmission::owner($this->storageRoot,function():array{$this->requireFoundationInstalledRequest('rollback');return $this->finishFoundationAbort();});
    }
    private function finishFoundationAbort():array
    {
        [$s,$j,$st,$proof,$dir,$rd]=$this->foundationJournalEvidence();$tx=$j['transaction_id'];$entry=$this->componentRoot.'/sokna-first-hop.php';clearstatcache(true,$entry);
        if($j['phase']!=='foundation_abort_cleanup'||$this->migrationPending===null||($this->migrationPending)()!==[])throw new PublicUpdateException('foundation_rollback_unqualified','Signed source cleanup is not pending.',409);
        $exists=@lstat($entry)!==false;
        if(!$this->foundationMixedTree($proof,$exists?$j['foundation_launcher_sha256']:null)['origin_exact'])throw new PublicUpdateException('foundation_rollback_unqualified','Exact origin not proven.',409);
        if($exists)$this->deleteFileWithRetry($entry,'foundation_abort_cleanup','sokna-first-hop.php',$tx);
        $this->firstHopSyncDirectory($this->componentRoot);
        if(!$this->foundationMixedTree($proof)['origin_exact'])throw new PublicUpdateException('foundation_rollback_unqualified','Exact source cleanup failed.',409);
        // Exclusive lifecycle lock is still held. Retain the journal until the
        // marker is removed; a cut leaves the already exact, unchanged source
        // and a journal that the authenticated installed owner can finish.
        if($this->labOwnedMarker($tx)){$this->clearMaintenance();$this->firstHopSyncDirectory($this->root());}
        $this->firstHopWriteDurable($this->root().'/state.json',$proof['origin_state_raw']);
        return ['source_restored'=>true,'maintenance_locked'=>false];
    }

    private function verifySignature(ZipArchive $z,string $manifestRaw): string
    {
        // Operator-managed Public ZIP: integrity is checked from the file
        // hashes and active receiver identity. Request authentication is
        // enforced by the HTTP/controller layer, independently of this ZIP.
        if($z->locateName('signature.json')!==false)
            throw new PublicUpdateException('publisher_signature_not_allowed','A publisher signature is not accepted in the keyless operator-upload format.',422);
        return 'operator_selected_hash_verified';
    }

    /**
     * Strict rollout guard: only canonical workspace build strings can be
     * compared by this older updater. Unknown versions require a separately
     * qualified foundation update; do not guess their relative order.
     */
    private static function compareWorkspaceBuilds(string $target,string $source): int
    {
        $parse=static function(string $version): array {
            if(!preg_match('/(?:^|-)workspace\.([0-9]{1,8})([a-z]{1,5})(?:-|$)/D',$version,$m))
                throw new PublicUpdateException('unverifiable_version_order','Public build order is not recognized; update refused.',409);
            $suffix=0;
            foreach(str_split($m[2]) as $c)$suffix=$suffix*26+(ord($c)-96);
            return [(int)$m[1],$suffix];
        };
        return $parse($target)<=>$parse($source);
    }

    /** Compatible with the legacy exact one-base manifest and new multi-base manifest. */
    private function assertUnifiedFullSourceCompatibility(array $compat,string $baseVersion,string $baseTree,string $targetVersion): void
    {
        if(self::compareWorkspaceBuilds($targetVersion,$baseVersion)<=0)
            throw new PublicUpdateException('downgrade_or_reinstall_forbidden','Target Public version is not newer than the installed Public version.',409);
        $multi=array_key_exists('supported_baselines',$compat);
        if($multi){
            if(array_key_exists('from_version',$compat)||array_key_exists('from_managed_tree_sha256',$compat))
                throw new PublicUpdateException('ambiguous_baseline_policy','Mixed Public baseline modes are forbidden.',422);
            $bases=$compat['supported_baselines'];
            if(!is_array($bases)||!array_is_list($bases)||count($bases)<1||count($bases)>64)
                throw new PublicUpdateException('invalid_baseline_allowlist','Expected between 1 and 64 exact Public source baselines.',422);
            $unique=[];$found=false;
            foreach($bases as $base){
                if(!is_array($base)||!is_string($base['version']??null)||!is_string($base['managed_tree_sha256']??null)||
                   !preg_match('/^[a-f0-9]{64}$/D',$base['managed_tree_sha256']))
                    throw new PublicUpdateException('invalid_baseline_allowlist','Invalid Public source baseline.',422);
                $key=$base['version']."\0".$base['managed_tree_sha256'];
                if(isset($unique[$key]))throw new PublicUpdateException('duplicate_baseline','Duplicate Public source baseline.',422);
                $unique[$key]=true;
                if(self::compareWorkspaceBuilds($targetVersion,$base['version'])<=0)
                    throw new PublicUpdateException('downgrade_in_allowlist','Public baseline allowlist cannot include equal or newer releases.',422);
                if(hash_equals($base['version'],$baseVersion)&&hash_equals($base['managed_tree_sha256'],$baseTree))$found=true;
            }
            if(!$found)throw new PublicUpdateException('base_not_qualified','Installed Public build/tree is not on the release allowlist.',409);
            return;
        }
        // Old UAT packages still have one exact source; never interpret a
        // missing/partial source declaration as permission to update any host.
        if(!is_string($compat['from_version']??null)||!is_string($compat['from_managed_tree_sha256']??null))
            throw new PublicUpdateException('missing_baseline_contract','Public source baseline must be explicitly declared.',422);
        if(!hash_equals($compat['from_version'],$baseVersion))
            throw new PublicUpdateException('base_version_mismatch','Unified package requires another starting Public version.',409);
        if(!hash_equals($compat['from_managed_tree_sha256'],$baseTree))
            throw new PublicUpdateException('base_tree_mismatch','Unified package requires another starting Public tree.',409);
    }

    private function assertBaseline(array $m): void
    {
        $base=(array)($m['base']??[]);$wantVersion=(string)($base['version']??'');$wantTree=(string)($base['managed_tree_sha256']??'');$current=$this->currentVersion();$tree=$this->managedTreeDigest();
        $s=$this->state();
        if(($m['contracts']['public_managed_tree_policy']??null)!==self::MANAGED_TREE_POLICY)throw new PublicUpdateException('managed_tree_policy_mismatch','Public package ownership contract is not supported.',409);
        if(($s['active_version']??'')!==$current||!hash_equals((string)($s['active_product_tree_sha256']??''),$tree))throw new PublicUpdateException('managed_baseline_unverified','The installed code must have a verified committed baseline.',409);
        if(self::compareWorkspaceBuilds((string)($m['version']??''),$current)<=0)
            throw new PublicUpdateException('downgrade_or_reinstall_forbidden','Target Public version is not newer than installed Public version.',409);
        if(!hash_equals($wantVersion,$current))throw new PublicUpdateException('base_version_mismatch','Routine delta base version does not match the installed Public version.',409,['expected'=>$wantVersion,'actual'=>$current]);
        if(!hash_equals($wantTree,$tree))throw new PublicUpdateException('base_tree_mismatch','Installed Public tree does not match the delta baseline.',409,['expected'=>$wantTree,'actual'=>$tree]);
        $this->assertOrdinaryFoundationPreserved($s,(array)($m['files']??[]),(array)($m['deletes']??[]));
        // Prove the manifest target identity is the exact result of applying
        // changed/add/delete records to the live managed map before staging.
        $map=$this->managedFileMap($this->componentRoot);foreach((array)($m['deletes']??[]) as $rel){$this->assertMutable((string)$rel);unset($map[(string)$rel]);}foreach((array)($m['files']??[]) as $e){$rel=(string)$e['path'];if($rel===self::RECOVERY_SERVICE){if(($m['mode']??null)!=='unified-full-v1'||!isset($map[$rel]))throw new PublicUpdateException('recovery_owner_upgrade_contract','Recovery implementation must already exist in the exact full baseline.',409);}else $this->assertMutable($rel);$map[$rel]=(string)$e['sha256'];}$wantTarget=(string)(($m['target']??[])['managed_tree_sha256']??'');$sim=$this->treeDigest($map);if(!hash_equals($wantTarget,$sim))throw new PublicUpdateException('target_tree_contract_mismatch','Delta records do not produce the declared target identity.',422,['expected'=>$wantTarget,'simulated'=>$sim]);
    }

    private function extractPayload(string $zipPath,string $target,array $files,array $overrides=[]): void
    {
        $z=new ZipArchive();if($z->open($zipPath)!==true)throw new PublicUpdateException('invalid_zip','Invalid routine update ZIP.');
        try{foreach($files as $e){
            $rel=$this->safeRelative((string)$e['path']);$dst=$target.'/'.$rel;$this->mkdir(dirname($dst));
            if(isset($overrides[$rel])){
                $bytes=$overrides[$rel];if($rel!=='.htaccess'||!is_string($bytes)||strlen($bytes)!==(int)$e['size']||!hash_equals((string)$e['sha256'],hash('sha256',$bytes))||file_put_contents($dst,$bytes,LOCK_EX)!==strlen($bytes))throw new PublicUpdateException('host_handler_stage_mismatch','Composed host handler cannot be staged.',500);
            }else{
                $in=$z->getStream('payload/'.$rel);$out=fopen($dst,'wb');if(!is_resource($in)||!is_resource($out))throw new PublicUpdateException('extract_failed','Routine package extraction failed.',500);stream_copy_to_stream($in,$out);fclose($in);fclose($out);
            }
            @chmod($dst,(int)($e['mode']??420));
        }}finally{$z->close();}
    }

    private function applyDelta(string $payload,array $files,array $deletes,string $transactionId,array $temporaryPaths,bool $firstHop=false): void
    {
        $ordered=[];$deferred=[];
        $late=['index.php'=>true,'bootstrap.php'=>true,'src/Core/Bootstrap.php'=>true,'src/Update/RoutinePublicUpdateService.php'=>true];
        foreach($files as $e){$rel=$this->safeRelative((string)$e['path']);if(isset($late[$rel]))$deferred[]=$e;else $ordered[]=$e;}
        foreach(array_merge($ordered,$deferred) as $e){
            $rel=$this->safeRelative((string)$e['path']);$src=$payload.'/'.$rel;$dst=$this->componentRoot.'/'.$rel;
            $this->replaceFileWithRetry($src,$dst,(int)($e['mode']??420),'apply_replace',$rel,$transactionId,$this->requiredTemporaryPath($temporaryPaths,$rel,$transactionId));
            clearstatcache(true,$dst);
            if(!is_file($dst)||(int)filesize($dst)!==(int)$e['size']||!hash_equals((string)$e['sha256'],(string)hash_file('sha256',$dst)))throw new PublicUpdateException('apply_integrity_failed','Routine replacement failed post-write integrity verification.',500,['file'=>$rel,'phase'=>'apply_replace','transaction_id'=>$transactionId]);
            if($firstHop){$this->firstHopSyncFile($dst);$this->firstHopSyncDirectory(dirname($dst));}
        }
        foreach($deletes as $relRaw){$rel=$this->safeRelative((string)$relRaw);$dst=$this->componentRoot.'/'.$rel;if(is_file($dst)||is_link($dst)){$this->deleteFileWithRetry($dst,'apply_delete',$rel,$transactionId);if($firstHop)$this->firstHopSyncDirectory(dirname($dst));}}
        if(!$firstHop)$this->removeEmptyDirectories($this->componentRoot);
    }

    /**
     * Differential recovery point. Only pre-images of paths touched by this
     * delta are stored. Unmanaged/runtime/stable files are never snapshotted.
     */
    private function createRecoveryPoint(string $reason,string $actor,array $files=[],array $deletes=[],string $transactionId='',?array $firstHop=null,?string $originState=null,?array $foundation=null): array
    {
        $id=gmdate('Ymd-His').'-'.bin2hex(random_bytes(4));$dir=$this->root().'/recovery-points/'.$id;$this->mkdir($dir.'/payload');
        $paths=[];foreach($files as $e)$paths[$this->safeRelative((string)($e['path']??''))]=true;foreach($deletes as $rel)$paths[$this->safeRelative((string)$rel)]=true;ksort($paths,SORT_STRING);
        $entries=[];$temporaryPaths=[];
        try{
            $protectedScope=[];
            if($firstHop!==null&&($genesis=$this->firstHopGenesis($firstHop,$firstHop['package_sha256']))!==null){$rel='resources/update-trust-v1.json';if(!isset($paths[$rel]))throw new PublicUpdateException('first_hop_recovery_origin','Genesis absence proof missing.',409);$protectedScope[$rel]=['before'=>null,'after'=>$genesis['sha256']];}
            if($foundation!==null){
                // No generic allowlist: this is only an exact already verified
                // signed plan, under the same exclusive owner lease. The
                // recovery manifest is not itself authority to mutate.
                if($firstHop!==null||($foundation['format']??null)!=='sokna-foundation-private-stage-v1'||!is_string($originState)||!hash_equals($foundation['source_state_sha256'],hash('sha256',$originState))||($foundation['authority']['payload_verified']??false)!==true)throw new PublicUpdateException('foundation_recovery_unqualified','Signed recovery scope is invalid.',409);
                $plan=$foundation['plan'];[$managed,$protected]=$this->foundationInventory();$source=$managed+$protected;ksort($source,SORT_STRING);
                if($source!==$plan['source']||$deletes!==$plan['deletes']||array_values(array_filter($files,static fn(array $e):bool=>$e['path']!=='.htaccess'))!==$plan['files'])throw new PublicUpdateException('foundation_recovery_unqualified','Signed recovery source or delta differs.',409);
                $protectedScope=$plan['protected_changes'];
                foreach($protectedScope as $rel=>$pair)if(!isset($paths[$rel])||(!$this->stable($rel)&&!$this->recoveryOwner($rel))||($source[$rel]??null)!==$pair['before']||($plan['target'][$rel]??null)!==$pair['after'])throw new PublicUpdateException('foundation_recovery_unqualified','Signed protected pre-image differs.',409);
            }
            // Reserve every sibling replacement path in the durable recovery
            // manifest while the original tree is still untouched. The frozen
            // independent recovery owner already handles absent-before entries.
            foreach(array_keys($paths) as $rel){
                $tmp=$this->transactionTemporaryPath($rel,$transactionId);if($rel!==self::RECOVERY_SERVICE&&!isset($protectedScope[$rel]))$this->assertMutable($tmp);
                clearstatcache(true,$this->componentRoot.'/'.$tmp);
                if(isset($paths[$tmp])||in_array($tmp,$temporaryPaths,true)||@lstat($this->componentRoot.'/'.$tmp)!==false)
                    throw new PublicUpdateException('replacement_temp_collision','Recovery cannot reserve an absent replacement path.',409,['file'=>$rel]);
                $temporaryPaths[$rel]=$tmp;
            }
            foreach(array_keys($paths) as $rel){
                $src=$this->componentRoot.'/'.$rel;
                if(isset($protectedScope[$rel])){
                    $before=$protectedScope[$rel]['before'];clearstatcache(true,$src);
                    if($before===null?@lstat($src)!==false:!hash_equals($before,$this->firstHopExactHash($src,self::MAX_EXPANDED)))throw new PublicUpdateException('foundation_recovery_unqualified','Protected source changed before recovery copy.',409);
                }elseif($rel===self::RECOVERY_SERVICE||($firstHop!==null&&$rel==='recovery.php')){$st=@lstat($src);if($st===false||($st['mode']&0170000)!==0100000||$st['nlink']!==1||realpath($src)!==realpath($this->componentRoot).'/'.$rel)throw new PublicUpdateException('recovery_owner_upgrade_contract','Recovery implementation pre-image must be a single existing regular file.',409);}
                else $this->assertMutable($rel);
                if(is_file($src)){
                    $dst=$dir.'/payload/'.$rel;$this->copyFileWithRetry($src,$dst,'recovery_preimage',$rel,is_executable($src)?0755:0644,$transactionId);
                    clearstatcache(true,$dst);$hash=hash_file('sha256',$dst);if(!is_string($hash))throw new PublicUpdateException('recovery_hash_failed','Recovery pre-image hash could not be calculated.',500,['file'=>$rel,'transaction_id'=>$transactionId]);
                    $entries[]=['path'=>$rel,'existed'=>true,'size'=>(int)filesize($dst),'sha256'=>$hash,'mode'=>is_executable($src)?493:420];
                }else $entries[]=['path'=>$rel,'existed'=>false,'absent_before'=>true];
            }
            foreach($temporaryPaths as $tmp)$entries[]=['path'=>$tmp,'existed'=>false,'absent_before'=>true];
            $m=['temporary_paths'=>$temporaryPaths,'format'=>'sokna-public-routine-recovery-v3-differential','id'=>$id,'version'=>$this->currentVersion(),'managed_tree_sha256'=>$this->legacyRecoveryDigest(),'product_tree_sha256'=>$this->managedTreeDigest(),'managed_tree_policy'=>self::MANAGED_TREE_POLICY,'created_at'=>gmdate('c'),'reason'=>$reason,'actor_hint'=>substr($actor,0,120),'transaction_id'=>$transactionId,'entries'=>$entries];
            if($firstHop!==null){
                // The exact launcher is not part of the installed JX tree. This
                // exception is local to the authenticated private recovery point.
                $map=$this->managedFileMap($this->componentRoot);$legacy=$this->legacyRecoveryMap(true);
                if(($map['sokna-first-hop.php']??null)!==$firstHop['launcher_sha256']||($legacy['sokna-first-hop.php']??null)!==$firstHop['launcher_sha256']||!is_string($originState)||!hash_equals($firstHop['source_state_sha256'],hash('sha256',$originState)))throw new PublicUpdateException('first_hop_recovery_origin','First-hop recovery source changed.',409);
                unset($map['sokna-first-hop.php'],$legacy['sokna-first-hop.php']);
                $m['product_tree_sha256']=$this->treeDigest($map);$m['managed_tree_sha256']=$this->treeDigest($legacy);
                if(!hash_equals($firstHop['origin']['raw_tree_sha256'],$m['product_tree_sha256'])||!hash_equals($firstHop['origin']['raw_legacy_tree_sha256'],$m['managed_tree_sha256']))throw new PublicUpdateException('first_hop_recovery_origin','First-hop recovery source changed.',409);
                $m['first_hop_v1']=$firstHop;
                $this->firstHopWriteDurable($dir.'/origin-state.json',$originState);
            }
            if($foundation!==null){
                $m['foundation_v1']=$foundation;
                $this->firstHopWriteDurable($dir.'/origin-state.json',$originState);
                if(($foundation['authority']['operator_hash_verified']??false)===true){if(@lstat($this->componentRoot.'/resources/update-trust-v1.json')!==false)throw new PublicUpdateException('foundation_signature_required','Publisher trust appeared.',409);}
                else{$trust=$this->firstHopExactBytes($this->componentRoot.'/resources/update-trust-v1.json',65536);
                if(hash('sha256',$trust)!==($foundation['plan']['source']['resources/update-trust-v1.json']??null))throw new PublicUpdateException('foundation_recovery_unqualified','Original publisher trust changed.',409);
                $this->firstHopWriteDurable($dir.'/origin-trust.json',$trust);}
                [$managed,$protected]=$this->foundationInventory();$source=$managed+$protected;ksort($source,SORT_STRING);
                if($source!==$foundation['plan']['source'])throw new PublicUpdateException('foundation_recovery_unqualified','Source changed during recovery copy.',409);
                foreach($entries as $e)if($e['existed']&&($source[$e['path']]??null)!==$e['sha256'])throw new PublicUpdateException('foundation_recovery_unqualified','Copied pre-image differs from signed source.',409);
                $this->verifyDirectory($dir.'/payload',array_values(array_filter($entries,static fn(array $e):bool=>$e['existed'])));
            }
            $this->writeJson($dir.'/manifest.json',$m);
            if($firstHop!==null||$foundation!==null)$this->firstHopSyncRecovery($dir);
            return $m;
        }catch(Throwable $e){$this->removeTree($dir);if($e instanceof PublicUpdateException)throw $e;throw new PublicUpdateException('recovery_preflight_failed','Routine differential recovery preparation failed.',500,['transaction_id'=>$transactionId]);}
    }

    private function restoreRecoveryPoint(string $id,?array $firstHop=null): array
    {
        if(!preg_match('/^[0-9]{8}-[0-9]{6}-[a-f0-9]{8}$/D',$id))throw new PublicUpdateException('invalid_recovery_id','Routine recovery id is invalid.');
        $dir=$this->root().'/recovery-points/'.$id;$m=$this->readJson($dir.'/manifest.json');$format=(string)($m['format']??'');
        if(!in_array($format,['sokna-public-routine-recovery-v2','sokna-public-routine-recovery-v3-differential'],true))throw new PublicUpdateException('recovery_missing','Routine recovery point is invalid.',404);
        if($format!=='sokna-public-routine-recovery-v3-differential')throw new PublicUpdateException('recovery_policy_mismatch','Historical full recovery requires its original qualified owner.',409);
        if(isset($m['foundation_v1']))throw new PublicUpdateException('foundation_owner_required','Protected recovery requires its authenticated signed transaction owner.',409);
        if(isset($m['first_hop_v1'])&&($firstHop['binding']??null)!==$m['first_hop_v1'])throw new PublicUpdateException('first_hop_owner_required','First-hop recovery requires its authenticated transaction.',409);
        if($firstHop!==null){
            $ownerPaths=[];$rels=['recovery.php',self::RECOVERY_SERVICE];if($this->firstHopGenesis($m['first_hop_v1'],$m['first_hop_v1']['package_sha256'])!==null)$rels[]='resources/update-trust-v1.json';foreach($rels as $rel){$ownerPaths[$rel]=true;$ownerPaths[$this->transactionTemporaryPath($rel,$m['transaction_id'])]=true;}
        }else $ownerPaths=$this->recoveryOwnerPaths($m,$dir);
        $legacy=($m['managed_tree_policy']??null)===null&&($m['version']??null)===self::LEGACY_ORIGIN;
        $productWant=$legacy?self::LEGACY_PRODUCT_TREE:(string)($m['product_tree_sha256']??'');
        if((!$legacy&&($m['managed_tree_policy']??null)!==self::MANAGED_TREE_POLICY)||!preg_match('/^[a-f0-9]{64}$/D',$productWant)||!hash_equals($productWant,$this->simulateRecoveryProduct($m,$dir,$ownerPaths,$firstHop!==null)))throw new PublicUpdateException('recovery_policy_mismatch','Recovery does not prove its original product tree.',409);
        $recoveryVersion=(string)($m['version']??'');
        // One transition exception: the recovery point created while installing
        // the first stable recovery owner must be able to remove that owner if
        // H232 itself is rolled back. After H232 is committed, all later deltas
        // are forbidden from touching the owner.
        $stableOwnerTransitionRollback=$recoveryVersion==='3.0.0-g3.6-workspace.35be-updater-lifecycle-v2';
        $allowOwnerRemoval=$stableOwnerTransitionRollback;
        if($firstHop===null)$this->beginMaintenance($recoveryVersion!==''?$recoveryVersion:'recovery','routine-recovery');
        try{
            $temporaryPaths=$m['temporary_paths']??null;
            if($temporaryPaths!==null){
                if(!is_array($temporaryPaths))throw new PublicUpdateException('recovery_manifest_invalid','Invalid replacement path reservations.',409);
                $absent=[];foreach($m['entries'] as $entry)if(($entry['existed']??null)===false&&($entry['absent_before']??null)===true)$absent[$entry['path']]=true;
                foreach($m['entries'] as $entry)if(($entry['existed']??null)===true){
                    $tmp=$this->requiredTemporaryPath($temporaryPaths,$entry['path'],(string)$m['transaction_id']);
                    if(!isset($absent[$tmp]))throw new PublicUpdateException('recovery_manifest_invalid','Replacement absence proof missing.',409);
                }
            }
            foreach((array)($m['entries']??[]) as $e){
                if(!is_array($e))throw new PublicUpdateException('recovery_manifest_invalid','Differential recovery manifest is invalid.',500);
                $rel=$this->safeRelative((string)($e['path']??''));if(!isset($ownerPaths[$rel])&&(!$stableOwnerTransitionRollback||!$this->recoveryOwner($rel)))$this->assertMutable($rel);$dst=$this->componentRoot.'/'.$rel;
                if($firstHop!==null&&($rel==='.htaccess'||(($firstHop['already_source']??false)===true&&!in_array($rel,array_values($m['temporary_paths']),true))))continue;
                if((bool)($e['existed']??false)){
                    $src=$dir.'/payload/'.$rel;
                    if(!is_file($src)||(int)filesize($src)!==(int)($e['size']??-1)||!hash_equals((string)($e['sha256']??''),(string)hash_file('sha256',$src)))throw new PublicUpdateException('recovery_integrity_failed','Differential recovery pre-image failed integrity verification.',500,['file'=>$rel]);
                    $this->replaceFileWithRetry($src,$dst,(int)($e['mode']??420),'recovery_restore',$rel,(string)($m['transaction_id']??''),$temporaryPaths===null?null:$this->requiredTemporaryPath($temporaryPaths,$rel,(string)$m['transaction_id']));
                    if($firstHop!==null){$this->firstHopSyncFile($dst);$this->firstHopSyncDirectory(dirname($dst));}
                }elseif(is_file($dst)||is_link($dst)){$this->deleteFileWithRetry($dst,'recovery_remove_new',$rel,(string)($m['transaction_id']??''));if($firstHop!==null)$this->firstHopSyncDirectory(dirname($dst));}
            }
            if($firstHop!==null){
                if($this->firstHopGenesis($m['first_hop_v1'],$m['first_hop_v1']['package_sha256'])!==null&&@lstat($this->componentRoot.'/resources/update-trust-v1.json')!==false)throw new PublicUpdateException('first_hop_recovery_origin','Source publisher trust must be absent before reopening.',409);
                $map=$this->managedFileMap($this->componentRoot);unset($map['sokna-first-hop.php']);$old=$this->firstHopExactBytes($dir.'/payload/.htaccess',4096);$map['.htaccess']=hash('sha256',$old);
                if($this->treeDigest($map)!==$productWant)throw new PublicUpdateException('recovery_tree_mismatch','Source must be exact before reopening web rules.',409);
                $this->healthCheck();
                if($this->firstHopExactBytes($this->componentRoot.'/.htaccess',16384)!==$old){$tx=$m['transaction_id'];$this->replaceFileWithRetry($dir.'/payload/.htaccess',$this->componentRoot.'/.htaccess',0644,'recovery_restore','.htaccess',$tx,$this->requiredTemporaryPath($temporaryPaths,'.htaccess',$tx));$this->firstHopSyncDirectory($this->componentRoot);}
                $map=$this->managedFileMap($this->componentRoot);unset($map['sokna-first-hop.php']);$actual=$this->treeDigest($map);
            }else $actual=$this->managedTreeDigest();
            $want=$productWant;if($want!==''&&!hash_equals($want,$actual))throw new PublicUpdateException('recovery_tree_mismatch','Routine recovery tree identity mismatch.',500,['expected'=>$want,'actual'=>$actual]);
            $this->healthCheck($allowOwnerRemoval);
        }catch(Throwable $e){
            // Keep maintenance locked on failed recovery. Clearing the gate
            // here would expose a potentially mixed live tree.
            if($e instanceof PublicUpdateException)throw $e;throw new PublicUpdateException('recovery_failed','Routine Public recovery failed; maintenance remains locked.',500,['recovery_id'=>$id]);
        }
        $m['product_tree_sha256']=$productWant;return $m;
    }

    private function healthCheck(bool $allowPreStableRecoveryOwner=false): void
    {
        $required=['bootstrap.php','index.php','emergency.php','setup/index.php','setup/api.php','VERSION.txt'];
        if(!$allowPreStableRecoveryOwner){$required[]='recovery.php';$required[]='src/Recovery/StableRecoveryService.php';}
        foreach($required as $rel)if(!is_file($this->componentRoot.'/'.$rel))throw new PublicUpdateException('health_failed','Critical Public file is missing.',500,['file'=>$rel]);
        if(is_callable($this->health)&&!(bool)($this->health)())throw new PublicUpdateException('health_failed','Public internal health callback failed.',500);
    }

    private function labBackupContext(array $journal,array $stage): array
    {
        $tx=(string)($journal['transaction_id']??'');$id=(string)($journal['recovery_id']??'');
        if(!preg_match('/^[0-9]{8}-[0-9]{6}-[a-f0-9]{8}$/D',$id))throw new \RuntimeException('lab_backup_invalid_origin');
        $origin=$this->readJson($this->root().'/recovery-points/'.$id.'/manifest.json');
        $v=(string)($journal['version']??'');$h=(string)($stage['package_sha256']??'');
        if(($origin['transaction_id']??null)!==$tx||($origin['version']??null)!==($journal['previous_version']??null)
            ||($origin['id']??null)!==$id||($stage['version']??null)!==$v
            ||!preg_match('/^[a-f0-9]{64}$/D',$h))throw new \RuntimeException('lab_backup_invalid_binding');
        $file=$this->resolveStageDir($v,$h).'/package.zip';
        if(!is_file($file)||is_link($file)||!hash_equals($h,(string)hash_file('sha256',$file)))throw new \RuntimeException('lab_backup_changed_stage');
        return ['transaction_id'=>$tx,'source_version'=>(string)$origin['version'],'target_version'=>$v,
            'source_tree'=>(string)($origin['product_tree_sha256']??''),'target_tree'=>(string)($journal['target_tree_sha256']??''),
            'package_sha256'=>$h,'file_recovery_id'=>$id]+(($journal['restore_proof_required']??false)===true?['restore_proof_required'=>true]:[]);
    }

    private function labOwnedMarker(string $tx): bool
    {
        if(!preg_match('/\A[0-9]{8}-[0-9]{6}-[a-f0-9]{10}\z/',$tx))
            throw new \RuntimeException('lab_backup_marker_invalid');
        $path=$this->maintenanceLockPath();clearstatcache(true,$path);$meta=@lstat($path);
        if(!$meta)return false;
        if(($meta['mode']&0170000)!==0100000||$meta['size']>4096)throw new \RuntimeException('lab_backup_marker_invalid');
        $handle=@fopen($path,'rb');if(!$handle)throw new \RuntimeException('lab_backup_marker_invalid');
        try {
            $st=fstat($handle);$raw=stream_get_contents($handle,4097);
            if(!$st||$st['dev']!==$meta['dev']||$st['ino']!==$meta['ino']||!is_string($raw)||strlen($raw)>4096)
                throw new \RuntimeException('lab_backup_marker_invalid');
        } finally {fclose($handle);}
        $marker=json_decode($raw,true);
        if(!is_array($marker)||($marker['format']??null)!=='sokna-public-update-lock-v2'||($marker['transaction_id']??null)!==$tx)
            throw new \RuntimeException('lab_backup_marker_foreign');
        return true;
    }

    private function reconcileLabPreapply(string $actor): void
    {
        if($this->labDrain===null||$this->migrationPending===null)throw new \RuntimeException('lab_backup_reconciliation_unavailable');
        $s=$this->state();$tx=(string)($s['activation_journal']['transaction_id']??'');
        $hasMarker=$this->labOwnedMarker($tx);
        $finish=function()use($tx,$hasMarker,$actor):void{
            $now=$this->state();$j=(array)$now['activation_journal'];
            if(($j['phase']??null)!=='db_backup_prepare'||($j['transaction_id']??null)!==$tx||($j['lab_db_backup_required']??null)!==true
                ||$now['pending_verification']!==null||$now['db_forward_fence']!==null)
                throw new \RuntimeException('lab_backup_not_preapply');
            $ctx=$this->labBackupContext($j,(array)$now['staged']);
            if($this->currentVersion()!==$ctx['source_version']||!hash_equals($ctx['source_tree'],$this->managedTreeDigest())
                ||!hash_equals((string)($now['active_managed_tree_sha256']??''),$this->legacyRecoveryDigest())
                ||($this->migrationPending)()!==[]||$this->labOwnedMarker($tx)!==$hasMarker)
                throw new \RuntimeException('lab_backup_source_reconciliation_failed');
            // Only authenticated, operation-owned shadow objects may be cleaned
            // before releasing the writer fence. No live-table or archive mutation.
            if(($j['restore_proof_required']??false)===true){if($this->labAbortRestore===null)throw new \RuntimeException('restore_reconciliation_unavailable');($this->labAbortRestore)($ctx,$hasMarker);}
            // If interrupted after clearing our marker, the same source proof is still required.
            if($hasMarker)$this->clearMaintenance();
            $now['activation_journal']=null;
            $this->event($now,'db_backup_preapply_aborted',$ctx['target_version'],$actor,['transaction_id'=>$tx]);
            $this->save($now);
        };
        if($hasMarker)($this->labDrain)($tx,$finish);else $finish();
    }

    private function beginMaintenance(string $version,string $actor,?string $transaction=null): void
    {
        $this->writeJson($this->maintenanceLockPath(),['format'=>'sokna-public-update-lock-v2','version'=>$version,'actor_hint'=>substr($actor,0,120),'started_at'=>gmdate('c')]+($transaction===null?[]:['transaction_id'=>$transaction]));
    }
    private function clearMaintenance(): void
    {
        $path=$this->maintenanceLockPath();$attempts=4;
        for($i=1;$i<=$attempts;$i++){
            if(!is_file($path)&&!is_link($path))return;
            if(@unlink($path))return;
            if($i<$attempts)usleep(75000*$i);
        }
        throw new PublicUpdateException('maintenance_clear_failed','Routine maintenance lock could not be cleared.',500,$this->ioContext('maintenance_clear','activation.lock',$path,'','',$attempts));
    }

    /** @return array<string,string> */
    private function managedFileMap(string $root): array
    {
        $out=[];if(!is_dir($root))return $out;$prefixLen=strlen(rtrim($root,'/\\'))+1;$it=new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root,\FilesystemIterator::SKIP_DOTS));
        foreach($it as $f)if($f->isFile()){$rel=str_replace('\\','/',substr($f->getPathname(),$prefixLen));if($this->stable($rel)||$this->runtimeExcluded($rel)||$this->sourceExcluded($rel))continue;$out[$this->safeRelative($rel)]=(string)hash_file('sha256',$f->getPathname());}
        ksort($out,SORT_STRING);return $out;
    }
    private function legacyRecoveryMap(bool $includePreservedRuntime=false): array
    {
        $root=rtrim($this->componentRoot,'/\\');$map=$this->managedFileMap($root);
        if($includePreservedRuntime){
            $present=0;
            foreach(self::PRESERVED_RUNTIME_FILES as $rel){
                $p=$root.'/'.$rel;clearstatcache(true,$p);
                if(is_link($p))throw new PublicUpdateException('legacy_runtime_alias','Preserved runtime resource is not a regular file.',409);
                if(!file_exists($p))continue;
                if(!is_file($p)||realpath($p)!==$p)throw new PublicUpdateException('legacy_runtime_alias','Preserved runtime resource is not a regular file.',409);
                $map[$rel]=(string)hash_file('sha256',$p);$present++;
            }
            if($present!==0&&$present!==count(self::PRESERVED_RUNTIME_FILES))throw new PublicUpdateException('legacy_runtime_inventory_mismatch','Preserved runtime resource inventory is incomplete.',409);
        }
        foreach(new \FilesystemIterator($root,\FilesystemIterator::SKIP_DOTS) as $f){
            $rel=$f->getFilename();if(!in_array(strtolower($rel),['config.php','install.lock','php.ini','.user.ini'],true)||in_array($rel,['config.php','install.lock'],true))continue;
            if($f->isLink()||!$f->isFile())throw new PublicUpdateException('legacy_runtime_alias','Runtime file is not a regular file.',409);
            $map[$rel]=(string)hash_file('sha256',$f->getPathname());
        }
        ksort($map,SORT_STRING);return $map;
    }

    private function legacyRecoveryDigest(): string{return $this->treeDigest($this->legacyRecoveryMap(true));}

    private function treeDigest(array $map): string{$h=hash_init('sha256');ksort($map,SORT_STRING);foreach($map as $rel=>$digest){hash_update($h,(string)$rel);hash_update($h,"\0");hash_update($h,(string)$digest);hash_update($h,"\n");}return hash_final($h);}

    /** @deprecated Legacy utility retained for old recovery compatibility tests. */
    private function copyMutableTree(string $src,string $dst): void
    {
        $this->removeTree($dst);$this->mkdir($dst);$map=$this->managedFileMap($src);foreach(array_keys($map) as $rel){$from=$src.'/'.$rel;$to=$dst.'/'.$rel;$this->copyFileWithRetry($from,$to,'legacy_recovery_copy',$rel,is_executable($from)?0755:0644);}
    }

    private function stageDir(string $version,string $hash): string
    {
        if(!preg_match('/^[a-f0-9]{64}$/D',$hash))throw new PublicUpdateException('invalid_package_hash','Routine package SHA256 is invalid.',422);
        return $this->root().'/staged/'.$version.'/'.$hash;
    }

    private function resolveStageDir(string $version,string $hash): string
    {
        if($hash!==''){
            $v2=$this->stageDir($version,$hash);if(is_dir($v2))return $v2;
        }
        $legacy=$this->root().'/staged/'.$version;if(is_file($legacy.'/manifest.json'))return $legacy;
        throw new PublicUpdateException('staged_package_missing','Staged routine package storage is missing.',409,['version'=>$version,'package_sha256'=>$hash]);
    }

    private function ioContext(string $phase,string $rel,string $src='',string $dst='',string $transactionId='',int $attempts=0): array
    {
        $last=error_get_last();return ['phase'=>$phase,'file'=>$rel,'source'=>$src,'destination'=>$dst,'transaction_id'=>$transactionId,'attempts'=>$attempts,'php_error'=>is_array($last)?(string)($last['message']??''):''];
    }

    private function copyFileWithRetry(string $src,string $dst,string $phase,string $rel,int $mode=0644,string $transactionId=''): void
    {
        $this->mkdir(dirname($dst));$attempts=4;
        for($i=1;$i<=$attempts;$i++){
            clearstatcache(true,$src);clearstatcache(true,$dst);
            if(is_file($src)&&@copy($src,$dst)){@chmod($dst,$mode);return;}
            if($i<$attempts)usleep(75000*$i);
        }
        throw new PublicUpdateException('copy_failed','Routine lifecycle file copy failed.',500,$this->ioContext($phase,$rel,$src,$dst,$transactionId,$attempts));
    }

    private function renameWithRetry(string $src,string $dst,string $phase,string $rel,string $transactionId=''): void
    {
        $this->mkdir(dirname($dst));$attempts=4;
        for($i=1;$i<=$attempts;$i++){
            if(@rename($src,$dst))return;
            if($i<$attempts)usleep(75000*$i);
        }
        throw new PublicUpdateException('atomic_replace_failed','Routine lifecycle atomic rename failed.',500,$this->ioContext($phase,$rel,$src,$dst,$transactionId,$attempts));
    }

    private function transactionTemporaryPath(string $rel,string $tx): string
    {
        if(!preg_match('/\A[0-9]{8}-[0-9]{6}-[a-f0-9]{10}\z/D',$tx))throw new PublicUpdateException('replacement_transaction_invalid','Replacement requires its durable transaction.',409);
        return $this->safeRelative($rel.'.sokna-v2-'.substr(hash('sha256',$tx."\0".$rel),0,24));
    }

    private function requiredTemporaryPath(array $reservations,string $rel,string $tx): string
    {
        $expected=$this->transactionTemporaryPath($rel,$tx);
        if(($reservations[$rel]??null)!==$expected)throw new PublicUpdateException('recovery_manifest_invalid','Replacement path reservation is missing or invalid.',409,['file'=>$rel]);
        if($rel!==self::RECOVERY_SERVICE)$this->assertMutable($expected);return $expected;
    }

    /** Never allow a same-second atomic rename to retain an earlier opcode
     * identity. This is intentionally per-file, not a global cache reset. */
    private function cachedCodePath(string $path):bool
    {
        if(PHP_SAPI==='cli'||PHP_SAPI==='phpdbg'||!preg_match('/\.(?:php[0-9]*|phtml)$/iD',$path))return false;
        if(!class_exists(PublicUpdatePreflight::class,false))require_once $this->componentRoot.'/src/Update/PublicUpdatePreflight.php';
        $policy=PublicUpdatePreflight::codeCachePolicy();
        if(!$policy['qualified'])throw new PublicUpdateException('public_code_cache_unqualified','PHP code cache is not qualified for atomic update.',409);
        return !$policy['opcache_disabled'];
    }
    private function prepareCachedCodeReplacement(string $tmp,string $dst):bool
    {
        if(!$this->cachedCodePath($dst))return false;
        clearstatcache(true,$dst);$old=@lstat($dst);$now=time();
        if($old!==false&&(($old['mode']&0170000)!==0100000||$old['nlink']!==1||$old['mtime']>$now+120||!@opcache_invalidate($dst,true)))throw new PublicUpdateException('public_code_cache_unqualified','Previous PHP code could not be invalidated.',409);
        $stamp=max($now,$old===false?$now:$old['mtime']+1);
        if(!@touch($tmp,$stamp))throw new PublicUpdateException('public_code_cache_unqualified','Replacement PHP timestamp could not be made distinct.',409);
        clearstatcache(true,$tmp);
        if(@filemtime($tmp)!==$stamp)throw new PublicUpdateException('public_code_cache_unqualified','Replacement PHP timestamp could not be verified.',409);
        $this->firstHopSyncFile($tmp);return true;
    }
    private function verifyCachedCodeReplacement(string $dst,bool $active):void
    {
        clearstatcache(true,$dst);
        if($active&&!@opcache_invalidate($dst,true))throw new PublicUpdateException('public_code_cache_unqualified','Replacement PHP code cache could not be invalidated.',409);
    }

    private function prepareHostRuleReplacement(string $tmp,string $dst):void
    {
        if(PHP_SAPI!=='litespeed'||$dst!==$this->componentRoot.'/.htaccess')return;
        clearstatcache(true,$dst);$old=@lstat($dst);$now=time();
        if($old!==false&&(($old['mode']&0170000)!==0100000||$old['nlink']!==1||$old['mtime']>$now+120))throw new PublicUpdateException('first_hop_fence_unqualified','Previous host rules timestamp is not qualified.',409);
        $stamp=max($now,$old===false?$now:$old['mtime']+1);
        if(!@touch($tmp,$stamp))throw new PublicUpdateException('first_hop_fence_unqualified','Replacement host rules timestamp could not be made distinct.',409);
        clearstatcache(true,$tmp);if(@filemtime($tmp)!==$stamp)throw new PublicUpdateException('first_hop_fence_unqualified','Replacement host rules timestamp could not be verified.',409);
        $this->firstHopSyncFile($tmp);
    }

    private function replaceFileWithRetry(string $src,string $dst,int $mode,string $phase,string $rel,string $transactionId='',?string $reservedRel=null): void
    {
        $this->mkdirPublic(dirname($dst));
        // Historical recovery manifests retain their original contract; new
        // activations cannot take this fallback (applyDelta requires a reservation).
        if($reservedRel===null){
            $tmp=$dst.'.sokna-v2-'.bin2hex(random_bytes(4));
            try{$this->copyFileWithRetry($src,$tmp,$phase.'_prepare',$rel,$mode===493?0755:0644,$transactionId);$this->prepareHostRuleReplacement($tmp,$dst);$cache=$this->prepareCachedCodeReplacement($tmp,$dst);$this->renameWithRetry($tmp,$dst,$phase,$rel,$transactionId);@chmod($dst,$mode===493?0755:0644);$this->verifyCachedCodeReplacement($dst,$cache);}
            catch(Throwable $e){@unlink($tmp);throw $e;}return;
        }
        if($reservedRel!==$this->transactionTemporaryPath($rel,$transactionId))throw new PublicUpdateException('recovery_manifest_invalid','Replacement reservation does not match the transaction.',409);
        $tmp=$this->componentRoot.'/'.$reservedRel;$created=false;
        try{
            clearstatcache(true,$tmp);$st=@lstat($tmp);
            if($st!==false){
                // Only an authenticated recovery path with absence evidence may
                // remove a previous interrupted copy. No wildcard cleanup.
                if($phase!=='recovery_restore'||($st['mode']&0170000)!==0100000||$st['nlink']!==1)throw new PublicUpdateException('replacement_temp_collision','Unexpected replacement path; maintenance remains fenced.',409,['file'=>$rel]);
                $this->deleteFileWithRetry($tmp,'recovery_reserved_temp_remove',$rel,$transactionId);
            }
            $size=filesize($src);$copied=false;
            for($i=1;$i<=4;$i++){
                $in=@fopen($src,'rb');if(!is_resource($in))throw new PublicUpdateException('copy_failed','Replacement source cannot be opened.',500,['file'=>$rel]);
                $out=@fopen($tmp,'xb');if(!is_resource($out)){fclose($in);throw new PublicUpdateException('replacement_temp_collision','Exclusive replacement path creation failed.',409,['file'=>$rel]);}
                $created=true;
                try{$n=stream_copy_to_stream($in,$out);$flushed=fflush($out);$copied=$size!==false&&$n===$size&&$flushed&&(!function_exists('fsync')||fsync($out));}
                finally{fclose($in);fclose($out);}
                if($copied)break;
                $this->deleteFileWithRetry($tmp,$phase.'_prepare_cleanup',$rel,$transactionId);$created=false;if($i<4)usleep(75000*$i);
            }
            if(!$copied)throw new PublicUpdateException('copy_failed','Reserved replacement copy failed.',500,['file'=>$rel]);
            @chmod($tmp,$mode===493?0755:0644);$this->prepareHostRuleReplacement($tmp,$dst);$cache=$this->prepareCachedCodeReplacement($tmp,$dst);$this->renameWithRetry($tmp,$dst,$phase,$rel,$transactionId);$created=false;@chmod($dst,$mode===493?0755:0644);$this->verifyCachedCodeReplacement($dst,$cache);
        }catch(Throwable $e){if($created)@unlink($tmp);throw $e;}
    }

    private function deleteFileWithRetry(string $path,string $phase,string $rel,string $transactionId=''): void
    {
        $attempts=4;
        for($i=1;$i<=$attempts;$i++){
            if(!file_exists($path)&&!is_link($path))return;
            if($this->cachedCodePath($path)&&!@opcache_invalidate($path,true))throw new PublicUpdateException('public_code_cache_unqualified','PHP code could not be invalidated before deletion.',409);
            if(@unlink($path)){clearstatcache(true,$path);return;}
            if($i<$attempts)usleep(75000*$i);
        }
        throw new PublicUpdateException('delete_failed','Routine lifecycle file delete failed.',500,$this->ioContext($phase,$rel,$path,'',$transactionId,$attempts));
    }

    private function pruneLifecycle(string $keepRecoveryId=''): void
    {
        // Keep a bounded recent recovery history. The current LKG is always kept.
        $rdir=$this->root().'/recovery-points';if(is_dir($rdir)){
            $dirs=array_values(array_filter(glob($rdir.'/*')?:[],'is_dir'));usort($dirs,fn($a,$b)=>(@filemtime($b)?:0)<=> (@filemtime($a)?:0));
            $kept=0;foreach($dirs as $dir){$id=basename($dir);if($id===$keepRecoveryId){$kept++;continue;}if($kept<3){$kept++;continue;}$this->removeTree($dir);}
        }
        // Stage is content-addressed; retain only a small bounded diagnostic history.
        $sroot=$this->root().'/staged';if(is_dir($sroot)){
            $leaves=[];$it=new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($sroot,\FilesystemIterator::SKIP_DOTS),\RecursiveIteratorIterator::SELF_FIRST);
            foreach($it as $f)if($f->isDir()&&is_file($f->getPathname().'/package.json'))$leaves[]=$f->getPathname();
            usort($leaves,fn($a,$b)=>(@filemtime($b)?:0)<=> (@filemtime($a)?:0));
            // Preserve a matching full stage for the currently committed raw identity,
            // even if its mtime predates several abandoned candidate stages.
            $active=$this->state();$keep=null;
            foreach($leaves as $dir){$m=$this->readJson($dir.'/manifest.json');if(($m['version']??null)===($active['active_version']??null)&&((($m['mode']??null)==='unified-full-v1'&&($m['target']['managed_tree_sha256']??null)===($active['active_product_tree_sha256']??null))||(isset($m['foundation_transition_v1'])&&basename($dir)===($active['active_foundation_package_sha256']??null)&&(($m['target_managed_tree_sha256']??null)===($active['active_product_tree_sha256']??null)||(($m['foundation_transition_v1']['authority_mode']??null)==='operator_hash_v1'&&($this->readJson($dir.'/package.json')['authority']['target_raw_tree_sha256']??null)===($active['active_product_tree_sha256']??null)))))){$keep=$dir;break;}}
            $recent=array_slice($leaves,0,5);if($keep!==null&&!in_array($keep,$recent,true)){$recent[4]=$keep;}
            foreach($leaves as $dir)if(!in_array($dir,$recent,true))$this->removeTree($dir);
        }
    }
    private function hashTree(string $root): array{$out=[];if(!is_dir($root))return $out;$prefixLen=strlen(rtrim($root,'/\\'))+1;$it=new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root,\FilesystemIterator::SKIP_DOTS));foreach($it as $f)if($f->isFile()){$rel=str_replace('\\','/',substr($f->getPathname(),$prefixLen));$out[]=['path'=>$rel,'size'=>$f->getSize(),'sha256'=>hash_file('sha256',$f->getPathname())];}usort($out,fn($a,$b)=>strcmp($a['path'],$b['path']));return $out;}
    private function verifyDirectory(string $root,array $files): void{$expected=[];foreach($files as $e){$rel=$this->safeRelative((string)$e['path']);$expected[$rel]=true;$p=$root.'/'.$rel;if(!is_file($p)||(int)filesize($p)!==(int)$e['size']||!hash_equals(strtolower((string)$e['sha256']),strtolower((string)hash_file('sha256',$p))))throw new PublicUpdateException('staged_integrity_failed','Routine staged file integrity failed.',422,['file'=>$rel]);}$actual=[];if(is_dir($root)){$prefixLen=strlen(rtrim($root,'/\\'))+1;$it=new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root,\FilesystemIterator::SKIP_DOTS));foreach($it as $f)if($f->isFile())$actual[str_replace('\\','/',substr($f->getPathname(),$prefixLen))]=true;}if(count($actual)!==count($expected)||array_diff_key($actual,$expected)||array_diff_key($expected,$actual))throw new PublicUpdateException('payload_set_mismatch','Routine staged file set changed.',422);}

    private function cleanupUploads(): void{$dir=$this->root().'/incoming';if(!is_dir($dir))return;$cut=time()-86400;foreach(glob($dir.'/*.json')?:[] as $meta){if((int)@filemtime($meta)>=$cut)continue;$id=basename($meta,'.json');@unlink($meta);@unlink($dir.'/'.$id.'.part');}}
    private function uploadMeta(string $id): string{return $this->root().'/incoming/'.$id.'.json';}
    private function uploadPart(string $id): string{return $this->root().'/incoming/'.$id.'.part';}
    private function safeUploadId(string $id): string{$id=strtolower(trim($id));if(!preg_match('/^[a-f0-9]{64}$/D',$id))throw new PublicUpdateException('invalid_upload_id','Routine upload id is invalid.',422);return $id;}

    private function runtimeExcluded(string $rel): bool{return in_array(strtolower($rel),['config.php','install.lock','php.ini','.user.ini'],true)||str_starts_with($rel,'storage/');}
    private function sourceExcluded(string $rel): bool{return in_array($rel,['README.md','manifest.json'],true)||str_starts_with($rel,'Q3_P1_')||str_starts_with($rel,'tools/');}
    private function stable(string $rel): bool{foreach(self::STABLE_PREFIXES as $p)if($rel===$p||(str_ends_with($p,'/')&&str_starts_with($rel,$p)))return true;return false;}
    private function recoveryOwner(string $rel): bool{foreach(self::RECOVERY_OWNER_PREFIXES as $p)if($rel===$p||(str_ends_with($p,'/')&&str_starts_with($rel,$p)))return true;return false;}
    private function assertMutable(string $rel): void{if($this->stable($rel)||$this->recoveryOwner($rel)||$this->runtimeExcluded($rel)||$this->sourceExcluded($rel))throw new PublicUpdateException('stable_path_forbidden','Routine delta may not replace stable recovery/emergency/runtime/source-only paths.',422,['path'=>$rel]);}

    /** This exception is limited to the exact legacy transaction that installed this code.
     * It never adopts a disk tree on its own and never rewrites the old journal on read. */
    private function legacyTransition(array $s): array
    {
        $p=$s['pending_verification']??null;$j=$s['activation_journal']??null;$st=$s['staged']??null;
        if(($s['active_version']??'')!==self::LEGACY_ORIGIN||!is_array($p)||!is_array($j)||!is_array($st)||($s['db_forward_fence']??null)!==null||($j['phase']??null)!=='pending_external_verification'||($p['previous_version']??null)!==self::LEGACY_ORIGIN||($p['version']??null)!==$this->currentVersion()||!is_file($this->maintenanceLockPath()))throw new PublicUpdateException('legacy_bridge_transaction_invalid','Exact legacy activation evidence required.',409);
        foreach(['transaction_id','recovery_id','previous_version','version','target_tree_sha256'] as $k)if(!is_string($p[$k]??null)||($j[$k]??null)!==$p[$k])throw new PublicUpdateException('legacy_bridge_transaction_invalid','Legacy transaction identity disagrees.',409);
        if(($st['version']??null)!==$p['version']||($st['target_tree_sha256']??null)!==$p['target_tree_sha256']||($st['base_version']??null)!==self::LEGACY_ORIGIN||($st['strict_multibaseline_v1']??null)!==false||($p['strict_multibaseline_v1']??null)!==false)throw new PublicUpdateException('legacy_bridge_transaction_invalid','Legacy stage identity disagrees.',409);
        $dir=$this->resolveStageDir($p['version'],(string)($st['package_sha256']??''));$m=$this->readJson($dir.'/manifest.json');$prov=$m['provenance']['legacy_bridge_v1']??null;
        if(!is_array($prov)||($prov['base_product_tree_sha256']??null)!==self::LEGACY_PRODUCT_TREE||!preg_match('/^[a-f0-9]{64}$/D',(string)($prov['input_sha256']??''))||($m['format']??null)!==self::FORMAT||($m['version']??null)!==$p['version']||($m['base']['version']??null)!==self::LEGACY_ORIGIN||($m['base']['managed_tree_sha256']??null)!==($st['base_tree_sha256']??null)||($m['target']['managed_tree_sha256']??null)!==$p['target_tree_sha256']||!hash_equals($p['target_tree_sha256'],$this->legacyRecoveryDigest())||!hash_equals((string)($prov['target_product_tree_sha256']??''),$this->managedTreeDigest()))throw new PublicUpdateException('legacy_bridge_target_invalid','Legacy target cannot be proven.',409);
        if(!preg_match('/^[0-9]{8}-[0-9]{6}-[a-f0-9]{8}$/D',$p['recovery_id'])||!hash_equals((string)$st['package_sha256'],(string)@hash_file('sha256',$dir.'/package.zip')))throw new PublicUpdateException('legacy_bridge_package_invalid','Legacy staged package identity changed.',409);
        // Match private manifest to the immutable uploaded ZIP and its payload; no publisher signature transformation.
        $z=new ZipArchive();if($z->open($dir.'/package.zip')!==true)throw new PublicUpdateException('legacy_bridge_package_invalid','Legacy staged ZIP unreadable.',409);
        try{$raw=$z->getFromName('manifest.json');if(!is_string($raw)||json_decode($raw,true,64,JSON_THROW_ON_ERROR)!==$m)throw new PublicUpdateException('legacy_bridge_package_invalid','Legacy manifest changed.',409);}finally{$z->close();}
        $this->verifyDirectory($dir.'/payload',(array)($m['files']??[]));
        foreach((array)($m['files']??[]) as $e){$rel=$this->safeRelative((string)($e['path']??''));$this->assertMutable($rel);if(str_starts_with($rel,'database/migrations/'))throw new PublicUpdateException('legacy_bridge_schema_change','Legacy bridge must be code-only.',409);}
        foreach((array)($m['deletes']??[]) as $rel){$this->assertMutable($this->safeRelative((string)$rel));if(str_starts_with($rel,'database/migrations/'))throw new PublicUpdateException('legacy_bridge_schema_change','Legacy bridge must be code-only.',409);}
        foreach(['emergency.php'=>'b41a7deae19becca160586401a0c4bc33150c43f811d838c5973249bbeb2c6ce','recovery.php'=>'74dbcc511f1e7c05925a0c472d0de57276d325b12e4d55b6d0a053005bf84da8','src/Emergency/EmergencyAccessService.php'=>'65f5c6fc92f17a5baba3965a69c7f8f2cdabfc5f0d2467240889cc48c8d5a9bb','src/Emergency/PairingSecretStore.php'=>'f80ae57516b365780d9830310b2921a690f7f243c97863372934272fad4f5482','src/Emergency/PublicTakeoverService.php'=>'948ac3beb554f5309950164eca5390342ad21681f9aa68631d7b31f0debcab45','src/Emergency/PublicUpdateException.php'=>'220d3808bcd2685beb27a9d520671b97f959256dc1cbbb10616383086952c306','src/Emergency/PublicUpdateService.php'=>'352f1d68c9c5627946afdd22382d5f5c8fe272524112b9642d96afe281e7d773','src/Recovery/StableRecoveryService.php'=>'e66fe64fa09c8f6c766153714427be97284b95c025a8f0281bfe725a61ec6507'] as $rel=>$h){if(!is_file($this->componentRoot.'/'.$rel)||is_link($this->componentRoot.'/'.$rel)||!hash_equals($h,(string)hash_file('sha256',$this->componentRoot.'/'.$rel)))throw new PublicUpdateException('legacy_bridge_owner_drift','Protected owner differs from exact 35jo.',409,['path'=>$rel]);}
        $rec=$this->root().'/recovery-points/'.$p['recovery_id'];$rm=$this->readJson($rec.'/manifest.json');
        if(($rm['format']??null)!=='sokna-public-routine-recovery-v3-differential'||($rm['id']??null)!==$p['recovery_id']||($rm['transaction_id']??null)!==$p['transaction_id']||($rm['version']??null)!==self::LEGACY_ORIGIN||($rm['managed_tree_sha256']??null)!==($st['base_tree_sha256']??null)||!is_array($rm['entries']??null))throw new PublicUpdateException('legacy_bridge_recovery_invalid','Exact legacy recovery evidence is required.',409);
        $sim=$this->simulateRecoveryProduct($rm,$rec);if(!hash_equals(self::LEGACY_PRODUCT_TREE,$sim))throw new PublicUpdateException('legacy_bridge_origin_drift','Recovery does not prove the exact legacy product.',409);
        $s['active_product_tree_sha256']=self::LEGACY_PRODUCT_TREE;return $s;
    }

    private function recoveryServiceChanges(array $files): bool
    {
        foreach($files as $e)if(($e['path']??null)===self::RECOVERY_SERVICE)return true;
        return false;
    }

    /** The only protected implementation allowed in a recovery point is the
     * existing service plus its reserved sibling, for this pinned open journal. */
    private function recoveryOwnerPaths(array $m,string $dir): array
    {
        if(!$this->recoveryServiceChanges((array)($m['entries']??[])))return [];
        $s=$this->state();$j=$s['activation_journal']??[];$tx=(string)($m['transaction_id']??'');$rel=self::RECOVERY_SERVICE;$tmp=$this->transactionTemporaryPath($rel,$tx);
        $pin=$j['recovery_owner_manifest_sha256']??null;
        if(!is_string($pin)||!preg_match('/^[a-f0-9]{64}$/D',$pin)||!hash_equals($pin,(string)hash_file('sha256',$dir.'/manifest.json'))||($j['transaction_id']??null)!==$tx||($j['recovery_id']??null)!==($m['id']??null)||($s['active_version']??null)!==($m['version']??null)||($s['active_product_tree_sha256']??null)!==($m['product_tree_sha256']??null)||!in_array($j['phase']??null,['apply','health','rollback_failed','pending_external_verification'],true)||($m['temporary_paths'][$rel]??null)!==$tmp)throw new PublicUpdateException('recovery_owner_transaction_required','Recovery implementation rollback requires the pinned open transaction.',409);
        $entries=array_column($m['entries'],null,'path');if(($entries[$rel]['existed']??null)!==true||($entries[$tmp]['existed']??null)!==false||($entries[$tmp]['absent_before']??null)!==true)throw new PublicUpdateException('recovery_manifest_invalid','Recovery implementation pre-image and reservation are required.',409);
        $root=realpath($this->componentRoot);$private=realpath($dir.'/payload');
        foreach([[$root,$rel,false],[$root,$tmp,false],[$private,$rel,true]] as [$base,$path,$required]){
            $full=$base.'/'.$path;$st=@lstat($full);
            if($base===false||realpath(dirname($full))!==dirname($full)||($st===false&&$required)||($st!==false&&(($st['mode']&0170000)!==0100000||$st['nlink']!==1||realpath($full)!==$full)))throw new PublicUpdateException('recovery_owner_path_unsafe','Recovery implementation or reserved path is unsafe.',409);
        }
        return [$rel=>true,$tmp=>true];
    }

    private function simulateRecoveryProduct(array $m,string $dir,array $ownerPaths=[],bool $omitFirstHop=false): string
    {
        $map=$this->managedFileMap($this->componentRoot);if($omitFirstHop)unset($map['sokna-first-hop.php']);$seen=[];
        foreach((array)($m['entries']??[]) as $e){
            if(!is_array($e)||!is_string($e['path']??null)||!is_bool($e['existed']??null))throw new PublicUpdateException('recovery_manifest_invalid','Invalid recovery entry.',409);
            $rel=$this->safeRelative($e['path']);if(!isset($ownerPaths[$rel]))$this->assertMutable($rel);if($rel!==$e['path']||isset($seen[$rel]))throw new PublicUpdateException('recovery_manifest_invalid','Duplicate recovery path.',409);$seen[$rel]=true;
            if($e['existed']){$src=$dir.'/payload/'.$rel;$h=$e['sha256']??null;if(!is_string($h)||!is_file($src)||is_link($src)||!is_int($e['size']??null)||filesize($src)!==$e['size']||!hash_equals($h,(string)hash_file('sha256',$src)))throw new PublicUpdateException('recovery_integrity_failed','Invalid recovery pre-image.',409);$map[$rel]=$h;}
            else{if(($e['absent_before']??null)!==true)throw new PublicUpdateException('recovery_manifest_invalid','Missing absence proof.',409);unset($map[$rel]);}
        }
        return $this->treeDigest($map);
    }

    private function state(): array{$path=$this->root().'/state.json';$s=$this->readJson($path);if((file_exists($path)||is_link($path))&&(($s['format']??'')!==self::STATE_FORMAT))throw new PublicUpdateException('routine_state_invalid','Existing lifecycle state is unreadable or invalid.',503);if(($s['format']??'')===self::STATE_FORMAT){foreach(['db_forward_fence','pending_verification','activation_journal','staged'] as $field){if(!array_key_exists($field,$s)||($s[$field]!==null&&(!is_array($s[$field])||array_is_list($s[$field]))))throw new PublicUpdateException('routine_state_invalid','Existing lifecycle evidence is missing or malformed.',503,['field'=>$field]);}if(($s['managed_tree_policy']??null)!==self::MANAGED_TREE_POLICY){if(array_key_exists('managed_tree_policy',$s))throw new PublicUpdateException('managed_tree_policy_transition_required','Unknown ownership policy.',409);return $this->legacyTransition($s);}if(!is_string($s['active_product_tree_sha256']??null)||!preg_match('/^(?:[a-f0-9]{64})?$/D',$s['active_product_tree_sha256']))throw new PublicUpdateException('routine_state_invalid','Product identity missing.',409);}if(($s['format']??'')!==self::STATE_FORMAT)$s=['format'=>self::STATE_FORMAT,'schema_version'=>2,'managed_tree_policy'=>self::MANAGED_TREE_POLICY,'active_version'=>$this->currentVersion(),'active_managed_tree_sha256'=>'','active_product_tree_sha256'=>'','previous_version'=>'','lkg_recovery_id'=>'','staged'=>null,'pending_verification'=>null,'activation_journal'=>null,'db_forward_fence'=>null,'history'=>[]];return $s;}
    private function save(array $s): void{$this->writeJson($this->root().'/state.json',$s);}
    private function event(array &$s,string $action,string $version,string $actor,array $extra=[]): void{$s['history'][]=['at'=>gmdate('c'),'action'=>$action,'version'=>$version,'actor_hint'=>substr($actor,0,120),'result'=>'success']+$extra;$s['history']=array_slice($s['history'],-100);}
    private function root(): string{$p=rtrim($this->storageRoot,"\\/").'/routine-update-v2';$this->mkdir($p);return $p;}
    private function trust(): array{return $this->readJson($this->trustFile);}
    private function readJson(string $p): array{$raw=@file_get_contents($p);if(!is_string($raw)||$raw==='')return [];try{$v=json_decode($raw,true,64,JSON_THROW_ON_ERROR);return is_array($v)?$v:[];}catch(Throwable){return [];}}
    private function writeJson(string $p,array $v): void
    {
        $this->mkdir(dirname($p));$raw=json_encode($v,JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR)."\n";$attempts=4;$last='';
        for($i=1;$i<=$attempts;$i++){
            $tmp=$p.'.tmp-'.bin2hex(random_bytes(4));
            try{
                if(@file_put_contents($tmp,$raw,LOCK_EX)!==strlen($raw)){ $last='write';@unlink($tmp); }
                else{ @chmod($tmp,0600);if(@rename($tmp,$p)){@chmod($p,0600);return;}$last='rename';@unlink($tmp); }
            }catch(Throwable $e){$last=$e->getMessage();@unlink($tmp);}
            if($i<$attempts)usleep(75000*$i);
        }
        throw new PublicUpdateException('state_write_failed','Routine lifecycle state write failed after bounded retries.',500,$this->ioContext('state_write',basename($p),'',$p,'',$attempts)+['last_step'=>$last]);
    }
    private function safeRelative(string $r): string{$r=str_replace('\\','/',trim($r));if($r===''||str_starts_with($r,'/')||preg_match('#(^|/)\.{1,2}(/|$)#',$r)||str_contains($r,'//')||str_contains($r,"\0"))throw new PublicUpdateException('unsafe_path','Unsafe routine package path.',422,['path'=>$r]);return $r;}
    private function mkdir(string $p): void{if(!is_dir($p)&&!@mkdir($p,0700,true)&&!is_dir($p))throw new PublicUpdateException('storage_unavailable','Routine lifecycle storage is unavailable.',500);}
    private function mkdirPublic(string $p): void{if(!is_dir($p)&&!@mkdir($p,0755,true)&&!is_dir($p))throw new PublicUpdateException('deploy_unavailable','Public deployment directory is unavailable.',500);@chmod($p,0755);}
    private function removeTree(string $p): void{if(!file_exists($p))return;if(is_file($p)||is_link($p)){@unlink($p);return;}$it=new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($p,\FilesystemIterator::SKIP_DOTS),\RecursiveIteratorIterator::CHILD_FIRST);foreach($it as $f){$f->isDir()?@rmdir($f->getPathname()):@unlink($f->getPathname());}@rmdir($p);}
    private function removeEmptyDirectories(string $root): void{if(!is_dir($root))return;$it=new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root,\FilesystemIterator::SKIP_DOTS),\RecursiveIteratorIterator::CHILD_FIRST);foreach($it as $f)if($f->isDir()){@rmdir($f->getPathname());}}
}
