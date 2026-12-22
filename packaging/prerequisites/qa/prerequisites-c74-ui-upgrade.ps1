param([switch]$InputsOnly,[ValidateSet('interruptions','normal')][string]$Scenario='interruptions',[switch]$Exact1026,[switch]$Exact1028,[switch]$C76,[switch]$FieldFix,[switch]$SplitRoot,[switch]$Field1031,[switch]$Field1032,[string]$CandidateHelperSha256='b273dd543c212e370e6bb99a44ac37450baddefc7d4e090a1a29fcbc31ee4d0b',[string]$CandidateSourceCommit='65664e52d7fab5fb548da47f5d0d1b64abc56058')
if(($Exact1026 -and $Exact1028) -or ($C76 -and ($Exact1026 -or $Exact1028 -or $InputsOnly))){throw 'EXACT_TARGET_CONFLICT'}
if(($FieldFix -and !$C76) -or ($SplitRoot -and !$FieldFix)){throw 'FIELD_FIX_SCOPE_INVALID'}
if($Field1031 -and ($CandidateHelperSha256 -cnotmatch '^[0-9a-f]{64}$' -or $CandidateSourceCommit -cnotmatch '^[0-9a-f]{40}$')){throw '1031_CANDIDATE_IDENTITY_INVALID'}
if($Field1031 -and (!$C76 -or !$FieldFix -or !$SplitRoot -or $Scenario-ne'normal')){throw '1031_FIELD_SCOPE_INVALID'}
if($Field1032 -and !$Field1031){throw '1032_FIELD_SCOPE_INVALID'}
$targetShellVersion=if($Field1032){'1.0.32'}elseif($Field1031){'1.0.31'}elseif($FieldFix){'1.0.30'}else{'1.0.29'}
$originShellVersion=if($Field1032){'1.0.31'}elseif($Field1031){'1.0.30'}else{'1.0.26'}
$originHelperPin=if($Field1032){'4817ecaf91304732e87e2a7c3558a5c2dcb1b581923d9beec7b950d5c7d6d1b6'}elseif($Field1031){'2df392c78e0d50a62f75f3ec81da3b3d38b580d03bf232aa6f77aa1f076b38b9'}else{'15c16bd1f79950bed0b2f015660af7206010f698553e283aa32cc7d3a4811902'}
$originLockPin=if($Field1031){'59ed1ba9e83023ff0ddba0ba2cbe17dd644d91fa2f74f1927618a5d465984229'}else{'b621cdbfbc75746b2d6a6477d3816f3c452bb6214cbd855cf00cd9f134b63754'}
$oldApacheVersion='2.4.72'
$ErrorActionPreference='Stop'
if($env:RUNNER_ENVIRONMENT-ne'github-hosted'){throw 'DISPOSABLE_RUNNER_REQUIRED'}
foreach($s in @('SoknaApache','SoknaMariaDB','SoknaMaintenanceSupervisor')){if(Get-Service $s -ErrorAction SilentlyContinue){throw 'EXISTING_SERVICE_REFUSED'}}
if(Get-NetTCPConnection -State Listen -LocalPort 3306 -ErrorAction SilentlyContinue){throw 'EXISTING_DB_LISTENER_REFUSED'}
$r=Join-Path $env:RUNNER_TEMP 'c74-ui-upgrade-custom-root'
$helper=Join-Path $env:RUNNER_TEMP 'prerequisites-c29'
if($C76){$r=Join-Path $env:RUNNER_TEMP 'c76-f09-custom-root';$helper=$r}
if($SplitRoot){$helper=Join-Path $env:ProgramFiles 'SOKNA Prerequisites'}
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
if($C76){
 $uninstallKey='HKLM:\SOFTWARE\Microsoft\Windows\CurrentVersion\Uninstall\{BF4DB10B-9F11-4A7A-8B02-1B090FC57B31}_is1'
 $defaultRoot=Join-Path $env:ProgramFiles 'SOKNA Prerequisites'
 if((Test-Path $uninstallKey) -or (Test-Path $defaultRoot)){throw 'C76_EXISTING_SHELL_REFUSED'}
 $oldShell=(Get-ChildItem $(if($Field1032){'exact1031'}elseif($Field1031){'exact1030'}else{'exact1026'}) -Recurse -File -Filter "SOKNA-Prerequisites-Setup-$originShellVersion.exe"|Select-Object -First 1).FullName
 if((HashFile $oldShell)-cne$(if($Field1032){'9c905f10d5b7e7121de82287e525fe1c0d890ddd8b44ef6e4aaece36cb1b87e8'}elseif($Field1031){'8a58d8b5f20bfe54efe3ce6796628e4de01cc34e04f895bbd2c8acb3c23252e5'}else{'7cc82e5e03cba623ecbe3f64dbf13579f09bd7a28f7a8a1873e3a98db222b3e3'})){throw 'C76_ORIGIN_PIN'}
 $p=Start-Process $oldShell -ArgumentList @('/VERYSILENT','/SUPPRESSMSGBOXES','/NORESTART','/SP-',('/DIR="'+$helper+'"'),'/TASKS=""') -Wait -PassThru
 if($p.ExitCode-ne0 -or (HashFile "$helper/SoknaPrerequisitesSetup.exe")-cne$originHelperPin -or (HashFile "$helper/release-lock.json")-cne$originLockPin){throw 'C76_ORIGIN_SHELL_IDENTITY'}
 $installed=Get-ItemProperty $uninstallKey
 if($installed.DisplayVersion-ne$originShellVersion -or $installed.InstallLocation.TrimEnd('\')-ine$helper.TrimEnd('\')){throw 'C76_ORIGIN_ROOT_NOT_REGISTERED'}
 if($Field1032){$checks.origin_1031_exact_shell_at_real_custom_root=$true}elseif($Field1031){$checks.origin_1030_exact_shell_at_real_custom_root=$true}else{$checks.origin_1026_exact_shell_at_real_custom_root=$true}
}
$phpzip=Join-Path $env:RUNNER_TEMP 'php-8.5.13-Win32-vs17-x64.zip'
$oldPhpZip=Join-Path $env:RUNNER_TEMP 'php-8.2.34-Win32-vs16-x64.zip'
$oldApacheZip=Join-Path $env:RUNNER_TEMP 'httpd-2.4.72-261209-Win64-VS18.zip'
$maria=Join-Path $env:RUNNER_TEMP 'sokna-maria-exact-inputs/mariadb-11.4.14-winx64.msi'
New-Item (Split-Path $maria) -ItemType Directory -Force|Out-Null
$apacheSource=(Resolve-Path 'apache-input/httpd-2.4.72-261209-Win64-VS18.zip').Path
$apache=Join-Path $env:RUNNER_TEMP 'httpd-2.4.72-261209-Win64-VS18.zip'
Copy-Item $apacheSource $apache -Force
Fetch $phpzip 36539776 '792fe1553895ee98f9bc3c9d50c539910f7d0066676a6523207ca91429d4d475' $(if($Exact1028 -or $C76){'https://downloads.php.net/~windows/releases/archives/php-8.5.13-Win32-vs17-x64.zip'}else{'https://downloads.php.net/~windows/releases/php-8.5.13-Win32-vs17-x64.zip'})
Fetch $oldPhpZip 33585038 '6df2a5f59f10f08022bede47a26d61c3c16756c54d86aad58503dc8a9d3c25ad' 'https://downloads.php.net/~windows/releases/archives/php-8.2.34-Win32-vs16-x64.zip'
# Historical 2.4.71 remains unaccepted; reuse exact 2.4.72 for the independent baseline.
Fetch $maria 88903680 'a5ce9558d2af6fd960185719a2b0659a2dd9dc91ef0ef772d22b7ce241a72c3c' $(if($FieldFix){'https://archive.mariadb.org/mariadb-11.4.14/winx64-packages/mariadb-11.4.14-winx64.msi'}else{'https://mirror.ossplanet.net/mariadb/mariadb-11.4.14/winx64-packages/mariadb-11.4.14-winx64.msi'})
Pin $apache 14809387 '12940ba85884332b3cbf6c0e3b03dd74819087df6bc42032b4105b7d847c61a2'
if($Field1031){
 $alternates=@(
 @{url='https://www.apachelounge.com/download/VS18/binaries/httpd-2.4.68-260617-Win64-VS18.zip';sha='eac38a9f8d21b6ba0817cd1576a3d291cc771afd3c6a210d120bdea6f4aa4aeb'},
 @{url='https://fossies.org/windows/www/httpd-2.4.68-260610-Win64-VS18.zip';sha='383a9c68407cb0b8e5fd8725c6f37493483ef94848642bea09bd1eed76044ae3'}
 )
 $old68=Join-Path $env:RUNNER_TEMP 'apache-historical-2.4.68.zip'
 foreach($a in $alternates){
   & curl.exe --fail --location --proto '=https' --proto-redir '=https' --connect-timeout 10 --max-time 40 --output $old68 $a.url
   if($LASTEXITCODE-eq0 -and (HashFile $old68)-ceq$a.sha){$oldApacheZip=$old68;$oldApacheVersion='2.4.68';break}
   Remove-Item $old68 -ErrorAction SilentlyContinue
 }
 Write-Host "1031_APACHE_BASELINE=$oldApacheVersion; not exact September field binary"
}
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
 if os.environ['C31_INPUTS_ONLY']!='YES': z.extractall(r/'Web')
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
 [ordered]@{status='PASS_EXACT_INPUTS_AND_BASELINE_APACHE_PHP_MODULE_LOAD';source_commit=$env:GITHUB_SHA;baseline='PHP8.2.34 Apache2.4.72 MariaDB11.4.12';historical_apache_upgrade='OPEN';pins=@($pins);old_msi_publisher=(Get-AuthenticodeSignature $old).SignerCertificate.Subject;target_msi_publisher=(Get-AuthenticodeSignature $maria).SignerCertificate.Subject;production_authorized=$false}|ConvertTo-Json -Depth 6|Set-Content "$env:RUNNER_TEMP/c31-fixture-admission.json" -Encoding utf8
 Remove-Item $probeRoot -Recurse -Force
 return
}
$slot=Join-Path $r 'Web'
if(!(Test-Path "$slot/VERSION.txt") -or ((Get-Item $slot).Attributes -band [IO.FileAttributes]::ReparsePoint)){throw 'C73_PHYSICAL_WEB_REQUIRED'}
$infra=Join-Path $r 'Infrastructure';$php=Join-Path $infra 'PHP';$ap=Join-Path $infra 'Apache';$mdb=Join-Path $infra 'MariaDB';$db=Join-Path $r 'Data\MariaDB'
New-Item $infra,"$r/Data",$db,"$r/Logs" -ItemType Directory -Force|Out-Null
Expand-Archive $oldPhpZip $php
Expand-Archive $oldApacheZip "$r/apache-dist"
Move-Item "$r/apache-dist/Apache24" $ap
if($Field1031){
 $versionOutput=& "$ap/bin/httpd.exe" -v
 if($LASTEXITCODE-ne0 -or ($versionOutput -join ' ')-notmatch ('Apache/'+[regex]::Escape($oldApacheVersion))){throw '1031_APACHE_BASELINE_NOT_VERIFIED'}
}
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
if($Field1031){
 $mods=& $httpd -l
 if(($mods -join ' ')-notmatch 'mod_log_config\.c'){Add-Content $conf 'LoadModule log_config_module modules/mod_log_config.so' -Encoding ascii}
 Add-Content $conf 'LogFormat "%h %l %u %t \"%r\" %>s %b" common' -Encoding ascii
 Add-Content $conf 'CustomLog "logs/access_log" common' -Encoding ascii
}
[ordered]@{format='sokna-infrastructure-state-v1';root=$r;paths=@{apache=$ap;mariadb=$mdb;local_web_root="$r/Web";mariadb_data=$db};endpoints=@{local_web=@{host='127.0.0.1';port=$port;origin="http://127.0.0.1:$port/";base_url="http://127.0.0.1:$port/"}}}|ConvertTo-Json -Depth 7|Set-Content "$infra/infrastructure-state.json" -Encoding utf8
[ordered]@{Enabled=$false;Network='';Profile='Private'}|ConvertTo-Json -Depth 3|Set-Content "$infra/lan-access-v1.json" -Encoding utf8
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
'@|Set-Content $setup -Encoding utf8
 & "$php/php.exe" $setup
 if($LASTEXITCODE-ne0){throw 'ACTUAL_CAFE_SETUP'}
 $checks.actual_cafe_setup_on_old_profile=$true
 if($Field1031){
  $wv=(Get-Content "$slot/VERSION.txt" -Raw).Trim()
  $token=[regex]::Match($wv,'\.(?<v>\d+[a-z]+)(?:-|$)',[Text.RegularExpressions.RegexOptions]::IgnoreCase).Groups['v'].Value
  if(!$token){$token='local'}
  $releaseSlot=Join-Path $r "Web.release.$token-0123456789ab"
  Move-Item -LiteralPath $slot -Destination $releaseSlot
  & cmd.exe /d /c mklink /J "$slot" "$releaseSlot"
  if($LASTEXITCODE-ne0 -or !(Test-Path "$slot/VERSION.txt") -or !((Get-Item $slot).Attributes -band [IO.FileAttributes]::ReparsePoint)){throw '1031_TRUSTED_LINK_FIXTURE_FAILED'}
  $checks.web_sibling_link_fixture_established=$true
 }
 # Stop before invoking product repair; the service is owned by this root.
 & $httpd -t -f $conf
 if($LASTEXITCODE-ne0){throw 'ACTUAL_APACHE_CONFIG'}
 & $httpd -k install -n SoknaApache -f $conf
 if($LASTEXITCODE-ne0 -or !(Get-Service SoknaApache -ErrorAction SilentlyContinue)){throw 'FIXTURE_APACHE_REGISTER'}
 if((Get-Service SoknaApache).Status-ne'Stopped'){Stop-Service SoknaApache}
Start-Service SoknaMariaDB
Start-Service SoknaApache
if((Get-Service SoknaApache).Status-ne'Running' -or (Get-Service SoknaMariaDB).Status-ne'Running'){throw 'C29_BASELINE_SERVICES_NOT_RUNNING'}

 if($C76){
  if((HashFile "$helper/release-lock.json")-cne$originLockPin){throw 'C76_ORIGIN_LOCK_CHANGED'}
 }elseif($Exact1026 -or $Exact1028){
  if((HashFile "$helper/release-lock.json")-cne$(if($Exact1028){'d710676304b95094af6d45ad651fd04460437abd5dcf48485eb90da8869dad7d'}else{'b621cdbfbc75746b2d6a6477d3816f3c452bb6214cbd855cf00cd9f134b63754'})){throw 'C35_EXACT_LOCK_CHANGED'}
 }else{
 # Only the disposable build output's lock is overlaid, not repository pins.
 $lock=Get-Content "$helper/release-lock.json" -Raw|ConvertFrom-Json
 $a=$lock.artifacts|Where-Object dependency -eq apache;$a.id='apache-2.4.72-vs18-x64';$a.source_url='https://www.apachelounge.com/download/VS18/binaries/httpd-2.4.72-261209-Win64-VS18.zip';$a.fallback_urls=@();$a.version='2.4.72-261209-vs18-x64';$a.filename='httpd-2.4.72-261209-Win64-VS18.zip';$a.sha256='12940ba85884332b3cbf6c0e3b03dd74819087df6bc42032b4105b7d847c61a2';$a.size=14809387
 $a=$lock.artifacts|Where-Object dependency -eq php;$a.id='php-8.5.13-ts-x64';$a.source_url='https://downloads.php.net/~windows/releases/php-8.5.13-Win32-vs17-x64.zip';$a.fallback_urls=@();$a.version='8.5.13';$a.filename='php-8.5.13-Win32-vs17-x64.zip';$a.sha256='792fe1553895ee98f9bc3c9d50c539910f7d0066676a6523207ca91429d4d475';$a.size=36539776
 $a=$lock.artifacts|Where-Object dependency -eq mariadb;$a.id='mariadb-11.4.14-x64';$a.source_url='https://mirror.ossplanet.net/mariadb/mariadb-11.4.14/winx64-packages/mariadb-11.4.14-winx64.msi';$a.fallback_urls=@();$a.authenticode.required=$true;$a.authenticode.publisher_contains="MariaDB";$a.version='11.4.14';$a.filename='mariadb-11.4.14-winx64.msi';$a.sha256='a5ce9558d2af6fd960185719a2b0659a2dd9dc91ef0ef772d22b7ce241a72c3c';$a.size=88903680
 $lock|ConvertTo-Json -Depth 12|Set-Content "$helper/release-lock.json" -Encoding utf8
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
 if($Field1031){
   $qaRequest='1031-locked-access-log-fixture'
   $null=Invoke-WebRequest -Uri "http://127.0.0.1:$port/login.php?qa=$qaRequest" -UseBasicParsing
   $liveLog="$ap/logs/access_log"
   if(!(Test-Path $liveLog)){throw '1031_ACTIVE_LOG_MISSING'}
   $locked=$false
   try{$probeStream=[IO.File]::OpenRead($liveLog);$probeStream.Dispose()}catch [IO.IOException]{$locked=$true}
   $checks.actual_running_log_blocks_old_openread=$locked
   Write-Host "1031_LIVE_LOG_OLD_READ_COLLISION=$locked"
 }
 $before=@{};foreach($f in @("$r/config.php","$r/install.lock","$slot/.sokna-installation.json",$conf,"$db/my.ini","$php/php.ini","$infra/lan-access-v1.json")){$before[$f]=HashFile $f}
  if($C76){
   $built=Join-Path $env:RUNNER_TEMP 'c76-f09-build'
   $newShell=Join-Path $built ('installer/SOKNA-Prerequisites-Setup-'+$targetShellVersion+'.exe')
   $newHelper=Join-Path $built 'publish/SoknaPrerequisitesSetup.exe'
   $targetLock=Join-Path $built 'publish/release-lock.json'
    if($Field1031 -and (HashFile $newHelper)-cne$CandidateHelperSha256){throw '1031_VISUAL_CANDIDATE_PIN'}
   if((HashFile $targetLock)-cne$(if($FieldFix){'59ed1ba9e83023ff0ddba0ba2cbe17dd644d91fa2f74f1927618a5d465984229'}else{'d710676304b95094af6d45ad651fd04460437abd5dcf48485eb90da8869dad7d'}) -or (Get-Item $newHelper).VersionInfo.ProductVersion-cne$targetShellVersion){throw 'C76_TARGET_IDENTITY'}
   $artifactIndex=Get-Content (Join-Path $built 'installer/artifact-index.json') -Raw|ConvertFrom-Json
   if($artifactIndex.version-cne$targetShellVersion -or $artifactIndex.sha256-cne(HashFile $newShell)){throw 'C76_BUILD_INDEX'}
   $shellProof=Join-Path $env:RUNNER_TEMP 'c76-f09-proof'
   New-Item $shellProof -ItemType Directory -Force|Out-Null
   $apacheScm=Get-CimInstance Win32_Service -Filter "Name='SoknaApache'"
   $mariaScm=Get-CimInstance Win32_Service -Filter "Name='SoknaMariaDB'"
   foreach($svc in @($apacheScm,$mariaScm)){
    if(!$svc -or $svc.State-ne'Running' -or !$svc.ProcessId){throw 'C76_REAL_SERVICE_NOT_RUNNING'}
    $process=Get-CimInstance Win32_Process -Filter "ProcessId=$($svc.ProcessId)"
    if(!$process -or !$process.ExecutablePath.StartsWith($r+'\', [StringComparison]::OrdinalIgnoreCase) -or $process.ExecutablePath -match '\\cmd\.exe$'){throw 'C76_SERVICE_PROCESS_OWNERSHIP'}
   }
   $apacheReg='HKLM:\SYSTEM\CurrentControlSet\Services\SoknaApache\Parameters'
   $apacheConfigArgs=@()
   if(Test-Path -LiteralPath $apacheReg){
     $ar=Get-Item -LiteralPath $apacheReg
     if($ar.GetValueNames() -contains 'ConfigArgs'){
       $apacheConfigArgs=@($ar.GetValue('ConfigArgs'))
       [ordered]@{kind=$ar.GetValueKind('ConfigArgs').ToString();args=$apacheConfigArgs;expected_config=$conf;disposable_only=$true}|ConvertTo-Json -Depth 4|Set-Content "$shellProof/apache-configargs.json" -Encoding utf8
     }
   }
   [ordered]@{apache_image=$apacheScm.PathName;maria_image=$mariaScm.PathName;apache_pid=$apacheScm.ProcessId;maria_pid=$mariaScm.ProcessId;origin_shell=$originShellVersion;root=$r;baseline_database_version=($baselineVersion -join '').Trim();baseline_http=$baselineHttp.StatusCode}|ConvertTo-Json|Set-Content "$shellProof/before-shell.json" -Encoding utf8
   if($SplitRoot){
    if((Test-Path "$r/SoknaPrerequisitesSetup.exe") -or $helper.TrimEnd('\')-ieq$r.TrimEnd('\')){throw 'F09_SPLIT_ROOT_NOT_ESTABLISHED'}
    if(!$Field1031){
    $old1029=(Get-ChildItem exact1029 -Recurse -File -Filter 'SOKNA-Prerequisites-Setup-1.0.29.exe'|Select-Object -First 1).FullName
    if((HashFile $old1029)-cne'48241d69eaa63e31456f57c2c349822ab3e589d78217ea194d21f9de07db2828'){throw 'F09_1029_PIN'}
    $oldLog="$shellProof/field-reproduction-1029.log"
    $p=Start-Process $old1029 -ArgumentList @('/VERYSILENT','/SUPPRESSMSGBOXES','/NORESTART','/SP-',('/LOG="'+$oldLog+'"')) -Wait -PassThru
    if($p.ExitCode-eq0 -or (Get-Content $oldLog -Raw)-notmatch 'SCM_ROOT_HELPER_IDENTITY_UNVERIFIED'){throw 'F09_FIELD_FAILURE_NOT_REPRODUCED'}
    if((HashFile "$helper/SoknaPrerequisitesSetup.exe")-cne$originHelperPin -or (Get-ItemProperty $uninstallKey).DisplayVersion-cne'1.0.26'){throw 'F09_REPRODUCTION_MUTATED_SHELL'}
    $checks.exact_1029_field_error_reproduced=$true
    }
    $p=Start-Process $newShell -ArgumentList @('/VERYSILENT','/SUPPRESSMSGBOXES','/NORESTART','/SP-','/TASKS=""',('/LOG="'+$shellProof+'/registered-split-upgrade.log"')) -Wait -PassThru
    if($p.ExitCode-ne0){throw "F09_REGISTERED_SPLIT_UPGRADE_EXIT_$($p.ExitCode)"}
    $now=Get-ItemProperty $uninstallKey
    if($now.DisplayVersion-cne$targetShellVersion -or $now.InstallLocation.TrimEnd('\')-ine$helper.TrimEnd('\') -or (HashFile "$helper/SoknaPrerequisitesSetup.exe")-cne(HashFile $newHelper) -or (Test-Path "$r/SoknaPrerequisitesSetup.exe")){throw 'F09_REGISTERED_SPLIT_ROOT_READBACK'}
    $checks.registered_split_shell_upgrade=$true
   }
   # Only disposable missing Uninstall metadata; do not touch the real SCM owner or configuration.
   Remove-Item $uninstallKey -Recurse -Force
   if(Test-Path $uninstallKey){throw 'C76_MISSING_METADATA_NOT_ESTABLISHED'}
   $p=Start-Process $newShell -ArgumentList @('/VERYSILENT','/SUPPRESSMSGBOXES','/NORESTART','/SP-','/TASKS=""',('/LOG="'+$shellProof+'/shell-upgrade.log"')) -Wait -PassThru
   if($p.ExitCode-ne0){throw "C76_REAL_SCM_SHELL_UPGRADE_EXIT_$($p.ExitCode)"}
   $now=Get-ItemProperty $uninstallKey
   if($now.DisplayVersion-ne$targetShellVersion -or $now.InstallLocation.TrimEnd('\')-ine$helper.TrimEnd('\') -or (!$SplitRoot -and (Test-Path $defaultRoot)) -or ($SplitRoot -and (Test-Path "$r/SoknaPrerequisitesSetup.exe")) -or (HashFile "$helper/SoknaPrerequisitesSetup.exe")-cne(HashFile $newHelper) -or (HashFile "$helper/release-lock.json")-cne(HashFile $targetLock)){throw 'C76_REAL_SCM_ROOT_READBACK'}
   if((Get-Service SoknaApache).Status-ne'Running' -or (Get-Service SoknaMariaDB).Status-ne'Running'){throw 'C76_SHELL_CHANGED_SERVICE_STATUS'}
   foreach($f in $before.Keys){if((HashFile $f)-cne$before[$f]){throw 'C76_SHELL_MUTATED_PROTECTED_FILE'}}
   $checks.missing_uninstall_recovered_from_running_real_scm=$true
   $checks.no_parallel_default_root=$true
   if($SplitRoot){$checks.split_root_missing_registration_recovered=$true}
   if($FieldFix){
    $checks.field_fix_exact_shell=$true
    # Disposable fixture only: a missing lock must refuse and produce an actionable diagnostic without touching the service/data root.
    $missingLock="$helper/release-lock.json"; $heldLock="$helper/release-lock.qa-held.json"
    $diagLog="$shellProof/diagnostic-missing-lock.log"
    $beforeDiagHelper=HashFile "$helper/SoknaPrerequisitesSetup.exe"
    Move-Item -LiteralPath $missingLock -Destination $heldLock
    try{
     $p=Start-Process $newShell -ArgumentList @('/VERYSILENT','/SUPPRESSMSGBOXES','/NORESTART','/SP-',('/LOG="'+$diagLog+'"')) -Wait -PassThru
     $logText=Get-Content $diagLog -Raw
     if($p.ExitCode-eq0 -or $logText-notmatch 'SCM_SHELL_IDENTITY_UNVERIFIED' -or $logText-notmatch 'SOKNA_SHELL_LOCK_MISSING' -or $logText-notmatch 'SOKNA_F09_DIAGNOSTIC_REPORT='){throw 'F09_ACTIONABLE_REFUSAL_NOT_PROVEN'}
     $line=(Get-Content $diagLog|Where-Object {$_ -match 'SOKNA_F09_DIAGNOSTIC_REPORT='}|Select-Object -Last 1)
     $diagPath=($line -split 'SOKNA_F09_DIAGNOSTIC_REPORT=',2)[1].Trim()
     if(!(Test-Path -LiteralPath $diagPath)){throw 'F09_DIAGNOSTIC_FILE_MISSING'}
     $diag=Get-Content -LiteralPath $diagPath -Raw -Encoding UTF8
     if(!$diag.Contains('راهکار:') -or !$diag.Contains('release-lock.json') -or !$diag.Contains($helper) -or !$diag.Contains($r)){throw 'F09_DIAGNOSTIC_CONTENT_MISSING'}
     Copy-Item -LiteralPath $diagPath -Destination "$shellProof/preflight-diagnostic.txt"
     if((HashFile "$helper/SoknaPrerequisitesSetup.exe")-cne$beforeDiagHelper -or (Test-Path $missingLock) -or (Get-Service SoknaApache).Status-ne'Running' -or (Get-Service SoknaMariaDB).Status-ne'Running'){throw 'F09_REFUSAL_MUTATED_INSTALLATION'}
     foreach($f in $before.Keys){if((HashFile $f)-cne$before[$f]){throw 'F09_REFUSAL_MUTATED_PROTECTED_FILE'}}
     $checks.missing_lock_actionable_report_and_no_mutation=$true
    }finally{Move-Item -LiteralPath $heldLock -Destination $missingLock}
    if((HashFile $missingLock)-cne(HashFile $targetLock)){throw 'F09_DISPOSABLE_LOCK_RESTORE'}
   }
   $checks.exact_target_installed_from_current_factory=$true
  }
  $exe="$helper/SoknaPrerequisitesSetup.exe"
  if($Exact1026 -and ((Get-Item $exe).VersionInfo.ProductVersion-cne'1.0.26')){throw 'C35_HELPER_VERSION_DRIFT'}
  if($Exact1028 -and (((Get-Item $exe).VersionInfo.ProductVersion-cne'1.0.28') -or (HashFile $exe)-cne'072e0d6df0525ea62f6fe6ede01b9f25e5db89a2f77e6426725908b0db1bc3cf')){throw 'C70_HELPER_PIN'}
  if((Get-Service SoknaMaintenanceSupervisor).Status-ne'Stopped'){throw 'C30_MAINTENANCE_SUPERVISOR_MUST_REMAIN_STOPPED'}


  # Exact local target dependencies. No download by the installed helper.
  $kit=Join-Path $env:RUNNER_TEMP 'c74-local-inputs'
  $proof=Join-Path $env:RUNNER_TEMP 'c74-ui-proof'
  New-Item $kit,$proof -ItemType Directory -Force|Out-Null
  $root=$r
  function Hash($path){HashFile $path}
  function Need($ok,$code){if(!$ok){Set-Content "$proof/failure.txt" $code;throw $code}}
  $lock=Get-Content "$helper/release-lock.json" -Raw|ConvertFrom-Json
  foreach($art in $lock.artifacts){
    $from=switch($art.dependency){
      'php' {$phpzip}
      'apache' {$apache}
      'mariadb' {$maria}
      'vc_runtime' {(Get-ChildItem vc-input -Recurse -File -Filter $art.filename|Select-Object -First 1).FullName}
      default {throw 'UNEXPECTED_DEPENDENCY'}
    }
    Pin $from $art.size $art.sha256
    if($art.authenticode.required){$sig=Get-AuthenticodeSignature $from;Need ($sig.Status-eq'Valid' -and $sig.SignerCertificate.Subject-like ('*'+$art.authenticode.publisher_contains+'*')) ('SIGNED_INPUT_'+$art.dependency)}
    Copy-Item $from (Join-Path $kit $art.filename)
    Pin (Join-Path $kit $art.filename) $art.size $art.sha256
  }
  $checks.exact_four_local_vendor_inputs=$true
  if($C76){
   Copy-Item $newShell,(Join-Path $built 'installer/artifact-index.json'),$targetLock,(Join-Path (Get-Location) 'packaging/prerequisites/README_FA.md') $kit
   $entries=@(Get-ChildItem $kit -File|Sort-Object Name|ForEach-Object {[ordered]@{file=$_.Name;size=$_.Length;sha256=(HashFile $_.FullName)}})
   [ordered]@{format='sokna-prerequisites-offline-kit-qa-v1';version=$targetShellVersion;source_commit=$env:GITHUB_SHA;status='QA_ONLY_NOT_INSTALL';files=$entries;production_authorized=$false}|ConvertTo-Json -Depth 6|Set-Content "$kit/kit-manifest.json" -Encoding utf8
   $checks.exact_offline_kit_inputs_composed=$true
  }
  $reg='HKLM:\SOFTWARE\Microsoft\VisualStudio\14.0\VC\Runtimes\x64'
  $vc=Get-ItemProperty $reg -ErrorAction Stop
  Need ($vc.Installed-eq1 -and [version]$vc.Version.TrimStart('v')-ge[version]'14.51.36247.0') 'RUNNER_RUNTIME_NOT_COMPATIBLE_FOR_OLD_ENGINE_FIXTURE'
  $vcBefore=$vc.Version
  $checks.harness_did_not_install_or_remove_runtime=$true
  $env:HTTP_PROXY='http://127.0.0.1:1';$env:HTTPS_PROXY='http://127.0.0.1:1';$env:ALL_PROXY='http://127.0.0.1:1';$env:NO_PROXY='127.0.0.1,localhost'
Add-Type -AssemblyName UIAutomationClient
Add-Type -AssemblyName UIAutomationTypes
Add-Type -AssemblyName System.Windows.Forms
# Find and click only normal visible, enabled controls of the exact setup PID.
# Native window enumeration avoids a blocked UIA provider while a modal is open.
Add-Type -TypeDefinition @'
using System;
using System.Text;
using System.Collections.Generic;
using System.Runtime.InteropServices;
public static class C36VisibleUi {
 private delegate bool EnumProc(IntPtr h, IntPtr param);
 [DllImport("user32.dll")] private static extern bool EnumWindows(EnumProc cb,IntPtr p);
 [DllImport("user32.dll")] private static extern bool EnumChildWindows(IntPtr parent,EnumProc cb,IntPtr p);
 [DllImport("user32.dll")] private static extern uint GetWindowThreadProcessId(IntPtr h,out uint pid);
 [DllImport("user32.dll")] private static extern bool IsWindowVisible(IntPtr h);
 [DllImport("user32.dll")] private static extern bool IsWindowEnabled(IntPtr h);
 [DllImport("user32.dll",CharSet=CharSet.Unicode)] private static extern int GetWindowText(IntPtr h,StringBuilder s,int n);
 [DllImport("user32.dll",CharSet=CharSet.Unicode)] private static extern int GetClassName(IntPtr h,StringBuilder s,int n);
 [DllImport("user32.dll",CharSet=CharSet.Unicode)] private static extern IntPtr SendMessageTimeout(IntPtr h,uint msg,IntPtr wp,StringBuilder lp,uint flags,uint timeout,out IntPtr result);
 [DllImport("user32.dll",CharSet=CharSet.Unicode)] private static extern bool PostMessage(IntPtr h,uint msg,IntPtr wp,IntPtr lp);
 private static string Text(IntPtr h){
  var s=new StringBuilder(512);GetWindowText(h,s,s.Capacity);
  if(s.Length==0){IntPtr result;SendMessageTimeout(h,0x000D,(IntPtr)s.Capacity,s,2,2000,out result);}
  return s.ToString();
 }
 private static bool Own(IntPtr h,int pid){uint id;GetWindowThreadProcessId(h,out id);return id==(uint)pid;}
 public static string[] Titles(int pid){
  var rows=new List<string>();
  EnumWindows(delegate(IntPtr h,IntPtr p){if(Own(h,pid)&&IsWindowVisible(h)) rows.Add(Text(h));return true;},IntPtr.Zero);
  return rows.ToArray();
 }
 public static IntPtr Button(int pid,string title){
  var matches=new List<IntPtr>();
  EnumWindows(delegate(IntPtr top,IntPtr p){
   if(!Own(top,pid)||!IsWindowVisible(top)||!IsWindowEnabled(top))return true;
   EnumChildWindows(top,delegate(IntPtr h,IntPtr ignored){
    if(!Own(h,pid)||!IsWindowVisible(h)||!IsWindowEnabled(h))return true;
    var cls=new StringBuilder(256);GetClassName(h,cls,cls.Capacity);
    if(cls.ToString().IndexOf("BUTTON",StringComparison.OrdinalIgnoreCase)>=0&&Text(h)==title)matches.Add(h);
    return true;
   },IntPtr.Zero);return true;
  },IntPtr.Zero);
  return matches.Count==1?matches[0]:IntPtr.Zero;
 }
 public static bool Responding(int pid){
    bool seen=false, ok=true;
    EnumWindows(delegate(IntPtr h,IntPtr p){if(Own(h,pid)&&IsWindowVisible(h)){
      seen=true;IntPtr result;
      if(SendMessageTimeout(h,0,IntPtr.Zero,new StringBuilder(1),2,1500,out result)==IntPtr.Zero)ok=false;
    }return true;},IntPtr.Zero);
    return seen&&ok;
  }
  public static bool HasText(int pid,string expected){
  bool found=false;
  EnumWindows(delegate(IntPtr top,IntPtr p){
   if(!Own(top,pid)||!IsWindowVisible(top)||!IsWindowEnabled(top))return true;
   EnumChildWindows(top,delegate(IntPtr h,IntPtr ignored){
    if(Own(h,pid)&&IsWindowVisible(h)&&Text(h)==expected){found=true;return false;}
    return true;
   },IntPtr.Zero);return !found;
  },IntPtr.Zero);return found;
 }
 public static bool Click(int pid,IntPtr button){
  return button!=IntPtr.Zero&&Own(button,pid)&&IsWindowVisible(button)&&IsWindowEnabled(button)&&PostMessage(button,0x00F5,IntPtr.Zero,IntPtr.Zero);
 }
}
'@
$AE=[System.Windows.Automation.AutomationElement]
$tree=[System.Windows.Automation.TreeScope]
$proc=Start-Process $exe -ArgumentList @('--source-directory',('"'+$kit+'"')) -PassThru
function Windows {
 $c=New-Object System.Windows.Automation.PropertyCondition($AE::ProcessIdProperty,$proc.Id)
 @($AE::RootElement.FindAll($tree::Children,$c))
}
function Elements($property,$value){
 $c=New-Object System.Windows.Automation.PropertyCondition($property,$value)
 foreach($win in Windows){foreach($e in $win.FindAll($tree::Descendants,$c)){ $e }}
}
function Button($name){ $h=[C36VisibleUi]::Button($proc.Id,$name); if($h-ne[IntPtr]::Zero){return $h} }
function WaitFor([scriptblock]$fn,[int]$seconds,[string]$code){
 $end=(Get-Date).AddSeconds($seconds)
 do{
  $proc.Refresh();Need (!$proc.HasExited) 'UI_PROCESS_EXITED'
  try{$v=&$fn;if($v){return $v}}catch [System.Windows.Automation.ElementNotAvailableException]{}
  Start-Sleep -Milliseconds 500
 }while((Get-Date)-lt$end)
 Need $false $code
}
function Click($name,[int]$seconds=90){
 $e=WaitFor {Button $name} $seconds ('UI_BUTTON_MISSING_'+$name)
 Write-Host ('UI_ACTION '+$name)
 Need ([C36VisibleUi]::Click($proc.Id,$e)) 'UI_VISIBLE_CLICK_FAILED'
}
function Select-Tab($name){
 $tab=@(Elements $AE::NameProperty $name|Where-Object {$_.Current.ControlType -eq [System.Windows.Automation.ControlType]::TabItem})
 Need ($tab.Count -eq 1) 'TAB_NOT_UNIQUE'
 $tab[0].GetCurrentPattern([System.Windows.Automation.SelectionItemPattern]::Pattern).Select()
}
function Read-RepairObservation($label){
 # Wait for the user-facing Analyze action to finish, not for a mode to be admitted.
 $null=WaitFor {Button 'بررسی وضعیت'} 120 'ANALYZE_NOT_READY'
 Click 'بررسی وضعیت'
 Start-Sleep -Seconds 2
 $null=WaitFor {Button 'بررسی وضعیت'} 120 'ANALYZE_NOT_COMPLETE'
 Select-Tab 'وضعیت و عملیات'
 $radios=@(Elements $AE::ControlTypeProperty ([System.Windows.Automation.ControlType]::RadioButton)|ForEach-Object {
  $sel=$null;$toggle=$null;$selected=$null
  if($_.TryGetCurrentPattern([System.Windows.Automation.SelectionItemPattern]::Pattern,[ref]$sel)){$selected=$sel.Current.IsSelected}
  elseif($_.TryGetCurrentPattern([System.Windows.Automation.TogglePattern]::Pattern,[ref]$toggle)){$selected=$toggle.Current.ToggleState.ToString()}
  @{name=$_.Current.Name;enabled=$_.Current.IsEnabled;offscreen=$_.Current.IsOffscreen;selected=$selected}
 })
 $nativeRepair=([C36VisibleUi]::Button($proc.Id,'تعمیر نصب موجود') -ne [IntPtr]::Zero)
 $nativeStart=([C36VisibleUi]::Button($proc.Id,'شروع') -ne [IntPtr]::Zero)
 # screenshot only the exact disposable helper's overview, after ensuring no password fields are visible.
 try{
  $pwVisible=@(Elements $AE::IsPasswordProperty $true|Where-Object {!$_.Current.IsOffscreen})
  $win=@(Windows|Where-Object {!$_.Current.IsOffscreen}|Select-Object -First 1)
  if($pwVisible.Count -eq 0 -and $win.Count -eq 1){
   Add-Type -AssemblyName System.Drawing
   $rect=$win[0].Current.BoundingRectangle
   $bounds=[System.Windows.Forms.Screen]::PrimaryScreen.Bounds
   if($rect.Width -gt 100 -and $rect.Height -gt 100 -and $rect.X -ge $bounds.Left -and $rect.Y -ge $bounds.Top -and $rect.Right -le $bounds.Right -and $rect.Bottom -le $bounds.Bottom){
    $bmp=New-Object System.Drawing.Bitmap([int]$rect.Width,[int]$rect.Height)
    $g=[System.Drawing.Graphics]::FromImage($bmp)
    try{$g.CopyFromScreen([int]$rect.X,[int]$rect.Y,0,0,$bmp.Size);$bmp.Save("$proof/$label-overview.png",[System.Drawing.Imaging.ImageFormat]::Png)}finally{$g.Dispose();$bmp.Dispose()}
   }
  }
 }catch{Write-Host 'OVERVIEW_SCREENSHOT_UNAVAILABLE'}
 Select-Tab 'جزئیات و عیب‌یابی'
 if(Button 'جزئیات تخصصی'){Click 'جزئیات تخصصی';$null=WaitFor {Button 'بازگشت به خلاصه'} 30 'TECHNICAL_TAB_NOT_READY'}
 Need ([bool](Button 'بازگشت به خلاصه')) 'TECHNICAL_REPORT_NOT_SELECTED'
 Set-Clipboard -Value 'C37_REPORT_PENDING'
 Click 'کپی گزارش'
 $report=WaitFor {
   try{$v=Get-Clipboard -Raw;if($v -and $v.StartsWith('{')){$j=$v|ConvertFrom-Json;if($j.observation){$j}}}catch{}
 } 30 'SANITIZED_OBSERVATION_NOT_AVAILABLE'
 $o=$report.observation
 $services=@(foreach($name in @('SoknaApache','SoknaMariaDB')){
   $scm=Get-CimInstance Win32_Service -Filter ("Name='"+$name+"'")
   @{name=$name;state=$scm.State;pid=$scm.ProcessId;path_owned=[bool]($scm.PathName -like "*$root*")}
 })
 # Store only allowlisted diagnostic fields. No raw config, account data, clipboard or full network report.
 $safe=[ordered]@{phase=$label;CanRepair=$o.CanRepair;CanInstall=$o.CanInstall;CanRecover=$o.CanRecover;State=$o.State;StandardLayout=$o.StandardLayout;LayoutIssues=@($o.LayoutIssues);DataStatus=$o.DataStatus;StateStatus=$o.StateStatus;SelectedRoot=$o.SelectedRoot;DetectedRoot=$o.DetectedRoot;ActualPort=$o.ActualPort;SavedPort=$o.SavedPort;DocumentRoot=$o.DocumentRoot;ActualData=$o.ActualData;Apache=@{status=$o.Apache.Status;root=$o.Apache.Root;executable=$o.Apache.Executable;config=$o.Apache.Config};Maria=@{status=$o.Maria.Status;root=$o.Maria.Root;executable=$o.Maria.Executable;config=$o.Maria.Config};scm=$services;ui_radios=$radios;native_repair_enabled_visible=$nativeRepair;native_start_enabled_visible=$nativeStart}
 $safe|ConvertTo-Json -Depth 7|Set-Content "$proof/$label-observation.json" -Encoding utf8
 Set-Clipboard -Value 'C37_REPORT_CAPTURED'
 Select-Tab 'وضعیت و عملیات'
 return $o
}

  $queueHandle=$null
  try{
    if($Field1032){
      $queuePath=Join-Path $r 'Data/print-worker/queue.db'
      New-Item (Split-Path $queuePath) -ItemType Directory -Force|Out-Null
      [IO.File]::WriteAllText($queuePath,'synthetic-existing-print-job')
      $queueHandle=[IO.File]::Open($queuePath,[IO.FileMode]::Open,[IO.FileAccess]::ReadWrite,[IO.FileShare]::None)
      $blocked=$false;try{$test=[IO.File]::OpenRead($queuePath);$test.Dispose()}catch [IO.IOException]{$blocked=$true}
      Need $blocked '1032_QUEUE_LOCK_NOT_REPRODUCED'
      $checks.exclusive_print_queue_lock_reproduced=$true
    }
    $obs=Read-RepairObservation 'before-upgrade'
    Need ($obs.SelectedRoot-eq$r -and $obs.DetectedRoot-eq$r -and $obs.CanRepair -and !$obs.CanInstall -and $obs.ActualPort-eq$port) 'UI_ACTUAL_OWNER_NOT_ADMITTED'
    if(Button 'تعمیر نصب موجود'){Click 'تعمیر نصب موجود'}
    Click 'شروع'
    if($Field1031){
     Need ($obs.RetainedLinkedRepair -and $obs.WebResolutionDetail-eq'production_sibling_slot') '1031_TRUSTED_LINK_NOT_ADMITTED'
     $null=WaitFor {[C36VisibleUi]::HasText($proc.Id,'ارتقای زیرساخت موجود')} 60 '1031_UPGRADE_CONFIRMATION_NOT_VISIBLE'
     Click 'شروع ارتقا'
    }else{
     $null=WaitFor {[C36VisibleUi]::HasText($proc.Id,'تعمیر زیرساخت موجود')} 30 'UPGRADE_CONFIRMATION_NOT_VISIBLE'
     Click 'اجرای عملیات'
    }
    $checks.confirmed_real_ui_upgrade=$true
    Set-Content "$proof/ui-phase.txt" 'UPGRADE_CLICKED'
    $deadline=(Get-Date).AddMinutes(14)
    $heartbeat=0;$unresponsive=0
    do{
      if($Field1031){$heartbeat++;if(![C36VisibleUi]::Responding($proc.Id)){$unresponsive++}}
      if(@([C36VisibleUi]::Titles($proc.Id)|Where-Object {$_-eq'عملیات کامل نشد'}).Count){Need $false 'UI_UPGRADE_REPORTED_ERROR'}
      if(@([C36VisibleUi]::Titles($proc.Id)|Where-Object {$_-eq'نتیجه عملیات'}).Count -and [C36VisibleUi]::HasText($proc.Id,'ارتقای پیش‌نیازها تکمیل شد')){break}
      $proc.Refresh();Need (!$proc.HasExited) 'UI_EXIT_DURING_UPGRADE'
      Start-Sleep -Seconds 2
    }while((Get-Date)-lt$deadline)
    Need ((@([C36VisibleUi]::Titles($proc.Id)|Where-Object {$_-eq'نتیجه عملیات'}).Count-eq1) -and [C36VisibleUi]::HasText($proc.Id,'ارتقای پیش‌نیازها تکمیل شد')) 'UI_UPGRADE_SUCCESS_NOTICE_MISSING'
    if($Field1031){$checks.responsive_ui_samples=$heartbeat;$checks.unresponsive_ui_samples=$unresponsive;Need ($heartbeat-gt0 -and $unresponsive-eq0) '1031_UI_THREAD_UNRESPONSIVE'}
    Click 'بستن'
    $null=WaitFor {Button 'بررسی وضعیت'} 120 'UI_UPGRADE_NOT_READY'
    $after=Read-RepairObservation 'after-upgrade'
    Need ($after.SelectedRoot-eq$r -and $after.DetectedRoot-eq$r -and $after.CanRepair -and !$after.CanInstall) 'UI_UPGRADE_READBACK_OWNER'
    $checks.actual_ui_success_notice_and_readback=$true
    $lanCopyStatus='NOT_RUN_PRIOR_CANDIDATE'
    if($Field1031 -and $CandidateSourceCommit-eq'907465a24acd484652c85c915593db29e4bca14e'){
      Click 'مدیریت دسترسی شبکه داخلی'
      $null=WaitFor {@([C36VisibleUi]::Titles($proc.Id)|Where-Object {$_-eq'مدیریت دسترسی شبکه داخلی'}).Count-eq1} 60 'LAN_DIALOG_NOT_VISIBLE'
      $lanCopyStatus='NO_ELIGIBLE_ADDRESS_IN_DISPOSABLE_RUNNER'
      $until=(Get-Date).AddSeconds(20)
      do{if(Button 'کپی آدرس'){break};Start-Sleep -Milliseconds 500}while((Get-Date)-lt$until)
      if(Button 'کپی آدرس'){
        Set-Clipboard -Value '1031_LAN_COPY_PENDING'
        Click 'کپی آدرس'
        $copied=WaitFor {try{$v=Get-Clipboard -Raw;if($v -and $v-ne'1031_LAN_COPY_PENDING'){$v}}catch{}} 15 'LAN_COPY_NO_CLIPBOARD_VALUE'
        $uri=$null
        Need ([Uri]::TryCreate($copied,[UriKind]::Absolute,[ref]$uri) -and $uri.Scheme-eq'http' -and $uri.Port-eq$port -and !$uri.IsLoopback -and [C36VisibleUi]::HasText($proc.Id,$copied)) 'LAN_COPY_NOT_EQUAL_DISPLAYED_PEER_URL'
        $lanCopyStatus='PASS_REAL_VISIBLE_COPY'
        $checks.actual_lan_copy_matches_displayed_peer_url=$true
        Set-Clipboard -Value '1031_LAN_COPY_CHECKED'
      }
      Click 'بستن'
      $null=WaitFor {Button 'بررسی وضعیت'} 60 'LAN_CLOSE_NOT_READY'
      $checks.actual_lan_dialog_closed_without_apply=$true
    }
    $logText=((Get-ChildItem "$env:ProgramData/SOKNA/Prerequisites/Logs" -File -Filter '*.log'|ForEach-Object {Get-Content $_.FullName -Raw})-join [Environment]::NewLine)
    foreach($dep in @('php','apache','mariadb')){
      Need ($logText.Contains('Manual artifact accepted: '+$dep)) ('LOCAL_IMPORT_WITNESS_'+$dep)
    }
    Need ($logText-notmatch 'Download probe/start:|Download source failed:') 'HELPER_ONLINE_ACQUISITION_ATTEMPT'
    Need ($logText.Contains('VC_RUNTIME_PRESERVED_COMPATIBLE') -or $logText.Contains('VC_RUNTIME_PRESERVED_AFTER_STAGING')) 'ACTUAL_RUNTIME_PRESERVATION_WITNESS'
    Need ((Get-ItemProperty $reg).Version-eq$vcBefore -and !$logText.Contains('VC_RUNTIME_VERIFIED_AFTER_VENDOR_SETUP')) 'RUNTIME_UNEXPECTED_CHANGE'
    $checks.product_used_local_inputs_and_preserved_compatible_vc=$true
    $checks.no_online_vendor_acquisition=$true
    if($Field1032){$checks.direct_1031_to_1032_shell=$true}elseif($Field1031){$checks.direct_1030_to_1031_shell=$true}elseif($FieldFix){$checks.direct_1026_to_1030_shell=$true}elseif($C76){$checks.direct_1026_to_1029_shell=$true}else{$checks.direct_1026_to_1028_shell=$true}
    $checks.ui_readback_custom_root=$true
    if($Field1032){
      $queueHandle.Position=0;$reader=[IO.StreamReader]::new($queueHandle,[Text.Encoding]::UTF8,$true,1024,$true)
      try{Need ($reader.ReadToEnd()-ceq'synthetic-existing-print-job') '1032_QUEUE_MUTATED'}finally{$reader.Dispose()}
      $checks.locked_print_queue_preserved=$true
    }
  }finally{
    if($null-ne$queueHandle){$queueHandle.Dispose()}
    if(!$proc.HasExited){$null=$proc.CloseMainWindow();$null=$proc.WaitForExit(30000)}
  }
  Remove-Item Env:HTTP_PROXY,Env:HTTPS_PROXY,Env:ALL_PROXY,Env:NO_PROXY -ErrorAction SilentlyContinue
  $resumeReceipt=$null;$rollbackReceipt=$null;$exitCodes=@{normal_ui=0}
  $journal=Get-Content "$infra/prerequisite-upgrade-journal.json" -Raw|ConvertFrom-Json
  if($journal.Phase-ne'committed' -or !$journal.DatabaseForwardIntent){throw 'C30_FORWARD_RESUME_NOT_COMMITTED'}
  if($Field1032){
    $manifest=Get-Content (Join-Path $journal.BackupPath 'manifest.json') -Raw|ConvertFrom-Json
    Need ($manifest.SchemaVersion-eq2 -and ($manifest.Areas|Where-Object Name -eq data).RelativePath-eq'Data\MariaDB' -and !($manifest.Items|Where-Object Path -match 'print-worker')) '1032_BACKUP_SCOPE_INVALID'
    $checks.backup_scope_mariadb_only=$true
  }
  if((Get-Service SoknaApache).Status-ne'Running' -or (Get-Service SoknaMariaDB).Status-ne'Running'){throw 'C30_FINAL_SERVICES_NOT_RUNNING'}
  if((Get-Service SoknaMaintenanceSupervisor).Status-ne'Stopped'){throw 'C74_MAINTENANCE_SERVICE_STATE_CHANGED'}

  foreach($f in $before.Keys){if((HashFile $f)-cne$before[$f]){throw "C30_PRESERVED_FILE_CHANGED:$f"}}
  if($Field1031){
   if(!((Get-Item $slot).Attributes -band [IO.FileAttributes]::ReparsePoint) -or (Get-Item $slot).Target-ne$releaseSlot){throw '1031_WEB_LINK_CHANGED'}
   $logReader=[IO.StreamReader]::new([IO.FileStream]::new($liveLog,[IO.FileMode]::Open,[IO.FileAccess]::Read,[IO.FileShare]::ReadWrite))
   try{if(!$logReader.ReadToEnd().Contains($qaRequest)){throw '1031_ACCESS_LOG_NOT_PRESERVED'}}finally{$logReader.Dispose()}
   $checks.access_log_history_preserved=$true
  }elseif(((Get-Item "$r/Web").Attributes -band [IO.FileAttributes]::ReparsePoint) -or (Get-Item "$r/Web").FullName-ne$slot){throw 'C73_PHYSICAL_WEB_CHANGED'}
  if(!(Test-Path "$r/Data/Application")){throw 'C30_APPLICATION_DATA_MISSING'}
  $state=Get-Content "$infra/infrastructure-state.json" -Raw|ConvertFrom-Json
  if($state.root-ne$r -or $state.endpoints.local_web.port-ne$port -or $state.paths.mariadb_data-ne$db){throw 'C74_STATE_WRONG_IDENTITY'}
  $checks.infrastructure_state_preserved_identity=$true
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
  $checks.maintenance_service_remained_stopped=$true
 $proof=[ordered]@{
  status=if($Field1032){'PASS_1032_LOCKED_QUEUE_NATIVE_UI_UPGRADE'}elseif($Field1031){'PASS_1031_FIELD_NATIVE_UI_UPGRADE'}elseif($FieldFix){'PASS_F09_FIELD_FIX_NATIVE_UI_UPGRADE'}elseif($C76){'PASS_C76_REAL_SCM_MISSING_METADATA_AND_UI_UPGRADE_FROM_1026'}else{'PASS_C74_EXACT_1028_UI_UPGRADE_FROM_1026'}
  checks=$checks
  old_profile="PHP8.2.34 Apache$oldApacheVersion MariaDB11.4.12"
  target_profile='PHP8.5.13 Apache2.4.72 MariaDB11.4.14'
  rollback_receipt=$rollbackReceipt
  forward_resume_receipt=$resumeReceipt
  maintenance_data_root=$maintenanceData
  process_exit_codes=$exitCodes
  scenario='actual_normal_ui';origin_shell=$originShellVersion;target_shell=$(if($C76){$targetShellVersion}else{'1.0.28'});split_root=[bool]$SplitRoot;helper_sha256=(HashFile $exe);physical_network_disconnected=$false;runtime_missing_at_start=$false;native_helper_self_test=$false;exact_four_local_vendor_inputs=$true
  acquisition_contract_sha256=$journal.AcquisitionContractSha256
  historical_apache_upgrade=$(if($Field1031 -and $oldApacheVersion-eq"2.4.68"){"VERSION_2.4.68_NOT_EXACT_FIELD_BUILD"}else{"OPEN"})
  exact_field_apache_build_tested=$false
  candidate_source_commit=$(if($Field1031){$CandidateSourceCommit}else{$env:GITHUB_SHA})
  lan_copy_status=$lanCopyStatus
  journal_id=$journal.Id
  backup_manifest_sha256=$journal.BackupManifestSha256
  source_commit=$env:GITHUB_SHA
  release_lock_changed=(-not ($Exact1026 -or $Exact1028 -or $C76));qa_lock_overlay_only=(-not ($Exact1026 -or $Exact1028 -or $C76));exact_installed_1029_helper=[bool]($C76 -and !$FieldFix);exact_installed_1030_helper=[bool]($FieldFix -and !$Field1031);exact_installed_1031_helper=[bool]($Field1031 -and !$Field1032);exact_installed_1032_helper=[bool]$Field1032;exact_installed_1026_helper=[bool]$Exact1026;exact_installed_1028_helper=[bool]$Exact1028
  production_authorized=$false
 }
 $proof|ConvertTo-Json -Depth 8|Set-Content "$helper/c29-native-transaction-receipt.json" -Encoding utf8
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
  $jr|ConvertTo-Json -Depth 8|Set-Content $journalReceipt -Encoding utf8
 }
 [ordered]@{status=$(if($Field1032){'PASS_1032_LOCKED_QUEUE_NATIVE_UI_UPGRADE_SUMMARY'}elseif($Field1031){'PASS_1031_FIELD_NATIVE_UI_UPGRADE_SUMMARY'}elseif($FieldFix){'PASS_F09_FIELD_FIX_NATIVE_UI_UPGRADE_SUMMARY'}elseif($C76){'PASS_C76_REAL_SCM_AND_UI_UPGRADE_SUMMARY'}else{'PASS_C74_EXACT_1028_UI_UPGRADE_SUMMARY'});checks=$checks;old_profile="PHP8.2.34 Apache$oldApacheVersion MariaDB11.4.12";target_profile='PHP8.5.13 Apache2.4.72 MariaDB11.4.14';source_commit=$env:GITHUB_SHA;release_lock_changed=(-not ($Exact1026 -or $Exact1028 -or $C76));qa_lock_overlay_only=(-not ($Exact1026 -or $Exact1028 -or $C76));exact_installed_1029_helper=[bool]($C76 -and !$FieldFix);exact_installed_1030_helper=[bool]($FieldFix -and !$Field1031);exact_installed_1031_helper=[bool]($Field1031 -and !$Field1032);exact_installed_1032_helper=[bool]$Field1032;exact_installed_1026_helper=[bool]$Exact1026;exact_installed_1028_helper=[bool]$Exact1028;production_authorized=$false}|ConvertTo-Json -Depth 6|Set-Content "$env:RUNNER_TEMP/c29-native-transaction-proof.json" -Encoding utf8
}finally{
 foreach($s in @('SoknaApache','SoknaMariaDB','SoknaMaintenanceSupervisor')){
  $svc=Get-CimInstance Win32_Service -Filter "Name='$s'"
  if($svc -and $svc.PathName-like "*$r*"){Stop-Service $s -ErrorAction SilentlyContinue;& sc.exe delete $s|Out-Null}
 }
 Remove-Item Env:C29_MAINTENANCE_DATA_ROOT -ErrorAction SilentlyContinue
}

# C30 scope: disposable RunAsync transaction, process-restart rollback, and both forward-only crash boundaries.
