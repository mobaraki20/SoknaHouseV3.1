<?php
declare(strict_types=1);
namespace Sokna\PublicEdge\Emergency;

use PDO;
use PDOException;
use Throwable;

final class PublicTakeoverService
{
    public function __construct(private readonly PDO $pdo,private readonly PairingSecretStore $secrets,private readonly EmergencyAccessService $access){}

    public function killSwitch(string $installationId,string $actor='emergency'): array
    {
        $this->validId($installationId);$q=$this->pdo->prepare('UPDATE installations SET remote_enabled=0,order_intake_enabled=0 WHERE installation_id=? AND revoked_at IS NULL');$q->execute([$installationId]);if($q->rowCount()<1)throw new PublicUpdateException('installation_not_found','Installation is not active.',404);$this->access->audit('kill_switch',$installationId,$actor,[]);return ['ok'=>true,'installation_id'=>$installationId,'remote_enabled'=>false,'order_intake_enabled'=>false];
    }

    public function createOffer(string $oldId,string $newId,int $ttlSeconds=1800,string $actor='emergency'): array
    {
        $this->validId($oldId);$this->validId($newId);
        if($oldId===$newId)throw new PublicUpdateException('takeover_same_identity','A takeover requires a fresh installation identity.');
        $ttl=max(300,min(86400,$ttlSeconds));
        $this->pdo->beginTransaction();
        try {
            $this->lockActiveSource($oldId);
            $this->requireFreshDestination($newId);
            $this->requireNoUnresolvedWork($oldId);
            // Never supersede an outstanding offer for a different source or destination.
            $q=$this->pdo->prepare("SELECT id FROM installation_takeovers WHERE (old_installation_id=? OR new_installation_id=?) AND status='pending' AND expires_at>=UTC_TIMESTAMP() LIMIT 1 FOR UPDATE");
            $q->execute([$oldId,$newId]);
            if($q->fetchColumn()!==false)throw new PublicUpdateException('takeover_offer_pending','An outstanding takeover offer must be resolved or expire first.',409);
            $code=strtoupper(implode('-',str_split(bin2hex(random_bytes(12)),8)));
            $q=$this->pdo->prepare("INSERT INTO installation_takeovers(old_installation_id,new_installation_id,code_hash,status,expires_at) VALUES(?,?,?,'pending',DATE_ADD(UTC_TIMESTAMP(),INTERVAL ? SECOND))");
            $q->execute([$oldId,$newId,password_hash($code,PASSWORD_DEFAULT),$ttl]);
            $this->pdo->commit();
        }catch(Throwable $e){if($this->pdo->inTransaction())$this->pdo->rollBack();throw $e;}
        $this->access->audit('takeover_offer',$oldId,$actor,['new_installation_id'=>$newId,'ttl_seconds'=>$ttl]);
        return ['ok'=>true,'old_installation_id'=>$oldId,'new_installation_id'=>$newId,'enrollment_code'=>$code,'expires_in_seconds'=>$ttl];
    }

    /** Read-only verification of the owner-issued offer before persisting a Local intent. */
    public function previewBound(string $newId,string $code,string $sourceId): array
    {
        $this->validId($newId);$this->validId($sourceId);
        $q=$this->pdo->prepare("SELECT t.old_installation_id,t.code_hash,i.authority_epoch FROM installation_takeovers t JOIN installations i ON i.installation_id=t.old_installation_id WHERE t.new_installation_id=? AND t.status='pending' AND t.expires_at>=UTC_TIMESTAMP() AND i.active=1 AND i.revoked_at IS NULL AND i.authority_state='active' ORDER BY t.id DESC LIMIT 1");
        $q->execute([$newId]);$row=$q->fetch(PDO::FETCH_ASSOC);
        if(!$row||!hash_equals($sourceId,(string)$row['old_installation_id'])||!password_verify($code,(string)$row['code_hash']))throw new PublicUpdateException('takeover_offer_mismatch','Owner offer does not match the restored source and destination.',409);
        $epoch=(int)$row['authority_epoch'];if($epoch<1||$epoch>=2147483600)throw new PublicUpdateException('authority_epoch_limit','Invalid authority generation.',409);
        return ['ok'=>true,'old_installation_id'=>$sourceId,'new_installation_id'=>$newId,'authority_epoch'=>$epoch+1];
    }

    public function complete(string $newId,string $code,string $newSecret,string $displayName='',?string $expectedSource=null,?int $expectedEpoch=null): array
    {
        $this->validId($newId);
        if(trim($code)===''||strlen($newSecret)<32)throw new PublicUpdateException('reenroll_invalid','Enrollment credentials are invalid.',401);
        $this->pdo->beginTransaction();
        try {
            $q=$this->pdo->prepare("SELECT * FROM installation_takeovers WHERE new_installation_id=? AND status='pending' AND expires_at>=UTC_TIMESTAMP() ORDER BY id DESC LIMIT 1 FOR UPDATE");
            $q->execute([$newId]);$row=$q->fetch(PDO::FETCH_ASSOC);
            if(!$row||!password_verify($code,(string)$row['code_hash']))throw new PublicUpdateException('reenroll_denied','Enrollment code is invalid or expired.',401);
            $old=(string)$row['old_installation_id'];$src=$this->lockActiveSource($old);
            $this->requireFreshDestination($newId);
            // The enqueue/claim services lock this same installation row. Do not lose or replay outstanding work.
            $this->requireNoUnresolvedWork($old);
            $epoch=max(1,(int)$src['authority_epoch']);
            if($epoch>=2147483600)throw new PublicUpdateException('authority_epoch_limit','Authority generation is outside the safe recovery window.',409);
            ++$epoch;
            if($expectedSource!==null||$expectedEpoch!==null){if($expectedSource!==$old||$expectedEpoch!==$epoch)throw new PublicUpdateException('takeover_offer_mismatch','Owner offer no longer matches the restored source or generation.',409);}
            $name=trim($displayName)!==''?trim($displayName):(string)($src['display_name']??'');
            // A plain INSERT is the final uniqueness fence, even if a concurrent pairing wins the race.
            $this->pdo->prepare("INSERT INTO installations(installation_id,display_name,active,remote_enabled,order_intake_enabled,revoked_at,authority_epoch,authority_state,authority_epoch_required,authority_changed_at) VALUES(?,?,1,0,0,NULL,?,'resync_required',1,UTC_TIMESTAMP(6))")->execute([$newId,$name,$epoch]);
            $this->secrets->put($newId,$newSecret);
            $this->pdo->prepare('UPDATE installations SET active=0,remote_enabled=0,order_intake_enabled=0,revoked_at=UTC_TIMESTAMP() WHERE installation_id=?')->execute([$old]);
            $this->pdo->prepare("UPDATE installation_takeovers SET status='completed',completed_at=UTC_TIMESTAMP(),binding_epoch=? WHERE id=?")->execute([$epoch,(int)$row['id']]);
            $this->pdo->commit();
        }catch(Throwable $e){
            if($this->pdo->inTransaction())$this->pdo->rollBack();
            if($e instanceof PDOException&&(int)($e->errorInfo[1]??0)===1062)throw new PublicUpdateException('takeover_destination_exists','Destination installation already exists.',409);
            throw $e;
        }
        $this->access->audit('takeover_completed',$newId,'reenroll',['old_installation_id'=>$old,'authority_epoch'=>$epoch]);
        return ['ok'=>true,'old_installation_id'=>$old,'new_installation_id'=>$newId,'old_revoked'=>true,'authority_epoch'=>$epoch,'authority_state'=>'resync_required','remote_enabled'=>false,'order_intake_enabled'=>false];
    }

    private function lockActiveSource(string $id): array
    {
        $q=$this->pdo->prepare('SELECT installation_id,display_name,authority_epoch,authority_state FROM installations WHERE installation_id=? AND active=1 AND revoked_at IS NULL FOR UPDATE');
        $q->execute([$id]);$row=$q->fetch(PDO::FETCH_ASSOC);
        if(!is_array($row)||!hash_equals($id,(string)$row['installation_id']))throw new PublicUpdateException('installation_not_found','Source installation is not active.',404);
        if($row['authority_state']!=='active')throw new PublicUpdateException('authority_state_conflict','Source authority recovery is already in progress.',409);
        return $row;
    }

    private function requireFreshDestination(string $id): void
    {
        $q=$this->pdo->prepare('SELECT installation_id FROM installations WHERE installation_id=? FOR UPDATE');
        $q->execute([$id]);
        if($q->fetchColumn()!==false)throw new PublicUpdateException('takeover_destination_exists','Destination installation already exists.',409);
    }

    private function requireNoUnresolvedWork(string $id): void
    {
        foreach(["SELECT id FROM realtime_requests WHERE installation_id=? AND state IN ('queued','claimed','unknown_review') LIMIT 1 FOR UPDATE", "SELECT request_id FROM deferred_work WHERE installation_id=? AND state IN ('pending_sync','needs_review') LIMIT 1 FOR UPDATE"] as $sql){
            $q=$this->pdo->prepare($sql);$q->execute([$id]);
            if($q->fetchColumn()!==false)throw new PublicUpdateException('takeover_unresolved_work','Resolve outstanding Public work before takeover.',409);
        }
    }

    private function validId(string $id): void{if(preg_match('/^[A-Za-z0-9._:-]{1,96}$/D',$id)!==1)throw new PublicUpdateException('invalid_installation','Installation identity is invalid.');}
}
