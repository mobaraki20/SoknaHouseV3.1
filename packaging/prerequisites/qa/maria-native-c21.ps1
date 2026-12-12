$ErrorActionPreference='Stop'
if($env:RUNNER_ENVIRONMENT-ne'github-hosted'){throw 'DISPOSABLE_RUNNER_REQUIRED'}
$work=Join-Path $env:RUNNER_TEMP 'maria-c21'
$out=Join-Path $work 'receipts'
$inputs=Join-Path $env:RUNNER_TEMP 'sokna-maria-exact-inputs'
New-Item $work,$out,$inputs -ItemType Directory -Force|Out-Null
$checks=[ordered]@{}
$service='SoknaC21MariaFixture'
if(Get-Service $service -ErrorAction SilentlyContinue){throw 'FIXTURE_SERVICE_ALREADY_EXISTS'}
function FetchExact($name,$size,$sha,$urls){
 $path=Join-Path $inputs $name
 function Valid { (Test-Path $path) -and (Get-Item $path).Length-eq$size -and (Get-FileHash $path -Algorithm SHA256).Hash.ToLowerInvariant()-ceq$sha }
 if(!(Valid)){
  foreach($url in $urls){
   & curl.exe --fail --location --proto '=https' --proto-redir '=https' --connect-timeout 20 --max-time 180 --output $path $url
   if($LASTEXITCODE-eq0 -and (Valid)){break}
  }
 }
 if(!(Valid)){throw "INPUT_PIN_MISMATCH_$name"}
 $sig=Get-AuthenticodeSignature $path
 if($sig.Status-ne'Valid' -or $sig.SignerCertificate.Subject-notmatch'MariaDB'){throw "SIGNATURE_INVALID_$name"}
 return $path
}
$old=FetchExact 'mariadb-11.4.12-winx64.msi' 87056384 '4d92fb5f16c0ec8d5a9fc1efdb33a377eaa712d6bce97451e151465c3041ccac' @('https://downloads.mariadb.org/rest-api/mariadb/11.4.12/mariadb-11.4.12-winx64.msi','https://dlm.mariadb.com/4699687/MariaDB/mariadb-11.4.12/winx64-packages/mariadb-11.4.12-winx64.msi')
$new=FetchExact 'mariadb-11.4.14-winx64.msi' 88903680 'a5ce9558d2af6fd960185719a2b0659a2dd9dc91ef0ef772d22b7ce241a72c3c' @('https://mirror.ossplanet.net/mariadb/mariadb-11.4.14/winx64-packages/mariadb-11.4.14-winx64.msi','https://mirror.cmkl.ac.th/mariadb/mariadb-11.4.14/winx64-packages/mariadb-11.4.14-winx64.msi')
$checks.exact_signed_inputs=$true
$install=Join-Path $work 'Infrastructure\MariaDB'
$data=Join-Path $work 'Data\MariaDB'
New-Item $install,$data -ItemType Directory -Force|Out-Null
function Install-Msi($msi,$label){
 $log=Join-Path $work "$label-msi.log"
 $p=Start-Process msiexec.exe -ArgumentList @('/i',('"'+$msi+'"'),('INSTALLDIR="'+$install+'"'),'ADDLOCAL=MYSQLSERVER,Client,SharedLibraries','REMOVE=DBInstance,DEVEL,HeidiSQL','/qn','/norestart','/l*v',('"'+$log+'"')) -Wait -PassThru
 if($p.ExitCode-ne0){throw "MSI_${label}_EXIT_$($p.ExitCode)"}
}
function Exe($root,$names){
 foreach($n in $names){$p=Join-Path $root "bin\$n";if(Test-Path $p){return $p}}
 throw "MISSING_EXE_$names"
}
function FreePort {$l=[Net.Sockets.TcpListener]::new([Net.IPAddress]::Loopback,0);$l.Start();$p=$l.LocalEndpoint.Port;$l.Stop();return $p}
$port=FreePort
$pass='C21-Disposable-Fixture-Only-32'
$appPass='C21-Disposable-Account-Only-32'
function Query($client,$p,$user,$password,$sql){
 $stderr=Join-Path $work 'query-last-error.txt'
 # Only the disposable fixture credential is used. Keep stderr separate
 # so a client warning cannot be mistaken for a failed SQL result.
 $v=& $client --no-defaults --protocol=tcp --host=127.0.0.1 "--port=$p" "--user=$user" "--password=$password" --connect-timeout=3 --batch --skip-column-names --execute=$sql 2>$stderr
 if($LASTEXITCODE-ne0){throw "QUERY_FAILED_$user"}
 return ($v -join [Environment]::NewLine).Trim()
}
function Wait-Db($client,$p){
 for($i=0;$i-lt30;$i++){try{if((Query $client $p 'root' $pass 'SELECT 1')-eq'1'){return}}catch{};Start-Sleep -Seconds 1}
 $last=Join-Path $work 'query-last-error.txt'
 $witness=[ordered]@{expected_port=$p;service=(Get-CimInstance Win32_Service -Filter "Name='$service'"|Select-Object State,ProcessId,PathName);listeners=@(Get-NetTCPConnection -State Listen -ErrorAction SilentlyContinue|Where-Object {$_.LocalPort-eq$p -or $_.LocalPort-eq3306}|Select-Object LocalAddress,LocalPort,OwningProcess);client_error=if(Test-Path $last){(Get-Content $last -Raw).Replace($pass,'<fixture>').Replace($appPass,'<fixture>')}else{''}}
 $witness|ConvertTo-Json -Depth 6|Set-Content "$out/startup-diagnostic.json"
 foreach($f in @(Get-ChildItem $data -Filter '*.err' -ErrorAction SilentlyContinue)){
  (Get-Content $f.FullName -Tail 40)|Set-Content "$out/mariadb-startup-tail.txt"
 }
 throw 'DB_START_TIMEOUT'
}
function Owner {
 $s=Get-CimInstance Win32_Service -Filter "Name='$service'"
 if(!$s -or $s.PathName -notlike "*$install*" -or $s.PathName -notlike "*$data*"){throw 'FIXTURE_SERVICE_OWNER_UNVERIFIED'}
 return [ordered]@{PathName=$s.PathName;StartName=$s.StartName;StartMode=$s.StartMode}
}
function Stop-Owned {
 $null=Owner
 $s=Get-Service $service
 if($s.Status-ne'Stopped'){Stop-Service $service -ErrorAction Stop;$s.WaitForStatus('Stopped',[TimeSpan]::FromSeconds(60))}
 if((Get-Service $service).Status-ne'Stopped'){throw 'COLD_STOP_FAILED'}
 if(@(Get-NetTCPConnection -LocalPort $port -State Listen -ErrorAction SilentlyContinue).Count){throw 'COLD_LISTENER_STILL_OPEN'}
}
function Tree($root){
 $root=(Resolve-Path $root).Path
 $rows=@(Get-ChildItem $root -Force -Recurse | ForEach-Object {
  if($_.Attributes -band [IO.FileAttributes]::ReparsePoint){throw 'BACKUP_REPARSE_REFUSED'}
  if(!$_.PSIsContainer){[ordered]@{path=$_.FullName.Substring($root.Length+1);size=$_.Length;sha256=(Get-FileHash $_.FullName -Algorithm SHA256).Hash.ToLowerInvariant()}}
 }|Sort-Object {$_.path})
 return ConvertTo-Json -InputObject $rows -Compress -Depth 4
}
function Copy-Verified($src,$dest){
 if(Test-Path $dest){throw 'BACKUP_DEST_EXISTS'}
 $before=Tree $src
 New-Item $dest -ItemType Directory|Out-Null
 & robocopy.exe $src $dest /E /COPY:DAT /DCOPY:DAT /XJ /R:0 /W:0 /NFL /NDL /NJH /NJS /NP | Out-Null
 if($LASTEXITCODE-ge8){throw 'COLD_COPY_FAILED'}
 if((Tree $src)-cne$before -or (Tree $dest)-cne$before){throw 'COLD_COPY_READBACK_MISMATCH'}
 return $before
}
try{
 Install-Msi $old 'old'
 $server=Exe $install @('mariadbd.exe','mysqld.exe')
 $client=Exe $install @('mariadb.exe','mysql.exe')
 $init=Exe $install @('mariadb-install-db.exe','mysql_install_db.exe')
 $template=Join-Path $work 'template.ini'
 "[mysqld]`r`nbind-address=127.0.0.1`r`nport=$port`r`n"|Set-Content $template -Encoding ascii
 & $init "--datadir=$data" "--service=$service" "--password=$pass" "--port=$port" "--config=$template" --silent
 if($LASTEXITCODE-ne0){throw 'INITIALIZE_FAILED'}
 $ini=Join-Path $data 'my.ini'
 if(!(Test-Path $ini)){throw 'CONFIG_MISSING'}
 $config=Get-Content $ini -Raw
 $config|Set-Content "$out/fixture-my.ini"
 if($config-notmatch"(?m)^\s*port\s*=\s*$port\s*$" -or $config-notmatch'(?m)^\s*bind-address\s*=\s*127\.0\.0\.1\s*
 $beforeOwner=Owner
 Start-Service $service;Wait-Db $client $port
 if((Query $client $port 'root' $pass 'SELECT VERSION()')-notmatch'^11\.4\.12-MariaDB'){throw 'OLD_ENGINE_VERSION'}
 $null=Query $client $port 'root' $pass "CREATE DATABASE c21; CREATE TABLE c21.ledger(id INT PRIMARY KEY,amount BIGINT NOT NULL,note VARCHAR(64)) ENGINE=InnoDB; INSERT INTO c21.ledger VALUES(1,499005,'retained'),(2,99801,'witness'); CREATE USER 'c21app'@'127.0.0.1' IDENTIFIED BY '$appPass'; GRANT SELECT,INSERT ON c21.* TO 'c21app'@'127.0.0.1';"
 $ledger=Query $client $port 'c21app' $appPass 'SELECT CONCAT(COUNT(*),":",SUM(amount)) FROM c21.ledger'
 if($ledger-cne'2:598806'){throw 'OLD_LEDGER'}
 $grants=Query $client $port 'root' $pass "SHOW GRANTS FOR 'c21app'@'127.0.0.1'"
 Stop-Owned
 $backup=Join-Path $work 'cold-backup';$oldBin=Join-Path $work 'old-binaries'
 $manifest=Copy-Verified $data $backup;$null=Copy-Verified $install $oldBin
 $manifest|Set-Content "$out/cold-backup-manifest.json" -Encoding utf8NoBOM
 $checks.cold_full_data_copy_verified=$true
 $restore=Join-Path $work 'restore-data'
 $restored=Copy-Verified $backup $restore
 if($restored-cne$manifest){throw 'RESTORE_MANIFEST_MISMATCH'}
 $rp=FreePort
 $oldServer=Exe $oldBin @('mariadbd.exe','mysqld.exe')
 $oldClient=Exe $oldBin @('mariadb.exe','mysql.exe')
 $restoreIni=Join-Path $work 'restore.ini'
 $b=$oldBin.Replace('\','/');$d=$restore.Replace('\','/')
 "[mysqld]`r`nbasedir=$b`r`ndatadir=$d`r`nport=$rp`r`nbind-address=127.0.0.1`r`nlog-error=$($work.Replace('\','/'))/restore.log`r`n"|Set-Content $restoreIni -Encoding ascii
 $rpProc=Start-Process $oldServer -ArgumentList @(('--defaults-file="'+$restoreIni+'"'),'--console') -PassThru -RedirectStandardOutput "$work/restore-stdout.log" -RedirectStandardError "$work/restore-stderr.log"
 try {
  Wait-Db $oldClient $rp
  if((Query $oldClient $rp 'root' $pass 'SELECT VERSION()')-notmatch'^11\.4\.12-MariaDB' -or (Query $oldClient $rp 'c21app' $appPass 'SELECT CONCAT(COUNT(*),":",SUM(amount)) FROM c21.ledger')-cne$ledger -or (Query $oldClient $rp 'root' $pass "SHOW GRANTS FOR 'c21app'@'127.0.0.1'")-cne$grants){throw 'INDEPENDENT_RESTORE_DATA_OR_ACCOUNT_MISMATCH'}
  $checks.independent_old_engine_restore_accounts_and_rows=$true
  $null=Query $oldClient $rp 'root' $pass 'SHUTDOWN'
  if(!$rpProc.WaitForExit(60000)){throw 'RESTORE_SHUTDOWN_FAILED'}
 }finally{if(!$rpProc.HasExited){$rpProc.Kill();$rpProc.WaitForExit()};$rpProc.Dispose()}
 if((Tree $data)-cne$manifest -or (Tree $backup)-cne$manifest){throw 'RESTORE_MUTATED_SOURCE'}
 Install-Msi $new 'upgrade'
 $server=Exe $install @('mariadbd.exe','mysqld.exe');$client=Exe $install @('mariadb.exe','mysql.exe')
 if((Get-FileHash $ini).Hash.ToLowerInvariant()-cne$beforeIni){throw 'MSI_CONFIG_CHANGED'}
 if((ConvertTo-Json (Owner) -Compress)-cne(ConvertTo-Json $beforeOwner -Compress)){throw 'MSI_SERVICE_REGISTRATION_CHANGED'}
 $checks.msi_upgrade_preserved_service_and_ini=$true
 Start-Service $service;Wait-Db $client $port
 if((Query $client $port 'root' $pass 'SELECT VERSION()')-notmatch'^11\.4\.14-MariaDB'){throw 'TARGET_ENGINE_VERSION'}
 if((Query $client $port 'c21app' $appPass 'SELECT CONCAT(COUNT(*),":",SUM(amount)) FROM c21.ledger')-cne$ledger -or (Query $client $port 'root' $pass "SHOW GRANTS FOR 'c21app'@'127.0.0.1'")-cne$grants){throw 'UPGRADE_LEDGER_OR_ACCOUNT_CHANGED'}
 $checks.actual_minor_upgrade_and_login=$true
 Stop-Owned
 & sc.exe delete $service|Out-Null
 if($LASTEXITCODE-ne0){throw 'FIXTURE_SCM_DELETE_FAILED'}
 for($i=0;$i-lt20 -and (Get-Service $service -ErrorAction SilentlyContinue);$i++){Start-Sleep -Seconds 1}
 & $server --install $service "--defaults-file=$ini"
 if($LASTEXITCODE-ne0){throw 'REATTACH_SERVICE_FAILED'}
 $null=Owner
 Start-Service $service;Wait-Db $client $port
 if((Query $client $port 'c21app' $appPass 'SELECT CONCAT(COUNT(*),":",SUM(amount)) FROM c21.ledger')-cne$ledger -or (Query $client $port 'root' $pass "SHOW GRANTS FOR 'c21app'@'127.0.0.1'")-cne$grants -or (Get-FileHash $ini).Hash.ToLowerInvariant()-cne$beforeIni){throw 'REATTACH_DATA_OR_CONFIG_CHANGED'}
 $checks.reattach_existing_service_without_initialize=$true
 if((Tree $backup)-cne$manifest){throw 'BACKUP_CHANGED'}
 $checks.old_backup_retained=$true
 [ordered]@{status='PASS_NATIVE_MARIA_MSI_MINOR_UPGRADE_COLD_RESTORE_REATTACH_FIXTURE';source_commit=$env:GITHUB_SHA;checks=$checks;old_version='11.4.12';new_version='11.4.14';ledger=$ledger;fixture_service=$service;backup_acl_restore='NOT_RUN';actual_product_upgrade_mode='NOT_RUN';production_authorized=$false}|ConvertTo-Json -Depth 5|Set-Content "$out/maria-native-receipt.json" -Encoding utf8NoBOM
}finally{
 if(Get-Service $service -ErrorAction SilentlyContinue){try{Stop-Owned;& sc.exe delete $service|Out-Null}catch{Write-Warning 'Fixture cleanup required; disposable runner only'}}
 [ordered]@{checks=$checks;production_authorized=$false}|ConvertTo-Json -Depth 4|Set-Content "$out/progress-receipt.json" -Encoding utf8NoBOM
}
){throw 'FIXTURE_PORT_OR_BIND_MISMATCH'}
 $beforeIni=(Get-FileHash $ini).Hash.ToLowerInvariant()
 $beforeOwner=Owner
 Start-Service $service;Wait-Db $client $port
 if((Query $client $port 'root' $pass 'SELECT VERSION()')-notmatch'^11\.4\.12-MariaDB'){throw 'OLD_ENGINE_VERSION'}
 $null=Query $client $port 'root' $pass "CREATE DATABASE c21; CREATE TABLE c21.ledger(id INT PRIMARY KEY,amount BIGINT NOT NULL,note VARCHAR(64)) ENGINE=InnoDB; INSERT INTO c21.ledger VALUES(1,499005,'retained'),(2,99801,'witness'); CREATE USER 'c21app'@'127.0.0.1' IDENTIFIED BY '$appPass'; GRANT SELECT,INSERT ON c21.* TO 'c21app'@'127.0.0.1';"
 $ledger=Query $client $port 'c21app' $appPass 'SELECT CONCAT(COUNT(*),":",SUM(amount)) FROM c21.ledger'
 if($ledger-cne'2:598806'){throw 'OLD_LEDGER'}
 $grants=Query $client $port 'root' $pass "SHOW GRANTS FOR 'c21app'@'127.0.0.1'"
 Stop-Owned
 $backup=Join-Path $work 'cold-backup';$oldBin=Join-Path $work 'old-binaries'
 $manifest=Copy-Verified $data $backup;$null=Copy-Verified $install $oldBin
 $manifest|Set-Content "$out/cold-backup-manifest.json" -Encoding utf8NoBOM
 $checks.cold_full_data_copy_verified=$true
 $restore=Join-Path $work 'restore-data'
 $restored=Copy-Verified $backup $restore
 if($restored-cne$manifest){throw 'RESTORE_MANIFEST_MISMATCH'}
 $rp=FreePort
 $oldServer=Exe $oldBin @('mariadbd.exe','mysqld.exe')
 $oldClient=Exe $oldBin @('mariadb.exe','mysql.exe')
 $restoreIni=Join-Path $work 'restore.ini'
 $b=$oldBin.Replace('\','/');$d=$restore.Replace('\','/')
 "[mysqld]`r`nbasedir=$b`r`ndatadir=$d`r`nport=$rp`r`nbind-address=127.0.0.1`r`nlog-error=$($work.Replace('\','/'))/restore.log`r`n"|Set-Content $restoreIni -Encoding ascii
 $rpProc=Start-Process $oldServer -ArgumentList @(('--defaults-file="'+$restoreIni+'"'),'--console') -PassThru -RedirectStandardOutput "$work/restore-stdout.log" -RedirectStandardError "$work/restore-stderr.log"
 try {
  Wait-Db $oldClient $rp
  if((Query $oldClient $rp 'root' $pass 'SELECT VERSION()')-notmatch'^11\.4\.12-MariaDB' -or (Query $oldClient $rp 'c21app' $appPass 'SELECT CONCAT(COUNT(*),":",SUM(amount)) FROM c21.ledger')-cne$ledger -or (Query $oldClient $rp 'root' $pass "SHOW GRANTS FOR 'c21app'@'127.0.0.1'")-cne$grants){throw 'INDEPENDENT_RESTORE_DATA_OR_ACCOUNT_MISMATCH'}
  $checks.independent_old_engine_restore_accounts_and_rows=$true
  $null=Query $oldClient $rp 'root' $pass 'SHUTDOWN'
  if(!$rpProc.WaitForExit(60000)){throw 'RESTORE_SHUTDOWN_FAILED'}
 }finally{if(!$rpProc.HasExited){$rpProc.Kill();$rpProc.WaitForExit()};$rpProc.Dispose()}
 if((Tree $data)-cne$manifest -or (Tree $backup)-cne$manifest){throw 'RESTORE_MUTATED_SOURCE'}
 Install-Msi $new 'upgrade'
 $server=Exe $install @('mariadbd.exe','mysqld.exe');$client=Exe $install @('mariadb.exe','mysql.exe')
 if((Get-FileHash $ini).Hash.ToLowerInvariant()-cne$beforeIni){throw 'MSI_CONFIG_CHANGED'}
 if((ConvertTo-Json (Owner) -Compress)-cne(ConvertTo-Json $beforeOwner -Compress)){throw 'MSI_SERVICE_REGISTRATION_CHANGED'}
 $checks.msi_upgrade_preserved_service_and_ini=$true
 Start-Service $service;Wait-Db $client $port
 if((Query $client $port 'root' $pass 'SELECT VERSION()')-notmatch'^11\.4\.14-MariaDB'){throw 'TARGET_ENGINE_VERSION'}
 if((Query $client $port 'c21app' $appPass 'SELECT CONCAT(COUNT(*),":",SUM(amount)) FROM c21.ledger')-cne$ledger -or (Query $client $port 'root' $pass "SHOW GRANTS FOR 'c21app'@'127.0.0.1'")-cne$grants){throw 'UPGRADE_LEDGER_OR_ACCOUNT_CHANGED'}
 $checks.actual_minor_upgrade_and_login=$true
 Stop-Owned
 & sc.exe delete $service|Out-Null
 if($LASTEXITCODE-ne0){throw 'FIXTURE_SCM_DELETE_FAILED'}
 for($i=0;$i-lt20 -and (Get-Service $service -ErrorAction SilentlyContinue);$i++){Start-Sleep -Seconds 1}
 & $server --install $service "--defaults-file=$ini"
 if($LASTEXITCODE-ne0){throw 'REATTACH_SERVICE_FAILED'}
 $null=Owner
 Start-Service $service;Wait-Db $client $port
 if((Query $client $port 'c21app' $appPass 'SELECT CONCAT(COUNT(*),":",SUM(amount)) FROM c21.ledger')-cne$ledger -or (Query $client $port 'root' $pass "SHOW GRANTS FOR 'c21app'@'127.0.0.1'")-cne$grants -or (Get-FileHash $ini).Hash.ToLowerInvariant()-cne$beforeIni){throw 'REATTACH_DATA_OR_CONFIG_CHANGED'}
 $checks.reattach_existing_service_without_initialize=$true
 if((Tree $backup)-cne$manifest){throw 'BACKUP_CHANGED'}
 $checks.old_backup_retained=$true
 [ordered]@{status='PASS_NATIVE_MARIA_MSI_MINOR_UPGRADE_COLD_RESTORE_REATTACH_FIXTURE';source_commit=$env:GITHUB_SHA;checks=$checks;old_version='11.4.12';new_version='11.4.14';ledger=$ledger;fixture_service=$service;backup_acl_restore='NOT_RUN';actual_product_upgrade_mode='NOT_RUN';production_authorized=$false}|ConvertTo-Json -Depth 5|Set-Content "$out/maria-native-receipt.json" -Encoding utf8NoBOM
}finally{
 if(Get-Service $service -ErrorAction SilentlyContinue){try{Stop-Owned;& sc.exe delete $service|Out-Null}catch{Write-Warning 'Fixture cleanup required; disposable runner only'}}
 [ordered]@{checks=$checks;production_authorized=$false}|ConvertTo-Json -Depth 4|Set-Content "$out/progress-receipt.json" -Encoding utf8NoBOM
}
