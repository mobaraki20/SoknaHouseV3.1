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
foreach(['bridge_token','push_bridge_token','notifications.push_bridge_token','bridge_url','push_bridge_url','notifications.push_bridge_url'] as $sensitiveKey){
    $redacted=$observability->redact([$sensitiveKey=>'private-fixture-value']);
    check(($redacted[$sensitiveKey]??null)==='[REDACTED]','diagnostics redact '.$sensitiveKey);
}
$nestedRedacted=$observability->redact(['notifications'=>['push_bridge_url'=>'https://bridge.example.invalid/send','push_bridge_token'=>'private-fixture-value']]);
check($nestedRedacted['notifications']['push_bridge_url']==='[REDACTED]'&&$nestedRedacted['notifications']['push_bridge_token']==='[REDACTED]','nested sender configuration is redacted');
$notificationService=$read('apps/local/src/Domain/Notifications/NotificationService.php');
check(str_contains($notificationService,"'follow_location'=>0,'max_redirects'=>0"),'notification bearer token is not forwarded across HTTP redirects');

echo 'PASS all local notification Push permission regressions'.PHP_EOL;
