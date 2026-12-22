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
    private static bool $human=false;
    private static bool $foundation=false;
    private static bool $formReady=false;

    private static function h(string $value): string
    {return htmlspecialchars($value,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');}

    /** Browser presentation only. No mutation or authorization is decided here. */
    private static function page(string $heading,string $message,array $actions=[],bool $resume=false,bool $commit=false): never
    {
        header('Content-Type: text/html; charset=utf-8');
        echo '<!doctype html><html lang="fa" dir="rtl"><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>ارتقای Public سکنا</title><main><h1>'.self::h($heading).'</h1><p>'.self::h($message).'</p>';
        if($commit){echo '<p><a href="emergency.php?ui=managed">ورود به کنسول اضطراری و تأیید نهایی</a></p><p>تا ثبت تأیید نهایی و بازگشایی سامانه، فایل موقت را حذف نکنید.</p>';}
        if(self::$formReady&&($actions!==[]||$resume)){
            $csrf=self::h((string)($_SESSION['csrf']??''));
            echo '<form method="post"><input type="hidden" name="csrf" value="'.$csrf.'"><p><label>رمز اضطراری موجود <input name="password" type="password" autocomplete="current-password" required></label></p>';
            foreach($actions as $action=>$label)echo '<p><button type="submit" name="action" value="'.self::h($action).'">'.self::h($label).'</button></p>';
            if($resume){echo '<details><summary>ادامه عملیات قطع‌شده یا بازیابی</summary><p>فقط گامی را که پیش از قطع در جریان بود انتخاب کنید. سامانه هر اقدام نامعتبر را رد می‌کند.</p>';
                $alternatives=self::$foundation?['backup'=>'بررسی و تکمیل پشتیبان']:['runtime'=>'بررسی محیط PHP','prepare'=>'آماده‌سازی بسته','preflight'=>'بررسی پیش‌نیازها','backup'=>'پشتیبان و بررسی بازیابی'];
                $alternatives+=['apply'=>'اعمال یا ادامه اعمال نسخه','handoff'=>'انتقال به تأیید نهایی','abort'=>'لغو پیش از اعمال فایل‌ها','rollback'=>'بازگشت امن'];
                foreach($alternatives as $action=>$label)echo '<p><button type="submit" name="action" value="'.$action.'">'.$label.'</button></p>';
                echo '</details>';}
            echo '</form>';}
        if(self::$formReady&&!$commit)echo '<p><a href="sokna-first-hop.php">بازگشت به صفحه ارتقا</a></p>';
        echo '</main></html>';exit;
    }

    private static function humanResult(int $status,string $code,array $extra): never
    {
        if($status!==200){
            $messages=['access_denied'=>'رمز اضطراری صحیح نیست یا دسترسی مجاز نیست.','csrf_invalid'=>'درخواست منقضی شده است. صفحه را دوباره باز کنید.','access_locked'=>'تعداد تلاش‌های ورود بیش از حد مجاز است.','https_required'=>'این ابزار تنها از اتصال HTTPS معتبر قابل اجراست.','zip_unavailable'=>'افزونه ZIP در PHP در دسترس نیست.','web_runtime_unqualified'=>'محیط PHP برای اجرای ارتقا مناسب نیست.','public_update_preflight_failed'=>'پیش‌نیازهای ارتقا تأیید نشدند. بدون تغییر فایل‌ها متوقف شوید.','first_hop_stage_required'=>'ابتدا بسته را در فضای خصوصی آماده کنید.'];
            self::page('عملیات متوقف شد',($messages[$code]??'این گام در وضعیت فعلی تأیید نشد. تغییر دستی فایل‌ها یا تنظیمات انجام ندهید.').' (کد: '.$code.')',[],self::$formReady);
        }
        $next=match($code){
            'target_inspected'=>['بررسی نصب و بسته موفق بود','ابتدا بسته را در فضای خصوصی آماده کنید. فایل‌های محصول هنوز تغییر نکرده‌اند.',['prepare'=>'آماده‌سازی بسته']],
            'private_stage_prepared'=>['بسته آماده شد','پیش‌نیازهای میزبان را بررسی کنید.',['preflight'=>'بررسی پیش‌نیازهای ارتقا']],
            'environment_inspected'=>['پیش‌نیازها تأیید شدند','پشتیبان معتبر و قابلیت بازیابی باید پیش از اعمال فایل‌ها تأیید شوند.',['backup'=>'پشتیبان‌گیری و بررسی بازیابی']],
            'first_hop_backup_prepared','foundation_backup'=>['پشتیبان و بازیابی تأیید شدند','اکنون می‌توانید نسخه را اعمال کنید. سامانه تا تأیید نهایی بسته می‌ماند.',['apply'=>'اعمال نسخه']],
            'first_hop_files_applied','foundation_apply'=>['فایل‌های نسخه اعمال شدند','برای انتقال کنترل به تأیید نهایی ادامه دهید.',['handoff'=>'انتقال به تأیید نهایی']],
            'first_hop_handoff_ready','foundation_handoff'=>['آماده تأیید نهایی','در کنسول اضطراری وارد شوید و پس از بررسی وضعیت، تأیید نهایی را انجام دهید.',[]],
            'first_hop_files_rolled_back','first_hop_preparation_aborted','foundation_abort','foundation_rollback'=>['بازگشت یا لغو انجام شد','وضعیت سامانه را بررسی کنید. برای شروع دوباره ابتدا نصب موجود را بررسی کنید.',[]],
            'runtime_inspected'=>['بررسی محیط PHP',($extra['runtime']['qualified']??false)===true?'محیط PHP تأیید شد.':'محیط PHP تأیید نشد؛ ادامه ندهید.',($extra['runtime']['qualified']??false)===true?['inspect'=>'بررسی نصب و بسته']:[]],
            default=>['بررسی انجام شد','این نتیجه به تنهایی مجوز اعمال نسخه نیست.',[]],
        };
        $commit=in_array($code,['first_hop_handoff_ready','foundation_handoff'],true);
        self::page($next[0],$next[1],$next[2],false,$commit);
    }


    private static function finish(int $status,string $code,array $extra=[]): never
    {
        http_response_code($status);
        if(self::$human)self::humanResult($status,$code,$extra);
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
        self::$human=str_contains(strtolower((string)($_SERVER['HTTP_ACCEPT']??'')),'text/html');self::$foundation=$foundationMode;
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
        self::$formReady=true;
        if($method==='GET'){
            if($foundationMode)self::page('ادامه ارتقای زیرساخت سکنا','همان تراکنش آماده‌شده در کنسول اضطراری ادامه پیدا می‌کند.',['backup'=>'پشتیبان‌گیری و بررسی بازیابی'],true);
            self::page('بررسی نصب موجود JX','فقط بسته دریافت‌شده از کانال معتبر سکنا و با مجوز نصب استفاده شود. ابتدا نصب و بسته بررسی می‌شوند.',['inspect'=>'بررسی نصب و بسته'],true);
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
