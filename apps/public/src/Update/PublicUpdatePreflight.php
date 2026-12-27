<?php
declare(strict_types=1);
namespace Sokna\PublicEdge\Update;

use Sokna\PublicEdge\Emergency\PublicUpdateException;
use Sokna\PublicEdge\Maintenance\PublicMaintenanceStorage;
use Throwable;

/** Read-only production admission checks plus a private, disposable filesystem probe.
 * This is not a replacement for the exact-source ledger, package validation,
 * database backup receipt, or migration/rollback fences.
 */
final class PublicUpdatePreflight
{
    private const EXTENSIONS=['pdo','pdo_mysql','json','sodium','openssl','session','zip','zlib'];
    public static function handler(string $server,string $sapi): array
    {
        $family=match(true){
            stripos($server,'OpenLiteSpeed')!==false=>'openlitespeed',
            stripos($server,'LiteSpeed')!==false=>'litespeed',
            preg_match('/\bApache(?:\/|\b)/i',$server)===1=>'apache',
            default=>'unknown',
        };
        $handler=match($sapi){'apache2handler'=>'mod_php','fpm-fcgi'=>'php-fpm','litespeed'=>'lsapi',default=>'unknown'};
        $known=($family==='apache'&&in_array($handler,['mod_php','php-fpm'],true))||
            (in_array($family,['litespeed','openlitespeed'],true)&&$handler==='lsapi');
        return ['server'=>$family,'handler'=>$handler,'identified'=>$known];
    }

    /** A conservative, explicit cache contract. No ini_set/reset of the
     * host cache. Timestamp validation on every request plus distinct mtime
     * and targeted invalidation are necessary for the atomic replacements.
     * This qualifies the observed handler, not other unobserved PHP pools. */
    public static function codeCachePolicy(): array
    {
        $bool=static fn(string $name):?bool=>filter_var(ini_get($name),FILTER_VALIDATE_BOOLEAN,FILTER_NULL_ON_FAILURE);
        $off=!extension_loaded('Zend OPcache')||(ini_get('opcache.enable')!==false&&$bool('opcache.enable')===false);
        $preload=(string)ini_get('opcache.preload');
        $status=!$off&&function_exists('opcache_get_status')?@opcache_get_status(false):false;
        $activeSafe=!$off&&is_array($status)&&($status['opcache_enabled']??false)===true&&($status['restart_pending']??true)===false&&($status['restart_in_progress']??true)===false
            &&$bool('opcache.validate_timestamps')===true&&(string)ini_get('opcache.revalidate_freq')==='0'
            &&(string)ini_get('opcache.file_cache')===''&&$bool('opcache.file_cache_only')===false
            &&$bool('opcache.enable_file_override')===false&&$bool('opcache.use_cwd')===true
            &&(string)ini_get('opcache.restrict_api')===''&&function_exists('opcache_invalidate');
        return ['qualified'=>$preload===''&&($off||$activeSafe),'opcache_disabled'=>$off,'preload_disabled'=>$preload==='',
            'cache_mode'=>$off?'disabled':($activeSafe?'validate_every_request':'unsupported'),
            'timestamp_validation'=>$bool('opcache.validate_timestamps'),'revalidate_freq_seconds'=>(int)ini_get('opcache.revalidate_freq')];
    }

    /** First-hop uses an HTTP fence before the installed PHP owner is replaced.
     * Generic ordinary-update handler recognition is not evidence that the
     * special first-hop fence works. Keep this explicit and fail before backup.
     * Do not change host configuration, globally reset caches, or infer a
     * handler from a request header supplied by the operator. */
    public static function firstHopFileRuntime(): array
    {
        $server=(string)($_SERVER['SERVER_SOFTWARE']??'');
        $handler=self::handler($server,PHP_SAPI);
        $cache=self::codeCachePolicy();
        // Native LiteSpeed Enterprise has a separately witnessed HTTP fence.
        // OpenLiteSpeed and active/unobserved LSAPI code caches are not admitted.
        $apache=preg_match('~\AApache(?:/2\.4(?:\.[0-9]+)?(?:\s|$)|$)~D',$server)===1&&in_array(PHP_SAPI,['apache2handler','fpm-fcgi'],true)&&$handler['identified'];
        $lsapi=$handler['server']==='litespeed'&&$handler['handler']==='lsapi'&&$handler['identified'];
        $cacheOk=$cache['qualified']&&(!$lsapi||$cache['opcache_disabled']);
        $qualified=PHP_VERSION_ID>=80200&&($apache||$lsapi)&&$cacheOk;
        $reason=PHP_VERSION_ID<80200?'php_version_below_minimum':(!$cacheOk?'php_cache_unqualified':(!($apache||$lsapi)?'web_handler_unqualified':'qualified'));
        return ['qualified'=>$qualified,'php_version'=>PHP_VERSION,'sapi'=>PHP_SAPI,'server'=>$handler['server'],'handler'=>$handler['handler'],
            'opcache_disabled'=>$cache['opcache_disabled'],'preload_disabled'=>$cache['preload_disabled'],'cache_mode'=>$cache['cache_mode'],'reason'=>$reason,'scope'=>'first_hop_file_fence_only'];
    }

    private static function within(string $p,string $r):bool
    {return $p===$r||str_starts_with($p,$r.'/');}
    private static function canonicalDir(string $p):?string
    {
        $p=rtrim(str_replace('\\','/',$p),'/');
        if($p===''||!str_starts_with($p,'/')||str_contains($p,"\0")||preg_match('~(?:^|/)\.{1,2}(?:/|$)~',$p))return null;
        $real=realpath($p);return is_string($real)&&$real===$p&&is_dir($p)&&!is_link($p)?$real:null;
    }
    private static function bytes(string $value):?int
    {
        $v=trim($value);if($v==='-1')return -1;
        if(!preg_match('/\A([0-9]{1,12})([KMG]?)\z/i',$v,$m))return null;
        return (int)$m[1]*(match(strtoupper($m[2])){'K'=>1024,'M'=>1048576,'G'=>1073741824,default=>1});
    }
    /** Never write a live product path, or follow an alias in private storage. */
    private static function probe(string $storage):bool
    {
        $dir=$storage.'/.update-preflight-'.bin2hex(random_bytes(12));$f=null;
        if(!@mkdir($dir,0700))return false;
        try{
            $a=$dir.'/a';$b=$dir.'/b';$f=@fopen($a,'xb');if(!is_resource($f))return false;
            if(!@chmod($a,0600)||!@flock($f,LOCK_EX|LOCK_NB)||@fwrite($f,'sokna')!==5||!@fflush($f)||!function_exists('fsync')||!@fsync($f))return false;
            if(!@rename($a,$b)||@file_get_contents($b)!=='sokna')return false;
            $d=@fopen($dir,'rb');if(!is_resource($d))return false;
            try{return @fsync($d);}finally{fclose($d);}
        }finally{
            if(is_resource($f))fclose($f);
            @unlink($dir.'/a');@unlink($dir.'/b');@rmdir($dir);
        }
    }
    private static function writableTargets(string $root,array $paths):bool
    {
        foreach($paths as $rel){
            if(!is_string($rel)||$rel===''||str_starts_with($rel,'/')||str_contains($rel,'\\')||str_contains($rel,"\0")||preg_match('~(?:^|/)\.{1,2}(?:/|$)~',$rel))return false;
            $parts=explode('/',$rel);$p=$root;
            foreach($parts as $i=>$part){
                if($part==='')return false;
                $p.='/'.$part;clearstatcache(true,$p);
                if(is_link($p))return false;
                if(file_exists($p)){
                    if(realpath($p)!==$p)return false;
                    if($i<count($parts)-1&&(!is_dir($p)||!is_executable($p)))return false;
                    if($i===count($parts)-1&&(!is_file($p)||!is_readable($p)))return false;
                }else{if(!is_writable(dirname($p)))return false;break;}
                if($i===count($parts)-1&&!is_writable(dirname($p)))return false;
            }
        }
        return true;
    }
    /** Return only a safe machine code; never serialize PDO messages, DSNs,
     * database names, account names, or configuration values into diagnostics. */
    private static function databaseFailureCode(Throwable $e):string
    {
        $message=$e->getMessage();
        $known=[
            'db_update_backup_catalog_not_qualified','db_update_backup_source_unqualified',
            'db_update_backup_catalog_mismatch','db_update_backup_sql_pin_mismatch',
            'db_update_backup_connection_invalid','db_preflight_driver_invalid',
            'db_preflight_version_unknown','db_preflight_version_unsupported',
            'backup_table_catalog_mismatch','backup_unsupported_table',
            'backup_unsupported_schema_object','backup_identifier_unsupported',
            'backup_migration_catalog_mismatch','db_preflight_charset_unsupported',
            'backup_ddl_invalid','backup_generated_column_unsupported',
            'db_preflight_size_unknown','db_grants_schema_unsupported',
            'Public migration ledger is not an exact catalog prefix.',
            'Public migration directory does not exist.',
            'Public migration ledger discovery failed.',
            'Could not acquire the Public migration lock.',
        ];
        if(in_array($message,$known,true))return preg_match('/\A[a-z][a-z0-9_]{2,79}\z/D',$message)?$message:'db_migration_catalog_unqualified';
        if(str_starts_with($message,'Required Public config value '))return 'db_config_value_missing';
        if($e instanceof \PDOException){
            $info=$e->errorInfo??null;
            $state=is_array($info)?(string)($info[0]??''):(string)$e->getCode();
            return preg_match('/\A[A-Z0-9]{5}\z/D',$state)?'pdo_sqlstate_'.$state:'pdo_query_failed';
        }
        return 'database_inspection_unavailable';
    }

    public static function inspect(string $root,string $storage,string $basePath,string $phase,int $packageBytes,array $files,array $deletes,\Closure $database,?string $firstHopEntrySha=null):array
    {
        $checks=[];
        $add=static function(string $id,?bool $ok,mixed $observed,string $required,string $reason)use(&$checks):void{
            $checks[]=['check_id'=>$id,'status'=>$ok===null?'unknown':($ok?'pass':'fail'),'observed'=>$observed,'required'=>$required,'reason'=>$reason];
        };
        $add('php_version',PHP_VERSION_ID>=80200,PHP_VERSION,'PHP >= 8.2','نسخه PHP درخواست واقعی');
        $add('web_sapi',!in_array(PHP_SAPI,['cli','phpdbg','cli-server'],true),PHP_SAPI,'production web SAPI','محیط واقعی پردازش درخواست');
        foreach(self::EXTENSIONS as $ext)$add('ext_'.$ext,extension_loaded($ext),extension_loaded($ext)?'available':'missing',$ext,'افزونه ضروری PHP');
        $handler=self::handler((string)($_SERVER['SERVER_SOFTWARE']??''),PHP_SAPI);
        $add('web_handler',$handler['identified']?true:null,$handler,'identified Apache mod_php/PHP-FPM or LiteSpeed/OLS LSAPI','نوع سرویس و handler واقعی؛ نام پنل ملاک نیست');
        $memory=self::bytes((string)ini_get('memory_limit'));
        $add('memory_limit',$memory===null?null:($memory===-1||$memory>=134217728),$memory,'>= 128 MiB or unlimited','حافظه لازم برای پردازش بسته و گزارش');
        $post=self::bytes((string)ini_get('post_max_size'));$upload=self::bytes((string)ini_get('upload_max_filesize'));
        $direct=isset($_FILES['package'])||($_FILES!==[]);
        $required=$direct?max(1048576,$packageBytes+1048576):1048576;
        $add('post_max_size',$post===null?null:($post===0||$post>=$required),$post,'request capacity >= '.$required,'ظرفیت درخواست');
        $add('upload_max_filesize',$direct?($upload===null?null:$upload>=$packageBytes):true,$upload,$direct?'direct ZIP fits limit':'chunk transport','حد آپلود مستقیم؛ Routine تکه‌ای مستقل است');
        $add('max_execution_time',ini_get('max_execution_time')===false?null:((int)ini_get('max_execution_time')===0||(int)ini_get('max_execution_time')>=30),(int)ini_get('max_execution_time'),'unlimited or >= 30 seconds','حداقل زمان پردازش؛ آزمون قطع/Resume همچنان لازم است');
        $r=self::canonicalDir($root);$s=self::canonicalDir($storage);$d=self::canonicalDir((string)($_SERVER['DOCUMENT_ROOT']??''));
        $script=(string)($_SERVER['SCRIPT_FILENAME']??'');$scriptReal=$script!==''?realpath($script):false;
        $firstHop=false;
        if($firstHopEntrySha!==null&&preg_match('/\A[a-f0-9]{64}\z/D',$firstHopEntrySha)&&$r!==null&&$s!==null&&$script===$r.'/sokna-first-hop.php'&&$scriptReal===$script&&($_SERVER['REQUEST_METHOD']??'')==='POST'){
            try{$firstHop=\Sokna\PublicEdge\Core\PublicLifecycleAdmission::owner($s,static function()use($script,$firstHopEntrySha):bool{
                $st=@lstat($script);return is_array($st)&&($st['mode']&0170000)===0100000&&$st['nlink']===1&&hash_equals($firstHopEntrySha,(string)hash_file('sha256',$script));
            });}catch(Throwable){}
        }
        $rootOk=$r!==null&&$d!==null&&self::within($r,$d)&&is_string($scriptReal)&&$scriptReal===$script&&($firstHop||in_array($scriptReal,[$r.'/index.php',$r.'/emergency.php',$r.'/emergency-next.php'],true));
        $add('document_root',$rootOk,['canonical_component'=>$r!==null,'canonical_document_root'=>$d!==null,'script_in_component'=>$rootOk],'canonical root under document root; known entrypoint','مسیر واقعی بدون alias');
        if($firstHop){$firstHopRuntime=self::firstHopFileRuntime();$add('first_hop_file_runtime',$firstHopRuntime['qualified'],$firstHopRuntime,'qualified Apache mod_php/PHP-FPM or LiteSpeed Enterprise LSAPI with disabled cache; no preload','سازگاری اجرای گذار پیش از پشتیبان‌گیری و قفل نگهداری بررسی می‌شود؛ تنظیمات میزبان تغییر نمی‌کنند');}
        $paths=array_merge(array_column($files,'path'),$deletes);
        if(!$firstHop&&in_array($phase,['activate_prepare','activate'],true)&&array_filter($paths,static fn($p)=>is_string($p)&&preg_match('/\.(?:php[0-9]*|phtml)$/iD',$p))){$cache=self::codeCachePolicy();$add('php_code_cache_coherence',$cache['qualified'],$cache,'cache disabled or validated every request','سازگاری کش PHP قبل از جایگزینی کد');}
        $pathsOk=$r!==null&&is_writable($r)&&is_executable($r)&&self::writableTargets($r,$paths);
        $add('product_permissions',$pathsOk,['target_paths'=>count($paths)],'writable directories, regular files, no symlinks','مجوز و مسیرهای واقعی مقصد');
        $safe=false;$mode='unavailable';
        if($r!==null&&$s!==null&&$d!==null){
            try{$st=(new PublicMaintenanceStorage($r,$s,$d))->status();$safe=($st['safe']??false)===true;$mode=(string)($st['protection_mode']??'unknown');}catch(Throwable){}
        }
        $add('private_storage',$safe&&is_writable((string)$s)&&is_executable((string)$s),$mode,'private resolved and writable storage','حفاظت مسیر داده مطابق قرارداد موجود');
        $add('open_basedir',($r!==null&&$s!==null),ini_get('open_basedir')===''?'unrestricted':'restricted; paths resolved','both roots accessible under effective PHP restrictions','محدودیت مؤثر PHP؛ مسیر حساس افشا نمی‌شود');
        $https=strtolower((string)($_SERVER['HTTPS']??''));
        $add('https',in_array($https,['on','1','true'],true),$https!==''?'server flag present':'not established','direct trusted server HTTPS flag','هدر ورودی X-Forwarded-Proto به‌تنهایی معتبر نیست');
        $uri=parse_url((string)($_SERVER['REQUEST_URI']??''),PHP_URL_PATH);
        $base=rtrim($basePath,'/');
        $routeOk=is_string($uri)&&!str_contains($uri,'%')&&!str_contains($uri,'//')&&
            (preg_match('~\A'.preg_quote($base,'~').'/api/v1/local/update/(?:status|stage|activate|repair|rollback|v[23]/(?:upload/(?:start|chunk|finish)|activate|commit|rollback))/?\z~D',$uri)===1||$uri===$base.'/emergency.php'||($firstHop&&$uri===$base.'/sokna-first-hop.php'&&($_SERVER['REQUEST_URI']??null)===$uri));
        $add('request_route',$routeOk,$routeOk?'recognized update route':'unrecognized','actual request path at configured base','تطبیق مسیر همین درخواست؛ اثبات همه مسیرها جداگانه لازم است');
        $probeOk=false;
        if($safe&&$s!==null&&is_writable($s))try{$probeOk=self::probe($s);}catch(Throwable){}
        $add('filesystem_atomic',$probeOk,$probeOk?'lock/write/fsync/rename/readback':'not established','private scratch atomic write and lock','آزمون موقت بدون تغییر فایل زنده');
        $runtimeOk=!array_filter($checks,static fn($c)=>$c['status']!=='pass');
        $db=null;$dbCallbackInvoked=false;$dbFailure=null;
        if($runtimeOk){
            $dbCallbackInvoked=true;
            try{$db=$database();}catch(Throwable $e){$dbFailure=self::databaseFailureCode($e);}
        }
        $dbObserved=is_array($db)?$db:['available'=>false,'callback_invoked'=>$dbCallbackInvoked,'reason_code'=>$dbFailure??'not_invoked'];
        $add('database_profile',is_array($db)?(($db['ok']??false)===true):null,$dbObserved,'read-only live DB metadata and exact backup profile','عدم احراز دیتابیس مانع عملیات است');
        // Metadata, grants, the persistent archive key, and isolated restore
        // readiness are independent facts. Each remains fail-closed and visible.
        if(in_array($phase,['activate_prepare','activate'],true)){
            $keyOk=is_array($db)&&is_bool($db['backup_key_verified']??null)?$db['backup_key_verified']:null;
            $add('db_backup_key',$keyOk,is_array($db)?($keyOk===true?'verified':'unavailable'):'unverified','existing persistent encryption root usable for authenticated DB backup','کلید پایدار موجود باید قابل استفاده باشد؛ کلید تازه ساخته نمی‌شود');
            $grantsOk=is_array($db)&&is_bool($db['write_grants_verified']??null)?$db['write_grants_verified']:null;
            $add('db_write_grants',$grantsOk,is_array($db)?['verified'=>$db['write_grants_verified']??null,'missing'=>$db['write_grants_missing']??[]]:'unverified','verified required database privileges','مجوزهای تغییر دیتابیس باید اثبات شوند');
            if($phase==='activate_prepare'){
                $restoreTargetOk=is_array($db)&&is_bool($db['restore_target_ready']??null)?$db['restore_target_ready']:null;
                $restoreObserved=is_array($db)?['ready'=>$db['restore_target_ready']??null,'mode'=>$db['restore_target_mode']??'unavailable']:'unverified';
                $add('db_restore_target',$restoreTargetOk,$restoreObserved,'isolated destination capability; exact restore proof before mutation','آمادگی مقصد مستقل؛ اثبات بازیابی در قفل Writer و پیش از تغییر فایل انجام می‌شود');
            }else{
                $restoreVerified=is_array($db)&&is_bool($db['restore_verified']??null)?$db['restore_verified']:null;
                $add('db_restore_readiness',$restoreVerified,is_array($db)?($db['restore_proof_sha256']??'unverified'):'unverified','qualified isolated logical restore','پیش از تغییر فایل محصول، بازیابی واقعی همان نسخه پشتیبان باید اثبات شود');
            }
        }
        $expanded=0;$preimage=0;
        foreach($files as $e)$expanded+=(int)($e['size']??0);
        if($pathsOk)foreach($paths as $rel){if(is_string($rel)&&!is_link($r.'/'.$rel)&&is_file($r.'/'.$rel))$preimage+=(int)@filesize($r.'/'.$rel);}
        $need=max(33554432,2*$packageBytes+2*$expanded+2*$preimage+33554432);
        if(is_array($db)&&is_int($db['estimated_bytes']??null))$need+=min(1073741824,2*$db['estimated_bytes']+33554432);
        $freeRoot=$r!==null?@disk_free_space($r):false;$freeStorage=$s!==null?@disk_free_space($s):false;
        $add('free_space',is_numeric($freeRoot)&&is_numeric($freeStorage)?min($freeRoot,$freeStorage)>=$need:null,['minimum_free_bytes'=>is_numeric($freeRoot)&&is_numeric($freeStorage)?(int)min($freeRoot,$freeStorage):null,'estimated_required_bytes'=>$need],'estimated package + preimages + DB capacity','برآورد محافظه‌کارانه؛ quota و Restore باید جدا اثبات شوند');
        return ['format'=>'sokna-public-update-preflight-v1','phase'=>$phase,'checked_at'=>gmdate('c'),'ok'=>!array_filter($checks,static fn($c)=>$c['status']!=='pass'),'checks'=>$checks];
    }
    public static function assertReady(array $receipt):void
    {
        if(($receipt['ok']??false)!==true)throw new PublicUpdateException('public_update_preflight_failed','پیش‌نیازهای محیط به‌روزرسانی Public احراز نشد.',409,['preflight'=>$receipt]);
    }
}
