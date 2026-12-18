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
$c72=$env:SOKNA_QA_C72_VC -eq '1'
if($c72){
 $outer=(Get-ChildItem exact1028 -Recurse -File -Filter 'SOKNA-Prerequisites-Setup-1.0.28.exe'|Select-Object -First 1).FullName
 $lockPath=(Get-ChildItem exact1028 -Recurse -File -Filter release-lock.json|Select-Object -First 1).FullName
 Need ((Hash $outer)-ceq'8768121f1d7e7d7b962f297bf62b89ea828e7a058f3c14783d3aa4c0f0b52e73') 'C72_EXE_PIN'
 Need ((Hash $lockPath)-ceq'd710676304b95094af6d45ad651fd04460437abd5dcf48485eb90da8869dad7d') 'C72_LOCK_PIN'
}
$lock=Get-Content $lockPath -Raw|ConvertFrom-Json
foreach($a in $lock.artifacts){
 $dst=Join-Path $kit $a.filename
 if($a.dependency-eq'apache'){Copy-Item (Get-ChildItem apache-input -Recurse -File -Filter $a.filename|Select-Object -First 1).FullName $dst}
 elseif($a.dependency-eq'vc_runtime'){Copy-Item (Get-ChildItem vc-input -Recurse -File -Filter $a.filename|Select-Object -First 1).FullName $dst}
 else{
  & curl.exe --fail --location --proto '=https' --proto-redir '=https' --max-time 180 --output $dst $(if(($env:SOKNA_QA_F09_RETAINED-eq'1' -or $env:SOKNA_QA_F09_CLEAN-eq'1' -or $c72) -and $a.dependency-eq'php' -and $a.sha256-ceq'792fe1553895ee98f9bc3c9d50c539910f7d0066676a6523207ca91429d4d475'){'https://downloads.php.net/~windows/releases/archives/php-8.5.13-Win32-vs17-x64.zip'}else{$a.source_url})
  Need ($LASTEXITCODE-eq0) ('ORIGINAL_INPUT_ACQUISITION_'+$a.dependency)
 }
 Need ((Get-Item $dst).Length-eq$a.size -and (Hash $dst)-ceq$a.sha256) ('C34_INPUT_PIN_'+$a.dependency)
 if($a.authenticode.required){$sig=Get-AuthenticodeSignature $dst;Need ($sig.Status-eq'Valid' -and $sig.SignerCertificate.Subject-like ('*'+$a.authenticode.publisher_contains+'*')) ('AUTHENTICODE_'+$a.dependency)}
 Need (!(Test-Path (Join-Path $cache $a.filename)) -and !(Test-Path (Join-Path $cache ($a.filename+'.partial')))) 'CACHE_NOT_EMPTY'
}
$f09Retained=$env:SOKNA_QA_F09_RETAINED -eq '1'
$f09Clean=$env:SOKNA_QA_F09_CLEAN -eq '1'
if($f09Retained -or $f09Clean){
 $nextOuter=(Get-ChildItem exact1027 -Recurse -File -Filter 'SOKNA-Prerequisites-Setup-1.0.27.exe'|Select-Object -First 1).FullName
 Need ((Hash $nextOuter)-ceq'b1314bfe294fa2d1c55e62182cc9dab67411c61519e4f030867ba195205d2b75') 'F09_EXACT_INSTALLER_PIN'
}
if($f09Clean){$outer=$nextOuter}
$checks=[ordered]@{exact_c34_input_bytes=$true;vc_original_bytes=$true;vendor_signatures_valid=$true;initial_cache_empty=$true}
$reg='HKLM:\SOFTWARE\Microsoft\VisualStudio\14.0\VC\Runtimes\x64'
$prior=Get-ItemProperty $reg -ErrorAction SilentlyContinue
$targetVersion=[version]'14.51.36247.0'
$priorVersion=if($prior -and $prior.Installed-eq1){[version]($prior.Version.TrimStart('v'))}else{[version]'0.0.0.0'}
$vcAction='compatible_existing_preserved'
if(!$c72 -and $priorVersion-lt$targetVersion){
 $p=Start-Process (Join-Path $kit 'VC_redist.x64.exe') -ArgumentList @('/install','/quiet','/norestart') -Wait -PassThru
 Need ($p.ExitCode-in@(0,3010)) 'LOCKED_VC_INSTALL_FAILED'
 $vcAction='exact_vendor_upgrade'
}
$afterVC=Get-ItemProperty $reg -ErrorAction SilentlyContinue
if(!$c72){Need ($afterVC.Installed-eq1 -and [version]($afterVC.Version.TrimStart('v'))-ge$targetVersion) 'VC_VERSION_NOT_COMPATIBLE'}
if($c72){$vcAction='not_preinstalled_by_harness';$checks.harness_vc_install_skipped=$true}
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
try {
 $event=Get-Content $env:GITHUB_EVENT_PATH -Raw|ConvertFrom-Json
 if($event.head_commit.message.Contains('[c36-cache-only]')){
  $null=WaitFor {Button 'شروع'} 120 'UI_INITIAL_ANALYSIS_NOT_READY'
  $tab=@(Elements $AE::NameProperty 'فایل‌های پیش‌نیاز'|Where-Object {$_.Current.ControlType-eq[System.Windows.Automation.ControlType]::TabItem})
  Need ($tab.Count-eq1) 'OFFLINE_TAB_NOT_FOUND'
  $tab[0].GetCurrentPattern([System.Windows.Automation.SelectionItemPattern]::Pattern).Select()
  Click 'دریافت همه فایل‌ها'
  Click 'بستن' 180
  foreach($item in $lock.artifacts){Need ((Hash (Join-Path $cache $item.filename))-ceq$item.sha256) ('INITIAL_CACHE_PIN_'+$item.dependency)}
  Set-Content "$proof/ui-phase.txt" 'ALL_FOUR_IMPORTED'
  $phpArtifact=$lock.artifacts|Where-Object dependency -eq php
  $phpCache=Join-Path $cache $phpArtifact.filename
  Move-Item $phpCache ($phpCache+'.partial')
  Click 'دریافت همه فایل‌ها'
  Click 'بستن' 180
  foreach($item in $lock.artifacts){Need ((Hash (Join-Path $cache $item.filename))-ceq$item.sha256) ('FINAL_CACHE_PIN_'+$item.dependency)}
  Need (!(Test-Path ($phpCache+'.partial'))) 'COMPLETED_PARTIAL_NOT_PROMOTED'
  $logs=@(Get-ChildItem "$env:ProgramData/SOKNA/Prerequisites/Logs" -File -Filter '*.log' -ErrorAction SilentlyContinue)
  $logText=($logs|ForEach-Object {Get-Content $_.FullName -Raw})-join [Environment]::NewLine
  foreach($item in $lock.artifacts){Need ($logText.Contains('Manual artifact accepted: '+$item.dependency)) ('LOCAL_IMPORT_WITNESS_'+$item.dependency)}
  foreach($item in $lock.artifacts|Where-Object dependency -ne 'php'){Need ($logText.Contains('Cache hit verified: '+$item.filename)) ('CACHE_HIT_'+$item.dependency)}
  Need ($logText-notmatch 'Download probe/start:|Download source failed:') 'CACHE_REUSE_LOG_SCOPE'
  foreach($svc in @('SoknaApache','SoknaMariaDB','SoknaMaintenanceSupervisor')){Need (!(Get-Service $svc -ErrorAction SilentlyContinue)) ('SERVICE_CREATED_'+$svc)}
  Need (!(Test-Path $root)) 'ROOT_CREATED_BY_ACQUISITION'
  @{status='PASS_EXACT_1026_COMPLETE_PARTIAL_PROMOTION_CACHE_REUSE_SCOPE';installer_sha256=(Hash $outer);lock_sha256=(Hash $lockPath);complete_partial_promoted=$true;all_four_exact_cache=$true;other_three_cache_hits=$true;no_download_probe=$true;no_services_created=$true;range_resume_tested=$false;physical_network_disconnected=$false;production_authorized=$false;source_commit=$env:GITHUB_SHA}|ConvertTo-Json|Set-Content "$proof/cache-receipt.json" -Encoding utf8
  Set-Content "$proof/ui-phase.txt" 'CACHE_VALIDATED'
  return
 }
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
   if(@([C36VisibleUi]::Titles($proc.Id)|Where-Object {$_-eq'عملیات کامل نشد'}).Count){Need $false 'UI_INSTALL_REPORTED_ERROR'}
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
 foreach($a in $lock.artifacts|Where-Object dependency -ne 'vc_runtime'){Need ((Hash (Join-Path $cache $a.filename))-ceq$a.sha256) ('CACHE_PIN_'+$a.dependency)}
 $logs=@(Get-ChildItem "$env:ProgramData/SOKNA/Prerequisites/Logs" -File -Filter '*.log' -ErrorAction SilentlyContinue)
 $logs+=@(Get-ChildItem (Join-Path $root 'Logs') -File -Filter '*.log' -ErrorAction SilentlyContinue|Where-Object Name -notmatch 'msi')
 $logText=($logs|ForEach-Object {Get-Content $_.FullName -Raw})-join [Environment]::NewLine
 foreach($a in $lock.artifacts|Where-Object dependency -ne 'vc_runtime'){Need ($logText.Contains('Manual artifact accepted: '+$a.dependency)) ('LOCAL_IMPORT_WITNESS_'+$a.dependency)}
 Need ($logText-notmatch 'Download source failed:|Download source [0-9]') 'ONLINE_ACQUISITION_ATTEMPT'
 $checks.native_service_health=$true;$checks.native_http_php=$true;$checks.native_db_login=$true;$checks.maria_loopback_owned=$true;$checks.local_import_all_three=$true;$checks.cache_exact_three=$true
 if($c72){
  Need ((Hash $exe)-ceq'072e0d6df0525ea62f6fe6ede01b9f25e5db89a2f77e6426725908b0db1bc3cf') 'C72_INSTALLED_HELPER_PIN'
  $afterVC=Get-ItemProperty $reg; $current=[version]$afterVC.Version.TrimStart('v')
  Need ($afterVC.Installed-eq1 -and $current-ge$targetVersion -and $current-ge$priorVersion) 'C72_VC_READBACK_NO_DOWNGRADE'
  $vendorRun=$logText.Contains('VC_RUNTIME_VERIFIED_AFTER_VENDOR_SETUP')
  $preserved=$logText.Contains('VC_RUNTIME_PRESERVED_COMPATIBLE') -or $logText.Contains('VC_RUNTIME_PRESERVED_AFTER_STAGING')
  Need ($vendorRun -or $preserved) 'C72_PRODUCT_VC_WITNESS'
  if($priorVersion-lt$targetVersion){Need ($vendorRun -and (Hash (Join-Path $cache 'VC_redist.x64.exe'))-ceq($lock.artifacts|Where-Object dependency -eq vc_runtime).sha256) 'C72_NATIVE_INSTALL_OR_UPGRADE'}
  else{Need ($preserved -and !$vendorRun -and $current-eq$priorVersion) 'C72_COMPATIBLE_RUNTIME_PRESERVED'}
  Need ($logText-notmatch 'Download probe/start:|Download source failed:') 'C72_NO_ONLINE_ACQUISITION'
  [ordered]@{status='PASS_EXACT_1028_NATIVE_LOCAL_INPUT_SCOPE';checks=$checks;installer_sha256=(Hash $outer);helper_sha256=(Hash $exe);lock_sha256=(Hash $lockPath);vc_before=$priorVersion.ToString();vc_after=$current.ToString();vc_vendor_process_executed=$vendorRun;vc_missing_at_start=($priorVersion-eq[version]'0.0.0.0');vc_compatible_preserved=$preserved;harness_preinstalled_vc=$false;physical_network_disconnected=$false;production_authorized=$false;source_commit=$env:GITHUB_SHA}|ConvertTo-Json -Depth 6|Set-Content "$proof/c72-vc-native-receipt.json" -Encoding utf8
  Set-Content "$proof/ui-phase.txt" 'C72_NATIVE_VALIDATED'
  return
 }
 Set-Content "$proof/ui-phase.txt" 'REPAIR_FIXTURE_READY'
 [ordered]@{status='C37_REPAIR_BASELINE_ONLY';prior_clean_acceptance_reused=$true;installer_sha256=(Hash $outer);lock_sha256=(Hash $lockPath);checks=$checks;vc_action=$vcAction;vc_before=$priorVersion.ToString();vc_after=$afterVC.Version;production_authorized=$false;source_commit=$env:GITHUB_SHA}|ConvertTo-Json -Depth 6|Set-Content "$proof/baseline-receipt.json" -Encoding utf8

 if($f09Clean){
  Need ((Hash $exe)-ceq'ec4fde9714ec6844a85c2d84a340e2f77c58839851090c78e2429688ff733f24') 'F09_CLEAN_HELPER_PIN'
  $checks.exact_1027_helper=$true
  $observation=Read-RepairObservation 'f09-clean'
  Need ($observation.SelectedRoot-eq$root) 'F09_CLEAN_OBSERVATION_ROOT'
  [ordered]@{status='PASS_EXACT_1027_F09_NATIVE_CLEAN_SCOPE';installer_sha256=(Hash $outer);helper_sha256=(Hash $exe);lock_sha256=(Hash $lockPath);checks=$checks;vc_action=$vcAction;vc_before=$priorVersion.ToString();vc_after=$afterVC.Version;production_authorized=$false;physical_network_disconnected=$false;source_commit=$env:GITHUB_SHA}|ConvertTo-Json -Depth 6|Set-Content "$proof/f09-clean-receipt.json" -Encoding utf8
  Set-Content "$proof/ui-phase.txt" 'F09_CLEAN_VALIDATED'
  return
 }

 # Exercise standard repair on the same freshly installed owned infrastructure.
 $env:MYSQL_PWD=$password
 try{
  & $client.FullName --no-defaults --protocol=tcp --host=127.0.0.1 --port=3306 --user=root --execute='CREATE DATABASE c36_qa_witness; CREATE TABLE c36_qa_witness.ledger(id INT PRIMARY KEY, amount INT NOT NULL) ENGINE=InnoDB; INSERT INTO c36_qa_witness.ledger VALUES(1,419);'
  Need ($LASTEXITCODE-eq0) 'REPAIR_FIXTURE_SEED'
 }finally{Remove-Item Env:MYSQL_PWD -ErrorAction SilentlyContinue}
 $dbIni=Join-Path $root 'Data/MariaDB/my.ini'
 $iniPin=Hash $dbIni
 $owner=Get-CimInstance Win32_Service -Filter "Name='SoknaApache'"
 Need ($owner.PathName-like "*$root*") 'REPAIR_OWNER_MISMATCH'
 $before=Read-RepairObservation 'before-stop'
 # Reinstall the unchanged shell over its own installation with real infrastructure/data retained.
 $null=$proc.CloseMainWindow()
 Need ($proc.WaitForExit(30000)) 'HELPER_CLOSE_BEFORE_REINSTALL'
 $statePin=Hash $statePath
 $helperPin=Hash $exe
 $reinstallOuter=$outer
 $expectedHelperPin=$helperPin
 if($f09Retained){
  Need ($helperPin-ceq'15c16bd1f79950bed0b2f015660af7206010f698553e283aa32cc7d3a4811902') 'F09_ORIGIN_HELPER_PIN'
  $keys=@(Get-ChildItem 'HKLM:\SOFTWARE\Microsoft\Windows\CurrentVersion\Uninstall'|Where-Object {([string](Get-ItemProperty $_.PSPath -ErrorAction SilentlyContinue).InstallLocation).TrimEnd('\') -eq $helper.TrimEnd('\')})
  Need ($keys.Count-eq1) 'F09_ORIGIN_REGISTRY_UNIQUE'
  Set-ItemProperty $keys[0].PSPath DisplayVersion '1.0.26 (x64)'
  $reinstallOuter=$nextOuter
  $expectedHelperPin='ec4fde9714ec6844a85c2d84a340e2f77c58839851090c78e2429688ff733f24'
 }
 $reinstall=Start-Process $reinstallOuter -ArgumentList @('/VERYSILENT','/SUPPRESSMSGBOXES','/NORESTART','/SP-',('/DIR="'+$helper+'"'),'/TASKS=""') -Wait -PassThru
 Need ($reinstall.ExitCode -eq 0 -and (Hash $exe) -ceq $expectedHelperPin -and (Hash (Join-Path $helper 'release-lock.json')) -ceq (Hash $lockPath) -and (Hash $statePath) -ceq $statePin -and (Hash $dbIni) -ceq $iniPin) 'REINSTALL_IDENTITY_OR_STATE_CHANGED'
 $env:MYSQL_PWD=$password
 try{
  $res=& $client.FullName --no-defaults --protocol=tcp --host=127.0.0.1 --port=3306 --user=root --batch --skip-column-names --execute='SELECT amount FROM c36_qa_witness.ledger WHERE id=1'
  Need ($LASTEXITCODE -eq 0 -and [string]$res -eq '419') 'REINSTALL_DATA_NOT_PRESERVED'
 }finally{Remove-Item Env:MYSQL_PWD -ErrorAction SilentlyContinue}
 Need ((Get-Service SoknaApache).Status -eq 'Running' -and (Get-Service SoknaMariaDB).Status -eq 'Running') 'REINSTALL_SERVICE_HEALTH'
 @{status=if($f09Retained){'PASS_EXACT_1027_F09_UPGRADE_RETAINED_INFRA_SCOPE'}else{'PASS_EXACT_1026_SHELL_REINSTALL_RETAINED_INFRA_SCOPE'};installer_sha256=(Hash $reinstallOuter);origin_installer_sha256=(Hash $outer);installed_helper_sha256=(Hash $exe);lock_sha256=(Hash $lockPath);state_and_config_preserved=$true;database_witness_preserved=$true;both_services_running=$true;production_authorized=$false}|ConvertTo-Json|Set-Content "$proof/reinstall-receipt.json" -Encoding utf8
 $proc=Start-Process $exe -ArgumentList @('--source-directory',('"'+$kit+'"')) -PassThru
 $afterReinstall=Read-RepairObservation 'after-reinstall'
 Need ($afterReinstall.SelectedRoot -eq $root) 'REINSTALLED_UI_ROOT_MISMATCH'
 Stop-Service SoknaApache
 $after=Read-RepairObservation 'after-stop'
 Need ($after.CanRepair -eq $true -and $after.CanInstall -eq $false -and $after.CanRecover -eq $false) 'REPAIR_ADMISSION_REJECTED_SEE_OBSERVATION'
 # The product auto-selects its sole admitted mode. Native click if the control
 # is visible; do not treat UIA Offscreen or absence as product admission.
 if(Button 'تعمیر نصب موجود'){Click 'تعمیر نصب موجود'}
 Click 'شروع'
 $null=WaitFor {[C36VisibleUi]::HasText($proc.Id,'تعمیر زیرساخت موجود')} 30 'REPAIR_CONFIRMATION_NOT_VISIBLE'

 Click 'اجرای عملیات'
 Set-Content "$proof/ui-phase.txt" 'REPAIR_CLICKED'
 $end=(Get-Date).AddMinutes(8)
 do{
  $st=Get-Content $statePath -Raw|ConvertFrom-Json
  if($st.last_operation-eq'repair'){break}
  if(@([C36VisibleUi]::Titles($proc.Id)|Where-Object {$_-eq'عملیات کامل نشد'}).Count){Need $false 'REPAIR_UI_ERROR'}
  Start-Sleep -Seconds 2
 }while((Get-Date)-lt$end)
 Need ($st.last_operation-eq'repair') 'REPAIR_STATE_MISSING'
 Click 'بستن'
 Need ((Get-Service SoknaApache).Status-eq'Running' -and (Get-Service SoknaMariaDB).Status-eq'Running' -and (Hash $dbIni)-ceq$iniPin) 'REPAIR_SERVICE_OR_CONFIG_CHANGED'
 $env:MYSQL_PWD=$password
 try{
  $res=& $client.FullName --no-defaults --protocol=tcp --host=127.0.0.1 --port=3306 --user=root --batch --skip-column-names --execute='SELECT amount FROM c36_qa_witness.ledger WHERE id=1'
  Need ($LASTEXITCODE-eq0 -and [string]$res-eq'419') 'REPAIR_DATA_NOT_PRESERVED'
 }finally{Remove-Item Env:MYSQL_PWD -ErrorAction SilentlyContinue}
 @{status=if($f09Retained){'PASS_EXACT_1027_F09_NATIVE_REPAIR_SCOPE'}else{'PASS_EXACT_1026_STANDARD_REPAIR_SCOPE'};installer_sha256=(Hash $reinstallOuter);helper_sha256=(Hash $exe);database_data_and_login_preserved=$true;config_preserved=$true;apache_restarted=$true;production_authorized=$false}|ConvertTo-Json|Set-Content "$proof/repair-receipt.json" -Encoding utf8
 Set-Content "$proof/ui-phase.txt" 'REPAIR_VALIDATED'
}finally{
 if(!$proc.HasExited){$null=$proc.CloseMainWindow();$null=$proc.WaitForExit(10000)}
 foreach($svc in @('SoknaApache','SoknaMariaDB')){
  $s=Get-CimInstance Win32_Service -Filter "Name='$svc'"
  if($s -and $s.PathName-like "*$root*"){Stop-Service $svc -ErrorAction SilentlyContinue}
 }
}
