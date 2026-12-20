<?php
declare(strict_types=1);
require $argv[1].'/src/Emergency/PublicUpdateException.php';
require $argv[1].'/src/Update/PublicHostHandler.php';
require $argv[1].'/src/Update/RoutinePublicUpdateService.php';
$engine=new Sokna\PublicEdge\Update\RoutinePublicUpdateService($argv[2],$argv[3],$argv[2].'/resources/update-trust-v1.json');
try {
 $result=$engine->inspectFirstHopOrigin(file_get_contents($argv[4]),file_get_contents($argv[5]));
 echo json_encode($result,JSON_THROW_ON_ERROR),"\n";
} catch (Sokna\PublicEdge\Emergency\PublicUpdateException $e) {echo json_encode(['error'=>$e->errorCode,'reason'=>$e->getMessage()],JSON_THROW_ON_ERROR),"\n";exit(4);}
