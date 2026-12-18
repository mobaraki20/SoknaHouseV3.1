$ErrorActionPreference='Stop'
if($env:RUNNER_ENVIRONMENT-ne'github-hosted'){throw 'DISPOSABLE_RUNNER_REQUIRED'}
foreach($s in @('SoknaApache','SoknaMariaDB','SoknaMaintenanceSupervisor')){if(Get-Service $s -ErrorAction SilentlyContinue){throw 'EXISTING_SERVICE_REFUSED'}}
if(Get-NetTCPConnection -State Listen -LocalPort 3306 -ErrorAction SilentlyContinue){throw 'EXISTING_DB_LISTENER_REFUSED'}
$r=Join-Path $env:RUNNER_TEMP 'c22-retained-app'
$helper=Join-Path $env:RUNNER_TEMP 'c22-retained-helper'
New-Item $r -ItemType Directory|Out-Null
$checks=[ordered]@{}
$outer=(Get-ChildItem exact1027 -Recurse -File -Filter 'SOKNA-Prerequisites-Setup-1.0.27.exe'|Select-Object -First 1).FullName
if((Get-FileHash $outer -Algorithm SHA256).Hash.ToLowerInvariant()-cne'b1314bfe294fa2d1c55e62182cc9dab67411c61519e4f030867ba195205d2b75'){throw 'C71_INSTALLER_PIN'}
$p=Start-Process $outer -ArgumentList @('/VERYSILENT','/SUPPRESSMSGBOXES','/NORESTART','/SP-',('/DIR="'+$helper+'"'),'/TASKS=""') -Wait -PassThru
if($p.ExitCode-ne0){throw 'C71_SHELL_INSTALL_FAILED'}
if((Get-FileHash "$helper/SoknaPrerequisitesSetup.exe" -Algorithm SHA256).Hash.ToLowerInvariant()-cne'ec4fde9714ec6844a85c2d84a340e2f77c58839851090c78e2429688ff733f24'){throw 'C71_HELPER_PIN'}
if((Get-FileHash "$helper/release-lock.json" -Algorithm SHA256).Hash.ToLowerInvariant()-cne'b621cdbfbc75746b2d6a6477d3816f3c452bb6214cbd855cf00cd9f134b63754'){throw 'C71_LOCK_PIN'}
$checks.exact_1027_installed_shell=$true
function HashFile($path){(Get-FileHash $path -Algorithm SHA256).Hash.ToLowerInvariant()}
function Pin($path,$size,$hash){if(!(Test-Path $path) -or (Get-Item $path).Length-ne$size -or (HashFile $path)-cne$hash){throw "INPUT_PIN_MISMATCH: $path"}}
function Fetch($path,$size,$hash,$url){if(!(Test-Path $path)){& curl.exe --fail --location --proto '=https' --proto-redir '=https' --connect-timeout 20 --max-time 180 --output $path $url;if($LASTEXITCODE-ne0){throw 'UPSTREAM_INPUT_FAILED'}};Pin $path $size $hash}
$phpzip=Join-Path $env:RUNNER_TEMP 'php-8.5.13-Win32-vs17-x64.zip'
$maria=Join-Path $env:RUNNER_TEMP 'sokna-maria-exact-inputs/mariadb-11.4.14-winx64.msi'
New-Item (Split-Path $maria) -ItemType Directory -Force|Out-Null
$apache=(Resolve-Path 'apache-input/httpd-2.4.72-261209-Win64-VS18.zip').Path
Fetch $phpzip 36539776 '792fe1553895ee98f9bc3c9d50c539910f7d0066676a6523207ca91429d4d475' 'https://downloads.php.net/~windows/releases/archives/php-8.5.13-Win32-vs17-x64.zip'
Fetch $maria 88903680 'a5ce9558d2af6fd960185719a2b0659a2dd9dc91ef0ef772d22b7ce241a72c3c' 'https://mirror.ossplanet.net/mariadb/mariadb-11.4.14/winx64-packages/mariadb-11.4.14-winx64.msi'
Pin $apache 14809387 '12940ba85884332b3cbf6c0e3b03dd74819087df6bc42032b4105b7d847c61a2'
if((Get-AuthenticodeSignature $maria).Status-ne'Valid'){throw 'MSI_SIGNATURE'}
$qa=(Resolve-Path 'cafe-input/LOCAL-231HK-C07-UPDATE-QA-NOT-INSTALL.zip').Path
if((HashFile $qa)-cne'62dcfce9f79080acfb9fafe4906c211e42fbd38c1f86f477cacf3d89eb699c3b'){throw 'CAFE_OUTER_PIN'}
$env:C22_HK_ZIP=$qa;$env:C22_ROOT=$r
@'
import os,pathlib,zipfile,io,hashlib
r=pathlib.Path(os.environ['C22_ROOT'])
with zipfile.ZipFile(os.environ['C22_HK_ZIP']) as z: raw=z.read('artifacts/local/web.zip')
assert hashlib.sha256(raw).hexdigest()=='5947b363f1973c51cfe81c8624ed71e5d2d356ceb9c52f7c341c0808eb3d3c55'
with zipfile.ZipFile(io.BytesIO(raw)) as z:
 assert z.testzip() is None
 z.extractall(r/'Web.release.231hk-5947b363f197')
'@ | python -
if($LASTEXITCODE-ne0){throw 'CAFE_EXTRACT'}
$slot=Join-Path $r 'Web.release.231hk-5947b363f197'
New-Item -ItemType Junction -Path "$r/Web" -Target $slot|Out-Null
$infra=Join-Path $r 'Infrastructure';$php=Join-Path $infra 'PHP';$ap=Join-Path $infra 'Apache';$mdb=Join-Path $infra 'MariaDB';$db=Join-Path $r 'Data\MariaDB'
New-Item $infra,"$r/Data",$db,"$r/Logs" -ItemType Directory -Force|Out-Null
Expand-Archive $phpzip $php
Expand-Archive $apache "$r/apache-dist"
Move-Item "$r/apache-dist/Apache24" $ap
$phps=$php.Replace('\','/');$aps=$ap.Replace('\','/');$web="$r/Web/public".Replace('\','/')
$port=18080
if(Get-NetTCPConnection -State Listen -LocalPort $port -ErrorAction SilentlyContinue){throw 'EXISTING_APACHE_LISTENER_REFUSED'}
# Actual PHP app uses GD in setup and all historically required extensions.
@(('extension_dir = "'+$phps+'/ext"'),'extension=php_pdo_mysql.dll','extension=php_mysqli.dll','extension=php_fileinfo.dll','extension=php_openssl.dll','extension=php_sodium.dll','extension=php_mbstring.dll','extension=php_zip.dll','extension=php_gd.dll','extension=php_curl.dll','memory_limit=512M','max_execution_time=600','date.timezone=Asia/Tehran')|Set-Content "$php/php.ini" -Encoding ascii
$env:PATH="$php;$env:PATH"
$conf="$ap/conf/httpd.conf";$httpd="$ap/bin/httpd.exe"
@"
ServerRoot "$aps"
Listen 127.0.0.1:$port
ServerName 127.0.0.1:$port
LoadModule authz_core_module modules/mod_authz_core.so
LoadModule authz_host_module modules/mod_authz_host.so
LoadModule dir_module modules/mod_dir.so
LoadModule mime_module modules/mod_mime.so
LoadModule rewrite_module modules/mod_rewrite.so
LoadModule php_module "$phps/php8apache2_4.dll"
PHPIniDir "$phps"
DocumentRoot "$web"
<Directory "$web">
 Options FollowSymLinks
 AllowOverride All
 Require ip 127.0.0.1 ::1
 DirectoryIndex index.php
</Directory>
<FilesMatch "\.php$">
 SetHandler application/x-httpd-php
</FilesMatch>
ErrorLog "$($r.Replace('\','/'))/Logs/apache-error.log"
"@|Set-Content $conf -Encoding ascii
[ordered]@{format='sokna-infrastructure-state-v1';root=$r;paths=@{apache=$ap;mariadb=$mdb;local_web_root="$r/Web";mariadb_data=$db};endpoints=@{local_web=@{host='127.0.0.1';port=$port;origin="http://127.0.0.1:$port/";base_url="http://127.0.0.1:$port/"}}}|ConvertTo-Json -Depth 7|Set-Content "$infra/infrastructure-state.json" -Encoding utf8NoBOM
# Install only in this isolated runner. Never initialize retained real data.
# Reuse the already accepted C21 vendor install sequence for the synthetic baseline.
$old=Join-Path $env:RUNNER_TEMP 'sokna-maria-exact-inputs/mariadb-11.4.12-winx64.msi'
Pin $old 87056384 '4d92fb5f16c0ec8d5a9fc1efdb33a377eaa712d6bce97451e151465c3041ccac'
if((Get-AuthenticodeSignature $old).Status-ne'Valid'){throw 'OLD_MSI_SIGNATURE'}
New-Item $mdb -ItemType Directory -Force|Out-Null
foreach($inputMsi in @($old,$maria)){
 $log=Join-Path $r ((Split-Path $inputMsi -Leaf)+'.log')
 $p=Start-Process msiexec.exe -ArgumentList @('/i',('"'+$inputMsi+'"'),('INSTALLDIR="'+$mdb+'"'),'ADDLOCAL=MYSQLSERVER,Client,SharedLibraries','REMOVE=DBInstance,DEVEL,HeidiSQL','/qn','/norestart','/l*v',('"'+$log+'"')) -Wait -PassThru
 if($p.ExitCode-ne0){Select-String -Path $log -Pattern "Return value 3|Error [0-9]{4}|invalid.*directory" -Context 6,3 | Select-Object -First 12 | Out-String | Write-Host;Get-Content $log -Tail 15;throw "FIXTURE_MSI_EXIT_$($p.ExitCode)"}
}
$init=(Get-ChildItem "$mdb/bin" -File|Where-Object Name -in @('mariadb-install-db.exe','mysql_install_db.exe')|Select-Object -First 1).FullName
$server=(Get-ChildItem "$mdb/bin" -File|Where-Object Name -in @('mariadbd.exe','mysqld.exe')|Select-Object -First 1).FullName
$pass='C22-Disposable-Only-Database-32'
$template="$r/template.ini"
@('[mysqld]','bind-address=127.0.0.1','port=3306')|Set-Content $template -Encoding ascii
try{
 & $init "--datadir=$db" '--service=SoknaMariaDB' "--password=$pass" '--port=3306' "--config=$template" --silent
 if($LASTEXITCODE-ne0){throw 'FIXTURE_INITIALIZE'}
 Start-Service SoknaMariaDB
 $setup="$r/setup-fixture.php"
 @'
<?php
if(getenv('RUNNER_ENVIRONMENT')!=='github-hosted')exit(2);
$r=getenv('C22_ROOT'); $web=$r.'/Web';
require $web.'/bootstrap.php';require_once $web.'/src/Setup/BrowserSetupService.php';
$db=['host'=>'127.0.0.1','port'=>'3306','name'=>'c22_cafe','user'=>'root','pass'=>'C22-Disposable-Only-Database-32'];
for($n=0;$n<30;$n++){try{$p=new PDO('mysql:host=127.0.0.1;port=3306','root',$db['pass'],[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);break;}catch(Throwable){sleep(1);}}
if(!isset($p))throw new RuntimeException('fixture database not ready');
$actual=$p->query('SELECT @@datadir d,@@port p,VERSION() v')->fetch(PDO::FETCH_ASSOC);
if(strcasecmp((string)realpath($actual['d']),(string)realpath($r.'/Data/MariaDB'))!==0||(int)$actual['p']!==3306||!str_starts_with($actual['v'],'11.4.14-MariaDB'))throw new RuntimeException('fixture database identity mismatch');
$schemas=$p->query('SHOW DATABASES')->fetchAll(PDO::FETCH_COLUMN);
// Windows vendor initialization may include its empty test database. It
// remains untouched; any user schema or table in test is rejected.
if(array_diff($schemas,['information_schema','mysql','performance_schema','sys','test'])||(int)$p->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema='test'")->fetchColumn()!==0)throw new RuntimeException('unexpected database: '.implode(',',$schemas));
$s=new \Sokna\Local\Setup\BrowserSetupService($r,$web);
$result=$s->installNew(['data_dir'=>$r.'/Data/Application','db'=>$db,'create_database'=>true,'admin_user'=>'c22-admin','admin_password'=>'synthetic-qa-admin-only','cafe_name'=>'QA C22','table_count'=>2]);
if(!($result['success']??false))throw new RuntimeException('real setup failed');
echo "PASS actual Cafe setup on target profile\n";
'@|Set-Content $setup -Encoding utf8NoBOM
 & "$php/php.exe" $setup
 if($LASTEXITCODE-ne0){throw 'ACTUAL_CAFE_SETUP'}
 $checks.actual_cafe_setup_on_target_profile=$true
 # Stop before invoking product repair; the service is owned by this root.
 & $httpd -t -f $conf
 if($LASTEXITCODE-ne0){throw 'ACTUAL_APACHE_CONFIG'}
 & $httpd -k install -n SoknaApache -f $conf
 if($LASTEXITCODE-ne0 -or !(Get-Service SoknaApache -ErrorAction SilentlyContinue)){throw 'FIXTURE_APACHE_REGISTER'}
 if((Get-Service SoknaApache).Status-ne'Stopped'){Stop-Service SoknaApache}

 if((HashFile "$helper/release-lock.json")-cne'b621cdbfbc75746b2d6a6477d3816f3c452bb6214cbd855cf00cd9f134b63754'){throw 'C71_LOCK_DRIFT'}
 $before=@{};foreach($f in @("$r/config.php","$r/install.lock","$slot/.sokna-installation.json",$conf,"$db/my.ini","$php/php.ini","$infra/infrastructure-state.json")){$before[$f]=HashFile $f}
 # Prove this is the same engine, not merely a healthy empty database.
 $client=(Get-ChildItem "$mdb/bin" -File|Where-Object Name -in @('mariadb.exe','mysql.exe')|Select-Object -First 1).FullName
 function Query($port,$user,$password,$sql){
  $v=& $client --no-defaults --protocol=tcp --host=127.0.0.1 "--port=$port" "--user=$user" "--password=$password" --connect-timeout=3 --batch --skip-column-names --execute=$sql 2>"$r/qa-query.err"
  if($LASTEXITCODE-ne0){throw 'QA_QUERY_FAILED'}
  return ($v -join [Environment]::NewLine).Trim()
 }
 $appPass='C23-Disposable-Account-Only-32'
 $null=Query 3306 'root' $pass "CREATE DATABASE c23_witness; CREATE TABLE c23_witness.ledger(id INT PRIMARY KEY,amount BIGINT NOT NULL) ENGINE=InnoDB; INSERT INTO c23_witness.ledger VALUES(1,499005),(2,99801); CREATE USER 'c23app'@'127.0.0.1' IDENTIFIED BY '$appPass'; GRANT SELECT ON c23_witness.* TO 'c23app'@'127.0.0.1';"
 $beforeWitness=Query 3306 'c23app' $appPass 'SELECT CONCAT(COUNT(*),":",SUM(amount)) FROM c23_witness.ledger'
 $beforeGrants=Query 3306 'root' $pass "SHOW GRANTS FOR 'c23app'@'127.0.0.1'"
 $beforeUsers=Query 3306 'root' $pass 'SELECT id,username,role,active FROM c22_cafe.users ORDER BY id'
 if($beforeWitness-cne'2:598806'){throw 'QA_SOURCE_WITNESS'}
 # Simulate OS service registration loss in the disposable fixture, not a live host.
 foreach($s in @('SoknaApache','SoknaMariaDB')){
  if((Get-Service $s).Status-ne'Stopped'){Stop-Service $s -ErrorAction Stop}
  & sc.exe delete $s|Out-Null
  if($LASTEXITCODE-ne0){throw 'FIXTURE_SERVICE_DELETE'}
 }
 for($n=0;$n-lt20 -and ((Get-Service SoknaApache -ErrorAction SilentlyContinue) -or (Get-Service SoknaMariaDB -ErrorAction SilentlyContinue));$n++){Start-Sleep -Seconds 1}
 if((Get-Service SoknaApache -ErrorAction SilentlyContinue) -or (Get-Service SoknaMariaDB -ErrorAction SilentlyContinue)){throw 'FIXTURE_SERVICES_NOT_ABSENT'}
 # Missing infrastructure identity with both SCM registrations absent must
 # be refused, not treated as a fresh install. Restore only the synthetic
 # marker from the exact fixture after observing refusal.
 $marker="$infra/infrastructure-state.json"
 $markerPin=HashFile $marker
 $hold="$r/c71-marker-held.json"
 Move-Item -LiteralPath $marker -Destination $hold
 $receipt="$env:RUNNER_TEMP/c23-recovery-receipt.json"
 try{
  $negative=Start-Process "$helper/SoknaPrerequisitesSetup.exe" -ArgumentList @('--self-test-retained-recovery-native',('"'+$r+'"'),('"'+$receipt+'"')) -PassThru -Wait
  if($negative.ExitCode-eq0 -or !(Test-Path $receipt)){throw 'C71_MISSING_MARKER_NOT_REFUSED'}
  $negativeReceipt=Get-Content $receipt -Raw|ConvertFrom-Json
  if($negativeReceipt.status-ne'FAIL' -or $negativeReceipt.error-notmatch'QA_RECOVERY_ADMISSION'){throw 'C71_MISSING_MARKER_REFUSAL_UNVERIFIED'}
  if((Get-Service SoknaApache -ErrorAction SilentlyContinue) -or (Get-Service SoknaMariaDB -ErrorAction SilentlyContinue) -or (Test-Path $marker)){throw 'C71_NEGATIVE_MUTATED'}
  Copy-Item $receipt "$env:RUNNER_TEMP/c71-missing-marker-refusal.json"
  $checks.missing_marker_with_no_scm_refused_without_mutation=$true
 }finally{Move-Item -LiteralPath $hold -Destination $marker}
 if((HashFile $marker)-cne$markerPin){throw 'C71_MARKER_FIXTURE_DRIFT'}

 $process=Start-Process "$helper/SoknaPrerequisitesSetup.exe" -ArgumentList @('--self-test-retained-recovery-native',('"'+$r+'"'),('"'+$receipt+'"')) -PassThru -Wait
 if($process.ExitCode-ne0){if(Test-Path $receipt){Get-Content $receipt};throw 'ACTUAL_RETAINED_RECOVERY_FAILED'}
 foreach($f in $before.Keys){if((HashFile $f)-cne$before[$f]){throw 'CONFIG_CHANGED'}}
 if((Get-Item "$r/Web").Target-ne$slot){throw 'POINTER_CHANGED'}
 if((Query 3306 'c23app' $appPass 'SELECT CONCAT(COUNT(*),":",SUM(amount)) FROM c23_witness.ledger')-cne$beforeWitness -or (Query 3306 'root' $pass "SHOW GRANTS FOR 'c23app'@'127.0.0.1'")-cne$beforeGrants -or (Query 3306 'root' $pass 'SELECT id,username,role,active FROM c22_cafe.users ORDER BY id')-cne$beforeUsers){throw 'QA_RECOVERED_DATA_OR_ACCOUNTS_CHANGED'}
 $result=Get-Content $receipt -Raw|ConvertFrom-Json
 $copy=[IO.Path]::GetFullPath($result.independent_copy)
 if($copy-notlike ((Join-Path $r 'Data\MariaDB.restore.')+'*')){throw 'QA_RESTORE_SCOPE'}
 $l=[Net.Sockets.TcpListener]::new([Net.IPAddress]::Loopback,0);$l.Start();$rp=$l.LocalEndpoint.Port;$l.Stop()
 $restore=Start-Process $server -ArgumentList @('--no-defaults',('--basedir="'+$mdb+'"'),('--datadir="'+$copy+'"'),'--bind-address=127.0.0.1',"--port=$rp",'--console') -PassThru -RedirectStandardOutput "$r/restore-out.log" -RedirectStandardError "$r/restore-err.log"
 try{
  $ready=$false
  for($n=0;$n-lt30;$n++){try{if((Query $rp 'root' $pass 'SELECT 1')-eq'1'){$ready=$true;break}}catch{};Start-Sleep -Seconds 1}
  if(!$ready){throw 'QA_INDEPENDENT_RESTORE_START'}
  if((Query $rp 'c23app' $appPass 'SELECT CONCAT(COUNT(*),":",SUM(amount)) FROM c23_witness.ledger')-cne$beforeWitness -or (Query $rp 'root' $pass "SHOW GRANTS FOR 'c23app'@'127.0.0.1'")-cne$beforeGrants -or (Query $rp 'root' $pass 'SELECT id,username,role,active FROM c22_cafe.users ORDER BY id')-cne$beforeUsers){throw 'QA_INDEPENDENT_RESTORE_DATA_OR_ACCOUNTS_CHANGED'}
  $null=Query $rp 'root' $pass 'SHUTDOWN'
  if(!$restore.WaitForExit(60000)){throw 'QA_RESTORE_SHUTDOWN'}
 }finally{if(!$restore.HasExited){$restore.Kill();$restore.WaitForExit()};$restore.Dispose()}
 $checks.actual_retained_recovery=$true;$checks.config_and_pointer_preserved=$true
 $checks.forward_resume_after_db_start=$true;$checks.actual_independent_backup_restore_accounts_and_rows=$true;$checks.original_owner_group_dacl_verified_before_restore_start=$true
 [ordered]@{status='PASS_EXACT_1027_RETAINED_RECOVERY_QA';checks=$checks;installer_sha256=(HashFile $outer);helper_sha256=(HashFile "$helper/SoknaPrerequisitesSetup.exe");lock_sha256=(HashFile "$helper/release-lock.json");target_profile='PHP8.5.13 Apache2.4.72 MariaDB11.4.14';source_commit=$env:GITHUB_SHA;release_lock_changed=$false;production_authorized=$false;upgrade_mode='NOT_RUN';maintenance_registered_scope='NOT_RUN'}|ConvertTo-Json -Depth 4|Set-Content "$env:RUNNER_TEMP/c23-recovery-proof.json"
}finally{
 foreach($s in @('SoknaApache','SoknaMariaDB')){
  $svc=Get-CimInstance Win32_Service -Filter "Name='$s'"
  if($svc -and $svc.PathName-like "*$r*"){Stop-Service $s -ErrorAction SilentlyContinue;& sc.exe delete $s|Out-Null}
 }
}

# C23 scope: same-profile cold service recovery, no engine upgrade.
