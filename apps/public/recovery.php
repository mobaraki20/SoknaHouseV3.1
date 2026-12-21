<?php
declare(strict_types=1);
// Independent bootstrap: existing lock + exact implementation selection only.
function sr_storage(string $root): string{
    $fallback=$root.'/storage';$path=trim((string)(getenv('SOKNA_PUBLIC_CONFIG')?:($root.'/config.php')));
    if(is_file($path)){try{$cfg=require $path;if(is_array($cfg)){ $p=trim((string)($cfg['app']['storage_dir']??''));if($p!=='')return $p; }}catch(Throwable){}}
    return $fallback;
}
function sr_lock(string $storage){
    $base=realpath($storage);if($base===false)throw new RuntimeException('Recovery storage unavailable.');
    $path=$base.'/public-update-lifecycle.lock';$before=@lstat($path);
    if($before!==false&&(($before['mode']&0170000)!==0100000||$before['nlink']!==1))throw new RuntimeException('Unsafe lifecycle lock.');
    $f=@fopen($path,'c+b');if(!is_resource($f))throw new RuntimeException('Lifecycle lock unavailable.');
    if(!flock($f,LOCK_EX|LOCK_NB)){fclose($f);throw new RuntimeException('Public lifecycle busy.');}
    clearstatcache(true,$path);$a=@lstat($path);$b=fstat($f);
    if(!$a||!$b||($a['mode']&0170000)!==0100000||$a['nlink']!==1||$a['ino']!==$b['ino']||$a['dev']!==$b['dev']){fclose($f);throw new RuntimeException('Lifecycle lock changed.');}
    return $f; // request lifetime, including session shutdown
}
function sr_read_exact(string $path,int $limit): string{
    clearstatcache(true,$path);$s=@lstat($path);
    if(!$s||($s['mode']&0170000)!==0100000||$s['nlink']!==1||$s['size']<1||$s['size']>$limit||realpath($path)!==$path)throw new RuntimeException('Repair evidence unavailable or unsafe.');
    $b=@file_get_contents($path);if(!is_string($b)||strlen($b)!==$s['size'])throw new RuntimeException('Repair evidence unreadable.');return $b;
}
function sr_recovery_service(string $root,string $storage): string{
    $rel='src/Recovery/StableRecoveryService.php';$current=$root.'/'.$rel;
    $private=realpath($storage);
    if($private===false)throw new RuntimeException('Recovery storage unavailable.');
    $base=$private.'/routine-update-v2';$statePath=$base.'/state.json';
    if(!file_exists($statePath)&&!is_link($statePath))throw new RuntimeException('Committed lifecycle unavailable.');
    $s=json_decode(sr_read_exact($statePath,4194304),true,64,JSON_THROW_ON_ERROR);
    foreach(['activation_journal','pending_verification','db_forward_fence','staged'] as $k)if(!array_key_exists($k,$s)||($s[$k]!==null&&(!is_array($s[$k])||array_is_list($s[$k]))))throw new RuntimeException('Invalid lifecycle state.');
    $j=$s['activation_journal'];
    // Never select the historical pre-image as a first-hop owner. Until the
    // installed Commit is durable, the authenticated temporary entry owns recovery.
    if(isset($j['first_hop_v1'])||isset($s['staged']['first_hop_v1'])||isset($j['foundation_v1'])||isset($s['staged']['foundation_v1']))throw new RuntimeException('First-hop recovery requires its authenticated transaction owner.');
    $hash=$s['active_recovery_sha256']??null;$version=$s['active_version']??null;$tree=$s['active_product_tree_sha256']??null;
    if(($s['format']??null)!=='sokna-public-routine-update-state-v2'||($s['managed_tree_policy']??null)!=='sokna-public-runtime-excluded-v1'||!is_string($hash)||!preg_match('/^[a-f0-9]{64}$/D',$hash)||!is_string($version)||!preg_match('/^[0-9A-Za-z][0-9A-Za-z._+-]{0,63}$/D',$version)||!is_string($tree)||!preg_match('/^[a-f0-9]{64}$/D',$tree))throw new RuntimeException('Committed Recovery identity unavailable.');
    if(!is_array($j)||!array_key_exists('recovery_owner_manifest_sha256',$j)){
        try{if(hash_equals($hash,hash('sha256',sr_read_exact($current,1048576))))return $current;}catch(Throwable){}
        // A committed implementation can be loaded from the already retained
        // private full stage. Its digest was recorded by the real Commit, not
        // inferred from a corrupted live file or the stage's own assertion.
        if($j!==null)throw new RuntimeException('Unresolved Recovery implementation.');
        $stages=$base.'/staged/'.$version;if(realpath($stages)!==$stages)throw new RuntimeException('Committed Recovery stage unavailable.');
        $count=0;foreach(new FilesystemIterator($stages,FilesystemIterator::SKIP_DOTS) as $f){if(++$count>20)break;if(!$f->isDir()||$f->isLink()||!preg_match('/^[a-f0-9]{64}$/D',$f->getFilename()))continue;
            $d=$f->getPathname();try{
                $m=json_decode(sr_read_exact($d.'/manifest.json',4194304),true,64,JSON_THROW_ON_ERROR);
                if(($m['version']??null)!==$version)continue;
                $ordinary=($m['mode']??null)==='unified-full-v1'&&($m['target']['managed_tree_sha256']??null)===$tree;
                $foundation=isset($m['foundation_transition_v1'])&&$f->getFilename()===($s['active_foundation_package_sha256']??null)&&is_file($d.'/package.zip')&&!is_link($d.'/package.zip')&&hash_equals($f->getFilename(),(string)hash_file('sha256',$d.'/package.zip'));
                $signed=$foundation&&isset($s['active_foundation_v1'])&&($m['target_managed_tree_sha256']??null)===$tree;
                // The keyless package digest was committed by the authenticated
                // exact transaction. The recovered implementation must still
                // match the independent committed owner hash; repair verifies
                // the full raw product tree before writing, including host rules.
                $keyless=$foundation&&!array_key_exists('active_foundation_v1',$s)&&($m['foundation_transition_v1']['authority_mode']??null)==='operator_hash_v1';
                if(!$ordinary&&!$signed&&!$keyless)continue;
                $p=$d.'/payload/'.$rel;
                if(@lstat($p)!==false){if(hash_equals($hash,hash('sha256',sr_read_exact($p,1048576))))return $p;continue;}
                $p=$d.'/package.zip';$st=@lstat($p);
                if(!class_exists(ZipArchive::class)||!$st||($st['mode']&0170000)!==0100000||$st['nlink']!==1||$st['size']>134217728||realpath($p)!==$p||!hash_equals($f->getFilename(),(string)hash_file('sha256',$p)))continue;
                $z=new ZipArchive();if($z->open($p,ZipArchive::RDONLY)!==true)continue;
                try{$zi=$z->statName('payload/'.$rel);if(!$zi||$zi['size']<1||$zi['size']>1048576)continue;$bytes=$z->getFromName('payload/'.$rel);}finally{$z->close();}
                if(is_string($bytes)&&!str_contains($p,'#')&&hash_equals($hash,hash('sha256',$bytes)))return 'zip://'.$p.'#payload/'.$rel;
            }catch(Throwable){continue;}}
        throw new RuntimeException('Exact committed Recovery implementation unavailable.');
    }
    $id=$j['recovery_id']??null;$tx=$j['transaction_id']??null;$pin=$j['recovery_owner_manifest_sha256'];
    if(($s['format']??null)!=='sokna-public-routine-update-state-v2'||!is_string($id)||!preg_match('/^[0-9]{8}-[0-9]{6}-[a-f0-9]{8}$/D',$id)||!is_string($tx)||!preg_match('/^[0-9]{8}-[0-9]{6}-[a-f0-9]{10}$/D',$tx)||!is_string($pin)||!preg_match('/^[a-f0-9]{64}$/D',$pin))throw new RuntimeException('Recovery implementation identity is invalid.');
    $dir=$base.'/recovery-points/'.$id;$raw=sr_read_exact($dir.'/manifest.json',4194304);
    if(!hash_equals($pin,hash('sha256',$raw)))throw new RuntimeException('Recovery implementation manifest differs from the transaction.');
    $m=json_decode($raw,true,64,JSON_THROW_ON_ERROR);
    if(($m['format']??null)!=='sokna-public-routine-recovery-v3-differential'||($m['id']??null)!==$id||($m['transaction_id']??null)!==$tx||($m['version']??null)!==($s['active_version']??null)||($m['version']??null)!==($j['previous_version']??null)||($m['product_tree_sha256']??null)!==($s['active_product_tree_sha256']??null))throw new RuntimeException('Recovery implementation is not bound to the committed source.');
    $entries=array_column((array)($m['entries']??[]),null,'path');$entry=$entries[$rel]??null;$path=$dir.'/payload/'.$rel;$bytes=sr_read_exact($path,1048576);
    if(($entry['existed']??null)!==true||($entry['size']??null)!==strlen($bytes)||!is_string($entry['sha256']??null)||!hash_equals($entry['sha256'],hash('sha256',$bytes))||!hash_equals($hash,$entry['sha256']))throw new RuntimeException('Recovery implementation pre-image differs.');
    return $path;
}
$root=__DIR__;$storage=sr_storage($root);
try{$lease=sr_lock($storage);$implementation=sr_recovery_service($root,$storage);if(function_exists('opcache_is_script_cached')&&@opcache_is_script_cached($implementation)&&(!function_exists('opcache_invalidate')||!@opcache_invalidate($implementation,true)))throw new RuntimeException('Recovery cache invalidation unavailable.');require_once $implementation;$service=new \Sokna\PublicEdge\Recovery\StableRecoveryService($root,$storage);$service->serve($lease,$implementation);}
catch(Throwable){http_response_code(503);header('Cache-Control: no-store');echo 'مسیر بازیابی قابل احراز یا اجرا نیست؛ حفاظت سامانه برقرار است.';}
