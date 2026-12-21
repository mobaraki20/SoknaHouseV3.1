<?php
declare(strict_types=1);
namespace Sokna\Local\Domain\Integrations;

/** House API 2.1: charges belong to a reservation, not an individual room in a multi-room reservation.
 * Never infer a room identity from display text. Local keeps its richer immutable invoice.
 */
final class HouseChargeContract21
{
    public static function reservation(array $response,string $code): array
    {
        $r=$response['payload']['reservation']??null;
        if(($response['success']??false)!==true||!is_array($r)||($r['charge_allowed']??null)!==true
            ||!is_string($r['reservation_code']??null)||!hash_equals($code,$r['reservation_code']))
            throw new IntegrationStateConflict('house_reservation_unverified','رزرو و امکان ثبت هزینه باید از اقامتگاه تأیید شود.',409);
        $rooms=$r['room_names']??null;
        if(!is_array($rooms)||!array_is_list($rooms)||count($rooms)!==1||!is_string($rooms[0])||trim($rooms[0])==='')
            throw new IntegrationStateConflict('house_room_identity_unsupported','قرارداد اقامتگاه اتاق مستقل این رزرو را مشخص نمی‌کند.',409);
        $guest=$r['guest_name']??null;
        if(!is_string($guest)||trim($guest)==='')throw new IntegrationStateConflict('house_guest_unverified','نام مهمان از اقامتگاه تأیید نشد.',409);
        return ['reservation_code'=>$code,'guest_name'=>$guest,'room_name'=>$rooms[0],'phone_hint'=>(string)($r['phone_hint']??$r['masked_mobile']??'')];
    }
    public static function selection(array $rows): array
    {
        $out=[];
        if(!array_is_list($rows)||count($rows)>200)throw new IntegrationException('invalid_selection','اقلام انتقال معتبر نیست.',422);
        foreach($rows as $r){
            if(!is_array($r)||!is_int($r['order_item_id']??null)||!is_int($r['quantity']??null)||$r['order_item_id']<1||$r['quantity']<1||$r['quantity']>1000)
                throw new IntegrationException('invalid_selection','اقلام انتقال معتبر نیست.',422);
            $id=$r['order_item_id'];$out[$id]=($out[$id]??0)+$r['quantity'];
            if($out[$id]>1000)throw new IntegrationException('invalid_selection','تعداد اقلام انتقال معتبر نیست.',422);
        }
        if(!$out)throw new IntegrationException('selection_required','اقلام انتقال را انتخاب کن.',422);
        ksort($out,SORT_NUMERIC);return array_map(static fn($id,$qty)=>['order_item_id'=>$id,'quantity'=>$qty],array_keys($out),array_values($out));
    }
    public static function wireSnapshot(array $snapshot): array
    {
        if(!in_array($snapshot['version']??null,[2,3],true)||!is_array($snapshot['items']??null)||count($snapshot['items'])<1||count($snapshot['items'])>200)
            throw new IntegrationStateConflict('house_invoice_unsupported','ساختار فاکتور با قرارداد اقامتگاه سازگار نیست.',409);
        $taxAware=$snapshot['version']===3;
        foreach($snapshot['items'] as &$item){
            // These extensions are retained in the Cafe invoice; API 2.1 rejects them on the wire.
            unset($item['discount_components'],$item['bundle_components']);
            if($taxAware){
                $base=$item['taxable_amount'];$rate=$item['tax_rate_bps'];
                $tax=intdiv($base,10000)*$rate+intdiv(($base%10000)*$rate+5000,10000);
                if($tax!==$item['tax_amount'])throw new IntegrationStateConflict('house_tax_allocation_unsupported','گرد کردن مالیات این بخش در قرارداد فعلی اقامتگاه قابل ثبت نیست؛ مبلغ تغییر داده نشد.',409);
            }
        }
        unset($item);
        if($snapshot['paid_before']+$snapshot['total']+$snapshot['remaining_after']!==$snapshot['account_total'])
            throw new IntegrationStateConflict('house_invoice_total_mismatch','جمع فاکتور انتقال معتبر نیست.',409);
        ksort($snapshot,SORT_STRING);return $snapshot;
    }
    public static function confirmed(array $result,string $external,string $status,?string $original=null): bool
    {
        $r=$result['payload']??null;
        return ($result['success']??false)===true&&is_array($r)&&($r['status']??null)===$status
            &&($r['external_order_id']??null)===$external&&is_string($result['transaction_id']??null)&&trim($result['transaction_id'])!==''
            &&($original===null||($result['original_transaction_id']??null)===$original);
    }
}
