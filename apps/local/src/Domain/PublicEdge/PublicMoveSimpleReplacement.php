<?php
declare(strict_types=1);

namespace Sokna\Local\Domain\PublicEdge;

use RuntimeException;
use Sokna\Local\Core\Bootstrap;

/**
 * Local-authoritative Public replacement. No required reads from the OLD
 * Public; advisory retirement only after verified destination sync. Reuses standard Public setup pairing, ordinary Local publisher and
 * signed Local API. Only the destination is new; orders/catalog stay on Local.
 *
 * One protected file stores temporary *new* connection credentials across
 * two normal Local HTTP requests. The old config is NOT modified before
 * first successful sync. An interrupted operation can just retry finish().
 */
final class PublicMoveSimpleReplacement
{
    public function __construct(
        private readonly Bootstrap $local,
        private readonly PublicMoveApprovalLedger $ledger,
        private readonly string $installationId,
        private readonly string $dataDir,
    ) {}

    public function start(string $operationId,string $pairingCode,int $actorId,string $kind='fresh_unpaired',int $ownerNextEpoch=0): array
    {
        return $this->withOperationLock(fn()=>$this->startLocked($operationId,$pairingCode,$actorId,$kind,$ownerNextEpoch));
    }

    private function startLocked(string $operationId,string $pairingCode,int $actorId,string $kind,int $ownerNextEpoch): array
    {
        if (!preg_match('/^[A-F0-9]{8}(?:-[A-F0-9]{8}){2}$/D',$pairingCode)) {
            throw new RuntimeException('invalid_owner_issued_pairing_code');
        }
        if ($actorId<=0)throw new RuntimeException('administrator_required');
        if(!in_array($kind,['fresh_unpaired','existing_paired'],true))
            throw new RuntimeException('invalid_public_move_kind');

        $challenge=$this->ledger->pendingChallenge($this->installationId,$operationId,time());
        $status=$this->ledger->status($this->installationId,$operationId);
        if (($status['status']??null)!=='owner_approved') {
            throw new RuntimeException('signed_destination_owner_approval_required');
        }
        $target=$challenge['target_base_url'];
        if(hash_equals($challenge['source_base_url'],$target)&&$kind!=='fresh_unpaired')
            throw new RuntimeException('same_url_destination_not_fresh');
        if($kind==='existing_paired'){
            if($this->local->publicAuthorityState()->reenrollmentRequired())throw new RuntimeException('active_public_connection_required');
            $remote=$this->local->publicEdgeSyncClient()->destinationSetupStatus($target);
            if(($remote['installed']??false)!==true||($remote['paired']??false)!==true||
               !hash_equals((string)$remote['installation_id'],$this->installationId)||
               !hash_equals((string)$remote['base_url'],$target))
                throw new RuntimeException('existing_destination_identity_or_pairing_mismatch');
            if($ownerNextEpoch<=$this->local->publicAuthorityState()->epoch()||
               $ownerNextEpoch>=$this->local->publicAuthorityState()->epoch()+17)
                throw new RuntimeException('existing_destination_epoch_not_ahead');
        }

        $path=$this->statePath();
        if(is_file($path)){
            $stale=$this->readState($path);
            if(($this->ledger->status($this->installationId,(string)$stale['operation_id'])['status']??null)==='completed'){
                if(!@unlink($path))throw new RuntimeException('replacement_state_cleanup_failed');
            }
        }
        if(is_file($path)){
            $state=$this->readState($path);
            if(($state['operation_id']??'')!==$operationId ||
                ($state['target_base_url']??'')!==$target) {
                throw new RuntimeException('another_replacement_in_progress');
            }
            if(!in_array((string)($state['stage']??''),['paired','sync_ready','config_committed'],true))
                throw new RuntimeException('replacement_pairing_uncertain_needs_review');
            return self::result('sync_pending',$target,true);
        }
        $sourceEpoch=$this->local->publicAuthorityState()->epoch();
        if($kind==='fresh_unpaired'){
            $setup=$this->local->publicEdgeSyncClient()->destinationSetupStatus($target);
            if(!PublicMoveUiInspectionService::isFreshSetup($setup,$target))throw new RuntimeException('same_url_destination_not_fresh');
            if(($setup['replacement_authority_protocol']??0)!==1)throw new RuntimeException('fresh_destination_authority_update_required');
            if($sourceEpoch>=2147483600)throw new RuntimeException('replacement_epoch_limit');
        }
        $config=$this->local->config()->all();
        $old=$config['public']??[];
        if(!is_array($old) ||
           PublicMoveDecisionEngine::canonicalUrl((string)($old['base_url']??''))!==$challenge['source_base_url']) {
            throw new RuntimeException('source_public_binding_changed');
        }
        $secret=bin2hex(random_bytes(32));
        $state=[
            'format'=>'sokna-simple-public-replacement-v1',
            'operation_id'=>$operationId,
            'source_base_url'=>$challenge['source_base_url'],
            'target_base_url'=>$target,
            'new_secret'=>$secret,
            'nonce'=>$challenge['nonce'],
            'source_public_hash'=>hash('sha256',self::json($old)),
            'kind'=>$kind,
            'source_epoch'=>$sourceEpoch,
            'expected_epoch'=>$kind==='fresh_unpaired'?$sourceEpoch+1:$ownerNextEpoch,
            'source_retirement'=>'unknown',
            'stage'=>'pairing',
        ];
        // Only a fresh replacement may retry its already authorized code.
        // Private journal (0600), never returned by status or support diagnostics.
        // The destination still enforces the original code expiration.
        if($kind==='fresh_unpaired')$state['pending_pairing_code']=$pairingCode;
        $this->writeState($path,$state,true);
        try {
            // Claim before either irreversible one-time-code operation. The durable
            // staged secret can prove a committed pairing after a lost response.
            $this->ledger->claimOnce($this->installationId,$operationId,$challenge['nonce'],time());
            if($kind==='existing_paired'){
                $pair=$this->local->publicEdgeSyncClient()->reenrollAuthority(
                    $target,$pairingCode,$secret,''
                );
                $body=(array)($pair['body']??[]);
                $newEpoch=(int)($body['authority_epoch']??0);
                if($newEpoch!==$ownerNextEpoch||
                   !hash_equals((string)($body['installation_id']??''),$this->installationId)||
                   ($body['order_intake_enabled']??null)!==false){
                    throw new RuntimeException('existing_destination_authority_response_invalid');
                }
                $this->local->publicEdgeSyncClient()->probeProposedAuthority($target,$secret,$newEpoch);
                $this->local->publicAuthorityState()->markReenrolled($newEpoch);
            }else{
                // Original R262 setup path for a freshly installed Public.
                $pair=$this->local->publicEdgeSyncClient()->initialPair(
                    $target,$pairingCode,$secret,'',true,(int)$state['expected_epoch']
                );
                $body=(array)($pair['body']??[]);
                if(($body['replacement_mode']??null)!==true ||
                    ($body['guest_intake_enabled']??null)!==false ||
                    ($body['installation_id']??null)!==$this->installationId ||
                    ($body['authority_epoch']??null)!==$state['expected_epoch']) {
                    throw new RuntimeException('public_replacement_pairing_contract_missing');
                }
                $this->local->publicEdgeSyncClient()->probeFreshReplacementPairing($target,$secret,(int)$state['expected_epoch']);
            }
            $state['stage']='paired';
            unset($state['pending_pairing_code']);
            $this->writeState($path,$state);
            return self::result('sync_pending',$target,false);
        }catch(\Throwable $e){
            // A remote acknowledgement could be lost after remote commit;
            // do NOT delete the recovery state or try pairing twice blindly.
            $state['stage']='pairing_uncertain';
            $this->writeState($path,$state);
            throw $e;
        }
    }

    public function finish(string $operationId): array
    {
        return $this->withOperationLock(fn()=>$this->finishLocked($operationId));
    }

    private function finishLocked(string $operationId): array
    {
        $state=$this->readState($this->statePath());
        if(!hash_equals((string)($state['operation_id']??''),$operationId))
            throw new RuntimeException('replacement_not_ready_for_sync');
        if(($this->ledger->status($this->installationId,$operationId)['status']??null)==='completed'){
            // Activation and durable ledger were committed before a lost reply.
            // No second activation or credential rotation.
            @unlink($this->statePath());
            return self::result('completed',(string)$state['target_base_url'],true)+['source_retirement'=>$state['source_retirement']??'unknown'];
        }
        if(in_array((string)($state['stage']??''),['pairing','pairing_uncertain'],true) &&
           ($state['kind']??'')==='fresh_unpaired'){
            if(!hash_equals((string)($state['operation_id']??''),$operationId))
                throw new RuntimeException('fresh_move_operation_changed');
            $ledgerStatus=$this->ledger->status($this->installationId,$operationId)['status']??null;
            $target=(string)$state['target_base_url'];$secret=(string)$state['new_secret'];$epoch=(int)($state['expected_epoch']??1);
            $client=$this->local->publicEdgeSyncClient();
            $previous=(array)($this->local->config()->all()['public']??[]);
            if(!hash_equals((string)$state['source_public_hash'],hash('sha256',self::json($previous)))||
               $this->local->publicAuthorityState()->epoch()!==(int)($state['source_epoch']??0))
                throw new RuntimeException('local_public_settings_changed_during_replacement');
            // The journal can also survive a crash just before the durable claim.
            // Claim only the same unexpired, already-approved challenge and nonce.
            if($ledgerStatus==='owner_approved' && !empty($state['pending_pairing_code'])){
                $challenge=$this->ledger->pendingChallenge($this->installationId,$operationId,time());
                if(!hash_equals((string)$challenge['target_base_url'],$target)||
                   !hash_equals((string)$challenge['nonce'],(string)$state['nonce']))
                    throw new RuntimeException('fresh_move_operation_changed');
                $this->ledger->claimOnce($this->installationId,$operationId,(string)$state['nonce'],time());
                $ledgerStatus='claimed';
            }
            if($ledgerStatus!=='claimed')throw new RuntimeException('replacement_approval_not_consumed');
            try{
                // Prefer read-only signed proof: no retry if the first pairing committed.
                $client->probeFreshReplacementPairing($target,$secret,$epoch);
            }catch(\Throwable $proofFailure){
                $code=(string)($state['pending_pairing_code']??'');
                if(!preg_match('/^[A-F0-9]{8}(?:-[A-F0-9]{8}){2}$/D',$code)||$epoch<2)throw $proofFailure;
                $setup=$client->destinationSetupStatus($target);
                if(!PublicMoveUiInspectionService::isFreshSetup($setup,$target)||($setup['replacement_authority_protocol']??0)!==1)
                    throw $proofFailure;
                // Same code, identity, epoch and key only. Never generate a new key
                // or retry a destination that reports an established binding.
                $client->initialPair($target,$code,$secret,'',true,$epoch);
                $client->probeFreshReplacementPairing($target,$secret,$epoch);
            }
            $state['stage']='paired';unset($state['pending_pairing_code']);
            $this->writeState($this->statePath(),$state);
        }
        if(($state['stage']??'')==='pairing_uncertain' &&
           ($state['kind']??'')==='existing_paired'){
            if(!hash_equals((string)($state['operation_id']??''),$operationId))
                throw new RuntimeException('existing_move_operation_changed');
            $epoch=(int)($state['expected_epoch']??0);
            $this->local->publicEdgeSyncClient()->probeProposedAuthority(
                (string)$state['target_base_url'],(string)$state['new_secret'],$epoch);
            if($this->local->publicAuthorityState()->epoch()<$epoch)
                $this->local->publicAuthorityState()->markReenrolled($epoch);
            $state['stage']='paired';
            $this->writeState($this->statePath(),$state);
        }
        if(!hash_equals((string)($state['operation_id']??''),$operationId) ||
           !in_array((string)($state['stage']??''),['paired','sync_ready','config_committed'],true)){
            throw new RuntimeException('replacement_not_ready_for_sync');
        }
        $target=(string)$state['target_base_url'];
        $values=$this->local->config()->all();
        $previous=(array)($values['public']??[]);
        $alreadyNew=(string)($previous['base_url']??'')===$target &&
                    (string)($previous['shared_secret']??'')===$state['new_secret'];
        if(!$alreadyNew &&
            (!hash_equals($state['source_public_hash'],hash('sha256',self::json($previous)))||
             (string)($previous['base_url']??'')!==$state['source_base_url'])) {
            throw new RuntimeException('local_public_settings_changed_during_replacement');
        }
        $values['public']['base_url']=$target;
        $values['public']['shared_secret']=$state['new_secret'];
        $fresh=($state['kind']??'')==='fresh_unpaired';
        $epoch=(int)($state['expected_epoch']??1);
        $sourceEpoch=(int)($state['source_epoch']??0);
        $authority=$this->local->publicAuthorityState();
        $newFresh=$fresh&&$epoch>=2;
        if($newFresh){
            if($sourceEpoch<1||$epoch!==$sourceEpoch+1||$epoch>2147483600)
                throw new RuntimeException('replacement_epoch_conflict');
            if(!$alreadyNew){
                // Freeze old Local communication before staging new projections. Keep the
                // persisted epoch and binding until destination sync succeeds. The preview
                // signs ONLY for the new destination/secret/epoch; it cannot change authority.
                if($authority->epoch()!==$sourceEpoch)throw new RuntimeException('replacement_epoch_conflict');
                if(($this->ledger->status($this->installationId,$operationId)['status']??null)!=='claimed')
                    throw new RuntimeException('replacement_approval_not_consumed');
                $this->local->publicEdgeSyncClient()->probeFreshReplacementPairing($target,$state['new_secret'],$epoch);
                if(!$authority->reenrollmentRequired())$authority->markRestoreRequired('fresh_public_move_pending');
                $preview=Bootstrap::forPublicMovePreview($values,$epoch);
            }else{
                if(!in_array((string)$state['stage'],['sync_ready','config_committed'],true)||
                   !in_array($authority->epoch(),[$sourceEpoch,$epoch],true))throw new RuntimeException('replacement_epoch_conflict');
                $preview=Bootstrap::fromArray($values);
            }
        }else{
            // Legacy in-progress epoch-1 operation may resume only at epoch 1.
            if($fresh&&($authority->epoch()!==1||$authority->phase()!=='active'))throw new RuntimeException('replacement_epoch_conflict');
            $preview=Bootstrap::fromArray($values);
        }
        if(!$alreadyNew) {
            // On transient network failure, Local's existing binding remains.
            // Retry simply calls finish() again; the new Public stays paused.
            $result=$preview->publicEdgePublisher()->syncAll(10,true);
            $media=(array)($result['channels']['guest_media']??[]);
            if(($result['success']??false)!==true ||
                ($result['degraded']??true)!==false ||
                ($media['ok']??false)!==true ||
                ($media['complete']??false)!==true ||
                (($result['guest_publication']['media_ready']??false)!==true)) {
                return self::result('sync_retry',$target,false)+[
                    'media_remaining'=>max(0,(int)($media['missing_count']??0)),
                    'failed_channels'=>array_values(array_intersect(['installation','auth','guest_publish','availability','guest_media','read_models','heartbeat'],(array)($result['failed_channels']??[]))),
                    'support_id'=>preg_match('/^[a-f0-9]{12}$/D',(string)($result['support_id']??''))?(string)$result['support_id']:'',
                    'auto_retry'=>self::canContinueMediaBatch($result),
                ];
            }
            $state['stage']='sync_ready';$this->writeState($this->statePath(),$state);
            $status=$this->ledger->status($this->installationId,$operationId);
            if(($status['status']??null)!=='claimed')
                throw new RuntimeException('replacement_approval_not_consumed');
            if($fresh){
                $state['source_retirement']=$this->retireSourceBestEffort($state,$previous);
                $this->writeState($this->statePath(),$state);
            }
            $this->local->publicReenrollment()->commitMoveConfig($target,$state['new_secret']);
            $state['stage']='config_committed';$this->writeState($this->statePath(),$state);
        }
        // Do NOT open new guest intake before the Local binding is committed.
        // For an existing paired destination the authority epoch remained
        // resync_required throughout the staged Full Sync, including media.
        // Only now activate with the rotated secret and mark Local active.
        if(($state['kind']??'')==='existing_paired'){
            $preview->publicEdgeSyncClient()->activateAuthority(10);
            $this->local->publicAuthorityState()->markActive((int)$state['expected_epoch']);
        }
        if($newFresh){
            // Binding has committed. If the process died between config commit and epoch
            // commit, the same durable journal resumes here; never decrease the epoch.
            if($authority->epoch()===$sourceEpoch){
                if(!$authority->reenrollmentRequired())throw new RuntimeException('replacement_epoch_conflict');
                $authority->markReenrolled($epoch);
            }
            if($authority->epoch()!==$epoch)throw new RuntimeException('replacement_epoch_conflict');
            $authority->markActive($epoch);
            $preview=Bootstrap::fromArray($values);
        }
        $activation=$preview->publicEdgeSyncClient()->post('/api/v1/local/move/activate',[],10);
        if(($activation['body']['guest_intake_enabled']??null)!==true) {
            return self::result('activation_retry',$target,false);
        }
        $this->ledger->completeAfterActivation($this->installationId,$operationId);
        @unlink($this->statePath());
        return self::result('completed',$target,false)+['source_retirement'=>$state['source_retirement']??'unknown'];
    }

    /** Continue the SAME pending operation only when a bounded image batch made progress.
     * A guest publish can legitimately report missing_media until the last batch arrives.
     * Never auto-retry a different failure or a stalled upload; activation gates above remain unchanged.
     */
    private static function canContinueMediaBatch(array $result): bool
    {
        $channels=(array)($result['channels']??[]);$media=(array)($channels['guest_media']??[]);
        if(($media['ok']??false)!==true||($media['complete']??true)!==false||
           (int)($media['uploaded']??0)<1||(int)($media['missing_count']??0)<1)return false;
        foreach(['installation','auth','availability','read_models','heartbeat'] as $name){
            if(($channels[$name]['ok']??false)!==true)return false;
        }
        $failed=(array)($result['failed_channels']??[]);
        if(array_diff($failed,['guest_publish'])!==[])return false;
        if(($result['success']??false)===true&&$failed===[])return true;
        return $failed===['guest_publish']&&($channels['guest_publish']['ok']??null)===false&&
            ($channels['guest_publish']['code']??'')==='missing_media';
    }

    /** Source shutdown is advisory, never a precondition. Do not send the new secret to the old host. */
    private function retireSourceBestEffort(array $state,array $previous): string
    {
        if(hash_equals((string)$state['source_base_url'],(string)$state['target_base_url']))return 'manual_required';
        $epoch=(int)($state['source_epoch']??0);
        if($epoch<1)return 'unknown';
        try{
            $values=$this->local->config()->all();$values['public']=$previous;
            $client=new PublicEdgeSyncClient(\Sokna\Local\Core\Config::fromArray($values));
            $r=$client->post('/api/v1/local/authority/fence',['authority_epoch'=>$epoch],2);
            $b=$r['body']??[];
            if(($b['installation_id']??null)===$this->installationId&&($b['authority_epoch']??null)===$epoch&&($b['authority_state']??null)==='reenroll_pending'&&($b['order_intake_enabled']??null)===false)return 'fenced';
        }catch(\Throwable){}
        return 'unknown';
    }

    public function status(): array
    {
        $path=$this->statePath();
        if(!is_file($path))return ['status'=>'none','active'=>false];
        $state=$this->readState($path);
        $ledgerStatus=$this->ledger->status($this->installationId,(string)$state['operation_id'])['status']??null;
        if($ledgerStatus==='completed')return ['status'=>'none','active'=>false];
        return [
            // A lost reply *after* the destination consumed its one-time
            // code is recoverable by an authenticated, read-only signed probe
            // in finish(). Never issue a second enrollment code here.
            'status'=>(in_array($state['stage'],['paired','sync_ready','config_committed'],true) ||
                (($state['stage']??'')==='pairing_uncertain' && ($state['kind']??'')==='existing_paired') ||
                (in_array((string)($state['stage']??''),['pairing','pairing_uncertain'],true) && ($state['kind']??'')==='fresh_unpaired' && ($ledgerStatus==='claimed'||($ledgerStatus==='owner_approved'&&!empty($state['pending_pairing_code'])))))
                ?'sync_pending':'support_required',
            'resume_kind'=>in_array((string)($state['stage']??''),['pairing','pairing_uncertain'],true)
                ?(($state['kind']??'')==='fresh_unpaired'?'probe_fresh_pairing':'probe_existing_authority'):'continue_synced_transfer',
            'active'=>true,
            'operation_id'=>$state['operation_id'],
            'target_base_url'=>$state['target_base_url'],
            'same_url_replacement'=>hash_equals((string)$state['source_base_url'],(string)$state['target_base_url']),
            'safe_to_cutover'=>false,
        ];
    }

    private function withOperationLock(callable $run): array
    {
        $path=$this->statePath().'.lock';
        $fp=!is_link($path)?@fopen($path,'c'):false;
        if(!is_resource($fp))throw new RuntimeException('replacement_state_lock_unavailable');
        @chmod($path,0600);
        try{
            if(!flock($fp,LOCK_EX|LOCK_NB))throw new RuntimeException('another_replacement_in_progress');
            return $run();
        }finally{fclose($fp);}
    }

    private function statePath(): string
    {
        $base=realpath($this->dataDir);
        $web=realpath(dirname(__DIR__,3).'/public');
        if($base===false || $web===false ||
           str_starts_with(strtolower(str_replace('\\','/',$base)).'/',
               strtolower(rtrim(str_replace('\\','/',$web),'/')).'/')) {
            throw new RuntimeException('private_replacement_storage_unavailable');
        }
        $dir=$base.DIRECTORY_SEPARATOR.'private-move';
        if(!is_dir($dir)&&!@mkdir($dir,0700,true)&&!is_dir($dir))
            throw new RuntimeException('private_replacement_directory_unavailable');
        @chmod($dir,0700);
        return $dir.DIRECTORY_SEPARATOR.'replacement-current.json';
    }

    private function readState(string $path): array
    {
        if(is_link($path)||!is_file($path)||!is_readable($path))
            throw new RuntimeException('replacement_state_missing');
        $data=json_decode((string)file_get_contents($path),true);
        if(!is_array($data)||($data['format']??null)!=='sokna-simple-public-replacement-v1'||
           !preg_match('/^[a-f0-9]{64}$/D',(string)($data['new_secret']??''))) {
            throw new RuntimeException('replacement_state_invalid');
        }
        return $data;
    }

    private function writeState(string $path,array $state,bool $exclusive=false): void
    {
        if(is_link($path))throw new RuntimeException('replacement_state_symlink');
        if($exclusive) {
            $fp=@fopen($path,'x');
            if(!is_resource($fp))throw new RuntimeException('replacement_already_in_progress');
            try{
                @chmod($path,0600);
                if(fwrite($fp,self::json($state))===false || !fflush($fp))
                    throw new RuntimeException('replacement_state_write_failed');
            }finally{fclose($fp);}
            return;
        }
        $temp=$path.'.tmp-'.bin2hex(random_bytes(5));
        if(file_put_contents($temp,self::json($state),LOCK_EX)===false ||
           !@rename($temp,$path)){
            @unlink($temp);throw new RuntimeException('replacement_state_write_failed');
        }
        @chmod($path,0600);
    }

    private static function json(array $state): string
    {
        return json_encode($state,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR);
    }

    private static function result(string $status,string $target,bool $resumed): array
    {
        return [
            'status'=>$status,'target_base_url'=>$target,'resumed'=>$resumed,
            'transfer_of_old_public_data'=>false,'local_business_data_unchanged'=>true,
            'completed'=>$status==='completed',
        ];
    }
}
