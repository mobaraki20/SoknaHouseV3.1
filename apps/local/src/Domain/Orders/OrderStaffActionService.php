<?php
declare(strict_types=1);

namespace Sokna\Local\Domain\Orders;

use PDO;
use Sokna\Local\Core\Capabilities;
use Sokna\Local\Core\IdentityRepository;
use Sokna\Local\Domain\Inventory\InventoryOrderService;
use Sokna\Local\Domain\Finance\SettlementService;
use Sokna\Local\Domain\Finance\SettlementException;
use Sokna\Local\Domain\Printing\PrintService;
use Sokna\Local\Domain\Preparation\PreparationService;
use Throwable;

final class OrderStaffActionService
{
    public function __construct(
        private readonly PDO $pdo,
        private readonly IdentityRepository $identity,
        private readonly Capabilities $capabilities,
        private readonly InventoryOrderService $inventoryOrders,
        private readonly PrintService $printing,
        private readonly PreparationService $preparation,
        private readonly ?SettlementService $settlement=null,
        private readonly ?GuestOrderService $guestOrders=null,
    ){}


    /** @return array{preparation:bool,direct:bool,itemized:bool,subscriber:bool,accommodation:bool} */
    public function printQuickPreferences(array $user): array
    {
        $this->actorAny($user,['orders_floor','cashier_accounts','shift_supervision']);
        return $this->printQuickPreferencesSnapshot();
    }

    /** Internal read-only settings projection; authenticated actions retain their role checks. */
    public function printQuickPreferencesSnapshot(): array
    {
        $keys=[
            'preparation'=>'printing.quick.auto_preparation',
            'direct'=>'printing.quick.receipt_direct',
            'itemized'=>'printing.quick.receipt_itemized',
            'subscriber'=>'printing.quick.receipt_subscriber',
            'accommodation'=>'printing.quick.receipt_accommodation',
        ];
        $stmt=$this->pdo->prepare('SELECT setting_key,setting_value FROM settings WHERE setting_key IN (?,?,?,?,?)');$stmt->execute(array_values($keys));$values=$stmt->fetchAll(PDO::FETCH_KEY_PAIR);$out=[];
        foreach($keys as $name=>$key){$raw=$values[$key]??null;$out[$name]=!array_key_exists($key,$values)?true:in_array(strtolower(trim((string)$raw)),['1','true','yes','on'],true);}
        return $out;
    }

    public function updatePrintQuickPreferences(array $data,array $user): array
    {
        $actor=$this->actorAny($user,['shift_supervision']);$changes=[];foreach(array_keys($this->printQuickPreferences($actor)) as $name)if(array_key_exists($name,$data)){$v=filter_var($data[$name],FILTER_VALIDATE_BOOLEAN,FILTER_NULL_ON_FAILURE);if($v===null)throw new OrderStaffActionException('invalid_preference','مقدار تنظیم چاپ معتبر نیست.',422);$changes[$name]=$v;}
        $keys=['preparation'=>'printing.quick.auto_preparation','direct'=>'printing.quick.receipt_direct','itemized'=>'printing.quick.receipt_itemized','subscriber'=>'printing.quick.receipt_subscriber','accommodation'=>'printing.quick.receipt_accommodation'];
        $this->pdo->beginTransaction();try{$up=$this->pdo->prepare('INSERT INTO settings(setting_key,setting_value) VALUES(?,?) ON DUPLICATE KEY UPDATE setting_value=VALUES(setting_value)');foreach($keys as $name=>$key)if(array_key_exists($name,$changes))$up->execute([$key,$changes[$name]?'1':'0']);$this->audit('printing.quick_preferences_updated',0,$actor,['changes'=>$changes]);$this->pdo->commit();return ['success'=>true,'preferences'=>$this->printQuickPreferencesSnapshot()];}catch(Throwable $e){if($this->pdo->inTransaction())$this->pdo->rollBack();throw $e;}
    }

    private function preparationAutoPrintEnabled(): bool
    {
        $stmt=$this->pdo->prepare("SELECT setting_value FROM settings WHERE setting_key='printing.quick.auto_preparation' LIMIT 1");$stmt->execute();$raw=$stmt->fetchColumn();return $raw===false||in_array(strtolower(trim((string)$raw)),['1','true','yes','on'],true);
    }

    /** Edit a guest order while it is still pending approval.
     * The GuestOrderService owns snapshot, price and concurrency validation;
     * this boundary adds the Local orders_floor authorization and audit trail.
     */
    public function editPendingGuestOrder(array $data,array $user): array
    {
        $ownsTransaction=!$this->pdo->inTransaction();if($ownsTransaction)$this->pdo->beginTransaction();
        try{
            $actor=$this->actor($user);
            $orderId=filter_var($data['order_id']??null,FILTER_VALIDATE_INT);
            $signature=trim((string)($data['expected_signature']??''));$items=$data['items']??null;
            if($orderId===false||$orderId<1||preg_match('/^[a-f0-9]{32}$/D',$signature)!==1||!is_array($items)||$items===[])
                throw new OrderStaffActionException('invalid_pending_edit','اطلاعات ویرایش سفارش معتبر نیست.',422);
            if($this->guestOrders===null)throw new OrderStaffActionException('pending_edit_unavailable','ویرایش سفارش مهمان در دسترس نیست.',503);
            $result=$this->guestOrders->staffUpdatePendingTx(['order_id'=>(int)$orderId,'expected_signature'=>$signature,'items'=>$items]);
            if(!empty($result['updated'])&&empty($result['idempotent'])){
                $reason=self::cutText(trim((string)($data['reason']??'')),250);
                $this->audit('guest_order.adjusted_before_approval',(int)$orderId,$actor,[
                    'table_id'=>(int)$result['table_id'],'session_id'=>(int)$result['session_id'],
                    'order_number'=>(int)$result['order_number'],'from_total_amount'=>(int)$result['old_total_amount'],
                    'to_total_amount'=>(int)$result['total_amount'],'reason'=>$reason!==''?$reason:'اصلاح پیش از تأیید',
                ]);
            }
            if($ownsTransaction)$this->pdo->commit();
            unset($result['old_total_amount'],$result['client_token'],$result['order_code']);
            return $result;
        }catch(Throwable $e){if($ownsTransaction&&$this->pdo->inTransaction())$this->pdo->rollBack();throw $e;}
    }

    public function changeStatus(array $data,array $user): array
    {
        $ownsTransaction=!$this->pdo->inTransaction();if($ownsTransaction)$this->pdo->beginTransaction();
        try{$result=$this->changeStatusTx($data,$user);if($ownsTransaction)$this->pdo->commit();return $result;}
        catch(Throwable $e){if($ownsTransaction&&$this->pdo->inTransaction())$this->pdo->rollBack();throw $e;}
    }

    public function changeStatusTx(array $data,array $user): array
    {
        if(!$this->pdo->inTransaction())throw new \LogicException('Order staff action requires an open transaction.');
        $actor=$this->actor($user);$actorId=(int)$actor['id'];
        $orderId=(int)($data['order_id']??0);$target=trim((string)($data['status']??''));
        if($orderId<1||!in_array($target,['accounted','cancelled'],true))
            throw new OrderStaffActionException('invalid_action','این عملیات فقط برای تأیید یا رد سفارش منتظر است.',422);

        $probe=$this->pdo->prepare('SELECT table_id,session_id FROM orders WHERE id=? LIMIT 1');
        $probe->execute([$orderId]);$ids=$probe->fetch(PDO::FETCH_ASSOC);
        if(!is_array($ids))throw new OrderStaffActionException('not_found','سفارش پیدا نشد.',404);
        $tableId=(int)$ids['table_id'];$sessionId=(int)($ids['session_id']??0);

        $table=$this->pdo->prepare('SELECT id,name FROM cafe_tables WHERE id=? FOR UPDATE');
        $table->execute([$tableId]);$tableRow=$table->fetch(PDO::FETCH_ASSOC);
        if(!is_array($tableRow))throw new OrderStaffActionException('table_missing','میز سفارش پیدا نشد.',409);

        $session=null;
        if($sessionId>0){
            $stmt=$this->pdo->prepare('SELECT id,status,table_id FROM table_sessions WHERE id=? FOR UPDATE');
            $stmt->execute([$sessionId]);$session=$stmt->fetch(PDO::FETCH_ASSOC);
            if(!is_array($session)||(int)$session['table_id']!==$tableId)throw new OrderStaffActionException('session_changed','نشست این سفارش تغییر کرده است.',409);
        }

        $stmt=$this->pdo->prepare('SELECT id,status,accepted_by_user_id,session_id,table_id FROM orders WHERE id=? FOR UPDATE');
        $stmt->execute([$orderId]);$order=$stmt->fetch(PDO::FETCH_ASSOC);
        if(!is_array($order))throw new OrderStaffActionException('not_found','سفارش پیدا نشد.',404);
        $old=(string)$order['status'];
        if(!in_array($old,['pending_approval','new'],true)){
            if($old===$target)return ['success'=>true,'idempotent'=>true,'order_id'=>$orderId,'status'=>$old];
            throw new OrderStaffActionException('order_closed','این سفارش دیگر منتظر تأیید نیست.',409,['current_status'=>$old]);
        }

        if($target==='accounted'){
            if($sessionId>0&&is_array($session)&&(string)$session['status']==='pending'){
                $activate=$this->pdo->prepare("UPDATE table_sessions SET status='active',live_table_guard=table_id,opened_by_user_id=COALESCE(opened_by_user_id,?) WHERE id=? AND status='pending'");
                $activate->execute([$actorId,$sessionId]);
                if($activate->rowCount()!==1)throw new OrderStaffActionException('session_changed','نشست میز هم‌زمان تغییر کرده است.',409);
            }elseif($sessionId>0&&is_array($session)&&(string)$session['status']!=='active'){
                throw new OrderStaffActionException('session_closed','نشست این میز پایان یافته است.',409);
            }
            $update=$this->pdo->prepare("UPDATE orders SET status='accounted',accepted_at=COALESCE(accepted_at,NOW()),accepted_by_user_id=COALESCE(accepted_by_user_id,?) WHERE id=? AND status=?");
            $update->execute([$actorId,$orderId,$old]);
            if($update->rowCount()!==1)throw new OrderStaffActionException('order_changed','این سفارش هم‌زمان توسط همکار دیگری بررسی شد.',409);
            $this->pdo->prepare("INSERT INTO order_status_history(order_id,from_status,to_status,actor_user_id) VALUES(?,?,'accounted',?)")->execute([$orderId,$old,$actorId]);
            $this->inventoryOrders->enqueueAccountedTx($orderId,$actorId);
            if($this->preparationAutoPrintEnabled())$this->printing->enqueueOrderTx($orderId,$actorId);
        }else{
            $update=$this->pdo->prepare("UPDATE orders SET status='cancelled',updated_at=NOW() WHERE id=? AND status=?");
            $update->execute([$orderId,$old]);
            if($update->rowCount()!==1)throw new OrderStaffActionException('order_changed','این سفارش هم‌زمان توسط همکار دیگری بررسی شد.',409);
            $this->pdo->prepare("INSERT INTO order_status_history(order_id,from_status,to_status,actor_user_id) VALUES(?,?,'cancelled',?)")->execute([$orderId,$old,$actorId]);
            if($sessionId>0&&is_array($session)&&(string)$session['status']==='pending'){
                $remaining=$this->pdo->prepare("SELECT COUNT(*) FROM orders WHERE session_id=? AND status IN('pending_approval','new')");
                $remaining->execute([$sessionId]);
                if((int)$remaining->fetchColumn()===0){
                    $this->pdo->prepare("UPDATE waiter_calls SET status='cancelled',active_table_guard=NULL,cancelled_at=COALESCE(cancelled_at,NOW()),cancel_reason=COALESCE(cancel_reason,'pending_rejected'),cancelled_by_user_id=COALESCE(cancelled_by_user_id,?) WHERE session_id=? AND status IN('new','accepted')")->execute([$actorId,$sessionId]);
                    $this->pdo->prepare("UPDATE table_sessions SET status='closed',live_table_guard=NULL,ended_at=COALESCE(ended_at,NOW()) WHERE id=? AND status='pending'")->execute([$sessionId]);
                }
            }
        }

        $this->audit('order.status_changed',$orderId,$actor,['from_status'=>$old,'to_status'=>$target,'table_id'=>$tableId,'session_id'=>$sessionId]);
        return ['success'=>true,'idempotent'=>false,'order_id'=>$orderId,'status'=>$target,'table_id'=>$tableId,'table_name'=>(string)$tableRow['name']];
    }


    /**
     * Single-step whole-order cancellation of an UNPAID accounted order.
     * This is independent of whether preparation was claimed or the slip was printed.
     * Prior financial receipts are immutable: a paid order must use the refund/reversal workflow.
     * Request id + order are unique in the cancellation ledger for replay protection.
     */
    public function cancelWholeOrder(array $data,array $user,bool $financialRefundVerified=false,bool $grantRebaseScheduled=false): array
    {
        return $this->cancelWholeOrderInternal($data,$user,$financialRefundVerified,$grantRebaseScheduled,false);
    }

    /** Internal entry point of the staff-consumption transaction only. */
    public function cancelStaffConsumptionOrderTx(array $data,array $user): array
    {
        if(!$this->pdo->inTransaction())throw new \LogicException('Staff consumption cancellation requires an open transaction.');
        return $this->cancelWholeOrderInternal($data,$user,false,false,true);
    }

    private function cancelWholeOrderInternal(array $data,array $user,bool $financialRefundVerified,bool $grantRebaseScheduled,bool $staffConsumption): array
    {
        $ownsTransaction=!$this->pdo->inTransaction();if($ownsTransaction)$this->pdo->beginTransaction();
        try{
            $actor=$staffConsumption?$this->actorAny($user,['staff_consumption_proxy']):$this->actor($user);$actorId=(int)$actor['id'];
            if($staffConsumption&&(!$this->capabilities->has('staff_account_manage',$actor)||!$this->capabilities->has('staff_consumption_reports',$actor)))throw new OrderStaffActionException('forbidden','دسترسی ابطال مصرف پرسنل فعال نیست.',403);
            $orderId=(int)($data['order_id']??0);
            $requestId=$this->requestId((string)($data['request_id']??''));
            $reason=self::cutText(trim((string)($data['reason']??'')),250);
            if($orderId<1)throw new OrderStaffActionException('invalid_order','سفارش معتبر نیست.',422);
            if($reason==='')$reason='لغو به درخواست اپراتور';

            // Resolve the canonical row before locking; lock table -> session -> order,
            // matching the existing order acceptance lock order.
            $probe=$this->pdo->prepare('SELECT table_id,session_id FROM orders WHERE id=?');
            $probe->execute([$orderId]);$ids=$probe->fetch(PDO::FETCH_ASSOC);
            if(!is_array($ids))throw new OrderStaffActionException('not_found','سفارش پیدا نشد.',404);
            $tableId=(int)$ids['table_id'];$sessionId=(int)($ids['session_id']??0);
            if($staffConsumption){
                // The caller already holds the personnel and consumption document locks.
                // Never admit a normal table order through the staff entry point.
                $doc=$this->pdo->prepare("SELECT id,status FROM staff_consumptions WHERE id=? AND order_id=? AND consumer_personnel_id=? FOR UPDATE");
                $doc->execute([(int)($data['consumption_id']??0),$orderId,(int)($data['personnel_id']??0)]);$consumption=$doc->fetch(PDO::FETCH_ASSOC);
                if(!is_array($consumption)||$tableId!==0||$sessionId!==0||!in_array($consumption['status'],['posted','reversed'],true))throw new OrderStaffActionException('staff_consumption_identity_invalid','هویت سند مصرف معتبر نیست.',409);
            }else{
            $table=$this->pdo->prepare('SELECT id FROM cafe_tables WHERE id=? FOR UPDATE');
            $table->execute([$tableId]);if($table->fetchColumn()===false)throw new OrderStaffActionException('table_missing','میز سفارش پیدا نشد.',409);
            $session=$this->pdo->prepare('SELECT id,table_id,status,live_table_guard FROM table_sessions WHERE id=? FOR UPDATE');
            $session->execute([$sessionId]);$sessionRow=$session->fetch(PDO::FETCH_ASSOC);
            if(!is_array($sessionRow)||(int)$sessionRow['table_id']!==$tableId)
                throw new OrderStaffActionException('session_changed','حساب میز تغییر کرده یا بسته شده است.',409);
            }
            $stmt=$this->pdo->prepare('SELECT id,status,order_context,accounting_origin,total_amount,session_id,table_id FROM orders WHERE id=? FOR UPDATE');
            $stmt->execute([$orderId]);$order=$stmt->fetch(PDO::FETCH_ASSOC);
            if(!is_array($order)||(int)$order['session_id']!==$sessionId||(int)$order['table_id']!==$tableId)
                throw new OrderStaffActionException('order_changed','سفارش به این حساب تعلق ندارد.',409);
            $previous=$this->pdo->prepare('SELECT * FROM whole_order_cancellations WHERE order_id=? OR request_id=? FOR UPDATE');
            $previous->execute([$orderId,$requestId]);$prior=$previous->fetchAll(PDO::FETCH_ASSOC)?:[];
            if($prior!==[]){
                $old=$prior[0];
                if((int)$old['order_id']!==$orderId||!hash_equals((string)$old['request_id'],$requestId))
                    throw new OrderStaffActionException('request_id_conflict','این سفارش با درخواست دیگری لغو شده یا شناسه تکراری است؛ وضعیت را تازه کنید.',409);
                if(!hash_equals((string)$old['reason'],$reason))throw new OrderStaffActionException('request_id_conflict','این شناسه با دلیل متفاوت قبلاً ثبت شده است.',409);
                if($staffConsumption&&($consumption['status']!=='reversed'||$order['status']!=='cancelled'||$order['order_context']!=='staff_consumption'))throw new OrderStaffActionException('staff_consumption_void_inconsistent','سابقه ابطال قابل تطبیق نیست.',409);
                if($ownsTransaction)$this->pdo->commit();
                return ['success'=>true,'status'=>'cancelled','order_id'=>$orderId,'idempotent'=>true,'preparation_notice_status'=>(string)($old['preparation_notice_status']??'not_required')];
            }
            if(!$staffConsumption&&((string)$sessionRow['status']!=='active'||empty($sessionRow['live_table_guard'])))
                throw new OrderStaffActionException('session_changed','حساب میز تغییر کرده یا بسته شده است.',409);
            if((string)$order['status']!=='accounted'||(string)($order['order_context']??'table_service')!==($staffConsumption?'staff_consumption':'table_service')||(string)($order['accounting_origin']??'regular')==='late_served')
                throw new OrderStaffActionException('order_not_cancellable','فقط سفارش ثبت‌شده در حساب باز از این مسیر قابل لغو است.',409);

            // Only this order's paid lines matter. Other rounds in the same bill may be paid.
            // For legacy receipts without allocation rows, fail closed (unknown allocation).
            if($staffConsumption){
                if($consumption['status']!=='posted')throw new OrderStaffActionException('staff_consumption_already_reversed','سند مصرف قبلاً ابطال شده است.',409);
                $paid=$this->pdo->prepare('SELECT l.id FROM settlement_record_lines l LEFT JOIN order_items oi ON oi.id=l.order_item_id WHERE l.order_id=? OR oi.order_id=? LIMIT 1 FOR UPDATE');
                $paid->execute([$orderId,$orderId]);if($paid->fetchColumn()!==false)throw new OrderStaffActionException('staff_consumption_external_settlement','این سند دارای تسویه مستقل است؛ ابطال عادی مجاز نیست.',409);
            }else{
            $paid=$this->pdo->prepare("SELECT sr.id FROM settlement_records sr WHERE sr.session_id=? AND sr.status='completed'
                AND NOT EXISTS(SELECT 1 FROM settlement_records rv WHERE rv.reverses_settlement_id=sr.id AND rv.status='reversal' FOR UPDATE)
                AND (NOT EXISTS(SELECT 1 FROM settlement_record_lines srl WHERE srl.settlement_id=sr.id FOR UPDATE)
                     OR EXISTS(SELECT 1 FROM settlement_record_lines srl LEFT JOIN order_items oi ON oi.id=srl.order_item_id
                               WHERE srl.settlement_id=sr.id AND srl.quantity>0 AND (srl.order_id=? OR oi.order_id=? OR (srl.order_id IS NULL AND srl.order_item_id IS NULL)) FOR UPDATE)) LIMIT 1 FOR UPDATE");
            $paid->execute([$sessionId,$orderId,$orderId]);
            if($paid->fetchColumn()!==false&&!$financialRefundVerified)throw new OrderStaffActionException('order_has_payment','برای اقلام این سفارش وجه دریافت شده است؛ لغو باید همراه سند برگشت مالی انجام شود.',409);
            // Existing grant allocation belongs to the unpaid cohort. Avoid silently
            // invalidating it before the accounting correction is applied.
            $grant=$this->pdo->prepare('SELECT id FROM remaining_account_discount_grants WHERE session_id=? LIMIT 1 FOR UPDATE');
            $grant->execute([$sessionId]);if($grant->fetchColumn()!==false&&(!$grantRebaseScheduled||!$financialRefundVerified||$ownsTransaction))
                throw new OrderStaffActionException('discount_grant_present','این حساب تخفیف مانده ثبت‌شده دارد؛ لغو باید با اصلاح سند مالی آن انجام شود.',409);

            }
            $claims=$this->pdo->prepare('SELECT area_key FROM order_preparation_claims WHERE order_id=? FOR UPDATE');
            $claims->execute([$orderId]);$claimed=$claims->fetchAll(PDO::FETCH_COLUMN)?:[];
            $print=$this->pdo->prepare("SELECT id,status FROM print_jobs WHERE entity_id=? AND entity_type IN ('order','order_reprint') AND job_type IN ('preparation','preparation_reprint') FOR UPDATE");
            $print->execute([(string)$orderId]);$jobs=$print->fetchAll(PDO::FETCH_ASSOC)?:[];
            $possiblyDispatched=$claimed!==[];
            foreach($jobs as $job)if(!in_array((string)$job['status'],['pending','blocked','failed','cancelled'],true))$possiblyDispatched=true;
            if($staffConsumption){
                // An acknowledged but failed spool is not proof of no preparation.
                // This narrow void path is only for confirmed non-consumption.
                if($possiblyDispatched||array_filter($jobs,static fn($j)=>$j['status']==='failed'))throw new OrderStaffActionException('staff_consumption_preparation_uncertain','وضعیت آماده‌سازی یا چاپ قطعی نیست؛ بازگرداندن خودکار مواد مجاز نیست.',409);
                if(($data['confirm_not_consumed']??false)!==true)throw new OrderStaffActionException('staff_consumption_stock_confirmation_required','تأیید عدم مصرف و قابلیت بازگشت مواد لازم است.',422);
            }
            // Stop unclaimed print jobs. Any already-submitted or uncertain job
            // instead gets a separate cancellation slip, not a silently destroyed record.
            $this->pdo->prepare("UPDATE print_jobs SET status='cancelled',next_attempt_at=NULL,completed_at=NOW(),resolution_state='manual_cancelled',resolved_at=NOW(),resolved_by_user_id=?,resolution_note=?
                WHERE entity_id=? AND entity_type IN ('order','order_reprint') AND job_type IN ('preparation','preparation_reprint') AND recovery_archived_at IS NULL AND status IN ('pending','blocked','failed')")
                ->execute([$actorId,'لغو کل سفارش: '.$reason,(string)$orderId]);
            // Stock may still have unposted accounted/adjustment events. Process and
            // verify those FIRST, before a cancellation can enqueue a credit or commit.
            // Do not reverse a quantity whose original consumption is still pending.
            $inventoryBefore=$this->inventoryOrders->reconcileForWholeOrderCancellationTx($orderId);
            if(($inventoryBefore['ready']??false)!==true)
                throw new OrderStaffActionException('inventory_reconciliation_pending',
                    'ثبت مصرف موجودی این سفارش هنوز تکمیل نشده است؛ لغو بدون تطبیق موجودی ایمن نیست.',409);
            // An order's current sold quantity is NOT necessarily its inventory
            // consumption quantity. A claimed/prepared reduction deliberately keeps
            // consumed ingredients booked (inventory_quantity_delta=0), and even a
            // zero-quantity line can have a nonzero inventory balance to undo.
            // Item correction and fulfillment reallocation operate on a *group*
            // of rows. A single row may go to zero while its companion row gains
            // the same count; reconstructing a per-row quantity chain would
            // falsely refuse cancellation and leave stock reserved.
            $items=$this->pdo->prepare('SELECT id,quantity,ordered_quantity,item_id,item_name,unit_price,preparation_station,item_note,bundle_distribution_origin_id,EXISTS(SELECT 1 FROM order_item_bundle_components c WHERE c.order_item_id=order_items.id) has_bundle_snapshot FROM order_items WHERE order_id=? ORDER BY id FOR UPDATE');
            $items->execute([$orderId]);$lines=$items->fetchAll(PDO::FETCH_ASSOC)?:[];
            $adjustments=$this->pdo->prepare('SELECT id,order_item_id,from_quantity,to_quantity,inventory_quantity_delta,request_id FROM order_item_adjustments WHERE order_id=? AND parent_adjustment_id IS NULL ORDER BY id FOR UPDATE');
            $adjustments->execute([$orderId]);$adjustmentRows=$adjustments->fetchAll(PDO::FETCH_ASSOC)?:[];
            $groups=[];$itemToGroup=[];$keysByItem=[];$sharedCatalogKeys=[];
            foreach($lines as $line){
                $id=(int)$line['id'];$current=(int)$line['quantity'];$original=(int)$line['ordered_quantity'];
                if($id<1||$current<0||$original<0)
                    throw new OrderStaffActionException('inventory_quantity_history_invalid','تاریخچه تعداد کالای سفارش نامعتبر است؛ لغو متوقف شد.',409);
                // Avoid merging two separately configured bundle orders merely
                // because they have the same product/price: if neither was ever
                // adjusted, each retains its own frozen recipe snapshot.
                $keysByItem[$id]=(!empty($line['bundle_distribution_origin_id'])||!empty($line['has_bundle_snapshot']))?'bundle:'.((int)($line['bundle_distribution_origin_id']??0)?:$id):hash('sha256',json_encode([
                    $line['item_id']??null,(string)($line['item_name']??''),
                    (int)($line['unit_price']??0),(string)($line['preparation_station']??''),
                    (string)($line['item_note']??''),
                ],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES));
            }
            foreach($adjustmentRows as $adjustment){
                $id=(int)$adjustment['order_item_id'];
                if(!isset($keysByItem[$id]))
                    throw new OrderStaffActionException('inventory_quantity_history_incomplete','اصلاح تعداد به ردیف موجود سفارش متصل نیست؛ لغو متوقف شد.',409);
                $sharedCatalogKeys[$keysByItem[$id]]=true;
            }
            foreach($lines as $line){
                $id=(int)$line['id'];$catalogKey=$keysByItem[$id];
                $groupKey=isset($sharedCatalogKeys[$catalogKey])?$catalogKey:'row:'.$id;
                if(!isset($groups[$groupKey]))$groups[$groupKey]=['rows'=>[],'adjustments'=>[],'original'=>0,'current'=>0];
                $groups[$groupKey]['rows'][]=$line;
                $groups[$groupKey]['original']+=(int)$line['ordered_quantity'];
                $groups[$groupKey]['current']+=(int)$line['quantity'];
                $itemToGroup[$id]=$groupKey;
            }
            foreach($adjustmentRows as $adjustment){
                $id=(int)$adjustment['order_item_id'];
                $groups[$itemToGroup[$id]]['adjustments'][]=$adjustment;
            }
            $inventoryReversal=true;$inventoryEvents=[];
            foreach($groups as $group){
                $original=(int)$group['original'];$effective=$original;$quantityChange=0;
                foreach($group['adjustments'] as $adjustment){
                    $from=(int)$adjustment['from_quantity'];$to=(int)$adjustment['to_quantity'];
                    $delta=$to-$from;$stockDelta=(int)$adjustment['inventory_quantity_delta'];
                    // A correction may move any subgroup of rows (e.g. notes
                    // or fulfillment modes). Its own quantity/stock delta is
                    // validated, while the group-wide total is checked below.
                    $this->assertAdjustmentInventoryHistoryTx($adjustment);
                    $quantityChange+=$delta;$effective+=$stockDelta;
                }
                if($original+$quantityChange!==(int)$group['current']||$effective<0)
                    throw new OrderStaffActionException('inventory_quantity_history_incomplete','مصرف خالص از تاریخچه اصلاحات قابل تأیید نیست؛ لغو متوقف شد.',409);
                // A group may contain multiple ORIGINAL rows for identical-looking
                // items. Each original row can hold a different immutable bundle
                // recipe snapshot. Reversing their sum against the first row would
                // restore the wrong materials even if the menu item/price matches.
                $originalRows=[];
                foreach($group['rows'] as $row)if((int)$row['ordered_quantity']>0)$originalRows[(int)$row['id']]=(int)$row['ordered_quantity'];
                $reversalPlans=[];
                if(count($originalRows)>1){
                    $netByOriginal=$originalRows;
                    foreach($group['adjustments'] as $adjustment){
                        $adjustedId=(int)$adjustment['order_item_id'];
                        $stockDelta=(int)$adjustment['inventory_quantity_delta'];
                        if($stockDelta===0)continue;
                        if(!array_key_exists($adjustedId,$netByOriginal))
                            throw new OrderStaffActionException('inventory_bundle_anchor_ambiguous',
                                'ردیف مرجع تغییر مواد این ترکیب مشخص نیست؛ لغو بدون تطبیق موجودی ایمن نیست.',409);
                        $netByOriginal[$adjustedId]+=$stockDelta;
                    }
                    if(array_sum($netByOriginal)!==$effective)
                        throw new OrderStaffActionException('inventory_quantity_history_incomplete',
                            'سابقه مصرف مواد ترکیب با اصلاحات سفارش همخوانی ندارد؛ لغو متوقف شد.',409);
                    foreach($netByOriginal as $anchorId=>$netQuantity)
                        if($netQuantity!==0)$reversalPlans[]=['anchor'=>(int)$anchorId,'net'=>$netQuantity];
                }else{
                    if($effective===0)continue;
                    // A new fulfillment row has no own recipe snapshot; the
                    // original order row retains the frozen recipe to be undone.
                    $anchorId=$originalRows!==[]?(int)array_key_first($originalRows):(int)$group['rows'][0]['id'];
                    $reversalPlans[]=['anchor'=>$anchorId,'net'=>$effective];
                }
                foreach($reversalPlans as $plan){
                    $anchorId=$plan['anchor'];$netQuantity=$plan['net'];
                    // Negative net on a specific original snapshot means a prior
                    // correction returned more of THAT snapshot than it consumed.
                    // Its compensating debit must be recorded separately from the
                    // credit for other original snapshots; both yield net zero.
                    $from=max(0,$netQuantity);$to=max(0,-$netQuantity);
                    $event=$this->inventoryOrders->enqueueQuantityAdjustedTx($orderId,$anchorId,$from,$to,-$netQuantity,$actorId,$requestId.':group:'.$anchorId);
                    if($event!==null){$inventoryEvents[]=$event;continue;}
                    // If no movement was posted for this original snapshot,
                    // cancellation may proceed only when no tracked consumption
                    // was recorded against it. The final ingredient-level balance
                    // check below remains mandatory for ALL grouped rows.
                    $consumption=$this->pdo->prepare("SELECT id FROM inventory_movements WHERE movement_type='recipe_consumption' AND quantity_base<0
                        AND ((source_type='order_item' AND source_id=?) OR (source_type='order_item_adjustment' AND JSON_UNQUOTE(JSON_EXTRACT(metadata_json,'$.order_item_id'))=?)) LIMIT 1 FOR UPDATE");
                    $consumption->execute([(string)$anchorId,(string)$anchorId]);
                    if($consumption->fetchColumn()!==false)
                        throw new OrderStaffActionException('inventory_reversal_missing',
                            'برای کالای دارای مصرف ثبت‌شده، سند برگشت موجودی ایجاد نشد؛ لغو متوقف شد.',409);
                }
            }
            // If stock was originally tracked, a nonzero historical inventory
            // adjustment must have a durable event. Otherwise an old failed
            // enqueue could have silently skipped a debit/credit and the derived
            // unit quantity would NOT match physical movements.
            $tracked=$this->pdo->prepare("SELECT id FROM inventory_movements WHERE movement_type='recipe_consumption' AND quantity_base<0
                AND ((source_type='order_item' AND CAST(source_id AS BINARY) IN (SELECT CAST(CAST(id AS CHAR) AS BINARY) FROM order_items WHERE order_id=?))
                     OR (source_type='order_item_adjustment' AND JSON_UNQUOTE(JSON_EXTRACT(metadata_json,'$.order_id'))=?)) LIMIT 1 FOR UPDATE");
            $tracked->execute([$orderId,(string)$orderId]);
            if($tracked->fetchColumn()!==false){
                $missingEvent=$this->pdo->prepare("SELECT a.id FROM order_item_adjustments a JOIN order_items ai ON ai.id=a.order_item_id LEFT JOIN inventory_order_events e
                    ON e.order_id=a.order_id AND e.order_item_id=COALESCE(ai.bundle_distribution_origin_id,a.order_item_id)
                    AND CAST(e.idempotency_key AS BINARY)=CAST(LEFT(CONCAT('quantity_adjusted:order-item:',COALESCE(ai.bundle_distribution_origin_id,a.order_item_id),':',a.request_id),190) AS BINARY)
                    WHERE a.order_id=? AND a.inventory_quantity_delta<>0 AND e.id IS NULL LIMIT 1 FOR UPDATE");
                $missingEvent->execute([$orderId]);
                if($missingEvent->fetchColumn()!==false)
                    throw new OrderStaffActionException('inventory_adjustment_event_missing',
                        'سند یک اصلاح قبلی موجودی پیدا نشد؛ لغو برای جلوگیری از برگشت اشتباه متوقف شد.',409);
            }
            // enqueueQuantityAdjustedTx may return a durable ID while the event
            // remains pending/failed. Verify actual processing before commit.
            $inventoryAfter=$this->inventoryOrders->reconcileForWholeOrderCancellationTx($orderId);
            if(($inventoryAfter['ready']??false)!==true)
                throw new OrderStaffActionException('inventory_reversal_pending',
                    'برگشت موجودی این سفارش تکمیل نشده است؛ لغو برای جلوگیری از مغایرت متوقف شد.',409);
            // The durable event being 'done' is not evidence that EVERY
            // original ingredient was restored. Check the actual movements,
            // including legacy adjustment source_ids and all bundle components.
            // The query is read-only; any mismatch rolls the whole Tx back.
            $movementRows=$this->pdo->prepare("SELECT inventory_item_id,quantity_base FROM inventory_movements
                WHERE (source_type='order_item' AND CAST(source_id AS BINARY) IN
                        (SELECT CAST(CAST(id AS CHAR) AS BINARY) FROM order_items WHERE order_id=?))
                   OR (source_type='order_item_adjustment' AND
                       (JSON_UNQUOTE(JSON_EXTRACT(metadata_json,'$.order_id'))=?
                        OR CAST(source_id AS BINARY) IN (SELECT CAST(request_id AS BINARY) FROM order_item_adjustments WHERE order_id=?)))
                ORDER BY id FOR UPDATE");
            $movementRows->execute([$orderId,(string)$orderId,$orderId]);
            $netByIngredient=[];
            foreach($movementRows->fetchAll(PDO::FETCH_ASSOC)?:[] as $movement){
                $ingredient=(int)$movement['inventory_item_id'];
                if($ingredient<1)throw new OrderStaffActionException('inventory_movement_invalid',
                    'شناسه ماده در گردش موجودی نامعتبر است؛ لغو متوقف شد.',409);
                $netByIngredient[$ingredient]=($netByIngredient[$ingredient]??0)+(int)$movement['quantity_base'];
            }
            foreach($netByIngredient as $ingredient=>$balance){
                if($balance!==0)throw new OrderStaffActionException('inventory_cancellation_balance_mismatch',
                    'مانده مواد مصرفی پس از برگشت با صفر تطبیق ندارد؛ لغو متوقف شد.',409,
                    ['inventory_item_id'=>$ingredient,'net_quantity_base'=>$balance]);
            }
            $this->pdo->prepare("UPDATE orders SET status='cancelled',updated_at=NOW() WHERE id=? AND status='accounted'")->execute([$orderId]);
            $this->pdo->prepare('INSERT INTO order_status_history(order_id,from_status,to_status,actor_user_id) VALUES(?,?,?,?)')
                ->execute([$orderId,'accounted','cancelled',$actorId]);

            $notice='not_required';$noticeJobId=null;
            if($possiblyDispatched&&!$this->preparationAutoPrintEnabled()){$notice='blocked';}
            elseif($possiblyDispatched){
                try{$job=$this->printing->enqueueOrderCancellationTx($orderId,$actorId,$requestId,$reason);
                    $noticeJobId=(int)($job['job_id']??0);$notice=(string)($job['status']??'unavailable');
                }catch(Throwable $noticeError){$notice='failed';}
            }
            $this->pdo->prepare('INSERT INTO whole_order_cancellations(order_id,request_id,reason,actor_user_id,original_total,preparation_dispatched,inventory_reversal_requested,preparation_notice_job_id,preparation_notice_status) VALUES(?,?,?,?,?,?,?,?,?)')
                ->execute([$orderId,$requestId,$reason,$actorId,(int)$order['total_amount'],$possiblyDispatched?1:0,$inventoryReversal?1:0,$noticeJobId?:null,$notice]);
            $this->audit('order.whole_cancelled',$orderId,$actor,['request_id'=>$requestId,'reason'=>$reason,'table_id'=>$tableId,'session_id'=>$sessionId,'original_total'=>(int)$order['total_amount'],'preparation_dispatched'=>$possiblyDispatched,'inventory_events'=>$inventoryEvents,'preparation_notice_status'=>$notice]);
            if($ownsTransaction)$this->pdo->commit();
            return ['success'=>true,'idempotent'=>false,'status'=>'cancelled','order_id'=>$orderId,'preparation_notice_status'=>$notice,'preparation_notice_job_id'=>$noticeJobId,'inventory_reversal_requested'=>$inventoryReversal];
        }catch(Throwable $e){if($ownsTransaction&&$this->pdo->inTransaction())$this->pdo->rollBack();throw $e;}
    }

    /**
     * One command for a single order round or all registered rounds on a table session.
     * The UI selection is advisory; the canonical order list is read and locked here.
     * Every cancellation is in the same transaction, preventing a half-cancelled bill.
     */
    public function cancelSelection(array $data,array $user,?callable $financialRefund=null,?callable $financeValidate=null): array
    {
        $ownsTransaction=!$this->pdo->inTransaction();
        if($ownsTransaction)$this->pdo->beginTransaction();
        try{
            $actor=$this->actor($user);
            $sessionId=(int)($data['session_id']??0);
            $scope=(string)($data['scope']??'');
            $targetId=(int)($data['order_id']??0);
            $requestId=$this->requestId((string)($data['request_id']??''));
            $reason=self::cutText(trim((string)($data['reason']??'')),250);
            if($reason==='')$reason='لغو به درخواست اپراتور';
            if($sessionId<1||!in_array($scope,['round','all'],true)||($scope==='round'&&$targetId<1))
                throw new OrderStaffActionException('invalid_cancel_scope','محدوده لغو سفارش معتبر نیست.',422);

            $previous=$this->pdo->prepare('SELECT * FROM order_cancellation_batches WHERE request_id=? FOR UPDATE');
            $previous->execute([$requestId]);$old=$previous->fetch(PDO::FETCH_ASSOC);
            if(is_array($old)){
                if((int)$old['session_id']!==$sessionId||(string)$old['scope']!==$scope||
                   (int)($old['target_order_id']??0)!==($scope==='round'?$targetId:0)||
                   (string)$old['reason']!==$reason)
                    throw new OrderStaffActionException('request_id_conflict','شناسه این عملیات قبلاً برای لغو دیگری استفاده شده است.',409);
                if($ownsTransaction)$this->pdo->commit();
                $ids=json_decode((string)($old['cancelled_order_ids_json']??'[]'),true);
                return ['success'=>true,'status'=>'cancelled','idempotent'=>true,'scope'=>$scope,
                    'session_id'=>$sessionId,'cancelled_order_ids'=>is_array($ids)?array_map('intval',$ids):[]];
            }
            $probe=$this->pdo->prepare('SELECT table_id,status FROM table_sessions WHERE id=?');
            $probe->execute([$sessionId]);$session=$probe->fetch(PDO::FETCH_ASSOC);
            if(!is_array($session))throw new OrderStaffActionException('session_not_found','حساب میز پیدا نشد.',404);
            $tableId=(int)$session['table_id'];
            $t=$this->pdo->prepare('SELECT id FROM cafe_tables WHERE id=? FOR UPDATE');
            $t->execute([$tableId]);if($t->fetchColumn()===false)
                throw new OrderStaffActionException('table_missing','میز پیدا نشد.',409);
            $lock=$this->pdo->prepare('SELECT id,table_id,status,live_table_guard FROM table_sessions WHERE id=? FOR UPDATE');
            $lock->execute([$sessionId]);$session=$lock->fetch(PDO::FETCH_ASSOC);
            if(!is_array($session)||(int)$session['table_id']!==$tableId||
               !in_array((string)$session['status'],['active','pending'],true)||
               ((string)$session['status']==='active'&&empty($session['live_table_guard'])))
                throw new OrderStaffActionException('session_changed','حساب میز تغییر کرده است؛ وضعیت را تازه کنید.',409);
            $orders=$this->pdo->prepare("SELECT id,status,order_context,accounting_origin FROM orders WHERE session_id=? ORDER BY id FOR UPDATE");
            $orders->execute([$sessionId]);$active=[];
            foreach($orders->fetchAll(PDO::FETCH_ASSOC)?:[] as $item){
                if(!in_array((string)$item['status'],['accounted','pending_approval','new'],true)||
                   (string)($item['order_context']??'table_service')!=='table_service'||
                   (string)($item['accounting_origin']??'regular')==='late_served')continue;
                $active[(int)$item['id']]=(string)$item['status'];
            }
            if($scope==='round'){
                if(!isset($active[$targetId]))throw new OrderStaffActionException('order_changed','نوبت انتخاب‌شده تغییر کرده است.',409);
                $selected=[$targetId];
            }else{
                $selected=array_keys($active);
                if(!$selected)throw new OrderStaffActionException('no_orders','نوبت قابل لغوی در این حساب باقی نمانده است.',409);
                // Never silently cancel rounds added by a different operator after the modal opened.
                $expected=array_values(array_unique(array_map('intval',(array)($data['expected_order_ids']??[]))));
                sort($expected,SORT_NUMERIC);$actual=$selected;sort($actual,SORT_NUMERIC);
                if($expected!==$actual)throw new OrderStaffActionException('order_list_changed','نوبت‌های این حساب تغییر کرده‌اند؛ دوباره بررسی کنید.',409);
            }
            // A grant cancellation must be rebased exactly once, after all
            // selected rounds and their credits are posted, inside this TX.
            $grantRebase=false;$finalFinancialClosure=false;$fullyReversedGrantClosure=false;
            if($this->settlement!==null&&$financialRefund!==null&&$financeValidate!==null){
                $g=$this->pdo->prepare('SELECT id FROM remaining_account_discount_grants WHERE session_id=? LIMIT 1 FOR UPDATE');
                $g->execute([$sessionId]);$grantRebase=$g->fetchColumn()!==false;
                if($grantRebase){
                    $surviving=array_filter($active,static fn($status,$id)=>$status==='accounted'&&!in_array($id,$selected,true),ARRAY_FILTER_USE_BOTH);
                    if(!$surviving&&array_diff(array_keys($active),$selected))
                        throw new OrderStaffActionException('discount_grant_final_cancel_requires_closure','ابتدا تکلیف نوبت‌های باقی‌مانده حساب را مشخص کنید.',409);
                    $finalFinancialClosure=!$surviving;
                    if($finalFinancialClosure&&!array_diff(array_keys($active),$selected)){
                        $q=$this->pdo->prepare("SELECT id FROM settlement_records r WHERE r.session_id=? AND r.status='completed' AND NOT EXISTS(SELECT 1 FROM settlement_records v WHERE v.reverses_settlement_id=r.id AND v.status='reversal' FOR UPDATE) LIMIT 1 FOR UPDATE");
                        $q->execute([$sessionId]);
                        if($q->fetchColumn()===false)$fullyReversedGrantClosure=$this->assertNoSurvivingFinancialHistoryTx($sessionId);
                    }
                    if(!$fullyReversedGrantClosure)$this->settlement->assertGrantRefundEligibleTx($sessionId,$finalFinancialClosure);
                    $this->settlement->orderAdjustmentStateTx($sessionId);
                    if($fullyReversedGrantClosure)$finalFinancialClosure=false;
                }elseif(!array_diff(array_keys($active),$selected)){
                    // With historical payments the existing zero-financial closure
                    // is equally applicable without a remaining-discount grant.
                    // Leave unpaid-only and pending-only accounts to their existing flow.
                    $q=$this->pdo->prepare("SELECT r.id FROM settlement_records r WHERE r.session_id=? AND r.status='completed'
                        AND NOT EXISTS(SELECT 1 FROM settlement_records v WHERE v.reverses_settlement_id=r.id AND v.status='reversal' FOR UPDATE) LIMIT 1 FOR UPDATE");
                    $q->execute([$sessionId]);$finalFinancialClosure=$q->fetchColumn()!==false;
                    if($finalFinancialClosure)$this->settlement->orderAdjustmentStateTx($sessionId);
                }
            }
            $results=[];
            foreach($selected as $id){
                $childId='cancel-child-'.substr(hash('sha256',$requestId.'|'.$id),0,48);
                if($active[$id]==='accounted'){
                    // Finance reverses only allocated lines for this round; neither the
                    // account nor another round's original payment is voided.
                    $financeProof=$financialRefund!==null?$financialRefund($id,$sessionId,$childId,$reason,$actor):null;
                    $verified=is_array($financeProof)&&($financeProof['verified']??false)===true;
                    $result=$this->cancelWholeOrder(['order_id'=>$id,'request_id'=>$childId,'reason'=>$reason],$actor,$verified,$grantRebase);
                    if($verified)$result['refunds']=$financeProof['refunds']??[];
                }
                else{
                    $result=$this->changeStatusTx(['order_id'=>$id,'status'=>'cancelled'],$actor);
                    $this->audit('order.pending_cancelled_by_selection',$id,$actor,['request_id'=>$childId,'reason'=>$reason,'session_id'=>$sessionId]);
                }
                $results[]=['order_id'=>$id,'preparation_notice_status'=>(string)($result['preparation_notice_status']??'not_required')];
            }
            // Cross-check the surviving account after refund and cancellation but BEFORE commit.
            // If discount/tax allocation of an already paid line would shift, roll back
            // the entire operation rather than leaving a financially inconsistent bill.
            if($grantRebase&&!$fullyReversedGrantClosure){
                $this->settlement->rebaseRemainingDiscountAfterAdjustmentTx($sessionId,$requestId,$actor,$finalFinancialClosure);
                $this->settlement->orderAdjustmentStateTx($sessionId);
            }
            if($finalFinancialClosure)$this->settlement->closeFullyCancelledAccountTx($sessionId,$requestId,$actor);
            elseif($this->settlement!==null&&$financialRefund!==null&&$financeValidate!==null&&!array_diff(array_keys($active),$selected)){
                // No surviving payment. Release only a demonstrably empty account;
                // never manufacture a new receipt for an unpaid or already fully reversed account.
                $this->closeCancelledUnpaidAccountTx($sessionId,$tableId,$requestId,$actor,$fullyReversedGrantClosure);
            }
            if($financeValidate!==null){
                $remaining=$this->pdo->prepare("SELECT 1 FROM orders WHERE session_id=? AND status='accounted' LIMIT 1 FOR UPDATE");
                $remaining->execute([$sessionId]);
                if($remaining->fetchColumn()!==false)$financeValidate($sessionId);
            }
            $this->pdo->prepare('INSERT INTO order_cancellation_batches(request_id,session_id,scope,target_order_id,cancelled_order_ids_json,reason,actor_user_id) VALUES(?,?,?,?,?,?,?)')
                ->execute([$requestId,$sessionId,$scope,$scope==='round'?$targetId:null,json_encode($selected,JSON_THROW_ON_ERROR),$reason,(int)$actor['id']]);
            $this->audit('order.selection_cancelled',$scope==='round'?$targetId:0,$actor,[
                'request_id'=>$requestId,'session_id'=>$sessionId,'scope'=>$scope,'cancelled_order_ids'=>$selected,'reason'=>$reason,
            ]);
            if($ownsTransaction)$this->pdo->commit();
            return ['success'=>true,'status'=>'cancelled','idempotent'=>false,'scope'=>$scope,
                'session_id'=>$sessionId,'cancelled_order_ids'=>$selected,'results'=>$results];
        }catch(Throwable $e){
            if($ownsTransaction&&$this->pdo->inTransaction())$this->pdo->rollBack();
            throw $e;
        }
    }

    /** Called only by the canonical atomic cancellation owner under table/session locks. */
    private function closeCancelledUnpaidAccountTx(int $sessionId,int $tableId,string $requestId,array $actor,bool $fullyReversedGrantClosure=false): void
    {
        if(!$this->pdo->inTransaction())throw new \LogicException('Unpaid cancellation closure requires an open transaction.');
        $guards=[
            ["SELECT id FROM orders WHERE session_id=? AND status<>'cancelled' LIMIT 1 FOR UPDATE",$sessionId],
            ['SELECT id FROM settlement_followup_events WHERE session_id=? LIMIT 1 FOR UPDATE',$sessionId],
            ["SELECT id FROM table_drafts WHERE table_id=? AND state='active' LIMIT 1 FOR UPDATE",$tableId],
            ["SELECT id FROM waiter_calls WHERE table_id=? AND status IN('new','accepted') LIMIT 1 FOR UPDATE",$tableId],
            // A preparation claim is not an obstruction if the canonical whole-order
            // cancellation already verified and restored inventory for that order.
            ["SELECT c.order_id FROM order_preparation_claims c JOIN orders o ON o.id=c.order_id LEFT JOIN whole_order_cancellations w ON w.order_id=o.id WHERE o.session_id=? AND w.order_id IS NULL LIMIT 1 FOR UPDATE",$sessionId],
        ];
        if(!$fullyReversedGrantClosure)$guards[]=['SELECT id FROM remaining_account_discount_grants WHERE session_id=? LIMIT 1 FOR UPDATE',$sessionId];
        foreach($guards as [$sql,$id]){
            $q=$this->pdo->prepare($sql);$q->execute([$id]);if($q->fetchColumn()!==false){
                if($fullyReversedGrantClosure)throw new OrderStaffActionException('discount_grant_closure_guard','ابتدا تکلیف پیش‌نویس و سایر عملیات باز میز را مشخص کنید.',409);
                return;
            }
        }
        $reversed=$this->assertNoSurvivingFinancialHistoryTx($sessionId);
        if($fullyReversedGrantClosure&&!$reversed)throw new OrderStaffActionException('reversed_history_mismatch','اسناد برگشت معتبر نیستند.',409);
        $q=$this->pdo->prepare("UPDATE table_sessions SET status='closed',live_table_guard=NULL,ended_at=NOW(),ended_reason='empty_closed',closed_by_user_id=? WHERE id=? AND table_id=? AND status='active' AND live_table_guard IS NOT NULL");
        $q->execute([(int)$actor['id'],$sessionId,$tableId]);
        if($fullyReversedGrantClosure&&$q->rowCount()!==1)throw new OrderStaffActionException('discount_grant_closure_guard','بستن حساب لغوشده تأیید نشد.',409);
        if($q->rowCount()===1)$this->audit($reversed?'order.fully_reversed_cancelled_account_closed':'order.unpaid_cancelled_account_closed',0,$actor,['session_id'=>$sessionId,'table_id'=>$tableId,'request_id'=>$requestId]);
    }

    /** A complete reversal is already a financial document. Verify all pairs before release.
     * No money or inventory is posted here; no historical tender type is inferred. */
    private function assertNoSurvivingFinancialHistoryTx(int $sessionId): bool
    {
        $q=$this->pdo->prepare('SELECT id,status,reverses_settlement_id,partial_reversal_source_id,destination,tender_capture_status,allocation_version,subtotal,discount,taxable_amount,tax_amount,total FROM settlement_records WHERE session_id=? ORDER BY id FOR UPDATE');
        $q->execute([$sessionId]);$records=$q->fetchAll(PDO::FETCH_ASSOC)?:[];
        if(!$records)return false;
        try{SettlementService::verifyFullReversalPairs($this->pdo,$records,true);}
        catch(\Sokna\Local\Domain\Finance\SettlementStateConflict $e){throw new OrderStaffActionException('reversed_history_mismatch','اسناد مالی برگشت‌خورده با رسیدهای اصلی تطبیق ندارند؛ بستن حساب متوقف شد.',409);}
        return true;
    }

    public function adjustItemQuantity(array $data,array $user): array
    {
        if(!array_key_exists('fulfillment_quantities',$data))return $this->adjustSingleItem($data,$user);
        return $this->adjustItemDistribution($data,$user);
    }

    /**
     * Group-aware committed correction. One menu item may have two physical order-item rows
     * (dine-in / takeaway), but the operator edits them as one semantic quantity.
     * Inventory follows only the total quantity delta; redistribution between service modes is neutral.
     */
    private function adjustItemDistribution(array $data,array $user): array
    {
        $ownsTransaction=!$this->pdo->inTransaction();if($ownsTransaction)$this->pdo->beginTransaction();
        try{
            $actor=$this->actor($user);$actorId=(int)$actor['id'];
            $orderItemId=(int)($data['order_item_id']??0);$toQuantity=(int)($data['quantity']??-1);$requestId=$this->requestId((string)($data['request_id']??''));
            $reason=self::cutText(trim((string)($data['reason']??'')),250);if($reason==='')$reason='اصلاح سفارش توسط اپراتور';
            if($orderItemId<1||$toQuantity<0||$toQuantity>99)throw new OrderStaffActionException('invalid_quantity_adjustment','تعداد جدید باید بین صفر تا ۹۹ باشد.',422);
            $distribution=$data['fulfillment_quantities']??null;if(!is_array($distribution))throw new OrderStaffActionException('invalid_fulfillment_distribution','تفکیک تعداد داخل کافه و بیرون‌بر معتبر نیست.',422);
            $toDine=(int)($distribution['dine_in']??-1);$toTake=(int)($distribution['takeaway']??-1);
            if($toDine<0||$toTake<0||$toDine>99||$toTake>99||$toDine+$toTake!==$toQuantity)throw new OrderStaffActionException('invalid_fulfillment_distribution','جمع تعداد داخل کافه و بیرون‌بر باید با تعداد کل برابر باشد.',422,[
                'quantity'=>$toQuantity,'dine_in'=>$toDine,'takeaway'=>$toTake,
            ]);
            $noteProvided=array_key_exists('item_note',$data);$requestedNote=$noteProvided?self::cutText(trim((string)$data['item_note']),500):null;

            $existing=$this->pdo->prepare('SELECT * FROM order_item_adjustments WHERE request_id=? FOR UPDATE');$existing->execute([$requestId]);$done=$existing->fetch(PDO::FETCH_ASSOC);
            if(is_array($done)){
                if(!empty($done['parent_adjustment_id']))throw new OrderStaffActionException('request_id_conflict','شناسه اصلاح معتبر نیست.',409);
                $conflict=(int)$done['order_item_id']!==$orderItemId||(int)$done['to_quantity']!==$toQuantity
                    ||(int)($done['to_dine_in_quantity']??-1)!==$toDine||(int)($done['to_takeaway_quantity']??-1)!==$toTake;
                if($noteProvided&&array_key_exists('to_item_note',$done)&&trim((string)($done['to_item_note']??''))!==$requestedNote)$conflict=true;
                if($conflict)throw new OrderStaffActionException('request_id_conflict','این شناسه قبلاً برای اصلاح دیگری استفاده شده است.',409);
                if($ownsTransaction)$this->pdo->commit();return $this->adjustmentResult($done,true);
            }

            $anchorStmt=$this->pdo->prepare("SELECT oi.*,o.status order_status,o.session_id,o.table_id,s.status session_status,s.live_table_guard
                FROM order_items oi JOIN orders o ON o.id=oi.order_id LEFT JOIN table_sessions s ON s.id=o.session_id WHERE oi.id=? FOR UPDATE");
            $anchorStmt->execute([$orderItemId]);$anchor=$anchorStmt->fetch(PDO::FETCH_ASSOC);
            if(!is_array($anchor))throw new OrderStaffActionException('order_item_not_found','قلم سفارش پیدا نشد.',404);
            if((string)$anchor['order_status']!=='accounted')throw new OrderStaffActionException('order_not_adjustable','فقط قلم سفارش ثبت‌شده در حساب باز قابل اصلاح است.',409);
            $sessionId=(int)($anchor['session_id']??0);if($sessionId<1||(string)($anchor['session_status']??'')!=='active'||empty($anchor['live_table_guard']))throw new OrderStaffActionException('session_closed','این حساب دیگر به میز فعال متصل نیست و تغییر سفارش روی آن مجاز نیست.',409);
            $paymentState=$this->adjustmentPaymentStateTx($sessionId);

            $groupStmt=$this->pdo->prepare("SELECT * FROM order_items WHERE order_id=? AND item_name=? AND unit_price=? AND preparation_station=? AND (item_id <=> ?) AND (item_note <=> ?) ORDER BY id FOR UPDATE");
            $groupStmt->execute([(int)$anchor['order_id'],(string)$anchor['item_name'],(int)$anchor['unit_price'],(string)$anchor['preparation_station'],$anchor['item_id'],$anchor['item_note']]);
            $rows=$groupStmt->fetchAll(PDO::FETCH_ASSOC);if(!$rows)$rows=[$anchor];
            $bundleRoot=(int)($anchor['bundle_distribution_origin_id']??0);
            $snapshot=$this->pdo->prepare('SELECT 1 FROM order_item_bundle_components WHERE order_item_id=? LIMIT 1');
            $snapshot->execute([$orderItemId]);$isBundle=$bundleRoot>0||$snapshot->fetchColumn()!==false;
            if(!$isBundle&&(int)$anchor['ordered_quantity']===0)$this->assertNoUnknownBundleOriginTx($anchor);
            if($isBundle){
                if($bundleRoot<1)$bundleRoot=$orderItemId;
                $groupStmt=$this->pdo->prepare('SELECT * FROM order_items WHERE order_id=? AND (id=? OR bundle_distribution_origin_id=?) ORDER BY id FOR UPDATE');
                $groupStmt->execute([(int)$anchor['order_id'],$bundleRoot,$bundleRoot]);$rows=$groupStmt->fetchAll(PDO::FETCH_ASSOC);
                $rootRow=null;foreach($rows as $r)if((int)$r['id']===$bundleRoot)$rootRow=$r;
                if(!$rootRow||(int)$rootRow['ordered_quantity']<1)throw new OrderStaffActionException('bundle_origin_unknown','منشأ تاریخی ترکیب مشخص نیست.',409);
                // An old split without a recorded origin cannot safely be merged into any bundle.
                $legacy=$this->pdo->prepare('SELECT 1 FROM order_items WHERE order_id=? AND item_id <=> ? AND ordered_quantity=0 AND bundle_distribution_origin_id IS NULL LIMIT 1');
                $legacy->execute([(int)$anchor['order_id'],$anchor['item_id']]);if($legacy->fetchColumn()!==false)throw new OrderStaffActionException('bundle_origin_unknown','منشأ ردیف تفکیک‌شده قدیمی مشخص نیست.',409);
            }
            $fromDine=0;$fromTake=0;foreach($rows as $r){$q=max(0,(int)$r['quantity']);if((string)($r['fulfillment_mode']??'dine_in')==='takeaway')$fromTake+=$q;else $fromDine+=$q;}
            $paidFloors=$paymentState['paid_quantities']??[];
            $paidByMode=['dine_in'=>0,'takeaway'=>0];
            foreach($rows as $r){$mode=(string)($r['fulfillment_mode']??'dine_in')==='takeaway'?'takeaway':'dine_in';$paidByMode[$mode]+=$paidFloors[(int)$r['id']]??0;}
            if($toDine<$paidByMode['dine_in']||$toTake<$paidByMode['takeaway']){
                if($toQuantity>=$fromDine+$fromTake||$toDine>$fromDine||$toTake>$fromTake)
                    throw new OrderStaffActionException('paid_quantity_floor','جابه‌جایی سهم پرداخت‌شده مجاز نیست؛ فقط کاهش واقعی تعداد قابل برگشت است.',409);
                $need=['dine_in'=>max(0,$paidByMode['dine_in']-$toDine),'takeaway'=>max(0,$paidByMode['takeaway']-$toTake)];$refund=[];
                foreach(array_reverse($rows) as $r){$id=(int)$r['id'];$mode=(string)$r['fulfillment_mode']==='takeaway'?'takeaway':'dine_in';$qty=min($need[$mode],$paidFloors[$id]??0);if($qty>0){$refund[$id]=$qty;$need[$mode]-=$qty;}}
                $paymentState=$this->refundAdjustmentTx($data,$sessionId,(int)$anchor['order_id'],$requestId,$reason,$actor,$refund,$paymentState);
                $paidFloors=$paymentState['paid_quantities'];
            }
            $fromQuantity=$fromDine+$fromTake;$fromNote=trim((string)($anchor['item_note']??''));$toNote=$noteProvided?$requestedNote:$fromNote;
            $this->assertPriceSnapshotIncreaseAllowed($anchor,$fromQuantity,$toQuantity);
            $quantityChanged=$fromQuantity!==$toQuantity;$distributionChanged=$fromDine!==$toDine||$fromTake!==$toTake;$noteChanged=$fromNote!==$toNote;
            if(!$quantityChanged&&!$distributionChanged&&!$noteChanged){if($ownsTransaction)$this->pdo->commit();return ['success'=>true,'idempotent'=>true,'no_change'=>true,'order_item_id'=>$orderItemId,'display_order_item_id'=>$orderItemId,'quantity'=>$toQuantity,'fulfillment_quantities'=>['dine_in'=>$toDine,'takeaway'=>$toTake],'item_note'=>$toNote];}

            $orderId=(int)$anchor['order_id'];$prep=$this->adjustmentAreasTx($orderId,$isBundle?$bundleRoot:$orderItemId,(string)$anchor['preparation_station']);$area=$prep['primary'];$prepRelevant=$area!==null;$claimedBefore=$prep['claimed']!==[];

            $byMode=['dine_in'=>[],'takeaway'=>[]];foreach($rows as $r){$m=(string)($r['fulfillment_mode']??'dine_in')==='takeaway'?'takeaway':'dine_in';$byMode[$m][]=$r;}
            $targets=['dine_in'=>$toDine,'takeaway'=>$toTake];$displayOrderItemId=0;
            foreach(['dine_in','takeaway'] as $mode){
                $target=$targets[$mode];$modeRows=$byMode[$mode];$primary=null;
                foreach($modeRows as $candidate)if((int)$candidate['id']===$orderItemId){$primary=$candidate;break;}
                if($primary===null&&$modeRows)$primary=$modeRows[0];
                if($primary!==null){
                    $primaryId=(int)$primary['id'];
                    $otherPaid=0;foreach($modeRows as $extra)if((int)$extra['id']!==$primaryId)$otherPaid+=$paidFloors[(int)$extra['id']]??0;
                    $primaryQty=$target-$otherPaid;
                    $this->pdo->prepare('UPDATE order_items SET quantity=?,line_total=?,item_note=? WHERE id=?')->execute([$primaryQty,(int)$anchor['unit_price']*$primaryQty,$toNote!==''?$toNote:null,$primaryId]);
                    if($primaryQty>0&&$displayOrderItemId===0)$displayOrderItemId=$primaryId;
                    foreach($modeRows as $extra)if((int)$extra['id']!==$primaryId){
                        $extraId=(int)$extra['id'];$floor=$paidFloors[$extraId]??0;
                        if($floor===0){$this->pdo->prepare('UPDATE order_items SET quantity=0,line_total=0,item_note=? WHERE id=?')->execute([$toNote!==''?$toNote:null,$extraId]);}
                        else{$this->pdo->prepare('UPDATE order_items SET quantity=?,line_total=?,item_note=? WHERE id=?')->execute([$floor,(int)$anchor['unit_price']*$floor,$toNote!==''?$toNote:null,$extraId]);if($displayOrderItemId===0)$displayOrderItemId=$extraId;}
                    }
                }elseif($target>0){
                    $insert=$this->pdo->prepare('INSERT INTO order_items(order_id,item_id,category_id_snapshot,category_name_snapshot,category_snapshot_quality,variant_family_id_snapshot,variant_family_key_snapshot,variant_family_name_snapshot,variant_label_snapshot,variant_snapshot_quality,item_name,sellable_kind_snapshot,unit_price,quantity,ordered_quantity,item_note,fulfillment_mode,preparation_station,line_total,tax_policy_snapshot,tax_rate_bps_snapshot,tax_rate_version_id,tax_item_policy_version_id) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)');
                    $insert->execute([$orderId,$anchor['item_id'],$anchor['category_id_snapshot']??null,$anchor['category_name_snapshot']??null,$anchor['category_snapshot_quality']??'unknown',$anchor['variant_family_id_snapshot']??null,$anchor['variant_family_key_snapshot']??null,$anchor['variant_family_name_snapshot']??null,$anchor['variant_label_snapshot']??null,$anchor['variant_snapshot_quality']??'unknown',(string)$anchor['item_name'],$anchor['sellable_kind_snapshot']??null,(int)$anchor['unit_price'],$target,0,$toNote!==''?$toNote:null,$mode,(string)$anchor['preparation_station'],(int)$anchor['unit_price']*$target,(string)($anchor['tax_policy_snapshot']??'disabled'),(int)($anchor['tax_rate_bps_snapshot']??0),$anchor['tax_rate_version_id']??null,$anchor['tax_item_policy_version_id']??null]);
                    $newId=(int)$this->pdo->lastInsertId();
                    if($isBundle){
                        // Store a per-parent-unit copy with its own identity. Original totals remain untouched.
                        $components=$this->pdo->prepare('SELECT component_item_id,item_name_snapshot,quantity,preparation_station_snapshot,component_mode,choice_label_snapshot FROM order_item_bundle_components WHERE order_item_id=? ORDER BY id');
                        $components->execute([$bundleRoot]);$frozen=$components->fetchAll(PDO::FETCH_ASSOC);
                        if(!$frozen)throw new OrderStaffActionException('bundle_origin_unknown','اجزای تاریخی ترکیب مشخص نیست.',409);
                        $copy=$this->pdo->prepare('INSERT INTO order_item_bundle_components(order_item_id,component_item_id,item_name_snapshot,quantity,preparation_station_snapshot,component_mode,choice_label_snapshot) VALUES(?,?,?,?,?,?,?)');
                        foreach($frozen as $c){$per=OrderCatalogService::bundleComponentQuantity((int)$c['quantity'],(int)$rootRow['ordered_quantity'],1);$copy->execute([$newId,$c['component_item_id'],$c['item_name_snapshot'],$per,$c['preparation_station_snapshot'],$c['component_mode'],$c['choice_label_snapshot']]);}
                        $this->pdo->prepare('UPDATE order_items SET bundle_distribution_origin_id=? WHERE id=?')->execute([$bundleRoot,$newId]);
                    }
                    if($displayOrderItemId===0)$displayOrderItemId=$newId;
                }
            }
            if($displayOrderItemId===0)$displayOrderItemId=$orderItemId;
            $this->pdo->prepare('UPDATE orders SET total_amount=(SELECT COALESCE(SUM(line_total),0) FROM order_items WHERE order_id=?),updated_at=NOW() WHERE id=?')->execute([$orderId,$orderId]);
            if($paymentState!==null&&($quantityChanged||($distributionChanged??$modeChanged??false)))$this->settlement->rebaseRemainingDiscountAfterAdjustmentTx($sessionId,$requestId,$actor);
            $this->validateAdjustmentPaymentStateTx($sessionId,$paymentState);

            $delta=$quantityChanged?$toQuantity-$fromQuantity:0;
            if($quantityChanged){
                $inventoryDelta=$delta<0&&$claimedBefore?0:($delta>0&&$claimedBefore
                    ?$this->claimedIncreaseInventoryDeltaTx($orderId,$rows,$fromQuantity,$toQuantity):$delta);
                $inventoryEffect=$delta>0?($inventoryDelta>0?'consume_delta':'preserve_consumption_after_claim')
                    :($claimedBefore?'preserve_consumption_after_claim':'reverse_unprepared');
            }else{$inventoryDelta=0;$inventoryEffect='none';}
            $ackStatus=$claimedBefore&&$prepRelevant?'pending':'not_required';$changes=($quantityChanged?1:0)+($distributionChanged?1:0)+($noteChanged?1:0);$kind=$changes>1?'combined':($quantityChanged?'quantity':($distributionChanged?'fulfillment':'note'));
            $fromMode=(string)($anchor['fulfillment_mode']??'dine_in');$toMode=$fromMode;
            if($distributionChanged){$dDine=$toDine-$fromDine;$dTake=$toTake-$fromTake;if($dDine<0&&$dTake>0){$fromMode='dine_in';$toMode='takeaway';}elseif($dTake<0&&$dDine>0){$fromMode='takeaway';$toMode='dine_in';}elseif($toTake>0&&$fromTake===0){$fromMode='dine_in';$toMode='takeaway';}elseif($toDine>0&&$fromDine===0){$fromMode='takeaway';$toMode='dine_in';}}
            $insertAdjustment=$this->pdo->prepare('INSERT INTO order_item_adjustments(request_id,order_id,order_item_id,area_key,adjustment_kind,from_quantity,to_quantity,delta_quantity,from_fulfillment_mode,to_fulfillment_mode,from_dine_in_quantity,to_dine_in_quantity,from_takeaway_quantity,to_takeaway_quantity,from_item_note,to_item_note,reason,preparation_claimed_before,preparation_ack_status,inventory_quantity_delta,inventory_effect,actor_user_id) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)');
            $insertAdjustment->execute([$requestId,$orderId,$orderItemId,$area,$kind,$fromQuantity,$toQuantity,$quantityChanged?$delta:null,$fromMode,$toMode,$fromDine,$toDine,$fromTake,$toTake,$fromNote!==''?$fromNote:null,$toNote!==''?$toNote:null,$reason,$claimedBefore?1:0,$ackStatus,$inventoryDelta,$inventoryEffect,$actorId]);
            $adjustmentId=(int)$this->pdo->lastInsertId();
            $this->recordSecondaryPreparationAcksTx($adjustmentId,$prep['claimed'],$area);
            foreach($prep['claimed'] as $claimedArea)$this->preparation->refreshClaimSignatureTx($orderId,$claimedArea);
            $inventoryEventId=$quantityChanged?$this->inventoryOrders->enqueueQuantityAdjustedTx($orderId,$isBundle?$bundleRoot:$orderItemId,$fromQuantity,$toQuantity,$inventoryDelta,$actorId,$requestId):null;
            $printJob=null;if($prepRelevant&&$this->preparationAutoPrintEnabled()){$printJob=$this->printing->enqueueOrderAdjustmentTx($adjustmentId,$actorId);if(is_array($printJob)&&!empty($printJob['job_id']))$this->pdo->prepare('UPDATE order_item_adjustments SET correction_print_job_id=? WHERE id=?')->execute([(int)$printJob['job_id'],$adjustmentId]);}
            $this->audit($kind==='quantity'?'order.item_quantity_adjusted':'order.item_preparation_adjusted',$orderId,$actor,[
                'adjustment_id'=>$adjustmentId,'adjustment_kind'=>$kind,'order_item_id'=>$orderItemId,'display_order_item_id'=>$displayOrderItemId,'item_name'=>(string)$anchor['item_name'],'table_id'=>(int)$anchor['table_id'],'session_id'=>$sessionId,
                'from_quantity'=>$fromQuantity,'to_quantity'=>$toQuantity,'delta_quantity'=>$quantityChanged?$delta:null,'from_fulfillment_quantities'=>['dine_in'=>$fromDine,'takeaway'=>$fromTake],'to_fulfillment_quantities'=>['dine_in'=>$toDine,'takeaway'=>$toTake],'item_note_changed'=>$noteChanged,
                'preparation_area'=>$area,'preparation_claimed_before'=>$claimedBefore,'preparation_ack_status'=>$ackStatus,'inventory_quantity_delta'=>$inventoryDelta,'inventory_effect'=>$inventoryEffect,'inventory_event_id'=>$inventoryEventId,'correction_print_job_id'=>(int)($printJob['job_id']??0),'correction_print_status'=>(string)($printJob['status']??''),'request_id'=>$requestId,'reason'=>$reason,
            ]);
            $fresh=$this->pdo->prepare('SELECT * FROM order_item_adjustments WHERE id=?');$fresh->execute([$adjustmentId]);$adjustment=$fresh->fetch(PDO::FETCH_ASSOC);
            if($ownsTransaction)$this->pdo->commit();return $this->adjustmentResult(is_array($adjustment)?$adjustment:[],false)+['display_order_item_id'=>$displayOrderItemId,'inventory_event_id'=>$inventoryEventId,'correction_print_status'=>(string)($printJob['status']??'')];
        }catch(Throwable $e){if($ownsTransaction&&$this->pdo->inTransaction())$this->pdo->rollBack();throw $e;}
    }

    private function adjustSingleItem(array $data,array $user): array
    {
        $ownsTransaction=!$this->pdo->inTransaction();if($ownsTransaction)$this->pdo->beginTransaction();
        try{
            $actor=$this->actor($user);$actorId=(int)$actor['id'];
            $orderItemId=(int)($data['order_item_id']??0);$toQuantity=(int)($data['quantity']??-1);$requestId=$this->requestId((string)($data['request_id']??''));
            $reason=self::cutText(trim((string)($data['reason']??'')),250);if($reason==='')$reason='اصلاح سفارش توسط اپراتور';
            if($orderItemId<1||$toQuantity<0||$toQuantity>99)throw new OrderStaffActionException('invalid_quantity_adjustment','تعداد جدید باید بین صفر تا ۹۹ باشد.',422);
            $requestedMode=array_key_exists('fulfillment_mode',$data)?trim((string)$data['fulfillment_mode']):null;
            if($requestedMode!==null&&!in_array($requestedMode,['dine_in','takeaway'],true))throw new OrderStaffActionException('invalid_fulfillment_mode','نحوه سرو انتخاب‌شده معتبر نیست.',422);
            $noteProvided=array_key_exists('item_note',$data);$requestedNote=$noteProvided?self::cutText(trim((string)$data['item_note']),500):null;

            $existing=$this->pdo->prepare('SELECT * FROM order_item_adjustments WHERE request_id=? FOR UPDATE');$existing->execute([$requestId]);$done=$existing->fetch(PDO::FETCH_ASSOC);
            if(is_array($done)){
                if(!empty($done['parent_adjustment_id']))throw new OrderStaffActionException('request_id_conflict','شناسه اصلاح معتبر نیست.',409);
                $conflict=(int)$done['order_item_id']!==$orderItemId||(int)$done['to_quantity']!==$toQuantity;
                if($requestedMode!==null&&$done['to_fulfillment_mode']!==null&&(string)$done['to_fulfillment_mode']!==$requestedMode)$conflict=true;
                if($noteProvided&&array_key_exists('to_item_note',$done)&&trim((string)($done['to_item_note']??''))!==$requestedNote)$conflict=true;
                if($conflict)throw new OrderStaffActionException('request_id_conflict','این شناسه قبلاً برای اصلاح دیگری استفاده شده است.',409);
                if($ownsTransaction)$this->pdo->commit();return $this->adjustmentResult($done,true);
            }

            $stmt=$this->pdo->prepare("SELECT oi.id order_item_id,oi.order_id,oi.item_id,oi.item_name,oi.quantity,oi.ordered_quantity,oi.bundle_distribution_origin_id,oi.unit_price,oi.item_note,oi.fulfillment_mode,oi.preparation_station,o.status order_status,o.session_id,o.table_id,s.status session_status,s.live_table_guard
                FROM order_items oi JOIN orders o ON o.id=oi.order_id LEFT JOIN table_sessions s ON s.id=o.session_id WHERE oi.id=? FOR UPDATE");
            $stmt->execute([$orderItemId]);$row=$stmt->fetch(PDO::FETCH_ASSOC);
            if(!is_array($row))throw new OrderStaffActionException('order_item_not_found','قلم سفارش پیدا نشد.',404);
            if((string)$row['order_status']!=='accounted')throw new OrderStaffActionException('order_not_adjustable','فقط قلم سفارش ثبت‌شده در حساب باز قابل اصلاح است.',409);
            $sessionId=(int)($row['session_id']??0);if($sessionId<1||(string)($row['session_status']??'')!=='active'||empty($row['live_table_guard']))throw new OrderStaffActionException('session_closed','این حساب دیگر به میز فعال متصل نیست و تغییر سفارش روی آن مجاز نیست.',409);
            $paymentState=$this->adjustmentPaymentStateTx($sessionId);

            $fromQuantity=(int)$row['quantity'];$fromMode=(string)($row['fulfillment_mode']??'dine_in');$fromNote=trim((string)($row['item_note']??''));
            $this->assertPriceSnapshotIncreaseAllowed($row,$fromQuantity,$toQuantity);
            $toMode=$requestedMode??$fromMode;$toNote=$noteProvided?$requestedNote:$fromNote;
            $paidFloor=$paymentState['paid_quantities'][$orderItemId]??0;
            if($paidFloor>0&&$toMode!==$fromMode)throw new OrderStaffActionException('paid_quantity_floor','جابه‌جایی سهم پرداخت‌شده مجاز نیست.',409);
            if($toQuantity<$paidFloor)$paymentState=$this->refundAdjustmentTx($data,$sessionId,(int)$row['order_id'],$requestId,$reason,$actor,[$orderItemId=>$paidFloor-$toQuantity],$paymentState);
            $quantityChanged=$fromQuantity!==$toQuantity;$modeChanged=$fromMode!==$toMode;$noteChanged=$fromNote!==$toNote;
            if(!$quantityChanged&&!$modeChanged&&!$noteChanged){if($ownsTransaction)$this->pdo->commit();return ['success'=>true,'idempotent'=>true,'no_change'=>true,'order_item_id'=>$orderItemId,'quantity'=>$toQuantity,'fulfillment_mode'=>$toMode,'item_note'=>$toNote];}

            $orderId=(int)$row['order_id'];
            $bundleRoot=(int)($row['bundle_distribution_origin_id']??0);$snapshot=$this->pdo->prepare('SELECT 1 FROM order_item_bundle_components WHERE order_item_id=? LIMIT 1');$snapshot->execute([$orderItemId]);$isBundle=$bundleRoot>0||$snapshot->fetchColumn()!==false;
            if(!$isBundle&&(int)$row['ordered_quantity']===0)$this->assertNoUnknownBundleOriginTx($row);
            if($isBundle&&$bundleRoot<1)$bundleRoot=$orderItemId;
            $historyRows=[$row];$groupFrom=$fromQuantity;$groupTo=$toQuantity;
            if($isBundle){
                $q=$this->pdo->prepare('SELECT * FROM order_items WHERE order_id=? AND (id=? OR bundle_distribution_origin_id=?) ORDER BY id FOR UPDATE');$q->execute([$orderId,$bundleRoot,$bundleRoot]);$historyRows=$q->fetchAll(PDO::FETCH_ASSOC);$groupFrom=array_sum(array_map(static fn(array $v):int=>(int)$v['quantity'],$historyRows));$groupTo=$groupFrom+$toQuantity-$fromQuantity;
                $rootOk=false;foreach($historyRows as $v)if((int)$v['id']===$bundleRoot&&(int)$v['ordered_quantity']>0)$rootOk=true;if(!$rootOk)throw new OrderStaffActionException('bundle_origin_unknown','منشأ تاریخی ترکیب مشخص نیست.',409);
            }
            $prep=$this->adjustmentAreasTx($orderId,$isBundle?$bundleRoot:$orderItemId,(string)$row['preparation_station']);$area=$prep['primary'];$prepRelevant=$area!==null;$claimedBefore=$prep['claimed']!==[];

            $delta=$quantityChanged?$toQuantity-$fromQuantity:0;$lineTotal=(int)$row['unit_price']*$toQuantity;
            $this->pdo->prepare('UPDATE order_items SET quantity=?,line_total=?,fulfillment_mode=?,item_note=? WHERE id=?')->execute([$toQuantity,$lineTotal,$toMode,$toNote!==''?$toNote:null,$orderItemId]);
            $this->pdo->prepare('UPDATE orders SET total_amount=(SELECT COALESCE(SUM(line_total),0) FROM order_items WHERE order_id=?),updated_at=NOW() WHERE id=?')->execute([$orderId,$orderId]);
            if($paymentState!==null&&($quantityChanged||($distributionChanged??$modeChanged??false)))$this->settlement->rebaseRemainingDiscountAfterAdjustmentTx($sessionId,$requestId,$actor);
            $this->validateAdjustmentPaymentStateTx($sessionId,$paymentState);

            if($quantityChanged){
                $inventoryDelta=$delta<0&&$claimedBefore?0:($delta>0&&$claimedBefore
                    ?$this->claimedIncreaseInventoryDeltaTx($orderId,$historyRows,$groupFrom,$groupTo):$delta);
                $inventoryEffect=$delta>0?($inventoryDelta>0?'consume_delta':'preserve_consumption_after_claim')
                    :($claimedBefore?'preserve_consumption_after_claim':'reverse_unprepared');
            }else{$inventoryDelta=0;$inventoryEffect='none';}
            $ackStatus=$claimedBefore&&$prepRelevant?'pending':'not_required';
            $changes=($quantityChanged?1:0)+($modeChanged?1:0)+($noteChanged?1:0);$kind=$changes>1?'combined':($quantityChanged?'quantity':($modeChanged?'fulfillment':'note'));
            $insert=$this->pdo->prepare('INSERT INTO order_item_adjustments(request_id,order_id,order_item_id,area_key,adjustment_kind,from_quantity,to_quantity,delta_quantity,from_fulfillment_mode,to_fulfillment_mode,from_item_note,to_item_note,reason,preparation_claimed_before,preparation_ack_status,inventory_quantity_delta,inventory_effect,actor_user_id) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)');
            $insert->execute([$requestId,$orderId,$orderItemId,$area,$kind,$fromQuantity,$toQuantity,$quantityChanged?$delta:null,$fromMode,$toMode,$fromNote!==''?$fromNote:null,$toNote!==''?$toNote:null,$reason,$claimedBefore?1:0,$ackStatus,$inventoryDelta,$inventoryEffect,$actorId]);
            $adjustmentId=(int)$this->pdo->lastInsertId();
            $this->recordSecondaryPreparationAcksTx($adjustmentId,$prep['claimed'],$area);
            foreach($prep['claimed'] as $claimedArea)$this->preparation->refreshClaimSignatureTx($orderId,$claimedArea);
            $inventoryEventId=$quantityChanged?$this->inventoryOrders->enqueueQuantityAdjustedTx($orderId,$isBundle?$bundleRoot:$orderItemId,$fromQuantity,$toQuantity,$inventoryDelta,$actorId,$requestId):null;
            $printJob=null;if($prepRelevant&&$this->preparationAutoPrintEnabled()){$printJob=$this->printing->enqueueOrderAdjustmentTx($adjustmentId,$actorId);if(is_array($printJob)&&!empty($printJob['job_id']))$this->pdo->prepare('UPDATE order_item_adjustments SET correction_print_job_id=? WHERE id=?')->execute([(int)$printJob['job_id'],$adjustmentId]);}
            $this->audit($kind==='quantity'?'order.item_quantity_adjusted':'order.item_preparation_adjusted',$orderId,$actor,[
                'adjustment_id'=>$adjustmentId,'adjustment_kind'=>$kind,'order_item_id'=>$orderItemId,'item_name'=>(string)$row['item_name'],'table_id'=>(int)$row['table_id'],'session_id'=>$sessionId,
                'from_quantity'=>$fromQuantity,'to_quantity'=>$toQuantity,'delta_quantity'=>$quantityChanged?$delta:null,'ordered_quantity'=>(int)$row['ordered_quantity'],
                'from_fulfillment_mode'=>$fromMode,'to_fulfillment_mode'=>$toMode,'item_note_changed'=>$noteChanged,
                'preparation_area'=>$area,'preparation_claimed_before'=>$claimedBefore,'preparation_ack_status'=>$ackStatus,
                'inventory_quantity_delta'=>$inventoryDelta,'inventory_effect'=>$inventoryEffect,'inventory_event_id'=>$inventoryEventId,'correction_print_job_id'=>(int)($printJob['job_id']??0),'correction_print_status'=>(string)($printJob['status']??''),'request_id'=>$requestId,'reason'=>$reason,
            ]);
            $fresh=$this->pdo->prepare('SELECT * FROM order_item_adjustments WHERE id=?');$fresh->execute([$adjustmentId]);$adjustment=$fresh->fetch(PDO::FETCH_ASSOC);
            if($ownsTransaction)$this->pdo->commit();return $this->adjustmentResult(is_array($adjustment)?$adjustment:[],false)+['inventory_event_id'=>$inventoryEventId,'correction_print_status'=>(string)($printJob['status']??'')];
        }catch(Throwable $e){if($ownsTransaction&&$this->pdo->inTransaction())$this->pdo->rollBack();throw $e;}
    }

    /** Never assign a historical orphan to a recipe merely because price/name match. */
    private function assertNoUnknownBundleOriginTx(array $row): void
    {
        $q=$this->pdo->prepare('SELECT 1 FROM order_items i JOIN order_item_bundle_components c ON c.order_item_id=i.id WHERE i.order_id=? AND i.item_id <=> ? LIMIT 1');$q->execute([(int)$row['order_id'],$row['item_id']]);
        if($q->fetchColumn()!==false)throw new OrderStaffActionException('bundle_origin_unknown','منشأ ردیف تفکیک‌شده قدیمی مشخص نیست.',409);
    }

    /** Every routed component area is inspected before the mutation. */
    private function adjustmentAreasTx(int $orderId,int $anchorId,string $station): array
    {
        $q=$this->pdo->prepare('SELECT DISTINCT preparation_station_snapshot FROM order_item_bundle_components WHERE order_item_id=? ORDER BY preparation_station_snapshot');$q->execute([$anchorId]);$stations=$q->fetchAll(PDO::FETCH_COLUMN);
        if(!$stations)$stations=[$station];$areas=[];foreach($stations as $v){$area=PreparationService::areaForPreparationStation((string)$v);if($area!==null)$areas[$area]=true;}
        $claimed=[];foreach(array_keys($areas) as $area){$state=$this->preparation->claimStateForAdjustmentTx($orderId,$area);if($state['has_claim']&&!$state['current'])throw new OrderStaffActionException('preparation_state_changed','آماده‌سازی این سفارش تغییر کرده است؛ ابتدا وضعیت بخش آماده‌سازی را بررسی کنید.',409,['area'=>$area]);if($state['has_claim'])$claimed[]=$area;}
        return ['primary'=>$claimed[0]??array_key_first($areas),'claimed'=>$claimed];
    }

    /** Secondary acknowledgements copy the operational display only. The parent
     * remains the sole stock/financial correction; child IDs use existing ACK API. */
    private function recordSecondaryPreparationAcksTx(int $adjustmentId,array $claimed,?string $primary): void
    {
        $sql='INSERT INTO order_item_adjustments(request_id,order_id,order_item_id,area_key,adjustment_kind,from_quantity,to_quantity,delta_quantity,from_fulfillment_mode,to_fulfillment_mode,from_dine_in_quantity,to_dine_in_quantity,from_takeaway_quantity,to_takeaway_quantity,from_item_note,to_item_note,reason,preparation_claimed_before,preparation_ack_status,inventory_quantity_delta,inventory_effect,actor_user_id,parent_adjustment_id) SELECT ?,order_id,order_item_id,?,adjustment_kind,from_quantity,to_quantity,delta_quantity,from_fulfillment_mode,to_fulfillment_mode,from_dine_in_quantity,to_dine_in_quantity,from_takeaway_quantity,to_takeaway_quantity,from_item_note,to_item_note,reason,1,\'pending\',0,\'none\',actor_user_id,id FROM order_item_adjustments WHERE id=? AND parent_adjustment_id IS NULL';
        $insert=$this->pdo->prepare($sql);
        foreach($claimed as $area)if($area!==$primary)$insert->execute(['prep-area:'.hash('sha256',$adjustmentId.':'.$area),$area,$adjustmentId]);
    }

    /** Quote first without writes; post a credit only after an explicit cashier confirmation.
     * Any later validation, preparation or stock failure rolls back the same TX.
     */
    private function refundAdjustmentTx(array $data,int $sessionId,int $orderId,string $requestId,string $reason,array $actor,array $refund,array $before): array
    {
        if($this->settlement===null)throw new OrderStaffActionException('settlement_started','سرویس مالی در دسترس نیست.',409);
        try{
            $this->settlement->assertGrantRefundEligibleTx($sessionId);
            $quote=$this->settlement->refundOrderPaymentsTx($orderId,$sessionId,$requestId,$reason,$actor,$refund,true);
            if(($data['refund_confirmed']??false)!==true||!is_string($data['refund_quote']??null)||!hash_equals($quote['quote'],$data['refund_quote']))
                throw new OrderStaffActionException('refund_confirmation_required','برای کاهش تعداد پرداخت‌شده، مبلغ برگشت را بررسی و تأیید کنید.',409,['amount'=>$quote['refunded_total'],'quote'=>$quote['quote'],'tenders'=>$quote['tenders']]);
            $posted=$this->settlement->refundOrderPaymentsTx($orderId,$sessionId,$requestId,$reason,$actor,$refund,false);
            if(!hash_equals($quote['quote'],$posted['quote']))throw new OrderStaffActionException('refund_quote_changed','سند برگشت تغییر کرده است؛ دوباره بررسی کنید.',409);
            foreach($posted['delta'] as $key=>$value){if($key==='paid_quantities'){foreach($value as $id=>$n){$q=($before[$key][$id]??0)-$n;if($q<0)throw new OrderStaffActionException('refund_quantity_invalid','تعداد برگشت نامعتبر است.',409);if($q===0)unset($before[$key][$id]);else $before[$key][$id]=$q;}}else{$before[$key]-=$value;if($before[$key]<0)throw new OrderStaffActionException('refund_amount_invalid','مبلغ برگشت نامعتبر است.',409);}}
            return $before;
        }catch(SettlementException $e){throw new OrderStaffActionException($e->errorCode,$e->getMessage(),$e->httpStatus,$e->details);}
    }

    /** Existing receipts are immutable; credited quantities are netted before correction. */
    private function adjustmentPaymentStateTx(int $sessionId): ?array
    {
        // The actor lookup can establish a REPEATABLE READ snapshot before the
        // session lock is acquired. Never use that stale snapshot to decide
        // that there are no payments and bypass the paid-quantity floor.
        $q=$this->pdo->prepare("SELECT 1 FROM settlement_records sr LEFT JOIN settlement_records rv ON rv.reverses_settlement_id=sr.id AND rv.status='reversal' WHERE sr.session_id=? AND sr.status='completed' AND rv.id IS NULL LIMIT 1 FOR UPDATE");
        $q->execute([$sessionId]);if($q->fetchColumn()===false)return null;
        if($this->settlement===null)throw new OrderStaffActionException('settlement_started','بررسی مالی اصلاح سفارش در دسترس نیست.',409);
        try{return $this->settlement->orderAdjustmentStateTx($sessionId);}
        catch(SettlementException $e){throw new OrderStaffActionException($e->errorCode,$e->getMessage(),$e->httpStatus,$e->details);}
    }

    private function validateAdjustmentPaymentStateTx(int $sessionId,?array $before): void
    {
        if($before===null)return;
        try{$after=$this->settlement->orderAdjustmentStateTx($sessionId);}
        catch(SettlementException $e){throw new OrderStaffActionException($e->errorCode,$e->getMessage(),$e->httpStatus,$e->details);}
        if($before!==$after)throw new OrderStaffActionException('paid_allocation_changed','اصلاح نباید پرداخت‌های قبلی را تغییر دهد.',409);
    }

    /**
     * Validate a historical stock delta during cancellation. Keep the legacy
     * SELECT contract unchanged; fetch the claim flag only for the new case of a
     * positive customer increase already covered by previously consumed stock.
     */
    private function assertAdjustmentInventoryHistoryTx(array $adjustment): void
    {
        $from=(int)$adjustment['from_quantity'];$to=(int)$adjustment['to_quantity'];
        $delta=$to-$from;$stockDelta=(int)$adjustment['inventory_quantity_delta'];
        $invalid=$from<0||$to<0||($delta>=0&&($stockDelta<0||$stockDelta>$delta))
            ||($delta<0&&$stockDelta!==0&&$stockDelta!==$delta);
        if(!$invalid&&$delta>0&&$stockDelta<$delta){
            $stmt=$this->pdo->prepare('SELECT preparation_claimed_before FROM order_item_adjustments WHERE id=? FOR UPDATE');
            $stmt->execute([(int)$adjustment['id']]);
            $invalid=(int)$stmt->fetchColumn()!==1;
        }
        if($invalid)throw new OrderStaffActionException('inventory_quantity_history_incomplete',
            'تغییرات تاریخی موجودی با اصلاحات سفارش همخوانی ندارد؛ لغو متوقف شد.',409);
    }

    /**
     * Claimed/prepared decreases deliberately retain their original ingredient
     * consumption. A later increase must consume only the amount ABOVE that
     * already accounted-for stock, not the entire customer quantity delta.
     *
     * The caller owns an order-item row lock and an open transaction. Query all
     * adjustments under the same transaction to detect incomplete history.
     * Rows are a single item, or the existing fulfillment-distribution group.
     * Never select a fresh/guessed recipe anchor if multiple ORIGINAL snapshots
     * might be different: block that ambiguous increase instead.
     *
     * @param list<array<string,mixed>> $rows
     */
    private function claimedIncreaseInventoryDeltaTx(int $orderId,array $rows,int $fromQuantity,int $toQuantity): int
    {
        if(!$this->pdo->inTransaction())throw new \LogicException('Claimed inventory delta requires an open transaction.');
        if($orderId<1||$fromQuantity<0||$toQuantity<=$fromQuantity||$rows===[])
            throw new OrderStaffActionException('inventory_quantity_history_invalid','مبنای اصلاح موجودی معتبر نیست.',409);
        $original=0;$originalAnchors=0;$ids=[];
        foreach($rows as $row){
            $id=(int)($row['id']??$row['order_item_id']??0);$ordered=(int)($row['ordered_quantity']??-1);
            if($id<1||$ordered<0||isset($ids[$id]))
                throw new OrderStaffActionException('inventory_quantity_history_incomplete','تاریخچه ردیف‌های سفارش معتبر نیست.',409);
            $ids[$id]=true;$original+=$ordered;if($ordered>0)$originalAnchors++;
        }
        $placeholders=implode(',',array_fill(0,count($ids),'?'));
        $stmt=$this->pdo->prepare('SELECT id,order_item_id,from_quantity,to_quantity,inventory_quantity_delta FROM order_item_adjustments '
            .'WHERE order_id=? AND parent_adjustment_id IS NULL AND order_item_id IN ('.$placeholders.') ORDER BY id FOR UPDATE');
        $stmt->execute(array_merge([$orderId],array_keys($ids)));
        $effective=$original;$logical=$original;
        foreach($stmt->fetchAll(PDO::FETCH_ASSOC)?:[] as $adjustment){
            $from=(int)$adjustment['from_quantity'];$to=(int)$adjustment['to_quantity'];
            $stock=(int)$adjustment['inventory_quantity_delta'];$delta=$to-$from;
            if($from<0||$to<0||($delta>=0&&($stock<0||$stock>$delta))
                ||($delta<0&&$stock!==0&&$stock!==$delta))
                throw new OrderStaffActionException('inventory_quantity_history_incomplete','تاریخچه اصلاح مصرف مواد معتبر نیست.',409);
            $effective+=$stock;$logical+=$delta;
        }
        if($logical!==$fromQuantity||$effective<$fromQuantity)
            throw new OrderStaffActionException('inventory_quantity_history_incomplete','تعداد سفارش و مصرف خالص با تاریخچه همخوانی ندارد.',409);
        $needed=max(0,$toQuantity-$effective);
        if($needed>0&&$originalAnchors>1)
            throw new OrderStaffActionException('inventory_bundle_anchor_ambiguous',
                'چند تصویر مستقل رسیپی برای این کالا وجود دارد؛ افزایش مصرف نیازمند تطبیق جداگانه است.',409);
        return $needed;
    }

    public function reprintPreparation(array $data,array $user): array
    {
        $ownsTransaction=!$this->pdo->inTransaction();if($ownsTransaction)$this->pdo->beginTransaction();
        try{
            $actor=$this->actor($user);$actorId=(int)$actor['id'];$requestId=trim((string)($data['request_id']??''));
            $scope=$data['scope']??'round';
            if($scope==='all'){
                $sessionRaw=$data['session_id']??null;$tableRaw=$data['table_id']??null;
                $sessionId=is_int($sessionRaw)||is_string($sessionRaw)?filter_var($sessionRaw,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]):false;
                $tableId=is_int($tableRaw)||is_string($tableRaw)?filter_var($tableRaw,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]):false;
                if($sessionId===false||$tableId===false||array_key_exists('order_id',$data))
                    throw new OrderStaffActionException('invalid_session','حساب باز معتبر نیست.',422);
                // Match the table -> session -> orders lock order used by order and move mutations.
                $table=$this->pdo->prepare('SELECT id FROM cafe_tables WHERE id=? FOR UPDATE');
                $table->execute([$tableId]);
                if($table->fetchColumn()===false)throw new OrderStaffActionException('table_missing','میز سفارش پیدا نشد.',409);
                // The print owner checks the exact active session and creates ONE job.
                // It also writes the session-level print audit; do not emit a fake order audit.
                $job=$this->printing->enqueueAccountPreparationReprintTx($sessionId,$tableId,$actorId,$requestId);
                if($ownsTransaction)$this->pdo->commit();return ['success'=>true]+$job;
            }
            if($scope!=='round')throw new OrderStaffActionException('invalid_scope','نوع چاپ مجدد معتبر نیست.',422);
            $orderId=(int)($data['order_id']??0);
            if($orderId<1)throw new OrderStaffActionException('invalid_order','سفارش معتبر نیست.',422);
            $stmt=$this->pdo->prepare("SELECT o.id,o.status,o.table_id,o.session_id,s.status session_status FROM orders o LEFT JOIN table_sessions s ON s.id=o.session_id WHERE o.id=? FOR UPDATE");
            $stmt->execute([$orderId]);$order=$stmt->fetch(PDO::FETCH_ASSOC);
            if(!is_array($order))throw new OrderStaffActionException('not_found','سفارش پیدا نشد.',404);
            if((string)$order['status']!=='accounted')throw new OrderStaffActionException('reprint_closed','فقط سفارش ثبت‌شده در حساب باز قابل چاپ مجدد است.',409);
            if((int)($order['session_id']??0)<1||(string)($order['session_status']??'')!=='active')throw new OrderStaffActionException('session_closed','حساب این میز دیگر باز نیست.',409);
            $job=$this->printing->enqueueOrderReprintTx($orderId,$actorId,$requestId);
            $this->audit('order.preparation_reprint_requested',$orderId,$actor,['table_id'=>(int)$order['table_id'],'session_id'=>(int)$order['session_id'],'print_job_id'=>(int)($job['job_id']??0),'print_status'=>(string)($job['status']??''),'request_id'=>$requestId]);
            if($ownsTransaction)$this->pdo->commit();return ['success'=>true]+$job;
        }catch(Throwable $e){if($ownsTransaction&&$this->pdo->inTransaction())$this->pdo->rollBack();throw $e;}
    }

    private function adjustmentResult(array $row,bool $idempotent): array
    {
        return [
            'success'=>true,'idempotent'=>$idempotent,'adjustment_id'=>(int)($row['id']??0),'adjustment_kind'=>(string)($row['adjustment_kind']??'quantity'),'order_id'=>(int)($row['order_id']??0),'order_item_id'=>(int)($row['order_item_id']??0),
            'from_quantity'=>(int)($row['from_quantity']??0),'to_quantity'=>(int)($row['to_quantity']??0),'delta_quantity'=>$row['delta_quantity']===null?0:(int)$row['delta_quantity'],
            'from_fulfillment_mode'=>(string)($row['from_fulfillment_mode']??''),'to_fulfillment_mode'=>(string)($row['to_fulfillment_mode']??''),
            'from_fulfillment_quantities'=>['dine_in'=>(int)($row['from_dine_in_quantity']??0),'takeaway'=>(int)($row['from_takeaway_quantity']??0)],
            'to_fulfillment_quantities'=>['dine_in'=>(int)($row['to_dine_in_quantity']??0),'takeaway'=>(int)($row['to_takeaway_quantity']??0)],
            'item_note_changed'=>(string)($row['from_item_note']??'')!==(string)($row['to_item_note']??''),
            'preparation_area'=>$row['area_key']??null,'preparation_ack_required'=>(string)($row['preparation_ack_status']??'')==='pending',
            'inventory_quantity_delta'=>(int)($row['inventory_quantity_delta']??0),'inventory_effect'=>(string)($row['inventory_effect']??'none'),
            'correction_print_job_id'=>(int)($row['correction_print_job_id']??0),'reason'=>(string)($row['reason']??''),
        ];
    }

    private function assertPriceSnapshotIncreaseAllowed(array $row,int $fromQuantity,int $toQuantity): void
    {
        if($toQuantity<=$fromQuantity)return;
        $itemId=(int)($row['item_id']??0);
        if($itemId<1)return;
        $recordedPrice=(int)($row['unit_price']??0);
        $stmt=$this->pdo->prepare('SELECT price FROM items WHERE id=? LIMIT 1');
        $stmt->execute([$itemId]);$current=$stmt->fetchColumn();
        if($current===false||$current===null)return;
        $currentPrice=(int)$current;
        if($currentPrice===$recordedPrice)return;
        throw new OrderStaffActionException(
            'price_segment_required',
            'قیمت این قلم بعد از ثبت تغییر کرده است. تعداد قبلی با قیمت زمان ثبت حفظ می‌شود؛ برای افزایش، مقدار تازه را از «افزودن سفارش» با قیمت فعلی ثبت کنید.',
            409,
            ['item_id'=>$itemId,'recorded_price'=>$recordedPrice,'current_price'=>$currentPrice,'from_quantity'=>$fromQuantity,'requested_quantity'=>$toQuantity]
        );
    }

    private function requestId(string $value): string
    {
        $value=trim($value);
        if(!preg_match('/^[A-Za-z0-9][A-Za-z0-9._:-]{7,95}$/',$value))throw new OrderStaffActionException('invalid_request_id','شناسه یکتای اصلاح سفارش معتبر نیست.',422);
        return $value;
    }

    /** @param list<string> $needs */
    private function actorAny(array $user,array $needs): array
    {
        $id=(int)($user['id']??0);$fresh=$id>0?$this->identity->findActiveById($id):null;
        if($fresh===null)throw new OrderStaffActionException('forbidden','حساب کاربری فعال نیست.',403);
        foreach($needs as $cap)if($this->capabilities->has($cap,$fresh))return $fresh;
        throw new OrderStaffActionException('forbidden','دسترسی این بخش برای حساب شما فعال نیست.',403);
    }

    private function actor(array $user): array
    {
        $id=(int)($user['id']??0);$fresh=$id>0?$this->identity->findActiveById($id):null;
        if($fresh===null||!$this->capabilities->has('orders_floor',$fresh))
            throw new OrderStaffActionException('forbidden','دسترسی رسیدگی به سفارش برای این حساب فعال نیست.',403);
        return $fresh;
    }

    private static function cutText(string $value,int $length): string
    {
        if(function_exists('mb_substr'))return mb_substr($value,0,$length,'UTF-8');
        return substr($value,0,$length);
    }

    private function audit(string $action,int $entityId,array $actor,array $details): void
    {
        $json=json_encode($details,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES)?:'{}';
        $this->pdo->prepare('INSERT INTO audit_log(actor_user_id,actor_display_name_snapshot,action,entity_type,entity_id,details_json) VALUES(?,?,?,?,?,?)')
            ->execute([(int)$actor['id'],(string)$actor['display_name'],$action,'order',(string)$entityId,$json]);
    }
}
