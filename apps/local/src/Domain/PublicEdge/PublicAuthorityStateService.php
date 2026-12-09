<?php
declare(strict_types=1);

namespace Sokna\Local\Domain\PublicEdge;

use PDO;

final class PublicAuthorityStateService
{
    public const RESTORE_SOURCE_KEY='public.recovery.source_identity_v1';
    private const RESTORE_SOURCE_REASON='business_restore_identity:';

    public function __construct(private readonly PDO $pdo, private readonly string $installationId, private readonly ?int $previewEpoch=null) {
        if($previewEpoch!==null&&($previewEpoch<2||$previewEpoch>2147483600))throw new \InvalidArgumentException('invalid_replacement_preview_epoch');
    }

    public function status(): array
    {
        $id=trim($this->installationId);
        if($this->previewEpoch!==null)return ['installation_id'=>$id,'authority_epoch'=>$this->previewEpoch,'phase'=>'resync_required'];
        if($id==='') return ['installation_id'=>'','authority_epoch'=>1,'phase'=>'active'];
        $this->ensure();
        $q=$this->pdo->prepare('SELECT installation_id,authority_epoch,phase,reason,blocked_at,reenrolled_at,activated_at,updated_at FROM public_authority_state WHERE installation_id=? LIMIT 1');
        $q->execute([$id]);$row=$q->fetch(PDO::FETCH_ASSOC);
        return is_array($row)?$row:['installation_id'=>$id,'authority_epoch'=>1,'phase'=>'active'];
    }

    public function epoch(): int { return max(1,(int)($this->status()['authority_epoch']??1)); }
    public function phase(): string { return (string)($this->status()['phase']??'active'); }
    public function reenrollmentRequired(): bool { return $this->phase()==='reenroll_required'; }
    public function resyncRequired(): bool { return $this->phase()==='resync_required'; }

    public function markRestoreRequired(string $reason='business_restore'): void
    {
        $this->ensure();
        $q=$this->pdo->prepare("UPDATE public_authority_state SET phase='reenroll_required',reason=?,blocked_at=UTC_TIMESTAMP(6),reenrolled_at=NULL,activated_at=NULL WHERE installation_id=?");
        $q->execute([substr($reason,0,96),$this->installationId]);
    }

    /** Record only authenticated manifest identity inside the business restore transaction.
     * This is a recovery hint, NOT owner approval or proof of a previous Public pairing. */
    public function markBusinessRestoreRequired(string $sourceId,string $operation): void
    {
        if($this->previewEpoch!==null)throw new \LogicException('replacement_preview_is_read_only');
        if(!$this->pdo->inTransaction())throw new PublicEdgeSyncException('restore_identity_transaction_required','ثبت هویت بازیابی باید در تراکنش بازیابی انجام شود.',409);
        if(!$this->validRecoveryIdentity($sourceId)||!$this->validRecoveryIdentity($this->installationId)||!preg_match('/^[a-f0-9]{16}$/D',$operation)){
            $this->pdo->prepare('DELETE FROM settings WHERE setting_key=?')->execute([self::RESTORE_SOURCE_KEY]);
            $this->markRestoreRequired('business_restore');
            return;
        }
        $record=json_encode(['format'=>'sokna-restore-source-v1','source_installation_id'=>$sourceId,'target_installation_id'=>$this->installationId,'restore_operation'=>$operation],JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES);
        $this->pdo->prepare('INSERT INTO settings(setting_key,setting_value) VALUES(?,?) ON DUPLICATE KEY UPDATE setting_value=VALUES(setting_value)')->execute([self::RESTORE_SOURCE_KEY,$record]);
        $this->markRestoreRequired(self::RESTORE_SOURCE_REASON.hash('sha256',$record));
    }

    /** Return a scoped, non-secret hint only while this restoration requires re-enrollment. */
    public function restoredSourceIdentity(): ?array
    {
        $state=$this->status();$reason=(string)($state['reason']??'');
        if(($state['phase']??'')!=='reenroll_required'||!str_starts_with($reason,self::RESTORE_SOURCE_REASON))return null;
        $q=$this->pdo->prepare('SELECT setting_value FROM settings WHERE setting_key=?');$q->execute([self::RESTORE_SOURCE_KEY]);$raw=$q->fetchColumn();
        if(!is_string($raw)||strlen($raw)>1024||!hash_equals($reason,self::RESTORE_SOURCE_REASON.hash('sha256',$raw)))return null;
        $r=json_decode($raw,true);
        if(!is_array($r)||($r['format']??'')!=='sokna-restore-source-v1'||($r['target_installation_id']??'')!==$this->installationId||!is_string($r['source_installation_id']??null)||!$this->validRecoveryIdentity($r['source_installation_id'])||!is_string($r['restore_operation']??null)||!preg_match('/^[a-f0-9]{16}$/D',$r['restore_operation']))return null;
        return ['source_installation_id'=>$r['source_installation_id'],'target_installation_id'=>$this->installationId,'restore_operation'=>$r['restore_operation'],'owner_approval_required'=>true,'previous_public_pairing_verified'=>false];
    }

    private function validRecoveryIdentity(string $id): bool
    {
        return $id!=='unknown-installation'&&preg_match('/^[A-Za-z0-9._:-]{1,96}$/D',$id)===1;
    }

    public function markReenrolled(int $epoch): void
    {
        if($epoch<1) throw new PublicEdgeSyncException('authority_epoch_invalid','نسل اعتبار Public معتبر نیست.',409);
        $this->ensure();
        $current=$this->epoch();
        if($epoch<=$current) throw new PublicEdgeSyncException('authority_epoch_not_advanced','نسل اعتبار Public باید پس از بازیابی جلو برود.',409);
        $q=$this->pdo->prepare("UPDATE public_authority_state SET authority_epoch=?,phase='resync_required',reason='authority_reenrolled',reenrolled_at=UTC_TIMESTAMP(6),activated_at=NULL WHERE installation_id=?");
        $q->execute([$epoch,$this->installationId]);
    }

    public function markActive(int $epoch): void
    {
        $this->ensure();
        if($epoch!==$this->epoch()) throw new PublicEdgeSyncException('authority_epoch_mismatch','نسل اعتبار Public با Local یکسان نیست.',409);
        $q=$this->pdo->prepare("UPDATE public_authority_state SET phase='active',reason=NULL,activated_at=UTC_TIMESTAMP(6) WHERE installation_id=?");
        $q->execute([$this->installationId]);
    }

    private function ensure(): void
    {
        if($this->previewEpoch!==null)throw new \LogicException('replacement_preview_is_read_only');
        $id=trim($this->installationId); if($id==='') return;
        $q=$this->pdo->prepare("INSERT INTO public_authority_state(installation_id,authority_epoch,phase) VALUES(?,1,'active') ON DUPLICATE KEY UPDATE installation_id=VALUES(installation_id)");
        $q->execute([$id]);
    }
}
