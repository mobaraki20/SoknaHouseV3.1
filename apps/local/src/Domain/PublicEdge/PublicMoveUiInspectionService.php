<?php
declare(strict_types=1);

namespace Sokna\Local\Domain\PublicEdge;

use Closure;
use Throwable;

/**
 * R258 QA only: read-only entry point for the small-cafe move screen.
 *
 * The sole proof callback MUST be a trusted server-side signed deployment
 * binding preflight (currently PublicOriginRebindService::preflight).
 * An error or a mismatching Public installation is NEVER promoted to consent.
 * This class has no credential, config, ledger or cutover write operations.
 */
final class PublicMoveUiInspectionService
{
    private readonly Closure $sameInstancePreflight;
    private readonly ?Closure $targetHealthProbe;
    private readonly ?Closure $targetSetupProbe;

    public function __construct(
        private readonly string $currentBaseUrl,
        private readonly string $authorityPhase,
        callable $sameInstancePreflight,
        ?callable $targetHealthProbe = null,
        ?callable $targetSetupProbe = null
    ) {
        $this->sameInstancePreflight=Closure::fromCallable($sameInstancePreflight);
        $this->targetHealthProbe=$targetHealthProbe!==null?Closure::fromCallable($targetHealthProbe):null;
        $this->targetSetupProbe=$targetSetupProbe!==null?Closure::fromCallable($targetSetupProbe):null;
    }

    /** @return array<string,mixed> */
    public function inspect(string $requestedTarget): array
    {
        $base=PublicMoveDecisionEngine::classify(
            $this->currentBaseUrl,$requestedTarget,$this->authorityPhase
        );
        // Validation and authority recovery still fail closed. Only the exact
        // same-URL route below gets a distinct read-only destination check.
        // An identical URL is not proof of an identical installation after DNS cutover.
        // Only a healthy, installed, unpaired destination can enter the fresh replacement flow.
        // The setup hint is not ownership evidence; signed owner approval and the empty DB gate remain mandatory.
        if (($base['reason_code']??'')==='already_selected' && $this->targetSetupProbe!==null) {
            if (!in_array($this->authorityPhase,['active','resync_required','reenroll_required'],true) || $this->targetHealthProbe===null)
                return self::finish($base,'local_recovery_required','blocked','وضعیت اتصال فعلی برای انتقال تأیید نشده است.');
            try {
                $url=(string)$base['target_base_url'];
                $health=($this->targetHealthProbe)($url);
                $setup=($this->targetSetupProbe)($url);
                if (!is_array($health)||($health['ok']??false)!==true||($health['component']??'')!=='public-edge'||($health['database']??'')!=='ready'||(int)($health['pending_migrations']??-1)!==0||!is_string($health['version']??null)||trim($health['version'])==='')
                    return self::finish($base,'target_not_ready','blocked','وب عمومی مقصد آماده نیست.');
                if (!self::isFreshSetup($setup,$url))
                    return self::finish($base,'same_url_not_fresh','blocked','این آدرس به نصب تازه و متصل‌نشده تأیید نشده است. اتصال را تغییر ندهید.');
                if(($setup['replacement_authority_protocol']??0)!==1)return self::finish($base,'fresh_destination_update_required','blocked','ابتدا وب عمومی مقصد را به نسخه پشتیبان انتقال نسل اتصال به‌روزرسانی کنید.');
                $base['target_health_verified']=true;$base['target_version']=$health['version'];
                return self::finish($base,'same_url_fresh_owner_required','awaiting_owner','مقصد تازه در همان دامنه شناسایی شد؛ تأیید مالک مقصد و مدیر Local لازم است.');
            } catch (Throwable) {
                return self::finish($base,'same_url_probe_failed','blocked','وضعیت مقصد هم‌آدرس احراز نشد. انتقال آغاز نشده است.');
            }
        }
        if (($base['reason_code']??'')!=='health_not_checked') return $base;
        if (!in_array($this->authorityPhase,['active','resync_required','reenroll_required'],true)) {
            return self::finish($base,'local_recovery_required','blocked',
                'اتصال فعلی ابتدا باید از وضعیت بازیابی خارج شود؛ انتقال آغاز نشده است.');
        }
        if (($base['current_base_url']??null)===null) {
            return self::finish($base,'connection_not_configured','blocked',
                'ابتدا اتصال فعلی وب عمومی باید روشن و تأیید شود.');
        }
        // R300: verify that the actual destination URL serves a ready Public,
        // even if the old Public is offline and its signed rebind probe cannot
        // be used. Health is NOT identity proof or permission to cut over.
        if($this->targetHealthProbe!==null){
            try{$health=($this->targetHealthProbe)((string)$base['target_base_url']);}
            catch(PublicEdgeSyncException $e){
                return self::finish($base,$e->httpStatus===404?'target_http_404':'target_unreachable',
                    'blocked','مسیر وب عمومی مقصد در دسترس نیست یا پاسخ سلامت معتبر ندارد.');
            }catch(Throwable){
                return self::finish($base,'target_health_check_failed','blocked',
                    'سلامت وب عمومی مقصد بررسی نشد؛ انتقال هنوز آغاز نشده است.');
            }
            if(!is_array($health)||($health['ok']??false)!==true||
                ($health['component']??'')!=='public-edge'||
                ($health['database']??'')!=='ready'||
                (int)($health['pending_migrations']??-1)!==0||
                !is_string($health['version']??null)||trim($health['version'])===''){
                return self::finish($base,'target_not_ready','blocked',
                    'وب عمومی مقصد آماده نیست؛ اتصال قبلی بدون تغییر باقی می‌ماند.');
            }
            $base['target_health_verified']=true;
            $base['target_version']=$health['version'];
        }
        if($this->targetSetupProbe!==null){
            try{$setup=($this->targetSetupProbe)((string)$base['target_base_url']);}
            catch(Throwable){$setup=null;}
            if(self::isFreshSetup($setup,(string)$base['target_base_url'])){
                if(($setup['replacement_authority_protocol']??0)!==1)return self::finish($base,'fresh_destination_update_required','blocked','ابتدا وب عمومی مقصد را به نسخه پشتیبان انتقال نسل اتصال به‌روزرسانی کنید.');
                return self::finish($base,'fresh_destination_owner_required','awaiting_owner','مقصد تازه آماده است؛ تأیید مالک مقصد لازم است.');
            }
        }
        if($this->authorityPhase==='reenroll_required')return self::finish($base,'local_recovery_required','blocked','برای بازیابی بدون مبدأ، مقصد باید نصب تازه و متصل‌نشده باشد.');
        if($this->authorityPhase==='resync_required'){
            // Preflight for SAME-instance rebind categorically requires active
            // authority. Calling it here ALWAYS produces not-active, which
            // R299 incorrectly reported as a fresh-owner determination.
            // Use independent owner attestation without trusting health as ID.
            return self::finish($base,'target_ready_owner_identity_unproven','awaiting_owner',
                'مقصد سالم است؛ اتصال قبلی نیازمند بازهمگام‌سازی است. مالک این Public باید مستقل تأیید کند.');
        }
        try {
            $proof=($this->sameInstancePreflight)((string)$base['target_base_url']);
        } catch (PublicEdgeSyncException $e) {
            if(in_array($e->errorCode,['public_url_invalid','public_not_configured',
                'public_origin_target_pwa_incomplete','public_origin_target_health_mismatch'],true)){
                return self::finish($base,'signed_preflight_target_not_ready','blocked',
                    'پیش‌بررسی مقصد آماده نیست؛ انتقال مجاز نشده است.');
            }
            // Invalid/absent shared-secret proof does not establish identity.
            // Destination health was verified independently above; owner proof
            // is mandatory for any different or unverified installation.
            return self::finish($base,'target_ready_owner_identity_unproven','awaiting_owner',
                'هویت یکسان مقصد ثابت نشده است؛ تأیید مستقل مالک Public لازم است.');
        } catch (Throwable) {
            return self::finish($base,'same_instance_preflight_failed','blocked',
                'پیش‌بررسی فنی مقصد با خطا مواجه شد؛ انتقال انجام نشده است.');
        }
        // Only signed, server-generated SAME-instance preflight evidence can
        // reach this point. Never trust a JSON body or a frontend flag as proof.
        if (!is_array($proof) ||
            ($proof['ok']??false)!==true ||
            ($proof['target_health_verified']??false)!==true ||
            !is_string($proof['public_instance_id']??null) ||
            trim($proof['public_instance_id'])==='' ||
            !is_string($proof['current_base_url']??null) ||
            !is_string($proof['target_base_url']??null) ||
            !hash_equals((string)$base['current_base_url'],$proof['current_base_url']) ||
            !hash_equals((string)$base['target_base_url'],$proof['target_base_url'])) {
            return self::finish($base,'signed_preflight_incomplete','blocked',
                'شواهد تأیید هویت این مقصد کافی نیست؛ انتقال شروع نشده است.');
        }
        return self::finish($base,'same_instance_verified','ready_for_review',
            'مقصد همان وب عمومی فعلی است و پیش‌بررسی فنی تأیید شد. تغییر آدرس هنوز انجام نشده است.');
    }

    /** Unauthenticated hint only; never authorizes pairing or bypasses the remote empty DB gate. */
    public static function isFreshSetup(mixed $setup,string $url): bool
    {
        return is_array($setup)&&($setup['installed']??null)===true&&($setup['paired']??null)===false&&
            ($setup['installation_id']??null)===''&&($setup['base_url']??null)===$url;
    }

    /** Only the realtime relay counts, not a census of all Public-only data.
     * Missing or invalid signed diagnostics MUST NOT be reported as zero. */
    public static function sourceQueueWarning(mixed $relay): array
    {
        $unknown=['state'=>'unknown','active'=>null,'expired'=>null];
        if(!is_array($relay)||!empty($relay['error']))return $unknown;
        foreach(['queued','claimed','claimed_stale','expired_due'] as $key){
            if(!is_int($relay[$key]??null)||$relay[$key]<0||$relay[$key]>1000000000)return $unknown;
        }
        return ['state'=>'observed','active'=>$relay['queued']+$relay['claimed']+$relay['claimed_stale'],
            'expired'=>$relay['expired_due'],'observed_at'=>gmdate('Y-m-d\TH:i:s\Z')];
    }

    /** Every response remains read-only; no transfer or remote intake toggles. */
    private static function finish(array $base,string $reason,string $route,string $message): array
    {
        $base['reason_code']=$reason;
        $base['route']=$route;
        $base['state']=$route==='ready_for_review'?'awaiting_confirmation':'needs_attention';
        $base['next_step']=match($route) {
            'ready_for_review'=>'separate_verified_commit_required',
            'awaiting_owner'=>'independent_owner_consent_required',
            default=>'none'
        };
        $base['message']=$message;
        $base['read_only']=true;
        $base['writes_performed']=false;
        $base['safe_to_cutover']=false;
        $base['local_connection_preserved']=true;
        return $base;
    }
}
