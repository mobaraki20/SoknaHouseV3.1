<?php
declare(strict_types=1);
// Independent media + MariaDB product-component regression.
// Disposable synthetic fixture; no Local installer, release set, private data or release authority.
if (getenv('GITHUB_ACTIONS') !== 'true' || getenv('RUNNER_OS') !== 'Linux' || getenv('SOKNA_BACKUP_FIXTURE') !== 'YES') {
    throw new RuntimeException('Disposable CI only');
}
$root=dirname(__DIR__,2).'/apps/local';
foreach (['src/Core/Observability.php','src/Core/Migrations.php','src/Domain/Recovery/RecoveryException.php','src/Domain/PublicEdge/PublicAuthorityStateService.php','src/Domain/Recovery/BusinessBackupService.php'] as $p) {
    require_once $root.'/'.$p;
    echo 'source '.$p.' '.hash_file('sha256',$root.'/'.$p).PHP_EOL;
}
use Sokna\Local\Core\Observability;
use Sokna\Local\Core\Migrations;
use Sokna\Local\Domain\Recovery\BusinessBackupService;
use Sokna\Local\Domain\Recovery\RecoveryException;
function check(bool $ok,string $label):void {
    if (!$ok) throw new RuntimeException('FAIL '.$label);
    echo 'PASS '.$label.PHP_EOL;
}
function reject(callable $fn,string $code,string $label):void {
    try {$fn();} catch (RecoveryException $e) {
        check($e->errorCode===$code,$label.' ('.$e->errorCode.')');
        return;
    }
    throw new RuntimeException('Expected rejection '.$label);
}
function chunk(string $name,string $bytes):string {
    return pack('N',strlen($bytes)).$name.$bytes.pack('N',crc32($name.$bytes));
}
function fixturePng(int $w,int $h):string {
    $data='';
    for($i=0;$i<$h;$i++) $data.="\0".random_bytes($w*3);
    return "\x89PNG\r\n\x1a\n".chunk('IHDR',pack('NNCCCCC',$w,$h,8,2,0,0,0)).chunk('IDAT',gzcompress($data,6)).chunk('IEND','');
}
$ddl=[];
foreach(['0023_g4_guest_content_platform.sql','0035_guest_media_focal_crop.sql'] as $name){
    $p=$root.'/database/migrations/'.$name;
    echo 'source database/migrations/'.$name.' '.hash_file('sha256',$p).PHP_EOL;
    foreach(Migrations::splitStatements(file_get_contents($p)) as $stmt) {
        if(preg_match('/^(?:CREATE TABLE IF NOT EXISTS guest_media_(?:assets|derivatives)\s*\(|ALTER TABLE guest_media_assets\s)/i',ltrim($stmt))) $ddl[]=$stmt;
    }
}
check(count($ddl)===3,'exact source media table DDL and focal columns selected');
$options=[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_EMULATE_PREPARES=>false];
$dsn='mysql:host=127.0.0.1;port=3306;charset=utf8mb4';
$admin=new PDO($dsn,'root','fixture-db-only',$options);
check(str_contains(strtolower((string)$admin->query('SELECT VERSION()')->fetchColumn()),'11.4.'),'MariaDB 11.4 media fixture');
$prefix='sokna_media_fixture_'.bin2hex(random_bytes(6));
$tmp=rtrim((string)getenv('RUNNER_TEMP'),'/').'/'.$prefix;
if (!mkdir($tmp,0700)||!mkdir($tmp.'/source',0700)||!mkdir($tmp.'/target',0700)) throw new RuntimeException('Fixture directories');
$created=[];
try {
    foreach ([$prefix.'_s',$prefix.'_t'] as $db) {
        $admin->exec('CREATE DATABASE '.$db.' CHARACTER SET utf8mb4');
        $created[]=$db;
    }
    $source=new PDO($dsn.';dbname='.$created[0],'root','fixture-db-only',$options);
    $target=new PDO($dsn.';dbname='.$created[1],'root','fixture-db-only',$options);
    foreach([$source,$target] as $pdo) {
        $pdo->exec('CREATE TABLE schema_migrations(version VARCHAR(160) PRIMARY KEY) ENGINE=InnoDB');
        $pdo->exec("INSERT INTO schema_migrations VALUES('fixture_media_0023'),('fixture_media_0035')");
        $pdo->exec('CREATE TABLE settings(setting_key VARCHAR(100) PRIMARY KEY,setting_value TEXT NOT NULL) ENGINE=InnoDB');
        $pdo->exec('CREATE TABLE users(id INT UNSIGNED PRIMARY KEY,display_name VARCHAR(100)) ENGINE=InnoDB');
        foreach($ddl as $stmt) $pdo->exec($stmt);
    }
    $source->exec("INSERT INTO settings VALUES('installation.id','media-source')");
    $source->exec("INSERT INTO users VALUES(1,'Synthetic media owner')");
    $original=fixturePng(512,512);$thumb=fixturePng(32,32);
    check(strlen($original)>262144,'multi-chunk original image fixture');
    $rel1='original/fixture.png';$rel2='derivative/fixture-thumb.png';
    $srcRoot=$tmp.'/source/guest-media';$dstRoot=$tmp.'/target/guest-media';
    mkdir($srcRoot.'/original',0700,true);mkdir($srcRoot.'/derivative',0700,true);
    file_put_contents($srcRoot.'/'.$rel1,$original);file_put_contents($srcRoot.'/'.$rel2,$thumb);
    $stmt=$source->prepare("INSERT INTO guest_media_assets(id,media_key,sha256,mime,extension,byte_size,width_px,height_px,original_name,alt_text,original_relpath,focal_x,focal_y,created_by_user_id) VALUES(1,'synthetic-image',?,'image/png','png',?,512,512,'fixture.png','fixture',?,0.25000,0.75000,1)");
    $stmt->execute([hash('sha256',$original),strlen($original),$rel1]);
    $stmt=$source->prepare("INSERT INTO guest_media_derivatives(media_id,variant_key,sha256,mime,extension,byte_size,width_px,height_px,path_relpath,processor) VALUES(1,'thumb',?,'image/png','png',?,32,32,?,'fixture')");
    $stmt->execute([hash('sha256',$thumb),strlen($thumb),$rel2]);
    $snapshot=static fn(PDO $p):array=>[$p->query('SELECT * FROM guest_media_assets ORDER BY id')->fetchAll(PDO::FETCH_ASSOC),$p->query('SELECT * FROM guest_media_derivatives ORDER BY media_id,variant_key')->fetchAll(PDO::FETCH_ASSOC)];
    $before=$snapshot($source);
    $src=new BusinessBackupService($source,new Observability($tmp.'/source'),'media-source');
    $dst=new BusinessBackupService($target,new Observability($tmp.'/target'),'media-target');
    $pass='synthetic-media-fixture-passphrase';
    // Catalog references must match actual media bytes, and no incomplete artifact is delivered.
    unlink($srcRoot.'/'.$rel2);
    reject(fn()=>$src->createEncrypted($tmp.'/missing.skbf',$pass),'backup_media_incomplete','missing derivative refused');
    check(!file_exists($tmp.'/missing.skbf'),'no artifact on missing media');
    file_put_contents($srcRoot.'/'.$rel2,$thumb.'changed');
    reject(fn()=>$src->createEncrypted($tmp.'/changed.skbf',$pass),'backup_media_incomplete','changed derivative refused');
    check(!file_exists($tmp.'/changed.skbf'),'no artifact on changed media');
    file_put_contents($srcRoot.'/'.$rel2,$thumb);
    $lock=fopen($tmp.'/source/.guest-media-write.lock','c+');
    if($lock===false||!flock($lock,LOCK_EX|LOCK_NB))throw new RuntimeException('fixture lock');
    try{reject(fn()=>$src->createEncrypted($tmp.'/busy.skbf',$pass),'media_busy','concurrent media write excluded');}finally{fclose($lock);}
    check(!file_exists($tmp.'/busy.skbf'),'no artifact during concurrent media write');
    $file=$tmp.'/media.skbf';$createdBackup=$src->createEncrypted($file,$pass);
    check(hash_file('sha256',$file)===$createdBackup['sha256'],'encrypted backup includes media stream');
    $inspect=$dst->inspectEncrypted($file,$pass);
    check($inspect['target_ready']===true&&$inspect['stream_verified']===true&&count($inspect['media_files'])===2,'two media files verified in encrypted stream');
    $listed=array_column($inspect['media_files'],'sha256','path');
    check(($listed[$rel1]??null)===hash('sha256',$original)&&($listed[$rel2]??null)===hash('sha256',$thumb),'stream media hashes match originals');
    $target->exec("DELETE FROM schema_migrations WHERE version='fixture_media_0035'");
    $old=$dst->inspectEncrypted($file,$pass);
    check($old['target_ready']===false&&$old['target_issue']['code']==='schema_incompatible','older target schema rejected');
    check($snapshot($target)===[[],[]]&&!file_exists($dstRoot),'older target remains unchanged');
    $target->exec("INSERT INTO schema_migrations VALUES('fixture_media_0035')");
    mkdir($dstRoot,0700,true);file_put_contents($dstRoot.'/keep.png',$thumb);
    $notEmpty=$dst->inspectEncrypted($file,$pass);
    check($notEmpty['target_ready']===false&&$notEmpty['target_issue']['code']==='restore_media_not_empty','existing destination media rejected');
    reject(fn()=>$dst->restoreEncryptedToEmptyTarget($file,$pass),'restore_media_not_empty','restore cannot overwrite existing media');
    check(hash_file('sha256',$dstRoot.'/keep.png')===hash('sha256',$thumb)&&$snapshot($target)===[[],[]],'rejected restore preserves destination media and rows');
    unlink($dstRoot.'/keep.png');
    $result=$dst->restoreEncryptedToEmptyTarget($file,$pass);
    check($result['restored']===true&&$result['media_included']===true&&$result['media_file_count']===2,'real restore of two media files');
    check($snapshot($target)===$before,'exact media catalog rows and focal coordinates restored');
    check(hash_file('sha256',$dstRoot.'/'.$rel1)===hash('sha256',$original)&&hash_file('sha256',$dstRoot.'/'.$rel2)===hash('sha256',$thumb),'original and derivative exact bytes restored');
    check($snapshot($source)===$before&&hash_file('sha256',$srcRoot.'/'.$rel1)===hash('sha256',$original)&&hash_file('sha256',$srcRoot.'/'.$rel2)===hash('sha256',$thumb),'source database and media unchanged');
    check($target->query("SELECT setting_value FROM settings WHERE setting_key='installation.id'")->fetchColumn()==='media-target','destination identity preserved');
    echo "PASS: independent media and database regression only; full migration catalog, Windows, installed panel and release qualification NOT_RUN\n";
} finally {
    foreach($created as $db) $admin->exec('DROP DATABASE '.$db);
}
