<?php
declare(strict_types=1);
namespace Sokna\PublicEdge\Remote;

/** Aggregate authoritative Local daily SKU facts for a Public Staff user. */
final class PublicItemSalesArchive
{
    public static function validated(array $data,array $meta): bool
    {
        if(($meta['stale']??true)!==false||($data['format']??'')!=='sokna-item-sales-daily-archive-v1'
          ||($data['status']??'')!=='available'||($data['basis']??'')!=='completed_and_reversal_settlement_lines_by_item_id_snapshot_session_open_day'
          ||($data['currency']??null)!=='IRT'||($data['excludes']??null)!=='unpaid_open_orders')return false;
        $range=(array)($data['range']??[]);
        $first=(string)($range['from']??'');$last=(string)($range['to']??'');
        $vformat=$data['variant_history_format']??null;
        if($vformat!==null&&($vformat!=='sokna-item-sales-variant-history-v1'
           ||!is_array($data['variant_history_daily']??null)))return false;
        if($vformat===null&&array_key_exists('variant_history_daily',$data))return false;
        return self::day($first)&&self::day($last)&&$first<=$last
          &&is_array($data['catalog']??null)&&is_array($data['families']??null)
          &&is_array($data['members']??null)&&is_array($data['daily']??null);
    }
    public static function lookup(array $data,string $q): array
    {
        $q=self::fold(trim($q));if($q==='')return [];
        $result=[];foreach($data['catalog'] as $r){if(!is_array($r))continue;
            if(str_contains(self::fold((string)($r['name']??'').' '.(string)($r['item_code']??'')),$q)){
                $result[]=['id'=>(int)$r['id'],'name'=>(string)$r['name'],'item_code'=>(string)($r['item_code']??'')];
                if(count($result)>=40)break;
            }
        }return $result;
    }
    /** Search the bounded synced catalog; never infer a financial total from a text search alone. */
    public static function keywordIds(array $data,string $query): ?array
    {
        $query=self::fold(trim($query));
        $length=preg_match_all('/./us',$query);
        if($length===false||$length<2||$length>60)return null;
        $ids=[];foreach($data['catalog'] as $row){if(!is_array($row))continue;
          if(str_contains(self::fold((string)($row['name']??'')),$query)){
             $id=(int)($row['id']??0);if($id>0)$ids[$id]=$id;
             if(count($ids)>300)return null;
          }
        }
        return array_values($ids);
    }
    public static function groups(array $data): array
    {
        $categories=[];$families=[];$count=[];
        foreach($data['catalog'] as $r){if(!is_array($r))continue;
          $c=(int)($r['category_id']??0);if($c<=0)continue;
          if(!isset($categories[$c]))$categories[$c]=['id'=>$c,'name'=>(string)($r['category_name']??''),'item_count'=>0];
          $categories[$c]['item_count']++;
        }
        foreach($data['members'] as $m){if(!is_array($m))continue;$fid=(int)($m['family_id']??0);
          $count[$fid]=($count[$fid]??0)+1;}
        foreach($data['families'] as $f){if(!is_array($f))continue;$fid=(int)$f['id'];
          $families[]=['id'=>$fid,'name'=>(string)$f['name'],'category_id'=>(int)$f['category_id'],'item_count'=>$count[$fid]??0];}
        return ['categories'=>array_values($categories),'families'=>$families,'source'=>'current_catalog_membership'];
    }
    public static function groupIds(array $data,string $type,int $id): array
    {
        if($id<=0||!in_array($type,['category','family'],true))return [];
        $ids=[];
        if($type==='category')foreach($data['catalog'] as $i){if(is_array($i)&&(int)($i['category_id']??0)===$id)$ids[]=(int)$i['id'];}
        else foreach($data['members'] as $m){if(is_array($m)&&(int)($m['family_id']??0)===$id)$ids[]=(int)$m['item_id'];}
        return array_values(array_unique(array_filter($ids,static fn(int $x):bool=>$x>0)));
    }
    public static function groupName(array $data,string $type,int $id): string
    {
        $rows=$type==='category'?self::groups($data)['categories']:$data['families'];
        foreach($rows as $r)if(is_array($r)&&(int)($r['id']??0)===$id)return (string)($r['name']??'');
        return '';
    }
    public static function report(array $data,string $from,string $to,array $ids,?array $group=null): ?array
    {
        $range=(array)($data['range']??[]);
        $rangeFrom=(string)($range['from']??'');$rangeTo=(string)($range['to']??'');
        if(($data['currency']??null)!=='IRT'||($data['excludes']??null)!=='unpaid_open_orders'
          ||!self::day($rangeFrom)||!self::day($rangeTo)||$rangeFrom>$rangeTo
          ||!self::day($from)||!self::day($to)||$from>$to
          ||$from<$rangeFrom||$to>$rangeTo
          ||!is_array($data['catalog']??null)||!is_array($data['daily']??null)
          ||!is_array($data['families']??null)||!is_array($data['members']??null))return null;
        $ids=array_values(array_unique(array_filter(array_map('intval',$ids),static fn(int $id):bool=>$id>0)));
        if(!$ids||count($ids)>300)return null;
        $vformat=$data['variant_history_format']??null;
        $hasHistoricalVariants=$vformat==='sokna-item-sales-variant-history-v1';
        if(($vformat!==null&&!$hasHistoricalVariants)
           ||($hasHistoricalVariants&&!is_array($data['variant_history_daily']??null))
           ||(!$hasHistoricalVariants&&array_key_exists('variant_history_daily',$data)))return null;
        $catalog=[];foreach($data['catalog'] as $row)if(is_array($row))$catalog[(int)($row['id']??0)]=$row;
        // SQL snapshots can preserve paid lines for an item deleted from the
        // current catalog. The original item name is not recoverable here;
        // present an explicit historical placeholder instead of dropping its sales.
        $historicalIds=[];
        foreach($data['daily'] as $fact){
            if(!is_array($fact)||!self::day((string)($fact['day']??'')))return null;
            $item=filter_var($fact['item_id']??null,FILTER_VALIDATE_INT);
            if($item===false||$item<=0)return null;
            $historicalIds[$item]=true;
        }
        foreach($ids as $id)if(!isset($catalog[$id])&&!isset($historicalIds[$id]))return null;
        // The current catalog hierarchy must survive the Local -> Public
        // projection. Do not JOIN family membership into daily sales facts:
        // one product may belong to several families and must be counted once.
        $familyNames=[];foreach($data['families'] as $family){
            if(!is_array($family))continue;
            $id=(int)($family['id']??0);
            if($id>0)$familyNames[$id]=(string)($family['name']??'');
        }
        $familiesByItem=[];
        foreach($data['members'] as $membership){
            if(!is_array($membership))continue;
            $item=(int)($membership['item_id']??0);$fid=(int)($membership['family_id']??0);
            if($item<=0||$fid<=0||!isset($catalog[$item],$familyNames[$fid]))continue;
            $familiesByItem[$item][$fid]=['id'=>$fid,'name'=>$familyNames[$fid]];
        }
        $byId=array_fill_keys($ids,['quantity'=>0,'gross'=>0,'discount'=>0,'net_sales'=>0]);
        foreach($data['daily'] as $row){if(!is_array($row))continue;
            $day=(string)($row['day']??'');$id=(int)($row['item_id']??0);
            if($day<$from||$day>$to||!isset($byId[$id]))continue;
            // SQL monetary facts are integer toman. Never promote them to
            // IEEE-754 floats: totals above 2^53 would silently lose tomans.
            foreach(['gross','discount','net_sales'] as $field){
                $amount=filter_var($row[$field]??null,FILTER_VALIDATE_INT);
                if($amount===false)return null;
                $sum=$byId[$id][$field]+$amount;
                if(!is_int($sum))return null; // PHP integer overflow is a float.
                $byId[$id][$field]=$sum;
            }
            $quantity=$row['quantity']??null;
            if(!is_int($quantity)&&!is_float($quantity)&&!(is_string($quantity)&&is_numeric($quantity)))return null;
            $quantity=(float)$quantity;
            if(!is_finite($quantity))return null;
            $sum=$byId[$id]['quantity']+$quantity;
            if(!is_finite((float)$sum))return null;
            $byId[$id]['quantity']=$sum;
        }
        $historicalVariants=[];
        if($hasHistoricalVariants){
            $variantSum=[];
            foreach($ids as $id)$variantSum[$id]=['quantity'=>0.0,'net_sales'=>0];
            $variantMap=[];
            foreach($data['variant_history_daily'] as $h){
                if(!is_array($h)||!self::day((string)($h['day']??'')))return null;
                $id=filter_var($h['item_id']??null,FILTER_VALIDATE_INT);
                if($id===false||$id<=0)return null;
                $day=(string)$h['day'];
                if($day<$from||$day>$to||!isset($variantSum[$id]))continue;
                $net=filter_var($h['net_sales']??null,FILTER_VALIDATE_INT);
                $quantity=$h['quantity']??null;
                if($net===false||(!is_int($quantity)&&!is_float($quantity)&&!(is_string($quantity)&&is_numeric($quantity)))
                   ||!is_finite((float)$quantity))return null;
                $newNet=$variantSum[$id]['net_sales']+$net;
                $newQty=$variantSum[$id]['quantity']+(float)$quantity;
                if(!is_int($newNet)||!is_finite($newQty))return null;
                $variantSum[$id]=['quantity'=>$newQty,'net_sales'=>$newNet];
                $quality=(string)($h['snapshot_quality']??'unknown');
                if(!in_array($quality,['exact_order','migrated_current','not_applicable','unknown'],true))$quality='unknown';
                $familyId=(int)($h['family_id']??0);
                $familyName=trim((string)($h['family_name']??''));
                $label=trim((string)($h['variant_label']??''));
                if(in_array($quality,['exact_order','migrated_current'],true)&&($familyId<=0||$familyName===''||$label===''))$quality='unknown';
                $hasFamily=in_array($quality,['exact_order','migrated_current'],true);
                $row=['family_id'=>$hasFamily?$familyId:null,'family_key'=>$hasFamily?(string)($h['family_key']??''):null,
                      'family_name'=>$hasFamily?$familyName:'','variant_label'=>$hasFamily?$label:'',
                      'snapshot_quality'=>$quality];
                $key=json_encode($row,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
                if(!isset($variantMap[$id][$key]))$variantMap[$id][$key]=$row+['quantity'=>0.0,'net_sales'=>0];
                $cell=&$variantMap[$id][$key];
                $cell['quantity']+=(float)$quantity;$cell['net_sales']+=$net;
                if(!is_int($cell['net_sales'])||!is_finite($cell['quantity']))return null;
                unset($cell);
            }
            foreach($ids as $id){
                if($variantSum[$id]['net_sales']!==$byId[$id]['net_sales']
                   ||abs($variantSum[$id]['quantity']-(float)$byId[$id]['quantity'])>0.000001)return null;
                $historicalVariants[$id]=array_values($variantMap[$id]??[]);
            }
        }
        $rows=[];$total=['quantity'=>0,'gross'=>0,'discount'=>0,'net_sales'=>0];
        foreach($ids as $id){$c=$catalog[$id]??null;$vals=$byId[$id];
          $r=['item_id'=>$id,'name'=>$c!==null?(string)$c['name']:'آیتم شماره '.$id.' (حذف‌شده از کاتالوگ)',
              'item_code'=>$c!==null?(string)($c['item_code']??''):'','available_in_catalog'=>$c!==null,
              'category_id'=>$c!==null&&(int)($c['category_id']??0)>0?(int)$c['category_id']:null,
              'category_name'=>$c!==null?(string)($c['category_name']??''):'',
              'variant_families'=>array_values($familiesByItem[$id]??[]),
              'historical_variants'=>$historicalVariants[$id]??[],
              'quantity'=>$vals['quantity'],'gross'=>(int)$vals['gross'],'discount'=>(int)$vals['discount'],'net_sales'=>(int)$vals['net_sales']];
          foreach($total as $field=>$_){
              $sum=$total[$field]+$r[$field];
              if($field!=='quantity'&&!is_int($sum))return null;
              if($field==='quantity'&&!is_finite((float)$sum))return null;
              $total[$field]=$sum;
          }
          $rows[]=$r;
        }
        $result=['range'=>['from'=>$from,'to'=>$to],'rows'=>$rows,'totals'=>$total,
          'basis'=>(string)$data['basis'],'membership'=>'current_catalog','currency'=>'IRT',
          'excludes'=>'unpaid_open_orders',
          'hierarchy_basis'=>'current_catalog_category_and_variant_family_not_historical',
          'historical_variant_family_available'=>$hasHistoricalVariants,
          'historical_variant_basis'=>$hasHistoricalVariants?'settlement_lines_joined_to_order_item_variant_snapshots':'legacy_projection_no_historical_variants'];
        if($group)$result['group']=$group;
        return $result;
    }
    private static function day(string $s):bool
    {return preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D',$s,$m)===1&&checkdate((int)$m[2],(int)$m[3],(int)$m[1]);}
    private static function fold(string $s):string
    {$s=strtr($s,['۰'=>'0','۱'=>'1','۲'=>'2','۳'=>'3','۴'=>'4','۵'=>'5','۶'=>'6','۷'=>'7','۸'=>'8','۹'=>'9','ي'=>'ی','ك'=>'ک']);
     return function_exists('mb_strtolower')?mb_strtolower($s,'UTF-8'):strtolower($s);}
}
