<?php
declare(strict_types=1);

namespace Sokna\Local\Domain\StaffConsumption;

use Sokna\Local\UI\MoneyDisplay;
use PDO;
use Sokna\Local\Domain\Orders\OrderCatalogService;
use Sokna\Local\Domain\Orders\OrderCommitException;
use Sokna\Local\Domain\Orders\OrderCommitService;
use Sokna\Local\Domain\Inventory\InventoryOrderService;
use Sokna\Local\Domain\Printing\PrintService;
use Throwable;

final class StaffConsumptionPostingService
{
    public const POSTING_VERSION='f1.3-v1';

    public function __construct(
        private readonly PDO $pdo,
        private readonly StaffConsumptionFoundationService $foundation,
        private readonly StaffConsumptionRepository $repository,
        private readonly OrderCatalogService $catalog,
        private readonly StaffBenefitCalculationService $benefits,
        private readonly OrderCommitService $orders,
        private readonly StaffAccountService $accounts,
        private readonly InventoryOrderService $inventoryOrders,
        private readonly PrintService $printing,
        private readonly ?\Sokna\Local\Domain\Orders\OrderStaffActionService $orderActions=null,
    ) {}

    public function postSelf(array $data,array $user): array
    {
        return $this->transactional(function() use($data,$user): array {
            $identity=$this->foundation->selfPostingIdentityTx($user);
            return $this->postTx($data,$identity['actor'],$identity['personnel']);
        });
    }

    public function postForPersonnel(int $personnelId,array $data,array $user): array
    {
        return $this->transactional(function() use($personnelId,$data,$user): array {
            $identity=$this->foundation->proxyPostingIdentityTx($personnelId,$user);
            return $this->postTx($data,$identity['actor'],$identity['personnel']);
        });
    }

    /** Void an erroneously posted, confirmed unconsumed document; preserve all snapshots. */
    public function cancelUnconsumed(array $data,array $user): array
    {
        return $this->transactional(function()use($data,$user):array{
            $id=(int)($data['consumption_id']??0);$person=(int)($data['personnel_id']??0);
            $reason=trim((string)($data['reason']??''));$request=trim((string)($data['request_id']??''));
            if($id<1||$person<1||$reason===''||mb_strlen($reason)>200||!preg_match('/^[A-Za-z0-9][A-Za-z0-9._:-]{7,75}$/D',$request)||($data['confirm_not_consumed']??false)!==true)throw new StaffConsumptionException('staff_consumption_cancel_input','شناسه، دلیل و تأیید عدم مصرف معتبر لازم است.',422);
            $identity=$this->foundation->proxyPostingIdentityTx($person,$user);$actor=$identity['actor'];
            $q=$this->pdo->prepare('SELECT * FROM staff_consumptions WHERE id=? AND consumer_personnel_id=? FOR UPDATE');$q->execute([$id,$person]);$doc=$q->fetch(PDO::FETCH_ASSOC);
            if(!is_array($doc))throw new StaffConsumptionException('staff_consumption_not_found','سند مصرف پیدا نشد.',404);
            $correction=$this->pdo->prepare('SELECT id FROM staff_consumption_corrections WHERE consumption_id=? LIMIT 1 FOR UPDATE');$correction->execute([$id]);
            if($correction->fetchColumn()!==false)throw new StaffConsumptionException('staff_consumption_physical_disposition_recorded','برای مصرف واقعی یا ضایعات ثبت‌شده، برگشت خودکار مواد مجاز نیست.',409);
            $request='sc-void:'.hash('sha256',$request);
            if($doc['status']==='posted'){
                // Later accepted same-day benefit calculations may depend on this
                // document. Do not recalculate or silently invalidate them.
                $later=$this->pdo->prepare("SELECT id FROM staff_consumptions WHERE consumer_personnel_id=? AND business_date=? AND status='posted' AND id>? LIMIT 1 FOR UPDATE");$later->execute([$person,$doc['business_date'],$id]);
                if($later->fetchColumn()!==false)throw new StaffConsumptionException('staff_consumption_later_dependency','ابتدا سندهای بعدی همین روز را بررسی و در صورت نیاز از آخرین سند اصلاح کنید.',409);
            }
            if($this->orderActions===null)throw new \LogicException('Staff order cancellation service is unavailable.');
            $result=$this->orderActions->cancelStaffConsumptionOrderTx(['order_id'=>(int)$doc['order_id'],'consumption_id'=>$id,'personnel_id'=>$person,'request_id'=>$request,'reason'=>$reason,'confirm_not_consumed'=>true],$actor);
            if($doc['status']==='reversed'){
                if(empty($result['idempotent']))throw new StaffConsumptionException('staff_consumption_void_inconsistent','سابقه ابطال قابل تطبیق نیست.',409);
                return ['success'=>true,'idempotent'=>true,'consumption_id'=>$id,'status'=>'reversed'];
            }
            if(!empty($result['idempotent']))throw new StaffConsumptionException('staff_consumption_void_inconsistent','سابقه ابطال قابل تطبیق نیست.',409);
            $charge=$this->accounts->reverseConsumptionChargeTx($doc,$request,$reason,$actor);
            $q=$this->pdo->prepare("UPDATE staff_consumptions SET status='reversed' WHERE id=? AND status='posted'");$q->execute([$id]);if($q->rowCount()!==1)throw new StaffConsumptionException('staff_consumption_void_conflict','وضعیت سند تغییر کرده است.',409);
            $this->audit('staff_consumption.voided','staff_consumption',$id,$actor,['request_id'=>$request,'reason'=>$reason,'personnel_id'=>$person,'order_id'=>(int)$doc['order_id'],'stock_disposition'=>'confirmed_not_consumed_returned','charge_reversal_id'=>$charge['id']??null,'snapshot_preserved'=>true]);
            return ['success'=>true,'idempotent'=>false,'consumption_id'=>$id,'status'=>'reversed','charge_reversal_id'=>$charge['id']??null];
        });
    }

    /** Correct the amount/disposition of the SAME actual items and person.
     * Do not cancel, reprint, restore ingredients or free daily quota. A different
     * actual item/person or verified physical return requires a separate workflow.
     */
    public function correctConsumed(array $data,array $user): array
    {
        return $this->transactional(function()use($data,$user):array{
            $id=(int)($data['consumption_id']??0);$person=(int)($data['personnel_id']??0);
            $reason=trim((string)($data['reason']??''));$request=trim((string)($data['request_id']??''));$disposition=(string)($data['disposition']??'');
            $raw=$data['corrected_payable_amount']??null;$expected=$data['expected_correction_id']??null;
            if($id<1||$person<1||$reason===''||mb_strlen($reason)>200||!preg_match('/^[A-Za-z0-9][A-Za-z0-9._:-]{7,75}$/D',$request)||!in_array($disposition,['consumed','wasted'],true)||($data['confirm_same_items_no_stock_return']??false)!==true||!is_int($raw)||$raw<0||!is_int($expected)||$expected<0)throw new StaffConsumptionException('staff_consumption_correction_input','مبلغ صحیح، وضعیت واقعی، دلیل و تأیید عدم برگشت مواد لازم است.',422);
            $identity=$this->foundation->proxyPostingIdentityTx($person,$user);$actor=$identity['actor'];
            // Lock the document under the same personnel lock as posting/void.
            $q=$this->pdo->prepare('SELECT * FROM staff_consumptions WHERE id=? AND consumer_personnel_id=? FOR UPDATE');$q->execute([$id,$person]);$doc=$q->fetch(PDO::FETCH_ASSOC);
            if(!is_array($doc)||$doc['status']!=='posted')throw new StaffConsumptionException('staff_consumption_correction_unavailable','سند ثبت‌شده و معتبر مصرف لازم است.',409);
            if($raw>(int)$doc['menu_value_amount'])throw new StaffConsumptionException('staff_consumption_correction_amount','مبلغ اصلاحی نباید از ارزش منویی ثبت‌شده بیشتر شود.',422);
            // Authorize readback retries as well as mutations. No permission shortcut on zero delta.
            $this->accounts->assertCorrectionManager($actor);
            $key=hash('sha256',$request);$q=$this->pdo->prepare('SELECT * FROM staff_consumption_corrections WHERE request_id=? FOR UPDATE');$q->execute([$key]);$prior=$q->fetch(PDO::FETCH_ASSOC);
            if(is_array($prior)){
                if((int)$prior['consumption_id']!==$id||(int)$prior['actor_user_id']!==(int)$actor['id']||(int)($prior['previous_correction_id']??0)!==$expected||(int)$prior['corrected_payable_amount']!==$raw||$prior['disposition']!==$disposition||$prior['reason']!==$reason)throw new StaffConsumptionException('staff_consumption_correction_conflict','شناسه درخواست اصلاح قبلاً با جزئیات دیگری استفاده شده است.',409);
                return $this->correctionResult($prior,true);
            }
            $q=$this->pdo->prepare('SELECT * FROM staff_consumption_corrections WHERE consumption_id=? ORDER BY id DESC LIMIT 1 FOR UPDATE');$q->execute([$id]);$latest=$q->fetch(PDO::FETCH_ASSOC);
            $last=is_array($latest)?(int)$latest['id']:0;$before=is_array($latest)?(int)$latest['corrected_payable_amount']:(int)$doc['payable_amount'];
            if($last!==$expected)throw new StaffConsumptionException('staff_consumption_correction_changed','اصلاح دیگری ثبت شده است؛ سابقه را تازه کنید.',409);
            if(is_array($latest)&&$before===$raw&&$latest['disposition']===$disposition)throw new StaffConsumptionException('staff_consumption_correction_no_change','مبلغ و وضعیت واقعی تغییری نکرده‌اند.',422);
            $delta=$raw-$before;$at=date('Y-m-d H:i:s');
            $entry=$this->accounts->adjustConsumedChargeTx($doc,$delta,$key,$reason,$at,$actor);
            $q=$this->pdo->prepare('INSERT INTO staff_consumption_corrections(consumption_id,previous_correction_id,ledger_entry_id,actor_user_id,request_id,disposition,previous_payable_amount,corrected_payable_amount,amount_delta,reason,occurred_at) VALUES(?,?,?,?,?,?,?,?,?,?,?)');
            $q->execute([$id,$last?:null,$entry['id']??null,(int)$actor['id'],$key,$disposition,$before,$raw,$delta,$reason,$at]);$correctionId=(int)$this->pdo->lastInsertId();
            $row=['id'=>$correctionId,'consumption_id'=>$id,'previous_correction_id'=>$last?:null,'ledger_entry_id'=>$entry['id']??null,'disposition'=>$disposition,'previous_payable_amount'=>$before,'corrected_payable_amount'=>$raw,'amount_delta'=>$delta];
            $this->audit('staff_consumption.corrected','staff_consumption',$id,$actor,$row+['reason'=>$reason,'snapshot_preserved'=>true,'stock_delta'=>0,'quota_delta'=>0]);
            return $this->correctionResult($row,false);
        });
    }

    private function correctionResult(array $r,bool $idempotent): array
    {
        return ['success'=>true,'idempotent'=>$idempotent,'consumption_id'=>(int)$r['consumption_id'],'correction_id'=>(int)$r['id'],'previous_correction_id'=>(int)($r['previous_correction_id']??0),'ledger_entry_id'=>isset($r['ledger_entry_id'])?(int)$r['ledger_entry_id']:null,'disposition'=>$r['disposition'],'previous_payable_amount'=>(int)$r['previous_payable_amount'],'corrected_payable_amount'=>(int)$r['corrected_payable_amount'],'amount_delta'=>(int)$r['amount_delta']];
    }

    private function transactional(callable $callback): array
    {
        $this->pdo->beginTransaction();
        try{
            $result=$callback();
            $this->pdo->commit();
            return $result;
        }catch(Throwable $e){
            if($this->pdo->inTransaction())$this->pdo->rollBack();
            throw $e;
        }
    }

    private function postTx(array $data,array $actor,array $personnel): array
    {
        if(!$this->pdo->inTransaction())throw new \LogicException('Staff Consumption posting requires an open transaction.');
        $actorId=(int)($actor['id']??0);$personnelId=(int)($personnel['id']??0);
        if($actorId<1||$personnelId<1)throw new StaffConsumptionException('posting_identity_invalid','هویت ثبت مصرف معتبر نیست.',500);

        $clientToken=$this->clientToken($data['request_token']??'');
        $duplicate=$this->repository->findByClientTokenForUpdate($clientToken);
        if($duplicate!==null){
            $this->assertDuplicateOwnership($duplicate,$actorId,$personnelId);
            if(($duplicate['status']??'')==='reversed')throw new StaffConsumptionException('staff_consumption_already_reversed','این ثبت قبلاً ابطال شده؛ برای ثبت جایگزین درخواست تازه بسازید.',409);
            return $this->duplicateResult($duplicate);
        }
        $this->assertModuleEnabledTx();

        $occurredAt=$this->occurredAt($data['occurred_at']??null);
        try{
            $normalized=$this->catalog->normalizeRows($data['items']??null,false);
            $catalogLines=$this->catalog->snapshotRowsTx($normalized,'staff');
        }catch(OrderCommitException $e){
            throw new StaffConsumptionException($e->errorCode,$e->getMessage(),$e->httpStatus);
        }
        $quoteLines=array_map(static fn(array $line):array=>[
            'item_id'=>(int)$line['item_id'],'category_id'=>(int)$line['category_id'],'item_name'=>(string)$line['item_name'],
            'unit_price'=>(int)$line['unit_price'],'quantity'=>(int)$line['quantity'],
        ],$catalogLines);
        $runtimeOverride=is_array($data['runtime_override']??null)?$data['runtime_override']:null;
        $calculation=$this->benefits->quote($personnelId,$quoteLines,$occurredAt,$actor,$runtimeOverride);
        $confirmed=$data['confirmation_signature']??null;
        if(!is_string($confirmed)||!preg_match('/^[a-f0-9]{64}$/D',$confirmed))throw new StaffConsumptionException('quote_required','ابتدا مزایا را محاسبه و مبلغ را بررسی کنید.',422);
        if(!hash_equals(StaffBenefitCalculationService::confirmationSignature($calculation,$normalized,$data,$actorId),$confirmed))throw new StaffConsumptionException('quote_changed','سبد، قیمت یا مزایا تغییر کرده است؛ دوباره محاسبه کنید.',409);

        try{
            $order=$this->orders->commitTx([
                'source'=>'staff','order_context'=>'staff_consumption','actor_user_id'=>$actorId,
                'table_id'=>null,'session_id'=>null,'client_token'=>$clientToken,'status'=>'accounted',
                'customer_note'=>(string)($data['note']??''),'occurred_at'=>$occurredAt,'items'=>$normalized,
            ]);
        }catch(OrderCommitException $e){
            throw new StaffConsumptionException($e->errorCode,$e->getMessage(),$e->httpStatus);
        }
        if(isset($calculation['business_date'])&&$calculation['business_date']!==($order['business_date']??null))throw new StaffConsumptionException('benefit_business_date_changed','روز کاری تغییر کرده است؛ دوباره محاسبه کنید.',409);
        if(!empty($order['duplicate'])){
            throw new StaffConsumptionException('idempotency_retry_required','ثبت هم‌زمان شناسایی شد؛ همان درخواست را دوباره ارسال کن.',409);
        }
        if((string)($order['order_context']??'')!=='staff_consumption'||(int)$order['total_amount']!==(int)$calculation['menu_value_amount']){
            throw new StaffConsumptionException('posting_snapshot_mismatch','Snapshot سفارش و محاسبه مزایا هم‌خوان نیست.',500);
        }

        $orderLines=is_array($order['lines']??null)?array_values($order['lines']):[];
        $calcLines=is_array($calculation['lines']??null)?array_values($calculation['lines']):[];
        if(count($orderLines)!==count($calcLines))throw new StaffConsumptionException('posting_line_mismatch','تعداد ردیف‌های سفارش و محاسبه مزایا هم‌خوان نیست.',500);
        foreach($orderLines as $i=>$ol)$this->assertLineMatch($ol,$calcLines[$i]??[],$i);

        $inventoryRecipeSnapshot=$this->inventoryOrders->accountedRecipeSnapshotTx((int)$order['order_id']);
        $costSummary=$this->inventoryOrders->costSummaryFromRecipeSnapshot($inventoryRecipeSnapshot);
        $costLines=is_array($costSummary['lines']??null)?$costSummary['lines']:[];
        $knownCost=max(0,(int)($costSummary['known_cost_amount']??0));

        $menuValue=(int)$calculation['menu_value_amount'];
        $benefit=(int)$calculation['benefit_amount'];
        $discount=(int)($calculation['discount_amount']??0);
        $payable=$menuValue-$benefit-$discount;
        if($payable<0)throw new StaffConsumptionException('posting_amount_invalid','مبلغ قابل پرداخت منفی شده است.',500);

        $policySnapshot=[
            'posting_version'=>self::POSTING_VERSION,
            'algorithm_version'=>(string)($calculation['algorithm_version']??''),
            'snapshot_sha256'=>(string)($calculation['snapshot_sha256']??''),
            'profile_resolution'=>(string)($calculation['profile_resolution']??''),
            'profile_id'=>$calculation['profile_id']??null,
            'policy_id'=>$calculation['policy_id']??null,
            'policy_key'=>$calculation['policy_key']??null,
            'runtime_override'=>$calculation['runtime_override']??null,
        ];
        $calculationJson=self::json($calculation);
        $policyJson=self::json($policySnapshot);
        $overrideId=$this->singleStoredOverrideId($calcLines);
        $publicCode='SC'.strtoupper(bin2hex(random_bytes(12)));
        $consumptionId=$this->repository->insertDocumentTx([
            'public_code'=>$publicCode,'client_token'=>$clientToken,'order_id'=>(int)$order['order_id'],
            'consumer_personnel_id'=>$personnelId,'recorded_by_user_id'=>$actorId,
            'benefit_policy_id'=>isset($calculation['policy_id'])&&$calculation['policy_id']!==null?(int)$calculation['policy_id']:null,
            'benefit_profile_id'=>isset($calculation['profile_id'])&&$calculation['profile_id']!==null?(int)$calculation['profile_id']:null,
            'benefit_override_id'=>$overrideId,
            'menu_value_amount'=>$menuValue,'benefit_amount'=>$benefit,'discount_amount'=>$discount,'payable_amount'=>$payable,
            'known_cost_amount'=>$knownCost,'consumer_name_snapshot'=>(string)($personnel['display_name']??''),'policy_snapshot_json'=>$policyJson,
            'calculation_snapshot_json'=>$calculationJson,'business_date'=>(string)$order['business_date'],'business_shift_key'=>(string)$order['business_shift_key'],
        ]);

        foreach($orderLines as $i=>$orderLine){
            $calcLine=$calcLines[$i];$orderItemId=(int)$orderLine['order_item_id'];
            $costLine=is_array($costLines[(string)$orderItemId]??null)?$costLines[(string)$orderItemId]:[
                'order_item_id'=>$orderItemId,'known_cost_amount'=>0,'estimated_cost_amount'=>0,'unknown_component_count'=>0,
                'cost_status'=>'unknown','recipe_version_id'=>null,'recipe_version_no'=>null,'components'=>[],
            ];
            $linePayable=(int)$calcLine['menu_line_amount']-(int)$calcLine['benefit_amount']-(int)($calcLine['discount_amount']??0);
            $this->repository->insertLineTx([
                'consumption_id'=>$consumptionId,'order_item_id'=>$orderItemId,'item_id'=>(int)$orderLine['item_id'],
                'item_name_snapshot'=>(string)$orderLine['item_name'],'quantity'=>(int)$orderLine['quantity'],'menu_unit_price'=>(int)$orderLine['unit_price'],
                'menu_line_amount'=>(int)$calcLine['menu_line_amount'],'benefit_amount'=>(int)$calcLine['benefit_amount'],
                'discount_amount'=>(int)($calcLine['discount_amount']??0),'payable_amount'=>$linePayable,
                'known_cost_amount'=>max(0,(int)($costLine['known_cost_amount']??0)),
                'calculation_snapshot_json'=>self::json([
                    'posting_version'=>self::POSTING_VERSION,'document_snapshot_sha256'=>(string)($calculation['snapshot_sha256']??''),
                    'line_index'=>$i,'line'=>$calcLine,'inventory_cost_snapshot'=>$costLine,
                ]),
            ]);
        }

        $charge=$this->accounts->chargeConsumptionTx($consumptionId,$actorId,$occurredAt);
        $printJobId=$this->printing->enqueueOrderTx((int)$order['order_id'],$actorId);
        $this->audit('staff_consumption.posted','staff_consumption',$consumptionId,$actor,[
            'consumer_personnel_id'=>$personnelId,'consumer_name_snapshot'=>(string)($personnel['display_name']??''),
            'order_id'=>(int)$order['order_id'],'order_context'=>'staff_consumption','menu_value_amount'=>$menuValue,
            'benefit_amount'=>$benefit,'discount_amount'=>$discount,'payable_amount'=>$payable,'zero_payable'=>$payable===0,
            'known_cost_amount'=>$knownCost,'inventory_cost_snapshot_version'=>(string)($costSummary['snapshot_version']??''),
            'print_job_id'=>$printJobId,'calculation_snapshot_sha256'=>(string)($calculation['snapshot_sha256']??''),
            'staff_account_charge_id'=>$charge['id']??null,'staff_account_balance_after'=>$charge['balance_after']??null,
        ]);

        return [
            'success'=>true,'duplicate'=>false,'consumption_id'=>$consumptionId,'public_code'=>$publicCode,
            'order_id'=>(int)$order['order_id'],'order_number'=>(int)$order['order_number'],'consumer_personnel_id'=>$personnelId,
            'recorded_by_user_id'=>$actorId,'menu_value_amount'=>$menuValue,'benefit_amount'=>$benefit,'discount_amount'=>$discount,
            'payable_amount'=>$payable,'zero_payable'=>$payable===0,'known_cost_amount'=>$knownCost,'print_job_id'=>$printJobId,
            'business_date'=>(string)$order['business_date'],'business_shift_key'=>(string)$order['business_shift_key'],'calculation_snapshot_sha256'=>(string)($calculation['snapshot_sha256']??''),
            'staff_account_charge_id'=>$charge['id']??null,'staff_account_balance_after'=>$charge['balance_after']??null,
        ];
    }

    private function assertDuplicateOwnership(array $row,int $actorId,int $personnelId): void
    {
        if((int)$row['consumer_personnel_id']!==$personnelId||(int)$row['recorded_by_user_id']!==$actorId||(string)($row['order_context']??'')!=='staff_consumption')
            throw new StaffConsumptionException('idempotency_conflict','شناسه این ثبت قبلاً برای مصرف دیگری استفاده شده است.',409);
    }

    private function duplicateResult(array $row): array
    {
        return [
            'success'=>true,'duplicate'=>true,'consumption_id'=>(int)$row['id'],'public_code'=>(string)$row['public_code'],
            'order_id'=>(int)$row['order_id'],'order_number'=>(int)$row['business_order_number'],'consumer_personnel_id'=>(int)$row['consumer_personnel_id'],
            'recorded_by_user_id'=>(int)$row['recorded_by_user_id'],'menu_value_amount'=>(int)$row['menu_value_amount'],
            'benefit_amount'=>(int)$row['benefit_amount'],'discount_amount'=>(int)$row['discount_amount'],'payable_amount'=>(int)$row['payable_amount'],
            'known_cost_amount'=>(int)($row['known_cost_amount']??0),'zero_payable'=>(int)$row['payable_amount']===0,'business_date'=>(string)$row['business_date'],'business_shift_key'=>(string)$row['business_shift_key'],
            'staff_account_charge_id'=>isset($row['staff_account_charge_id'])&&$row['staff_account_charge_id']!==null?(int)$row['staff_account_charge_id']:null,
            'staff_account_balance_after'=>isset($row['staff_account_balance_after'])&&$row['staff_account_balance_after']!==null?(int)$row['staff_account_balance_after']:null,
        ];
    }

    private function assertLineMatch(array $orderLine,array $calcLine,int $index): void
    {
        if((int)($orderLine['item_id']??0)!==(int)($calcLine['item_id']??0)||
           (int)($orderLine['category_id']??0)!==(int)($calcLine['category_id']??0)||
           (int)($orderLine['unit_price']??-1)!==(int)($calcLine['unit_price']??-2)||
           (int)($orderLine['quantity']??0)!==(int)($calcLine['quantity']??0)||
           (int)($orderLine['line_total']??-1)!==(int)($calcLine['menu_line_amount']??-2))
            throw new StaffConsumptionException('posting_line_mismatch','ردیف شماره '.MoneyDisplay::digits((string)($index+1)).' سفارش با Snapshot مزایا هم‌خوان نیست.',500);
    }

    private function singleStoredOverrideId(array $lines): ?int
    {
        $ids=[];
        foreach($lines as $line){
            $r=is_array($line['benefit_resolution']??null)?$line['benefit_resolution']:[];
            if((string)($r['source']??'')==='personnel_override'&&(int)($r['source_id']??0)>0)$ids[(int)$r['source_id']]=true;
        }
        $keys=array_keys($ids);
        return count($keys)===1?(int)$keys[0]:null;
    }


    private function assertModuleEnabledTx(): void
    {
        $q=$this->pdo->query("SELECT setting_value FROM settings WHERE setting_key='module.staff_consumption.enabled' LIMIT 1 FOR UPDATE");
        $v=$q->fetchColumn();
        $enabled=$v===false||$v===null||in_array(strtolower(trim((string)$v)),['1','true','yes','on'],true);
        if(!$enabled)throw new StaffConsumptionException('staff_consumption_disabled','مصرف پرسنل غیرفعال است؛ ثبت مصرف تازه انجام نمی‌شود.',409);
    }

    private function clientToken(mixed $value): string
    {
        $raw=trim((string)$value);
        if(!preg_match('/^[A-Za-z0-9-]{16,74}$/',$raw))throw new StaffConsumptionException('invalid_request_token','شناسه امن ثبت مصرف معتبر نیست؛ صفحه را تازه کن.',422);
        return 'sc-'.$raw;
    }

    private function occurredAt(mixed $value): string
    {
        $raw=trim((string)($value??''));
        if($raw==='')return date('Y-m-d H:i:s');
        $dt=\DateTimeImmutable::createFromFormat('!Y-m-d H:i:s',$raw);
        if($dt===false||$dt->format('Y-m-d H:i:s')!==$raw)throw new StaffConsumptionException('occurred_at_invalid','زمان ثبت مصرف معتبر نیست.',422);
        return $raw;
    }

    private function audit(string $action,string $entityType,int $entityId,array $actor,array $details): void
    {
        $this->pdo->prepare('INSERT INTO audit_log(actor_user_id,actor_display_name_snapshot,action,entity_type,entity_id,details_json) VALUES(?,?,?,?,?,?)')
            ->execute([(int)$actor['id'],(string)($actor['display_name']??''),$action,$entityType,(string)$entityId,self::json($details)]);
    }

    private static function json(array $value): string
    {
        return json_encode($value,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR);
    }
}
