<?php
declare(strict_types=1);
namespace Sokna\Local\Domain\PublicEdge;

use ZipArchive;

/** QA candidate. The selected full release stays immutable. Only the exact
 * 35jo receiver gets a derived legacy wire envelope. All other paths retain
 * their original preflight, package identity and receiver verification. */
final class PublicLegacyBridgePackage
{
    public const ORIGIN='3.0.0-g3.6-workspace.35jo-disaster-recovery-qa-20261202';
    public const ORIGIN_TREE='3accb530e773450296e4c8bfbb668774bb9fe0974919015ef894cb54f054c253';
    public const POLICY='sokna-public-runtime-excluded-v1';
    private static function need(bool $ok,string $code):void{if(!$ok)throw new PublicEdgeSyncException($code,'بسته گذار با هویت دقیق Public یا قرارداد حفاظت فایل‌ها سازگار نیست.',409);}
    private static function tree(array $map):string{ksort($map,SORT_STRING);$ctx=hash_init('sha256');foreach($map as $n=>$h)hash_update($ctx,$n."\0".$h."\n");return hash_final($ctx);}
    private static function path(string $n):bool{return $n!==''&&trim($n)===$n&&!str_starts_with($n,'/')&&!str_contains($n,'\\')&&!str_contains($n,"\0")&&!str_contains($n,'//')&&!preg_match('~(^|/)\.{1,2}(/|$)~',$n);}
    private static function runtime(string $n):bool{return in_array(strtolower($n),['php.ini','.user.ini','config.php','install.lock'],true)||str_starts_with($n,'storage/');}
    private static function excluded(string $n):bool{return self::runtime($n)||in_array($n,['emergency.php','resources/update-trust-v1.json','README.md','manifest.json'],true)||str_starts_with($n,'src/Emergency/')||str_starts_with($n,'tools/')||str_starts_with($n,'Q3_P1_');}
    private static function frozen(string $n):bool{return self::excluded($n)||$n==='recovery.php'||str_starts_with($n,'src/Recovery/')||str_starts_with($n,'database/migrations/');}
    private static function readManifest(ZipArchive $z):array{$raw=$z->getFromName('manifest.json',2097153);self::need(is_string($raw)&&strlen($raw)<=2097152,'legacy_bridge_manifest_invalid');$m=json_decode($raw,true,64,JSON_THROW_ON_ERROR);self::need(is_array($m),'legacy_bridge_manifest_invalid');return $m;}
    public static function wantsBridge(string $path,array $status):bool
    {
        $r=$status['routine_update']??[];if(($r['current_version']??null)!==self::ORIGIN||($r['managed_tree_policy']??null)!==null)return false;
        $z=new ZipArchive();if($z->open($path)!==true)return false;
        try{$m=self::readManifest($z);return ($m['contracts']['legacy_bridge_v1']??null)===true;}finally{$z->close();}
    }
    public static function plan(array $m,array $status,array $diagnostics,string $inputSha):array
    {
        $r=$status['routine_update']??[];$dr=$diagnostics['routine_update']??[];$inv=$diagnostics['managed_inventory']??[];
        self::need(($status['protocols']['routine_delta_v2']??false)===true&&($r['format']??null)==='sokna-public-delta-v2'&&($r['current_version']??null)===self::ORIGIN&&($r['active_version']??null)===self::ORIGIN&&($r['managed_tree_policy']??null)===null&&($r['managed_tree_matches_expected']??null)!==false&&!is_array($r['activation_journal']??null)&&!is_array($r['pending_verification']??null)&&!is_array($r['db_forward_fence']??null)&&($r['emergency_state_reconciliation_pending']??false)!==true,'legacy_bridge_origin_not_qualified');
        foreach(['current_version','active_version','managed_tree_sha256','managed_tree_matches_expected','pending_verification','activation_journal','db_forward_fence','staged'] as $k)self::need(($dr[$k]??null)===($r[$k]??null),'legacy_bridge_diagnostic_drift');
        self::need(($diagnostics['protocols']['routine_delta_v2']??null)===true&&($diagnostics['ok']??null)===true&&($diagnostics['health']['ok']??null)===true&&($diagnostics['health']['database']??null)==='ready'&&($diagnostics['health']['version']??null)===self::ORIGIN&&($diagnostics['health']['applied_migrations']??null)===13&&($diagnostics['health']['catalog_migrations']??null)===13&&($diagnostics['health']['pending_migrations']??null)===0,'legacy_bridge_health_unproven');
        self::need(($m['format']??null)==='sokna-component-package-v1'&&($m['schema_version']??null)===1&&($m['component']??null)==='public-edge'&&($m['contracts']['local_public_contract']??null)===1&&($m['contracts']['public_managed_tree_policy']??null)===self::POLICY&&($m['contracts']['legacy_bridge_v1']??null)===true&&preg_match('/^[a-f0-9]{64}$/D',$inputSha)===1,'legacy_bridge_manifest_invalid');
        $bases=$m['compatibility']['supported_baselines']??null;self::need(is_array($bases)&&array_is_list($bases)&&count($bases)>=1&&count($bases)<=64&&!array_key_exists('from_version',$m['compatibility'])&&!array_key_exists('from_managed_tree_sha256',$m['compatibility']),'legacy_bridge_baseline_missing');
        $matches=0;foreach($bases as $b){self::need(is_array($b)&&is_string($b['version']??null)&&preg_match('/^[a-f0-9]{64}$/D',(string)($b['managed_tree_sha256']??''))===1,'legacy_bridge_baseline_invalid');if($b['version']===self::ORIGIN&&$b['managed_tree_sha256']===self::ORIGIN_TREE)$matches++;}self::need($matches===1,'legacy_bridge_baseline_missing');
        $present=[];$env=[];$rows=$inv['files']??null;self::need(is_array($rows)&&array_is_list($rows)&&count($rows)<=12000&&($inv['count']??null)===count($rows),'legacy_bridge_inventory_invalid');
        foreach($rows as $e){$n=$e['path']??null;$h=$e['sha256']??null;self::need(is_string($n)&&self::path($n)&&is_string($h)&&preg_match('/^[a-f0-9]{64}$/D',$h)===1&&!isset($present[$n])&&!isset($env[$n]),'legacy_bridge_inventory_invalid');if(in_array($n,['php.ini','.user.ini'],true)){$env[$n]=$h;continue;}self::need(!self::excluded($n),'legacy_bridge_unknown_runtime');$present[$n]=$h;}
        self::need(hash_equals(self::ORIGIN_TREE,self::tree($present)),'legacy_bridge_product_drift');$legacy=self::tree($present+$env);self::need($legacy===($inv['managed_tree_sha256']??null)&&$legacy===($r['managed_tree_sha256']??null),'legacy_bridge_inventory_drift');
        $target=[];$changed=[];$total=0;$files=$m['files']??null;self::need(is_array($files)&&array_is_list($files)&&count($files)<=12000&&count($files)>0,'legacy_bridge_manifest_invalid');
        foreach($files as $e){$n=$e['path']??null;$h=$e['sha256']??null;$size=$e['size']??null;self::need(is_string($n)&&self::path($n)&&!self::excluded($n)&&!isset($target[$n])&&is_string($h)&&preg_match('/^[a-f0-9]{64}$/D',$h)===1&&is_int($size)&&$size>=0&&$size<=8388608,'legacy_bridge_file_invalid');$total+=$size;self::need($total<=67108864,'legacy_bridge_size');$target[$n]=$h;if(($present[$n]??null)!==$h){self::need(!self::frozen($n),'legacy_bridge_protected_change');$changed[]=['path'=>$n,'size'=>$size,'sha256'=>$h,'mode'=>420];}}
        $deletes=array_values(array_diff(array_keys($present),array_keys($target)));foreach($deletes as $n)self::need(!self::frozen($n),'legacy_bridge_protected_delete');
        $productTarget=self::tree($target);self::need($productTarget===($m['target_managed_tree_sha256']??null),'legacy_bridge_target_drift');
        $version=(string)($m['version']??'');self::need(($target['VERSION.txt']??null)===hash('sha256',$version."\n"),'legacy_bridge_version_drift');
        usort($changed,static fn($a,$b)=>strcmp($a['path'],$b['path']));sort($deletes,SORT_STRING);
        $delta=['format'=>'sokna-public-delta-v2','schema_version'=>2,'component'=>'public-edge','version'=>$version,'base'=>['version'=>self::ORIGIN,'managed_tree_sha256'=>$legacy],'target'=>['managed_tree_sha256'=>self::tree($target+$env)],'contracts'=>['local_public_contract'=>1,'routine_update_protocol'=>2],'files'=>$changed,'deletes'=>$deletes,'provenance'=>['legacy_bridge_v1'=>['input_sha256'=>$inputSha,'base_product_tree_sha256'=>self::ORIGIN_TREE,'target_product_tree_sha256'=>$productTarget]]];
        // Retain every original legacy receiver and sender baseline/downgrade gate.
        PublicUpdatePackagePreflight::check($delta,$status);return $delta;
    }
    public static function materialize(string $path,array $status,array $diagnostics):array
    {
        $inputSha=hash_file('sha256',$path);$z=new ZipArchive();self::need(is_string($inputSha)&&$z->open($path)===true,'legacy_bridge_zip_invalid');$tmp=null;$out=null;
        try{
            $m=self::readManifest($z);$d=self::plan($m,$status,$diagnostics,$inputSha);$all=[];$wanted=array_fill_keys(array_column($d['files'],'path'),true);foreach($m['files'] as $e)$all['payload/'.$e['path']]=$e;
            $tmp=tempnam(sys_get_temp_dir(),'sokna-pub-bridge-');self::need(is_string($tmp),'legacy_bridge_temp_failed');$out=new ZipArchive();self::need($out->open($tmp,ZipArchive::CREATE|ZipArchive::OVERWRITE)===true,'legacy_bridge_zip_failed');
            $seen=[];for($i=0;$i<$z->numFiles;$i++){$n=$z->getNameIndex($i);self::need(is_string($n)&&!isset($seen[$n]),'legacy_bridge_zip_duplicate');$seen[$n]=true;if($n==='manifest.json')continue;self::need(isset($all[$n]),'legacy_bridge_zip_extra');$e=$all[$n];$b=$z->getFromIndex($i,$e['size']+1);self::need(is_string($b)&&strlen($b)===$e['size']&&hash_equals($e['sha256'],hash('sha256',$b)),'legacy_bridge_zip_hash');if(isset($wanted[$e['path']])){self::need($out->addFromString($n,$b),'legacy_bridge_zip_write');$out->setMtimeName($n,946684800);}}
            self::need(count($seen)===count($all)+1&&isset($seen['manifest.json'])&&hash_equals($inputSha,(string)hash_file('sha256',$path)),'legacy_bridge_zip_incomplete');self::need($out->addFromString('manifest.json',json_encode($d,JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR)),'legacy_bridge_zip_write');$out->setMtimeName('manifest.json',946684800);self::need($out->close(),'legacy_bridge_zip_write');$out=null;return ['path'=>$tmp,'manifest'=>$d,'input_sha256'=>$inputSha];
        }catch(\Throwable $e){if($out instanceof ZipArchive)@$out->close();if(is_string($tmp))@unlink($tmp);throw $e;}finally{$z->close();}
    }
}
