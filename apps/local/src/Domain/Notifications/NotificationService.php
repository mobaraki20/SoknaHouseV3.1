<?php
declare(strict_types=1);
namespace Sokna\Local\Domain\Notifications;
use Sokna\Local\Core\Config;
use Sokna\Local\Runtime\RuntimeHealthClient;
use Sokna\Local\Runtime\RuntimePushClient;
use PDO;use Throwable;
use Sokna\Local\UI\MoneyDisplay;
final class NotificationService
{
    private const PUSH_BINDING_KEY='notifications.push_public_binding_sha256';
    private const PUSH_REBIND_PENDING_KEY='notifications.push_public_rebind_pending_sha256';
    public function __construct(private readonly PDO $pdo,private readonly ?Config $config=null){}

    /** Use the committed configuration after origin rebind; do not mutate the request's original Config. */
    public function withConfig(Config $config): self { return new self($this->pdo,$config); }
    public function originRebindPending(): bool { return $this->setting(self::PUSH_REBIND_PENDING_KEY)!==''; }

    /** Canonical Local notification route with compatibility for historical persisted paths. */
    public static function normalizeTargetUrl(string $url): string
    {
        $url=trim($url);if($url==='')return '';
        // Protocol-relative URLs, backslashes (browser-normalized into slashes) and
        // control characters must never become clickable internal notification links.
        if(str_starts_with($url,'//')||str_contains($url,'\\')||preg_match('/[\x00-\x1f\x7f]/',$url))return '';
        if(!str_starts_with($url,'/'))return $url;
        if($url==='/preparation'||$url==='/staff/preparation')return '/waiter/';
        foreach(['/preparation/','/staff/preparation/'] as $legacy){
            if(str_starts_with($url,$legacy))return '/waiter/'.substr($url,strlen($legacy));
        }
        return $url;
    }

    /** Historical event URLs are based on the immutable document ID, never today's table number. */
    public static function historicalTargetUrl(string $eventKey,string $fallback): string
    {
        if(preg_match('/^settlement\.completed\.([1-9][0-9]{0,14})$/D',$eventKey,$m))
            return '/finance/?tab=receipts&invoice_id='.$m[1];
        return self::normalizeTargetUrl($fallback);
    }

    /** Link historical order events to an immutable order ID, never the current table. */
    public static function historicalOrderUrl(string $eventKey): string
    {
        if(preg_match('/^(?:guest_order\.new|preparation\.accounted)\.([1-9][0-9]{0,14})$/D',$eventKey,$m))
            return '/reports/?order_id='.$m[1].'#order-history';
        return '';
    }

    /** Bind legacy/current Push rows to the currently configured Public deployment before a rebind starts. */
    public function sealCurrentPushBinding(): array
    {
        $current=$this->currentPublicBindingFingerprint();if($current==='')throw new NotificationException('push_binding_unavailable','Public binding برای اعلان Push معتبر نیست.',409);
        $stored=$this->setting(self::PUSH_BINDING_KEY);if($stored===''){$this->setSetting(self::PUSH_BINDING_KEY,$current);$stored=$current;}
        return ['binding_fingerprint'=>$current,'stored_fingerprint'=>$stored,'binding_ready'=>hash_equals($stored,$current)&&$this->setting(self::PUSH_REBIND_PENDING_KEY)===''];
    }

    /** Suspend delivery before Local commits a new Public origin. Old-origin endpoints must never receive after the switch. */
    public function suspendPushForOriginRebind(string $targetBaseUrl): array
    {
        $target=$this->bindingFingerprint($targetBaseUrl);if($target==='')throw new NotificationException('push_binding_target_invalid','Public target binding برای Push معتبر نیست.',422);
        $this->setSetting(self::PUSH_REBIND_PENDING_KEY,$target);return ['suspended'=>true,'target_binding_fingerprint'=>$target];
    }

    public function cancelPushOriginRebind(string $targetBaseUrl): void
    {
        $target=$this->bindingFingerprint($targetBaseUrl);$pending=$this->setting(self::PUSH_REBIND_PENDING_KEY);if($target!==''&&$pending!==''&&hash_equals($pending,$target))$this->setSetting(self::PUSH_REBIND_PENDING_KEY,'');
    }
    /**
     * Called ONLY by PublicOriginRebindService after the target Public deployment
     * has confirmed its finalization. Browser registration is never authorized
     * to clear the rebind gate. Old-origin subscriptions are invalidated once.
     */
    public function completeVerifiedPushOriginRebind(string $targetBaseUrl): array
    {
        $target=$this->bindingFingerprint($targetBaseUrl);
        if($target==='')throw new NotificationException('push_binding_target_invalid','آدرس جدید Public برای Push معتبر نیست.',422);
        $binding=$this->pushBindingState();$current=(string)($binding['current']??'');
        if($current===''||!hash_equals($current,$target))
            throw new NotificationException('push_binding_target_mismatch','اتصال Local هنوز به آدرس تأییدشده Public تغییر نکرده است.',409);
        $pending=(string)($binding['pending']??'');
        if($pending===''){
            if(($binding['ready']??false)===true)return ['completed'=>false,'already_ready'=>true,'resubscribe_required'=>false];
            throw new NotificationException('push_binding_unverified','اتصال Push با Public فعلی سازگار نیست؛ مسیر انتقال باید بررسی شود.',409);
        }
        if(!hash_equals($pending,$target))
            throw new NotificationException('push_binding_transition_mismatch','انتقال Push مربوط به آدرس دیگری است.',409);
        $ownsTransaction=!$this->pdo->inTransaction();
        if($ownsTransaction)$this->pdo->beginTransaction();
        try{
            $this->pdo->exec('UPDATE notification_push_subscriptions SET active=0 WHERE active=1');
            $this->pdo->exec('DELETE FROM notification_push_endpoint_owners');
            $this->setSetting(self::PUSH_BINDING_KEY,$target);
            $this->setSetting(self::PUSH_REBIND_PENDING_KEY,'');
            if($ownsTransaction)$this->pdo->commit();
        }catch(Throwable $e){if($ownsTransaction&&$this->pdo->inTransaction())$this->pdo->rollBack();throw $e;}
        return ['completed'=>true,'already_ready'=>false,'resubscribe_required'=>true];
    }
    public function snapshot(array $user): array
    {
        // A GET must not materialize defaults or enqueue Public invalidation.
        $uid=$this->uid($user);$q=$this->pdo->prepare('SELECT in_app_enabled,push_enabled,push_operations_enabled,push_management_enabled,updated_at FROM notification_preferences WHERE user_id=?');$q->execute([$uid]);$pref=$q->fetch(PDO::FETCH_ASSOC)?:['in_app_enabled'=>1,'push_enabled'=>0,'push_operations_enabled'=>1,'push_management_enabled'=>0,'updated_at'=>null];
        $q=$this->pdo->prepare('SELECT i.id,i.title,i.body,i.target_url,i.read_at,i.created_at,o.event_key FROM notification_inbox i LEFT JOIN notification_outbox o ON o.id=i.outbox_id WHERE i.user_id=? ORDER BY i.id DESC LIMIT 100');$q->execute([$uid]);$items=$q->fetchAll(PDO::FETCH_ASSOC)?:[];foreach($items as &$item){$item['target_url']=self::historicalTargetUrl((string)($item['event_key']??''),(string)($item['target_url']??''));$item['history_target_url']=self::historicalOrderUrl((string)($item['event_key']??''));unset($item['event_key']);}unset($item);
        $binding=$this->pushBindingState();$subscriptions=0;if(($binding['ready']??false)===true){$q=$this->pdo->prepare('SELECT COUNT(*) FROM notification_push_endpoint_owners WHERE user_id=?');$q->execute([$uid]);$subscriptions=(int)$q->fetchColumn();}
        $sender=$this->pushSenderCredentials();return ['preferences'=>$pref,'items'=>$items,'unread'=>count(array_filter($items,fn($r)=>empty($r['read_at']))),'push'=>['subscriptions'=>$subscriptions,'vapid_public_key'=>(string)($sender['public_key']??''),'sender_configured'=>$sender!==null,'bridge_configured'=>$sender!==null,'transport'=>'windows_runtime','binding_ready'=>(bool)($binding['ready']??false),'origin_rebind_pending'=>(bool)($binding['rebind_pending']??false)]];
    }
    public function savePreferences(array $input,array $user): array
    {
        $uid=$this->uid($user);
        $this->ensurePreference($uid);
        // Update only explicitly provided channels. Never clear another setting
        // when an older screen sends only one toggle, and avoid a read/write race.
        $updates=[];$values=[];
        foreach(['in_app_enabled','push_enabled','push_operations_enabled','push_management_enabled'] as $key){
            if(!array_key_exists($key,$input))continue;
            $updates[]=$key.'=?';
            $values[]=in_array($input[$key],[true,1,'1','true','on'],true)?1:0;
        }
        if($updates!==[]){
            $values[]=$uid;
            $this->pdo->prepare('UPDATE notification_preferences SET '.implode(',',$updates).' WHERE user_id=?')->execute($values);
        }
        return $this->snapshot($user)['preferences'];
    }
    public function registerPush(array $subscription,array $user): array
    {
        $uid=$this->uid($user);$endpoint=trim((string)($subscription['endpoint']??''));$keys=is_array($subscription['keys']??null)?$subscription['keys']:[];$p=trim((string)($keys['p256dh']??''));$a=trim((string)($keys['auth']??''));if($endpoint===''||!str_starts_with(strtolower($endpoint),'https://')||$p===''||$a==='')throw new NotificationException('invalid_subscription','اشتراک Push معتبر نیست.',422);if(strlen($endpoint)>3000||strlen($p)>255||strlen($a)>255)throw new NotificationException('invalid_subscription','اشتراک Push معتبر نیست.',422);$hash=hash('sha256',$endpoint);
        // Registering a browser endpoint is not consent to turn on account-wide
        // notifications. The account and at least one category must be enabled
        // explicitly before registration; an old/unsynchronised client is rejected.
        $this->ensurePreference($uid);
        $prefQ=$this->pdo->prepare('SELECT p.push_enabled,p.push_operations_enabled,p.push_management_enabled FROM notification_preferences p JOIN users u ON u.id=p.user_id AND u.active=1 WHERE p.user_id=?');
        $prefQ->execute([$uid]);
        $pref=$prefQ->fetch(PDO::FETCH_ASSOC)?:[];
        if((int)($pref['push_enabled']??0)!==1||(int)($pref['push_operations_enabled']??0)!==1&&(int)($pref['push_management_enabled']??0)!==1)
            throw new NotificationException('push_preferences_disabled','ابتدا ارسال اعلان حساب و حداقل یک دسته اعلان را فعال کنید.',409);
        $binding=$this->pushBindingState();$current=(string)($binding['current']??'');if($current==='')throw new NotificationException('push_binding_unavailable','Public binding برای اعلان Push معتبر نیست.',409);
        // A new device cannot cancel an ongoing Public-origin transfer or silently
        // rebind an old origin. Only the explicit, verified origin transition may
        // change the binding. RegisterPush may never clear the pending flag.
        if(($binding['rebind_pending']??false)===true)throw new NotificationException('push_origin_rebind_pending','انتقال آدرس Public هنوز کامل نشده است؛ پس از تکمیل، اعلان گوشی را دوباره فعال کنید.',409);
        if(($binding['ready']??false)!==true)throw new NotificationException('push_binding_mismatch','اتصال آدرس Public برای Push تأیید نشده است؛ ابتدا انتقال Public را کامل کنید.',409);
        $sender=$this->pushSenderCredentials();if($sender===null)throw new NotificationException('push_sender_not_configured','فرستنده معتبر اعلان هنوز آماده نشده است.',409);
        $ownsTransaction=!$this->pdo->inTransaction();if($ownsTransaction)$this->pdo->beginTransaction();
        try{
            // Persist the already-validated legacy public identity before creating its first current owner.
            // Never replace a different published key, including a concurrent registration.
            if(($sender['source']??'')==='legacy'){
                $this->pdo->prepare('INSERT INTO settings(setting_key,setting_value) VALUES(?,?) ON DUPLICATE KEY UPDATE setting_value=IF(setting_value=\'\',VALUES(setting_value),setting_value)')->execute(['notifications.vapid_public_key',$sender['public_key']]);
                if(!hash_equals(rtrim($this->setting('notifications.vapid_public_key'),'='),$sender['public_key']))throw new NotificationException('push_sender_identity_changed','هویت فرستنده اعلان تغییر کرده است.',409);
            }
            $this->pdo->prepare('INSERT INTO notification_push_endpoint_owners(endpoint_hash,user_id,endpoint_url,last_seen_at,generation) VALUES(?,?,?,UTC_TIMESTAMP(),?) ON DUPLICATE KEY UPDATE user_id=VALUES(user_id),endpoint_url=VALUES(endpoint_url),last_seen_at=UTC_TIMESTAMP(),generation=VALUES(generation)')->execute([$hash,$uid,$endpoint,bin2hex(random_bytes(16))]);
            $this->pdo->prepare('UPDATE notification_push_subscriptions SET active=0 WHERE endpoint_hash=? AND user_id<>? AND active=1')->execute([$hash,$uid]);
            $q=$this->pdo->prepare('INSERT INTO notification_push_subscriptions(user_id,endpoint_hash,endpoint_url,p256dh_key,auth_secret,active,last_seen_at) VALUES(?,?,?,?,?,1,UTC_TIMESTAMP()) ON DUPLICATE KEY UPDATE endpoint_url=VALUES(endpoint_url),p256dh_key=VALUES(p256dh_key),auth_secret=VALUES(auth_secret),active=1,last_seen_at=UTC_TIMESTAMP()');$q->execute([$uid,$hash,$endpoint,$p,$a]);
            // Never change account-wide preference as a side effect of device registration.
            if($ownsTransaction)$this->pdo->commit();
        }catch(Throwable $e){if($ownsTransaction&&$this->pdo->inTransaction())$this->pdo->rollBack();throw $e;}
        return ['registered'=>true,'endpoint_hash'=>$hash,'owner_user_id'=>$uid];
    }
    public function unregisterPush(string $endpoint,array $user): array{$uid=$this->uid($user);$hash=hash('sha256',trim($endpoint));$ownsTransaction=!$this->pdo->inTransaction();if($ownsTransaction)$this->pdo->beginTransaction();try{$ownerLock=$this->pdo->prepare('SELECT user_id FROM notification_push_endpoint_owners WHERE endpoint_hash=? FOR UPDATE');$ownerLock->execute([$hash]);$ownerLock->fetchColumn();$q=$this->pdo->prepare('UPDATE notification_push_subscriptions SET active=0 WHERE user_id=? AND endpoint_hash=?');$q->execute([$uid,$hash]);$removed=$q->rowCount();$owner=$this->pdo->prepare('DELETE FROM notification_push_endpoint_owners WHERE endpoint_hash=? AND user_id=?');$owner->execute([$hash,$uid]);if($ownsTransaction)$this->pdo->commit();return ['removed'=>$removed,'owner_removed'=>$owner->rowCount()];}catch(Throwable $e){if($ownsTransaction&&$this->pdo->inTransaction())$this->pdo->rollBack();throw $e;}}
    public function markRead(int $id,array $user): array{$uid=$this->uid($user);$q=$this->pdo->prepare('UPDATE notification_inbox SET read_at=COALESCE(read_at,UTC_TIMESTAMP()) WHERE id=? AND user_id=?');$q->execute([$id,$uid]);return ['updated'=>$q->rowCount()];}
    /** Count the currently active audience without queuing a notification. */
    public function composePreview(string $role,array $actor): array
    {
        if((string)($actor['role']??'')!=='admin')throw new NotificationException('forbidden','پیش‌نمایش گیرندگان فقط برای مدیر فعال است.',403);
        $ids=$this->composeRecipients($role);
        return ['role'=>$role,'recipients'=>count($ids)];
    }
    private function composeRecipients(string $role): array
    {
        if($role!==''&&!in_array($role,['admin','operator','waiter'],true))throw new NotificationException('invalid_role','گروه گیرنده معتبر نیست.',422);
        $sql='SELECT id FROM users WHERE active=1';$p=[];
        if($role!==''){$sql.=' AND role=?';$p[]=$role;}
        return $this->preparedColumn($sql.' ORDER BY id',$p);
    }
    public function compose(array $input,array $actor): array
    {
        if((string)($actor['role']??'')!=='admin')throw new NotificationException('forbidden','ارسال اعلان فقط برای مدیر فعال است.',403);
        $title=$this->text($input['title']??'',180);$body=$this->text($input['body']??'',600);$rawUrl=trim((string)($input['target_url']??''));$url=self::normalizeTargetUrl($rawUrl);if($rawUrl!==''&&($url===''||!str_starts_with($url,'/')))throw new NotificationException('invalid_url','لینک اعلان باید داخلی باشد.',422);
        $role=trim((string)($input['role']??''));if($role!==''&&!in_array($role,['admin','operator','waiter'],true))throw new NotificationException('invalid_role','گروه گیرنده معتبر نیست.',422);
        $uid=(int)$actor['id'];$action='notification.compose';$ownsTransaction=!$this->pdo->inTransaction();if($ownsTransaction)$this->pdo->beginTransaction();
        try{
            $receipt=\Sokna\Local\Core\ManualMutationReceipt::begin($this->pdo,$uid,$action,$input,[$title,$body,$url,$role]);
            if(($receipt['result']??null)!==null){if($ownsTransaction)$this->pdo->commit();return $receipt['result'];}
            $ids=$this->composeRecipients($role);
            $event=$receipt!==null?'manual.'.$receipt['key']:'manual.'.gmdate('YmdHis').'.'.bin2hex(random_bytes(4));
            $payload=['source'=>'manual','actor_user_id'=>$uid,'notification_category'=>'management'];if($url!=='')$payload['notification_actions']=[['action'=>'open','title'=>'مشاهده','url'=>$url]];
            $queued=0;foreach($ids as $recipient)$queued+=$this->queueForUser((int)$recipient,$event,$title,$body,$url,$payload);
            $result=['recipients'=>count($ids),'queued'=>$queued,'event_key'=>$event];\Sokna\Local\Core\ManualMutationReceipt::store($this->pdo,$uid,$action,$receipt,$result);
            if($ownsTransaction)$this->pdo->commit();return $result;
        }catch(Throwable $e){if($ownsTransaction&&$this->pdo->inTransaction())$this->pdo->rollBack();throw $e;}
    }
    public function syncRoleCondition(string $conditionKey,bool $active,string $title,string $body,string $url='',string $role='admin',array $payload=[]): array
    {
        $conditionKey=preg_replace('/[^a-z0-9_.-]+/i','.',trim($conditionKey))?:'condition';
        $event=substr('condition.'.$conditionKey,0,80);
        $title=$this->text($title,180);$body=$this->text($body,600);$url=self::normalizeTargetUrl($url);
        if($url!==''&&!str_starts_with($url,'/'))throw new NotificationException('invalid_url','لینک اعلان باید داخلی باشد.',422);
        $sql='SELECT id FROM users WHERE active=1';$params=[];
        if($role!==''&&!in_array($role,['admin','operator','waiter'],true))throw new NotificationException('invalid_role','گروه گیرنده معتبر نیست.',422);if($role!==''){$sql.=' AND role=?';$params[]=$role;}
        $ids=$this->preparedColumn($sql,$params);$created=0;$updated=0;$resolved=0;
        if(!isset($payload['notification_category']))$payload['notification_category']='management';
        $fingerprint=hash('sha256',$title."\n".$body."\n".$url."\n".json_encode($payload,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR));
        foreach($ids as $uid){
            $uid=(int)$uid;$this->ensurePreference($uid);
            $prefQ=$this->pdo->prepare('SELECT in_app_enabled,push_enabled,push_operations_enabled,push_management_enabled FROM notification_preferences WHERE user_id=?');$prefQ->execute([$uid]);$pref=$prefQ->fetch(PDO::FETCH_ASSOC)?:[];
            $category=(string)($payload['notification_category']??'management');$categoryPush=$category==='operations'?(int)($pref['push_operations_enabled']??1)===1:(int)($pref['push_management_enabled']??1)===1;
            foreach(['in_app'=>(int)($pref['in_app_enabled']??0)===1,'web_push'=>(int)($pref['push_enabled']??0)===1&&$categoryPush] as $channel=>$enabled){
                $idk=hash('sha256',$event.'|'.$uid.'|'.$channel);
                $q=$this->pdo->prepare('SELECT id,state,payload_json FROM notification_outbox WHERE idempotency_key=? LIMIT 1');$q->execute([$idk]);$row=$q->fetch(PDO::FETCH_ASSOC)?:null;
                if(!$active){
                    if(is_array($row)){
                        $old=json_decode((string)($row['payload_json']??''),true);$old=is_array($old)?$old:[];
                        if(($old['condition_active']??null)!==false){$old['condition_active']=false;$old['condition_fingerprint']=$fingerprint;$this->pdo->prepare('UPDATE notification_outbox SET payload_json=? WHERE id=?')->execute([json_encode($old,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR),(int)$row['id']]);$this->pdo->prepare('UPDATE notification_inbox SET read_at=COALESCE(read_at,UTC_TIMESTAMP()) WHERE user_id=? AND outbox_id=?')->execute([$uid,(int)$row['id']]);$resolved++;}
                    }
                    continue;
                }
                if(!$enabled&&!is_array($row))continue;
                $conditionPayload=$payload;$conditionPayload['condition_active']=true;$conditionPayload['condition_fingerprint']=$fingerprint;
                $json=json_encode($conditionPayload,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR);
                if(!is_array($row)){
                    $stmt=$this->pdo->prepare("INSERT IGNORE INTO notification_outbox(user_id,event_key,channel,title,body,target_url,payload_json,idempotency_key,state,next_attempt_at) VALUES(?,?,?,?,?,?,?,?,'pending',UTC_TIMESTAMP())");
                    $stmt->execute([$uid,$event,$channel,$title,$body,$url!==''?$url:null,$json,$idk]);$created+=$stmt->rowCount();continue;
                }
                $old=json_decode((string)($row['payload_json']??''),true);$old=is_array($old)?$old:[];$wasActive=($old['condition_active']??false)===true;$oldFingerprint=(string)($old['condition_fingerprint']??'');
                if($wasActive&&hash_equals($oldFingerprint,$fingerprint))continue;
                $state=(string)($row['state']??'pending');$newState=$channel==='web_push'&&$enabled?'pending':$state;
                $next=$channel==='web_push'&&$enabled?gmdate('Y-m-d H:i:s'):null;
                $this->pdo->prepare('UPDATE notification_outbox SET title=?,body=?,target_url=?,payload_json=?,state=?,next_attempt_at=?,last_error=NULL WHERE id=?')->execute([$title,$body,$url!==''?$url:null,$json,$newState,$next,(int)$row['id']]);
                if($channel==='in_app')$this->pdo->prepare('UPDATE notification_inbox SET title=?,body=?,target_url=?,read_at=NULL WHERE user_id=? AND outbox_id=?')->execute([$title,$body,$url!==''?$url:null,$uid,(int)$row['id']]);
                $updated++;
            }
        }
        return ['active'=>$active,'condition_key'=>$conditionKey,'created'=>$created,'updated'=>$updated,'resolved'=>$resolved];
    }

    public function queueForUser(int $uid,string $event,string $title,string $body,string $url='',array $payload=[],int $priority=50,int $ttlSeconds=300,?string $occurredAt=null): int
    {
        $url=self::normalizeTargetUrl($url);
        $this->ensurePreference($uid);$q=$this->pdo->prepare('SELECT in_app_enabled,push_enabled,push_operations_enabled,push_management_enabled FROM notification_preferences WHERE user_id=?');$q->execute([$uid]);$pref=$q->fetch(PDO::FETCH_ASSOC)?:[];$category=(string)($payload['notification_category']??'management');$categoryPush=$category==='operations'?(int)($pref['push_operations_enabled']??1)===1:(int)($pref['push_management_enabled']??1)===1;$channels=[];if(!empty($pref['in_app_enabled']))$channels[]='in_app';if(!empty($pref['push_enabled'])&&$categoryPush)$channels[]='web_push';$priority=max(0,min(100,$priority));$ttlSeconds=max(30,min(86400,$ttlSeconds));$count=0;$occurredAt=$occurredAt!==null&&trim($occurredAt)!==''?trim($occurredAt):null;foreach($channels as $ch){$idk=hash('sha256',$event.'|'.$uid.'|'.$ch);if($occurredAt===null){$stmt=$this->pdo->prepare("INSERT IGNORE INTO notification_outbox(user_id,event_key,channel,priority,title,body,target_url,payload_json,idempotency_key,state,next_attempt_at,ttl_expires_at) VALUES(?,?,?,?,?,?,?,?,?,'pending',UTC_TIMESTAMP(),DATE_ADD(UTC_TIMESTAMP(),INTERVAL ? SECOND))");$params=[$uid,$event,$ch,$priority,$title,$body,$url!==''?$url:null,json_encode($payload,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR),$idk,$ttlSeconds];}else{$stmt=$this->pdo->prepare("INSERT IGNORE INTO notification_outbox(user_id,event_key,channel,priority,title,body,target_url,payload_json,idempotency_key,state,next_attempt_at,ttl_expires_at) VALUES(?,?,?,?,?,?,?,?,?,'pending',UTC_TIMESTAMP(),DATE_ADD(?,INTERVAL ? SECOND))");$params=[$uid,$event,$ch,$priority,$title,$body,$url!==''?$url:null,json_encode($payload,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR),$idk,$occurredAt,$ttlSeconds];}$stmt->execute($params);$count+=$stmt->rowCount();}return $count;
    }
    public function processPending(int $limit=50,?int $deadlineEpochMs=null): array
    {
        $limit=max(1,min(200,$limit));$deadlineEpochMs=$deadlineEpochMs??((int)floor(microtime(true)*1000)+8000);
        $emptyEvents=['queued'=>0,'selected'=>0,'processed'=>0,'expired'=>0,'failed'=>0,'matrix'=>[],'deadline_exhausted'=>true];
        $emptyResult=static fn(array $events):array=>['processed'=>0,'selected'=>0,'delivered'=>0,'skipped'=>0,'failed'=>0,'claimed_elsewhere'=>0,'deadline_exhausted'=>true,'events'=>$events];
        if($this->remainingMs($deadlineEpochMs)<450)return $emptyResult($emptyEvents);
        if($this->pdo->inTransaction())return $emptyResult($emptyEvents);
        $this->recoverStaleClaims();
        // Reserve half the remaining budget for the already queued deliveries.
        // Event fan-out is indivisible here; no event is marked dispatched early.
        $remaining=$this->remainingMs($deadlineEpochMs);
        $events=$emptyEvents;
        if($remaining<900){
            $lane=$this->shortBudgetLane($deadlineEpochMs);
            if($lane==='busy'||$this->remainingMs($deadlineEpochMs)<450)return $emptyResult($events);
            if($lane==='events')return $emptyResult($this->queueOperationalEvents($deadlineEpochMs));
        }else{
            $eventDeadline=$deadlineEpochMs-intdiv($remaining,2);
            $events=$this->queueOperationalEvents($eventDeadline);
        }
        if($this->remainingMs($deadlineEpochMs)<450)return $emptyResult($events);
        $this->pdo->exec("UPDATE notification_outbox SET state='skipped',last_error='ttl_expired',processing_token=NULL,processing_started_at=NULL,lease_expires_at=NULL WHERE state='pending' AND ttl_expires_at IS NOT NULL AND ttl_expires_at<=UTC_TIMESTAMP()");
        if($this->remainingMs($deadlineEpochMs)<450)return $emptyResult($events);
        $rows=$this->pdo->query("SELECT * FROM notification_outbox WHERE state='pending' AND (next_attempt_at IS NULL OR next_attempt_at<=UTC_TIMESTAMP()) AND (ttl_expires_at IS NULL OR ttl_expires_at>UTC_TIMESTAMP()) ORDER BY priority DESC,id LIMIT {$limit}")->fetchAll(PDO::FETCH_ASSOC)?:[];$done=0;$failed=0;$skipped=0;$claimedElsewhere=0;$budgetExhausted=false;
        foreach($rows as $r){if($this->remainingMs($deadlineEpochMs)<450){$budgetExhausted=true;break;}$id=(int)$r['id'];$token=bin2hex(random_bytes(16));$claim=$this->pdo->prepare("UPDATE notification_outbox SET state='processing',processing_token=?,processing_started_at=UTC_TIMESTAMP(),lease_expires_at=DATE_ADD(UTC_TIMESTAMP(),INTERVAL 20 SECOND),attempts=attempts+1 WHERE id=? AND state='pending' AND (next_attempt_at IS NULL OR next_attempt_at<=UTC_TIMESTAMP()) AND (ttl_expires_at IS NULL OR ttl_expires_at>UTC_TIMESTAMP())");$claim->execute([$token,$id]);if($claim->rowCount()!==1){$claimedElsewhere++;continue;}
            try{
                $channel=(string)$r['channel'];
                if($this->ttlRemainingSeconds($r)<=0){$this->finishClaim($id,$token,'skipped','ttl_expired_or_invalid',['channel'=>$channel]);$skipped++;continue;}
                if(!$this->channelStillEnabled($r)){$this->finishClaim($id,$token,'skipped','user_inactive_or_notification_preference_off',['channel'=>$channel]);$skipped++;continue;}
                if($channel==='in_app'){
                    // Insert and final transition are indivisible under the same claim lock.
                    $this->withActiveClaim($id,$token,function()use($r,$id,$token){
                        $this->pdo->prepare('INSERT IGNORE INTO notification_inbox(user_id,outbox_id,title,body,target_url) VALUES(?,?,?,?,?)')->execute([(int)$r['user_id'],$id,(string)$r['title'],(string)$r['body'],$r['target_url']]);
                        $this->delivered($id,$token,['channel'=>'in_app','device_display'=>'not_applicable']);
                    },false);
                    $done++;continue;
                }
                $result=$this->deliverPush($r,$deadlineEpochMs,$token);$pushState=(string)($result['state']??'');
                if($pushState==='skipped'){$this->finishClaim($id,$token,'skipped',(string)($result['reason']??'push_skipped'),$result);$skipped++;}
                elseif($pushState==='failed'){$this->finishClaim($id,$token,'failed',(string)($result['reason']??'push_failed'),$result);$failed++;}
                else{$this->delivered($id,$token,$result);$done++;}
            }catch(Throwable $e){
                // A former owner cannot finish, retry or change an endpoint receipt.
                if($e instanceof NotificationException&&$e->errorCode==='notification_lease_lost'){
                    if($this->expireOwnedClaim($id,$token))$skipped++;else $claimedElsewhere++;
                    continue;
                }
                $attempts=(int)$r['attempts']+1;
                try{
                    if($attempts>=5){$this->finishClaim($id,$token,'failed',substr($e->getMessage(),0,300),['error_code'=>$e instanceof NotificationException?$e->errorCode:'exception']);$failed++;}
                    else{
                        $delay=min(3600,30*(2**max(0,$attempts-1)));$next=gmdate('Y-m-d H:i:s',time()+$delay);
                        $q=$this->pdo->prepare("UPDATE notification_outbox SET state='pending',next_attempt_at=?,last_error=?,processing_token=NULL,processing_started_at=NULL,lease_expires_at=NULL WHERE id=? AND state='processing' AND processing_token=? AND lease_expires_at>UTC_TIMESTAMP() AND (ttl_expires_at IS NULL OR ttl_expires_at>UTC_TIMESTAMP())");
                        $q->execute([$next,substr($e->getMessage(),0,300),$id,$token]);if($q->rowCount()!==1)$this->throwClaimLost();
                    }
                }catch(NotificationException $lost){
                    if($lost->errorCode!=='notification_lease_lost')throw $lost;
                    if($this->expireOwnedClaim($id,$token))$skipped++;else $claimedElsewhere++;
                }
            }
        }
        return ['processed'=>$done+$failed+$skipped,'selected'=>count($rows),'delivered'=>$done,'skipped'=>$skipped,'failed'=>$failed,'claimed_elsewhere'=>$claimedElsewhere,'deadline_exhausted'=>$budgetExhausted,'events'=>$events];
    }
    public function remoteRows(): array{$rows=$this->pdo->query("SELECT CONCAT('user:',i.user_id) projection_id,i.id,i.title,i.body,i.target_url,i.read_at,i.created_at FROM notification_inbox i WHERE i.created_at>=DATE_SUB(NOW(),INTERVAL 30 DAY) ORDER BY i.id DESC LIMIT 500")->fetchAll(PDO::FETCH_ASSOC)?:[];foreach($rows as &$row)$row['target_url']=self::normalizeTargetUrl((string)($row['target_url']??''));unset($row);return $rows;}
    public function remotePushConfig(): array
    {
        $binding=$this->pushBindingState();$rows=[];
        if(($binding['ready']??false)===true)$rows=$this->pdo->query("SELECT CONCAT('user:',user_id) projection_id,endpoint_hash,last_seen_at FROM notification_push_endpoint_owners ORDER BY endpoint_hash")->fetchAll(PDO::FETCH_ASSOC)?:[];
        $prefs=$this->pdo->query("SELECT CONCAT('user:',u.id) projection_id,COALESCE(p.in_app_enabled,1) in_app_enabled,COALESCE(p.push_enabled,0) push_enabled,COALESCE(p.push_operations_enabled,1) push_operations_enabled,COALESCE(p.push_management_enabled,0) push_management_enabled,p.updated_at FROM users u LEFT JOIN notification_preferences p ON p.user_id=u.id WHERE u.active=1 ORDER BY u.id")->fetchAll(PDO::FETCH_ASSOC)?:[];
        $sender=$this->pushSenderCredentials();
        return ['vapid_public_key'=>(string)($sender['public_key']??''),'sender_configured'=>$sender!==null,'bridge_configured'=>$sender!==null,
            'transport'=>'windows_runtime','binding_ready'=>(bool)($binding['ready']??false),'origin_rebind_pending'=>(bool)($binding['rebind_pending']??false),
            'binding_fingerprint'=>(string)($binding['current']??''),'subscriptions'=>\Sokna\Shared\IranTime::transport($rows,'UTC'),'preferences'=>$prefs];
    }
    /** Read-only admin status. A configured keypair is not proof of phone delivery. */
    public function pushSenderStatus(array $actor): array
    {
        $this->assertPushSenderAdmin($actor);
        $credentials=$this->pushSenderCredentials();
        $binding=$this->pushBindingStateReadOnly();
        $owners=(int)$this->pdo->query('SELECT COUNT(*) FROM notification_push_endpoint_owners')->fetchColumn();
        $subscriptions=(int)$this->pdo->query('SELECT COUNT(*) FROM notification_push_subscriptions')->fetchColumn();
        $legacy=$this->legacyPushSubscriptionState();
        $keyMaterialPresent=$this->setting('notifications.vapid_public_key')!==''||$this->setting('notifications.vapid_private_pem')!==''||$this->setting('notifications.vapid_subject')!==''
            ||$this->setting('push.vapid_public_key')!==''||$this->setting('push.vapid_private_pem')!==''||$this->setting('push.vapid_subject')!=='';
        $provisioningAllowed=$credentials===null&&!$keyMaterialPresent&&($binding['ready']??false)===true
            &&$owners===0&&$subscriptions===0&&($legacy['available']??false)===true&&(int)($legacy['count']??-1)===0;
        $runtime=['status'=>'not_configured','http_status'=>0,'error_code'=>'runtime_health_not_configured'];
        try{
            $dataRoot=$this->config?->string('app.data_dir','')??'';
            if($dataRoot!==''){$probe=(new RuntimeHealthClient($dataRoot))->probe();$runtime=['status'=>(string)($probe['status']??'unavailable'),'http_status'=>(int)($probe['http_status']??0),'error_code'=>(string)($probe['error_code']??''),'push_capable'=>in_array('web_push_transport_v1',(array)($probe['health']['capabilities']??[]),true)];}
        }catch(Throwable){$runtime=['status'=>'unavailable','http_status'=>0,'error_code'=>'runtime_health_probe_failed'];}
        $reason=$credentials!==null
            ? ((($binding['ready']??false)!==true)?'public_binding_unavailable':((($runtime['status']??'')!=='ok'||($runtime['push_capable']??false)!==true)?'windows_runtime_update_required':'ready'))
            : (!(($binding['ready']??false)===true)?'public_binding_unavailable'
                : (!(($legacy['available']??false)===true)?'legacy_subscription_audit_unavailable'
                    : (($owners>0||$subscriptions>0||(int)($legacy['count']??0)>0)?'existing_subscriptions_require_keypair_recovery'
                        : ($keyMaterialPresent?'incomplete_key_material_requires_review':'not_configured'))));
        return ['sender_configured'=>$credentials!==null,'legacy_credentials_reused'=>$credentials!==null&&($credentials['source']??'')==='legacy',
            'key_material_incomplete'=>$credentials===null&&$keyMaterialPresent,'registered_devices'=>$owners,'subscription_rows'=>$subscriptions,
            'legacy_subscription_table_present'=>(bool)($legacy['present']??false),'legacy_subscription_rows'=>$legacy['count'],
            'binding_ready'=>(bool)($binding['ready']??false),'binding_initialization_required'=>(bool)($binding['initialization_required']??false),
            'provisioning_allowed'=>$provisioningAllowed,'runtime'=>$runtime,'delivery_ready'=>$credentials!==null&&($binding['ready']??false)===true&&($runtime['status']??'')==='ok'&&($runtime['push_capable']??false)===true,
            'delivery_verified'=>false,'transport'=>'windows_runtime','reason'=>$reason];
    }

    /** Explicit one-time key generation; never rotates a pair or invalidates existing subscriptions. */
    public function initializePushSender(array $actor): array
    {
        $this->assertPushSenderAdmin($actor);
        if($this->pdo->inTransaction())throw new NotificationException('push_sender_transaction_busy','راه‌اندازی فرستنده در حال حاضر ممکن نیست.',409);
        $driver=(string)$this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME);$lockAcquired=false;
        if($driver==='mysql'){
            $lock=$this->pdo->prepare("SELECT GET_LOCK('sokna_vapid_sender_init',5)");$lock->execute();
            if((int)$lock->fetchColumn()!==1)throw new NotificationException('push_sender_lock_busy','راه‌اندازی فرستنده در حال حاضر مشغول است.',409);
            $lockAcquired=true;
        }
        try{
            $status=$this->pushSenderStatus($actor);
            if(($status['sender_configured']??false)===true)return $status;
            if(($status['provisioning_allowed']??false)!==true){
                $reason=(string)($status['reason']??'push_sender_state_unavailable');
                throw new NotificationException($reason,'برای حفظ اشتراک‌های قبلی، ساخت کلید جدید در وضعیت فعلی مجاز نیست.',409);
            }
            if(($status['runtime']['push_capable']??false)!==true)throw new NotificationException('windows_runtime_update_required','ابتدا Runtime سازگار را از مسیر عادی به‌روزرسانی کنید.',409);
            $subject=$this->resolveVapidSubject('');if($subject==='')throw new NotificationException('push_subject_unavailable','آدرس HTTPS معتبر Public لازم است.',409);$pair=VapidKeyPair::generate();
            $this->pdo->beginTransaction();
            try{
                $binding=$this->pushBindingStateReadOnly();
                if(($binding['ready']??false)!==true)throw new NotificationException('public_binding_unavailable','اتصال امن Local و Public تغییر کرده است؛ کلید جدید ساخته نشد.',409);
                if($this->pushSenderCredentials()!==null){$this->pdo->commit();return $this->pushSenderStatus($actor);}
                $owners=(int)$this->pdo->query('SELECT COUNT(*) FROM notification_push_endpoint_owners')->fetchColumn();
                $subscriptions=(int)$this->pdo->query('SELECT COUNT(*) FROM notification_push_subscriptions')->fetchColumn();
                $legacy=$this->legacyPushSubscriptionState();
                $keyMaterialPresent=$this->setting('notifications.vapid_public_key')!==''||$this->setting('notifications.vapid_private_pem')!==''||$this->setting('notifications.vapid_subject')!==''
                    ||$this->setting('push.vapid_public_key')!==''||$this->setting('push.vapid_private_pem')!==''||$this->setting('push.vapid_subject')!=='';
                if($owners!==0||$subscriptions!==0||($legacy['available']??false)!==true||(int)($legacy['count']??-1)!==0||$keyMaterialPresent)
                    throw new NotificationException('push_sender_existing_state','کلید یا اشتراک قبلی پیدا شد؛ کلید جدید ساخته نشد.',409);
                if(($binding['initialization_required']??false)===true)$this->setSetting(self::PUSH_BINDING_KEY,(string)$binding['current']);
                $this->setSetting('notifications.vapid_public_key',$pair['public_key']);
                $this->setSetting('notifications.vapid_private_pem',$pair['private_pem']);
                $this->setSetting('notifications.vapid_subject',$subject);
                $audit=$this->pdo->prepare('INSERT INTO audit_log(actor_user_id,action,entity_type,entity_id,details_json) VALUES(?,?,?,?,?)');
                $audit->execute([(int)$actor['id'],'notification.push_sender_initialized','setting','notifications.vapid_sender','{"transport":"windows_runtime","first_party":true,"key_rotated":false,"delivery_verified":false}']);
                $projection=$this->pdo->prepare('INSERT INTO public_projection_outbox(event_type,aggregate_type,aggregate_id,model_keys) VALUES(?,?,?,?)');
                $projection->execute(['notification.push_sender_initialized','projection','*','notifications']);
                $now=gmdate('Y-m-d H:i:s');
                $requeue=$this->pdo->prepare("UPDATE notification_outbox SET state='pending',next_attempt_at=?,last_error=NULL WHERE channel='web_push' AND state IN ('failed','skipped') AND last_error IN ('push_not_configured','push_sender_not_configured') AND (ttl_expires_at IS NULL OR ttl_expires_at>?)");
                $requeue->execute([$now,$now]);
                $this->pdo->commit();
            }catch(Throwable $e){if($this->pdo->inTransaction())$this->pdo->rollBack();throw $e;}
            return $this->pushSenderStatus($actor);
        }finally{
            if($lockAcquired){try{$this->pdo->query("SELECT RELEASE_LOCK('sokna_vapid_sender_init')")->fetchColumn();}catch(Throwable){}}
        }
    }

    /** Delivery-time check: a queued notification never overrides a later opt-out. */
    private function channelStillEnabled(array $row): bool
    {
        $uid=(int)($row['user_id']??0);
        if($uid<1)return false;
        $q=$this->pdo->prepare('SELECT p.in_app_enabled,p.push_enabled,p.push_operations_enabled,p.push_management_enabled FROM notification_preferences p JOIN users u ON u.id=p.user_id AND u.active=1 WHERE p.user_id=?');
        $q->execute([$uid]);
        $pref=$q->fetch(PDO::FETCH_ASSOC);
        if(!is_array($pref))return false;
        $channel=(string)($row['channel']??'');
        if($channel==='in_app')return (int)($pref['in_app_enabled']??0)===1;
        if($channel!=='web_push'||(int)($pref['push_enabled']??0)!==1)return false;
        $raw=json_decode((string)($row['payload_json']??''),true);
        $category=is_array($raw)?(string)($raw['notification_category']??'management'):'management';
        return $category==='operations'
            ? (int)($pref['push_operations_enabled']??0)===1
            : (int)($pref['push_management_enabled']??0)===1;
    }
    private function throwClaimLost(): never
    {
        throw new NotificationException('notification_lease_lost','Notification claim lease was lost or expired before completion.',409);
    }
    private function assertActiveClaim(int $id,string $token): void
    {
        $q=$this->pdo->prepare("SELECT id FROM notification_outbox WHERE id=? AND state='processing' AND processing_token=? AND lease_expires_at>UTC_TIMESTAMP() AND (ttl_expires_at IS NULL OR ttl_expires_at>UTC_TIMESTAMP()) FOR UPDATE");
        $q->execute([$id,$token]);if($q->fetchColumn()===false)$this->throwClaimLost();
    }
    /** Short transaction only. Never hold the claim or endpoint locks across bridge I/O. */
    private function withActiveClaim(int $id,string $token,callable $work,bool $recheck=true): mixed
    {
        if($this->pdo->inTransaction())throw new NotificationException('notification_worker_transaction_active','Notification delivery requires its own transaction.',409);
        $this->pdo->beginTransaction();
        try{
            $this->assertActiveClaim($id,$token);$result=$work();
            // Verify lease/TTL again after any lock wait, before publishing receipts.
            if($recheck)$this->assertActiveClaim($id,$token);
            $this->pdo->commit();return $result;
        }catch(Throwable $e){if($this->pdo->inTransaction())$this->pdo->rollBack();throw $e;}
    }
    private function expireOwnedClaim(int $id,string $token): bool
    {
        $q=$this->pdo->prepare("UPDATE notification_outbox SET state='skipped',last_error='ttl_expired',processing_token=NULL,processing_started_at=NULL,lease_expires_at=NULL WHERE id=? AND state='processing' AND processing_token=? AND lease_expires_at>UTC_TIMESTAMP() AND ttl_expires_at IS NOT NULL AND ttl_expires_at<=UTC_TIMESTAMP()");
        $q->execute([$id,$token]);return $q->rowCount()===1;
    }
    /** Lock current endpoint ownership; an old generation never writes a new owner's receipt. */
    private function ownsPushGeneration(string $hash,int $uid,string $generation): bool
    {
        if($uid<1||!preg_match('/^[0-9a-f]{32}$/D',$generation))return false;
        $q=$this->pdo->prepare('SELECT user_id,generation FROM notification_push_endpoint_owners WHERE endpoint_hash=? FOR UPDATE');
        $q->execute([$hash]);$row=$q->fetch(PDO::FETCH_ASSOC);
        return is_array($row)&&(int)$row['user_id']===$uid&&hash_equals($generation,(string)($row['generation']??''));
    }
    private function deliverPush(array $r,int $deadlineEpochMs,string $claimToken): array
    {
        $credentials=$this->pushSenderCredentials();
        if($credentials===null)return ['state'=>'skipped','reason'=>'push_sender_not_configured'];
        $binding=$this->pushBindingState();
        if(($binding['ready']??false)!==true)return ['state'=>'skipped','reason'=>'push_origin_binding_not_ready'];
        $outboxId=(int)$r['id'];$uid=(int)$r['user_id'];
        $subs=$this->withActiveClaim($outboxId,$claimToken,function()use($outboxId,$uid){
            $this->ensurePushDeliverySet($outboxId,$uid);$this->markInactivePushDeliveriesGone($outboxId,$uid);
            return $this->pendingPushSubscriptions($outboxId,$uid);
        });
        if($subs===[])return $this->pushDeliveryTerminalResult($outboxId);
        $generations=[];foreach($subs as &$sub){$generations[(string)$sub['endpoint_hash']]=(string)($sub['owner_generation']??'');unset($sub['owner_generation']);}unset($sub);
        if(!$this->channelStillEnabled($r))return ['state'=>'skipped','reason'=>'user_inactive_or_notification_preference_off','device_display'=>'unknown'];

        // Keep each loopback batch within the existing Runtime trigger budget.
        // Accepted/gone endpoints leave the pending set; remaining endpoints are
        // picked up by the next durable outbox retry without losing their receipts.
        $subs=array_slice($subs,0,20);
        $remaining=$this->remainingMs($deadlineEpochMs);
        if($remaining<350)throw new NotificationException('push_budget_exhausted','Notification worker budget exhausted before Windows Runtime call.',503);
        $notification=['title'=>(string)$r['title'],'body'=>(string)$r['body'],'url'=>(string)($r['target_url']?:'/'),'actions'=>$this->safePushActions($r)];
        $payload=['vapid_public_key'=>(string)$credentials['public_key'],'vapid_private_pem'=>(string)$credentials['private_pem'],
            'vapid_subject'=>(string)$credentials['subject'],'notification'=>$notification,'subscriptions'=>$subs,
            'idempotency_key'=>(string)$r['idempotency_key'],'urgency'=>(int)($r['priority']??50)>=80?'high':'normal',
            'ttl_seconds'=>$this->ttlRemainingSeconds($r)];
        if($payload['ttl_seconds']<=0)return ['state'=>'skipped','reason'=>'ttl_expired_or_invalid','device_display'=>'unknown'];
        $dataRoot=$this->config?->string('app.data_dir','')??'';
        $timeout=max(250,min(2800,$remaining-150));
        $payload['budget_ms']=max(150,$timeout-100);
        try{$body=(new RuntimePushClient($dataRoot))->send($payload,$timeout);}catch(Throwable $e){$this->markPushAttemptTransient($outboxId,$claimToken,$uid,$generations,$subs,0,'runtime_push_transport_failed');throw $e;}
        try{$parsed=PushBridgeResult::parse($body,$subs);}catch(Throwable $e){
            $this->markPushAttemptTransient($outboxId,$claimToken,$uid,$generations,$subs,0,'runtime_push_response_unusable');throw $e;
        }
        $summary=$this->persistPushDeliveryResult($outboxId,$claimToken,$uid,$generations,$parsed,200);
        if(($summary['retryable_endpoint_hashes']??[])!==[])throw new NotificationException('runtime_push_partial_failure','Windows Runtime هنوز بخشی از دستگاه‌ها را تحویل نگرفته است.',503);
        return $summary;
    }
    private function ensurePushDeliverySet(int $outboxId,int $uid): void
    {
        if(($this->pushBindingState()['ready']??false)!==true)return;
        $q=$this->pdo->prepare('SELECT COUNT(*) FROM notification_push_deliveries WHERE outbox_id=?');$q->execute([$outboxId]);if((int)$q->fetchColumn()>0)return;$q=$this->pdo->prepare("INSERT IGNORE INTO notification_push_deliveries(outbox_id,endpoint_hash,state) SELECT ?,s.endpoint_hash,'pending' FROM notification_push_subscriptions s JOIN notification_push_endpoint_owners o ON o.endpoint_hash=s.endpoint_hash AND o.user_id=s.user_id WHERE s.user_id=? AND s.active=1");$q->execute([$outboxId,$uid]);
    }
    private function markInactivePushDeliveriesGone(int $outboxId,int $uid): void
    {
        if(($this->pushBindingState()['ready']??false)!==true){$q=$this->pdo->prepare("UPDATE notification_push_deliveries SET state='gone',last_error='public_origin_rebind',last_attempt_at=UTC_TIMESTAMP() WHERE outbox_id=? AND state IN ('pending','transient')");$q->execute([$outboxId]);return;}
        $q=$this->pdo->prepare("UPDATE notification_push_deliveries d SET d.state='gone',d.last_error='subscription_inactive',d.last_attempt_at=UTC_TIMESTAMP() WHERE d.outbox_id=? AND d.state IN ('pending','transient') AND NOT EXISTS (SELECT 1 FROM notification_push_subscriptions s JOIN notification_push_endpoint_owners o ON o.endpoint_hash=s.endpoint_hash AND o.user_id=s.user_id WHERE s.user_id=? AND s.endpoint_hash=d.endpoint_hash AND s.active=1)");$q->execute([$outboxId,$uid]);
    }
    private function pendingPushSubscriptions(int $outboxId,int $uid): array
    {
        if(($this->pushBindingState()['ready']??false)!==true)return [];
        $q=$this->pdo->prepare("SELECT s.endpoint_hash,s.endpoint_url,s.p256dh_key,s.auth_secret,o.generation AS owner_generation FROM notification_push_deliveries d JOIN notification_push_subscriptions s ON s.endpoint_hash=d.endpoint_hash AND s.user_id=? AND s.active=1 JOIN notification_push_endpoint_owners o ON o.endpoint_hash=s.endpoint_hash AND o.user_id=s.user_id WHERE d.outbox_id=? AND d.state IN ('pending','transient') ORDER BY s.id");$q->execute([$uid,$outboxId]);return $q->fetchAll(PDO::FETCH_ASSOC)?:[];
    }
    private function persistPushDeliveryResult(int $outboxId,string $claimToken,int $uid,array $generations,array $parsed,int $status): array
    {
        return $this->withActiveClaim($outboxId,$claimToken,function()use($outboxId,$uid,$generations,$parsed,$status){
            // Lock in stable endpoint order; ownership transfer and cleanup serialize.
            $states=[];foreach(['accepted','gone','transient','fatal'] as $state)foreach((array)($parsed[$state]??[]) as $hash)$states[(string)$hash]=$state;
            ksort($states,SORT_STRING);
            foreach($states as $hash=>$state){
                $generation=$generations[$hash]??'';
                if(!$this->ownsPushGeneration($hash,$uid,$generation))continue;
                $accepted=$state==='accepted'?'UTC_TIMESTAMP()':'accepted_at';
                $sql="UPDATE notification_push_deliveries SET state=?,attempts=attempts+1,last_http_status=?,last_error=?,last_attempt_at=UTC_TIMESTAMP(),accepted_at={$accepted} WHERE outbox_id=? AND endpoint_hash=? AND state NOT IN ('accepted','gone','fatal')";
                $q=$this->pdo->prepare($sql);$q->execute([$state,$status,$state==='transient'?'retryable_push_result':($state==='fatal'?'terminal_push_result':null),$outboxId,$hash]);
                if($state==='gone'&&$q->rowCount()===1)$this->deactivateGoneEndpoint($hash,$uid,$generation);
            }
            return $this->pushDeliveryTerminalResult($outboxId,$status);
        });
    }
    private function markPushAttemptTransient(int $outboxId,string $claimToken,int $uid,array $generations,array $subs,int $status,string $error): void
    {
        $this->withActiveClaim($outboxId,$claimToken,function()use($outboxId,$uid,$generations,$subs,$status,$error){
            $q=$this->pdo->prepare("UPDATE notification_push_deliveries SET state='transient',attempts=attempts+1,last_http_status=?,last_error=?,last_attempt_at=UTC_TIMESTAMP() WHERE outbox_id=? AND endpoint_hash=? AND state IN ('pending','transient')");
            $hashes=[];foreach($subs as $sub){$hash=trim((string)($sub['endpoint_hash']??''));if($hash==='')$hash=hash('sha256',trim((string)($sub['endpoint_url']??'')));if($hash!=='')$hashes[]=$hash;}
            sort($hashes,SORT_STRING);
            foreach($hashes as $hash)if($this->ownsPushGeneration($hash,$uid,$generations[$hash]??''))$q->execute([$status,$error,$outboxId,$hash]);
        });
    }
    private function pushDeliveryTerminalResult(int $outboxId,int $status=0): array
    {
        $q=$this->pdo->prepare('SELECT endpoint_hash,state FROM notification_push_deliveries WHERE outbox_id=? ORDER BY endpoint_hash');$q->execute([$outboxId]);$rows=$q->fetchAll(PDO::FETCH_ASSOC)?:[];$by=['accepted'=>[],'gone'=>[],'fatal'=>[],'retryable'=>[]];foreach($rows as $row){$state=(string)$row['state'];$hash=(string)$row['endpoint_hash'];if($state==='accepted')$by['accepted'][]=$hash;elseif($state==='gone')$by['gone'][]=$hash;elseif($state==='fatal')$by['fatal'][]=$hash;else $by['retryable'][]=$hash;}$state=$by['accepted']!==[]?'server_accepted':($by['retryable']!==[]?'pending':($by['fatal']!==[]?'failed':'skipped'));$reason=$state==='server_accepted'?($by['fatal']!==[]?'partial_terminal_failure':''):($state==='failed'?'all_live_endpoints_failed':($state==='skipped'?'no_live_subscription':''));return ['state'=>$state,'reason'=>$reason,'accepted_endpoint_hashes'=>$by['accepted'],'gone_endpoint_hashes'=>$by['gone'],'fatal_endpoint_hashes'=>$by['fatal'],'retryable_endpoint_hashes'=>$by['retryable'],'bridge_http_status'=>$status,'device_display'=>'unknown'];
    }
    private function deactivateGoneEndpoint(string $hash,int $uid,string $generation): void
    {
        // A late 410 belongs to the exact owner generation sent to the bridge.
        // Legacy null generations are never sufficient authority to deactivate.
        if($uid<1||!preg_match('/^[0-9a-f]{32}$/D',$generation))return;
        $ownsTransaction=!$this->pdo->inTransaction();if($ownsTransaction)$this->pdo->beginTransaction();
        try{
            $q=$this->pdo->prepare('SELECT user_id,generation FROM notification_push_endpoint_owners WHERE endpoint_hash=? FOR UPDATE');$q->execute([$hash]);$owner=$q->fetch(PDO::FETCH_ASSOC);
            if(is_array($owner)&&(int)$owner['user_id']===$uid&&hash_equals($generation,(string)($owner['generation']??''))){
                $this->pdo->prepare('UPDATE notification_push_subscriptions SET active=0 WHERE endpoint_hash=? AND user_id=?')->execute([$hash,$uid]);
                $this->pdo->prepare('DELETE FROM notification_push_endpoint_owners WHERE endpoint_hash=? AND user_id=? AND generation=?')->execute([$hash,$uid,$generation]);
            }
            if($ownsTransaction)$this->pdo->commit();
        }catch(Throwable $e){if($ownsTransaction&&$this->pdo->inTransaction())$this->pdo->rollBack();throw $e;}
    }
    private function delivered(int $id,string $token,array $receipt): void
    {
        $json=json_encode($receipt,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR);
        $q=$this->pdo->prepare("UPDATE notification_outbox SET state='delivered',delivered_at=UTC_TIMESTAMP(),bridge_accepted_at=CASE WHEN channel='web_push' THEN UTC_TIMESTAMP() ELSE bridge_accepted_at END,delivery_receipt_json=?,last_error=NULL,processing_token=NULL,processing_started_at=NULL,lease_expires_at=NULL WHERE id=? AND state='processing' AND processing_token=? AND lease_expires_at>UTC_TIMESTAMP() AND (ttl_expires_at IS NULL OR ttl_expires_at>UTC_TIMESTAMP())");
        $q->execute([$json,$id,$token]);if($q->rowCount()!==1)$this->throwClaimLost();
    }
    private function finishClaim(int $id,string $token,string $state,string $error,array $receipt=[]): void
    {
        $json=$receipt===[]?null:json_encode($receipt,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR);
        $q=$this->pdo->prepare("UPDATE notification_outbox SET state=?,last_error=?,delivery_receipt_json=?,processing_token=NULL,processing_started_at=NULL,lease_expires_at=NULL WHERE id=? AND state='processing' AND processing_token=? AND lease_expires_at>UTC_TIMESTAMP() AND (?='skipped' OR ttl_expires_at IS NULL OR ttl_expires_at>UTC_TIMESTAMP())");
        $q->execute([$state,$error,$json,$id,$token,$state]);if($q->rowCount()!==1)$this->throwClaimLost();
    }
    private function recoverStaleClaims(): void{$this->pdo->exec("UPDATE notification_outbox SET state='pending',next_attempt_at=COALESCE(next_attempt_at,UTC_TIMESTAMP()),last_error='stale_processing_recovered',processing_token=NULL,processing_started_at=NULL,lease_expires_at=NULL WHERE state='processing' AND (lease_expires_at IS NULL OR lease_expires_at<=UTC_TIMESTAMP())");}
    private function ttlRemainingSeconds(array $r): int{$raw=trim((string)($r['ttl_expires_at']??''));if($raw==='')return 300;$ts=\Sokna\Shared\IranTime::epoch($raw,'UTC');return $ts===false?0:max(0,min(86400,$ts-time()));}
    private function remainingMs(int $deadlineEpochMs): int{return max(0,$deadlineEpochMs-(int)floor(microtime(true)*1000));}
    private function shortBudgetLane(int $deadlineEpochMs): string
    {
        if($this->remainingMs($deadlineEpochMs)<450||$this->pdo->inTransaction())return 'busy';
        $db=(string)$this->pdo->query('SELECT DATABASE()')->fetchColumn();
        if($db==='')return 'busy';
        $name='sokna-notify-'.substr(hash('sha256',$db),0,40);
        $q=$this->pdo->prepare('SELECT GET_LOCK(?,0)');$q->execute([$name]);if((int)$q->fetchColumn()!==1)return 'busy';
        try{
            if($this->remainingMs($deadlineEpochMs)<450)return 'busy';
            $events=(bool)$this->pdo->query('SELECT EXISTS(SELECT 1 FROM notification_domain_events WHERE dispatched_at IS NULL LIMIT 1)')->fetchColumn();
            $outbox=(bool)$this->pdo->query("SELECT EXISTS(SELECT 1 FROM notification_outbox WHERE state='pending' AND (next_attempt_at IS NULL OR next_attempt_at<=UTC_TIMESTAMP()) LIMIT 1)")->fetchColumn();
            if(!$events)return 'outbox';if(!$outbox)return 'events';
            $lane=$this->setting('notifications.short_budget_next_lane')==='events'?'events':'outbox';
            $this->setSetting('notifications.short_budget_next_lane',$lane==='events'?'outbox':'events');
            return $lane;
        }finally{$q=$this->pdo->prepare('SELECT RELEASE_LOCK(?)');$q->execute([$name]);$q->fetchColumn();}
    }
    private function queueOperationalEvents(int $deadlineEpochMs): array
    {
        if($this->remainingMs($deadlineEpochMs)<450)return ['queued'=>0,'selected'=>0,'processed'=>0,'expired'=>0,'failed'=>0,'matrix'=>[],'deadline_exhausted'=>true];
        $rows=$this->pdo->query("SELECT id,event_key,event_type,entity_type,entity_id,occurred_at,payload_json FROM notification_domain_events WHERE dispatched_at IS NULL ORDER BY id LIMIT 200")->fetchAll(PDO::FETCH_ASSOC)?:[];
        $queued=0;$matrix=[];$processed=0;$failed=0;$expired=0;$budgetExhausted=false;
        foreach($rows as $event){if($this->remainingMs($deadlineEpochMs)<450){$budgetExhausted=true;break;}$id=(int)$event['id'];$type=(string)$event['event_type'];$d=$this->operationalEventDefinition($type);if($d===null){$this->finishDomainEvent($id,'unsupported_event_type');$processed++;continue;}
            try{$occurredAt=(string)$event['occurred_at'];$occurredTs=\Sokna\Shared\IranTime::epoch($occurredAt,'UTC');if($occurredTs!==false&&$occurredTs+(int)$d['ttl']<=time()){$this->finishDomainEvent($id,'ttl_expired_before_queue');$expired++;$processed++;$matrix[$type]['expired']=($matrix[$type]['expired']??0)+1;continue;}
                $payload=json_decode((string)$event['payload_json'],true);if(!is_array($payload))$payload=[];$payload['source']='notification_domain_event';$payload['entity_type']=(string)$event['entity_type'];$payload['entity_id']=(int)$event['entity_id'];$payload['occurred_at']=$occurredAt;$payload=$this->hydrateOperationalEventPayload($payload);
                $title=is_callable($d['title'])?$d['title']($payload):$d['title'];$url=is_callable($d['url'])?$d['url']($payload):$d['url'];$payload['notification_category']=(string)($d['category']??'management');if((string)$url!=='')$payload['notification_actions']=[['action'=>'open','title'=>(string)($d['action']??'مشاهده'),'url'=>(string)$url]];$priority=is_callable($d['priority'])?$d['priority']($payload):$d['priority'];$users=$this->usersForRoles($d['roles']);$count=0;foreach($users as $uid)$count+=$this->queueForUser($uid,(string)$event['event_key'],(string)$title,$d['body']($payload),(string)$url,$payload,(int)$priority,$d['ttl'],$occurredAt);$queued+=$count;$matrix[$type]['events']=($matrix[$type]['events']??0)+1;$matrix[$type]['queued']=($matrix[$type]['queued']??0)+$count;$matrix[$type]['roles']=$d['roles'];$this->finishDomainEvent($id,null);$processed++;
            }catch(Throwable $e){$failed++;$q=$this->pdo->prepare('UPDATE notification_domain_events SET attempts=attempts+1,last_error=? WHERE id=? AND dispatched_at IS NULL');$q->execute([substr($e->getMessage(),0,300),$id]);$matrix[$type]['failed']=($matrix[$type]['failed']??0)+1;}
        }
        return ['queued'=>$queued,'selected'=>count($rows),'processed'=>$processed,'expired'=>$expired,'failed'=>$failed,'matrix'=>$matrix,'deadline_exhausted'=>$budgetExhausted];
    }
    private function operationalEventDefinition(string $type): ?array
    {
        return match($type){
            'guest_order.new'=>['roles'=>['admin','operator','waiter'],'category'=>'operations','action'=>'دیدن سفارش','title'=>'سفارش جدید مهمان','body'=>fn($r)=>'سفارش '.MoneyDisplay::digits((string)(int)($r['business_order_number']??0)).' · '.MoneyDisplay::digits(trim((string)($r['table_name']??''))),'url'=>'/operator/?work=attention&attention_filter=orders#attention','priority'=>95,'ttl'=>300],
            'preparation.accounted'=>['roles'=>['admin','operator'],'category'=>'operations','action'=>'بازکردن آماده‌سازی','title'=>'سفارش وارد آماده‌سازی شد','body'=>fn($r)=>'سفارش '.MoneyDisplay::digits((string)(int)($r['business_order_number']??0)).' · '.MoneyDisplay::digits(trim((string)($r['table_name']??''))),'url'=>'/waiter/','priority'=>80,'ttl'=>600],
            'waiter_call.new'=>['roles'=>['admin','operator','waiter'],'category'=>'operations','action'=>'دیدن فراخوان','title'=>'فراخوان مهمان','body'=>fn($r)=>'میز '.MoneyDisplay::digits(trim((string)($r['table_name']??''))),'url'=>'/operator/?work=attention&attention_filter=calls#attention','priority'=>100,'ttl'=>180],
            'settlement.completed'=>['roles'=>['admin'],'category'=>'management','action'=>'دیدن فاکتور','title'=>'تسویه ثبت شد','body'=>fn($r)=>'تسویه حساب #'.MoneyDisplay::digits((string)(int)($r['session_id']??0)).' ثبت شد.','url'=>fn($r)=>self::historicalTargetUrl('settlement.completed.'.(int)($r['entity_id']??0),'/finance/?tab=receipts'),'priority'=>60,'ttl'=>1800],
            'inventory.purchase_price_changed'=>['roles'=>['admin'],'category'=>'management','action'=>'دیدن دریافت خرید','title'=>fn($r)=>$this->purchasePriceNotificationTitle($r),'body'=>fn($r)=>$this->purchasePriceNotificationBody($r),'url'=>fn($r)=>'/operations/?workflow=receive&receipt_id='.(int)($r['receipt_id']??0).'#receipt-'.(int)($r['receipt_id']??0),'priority'=>fn($r)=>(string)($r['notification_level']??'')==='high'?90:65,'ttl'=>86400],
            default=>null,
        };
    }
    private function purchasePriceNotificationTitle(array $r): string
    {
        $name=trim((string)($r['item_name']??'کالا'));
        [$pct,$comparison]=self::purchasePriceAlertBasis($r);
        $verb=$pct===null||abs($pct)<0.01?'تغییر کرد':($pct<0?'کاهش یافت':'افزایش یافت');
        $title='قیمت '.$name.($pct===null?'':' '.MoneyDisplay::number(abs($pct),1).'٪ نسبت به '.$comparison).' '.$verb;
        return function_exists('mb_substr')?mb_substr($title,0,180,'UTF-8'):substr($title,0,180);
    }

    /** Thresholds use the larger absolute change among last receipt and weighted average.
     * The notification must display that same comparison, not always the last receipt. */
    private static function purchasePriceAlertBasis(array $row): array
    {
        $last=isset($row['delta_last_percent'])&&is_numeric($row['delta_last_percent'])?(float)$row['delta_last_percent']:null;
        $avg=isset($row['delta_average_percent'])&&is_numeric($row['delta_average_percent'])?(float)$row['delta_average_percent']:null;
        if($avg!==null&&($last===null||abs($avg)>abs($last)))return [$avg,'میانگین موزون'];
        return [$last,'خرید قبلی'];
    }

    private function purchasePriceNotificationBody(array $r): string
    {
        $mult=in_array((string)($r['base_unit']??''),['g','ml'],true)?1000:1;$unit=match((string)($r['base_unit']??'')){'g'=>'کیلو','ml'=>'لیتر',default=>'عدد'};
        $fmt=static fn($v):string=>$v===null?'—':MoneyDisplay::unitCost((float)$v,$unit,$mult);
        return 'خرید جدید: '.$fmt($r['new_unit_cost']??null).' · خرید قبلی: '.$fmt($r['last_unit_cost']??null).' · میانگین موزون: '.$fmt($r['weighted_average_before']??null);
    }

    private function hydrateOperationalEventPayload(array $payload): array
    {
        $tableId=(int)($payload['table_id']??0);if($tableId>0){$q=$this->pdo->prepare('SELECT name FROM cafe_tables WHERE id=?');$q->execute([$tableId]);$name=$q->fetchColumn();$payload['table_name']=$name===false?'':(string)$name;}return $payload;
    }
    private function finishDomainEvent(int $id,?string $note): void
    {
        $q=$this->pdo->prepare('UPDATE notification_domain_events SET dispatched_at=UTC_TIMESTAMP(),attempts=attempts+1,last_error=? WHERE id=? AND dispatched_at IS NULL');$q->execute([$note,$id]);
    }
    private function usersForRoles(array $roles): array{$ph=implode(',',array_fill(0,count($roles),'?'));$q=$this->pdo->prepare("SELECT id FROM users WHERE active=1 AND role IN($ph)");$q->execute($roles);return array_map('intval',$q->fetchAll(PDO::FETCH_COLUMN)?:[]);}
    private function safePushActions(array $row): array
    {
        $payload=json_decode((string)($row['payload_json']??''),true);$raw=is_array($payload)?($payload['notification_actions']??[]):[];$out=[];
        foreach(is_array($raw)?$raw:[] as $action){if(!is_array($action))continue;$id=preg_replace('/[^a-z0-9_-]+/i','',trim((string)($action['action']??'')))?:'';$title=trim((string)($action['title']??''));$url=self::normalizeTargetUrl(trim((string)($action['url']??'')));if($id===''||$title===''||$url===''||!str_starts_with($url,'/'))continue;$out[]=['action'=>substr($id,0,32),'title'=>$this->sliceText($title,32),'url'=>$url];if(count($out)>=2)break;}return $out;
    }
    private function sliceText(string $value,int $max): string{return function_exists('mb_substr')?mb_substr($value,0,$max,'UTF-8'):substr($value,0,$max);}
    private function ensurePreference(int $uid): void{$this->pdo->prepare('INSERT IGNORE INTO notification_preferences(user_id,in_app_enabled,push_enabled,push_operations_enabled,push_management_enabled) VALUES(?,1,0,1,0)')->execute([$uid]);}
    private function uid(array $u): int{$id=(int)($u['id']??0);if($id<1)throw new NotificationException('unauthenticated','کاربر معتبر نیست.',401);return $id;}
    private function text(mixed $v,int $max): string{$v=trim((string)$v);if($v===''||strlen($v)>$max*4||($length=preg_match_all('/./us',$v))===false||$length>$max)throw new NotificationException('invalid_text','متن اعلان معتبر نیست.',422);return $v;}
    private function pushSenderCredentials(): ?array
    {
        $currentPublic=rtrim($this->setting('notifications.vapid_public_key'),'=');
        $currentPrivate=$this->setting('notifications.vapid_private_pem');
        $currentSubject=$this->setting('notifications.vapid_subject');
        if($currentPublic!==''&&$currentPrivate!==''){
            if(!VapidKeyPair::validKeyPair($currentPublic,$currentPrivate)||$this->resolveVapidSubject($currentSubject)==='')return null;
            return ['public_key'=>$currentPublic,'private_pem'=>$currentPrivate,'subject'=>$this->resolveVapidSubject($currentSubject),'source'=>'current'];
        }
        $legacyPublic=rtrim($this->setting('push.vapid_public_key'),'=');
        $legacyPrivate=$this->setting('push.vapid_private_pem');
        if($legacyPublic===''||$legacyPrivate==='')return null;
        if(($currentPublic!==''||$currentPrivate!=='')&&($currentPublic===''||!hash_equals($currentPublic,$legacyPublic)))return null;
        if($currentPublic===''&&(int)$this->pdo->query('SELECT COUNT(*) FROM notification_push_endpoint_owners')->fetchColumn()>0)return null;
        if(!VapidKeyPair::validKeyPair($legacyPublic,$legacyPrivate)||$this->resolveVapidSubject($this->setting('push.vapid_subject')?:$currentSubject)==='')return null;
        return ['public_key'=>$legacyPublic,'private_pem'=>$legacyPrivate,
            'subject'=>$this->resolveVapidSubject($this->setting('push.vapid_subject')?:$currentSubject),'source'=>'legacy'];
    }

    private function resolveVapidSubject(string $candidate): string
    {
        if(VapidKeyPair::validSubject($candidate)&&preg_match('/@example\\.com$/i',$candidate)!==1)return trim($candidate);
        try{$base=$this->config?->string('public.base_url','')??'';}catch(Throwable){$base='';}
        if(VapidKeyPair::validSubject($base))return $base;
        return '';
    }

    private function assertPushSenderAdmin(array $actor): void
    {
        if((string)($actor['role']??'')!=='admin'||(int)($actor['id']??0)<1)
            throw new NotificationException('forbidden','راه‌اندازی فرستنده اعلان فقط برای مدیر مجاز است.',403);
    }

    private function legacyPushSubscriptionState(): array
    {
        try{
            $driver=(string)$this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
            if($driver==='sqlite'){
                $q=$this->pdo->prepare("SELECT COUNT(*) FROM sqlite_master WHERE type='table' AND name=?");$q->execute(['push_subscriptions']);
            }elseif($driver==='mysql'){
                $q=$this->pdo->prepare('SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name=?');$q->execute(['push_subscriptions']);
            }else return ['available'=>false,'present'=>false,'count'=>null];
            $present=(int)$q->fetchColumn()>0;
            if(!$present)return ['available'=>true,'present'=>false,'count'=>0];
            $count=(int)$this->pdo->query('SELECT COUNT(*) FROM push_subscriptions')->fetchColumn();
            return ['available'=>true,'present'=>true,'count'=>$count];
        }catch(Throwable){return ['available'=>false,'present'=>false,'count'=>null];}
    }

    /** Read-only binding inspection; unlike pushBindingState(), this never seals a new origin during GET. */
    private function pushBindingStateReadOnly(): array
    {
        $current=$this->currentPublicBindingFingerprint();
        if($current==='')return ['ready'=>false,'current'=>'','stored'=>'','pending'=>'','rebind_pending'=>false,'initialization_required'=>false];
        $stored=$this->setting(self::PUSH_BINDING_KEY);$pending=$this->setting(self::PUSH_REBIND_PENDING_KEY);
        $pendingFlag=$pending!=='';
        $matches=$stored===''||hash_equals($stored,$current);
        return ['ready'=>!$pendingFlag&&$matches,'current'=>$current,'stored'=>$stored,'pending'=>$pending,
            'rebind_pending'=>$pendingFlag,'initialization_required'=>$stored===''];
    }

    private function currentPublicBindingFingerprint(): string{return $this->bindingFingerprint($this->config?->string('public.base_url','')??'');}
    private function bindingFingerprint(string $baseUrl): string
    {
        $base=trim($baseUrl);if($base==='')return '';$p=parse_url($base);if(!is_array($p)||!in_array(strtolower((string)($p['scheme']??'')),['https','http'],true)||empty($p['host']))return '';$scheme=strtolower((string)$p['scheme']);$host=strtolower(trim((string)$p['host'],'[]'));$authority=str_contains($host,':')?'['.$host.']':$host;$port=isset($p['port'])?(int)$p['port']:null;if($port!==null&&!(($scheme==='https'&&$port===443)||($scheme==='http'&&$port===80)))$authority.=':'.$port;$path='/'.trim((string)($p['path']??''),'/');if($path==='/')$path='';$canonical=$scheme.'://'.$authority.$path;return hash('sha256',"sokna-push-binding-v1\n".$canonical);
    }
    private function pushBindingState(): array
    {
        $current=$this->currentPublicBindingFingerprint();if($current==='')return ['ready'=>false,'current'=>'','stored'=>'','pending'=>'','rebind_pending'=>false];$stored=$this->setting(self::PUSH_BINDING_KEY);$pending=$this->setting(self::PUSH_REBIND_PENDING_KEY);if($stored===''){$this->setSetting(self::PUSH_BINDING_KEY,$current);$stored=$current;}$pendingFlag=$pending!=='';return ['ready'=>!$pendingFlag&&hash_equals($stored,$current),'current'=>$current,'stored'=>$stored,'pending'=>$pending,'rebind_pending'=>$pendingFlag];
    }
    private function setSetting(string $k,string $v): void{$q=$this->pdo->prepare('INSERT INTO settings(setting_key,setting_value) VALUES(?,?) ON DUPLICATE KEY UPDATE setting_value=VALUES(setting_value)');$q->execute([$k,$v]);}
    private function setting(string $k): string{$q=$this->pdo->prepare('SELECT setting_value FROM settings WHERE setting_key=?');$q->execute([$k]);$v=$q->fetchColumn();return $v===false?'':trim((string)$v);}
    private function preparedColumn(string $sql,array $p): array{$q=$this->pdo->prepare($sql);$q->execute($p);return array_map('intval',$q->fetchAll(PDO::FETCH_COLUMN)?:[]);}
}
