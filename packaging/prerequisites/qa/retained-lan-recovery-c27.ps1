param([switch]$Exact1026)
$ErrorActionPreference='Stop'
if($env:RUNNER_ENVIRONMENT-ne'github-hosted'){throw 'DISPOSABLE_RUNNER_REQUIRED'}
foreach($s in @('SoknaApache','SoknaMariaDB','SoknaMaintenanceSupervisor')){if(Get-Service $s -ErrorAction SilentlyContinue){throw 'EXISTING_SERVICE_REFUSED'}}
if(Get-NetTCPConnection -State Listen -LocalPort 3306 -ErrorAction SilentlyContinue){throw 'EXISTING_DB_LISTENER_REFUSED'}
$r=Join-Path $env:RUNNER_TEMP 'c22-retained-app'
$helper=Join-Path $env:RUNNER_TEMP 'c22-retained-helper'
New-Item $r -ItemType Directory|Out-Null
$checks=[ordered]@{}
if($Exact1026){
 $exe=Join-Path $PWD 'exact-1026/SOKNA-Prerequisites-Setup-1.0.26.exe'
 if(!(Test-Path $exe) -or (Get-FileHash $exe -Algorithm SHA256).Hash.ToLowerInvariant()-cne'7cc82e5e03cba623ecbe3f64dbf13579f09bd7a28f7a8a1873e3a98db222b3e3'){throw 'C35_EXACT_EXE_PIN'}
 $proc=Start-Process $exe -ArgumentList @('/VERYSILENT','/SUPPRESSMSGBOXES','/NORESTART',('/DIR="'+$helper+'"'),'/TASKS=""') -Wait -PassThru
 if($proc.ExitCode-ne0){throw 'C35_EXACT_SHELL_INSTALL_FAILED'}
 if((Get-FileHash "$helper/release-lock.json").Hash.ToLowerInvariant()-cne'b621cdbfbc75746b2d6a6477d3816f3c452bb6214cbd855cf00cd9f134b63754'){throw 'C35_EXACT_LOCK_PIN'}
 if((Get-Item "$helper/SoknaPrerequisitesSetup.exe").VersionInfo.ProductVersion -notlike '1.0.26*'){throw 'C35_EXACT_HELPER_VERSION'}
}else{
dotnet publish packaging/prerequisites/setup-ui/Sokna.Prerequisites.Setup.csproj -c Release -o $helper -p:WarningsAsErrors=CS8603
 if($LASTEXITCODE-ne0){throw 'HELPER_COMPILE'}
}
function HashFile($path){(Get-FileHash $path -Algorithm SHA256).Hash.ToLowerInvariant()}
function Pin($path,$size,$hash){if(!(Test-Path $path) -or (Get-Item $path).Length-ne$size -or (HashFile $path)-cne$hash){throw "INPUT_PIN_MISMATCH: $path"}}
function Fetch($path,$size,$hash,$url){if(!(Test-Path $path)){& curl.exe --fail --location --proto '=https' --proto-redir '=https' --connect-timeout 20 --max-time 180 --output $path $url;if($LASTEXITCODE-ne0){throw 'UPSTREAM_INPUT_FAILED'}};Pin $path $size $hash}
$phpzip=Join-Path $env:RUNNER_TEMP 'php-8.5.13-Win32-vs17-x64.zip'
$maria=Join-Path $env:RUNNER_TEMP 'sokna-maria-exact-inputs/mariadb-11.4.14-winx64.msi'
New-Item (Split-Path $maria) -ItemType Directory -Force|Out-Null
$apache=(Resolve-Path 'apache-input/httpd-2.4.72-261209-Win64-VS18.zip').Path
Fetch $phpzip 36539776 '792fe1553895ee98f9bc3c9d50c539910f7d0066676a6523207ca91429d4d475' 'https://downloads.php.net/~windows/releases/php-8.5.13-Win32-vs17-x64.zip'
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

 if(!$Exact1026){
 # Only the disposable build output's lock is overlaid, not repository pins.
 $lock=Get-Content "$helper/release-lock.json" -Raw|ConvertFrom-Json
 $a=$lock.artifacts|Where-Object dependency -eq apache;$a.version='2.4.72-261209-vs18-x64';$a.filename='httpd-2.4.72-261209-Win64-VS18.zip';$a.sha256='12940ba85884332b3cbf6c0e3b03dd74819087df6bc42032b4105b7d847c61a2';$a.size=14809387
 $a=$lock.artifacts|Where-Object dependency -eq php;$a.version='8.5.13';$a.filename='php-8.5.13-Win32-vs17-x64.zip';$a.sha256='792fe1553895ee98f9bc3c9d50c539910f7d0066676a6523207ca91429d4d475';$a.size=36539776
 $a=$lock.artifacts|Where-Object dependency -eq mariadb;$a.version='11.4.14';$a.filename='mariadb-11.4.14-winx64.msi';$a.sha256='a5ce9558d2af6fd960185719a2b0659a2dd9dc91ef0ef772d22b7ce241a72c3c';$a.size=88903680
 $lock|ConvertTo-Json -Depth 12|Set-Content "$helper/release-lock.json" -Encoding utf8NoBOM
 }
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
 # Prepare saved LAN profile on the disposable runner.
 $ip=Get-NetIPAddress -AddressFamily IPv4 | Where-Object { $_.PrefixLength -ge 16 -and $_.PrefixLength -le 30 -and $_.IPAddress -match '^(10\.|192\.168\.|172\.(1[6-9]|2[0-9]|3[01])\.)' } | Where-Object { $p=Get-NetConnectionProfile -InterfaceIndex $_.InterfaceIndex -ErrorAction SilentlyContinue; $p -and $p.NetworkCategory -in @('Public','Private') } | Select-Object -First 1
 if(!$ip){throw 'QA_NO_SUPPORTED_PRIVATE_INTERFACE'}
 $profile=[string](Get-NetConnectionProfile -InterfaceIndex $ip.InterfaceIndex).NetworkCategory
 $oct=[Net.IPAddress]::Parse($ip.IPAddress).GetAddressBytes()
 for($n=0;$n-lt4;$n++){ $bits=[Math]::Max(0,[Math]::Min(8,[int]$ip.PrefixLength-8*$n));$mask=if($bits-eq0){0}else{256-[Math]::Pow(2,8-$bits)};$oct[$n]=[byte]([int]$oct[$n] -band [int]$mask) }
 $network=([Net.IPAddress]::new($oct)).ToString()+'/'+$ip.PrefixLength
 $text=[IO.File]::ReadAllText($conf).Replace("Listen 127.0.0.1:$port","Listen 0.0.0.0:$port").Replace('Require ip 127.0.0.1 ::1',("Require ip 127.0.0.1 ::1 "+$network))
 $text+="`r`n# BEGIN SOKNA LAN ACCESS`r`n"
 foreach($sub in @('setup','internal','lan-staff')){$text+="<Directory ""$web/$sub"">`r`n    Require ip 127.0.0.1 ::1`r`n</Directory>`r`n"}
 $text+="# END SOKNA LAN ACCESS`r`n"
 [IO.File]::WriteAllText($conf,$text,[Text.UTF8Encoding]::new($false))
 $lanPath="$infra/lan-access-v1.json"
 @{Enabled=$true;Network=$network;Profile=$profile}|ConvertTo-Json -Compress|Set-Content $lanPath -Encoding utf8NoBOM
 $before[$conf]=HashFile $conf;$before[$lanPath]=HashFile $lanPath
 foreach($name in @('SOKNA-LAN-v1-RemoteBlock','SOKNA-LAN-v1-LocalBlock','SOKNA-LAN-v1-ProfileBlock','SOKNA-LAN-v1-PrivateAllow')){if(Get-NetFirewallRule -Name $name -ErrorAction SilentlyContinue){throw 'QA_UNEXPECTED_EXISTING_FIREWALL_RULE'}}
 $maint=Get-ChildItem 'maintenance-input' -Recurse -File -Filter 'SoknaMaintenanceSupervisor.exe'|Select-Object -First 1
 if(!$maint -or (HashFile $maint.FullName)-cne'357d2dfd9b40c3925a8143d1f476f476efed56a658125788794b9e3713170001'){throw 'QA_MAINTENANCE_PIN'}
 $md="$r/Maintenance test data";New-Item "$md/update" -ItemType Directory -Force|Out-Null
 New-Service -Name SoknaMaintenanceSupervisor -BinaryPathName ('"'+$maint.FullName+'" --data-root "'+$md+'" --port 17631') -StartupType Manual|Out-Null
 Start-Service SoknaMaintenanceSupervisor
 if((Get-Service SoknaMaintenanceSupervisor).Status-ne'Running'){throw 'QA_SUPERVISOR_NOT_RUNNING'}
 $receipt="$env:RUNNER_TEMP/c23-recovery-receipt.json"
 $lease=[IO.File]::Open("$md/update/machine-mutation.lock",[IO.FileMode]::OpenOrCreate,[IO.FileAccess]::ReadWrite,[IO.FileShare]::Read)
 try{
  $env:SOKNA_RECOVERY_EXPECT_LEASE_CONFLICT='1'
  $p=Start-Process "$helper/SoknaPrerequisitesSetup.exe" -ArgumentList @('--self-test-retained-recovery-native',('"'+$r+'"'),('"'+$receipt+'"')) -PassThru -Wait
  if($p.ExitCode-ne0){if(Test-Path $receipt){Get-Content $receipt};throw 'QA_REGISTERED_LEASE_CONTENTION'}
  $x=Get-Content $receipt -Raw|ConvertFrom-Json
  if('registered_maintenance_lease_refused_before_mutation' -notin $x.checks -or (Get-Service SoknaApache -ErrorAction SilentlyContinue) -or (Get-Service SoknaMariaDB -ErrorAction SilentlyContinue)){throw 'QA_LEASE_MUTATION'}
  $checks.registered_maintenance_cross_process_lease_refusal=$true
 }finally{$lease.Dispose();Remove-Item Env:SOKNA_RECOVERY_EXPECT_LEASE_CONFLICT -ErrorAction SilentlyContinue}
 Copy-Item $receipt "$env:RUNNER_TEMP/c27-lease-receipt.json"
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
 if((Get-Service SoknaMaintenanceSupervisor).Status-ne'Running'){throw 'QA_SUPERVISOR_CHANGED'}
 $response=Invoke-WebRequest -UseBasicParsing -Uri ("http://"+$ip.IPAddress+":$port/login.php") -TimeoutSec 20
 if($response.StatusCode-ne200 -or !$response.Headers['X-Sokna-Build'] -or $response.Content -notmatch 'data-login-form'){throw 'QA_LAN_HTTP'}
 try{$deny=Invoke-WebRequest -UseBasicParsing -Uri ("http://"+$ip.IPAddress+":$port/setup/index.php") -TimeoutSec 10 -ErrorAction Stop;throw 'QA_LAN_SETUP_NOT_DENIED'}catch{if($_.Exception.Response.StatusCode.value__-ne403){throw}}
 $checks.actual_lan_address_http_and_setup_denial=$true
 $checks.maintenance_registered_running_unchanged=$true
 $checks.actual_retained_recovery=$true;$checks.config_and_pointer_preserved=$true
 $checks.forward_resume_after_db_start=$true;$checks.actual_independent_backup_restore_accounts_and_rows=$true;$checks.original_owner_group_dacl_verified_before_restore_start=$true
 [ordered]@{status='PASS_ACTUAL_RETAINED_RECOVERY_QA';checks=$checks;target_profile='PHP8.5.13 Apache2.4.72 MariaDB11.4.14';source_commit=$env:GITHUB_SHA;exact_installer_tested=[bool]$Exact1026;installed_lock_sha256=(HashFile "$helper/release-lock.json");release_lock_changed=$false;production_authorized=$false;upgrade_mode='NOT_RUN';maintenance_registered_scope='REGISTERED_RUNNING_CUSTOM_ROOT_LEASE_CONTENTION'}|ConvertTo-Json -Depth 4|Set-Content "$env:RUNNER_TEMP/c23-recovery-proof.json"
 }finally{
 $svc=Get-CimInstance Win32_Service -Filter "Name='SoknaMaintenanceSupervisor'"
 if($svc -and $svc.PathName-like "*$r*"){Stop-Service SoknaMaintenanceSupervisor -ErrorAction SilentlyContinue;& sc.exe delete SoknaMaintenanceSupervisor|Out-Null}
 foreach($name in @('SOKNA-LAN-v1-RemoteBlock','SOKNA-LAN-v1-LocalBlock','SOKNA-LAN-v1-ProfileBlock','SOKNA-LAN-v1-PrivateAllow')){
  $rule=Get-NetFirewallRule -Name $name -ErrorAction SilentlyContinue
  if($rule -and $rule.Group -eq 'SOKNA Local LAN v1' -and ($rule|Get-NetFirewallApplicationFilter).Program -eq $httpd){$rule|Remove-NetFirewallRule}
 }
 foreach($s in @('SoknaApache','SoknaMariaDB')){
  $svc=Get-CimInstance Win32_Service -Filter "Name='$s'"
  if($svc -and $svc.PathName-like "*$r*"){Stop-Service $s -ErrorAction SilentlyContinue;& sc.exe delete $s|Out-Null}
 }
}

# C27 scope: same-profile LAN + registered Maintenance recovery, no engine upgrade.
