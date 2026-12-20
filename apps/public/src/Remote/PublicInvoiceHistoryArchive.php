<?php
declare(strict_types=1);
namespace Sokna\PublicEdge\Remote;

/** Read-only and bounded: absence outside the projection never means absence in Local. */
final class PublicInvoiceHistoryArchive
{
    public static function validated(array $archive,array $meta): bool
    {
        return ($meta['stale']??null)===false && self::snapshotValid($archive,$meta);
    }
    private static function shape(array $archive): bool
    {
        $range=(array)($archive['range']??[]);
        return ($archive['format']??'')==='sokna-public-invoice-history-v1'
          &&($archive['status']??'')==='available' &&($archive['currency']??'')==='IRT'
          &&($archive['basis']??'')==='receipt_business_day_for_archive__session_open_business_day_for_sale'
          &&self::day((string)($range['from']??'')) &&self::day((string)($range['to']??''))
          &&$range['from']<=$range['to']
          &&is_array($archive['rows']??null) &&array_is_list($archive['rows']) &&is_bool($archive['truncated']??null)
          &&(new \DateTimeImmutable($range['from']))->diff(new \DateTimeImmutable($range['to']))->days<90;
    }
    /** Read-only historical snapshot admission; does not certify fresh history or any write. */
    public static function historicalReadAllowed(array $archive,array $meta): bool
    {
        return ($meta['stale']??null)===true&&in_array($meta['freshness']['reason']??null,['local_heartbeat_stale','replication_lag','legacy_sync_age'],true)&&self::snapshotValid($archive,$meta);
    }
    private static function snapshotValid(array $archive,array $meta): bool
    {
        if(!self::shape($archive)||!preg_match('/^[a-f0-9]{64}$/D',(string)($meta['source_version']??'')))return false;
        foreach([$meta['generated_at']??null,$meta['last_sync_at']??null,$archive['generated_at']??null] as $at){if(!is_string($at)||$at===''||strtotime($at)===false)return false;}
        if(count($archive['rows'])>240)return false;
        $seen=[];
        foreach($archive['rows'] as $row){
            if(!is_array($row)||!is_int($row['id']??null)||$row['id']<1||isset($seen[$row['id']])||!self::day((string)($row['receipt_business_date']??''))||$row['receipt_business_date']<$archive['range']['from']||$row['receipt_business_date']>$archive['range']['to']||!in_array($row['status']??null,['completed','reversal'],true))return false;
            foreach(['subtotal','discount','tax_amount','total'] as $key)if(!is_int($row[$key]??null))return false;
            if(!is_array($row['items']??null)||count($row['items'])>100||!is_bool($row['item_lines_complete']??null))return false;
            foreach($row['items'] as $line)if(!is_array($line)||!is_string($line['name']??null)||!is_numeric($line['quantity']??null)||!is_finite((float)$line['quantity'])||!is_int($line['unit_price']??null)||!is_int($line['line_final']??null))return false;
            $seen[$row['id']]=true;
        }
        return true;
    }
    public static function browse(array $archive,string $q='',string $from='',string $to='',int $page=1): ?array
    {
        $range=(array)$archive['range'];
        $from=self::fold(trim($from));$to=self::fold(trim($to));
        if($from!==''&&!self::day($from)||$to!==''&&!self::day($to)||($from!==''&&$to!==''&&$from>$to))return null;
        if(($from!==''&&($from<$range['from']||$from>$range['to']))||($to!==''&&($to<$range['from']||$to>$range['to'])))return null;
        $q=self::fold(substr(trim($q),0,400));$filtered=[];
        foreach($archive['rows'] as $r){if(!is_array($r))continue;
            $day=(string)($r['receipt_business_date']??'');
            if($from!==''&&$day<$from||$to!==''&&$day>$to)continue;
            if($q!==''&&!str_contains(self::fold((string)($r['invoice_number']??'').' '.(string)($r['table_name']??'')),$q))continue;
            // Never transfer line items in a list response.
            $filtered[]=array_diff_key($r,['items'=>true]);
        }
        $page=max(1,min(1000,$page));$perPage=20;$total=count($filtered);
        return ['rows'=>array_slice($filtered,($page-1)*$perPage,$perPage),
          'pagination'=>['page'=>$page,'page_size'=>$perPage,'projected_matches'=>$total,'has_more'=>$total>$page*$perPage],
          'coverage'=>['from'=>$range['from'],'to'=>$range['to'],'truncated'=>$archive['truncated'],
          'scope'=>'projected_receipts_only','as_of'=>(string)($archive['generated_at']??'')]];
    }
    public static function detail(array $archive,int $id): ?array
    {
        if($id<1)return null;
        foreach($archive['rows'] as $r)if(is_array($r)&&(int)($r['id']??0)===$id)return $r;
        return null;
    }
    private static function day(string $day):bool
    {return preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D',$day,$m)===1&&checkdate((int)$m[2],(int)$m[3],(int)$m[1]);}
    private static function fold(string $x):string
    {$x=strtr($x,['۰'=>'0','۱'=>'1','۲'=>'2','۳'=>'3','۴'=>'4','۵'=>'5','۶'=>'6','۷'=>'7','۸'=>'8','۹'=>'9','٠'=>'0','١'=>'1','٢'=>'2','٣'=>'3','٤'=>'4','٥'=>'5','٦'=>'6','٧'=>'7','٨'=>'8','٩'=>'9','ي'=>'ی','ك'=>'ک']);
      return function_exists('mb_strtolower')?mb_strtolower($x,'UTF-8'):strtolower($x);}
}
