<?php
declare(strict_types=1);
namespace Sokna\PublicEdge\Remote;
final class PublicDepartmentSalesArchive {
 const SECTIONS=['kitchen','hot_bar','cold_bar','none','other','unknown','mixed'];
 const FIELDS=['quantity','gross','discount','tax','net_sales'];
 private static function day($s):bool {if(!is_string($s)||!preg_match('/^(\\d{4})-(\\d{2})-(\\d{2})$/D',$s,$p))return false;return checkdate((int)$p[2],(int)$p[3],(int)$p[1]);}
 public static function report(array $a,array $meta,string $from,string $to,array $sections):?array {
  if(($meta['stale']??true)!==false)return null;return self::aggregate($a,$from,$to,$sections);
 }
 private static function aggregate(array $a,string $from,string $to,array $sections):?array {
  if(($a['format']??'')!=='sokna-department-sales-v1'||($a['status']??'')!=='available'||($a['currency']??'')!=='IRT'||($a['basis']??'')!=='completed_and_reversal_settlement_lines_session_open_day')return null;
  $first=$a['range']['from']??null;$last=$a['range']['to']??null;
  if(!self::day($from)||!self::day($to)||!self::day($first)||!self::day($last)||$from>$to||$from<$first||$to>$last||$first>$last)return null;
  if((new \DateTimeImmutable($first))->diff(new \DateTimeImmutable($last))->days!==365)return null;
  if($sections===[''])$sections=[];$sections=array_values(array_unique($sections));if(array_diff($sections,self::SECTIONS))return null;
  $facts=$a['daily']??null;if(!is_array($facts)||count($facts)>12000)return null;
  $empty=array_fill_keys(self::FIELDS,0);$total=$empty;$groups=[];$seen=[];
  foreach($facts as $r){
   $day=$r['day']??null;$key=$r['section']??null;$m=$r['sections']??null;
   if(!self::day($day)||$day<$first||$day>$last||!in_array($key,self::SECTIONS,true)||!is_array($m)||!array_is_list($m)||!$m||array_diff($m,array_slice(self::SECTIONS,0,6))||count(array_unique($m))!==count($m))return null;
   if($key==='mixed'?count($m)<2:($m!==[$key]))return null;
   sort($m);$id=$day.':'.$key.':'.implode(',',$m);if(isset($seen[$id]))return null;$seen[$id]=1;
   foreach(self::FIELDS as $f)if(!is_int($r[$f]??null))return null;
   if($r['gross']-$r['discount']+$r['tax']!==$r['net_sales'])return null;
   if($day<$from||$day>$to||($sections&&!in_array($key,$sections,true)&&!($key==='mixed'&&array_intersect($m,$sections))))continue;
   if(!isset($groups[$key]))$groups[$key]=['section'=>$key]+$empty;
   foreach(self::FIELDS as $f){if(!is_int($g=$groups[$key][$f]+$r[$f])||!is_int($t=$total[$f]+$r[$f]))return null;$groups[$key][$f]=$g;$total[$f]=$t;}
  }
  ksort($groups);return ['range'=>['from'=>$from,'to'=>$to],'sections'=>$sections,'groups'=>array_values($groups),'totals'=>$total,'currency'=>'IRT','bundle_allocation'=>'mixed_once_not_component_revenue'];
 }
 /** Same-projection financial ledger coverage. Stale data is allowed only as
  * a labelled historical read of a genuine previously synced model. */
 private static function coverage(array $meta,array $archive,string $from,string $to):?array {
  if(!is_bool($meta['stale']??null)||!preg_match('/^[a-f0-9]{64}$/D',(string)($meta['source_version']??'')))return null;
  if($meta['stale']&&!in_array($meta['freshness']['reason']??null,['local_heartbeat_stale','replication_lag','legacy_sync_age'],true))return null;
  foreach(['generated_at','last_sync_at'] as $k)if(!is_string($meta[$k]??null)||strtotime($meta[$k])===false)return null;
  if(!self::day($from)||!self::day($to)||$from>$to||!self::day($archive['from']??null)||!self::day($archive['to']??null)||$from<$archive['from']||$to>$archive['to'])return null;
  $start=new \DateTimeImmutable($from);$end=new \DateTimeImmutable($to);if($start->diff($end)->days>365)return null;
  $series=[];foreach(['sales','summary'] as $type){
   $rows=$archive[$type]??null;if(!is_array($rows)||count($rows)>367)return null;$map=[];$seen=[];
   foreach($rows as $r){$d=$r['date']??null;if(!self::day($d)||isset($seen[$d]))return null;$seen[$d]=true;
    if($d<$from||$d>$to)continue;$v=[];
    foreach(['gross_sales','discount_total','net_sales'] as $k){$n=filter_var($r[$k]??null,FILTER_VALIDATE_INT);if($n===false)return null;$v[$k]=$n;}$map[$d]=$v;
   }$series[$type]=$map;
  }
  $expected=[];for($d=$start;$d<=$end;$d=$d->modify('+1 day')){$k=$d->format('Y-m-d');if(!isset($series['sales'][$k],$series['summary'][$k])||$series['sales'][$k]!==$series['summary'][$k])return null;$v=$series['sales'][$k];$tax=$v['net_sales']-$v['gross_sales']+$v['discount_total'];if(!is_int($tax))return null;$expected[$k]=['gross'=>$v['gross_sales'],'discount'=>$v['discount_total'],'tax'=>$tax,'net_sales'=>$v['net_sales']];}
  return $expected;
 }
 private static function reconcile(array $facts,array $expected):bool {
  $actual=[];foreach($expected as $d=>$_)$actual[$d]=array_fill_keys(['gross','discount','tax','net_sales'],0);
  foreach($facts as $r){$d=$r['day']??null;if(!self::day($d))return false;if(!isset($actual[$d]))continue;
   foreach($actual[$d] as $k=>$value){$n=$r[$k]??null;if(!is_int($n)||!is_int($sum=$value+$n))return false;$actual[$d][$k]=$sum;}
  }
  return $actual===$expected;
 }
 private static function disclosure(array $a,array $meta):array {
  return ['historical_only'=>$meta['stale'],'as_of'=>$meta['generated_at'],'last_sync_at'=>$meta['last_sync_at'],'range'=>$a['range'],'reconciled'=>true,'scope'=>'signed_projected_range_only'];
 }
 public static function reconciledReport(array $a,array $meta,array $archive,string $from,string $to,array $sections):?array {
  $expected=self::coverage($meta,$archive,$from,$to);if($expected===null)return null;
  // Reuse the same pure aggregation after admitting the signed snapshot.
  $r=self::aggregate($a,$from,$to,$sections);
  if($r===null||!self::reconcile($a['daily'],$expected))return null;
  $r['coverage']=self::disclosure($a,$meta);return $r;
 }
 public static function historicalCategoryReport(array $a,array $meta,array $archive,string $from,string $to):?array {
  $expected=self::coverage($meta,$archive,$from,$to);if($expected===null)return null;
  // Require the same independently validated department projection as well.
  if(self::reconciledReport($a,$meta,$archive,$from,$to,[])===null)return null;
  $c=$a['historical_categories']??null;
  if(!is_array($c)||($c['format']??null)!=='sokna-category-sales-history-v1'||($c['status']??null)!=='available'||($c['range']??null)!==$a['range']||!is_array($c['daily']??null)||count($c['daily'])>12000)return null;
  $empty=array_fill_keys(self::FIELDS,0);$totals=$empty;$groups=[];$seen=[];
  foreach($c['daily'] as $r){$d=$r['day']??null;$id=$r['category_id']??null;$name=$r['category_name']??null;$quality=$r['quality']??null;
   if(!self::day($d)||$d<$a['range']['from']||$d>$a['range']['to']||!in_array($quality,['exact_order','migrated_current','unknown'],true))return null;
   if($quality==='unknown'?($id!==null||$name!==null):(!is_int($id)||$id<1||!is_string($name)||trim($name)===''))return null;
   $key=json_encode([$d,$quality,$id,$name],JSON_THROW_ON_ERROR);if(isset($seen[$key]))return null;$seen[$key]=true;
   foreach(self::FIELDS as $f)if(!is_int($r[$f]??null))return null;
   if($r['gross']-$r['discount']+$r['tax']!==$r['net_sales'])return null;
   if($d<$from||$d>$to)continue;
   // Stable category identity, separate evidence quality; retain all historic names.
   $g=$quality.':'.($id??'unknown');if(!isset($groups[$g]))$groups[$g]=['category_id'=>$id,'quality'=>$quality,'names'=>[]]+$empty;
   if($name!==null&&!in_array($name,$groups[$g]['names'],true))$groups[$g]['names'][]=$name;
   foreach(self::FIELDS as $f){if(!is_int($x=$groups[$g][$f]+$r[$f])||!is_int($y=$totals[$f]+$r[$f]))return null;$groups[$g][$f]=$x;$totals[$f]=$y;}
  }
  if(!self::reconcile($c['daily'],$expected))return null;
  ksort($groups);foreach($groups as &$g)sort($g['names'],SORT_STRING);unset($g);
  return ['range'=>['from'=>$from,'to'=>$to],'groups'=>array_values($groups),'totals'=>$totals,'currency'=>'IRT','basis'=>'category_snapshot_at_order','coverage'=>self::disclosure($a,$meta)];
 }

}
