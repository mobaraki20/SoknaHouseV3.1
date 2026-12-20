<?php
declare(strict_types=1);
namespace Sokna\PublicEdge\Http;

/** Read-only range aggregation from Local-authoritative daily projection.
 * No invented business events; detailed modules unavailable for unprojected ranges.
 */
final class PublicReportArchiveRange
{
    public static function aggregate(array $projection,string $from,string $to): ?array
    {
        if(!preg_match('/^\d{4}-\d{2}-\d{2}$/D',$from)||!preg_match('/^\d{4}-\d{2}-\d{2}$/D',$to))return null;
        $a=\DateTimeImmutable::createFromFormat('!Y-m-d',$from);$b=\DateTimeImmutable::createFromFormat('!Y-m-d',$to);
        if(!$a||!$b||$a->format('Y-m-d')!==$from||$b->format('Y-m-d')!==$to||$a>$b||$a->diff($b)->days>365)return null;
        $archive=$projection['archive']??null;
        if(!is_array($archive)||!is_array($archive['summary']??null)||!is_array($archive['sales']??null)
            ||!is_array($archive['destinations']??null))return null;
        $itemRows=\Sokna\Shared\ReportItemArchiveCodec::rows($archive);if($itemRows===null)return null;
        $first=(string)($archive['from']??'');$last=(string)($archive['to']??'');
        if(!self::validDay($first)||!self::validDay($last)||$first>$last||$from<$first||$to>$last)return null;
        // A date range is trustworthy only when Local authored one unique,
        // numeric sales row AND summary row for EVERY business day in the range.
        // Missing rows, duplicates or contradictions must never become a zero.
        $summaryFacts=self::dailyFacts($archive['summary'],$from,$to,'summary');
        $salesFacts=self::dailyFacts($archive['sales'],$from,$to,'sales');
        $cashTag=$archive['cash_basis']??null;
        if($cashTag!==null&&$cashTag!=='settlement_record_business_date_v1')return null;
        $cashBasis=$cashTag==='settlement_record_business_date_v1';
        $cashFacts=$cashBasis&&is_array($archive['cash_daily']??null)
            ?self::dailyFacts($archive['cash_daily'],$from,$to,'cash'):null;
        if($summaryFacts===null||$salesFacts===null||($cashBasis&&$cashFacts===null))return null;
        $between=static fn(array $r):bool=>isset($r['date'])&&is_string($r['date'])&&$r['date']>=$from&&$r['date']<=$to;
        $summary=['net_sales'=>0,'completed_settlements'=>0,'reversals'=>0,'avg_ticket'=>0,
            'order_count'=>0,'cancelled_orders'=>0,'guest_orders'=>0,'staff_orders'=>0,
            'net_expenses'=>0,'waiter_calls'=>0,'completed_waiter_calls'=>0];
        $daily=[];
        // Both authoritative daily series must agree; legacy omission is unknown, never zero.
        $optionalTotals=['gross_sales'=>0,'discount_total'=>0];
        $completedAmount=0;$reversedAmount=0;
        $invoicesKnown=($archive['invoice_basis']??null)==='closed_table_session_open_business_day_v1';
        $invoiceCount=0;$closedInvoiceTotal=0;
        for($day=$a;$day<=$b;$day=$day->modify('+1 day')){
            $date=$day->format('Y-m-d');
            if(!isset($summaryFacts[$date],$salesFacts[$date]))return null;
            $r=$summaryFacts[$date];$fact=$salesFacts[$date];
            if((int)$r['net_sales']!==(int)$fact['net_sales']
                ||(int)$r['completed_settlements']!==(int)$fact['completed_settlements']
                ||(int)$r['reversals']!==(int)$fact['reversals']
                ||(int)$r['completed_sales']!==(int)$fact['completed_sales'])return null;
            foreach($summary as $key=>$_)if($key!=='avg_ticket'&&(!$cashBasis||!in_array($key,['completed_settlements','reversals'],true))){
                // RemoteArchive emits the remaining summary facts sparsely.
                // Financial facts above are always present and verified.
                $v=$r[$key]??0;
                if(!self::integerFact($v))return null;
                $summary[$key]+=(int)$v;
            }
            if($cashBasis){
                $cash=$cashFacts[$date]??null;
                if($cash===null)return null;
                $summary['completed_settlements']+=(int)$cash['completed_settlements'];
                $summary['reversals']+=(int)$cash['reversals'];
                $completedAmount+=(int)$cash['completed_amount'];
                $reversedAmount+=(int)$cash['reversed_amount'];
            }
            if($invoicesKnown){
                // Never substitute completed payment records for final invoices.
                if(!self::integerFact($r['invoice_count']??null)
                    ||!self::integerFact($r['closed_invoice_total']??null)
                    ||(int)$r['invoice_count']<0
                    ||((int)$r['invoice_count']===0&&(int)$r['closed_invoice_total']!==0))return null;
                $invoiceCount+=(int)$r['invoice_count'];
                $closedInvoiceTotal+=(int)$r['closed_invoice_total'];
            }
            $dailyRow=['business_date'=>$date,'settlement_count'=>$cashBasis?(int)$cash['settlement_count']:(int)$fact['settlement_count'],
                'net_sales'=>(int)$fact['net_sales']];
            foreach($optionalTotals as $key=>$sum){
                $left=$r[$key]??null;$right=$fact[$key]??null;
                if(($left!==null&&!self::integerFact($left))||($right!==null&&!self::integerFact($right)))return null;
                if($left!==null&&$right!==null&&(int)$left!==(int)$right)return null;
                $value=$left!==null&&$right!==null?(int)$left:null;
                $dailyRow[$key]=$value;
                if($sum===null||$value===null){$optionalTotals[$key]=null;continue;}
                $next=$sum+$value;if(!is_int($next))return null;$optionalTotals[$key]=$next;
            }
            $daily[]=$dailyRow;
        }
        // Legacy archives do not contain invoices by closed table session;
        // a plausible-looking payment-derived average would be incorrect.
        $summary=array_replace($summary,$optionalTotals);
        $summary['invoice_count']=$invoicesKnown?$invoiceCount:null;
        $summary['avg_ticket']=$invoicesKnown&&$invoiceCount>0
            ?(int)round($closedInvoiceTotal/$invoiceCount):null;
        $summary['sales_date_basis']='table_session_open_business_date';
        $summary['cash_date_basis']=$cashBasis?'settlement_record_business_date':'legacy_sale_day_not_cash';
        if($cashBasis){
            $summary['completed_amount']=$completedAmount;
            $summary['reversed_amount']=$reversedAmount;
            $summary['cash_net_payment_day']=$completedAmount-$reversedAmount;
        }
        $summary['avg_ticket_basis']=$invoicesKnown
            ?'mean_net_closed_table_session_open_day':'unknown_from_legacy_archive';
        $destinationMap=[];foreach($archive['destinations'] as $r){
            if(!is_array($r)||!self::validDay((string)($r['date']??'')))return null;
            if(!$between($r))continue;
            $key=trim((string)($r['destination']??''));
            if($key===''||!self::integerFact($r['settlement_count']??null)
                ||(int)$r['settlement_count']<0||!self::integerFact($r['net_sales']??null))return null;
            $destinationMap[$key]['destination']=$key;
            $destinationMap[$key]['settlement_count']=($destinationMap[$key]['settlement_count']??0)+(int)$r['settlement_count'];
            $destinationMap[$key]['net_sales']=($destinationMap[$key]['net_sales']??0)+(int)$r['net_sales'];
        }
        $itemMap=[];foreach($itemRows as $r){
            if(!is_array($r)||!self::validDay((string)($r['date']??'')))return null;
            if(!$between($r))continue;
            $name=trim((string)($r['item_name']??''));if($name==='')return null;
            // New projections carry the immutable settlement item identifier.
            // Historic projections without it remain explicit name-only data;
            // we do not invent a product identity for the older archive.
            $rawId=$r['item_id']??null;
            if($rawId!==null&&(!self::integerFact($rawId)||(int)$rawId<1))return null;
            $id=$rawId===null?null:(int)$rawId;
            // Known IDs are stable across rename: do not split the same SKU
            // by its display-name snapshot. NULL-ID legacy facts must remain
            // name-only because their actual identity cannot be recovered.
            $key=$id===null?'legacy-name:'.$name:'item:'.$id;
            if(!isset($itemMap[$key]))$itemMap[$key]=['item_id'=>$id,'item_name'=>$name,'quantity'=>0.0,'net_sales'=>0];
            elseif($id!==null&&strcmp($name,(string)$itemMap[$key]['item_name'])>0)
                $itemMap[$key]['item_name']=$name; // deterministic representative, not a historical rename claim
            if(!is_numeric($r['quantity']??null)||!self::integerFact($r['net_sales']??null))return null;
            $itemMap[$key]['quantity']+=(float)$r['quantity'];
            $itemMap[$key]['net_sales']+=(int)$r['net_sales'];
        }
        $destinations=array_values($destinationMap);usort($destinations,static fn($x,$y)=>$y['net_sales']<=>$x['net_sales']);
        $top=array_values($itemMap);usort($top,static fn($x,$y)=>$y['net_sales']<=>$x['net_sales']);
        return ['range'=>['from'=>$from,'to'=>$to],'summary'=>$summary,'daily'=>$daily,
            'destinations'=>$destinations,'top_items'=>array_slice($top,0,20),'available_sections'=>['overview','trends'],
            'generated_at'=>(string)($projection['generated_at']??''),
            'coverage'=>['partial'=>true,'message'=>'خلاصه، مقصد تسویه و روند این بازه از آرشیو روزانهٔ همگام‌شده محاسبه شده‌اند؛ تحلیل‌های تفصیلی خارج از بازهٔ اصلی هنوز در Public موجود نیستند.']];
    }

    private static function validDay(string $day): bool
    {
        if(preg_match('/^\d{4}-\d{2}-\d{2}$/D',$day)!==1)return false;
        $date=\DateTimeImmutable::createFromFormat('!Y-m-d',$day);
        return $date!==false&&$date->format('Y-m-d')===$day;
    }

    private static function integerFact(mixed $value): bool
    {
        return (is_int($value)||is_string($value))
            &&preg_match('/^-?\d+$/D',(string)$value)===1
            &&filter_var($value,FILTER_VALIDATE_INT)!==false;
    }

    /** @return array<string,array<string,mixed>>|null */
    private static function dailyFacts(array $rows,string $from,string $to,string $kind): ?array
    {
        $required=$kind==='sales'
            ?['net_sales','settlement_count','completed_settlements','reversals','completed_sales']
            :($kind==='cash'
                ?['settlement_count','completed_settlements','reversals','completed_amount','reversed_amount']
                :['net_sales','completed_settlements','reversals','completed_sales']);
        $index=[];
        foreach($rows as $row){
            if(!is_array($row)||!self::validDay((string)($row['date']??'')))return null;
            $day=$row['date'];
            if($day<$from||$day>$to)continue;
            if(isset($index[$day]))return null;
            foreach($required as $name){
                if(!array_key_exists($name,$row)||!self::integerFact($row[$name]))return null;
            }
            if((int)$row['completed_settlements']<0||(int)$row['reversals']<0)return null;
            if($kind==='cash'){
                if((int)$row['settlement_count']<0
                    ||(int)$row['settlement_count']!==(int)$row['completed_settlements']+(int)$row['reversals']
                    ||(int)$row['completed_amount']<0||(int)$row['reversed_amount']<0)return null;
            }elseif((int)$row['completed_sales']<0
                ||(int)$row['completed_sales']<(int)$row['net_sales'])return null;
            if($kind==='sales'){
                if((int)$row['settlement_count']<0
                    ||(int)$row['settlement_count']!==(int)$row['completed_settlements']+(int)$row['reversals'])return null;
            }
            $index[$day]=$row;
        }
        return $index;
    }
}
