<?php
declare(strict_types=1);

require dirname(__DIR__,2).'/apps/local/src/Core/IdentityRepository.php';
require dirname(__DIR__,2).'/apps/local/src/Core/Capabilities.php';

$namespace='Sokna'.chr(92).'Local'.chr(92).'Core'.chr(92);
class_alias($namespace.'IdentityRepository','LocalIdentityRepository');
class_alias($namespace.'Capabilities','LocalCapabilities');

function check(bool $condition,string $label): void
{
    if(!$condition) throw new RuntimeException('FAIL '.$label);
    echo 'PASS '.$label.PHP_EOL;
}

$repository=new class implements LocalIdentityRepository {
    public array $capabilities=[];
    public function findActiveById(int $userId): ?array { return null; }
    public function findActiveByUsername(string $username): ?array { return null; }
    public function capabilitiesForUser(int $userId): array { return $this->capabilities; }
    public function preparationAreasForUser(int $userId): array { return []; }
};
$capabilities=new LocalCapabilities($repository);
$staff=['id'=>17,'role'=>'operator'];
check(in_array('remote_notifications',LocalCapabilities::DEFINITIONS,true),'remote notification capability is registered');
$repository->capabilities=['remote_access'];
check(!$capabilities->has('remote_notifications',$staff),'remote notification is denied until explicitly granted');
$repository->capabilities=['remote_access','remote_notifications'];
check($capabilities->has('remote_access',$staff)&&$capabilities->has('remote_notifications',$staff),'staff can hold both explicit remote capabilities');
$repository->capabilities=[];
check($capabilities->has('remote_notifications',['id'=>1,'role'=>'admin']),'admin retains existing full capability behavior');

$root=dirname(__DIR__,2);
$read=static fn(string $path): string => (string)file_get_contents($root.'/'.$path);
$adapter=$read('apps/local/src/Relay/NotificationPushRealtimeAdapter.php');
$admin=$read('apps/local/src/Domain/Admin/AdminControlService.php');
$ui=$read('apps/local/public/assets/admin-workspace.js');
$contract=json_decode($read('apps/local/resources/NOTIFICATION_EXPERIENCE_V1.json'),true,512,JSON_THROW_ON_ERROR);
$remoteAccessCheck=<<<'CODE'
$this->capabilities->has('remote_access',$user)
CODE;
$remoteNotificationsCheck=<<<'CODE'
$this->capabilities->has('remote_notifications',$user)
CODE;
check(str_contains($adapter,$remoteAccessCheck)&&str_contains($adapter,$remoteNotificationsCheck),'remote Push adapter requires both capabilities');
$guard=strpos($admin,'remote_notifications_requires_remote_access');
$transaction=strpos($admin,'$this->pdo->beginTransaction()',$guard===false?0:$guard);
check($guard!==false&&$transaction!==false&&$guard<$transaction,'server rejects notification capability without remote access before mutation');
check(str_contains($ui,"remote_notifications:'دریافت اعلان روی گوشی'")&&str_contains($ui,"['دسترسی اینترنتی',['remote_access','remote_notifications']]"),'team editor exposes the explicit phone notification permission');
check(($contract['permission']['remote_subscription_capabilities']??[])===['remote_access','remote_notifications'],'notification contract documents the two required capabilities');

require $root.'/apps/local/src/Core/Observability.php';
$observability=new \Sokna\Local\Core\Observability(sys_get_temp_dir());
foreach(['bridge_token','push_bridge_token','notifications.push_bridge_token','bridge_url','push_bridge_url','notifications.push_bridge_url','private_pem','vapid_private_pem','push.vapid_private_pem','notifications.vapid_private_pem'] as $sensitiveKey){
    $redacted=$observability->redact([$sensitiveKey=>'private-fixture-value']);
    check(($redacted[$sensitiveKey]??null)==='[REDACTED]','diagnostics redact '.$sensitiveKey);
}
$nestedRedacted=$observability->redact(['notifications'=>['push_bridge_url'=>'https://bridge.example.invalid/send','push_bridge_token'=>'private-fixture-value'],'push'=>['vapid_private_pem'=>'private-fixture-pem']]);
check($nestedRedacted['notifications']['push_bridge_url']==='[REDACTED]'&&$nestedRedacted['notifications']['push_bridge_token']==='[REDACTED]'&&$nestedRedacted['push']['vapid_private_pem']==='[REDACTED]','nested sender configuration and legacy VAPID private key are redacted');
$notificationService=$read('apps/local/src/Domain/Notifications/NotificationService.php');
$runtimeClient=$read('apps/local/src/Runtime/RuntimePushClient.php');
check(str_contains($runtimeClient,"'follow_location' => 0")&&str_contains($runtimeClient,"'max_redirects' => 0"),'notification bearer token is not forwarded across HTTP redirects');
check(!str_contains($notificationService,"setting('notifications.push_bridge_url')"),'notification delivery no longer depends on a hosted Bridge');
require $root.'/apps/local/src/Domain/Notifications/VapidKeyPair.php';
require $root.'/apps/local/src/Domain/Notifications/NotificationException.php';
require $root.'/apps/local/src/Runtime/RuntimePushClient.php';


require $root.'/apps/local/src/Domain/System/CatalogPushReadOnlyAudit.php';
check(in_array('sqlite',PDO::getAvailableDrivers(),true),'SQLite PDO is available for read-only legacy sender audit');
$legacyDb=new PDO('sqlite::memory:');
$legacyDb->setAttribute(PDO::ATTR_ERRMODE,PDO::ERRMODE_EXCEPTION);
foreach([
    'CREATE TABLE settings(setting_key TEXT PRIMARY KEY,setting_value TEXT)',
    'CREATE TABLE item_variant_families(id INTEGER,family_key TEXT,active INTEGER,category_id INTEGER)',
    'CREATE TABLE categories(id INTEGER,category_key TEXT)',
    'CREATE TABLE item_variant_members(family_id INTEGER,item_id INTEGER,label TEXT,sort_order INTEGER)',
    'CREATE TABLE items(id INTEGER,item_code TEXT,lifecycle_status TEXT,available INTEGER,guest_visible INTEGER,price INTEGER,category_id INTEGER)',
    'CREATE TABLE menu_items(item_id INTEGER,menu_id INTEGER)',
    'CREATE TABLE notification_push_subscriptions(active INTEGER)',
    'CREATE TABLE notification_preferences(push_enabled INTEGER)',
    'CREATE TABLE push_subscriptions(active INTEGER)',
    'CREATE TABLE push_event_queue(id INTEGER)',
    'CREATE TABLE push_event_deliveries(id INTEGER)'
] as $sql)$legacyDb->exec($sql);
$legacyDb->exec("INSERT INTO settings(setting_key,setting_value) VALUES
    ('push.vapid_public_key','public-fixture-value'),
    ('push.vapid_private_pem','private-fixture-value'),
    ('push.vapid_subject','mailto:legacy@example.invalid')");
$legacyDb->exec('INSERT INTO push_subscriptions(active) VALUES(1),(0)');
$legacyAudit=(new \Sokna\Local\Domain\System\CatalogPushReadOnlyAudit($legacyDb))->inspect();
$legacy=$legacyAudit['push']['legacy_direct_sender']??[];
check(($legacyAudit['push']['status']??'')==='checked','legacy sender read-only audit completes');
check(($legacy['vapid_pair_complete']??false)===true&&($legacy['vapid_subject_present']??false)===true,'legacy VAPID pair presence is detected without exporting values');
check(($legacy['subscription_table_present']??false)===true&&($legacy['subscription_count']??null)===2&&($legacy['active_subscriptions']??null)===1,'legacy device subscription counts are detected');
check(($legacy['event_queue_table_present']??false)===true&&($legacy['delivery_table_present']??false)===true,'legacy queue and delivery tables are detected');
check(($legacyAudit['push']['configuration_present']??true)===false,'invalid legacy VAPID data is not misclassified as sender readiness');
$legacyJson=json_encode($legacyAudit,JSON_THROW_ON_ERROR);
check(!str_contains($legacyJson,'public-fixture-value')&&!str_contains($legacyJson,'private-fixture-value')&&!str_contains($legacyJson,'legacy@example.invalid'),'legacy VAPID values are never exported');
$legacyDb->exec('DROP TABLE push_subscriptions');
$missingTableAudit=(new \Sokna\Local\Domain\System\CatalogPushReadOnlyAudit($legacyDb))->inspect();
check(($missingTableAudit['push']['status']??'')==='checked'&&($missingTableAudit['push']['legacy_direct_sender']['subscription_table_present']??true)===false,'missing legacy table is reported without failing support audit');

$pair=\Sokna\Local\Domain\Notifications\VapidKeyPair::generate();
check(\Sokna\Local\Domain\Notifications\VapidKeyPair::validKeyPair($pair['public_key'],$pair['private_pem']),'valid P-256 VAPID credentials');
$other=\Sokna\Local\Domain\Notifications\VapidKeyPair::generate();
check(!\Sokna\Local\Domain\Notifications\VapidKeyPair::validKeyPair($pair['public_key'],$other['private_pem']),'mismatched key pair rejected');
$set=$legacyDb->prepare('UPDATE settings SET setting_value=? WHERE setting_key=?');
$set->execute([$pair['public_key'],'push.vapid_public_key']);$set->execute([$pair['private_pem'],'push.vapid_private_pem']);
$validAudit=(new \Sokna\Local\Domain\System\CatalogPushReadOnlyAudit($legacyDb))->inspect();
check(($validAudit['push']['configuration_present']??false)===true,'valid legacy key pair may be reused without external Bridge');
check(!str_contains(json_encode($validAudit,JSON_THROW_ON_ERROR),'BEGIN PRIVATE KEY'),'valid private key never exported');
$temp=sys_get_temp_dir().DIRECTORY_SEPARATOR.'sokna-push-'.bin2hex(random_bytes(6));
mkdir($temp.'/runtime',0700,true);mkdir($temp.'/secrets',0700,true);
try{
  file_put_contents($temp.'/runtime/runtime-config.json','{"contractVersion":1,"healthPort":17621}');
  $token=bin2hex(random_bytes(32));file_put_contents($temp.'/secrets/runtime-health.token',$token);
  $called=false;
  $client=new \Sokna\Local\Runtime\RuntimePushClient($temp,function($url,$headers,$body,$timeout)use(&$called,$token){
    $called=true;check($url==='http://127.0.0.1:17621/v1/push/send','fixed loopback endpoint');
    check(($headers['Authorization']??'')==='Bearer '.$token&&($headers['X-Sokna-Runtime-Contract']??'')==='1','existing machine-bound auth');
    check($timeout<=3000&&json_decode($body,true)['budget_ms']===1500,'bounded JSON batch');
    return ['status'=>200,'body'=>'{"results":[]}'];
  });
  check($client->send(['budget_ms'=>1500],2000)==='{"results":[]}'&&$called,'Runtime client returns receipt unchanged');
  foreach([302,401,404,503] as $http){
    $failure=new \Sokna\Local\Runtime\RuntimePushClient($temp,fn()=>['status'=>$http,'body'=>'{}']);
    try{$failure->send(['budget_ms'=>1500]);throw new RuntimeException('unexpected HTTP success');}
    catch(\Sokna\Local\Domain\Notifications\NotificationException){check(true,'reject Runtime HTTP '.$http);}
  }
}finally{@unlink($temp.'/runtime/runtime-config.json');@unlink($temp.'/secrets/runtime-health.token');@rmdir($temp.'/runtime');@rmdir($temp.'/secrets');@rmdir($temp);}
echo 'PASS all local notification Push permission regressions'.PHP_EOL;
