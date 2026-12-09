<?php
declare(strict_types=1);
namespace Sokna\PublicEdge\Maintenance;

use PDO;
use RuntimeException;
use Throwable;

/**
 * Schema-attested, one-time operational-data clear. No arbitrary table name comes
 * from the browser. Requires a separately fenced write surface at the coordinator.
 * No TRUNCATE, schema migration, DROP, or dependency cascade is used.
 */
final class GoLiveResetEngine
{
    public function __construct(private readonly PDO $pdo,private readonly string $policyPath){}

    public function inspect(string $installationId): array
    {
        if(preg_match('/^[A-Za-z0-9._:-]{1,96}$/D',$installationId)!==1)throw new RuntimeException('GOLIVE_INSTALLATION_INVALID');
        $policy=$this->policy();$schema=(string)$this->pdo->query('SELECT DATABASE()')->fetchColumn();
        if($schema==='')throw new RuntimeException('GOLIVE_DATABASE_NOT_SELECTED');
        $rows=$this->pdo->query("SELECT TABLE_NAME,ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_TYPE='BASE TABLE' ORDER BY TABLE_NAME")->fetchAll(PDO::FETCH_ASSOC);
        $actual=[];
        foreach($rows as $row){
            $name=(string)$row['TABLE_NAME'];
            if(!preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/D',$name))throw new RuntimeException('GOLIVE_UNSAFE_TABLE_NAME');
            if(strtoupper((string)$row['ENGINE'])!=='INNODB')throw new RuntimeException('GOLIVE_TRANSACTIONAL_ENGINE_REQUIRED');
            $actual[$name]=true;
        }
        $missing=array_diff(array_keys($policy),array_keys($actual));
        $unexpected=array_diff(array_keys($actual),array_keys($policy));
        if($missing||$unexpected)throw new RuntimeException('GOLIVE_SCHEMA_MISMATCH');
        $refs=$this->pdo->query("SELECT TABLE_NAME,REFERENCED_TABLE_NAME FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA=DATABASE() AND REFERENCED_TABLE_NAME IS NOT NULL")->fetchAll(PDO::FETCH_ASSOC);
        foreach($refs as $ref){
            $child=(string)$ref['TABLE_NAME'];$parent=(string)$ref['REFERENCED_TABLE_NAME'];
            if(!isset($policy[$child],$policy[$parent]))throw new RuntimeException('GOLIVE_UNKNOWN_FOREIGN_KEY');
            if($policy[$child]==='PRESERVE'&&$policy[$parent]==='CLEAR')throw new RuntimeException('GOLIVE_PRESERVED_REFERENCE_TO_CLEARED_DATA');
        }
        $counts=[];
        foreach($policy as $name=>$action){$counts[$name]=['action'=>$action,'rows'=>$this->countRows($name,$installationId)];}
        return ['surface'=>'public','schema_fingerprint'=>hash('sha256',$schema.'|'.implode(',',array_keys($actual))),'policy_sha256'=>hash_file('sha256',$this->policyPath),'table_count'=>count($actual),'counts'=>$counts,'safe_schema'=>true];
    }

    /** @return array<string,int> */
    public function execute(string $installationId):array
    {
        $this->inspect($installationId); // fail closed before any write
        $policy=$this->policy();$preservedBefore=$this->fingerprints($policy,$installationId);
        $deleted=[];$foreignKeysDisabled=false;
        try{
            $this->pdo->exec('SET SESSION innodb_lock_wait_timeout=5');
            $this->pdo->beginTransaction();
            $lock=$this->pdo->prepare('SELECT authority_epoch,authority_state,active,revoked_at FROM installations WHERE installation_id=? FOR UPDATE');
            $lock->execute([$installationId]);$installation=$lock->fetch(PDO::FETCH_ASSOC);
            if(!is_array($installation)||!(bool)$installation['active']||!empty($installation['revoked_at'])||$installation['authority_state']!=='active')throw new RuntimeException('GOLIVE_PUBLIC_NOT_ACTIVE');
            $oldEpoch=max(1,(int)$installation['authority_epoch']);
            $newEpoch=$oldEpoch+1;
            $freeze=$this->pdo->prepare("UPDATE installations SET remote_enabled=0,order_intake_enabled=0,authority_state='resync_required',authority_epoch_required=1,authority_epoch=?,authority_changed_at=UTC_TIMESTAMP(6) WHERE installation_id=?");
            $freeze->execute([$newEpoch,$installationId]);
            // Every referencing table is either also cleared or preserved with no
            // references to cleared parents. FK checks may be suspended only on this
            // dedicated transaction connection, then always restored.
            $this->pdo->exec('SET FOREIGN_KEY_CHECKS=0');$foreignKeysDisabled=true;
            foreach($policy as $name=>$action)if($action==='CLEAR'){
                $stmt=$this->pdo->prepare('DELETE FROM `'.$name.'` WHERE installation_id=?');$stmt->execute([$installationId]);$n=$stmt->rowCount();
                if($n===false)throw new RuntimeException('GOLIVE_DELETE_FAILED');
                $deleted[$name]=$n;
            }
            $this->pdo->exec('SET FOREIGN_KEY_CHECKS=1');$foreignKeysDisabled=false;
            if($preservedBefore!==$this->fingerprints($policy,$installationId))throw new RuntimeException('GOLIVE_PRESERVED_DATA_CHANGED');
            foreach($deleted as $name=>$n){if($this->countRows($name,$installationId)!==0)throw new RuntimeException('GOLIVE_RESIDUAL_DATA');}
            $this->pdo->commit();
        }catch(Throwable $e){
            if($foreignKeysDisabled){try{$this->pdo->exec('SET FOREIGN_KEY_CHECKS=1');}catch(Throwable){}}
            if($this->pdo->inTransaction())$this->pdo->rollBack();
            throw $e;
        }
        return ['deleted'=>$deleted,'new_epoch'=>$newEpoch,'remote_paused'=>true];
    }

    private function policy():array
    {
        $raw=file_get_contents($this->policyPath);
        if(!is_string($raw))throw new RuntimeException('GOLIVE_POLICY_MISSING');
        $p=json_decode($raw,true,512,JSON_THROW_ON_ERROR);
        if(($p['format']??'')!=='sokna-golive-cleanup-v1'||($p['surface']??'')!=='public'||!is_array($p['actions']??null)||count($p['actions'])!==23)throw new RuntimeException('GOLIVE_POLICY_INVALID');
        $a=$p['actions'];ksort($a);
        foreach($a as $k=>$v)if(!is_string($k)||!preg_match('/^[a-z_]+$/D',$k)||!in_array($v,['PRESERVE','CLEAR'],true))throw new RuntimeException('GOLIVE_POLICY_INVALID_ACTION');
        foreach(['auth_snapshot_watermarks','installations','auth_projections','guest_publish_revisions','guest_active_revisions'] as $required)if(($a[$required]??null)!=='PRESERVE')throw new RuntimeException('GOLIVE_PROTECTED_TABLE_POLICY_INVALID');
        return $a;
    }

    private function filter(string $table,string $installationId):array
    {
        if($table==='schema_migrations')return ['sql'=>'','args'=>[]];
        return $table==='installation_takeovers'
            ? ['sql'=>'WHERE old_installation_id=? OR new_installation_id=?','args'=>[$installationId,$installationId]]
            : ['sql'=>'WHERE installation_id=?','args'=>[$installationId]];
    }

    private function countRows(string $table,string $installationId):int
    {
        $filter=$this->filter($table,$installationId);$stmt=$this->pdo->prepare('SELECT COUNT(*) FROM `'.$table.'` '.$filter['sql']);$stmt->execute($filter['args']);return (int)$stmt->fetchColumn();
    }

    private function fingerprints(array $policy,string $installationId):array
    {
        $out=[];
        foreach($policy as $table=>$action){if($action!=='PRESERVE'||$table==='installations')continue;
            $keys=$this->pdo->prepare("SELECT COLUMN_NAME FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? AND CONSTRAINT_NAME='PRIMARY' ORDER BY ORDINAL_POSITION");
            $keys->execute([$table]);$columns=$keys->fetchAll(PDO::FETCH_COLUMN);
            if(!$columns)throw new RuntimeException('GOLIVE_PRESERVED_TABLE_REQUIRES_PRIMARY_KEY');
            foreach($columns as $column)if(!preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*$/D',(string)$column))throw new RuntimeException('GOLIVE_PRIMARY_KEY_INVALID');
            $filter=$this->filter($table,$installationId);$stmt=$this->pdo->prepare('SELECT * FROM `'.$table.'` '.$filter['sql'].' ORDER BY '.implode(',',array_map(static fn($col)=>'`'.$col.'`',$columns)));$stmt->execute($filter['args']);
            $h=hash_init('sha256');$num=0;
            while($row=$stmt->fetch(PDO::FETCH_ASSOC)){
                if(++$num>200000)throw new RuntimeException('GOLIVE_PRESERVED_SNAPSHOT_LIMIT');
                hash_update($h,serialize($row));
            }
            $out[$table]=[$num,hash_final($h)];
        }
        return $out;
    }
}
