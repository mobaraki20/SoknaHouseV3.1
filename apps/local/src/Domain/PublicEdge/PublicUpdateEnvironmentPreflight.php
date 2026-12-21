<?php
declare(strict_types=1);
namespace Sokna\Local\Domain\PublicEdge;

/** Compatibility gate for the configured, authenticated Public installation.
 * Setup status is supplementary capability evidence, never authority or a backup receipt.
 */
final class PublicUpdateEnvironmentPreflight
{
    public const MIN_PUBLIC_PHP = '8.3.0';
    public static function check(array $status,array $diagnostics,array $setupResponse,string $installationId,string $baseUrl): array
    {
        $fail=static function(string $code,string $message): never {
            throw new PublicEdgeSyncException($code,$message,409);
        };
        $r=$status['routine_update']??null;$d=$diagnostics['routine_update']??null;
        $h=$diagnostics['health']??null;$s=$setupResponse['setup']??null;$p=$setupResponse['preflight']??null;
        if(($status['ok']??null)!==true||($diagnostics['ok']??null)!==true||($setupResponse['success']??null)!==true||!is_array($r)||!is_array($d)||!is_array($h)||!is_array($s)||!is_array($p))
            $fail('public_environment_unverified','اطلاعات زندهٔ محیط Public قابل تأیید نیست.');
        $v=$r['current_version']??null;$tree=$r['managed_tree_sha256']??null;
        if(!is_string($v)||$v===''||$v==='unknown'||!is_string($tree)||preg_match('/^[a-f0-9]{64}$/D',$tree)!==1||($r['active_version']??null)!==$v||($d['current_version']??null)!==$v||($d['active_version']??null)!==$v||($d['managed_tree_sha256']??null)!==$tree||($h['version']??null)!==$v||($s['version']??null)!==$v||$installationId===''||($s['installed']??null)!==true||($s['paired']??null)!==true||($s['installation_id']??null)!==$installationId||($s['base_url']??null)!==$baseUrl||($p['base_url']??null)!==$baseUrl)
            $fail('public_environment_identity_mismatch','هویت محیط Public با اتصال فعلی یکسان نیست.');
        foreach([$r,$d] as $state){
            foreach(['pending_verification','activation_journal','db_forward_fence'] as $k)
                if(!array_key_exists($k,$state)||$state[$k]!==null)$fail('public_environment_lifecycle_pending','عملیات قبلی Public باید پیش از نصب جدید تعیین تکلیف شود.');
            foreach(['interrupted_activation','emergency_state_reconciliation_pending','bridge_unlock_pending','maintenance_release_pending'] as $k)
                if(($state[$k]??false)!==false)$fail('public_environment_lifecycle_pending','عملیات قبلی Public باید پیش از نصب جدید تعیین تکلیف شود.');
            if(($state['managed_tree_matches_expected']??null)===false)$fail('public_environment_identity_mismatch','هویت فایل‌های نصب‌شده Public تأیید نشد.');
        }
        if(($r['staged']??null)!==($d['staged']??null))$fail('public_environment_identity_mismatch','وضعیت بسته در حین پیش‌بررسی تغییر کرده است.');
        if(($h['ok']??null)!==true||($h['component']??null)!=='public-edge'||($h['database']??null)!=='ready'||($h['pending_migrations']??null)!==0||!is_int($h['applied_migrations']??null)||$h['applied_migrations']<1||($h['catalog_migrations']??null)!==$h['applied_migrations'])
            $fail('public_environment_database_unready','دیتابیس یا دفتر مهاجرت‌های Public آماده نیست.');
        $checks=$p['checks']??null;$by=[];
        if(!is_array($checks)||!array_is_list($checks))$fail('public_environment_unverified','پیش‌بررسی محیط Public ناقص است.');
        foreach($checks as $c){
            if(!is_array($c)||!is_string($c['id']??null)||isset($by[$c['id']])||!is_bool($c['ok']??null))$fail('public_environment_unverified','پاسخ پیش‌بررسی محیط Public نامعتبر است.');
            $by[$c['id']]=$c;
        }
        $php=$by['php_version']['current']??null;
        if(!is_string($php)||preg_match('/^\d+\.\d+\.\d+(?:[A-Za-z0-9.+~_-]*)$/D',$php)!==1||($by['php_version']['ok']??null)!==true||version_compare($php,self::MIN_PUBLIC_PHP,'<'))
            $fail('public_environment_php_unsupported','نسخه PHP محیط Public با حداقل نیاز انتشار جدید سازگار نیست.');
        foreach(['pdo','pdo_mysql','json','sodium','openssl','session','zip'] as $ext)
            if(($by['ext_'.$ext]['ok']??null)!==true)$fail('public_environment_extension_'.$ext,'یکی از افزونه‌های ضروری PHP محیط Public در دسترس نیست: '.$ext);
        if(($by['root_write']['ok']??null)!==true)$fail('public_environment_root_unwritable','مسیر فایل‌های Public برای به‌روزرسانی قابل نوشتن نیست.');
        if(($by['https']['ok']??null)!==true||($by['url_path']['ok']??null)!==true)$fail('public_environment_transport_unready','مسیر یا ارتباط امن Public آماده نیست.');
        // Legacy setup checks its DEFAULT storage, not necessarily installed storage.
        // Never infer installed-storage readiness or a recoverable DB backup from that result.
        return ['compatibility_checked'=>true,'minimum_php'=>self::MIN_PUBLIC_PHP,'installed_version'=>$v,'managed_tree_sha256'=>$tree,
            'installed_storage_verified'=>false,'database_backup_restore_verified'=>false,
            'legacy_backup_evidence_required'=>true,'production_authorized'=>false];
    }
}
