<?php
declare(strict_types=1);
namespace Sokna\Local\Relay;
use PDO;
use RuntimeException;
use Sokna\Local\Core\Config;
use Sokna\Local\Core\IdentityRepository;
final class AccountPasswordRealtimeAdapter
{
    public function __construct(private readonly Config $config,private readonly PDO $pdo,private readonly IdentityRepository $identity){}
    /** Executed INSIDE RealtimeReceiptService::dispatchAtomic; do not begin a nested transaction. */
    public function dispatch(array $envelope): array
    {
        $actor=(string)($envelope['actor_projection_id']??'');
        if(!preg_match('/^user:([1-9][0-9]*)$/D',$actor,$m))throw new RuntimeException('account_actor_invalid');
        $userId=(int)$m[1];$user=$this->identity->findActiveById($userId);
        if(!is_array($user))throw new RuntimeException('account_actor_inactive');
        $payload=(array)($envelope['payload']??[]);
        $nonce=base64_decode((string)($payload['nonce']??''),true);$cipher=base64_decode((string)($payload['ciphertext']??''),true);
        if(!is_string($nonce)||strlen($nonce)!==SODIUM_CRYPTO_SECRETBOX_NONCEBYTES||!is_string($cipher)||strlen($cipher)>2048||strlen($cipher)<32)throw new RuntimeException('account_cipher_invalid');
        $secret=$this->config->string('public.shared_secret','');$installation=$this->config->string('installation.id','');
        if(strlen($secret)<32||$installation==='')throw new RuntimeException('account_pairing_missing');
        $key=hash_hkdf('sha256',$secret,SODIUM_CRYPTO_SECRETBOX_KEYBYTES,'sokna-public-self-password-change-v1',$installation);
        $plaintext=sodium_crypto_secretbox_open($cipher,$nonce,$key);
        if(!is_string($plaintext))throw new RuntimeException('account_cipher_invalid');
        $data=json_decode($plaintext,true);
        if(!is_array($data)||!hash_equals($actor,(string)($data['actor']??''))||!hash_equals((string)($envelope['request_id']??''),(string)($data['request_id']??'')))throw new RuntimeException('account_actor_mismatch');
        if(abs(time()-(int)($data['expires']??0))>90||time()>(int)($data['expires']??0))throw new RuntimeException('account_change_expired');
        $old=(string)($data['current']??'');$next=(string)($data['next']??'');
        if($old===''||strlen($next)<8||strlen($next)>256||strlen($old)>256||hash_equals($old,$next))throw new RuntimeException('account_password_invalid');
        $q=$this->pdo->prepare('SELECT password_hash,display_name FROM users WHERE id=? AND active=1 FOR UPDATE');$q->execute([$userId]);$row=$q->fetch(PDO::FETCH_ASSOC);
        if(!is_array($row)||!password_verify($old,(string)$row['password_hash']))throw new RuntimeException('account_current_password_invalid');
        $newHash=password_hash($next,PASSWORD_DEFAULT);
        $this->pdo->prepare('UPDATE users SET password_hash=? WHERE id=?')->execute([$newHash,$userId]);
        // Same canonical remote credential update as Local AccountService; atomic with Local password.
        $remoteHash=password_hash($next,PASSWORD_DEFAULT);
        $this->pdo->prepare("INSERT INTO remote_user_credentials(user_id,password_hash,credential_version,source_mode) VALUES(?,?,1,'local_password') ON DUPLICATE KEY UPDATE password_hash=VALUES(password_hash),credential_version=credential_version+1,source_mode='local_password',updated_at=CURRENT_TIMESTAMP")->execute([$userId,$remoteHash]);
        $this->pdo->prepare("INSERT INTO audit_log(actor_user_id,actor_display_name_snapshot,action,entity_type,entity_id,details_json) VALUES(?,?,'account.password_changed','user',?,'{}')")->execute([$userId,(string)$row['display_name'],(string)$userId]);
        return ['saved'=>true,'requires_auth_projection_sync'=>true];
    }
}
