<?php
declare(strict_types=1);
$src=$argv[1];require $src.'/Emergency/PublicUpdateException.php';require $src.'/Update/RoutinePublicUpdateService.php';
$r=new \Sokna\PublicEdge\Update\RoutinePublicUpdateService('/fixture','/fixture-private','/fixture-private/trust');
$m=new ReflectionMethod($r,'firstHopFenceResponseQualified');$token=str_repeat('a',48);$n=0;
foreach([
 ['exact dynamic', 'HTTP/1.1 503 Service Unavailable','SOKNA-FENCE-'.$token,false,'',true],
 ['wrong token', 'HTTP/1.1 503 Service Unavailable','SOKNA-FENCE-'.str_repeat('b',48),false,'',false],
 ['200 token', 'HTTP/1.1 200 OK','SOKNA-FENCE-'.$token,false,'',false],
 ['dynamic 403', 'HTTP/1.1 403 Forbidden','Forbidden',false,'',false],
 ['private 403', 'HTTP/1.1 403 Forbidden','Forbidden',true,'AddHandler application/x-httpd-ea-php83',true],
 ['private leaked line', 'HTTP/1.1 403 Forbidden','AddHandler application/x-httpd-ea-php83',true,'AddHandler application/x-httpd-ea-php83',false],
 ['private leaked fence', 'HTTP/1.1 403 Forbidden','SOKNA temporary transaction fence',true,'',false],
 ['private redirect', 'HTTP/1.1 302 Found','Forbidden',true,'',false],
 ['private 404', 'HTTP/1.1 404 Not Found','Not Found',true,'',false],
 ['private timeout', '',false,true,'',false],
 ['private large body', 'HTTP/1.1 403 Forbidden',str_repeat('a',8193),true,'',false],
 ['private empty body', 'HTTP/1.1 403 Forbidden','',true,'',false],
 ['private exact 503', 'HTTP/2 503','SOKNA-FENCE-'.$token,true,'',true],
] as [$name,$status,$body,$private,$raw,$expected]){if($m->invoke($r,$status,$body,$token,$private,$raw)!==$expected)throw new RuntimeException($name);echo "PASS $name\n";$n++;}echo "$n controls passed\n";
