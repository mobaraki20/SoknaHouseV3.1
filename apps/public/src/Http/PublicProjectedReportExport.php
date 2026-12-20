<?php
declare(strict_types=1);
namespace Sokna\PublicEdge\Http;

use Sokna\Local\Domain\Reporting\XlsxWorkbook;
use Sokna\PublicEdge\Core\CanonicalJson;

/** Export the existing, permission-filtered Public projection, not Local raw tables.
 * A bounded historical projection stays useful when the Local heartbeat is lost;
 * neither a successful download nor zero facts certify current financial completeness.
 */
final class PublicProjectedReportExport
{
    private const SUMMARY_KEYS=['net_sales','gross_sales','discount_total','net_tax_amount','sales_without_tax','invoice_count','avg_ticket','completed_settlements','reversals','completed_amount','reversed_amount','cash_net_payment_day','order_count','cancelled_orders','guest_orders','staff_orders','net_expenses'];
    private static function integer(mixed $v): bool
    {return (is_int($v)||is_string($v))&&preg_match('/^-?\d+$/D',(string)$v)===1&&filter_var($v,FILTER_VALIDATE_INT)!==false;}
    private static function day(mixed $v): ?\DateTimeImmutable
    {if(!is_string($v))return null;$d=\DateTimeImmutable::createFromFormat('!Y-m-d',$v);return $d&&$d->format('Y-m-d')===$v?$d:null;}
    /** The returned pin binds selected range, source identity and the precise
     * permitted figures. Re-evaluated at the authenticated download endpoint. */
    public static function admission(array $report,array $meta): ?string
    {
        $pin=(string)($meta['source_version']??'');$from=self::day($report['range']['from']??null);$to=self::day($report['range']['to']??null);
        if(!preg_match('/^[a-f0-9]{64}$/D',$pin)||!$from||!$to||$from>$to||$from->diff($to)->days>365)return null;
        if(!is_bool($meta['stale']??null))return null;
        if($meta['stale']&&!in_array($meta['freshness']['reason']??null,['local_heartbeat_stale','replication_lag','legacy_sync_age'],true))return null;
        foreach(['generated_at','last_sync_at'] as $name){$v=(string)($meta[$name]??'');if($v===''||strtotime($v)===false)return null;}
        if(!self::integer($report['summary']['net_sales']??null)||!is_array($report['daily']??null)||!is_array($report['destinations']??null)||!is_array($report['top_items']??null))return null;
        $daily=[];$sum=0;
        foreach($report['daily'] as $r){
            if(!is_array($r)||!($d=self::day($r['business_date']??null))||$d<$from||$d>$to||isset($daily[$r['business_date']])||!self::integer($r['net_sales']??null)||!self::integer($r['settlement_count']??null)||(int)$r['settlement_count']<0)return null;
            $daily[$r['business_date']]=true;$sum+=(int)$r['net_sales'];if(!is_int($sum))return null;
        }
        if(count($daily)!==$from->diff($to)->days+1||$sum!==(int)$report['summary']['net_sales'])return null;
        $destSum=0;$seen=[];
        foreach($report['destinations'] as $r){
            if(!is_array($r)||!is_string($r['destination']??null)||$r['destination']===''||isset($seen[$r['destination']])||!self::integer($r['net_sales']??null)||!self::integer($r['settlement_count']??null)||(int)$r['settlement_count']<0)return null;
            $seen[$r['destination']]=true;$destSum+=(int)$r['net_sales'];if(!is_int($destSum))return null;
        }
        if($destSum!==$sum||count($report['top_items'])>20)return null;
        foreach($report['top_items'] as $r){if(!is_array($r)||!is_string($r['item_name']??null)||!is_numeric($r['quantity']??null)||!is_finite((float)$r['quantity'])||!self::integer($r['net_sales']??null))return null;}
        foreach(self::SUMMARY_KEYS as $k){$v=$report['summary'][$k]??null;if($v!==null&&!self::integer($v))return null;}
        // Missing or incomplete detail is not silently promoted to full analytical.
        // This contract is explicitly limited even when the report itself is fresh.
        return CanonicalJson::sha256(['schema'=>'public_projected_report_v1','source_version'=>$pin,'range'=>$report['range'],'summary'=>array_intersect_key($report['summary'],array_flip(self::SUMMARY_KEYS)),'daily'=>$report['daily'],'destinations'=>$report['destinations'],'top_items'=>$report['top_items'],'coverage'=>$report['coverage']??null]);
    }
    public static function workbook(array $report,array $meta,string $pin,bool $analytical): string
    {
        $admitted=self::admission($report,$meta);if($admitted===null||!hash_equals($admitted,$pin))throw new \InvalidArgumentException('report_snapshot_not_admitted');
        $range=$report['range'];$summary=$report['summary'];$stale=($meta['stale']??true)===true;
        $number=static fn(array $r,string $k):?int=>self::integer($r[$k]??null)?(int)$r[$k]:null;
        // An itemized settlement may exist before a final invoice is closed.
        // The invoice count is distinct from payment operations; an average with
        // zero or unknown final invoices is undefined, even if a legacy producer
        // sent a numeric placeholder. Match the report UI and preserve true zero
        // averages when one or more final invoices actually exist.
        $invoiceCount=$number($summary,'invoice_count');
        $overview=[];foreach(self::SUMMARY_KEYS as $key){
            $value=$number($summary,$key);
            if($key==='invoice_count'&&$invoiceCount!==null&&$invoiceCount<0)$value=null;
            if($key==='avg_ticket'&&($invoiceCount===null||$invoiceCount<=0))$value=null;
            $overview[]=[$key,$value,in_array($key,['invoice_count','completed_settlements','reversals','order_count','cancelled_orders','guest_orders','staff_orders'],true)?'count':'toman'];
        }
        $notes=[['export_schema','public_projected_report_v1'],['نوع خروجی',$analytical?'تحلیلی محدود Public':'خلاصه همگام‌شده Public'],['محدوده','فقط داده‌های مجاز همگام‌شده؛ فایل تحلیلی کامل Local نیست.'],['از',$range['from']],['تا',$range['to']],['زمان تولید منبع (UTC)',(string)$meta['generated_at']],['آخرین همگام‌سازی (UTC)',(string)$meta['last_sync_at']],['تازگی',$stale?'قدیمی/تازگی تأیید نشده؛ ممکن است تغییرات بعدی موجود نباشد.':'تازگی طبق آخرین بررسی Public'],['علت تازگی',(string)($meta['freshness']['reason']??'unknown')],['پوشش','هر روز بازه در snapshot موجود است؛ خالص روزها و مقصدها با خلاصه تطبیق دارد. پوشش فعلی Local تضمین نمی‌شود.'],['محدودیت','فقط خلاصه، روند روزانه، مقصد و حداکثر ۲۰ کالای برتر. جداول خام، جزئیات حسابرسی، انبار و هزینه کالا در این فایل صادر نمی‌شوند.'],['واحد','تومان؛ فروش بر اساس روز شروع حساب و تسویه بر اساس روز سند.'],['مقدار ناموجود','سلول خالی به معنای مقدار نامعلوم یا تعریف‌نشده است نه صفر.'],['میانگین فاکتور','بر مبنای فاکتور نهایی، نه تعداد عملیات پرداخت؛ اگر تعداد فاکتور نهایی صفر یا نامعلوم باشد، میانگین خالی است.'],['شناسه snapshot',$pin]];
        if(is_string($report['coverage']['message']??null))$notes[]=['یادداشت پوشش منبع',$report['coverage']['message']];
        $sheets=[['name'=>'README','headers'=>['عنوان','توضیح'],'rows'=>$notes,'column_widths'=>[34,72]],['name'=>'Overview','headers'=>['metric_key','raw_value','unit'],'rows'=>$overview],['name'=>'Daily','headers'=>['business_date','settlement_count','net_sales_toman','gross_sales_toman','discount_toman'],'rows'=>array_map(static fn(array $r):array=>[$r['business_date'],(int)$r['settlement_count'],(int)$r['net_sales'],$number($r,'gross_sales'),$number($r,'discount_total')],$report['daily'])],['name'=>'Destinations','headers'=>['destination','settlement_count','net_sales_toman'],'rows'=>array_map(static fn(array $r):array=>[$r['destination'],(int)$r['settlement_count'],(int)$r['net_sales']],$report['destinations'])],['name'=>'Top_Items','headers'=>['item_id','item_name','quantity','net_sales_toman'],'rows'=>array_map(static fn(array $r):array=>[$number($r,'item_id'),$r['item_name'],(float)$r['quantity'],(int)$r['net_sales']],$report['top_items'])]];
        return XlsxWorkbook::build($sheets,['title'=>'SOKNA Public bounded projection','created_at_utc'=>gmdate('Y-m-d\TH:i:s\Z')]);
    }
}
