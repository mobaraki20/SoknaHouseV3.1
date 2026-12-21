<?php
declare(strict_types=1);
namespace Sokna\Shared;

/** Lossless bounded representation of the existing legacy daily item rows.
 * The outer signed model keeps its original byte ceiling. Only server-side
 * consumers unpack this data, after the normal model capability checks.
 */
final class ReportItemArchiveCodec
{
    private const FORMAT='sokna-report-items-zlib-v1';
    private const MAX_RAW=8388608;
    private const MAX_PACKED=900000;
    private const MAX_ROWS=60000;

    private static function memoryLimit(): int
    {
        $raw=trim((string)ini_get('memory_limit'));
        if($raw==='-1')return PHP_INT_MAX;
        if(!preg_match('/^([0-9]+)\s*([KMG]?)$/iD',$raw,$m))return 0;
        $unit=[''=>1,'K'=>1024,'M'=>1048576,'G'=>1073741824][strtoupper($m[2])];
        return (int)min(PHP_INT_MAX,(float)$m[1]*$unit);
    }

    public static function supported(): bool
    {
        return function_exists('gzcompress')&&function_exists('gzuncompress')&&self::memoryLimit()>=134217728;
    }

    private static function enoughMemory(int $bytes,int $count): bool
    {
        return self::supported()&&self::memoryLimit()-memory_get_usage(true)>=$bytes*8+$count*1024+8388608;
    }

    public static function pack(array $rows): ?array
    {
        if(!array_is_list($rows)||count($rows)>self::MAX_ROWS||!function_exists('gzcompress'))return null;
        try{
            $json=json_encode($rows,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_PRESERVE_ZERO_FRACTION|JSON_THROW_ON_ERROR);
            $n=strlen($json);if($n>self::MAX_RAW||!self::enoughMemory($n,count($rows)))return null;
            $packed=gzcompress($json,6);
            if(!is_string($packed)||strlen($packed)>self::MAX_PACKED)return null;
            return ['format'=>self::FORMAT,'count'=>count($rows),'raw_bytes'=>$n,'sha256'=>hash('sha256',$json),'data'=>base64_encode($packed)];
        }catch(\Throwable){return null;}
    }

    public static function rows(array $archive): ?array
    {
        // Original wire contract remains valid for normal-size installations.
        if(array_key_exists('items',$archive))return is_array($archive['items'])&&array_is_list($archive['items'])&&!isset($archive['items_packed'])?$archive['items']:null;
        $x=$archive['items_packed']??null;
        if(!is_array($x)||($x['format']??null)!==self::FORMAT||!is_int($x['count']??null)||$x['count']<0||$x['count']>self::MAX_ROWS
            ||!is_int($x['raw_bytes']??null)||$x['raw_bytes']<2||$x['raw_bytes']>self::MAX_RAW
            ||!is_string($x['sha256']??null)||preg_match('/^[a-f0-9]{64}$/D',$x['sha256'])!==1
            ||!is_string($x['data']??null)||strlen($x['data'])>4*(int)ceil(self::MAX_PACKED/3)
            ||!self::enoughMemory($x['raw_bytes'],$x['count']))return null;
        try{
            $compressed=base64_decode($x['data'],true);
            if(!is_string($compressed)||strlen($compressed)>self::MAX_PACKED)return null;
            // zlib must not inflate beyond the declared, independently bounded length.
            $json=@gzuncompress($compressed,$x['raw_bytes']);
            if(!is_string($json)||strlen($json)!==$x['raw_bytes']||!hash_equals($x['sha256'],hash('sha256',$json)))return null;
            $rows=json_decode($json,true,16,JSON_THROW_ON_ERROR);
            if(!is_array($rows)||!array_is_list($rows)||count($rows)!==$x['count'])return null;
            foreach($rows as $r)if(!is_array($r)||array_is_list($r))return null;
            return $rows;
        }catch(\Throwable){return null;}
    }
}
