<?php
declare(strict_types=1);

use Sokna\Local\Core\Config;
use Sokna\Local\Domain\Notifications\NotificationException;
use Sokna\Local\Domain\Notifications\NotificationService;
use Sokna\Local\Domain\Notifications\WebPushSender;

$root=dirname(__DIR__,2);
require $root.'/apps/local/src/Core/Config.php';
require $root.'/apps/local/src/Domain/Notifications/NotificationException.php';
require $root.'/apps/local/src/Domain/Notifications/WebPushSender.php';
require $root.'/apps/local/src/Domain/Notifications/NotificationService.php';

function check(bool $condition,string $label): void
{
    if(!$condition)throw new RuntimeException('FAIL '.$label);
    echo 'PASS '.$label.PHP_EOL;
}
function rawPointFromPrivate(string $pem): string
{
    $key=openssl_pkey_get_private($pem);if($key===false)throw new RuntimeException('fixture private key invalid');
    $d=openssl_pkey_get_details($key);return "\x04".str_pad($d['ec']['x'],32,"\x00",STR_PAD_LEFT).str_pad($d['ec']['y'],32,"\x00",STR_PAD_LEFT);
}
function publicPemFromPoint(string $point): string
{
    $prefix=hex2bin('3059301306072a8648ce3d020106082a8648ce3d030107034200');
    return "-----BEGIN PUBLIC KEY-----\n".chunk_split(base64_encode($prefix.$point),64,"\n")."-----END PUBLIC KEY-----\n";
}
function hkdfExpandTest(string $prk,string $info,int $length): string
{
    $out='';$block='';
    for($i=1;strlen($out)<$length;$i++){$block=hash_hmac('sha256',$block.$info.chr($i),$prk,true);$out.=$block;}
    return substr($out,0,$length);
}
function derLengthTest(int $n): string
{
    if($n<128)return chr($n);
    $bytes='';while($n>0){$bytes=chr($n&255).$bytes;$n>>=8;}
    return chr(0x80|strlen($bytes)).$bytes;
}
function derIntegerTest(string $raw): string
{
    $raw=ltrim($raw,"\x00");if($raw==='' )$raw="\x00";
    if((ord($raw[0])&0x80)!==0)$raw="\x00".$raw;
    return "\x02".derLengthTest(strlen($raw)).$raw;
}
function joseToDerTest(string $signature): string
{
    if(strlen($signature)!==64)throw new RuntimeException('JOSE signature length invalid');
    $body=derIntegerTest(substr($signature,0,32)).derIntegerTest(substr($signature,32,32));
    return "\x30".derLengthTest(strlen($body)).$body;
}
function testDb(): PDO
{
    $pdo=new PDO('sqlite::memory:');$pdo->setAttribute(PDO::ATTR_ERRMODE,PDO::ERRMODE_EXCEPTION);
    foreach([
        'CREATE TABLE settings(setting_key TEXT PRIMARY KEY,setting_value TEXT NOT NULL)',
        'CREATE TABLE notification_push_endpoint_owners(endpoint_hash TEXT PRIMARY KEY,user_id INTEGER,endpoint_url TEXT,generation TEXT)',
        'CREATE TABLE notification_push_subscriptions(id INTEGER PRIMARY KEY AUTOINCREMENT,user_id INTEGER,active INTEGER)',
        'CREATE TABLE notification_outbox(id INTEGER PRIMARY KEY AUTOINCREMENT,channel TEXT,state TEXT,next_attempt_at TEXT,ttl_expires_at TEXT,last_error TEXT)',
        'CREATE TABLE audit_log(id INTEGER PRIMARY KEY AUTOINCREMENT,actor_user_id INTEGER,action TEXT,entity_type TEXT,entity_id TEXT,details_json TEXT)',
        'CREATE TABLE public_projection_outbox(sequence_id INTEGER PRIMARY KEY AUTOINCREMENT,event_type TEXT,aggregate_type TEXT,aggregate_id TEXT,model_keys TEXT)'
    ] as $sql)$pdo->exec($sql);
    $binding=hash('sha256',"sokna-push-binding-v1\nhttps://soknaspace.ir");
    $bind=$pdo->prepare('INSERT INTO settings(setting_key,setting_value) VALUES(?,?)');
    $bind->execute(['notifications.push_public_binding_sha256',$binding]);
    return $pdo;
}
function setting(PDO $pdo,string $key,string $value): void
{
    $q=$pdo->prepare('INSERT INTO settings(setting_key,setting_value) VALUES(?,?)');$q->execute([$key,$value]);
}

$vapid=WebPushSender::generateKeyPair();
$vapid['subject']='https://soknaspace.ir/';
check(WebPushSender::validKeyPair($vapid['public_key'],$vapid['private_pem']),'P-256 VAPID keypair derives the published public key');
check(!WebPushSender::validKeyPair($vapid['public_key'],WebPushSender::generateKeyPair()['private_pem']),'mismatched VAPID public/private keys are rejected');

$receiver=WebPushSender::generateKeyPair();
$authSecret=random_bytes(16);
$subscription=[
    'endpoint_url'=>'https://fcm.googleapis.com/fcm/send/fixture-endpoint',
    'p256dh_key'=>WebPushSender::b64urlEncode(rawPointFromPrivate($receiver['private_pem'])),
    'auth_secret'=>WebPushSender::b64urlEncode($authSecret),
];
$notification=['title'=>'سکنا','body'=>'آزمون رمزنگاری','url'=>'/notifications/','actions'=>[]];
$request=WebPushSender::buildRequest($subscription,$notification,$vapid,'fixture-idempotency-key',300,'high');
check(str_starts_with($request['endpoint'],'https://fcm.googleapis.com/'),'only an approved HTTPS browser Push provider endpoint is retained');
check(in_array('Content-Encoding: aes128gcm',$request['headers'],true),'RFC 8291 content encoding is selected');
check(in_array('Urgency: high',$request['headers'],true),'Push urgency is preserved');
$authorization='';
foreach($request['headers'] as $header)if(str_starts_with($header,'Authorization: '))$authorization=$header;
check(str_starts_with($authorization,'Authorization: vapid t='),'RFC 8292 VAPID authorization is produced');

preg_match('/Authorization: vapid t=([^,]+), k=([A-Za-z0-9_-]+)/',$authorization,$jwtMatch);
$jwtParts=explode('.',$jwtMatch[1]??'');
check(count($jwtParts)===3,'VAPID JWT has three segments');
$jwtHeader=json_decode(WebPushSender::b64urlDecode($jwtParts[0]),true,16,JSON_THROW_ON_ERROR);
$jwtPayload=json_decode(WebPushSender::b64urlDecode($jwtParts[1]),true,16,JSON_THROW_ON_ERROR);
check(($jwtHeader['alg']??'')==='ES256'&&($jwtPayload['aud']??'')==='https://fcm.googleapis.com'&&($jwtPayload['sub']??'')==='https://soknaspace.ir/','VAPID JWT contains the expected algorithm, endpoint audience and subject');
$vapidPublicPem=publicPemFromPoint(WebPushSender::b64urlDecode($vapid['public_key']));
$jwtInput=$jwtParts[0].'.'.$jwtParts[1];
$jwtDer=joseToDerTest(WebPushSender::b64urlDecode($jwtParts[2]));
check(openssl_verify($jwtInput,$jwtDer,$vapidPublicPem,OPENSSL_ALGO_SHA256)===1,'VAPID ES256 signature verifies against the published public key');

$body=$request['body'];
$salt=substr($body,0,16);$recordSize=unpack('N',substr($body,16,4))[1];$keyLength=ord($body[20]);
$serverPublic=substr($body,21,$keyLength);$cipherAndTag=substr($body,21+$keyLength);
$tag=substr($cipherAndTag,-16);$ciphertext=substr($cipherAndTag,0,-16);
$serverKey=openssl_pkey_get_public(publicPemFromPoint($serverPublic));
$receiverPrivate=openssl_pkey_get_private($receiver['private_pem']);
$shared=openssl_pkey_derive($serverKey,$receiverPrivate,32);
$prkKey=hash_hmac('sha256',$shared,$authSecret,true);
$ikm=hkdfExpandTest($prkKey,"WebPush: info\x00".rawPointFromPrivate($receiver['private_pem']).$serverPublic,32);
$prk=hash_hmac('sha256',$ikm,$salt,true);
$cek=hkdfExpandTest($prk,"Content-Encoding: aes128gcm\x00",16);
$nonce=hkdfExpandTest($prk,"Content-Encoding: nonce\x00",12);
$plain=openssl_decrypt($ciphertext,'aes-128-gcm',$cek,OPENSSL_RAW_DATA,$nonce,$tag,'');
check($recordSize===4096&&is_string($plain)&&str_ends_with($plain,"\x02"),'RFC 8291 encrypted record decrypts with the browser private key');
$decoded=json_decode(substr($plain,0,-1),true,32,JSON_THROW_ON_ERROR);
check(($decoded['notification']['title']??'')==='سکنا'&&($decoded['idempotency_key']??'')==='fixture-idempotency-key','decrypted Push payload preserves the notification contract');

$captured=null;
$accepted=WebPushSender::send($subscription,$notification,$vapid,'idempotent-1',300,'normal',1200,
    static function(array $request,int $timeout)use(&$captured):array{$captured=$request;return ['status_code'=>201,'transport_error'=>false];});
check(($accepted['state']??'')==='accepted'&&($accepted['status_code']??0)===201&&is_array($captured),'201 provider response is recorded as server accepted without exposing endpoint data');
$gone=WebPushSender::send($subscription,$notification,$vapid,'idempotent-2',300,'normal',1200,static fn()=>['status_code'=>410]);
check(($gone['state']??'')==='gone','410 provider response marks the endpoint as gone');
$retry=WebPushSender::send($subscription,$notification,$vapid,'idempotent-3',300,'normal',1200,static fn()=>['status_code'=>503]);
check(($retry['state']??'')==='transient','5xx provider response remains retryable');
$fatal=WebPushSender::send($subscription,$notification,$vapid,'idempotent-4',300,'normal',1200,static fn()=>['status_code'=>403]);
check(($fatal['state']??'')==='fatal'&&($fatal['error_code']??'')==='push_vapid_rejected','VAPID rejection is terminal and does not masquerade as success');
$called=false;
$invalid=WebPushSender::send(array_merge($subscription,['endpoint_url'=>'https://push.attacker.example/collect']),$notification,$vapid,'bad-endpoint',300,'normal',1200,
    static function()use(&$called):array{$called=true;return ['status_code'=>201];});
check(($invalid['state']??'')==='fatal'&&!$called,'unapproved Push endpoint is rejected before transport');
$http=$subscription;$http['endpoint_url']='http://fcm.googleapis.com/fcm/send/insecure';
$invalidHttp=WebPushSender::send($http,$notification,$vapid,'bad-http',300,'normal',1200,static fn()=>['status_code'=>201]);
check(($invalidHttp['state']??'')==='fatal','non-HTTPS Push endpoint is rejected');

$config=Config::fromArray(['public'=>['base_url'=>'https://soknaspace.ir']]);
$admin=['id'=>7,'role'=>'admin'];
$pdo=testDb();$service=new NotificationService($pdo,$config);
$before=$service->pushSenderStatus($admin);
check(($before['sender_configured']??true)===false&&($before['provisioning_allowed']??false)===true,'first-party sender can be provisioned only on a clean, paired installation');
$initialized=$service->initializePushSender($admin);
$public=(string)$pdo->query("SELECT setting_value FROM settings WHERE setting_key='notifications.vapid_public_key'")->fetchColumn();
$private=(string)$pdo->query("SELECT setting_value FROM settings WHERE setting_key='notifications.vapid_private_pem'")->fetchColumn();
check(($initialized['sender_configured']??false)===true&&($initialized['delivery_verified']??true)===false,'key initialization is not misreported as real phone delivery');
check(WebPushSender::validKeyPair($public,$private),'provisioned VAPID keypair is durably stored and internally consistent');
check((int)$pdo->query('SELECT COUNT(*) FROM audit_log')->fetchColumn()===1&&(int)$pdo->query('SELECT COUNT(*) FROM public_projection_outbox')->fetchColumn()===1,'provisioning is audited and invalidates the Public notification projection');
$again=$service->initializePushSender($admin);
$publicAgain=(string)$pdo->query("SELECT setting_value FROM settings WHERE setting_key='notifications.vapid_public_key'")->fetchColumn();
check(hash_equals($public,$publicAgain)&&($again['sender_configured']??false)===true&&(int)$pdo->query('SELECT COUNT(*) FROM audit_log')->fetchColumn()===1,'repeated initialization reuses the same pair and never rotates it');
check(!str_contains(json_encode($initialized,JSON_THROW_ON_ERROR),$private),'private VAPID key never appears in sender status');

$legacyPdo=testDb();$legacyPair=WebPushSender::generateKeyPair();
setting($legacyPdo,'push.vapid_public_key',$legacyPair['public_key']);
setting($legacyPdo,'push.vapid_private_pem',$legacyPair['private_pem']);
setting($legacyPdo,'push.vapid_subject','https://soknaspace.ir/');
$legacyStatus=(new NotificationService($legacyPdo,$config))->pushSenderStatus($admin);
check(($legacyStatus['sender_configured']??false)===true&&($legacyStatus['legacy_credentials_reused']??false)===true,'valid historical VAPID pair is reused without replacement');
check((int)$legacyPdo->query("SELECT COUNT(*) FROM settings WHERE setting_key='notifications.vapid_private_pem'")->fetchColumn()===0,'historical private key is not duplicated or rotated during read-only status');

$incompletePdo=testDb();setting($incompletePdo,'notifications.vapid_public_key',$vapid['public_key']);
$incompleteService=new NotificationService($incompletePdo,$config);
$incomplete=$incompleteService->pushSenderStatus($admin);
check(($incomplete['provisioning_allowed']??true)===false&&($incomplete['reason']??'')==='incomplete_key_material_requires_review','incomplete historical key material blocks automatic rotation');
$blocked=false;try{$incompleteService->initializePushSender($admin);}catch(NotificationException $e){$blocked=$e->errorCode==='incomplete_key_material_requires_review';}
check($blocked&&(int)$incompletePdo->query("SELECT COUNT(*) FROM settings WHERE setting_key='notifications.vapid_private_pem'")->fetchColumn()===0,'incomplete key recovery fails closed without writing a replacement key');

$subscribedPdo=testDb();$subscribedPdo->exec('INSERT INTO notification_push_subscriptions(user_id,active) VALUES(5,1)');
$subscribedService=new NotificationService($subscribedPdo,$config);
$subscribed=$subscribedService->pushSenderStatus($admin);
check(($subscribed['provisioning_allowed']??true)===false&&($subscribed['reason']??'')==='existing_subscriptions_require_keypair_recovery','existing device subscriptions block new key generation');
$blocked=false;try{$subscribedService->initializePushSender($admin);}catch(NotificationException $e){$blocked=$e->errorCode==='existing_subscriptions_require_keypair_recovery';}
check($blocked&&(int)$subscribedPdo->query("SELECT COUNT(*) FROM settings WHERE setting_key='notifications.vapid_public_key'")->fetchColumn()===0,'existing subscriptions are preserved when credentials are missing');

$legacySubPdo=testDb();$legacySubPdo->exec('CREATE TABLE push_subscriptions(id INTEGER PRIMARY KEY,active INTEGER)');$legacySubPdo->exec('INSERT INTO push_subscriptions(active) VALUES(1)');
$legacySubService=new NotificationService($legacySubPdo,$config);
$legacySubStatus=$legacySubService->pushSenderStatus($admin);
check(($legacySubStatus['provisioning_allowed']??true)===false&&($legacySubStatus['legacy_subscription_rows']??0)===1,'legacy device rows are included in the no-rotation guard');

$denied=false;try{$service->pushSenderStatus(['id'=>8,'role'=>'operator']);}catch(NotificationException $e){$denied=$e->errorCode==='forbidden';}
check($denied,'only an administrator can inspect or initialize sender credentials');

echo 'PASS all first-party Web Push sender and provisioning regressions'.PHP_EOL;
