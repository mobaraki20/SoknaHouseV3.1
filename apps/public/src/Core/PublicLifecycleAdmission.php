<?php
declare(strict_types=1);
namespace Sokna\PublicEdge\Core;

/** Request-lifetime admission on the existing independent lifecycle mutex.
 * Ordinary requests may write (including GET/session/nonce paths). Only the
 * enumerated updater controls own an exclusive lease. Never change authentication.
 */
final class PublicLifecycleAdmission
{
    private static $handle = null;
    private static string $path = '';
    private static bool $exclusive = false;

    public static function isHttp(): bool { return PHP_SAPI !== 'cli' && PHP_SAPI !== 'phpdbg'; }
    private static function path(string $storage): string {
        $root = realpath($storage);
        if ($root === false || !is_dir($root) || !is_readable($root) || !is_executable($root))
            throw new \RuntimeException('public_lifecycle_storage_unavailable');
        return rtrim($root, '/\\').'/public-update-lifecycle.lock';
    }
    private static function sameFile($f, string $path): bool {
        clearstatcache(true, $path); $a=@lstat($path); $b=fstat($f);
        return $a!==false && $b!==false && ($a['mode']&0170000)===0100000 &&
            $a['dev']===$b['dev'] && $a['ino']===$b['ino'];
    }
    public static function hasScope(): bool { return is_resource(self::$handle); }
    public static function enter(string $storage, bool $exclusive=false, bool $maintenanceAllowed=false): void {
        $path=self::path($storage);
        if(self::hasScope()) {
            if(self::$path!==$path || ($exclusive && !self::$exclusive) || !self::sameFile(self::$handle,$path))
                throw new \RuntimeException('public_lifecycle_scope_mismatch');
            return;
        }
        clearstatcache(true,$path); $before=@lstat($path);
        if($before!==false && ($before['mode']&0170000)!==0100000) throw new \RuntimeException('public_lifecycle_lock_unavailable');
        $f=@fopen($path,'c+b');
        if($f===false) throw new \RuntimeException('public_lifecycle_lock_unavailable');
        try {
            if(!self::sameFile($f,$path)) throw new \RuntimeException('public_lifecycle_lock_unavailable');
            if(!flock($f,($exclusive?LOCK_EX:LOCK_SH)|LOCK_NB)) throw new \RuntimeException('public_update_maintenance');
            if(!self::sameFile($f,$path)) throw new \RuntimeException('public_lifecycle_lock_unavailable');
            $dir=dirname($path).'/routine-update-v2';clearstatcache(true,$dir);$d=@lstat($dir);
            if($d!==false && (($d['mode']&0170000)!==0040000 || !is_readable($dir) || !is_executable($dir)))
                throw new \RuntimeException('public_lifecycle_storage_unavailable');
            $marker=$dir.'/activation.lock';clearstatcache(true,$marker);
            if(!$maintenanceAllowed && @lstat($marker)!==false) throw new \RuntimeException('public_update_maintenance');
            self::$handle=$f;self::$path=$path;self::$exclusive=$exclusive;
            // Do not register an early shutdown release: PHP holds the resource
            // through all request shutdown handlers, including session writes.
        } catch(\Throwable $e) { fclose($f);throw $e; }
    }
    public static function assertDatabaseScope(string $storage): void {
        if(!self::isHttp())return;
        if(!self::hasScope() || self::$path!==self::path($storage) || !self::sameFile(self::$handle,self::$path))
            throw new \RuntimeException('public_lifecycle_scope_required');
    }
    public static function owner(string $storage, callable $work): mixed {
        if(!self::hasScope() || !self::$exclusive || self::$path!==self::path($storage) || !self::sameFile(self::$handle,self::$path))
            throw new \RuntimeException('public_lifecycle_exclusive_required');
        return $work();
    }
    public static function storage(array $cfg,string $root): string {
        $p=trim((string)($cfg['app']['storage_dir']??''));return $p!==''?$p:$root.'/storage';
    }
    public static function stop(): never {
        http_response_code(503);header('Retry-After: 3');header('Cache-Control: no-store');header('Content-Type: application/json; charset=utf-8');
        echo '{"ok":false,"error":"public_update_maintenance"}';exit;
    }
    public static function admit(array $cfg,string $root,bool $exclusive=false,bool $maintenanceAllowed=false): void {
        if(!self::isHttp())return;
        try{self::enter(self::storage($cfg,$root),$exclusive,$maintenanceAllowed);}catch(\Throwable){self::stop();}
    }
    public static function front(array $cfg,string $root,string $method,string $uri): void {
        // Exact canonical paths only; do not infer owner rights from a substring,
        // query parameter, URL-encoded alias, or arbitrary request header.
        require_once $root.'/src/Http/PublicPath.php';
        $base=\Sokna\PublicEdge\Http\PublicPath::normalizeBasePath((string)($cfg['app']['base_path']??''));
        $p=parse_url($uri,PHP_URL_PATH);$p=is_string($p)?rtrim($p,'/'):'';
        $owner=false;$read=false;
        if($method==='GET' && $p===$base.'/health')$read=true;
        if($method==='POST'){
            $routes=['status','stage','activate','repair','rollback'];
            foreach(['v2','v3'] as $v)foreach(['upload/start','upload/chunk','upload/finish','activate','commit','rollback'] as $a)$routes[]=$v.'/'.$a;
            foreach($routes as $route)if($p===$base.'/api/v1/local/update/'.$route){$owner=true;break;}
        }
        self::admit($cfg,$root,$owner,$owner||$read);
    }
    public static function configured(string $root): void {
        if(!self::isHttp())return;
        $p=$root.'/config.php';clearstatcache(true,$p);
        if(!is_file($p)) { if(is_file($root.'/install.lock')||is_link($p))self::stop();return; }
        try{if(function_exists('opcache_invalidate'))@opcache_invalidate($p,true);$cfg=require $p;if(!is_array($cfg))self::stop();self::admit($cfg,$root);}catch(\Throwable){self::stop();}
    }
    public static function emergencyEntry(string $root): void {
        if(!self::isHttp())return;
        // Immutable emergency.php already loads Database.php before owner selection.
        // Hook there, preserving every protected byte, not by modifying the frozen loader.
        $script=realpath((string)($_SERVER['SCRIPT_FILENAME']??''));
        if($script!==$root.'/emergency.php' && $script!==$root.'/emergency-next.php')return;
        $p=trim((string)(getenv('SOKNA_PUBLIC_CONFIG')?:$root.'/config.php'));
        try {
            clearstatcache(true,$p);if(function_exists('opcache_invalidate'))@opcache_invalidate($p,true);
            $cfg=require $p;if(!is_array($cfg))self::stop();
            $method=(string)($_SERVER['REQUEST_METHOD']??'');$a=$_GET['action']??'';
            $allowed=is_string($a)&&(($method==='GET'&&$a==='')||($method==='POST'&&in_array($a,['login','logout','commit','rollback'],true)));
            self::admit($cfg,$root,true,$allowed);
        }catch(\Throwable){self::stop();}
    }
}
