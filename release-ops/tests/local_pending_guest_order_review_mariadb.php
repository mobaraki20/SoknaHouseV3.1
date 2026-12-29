<?php
declare(strict_types=1);

if(getenv('GITHUB_ACTIONS')!=='true'||getenv('RUNNER_OS')!=='Linux'||getenv('SOKNA_PENDING_GUEST_FIXTURE')!=='YES'){
    throw new RuntimeException('Disposable CI fixture only');
}

$root=dirname(__DIR__,2).'/apps/local';
require_once $root.'/bootstrap.php';

function pendingCheck(bool $ok,string $label):void{
    if(!$ok)throw new RuntimeException('FAIL '.$label);
    echo 'PASS '.$label.PHP_EOL;
}
function pendingAdd(PDO $pdo,string $table,array $values):int{
    $columns=array_keys($values);
    $sql='INSERT INTO '.$table.'('.implode(',',$columns).') VALUES('.implode(',',array_fill(0,count($columns),'?')).')';
    $stmt=$pdo->prepare($sql);$stmt->execute(array_values($values));
    return (int)$pdo->lastInsertId();
}
function pendingScalar(PDO $pdo,string $sql,array $params=[]):mixed{
    $stmt=$pdo->prepare($sql);$stmt->execute($params);return $stmt->fetchColumn();
}
function pendingRemoveTree(string $path):void{
    if(!is_dir($path)||is_link($path)){if(file_exists($path)||is_link($path))@unlink($path);return;}
    foreach(scandir($path)?:[] as $name){if($name==='.'||$name==='..')continue;pendingRemoveTree($path.'/'.$name);}
    @rmdir($path);
}

$dsn='mysql:host=127.0.0.1;port=3306;charset=utf8mb4';
$options=[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_EMULATE_PREPARES=>false];
$admin=new PDO($dsn,'root','fixture-db-only',$options);
$prefix='sokna_pending_guest_'.bin2hex(random_bytes(6));
$db=$prefix;
$tmp=rtrim((string)getenv('RUNNER_TEMP'),'/').'/'.$prefix;
if(!mkdir($tmp,0700)||!mkdir($tmp.'/data',0700)||!mkdir($tmp.'/data/guest-media',0700))throw new RuntimeException('Pending guest fixture directories');
$created=false;

try{
    $admin->exec('CREATE DATABASE '.$db.' CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');$created=true;
    $pdo=new PDO($dsn.';dbname='.$db,'root','fixture-db-only',$options);
    $configPath=dirname($root).'/config.php';
    if(file_exists($configPath)||is_link($configPath))throw new RuntimeException('Existing configuration refused');
    $configHandle=fopen($configPath,'xb');
    if($configHandle===false)throw new RuntimeException('Fixture config could not be created');
    try{
        $configCode='<?php return '.var_export(['app'=>['data_dir'=>$tmp.'/data']],true).';';
        if(fwrite($configHandle,$configCode)!==strlen($configCode))throw new RuntimeException('Fixture config write');
        fclose($configHandle);$configHandle=null;
        $migrations=new \Sokna\Local\Core\Migrations($pdo,$root.'/database/migrations');
        $migrations->migrate('0059_menu_business_reconciliation_v4');
        $adminId=pendingAdd($pdo,'users',[
            'username'=>'pending-fixture-'.bin2hex(random_bytes(5)),
            'password_hash'=>password_hash(bin2hex(random_bytes(24)),PASSWORD_DEFAULT),
            'display_name'=>'Synthetic pending guest administrator',
            'role'=>'admin',
        ]);
        $resourceRoot=$root.'/resources/default-content/v1';
        $seeder=new \Sokna\Local\Domain\Sellables\DefaultContentSeeder(
            $pdo,
            new \Sokna\Local\Domain\Sellables\CategoryIconLibrary($resourceRoot.'/category-icons.json'),
            $resourceRoot,
            $tmp.'/data/guest-media'
        );
        $seed=$seeder->seed($adminId);
        $migrations->migrate();
    }finally{
        if(is_resource($configHandle))fclose($configHandle);
        @unlink($configPath);
    }
    pendingCheck(($seed['seeded']??false)===true&&($seed['status']??'')==='complete','seed real Local catalog fixture');
    $expectedMigrationCount=count(glob($root.'/database/migrations/*.sql')?:[]);
    pendingCheck($expectedMigrationCount>0&&count($migrations->appliedVersions())===$expectedMigrationCount,'apply exact Local migration set');

    $core=\Sokna\Local\Core\Bootstrap::fromArray([
        'db'=>['host'=>'127.0.0.1','port'=>3306,'name'=>$db,'user'=>'root','pass'=>'fixture-db-only'],
        'app'=>['data_dir'=>$tmp.'/data'],
    ]);
    $user=$core->identityRepository()->findActiveById($adminId);
    pendingCheck(is_array($user)&&$core->capabilities()->has('orders_floor',$user),'fixture administrator has Local orders-floor capability');

    $item=$pdo->query('SELECT id,name,sellable_kind FROM items ORDER BY id LIMIT 1')->fetch(PDO::FETCH_ASSOC);
    pendingCheck(is_array($item)&&(int)$item['id']>0,'seeded item available for immutable order snapshot');
    $price=125000;
    $businessDate=date('Y-m-d');
    $tableToken=bin2hex(random_bytes(24));
    $sessionToken=bin2hex(random_bytes(24));
    $deviceToken=bin2hex(random_bytes(24));
    $tableId=pendingAdd($pdo,'cafe_tables',[
        'name'=>'Pending guest fixture table','table_number'=>32001,
        'code'=>'pending-'.bin2hex(random_bytes(5)),'access_token'=>$tableToken,'active'=>1,
    ]);
    $sessionId=pendingAdd($pdo,'table_sessions',[
        'public_token'=>$sessionToken,'table_id'=>$tableId,'status'=>'pending',
        'live_table_guard'=>$tableId,'business_date'=>$businessDate,
        'business_shift_key'=>'pending-fixture','business_shift_label'=>'Pending fixture',
        'business_cutoff_snapshot'=>'05:00',
    ]);
    $orderId=pendingAdd($pdo,'orders',[
        'public_code'=>strtoupper(bin2hex(random_bytes(12))),
        'client_token'=>bin2hex(random_bytes(24)),'device_token'=>$deviceToken,
        'table_id'=>$tableId,'session_id'=>$sessionId,'order_source'=>'guest',
        'status'=>'pending_approval','customer_note'=>'یادداشت آزمایشی',
        'total_amount'=>$price*2,'business_order_number'=>65001,'business_date'=>$businessDate,
        'business_shift_key'=>'pending-fixture','business_shift_label'=>'Pending fixture',
        'business_cutoff_snapshot'=>'05:00',
    ]);
    pendingAdd($pdo,'order_items',[
        'order_id'=>$orderId,'item_id'=>(int)$item['id'],'item_name'=>(string)$item['name'],
        'sellable_kind_snapshot'=>in_array((string)($item['sellable_kind']??''),['menu_item','service_item'],true)?(string)$item['sellable_kind']:'menu_item','unit_price'=>$price,'quantity'=>2,'ordered_quantity'=>2,
        'item_note'=>'','fulfillment_mode'=>'dine_in','preparation_station'=>'other','line_total'=>$price*2,
    ]);

    $projection=$core->orderWorkspace()->tableAccount($tableId,$user);
    $pending=null;
    foreach(($projection['pending_orders']??[]) as $candidate){if((int)$candidate['id']===$orderId){$pending=$candidate;break;}}
    pendingCheck(is_array($pending)&&preg_match('/^[a-f0-9]{32}$/D',(string)($pending['edit_signature']??''))===1,'account projection provides shared pending-order edit signature');
    pendingCheck(($projection['lines']??[])===[],'pending guest order is not included in accounted financial lines');

    $payload=[
        'order_id'=>$orderId,
        'expected_signature'=>(string)$pending['edit_signature'],
        'items'=>[[
            'id'=>(int)$item['id'],'quantity'=>1,'expected_price'=>$price,
            'note'=>'','fulfillment_mode'=>'dine_in','bundle_choice_item_id'=>0,
        ]],
        'reason'=>'اصلاح تعداد پیش از تأیید',
    ];
    $settlementsBefore=(int)pendingScalar($pdo,'SELECT COUNT(*) FROM settlement_records');
    $statusHistoryBefore=(int)pendingScalar($pdo,'SELECT COUNT(*) FROM order_status_history');
    $envelope=['kind'=>'hall.pending_order_edit','actor_projection_id'=>'user:'.$adminId,'payload'=>$payload];
    $dispatch=$core->realtimeDispatch();
    pendingCheck($dispatch->isMutation($envelope),'remote pending edit is classified atomic mutation');
    $publicHall=$core->orderWorkspace()->publicHallProjection();
    pendingCheck(($publicHall['pending_guest_edit_contract']??0)===1&&($publicHall['accounts'][(string)$tableId]['pending_orders'][0]['edit_signature']??'')===$payload['expected_signature'],'Public projection advertises pending edit and same signed account');
    $actorRejected=false;try{$dispatch->dispatch(array_replace($envelope,['actor_projection_id'=>'guest:fixture']));}catch(\Sokna\Local\Domain\Orders\OrderStaffActionException $e){$actorRejected=true;}
    pendingCheck($actorRejected,'invalid remote actor cannot edit pending guest order');
    $result=$dispatch->dispatch($envelope);
    pendingCheck(($result['success']??false)===true&&($result['updated']??false)===true,'authorized staff can edit a guest order before approval');
    pendingCheck(!array_key_exists('client_token',$result)&&!array_key_exists('order_code',$result),'staff edit response excludes guest device credentials');

    $freshOrder=$pdo->query('SELECT status,order_source,total_amount FROM orders WHERE id='.(int)$orderId)->fetch(PDO::FETCH_ASSOC);
    $freshLine=$pdo->query('SELECT quantity,unit_price,line_total FROM order_items WHERE order_id='.(int)$orderId.' ORDER BY id LIMIT 1')->fetch(PDO::FETCH_ASSOC);
    pendingCheck(($freshOrder['status']??'')==='pending_approval'&&($freshOrder['order_source']??'')==='guest','pre-approval edit preserves order source and pending lifecycle');
    pendingCheck((int)$freshOrder['total_amount']===$price&&(int)$freshLine['quantity']===1&&(int)$freshLine['line_total']===$price,'quantity decrease recalculates the pending order total');
    $afterProjection=$core->orderWorkspace()->tableAccount($tableId,$user);
    $afterPending=null;
    foreach(($afterProjection['pending_orders']??[]) as $candidate){if((int)$candidate['id']===$orderId){$afterPending=$candidate;break;}}
    pendingCheck(is_array($afterPending)&&(int)$afterPending['items'][0]['quantity']===1&&($afterProjection['lines']??[])===[],'edited order remains in the normal pending account timeline, not finance lines');
    pendingCheck(preg_match('/^[a-f0-9]{32}$/D',(string)($afterPending['edit_signature']??''))===1&&(string)$afterPending['edit_signature']!==(string)$payload['expected_signature'],'successful edit rotates the signed projection version');
    $auditAfter=(int)pendingScalar($pdo,"SELECT COUNT(*) FROM audit_log WHERE entity_type='order' AND entity_id=? AND action='guest_order.adjusted_before_approval'",[$orderId]);
    pendingCheck($auditAfter===1,'pre-approval edit writes one audit record');
    pendingCheck((int)pendingScalar($pdo,'SELECT COUNT(*) FROM settlement_records')===$settlementsBefore&&(int)pendingScalar($pdo,'SELECT COUNT(*) FROM order_status_history')===$statusHistoryBefore,'pre-approval edit does not create settlement or status-transition records');

    $replay=$core->orderStaffActions()->editPendingGuestOrder($payload,$user);
    pendingCheck(($replay['idempotent']??false)===true,'same signed edit is idempotent after a lost response');
    pendingCheck((int)pendingScalar($pdo,"SELECT COUNT(*) FROM audit_log WHERE entity_type='order' AND entity_id=? AND action='guest_order.adjusted_before_approval'",[$orderId])===1,'idempotent replay does not duplicate audit records');

    $stale=$payload;$stale['items'][0]['quantity']=2;
    $staleRejected=false;
    try{$core->orderStaffActions()->editPendingGuestOrder($stale,$user);}
    catch(\Sokna\Local\Domain\Orders\GuestOrderException $e){$staleRejected=$e->errorCode==='order_changed';}
    pendingCheck($staleRejected,'stale edit signature rejects a conflicting concurrent change');
    pendingCheck((int)pendingScalar($pdo,'SELECT quantity FROM order_items WHERE order_id=?',[$orderId])===1,'stale edit leaves the current order unchanged');

    $staffOrderId=pendingAdd($pdo,'orders',[
        'public_code'=>strtoupper(bin2hex(random_bytes(12))),
        'client_token'=>bin2hex(random_bytes(24)),'device_token'=>$deviceToken,
        'table_id'=>$tableId,'session_id'=>$sessionId,'order_source'=>'staff','status'=>'new',
        'customer_note'=>'','total_amount'=>$price,'business_order_number'=>65002,'business_date'=>$businessDate,
        'business_shift_key'=>'pending-fixture','business_shift_label'=>'Pending fixture',
        'business_cutoff_snapshot'=>'05:00',
    ]);
    $staffSourceRejected=false;
    try{$core->orderStaffActions()->editPendingGuestOrder([
        'order_id'=>$staffOrderId,'expected_signature'=>str_repeat('a',32),
        'items'=>[['id'=>(int)$item['id'],'quantity'=>1,'expected_price'=>$price,'note'=>'','fulfillment_mode'=>'dine_in','bundle_choice_item_id'=>0]],
        'reason'=>'fixture',
    ],$user);}catch(\Sokna\Local\Domain\Orders\GuestOrderException $e){$staffSourceRejected=$e->errorCode==='order_not_editable';}
    pendingCheck($staffSourceRejected,'staff-origin orders cannot enter the guest pre-approval edit path');

    echo 'PASS Local pending guest order transaction, audit, idempotency, stale-signature and finance-isolation integration'.PHP_EOL;
}finally{
    if($created)$admin->exec('DROP DATABASE IF EXISTS '.$db);
    pendingRemoveTree($tmp);
}
