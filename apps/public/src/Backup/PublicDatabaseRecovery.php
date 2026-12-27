<?php
declare(strict_types=1);
namespace Sokna\PublicEdge\Backup;

use PDO;
use Generator;
use RuntimeException;
use Throwable;
use Sokna\PublicEdge\Maintenance\PublicMaintenanceStorage;
use Sokna\PublicEdge\Core\Migrations;

/** Dedicated backup and isolated restore adapter. Never restore into the live database. */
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

    /** Preserve the installed schema default rather than requiring that an
     * existing database was originally created with utf8mb4. Product migrations
     * pin their table encodings; the sole inherited-default receipt column is
     * written as ASCII-safe JSON. The exact charset/collation pair is recorded
     * in the authenticated backup and must match the restore destination. */
    private static function schemaMetadata(PDO $p):array
    {
        $row=$p->query('SELECT DEFAULT_CHARACTER_SET_NAME,DEFAULT_COLLATION_NAME FROM information_schema.SCHEMATA WHERE SCHEMA_NAME=DATABASE()')->fetch(PDO::FETCH_ASSOC);
        $charset=is_array($row)?strtolower((string)($row['DEFAULT_CHARACTER_SET_NAME']??'')):'';
        $collation=is_array($row)?strtolower((string)($row['DEFAULT_COLLATION_NAME']??'')):'';
        if(!preg_match('/\A[a-z0-9_]{1,64}\z/D',$charset)||!preg_match('/\A[a-z0-9_]{1,64}\z/D',$collation))
            throw new RuntimeException('db_preflight_charset_unsupported');
        $q=$p->prepare('SELECT CHARACTER_SET_NAME FROM information_schema.COLLATIONS WHERE COLLATION_NAME=? LIMIT 1');
        $q->execute([$collation]);$owner=$q->fetchColumn();$q->closeCursor();
        if(!is_string($owner)||strtolower($owner)!==$charset)
            throw new RuntimeException('db_preflight_charset_unsupported');
        // The one migration table that inherits the schema default stores a
        // JSON envelope. Require an ASCII round-trip so every supported schema
        // encoding can preserve its fixed protocol fields without substitution.
        $probe=$p->query("SELECT CONVERT(CONVERT(_utf8mb4'SOKNA-ASCII-0123456789' USING ".$charset.") USING utf8mb4)")->fetchColumn();
        if($probe!=='SOKNA-ASCII-0123456789')throw new RuntimeException('db_preflight_charset_unsupported');
        return ['charset'=>$charset,'collation'=>$collation];
    }

    /** Direct grants only. Unknown role inheritance, partial revokes or unsupported
     * scope syntax are NOT evidence. Do not return grant text or account identity. */
    public static function writeGrants(PDO $p):array
    {
        $required=['SELECT','INSERT','UPDATE','DELETE','CREATE','ALTER','INDEX','DROP','REFERENCES'];
        $db=(string)$p->query('SELECT DATABASE()')->fetchColumn();
        if(!preg_match('/\A[A-Za-z0-9_]{1,64}\z/D',$db))throw new RuntimeException('db_grants_schema_unsupported');
        $grants=$p->query('SHOW GRANTS FOR CURRENT_USER')->fetchAll(PDO::FETCH_COLUMN);
        $allowed=[];$uncertain=false;
        foreach($grants as $grant){
            if(!is_string($grant)||preg_match('/^REVOKE\s/i',$grant)){$uncertain=true;continue;}
            if(!preg_match('/^GRANT (.+?) ON (.+?) TO /i',$grant,$m))continue;
            $scope=$m[2];
            if($scope!=='*.*'&&$scope!==self::ident($db).'.*'&&$scope!=='`'.str_replace('_','\\_',$db).'`.*')continue;
            $priv=array_map('trim',explode(',',strtoupper($m[1])));
            foreach($priv as $v)if(in_array($v,['ALL','ALL PRIVILEGES'],true))$allowed=array_merge($allowed,$required);else $allowed[]=$v;
        }
        $missing=array_values(array_diff($required,$allowed));
        $writable=(string)$p->query('SELECT @@global.read_only')->fetchColumn()==='0';
        // MySQL super_read_only can independently fence the writer. MariaDB does
        // not expose it on every supported version; SHOW VARIABLES is portable.
        $super=$p->query("SHOW GLOBAL VARIABLES LIKE 'super_read_only'")->fetch(PDO::FETCH_NUM);
        if(is_array($super)&&strtoupper((string)$super[1])!=='OFF'&&(string)$super[1]!=='0')$writable=false;
        return ['verified'=>!$uncertain&&$writable&&$missing===[],'missing'=>$missing,'server_writable'=>$writable,'direct_scope_only'=>true];
    }

    private static function primaryKey(PDO $p,string $table):array
    {
        $rows=$p->query('SHOW INDEX FROM '.self::ident($table)." WHERE Key_name='PRIMARY'")->fetchAll(PDO::FETCH_ASSOC);
        usort($rows,static fn($a,$b)=>(int)$a['Seq_in_index']<=>(int)$b['Seq_in_index']);
        $cols=[];foreach($rows as $row){if(($row['Sub_part']??null)!==null||!is_string($row['Column_name']??null))throw new RuntimeException('backup_primary_key_unsupported');$cols[]=self::ident($row['Column_name']);}
        if(!$cols)throw new RuntimeException('backup_primary_key_required');return $cols;
    }

    private static function schemaIdentity(PDO $p):array
    {
        $x=$p->query('SELECT DATABASE() AS db, CURRENT_USER() AS principal, @@hostname AS host, @@port AS port, @@server_id AS server_id, VERSION() AS version')->fetch(PDO::FETCH_ASSOC);
        if(!is_array($x)||!is_string($x['db']??null)||!preg_match('/\A[A-Za-z0-9_]{1,64}\z/D',$x['db']))throw new RuntimeException('restore_identity_invalid');
        return array_map('strval',$x);
    }

    /** The scratch connection MUST come from a trusted same-server provisioner,
     * never from a request, backup payload, or a guessed database. Its schema is
     * disposable and exclusive to this operation. Existing objects are refused. */
    public static function assertScratch(PDO $source,PDO $scratch):string
    {
        if($source===$scratch||$source->inTransaction()||$scratch->inTransaction()||$scratch->getAttribute(PDO::ATTR_DRIVER_NAME)!=='mysql')throw new RuntimeException('restore_connection_invalid');
        $a=self::schemaIdentity($source);$b=self::schemaIdentity($scratch);
        if($a['db']===$b['db']||!preg_match('/\A(?:[A-Za-z0-9_]+_)?sokna_restore_[a-f0-9]{16}\z/D',$b['db']))throw new RuntimeException('restore_destination_not_isolated');
        unset($a['db'],$b['db']);if($a!==$b)throw new RuntimeException('restore_destination_identity_mismatch');
        if(self::tables($scratch)!==[])throw new RuntimeException('restore_destination_not_empty');
        if(!self::writeGrants($scratch)['verified'])throw new RuntimeException('restore_destination_grants_unverified');
        return (string)$scratch->query('SELECT DATABASE()')->fetchColumn();
    }

    private static function rowDigestUpdate($hash,array $values):void
    {
        $json=json_encode($values,JSON_THROW_ON_ERROR);hash_update($hash,pack('N',strlen($json)).$json);
    }

    /** Authenticated archive -> schema built only from pinned application SQL ->
     * real inserts -> ordered row readback + FK and ledger checks. No DDL from
     * the archive is ever executed. The source connection is read-only here. */
    public static function restoreIsolated(PDO $source,PDO $scratch,string $path,string $id,string $key,array $profile,array $archive,array $sourceMeta,?array $namespaceContext=null):array
    {
        $namespace=null;$lock=null;$scratchName=null;
        if($namespaceContext===null){
            $scratchName=self::assertScratch($source,$scratch);
            $lock='sokna_restore_'.substr(hash('sha256',$scratchName),0,40);
            $q=$scratch->prepare('SELECT GET_LOCK(?,0)');$q->execute([$lock]);if((int)$q->fetchColumn()!==1)throw new RuntimeException('restore_destination_busy');$q->closeCursor();
        }elseif(($namespaceContext['transaction_id']??null)!==$id||$source===$scratch||self::schemaIdentity($source)!==self::schemaIdentity($scratch)||!self::writeGrants($scratch)['verified'])throw new RuntimeException('restore_namespace_connection');
        $owned=false;$tx=false;
        try{
            if($namespaceContext===null&&self::assertScratch($source,$scratch)!==$scratchName)throw new RuntimeException('restore_destination_changed');
            $expected=$profile['tables'];sort($expected,SORT_STRING);$versions=$profile['versions'];$dir=$profile['migration_directory']??null;$pins=$profile['sql_sha256']??null;
            if(!is_string($dir)||!is_array($pins)||$versions!==array_keys($pins)||!is_string($archive['sha256']??null)||!hash_equals($archive['sha256'],(string)hash_file('sha256',$path)))throw new RuntimeException('restore_source_binding_invalid');
            $migrations=new Migrations($scratch,$dir);$catalog=$migrations->catalog();if(array_keys($catalog)!==$versions)throw new RuntimeException('restore_migration_catalog_mismatch');
            foreach($catalog as $v=>$file)if(is_link($file)||!hash_equals($pins[$v],(string)hash_file('sha256',$file)))throw new RuntimeException('restore_migration_pin_mismatch');
            // Fully authenticate and validate before touching even the isolated DB.
            $schema=null;$ddl=[];$columns=[];$counts=[];$hashes=[];$current=null;$complete=false;$total=0;$records=0;
            foreach(PublicBackupEnvelope::open($path,$id,$key) as $record){
                $records++;$kind=$record['kind']??null;
                if($complete)throw new RuntimeException('restore_record_after_complete');
                if($kind==='schema'&&$records===1){
                    $schema=$record;
                    if(($schema['tables']??null)!==$expected||($schema['versions']??null)!==$versions||
                        !is_string($schema['charset']??null)||!preg_match('/\A[a-z0-9_]{1,64}\z/Di',$schema['charset'])||
                        !is_string($schema['collation']??null)||!preg_match('/\A[a-z0-9_]{1,64}\z/Di',$schema['collation'])||
                        ($schema['timezone']??null)!=='+00:00'||($schema['row_order']??null)!=='primary-key-v1')
                        throw new RuntimeException('restore_schema_record_invalid');
                    continue;
                }
                if($schema===null)throw new RuntimeException('restore_schema_missing');
                if($kind==='table'){
                    $t=$record['name']??null;if(!is_string($t)||$t!==($expected[count($ddl)]??null)||!is_string($record['ddl']??null)||!is_array($record['columns']??null)||!array_is_list($record['columns'])||!$record['columns'])throw new RuntimeException('restore_table_record_invalid');
                    foreach($record['columns'] as $c)self::ident($c);if(count(array_unique($record['columns']))!==count($record['columns']))throw new RuntimeException('restore_columns_duplicate');
                    $current=$t;$ddl[$t]=$record['ddl'];$columns[$t]=$record['columns'];$counts[$t]=0;$hashes[$t]=hash_init('sha256');continue;
                }
                if($kind==='row'){
                    $values=$record['values']??null;if($current===null||($record['table']??null)!==$current||!is_array($values)||!array_is_list($values)||count($values)!==count($columns[$current]))throw new RuntimeException('restore_row_record_invalid');
                    foreach($values as $v)if($v!==null&&(!is_string($v)||base64_decode($v,true)===false||base64_encode(base64_decode($v,true))!==$v))throw new RuntimeException('restore_value_invalid');
                    self::rowDigestUpdate($hashes[$current],$values);$counts[$current]++;$total++;continue;
                }
                if($kind==='complete'&&array_keys($ddl)===$expected&&($record['tables']??null)===count($expected)&&($record['rows']??null)===$total){$complete=true;continue;}
                throw new RuntimeException('restore_record_invalid');
            }
            if(!$complete||$records!==($archive['records']??null)||$total!==($archive['rows']??null))throw new RuntimeException('restore_archive_incomplete');
            $normalized=array_map(static fn($v)=>preg_replace('/ AUTO_INCREMENT=\d+/','',$v),$ddl);
            $schemaSha=hash('sha256',json_encode($normalized,JSON_THROW_ON_ERROR));
            if(!hash_equals((string)($sourceMeta['schema_observed_sha256']??''),$schemaSha))throw new RuntimeException('restore_source_schema_changed');
            $sourceCharset=strtolower((string)($sourceMeta['charset']??''));
            $sourceCollation=strtolower((string)($sourceMeta['collation']??''));
            if(!is_string($schema['charset']??null)||!is_string($schema['collation']??null)||
                strtolower($schema['charset'])!==$sourceCharset||strtolower($schema['collation'])!==$sourceCollation)
                throw new RuntimeException('restore_schema_record_invalid');
            $scratchMeta=self::schemaMetadata($scratch);
            if($scratchMeta['charset']!==$sourceCharset||$scratchMeta['collation']!==$sourceCollation)throw new RuntimeException('restore_destination_charset_mismatch');
            $mode=(string)($schema['sql_mode']??'');if(!preg_match('/\A[A-Z0-9_,]*\z/D',$mode))throw new RuntimeException('restore_sql_mode_unsupported');
            $scratch->setAttribute(PDO::ATTR_STRINGIFY_FETCHES,true);$scratch->exec("SET SESSION time_zone='+00:00'");
            $mode=implode(',',array_unique(array_filter(array_merge(explode(',',$mode),['STRICT_ALL_TABLES','NO_AUTO_VALUE_ON_ZERO']))));
            $scratch->exec('SET SESSION sql_mode='.$scratch->quote($mode));
            if($namespaceContext===null){
                $owned=true;$migrations->migrate();
                $meta=self::inspect($scratch,$expected,$versions);
                if(!hash_equals($schemaSha,$meta['schema_observed_sha256']))throw new RuntimeException('restore_destination_schema_mismatch');
            }else{
                $namespace=PublicRestoreNamespace::start($source,$scratch,dirname($path),$namespaceContext,$key,$profile);
                $namespace->migrate();
            }
            $physical=static fn(string $t):string=>$namespace===null?$t:$namespace->name($t);
            $nameOf=static fn(string $t):string=>self::ident($physical($t));
            $normalize=static fn(string $sql):string=>$namespace===null?$sql:$namespace->normalizeDdl($sql);
            if($namespace!==null){
                $observed=[];foreach($expected as $t){$actual=$scratch->query('SHOW CREATE TABLE '.$nameOf($t))->fetch(PDO::FETCH_NUM)[1]??null;if(!is_string($actual))throw new RuntimeException('restore_destination_schema_mismatch');$observed[$t]=preg_replace('/ AUTO_INCREMENT=\d+/','',$normalize($actual));}
                if(!hash_equals($schemaSha,hash('sha256',json_encode($observed,JSON_THROW_ON_ERROR))))throw new RuntimeException('restore_destination_schema_mismatch');
            }
            foreach($expected as $t){
                $actual=array_column($scratch->query('SHOW FULL COLUMNS FROM '.$nameOf($t))->fetchAll(PDO::FETCH_ASSOC),'Field');
                if($actual!==$columns[$t])throw new RuntimeException('restore_destination_columns_mismatch');
                if($t!=='schema_migrations'&&(int)$scratch->query('SELECT COUNT(*) FROM '.$nameOf($t))->fetchColumn()!==0)throw new RuntimeException('restore_unexpected_seed');
            }
            $scratch->exec('SET SESSION FOREIGN_KEY_CHECKS=0');$scratch->beginTransaction();$tx=true;
            $scratch->exec('DELETE FROM '.$nameOf('schema_migrations'));$stmt=null;$current=null;
            foreach(PublicBackupEnvelope::open($path,$id,$key) as $record){
                if($record['kind']==='table'){$current=$record['name'];$col=array_map([self::class,'ident'],$columns[$current]);$stmt=$scratch->prepare('INSERT INTO '.$nameOf($current).' ('.implode(',',$col).') VALUES ('.implode(',',array_fill(0,count($col),'?')).')');}
                elseif($record['kind']==='row'){$stmt->execute(array_map(static fn($v)=>$v===null?null:base64_decode($v,true),$record['values']));if($stmt->rowCount()!==1)throw new RuntimeException('restore_insert_count_mismatch');}
            }
            if(!hash_equals($archive['sha256'],(string)hash_file('sha256',$path)))throw new RuntimeException('restore_archive_changed');
            $tableProof=[];
            foreach($expected as $t){
                $name=$nameOf($t);$h=hash_init('sha256');$n=0;
                $order=implode(',',self::primaryKey($scratch,$physical($t)));$scratch->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY,false);$st=null;
                try{$st=$scratch->query('SELECT '.implode(',',array_map([self::class,'ident'],$columns[$t])).' FROM '.$name.' ORDER BY '.$order);while(($row=$st->fetch(PDO::FETCH_NUM))!==false){self::rowDigestUpdate($h,array_map(static fn($v)=>$v===null?null:base64_encode((string)$v),$row));$n++;}}
                finally{if($st!==null)$st->closeCursor();$scratch->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY,true);}
                $want=hash_final($hashes[$t]);$got=hash_final($h);if($n!==$counts[$t]||!hash_equals($want,$got))throw new RuntimeException('restore_row_readback_mismatch');
                $tableProof[$t]=['rows'=>$n,'sha256'=>$got];
            }
            // Re-enabling FK checks does not retrospectively validate inserted
            // rows. Check every declared FK explicitly, including composite keys.
            $fk=$scratch->query('SELECT TABLE_NAME,CONSTRAINT_NAME,COLUMN_NAME,REFERENCED_TABLE_NAME,REFERENCED_COLUMN_NAME FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA=DATABASE() AND REFERENCED_TABLE_NAME IS NOT NULL ORDER BY TABLE_NAME,CONSTRAINT_NAME,ORDINAL_POSITION')->fetchAll(PDO::FETCH_ASSOC);
            $groups=[];foreach($fk as $f){if($namespace!==null){if(!$namespace->owns($f['TABLE_NAME']))continue;if(!$namespace->owns($f['REFERENCED_TABLE_NAME']))throw new RuntimeException('restore_namespace_cross_reference');}$groups[$f['TABLE_NAME'].'|'.$f['CONSTRAINT_NAME']][]=$f;}
            foreach($groups as $g){$f=$g[0];$notNull=[];$join=[];foreach($g as $a){$c='c.'.self::ident($a['COLUMN_NAME']);$notNull[]=$c.' IS NOT NULL';$join[]='p.'.self::ident($a['REFERENCED_COLUMN_NAME']).'='.$c;}
                $sql='SELECT 1 FROM '.self::ident($f['TABLE_NAME']).' c WHERE '.implode(' AND ',$notNull).' AND NOT EXISTS (SELECT 1 FROM '.self::ident($f['REFERENCED_TABLE_NAME']).' p WHERE '.implode(' AND ',$join).') LIMIT 1';if($scratch->query($sql)->fetchColumn()!==false)throw new RuntimeException('restore_foreign_key_mismatch');}
            if(($namespace===null?$migrations->verifiedAppliedVersions():$scratch->query('SELECT version FROM '.$nameOf('schema_migrations').' ORDER BY version')->fetchAll(PDO::FETCH_COLUMN))!==$versions)throw new RuntimeException('restore_ledger_mismatch');
            $scratch->commit();$tx=false;$scratch->exec('SET SESSION FOREIGN_KEY_CHECKS=1');
            // Preserve sequence state, not just row counts. Read back complete DDL.
            foreach($expected as $t){$name=$nameOf($t);if(preg_match('/ AUTO_INCREMENT=(\d+)/',$ddl[$t],$m))$scratch->exec('ALTER TABLE '.$name.' AUTO_INCREMENT='.$m[1]);
                $actual=$scratch->query('SHOW CREATE TABLE '.$name)->fetch(PDO::FETCH_NUM)[1]??null;if(!is_string($actual)||$normalize($actual)!==$ddl[$t])throw new RuntimeException('restore_sequence_or_ddl_mismatch');}
            return ['format'=>'sokna-public-isolated-restore-proof-v1','archive_sha256'=>$archive['sha256'],'schema_sha256'=>$schemaSha,'data_sha256'=>hash('sha256',json_encode($tableProof,JSON_THROW_ON_ERROR)),'tables'=>count($expected),'rows'=>$total,'migrations'=>count($versions),'foreign_keys'=>count($groups),'verified'=>true];
        }finally{
            // Delete only isolated restore objects. The namespace path authenticates
            // its durable journal; the legacy separate schema must be empty at entry.
            try{
                if($tx&&$scratch->inTransaction())$scratch->rollBack();
                if($namespace!==null){$namespace->cleanup();}
                elseif($owned){
                    if((string)$scratch->query('SELECT DATABASE()')->fetchColumn()!==$scratchName)throw new RuntimeException('restore_cleanup_scope_changed');
                    $existing=self::tables($scratch);if(array_diff($existing,$profile['tables'])!==[])throw new RuntimeException('restore_cleanup_foreign_objects');
                    $scratch->exec('SET SESSION FOREIGN_KEY_CHECKS=0');foreach($existing as $t)$scratch->exec('DROP TABLE '.self::ident($t));
                    if(self::tables($scratch)!==[])throw new RuntimeException('restore_cleanup_incomplete');
                }
            }finally{try{$scratch->exec('SET SESSION FOREIGN_KEY_CHECKS=1');}finally{if($namespace!==null)$namespace->close();if($lock!==null){$q=$scratch->prepare('SELECT RELEASE_LOCK(?)');$q->execute([$lock]);$q->closeCursor();}}}
        }
    }

    /** Metadata and read privileges only: no DDL, DML, backup or migration. */
    public static function inspect(PDO $p,array $expectedTables,array $expectedMigrations):array
    {
        if($p->inTransaction()||$p->getAttribute(PDO::ATTR_DRIVER_NAME)!=='mysql')throw new RuntimeException('db_preflight_driver_invalid');
        $raw=(string)$p->getAttribute(PDO::ATTR_SERVER_VERSION);
        $reported=(string)$p->query('SELECT VERSION()')->fetchColumn();
        $maria=stripos($raw.' '.$reported,'MariaDB')!==false;
        $normalized=preg_replace('/^5\.5\.5-/','',$reported);
        if(!is_string($normalized)||!preg_match('/^([0-9]+\.[0-9]+\.[0-9]+)/',$normalized,$m))throw new RuntimeException('db_preflight_version_unknown');
        $version=$m[1];$family=$maria?'mariadb':'mysql-compatible';
        // A lower bound is not a supported-host matrix. Native qualification
        // is separate; never infer that a panel makes a DB compatible.
        $minimum=$maria?'10.6.0':'8.0.0';
        if(version_compare($version,$minimum,'<'))throw new RuntimeException('db_preflight_version_unsupported');
        sort($expectedTables,SORT_STRING);
        if($expectedTables===[]||self::tables($p)!==$expectedTables)throw new RuntimeException('backup_table_catalog_mismatch');
        $versions=$p->query('SELECT version FROM schema_migrations ORDER BY version')->fetchAll(PDO::FETCH_COLUMN);
        if($versions!==$expectedMigrations)throw new RuntimeException('backup_migration_catalog_mismatch');
        $schema=self::schemaMetadata($p);
        $catalog=[];
        foreach($expectedTables as $t){
            $name=self::ident($t);$p->query('SELECT * FROM '.$name.' LIMIT 0')->closeCursor();
            $ddl=$p->query('SHOW CREATE TABLE '.$name)->fetch(PDO::FETCH_NUM)[1]??null;
            if(!is_string($ddl)||!str_starts_with($ddl,'CREATE TABLE '))throw new RuntimeException('backup_ddl_invalid');
            // AUTO_INCREMENT is data state, not schema identity.
            $catalog[$t]=preg_replace('/ AUTO_INCREMENT=\d+/','',$ddl);
            foreach($p->query('SHOW FULL COLUMNS FROM '.$name)->fetchAll(PDO::FETCH_ASSOC) as $c){
                if(str_contains(strtoupper((string)$c['Extra']),'GENERATED'))throw new RuntimeException('backup_generated_column_unsupported');
                self::ident($c['Field']);
            }
        }
        $size=$p->query('SELECT COALESCE(SUM(DATA_LENGTH+INDEX_LENGTH),0) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE()')->fetchColumn();
        if(!is_numeric($size)||$size<0||$size>PHP_INT_MAX)throw new RuntimeException('db_preflight_size_unknown');
        return ['ok'=>true,'family'=>$family,'version'=>$version,'minimum_version'=>$minimum,'engine'=>'InnoDB','charset'=>$schema['charset'],'collation'=>$schema['collation'],'tables'=>count($expectedTables),'migrations'=>count($versions),'schema_observed_sha256'=>hash('sha256',json_encode($catalog,JSON_THROW_ON_ERROR)),'estimated_bytes'=>(int)$size,'write_grants_verified'=>($grants=self::writeGrants($p))['verified'],'write_grants_missing'=>$grants['missing'],'restore_verified'=>false];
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
            $schema=self::schemaMetadata($p);
            $records=(static function()use($p,$expectedTables,$versions,$schema,&$started,&$rows,&$tableCount):Generator{
                yield ['kind'=>'schema','tables'=>$expectedTables,'versions'=>$versions,'charset'=>$schema['charset'],'collation'=>$schema['collation'],'sql_mode'=>(string)$p->query('SELECT @@session.sql_mode')->fetchColumn(),'timezone'=>'+00:00','row_order'=>'primary-key-v1'];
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
                    $order=implode(',',self::primaryKey($p,$t));
                    $p->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY,false);
                    $st=null;
                    try{
                        $st=$p->query('SELECT '.implode(',',array_map([self::class,'ident'],$cols)).' FROM '.$name.' ORDER BY '.$order);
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
