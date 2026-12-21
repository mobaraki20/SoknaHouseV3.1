<?php
declare(strict_types=1);
namespace Sokna\PublicEdge\FirstHop;

use Sokna\PublicEdge\Core\PublicLifecycleAdmission;
use Sokna\PublicEdge\Core\Config;
use Sokna\PublicEdge\Core\Database;
use Sokna\PublicEdge\Core\Migrations;
use Sokna\PublicEdge\Backup\PublicUpdateDbBackupProvider;
use Sokna\PublicEdge\Emergency\EmergencyAccessService;
use Sokna\PublicEdge\Emergency\PublicUpdateException;
use Sokna\PublicEdge\Maintenance\PublicMaintenanceStorage;
use Sokna\PublicEdge\Update\RoutinePublicUpdateService;
use Sokna\PublicEdge\Update\PublicUpdatePreflight;

/** Temporary browser adapter, bundled into one file by the existing release tooling.
 * It has no new credential and no independent lifecycle.
 * INTERNAL QA ONLY: fenced apply and installed-owner handoff; no release.
 */
final class BrowserEntry
{
    private const NAME='sokna-first-hop.php';
    private const MAX_EMBEDDED_PACKAGE=8388608;
    private const SESSION='sokna_public_first_hop_inspection';

    private static function finish(int $status,string $code,array $extra=[]): never
    {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['ok'=>$status===200,'code'=>$code,'mutation_authorized'=>false]+$extra,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR);
        exit;
    }

    private static function exactFile(string $p,int $limit): string
    {
        clearstatcache(true,$p);$st=@lstat($p);
        if(!is_array($st)||($st['mode']&0170000)!==0100000||$st['nlink']!==1||realpath($p)!==$p||$st['size']<1||$st['size']>$limit)throw new \RuntimeException('unsafe_evidence');
        $raw=@file_get_contents($p,false,null,0,$limit+1);
        if(!is_string($raw)||strlen($raw)!==$st['size'])throw new \RuntimeException('unreadable_evidence');
        return $raw;
    }

    private static function requestPath(): string
    {
        $uri=$_SERVER['REQUEST_URI']??'';
        $script=$_SERVER['SCRIPT_NAME']??'';
        if(!is_string($uri)||!is_string($script)||$uri!==$script||!preg_match('~\A/(?:[A-Za-z0-9_-]+/)*sokna-first-hop\.php\z~D',$uri)||!empty($_SERVER['PATH_INFO']))self::finish(404,'route_not_qualified');
        return $uri;
    }

    public static function serve(string $reference,string $baseline,?string $packageBase64=null,?string $packageSha=null,bool $foundationMode=false,?array $publisherGenesis=null): never
    {
        ini_set('display_errors','0');
        if($publisherGenesis!==null&&($foundationMode||$packageSha===null||$packageBase64===null))self::finish(409,'first_hop_publisher_genesis_invalid');
        if(function_exists('header_remove'))header_remove('X-Powered-By');
        header('Cache-Control: no-store, private');header('Pragma: no-cache');
        header('X-Content-Type-Options: nosniff');header('X-Frame-Options: DENY');
        header('Referrer-Policy: no-referrer');
        header("Content-Security-Policy: default-src 'none'; form-action 'self'; frame-ancestors 'none'; base-uri 'none'");
        // Forwarded headers and HTTP_HOST never establish TLS or filesystem authority.
        if(!in_array(strtolower((string)($_SERVER['HTTPS']??'')),['on','1','true'],true))self::finish(403,'https_required');
        if(PHP_VERSION_ID<80300||!in_array(PHP_SAPI,['apache2handler','fpm-fcgi','litespeed'],true))self::finish(503,'web_runtime_unqualified');
        $uri=self::requestPath();$root=__DIR__;$entry=$root.'/'.self::NAME;
        $doc=realpath((string)($_SERVER['DOCUMENT_ROOT']??''));
        if(realpath($root)!==$root||!is_string($doc)||($root!==$doc&&!str_starts_with($root,$doc.'/'))||($_SERVER['SCRIPT_FILENAME']??null)!==$entry)self::finish(404,'route_not_qualified');
        try{$entrySha=hash('sha256',self::exactFile($entry,12582912));}catch(\Throwable){self::finish(409,'entry_unqualified');}
        $method=$_SERVER['REQUEST_METHOD']??'';
        if(!in_array($method,['GET','POST'],true)){header('Allow: GET, POST');self::finish(405,'method_not_allowed');}
        if(session_status()!==PHP_SESSION_NONE)self::finish(503,'session_unavailable');
        foreach(['session.use_strict_mode'=>'1','session.use_only_cookies'=>'1','session.use_trans_sid'=>'0'] as $setting=>$value){
            ini_set($setting,$value);if(ini_get($setting)!==$value)self::finish(503,'session_unavailable');
        }
        session_name(self::SESSION);
        session_set_cookie_params(['lifetime'=>0,'path'=>$uri,'secure'=>true,'httponly'=>true,'samesite'=>'Strict']);
        if(!session_start())self::finish(503,'session_unavailable');
        if(!is_string($_SESSION['csrf']??null))$_SESSION['csrf']=bin2hex(random_bytes(32));
        if($method==='GET'){
            $csrf=htmlspecialchars($_SESSION['csrf'],ENT_QUOTES,'UTF-8');
            if($foundationMode){
                header('Content-Type: text/html; charset=utf-8');
                echo '<!doctype html><html lang="fa" dir="rtl"><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>ادامه ارتقای زیرساخت سکنا</title><h1>ارتقای امضاشده زیرساخت</h1><p>همان تراکنش آماده‌شده در کنسول اضطراری. پس از اعمال فایل‌ها، برای تأیید نهایی به کنسول اضطراری برگردید.</p><form method="post"><input type="hidden" name="csrf" value="'.$csrf.'"><label>رمز اضطراری موجود <input name="password" type="password" autocomplete="current-password" required></label><button name="action" value="backup">پشتیبان و بررسی بازیابی</button><button name="action" value="apply">اعمال نسخه امضاشده</button><button name="action" value="handoff">انتقال به تأیید نهایی</button><button name="action" value="rollback">بازگشت امن</button><button name="action" value="abort">لغو پیش از اعمال</button></form></html>';
                exit;
            }
            header('Content-Type: text/html; charset=utf-8');
            echo '<!doctype html><html lang="fa" dir="rtl"><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>بررسی گذار سکنا</title><h1>بررسی نصب موجود JX</h1><p>این ابزار فقط برای آزمون داخلی است؛ اعمال آزمایشی فایل‌ها در فنس موقت انجام می‌شود؛ تأیید نهایی فقط از مسیر اضطراری نصب‌شده است. انتشار مجاز نیست.</p><form method="post"><input type="hidden" name="csrf" value="'.$csrf.'"><label>رمز اضطراری موجود <input name="password" type="password" autocomplete="current-password" required></label><button type="submit">بررسی نصب موجود</button><button type="submit" name="action" value="runtime">بررسی فقط‌خواندنی محیط PHP</button><button type="submit" name="action" value="prepare">آماده‌سازی خصوصی بسته</button><button type="submit" name="action" value="preflight">بررسی پیش‌نیازهای ارتقا</button><button type="submit" name="action" value="backup">آماده‌سازی تراکنش و پشتیبان آزمایشی</button><button type="submit" name="action" value="abort">لغو آماده‌سازی تراکنش</button><button type="submit" name="action" value="apply">اعمال آزمایشی فایل‌ها (بدون بازگشایی)</button><button type="submit" name="action" value="handoff">انتقال به تأیید اضطراری</button><button type="submit" name="action" value="rollback">بازیابی فایل‌های مبدأ</button></form></html>';
            exit;
        }
        if($_FILES!==[]||array_diff(array_keys($_POST),['csrf','password','action'])!==[])self::finish(400,'request_fields_unqualified');
        $action=$_POST['action']??'inspect';
        if(!in_array($action,['inspect','runtime','prepare','preflight','backup','abort','apply','rollback','handoff'],true))self::finish(400,'request_fields_unqualified');
        if(!$foundationMode&&!in_array($action,['inspect','runtime'],true)&&($packageBase64===null||$packageSha===null))self::finish(409,'package_binding_unqualified');
        $csrf=$_POST['csrf']??null;$password=$_POST['password']??null;
        if(!is_string($csrf)||!hash_equals($_SESSION['csrf'],$csrf))self::finish(403,'csrf_invalid');
        // Single-use CSRF. A fresh request must have the existing owner credential again.
        $_SESSION['csrf']=bin2hex(random_bytes(32));
        if(!is_string($password)||$password===''||strlen($password)>1024)self::finish(403,'access_denied');
        try{
            $cfgPath=$root.'/config.php';$override=getenv('SOKNA_PUBLIC_CONFIG');
            if(is_string($override)&&$override!==''&&$override!==$cfgPath)throw new \RuntimeException('config_override_unqualified');
            self::exactFile($cfgPath,1048576);
            if(function_exists('opcache_is_script_cached')&&@opcache_is_script_cached($cfgPath)&&(!function_exists('opcache_invalidate')||!@opcache_invalidate($cfgPath,true)))throw new \RuntimeException('config_cache_unqualified');
            ob_start();
            try{$cfg=require $cfgPath;}finally{$configOutput=ob_get_clean();}
            if($configOutput!=='')throw new \RuntimeException('config_output_unqualified');
            if(!is_array($cfg)||!is_array($cfg['app']??null))throw new \RuntimeException('config_unqualified');
            $base=$cfg['app']['base_path']??'';$storage=$cfg['app']['storage_dir']??'';
            if(!is_string($base)||rtrim($base,'/').'/'.self::NAME!==$uri||!is_string($storage)||$storage===''||realpath($storage)!==$storage||!is_dir($storage))throw new \RuntimeException('installation_binding_unqualified');
            $privacy=(new PublicMaintenanceStorage($root,$storage,$doc))->status();
            if(($privacy['safe']??false)!==true)throw new \RuntimeException('storage_unqualified');
            // Do not create the lifecycle lock or a substitute credential on a broken install.
            $lock=$storage.'/public-update-lifecycle.lock';$ls=@lstat($lock);
            if(!is_array($ls)||($ls['mode']&0170000)!==0100000||$ls['nlink']!==1||realpath($lock)!==$lock)throw new \RuntimeException('lock_unqualified');
            PublicLifecycleAdmission::enter($storage,true,$foundationMode||in_array($action,['abort','apply','rollback','handoff'],true));
            $cred=json_decode(self::exactFile($storage.'/emergency/access.json',65536),true,16,JSON_THROW_ON_ERROR);
            if(($cred['format']??null)!=='sokna-public-emergency-access-v1'||!is_string($cred['password_hash']??null)||!password_get_info($cred['password_hash'])['algo'])throw new \RuntimeException('credential_unqualified');
            $throttle=$storage.'/emergency/login-throttle.json';
            if(file_exists($throttle)||is_link($throttle)){
                $t=json_decode(self::exactFile($throttle,1048576),true,32,JSON_THROW_ON_ERROR);
                if(!is_array($t))throw new \RuntimeException('throttle_unqualified');
            }
            $access=new EmergencyAccessService($storage);$client=trim((string)($_SERVER['REMOTE_ADDR']??'unknown'));
            $before=$access->loginStatus($client);
            if(!$before['allowed'])self::finish(429,'access_locked');
            // Consume a persisted attempt BEFORE verifying the password. A read-only
            // or full throttle store must not turn into unlimited password guesses.
            $after=$access->recordLoginFailure($client);
            if(($before['remaining']>1&&(!$after['allowed']||$after['remaining']!==$before['remaining']-1))||($before['remaining']===1&&$after['allowed'])||$before['remaining']<1)throw new \RuntimeException('throttle_write_unproven');
            if(!$access->verify($password))self::finish(403,'access_denied');
            $access->recordLoginSuccess($client);unset($password,$_POST['password']);
            if(!session_regenerate_id(true))throw new \RuntimeException('session_rotation_failed');
            if($action==='runtime')self::finish(200,'runtime_inspected',['runtime'=>PublicUpdatePreflight::firstHopFileRuntime(),'scope'=>'runtime_only','release_ready'=>false]);
            // The original engine, now invoked only under owner authentication
            // and its existing request-lifetime exclusive lease. No ordinary mutation bypass.
            $routine=new RoutinePublicUpdateService($root,$storage,$root.'/resources/update-trust-v1.json',firstHopPublisherGenesis:$publisherGenesis);
            if(in_array($action,['preflight','backup','abort','apply','rollback','handoff'],true)){
                $config=Config::fromArray($cfg);$provider=PublicUpdateDbBackupProvider::fromInstallation($root,$storage,$config);
                $routine=RoutinePublicUpdateService::fromInstallation($root,$storage,$config,$provider,
                    static function()use($config):bool{try{return (int)Database::connect($config)->query('SELECT 1')->fetchColumn()===1;}catch(\Throwable){return false;}},
                    static fn():array=>(new Migrations(Database::connect($config),$root.'/database/migrations'))->migrate(),
                    static fn():array=>(new Migrations(Database::connect($config),$root.'/database/migrations'))->pendingVersions(),$entrySha,$publisherGenesis);
            }
            if($foundationMode){
                if(!in_array($action,['backup','abort','apply','rollback','handoff'],true))self::finish(409,'foundation_action_required');
                $proof=$routine->continueFoundationTransition($entrySha,$config->string('app.base_url'),rtrim($base,'/'),$action);
                self::finish(200,'foundation_'.$action,['result'=>$proof,'release_ready'=>false]);
            }
            if($packageBase64!==null||$packageSha!==null){
                // The exact package and its pin are embedded by the existing
                // release builder, never provided by POST or uploaded by a visitor.
                if(!is_string($packageBase64)||!is_string($packageSha)||strlen($packageBase64)>11184812||!preg_match('/\A[a-f0-9]{64}\z/D',$packageSha))throw new \RuntimeException('package_binding_unqualified');
                $bytes=base64_decode($packageBase64,true);
                if(!is_string($bytes)||strlen($bytes)<1||strlen($bytes)>self::MAX_EMBEDDED_PACKAGE||!hash_equals($packageSha,hash('sha256',$bytes)))throw new \RuntimeException('package_binding_unqualified');
                if($action==='handoff'){
                    $proof=$routine->handoffFirstHopFiles($reference,$baseline,$entrySha,$packageSha,$config->string('app.base_url'));
                    self::finish(200,'first_hop_handoff_ready',['result'=>$proof,'release_ready'=>false]);
                }
                if($action==='apply'||$action==='rollback'){
                    $baseUrl=$config->string('app.base_url');
                    $proof=$action==='apply'?$routine->applyFirstHopFiles($reference,$baseline,$entrySha,$packageSha,$baseUrl,rtrim($base,'/')):$routine->rollbackFirstHopFiles($reference,$baseline,$entrySha,$packageSha,$baseUrl);
                    self::finish(200,$action==='apply'?'first_hop_files_applied':'first_hop_files_rolled_back',['result'=>$proof,'release_ready'=>false]);
                }
                if($action==='abort'){
                    $proof=$routine->abortFirstHopPreparation($reference,$baseline,$entrySha,$packageSha);
                    self::finish(200,'first_hop_preparation_aborted',['result'=>$proof,'release_ready'=>false]);
                }
                // Do not create even a private package scratch file when the
                // required native reader is absent. No alternate ZIP engine.
                if(!class_exists(\ZipArchive::class))self::finish(409,'zip_unavailable');
                $path=$storage.'/.first-hop-inspect-'.bin2hex(random_bytes(16)).'.zip';
                $oldMask=umask(0077);try{$f=@fopen($path,'xb');}finally{umask($oldMask);}if(!is_resource($f))throw new \RuntimeException('package_scratch_unqualified');
                try{
                    if(!@chmod($path,0600)||fwrite($f,$bytes)!==strlen($bytes)||!fflush($f)||!function_exists('fsync')||!fsync($f))throw new \RuntimeException('package_scratch_unqualified');
                    fclose($f);$f=null;unset($bytes,$packageBase64);
                    $proof=match($action){
                        'prepare'=>$routine->prepareFirstHopStage($reference,$baseline,$entrySha,$path,$packageSha),
                        'preflight'=>$routine->inspectFirstHopActivationEnvironment($reference,$baseline,$entrySha,$path,$packageSha),
                        'backup'=>$routine->prepareFirstHopActivation($reference,$baseline,$entrySha,$path,$packageSha),
                        default=>$routine->inspectFirstHopPackage($reference,$baseline,$entrySha,$path,$packageSha)};
                }finally{
                    if(is_resource($f))fclose($f);
                    if(!@unlink($path))throw new \RuntimeException('package_scratch_cleanup_failed');
                }
                if($action==='backup')self::finish(200,'first_hop_backup_prepared',['result'=>$proof,'release_ready'=>false]);
                if($action==='preflight')self::finish(($proof['environment']['ok']??false)===true?200:409,($proof['environment']['ok']??false)===true?'environment_inspected':'public_update_preflight_failed',['preflight'=>$proof]);
                if($action==='prepare')self::finish(200,'private_stage_prepared',['preparation'=>$proof,'scope'=>'private_stage_only','release_ready'=>false]);
                self::finish(200,'target_inspected',['target'=>$proof,'scope'=>'target_plan_only','release_ready'=>false]);
            }
            $proof=PublicLifecycleAdmission::owner($storage,fn()=> $routine->inspectFirstHopOrigin($reference,$baseline,$entrySha));
            self::finish(200,'origin_inspected',['origin'=>$proof,'scope'=>'origin_only','release_ready'=>false]);
        }catch(PublicUpdateException $e){self::finish(409,$e->errorCode);}
        catch(\Throwable){self::finish(409,'installation_or_lifecycle_unqualified');}
    }
}
