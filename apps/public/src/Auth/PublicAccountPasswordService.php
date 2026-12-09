<?php
declare(strict_types=1);
namespace Sokna\PublicEdge\Auth;
use Sokna\PublicEdge\Core\Bootstrap;
final class PublicAccountPasswordService
{
    public function __construct(private readonly Bootstrap $core){}
    public function change(string $sessionToken,string $rawBody,string $csrf): array
    {
        $session=$this->core->publicSessions()->resolve($sessionToken);
        if(!is_array($session))return self::fail(401,'unauthorized');
        $expected=hash_hmac('sha256','public-account-password-change-v1',$sessionToken);
        if($csrf===''||!hash_equals($expected,$csrf))return self::fail(403,'invalid_csrf');
        if(strlen($rawBody)>4096)return self::fail(413,'payload_too_large');
        $data=json_decode($rawBody,true);
        if(!is_array($data))return self::fail(400,'invalid_json');
        $old=(string)($data['current_password']??'');$next=(string)($data['new_password']??'');$confirm=(string)($data['confirm_password']??'');
        if($old===''||strlen($old)>256||strlen($next)<8||strlen($next)>256||!hash_equals($next,$confirm)||hash_equals($next,$old))return self::fail(422,'invalid_password_fields');
        $installation=(string)($session['installation_id']??'');$actor=(string)($session['projection_id']??'');
        if(!preg_match('/^user:[1-9][0-9]*$/D',$actor))return self::fail(403,'not_local_account');
        $q=$this->core->database()->prepare('SELECT password_hash FROM auth_projections WHERE installation_id=? AND projection_id=? AND active=1 LIMIT 1');$q->execute([$installation,$actor]);$hash=(string)($q->fetchColumn()?:'');
        if($hash===''||!password_verify($old,$hash))return self::fail(422,'current_password_invalid');
        $secret=$this->core->pairingSecrets()->secret($installation);
        if(strlen($secret)<32)return self::fail(503,'local_not_paired');
        $requestId='pwd-'.bin2hex(random_bytes(16));$created=time();
        $plaintext=json_encode(['current'=>$old,'next'=>$next,'actor'=>$actor,'request_id'=>$requestId,'expires'=>$created+90],JSON_THROW_ON_ERROR);
        $key=hash_hkdf('sha256',$secret,SODIUM_CRYPTO_SECRETBOX_KEYBYTES,'sokna-public-self-password-change-v1',$installation);
        $nonce=random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        $payload=['nonce'=>base64_encode($nonce),'ciphertext'=>base64_encode(sodium_crypto_secretbox($plaintext,$nonce,$key))];
        $envelope=['kind'=>'account.password_change','request_id'=>$requestId,'created_at'=>gmdate('Y-m-d\TH:i:s\Z',$created),'expires_at'=>gmdate('Y-m-d\TH:i:s\Z',$created+90),'payload'=>$payload];
        $result=$this->core->realtime()->enqueue($session,$envelope,true);
        if((int)($result['status']??500)>=400)return $result;
        return ['status'=>202,'body'=>['ok'=>true,'request_id'=>$requestId,'state'=>(string)($result['body']['state']??'queued')]];
    }
    private static function fail(int $status,string $error):array{return ['status'=>$status,'body'=>['ok'=>false,'error'=>$error]];}
}
