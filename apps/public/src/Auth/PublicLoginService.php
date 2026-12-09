<?php
declare(strict_types=1);

namespace Sokna\PublicEdge\Auth;

use PDO;
use Throwable;

final class PublicLoginService
{
    public function __construct(
        private readonly PDO $pdo,
        private readonly AuthThrottle $throttle,
        private readonly PublicSessionStore $sessions,
        private readonly AuthSecurityAudit $audit,
    ) {
    }

    public function login(
        string $installationId,
        string $username,
        string $password,
        string $origin = '',
        string $correlationId = '',
        bool $remember = false,
    ): array {
        $installationId = trim($installationId);
        $username = trim($username);
        if ($installationId === '' || $username === '' || $password === '') {
            return ['ok' => false, 'error' => 'invalid_credentials', 'status' => 400];
        }

        $accountKey = AuthThrottle::accountKey($username);
        $originKey = AuthThrottle::originKey($origin);
        $installationKnown = $this->installationExists($installationId);

        if ($installationKnown) {
            $retryAfter = $this->throttle->retryAfter($installationId, $accountKey, $originKey);
            if ($retryAfter > 0) {
                $this->audit->record($installationId, null, 'login_throttled', $accountKey, $originKey, $correlationId, [
                    'retry_after' => $retryAfter,
                ]);
                return ['ok' => false, 'error' => 'too_many_attempts', 'status' => 429, 'retry_after' => $retryAfter];
            }
        }

        // An old credential must not issue a session AFTER a concurrent
        // authoritative snapshot has revoked it. Use the same lock order as sync.
        $issued=null;$row=null;
        $this->pdo->beginTransaction();
        try{
            $lock=$this->pdo->prepare('SELECT active,remote_enabled,authority_state FROM installations WHERE installation_id=? FOR UPDATE');
            $lock->execute([$installationId]);$installation=$lock->fetch(PDO::FETCH_ASSOC);
            if(is_array($installation)&&(bool)$installation['active']&&(bool)$installation['remote_enabled']&&$installation['authority_state']==='active'){
                $stmt=$this->pdo->prepare('SELECT projection_id,display_name,role,password_hash,capabilities_json,preparation_areas_json FROM auth_projections WHERE installation_id=? AND username=? AND active=1 LIMIT 1 FOR UPDATE');
                $stmt->execute([$installationId,$username]);$row=$stmt->fetch(PDO::FETCH_ASSOC);
                if(is_array($row)&&password_verify($password,(string)$row['password_hash'])){
                    $this->throttle->clear($installationId,$accountKey,$originKey);
                    $issued=$this->sessions->issue($installationId,(string)$row['projection_id'],$remember);
                    $this->audit->record($installationId,(string)$row['projection_id'],'login_succeeded',$accountKey,$originKey,$correlationId);
                }
            }
            $this->pdo->commit();
        }catch(Throwable $e){if($this->pdo->inTransaction())$this->pdo->rollBack();throw $e;}

        if ($issued===null) {
            if ($installationKnown) {
                $retryAfter = $this->throttle->registerFailure($installationId, $accountKey, $originKey);
                $this->audit->record($installationId, is_array($row) ? (string)($row['projection_id'] ?? '') : null, 'login_failed', $accountKey, $originKey, $correlationId, [
                    'blocked' => $retryAfter > 0,
                ]);
            }
            return ['ok' => false, 'error' => 'invalid_credentials', 'status' => 401];
        }

        return [
            'ok' => true,
            'status' => 200,
            'token' => (string)$issued['token'],
            'expires_in' => (int)$issued['expires_in'],
            'projection_id' => (string)$row['projection_id'],
            'display_name' => (string)($row['display_name'] ?? ''),
            'role' => (string)($row['role'] ?? ''),
            'capabilities' => self::decodeList((string)($row['capabilities_json'] ?? '[]')),
            'preparation_areas' => self::decodeList((string)($row['preparation_areas_json'] ?? '[]')),
        ];
    }

    private function installationExists(string $installationId): bool
    {
        $stmt = $this->pdo->prepare('SELECT 1 FROM installations WHERE installation_id=? LIMIT 1');
        $stmt->execute([$installationId]);
        return (bool)$stmt->fetchColumn();
    }

    private static function decodeList(string $json): array
    {
        $decoded = json_decode($json, true);
        return is_array($decoded) ? array_values(array_map('strval', $decoded)) : [];
    }
}
