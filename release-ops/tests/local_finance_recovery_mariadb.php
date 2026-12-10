<?php
declare(strict_types=1);
// Independent product finance/backup regression. No update package, native installer,
// release qualification, operational database, or private input is used here.
if(getenv('GITHUB_ACTIONS')!=='true'||getenv('RUNNER_OS')!=='Linux'||getenv('SOKNA_FINANCE_FIXTURE')!=='YES')throw new RuntimeException('Disposable CI only');
$root=dirname(__DIR__,2).'/apps/local';
foreach(['src/Domain/Sellables/CategoryIconLibrary.php','src/Domain/Sellables/DefaultContentSeeder.php','src/Core/MigrationExecutionException.php','src/Core/Migrations.php','src/Core/Observability.php','src/Domain/Recovery/RecoveryException.php','src/Domain/PublicEdge/PublicAuthorityStateService.php','src/Domain/Recovery/BusinessBackupService.php'] as $p){
    require_once $root.'/'.$p;
    echo 'source '.$p.' '.hash_file('sha256',$root.'/'.$p).PHP_EOL;
}
use Sokna\Local\Core\Migrations;
use Sokna\Local\Core\MigrationExecutionException;
use Sokna\Local\Core\Observability;
use Sokna\Local\Domain\Recovery\BusinessBackupService;
use Sokna\Local\Domain\Recovery\RecoveryException;
function check(bool $ok,string $label):void{
    if(!$ok)throw new RuntimeException('FAIL '.$label);
    echo 'PASS '.$label.PHP_EOL;
}
function scalar(PDO $p,string $sql):mixed{return $p->query($sql)->fetchColumn();}
function rows(PDO $p,string $sql):array{return $p->query($sql)->fetchAll(PDO::FETCH_ASSOC);}
function add(PDO $p,string $table,array $values):int{
    $keys=array_keys($values);
    if(!preg_match('/^[a-z_]+$/D',$table))throw new RuntimeException('fixture table');
    foreach($keys as $k)if(!preg_match('/^[a-z0-9_]+$/D',$k))throw new RuntimeException('fixture column');
    $p->prepare('INSERT INTO '.$table.' ('.implode(',',$keys).') VALUES ('.implode(',',array_fill(0,count($keys),'?')).')')->execute(array_values($values));
    return (int)$p->lastInsertId();
}
function snapshot(PDO $p):array{
    $r=[];
    foreach(['users','cafe_tables','table_sessions','orders','order_items','financial_periods','expense_categories','expenses','settlement_records','settlement_record_lines','settlement_tender_allocations'] as $t){
        $a=array_map(static fn(array $x):string=>hash('sha256',json_encode($x,JSON_THROW_ON_ERROR)),rows($p,'SELECT * FROM '.$t));
        sort($a,SORT_STRING);$r[$t]=[count($a),hash('sha256',implode("\n",$a))];
    }
    return $r;
}
$migrationFiles=glob($root.'/database/migrations/*.sql');sort($migrationFiles,SORT_STRING);$inventory='';
foreach($migrationFiles as $path)$inventory.='database/migrations/'.basename($path).' '.hash_file('sha256',$path)."\n";
$inventorySha=hash('sha256',$inventory);
echo 'catalog_sha256 '.$inventorySha.PHP_EOL;
check(count($migrationFiles)===94&&$inventorySha==='7417c4b8ca8b719cd4bc178bbf17a954e9bf49c6c96c6a125aafc46ee6c60237','exact 94-file HH migration source catalog');
$dsn='mysql:host=127.0.0.1;port=3306;charset=utf8mb4';
$options=[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_EMULATE_PREPARES=>false];
$admin=new PDO($dsn,'root','fixture-db-only',$options);
check(str_contains((string)scalar($admin,'SELECT VERSION()'),'11.4.12'),'MariaDB 11.4.12');
$prefix='sokna_finance_fixture_'.bin2hex(random_bytes(6));$tmp=rtrim((string)getenv('RUNNER_TEMP'),'/').'/'.$prefix;
if(!mkdir($tmp,0700)||!mkdir($tmp.'/source',0700)||!mkdir($tmp.'/target',0700))throw new RuntimeException('fixture dirs');
$created=[];
try{
    foreach([$prefix.'_s',$prefix.'_t'] as $db){
        $admin->exec('CREATE DATABASE '.$db.' CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');$created[]=$db;
    }
    $source=new PDO($dsn.';dbname='.$created[0],'root','fixture-db-only',$options);
    $target=new PDO($dsn.';dbname='.$created[1],'root','fixture-db-only',$options);
    foreach(['source'=>$source,'target'=>$target] as $side=>$pdo){
        check((int)scalar($pdo,"SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE()")===0,$side.' new empty database');
        $m=new Migrations($pdo,$root.'/database/migrations');
        // Real photo-bundle preflight requires a private data directory outside
        // the web tree. Use an exclusively created disposable fixture config.
        $configPath=dirname($root).'/config.php';
        if(file_exists($configPath)||is_link($configPath))throw new RuntimeException('Existing configuration refused');
        if(!mkdir($tmp.'/'.$side.'/guest-media',0700))throw new RuntimeException('Fixture media root');
        $fh=fopen($configPath,'xb');
        if($fh===false)throw new RuntimeException('Fixture config could not be created');
        try{
            $configCode='<?php return '.var_export(['app'=>['data_dir'=>$tmp.'/'.$side]],true).';';
            if(fwrite($fh,$configCode)!==strlen($configCode))throw new RuntimeException('Fixture config write');
            fclose($fh);$fh=null;
            try{
                // Same schema/seed/data-migration ordering as BrowserSetupService.
                $applied=$m->migrate('0059_menu_business_reconciliation_v4');
                $seedAdmin=add($pdo,'users',['username'=>'fixture-admin-'.$side,'password_hash'=>password_hash(bin2hex(random_bytes(24)),PASSWORD_DEFAULT),'display_name'=>'Synthetic setup administrator','role'=>'admin']);
                $resourceRoot=$root.'/resources/default-content/v1';
                $seeder=new \Sokna\Local\Domain\Sellables\DefaultContentSeeder($pdo,new \Sokna\Local\Domain\Sellables\CategoryIconLibrary($resourceRoot.'/category-icons.json'),$resourceRoot,$tmp.'/'.$side.'/guest-media');
                $seed=$seeder->seed($seedAdmin);
                check($seed['seeded']===true&&$seed['status']==='complete',$side.' actual default catalog seeded');
                $applied=array_merge($applied,$m->migrate());
            }catch(MigrationExecutionException $e){throw new RuntimeException('migration '.$e->migrationVersion.' statement '.$e->statementOrdinal.' errno '.$e->mysqlErrno);}
        }finally{if(is_resource($fh))fclose($fh);unlink($configPath);}
        check(count($applied)===94&&count($m->appliedVersions())===94,$side.' all 94 migrations applied');
        check((int)scalar($pdo,"SELECT COUNT(*) FROM schema_migration_statements WHERE state<>'applied'")===0,$side.' migration journal complete');
        echo $side.' tables '.scalar($pdo,"SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_TYPE='BASE TABLE'").PHP_EOL;
        $pdo->prepare("INSERT INTO settings(setting_key,setting_value) VALUES('installation.id',?) ON DUPLICATE KEY UPDATE setting_value=VALUES(setting_value)")->execute(['finance-'.$side]);
    }
    // Genuine pristine-destination proof is recorded immediately after the new
    // database initialization, before any source financial fixture is inserted.
    $src=new BusinessBackupService($source,new Observability($tmp.'/source'),'finance-source');
    $dst=new BusinessBackupService($target,new Observability($tmp.'/target'),'finance-target');
    $dst->recordFreshSetupSeed();
    $uid=add($source,'users',['username'=>'fixture-'.$prefix,'password_hash'=>password_hash(bin2hex(random_bytes(24)),PASSWORD_DEFAULT),'display_name'=>'Synthetic operator','role'=>'operator']);
    $table=add($source,'cafe_tables',['name'=>'Synthetic table','table_number'=>65000,'code'=>'fixture-'.$prefix,'access_token'=>bin2hex(random_bytes(24))]);
    $day='2098-01-03';$clock=['business_date'=>$day,'business_shift_key'=>'fixture','business_shift_label'=>'Synthetic','business_cutoff_snapshot'=>'05:00'];
    $sid=add($source,'table_sessions',['public_token'=>bin2hex(random_bytes(24)),'table_id'=>$table,'status'=>'closed','opened_by_user_id'=>$uid]+$clock);
    $oid=add($source,'orders',['public_code'=>'FX-'.bin2hex(random_bytes(8)),'client_token'=>bin2hex(random_bytes(24)),'table_id'=>$table,'session_id'=>$sid,'order_source'=>'staff','status'=>'served','total_amount'=>125000,'business_order_number'=>1,'created_by_user_id'=>$uid]+$clock);
    $line=add($source,'order_items',['order_id'=>$oid,'item_name'=>'Synthetic item','unit_price'=>125000,'quantity'=>1,'ordered_quantity'=>1,'line_total'=>125000]);
    $period=add($source,'financial_periods',['title'=>'Synthetic period','start_date'=>'2098-01-01','end_date'=>'2098-01-31','opened_by_user_id'=>$uid]);
    $settle=add($source,'settlement_records',['session_id'=>$sid,'financial_period_id'=>$period,'invoice_number'=>'FIXTURE-'.bin2hex(random_bytes(5)),'invoice_snapshot_json'=>'{"fixture":true}','destination'=>'direct','table_name_snapshot'=>'Synthetic table','subtotal'=>125000,'discount'=>5000,'taxable_amount'=>120000,'tax_amount'=>10000,'total'=>130000,'actor_user_id'=>$uid,'tender_capture_status'=>'recorded']+$clock);
    add($source,'settlement_record_lines',['settlement_id'=>$settle,'order_item_id'=>$line,'order_id'=>$oid,'item_name_snapshot'=>'Synthetic item','unit_price_snapshot'=>125000,'quantity'=>1,'gross_amount'=>125000,'discount_amount'=>5000,'net_amount'=>120000,'taxable_amount'=>120000,'tax_rate_bps'=>833,'tax_amount'=>10000,'final_amount'=>130000]);
    add($source,'settlement_tender_allocations',['settlement_id'=>$settle,'tender_type'=>'cash','amount'=>50000]);
    add($source,'settlement_tender_allocations',['settlement_id'=>$settle,'tender_type'=>'pos','amount'=>80000]);
    $expense=add($source,'expenses',['financial_period_id'=>$period,'category_key'=>'other','amount'=>17500,'description'=>'Synthetic expense','occurred_at'=>$day.' 12:00:00','actor_user_id'=>$uid]);
    $job=add($source,'print_jobs',['public_token'=>bin2hex(random_bytes(16)),'idempotency_key'=>'fixture-'.$prefix,'job_type'=>'customer_receipt','destination_key'=>'customer_receipt','status'=>'pending','payload_json'=>'{"fixture":true}','content_sha256'=>hash('sha256','{"fixture":true}'),'entity_type'=>'settlement','entity_id'=>(string)$settle,'requested_by_user_id'=>$uid]);
    check((int)scalar($source,'SELECT COUNT(*) FROM print_jobs WHERE id='.$job)===1,'synthetic pending print job present');
    $before=snapshot($source);
    $sourcePrintCount=(int)scalar($source,'SELECT COUNT(*) FROM print_jobs');$targetPrintCount=(int)scalar($target,'SELECT COUNT(*) FROM print_jobs');
    $file=$tmp.'/finance.skbf';$pass='synthetic-finance-fixture-only';
    $meta=$src->createEncrypted($file,$pass);
    check(hash_file('sha256',$file)===$meta['sha256'],'full catalog encrypted business backup');
    $inspect=$dst->inspectEncrypted($file,$pass);
    check($inspect['target_ready']===true&&$inspect['stream_verified']===true,'pristine migrated destination and backup verified');
    check(snapshot($source)===$before,'source finance rows unchanged by backup');
    $result=$dst->restoreEncryptedToEmptyTarget($file,$pass);
    check($result['restored']===true,'real business restore to pristine migrated destination');
    check(snapshot($target)===$before,'all selected finance/order tables exact row digests');
    check((int)scalar($target,'SELECT total FROM settlement_records WHERE id='.$settle)===130000,'invoice total 130000');
    check((int)scalar($target,"SELECT amount FROM settlement_tender_allocations WHERE settlement_id=$settle AND tender_type='cash'")===50000,'cash 50000');
    check((int)scalar($target,"SELECT amount FROM settlement_tender_allocations WHERE settlement_id=$settle AND tender_type='pos'")===80000,'card 80000');
    check((int)scalar($target,'SELECT SUM(amount) FROM settlement_tender_allocations WHERE settlement_id='.$settle)===130000,'tenders equal invoice');
    check((int)scalar($target,'SELECT amount FROM expenses WHERE id='.$expense)===17500,'expense 17500');
    check(scalar($target,"SELECT setting_value FROM settings WHERE setting_key='installation.id'")==='finance-target','destination installation identity preserved');
    check((int)scalar($target,'SELECT COUNT(*) FROM print_jobs')===$targetPrintCount&&(int)scalar($target,"SELECT COUNT(*) FROM print_jobs WHERE idempotency_key='fixture-$prefix'")===0,'old print queue not restored');
    check((int)scalar($source,'SELECT COUNT(*) FROM print_jobs')===$sourcePrintCount&&snapshot($source)===$before,'source finance and print queue unchanged');
    check((int)scalar($target,'SELECT COUNT(*) FROM schema_migrations')===94,'destination migration ledger intact');
    try{$dst->restoreEncryptedToEmptyTarget($file,$pass);throw new RuntimeException('repeat restore unexpectedly allowed');}catch(RecoveryException $e){check($e->errorCode==='target_not_empty','second restore to nonempty destination refused');}
    check(snapshot($target)===$before,'refused replay preserves restored financial rows');
    echo "PASS: full source catalog finance regression only; historical HB database, installed Windows panel, release qualification NOT_RUN\n";
}finally{foreach($created as $db)$admin->exec('DROP DATABASE '.$db);}
