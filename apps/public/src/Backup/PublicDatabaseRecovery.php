<?php
declare(strict_types=1);
namespace Sokna\PublicEdge\Backup;

use PDO;
use Generator;
use RuntimeException;
use Throwable;
use Sokna\PublicEdge\Maintenance\PublicMaintenanceStorage;

/** QA-only adapter for the configured application's database. The caller supplies
 * a dedicated connection, exact known table/migration catalog, and private storage.
 * No host commands, download endpoint, credential export or restore mutation.
 */
final class PublicDatabaseRecovery
{
    private const LOCK='sokna_v3_public_migrations';

    private static function ident(string $s):string
    {
        if(!preg_match('/^[a-zA-Z0-9_]{1,64}$/D',$s))throw new RuntimeException('backup_identifier_unsupported');
        return chr(96).$s.chr(96);
    }

    private static function tables(PDO $p):array
    {
        $rows=$p->query('SELECT TABLE_NAME,TABLE_TYPE,ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() ORDER BY TABLE_NAME')->fetchAll(PDO::FETCH_ASSOC);
        $names=[];
        foreach($rows as $r){
            if($r['TABLE_TYPE']!=='BASE TABLE'||strtoupper((string)$r['ENGINE'])!=='INNODB')
                throw new RuntimeException('backup_unsupported_table');
            self::ident($r['TABLE_NAME']);$names[]=$r['TABLE_NAME'];
        }
        foreach([
            'SELECT COUNT(*) FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA=DATABASE()',
            'SELECT COUNT(*) FROM information_schema.ROUTINES WHERE ROUTINE_SCHEMA=DATABASE()',
            'SELECT COUNT(*) FROM information_schema.EVENTS WHERE EVENT_SCHEMA=DATABASE()',
            'SELECT COUNT(*) FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA=DATABASE() AND REFERENCED_TABLE_SCHEMA IS NOT NULL AND REFERENCED_TABLE_SCHEMA<>DATABASE()',
        ] as $sql)if((int)$p->query($sql)->fetchColumn()!==0)throw new RuntimeException('backup_unsupported_schema_object');
        sort($names,SORT_STRING);
        return $names;
    }

    public static function create(PDO $p,PublicMaintenanceStorage $storage,string $id,string $key,array $expectedTables,array $expectedMigrations,int $limit=536870912):array
    {
        if($p->inTransaction())throw new RuntimeException('backup_transaction_busy');
        if($expectedTables===[]||!in_array('schema_migrations',$expectedTables,true)||$expectedMigrations===[])
            throw new RuntimeException('backup_catalog_required');
        sort($expectedTables,SORT_STRING);
        $base=$storage->ensureBase();
        $dir=$base.'/public-db-recovery-v1';
        if(!is_dir($dir)&&!mkdir($dir,0700))throw new RuntimeException('backup_storage_unavailable');
        $locked=false;$started=false;$rows=0;$tableCount=0;
        try{
            $p->setAttribute(PDO::ATTR_STRINGIFY_FETCHES,true);
            $p->exec("SET SESSION time_zone='+00:00'");
            if((int)$p->query("SELECT GET_LOCK('".self::LOCK."',0)")->fetchColumn()!==1)
                throw new RuntimeException('backup_schema_busy');
            $locked=true;
            $p->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
            $p->exec('START TRANSACTION WITH CONSISTENT SNAPSHOT, READ ONLY');
            $started=true;
            if(self::tables($p)!==$expectedTables)throw new RuntimeException('backup_table_catalog_mismatch');
            $versions=$p->query('SELECT version FROM schema_migrations ORDER BY version')->fetchAll(PDO::FETCH_COLUMN);
            if($versions!==$expectedMigrations)throw new RuntimeException('backup_migration_catalog_mismatch');
            $schema=$p->query('SELECT DEFAULT_CHARACTER_SET_NAME,DEFAULT_COLLATION_NAME FROM information_schema.SCHEMATA WHERE SCHEMA_NAME=DATABASE()')->fetch(PDO::FETCH_ASSOC);
            if(!is_array($schema))throw new RuntimeException('backup_schema_missing');
            $records=(static function()use($p,$expectedTables,$versions,$schema,&$started,&$rows,&$tableCount):Generator{
                yield ['kind'=>'schema','tables'=>$expectedTables,'versions'=>$versions,'charset'=>$schema['DEFAULT_CHARACTER_SET_NAME'],'collation'=>$schema['DEFAULT_COLLATION_NAME'],'sql_mode'=>(string)$p->query('SELECT @@session.sql_mode')->fetchColumn(),'timezone'=>'+00:00'];
                foreach($expectedTables as $t){
                    $name=self::ident($t);
                    $p->query('SELECT * FROM '.$name.' LIMIT 0')->closeCursor();
                    $ddl=$p->query('SHOW CREATE TABLE '.$name)->fetch(PDO::FETCH_NUM)[1]??null;
                    if(!is_string($ddl)||!str_starts_with($ddl,'CREATE TABLE '))throw new RuntimeException('backup_ddl_invalid');
                    $cols=[];
                    foreach($p->query('SHOW FULL COLUMNS FROM '.$name)->fetchAll(PDO::FETCH_ASSOC) as $c){
                        if(str_contains(strtoupper((string)$c['Extra']),'GENERATED'))throw new RuntimeException('backup_generated_column_unsupported');
                        self::ident($c['Field']);$cols[]=$c['Field'];
                    }
                    if($cols===[])throw new RuntimeException('backup_columns_missing');
                    yield ['kind'=>'table','name'=>$t,'ddl'=>$ddl,'columns'=>$cols];
                    $tableCount++;
                    $p->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY,false);
                    $st=null;
                    try{
                        $st=$p->query('SELECT '.implode(',',array_map([self::class,'ident'],$cols)).' FROM '.$name);
                        while(($r=$st->fetch(PDO::FETCH_NUM))!==false){
                            yield ['kind'=>'row','table'=>$t,'values'=>array_map(static fn($v)=>$v===null?null:base64_encode((string)$v),$r)];
                            $rows++;
                        }
                    }finally{
                        if($st!==null)$st->closeCursor();
                        $p->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY,true);
                    }
                }
                if(self::tables($p)!==$expectedTables)throw new RuntimeException('backup_table_catalog_changed');
                yield ['kind'=>'complete','tables'=>$tableCount,'rows'=>$rows];
                $p->exec('COMMIT');$started=false;
            })();
            return PublicBackupEnvelope::seal($dir,$id,$key,$records,$limit)+['tables'=>$tableCount,'rows'=>$rows,'migration_count'=>count($versions)];
        }finally{
            // Destroy a suspended generator before rolling back its dedicated connection.
            if(isset($records))unset($records);
            if($started)try{$p->exec('ROLLBACK');}catch(Throwable){}
            if($locked)try{$p->query("SELECT RELEASE_LOCK('".self::LOCK."')")->closeCursor();}catch(Throwable){}
        }
    }
}
