<?php
declare(strict_types=1);

namespace Sokna\PublicEdge\Http;

use Sokna\PublicEdge\Core\Bootstrap;

final class RealtimeHttpAdapter
{
    public function __construct(private readonly Bootstrap $core)
    {
    }

    public function enqueue(string $sessionToken, string $rawBody): array
    {
        $session = $this->core->publicSessions()->resolve($sessionToken);
        if (!is_array($session)) return ['status' => 401, 'body' => ['ok' => false, 'error' => 'unauthorized']];
        $body = json_decode($rawBody, true);
        if (!is_array($body)) return ['status' => 400, 'body' => ['ok' => false, 'error' => 'invalid_json']];
        // Optional expectations used by durable device intents. Legacy clients
        // without them keep their existing contract. Compare before the service
        // assigns the authoritative actor; never allow a stale tab to resubmit
        // another account's original device command with a new session cookie.
        if (!self::matchesExpectedOwner($session,$body['expected_installation_id']??null,$body['expected_projection_id']??null,
            array_key_exists('expected_installation_id',$body)||array_key_exists('expected_projection_id',$body)))
            return ['status'=>409,'body'=>['ok'=>false,'error'=>'device_session_changed']];
        unset($body['expected_installation_id'],$body['expected_projection_id']);
        return $this->core->realtime()->enqueue($session, $body);
    }

    public function result(string $sessionToken, string $requestId, mixed $expectedInstallationId=null, mixed $expectedProjectionId=null): array
    {
        $session = $this->core->publicSessions()->resolve($sessionToken);
        if (!is_array($session)) return ['status' => 401, 'body' => ['ok' => false, 'error' => 'unauthorized']];
        if (!self::matchesExpectedOwner($session,$expectedInstallationId,$expectedProjectionId,$expectedInstallationId!==null||$expectedProjectionId!==null))
            return ['status'=>409,'body'=>['ok'=>false,'error'=>'device_session_changed']];
        return $this->core->realtime()->result($session, $requestId);
    }

    public static function matchesExpectedOwner(array $session,mixed $installation,mixed $projection,bool $provided): bool
    {
        return !$provided || (is_string($installation)&&$installation!==''&&is_string($projection)&&$projection!==''
            &&hash_equals((string)($session['installation_id']??''),$installation)
            &&hash_equals((string)($session['projection_id']??''),$projection));
    }

    public function exchange(
        string $installationId,
        string $method,
        string $path,
        string $timestamp,
        string $nonce,
        string $signature,
        string $rawBody,
    ): array {
        $verification=$this->core->signedLocalRequests()->verify(
            $installationId,$method,$path,$timestamp,$nonce,$rawBody,$signature,
        );
        if(($verification['ok']??false)!==true)return ['status'=>(int)$verification['status'],'body'=>['ok'=>false,'error'=>(string)$verification['error']]];
        $body=json_decode($rawBody,true);
        if(!is_array($body))return ['status'=>400,'body'=>['ok'=>false,'error'=>'invalid_json']];
        return $this->core->realtime()->exchange((string)$verification['installation_id'],$body);
    }

    public function claim(
        string $installationId,
        string $method,
        string $path,
        string $timestamp,
        string $nonce,
        string $signature,
        string $rawBody,
    ): array {
        $verification = $this->core->signedLocalRequests()->verify(
            $installationId,
            $method,
            $path,
            $timestamp,
            $nonce,
            $rawBody,
            $signature,
        );
        if (($verification['ok'] ?? false) !== true) {
            return ['status' => (int)$verification['status'], 'body' => ['ok' => false, 'error' => (string)$verification['error']]];
        }
        $body = json_decode($rawBody, true);
        if (!is_array($body)) return ['status' => 400, 'body' => ['ok' => false, 'error' => 'invalid_json']];
        return $this->core->realtime()->claim(
            (string)$verification['installation_id'],
            (int)($body['lease_seconds'] ?? 20),
            (int)($body['wait_ms'] ?? 0),
        );
    }

    public function ack(
        string $installationId,
        string $method,
        string $path,
        string $timestamp,
        string $nonce,
        string $signature,
        string $rawBody,
    ): array {
        $verification = $this->core->signedLocalRequests()->verify(
            $installationId,
            $method,
            $path,
            $timestamp,
            $nonce,
            $rawBody,
            $signature,
        );
        if (($verification['ok'] ?? false) !== true) {
            return ['status' => (int)$verification['status'], 'body' => ['ok' => false, 'error' => (string)$verification['error']]];
        }
        $body = json_decode($rawBody, true);
        if (!is_array($body)) return ['status' => 400, 'body' => ['ok' => false, 'error' => 'invalid_json']];
        return $this->core->realtime()->ack((string)$verification['installation_id'], $body);
    }
}
