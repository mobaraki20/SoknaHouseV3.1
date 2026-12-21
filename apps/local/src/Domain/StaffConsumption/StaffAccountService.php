<?php
declare(strict_types=1);

namespace Sokna\Local\Domain\StaffConsumption;

use PDO;
use Sokna\Local\Core\Capabilities;
use Sokna\Local\Core\IdentityRepository;
use Sokna\Local\Domain\Finance\FinancialPeriodIdentityService;
use Throwable;

final class StaffAccountService
{
    public const ACCOUNT_VERSION='f1.4-v1';
    private const METHODS=['cash','card','bank','payroll','other'];

    public function __construct(
        private readonly PDO $pdo,
        private readonly IdentityRepository $identity,
        private readonly Capabilities $capabilities,
        private readonly StaffAccountRepository $repository,
        private readonly FinancialPeriodIdentityService $periods,
    ) {}

    /** Called only from Staff Consumption posting while the caller owns the transaction. */
    public function chargeConsumptionTx(int $consumptionId,int $actorUserId,string $occurredAt): ?array
    {
        $this->requireTx();$actor=$this->identity->findActiveById($actorUserId);
        if($actor===null)throw new StaffConsumptionException('staff_account_actor_invalid','ثبت‌کننده فعال حساب پرسنل پیدا نشد.',403);
        $occurredAt=$this->dateTime($occurredAt);
        $stmt=$this->pdo->prepare('SELECT id,public_code,consumer_personnel_id,payable_amount,status,business_date FROM staff_consumptions WHERE id=? FOR UPDATE');
        $stmt->execute([$consumptionId]);$consumption=$stmt->fetch(PDO::FETCH_ASSOC);
        if(!is_array($consumption)||(string)$consumption['status']!=='posted')throw new StaffConsumptionException('staff_consumption_unavailable','سند مصرف برای ایجاد بدهی پیدا نشد.',409);
        $amount=(int)$consumption['payable_amount'];if($amount===0)return null;
        $existing=$this->repository->chargeForConsumptionTx($consumptionId);if($existing!==null)return $this->entryResult($existing,true);
        $businessDate=(string)$consumption['business_date'];$period=$this->periods->forDateTx($businessDate,$actorUserId);
        $this->periods->assertAccepts($period,$businessDate.' 12:00:00');
        $entry=$this->repository->insertEntryTx([
            'personnel_id'=>(int)$consumption['consumer_personnel_id'],'financial_period_id'=>(int)$period['id'],'consumption_id'=>$consumptionId,
            'entry_type'=>'charge','amount_delta'=>$amount,'actor_user_id'=>$actorUserId,'idempotency_key'=>'staff-consumption:charge:'.$consumptionId,
            'occurred_at'=>$occurredAt,'reference'=>(string)$consumption['public_code'],
        ]);
        $this->audit('staff_account.charge_created','staff_account_ledger',(int)$entry['id'],$actor,[
            'account_version'=>self::ACCOUNT_VERSION,'consumption_id'=>$consumptionId,'personnel_id'=>(int)$entry['personnel_id'],
            'amount'=>$amount,'financial_period_id'=>(int)$entry['financial_period_id'],'balance_after'=>(int)$entry['balance_after'],
        ]);
        return $entry;
    }

    public function payment(array $data,array $user): array
    {
        return $this->transactional(function(array $actor) use($data): array {
            $personnelId=$this->personnelId($data['personnel_id']??0);$amount=$this->amount($data['amount']??0);$request=$this->requestId($data['request_id']??'');
            $method=(string)($data['payment_method']??'');if(!in_array($method,self::METHODS,true))throw new StaffConsumptionException('staff_account_payment_method_invalid','روش پرداخت حساب پرسنل معتبر نیست.',422);
            $occurredAt=$this->dateTime($data['occurred_at']??null);$period=$this->periods->forDateTx(substr($occurredAt,0,10),(int)$actor['id']);$this->periods->assertAccepts($period,$occurredAt);
            $entry=$this->repository->insertEntryTx([
                'personnel_id'=>$personnelId,'financial_period_id'=>(int)$period['id'],'entry_type'=>'payment','amount_delta'=>-$amount,
                'payment_method'=>$method,'reference'=>$data['reference']??null,'reason'=>$data['reason']??null,'actor_user_id'=>(int)$actor['id'],
                'idempotency_key'=>'staff-account:payment:'.$request,'occurred_at'=>$occurredAt,
            ]);
            if(!$entry['idempotent'])$this->audit('staff_account.payment_recorded','staff_account_ledger',(int)$entry['id'],$actor,$this->auditDetails($entry));
            return $entry;
        },$user);
    }

    public function waiver(array $data,array $user): array
    {
        return $this->transactional(function(array $actor) use($data): array {
            $personnelId=$this->personnelId($data['personnel_id']??0);$amount=$this->amount($data['amount']??0);$request=$this->requestId($data['request_id']??'');
            $reason=$this->text($data['reason']??'',500);if($reason==='')throw new StaffConsumptionException('staff_account_waiver_reason_required','دلیل بخشودگی حساب پرسنل لازم است.',422);
            $occurredAt=$this->dateTime($data['occurred_at']??null);$period=$this->periods->forDateTx(substr($occurredAt,0,10),(int)$actor['id']);$this->periods->assertAccepts($period,$occurredAt);
            $entry=$this->repository->insertEntryTx([
                'personnel_id'=>$personnelId,'financial_period_id'=>(int)$period['id'],'entry_type'=>'waiver','amount_delta'=>-$amount,
                'reference'=>$data['reference']??null,'reason'=>$reason,'actor_user_id'=>(int)$actor['id'],
                'idempotency_key'=>'staff-account:waiver:'.$request,'occurred_at'=>$occurredAt,
            ]);
            if(!$entry['idempotent'])$this->audit('staff_account.waiver_recorded','staff_account_ledger',(int)$entry['id'],$actor,$this->auditDetails($entry));
            return $entry;
        },$user);
    }

    public function reverse(array $data,array $user): array
    {
        return $this->transactional(fn(array $actor):array=>$this->reverseEntryTx($data,$actor),$user);
    }

    public function assertCorrectionManager(array $user): void
    {
        $actor=$this->assertManager($user);
        if(!$this->capabilities->has('staff_consumption_reports',$actor))throw new StaffConsumptionException('forbidden','دسترسی اصلاح سند مصرف فعال نیست.',403);
    }

    /** Apply an explicitly confirmed correction, never a new order or stock event. */
    public function adjustConsumedChargeTx(array $doc,int $delta,string $request,string $reason,string $occurredAt,array $user): ?array
    {
        $this->requireTx();$actor=$this->assertManager($user);
        if(!$this->capabilities->has('staff_consumption_reports',$actor))throw new StaffConsumptionException('forbidden','دسترسی اصلاح سند مصرف فعال نیست.',403);
        $origin=$this->periods->forDateTx((string)$doc['business_date'],(int)$actor['id']);
        $this->periods->assertAccepts($origin,$doc['business_date'].' 12:00:00');
        $period=$this->periods->forDateTx(substr($occurredAt,0,10),(int)$actor['id']);
        $this->periods->assertAccepts($period,$occurredAt);
        $original=$this->repository->chargeForConsumptionTx((int)$doc['id']);$amount=(int)$doc['payable_amount'];
        if(($amount===0&&$original!==null)||($amount>0&&($original===null||(int)$original['amount_delta']!==$amount||(int)$original['personnel_id']!==(int)$doc['consumer_personnel_id'])))throw new StaffConsumptionException('staff_consumption_charge_unverified','گردش مالی سند مصرف قابل تطبیق نیست.',409);
        if($original!==null&&$this->repository->findReversalForUpdate((int)$original['id'])!==null)throw new StaffConsumptionException('staff_consumption_charge_reversed','بدهی اولیه قبلاً برگشت خورده است؛ ابتدا تطبیق مالی لازم است.',409);
        if($delta===0)return null;
        // The original charge's one-per-document unique key is preserved. The
        // correction record holds an immutable FK to this actual ledger entry.
        $entry=$this->repository->insertEntryTx(['personnel_id'=>(int)$doc['consumer_personnel_id'],'financial_period_id'=>(int)$period['id'],'consumption_id'=>null,'entry_type'=>'adjustment','amount_delta'=>$delta,'reference'=>(string)$doc['public_code'],'reason'=>$reason,'actor_user_id'=>(int)$actor['id'],'idempotency_key'=>'staff-consumption:correction:'.$request,'occurred_at'=>$occurredAt]);
        if($entry['idempotent'])throw new StaffConsumptionException('staff_consumption_correction_inconsistent','سابقه اصلاح مالی قابل تطبیق نیست.',409);
        $this->audit('staff_account.consumption_corrected','staff_account_ledger',(int)$entry['id'],$actor,['consumption_id'=>(int)$doc['id'],'delta'=>$delta,'balance_after'=>(int)$entry['balance_after'],'reason'=>$reason]);
        return $entry;
    }

    /** Complete the financial side in the same transaction as the staff void. */
    public function reverseConsumptionChargeTx(array $doc,string $request,string $reason,array $user): ?array
    {
        $this->requireTx();$actor=$this->assertManager($user);
        $period=$this->periods->forDateTx((string)$doc['business_date'],(int)$actor['id']);
        $this->periods->assertAccepts($period,$doc['business_date'].' 12:00:00');
        $original=$this->repository->chargeForConsumptionTx((int)$doc['id']);$amount=(int)$doc['payable_amount'];
        if($amount===0&&$original===null)return null;
        if($original===null||(int)$original['amount_delta']!==$amount||(int)$original['personnel_id']!==(int)$doc['consumer_personnel_id'])throw new StaffConsumptionException('staff_consumption_charge_unverified','گردش مالی سند مصرف قابل تطبیق نیست.',409);
        $entry=$this->reverseEntryTx(['entry_id'=>(int)$original['id'],'reason'=>$reason,'request_id'=>$request],$actor);
        if((string)$entry['entry_type']!=='charge_reversal'||(int)$entry['amount_delta']!==-$amount||(int)$entry['consumption_id']!==(int)$doc['id'])throw new StaffConsumptionException('staff_consumption_reversal_unverified','سند برگشت مالی با مصرف تطبیق ندارد.',409);
        return $entry;
    }

    private function reverseEntryTx(array $data,array $actor): array
    {
            $entryId=(int)($data['entry_id']??0);if($entryId<1)throw new StaffConsumptionException('staff_account_entry_invalid','سند حساب پرسنل معتبر نیست.',422);
            $reason=$this->text($data['reason']??'',500);if($reason==='')throw new StaffConsumptionException('staff_account_reversal_reason_required','دلیل برگشت سند حساب پرسنل لازم است.',422);
            $request=$this->requestId($data['request_id']??'');$original=$this->repository->findEntryForUpdate($entryId);
            if($original===null||!in_array((string)$original['entry_type'],['charge','payment','waiver'],true))throw new StaffConsumptionException('staff_account_not_reversible','این سند حساب پرسنل قابل برگشت نیست.',409);
            if($original['entry_type']==='charge'&&!empty($original['consumption_id'])){
                $q=$this->pdo->prepare('SELECT id FROM staff_consumption_corrections WHERE consumption_id=? LIMIT 1 FOR UPDATE');$q->execute([(int)$original['consumption_id']]);
                if($q->fetchColumn()!==false)throw new StaffConsumptionException('staff_consumption_corrected_charge','این مصرف اصلاح شده است؛ تغییر مبلغ از مسیر اصلاح مصرف انجام شود.',409);
            }
            $requestEntry=$this->repository->findByIdempotencyForUpdate('staff-account:reversal:'.$request);if($requestEntry!==null&&(int)($requestEntry['related_entry_id']??0)!==$entryId)throw new StaffConsumptionException('staff_account_idempotency_conflict','شناسه درخواست قبلاً برای سند دیگری استفاده شده است.',409);$existing=$this->repository->findReversalForUpdate($entryId);if($existing!==null)return $this->entryResult($existing,true);
            $occurredAt=$this->dateTime($data['occurred_at']??null);$period=$this->periods->forDateTx(substr($occurredAt,0,10),(int)$actor['id']);$this->periods->assertAccepts($period,$occurredAt);
            $map=['charge'=>'charge_reversal','payment'=>'payment_reversal','waiver'=>'waiver_reversal'];$type=$map[(string)$original['entry_type']];
            $entry=$this->repository->insertEntryTx([
                'personnel_id'=>(int)$original['personnel_id'],'financial_period_id'=>(int)$period['id'],'consumption_id'=>$original['consumption_id']??null,
                'entry_type'=>$type,'amount_delta'=>-(int)$original['amount_delta'],'related_entry_id'=>$entryId,
                'payment_method'=>str_starts_with($type,'payment_')?($original['payment_method']??null):null,
                'reference'=>$original['reference']??null,'reason'=>$reason,'actor_user_id'=>(int)$actor['id'],
                'idempotency_key'=>'staff-account:reversal:'.$request,'occurred_at'=>$occurredAt,
            ]);
            $this->audit('staff_account.entry_reversed','staff_account_ledger',(int)$entry['id'],$actor,[
                'account_version'=>self::ACCOUNT_VERSION,'original_entry_id'=>$entryId,'original_entry_type'=>(string)$original['entry_type'],
                'reversal_entry_type'=>$type,'reason'=>$reason,'personnel_id'=>(int)$entry['personnel_id'],'balance_after'=>(int)$entry['balance_after'],
            ]);
            return $entry;
    }

    public function account(int $personnelId,array $user,int $limit=100,int $offset=0): array
    {
        $this->assertManager($user);$personnelId=$this->personnelId($personnelId);$this->assertPersonnelExists($personnelId);
        $limit=max(1,min(250,$limit));$total=$this->repository->historyCount($personnelId);$offset=max(0,min($offset,max(0,intdiv(max(0,$total-1),$limit)*$limit)));
        return ['personnel_id'=>$personnelId,'balance'=>$this->repository->balanceForPersonnel($personnelId),'history'=>$this->repository->historyForPersonnel($personnelId,$limit,$offset),'page'=>['total'=>$total,'offset'=>$offset,'limit'=>$limit,'has_more'=>$offset+$limit<$total]];
    }

    private function transactional(callable $fn,array $user): array
    {
        $this->pdo->beginTransaction();try{$actor=$this->assertManager($user);$result=$fn($actor);$this->pdo->commit();return $result;}
        catch(Throwable $e){if($this->pdo->inTransaction())$this->pdo->rollBack();throw $e;}
    }
    private function assertManager(array $user): array
    {
        $fresh=$this->identity->findActiveById((int)($user['id']??0));
        if($fresh===null||!$this->capabilities->has('staff_account_manage',$fresh))throw new StaffConsumptionException('forbidden','دسترسی مدیریت حساب پرسنل فعال نیست.',403);return $fresh;
    }
    private function personnelId(mixed $value): int{$id=(int)$value;if($id<1)throw new StaffConsumptionException('personnel_invalid','پرسنل معتبر نیست.',422);return $id;}
    private function assertPersonnelExists(int $personnelId): void{$q=$this->pdo->prepare('SELECT id FROM personnel WHERE id=? LIMIT 1');$q->execute([$personnelId]);if($q->fetchColumn()===false)throw new StaffConsumptionException('personnel_unavailable','پرسنل پیدا نشد.',404);}
    private function amount(mixed $value): int{$amount=(int)$value;if($amount<1)throw new StaffConsumptionException('staff_account_amount_invalid','مبلغ حساب پرسنل معتبر نیست.',422);return $amount;}
    private function requestId(mixed $value): string{$v=trim((string)$value);if(!preg_match('/^[A-Za-z0-9][A-Za-z0-9._:-]{7,95}$/',$v))throw new StaffConsumptionException('staff_account_request_invalid','شناسه درخواست حساب پرسنل معتبر نیست.',422);return $v;}
    private function dateTime(mixed $value): string{$v=trim((string)($value??''));if($v==='')return date('Y-m-d H:i:s');$d=\DateTimeImmutable::createFromFormat('!Y-m-d H:i:s',$v);if($d===false||$d->format('Y-m-d H:i:s')!==$v)throw new StaffConsumptionException('staff_account_date_invalid','زمان سند حساب پرسنل معتبر نیست.',422);return $v;}
    private function text(mixed $value,int $max): string{$v=trim((string)$value);return function_exists('mb_substr')?mb_substr($v,0,$max,'UTF-8'):substr($v,0,$max);}
    private function auditDetails(array $entry): array{return ['account_version'=>self::ACCOUNT_VERSION,'personnel_id'=>(int)$entry['personnel_id'],'entry_type'=>(string)$entry['entry_type'],'amount_delta'=>(int)$entry['amount_delta'],'financial_period_id'=>(int)$entry['financial_period_id'],'balance_after'=>(int)$entry['balance_after'],'reference'=>$entry['reference']??null,'reason'=>$entry['reason']??null];}
    private function audit(string $action,string $entity,int $id,array $actor,array $details): void{$q=$this->pdo->prepare('INSERT INTO audit_log(actor_user_id,actor_display_name_snapshot,action,entity_type,entity_id,details_json) VALUES(?,?,?,?,?,?)');$q->execute([(int)$actor['id'],(string)($actor['display_name']??''),$action,$entity,(string)$id,json_encode($details,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR)]);}
    private function entryResult(array $row,bool $idempotent): array{return ['id'=>(int)$row['id'],'personnel_id'=>(int)$row['personnel_id'],'financial_period_id'=>(int)$row['financial_period_id'],'consumption_id'=>isset($row['consumption_id'])&&$row['consumption_id']!==null?(int)$row['consumption_id']:null,'entry_type'=>(string)$row['entry_type'],'amount_delta'=>(int)$row['amount_delta'],'balance_before'=>(int)$row['balance_after']-(int)$row['amount_delta'],'balance_after'=>(int)$row['balance_after'],'related_entry_id'=>isset($row['related_entry_id'])&&$row['related_entry_id']!==null?(int)$row['related_entry_id']:null,'payment_method'=>$row['payment_method']??null,'reference'=>$row['reference']??null,'reason'=>$row['reason']??null,'occurred_at'=>(string)($row['occurred_at']??''),'idempotent'=>$idempotent];}
    private function requireTx(): void{if(!$this->pdo->inTransaction())throw new \LogicException('Staff Account charge requires an open transaction.');}
}
