$ErrorActionPreference='Stop'
if($env:RUNNER_ENVIRONMENT-ne'github-hosted'){throw 'DISPOSABLE_RUNNER_REQUIRED'}
foreach($svc in @('SoknaApache','SoknaMariaDB','SoknaMaintenanceSupervisor')){if(Get-Service $svc -ErrorAction SilentlyContinue){throw 'EXISTING_SERVICE_REFUSED'}}
foreach($port in @(3306,18080)){if(Get-NetTCPConnection -State Listen -LocalPort $port -ErrorAction SilentlyContinue){throw 'EXISTING_LISTENER_REFUSED'}}
$work=Join-Path $env:RUNNER_TEMP 'c36-clean'
$root=Join-Path $work 'empty-root'
$helper=Join-Path $work 'installed-helper'
$kit=Join-Path $work 'offline-inputs'
$cache=Join-Path $env:ProgramData 'SOKNA/PrerequisiteCache'
$proof=Join-Path $env:RUNNER_TEMP 'c36-proof'
New-Item $work,$kit,$proof -ItemType Directory -Force|Out-Null
if(Test-Path $root){throw 'ROOT_NOT_EMPTY'}
function Hash($p){(Get-FileHash $p -Algorithm SHA256).Hash.ToLowerInvariant()}
function Need($ok,$code){if(!$ok){Set-Content "$proof/failure.txt" $code;throw $code}}
$outer=(Get-ChildItem exact1026 -Recurse -File -Filter 'SOKNA-Prerequisites-Setup-1.0.26.exe'|Select-Object -First 1).FullName
$lockPath=(Get-ChildItem exact1026 -Recurse -File -Filter release-lock.json|Select-Object -First 1).FullName
Need ((Hash $outer)-ceq'7cc82e5e03cba623ecbe3f64dbf13579f09bd7a28f7a8a1873e3a98db222b3e3') 'EXACT_EXE_PIN'
Need ((Hash $lockPath)-ceq'b621cdbfbc75746b2d6a6477d3816f3c452bb6214cbd855cf00cd9f134b63754') 'EXACT_LOCK_PIN'
$lock=Get-Content $lockPath -Raw|ConvertFrom-Json
foreach($a in $lock.artifacts){
 $dst=Join-Path $kit $a.filename
 if($a.dependency-eq'apache'){Copy-Item (Get-ChildItem apache-input -Recurse -File -Filter $a.filename|Select-Object -First 1).FullName $dst}
 elseif($a.dependency-eq'vc_runtime'){Copy-Item (Get-ChildItem vc-input -Recurse -File -Filter $a.filename|Select-Object -First 1).FullName $dst}
 else{
  & curl.exe --fail --location --proto '=https' --proto-redir '=https' --max-time 180 --output $dst $a.source_url
  Need ($LASTEXITCODE-eq0) ('ORIGINAL_INPUT_ACQUISITION_'+$a.dependency)
 }
 Need ((Get-Item $dst).Length-eq$a.size -and (Hash $dst)-ceq$a.sha256) ('C34_INPUT_PIN_'+$a.dependency)
 if($a.authenticode.required){$sig=Get-AuthenticodeSignature $dst;Need ($sig.Status-eq'Valid' -and $sig.SignerCertificate.Subject-like ('*'+$a.authenticode.publisher_contains+'*')) ('AUTHENTICODE_'+$a.dependency)}
 Need (!(Test-Path (Join-Path $cache $a.filename)) -and !(Test-Path (Join-Path $cache ($a.filename+'.partial')))) 'CACHE_NOT_EMPTY'
}
$checks=[ordered]@{exact_c34_input_bytes=$true;vc_original_bytes=$true;vendor_signatures_valid=$true;initial_cache_empty=$true}
$reg='HKLM:\SOFTWARE\Microsoft\VisualStudio\14.0\VC\Runtimes\x64'
$prior=Get-ItemProperty $reg -ErrorAction SilentlyContinue
$targetVersion=[version]'14.51.36247.0'
$priorVersion=if($prior -and $prior.Installed-eq1){[version]($prior.Version.TrimStart('v'))}else{[version]'0.0.0.0'}
$vcAction='compatible_existing_preserved'
if($priorVersion-lt$targetVersion){
 $p=Start-Process (Join-Path $kit 'VC_redist.x64.exe') -ArgumentList @('/install','/quiet','/norestart') -Wait -PassThru
 Need ($p.ExitCode-in@(0,3010)) 'LOCKED_VC_INSTALL_FAILED'
 $vcAction='exact_vendor_upgrade'
}
$afterVC=Get-ItemProperty $reg
Need ($afterVC.Installed-eq1 -and [version]($afterVC.Version.TrimStart('v'))-ge$targetVersion) 'VC_VERSION_NOT_COMPATIBLE'
$p=Start-Process $outer -ArgumentList @('/VERYSILENT','/SUPPRESSMSGBOXES','/NORESTART','/SP-',('/DIR="'+$helper+'"'),'/TASKS=""') -Wait -PassThru
Need ($p.ExitCode-eq0) 'ORIGINAL_INNO_SHELL_FAILED'
$exe=Join-Path $helper 'SoknaPrerequisitesSetup.exe'
Need ((Hash (Join-Path $helper 'release-lock.json'))-ceq(Hash $lockPath)) 'INSTALLED_LOCK_DRIFT'
$checks.original_shell_installed=$true
[ordered]@{status='EXACT_INPUT_AND_SHELL_READY';checks=$checks;vc_action=$vcAction;vc_before=$priorVersion.ToString();vc_after=$afterVC.Version;production_authorized=$false}|ConvertTo-Json -Depth 5|Set-Content "$proof/input-receipt.json" -Encoding utf8
# Local inputs only: unavailable application proxy, not a disconnected host.
$env:HTTP_PROXY='http://127.0.0.1:1'
$env:HTTPS_PROXY='http://127.0.0.1:1'
$env:ALL_PROXY='http://127.0.0.1:1'
$env:NO_PROXY='127.0.0.1,localhost'
Add-Type -AssemblyName UIAutomationClient
Add-Type -AssemblyName UIAutomationTypes
Add-Type -AssemblyName System.Windows.Forms
Add-Type -AssemblyName WindowsBase
$refs=@([System.Windows.Automation.AutomationElement].Assembly.Location,[System.Windows.Automation.TreeScope].Assembly.Location,[System.Windows.Rect].Assembly.Location,[System.Uri].Assembly.Location,[System.Linq.Enumerable].Assembly.Location)|Select-Object -Unique
Add-Type -ReferencedAssemblies $refs -TypeDefinition @'
using System;
using System.Windows.Automation;
using System.Threading.Tasks;
public static class C36UiInvoke {
 public static void Begin(AutomationElement e) {
  var pattern=(InvokePattern)e.GetCurrentPattern(InvokePattern.Pattern);
  Task.Factory.StartNew(delegate { try { pattern.Invoke(); } catch (Exception) { } });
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
function Button($name){ @((Elements $AE::NameProperty $name)|Where-Object {$_.Current.IsEnabled -and !$_.Current.IsOffscreen -and $_.Current.ControlType-eq[System.Windows.Automation.ControlType]::Button})|Select-Object -First 1 }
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
 # A modal WinForms dialog may keep Invoke() waiting for its own close.
 # Use standard UI Automation asynchronously; the next expected visible UI
 # state is still required by the caller. Never retry a click on timeout.
 Write-Host ('UI_ACTION '+$name)
 [C36UiInvoke]::Begin($e)
}
try {
 $null=WaitFor {Button 'شروع'} 120 'UI_INITIAL_ANALYSIS_NOT_READY'
 Set-Content "$proof/ui-phase.txt" 'INITIAL_ANALYSIS_READY'
 $edits=@(Elements $AE::ControlTypeProperty ([System.Windows.Automation.ControlType]::Edit)|Where-Object {!$_.Current.IsPassword -and !$_.Current.IsOffscreen})
 $pathEdit=$null
 foreach($e in $edits){
  $pattern=$null
  if($e.TryGetCurrentPattern([System.Windows.Automation.ValuePattern]::Pattern,[ref]$pattern) -and !$pattern.Current.IsReadOnly -and $pattern.Current.Value-match'^[A-Za-z]:\\'){ $pathEdit=$pattern;break }
 }
 Need ($null-ne$pathEdit) 'UI_ROOT_EDIT_MISSING'
 $pathEdit.SetValue($root)
 Set-Content "$proof/ui-phase.txt" 'ROOT_SELECTED'
 Click 'بررسی وضعیت'
 $null=WaitFor {Button 'شروع'} 120 'UI_NEW_ROOT_NOT_ADMITTED'
 $pw=@(Elements $AE::IsPasswordProperty $true|Where-Object {!$_.Current.IsOffscreen -and $_.Current.IsEnabled})
 Need ($pw.Count-eq2) 'UI_PASSWORD_FIELDS_MISSING'
 $password='QaC36'+[guid]::NewGuid().ToString('N')
 foreach($e in $pw){
  $pattern=$null
  if($e.TryGetCurrentPattern([System.Windows.Automation.ValuePattern]::Pattern,[ref]$pattern)){$pattern.SetValue($password)}
  else{$e.SetFocus();[System.Windows.Forms.SendKeys]::SendWait($password)}
 }
 Click 'شروع'
 Click 'اجرای عملیات'
 $checks.confirmed_real_ui_install=$true
 Set-Content "$proof/ui-phase.txt" 'INSTALL_CLICKED'
 $statePath=Join-Path $root 'Infrastructure/infrastructure-state.json'
 $end=(Get-Date).AddMinutes(15)
 do{
   if(Test-Path $statePath){break}
   if(@(Windows|Where-Object {$_.Current.Name-eq'عملیات کامل نشد'}).Count){Need $false 'UI_INSTALL_REPORTED_ERROR'}
   $proc.Refresh();Need (!$proc.HasExited) 'UI_EXIT_DURING_INSTALL'
   Start-Sleep -Seconds 2
 }while((Get-Date)-lt$end)
 Need (Test-Path $statePath) 'CLEAN_STATE_NOT_CREATED'
 Set-Content "$proof/ui-phase.txt" 'NATIVE_STATE_PRESENT'
 $state=Get-Content $statePath -Raw|ConvertFrom-Json
 Need ($state.last_operation-eq'install' -and $state.root-eq$root -and !$state.safeguards.local_web_payload_managed -and !$state.safeguards.sokna_database_managed) 'INSTALL_STATE_SCOPE'
 $null=WaitFor {Button 'بستن'} 90 'UI_SUCCESS_NOTICE_MISSING'
 Click 'بستن'
 foreach($svc in @('SoknaApache','SoknaMariaDB')){Need ((Get-Service $svc).Status-eq'Running') ('SERVICE_NOT_RUNNING_'+$svc)}
 $php=Join-Path $root 'Infrastructure/PHP/php.exe'
 $httpd=Join-Path $root 'Infrastructure/Apache/bin/httpd.exe'
 $maria=Get-ChildItem (Join-Path $root 'Infrastructure/MariaDB/bin') -File|Where-Object Name -in @('mariadbd.exe','mysqld.exe')|Select-Object -First 1
 $client=Get-ChildItem (Join-Path $root 'Infrastructure/MariaDB/bin') -File|Where-Object Name -in @('mariadb.exe','mysql.exe')|Select-Object -First 1
 Need ((& $php -v|Out-String)-match'PHP 8\.5\.13\b') 'PHP_VERSION'
 Need ((& $httpd -v|Out-String)-match'Apache/2\.4\.72\b') 'APACHE_VERSION'
 Need ((& $maria.FullName --version|Out-String)-match'11\.4\.14\b') 'MARIADB_VERSION'
 $dbSvc=Get-CimInstance Win32_Service -Filter "Name='SoknaMariaDB'"
 $listen=@(Get-NetTCPConnection -State Listen -LocalPort 3306)
 Need ($listen.Count-gt0 -and @($listen|Where-Object {$_.LocalAddress-ne'127.0.0.1' -or $_.OwningProcess-ne$dbSvc.ProcessId}).Count-eq0) 'DB_LOOPBACK_OWNERSHIP'
 $web=Join-Path $root 'Web/public'
 Need (!(Test-Path (Join-Path $root 'Web/VERSION.txt'))) 'UNEXPECTED_WEB_PAYLOAD'
 $probe=Join-Path $web 'c36-health.php'
 Set-Content $probe '<?php echo PHP_VERSION;' -Encoding ascii
 try{$resp=Invoke-WebRequest 'http://127.0.0.1:18080/c36-health.php' -UseBasicParsing;Need ($resp.StatusCode-eq200 -and $resp.Content-eq'8.5.13') 'HTTP_PHP_HEALTH'}finally{Remove-Item $probe -ErrorAction SilentlyContinue}
 $env:MYSQL_PWD=$password
 try{
  $result=& $client.FullName --no-defaults --protocol=tcp --host=127.0.0.1 --port=3306 --user=root --batch --skip-column-names --execute='SELECT VERSION()'
  Need ($LASTEXITCODE-eq0 -and [string]$result-match'^11\.4\.14') 'NATIVE_SQL_LOGIN'
 }finally{Remove-Item Env:MYSQL_PWD -ErrorAction SilentlyContinue}
 foreach($a in $lock.artifacts|Where-Object dependency -ne'vc_runtime'){Need ((Hash (Join-Path $cache $a.filename))-ceq$a.sha256) ('CACHE_PIN_'+$a.dependency)}
 $logs=@(Get-ChildItem "$env:ProgramData/SOKNA/Prerequisites/Logs" -File -Filter '*.log' -ErrorAction SilentlyContinue)
 $logs+=@(Get-ChildItem (Join-Path $root 'Logs') -File -Filter '*.log' -ErrorAction SilentlyContinue|Where-Object Name -notmatch 'msi')
 $logText=($logs|ForEach-Object {Get-Content $_.FullName -Raw})-join [Environment]::NewLine
 foreach($a in $lock.artifacts|Where-Object dependency -ne'vc_runtime'){Need ($logText.Contains('Manual artifact accepted: '+$a.dependency)) ('LOCAL_IMPORT_WITNESS_'+$a.dependency)}
 Need ($logText-notmatch 'Download source failed:|Download source [0-9]') 'ONLINE_ACQUISITION_ATTEMPT'
 $checks.native_service_health=$true;$checks.native_http_php=$true;$checks.native_db_login=$true;$checks.maria_loopback_owned=$true;$checks.local_import_all_three=$true;$checks.cache_exact_three=$true
 [ordered]@{status='PASS_EXACT_1026_CLEAN_LOCAL_INPUTS_SCOPE';installer_sha256=(Hash $outer);lock_sha256=(Hash $lockPath);checks=$checks;vc_action=$vcAction;vc_before=$priorVersion.ToString();vc_after=$afterVC.Version;offline_application_proxy='unavailable_loopback';physical_network_disconnected=$false;production_authorized=$false;source_commit=$env:GITHUB_SHA}|ConvertTo-Json -Depth 6|Set-Content "$proof/clean-receipt.json" -Encoding utf8
}finally{
 if(!$proc.HasExited){$null=$proc.CloseMainWindow();$null=$proc.WaitForExit(10000)}
 foreach($svc in @('SoknaApache','SoknaMariaDB')){
  $s=Get-CimInstance Win32_Service -Filter "Name='$svc'"
  if($s -and $s.PathName-like "*$root*"){Stop-Service $svc -ErrorAction SilentlyContinue}
 }
}
