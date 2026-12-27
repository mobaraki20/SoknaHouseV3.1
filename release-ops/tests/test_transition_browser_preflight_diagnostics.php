<?php
declare(strict_types=1);

/**
 * Focused source-level browser presentation regression for the existing
 * first-hop adapter. It exercises only synthetic diagnostic data and exits
 * before any update, backup, lifecycle or database operation.
 */
if (($argv[1] ?? '') === '--render-fixture') {
    $source = $argv[2] ?? '';
    if (!is_file($source)) throw new RuntimeException('source file missing');
    require $source;
    $class = 'Sokna\\PublicEdge\\FirstHop\\BrowserEntry';
    $reflection = new ReflectionClass($class);
    foreach (['diagnostics' => [], 'formReady' => false] as $name => $value) {
        $property = $reflection->getProperty($name);
        $property->setAccessible(true);
        $property->setValue(null, $value);
    }
    $method = $reflection->getMethod('humanResult');
    $method->setAccessible(true);
    $method->invoke(null, 409, 'public_update_preflight_failed', [
        'reason' => 'public_update_preflight_failed',
        'preflight' => ['environment' => ['checks' => [
            [
                'check_id' => 'first_hop_file_runtime',
                'status' => 'fail',
                'reason' => 'سازگاری اجرای PHP احراز نشد',
                'observed' => ['path' => '/tmp/fixture-private-path', 'pdo_message' => 'fixture-secret-password'],
            ],
            [
                'check_id' => 'database_profile',
                'status' => 'unknown',
                'reason' => 'عدم احراز دیتابیس مانع عملیات است',
                'observed' => ['reason_code' => 'pdo_sqlstate_28000', 'password' => 'fixture-secret-password'],
            ],
            [
                'check_id' => 'db_backup_key',
                'status' => 'fail',
                'reason_code' => 'db_backup_key_unavailable',
                'reason' => 'کلید پایدار موجود باید قابل استفاده باشد؛ کلید تازه ساخته نمی‌شود',
                'observed' => ['dsn' => 'mysql:host=fixture-private-host'],
            ],
            ['check_id' => 'already_passed', 'status' => 'pass', 'reason' => 'must-not-be-rendered'],
            ['check_id' => 'bad<script>', 'status' => 'fail', 'reason' => 'must-not-be-rendered'],
        ]]],
    ]);
}

$source = $argv[1] ?? '';
if ($source === '' || !is_file($source)) throw new RuntimeException('usage: php test_transition_browser_preflight_diagnostics.php <TransitionBrowserEntry.php>');
$process = proc_open(
    [PHP_BINARY, __FILE__, '--render-fixture', $source],
    [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
    $pipes
);
if (!is_resource($process)) throw new RuntimeException('could not start isolated renderer');
fclose($pipes[0]);
$html = stream_get_contents($pipes[1]);
$error = stream_get_contents($pipes[2]);
fclose($pipes[1]);
fclose($pipes[2]);
$status = proc_close($process);
if ($status !== 0 || !is_string($html) || $html === '') throw new RuntimeException('renderer failed: '.$error);

$mustContain = [
    '<dt>reason_code</dt><dd><code>public_update_preflight_failed</code></dd>',
    '<dt>first_hop_file_runtime</dt><dd><code>fail — رد شد</code></dd>',
    '<dt>first_hop_file_runtime_reason</dt><dd><code>سازگاری اجرای PHP احراز نشد</code></dd>',
    '<dt>database_profile</dt><dd><code>unknown — نامشخص</code></dd>',
    '<dt>database_profile_reason</dt><dd><code>عدم احراز دیتابیس مانع عملیات است</code></dd>',
    '<dt>db_backup_key_reason_code</dt><dd><code>db_backup_key_unavailable</code></dd>',
];
foreach ($mustContain as $needle) {
    if (!str_contains($html, $needle)) throw new RuntimeException('missing safe diagnostic: '.$needle);
}
foreach (['fixture-secret-password', 'fixture-private-path', 'fixture-private-host', 'pdo_message', 'mysql:host=', 'must-not-be-rendered', 'bad&lt;script&gt;'] as $forbidden) {
    if (str_contains($html, $forbidden)) throw new RuntimeException('unsafe or irrelevant diagnostic leaked: '.$forbidden);
}
if (!str_contains($html, 'public_update_preflight_failed')) throw new RuntimeException('overall reason code missing');
echo "PASS safe preflight reason_code is explicit\n";
echo "PASS FAIL and UNKNOWN remain distinct and Persian-readable\n";
echo "PASS static check reason and optional check reason_code are visible\n";
echo "PASS observed PDO/DSN/path/secret data and passing/invalid checks are omitted\n";
