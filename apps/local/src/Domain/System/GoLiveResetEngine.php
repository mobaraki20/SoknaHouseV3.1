<?php
declare(strict_types=1);
namespace Sokna\Local\Domain\System;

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

    public function inspect(): array
    {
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
        foreach($policy as $name=>$action){$counts[$name]=['action'=>$action,'rows'=>(int)$this->pdo->query('SELECT COUNT(*) FROM `'.$name.'`')->fetchColumn()];}
        return ['surface'=>'local','schema_fingerprint'=>hash('sha256',$schema.'|'.implode(',',array_keys($actual))),'policy_sha256'=>hash_file('sha256',$this->policyPath),'table_count'=>count($actual),'counts'=>$counts,'safe_schema'=>true];
    }

    /** @return array<string,int> */
    public function execute(string $installationId,int $newEpoch):array
    {
        $this->inspect(); // fail closed before any write
        if(!preg_match('/^[A-Za-z0-9._:-]{1,96}$/D',$installationId) || $newEpoch<2)throw new RuntimeException('GOLIVE_AUTHORITY_INVALID');
        $policy=$this->policy();$preservedBefore=$this->fingerprints($policy);
        $deleted=[];$foreignKeysDisabled=false;
        try{
            $this->pdo->exec('SET SESSION innodb_lock_wait_timeout=5');
            $this->pdo->beginTransaction();
            $epochRow=$this->pdo->prepare('SELECT authority_epoch,phase FROM public_authority_state WHERE installation_id=? FOR UPDATE');$epochRow->execute([$installationId]);$state=$epochRow->fetch(PDO::FETCH_ASSOC);
            if(!is_array($state)||$newEpoch!==(int)$state['authority_epoch']+1||!in_array($state['phase'],['active','reenroll_required'],true))throw new RuntimeException('GOLIVE_LOCAL_AUTHORITY_EPOCH_MISMATCH');
            $transition=$this->pdo->prepare("UPDATE public_authority_state SET authority_epoch=?,phase='resync_required',reason='go_live_reset',reenrolled_at=UTC_TIMESTAMP(6),activated_at=NULL WHERE installation_id=?");
            $transition->execute([$newEpoch,$installationId]);
            // Every referencing table is either also cleared or preserved with no
            // references to cleared parents. FK checks may be suspended only on this
            // dedicated transaction connection, then always restored.
            $this->pdo->exec('SET FOREIGN_KEY_CHECKS=0');$foreignKeysDisabled=true;
            foreach($policy as $name=>$action)if($action==='CLEAR'){
                $n=$this->pdo->exec('DELETE FROM `'.$name.'`');
                if($n===false)throw new RuntimeException('GOLIVE_DELETE_FAILED');
                $deleted[$name]=$n;
            }
            $this->pdo->exec('SET FOREIGN_KEY_CHECKS=1');$foreignKeysDisabled=false;
            if($preservedBefore!==$this->fingerprints($policy))throw new RuntimeException('GOLIVE_PRESERVED_DATA_CHANGED');
            foreach($deleted as $name=>$n){if((int)$this->pdo->query('SELECT COUNT(*) FROM `'.$name.'`')->fetchColumn()!==0)throw new RuntimeException('GOLIVE_RESIDUAL_DATA');}
            $this->pdo->commit();
        }catch(Throwable $e){
            if($foreignKeysDisabled){try{$this->pdo->exec('SET FOREIGN_KEY_CHECKS=1');}catch(Throwable){}}
            if($this->pdo->inTransaction())$this->pdo->rollBack();
            throw $e;
        }
        return $deleted;
    }

    /**
     * Initiate a resumable, explicitly fenced one-time cleanup. This method is
     * read-only: the coordinator persists the returned state BEFORE the first
     * chunk is ever deleted. Do not use for an unfenced ordinary application.
     */
    public function beginBatched(string $installationId, int $newEpoch): array
    {
        $inspection = $this->inspect();
        if (preg_match('/^[A-Za-z0-9._:-]{1,96}$/D', $installationId) !== 1 || $newEpoch < 2) {
            throw new RuntimeException('GOLIVE_AUTHORITY_INVALID');
        }
        $this->requireLocalEpoch($installationId, $newEpoch - 1);
        $policy = $this->policy();
        return [
            'format' => 'sokna-golive-local-resumable-v1',
            'policy_sha256' => $inspection['policy_sha256'],
            'schema_fingerprint' => $inspection['schema_fingerprint'],
            'preserved_before' => $this->fingerprints($policy),
            // Use the pre-clear snapshot for human-readable totals; after a
            // network loss, the same chunk may be safely replayed and the
            // number of committed DELETE rows is not a reliable audit total.
            'initial_counts' => array_map(static fn(array $row): int => $row['rows'],
                array_filter($inspection['counts'], static fn(array $row): bool => $row['action'] === 'CLEAR')),
            'table_index' => 0,
            'deleted' => [],
            'chunks' => 0,
        ];
    }

    /**
     * Execute at most 12 bounded chunks per HTTP request. Every DELETE is its
     * own transaction; the coordinator persists the returned cursor. If PHP
     * exits after COMMIT but before cursor persistence, replay deletes only
     * remaining rows and never repeats Public clearance or increments epoch.
     *
     * A pending marker blocks all business Web routes while this runs.
     * The Public side was already fenced by the coordinator.
     */
    public function advanceBatched(string $installationId, int $newEpoch, array $state): array
    {
        $policy = $this->policy();
        $names = array_keys(array_filter($policy, static fn(string $action): bool => $action === 'CLEAR'));
        if (($state['format'] ?? null) !== 'sokna-golive-local-resumable-v1' ||
            !hash_equals((string)hash_file('sha256', $this->policyPath), (string)($state['policy_sha256'] ?? '')) ||
            !is_array($state['preserved_before'] ?? null) || !is_array($state['deleted'] ?? null) ||
            !is_int($state['table_index'] ?? null) || $state['table_index'] < 0 ||
            $state['table_index'] > count($names) ||
            !is_int($state['chunks'] ?? null) || $state['chunks'] < 0 ||
            ($state['schema_fingerprint'] ?? '') !== $this->schemaFingerprintOnly($policy)) {
            throw new RuntimeException('GOLIVE_BATCH_STATE_INVALID');
        }
        $this->requireLocalEpoch($installationId, $newEpoch - 1);
        $this->pdo->exec('SET SESSION innodb_lock_wait_timeout=5');
        $done = 0;
        $rowLimit = 1500;
        while ($done < 12 && $state['table_index'] < count($names)) {
            $table = $names[$state['table_index']]; // exclusively from fixed, checked policy
            $disabled = false;
            try {
                $this->pdo->beginTransaction();
                $this->pdo->exec('SET FOREIGN_KEY_CHECKS=0');
                $disabled = true;
                $n = $this->pdo->exec('DELETE FROM `'.$table.'` LIMIT '.$rowLimit);
                if ($n === false) throw new RuntimeException('GOLIVE_DELETE_FAILED');
                $this->pdo->exec('SET FOREIGN_KEY_CHECKS=1');
                $disabled = false;
                $this->pdo->commit();
            } catch (Throwable $e) {
                if ($disabled) { try {$this->pdo->exec('SET FOREIGN_KEY_CHECKS=1');} catch (Throwable) {} }
                if ($this->pdo->inTransaction()) $this->pdo->rollBack();
                throw $e;
            }
            $state['deleted'][$table] = (int)($state['deleted'][$table] ?? 0) + $n;
            $state['chunks']++;
            $done++;
            if ($n < $rowLimit) $state['table_index']++;
        }
        if ($state['table_index'] < count($names)) {
            return ['completed' => false, 'state' => $state, 'cleared_tables' => $state['table_index'], 'total_tables' => count($names)];
        }
        // Verify every CLEAR table is empty and every PRESERVE table has the
        // same rows before advancing the Local authority epoch (once only).
        $verification = $this->inspect();
        if ($verification['schema_fingerprint'] !== $state['schema_fingerprint'])
            throw new RuntimeException('GOLIVE_BATCH_SCHEMA_DRIFT');
        // The projection outbox is alphabetically earlier than several CLEAR
        // sources (staff_consumptions, table_sessions, waiter_calls, etc.).
        // DELETE triggers on those later sources enqueue fresh invalidations.
        // Reconcile the outbox ONLY after every source table is cleared, and
        // only when every OTHER CLEAR table is already empty. No new operation,
        // policy change, FK bypass, or Public deletion is permitted here.
        $outboxRows = 0;
        if (($policy['public_projection_outbox'] ?? null) !== 'CLEAR')
            throw new RuntimeException('GOLIVE_OUTBOX_POLICY_INVALID');
        foreach ($verification['counts'] as $name => $record) {
            if ($record['action'] !== 'CLEAR' || $record['rows'] === 0) continue;
            if ($name === 'public_projection_outbox') {
                $outboxRows = (int)$record['rows'];
                continue;
            }
            throw new RuntimeException('GOLIVE_RESIDUAL_DATA');
        }
        if ($state['preserved_before'] !== $this->fingerprints($policy))
            throw new RuntimeException('GOLIVE_PRESERVED_DATA_CHANGED');
        if ($outboxRows > 0) {
            // One bounded, atomic tail deletion per call. If the HTTP process
            // dies after COMMIT but before the cursor marker is persisted,
            // replay from the same state is safe. Never treat this as finished
            // until a subsequent full inspection observes a genuinely empty
            // outbox, all other CLEAR tables empty, and PRESERVE hashes equal.
            $this->pdo->beginTransaction();
            try {
                $removed = $this->pdo->exec('DELETE FROM `public_projection_outbox` LIMIT 1500');
                if ($removed === false) throw new RuntimeException('GOLIVE_OUTBOX_TAIL_DELETE_FAILED');
                $this->pdo->commit();
            } catch (Throwable $e) {
                if ($this->pdo->inTransaction()) $this->pdo->rollBack();
                throw $e;
            }
            $state['deleted']['public_projection_outbox'] =
                (int)($state['deleted']['public_projection_outbox'] ?? 0) + $removed;
            $state['chunks']++;
            return [
                'completed' => false, 'state' => $state,
                'cleared_tables' => count($names), 'total_tables' => count($names),
            ];
        }
        try {
            $this->pdo->beginTransaction();
            $row = $this->pdo->prepare('SELECT authority_epoch,phase FROM public_authority_state WHERE installation_id=? FOR UPDATE');
            $row->execute([$installationId]);
            $current = $row->fetch(PDO::FETCH_ASSOC);
            if (!is_array($current) || (int)$current['authority_epoch'] !== $newEpoch - 1 ||
                !in_array($current['phase'], ['active', 'reenroll_required'], true))
                throw new RuntimeException('GOLIVE_LOCAL_AUTHORITY_EPOCH_MISMATCH');
            $stmt = $this->pdo->prepare("UPDATE public_authority_state SET authority_epoch=?,phase='resync_required',reason='go_live_reset',reenrolled_at=UTC_TIMESTAMP(6),activated_at=NULL WHERE installation_id=?");
            $stmt->execute([$newEpoch, $installationId]);
            if ($stmt->rowCount() !== 1) throw new RuntimeException('GOLIVE_LOCAL_AUTHORITY_EPOCH_MISMATCH');
            $this->pdo->commit();
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            throw $e;
        }
        return ['completed' => true, 'state' => $state, 'cleared_tables' => count($names), 'total_tables' => count($names)];
    }

    private function requireLocalEpoch(string $installationId, int $expectedEpoch): void
    {
        if (preg_match('/^[A-Za-z0-9._:-]{1,96}$/D', $installationId) !== 1 || $expectedEpoch < 1)
            throw new RuntimeException('GOLIVE_AUTHORITY_INVALID');
        $row = $this->pdo->prepare('SELECT authority_epoch,phase FROM public_authority_state WHERE installation_id=?');
        $row->execute([$installationId]);
        $current = $row->fetch(PDO::FETCH_ASSOC);
        if (!is_array($current) || (int)$current['authority_epoch'] !== $expectedEpoch ||
            !in_array($current['phase'], ['active', 'reenroll_required'], true))
            throw new RuntimeException('GOLIVE_LOCAL_AUTHORITY_EPOCH_MISMATCH');
    }

    private function schemaFingerprintOnly(array $policy): string
    {
        $schema = (string)$this->pdo->query('SELECT DATABASE()')->fetchColumn();
        if ($schema === '') throw new RuntimeException('GOLIVE_DATABASE_NOT_SELECTED');
        $rows = $this->pdo->query("SELECT TABLE_NAME,ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_TYPE='BASE TABLE' ORDER BY TABLE_NAME")->fetchAll(PDO::FETCH_ASSOC);
        $actual = [];
        foreach ($rows as $row) {
            $name = (string)$row['TABLE_NAME'];
            if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/D', $name) !== 1 ||
                strtoupper((string)$row['ENGINE']) !== 'INNODB')
                throw new RuntimeException('GOLIVE_SCHEMA_MISMATCH');
            $actual[$name] = true;
        }
        if (array_diff(array_keys($policy), array_keys($actual)) || array_diff(array_keys($actual), array_keys($policy)))
            throw new RuntimeException('GOLIVE_SCHEMA_MISMATCH');
        return hash('sha256', $schema.'|'.implode(',', array_keys($actual)));
    }

    private function policy():array
    {
        $raw=file_get_contents($this->policyPath);
        if(!is_string($raw))throw new RuntimeException('GOLIVE_POLICY_MISSING');
        $p=json_decode($raw,true,512,JSON_THROW_ON_ERROR);
        if(($p['format']??'')!=='sokna-golive-cleanup-v1'||($p['surface']??'')!=='local'||!is_array($p['actions']??null)||count($p['actions'])!==116)throw new RuntimeException('GOLIVE_POLICY_INVALID');
        $a=$p['actions'];ksort($a);
        foreach($a as $k=>$v)if(!is_string($k)||!preg_match('/^[a-z_]+$/D',$k)||!in_array($v,['PRESERVE','CLEAR'],true))throw new RuntimeException('GOLIVE_POLICY_INVALID_ACTION');
        foreach(['public_auth_snapshot_clock','users','items','inventory_items','inventory_recipe_components','menus','cafe_tables','guest_media_assets'] as $required)if(($a[$required]??null)!=='PRESERVE')throw new RuntimeException('GOLIVE_PROTECTED_TABLE_POLICY_INVALID');
        return $a;
    }

    private function fingerprints(array $policy):array
    {
        $out=[];
        foreach($policy as $table=>$action){if($action!=='PRESERVE'||$table==='public_authority_state')continue;
            $keys=$this->pdo->prepare("SELECT COLUMN_NAME FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? AND CONSTRAINT_NAME='PRIMARY' ORDER BY ORDINAL_POSITION");
            $keys->execute([$table]);$columns=$keys->fetchAll(PDO::FETCH_COLUMN);
            if(!$columns)throw new RuntimeException('GOLIVE_PRESERVED_TABLE_REQUIRES_PRIMARY_KEY');
            foreach($columns as $column)if(!preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*$/D',(string)$column))throw new RuntimeException('GOLIVE_PRIMARY_KEY_INVALID');
            $stmt=$this->pdo->query('SELECT * FROM `'.$table.'` ORDER BY '.implode(',',array_map(static fn($col)=>'`'.$col.'`',$columns)));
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
