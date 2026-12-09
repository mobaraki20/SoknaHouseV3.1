<?php
declare(strict_types=1);

namespace Sokna\Local\Domain\System;

use Throwable;

/**
 * Small diagnostic index inside the Local support bundle. Windows Services
 * owns the complete signed journal and machine diagnostics: never copy raw
 * HTTP envelopes, keys, machine paths, payloads, or idempotency tokens here.
 * A failed read is UNKNOWN, never evidence of an idle/healthy engine.
 */
final class MaintenanceSupportEvidence
{
    /** Display evidence only; never authorizes or replaces the engine's gates. */
    public static function stageIdentity(array $result,string $packageRef,string $actor): ?array
    {
        $data=$result['data']??null;
        if(($result['ok']??false)!==true||!is_array($data)||
            !preg_match('/^[a-f0-9]{64}\.zip$/D',$packageRef))return null;
        $op=$data['operation']??null;$receipt=$data['receipt']??null;
        if(!is_array($op)||!is_array($receipt)||
            ($op['operation_type']??null)!=='update.local-stage'||($op['state']??null)!=='staged'||
            ($op['operator_id']??null)!==$actor||($op['package_ref']??null)!==$packageRef||
            !preg_match('/^[a-fA-F0-9]{32}$/D',(string)($op['operation_id']??''))||
            ($receipt['format']??null)!=='sokna-maintenance-staged-release-v1'||($receipt['schema_version']??null)!==1||
            ($receipt['operator_authorized']??null)!==true||($receipt['signature_verified']??null)!==false||
            ($receipt['artifact_integrity_verified']??null)!==true||($receipt['preflight_identity_match']??null)!==true||
            ($receipt['activation_performed']??null)!==false||($receipt['database_mutation_performed']??null)!==false||
            ($receipt['package_sha256']??null)!==substr($packageRef,0,64)||
            !preg_match('/^[a-f0-9]{64}$/D',(string)($receipt['manifest_sha256']??''))||
            !preg_match('/^[a-zA-Z0-9._:-]{1,160}$/D',(string)($receipt['release_set_id']??''))||
            !is_int($receipt['sequence']??null)||$receipt['sequence']<=0)return null;
        return ['stage_operation_id'=>$op['operation_id'],'package_sha256'=>$receipt['package_sha256'],
            'manifest_sha256'=>$receipt['manifest_sha256'],'release_set_id'=>$receipt['release_set_id'],'sequence'=>$receipt['sequence']];
    }

    public static function capture(MaintenanceSupervisorClient $client): array
    {
        $started=microtime(true);
        try{$connection=$client->connectionDiagnostics(false);}catch(Throwable){$connection=['error_code'=>'MAINTENANCE_CONNECTION_PROBE_FAILED','authenticated'=>false];}
        $cap=self::readCapabilities($client);
        try{$ops=$client->updateOperations();}catch(Throwable){$ops=['ok'=>false,'state'=>'unavailable','code'=>'MAINTENANCE_OPERATION_READ_FAILED'];}
        $firstCode=self::shortCode($cap['code']??'');$attempts=1;
        // One bounded, newly signed, read-only recheck after other evidence is
        // captured. Never retry auth/identity/contract/explicit readiness errors.
        if(($connection['authenticated']??false)===true&&($cap['state']??'')==='unavailable'&&
            in_array($firstCode,['maintenance_http_timeout','maintenance_unreachable','maintenance_http_0','maintenance_http_408','maintenance_http_429','maintenance_http_502','maintenance_http_503','maintenance_http_504'],true)){
            $cap=self::readCapabilities($client);$attempts++;
        }
        $result=self::summarize($cap,$ops);
        $result['capabilities']['attempts']=$attempts;
        $result['capabilities']['first_attempt_code']=$firstCode;
        $result['connection']=[
            'discovery'=>self::shortCode($connection['discovery']??'unverified'),
            'web_adapter_key'=>self::shortCode($connection['web_adapter_key']??'unverified'),
            'signed_health'=>self::shortCode($connection['signed_health']??'unverified'),
            'http_status'=>is_int($connection['http_status']??null)?$connection['http_status']:null,
            'error_code'=>self::shortCode($connection['error_code']??'MAINTENANCE_CONNECTION_UNKNOWN'),
            'authenticated'=>($connection['authenticated']??false)===true,
            'state'=>($connection['authenticated']??false)===true?'authenticated':'unverified',
            'health_endpoint_state'=>($connection['signed_health']??'')==='valid'?'responding':'unverified',
        ];
        $result['elapsed_ms']=(int)round((microtime(true)-$started)*1000);
        return $result;
    }

    private static function readCapabilities(MaintenanceSupervisorClient $client): array
    {
        try{return $client->updateCapabilities();}
        catch(Throwable){return ['ready'=>false,'state'=>'unavailable','code'=>'MAINTENANCE_CAPABILITY_READ_FAILED'];}
    }

    /** @param array<string,mixed> $cap @param array<string,mixed> $ops */
    public static function summarize(array $cap,array $ops): array
    {
        $ok=($ops['ok']??false)===true;
        $capCode=self::shortCode($cap['code']??'MAINTENANCE_CAPABILITY_UNAVAILABLE');
        $capState=(string)($cap['state']??'unavailable');
        $ready=($cap['ready']??false)===true&&$capState==='ready';
        $knownBlocked=in_array($capState,['foundation_required','verification_only'],true);
        $readiness=$ready?'confirmed_ready':($knownBlocked?'confirmed_blocked':'unknown');
        $result=[
            'format'=>'sokna-maintenance-local-support-index-v1',
            'captured_at_utc'=>gmdate('c'),
            'authority'=>'windows_maintenance_supervisor',
            'full_engine_diagnostics'=>'windows_services_support_bundle',
            'transport'=>'signed_read_only',
            'capabilities'=>[
                'state'=>self::shortCode($cap['state']??'unavailable'),
                'blocking_code'=>$capCode,
                'readiness_state'=>$readiness,
                'install_ready'=>$readiness==='unknown'?null:$ready,
                'verification_ready'=>is_bool($cap['verification_ready']??null)?$cap['verification_ready']:null,
                'inbox_transport_available'=>is_bool($cap['inbox_transport_available']??null)?$cap['inbox_transport_available']:null,
            ],
            'operations'=>[
                'evidence_available'=>$ok,
                'state'=>self::shortCode($ops['state']??'unavailable'),
                'error_code'=>$ok?'':self::shortCode($ops['code']??'OPERATION_EVIDENCE_UNAVAILABLE'),
                // Unknown must not be represented as 0, or clear a recovery gate.
                'active_count'=>$ok?(int)($ops['active_count']??0):null,
                'blocking_count'=>$ok?(int)($ops['blocking_count']??0):null,
                'requires_recovery'=>$ok?(($ops['requires_recovery']??false)===true):null,
                'history_available'=>$ok?(($ops['history_available']??false)===true):false,
                'history_error'=>$ok?self::shortCode($ops['history_error']??''):'',
                'active'=>$ok?self::operations($ops['active_operations']??[]):[],
                'blocking'=>$ok?self::operations($ops['blocking_operations']??[]):[],
                'recent'=>$ok&&($ops['history_available']??false)===true?self::operations($ops['recent_operations']??[]):[],
            ],
        ];
        return $result;
    }

    /** Translate only known engine reasons; raw messages may contain private paths. */
    public static function preflightFailure(array $result): array
    {
        $record=is_array($result['data']['operation']??null)?$result['data']['operation']:[];
        $reason=self::failureReason($record['result_message']??'');
        if($reason==='')$reason=self::shortCode($result['error_code']??'')?:'PACKAGE_PREFLIGHT_REJECTED';
        $message=match($reason){
            'MAINTENANCE_VERSION_TOO_OLD'=>'سرویس به‌روزرسانی با این بسته سازگار نیست؛ نسخه سرویس باید بررسی شود.',
            'LOCAL_REBIND_UNIQUE_SIGNED_BASELINE_REQUIRED','LOCAL_REBIND_TRUSTED_PREVIOUS_IDENTITY_REQUIRED','LOCAL_BASELINE_MISMATCH','LOCAL_IDENTITY_REBIND_NOT_APPLICABLE'=>'تطبیق نسخه نصب‌شده تأیید نشد؛ بسته پشتیبانی سرویس‌های ویندوز را دریافت کن.',
            'LOCAL_REBIND_VERIFIED_R8_JUNCTION_REQUIRED'=>'مسیر نصب لوکال تأیید نشد؛ بسته پشتیبانی سرویس‌های ویندوز را دریافت کن.',
            'LOCAL_STABLE_RECOVERY_OVERLAY_REPAIR_REQUIRED','STABLE_RECOVERY_EXISTING_OVERLAY_NOT_QUALIFIED'=>'مسیر بازیابی آماده نیست؛ بسته پشتیبانی سرویس‌های ویندوز را دریافت کن.',
            default=>'بررسی فایل تأیید نشد؛ بسته پشتیبانی سرویس‌های ویندوز را دریافت کن.',
        };
        return ['code'=>$reason,'message'=>$message];
    }

    private static function failureReason(mixed $message): string
    {
        if(!is_string($message))return '';
        $known=[
            'Maintenance Supervisor does not meet the Release Set minimum version.'=>'MAINTENANCE_VERSION_TOO_OLD',
            'Update Engine does not meet the Release Set minimum version.'=>'MAINTENANCE_VERSION_TOO_OLD',
            'Installed release identity does not match any exact supported baseline.'=>'LOCAL_BASELINE_MISMATCH',
        ];
        if(isset($known[$message]))return $known[$message];
        foreach(['LOCAL_REBIND_UNIQUE_SIGNED_BASELINE_REQUIRED','LOCAL_REBIND_TRUSTED_PREVIOUS_IDENTITY_REQUIRED',
            'LOCAL_REBIND_VERIFIED_R8_JUNCTION_REQUIRED','LOCAL_IDENTITY_REBIND_NOT_APPLICABLE',
            'LOCAL_STABLE_RECOVERY_OVERLAY_REPAIR_REQUIRED','STABLE_RECOVERY_EXISTING_OVERLAY_NOT_QUALIFIED'] as $code)
            if($message===$code||str_starts_with($message,$code.':'))return $code;
        return '';
    }

    private static function shortCode(mixed $code): string
    {
        if(!is_string($code)||$code==='')return '';
        // Never accept arbitrary strings (e.g., HTTP body, path, key) as codes.
        return preg_match('/^[A-Za-z][A-Za-z0-9_.-]{0,99}$/D',$code)===1?$code:'invalid_or_redacted';
    }

    private static function operations(mixed $records): array
    {
        if(!is_array($records))return [];
        $out=[];
        foreach(array_slice($records,0,10) as $op){
            if(!is_array($op))continue;
            $id=(string)($op['operation_id']??'');
            $id=preg_match('/^[a-fA-F0-9-]{16,64}$/D',$id)===1?$id:'';
            $at=(string)($op['updated_at_utc']??$op['finished_at_utc']??$op['created_at_utc']??'');
            if(strlen($at)>48||($at!==''&&strtotime($at)===false))$at='';
            $out[]=[
                'operation_id'=>$id,
                'operation_type'=>self::shortCode($op['operation_type']??''),
                'state'=>self::shortCode($op['state']??''),
                'result_code'=>self::shortCode($op['result_code']??''),
                'cause_code'=>self::failureReason($op['result_message']??''),
                'updated_at_utc'=>$at,
            ];
        }
        return $out;
    }
}
