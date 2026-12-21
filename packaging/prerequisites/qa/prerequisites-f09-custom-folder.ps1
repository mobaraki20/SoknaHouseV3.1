# Native shell admission only, using the exact previously qualified EXE.
$ErrorActionPreference='Stop'
if($env:RUNNER_ENVIRONMENT-ne'github-hosted'){throw 'DISPOSABLE_RUNNER_REQUIRED'}
$proof=Join-Path $env:RUNNER_TEMP 'f09-custom-folder-proof'
New-Item $proof -ItemType Directory -Force|Out-Null
$key='HKLM:\SOFTWARE\Microsoft\Windows\CurrentVersion\Uninstall\{BF4DB10B-9F11-4A7A-8B02-1B090FC57B31}_is1'
$default=Join-Path $env:ProgramFiles 'SOKNA Prerequisites'
$root=Join-Path $env:RUNNER_TEMP 'f09-service-and-data-root'
$custom=Join-Path $env:RUNNER_TEMP 'f09 unknown shell location'
function Need($ok,$code){if(!$ok){throw $code}}
function Hash($p){(Get-FileHash -LiteralPath $p -Algorithm SHA256).Hash.ToLowerInvariant()}
Need (!(Test-Path $key) -and !(Test-Path $default) -and !(Test-Path $root) -and !(Test-Path $custom) -and !(Get-Service SoknaApache,SoknaMariaDB -ErrorAction SilentlyContinue)) 'RUNNER_NOT_CLEAN'
$candidateManifest=Get-Content 'exact1030/kit-manifest.json' -Raw|ConvertFrom-Json
Need ($candidateManifest.source_commit-ceq$env:GITHUB_SHA -and $candidateManifest.version-ceq'1.0.30' -and $candidateManifest.status-ceq'QA_ONLY_NOT_INSTALL' -and !$candidateManifest.production_authorized -and $candidateManifest.files.Count-eq8) 'SAME_RUN_KIT_IDENTITY'
foreach($f in $candidateManifest.files){Need ($f.file-eq[IO.Path]::GetFileName($f.file)) 'KIT_PATH';$p=Join-Path 'exact1030' $f.file;Need ((Get-Item $p).Length-eq$f.size -and (Hash $p)-ceq$f.sha256) ('KIT_PIN_'+$f.file)}
$setup=(Resolve-Path 'exact1030/SOKNA-Prerequisites-Setup-1.0.30.exe').Path
$index=Get-Content 'exact1030/artifact-index.json' -Raw|ConvertFrom-Json
Need ($index.version-ceq'1.0.30' -and (Hash $setup)-ceq$index.sha256 -and (Hash $setup)-ceq$env:F09_TARGET_EXE_SHA) 'EXACT_TARGET_PIN'
Need ($env:F09_TARGET_HELPER_SHA-match'^[0-9a-f]{64}$') 'TARGET_HELPER_PIN_REQUIRED'
$old=(Get-ChildItem exact1026 -Recurse -File -Filter 'SOKNA-Prerequisites-Setup-1.0.26.exe'|Select-Object -First 1).FullName
Need ((Hash $old)-ceq'7cc82e5e03cba623ecbe3f64dbf13579f09bd7a28f7a8a1873e3a98db222b3e3') 'EXACT_1026_PIN'
$helper=Join-Path $custom 'SoknaPrerequisitesSetup.exe'
$lock=Join-Path $custom 'release-lock.json'
$checks=[ordered]@{}
$p=Start-Process $old -ArgumentList @('/VERYSILENT','/SUPPRESSMSGBOXES','/NORESTART','/SP-',('/DIR="'+$custom+'"'),'/TASKS=""') -PassThru -Wait
Need ($p.ExitCode-eq0 -and (Hash $helper)-ceq'15c16bd1f79950bed0b2f015660af7206010f698553e283aa32cc7d3a4811902' -and (Hash $lock)-ceq'b621cdbfbc75746b2d6a6477d3816f3c452bb6214cbd855cf00cd9f134b63754') 'ORIGIN_IDENTITY'
Need ((Get-ItemProperty $key).InstallLocation.TrimEnd('\')-ieq$custom) 'ORIGIN_LOCATION'
# Real vendor executables and actual SCM registrations, deliberately stopped:
# this is an admission-only test, not a second DB upgrade test.
$apZip=(Resolve-Path 'exact1030/httpd-2.4.72-261209-Win64-VS18.zip').Path
$msi=(Resolve-Path 'exact1030/mariadb-11.4.14-winx64.msi').Path
Need ((Hash $apZip)-ceq'12940ba85884332b3cbf6c0e3b03dd74819087df6bc42032b4105b7d847c61a2' -and (Hash $msi)-ceq'a5ce9558d2af6fd960185719a2b0659a2dd9dc91ef0ef772d22b7ce241a72c3c') 'VENDOR_INPUT_PIN'
$ap=Join-Path $root 'Infrastructure\Apache';$mdb=Join-Path $root 'Infrastructure\MariaDB';$data=Join-Path $root 'Data\MariaDB'
New-Item (Split-Path $ap),$data -ItemType Directory -Force|Out-Null
Expand-Archive $apZip "$root/apache-dist"
Move-Item "$root/apache-dist/Apache24" $ap
$p=Start-Process msiexec.exe -ArgumentList @('/i',('"'+$msi+'"'),('INSTALLDIR="'+$mdb+'"'),'ADDLOCAL=MYSQLSERVER,Client,SharedLibraries','REMOVE=DBInstance,DEVEL,HeidiSQL','/qn','/norestart',('/l*v "'+$proof+'\vendor-msi.log"')) -Wait -PassThru
Need ($p.ExitCode-eq0) 'FIXTURE_VENDOR_INSTALL'
$httpd=Join-Path $ap 'bin\httpd.exe';$conf=Join-Path $ap 'conf\httpd.conf';$ini=Join-Path $data 'my.ini'
$maria=(Get-ChildItem "$mdb/bin" -File|Where-Object Name -in @('mysqld.exe','mariadbd.exe')|Select-Object -First 1).FullName
Need ((Test-Path $httpd) -and (Test-Path $maria)) 'NATIVE_EXECUTABLES_MISSING'
$aps=$ap.Replace('\','/')
@("ServerRoot `"$aps`"",'Listen 127.0.0.1:18080','ServerName 127.0.0.1:18080','LoadModule authz_core_module modules/mod_authz_core.so',"DocumentRoot `"$aps/htdocs`"", "ErrorLog `"$aps/logs/error.log`"")|Set-Content $conf -Encoding ascii
Set-Content $ini "[mysqld]`r`ndatadir=$($data.Replace('\','/'))`r`nport=3306" -Encoding ascii
$sentinel=Join-Path $data 'qa-retained-data.txt';Set-Content $sentinel 'retained, not a database' -Encoding ascii
New-Service -Name SoknaApache -BinaryPathName ('"'+$httpd+'" -k runservice -n SoknaApache -f "'+$conf+'"') -StartupType Manual|Out-Null
New-Service -Name SoknaMariaDB -BinaryPathName ('"'+$maria+'" --defaults-file="'+$ini+'" SoknaMariaDB') -StartupType Manual|Out-Null
$before=@{};foreach($f in @($httpd,$maria,$conf,$ini,$sentinel)){$before[$f]=Hash $f}
$beforeScm=@(Get-CimInstance Win32_Service|Where-Object Name -in @('SoknaApache','SoknaMariaDB')|Sort-Object Name|ForEach-Object {$_.PathName})
$checks.native_service_registrations=$true
function Preserved {
 foreach($f in $before.Keys){Need ((Hash $f)-ceq$before[$f]) ('PROTECTED_FILE_CHANGED:'+ $f)}
 $afterScm=@(Get-CimInstance Win32_Service|Where-Object Name -in @('SoknaApache','SoknaMariaDB')|Sort-Object Name|ForEach-Object {$_.PathName})
 Need (($beforeScm -join "`n")-ceq($afterScm -join "`n") -and (Get-Service SoknaApache).Status-eq'Stopped' -and (Get-Service SoknaMariaDB).Status-eq'Stopped') 'SERVICE_STATE_CHANGED'
 Need (!(Test-Path "$root/SoknaPrerequisitesSetup.exe") -and !(Test-Path $default)) 'PARALLEL_SHELL_CREATED'
}
try{
 Remove-Item $key -Recurse -Force
 $log=Join-Path $proof 'silent-no-location.log'
 $p=Start-Process $setup -ArgumentList @('/VERYSILENT','/SUPPRESSMSGBOXES','/NORESTART','/SP-',('/LOG="'+$log+'"')) -PassThru -Wait
 Need ($p.ExitCode-ne0 -and (Get-Content $log -Raw)-match 'SCM_HELPER_LOCATION_UNRESOLVED') 'SILENT_LOCATION_REFUSAL_NOT_PROVEN'
 Need (!(Test-Path $key) -and (Hash $helper)-ceq'15c16bd1f79950bed0b2f015660af7206010f698553e283aa32cc7d3a4811902') 'SILENT_REFUSAL_MUTATED'
 Preserved; $checks.unknown_location_silent_safe_refusal=$true
 Add-Type -AssemblyName UIAutomationClient,UIAutomationTypes
 Add-Type -AssemblyName System.Windows.Forms
 $AE=[System.Windows.Automation.AutomationElement];$TS=[System.Windows.Automation.TreeScope]
 # Interact only with native windows of the exact setup process or its descendants.
 Add-Type -TypeDefinition @'
using System;
using System.Collections.Generic;
using System.Runtime.InteropServices;
using System.Text;
public static class F09NativeWindows {
 private delegate bool EnumProc(IntPtr h,IntPtr p);
 [DllImport("user32.dll")] private static extern bool EnumWindows(EnumProc cb,IntPtr p);
 [DllImport("user32.dll")] private static extern bool EnumChildWindows(IntPtr h,EnumProc cb,IntPtr p);
 [DllImport("user32.dll")] private static extern bool IsWindowVisible(IntPtr h);
 [DllImport("user32.dll")] private static extern bool IsWindowEnabled(IntPtr h);
 [DllImport("user32.dll")] private static extern uint GetWindowThreadProcessId(IntPtr h,out uint pid);
 [DllImport("user32.dll",CharSet=CharSet.Unicode)] private static extern int GetWindowText(IntPtr h,StringBuilder s,int n);
 [DllImport("user32.dll",CharSet=CharSet.Unicode)] private static extern int GetClassName(IntPtr h,StringBuilder s,int n);
 [DllImport("user32.dll",CharSet=CharSet.Unicode)] private static extern IntPtr SendMessageTimeout(IntPtr h,uint msg,IntPtr wp,StringBuilder lp,uint flags,uint timeout,out IntPtr result);
 [DllImport("user32.dll")] private static extern bool PostMessage(IntPtr h,uint msg,IntPtr wp,IntPtr lp);
 public class Row { public IntPtr Handle;public uint Pid;public string Class;public string Text;public bool Visible;public bool Enabled; }
 private static Row Read(IntPtr h){uint pid;GetWindowThreadProcessId(h,out pid);var cls=new StringBuilder(256);var title=new StringBuilder(2048);GetClassName(h,cls,cls.Capacity);GetWindowText(h,title,title.Capacity);if(title.Length==0){IntPtr ignored;SendMessageTimeout(h,0x000D,(IntPtr)title.Capacity,title,2,1000,out ignored);}return new Row{Handle=h,Pid=pid,Class=cls.ToString(),Text=title.ToString(),Visible=IsWindowVisible(h),Enabled=IsWindowEnabled(h)};}
 public static Row[] Top(){var r=new List<Row>();EnumWindows(delegate(IntPtr h,IntPtr p){if(IsWindowVisible(h))r.Add(Read(h));return true;},IntPtr.Zero);return r.ToArray();}
 public static Row[] Children(IntPtr h){var r=new List<Row>();EnumChildWindows(h,delegate(IntPtr c,IntPtr p){if(IsWindowVisible(c))r.Add(Read(c));return true;},IntPtr.Zero);return r.ToArray();}
 public static bool SetText(IntPtr h,string text){IntPtr result;return IsWindowVisible(h)&&IsWindowEnabled(h)&&SendMessageTimeout(h,0x000C,IntPtr.Zero,new StringBuilder(text),2,2000,out result)!=IntPtr.Zero;}
 public static bool Click(IntPtr h){return IsWindowVisible(h)&&IsWindowEnabled(h)&&PostMessage(h,0x00F5,IntPtr.Zero,IntPtr.Zero);}
}
'@
 $uiLog=Join-Path $proof 'interactive-recovery.log'
 $proc=Start-Process $setup -ArgumentList @('/SP-','/NORESTART','/NOICONS',('/LOG="'+$uiLog+'"')) -PassThru
 function OwnedNativeWindows {
   $ids=@($proc.Id); $all=@(Get-CimInstance Win32_Process)
   # Inno's extracted setup.tmp command line contains the exact original path.
   $ids+=@($all|Where-Object {$_.CommandLine -and $_.CommandLine.IndexOf($setup,[StringComparison]::OrdinalIgnoreCase)-ge0 -and $_.Name -match '\.(exe|tmp)$' -and $_.Name -notmatch 'powershell|pwsh'}|ForEach-Object {[int]$_.ProcessId})
   for($n=0;$n-lt4;$n++){$ids=@($ids+@($all|Where-Object {$_.ParentProcessId -in $ids}|ForEach-Object {[int]$_.ProcessId})|Sort-Object -Unique)}
   @([F09NativeWindows]::Top()|Where-Object {$_.Pid -in $ids})
 }
 function DumpWindows {
   $rows=@(foreach($w in [F09NativeWindows]::Top()){[ordered]@{pid=$w.Pid;class=$w.Class;title=$w.Text;children=@([F09NativeWindows]::Children($w.Handle)|ForEach-Object {[ordered]@{pid=$_.Pid;class=$_.Class;text=$_.Text;enabled=$_.Enabled}})}})
   $rows|ConvertTo-Json -Depth 8|Set-Content "$proof/native-window-inventory.json" -Encoding utf8
 }
 function WaitElement([scriptblock]$probe,[int]$sec,[string]$why){
   $end=(Get-Date).AddSeconds($sec)
   do { try {$v=&$probe;if($v){return $v}}catch [System.Windows.Automation.ElementNotAvailableException]{};Start-Sleep -Milliseconds 500 }while((Get-Date)-lt$end)
   DumpWindows;throw $why
 }
 function Controls($win,$type){$condition=New-Object System.Windows.Automation.PropertyCondition($AE::ControlTypeProperty,$type);@($win.FindAll($TS::Descendants,$condition))}
 function ButtonsNative($win){@([F09NativeWindows]::Children($win.Handle)|Where-Object {$_.Class -match 'Button' -and $_.Enabled})}
 function ClickNative($b){Need ([F09NativeWindows]::Click($b.Handle)) 'VISIBLE_NATIVE_BUTTON_CLICK_FAILED'}
 try {
   $dlg=WaitElement {foreach($w in OwnedNativeWindows){$children=@([F09NativeWindows]::Children($w.Handle));if(@($children|Where-Object {$_.Class -match 'SysTreeView32|Edit'}).Count -ge 1 -and @($children|Where-Object {$_.Class -match 'Button' -and $_.Text.Replace('&','') -in @('OK','Select Folder')}).Count -eq 1){return $w}}} 60 'FOLDER_SELECTION_DIALOG_NOT_FOUND'
   DumpWindows
   $children=@([F09NativeWindows]::Children($dlg.Handle));$ed=@($children|Where-Object {$_.Class -eq 'Edit' -and $_.Enabled})
   if($ed.Count-eq1){
     Need ([F09NativeWindows]::SetText($ed[0].Handle,$custom)) 'FOLDER_SELECTION_TEXT_NOT_SET'
     Start-Sleep -Milliseconds 500
     $readback=@([F09NativeWindows]::Children($dlg.Handle)|Where-Object {$_.Handle-eq$ed[0].Handle})
     Need ($readback.Count-eq1 -and $readback[0].Text-eq$custom) 'FOLDER_SELECTION_READBACK'
   }else{
     $tree=@($children|Where-Object {$_.Class -eq 'SysTreeView32'})
     Need ($tree.Count-eq1) 'FOLDER_NATIVE_TREE_NOT_UNIQUE'
     $treeRoot=$AE::FromHandle($tree[0].Handle)
     function TreeItems($parent){@(Controls $parent ([System.Windows.Automation.ControlType]::TreeItem))}
     function ExpandTree($item){$pattern=$null;if($item.TryGetCurrentPattern([System.Windows.Automation.ExpandCollapsePattern]::Pattern,[ref]$pattern) -and $pattern.Current.ExpandCollapseState -eq [System.Windows.Automation.ExpandCollapseState]::Collapsed){$pattern.Expand()}}
     $drive=[IO.Path]::GetPathRoot($custom).TrimEnd('\')
     $driveRegex='\('+[regex]::Escape($drive)+'\)'
     $node=WaitElement {foreach($item in TreeItems $treeRoot){if($item.Current.Name -match $driveRegex -or $item.Current.Name -eq $drive){return $item};if($item.Current.Name -match '^(Desktop|This PC|Computer|My Computer)$'){ExpandTree $item}}} 45 'FOLDER_DRIVE_NODE_MISSING'
     foreach($part in $custom.Substring(3).Split('\')){
       ExpandTree $node
       $node=WaitElement {foreach($child in TreeItems $node){if($child.Current.Name -eq $part){return $child}}} 30 ('FOLDER_NODE_MISSING_'+$part)
     }
     $node.GetCurrentPattern([System.Windows.Automation.SelectionItemPattern]::Pattern).Select()
   }
   $ok=WaitElement {foreach($b in ButtonsNative $dlg){if($b.Text.Replace('&','') -in @('OK','Select Folder')){return $b}}} 20 'FOLDER_SELECT_NOT_ENABLED';ClickNative $ok
   $checks.actual_folder_dialog_selected_custom_path=$true
   $folderConfirmation=$false
   # Advance visible normal wizard controls; no silent path override.
   $installed=$false;$end=(Get-Date).AddSeconds(180)
   do{
     $wins=@(OwnedNativeWindows)
     foreach($w in $wins){
       $bs=@(ButtonsNative $w)
       if($w.Text-eq'Folder Exists'){
         $texts=@([F09NativeWindows]::Children($w.Handle)|Where-Object {$_.Class-eq'Static'}|ForEach-Object {$_.Text})
         $expected="The folder:`r`n`r`n$custom`r`n`r`nalready exists. Would you like to install to that folder anyway?"
         Need ($texts -contains $expected) 'EXISTING_FOLDER_CONFIRMATION_NOT_EXACT'
         $yes=@($bs|Where-Object {$_.Text.Replace('&','')-eq'Yes'})
         Need ($yes.Count-eq1) 'EXISTING_FOLDER_YES_NOT_UNIQUE'
         ClickNative $yes[0];$folderConfirmation=$true;Start-Sleep -Milliseconds 800;break
       }
       $finish=@($bs|Where-Object {$_.Text.Replace('&','') -eq 'Finish'})
       if($finish.Count-eq1){
         $el=$AE::FromHandle($w.Handle)
         foreach($c in @(Controls $el ([System.Windows.Automation.ControlType]::CheckBox))){if($c.Current.IsEnabled -and !$c.Current.IsOffscreen){$tp=$null;if($c.TryGetCurrentPattern([System.Windows.Automation.TogglePattern]::Pattern,[ref]$tp) -and $tp.Current.ToggleState -eq [System.Windows.Automation.ToggleState]::On){$tp.Toggle()}}}
         ClickNative $finish[0];$installed=$true;break
       }
       $go=@($bs|Where-Object {$_.Text.Replace('&','') -match '^(Next(?:\s*>)?|Install)$'})
       if($go.Count-eq1){ClickNative $go[0];Start-Sleep -Milliseconds 800;break}
     }
     if($installed){break};Start-Sleep -Milliseconds 500
   }while((Get-Date)-lt$end)
   if(!$installed){DumpWindows;throw 'WIZARD_DID_NOT_COMPLETE'}
   Need ($proc.WaitForExit(30000) -and $proc.ExitCode-eq0) 'INTERACTIVE_SETUP_EXIT'
   Need $folderConfirmation 'EXISTING_FOLDER_CONFIRMATION_NOT_OBSERVED'
   $checks.existing_folder_confirmation_exact=$true
 }finally{if(!$proc.HasExited){$null=$proc.CloseMainWindow()}}
 $reg=Get-ItemProperty $key
 Need ($reg.DisplayVersion-ceq'1.0.30' -and $reg.InstallLocation.TrimEnd('\')-ieq$custom -and (Hash $helper)-ceq$env:F09_TARGET_HELPER_SHA -and (Hash $lock)-ceq'59ed1ba9e83023ff0ddba0ba2cbe17dd644d91fa2f74f1927618a5d465984229') 'RECOVERED_CUSTOM_ROOT_READBACK'
 Need ((Get-Content $uiLog -Raw)-match 'SOKNA_F09_SCM_ROOT_OBSERVED=') 'CUSTOM_ADMISSION_WITNESS'
 Preserved;$checks.exact_custom_shell_upgrade_and_no_mutation=$true
 [ordered]@{status='PASS_F09_EXACT_1030_CUSTOM_FOLDER_UI';source_commit=$env:GITHUB_SHA;product_source=$candidateManifest.source_commit;installer_sha256=Hash $setup;helper_sha256=Hash $helper;checks=$checks;actual_service_registration=$true;services_started=$false;database_upgrade_tested=$false;production_authorized=$false}|ConvertTo-Json -Depth 6|Set-Content "$proof/custom-folder-receipt.json" -Encoding utf8
}finally{foreach($s in @('SoknaApache','SoknaMariaDB')){if(Get-Service $s -ErrorAction SilentlyContinue){& sc.exe delete $s|Out-Null}}}
