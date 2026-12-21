<?php
declare(strict_types=1);
if(getenv('GITHUB_ACTIONS')!=='true'||getenv('SOKNA_QA_DISPOSABLE')!=='YES')exit(2);
$root=$argv[1];require $root.'/Web/bootstrap.php';require __DIR__.'/account_readback.php';
if($argv[2]==='install'){
 $p=new PDO('mysql:host=127.0.0.1','root','fixture-db-only');$p->exec('CREATE DATABASE c79_local');
 $setup=new \Sokna\Local\Setup\BrowserSetupService($root,$root.'/Web');
 $setup->installNew(['data_dir'=>$root.'/Data','db'=>['host'=>'127.0.0.1','port'=>'3306','name'=>'c79_local','user'=>'root','pass'=>'fixture-db-only'],'admin_user'=>'c79-owner','admin_password'=>'C79-disposable-owner-password','cafe_name'=>'C79 Cafe','table_count'=>2]);
}
$cfg=require $root.'/config.php';$core=sokna_local_bootstrap($cfg);$p=$core->database();
$actor=$p->query("SELECT id,role FROM users WHERE username='c79-owner'")->fetch(PDO::FETCH_ASSOC);
if($argv[2]==='install'){
 $w=$core->orderWorkspace()->staffWorkspace($actor);$item=null;foreach($w['catalog_groups'] as $g){foreach($g['categories'] as $c){foreach($c['item_ids'] as $id){foreach($w['catalog'] as $i){if($i['id']===$id&&!$i['is_bundle']&&$i['price']>0){$item=$i;break 4;}}}}}
 if(!$item)throw new RuntimeException('CATALOG_EMPTY');echo json_encode(['item'=>$item,'actor'=>(int)$actor['id'],'tables'=>$w['tables'],'migrations'=>(int)$p->query('SELECT COUNT(*) FROM schema_migrations')->fetchColumn(),'public_paired'=>($cfg['public']['base_url']??'')!==''],JSON_THROW_ON_ERROR);exit;
}
$t=(int)$argv[3];$q=$p->prepare('SELECT id,session_id,total_amount,business_order_number,status FROM orders WHERE table_id=? ORDER BY id');$q->execute([$t]);$orders=$q->fetchAll(PDO::FETCH_ASSOC);$q=$p->prepare('SELECT oi.id,oi.order_id,oi.quantity,oi.line_total FROM order_items oi JOIN orders o ON o.id=oi.order_id WHERE o.table_id=? ORDER BY oi.id');$q->execute([$t]);$items=$q->fetchAll(PDO::FETCH_ASSOC);$receipts=$p->query("SELECT request_id,state,result_json FROM lan_staff_realtime_receipts WHERE installation_id LIKE 'local-web-order-v1:user:%' ORDER BY id")->fetchAll(PDO::FETCH_ASSOC);
$q=$p->query('SELECT COUNT(*) FROM settlement_records');$settlementCount=(int)$q->fetchColumn();
$settlements=[];$lines=[];$tenders=[];$session=null;
if($orders){
 $sid=(int)$orders[count($orders)-1]['session_id'];
 $q=$p->prepare('SELECT id,status,live_table_guard,checkout_total,settlement_destination FROM table_sessions WHERE id=?');$q->execute([$sid]);$session=$q->fetch(PDO::FETCH_ASSOC);
 $q=$p->prepare('SELECT id,session_id,request_id,invoice_number,status,destination,settlement_kind,tender_capture_status,closes_session,subtotal,discount,tax_amount,total,remaining_total FROM settlement_records WHERE session_id=? ORDER BY id');$q->execute([$sid]);$settlements=$q->fetchAll(PDO::FETCH_ASSOC);
 $q=$p->prepare('SELECT l.id,l.settlement_id,l.order_item_id,l.order_id,l.quantity,l.gross_amount,l.discount_amount,l.net_amount,l.tax_amount,l.final_amount FROM settlement_record_lines l JOIN settlement_records r ON r.id=l.settlement_id WHERE r.session_id=? ORDER BY l.id');$q->execute([$sid]);$lines=$q->fetchAll(PDO::FETCH_ASSOC);
 $q=$p->prepare('SELECT t.id,t.settlement_id,t.tender_type,t.amount FROM settlement_tender_allocations t JOIN settlement_records r ON r.id=t.settlement_id WHERE r.session_id=? ORDER BY t.id');$q->execute([$sid]);$tenders=$q->fetchAll(PDO::FETCH_ASSOC);
}
$accountSnapshot=$orders?readSettlementAccount(fn()=>$core->settlements()->account($sid),$session):['account'=>null,'account_state'=>'none'];
echo json_encode(['orders'=>$orders,'items'=>$items,'receipts'=>$receipts,...$accountSnapshot,'settlement_count'=>$settlementCount,'session'=>$session,'settlements'=>$settlements,'settlement_lines'=>$lines,'settlement_tenders'=>$tenders],JSON_THROW_ON_ERROR);
