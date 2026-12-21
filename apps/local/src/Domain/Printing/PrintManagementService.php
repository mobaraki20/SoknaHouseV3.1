<?php
declare(strict_types=1);

namespace Sokna\Local\Domain\Printing;

use DateTimeImmutable;
use DateTimeZone;
use PDO;

final class PrintManagementService
{
    public const HEARTBEAT_FRESH_SECONDS=180;

    public function __construct(private readonly PDO $pdo,private readonly PrintTemplatePackageService $templates) {}

    private function venueTitle(): string
    {
        $query=$this->pdo->prepare('SELECT setting_value FROM settings WHERE setting_key=? LIMIT 1');
        $query->execute(['cafe.name']);
        $name=trim((string)($query->fetchColumn()?:''));
        return $name!==''?(function_exists('mb_substr')?mb_substr($name,0,120,'UTF-8'):substr($name,0,120)):'مجموعه';
    }

    public function snapshot(): array
    {
        $agents=$this->pdo->query(
            "SELECT id,name,token_hint,active,hostname,agent_version,os_version,printers_json,health_json,bridge_protocol_version,bridge_port,bridge_pairing_id,bridge_origin,\n".
            "       local_backlog_count,local_unknown_count,sqlite_health,disk_free_mb,last_heartbeat_at,last_seen_at,last_error,created_at\n".
            "FROM print_agents ORDER BY active DESC,id DESC"
        )->fetchAll(PDO::FETCH_ASSOC);
        $agentMap=[];
        foreach($agents as &$agent){
            $agent['printers']=$this->normalizePrinters($this->decode((string)($agent['printers_json']??'')));
            $agent['health']=$this->decode((string)($agent['health_json']??''));
            $age=$this->age((string)($agent['last_heartbeat_at']??''));
            $active=(int)($agent['active']??0)===1;
            $version=trim((string)($agent['agent_version']??''));
            $compatible=$version!==''&&version_compare($version,PrintService::MINIMUM_AGENT_VERSION,'>=');
            $connected=$active&&$age!==null&&$age<=self::HEARTBEAT_FRESH_SECONDS;
            $agent['heartbeat_age_seconds']=$age;
            $agent['minimum_supported_version']=PrintService::MINIMUM_AGENT_VERSION;
            $agent['recommended_version']=PrintService::RECOMMENDED_AGENT_VERSION;
            $agent['version_compatible']=$compatible;
            $agent['connected']=$connected;
            $agent['connection_status']=!$active?'inactive':($age===null?'never_connected':($connected?'connected':'stale'));
            $agent['preview_ready']=$connected&&$compatible&&(int)($agent['bridge_protocol_version']??0)===1&&(int)($agent['bridge_port']??0)>0&&trim((string)($agent['bridge_pairing_id']??''))!=='';
            $agent['ready_printer_count']=count(array_filter($agent['printers'],static fn(array $p):bool=>!empty($p['ready'])));
            $agent['printer_count']=count($agent['printers']);
            $agent['operational']=$connected&&$compatible&&trim((string)($agent['sqlite_health']??''))==='ok';
            $agent['attention_code']=$this->agentAttentionCode($agent);
            unset($agent['printers_json'],$agent['health_json'],$agent['bridge_pairing_id']);
            $agentMap[(int)$agent['id']]=$agent;
        }unset($agent);

        $destinations=$this->pdo->query(
            "SELECT d.destination_key,d.label,d.destination_type,d.agent_id,d.windows_queue_name,d.fallback_agent_id,d.fallback_windows_queue_name,d.active,d.required_for_operation,\n".
            "       d.paper_width_mm,d.printable_width_mm,d.copies,d.layout_mode,d.updated_at,a.name agent_name,fa.name fallback_agent_name\n".
            "FROM print_destinations d LEFT JOIN print_agents a ON a.id=d.agent_id LEFT JOIN print_agents fa ON fa.id=d.fallback_agent_id ORDER BY d.destination_key"
        )->fetchAll(PDO::FETCH_ASSOC);
        foreach($destinations as &$destination){
            $agent=$agentMap[(int)($destination['agent_id']??0)]??null;$fallback=$agentMap[(int)($destination['fallback_agent_id']??0)]??null;
            $state=$this->destinationState($destination,is_array($agent)?$agent:null,is_array($fallback)?$fallback:null);
            $destination+=$state;
        }unset($destination);

        $jobSelect=$this->jobSelect();
        $jobs=$this->pdo->query($jobSelect."ORDER BY j.id DESC LIMIT 60")->fetchAll(PDO::FETCH_ASSOC);
        $activeJobs=$this->pdo->query($jobSelect."WHERE j.recovery_archived_at IS NULL AND j.status IN ('pending','reserved','claimed','started','failed','blocked','unknown','recovery_hold') ORDER BY j.id DESC LIMIT 200")->fetchAll(PDO::FETCH_ASSOC);
        $historyJobs=$this->pdo->query($jobSelect."WHERE (j.recovery_archived_at IS NOT NULL OR j.status IN ('submitted','cancelled')) ORDER BY j.id DESC LIMIT 60")->fetchAll(PDO::FETCH_ASSOC);

        $counts=['pending'=>0,'reserved'=>0,'claimed'=>0,'started'=>0,'submitted'=>0,'failed'=>0,'unknown'=>0,'recovery_hold'=>0,'cancelled'=>0,'blocked'=>0];
        $rows=$this->pdo->query("SELECT status,COUNT(*) c FROM print_jobs WHERE recovery_archived_at IS NULL GROUP BY status")->fetchAll(PDO::FETCH_ASSOC);
        foreach($rows as $row){$status=(string)($row['status']??'');if(array_key_exists($status,$counts))$counts[$status]=(int)$row['c'];}
        $serverBacklog=$counts['pending']+$counts['reserved']+$counts['claimed']+$counts['started'];
        $attention=$counts['failed']+$counts['unknown']+$counts['recovery_hold']+$counts['blocked'];
        $stalled=(int)$this->pdo->query("SELECT COUNT(*) FROM print_jobs WHERE recovery_archived_at IS NULL AND status='pending' AND attempt_count=0 AND created_at < (NOW() - INTERVAL 60 SECOND)")->fetchColumn();

        return [
            'venue_title'=>$this->venueTitle(),
            'agents'=>$agents,
            'destinations'=>$destinations,
            'recent_jobs'=>$jobs,
            'active_jobs'=>$activeJobs,
            'history_jobs'=>$historyJobs,
            'templates'=>$this->templates->snapshot(),
            'server_queue'=>[
                'counts'=>$counts,
                'backlog_count'=>$serverBacklog,
                'attention_count'=>$attention,
                'stalled_unclaimed_count'=>$stalled,
            ],
            'heartbeat_fresh_seconds'=>self::HEARTBEAT_FRESH_SECONDS,
        ];
    }

    private function jobFrom(): string
    {
        // Only established entity types can resolve a business document. A test
        // token or unrelated numeric entity must never be interpreted as an order.
        $id="CASE WHEN j.entity_id REGEXP '^[1-9][0-9]{0,18}$' THEN CAST(j.entity_id AS UNSIGNED) ELSE NULL END";
        return " FROM print_jobs j JOIN print_destinations d ON d.destination_key=j.destination_key"
            ." LEFT JOIN print_agents a ON a.id=j.claimed_by_agent_id"
            ." LEFT JOIN order_item_adjustments adj ON j.entity_type='order_item_adjustment' AND adj.id=($id)"
            ." LEFT JOIN orders o ON o.id=CASE WHEN j.entity_type IN ('order','order_reprint','order_cancellation') THEN ($id) WHEN j.entity_type='order_item_adjustment' THEN adj.order_id ELSE NULL END"
            ." LEFT JOIN settlement_records sr ON j.entity_type IN ('settlement','settlement_reprint') AND sr.id=($id) ";
    }
    private function jobSelect(): string
    {
        return
            "SELECT j.id,j.job_type,j.destination_key,j.status,j.recovery_archived_at,j.blocked_reason,j.entity_type,j.entity_id,j.attempt_count,j.last_error_code,j.last_error,\n".
            "       j.resolution_state,j.claimed_by_agent_id,j.claimed_at,j.accepted_at,j.submitted_at,j.completed_at,j.created_at,j.updated_at,\n".
            "       GREATEST(0,TIMESTAMPDIFF(SECOND,j.updated_at,NOW())) age_seconds,d.label destination_label,a.name agent_name,\n".
            "       o.business_order_number,o.business_date order_business_date,o.public_code order_public_code,sr.invoice_number".$this->jobFrom();
    }

    public function job(int $id): array
    {
        if($id<1)throw new PrintException('invalid_job','شناسه چاپ معتبر نیست.',422);
        $st=$this->pdo->prepare($this->jobSelect().'WHERE j.id=?');$st->execute([$id]);$row=$st->fetch(PDO::FETCH_ASSOC);
        if(!$row)throw new PrintException('job_not_found','کار چاپ پیدا نشد.',404);
        return $row;
    }

    /** Filter the complete server-side queue/history, never just the snapshot's recent rows. */
    public function jobs(string $scope,int $page=1,string $status='',string $query=''): array
    {
        $allowed=match($scope){
            'active'=>['pending','reserved','claimed','started','failed','blocked','unknown','recovery_hold'],
            'history'=>['submitted','cancelled'],
            default=>throw new PrintException('invalid_scope','محدوده چاپ معتبر نیست.',422)
        };
        $where="j.status IN ('".implode("','",$allowed)."')";$where=$scope==='active'?'(j.recovery_archived_at IS NULL AND '.$where.')':'(j.recovery_archived_at IS NOT NULL OR '.$where.')';$params=[];
        if($status!==''){
            if(!in_array($status,$allowed,true))throw new PrintException('invalid_status','وضعیت چاپ برای این فهرست معتبر نیست.',422);
            $where.=' AND j.status=?';$params[]=$status;
        }
        if(strlen($query)>480||!preg_match('//u',$query))throw new PrintException('invalid_query','عبارت جست‌وجو معتبر نیست.',422);
        $query=\Sokna\Local\Search\SearchNormalizer::normalize($query);
        if(preg_match_all('/./us',$query)>120)throw new PrintException('invalid_query','عبارت جست‌وجو بیش از حد طولانی است.',422);
        if($query!==''){
            // Numeric references are exact (including Persian and Arabic digits), not substring matches.
            if(preg_match('/^#?([0-9]{1,20})$/D',$query,$m)){
                $number=ltrim($m[1],'0');if($number==='')$number='0';
                // Compare as text to avoid overflow/coercion for a user-entered large identifier.
                $where.=' AND (CAST(j.id AS CHAR)=? OR j.entity_id=? OR CAST(o.business_order_number AS CHAR)=? OR sr.invoice_number=?)';array_push($params,$number,$number,$number,$number);
            }else{
                // Literal text, not LIKE wildcard syntax; bind every search value.
                $literal='%'.strtr($query,['!'=>'!!','%'=>'!%','_'=>'!_']).'%';
                $fields=['j.entity_id','j.destination_key','j.job_type','d.label','o.public_code','sr.invoice_number'];$clauses=[];
                foreach($fields as $field){$clauses[]=\Sokna\Local\Search\SearchNormalizer::sqlText($field)." LIKE ? ESCAPE '!'";$params[]=$literal;}
                $where.=' AND ('.implode(' OR ',$clauses).')';
            }
        }
        $limit=25;$page=max(1,min(100000,$page));
        // Count and page share one repeatable-read view when this is a standalone read.
        $owns=!$this->pdo->inTransaction();if($owns){$this->pdo->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');$this->pdo->beginTransaction();}
        try{
            $count=$this->pdo->prepare("SELECT COUNT(*)".$this->jobFrom()." WHERE $where");
            $count->execute($params);$total=(int)$count->fetchColumn();
            $pages=max(1,(int)ceil($total/$limit));$page=min($page,$pages);$offset=($page-1)*$limit;
            $order=$scope==='active'?"CASE WHEN j.status IN ('failed','blocked','unknown','recovery_hold') THEN 0 ELSE 1 END,j.id DESC":"j.id DESC";
            $st=$this->pdo->prepare($this->jobSelect()."WHERE $where ORDER BY $order LIMIT $limit OFFSET $offset");
            $st->execute($params);$rows=$st->fetchAll(PDO::FETCH_ASSOC);
            if($owns)$this->pdo->commit();
            return ['rows'=>$rows,'page'=>$page,'pages'=>$pages,'total'=>$total];
        }catch(\Throwable $e){if($owns&&$this->pdo->inTransaction())$this->pdo->rollBack();throw $e;}
    }

    /** @param array<string,mixed> $agent */
    private function agentAttentionCode(array $agent): string
    {
        if((int)($agent['active']??0)!==1)return 'inactive';
        if(($agent['connection_status']??'')==='never_connected')return 'never_connected';
        if(($agent['connection_status']??'')==='stale')return 'stale';
        if(empty($agent['version_compatible']))return 'version_incompatible';
        if(trim((string)($agent['sqlite_health']??''))!=='ok')return 'queue_storage_unhealthy';
        if(trim((string)($agent['last_error']??''))!=='')return 'agent_error';
        return 'ready';
    }

    /** @param array<string,mixed> $destination @param null|array<string,mixed> $agent @param null|array<string,mixed> $fallback */
    private function destinationState(array $destination,?array $agent,?array $fallback): array
    {
        if((int)($destination['active']??0)!==1)return ['readiness_code'=>'inactive','readiness_label'=>'غیرفعال','configuration_valid'=>false,'operational'=>false,'using_fallback'=>false];
        $primary=$this->routeState($agent,trim((string)($destination['windows_queue_name']??'')));
        if(!empty($primary['operational']))return array_merge($primary,['readiness_code'=>'ready','readiness_label'=>'آماده چاپ','using_fallback'=>false,'primary_readiness'=>$primary['readiness_code']]);
        $fallbackQueue=trim((string)($destination['fallback_windows_queue_name']??''));
        $fallbackState=$fallbackQueue!==''?$this->routeState($fallback,$fallbackQueue):['readiness_code'=>'fallback_not_configured','readiness_label'=>'مسیر پشتیبان تعریف نشده','configuration_valid'=>false,'operational'=>false];
        if(!empty($fallbackState['operational']))return array_merge($fallbackState,['readiness_code'=>'fallback_ready','readiness_label'=>'آماده از مسیر پشتیبان','using_fallback'=>true,'primary_readiness'=>$primary['readiness_code'],'primary_readiness_label'=>$primary['readiness_label']]);
        return ['readiness_code'=>(string)$primary['readiness_code'],'readiness_label'=>(string)$primary['readiness_label'],'configuration_valid'=>!empty($primary['configuration_valid'])||!empty($fallbackState['configuration_valid']),'operational'=>false,'using_fallback'=>false,'primary_readiness'=>$primary['readiness_code'],'primary_readiness_label'=>$primary['readiness_label'],'fallback_readiness'=>$fallbackState['readiness_code'],'fallback_readiness_label'=>$fallbackState['readiness_label']];
    }

    /** @param null|array<string,mixed> $agent */
    private function routeState(?array $agent,string $queue): array
    {
        if($agent===null)return ['readiness_code'=>'agent_missing','readiness_label'=>'دستگاه چاپ انتخاب نشده','configuration_valid'=>false,'operational'=>false];
        $connection=(string)($agent['connection_status']??'');
        if($connection==='never_connected')return ['readiness_code'=>'agent_never_connected','readiness_label'=>'سرویس چاپ هنوز متصل نشده','configuration_valid'=>false,'operational'=>false];
        if($connection!=='connected')return ['readiness_code'=>'agent_stale','readiness_label'=>'ارتباط سرویس چاپ قدیمی است','configuration_valid'=>false,'operational'=>false];
        if(trim((string)($agent['sqlite_health']??''))!=='ok')return ['readiness_code'=>'queue_storage_unhealthy','readiness_label'=>'ذخیره‌سازی صف چاپ سالم نیست','configuration_valid'=>false,'operational'=>false];
        if(empty($agent['version_compatible']))return ['readiness_code'=>'agent_version_incompatible','readiness_label'=>'نسخه سرویس چاپ سازگار نیست','configuration_valid'=>false,'operational'=>false];
        if($queue==='')return ['readiness_code'=>'queue_missing','readiness_label'=>'چاپگر ویندوز انتخاب نشده','configuration_valid'=>false,'operational'=>false];
        $printer=$this->findPrinter((array)($agent['printers']??[]),$queue);
        if($printer===null)return ['readiness_code'=>'queue_not_reported','readiness_label'=>'این چاپگر توسط ویندوز گزارش نشده','configuration_valid'=>false,'operational'=>false];
        if(empty($printer['automation_capable']))return ['readiness_code'=>'queue_not_automation_capable','readiness_label'=>'این صف برای چاپ خودکار قابل استفاده نیست','configuration_valid'=>false,'operational'=>false,'printer'=>$printer];
        if(empty($printer['ready']))return ['readiness_code'=>(string)$printer['readiness_code'],'readiness_label'=>(string)$printer['readiness_label'],'configuration_valid'=>true,'operational'=>false,'printer'=>$printer];
        return ['readiness_code'=>'ready','readiness_label'=>'آماده چاپ','configuration_valid'=>true,'operational'=>true,'printer'=>$printer];
    }

    /** @param array<int,array<string,mixed>> $printers */
    private function findPrinter(array $printers,string $name): ?array
    {
        foreach($printers as $printer)if(strcasecmp(trim((string)($printer['name']??'')),trim($name))===0)return $printer;
        return null;
    }

    /** @param array<int,mixed> $rows @return array<int,array<string,mixed>> */
    private function normalizePrinters(array $rows): array
    {
        $out=[];
        foreach($rows as $row){
            if(!is_array($row))continue;
            $automation=$this->boolValue($row['automation_capable']??false);
            $offline=$this->boolValue($row['offline']??false);$paused=$this->boolValue($row['paused']??false);$paperOut=$this->boolValue($row['paper_out']??false);$error=$this->boolValue($row['error']??false);
            $name=trim((string)($row['name']??''));$port=trim((string)($row['port']??''));
            $interactiveVirtual=!$automation&&(stripos($name,'Microsoft Print to PDF')!==false||stripos($name,'Microsoft XPS Document Writer')!==false||in_array(strtoupper($port),['PORTPROMPT:','FILE:','SHRFAX:'],true));
            [$code,$label]=!$automation?['queue_not_automation_capable',$interactiveVirtual?'صف تعاملی است؛ Windows Service نمی‌تواند پنجره Save As را مدیریت کند':'برای چاپ خودکار قابل استفاده نیست']:
                ($offline?['printer_offline','چاپگر آفلاین است']:
                ($paused?['printer_paused','صف چاپ متوقف است']:
                ($paperOut?['printer_paper_out','کاغذ چاپگر تمام شده است']:
                ($error?['printer_error','چاپگر خطا دارد']:['ready','آماده چاپ']))));
            $out[]=[
                'name'=>$name,
                'offline'=>$offline,'paused'=>$paused,'paper_out'=>$paperOut,'error'=>$error,
                'jobs'=>max(0,(int)($row['jobs']??0)),
                'driver'=>trim((string)($row['driver']??'')),
                'port'=>$port,
                'automation_capable'=>$automation,
                'ready'=>$code==='ready','readiness_code'=>$code,'readiness_label'=>$label,
            ];
        }
        return $out;
    }

    private function boolValue(mixed $value): bool
    {
        if(is_bool($value))return $value;
        if(is_int($value)||is_float($value))return (int)$value===1;
        return in_array(strtolower(trim((string)$value)),['1','true','yes','on'],true);
    }

    private function age(string $value): ?int
    {
        $value=trim($value);if($value==='')return null;
        try{
            if(preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}(?:\.\d+)?$/D',$value))$ts=(new DateTimeImmutable($value,new DateTimeZone(date_default_timezone_get())))->getTimestamp();
            else $ts=(new DateTimeImmutable($value))->getTimestamp();
        }catch(\Throwable){return null;}
        return max(0,time()-$ts);
    }

    private function decode(string $json): array
    {
        if(trim($json)==='')return [];
        $value=json_decode($json,true);
        return is_array($value)?$value:[];
    }
}
