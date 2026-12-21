<?php
declare(strict_types=1);

namespace Sokna\Local\Domain\Finance;

use PDO;
use Sokna\Local\Core\Capabilities;
use Sokna\Local\Core\IdentityRepository;
use Sokna\Local\Core\TimeAuthority;
use Sokna\Local\Domain\Orders\BusinessClock;
use Sokna\Local\Domain\Tax\TaxService;
use Sokna\Local\Domain\Integrations\SubscriberService;
use Sokna\Local\Domain\Printing\PrintService;
use Throwable;

final class SettlementService
{
    public function __construct(
        private readonly PDO $pdo,
        private readonly IdentityRepository $identity,
        private readonly Capabilities $capabilities,
        private readonly BusinessClock $clock,
        private readonly TimeAuthority $time,
        private readonly FinancialPeriodService $periods,
        private readonly TaxService $tax,
        private readonly SubscriberService $subscribers,
        private readonly PrintService $printing,
        private readonly bool $accommodationEnabled=true,
    ) {}

    public function account(int $sessionId): array
    {
        $this->pdo->beginTransaction();
        try{
            $account=$this->accountTx($sessionId);
            $account['followup_events']=$this->followupEventsTx($sessionId);
            $this->pdo->commit();
            return $account;
        }catch(Throwable $e){
            if($this->pdo->inTransaction())$this->pdo->rollBack();
            throw $e;
        }
    }

    /** A read-only result for a possibly committed, idempotent settlement request.
     * Missing record must NOT be interpreted as proof that an in-flight POST will never commit.
     */
    public function requestStatus(int $sessionId,string $requestId,array $user): array
    {
        $this->assertCashier($user);
        if($sessionId<1)throw new SettlementException('invalid_session','حساب میز معتبر نیست.',422);
        $requestId=self::requestId($requestId);
        $q=$this->pdo->prepare('SELECT id,session_id,destination,status,invoice_number,closes_session FROM settlement_records WHERE request_id=? LIMIT 1');
        $q->execute([$requestId]);
        $row=$q->fetch(PDO::FETCH_ASSOC);
        if(!is_array($row))return ['state'=>'unconfirmed','session_id'=>$sessionId];
        if((int)$row['session_id']!==$sessionId)
            throw new SettlementStateConflict('request_id_conflict','شناسه درخواست مربوط به این حساب نیست.',409);
        if((string)$row['status']!=='completed')return ['state'=>'requires_review','session_id'=>$sessionId];
        // A later reversal must not be presented as a still-final payment.
        $rev=$this->pdo->prepare("SELECT id FROM settlement_records WHERE (reverses_settlement_id=? OR partial_reversal_source_id=?) AND status='reversal' LIMIT 1");
        $rev->execute([(int)$row['id'],(int)$row['id']]);
        if(is_array($rev->fetch(PDO::FETCH_ASSOC)))return ['state'=>'requires_review','session_id'=>$sessionId];
        return [
            'state'=>'committed','session_id'=>$sessionId,
            'result'=>[
                'settlement_id'=>(int)$row['id'],
                'session_id'=>(int)$row['session_id'],
                'destination'=>(string)$row['destination'],
                'invoice_number'=>(string)$row['invoice_number'],
                'closes_session'=>(int)$row['closes_session']===1,
            ],
        ];
    }

    public function markRecoveryRequired(array $data,array $user): array
    {
        $this->pdo->beginTransaction();
        try{
            $actor=$this->assertCashier($user);
            $sessionId=(int)($data['session_id']??0);
            if($sessionId<1)throw new SettlementException('invalid_session','حساب میز معتبر نیست.',422);
            $session=$this->sessionTx($sessionId);
            if(!in_array((string)$session['status'],['active','pending'],true))throw new SettlementStateConflict('session_closed','این حساب دیگر قابل پیگیری نیست.',409);
            if(!empty($session['service_detached_at'])){
                $this->pdo->commit();
                return ['session_id'=>$sessionId,'eligible'=>false,'already_detached'=>true];
            }
            $destination=trim((string)($data['destination']??''));
            if(!in_array($destination,['direct','subscriber','accommodation'],true))throw new SettlementException('invalid_destination','روش تسویه معتبر نیست.',422);
            $code=trim((string)($data['code']??''));
            $message=trim((string)($data['message']??''));
            $status=(int)($data['status']??0);
            if(!$this->isRecoveryWorthySignal($destination,$code,$message,$status))
                throw new SettlementStateConflict('recovery_not_required','این خطا نیازمند آزادسازی میز برای پیگیری مالی نیست.',409);
            $details=['destination'=>$destination,'code'=>mb_substr($code!==''?$code:'operational_failure',0,100),'message'=>mb_substr($message!==''?$message:'تسویه کامل نشد.',0,300),'status'=>$status];
            $latest=$this->latestRecoveryStateTx($sessionId);
            if(($latest['state']??'')==='required'&&($latest['destination']??'')===$destination&&($latest['code']??'')===$details['code']){
                $this->pdo->commit();
                return ['session_id'=>$sessionId,'eligible'=>true,'idempotent'=>true]+$details;
            }
            $this->audit('settlement.recovery_required','table_session',$sessionId,(int)$actor['id'],$details);
            $this->pdo->commit();
            return ['session_id'=>$sessionId,'eligible'=>true,'idempotent'=>false]+$details;
        }catch(Throwable $e){if($this->pdo->inTransaction())$this->pdo->rollBack();throw $e;}
    }

    public function detachForFollowup(array $data,array $user): array
    {
        $ownsTransaction=!$this->pdo->inTransaction();if($ownsTransaction)$this->pdo->beginTransaction();
        try{
            $actor=$this->assertCashier($user);$sessionId=(int)($data['session_id']??0);if($sessionId<1)throw new SettlementException('invalid_session','حساب میز معتبر نیست.',422);
            $account=$this->accountTx($sessionId);$this->assertExpected($account,(int)($data['expected_session_id']??0),(int)($data['expected_remaining_total']??-1),(string)($data['expected_signature']??''));
            $session=$account['session'];if(!empty($session['service_detached_at'])){$account['followup_events']=$this->followupEventsTx($sessionId);if($ownsTransaction)$this->pdo->commit();return ['detached'=>true,'idempotent'=>true,'account'=>$account];}
            $recovery=$this->latestRecoveryStateTx($sessionId);
            if(($recovery['state']??'')!=='required')throw new SettlementStateConflict('settlement_recovery_required','آزاد کردن میز فقط پس از خطای عملیاتی در تسویه در دسترس است.',409);
            if((int)$account['remaining_total']<1)throw new SettlementStateConflict('nothing_remaining','این حساب مانده‌ای برای پیگیری ندارد.',409);
            $pending=$this->pdo->prepare("SELECT COUNT(*) FROM orders WHERE session_id=? AND status IN('pending_approval','new')");$pending->execute([$sessionId]);if((int)$pending->fetchColumn()>0)throw new SettlementStateConflict('pending_orders_exist','قبل از آزاد کردن میز، سفارش‌های منتظر را تعیین تکلیف کنید.',409);
            $draft=$this->pdo->prepare("SELECT COUNT(*) FROM table_drafts WHERE table_id=? AND state='active'");$draft->execute([(int)$session['table_id']]);if((int)$draft->fetchColumn()>0)throw new SettlementStateConflict('active_draft_exists','قبل از آزاد کردن میز، سفارش موقت این میز را تعیین تکلیف کنید.',409);
            $reason=trim((string)($data['reason']??''));if($reason==='')$reason='پیگیری تسویه پس از آزادسازی میز';$reason=mb_substr($reason,0,300);
            $destination=trim((string)($data['destination']??($recovery['destination']??($session['followup_settlement_destination']??''))));if($destination!==''&&!in_array($destination,['direct','subscriber','accommodation'],true))throw new SettlementException('invalid_destination','روش پیگیری تسویه معتبر نیست.',422);
            if($destination==='accommodation'&&!$this->accommodationEnabled&&($recovery['destination']??$session['followup_settlement_destination']??null)!=='accommodation')throw new SettlementStateConflict('integration_disabled','امکان اقامتگاه غیرفعال است.',409);
            $this->pdo->prepare("UPDATE table_sessions SET live_table_guard=NULL,service_detached_at=NOW(),service_detached_by_user_id=?,service_detach_reason=?,followup_settlement_destination=NULLIF(?,''),followup_settlement_updated_at=NOW(),followup_settlement_updated_by_user_id=? WHERE id=? AND status IN('active','pending')")->execute([(int)$actor['id'],$reason,$destination,(int)$actor['id'],$sessionId]);
            $this->pdo->prepare("UPDATE waiter_calls SET status='cancelled',active_table_guard=NULL,cancelled_at=COALESCE(cancelled_at,NOW()),cancel_reason=COALESCE(cancel_reason,'settlement_followup'),cancelled_by_user_id=COALESCE(cancelled_by_user_id,?) WHERE session_id=? AND status IN('new','accepted')")->execute([(int)$actor['id'],$sessionId]);
            $this->insertFollowupEventTx($sessionId,'detached',null,$destination!==''?$destination:null,$reason,(int)$actor['id']);
            $this->audit('settlement.followup_detached','table_session',$sessionId,(int)$actor['id'],['table_id'=>(int)$session['table_id'],'reason'=>$reason,'destination'=>$destination?:null]);
            $account=$this->accountTx($sessionId);$account['followup_events']=$this->followupEventsTx($sessionId);if($ownsTransaction)$this->pdo->commit();return ['detached'=>true,'idempotent'=>false,'account'=>$account];
        }catch(Throwable $e){if($ownsTransaction&&$this->pdo->inTransaction())$this->pdo->rollBack();throw $e;}
    }

    public function setFollowupDestination(int $sessionId,string $destination,array $user): array
    {
        $ownsTransaction=!$this->pdo->inTransaction();if($ownsTransaction)$this->pdo->beginTransaction();
        try{
            $actor=$this->assertCashier($user);if($sessionId<1)throw new SettlementException('invalid_session','حساب میز معتبر نیست.',422);$destination=trim($destination);if(!in_array($destination,['direct','subscriber','accommodation'],true))throw new SettlementException('invalid_destination','روش تسویه معتبر نیست.',422);
            $session=$this->sessionTx($sessionId);if(!in_array((string)$session['status'],['active','pending'],true))throw new SettlementStateConflict('session_closed','این حساب دیگر قابل پیگیری نیست.',409);if(empty($session['service_detached_at']))throw new SettlementStateConflict('followup_not_detached','این حساب هنوز به میز فعال متصل است.',409);
            $from=trim((string)($session['followup_settlement_destination']??''));if($destination==='accommodation'&&$from!==$destination&&!$this->accommodationEnabled)throw new SettlementStateConflict('integration_disabled','امکان اقامتگاه غیرفعال است.',409);if($from===$destination){if($ownsTransaction)$this->pdo->commit();return ['session_id'=>$sessionId,'destination'=>$destination,'idempotent'=>true];}
            $this->pdo->prepare('UPDATE table_sessions SET followup_settlement_destination=?,followup_settlement_updated_at=NOW(),followup_settlement_updated_by_user_id=? WHERE id=?')->execute([$destination,(int)$actor['id'],$sessionId]);
            $this->insertFollowupEventTx($sessionId,'method_changed',$from!==''?$from:null,$destination,'تغییر روش تسویه در پیگیری',(int)$actor['id']);
            $this->audit('settlement.followup_destination_changed','table_session',$sessionId,(int)$actor['id'],['from'=>$from?:null,'to'=>$destination]);
            if($ownsTransaction)$this->pdo->commit();return ['session_id'=>$sessionId,'destination'=>$destination,'idempotent'=>false];
        }catch(Throwable $e){if($ownsTransaction&&$this->pdo->inTransaction())$this->pdo->rollBack();throw $e;}
    }

    /**
     * A customer-facing, explicitly NON-FISCAL open-account slip.
     * It must never allocate an invoice number, settle an item, change tax,
     * or touch payment/account state. Idempotency is print-queue only.
     */
    public function printOpenAccount(int $sessionId,int $expectedRemainingTotal,string $expectedSignature,string $requestId,array $user,bool $remotePrint=false): array
    {
        $ownsTransaction=!$this->pdo->inTransaction();if($ownsTransaction)$this->pdo->beginTransaction();
        try{
            $actor=$this->assertCashier($user);
            if($sessionId<1)throw new SettlementException('invalid_session','حساب میز معتبر نیست.',422);
            $requestId=self::requestId($requestId);
            // Serialize all preview admissions on the same session, before locking any job row.
            $this->sessionTx($sessionId);
            // A lost response never creates a second paper job for the same request.
            $key='account:preview:session:'.$sessionId.':'.$requestId;
            $old=$this->pdo->prepare('SELECT id,status,entity_type,entity_id,requested_by_user_id FROM print_jobs WHERE idempotency_key=? LIMIT 1 FOR UPDATE');
            $old->execute([$key]);$existing=$old->fetch(PDO::FETCH_ASSOC);
            if(is_array($existing)){
                if((string)$existing['entity_type']!=='account_preview'||(string)$existing['entity_id']!==(string)$sessionId||
                   (int)$existing['requested_by_user_id']!==(int)$actor['id'])
                    throw new SettlementStateConflict('print_request_conflict','شناسه درخواست چاپ قبلاً استفاده شده است.',409);
                if($ownsTransaction)$this->pdo->commit();
                return ['job_id'=>(int)$existing['id'],'status'=>(string)$existing['status'],'duplicate'=>true,'session_id'=>$sessionId,'document_role'=>'account_preview'];
            }
            $account=$this->accountTx($sessionId);
            $this->assertExpected($account,$sessionId,$expectedRemainingTotal,$expectedSignature);
            if((int)$account['remaining_total']<1)throw new SettlementStateConflict('nothing_remaining','این حساب مانده‌ای برای صورتحساب اولیه ندارد.',409);
            if(!empty($account['session']['service_detached_at']))throw new SettlementStateConflict('followup_detached','این حساب از میز جدا شده و برای پیگیری مالی است.',409);
            $job=$this->printing->enqueueOpenAccountPreviewTx($account,(int)$actor['id'],$requestId,$remotePrint);
            $this->audit('settlement.open_account_preview_requested','table_session',$sessionId,(int)$actor['id'],[
                'request_id'=>$requestId,'job_id'=>$job['job_id']??null,'print_status'=>$job['status']??null,
                'remaining_total'=>(int)$account['remaining_total'],'document_role'=>'account_preview'
            ]);
            if($ownsTransaction)$this->pdo->commit();
            return $job+['session_id'=>$sessionId,'document_role'=>'account_preview'];
        }catch(Throwable $e){if($ownsTransaction&&$this->pdo->inTransaction())$this->pdo->rollBack();throw $e;}
    }

    public function reprintReceipt(int $settlementId,string $requestId,array $user,bool $remotePrint=false): array
    {
        $ownsTransaction=!$this->pdo->inTransaction();if($ownsTransaction)$this->pdo->beginTransaction();
        try{
            $actor=$this->assertCashier($user);if($settlementId<1)throw new SettlementException('invalid_settlement','فاکتور معتبر نیست.',422);
            $requestId=self::requestId($requestId);$job=$this->printing->enqueueSettlementReprintTx($settlementId,(int)$actor['id'],$requestId,$remotePrint);
            $this->audit('settlement.receipt_reprint_requested','settlement',$settlementId,(int)$actor['id'],['request_id'=>$requestId,'print_job_id'=>$job['job_id']??null,'print_status'=>$job['status']??null]);
            if($ownsTransaction)$this->pdo->commit();return $job;
        }catch(Throwable $e){if($ownsTransaction&&$this->pdo->inTransaction())$this->pdo->rollBack();throw $e;}
    }

    public function setDiscount(int $sessionId,?string $type,int $value,array $user,string $expectedSignature=''): array
    {
        $ownsTransaction=!$this->pdo->inTransaction();if($ownsTransaction)$this->pdo->beginTransaction();
        try{
            $actor=$this->assertCashier($user);
            $this->assertNoPendingPartialExternalTx($sessionId);
            if($sessionId>0&&$this->hasActiveItemizedTx($sessionId)){
                $result=$this->applyRemainingDiscountTx($sessionId,$type,$value,$actor,$expectedSignature);
            }else{
                $result=$this->applyDiscountTx($sessionId,$type,$value,$actor,'settlement.discount_updated',[]);
            }
            if($ownsTransaction)$this->pdo->commit();
            return $result;
        }catch(Throwable $e){
            if($ownsTransaction&&$this->pdo->inTransaction())$this->pdo->rollBack();
            throw $e;
        }
    }

    public function previewDiscount(int $sessionId,?string $type,int $value,array $user): array
    {
        $this->pdo->beginTransaction();
        try{
            $this->assertCashier($user);
            if($sessionId<1)throw new SettlementException('invalid_session','حساب میز معتبر نیست.',422);
            if($this->hasActiveItemizedTx($sessionId)){
                $account=$this->accountTx($sessionId);
                $plan=$this->remainingDiscountPlanTx($account,$type,$value);
                $this->pdo->commit();
                return $plan['preview']+['expected_signature'=>(string)$account['signature'],'remaining_only'=>true];
            }
            $account=$this->accountTx($sessionId);
            if(!empty($account['session']['remaining_discount_grant']))
                throw new SettlementStateConflict('remaining_discount_exists','تخفیف مانده قبلاً ثبت شده است؛ اصلاح آن از مسیر مسئول مالی انجام می‌شود.',409);
            $type=$type===null||trim($type)===''?null:trim($type);
            if($type!==null&&!in_array($type,['percent','fixed'],true))
                throw new SettlementException('invalid_discount','نوع تخفیف معتبر نیست.',422);
            $subtotal=(int)($account['subtotal']??0);$value=max(0,$value);
            if($type==='percent'&&$value>100)
                throw new SettlementException('invalid_discount','درصد تخفیف نمی‌تواند بیشتر از صد باشد.',422);
            if($type==='fixed'&&$value>$subtotal)
                throw new SettlementException('invalid_discount','تخفیف ثابت نمی‌تواند بیشتر از جمع فاکتور باشد.',422);
            if($type===null)$value=0;
            $discount=self::discountAmount($subtotal,$type,$value);
            $calculated=TaxService::calculateAccountLinesByOrigin((array)($account['items']??[]),$type,$value);
            $this->pdo->commit();
            return [
                'session_id'=>$sessionId,'discount_type'=>$type,'discount_value'=>$value,'subtotal'=>(int)$calculated['subtotal'],
                'discount_amount'=>(int)$calculated['discount'],'net'=>(int)$calculated['net'],'taxable'=>(int)$calculated['taxable'],
                'tax'=>(int)$calculated['tax'],'total'=>(int)$calculated['total'],
            ];
        }catch(Throwable $e){
            if($this->pdo->inTransaction())$this->pdo->rollBack();
            throw $e;
        }
    }

    /** One post-payment discount is allocated only to unpaid units at the time of grant.
     * No mutation of table_sessions.discount_* or settlement_record_lines is permitted.
     * A second grant, removal, or reversal must use a separately audited financial
     * adjustment feature; this bounded workflow deliberately fails closed.
     */
    private function remainingDiscountPlanTx(array $account,?string $type,int $value,bool $allowZero=false): array
    {
        $session=$account['session'];$sessionId=(int)$session['id'];
        if(!empty($session['remaining_discount_grant']))
            throw new SettlementStateConflict('remaining_discount_exists','تخفیف مانده این حساب قبلاً ثبت شده است؛ برای اصلاح آن از مسئول مالی کمک بگیرید.',409);
        if((int)($account['receipt_count']??0)<1)
            throw new SettlementStateConflict('no_partial_payment','هنوز پرداخت آیتمی قطعی برای حساب وجود ندارد.',409);
        // An earlier invoice-wide discount is already allocated between paid and
        // unpaid units by accountTx. An *additional* grant may only discount the
        // still-unpaid net portion; paid receipt snapshots are immutable.
        $type=$type===null?null:trim($type);
        $zeroCorrection=$allowZero&&$type===null&&$value===0;
        if(!$zeroCorrection&&(!in_array($type,['percent','fixed'],true)||$value<1||($type==='percent'&&$value>100)))
            throw new SettlementException('invalid_discount','مقدار یا نوع تخفیف مانده معتبر نیست.',422);
        // The displayed gross unpaid subtotal includes the previous invoice
        // discount. Subtract ONLY its outstanding share; never rebalance or
        // rewrite already paid invoice lines.
        $base=(int)$account['remaining_subtotal']-(int)$account['remaining_discount'];
        if($base<1)throw new SettlementStateConflict('nothing_remaining','مانده خالصی برای تخفیف وجود ندارد.',409);
        $amount=$zeroCorrection?0:self::discountAmount($base,$type,$value);
        if(($type==='fixed'&&$value>$base)||(!$zeroCorrection&&$amount<1)||$amount>$base)
            throw new SettlementException('invalid_discount','مبلغ تخفیف باید مثبت و حداکثر برابر مانده پرداخت‌نشده باشد.',422);
        $eligible=[];$originalBy=[];$unpaidNetSum=0;
        foreach($account['items'] as $line){
            $qty=(int)$line['remaining_quantity'];if($qty<1)continue;
            $originalPendingDiscount=(int)$line['invoice_discount_amount']-(int)$line['paid_discount_amount'];
            $pendingNet=(int)$line['unit_price']*$qty-$originalPendingDiscount;
            if($originalPendingDiscount<0||$pendingNet<0)
                throw new SettlementStateConflict('paid_allocation_changed','سهم تخفیف اقلام پرداخت‌شده معتبر نیست.',409);
            if($pendingNet<1)continue;
            $unpaidNetSum+=$pendingNet;
            // One synthetic unit represents the already-discounted unpaid net.
            // TaxService redistributes just the NEW reduction, using stable item IDs.
            $eligible[]=['order_item_id'=>(int)$line['id'],'quantity'=>1,'unit_price'=>$pendingNet,
                'gross_amount'=>$pendingNet,'tax_policy_snapshot'=>(string)$line['tax_policy_snapshot'],
                'tax_rate_bps_snapshot'=>(int)$line['tax_rate_bps_snapshot']];
            $originalBy[(int)$line['id']]=$line;
        }
        if($eligible===[])throw new SettlementStateConflict('nothing_remaining','قلم قابل تخفیفی وجود ندارد.',409);
        if($unpaidNetSum!==$base)
            throw new SettlementStateConflict('discount_allocation_mismatch','جمع خالص اقلام پرداخت‌نشده با حساب یکسان نیست.',409);
        $allocated=TaxService::calculateInvoiceLines($eligible,$amount);
        if((int)$allocated['subtotal']!==$base||(int)$allocated['discount']!==$amount)
            throw new SettlementStateConflict('discount_allocation_mismatch','تخصیص تخفیف با مانده حساب برابر نیست.',409);
        $rows=[];$tax=0;
        foreach($allocated['lines'] as $line){
            $id=(int)$line['order_item_id'];$old=$originalBy[$id];$paidTax=(int)($old['paid_tax_amount']??0);
            $paidTaxable=(int)($old['paid_taxable_amount']??0);
            $pendingNet=(int)$line['gross_amount']-(int)$line['invoice_discount_amount'];
            $taxTotal=$paidTax+(int)$line['invoice_tax_amount'];
            $taxableTotal=$paidTaxable+(int)$line['invoice_taxable_amount'];
            $rows[]=['order_item_id'=>$id,'quantity_snapshot'=>(int)$old['quantity'],
                'paid_quantity_at_grant'=>(int)$old['paid_quantity'],
                'original_discount_snapshot'=>(int)$old['invoice_discount_amount'],
                'discount_amount'=>(int)$line['invoice_discount_amount'],
                'invoice_tax_after_grant'=>$taxTotal,'invoice_taxable_after_grant'=>$taxableTotal];
            $tax+=(int)$line['invoice_tax_amount'];
        }
        $net=$base-$amount;
        return ['preview'=>['session_id'=>$sessionId,'discount_type'=>$type,'discount_value'=>$value,
                'subtotal'=>$base,'discount_amount'=>$amount,'net'=>$net,'tax'=>$tax,'total'=>$net+$tax],
            'allocations'=>$rows];
    }

    private function applyRemainingDiscountTx(int $sessionId,?string $type,int $value,array $actor,string $expectedSignature): array
    {
        if($expectedSignature===''||!preg_match('/^[0-9a-f]{64}$/D',$expectedSignature))
            throw new SettlementStateConflict('discount_preview_required','پیش‌نمایش تازه تخفیف لازم است؛ حساب را دوباره باز کنید.',409);
        $account=$this->accountTx($sessionId);
        if(!hash_equals((string)$account['signature'],$expectedSignature))
            throw new SettlementStateConflict('discount_account_changed','مانده حساب پس از پیش‌نمایش تغییر کرده است؛ دوباره محاسبه کنید.',409);
        $plan=$this->remainingDiscountPlanTx($account,$type,$value);
        $preview=$plan['preview'];
        $insert=$this->pdo->prepare('INSERT INTO remaining_account_discount_grants(session_id,discount_type,discount_value,base_unpaid_subtotal,discount_amount,actor_user_id,paid_receipt_count_at_grant,paid_max_settlement_id_at_grant,paid_total_at_grant) VALUES(?,?,?,?,?,?,?,?,?)');
        $insert->execute([$sessionId,$preview['discount_type'],$preview['discount_value'],$preview['subtotal'],$preview['discount_amount'],(int)$actor['id'],
            (int)$account['receipt_count'],(int)($account['receipts'][0]['id']??0),(int)$account['paid_total']]);
        $grantId=(int)$this->pdo->lastInsertId();
        $lineInsert=$this->pdo->prepare('INSERT INTO remaining_account_discount_lines(grant_id,order_item_id,quantity_snapshot,paid_quantity_at_grant,original_discount_snapshot,discount_amount,invoice_tax_after_grant,invoice_taxable_after_grant) VALUES(?,?,?,?,?,?,?,?)');
        foreach($plan['allocations'] as $line)$lineInsert->execute([$grantId,$line['order_item_id'],$line['quantity_snapshot'],
            $line['paid_quantity_at_grant'],$line['original_discount_snapshot'],$line['discount_amount'],
            $line['invoice_tax_after_grant'],$line['invoice_taxable_after_grant']]);
        $this->invalidateRemainingDiscountProjectionTx($sessionId);
        $this->audit('settlement.remaining_discount_granted','table_session',$sessionId,(int)$actor['id'],[
            'grant_id'=>$grantId,'discount_type'=>$type,'discount_value'=>$value,
            'discount_amount'=>$preview['discount_amount'],'unpaid_subtotal_before'=>$preview['subtotal'],
            'unpaid_total_after'=>$preview['total'],'prior_receipts_kept'=>true]);
        $after=$this->accountTx($sessionId);
        if((int)$after['remaining_total']!==(int)$preview['total'])
            throw new SettlementStateConflict('discount_readback_mismatch','مانده مالی پس از ثبت با پیش‌نمایش مطابقت ندارد؛ تغییر برگشت داده شد.',409);
        return ['session_id'=>$sessionId,'discount_type'=>$type,'discount_value'=>$value,
            'discount_amount'=>(int)$preview['discount_amount'],'remaining_total'=>(int)$after['remaining_total'],
            'remaining_only'=>true,'grant_id'=>$grantId];
    }

    /** A candidate adjustment replaces the unpaid-only grant, never a paid receipt.
     * There is deliberately no automatic refund: completed receipts must use the
     * existing reversal ledger, not a discount reallocation.
     */
    public function previewRemainingDiscountCorrection(int $sessionId,?string $type,int $value,array $user): array
    {
        $this->pdo->beginTransaction();
        try{
            $actor=$this->assertCashier($user);
            if((string)($actor['role']??'')!=='admin')
                throw new SettlementException('discount_correction_forbidden','اصلاح تخفیف ثبت‌شده فقط برای مدیر مجاز است.',403);
            $current=$this->accountTx($sessionId);
            $this->assertRemainingCorrectionSafeTx($current);
            $baseline=$this->accountTx($sessionId,true);
            $plan=$this->remainingDiscountPlanTx($baseline,$type,$value,true);
            $this->assertSameRemainingDiscountCohortTx((int)$current['session']['remaining_discount_grant']['id'],$plan['allocations']);
            $this->pdo->commit();
            return $plan['preview']+[
                'expected_signature'=>(string)$current['signature'],
                'remaining_only'=>true,
                'replaces_grant_id'=>(int)$current['session']['remaining_discount_grant']['id'],
                'previous_discount_amount'=>(int)$current['session']['remaining_discount_grant']['amount'],
                'correction_requires_reason'=>true,
            ];
        }catch(Throwable $e){if($this->pdo->inTransaction())$this->pdo->rollBack();throw $e;}
    }

    /** Read-only reconciliation of an uncertain correction POST.
     * A missing row can mean an in-flight request: never instruct a repeat POST.
     * Role and account ownership are verified even for an unknown request id.
     */
    public function remainingDiscountCorrectionStatus(int $sessionId,string $requestId,array $user): array
    {
        $actor=$this->assertCashier($user);
        if((string)($actor['role']??'')!=='admin')
            throw new SettlementException('discount_correction_forbidden','استعلام اصلاحیه فقط برای مدیر مجاز است.',403);
        if($sessionId<1)throw new SettlementException('invalid_session','حساب میز معتبر نیست.',422);
        $requestId=self::requestId($requestId);
        return $this->remainingDiscountCorrectionState($sessionId,$requestId,false);
    }

    private function remainingDiscountCorrectionState(int $sessionId,string $requestId,bool $lock): array
    {
        $query=$this->pdo->prepare('SELECT r.id,r.grant_id,r.revision_no,r.discount_type,r.discount_value,r.discount_amount,r.remaining_total_after,g.session_id FROM remaining_account_discount_revisions r JOIN remaining_account_discount_grants g ON g.id=r.grant_id WHERE r.request_id=? LIMIT 1'.($lock?' FOR UPDATE':''));
        $query->execute([$requestId]);$row=$query->fetch(PDO::FETCH_ASSOC);
        if(!is_array($row)){
            if($this->isDiscountCorrectionAbandoned($sessionId,$requestId,$lock))
                return ['state'=>'abandoned','session_id'=>$sessionId,'request_id'=>$requestId,'retry_safe'=>false];
            return ['state'=>'unconfirmed','session_id'=>$sessionId,'request_id'=>$requestId,'retry_safe'=>false];
        }
        if((int)$row['session_id']!==$sessionId)
            throw new SettlementStateConflict('correction_request_conflict','شناسه درخواست متعلق به این حساب نیست.',409);
        return ['state'=>'committed','session_id'=>$sessionId,'request_id'=>$requestId,'retry_safe'=>false,'result'=>[
            'revision_id'=>(int)$row['id'],'grant_id'=>(int)$row['grant_id'],
            'revision_no'=>(int)$row['revision_no'],'discount_type'=>$row['discount_type']===null?null:(string)$row['discount_type'],
            'discount_value'=>(int)$row['discount_value'],'discount_amount'=>(int)$row['discount_amount'],
            'remaining_total_at_correction'=>(int)$row['remaining_total_after']]];
    }

    /** Permanent, account-scoped terminal decision in the existing recovery audit ledger.
     * No financial revision or payment is written. Never infer abandonment from elapsed time.
     * Both the terminal decision and every correction take the same session lock first.
     */
    public function abandonRemainingDiscountCorrection(int $sessionId,string $requestId,array $user): array
    {
        if($sessionId<1||!preg_match('/^remaining-discount-correction-[a-zA-Z0-9-]{8,66}$/D',$requestId))
            throw new SettlementException('invalid_request_id','شناسه پیگیری اصلاحیه معتبر نیست.',422);
        $ownsTransaction=!$this->pdo->inTransaction();if($ownsTransaction)$this->pdo->beginTransaction();
        try{
            $lock=$this->pdo->prepare('SELECT active,role FROM users WHERE id=? FOR UPDATE');
            $lock->execute([(int)($user['id']??0)]);$locked=$lock->fetch(PDO::FETCH_ASSOC);
            if(!is_array($locked)||!(bool)$locked['active']||(string)$locked['role']!=='admin')
                throw new SettlementException('discount_correction_forbidden','تعیین تکلیف اصلاحیه فقط برای مدیر مجاز است.',403);
            $actor=$this->assertCashier($user);
            $this->sessionTx($sessionId,true);
            $state=$this->remainingDiscountCorrectionState($sessionId,$requestId,true);
            if($state['state']==='unconfirmed'){
                $this->audit('settlement.remaining_discount_abandoned','discount_correction_request',$requestId,(int)$actor['id'],['session_id'=>$sessionId,'request_id'=>$requestId]);
                if(!$this->isDiscountCorrectionAbandoned($sessionId,$requestId,true))throw new \RuntimeException('correction_abandonment_not_persisted');
                $state=['state'=>'abandoned','session_id'=>$sessionId,'request_id'=>$requestId,'retry_safe'=>false];
            }
            if($ownsTransaction)$this->pdo->commit();return $state;
        }catch(Throwable $e){if($ownsTransaction&&$this->pdo->inTransaction())$this->pdo->rollBack();throw $e;}
    }

    private function isDiscountCorrectionAbandoned(int $sessionId,string $requestId,bool $lock): bool
    {
        $q=$this->pdo->prepare("SELECT details_json FROM audit_log WHERE entity_type='discount_correction_request' AND entity_id=? AND action='settlement.remaining_discount_abandoned' ORDER BY id".($lock?' FOR UPDATE':''));
        $q->execute([$requestId]);$found=false;
        foreach($q->fetchAll(PDO::FETCH_COLUMN) as $json){
            $details=json_decode((string)$json,true);
            if(!is_array($details)||(int)($details['session_id']??0)!==$sessionId||strcasecmp((string)($details['request_id']??''),$requestId)!==0)
                throw new SettlementStateConflict('correction_request_conflict','شناسه پیگیری متعلق به این حساب نیست یا نیاز به بررسی دارد.',409);
            $found=true;
        }
        return $found;
    }

    public function adjustRemainingDiscount(int $sessionId,?string $type,int $value,string $expectedSignature,string $reason,string $requestId,array $user): array
    {
        $reason=self::truncate(trim($reason),300);
        if(preg_match_all('/./us',$reason)<4)
            throw new SettlementException('discount_correction_reason_required','دلیل اصلاح تخفیف را با حداقل چهار حرف بنویسید.',422);
        $requestId=self::requestId($requestId);
        $ownsTransaction=!$this->pdo->inTransaction();if($ownsTransaction)$this->pdo->beginTransaction();
        try{
            // Serialize with admin account changes, including on the LAN receipt path.
            $lock=$this->pdo->prepare('SELECT active,role FROM users WHERE id=? FOR UPDATE');
            $lock->execute([(int)($user['id']??0)]);$locked=$lock->fetch(PDO::FETCH_ASSOC);
            if(!is_array($locked)||!(bool)$locked['active']||(string)$locked['role']!=='admin')
                throw new SettlementException('discount_correction_forbidden','اصلاح تخفیف ثبت‌شده فقط برای مدیر مجاز است.',403);
            $actor=$this->assertCashier($user);
            if((string)($actor['role']??'')!=='admin')
                throw new SettlementException('discount_correction_forbidden','اصلاح تخفیف ثبت‌شده فقط برای مدیر مجاز است.',403);
            // Current read under the same account lock as abandonment; an old delayed request cannot cross the terminal decision.
            $this->sessionTx($sessionId,true);
            $prior=$this->pdo->prepare('SELECT id,grant_id,discount_type,discount_value,discount_amount,remaining_total_after,reason FROM remaining_account_discount_revisions WHERE request_id=? LIMIT 1 FOR UPDATE');
            $prior->execute([$requestId]);$replay=$prior->fetch(PDO::FETCH_ASSOC);
            if(is_array($replay)){
                $g=$this->pdo->prepare('SELECT session_id FROM remaining_account_discount_grants WHERE id=?');
                $g->execute([(int)$replay['grant_id']]);
                if((int)$g->fetchColumn()!==$sessionId||
                   (string)($replay['discount_type']??'')!==(string)($type??'')||
                   (int)$replay['discount_value']!==$value||
                   (string)$replay['reason']!==$reason)
                    throw new SettlementStateConflict('correction_request_conflict','شناسه اصلاحیه قبلاً برای درخواست دیگری مصرف شده است.',409);
                if($ownsTransaction)$this->pdo->commit();
                return ['idempotent'=>true,'revision_id'=>(int)$replay['id'],
                    'grant_id'=>(int)$replay['grant_id'],'discount_amount'=>(int)$replay['discount_amount'],
                    'remaining_total_at_correction'=>(int)$replay['remaining_total_after']];
            }
            $this->assertNoPendingPartialExternalTx($sessionId);
            if($this->isDiscountCorrectionAbandoned($sessionId,$requestId,true))
                throw new SettlementStateConflict('discount_correction_abandoned','این درخواست اصلاحیه تعیین تکلیف و لغو شده است؛ ثبت آن مجاز نیست.',409);
            if(!preg_match('/^[0-9a-f]{64}$/D',$expectedSignature))
                throw new SettlementStateConflict('discount_preview_required','برای اصلاح تخفیف پیش‌نمایش معتبر لازم است.',409);
            $current=$this->accountTx($sessionId);
            if(!hash_equals((string)$current['signature'],$expectedSignature))
                throw new SettlementStateConflict('discount_account_changed','حساب پس از پیش‌نمایش تغییر کرده است.',409);
            $grant=$this->assertRemainingCorrectionSafeTx($current);
            $baseline=$this->accountTx($sessionId,true);
            $plan=$this->remainingDiscountPlanTx($baseline,$type,$value,true);
            $this->assertSameRemainingDiscountCohortTx((int)$grant['id'],$plan['allocations']);
            $preview=$plan['preview'];
            $number=$this->pdo->prepare('SELECT COALESCE(MAX(revision_no),0) FROM remaining_account_discount_revisions WHERE grant_id=?');
            $number->execute([(int)$grant['id']]);$revisionNo=(int)$number->fetchColumn()+1;
            $statement=$this->pdo->prepare('INSERT INTO remaining_account_discount_revisions(grant_id,revision_no,request_id,discount_type,discount_value,base_unpaid_subtotal,discount_amount,remaining_total_after,allocation_json,reason,actor_user_id) VALUES(?,?,?,?,?,?,?,?,?,?,?)');
            $statement->execute([(int)$grant['id'],$revisionNo,$requestId,$preview['discount_type'],$preview['discount_value'],
                $preview['subtotal'],$preview['discount_amount'],$preview['total'],
                json_encode($plan['allocations'],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR),
                $reason,(int)$actor['id']]);
            $revisionId=(int)$this->pdo->lastInsertId();
            $after=$this->accountTx($sessionId);
            if((int)$after['remaining_total']!==(int)$preview['total'])
                throw new SettlementStateConflict('discount_readback_mismatch','اصلاحیه با مانده حساب مطابقت ندارد و برگشت داده شد.',409);
            $this->invalidateRemainingDiscountProjectionTx($sessionId);
            $this->audit('settlement.remaining_discount_corrected','table_session',$sessionId,(int)$actor['id'],[
                'grant_id'=>(int)$grant['id'],'revision_id'=>$revisionId,'revision_no'=>$revisionNo,
                'previous_amount'=>(int)$current['session']['remaining_discount_grant']['amount'],
                'new_amount'=>(int)$preview['discount_amount'],'reason'=>$reason,
                'original_receipts_immutable'=>true]);
            if($ownsTransaction)$this->pdo->commit();
            return ['idempotent'=>false,'revision_id'=>$revisionId,'grant_id'=>(int)$grant['id'],
                'discount_amount'=>(int)$preview['discount_amount'],'remaining_total'=>(int)$after['remaining_total']];
        }catch(Throwable $e){if($ownsTransaction&&$this->pdo->inTransaction())$this->pdo->rollBack();throw $e;}
    }

    /** New items cannot silently join a grant's originally frozen unpaid cohort. */
    private function assertSameRemainingDiscountCohortTx(int $grantId,array $allocations): void
    {
        $q=$this->pdo->prepare('SELECT order_item_id FROM remaining_account_discount_lines WHERE grant_id=? ORDER BY order_item_id FOR UPDATE');
        $q->execute([$grantId]);$original=array_map('intval',$q->fetchAll(PDO::FETCH_COLUMN));
        $current=array_map(static fn(array $line):int=>(int)$line['order_item_id'],$allocations);
        sort($original,SORT_NUMERIC);sort($current,SORT_NUMERIC);
        if(!$original||$original!==$current)
            throw new SettlementStateConflict('discount_cohort_changed','اقلام پرداخت‌نشده از زمان تخفیف تغییر کرده‌اند؛ ابتدا بررسی مالی انجام دهید.',409);
    }

    /** Reject any post-grant payment, even if only the quantities happen to match.
     * Legacy grants without a captured receipt watermark are never auto-corrected.
     */
    private function assertRemainingCorrectionSafeTx(array $current): array
    {
        $grantInfo=$current['session']['remaining_discount_grant']??null;
        if(!is_array($grantInfo)||(int)($grantInfo['id']??0)<1)
            throw new SettlementStateConflict('remaining_discount_missing','برای این حساب سند تخفیف مانده ثبت نشده است.',409);
        $g=$this->pdo->prepare('SELECT * FROM remaining_account_discount_grants WHERE id=? FOR UPDATE');
        $g->execute([(int)$grantInfo['id']]);$grant=$g->fetch(PDO::FETCH_ASSOC);
        if(!is_array($grant)||$grant['paid_receipt_count_at_grant']===null||
            $grant['paid_max_settlement_id_at_grant']===null||$grant['paid_total_at_grant']===null)
            throw new SettlementStateConflict('discount_legacy_correction_review','سند تخفیف قدیمی است؛ اصلاح آن نیازمند بررسی دستی مالی است.',409);
        if((int)$grant['session_id']!==(int)$current['session']['id']||
            (int)$grant['paid_receipt_count_at_grant']!==(int)$current['receipt_count']||
            (int)$grant['paid_max_settlement_id_at_grant']!==(int)($current['receipts'][0]['id']??0)||
            (int)$grant['paid_total_at_grant']!==(int)$current['paid_total'])
            throw new SettlementStateConflict('paid_after_discount_grant','پس از تخفیف، وضعیت رسیدهای پرداختی تغییر کرده است؛ ابتدا سند برگشت مالی را بررسی کنید.',409);
        $unpaidUnits=0;
        foreach((array)$current['items'] as $line)$unpaidUnits+=(int)($line['remaining_quantity']??0);
        if($unpaidUnits<1)
            throw new SettlementStateConflict('nothing_remaining','حساب قلم پرداخت‌نشده‌ای برای اصلاح ندارد.',409);
        return $grant;
    }

    /**
     * Complimentary is a first-class account action, but intentionally reuses the canonical
     * discount calculation/storage contract: 100% percent discount means a fully complimentary bill.
     * The dedicated audit action preserves the business meaning without adding a second money owner.
     */
    public function setComplimentary(int $sessionId,bool $enabled,array $user): array
    {
        $this->pdo->beginTransaction();
        try{
            $actor=$this->assertCashier($user);
            $result=$this->applyDiscountTx(
                $sessionId,
                $enabled?'percent':null,
                $enabled?100:0,
                $actor,
                'settlement.complimentary_updated',
                ['complimentary'=>$enabled]
            );
            $this->pdo->commit();
            return $result+['complimentary'=>$enabled];
        }catch(Throwable $e){
            if($this->pdo->inTransaction())$this->pdo->rollBack();
            throw $e;
        }
    }

    private function applyDiscountTx(int $sessionId,?string $type,int $value,array $actor,string $auditAction,array $auditExtra): array
    {
        $session=$this->sessionTx($sessionId);
        if(!in_array((string)$session['status'],['active','pending'],true))
            throw new SettlementStateConflict('session_closed','این حساب دیگر قابل تغییر نیست.',409);
        $existingGrant=$this->pdo->prepare('SELECT 1 FROM remaining_account_discount_grants WHERE session_id=? LIMIT 1 FOR UPDATE');
        $existingGrant->execute([$sessionId]);
        if($existingGrant->fetchColumn()!==false)
            throw new SettlementStateConflict('remaining_discount_exists','تخفیف مانده قبلاً ثبت شده است؛ اصلاح آن از مسیر مسئول مالی انجام می‌شود.',409);
        if($this->hasActiveItemizedTx($sessionId))
            throw new SettlementStateConflict('itemized_locked','پس از شروع پرداخت جداگانه، تخفیف حساب قابل تغییر نیست.',409);

        $subtotal=$this->confirmedSubtotalTx($sessionId);
        $type=$type===null||trim($type)===''?null:trim($type);
        if($type!==null&&!in_array($type,['percent','fixed'],true))
            throw new SettlementException('invalid_discount','نوع تخفیف معتبر نیست.',422);
        $value=max(0,$value);
        if($type==='percent'&&$value>100)
            throw new SettlementException('invalid_discount','درصد تخفیف نمی‌تواند بیشتر از صد باشد.',422);
        if($type==='fixed'&&$value>$subtotal)
            throw new SettlementException('invalid_discount','تخفیف ثابت نمی‌تواند بیشتر از جمع فاکتور باشد.',422);
        if($type===null)$value=0;
        $amount=self::discountAmount($subtotal,$type,$value);
        // An already-served order has its own discount cohort. Persist the
        // effective granted discount, not a total that would reallocate an
        // earlier fixed discount onto the new, already-delivered item.
        $hasLate=$this->pdo->prepare("SELECT 1 FROM orders WHERE session_id=? AND status='accounted' AND accounting_origin='late_served' LIMIT 1");
        $hasLate->execute([$sessionId]);
        if($hasLate->fetchColumn()!==false){
            $account=$this->accountTx($sessionId);
            $candidate=TaxService::calculateAccountLinesByOrigin((array)$account['items'],$type,$value);
            $amount=(int)$candidate['discount'];
        }

        $this->pdo->prepare(
            'INSERT INTO invoice_discount_audit(session_id,previous_type,previous_value,previous_amount,new_type,new_value,new_amount,subtotal,actor_user_id)
             VALUES(?,?,?,?,?,?,?,?,?)'
        )->execute([
            $sessionId,$session['discount_type']??null,(int)($session['discount_value']??0),(int)($session['discount_amount']??0),
            $type,$value,$amount,$subtotal,(int)$actor['id']
        ]);
        $this->pdo->prepare(
            'UPDATE table_sessions SET discount_type=?,discount_value=?,discount_amount=?,discount_by_user_id=?,discount_updated_at=NOW() WHERE id=?'
        )->execute([$type,$value,$amount,(int)$actor['id'],$sessionId]);
        $complimentary=$type==='percent'&&$value===100;
        $this->audit($auditAction,'table_session',$sessionId,(int)$actor['id'],[
            'discount_type'=>$type,'discount_value'=>$value,'discount_amount'=>$amount,'subtotal'=>$subtotal,
            'complimentary'=>$complimentary
        ]+$auditExtra);
        return [
            'session_id'=>$sessionId,'discount_type'=>$type,'discount_value'=>$value,'discount_amount'=>$amount,
            'complimentary'=>$complimentary
        ];
    }

    public function review(array $data,array $user): array
    {
        $this->pdo->beginTransaction();
        try{
            $this->assertCashier($user);
            $sessionId=(int)($data['session_id']??0);
            if($sessionId<1)throw new SettlementException('invalid_session','حساب میز معتبر نیست.',422);
            $mode=(string)($data['mode']??'itemized');
            if(!in_array($mode,['full','itemized'],true))throw new SettlementException('invalid_mode','نوع تسویه معتبر نیست.',422);
            $account=$this->accountTx($sessionId);
            $this->assertExpected($account,(int)($data['expected_session_id']??0),(int)($data['expected_remaining_total']??-1),(string)($data['expected_signature']??''));
            $review=$mode==='full'?$this->reviewAllRemaining($account):$this->reviewSelection($account,self::normalizeSelection((array)($data['selection']??[])));
            $this->pdo->commit();return $review;
        }catch(Throwable $e){if($this->pdo->inTransaction())$this->pdo->rollBack();throw $e;}
    }

    public function settle(array $data,array $user,bool $allowLegacyMissingTender=false,bool $allowItemizedSubscriber=false,bool $allowItemizedAccommodation=false): array
    {
        $printReceipt=!array_key_exists('print_receipt',$data)||filter_var($data['print_receipt'],FILTER_VALIDATE_BOOLEAN);
        $ownsTransaction=!$this->pdo->inTransaction();if($ownsTransaction)$this->pdo->beginTransaction();
        try{
            $actor=$this->assertCashier($user);
            $sessionId=(int)($data['session_id']??0);
            if($sessionId<1)throw new SettlementException('invalid_session','حساب میز معتبر نیست.',422);

            // Stable session lock serializes lost-ACK retries before request lookup.
            $this->sessionTx($sessionId);
            $requestId=self::requestId((string)($data['request_id']??''));
            $destination=(string)($data['destination']??'direct');
            if(!in_array($destination,['direct','subscriber','accommodation'],true))
                throw new SettlementException('invalid_destination','مقصد تسویه معتبر نیست.',422,['destination'=>$destination]);
            $mode=(string)($data['mode']??'full');
            if(!in_array($mode,['full','itemized'],true))
                throw new SettlementException('invalid_mode','نوع تسویه معتبر نیست.',422);
            if($destination!=='direct'&&$mode!=='full'&&!($allowItemizedSubscriber&&$destination==='subscriber'&&$mode==='itemized')&&!($allowItemizedAccommodation&&$destination==='accommodation'&&$mode==='itemized'))
                throw new SettlementException('adapter_requires_full','تسویه مشتری/اقامتگاه فقط روی کل مانده حساب انجام می‌شود.',409);
            $selection=$mode==='itemized'?self::normalizeSelection((array)($data['selection']??[])):[];
            $subscriberId=$destination==='subscriber'?(int)($data['subscriber_id']??0):0;
            $accommodationTransferId=$destination==='accommodation'?(int)($data['accommodation_transfer_id']??0):0;
            if($destination==='subscriber'&&$subscriberId<1)throw new SettlementException('subscriber_required','مشتری انتخاب نشده است.',422);
            if($destination==='accommodation'&&$accommodationTransferId<1)throw new SettlementException('accommodation_transfer_required','انتقال اقامتگاه مشخص نیست.',422);
            $rawTenders=is_array($data['tenders']??null)?$data['tenders']:[];
            $tenders=[];$tenderCaptureStatus='not_applicable';$missingTenderForNewDirect=false;
            if($destination==='direct'){
                if($rawTenders){$tenders=self::normalizeTenders($rawTenders);$tenderCaptureStatus='recorded';}
                else{$tenderCaptureStatus='legacy_missing';$missingTenderForNewDirect=!$allowLegacyMissingTender;}
            }elseif($rawTenders){
                throw new SettlementException('tender_not_applicable','روش پرداخت نقدی/کارتخوان برای این مقصد تسویه قابل ثبت نیست.',422);
            }
            $adapterKey=$destination==='subscriber'?'subscriber:'.$subscriberId:($destination==='accommodation'?'accommodation:'.$accommodationTransferId:'');
            $fingerprint=self::requestFingerprint($sessionId,$destination,$mode,$selection,$adapterKey,$tenders);

            $existing=$this->findRequestTx($requestId);
            if($existing!==null){
                $this->assertRequestMatch($existing,$sessionId,$destination,$fingerprint);
                $result=$this->recordResult($existing,true);
                if($ownsTransaction)$this->pdo->commit();
                return $result;
            }
            if($destination!=='accommodation'){
                $acc=$this->pdo->prepare('SELECT * FROM accommodation_transfers WHERE session_id=? AND resolved_at IS NULL LIMIT 1 FOR UPDATE');
                $acc->execute([$sessionId]);$pendingTransfer=$acc->fetch(PDO::FETCH_ASSOC);
                if(is_array($pendingTransfer)&&empty($pendingTransfer['resolved_at'])){
                    $status=(string)$pendingTransfer['status'];$ambiguous=(int)($pendingTransfer['suspicious_response']??0)===1;
                    if(in_array($status,['pending','posted','void_pending','void_failed','voided'],true)||$ambiguous)
                        throw new SettlementStateConflict('accommodation_transfer_open','این حساب به عملیات اقامتگاه در حال پیگیری متصل است؛ ابتدا همان انتقال را تعیین تکلیف کن.',409);
                    if($status==='failed'){
                        $this->pdo->prepare('UPDATE accommodation_transfers SET resolved_at=NOW(),resolved_by_user_id=?,resolution_method=? WHERE id=? AND resolved_at IS NULL')
                            ->execute([(int)$actor['id'],$destination.'_settlement',(int)$pendingTransfer['id']]);
                    }
                }
            }
            // A zero-value invoice still closes a real accounted table; it needs no cash/card tender.
            // Determine eligibility from the locked, server-calculated lines below, never client amount.

            $accommodationTransfer=null;
            if($destination==='accommodation'){
                $tr=$this->pdo->prepare("SELECT * FROM accommodation_transfers WHERE id=? FOR UPDATE");
                $tr->execute([$accommodationTransferId]);$accommodationTransfer=$tr->fetch(PDO::FETCH_ASSOC);
                if(!is_array($accommodationTransfer)||(int)$accommodationTransfer['session_id']!==$sessionId)
                    throw new SettlementException('accommodation_transfer_not_found','انتقال اقامتگاه برای این حساب پیدا نشد.',404);
                if((string)$accommodationTransfer['status']!=='posted')
                    throw new SettlementStateConflict('accommodation_not_posted','ثبت هزینه در اقامتگاه هنوز قطعی نشده است.',409);
            }
            if($destination==='accommodation'){
                $partial=($accommodationTransfer['allocation_mode']??'legacy_full')==='itemized';
                if($partial!==($mode==='itemized')||($partial&&(!$allowItemizedAccommodation||$requestId!=='accommodation-finalize-'.$accommodationTransferId||$selection!==self::normalizeSelection(json_decode((string)$accommodationTransfer['selection_json'],true,512,JSON_THROW_ON_ERROR)))))
                    throw new SettlementStateConflict('accommodation_allocation_conflict','اقلام انتقال قطعی اقامتگاه قابل تغییر نیست.',409);
            }
            $account=$this->accountTx($sessionId);
            $this->assertExpected(
                $account,
                (int)($data['expected_session_id']??0),
                (int)($data['expected_remaining_total']??-1),
                (string)($data['expected_signature']??'')
            );
            $review=$mode==='full'?$this->reviewAllRemaining($account):$this->reviewSelection($account,$selection);
            $closureOnly=!empty($review['closure_only']);
            if($closureOnly&&($destination!=='direct'||$tenders!==[]))
                throw new SettlementStateConflict('closure_without_payment','حساب قبلاً پرداخت شده است؛ فقط بستن مستقیم بدون دریافت وجه مجاز است.',409);
            if($closureOnly){$tenderCaptureStatus='not_applicable';$missingTenderForNewDirect=false;$printReceipt=false;}
            if($missingTenderForNewDirect){
                if((int)$review['total']!==0 || (int)$review['subtotal']<1 || (int)$review['discount']<1)
                    throw new SettlementException('tender_required','روش پرداخت را مشخص کن.',422);
                $tenderCaptureStatus='not_applicable'; // complimentary: no phantom tender and no legacy missing-payment status
            }
            if($destination==='direct'&&$tenderCaptureStatus==='recorded')self::assertTenderTotal($tenders,(int)$review['total']);
            $eventUtc=$this->time->nowUtc();
            $settledAtUtc=$eventUtc->format('Y-m-d H:i:s');
            $settledAt=$eventUtc->setTimezone(new \DateTimeZone($this->time->timezone()))->format('Y-m-d H:i:s');
            $business=$this->clock->assignment($eventUtc);
            if($destination==='accommodation'){
                if((int)$review['total']!==(int)$accommodationTransfer['amount']||!hash_equals((string)$accommodationTransfer['account_signature'],(string)$account['signature']))
                    throw new SettlementStateConflict('accommodation_account_changed','حساب پس از ساخت انتقال اقامتگاه تغییر کرده است؛ تکمیل محلی متوقف شد.',409);
                $period=$this->periods->periodByIdTx((int)$accommodationTransfer['financial_period_id']);
                if((string)$period['status']!=='open')throw new SettlementStateConflict('period_closed','دوره مالی انتقال اقامتگاه بسته شده است.',409);
                $issued=['period'=>$period,'invoice_number'=>(string)$accommodationTransfer['invoice_number']];
                $snapshot=json_decode((string)$accommodationTransfer['invoice_snapshot_json'],true);
                if(!is_array($snapshot))throw new SettlementException('accommodation_snapshot_invalid','snapshot انتقال اقامتگاه معتبر نیست.',409);
            }else{
                $issued=$this->periods->issueDocumentNumberTx($settledAt,(int)$actor['id'],'I');
                $snapshot=$this->paymentSnapshot($account,$review,(string)$issued['invoice_number'],$settledAt);
                $snapshot['tender_capture_status']=$tenderCaptureStatus;
                if($closureOnly)$snapshot['document_type']='paid_account_closure';
                if($tenders)$snapshot['payment_tenders']=$tenders;
            }
            $subscriberLedgerId=null;
            if($destination==='subscriber'){
                $ledger=$this->subscribers->insertLedgerTx($subscriberId,'invoice',(int)$review['total'],(int)$actor['id'],(int)$issued['period']['id'],$sessionId,null,'S-'.$sessionId,null,$snapshot,'settlement:subscriber:'.$requestId);
                $subscriberLedgerId=(int)$ledger['id'];
            }

            $stmt=$this->pdo->prepare(
                "INSERT INTO settlement_records(session_id,financial_period_id,invoice_number,invoice_snapshot_json,destination,table_name_snapshot,
                 subtotal,discount,taxable_amount,tax_amount,total,status,actor_user_id,subscriber_ledger_entry_id,accommodation_transfer_id,request_id,request_fingerprint,settlement_kind,tender_capture_status,closes_session,
                 remaining_subtotal,remaining_discount,remaining_tax,remaining_total,allocation_version,settled_at,settled_at_utc,civil_date,business_date,business_shift_key,
                 business_shift_label,business_cutoff_snapshot)
                 VALUES(?,?,?,?,?,?,?,?,?,?,?,'completed',?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)"
            );
            $stmt->execute([
                $sessionId,(int)$issued['period']['id'],(string)$issued['invoice_number'],
                json_encode($snapshot,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR),
                $destination,(string)$account['session']['table_name'],
                (int)$review['subtotal'],(int)$review['discount'],(int)$review['taxable'],(int)$review['tax'],(int)$review['total'],
                (int)$actor['id'],$subscriberLedgerId,$accommodationTransferId>0?$accommodationTransferId:null,$requestId,$fingerprint,$mode,$tenderCaptureStatus,!empty($review['closes_session'])?1:0,
                (int)$review['remaining_subtotal'],(int)$review['remaining_discount'],(int)$review['remaining_tax'],(int)$review['remaining_total'],
                (int)$account['allocation_version'],$settledAt,$settledAtUtc,(string)$business['civil_date'],(string)$business['business_date'],(string)$business['shift_key'],
                (string)$business['shift_label'],(string)$business['cutoff']
            ]);
            $settlementId=(int)$this->pdo->lastInsertId();
            if($tenders)$this->insertTenderAllocationsTx($settlementId,$tenders);
            if($destination==='accommodation'){
                $this->pdo->prepare('UPDATE accommodation_transfers SET local_finalize_pending=0,resolved_at=CASE WHEN allocation_mode=\'itemized\' THEN NOW() ELSE resolved_at END,resolution_method=CASE WHEN allocation_mode=\'itemized\' THEN \'itemized_settled\' ELSE resolution_method END WHERE id=?')->execute([$accommodationTransferId]);
            }
            $lineStmt=$this->pdo->prepare(
                'INSERT INTO settlement_record_lines(settlement_id,order_item_id,order_id,item_id_snapshot,item_name_snapshot,unit_price_snapshot,
                 quantity,gross_amount,discount_amount,net_amount,taxable_amount,tax_rate_bps,tax_amount,final_amount)
                 VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?)'
            );
            foreach($review['lines'] as $line){
                $lineStmt->execute([
                    $settlementId,(int)$line['order_item_id'],(int)$line['order_id'],$line['item_id_snapshot'],
                    (string)$line['item_name_snapshot'],(int)$line['unit_price_snapshot'],(int)$line['quantity'],
                    (int)$line['gross_amount'],(int)$line['discount_amount'],(int)$line['net_amount'],
                    (int)$line['taxable_amount'],(int)$line['tax_rate_bps'],(int)$line['tax_amount'],(int)$line['final_amount']
                ]);
            }

            $completedOrders=0;
            if(!empty($review['closes_session'])){
                $complete=$this->pdo->prepare("UPDATE orders SET status='completed' WHERE id=? AND status='accounted'");
                $history=$this->pdo->prepare("INSERT INTO order_status_history(order_id,from_status,to_status,actor_user_id) VALUES(?,'accounted','completed',?)");
                foreach($account['orders'] as $order){
                    $complete->execute([(int)$order['id']]);
                    if($complete->rowCount()>0){$history->execute([(int)$order['id'],(int)$actor['id']]);$completedOrders++;}
                }
                $this->pdo->prepare(
                    "UPDATE table_sessions SET status='closed',live_table_guard=NULL,discount_amount=?,checkout_subtotal=?,checkout_discount=?,
                     checkout_taxable=?,checkout_tax=?,checkout_total=?,settlement_destination=?,checkout_voided_at=NULL,checkout_voided_by_user_id=NULL,
                     closed_by_user_id=?,ended_reason='checkout',ended_at=NOW() WHERE id=?"
                )->execute([
                    (int)$account['discount'],(int)$account['subtotal'],(int)$account['discount'],(int)$account['taxable'],
                    (int)$account['tax'],(int)$account['total'],$destination,(int)$actor['id'],$sessionId
                ]);
                if(!empty($account['session']['service_detached_at']))$this->insertFollowupEventTx($sessionId,'settled',(string)($account['session']['followup_settlement_destination']??'')?:null,$destination,'پیگیری با تسویه نهایی بسته شد.',(int)$actor['id']);
            }

            $this->audit('settlement.completed','settlement_record',$settlementId,(int)$actor['id'],[
                'session_id'=>$sessionId,'invoice_number'=>$issued['invoice_number'],'financial_period_id'=>(int)$issued['period']['id'],
                'destination'=>$destination,'settlement_kind'=>$mode,'closes_session'=>!empty($review['closes_session']),
                'tender_capture_status'=>$tenderCaptureStatus,'tenders'=>$tenders,'closure_only'=>$closureOnly,
                'subtotal'=>(int)$review['subtotal'],'discount'=>(int)$review['discount'],'tax'=>(int)$review['tax'],
                'total'=>(int)$review['total'],'remaining_total'=>(int)$review['remaining_total'],'line_count'=>count($review['lines'])
            ]);
            if(($this->latestRecoveryStateTx($sessionId)['state']??'')==='required')
                $this->audit('settlement.recovery_cleared','table_session',$sessionId,(int)$actor['id'],['reason'=>'settlement_succeeded','destination'=>$destination]);
            // Final receipt printing is user-selectable and must never own Settlement success.
            if($printReceipt)$this->printing->enqueueSettlementTx($settlementId,(int)$actor['id']);
            $record=$this->findRequestTx($requestId);
            if($record===null)throw new SettlementException('record_missing','سند تسویه پس از ثبت قابل بازیابی نیست.',500);
            $result=$this->recordResult($record,false)+['completed_orders'=>$completedOrders];
            if($ownsTransaction)$this->pdo->commit();
            return $result;
        }catch(Throwable $e){
            if($ownsTransaction&&$this->pdo->inTransaction())$this->pdo->rollBack();
            throw $e;
        }
    }

    /**
     * Record a refund for exactly one order round, even when its original
     * itemized payment document also contains other rounds. Caller owns TX.
     * No bank operation is claimed: a cancellation confirmation is the
     * operator's declaration that the money was already returned.
     * Only direct tenders are supported here; external ledgers fail closed.
     */
    public function refundOrderPaymentsTx(int $orderId,int $sessionId,string $requestId,string $reason,array $actor,?array $quantities=null,bool $preview=false): array
    {
        if(!$this->pdo->inTransaction())throw new \LogicException('Order cancellation refund requires an existing transaction.');
        $this->assertNoPendingPartialExternalTx($sessionId);
        $actorId=(int)($actor['id']??0);
        if($actorId<1||$orderId<1||$sessionId<1)throw new SettlementException('invalid_order_refund','مشخصات برگشت مالی معتبر نیست.',422);
        $stmt=$this->pdo->prepare("SELECT sr.* FROM settlement_records sr WHERE sr.session_id=? AND sr.status='completed'
            AND NOT EXISTS(SELECT 1 FROM settlement_records rv WHERE rv.reverses_settlement_id=sr.id AND rv.status='reversal' FOR UPDATE) ORDER BY sr.id FOR UPDATE");
        $stmt->execute([$sessionId]);$parents=$stmt->fetchAll(PDO::FETCH_ASSOC)?:[];
        $refunds=[];$plan=[];$delta=['paid_quantities'=>[],'paid_subtotal'=>0,'paid_discount'=>0,'paid_taxable'=>0,'paid_tax'=>0,'paid_total'=>0];
        if($quantities!==null){$actor=$this->assertCashier($actor);foreach($quantities as $id=>$q)if((int)$id<1||!is_int($q)||$q<1)throw new SettlementStateConflict('refund_quantity_invalid','تعداد برگشت نامعتبر است.',409);}
        foreach($parents as $parent){
            $settlementId=(int)$parent['id'];
            $linesStmt=$this->pdo->prepare('SELECT sl.*,oi.order_id canonical_order_id FROM settlement_record_lines sl LEFT JOIN order_items oi ON oi.id=sl.order_item_id WHERE sl.settlement_id=? ORDER BY sl.id FOR UPDATE');
            $linesStmt->execute([$settlementId]);$rows=$linesStmt->fetchAll(PDO::FETCH_ASSOC)?:[];
            if(!$rows)throw new SettlementStateConflict('refund_unallocated_receipt','یک رسید این حساب بدون جزئیات اقلام است؛ برگشت خودکار ایمن نیست.',409);
            // Prove ownership before assessing whether the receipt is relevant.
            // Old receipts belonging to OTHER rounds must not block a cancellation
            // just because their historical totals are inconsistent; we never
            // mutate or reverse those documents. Unknown ownership remains unsafe.
            $selected=[];
            // First determine whether this immutable receipt belongs to the
            // cancelled round. An unrelated historical receipt must not block
            // another round solely because its numeric columns are corrupted.
            // Unresolvable/contradictory ownership still fails closed.
            foreach($rows as $line){
                $owner=(int)($line['order_id']??0);$canonical=(int)($line['canonical_order_id']??0);
                if($owner<1&&$canonical<1)throw new SettlementStateConflict('refund_unknown_item_owner','مالک یکی از اقلام پرداخت‌شده مشخص نیست.',409);
                if($owner>0&&$canonical>0&&$owner!==$canonical)
                    throw new SettlementStateConflict('refund_item_owner_mismatch','شناسه سفارش در خطوط پرداخت ناسازگار است.',409);
                if(($owner>0?$owner:$canonical)===$orderId)$selected[]=$line;
            }
            if($quantities!==null)$selected=array_values(array_filter($selected,static fn(array $l):bool=>($quantities[(int)$l['order_item_id']]??0)>0));
            if(!$selected)continue;
            $receiptGross=0;$receiptDiscount=0;$receiptTaxable=0;$receiptTax=0;$receiptTotal=0;
            foreach($rows as $line){
                $lineGross=(int)$line['gross_amount'];$lineDiscount=(int)$line['discount_amount'];
                $lineNet=(int)$line['net_amount'];$lineTaxable=(int)$line['taxable_amount'];
                $lineTax=(int)$line['tax_amount'];$lineFinal=(int)$line['final_amount'];
                $taxRate=(int)$line['tax_rate_bps'];
                if((int)$line['quantity']<1||$lineGross<0||$lineDiscount<0||$lineDiscount>$lineGross||
                   $taxRate<0||$taxRate>10000||
                   $lineNet!==$lineGross-$lineDiscount||$lineTaxable<0||$lineTaxable>$lineNet||
                   $lineTax<0||$lineFinal!==$lineNet+$lineTax)
                    throw new SettlementStateConflict('refund_receipt_line_invalid','محاسبات یکی از خطوط رسید معتبر نیست؛ برگشت مالی متوقف شد.',409);
                $receiptGross+=$lineGross;$receiptDiscount+=$lineDiscount;
                $receiptTaxable+=$lineTaxable;$receiptTax+=$lineTax;$receiptTotal+=$lineFinal;
            }
            if($receiptGross!==(int)$parent['subtotal']||$receiptDiscount!==(int)$parent['discount']||
               $receiptTaxable!==(int)$parent['taxable_amount']||
               $receiptTax!==(int)$parent['tax_amount']||$receiptTotal!==(int)$parent['total'])
                throw new SettlementStateConflict('refund_receipt_totals_mismatch','جمع اقلام با رسید اصلی یکسان نیست؛ برگشت خودکار انجام نشد.',409);
            if((string)($parent['destination']??'')!=='direct')
                throw new SettlementStateConflict('refund_external_ledger','این نوبت با اعتبار یا اقامتگاه تسویه شده است؛ سند برگشت آن باید با دفتر طرف حساب تطبیق داده شود.',409);
            $existing=$this->pdo->prepare("SELECT id,total,partial_reversal_order_id FROM settlement_records WHERE partial_reversal_source_id=? AND status='reversal' FOR UPDATE");
            $existing->execute([$settlementId]);$partial=$existing->fetchAll(PDO::FETCH_ASSOC)?:[];
            // Every credit must reconcile to a unique immutable original receipt line.
            // Quantity credits have NULL partial_reversal_order_id (the existing unique
            // round-cancellation key is retained). Order ownership remains in each line.
            $already=0;$seenRefundRounds=[];$original=[];$used=[];
            $fields=['quantity','gross_amount','discount_amount','net_amount','taxable_amount','tax_amount','final_amount'];
            foreach($rows as $l){$id=(int)$l['order_item_id'];if($id<1||isset($original[$id]))throw new SettlementStateConflict('refund_line_identity_ambiguous','هویت خطوط رسید برای برگشت یکتا نیست.',409);$original[$id]=$l;$used[$id]=array_fill_keys($fields,0);}
            foreach($partial as $pr){
                $priorId=(int)($pr['id']??0);$priorOrder=(int)($pr['partial_reversal_order_id']??0);$priorAmount=(int)($pr['total']??-1);
                if($priorId<1||$priorAmount<0||$priorAmount>(int)$parent['total']||($priorOrder>0&&isset($seenRefundRounds[$priorOrder])))
                    throw new SettlementStateConflict('refund_prior_receipt_invalid','سوابق برگشت این رسید ناقص یا نامعتبر است.',409);
                if($priorOrder>0)$seenRefundRounds[$priorOrder]=true;
                $q=$this->pdo->prepare('SELECT * FROM settlement_record_lines WHERE settlement_id=? ORDER BY id FOR UPDATE');$q->execute([$priorId]);$creditLines=$q->fetchAll(PDO::FETCH_ASSOC);$creditTotal=0;
                if(!$creditLines)throw new SettlementStateConflict('refund_prior_receipt_invalid','خطوط برگشت قبلی در دسترس نیست.',409);
                foreach($creditLines as $cl){$id=(int)$cl['order_item_id'];$o=$original[$id]??null;
                    if(!$o||(int)$cl['order_id']!==(int)($o['order_id']??$o['canonical_order_id'])||($priorOrder>0&&(int)$cl['order_id']!==$priorOrder)||
                       (int)$cl['quantity']<1||(int)$cl['net_amount']!==(int)$cl['gross_amount']-(int)$cl['discount_amount']||(int)$cl['final_amount']!==(int)$cl['net_amount']+(int)$cl['tax_amount'])
                        throw new SettlementStateConflict('refund_prior_receipt_invalid','تخصیص برگشت قبلی ناسازگار است.',409);
                    foreach($fields as $key){$v=(int)$cl[$key];if($v<0||($used[$id][$key]+=$v)>(int)$o[$key])throw new SettlementStateConflict('refund_prior_receipt_invalid','برگشت قبلی بیش از سهم رسید است.',409);}
                    $creditTotal+=(int)$cl['final_amount'];
                }
                if($creditTotal!==$priorAmount)throw new SettlementStateConflict('refund_prior_receipt_invalid','جمع خطوط برگشت قبلی ناسازگار است.',409);
                $already+=$priorAmount;if($already>(int)$parent['total'])throw new SettlementStateConflict('refund_prior_receipt_invalid','جمع برگشت‌ها بیش از رسید است.',409);
            }
            $componentCapacity=[];
            $parentSnapshot=json_decode((string)$parent['invoice_snapshot_json'],true);
            if(is_array($parentSnapshot)){
                foreach($original as $id=>$l){$parts=self::snapshotDiscountParts($parentSnapshot,$l);if($parts!==null)$componentCapacity[$id]=$parts;}
            }
            if($componentCapacity!==[]){
                foreach($partial as $pr){
                    $q=$this->pdo->prepare('SELECT invoice_snapshot_json FROM settlement_records WHERE id=? FOR UPDATE');$q->execute([(int)$pr['id']]);$snap=json_decode((string)$q->fetchColumn(),true);
                    $q=$this->pdo->prepare('SELECT * FROM settlement_record_lines WHERE settlement_id=? ORDER BY id FOR UPDATE');$q->execute([(int)$pr['id']]);
                    foreach($q->fetchAll(PDO::FETCH_ASSOC) as $l){$id=(int)$l['order_item_id'];if(!isset($componentCapacity[$id]))continue;
                        $cap=$componentCapacity[$id];$parts=is_array($snap)?self::snapshotDiscountParts($snap,$l,$cap['grant_id']):null;
                        if($parts===null||$parts['initial']>$cap['initial']||$parts['remaining']>$cap['remaining']){unset($componentCapacity[$id]);continue;}
                        $componentCapacity[$id]['initial']-=$parts['initial'];$componentCapacity[$id]['remaining']-=$parts['remaining'];
                    }
                }
            }
            $remainingSelection=[];
            foreach($selected as $line){$id=(int)$line['order_item_id'];$u=$used[$id];$available=(int)$line['quantity']-$u['quantity'];
                $take=$quantities===null?$available:min($available,$quantities[$id]??0);if($take<1)continue;
                if($quantities!==null)$quantities[$id]-=$take;
                $part=$line;$part['quantity']=$take;
                // Allocate from remaining historical amounts, not today's menu price.
                foreach(['gross_amount','discount_amount','tax_amount'] as $key){$capacity=(int)$line[$key]-$u[$key];$part[$key]=TaxService::proportionalTarget($capacity,$available,$take);}
                if(isset($componentCapacity[$id])){
                    $cap=$componentCapacity[$id];
                    if($cap['initial']+$cap['remaining']===(int)$line['discount_amount']-$u['discount_amount'])
                        $part['discount_components']=self::splitDiscountAmount($cap['initial'],$cap['remaining'],(int)$part['discount_amount'],$available,$take)+['grant_id'=>$cap['grant_id']];
                }
                $part['net_amount']=$part['gross_amount']-$part['discount_amount'];
                // Taxable value is a subset of net, not an independent quantity.
                // Keep both the credited and remaining taxable portions within their
                // respective net amounts when discount rounding differs by one unit.
                $netCapacity=(int)$line['net_amount']-$u['net_amount'];
                $taxableCapacity=(int)$line['taxable_amount']-$u['taxable_amount'];
                $taxableMin=max(0,$taxableCapacity-($netCapacity-$part['net_amount']));
                $taxableMax=min($taxableCapacity,$part['net_amount']);
                if($taxableMin>$taxableMax)throw new SettlementStateConflict('refund_line_allocation_invalid','سهم مالی برگشت با خط اصلی سازگار نیست.',409);
                $part['taxable_amount']=max($taxableMin,min($taxableMax,TaxService::proportionalTarget($taxableCapacity,$available,$take)));
                $part['final_amount']=$part['net_amount']+$part['tax_amount'];
                if($part['net_amount']<0||$part['taxable_amount']>$part['net_amount']||$part['gross_amount']!==(int)$line['unit_price_snapshot']*$take)
                    throw new SettlementStateConflict('refund_line_allocation_invalid','سهم مالی برگشت با خط اصلی سازگار نیست.',409);
                foreach($fields as $key)if($part[$key]<0||$part[$key]>(int)$line[$key]-$u[$key])throw new SettlementStateConflict('refund_line_allocation_invalid','سهم برگشت از مانده رسید بیشتر است.',409);
                $remainingSelection[]=$part;
                $delta['paid_quantities'][$id]=($delta['paid_quantities'][$id]??0)+$take;
                foreach(['gross_amount'=>'paid_subtotal','discount_amount'=>'paid_discount','taxable_amount'=>'paid_taxable','tax_amount'=>'paid_tax','final_amount'=>'paid_total'] as $k=>$dk)$delta[$dk]+=(int)$part[$k];
            }
            $selected=$remainingSelection;if(!$selected)continue;
            $gross=0;$discount=0;$taxable=0;$tax=0;$total=0;
            foreach($selected as $line){
                $gross+=(int)$line['gross_amount'];$discount+=(int)$line['discount_amount'];
                $taxable+=(int)$line['taxable_amount'];$tax+=(int)$line['tax_amount'];$total+=(int)$line['final_amount'];
            }
            $parentTotal=(int)$parent['total'];
            if($total<0||$total>$parentTotal-$already)
                throw new SettlementStateConflict('refund_exceeds_payment','مبلغ برگشت از پرداخت ثبت‌شده بیشتر است.',409);
            // A 100%-discounted line can have zero final payment but still carry
            // quantity, gross and discount in the settled sales ledger. Skipping
            // its reversal would leave a cancelled product counted as sold.
            // Issue a zero-money reversal of its original line snapshot; no cash/POS
            // allocation will be inserted for this document.
            // Verify the original payment-method ledger BEFORE inserting a reversal.
            // A receipt marked as captured must have a complete, numerically matching
            // tender breakdown; otherwise a partial credit would corrupt cash/POS reports.
            $tenderCaptureStatus=(string)($parent['tender_capture_status']??'legacy_missing');
            $tenders=$this->tenderAllocationsTx($settlementId);
            $tenderSum=array_sum(array_map(static fn(array $row):int=>(int)$row['amount'],$tenders));
            if(!in_array($tenderCaptureStatus,['recorded','legacy_missing','not_applicable'],true)||
               ($tenderCaptureStatus==='recorded'&&$tenders===[])||
               ($tenderCaptureStatus==='not_applicable'&&$parentTotal>0)||
               ($tenders!==[]&&$tenderSum!==$parentTotal))
                throw new SettlementStateConflict('refund_tender_source_mismatch','جزئیات روش پرداختِ رسید اصلی ناقص یا ناسازگار است؛ برگشت خودکار متوقف شد.',409);
            if($quantities!==null&&$total>0&&$tenders===[])throw new SettlementStateConflict('refund_tender_source_mismatch','روش پرداخت رسید اصلی مشخص نیست.',409);
            $tenderRows=[];
            if($tenders!==[]){
                // Never infer prior tender usage from the *total* amount of previous
                // partial reversals. Independent cumulative rounding on 3+ tender
                // types can make the last type negative after multiple reversals.
                // Read the actual signed tender allocations from earlier reversals.
                $remainingTenders=[];
                foreach($tenders as $tender){
                    $type=(string)$tender['type'];$amount=(int)$tender['amount'];
                    if($type===''||$amount<0||isset($remainingTenders[$type]))
                        throw new SettlementStateConflict('refund_tender_source_mismatch','روش‌های پرداخت رسید اصلی نامعتبرند.',409);
                    $remainingTenders[$type]=$amount;
                }
                foreach($partial as $pr){
                    $creditId=(int)$pr['id'];$creditTotal=(int)$pr['total'];
                    if($creditId<1||$creditTotal<0)
                        throw new SettlementStateConflict('refund_prior_tender_mismatch','جزئیات بازپرداخت قبلی معتبر نیست.',409);
                    $priorAllocations=$this->tenderAllocationsTx($creditId);
                    $priorSum=0;
                    foreach($priorAllocations as $row){
                        $type=(string)$row['type'];$amount=(int)$row['amount'];
                        if(!array_key_exists($type,$remainingTenders)||$amount<0||$amount>$remainingTenders[$type])
                            throw new SettlementStateConflict('refund_prior_tender_mismatch','روش‌های بازپرداخت قبلی با رسید اصلی مطابقت ندارند.',409);
                        $remainingTenders[$type]-=$amount;$priorSum+=$amount;
                    }
                    if($priorSum!==$creditTotal)
                        throw new SettlementStateConflict('refund_prior_tender_mismatch','جمع روش‌های بازپرداخت قبلی با مبلغ سند برابر نیست.',409);
                }
                $capacityTotal=array_sum($remainingTenders);
                if($capacityTotal!==$parentTotal-$already||$total>$capacityTotal)
                    throw new SettlementStateConflict('refund_prior_tender_mismatch','مانده روش‌های پرداخت با مانده رسید برابر نیست.',409);
                $left=$total;$types=array_keys($remainingTenders);$n=count($types);
                foreach($types as $i=>$type){
                    $capacity=$remainingTenders[$type];
                    $amount=$i===$n-1?$left:
                        TaxService::proportionalTarget($left,$capacityTotal,$capacity);
                    if($amount<0||$amount>$capacity||$amount>$left)
                        throw new SettlementStateConflict('refund_tender_invalid','توزیع روش بازپرداخت معتبر نیست.',409);
                    $left-=$amount;$capacityTotal-=$capacity;
                    if($amount>0)$tenderRows[]=['type'=>$type,'amount'=>$amount];
                }
                if($left!==0)
                    throw new SettlementStateConflict('refund_tender_mismatch','جمع روش‌های بازپرداخت با مبلغ برابر نیست.',409);
            }
            $plan[]=['source'=>$settlementId,'lines'=>$selected,'tenders'=>$tenderRows,'previous_credits'=>array_column($partial,'id')];
            if($preview){$refunds[]=['original_settlement_id'=>$settlementId,'amount'=>$total];continue;}
            $eventUtc=$this->time->nowUtc();$issuedUtc=$eventUtc->format('Y-m-d H:i:s');
            $issuedAt=$eventUtc->setTimezone(new \DateTimeZone($this->time->timezone()))->format('Y-m-d H:i:s');
            $business=$this->clock->assignment($eventUtc);
            $issued=$this->periods->issueDocumentNumberTx($issuedAt,$actorId,'R');
            $parentSnapshot=json_decode((string)$parent['invoice_snapshot_json'],true);
            $snapshot=is_array($parentSnapshot)?$parentSnapshot:[];
            $snapshot['number']=(string)$issued['invoice_number'];
            $snapshot['issued_at']=$eventUtc->format(DATE_ATOM);
            $snapshot['document_type']='partial_reversal';
            $snapshot['reverses_invoice_number']=(string)$parent['invoice_number'];
            if($quantities===null)$snapshot['cancelled_order_id']=$orderId;else{unset($snapshot['cancelled_order_id']);$snapshot['quantity_refund_order_id']=$orderId;$snapshot['refund_scope']='item_quantity';}
            $snapshot['refund_reason']=$reason;
            // Do not leave the ORIGINAL whole-account totals or tender breakdown
            // inside a document that credits only the chosen order's lines.
            unset($snapshot['payment_tenders']);
            $snapshot['tender_capture_status']=$tenderCaptureStatus;
            if($tenderRows!==[])$snapshot['payment_tenders']=$tenderRows;
            $snapshot['account_subtotal']=$gross;$snapshot['account_discount']=$discount;
            $snapshot['account_total']=$total;$snapshot['account_taxable']=$taxable;
            $snapshot['account_tax']=$tax;$snapshot['paid_before']=0;
            $snapshot['remaining_after']=0;$snapshot['remaining_tax_after']=0;
            $snapshot['subtotal']=$gross;$snapshot['discount']=$discount;
            $snapshot['taxable']=$taxable;$snapshot['tax']=$tax;$snapshot['total']=$total;
            $snapshot['items']=array_map(static fn(array $l):array=>[
                'order_item_id'=>(int)$l['order_item_id'],'name'=>(string)$l['item_name_snapshot'],
                'quantity'=>(int)$l['quantity'],'unit_price'=>(int)$l['unit_price_snapshot'],
                'line_total'=>(int)$l['gross_amount'],'line_discount'=>(int)$l['discount_amount'],
                'line_net'=>(int)$l['net_amount'],'taxable_amount'=>(int)$l['taxable_amount'],
                'tax_rate_bps'=>(int)$l['tax_rate_bps'],'tax_amount'=>(int)$l['tax_amount'],
                'line_final'=>(int)$l['final_amount']
            ]+(isset($l['discount_components'])?['discount_components'=>$l['discount_components']]:[]),$selected);
            $partialRequestId=($quantities===null?'round-refund-':'item-refund-').substr(hash('sha256',$requestId.'|'.$orderId.'|'.$settlementId),0,48);
            $fingerprint=hash('sha256',json_encode(['source'=>$settlementId,'order'=>$orderId,'amount'=>$total,'reason'=>$reason],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES));
            $insert=$this->pdo->prepare("INSERT INTO settlement_records(session_id,financial_period_id,invoice_number,invoice_snapshot_json,destination,table_name_snapshot,
                subtotal,discount,taxable_amount,tax_amount,total,status,actor_user_id,request_id,request_fingerprint,
                settlement_kind,tender_capture_status,closes_session,remaining_subtotal,remaining_discount,remaining_tax,remaining_total,allocation_version,
                partial_reversal_source_id,partial_reversal_order_id,void_reason,voided_by_user_id,voided_at,settled_at,settled_at_utc,civil_date,business_date,business_shift_key,business_shift_label,business_cutoff_snapshot)
                VALUES(?,?,?,?,?,?,?,?,?,?,?,'reversal',?,?,?,'reversal',?,0,0,0,0,0,?,?,?,?,?,?,?,?,?,?,?,?,?)");
            $insert->execute([
                $sessionId,(int)$issued['period']['id'],(string)$issued['invoice_number'],
                json_encode($snapshot,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR),
                'direct',(string)$parent['table_name_snapshot'],$gross,$discount,$taxable,$tax,$total,
                $actorId,$partialRequestId,$fingerprint,(string)$parent['tender_capture_status'],(int)$parent['allocation_version'],
                $settlementId,$quantities===null?$orderId:null,$reason,$actorId,$issuedAt,$issuedAt,$issuedUtc,(string)$business['civil_date'],
                (string)$business['business_date'],(string)$business['shift_key'],(string)$business['shift_label'],(string)$business['cutoff']
            ]);
            $refundId=(int)$this->pdo->lastInsertId();
            $lineInsert=$this->pdo->prepare('INSERT INTO settlement_record_lines(settlement_id,order_item_id,order_id,item_id_snapshot,item_name_snapshot,unit_price_snapshot,quantity,gross_amount,discount_amount,net_amount,taxable_amount,tax_rate_bps,tax_amount,final_amount) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?)');
            foreach($selected as $line)$lineInsert->execute([$refundId,$line['order_item_id'],$orderId,$line['item_id_snapshot'],(string)$line['item_name_snapshot'],
                (int)$line['unit_price_snapshot'],(int)$line['quantity'],(int)$line['gross_amount'],(int)$line['discount_amount'],
                (int)$line['net_amount'],(int)$line['taxable_amount'],(int)$line['tax_rate_bps'],(int)$line['tax_amount'],(int)$line['final_amount']]);
            if($tenderRows!==[])$this->insertTenderAllocationsTx($refundId,$tenderRows);
            $this->audit('settlement.order_partial_refunded','settlement_record',$refundId,$actorId,[
                'original_settlement_id'=>$settlementId,'cancelled_order_id'=>$orderId,
                'total'=>$total,'reason'=>$reason,'request_id'=>$partialRequestId
            ]);
            $refunds[]=['reversal_id'=>$refundId,'original_settlement_id'=>$settlementId,'amount'=>$total];
        }
        if($quantities!==null&&array_sum($quantities)!==0)throw new SettlementStateConflict('refund_quantity_unallocated','تعداد پرداخت‌شده برای برگشت کافی نیست.',409);
        $tenderTotals=[];foreach($plan as $entry)foreach($entry['tenders'] as $t)$tenderTotals[$t['type']]=($tenderTotals[$t['type']]??0)+(int)$t['amount'];
        return ['verified'=>true,'refunds'=>$refunds,'refunded_total'=>array_sum(array_column($refunds,'amount')),'delta'=>$delta,'quote'=>hash('sha256',json_encode($plan,JSON_THROW_ON_ERROR)),'tenders'=>$tenderTotals];
    }

    public function reverse(int $settlementId,string $reason,string $requestId,array $user,bool $externalConfirmed=false): array
    {
        $this->pdo->beginTransaction();
        try{
            $actor=$this->assertCashier($user);
            $reason=self::truncate(trim($reason),300);
            if($reason==='')throw new SettlementException('reason_required','دلیل برگشت رسید را ثبت کن.',422);
            $requestId=self::requestId($requestId);

            $lookup=$this->pdo->prepare('SELECT session_id,accommodation_transfer_id FROM settlement_records WHERE id=?');
            $lookup->execute([$settlementId]);$ref=$lookup->fetch(PDO::FETCH_ASSOC);
            if(is_array($ref))$this->lockExternalSessionTx((int)$ref['session_id']);
            $stmt=$this->pdo->prepare('SELECT * FROM settlement_records WHERE id=? FOR UPDATE');
            $stmt->execute([$settlementId]);$record=$stmt->fetch(PDO::FETCH_ASSOC);
            if(!is_array($record)||$record['status']!=='completed')
                throw new SettlementException('settlement_not_found','رسید قابل برگشت پیدا نشد.',404);
            if((string)$record['destination']==='accommodation'&&!$externalConfirmed)
                throw new SettlementStateConflict('external_reversal_required','ابتدا برگشت هزینه در اقامتگاه باید قطعی شود.',409);
            // A local reversal without its external ledger/link would erase the
            // settled receipt while leaving the counterparty's balance unchanged.
            // Missing historical links must be reconciled, never invented.
            if((string)$record['destination']==='subscriber'&&(int)($record['subscriber_ledger_entry_id']??0)<1)
                throw new SettlementStateConflict('reversal_subscriber_ledger_missing','سند دفتر اعتبار این تسویه یافت نشد؛ برگشت بدون تطبیق دفتر مشتری مجاز نیست.',409);
            if((string)$record['destination']==='accommodation'&&(int)($record['accommodation_transfer_id']??0)<1)
                throw new SettlementStateConflict('reversal_accommodation_link_missing','شناسه انتقال اقامتگاه این رسید یافت نشد؛ برگشت محلی بدون تطبیق انتقال مجاز نیست.',409);
            if((string)$record['destination']==='accommodation'){
                // A trusted caller flag alone does not prove the external ledger was reversed.
                $t=$this->pdo->prepare('SELECT session_id,status FROM accommodation_transfers WHERE id=? FOR UPDATE');
                $t->execute([(int)$record['accommodation_transfer_id']]);$linked=$t->fetch(PDO::FETCH_ASSOC);
                if(!is_array($linked)||(int)$linked['session_id']!==(int)$record['session_id']||(string)$linked['status']!=='voided')
                    throw new SettlementStateConflict('external_reversal_required','ابتدا برگشت قطعی هزینه در اقامتگاه را تأیید کنید.',409);
            }

            $partialCheck=$this->pdo->prepare("SELECT id FROM settlement_records WHERE partial_reversal_source_id=? AND status='reversal' LIMIT 1 FOR UPDATE");
            $partialCheck->execute([$settlementId]);
            if($partialCheck->fetchColumn()!==false)throw new SettlementStateConflict('partially_refunded','این رسید قبلاً برگشت بخشی داشته است؛ برگشت کامل دوباره مجاز نیست.',409);
            $existing=$this->pdo->prepare("SELECT * FROM settlement_records WHERE reverses_settlement_id=? AND status='reversal' LIMIT 1 FOR UPDATE");
            $existing->execute([$settlementId]);$reversal=$existing->fetch(PDO::FETCH_ASSOC);
            if(is_array($reversal)){
                $result=$this->recordResult($reversal,true);
                $this->pdo->commit();
                return $result;
            }

            $this->assertNoPendingPartialExternalTx((int)$record['session_id'],$externalConfirmed?(int)$record['accommodation_transfer_id']:null);
            $later=$this->pdo->prepare(
                "SELECT 1 FROM settlement_records sr WHERE sr.session_id=? AND sr.id>? AND sr.status='completed'
                 AND NOT EXISTS(SELECT 1 FROM settlement_records rv WHERE rv.reverses_settlement_id=sr.id AND rv.status='reversal') LIMIT 1"
            );
            $later->execute([(int)$record['session_id'],$settlementId]);
            if($later->fetchColumn()!==false)
                throw new SettlementStateConflict('later_settlement_exists','رسید جدیدتری برای این حساب وجود دارد؛ ابتدا آخرین رسید را بررسی کن.',409);

            $dupRequest=$this->findRequestTx($requestId);
            if($dupRequest!==null)
                throw new SettlementStateConflict('request_id_conflict','شناسه برگشت قبلاً برای سند دیگری استفاده شده است.',409);

            $subscriberReversalId=null;
            if((string)$record['destination']==='subscriber'&&(int)($record['subscriber_ledger_entry_id']??0)>0){
                $ledger=$this->subscribers->reverseEntryTx((int)$record['subscriber_ledger_entry_id'],$reason,(int)$actor['id'],'settlement:subscriber:reversal:'.$settlementId);
                $subscriberReversalId=(int)$ledger['id'];
            }
            $eventUtc=$this->time->nowUtc();
            $issuedAtUtc=$eventUtc->format('Y-m-d H:i:s');
            $issuedAt=$eventUtc->setTimezone(new \DateTimeZone($this->time->timezone()))->format('Y-m-d H:i:s');
            $business=$this->clock->assignment($eventUtc);
            $issued=$this->periods->issueDocumentNumberTx($issuedAt,(int)$actor['id'],'R');
            $snapshot=json_decode((string)$record['invoice_snapshot_json'],true);
            if(!is_array($snapshot))$snapshot=[];
            $snapshot['number']=(string)$issued['invoice_number'];
            $snapshot['issued_at']=date(DATE_ATOM,strtotime($issuedAt));
            $snapshot['document_type']='reversal';
            $snapshot['reverses_invoice_number']=(string)$record['invoice_number'];
            $fingerprint=hash('sha256',json_encode(['reverses'=>$settlementId,'reason'=>$reason],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES));

            $insert=$this->pdo->prepare(
                "INSERT INTO settlement_records(session_id,financial_period_id,invoice_number,invoice_snapshot_json,destination,table_name_snapshot,
                 subtotal,discount,taxable_amount,tax_amount,total,status,reverses_settlement_id,actor_user_id,request_id,request_fingerprint,
                 subscriber_ledger_entry_id,accommodation_transfer_id,settlement_kind,tender_capture_status,closes_session,remaining_subtotal,remaining_discount,remaining_tax,remaining_total,allocation_version,
                 void_reason,voided_by_user_id,voided_at,settled_at,settled_at_utc,civil_date,business_date,business_shift_key,business_shift_label,business_cutoff_snapshot)
                 VALUES(?,?,?,?,?,?,?,?,?,?,?,'reversal',?,?,?,?,?,?,'reversal',?,0,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)"
            );
            $insert->execute([
                (int)$record['session_id'],(int)$issued['period']['id'],(string)$issued['invoice_number'],
                json_encode($snapshot,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR),
                (string)$record['destination'],(string)$record['table_name_snapshot'],(int)$record['subtotal'],(int)$record['discount'],
                (int)$record['taxable_amount'],(int)$record['tax_amount'],(int)$record['total'],$settlementId,(int)$actor['id'],$requestId,$fingerprint,
                $subscriberReversalId,(int)($record['accommodation_transfer_id']??0)?:null,(string)($record['tender_capture_status']??((string)$record['destination']==='direct'?'legacy_missing':'not_applicable')),
                0,0,0,0,(int)$record['allocation_version'],$reason,(int)$actor['id'],$issuedAt,$issuedAt,$issuedAtUtc,(string)$business['civil_date'],
                (string)$business['business_date'],(string)$business['shift_key'],(string)$business['shift_label'],(string)$business['cutoff']
            ]);
            $reversalId=(int)$this->pdo->lastInsertId();
            $copy=$this->pdo->prepare(
                'INSERT INTO settlement_record_lines(settlement_id,order_item_id,order_id,item_id_snapshot,item_name_snapshot,unit_price_snapshot,
                 quantity,gross_amount,discount_amount,net_amount,taxable_amount,tax_rate_bps,tax_amount,final_amount)
                 SELECT ?,order_item_id,order_id,item_id_snapshot,item_name_snapshot,unit_price_snapshot,quantity,gross_amount,discount_amount,
                 net_amount,taxable_amount,tax_rate_bps,tax_amount,final_amount FROM settlement_record_lines WHERE settlement_id=? ORDER BY id'
            );
            $copy->execute([$reversalId,$settlementId]);
            if($copy->rowCount()<1)throw new SettlementException('reversal_lines_missing','خطوط مالی رسید برای برگشت پیدا نشد.',409);
            $copyTenders=$this->pdo->prepare(
                'INSERT INTO settlement_tender_allocations(settlement_id,tender_type,amount) SELECT ?,tender_type,amount FROM settlement_tender_allocations WHERE settlement_id=? ORDER BY id'
            );
            $copyTenders->execute([$reversalId,$settlementId]);

            $this->pdo->prepare(
                "UPDATE settlement_records SET void_reason=?,voided_by_user_id=?,voided_at=NOW() WHERE id=? AND status='completed'"
            )->execute([$reason,(int)$actor['id'],$settlementId]);

            if((int)$record['closes_session']===1){
                $session=$this->sessionTx((int)$record['session_id']);$detached=!empty($session['service_detached_at']);
                if(!$detached){$other=$this->pdo->prepare("SELECT id FROM table_sessions WHERE table_id=? AND id<>? AND status IN('active','pending') AND live_table_guard IS NOT NULL LIMIT 1 FOR UPDATE");$other->execute([(int)$session['table_id'],(int)$session['id']]);if($other->fetchColumn()!==false)throw new SettlementStateConflict('table_in_use','میز در حساب فعال دیگری استفاده می‌شود و رسید فعلی قابل بازگشت خودکار نیست.',409);}
                $this->pdo->prepare(
                    "UPDATE table_sessions SET status='active',live_table_guard=IF(service_detached_at IS NULL,table_id,NULL),checkout_subtotal=NULL,checkout_discount=NULL,
                     checkout_taxable=NULL,checkout_tax=NULL,checkout_total=NULL,settlement_destination=NULL,checkout_voided_at=NOW(),
                     checkout_voided_by_user_id=?,closed_by_user_id=NULL,ended_reason=NULL,ended_at=NULL WHERE id=?"
                )->execute([(int)$actor['id'],(int)$session['id']]);
                if($detached)$this->insertFollowupEventTx((int)$session['id'],'reopened',(string)($record['destination']??'')?:null,(string)($session['followup_settlement_destination']??'')?:null,'سند برگشت خورد؛ حساب برای پیگیری باز ماند و میز اشغال نشد.',(int)$actor['id']);
                $orders=$this->pdo->prepare("SELECT id FROM orders WHERE session_id=? AND status='completed' FOR UPDATE");
                $orders->execute([(int)$session['id']]);
                $reopen=$this->pdo->prepare("UPDATE orders SET status='accounted' WHERE id=? AND status='completed'");
                $history=$this->pdo->prepare("INSERT INTO order_status_history(order_id,from_status,to_status,actor_user_id) VALUES(?,'completed','accounted',?)");
                foreach($orders->fetchAll(PDO::FETCH_COLUMN) as $orderId){
                    $reopen->execute([(int)$orderId]);
                    if($reopen->rowCount()>0)$history->execute([(int)$orderId,(int)$actor['id']]);
                }
            }

            if((string)$record['destination']==='accommodation'&&(int)($record['accommodation_transfer_id']??0)>0){
                $this->pdo->prepare('UPDATE accommodation_transfers SET local_reversal_pending=0,resolved_at=CASE WHEN allocation_mode=\'itemized\' THEN NOW() ELSE resolved_at END,resolution_method=CASE WHEN allocation_mode=\'itemized\' THEN \'itemized_reversed\' ELSE resolution_method END WHERE id=?')->execute([(int)$record['accommodation_transfer_id']]);
            }

            $this->audit('settlement.reversed','settlement_record',$settlementId,(int)$actor['id'],[
                'reversal_settlement_id'=>$reversalId,'reversal_invoice_number'=>$issued['invoice_number'],
                'reason'=>$reason,'session_id'=>(int)$record['session_id'],'exact_lines'=>true
            ]);
            $reversal=$this->pdo->query("SELECT * FROM settlement_records WHERE id={$reversalId}")->fetch(PDO::FETCH_ASSOC);
            $result=$this->recordResult($reversal?:[],false);
            $this->pdo->commit();
            return $result;
        }catch(Throwable $e){
            if($this->pdo->inTransaction())$this->pdo->rollBack();
            throw $e;
        }
    }

    /** Caller owns transaction. Reserves the canonical invoice number/snapshot used by an external full-payment adapter. */
    public function prepareExternalFullTx(int $sessionId,int $actorUserId): array
    {
        if(!$this->pdo->inTransaction())throw new \LogicException('External settlement preparation requires an open transaction.');
        $account=$this->accountTx($sessionId);
        if((int)$account['receipt_count']>0)throw new SettlementStateConflict('partial_payment_exists','پس از شروع پرداخت جداگانه، انتقال کل حساب به سرویس خارجی مجاز نیست.',409);
        $review=$this->reviewAllRemaining($account);
        $issuedAt=date('Y-m-d H:i:s');
        $issued=$this->periods->issueDocumentNumberTx($issuedAt,$actorUserId,'I');
        return [
            'account'=>$account,'review'=>$review,'issued'=>$issued,'issued_at'=>$issuedAt,
            'snapshot'=>$this->paymentSnapshot($account,$review,(string)$issued['invoice_number'],$issuedAt),
        ];
    }

    /** Server-calculated, immutable partial external invoice. Caller owns session lock and transaction. */
    public function prepareExternalItemizedTx(int $sessionId,int $actorUserId,array $selection,array $expected): array
    {
        if(!$this->pdo->inTransaction())throw new \LogicException('External settlement preparation requires an open transaction.');
        $account=$this->accountTx($sessionId);
        $this->assertExpected($account,(int)($expected['expected_session_id']??0),(int)($expected['expected_remaining_total']??-1),(string)($expected['expected_signature']??''));
        $review=$this->reviewSelection($account,self::normalizeSelection($selection));
        if((int)$review['total']<1)throw new SettlementException('invalid_amount','مبلغ انتقال باید مثبت باشد.',409);
        $issuedAt=date('Y-m-d H:i:s');
        $issued=$this->periods->issueDocumentNumberTx($issuedAt,$actorUserId,'I');
        return ['account'=>$account,'review'=>$review,'issued'=>$issued,'snapshot'=>$this->paymentSnapshot($account,$review,(string)$issued['invoice_number'],$issuedAt)];
    }

    /** Serialize external state transitions with the existing table-session lock. */
    public function lockExternalSessionTx(int $sessionId): void
    {
        if(!$this->pdo->inTransaction())throw new \LogicException('External session lock requires transaction.');
        $this->sessionTx($sessionId);
    }

    private function assertNoPendingPartialExternalTx(int $sessionId,?int $ownTransfer=null): void
    {
        $this->lockExternalSessionTx($sessionId);
        $q=$this->pdo->prepare("SELECT id FROM accommodation_transfers WHERE session_id=? AND allocation_mode='itemized' AND resolved_at IS NULL LIMIT 1 FOR UPDATE");
        $q->execute([$sessionId]);$id=$q->fetchColumn();
        if($id!==false&&(int)$id!==$ownTransfer)throw new SettlementStateConflict('accommodation_transfer_open','ابتدا نتیجه انتقال اقامتگاه را تعیین تکلیف کن.',409);
    }

    public function accountTx(int $sessionId,bool $ignoreRemainingGrant=false): array
    {
        return $this->buildAccountTx($sessionId,true,$ignoreRemainingGrant);
    }

    /** Read-only projection inside the caller's coherent DB snapshot.
     * Mutation paths retain locking accountTx and revalidate the signature.
     */
    public function projectionAccountTx(int $sessionId): array
    {
        if(!$this->pdo->inTransaction())throw new \LogicException('Account projection requires a caller-owned transaction.');
        $account=$this->buildAccountTx($sessionId,false);
        $account['followup_events']=$this->followupEventsTx($sessionId);
        return $account;
    }

    /** Identical dashboard total for Local and Public, in a coherent caller-owned snapshot. */
    public function dashboardOpenAccountsTx(): array
    {
        if(!$this->pdo->inTransaction())throw new \LogicException('Dashboard accounts require a transaction.');
        $ids=$this->pdo->query("SELECT s.id FROM table_sessions s WHERE s.status IN('active','pending') AND EXISTS(SELECT 1 FROM orders o WHERE o.session_id=s.id AND o.status='accounted') ORDER BY s.id")->fetchAll(PDO::FETCH_COLUMN);
        $sum=0;$count=0;
        foreach($ids as $id){
            $a=$this->projectionAccountTx((int)$id);$value=$a['remaining_total']??null;
            if(!is_int($value)||$value<0||$sum>PHP_INT_MAX-$value)throw new \RuntimeException('dashboard_unreliable_open_account_amount');
            $sum+=$value;if($value>0)++$count;
        }
        return ['amount_toman'=>$sum,'account_count'=>$count,'rial_display'=>false];
    }

    private function buildAccountTx(int $sessionId,bool $lock,bool $ignoreRemainingGrant=false,bool $preservePaidGrant=false): array
    {
        $suffix=$lock?' FOR UPDATE':'';
        $session=$this->sessionTx($sessionId,$lock);
        if(!in_array((string)$session['status'],['active','pending'],true))
            throw new SettlementStateConflict('session_closed','این حساب دیگر در وضعیت قابل تسویه نیست.',409);

        $ordersStmt=$this->pdo->prepare(
            "SELECT id,status,total_amount FROM orders WHERE session_id=? AND status IN('pending_approval','new','accounted') ORDER BY id".$suffix
        );
        $ordersStmt->execute([$sessionId]);$orders=$ordersStmt->fetchAll(PDO::FETCH_ASSOC);
        foreach($orders as $order){
            if(in_array((string)$order['status'],['pending_approval','new'],true))
                throw new SettlementStateConflict('unconfirmed_orders','یک یا چند سفارش تازه هنوز تأیید نشده است.',409);
        }
        $confirmed=array_values(array_filter($orders,static fn(array $o):bool=>(string)$o['status']==='accounted'));
        if(!$confirmed){
            // A cancelled-only account may be financially closed, but never an
            // ordinary empty or otherwise historical account. The zero-ledger
            // checks below still require actual fully credited receipt lines.
            $cancelled=$this->pdo->prepare("SELECT status FROM orders WHERE session_id=? ORDER BY id".$suffix);
            $cancelled->execute([$sessionId]);$statuses=$cancelled->fetchAll(PDO::FETCH_COLUMN);
            if(!$statuses||array_diff($statuses,['cancelled']))
                throw new SettlementStateConflict('no_accounted_orders','برای این میز حساب تأییدشده‌ای وجود ندارد.',409);
        }
        $subtotal=array_sum(array_map(static fn(array $o):int=>(int)$o['total_amount'],$confirmed));
        $discount=self::discountAmount($subtotal,$session['discount_type']??null,(int)($session['discount_value']??0));

        $ids=array_map('intval',array_column($confirmed,'id'));$ph=implode(',',array_fill(0,count($ids),'?'));
        $lines=[];
        if($ids){
            $lineStmt=$this->pdo->prepare(
                "SELECT oi.id order_item_id,oi.order_id,oi.item_id,oi.item_name,oi.unit_price,oi.quantity,oi.line_total,oi.item_note,
                        oi.tax_policy_snapshot,oi.tax_rate_bps_snapshot,oi.tax_rate_version_id,oi.tax_item_policy_version_id,
                        ord.accounting_origin
                 FROM order_items oi JOIN orders ord ON ord.id=oi.order_id
                 WHERE oi.order_id IN($ph) AND oi.quantity>0 ORDER BY oi.id".$suffix
            );
            $lineStmt->execute($ids);$lines=$lineStmt->fetchAll(PDO::FETCH_ASSOC);
        }
        $emptyAfterCredit=$lines===[];
        if($emptyAfterCredit&&$subtotal!==0)throw new SettlementStateConflict('no_lines','جمع حساب خالی معتبر نیست.',409);
        $calculated=TaxService::calculateAccountLinesByOrigin(
            $lines,$session['discount_type']??null,(int)($session['discount_value']??0));
        if((int)$calculated['subtotal']!==$subtotal)
            throw new SettlementStateConflict('subtotal_mismatch','جمع اقلام سفارش با مبلغ حساب هماهنگ نیست.',409);

        $taxAware=false;foreach($lines as $line)if((string)($line['tax_policy_snapshot']??'disabled')!=='disabled'){$taxAware=true;break;}
        $allocationVersion=$taxAware?2:1;
        // A session row lock does not refresh an InnoDB REPEATABLE READ snapshot
        // created by an earlier authorization/read. Mutation calculations must
        // read current payment/reversal rows, including the correlated checks.
        // Read-only projections intentionally retain their coherent snapshot.
        $activeVersions=$this->pdo->prepare(
            "SELECT DISTINCT sr.allocation_version FROM settlement_records sr WHERE sr.session_id=? AND sr.status='completed'
             AND NOT EXISTS(SELECT 1 FROM settlement_records rv WHERE rv.reverses_settlement_id=sr.id AND rv.status='reversal'$suffix)".$suffix
        );
        $activeVersions->execute([$sessionId]);
        $versions=$activeVersions->fetchAll(PDO::FETCH_COLUMN);
        if($emptyAfterCredit&&count($versions)===1)$allocationVersion=(int)$versions[0];
        foreach($versions as $version){
            if((int)$version!==$allocationVersion)
                throw new SettlementStateConflict('allocation_version_conflict','نسخه محاسبه پرداخت‌های این حساب با وضعیت فعلی سازگار نیست.',409);
        }

        $paid=$this->pdo->prepare(
            "SELECT sl.order_item_id,SUM(sl.quantity) paid_quantity,SUM(sl.discount_amount) paid_discount,SUM(sl.tax_amount) paid_tax,
                    SUM(sl.gross_amount) paid_gross,SUM(sl.net_amount) paid_net,SUM(sl.taxable_amount) paid_taxable,SUM(sl.final_amount) paid_final
             FROM settlement_record_lines sl JOIN settlement_records sr ON sr.id=sl.settlement_id
             WHERE sr.session_id=? AND sr.status='completed' AND sr.allocation_version=?
               AND NOT EXISTS(SELECT 1 FROM settlement_records rv WHERE rv.reverses_settlement_id=sr.id AND rv.status='reversal'$suffix)
             GROUP BY sl.order_item_id".$suffix
        );
        $paid->execute([$sessionId,$allocationVersion]);$paidBy=[];
        foreach($paid->fetchAll(PDO::FETCH_ASSOC) as $row)$paidBy[(int)$row['order_item_id']]=$row;

        $creditLines=$this->pdo->prepare("SELECT sl.order_item_id,SUM(sl.quantity) paid_quantity,SUM(sl.discount_amount) paid_discount,SUM(sl.tax_amount) paid_tax,
               SUM(sl.gross_amount) paid_gross,SUM(sl.net_amount) paid_net,SUM(sl.taxable_amount) paid_taxable,SUM(sl.final_amount) paid_final
               FROM settlement_record_lines sl JOIN settlement_records sr ON sr.id=sl.settlement_id
               WHERE sr.session_id=? AND sr.status='reversal' AND sr.partial_reversal_source_id IS NOT NULL AND sr.allocation_version=? GROUP BY sl.order_item_id".$suffix);
        $creditLines->execute([$sessionId,$allocationVersion]);$creditsByItem=$creditLines->fetchAll(PDO::FETCH_ASSOC);
        foreach($creditsByItem as $r){$id=(int)$r['order_item_id'];foreach($r as $k=>$v)if($k!=='order_item_id'){
            $net=(int)($paidBy[$id][$k]??0)-(int)$v;if($net<0)throw new SettlementStateConflict('refund_line_allocation_invalid','مانده خطوط پرداخت منفی است.',409);$paidBy[$id][$k]=$net;
        }}

        $totals=$this->pdo->prepare(
            "SELECT COALESCE(SUM(subtotal),0) paid_subtotal,COALESCE(SUM(discount),0) paid_discount,
                    COALESCE(SUM(taxable_amount),0) paid_taxable,COALESCE(SUM(tax_amount),0) paid_tax,
                    COALESCE(SUM(total),0) paid_total,COUNT(*) receipt_count
             FROM settlement_records sr WHERE session_id=? AND status='completed' AND allocation_version=?
               AND NOT EXISTS(SELECT 1 FROM settlement_records rv WHERE rv.reverses_settlement_id=sr.id AND rv.status='reversal'$suffix)".$suffix
        );
        $totals->execute([$sessionId,$allocationVersion]);$paidTotals=$totals->fetch(PDO::FETCH_ASSOC)?:[];
        $credits=$this->pdo->prepare("SELECT COALESCE(SUM(subtotal),0) subtotal,COALESCE(SUM(discount),0) discount,
               COALESCE(SUM(taxable_amount),0) taxable,COALESCE(SUM(tax_amount),0) tax,COALESCE(SUM(total),0) total
            FROM settlement_records WHERE session_id=? AND status='reversal' AND partial_reversal_source_id IS NOT NULL AND allocation_version=?".$suffix);
        $credits->execute([$sessionId,$allocationVersion]);$creditTotals=$credits->fetch(PDO::FETCH_ASSOC)?:[];
        foreach(['subtotal'=>'paid_subtotal','discount'=>'paid_discount','taxable'=>'paid_taxable','tax'=>'paid_tax','total'=>'paid_total'] as $creditKey=>$paidKey)
            $paidTotals[$paidKey]=(int)($paidTotals[$paidKey]??0)-(int)($creditTotals[$creditKey]??0);


        $receiptsStmt=$this->pdo->prepare(
            "SELECT sr.id,sr.invoice_number,sr.total,sr.settled_at,sr.destination FROM settlement_records sr
             WHERE sr.session_id=? AND sr.status='completed' AND sr.allocation_version=?
               AND NOT EXISTS(SELECT 1 FROM settlement_records rv WHERE rv.reverses_settlement_id=sr.id AND rv.status='reversal'$suffix)
             ORDER BY sr.id DESC LIMIT 20".$suffix
        );
        $receiptsStmt->execute([$sessionId,$allocationVersion]);$receipts=$receiptsStmt->fetchAll(PDO::FETCH_ASSOC);

        $fullBy=[];foreach($calculated['lines'] as $line)$fullBy[(int)$line['order_item_id']]=$line;
        $remainingItems=[];$paidQuantities=[];$byOrder=[];
        foreach($lines as $line){
            $id=(int)$line['order_item_id'];$ordered=(int)$line['quantity'];$p=$paidBy[$id]??[];
            $paidQty=(int)($p['paid_quantity']??0);
            if($paidQty<0||$paidQty>$ordered)throw new SettlementStateConflict('paid_quantity_invalid','وضعیت پرداخت این حساب ناسازگار است.',409);
            $remaining=$ordered-$paidQty;$calc=$fullBy[$id]??[];
            $line['id']=$id;
            $line['paid_quantity']=$paidQty;
            $line['paid_discount_amount']=(int)($p['paid_discount']??0);
            $line['paid_tax_amount']=(int)($p['paid_tax']??0);
            $line['paid_taxable_amount']=(int)($p['paid_taxable']??0);
            $line['remaining_quantity']=$remaining;
            $line['invoice_discount_amount']=(int)($calc['invoice_discount_amount']??0);
            $line['invoice_tax_amount']=(int)($calc['invoice_tax_amount']??0);
            $remainingItems[]=$line;$byOrder[(int)$line['order_id']][]=$line;
            if($paidQty>0)$paidQuantities[$id]=$paidQty;
        }

        // A post-itemized grant is anchored to a fixed snapshot of unpaid
        // order-item IDs. Prior paid line amounts and tax are never recomputed.
        $grantQuery=$this->pdo->prepare('SELECT * FROM remaining_account_discount_grants WHERE session_id=? LIMIT 1'.$suffix);
        $grantQuery->execute([$sessionId]);$grant=$grantQuery->fetch(PDO::FETCH_ASSOC);
        $mixed=is_array($grant)&&(int)($session['discount_value']??0)!==0;
        $split=$mixed?$this->mixedDiscountPaidByTx($grant,$paidBy,$suffix):null;
        if($mixed&&$split!==null){
            foreach($remainingItems as &$l){
                $id=(int)$l['id'];$parts=$split[$id]??['initial'=>0,'remaining'=>0];
                $l['paid_initial_discount_amount']=$parts['initial'];
                $l['paid_grant_discount_amount']=$parts['remaining'];
                $l['invoice_initial_discount_amount']=(int)$l['invoice_discount_amount'];
                $l['invoice_grant_discount_amount']=0;
                $l['discount_provenance_grant_id']=(int)$grant['id'];
            }unset($l);
        }
        $fixedInitialPlan=null;
        if($preservePaidGrant){
            // This is a private rebase basis, not a payable quote. A mixed
            // receipt without exact provenance stays fail-closed.
            if(!$lock||!$ignoreRemainingGrant||($mixed&&$split===null))
                throw new SettlementStateConflict('discount_rebase_unsupported','تفکیک تخفیف اولیه و تخفیف مانده نیازمند بررسی است.',409);
            if($mixed&&($session['discount_type']??null)==='fixed')
                $fixedInitialPlan=self::fixedInitialPendingPlan($remainingItems,$split,(int)$session['discount_value']);
            $calculated=self::paidGrantRebaseBasis($remainingItems,$paidBy,$paidTotals,$subtotal,$mixed?$split:null);
            if($fixedInitialPlan!==null){
                // Freeze the revised initial allocation and base taxes, not the
                // receipts. A later payment must not redistribute the discount again.
                foreach($remainingItems as $l){$id=(int)$l['id'];if(isset($fixedInitialPlan[$id])){
                    $fixedInitialPlan[$id]['tax']=(int)$l['invoice_tax_amount'];
                    $fixedInitialPlan[$id]['taxable']=(int)$l['invoice_taxable_amount'];
                }}
            }
            $byOrder=[];foreach($remainingItems as $l)$byOrder[(int)$l['order_id']][]=$l;
        }
        if(is_array($grant)&&!$ignoreRemainingGrant){
            $gLines=$this->pdo->prepare('SELECT * FROM remaining_account_discount_lines WHERE grant_id=? ORDER BY order_item_id'.$suffix);
            $gLines->execute([(int)$grant['id']]);$rows=$gLines->fetchAll(PDO::FETCH_ASSOC);$originalGrantRows=$rows;
            // Replace only the effective *unpaid* grant allocation. Historical grant
            // and payment records are never modified by a correction.
            $latest=$this->pdo->prepare('SELECT id,revision_no,discount_type,discount_value,discount_amount,allocation_json FROM remaining_account_discount_revisions WHERE grant_id=? ORDER BY revision_no DESC LIMIT 1'.$suffix);
            $latest->execute([(int)$grant['id']]);$rev=$latest->fetch(PDO::FETCH_ASSOC);
            if(is_array($rev)){
                $candidate=json_decode((string)$rev['allocation_json'],true);
                if(!is_array($candidate)||!array_is_list($candidate)||count($candidate)!==count($rows))
                    throw new SettlementStateConflict('discount_revision_invalid','سند اصلاحیه تخفیف مانده ناقص است.',409);
                $originalIds=array_map(static fn(array $x):int=>(int)$x['order_item_id'],$rows);
                $revisionIds=array_map(static fn(array $x):int=>(int)($x['order_item_id']??0),$candidate);
                sort($originalIds,SORT_NUMERIC);sort($revisionIds,SORT_NUMERIC);
                if($originalIds!==$revisionIds)
                    throw new SettlementStateConflict('discount_revision_invalid','اقلام اصلاحیه با سند اولیه تطبیق ندارند.',409);
                $rows=$candidate;
            }
            // An explicit fixed-initial rebase belongs to this immutable grant
            // revision. Never infer it for older revisions or legacy receipts.
            $fixedRevision=null;
            foreach($rows as $r)if(array_key_exists('fixed_initial_rebase',$r)){
                if($fixedRevision!==null||!is_array($r['fixed_initial_rebase'])||!array_is_list($r['fixed_initial_rebase']))
                    throw new SettlementStateConflict('discount_revision_invalid','سند بازتخصیص تخفیف اولیه معتبر نیست.',409);
                $fixedRevision=$r['fixed_initial_rebase'];
            }
            if($fixedRevision!==null){
                if(!$mixed||$split===null||($session['discount_type']??null)!=='fixed')
                    throw new SettlementStateConflict('discount_revision_invalid','منشأ تخفیف اولیه قابل تطبیق نیست.',409);
                self::restoreFixedInitialPlan($remainingItems,$fullBy,$calculated,$fixedRevision,(int)$session['discount_value']);
            }
            $assigned=0;$paidAssigned=0;$byId=[];$reversedOrigin=null;
            $policy=self::grantRevisionPolicy($rows,is_array($rev)?$rev:$grant);
            foreach($rows as $row)$byId[(int)$row['order_item_id']]=$row;
            foreach($remainingItems as &$line){
                $id=(int)$line['id'];$alloc=$byId[$id]??null;if(!is_array($alloc))continue;
                $calc=$fullBy[$id]??null;
                $paidFloor=(int)$alloc['paid_quantity_at_grant'];
                $originalAllocation=null;foreach($originalGrantRows as $oldAllocation)if((int)$oldAllocation['order_item_id']===$id){$originalAllocation=$oldAllocation;break;}
                $sameOriginalCohort=!is_array($rev)||(is_array($originalAllocation)&&$fixedRevision===null&&!(int)($alloc['paid_grant_discount']??0)&&$paidFloor===(int)$originalAllocation['paid_quantity_at_grant']&&(int)$alloc['quantity_snapshot']===(int)$originalAllocation['quantity_snapshot']&&(int)$alloc['original_discount_snapshot']===(int)$originalAllocation['original_discount_snapshot']);
                if((int)$line['paid_quantity']<$paidFloor&&$sameOriginalCohort){
                    $reversedOrigin??=$this->reversedGrantOriginQuantities($grant,$originalGrantRows,$suffix);
                    $paidFloor=max(0,$paidFloor-($reversedOrigin[$id]??0));
                }
                if(!is_array($calc)||(int)$line['quantity']!==(int)$alloc['quantity_snapshot']||
                   (int)$line['paid_quantity']<$paidFloor||
                   (int)$line['invoice_discount_amount']!==(int)$alloc['original_discount_snapshot'])
                    throw new SettlementStateConflict('discounted_line_changed','قلم دارای تخفیف مانده تغییر کرده است؛ بررسی مسئول مالی لازم است.',409);
                $pendingExtra=(int)$alloc['discount_amount'];$historical=(int)($alloc['paid_grant_discount']??0);
                if($pendingExtra<0||$historical<0||$historical>(int)$line['paid_discount_amount'])
                    throw new SettlementStateConflict('discount_allocation_invalid','سهم تاریخی تخفیف با سند پرداخت تطبیق ندارد.',409);
                $extra=$pendingExtra+$historical;$assigned+=$pendingExtra;$paidAssigned+=$historical;
                if($extra<0||(int)$line['invoice_discount_amount']+$extra>(int)$line['line_total'])
                    throw new SettlementStateConflict('discount_allocation_invalid','مبلغ تخفیف مانده از سقف ردیف عبور کرده است.',409);
                $taxBefore=(int)$calc['invoice_tax_amount'];$taxableBefore=(int)$calc['invoice_taxable_amount'];
                $newTax=(int)$alloc['invoice_tax_after_grant'];$newTaxable=(int)$alloc['invoice_taxable_after_grant'];
                if($newTax<(int)$line['paid_tax_amount']||$newTaxable<(int)$line['paid_taxable_amount'])
                    throw new SettlementStateConflict('paid_allocation_changed','تخفیف نباید مالیات ثبت‌شده قبلی را تغییر دهد.',409);
                $line['invoice_discount_amount']+=$extra;
                if(isset($line['discount_provenance_grant_id']))$line['invoice_grant_discount_amount']=$extra;
                $line['invoice_tax_amount']=$newTax;
                $line['remaining_grant']=true;
                $calculated['discount']+=$extra;$calculated['net']-=$extra;
                $calculated['tax']+=$newTax-$taxBefore;$calculated['taxable']+=$newTaxable-$taxableBefore;
                $calculated['total']+=($newTax-$taxBefore)-$extra;
            }
            unset($line);
            $effectiveAmount=is_array($rev)?(int)$rev['discount_amount']:(int)$grant['discount_amount'];
            $historicalTotal=array_sum(array_map(static fn(array $r):int=>(int)($r['paid_grant_discount']??0),$rows));
            if($assigned!==$effectiveAmount||$paidAssigned!==$historicalTotal||count($rows)<1||($policy['type']==='fixed'&&$effectiveAmount+$paidAssigned>$policy['value'])||($policy['type']===null&&$effectiveAmount+$paidAssigned!==0))
                throw new SettlementStateConflict('discount_grant_invalid','سند تخصیص تخفیف مانده ناقص است.',409);
            $session['remaining_discount_grant']=[
                'id'=>(int)$grant['id'],'type'=>(string)($policy['type']??''),
                'value'=>$policy['value'],
                'amount'=>$effectiveAmount+$paidAssigned,
                'revision_id'=>is_array($rev)?(int)$rev['id']:null];
        }

        // Check the EFFECTIVE line allocation after applying a remaining-account
        // grant. A later itemized payment legitimately carries some of that grant;
        // comparing it against the pre-grant invoice would reject a valid account.
        // An ignore-grant calculation still checks the original allocation, so a
        // correction cannot silently erase already paid grant discount or tax.
        foreach($remainingItems as $line){
            $remaining=(int)$line['remaining_quantity'];
            if($line['invoice_discount_amount']<$line['paid_discount_amount']||
                $line['invoice_tax_amount']<$line['paid_tax_amount']||
                ($remaining===0&&($line['invoice_discount_amount']!==$line['paid_discount_amount']||
                    $line['invoice_tax_amount']!==$line['paid_tax_amount'])))
                throw new SettlementStateConflict('paid_allocation_changed',
                    'سهم مالیات یا تخفیف اقلام پرداخت‌شده با سند قبلی سازگار نیست.',409);
        }

        if($emptyAfterCredit){
            // Empty ordinary accounts still use their existing workflow. Only a
            // fully credited historical payment with zero surviving allocation
            // is eligible for the audited zero-value financial closure.
            if((int)($paidTotals['receipt_count']??0)<1||!$creditsByItem)throw new SettlementStateConflict('no_lines','برای این میز قلم قابل تسویه‌ای وجود ندارد.',409);
            foreach($paidBy as $p)foreach(['paid_quantity','paid_gross','paid_discount','paid_net','paid_taxable','paid_tax','paid_final'] as $key)
                if((int)($p[$key]??0)!==0)throw new SettlementStateConflict('paid_totals_invalid','مانده سندهای حساب خالی صفر نیست.',409);
            foreach(['paid_subtotal','paid_discount','paid_taxable','paid_tax','paid_total'] as $key)
                if((int)($paidTotals[$key]??0)!==0)throw new SettlementStateConflict('paid_totals_invalid','مانده سندهای حساب خالی صفر نیست.',409);
        }
        $paidSubtotal=(int)($paidTotals['paid_subtotal']??0);$paidDiscount=(int)($paidTotals['paid_discount']??0);
        $paidTaxable=(int)($paidTotals['paid_taxable']??0);$paidTax=(int)($paidTotals['paid_tax']??0);$paidTotal=(int)($paidTotals['paid_total']??0);
        if($paidSubtotal>(int)$calculated['subtotal']||$paidDiscount>(int)$calculated['discount']||$paidTax>(int)$calculated['tax']||$paidTotal>(int)$calculated['total'])
            throw new SettlementStateConflict('paid_totals_invalid','مجموع پرداخت‌های این حساب ناسازگار است.',409);

        foreach($confirmed as &$order)$order['items']=$byOrder[(int)$order['id']]??[];unset($order);
        $signature=self::accountSignature($session,$confirmed,[
            'paid_quantities'=>$paidQuantities,'paid_subtotal'=>$paidSubtotal,'paid_discount'=>$paidDiscount,
            'paid_taxable'=>$paidTaxable,'paid_tax'=>$paidTax,'paid_total'=>$paidTotal
        ]);
        return [
            'session'=>$session,'orders'=>$confirmed,'items'=>$remainingItems,'allocation_version'=>$allocationVersion,
            'subtotal'=>(int)$calculated['subtotal'],'discount'=>(int)$calculated['discount'],'net'=>(int)$calculated['net'],
            'taxable'=>(int)$calculated['taxable'],'tax'=>(int)$calculated['tax'],'total'=>(int)$calculated['total'],
            'paid_subtotal'=>$paidSubtotal,'paid_discount'=>$paidDiscount,'paid_taxable'=>$paidTaxable,'paid_tax'=>$paidTax,'paid_total'=>$paidTotal,
            'remaining_subtotal'=>max(0,(int)$calculated['subtotal']-$paidSubtotal),
            'remaining_discount'=>max(0,(int)$calculated['discount']-$paidDiscount),
            'remaining_taxable'=>max(0,(int)$calculated['taxable']-$paidTaxable),
            'remaining_tax'=>max(0,(int)$calculated['tax']-$paidTax),
            'remaining_total'=>max(0,(int)$calculated['total']-$paidTotal),
            'receipt_count'=>(int)($paidTotals['receipt_count']??0),'receipts'=>$receipts,'signature'=>$signature,'fully_credited_empty'=>$emptyAfterCredit,
            'mixed_discount_provenance'=>$mixed&&$split!==null,
            'fixed_initial_rebase'=>$fixedInitialPlan===null?null:array_values($fixedInitialPlan),
            'is_complimentary'=>(string)($session['discount_type']??'')==='percent'&&(int)($session['discount_value']??0)===100,
        ];
    }

    /** Revision columns retain their unpaid-only contract, including CHECK constraints.
     * Explicit, consistent JSON metadata records the policy and the paid grant
     * share for the original cohort. Old revisions have no such metadata.
     */
    private static function grantRevisionPolicy(array $rows,array $fallback): array
    {
        $hasMetadata=false;foreach($rows as $r)if(array_key_exists('paid_grant_discount',$r)||array_key_exists('grant_policy_type',$r)||array_key_exists('grant_policy_value',$r)){$hasMetadata=true;break;}
        if(!$hasMetadata)return ['type'=>$fallback['discount_type']??null,'value'=>(int)$fallback['discount_value']];
        $policy=null;
        foreach($rows as $r){
            if(!array_key_exists('grant_policy_type',$r)||!isset($r['grant_policy_value'],$r['paid_grant_discount'])||!is_int($r['grant_policy_value'])||!is_int($r['paid_grant_discount'])||$r['paid_grant_discount']<0)
                throw new SettlementStateConflict('discount_revision_invalid','اطلاعات تخفیف تاریخی ناقص است.',409);
            $type=$r['grant_policy_type'];$value=$r['grant_policy_value'];
            if(!($type===null&&$value===0)&&(!in_array($type,['fixed','percent'],true)||$value<1||($type==='percent'&&$value>100)))
                throw new SettlementStateConflict('discount_revision_invalid','سیاست تخفیف تاریخی معتبر نیست.',409);
            $next=['type'=>$type,'value'=>$value];
            if($policy!==null&&$policy!==$next)throw new SettlementStateConflict('discount_revision_invalid','سیاست تخفیف در خطوط اصلاحیه یکسان نیست.',409);
            $policy=$next;
        }
        return $policy;
    }

    /** Allocate a known combined reduction between the two remaining capacities.
     * No change to the signed amount; final slice consumes both exact balances. */
    private static function splitDiscountAmount(int $initial,int $remaining,int $amount,int $availableUnits,int $units): array
    {
        if($initial<0||$remaining<0||$amount<0||$amount>$initial+$remaining||$units<1||$availableUnits<$units)
            throw new SettlementStateConflict('discount_allocation_invalid','سهم تخفیف سند معتبر نیست.',409);
        $first=TaxService::proportionalTarget($initial,$availableUnits,$units);
        $first=max(0,$amount-$remaining,min($initial,$amount,$first));
        return ['initial'=>$first,'remaining'=>$amount-$first];
    }

    /** Snapshot metadata is evidence only when it matches the physical line. */
    private static function snapshotDiscountParts(array $snapshot,array $line,?int $grantId=null): ?array
    {
        $matches=[];
        foreach((array)($snapshot['items']??[]) as $item)
            if(is_array($item)&&(int)($item['order_item_id']??0)===(int)$line['order_item_id'])$matches[]=$item;
        if(count($matches)!==1)return null;
        $item=$matches[0];$parts=$item['discount_components']??null;
        if(!is_array($parts)||!isset($parts['initial'],$parts['remaining'],$parts['grant_id'])||!is_int($parts['initial'])||!is_int($parts['remaining'])||!is_int($parts['grant_id'])||
            $parts['initial']<0||$parts['remaining']<0||$parts['grant_id']<1||($grantId!==null&&$parts['grant_id']!==$grantId)||
            $parts['initial']+$parts['remaining']!==(int)$line['discount_amount']||
            ($item['quantity']??null)!==(int)$line['quantity']||($item['line_total']??null)!==(int)$line['gross_amount']||($item['line_discount']??null)!==(int)$line['discount_amount'])return null;
        return ['initial'=>$parts['initial'],'remaining'=>$parts['remaining'],'grant_id'=>$parts['grant_id']];
    }

    /** Read signed physical lines with the same active-receipt rules as accountTx.
     * The grant watermark proves pre-grant discounts; post-grant nonzero
     * discounts require exact snapshot evidence on every receipt AND credit. */
    private function mixedDiscountPaidByTx(array $grant,array $paidBy,string $suffix): ?array
    {
        if($grant['paid_max_settlement_id_at_grant']===null||$grant['paid_receipt_count_at_grant']===null||$grant['paid_total_at_grant']===null)return null;
        $sid=(int)$grant['session_id'];$gid=(int)$grant['id'];$watermark=(int)$grant['paid_max_settlement_id_at_grant'];
        $result=[];$sourceCapacity=[];
        $active="NOT EXISTS(SELECT 1 FROM settlement_records rv WHERE rv.reverses_settlement_id=p.id AND rv.status='reversal'".$suffix.")";
        $queries=[
            [1,"SELECT p.id parent_id,p.invoice_snapshot_json,sl.order_item_id,sl.quantity,sl.gross_amount,sl.discount_amount FROM settlement_records p JOIN settlement_record_lines sl ON sl.settlement_id=p.id WHERE p.session_id=? AND p.status='completed' AND ".$active],
            [-1,"SELECT p.id parent_id,c.invoice_snapshot_json,sl.order_item_id,sl.quantity,sl.gross_amount,sl.discount_amount FROM settlement_records c JOIN settlement_records p ON p.id=c.partial_reversal_source_id JOIN settlement_record_lines sl ON sl.settlement_id=c.id WHERE c.session_id=? AND p.session_id=c.session_id AND c.status='reversal' AND p.status='completed' AND p.allocation_version=c.allocation_version AND ".$active]
        ];
        foreach($queries as [$sign,$sql]){
            $q=$this->pdo->prepare($sql.$suffix);$q->execute([$sid]);
            foreach($q->fetchAll(PDO::FETCH_ASSOC) as $l){
                $id=(int)$l['order_item_id'];$d=(int)$l['discount_amount'];
                if($id<1||$d<0)return null;
                if((int)$l['parent_id']<=$watermark)$parts=['initial'=>$d,'remaining'=>0];
                elseif($d===0)$parts=['initial'=>0,'remaining'=>0];
                else{$snap=json_decode((string)$l['invoice_snapshot_json'],true);$parts=is_array($snap)?self::snapshotDiscountParts($snap,$l,$gid):null;if($parts===null)return null;}
                $parent=(int)$l['parent_id'];
                if($sign===1){if(isset($sourceCapacity[$parent][$id]))return null;$sourceCapacity[$parent][$id]=$parts;}
                else{
                    if(!isset($sourceCapacity[$parent][$id]))return null;
                    foreach(['initial','remaining'] as $k){if($parts[$k]>$sourceCapacity[$parent][$id][$k])return null;$sourceCapacity[$parent][$id][$k]-=$parts[$k];}
                }
                foreach(['initial','remaining'] as $k)$result[$id][$k]=($result[$id][$k]??0)+$sign*$parts[$k];
            }
        }
        foreach($paidBy as $id=>$p){$parts=$result[$id]??['initial'=>0,'remaining'=>0];if($parts['initial']<0||$parts['remaining']<0||$parts['initial']+$parts['remaining']!==(int)($p['paid_discount']??0))return null;}
        foreach($result as $id=>$parts)if(!isset($paidBy[$id])&&($parts['initial']!==0||$parts['remaining']!==0))return null;
        return $result;
    }

    /** Fixed invoice discount is a budget for regular orders, not a license
     * to rewrite paid lines. Allocate only the unused budget to unpaid gross. */
    private static function fixedInitialPendingPlan(array &$items,array $split,int $budget): array
    {
        $paid=0;$unpaid=0;$eligible=[];$plan=[];
        foreach($items as $l){
            $id=(int)$l['id'];$p=(int)($split[$id]['initial']??0);
            $qty=(int)$l['quantity'];$pq=(int)$l['paid_quantity'];$unit=(int)$l['unit_price'];
            if($p<0||$pq<0||$pq>$qty||$p>$pq*$unit)
                throw new SettlementStateConflict('paid_allocation_changed','سهم تخفیف اولیه پرداخت‌شده معتبر نیست.',409);
            if(($l['accounting_origin']??'regular')!=='regular'){
                if($p!==0)throw new SettlementStateConflict('paid_allocation_changed','تخفیف ثابت به سفارش خارج از حساب اصلی تعلق ندارد.',409);
                continue;
            }
            $gross=($qty-$pq)*$unit;$paid+=$p;$unpaid+=$gross;
            $eligible[]=['order_item_id'=>$id,'gross_amount'=>$gross];
            $plan[$id]=['order_item_id'=>$id,'quantity'=>$qty,'paid_quantity'=>$pq,
                'paid_initial'=>$p,'unpaid_gross'=>$gross,'initial_discount'=>$p];
        }
        if($paid>$budget)throw new SettlementStateConflict('paid_allocation_changed','تخفیف اولیه ثبت‌شده بیش از بودجه است.',409);
        usort($eligible,static fn(array $a,array $b):int=>$a['order_item_id']<=>$b['order_item_id']);
        foreach(TaxService::allocateInvoiceDiscount($eligible,min($budget-$paid,$unpaid)) as $l)
            $plan[$l['order_item_id']]['initial_discount']+=(int)$l['invoice_discount_amount'];
        foreach($items as &$l){$id=(int)$l['id'];if(isset($plan[$id]))$l['invoice_initial_discount_amount']=$plan[$id]['initial_discount'];}unset($l);
        ksort($plan,SORT_NUMERIC);return $plan;
    }

    /** Read the frozen initial plan before applying the additional grant.
     * Subsequent payment quantities can grow, but the allocation cannot move. */
    private static function restoreFixedInitialPlan(array &$items,array &$fullBy,array &$calc,array $rows,int $budget): void
    {
        $by=[];$paid=0;$capacity=0;$total=0;
        foreach($rows as $r){
            foreach(['order_item_id','quantity','paid_quantity','paid_initial','unpaid_gross','initial_discount','tax','taxable'] as $k)
                if(!isset($r[$k])||!is_int($r[$k])||$r[$k]<0)throw new SettlementStateConflict('discount_revision_invalid','جزئیات تخفیف اولیه ناقص است.',409);
            $id=$r['order_item_id'];if($id<1||isset($by[$id])||$r['paid_quantity']>$r['quantity']||$r['initial_discount']<$r['paid_initial']||$r['initial_discount']-$r['paid_initial']>$r['unpaid_gross'])
                throw new SettlementStateConflict('discount_revision_invalid','تخصیص تخفیف اولیه معتبر نیست.',409);
            $by[$id]=$r;$paid+=$r['paid_initial'];$capacity+=$r['unpaid_gross'];$total+=$r['initial_discount'];
        }
        if($paid>$budget||$total!==$paid+min($budget-$paid,$capacity))
            throw new SettlementStateConflict('discount_revision_invalid','جمع تخفیف اولیه با بودجه تطبیق ندارد.',409);
        foreach($items as &$l){
            if(($l['accounting_origin']??'regular')!=='regular')continue;
            $id=(int)$l['id'];$r=$by[$id]??null;$old=$fullBy[$id];$unit=(int)$l['unit_price'];$gross=(int)$l['quantity']*$unit;
            if(!$r||$r['quantity']!==(int)$l['quantity']||$r['unpaid_gross']!==($r['quantity']-$r['paid_quantity'])*$unit||$r['paid_initial']>$r['paid_quantity']*$unit||
                $r['paid_quantity']>(int)$l['paid_quantity']||$r['paid_initial']>(int)$l['paid_initial_discount_amount']||$r['initial_discount']<(int)$l['paid_initial_discount_amount']||
                $r['initial_discount']>$gross||$r['taxable']>$gross-$r['initial_discount'])
                throw new SettlementStateConflict('discounted_line_changed','قلم تخفیف اولیه با اصلاحیه تطبیق ندارد.',409);
            unset($by[$id]);$delta=$r['initial_discount']-(int)$old['invoice_discount_amount'];$dt=$r['tax']-(int)$old['invoice_tax_amount'];
            $calc['discount']+=$delta;$calc['net']-=$delta;$calc['tax']+=$dt;
            $calc['taxable']+=$r['taxable']-(int)$old['invoice_taxable_amount'];$calc['total']+=$dt-$delta;
            $l['invoice_discount_amount']=$l['invoice_initial_discount_amount']=$r['initial_discount'];$l['invoice_tax_amount']=$r['tax'];
            $fullBy[$id]['invoice_discount_amount']=$r['initial_discount'];$fullBy[$id]['invoice_tax_amount']=$r['tax'];$fullBy[$id]['invoice_taxable_amount']=$r['taxable'];
        }unset($l);
        if($by)throw new SettlementStateConflict('discount_revision_invalid','اقلام تخفیف اولیه با حساب تطبیق ندارند.',409);
    }

    /** Build a temporary unpaid basis while preserving historical paid economics. */
    private static function paidGrantRebaseBasis(array &$items,array $paidBy,array $paidTotals,int $subtotal,?array $split=null): array
    {
        $sum=['paid_subtotal'=>0,'paid_discount'=>0,'paid_taxable'=>0,'paid_tax'=>0,'paid_total'=>0];
        $result=['subtotal'=>$subtotal,'discount'=>0,'net'=>$subtotal,'taxable'=>0,'tax'=>0,'total'=>$subtotal];
        $gross=0;
        foreach($items as &$line){
            $id=(int)$line['id'];$p=$paidBy[$id]??[];unset($paidBy[$id]);
            $qty=(int)$line['quantity'];$paid=(int)$line['paid_quantity'];$unit=(int)$line['unit_price'];
            $pg=(int)($p['paid_gross']??0);$pd=(int)($p['paid_discount']??0);$pn=(int)($p['paid_net']??0);
            $pt=(int)($p['paid_taxable']??0);$tax=(int)($p['paid_tax']??0);$pf=(int)($p['paid_final']??0);
            $taxable=!in_array((string)$line['tax_policy_snapshot'],['disabled','exempt'],true);
            if($qty<1||$paid<0||$paid>$qty||$unit<0||$pg!==$paid*$unit||$pd<0||$pd>$pg||$pn!==$pg-$pd||$tax<0||$pf!==$pn+$tax||$pt!==($taxable?$pn:0)||(!$taxable&&$tax!==0)||($paid===0&&$pf!==0))
                throw new SettlementStateConflict('paid_allocation_changed','جزئیات پرداخت قبلی با قلم اصلاح‌شده مطابق نیست.',409);
            $initialPending=0;
            if($split!==null){
                $parts=$split[$id]??['initial'=>0,'remaining'=>0];
                $fullInitial=(int)$line['invoice_initial_discount_amount'];
                $initialPending=$fullInitial-$parts['initial'];
                // The original invoice policy is still computed by TaxService.
                // Do not move a paid initial discount to another line, or force
                // a fixed/rounded historical share into an incompatible new bill.
                if($parts['initial']<0||$parts['remaining']<0||$parts['initial']+$parts['remaining']!==$pd||$initialPending<0||$initialPending>($qty-$paid)*$unit)
                    throw new SettlementStateConflict('paid_allocation_changed','سهم تخفیف اولیه پرداخت‌شده با حساب اصلاح‌شده سازگار نیست.',409);
            }
            $unpaidTaxable=$taxable?(($qty-$paid)*$unit-$initialPending):0;
            $unpaidTax=TaxService::roundAmount($unpaidTaxable,(int)$line['tax_rate_bps_snapshot']);
            $baseDiscount=$pd+$initialPending;
            $line['invoice_discount_amount']=$baseDiscount;$line['invoice_tax_amount']=$tax+$unpaidTax;
            $line['invoice_taxable_amount']=$pt+$unpaidTaxable;
            $gross+=$qty*$unit;$result['discount']+=$baseDiscount;$result['net']-=$baseDiscount;
            $result['taxable']+=$pt+$unpaidTaxable;$result['tax']+=$tax+$unpaidTax;$result['total']+=$tax+$unpaidTax-$baseDiscount;
            $sum['paid_subtotal']+=$pg;$sum['paid_discount']+=$pd;$sum['paid_taxable']+=$pt;$sum['paid_tax']+=$tax;$sum['paid_total']+=$pf;
        }
        unset($line);
        foreach($paidBy as $p)foreach(['paid_quantity','paid_gross','paid_discount','paid_net','paid_taxable','paid_tax','paid_final'] as $k)
            if((int)($p[$k]??0)!==0)throw new SettlementStateConflict('paid_allocation_changed','برای قلم حذف‌شده هنوز پرداخت ثبت شده است.',409);
        foreach($sum as $k=>$v)if($v!==(int)($paidTotals[$k]??0))throw new SettlementStateConflict('paid_totals_invalid','جمع خطوط پرداخت با اسناد مالی تطبیق ندارد.',409);
        if($gross!==$subtotal)throw new SettlementStateConflict('subtotal_mismatch','جمع اقلام سفارش با مبلغ حساب هماهنگ نیست.',409);
        return $result;
    }

    /** Verify full immutable receipt pairs, with no partial credits or fabricated tender. */
    public static function verifyFullReversalPairs(PDO $pdo,array $records,bool $lock=true,bool $allowActive=false): array
    {
        $suffix=$lock?' FOR UPDATE':'';
        $fail=static function(): never {throw new SettlementStateConflict('reversed_history_mismatch','اسناد مالی برگشت‌خورده با رسیدهای اصلی تطبیق ندارند.',409);};
        $parents=[];$credits=[];$matchedLines=[];
        foreach($records as $r){
            if($r['partial_reversal_source_id']!==null)$fail();
            if($r['status']==='completed'&&$r['reverses_settlement_id']===null){$parents[(int)$r['id']]=$r;continue;}
            $parent=(int)$r['reverses_settlement_id'];
            if($r['status']!=='reversal'||$parent<1||isset($credits[$parent]))$fail();
            $credits[$parent]=$r;
        }
        if(!$parents||array_diff_key($credits,$parents)||(!$allowActive&&count($parents)!==count($credits)))$fail();
        $lines=$pdo->prepare('SELECT order_item_id,order_id,item_id_snapshot,item_name_snapshot,unit_price_snapshot,quantity,gross_amount,discount_amount,net_amount,taxable_amount,tax_rate_bps,tax_amount,final_amount FROM settlement_record_lines WHERE settlement_id=? ORDER BY id'.$suffix);
        $tenders=$pdo->prepare('SELECT tender_type,amount FROM settlement_tender_allocations WHERE settlement_id=? ORDER BY tender_type'.$suffix);
        foreach($parents as $id=>$p){
            $v=$credits[$id]??null;if(!is_array($v)&&!$allowActive)$fail();
            if($v!==null)foreach(['destination','tender_capture_status','allocation_version','subtotal','discount','taxable_amount','tax_amount','total'] as $field)if($p[$field]!==$v[$field])$fail();
            $lines->execute([$id]);$a=$lines->fetchAll(PDO::FETCH_ASSOC);
            if($v!==null){$lines->execute([(int)$v['id']]);$b=$lines->fetchAll(PDO::FETCH_ASSOC);if($a!==$b)$fail();}
            if(!$a||array_sum(array_column($a,'final_amount'))!==(int)$p['total'])$fail();
            foreach(['gross_amount'=>'subtotal','discount_amount'=>'discount','taxable_amount'=>'taxable_amount','tax_amount'=>'tax_amount'] as $lineKey=>$receiptKey)if(array_sum(array_column($a,$lineKey))!==(int)$p[$receiptKey])$fail();
            $matchedLines[$id]=$a;
            $tenders->execute([$id]);$a=$tenders->fetchAll(PDO::FETCH_ASSOC);
            if($v!==null){$tenders->execute([(int)$v['id']]);$b=$tenders->fetchAll(PDO::FETCH_ASSOC);if($a!==$b)$fail();}
            if($p['destination']==='direct'){
                if($p['tender_capture_status']==='recorded'&&(!$a||array_sum(array_column($a,'amount'))!==(int)$p['total']))$fail();
                if($p['tender_capture_status']==='legacy_missing'&&$a&&array_sum(array_column($a,'amount'))!==(int)$p['total'])$fail();
                if($p['tender_capture_status']==='not_applicable'&&((int)$p['total']!==0||$a))$fail();
            }elseif($a||$p['tender_capture_status']!=='not_applicable')$fail();
        }
        return ['parents'=>$parents,'lines'=>$matchedLines,'reversed_lines'=>array_intersect_key($matchedLines,$credits)];
    }

    /** The ORIGINAL grant cohort is recoverable only if exact historical receipts
     * reproduce its saved count, maximum ID, total and quantities. A pre-grant
     * reversal or partial credit that cannot be uniquely resolved stays blocked. */
    private function reversedGrantOriginQuantities(array $grant,array $originalRows,string $suffix): array
    {
        $watermark=(int)($grant['paid_max_settlement_id_at_grant']??0);
        if($watermark<1||$grant['paid_receipt_count_at_grant']===null||$grant['paid_total_at_grant']===null)return [];
        $sid=(int)$grant['session_id'];
        $q=$this->pdo->prepare("SELECT id,status,reverses_settlement_id,partial_reversal_source_id,destination,tender_capture_status,allocation_version,subtotal,discount,taxable_amount,tax_amount,total FROM settlement_records WHERE session_id=? AND ((status='completed' AND id<=?) OR (status='reversal' AND (reverses_settlement_id<=? OR partial_reversal_source_id<=?))) ORDER BY id".$suffix);
        $q->execute([$sid,$watermark,$watermark,$watermark]);$records=$q->fetchAll(PDO::FETCH_ASSOC)?:[];
        if(!$records)return [];
        // An earlier reversal was already outside the active grant cohort; never
        // reconstruct a subset by guessing. Active originals are verified, not credited.
        foreach($records as $record)if($record['status']==='reversal'&&(int)$record['id']<=$watermark)return [];
        $matched=self::verifyFullReversalPairs($this->pdo,$records,$suffix!=='',true);
        $parents=$matched['parents'];
        if(count($parents)!==(int)$grant['paid_receipt_count_at_grant']||max(array_keys($parents))!==$watermark||array_sum(array_column($parents,'total'))!==(int)$grant['paid_total_at_grant'])return [];
        $qty=[];foreach($matched['lines'] as $lines)foreach($lines as $line){$id=(int)$line['order_item_id'];if($id<1||(int)$line['quantity']<1)return [];$qty[$id]=($qty[$id]??0)+(int)$line['quantity'];}
        foreach($originalRows as $row)if((int)$row['paid_quantity_at_grant']!==($qty[(int)$row['order_item_id']]??0))return [];
        $reversed=[];foreach($matched['reversed_lines'] as $lines)foreach($lines as $line){$id=(int)$line['order_item_id'];$reversed[$id]=($reversed[$id]??0)+(int)$line['quantity'];}
        return $reversed;
    }

    /** The original receipt cohort and actual signed credits prove the watermark.
     * Post-grant direct payments use the stricter historical allocation path.
     */
    private function assertGrantCreditWatermarkTx(array $grant,array $account,bool $fullCancellation=false): void
    {
        if($this->hasPostGrantPayments($grant,$account)){
            $this->assertPostGrantLedgerTx($grant,$account,$fullCancellation);return;
        }
        if($grant['paid_receipt_count_at_grant']===null||$grant['paid_max_settlement_id_at_grant']===null||$grant['paid_total_at_grant']===null||
           (int)$grant['paid_receipt_count_at_grant']!==(int)$account['receipt_count']||
           (int)$grant['paid_max_settlement_id_at_grant']!==(int)($account['receipts'][0]['id']??0)||
           (int)$account['paid_total']<0||(int)$account['paid_total']>(int)$grant['paid_total_at_grant'])
            throw new SettlementStateConflict('paid_after_discount_grant','پس از تخفیف، رسیدهای پرداخت تغییر کرده‌اند؛ اصلاح خودکار مجاز نیست.',409);
        if((int)$grant['paid_total_at_grant']===(int)$account['paid_total'])return;
        $q=$this->pdo->prepare("SELECT COALESCE(SUM(c.total),0) FROM settlement_records c JOIN settlement_records p ON p.id=c.partial_reversal_source_id WHERE c.session_id=? AND p.session_id=c.session_id AND p.status='completed' AND c.status='reversal' AND p.id<=? AND p.allocation_version=c.allocation_version AND NOT EXISTS(SELECT 1 FROM settlement_records rv WHERE rv.reverses_settlement_id=p.id AND rv.status='reversal')");
        $q->execute([(int)$grant['session_id'],(int)$grant['paid_max_settlement_id_at_grant']]);
        if((int)$q->fetchColumn()<(int)$grant['paid_total_at_grant']-(int)$account['paid_total'])
            throw new SettlementStateConflict('discount_credit_watermark_invalid','کاهش مبلغ پرداختی با اسناد برگشت معتبر تطبیق ندارد.',409);
    }

    private function hasPostGrantPayments(array $grant,array $account): bool
    {
        return $grant['paid_max_settlement_id_at_grant']!==null&&
            (int)($account['receipts'][0]['id']??0)>(int)$grant['paid_max_settlement_id_at_grant'];
    }

    private function assertPostGrantLedgerTx(array $grant,array $account,bool $fullCancellation=false): void
    {
        if((!$fullCancellation&&(int)($account['session']['discount_value']??0)!==0&&empty($account['mixed_discount_provenance']))||$grant['paid_receipt_count_at_grant']===null||$grant['paid_total_at_grant']===null||
            (int)$grant['session_id']!==(int)$account['session']['id']||(int)$account['paid_total']<0)
            throw new SettlementStateConflict('discount_rebase_unsupported','تفکیک تخفیف اولیه و تخفیف مانده نیازمند بررسی است.',409);
        $watermark=(int)$grant['paid_max_settlement_id_at_grant'];$sid=(int)$grant['session_id'];
        $q=$this->pdo->prepare("SELECT COUNT(*) n,COALESCE(MAX(sr.id),0) max_id,COALESCE(SUM(sr.total),0) total FROM settlement_records sr WHERE sr.session_id=? AND sr.id<=? AND sr.status='completed' AND NOT EXISTS(SELECT 1 FROM settlement_records rv WHERE rv.reverses_settlement_id=sr.id AND rv.status='reversal')");
        $q->execute([$sid,$watermark]);$old=$q->fetch(PDO::FETCH_ASSOC);
        if((int)$old['n']!==(int)$grant['paid_receipt_count_at_grant']||(int)$old['max_id']!==$watermark||(int)$old['total']<(int)$grant['paid_total_at_grant'])
            throw new SettlementStateConflict('discount_credit_watermark_invalid','رسیدهای اصلی تخفیف با تاریخچه حساب تطبیق ندارد.',409);
        $q=$this->pdo->prepare("SELECT COALESCE(SUM(c.total),0) FROM settlement_records c JOIN settlement_records p ON p.id=c.partial_reversal_source_id WHERE c.session_id=? AND p.session_id=c.session_id AND p.status='completed' AND c.status='reversal' AND p.id<=? AND p.allocation_version=c.allocation_version AND NOT EXISTS(SELECT 1 FROM settlement_records rv WHERE rv.reverses_settlement_id=p.id AND rv.status='reversal')");
        $q->execute([$sid,$watermark]);$credited=(int)$q->fetchColumn();
        if($credited<0||$credited>(int)$old['total']||(int)$old['total']-$credited>(int)$grant['paid_total_at_grant'])
            throw new SettlementStateConflict('discount_credit_watermark_invalid','گردش مالی رسیدهای اولیه با تخفیف ثبت‌شده تطبیق ندارد.',409);
        $q=$this->pdo->prepare("SELECT COUNT(*) FROM settlement_records sr WHERE sr.session_id=? AND sr.id>? AND sr.status='completed' AND (sr.destination<>'direct' OR NOT EXISTS(SELECT 1 FROM settlement_record_lines sl WHERE sl.settlement_id=sr.id))");
        $q->execute([$sid,$watermark]);if((int)$q->fetchColumn()>0)
            throw new SettlementStateConflict('discount_rebase_unsupported','برگشت خودکار سند غیرمستقیم یا فاقد جزئیات مجاز نیست.',409);
    }

    public function assertGrantRefundEligibleTx(int $sessionId,bool $fullCancellation=false): void
    {
        if(!$this->pdo->inTransaction())throw new \LogicException('Refund requires an open transaction.');
        $q=$this->pdo->prepare('SELECT * FROM remaining_account_discount_grants WHERE session_id=? FOR UPDATE');
        $q->execute([$sessionId]);$grant=$q->fetch(PDO::FETCH_ASSOC);
        if(is_array($grant))$this->assertGrantCreditWatermarkTx($grant,$this->accountTx($sessionId),$fullCancellation);
    }

    /** Recalculate the existing unpaid discount after a quantity correction.
     * The original grant and receipts are immutable. Only the ORIGINAL cohort
     * and proven historical allocations are eligible.
     */
    public function rebaseRemainingDiscountAfterAdjustmentTx(int $sessionId,string $requestId,array $actor,bool $fullCancellation=false): void
    {
        if(!$this->pdo->inTransaction())throw new \LogicException('Order adjustment requires an open transaction.');
        $this->assertNoPendingPartialExternalTx($sessionId);
        $q=$this->pdo->prepare('SELECT * FROM remaining_account_discount_grants WHERE session_id=? FOR UPDATE');
        $q->execute([$sessionId]);$grant=$q->fetch(PDO::FETCH_ASSOC);if(!is_array($grant))return;
        // Determine the receipt cohort without interpreting a stale grant after
        // the order mutation. The normal account is checked before mutation.
        $q=$this->pdo->prepare("SELECT COALESCE(MAX(sr.id),0) FROM settlement_records sr WHERE sr.session_id=? AND sr.status='completed' AND NOT EXISTS(SELECT 1 FROM settlement_records rv WHERE rv.reverses_settlement_id=sr.id AND rv.status='reversal')");
        $q->execute([$sessionId]);$post=$grant['paid_max_settlement_id_at_grant']!==null&&(int)$q->fetchColumn()>(int)$grant['paid_max_settlement_id_at_grant'];
        $base=$post&&!$fullCancellation?$this->buildAccountTx($sessionId,true,true,true):$this->accountTx($sessionId,true);
        // A complete cancellation needs no split between initial and grant discounts:
        // all historical receipt components must have reconciled to zero.
        if($fullCancellation&&($base['orders']!==[]||$base['items']!==[]||empty($base['fully_credited_empty'])))
            throw new SettlementStateConflict('cancel_closure_not_empty','لغو کامل هنوز از نظر مالی تطبیق نیافته است.',409);
        $this->assertGrantCreditWatermarkTx($grant,$base,$fullCancellation);
        $gid=(int)$grant['id'];
        $q=$this->pdo->prepare('SELECT order_item_id FROM remaining_account_discount_lines WHERE grant_id=? ORDER BY order_item_id FOR UPDATE');
        $q->execute([$gid]);$ids=array_map('intval',$q->fetchAll(PDO::FETCH_COLUMN));
        if(!$ids)throw new SettlementStateConflict('discount_grant_invalid','تخصیص اولیه تخفیف در دسترس نیست.',409);
        $q=$this->pdo->prepare('SELECT revision_no,discount_type,discount_value,allocation_json FROM remaining_account_discount_revisions WHERE grant_id=? ORDER BY revision_no DESC LIMIT 1 FOR UPDATE');
        $q->execute([$gid]);$rev=$q->fetch(PDO::FETCH_ASSOC);$effective=is_array($rev)?$rev:$grant;
        $priorRows=is_array($rev)?json_decode((string)$rev['allocation_json'],true):[];
        if(!is_array($priorRows)||!array_is_list($priorRows)||(is_array($rev)&&count($priorRows)!==count($ids)))
            throw new SettlementStateConflict('discount_revision_invalid','سند اصلاحیه تخفیف معتبر نیست.',409);
        if(is_array($rev)){
            $priorIds=array_map(static fn(array $r):int=>(int)($r['order_item_id']??0),$priorRows);sort($priorIds,SORT_NUMERIC);$expectedIds=$ids;sort($expectedIds,SORT_NUMERIC);
            if($priorIds!==$expectedIds)throw new SettlementStateConflict('discount_revision_invalid','اقلام اصلاحیه با سند اولیه تطبیق ندارند.',409);
        }
        $policy=self::grantRevisionPolicy($priorRows,$effective);
        $type=$policy['type'];$value=$policy['value'];
        $net=(int)$base['remaining_subtotal']-(int)$base['remaining_discount'];
        $policyType=$type;$policyValue=$value;
        $mixed=!empty($base['mixed_discount_provenance'])&&(int)($base['session']['discount_value']??0)!==0;
        if($post){
            $paidGrant=0;
            foreach($base['items'] as $l){
                $share=$mixed?(int)$l['paid_grant_discount_amount']:(int)$l['paid_discount_amount'];
                if($share>0&&!in_array((int)$l['id'],$ids,true))
                    throw new SettlementStateConflict('discount_cohort_changed','تخفیف پرداخت‌شده خارج از اقلام سند اولیه است.',409);
                $paidGrant+=$share;
            }
            if($type==='fixed'){
                if($paidGrant>$value)throw new SettlementStateConflict('discount_allocation_invalid','تخفیف پرداخت‌شده بیشتر از سقف تخفیف است.',409);
                $value-=$paidGrant;
            }
        }
        // A fixed grant may not exceed the remaining unpaid net. Cap its effective
        // amount; never change an earlier receipt or add a new eligible product.
        if($net<1||$type===null||self::discountAmount($net,$type,$value)===0){$type=null;$value=0;}
        elseif($type==='fixed')$value=min($value,$net);
        $byId=[];foreach($base['items'] as $l)$byId[(int)$l['id']]=$l;
        if($net>0){
            $plan=$this->remainingDiscountPlanTx($base,$type,$value,true);$preview=$plan['preview'];$alloc=[];
            foreach($plan['allocations'] as $l){$id=(int)$l['order_item_id'];if(!in_array($id,$ids,true))throw new SettlementStateConflict('discount_cohort_changed','قلم جدید نمی‌تواند خودکار وارد تخفیف قبلی شود.',409);$alloc[$id]=$l;}
        }else{
            $preview=['discount_type'=>null,'discount_value'=>0,'subtotal'=>0,'discount_amount'=>0,'total'=>(int)$base['remaining_total']];$alloc=[];
        }
        foreach($ids as $id){
            if(isset($alloc[$id]))continue;
            $l=$byId[$id]??null;
            if($l!==null&&(int)$l['remaining_quantity']>0&&(int)$l['unit_price']*(int)$l['remaining_quantity']>((int)$l['invoice_discount_amount']-(int)$l['paid_discount_amount']))
                throw new SettlementStateConflict('discount_allocation_mismatch','قلم مشمول تخفیف بدون تخصیص مانده است.',409);
            $alloc[$id]=['order_item_id'=>$id,'quantity_snapshot'=>(int)($l['quantity']??0),'paid_quantity_at_grant'=>(int)($l['paid_quantity']??0),
                'original_discount_snapshot'=>(int)($l['invoice_discount_amount']??0),'discount_amount'=>0,
                'invoice_tax_after_grant'=>(int)($l['invoice_tax_amount']??0),'invoice_taxable_after_grant'=>(int)($l['paid_taxable_amount']??0)];
        }
        if($post){
            foreach($alloc as $id=>&$l){
                $l['original_discount_snapshot']=$mixed?(int)($byId[$id]['invoice_initial_discount_amount']??0):0;
                $l['paid_grant_discount']=$mixed?(int)($byId[$id]['paid_grant_discount_amount']??0):(int)($byId[$id]['paid_discount_amount']??0);
                $l['grant_policy_type']=$policyType;$l['grant_policy_value']=$policyValue;
            }
            unset($l);
            // discount_amount remains UNPAID only, as required by migration 0084.
            // The reader adds the explicit historical share without rewriting receipts.
        }
        ksort($alloc,SORT_NUMERIC);
        if($base['fixed_initial_rebase']!==null){
            $first=array_key_first($alloc);$alloc[$first]['fixed_initial_rebase']=$base['fixed_initial_rebase'];
        }
        $reason='بازتخصیص تخفیف مانده پس از اصلاح تعداد سفارش';
        $rid='order-discount-'.substr(hash('sha256',$requestId.'|'.$sessionId),0,48);
        $this->pdo->prepare('INSERT INTO remaining_account_discount_revisions(grant_id,revision_no,request_id,discount_type,discount_value,base_unpaid_subtotal,discount_amount,remaining_total_after,allocation_json,reason,actor_user_id) VALUES(?,?,?,?,?,?,?,?,?,?,?)')
            ->execute([$gid,(int)($rev['revision_no']??0)+1,$rid,$preview['discount_type'],$preview['discount_value'],$preview['subtotal'],$preview['discount_amount'],$preview['total'],json_encode(array_values($alloc),JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR),$reason,(int)$actor['id']]);
        $after=$this->accountTx($sessionId);
        if((int)$after['remaining_total']!==(int)$preview['total'])throw new SettlementStateConflict('discount_readback_mismatch','اصلاحیه تخفیف با مانده حساب مطابق نیست.',409);
        $this->invalidateRemainingDiscountProjectionTx($sessionId);
        $this->audit('settlement.remaining_discount_rebased','table_session',$sessionId,(int)$actor['id'],['grant_id'=>$gid,'request_id'=>$rid,'discount_amount'=>$preview['discount_amount'],'original_receipts_immutable'=>true]);
    }

    /** Only called by the transactional cancellation owner after every selected
     * round was credited and stock cancellation recorded. No new money is collected. */
    public function closeFullyCancelledAccountTx(int $sessionId,string $requestId,array $actor): array
    {
        if(!$this->pdo->inTransaction())throw new \LogicException('Cancellation closure requires an open transaction.');
        $account=$this->accountTx($sessionId);
        if($account['orders']!==[]||$account['items']!==[]||empty($account['fully_credited_empty']))
            throw new SettlementStateConflict('cancel_closure_not_empty','همه نوبت‌ها و اسناد برگشت هنوز تطبیق نیافته‌اند.',409);
        // The same immutable receipt set must reconcile by tender, not merely total.
        $q=$this->pdo->prepare("SELECT t.tender_type,SUM(CASE WHEN r.status='completed' THEN t.amount ELSE -t.amount END) balance
            FROM settlement_tender_allocations t JOIN settlement_records r ON r.id=t.settlement_id
            WHERE r.session_id=? AND ((r.status='completed' AND NOT EXISTS(SELECT 1 FROM settlement_records v WHERE v.reverses_settlement_id=r.id AND v.status='reversal' FOR UPDATE))
              OR (r.status='reversal' AND r.partial_reversal_source_id IS NOT NULL)) GROUP BY t.tender_type FOR UPDATE");
        $q->execute([$sessionId]);
        foreach($q->fetchAll(PDO::FETCH_ASSOC) as $t)if((int)$t['balance']!==0)
            throw new SettlementStateConflict('cancel_closure_tender_mismatch','گردش روش‌های پرداخت حساب لغوشده صفر نیست.',409);
        $rid='cancel-close-'.substr(hash('sha256',$requestId.'|'.$sessionId),0,48);
        $result=$this->settle(['session_id'=>$sessionId,'expected_session_id'=>$sessionId,
            'expected_remaining_total'=>0,'expected_signature'=>$account['signature'],'request_id'=>$rid,
            'mode'=>'full','destination'=>'direct','selection'=>[],'tenders'=>[],'print_receipt'=>false],$actor);
        if(empty($result['closes_session'])||(int)$result['total_amount']!==0)
            throw new SettlementStateConflict('cancel_closure_failed','بستن مالی حساب لغوشده تأیید نشد.',409);
        return $result;
    }

    /** Check the financial state before and after an order correction under its transaction. */
    public function orderAdjustmentStateTx(int $sessionId): array
    {
        if(!$this->pdo->inTransaction())throw new \LogicException('Order adjustment requires an open transaction.');
        $account=$this->accountTx($sessionId);
        $legacy=$this->pdo->prepare("SELECT 1 FROM settlement_records sr WHERE sr.session_id=? AND sr.status='completed' AND NOT EXISTS(SELECT 1 FROM settlement_records rv WHERE rv.reverses_settlement_id=sr.id AND rv.status='reversal' FOR UPDATE) AND NOT EXISTS(SELECT 1 FROM settlement_record_lines sl WHERE sl.settlement_id=sr.id FOR UPDATE) LIMIT 1 FOR UPDATE");
        $legacy->execute([$sessionId]);if($legacy->fetchColumn()!==false)throw new SettlementStateConflict('paid_allocation_unknown','جزئیات تخصیص پرداخت قبلی در دسترس نیست.',409);
        // Do not close an account implicitly; a zero remaining quantity needs an explicit financial closure workflow.
        $review=$this->reviewAllRemaining($account);
        foreach(['subtotal','discount','taxable','tax','total'] as $key){
            if((int)$review[$key]!== (int)$account['remaining_'.$key])throw new SettlementStateConflict('paid_allocation_changed','پس از اصلاح، مانده حساب با اسناد مالی قبلی سازگار نیست.',409);
        }
        $paid=[];foreach($account['items'] as $item)if((int)$item['paid_quantity']>0)$paid[(int)$item['id']]=(int)$item['paid_quantity'];
        ksort($paid,SORT_NUMERIC);
        return ['paid_quantities'=>$paid,'paid_subtotal'=>$account['paid_subtotal'],'paid_discount'=>$account['paid_discount'],'paid_taxable'=>$account['paid_taxable'],'paid_tax'=>$account['paid_tax'],'paid_total'=>$account['paid_total'],'receipt_count'=>$account['receipt_count']];
    }

    private function reviewAllRemaining(array $account): array
    {
        $selection=[];foreach($account['items'] as $item)if((int)$item['remaining_quantity']>0)$selection[(int)$item['id']]=(int)$item['remaining_quantity'];
        if(!$selection){
            // All quantities were already paid and the last unpaid quantity was
            // removed. A full direct close may issue a zero-value closure document.
            // Never treat an inconsistent ledger or an empty unpaid account as paid.
            if((int)($account['receipt_count']??0)<1||(empty($account['items'])&&empty($account['fully_credited_empty'])))
                throw new SettlementStateConflict('nothing_remaining','برای این حساب مانده‌ای جهت تسویه وجود ندارد.',409);
            foreach(['subtotal','discount','taxable','tax','total'] as $key){
                if((int)$account[$key] !== (int)$account['paid_'.$key] || (int)$account['remaining_'.$key]!==0)
                    throw new SettlementStateConflict('paid_allocation_changed','جمع سندهای پرداخت با حساب برابر نیست.',409);
            }
            return ['selection'=>[],'lines'=>[],'subtotal'=>0,'discount'=>0,'net'=>0,'taxable'=>0,'tax'=>0,'total'=>0,
                'closes_session'=>true,'closure_only'=>true,'remaining_subtotal'=>0,'remaining_discount'=>0,
                'remaining_taxable'=>0,'remaining_tax'=>0,'remaining_total'=>0];
        }
        return $this->reviewSelection($account,$selection);
    }

    private function reviewSelection(array $account,array $selection): array
    {
        $items=[];foreach($account['items'] as $item)$items[(int)$item['id']]=$item;
        $lines=[];$subtotal=0;$discount=0;$taxable=0;$tax=0;$total=0;
        foreach($selection as $itemId=>$quantity){
            $item=$items[$itemId]??null;
            if(!$item||$quantity<1||(int)$item['remaining_quantity']<$quantity)
                throw new SettlementStateConflict('selection_changed','یکی از اقلام انتخاب‌شده قبلاً پرداخت شده یا تعداد مانده آن تغییر کرده است.',409);
            $ordered=(int)$item['quantity'];$paidQty=(int)$item['paid_quantity'];$newPaidQty=$paidQty+$quantity;
            $gross=(int)$item['unit_price']*$quantity;
            $fullDiscount=(int)$item['invoice_discount_amount'];
            $targetDiscount=TaxService::proportionalTarget($fullDiscount,$ordered,$newPaidQty,$newPaidQty===$ordered);
            if(!empty($item['remaining_grant'])){
                $outstandingDiscount=max(0,$fullDiscount-(int)$item['paid_discount_amount']);
                $lineDiscount=TaxService::proportionalTarget($outstandingDiscount,(int)$item['remaining_quantity'],$quantity,$quantity===(int)$item['remaining_quantity']);
            }else{
                $lineDiscount=max(0,$targetDiscount-(int)$item['paid_discount_amount']);
            }
            $lineDiscount=min($gross,$lineDiscount);
            $net=$gross-$lineDiscount;
            $policy=(string)($item['tax_policy_snapshot']??'disabled');$rate=max(0,min(10000,(int)($item['tax_rate_bps_snapshot']??0)));
            $lineTaxable=($policy!=='disabled'&&$policy!=='exempt')?$net:0;
            $cumulativeGross=(int)$item['unit_price']*$newPaidQty;$cumulativeNet=$cumulativeGross-$targetDiscount;
            $targetTax=$lineTaxable>0?TaxService::roundAmount($cumulativeNet,$rate):0;
            if(!empty($item['remaining_grant'])){
                $taxPending=max(0,(int)$item['invoice_tax_amount']-(int)$item['paid_tax_amount']);
                $lineTax=TaxService::proportionalTarget($taxPending,(int)$item['remaining_quantity'],$quantity,$quantity===(int)$item['remaining_quantity']);
            }else{
                $lineTax=max(0,$targetTax-(int)$item['paid_tax_amount']);
            }
            $final=$net+$lineTax;
            $lines[]=[
                'order_item_id'=>$itemId,'order_id'=>(int)$item['order_id'],
                'item_id_snapshot'=>$item['item_id']!==null?(int)$item['item_id']:null,
                'item_name_snapshot'=>(string)$item['item_name'],'unit_price_snapshot'=>(int)$item['unit_price'],
                'quantity'=>$quantity,'gross_amount'=>$gross,'discount_amount'=>$lineDiscount,'net_amount'=>$net,
                'taxable_amount'=>$lineTaxable,'tax_rate_bps'=>$rate,'tax_amount'=>$lineTax,'final_amount'=>$final,
                'note'=>trim((string)($item['item_note']??''))?:null
            ];
            if(isset($item['discount_provenance_grant_id'])){
                $initial=(int)$item['invoice_initial_discount_amount']-(int)$item['paid_initial_discount_amount'];
                $grant=(int)$item['invoice_grant_discount_amount']-(int)$item['paid_grant_discount_amount'];
                // Only attach a provable split. A historical incompatible
                // allocation still uses the old payment amount, not a guess.
                if($initial>=0&&$grant>=0&&$initial+$grant===$fullDiscount-(int)$item['paid_discount_amount']){
                    $parts=self::splitDiscountAmount($initial,$grant,$lineDiscount,(int)$item['remaining_quantity'],$quantity);
                    $lines[count($lines)-1]['discount_components']=$parts+['grant_id'=>(int)$item['discount_provenance_grant_id']];
                }
            }
            $subtotal+=$gross;$discount+=$lineDiscount;$taxable+=$lineTaxable;$tax+=$lineTax;$total+=$final;
        }
        if($subtotal<1)throw new SettlementStateConflict('invalid_payment','مبلغ انتخاب‌شده معتبر نیست.',409);
        $allRemaining=true;
        foreach($items as $id=>$item){
            $remaining=(int)$item['remaining_quantity'];if($remaining<=0)continue;
            if(($selection[$id]??0)!==$remaining){$allRemaining=false;break;}
        }
        return [
            'selection'=>$selection,'lines'=>$lines,'subtotal'=>$subtotal,'discount'=>$discount,'net'=>$subtotal-$discount,
            'taxable'=>$taxable,'tax'=>$tax,'total'=>$total,'closes_session'=>$allRemaining,
            'remaining_subtotal'=>max(0,(int)$account['remaining_subtotal']-$subtotal),
            'remaining_discount'=>max(0,(int)$account['remaining_discount']-$discount),
            'remaining_taxable'=>max(0,(int)$account['remaining_taxable']-$taxable),
            'remaining_tax'=>max(0,(int)$account['remaining_tax']-$tax),
            'remaining_total'=>max(0,(int)$account['remaining_total']-$total),
        ];
    }

    private function paymentSnapshot(array $account,array $review,string $number,string $issuedAt): array
    {
        $taxAware=(int)$account['allocation_version']===2;$items=[];
        foreach($review['lines'] as $line){
            $item=[
                'order_item_id'=>(int)$line['order_item_id'],'name'=>(string)$line['item_name_snapshot'],
                'quantity'=>(int)$line['quantity'],'unit_price'=>(int)$line['unit_price_snapshot'],
                'line_total'=>(int)$line['gross_amount'],'line_discount'=>(int)$line['discount_amount'],
                'line_net'=>(int)$line['net_amount'],'note'=>$line['note']??null
            ];
            if(isset($line['discount_components']))$item['discount_components']=$line['discount_components'];
            if($taxAware)$item += [
                'taxable_amount'=>(int)$line['taxable_amount'],'tax_rate_bps'=>(int)$line['tax_rate_bps'],
                'tax_amount'=>(int)$line['tax_amount'],'line_final'=>(int)$line['final_amount']
            ];
            $bundle=$this->pdo->prepare('SELECT c.item_name_snapshot name,c.quantity,c.component_mode,c.choice_label_snapshot,CASE WHEN i.bundle_distribution_origin_id IS NOT NULL THEN 1 ELSE i.ordered_quantity END ordered_quantity FROM order_item_bundle_components c JOIN order_items i ON i.id=c.order_item_id WHERE c.order_item_id=? ORDER BY c.id');$bundle->execute([(int)$line['order_item_id']]);$components=$bundle->fetchAll(PDO::FETCH_ASSOC)?:[];if($components!==[])$item['bundle_components']=array_map(static fn(array $c):array=>['name'=>(string)$c['name'],'quantity'=>\Sokna\Local\Domain\Orders\OrderCatalogService::bundleComponentQuantity((int)$c['quantity'],(int)$c['ordered_quantity'],(int)$line['quantity']),'mode'=>(string)$c['component_mode'],'choice_label'=>$c['choice_label_snapshot']],$components);
            $items[]=$item;
        }
        $snapshot=[
            'version'=>$taxAware?3:2,'number'=>$number,'issued_at'=>date(DATE_ATOM,strtotime($issuedAt)),
            'table_name'=>(string)$account['session']['table_name'],'account_subtotal'=>(int)$account['subtotal'],
            'account_discount'=>(int)$account['discount'],'account_total'=>(int)$account['total'],
            'paid_before'=>(int)$account['paid_total'],'subtotal'=>(int)$review['subtotal'],
            'discount'=>(int)$review['discount'],'total'=>(int)$review['total'],
            'complimentary'=>(bool)($account['is_complimentary']??false),
            'remaining_after'=>(int)$review['remaining_total'],'items'=>$items
        ];
        if($taxAware)$snapshot += [
            'account_net'=>(int)$account['net'],'account_taxable'=>(int)$account['taxable'],'account_tax'=>(int)$account['tax'],
            'paid_tax_before'=>(int)$account['paid_tax'],'net'=>(int)$review['net'],'taxable'=>(int)$review['taxable'],
            'tax'=>(int)$review['tax'],'remaining_tax_after'=>(int)$review['remaining_tax']
        ];
        return $snapshot;
    }

    private function latestRecoveryStateTx(int $sessionId): array
    {
        $q=$this->pdo->prepare("SELECT action,details_json FROM audit_log WHERE entity_type='table_session' AND entity_id=? AND action IN('settlement.recovery_required','settlement.recovery_cleared','settlement.followup_detached') ORDER BY id DESC LIMIT 1");
        $q->execute([(string)$sessionId]);$row=$q->fetch(PDO::FETCH_ASSOC);
        if(!is_array($row))return ['state'=>'none'];
        $details=json_decode((string)($row['details_json']??''),true);if(!is_array($details))$details=[];
        $action=(string)$row['action'];
        return ['state'=>$action==='settlement.recovery_required'?'required':($action==='settlement.followup_detached'?'detached':'cleared'),'destination'=>(string)($details['destination']??''),'code'=>(string)($details['code']??''),'message'=>(string)($details['message']??'')];
    }

    private function isRecoveryWorthySignal(string $destination,string $code,string $message,int $status): bool
    {
        $text=strtolower(trim($code.' '.$message));
        if($status>=500)return true;
        if(in_array($code,['network_failed','request_pending','accommodation_result_uncertain','accommodation_remote_failed','local_finalize_pending','local_reversal_pending'],true))return true;
        if($destination==='accommodation'&&preg_match('/accommodation|transfer|finalize|reversal|upstream|connection|timeout|relay/',$text)===1)return true;
        return preg_match('/failed to fetch|networkerror|network request failed|load failed|fetch failed|offline|timeout|timed out/',$text)===1;
    }

    private function insertFollowupEventTx(int $sessionId,string $type,?string $from,?string $to,?string $note,int $actorId): void
    {
        $q=$this->pdo->prepare('INSERT INTO settlement_followup_events(session_id,event_type,from_destination,to_destination,note,actor_user_id) VALUES(?,?,?,?,?,?)');$q->execute([$sessionId,$type,$from,$to,$note,$actorId]);
    }

    private function followupEventsTx(int $sessionId): array
    {
        $q=$this->pdo->prepare('SELECT e.id,e.event_type,e.from_destination,e.to_destination,e.note,e.created_at,u.display_name actor_name FROM settlement_followup_events e LEFT JOIN users u ON u.id=e.actor_user_id WHERE e.session_id=? ORDER BY e.id DESC LIMIT 50');$q->execute([$sessionId]);return $q->fetchAll(PDO::FETCH_ASSOC)?:[];
    }

    private function findRequestTx(string $requestId): ?array
    {
        $stmt=$this->pdo->prepare('SELECT * FROM settlement_records WHERE request_id=? LIMIT 1 FOR UPDATE');
        $stmt->execute([$requestId]);$row=$stmt->fetch(PDO::FETCH_ASSOC);
        return is_array($row)?$row:null;
    }

    private function assertRequestMatch(array $record,int $sessionId,string $destination,string $fingerprint): void
    {
        if((int)$record['session_id']!==$sessionId||(string)$record['destination']!==$destination
            ||!hash_equals((string)($record['request_fingerprint']??''),$fingerprint)){
            throw new SettlementStateConflict('request_id_conflict','این شناسه تسویه قبلاً برای درخواست دیگری استفاده شده است.',409);
        }
    }

    private function recordResult(array $record,bool $idempotent): array
    {
        $settlementId=(int)($record['id']??0);
        return [
            'settlement_id'=>$settlementId,'invoice_number'=>(string)($record['invoice_number']??''),
            'financial_period_id'=>(int)($record['financial_period_id']??0),'session_id'=>(int)($record['session_id']??0),
            'destination'=>(string)($record['destination']??''),'settlement_kind'=>(string)($record['settlement_kind']??''),
            'tender_capture_status'=>(string)($record['tender_capture_status']??((string)($record['destination']??'')==='direct'?'legacy_missing':'not_applicable')),
            'tenders'=>$settlementId>0?$this->tenderAllocationsTx($settlementId):[],
            'closes_session'=>(int)($record['closes_session']??0)===1,'subtotal_amount'=>(int)($record['subtotal']??0),
            'discount_amount'=>(int)($record['discount']??0),'taxable_amount'=>(int)($record['taxable_amount']??0),
            'tax_amount'=>(int)($record['tax_amount']??0),'total_amount'=>(int)($record['total']??0),
            'remaining_total'=>(int)($record['remaining_total']??0),'idempotent'=>$idempotent
        ];
    }

    private function insertTenderAllocationsTx(int $settlementId,array $tenders): void
    {
        $stmt=$this->pdo->prepare('INSERT INTO settlement_tender_allocations(settlement_id,tender_type,amount) VALUES(?,?,?)');
        foreach($tenders as $tender)$stmt->execute([$settlementId,(string)$tender['type'],(int)$tender['amount']]);
    }

    private function tenderAllocationsTx(int $settlementId): array
    {
        $stmt=$this->pdo->prepare("SELECT tender_type type,amount FROM settlement_tender_allocations WHERE settlement_id=? ORDER BY FIELD(tender_type,'cash','pos','bank_transfer'),id".($this->pdo->inTransaction()?' FOR UPDATE':''));
        $stmt->execute([$settlementId]);
        return array_map(static fn(array $row):array=>['type'=>(string)$row['type'],'amount'=>(int)$row['amount']],$stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    private function sessionTx(int $sessionId,bool $lock=true): array
    {
        $stmt=$this->pdo->prepare(
            'SELECT s.*,t.name table_name FROM table_sessions s JOIN cafe_tables t ON t.id=s.table_id WHERE s.id=?'.($lock?' FOR UPDATE':'')
        );
        $stmt->execute([$sessionId]);$row=$stmt->fetch(PDO::FETCH_ASSOC);
        if(!is_array($row))throw new SettlementException('session_not_found','حساب میز پیدا نشد.',404);
        return $row;
    }

    private function confirmedSubtotalTx(int $sessionId): int
    {
        $stmt=$this->pdo->prepare("SELECT COALESCE(SUM(total_amount),0) FROM orders WHERE session_id=? AND status='accounted' FOR UPDATE");
        $stmt->execute([$sessionId]);return (int)$stmt->fetchColumn();
    }

    private function hasActiveItemizedTx(int $sessionId): bool
    {
        $stmt=$this->pdo->prepare(
            "SELECT 1 FROM settlement_records sr WHERE sr.session_id=? AND sr.status='completed' AND sr.settlement_kind='itemized'
             AND NOT EXISTS(SELECT 1 FROM settlement_records rv WHERE rv.reverses_settlement_id=sr.id AND rv.status='reversal') LIMIT 1"
        );
        $stmt->execute([$sessionId]);return $stmt->fetchColumn()!==false;
    }

    private function assertExpected(array $account,int $sessionId,int $remainingTotal,string $signature): void
    {
        $signature=strtolower(trim($signature));
        if($sessionId<1||$remainingTotal<0||!preg_match('/^[a-f0-9]{64}$/',$signature))
            throw new SettlementStateConflict('expected_state_required','اطلاعات تأیید تسویه کامل نیست؛ حساب را دوباره باز کن.',409);
        if((int)$account['session']['id']!==$sessionId||(int)$account['remaining_total']!==$remainingTotal
            ||!hash_equals((string)$account['signature'],$signature)){
            throw new SettlementStateConflict('account_changed','حساب در این فاصله تغییر کرده است؛ مانده جدید را دوباره بررسی کن.',409);
        }
    }

    private function assertCashier(array $user): array
    {
        $id=(int)($user['id']??0);
        if($id<1)throw new SettlementException('forbidden','حساب کاربری معتبر نیست.',403);
        $fresh=$this->identity->findActiveById($id);
        if($fresh===null)throw new SettlementException('forbidden','حساب کاربری فعال نیست.',403);
        if((string)($fresh['role']??'')!=='admin'&&!$this->capabilities->has('cashier_accounts',$fresh))
            throw new SettlementException('forbidden','دسترسی تسویه حساب برای این حساب فعال نیست.',403);
        return $fresh;
    }

    /** Publish the changed account atomically with its grant/revision; audit alone only invalidates reports. */
    private function invalidateRemainingDiscountProjectionTx(int $sessionId): void
    {
        if(!$this->pdo->inTransaction())throw new \LogicException('Discount invalidation requires an open transaction.');
        $this->pdo->prepare('INSERT INTO public_projection_outbox(event_type,aggregate_type,aggregate_id,model_keys) VALUES(?,?,?,?)')
            ->execute(['settlement.remaining_discount_changed','session',(string)$sessionId,'operations,reports']);
    }

    private function audit(string $action,string $entityType,int|string $entityId,int $actorId,array $details): void
    {
        $display=$this->pdo->prepare('SELECT display_name FROM users WHERE id=? LIMIT 1');
        $display->execute([$actorId]);$name=$display->fetchColumn();
        $json=json_encode($details,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
        $this->pdo->prepare(
            'INSERT INTO audit_log(actor_user_id,actor_display_name_snapshot,action,entity_type,entity_id,details_json) VALUES(?,?,?,?,?,?)'
        )->execute([$actorId,$name!==false?$name:null,$action,$entityType,(string)$entityId,$json?:'{}']);
    }

    private static function accountSignature(array $session,array $orders,array $paid): string
    {
        $normOrders=[];
        foreach($orders as $order){
            $items=[];
            foreach((array)($order['items']??[]) as $line)$items[]=[
                'id'=>(int)$line['id'],'item_name'=>(string)$line['item_name'],'quantity'=>(int)$line['quantity'],
                'unit_price'=>(int)$line['unit_price'],'line_total'=>(int)$line['line_total'],
                'tax_policy_snapshot'=>(string)($line['tax_policy_snapshot']??'disabled'),
                'tax_rate_bps_snapshot'=>(int)($line['tax_rate_bps_snapshot']??0),
                'tax_rate_version_id'=>(int)($line['tax_rate_version_id']??0),
                'tax_item_policy_version_id'=>(int)($line['tax_item_policy_version_id']??0)
            ];
            usort($items,static fn(array $a,array $b):int=>$a['id']<=>$b['id']);
            $normOrders[]=['id'=>(int)$order['id'],'total_amount'=>(int)$order['total_amount'],'items'=>$items];
        }
        usort($normOrders,static fn(array $a,array $b):int=>$a['id']<=>$b['id']);
        $pq=[];foreach((array)($paid['paid_quantities']??[]) as $id=>$q)if((int)$q>0)$pq[(int)$id]=(int)$q;ksort($pq,SORT_NUMERIC);
        $payload=[
            'session_id'=>(int)$session['id'],'discount_type'=>(string)($session['discount_type']??''),
            'discount_value'=>(int)($session['discount_value']??0),
            'remaining_discount_grant'=>$session['remaining_discount_grant']??null,'orders'=>$normOrders,
            'paid_state'=>[
                'paid_quantities'=>$pq,'paid_subtotal'=>(int)($paid['paid_subtotal']??0),
                'paid_discount'=>(int)($paid['paid_discount']??0),'paid_taxable'=>(int)($paid['paid_taxable']??0),
                'paid_tax'=>(int)($paid['paid_tax']??0),'paid_total'=>(int)($paid['paid_total']??0)
            ]
        ];
        return hash('sha256',json_encode($payload,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR));
    }

    private static function requestId(string $value): string
    {
        $value=substr(preg_replace('/[^A-Za-z0-9._:-]/','',trim($value))??'',0,96);
        if(!preg_match('/^[A-Za-z0-9._:-]{8,96}$/',$value))
            throw new SettlementException('invalid_request_id','شناسه یکتای تسویه معتبر نیست.',422);
        return $value;
    }

    private static function requestFingerprint(int $sessionId,string $destination,string $mode,array $selection,string $adapterKey='',array $tenders=[]): string
    {
        ksort($selection,SORT_NUMERIC);
        $payload=['session_id'=>$sessionId,'destination'=>$destination,'mode'=>$mode,'selection'=>$selection,'adapter_key'=>$adapterKey];
        if($tenders)$payload['tenders']=$tenders;
        return hash('sha256',json_encode($payload,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR));
    }

    private static function normalizeTenders(array $raw): array
    {
        $allowed=['cash'=>true,'pos'=>true,'bank_transfer'=>true];$map=[];
        if(array_is_list($raw)){
            foreach($raw as $row){
                if(!is_array($row))throw new SettlementException('invalid_tender','روش پرداخت معتبر نیست.',422);
                $type=trim((string)($row['type']??''));$amount=(int)($row['amount']??0);
                if(!isset($allowed[$type]))throw new SettlementException('invalid_tender','روش پرداخت معتبر نیست.',422,['tender_type'=>$type]);
                if(isset($map[$type]))throw new SettlementException('duplicate_tender','هر روش پرداخت فقط یک‌بار قابل ثبت است.',422,['tender_type'=>$type]);
                if($amount<1)throw new SettlementException('invalid_tender_amount','مبلغ هر روش پرداخت باید بیشتر از صفر باشد.',422,['tender_type'=>$type]);
                $map[$type]=$amount;
            }
        }else{
            foreach($raw as $type=>$amount){
                $type=trim((string)$type);$amount=(int)$amount;
                if(!isset($allowed[$type]))throw new SettlementException('invalid_tender','روش پرداخت معتبر نیست.',422,['tender_type'=>$type]);
                if($amount<1)throw new SettlementException('invalid_tender_amount','مبلغ هر روش پرداخت باید بیشتر از صفر باشد.',422,['tender_type'=>$type]);
                $map[$type]=$amount;
            }
        }
        if(!$map)throw new SettlementException('tender_required','روش پرداخت را مشخص کن.',422);
        $order=['cash'=>0,'pos'=>1,'bank_transfer'=>2];
        uksort($map,static fn(string $a,string $b):int=>$order[$a]<=>$order[$b]);
        $out=[];foreach($map as $type=>$amount)$out[]=['type'=>$type,'amount'=>$amount];return $out;
    }

    private static function assertTenderTotal(array $tenders,int $total): void
    {
        $sum=array_sum(array_map(static fn(array $row):int=>(int)$row['amount'],$tenders));
        if($total<1||$sum!==$total)throw new SettlementException('tender_total_mismatch','جمع روش‌های پرداخت باید دقیقاً برابر مبلغ این تسویه باشد.',422,['expected_total'=>$total,'tender_total'=>$sum,'remaining'=>$total-$sum]);
    }

    private static function normalizeSelection(array $selection): array
    {
        $out=[];
        if(array_is_list($selection)){
            foreach($selection as $line){
                if(!is_array($line))continue;
                $id=(int)($line['order_item_id']??0);$qty=(int)($line['quantity']??0);
                if($id>0&&$qty>0)$out[$id]=($out[$id]??0)+$qty;
            }
        }else{
            foreach($selection as $id=>$qty)if((int)$id>0&&(int)$qty>0)$out[(int)$id]=(int)$qty;
        }
        ksort($out,SORT_NUMERIC);
        if(!$out)throw new SettlementException('selection_required','حداقل یک قلم برای پرداخت جداگانه انتخاب کن.',422);
        return $out;
    }

    private static function discountAmount(int $subtotal,?string $type,int $value): int
    {
        $subtotal=max(0,$subtotal);$value=max(0,$value);
        return match($type){
            'percent'=>min($subtotal,(int)round($subtotal*min(100,$value)/100,0,PHP_ROUND_HALF_UP)),
            'fixed'=>min($subtotal,$value),
            default=>0
        };
    }

    private static function truncate(string $value,int $length): string
    {
        return function_exists('mb_substr')?mb_substr($value,0,$length,'UTF-8'):substr($value,0,$length);
    }
}
