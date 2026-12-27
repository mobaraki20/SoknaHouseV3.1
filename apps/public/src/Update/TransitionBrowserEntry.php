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
    private static bool $authenticated=false;
    private static string $checkpoint='initial';
    private static array $diagnostics=[];
    private static string $scriptNonce='';
    private static ?array $transition=null;

    /** Keep the existing request-lifetime mutex; only the browser adapter waits.
     * A persistent marker is checked AFTER the same exclusive lock is held.
     * This distinguishes ordinary concurrent requests from real journal work. */
    private static function acquireLifecycle(string $storage,int $waitMs=8000):void
    {
        $deadline=hrtime(true)+max(0,min(8000,$waitMs))*1000000;
        do {
            try{PublicLifecycleAdmission::enter($storage,true,true);return;}
            catch(\RuntimeException $e){if($e->getMessage()!=='public_update_maintenance')throw $e;}
            if(hrtime(true)>=$deadline)throw new \RuntimeException('first_hop_lifecycle_busy');
            usleep(100000);
        }while(true);
    }

    /** Route only the SAME existing journal. Every selected engine operation
     * independently verifies its stage, preimages, marker and backup proof.
     * No marker removal, trust change, or mutation is performed here. */
    private static function transitionAction(string $storage,string $entrySha,string $packageSha,bool $recover):array
    {
        PublicLifecycleAdmission::owner($storage,static fn()=>true);
        $dir=$storage.'/routine-update-v2';$s=json_decode(self::exactFile($dir.'/state.json',8388608),true,64,JSON_THROW_ON_ERROR);
        $reject=static function():never{throw new \RuntimeException('first_hop_other_lifecycle');};
        if(!is_array($s)||($s['format']??null)!=='sokna-public-routine-update-state-v2'||($s['managed_tree_policy']??null)!=='sokna-public-runtime-excluded-v1')$reject();
        foreach(['db_forward_fence','staged','activation_journal','pending_verification'] as $k)if(!array_key_exists($k,$s))$reject();
        if($s['db_forward_fence']!==null||($s['bridge_unlock_pending']??false)!==false||array_key_exists('lab_db_backup_unlock_tx',$s)||array_key_exists('lab_db_backup_unlock',$s))$reject();
        $j=$s['activation_journal'];$st=$s['staged'];clearstatcache(true,$dir.'/activation.lock');$marker=@lstat($dir.'/activation.lock');
        if($j===null){
            if($st!==null||$s['pending_verification']!==null||$marker!==false)$reject();
            return [$recover?'idle':'readiness',null];
        }
        $b=is_array($j)?($j['first_hop_v1']??null):null;$v=is_array($b)?($b['target_version']??null):null;$phase=is_array($j)?($j['phase']??null):null;
        if(!is_array($j)||!is_array($st)||!is_array($b)||($st['first_hop_v1']??null)!==$b||($b['format']??null)!=='sokna-first-hop-private-stage-v1'||($b['launcher_sha256']??null)!==$entrySha||($b['package_sha256']??null)!==$packageSha||($st['package_sha256']??null)!==$packageSha||!is_string($v)||!preg_match('/\A[A-Za-z0-9][A-Za-z0-9._+-]{0,95}\z/D',$v)||($j['version']??null)!==$v||($st['version']??null)!==$v)$reject();
        if(!in_array($phase,['db_backup_prepare','first_hop_fence','first_hop_apply','first_hop_applied','first_hop_handoff','first_hop_rollback','first_hop_handoff_rollback','pending_external_verification','first_hop_cleanup'],true))$reject();
        if($phase==='first_hop_cleanup')return ['commit',$v]; // never undo a durable Commit boundary
        if($phase==='db_backup_prepare')return [(!$recover&&$marker!==false&&($j['lab_db_backup_verified']??false)===true)?'apply':'abort',$v];
        if($marker===false)$reject();
        if($recover||in_array($phase,['first_hop_apply','first_hop_rollback','first_hop_handoff_rollback'],true))return ['rollback',$v];
        if($phase==='first_hop_fence')return ['apply',$v];
        return ['handoff',$v];
    }

    private static function diagnosticReason(\Throwable $e):string
    {
        $safe=['unsafe_evidence','unreadable_evidence','config_override_unqualified','config_cache_unqualified','config_output_unqualified','config_unqualified','installation_binding_unqualified','storage_unqualified','lock_unqualified','public_lifecycle_storage_unavailable','public_lifecycle_scope_mismatch','public_lifecycle_lock_unavailable','public_update_maintenance','first_hop_lifecycle_busy','first_hop_other_lifecycle','first_hop_existing_maintenance','credential_unqualified','throttle_unqualified','throttle_write_unproven','session_rotation_failed','package_binding_unqualified','package_scratch_unqualified','package_scratch_cleanup_failed','host_handler_baseline_invalid','host_handler_product_rules_changed','host_handler_unrecognized','host_handler_php_slot_below_minimum'];
        $m=$e->getMessage();if(in_array($m,$safe,true))return $m;
        if(self::$authenticated&&$e instanceof PublicUpdateException){
            if($e->errorCode==='first_hop_origin_unqualified'){
                if(str_starts_with($m,'Installed reference file mismatch: '))return 'origin_reference_file_mismatch';
                return match($m){
                    'Trusted JX reference mismatch.'=>'origin_reference_mismatch',
                    'Invalid installation or storage path.'=>'origin_path_invalid',
                    'Unsafe or missing regular file.'=>'origin_file_unqualified',
                    'Invalid temporary inspection entry.'=>'origin_entry_invalid',
                    'Temporary inspection entry changed.'=>'origin_entry_changed',
                    'Evidence exceeds size limit.'=>'origin_evidence_too_large',
                    'Evidence changed or is unreadable.'=>'origin_evidence_unreadable',
                    'Invalid existing installation evidence.'=>'origin_evidence_invalid',
                    'Existing installation identity missing.'=>'origin_install_identity_missing',
                    'Existing JX ledger or version mismatch.'=>'origin_ledger_version_mismatch',
                    'Existing lifecycle work must be resolved first.'=>'origin_lifecycle_busy',
                    'Existing maintenance fence must be resolved first.'=>'origin_maintenance_pending',
                    'Open first-hop transaction is not qualified.'=>'origin_transaction_unqualified',
                    'Open first-hop maintenance fence changed.'=>'origin_maintenance_changed',
                    'Emergency lifecycle must be resolved first.'=>'origin_emergency_pending',
                    'Unqualified host handler or changed product rules.'=>'origin_host_rules_unqualified',
                    'Host rules changed during inspection.'=>'origin_host_rules_changed',
                    'Aliased product path.'=>'origin_path_alias',
                    'Unreadable product path.'=>'origin_product_unreadable',
                    'Unexpected or changed product paths.'=>'origin_inventory_mismatch',
                    'Canonical JX tree mismatch.'=>'origin_canonical_tree_mismatch',
                    'Existing ledger does not identify this origin.'=>'origin_product_pin_mismatch',
                    'Unqualified host ini filename.'=>'origin_ini_filename_unqualified',
                    'Unqualified host ini drift.'=>'origin_ini_drift_unqualified',
                    'Existing recovery ledger differs from origin/runtime evidence.'=>'origin_recovery_pin_mismatch',
                    'Source changed before apply.'=>'origin_changed_before_apply',
                    default=>'origin_unclassified',
                };
            }
            // Product exceptions use stable internal codes; never return a raw
            // exception message, path, context or stack to the browser.
            if(preg_match('/\A[a-z][a-z0-9_]{1,79}\z/D',$e->errorCode))return $e->errorCode;
        }
        return 'unexpected_at_'.self::$checkpoint;
    }
    private static function safeErrorDetails(\Throwable $e):array
    {
        $x=['checkpoint'=>self::$checkpoint,'reason'=>self::diagnosticReason($e)];
        if(self::$authenticated){try{$x['runtime']=PublicUpdatePreflight::firstHopFileRuntime();}catch(\Throwable){}}
        if(self::$authenticated&&$e instanceof PublicUpdateException&&$e->errorCode==='first_hop_handoff_unverified'){
            $rows=$e->context['probe']??null;$safe=[];
            if(is_array($rows))foreach($rows as $row){
                if(!is_array($row))continue;
                $route=in_array($row['route']??null,['managed','direct'],true)?$row['route']:'unknown';
                $error=in_array($row['transport_error']??null,['','tls','timeout','transport','read'],true)?$row['transport_error']:'read';
                $safe[]=['route'=>$route,'status'=>is_int($row['status']??null)?$row['status']:0,'body_read'=>($row['body_read']??false)===true,'body_bytes'=>is_int($row['body_bytes']??null)?max(0,min(65536,$row['body_bytes'])):0,'login_form'=>($row['login_form']??false)===true,'password_field'=>($row['password_field']??false)===true,'fence_marker'=>($row['fence_marker']??false)===true,'transport_error'=>$error];
            }
            if($safe!==[])$x['probe']=$safe;
        }
        return $x;
    }

    private static function h(string $value): string
    {return htmlspecialchars($value,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');}

    /** One owner gesture; the existing server endpoints remain the authority.
     * The password remains in the current page's closure, never storage or URL.
     * New requests use new CSRF tokens, and Commit is the installed owner POST. */
    private static function automaticPage():never
    {
        header('Content-Type: text/html; charset=utf-8');
        $csrf=self::h((string)($_SESSION['csrf']??''));$nonce=self::h(self::$scriptNonce);
        echo '<!doctype html><html lang="fa" dir="rtl"><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>ارتقای سکنا</title><style nonce="'.$nonce.'">body{margin:0;background:#f4f4ef;color:#24312a;font:16px Tahoma,Arial,sans-serif;line-height:1.9}main{max-width:560px;margin:6vh auto;padding:24px;background:white;border:1px solid #dfe3dd;border-radius:12px}h1{font-size:23px;margin-top:0}label,input,button{display:block;width:100%;box-sizing:border-box}input,button{font:inherit;padding:12px;border-radius:8px}input{border:1px solid #aeb8b0;margin:8px 0 16px}button{border:0;background:#16664d;color:white}button:disabled{opacity:.55}#status{white-space:pre-wrap;overflow-wrap:anywhere}code{direction:ltr;unicode-bidi:isolate}</style><main><h1>ارتقای یک‌باره سکنا</h1><p>با رمز اضطراری موجود، سامانه بررسی، پشتیبان‌گیری، نصب و تأیید را خودکار انجام می‌دهد. در صورت شکست، فقط تراکنش متعلق به همین بسته به شکل امن بازیابی می‌شود. در طول عملیات صفحه را باز نگه دارید.</p><form id="transition-form" method="post" autocomplete="off"><input type="hidden" name="csrf" value="'.$csrf.'"><label>رمز اضطراری<input type="password" name="password" autocomplete="current-password" required></label><button type="submit" id="start" disabled>شروع یا ادامه ارتقا</button></form><noscript>برای اجرای یک‌باره، جاوااسکریپت مرورگر لازم است.</noscript><p id="status" role="status" aria-live="polite">آماده شروع</p></main><script nonce="'.$nonce.'">';
        echo self::automaticScript();echo '</script></html>';exit;
    }

    private static function automaticScript():string
    {
        return <<<'JS'
(() => {
'use strict';
const form=document.getElementById('transition-form'), button=document.getElementById('start'), status=document.getElementById('status');
const entry=new URL('sokna-first-hop.php',location.href), consoleUrl=new URL('emergency.php?ui=managed',entry), health=new URL('health',entry);
const media='application/vnd.sokna.first-hop+json';
const sleep=ms=>new Promise(r=>setTimeout(r,ms));
const say=t=>{status.textContent=t;};
const failure=(code,reason='',transient=false)=>Object.assign(new Error(code),{reason,transient});
async function request(url,opts={}){
    try{return await fetch(url,{credentials:'same-origin',cache:'no-store',redirect:'error',...opts});}
    catch(e){throw failure('connection_interrupted','',true);}
}
async function token(){
    const r=await request(entry,{headers:{Accept:'text/html'}});
    if(r.status===503||r.status===423)throw failure('first_hop_lifecycle_busy','',true);
    if(!r.ok)throw failure('launcher_unavailable');
    const doc=new DOMParser().parseFromString(await r.text(),'text/html');
    const v=doc.querySelector('input[name="csrf"]')?.value;
    if(!/^[a-f0-9]{64}$/.test(v||''))throw failure('csrf_invalid');return v;
}
async function hop(action,password){
    // Retry only before an operation acquired its mutex, or after a lost GET.
    // An ambiguous POST is reconciled through the existing journal, not replayed.
    for(let i=0;i<7;i++){
        let csrf;try{csrf=await token();}catch(e){if(!e.transient||i===6)throw e;say('در انتظار دسترسی به سامانه…');await sleep(1000);continue;}
        const r=await request(entry,{method:'POST',headers:{Accept:'application/json'},body:new URLSearchParams({action,password,csrf})});
        let j;try{j=await r.json();}catch(e){throw failure('connection_interrupted','',true);}
        if(j.code==='first_hop_lifecycle_busy'||j.reason==='first_hop_lifecycle_busy'||(r.status===503&&j.error==='public_update_maintenance')){
            if(i===6)throw failure('first_hop_lifecycle_busy');say('در انتظار پایان درخواست‌های جاری سامانه…');await sleep(1200);continue;
        }
        if(!r.ok||j.ok!==true)throw failure(j.code||'transition_failed',j.reason||'');
        return j;
    }
    throw failure('first_hop_lifecycle_busy');
}
async function consoleRequest(action='',fields={},deadline=Date.now()+45000){
    const u=new URL(consoleUrl);if(action)u.searchParams.set('action',action);
    // Native web servers can retain the old maintenance rule briefly after
    // exact handoff. Poll only read-only GETs. Never replay an ambiguous POST.
    for(;;){
        const r=await request(u,{headers:{Accept:media},...(action?{method:'POST',body:new URLSearchParams(fields)}:{})});
        if([502,503,504].includes(r.status)){
            if(action)throw failure('installed_owner_unavailable','',true);
            if(Date.now()>=deadline)throw failure('installed_owner_unavailable');
            say('در انتظار کنسول تأیید نهایی…');await sleep(1500);continue;
        }
        let j;try{j=await r.json();}catch(e){throw failure('installed_owner_unavailable');}
        if(!r.ok||j.ok!==true)throw failure(j.error||'installed_owner_unavailable');return j;
    }
}
async function complete(password,expected){
    // This is a new request to the actual installed owner, not a bypass of Commit.
    // One finite readiness budget across attempts; a lost POST is reconciled
    // by a new authenticated view, never repeated based on a transport error.
    const deadline=Date.now()+45000;
    for(let attempt=0;attempt<4;attempt++){
        try{
            let view=await consoleRequest('',{},deadline);
            if(view.authenticated!==true){await consoleRequest('login',{csrf:view.csrf,emergency_password:password},deadline);view=await consoleRequest('',{},deadline);}
            if(view.authenticated!==true)throw failure('access_denied');
            if(!(view.committed===true&&view.active_version===expected.target_version)){
                if(view.commit_required!==true||view.target_version!==expected.target_version||view.package_sha256!==expected.package_sha256)throw failure('first_hop_other_lifecycle');
                say('تأیید نهایی نسخه و سلامت پایگاه داده…');
                await consoleRequest('commit',{csrf:view.csrf,confirmation:'commit',transition_package_sha256:expected.package_sha256,transition_target_version:expected.target_version},deadline);
                view=await consoleRequest('',{},deadline);
            }
            if(view.committed!==true||view.active_version!==expected.target_version)throw failure('commit_not_verified');
            let r;for(;;){r=await request(health,{headers:{Accept:'application/json'}});if(![502,503,504].includes(r.status))break;if(Date.now()>=deadline)throw failure('commit_health_unverified');await sleep(1500);}
            const h=await r.json();
            if(!r.ok||h.ok!==true||h.version!==expected.target_version||h.database!=='ready'||h.pending_migrations!==0||h.routine_update?.active_version!==expected.target_version||h.routine_update?.pending_verification!==false||h.routine_update?.maintenance_release_pending!==false)throw failure('commit_health_unverified');
            say('ارتقا با موفقیت انجام شد.\nنسخه: '+expected.target_version);return;
        }catch(e){if(!e.transient||attempt===3||Date.now()>=deadline)throw e;await sleep(1500);}
    }
}
async function run(password){
    let next='advance',expected=null,restarts=0,ambiguous=0,committing=false;
    try{
        for(let i=0;i<14;i++){
            say(next==='backup'?'پشتیبان‌گیری و بررسی واقعی بازیابی…':'بررسی وضعیت و ادامه خودکار ارتقا…');
            let j;
            try{j=await hop(next,password);}catch(e){
                if(e.transient&&ambiguous++<3){next='advance';continue;}throw e;
            }
            if(j.transition?.target_version&&j.transition?.package_sha256)expected=j.transition;
            if(j.code==='readiness_inspected'){next='backup';continue;}
            if(j.code==='first_hop_backup_prepared'||j.code==='first_hop_files_applied'){next='advance';continue;}
            if(j.code==='first_hop_handoff_ready'||j.code==='first_hop_commit_ready'){
                if(!expected)throw failure('commit_identity_missing');committing=true;await complete(password,expected);return true;
            }
            if(j.code==='first_hop_preparation_aborted'||j.code==='first_hop_files_rolled_back'){
                if(restarts++<1){next='advance';continue;}throw failure('recovered_previous_version');
            }
            throw failure('unexpected_transition_state');
        }
        throw failure('transition_step_limit');
    }catch(e){
        let recovered=false,idle=false;
        // Never roll back past the installed-owner Commit boundary. The
        // recover action itself refuses every unrelated or unproven journal.
        if(!committing&&!['access_denied','access_locked','csrf_invalid','first_hop_lifecycle_busy','first_hop_other_lifecycle','first_hop_existing_maintenance','recovered_previous_version'].some(c=>c===e.message||c===e.reason)){
            try{say('بررسی بازگشت امن همین تراکنش…');const j=await hop('recover',password);recovered=['first_hop_files_rolled_back','first_hop_preparation_aborted'].includes(j.code);idle=j.code==='first_hop_idle';}catch(_){}
        }
        const reason=e.reason?(' / '+e.reason):'';
        const explanation={first_hop_lifecycle_busy:'درخواست‌های جاری هنوز پایان نیافته‌اند؛ هیچ قفلی شکسته نشده است.',first_hop_other_lifecycle:'تراکنش دیگری یا وضعیت تأییدنشده وجود دارد؛ تغییری در آن انجام نشد.',access_denied:'رمز اضطراری تأیید نشد.',access_locked:'ورود موقتاً محدود شده است.',commit_not_verified:'ثبت نهایی هنوز تأیید نشده است.'}[e.message]||'';
        say((recovered?'ارتقا کامل نشد؛ بازگشت همین تراکنش تأیید شد.':(idle?'ارتقا انجام نشد؛ تراکنش فعال این بسته یافت نشد. سلامت نصب قبلی هنوز تأیید نشده است.':'ارتقا متوقف شد. فایل‌ها یا قفل‌ها را دستی تغییر ندهید.'))+'\n'+(explanation?explanation+'\n':'')+e.message+reason);return false;
    }
}
form.addEventListener('submit',async e=>{
    e.preventDefault();if(button.disabled)return;
    let password=form.elements.password.value;if(!password)return;
    button.disabled=true;form.elements.password.value='';form.elements.password.disabled=true;
    let done=false;try{done=await run(password);}finally{password='';form.elements.password.disabled=done;button.disabled=done;}
});
button.disabled=false;
})();
JS;
    }

    /** Browser presentation only. No mutation or authorization is decided here. */
    private static function page(string $heading,string $message,array $actions=[],bool $resume=false,bool $commit=false): never
    {
        header('Content-Type: text/html; charset=utf-8');
        echo '<!doctype html><html lang="fa" dir="rtl"><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>ارتقای Public سکنا</title><main><h1>'.self::h($heading).'</h1><p>'.self::h($message).'</p>';
        if(self::$diagnostics!==[]){echo '<dl>';foreach(self::$diagnostics as $key=>$value){if(is_bool($value))$value=$value?'YES':'NO';if(is_string($value)||is_int($value))echo '<dt>'.self::h((string)$key).'</dt><dd><code>'.self::h((string)$value).'</code></dd>';}echo '</dl>';}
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
        // Show only safe reason/check identifiers, never paths, DB data, credentials
        // or the unfiltered exception message. Keep existing machine JSON contract.
        foreach(['checkpoint','reason'] as $k)if(is_string($extra[$k]??null))self::$diagnostics[$k]=$extra[$k];
        foreach(($extra['runtime']??[]) as $k=>$v)if(is_scalar($v))self::$diagnostics[$k==='reason'?'runtime_reason':$k]=$v;
        foreach(($extra['preflight']['environment']['checks']??[]) as $c)if(is_string($c['check_id']??null)&&($c['status']??null)!=='pass')self::$diagnostics[$c['check_id']]=$c['status']??'unknown';
        if($status!==200){
            $messages=['access_denied'=>'رمز اضطراری صحیح نیست یا دسترسی مجاز نیست.','csrf_invalid'=>'درخواست منقضی شده است. صفحه را دوباره باز کنید.','access_locked'=>'تعداد تلاش‌های ورود بیش از حد مجاز است.','https_required'=>'این ابزار تنها از اتصال HTTPS معتبر قابل اجراست.','zip_unavailable'=>'افزونه ZIP در PHP در دسترس نیست.','web_runtime_unqualified'=>'محیط PHP برای اجرای ارتقا مناسب نیست.','public_update_preflight_failed'=>'پیش‌نیازهای ارتقا تأیید نشدند. بدون تغییر فایل‌ها متوقف شوید.','first_hop_stage_required'=>'ابتدا بسته را در فضای خصوصی آماده کنید.'];
            self::page('عملیات متوقف شد',($messages[$code]??'این گام در وضعیت فعلی تأیید نشد. تغییر دستی فایل‌ها یا تنظیمات انجام ندهید.').' (کد: '.$code.')',[],self::$formReady);
        }
        $next=match($code){
            'readiness_inspected'=>['بررسی نصب، بسته و پیش‌نیازها موفق بود','بسته، محیط و اطلاعات اولیه دیتابیس بررسی شدند. پشتیبان‌گیری واقعی هنوز انجام نشده است.',['prepare'=>'آماده‌سازی بسته']],
            'target_inspected'=>['بررسی نصب و بسته موفق بود','ابتدا بسته را در فضای خصوصی آماده کنید. فایل‌های محصول هنوز تغییر نکرده‌اند.',['prepare'=>'آماده‌سازی بسته']],
            'private_stage_prepared'=>['بسته آماده شد','پیش‌نیازهای میزبان را بررسی کنید.',['preflight'=>'بررسی پیش‌نیازهای ارتقا']],
            'environment_inspected'=>['پیش‌نیازها تأیید شدند','پشتیبان معتبر و قابلیت بازیابی باید پیش از اعمال فایل‌ها تأیید شوند.',['backup'=>'پشتیبان‌گیری و بررسی بازیابی']],
            'first_hop_backup_prepared','foundation_backup'=>['پشتیبان و بازیابی تأیید شدند','اکنون می‌توانید نسخه را اعمال کنید. سامانه تا تأیید نهایی بسته می‌ماند.',['apply'=>'اعمال نسخه']],
            'first_hop_files_applied','foundation_apply'=>['فایل‌های نسخه اعمال شدند','برای انتقال کنترل به تأیید نهایی ادامه دهید.',['handoff'=>'انتقال به تأیید نهایی']],
            'first_hop_handoff_ready','foundation_handoff'=>['آماده تأیید نهایی','در کنسول اضطراری وارد شوید و پس از بررسی وضعیت، تأیید نهایی را انجام دهید.',[]],
            'first_hop_files_rolled_back','first_hop_preparation_aborted','foundation_abort','foundation_rollback'=>['بازگشت یا لغو انجام شد','وضعیت سامانه را بررسی کنید. برای شروع دوباره ابتدا نصب موجود را بررسی کنید.',[]],
            'runtime_inspected'=>['بررسی محیط PHP',($extra['runtime']['qualified']??false)===true?'محیط PHP تأیید شد.':'محیط PHP تأیید نشد؛ ادامه ندهید.',($extra['runtime']['qualified']??false)===true?['readiness'=>'بررسی کامل نصب، بسته و پیش‌نیازها']:[]],
            default=>['بررسی انجام شد','این نتیجه به تنهایی مجوز اعمال نسخه نیست.',[]],
        };
        $commit=in_array($code,['first_hop_handoff_ready','foundation_handoff'],true);
        self::page($next[0],$next[1],$next[2],false,$commit);
    }


    private static function finish(int $status,string $code,array $extra=[]): never
    {
        http_response_code($status);
        if(self::$transition!==null)$extra['transition']=self::$transition;
        if(self::$human)self::humanResult($status,$code,$extra);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['ok'=>$status===200,'code'=>$code,'mutation_authorized'=>false]+$extra,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR);
        exit;
    }

    private static function exactFile(string $p,int $limit): string
    {
        clearstatcache(true,$p);$st=@lstat($p);
        if(!is_array($st)||($st['mode']&0170000)!==0100000||$st['nlink']!==1||realpath($p)!==$p||$st['size']<1||$st['size']>$limit)throw new \RuntimeException('unsafe_evidence');
        $raw=@file_get_contents($p,false,null,0,$st['size']+1);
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
        self::$scriptNonce=base64_encode(random_bytes(18));
        header("Content-Security-Policy: default-src 'none'; script-src 'nonce-".self::$scriptNonce."'; style-src 'nonce-".self::$scriptNonce."'; connect-src 'self'; form-action 'self'; frame-ancestors 'none'; base-uri 'none'");
        // Forwarded headers and HTTP_HOST never establish TLS or filesystem authority.
        if(!in_array(strtolower((string)($_SERVER['HTTPS']??'')),['on','1','true'],true))self::finish(403,'https_required');
        if(PHP_VERSION_ID<80200||!in_array(PHP_SAPI,['apache2handler','fpm-fcgi','litespeed'],true))self::finish(503,'web_runtime_unqualified');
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
            if(self::$human&&$packageSha!==null)self::automaticPage();
            self::page('بررسی نصب موجود JX','فقط بسته دریافت‌شده از کانال معتبر سکنا و با مجوز نصب استفاده شود. ابتدا نصب و بسته بررسی می‌شوند.',['readiness'=>'بررسی کامل نصب، بسته و پیش‌نیازها'],true);
        }
        if($_FILES!==[]||array_diff(array_keys($_POST),['csrf','password','action'])!==[])self::finish(400,'request_fields_unqualified');
        $action=$_POST['action']??'inspect';
        if(!in_array($action,['inspect','readiness','runtime','prepare','preflight','backup','abort','apply','rollback','handoff','advance','recover'],true))self::finish(400,'request_fields_unqualified');
        if(!$foundationMode&&!in_array($action,['inspect','runtime'],true)&&($packageBase64===null||$packageSha===null))self::finish(409,'package_binding_unqualified');
        $csrf=$_POST['csrf']??null;$password=$_POST['password']??null;
        if(!is_string($csrf)||!hash_equals($_SESSION['csrf'],$csrf))self::finish(403,'csrf_invalid');
        // Single-use CSRF. A fresh request must have the existing owner credential again.
        $_SESSION['csrf']=bin2hex(random_bytes(32));
        if(!is_string($password)||$password===''||strlen($password)>1024)self::finish(403,'access_denied');
        try{
            self::$checkpoint='configuration';$cfgPath=$root.'/config.php';$override=getenv('SOKNA_PUBLIC_CONFIG');
            if(is_string($override)&&$override!==''&&$override!==$cfgPath)throw new \RuntimeException('config_override_unqualified');
            self::exactFile($cfgPath,1048576);
            if(function_exists('opcache_is_script_cached')&&@opcache_is_script_cached($cfgPath)&&(!function_exists('opcache_invalidate')||!@opcache_invalidate($cfgPath,true)))throw new \RuntimeException('config_cache_unqualified');
            ob_start();
            try{$cfg=require $cfgPath;}finally{$configOutput=ob_get_clean();}
            if($configOutput!=='')throw new \RuntimeException('config_output_unqualified');
            if(!is_array($cfg)||!is_array($cfg['app']??null))throw new \RuntimeException('config_unqualified');
            $base=$cfg['app']['base_path']??'';$storage=$cfg['app']['storage_dir']??'';
            if(!is_string($base)||rtrim($base,'/').'/'.self::NAME!==$uri||!is_string($storage)||$storage===''||realpath($storage)!==$storage||!is_dir($storage))throw new \RuntimeException('installation_binding_unqualified');
            self::$checkpoint='private_storage';$privacy=(new PublicMaintenanceStorage($root,$storage,$doc))->status();
            if(($privacy['safe']??false)!==true)throw new \RuntimeException('storage_unqualified');
            // Do not create the lifecycle lock or a substitute credential on a broken install.
            self::$checkpoint='lifecycle_lock';$lock=$storage.'/public-update-lifecycle.lock';$ls=@lstat($lock);
            if(!is_array($ls)||($ls['mode']&0170000)!==0100000||$ls['nlink']!==1||realpath($lock)!==$lock)throw new \RuntimeException('lock_unqualified');
            // Hold the original exclusive lease before authentication or journal readback.
            self::acquireLifecycle($storage);
            self::$checkpoint='credential';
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
            self::$authenticated=true;self::$checkpoint='session_rotation';$access->recordLoginSuccess($client);unset($password,$_POST['password']);
            if(!session_regenerate_id(true))throw new \RuntimeException('session_rotation_failed');
            self::$checkpoint='lifecycle_state';
            if(!$foundationMode&&in_array($action,['advance','recover'],true)){
                if(!is_string($packageSha)||!preg_match('/\A[a-f0-9]{64}\z/D',$packageSha))throw new \RuntimeException('package_binding_unqualified');
                [$action,$targetVersion]=self::transitionAction($storage,$entrySha,$packageSha,$action==='recover');
                if($targetVersion!==null)self::$transition=['target_version'=>$targetVersion,'package_sha256'=>$packageSha];
                if($action==='idle')self::finish(200,'first_hop_idle');
                if($action==='commit')self::finish(200,'first_hop_commit_ready');
            }elseif(!$foundationMode&&!in_array($action,['abort','apply','rollback','handoff','runtime'],true)){
                clearstatcache(true,$storage.'/routine-update-v2/activation.lock');
                if(@lstat($storage.'/routine-update-v2/activation.lock')!==false)throw new \RuntimeException('first_hop_existing_maintenance');
            }
            self::$checkpoint='runtime';if($action==='runtime')self::finish(200,'runtime_inspected',['runtime'=>PublicUpdatePreflight::firstHopFileRuntime(),'scope'=>'runtime_only','release_ready'=>false]);
            // The original engine, now invoked only under owner authentication
            // and its existing request-lifetime exclusive lease. No ordinary mutation bypass.
            $routine=new RoutinePublicUpdateService($root,$storage,$root.'/resources/update-trust-v1.json',firstHopPublisherGenesis:$publisherGenesis);
            if(in_array($action,['readiness','preflight','backup','abort','apply','rollback','handoff'],true)){
                self::$checkpoint='runtime_wiring';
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
                self::$checkpoint='package';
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
                        'readiness'=>$routine->inspectFirstHopReadiness($reference,$baseline,$entrySha,$path,$packageSha),
                        'prepare'=>$routine->prepareFirstHopStage($reference,$baseline,$entrySha,$path,$packageSha),
                        'preflight'=>$routine->inspectFirstHopActivationEnvironment($reference,$baseline,$entrySha,$path,$packageSha),
                        'backup'=>$routine->prepareFirstHopActivation($reference,$baseline,$entrySha,$path,$packageSha),
                        default=>$routine->inspectFirstHopPackage($reference,$baseline,$entrySha,$path,$packageSha)};
                }finally{
                    if(is_resource($f))fclose($f);
                    if(!@unlink($path))throw new \RuntimeException('package_scratch_cleanup_failed');
                }
                if($action==='readiness'&&is_string($proof['target']['target_version']??null))self::$transition=['target_version'=>$proof['target']['target_version'],'package_sha256'=>$packageSha];
                if($action==='readiness')self::finish(($proof['environment']['ok']??false)===true?200:409,($proof['environment']['ok']??false)===true?'readiness_inspected':'public_update_preflight_failed',['preflight'=>$proof,'runtime'=>PublicUpdatePreflight::firstHopFileRuntime()]);
                if($action==='backup')self::finish(200,'first_hop_backup_prepared',['result'=>$proof,'release_ready'=>false]);
                if($action==='preflight')self::finish(($proof['environment']['ok']??false)===true?200:409,($proof['environment']['ok']??false)===true?'environment_inspected':'public_update_preflight_failed',['preflight'=>$proof]);
                if($action==='prepare')self::finish(200,'private_stage_prepared',['preparation'=>$proof,'scope'=>'private_stage_only','release_ready'=>false]);
                self::finish(200,'target_inspected',['target'=>$proof,'scope'=>'target_plan_only','release_ready'=>false]);
            }
            self::$checkpoint='origin';$proof=PublicLifecycleAdmission::owner($storage,fn()=> $routine->inspectFirstHopOrigin($reference,$baseline,$entrySha));
            self::finish(200,'origin_inspected',['origin'=>$proof,'scope'=>'origin_only','release_ready'=>false]);
        }catch(PublicUpdateException $e){self::finish(409,$e->errorCode,self::safeErrorDetails($e));}
        catch(\Throwable $e){if($e->getMessage()==='first_hop_lifecycle_busy'){header('Retry-After: 2');self::finish(423,'first_hop_lifecycle_busy',self::safeErrorDetails($e));}if(in_array($e->getMessage(),['first_hop_other_lifecycle','first_hop_existing_maintenance'],true))self::finish(409,$e->getMessage(),self::safeErrorDetails($e));self::finish(409,'installation_or_lifecycle_unqualified',self::safeErrorDetails($e));}
    }
}
