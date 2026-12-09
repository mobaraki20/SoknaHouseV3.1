<?php
declare(strict_types=1);

namespace Sokna\PublicEdge\Authority;

use PDO;
use Throwable;
use Sokna\PublicEdge\Emergency\EmergencyAccessService;
use Sokna\PublicEdge\Emergency\PairingSecretStore;
use Sokna\PublicEdge\Emergency\PublicUpdateException;
use Sokna\PublicEdge\Guest\GuestMediaStore;

final class AuthorityEpochService
{
    public function __construct(private readonly PDO $pdo, private readonly PairingSecretStore $secrets, private readonly EmergencyAccessService $access, private readonly ?GuestMediaStore $media=null) {}

    public function fenceRestore(string $installationId,int $epoch): array
    {
        $this->validId($installationId);$this->pdo->beginTransaction();
        try{
            $q=$this->pdo->prepare('SELECT authority_epoch,authority_state,active,revoked_at FROM installations WHERE installation_id=? FOR UPDATE');$q->execute([$installationId]);$row=$q->fetch(PDO::FETCH_ASSOC);
            if(!is_array($row)||!(bool)$row['active']||!empty($row['revoked_at']))throw new PublicUpdateException('installation_not_found','Installation is not active.',404);
            $current=max(1,(int)($row['authority_epoch']??1));if($epoch!==$current)throw new PublicUpdateException('authority_epoch_mismatch','Authority epoch does not match.',409);
            $state=(string)($row['authority_state']??'active');
            if($state!=='active'&&$state!=='reenroll_pending')throw new PublicUpdateException('authority_state_conflict','Authority recovery is already in progress.',409);
            $this->pdo->prepare("UPDATE installations SET remote_enabled=0,order_intake_enabled=0,authority_state='reenroll_pending',authority_epoch_required=1,authority_changed_at=UTC_TIMESTAMP(6) WHERE installation_id=?")->execute([$installationId]);
            $this->pdo->commit();$this->access->audit('authority_restore_fenced',$installationId,'signed-local',['authority_epoch'=>$current]);
            return ['status'=>200,'body'=>['ok'=>true,'installation_id'=>$installationId,'authority_epoch'=>$current,'authority_state'=>'reenroll_pending','remote_enabled'=>false,'order_intake_enabled'=>false]];
        }catch(Throwable $e){if($this->pdo->inTransaction())$this->pdo->rollBack();throw $e;}
    }

    public function createOffer(string $installationId,int $ttlSeconds=1800,string $actor='emergency',int $minimumNextEpoch=0,bool $ownerMove=false,bool $allowOwnerDiscard=false): array
    {
        $this->validId($installationId);$ttl=max(300,min(86400,$ttlSeconds));
        $this->pdo->beginTransaction();
        try{
            $q=$this->pdo->prepare('SELECT authority_epoch,active,revoked_at FROM installations WHERE installation_id=? FOR UPDATE');
            $q->execute([$installationId]);$row=$q->fetch(PDO::FETCH_ASSOC);
            if(!is_array($row)||!(bool)$row['active']||!empty($row['revoked_at']))throw new PublicUpdateException('installation_not_found','Installation is not active.',404);
            $discarded=['realtime'=>0,'deferred'=>0];
            if ($ownerMove) {
                // Serialize against all new requests/claims on this installation.
                // Never interpret this optional owner consent for Emergency flows.
                $gate=new \Sokna\PublicEdge\Security\PublicMoveReplacementGate($this->pdo);
                if($allowOwnerDiscard) {
                    $discarded=$gate->discardUnresolvedGuestWork($installationId);
                } else {
                    $gate->requireNoUnresolvedGuestWork($installationId);
                }
            }elseif($allowOwnerDiscard){
                throw new \RuntimeException('discard_requires_owner_move');
            }
            if($ownerMove){
                // An owner grant cannot silently supersede an unconsumed
                // recovery code. The operator must resume/expire that attempt.
                $q=$this->pdo->prepare("SELECT id FROM installation_authority_reenrollments WHERE installation_id=? AND status='pending' AND expires_at>=UTC_TIMESTAMP() LIMIT 1 FOR UPDATE");
                $q->execute([$installationId]);
                if($q->fetchColumn()!==false)
                    throw new PublicUpdateException('owner_move_offer_pending','A previous transfer must be resolved first.',409);
            }
            $from=max(1,(int)($row['authority_epoch']??1));
            if ($from >= 2147483600 || ($minimumNextEpoch !== 0 && ($minimumNextEpoch <= $from || $minimumNextEpoch > $from + 16))) {
                throw new PublicUpdateException('authority_target_invalid','Requested authority epoch is outside the safe recovery window.',422);
            }
            $to=max($from+1,$minimumNextEpoch);$code=strtoupper(implode('-',str_split(bin2hex(random_bytes(12)),8)));
            $this->pdo->prepare("UPDATE installation_authority_reenrollments SET status='cancelled' WHERE installation_id=? AND status='pending'")->execute([$installationId]);
            $this->pdo->prepare("INSERT INTO installation_authority_reenrollments(installation_id,from_epoch,to_epoch,code_hash,status,expires_at) VALUES(?,?,?,?, 'pending',DATE_ADD(UTC_TIMESTAMP(),INTERVAL ? SECOND))")->execute([$installationId,$from,$to,password_hash($code,PASSWORD_DEFAULT),$ttl]);
            $this->pdo->prepare("UPDATE installations SET remote_enabled=0,order_intake_enabled=0,authority_state='reenroll_pending',authority_epoch_required=1,authority_changed_at=UTC_TIMESTAMP(6) WHERE installation_id=?")->execute([$installationId]);
            $this->pdo->commit();
            $this->access->audit('authority_offer',$installationId,$actor,[
                'from_epoch'=>$from,'to_epoch'=>$to,'ttl_seconds'=>$ttl,
                'owner_discard_confirmed'=>$ownerMove&&$allowOwnerDiscard,
                'discarded_realtime'=>$discarded['realtime'],'discarded_deferred'=>$discarded['deferred']
            ]);
            return ['ok'=>true,'installation_id'=>$installationId,'from_epoch'=>$from,'authority_epoch'=>$to,'enrollment_code'=>$code,'expires_in_seconds'=>$ttl];
        }catch(Throwable $e){if($this->pdo->inTransaction())$this->pdo->rollBack();throw $e;}
    }

    public function complete(string $installationId,string $code,string $newSecret,string $displayName=''): array
    {
        $this->validId($installationId);if(trim($code)===''||strlen($newSecret)<32)throw new PublicUpdateException('reenroll_invalid','Enrollment credentials are invalid.',401);
        $this->pdo->beginTransaction();
        try{
            $q=$this->pdo->prepare("SELECT * FROM installation_authority_reenrollments WHERE installation_id=? AND status='pending' AND expires_at>=UTC_TIMESTAMP() ORDER BY id DESC LIMIT 1 FOR UPDATE");
            $q->execute([$installationId]);$offer=$q->fetch(PDO::FETCH_ASSOC);
            if(!is_array($offer)||!password_verify($code,(string)$offer['code_hash']))throw new PublicUpdateException('reenroll_denied','Enrollment code is invalid or expired.',401);
            $q=$this->pdo->prepare('SELECT authority_epoch,active,revoked_at FROM installations WHERE installation_id=? FOR UPDATE');$q->execute([$installationId]);$install=$q->fetch(PDO::FETCH_ASSOC);
            if(!is_array($install)||!(bool)$install['active']||!empty($install['revoked_at']))throw new PublicUpdateException('installation_not_found','Installation is not active.',404);
            $current=max(1,(int)($install['authority_epoch']??1));$from=(int)$offer['from_epoch'];$to=(int)$offer['to_epoch'];
            if($current!==$from||$to<=$from||$to>$from+16)throw new PublicUpdateException('authority_epoch_conflict','Authority generation changed; create a new recovery offer.',409);
            $this->secrets->put($installationId,$newSecret);
            $name=trim($displayName);
            $sql="UPDATE installations SET authority_epoch=?,authority_state='resync_required',authority_epoch_required=1,remote_enabled=0,order_intake_enabled=0,authority_changed_at=UTC_TIMESTAMP(6)".($name!==''?',display_name=?':'')." WHERE installation_id=?";
            $params=$name!==''?[$to,$name,$installationId]:[$to,$installationId];$this->pdo->prepare($sql)->execute($params);
            $this->pdo->prepare("UPDATE realtime_requests SET state='unknown_review',error_code='authority_epoch_superseded',lease_token_hash=NULL,lease_expires_at=NULL WHERE installation_id=? AND authority_epoch<>? AND state IN ('queued','claimed')")->execute([$installationId,$to]);
            $this->pdo->prepare("UPDATE deferred_work SET state='needs_review',error_code='authority_epoch_superseded',lease_token=NULL,lease_expires_at=NULL WHERE installation_id=? AND authority_epoch<>? AND state='pending_sync'")->execute([$installationId,$to]);
            foreach(['public_sessions','auth_projections','guest_active_revisions','guest_availability_state','remote_read_models','remote_projection_events','remote_projection_model_cursors','remote_projection_cursors','installation_heartbeats'] as $table){
                $this->pdo->prepare('DELETE FROM `'.$table.'` WHERE installation_id=?')->execute([$installationId]);
            }
            $this->pdo->prepare("UPDATE installation_authority_reenrollments SET status='completed',completed_at=UTC_TIMESTAMP() WHERE id=?")->execute([(int)$offer['id']]);
            $this->pdo->commit();
            $this->access->audit('authority_reenrolled',$installationId,'reenroll',['from_epoch'=>$from,'to_epoch'=>$to]);
            return ['ok'=>true,'installation_id'=>$installationId,'authority_epoch'=>$to,'authority_state'=>'resync_required','remote_enabled'=>false,'order_intake_enabled'=>false];
        }catch(Throwable $e){if($this->pdo->inTransaction())$this->pdo->rollBack();throw $e;}
    }

    public function activate(string $installationId,int $epoch): array
    {
        $this->validId($installationId);$this->pdo->beginTransaction();
        try{
            $q=$this->pdo->prepare('SELECT authority_epoch,authority_state,active,revoked_at FROM installations WHERE installation_id=? FOR UPDATE');$q->execute([$installationId]);$row=$q->fetch(PDO::FETCH_ASSOC);
            if(!is_array($row)||!(bool)$row['active']||!empty($row['revoked_at']))throw new PublicUpdateException('installation_not_found','Installation is not active.',404);
            if((int)$row['authority_epoch']!==$epoch)throw new PublicUpdateException('authority_epoch_mismatch','Authority epoch does not match.',409);
            if((string)$row['authority_state']==='active'){
                // A lost HTTP acknowledgement of successful activation must
                // never strand a journaled cutover in retry mode.
                $this->pdo->commit();
                return ['status'=>200,'body'=>['ok'=>true,'installation_id'=>$installationId,
                    'authority_epoch'=>$epoch,'authority_state'=>'active','already_active'=>true]];
            }
            if((string)$row['authority_state']!=='resync_required')throw new PublicUpdateException('authority_activation_not_ready','Authority is not awaiting activation.',409);
            $hb=$this->pdo->prepare('SELECT COUNT(*) FROM installation_heartbeats WHERE installation_id=? AND last_seen_at>=DATE_SUB(UTC_TIMESTAMP(),INTERVAL 90 SECOND)');$hb->execute([$installationId]);
            $models=$this->pdo->prepare('SELECT COUNT(*) FROM remote_read_models WHERE installation_id=?');$models->execute([$installationId]);
            if((int)$hb->fetchColumn()<1||(int)$models->fetchColumn()<1)throw new PublicUpdateException('authority_resync_incomplete','Fresh heartbeat and read-model snapshot are required before activation.',409);
            $this->requireCompletedTakeoverSync($installationId,$epoch);
            $this->pdo->prepare("UPDATE installations SET authority_state='active',remote_enabled=1,order_intake_enabled=1,authority_changed_at=UTC_TIMESTAMP(6) WHERE installation_id=?")->execute([$installationId]);
            $this->pdo->commit();$this->access->audit('authority_activated',$installationId,'signed-local',['authority_epoch'=>$epoch]);
            return ['status'=>200,'body'=>['ok'=>true,'installation_id'=>$installationId,'authority_epoch'=>$epoch,'authority_state'=>'active']];
        }catch(Throwable $e){if($this->pdo->inTransaction())$this->pdo->rollBack();throw $e;}
    }

    /** Additional first-activation guard for a newly identified takeover only.
     * Ordinary same-identity recovery/owner move keeps its existing policy. */
    private function requireCompletedTakeoverSync(string $id,int $epoch): void
    {
        $q=$this->pdo->prepare("SELECT id FROM installation_takeovers WHERE new_installation_id=? AND status='completed' LIMIT 1");
        $q->execute([$id]);if($q->fetchColumn()===false)return;
        $incomplete=static function(): never {throw new PublicUpdateException('takeover_resync_incomplete','Full destination synchronization is required before takeover activation.',409);};
        $q=$this->pdo->prepare('SELECT sequence_no FROM auth_snapshot_watermarks WHERE installation_id=? AND authority_epoch=?');$q->execute([$id,$epoch]);
        if((int)$q->fetchColumn()<1)$incomplete();
        $q=$this->pdo->prepare('SELECT 1 FROM guest_availability_state WHERE installation_id=?');$q->execute([$id]);if($q->fetchColumn()===false)$incomplete();
        $q=$this->pdo->prepare('SELECT r.media_manifest_json FROM guest_active_revisions a JOIN guest_publish_revisions r ON r.installation_id=a.installation_id AND r.revision_id=a.revision_id WHERE a.installation_id=?');$q->execute([$id]);$raw=$q->fetchColumn();
        if(!is_string($raw)||$this->media===null)$incomplete();
        $manifest=json_decode($raw,true);if(!is_array($manifest))$incomplete();
        $expected=['operations','preparation','inventory','inventory_cost','operations_workspace','subscribers','reports','notifications','deferred_context','table_draft_context','guest_operational'];
        $q=$this->pdo->prepare('SELECT m.model_key FROM remote_read_models m JOIN remote_projection_model_cursors c ON c.installation_id=m.installation_id AND c.model_key=m.model_key AND c.source_version=m.source_version WHERE m.installation_id=? AND c.authority_epoch=? AND c.last_sequence>0');$q->execute([$id,$epoch]);
        if(array_diff($expected,$q->fetchAll(PDO::FETCH_COLUMN))!==[])$incomplete();
        $status=$this->media->manifestStatus($id,$manifest);if(($status['ok']??false)!==true||($status['complete']??false)!==true)$incomplete();
    }

    /** Authenticated, read-only pairing proof for durable Local recovery. */
    public function status(string $installationId): array
    {
        $this->validId($installationId);
        $q=$this->pdo->prepare('SELECT installation_id,authority_epoch,authority_state,remote_enabled,order_intake_enabled,public_move_intake_paused FROM installations WHERE installation_id=? LIMIT 1');
        $q->execute([$installationId]);
        $row=$q->fetch(PDO::FETCH_ASSOC);
        if(!is_array($row))throw new PublicUpdateException('installation_not_found','Installation not found.',404);
        $proof=null;
        $q=$this->pdo->prepare("SELECT t.old_installation_id,t.binding_epoch FROM installation_takeovers t JOIN installations i ON i.installation_id=t.old_installation_id WHERE t.new_installation_id=? AND t.status='completed' AND t.binding_epoch=? AND i.active=0 AND i.revoked_at IS NOT NULL AND i.authority_epoch+1=t.binding_epoch LIMIT 2");
        $q->execute([$installationId,(int)$row['authority_epoch']]);$edges=$q->fetchAll(PDO::FETCH_ASSOC);
        if(count($edges)===1)$proof=['source_installation_id'=>(string)$edges[0]['old_installation_id'],'binding_epoch'=>(int)$edges[0]['binding_epoch']];
        return ['ok'=>true,'installation_id'=>(string)$row['installation_id'],'takeover_proof'=>$proof,
            'authority_epoch'=>(int)$row['authority_epoch'],
            'authority_state'=>(string)$row['authority_state'],
            'remote_enabled'=>(bool)$row['remote_enabled'],
            'order_intake_enabled'=>(bool)$row['order_intake_enabled'],'public_move_intake_paused'=>(bool)$row['public_move_intake_paused']];
    }

    /** Resolve only the implicit configured binding, never an explicit request identity.
     * Historical completed offers have no binding_epoch and cannot authorize rerouting.
     * A destination awaiting synchronization is deliberately not routable by default. */
    public function effectiveDefaultInstallationId(string $configured,bool $includePendingProof=false): string
    {
        if(preg_match('/^[A-Za-z0-9._:-]{1,96}$/D',$configured)!==1)return '';
        $id=$configured;$seen=[];$transferred=false;$minimumEpoch=1;
        $get=$this->pdo->prepare('SELECT installation_id,active,revoked_at,authority_epoch,authority_state FROM installations WHERE installation_id=?');
        for($i=0;$i<32;$i++){
            if(isset($seen[$id]))return '';$seen[$id]=true;
            $get->execute([$id]);$row=$get->fetch(PDO::FETCH_ASSOC);$get->closeCursor();
            if(!is_array($row)||!hash_equals($id,(string)$row['installation_id'])||(int)$row['authority_epoch']<$minimumEpoch)return '';
            if((bool)$row['active']&&$row['revoked_at']===null){
                // Same-installation recovery retains its established read-only routing.
                return !$transferred||$row['authority_state']==='active'||($includePendingProof&&$row['authority_state']==='resync_required')?$id:'';
            }
            if((bool)$row['active']||$row['revoked_at']===null)return '';
            $q=$this->pdo->prepare("SELECT old_installation_id,new_installation_id,binding_epoch FROM installation_takeovers WHERE old_installation_id=? AND status='completed' AND binding_epoch IS NOT NULL LIMIT 2");
            $q->execute([$id]);$edges=$q->fetchAll(PDO::FETCH_ASSOC);
            if(count($edges)!==1||!hash_equals($id,(string)$edges[0]['old_installation_id'])||(int)$edges[0]['binding_epoch']!==(int)$row['authority_epoch']+1)return '';
            $id=(string)$edges[0]['new_installation_id'];$minimumEpoch=(int)$edges[0]['binding_epoch'];$transferred=true;
            if(preg_match('/^[A-Za-z0-9._:-]{1,96}$/D',$id)!==1)return '';
        }
        return '';
    }

    public function currentEpoch(string $installationId): int
    {
        $q=$this->pdo->prepare('SELECT authority_epoch FROM installations WHERE installation_id=? LIMIT 1');$q->execute([$installationId]);return max(1,(int)($q->fetchColumn()?:1));
    }

    private function validId(string $id): void{if(preg_match('/^[A-Za-z0-9._:-]{1,96}$/D',trim($id))!==1)throw new PublicUpdateException('invalid_installation','Installation identity is invalid.');}
}
