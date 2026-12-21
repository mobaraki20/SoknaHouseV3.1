<?php
declare(strict_types=1);
// Windows recovery transport only. Reuse the exact Local authentication,
// pairing and printing domains; no web endpoint, restore engine or direct writes.
if(PHP_SAPI!=='cli'){http_response_code(404);exit(1);}
ini_set('display_errors','0');
function need(bool $ok,string $code):void{if(!$ok)throw new RuntimeException($code);}
function eqpath(string $a,string $b):bool{$x=realpath($a);$y=realpath($b);return $x!==false&&$y!==false&&strcasecmp($x,$y)===0;}
function req(array $v,string $k,string $re):string{$s=$v[$k]??null;need(is_string($s)&&preg_match($re,$s)===1,'RECOVERY_INPUT_INVALID');return $s;}
function archivedDigest(PDO $pdo):string{
    $queries=[
        'SELECT * FROM print_jobs WHERE recovery_archived_at IS NOT NULL ORDER BY id',
        'SELECT * FROM print_claim_requests WHERE recovery_archived_at IS NOT NULL ORDER BY id',
        'SELECT a.* FROM print_attempts a JOIN print_jobs j ON j.id=a.job_id WHERE j.recovery_archived_at IS NOT NULL ORDER BY a.id',
        'SELECT r.* FROM print_claim_reconciliations r JOIN print_claim_requests c ON c.id=r.claim_request_row_id WHERE c.recovery_archived_at IS NOT NULL ORDER BY r.id'];
    $ctx=hash_init('sha256');foreach($queries as $sql){$q=$pdo->query($sql);hash_update($ctx,$sql."\0");while($r=$q->fetch(PDO::FETCH_ASSOC))hash_update($ctx,serialize($r)."\n");$q->closeCursor();}
    return hash_final($ctx);
}
function validAuditDelta(array $r,int $id):bool{
    return $id>0&&(string)$r['entity_id']===(string)$id&&$r['entity_type']==='print_agent'&&in_array($r['action'],['printing.agent_token_rotation_prepared','printing.agent_token_rotated'],true)&&(int)$r['actor_user_id']>0&&$r['role']==='admin'&&(int)$r['active']===1;
}
function validProjectionDelta(array $r):bool{
    return $r['event_type']==='audit_log.insert'&&$r['aggregate_type']==='audit_log'&&$r['aggregate_id']==='*'&&$r['model_keys']==='reports'&&(int)$r['attempt_count']===0&&$r['last_attempt_at']===null&&$r['delivered_at']===null;
}
function validReportsTarget(?array $row):bool{
    return $row===null||(array_keys($row)===['last_sequence','updated_at']&&is_string($row['last_sequence'])&&preg_match('/^(0|[1-9][0-9]{0,18})$/D',$row['last_sequence'])===1&&is_string($row['updated_at'])&&preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}\.\d{6}$/D',$row['updated_at'])===1);
}
function reportsTarget(PDO $pdo):?array{
    $q=$pdo->query("SELECT CAST(last_sequence AS CHAR) AS last_sequence,CAST(updated_at AS CHAR) AS updated_at FROM public_projection_model_targets WHERE model_key='reports'");
    $row=$q->fetch(PDO::FETCH_ASSOC);$q->closeCursor();
    return $row===false?null:$row;
}
function verifyReportsTarget(?array $baseline,?array $latestDelta,?array $current):void{
    need(validReportsTarget($baseline)&&validReportsTarget($latestDelta)&&validReportsTarget($current),'RECOVERY_REPORT_TARGET_INVALID');
    $expected=$baseline;
    if($latestDelta!==null){
        $new=$latestDelta['last_sequence'];$old=$baseline['last_sequence']??'0';
        if($baseline===null||strlen($new)>strlen($old)||(strlen($new)===strlen($old)&&strcmp($new,$old)>0))$expected=$latestDelta;
    }
    need($expected===$current,'RECOVERY_REPORT_TARGET_DELTA_INVALID');
}
function checkAuditProjectionDelta(PDO $pdo,string $auditHi,string $outboxHi,int $id):?array{
    $q=$pdo->prepare('SELECT a.action,a.entity_type,a.entity_id,a.actor_user_id,u.role,u.active FROM audit_log a LEFT JOIN users u ON u.id=a.actor_user_id WHERE a.id>CAST(? AS UNSIGNED) ORDER BY a.id');$q->execute([$auditHi]);$n=0;
    while($r=$q->fetch(PDO::FETCH_ASSOC)){need(validAuditDelta($r,$id),'RECOVERY_UNEXPECTED_AUDIT_DELTA');$n++;}$q->closeCursor();
    $q=$pdo->prepare('SELECT CAST(sequence_id AS CHAR) AS last_sequence,CAST(created_at AS CHAR) AS updated_at,event_type,aggregate_type,aggregate_id,model_keys,attempt_count,last_attempt_at,delivered_at FROM public_projection_outbox WHERE sequence_id>CAST(? AS UNSIGNED) ORDER BY sequence_id');$q->execute([$outboxHi]);$m=0;$latest=null;
    while($r=$q->fetch(PDO::FETCH_ASSOC)){need(validProjectionDelta($r),'RECOVERY_UNEXPECTED_PROJECTION_DELTA');$m++;$latest=['last_sequence'=>$r['last_sequence'],'updated_at'=>$r['updated_at']];}$q->closeCursor();
    need($m===$n,'RECOVERY_AUDIT_PROJECTION_COUNT_MISMATCH');
    return $latest;
}
function digest(PDO $pdo,string $auditHi,string $outboxHi,?array $reportsBaseline):string{
    // HN5 migration 0053 appends report invalidations for audit inserts.
    // Every historical audit and projection row remains in the fingerprint.
    foreach([$auditHi,$outboxHi] as $pin)need(preg_match('/^(0|[1-9][0-9]{0,18})$/D',$pin)===1,'RECOVERY_FINGERPRINT_PIN_INVALID');
    $skip=['auth_login_rate_limits','remote_user_credentials'];
    $tables=$pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN);sort($tables,SORT_STRING);
    $out=hash_init('sha256');
    foreach($tables as $t){
        if(in_array($t,$skip,true))continue;
        need(is_string($t)&&preg_match('/^[A-Za-z0-9_]+$/D',$t)===1,'RECOVERY_TABLE_INVALID');
        $pk=$pdo->query("SHOW KEYS FROM `$t` WHERE Key_name='PRIMARY'")->fetchAll(PDO::FETCH_ASSOC);
        usort($pk,static fn($a,$b)=>(int)$a['Seq_in_index']<=>(int)$b['Seq_in_index']);
        $cols=$pdo->query("SHOW COLUMNS FROM `$t`")->fetchAll(PDO::FETCH_COLUMN);
        $order=$pk?array_column($pk,'Column_name'):$cols;
        foreach($order as $col)need(is_string($col)&&preg_match('/^[A-Za-z0-9_]+$/D',$col)===1,'RECOVERY_COLUMN_INVALID');
        need(count($order)>0,'RECOVERY_TABLE_INVALID');
        $where=$t==='audit_log'?' WHERE id<='.$auditHi:($t==='public_projection_outbox'?' WHERE sequence_id<='.$outboxHi:($t==='public_projection_model_targets'?" WHERE model_key<>'reports'":''));
        $q=$pdo->query("SELECT * FROM `$t`".$where.' ORDER BY `'.implode('`,`',$order).'`');
        hash_update($out,$t."\0");$n=0;
        while($row=$q->fetch(PDO::FETCH_ASSOC)){
            if($t==='print_agents')unset($row['token_hash'],$row['token_hint'],$row['last_error'],$row['updated_at']);
            // Serialize binary-safe data without exposing any row contents.
            hash_update($out,serialize($row)."\n");$n++;
        }
        $q->closeCursor();hash_update($out,(string)$n."\n");
    }
    // Migration 0062's exact derived reports watermark is verified separately.
    // Hash its original pinned row so the historical value is not discarded.
    hash_update($out,"public_projection_model_targets.reports\0".serialize($reportsBaseline));
    return hash_final($out);
}
try{
    need($argc===2,'RECOVERY_ARGS_INVALID');$root=realpath($argv[1]);need(is_string($root),'RECOVERY_ROOT_INVALID');
    $raw=stream_get_contents(STDIN,65537);need(is_string($raw)&&strlen($raw)<=65536,'RECOVERY_INPUT_INVALID');
    $in=json_decode($raw,true,32,JSON_THROW_ON_ERROR);unset($raw);need(is_array($in),'RECOVERY_INPUT_INVALID');
    $action=req($in,'action','/^(snapshot|issue|exchange|confirm|probe|post_probe)$/D');
    $tx=req($in,'transaction','/^[a-f0-9]{32}$/D');$op=req($in,'restore_operation','/^[a-f0-9]{16}$/D');
    $target=req($in,'target','/^[A-Za-z0-9._:-]{1,96}$/D');$sha=req($in,'source_sha','/^[a-f0-9]{64}$/D');
    $id=(int)($in['agent_id']??0);need($id>=0,'RECOVERY_AGENT_INVALID');
    $web=$root.DIRECTORY_SEPARATOR.'Web';
    need(trim((string)file_get_contents($web.'/VERSION.txt'))==='3.0.0-g6.2-workspace.231hn5-bound-recovery-20261218','RECOVERY_LOCAL_VERSION_UNSUPPORTED');
    $files=[];$it=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($web,FilesystemIterator::SKIP_DOTS));
    foreach($it as $file){
        need($file->isFile()&&!$file->isLink(),'RECOVERY_WEB_TREE_INVALID');
        $rel=str_replace('\\','/',substr($file->getPathname(),strlen($web)+1));
        if($rel==='.sokna-installation.json')continue;
        $files[$rel]=hash_file('sha256',$file->getPathname());
    }
    ksort($files,SORT_STRING);$ctx=hash_init('sha256');foreach($files as $rel=>$h)hash_update($ctx,$rel."\0".$h."\n");
    need(count($files)===638&&hash_final($ctx)==='c7fcbac5fe0172330ae1025328d99336e65b155014c302f9a550727f01165638','RECOVERY_WEB_TREE_INVALID');
    $cfg=require $root.'/config.php';need(is_array($cfg),'RECOVERY_CONFIG_INVALID');$d=$cfg['db']??[];
    need(in_array($d['host']??null,['127.0.0.1','localhost'],true)&&(string)($d['port']??'')==='3306'&&preg_match('/^[A-Za-z0-9_]+$/D',(string)($d['name']??''))===1&&($cfg['installation']['id']??null)===$target&&eqpath((string)($cfg['app']['data_dir']??''),$root.'/Data'),'RECOVERY_DATABASE_BINDING_INVALID');
    require_once $web.'/bootstrap.php';
    $core=\Sokna\Local\Core\Bootstrap::fromArray($cfg);$pdo=$core->database();
    need(eqpath((string)$pdo->query('SELECT @@datadir')->fetchColumn(),$root.'/Data/MariaDB')&&(int)$pdo->query('SELECT COUNT(*) FROM schema_migrations')->fetchColumn()===98,'RECOVERY_DATABASE_BINDING_INVALID');
    $get=$pdo->prepare('SELECT setting_value FROM settings WHERE setting_key=?');
    $get->execute(['installation.id']);need($get->fetchColumn()===$target,'RECOVERY_DATABASE_BINDING_INVALID');$get->closeCursor();
    $get->execute(['recovery.disaster.commit_v1']);$w=json_decode((string)$get->fetchColumn(),true,32,JSON_THROW_ON_ERROR);$get->closeCursor();
    need(is_array($w)&&($w['format']??null)==='sokna-bound-disaster-commit-v1'&&($w['transaction_id']??null)===$tx&&($w['restore_operation']??null)===$op&&($w['target_installation_id']??null)===$target&&($w['source_sha256']??null)===$sha,'RECOVERY_COMMIT_BINDING_INVALID');
    $identity=$core->publicAuthorityState()->restoredSourceIdentity();need(($identity['restore_operation']??null)===$op&&($identity['target_installation_id']??null)===$target,'RECOVERY_PUBLIC_FENCE_INVALID');
    need((int)$pdo->query('SELECT COUNT(*) FROM print_claim_requests WHERE recovery_archived_at IS NOT NULL AND response_snapshot_json IS NOT NULL')->fetchColumn()===0,'RECOVERY_PRINT_ARCHIVE_INVALID');
    if($action==='post_probe'){
        $pin=req($in,'archive_digest','/^[a-f0-9]{64}$/D');need(hash_equals($pin,archivedDigest($pdo)),'RECOVERY_ARCHIVE_CHANGED');
    }else need((int)$pdo->query('SELECT COUNT(*) FROM print_jobs WHERE recovery_archived_at IS NULL')->fetchColumn()===0&&(int)$pdo->query('SELECT COUNT(*) FROM print_claim_requests WHERE recovery_archived_at IS NULL')->fetchColumn()===0,'RECOVERY_PRINT_ARCHIVE_INVALID');
    $agents=$pdo->query('SELECT id,name,last_error FROM print_agents WHERE active=1 AND retired_at IS NULL ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
    $agent=null;foreach($agents as $a)if((int)$a['id']===$id)$agent=$a;
    $base=(string)($cfg['runtime']['local_base_url']??'');$u=parse_url($base);
    need(is_array($u)&&in_array(strtolower((string)($u['host']??'')),['127.0.0.1','localhost','::1','[::1]'],true)&&in_array($u['scheme']??null,['http','https'],true)&&($u['port']??0)>=1024&&($u['port']??0)<=65535&&!isset($u['user'])&&!isset($u['pass'])&&!isset($u['query'])&&!isset($u['fragment'])&&in_array($u['path']??'',['','/'],true),'RECOVERY_LOCAL_ORIGIN_INVALID');
    $base=rtrim($base,'/').'/';
    if($action==='snapshot'){
        $pdo->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');$pdo->beginTransaction();
        if(($in['audit_hi']??null)===null&&($in['outbox_hi']??null)===null){
            need($id===0,'RECOVERY_FINGERPRINT_BASELINE_REQUIRED');
            $auditHi=(string)$pdo->query('SELECT COALESCE(MAX(id),0) FROM audit_log')->fetchColumn();
            $outboxHi=(string)$pdo->query('SELECT COALESCE(MAX(sequence_id),0) FROM public_projection_outbox')->fetchColumn();
            need(($in['reports_target']??null)===null,'RECOVERY_FINGERPRINT_BASELINE_REQUIRED');
            $reportsBaseline=reportsTarget($pdo);
        }else{
            $auditHi=req($in,'audit_hi','/^(0|[1-9][0-9]{0,18})$/D');$outboxHi=req($in,'outbox_hi','/^(0|[1-9][0-9]{0,18})$/D');
            need($id>0,'RECOVERY_AGENT_INVALID');
            $baselineJson=$in['reports_target']??null;
            need(is_string($baselineJson)&&strlen($baselineJson)<=256,'RECOVERY_REPORT_TARGET_PIN_REQUIRED');
            $reportsBaseline=json_decode($baselineJson,true,8,JSON_THROW_ON_ERROR);
            need($reportsBaseline===null||is_array($reportsBaseline),'RECOVERY_REPORT_TARGET_INVALID');
        }
        $latest=checkAuditProjectionDelta($pdo,$auditHi,$outboxHi,$id);
        verifyReportsTarget($reportsBaseline,$latest,reportsTarget($pdo));
        $fingerprint=digest($pdo,$auditHi,$outboxHi,$reportsBaseline);$archive=archivedDigest($pdo);$pdo->commit();
        echo json_encode(['success'=>true,'fingerprint'=>$fingerprint,'archive_digest'=>$archive,'audit_hi'=>$auditHi,'outbox_hi'=>$outboxHi,'reports_target'=>json_encode($reportsBaseline,JSON_THROW_ON_ERROR),'agents'=>array_map(static fn($a)=>['id'=>(int)$a['id'],'name'=>(string)$a['name'],'reenrollment_required'=>$a['last_error']==='disaster_reenrollment_required'],$agents),'local_base_url'=>$base],JSON_THROW_ON_ERROR);exit;
    }
    need(is_array($agent),'RECOVERY_AGENT_NOT_ACTIVE');$pair=$core->windowsServicesPairing();$printing=$core->printing();
    $tickets=[];
    foreach(glob($root.'/Data/secrets/windows-services-pairing/*.json')?:[] as $f){
        need(is_file($f)&&!is_link($f),'RECOVERY_TICKET_INVALID');
        $t=json_decode((string)file_get_contents($f),true,32,JSON_THROW_ON_ERROR);
        need(is_array($t)&&($t['format']??null)==='sokna-windows-services-pairing-ticket-v1','RECOVERY_TICKET_INVALID');
        $tickets[]=$t;
    }
    if($action==='issue'){
        need($agent['last_error']==='disaster_reenrollment_required','RECOVERY_AGENT_ALREADY_ROTATED');
        $username=$in['username']??null;$password=$in['password']??null;
        need(is_string($username)&&$username!==''&&strlen($username)<=190&&is_string($password)&&$password!==''&&strlen($password)<=1024,'RECOVERY_ADMIN_REQUIRED');
        $login=$core->auth()->loginAttempt($username,$password);unset($password,$in['password']);$actor=$core->auth()->currentUser();
        need(($login['ok']??false)===true&&is_array($actor)&&($actor['role']??'')==='admin','RECOVERY_ADMIN_NOT_AUTHENTICATED');
        // A previous response may have been lost before the code was stored.
        // Only supersede an issued, same-agent rotation; never an exchanged or
        // foreign ticket. Existing service owns all ticket mutations.
        foreach($tickets as $t){if(in_array($t['state']??null,['issued','exchanged'],true))need(($t['state']??null)==='issued'&&($t['mode']??null)==='token_rotation'&&(int)$t['print_agent_id']===$id,'RECOVERY_OTHER_TICKET_PENDING');}
        $ticket=$pair->createRotation($actor,$id);need((int)$ticket['print_agent_id']===$id,'RECOVERY_AGENT_ID_MISMATCH');
        echo json_encode(['success'=>true,'pairing_id'=>$ticket['pairing_id'],'pairing_code'=>$ticket['pairing_code'],'local_base_url'=>$base],JSON_THROW_ON_ERROR);exit;
    }
    $pid=req($in,'pairing_id','/^wsp-[a-f0-9]{24}$/D');
    $ticket=null;foreach($tickets as $t)if(($t['pairing_id']??null)===$pid)$ticket=$t;
    need(is_array($ticket)&&($ticket['mode']??null)==='token_rotation'&&(int)$ticket['print_agent_id']===$id,'RECOVERY_AGENT_TICKET_MISMATCH');
    if(in_array($action,['probe','post_probe'],true)){
        need(($ticket['state']??null)==='confirmed','RECOVERY_CONFIRM_NOT_VERIFIED');
        $token=req($in,'token','/^[a-f0-9]{64}$/D');$authenticated=$printing->authenticate($token);need((int)$authenticated['id']===$id,'RECOVERY_AGENT_ID_MISMATCH');
        $result=$printing->probe($authenticated,'6.2.13');$result['agent_id']=$id;
        $rt=trim((string)file_get_contents($root.'/Data/secrets/runtime-health.token'));
        $lt=(string)($cfg['runtime']['local_token']??'');need(strlen($rt)>=32&&strlen($lt)>=32,'RECOVERY_RUNTIME_TOKEN_INVALID');
        $result['runtime_sha256']=hash('sha256',$rt);$result['local_sha256']=hash('sha256',$lt);
        echo json_encode($result,JSON_THROW_ON_ERROR);exit;
    }
    $code=req($in,'code','/^ws1_[a-f0-9]{24}_[a-f0-9]{48}$/D');need('wsp-'.substr($code,4,24)===$pid,'RECOVERY_AGENT_TICKET_MISMATCH');
    $out=$action==='exchange'?$pair->exchange($code,'127.0.0.1'):$pair->confirm($code,'127.0.0.1');
    echo json_encode(['success'=>true]+$out,JSON_THROW_ON_ERROR);
}catch(Throwable $e){
    // Only stable allowlisted diagnostics; never credentials, SQL or row data.
    $code=$e instanceof RuntimeException&&preg_match('/^RECOVERY_[A-Z0-9_]+$/D',$e->getMessage())===1?$e->getMessage():'RECOVERY_PAIRING_BRIDGE_FAILED';
    fwrite(STDERR,$code."\n");exit(1);
}
