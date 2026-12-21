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
        private readonly \Sokna\Local\Domain\Integrations\AccommodationService $accommodation,
    ) {}

    public function dispatch(array $envelope): array
    {
        $kind=trim((string)($envelope['kind']??''));
        if(!in_array($kind,['settlement.accommodation_search','settlement.accommodation_status','settlement.accommodation_prepare','settlement.accommodation_charge','settlement.accommodation_recover','settlement.accommodation_finalize','settlement.commit','settlement.review','settlement.discount_preview','settlement.discount','settlement.discount_correction_preview','settlement.discount_correction','settlement.discount_correction_status','settlement.discount_correction_abandon','settlement.account_preview_print','settlement.receipt_reprint','settlement.followup_detach','settlement.followup_destination','settlement.late_catalog','settlement.late_commit'],true))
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
        if($kind==='settlement.accommodation_search')
            return ['rows'=>$this->accommodation->searchReservations((string)($payload['q']??''),$actor)];
        if($kind==='settlement.accommodation_status'){
            $identity=(string)($payload['prepare_request_id']??'');
            if(!preg_match('/^[A-Za-z0-9._:-]{8,96}$/D',$identity))throw new SettlementException('invalid_request_id','شناسه پیگیری معتبر نیست.',422);
            return $this->accommodation->transferStatusForSession((int)($payload['session_id']??0),$actor,$identity,isset($payload['transfer_id'])?(int)$payload['transfer_id']:null);
        }
        if($kind==='settlement.accommodation_prepare'){
            if(($payload['mode']??'')!=='itemized')throw new SettlementException('invalid_mode','مسیر اقامتگاه راه دور فقط انتخاب اقلام را می‌پذیرد.',422);
            $r=$this->accommodation->prepareItemized((int)($payload['session_id']??0),(string)($payload['reservation_code']??''),(array)($payload['selection']??[]),$payload,(string)($payload['prepare_request_id']??''),$actor);
            return ['id'=>(int)$r['id'],'reservation_code'=>(string)$r['reservation_code'],'amount'=>(int)$r['amount']];
        }
        if(in_array($kind,['settlement.accommodation_charge','settlement.accommodation_recover','settlement.accommodation_finalize'],true)){
            $id=(int)($payload['transfer_id']??0);$identity=(string)($payload['prepare_request_id']??'');
            $this->accommodation->assertPartialTransferIdentity($id,(int)($payload['session_id']??0),$identity,$actor);
            $r=match($kind){
                'settlement.accommodation_charge'=>$this->accommodation->attemptCharge($id,$actor),
                'settlement.accommodation_recover'=>$this->accommodation->recoverItemizedCharge($id,$identity,$actor),
                default=>$this->accommodation->finalizeLocal($id,$actor),
            };
            if(($r['success']??true)===false)return ['success'=>false,'code'=>(string)($r['code']??'accommodation_result_uncertain'),'message'=>'نتیجه انتقال نیازمند پیگیری همان شناسه است.'];
            $s=$r['local']??$r;
            return ['settlement_id'=>(int)($s['settlement_id']??0),'session_id'=>(int)($s['session_id']??0),'destination'=>(string)($s['destination']??''),'invoice_number'=>(string)($s['invoice_number']??''),'closes_session'=>(bool)($s['closes_session']??false),'remaining_total'=>(int)($s['remaining_total']??0)];
        }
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
        if($kind==='settlement.account_preview_print'){
            $sessionId=(int)($payload['session_id']??0);
            if($sessionId<1||(int)($payload['expected_session_id']??0)!==$sessionId)
                throw new SettlementException('account_changed','حساب میز تغییر کرده است؛ حساب را دوباره باز کنید.',409);
            return $this->settlements->printOpenAccount($sessionId,(int)($payload['expected_remaining_total']??-1),(string)($payload['expected_signature']??''),$requestId,$actor,true);
        }
        if($kind==='settlement.receipt_reprint')return $this->settlements->reprintReceipt(
            (int)($payload['settlement_id']??0),$requestId,$actor,true
        );
        if($kind==='settlement.followup_detach')return $this->settlements->detachForFollowup($payload,$actor);
        if($kind==='settlement.followup_destination')return $this->settlements->setFollowupDestination(
            (int)($payload['session_id']??0),(string)($payload['destination']??''),$actor
        );
        // Relay request_id is the canonical idempotency owner for remote settlement.
        $payload['request_id']=$requestId;
        return $this->settlements->settle($payload,$actor,true,true);
    }
}
