<?php
declare(strict_types=1);
namespace Sokna\Local\Domain\System;

use Sokna\Local\Core\Bootstrap;
use RuntimeException;
use Throwable;

/** One owner-controlled go-live action; Public is fenced before Local data is changed. */
final class GoLiveResetCoordinator
{
    private readonly string $marker;
    private readonly string $receipt;
    private readonly GoLiveResetEngine $engine;

    public function __construct(private readonly Bootstrap $core)
    {
        $dir=trim($core->config()->string('app.data_dir',''));
        if($dir===''||!is_dir($dir)||!is_writable($dir))throw new RuntimeException('GOLIVE_DATA_DIRECTORY_UNAVAILABLE');
        $this->marker=rtrim($dir,'/\\').'/go-live-reset-pending.json';
        $this->receipt=rtrim($dir,'/\\').'/go-live-reset-completed.json';
        $this->engine=new GoLiveResetEngine($core->database(),dirname(__DIR__,3).'/resources/golive-clearance-policy.json');
    }

    public function inspect():array
    {
        $local=$this->engine->inspect();
        if(is_file($this->receipt))return ['local'=>$local,'public'=>['table_count'=>null,'counts'=>null,'counts_verified'=>false],'installation'=>[],'pending'=>false,'already_completed'=>true];
        $client=$this->core->publicEdgeSyncClient();
        if(!$client->configured())throw new RuntimeException('GOLIVE_PUBLIC_NOT_CONFIGURED');
        $pending=$this->pending();
        if(is_array($pending)){
            $remote=$client->post('/api/v1/local/go-live/status',['purpose'=>'go_live_test_data_clear_20261111'],12);
            // During a Public intake fence, the signed status route does NOT
            // return counts. Never substitute an invented zero for real rows.
            $remoteInstallation=(array)($remote['body']['installation']??[]);
            if(($remoteInstallation['installation_id']??'')!==$client->installationId())
                throw new RuntimeException('GOLIVE_PUBLIC_STATUS_IDENTITY_MISMATCH');
            return [
                'local'=>$local,
                'public'=>['table_count'=>null,'counts'=>null,'counts_verified'=>false],
                'installation'=>$remoteInstallation,
                'pending'=>true,
                'phase'=>(string)($pending['stage']??'unknown'),
                'resync_diagnostics'=>is_array($pending['resync_diagnostics']??null)?$pending['resync_diagnostics']:null,
                'batch_progress'=>is_array($pending['batch']??null)?[
                    'table_index'=>(int)($pending['batch']['table_index']??0),
                    'chunks'=>(int)($pending['batch']['chunks']??0),
                ]:null,
            ];
        }
        $remote=$client->post('/api/v1/local/go-live/inspect',['purpose'=>'go_live_test_data_clear_20261111'],12);
        $public=(array)($remote['body']['inspection']??[]);
        $identity=(array)($remote['body']['installation']??[]);
        if(($public['safe_schema']??false)!==true||$identity['authority_state']!=='active')throw new RuntimeException('GOLIVE_PUBLIC_NOT_READY');
        return ['local'=>$local,'public'=>$public,'installation'=>$identity,'pending'=>is_file($this->marker)];
    }

    public function execute():array
    {
        $lock=$this->marker.'.lock';$h=fopen($lock,'c+');
        if($h===false||!flock($h,LOCK_EX|LOCK_NB))throw new RuntimeException('GOLIVE_OPERATION_ALREADY_RUNNING');
        try{
            if(is_file($this->receipt))throw new RuntimeException('GOLIVE_ALREADY_COMPLETED');
            $client=$this->core->publicEdgeSyncClient();$installationId=$client->installationId();
            if(!$client->configured()||$installationId==='')throw new RuntimeException('GOLIVE_PUBLIC_NOT_CONFIGURED');
            $state=$this->pending();
            if($state===null){
                $this->inspect(); // live source and cross-site schema preflight before any mutation
                $state=['purpose'=>'go_live_test_data_clear_20261111','installation_id'=>$installationId,'stage'=>'prepared','started_at'=>gmdate('c')];
                $this->writeMarker($state);
            }elseif(($state['installation_id']??'')!==$installationId){throw new RuntimeException('GOLIVE_PENDING_INSTALLATION_MISMATCH');}
            if(($state['stage']??'')==='completed'){
                $this->engine->inspect();
                $check=$client->post('/api/v1/local/go-live/status',['purpose'=>'go_live_test_data_clear_20261111'],10);
                if(($check['body']['installation']['authority_state']??'')!=='active')throw new RuntimeException('GOLIVE_COMPLETED_STATUS_UNVERIFIED');
                if(!rename($this->marker,$this->receipt))throw new RuntimeException('GOLIVE_RECEIPT_PERSIST_FAILED');
                return ['status'=>'completed','deleted_local'=>$state['deleted_local']??[],'public_synced'=>true];
            }
            $this->engine->inspect(); // recheck schema before each step
            $publicStatus=$client->post('/api/v1/local/go-live/status',['purpose'=>'go_live_test_data_clear_20261111'],10);
            $status=(array)($publicStatus['body']['installation']??[]);
            $newEpoch=(int)($status['authority_epoch']??0);
            if(($status['authority_state']??'')==='active'){
                if(($state['stage']??'')!=='prepared')throw new RuntimeException('GOLIVE_UNEXPECTED_REMOTE_ACTIVE');
                $response=$client->post('/api/v1/local/go-live/execute',[
                    'purpose'=>'go_live_test_data_clear_20261111',
                    'authorization'=>'approved_test_data_purge_no_backup',
                ],25);
                $newEpoch=(int)($response['body']['result']['new_epoch']??0);
                if($newEpoch<2)throw new RuntimeException('GOLIVE_REMOTE_RECEIPT_MISSING');
                $state['stage']='public_cleared';$state['new_epoch']=$newEpoch;$this->writeMarker($state);
            }elseif(($status['authority_state']??'')==='resync_required'){
                // Response to Public purge may have been lost. Signed /status is
                // read-only and accepts the previous epoch only for recovery.
                if(!in_array($state['stage']??'',['prepared','public_cleared','local_batching','local_cleared','resync_pending'],true))throw new RuntimeException('GOLIVE_REMOTE_STATUS_UNEXPECTED');
                if(isset($state['new_epoch'])&&(int)$state['new_epoch']!==$newEpoch)throw new RuntimeException('GOLIVE_EPOCH_DRIFT');
                $state['stage']=($state['stage']==='prepared')?'public_cleared':$state['stage'];
                $state['new_epoch']=$newEpoch;$this->writeMarker($state);
            }else throw new RuntimeException('GOLIVE_REMOTE_AUTHORITY_UNEXPECTED');

            if($state['stage']==='public_cleared'){
                $localEpoch=$this->core->publicAuthorityState()->epoch();
                if($newEpoch===$localEpoch){
                    // Old synchronous cleanup may have committed while its
                    // browser response was lost. Do NOT delete it again.
                    $inspection=$this->engine->inspect();
                    foreach($inspection['counts'] as $record)if($record['action']==='CLEAR'&&$record['rows']>0)throw new RuntimeException('GOLIVE_RECOVERY_HAS_UNCLEARED_ROWS');
                    $state['stage']='local_cleared';
                    $this->writeMarker($state);
                }elseif($newEpoch===$localEpoch+1){
                    // Persist the resumable state BEFORE any Local data write.
                    // A crash between this marker and the first DELETE is safe.
                    $state['batch']=$this->engine->beginBatched($installationId,$newEpoch);
                    $state['stage']='local_batching';
                    $this->writeMarker($state);
                }else throw new RuntimeException('GOLIVE_LOCAL_REMOTE_EPOCH_MISMATCH');
            }
            if($state['stage']==='local_batching'){
                $localEpoch=$this->core->publicAuthorityState()->epoch();
                if($newEpoch===$localEpoch){
                    // Last chunk/epoch commit succeeded but receipt persistence
                    // was interrupted; prove rows are cleared, then advance.
                    $inspection=$this->engine->inspect();
                    foreach($inspection['counts'] as $record)if($record['action']==='CLEAR'&&$record['rows']>0)throw new RuntimeException('GOLIVE_RECOVERY_HAS_UNCLEARED_ROWS');
                    $state['stage']='local_cleared';
                    $state['deleted_local']=$state['batch']['initial_counts']??[];
                    $this->writeMarker($state);
                }elseif($newEpoch===$localEpoch+1){
                    $next=$this->engine->advanceBatched($installationId,$newEpoch,(array)($state['batch']??[]));
                    $state['batch']=$next['state'];
                    if(!$next['completed']){
                        $this->writeMarker($state);
                        return ['status'=>'in_progress','phase'=>'local_batching',
                            'cleared_tables'=>$next['cleared_tables'],'total_tables'=>$next['total_tables'],
                            'chunks'=>$state['batch']['chunks']];
                    }
                    $state['deleted_local']=$state['batch']['initial_counts'];
                    $state['stage']='local_cleared';
                    $this->writeMarker($state);
                }else throw new RuntimeException('GOLIVE_LOCAL_REMOTE_EPOCH_MISMATCH');
            }
            if(in_array($state['stage'],['local_cleared','resync_pending'],true)){
                $state['stage']='resync_pending';$this->writeMarker($state);
                // A failed Public resync leaves the intake fenced; retrying is
                // safe and never clears new data after the local_cleared stage.
                $result=$this->core->publicEdgePublisher()->syncAll(12);
                // Persist *codes only* so a passive GET can explain the last
                // failed recovery attempt without exposing credentials, payloads,
                // customer details or requiring another destructive retry.
                $failed=array_values(array_filter(array_map('strval',(array)($result['failed_channels']??[])),
                    static fn(string $v):bool=>preg_match('/^[a-z_]{1,48}$/D',$v)===1));
                $models=(array)($result['channels']['read_models']['detail']??[]);
                $modelErrors=[];
                foreach((array)($models['models']??[]) as $key=>$entry) {
                    if(!is_string($key)||preg_match('/^[a-z_]{1,48}$/D',$key)!==1||!is_array($entry))continue;
                    $error=(string)($entry['error_code']??'');
                    if($error!==''&&preg_match('/^[a-z0-9_]{1,80}$/D',$error)===1)$modelErrors[$key]=$error;
                }
                $activationCode=(string)($result['channels']['authority_activate']['code']??'');
                $state['resync_diagnostics']=[
                    'attempted_at'=>gmdate('c'),
                    'success'=>($result['success']??false)===true,
                    'failed_channels'=>$failed,
                    'model_failure_codes'=>$modelErrors,
                    'model_attempt_count'=>(int)($models['attempted_models']??0),
                    'authority_activate_code'=>preg_match('/^[a-z0-9_]{1,80}$/D',$activationCode)===1?$activationCode:'',
                ];
                $this->writeMarker($state);
                if(($result['success']??false)!==true)throw new RuntimeException('GOLIVE_PUBLIC_RESYNC_PENDING');
                $state['stage']='completed';$state['finished_at']=gmdate('c');
                $this->writeMarker($state);
                if(!rename($this->marker,$this->receipt))throw new RuntimeException('GOLIVE_RECEIPT_PERSIST_FAILED');
                return ['status'=>'completed','deleted_local'=>$state['deleted_local']??[],'public_synced'=>true];
            }
            throw new RuntimeException('GOLIVE_STAGE_INVALID');
        }finally{flock($h,LOCK_UN);fclose($h);}
    }

    private function pending():?array
    {
        if(!is_file($this->marker))return null;
        $v=json_decode((string)file_get_contents($this->marker),true);
        if(!is_array($v)||($v['purpose']??'')!=='go_live_test_data_clear_20261111')throw new RuntimeException('GOLIVE_PENDING_MARKER_INVALID');
        return $v;
    }

    private function writeMarker(array $state):void
    {
        $tmp=$this->marker.'.'.bin2hex(random_bytes(4)).'.tmp';
        if(file_put_contents($tmp,json_encode($state,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR),LOCK_EX)===false||!rename($tmp,$this->marker))throw new RuntimeException('GOLIVE_MARKER_WRITE_FAILED');
    }
}
