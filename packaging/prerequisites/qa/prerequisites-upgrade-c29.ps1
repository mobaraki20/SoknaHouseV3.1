param([switch]$InputsOnly,[ValidateSet('interruptions','normal')][string]$Scenario='interruptions',[switch]$Exact1026,[switch]$Exact1027,[switch]$Exact1031,[switch]$Scope1032,[string]$CandidateHelperSha256='')
if(($Exact1026 -and $Exact1027) -or ($Exact1031 -and ($Exact1026 -or $Exact1027))){throw 'EXACT_TARGET_CONFLICT'}
$ErrorActionPreference='Stop'
if($env:RUNNER_ENVIRONMENT-ne'github-hosted'){throw 'DISPOSABLE_RUNNER_REQUIRED'}
foreach($s in @('SoknaApache','SoknaMariaDB','SoknaMaintenanceSupervisor')){if(Get-Service $s -ErrorAction SilentlyContinue){throw 'EXISTING_SERVICE_REFUSED'}}
if(Get-NetTCPConnection -State Listen -LocalPort 3306 -ErrorAction SilentlyContinue){throw 'EXISTING_DB_LISTENER_REFUSED'}
$r=Join-Path $env:RUNNER_TEMP 'c29-prerequisite-upgrade'
$helper=Join-Path $env:RUNNER_TEMP 'prerequisites-c29'
if(!$InputsOnly){New-Item $r -ItemType Directory|Out-Null}
$checks=[ordered]@{}
$maintenanceExe=Join-Path $r 'maintenance\SoknaMaintenanceSupervisor.exe'
$maintenanceInput=Get-ChildItem 'maintenance-input' -Recurse -File -Filter 'SoknaMaintenanceSupervisor.exe'|Select-Object -First 1
if(!$maintenanceInput -or (Get-FileHash $maintenanceInput.FullName -Algorithm SHA256).Hash.ToLowerInvariant()-cne'357d2dfd9b40c3925a8143d1f476f476efed56a658125788794b9e3713170001'){throw 'C31_MAINTENANCE_INPUT_PIN'}
if(!$InputsOnly){New-Item (Split-Path $maintenanceExe) -ItemType Directory -Force|Out-Null;Copy-Item $maintenanceInput.FullName $maintenanceExe}
$maintenanceData=Join-Path $r 'maintenance-data'
if(!$InputsOnly){New-Item $maintenanceData -ItemType Directory -Force|Out-Null}
$env:C29_MAINTENANCE_DATA_ROOT=$maintenanceData

function HashFile($path){(Get-FileHash $path -Algorithm SHA256).Hash.ToLowerInvariant()}
function Pin($path,$size,$hash){
  if(!(Test-Path $path)){throw "INPUT_FILE_MISSING:$path"}
  $actualSize=(Get-Item $path).Length
  $actualHash=HashFile $path
  if($actualSize-ne$size -or $actualHash-cne$hash){
    throw ("INPUT_PIN_MISMATCH:{0}:expected_size={1}:actual_size={2}:expected_sha={3}:actual_sha={4}" -f $path,$size,$actualSize,$hash,$actualHash)
  }
}
function Fetch($path,$size,$hash,$url){if(!(Test-Path $path)){& curl.exe --fail --location --proto '=https' --proto-redir '=https' --connect-timeout 20 --max-time 180 --output $path $url;if($LASTEXITCODE-ne0){throw ("UPSTREAM_INPUT_FAILED:{0}:{1}" -f $path,$url)}};Pin $path $size $hash}
$phpzip=Join-Path $env:RUNNER_TEMP 'php-8.5.13-Win32-vs17-x64.zip'
$oldPhpZip=Join-Path $env:RUNNER_TEMP 'php-8.2.34-Win32-vs16-x64.zip'
$oldApacheZip=Join-Path $env:RUNNER_TEMP 'httpd-2.4.72-261209-Win64-VS18.zip'
$maria=Join-Path $env:RUNNER_TEMP 'sokna-maria-exact-inputs/mariadb-11.4.14-winx64.msi'
New-Item (Split-Path $maria) -ItemType Directory -Force|Out-Null
$apacheSource=(Resolve-Path 'apache-input/httpd-2.4.72-261209-Win64-VS18.zip').Path
$apache=Join-Path $env:RUNNER_TEMP 'httpd-2.4.72-261209-Win64-VS18.zip'
Copy-Item $apacheSource $apache -Force
Fetch $phpzip 36539776 '792fe1553895ee98f9bc3c9d50c539910f7d0066676a6523207ca91429d4d475' $(if($Exact1027 -or $Exact1031){'https://downloads.php.net/~windows/releases/archives/php-8.5.13-Win32-vs17-x64.zip'}else{'https://downloads.php.net/~windows/releases/php-8.5.13-Win32-vs17-x64.zip'})
Fetch $oldPhpZip 33585038 '6df2a5f59f10f08022bede47a26d61c3c16756c54d86aad58503dc8a9d3c25ad' 'https://downloads.php.net/~windows/releases/archives/php-8.2.34-Win32-vs16-x64.zip'
# Historical 2.4.71 remains unaccepted; reuse exact 2.4.72 for the independent baseline.
Fetch $maria 88903680 'a5ce9558d2af6fd960185719a2b0659a2dd9dc91ef0ef772d22b7ce241a72c3c' 'https://mirror.ossplanet.net/mariadb/mariadb-11.4.14/winx64-packages/mariadb-11.4.14-winx64.msi'
Pin $apache 14809387 '12940ba85884332b3cbf6c0e3b03dd74819087df6bc42032b4105b7d847c61a2'
$old=Join-Path $env:RUNNER_TEMP 'sokna-maria-exact-inputs/mariadb-11.4.12-winx64.msi'
if(!(Test-Path $old)){
 foreach($url in @('https://downloads.mariadb.org/rest-api/mariadb/11.4.12/mariadb-11.4.12-winx64.msi','https://dlm.mariadb.com/4699687/MariaDB/mariadb-11.4.12/winx64-packages/mariadb-11.4.12-winx64.msi')){
  & curl.exe --fail --location --proto '=https' --proto-redir '=https' --connect-timeout 20 --max-time 180 --output $old $url
  if($LASTEXITCODE-eq0){try{Pin $old 87056384 '4d92fb5f16c0ec8d5a9fc1efdb33a377eaa712d6bce97451e151465c3041ccac';break}catch{}}
  Remove-Item $old -ErrorAction SilentlyContinue
 }
}
Pin $old 87056384 '4d92fb5f16c0ec8d5a9fc1efdb33a377eaa712d6bce97451e151465c3041ccac'
if((Get-AuthenticodeSignature $old).Status-ne'Valid'){throw 'OLD_MSI_SIGNATURE'}
foreach($msi in @($old,$maria)){
 $sig=Get-AuthenticodeSignature $msi
 if($sig.Status-ne'Valid' -or $sig.SignerCertificate.Subject-notmatch'MariaDB'){throw "MSI_SIGNATURE:$msi"}
}
$qa=(Resolve-Path 'cafe-input/LOCAL-231HK-C07-UPDATE-QA-NOT-INSTALL.zip').Path
if((HashFile $qa)-cne'62dcfce9f79080acfb9fafe4906c211e42fbd38c1f86f477cacf3d89eb699c3b'){throw 'CAFE_OUTER_PIN'}
$env:C29_HK_ZIP=$qa;$env:C29_ROOT=$r
$env:C31_INPUTS_ONLY=if($InputsOnly){'YES'}else{'NO'}
@'
import os,pathlib,zipfile,io,hashlib
r=pathlib.Path(os.environ['C29_ROOT'])
with zipfile.ZipFile(os.environ['C29_HK_ZIP']) as z: raw=z.read('artifacts/local/web.zip')
assert hashlib.sha256(raw).hexdigest()=='5947b363f1973c51cfe81c8624ed71e5d2d356ceb9c52f7c341c0808eb3d3c55'
with zipfile.ZipFile(io.BytesIO(raw)) as z:
 assert z.testzip() is None
 if os.environ['C31_INPUTS_ONLY']!='YES': z.extractall(r/'Web.release.231hk-5947b363f197')
'@ | python -
if($LASTEXITCODE-ne0){throw 'CAFE_EXTRACT'}
if($InputsOnly){
 $probeRoot=Join-Path $env:RUNNER_TEMP 'c31-profile-admission'
 New-Item $probeRoot -ItemType Directory|Out-Null
 Expand-Archive $oldPhpZip "$probeRoot/php"
 Expand-Archive $apache "$probeRoot/apache"
 $phpRoot=("$probeRoot/php").Replace('\','/')
 $apacheRoot=("$probeRoot/apache/Apache24").Replace('\','/')
 $env:PATH="$probeRoot/php;$env:PATH"
 $pv=& "$phpRoot/php.exe" -n -v
 if($LASTEXITCODE-ne0 -or ($pv -join ' ')-notmatch 'PHP 8\.2\.34'){throw 'C31_BASELINE_PHP_VERSION'}
 $av=& "$apacheRoot/bin/httpd.exe" -v
 if($LASTEXITCODE-ne0 -or ($av -join ' ')-notmatch 'Apache/2\.4\.72'){throw 'C31_BASELINE_APACHE_VERSION'}
 New-Item "$probeRoot/www" -ItemType Directory|Out-Null
 $doc=("$probeRoot/www").Replace('\','/')
 $log=("$probeRoot/error.log").Replace('\','/')
 $cfg="$probeRoot/httpd.conf"
 @"
ServerRoot "$apacheRoot"
Listen 127.0.0.1:18080
ServerName 127.0.0.1:18080
LoadModule authz_core_module modules/mod_authz_core.so
LoadModule php_module "$phpRoot/php8apache2_4.dll"
PHPIniDir "$phpRoot"
DocumentRoot "$doc"
<Directory "$doc">
 Require all granted
</Directory>
ErrorLog "$log"
"@|Set-Content $cfg -Encoding ascii
 & "$apacheRoot/bin/httpd.exe" -t -f $cfg
 if($LASTEXITCODE-ne0){throw 'C31_BASELINE_PHP_APACHE_ABI_INCOMPATIBLE'}
 $pins=@($oldPhpZip,$phpzip,$apache,$old,$maria,$qa,$maintenanceInput.FullName)|ForEach-Object{[ordered]@{file=(Split-Path $_ -Leaf);size=(Get-Item $_).Length;sha256=(HashFile $_)}}
 [ordered]@{status='PASS_EXACT_INPUTS_AND_BASELINE_APACHE_PHP_MODULE_LOAD';source_commit=$env:GITHUB_SHA;baseline='PHP8.2.34 Apache2.4.72 MariaDB11.4.12';historical_apache_upgrade='OPEN';pins=@($pins);old_msi_publisher=(Get-AuthenticodeSignature $old).SignerCertificate.Subject;target_msi_publisher=(Get-AuthenticodeSignature $maria).SignerCertificate.Subject;production_authorized=$false}|ConvertTo-Json -Depth 6|Set-Content "$env:RUNNER_TEMP/c31-fixture-admission.json" -Encoding utf8NoBOM
 Remove-Item $probeRoot -Recurse -Force
 return
}
$slot=Join-Path $r 'Web.release.231hk-5947b363f197'
New-Item -ItemType Junction -Path "$r/Web" -Target $slot|Out-Null
$infra=Join-Path $r 'Infrastructure';$php=Join-Path $infra 'PHP';$ap=Join-Path $infra 'Apache';$mdb=Join-Path $infra 'MariaDB';$db=Join-Path $r 'Data\MariaDB'
New-Item $infra,"$r/Data",$db,"$r/Logs" -ItemType Directory -Force|Out-Null
Expand-Archive $oldPhpZip $php
Expand-Archive $oldApacheZip "$r/apache-dist"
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
[ordered]@{Enabled=$false;Network='';Profile='Private'}|ConvertTo-Json -Depth 3|Set-Content "$infra/lan-access-v1.json" -Encoding utf8NoBOM
# Install only in this isolated runner. Never initialize retained real data.
# Reuse the already accepted C21 vendor install sequence for the synthetic baseline.

New-Item $mdb -ItemType Directory -Force|Out-Null
foreach($inputMsi in @($old)){
 $log=Join-Path $r ((Split-Path $inputMsi -Leaf)+'.log')
 $p=Start-Process msiexec.exe -ArgumentList @('/i',('"'+$inputMsi+'"'),('INSTALLDIR="'+$mdb+'"'),'ADDLOCAL=MYSQLSERVER,Client,SharedLibraries','REMOVE=DBInstance,DEVEL,HeidiSQL','/qn','/norestart','/l*v',('"'+$log+'"')) -Wait -PassThru
 if($p.ExitCode-ne0){Select-String -Path $log -Pattern "Return value 3|Error [0-9]{4}|invalid.*directory" -Context 6,3 | Select-Object -First 12 | Out-String | Write-Host;Get-Content $log -Tail 15;throw "FIXTURE_MSI_EXIT_$($p.ExitCode)"}
}
$init=(Get-ChildItem "$mdb/bin" -File|Where-Object Name -in @('mariadb-install-db.exe','mysql_install_db.exe')|Select-Object -First 1).FullName
$server=(Get-ChildItem "$mdb/bin" -File|Where-Object Name -in @('mariadbd.exe','mysqld.exe')|Select-Object -First 1).FullName
$pass='C29-Disposable-Only-Database-32'
$template="$r/template.ini"
@('[mysqld]','bind-address=127.0.0.1','port=3306')|Set-Content $template -Encoding ascii
try{
 $maintenanceImage='"'+$maintenanceExe+'" --data-root "'+$maintenanceData+'"'
 New-Service -Name SoknaMaintenanceSupervisor -BinaryPathName $maintenanceImage -StartupType Manual|Out-Null
 if(!(Get-Service SoknaMaintenanceSupervisor -ErrorAction SilentlyContinue)){throw 'C31_MAINTENANCE_LEASE_FIXTURE_REGISTER_FAILED'}
 $checks.maintenance_supervisor_fixture_registered_but_not_started=$true
 & $init "--datadir=$db" '--service=SoknaMariaDB' "--password=$pass" '--port=3306' "--config=$template" --silent
 if($LASTEXITCODE-ne0){throw 'FIXTURE_INITIALIZE'}
 Start-Service SoknaMariaDB
 $setup="$r/setup-fixture.php"
 @'
<?php
if(getenv('RUNNER_ENVIRONMENT')!=='github-hosted')exit(2);
$r=getenv('C29_ROOT'); $web=$r.'/Web';
require $web.'/bootstrap.php';require_once $web.'/src/Setup/BrowserSetupService.php';
$db=['host'=>'127.0.0.1','port'=>'3306','name'=>'c22_cafe','user'=>'root','pass'=>'C29-Disposable-Only-Database-32'];
for($n=0;$n<30;$n++){try{$p=new PDO('mysql:host=127.0.0.1;port=3306','root',$db['pass'],[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);break;}catch(Throwable){sleep(1);}}
if(!isset($p))throw new RuntimeException('fixture database not ready');
$actual=$p->query('SELECT @@datadir d,@@port p,VERSION() v')->fetch(PDO::FETCH_ASSOC);
if(strcasecmp((string)realpath($actual['d']),(string)realpath($r.'/Data/MariaDB'))!==0||(int)$actual['p']!==3306||!str_starts_with($actual['v'],'11.4.12-MariaDB'))throw new RuntimeException('fixture database identity mismatch');
$schemas=$p->query('SHOW DATABASES')->fetchAll(PDO::FETCH_COLUMN);
// Windows vendor initialization may include its empty test database. It
// remains untouched; any user schema or table in test is rejected.
if(array_diff($schemas,['information_schema','mysql','performance_schema','sys','test'])||(int)$p->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema='test'")->fetchColumn()!==0)throw new RuntimeException('unexpected database: '.implode(',',$schemas));
$s=new \Sokna\Local\Setup\BrowserSetupService($r,$web);
$result=$s->installNew(['data_dir'=>$r.'/Data/Application','db'=>$db,'create_database'=>true,'admin_user'=>'c22-admin','admin_password'=>'synthetic-qa-admin-only','cafe_name'=>'QA C29','table_count'=>2]);
if(!($result['success']??false))throw new RuntimeException('real setup failed');
echo "PASS actual Cafe setup on target profile\n";
'@|Set-Content $setup -Encoding utf8NoBOM
 & "$php/php.exe" $setup
 if($LASTEXITCODE-ne0){throw 'ACTUAL_CAFE_SETUP'}
 $checks.actual_cafe_setup_on_old_profile=$true
 # Stop before invoking product repair; the service is owned by this root.
 & $httpd -t -f $conf
 if($LASTEXITCODE-ne0){throw 'ACTUAL_APACHE_CONFIG'}
 & $httpd -k install -n SoknaApache -f $conf
 if($LASTEXITCODE-ne0 -or !(Get-Service SoknaApache -ErrorAction SilentlyContinue)){throw 'FIXTURE_APACHE_REGISTER'}
 if((Get-Service SoknaApache).Status-ne'Stopped'){Stop-Service SoknaApache}
Start-Service SoknaMariaDB
Start-Service SoknaApache
if((Get-Service SoknaApache).Status-ne'Running' -or (Get-Service SoknaMariaDB).Status-ne'Running'){throw 'C29_BASELINE_SERVICES_NOT_RUNNING'}

 if($Exact1031){
  if((HashFile "$helper/release-lock.json")-cne'59ed1ba9e83023ff0ddba0ba2cbe17dd644d91fa2f74f1927618a5d465984229'){throw '1031_EXACT_LOCK_CHANGED'}
 }elseif($Exact1026 -or $Exact1027){
  if((HashFile "$helper/release-lock.json")-cne'b621cdbfbc75746b2d6a6477d3816f3c452bb6214cbd855cf00cd9f134b63754'){throw 'C35_EXACT_LOCK_CHANGED'}
 }else{
 # Only the disposable build output's lock is overlaid, not repository pins.
 $lock=Get-Content "$helper/release-lock.json" -Raw|ConvertFrom-Json
 $a=$lock.artifacts|Where-Object dependency -eq apache;$a.id='apache-2.4.72-vs18-x64';$a.source_url='https://www.apachelounge.com/download/VS18/binaries/httpd-2.4.72-261209-Win64-VS18.zip';$a.fallback_urls=@();$a.version='2.4.72-261209-vs18-x64';$a.filename='httpd-2.4.72-261209-Win64-VS18.zip';$a.sha256='12940ba85884332b3cbf6c0e3b03dd74819087df6bc42032b4105b7d847c61a2';$a.size=14809387
 $a=$lock.artifacts|Where-Object dependency -eq php;$a.id='php-8.5.13-ts-x64';$a.source_url='https://downloads.php.net/~windows/releases/php-8.5.13-Win32-vs17-x64.zip';$a.fallback_urls=@();$a.version='8.5.13';$a.filename='php-8.5.13-Win32-vs17-x64.zip';$a.sha256='792fe1553895ee98f9bc3c9d50c539910f7d0066676a6523207ca91429d4d475';$a.size=36539776
 $a=$lock.artifacts|Where-Object dependency -eq mariadb;$a.id='mariadb-11.4.14-x64';$a.source_url='https://mirror.ossplanet.net/mariadb/mariadb-11.4.14/winx64-packages/mariadb-11.4.14-winx64.msi';$a.fallback_urls=@();$a.authenticode.required=$true;$a.authenticode.publisher_contains="MariaDB";$a.version='11.4.14';$a.filename='mariadb-11.4.14-winx64.msi';$a.sha256='a5ce9558d2af6fd960185719a2b0659a2dd9dc91ef0ef772d22b7ce241a72c3c';$a.size=88903680
 $lock|ConvertTo-Json -Depth 12|Set-Content "$helper/release-lock.json" -Encoding utf8NoBOM
 }
 # Add a disposable database user, grant and row so the full transaction proves they survive.
 $client=(Get-ChildItem "$mdb/bin" -File|Where-Object Name -in @('mariadb.exe','mysql.exe')|Select-Object -First 1).FullName
 if(!$client){throw 'C29_DATABASE_CLIENT_MISSING'}
 $probePass='C29-Disposable-Probe-Only-42'
 $probeSql=@"
CREATE TABLE c22_cafe.c29_upgrade_probe(id INT PRIMARY KEY,payload VARCHAR(32));
INSERT INTO c22_cafe.c29_upgrade_probe VALUES(1,'preserved');
CREATE USER 'c29_probe'@'127.0.0.1' IDENTIFIED BY '$probePass';
GRANT SELECT ON c22_cafe.c29_upgrade_probe TO 'c29_probe'@'127.0.0.1';
"@
 & $client "--defaults-file=$db/my.ini" -uroot "-p$pass" -e $probeSql
 if($LASTEXITCODE-ne0){throw 'C29_DATABASE_PROBE_SETUP_FAILED'}
 $baselineVersion=& $client --no-defaults --protocol=tcp --host=127.0.0.1 --port=3306 -uroot "-p$pass" -N -e "SELECT VERSION()"
 if($LASTEXITCODE-ne0 -or ($baselineVersion -join '').Trim()-notmatch '^11\.4\.12-MariaDB'){throw 'C31_BASELINE_DB_VERSION'}
 $baselineGrants=& $client --no-defaults --protocol=tcp --host=127.0.0.1 --port=3306 -uroot "-p$pass" -N -e "SHOW GRANTS FOR 'c29_probe'@'127.0.0.1'"
 if($LASTEXITCODE-ne0 -or ($baselineGrants -join ' ')-notmatch 'c29_upgrade_probe'){throw 'C31_BASELINE_GRANTS_MISSING'}
 $baselineTables=& $client --no-defaults --protocol=tcp --host=127.0.0.1 --port=3306 -uroot "-p$pass" -N -e "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema='c22_cafe'"
 if($LASTEXITCODE-ne0 -or [int]($baselineTables -join '').Trim()-lt1){throw 'C31_BASELINE_SCHEMA_MISSING'}
 $baselineHttp=Invoke-WebRequest -Uri "http://127.0.0.1:$port/login.php" -UseBasicParsing
 if($baselineHttp.StatusCode-ne200 -or $baselineHttp.Content-notmatch'data-login-form'){throw 'C31_BASELINE_HTTP_LOGIN_FAILED'}
 $checks.actual_baseline_http_and_database=$true

 $before=@{};foreach($f in @("$r/config.php","$r/install.lock","$slot/.sokna-installation.json",$conf,"$db/my.ini","$php/php.ini","$infra/lan-access-v1.json")){$before[$f]=HashFile $f}
  $exe="$helper/SoknaPrerequisitesSetup.exe"
  if($Exact1031 -and ($CandidateHelperSha256 -cnotmatch '^[0-9a-f]{64}$' -or (HashFile $exe)-cne$CandidateHelperSha256 -or (Get-Item $exe).VersionInfo.ProductVersion-cne$(if($Scope1032){'1.0.32'}else{'1.0.31'}))){throw '1031_RECOVERY_HELPER_PIN'}
  if($Exact1026 -and ((Get-Item $exe).VersionInfo.ProductVersion-cne'1.0.26')){throw 'C35_HELPER_VERSION_DRIFT'}
  if($Exact1027 -and (((Get-Item $exe).VersionInfo.ProductVersion-cne'1.0.27') -or (HashFile $exe)-cne'ec4fde9714ec6844a85c2d84a340e2f77c58839851090c78e2429688ff733f24')){throw 'C70_HELPER_PIN'}
  if((Get-Service SoknaMaintenanceSupervisor).Status-ne'Stopped'){throw 'C30_MAINTENANCE_SUPERVISOR_MUST_REMAIN_STOPPED'}

  $resumeReceipt="$helper/c29-forward-resume.json"
  $rollbackReceipt=$null
  $exitCodes=@{}
  if($Scenario-eq'normal'){
   $ownerProof="$helper/c32-maria-owner.json"
   $owner=Start-Process $exe -ArgumentList @('--self-test-upgrade-maria-owner',$mdb,"$db/my.ini",$ownerProof) -PassThru -Wait
   if($owner.ExitCode-ne0){if(Test-Path "$ownerProof.error"){Get-Content "$ownerProof.error" -Raw};throw 'C32_MARIA_OWNER_CONTRACT_FAILED'}
   $ownerRecord=Get-Content $ownerProof -Raw|ConvertFrom-Json
   $service=Get-CimInstance Win32_Service -Filter "Name='SoknaMariaDB'"
   $process=Get-CimInstance Win32_Process -Filter "ProcessId=$($service.ProcessId)"
   $listeners=@(Get-NetTCPConnection -State Listen -LocalPort 3306|Select-Object LocalAddress,LocalPort,OwningProcess)
   if($process.ExecutablePath-ine$ownerRecord.registered_executable -or $listeners.Count-eq0 -or @($listeners|Where-Object {$_.OwningProcess-ne$service.ProcessId -or $_.LocalAddress-ne'127.0.0.1'}).Count-ne0){throw 'C32_MARIA_OWNER_RUNTIME_MISMATCH'}
   [ordered]@{image_path=$service.PathName;pid=$service.ProcessId;actual_executable=$process.ExecutablePath;listeners=$listeners;contract=$ownerRecord;production_authorized=$false}|ConvertTo-Json -Depth 8|Set-Content "$helper/c32-maria-owner-runtime.json" -Encoding utf8NoBOM
   $partial=Start-Process $exe -ArgumentList @('--self-test-prerequisites-upgrade-partial-stop',$r,$port,$phpzip,$apache,$maria,"$helper/c32-partial-stop.json") -PassThru -Wait
   if($partial.ExitCode-ne0){if(Test-Path "$helper/c32-partial-stop.json.error"){Get-Content "$helper/c32-partial-stop.json.error" -Raw};throw 'C32_PARTIAL_STOP_FAILED'}
   foreach($f in $before.Keys){if((HashFile $f)-cne$before[$f]){throw "C32_PARTIAL_STOP_PRESERVED_FILE_CHANGED:$f"}}
   $checks.partial_stop_compensation_without_snapshot=$true
   $checks.both_maria_owner_aliases_and_negative_contract=$true
   # Deliberately retain operator metadata, not just vendor defaults.
   $expectedDescription='SOKNA Cafe QA retained operator description C32'
   & sc.exe description SoknaApache $expectedDescription|Out-Null
   if($LASTEXITCODE-ne0 -or (Get-ItemPropertyValue 'HKLM:\SYSTEM\CurrentControlSet\Services\SoknaApache' Description)-cne$expectedDescription){throw 'C32_DESCRIPTION_FIXTURE_FAILED'}
   $normal=Start-Process $exe -ArgumentList @('--self-test-prerequisites-upgrade-normal',$r,$port,$phpzip,$apache,$maria,$resumeReceipt) -PassThru -Wait
   if($normal.ExitCode-ne0){if(Test-Path "$resumeReceipt.error"){Get-Content "$resumeReceipt.error" -Raw};throw "C31_NORMAL_UPGRADE_FAILED_$($normal.ExitCode)"}
   $resumed=Get-Content $resumeReceipt -Raw|ConvertFrom-Json
   if($resumed.status-ne'PASS_NATIVE_UNINTERRUPTED_UPGRADE' -or !$resumed.shared_maintenance_lease_conflict_verified){throw 'C31_NORMAL_RECEIPT_INVALID'}
   $actualDescription=Get-ItemPropertyValue 'HKLM:\SYSTEM\CurrentControlSet\Services\SoknaApache' Description
   if($actualDescription-cne$expectedDescription){throw 'C32_OPERATOR_DESCRIPTION_NOT_RETAINED'}
   [ordered]@{status='PASS_EXACT_APACHE_OPERATOR_DESCRIPTION_PRESERVED';expected=$expectedDescription;actual=$actualDescription;source_commit=$env:GITHUB_SHA;production_authorized=$false}|ConvertTo-Json|Set-Content "$helper/c32-apache-description.json" -Encoding utf8NoBOM
   $checks.apache_operator_description_preserved=$true
   $checks.normal_upgrade_without_interruption=$true
   $exitCodes.normal=$normal.ExitCode
  }else{
  # Crash after PHP and Apache have been swapped but before DATABASE_FORWARD_INTENT.
  $queueHandle=$null
  $crashExe=$exe
  if($Scope1032){
   if(!$Exact1031){throw '1032_RECOVERY_SCOPE_REQUIRED'}
   $crashExe=Join-Path $env:RUNNER_TEMP 'legacy1031/publish/SoknaPrerequisitesSetup.exe'
   if((HashFile $crashExe)-cne'4817ecaf91304732e87e2a7c3558a5c2dcb1b581923d9beec7b950d5c7d6d1b6' -or (HashFile (Join-Path (Split-Path $crashExe) 'release-lock.json'))-cne'59ed1ba9e83023ff0ddba0ba2cbe17dd644d91fa2f74f1927618a5d465984229'){throw '1032_LEGACY_BUILD_PIN'}
   $queuePath=Join-Path $r 'Data/print-worker/queue.db'
   New-Item (Split-Path $queuePath) -ItemType Directory -Force|Out-Null
   [IO.File]::WriteAllText($queuePath,'queue-at-legacy-snapshot')
  }
  $rollbackCrash=Start-Process $crashExe -ArgumentList @('--self-test-prerequisites-upgrade-crash-before-database',$r,$port,$phpzip,$apache,$maria,"$helper/c29-preboundary-crash.json") -PassThru -Wait
  if($rollbackCrash.ExitCode-ne74){throw "C30_EXPECTED_PRE_DATABASE_CRASH_EXIT_74_GOT_$($rollbackCrash.ExitCode)"}
  $journal=Get-Content "$infra/prerequisite-upgrade-journal.json" -Raw|ConvertFrom-Json
  if($journal.Phase-ne'apache_swapped' -or $journal.DatabaseForwardIntent -or !$journal.BackupManifestSha256){throw 'C30_PRE_DATABASE_CRASH_JOURNAL_INVALID'}
  if((Get-Service SoknaApache).Status-ne'Stopped' -or (Get-Service SoknaMariaDB).Status-ne'Stopped'){throw 'C30_PRE_DATABASE_CRASH_SERVICES_NOT_STOPPED'}
  $checks.pre_database_boundary_process_crash=$true
  if($Scope1032){
   $legacyManifest=Get-Content (Join-Path $journal.BackupPath 'manifest.json') -Raw|ConvertFrom-Json
   if($legacyManifest.SchemaVersion-ne1 -or !($legacyManifest.Items|Where-Object Path -eq 'print-worker\queue.db')){throw '1032_LEGACY_SNAPSHOT_NOT_PROVEN'}
   [IO.File]::WriteAllText($queuePath,'queue-updated-after-snapshot')
   $queueHandle=[IO.File]::Open($queuePath,[IO.FileMode]::Open,[IO.FileAccess]::ReadWrite,[IO.FileShare]::None)
   $blocked=$false;try{$probe=[IO.File]::OpenRead($queuePath);$probe.Dispose()}catch [IO.IOException]{$blocked=$true}
   if(!$blocked){throw '1032_LEGACY_QUEUE_LOCK_NOT_REPRODUCED'}
   $checks.legacy_v1_snapshot_and_exclusive_queue_lock=$true
  }

  # Restore from the exact product cold backup, not the live DB or a witness fixture.
  $independent=Join-Path $env:RUNNER_TEMP 'c31-independent-database'
  $copy=Start-Process $exe -ArgumentList @('--self-test-prerequisites-export-native-database',$r,$independent) -PassThru -Wait
  if($copy.ExitCode-ne0){foreach($f in @("$independent/copy-receipt.json.error","$env:RUNNER_TEMP/c31-restore-copy.error")){if(Test-Path $f){Get-Content $f -Raw}};throw "C31_INDEPENDENT_COPY_FAILED_$($copy.ExitCode)"}
  $copyReceipt=Get-Content "$independent/copy-receipt.json" -Raw|ConvertFrom-Json
  if($copyReceipt.status-ne'PASS_EXACT_INDEPENDENT_DATABASE_BINARY_DATA_ACL_COPY' -or $copyReceipt.backup_manifest_sha256-cne$journal.BackupManifestSha256){throw 'C31_INDEPENDENT_COPY_RECEIPT_INVALID'}
  $restoredBin=Join-Path $independent 'Infrastructure/MariaDB'
  $restoredData=Join-Path $independent 'Data/MariaDB'
  if((HashFile "$restoredData/my.ini")-cne$before["$db/my.ini"]){throw 'C31_RESTORED_CONFIG_MISMATCH'}
  $restoredServer=(Get-ChildItem "$restoredBin/bin" -File|Where-Object Name -in @('mariadbd.exe','mysqld.exe')|Select-Object -First 1).FullName
  $restoredClient=(Get-ChildItem "$restoredBin/bin" -File|Where-Object Name -in @('mariadb.exe','mysql.exe')|Select-Object -First 1).FullName
  $restoredAdmin=(Get-ChildItem "$restoredBin/bin" -File|Where-Object Name -in @('mariadb-admin.exe','mysqladmin.exe')|Select-Object -First 1).FullName
  if(!$restoredServer -or !$restoredClient -or !$restoredAdmin){throw 'C31_RESTORE_BINARY_MISSING'}
  $free=[Net.Sockets.TcpListener]::new([Net.IPAddress]::Loopback,0);$free.Start();$restorePort=$free.LocalEndpoint.Port;$free.Stop()
  if($restorePort-eq3306){throw 'C31_RESTORE_PORT_COLLISION'}
  $restoreProc=Start-Process $restoredServer -ArgumentList @('--no-defaults',('--basedir="'+$restoredBin+'"'),('--datadir="'+$restoredData+'"'),"--port=$restorePort",'--bind-address=127.0.0.1','--console') -PassThru -RedirectStandardOutput "$independent/db-stdout.txt" -RedirectStandardError "$independent/db-stderr.txt"
  try{
   $actual=$null
   for($n=0;$n-lt30;$n++){
    try{$x=& $restoredClient --no-defaults --protocol=tcp --host=127.0.0.1 "--port=$restorePort" -uroot "-p$pass" --connect-timeout=2 -N -e "SELECT CONCAT(VERSION(),'|',@@datadir,'|',@@port)" 2>$null;if($LASTEXITCODE-eq0){$actual=($x -join '').Trim();break}}catch{}
    if($restoreProc.HasExited){break};Start-Sleep -Seconds 1
   }
   if(!$actual){if(Test-Path "$independent/db-stderr.txt"){Get-Content "$independent/db-stderr.txt" -Tail 30};throw 'C31_RESTORE_DB_START_FAILED'}
   $parts=$actual.Split('|')
   if($parts.Count-ne3 -or $parts[0]-notmatch '^11\.4\.12-MariaDB' -or [IO.Path]::GetFullPath($parts[1]).TrimEnd('\','/')-ine [IO.Path]::GetFullPath($restoredData).TrimEnd('\','/') -or [int]$parts[2]-ne$restorePort){throw 'C31_RESTORE_DB_IDENTITY_MISMATCH'}
   $row=& $restoredClient --no-defaults --protocol=tcp --host=127.0.0.1 "--port=$restorePort" -uc29_probe "-p$probePass" -N -e "SELECT payload FROM c22_cafe.c29_upgrade_probe WHERE id=1"
   if($LASTEXITCODE-ne0 -or ($row -join '').Trim()-ne'preserved'){throw 'C31_RESTORE_ACCOUNT_OR_ROW_MISMATCH'}
   $grants=& $restoredClient --no-defaults --protocol=tcp --host=127.0.0.1 "--port=$restorePort" -uroot "-p$pass" -N -e "SHOW GRANTS FOR 'c29_probe'@'127.0.0.1'"
   if($LASTEXITCODE-ne0 -or ($grants -join "\n")-cne($baselineGrants -join "\n")){throw 'C31_RESTORE_GRANTS_MISMATCH'}
   $tables=& $restoredClient --no-defaults --protocol=tcp --host=127.0.0.1 "--port=$restorePort" -uroot "-p$pass" -N -e "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema='c22_cafe'"
   if($LASTEXITCODE-ne0 -or ($tables -join '').Trim()-cne($baselineTables -join '').Trim()){throw 'C31_RESTORE_SCHEMA_MISMATCH'}
   if((Get-Service SoknaMariaDB).Status-ne'Stopped' -or (Get-Service SoknaApache).Status-ne'Stopped'){throw 'C31_RESTORE_TOUCHED_SOURCE_SERVICES'}
   if((HashFile "$restoredData/my.ini")-cne$before["$db/my.ini"]){throw 'C31_RESTORE_CONFIG_CHANGED'}
   & $restoredAdmin --no-defaults --protocol=tcp --host=127.0.0.1 "--port=$restorePort" -uroot "-p$pass" shutdown
   if($LASTEXITCODE-ne0 -or !$restoreProc.WaitForExit(30000)){throw 'C31_RESTORE_GRACEFUL_SHUTDOWN_FAILED'}
   [ordered]@{status='PASS_NATIVE_INDEPENDENT_BASELINE_DATABASE_RESTORE';source_commit=$env:GITHUB_SHA;manifest_sha256=$journal.BackupManifestSha256;database_version=$parts[0];independent_data_root=$restoredData;source_services_stopped=$true;row='preserved';grants_equal=$true;schema_count=[int]($tables -join '').Trim();config_sha256=(HashFile "$restoredData/my.ini");copy_witness=$copyReceipt;production_authorized=$false}|ConvertTo-Json -Depth 6|Set-Content "$helper/c31-independent-restore.json" -Encoding utf8NoBOM
   $checks.independent_cold_database_restore=$true
  }finally{if(!$restoreProc.HasExited){Stop-Process -Id $restoreProc.Id -Force}}


  # A fresh EXE process must discover the durable journal in RunAsync and roll back under the shared Maintenance lease.
  $rollbackReceipt="$helper/c29-preboundary-rollback.json"
  $rollback=Start-Process $exe -ArgumentList @('--self-test-prerequisites-upgrade-rollback-resume',$r,$port,$rollbackReceipt) -PassThru -Wait
  if($rollback.ExitCode-ne0){if(Test-Path "$rollbackReceipt.error"){Get-Content "$rollbackReceipt.error" -Raw};throw "C30_PREBOUNDARY_ROLLBACK_RESUME_FAILED_$($rollback.ExitCode)"}
  $rollbackResult=Get-Content $rollbackReceipt -Raw|ConvertFrom-Json
  if($rollbackResult.status-ne'PASS_NATIVE_PRE_DATABASE_ROLLBACK_AFTER_PROCESS_RESTART' -or !$rollbackResult.shared_maintenance_lease_conflict_verified){throw 'C30_PREBOUNDARY_ROLLBACK_RECEIPT_INVALID'}
  if((Get-Service SoknaApache).Status-ne'Running' -or (Get-Service SoknaMariaDB).Status-ne'Running'){throw 'C30_PREBOUNDARY_ROLLBACK_SERVICES_NOT_RESTORED'}
  foreach($f in $before.Keys){if((HashFile $f)-cne$before[$f]){throw "C30_ROLLBACK_PRESERVED_FILE_CHANGED:$f"}}
  if($Exact1031){if($rollbackResult.recovery_ui_heartbeat_samples-le0 -or $rollbackResult.recovery_ui_max_gap_ms-gt5000){throw '1031_ROLLBACK_UI_HEARTBEAT_INVALID'};$checks.rollback_ui_heartbeat_samples=$rollbackResult.recovery_ui_heartbeat_samples;$checks.rollback_ui_max_gap_ms=$rollbackResult.recovery_ui_max_gap_ms}
  $checks.real_pre_database_rollback_after_process_restart=$true
  if($Scope1032){
   $queueHandle.Position=0
   $reader=[IO.StreamReader]::new($queueHandle,[Text.Encoding]::UTF8,$true,1024,$true)
   try{if($reader.ReadToEnd()-cne'queue-updated-after-snapshot'){throw '1032_LEGACY_ROLLBACK_OVERWROTE_QUEUE'}}finally{$reader.Dispose()}
   $checks.legacy_v1_rollback_preserved_new_locked_queue=$true
  }

  # First forward interruption: durable DATABASE_FORWARD_INTENT is committed, but MSI has not started.
  $beforeMsi=Start-Process $exe -ArgumentList @('--self-test-prerequisites-upgrade-crash-before-maria',$r,$port,$phpzip,$apache,$maria,"$helper/c29-forward-before-maria-unexpected.json") -PassThru -Wait
  if($beforeMsi.ExitCode-ne72){throw "C30_EXPECTED_PRE_MSI_CRASH_EXIT_72_GOT_$($beforeMsi.ExitCode)"}
  $journal=Get-Content "$infra/prerequisite-upgrade-journal.json" -Raw|ConvertFrom-Json
  if($journal.Phase-ne'database_forward_intent' -or !$journal.DatabaseForwardIntent -or !$journal.BackupManifestSha256){throw 'C30_PRE_MSI_FORWARD_JOURNAL_INVALID'}
  if((Get-Service SoknaApache).Status-ne'Stopped' -or (Get-Service SoknaMariaDB).Status-ne'Stopped'){throw 'C30_PRE_MSI_CRASH_SERVICES_NOT_STOPPED'}
  $oldMariaVersion=& $server --version
  if(($oldMariaVersion -join ' ')-notmatch '11\.4\.12'){throw 'C30_PRE_MSI_CRASH_DATABASE_VERSION_NOT_OLD'}
  $checks.forward_intent_crash_before_msi=$true
  if($Scope1032){
   $m=Get-Content (Join-Path $journal.BackupPath 'manifest.json') -Raw|ConvertFrom-Json
   if($m.SchemaVersion-ne2 -or ($m.Areas|Where-Object Name -eq data).RelativePath-ne'Data\MariaDB' -or ($m.Items|Where-Object Path -match 'print-worker')){throw '1032_NEW_SNAPSHOT_SCOPE_INVALID'}
   $checks.v2_snapshot_scope_mariadb_only=$true
  }

  $lockFile="$helper/release-lock.json"
  $savedLock=[IO.File]::ReadAllBytes($lockFile)
  $journalFile="$infra/prerequisite-upgrade-journal.json"
  $journalBefore=HashFile $journalFile
  $rejectReceipt="$helper/c31-changed-lock.json"
  try{
   $changed=Get-Content $lockFile -Raw|ConvertFrom-Json
   ($changed.artifacts|Where-Object dependency -eq mariadb).source_url='https://example.invalid/changed-contract.msi'
   $changed|ConvertTo-Json -Depth 12|Set-Content $lockFile -Encoding utf8NoBOM
   $rejected=Start-Process $exe -ArgumentList @('--self-test-prerequisites-upgrade-resume',$r,$port,$maria,$rejectReceipt) -PassThru -Wait
   if($rejected.ExitCode-eq0 -or !(Test-Path "$rejectReceipt.error") -or (Get-Content "$rejectReceipt.error" -Raw)-notmatch'PREREQUISITE_UPGRADE_ACQUISITION_CONTRACT_MISMATCH'){throw 'C31_CHANGED_LOCK_NOT_REJECTED_BY_PRODUCT'}
   if((HashFile $journalFile)-cne$journalBefore -or (Get-Service SoknaMariaDB).Status-ne'Stopped' -or (Get-Service SoknaApache).Status-ne'Stopped'){throw 'C31_CHANGED_LOCK_MUTATED_STATE'}
   $v=& $server --version
   if(($v -join ' ')-notmatch '11\.4\.12'){throw 'C31_CHANGED_LOCK_MUTATED_DATABASE_BINARY'}
   [ordered]@{status='PASS_CHANGED_ACQUISITION_CONTRACT_REFUSED_WITHOUT_MUTATION';journal_sha256=$journalBefore;source_commit=$env:GITHUB_SHA;production_authorized=$false}|ConvertTo-Json|Set-Content $rejectReceipt -Encoding utf8NoBOM
   $checks.changed_lock_refused_without_mutation=$true
  }finally{[IO.File]::WriteAllBytes($lockFile,$savedLock)}


  # A new process resumes via RunAsync, executes the exact staged MSI, then crashes after MSI and before database_upgraded is journaled.
  $afterMsi=Start-Process $exe -ArgumentList @('--self-test-prerequisites-upgrade-resume-crash-after-maria',$r,$port,$maria,"$helper/c29-forward-after-maria-unexpected.json") -PassThru -Wait
  if($afterMsi.ExitCode-ne73){throw "C30_EXPECTED_POST_MSI_CRASH_EXIT_73_GOT_$($afterMsi.ExitCode)"}
  $journal=Get-Content "$infra/prerequisite-upgrade-journal.json" -Raw|ConvertFrom-Json
  if($journal.Phase-ne'database_forward_intent' -or !$journal.DatabaseForwardIntent){throw 'C30_POST_MSI_FORWARD_JOURNAL_INVALID'}
  $newMariaVersion=& "$mdb/bin/mariadbd.exe" --version
  if(($newMariaVersion -join ' ')-notmatch '11\.4\.14'){throw 'C30_POST_MSI_CRASH_DATABASE_VERSION_NOT_TARGET'}
  if((Get-Service SoknaApache).Status-ne'Stopped' -or (Get-Service SoknaMariaDB).Status-ne'Stopped'){throw 'C30_POST_MSI_CRASH_SERVICES_NOT_STOPPED'}
  $checks.forward_intent_crash_after_msi_before_journal_advance=$true

  # Final new process observes the already-upgraded database, does not reinstall or redownload it, and commits forward.
  $resumeReceipt="$helper/c29-forward-resume.json"
  $resume=Start-Process $exe -ArgumentList @('--self-test-prerequisites-upgrade-resume',$r,$port,$maria,$resumeReceipt) -PassThru -Wait
  if($resume.ExitCode-ne0){if(Test-Path "$resumeReceipt.error"){Get-Content "$resumeReceipt.error" -Raw};throw "C30_FORWARD_RESUME_FAILED_$($resume.ExitCode)"}
  $resumed=Get-Content $resumeReceipt -Raw|ConvertFrom-Json
  if($resumed.status-ne'PASS_NATIVE_DATABASE_FORWARD_RESUME_AFTER_TWO_PROCESS_INTERRUPTS' -or !$resumed.shared_maintenance_lease_conflict_verified){throw 'C30_FORWARD_RESUME_RECEIPT_INVALID'}
  if($Exact1031){if($resumed.recovery_ui_heartbeat_samples-le0 -or $resumed.recovery_ui_max_gap_ms-gt5000){throw '1031_FORWARD_UI_HEARTBEAT_INVALID'};$checks.forward_ui_heartbeat_samples=$resumed.recovery_ui_heartbeat_samples;$checks.forward_ui_max_gap_ms=$resumed.recovery_ui_max_gap_ms;if((HashFile "$helper/release-lock.json")-cne'59ed1ba9e83023ff0ddba0ba2cbe17dd644d91fa2f74f1927618a5d465984229'){throw '1031_FINAL_LOCK_CHANGED'}}
  if($Scope1032){
   $queueHandle.Position=0
   $reader=[IO.StreamReader]::new($queueHandle,[Text.Encoding]::UTF8,$true,1024,$true)
   try{if($reader.ReadToEnd()-cne'queue-updated-after-snapshot'){throw '1032_FORWARD_MUTATED_QUEUE'}}finally{$reader.Dispose()}
   $checks.locked_queue_preserved_across_forward_resume=$true
  }
  $exitCodes=@{pre_database=$rollbackCrash.ExitCode;pre_msi=$beforeMsi.ExitCode;post_msi=$afterMsi.ExitCode}
  }
  $journal=Get-Content "$infra/prerequisite-upgrade-journal.json" -Raw|ConvertFrom-Json
  if($journal.Phase-ne'committed' -or !$journal.DatabaseForwardIntent){throw 'C30_FORWARD_RESUME_NOT_COMMITTED'}
  if((Get-Service SoknaApache).Status-ne'Running' -or (Get-Service SoknaMariaDB).Status-ne'Running'){throw 'C30_FINAL_SERVICES_NOT_RUNNING'}
  if((Get-Service SoknaMaintenanceSupervisor).Status-ne'Stopped' -or !(Test-Path "$maintenanceData/update/machine-mutation.lock")){throw 'C30_MAINTENANCE_LEASE_OR_SERVICE_STATE_CHANGED'}

  foreach($f in $before.Keys){if((HashFile $f)-cne$before[$f]){throw "C30_PRESERVED_FILE_CHANGED:$f"}}
  if((Get-Item "$r/Web").Target-ne$slot){throw 'C30_WEB_POINTER_CHANGED'}
  if(!(Test-Path "$r/Data/Application")){throw 'C30_APPLICATION_DATA_MISSING'}
  $state=Get-Content "$infra/infrastructure-state.json" -Raw|ConvertFrom-Json
  if($state.root-ne$r -or $state.endpoints.local_web.port-ne$port -or $state.paths.mariadb_data-ne$db){throw 'C30_INFRASTRUCTURE_STATE_IDENTITY_CHANGED'}
  $probe=& $client "--defaults-file=$db/my.ini" -h 127.0.0.1 -uc29_probe "-p$probePass" -N -e "SELECT payload FROM c22_cafe.c29_upgrade_probe WHERE id=1"
  if($LASTEXITCODE-ne0 -or ($probe -join '').Trim()-ne'preserved'){throw 'C30_DATABASE_ACCOUNT_GRANT_OR_DATA_NOT_PRESERVED'}
  $grants=& $client "--defaults-file=$db/my.ini" -uroot "-p$pass" -N -e "SHOW GRANTS FOR 'c29_probe'@'127.0.0.1'"
  if($LASTEXITCODE-ne0 -or ($grants -join "\n")-cne($baselineGrants -join "\n")){throw 'C30_DATABASE_GRANTS_NOT_PRESERVED'}
  $tables=& $client "--defaults-file=$db/my.ini" -uroot "-p$pass" -N -e "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema='c22_cafe'"
  if($LASTEXITCODE-ne0 -or ($tables -join '').Trim()-cne($baselineTables -join '').Trim()){throw 'C30_CAFE_DATABASE_SCHEMA_NOT_PRESERVED'}
  $web=Invoke-WebRequest -Uri "http://127.0.0.1:$port/login.php" -UseBasicParsing
  if($web.StatusCode-ne200 -or $web.Content-notmatch'data-login-form'){throw 'C30_FINAL_HTTP_LOGIN_FAILED'}
  $checks.database_account_grant_and_row_preserved=$true
  $checks.actual_cafe_http_after_forward_resume=$true
  $checks.full_data_and_config_preserved=$true
  $checks.web_pointer_preserved=$true
  $checks.lan_policy_preserved=$true
  $checks.maintenance_lease_conflict_verified=$true
 $proof=[ordered]@{
  status='PASS_NATIVE_UNIVERSAL_PREREQUISITE_UPGRADE_TRANSACTION_QA_NOT_INSTALL'
  checks=$checks
  old_profile='PHP8.2.34 Apache2.4.72 MariaDB11.4.12'
  target_profile='PHP8.5.13 Apache2.4.72 MariaDB11.4.14'
  rollback_receipt=$rollbackReceipt
  forward_resume_receipt=$resumeReceipt
  maintenance_data_root=$maintenanceData
  process_exit_codes=$exitCodes
  scenario=$Scenario
  acquisition_contract_sha256=$journal.AcquisitionContractSha256
  historical_apache_upgrade="OPEN"
  journal_id=$journal.Id
  backup_manifest_sha256=$journal.BackupManifestSha256
  source_commit=$env:GITHUB_SHA
  release_lock_changed=(-not ($Exact1026 -or $Exact1027 -or $Exact1031));qa_lock_overlay_only=(-not ($Exact1026 -or $Exact1027 -or $Exact1031));exact_1031_helper=[bool]($Exact1031 -and !$Scope1032);exact_1032_helper=[bool]$Scope1032;helper_sha256=(HashFile $exe);exact_installed_1026_helper=[bool]$Exact1026;exact_installed_1027_helper=[bool]$Exact1027
  production_authorized=$false
 }
 $proof|ConvertTo-Json -Depth 8|Set-Content "$helper/c29-native-transaction-receipt.json" -Encoding utf8NoBOM
 $journalReceipt=Join-Path $helper 'c29-journal-receipt.json'
 if(Test-Path $journalReceipt){
  $jr=Get-Content $journalReceipt -Raw|ConvertFrom-Json
  $jr.status='PASS_DURABLE_JOURNAL_AND_NATIVE_UPGRADE_TRANSACTION_QA_NOT_INSTALL'
  $jr.actual_vendor_upgrade='COMPLETED_QA_NOT_INSTALL'
  $jr.native_pre_database_rollback_after_process_restart=($Scenario-eq'interruptions')
   $jr.native_forward_resume_after_pre_msi_crash=($Scenario-eq'interruptions')
   $jr.native_forward_resume_after_post_msi_crash=($Scenario-eq'interruptions')
   $jr.shared_maintenance_lease_conflict_verified=$true
   $jr.lan_policy_preserved=$true
  $jr|ConvertTo-Json -Depth 8|Set-Content $journalReceipt -Encoding utf8NoBOM
 }
 [ordered]@{status='PASS_NATIVE_C30_UPGRADE_TRANSACTION_QA_NOT_INSTALL';checks=$checks;old_profile='PHP8.2.34 Apache2.4.72 MariaDB11.4.12';target_profile='PHP8.5.13 Apache2.4.72 MariaDB11.4.14';source_commit=$env:GITHUB_SHA;release_lock_changed=(-not ($Exact1026 -or $Exact1027 -or $Exact1031));qa_lock_overlay_only=(-not ($Exact1026 -or $Exact1027 -or $Exact1031));exact_1031_helper=[bool]($Exact1031 -and !$Scope1032);exact_1032_helper=[bool]$Scope1032;helper_sha256=(HashFile $exe);exact_installed_1026_helper=[bool]$Exact1026;exact_installed_1027_helper=[bool]$Exact1027;production_authorized=$false}|ConvertTo-Json -Depth 6|Set-Content "$env:RUNNER_TEMP/c29-native-transaction-proof.json" -Encoding utf8NoBOM
}finally{
 if($Scope1032 -and $null-ne$queueHandle){$queueHandle.Dispose()}

 foreach($s in @('SoknaApache','SoknaMariaDB','SoknaMaintenanceSupervisor')){
  $svc=Get-CimInstance Win32_Service -Filter "Name='$s'"
  if($svc -and $svc.PathName-like "*$r*"){Stop-Service $s -ErrorAction SilentlyContinue;& sc.exe delete $s|Out-Null}
 }
 Remove-Item Env:C29_MAINTENANCE_DATA_ROOT -ErrorAction SilentlyContinue
}

# C30 scope: disposable RunAsync transaction, process-restart rollback, and both forward-only crash boundaries.
