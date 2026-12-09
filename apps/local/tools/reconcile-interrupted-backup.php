<?php
declare(strict_types=1);

// Local operator only. Do not run with Local web, Runtime, Print Agent or
// other writers active. This command never starts restore or changes a business row.
if(PHP_SAPI!=='cli'){http_response_code(404);exit(2);}
if($argc!==2||$argv[1]!=='--confirm-services-stopped'){
    fwrite(STDERR,"Offline maintenance only. Stop all writers and pass --confirm-services-stopped.\n");exit(2);
}
require dirname(__DIR__).'/bootstrap.php';
try{
    $path=dirname(__DIR__,2).'/config.php';
    if(!is_file($path)||is_link($path))throw new RuntimeException('Installation config unavailable');
    $cfg=require $path;
    if(!is_array($cfg)||empty($cfg['installation']['id'])||empty($cfg['app']['data_dir']))throw new RuntimeException('Installation config invalid');
    $core=sokna_local_bootstrap($cfg);
    if(realpath($core->observability()->dataRoot())!==realpath((string)$cfg['app']['data_dir'])||realpath((string)$cfg['app']['data_dir'])===false)throw new RuntimeException('Data root mismatch');
    $result=$core->businessBackup()->reconcileInterruptedSeedOffline();
    echo json_encode(['success'=>true,'reconciliation'=>$result],JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR).PHP_EOL;
}catch(\Sokna\Local\Domain\Recovery\RecoveryException $e){
    fwrite(STDERR,json_encode(['success'=>false,'code'=>$e->errorCode,'message'=>$e->getMessage()],JSON_UNESCAPED_UNICODE).PHP_EOL);exit(1);
}catch(Throwable){fwrite(STDERR,"Offline reconciliation could not be verified; preserve files.\n");exit(1);}
