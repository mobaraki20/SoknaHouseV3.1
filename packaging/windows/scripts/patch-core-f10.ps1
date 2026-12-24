param(
  [Parameter(Mandatory=$true)][string]$CorePath,
  [Parameter(Mandatory=$true)][string]$WrapperPath
)
$ErrorActionPreference='Stop'
Set-StrictMode -Version Latest
$BaseCore='5e742874b484a28b4f845cfc331c981ad2cf09f815fd57573425197747138463'
$BaseWrapper='bf3f80e5e2c0d1a92b4e3416c73840802c122277c6beae56aa157b48c044ace8'
function Hash([string]$p){(Get-FileHash -LiteralPath $p -Algorithm SHA256).Hash.ToLowerInvariant()}
function Norm([string]$s){
 $cr=([char]13).ToString();$lf=([char]10).ToString()
 return $s.Replace($cr+$lf,$lf).Replace($cr,$lf)
}
function Replace-Once([string]$text,[string]$old,[string]$new,[string]$label){
 $lf=([char]10).ToString();$old=(Norm $old).TrimStart($lf).TrimEnd($lf);$new=(Norm $new).TrimStart($lf).TrimEnd($lf)
 $count=([regex]::Matches($text,[regex]::Escape($old))).Count
 if($count-ne1){throw "F10_PATCH_ANCHOR_$($label)_$count"}
 return $text.Replace($old,$new)
}
function Write-Text([string]$path,[string]$value,[bool]$bom){
 $encoding=New-Object System.Text.UTF8Encoding($bom)
 [IO.File]::WriteAllText($path,$value,$encoding)
}
$CorePath=(Resolve-Path -LiteralPath $CorePath).Path
$WrapperPath=(Resolve-Path -LiteralPath $WrapperPath).Path
if((Hash $CorePath)-cne$BaseCore){throw 'F10_EXACT_F09_PACKAGED_CORE_REQUIRED'}
if((Hash $WrapperPath)-cne$BaseWrapper){throw 'F10_EXACT_F09_PACKAGED_WRAPPER_REQUIRED'}
$core=Norm ([IO.File]::ReadAllText($CorePath,[Text.Encoding]::UTF8))
$wrapper=Norm ([IO.File]::ReadAllText($WrapperPath,[Text.Encoding]::UTF8))
$coreHelpers=@'
function Same-PrintPath([string]$a,[string]$b){
 try{return [IO.Path]::GetFullPath($a).TrimEnd('\').Equals([IO.Path]::GetFullPath($b).TrimEnd('\'),[StringComparison]::OrdinalIgnoreCase)}catch{return $false}
}
function Normalize-PrintPath([string]$value){
 if([string]::IsNullOrWhiteSpace($value)){throw 'INSTALL_PRINT_DATA_ROOT_INVALID'}
 try{$full=[IO.Path]::GetFullPath([Environment]::ExpandEnvironmentVariables($value)).TrimEnd('\')}catch{throw 'INSTALL_PRINT_DATA_ROOT_INVALID'}
 if(-not([IO.Path]::GetFileName($full).Equals('print-worker',[StringComparison]::OrdinalIgnoreCase))){throw 'INSTALL_PRINT_DATA_ROOT_INVALID'}
 return $full
}
function Resolve-PrintDataRoot([string]$dataRoot,[string]$planRoot=''){
 $roots=New-Object 'System.Collections.Generic.List[string]';$roots64=New-Object 'System.Collections.Generic.List[string]'
 foreach($view in @([Microsoft.Win32.RegistryView]::Registry64,[Microsoft.Win32.RegistryView]::Registry32)){
  $hive=[Microsoft.Win32.RegistryKey]::OpenBaseKey([Microsoft.Win32.RegistryHive]::LocalMachine,$view)
  try{foreach($key in @('SOFTWARE\Sokna\Local\PrintWorker','SOFTWARE\Sokna\PrintAgent')){
   $k=$hive.OpenSubKey($key,$false);if($null-eq$k){continue}
   try{$v=[string]$k.GetValue('DataRoot');if($v){$full=Normalize-PrintPath $v;$roots.Add($full);if($view-eq[Microsoft.Win32.RegistryView]::Registry64){$roots64.Add($full)}}}finally{$k.Dispose()}
  }}finally{$hive.Dispose()}
 }
 foreach($name in @('SOKNA_PRINT_WORKER_DATA_ROOT','SOKNA_PRINT_AGENT_DATA_ROOT')){
  $v=[Environment]::GetEnvironmentVariable($name,'Machine');if($v){$roots.Add((Normalize-PrintPath $v))}
 }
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
 $current=Resolve-PrintDataRoot $DataRoot ([string](Prop $plan 'print_data_root' ''))
 if(-not(Same-PrintPath $current $PrintDataRoot)){throw 'INSTALL_PRINT_DATA_ROOT_CHANGED_AFTER_ADMISSION'}
 if($paired){$configPath=Join-Path $PrintDataRoot 'config.json';$secretPath=Join-Path $PrintDataRoot 'secret.dat';DurablePath $configPath;DurablePath $secretPath;if(-not(Test-Path -LiteralPath $configPath -PathType Leaf)-or-not(Test-Path -LiteralPath $secretPath -PathType Leaf)){throw 'INSTALL_PRINT_DATA_ROOT_UNVERIFIED'}}
}
'@
$core=Replace-Once $core "function Test-FirstRecoveryInstall($plan,[string]$shell,[string]$install,[string]$data){" ($coreHelpers+([char]10).ToString()+"function Test-FirstRecoveryInstall($plan,[string]$shell,[string]$install,[string]$data){") 'core-helper-insert'
$core=Replace-Once $core "function Test-FirstRecoveryInstall($plan,[string]$shell,[string]$install,[string]$data){" "function Test-FirstRecoveryInstall($plan,[string]$shell,[string]$install,[string]$data,[string]$printDataRoot){" 'core-first-recovery-signature'
$core=Replace-Once $core "$shell=[IO.Path]::GetFullPath($shell).TrimEnd('\');$install=[IO.Path]::GetFullPath($install).TrimEnd('\');$data=[IO.Path]::GetFullPath($data).TrimEnd('\')" "$shell=[IO.Path]::GetFullPath($shell).TrimEnd('\');$install=[IO.Path]::GetFullPath($install).TrimEnd('\');$data=[IO.Path]::GetFullPath($data).TrimEnd('\');$printDataRoot=[IO.Path]::GetFullPath($printDataRoot).TrimEnd('\')" 'core-first-recovery-paths'
$old=@'
$default=Join-Path ([Environment]::GetFolderPath('CommonApplicationData')) 'SOKNA'
    if(-not$data.Equals($default,[StringComparison]::OrdinalIgnoreCase)){
      $proof=$false;$expectedPrint=Join-Path $data 'print-worker'
'@
$new=@'
$default=Join-Path ([Environment]::GetFolderPath('CommonApplicationData')) 'SOKNA';$defaultPrint=Join-Path $default 'print-worker'
    if(-not$printDataRoot.Equals($defaultPrint,[StringComparison]::OrdinalIgnoreCase)){
      $proof=$false;$expectedPrint=$printDataRoot
'@
$core=Replace-Once $core $old $new 'core-first-recovery-print-root'
$core=Replace-Once $core "foreach($base in @($shell,$data)){" "foreach($base in @($shell,$data,$printDataRoot)){" 'core-first-recovery-reparse'
$old=@'
foreach($rel in @('setup\windows-services-state.json','setup\maintenance-only-component-receipt-v1.json','setup\previous-windows-services-version.txt','runtime\runtime-config.json','Maintenance')){if(Test-Path -LiteralPath (Join-Path $data $rel) -ErrorAction Stop){return $false}}
'@
$new=@'
foreach($rel in @('setup\windows-services-state.json','setup\maintenance-only-component-receipt-v1.json','setup\previous-windows-services-version.txt','runtime\runtime-config.json','Maintenance')){if(Test-Path -LiteralPath (Join-Path $data $rel) -ErrorAction Stop){return $false}}
    if((Test-Path -LiteralPath (Join-Path $printDataRoot 'config.json') -ErrorAction Stop)-or(Test-Path -LiteralPath (Join-Path $printDataRoot 'secret.dat') -ErrorAction Stop)){return $false}
'@
$core=Replace-Once $core $old $new 'core-first-recovery-print-files'
$core=Replace-Once $core "$ShellRoot=Full ([string]$plan.shell_root) 'ShellRoot';$InstallRoot=Full ([string]$plan.install_root) 'InstallRoot';$DataRoot=Full ([string]$plan.data_root) 'DataRoot';$Tx=" "$ShellRoot=Full ([string]$plan.shell_root) 'ShellRoot';$InstallRoot=Full ([string]$plan.install_root) 'InstallRoot';$DataRoot=Full ([string]$plan.data_root) 'DataRoot';$PrintDataRoot=Resolve-PrintDataRoot $DataRoot ([string](Prop $plan 'print_data_root' ''));if((Same-PrintPath $PrintDataRoot $InstallRoot)-or$PrintDataRoot.StartsWith($InstallRoot.TrimEnd('\')+'\',[StringComparison]::OrdinalIgnoreCase)-or$InstallRoot.StartsWith($PrintDataRoot.TrimEnd('\')+'\',[StringComparison]::OrdinalIgnoreCase)){throw 'INSTALL_PRINT_DATA_ROOT_CONFLICT'};$Tx=" 'core-root-resolution'
$core=Replace-Once $core "$statePath=Join-Path $DataRoot 'setup\windows-services-state.json';$oldState=$null;$oldStateBytes=$null;$oldStateSha='';$stateCommitted=$false;$committedStateSha=''" "$statePath=Join-Path $DataRoot 'setup\windows-services-state.json';$oldState=$null;$oldStateBytes=$null;$oldStateSha='';$legacyPrintStatePath='';$legacyPrintStateSha='';$stateCommitted=$false;$committedStateSha=''" 'core-state-vars'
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
$core=Replace-Once $core $old $new 'core-state-unchanged'
$old=@'
foreach($rel in @('runtime\runtime-config.json','print-worker\secret.dat','print-worker\config.json','setup\pairing-resume-v1\checkpoint.dpapi','setup\maintenance-only-component-receipt-v1.json')){if(Test-Path -LiteralPath (Join-Path $DataRoot $rel)){$installedWitness=$true}}
'@
$new=@'
foreach($rel in @('runtime\runtime-config.json','setup\pairing-resume-v1\checkpoint.dpapi','setup\maintenance-only-component-receipt-v1.json')){if(Test-Path -LiteralPath (Join-Path $DataRoot $rel)){$installedWitness=$true}}
  foreach($rel in @('secret.dat','config.json')){if(Test-Path -LiteralPath (Join-Path $PrintDataRoot $rel)){$installedWitness=$true}}
  $legacyWitnessPath=Join-Path (Split-Path $PrintDataRoot -Parent) 'setup\windows-services-state.json';if(Test-Path -LiteralPath $legacyWitnessPath){$installedWitness=$true}
'@
$core=Replace-Once $core $old $new 'core-installed-witness'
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
$core=Replace-Once $core $old $new 'core-legacy-print-state'
if(([regex]::Matches($core,[regex]::Escape("Test-FirstRecoveryInstall $plan $ShellRoot $InstallRoot $DataRoot"))).Count-ne2){throw 'F10_CORE_FIRST_RECOVERY_CALL_COUNT'}
$core=$core.Replace("Test-FirstRecoveryInstall $plan $ShellRoot $InstallRoot $DataRoot","Test-FirstRecoveryInstall $plan $ShellRoot $InstallRoot $DataRoot $PrintDataRoot")
$core=Replace-Once $core "DurableJson (Join-Path $TxDir 'core-intent.json') ([ordered]@{format='sokna-windows-core-intent-v1';transaction_id=$Tx;correlation_id=$Corr;install_root=$InstallRoot;data_root=$DataRoot;plan_sha256=" "DurableJson (Join-Path $TxDir 'core-intent.json') ([ordered]@{format='sokna-windows-core-intent-v1';transaction_id=$Tx;correlation_id=$Corr;install_root=$InstallRoot;data_root=$DataRoot;print_data_root=$PrintDataRoot;legacy_print_state_sha256=$legacyPrintStateSha;plan_sha256=" 'core-intent-print-root'
$core=Replace-Once $core "$script:CurrentPhase='Health verification';Start-Svc 'SoknaPrintWorker';Event 'component_action_completed' 'completed' @{action=$r.Action;after_sha256=(Sha $printExe);shutdown_proof='service-status+process-exit+owned-process-exit';replacement='owned_root_in_place_acl_preflight'}" "$script:CurrentPhase='Health verification';Assert-PrintDataRootUnchanged;Start-Svc 'SoknaPrintWorker';Event 'component_action_completed' 'completed' @{action=$r.Action;after_sha256=(Sha $printExe);shutdown_proof='service-status+process-exit+owned-process-exit';replacement='owned_root_in_place_acl_preflight'}" 'core-print-start-fence'
$core=Replace-Once $core "$newFields=[ordered]@{format='sokna-windows-services-install-state-v2';package_owner='windows-services-packaging';package_version=[string]$plan.package_version;installed_at_utc=[DateTime]::UtcNow.ToString('o');install_root=$InstallRoot;data_root=$DataRoot;paired=$paired;" "$newFields=[ordered]@{format='sokna-windows-services-install-state-v2';package_owner='windows-services-packaging';package_version=[string]$plan.package_version;installed_at_utc=[DateTime]::UtcNow.ToString('o');install_root=$InstallRoot;data_root=$DataRoot;print_data_root=$PrintDataRoot;paired=$paired;" 'core-commit-state'
$core=Replace-Once $core "$CurrentComponent='-';$CurrentPhase='Commit';New-Item -ItemType Directory -Path (Join-Path $DataRoot 'setup') -Force|Out-Null;" "$CurrentComponent='-';$CurrentPhase='Commit';Assert-PrintDataRootUnchanged;New-Item -ItemType Directory -Path (Join-Path $DataRoot 'setup') -Force|Out-Null;" 'core-precommit-root-fence'
$core=Replace-Once $core "before_sha256=$oldStateSha;target_sha256=$committedStateSha" "before_sha256=$oldStateSha;print_data_root=$PrintDataRoot;target_sha256=$committedStateSha" 'core-commit-intent-root'
$core=Replace-Once $core "'runtime\local-token.private','print-worker\config.json','print-worker\secret.dat','Maintenance'" "'runtime\local-token.private','Maintenance'" 'core-initial-cut-old-print-paths'
$old=@'
   }
  }
  if((Service-Info 'SoknaPrintAgent6').Installed
'@
$new=@'
   }
  }
  foreach($rel in @('config.json','secret.dat')){$p=Join-Path $PrintDataRoot $rel;DurablePath $p;if(Test-Path -LiteralPath $p){throw 'INITIAL_CUT_DATA_OR_IDENTITY_PRESENT'}}
  $defaultPrintRoot=Join-Path ([Environment]::GetFolderPath('CommonApplicationData')) 'SOKNA\print-worker';if(-not(Same-PrintPath $PrintDataRoot $defaultPrintRoot)){foreach($rel in @('config.json','secret.dat')){$p=Join-Path $defaultPrintRoot $rel;DurablePath $p;if(Test-Path -LiteralPath $p){throw 'INITIAL_CUT_DATA_OR_IDENTITY_PRESENT'}}}
  if((Service-Info 'SoknaPrintAgent6').Installed
'@
$core=Replace-Once $core $old $new 'core-initial-cut-print-root'
$parseTokens=$null;$parseErrors=$null
[System.Management.Automation.Language.Parser]::ParseInput($core,[ref]$parseTokens,[ref]$parseErrors)|Out-Null
if($parseErrors.Count){throw "F10_CORE_PARSE_FAILED: $($parseErrors[0].Message)"}
Write-Text $CorePath $core $false

$wrapperHelpers=$coreHelpers -replace '(?s)function Assert-PrintDataRootUnchanged\{.*?\}\s*$',''
$wrapper=Replace-Once $wrapper "function Test-FirstRecoveryInstall($plan,[string]$shell,[string]$install,[string]$data){" ($wrapperHelpers+([char]10).ToString()+"function Test-FirstRecoveryInstall($plan,[string]$shell,[string]$install,[string]$data){") 'wrapper-helper-insert'
$wrapper=Replace-Once $wrapper "function Test-FirstRecoveryInstall($plan,[string]$shell,[string]$install,[string]$data){" "function Test-FirstRecoveryInstall($plan,[string]$shell,[string]$install,[string]$data,[string]$printDataRoot){" 'wrapper-first-recovery-signature'
$wrapper=Replace-Once $wrapper "$shell=[IO.Path]::GetFullPath($shell).TrimEnd('\');$install=[IO.Path]::GetFullPath($install).TrimEnd('\');$data=[IO.Path]::GetFullPath($data).TrimEnd('\')" "$shell=[IO.Path]::GetFullPath($shell).TrimEnd('\');$install=[IO.Path]::GetFullPath($install).TrimEnd('\');$data=[IO.Path]::GetFullPath($data).TrimEnd('\');$printDataRoot=[IO.Path]::GetFullPath($printDataRoot).TrimEnd('\')" 'wrapper-first-recovery-paths'
$old=@'
$default=Join-Path ([Environment]::GetFolderPath('CommonApplicationData')) 'SOKNA'
    if(-not$data.Equals($default,[StringComparison]::OrdinalIgnoreCase)){
      $proof=$false;$expectedPrint=Join-Path $data 'print-worker'
'@
$new=@'
$default=Join-Path ([Environment]::GetFolderPath('CommonApplicationData')) 'SOKNA';$defaultPrint=Join-Path $default 'print-worker'
    if(-not$printDataRoot.Equals($defaultPrint,[StringComparison]::OrdinalIgnoreCase)){
      $proof=$false;$expectedPrint=$printDataRoot
'@
$wrapper=Replace-Once $wrapper $old $new 'wrapper-first-recovery-print-root'
$wrapper=Replace-Once $wrapper "foreach($base in @($shell,$data)){" "foreach($base in @($shell,$data,$printDataRoot)){" 'wrapper-first-recovery-reparse'
$old=@'
foreach($rel in @('setup\windows-services-state.json','setup\maintenance-only-component-receipt-v1.json','setup\previous-windows-services-version.txt','runtime\runtime-config.json','Maintenance')){if(Test-Path -LiteralPath (Join-Path $data $rel) -ErrorAction Stop){return $false}}
'@
$new=@'
foreach($rel in @('setup\windows-services-state.json','setup\maintenance-only-component-receipt-v1.json','setup\previous-windows-services-version.txt','runtime\runtime-config.json','Maintenance')){if(Test-Path -LiteralPath (Join-Path $data $rel) -ErrorAction Stop){return $false}}
    if((Test-Path -LiteralPath (Join-Path $printDataRoot 'config.json') -ErrorAction Stop)-or(Test-Path -LiteralPath (Join-Path $printDataRoot 'secret.dat') -ErrorAction Stop)){return $false}
'@
$wrapper=Replace-Once $wrapper $old $new 'wrapper-first-recovery-print-files'
$old=@'
function Assert-PlanPreflight {
  if([string]$plan.mode-eq'uninstall'){Add-Event 'privileged_plan_preflight_completed' 'completed' @{mode='uninstall';mutations_validated=0};return}
'@
$new=@'
function Assert-PlanPreflight {
  if([string]$plan.mode-eq'uninstall'){Add-Event 'privileged_plan_preflight_completed' 'completed' @{mode='uninstall';mutations_validated=0};return}
  $dataRoot=Full ([string]$plan.data_root);$script:PrintDataRoot=Resolve-PrintDataRoot $dataRoot ([string]$plan.print_data_root)
'@
$wrapper=Replace-Once $wrapper $old $new 'wrapper-plan-root-preflight'
$wrapper=Replace-Once $wrapper "not(Test-FirstRecoveryInstall $plan $ShellRoot ([string]$plan.install_root) ([string]$plan.data_root))" "not(Test-FirstRecoveryInstall $plan $ShellRoot ([string]$plan.install_root) ([string]$plan.data_root) $script:PrintDataRoot)" 'wrapper-first-recovery-call'
$wrapper=Replace-Once $wrapper "DurableJson (Join-Path $TxDir 'wrapper-intent.json') ([ordered]@{format='sokna-windows-wrapper-intent-v1';transaction_id=$Tx;correlation_id=$Corr;plan_sha256=(DurableSha $PlanFile);core_sha256=(DurableSha $core);legacy_snapshot=$LegacySnapshot})" "DurableJson (Join-Path $TxDir 'wrapper-intent.json') ([ordered]@{format='sokna-windows-wrapper-intent-v1';transaction_id=$Tx;correlation_id=$Corr;plan_sha256=(DurableSha $PlanFile);core_sha256=(DurableSha $core);print_data_root=$script:PrintDataRoot;legacy_snapshot=$LegacySnapshot})" 'wrapper-intent-print-root'
$parseTokens=$null;$parseErrors=$null
[System.Management.Automation.Language.Parser]::ParseInput($wrapper,[ref]$parseTokens,[ref]$parseErrors)|Out-Null
if($parseErrors.Count){throw "F10_WRAPPER_PARSE_FAILED: $($parseErrors[0].Message)"}
Write-Text $WrapperPath $wrapper $true
Write-Host ("F10_PACKAGED_CORE_SHA256="+(Hash $CorePath))
Write-Host ("F10_PACKAGED_WRAPPER_SHA256="+(Hash $WrapperPath))
Write-Host 'PASS_F10_PACKAGED_CORE_STATIC_PATCH'
