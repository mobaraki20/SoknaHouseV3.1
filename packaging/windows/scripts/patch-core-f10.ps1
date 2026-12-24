param([Parameter(Mandatory=$true)][string]$CorePath)
$ErrorActionPreference='Stop'
Set-StrictMode -Version Latest
$BaseCore='5e742874b484a28b4f845cfc331c981ad2cf09f815fd57573425197747138463'
function Hash([string]$p){(Get-FileHash -LiteralPath $p -Algorithm SHA256).Hash.ToLowerInvariant()}
function Norm([string]$s){$cr=([char]13).ToString();$lf=([char]10).ToString();return $s.Replace($cr+$lf,$lf).Replace($cr,$lf)}
function Replace-Once([string]$text,[string]$old,[string]$new,[string]$label){
 $lf=([char]10).ToString();$old=(Norm $old).TrimStart($lf).TrimEnd($lf);$new=(Norm $new).TrimStart($lf).TrimEnd($lf)
 $count=([regex]::Matches($text,[regex]::Escape($old))).Count
 if($count-ne1){throw "F10_PATCH_ANCHOR_$($label)_$count"}
 return $text.Replace($old,$new)
}
$CorePath=(Resolve-Path -LiteralPath $CorePath).Path
if((Hash $CorePath)-cne$BaseCore){throw 'F10_EXACT_F09_PACKAGED_CORE_REQUIRED'}
$core=Norm ([IO.File]::ReadAllText($CorePath,[Text.Encoding]::UTF8))
$helpers=@'
function Same-PrintPath([string]$a,[string]$b){
 try{return [IO.Path]::GetFullPath($a).TrimEnd('\').Equals([IO.Path]::GetFullPath($b).TrimEnd('\'),[StringComparison]::OrdinalIgnoreCase)}catch{return $false}
}
function Normalize-PrintPath([string]$value){
 if([string]::IsNullOrWhiteSpace($value)){throw 'INSTALL_PRINT_DATA_ROOT_INVALID'}
 try{$full=[IO.Path]::GetFullPath([Environment]::ExpandEnvironmentVariables($value)).TrimEnd('\')}catch{throw 'INSTALL_PRINT_DATA_ROOT_INVALID'}
 if(-not([IO.Path]::GetFileName($full).Equals('print-worker',[StringComparison]::OrdinalIgnoreCase))){throw 'INSTALL_PRINT_DATA_ROOT_INVALID'}
 return $full
}
function Resolve-PrintDataRoot([string]$planRoot=''){
 $roots=New-Object 'System.Collections.Generic.List[string]';$roots64=New-Object 'System.Collections.Generic.List[string]'
 foreach($view in @([Microsoft.Win32.RegistryView]::Registry64,[Microsoft.Win32.RegistryView]::Registry32)){
  $hive=[Microsoft.Win32.RegistryKey]::OpenBaseKey([Microsoft.Win32.RegistryHive]::LocalMachine,$view)
  try{foreach($key in @('SOFTWARE\Sokna\Local\PrintWorker','SOFTWARE\Sokna\PrintAgent')){
   $k=$hive.OpenSubKey($key,$false);if($null-eq$k){continue}
   try{$v=[string]$k.GetValue('DataRoot');if($v){$full=Normalize-PrintPath $v;$roots.Add($full);if($view-eq[Microsoft.Win32.RegistryView]::Registry64){$roots64.Add($full)}}}finally{$k.Dispose()}
  }}finally{$hive.Dispose()}
 }
 foreach($name in @('SOKNA_PRINT_WORKER_DATA_ROOT','SOKNA_PRINT_AGENT_DATA_ROOT')){$v=[Environment]::GetEnvironmentVariable($name,'Machine');if($v){$roots.Add((Normalize-PrintPath $v))}}
 $service=$null;try{$service=[Microsoft.Win32.Registry]::LocalMachine.OpenSubKey('SYSTEM\CurrentControlSet\Services\SoknaPrintWorker',$false)}catch{}
 if($null-ne$service){try{$rows=$service.GetValue('Environment');foreach($row in @($rows)){$item=[string]$row;$eq=$item.IndexOf('=');if($eq-gt0-and$item.Substring(0,$eq)-in@('SOKNA_PRINT_WORKER_DATA_ROOT','SOKNA_PRINT_AGENT_DATA_ROOT')){$roots.Add((Normalize-PrintPath $item.Substring($eq+1)))}}}finally{$service.Dispose()}}
 $distinct=New-Object 'System.Collections.Generic.List[string]'
 foreach($root in $roots){$seen=$false;foreach($prior in $distinct){if(Same-PrintPath $root $prior){$seen=$true;break}};if(-not$seen){$distinct.Add($root)}}
 if($distinct.Count-gt1){throw 'INSTALL_PRINT_DATA_ROOT_CONFLICT'}
 $fallback=Normalize-PrintPath (Join-Path ([Environment]::GetFolderPath('CommonApplicationData')) 'SOKNA\print-worker')
 $resolved=if($distinct.Count-eq1){$distinct[0]}else{$fallback}
 if($planRoot-and-not(Same-PrintPath (Normalize-PrintPath $planRoot) $resolved)){throw 'INSTALL_PRINT_DATA_ROOT_CONFLICT'}
 if(-not(Same-PrintPath $resolved $fallback)-and$roots64.Count-eq0){throw 'INSTALL_PRINT_CUSTOM_ROOT_UNPROVEN'}
 return $resolved
}
function Assert-PrintDataRootUnchanged{
 $current=Resolve-PrintDataRoot ([string](Prop $plan 'print_data_root' ''))
 if(-not(Same-PrintPath $current $PrintDataRoot)){throw 'INSTALL_PRINT_DATA_ROOT_CHANGED_AFTER_ADMISSION'}
 if($paired){$configPath=Join-Path $PrintDataRoot 'config.json';$secretPath=Join-Path $PrintDataRoot 'secret.dat';DurablePath $configPath;DurablePath $secretPath;if(-not(Test-Path -LiteralPath $configPath -PathType Leaf)-or-not(Test-Path -LiteralPath $secretPath -PathType Leaf)){throw 'INSTALL_PRINT_DATA_ROOT_UNVERIFIED'}}
}
'@
$old=@'
function Test-FirstRecoveryInstall($plan,[string]$shell,[string]$install,[string]$data){
'@
$new=$helpers+([char]10).ToString()+@'
function Test-FirstRecoveryInstall($plan,[string]$shell,[string]$install,[string]$data){
'@
$core=Replace-Once $core $old $new 'insert-print-root-resolver'
$old=@'
$ShellRoot=Full ([string]$plan.shell_root) 'ShellRoot';$InstallRoot=Full ([string]$plan.install_root) 'InstallRoot';$DataRoot=Full ([string]$plan.data_root) 'DataRoot';$Tx=
'@
$new=@'
$ShellRoot=Full ([string]$plan.shell_root) 'ShellRoot';$InstallRoot=Full ([string]$plan.install_root) 'InstallRoot';$DataRoot=Full ([string]$plan.data_root) 'DataRoot';$PrintDataRoot=Resolve-PrintDataRoot ([string](Prop $plan 'print_data_root' ''));if((Same-PrintPath $PrintDataRoot $InstallRoot)-or$PrintDataRoot.StartsWith($InstallRoot.TrimEnd('\')+'\',[StringComparison]::OrdinalIgnoreCase)-or$InstallRoot.StartsWith($PrintDataRoot.TrimEnd('\')+'\',[StringComparison]::OrdinalIgnoreCase)){throw 'INSTALL_PRINT_DATA_ROOT_CONFLICT'};$Tx=
'@
$core=Replace-Once $core $old $new 'resolve-independent-print-root'
$old=@'
$statePath=Join-Path $DataRoot 'setup\windows-services-state.json';$oldState=$null;$oldStateBytes=$null;$oldStateSha='';$stateCommitted=$false;$committedStateSha=''
'@
$new=@'
$statePath=Join-Path $DataRoot 'setup\windows-services-state.json';$oldState=$null;$oldStateBytes=$null;$oldStateSha='';$legacyPrintStatePath='';$legacyPrintStateSha='';$stateCommitted=$false;$committedStateSha=''
'@
$core=Replace-Once $core $old $new 'legacy-print-state-vars'
$old=@'
function Assert-OldStateUnchanged {
 if($oldStateSha){if((Sha $statePath)-cne$oldStateSha){throw 'INSTALL_STATE_CHANGED_AFTER_ADMISSION'}}
 elseif(Test-Path -LiteralPath $statePath){throw 'INSTALL_STATE_CHANGED_AFTER_ADMISSION'}
}
'@
$new=@'
function Assert-OldStateUnchanged {
 if($oldStateSha){if((Sha $statePath)-cne$oldStateSha){throw 'INSTALL_STATE_CHANGED_AFTER_ADMISSION'}}
 elseif(Test-Path -LiteralPath $statePath){throw 'INSTALL_STATE_CHANGED_AFTER_ADMISSION'}
 if($legacyPrintStateSha-and(Sha $legacyPrintStatePath)-cne$legacyPrintStateSha){throw 'INSTALL_PRINT_LEGACY_STATE_CHANGED_AFTER_ADMISSION'}
}
'@
$core=Replace-Once $core $old $new 'legacy-print-state-unchanged'
$old=@'
$paired=[bool](Prop $oldState 'paired' $false)
$defaultData=Join-Path ([Environment]::GetFolderPath('CommonApplicationData')) 'SOKNA'
if(-not$DataRoot.TrimEnd('\').Equals($defaultData.TrimEnd('\'),[StringComparison]::OrdinalIgnoreCase)){
 $expectedPrint=Join-Path $DataRoot 'print-worker';$printProof=$false
 $hive=[Microsoft.Win32.RegistryKey]::OpenBaseKey([Microsoft.Win32.RegistryHive]::LocalMachine,[Microsoft.Win32.RegistryView]::Registry64)
 try{foreach($key in @('SOFTWARE\Sokna\Local\PrintWorker','SOFTWARE\Sokna\PrintAgent')){
  $k=$hive.OpenSubKey($key);if($null-eq$k){continue}
  try{$v=[string]$k.GetValue('DataRoot');if($v){if(-not[IO.Path]::GetFullPath($v).TrimEnd('\').Equals($expectedPrint.TrimEnd('\'),[StringComparison]::OrdinalIgnoreCase)){throw 'INSTALL_DATA_ROOT_CONFLICT'};$printProof=$true}}finally{$k.Dispose()}
 }}finally{$hive.Dispose()}
 if(-not$printProof){throw 'INSTALL_PRINT_CUSTOM_ROOT_UNPROVEN'}
}
'@
$new=@'
$paired=[bool](Prop $oldState 'paired' $false)
$defaultData=Join-Path ([Environment]::GetFolderPath('CommonApplicationData')) 'SOKNA'
$defaultPrintRoot=Normalize-PrintPath (Join-Path $defaultData 'print-worker')
$recordedPrintRoot=[string](Prop $oldState 'print_data_root' '')
if($recordedPrintRoot-and-not(Same-PrintPath (Normalize-PrintPath $recordedPrintRoot) $PrintDataRoot)){throw 'INSTALL_PRINT_DATA_ROOT_CONFLICT'}
if(-not(Same-PrintPath $PrintDataRoot $defaultPrintRoot)){
 $legacyRoot=Split-Path $PrintDataRoot -Parent
 if(-not(Same-PrintPath $legacyRoot $DataRoot)){
  $legacyPrintStatePath=Join-Path $legacyRoot 'setup\windows-services-state.json'
  if(Test-Path -LiteralPath $legacyPrintStatePath){
   try{
    DurablePath $legacyPrintStatePath
    if(-not(Test-Path -LiteralPath $legacyPrintStatePath -PathType Leaf)-or([IO.File]::GetAttributes($legacyPrintStatePath)-band[IO.FileAttributes]::ReparsePoint)){throw 'legacy state path'}
    $legacyBytes=[IO.File]::ReadAllBytes($legacyPrintStatePath);$legacyState=([Text.Encoding]::UTF8.GetString($legacyBytes)).TrimStart([char]0xfeff)|ConvertFrom-Json -ErrorAction Stop
    $legacyVersion=$null;$activeVersion=$null
    try{$legacyVersion=[version][string]$legacyState.package_version;$activeVersion=[version][string]$oldState.package_version}catch{throw 'legacy version'}
    $legacyPhase=[string](Prop $legacyState 'pairing_phase' '')
    if([string](Prop $legacyState 'format' '')-cne'sokna-windows-services-install-state-v1'-or(Prop $legacyState 'paired' $null)-isnot[bool]-or-not[bool]$legacyState.paired-or-not$paired-or-not(Same-PrintPath ([string]$legacyState.install_root) $InstallRoot)-or-not(Same-PrintPath ([string]$legacyState.data_root) $legacyRoot)-or$legacyVersion-ge$activeVersion-or[string](Prop $legacyState 'pending_pairing_id' '')-or$legacyPhase-notin@('','confirmed')-or(Test-Path -LiteralPath (Join-Path $legacyRoot 'setup\pairing-resume-v1\checkpoint.dpapi'))-or(Test-Path -LiteralPath (Join-Path $legacyRoot 'Installer\disaster-v1\current.json'))){throw 'legacy state ambiguous'}
    $legacyPrintStateSha=StateBytesSha $legacyBytes
   }catch{throw 'INSTALL_PRINT_LEGACY_STATE_AMBIGUOUS'}
  }
 }
 if($paired){$configPath=Join-Path $PrintDataRoot 'config.json';$secretPath=Join-Path $PrintDataRoot 'secret.dat';DurablePath $configPath;DurablePath $secretPath;if(-not(Test-Path -LiteralPath $configPath -PathType Leaf)-or-not(Test-Path -LiteralPath $secretPath -PathType Leaf)){throw 'INSTALL_PRINT_DATA_ROOT_UNVERIFIED'}}
 Assert-PrintDataRootUnchanged
}
'@
$core=Replace-Once $core $old $new 'validate-split-print-root-and-legacy-state'
$old=@'
DurableJson (Join-Path $TxDir 'core-intent.json') ([ordered]@{format='sokna-windows-core-intent-v1';transaction_id=$Tx;correlation_id=$Corr;install_root=$InstallRoot;data_root=$DataRoot;plan_sha256=
'@
$new=@'
DurableJson (Join-Path $TxDir 'core-intent.json') ([ordered]@{format='sokna-windows-core-intent-v1';transaction_id=$Tx;correlation_id=$Corr;install_root=$InstallRoot;data_root=$DataRoot;print_data_root=$PrintDataRoot;legacy_print_state_sha256=$legacyPrintStateSha;plan_sha256=
'@
$core=Replace-Once $core $old $new 'core-intent-root-proof'
$old=@'
$script:CurrentPhase='Health verification';Start-Svc 'SoknaPrintWorker';Event 'component_action_completed' 'completed' @{action=$r.Action;after_sha256=(Sha $printExe);shutdown_proof='service-status+process-exit+owned-process-exit';replacement='owned_root_in_place_acl_preflight'}
'@
$new=@'
$script:CurrentPhase='Health verification';Assert-PrintDataRootUnchanged;Start-Svc 'SoknaPrintWorker';Event 'component_action_completed' 'completed' @{action=$r.Action;after_sha256=(Sha $printExe);shutdown_proof='service-status+process-exit+owned-process-exit';replacement='owned_root_in_place_acl_preflight'}
'@
$core=Replace-Once $core $old $new 'print-worker-start-root-fence'
$old=@'
$newFields=[ordered]@{format='sokna-windows-services-install-state-v2';package_owner='windows-services-packaging';package_version=[string]$plan.package_version;installed_at_utc=[DateTime]::UtcNow.ToString('o');install_root=$InstallRoot;data_root=$DataRoot;paired=$paired;
'@
$new=@'
$newFields=[ordered]@{format='sokna-windows-services-install-state-v2';package_owner='windows-services-packaging';package_version=[string]$plan.package_version;installed_at_utc=[DateTime]::UtcNow.ToString('o');install_root=$InstallRoot;data_root=$DataRoot;print_data_root=$PrintDataRoot;paired=$paired;
'@
$core=Replace-Once $core $old $new 'commit-state-print-root'
$old=@'
$CurrentComponent='-';$CurrentPhase='Commit';New-Item -ItemType Directory -Path (Join-Path $DataRoot 'setup') -Force|Out-Null;
'@
$new=@'
$CurrentComponent='-';$CurrentPhase='Commit';Assert-PrintDataRootUnchanged;New-Item -ItemType Directory -Path (Join-Path $DataRoot 'setup') -Force|Out-Null;
'@
$core=Replace-Once $core $old $new 'precommit-print-root-fence'
$old=@'
  foreach($file in $items){
    $rel=$file.FullName.Substring($prefix.Length);$dest=Join-Path $dst $rel
    if(Test-Path -LiteralPath $dest -PathType Leaf){
      try{$f=[IO.File]::Open($dest,[IO.FileMode]::Open,[IO.FileAccess]::ReadWrite,[IO.FileShare]::None);$f.Dispose()}
      catch{throw ('PRINT_AGENT_LOCK_OR_FILE_ACL: '+$rel+' / '+$_.Exception.Message)}
    }
  }
  foreach($file in $items){
'@
$new=@'
  foreach($file in $items){
    $rel=$file.FullName.Substring($prefix.Length);$dest=Join-Path $dst $rel
    if(Test-Path -LiteralPath $dest -PathType Leaf){
      try{$f=[IO.File]::Open($dest,[IO.FileMode]::Open,[IO.FileAccess]::ReadWrite,[IO.FileShare]::None);$f.Dispose()}
      catch{throw ('PRINT_AGENT_LOCK_OR_FILE_ACL: '+$rel+' / '+$_.Exception.Message)}
    }
  }
  # The complete lock/ACL preflight is read-only. Mark mutation only after it passes.
  $script:PrintTreeCopyStarted=$true
  foreach($file in $items){
'@
$core=Replace-Once $core $old $new 'print-copy-mutation-boundary'
$old=@'
$s=$Snapshots[$id];if($id-eq'print-agent'-and(Prop $s 'PrintCut' '')-and-not(Test-Path -LiteralPath (Join-Path $TxDir 'print-registration-intent.json'))){
'@
$new=@'
$s=$Snapshots[$id];if($id-eq'print-agent'-and$s.Existed-and$s.WasInstalled-and$null-ne$s.PrintFence-and-not$script:PrintTreeCopyStarted-and-not(Test-Path -LiteralPath (Join-Path $TxDir 'print-registration-intent.json'))){Restore-PrintStartup $s;Event 'print_rollback_original_registration_preserved' 'completed' @{proof='preflight-rejected-before-copy';file_tree_mutation_started=$false;service_registration_reused=$true};return};if($id-eq'print-agent'-and(Prop $s 'PrintCut' '')-and-not(Test-Path -LiteralPath (Join-Path $TxDir 'print-registration-intent.json'))){
'@
$core=Replace-Once $core $old $new 'print-preflight-rollback-reuses-registration'
$old=@'
function ApplyPrint($r){$script:CurrentComponent='print-agent';SaveSnap
'@
$new=@'
function ApplyPrint($r){$script:CurrentComponent='print-agent';$script:PrintTreeCopyStarted=$false;SaveSnap
'@
$core=Replace-Once $core $old $new 'print-preflight-rollback-activation'
$old=@'
before_sha256=$oldStateSha;target_sha256=$committedStateSha
'@
$new=@'
before_sha256=$oldStateSha;print_data_root=$PrintDataRoot;target_sha256=$committedStateSha
'@
$core=Replace-Once $core $old $new 'state-commit-intent-print-root'
$old=@'
Finish 'failed' 2 $msg $false $false;Write-Error $msg;exit 2
'@
$new=@'
Finish 'failed' 2 $msg $false $false;[Console]::Error.WriteLine($msg);exit 2
'@
$core=Replace-Once $core $old $new 'preserve-preflight-exit-code'
$old=@'
  Finish 'failed' 2 $msg $false $false
  Write-Error $msg
  exit 2
'@
$new=@'
  Finish 'failed' 2 $msg $false $false
  [Console]::Error.WriteLine($msg)
  exit 2
'@
$core=Replace-Once $core $old $new 'preserve-plan-preflight-exit-code'
$old=@'
Finish 'failed' 2 $msg $rb $false $failedId $failedStage;Write-Error $msg;exit 2
'@
$new=@'
Finish 'failed' 2 $msg $rb $false $failedId $failedStage;[Console]::Error.WriteLine($msg);exit 2
'@
$core=Replace-Once $core $old $new 'preserve-transaction-rollback-exit-code'
$tokens=$null;$errors=$null
[System.Management.Automation.Language.Parser]::ParseInput($core,[ref]$tokens,[ref]$errors)|Out-Null
if($errors.Count){throw "F10_PACKAGED_CORE_PARSE_FAILED: $($errors[0].Message)"}
[IO.File]::WriteAllText($CorePath,$core,(New-Object System.Text.UTF8Encoding($false)))
Write-Host ("F10_PACKAGED_CORE_SHA256="+(Hash $CorePath))
Write-Host 'PASS_F10_PACKAGED_CORE_STATIC_PATCH'
