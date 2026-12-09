<?php
declare(strict_types=1);
namespace Sokna\PublicEdge\Backup;

use RuntimeException;
use Generator;

/** Authenticated streaming archive for a private server-side recovery point.
 * No HTTP interface, network transfer or database access in this codec.
 * Input records must come from the already-authorized application service.
 */
final class PublicBackupEnvelope
{
    private const MAGIC="SOKNA-PUBLIC-RECOVERY-V1\n";
    private const LIMIT=8388608;
    private const CHUNK=1048576;

    private static function key(string $root):string
    {
        if(strlen($root)!==32 || !function_exists('sodium_crypto_secretstream_xchacha20poly1305_init_push'))
            throw new RuntimeException('backup_crypto_unavailable');
        return hash_hkdf('sha256',$root,32,'sokna-public-db-recovery-v1');
    }

    private static function write($f,string $b):void
    {
        for($i=0,$n=strlen($b);$i<$n;){
            $w=fwrite($f,substr($b,$i,min(self::CHUNK,$n-$i)));
            if($w===false||$w===0)throw new RuntimeException('backup_write_failed');
            $i+=$w;
        }
    }

    private static function read($f,int $n):string
    {
        $s='';
        while(strlen($s)<$n){
            $b=fread($f,min(self::CHUNK,$n-strlen($s)));
            if($b===false||$b==='')throw new RuntimeException('backup_truncated');
            $s.=$b;
        }
        return $s;
    }

    /** Encrypt records as produced. Publish only after full authenticated readback. */
    public static function seal(string $dir,string $id,string $root,iterable $records,int $limit=536870912):array
    {
        if(!preg_match('/^\d{8}-\d{6}-[a-f0-9]{10}$/D',$id)||$limit<1024||$limit>536870912)
            throw new RuntimeException('backup_identity_invalid');
        clearstatcache(true,$dir);
        if(!is_dir($dir)||is_link($dir)||realpath($dir)!==$dir||(fileperms($dir)&0077)!==0)
            throw new RuntimeException('backup_storage_unsafe');
        $final=$dir.'/'.$id.'.sokna-db';
        if(file_exists($final)||is_link($final))throw new RuntimeException('backup_exists');
        $tmp=$dir.'/'.$id.'.'.bin2hex(random_bytes(6)).'.part';
        $key=self::key($root);
        [$state,$header]=sodium_crypto_secretstream_xchacha20poly1305_init_push($key);
        sodium_memzero($key);
        $f=null;$size=0;$count=0;$hash=hash_init('sha256');
        try {
            $f=fopen($tmp,'xb');
            if(!$f||!chmod($tmp,0600))throw new RuntimeException('backup_write_failed');
            $put=static function(string $b)use($f,&$size,$limit):void{
                if(strlen($b)>$limit-$size)throw new RuntimeException('backup_size_limit');
                self::write($f,$b);$size+=strlen($b);
            };
            $put(self::MAGIC.$header);
            foreach($records as $record){
                if(!is_array($record))throw new RuntimeException('backup_record_invalid');
                $json=json_encode($record,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
                if(strlen($json)>self::LIMIT)throw new RuntimeException('backup_record_limit');
                hash_update($hash,pack('N',strlen($json)).$json);$count++;
                $cipher=sodium_crypto_secretstream_xchacha20poly1305_push($state,$json,$id);
                $put(pack('N',strlen($cipher)).$cipher);
            }
            if($count<1)throw new RuntimeException('backup_empty');
            $digest=hash_final($hash);
            $footer=json_encode(['count'=>$count,'sha256'=>$digest],JSON_THROW_ON_ERROR);
            $cipher=sodium_crypto_secretstream_xchacha20poly1305_push($state,$footer,$id,SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL);
            $put(pack('N',strlen($cipher)).$cipher);
            if(!fflush($f)||!fsync($f))throw new RuntimeException('backup_write_failed');
            fclose($f);$f=null;
            $actual=0;foreach(self::open($tmp,$id,$root) as $_)$actual++;
            if($actual!==$count)throw new RuntimeException('backup_readback_failed');
            $sha=hash_file('sha256',$tmp);
            if(!is_string($sha)||file_exists($final)||is_link($final)||!rename($tmp,$final))
                throw new RuntimeException('backup_publish_failed');
            return ['format'=>'sokna-public-recovery-v1','transaction_id'=>$id,'artifact'=>basename($final),'size'=>$size,'sha256'=>$sha,'records'=>$count,'verified'=>true];
        }finally{
            if(is_resource($f))fclose($f);
            if(is_file($tmp))unlink($tmp);
        }
    }

    /** Validate all records including final authentication tag; consume to EOF before use. */
    public static function open(string $path,string $id,string $root):Generator
    {
        if(!is_file($path)||is_link($path))throw new RuntimeException('backup_missing');
        $key=self::key($root);
        $f=fopen($path,'rb');if(!$f)throw new RuntimeException('backup_missing');
        try{
            if(self::read($f,strlen(self::MAGIC))!==self::MAGIC)throw new RuntimeException('backup_format_invalid');
            $state=sodium_crypto_secretstream_xchacha20poly1305_init_pull(self::read($f,SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_HEADERBYTES),$key);
            sodium_memzero($key);
            $count=0;$hash=hash_init('sha256');
            while(true){
                $len=unpack('N',self::read($f,4))[1];
                $overhead=SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_ABYTES;
                if($len<=$overhead||$len>self::LIMIT+$overhead)throw new RuntimeException('backup_frame_invalid');
                $decoded=sodium_crypto_secretstream_xchacha20poly1305_pull($state,self::read($f,$len),$id);
                if($decoded===false)throw new RuntimeException('backup_authentication_failed');
                [$json,$tag]=$decoded;
                $record=json_decode($json,true,64,JSON_THROW_ON_ERROR);
                if(!is_array($record))throw new RuntimeException('backup_record_invalid');
                if($tag===SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL){
                    if($record!==['count'=>$count,'sha256'=>hash_final($hash)]||$count<1||fread($f,1)!=='')
                        throw new RuntimeException('backup_footer_invalid');
                    return;
                }
                if($tag!==SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_MESSAGE)throw new RuntimeException('backup_tag_invalid');
                hash_update($hash,pack('N',strlen($json)).$json);$count++;yield $record;
            }
        }finally{fclose($f);if(is_string($key))sodium_memzero($key);}
    }
}
