<?php
declare(strict_types=1);
// Isolated synthetic business data, actual pinned Windows vendor runtime; no installed host.
if(PHP_SAPI!=='cli'||PHP_OS_FAMILY!=='Windows'||getenv('GITHUB_ACTIONS')!=='true'||getenv('RUNNER_ENVIRONMENT')!=='github-hosted'||getenv('SOKNA_QA_DISPOSABLE')!=='YES')exit(2);
$root=realpath($argv[1]);$temp=realpath((string)getenv('RUNNER_TEMP'));
if($root===false||$temp===false||!str_starts_with(strtolower($root),strtolower($temp).DIRECTORY_SEPARATOR))exit(2);
$settings=json_decode(stream_get_contents(STDIN),true,32,JSON_THROW_ON_ERROR);
$cfgDb=$settings['db'];
if($cfgDb['host']!=='127.0.0.1'||$cfgDb['name']!=='c82_vendor_runtime'||PHP_VERSION!=='8.5.13'||!PHP_ZTS)exit(2);
require $root.'/Web/bootstrap.php';
$checks=[];$ck=static function(bool $ok,string $n)use(&$checks){$checks[$n]=$ok;if(!$ok)throw new RuntimeException($n);};
$ck(extension_loaded('pdo_mysql')&&extension_loaded('zip')&&extension_loaded('mbstring')&&extension_loaded('sodium')&&extension_loaded('gd'),'required_vendor_extensions');
$p=new PDO('mysql:host=127.0.0.1;port='.$cfgDb['port'],$cfgDb['user'],$cfgDb['pass'],[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$ck(str_starts_with((string)$p->query('SELECT VERSION()')->fetchColumn(),'11.4.14'),'exact_vendor_mariadb');
$p->exec('CREATE DATABASE c82_vendor_runtime CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
$setup=new \Sokna\Local\Setup\BrowserSetupService($root,$root.'/Web');
$result=$setup->installNew($settings);
$ck(($result['success']??false)===true&&$result['state']==='installed'&&$result['health']['migrations_applied']===100,'actual_setup_100_migrations');
$cfg=require $root.'/config.php';$core=sokna_local_bootstrap($cfg);$db=$core->database();
$actor=$db->query("SELECT id,role FROM users WHERE role='admin' AND active=1 ORDER BY id LIMIT 1")->fetch(PDO::FETCH_ASSOC);
$w=$core->orderWorkspace()->staffWorkspace($actor);$item=null;
foreach($w['catalog_groups'] as $g){foreach($g['categories'] as $c){foreach($c['item_ids'] as $id){foreach($w['catalog'] as $i){if($i['id']===$id&&!$i['is_bundle']&&$i['price']>0){$item=$i;break 4;}}}}}
$ck(is_array($item)&&count($w['tables'])>=2,'actual_owner_and_catalog_readback');
$table=(int)$w['tables'][0]['id'];$drafts=$core->tableDrafts();
$d=$drafts->save(['table_id'=>$table,'expected_session_id'=>0,'expected_version'=>0,'expected_draft_id'=>0,'items'=>[['id'=>(int)$item['id'],'quantity'=>2,'expected_price'=>(int)$item['price']]]],$actor)['draft'];
$o=$drafts->finalize(['draft_id'=>$d['id'],'expected_version'=>$d['version']],$actor);$id=(int)$o['order_id'];
$q=$db->prepare('SELECT session_id,total_amount FROM orders WHERE id=?');$q->execute([$id]);$row=$q->fetch(PDO::FETCH_ASSOC);$sid=(int)$row['session_id'];
$ck($id>0&&$sid>0&&(int)$db->query('SELECT COUNT(*) FROM orders')->fetchColumn()===1,'actual_single_order');
$bill=$core->settlements()->account($sid);$due=(int)$bill['remaining_total'];$ck($due>0,'actual_account_readback');
$payload=['session_id'=>$sid,'expected_session_id'=>$sid,'expected_remaining_total'=>$due,'expected_signature'=>$bill['signature'],'mode'=>'full','destination'=>'direct','request_id'=>'vendor-runtime-qa-settle','tenders'=>[['type'=>'cash','amount'=>$due]],'print_receipt'=>false];
$pay=$core->settlements()->settle($payload,$actor);
$ck((int)($pay['settlement_id']??0)>0&&(int)$db->query('SELECT COUNT(*) FROM settlement_records')->fetchColumn()===1&&(int)$db->query('SELECT SUM(amount) FROM settlement_tender_allocations')->fetchColumn()===$due,'actual_exact_cash_ledger');
$q=$db->prepare('SELECT status FROM table_sessions WHERE id=?');$q->execute([$sid]);$ck($q->fetchColumn()==='closed','actual_settlement_closed_account');
$ck((int)$db->query('SELECT COUNT(*) FROM schema_migrations')->fetchColumn()===100,'migration_ledger_unchanged');
echo json_encode(['status'=>'PASS_EXACT_VENDOR_RUNTIME_BUSINESS_SMOKE_SCOPE','checks'=>$checks,'php'=>PHP_VERSION,'php_zts'=>PHP_ZTS,'mariadb'=>(string)$p->query('SELECT VERSION()')->fetchColumn(),'production_authorized'=>false,'installation_authorized'=>false,'full_installer_tested'=>false],JSON_THROW_ON_ERROR);
