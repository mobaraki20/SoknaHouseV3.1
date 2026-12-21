<?php
declare(strict_types=1);

namespace Sokna\Local\Domain\Orders;

use PDO;
use Sokna\Local\Core\Capabilities;
use Sokna\Local\Core\IdentityRepository;
use Sokna\Local\Core\Observability;
use Throwable;

/**
 * Canonical Local owner for moving one live table account to another free table.
 *
 * A move deliberately creates a new live table_session. The source session is
 * closed with ended_reason=moved so the physical-table history remains explicit,
 * while the account's open orders, discount state, active waiter call and draft
 * continue on the destination session.
 */
final class TableChangeService
{
    public function __construct(
        private readonly PDO $pdo,
        private readonly IdentityRepository $identity,
        private readonly Capabilities $capabilities,
        private readonly Observability $observability,
        private readonly OrderStaffActionService $orderActions,
    ) {}


    /**
     * Close an actually empty occupied table without fabricating any sale, tender or invoice.
     * Preserve all history, require an exact session identity and fail closed on financial
     * activity, open draft, pending order or waiter call. A canceled-only history is safe
     * only when no settlement, unresolved preparation work or followup exists.
     * Fully zero-adjusted orders may be cancelled by the canonical order owner
     * in this same transaction; an empty projection alone is never authority.
     */
    public function closeEmpty(array $data,array $user): array
    {
        $actor=$this->actor($user);$actorId=(int)$actor['id'];
        $tableId=(int)($data['table_id']??0);
        $sessionId=(int)($data['expected_session_id']??0);
        $requestId=trim((string)($data['request_id']??''));
        if($tableId<1||$sessionId<1||!preg_match('/^[A-Za-z0-9][A-Za-z0-9._:-]{7,95}$/D',$requestId))
            throw new TableChangeException('invalid_empty_close_request','شناسه میز، حساب یا درخواست بستن معتبر نیست.',422);
        if($this->pdo->inTransaction())
            throw new TableChangeException('transaction_owner_required','بستن حساب خالی باید مستقل و قابل بازگردانی باشد.',409);
        $fetchPrior=function()use($requestId,$actorId,$tableId,$sessionId):?array{
            $q=$this->pdo->prepare("SELECT details_json FROM audit_log WHERE action='table_session.closed_empty' AND entity_type='table_empty_close_request' AND entity_id=? AND actor_user_id=? ORDER BY id DESC LIMIT 1");
            $q->execute([$requestId,$actorId]);$raw=$q->fetchColumn();if($raw===false)return null;
            try{$d=json_decode((string)$raw,true,32,JSON_THROW_ON_ERROR);}catch(Throwable){throw new TableChangeException('empty_close_receipt_invalid','رسید بستن قبلی معتبر نیست؛ درخواست تازه نفرست.',409);}
            if(!is_array($d)||(int)($d['table_id']??0)!==$tableId||(int)($d['session_id']??0)!==$sessionId)
                throw new TableChangeException('request_id_conflict','شناسه درخواست برای میز یا حساب دیگری استفاده شده است.',409);
            return ['success'=>true,'idempotent'=>true,'table_id'=>$tableId,'session_id'=>$sessionId,'closed'=>true];
        };
        $prior=$fetchPrior();if($prior!==null)return $prior;
        $this->pdo->beginTransaction();
        try{
            $q=$this->pdo->prepare('SELECT id FROM cafe_tables WHERE id=? AND active=1 FOR UPDATE');$q->execute([$tableId]);
            if($q->fetchColumn()===false)throw new TableChangeException('table_unavailable','این میز فعال نیست.',404);
            $q=$this->pdo->prepare("SELECT id FROM table_sessions WHERE table_id=? AND status IN('active','pending') AND live_table_guard IS NOT NULL ORDER BY id DESC LIMIT 1 FOR UPDATE");
            $q->execute([$tableId]);
            $live=$q->fetchColumn();
            if($live===false||(int)$live!==$sessionId)
                throw new TableChangeException('session_changed','حساب میز تغییر کرده است؛ دوباره تازه‌سازی کن.',409);
            $zeroOrders=$this->zeroAdjustedOrdersTx($sessionId,$tableId);
            $guards=[
                ["SELECT id FROM table_drafts WHERE table_id=? AND state='active' LIMIT 1 FOR UPDATE",[$tableId],'empty_close_draft_active','روی این میز سفارش موقت ثبت شده است.'],
                ["SELECT id FROM settlement_records WHERE session_id=? LIMIT 1 FOR UPDATE",[$sessionId],'empty_close_financial_history','این حساب سابقه مالی دارد؛ بستن بدون رسید مجاز نیست.'],
                ["SELECT id FROM settlement_followup_events WHERE session_id=? LIMIT 1 FOR UPDATE",[$sessionId],'empty_close_finance_followup','برای این حساب عملیات مالی نیازمند پیگیری ثبت شده است.'],
                ["SELECT id FROM remaining_account_discount_grants WHERE session_id=? LIMIT 1 FOR UPDATE",[$sessionId],'empty_close_financial_history','این حساب سابقه تخفیف مالی دارد؛ بستن بدون رسید مجاز نیست.'],
                ["SELECT id FROM waiter_calls WHERE table_id=? AND status IN('new','accepted') LIMIT 1 FOR UPDATE",[$tableId],'empty_close_waiter_active','ابتدا درخواست فعال گارسون را تعیین تکلیف کن.'],
                ["SELECT c.order_id FROM order_preparation_claims c JOIN orders o ON o.id=c.order_id LEFT JOIN whole_order_cancellations w ON w.order_id=o.id WHERE o.session_id=? AND w.order_id IS NULL LIMIT 1 FOR UPDATE",[$sessionId],'empty_close_preparation_history','برای این حساب سابقه آماده‌سازی وجود دارد؛ ابتدا بررسی کن.'],
            ];
            foreach($guards as [$sql,$params,$code,$message]){
                $q=$this->pdo->prepare($sql);$q->execute($params);
                if($q->fetchColumn()!==false)throw new TableChangeException($code,$message,409);
            }
            foreach($zeroOrders as $orderId){
                // Use the existing owner, including its stock reconciliation,
                // immutable cancellation ledger and preparation print handling.
                // Any failure rolls back every cancellation and the table close.
                $result=$this->orderActions->cancelWholeOrder([
                    'order_id'=>$orderId,
                    'request_id'=>'empty-close:'.hash('sha256',$actorId.':'.$requestId.':'.$orderId),
                    'reason'=>'بستن حساب خالی پس از صفر شدن تمام اقلام با اصلاح ثبت‌شده',
                ],$actor);
                if(($result['success']??false)!==true||($result['status']??'')!=='cancelled')
                    throw new TableChangeException('empty_close_order_exists','لغو سفارش صفرشده تأیید نشد.',409);
            }
            $q=$this->pdo->prepare("UPDATE table_sessions SET status='closed',live_table_guard=NULL,ended_at=NOW(),ended_reason='empty_closed',closed_by_user_id=? WHERE id=? AND table_id=? AND status IN('active','pending') AND live_table_guard IS NOT NULL");
            $q->execute([$actorId,$sessionId,$tableId]);
            if($q->rowCount()!==1)throw new TableChangeException('session_changed','حساب هم‌زمان تغییر کرده است.',409);
            $receipt=json_encode(['table_id'=>$tableId,'session_id'=>$sessionId,'request_id'=>$requestId,'zero_adjusted_cancelled_order_ids'=>$zeroOrders],JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);
            $q=$this->pdo->prepare("INSERT INTO audit_log(actor_user_id,actor_display_name_snapshot,action,entity_type,entity_id,details_json) VALUES(?,?,?,?,?,?)");
            $q->execute([$actorId,(string)$actor['display_name'],'table_session.closed_empty','table_empty_close_request',$requestId,$receipt]);
            $this->pdo->commit();
            return ['success'=>true,'idempotent'=>false,'table_id'=>$tableId,'session_id'=>$sessionId,'closed'=>true];
        }catch(Throwable $error){if($this->pdo->inTransaction())$this->pdo->rollBack();throw $error;}
    }

    /** Lock and classify noncancelled orders before any writes. Only complete,
     * auditable zero-quantity histories qualify; never infer empty from money.
     * The canonical cancellation owner validates stock and grouped history.
     */
    private function zeroAdjustedOrdersTx(int $sessionId,int $tableId): array
    {
        $blocked=static function(): never {
            throw new TableChangeException('empty_close_order_exists','این حساب هنوز سفارش دارد؛ از مسیر تسویه یا لغو سفارش استفاده کن.',409);
        };
        $q=$this->pdo->prepare("SELECT id,table_id,status,order_context,accounting_origin,total_amount FROM orders WHERE session_id=? ORDER BY id FOR UPDATE");
        $q->execute([$sessionId]);$orders=$q->fetchAll(PDO::FETCH_ASSOC)?:[];$eligible=[];
        foreach($orders as $order){
            if((string)$order['status']==='cancelled')continue;
            if((string)$order['status']!=='accounted'||(int)$order['table_id']!==$tableId||
               (string)$order['order_context']!=='table_service'||(string)$order['accounting_origin']!=='regular'||(int)$order['total_amount']!==0)$blocked();
            $id=(int)$order['id'];
            $q=$this->pdo->prepare('SELECT id,quantity,ordered_quantity,line_total FROM order_items WHERE order_id=? ORDER BY id FOR UPDATE');
            $q->execute([$id]);$lines=$q->fetchAll(PDO::FETCH_ASSOC)?:[];
            if($lines===[])$blocked();
            $original=0;$ids=[];
            foreach($lines as $line){
                if((int)$line['quantity']!==0||(int)$line['line_total']!==0)$blocked();
                $original+=(int)$line['ordered_quantity'];$ids[(int)$line['id']]=true;
            }
            if($original<=0)$blocked();
            $q=$this->pdo->prepare('SELECT order_item_id,from_quantity,to_quantity,delta_quantity,parent_adjustment_id,preparation_claimed_before,preparation_ack_status FROM order_item_adjustments WHERE order_id=? ORDER BY id FOR UPDATE');
            $q->execute([$id]);$changes=0;$reduced=false;
            foreach($q->fetchAll(PDO::FETCH_ASSOC)?:[] as $adjustment){
                if(!isset($ids[(int)$adjustment['order_item_id']])||
                   (int)$adjustment['preparation_claimed_before']!==0||
                   (string)$adjustment['preparation_ack_status']!=='not_required')
                    throw new TableChangeException('empty_close_preparation_history','برای این حساب سابقه آماده‌سازی وجود دارد؛ ابتدا بررسی کن.',409);
                if($adjustment['parent_adjustment_id']!==null)$blocked();
                $delta=(int)$adjustment['to_quantity']-(int)$adjustment['from_quantity'];
                if(($delta!==0&&($adjustment['delta_quantity']===null||(int)$adjustment['delta_quantity']!==$delta))||
                   ($delta===0&&$adjustment['delta_quantity']!==null))$blocked();
                $changes+=$delta;$reduced=$reduced||$delta<0;
            }
            if(!$reduced||$original+$changes!==0)$blocked();
            // The empty-close action is not consent to cancel a possibly
            // dispatched preparation slip. Unclaimed jobs may be cancelled
            // by the canonical owner, never deleted here.
            $q=$this->pdo->prepare("SELECT id FROM print_jobs WHERE entity_id=? AND entity_type IN ('order','order_reprint') AND job_type IN ('preparation','preparation_reprint') AND status NOT IN ('pending','blocked','cancelled') LIMIT 1 FOR UPDATE");
            $q->execute([(string)$id]);
            if($q->fetchColumn()!==false)throw new TableChangeException('empty_close_preparation_history','برای این حساب چاپ آماده‌سازی نیازمند بررسی وجود دارد.',409);
            $eligible[]=$id;
        }
        return $eligible;
    }

    public function move(array $data,array $user): array
    {
        $actor=$this->actor($user);$actorId=(int)$actor['id'];
        $sourceTableId=(int)($data['table_id']??0);
        $targetTableId=(int)($data['target_table_id']??0);
        $expectedSessionId=(int)($data['expected_session_id']??0);
        $expectedDraftId=(int)($data['expected_draft_id']??0);
        $expectedDraftVersion=(int)($data['expected_draft_version']??0);
        $requestId=$this->requestId((string)($data['request_id']??''));

        if($sourceTableId<1||$targetTableId<1||$sourceTableId===$targetTableId)
            throw new TableChangeException('invalid_table_move','میز مبدأ و مقصد را درست انتخاب کن.',422);
        // A saved draft can occupy a table without opening a financial session.
        // Its immutable id + optimistic version are required in that case.
        if($expectedSessionId<0||($expectedSessionId===0&&($expectedDraftId<1||$expectedDraftVersion<1)))
            throw new TableChangeException('expected_draft_required','ثبت موقت یا حساب میز تغییر کرده است؛ دوباره تازه‌سازی کن.',409);

        $prior=$this->idempotentResult($requestId,$actorId,$sourceTableId,$targetTableId,$expectedSessionId,false,$expectedDraftId);
        if($prior!==null)return $prior;

        $ownsTransaction=!$this->pdo->inTransaction();if($ownsTransaction)$this->pdo->beginTransaction();
        try{
            // Lock physical tables in deterministic order to avoid source/target deadlocks.
            $lockIds=[$sourceTableId,$targetTableId];sort($lockIds,SORT_NUMERIC);
            $tableStmt=$this->pdo->prepare('SELECT id,name,table_number FROM cafe_tables WHERE id IN(?,?) AND active=1 ORDER BY id FOR UPDATE');
            $tableStmt->execute($lockIds);$tables=[];
            foreach($tableStmt->fetchAll(PDO::FETCH_ASSOC) as $row)$tables[(int)$row['id']]=$row;
            $source=$tables[$sourceTableId]??null;$target=$tables[$targetTableId]??null;
            if(!is_array($source))throw new TableChangeException('source_table_missing','میز مبدأ فعال پیدا نشد.',404);
            if(!is_array($target))throw new TableChangeException('target_table_missing','میز مقصد فعال پیدا نشد.',404);

            // Lock the source account even for a draft-only table, so the check
            // does not silently promote or overwrite an account created elsewhere.
            $sessionStmt=$this->pdo->prepare("SELECT * FROM table_sessions WHERE table_id=? AND status IN('active','pending') AND live_table_guard IS NOT NULL ORDER BY id DESC LIMIT 1 FOR UPDATE");
            $sessionStmt->execute([$sourceTableId]);$session=$sessionStmt->fetch(PDO::FETCH_ASSOC);
            if(($expectedSessionId>0&&(!is_array($session)||(int)$session['id']!==$expectedSessionId))||
               ($expectedSessionId===0&&is_array($session))){
                $prior=$this->idempotentResult($requestId,$actorId,$sourceTableId,$targetTableId,$expectedSessionId,true,$expectedDraftId);
                if($prior!==null){if($ownsTransaction)$this->pdo->commit();return $prior;}
                throw new TableChangeException('session_changed','حساب میز هم‌زمان تغییر کرده است؛ صفحه را تازه کن.',409,['expected_session_id'=>$expectedSessionId]);
            }

            $targetSession=$this->pdo->prepare("SELECT id,status FROM table_sessions WHERE table_id=? AND status IN('active','pending') AND live_table_guard IS NOT NULL ORDER BY id DESC LIMIT 1 FOR UPDATE");
            $targetSession->execute([$targetTableId]);$occupied=$targetSession->fetch(PDO::FETCH_ASSOC);
            if(is_array($occupied))throw new TableChangeException('target_occupied','میز مقصد الان حساب باز دارد.',409,['target_session_id'=>(int)$occupied['id']]);

            // Drafts are Local-owned live state. A destination with a draft is not truly free.
            $draftStmt=$this->pdo->prepare("SELECT * FROM table_drafts WHERE table_id IN(?,?) AND state='active' ORDER BY table_id,id FOR UPDATE");
            $draftStmt->execute($lockIds);$sourceDraft=null;$targetDraft=null;
            foreach($draftStmt->fetchAll(PDO::FETCH_ASSOC) as $draft){
                if((int)$draft['table_id']===$sourceTableId)$sourceDraft=$draft;
                if((int)$draft['table_id']===$targetTableId)$targetDraft=$draft;
            }
            if(is_array($targetDraft))throw new TableChangeException('target_draft_active','روی میز مقصد یک سفارش در حال ثبت وجود دارد.',409,['draft_id'=>(int)$targetDraft['id']]);
            if($expectedDraftId>0&&(!is_array($sourceDraft)||(int)$sourceDraft['id']!==$expectedDraftId||($expectedDraftVersion>0&&(int)$sourceDraft['version']!==$expectedDraftVersion)))
                throw new TableChangeException('draft_changed','ثبت موقت میز هم‌زمان تغییر کرده است؛ انتقال انجام نشد.',409);
            if($expectedSessionId===0&&!is_array($sourceDraft))
                throw new TableChangeException('draft_missing','ثبت موقت این میز دیگر وجود ندارد؛ وضعیت میزها را تازه کن.',409);
            if(is_array($sourceDraft)&&(int)($sourceDraft['expected_session_id']??0)!==$expectedSessionId)
                throw new TableChangeException('draft_session_mismatch','پیش‌نویس میز با حساب فعلی هم‌خوان نیست؛ ابتدا صفحه سفارش را تازه کن.',409,['draft_id'=>(int)$sourceDraft['id'],'draft_session_id'=>(int)($sourceDraft['expected_session_id']??0)]);

            // Lock active waiter calls on both tables. A pre-existing destination call makes
            // the table operationally occupied even when it has no table_session yet.
            $callStmt=$this->pdo->prepare("SELECT id,table_id,session_id,status FROM waiter_calls WHERE table_id IN(?,?) AND status IN('new','accepted') ORDER BY table_id,id FOR UPDATE");
            $callStmt->execute($lockIds);$sourceCallIds=[];
            foreach($callStmt->fetchAll(PDO::FETCH_ASSOC) as $call){
                if((int)$call['table_id']===$targetTableId)
                    throw new TableChangeException('target_waiter_call_active','روی میز مقصد یک فراخوان فعال وجود دارد؛ ابتدا آن را تعیین تکلیف کن.',409,['call_id'=>(int)$call['id']]);
                if((int)$call['table_id']===$sourceTableId)$sourceCallIds[]=(int)$call['id'];
            }

            if($expectedSessionId===0){
                // No table_session, orders or financial ledger may be fabricated
                // merely to move an unsubmitted saved draft.
                if($sourceCallIds!==[])
                    throw new TableChangeException('source_waiter_call_active','فراخوان فعال این میز را ابتدا تعیین تکلیف کن.',409);
                $draftId=(int)$sourceDraft['id'];$nextVersion=(int)$sourceDraft['version']+1;
                $moveDraft=$this->pdo->prepare("UPDATE table_drafts SET table_id=?,active_table_guard=?,version=?,updated_by_user_id=? WHERE id=? AND table_id=? AND state='active' AND version=? AND expected_session_id IS NULL");
                $moveDraft->execute([$targetTableId,$targetTableId,$nextVersion,$actorId,$draftId,$sourceTableId,(int)$sourceDraft['version']]);
                if($moveDraft->rowCount()!==1)
                    throw new TableChangeException('draft_changed','ثبت موقت هم‌زمان تغییر کرده است؛ انتقال متوقف شد.',409);
                $details=[
                    'request_id'=>$requestId,'source_table_id'=>$sourceTableId,'source_table_name'=>(string)$source['name'],
                    'target_table_id'=>$targetTableId,'target_table_name'=>(string)$target['name'],
                    'source_session_id'=>0,'new_session_id'=>0,'session_status'=>'draft_only','started_at'=>'',
                    'source_draft_id'=>$draftId,'moved_draft_id'=>$draftId,'moved_draft_version'=>$nextVersion,
                    'moved_order_count'=>0,'moved_waiter_call_count'=>0,
                ];
                $this->audit($requestId,$actor,$details);
                if($ownsTransaction)$this->pdo->commit();
                $this->observability->logEvent('warning','orders.table_moved',$details+['actor_user_id'=>$actorId]);
                return $this->resultFromDetails($details,false);
            }

            // Any unreversed completed settlement means itemized/partial payment has started.
            // Moving after that point would split one financial account across two sessions.
            $paidStmt=$this->pdo->prepare(
                "SELECT sr.id,sr.invoice_number,sr.destination,sr.settlement_kind FROM settlement_records sr
                 LEFT JOIN settlement_records rv ON rv.reverses_settlement_id=sr.id AND rv.status='reversal'
                 WHERE sr.session_id=? AND sr.status='completed' AND rv.id IS NULL
                 ORDER BY sr.id LIMIT 1 FOR UPDATE"
            );
            $paidStmt->execute([$expectedSessionId]);$paid=$paidStmt->fetch(PDO::FETCH_ASSOC);
            // A partially settled account must keep its ORIGINAL session id and
            // all immutable settlement receipts. The paid branch below changes
            // only the physical table binding; it never closes/recreates finance.
            $preserveFinancialSession=is_array($paid);

            // Accommodation is an external financial state. Only an explicitly resolved
            // failed/voided transfer is safe to leave behind on the historical source session.
            $accStmt=$this->pdo->prepare('SELECT id,status,suspicious_response,resolved_at FROM accommodation_transfers WHERE session_id=? AND resolved_at IS NULL ORDER BY id DESC LIMIT 1 FOR UPDATE');
            $accStmt->execute([$expectedSessionId]);$acc=$accStmt->fetch(PDO::FETCH_ASSOC);
            if(is_array($acc)){
                $resolved=!empty($acc['resolved_at']);$status=(string)$acc['status'];$suspicious=(int)($acc['suspicious_response']??0)===1;
                $safe=$resolved&&!$suspicious&&in_array($status,['failed','voided'],true);
                if(!$safe)throw new TableChangeException('accommodation_transfer_open','این حساب در فرایند انتقال اقامتگاه است؛ ابتدا همان انتقال را تعیین تکلیف کن.',409,['transfer_id'=>(int)$acc['id'],'status'=>$status]);
            }

            // Lock all live/accounted orders that belong to the account before mutation.
            $ordersStmt=$this->pdo->prepare("SELECT id,status FROM orders WHERE session_id=? AND status IN('pending_approval','new','accounted') ORDER BY id FOR UPDATE");
            $ordersStmt->execute([$expectedSessionId]);$orderRows=$ordersStmt->fetchAll(PDO::FETCH_ASSOC);
            // Guest and Staff approval flows bind pending orders to the original
            // table/QR context. Resolve them before moving the live account,
            // otherwise the guest may no longer be able to review/cancel it.
            foreach($orderRows as $orderRow){
                if(in_array((string)($orderRow['status']??''),['pending_approval','new'],true))
                    throw new TableChangeException('pending_order_blocks_move','ابتدا سفارش‌های منتظر تأیید میز را تأیید یا رد کن؛ سپس تغییر میز را انجام بده.',409,['order_id'=>(int)$orderRow['id']]);
            }

            if($preserveFinancialSession){
                // The original account and all issued invoices remain the same.
                // Rotate its guest public token to invalidate a cached QR/session
                // link from the old physical table; do not touch printed snapshots.
                $newToken='S'.bin2hex(random_bytes(24));
                $keep=$this->pdo->prepare("UPDATE table_sessions SET table_id=?,live_table_guard=?,public_token=? WHERE id=? AND table_id=? AND status IN('active','pending') AND live_table_guard=?");
                $keep->execute([$targetTableId,$targetTableId,$newToken,$expectedSessionId,$sourceTableId,$sourceTableId]);
                if($keep->rowCount()!==1)throw new TableChangeException('session_changed','حساب میز هم‌زمان تغییر کرده است؛ انتقال انجام نشد.',409);

                $moveOrders=$this->pdo->prepare("UPDATE orders SET table_id=? WHERE session_id=? AND status IN('pending_approval','new','accounted')");
                $moveOrders->execute([$targetTableId,$expectedSessionId]);
                $movedOrders=$moveOrders->rowCount();
                if($movedOrders!==count($orderRows))throw new TableChangeException('order_set_changed','مجموعه سفارش‌های حساب هم‌زمان تغییر کرد؛ انتقال متوقف شد.',409);

                $movedDraftId=0;
                if(is_array($sourceDraft)){
                    $draftId=(int)$sourceDraft['id'];$nextVersion=(int)$sourceDraft['version']+1;
                    $moveDraft=$this->pdo->prepare("UPDATE table_drafts SET table_id=?,active_table_guard=?,expected_session_id=?,version=?,updated_by_user_id=? WHERE id=? AND state='active' AND table_id=? AND version=?");
                    $moveDraft->execute([$targetTableId,$targetTableId,$expectedSessionId,$nextVersion,$actorId,$draftId,$sourceTableId,(int)$sourceDraft['version']]);
                    if($moveDraft->rowCount()!==1)throw new TableChangeException('draft_changed','پیش‌نویس سفارش هم‌زمان تغییر کرده است.',409);
                    $movedDraftId=$draftId;
                }
                $movedCalls=0;
                if($sourceCallIds!==[]){
                    $moveCalls=$this->pdo->prepare("UPDATE waiter_calls SET table_id=?,session_id=?,active_table_guard=? WHERE table_id=? AND status IN('new','accepted')");
                    $moveCalls->execute([$targetTableId,$expectedSessionId,$targetTableId,$sourceTableId]);
                    $movedCalls=$moveCalls->rowCount();
                    if($movedCalls!==count($sourceCallIds))throw new TableChangeException('waiter_call_changed','فراخوان میز هم‌زمان تغییر کرده است.',409);
                }
                $details=[
                    'request_id'=>$requestId,
                    'source_table_id'=>$sourceTableId,'source_table_name'=>(string)$source['name'],
                    'target_table_id'=>$targetTableId,'target_table_name'=>(string)$target['name'],
                    'source_session_id'=>$expectedSessionId,'new_session_id'=>$expectedSessionId,
                    'financial_session_preserved'=>true,'session_status'=>(string)$session['status'],
                    'started_at'=>(string)$session['started_at'],'moved_order_count'=>$movedOrders,
                    'moved_waiter_call_count'=>$movedCalls,'source_draft_id'=>(int)($sourceDraft['id']??0),
                    'moved_draft_id'=>$movedDraftId,'moved_draft_version'=>is_array($sourceDraft)?(int)$sourceDraft['version']+1:0,
                ];
                $this->audit($requestId,$actor,$details);
                if($ownsTransaction)$this->pdo->commit();
                $this->observability->logEvent('warning','orders.table_moved_financial_session_preserved',[
                    'source_session_id'=>$expectedSessionId,'from_table_id'=>$sourceTableId,'to_table_id'=>$targetTableId,
                    'moved_order_count'=>$movedOrders,'actor_user_id'=>$actorId,
                ]);
                return $this->resultFromDetails($details,false);
            }

            $sourceStatus=(string)$session['status']==='pending'?'pending':'active';
            $close=$this->pdo->prepare("UPDATE table_sessions SET status='closed',live_table_guard=NULL,ended_at=NOW(),ended_reason='moved',closed_by_user_id=? WHERE id=? AND table_id=? AND status IN('active','pending')");
            $close->execute([$actorId,$expectedSessionId,$sourceTableId]);
            if($close->rowCount()!==1)throw new TableChangeException('session_changed','حساب میز هم‌زمان تغییر کرده است؛ انتقال انجام نشد.',409);

            $newToken='S'.bin2hex(random_bytes(24));
            $openedBy=(int)($session['opened_by_user_id']??0);if($openedBy<1)$openedBy=$actorId;
            $insert=$this->pdo->prepare(
                "INSERT INTO table_sessions(public_token,table_id,status,live_table_guard,opened_by_user_id,started_at,
                 business_date,business_shift_key,business_shift_label,business_cutoff_snapshot,
                 discount_type,discount_value,discount_amount,discount_by_user_id,discount_updated_at)
                 VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)"
            );
            $insert->execute([
                $newToken,$targetTableId,$sourceStatus,$targetTableId,$openedBy,(string)$session['started_at'],
                (string)$session['business_date'],(string)$session['business_shift_key'],(string)$session['business_shift_label'],(string)$session['business_cutoff_snapshot'],
                ($session['discount_type']??null)?:null,(int)($session['discount_value']??0),(int)($session['discount_amount']??0),
                !empty($session['discount_by_user_id'])?(int)$session['discount_by_user_id']:null,($session['discount_updated_at']??null)?:null,
            ]);
            $newSessionId=(int)$this->pdo->lastInsertId();
            if($newSessionId<1)throw new TableChangeException('session_create_failed','نشست میز مقصد ساخته نشد.',500);

            $moveOrders=$this->pdo->prepare("UPDATE orders SET table_id=?,session_id=? WHERE session_id=? AND status IN('pending_approval','new','accounted')");
            $moveOrders->execute([$targetTableId,$newSessionId,$expectedSessionId]);$movedOrders=$moveOrders->rowCount();
            if($movedOrders!==count($orderRows))throw new TableChangeException('order_set_changed','مجموعه سفارش‌های حساب هم‌زمان تغییر کرد؛ انتقال متوقف شد.',409,['expected_orders'=>count($orderRows),'moved_orders'=>$movedOrders]);

            $movedDraftId=0;
            if(is_array($sourceDraft)){
                $draftId=(int)$sourceDraft['id'];$nextVersion=(int)$sourceDraft['version']+1;
                $moveDraft=$this->pdo->prepare("UPDATE table_drafts SET table_id=?,active_table_guard=?,expected_session_id=?,version=?,updated_by_user_id=? WHERE id=? AND state='active' AND table_id=?");
                $moveDraft->execute([$targetTableId,$targetTableId,$newSessionId,$nextVersion,$actorId,$draftId,$sourceTableId]);
                if($moveDraft->rowCount()!==1)throw new TableChangeException('draft_changed','پیش‌نویس سفارش هم‌زمان تغییر کرده است؛ انتقال متوقف شد.',409,['draft_id'=>$draftId]);
                $movedDraftId=$draftId;
            }

            $movedCalls=0;
            if($sourceCallIds!==[]){
                $moveCalls=$this->pdo->prepare("UPDATE waiter_calls SET table_id=?,session_id=?,active_table_guard=? WHERE table_id=? AND status IN('new','accepted')");
                $moveCalls->execute([$targetTableId,$newSessionId,$targetTableId,$sourceTableId]);$movedCalls=$moveCalls->rowCount();
                if($movedCalls!==count($sourceCallIds))throw new TableChangeException('waiter_call_changed','فراخوان میز هم‌زمان تغییر کرده است؛ انتقال متوقف شد.',409,['expected_calls'=>count($sourceCallIds),'moved_calls'=>$movedCalls]);
            }

            // The account's discount audit follows the account to the new session.
            $discountAudit=$this->pdo->prepare('UPDATE invoice_discount_audit SET session_id=? WHERE session_id=?');
            $discountAudit->execute([$newSessionId,$expectedSessionId]);

            // Preserve registered client history for the live account without deleting the
            // historical source-session rows.
            $this->pdo->prepare(
                'INSERT IGNORE INTO table_session_clients(session_id,device_token,first_seen_at,last_seen_at) '
                .'SELECT ?,device_token,first_seen_at,last_seen_at FROM table_session_clients WHERE session_id=?'
            )->execute([$newSessionId,$expectedSessionId]);

            $details=[
                'request_id'=>$requestId,
                'source_table_id'=>$sourceTableId,'source_table_name'=>(string)$source['name'],
                'target_table_id'=>$targetTableId,'target_table_name'=>(string)$target['name'],
                'source_session_id'=>$expectedSessionId,'new_session_id'=>$newSessionId,'session_status'=>$sourceStatus,
                'started_at'=>(string)$session['started_at'],'moved_order_count'=>$movedOrders,
                'moved_waiter_call_count'=>$movedCalls,'source_draft_id'=>(int)($sourceDraft['id']??0),
                'moved_draft_id'=>$movedDraftId,'moved_draft_version'=>is_array($sourceDraft)?(int)$sourceDraft['version']+1:0,
            ];
            $this->audit($requestId,$actor,$details);
            if($ownsTransaction)$this->pdo->commit();

            $this->observability->logEvent('warning','orders.table_moved',$details+['actor_user_id'=>$actorId]);
            return $this->resultFromDetails($details,false);
        }catch(Throwable $e){
            if($ownsTransaction&&$this->pdo->inTransaction())$this->pdo->rollBack();
            // A transfer rejection must be visible in the support bundle, not only
            // in a short-lived browser toast. No account or customer payload logged.
            $this->observability->logEvent('warning','orders.table_move_rejected',[
                'error_code'=>$e instanceof TableChangeException?$e->errorCode:'unexpected_error',
                'source_table_id'=>$sourceTableId,'target_table_id'=>$targetTableId,
                'expected_session_id'=>$expectedSessionId,
                'request_id_digest'=>substr(hash('sha256',$requestId),0,16),
            ]);
            throw $e;
        }
    }

    /** Read-only receipt reconciliation. Missing audit rows do not prove an in-flight
     * POST will never commit; callers must keep the request guarded.
     * Bind audit row to the active actor AND the exact source/target/session tuple.
     */
    public function requestStatus(array $data, array $user): array
    {
        $actor=$this->actor($user);
        $requestId=trim((string)($data['request_id']??''));
        if($requestId===''||preg_match('/^[A-Za-z0-9][A-Za-z0-9._:-]{7,95}$/D',$requestId)!==1)
            throw new TableChangeException('invalid_request_id','شناسه درخواست تغییر میز معتبر نیست.',422);
        $source=(int)($data['table_id']??0);
        $target=(int)($data['target_table_id']??0);
        $session=(int)($data['expected_session_id']??0);
        $draftId=(int)($data['expected_draft_id']??0);
        if($source<1||$target<1||$source===$target||$session<0||($session===0&&$draftId<1))
            throw new TableChangeException('invalid_table_move','مشخصات انتقال میز معتبر نیست.',422);
        $stmt=$this->pdo->prepare(
            "SELECT details_json FROM audit_log WHERE action='table_session.moved' AND entity_type='table_move_request' AND entity_id=? AND actor_user_id=? ORDER BY id DESC LIMIT 1"
        );
        $stmt->execute([$requestId,(int)$actor['id']]);
        $raw=$stmt->fetchColumn();
        if($raw===false)
            return ['success'=>true,'state'=>'unconfirmed','request_id'=>$requestId];
        if(!is_string($raw)||$raw==='')
            throw new TableChangeException('audit_receipt_invalid','رسید انتقال موجود ولی ناقص است؛ نیازمند بررسی مسئول است.',409);
        try{$details=json_decode($raw,true,32,JSON_THROW_ON_ERROR);}catch(Throwable){
            throw new TableChangeException('audit_receipt_invalid','رسید انتقال نیازمند بررسی مسئول است.',409);
        }
        if(!is_array($details))throw new TableChangeException('audit_receipt_invalid','رسید انتقال نیازمند بررسی مسئول است.',409);
        if((int)($details['source_table_id']??0)!==$source||
           (int)($details['target_table_id']??0)!==$target||
           (int)($details['source_session_id']??0)!==$session||
           ($draftId>0&&(int)($details['source_draft_id']??0)!==$draftId)||
           (string)($details['request_id']??'')!==$requestId)
            throw new TableChangeException('request_id_conflict','شناسه درخواست متعلق به انتقال دیگری است.',409);
        if(!self::validReceipt($details))
            throw new TableChangeException('audit_receipt_invalid','رسید انتقال ناقص است؛ نیازمند بررسی مسئول است.',409);
        return ['success'=>true,'state'=>'committed','request_id'=>$requestId,
            'result'=>$this->resultFromDetails($details,true)];
    }

    private function actor(array $user): array
    {
        $id=(int)($user['id']??0);$fresh=$id>0?$this->identity->findActiveById($id):null;
        if($fresh===null||!$this->capabilities->has('orders_floor',$fresh))
            throw new TableChangeException('forbidden','دسترسی تغییر میز برای این حساب فعال نیست.',403);
        return $fresh;
    }

    private function audit(string $requestId,array $actor,array $details): void
    {
        $json=json_encode($details,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR);
        $this->pdo->prepare(
            'INSERT INTO audit_log(actor_user_id,actor_display_name_snapshot,action,entity_type,entity_id,details_json) VALUES(?,?,?,?,?,?)'
        )->execute([(int)$actor['id'],(string)$actor['display_name'],'table_session.moved','table_move_request',$requestId,$json]);
    }

    private function idempotentResult(string $requestId,int $actorId,int $sourceTableId,int $targetTableId,int $expectedSessionId,bool $lock,int $expectedDraftId=0): ?array
    {
        $sql="SELECT details_json FROM audit_log WHERE action='table_session.moved' AND entity_type='table_move_request' AND entity_id=? AND actor_user_id=? ORDER BY id DESC LIMIT 1".($lock?' FOR UPDATE':'');
        $stmt=$this->pdo->prepare($sql);$stmt->execute([$requestId,$actorId]);$raw=$stmt->fetchColumn();
        if($raw===false)return null;
        if(!is_string($raw)||$raw==='')
            throw new TableChangeException('audit_receipt_invalid','رسید انتقال قبلی خالی یا نامعتبر است؛ درخواست را تکرار نکن و با مسئول بررسی کن.',409);
        // A receipt with this request_id exists. A corrupted/incomplete receipt must
        // NEVER be interpreted as "no prior request" (which could allow a new move).
        try{$details=json_decode($raw,true,32,JSON_THROW_ON_ERROR);}
        catch(Throwable){throw new TableChangeException('audit_receipt_invalid','رسید انتقال قبلی قابل خواندن نیست؛ درخواست را تکرار نکن و با مسئول بررسی کن.',409);}
        if(!is_array($details)||
           (string)($details['request_id']??'')!==$requestId||
           !self::validReceipt($details))
            throw new TableChangeException('audit_receipt_invalid','رسید انتقال قبلی ناقص است؛ درخواست را تکرار نکن و با مسئول بررسی کن.',409);
        if((int)($details['source_table_id']??0)!==$sourceTableId||(int)($details['target_table_id']??0)!==$targetTableId||(int)($details['source_session_id']??0)!==$expectedSessionId||
           ($expectedDraftId>0&&(int)($details['source_draft_id']??0)!==$expectedDraftId))
            throw new TableChangeException('request_id_conflict','این شناسه درخواست قبلاً برای انتقال دیگری استفاده شده است.',409);
        return $this->resultFromDetails($details,true);
    }

    private static function validReceipt(array $details): bool
    {
        $session=(int)($details['source_session_id']??0);
        if($session>0)return (int)($details['new_session_id']??0)>0;
        return $session===0&&(int)($details['new_session_id']??-1)===0&&
            (int)($details['source_draft_id']??0)>0&&
            (int)($details['moved_draft_id']??0)===(int)$details['source_draft_id']&&
            (int)($details['moved_draft_version']??0)>0;
    }

    private function resultFromDetails(array $details,bool $idempotent): array
    {
        return [
            'success'=>true,'idempotent'=>$idempotent,'request_id'=>(string)($details['request_id']??''),
            'source_table_id'=>(int)($details['source_table_id']??0),'source_table_name'=>(string)($details['source_table_name']??''),
            'target_table_id'=>(int)($details['target_table_id']??0),'target_table_name'=>(string)($details['target_table_name']??''),
            'source_session_id'=>(int)($details['source_session_id']??0),'new_session_id'=>(int)($details['new_session_id']??0),
            'session_status'=>(string)($details['session_status']??''),'started_at'=>(string)($details['started_at']??''),
            'financial_session_preserved'=>(bool)($details['financial_session_preserved']??false),
            'moved_order_count'=>(int)($details['moved_order_count']??0),
            'moved_waiter_call_count'=>(int)($details['moved_waiter_call_count']??0),
            'moved_draft_id'=>(int)($details['moved_draft_id']??0),
            'moved_draft_version'=>(int)($details['moved_draft_version']??0),
            'message'=>(int)($details['source_session_id']??0)===0
                ?'ثبت موقت از '.(string)($details['source_table_name']??'میز مبدأ').' به '.(string)($details['target_table_name']??'میز مقصد').' منتقل شد.'
                :'مهمان از '.(string)($details['source_table_name']??'میز مبدأ').' به '.(string)($details['target_table_name']??'میز مقصد').' منتقل شد و حساب همراه او جابه‌جا شد.',
        ];
    }

    private function requestId(string $value): string
    {
        $value=trim($value);
        if($value==='')return 'move-'.bin2hex(random_bytes(12));
        if(!preg_match('/^[A-Za-z0-9][A-Za-z0-9._:-]{7,95}$/D',$value))
            throw new TableChangeException('invalid_request_id','شناسه درخواست تغییر میز معتبر نیست.',422);
        return $value;
    }
}
