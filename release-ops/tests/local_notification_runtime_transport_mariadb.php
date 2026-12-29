<?php
declare(strict_types=1);
if(getenv('GITHUB_ACTIONS')!=='true'||getenv('SOKNA_RUNTIME_PUSH_FIXTURE')!=='YES')throw new RuntimeException('Disposable CI only');
$root=dirname(__DIR__,2).'/apps/local';
require $root.'/bootstrap.php';
use Sokna\Local\Core\Config;
use Sokna\Local\Core\Migrations;
use Sokna\Local\Domain\Notifications\NotificationException;
use Sokna\Local\Domain\Notifications\NotificationService;
use Sokna\Local\Domain\Notifications\VapidKeyPair;
function ck(bool $b,string $label):void{if(!$b)throw new RuntimeException('FAIL '.$label);echo 'PASS '.$label.PHP_EOL;}
function scalar(PDO $p,string $sql,array $args=[]):mixed{$s=$p->prepare($sql);$s->execute($args);return $s->fetchColumn();}
function rmTree(string $p):void{if(is_dir($p)&&!is_link($p)){foreach(scandir($p)?:[] as $n)if($n!=='.'&&$n!=='..')rmTree($p.'/'.$n);@rmdir($p);}else @unlink($p);}
function rejects(callable $f,string $code):bool{try{$f();return false;}catch(NotificationException $e){return $e->errorCode===$code;}}
$dsn='mysql:host=127.0.0.1;port=3306;charset=utf8mb4';$options=[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_EMULATE_PREPARES=>false];
$adminDb=new PDO($dsn,'root','fixture-db-only',$options);
$db='sokna_runtime_push_'.bin2hex(random_bytes(5));$tmp=rtrim((string)getenv('RUNNER_TEMP'),'/').'/'.$db;
mkdir($tmp.'/data/runtime',0700,true);mkdir($tmp.'/data/secrets',0700,true);mkdir($tmp.'/data/guest-media',0700,true);
$proc=null;$created=false;
try{
    $adminDb->exec('CREATE DATABASE '.$db.' CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');$created=true;
    $pdo=new PDO($dsn.';dbname='.$db,'root','fixture-db-only',$options);
    $configPath=dirname($root).'/config.php';
    if(file_exists($configPath)||is_link($configPath))throw new RuntimeException('Existing configuration refused');
    $handle=fopen($configPath,'xb');if($handle===false)throw new RuntimeException('Fixture config could not be created');
    try{
        fwrite($handle,'<?php return '.var_export(['app'=>['data_dir'=>$tmp.'/data']],true).';');fclose($handle);$handle=null;
        $migrations=new Migrations($pdo,$root.'/database/migrations');$migrations->migrate('0059_menu_business_reconciliation_v4');
        $q=$pdo->prepare('INSERT INTO users(username,password_hash,display_name,role) VALUES(?,?,?,?)');
        $q->execute(['fixture-admin',password_hash(bin2hex(random_bytes(24)),PASSWORD_DEFAULT),'Synthetic runtime administrator','admin']);$uid=(int)$pdo->lastInsertId();
        $resRoot=$root.'/resources/default-content/v1';
        $seed=(new \Sokna\Local\Domain\Sellables\DefaultContentSeeder($pdo,new \Sokna\Local\Domain\Sellables\CategoryIconLibrary($resRoot.'/category-icons.json'),$resRoot,$tmp.'/data/guest-media'))->seed($uid);
        $migrations->migrate();
    }finally{if(is_resource($handle))fclose($handle);@unlink($configPath);}
    ck(($seed['seeded']??false)===true&&count($migrations->appliedVersions())===count(glob($root.'/database/migrations/*.sql')),'real Local catalog and complete migrated database');
    $sock=stream_socket_server('tcp://127.0.0.1:0',$err,$msg);if($sock===false)throw new RuntimeException('fixture port allocation');
    $port=(int)substr(strrchr(stream_socket_get_name($sock,false),':'),1);fclose($sock);
    $token=bin2hex(random_bytes(32));
    file_put_contents($tmp.'/data/secrets/runtime-health.token',$token);
    file_put_contents($tmp.'/data/runtime/runtime-config.json',json_encode(['contractVersion'=>1,'healthPort'=>$port]));
    $router=<<<'ROUTER'
<?php
header('Content-Type: application/json');
$token=trim(file_get_contents(__DIR__.'/data/secrets/runtime-health.token'));
if(!hash_equals('Bearer '.$token,$_SERVER['HTTP_AUTHORIZATION']??'')||($_SERVER['HTTP_X_SOKNA_RUNTIME_CONTRACT']??'')!=='1'){http_response_code(401);echo '{}';return;}
$path=parse_url($_SERVER['REQUEST_URI'],PHP_URL_PATH);
if($path==='/v1/health'){
 echo json_encode(['success'=>true,'contract_version'=>1,'runtime_version'=>'1.0.8','instance_id'=>'runtime-fixture-1234','status'=>'running','started_at'=>gmdate('c'),'last_seen_at'=>gmdate('c'),'capabilities'=>['web_push_transport_v1'],'scheduler'=>['healthy'=>true,'last_cycle_at'=>gmdate('c')],'supervised_components'=>[]]);return;
}
if($path!=='/v1/push/send'||$_SERVER['REQUEST_METHOD']!=='POST'){http_response_code(404);echo '{}';return;}
$d=json_decode(file_get_contents('php://input'),true);
$valid=is_array($d)&&strlen($d['vapid_public_key']??'')===87&&openssl_pkey_get_private($d['vapid_private_pem']??'')!==false
    &&($d['vapid_subject']??'')==='https://cafe.example.invalid'&&($d['ttl_seconds']??0)>0&&($d['budget_ms']??0)>=150
    &&is_string($d['notification']['body']??null)&&is_array($d['subscriptions']??null);
if(!$valid){http_response_code(422);echo '{}';return;}
$results=[];foreach($d['subscriptions'] as $s){
 $url=$s['endpoint_url']??'';$hash=hash('sha256',$url);
 if($hash!==($s['endpoint_hash']??'')){http_response_code(422);echo '{}';return;}
 $code=str_ends_with($url,'/gone')?410:(str_ends_with($url,'/retry')?503:201);
 $results[]=['endpoint_hash'=>$hash,'status_code'=>$code,'state'=>$code===410?'gone':($code===503?'transient':'accepted')];
}
file_put_contents(__DIR__.'/requests.jsonl',json_encode(['count'=>count($results),'key_hash'=>hash('sha256',$d['vapid_public_key']),'budget'=>$d['budget_ms']])."\n",FILE_APPEND|LOCK_EX);
echo json_encode(['results'=>$results]);
ROUTER;
    file_put_contents($tmp.'/router.php',$router);
    $proc=proc_open([PHP_BINARY,'-S','127.0.0.1:'.$port,$tmp.'/router.php'],[0=>['pipe','r'],1=>['file',$tmp.'/server.log','a'],2=>['file',$tmp.'/server.log','a']],$pipes,$tmp);
    if(!is_resource($proc))throw new RuntimeException('fixture server start');fclose($pipes[0]);
    $config=Config::fromArray(['public'=>['base_url'=>'https://cafe.example.invalid'],'app'=>['data_dir'=>$tmp.'/data']]);
    $svc=new NotificationService($pdo,$config);$admin=['id'=>$uid,'role'=>'admin'];$operator=['id'=>$uid,'role'=>'operator'];
    for($i=0;$i<30;$i++){if(($svc->pushSenderStatus($admin)['runtime']['push_capable']??false)===true)break;usleep(100000);}
    ck(($svc->pushSenderStatus($admin)['runtime']['push_capable']??false)===true,'actual PHP health probe over authenticated loopback');
    ck(rejects(fn()=>$svc->initializePushSender($operator),'forbidden'),'non-admin cannot provision');
    $svc->savePreferences(['in_app_enabled'=>1,'push_enabled'=>1,'push_operations_enabled'=>1,'push_management_enabled'=>1],$admin);
    $receiver=VapidKeyPair::generate();$auth=rtrim(strtr(base64_encode(random_bytes(16)),'+/','-_'),'=');
    $sub=fn(string $suffix)=>['endpoint'=>'https://fcm.googleapis.com/fcm/send/'.$suffix,'keys'=>['p256dh'=>$receiver['public_key'],'auth'=>$auth]];
    ck(rejects(fn()=>$svc->registerPush($sub('blocked'),$admin),'push_sender_not_configured'),'registration cannot race uninitialized sender');
    $status=$svc->initializePushSender($admin);
    $key=(string)scalar($pdo,"SELECT setting_value FROM settings WHERE setting_key='notifications.vapid_public_key'");
    $private=(string)scalar($pdo,"SELECT setting_value FROM settings WHERE setting_key='notifications.vapid_private_pem'");
    ck(($status['delivery_ready']??false)===true&&($status['delivery_verified']??true)===false&&VapidKeyPair::validKeyPair($key,$private),'one persisted valid pair, transport capable, phone not claimed');
    ck(!str_contains(json_encode($status),$private)&&!str_contains(json_encode($svc->remotePushConfig()),'PRIVATE KEY'),'private key excluded from status and signed Public model');
    $svc->initializePushSender($admin);
    ck(hash_equals($key,(string)scalar($pdo,"SELECT setting_value FROM settings WHERE setting_key='notifications.vapid_public_key'"))&&(int)scalar($pdo,"SELECT COUNT(*) FROM audit_log WHERE action='notification.push_sender_initialized'")===1,'repeat admin action never rotates or duplicates audit');
    ck((int)scalar($pdo,"SELECT COUNT(*) FROM public_projection_outbox WHERE event_type='notification.push_sender_initialized'")===1,'Public projection invalidated transactionally');
    foreach(['accepted','gone','retry'] as $s)$svc->registerPush($sub($s),$admin);
    ck($svc->queueForUser($uid,'qa.runtime.push','اعلان تست',"متن\nآزمایشی",'',['notification_category'=>'management'],100,300)===2,'queue exactly one inbox and one Push intent');
    ck($svc->queueForUser($uid,'qa.runtime.push','اعلان تست','متن','',['notification_category'=>'management'],100,300)===0,'idempotent queue');
    $svc->processPending(10,(int)(microtime(true)*1000)+8000);
    $id=(int)scalar($pdo,"SELECT id FROM notification_outbox WHERE event_key='qa.runtime.push' AND channel='web_push'");
    $states=$pdo->query("SELECT state,COUNT(*) n FROM notification_push_deliveries WHERE outbox_id=".$id." GROUP BY state")->fetchAll(PDO::FETCH_KEY_PAIR);
    ck((int)($states['accepted']??0)===1&&(int)($states['gone']??0)===1&&(int)($states['transient']??0)===1,'per-device accepted, gone, retry receipts preserved');
    ck((int)scalar($pdo,"SELECT COUNT(*) FROM notification_inbox WHERE user_id=?",[$uid])===1,'single inbox delivery');
    ck((string)scalar($pdo,'SELECT state FROM notification_outbox WHERE id=?',[$id])==='pending','transient endpoint remains retryable');
    ck((int)scalar($pdo,'SELECT COUNT(*) FROM notification_push_endpoint_owners WHERE endpoint_hash=?',[hash('sha256',$sub('gone')['endpoint'])])===0,'410 removes only exact owned endpoint');
    $pdo->prepare("UPDATE notification_outbox SET next_attempt_at=UTC_TIMESTAMP() WHERE id=?")->execute([$id]);
    $svc->processPending(10,(int)(microtime(true)*1000)+8000);
    $receipts=array_map(fn($line)=>json_decode($line,true),file($tmp.'/requests.jsonl',FILE_IGNORE_NEW_LINES|FILE_SKIP_EMPTY_LINES));
    ck(count($receipts)===2&&$receipts[0]['count']===3&&$receipts[1]['count']===1,'retry sends only outstanding endpoint, not previously accepted or gone');
    ck($receipts[0]['key_hash']===hash('sha256',$key),'actual loopback payload carried exact persisted public identity');
    $svc->savePreferences(['push_enabled'=>0],$admin);
    $pdo->prepare("UPDATE notification_outbox SET next_attempt_at=UTC_TIMESTAMP() WHERE id=?")->execute([$id]);
    $svc->processPending(10,(int)(microtime(true)*1000)+8000);
    ck(count(file($tmp.'/requests.jsonl',FILE_IGNORE_NEW_LINES|FILE_SKIP_EMPTY_LINES))===2,'opt-out prevents retry transmission');
    ck((string)scalar($pdo,'SELECT state FROM notification_outbox WHERE id=?',[$id])==='skipped','opt-out terminates pending intent');
    // Switch the disposable database to a historical-only keypair with no current owners.
    $pdo->exec('DELETE FROM notification_push_endpoint_owners');
    $pdo->exec("DELETE FROM settings WHERE setting_key IN ('notifications.vapid_public_key','notifications.vapid_private_pem','notifications.vapid_subject')");
    $q=$pdo->prepare('INSERT INTO settings(setting_key,setting_value) VALUES(?,?)');
    $q->execute(['push.vapid_public_key',$key]);$q->execute(['push.vapid_private_pem',$private]);$q->execute(['push.vapid_subject','https://cafe.example.invalid']);
    $svc->savePreferences(['push_enabled'=>1],$admin);
    ck(($svc->pushSenderStatus($admin)['legacy_credentials_reused']??false)===true,'valid historical sender recoverable without generating key');
    $svc->registerPush($sub('legacy-adoption'),$admin);
    ck(hash_equals($key,(string)scalar($pdo,"SELECT setting_value FROM settings WHERE setting_key='notifications.vapid_public_key'")),'first current owner binds the same historical public key');
    ck(($svc->pushSenderStatus($admin)['legacy_credentials_reused']??false)===true,'historical sender remains available after registration');
    echo 'PASS actual migrated MariaDB worker + authenticated loopback synthetic provider receipts; REAL_DEVICE_NOT_TESTED'.PHP_EOL;
}finally{if(is_resource($proc)){proc_terminate($proc);proc_close($proc);}if($created)$adminDb->exec('DROP DATABASE '.$db);rmTree($tmp);}
