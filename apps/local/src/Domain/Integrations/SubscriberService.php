<?php
declare(strict_types=1);

namespace Sokna\Local\Domain\Integrations;

use PDO;
use Sokna\Local\Core\IdentityRepository;

final class SubscriberService
{
    public function __construct(private readonly PDO $pdo,private readonly IdentityRepository $identity) {}

    public static function normalizeMobile(string $mobile): string
    {
        $mobile=strtr($mobile,[
            '۰'=>'0','۱'=>'1','۲'=>'2','۳'=>'3','۴'=>'4','۵'=>'5','۶'=>'6','۷'=>'7','۸'=>'8','۹'=>'9',
            '٠'=>'0','١'=>'1','٢'=>'2','٣'=>'3','٤'=>'4','٥'=>'5','٦'=>'6','٧'=>'7','٨'=>'8','٩'=>'9',
        ]);
        $digits=preg_replace('/\D+/','',$mobile)??'';
        if(str_starts_with($digits,'0098'))$digits='0'.substr($digits,4);
        elseif(str_starts_with($digits,'98'))$digits='0'.substr($digits,2);
        elseif(strlen($digits)===10&&str_starts_with($digits,'9'))$digits='0'.$digits;
        return $digits;
    }

    private static function normalizeSearchText(string $value): string
    {
        $value=strtr(trim($value),['ي'=>'ی','ى'=>'ی','ئ'=>'ی','ك'=>'ک','ة'=>'ه','ۀ'=>'ه',"\u{200C}"=>' ']);
        return trim(preg_replace('/\s+/u',' ',$value)??$value);
    }

    private static function isMobileSearch(string $query): bool
    {
        $ascii=strtr(trim($query),[
            '۰'=>'0','۱'=>'1','۲'=>'2','۳'=>'3','۴'=>'4','۵'=>'5','۶'=>'6','۷'=>'7','۸'=>'8','۹'=>'9',
            '٠'=>'0','١'=>'1','٢'=>'2','٣'=>'3','٤'=>'4','٥'=>'5','٦'=>'6','٧'=>'7','٨'=>'8','٩'=>'9',
        ]);
        $compact=preg_replace('/[\s()+\-._]+/u','',$ascii)??$ascii;
        return preg_match('/^\+?\d+$/D',$compact)===1;
    }

    private static function like(string $value,bool $prefix=false): string
    {
        $escaped=strtr($value,['\\'=>'\\\\','%'=>'\\%','_'=>'\\_']);
        return $prefix?$escaped.'%':'%'.$escaped.'%';
    }

    public function create(array $data,array $user): array
    {
        $actor=$this->assertAdmin($user);
        $name=self::clip(trim((string)($data['name']??'')),160);
        $mobile=trim((string)($data['mobile']??''));if(strlen($mobile)>128)throw new IntegrationException('invalid_subscriber_mobile','شماره موبایل معتبر نیست.',422);
        $normalized=self::normalizeMobile($mobile);
        if($name==='')throw new IntegrationException('invalid_subscriber_name','نام یا عنوان مشتری را وارد کنید.',422);
        if(!preg_match('/^09\d{9}$/D',$normalized))throw new IntegrationException('invalid_subscriber_mobile','شماره موبایل باید به شکل 09xxxxxxxxx باشد.',422);
        $mobile=$normalized;
        $active=(bool)($data['active']??true);
        $stmt=$this->pdo->prepare('INSERT INTO subscribers(name,mobile,mobile_normalized,active,created_by_user_id,updated_by_user_id) VALUES(?,?,?,?,?,?)');
        $stmt->execute([$name,$mobile,$normalized,$active?1:0,(int)$actor['id'],(int)$actor['id']]);
        return ['id'=>(int)$this->pdo->lastInsertId(),'name'=>$name,'mobile'=>$mobile,'active'=>$active,'balance'=>0];
    }

    public function update(int $subscriberId,array $data,array $user): array
    {
        $actor=$this->assertAdmin($user);$name=self::clip(trim((string)($data['name']??'')),160);$mobile=trim((string)($data['mobile']??''));if(strlen($mobile)>128)throw new IntegrationException('invalid_subscriber_mobile','شماره موبایل معتبر نیست.',422);
        $normalized=self::normalizeMobile($mobile);$active=(bool)($data['active']??true);
        if($subscriberId<1||$name==='')throw new IntegrationException('invalid_subscriber','اطلاعات مشتری معتبر نیست.',422);
        if(!preg_match('/^09\\d{9}$/D',$normalized))throw new IntegrationException('invalid_subscriber_mobile','شماره موبایل باید به شکل 09xxxxxxxxx باشد.',422);
        $mobile=$normalized;
        $ownsTransaction=!$this->pdo->inTransaction();if($ownsTransaction)$this->pdo->beginTransaction();
        try{
            // Serialize edits with archive/restore; an unlocked pre-check can race
            // with archive and update a record after it has left the active list.
            $archived=$this->pdo->prepare('SELECT id,archived_at FROM subscribers WHERE id=? FOR UPDATE');$archived->execute([$subscriberId]);$archiveRow=$archived->fetch(PDO::FETCH_ASSOC);
            if(!is_array($archiveRow))throw new IntegrationException('subscriber_not_found','مشتری پیدا نشد.',404);
            if($archiveRow['archived_at']!==null)throw new IntegrationException('subscriber_archived','ابتدا مشتری را از آرشیو خارج کنید.',409);
            $stmt=$this->pdo->prepare('UPDATE subscribers SET name=?,mobile=?,mobile_normalized=?,active=?,updated_by_user_id=? WHERE id=? AND archived_at IS NULL');
            $stmt->execute([$name,$mobile,$normalized,$active?1:0,(int)$actor['id'],$subscriberId]);
            if($ownsTransaction)$this->pdo->commit();
            return ['id'=>$subscriberId,'name'=>$name,'mobile'=>$mobile,'active'=>$active];
        }catch(\\Throwable $e){if($ownsTransaction&&$this->pdo->inTransaction())$this->pdo->rollBack();throw $e;}
    }

    public function archive(int $subscriberId,array $user): array
    {
        $actor=$this->assertAdmin($user);if($subscriberId<1)throw new IntegrationException('invalid_subscriber','مشتری معتبر نیست.',422);
        $this->pdo->beginTransaction();
        try{
            $lock=$this->pdo->prepare('SELECT id,archived_at FROM subscribers WHERE id=? FOR UPDATE');$lock->execute([$subscriberId]);$row=$lock->fetch(PDO::FETCH_ASSOC);
            if(!is_array($row))throw new IntegrationException('subscriber_not_found','مشتری پیدا نشد.',404);
            if($row['archived_at']!==null){$this->pdo->commit();return ['id'=>$subscriberId,'archived'=>true,'duplicate'=>true];}
            $balance=$this->balanceTx($subscriberId);
            if($balance!==0)throw new IntegrationException('subscriber_balance_not_zero','برای آرشیو، مانده حساب مشتری باید دقیقاً صفر باشد.',409);
            $update=$this->pdo->prepare('UPDATE subscribers SET active=0,archived_at=UTC_TIMESTAMP(),updated_by_user_id=? WHERE id=? AND archived_at IS NULL');
            $update->execute([(int)$actor['id'],$subscriberId]);
            $this->auditArchive($actor,'subscriber.archive',$subscriberId,['balance'=>0,'history_preserved'=>true]);
            $this->pdo->commit();return ['id'=>$subscriberId,'archived'=>true,'duplicate'=>false];
        }catch(\Throwable $e){if($this->pdo->inTransaction())$this->pdo->rollBack();throw $e;}
    }

    public function restore(int $subscriberId,array $user): array
    {
        $actor=$this->assertAdmin($user);if($subscriberId<1)throw new IntegrationException('invalid_subscriber','مشتری معتبر نیست.',422);
        $this->pdo->beginTransaction();
        try{
            $lock=$this->pdo->prepare('SELECT id,archived_at FROM subscribers WHERE id=? FOR UPDATE');$lock->execute([$subscriberId]);$row=$lock->fetch(PDO::FETCH_ASSOC);
            if(!is_array($row))throw new IntegrationException('subscriber_not_found','مشتری پیدا نشد.',404);
            if($row['archived_at']===null){$this->pdo->commit();return ['id'=>$subscriberId,'archived'=>false,'duplicate'=>true];}
            $update=$this->pdo->prepare('UPDATE subscribers SET active=1,archived_at=NULL,updated_by_user_id=? WHERE id=? AND archived_at IS NOT NULL');
            $update->execute([(int)$actor['id'],$subscriberId]);
            $this->auditArchive($actor,'subscriber.restore',$subscriberId,['history_preserved'=>true]);
            $this->pdo->commit();return ['id'=>$subscriberId,'archived'=>false,'duplicate'=>false];
        }catch(\Throwable $e){if($this->pdo->inTransaction())$this->pdo->rollBack();throw $e;}
    }

    private function auditArchive(array $actor,string $action,int $subscriberId,array $details): void
    {
        $q=$this->pdo->prepare('INSERT INTO audit_log(actor_user_id,action,entity_type,entity_id,details_json) VALUES(?,?,?,?,?)');
        $q->execute([(int)$actor['id'],$action,'subscriber',(string)$subscriberId,json_encode($details,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR)]);
    }

    public function search(string $query,int $limit=20): array
    {
        $query=trim($query);$limit=max(1,min(50,$limit));if($query==='')return [];
        $select="SELECT s.*,COALESCE((SELECT l.balance_after FROM subscriber_ledger l WHERE l.subscriber_id=s.id ORDER BY l.id DESC LIMIT 1),0) balance,(SELECT MAX(l3.created_at) FROM subscriber_ledger l3 WHERE l3.subscriber_id=s.id) last_activity FROM subscribers s WHERE s.active=1 AND s.archived_at IS NULL";
        if(self::isMobileSearch($query)){
            $mobile=self::normalizeMobile($query);if(strlen($mobile)<3)return [];
            $stmt=$this->pdo->prepare($select." AND s.mobile_normalized LIKE ? ORDER BY (s.mobile_normalized=?) DESC,(s.mobile_normalized LIKE ?) DESC,s.name,s.id LIMIT {$limit}");
            $stmt->execute([self::like($mobile),$mobile,self::like($mobile,true)]);
        }else{
            $name=self::normalizeSearchText($query);if(self::textLength($name)<2)return [];
            $nameExpr="REPLACE(REPLACE(REPLACE(s.name,'ي','ی'),'ى','ی'),'ك','ک')";
            $stmt=$this->pdo->prepare($select." AND {$nameExpr} LIKE ? ORDER BY ({$nameExpr}=?) DESC,({$nameExpr} LIKE ?) DESC,s.name,s.id LIMIT {$limit}");
            $stmt->execute([self::like($name),$name,self::like($name,true)]);
        }
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function insertLedgerTx(
        int $subscriberId,string $entryType,int $amountDelta,int $actorUserId,int $financialPeriodId,
        ?int $sessionId=null,?int $relatedEntryId=null,?string $reference=null,?string $reason=null,
        ?array $invoiceSnapshot=null,?string $idempotencyKey=null
    ): array {
        $this->requireTx();
        if(!in_array($entryType,['invoice','payment','invoice_reversal','payment_reversal'],true))
            throw new IntegrationException('invalid_entry_type','نوع سند مشتری معتبر نیست.',422);
        $subscriberStmt=$this->pdo->prepare('SELECT id,name,active,archived_at FROM subscribers WHERE id=? FOR UPDATE');
        $subscriberStmt->execute([$subscriberId]);$subscriber=$subscriberStmt->fetch(PDO::FETCH_ASSOC);
        if(!is_array($subscriber))throw new IntegrationException('subscriber_not_found','مشتری پیدا نشد.',404);
        $idempotencyKey=self::clip(trim((string)$idempotencyKey),190)?:null;
        if($idempotencyKey!==null){
            $dup=$this->pdo->prepare('SELECT * FROM subscriber_ledger WHERE idempotency_key=? LIMIT 1 FOR UPDATE');
            $dup->execute([$idempotencyKey]);$existing=$dup->fetch(PDO::FETCH_ASSOC);
            if(is_array($existing)){
                if((int)$existing['subscriber_id']!==$subscriberId||(string)$existing['entry_type']!==$entryType||(int)$existing['amount_delta']!==$amountDelta||($relatedEntryId!==null&&(int)($existing['related_entry_id']??0)!==$relatedEntryId))
                    throw new IntegrationStateConflict('idempotency_conflict','شناسه درخواست مشتری قبلاً برای عملیات دیگری استفاده شده است.',409);
                return $this->ledgerResult($existing,$subscriber,true);
            }
        }
        if($subscriber['archived_at']!==null)throw new IntegrationException('subscriber_archived','ابتدا مشتری را از آرشیو خارج کنید.',409);
        $current=$this->balanceTx($subscriberId);$next=$current+$amountDelta;
        if($next<0)throw new IntegrationException('balance_underflow','مبلغ پرداخت از مانده حساب بیشتر است.',409);
        if($entryType==='invoice'&&(int)$subscriber['active']!==1)throw new IntegrationException('subscriber_inactive','این مشتری غیرفعال است.',409);
        $json=$invoiceSnapshot===null?null:json_encode($invoiceSnapshot,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR);
        $stmt=$this->pdo->prepare('INSERT INTO subscriber_ledger(subscriber_id,financial_period_id,entry_type,amount_delta,balance_after,table_session_id,related_entry_id,reference,reason,invoice_snapshot_json,actor_user_id,idempotency_key) VALUES(?,?,?,?,?,?,?,?,?,?,?,?)');
        $stmt->execute([$subscriberId,$financialPeriodId,$entryType,$amountDelta,$next,$sessionId,$relatedEntryId,self::clip(trim((string)$reference),120)?:null,self::clip(trim((string)$reason),300)?:null,$json,$actorUserId>0?$actorUserId:null,$idempotencyKey]);
        $row=['id'=>(int)$this->pdo->lastInsertId(),'subscriber_id'=>$subscriberId,'entry_type'=>$entryType,'amount_delta'=>$amountDelta,'balance_after'=>$next];
        return $this->ledgerResult($row,$subscriber,false);
    }

    public function reverseEntryTx(int $entryId,string $reason,int $actorUserId,string $idempotencyKey,?string $expectedType=null): array
    {
        $this->requireTx();$reason=self::clip(trim($reason),300);
        if($reason==='')throw new IntegrationException('reason_required','دلیل برگشت را وارد کن.',422);
        $stmt=$this->pdo->prepare('SELECT * FROM subscriber_ledger WHERE id=? FOR UPDATE');$stmt->execute([$entryId]);$entry=$stmt->fetch(PDO::FETCH_ASSOC);
        if(!is_array($entry)||!in_array((string)$entry['entry_type'],['invoice','payment'],true)||($expectedType!==null&&(string)$entry['entry_type']!==$expectedType))throw new IntegrationException('not_reversible','این سند مشتری قابل برگشت نیست.',409);
        $check=$this->pdo->prepare('SELECT * FROM subscriber_ledger WHERE related_entry_id=? LIMIT 1 FOR UPDATE');$check->execute([$entryId]);$existing=$check->fetch(PDO::FETCH_ASSOC);
        if(is_array($existing))return $this->ledgerResult($existing,['id'=>(int)$entry['subscriber_id'],'name'=>'','active'=>1],true);
        return $this->insertLedgerTx((int)$entry['subscriber_id'],(string)$entry['entry_type']==='invoice'?'invoice_reversal':'payment_reversal',-(int)$entry['amount_delta'],$actorUserId,(int)$entry['financial_period_id'],null,$entryId,(string)($entry['reference']??''),$reason,null,$idempotencyKey);
    }

    public function balanceTx(int $subscriberId): int
    {
        $stmt=$this->pdo->prepare('SELECT balance_after FROM subscriber_ledger WHERE subscriber_id=? ORDER BY id DESC LIMIT 1 FOR UPDATE');$stmt->execute([$subscriberId]);$v=$stmt->fetchColumn();return $v===false?0:(int)$v;
    }
    private function ledgerResult(array $row,array $subscriber,bool $idempotent): array
    {
        return ['id'=>(int)$row['id'],'subscriber_id'=>(int)$row['subscriber_id'],'subscriber'=>$subscriber,'balance_before'=>(int)$row['balance_after']-(int)$row['amount_delta'],'balance_after'=>(int)$row['balance_after'],'amount_delta'=>(int)$row['amount_delta'],'entry_type'=>(string)$row['entry_type'],'idempotent'=>$idempotent];
    }
    private function assertAdmin(array $user): array
    {
        $fresh=$this->identity->findActiveById((int)($user['id']??0));if($fresh===null||(string)($fresh['role']??'')!=='admin')throw new IntegrationException('forbidden','فقط مدیر فعال می‌تواند مشترک بسازد.',403);return $fresh;
    }
    private function requireTx(): void{if(!$this->pdo->inTransaction())throw new \LogicException('Subscriber ledger mutation requires an open transaction.');}
    private static function clip(string $v,int $n): string{return function_exists('mb_substr')?mb_substr($v,0,$n,'UTF-8'):substr($v,0,$n);}
    private static function textLength(string $v): int{return function_exists('mb_strlen')?mb_strlen($v,'UTF-8'):strlen($v);}
}
