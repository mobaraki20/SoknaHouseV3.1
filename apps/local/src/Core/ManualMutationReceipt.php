<?php
declare(strict_types=1);
namespace Sokna\Local\Core;
use PDO;
use RuntimeException;

/** A successful manual command and its receipt commit in the same transaction.
 * Audit entity index provides lookup; the active admin row serializes retries.
 * No new schema or changes to the update engine. No raw request data is retained. */
final class ManualMutationReceiptException extends RuntimeException
{
    public function __construct(public readonly string $errorCode,string $message,public readonly int $httpStatus,public readonly array $details=[]){parent::__construct($message);}
}
final class ManualMutationReceipt
{
    public static function requireToken(mixed $raw): string
    {
        if(!is_string($raw)||preg_match('/^[a-f0-9]{32}$/D',$raw)!==1)throw new ManualMutationReceiptException('invalid_request_id','شناسه درخواست معتبر نیست؛ صفحه را تازه کنید.',422);
        return $raw;
    }
    public static function begin(PDO $pdo,int $uid,string $action,array $input,array $canonical): ?array
    {
        if(!array_key_exists('request_id',$input))return null; // trusted legacy service callers only; HTTP requires it.
        $token=self::requireToken($input['request_id']);
        if(!$pdo->inTransaction())throw new \LogicException('Mutation receipt requires transaction');
        $q=$pdo->prepare("SELECT id FROM users WHERE id=? AND active=1 AND role='admin' FOR UPDATE");$q->execute([$uid]);
        if((int)$q->fetchColumn()!==$uid||$uid<1)throw new ManualMutationReceiptException('forbidden','این عملیات فقط برای مدیر فعال است.',403);
        $key=hash('sha256',$uid.'|'.$action.'|'.$token);
        $fingerprint=hash('sha256',json_encode($canonical,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR));
        $q=$pdo->prepare("SELECT details_json FROM audit_log WHERE entity_type='manual_mutation_receipt' AND entity_id=? AND action=? AND actor_user_id=? ORDER BY id DESC LIMIT 1 FOR UPDATE");$q->execute([$key,$action.'.receipt',$uid]);$raw=$q->fetchColumn();
        $result=null;
        if($raw!==false){$row=json_decode((string)$raw,true,512,JSON_THROW_ON_ERROR);if(!is_array($row)||!isset($row['fingerprint'],$row['result'])||!is_array($row['result']))throw new \RuntimeException('Invalid stored mutation receipt');if(!hash_equals((string)$row['fingerprint'],$fingerprint))throw new ManualMutationReceiptException('idempotency_conflict','این درخواست قبلاً با اطلاعات دیگری ثبت شده است؛ فهرست را بررسی کنید.',409);$result=$row['result'];}
        return ['key'=>$key,'fingerprint'=>$fingerprint,'result'=>$result];
    }
    public static function store(PDO $pdo,int $uid,string $action,?array $receipt,array $result): void
    {
        if($receipt===null)return;
        if(!$pdo->inTransaction()||$receipt['result']!==null)throw new \LogicException('Invalid mutation receipt store');
        $q=$pdo->prepare("INSERT INTO audit_log(actor_user_id,action,entity_type,entity_id,details_json) VALUES(?,?,'manual_mutation_receipt',?,?)");
        $q->execute([$uid,$action.'.receipt',$receipt['key'],json_encode(['fingerprint'=>$receipt['fingerprint'],'result'=>$result],JSON_THROW_ON_ERROR)]);
    }
}
