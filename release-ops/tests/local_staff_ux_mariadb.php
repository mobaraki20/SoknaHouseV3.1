<?php
declare(strict_types=1);
// Component regression against a disposable MariaDB schema. Not full setup,
// migration, package or operational acceptance. All data is synthetic.
if(getenv('GITHUB_ACTIONS')!=='true'||getenv('RUNNER_OS')!=='Linux'||getenv('SOKNA_FINANCE_FIXTURE')!=='YES')throw new RuntimeException('Disposable CI only');
require dirname(__DIR__,2).'/apps/local/bootstrap.php';
use Sokna\Local\Core\{Capabilities,PdoIdentityRepository,Observability};
use Sokna\Local\Domain\StaffConsumption\{PersonnelRepository,StaffConsumptionWorkspaceService,StaffConsumptionFoundationService,StaffBenefitCalculationService,StaffConsumptionException,StaffAccountRepository,StaffAccountService};
use Sokna\Local\Domain\Orders\OrderCatalogService;
use Sokna\Local\Domain\Finance\FinancialPeriodIdentityService;
function check(bool $ok,string $label):void{if(!$ok)throw new RuntimeException('FAIL '.$label);echo 'PASS '.$label.PHP_EOL;}
function reject(callable $fn,string $code,int $status):void{try{$fn();}catch(StaffConsumptionException $e){check($e->errorCode===$code&&$e->httpStatus===$status,'rejected '.$code);return;}throw new RuntimeException('Expected '.$code);}
function blank(string $type):object{return (new ReflectionClass($type))->newInstanceWithoutConstructor();}
function countRows(PDO $p,string $table):int{return (int)$p->query('SELECT COUNT(*) FROM '.$table)->fetchColumn();}
function digest(PDO $p,string $table):string{return hash('sha256',json_encode($p->query('SELECT * FROM '.$table.' ORDER BY id')->fetchAll(PDO::FETCH_ASSOC),JSON_THROW_ON_ERROR));}
$dsn='mysql:host=127.0.0.1;port=3306;charset=utf8mb4';
$opts=[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_EMULATE_PREPARES=>false];
$admin=new PDO($dsn,'root','fixture-db-only',$opts);
check(str_contains((string)$admin->query('SELECT VERSION()')->fetchColumn(),'11.4.12'),'MariaDB 11.4.12 native PDO prepares');
$db='sokna_staff_ux_fixture_'.bin2hex(random_bytes(6));
$admin->exec('CREATE DATABASE '.$db.' CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
try{
 $p=new PDO($dsn.';dbname='.$db,'root','fixture-db-only',$opts);
 // Exact column names and compatible types from the current product query;
 // deliberately only the tables used by these component operations.
 $ddl=[
 'CREATE TABLE users(id INT UNSIGNED PRIMARY KEY,username VARCHAR(80),display_name VARCHAR(120),role VARCHAR(20),active TINYINT NOT NULL) ENGINE=InnoDB',
 'CREATE TABLE user_capabilities(user_id INT UNSIGNED,capability VARCHAR(80),enabled TINYINT NOT NULL,PRIMARY KEY(user_id,capability)) ENGINE=InnoDB',
 'CREATE TABLE personnel(id INT UNSIGNED PRIMARY KEY,display_name VARCHAR(120),linked_user_id INT UNSIGNED,personnel_code VARCHAR(40),job_title VARCHAR(120),active TINYINT,notes VARCHAR(500),archived_at DATETIME NULL) ENGINE=InnoDB',
 'CREATE TABLE orders(id BIGINT UNSIGNED PRIMARY KEY,status VARCHAR(24),order_context VARCHAR(40),accounting_origin VARCHAR(24),table_id INT NULL,session_id BIGINT NULL) ENGINE=InnoDB',
 'CREATE TABLE staff_consumptions(id BIGINT UNSIGNED PRIMARY KEY,public_code VARCHAR(32) NOT NULL UNIQUE,order_id BIGINT UNSIGNED NOT NULL UNIQUE,consumer_personnel_id INT UNSIGNED NOT NULL,recorded_by_user_id INT UNSIGNED NOT NULL,consumer_name_snapshot VARCHAR(160) NOT NULL,menu_value_amount BIGINT UNSIGNED NOT NULL,benefit_amount BIGINT UNSIGNED NOT NULL,discount_amount BIGINT UNSIGNED NOT NULL,payable_amount BIGINT UNSIGNED NOT NULL,known_cost_amount BIGINT UNSIGNED NOT NULL,business_date DATE NOT NULL,business_shift_key VARCHAR(40) NOT NULL,created_at TIMESTAMP NOT NULL,status VARCHAR(20) NOT NULL,INDEX(consumer_personnel_id,business_date,status,id)) ENGINE=InnoDB',
 'CREATE TABLE staff_consumption_lines(id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,consumption_id BIGINT UNSIGNED,item_name_snapshot VARCHAR(160),quantity INT,INDEX(consumption_id)) ENGINE=InnoDB',
 'CREATE TABLE staff_consumption_corrections(id BIGINT UNSIGNED PRIMARY KEY,consumption_id BIGINT UNSIGNED,disposition VARCHAR(30),corrected_payable_amount BIGINT,INDEX(consumption_id)) ENGINE=InnoDB',
 'CREATE TABLE order_preparation_claims(id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,order_id BIGINT UNSIGNED) ENGINE=InnoDB',
 'CREATE TABLE print_jobs(id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,entity_id VARCHAR(80),entity_type VARCHAR(40),job_type VARCHAR(40),status VARCHAR(40)) ENGINE=InnoDB',
 'CREATE TABLE order_items(id BIGINT UNSIGNED PRIMARY KEY,order_id BIGINT UNSIGNED) ENGINE=InnoDB',
 'CREATE TABLE settlement_record_lines(id BIGINT UNSIGNED PRIMARY KEY,order_id BIGINT UNSIGNED,order_item_id BIGINT UNSIGNED) ENGINE=InnoDB',
 'CREATE TABLE financial_periods(id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,title VARCHAR(120),start_date DATE,end_date DATE,status VARCHAR(20),opened_by_user_id INT UNSIGNED) ENGINE=InnoDB',
 'CREATE TABLE staff_account_ledger(id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,personnel_id INT UNSIGNED NOT NULL,financial_period_id INT UNSIGNED NOT NULL,consumption_id BIGINT UNSIGNED NULL,entry_type VARCHAR(24) NOT NULL,amount_delta BIGINT NOT NULL,balance_after BIGINT NOT NULL,related_entry_id BIGINT UNSIGNED NULL UNIQUE,payment_method VARCHAR(32) NULL,reference VARCHAR(120) NULL,reason VARCHAR(500) NULL,actor_user_id INT UNSIGNED NOT NULL,idempotency_key VARCHAR(190) NOT NULL UNIQUE,occurred_at DATETIME NOT NULL,INDEX(personnel_id,id)) ENGINE=InnoDB',
 'CREATE TABLE audit_log(id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,actor_user_id INT UNSIGNED,actor_display_name_snapshot VARCHAR(160),action VARCHAR(100),entity_type VARCHAR(80),entity_id VARCHAR(80),details_json JSON) ENGINE=InnoDB'
 ];foreach($ddl as $sql)$p->exec($sql);
 $u=$p->prepare('INSERT INTO users VALUES(?,?,?,?,?)');foreach([[1,'self','کارمند آزمایشی','staff',1],[2,'report','رضا‌  نوري','staff',1],[3,'other','کارمند دوم','staff',1],[4,'account','مدیر حساب آزمایشی','staff',1],[5,'inactive','غیرفعال','admin',0],[6,'proxy','ثبت کننده','staff',1]] as $v)$u->execute($v);
 $cap=$p->prepare('INSERT INTO user_capabilities VALUES(?,?,1)');foreach([[1,'staff_consumption_self'],[2,'staff_consumption_reports'],[3,'staff_consumption_self'],[4,'staff_account_manage'],[6,'staff_consumption_proxy']] as $v)$cap->execute($v);
 $p->exec("INSERT INTO personnel(id,display_name,linked_user_id,active) VALUES(11,'کارمند آزمایشی',1,1),(12,'کارمند دوم',3,1)");
 $p->exec("INSERT INTO financial_periods(id,title,start_date,end_date,status,opened_by_user_id) VALUES(1,'Synthetic period','2026-01-01','2026-12-31','open',4)");
 $o=$p->prepare("INSERT INTO orders VALUES(?,'accounted','staff_consumption','regular',NULL,NULL)");
 $s=$p->prepare("INSERT INTO staff_consumptions VALUES(?,?,?,?,?, ?,100000,10000,5000,85000,30000,?,'day',?,?)");
 $line=$p->prepare('INSERT INTO staff_consumption_lines(consumption_id,item_name_snapshot,quantity) VALUES(?,?,?)');
 $p->beginTransaction();
 for($i=1;$i<=2001;$i++){
   $code='FILL-'.$i;$person=11;$name='نمونه عمومی';$day='2026-12-25';$status='posted';
   if($i===1999){$code='SC-۰۰۱%_!';$name='علي‌  كاظمي';$day='2026-12-27';}
   if($i===2000){$code='SC-001XYZ!';$day='2026-12-26';$status='reversed';}
   if($i===2001){$code='SC-002';$person=12;$day='2026-12-27';}
   $o->execute([$i]);$s->execute([$i,$code,$i,$person,2,$name,$day,$day.' 12:00:00',$status]);
 }
 $line->execute([1999,'كيك‌  ۰۰۱',1]);$line->execute([1999,'كيك‌  ۰۰۱',2]);
 $p->exec("INSERT INTO staff_consumption_corrections VALUES(1,1999,'corrected',80000)");
 $p->commit();
 $identity=new PdoIdentityRepository($p);$caps=new Capabilities($identity);$personnel=new PersonnelRepository($p);
 $ws=new StaffConsumptionWorkspaceService($p,$identity,$caps,$personnel,blank(StaffConsumptionFoundationService::class),blank(OrderCatalogService::class),blank(StaffBenefitCalculationService::class),new Observability(sys_get_temp_dir().'/'.$db));
 $u=static fn(int $id):array=>['id'=>$id,'role'=>'admin']; // intentionally untrusted role claim
 $before=digest($p,'staff_consumptions');$beforeLines=digest($p,'staff_consumption_lines');
 $all=$ws->history(null,$u(2),30,999999);
 check($all['pagination']['total']===2001&&$all['pagination']['offset']===1980&&count($all['rows'])===21&&!$all['pagination']['has_more'],'2001 real rows and clamp last page');
 $self=$ws->history(null,$u(1),30);check($self['pagination']['total']===2000&&array_reduce($self['rows'],static fn($ok,$r)=>$ok&&(int)$r['consumer_personnel_id']===11,true),'self scope actual DB identity');
 $first=$ws->history(null,$u(2),30);check((int)$first['rows'][0]['id']===2001&&(int)$first['rows'][1]['id']===1999&&$first['pagination']['has_more'],'date and ID ordering');
 $literal=$ws->history(null,$u(2),30,0,'SC-۰۰۱%_!');check($literal['pagination']['total']===1&&$literal['rows'][0]['public_code']==='SC-۰۰۱%_!','literal LIKE escape and leading zero');
 $name=$ws->history(null,$u(2),30,0,'علی کاظمی');check($name['pagination']['total']===1&&$name['rows'][0]['consumer_name_snapshot']==='علي‌  كاظمي','Arabic letters and ZWNJ normalize without changing snapshot');
 $items=$ws->history(null,$u(2),30,0,'کیک 001');check($items['pagination']['total']===1&&count($items['rows'])===1&&str_contains($items['rows'][0]['items_summary'],'كيك‌  ۰۰۱'),'item EXISTS no duplicate count or snapshot rewrite');
 $rec=$ws->history(null,$u(2),30,0,'رضا نوری');check($rec['pagination']['total']===2001,'recorder name normalization');
 $status=$ws->history(11,$u(2),30,0,'','corrected','2026-12-27','2026-12-27');
 if($status['pagination']['total']!==1||($status['rows'][0]['void_precheck']??null)!=='corrected'){
   echo 'fixture diagnostic '.json_encode($status,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR).PHP_EOL;
   foreach(glob(sys_get_temp_dir().'/'.$db.'/logs/*.jsonl')?:[] as $log)echo file_get_contents($log);
   // Re-execute the exact product query in this disposable schema only, to
   // distinguish missing fixture columns from a genuine SQL engine defect.
   $diag="SELECT sc.id,EXISTS(SELECT 1 FROM orders o WHERE o.id=sc.order_id AND o.status='accounted' AND o.order_context='staff_consumption' AND COALESCE(o.accounting_origin,'regular')<>'late_served' AND COALESCE(o.table_id,0)=0 AND COALESCE(o.session_id,0)=0) valid_order,EXISTS(SELECT 1 FROM order_preparation_claims pc WHERE pc.order_id=sc.order_id) preparation_claimed,EXISTS(SELECT 1 FROM print_jobs pj WHERE pj.entity_id=(CAST(sc.order_id AS CHAR CHARACTER SET utf8mb4) COLLATE utf8mb4_unicode_ci) AND pj.entity_type IN ('order','order_reprint') AND pj.job_type IN ('preparation','preparation_reprint') AND pj.status NOT IN ('pending','blocked','cancelled')) preparation_uncertain,EXISTS(SELECT 1 FROM settlement_record_lines sl LEFT JOIN order_items oi ON oi.id=sl.order_item_id WHERE sl.order_id=sc.order_id OR oi.order_id=sc.order_id) external_settlement FROM staff_consumptions sc WHERE sc.id IN (?)";
   try{$q=$p->prepare($diag);$q->execute([1999]);echo 'eligibility SQL '.json_encode($q->fetchAll(PDO::FETCH_ASSOC),JSON_THROW_ON_ERROR).PHP_EOL;}catch(PDOException $e){echo 'eligibility SQL failure '.$e->getMessage().PHP_EOL;}
 }
 check($status['pagination']['total']===1&&($status['rows'][0]['void_precheck']??null)==='corrected','correction and date filters with genuine eligibility');
 $rev=$ws->history(11,$u(2),30,0,'','reversed');check($rev['pagination']['total']===1&&(int)$rev['rows'][0]['id']===2000,'reversed filter');
 reject(fn()=>$ws->history(12,$u(1)),'forbidden',403);reject(fn()=>$ws->history(null,$u(5)),'forbidden',403);reject(fn()=>$ws->history(null,$u(6)),'forbidden',403);reject(fn()=>$ws->history(null,$u(2),30,0,'','all','2026-02-30'),'invalid_history_date',422);
 check(digest($p,'staff_consumptions')===$before&&digest($p,'staff_consumption_lines')===$beforeLines,'read-only history preserves original records');
 $p->exec("INSERT INTO print_jobs(entity_id,entity_type,job_type,status) VALUES('2001','order','preparation','pending'),('2001x','order','preparation','submitted')");
 $normal=$ws->history(null,$u(2),30,0,'SC-002');check($normal['rows'][0]['void_precheck']==='review_required'&&$normal['rows'][0]['preparation_state']==='no_dispatch_evidence','pending and unrelated print job do not block correct review');
 $p->exec("UPDATE print_jobs SET status='submitted' WHERE entity_id='2001'");
 $printed=$ws->history(null,$u(2),30,0,'SC-002');check($printed['rows'][0]['void_precheck']==='preparation_uncertain'&&$printed['rows'][0]['preparation_state']==='uncertain','submitted print evidence remains fail-closed');
 $p->exec("SET collation_connection='utf8mb4_unicode_ci'");
 $same=$ws->history(null,$u(2),30,0,'SC-002');check($same['rows'][0]['void_precheck']==='preparation_uncertain','same-collation connection also preserves the print safety check');
 $p->exec('DROP TABLE print_jobs');$isolated=$ws->history(null,$u(2),30,0,'SC-۰۰۱%_!');check($isolated['pagination']['total']===1&&$isolated['rows'][0]['void_precheck']==='eligibility_unavailable','real SQL eligibility failure preserves history and fails closed');
 // Actual service ledger mutations and audit on this disposable DB only.
 $acct=new StaffAccountService($p,$identity,$caps,new StaffAccountRepository($p),new FinancialPeriodIdentityService($p));
 $p->exec("INSERT INTO staff_account_ledger(personnel_id,financial_period_id,consumption_id,entry_type,amount_delta,balance_after,actor_user_id,idempotency_key,occurred_at) VALUES(11,1,1999,'charge',85000,85000,4,'fixture-charge','2026-12-27 12:00:00')");
 $pay=['personnel_id'=>11,'amount'=>25000,'payment_method'=>'cash','request_id'=>'fixture-pay-01','occurred_at'=>'2026-12-27 12:01:00'];
 reject(fn()=>$acct->payment($pay,$u(1)),'forbidden',403);check(!$p->inTransaction()&&countRows($p,'staff_account_ledger')===1&&countRows($p,'audit_log')===0,'unauthorized payment rollback');
 $a=$acct->payment($pay,$u(4));check($a['balance_after']===60000&&$a['amount_delta']===-25000,'real payment and balance');
 $again=$acct->payment($pay,$u(4));check($again['idempotent']&&countRows($p,'staff_account_ledger')===2&&countRows($p,'audit_log')===1,'payment replay no double debit');
 $waiver=['personnel_id'=>11,'amount'=>10000,'reason'=>'Synthetic waiver','request_id'=>'fixture-waiver-01','occurred_at'=>'2026-12-27 12:02:00'];$b=$acct->waiver($waiver,$u(4));check($b['balance_after']===50000,'real waiver and balance');
 $bad=$pay;$bad['request_id']='fixture-overpay-01';$bad['amount']=50001;reject(fn()=>$acct->payment($bad,$u(4)),'staff_account_balance_underflow',409);check(countRows($p,'staff_account_ledger')===3&&countRows($p,'audit_log')===2,'overpayment rollback preserves records');
 $r=$acct->reverse(['entry_id'=>$a['id'],'reason'=>'Synthetic reversal','request_id'=>'fixture-reverse-01','occurred_at'=>'2026-12-27 12:03:00'],$u(4));check($r['entry_type']==='payment_reversal'&&$r['balance_after']===75000,'real reversal and signed amount');
 $page=$acct->account(11,$u(4),2,999);check($page['balance']===75000&&$page['page']['total']===4&&$page['page']['offset']===2&&count($page['history'])===2,'real ledger last page and balance');
 reject(fn()=>$acct->account(11,$u(2)),'forbidden',403);check(countRows($p,'audit_log')===3&&digest($p,'staff_consumptions')===$before&&digest($p,'staff_consumption_lines')===$beforeLines,'only intended ledger and audit rows changed');
 echo "PASS targeted component MariaDB regression; full migration/API/installation/field acceptance NOT_RUN\n";
}finally{$admin->exec('DROP DATABASE '.$db);}
