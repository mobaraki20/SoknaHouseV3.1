<?php
declare(strict_types=1);
// Independent product-component regression; never release qualification.
// Only disposable Linux CI, synthetic data and a loopback service.
if (getenv('GITHUB_ACTIONS') !== 'true' || getenv('RUNNER_OS') !== 'Linux' || getenv('SOKNA_BACKUP_FIXTURE') !== 'YES') {
    throw new RuntimeException('Disposable CI only');
}
$root = dirname(__DIR__, 2).'/apps/local';
foreach (['src/Core/Observability.php','src/Domain/Recovery/RecoveryException.php','src/Domain/PublicEdge/PublicAuthorityStateService.php','src/Domain/Recovery/BusinessBackupService.php'] as $p) {
    require_once $root.'/'.$p;
    echo 'source '.$p.' '.hash_file('sha256',$root.'/'.$p).PHP_EOL;
}
use Sokna\Local\Core\Observability;
use Sokna\Local\Domain\Recovery\BusinessBackupService;
use Sokna\Local\Domain\Recovery\RecoveryException;
function check(bool $ok, string $label): void {
    if (!$ok) throw new RuntimeException('FAIL '.$label);
    echo 'PASS '.$label.PHP_EOL;
}
function reject(callable $fn, string $label, ?string $code=null): void {
    try { $fn(); } catch (RecoveryException $e) {
        check($code===null || $e->errorCode===$code,$label);
        return;
    }
    throw new RuntimeException('Expected rejection '.$label);
}
$pdoOptions=[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_EMULATE_PREPARES=>false];
$dsn='mysql:host=127.0.0.1;port=3306;charset=utf8mb4';
$admin=new PDO($dsn,'root','fixture-db-only',$pdoOptions);
check(str_contains(strtolower((string)$admin->query('SELECT VERSION()')->fetchColumn()),'11.4.'),'MariaDB 11.4 fixture');
$prefix='sokna_backup_fixture_'.bin2hex(random_bytes(6));
$sourceDb=$prefix.'_s';$targetDb=$prefix.'_t';
$tmp=rtrim((string)getenv('RUNNER_TEMP'),'/').'/'.$prefix;
if (!mkdir($tmp,0700) || !mkdir($tmp.'/source',0700) || !mkdir($tmp.'/target',0700)) throw new RuntimeException('Fixture directories');
$created=[];
try {
    foreach ([$sourceDb,$targetDb] as $db) {
        $admin->exec('CREATE DATABASE '.$db.' CHARACTER SET utf8mb4');
        $created[]=$db;
    }
    $source=new PDO($dsn.';dbname='.$sourceDb,'root','fixture-db-only',$pdoOptions);
    $target=new PDO($dsn.';dbname='.$targetDb,'root','fixture-db-only',$pdoOptions);
    foreach ([$source,$target] as $pdo) {
        $pdo->exec('CREATE TABLE schema_migrations(version VARCHAR(100) PRIMARY KEY) ENGINE=InnoDB');
        $pdo->exec("INSERT INTO schema_migrations VALUES('fixture_0001')");
        $pdo->exec('CREATE TABLE settings(setting_key VARCHAR(100) PRIMARY KEY,setting_value TEXT NOT NULL) ENGINE=InnoDB');
        $pdo->exec('CREATE TABLE users(id INT PRIMARY KEY,display_name VARCHAR(100)) ENGINE=InnoDB');
        $pdo->exec('CREATE TABLE orders(id INT PRIMARY KEY,user_id INT NOT NULL,total DECIMAL(12,2),FOREIGN KEY(user_id) REFERENCES users(id)) ENGINE=InnoDB');
    }
    $source->exec("INSERT INTO settings VALUES('installation.id','fixture-source'),('fixture.preference','synthetic')");
    $source->exec("INSERT INTO users VALUES(1,'Synthetic user')");
    $source->exec("INSERT INTO orders VALUES(10,1,123.45),(11,1,67.89)");
    $snapshot=static fn(PDO $p):array=>[$p->query('SELECT * FROM users ORDER BY id')->fetchAll(PDO::FETCH_ASSOC),$p->query('SELECT * FROM orders ORDER BY id')->fetchAll(PDO::FETCH_ASSOC)];
    $before=$snapshot($source);
    $src=new BusinessBackupService($source,new Observability($tmp.'/source'),'fixture-source');
    $dst=new BusinessBackupService($target,new Observability($tmp.'/target'),'fixture-target');
    $pass='synthetic-ci-passphrase-not-a-user-secret';
    $file=$tmp.'/fixture.skbf';
    $meta=$src->createEncrypted($file,$pass);
    check(is_file($file)&&hash_file('sha256',$file)===$meta['sha256'],'encrypted product backup and digest');
    $inspect=$dst->inspectEncrypted($file,$pass);
    check($inspect['stream_verified']===true&&$inspect['target_ready']===true&&$inspect['snapshot_consistency']==='innodb-repeatable-read-single-transaction-v1','verified backup stream and empty target');
    check($snapshot($source)===$before,'source unchanged by create and inspect');
    reject(fn()=>$dst->inspectEncrypted($file,'synthetic-wrong-passphrase'),'wrong passphrase denied');
    $bad=$tmp.'/corrupt.skbf';$bytes=file_get_contents($file);$bytes[strlen($bytes)-1]=chr(ord($bytes[strlen($bytes)-1])^1);file_put_contents($bad,$bytes);
    reject(fn()=>$dst->restoreEncryptedToEmptyTarget($bad,$pass),'corrupted backup rejected');
    check($snapshot($target)===[[],[]],'failed restore leaves target empty');
    $restored=$dst->restoreEncryptedToEmptyTarget($file,$pass);
    check($restored['restored']===true&&$snapshot($target)===$before,'real product restore exact synthetic rows');
    check($target->query("SELECT setting_value FROM settings WHERE setting_key='installation.id'")->fetchColumn()==='fixture-target','destination identity preserved');
    check($snapshot($source)===$before,'independent restore source unchanged');
    $targetBefore=$snapshot($target);
    reject(fn()=>$dst->restoreEncryptedToEmptyTarget($file,$pass),'nonempty target rejected','target_not_empty');
    check($snapshot($target)===$targetBefore,'nonempty target preserved');
    $source->exec('CREATE TABLE fixture_nontransactional(id INT) ENGINE=MyISAM');
    reject(fn()=>$src->createEncrypted($tmp.'/must-not-exist.skbf',$pass),'nontransactional table rejected','backup_engine_not_transactional');
    check(!file_exists($tmp.'/must-not-exist.skbf'),'no incomplete backup published');
    echo "PASS: independent synthetic product-component regression only; Windows, installed panel and release qualification NOT_RUN\n";
} finally {
    foreach ($created as $db) $admin->exec('DROP DATABASE '.$db);
}
