<?php
declare(strict_types=1);

namespace Sokna\PublicEdge\Auth;

use PDO;
use RuntimeException;
use Throwable;

final class AuthProjectionService
{
    public function __construct(private readonly PDO $pdo){}

    /**
     * Apply one authoritative Local projection set for an installation.
     * Existing sessions survive an identical projection refresh, but are revoked
     * whenever identity/password/capabilities/areas/version/active state changes.
     */
    public function sync(string $installationId,array $rows,?int $verifiedEpoch=null,?int $snapshotEpoch=null,?int $sequence=null): int
    {
        $installationId=trim($installationId);
        if($installationId==='')throw new RuntimeException('installation_id is required');

        // Local users have a VARCHAR(80) username. Reserve longer names for
        // retired projection rows so their stable identity and UI preferences
        // survive a rename or a later reactivation. Never let a username
        // collision update a different projection_id through a secondary key.
        if(!array_is_list($rows))throw new RuntimeException('invalid_projection_set');
        $incoming=[];
        foreach($rows as $row){
            if(!is_array($row))throw new RuntimeException('invalid_projection_row');
            $id=trim((string)($row['projection_id']??''));
            $name=trim((string)($row['username']??''));
            if($id===''||mb_strlen($id,'UTF-8')>96||$name===''||mb_strlen($name,'UTF-8')>80||
               (string)($row['password_hash']??'')===''||isset($incoming[$id]))
                throw new RuntimeException('invalid_projection_identity');
            $incoming[$id]=$name;
        }
        $this->pdo->beginTransaction();
        try{
            $lock=$this->pdo->prepare('SELECT authority_epoch,authority_state,active,revoked_at FROM installations WHERE installation_id=? FOR UPDATE');
            $lock->execute([$installationId]);$installation=$lock->fetch(PDO::FETCH_ASSOC);
            if(!is_array($installation)||!(bool)$installation['active']||!empty($installation['revoked_at']))throw new RuntimeException('unknown_installation');
            $epoch=(int)$installation['authority_epoch'];
            if(($verifiedEpoch!==null&&$verifiedEpoch!==$epoch)||$installation['authority_state']==='reenroll_pending')throw new RuntimeException('auth_snapshot_epoch_mismatch');
            $q=$this->pdo->prepare('SELECT authority_epoch,sequence_no,payload_hash FROM auth_snapshot_watermarks WHERE installation_id=? FOR UPDATE');
            $q->execute([$installationId]);$watermark=$q->fetch(PDO::FETCH_ASSOC);
            $ordered=$snapshotEpoch!==null||$sequence!==null;
            $digest='';
            if(!$ordered){
                // Public-first upgrade permits old Local only before its first
                // ordered publication; never silently downgrade afterward.
                if(is_array($watermark))throw new RuntimeException('auth_snapshot_order_required');
            }else{
                if($snapshotEpoch!==$epoch||$verifiedEpoch!==$epoch||$sequence===null||$sequence<1)throw new RuntimeException('auth_snapshot_epoch_mismatch');
                $digest=\Sokna\PublicEdge\Core\CanonicalJson::sha256($rows);
                if(is_array($watermark)){
                    $lastEpoch=(int)$watermark['authority_epoch'];$last=(int)$watermark['sequence_no'];
                    if($lastEpoch>$epoch||($lastEpoch===$epoch&&$sequence<$last))throw new RuntimeException('auth_snapshot_stale');
                    if($lastEpoch===$epoch&&$sequence===$last){
                        if(!hash_equals((string)$watermark['payload_hash'],$digest))throw new RuntimeException('auth_snapshot_conflict');
                        $this->pdo->commit();return count($rows);
                    }
                }
            }
            $existing=[];
            $q=$this->pdo->prepare('SELECT projection_id,username,display_name,role,password_hash,capabilities_json,preparation_areas_json,lan_base_url,lan_token,lan_token_expires_at,projection_version,active FROM auth_projections WHERE installation_id=? FOR UPDATE');
            $q->execute([$installationId]);
            foreach($q->fetchAll(PDO::FETCH_ASSOC) as $row)$existing[(string)$row['projection_id']]=$row;

            // Vacate only changed/retired names before assigning new ones. An
            // invalid duplicate in the incoming set will fail the unique key
            // and roll back the entire transaction, including session changes.
            $retire=$this->pdo->prepare('UPDATE auth_projections SET username=?,active=0 WHERE installation_id=? AND BINARY projection_id=BINARY ?');
            foreach($existing as $id=>$before){
                if(isset($incoming[$id])&&$incoming[$id]===(string)$before['username'])continue;
                $retire->execute(['sokna_internal_retired_projection_'.hash('sha384',(string)$id),$installationId,$id]);
            }
            $this->pdo->prepare('UPDATE auth_projections SET active=0 WHERE installation_id=?')->execute([$installationId]);
            $seen=[];$count=0;
            foreach($rows as $row){
                $projectionId=trim((string)($row['projection_id']??''));$username=trim((string)($row['username']??''));
                $displayName=trim((string)($row['display_name']??$username));$role=trim((string)($row['role']??''));
                $passwordHash=(string)($row['password_hash']??'');
                $capList=is_array($row['capabilities']??null)?array_values(array_map('strval',$row['capabilities'])):[];sort($capList,SORT_STRING);
                $areaList=is_array($row['preparation_areas']??null)?array_values(array_map('strval',$row['preparation_areas'])):[];sort($areaList,SORT_STRING);
                $capabilities=json_encode($capList,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR);
                $areas=json_encode($areaList,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR);
                $lanBase=trim((string)($row['lan_base_url']??''));$lanToken=trim((string)($row['lan_token']??''));$lanExpires=trim((string)($row['lan_token_expires_at']??''));$lanExpiresSql=$lanExpires!==''?(($ts=strtotime($lanExpires))!==false?gmdate('Y-m-d H:i:s',$ts):null):null;
                $version=max(1,(int)($row['projection_version']??1));$active=!empty($row['active'])?1:0;

                $before=$existing[$projectionId]??null;
                $changed=!is_array($before)
                    ||(string)$before['username']!==$username
                    ||(string)$before['display_name']!==$displayName
                    ||(string)$before['role']!==$role
                    ||!hash_equals((string)$before['password_hash'],$passwordHash)
                    ||self::canonicalListJson((string)$before['capabilities_json'])!==$capabilities
                    ||self::canonicalListJson((string)$before['preparation_areas_json'])!==$areas
                    ||(int)$before['projection_version']!==$version
                    ||(int)$before['active']!==$active;

                $values=[$username,$displayName,$role,$passwordHash,$capabilities,$areas,$lanBase!==''?$lanBase:null,$lanToken!==''?$lanToken:null,$lanExpiresSql,$version,$active];
                if(is_array($before)){
                    $stmt=$this->pdo->prepare('UPDATE auth_projections SET username=?,display_name=?,role=?,password_hash=?,capabilities_json=?,preparation_areas_json=?,lan_base_url=?,lan_token=?,lan_token_expires_at=?,projection_version=?,active=? WHERE installation_id=? AND BINARY projection_id=BINARY ?');
                    $stmt->execute([...$values,$installationId,$projectionId]);
                }else{
                    $stmt=$this->pdo->prepare('INSERT INTO auth_projections(installation_id,projection_id,username,display_name,role,password_hash,capabilities_json,preparation_areas_json,lan_base_url,lan_token,lan_token_expires_at,projection_version,active) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?)');
                    $stmt->execute([$installationId,$projectionId,...$values]);
                }
                if($changed)$this->pdo->prepare('DELETE FROM public_sessions WHERE installation_id=? AND projection_id=?')->execute([$installationId,$projectionId]);
                $seen[$projectionId]=true;$count++;
            }

            foreach($existing as $projectionId=>$before){
                if(!isset($seen[$projectionId]))$this->pdo->prepare('DELETE FROM public_sessions WHERE installation_id=? AND projection_id=?')->execute([$installationId,$projectionId]);
            }
            if($ordered)$this->pdo->prepare('INSERT INTO auth_snapshot_watermarks(installation_id,authority_epoch,sequence_no,payload_hash) VALUES(?,?,?,?) ON DUPLICATE KEY UPDATE authority_epoch=VALUES(authority_epoch),sequence_no=VALUES(sequence_no),payload_hash=VALUES(payload_hash)')->execute([$installationId,$epoch,$sequence,$digest]);
            $this->pdo->commit();return $count;
        }catch(Throwable $e){if($this->pdo->inTransaction())$this->pdo->rollBack();throw $e;}
    }

    private static function canonicalListJson(string $json): string
    {
        $v=json_decode($json,true);$list=is_array($v)?array_values(array_map('strval',$v)):[];sort($list,SORT_STRING);
        return json_encode($list,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR);
    }
}
