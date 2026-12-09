<?php
declare(strict_types=1);

namespace Sokna\Local\Relay;

use Sokna\Local\Core\IdentityRepository;
use Sokna\Local\Domain\Finance\SettlementException;
use Sokna\Local\Domain\Finance\SettlementService;
use Sokna\Local\Domain\Finance\LateServedAccountingService;

final class SettlementRealtimeAdapter
{
    public function __construct(
        private readonly IdentityRepository $identity,
        private readonly SettlementService $settlements,
        private readonly LateServedAccountingService $lateServed,
    ) {}

    public function dispatch(array $envelope): array
    {
        $kind=trim((string)($envelope['kind']??''));
        if(!in_array($kind,['settlement.commit','settlement.review','settlement.discount_preview','settlement.discount','settlement.discount_correction_preview','settlement.discount_correction','settlement.discount_correction_status','settlement.discount_correction_abandon','settlement.receipt_reprint','settlement.followup_detach','settlement.followup_destination','settlement.late_catalog','settlement.late_commit'],true))
            throw new SettlementException('unsupported_kind','عملیات تسویه معتبر نیست.',422);

        $projection=trim((string)($envelope['actor_projection_id']??''));
        if(!preg_match('/^user:(\d+)$/',$projection,$match))
            throw new SettlementException('actor_invalid','هویت کاربر راه‌دور معتبر نیست.',403);
        $actor=$this->identity->findActiveById((int)$match[1]);
        if($actor===null)throw new SettlementException('actor_invalid','حساب کاربری راه‌دور فعال نیست.',403);

        $requestId=trim((string)($envelope['request_id']??''));
        if($requestId===''||strlen($requestId)>96||preg_match('/^[A-Za-z0-9._:-]+$/',$requestId)!==1)
            throw new SettlementException('invalid_request_id','شناسه درخواست تسویه معتبر نیست.',422);

        $payload=is_array($envelope['payload']??null)?$envelope['payload']:[];
        if($kind==='settlement.late_catalog')return $this->lateServed->catalog($actor);
        if($kind==='settlement.late_commit'){ $payload['request_id']=$requestId;return $this->lateServed->commit($payload,$actor); }
        if($kind==='settlement.review')return $this->settlements->review($payload,$actor);
        if(in_array($kind,['settlement.discount_correction_preview','settlement.discount_correction','settlement.discount_correction_status','settlement.discount_correction_abandon'],true)){
            if((string)($actor['role']??'')!=='admin')throw new SettlementException('discount_correction_forbidden','اصلاح تخفیف ثبت‌شده فقط برای مدیر مجاز است.',403);
            $sessionId=(int)($payload['session_id']??0);
            $type=array_key_exists('discount_type',$payload)&&$payload['discount_type']!==null?(string)$payload['discount_type']:null;
            $value=(int)($payload['discount_value']??0);
            if($kind==='settlement.discount_correction_preview')return $this->settlements->previewRemainingDiscountCorrection($sessionId,$type,$value,$actor);
            if($kind==='settlement.discount_correction_abandon'){
                $target=(string)($payload['request_id']??'');
                if(hash_equals($requestId,$target))throw new SettlementException('correction_request_conflict','شناسه تعیین تکلیف باید از شناسه اصلاحیه جدا باشد.',409);
                return $this->settlements->abandonRemainingDiscountCorrection($sessionId,$target,$actor);
            }
            if($kind==='settlement.discount_correction_status'){
                $target=(string)($payload['request_id']??'');
                if(!preg_match('/^[A-Za-z0-9._:-]{8,96}$/D',$target))throw new SettlementException('invalid_request_id','شناسه اصلاحیه معتبر نیست.',422);
                return $this->settlements->remainingDiscountCorrectionStatus($sessionId,$target,$actor);
            }
            if(!hash_equals($requestId,(string)($payload['request_id']??'')))throw new SettlementException('correction_request_conflict','شناسه اصلاحیه با درخواست مطابقت ندارد.',409);
            return $this->settlements->adjustRemainingDiscount($sessionId,$type,$value,(string)($payload['expected_signature']??''),(string)($payload['reason']??''),$requestId,$actor);
        }
        if($kind==='settlement.discount_preview')return $this->settlements->previewDiscount((int)($payload['session_id']??0),array_key_exists('discount_type',$payload)&&$payload['discount_type']!==null?(string)$payload['discount_type']:null,(int)($payload['discount_value']??0),$actor);
        if($kind==='settlement.discount')return $this->settlements->setDiscount(
            (int)($payload['session_id']??0),
            array_key_exists('discount_type',$payload)&&$payload['discount_type']!==null?(string)$payload['discount_type']:null,
            (int)($payload['discount_value']??0),
            $actor,
            (string)($payload['expected_signature']??'')
        );
        if($kind==='settlement.receipt_reprint')return $this->settlements->reprintReceipt(
            (int)($payload['settlement_id']??0),$requestId,$actor
        );
        if($kind==='settlement.followup_detach')return $this->settlements->detachForFollowup($payload,$actor);
        if($kind==='settlement.followup_destination')return $this->settlements->setFollowupDestination(
            (int)($payload['session_id']??0),(string)($payload['destination']??''),$actor
        );
        // Relay request_id is the canonical idempotency owner for remote settlement.
        $payload['request_id']=$requestId;
        return $this->settlements->settle($payload,$actor,true);
    }
}
