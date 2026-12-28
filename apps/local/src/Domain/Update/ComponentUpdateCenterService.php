<?php
declare(strict_types=1);
namespace Sokna\Local\Domain\Update;
use Sokna\Local\Domain\System\SystemDiagnosticsService;
use Throwable;
final class ComponentUpdateCenterService
{
    public function __construct(private readonly SystemDiagnosticsService $diagnostics,private readonly LocalUpdateService $local,private readonly string $registryFile){}
    private static function ownerHasPendingActivation(array $owner): bool
    {
        return !empty($owner['pending_verification']) || !empty($owner['activation_journal'])
            || !empty($owner['interrupted_activation']) || !empty($owner['maintenance_release_pending']);
    }

    private static function authoritativeOwnerVersion(array $owner, string $resolvedHealthVersion = ''): string
    {
        $active=trim((string)($owner['active_version']??''));
        if($active!=='')return $active;
        if(self::ownerHasPendingActivation($owner))return trim($resolvedHealthVersion);
        $current=trim((string)($owner['current_version']??''));
        return $current!==''?$current:trim($resolvedHealthVersion);
    }

    public function snapshot(?array $health=null): array
    {
        $health=$health??$this->diagnostics->snapshot();$registry=$this->read($this->registryFile);$defs=(array)($registry['components']??[]);$hc=(array)($health['components']??[]);
        $map=['local-web'=>'local_web','public-edge'=>'public_edge','windows-runtime'=>'runtime','print-agent'=>'print_agent'];$rows=[];$local=$this->local->snapshot();
        foreach($defs as $id=>$def){$key=$map[$id]??'';$h=(array)($hc[$key]??[]);$compat='unknown';$operational=[];$actions=[];$current='';$previous='';$lkg='';$available='';
            if($id==='local-web'){$current=(string)($local['current_version']??'');$previous=(string)($local['previous_version']??'');$lkg=(string)($local['lkg_recovery_id']??'');$available=(string)(($local['staged']??[])['version']??'');$compat=$available!==''?'staged_validated':'current';$actions=($local['legacy_local_blocked']??false)===true?['observe_only']:['stage','activate','repair','rollback','stable_recovery'];$operational=['setup'=>(string)($h['setup']['state']??''),'data_dir_writable'=>(bool)($h['data_dir_writable']??false)];}
            elseif($id==='windows-runtime'){$contract=(int)($h['contract_version']??0);$current=trim((string)($h['runtime_version']??''));$compat=$contract===1?'compatible_contract':'unknown';$actions=['observe_only'];$operational=['contract_version'=>$contract,'instances'=>count((array)($h['instances']??[])),'status'=>(string)($h['status']??''),'instance_id'=>(string)($h['runtime_instance_id']??''),'scheduler_age_seconds'=>$h['scheduler']['cycle_age_seconds']??null];}
            elseif($id==='print-agent'){$protocol=(int)($h['protocol_version']??0);$versions=array_values(array_filter(array_map('strval',(array)($h['agent_versions']??[])),static fn(string $v):bool=>trim($v)!==''));$versions=array_values(array_unique($versions));$current=count($versions)===1?$versions[0]:(count($versions)>1?'mixed':'');$compat=$protocol===4&&(int)($h['incompatible_agents']??0)===0?'compatible_contract':'unknown';$actions=['observe_only'];$operational=['protocol_version'=>$protocol,'installed_versions'=>$versions,'active_agents'=>(int)($h['active_agents']??0),'connected_agents'=>(int)($h['connected_agents']??0),'required_unready'=>(int)($h['required_unready']??0),'backlog'=>(int)($h['local_backlog_count']??0)];}
            elseif($id==='public-edge'){$legacy=(array)($h['update']??[]);$routine=(array)($h['routine_update']??[]);$useRoutine=(int)($h['update_protocol']??0)>=2||$routine!==[];$currentOwner=$useRoutine?$routine:$legacy;$routineStaged=(array)($routine['staged']??[]);$legacyStaged=(array)($legacy['staged']??[]);$stagedOwner=trim((string)($routineStaged['version']??''))!==''?$routine:(trim((string)($legacyStaged['version']??''))!==''?$legacy:$currentOwner);$current=self::authoritativeOwnerVersion($currentOwner,(string)($h['version']??''));$previous=(string)($currentOwner['previous_version']??'');$lkg=((string)($routine['lkg_recovery_id']??'')!==''||(string)($legacy['lkg_recovery_id']??'')!==''||!empty($currentOwner['lkg_ready']))?'ready':'';$available=(string)((($stagedOwner['staged']??[])['version']??($stagedOwner['staged_version']??'')));$activeStageProtocol=$stagedOwner===$legacy&&$available!==''?'legacy_full_v1':($useRoutine?'routine_delta_v2':'legacy_full_v1');$compat=($h['status']??'')==='ok'?($useRoutine?'live_delta_v2':'live_compatible'):'attention';$actions=['stage','activate','repair','rollback','emergency_console'];$stagedOwnerName=$stagedOwner===$legacy&&$available!==''?'legacy_full_v1':($stagedOwner===$routine&&$available!==''?'routine_delta_v2':'');$stagedOwnerActive=self::authoritativeOwnerVersion($stagedOwner);$operational=['status'=>(string)($h['status']??''),'origin'=>(string)($h['base_origin']??''),'emergency_ready'=>(bool)($h['emergency_ready']??false),'update_protocol'=>$activeStageProtocol,'staged_owner'=>$stagedOwnerName,'staged_owner_active_version'=>$stagedOwnerActive,'pending_verification'=>self::ownerHasPendingActivation($routine)||self::ownerHasPendingActivation($legacy),'probe_error'=>(string)($h['probe_error']??'')];}
            $rows[]=['id'=>$id,'package_artifact'=>(string)($def['package_artifact']??''),'version_owner'=>(string)($def['version_owner']??''),'update_owner'=>(string)($def['update_owner']??''),'recovery_owner'=>(string)($def['recovery_owner']??''),'lifecycle_action'=>(string)($def['lifecycle_action']??''),'health_status'=>(string)($h['status']??'unknown'),'current_version'=>$current,'previous_version'=>$previous,'lkg'=>$lkg,'update_available'=>$available,'compatibility_state'=>$compat,'allowed_actions'=>$actions,'operational'=>$operational];}
        $history=(array)($local['history']??[]);$last=$history[0]??null;
        return ['generated_at'=>gmdate('c'),'components'=>$rows,'local'=>$local,'last_local_action'=>$last,'public_update_note'=>'Public lifecycle remains Public-owned; Local now orchestrates the signed owner contract and Emergency remains independent.'];
    }
    private function read(string $p): array{try{$d=json_decode((string)file_get_contents($p),true,32,JSON_THROW_ON_ERROR);return is_array($d)?$d:[];}catch(Throwable){return [];}}
}
