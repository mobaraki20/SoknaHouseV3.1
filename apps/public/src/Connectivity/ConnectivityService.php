<?php
declare(strict_types=1);

namespace Sokna\PublicEdge\Connectivity;

use PDO;

final class ConnectivityService
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    public function heartbeat(
        string $installationId,
        string $localVersion,
        string $runtimeStatus,
        array $telemetry = [],
    ): void {
        $telemetryJson = json_encode(
            $telemetry,
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR,
        );
        $stmt = $this->pdo->prepare(
            'INSERT INTO installation_heartbeats(installation_id,local_version,runtime_status,telemetry_json,last_seen_at) ' .
            'VALUES(?,?,?,?,UTC_TIMESTAMP()) ' .
            'ON DUPLICATE KEY UPDATE local_version=VALUES(local_version),runtime_status=VALUES(runtime_status),' .
            'telemetry_json=VALUES(telemetry_json),last_seen_at=UTC_TIMESTAMP()'
        );
        $stmt->execute([
            trim($installationId),
            trim($localVersion),
            trim($runtimeStatus),
            $telemetryJson,
        ]);
    }

    /** Receipt freshness uses Public time and the current authority, not a Local wall clock. */
    public static function receiptAge(string $value,int $now): ?int
    {
        $epoch=$value!==''?(\Sokna\Shared\IranTime::epoch($value,'UTC')?:0):0;
        return $epoch>0&&$epoch<=$now+5?max(0,$now-$epoch):null;
    }

    /** Keep operational-route readiness separate from full end-to-end health. */
    public static function healthDecision(array $c,array $r,int $now): array
    {
        $epoch=(int)($c['authority_epoch']??0);
        $probe=is_array($r['last_terminal_probe']??null)?$r['last_terminal_probe']:[];
        $probeAge=self::receiptAge((string)($probe['updated_at']??''),$now);
        $payload=is_array($probe['result']??null)?$probe['result']:[];
        $probeValid=$epoch>0&&(int)($probe['authority_epoch']??0)===$epoch&&($probe['state']??'')==='committed'&&trim((string)($probe['error_code']??''))===''&&($payload['success']??false)===true&&($payload['kind']??'')==='diagnostics.ping'&&trim((string)($probe['request_id']??''))!==''&&hash_equals((string)$probe['request_id'],(string)($payload['probe_id']??''));
        $businessAge=null;
        foreach((array)($r['recent_terminal']??[]) as $row){
            if(!is_array($row)||$epoch<1||(int)($row['authority_epoch']??0)!==$epoch||($row['kind']??'')==='diagnostics.ping'||($row['state']??'')!=='committed'||trim((string)($row['error_code']??''))!=='')continue;
            $age=self::receiptAge((string)($row['updated_at']??''),$now);
            if($age!==null)$businessAge=$businessAge===null?$age:min($businessAge,$age);
        }
        $hbAge=self::receiptAge((string)($c['last_seen_at']??''),$now);
        $localFresh=($c['local_fresh']??false)===true&&$hbAge!==null&&$hbAge<=45;
        $queueAge=self::receiptAge((string)($r['oldest_queued_at']??''),$now);
        $stalled=(int)($r['claimed_stale']??0)>0||(int)($r['expired_due']??0)>0||((int)($r['queued']??0)>0&&($queueAge===null||$queueAge>45));
        $route=$localFresh&&$epoch>0&&empty($r['error'])&&!$stalled&&($c['remote_enabled']??false)===true&&($c['active']??false)===true;
        $probeFresh=$probeValid&&$probeAge!==null&&$probeAge<=120;
        $businessFresh=$businessAge!==null&&$businessAge<=120;
        $roundtrip=$probeFresh||$businessFresh;
        $runtime=($c['runtime_status']??'')==='observed_recently'&&($c['telemetry']['runtime_unresolved_failure']??null)===false;
        $proofAge=min($probeValid&&$probeAge!==null?$probeAge:PHP_INT_MAX,$businessAge??PHP_INT_MAX);
        $reason=!$localFresh?'heartbeat_unavailable':(!$route?'route_unavailable':(!$runtime?'runtime_unverified':(!$roundtrip?'round_trip_unverified':'ready')));
        return ['state'=>$localFresh?($reason==='ready'?'ok':'heartbeat_only'):($hbAge!==null&&$hbAge<=180?'degraded':'offline'),'health_reason'=>$reason,'heartbeat_age_seconds'=>$hbAge,'relay_probe_age_seconds'=>$probeAge,'relay_probe_fresh'=>$probeFresh,'relay_business_receipt_fresh'=>$businessFresh,'relay_business_receipt_age_seconds'=>$businessAge,'relay_round_trip_fresh'=>$roundtrip,'relay_probe_historical'=>$probeValid&&$probeAge!==null&&$probeAge<=86400,'operation_route_available'=>$route,'relay_stalled'=>$stalled,'relay_oldest_queued_age_seconds'=>$queueAge,'runtime_verified'=>$runtime,'diagnostic_probe_due'=>$route&&empty($r['probe_error'])&&$proofAge>=90];
    }

    public function status(string $installationId, int $freshSeconds = 45): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT i.active,i.remote_enabled,i.authority_epoch,h.local_version,h.runtime_status,h.telemetry_json,h.last_seen_at ' .
            'FROM installations i LEFT JOIN installation_heartbeats h ON h.installation_id=i.installation_id ' .
            'WHERE i.installation_id=? LIMIT 1'
        );
        $stmt->execute([trim($installationId)]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            return [
                'known' => false,
                'active' => false,
                'remote_enabled' => false,
                'local_fresh' => false,
                'last_seen_at' => '',
                'local_version' => '',
                'runtime_status' => '',
                'telemetry' => [],
            ];
        }

        $lastSeen = (string)($row['last_seen_at'] ?? '');
        $lastSeenEpoch = $lastSeen !== '' ? (\Sokna\Shared\IranTime::epoch($lastSeen,'UTC') ?: 0) : 0;
        $fresh = max(10, $freshSeconds);
        $telemetry = json_decode((string)($row['telemetry_json'] ?? '[]'), true);

        return [
            'known' => true,
            'active' => (bool)($row['active'] ?? false),
            'remote_enabled' => (bool)($row['remote_enabled'] ?? false),
            'local_fresh' => $lastSeenEpoch >= time() - $fresh && $lastSeenEpoch <= time() + 5,
            'authority_epoch' => (int)($row['authority_epoch'] ?? 0),
            'last_seen_at' => $lastSeen,
            'local_version' => (string)($row['local_version'] ?? ''),
            'runtime_status' => (string)($row['runtime_status'] ?? ''),
            'telemetry' => is_array($telemetry) ? $telemetry : [],
        ];
    }
}
