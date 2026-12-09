<?php
declare(strict_types=1);
namespace Sokna\Local\Domain\Reporting;

use Sokna\Shared\IranTime;

/** Add readable Persian presentation only. Machine-readable worksheet schemas stay immutable. */
final class PersianReportExport
{
    public static function day(mixed $day): string
    {
        $raw=trim((string)($day??''));
        if(!preg_match('/^\d{4}-\d{2}-\d{2}$/D',$raw))return '—';
        $date=\DateTimeImmutable::createFromFormat('!Y-m-d',$raw,new \DateTimeZone('Asia/Tehran'));
        if(!$date||$date->format('Y-m-d')!==$raw)return '—';
        $display=IranTime::display($raw.' 12:00:00');
        return explode(' · ',$display,2)[0];
    }

    /** @return list<array{name:string,headers:list<string>,rows:list<list<mixed>>}> */
    public static function current(array $report): array
    {
        $range=$report['range']??[];$summary=$report['summary']??[];
        $readme=[
            ['موضوع','راهنمای گزارش قابل‌خواندن سکنا'],
            ['بازه از (جلالی)',self::day($range['from']??null)],
            ['بازه تا (جلالی)',self::day($range['to']??null)],
            ['مبنای روز','روز کاری با ساعت مرزی تنظیم‌شده؛ تاریخ میلادی خام در برگه‌های اصلی محفوظ است.'],
            ['واحد مبالغ','تومان؛ اعداد مبالغ در ستون‌های مستقل و بدون ضرب در ده هستند.'],
            ['محدوده','این برگه‌ها نمای خوانا هستند و جایگزین برگه‌های خام تحلیلی نمی‌شوند.'],
            ['اعتبار ارقام','مقادیر ناموجود با خط تیره نمایش داده می‌شوند؛ صفر فقط وقتی در منبع صفر بوده است.'],
        ];
        $metrics=[
            ['net_sales','فروش خالص','تومان','پس از تخفیف و برگشت'],
            ['avg_ticket','میانگین فاکتور نهایی','تومان','تعداد پرداخت‌های آیتمی مبنای فاکتور نیست'],
            ['completed_settlements','عملیات تسویه','عدد','فاکتور نهایی نیست'],
            ['reversals','اسناد برگشتی','عدد',''],
            ['order_count','سفارش‌ها','عدد',''],
            ['cancelled_orders','سفارش‌های لغوشده','عدد',''],
            ['net_expenses','هزینه خالص','تومان',''],
        ];
        $overview=[];
        foreach($metrics as [$key,$label,$unit,$note]){
            $value=array_key_exists($key,$summary)&&is_numeric($summary[$key])?(int)$summary[$key]:'—';
            $overview[]=[$label,$value,$unit,$note];
        }
        $daily=[];
        foreach($report['daily']??[] as $r){
            $d=(string)($r['business_date']??'');
            $daily[]=[self::day($d),$d,self::num($r,'settlement_count'),self::num($r,'net_sales')];
        }
        $top=[];
        foreach($report['top_items']??[] as $i=>$r){
            $top[]=[count($top)+1,(string)($r['item_name']??''),self::num($r,'quantity'),self::num($r,'net_sales')];
        }
        return [
            ['name'=>'راهنمای_فارسی','headers'=>['عنوان','توضیح'],'rows'=>$readme,'column_widths'=>[30,72]],
            ['name'=>'خلاصه_فارسی','headers'=>['شاخص','مقدار','واحد','توضیح'],'rows'=>$overview,'column_widths'=>[36,20,14,58]],
            ['name'=>'فروش_روزانه','headers'=>['روز کاری (جلالی)','روز کاری (میلادی)','عملیات تسویه','فروش خالص (تومان)'],'rows'=>$daily,'column_widths'=>[24,24,20,27]],
            ['name'=>'کالاهای_برتر','headers'=>['رتبه','نام کالا','تعداد خالص','فروش خالص (تومان)'],'rows'=>$top,'column_widths'=>[11,45,18,27]],
        ];
    }

    /** The document subset is derived from already bounded raw rows; never silently sums refunds. */
    public static function analytical(array $sheets,string $from,string $to): array
    {
        $settlements=null;
        foreach($sheets as $sheet)if(($sheet['name']??'')==='Settlements'){$settlements=$sheet;break;}
        $h=array_flip($settlements['headers']??[]);$rows=[];
        if($settlements!==null){
            foreach($settlements['rows']??[] as $r){
                $pick=static function(string $key)use($h,$r):mixed{
                    $i=$h[$key]??null;return $i===null?'—':($r[$i]??'—');
                };
                $date=(string)$pick('business_date');
                $rows[]=[
                    $pick('settlement_id'),$pick('invoice_number'),$pick('table_name_snapshot'),
                    $pick('settlement_kind'),$pick('status'),$pick('total_toman'),
                    self::day($date),$date,self::day($pick('civil_date')),
                ];
            }
        }
        return [
            ['name'=>'راهنمای_فارسی','headers'=>['عنوان','توضیح'],'column_widths'=>[30,72],'rows'=>[
                ['گزارش تحلیلی سکنا','برگه‌های اصلی انگلیسی برای تحلیل ماشینی بدون تغییر نگهداری شده‌اند.'],
                ['از (جلالی)',self::day($from)],['تا (جلالی)',self::day($to)],
                ['مبالغ','تومان؛ ارقام این نما مستقیماً از اسناد اصلی و بدون تبدیل واحد می‌آیند.'],
                ['اسناد تسویه','هر ردیف یک سند است؛ اسناد برگشتی و تسویه‌های آیتمی نباید بدون قواعد حسابداری به‌عنوان فاکتور مستقل جمع شوند.'],
                ['ساعت/روز','روز کاری با روز تقویمی یکسان فرض نشده است.'],
                ['مقادیر نامعلوم','خط تیره به معنی نبود داده است، نه صفر.'],
            ]],
            ['name'=>'اسناد_تسویه','headers'=>['شناسه سند','شماره فاکتور','نام میز','نوع سند','وضعیت','مبلغ سند (تومان)','روز کاری (جلالی)','روز کاری (میلادی)','روز تقویمی (جلالی)'],'rows'=>$rows,'column_widths'=>[18,24,30,22,20,27,24,24,25]],
        ];
    }
    private static function num(array $row,string $key): int|float|string
    {
        return array_key_exists($key,$row)&&is_numeric($row[$key])?$row[$key]+0:'—';
    }
}
