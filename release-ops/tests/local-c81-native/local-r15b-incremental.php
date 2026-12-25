<?php
declare(strict_types=1);
// Targeted test of additive 0101 on populated R14 schema. No private origin or Windows acceptance.
if (getenv('GITHUB_ACTIONS') !== 'true' || getenv('RUNNER_ENVIRONMENT') !== 'github-hosted' || getenv('SOKNA_QA_DISPOSABLE') !== 'YES') throw new RuntimeException('Disposable CI only');
$root=$argv[1];$web=$argv[2];$phase=$argv[3];
require $web.'/bootstrap.php';
function need(bool $ok,string $label): void {if(!$ok)throw new RuntimeException($label);}
function snapshot(PDO $p,array $columns): array {
    $hashes=[];foreach($columns as $t=>$fields){$quoted=implode(',',array_map(fn($v)=>'`'.str_replace('`','``',$v).'`',$fields));$rows=$p->query('SELECT '.$quoted.' FROM `'.$t.'`')->fetchAll(PDO::FETCH_ASSOC);$data=array_map(fn($r)=>json_encode($r,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE),$rows);sort($data,SORT_STRING);$hashes[$t]=['rows'=>count($data),'sha256'=>hash('sha256',implode("\n",$data))];}return $hashes;
}
function mediaHash(string $root): string { $files=[];if(is_dir($root)){foreach(new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root,FilesystemIterator::SKIP_DOTS)) as $f){if($f->isFile()&&!$f->isLink()&&!str_ends_with($f->getFilename(),'.lock'))$files[substr($f->getPathname(),strlen($root)+1)]=hash_file('sha256',$f->getPathname());}}ksort($files);return hash('sha256',json_encode($files,JSON_THROW_ON_ERROR)); }
if($phase==='seed'){
    $p=new PDO('mysql:host=127.0.0.1;port=3306','root','fixture-db-only',[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
    $p->exec('CREATE DATABASE r15b_incremental CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
    $setup=new \Sokna\Local\Setup\BrowserSetupService($root,$web);
    $setup->installNew(['data_dir'=>$root.'/Data','db'=>['host'=>'127.0.0.1','port'=>'3306','name'=>'r15b_incremental','user'=>'root','pass'=>'fixture-db-only'],'admin_user'=>'r15b-owner','admin_password'=>'Disposable-r15b-owner-123','cafe_name'=>'R15B synthetic fixture','table_count'=>2]);
}
$cfg=require $root.'/config.php';$core=sokna_local_bootstrap($cfg);$p=$core->database();
$versions=fn()=>array_map('strval',$p->query('SELECT version FROM schema_migrations ORDER BY version')->fetchAll(PDO::FETCH_COLUMN));
if($phase==='seed'){
    need(count($versions())===100,'origin_100_migrations');
    $actor=$p->query("SELECT id,role FROM users WHERE username='r15b-owner'")->fetch(PDO::FETCH_ASSOC);need(is_array($actor),'fixture_owner');
    $id=(int)$actor['id'];$sub=(int)$core->subscribers()->create(['name'=>'Synthetic retained balance','mobile'=>'09000000001','active'=>true],$actor)['id'];
    $p->beginTransaction();$period=(int)$core->financialPeriodIdentity()->forDateTx($core->businessClock()->assignment()['business_date'],$id)['id'];$p->commit();need($period>0,'fixture_financial_period');
    $p->prepare('INSERT INTO subscriber_ledger(subscriber_id,financial_period_id,entry_type,amount_delta,balance_after,actor_user_id,idempotency_key) VALUES(?,?,?,?,?,?,?)')->execute([$sub,$period,'invoice',235000,235000,$id,'r15b-fixture-invoice']);
    $campaign=$core->marketing()->saveCampaign(['name'=>'R15 retained campaign','headline'=>'Existing breakfast','status'=>'active','public_visible'=>true,'request_id'=>bin2hex(random_bytes(16))],$actor);
    $menu=(int)$core->catalogAdmin()->saveMenu(['name'=>'R15 fixture menu','status'=>'active','daily_start'=>'00:00','daily_end'=>'23:59'],$actor)['id'];
    $cat=(int)$core->catalogAdmin()->saveCategory(['name'=>'R15 fixture category','audience'=>'both','lifecycle_status'=>'active','guest_visible'=>true,'staff_visible'=>true,'menu_ids'=>[$menu]],$actor)['id'];
    $item=(int)$core->catalogAdmin()->saveItem(['category_id'=>$cat,'name'=>'R15 fixture item','price'=>18000,'lifecycle_status'=>'active','available'=>true,'guest_visible'=>true,'staff_visible'=>true,'menu_ids'=>[$menu],'preparation_station'=>'kitchen','sellable_kind'=>'menu_item'],$actor)['id'];
    $clock=$core->businessClock()->assignment();$oldAt=(new DateTimeImmutable($clock['business_date'].' 12:00:00',new DateTimeZone('Asia/Tehran')))->modify('-1 day')->format('Y-m-d H:i:s');
    $order=$core->orders()->commit(['client_token'=>'r15b-fixture-order-'.bin2hex(random_bytes(6)),'source'=>'staff','actor_user_id'=>$id,'table_id'=>1,'order_context'=>'table_service','status'=>'accounted','occurred_at'=>$oldAt,'items'=>[['id'=>$item,'quantity'=>1,'fulfillment_mode'=>'dine_in','note'=>'']]]);
    $p->prepare('INSERT INTO order_item_adjustments(request_id,order_id,order_item_id,area_key,from_quantity,to_quantity,delta_quantity,preparation_claimed_before,preparation_ack_status,inventory_quantity_delta,inventory_effect,actor_user_id) VALUES(?,?,?,?,?,?,?,?,?,?,?,?)')->execute(['r15b-fixture-adjustment-'.bin2hex(random_bytes(6)),(int)$order['order_id'],(int)$order['lines'][0]['order_item_id'],'kitchen',1,2,1,1,'pending',0,'preserve_consumption_after_claim',$id]);
    $adj=(int)$p->lastInsertId();
    $cols=[];foreach(['users','settings','orders','order_items','order_item_adjustments','table_sessions','settlement_records','settlement_record_lines','settlement_tender_allocations','financial_periods','subscribers','subscriber_ledger','marketing_campaigns','print_jobs','print_agents','print_destinations','inventory_movements'] as $t){$cols[$t]=$p->query('SHOW COLUMNS FROM `'.$t.'`')->fetchAll(PDO::FETCH_COLUMN);}
    $before=snapshot($p,$cols);foreach(['orders','order_items','order_item_adjustments','subscribers','subscriber_ledger','marketing_campaigns'] as $t)need($before[$t]['rows']>0,'nonempty_witness_'.$t);
    $data=['versions'=>$versions(),'columns'=>$cols,'rows'=>$before,'config_sha256'=>hash_file('sha256',$root.'/config.php'),'media_sha256'=>mediaHash($root.'/Data/guest-media'),'subscriber_id'=>$sub,'adjustment_id'=>$adj];
    $backup=$root.'/before-0101.skbf';$pass='synthetic-r15b-only-backup-password';$meta=$core->businessBackup()->createEncrypted($backup,$pass,$id);$inspect=$core->businessBackup()->inspectEncrypted($backup,$pass);
    need($inspect['stream_verified']===true&&count($meta['schema_versions'])===100&&hash_file('sha256',$backup)===$meta['sha256'],'verified_encrypted_pre_migration_backup');
    need(snapshot($p,$cols)===$before,'backup_read_only_witness');$data['backup_sha256']=$meta['sha256'];
    file_put_contents($root.'/before.json',json_encode($data,JSON_THROW_ON_ERROR));echo json_encode(['status'=>'PASS_SEED','migrations'=>100,'backup_verified'=>true,'witness_counts'=>array_map(fn($v)=>$v['rows'],$before)],JSON_THROW_ON_ERROR);exit;
}
need($phase==='migrate','phase');$before=json_decode(file_get_contents($root.'/before.json'),true,512,JSON_THROW_ON_ERROR);$checks=[];
$check=function(bool $v,string $k)use(&$checks){$checks[$k]=$v;need($v,$k);};
$check($versions()===$before['versions'],'prior_exact_100_ledger');$check(snapshot($p,$before['columns'])===$before['rows'],'populated_baseline_verified');
$check(hash_file('sha256',$root.'/before-0101.skbf')===$before['backup_sha256'],'pre_update_backup_retained');
$new=$core->migrations()->migrate();$check($new===['0101_local_followups_marketing_subscribers'],'only_0101_applied');
$check($versions()===array_merge($before['versions'],$new),'100_historical_ledger_plus_0101');
$check(snapshot($p,$before['columns'])===$before['rows'],'all_existing_witness_rows_byte_equal');
$check(hash_file('sha256',$root.'/config.php')===$before['config_sha256']&&mediaHash($root.'/Data/guest-media')===$before['media_sha256'],'config_identity_and_media_preserved');
$check((int)$p->query('SELECT COUNT(*) FROM subscribers WHERE archived_at IS NOT NULL')->fetchColumn()===0,'no_implicit_archive');
$check((int)$p->query('SELECT COUNT(*) FROM marketing_campaigns WHERE target_url IS NOT NULL')->fetchColumn()===0,'no_implicit_campaign_link');
$check((int)$p->query('SELECT COUNT(*) FROM order_preparation_adjustment_followups')->fetchColumn()===0,'no_implicit_followup_close');
$q=$p->prepare('SELECT preparation_ack_status FROM order_item_adjustments WHERE id=?');$q->execute([$before['adjustment_id']]);$check($q->fetchColumn()==='pending','historical_pending_not_acknowledged');
$check($core->subscribers()->balanceTx($before['subscriber_id'])===235000,'existing_customer_balance_preserved');
$j=$p->query("SELECT ordinal_no,statement_sha256,state FROM schema_migration_statements WHERE version='0101_local_followups_marketing_subscribers' ORDER BY ordinal_no")->fetchAll(PDO::FETCH_ASSOC);
$sql=file_get_contents($web.'/database/migrations/0101_local_followups_marketing_subscribers.sql');$stmts=\Sokna\Local\Core\Migrations::splitStatements($sql);
$check(count($j)===3&&count($stmts)===3&&array_column($j,'state')===['applied','applied','applied']&&array_column($j,'statement_sha256')===array_map(fn($s)=>hash('sha256',$s),$stmts),'exact_ddl_statement_journal');
$check($core->migrations()->migrate()===[]&&snapshot($p,$before['columns'])===$before['rows'],'repeat_is_noop_no_business_writes');
echo json_encode(['status'=>'PASS_INCREMENTAL_100_TO_101','checks'=>$checks,'migrations'=>count($versions()),'scope'=>'R14 software-only populated fixture -> exact R15B Web, native MariaDB migration engine; NOT full Maintenance/Windows/HH upgrade or restore acceptance','production_authorized'=>false],JSON_THROW_ON_ERROR);
