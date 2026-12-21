<?php
declare(strict_types=1);

namespace Sokna\Local\Domain\Integrations;

use PDO;
use Sokna\Local\Core\Capabilities;
use Sokna\Local\Core\IdentityRepository;
use Sokna\Local\Domain\Finance\SettlementService;
use Sokna\Local\Domain\Finance\SettlementStateConflict;
use Throwable;

final class AccommodationService
{
    public function __construct(
        private readonly PDO $pdo,
        private readonly IdentityRepository $identity,
        private readonly Capabilities $capabilities,
        private readonly SettlementService $settlements,
        private readonly AccommodationTransport $transport,
    ) {}


    public function searchReservations(string $query,array $user): array
    {
        $this->assertCashier($user);$query=self::clip(trim($query),120);if($query==='')throw new IntegrationException('query_required','نام، موبایل یا کد رزرو را وارد کن.',422);
        $result=$this->transport->search($query);
        if(empty($result['success']))throw new IntegrationException((string)($result['code']??'search_failed'),(string)($result['message']??'جست‌وجوی اقامتگاه انجام نشد.'),409);
        $payload=is_array($result['payload']??null)?$result['payload']:[];$rows=$payload['data']['reservations']??$payload['reservations']??$payload['data']??[];
        if(!is_array($rows))$rows=[];$out=[];
        foreach($rows as $row){
            if(!is_array($row)||!self::isSettleableReservation($row))continue;$code=self::clip(trim((string)($row['reservation_code']??$row['code']??$row['id']??'')),80);$guest=self::clip(trim((string)($row['guest_name']??$row['guest']??$row['name']??'')),160);
            $rooms=$row['room_names']??[];$room=self::clip(trim((string)($row['room_name']??(is_array($rooms)?implode('، ',$rooms):$rooms))),240);$phone=self::clip(trim((string)($row['phone_hint']??$row['masked_mobile']??$row['phone']??'')),40);
            $state=self::clip(trim((string)($row['reservation_status']??$row['status']??$row['state']??'')),40);
            if($code===''||$guest===''||$room==='')continue;$out[]=['reservation_code'=>$code,'guest_name'=>$guest,'room_name'=>$room,'phone_hint'=>$phone,'reservation_status'=>$state,'partial_eligible'=>is_array($rooms)&&array_is_list($rooms)&&count($rooms)===1&&is_string($rooms[0])&&trim($rooms[0])!==''];if(count($out)>=30)break;
        }
        return $out;
    }

    private static function isSettleableReservation(array $row): bool
    {
        foreach(['charge_allowed','settleable','can_charge','is_active','active','checked_in'] as $key){
            if(!array_key_exists($key,$row))continue;
            $value=$row[$key];
            if(is_bool($value))return $value;
            if(is_int($value)||is_float($value))return (int)$value===1;
            $text=strtolower(trim((string)$value));
            if(in_array($text,['1','true','yes','active','checked_in','in_house'],true))return true;
            if(in_array($text,['0','false','no','inactive'],true))return false;
        }
        $state=strtolower(trim((string)($row['reservation_status']??$row['status']??$row['state']??'')));
        $state=str_replace(['-',' '],'_',$state);
        if($state==='')return true; // older House API: preserve compatibility when no state is exposed
        if(in_array($state,['cancelled','canceled','checked_out','checkout','completed','closed','no_show','void','voided','expired','archived'],true))return false;
        if(in_array($state,['active','checked_in','checkin','in_house','confirmed','booked','arrived','occupied'],true))return true;
        return true;
    }

    /** Read-only recovery lookup, bounded to an authenticated cashier and a table session.
     * A pending remote attempt is NOT a safe invitation to repeat the charge.
     */
    public function transferStatusForSession(int $sessionId,array $user,?string $prepareRequestId=null,?int $transferId=null): array
    {
        $this->assertCashier($user);
        if($sessionId<1)throw new IntegrationException('invalid_session','حساب میز معتبر نیست.',422);
        $where='session_id=?';$args=[$sessionId];
        if($prepareRequestId!==null&&$prepareRequestId!==''){
            if(!preg_match('/^[A-Za-z0-9._:-]{8,96}$/D',$prepareRequestId))throw new IntegrationException('invalid_request_id','شناسه درخواست معتبر نیست.',422);
            $where.=' AND prepare_request_id=?';$args[]=$prepareRequestId;
        }
        if($transferId!==null&&$transferId>0){$where.=' AND id=?';$args[]=$transferId;}
        if(count($args)===1){
            $check=$this->pdo->prepare("SELECT 1 FROM accommodation_transfers WHERE session_id=? AND allocation_mode='itemized' LIMIT 1");
            $check->execute([$sessionId]);if($check->fetchColumn()!==false)return ['state'=>'requires_review','session_id'=>$sessionId,'code'=>'transfer_identity_required'];
            $where.=" AND allocation_mode='legacy_full'";
        }
        $q=$this->pdo->prepare('SELECT id,session_id,reservation_code,status,attempt_count,suspicious_response,local_finalize_pending FROM accommodation_transfers WHERE '.$where.' LIMIT 1');
        $q->execute($args);
        $row=$q->fetch(PDO::FETCH_ASSOC);
        if(!is_array($row))return ['state'=>'unconfirmed','session_id'=>$sessionId];
        $transferId=(int)$row['id'];
        $s=$this->pdo->prepare("SELECT id,session_id,destination,invoice_number,closes_session FROM settlement_records WHERE accommodation_transfer_id=? AND status='completed' ORDER BY id DESC LIMIT 1");
        $s->execute([$transferId]);
        $settled=$s->fetch(PDO::FETCH_ASSOC);
        if(in_array((string)$row['status'],['void_pending','void_failed','voided'],true))
            return ['state'=>'requires_review','session_id'=>$sessionId,'transfer_id'=>$transferId,'reservation_code'=>(string)$row['reservation_code']];
        if(is_array($settled)){
            $rv=$this->pdo->prepare("SELECT id FROM settlement_records WHERE reverses_settlement_id=? AND status='reversal' LIMIT 1");
            $rv->execute([(int)$settled['id']]);
            if(is_array($rv->fetch(PDO::FETCH_ASSOC)))return ['state'=>'requires_review','session_id'=>$sessionId,'transfer_id'=>$transferId,'reservation_code'=>(string)$row['reservation_code']];
            return ['state'=>'committed','session_id'=>$sessionId,'transfer_id'=>$transferId,
            'reservation_code'=>(string)$row['reservation_code'],
            'result'=>['settlement_id'=>(int)$settled['id'],'session_id'=>(int)$settled['session_id'],
                'destination'=>(string)$settled['destination'],'invoice_number'=>(string)$settled['invoice_number'],
                'closes_session'=>(int)$settled['closes_session']===1]];
        }
        $status=(string)$row['status'];
        $ambiguous=(int)$row['suspicious_response']===1;
        $attempted=(int)$row['attempt_count']>0;
        $state=$status==='posted'?'posted_local_pending':($ambiguous||($status==='pending'&&$attempted)?'remote_result_unknown':($status==='failed'?'failed':($status==='pending'?'prepared':'requires_review')));
        return ['state'=>$state,'session_id'=>$sessionId,'transfer_id'=>$transferId,
            'reservation_code'=>(string)$row['reservation_code'],
            'local_finalize_pending'=>(int)$row['local_finalize_pending']===1];
    }

    public function prepare(int $sessionId,array $reservation,array $expected,array $user): array
    {
        return $this->transport->withEnabled(fn():array=>$this->prepareEnabled($sessionId,$reservation,$expected,$user));
    }

    private function prepareEnabled(int $sessionId,array $reservation,array $expected,array $user): array
    {
        $actor=$this->assertCashier($user);
        if(!$this->transport->enabled())throw new IntegrationException('integration_disabled','اتصال اقامتگاه غیرفعال است.',409);
        $code=self::clip(trim((string)($reservation['reservation_code']??'')),80);
        $guest=self::clip(trim((string)($reservation['guest_name']??'')),160);
        $room=self::clip(trim((string)($reservation['room_name']??implode('، ',(array)($reservation['room_names']??[])))),240);
        $phone=self::clip(trim((string)($reservation['phone_hint']??'')),40);
        if($sessionId<1||$code===''||$guest===''||$room==='')throw new IntegrationException('reservation_incomplete','اطلاعات رزرو کامل نیست.',422);

        $this->pdo->beginTransaction();
        try{
            $this->settlements->lockExternalSessionTx($sessionId);
            $existing=$this->bySessionTx($sessionId);
            if($existing!==null){
                $this->assertSamePreparedIntent($existing,$code);
                $this->pdo->commit();
                return $existing+['idempotent'=>true];
            }
            $prepared=$this->settlements->prepareExternalFullTx($sessionId,(int)$actor['id']);
            $account=$prepared['account'];
            $expectedSession=(int)($expected['expected_session_id']??0);
            $expectedTotal=(int)($expected['expected_remaining_total']??-1);
            $expectedSignature=strtolower(trim((string)($expected['expected_signature']??'')));
            if($expectedSession<1||$expectedTotal<0||!preg_match('/^[a-f0-9]{64}$/',$expectedSignature))
                throw new IntegrationStateConflict('expected_state_required','اطلاعات تأیید انتقال کامل نیست؛ حساب را دوباره باز کن.',409);
            if((int)$account['session']['id']!==$expectedSession||(int)$account['remaining_total']!==$expectedTotal||!hash_equals((string)$account['signature'],$expectedSignature))
                throw new IntegrationStateConflict('account_changed','حساب در این فاصله تغییر کرده است؛ انتقال اقامتگاه ساخته نشد.',409);
            if((int)$prepared['review']['total']<1)throw new IntegrationException('invalid_amount','مبلغ قابل انتقال معتبر نیست.',409);
            $externalOrder='CAFE-S-'.$sessionId;
            $snapshot=self::canonicalArray((array)$prepared['snapshot']);
            $chargePayload=self::chargePayloadBase($externalOrder,$code,(int)$prepared['review']['total'],$snapshot);
            $payloadHash=self::payloadHash($chargePayload);
            $stmt=$this->pdo->prepare(
                "INSERT INTO accommodation_transfers(session_id,financial_period_id,external_order_id,reservation_code,guest_name_snapshot,room_name_snapshot,
                 phone_hint_snapshot,amount,invoice_number,invoice_snapshot_json,account_signature,payload_hash,status,operator_user_id)
                 VALUES(?,?,?,?,?,?,?,?,?,?,?,?,'pending',?)"
            );
            $stmt->execute([
                $sessionId,(int)$prepared['issued']['period']['id'],$externalOrder,$code,$guest,$room,$phone?:null,
                (int)$prepared['review']['total'],(string)$prepared['issued']['invoice_number'],self::canonicalJson($snapshot),
                (string)$account['signature'],$payloadHash,(int)$actor['id']
            ]);
            $id=(int)$this->pdo->lastInsertId();
            $this->audit('accommodation.transfer_prepared','accommodation_transfer',$id,(int)$actor['id'],[
                'session_id'=>$sessionId,'reservation_code'=>$code,'amount'=>(int)$prepared['review']['total'],'invoice_number'=>$prepared['issued']['invoice_number']
            ]);
            $row=$this->byIdTx($id);$this->pdo->commit();return ($row??[])+['idempotent'=>false];
        }catch(Throwable $e){if($this->pdo->inTransaction())$this->pdo->rollBack();throw $e;}
    }

    /** Separate request identity and authoritative reservation for each partial transfer. */
    public function prepareItemized(int $sessionId,string $reservationCode,array $selection,array $expected,string $requestId,array $user): array
    {
        return $this->transport->withEnabled(function()use($sessionId,$reservationCode,$selection,$expected,$requestId,$user):array{
            $actor=$this->assertCashier($user);
            $code=strtoupper(trim($reservationCode));$selection=HouseChargeContract21::selection($selection);
            if($sessionId<1||$code===''||strlen($code)>40||!preg_match('/^[A-Za-z0-9._:-]{1,96}$/D',$requestId))
                throw new IntegrationException('invalid_transfer_request','شناسه انتقال معتبر نیست.',422);
            $fingerprint=hash('sha256',json_encode([$sessionId,$code,$selection,(int)($expected['expected_session_id']??0),(int)($expected['expected_remaining_total']??-1),(string)($expected['expected_signature']??'')],JSON_THROW_ON_ERROR));
            $find=function()use($requestId,$fingerprint):?array{
                $q=$this->pdo->prepare('SELECT * FROM accommodation_transfers WHERE prepare_request_id=? FOR UPDATE');
                $q->execute([$requestId]);$r=$q->fetch(PDO::FETCH_ASSOC);
                if(!is_array($r))return null;
                if(!hash_equals((string)$r['prepare_fingerprint'],$fingerprint))throw new IntegrationStateConflict('transfer_request_conflict','شناسه درخواست برای انتقال دیگری استفاده شده است.',409);
                return $r+['idempotent'=>true];
            };
            // Resolve exact retry before making any external lookup. Never hold a DB lock during network I/O.
            $this->pdo->beginTransaction();
            try{
                $this->settlements->lockExternalSessionTx($sessionId);
                $old=$find();$this->pdo->commit();if($old!==null)return $old;
            }catch(Throwable $e){if($this->pdo->inTransaction())$this->pdo->rollBack();throw $e;}
            $reservation=HouseChargeContract21::reservation($this->transport->reservation($code),$code);
            $this->pdo->beginTransaction();
            try{
                $this->settlements->lockExternalSessionTx($sessionId);
                $old=$find();if($old!==null){$this->pdo->commit();return $old;}
                if($this->bySessionTx($sessionId)!==null)throw new IntegrationStateConflict('transfer_conflict','ابتدا انتقال باز قبلی را تعیین تکلیف کن.',409);
                $prepared=$this->settlements->prepareExternalItemizedTx($sessionId,(int)$actor['id'],$selection,$expected);
                $account=$prepared['account'];$snapshot=self::canonicalArray($prepared['snapshot']);$wire=HouseChargeContract21::wireSnapshot($snapshot);
                $external='CAFE-P-'.bin2hex(random_bytes(24));$amount=(int)$prepared['review']['total'];
                $hash=self::payloadHash(self::chargePayloadBase($external,$code,$amount,$wire));
                $stmt=$this->pdo->prepare("INSERT INTO accommodation_transfers(session_id,financial_period_id,external_order_id,reservation_code,guest_name_snapshot,room_name_snapshot,phone_hint_snapshot,amount,invoice_number,invoice_snapshot_json,account_signature,payload_hash,status,operator_user_id,allocation_mode,prepare_request_id,prepare_fingerprint,expected_remaining_total,selection_json,wire_invoice_snapshot_json) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,'pending',?,'itemized',?,?,?,?,?)");
                $stmt->execute([$sessionId,(int)$prepared['issued']['period']['id'],$external,$code,self::clip($reservation['guest_name'],160),self::clip($reservation['room_name'],240),self::clip($reservation['phone_hint'],40)?:null,$amount,(string)$prepared['issued']['invoice_number'],self::canonicalJson($snapshot),(string)$account['signature'],$hash,(int)$actor['id'],$requestId,$fingerprint,(int)$account['remaining_total'],json_encode($selection,JSON_THROW_ON_ERROR),self::canonicalJson($wire)]);
                $id=(int)$this->pdo->lastInsertId();
                $this->audit('accommodation.itemized_transfer_prepared','accommodation_transfer',$id,(int)$actor['id'],['session_id'=>$sessionId,'reservation_code'=>$code,'amount'=>$amount,'request_id'=>$requestId]);
                $row=$this->byIdTx($id);$this->pdo->commit();return ($row??[])+['idempotent'=>false];
            }catch(Throwable $e){if($this->pdo->inTransaction())$this->pdo->rollBack();throw $e;}
        });
    }

    public function attemptCharge(int $transferId,array $user): array
    {
        return $this->transport->withEnabled(fn():array=>$this->withChargeLock($transferId,fn():array=>$this->attemptChargeEnabled($transferId,$user)));
    }

    /** An explicit cashier recovery, never a new charge or a generic retry.
     * The same connection holds a DB advisory lock through the external call;
     * a concurrent request cannot race a live send. The lock also disappears
     * on connection loss, while the durable pending/attempt state remains.
     */
    public function assertPartialTransferIdentity(int $transferId,int $sessionId,string $requestId,array $actor): void
    {
        $this->assertCashier($actor);
        $r=$this->byId($transferId);
        if(!is_array($r)||$sessionId<1||(int)$r['session_id']!==$sessionId||($r['allocation_mode']??'legacy_full')!=='itemized'||!preg_match('/^[A-Za-z0-9._:-]{8,96}$/D',$requestId)||!hash_equals((string)($r['prepare_request_id']??''),$requestId))
            throw new IntegrationStateConflict('transfer_identity_conflict','شناسه انتقال با درخواست اصلی مطابقت ندارد.',409);
    }

    public function recoverItemizedCharge(int $transferId,string $prepareRequestId,array $user): array
    {
        $this->assertCashier($user);
        if(!preg_match('/^[A-Za-z0-9._:-]{8,96}$/D',$prepareRequestId))
            throw new IntegrationException('invalid_request_id','شناسه درخواست معتبر نیست.',422);
        return $this->transport->withEnabled(fn():array=>$this->withChargeLock($transferId,fn():array=>$this->attemptChargeEnabled($transferId,$user,$prepareRequestId)));
    }

    private function withChargeLock(int $transferId,callable $fn): array
    {
        if($transferId<1)throw new IntegrationException('invalid_transfer','شناسه انتقال معتبر نیست.',422);
        $name='sokna_house_charge_'.substr(hash('sha256',(string)$this->pdo->query('SELECT DATABASE()')->fetchColumn().':'.$transferId),0,40);
        $lock=$this->pdo->prepare('SELECT GET_LOCK(?,0)');$lock->execute([$name]);
        if((int)$lock->fetchColumn()!==1)throw new IntegrationStateConflict('accommodation_charge_in_progress','ارسال همان انتقال در جریان است؛ دوباره وضعیت را بررسی کنید.',409);
        $lock->closeCursor();
        try{return $fn();}
        finally{$release=$this->pdo->prepare('SELECT RELEASE_LOCK(?)');$release->execute([$name]);$release->closeCursor();}
    }

    private function attemptChargeEnabled(int $transferId,array $user,?string $recoveryRequestId=null): array
    {
        $actor=$this->assertCashier($user);
        $this->pdo->beginTransaction();
        try{
            $hint=$this->byId($transferId);
            if($hint!==null)$this->settlements->lockExternalSessionTx((int)$hint['session_id']);
            $transfer=$this->byIdTx($transferId);
            if($transfer===null)throw new IntegrationException('transfer_not_found','انتقال اقامتگاه پیدا نشد.',404);
            if($recoveryRequestId!==null&&(($transfer['allocation_mode']??'legacy_full')!=='itemized'||!hash_equals((string)($transfer['prepare_request_id']??''),$recoveryRequestId)))
                throw new IntegrationStateConflict('transfer_identity_conflict','شناسه پیگیری انتقال مطابقت ندارد.',409);
            if((string)$transfer['status']==='posted'){
                $this->pdo->commit();$local=$this->finalizeLocal($transferId,$user);
                if(($local['success']??true)===false)return ['success'=>false,'posted'=>true,'local_finalize_pending'=>true,'local'=>$local,'remote_idempotent'=>true,'message'=>'هزینه در اقامتگاه ثبت شده، اما بستن حساب محلی کامل نشده است. دوباره همین ثبت را بزنید یا از بخش مالی «تکمیل تسویه محلی» را انجام دهید.'];
                return ['success'=>true,'posted'=>true,'local'=>$local,'remote_idempotent'=>true];
            }
            if(!empty($transfer['resolved_at']))throw new IntegrationStateConflict('transfer_resolved','این انتقال تعیین تکلیف شده است.',409);
            if(in_array((string)$transfer['status'],['void_pending','void_failed','voided'],true))throw new IntegrationStateConflict('void_in_progress','این انتقال در فرایند برگشت است.',409);
            $unknown=(int)($transfer['suspicious_response']??0)===1 || ((string)$transfer['status']==='pending' && (int)($transfer['attempt_count']??0)>0);
            if($unknown&&$recoveryRequestId===null)
                throw new IntegrationStateConflict('remote_result_unknown','ارسال قبلی اقامتگاه نامعلوم است؛ فقط بازیابی صریح همان انتقال مجاز است.',409);
            if($recoveryRequestId!==null&&(!$unknown||(string)$transfer['status']!=='pending'))
                throw new IntegrationStateConflict('recovery_not_applicable','این انتقال در وضعیت بازیابی نتیجه نامعلوم نیست.',409);
            if(!in_array((string)$transfer['status'],['pending','failed'],true))throw new IntegrationStateConflict('invalid_transfer_state','وضعیت انتقال برای ارسال معتبر نیست.',409);
            if(($transfer['allocation_mode']??'legacy_full')==='itemized'){
                $account=$this->settlements->accountTx((int)$transfer['session_id']);
                if(!hash_equals((string)$transfer['account_signature'],(string)$account['signature']))throw new IntegrationStateConflict('account_changed','حساب پس از آماده‌سازی تغییر کرده است؛ هزینه ارسال نشد.',409);
                $wire=json_decode((string)$transfer['wire_invoice_snapshot_json'],true,512,JSON_THROW_ON_ERROR);
                $hash=self::payloadHash(self::chargePayloadBase((string)$transfer['external_order_id'],(string)$transfer['reservation_code'],(int)$transfer['amount'],$wire));
                if(!hash_equals((string)$transfer['payload_hash'],$hash))throw new IntegrationStateConflict('transfer_payload_changed','فاکتور انتقال تغییر کرده است؛ ارسال متوقف شد.',409);
            }
            $this->pdo->prepare("UPDATE accommodation_transfers SET status='pending',attempt_count=attempt_count+1,last_attempt_at=NOW(),last_error_code=NULL,last_error=NULL WHERE id=?")
                ->execute([$transferId]);
            $this->pdo->commit();
        }catch(Throwable $e){if($this->pdo->inTransaction())$this->pdo->rollBack();throw $e;}

        $transfer=$this->byId($transferId);$snapshot=json_decode((string)($transfer['invoice_snapshot_json']??''),true);if(!is_array($snapshot))$snapshot=[];
        $partial=($transfer['allocation_mode']??'legacy_full')==='itemized';
        if($partial)$snapshot=json_decode((string)$transfer['wire_invoice_snapshot_json'],true,512,JSON_THROW_ON_ERROR);
        $snapshot=self::canonicalArray($snapshot);
        $chargePayload=self::chargePayloadBase((string)$transfer['external_order_id'],(string)$transfer['reservation_code'],(int)$transfer['amount'],$snapshot);
        $payloadHash=self::payloadHash($chargePayload);
        $canonicalSnapshot=self::canonicalJson($snapshot);
        if(!$partial&&(!hash_equals(strtolower((string)($transfer['payload_hash']??'')),$payloadHash)||!hash_equals((string)($transfer['invoice_snapshot_json']??''),$canonicalSnapshot))){
            $repair=$this->pdo->prepare("UPDATE accommodation_transfers SET invoice_snapshot_json=?,payload_hash=? WHERE id=? AND status IN ('pending','failed')");
            $repair->execute([$canonicalSnapshot,$payloadHash,$transferId]);
            if($repair->rowCount()>0){$transfer['invoice_snapshot_json']=$canonicalSnapshot;$transfer['payload_hash']=$payloadHash;}
        }
        $result=$this->transport->charge($chargePayload+['payload_hash'=>$payloadHash,'requested_at'=>$partial?(string)$snapshot['issued_at']:date(DATE_ATOM)]);
        if($partial&&!empty($result['success'])&&!HouseChargeContract21::confirmed($result,(string)$transfer['external_order_id'],'posted'))$result=['success'=>false,'ambiguous'=>true,'code'=>'house_ack_unverified'];
        $this->pdo->beginTransaction();
        try{
            $locked=$this->byIdTx($transferId);if($locked===null)throw new IntegrationException('transfer_not_found','انتقال اقامتگاه پیدا نشد.',404);
            if(!empty($result['success'])){
                $this->pdo->prepare("UPDATE accommodation_transfers SET status='posted',remote_transaction_id=?,remote_tracking_id=?,posted_at=COALESCE(posted_at,NOW()),last_error_code=NULL,last_error=NULL,suspicious_response=0,local_finalize_pending=1 WHERE id=?")
                    ->execute([self::clip((string)($result['transaction_id']??''),120)?:null,self::clip((string)($result['tracking_id']??''),120)?:null,$transferId]);
                $this->audit('accommodation.remote_posted','accommodation_transfer',$transferId,(int)$actor['id'],['transaction_id'=>$result['transaction_id']??'','idempotent'=>(bool)($result['idempotent']??false)]);
                $this->pdo->commit();
                $local=$this->finalizeLocal($transferId,$user);
                if(($local['success']??true)===false)return ['success'=>false,'posted'=>true,'local_finalize_pending'=>true,'remote'=>$result,'local'=>$local,'message'=>'هزینه در اقامتگاه ثبت شد، اما بستن حساب محلی کامل نشد. دوباره همین ثبت را بزنید یا از بخش مالی «تکمیل تسویه محلی» را انجام دهید.'];
                return ['success'=>true,'posted'=>true,'remote'=>$result,'local'=>$local];
            }
            $ambiguous=$recoveryRequestId!==null||(bool)($result['ambiguous']??false);$code=self::clip((string)($result['code']??'remote_error'),80);$message=self::clip((string)($result['message']??'عملیات اقامتگاه انجام نشد.'),500);
            $this->pdo->prepare('UPDATE accommodation_transfers SET status=?,last_error_code=?,last_error=?,remote_tracking_id=?,suspicious_response=? WHERE id=?')
                ->execute([$ambiguous?'pending':'failed',$code,$message,self::clip((string)($result['tracking_id']??''),120)?:null,$ambiguous?1:0,$transferId]);
            $this->audit('accommodation.remote_failed','accommodation_transfer',$transferId,(int)$actor['id'],['code'=>$code,'ambiguous'=>$ambiguous]);
            $this->pdo->commit();return ['success'=>false,'posted'=>false,'ambiguous'=>$ambiguous,'retryable'=>(bool)($result['retryable']??false),'code'=>$code,'message'=>$message];
        }catch(Throwable $e){if($this->pdo->inTransaction())$this->pdo->rollBack();throw $e;}
    }

    public function finalizeLocal(int $transferId,array $user): array
    {
        $transfer=$this->byId($transferId);if($transfer===null)throw new IntegrationException('transfer_not_found','انتقال اقامتگاه پیدا نشد.',404);
        if((string)$transfer['status']!=='posted')throw new IntegrationStateConflict('not_posted','ثبت هزینه در اقامتگاه هنوز قطعی نشده است.',409);
        try{
            return $this->settlements->settle([
                'session_id'=>(int)$transfer['session_id'],'destination'=>'accommodation','mode'=>($transfer['allocation_mode']??'legacy_full')==='itemized'?'itemized':'full','selection'=>json_decode((string)($transfer['selection_json']??'[]'),true,512,JSON_THROW_ON_ERROR),
                'request_id'=>'accommodation-finalize-'.$transferId,'accommodation_transfer_id'=>$transferId,
                'expected_session_id'=>(int)$transfer['session_id'],'expected_remaining_total'=>(int)($transfer['expected_remaining_total']??$transfer['amount']),'expected_signature'=>(string)$transfer['account_signature'],
            ],$user,false,false,true);
        }catch(Throwable $e){
            $this->pdo->prepare('UPDATE accommodation_transfers SET local_finalize_pending=1,last_error_code=?,last_error=? WHERE id=?')
                ->execute(['local_finalize_failed',self::clip($e->getMessage(),500),$transferId]);
            return ['success'=>false,'local_finalize_pending'=>true,'message'=>$e->getMessage()];
        }
    }

    public function attemptVoid(int $transferId,string $reason,array $user): array
    {
        return $this->transport->withEnabled(fn():array=>$this->attemptVoidEnabled($transferId,$reason,$user));
    }

    private function attemptVoidEnabled(int $transferId,string $reason,array $user): array
    {
        $actor=$this->assertCashier($user);$reason=self::clip(trim($reason),300);if($reason==='')throw new IntegrationException('reason_required','دلیل برگشت را ثبت کن.',422);
        $this->pdo->beginTransaction();
        try{
            $hint=$this->byId($transferId);if($hint!==null)$this->settlements->lockExternalSessionTx((int)$hint['session_id']);
            $transfer=$this->byIdTx($transferId);if($transfer===null)throw new IntegrationException('transfer_not_found','انتقال اقامتگاه پیدا نشد.',404);
            if((string)$transfer['status']==='voided'){
                $this->pdo->commit();$local=$this->finalizeLocalReversal($transferId,$reason,$user);
                if(($local['success']??true)===false)return ['success'=>false,'voided'=>true,'local_reversal_pending'=>true,'local'=>$local,'remote_idempotent'=>true,'message'=>'برگشت در اقامتگاه ثبت شده، اما برگشت محلی کامل نشده است. از بخش مالی «تکمیل برگشت محلی» را انجام دهید.'];
                return ['success'=>true,'voided'=>true,'local'=>$local,'remote_idempotent'=>true];
            }
            // A remote void can commit even when its acknowledgement is lost.
            // Repeating void_pending (or any suspicious reply) is not an idempotency guarantee.
            if((string)$transfer['status']==='void_pending'||(int)($transfer['suspicious_response']??0)===1)
                throw new IntegrationStateConflict('remote_void_result_unknown','نتیجه برگشت قبلی اقامتگاه نامعلوم یا در حال انجام است؛ برگشت دوباره بدون تطبیق با اقامتگاه مجاز نیست.',409);
            if(!in_array((string)$transfer['status'],['posted','void_failed'],true))throw new IntegrationStateConflict('not_voidable','فقط انتقال قطعی‌شده قابل برگشت است.',409);
            if(($transfer['allocation_mode']??'legacy_full')==='itemized'){
                $other=$this->bySessionTx((int)$transfer['session_id']);
                if($other!==null&&(int)$other['id']!==$transferId)throw new IntegrationStateConflict('transfer_conflict','انتقال دیگری در حال پیگیری است.',409);
                $doc=$this->pdo->prepare("SELECT id FROM settlement_records WHERE accommodation_transfer_id=? AND status='completed' LIMIT 1 FOR UPDATE");$doc->execute([$transferId]);$docId=(int)($doc->fetchColumn()?:0);
                if($docId<1)throw new IntegrationStateConflict('local_finalize_required','ابتدا تسویه محلی انتقال را تعیین تکلیف کن.',409);
                $later=$this->pdo->prepare("SELECT 1 FROM settlement_records sr WHERE sr.session_id=? AND sr.id>? AND sr.status='completed' AND NOT EXISTS(SELECT 1 FROM settlement_records rv WHERE rv.reverses_settlement_id=sr.id AND rv.status='reversal') LIMIT 1");$later->execute([(int)$transfer['session_id'],$docId]);
                if($later->fetchColumn()!==false)throw new IntegrationStateConflict('later_settlement_exists','ابتدا رسید جدیدتر را برگشت بزن؛ هزینه اقامتگاه تغییر نکرد.',409);
                $this->pdo->prepare("UPDATE accommodation_transfers SET resolved_at=NULL,resolution_method=NULL WHERE id=?")->execute([$transferId]);
            }
            $this->pdo->prepare("UPDATE accommodation_transfers SET status='void_pending',void_requested_by_user_id=?,attempt_count=attempt_count+1,last_attempt_at=NOW(),last_error_code=NULL,last_error=NULL WHERE id=?")
                ->execute([(int)$actor['id'],$transferId]);$this->pdo->commit();
        }catch(Throwable $e){if($this->pdo->inTransaction())$this->pdo->rollBack();throw $e;}

        $transfer=$this->byId($transferId);$result=$this->transport->void(['external_order_id'=>(string)$transfer['external_order_id'],'reason'=>$reason,'requested_at'=>date(DATE_ATOM)]);
        if(($transfer['allocation_mode']??'legacy_full')==='itemized'&&!empty($result['success'])&&!HouseChargeContract21::confirmed($result,(string)$transfer['external_order_id'],'voided',(string)$transfer['remote_transaction_id']))$result=['success'=>false,'ambiguous'=>true,'code'=>'house_void_ack_unverified'];
        $this->pdo->beginTransaction();
        try{
            if(!empty($result['success'])){
                $this->pdo->prepare("UPDATE accommodation_transfers SET status='voided',remote_void_transaction_id=?,remote_original_transaction_id=?,remote_tracking_id=?,voided_by_user_id=?,voided_at=COALESCE(voided_at,NOW()),last_error_code=NULL,last_error=NULL,suspicious_response=0,local_reversal_pending=1 WHERE id=?")
                    ->execute([self::clip((string)($result['transaction_id']??''),120)?:null,self::clip((string)($result['original_transaction_id']??''),120)?:null,self::clip((string)($result['tracking_id']??''),120)?:null,(int)$actor['id'],$transferId]);
                $this->audit('accommodation.remote_voided','accommodation_transfer',$transferId,(int)$actor['id'],['reason'=>$reason,'idempotent'=>(bool)($result['idempotent']??false)]);$this->pdo->commit();
                $local=$this->finalizeLocalReversal($transferId,$reason,$user);
                if(($local['success']??true)===false)return ['success'=>false,'voided'=>true,'local_reversal_pending'=>true,'remote'=>$result,'local'=>$local,'message'=>'برگشت در اقامتگاه انجام شد، اما برگشت محلی کامل نشد. از بخش مالی «تکمیل برگشت محلی» را انجام دهید.'];
                return ['success'=>true,'voided'=>true,'remote'=>$result,'local'=>$local];
            }
            $ambiguous=(bool)($result['ambiguous']??false);$code=self::clip((string)($result['code']??'remote_error'),80);$message=self::clip((string)($result['message']??'برگشت اقامتگاه انجام نشد.'),500);
            $this->pdo->prepare('UPDATE accommodation_transfers SET status=?,last_error_code=?,last_error=?,remote_tracking_id=?,suspicious_response=? WHERE id=?')
                ->execute([$ambiguous?'void_pending':'void_failed',$code,$message,self::clip((string)($result['tracking_id']??''),120)?:null,$ambiguous?1:0,$transferId]);
            $this->audit('accommodation.remote_void_failed','accommodation_transfer',$transferId,(int)$actor['id'],['code'=>$code,'ambiguous'=>$ambiguous]);$this->pdo->commit();return ['success'=>false,'voided'=>false,'ambiguous'=>$ambiguous,'code'=>$code,'message'=>$message];
        }catch(Throwable $e){if($this->pdo->inTransaction())$this->pdo->rollBack();throw $e;}
    }

    public function finalizeLocalReversal(int $transferId,string $reason,array $user): array
    {
        $this->assertCashier($user);
        $transfer=$this->byId($transferId);
        if($transfer===null)throw new IntegrationException('transfer_not_found','انتقال اقامتگاه پیدا نشد.',404);
        if((string)$transfer['status']!=='voided')throw new IntegrationStateConflict('remote_void_not_confirmed','ابتدا برگشت قطعی هزینه در اقامتگاه را تأیید کنید.',409);
        $stmt=$this->pdo->prepare("SELECT sr.id FROM settlement_records sr WHERE sr.accommodation_transfer_id=? AND sr.status='completed' ORDER BY sr.id DESC LIMIT 1");$stmt->execute([$transferId]);$settlementId=(int)($stmt->fetchColumn()?:0);
        if($settlementId<1)return ['success'=>true,'idempotent'=>true,'no_local_settlement'=>true];
        try{return $this->settlements->reverse($settlementId,$reason,'accommodation-reverse-'.$transferId,$user,true);}
        catch(Throwable $e){$this->pdo->prepare('UPDATE accommodation_transfers SET local_reversal_pending=1,last_error_code=?,last_error=? WHERE id=?')->execute(['local_reversal_failed',self::clip($e->getMessage(),500),$transferId]);return ['success'=>false,'local_reversal_pending'=>true,'message'=>$e->getMessage()];}
    }

    public function byId(int $id): ?array{$stmt=$this->pdo->prepare('SELECT * FROM accommodation_transfers WHERE id=? LIMIT 1');$stmt->execute([$id]);$row=$stmt->fetch(PDO::FETCH_ASSOC);return is_array($row)?$row:null;}
    private function byIdTx(int $id): ?array{$stmt=$this->pdo->prepare('SELECT * FROM accommodation_transfers WHERE id=? FOR UPDATE');$stmt->execute([$id]);$row=$stmt->fetch(PDO::FETCH_ASSOC);return is_array($row)?$row:null;}
    private function bySessionTx(int $id): ?array{$stmt=$this->pdo->prepare('SELECT * FROM accommodation_transfers WHERE session_id=? AND resolved_at IS NULL LIMIT 1 FOR UPDATE');$stmt->execute([$id]);$row=$stmt->fetch(PDO::FETCH_ASSOC);return is_array($row)?$row:null;}
    private function assertSamePreparedIntent(array $row,string $reservationCode): void{if((string)$row['reservation_code']!==$reservationCode)throw new IntegrationStateConflict('transfer_conflict','برای این حساب انتقال دیگری با رزرو متفاوت ساخته شده است.',409);}
    private function assertCashier(array $user): array{$fresh=$this->identity->findActiveById((int)($user['id']??0));if($fresh===null)throw new IntegrationException('forbidden','حساب کاربری فعال نیست.',403);if((string)($fresh['role']??'')!=='admin'&&!$this->capabilities->has('cashier_accounts',$fresh))throw new IntegrationException('forbidden','دسترسی تسویه اقامتگاه فعال نیست.',403);return $fresh;}
    private function audit(string $action,string $entityType,int $entityId,int $actorId,array $details): void{$name=$this->pdo->prepare('SELECT display_name FROM users WHERE id=? LIMIT 1');$name->execute([$actorId]);$display=$name->fetchColumn();$this->pdo->prepare('INSERT INTO audit_log(actor_user_id,actor_display_name_snapshot,action,entity_type,entity_id,details_json) VALUES(?,?,?,?,?,?)')->execute([$actorId,$display!==false?$display:null,$action,$entityType,(string)$entityId,json_encode($details,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES)?:'{}']);}
    private static function canonicalArray(array $v): array{ksort($v,SORT_STRING);return $v;}
    private static function chargePayloadBase(string $externalOrder,string $reservationCode,int $amount,array $snapshot): array{return self::canonicalArray(['external_order_id'=>$externalOrder,'reservation_code'=>$reservationCode,'amount'=>$amount,'currency'=>'TOMAN','invoice'=>self::canonicalArray($snapshot)]);}
    private static function payloadHash(array $payload): string{return hash('sha256',self::canonicalJson($payload));}
    private static function canonicalJson(array $v): string{$v=self::canonicalArray($v);$json=json_encode($v,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_PRESERVE_ZERO_FRACTION);if(!is_string($json))throw new IntegrationException('json_failed','ساخت payload انتقال انجام نشد.',500);return $json;}
    private static function clip(string $v,int $n): string{return function_exists('mb_substr')?mb_substr($v,0,$n,'UTF-8'):substr($v,0,$n);}
}
