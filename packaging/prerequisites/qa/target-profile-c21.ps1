$ErrorActionPreference='Stop'
if($env:RUNNER_ENVIRONMENT -ne 'github-hosted'){throw 'DISPOSABLE_RUNNER_REQUIRED'}
$root=Join-Path $env:RUNNER_TEMP 'target-profile'
New-Item $root -ItemType Directory -Force|Out-Null
$out=Join-Path $root 'receipts'
New-Item $out -ItemType Directory -Force|Out-Null
$inputs=@(
 @{name='php-8.5.13-Win32-vs17-x64.zip';size=36539776;sha='792fe1553895ee98f9bc3c9d50c539910f7d0066676a6523207ca91429d4d475';url='https://downloads.php.net/~windows/releases/php-8.5.13-Win32-vs17-x64.zip'},
 @{name='mariadb-11.4.14-winx64.msi';size=88903680;sha='a5ce9558d2af6fd960185719a2b0659a2dd9dc91ef0ef772d22b7ce241a72c3c';url='https://mirror.ossplanet.net/mariadb/mariadb-11.4.14/winx64-packages/mariadb-11.4.14-winx64.msi'},
 @{name='httpd-2.4.72-261209-Win64-VS18.zip';size=14809387;sha='12940ba85884332b3cbf6c0e3b03dd74819087df6bc42032b4105b7d847c61a2';url=$null}
)
$rows=@()
foreach($i in $inputs){
 $p=Join-Path $root $i.name
 $row=[ordered]@{file=$i.name;expected_sha256=$i.sha;expected_size=$i.size;verified=$false}
 try {
  if($i.url){& curl.exe --fail --location --proto '=https' --proto-redir '=https' --connect-timeout 20 --max-time 180 --output $p $i.url;if($LASTEXITCODE-ne0){throw "CURL_EXIT_$LASTEXITCODE"}}
  else {Copy-Item (Join-Path 'apache-input' $i.name) $p}
  $row.actual_size=(Get-Item $p).Length;$row.actual_sha256=(Get-FileHash $p -Algorithm SHA256).Hash.ToLowerInvariant()
  if($row.actual_size-ne$i.size -or $row.actual_sha256-cne$i.sha){throw 'EXACT_INPUT_MISMATCH'}
  $row.verified=$true
 }catch{$row.error=$_.Exception.Message}
 $rows+= $row
 ConvertTo-Json -InputObject $rows -Depth 5|Set-Content "$out/input-receipt.json" -Encoding utf8NoBOM
}
if(@($rows|Where-Object {!$_.verified}).Count){throw 'TARGET_INPUT_NOT_AVAILABLE'}
$msi=Join-Path $root $inputs[1].name
$sig=Get-AuthenticodeSignature $msi
[ordered]@{status=$sig.Status.ToString();subject=$sig.SignerCertificate.Subject;thumbprint=$sig.SignerCertificate.Thumbprint}|ConvertTo-Json|Set-Content "$out/mariadb-signature.json"
if($sig.Status-ne'Valid'){throw 'MARIADB_SIGNATURE_NOT_VALID'}
Expand-Archive (Join-Path $root $inputs[0].name) "$root/php"
Expand-Archive (Join-Path $root $inputs[2].name) "$root/apache-dist"
$php="$root/php/php.exe"
$ap=(Get-ChildItem "$root/apache-dist" -Recurse -Filter httpd.exe|Select-Object -First 1).FullName
$aproot=Split-Path (Split-Path $ap)
$phproot="$root/php".Replace('\','/')
$apdir=$aproot.Replace('\','/')
$ini="$root/php/php.ini"
@("extension_dir = `"$phproot/ext`"",'extension=php_pdo_mysql.dll','extension=php_mysqli.dll','extension=php_fileinfo.dll','extension=php_openssl.dll','extension=php_sodium.dll','extension=php_mbstring.dll','extension=php_zip.dll') | Set-Content $ini -Encoding ascii
$v=& $php -c $ini -v 2>&1
if($LASTEXITCODE-ne0 -or ($v -join "\n")-notmatch'PHP 8\.5\.13'){throw 'PHP_VERSION'}
$m=& $php -c $ini -m 2>&1
if($LASTEXITCODE-ne0){throw 'PHP_MODULES'}
foreach($ext in @('pdo_mysql','mysqli','fileinfo','openssl','sodium','mbstring','zip')){if($m-notcontains$ext){throw "PHP_EXTENSION_$ext"}}
$v|Set-Content "$out/php-version.txt";$m|Set-Content "$out/php-modules.txt"
$av=& $ap -v 2>&1
if($LASTEXITCODE-ne0 -or ($av -join "\n")-notmatch'Apache/2\.4\.72'){throw 'APACHE_VERSION'}
$av|Set-Content "$out/apache-version.txt"
$web="$root/www";New-Item $web -ItemType Directory|Out-Null
$webdir=$web.Replace('\','/')
$listener=[Net.Sockets.TcpListener]::new([Net.IPAddress]::Loopback,0);$listener.Start();$port=$listener.LocalEndpoint.Port;$listener.Stop()
$conf="$root/httpd.conf"
@"
ServerRoot "$apdir"
Listen 127.0.0.1:$port
ServerName 127.0.0.1:$port
LoadModule mpm_winnt_module modules/mod_mpm_winnt.so
LoadModule authz_core_module modules/mod_authz_core.so
LoadModule rewrite_module modules/mod_rewrite.so
LoadModule php_module "$phproot/php8apache2_4.dll"
PHPIniDir "$phproot"
DocumentRoot "$webdir"
<Directory "$webdir">
 Require all granted
</Directory>
<FilesMatch "\.php$">
 SetHandler application/x-httpd-php
</FilesMatch>
ErrorLog "$($root.Replace('\','/'))/apache-error.log"
"@.Replace("LoadModule mpm_winnt_module modules/mod_mpm_winnt.so`r`n",'').Replace("LoadModule mpm_winnt_module modules/mod_mpm_winnt.so`n",'')|Set-Content $conf -Encoding ascii
'<?php header("Content-Type: application/json"); echo json_encode(["version"=>PHP_VERSION,"sapi"=>PHP_SAPI,"pdo"=>extension_loaded("pdo_mysql"),"openssl"=>OPENSSL_VERSION_TEXT,"zip"=>extension_loaded("zip")]);'|Set-Content "$web/probe.php" -Encoding ascii
& $ap -t -f $conf
if($LASTEXITCODE-ne0){throw 'APACHE_PHP_CONFIG'}
$proc=Start-Process $ap -ArgumentList @('-f',('"'+$conf+'"'),'-DFOREGROUND') -PassThru -RedirectStandardOutput "$root/apache-stdout.log" -RedirectStandardError "$root/apache-stderr.log"
try{
 $response=$null
 for($n=0;$n-lt20;$n++){try{$response=Invoke-RestMethod "http://127.0.0.1:$port/probe.php" -TimeoutSec 3;break}catch{if($proc.HasExited){break};Start-Sleep -Seconds 1}}
 if(!$response -or $response.version-cne'8.5.13' -or $response.sapi-cne'apache2handler' -or !$response.pdo -or !$response.zip){throw 'PHP_APACHE_HTTP_PROBE_FAILED'}
 $response|ConvertTo-Json|Set-Content "$out/php-apache-probe.json"
 $modules=@(Get-Process httpd -ErrorAction SilentlyContinue|Where-Object {$_.Path -eq $ap}|ForEach-Object {$_.Modules}|Where-Object {$_.ModuleName -match '^(libcrypto|libssl|brotli|nghttp2|php8|vcruntime)'}|Select-Object ModuleName,FileName -Unique)
 $modules|ConvertTo-Json -Depth 4|Set-Content "$out/loaded-dlls.json"
}finally{if(!$proc.HasExited){Stop-Process -Id $proc.Id -Force};Get-Process httpd -ErrorAction SilentlyContinue|Where-Object {$_.Path -eq $ap}|Stop-Process -Force}
[ordered]@{status='PASS_EXACT_INPUTS_AND_PHP_APACHE_NATIVE_LOOPBACK';mariadb_engine='NOT_RUN';service_upgrade='NOT_RUN';production_authorized=$false}|ConvertTo-Json|Set-Content "$out/profile-receipt.json"
