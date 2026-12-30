<?php
declare(strict_types=1);

use Sokna\Local\Domain\PublicEdge\PublicEdgeSyncException;
use Sokna\Local\Domain\PublicEdge\PublicUpdatePackagePreflight;
use Sokna\PublicEdge\Update\RoutinePublicUpdateService;

ini_set('display_errors','1');
ini_set('log_errors','1');
ini_set('error_log','php://stderr');
error_reporting(E_ALL);
fwrite(STDERR,"PUBLIC_LOCAL_TO_PUBLIC_DIAGNOSTIC_START\\n");
set_exception_handler(static function(Throwable $e):void{
    fwrite(STDERR,"PUBLIC_LOCAL_TO_PUBLIC_UNCAUGHT ".get_class($e)." ".$e->getMessage()." at ".$e->getFile().":".$e->getLine()."\\n");
});
register_shutdown_function(static function():void{
    $e=error_get_last();
    if(is_array($e)&&in_array($e['type'],[E_ERROR,E_PARSE,E_CORE_ERROR,E_COMPILE_ERROR],true)){
        fwrite(STDERR,"PUBLIC_LOCAL_TO_PUBLIC_FATAL ".json_encode($e,JSON_UNESCAPED_SLASHES)."\\n");
    }
});

function need(bool $ok,string $why): void
{
    if(!$ok){fwrite(STDERR,"FAIL ".$why."\n");exit(1);}
}
function jsonFile(string $path): array
{
    $raw=file_get_contents($path);
    if(!is_string($raw))throw new RuntimeException("cannot read ".$path);
    $value=json_decode($raw,true,512,JSON_THROW_ON_ERROR);
    if(!is_array($value))throw new RuntimeException("invalid JSON ".$path);
    return $value;
}
function treeDigest(array $map): string
{
    ksort($map,SORT_STRING);
    $ctx=hash_init('sha256');
    foreach($map as $path=>$sha)hash_update($ctx,(string)$path."\0".$sha."\n");
    return hash_final($ctx);
}
function removeTree(string $path): void
{
    if(!is_dir($path))return;
    foreach(scandir($path)?:[] as $name){
        if($name==='.'||$name==='..')continue;
        $item=$path.DIRECTORY_SEPARATOR.$name;
        if(is_dir($item)&&!is_link($item))removeTree($item);
        else @unlink($item);
    }
    @rmdir($path);
}
function baselineInventory(array $manifest,string $baseHtaccess,string $suffix): array
{
    $files=[];$map=[];
    foreach($manifest['files'] as $entry){
        $path=(string)$entry['path'];$sha=(string)$entry['sha256'];$size=(int)$entry['size'];
        if($path==='.htaccess'&&$suffix!==''){
            $raw=$baseHtaccess.$suffix;$sha=hash('sha256',$raw);$size=strlen($raw);
        }
        $map[$path]=$sha;
        $files[]=['path'=>$path,'sha256'=>$sha,'size_bytes'=>$size];
    }
    return [$files,$map,treeDigest($map)];
}
function writeBaselineComponent(ZipArchive $zip,array $manifest,string $root,string $suffix): array
{
    $map=[];
    foreach($manifest['files'] as $entry){
        $path=(string)$entry['path'];
        $bytes=$zip->getFromName('payload/'.$path);
        need(is_string($bytes),'38D baseline payload missing: '.$path);
        need(hash('sha256',$bytes)===(string)$entry['sha256'],'38D baseline payload hash mismatch: '.$path);
        if($path==='.htaccess')$bytes.=$suffix;
        $destination=$root.'/'.$path;
        if(!is_dir(dirname($destination))&&!mkdir(dirname($destination),0775,true)&&!is_dir(dirname($destination)))throw new RuntimeException('cannot create fixture directory');
        if(file_put_contents($destination,$bytes)!==strlen($bytes))throw new RuntimeException('cannot write baseline fixture file');
        $map[$path]=hash('sha256',$bytes);
    }
    return $map;
}
function localStatus(string $version,array $files,string $tree): array
{
    $routine=[
        'protocol'=>2,
        'format'=>'sokna-public-delta-v2',
        'managed_tree_policy'=>'sokna-public-runtime-excluded-v1',
        'current_version'=>$version,
        'active_version'=>$version,
        'managed_tree_sha256'=>$tree,
        'expected_managed_tree_sha256'=>$tree,
        'managed_tree_matches_expected'=>true,
        'staged'=>null,
        'pending_verification'=>null,
        'activation_journal'=>null,
        'db_forward_fence'=>null,
        'interrupted_activation'=>false,
        'emergency_state_reconciliation_pending'=>false,
        'bridge_unlock_pending'=>false,
        'maintenance_release_pending'=>false
    ];
    $protocols=['routine_delta_v2'=>true,'public_multi_baseline_exact_v1'=>true];
    $status=['ok'=>true,'protocols'=>$protocols,'routine_update'=>$routine];
    $diagnostics=[
        'ok'=>true,
        'protocols'=>$protocols,
        'health'=>['ok'=>true,'database'=>'ready','version'=>$version,'pending_migrations'=>0],
        'routine_update'=>$routine,
        'managed_inventory'=>['count'=>count($files),'managed_tree_sha256'=>$tree,'files'=>$files]
    ];
    return [$status,$diagnostics];
}
function verifyPublicReceiver(
    string $candidatePath,
    array $candidateManifest,
    string $candidateHtaccess,
    ZipArchive $baselineZip,
    array $baselineManifest,
    string $baseVersion,
    string $suffix,
    string $fixtureRoot
): array {
    $componentRoot=$fixtureRoot.'/component';
    $storageRoot=$fixtureRoot.'/storage';
    if(!mkdir($componentRoot,0775,true)||!mkdir($storageRoot,0775,true))throw new RuntimeException('cannot create receiver fixture roots');
    $map=writeBaselineComponent($baselineZip,$baselineManifest,$componentRoot,$suffix);
    $rawTree=treeDigest($map);
    $stateDir=$storageRoot.'/routine-update-v2';
    if(!mkdir($stateDir,0775,true))throw new RuntimeException('cannot create routine state directory');
    $state=[
        'format'=>'sokna-public-routine-update-state-v2',
        'schema_version'=>2,
        'managed_tree_policy'=>'sokna-public-runtime-excluded-v1',
        'active_version'=>$baseVersion,
        'active_product_tree_sha256'=>$rawTree,
        'active_managed_tree_sha256'=>$rawTree,
        'previous_version'=>'',
        'lkg_recovery_id'=>'',
        'staged'=>null,
        'pending_verification'=>null,
        'activation_journal'=>null,
        'db_forward_fence'=>null,
        'history'=>[]
    ];
    $statePath=$stateDir.'/state.json';
    file_put_contents($statePath,json_encode($state,JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR));
    $stateHashBefore=hash_file('sha256',$statePath);
    $service=new RoutinePublicUpdateService($componentRoot,$storageRoot,$componentRoot.'/resources/update-trust-v1.json');
    $candidateZip=new ZipArchive();
    need($candidateZip->open($candidatePath)===true,'candidate package cannot be opened by Public receiver');
    $rawManifest=$candidateZip->getFromName('manifest.json');
    need(is_string($rawManifest),'candidate manifest missing');
    $method=new ReflectionMethod(RoutinePublicUpdateService::class,'verifyUnifiedFullZip');
    $method->setAccessible(true);
    $result=$method->invoke($service,$candidateZip,$candidateManifest,$rawManifest,null);
    $candidateZip->close();
    need(is_array($result)&&is_array($result['manifest']??null),'Public receiver did not return normalized routine package');
    $normalized=$result['manifest'];
    need(($normalized['format']??null)==='sokna-public-delta-v2','Public receiver did not normalize to the shared Routine format');
    need(($normalized['base']['version']??null)===$baseVersion,'Public receiver selected the wrong installed baseline');
    need(($normalized['version']??null)===($candidateManifest['version']??null),'Public receiver changed candidate version');
    need(($normalized['provenance']['strict_multibaseline_v1']??false)===true,'Public receiver did not mark strict multi-baseline admission');
    need(($result['signature_status']??null)==='operator_selected_hash_verified','Public receiver did not apply the keyless operator-selected hash contract');
    need(($result['payload_overrides']['.htaccess']??null)===$candidateHtaccess.$suffix,'Public receiver did not preserve the host handler bytes');
    $hostProof=$normalized['provenance']['host_handler_v1']??null;
    need(is_array($hostProof),'Public receiver did not return the host-handler proof');
    need(hash_file('sha256',$statePath)===$stateHashBefore,'Public receiver verification mutated routine state');
    $deltaRows=[];
    foreach((array)($normalized['files']??[]) as $entry){
        if(!is_array($entry))continue;
        $deltaRows[]=['path'=>(string)($entry['path']??''),'sha256'=>(string)($entry['sha256']??'')];
    }
    usort($deltaRows,static fn(array $a,array $b):int=>strcmp($a['path'],$b['path']));
    $deltaPaths=array_values(array_map(static fn(array $e):string=>$e['path'],$deltaRows));
    $deltaDeletes=array_values((array)($normalized['deletes']??[]));
    $deltaCatalogSha=hash('sha256',json_encode(['changed_paths'=>$deltaPaths,'deletes'=>$deltaDeletes],JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR));
    return [
        'status'=>'PASS',
        'base_version'=>$baseVersion,
        'target_version'=>$normalized['version'],
        'normalized_format'=>$normalized['format'],
        'strict_multibaseline_v1'=>true,
        'signature_status'=>$result['signature_status'],
        'host_handler_classification'=>$hostProof['classification']??'verified',
        'delta_file_count'=>count($deltaRows),
        'delta_paths'=>$deltaPaths,
        'delta_deletes'=>$deltaDeletes,
        'delta_catalog_sha256'=>$deltaCatalogSha,
        'state_unchanged'=>true
    ];
}

if($argc!==6&&$argc!==7)throw new RuntimeException('usage: test_public_local_to_public_38d.php candidate.zip baseline-38d-dir [baseline-38e-dir] local-source public-source receipt.json');
$publicRoot=dirname(__DIR__,2);
$candidatePath=$argv[1];$baselineDir=$argv[2];$baselineEdir=$argc===7?$argv[3]:'';$localRoot=$argc===7?$argv[4]:$argv[3];$publicSourceRoot=$argc===7?$argv[5]:$argv[4];$receiptPath=$argc===7?$argv[6]:$argv[5];
fwrite(STDERR,'PUBLIC_LOCAL_TO_PUBLIC_INPUT_CHECK\\n');
need(is_file($candidatePath),'candidate ZIP is missing');
need(is_dir($baselineDir)&&is_dir($localRoot)&&is_dir($publicSourceRoot),'38D baseline artifact or pinned Local/Public checkout is missing');
$localCommitLines=[];$localCommitExit=0;
exec('git -C '.escapeshellarg($localRoot).' rev-parse HEAD 2>/dev/null',$localCommitLines,$localCommitExit);
$localCommit=$localCommitExit===0?trim(implode("\\n",$localCommitLines)):'';
need(preg_match('/^[a-f0-9]{40}$/D',$localCommit)===1,'pinned Local commit cannot be resolved');

require_once $localRoot.'/apps/local/src/Domain/PublicEdge/PublicEdgeSyncException.php';
require_once $localRoot.'/apps/local/src/Domain/PublicEdge/PublicUpdatePackagePreflight.php';
require_once $publicSourceRoot.'/apps/public/src/Emergency/PublicUpdateException.php';
require_once $publicSourceRoot.'/apps/public/src/Update/PublicHostHandler.php';
require_once $publicSourceRoot.'/apps/public/src/Update/RoutinePublicUpdateService.php';

$accepted=jsonFile($publicRoot.'/release-ops/public-accepted-fixes.json');
$spec=$accepted['reviewed_guest_home_parity']['candidate_qa']['installed_baseline_artifact']??null;
need(is_array($spec)&&($spec['field_acceptance_status']??null)==='accepted_live_38d','pinned field-accepted 38D baseline metadata missing');
$baselineReceipt=jsonFile($baselineDir.'/factory-build-receipt.json');
foreach(['version','source_commit','package_sha256','target_tree_sha256','origin_sha256'] as $key){
    need(($baselineReceipt[$key]??null)===($spec[$key]??null),'baseline receipt mismatch: '.$key);
}
$baselinePackage=$baselineDir.'/'.$baselineReceipt['package'];
need(is_file($baselinePackage),'38D baseline package file missing');
need(hash_file('sha256',$baselinePackage)===$spec['package_sha256'],'38D baseline package hash mismatch');
$baselineZip=new ZipArchive();
need($baselineZip->open($baselinePackage)===true,'38D baseline package cannot be opened');
$baselineRaw=$baselineZip->getFromName('manifest.json');
need(is_string($baselineRaw),'38D baseline manifest missing');
$baselineManifest=json_decode($baselineRaw,true,512,JSON_THROW_ON_ERROR);
$baseVersion=(string)$baselineManifest['version'];
need($baseVersion===$spec['version'],'38D baseline manifest version mismatch');
need(($baselineManifest['target_managed_tree_sha256']??null)===$spec['target_tree_sha256'],'38D baseline target tree mismatch');
$baseHtaccess=$baselineZip->getFromName('payload/.htaccess');
need(is_string($baseHtaccess)&&hash('sha256',$baseHtaccess)===$spec['product_htaccess_sha256'],'38D baseline .htaccess mismatch');
$baselineMap=[];
foreach($baselineManifest['files'] as $entry)$baselineMap[(string)$entry['path']]=(string)$entry['sha256'];
need(treeDigest($baselineMap)===$spec['target_tree_sha256'],'38D baseline file list does not reproduce the accepted product tree');

$candidateZipProbe=new ZipArchive();
need($candidateZipProbe->open($candidatePath)===true,'candidate ZIP cannot be opened');
$candidateRaw=$candidateZipProbe->getFromName('manifest.json');
need(is_string($candidateRaw),'candidate manifest missing');
$candidateManifest=json_decode($candidateRaw,true,512,JSON_THROW_ON_ERROR);
$candidateHtaccess=$candidateZipProbe->getFromName('payload/.htaccess');
need(is_string($candidateHtaccess),'38E candidate .htaccess missing');
$candidateVersion=(string)($candidateManifest['version']??'');
fwrite(STDERR,'PUBLIC_LOCAL_TO_PUBLIC_BASELINES_LOADED '.json_encode(['base'=>$baseVersion,'candidate'=>$candidateVersion])."\\n");
$candidateCode=match($candidateVersion){
    '3.0.0-g3.6-workspace.38e'=>'38e',
    '3.0.0-g3.6-workspace.38f'=>'38f',
    '3.0.0-g3.6-workspace.38g'=>'38g',
    '3.1.0-g3.6-workspace.38h'=>'38h',
    '3.1.1-g3.6-workspace.38i'=>'38i',
    default=>''
};
need($candidateCode!=='','candidate is not an allowed Local-to-Public successor: '.$candidateVersion);
$extended=in_array($candidateCode,['38g','38h','38i'],true);
$currentBaseline=in_array($candidateCode,['38h','38i'],true)&&getenv('SOKNA_QA_CURRENT_BASELINE')==='38g';
$secondaryCode=$currentBaseline?'38g':'38e';
$targetMap=[];
foreach($candidateManifest['files'] as $entry)$targetMap[(string)$entry['path']]=(string)$entry['sha256'];
need(treeDigest($targetMap)===($candidateManifest['target_managed_tree_sha256']??null),'candidate target tree mismatch');
$baselineRows=$candidateManifest['compatibility']['supported_baselines']??[];
$matched=null;
foreach($baselineRows as $row)if(($row['version']??null)===$baseVersion)$matched=$row;
need(is_array($matched),'candidate package does not declare the installed 38D baseline');
need(($matched['managed_tree_sha256']??null)===$spec['target_tree_sha256'],'candidate 38D baseline tree identity mismatch');
need(base64_decode((string)($matched['product_htaccess_base64']??''),true)===$baseHtaccess,'candidate 38D baseline .htaccess bytes mismatch');
$identityRaw=$candidateZipProbe->getFromName('payload/resources/release-identity-v1.json');
need(is_string($identityRaw),'candidate release identity resource missing');
$identity=json_decode($identityRaw,true,512,JSON_THROW_ON_ERROR);
need(in_array($baseVersion,(array)($identity['baseline']['source_versions']??[]),true),'candidate release identity omits installed 38D source version');

$baselineEZip=null;$baselineEManifest=null;$baseEVersion=null;$baseEHtaccess=null;$specE=null;$live38eSuffix='';
if($extended){
    need($baselineEdir!==''&&is_dir($baselineEdir),'38G requires the exact field-accepted 38E baseline artifact directory');
    $catalog=jsonFile($publicRoot.'/release-ops/baselines/public-'.($currentBaseline?'38h':'38g').'-baseline-origin-catalog.json');
    $catalogRow=null;
    foreach(($catalog['entries']??[]) as $row){
        if(($row['identity']['public']['version']??null)===('3.0.0-g3.6-workspace.'.$secondaryCode)){$catalogRow=$row;break;}
    }
    need(is_array($catalogRow)&&($catalogRow['origin']??null)==='delta','38G catalog lacks the exact 38E delta origin');
    $specE=$catalogRow['evidence']??null;
    need(is_array($specE)&&($specE['field_acceptance_status']??null)===($currentBaseline?'live_activation_and_inventory_verified_full_field_acceptance_pending':'accepted_live_38e'),'38E live field-acceptance evidence missing');
    need(($catalogRow['source_archive_sha256']??null)===($specE['package_sha256']??null),'38E package hash evidence mismatch');
    need(($specE['field_acceptance_checkpoint']??null)===($currentBaseline?'sokna-public-support-1798536944945.json':'sokna-public-support-1798447600050.json'),'38E support checkpoint pin mismatch');
    need(($specE['live_version']??null)===('3.0.0-g3.6-workspace.'.$secondaryCode),'38E live version pin mismatch');
    $baselineEReceipt=jsonFile($baselineEdir.'/factory-build-receipt.json');
    foreach(['package','version','source_commit','package_sha256','target_tree_sha256','origin_sha256'] as $key){
        $expected=$key==='package'?$catalogRow['source_archive']:($key==='package_sha256'?$catalogRow['source_archive_sha256']:($key==='version'?$catalogRow['identity']['public']['version']:($key==='target_tree_sha256'?$catalogRow['identity']['public']['managed_tree_sha256']:($key==='source_commit'?$specE['source_commit']:$specE['origin_sha256']))));
        need(($baselineEReceipt[$key]??null)===$expected,'38E baseline receipt mismatch: '.$key);
    }
    need(($baselineEReceipt['production_authorized']??null)===false&&($baselineEReceipt['installation_authorized']??null)===false&&($baselineEReceipt['release_ready']??null)===false,'38E source artifact must remain QA-only');
    $baselineEPackage=$baselineEdir.'/'.$baselineEReceipt['package'];
    need(is_file($baselineEPackage),'38E baseline package file missing');
    need(hash_file('sha256',$baselineEPackage)===$catalogRow['source_archive_sha256'],'38E baseline package SHA-256 mismatch');
    $baselineEZip=new ZipArchive();
    need($baselineEZip->open($baselineEPackage)===true,'38E baseline package cannot be opened');
    $baselineERaw=$baselineEZip->getFromName('manifest.json');
    need(is_string($baselineERaw),'38E baseline manifest missing');
    $baselineEManifest=json_decode($baselineERaw,true,512,JSON_THROW_ON_ERROR);
    $baseEVersion=(string)$baselineEManifest['version'];
    need($baseEVersion===$catalogRow['identity']['public']['version'],'38E baseline manifest version mismatch');
    need(($baselineEManifest['target_managed_tree_sha256']??null)===$catalogRow['identity']['public']['managed_tree_sha256'],'38E baseline target tree mismatch');
    $baseEHtaccess=$baselineEZip->getFromName('payload/.htaccess');
    need(is_string($baseEHtaccess)&&hash('sha256',$baseEHtaccess)===($specE['product_htaccess_sha256']??null),'38E baseline product .htaccess mismatch');
    $baselineEMap=[];
    foreach($baselineEManifest['files'] as $entry)$baselineEMap[(string)$entry['path']]=(string)$entry['sha256'];
    need(treeDigest($baselineEMap)===$catalogRow['identity']['public']['managed_tree_sha256'],'38E baseline file list does not reproduce its accepted product tree');
    need(count($candidateManifest['compatibility']['supported_baselines']??[])===($candidateCode==='38i'?5:($candidateCode==='38h'?4:3)),'38G must declare exactly three accepted baseline identities');
    $matchedE=null;
    foreach($candidateManifest['compatibility']['supported_baselines']??[] as $row)if(($row['version']??null)===$baseEVersion)$matchedE=$row;
    need(is_array($matchedE),'38G package does not declare the installed 38E baseline');
    need(($matchedE['managed_tree_sha256']??null)===$catalogRow['identity']['public']['managed_tree_sha256'],'candidate 38E baseline tree identity mismatch');
    need(base64_decode((string)($matchedE['product_htaccess_base64']??''),true)===$baseEHtaccess,'candidate 38E baseline .htaccess bytes mismatch');
    need(in_array($baseEVersion,(array)($identity['baseline']['source_versions']??[]),true),'candidate release identity omits installed 38E source version');
    $live38eSuffix="\n# php -- BEGIN cPanel-generated handler, do not edit\n# Set the “ea-php82” package as the default “PHP” programming language.\n<IfModule mime_module>\n  AddHandler application/x-httpd-ea-php82 .php .php8 .phtml\n</IfModule>\n# php -- END cPanel-generated handler, do not edit\n";
    need(strlen($baseEHtaccess.$live38eSuffix)===(int)($specE['live_htaccess_size_bytes']??0),'38E live cPanel .htaccess size does not match support evidence');
    need(hash('sha256',$baseEHtaccess.$live38eSuffix)===($specE['live_htaccess_sha256']??null),'38E live cPanel .htaccess bytes do not match support evidence');
    [$live38eFiles,$live38eMap,$live38eTree]=baselineInventory($baselineEManifest,$baseEHtaccess,$live38eSuffix);
    need($live38eTree===($specE['live_managed_tree_sha256']??null),'38E exact cPanel EA-PHP82 inventory does not reproduce the live Public tree');
    need($live38eTree===($specE['live_expected_managed_tree_sha256']??null),'38E live managed tree is not the expected tree');
}

$generatedSourceFiles=['VERSION.txt','src/Update/emergency-owner-v1.json','resources/build-provenance.json','resources/release-identity-v1.json'];
$sourceBytesVerified=0;
foreach($candidateManifest['files'] as $entry){
    $path=(string)$entry['path'];
    if(in_array($path,$generatedSourceFiles,true))continue;
    $sourcePath=$publicSourceRoot.'/apps/public/'.$path;
    need(is_file($sourcePath),'canonical Public source file missing: '.$path);
    $sourceBytes=file_get_contents($sourcePath);
    $payloadBytes=$candidateZipProbe->getFromName('payload/'.$path);
    need(is_string($sourceBytes)&&is_string($payloadBytes),'canonical source/payload read failed: '.$path);
    need(hash('sha256',$sourceBytes)===(string)$entry['sha256']&&hash('sha256',$payloadBytes)===(string)$entry['sha256'],'canonical source byte mismatch: '.$path);
    $sourceBytesVerified++;
}
need($sourceBytesVerified===count($candidateManifest['files'])-count($generatedSourceFiles),'canonical source byte coverage count mismatch');

$acceptedFixes=jsonFile($publicRoot.'/release-ops/public-accepted-fixes.json');
$requiredFixes=$acceptedFixes['required_files']??[];
need(is_array($requiredFixes)&&count($requiredFixes)>0,'accepted Public fix manifest is missing');
$acceptedFixCount=0;
foreach($requiredFixes as $fix){
    $path=(string)($fix['path']??'');$sha=(string)($fix['sha256']??'');
    need($path!==''&&preg_match('/^[a-f0-9]{64}$/D',$sha)===1,'accepted Public fix manifest row is invalid');
    need(($targetMap[$path]??null)===$sha,'accepted Public fix hash is not preserved in candidate: '.$path);
    $payloadBytes=$candidateZipProbe->getFromName('payload/'.$path);
    need(is_string($payloadBytes)&&hash('sha256',$payloadBytes)===$sha,'accepted Public fix payload bytes differ: '.$path);
    $acceptedFixCount++;
}
need($acceptedFixCount===count($requiredFixes),'accepted Public fix coverage count mismatch');

$candidateZipProbe->close();

$publisher=file_get_contents($localRoot.'/apps/local/src/Domain/PublicEdge/PublicEdgePublisherService.php');
$adapter=file_get_contents($publicSourceRoot.'/apps/public/src/Http/EmergencyLocalHttpAdapter.php');
$routineSource=file_get_contents($publicSourceRoot.'/apps/public/src/Update/RoutinePublicUpdateService.php');
$bridgeSource=file_get_contents($publicSourceRoot.'/apps/public/src/Update/IndependentEmergencyRoutineBridge.php');
$emergencyEntry=file_get_contents($publicSourceRoot.'/apps/public/emergency.php');
need(is_string($publisher)&&str_contains($publisher,"'/api/v1/local/update/v3':'/api/v1/local/update/v2'")&&str_contains($publisher,"['mode']==='universal_full'"),'Local publisher does not route universal-full packages through v3');
need(is_string($adapter)&&str_contains($adapter,"'/api/v1/local/update/v3/upload/start'=>'/api/v1/local/update/v2/upload/start'")&&str_contains($adapter,'$strictV3=isset($v3Routes[$path])')&&str_contains($adapter,'$routine->supportsStrictMultiBaselineV1()')&&str_contains($adapter,'$routine->finishUpload(')&&is_string($routineSource)&&str_contains($routineSource,'function supportsStrictMultiBaselineV1')&&str_contains($routineSource,'private function verifyUnifiedFullZip('),'Public v3 transport does not converge on the shared Routine engine');
need(is_string($bridgeSource)&&str_contains($bridgeSource,'RoutinePublicUpdateService')&&str_contains($bridgeSource,'$this->routine->stageUploadedDeltaZip($path')&&str_contains($bridgeSource,"'emergency:'")&&is_string($emergencyEntry)&&str_contains($emergencyEntry,'IndependentEmergencyRoutineBridge'),'Public Emergency bridge does not converge on the same Routine engine');

$profiles=[
    ['id'=>'exact','suffix'=>''],
    ['id'=>'cpanel_ea_php83','suffix'=>"\n# php -- BEGIN cPanel-generated handler, do not edit\n<IfModule mime_module>\n  AddHandler application/x-httpd-ea-php83 .php .php8 .phtml\n</IfModule>\n# php -- END cPanel-generated handler, do not edit\n"]
];
$profileReceipts=[];
$tempRoot=sys_get_temp_dir().'/sokna-local-public-38d-'.bin2hex(random_bytes(6));
if(!mkdir($tempRoot,0775,true))throw new RuntimeException('cannot create temporary Local-to-Public fixture root');
try{
    fwrite(STDERR,'PUBLIC_LOCAL_TO_PUBLIC_38D_ROUTE_BEGIN\\n');
    foreach($profiles as $profile){
        [$inventoryFiles,$inventoryMap,$rawTree]=baselineInventory($baselineManifest,$baseHtaccess,$profile['suffix']);
        [$status,$diagnostics]=localStatus($baseVersion,$inventoryFiles,$rawTree);
        $localResult=PublicUpdatePackagePreflight::inspect($candidatePath,$status,static fn():array=>$diagnostics);
        need(($localResult['mode']??null)==='universal_full','Local preflight did not select universal_full for 38D: '.$profile['id']);
        $fixtureRoot=$tempRoot.'/'.$profile['id'];
        if(!mkdir($fixtureRoot,0775,true))throw new RuntimeException('cannot create profile fixture root');
        $receiver=verifyPublicReceiver(
            $candidatePath,$candidateManifest,$candidateHtaccess,
            $baselineZip,$baselineManifest,$baseVersion,$profile['suffix'],
            $fixtureRoot
        );
        $profileReceipts[$profile['id']]=[
            'local_preflight'=>'PASS',
            'local_mode'=>$localResult['mode'],
            'public_receiver'=>$receiver
        ];
    }

    $exactDelta=$profileReceipts['exact']['public_receiver'];
    $handlerDelta=$profileReceipts['cpanel_ea_php83']['public_receiver'];
    need($exactDelta['delta_paths']===$handlerDelta['delta_paths']&&$exactDelta['delta_catalog_sha256']===$handlerDelta['delta_catalog_sha256'],'exact and cPanel profiles produced different update delta catalogs');
    need($exactDelta['delta_deletes']===[]&&$handlerDelta['delta_deletes']===[],'38D-to-candidate package unexpectedly deletes managed files');
    $deltaCatalog=[
        'format'=>'sokna-public-delta-catalog-v1',
        'package_sha256'=>hash_file('sha256',$candidatePath),
        'baseline_version'=>$baseVersion,
        'changed_paths'=>$exactDelta['delta_paths'],
        'deletes'=>$exactDelta['delta_deletes'],
        'changed_file_count'=>$exactDelta['delta_file_count'],
        'catalog_sha256'=>$exactDelta['delta_catalog_sha256']
    ];

    [$inventoryFiles,$inventoryMap,$rawTree]=baselineInventory($baselineManifest,$baseHtaccess,'');
    [$status,$diagnostics]=localStatus($baseVersion,$inventoryFiles,$rawTree);
    $bad=$candidateManifest;
    $bad['compatibility']['supported_baselines']=array_values(array_filter(
        $bad['compatibility']['supported_baselines']??[],
        static fn(array $row):bool=>($row['version']??null)!==$baseVersion
    ));
    $rejected=false;
    try{
        PublicUpdatePackagePreflight::check($bad,$status,static fn():array=>$diagnostics);
    }catch(PublicEdgeSyncException $e){$rejected=true;}
    need($rejected,'Local preflight accepted a candidate after its exact 38D baseline was removed');


    $profileReceipts38e=[];$deltaCatalog38e=null;
    if($extended){
        fwrite(STDERR,'PUBLIC_LOCAL_TO_PUBLIC_SECOND_BASELINE_BEGIN '.json_encode(['code'=>$candidateCode,'secondary'=>$secondaryCode,'current'=>$currentBaseline])."\\n");
        $profiles38e=[
            ['id'=>'exact','suffix'=>''],
            ['id'=>'cpanel_ea_php82_live','suffix'=>$live38eSuffix]
        ];
        foreach($profiles38e as $profile){
            [$inventoryFiles,$inventoryMap,$rawTree]=baselineInventory($baselineEManifest,$baseEHtaccess,$profile['suffix']);
            if($profile['id']==='cpanel_ea_php82_live'){
                need($rawTree===$specE['live_managed_tree_sha256'],'38E cPanel profile drifted from exact live host tree');
            }
            [$status,$diagnostics]=localStatus($baseEVersion,$inventoryFiles,$rawTree);
            $localResult=PublicUpdatePackagePreflight::inspect($candidatePath,$status,static fn():array=>$diagnostics);
            need(($localResult['mode']??null)==='universal_full','Local preflight did not select universal_full for 38E: '.$profile['id']);
            $fixtureRoot=$tempRoot.'/38e-'.$profile['id'];
            if(!mkdir($fixtureRoot,0775,true))throw new RuntimeException('cannot create 38E profile fixture root');
            $receiver=verifyPublicReceiver(
                $candidatePath,$candidateManifest,$candidateHtaccess,
                $baselineEZip,$baselineEManifest,$baseEVersion,$profile['suffix'],
                $fixtureRoot
            );
            $profileReceipts38e[$profile['id']]=[
                'local_preflight'=>'PASS',
                'local_mode'=>$localResult['mode'],
                'public_receiver'=>$receiver
            ];
        }
        $exact38e=$profileReceipts38e['exact']['public_receiver'];
        $live38e=$profileReceipts38e['cpanel_ea_php82_live']['public_receiver'];
        need($exact38e['delta_paths']===$live38e['delta_paths']&&$exact38e['delta_catalog_sha256']===$live38e['delta_catalog_sha256'],'38E exact and live cPanel profiles produced different update delta catalogs');
        need($exact38e['delta_deletes']===[]&&$live38e['delta_deletes']===[],'38E-to-38G package unexpectedly deletes managed files');
        $deltaCatalog38e=[
            'format'=>'sokna-public-delta-catalog-v1',
            'package_sha256'=>hash_file('sha256',$candidatePath),
            'baseline_version'=>$baseEVersion,
            'changed_paths'=>$exact38e['delta_paths'],
            'deletes'=>$exact38e['delta_deletes'],
            'changed_file_count'=>$exact38e['delta_file_count'],
            'catalog_sha256'=>$exact38e['delta_catalog_sha256']
        ];
        [$inventoryFiles,$inventoryMap,$rawTree]=baselineInventory($baselineEManifest,$baseEHtaccess,$live38eSuffix);
        [$status,$diagnostics]=localStatus($baseEVersion,$inventoryFiles,$rawTree);
        $badE=$candidateManifest;
        $badE['compatibility']['supported_baselines']=array_values(array_filter(
            $badE['compatibility']['supported_baselines']??[],
            static fn(array $row):bool=>($row['version']??null)!==$baseEVersion
        ));
        $rejectedE=false;
        try{
            PublicUpdatePackagePreflight::check($badE,$status,static fn():array=>$diagnostics);
        }catch(PublicEdgeSyncException $e){$rejectedE=true;}
        need($rejectedE,'Local preflight accepted a candidate after its exact 38E baseline was removed');
    }

    fwrite(STDERR,'PUBLIC_LOCAL_TO_PUBLIC_RECEIPT_BUILD\\n');
    $receipt=[
        'schema'=>$extended?'sokna-public-local-to-public-'.$candidateCode.'-qa-v1':'sokna-public-local-to-public-38d-qa-v1',
        'candidate_version'=>$candidateVersion,
        'candidate_code'=>$candidateCode,
        'candidate_package_sha256'=>hash_file('sha256',$candidatePath),
        'candidate_target_tree_sha256'=>$candidateManifest['target_managed_tree_sha256'],
        'installed_baseline_version'=>$baseVersion,
        'installed_baseline_package_sha256'=>$spec['package_sha256'],
        'installed_baseline_tree_sha256'=>$spec['target_tree_sha256'],
        'local_branch'=>'migration/scm-mig-20261209',
        'local_branch_commit'=>$localCommit,
        'local_transport'=>'/api/v1/local/update/v3',
        'public_transport'=>'v3 routes mapped to the shared RoutinePublicUpdateService',
        'profiles'=>$profileReceipts,
        'additional_installed_baseline'=>$extended?[
            'version'=>$baseEVersion,
            'package_sha256'=>$catalogRow['source_archive_sha256'],
            'target_tree_sha256'=>$catalogRow['identity']['public']['managed_tree_sha256'],
            'live_host_tree_sha256'=>$specE['live_managed_tree_sha256'],
            'live_handler_profile'=>$specE['live_handler_profile'],
            'profiles'=>$profileReceipts38e,
            'delta_catalog'=>$deltaCatalog38e,
            ('negative_missing_'.$secondaryCode.'_baseline')=>'REJECTED'
        ]:null,
        'canonical_source_byte_equivalence'=>[
            'status'=>'PASS',
            'verified_files'=>$sourceBytesVerified,
            'generated_files_excluded'=>$generatedSourceFiles
        ],
        'accepted_fix_preservation'=>[
            'status'=>'PASS',
            'verified_files'=>$acceptedFixCount,
            'manifest_file'=>'release-ops/public-accepted-fixes.json'
        ],
        'delta_catalog'=>$deltaCatalog,
        'two_route_same_routine_contract'=>'PASS',
        'emergency_route'=>'IndependentEmergencyRoutineBridge -> RoutinePublicUpdateService::stageUploadedDeltaZip',
        'negative_missing_38d_baseline'=>'REJECTED',
        ('negative_missing_'.$secondaryCode.'_baseline')=>$extended?'REJECTED':null,
        'stage_or_activation_performed'=>false,
        'live_host_mutation'=>false,
        'field_acceptance_of_candidate'=>false,
        'production_authorized'=>false,
        'release_ready'=>false
    ];
    if(!is_dir(dirname($receiptPath))&&!mkdir(dirname($receiptPath),0775,true)&&!is_dir(dirname($receiptPath)))throw new RuntimeException('cannot create receipt directory');
    file_put_contents($receiptPath,json_encode($receipt,JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR)."\n");
    if($extended){
        echo "PASS Local-to-Public 38D/{$secondaryCode}-to-{$candidateCode} universal-full preflight; Public Routine receiver admission; exact cPanel EA-PHP82 live-host profile reproduced; both missing-baseline cases rejected; no stage/activation/host mutation\n";
    }else{
        echo "PASS Local-to-Public 38D-to-{$candidateCode} universal-full preflight; Public Routine receiver admission; exact and cPanel EA-PHP83 handler preservation; missing baseline rejected; no stage/activation/host mutation\n";
    }
} finally {
    if($baselineEZip instanceof ZipArchive)$baselineEZip->close();
    $baselineZip->close();
    removeTree($tempRoot);
}
