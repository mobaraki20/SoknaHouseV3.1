<?php
declare(strict_types=1);

namespace Sokna\Local\Domain\StaffConsumption;

use PDO;
use Sokna\Local\Core\Capabilities;
use Sokna\Local\Core\IdentityRepository;
use Sokna\Local\Core\Observability;
use Sokna\Local\Domain\Orders\OrderCatalogService;
use Sokna\Local\Domain\Orders\OrderCommitException;
use Sokna\Local\Search\SearchNormalizer;
use Throwable;

final class StaffConsumptionWorkspaceService
{
    private const ACCESS=[
        'staff_consumption_self','staff_consumption_proxy','staff_benefit_manage','staff_account_manage','staff_consumption_reports',
    ];

    public function __construct(
        private readonly PDO $pdo,
        private readonly IdentityRepository $identity,
        private readonly Capabilities $capabilities,
        private readonly PersonnelRepository $personnel,
        private readonly StaffConsumptionFoundationService $foundation,
        private readonly OrderCatalogService $catalog,
        private readonly StaffBenefitCalculationService $benefits,
        private readonly Observability $observability,
    ) {}

    public function snapshot(array $user): array
    {
        $fresh=$this->assertWorkspaceAccess($user);$access=$this->accessMap($fresh);
        $self=$access['staff_consumption_self']?$this->personnel->findActiveByLinkedUserId((int)$fresh['id']):null;
        $needsPersonnel=$access['staff_consumption_proxy']||$access['staff_benefit_manage']||$access['staff_account_manage']||$access['staff_consumption_reports'];
        $personnel=$needsPersonnel?$this->activePersonnel():($self!==null?[$self]:[]);
        $canConsume=$access['staff_consumption_self']||$access['staff_consumption_proxy'];
        $catalog=$canConsume?$this->catalog->staffCatalogRows():[];
        $catalogGroups=$canConsume?$this->catalog->staffCatalogGroups():[];
        // Keep the daily-consumption snapshot independent from the read-only history query.
        // History has its own paginated endpoint and is loaded only when the operator opens it.
        $history=['rows'=>[],'pagination'=>['total'=>0,'offset'=>0,'limit'=>30,'has_more'=>false]];
        return [
            'success'=>true,
            'module_enabled'=>$this->moduleEnabled(),
            'access'=>$access,
            'self_personnel'=>$self,
            'personnel'=>$personnel,
            'historical_personnel'=>($access['staff_account_manage']||$access['staff_consumption_reports'])?$this->historicalPersonnel():[],
            'catalog'=>$catalog,
            'catalog_groups'=>$catalogGroups,
            'history'=>$history['rows'],
            'history_pagination'=>$history['pagination'],
            'benefits'=>$access['staff_benefit_manage']?$this->benefitManagementSnapshot():null,
            'report_defaults'=>['from'=>date('Y-m-01'),'to'=>date('Y-m-d')],
        ];
    }

    public function quoteSelf(array $data,array $user): array
    {
        $this->assertModuleEnabled();
        $personnel=$this->foundation->selfConsumer($user);
        return $this->quote((int)$personnel['id'],$data,$user);
    }

    public function quoteForPersonnel(int $personnelId,array $data,array $user): array
    {
        $this->assertModuleEnabled();
        $personnel=$this->foundation->proxyConsumer($personnelId,$user);
        return $this->quote((int)$personnel['id'],$data,$user);
    }

    public function history(?int $personnelId,array $user,int $limit=100,int $offset=0,string $query='',string $status='all',string $from='',string $to=''): array
    {
        $fresh=$this->assertWorkspaceAccess($user);$canReport=$this->capabilities->has('staff_consumption_reports',$fresh);
        if($canReport)return ['success'=>true]+$this->historyPage(($personnelId??0)>0?$personnelId:null,$limit,$offset,$query,$status,$from,$to);
        if(!$this->capabilities->has('staff_consumption_self',$fresh))throw new StaffConsumptionException('forbidden','دسترسی مشاهده سابقه مصرف فعال نیست.',403);
        $self=$this->personnel->findActiveByLinkedUserId((int)$fresh['id']);
        if($self===null)throw new StaffConsumptionException('personnel_not_linked','برای این حساب پرسنل فعال متصل نشده است.',409);
        if(($personnelId??0)>0&&(int)$personnelId!==(int)$self['id'])throw new StaffConsumptionException('forbidden','این سابقه برای حساب شما قابل مشاهده نیست.',403);
        return ['success'=>true]+$this->historyPage((int)$self['id'],$limit,$offset,$query,$status,$from,$to);
    }

    public function corrections(int $id,array $user): array
    {
        $fresh=$this->assertWorkspaceAccess($user);$q=$this->pdo->prepare('SELECT consumer_personnel_id FROM staff_consumptions WHERE id=?');$q->execute([$id]);$person=$q->fetchColumn();
        if($person===false)throw new StaffConsumptionException('staff_consumption_not_found','سند مصرف پیدا نشد.',404);
        if(!$this->capabilities->has('staff_consumption_reports',$fresh)){
            $self=$this->capabilities->has('staff_consumption_self',$fresh)?$this->personnel->findActiveByLinkedUserId((int)$fresh['id']):null;
            if($self===null||(int)$self['id']!==(int)$person)throw new StaffConsumptionException('forbidden','این سابقه برای حساب شما قابل مشاهده نیست.',403);
        }
        $q=$this->pdo->prepare('SELECT c.id,c.previous_correction_id,c.ledger_entry_id,c.disposition,c.previous_payable_amount,c.corrected_payable_amount,c.amount_delta,c.reason,c.occurred_at,u.display_name actor_name FROM staff_consumption_corrections c JOIN users u ON u.id=c.actor_user_id WHERE c.consumption_id=? ORDER BY c.id DESC');$q->execute([$id]);
        return ['success'=>true,'consumption_id'=>$id,'rows'=>$q->fetchAll(PDO::FETCH_ASSOC)];
    }

    private function quote(int $personnelId,array $data,array $user): array
    {
        $occurredAt=$this->dateTime($data['occurred_at']??null);$runtime=is_array($data['runtime_override']??null)?$data['runtime_override']:null;
        try{
            $normalized=$this->catalog->normalizeRows($data['items']??null,false);
            $this->pdo->beginTransaction();
            try{
                $catalogLines=$this->catalog->snapshotRowsTx($normalized,'staff');
                $quoteLines=array_map(static fn(array $line):array=>[
                    'item_id'=>(int)$line['item_id'],'category_id'=>(int)$line['category_id'],'item_name'=>(string)$line['item_name'],
                    'unit_price'=>(int)$line['unit_price'],'quantity'=>(int)$line['quantity'],
                ],$catalogLines);
                $quote=$this->benefits->quote($personnelId,$quoteLines,$occurredAt,$user,$runtime);
                $payable=(int)($quote['menu_value_amount']??0)-(int)($quote['benefit_amount']??0)-(int)($quote['discount_amount']??0);
                if($payable<0)throw new StaffConsumptionException('quote_amount_invalid','مبلغ قابل پرداخت محاسبه‌شده معتبر نیست.',500);
                $quoteView=$quote;$quoteView['payable_amount']=$payable;$quoteView['confirmation_signature']=StaffBenefitCalculationService::confirmationSignature($quote,$normalized,$data,(int)$user['id']);
                $this->pdo->commit();
            }catch(Throwable $e){if($this->pdo->inTransaction())$this->pdo->rollBack();throw $e;}
        }catch(OrderCommitException $e){throw new StaffConsumptionException($e->errorCode,$e->getMessage(),$e->httpStatus);}
        return ['success'=>true,'quote'=>$quoteView,'occurred_at'=>$occurredAt];
    }

    private function activePersonnel(): array
    {
        return $this->pdo->query(
            "SELECT p.id,p.display_name,p.personnel_code,p.job_title,p.linked_user_id,u.username linked_username " .
            "FROM personnel p LEFT JOIN users u ON u.id=p.linked_user_id " .
            "WHERE p.active=1 AND p.archived_at IS NULL ORDER BY p.display_name,p.id"
        )->fetchAll(PDO::FETCH_ASSOC);
    }

    /** Historical accounts/reports only; never offered for a new consumption. */
    private function historicalPersonnel(): array
    {
        return $this->pdo->query(
            "SELECT p.id,p.display_name,p.personnel_code,p.job_title,p.linked_user_id," .
            "CASE WHEN p.active=1 AND p.archived_at IS NULL THEN 0 ELSE 1 END historical_only " .
            "FROM personnel p ORDER BY historical_only,p.display_name,p.id"
        )->fetchAll(PDO::FETCH_ASSOC);
    }

    /** Read-only history. Eligibility is a preliminary display hint, never a mutation authorization. */
    private function historyPage(?int $personnelId,int $limit,int $offset=0,string $query='',string $status='all',string $from='',string $to=''): array
    {
        $limit=max(1,min(250,$limit));$params=[];$where="sc.status IN ('posted','reversed')";
        if(($personnelId??0)>0){$where.=' AND sc.consumer_personnel_id=?';$params[]=$personnelId;}
        if(!in_array($status,['all','posted','reversed','corrected'],true))throw new StaffConsumptionException('invalid_history_status','وضعیت فیلتر معتبر نیست.',422);
        if($status==='corrected')$where.=' AND EXISTS(SELECT 1 FROM staff_consumption_corrections cx WHERE cx.consumption_id=sc.id)';
        elseif($status!=='all'){$where.=' AND sc.status=?';$params[]=$status;}
        // Search is human text, not an identifier parser: normalize Arabic/Persian
        // yeh/kaf, digits, ZWNJ and repeated whitespace without changing stored
        // snapshots or casting document codes (leading zeroes remain significant).
        $query=SearchNormalizer::normalize($query);
        if(SearchNormalizer::length($query)>300)throw new StaffConsumptionException('invalid_history_query','عبارت جست‌وجو بیش از حد طولانی است.',422);
        if($query!==''){
            $like='%'.str_replace(['!','%','_'],['!!','!%','!_'],$query).'%';
            $code=SearchNormalizer::sqlText('sc.public_code');
            $consumer=SearchNormalizer::sqlText('sc.consumer_name_snapshot');
            $recorder=SearchNormalizer::sqlText('u.display_name');
            $item=SearchNormalizer::sqlText('sl.item_name_snapshot');
            $where.=" AND ({$code} LIKE ? ESCAPE '!' OR {$consumer} LIKE ? ESCAPE '!' OR {$recorder} LIKE ? ESCAPE '!' OR EXISTS(SELECT 1 FROM staff_consumption_lines sl WHERE sl.consumption_id=sc.id AND {$item} LIKE ? ESCAPE '!'))";
            array_push($params,$like,$like,$like,$like);
        }
        foreach([$from,$to] as $date){
            if($date==='')continue;
            if(preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D',$date,$m)!==1||!checkdate((int)$m[2],(int)$m[3],(int)$m[1]))throw new StaffConsumptionException('invalid_history_date','بازه روز کاری معتبر نیست.',422);
        }
        if($from!==''&&$to!==''&&$from>$to)throw new StaffConsumptionException('invalid_history_range','تاریخ شروع نباید پس از پایان باشد.',422);
        if($from!==''){$where.=' AND sc.business_date>=?';$params[]=$from;}
        if($to!==''){$where.=' AND sc.business_date<=?';$params[]=$to;}

        // The readable history list depends only on the canonical consumption,
        // user, correction and line records. Optional order/printing/settlement
        // eligibility checks run separately and can never hide the history rows.
        $scope=" FROM staff_consumptions sc JOIN users u ON u.id=sc.recorded_by_user_id WHERE {$where}";
        $count=$this->pdo->prepare('SELECT COUNT(*)'.$scope);$count->execute($params);$total=(int)$count->fetchColumn();
        $offset=max(0,min($offset,intdiv(max(0,$total-1),$limit)*$limit));
        $sql="SELECT sc.id,sc.public_code,sc.consumer_personnel_id,sc.recorded_by_user_id,sc.consumer_name_snapshot," .
            "u.display_name recorder_name,sc.menu_value_amount,sc.benefit_amount,sc.discount_amount,sc.payable_amount,sc.known_cost_amount," .
            "sc.business_date,sc.business_shift_key,sc.created_at,sc.status,c.id correction_id,c.disposition,COALESCE(c.corrected_payable_amount,sc.payable_amount) corrected_payable_amount," .
            "EXISTS(SELECT 1 FROM personnel p WHERE p.id=sc.consumer_personnel_id AND p.active=1 AND p.archived_at IS NULL) active_personnel," .
            "EXISTS(SELECT 1 FROM staff_consumptions later WHERE later.consumer_personnel_id=sc.consumer_personnel_id AND later.business_date=sc.business_date AND later.status='posted' AND later.id>sc.id) later_dependency," .
            "(SELECT GROUP_CONCAT(CONCAT(l.item_name_snapshot,' × ',l.quantity) ORDER BY l.id SEPARATOR '، ') FROM staff_consumption_lines l WHERE l.consumption_id=sc.id) items_summary " .
            "FROM staff_consumptions sc JOIN users u ON u.id=sc.recorded_by_user_id LEFT JOIN staff_consumption_corrections c ON c.id=(SELECT MAX(cx.id) FROM staff_consumption_corrections cx WHERE cx.consumption_id=sc.id) WHERE {$where} ORDER BY sc.business_date DESC,sc.id DESC LIMIT {$limit} OFFSET {$offset}";
        $q=$this->pdo->prepare($sql);$q->execute($params);$rows=$q->fetchAll(PDO::FETCH_ASSOC);

        $eligibilityById=[];$eligibilityFailed=false;
        if($rows!==[]){
            $ids=array_values(array_map(static fn(array $row):int=>(int)$row['id'],$rows));
            $marks=implode(',',array_fill(0,count($ids),'?'));
            $eligibilitySql="SELECT sc.id," .
                "EXISTS(SELECT 1 FROM orders o WHERE o.id=sc.order_id AND o.status='accounted' AND o.order_context='staff_consumption' AND COALESCE(o.accounting_origin,'regular')<>'late_served' AND COALESCE(o.table_id,0)=0 AND COALESCE(o.session_id,0)=0) valid_order," .
                "EXISTS(SELECT 1 FROM order_preparation_claims pc WHERE pc.order_id=sc.order_id) preparation_claimed," .
                "EXISTS(SELECT 1 FROM print_jobs pj WHERE pj.entity_id=(CAST(sc.order_id AS CHAR CHARACTER SET utf8mb4) COLLATE utf8mb4_unicode_ci) AND pj.entity_type IN ('order','order_reprint') AND pj.job_type IN ('preparation','preparation_reprint') AND pj.status NOT IN ('pending','blocked','cancelled')) preparation_uncertain," .
                "EXISTS(SELECT 1 FROM settlement_record_lines sl LEFT JOIN order_items oi ON oi.id=sl.order_item_id WHERE sl.order_id=sc.order_id OR oi.order_id=sc.order_id) external_settlement " .
                "FROM staff_consumptions sc WHERE sc.id IN ({$marks})";
            try{
                $eligibilityQuery=$this->pdo->prepare($eligibilitySql);$eligibilityQuery->execute($ids);
                foreach($eligibilityQuery->fetchAll(PDO::FETCH_ASSOC) as $eligibilityRow)$eligibilityById[(int)$eligibilityRow['id']]=$eligibilityRow;
                if(count($eligibilityById)!==count($ids))throw new \RuntimeException('HISTORY_ELIGIBILITY_ROW_MISSING');
            }catch(Throwable $e){
                $eligibilityFailed=true;$correlationId=$this->observability->correlationId();$sqlState=null;$driverCode=null;
                if($e instanceof \PDOException&&is_array($e->errorInfo??null)){
                    $sqlState=is_scalar($e->errorInfo[0]??null)?(string)$e->errorInfo[0]:null;
                    $driverCode=is_scalar($e->errorInfo[1]??null)?(string)$e->errorInfo[1]:null;
                }
                $this->observability->logEvent('warning','staff_consumption.history_eligibility_failed',[
                    'exception_class'=>get_class($e),'exception_code'=>(string)$e->getCode(),
                    'sql_state'=>$sqlState,'driver_code'=>$driverCode,
                    'error_fingerprint'=>substr(hash('sha256',get_class($e).'|'.$e->getMessage()),0,20),
                    'page_rows'=>count($rows),
                ],$correlationId);
            }
        }

        foreach($rows as &$row){
            $row['correction_review']=$row['status']==='posted'&&!empty($row['active_personnel']);
            if($eligibilityFailed){
                // Fail closed: history remains readable, but no cancellation hint
                // or action is offered while preparation/settlement eligibility is unknown.
                $row['void_precheck']='eligibility_unavailable';$row['preparation_state']='unknown';
            }else{
                $eligibility=$eligibilityById[(int)$row['id']]??[];
                $row=array_merge($row,$eligibility);
                $row['void_precheck']=self::historyVoidPrecheck($row);
                $row['preparation_state']=!empty($row['preparation_claimed'])?'claimed':(!empty($row['preparation_uncertain'])?'uncertain':(!empty($row['valid_order'])?'no_dispatch_evidence':'unknown'));
            }
            foreach(['active_personnel','later_dependency','valid_order','preparation_claimed','preparation_uncertain','external_settlement'] as $key)unset($row[$key]);
        }unset($row);
        return ['rows'=>$rows,'pagination'=>['total'=>$total,'offset'=>$offset,'limit'=>$limit,'has_more'=>$offset+count($rows)<$total]];
    }

    private static function historyVoidPrecheck(array $row): string
    {
        if(($row['status']??'')!=='posted')return 'reversed';
        if(!empty($row['correction_id']))return 'corrected';
        if(empty($row['active_personnel']))return 'inactive_personnel';
        if(empty($row['valid_order']))return 'order_unavailable';
        if(!empty($row['later_dependency']))return 'later_dependency';
        if(!empty($row['external_settlement']))return 'external_settlement';
        if(!empty($row['preparation_claimed']))return 'preparation_claimed';
        if(!empty($row['preparation_uncertain']))return 'preparation_uncertain';
        return 'review_required';
    }

    private function benefitManagementSnapshot(): array
    {
        $policies=$this->pdo->query(
            'SELECT p.*, (SELECT COUNT(*) FROM staff_benefit_policy_rules r WHERE r.policy_id=p.id) rule_count FROM staff_benefit_policies p ORDER BY p.active DESC,p.is_default DESC,p.priority,p.id'
        )->fetchAll(PDO::FETCH_ASSOC);
        $rules=$this->pdo->query(
            "SELECT r.*,p.name policy_name,CASE WHEN r.scope_type='item' THEN i.name WHEN r.scope_type='category' THEN c.name ELSE 'همه اقلام' END scope_label " .
            "FROM staff_benefit_policy_rules r JOIN staff_benefit_policies p ON p.id=r.policy_id " .
            "LEFT JOIN items i ON r.scope_type='item' AND i.id=r.scope_id LEFT JOIN categories c ON r.scope_type='category' AND c.id=r.scope_id " .
            'ORDER BY p.priority,p.id,r.priority,r.id'
        )->fetchAll(PDO::FETCH_ASSOC);
        $profiles=$this->pdo->query(
            'SELECT pr.*,p.display_name personnel_name,pol.name policy_name FROM staff_benefit_profiles pr JOIN personnel p ON p.id=pr.personnel_id LEFT JOIN staff_benefit_policies pol ON pol.id=pr.policy_id ORDER BY p.display_name,p.id'
        )->fetchAll(PDO::FETCH_ASSOC);
        $overrides=$this->pdo->query(
            "SELECT o.*,p.display_name personnel_name,CASE WHEN o.scope_type='item' THEN i.name WHEN o.scope_type='category' THEN c.name ELSE 'همه اقلام' END scope_label " .
            "FROM staff_benefit_overrides o JOIN personnel p ON p.id=o.personnel_id " .
            "LEFT JOIN items i ON o.scope_type='item' AND i.id=o.scope_id LEFT JOIN categories c ON o.scope_type='category' AND c.id=o.scope_id " .
            'ORDER BY o.active DESC,p.display_name,o.id DESC'
        )->fetchAll(PDO::FETCH_ASSOC);
        $scopeTargets=[
            'categories'=>$this->pdo->query('SELECT id,name,active FROM categories ORDER BY sort_order,id')->fetchAll(PDO::FETCH_ASSOC),
            'items'=>$this->pdo->query('SELECT id,name,category_id,active FROM items ORDER BY category_id,sort_order,id')->fetchAll(PDO::FETCH_ASSOC),
        ];
        return ['policies'=>$policies,'rules'=>$rules,'profiles'=>$profiles,'overrides'=>$overrides,'scope_targets'=>$scopeTargets];
    }


    private function moduleEnabled(): bool
    {
        $q=$this->pdo->prepare("SELECT setting_value FROM settings WHERE setting_key='module.staff_consumption.enabled' LIMIT 1");
        $q->execute();$v=$q->fetchColumn();
        if($v===false||$v===null)return true;
        return in_array(strtolower(trim((string)$v)),['1','true','yes','on'],true);
    }

    private function assertModuleEnabled(): void
    {
        if(!$this->moduleEnabled())throw new StaffConsumptionException('staff_consumption_disabled','مصرف پرسنل غیرفعال است؛ سوابق، حساب‌ها و گزارش‌های قبلی همچنان در دسترس‌اند.',409);
    }

    private function assertWorkspaceAccess(array $user): array
    {
        $fresh=$this->identity->findActiveById((int)($user['id']??0));
        if($fresh===null)throw new StaffConsumptionException('forbidden','حساب فعال پیدا نشد.',403);
        foreach(self::ACCESS as $cap)if($this->capabilities->has($cap,$fresh))return $fresh;
        throw new StaffConsumptionException('forbidden','دسترسی فضای مصرف پرسنل فعال نیست.',403);
    }

    private function accessMap(array $user): array
    {
        $result=[];foreach(self::ACCESS as $cap)$result[$cap]=$this->capabilities->has($cap,$user);return $result;
    }

    private function dateTime(mixed $value): string
    {
        $v=trim((string)($value??''));if($v==='')return date('Y-m-d H:i:s');
        $dt=\DateTimeImmutable::createFromFormat('!Y-m-d H:i:s',$v);
        if($dt===false||$dt->format('Y-m-d H:i:s')!==$v)throw new StaffConsumptionException('occurred_at_invalid','زمان مصرف معتبر نیست.',422);
        return $v;
    }
}
