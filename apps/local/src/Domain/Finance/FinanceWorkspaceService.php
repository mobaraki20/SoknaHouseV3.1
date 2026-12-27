<?php
declare(strict_types=1);

namespace Sokna\Local\Domain\Finance;

use PDO;
use Sokna\Local\Core\SnapshotGuard;
use Sokna\Local\Core\FinalAmountDisplayPolicy;
use Sokna\Local\Search\SearchNormalizer;
use Sokna\Local\Domain\Tax\TaxService;

final class FinanceWorkspaceService
{
    public function __construct(private readonly PDO $pdo,private readonly SnapshotGuard $guard,private readonly ?SettlementService $settlements=null) {}

    public function snapshot(): array
    {
        $errors=[];
        $open=$this->guard->capture('finance','open_accounts',[],'حساب‌های باز فعلاً در دسترس نیستند.',fn():array=>$this->openAccounts());
        $periods=$this->guard->capture('finance','periods',[],'دوره‌های مالی فعلاً در دسترس نیستند.',fn():array=>$this->periods());
        $settlements=$this->guard->capture('finance','invoice_count',null,'تعداد فاکتورها فعلاً در دسترس نیست.',fn():int=>$this->invoiceCount());
        $tax=$this->guard->capture('finance','tax',['enabled'=>false,'current_rate'=>null,'rate_history'=>[],'items'=>[]],'اطلاعات مالیات فعلاً در دسترس نیست.',fn():array=>$this->taxSnapshot());
        $subscribers=$this->guard->capture('finance','subscriber_summary',['total_count'=>0,'active_count'=>0,'receivable_total'=>0],'خلاصه حساب مشتریان فعلاً در دسترس نیست.',fn():array=>$this->subscriberSummary());
        foreach(['open_accounts'=>$open,'periods'=>$periods,'invoice_count'=>$settlements,'tax'=>$tax,'subscriber_summary'=>$subscribers] as $key=>$result){if($result['error']!==null)$errors[$key]=$result['error'];}
        return [
            'final_amount_rial'=>FinalAmountDisplayPolicy::enabled($this->pdo),
            'open_accounts'=>$open['value'],
            'periods'=>$periods['value'],
            'invoice_count'=>$settlements['value'],
            'tax'=>$tax['value'],
            'subscriber_summary'=>$subscribers['value'],
            'errors'=>$errors,
        ];
    }

    public function openAccounts(): array
    {
        $sql="SELECT s.id session_id,s.status,s.started_at,s.service_detached_at,s.service_detach_reason,s.followup_settlement_destination,s.followup_settlement_updated_at,t.id table_id,t.name table_name,
                    COALESCE(SUM(CASE WHEN o.status='accounted' THEN o.total_amount ELSE 0 END),0) accounted_subtotal,
                    COALESCE(SUM(o.status IN ('pending_approval','new')),0) pending_orders
             FROM table_sessions s JOIN cafe_tables t ON t.id=s.table_id
             LEFT JOIN orders o ON o.session_id=s.id AND o.status IN('pending_approval','new','accounted')
             WHERE s.status IN('active','pending')
             GROUP BY s.id,s.status,s.started_at,s.service_detached_at,s.service_detach_reason,s.followup_settlement_destination,s.followup_settlement_updated_at,t.id,t.name ORDER BY (s.service_detached_at IS NULL) DESC,t.name,s.id";
        $owns=!$this->pdo->inTransaction();
        if($owns){$this->pdo->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');$this->pdo->exec('START TRANSACTION WITH CONSISTENT SNAPSHOT, READ ONLY');}
        try{
            $rows=$this->pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC);
            foreach($rows as &$row){
                $row['account_remaining_total']=null;$row['account_paid_total']=null;$row['account_itemized_partial']=null;
                if(!$this->settlements||(int)$row['pending_orders']>0)continue;
                try{$a=$this->settlements->projectionAccountTx((int)$row['session_id']);$remaining=$a['remaining_total']??null;$paid=$a['paid_total']??null;
                    if((int)($a['session']['id']??0)!==(int)$row['session_id']||!is_int($remaining)||$remaining<0||$remaining>9007199254740991||!is_int($paid)||$paid<0||$paid>9007199254740991||!is_array($a['items']??null))continue;
                    $hasPaid=false;$hasUnpaid=false;foreach($a['items'] as $line){$hasPaid=$hasPaid||(int)($line['paid_quantity']??0)>0;$hasUnpaid=$hasUnpaid||(int)($line['remaining_quantity']??0)>0;}
                    $row['account_remaining_total']=$remaining;$row['account_paid_total']=$paid;$row['account_itemized_partial']=$hasPaid&&$hasUnpaid;
                }catch(SettlementStateConflict $e){/* account not safe to quote */}
            }unset($row);
            if($owns)$this->pdo->commit();return $rows;
        }catch(\Throwable $e){if($owns&&$this->pdo->inTransaction())$this->pdo->rollBack();throw $e;}
    }

    public function periods(int $limit=18,int $offset=0): array
    {
        $limit=max(1,min(60,$limit));$offset=max(0,min(2500000,$offset));
        $sql="SELECT fp.*,
                    COALESCE(sr.invoice_count,0) invoice_count,COALESCE(sr.reversal_count,0) reversal_count,
                    COALESCE(sr.sales_amount,0) sales_amount,COALESCE(sr.tax_amount,0) tax_amount,
                    COALESCE(sr.total_amount,0) total_amount,COALESCE(sr.discount_amount,0) discount_amount,
                    COALESCE(ex.expense_count,0) expense_count,COALESCE(ex.expense_reversal_count,0) expense_reversal_count,
                    COALESCE(ex.expense_net_amount,0) expense_net_amount
             FROM financial_periods fp
             LEFT JOIN (
               SELECT financial_period_id,SUM(status='completed') invoice_count,SUM(status='reversal') reversal_count,
                      SUM(CASE WHEN status='completed' THEN total-tax_amount WHEN status='reversal' THEN -(total-tax_amount) ELSE 0 END) sales_amount,
                      SUM(CASE WHEN status='completed' THEN tax_amount WHEN status='reversal' THEN -tax_amount ELSE 0 END) tax_amount,
                      SUM(CASE WHEN status='completed' THEN total WHEN status='reversal' THEN -total ELSE 0 END) total_amount,
                      SUM(CASE WHEN status='completed' THEN discount WHEN status='reversal' THEN -discount ELSE 0 END) discount_amount
               FROM settlement_records GROUP BY financial_period_id
             ) sr ON sr.financial_period_id=fp.id
             LEFT JOIN (
               SELECT financial_period_id,SUM(status='committed') expense_count,SUM(status='reversal') expense_reversal_count,
                      SUM(CASE WHEN status='committed' THEN amount WHEN status='reversal' THEN -amount ELSE 0 END) expense_net_amount
               FROM expenses GROUP BY financial_period_id
             ) ex ON ex.financial_period_id=fp.id
             ORDER BY fp.start_date DESC,fp.id DESC LIMIT {$limit} OFFSET {$offset}";
        return $this->pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC);
    }

    public function periodPage(int $page): array
    {
        $total=(int)$this->pdo->query('SELECT COUNT(*) FROM financial_periods')->fetchColumn();$limit=18;$pages=max(1,(int)ceil($total/$limit));$page=max(1,min($pages,$page));
        return ['rows'=>$this->periods($limit,($page-1)*$limit),'total'=>$total,'page'=>$page,'pages'=>$pages];
    }

    public function invoiceCount(): int
    {
        return (int)$this->pdo->query('SELECT COUNT(*) FROM settlement_records')->fetchColumn();
    }

    public function recentSettlements(int $limit=100): array
    {
        $limit=max(1,min(100,$limit));
        $sql="SELECT sr.id,sr.invoice_number,sr.destination,sr.table_name_snapshot,sr.subtotal,sr.discount,sr.tax_amount,sr.total,
                    sr.status,sr.settlement_kind,sr.tender_capture_status,sr.settled_at,sr.business_date,sr.reverses_settlement_id,
                    u.display_name actor_name
             FROM settlement_records sr LEFT JOIN users u ON u.id=sr.actor_user_id
             ORDER BY sr.id DESC LIMIT {$limit}";
        return $this->pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * Full read-only invoice archive. The dashboard reads only the document
     * count; archive search and deep links are independent.
     * All filters are parameterized; paging is bounded per request.
     * @param array<string, mixed> $filters
     */
    public function searchSettlements(array $filters=[]): array
    {
        $q=self::invoiceDigits(trim((string)($filters['q']??'')));
        if(strlen($q)>400)throw new SettlementException('invalid_invoice_search','عبارت جست‌وجو بیش از حد طولانی است.',422);
        $dest=(string)($filters['destination']??'');
        $status=(string)($filters['status']??'');
        $tender=(string)($filters['tender']??'');
        if($tender!==''&&!in_array($tender,['cash','pos','bank_transfer'],true))throw new SettlementException('invalid_invoice_filter','روش پرداخت معتبر نیست.',422);
        if($dest!==''&&!in_array($dest,['direct','subscriber','accommodation'],true))throw new SettlementException('invalid_invoice_filter','فیلتر مقصد معتبر نیست.',422);
        if($status!==''&&!in_array($status,['completed','reversal'],true))throw new SettlementException('invalid_invoice_filter','فیلتر وضعیت معتبر نیست.',422);
        $from=self::invoiceDigits(trim((string)($filters['from']??'')));
        $to=self::invoiceDigits(trim((string)($filters['to']??'')));
        foreach([$from,$to] as $date){
            if($date!==''&&(!preg_match('/^\d{4}-\d{2}-\d{2}$/D',$date)||!checkdate((int)substr($date,5,2),(int)substr($date,8,2),(int)substr($date,0,4))))
                throw new SettlementException('invalid_invoice_date','تاریخ فیلتر معتبر نیست.',422);
        }
        if($from!==''&&$to!==''&&$from>$to)throw new SettlementException('invalid_invoice_date_range','تاریخ شروع نباید بعد از پایان باشد.',422);
        $page=max(1,min(100000,(int)($filters['page']??1)));
        $limit=25;$where=[];$params=[];
        if($q!==''){
            $like='%'.str_replace(['!','%','_'],['!!','!%','!_'],$q).'%';
            $where[]="(sr.invoice_number LIKE ? ESCAPE '!' OR sr.table_name_snapshot LIKE ? ESCAPE '!' OR COALESCE(u.display_name,'') LIKE ? ESCAPE '!' OR COALESCE(sub.name,'') LIKE ? ESCAPE '!' OR COALESCE(at.guest_name_snapshot,'') LIKE ? ESCAPE '!')";
            array_push($params,$like,$like,$like,$like,$like);
        }
        if($dest!==''){$where[]='sr.destination=?';$params[]=$dest;}
        if($status!==''){$where[]='sr.status=?';$params[]=$status;}
        if($tender!==''){$where[]='EXISTS(SELECT 1 FROM settlement_tender_allocations sta WHERE sta.settlement_id=sr.id AND sta.tender_type=?)';$params[]=$tender;}
        if($from!==''){$where[]='sr.business_date>=?';$params[]=$from;}
        if($to!==''){$where[]='sr.business_date<=?';$params[]=$to;}
        $base=' FROM settlement_records sr LEFT JOIN users u ON u.id=sr.actor_user_id LEFT JOIN subscriber_ledger sl ON sl.id=sr.subscriber_ledger_entry_id LEFT JOIN subscribers sub ON sub.id=sl.subscriber_id LEFT JOIN accommodation_transfers at ON at.id=sr.accommodation_transfer_id';
        $suffix=$where?' WHERE '.implode(' AND ',$where):'';
        $count=$this->pdo->prepare('SELECT COUNT(*)'.$base.$suffix);
        $count->execute($params);$total=(int)$count->fetchColumn();
        $pages=max(1,(int)ceil($total/$limit));$page=min($page,$pages);
        $offset=($page-1)*$limit;
        $stmt=$this->pdo->prepare('SELECT sr.id,sr.invoice_number,sr.destination,sr.table_name_snapshot,sr.subtotal,sr.discount,sr.tax_amount,sr.total,sr.status,sr.settlement_kind,sr.tender_capture_status,sr.settled_at,sr.business_date,sr.reverses_settlement_id,u.display_name actor_name,sub.name subscriber_name,at.guest_name_snapshot accommodation_guest'.$base.$suffix." ORDER BY sr.id DESC LIMIT {$limit} OFFSET {$offset}");
        $stmt->execute($params);
        return ['rows'=>$stmt->fetchAll(PDO::FETCH_ASSOC),'pagination'=>['page'=>$page,'page_size'=>$limit,'total'=>$total,'pages'=>$pages]];
    }

    /** Resolve the invoice number first; numeric legacy links may use the row ID. */
    public function invoiceIdForReference(string $reference): int
    {
        $reference=self::invoiceDigits(trim($reference));
        if($reference===''||strlen($reference)>160)throw new SettlementException('invalid_invoice','شماره فاکتور معتبر نیست.',422);
        $query=$this->pdo->prepare('SELECT id FROM settlement_records WHERE invoice_number=? LIMIT 1');
        $query->execute([$reference]);$id=$query->fetchColumn();
        if($id===false&&preg_match('/^[1-9][0-9]{0,14}$/D',$reference)){
            $query=$this->pdo->prepare('SELECT id FROM settlement_records WHERE id=? LIMIT 1');
            $query->execute([(int)$reference]);$id=$query->fetchColumn();
        }
        if($id===false)throw new SettlementException('invoice_not_found','فاکتور موردنظر پیدا نشد.',404);
        return (int)$id;
    }

    private static function invoiceDigits(string $value): string
    {
        return strtr($value,['۰'=>'0','۱'=>'1','۲'=>'2','۳'=>'3','۴'=>'4','۵'=>'5','۶'=>'6','۷'=>'7','۸'=>'8','۹'=>'9',
            '٠'=>'0','١'=>'1','٢'=>'2','٣'=>'3','٤'=>'4','٥'=>'5','٦'=>'6','٧'=>'7','٨'=>'8','٩'=>'9']);
    }

    public function settlementDetail(int $settlementId): array
    {
        if($settlementId<1)throw new SettlementException('invalid_settlement','سند مالی معتبر نیست.',422);
        $stmt=$this->pdo->prepare(
            "SELECT sr.*,fp.title period_title,u.display_name actor_name,sl.subscriber_id,sub.name subscriber_name,
                    at.reservation_code,at.guest_name_snapshot accommodation_guest,at.room_name_snapshot accommodation_room,
                    original.invoice_number original_invoice_number,reversal.invoice_number reversal_invoice_number
             FROM settlement_records sr
             LEFT JOIN financial_periods fp ON fp.id=sr.financial_period_id
             LEFT JOIN users u ON u.id=sr.actor_user_id
             LEFT JOIN subscriber_ledger sl ON sl.id=sr.subscriber_ledger_entry_id
             LEFT JOIN subscribers sub ON sub.id=sl.subscriber_id
             LEFT JOIN accommodation_transfers at ON at.id=sr.accommodation_transfer_id
             LEFT JOIN settlement_records original ON original.id=COALESCE(sr.reverses_settlement_id,sr.partial_reversal_source_id)
             LEFT JOIN settlement_records reversal ON reversal.reverses_settlement_id=sr.id AND reversal.status='reversal'
             WHERE sr.id=? LIMIT 1"
        );
        $stmt->execute([$settlementId]);$record=$stmt->fetch(PDO::FETCH_ASSOC);
        if(!is_array($record))throw new SettlementException('settlement_not_found','سند مالی پیدا نشد.',404);
        $snapshot=json_decode((string)($record['invoice_snapshot_json']??''),true);
        if(!is_array($snapshot))$snapshot=[];
        $items=[];
        foreach((array)($snapshot['items']??[]) as $item){
            if(!is_array($item))continue;
            $items[]=[
                'name'=>(string)($item['name']??''),'note'=>(string)($item['note']??''),
                'quantity'=>(int)($item['quantity']??0),'unit_price'=>(int)($item['unit_price']??0),
                'line_total'=>(int)($item['line_total']??0),'line_discount'=>(int)($item['line_discount']??0),
                'tax_amount'=>(int)($item['tax_amount']??0),'line_final'=>(int)($item['line_final']??($item['line_total']??0)),
            ];
        }
        $tenderStmt=$this->pdo->prepare("SELECT tender_type type,amount FROM settlement_tender_allocations WHERE settlement_id=? ORDER BY FIELD(tender_type,'cash','pos','bank_transfer'),id");
        $tenderStmt->execute([$settlementId]);
        $tenders=array_map(static fn(array $row):array=>['type'=>(string)$row['type'],'amount'=>(int)$row['amount']],$tenderStmt->fetchAll(PDO::FETCH_ASSOC));
        unset($record['invoice_snapshot_json'],$record['request_fingerprint']);
        return ['record'=>$record,'snapshot'=>$snapshot,'items'=>$items,'tenders'=>$tenders];
    }

    public function taxSnapshot(): array
    {
        $enabled=(string)($this->pdo->query("SELECT setting_value FROM settings WHERE setting_key='module.tax.enabled' LIMIT 1")->fetchColumn()?:'0');
        $rates=$this->pdo->query(
            "SELECT r.*,u.display_name actor_name FROM tax_rate_versions r LEFT JOIN users u ON u.id=r.created_by_user_id ORDER BY r.effective_from DESC,r.id DESC LIMIT 20"
        )->fetchAll(PDO::FETCH_ASSOC);
        $current=$this->pdo->query(
            "SELECT * FROM tax_rate_versions WHERE effective_from<=NOW() ORDER BY effective_from DESC,id DESC LIMIT 1"
        )->fetch(PDO::FETCH_ASSOC);
        $items=$this->pdo->query("SELECT id,name,active,sellable_kind FROM items ORDER BY active DESC,name,id LIMIT 300")->fetchAll(PDO::FETCH_ASSOC);
        return ['enabled'=>in_array(strtolower(trim($enabled)),['1','true','yes','on'],true),'current_rate'=>$current?:null,'rate_history'=>$rates,'items'=>$items,'live_accounts_block_tax_change'=>(bool)$this->pdo->query(TaxService::LIVE_ACCOUNT_ROWS_SQL)->fetchColumn()];
    }

    /** Administrator-only endpoint: search the complete catalog, not the snapshot sample. */
    public function taxItemPage(string $query, int $page=1): array
    {
        $query=SearchNormalizer::normalize($query);
        $query=mb_substr($query,0,80,'UTF-8');
        $terms=SearchNormalizer::terms($query);$where=[];$params=[];
        foreach($terms as $term){$where[]='('.SearchNormalizer::sqlText('name').' LIKE ? OR '.SearchNormalizer::sqlText('item_code').' LIKE ?)';$like=SearchNormalizer::likeContains($term);$params[]=$like;$params[]=$like;}
        $scope=$where?' WHERE '.implode(' AND ',$where):'';
        $count=$this->pdo->prepare('SELECT COUNT(*) FROM items'.$scope);$count->execute($params);$total=(int)$count->fetchColumn();
        $size=25;$pages=max(1,(int)ceil($total/$size));$page=max(1,min($pages,$page));$offset=($page-1)*$size;
        $stmt=$this->pdo->prepare('SELECT id,name,item_code,active FROM items'.$scope." ORDER BY active DESC,name,id LIMIT {$size} OFFSET {$offset}");$stmt->execute($params);
        return ['items'=>$stmt->fetchAll(PDO::FETCH_ASSOC),'total'=>$total,'page'=>$page,'pages'=>$pages];
    }

    public function taxItemPolicy(int $itemId,int $page=1): array
    {
        $stmt=$this->pdo->prepare('SELECT id,name,item_code,active FROM items WHERE id=?');$stmt->execute([$itemId]);$item=$stmt->fetch(PDO::FETCH_ASSOC);
        if(!$item)return ['item'=>null,'current'=>null,'history'=>[],'total'=>0,'page'=>1,'pages'=>1];
        $now=(string)$this->pdo->query('SELECT NOW()')->fetchColumn();
        $current=$this->pdo->prepare('SELECT id,policy,custom_rate_bps,effective_from FROM tax_item_policy_versions WHERE item_id=? AND effective_from<=? ORDER BY effective_from DESC,id DESC LIMIT 1');$current->execute([$itemId,$now]);
        $count=$this->pdo->prepare('SELECT COUNT(*) FROM tax_item_policy_versions WHERE item_id=?');$count->execute([$itemId]);$total=(int)$count->fetchColumn();$size=20;$pages=max(1,(int)ceil($total/$size));$page=max(1,min($pages,$page));$offset=($page-1)*$size;
        $history=$this->pdo->prepare("SELECT p.id,p.policy,p.custom_rate_bps,p.effective_from,u.display_name actor_name FROM tax_item_policy_versions p LEFT JOIN users u ON u.id=p.created_by_user_id WHERE p.item_id=? ORDER BY p.effective_from DESC,p.id DESC LIMIT {$size} OFFSET {$offset}");$history->execute([$itemId]);
        return ['item'=>$item,'current'=>$current->fetch(PDO::FETCH_ASSOC)?:null,'history'=>$history->fetchAll(PDO::FETCH_ASSOC),'total'=>$total,'page'=>$page,'pages'=>$pages,'as_of'=>$now];
    }

    public function subscriberSummary(): array
    {
        $sql="SELECT SUM(s.archived_at IS NULL) total_count,SUM(s.active=1 AND s.archived_at IS NULL) active_count,SUM(s.archived_at IS NOT NULL) archived_count,
                    COALESCE(SUM(CASE WHEN s.archived_at IS NULL THEN GREATEST(COALESCE((SELECT l.balance_after FROM subscriber_ledger l WHERE l.subscriber_id=s.id ORDER BY l.id DESC LIMIT 1),0),0) ELSE 0 END),0) receivable_total
             FROM subscribers s";
        $row=$this->pdo->query($sql)->fetch(PDO::FETCH_ASSOC)?:[];
        return ['total_count'=>(int)($row['total_count']??0),'active_count'=>(int)($row['active_count']??0),'archived_count'=>(int)($row['archived_count']??0),'receivable_total'=>(int)($row['receivable_total']??0)];
    }

    public function subscriberDirectory(string $query='',string $status='all',bool $debtOnly=false,int $limit=50): array
    {
        return $this->subscriberDirectoryPage($query,$status,$debtOnly,$limit,0)['rows'];
    }

    public function subscriberDirectoryPage(string $query='',string $status='all',bool $debtOnly=false,int $limit=50,int $offset=0): array
    {
        $limit=max(1,min(100,$limit));$offset=max(0,$offset);$query=trim($query);
        if(!in_array($status,['all','active','inactive','archived'],true))$status='all';
        $where=[];$params=[];
        if($status==='archived')$where[]='s.archived_at IS NOT NULL';else{$where[]='s.archived_at IS NULL';if($status==='active')$where[]='s.active=1';elseif($status==='inactive')$where[]='s.active=0';}
        if($debtOnly)$where[]="COALESCE((SELECT l2.balance_after FROM subscriber_ledger l2 WHERE l2.subscriber_id=s.id ORDER BY l2.id DESC LIMIT 1),0)>0";
        if($query!==''){
            $query=strtr($query,['ي'=>'ی','ك'=>'ک']);
            $digits=strtr($query,['۰'=>'0','۱'=>'1','۲'=>'2','۳'=>'3','۴'=>'4','۵'=>'5','۶'=>'6','۷'=>'7','۸'=>'8','۹'=>'9','٠'=>'0','١'=>'1','٢'=>'2','٣'=>'3','٤'=>'4','٥'=>'5','٦'=>'6','٧'=>'7','٨'=>'8','٩'=>'9']);
            $normalized=preg_replace('/[^0-9]+/','',$digits)??'';
            $nameExpr="REPLACE(REPLACE(s.name,'ي','ی'),'ك','ک')";
            $pattern=static fn(string $v): string=>'%'.strtr($v,['!'=>'!!','%'=>'!%','_'=>'!_']).'%';
            $parts=[$nameExpr." LIKE ? ESCAPE '!'","s.mobile LIKE ? ESCAPE '!'"];
            $params[]=$pattern($query);$params[]=$pattern($digits);
            if($normalized!==''&&preg_match('/^[0-9+()\s.\-]+$/u',$digits)){ $parts[]="s.mobile_normalized LIKE ? ESCAPE '!'";$params[]=$pattern($normalized); }
            $where[]='('.implode(' OR ',$parts).')';
        }
        $scope=" FROM subscribers s".($where?' WHERE '.implode(' AND ',$where):'');
        $count=$this->pdo->prepare('SELECT COUNT(*)'.$scope);$count->execute($params);$total=(int)$count->fetchColumn();
        $offset=min($offset,max(0,intdiv(max(0,$total-1),$limit)*$limit));
        $sql="SELECT s.*,COALESCE((SELECT l.balance_after FROM subscriber_ledger l WHERE l.subscriber_id=s.id ORDER BY l.id DESC LIMIT 1),0) balance,
                    (SELECT MAX(l3.created_at) FROM subscriber_ledger l3 WHERE l3.subscriber_id=s.id) last_activity".$scope." ORDER BY balance DESC,s.active DESC,s.name,s.id LIMIT {$limit} OFFSET {$offset}";
        $stmt=$this->pdo->prepare($sql);$stmt->execute($params);$rows=$stmt->fetchAll(PDO::FETCH_ASSOC);return ['rows'=>$rows,'pagination'=>['total'=>$total,'offset'=>$offset,'limit'=>$limit,'has_more'=>$offset+count($rows)<$total]];
    }

    public function subscriberDetail(int $subscriberId,int $ledgerLimit=80,array $invoiceFilters=[]): array
    {
        if($subscriberId<1)throw new SettlementException('invalid_subscriber','مشتری معتبر نیست.',422);
        $st=$this->pdo->prepare("SELECT s.*,COALESCE((SELECT l.balance_after FROM subscriber_ledger l WHERE l.subscriber_id=s.id ORDER BY l.id DESC LIMIT 1),0) balance,(SELECT MAX(l2.created_at) FROM subscriber_ledger l2 WHERE l2.subscriber_id=s.id) last_activity FROM subscribers s WHERE s.id=?");
        $st->execute([$subscriberId]);$subscriber=$st->fetch(PDO::FETCH_ASSOC);
        if(!is_array($subscriber))throw new SettlementException('subscriber_not_found','مشتری پیدا نشد.',404);
        if(!empty($invoiceFilters['timeline']))return $this->subscriberTimeline($subscriber,$ledgerLimit,$invoiceFilters);
        $ledgerLimit=max(1,min(200,$ledgerLimit));
        $stats=$this->pdo->prepare("SELECT COUNT(*) total,MAX(CASE WHEN entry_type='invoice' THEN created_at ELSE NULL END) last_invoice_at FROM subscriber_ledger WHERE subscriber_id=?");$stats->execute([$subscriberId]);$summary=$stats->fetch(PDO::FETCH_ASSOC);$total=(int)$summary['total'];$ledgerOffset=max(0,min((int)($invoiceFilters['ledger_offset']??0),intdiv(max(0,$total-1),$ledgerLimit)*$ledgerLimit));
        $lg=$this->pdo->prepare("SELECT l.*,u.display_name actor_name,fp.title period_title,EXISTS(SELECT 1 FROM subscriber_ledger rev WHERE rev.related_entry_id=l.id AND rev.entry_type='payment_reversal') reversed FROM subscriber_ledger l LEFT JOIN users u ON u.id=l.actor_user_id LEFT JOIN financial_periods fp ON fp.id=l.financial_period_id WHERE l.subscriber_id=? ORDER BY l.id DESC LIMIT {$ledgerLimit} OFFSET {$ledgerOffset}");
        $lg->execute([$subscriberId]);
        $invoices=$this->subscriberInvoices($subscriberId,$invoiceFilters);
        return ['subscriber'=>$subscriber,'ledger'=>$lg->fetchAll(PDO::FETCH_ASSOC),'last_invoice_at'=>$summary['last_invoice_at'],'ledger_pagination'=>['total'=>$total,'offset'=>$ledgerOffset,'limit'=>$ledgerLimit,'has_more'=>$ledgerOffset+$ledgerLimit<$total],
            'invoices'=>$invoices['rows'],'invoice_pagination'=>$invoices['pagination']];
    }

    /** Single ledger page with its own invoice documents, not independently paginated. */
    private function subscriberTimeline(array $subscriber,int $limit,array $filter): array
    {
        $subscriberId=(int)$subscriber['id'];$limit=max(1,min(50,$limit));
        $type=(string)($filter['ledger_type']??'all');
        if(!in_array($type,['all','invoice','payment','invoice_reversal','payment_reversal'],true))throw new SettlementException('invalid_ledger_type','نوع سند معتبر نیست.',422);
        [$invoiceWhere,$invoiceParams]=$this->subscriberInvoiceFilter($filter);
        $where=['l.subscriber_id=?'];$params=[$subscriberId];
        if($type!=='all'){$where[]='l.entry_type=?';$params[]=$type;}
        // Number and business-day filters intentionally select linked invoice entries only.
        if($invoiceWhere!==[]){$where[]='EXISTS(SELECT 1 FROM settlement_records r WHERE r.subscriber_ledger_entry_id=l.id AND '.implode(' AND ',$invoiceWhere).')';$params=array_merge($params,$invoiceParams);}
        $scope=' FROM subscriber_ledger l WHERE '.implode(' AND ',$where);
        $count=$this->pdo->prepare('SELECT COUNT(*)'.$scope);$count->execute($params);$total=(int)$count->fetchColumn();
        $stats=$this->pdo->prepare("SELECT COUNT(*) total,MAX(CASE WHEN entry_type='invoice' THEN created_at ELSE NULL END) last_invoice_at FROM subscriber_ledger WHERE subscriber_id=?");$stats->execute([$subscriberId]);$summary=$stats->fetch(PDO::FETCH_ASSOC);
        $offset=max(0,min((int)($filter['ledger_offset']??0),intdiv(max(0,$total-1),$limit)*$limit));
        $q=$this->pdo->prepare("SELECT l.*,u.display_name actor_name,fp.title period_title,EXISTS(SELECT 1 FROM subscriber_ledger rev WHERE rev.related_entry_id=l.id AND rev.entry_type='payment_reversal') reversed FROM subscriber_ledger l LEFT JOIN users u ON u.id=l.actor_user_id LEFT JOIN financial_periods fp ON fp.id=l.financial_period_id WHERE ".implode(' AND ',$where)." ORDER BY l.id DESC LIMIT {$limit} OFFSET {$offset}");
        $q->execute($params);$ledger=$q->fetchAll(PDO::FETCH_ASSOC)?:[];
        $ids=array_map(static fn(array $r):int=>(int)$r['id'],$ledger);
        $invoices=[];
        if($ids!==[]){
            // Return ALL documents linked to the selected ledger page, even if a filter
            // matched only one of them. The canonical ledger amount never changes with a filter.
            $ph=implode(',',array_fill(0,count($ids),'?'));
            $q=$this->pdo->prepare('SELECT r.id,r.subscriber_ledger_entry_id,r.invoice_number,r.status,r.reverses_settlement_id,r.subtotal,r.discount,r.tax_amount,r.total,r.business_date,r.created_at FROM settlement_records r JOIN subscriber_ledger l ON l.id=r.subscriber_ledger_entry_id WHERE l.subscriber_id=? AND l.id IN ('.$ph.') ORDER BY r.id DESC');
            $q->execute(array_merge([$subscriberId],$ids));$invoices=$this->attachSubscriberInvoiceLines($q->fetchAll(PDO::FETCH_ASSOC)?:[]);
        }
        return ['subscriber'=>$subscriber,'ledger'=>$ledger,'last_invoice_at'=>$summary['last_invoice_at'],'ledger_total'=>(int)$summary['total'],'ledger_pagination'=>['total'=>$total,'offset'=>$offset,'limit'=>$limit,'has_more'=>$offset+count($ledger)<$total],'invoices'=>$invoices,'timeline'=>true];
    }

    /** Validated invoice filter for the unified timeline. */
    private function subscriberInvoiceFilter(array $filter): array
    {
        $query=trim((string)($filter['invoice_q']??''));
        $query=strtr($query,['۰'=>'0','۱'=>'1','۲'=>'2','۳'=>'3','۴'=>'4','۵'=>'5','۶'=>'6','۷'=>'7','۸'=>'8','۹'=>'9','٠'=>'0','١'=>'1','٢'=>'2','٣'=>'3','٤'=>'4','٥'=>'5','٦'=>'6','٧'=>'7','٨'=>'8','٩'=>'9']);
        if($query!==''&&!preg_match('/^[A-Za-z0-9._\/\-]{1,60}$/D',$query))throw new SettlementException('invalid_invoice_query','شماره فاکتور معتبر نیست.',422);
        $from=trim((string)($filter['from']??''));$to=trim((string)($filter['to']??''));
        foreach([$from,$to] as $date){
            if($date==='')continue;
            if(preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D',$date,$m)!==1||!checkdate((int)$m[2],(int)$m[3],(int)$m[1]))throw new SettlementException('invalid_invoice_date','بازه تاریخ فاکتورها معتبر نیست.',422);
        }
        if($from!==''&&$to!==''&&$from>$to)throw new SettlementException('invalid_invoice_range','تاریخ شروع نباید پس از پایان باشد.',422);
        $where=[];$params=[];
        if($query!==''){$where[]="r.invoice_number LIKE ? ESCAPE '!'";$params[]='%'.str_replace(['!','%','_'],['!!','!%','!_'],$query).'%';}
        if($from!==''){$where[]='r.business_date>=?';$params[]=$from;}
        if($to!==''){$where[]='r.business_date<=?';$params[]=$to;}
        return [$where,$params];
    }

    /**
     * Read-only, subscriber-scoped invoice lookup. The same finalized settlement
     * records/lines already used by Public's subscriber read projection own the data.
     * No snapshots or financial documents are mutated or recomputed here.
     */
    private function subscriberInvoices(int $subscriberId,array $filter): array
    {
        $query=trim((string)($filter['invoice_q']??''));
        // Invoice IDs may be typed with Persian or Arabic numerals.
        $query=strtr($query,['۰'=>'0','۱'=>'1','۲'=>'2','۳'=>'3','۴'=>'4','۵'=>'5','۶'=>'6','۷'=>'7','۸'=>'8','۹'=>'9','٠'=>'0','١'=>'1','٢'=>'2','٣'=>'3','٤'=>'4','٥'=>'5','٦'=>'6','٧'=>'7','٨'=>'8','٩'=>'9']);
        $query=substr((string)(preg_replace('/[^A-Za-z0-9._\/\-]/','',$query)??''),0,60);
        $from=trim((string)($filter['from']??''));$to=trim((string)($filter['to']??''));
        foreach([$from,$to] as $date){
            if($date==='')continue;
            if(preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D',$date,$m)!==1||!checkdate((int)$m[2],(int)$m[3],(int)$m[1]))
                throw new SettlementException('invalid_invoice_date','بازه تاریخ فاکتورها معتبر نیست.',422);
        }
        if($from!==''&&$to!==''&&$from>$to)throw new SettlementException('invalid_invoice_range','تاریخ شروع نباید پس از پایان باشد.',422);
        $limit=30;$offset=max(0,min(30000,(int)($filter['offset']??0)));
        // Match the business day used by sales reports, not the civil date when the receipt was created.
        $where=['l.subscriber_id=?'];$params=[$subscriberId];
        if($query!==''){$where[]="r.invoice_number LIKE ? ESCAPE '!'";$params[]='%'.str_replace(['!','%','_'],['!!','!%','!_'],$query).'%';}
        if($from!==''){$where[]='r.business_date>=?';$params[]=$from;}
        if($to!==''){$where[]='r.business_date<=?';$params[]=$to;}
        $scope=' FROM settlement_records r JOIN subscriber_ledger l ON l.id=r.subscriber_ledger_entry_id WHERE '.implode(' AND ',$where);
        $count=$this->pdo->prepare('SELECT COUNT(*)'.$scope);$count->execute($params);$total=(int)$count->fetchColumn();
        $q=$this->pdo->prepare('SELECT r.id,r.invoice_number,r.status,r.reverses_settlement_id,r.subtotal,r.discount,r.tax_amount,r.total,r.business_date,r.created_at'
            .$scope.' ORDER BY r.id DESC LIMIT '.$limit.' OFFSET '.$offset);
        $q->execute($params);$rows=$q->fetchAll(PDO::FETCH_ASSOC)?:[];
        $rows=$this->attachSubscriberInvoiceLines($rows);
        return ['rows'=>$rows,'pagination'=>['offset'=>$offset,'limit'=>$limit,'total'=>$total,'has_more'=>$offset+count($rows)<$total]];
    }

    private function attachSubscriberInvoiceLines(array $rows): array
    {
        $ids=array_values(array_filter(array_map(static fn(array $r):int=>(int)$r['id'],$rows),static fn(int $id):bool=>$id>0));
        $lines=[];
        if($ids!==[]){
            $ph=implode(',',array_fill(0,count($ids),'?'));
            $items=$this->pdo->prepare('SELECT settlement_id,item_name_snapshot,unit_price_snapshot,quantity,discount_amount,tax_amount,final_amount FROM settlement_record_lines WHERE settlement_id IN ('.$ph.') ORDER BY settlement_id,id');
            $items->execute($ids);
            foreach($items->fetchAll(PDO::FETCH_ASSOC)?:[] as $line)$lines[(int)$line['settlement_id']][]=$line;
        }
        foreach($rows as &$row)$row['lines']=$lines[(int)$row['id']]??[];
        unset($row);
        return $rows;
    }

}
