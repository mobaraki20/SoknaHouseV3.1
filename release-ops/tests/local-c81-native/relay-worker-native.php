<?php
declare(strict_types=1);
// Only hosted disposable fixture. Real Local code/DB, injected Public transport, no external connection.
if(getenv('GITHUB_ACTIONS')!=='true'||getenv('RUNNER_ENVIRONMENT')!=='github-hosted'||getenv('SOKNA_QA_DISPOSABLE')!=='YES')exit(2);
$temp=realpath((string)getenv('RUNNER_TEMP'));$root=realpath($argv[1]??'');
if($temp===false||$root!==$temp.'/c79-local')exit(2);
$f=json_decode(file_get_contents($temp.'/relay-fixture.json'),true,32,JSON_THROW_ON_ERROR);
require $root.'/Web/bootstrap.php';$cfg=require $root.'/config.php';
$cfg['public']['base_url']='http://127.0.0.1:18087';$cfg['public']['shared_secret']=hash('sha256','disposable-fixture-only-'.$root);
use Sokna\Local\Domain\PublicEdge\PublicEdgeSyncClient;
use Sokna\Local\Domain\PublicEdge\PublicEdgeSyncException;
use Sokna\Local\Domain\LanStaff\LanStaffRealtimeReceiptService;
use Sokna\Local\Domain\System\SupportBundleWriter;
function need(bool $ok,string $name):void{if(!$ok)throw new RuntimeException($name);}
function rows(PDO $p,string $sql,array $params=[]):array{$s=$p->prepare($sql);$s->execute($params);return $s->fetchAll(PDO::FETCH_ASSOC);}
function envelope(array $f,int $i,string $at):array{return ['request_id'=>'qa-r7-relay-'.$i,'kind'=>'table_draft.finalize_atomic','actor_projection_id'=>'user:'.$f['actor'],'created_at'=>$at,'expires_at'=>gmdate('c',strtotime($at)+900),'payload'=>['table_id'=>(int)$f['tables'][$i]['id'],'expected_session_id'=>0,'expected_version'=>0,'expected_draft_id'=>0,'items'=>[['id'=>(int)$f['item']['id'],'quantity'=>2,'expected_price'=>(int)$f['item']['price']]]]];}
function trigger(int $i,string $at):array{return ['request_id'=>'qa-r7-trigger-'.$i,'runtime_instance_id'=>'qa-r7-runtime','trigger_key'=>'public.relay_sync','correlation_id'=>'qa-r7-correlation-'.$i,'requested_at'=>$at,'budget_ms'=>20000];}
function core(array $cfg,array $env,string $mode,array &$seen):\Sokna\Local\Core\Bootstrap{
 $c=sokna_local_bootstrap($cfg);$p=$c->database();need($p->query('SELECT DATABASE()')->fetchColumn()==='c79_local','fixture_db');
 // Existing constructor transport injection; no modification of authentication/authority state or product verifier.
 $client=new PublicEdgeSyncClient($c->config(),function($url,$method,$headers,$body)use($cfg,$env,$mode,&$seen){
  $path=parse_url($url,PHP_URL_PATH);need($url==='http://127.0.0.1:18087/api/v1/local/realtime/exchange'&&$method==='POST','only_fixture_exchange');
  $base=implode("\n",['sokna-relay-v1','POST',$path,$headers['X-Sokna-Timestamp'],$headers['X-Sokna-Nonce'],hash('sha256',$body)]);
  need(hash_equals(hash_hmac('sha256',$base,$cfg['public']['shared_secret']),$headers['X-Sokna-Signature']),'real_request_signature');
  $q=json_decode($body,true,32,JSON_THROW_ON_ERROR);need(($q['protocol']??0)===2&&($q['authority_epoch']??0)===1,'real_authority_epoch');
  $seen[]=['acks'=>$q['acks'],'max_requests'=>$q['max_requests'],'trace'=>$headers['X-Sokna-Trace-ID']??''];
  if($mode==='failure'&&count($seen)>1)throw new PublicEdgeSyncException('public_unreachable','fixture disconnect after commit',503,'fixture_transport_lost','transport');
  if($mode==='exit'&&count($seen)>1)exit(91); // actual process exit after the durable receipt and ACK outbox commit
  $acks=[];foreach($q['acks'] as $ack){need($ack['request_id']===$env['request_id']&&$ack['state']==='committed','expected_durable_ack');$acks[]=['request_id'=>$ack['request_id'],'ok'=>true];}
  $requests=count($seen)===1?[['request'=>$env,'lease_token'=>$mode==='recover'?'qa-recovery-lease':'qa-initial-lease']]:[];
  return ['status'=>200,'body'=>['ok'=>true,'server_time'=>gmdate('c'),'requests'=>$requests,'ack_results'=>$acks,'ack_reconcile_results'=>[],'projection_results'=>[],'capabilities'=>['transport_protocol'=>2,'projection_models'=>0]]];
 },$c->observability(),$c->publicAuthorityState());
 $prop=new ReflectionProperty($c,'publicEdgeSyncClient');$prop->setValue($c,$client);return $c;
}
$at=$f['at'];$mode=$argv[2]??'main';$seen=[];
if($mode==='crash-child'){$c=core($cfg,envelope($f,1,$at),'exit',$seen);$c->runtimeTriggers()->accept(trigger(1,$at));exit(92);}
$out=$temp.'/c79-local-receipt/relay-worker.json';$r=['status'=>'FAIL','scope'=>'EXACT_R6_LOCAL_RELAY_RUNTIME_MARIADB_INJECTED_PUBLIC_TRANSPORT','actual_public_paired'=>false,'actual_wan_tested'=>false,'windows_worker_tested'=>false,'production_authorized'=>false,'checks'=>[]];
$save=function()use(&$r,$out){file_put_contents($out,json_encode($r,JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR)."\n");};
$ck=function(bool $v,string $name)use(&$r,$save){$r['checks'][$name]=$v;$save();need($v,$name);};
$c=core($cfg,envelope($f,0,$at),'failure',$seen);$p=$c->database();$c->remoteCredentials()->syncFromPassword((int)$f['actor'],'fixture-only-password');
$ck($f['migrations']===100&&$f['public_paired']===false&&count($f['tables'])>=2&&count(rows($p,'SELECT id FROM orders'))===0,'empty_disposable_database_100_migrations');
$req=trigger(0,$at);$res=$c->runtimeTriggers()->accept($req);
$ck($res['accepted']&&$res['execution_state']==='failed'&&$res['worker_completed']&&!$res['worker_success']&&$res['worker_error_code']==='public_unreachable','worker_failure_not_success_despite_durable_acceptance');
$receipt=rows($p,'SELECT * FROM lan_staff_realtime_receipts WHERE request_id=?',['qa-r7-relay-0']);$ack=rows($p,'SELECT * FROM public_realtime_ack_outbox WHERE request_id=?',['qa-r7-relay-0']);$orders=rows($p,'SELECT * FROM orders ORDER BY id');$items=rows($p,'SELECT * FROM order_items ORDER BY id');
$ck(count($receipt)===1&&$receipt[0]['state']==='committed'&&count($ack)===1&&$ack[0]['state']==='committed'&&$ack[0]['result_json']===$receipt[0]['result_json']&&count($orders)===1&&count($items)===1,'atomic_order_receipt_ack_survive_transport_failure');
$ck(count($seen)===2&&count($seen[1]['acks'])===1,'failure_occurred_at_actual_ack_flush');
$retry=$c->runtimeTriggers()->accept($req);$ck($retry['deduplicated']&&!$retry['worker_success']&&count($seen)===2,'terminal_failed_trigger_not_reexecuted');
$breaker=rows($p,"SELECT status,detail_json FROM public_sync_state WHERE channel='runtime_transport_realtime'");$detail=json_decode($breaker[0]['detail_json']??'{}',true);
$ck(count($breaker)===1&&$breaker[0]['status']==='error'&&($detail['failure_class']??'')==='transport','transport_breaker_state_persisted');
// Use elapsed real breaker backoff; do not force or disable its security controls.
$until=strtotime($detail['open_until'].' UTC');need($until!==false&&$until-time()<=10,'fixture_bounded_backoff');sleep(max(1,$until-time()+1));
unset($c,$p);gc_collect_cycles();
$seen=[];$c=core($cfg,envelope($f,0,$at),'recover',$seen);$p=$c->database();$success=$c->runtimeTriggers()->accept(trigger(2,$at));
$ck($success['worker_success']&&$success['execution_state']==='completed'&&count($seen)>=2&&count($seen[0]['acks'])===1,'next_trigger_retries_ack_and_reclaimed_same_command');
$ck(rows($p,'SELECT * FROM orders ORDER BY id')===$orders&&rows($p,'SELECT * FROM order_items ORDER BY id')===$items&&rows($p,'SELECT * FROM lan_staff_realtime_receipts WHERE request_id=?',['qa-r7-relay-0'])===$receipt&&rows($p,'SELECT * FROM public_realtime_ack_outbox')===[],'reclaimed_command_no_replay_and_outbox_drained');
$trace=LanStaffRealtimeReceiptService::traceId((string)$cfg['installation']['id'],'qa-r7-relay-0');$ck(($seen[0]['trace']??'')===$trace,'retry_trace_matches_canonical_receipt');
// Start a separate PHP process in the same disposable installation; actual process exit at ACK boundary.
$cmd=[PHP_BINARY,__FILE__,$root,'crash-child'];$proc=proc_open($cmd,[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);need(is_resource($proc),'child_start');fclose($pipes[0]);$stdout=stream_get_contents($pipes[1]);$stderr=stream_get_contents($pipes[2]);fclose($pipes[1]);fclose($pipes[2]);$exit=proc_close($proc);
$ck($exit===91,'actual_worker_process_exited_at_ack_boundary');
$rt=rows($p,'SELECT * FROM runtime_trigger_receipts WHERE request_id=?',['qa-r7-trigger-1']);$rc=rows($p,'SELECT * FROM lan_staff_realtime_receipts WHERE request_id=?',['qa-r7-relay-1']);$ao=rows($p,'SELECT * FROM public_realtime_ack_outbox WHERE request_id=?',['qa-r7-relay-1']);$orders2=rows($p,'SELECT * FROM orders ORDER BY id');$items2=rows($p,'SELECT * FROM order_items ORDER BY id');
$ck(count($rt)===1&&$rt[0]['state']==='accepted'&&(json_decode($rt[0]['result_json'],true)['execution']['state']??'')==='running'&&count($rc)===1&&$rc[0]['state']==='committed'&&count($ao)===1&&count($orders2)===2,'abandoned_real_worker_with_durable_committed_order');
// Only advance this synthetic receipt age, not any product rule or global clock. No wait of 65s.
$p->prepare('UPDATE runtime_trigger_receipts SET accepted_at=DATE_SUB(CURRENT_TIMESTAMP(),INTERVAL 70 SECOND) WHERE request_id=?')->execute(['qa-r7-trigger-1']);
$recover=$c->runtimeTriggers()->recoverAbandonedAccepted();$after=rows($p,'SELECT * FROM runtime_trigger_receipts WHERE request_id=?',['qa-r7-trigger-1'])[0];$result=json_decode($after['result_json'],true);
$ck($recover['recovered']===1&&$after['state']==='failed'&&$result['error_code']==='worker_interrupted_after_acceptance'&&$result['execution']['worker_completed']===false,'actual_recovery_marks_interruption_not_success');
$seen2=[];$d=core($cfg,envelope($f,1,$at),'recover',$seen2);$resume=$d->runtimeTriggers()->accept(trigger(1,$at));$last=rows($p,'SELECT * FROM runtime_trigger_receipts WHERE request_id=?',['qa-r7-trigger-1'])[0];$execution=json_decode($last['result_json'],true)['execution'];
$ck($resume['deduplicated']&&$resume['worker_success']&&$last['id']===$rt[0]['id']&&$execution['attempt']===2&&$execution['resumed']===true,'same_interrupted_trigger_resumes_once');
$ck(rows($p,'SELECT * FROM orders ORDER BY id')===$orders2&&rows($p,'SELECT * FROM order_items ORDER BY id')===$items2&&rows($p,'SELECT * FROM lan_staff_realtime_receipts WHERE request_id=?',['qa-r7-relay-1'])===$rc&&rows($p,'SELECT * FROM public_realtime_ack_outbox')===[],'actual_restart_no_duplicate_orders_or_receipts');
$n=count($seen2);$again=$d->runtimeTriggers()->accept(trigger(1,$at));$ck($again['deduplicated']&&$again['worker_success']&&count($seen2)===$n,'completed_trigger_replay_does_not_invoke_transport');
$logs=(new SupportBundleWriter($d->observability()))->recentLogs(200);$traces=array_column(array_map(fn($x)=>$x['context']??[],array_filter($logs,fn($x)=>($x['event']??'')==='public.realtime_dispatched')),'trace_id');
$ck(in_array($trace,$traces,true)&&in_array(LanStaffRealtimeReceiptService::traceId((string)$cfg['installation']['id'],'qa-r7-relay-1'),$traces,true),'actual_relay_trace_present_in_support_recent_logs');
$ck(rows($p,'SELECT id FROM settlement_records')===[],'no_unrequested_financial_mutation');
$r['status']='PASS_EXACT_R6_LOCAL_RELAY_WORKER_SCOPE';$r['abandoned_age_fixture_adjusted']=true;$save();echo $r['status'],' ',count($r['checks'])," checks\n";
