<?php
declare(strict_types=1);

namespace Sokna\PublicEdge\Http;

use Sokna\PublicEdge\Core\Bootstrap;

final class AuthHttpAdapter
{
    public function __construct(private readonly Bootstrap $core)
    {
    }

    public function projectionSync(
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
        // A missing/malformed collection must not be interpreted as an
        // authoritative empty set (which intentionally revokes every user).
        if (!is_array($body['projections'] ?? null) || !array_is_list($body['projections']))
            return ['status' => 400, 'body' => ['ok' => false, 'error' => 'invalid_projections']];
        $rows = $body['projections'];
        $hasEpoch=array_key_exists('auth_snapshot_epoch',$body);$hasSequence=array_key_exists('auth_snapshot_sequence',$body);
        if($hasEpoch!==$hasSequence||($hasEpoch&&(!is_int($body['auth_snapshot_epoch'])||!is_int($body['auth_snapshot_sequence'])||$body['auth_snapshot_epoch']<1||$body['auth_snapshot_sequence']<1)))
            return ['status'=>400,'body'=>['ok'=>false,'error'=>'invalid_auth_snapshot_order']];
        try{
            $count=$this->core->authProjections()->sync((string)$verification['installation_id'],$rows,(int)$verification['authority_epoch'],$hasEpoch?$body['auth_snapshot_epoch']:null,$hasSequence?$body['auth_snapshot_sequence']:null);
        }catch(\RuntimeException $e){
            if(in_array($e->getMessage(),['auth_snapshot_epoch_mismatch','auth_snapshot_order_required','auth_snapshot_stale','auth_snapshot_conflict'],true))return ['status'=>409,'body'=>['ok'=>false,'error'=>$e->getMessage()]];
            throw $e;
        }
        return ['status'=>200,'body'=>['ok'=>true,'synced'=>$count]+($hasSequence?['auth_snapshot_sequence'=>$body['auth_snapshot_sequence']]:[])];
    }

    public function login(string $rawBody, string $origin = '', string $correlationId = ''): array
    {
        $body = json_decode($rawBody, true);
        if (!is_array($body)) return ['status' => 400, 'body' => ['ok' => false, 'error' => 'invalid_json']];
        $result = $this->core->loginService()->login(
            (string)($body['installation_id'] ?? ''),
            (string)($body['username'] ?? ''),
            (string)($body['password'] ?? ''),
            $origin,
            $correlationId,
        );
        $status = (int)($result['status'] ?? 500);
        unset($result['status']);
        return ['status' => $status, 'body' => $result];
    }
}
