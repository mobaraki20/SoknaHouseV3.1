<?php
declare(strict_types=1);

use Sokna\Local\Setup\BrowserSetupService;

if (PHP_SAPI !== 'cli' || getenv('GITHUB_ACTIONS') !== 'true' || getenv('RUNNER_OS') !== 'Windows') {
    throw new RuntimeException('This fixture requires a disposable Windows Actions runner.');
}
[$script, $action, $web] = $argv;
$temporary = realpath((string)getenv('RUNNER_TEMP'));
$actual = realpath($web);
if ($temporary === false || $actual === false || !str_starts_with(strtolower($actual), strtolower($temporary).DIRECTORY_SEPARATOR)) {
    throw new RuntimeException('The fixture web tree must be in RUNNER_TEMP.');
}
require $web.'/bootstrap.php';
if ($action === 'setup') {
    require_once $web.'/src/Setup/SetupException.php';
    require_once $web.'/src/Setup/BrowserSetupService.php';
    $settings = json_decode(stream_get_contents(STDIN), true, 32, JSON_THROW_ON_ERROR);
    $setup = new BrowserSetupService(dirname($web), $web);
    $outcome = $setup->installNew($settings);
    if (!($outcome['success'] ?? false) || $outcome['state'] !== 'installed' || $outcome['health']['migrations_applied'] !== 94) {
        throw new RuntimeException('Fresh setup failed to apply the complete migration catalog.');
    }
    echo json_encode(['id' => $outcome['installation_id']], JSON_THROW_ON_ERROR);
    exit;
}
$config = require dirname($web).'/config.php';
$core = sokna_local_bootstrap($config);
$db = $core->database();
function scalar(PDO $db, string $sql): mixed { return $db->query($sql)->fetchColumn(); }
if ($action === 'activity') {
    $actor = ['id' => (int)scalar($db, "SELECT id FROM users WHERE role='admin' AND active=1 ORDER BY id LIMIT 1")];
    $table = (int)scalar($db, 'SELECT id FROM cafe_tables WHERE active=1 ORDER BY id LIMIT 1');
    $item = (int)scalar($db, "SELECT i.id FROM items i JOIN categories c ON c.id=i.category_id WHERE i.active=1 AND i.available=1 AND i.staff_visible=1 AND c.active=1 AND i.sellable_kind<>'bundle' AND i.price>0 ORDER BY i.id LIMIT 1");
    $order = $core->staffQuickOrders()->commit(['table_id'=>$table,'expected_session_id'=>0,'request_token'=>'offline-ci-order-'.bin2hex(random_bytes(6)),'items'=>[['id'=>$item,'quantity'=>2]]], $actor);
    $sessionId = (int)$order['session_id'];
    $bill = $core->settlements()->account($sessionId);
    $due = (int)$bill['remaining_total'];
    if ($due < 2) throw new RuntimeException('Expected a positive synthetic bill');
    $cash = intdiv($due, 2);
    $core->settlements()->settle(['session_id'=>$sessionId,'expected_session_id'=>$sessionId,'expected_remaining_total'=>$due,'expected_signature'=>$bill['signature'],'mode'=>'full','destination'=>'direct','request_id'=>'offline-ci-settle-'.bin2hex(random_bytes(6)),'tenders'=>[['type'=>'cash','amount'=>$cash],['type'=>'pos','amount'=>$due-$cash]]], $actor);
    $category = scalar($db,'SELECT category_key FROM expense_categories WHERE active=1 ORDER BY category_key LIMIT 1');
    $core->expenses()->create(['category_key'=>$category,'amount'=>17400,'description'=>'synthetic expense','occurred_at'=>date('Y-m-d H:i:s'),'source_request_id'=>'offline-ci-expense-'.bin2hex(random_bytes(6))], $actor);
    exit;
}
if ($action !== 'snapshot') throw new RuntimeException('Unknown fixture command');
$tables = ['users','cafe_tables','items','categories','orders','order_items','table_sessions','settlement_records','settlement_record_lines','settlement_tender_allocations','expenses','financial_periods'];
$business = [];
foreach ($tables as $table) {
    $digest = hash_init('sha256');
    $count = 0;
    foreach ($db->query('SELECT * FROM '.$table.' ORDER BY id', PDO::FETCH_ASSOC) as $row) {
        // The backup writer deliberately detaches the machine-local print queue pointer.
        if ($table === 'settlement_records') unset($row['final_print_job_id']);
        hash_update($digest, json_encode($row, JSON_THROW_ON_ERROR)."\n");
        ++$count;
    }
    $business[$table] = [$count, hash_final($digest)];
}
$media = [];
$mediaRoot = $config['app']['data_dir'].'/guest-media';
foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($mediaRoot, FilesystemIterator::SKIP_DOTS)) as $file) {
    if ($file->isFile()) $media[str_replace('\\','/',substr($file->getPathname(),strlen($mediaRoot)+1))] = hash_file('sha256', $file->getPathname());
}
ksort($media);
$result = ['business'=>$business, 'media'=>$media, 'identity'=>scalar($db,"SELECT setting_value FROM settings WHERE setting_key='installation.id'"), 'ledger'=>(int)scalar($db,'SELECT COUNT(*) FROM schema_migrations'), 'queued'=>(int)scalar($db,'SELECT COUNT(*) FROM print_jobs'), 'linked_print'=>(int)scalar($db,'SELECT COUNT(*) FROM settlement_records WHERE final_print_job_id IS NOT NULL'), 'due'=>(int)scalar($db,'SELECT SUM(total) FROM settlement_records'), 'cash'=>(int)scalar($db,"SELECT SUM(amount) FROM settlement_tender_allocations WHERE tender_type='cash'"), 'pos'=>(int)scalar($db,"SELECT SUM(amount) FROM settlement_tender_allocations WHERE tender_type='pos'"), 'expense'=>(int)scalar($db,'SELECT SUM(amount) FROM expenses')];
echo json_encode($result, JSON_THROW_ON_ERROR);
