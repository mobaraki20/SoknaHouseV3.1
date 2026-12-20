<?php
declare(strict_types=1);
namespace Sokna\PublicEdge\Backup;

use PDO;
use RuntimeException;
use Sokna\PublicEdge\Core\Migrations;

/** A bounded shadow catalog for the pinned Public migration set. No archive SQL
 * is executed. All DDL targets generated names, never the active application tables.
 * A private authenticated journal precedes the first DDL. Requires the existing
 * lifecycle owner/drain and a dedicated PDO session for shadow operations. */
final class PublicRestoreNamespace
{
    private const FORMAT='sokna-public-restore-namespace-v1';
    private array $plan;
    private array $record;
    private string $path;
    private string $lock;
    private bool $locked=false;

    private static function ident(string $s):string
    {
        if(!preg_match('/\A[a-zA-Z0-9_]{1,64}\z/D',$s))throw new RuntimeException('restore_namespace_identifier');
        return '`'.$s.'`';
    }

    /** Compile only the qualified, pinned CREATE/ALTER migration grammar. */
    public static function compile(array $profile,string $prefix):array
    {
        if(!preg_match('/\Asr_[a-f0-9]{16}_\z/D',$prefix))throw new RuntimeException('restore_namespace_prefix');
        $tables=$profile['tables']??null;$pins=$profile['sql_sha256']??null;$versions=$profile['versions']??null;$dir=$profile['migration_directory']??null;
        if(!is_array($tables)||!array_is_list($tables)||!is_array($pins)||$versions!==array_keys($pins)||!is_string($dir)||!in_array('schema_migrations',$tables,true))throw new RuntimeException('restore_namespace_profile');
        $map=[];$reverse=[];$seen=[];$steps=[];$marker='sokna_restore:'.$prefix;
        $make=static function(string $kind,string $name)use($prefix):string{$physical=$prefix.$name;self::ident($physical);return $physical;};
        foreach($tables as $t){self::ident($t);$map[$t]=$make('t',$t);if(isset($reverse[$map[$t]]))throw new RuntimeException('restore_namespace_collision');$reverse[$map[$t]]=$t;}
        if(count($map)!==count($tables))throw new RuntimeException('restore_namespace_duplicate');
        $steps[]='CREATE TABLE '.self::ident($map['schema_migrations']).' (version VARCHAR(40) PRIMARY KEY,applied_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT=\''.$marker.'\'';
        $seen['schema_migrations']=true;$constraints=[];
        foreach($pins as $v=>$sha){
            if(!is_string($v)||!preg_match('/\A\d{4}_[a-z0-9_]+\z/D',$v)||!is_string($sha)||!preg_match('/\A[a-f0-9]{64}\z/D',$sha))throw new RuntimeException('restore_namespace_pin');
            $file=$dir.'/'.$v.'.sql';$raw=@file_get_contents($file);
            if(!is_string($raw)||is_link($file)||!hash_equals($sha,hash('sha256',$raw)))throw new RuntimeException('restore_namespace_pin');
            foreach(Migrations::splitStatements($raw) as $sql){
                // The profile is trusted product metadata, not request/backup input.
                // Refuse a new SQL grammar rather than guessing how to rewrite it.
                if(preg_match('/\ACREATE TABLE IF NOT EXISTS ([a-z0-9_]+)\s*(\(.*\) ENGINE=InnoDB(?: DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci)?)\z/isD',$sql,$m)){
                    $t=$m[1];if(!isset($map[$t])||isset($seen[$t]))throw new RuntimeException('restore_namespace_create_scope');
                    $body=$m[2];$seen[$t]=true;
                    $body=preg_replace_callback('/\b(REFERENCES|CONSTRAINT)\s+([a-z0-9_]+)(?=\s|\()/i',static function($x)use(&$seen,$map,&$constraints,&$reverse,$make){
                        $name=$x[2];if(strtoupper($x[1])==='REFERENCES'){
                            if(!isset($map[$name],$seen[$name]))throw new RuntimeException('restore_namespace_reference_scope');
                            return 'REFERENCES '.self::ident($map[$name]);
                        }
                        if(isset($constraints[$name]))throw new RuntimeException('restore_namespace_constraint_duplicate');
                        $c=$make('c',$name);if(isset($reverse[$c]))throw new RuntimeException('restore_namespace_collision');$constraints[$name]=$c;$reverse[$c]=$name;return 'CONSTRAINT '.self::ident($c);
                    },$body);
                    if(!is_string($body)||preg_match('/\bREFERENCES\s+(?!`sr_[a-f0-9]{16}_[a-z0-9_]+`)/i',$body))throw new RuntimeException('restore_namespace_reference_scope');
                    $steps[]='CREATE TABLE '.self::ident($map[$t]).' '.$body.' COMMENT=\''.$marker.'\'';
                }elseif(preg_match('/\AALTER TABLE ([a-z0-9_]+)\s+(ADD (?:COLUMN|INDEX)\b.*)\z/isD',$sql,$m)){
                    if(!isset($map[$m[1]],$seen[$m[1]])||preg_match('/\b(?:REFERENCES|CONSTRAINT|RENAME|DROP|TRUNCATE|COMMENT)\b/i',$m[2]))throw new RuntimeException('restore_namespace_alter_scope');
                    // 0011's pinned resumable implementation explicitly places the column
                    // after order_intake_enabled; match actual Migrations::migrate(), not raw append.
                    $body=$m[2];if($v==='0011_public_move_intake_pause'){if($m[1]!=='installations'||trim($body)!=='ADD COLUMN public_move_intake_paused TINYINT(1) NOT NULL DEFAULT 0')throw new RuntimeException('restore_namespace_intake_contract');$body.=' AFTER order_intake_enabled';}
                    $steps[]='ALTER TABLE '.self::ident($map[$m[1]]).' '.$body;
                }else throw new RuntimeException('restore_namespace_sql_unsupported');
            }
        }
        $a=array_keys($map);$b=array_keys($seen);sort($a,SORT_STRING);sort($b,SORT_STRING);if($a!==$b)throw new RuntimeException('restore_namespace_catalog_mismatch');
        return ['map'=>$map,'reverse'=>$reverse,'steps'=>$steps,'marker'=>$marker,'versions'=>$versions,'create_order'=>array_keys($seen)];
    }

    private static function identity(PDO $p):array
    {
        if($p->inTransaction()||$p->getAttribute(PDO::ATTR_DRIVER_NAME)!=='mysql')throw new RuntimeException('restore_namespace_connection');
        $r=$p->query('SELECT DATABASE() AS db,CURRENT_USER() AS principal,@@hostname AS host,@@port AS port,@@server_id AS server_id,VERSION() AS version')->fetch(PDO::FETCH_ASSOC);
        if(!is_array($r)||!is_string($r['db']??null))throw new RuntimeException('restore_namespace_identity');self::ident($r['db']);return array_map('strval',$r);
    }
    private static function tx(array $ctx):string
    {
        $tx=$ctx['transaction_id']??null;if(!is_string($tx)||!preg_match('/\A\d{8}-\d{6}-[a-f0-9]{10}\z/D',$tx))throw new RuntimeException('restore_namespace_transaction');return $tx;
    }
    private static function binding(array $profile):string
    {return hash('sha256',json_encode([$profile['tables'],$profile['versions'],$profile['sql_sha256']],JSON_THROW_ON_ERROR));}
    private static function mac(string $payload,string $key):string
    {if(strlen($key)!==32)throw new RuntimeException('restore_namespace_key');return hash_hmac('sha256',self::FORMAT."\0".$payload,$key);}
    private static function directory(string $dir):void
    {if(is_link($dir)||realpath($dir)!==$dir||!is_dir($dir)||(fileperms($dir)&0077)!==0)throw new RuntimeException('restore_namespace_storage');}
    private static function sync(string $dir):void
    {$f=@fopen($dir,'rb');if(!$f)throw new RuntimeException('restore_namespace_sync');try{if(!fsync($f))throw new RuntimeException('restore_namespace_sync');}finally{fclose($f);}}
    private function __construct(private PDO $pdo,private string $dir,private array $ctx,private string $key,private array $profile)
    {
        self::directory($dir);$tx=self::tx($ctx);$this->path=$dir.'/'.$tx.'.restore-namespace';
        $id=self::identity($pdo);$this->lock='sokna_shadow_'.substr(hash('sha256',$id['db']),0,40);
        $q=$pdo->prepare('SELECT GET_LOCK(?,0)');$q->execute([$this->lock]);$ok=(int)$q->fetchColumn()===1;$q->closeCursor();if(!$ok)throw new RuntimeException('restore_namespace_busy');$this->locked=true;
    }
    public static function pending(string $dir,array $ctx):bool
    {clearstatcache(true);$p=$dir.'/'.self::tx($ctx).'.restore-namespace';return file_exists($p)||is_link($p);}
    public static function start(PDO $source,PDO $shadow,string $dir,array $ctx,string $key,array $profile):self
    {
        if($source===$shadow||self::identity($source)!==self::identity($shadow))throw new RuntimeException('restore_namespace_connection');
        $n=new self($shadow,$dir,$ctx,$key,$profile);
        try{
            if(self::pending($dir,$ctx))throw new RuntimeException('restore_namespace_pending');
            $prefix='sr_'.bin2hex(random_bytes(8)).'_';$n->plan=self::compile($profile,$prefix);
            $n->record=['format'=>self::FORMAT,'context'=>$ctx,'identity'=>hash('sha256',json_encode(self::identity($shadow),JSON_THROW_ON_ERROR)),'profile'=>self::binding($profile),'prefix'=>$prefix];
            if($n->catalog()!==[])throw new RuntimeException('restore_namespace_existing');
            $payload=json_encode($n->record,JSON_THROW_ON_ERROR);$wire=self::mac($payload,$key).'.'.base64_encode($payload);
            $tmp=$dir.'/'.bin2hex(random_bytes(12)).'.namespace.part';$f=@fopen($tmp,'xb');if(!$f)throw new RuntimeException('restore_namespace_journal');
            try{if(!chmod($tmp,0600)||fwrite($f,$wire)!==strlen($wire)||!fflush($f)||!fsync($f))throw new RuntimeException('restore_namespace_journal');fclose($f);$f=null;if(!@link($tmp,$n->path))throw new RuntimeException('restore_namespace_journal');self::sync($dir);}
            finally{if(is_resource($f))fclose($f);@unlink($tmp);}
            return $n;
        }catch(\Throwable $e){$n->close();throw $e;}
    }
    private function load():void
    {
        clearstatcache(true,$this->path);$st=@lstat($this->path);
        if(!$st||($st['mode']&0170000)!==0100000||($st['mode']&0077)!==0||$st['size']<1||$st['size']>16384)throw new RuntimeException('restore_namespace_journal');
        $f=@fopen($this->path,'rb');if(!$f)throw new RuntimeException('restore_namespace_journal');
        try{$open=fstat($f);$wire=stream_get_contents($f,16385);if(!$open||$open['dev']!==$st['dev']||$open['ino']!==$st['ino']||!is_string($wire)||strlen($wire)!==$st['size'])throw new RuntimeException('restore_namespace_journal');}finally{fclose($f);}
        $parts=explode('.',$wire,2);$payload=count($parts)===2?base64_decode($parts[1],true):false;
        if(!is_string($payload)||!hash_equals(self::mac($payload,$this->key),$parts[0]))throw new RuntimeException('restore_namespace_journal_mac');
        $r=json_decode($payload,true,32,JSON_THROW_ON_ERROR);
        if(($r['format']??null)!==self::FORMAT||($r['context']??null)!==$this->ctx||($r['identity']??null)!==hash('sha256',json_encode(self::identity($this->pdo),JSON_THROW_ON_ERROR))||($r['profile']??null)!==self::binding($this->profile))throw new RuntimeException('restore_namespace_journal_binding');
        $this->record=$r;$this->plan=self::compile($this->profile,$r['prefix']??'');
    }
    /** Read actual catalog; reject unknown objects, marker mismatch and any FK
     * crossing the shadow boundary. Return only this journal's owned tables. */
    private function catalog():array
    {
        $p=$this->pdo;$shadow=array_flip($this->plan['map']);$live=array_fill_keys($this->profile['tables'],true);$found=[];
        foreach($p->query('SELECT TABLE_NAME,TABLE_TYPE,ENGINE,TABLE_COMMENT FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE()')->fetchAll(PDO::FETCH_ASSOC) as $r){
            $t=$r['TABLE_NAME'];if($r['TABLE_TYPE']!=='BASE TABLE'||strtoupper((string)$r['ENGINE'])!=='INNODB')throw new RuntimeException('restore_namespace_catalog');
            if(isset($live[$t])){unset($live[$t]);continue;}
            if(!isset($shadow[$t])||$r['TABLE_COMMENT']!==$this->plan['marker'])throw new RuntimeException('restore_namespace_foreign_object');$found[]=$t;
        }
        if($live!==[])throw new RuntimeException('restore_namespace_source_catalog');
        foreach(['TRIGGERS'=>'TRIGGER_SCHEMA','ROUTINES'=>'ROUTINE_SCHEMA','EVENTS'=>'EVENT_SCHEMA'] as $table=>$col)if((int)$p->query('SELECT COUNT(*) FROM information_schema.'.$table.' WHERE '.$col.'=DATABASE()')->fetchColumn()!==0)throw new RuntimeException('restore_namespace_unsupported_object');
        $db=self::identity($p)['db'];
        $q=$p->query('SELECT TABLE_SCHEMA,TABLE_NAME,REFERENCED_TABLE_SCHEMA,REFERENCED_TABLE_NAME FROM information_schema.KEY_COLUMN_USAGE WHERE REFERENCED_TABLE_NAME IS NOT NULL AND (TABLE_SCHEMA=DATABASE() OR REFERENCED_TABLE_SCHEMA=DATABASE())');
        foreach($q->fetchAll(PDO::FETCH_ASSOC) as $r){$a=$r['TABLE_SCHEMA']===$db&&isset($shadow[$r['TABLE_NAME']]);$b=$r['REFERENCED_TABLE_SCHEMA']===$db&&isset($shadow[$r['REFERENCED_TABLE_NAME']]);if($a!==$b||$r['TABLE_SCHEMA']!==$db||$r['REFERENCED_TABLE_SCHEMA']!==$db)throw new RuntimeException('restore_namespace_cross_reference');}
        sort($found,SORT_STRING);return $found;
    }
    public function name(string $logical):string
    {if(!isset($this->plan['map'][$logical]))throw new RuntimeException('restore_namespace_table');return $this->plan['map'][$logical];}
    public function migrate():void
    {
        foreach($this->plan['steps'] as $sql)$this->pdo->exec($sql);
        $q=$this->pdo->prepare('INSERT INTO '.self::ident($this->name('schema_migrations')).'(version) VALUES (?)');foreach($this->plan['versions'] as $v)$q->execute([$v]);
        $actual=$this->catalog();$want=array_values($this->plan['map']);sort($want,SORT_STRING);if($actual!==$want)throw new RuntimeException('restore_namespace_incomplete');
    }
    public function normalizeDdl(string $ddl):string
    {
        $suffix=" COMMENT='".$this->plan['marker']."'";
        if(!str_ends_with($ddl,$suffix))throw new RuntimeException('restore_namespace_marker_missing');
        $ddl=substr($ddl,0,-strlen($suffix));$map=$this->plan['reverse'];
        return preg_replace_callback('/`([a-zA-Z0-9_]+)`/',static fn($m)=>isset($map[$m[1]])?self::ident($map[$m[1]]):$m[0],$ddl);
    }
    public function owns(string $name):bool{return in_array($name,$this->plan['map'],true);}
    public function cleanup():void
    {
        // Re-read and authenticate the durable journal before deleting anything.
        $this->load();$found=array_fill_keys($this->catalog(),true);
        // Child-first with FK enforcement ON: even references hidden from the
        // limited principal's metadata cannot be silently severed by cleanup.
        $this->pdo->exec('SET SESSION FOREIGN_KEY_CHECKS=1');
        foreach(array_reverse($this->plan['create_order']) as $logical){$t=$this->name($logical);if(isset($found[$t]))$this->pdo->exec('DROP TABLE '.self::ident($t));}
        if($this->catalog()!==[])throw new RuntimeException('restore_namespace_cleanup_incomplete');
        if(!unlink($this->path))throw new RuntimeException('restore_namespace_journal_remove');self::sync($this->dir);
    }
    public static function recover(PDO $pdo,string $dir,array $ctx,string $key,array $profile):void
    {
        if(!self::pending($dir,$ctx))return;$n=new self($pdo,$dir,$ctx,$key,$profile);
        try{$n->cleanup();}finally{$n->close();}
    }
    public function close():void
    {if($this->locked){$this->locked=false;$q=$this->pdo->prepare('SELECT RELEASE_LOCK(?)');$q->execute([$this->lock]);$q->closeCursor();}}
}
