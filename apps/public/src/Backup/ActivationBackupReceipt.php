<?php
declare(strict_types=1);

namespace Sokna\PublicEdge\Backup;
use RuntimeException;

/** Lab candidate: the caller persists the sealed string in the existing journal. */
final class ActivationBackupReceipt
{
    private const MAP = ['transaction_id','source_version','target_version','source_tree','target_tree','package_sha256','file_recovery_id'];

    private static function context(array $input): array
    {
        if (count($input)!==count(self::MAP)) throw new RuntimeException('receipt_invalid_context');
        $out=[];
        foreach (self::MAP as $k) {
            $v=$input[$k]??null;
            $pattern=match($k){
                'transaction_id'=>'/\A[0-9]{8}-[0-9]{6}-[a-f0-9]{10}\z/',
                'source_tree','target_tree','package_sha256'=>'/\A[a-f0-9]{64}\z/',
                default=>'/\A[A-Za-z0-9_.-]{1,160}\z/'
            };
            if(!is_string($v)||!preg_match($pattern,$v))throw new RuntimeException('receipt_invalid_context');
            $out[$k]=$v;
        }
        return $out;
    }

    private static function mac(string $payload,string $key): string
    {
        if(strlen($key)!==32)throw new RuntimeException('receipt_invalid_key');
        return hash_hmac('sha256',"sokna-public-activation-receipt-v1\0".$payload,$key);
    }

    private static function archive(string $dir,array $c,array $r,string $key): array
    {
        if(realpath($dir)!==$dir||!is_dir($dir)||is_link($dir)||(fileperms($dir)&0077)!==0)
            throw new RuntimeException('receipt_invalid_storage');
        $name=$c['transaction_id'].'.sokna-db';
        if(($r['format']??null)!=='sokna-public-recovery-v1'||($r['verified']??null)!==true
            ||($r['transaction_id']??null)!==$c['transaction_id']||($r['artifact']??null)!==$name
            ||!is_int($r['size']??null)||$r['size']<1||$r['size']>536870912
            ||!is_int($r['records']??null)||$r['records']<1||!is_string($r['sha256']??null))
            throw new RuntimeException('receipt_invalid_archive');
        $path=$dir.'/'.$name;clearstatcache(true,$path);
        if(!is_file($path)||is_link($path)||(fileperms($path)&0077)!==0||filesize($path)!==$r['size'])
            throw new RuntimeException('receipt_archive_mismatch');
        $sha=hash_file('sha256',$path);
        if(!is_string($sha)||!hash_equals($r['sha256'],$sha))
            throw new RuntimeException('receipt_archive_mismatch');
        $first=null;$last=null;$count=0;
        foreach(PublicBackupEnvelope::open($path,$c['transaction_id'],$key) as $record) {
            if($count++===0)$first=$record['kind']??null;
            $last=$record['kind']??null;
        }
        if($first!=='schema'||$last!=='complete'||$count!==$r['records'])
            throw new RuntimeException('receipt_archive_incomplete');
        return ['format'=>$r['format'],'transaction_id'=>$r['transaction_id'],'artifact'=>$name,
            'size'=>$r['size'],'sha256'=>$sha,'records'=>$count,'verified'=>true];
    }

    /** Proof is produced only by real isolated restore. Bind it to the same
     * authenticated archive and activation context, never a free boolean. */
    private static function restoreProof(array $proof,array $archive):array
    {
        $expected=['format','archive_sha256','schema_sha256','data_sha256','tables','rows','migrations','foreign_keys','verified'];
        if(array_keys($proof)!==$expected||$proof['format']!=='sokna-public-isolated-restore-proof-v1'||$proof['verified']!==true||!is_string($proof['archive_sha256'])||!hash_equals($archive['sha256'],$proof['archive_sha256']))throw new RuntimeException('receipt_restore_proof_invalid');
        foreach(['schema_sha256','data_sha256'] as $k)if(!is_string($proof[$k])||!preg_match('/\A[a-f0-9]{64}\z/D',$proof[$k]))throw new RuntimeException('receipt_restore_proof_invalid');
        foreach(['tables','rows','migrations','foreign_keys'] as $k)if(!is_int($proof[$k])||$proof[$k]<0)throw new RuntimeException('receipt_restore_proof_invalid');
        if($proof['tables']<1||$proof['migrations']<1||$proof['rows']<$proof['migrations'])throw new RuntimeException('receipt_restore_proof_invalid');
        return $proof;
    }

    public static function seal(string $dir,array $context,array $archive,string $key,?array $restore=null): string
    {
        $c=self::context($context);
        $a=self::archive($dir,$c,$archive,$key);
        $payload=json_encode(['context'=>$c,'archive'=>$a]+($restore===null?[]:['restore'=>self::restoreProof($restore,$a)]),JSON_THROW_ON_ERROR);
        return self::mac($payload,$key).'.'.base64_encode($payload);
    }

    /** Re-check protected journal and archive before a new commit/DDL attempt. */
    public static function verify(string $dir,array $expected,string $sealed,string $key,bool $requireRestore=false): ?array
    {
        if(strlen($sealed)>8192)throw new RuntimeException('receipt_invalid');
        $parts=explode('.',$sealed,2);
        $payload=count($parts)===2?base64_decode($parts[1],true):false;
        if(!is_string($payload)||!hash_equals(self::mac($payload,$key),$parts[0]))
            throw new RuntimeException('receipt_authentication_failed');
        $r=json_decode($payload,true,8,JSON_THROW_ON_ERROR);
        $c=self::context($expected);
        if(($r['context']??null)!==$c||!is_array($r['archive']??null))
            throw new RuntimeException('receipt_context_mismatch');
        $a=self::archive($dir,$c,$r['archive'],$key);
        if(!array_key_exists('restore',$r)){if($requireRestore)throw new RuntimeException('receipt_restore_proof_required');return null;}
        if(!is_array($r['restore']))throw new RuntimeException('receipt_restore_proof_invalid');
        return self::restoreProof($r['restore'],$a);
    }
}
