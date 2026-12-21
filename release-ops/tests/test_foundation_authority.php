<?php
declare(strict_types=1);
// Disposable signature/authority fixture. No live installation or operational key.
require __DIR__.'/../../apps/public/src/Emergency/PublicUpdateException.php';
require __DIR__.'/../../apps/public/src/Core/PublicLifecycleAdmission.php';
require __DIR__.'/../../apps/public/src/Update/RoutinePublicUpdateService.php';
use Sokna\PublicEdge\Core\PublicLifecycleAdmission;
use Sokna\PublicEdge\Emergency\PublicUpdateException;
use Sokna\PublicEdge\Update\RoutinePublicUpdateService;
function enc(array $a):string{return json_encode($a,JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR)."\n";}
function digestMap(array $map):string{ksort($map,SORT_STRING);$ctx=hash_init('sha256');foreach($map as $p=>$v)hash_update($ctx,$p."\0".hash('sha256',$v)."\n");return hash_final($ctx);}
function stable(string $p):bool{return $p==='emergency.php'||$p==='resources/update-trust-v1.json'||str_starts_with($p,'src/Emergency/');}
function protectedOwner(string $p):bool{return stable($p)||$p==='recovery.php'||str_starts_with($p,'src/Recovery/');}
function writeFile(string $p,string $v):void{if(!is_dir(dirname($p)))mkdir(dirname($p),0700,true);if(file_put_contents($p,$v)!==strlen($v))throw new RuntimeException('fixture write failed');}
function trust(string $id,int $epoch,string $kp):string{return enc(['signature_policy'=>'required','active_key_id'=>$id,'foundation_epoch'=>$epoch,'ed25519_public_keys'=>[$id=>base64_encode(sodium_crypto_sign_publickey($kp))]]);}
function signManifest(string $raw,string $id,string $kp,?string $nextId=null,?string $nextKp=null):string{$s=['algorithm'=>'ed25519','key_id'=>$id,'signature_base64'=>base64_encode(sodium_crypto_sign_detached($raw,sodium_crypto_sign_secretkey($kp)))];if($nextId!==null&&$nextKp!==null){$s['next_key_id']=$nextId;$s['next_signature_base64']=base64_encode(sodium_crypto_sign_detached($raw,sodium_crypto_sign_secretkey($nextKp)));}return enc($s);}
function stateFor(array $files,string $version,string $key,int $epoch):array{return ['format'=>'sokna-public-routine-update-state-v2','schema_version'=>2,'managed_tree_policy'=>'sokna-public-runtime-excluded-v1','active_version'=>$version,'active_product_tree_sha256'=>digestMap(array_filter($files,fn($p)=>!stable($p),ARRAY_FILTER_USE_KEY)),'staged'=>null,'pending_verification'=>null,'activation_journal'=>null,'db_forward_fence'=>null,'active_foundation_v1'=>['epoch'=>$epoch,'key_id'=>$key,'trust_sha256'=>hash('sha256',$files['resources/update-trust-v1.json']),'protected_tree_sha256'=>digestMap(array_filter($files,'protectedOwner',ARRAY_FILTER_USE_KEY))]];}
function manifest(array $base,array $target,array $state,string $version,int $epoch):array{$rows=[];foreach($target as $p=>$raw)$rows[]=['path'=>$p,'size'=>strlen($raw),'sha256'=>hash('sha256',$raw)];return ['format'=>'sokna-component-package-v1','schema_version'=>1,'component'=>'public-edge','version'=>$version,'target_managed_tree_sha256'=>digestMap(array_filter($target,fn($p)=>!stable($p),ARRAY_FILTER_USE_KEY)),'contracts'=>['public_managed_tree_policy'=>'sokna-public-runtime-excluded-v1','local_public_contract'=>1],'files'=>$rows,'foundation_transition_v1'=>['source_version'=>$state['active_version'],'source_product_tree_sha256'=>$state['active_product_tree_sha256'],'source_protected_tree_sha256'=>$state['active_foundation_v1']['protected_tree_sha256'],'source_trust_sha256'=>$state['active_foundation_v1']['trust_sha256'],'source_epoch'=>$state['active_foundation_v1']['epoch'],'target_epoch'=>$epoch,'target_trust_sha256'=>hash('sha256',$target['resources/update-trust-v1.json']),'target_protected_tree_sha256'=>digestMap(array_filter($target,'protectedOwner',ARRAY_FILTER_USE_KEY)),'source_commit'=>str_repeat('a',40),'issued_at'=>time()-60,'expires_at'=>time()+3600]];}
function removeFixture(string $p):void{if(!is_dir($p))return;foreach(scandir($p) as $n){if($n==='.'||$n==='..')continue;$q=$p.'/'.$n;if(is_dir($q)&&!is_link($q))removeFixture($q);else unlink($q);}rmdir($p);}
$dir=sys_get_temp_dir().'/sokna-authority-qa-'.bin2hex(random_bytes(12));mkdir($dir,0700);$root=$dir.'/public';$storage=$dir.'/storage';mkdir($root,0700);mkdir($storage,0700);mkdir($storage.'/routine-update-v2',0700);$statePath=$storage.'/routine-update-v2/state.json';$trustPath='resources/update-trust-v1.json';
$pass=[];$check=function(string $label,bool $ok)use(&$pass):void{if(!$ok)throw new RuntimeException('FAIL '.$label);$pass[]=$label;echo 'PASS '.$label."\n";};
$kp=sodium_crypto_sign_keypair();$kp2=sodium_crypto_sign_keypair();$kp3=sodium_crypto_sign_keypair();
try{
 $v1='3.0.0-g3.6-workspace.36q-authority-qa';$v2='3.0.0-g3.6-workspace.36r-authority-qa';$v3='3.0.0-g3.6-workspace.36s-authority-qa';
 $files=['VERSION.txt'=>$v1."\n",'emergency.php'=>"<?php /* fixture 1 */\n",'src/Emergency/Owner.php'=>"<?php /* fixture owner 1 */\n",'recovery.php'=>"<?php /* recovery 1 */\n",'src/Recovery/Recovery.php'=>"<?php /* recovery service 1 */\n",'index.php'=>"<?php /* product fixture */\n",$trustPath=>trust('fixture-one',1,$kp)];
 foreach($files as $p=>$b)writeFile($root.'/'.$p,$b);
 writeFile($root.'/config.php','<?php return [];');writeFile($root.'/install.lock','fixture');
 $state=stateFor($files,$v1,'fixture-one',1);writeFile($statePath,enc($state));
 $routine=new RoutinePublicUpdateService($root,$storage,$root.'/'.$trustPath);
 $next=$files;$next['VERSION.txt']=$v2."\n";$next['src/Emergency/Owner.php']="<?php /* fixture owner 2 */\n";$next[$trustPath]=trust('fixture-two',2,$kp2);
 $m=manifest($files,$next,$state,$v2,2);$raw=enc($m);$sig=signManifest($raw,'fixture-one',$kp,'fixture-two',$kp2);$nextTrust=$next[$trustPath];
 $refuse=function(string $label,string $code,string $a,string $b,string $c)use($routine,$check):void{try{$routine->inspectFoundationTransitionAuthority($a,$b,$c);}catch(PublicUpdateException $e){$check($label,$e->errorCode===$code);return;}$check($label,false);};
 try{$routine->inspectFoundationTransitionAuthority($raw,$sig,$nextTrust);$check('exclusive owner required',false);}catch(RuntimeException $e){$check('exclusive owner required',$e->getMessage()==='public_lifecycle_exclusive_required');}
 PublicLifecycleAdmission::enter($storage,true);
 $receipt=$routine->inspectFoundationTransitionAuthority($raw,$sig,$nextTrust);$check('real detached Ed25519 current and next-key proof',$receipt['publisher_signature_verified']===true&&$receipt['rotation_verified']===true&&$receipt['source_epoch']===1&&$receipt['target_epoch']===2&&$receipt['mutation_authorized']===false&&$receipt['payload_verified']===false);
 $check('no adoption or writes to origin ledger and trust',file_get_contents($statePath)===enc($state)&&file_get_contents($root.'/'.$trustPath)===$files[$trustPath]&&!is_dir($storage.'/routine-update-v2/staged'));
 $bad=$m;$bad['foundation_transition_v1']['source_commit']=str_repeat('b',40);$refuse('unsigned manifest tamper','foundation_signature_invalid',enc($bad),$sig,$nextTrust);
 $refuse('unknown key rejected','foundation_contract_invalid',$raw,signManifest($raw,'fixture-rogue',$kp3,'fixture-two',$kp2),$nextTrust);
 $refuse('wrong current signature rejected','foundation_signature_invalid',$raw,signManifest($raw,'fixture-one',$kp3,'fixture-two',$kp2),$nextTrust);
 $refuse('rotation without next key proof rejected','foundation_rotation_invalid',$raw,signManifest($raw,'fixture-one',$kp),$nextTrust);
 $refuse('forged next proof rejected','foundation_signature_invalid',$raw,signManifest($raw,'fixture-one',$kp,'fixture-two',$kp3),$nextTrust);
 $refuse('target trust bytes bound to signed manifest','foundation_target_trust_invalid',$raw,$sig,trust('fixture-three',2,$kp3));
 $bad=$m;$bad['foundation_transition_v1']['expires_at']=time()-1;$b=enc($bad);$refuse('expired authority rejected','foundation_authority_expired_or_invalid',$b,signManifest($b,'fixture-one',$kp,'fixture-two',$kp2),$nextTrust);
 $bad=$m;$bad['version']=$v1;$b=enc($bad);$refuse('same-version replay rejected','foundation_source_or_order_invalid',$b,signManifest($b,'fixture-one',$kp,'fixture-two',$kp2),$nextTrust);
 $bad=$m;$bad['foundation_transition_v1']['source_epoch']=0;$b=enc($bad);$refuse('stale epoch rejected','foundation_source_or_order_invalid',$b,signManifest($b,'fixture-one',$kp,'fixture-two',$kp2),$nextTrust);
 $bad=$m;$bad['files']=array_values(array_filter($bad['files'],fn($r)=>$r['path']!=='emergency.php'));$b=enc($bad);$refuse('implicit deletion of protected owner rejected','foundation_target_manifest_invalid',$b,signManifest($b,'fixture-one',$kp,'fixture-two',$kp2),$nextTrust);
 $bad=$m;$bad['files'][]=['path'=>'config.php','size'=>1,'sha256'=>str_repeat('0',64)];$b=enc($bad);$refuse('configuration payload forbidden','foundation_target_manifest_invalid',$b,signManifest($b,'fixture-one',$kp,'fixture-two',$kp2),$nextTrust);
 $bad=$m;$bad['files'][]=['path'=>'storage','size'=>1,'sha256'=>str_repeat('0',64)];$b=enc($bad);$refuse('reserved root path forbidden','foundation_target_manifest_invalid',$b,signManifest($b,'fixture-one',$kp,'fixture-two',$kp2),$nextTrust);
 $bad=$m;$bad['files'][0]['mode']=0777;$b=enc($bad);$refuse('unsafe target permissions rejected','foundation_target_manifest_invalid',$b,signManifest($b,'fixture-one',$kp,'fixture-two',$kp2),$nextTrust);
 $bad=$m;$bad['target_managed_tree_sha256']=str_repeat('0',64);$b=enc($bad);$refuse('target product tree bound','foundation_target_manifest_invalid',$b,signManifest($b,'fixture-one',$kp,'fixture-two',$kp2),$nextTrust);

 $bad=$m;$bad['files'][]=['path'=>'src/Emergency/Owner.php/extra.php','size'=>1,'sha256'=>str_repeat('0',64)];$b=enc($bad);$refuse('file and directory conflict rejected','foundation_target_manifest_invalid',$b,signManifest($b,'fixture-one',$kp,'fixture-two',$kp2),$nextTrust);
 $same=$next;$same[$trustPath]=$files[$trustPath];$sm=manifest($files,$same,$state,$v2,1);$sr=enc($sm);$ss=signManifest($sr,'fixture-one',$kp);$sameReceipt=$routine->inspectFoundationTransitionAuthority($sr,$ss,$same[$trustPath]);$check('protected successor with unchanged publisher key',$sameReceipt['rotation_verified']===false&&$sameReceipt['target_epoch']===1&&$sameReceipt['mutation_authorized']===false);
 if(class_exists(ZipArchive::class)){
    $makeZip=function(string $name,array $entries)use($storage):string{$path=$storage.'/'.$name.'.zip';$z=new ZipArchive();if($z->open($path,ZipArchive::CREATE|ZipArchive::EXCL)!==true)throw new RuntimeException('fixture zip create');foreach($entries as $n=>$b){if(!$z->addFromString($n,$b)||!$z->setExternalAttributesName($n,ZipArchive::OPSYS_UNIX,0100600<<16))throw new RuntimeException('fixture zip member');}$z->close();chmod($path,0600);return $path;};
    $members=['manifest.json'=>$raw,'signature.json'=>$sig];foreach($next as $p=>$b)$members['payload/'.$p]=$b;
    $zip=$makeZip('valid',$members);$pin=hash_file('sha256',$zip);$zproof=$routine->inspectFoundationTransitionPackage($zip,$pin);$check('real signed ZIP verifies every payload byte',$zproof['payload_verified']===true&&$zproof['package_sha256']===$pin&&$zproof['mutation_authorized']===false);
    $zipRefuse=function(string $label,string $code,string $p,?string $pin=null)use($routine,$check):void{try{$routine->inspectFoundationTransitionPackage($p,$pin??hash_file('sha256',$p));$check($label,false);}catch(PublicUpdateException $e){$check($label,$e->errorCode===$code);}};
    $zipRefuse('external ZIP identity mismatch rejected','foundation_package_hash',$zip,str_repeat('0',64));
    $badMembers=$members;$badMembers['payload/src/Emergency/Owner.php']=str_repeat('x',strlen($badMembers['payload/src/Emergency/Owner.php']));$zipRefuse('changed protected payload rejected','foundation_payload_hash',$makeZip('tampered',$badMembers));
    $badMembers=$members;unset($badMembers['payload/recovery.php']);$zipRefuse('missing protected payload rejected','foundation_payload_missing',$makeZip('missing',$badMembers));
    $badMembers=$members;$badMembers['undeclared.bin']='extra';$zipRefuse('undeclared archive member rejected','foundation_archive_layout',$makeZip('extra',$badMembers));
    $stage=$storage.'/routine-update-v2/staged/'.$v2.'/'.$pin;
    mkdir($stage.'.staging-foundation/payload',0700,true);writeFile($stage.'.staging-foundation/payload/partial','interrupted fixture');
    $prepared=$routine->prepareFoundationTransitionStage($zip,$pin);
    $check('signed full private stage recovers incomplete extraction',$prepared['private_stage_verified']===true&&$prepared['reused']===false&&!is_dir($stage.'.staging-foundation')&&$prepared['mutation_authorized']===false);
    $check('original signed manifest and ZIP preserved',file_get_contents($stage.'/manifest.json')===$raw&&hash_file('sha256',$stage.'/package.zip')===$pin);
    $check('signed stage retains protected source and target bytes',file_get_contents($stage.'/payload/src/Emergency/Owner.php')===$next['src/Emergency/Owner.php']&&file_get_contents($root.'/src/Emergency/Owner.php')===$files['src/Emergency/Owner.php']);
    $check('no ordinary activation pointer or live ledger change',file_get_contents($statePath)===enc($state)&&$prepared['activation_pointer_published']===false);
    $check('exact stage retry idempotent',$routine->prepareFoundationTransitionStage($zip,$pin)['reused']===true);
    writeFile($stage.'/payload/src/Emergency/Owner.php','bad');try{$routine->prepareFoundationTransitionStage($zip,$pin);$check('tampered stage denied',false);}catch(PublicUpdateException $e){$check('tampered stage denied',$e->errorCode==='staged_integrity_failed');}
    writeFile($stage.'/payload/src/Emergency/Owner.php',$next['src/Emergency/Owner.php']);
    writeFile($root.'/config.php','<?php return [1];');try{$routine->prepareFoundationTransitionStage($zip,$pin);$check('configuration drift invalidates stage',false);}catch(PublicUpdateException $e){$check('configuration drift invalidates stage',$e->errorCode==='foundation_stage_changed');}writeFile($root.'/config.php','<?php return [];');
    $check('verified stage reusable after exact source restored',$routine->prepareFoundationTransitionStage($zip,$pin)['reused']===true);
    $ordinary=new ReflectionMethod($routine,'verifySignature');$z=new ZipArchive();$z->open($zip,ZipArchive::RDONLY);try{$ordinary->invoke($routine,$z,$raw);$check('ordinary keyless path still refuses publisher signature',false);}catch(PublicUpdateException $e){$check('ordinary keyless path still refuses publisher signature',$e->errorCode==='publisher_signature_not_allowed');}finally{$z->close();}
 }else{try{$routine->inspectFoundationTransitionPackage($storage.'/missing.zip',str_repeat('0',64));$check('native ZIP absence fails closed',false);}catch(PublicUpdateException $e){$check('native ZIP absence fails closed',$e->errorCode==='zip_unavailable');}}

 writeFile($root.'/src/Emergency/Owner.php','drift');$refuse('protected source drift rejected','foundation_source_drift',$raw,$sig,$nextTrust);writeFile($root.'/src/Emergency/Owner.php',$files['src/Emergency/Owner.php']);
 writeFile($root.'/'.$trustPath,trust('fixture-rogue',1,$kp3));$refuse('unbound trust file rejected','foundation_trust_drift',$raw,$sig,$nextTrust);writeFile($root.'/'.$trustPath,$files[$trustPath]);
 $badState=$state;unset($badState['active_foundation_v1']);writeFile($statePath,enc($badState));$refuse('no automatic trust genesis','foundation_genesis_missing',$raw,$sig,$nextTrust);writeFile($statePath,enc($state));
 $marker=dirname($statePath).'/activation.lock';writeFile($marker,'fixture');$refuse('active transaction denies new authority','foundation_lifecycle_busy',$raw,$sig,$nextTrust);unlink($marker);
 $mutable=new ReflectionMethod($routine,'assertMutable');foreach(['emergency.php','src/Emergency/Owner.php','resources/update-trust-v1.json','recovery.php','config.php'] as $p){try{$mutable->invoke($routine,$p);$check('ordinary protected guard '.$p,false);}catch(PublicUpdateException $e){$check('ordinary protected guard '.$p,$e->errorCode==='stable_path_forbidden');}}
 // This is a separate disposable committed-state fixture for testing key generation rules.
 // It is not a transition execution; never claim an actual protected-owner upgrade.
 foreach($next as $p=>$b)writeFile($root.'/'.$p,$b);$state2=stateFor($next,$v2,'fixture-two',2);writeFile($statePath,enc($state2));
 $third=$next;$third['VERSION.txt']=$v3."\n";$third['src/Emergency/Owner.php']="<?php /* fixture owner 3 */\n";$third[$trustPath]=trust('fixture-three',3,$kp3);$m3=manifest($next,$third,$state2,$v3,3);$raw3=enc($m3);$sig3=signManifest($raw3,'fixture-two',$kp2,'fixture-three',$kp3);
 $receipt3=$routine->inspectFoundationTransitionAuthority($raw3,$sig3,$third[$trustPath]);$check('next committed fixture verifies second-generation rotation',$receipt3['rotation_verified']===true&&$receipt3['target_epoch']===3&&$receipt3['mutation_authorized']===false);
 $refuse('retired publisher cannot authorize next generation','foundation_contract_invalid',$raw3,signManifest($raw3,'fixture-one',$kp,'fixture-three',$kp3),$third[$trustPath]);
 $refuse('old signed manifest cannot replay on next generation','foundation_contract_invalid',$raw,$sig,$nextTrust);
 $check('second-generation admission is still read-only',file_get_contents($statePath)===enc($state2)&&file_get_contents($root.'/'.$trustPath)===$nextTrust);
 if(isset($argv[1]))writeFile($argv[1],enc(['scope'=>'disposable Ed25519 authorization and committed-state fixtures only; no activation, real signer or release','native_zip_verified'=>class_exists(ZipArchive::class),'passed'=>count($pass),'checks'=>$pass,'mutation_authorized'=>false,'release_ready'=>false]));
}finally{removeFixture($dir);sodium_memzero($kp);sodium_memzero($kp2);sodium_memzero($kp3);}
