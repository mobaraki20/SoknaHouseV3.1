<?php
declare(strict_types=1);
require dirname(__DIR__,2).'/apps/local/src/Domain/Notifications/NotificationException.php';
require dirname(__DIR__,2).'/apps/local/src/Domain/Notifications/NotificationService.php';
use Sokna\Local\Domain\Notifications\NotificationService;
use Sokna\Local\Domain\Notifications\NotificationException;
function check(bool $ok,string $label):void{if(!$ok)throw new RuntimeException('FAIL '.$label);echo 'PASS '.$label.PHP_EOL;}
$ec=openssl_pkey_new(['private_key_type'=>OPENSSL_KEYTYPE_EC,'curve_name'=>'prime256v1']);$d=openssl_pkey_get_details($ec);
$key=rtrim(strtr(base64_encode("\x04".str_pad($d['ec']['x'],32,"\0",STR_PAD_LEFT).str_pad($d['ec']['y'],32,"\0",STR_PAD_LEFT)),'+/','-_'),'=');
check(NotificationService::validVapidPublicKey($key),'actual generated P-256 public key accepted');
check(!NotificationService::validVapidPublicKey('BA'.str_repeat('A',85)),'invalid curve point rejected');
check(!NotificationService::validVapidPublicKey('not-a-key'),'invalid key rejected');
foreach(['http://bridge.example.com/send','https://127.0.0.1/send','https://bridge.example.com/send?secret=x','https://user@bridge.example.com/send','https://bridge.example.com:8443/send','https://localhost/send','https://host.local/send'] as $url)check(!NotificationService::validPushSenderUrl($url),'invalid bridge URL rejected');
check(NotificationService::validPushSenderUrl('https://bridge.example.com/send'),'HTTPS sender URL accepted');
if(getenv('GITHUB_ACTIONS')!=='true'||getenv('SOKNA_SENDER_FIXTURE')!=='YES')throw new RuntimeException('Disposable CI only');
$pdo=new PDO('mysql:host=127.0.0.1;port=3306;dbname=sender_fixture;charset=utf8mb4','root','fixture-db-only',[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$pdo->exec('CREATE TEMPORARY TABLE settings(setting_key VARCHAR(190) PRIMARY KEY,setting_value TEXT NOT NULL) ENGINE=InnoDB');
$pdo->exec('CREATE TEMPORARY TABLE notification_push_endpoint_owners(endpoint_hash CHAR(64) PRIMARY KEY) ENGINE=InnoDB');
$pdo->exec('CREATE TEMPORARY TABLE audit_log(actor_user_id INT,action VARCHAR(100),entity_type VARCHAR(100),entity_id VARCHAR(100),details_json TEXT) ENGINE=InnoDB');
$pdo->exec('CREATE TEMPORARY TABLE public_projection_outbox(event_type VARCHAR(100),aggregate_type VARCHAR(100),aggregate_id VARCHAR(100),model_keys VARCHAR(100)) ENGINE=InnoDB');
$s=new NotificationService($pdo);$admin=['id'=>1,'role'=>'admin'];$operator=['id'=>2,'role'=>'operator'];
$input=['bridge_url'=>'https://bridge.example.com/send','vapid_public_key'=>$key,'bridge_token'=>str_repeat('z',40),'confirm_trusted_sender'=>true];
function rejected(callable $fn):bool{try{$fn();return false;}catch(NotificationException){return true;}}
check(rejected(fn()=>$s->pushSenderStatus($operator))&&rejected(fn()=>$s->initializePushSender($input,$operator)),'non-admin denied');
check($s->pushSenderStatus($admin)['initial_setup_allowed']===true,'initial configuration absent');
check(rejected(fn()=>$s->initializePushSender(array_replace($input,['confirm_trusted_sender'=>false]),$admin)),'explicit trusted sender confirmation required');
check((int)$pdo->query('SELECT COUNT(*) FROM settings')->fetchColumn()===0,'invalid request creates no settings');
$pdo->exec("INSERT INTO notification_push_endpoint_owners VALUES ('".str_repeat('a',64)."')");
check(rejected(fn()=>$s->initializePushSender($input,$admin)),'existing subscriptions protected');
check((int)$pdo->query('SELECT COUNT(*) FROM settings')->fetchColumn()===0,'existing device rejection rolls back empty rows');
$pdo->exec('DELETE FROM notification_push_endpoint_owners');
$r=$s->initializePushSender($input,$admin);
check($r['configuration_present']===true&&$r['initial_setup_allowed']===false&&$r['delivery_verified']===false,'configuration saved without claiming phone delivery');
check(!str_contains(json_encode($r),$input['bridge_token'])&&!str_contains(json_encode($r),$input['bridge_url']),'response redacts private sender details');
check((int)$pdo->query('SELECT COUNT(*) FROM settings')->fetchColumn()===3,'exact three existing settings saved');
check((int)$pdo->query('SELECT COUNT(*) FROM audit_log')->fetchColumn()===1&&(int)$pdo->query('SELECT COUNT(*) FROM public_projection_outbox')->fetchColumn()===1,'audit and notification projection invalidation atomic');
check(rejected(fn()=>$s->initializePushSender($input,$admin)),'reconfiguration fails closed');
check((int)$pdo->query('SELECT COUNT(*) FROM audit_log')->fetchColumn()===1,'no duplicate audit');

require dirname(__DIR__,2).'/apps/local/src/Core/Observability.php';
$obs=new \Sokna\Local\Core\Observability(sys_get_temp_dir());
foreach(['bridge_token','push_bridge_token','notifications.push_bridge_token','bridge_url','push_bridge_url','notifications.push_bridge_url'] as $name){
    check($obs->redact([$name=>'private-fixture-value'])[$name]==='[REDACTED]','sender diagnostic field redacted: '.$name);
}
