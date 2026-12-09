<?php
declare(strict_types=1);
namespace Sokna\PublicEdge\Http;

use Sokna\PublicEdge\Core\Bootstrap;
use Sokna\PublicEdge\Maintenance\GoLiveResetEngine;
use Throwable;

/** Signed Local-only endpoints. This is not a guest/staff web action. */
final class GoLiveResetHttpAdapter
{
    public function __construct(private readonly Bootstrap $core){}

    public function handle(string $installationId,string $path,string $timestamp,string $nonce,string $signature,string $rawBody):array
    {
        $verified=$this->core->signedLocalRequests()->verify($installationId,'POST',$path,$timestamp,$nonce,$rawBody,$signature);
        if(($verified['ok']??false)!==true)return ['status'=>(int)$verified['status'],'body'=>['ok'=>false,'error'=>(string)$verified['error']]];
        $req=json_decode($rawBody,true);
        if(!is_array($req)||($req['purpose']??'')!=='go_live_test_data_clear_20261111')return ['status'=>422,'body'=>['ok'=>false,'error'=>'go_live_purpose_invalid']];
        try{
            $engine=new GoLiveResetEngine($this->core->database(),dirname(__DIR__,2).'/resources/golive-clearance-policy.json');
            if($path==='/api/v1/local/go-live/inspect'){
                $v=$engine->inspect($installationId);
                $status=$this->installationStatus($installationId);
                return ['status'=>200,'body'=>['ok'=>true,'inspection'=>$v,'installation'=>$status]];
            }
            if($path==='/api/v1/local/go-live/status')return ['status'=>200,'body'=>['ok'=>true,'installation'=>$this->installationStatus($installationId)]];
            if($path==='/api/v1/local/go-live/execute'){
                if(($req['authorization']??'')!=='approved_test_data_purge_no_backup')return ['status'=>422,'body'=>['ok'=>false,'error'=>'go_live_operator_authorization_missing']];
                $result=$engine->execute($installationId);
                return ['status'=>200,'body'=>['ok'=>true,'result'=>$result,'installation'=>$this->installationStatus($installationId)]];
            }
            return ['status'=>404,'body'=>['ok'=>false,'error'=>'route_not_found']];
        }catch(Throwable $e){
            $code=$e instanceof \RuntimeException?$e->getMessage():'GOLIVE_REMOTE_INTERNAL';
            if(!preg_match('/^GOLIVE_[A-Z0-9_]+$/D',$code))$code='GOLIVE_REMOTE_INTERNAL';
            return ['status'=>409,'body'=>['ok'=>false,'error'=>$code]];
        }
    }

    private function installationStatus(string $id):array
    {
        $q=$this->core->database()->prepare('SELECT installation_id,authority_epoch,authority_state,remote_enabled,order_intake_enabled FROM installations WHERE installation_id=? LIMIT 1');
        $q->execute([$id]);$row=$q->fetch(\PDO::FETCH_ASSOC);
        if(!is_array($row))throw new \RuntimeException('GOLIVE_INSTALLATION_NOT_FOUND');
        return ['installation_id'=>(string)$row['installation_id'],'authority_epoch'=>(int)$row['authority_epoch'],'authority_state'=>(string)$row['authority_state'],'remote_enabled'=>(bool)$row['remote_enabled'],'order_intake_enabled'=>(bool)$row['order_intake_enabled']];
    }
}
