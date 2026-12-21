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
$outer=Join-Path $PWD 'exact-kit/SOKNA-Prerequisites-Setup-1.0.30.exe'
$lockPath=Join-Path $PWD 'exact-kit/release-lock.json'
Need ((Hash $outer)-ceq$env:F09_TARGET_EXE_SHA) 'EXACT_EXE_PIN'
Need ((Hash $lockPath)-ceq'59ed1ba9e83023ff0ddba0ba2cbe17dd644d91fa2f74f1927618a5d465984229') 'EXACT_LOCK_PIN'
$lock=Get-Content $lockPath -Raw|ConvertFrom-Json
Need ($lock.artifacts.Count-eq4) 'FOUR_ARTIFACTS'
foreach($a in $lock.artifacts){
 Need (!(Test-Path (Join-Path $cache $a.filename)) -and !(Test-Path (Join-Path $cache ($a.filename+'.partial')))) 'CACHE_NOT_EMPTY'
 Need (!(Test-Path (Join-Path $kit $a.filename))) 'LOCAL_INPUT_PRESENT'
}
# Only the shell and metadata are retained in its source folder for this disposable acquisition-only run.
foreach($a in $lock.artifacts){Remove-Item -LiteralPath (Join-Path (Split-Path $outer) $a.filename) -ErrorAction Stop}
$p=Start-Process $outer -ArgumentList @('/VERYSILENT','/SUPPRESSMSGBOXES','/NORESTART','/SP-',('/DIR="'+$helper+'"'),'/TASKS=""') -Wait -PassThru
Need ($p.ExitCode-eq0) 'ORIGINAL_INNO_SHELL_FAILED'
$exe=Join-Path $helper 'SoknaPrerequisitesSetup.exe'
Need ((Hash $exe)-ceq$env:F09_TARGET_HELPER_SHA) 'INSTALLED_HELPER_DRIFT'
Need ((Hash (Join-Path $helper 'release-lock.json'))-ceq(Hash $lockPath)) 'INSTALLED_LOCK_DRIFT'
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
 $null=WaitFor {Button 'شروع'} 120 'UI_INITIAL_ANALYSIS_NOT_READY'
 Select-Tab 'فایل‌های پیش‌نیاز'
 Click 'دریافت همه فایل‌ها'
 Click 'بستن' 600
 $logs=@(Get-ChildItem "$env:ProgramData/SOKNA/Prerequisites/Logs" -File -Filter '*.log' -ErrorAction SilentlyContinue)
 $logText=($logs|ForEach-Object {Get-Content $_.FullName -Raw})-join [Environment]::NewLine
 foreach($a in $lock.artifacts){
  $file=Join-Path $cache $a.filename
  Need ((Get-Item $file).Length-eq$a.size -and (Hash $file)-ceq$a.sha256) ('ONLINE_PIN_'+$a.dependency)
  Need ($logText.Contains('Download probe/start: '+$a.dependency+' from ')) ('ONLINE_DOWNLOAD_WITNESS_'+$a.dependency)
  if($a.authenticode.required){$sig=Get-AuthenticodeSignature $file;Need ($sig.Status-eq'Valid' -and $sig.SignerCertificate.Subject-like ('*'+$a.authenticode.publisher_contains+'*')) ('AUTHENTICODE_'+$a.dependency)}
 }
 Need ($logText-notmatch 'Manual artifact accepted:|Cache hit verified:') 'LOCAL_IMPORT_OR_CACHE_USED'
 foreach($svc in @('SoknaApache','SoknaMariaDB','SoknaMaintenanceSupervisor')){Need (!(Get-Service $svc -ErrorAction SilentlyContinue)) ('SERVICE_CREATED_'+$svc)}
 Need (!(Test-Path $root)) 'ROOT_CREATED_BY_ACQUISITION'
 @{status='PASS_F09_EXACT_1030_NATIVE_ONLINE_ACQUISITION';installer_sha256=(Hash $outer);helper_sha256=(Hash $exe);lock_sha256=(Hash $lockPath);checks=@{initial_cache_empty=$true;all_four_exact_downloads=$true;vendor_signatures_valid=$true;no_local_import=$true;no_services_created=$true};production_authorized=$false;source_commit=$env:GITHUB_SHA}|ConvertTo-Json -Depth 5|Set-Content "$proof/online-acquisition-receipt.json" -Encoding utf8
 Set-Content "$proof/ui-phase.txt" 'ONLINE_VALIDATED'
}finally{
 if(!$proc.HasExited){$null=$proc.CloseMainWindow();$null=$proc.WaitForExit(10000)}
 foreach($svc in @('SoknaApache','SoknaMariaDB')){
  $s=Get-CimInstance Win32_Service -Filter "Name='$svc'"
  if($s -and $s.PathName-like "*$root*"){Stop-Service $svc -ErrorAction SilentlyContinue}
 }
}
