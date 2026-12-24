param([Parameter(Mandatory=$true)][string]$PlanFile)
$ErrorActionPreference='Stop'
Set-StrictMode -Version Latest

function Full([string]$p,[string]$label){
  if([string]::IsNullOrWhiteSpace($p)){throw "$label must be absolute."}
  try{$root=[IO.Path]::GetPathRoot($p);$full=[IO.Path]::GetFullPath($p)}catch{throw "$label must be an absolute valid path."}
  if([string]::IsNullOrWhiteSpace($root)-or-not(($root-match'^[A-Za-z]:[\\/]')-or$root.StartsWith('\\'))){throw "$label must be absolute."}
  return $full
}
function Same-Path([string]$a,[string]$b){try{$x=[IO.Path]::GetFullPath($a).TrimEnd('\\');$y=[IO.Path]::GetFullPath($b).TrimEnd('\\');return $x.Equals($y,[StringComparison]::OrdinalIgnoreCase)}catch{return $false}}
function Safe([string]$v){$v=([string]$v-replace'[\r\n\0]',' ').Trim();$v=$v-replace'(?i)ws1_[a-f0-9]{24}_[a-f0-9]{48}','[PAIRING_CODE_REDACTED]';$v=$v-replace'(?i)(token|secret|credential|password)(\s*[:=]\s*)[^\s,;\}\]]+','$1$2[REDACTED]';if($v.Length-gt1200){$v=$v.Substring(0,1200)};$v}
function Sha([string]$p){
  if(-not(Test-Path -LiteralPath $p -PathType Leaf)){return ''}
  $stream=[IO.File]::OpenRead($p)
  try{
    $hasher=[Security.Cryptography.SHA256]::Create()
    try{$bytes=$hasher.ComputeHash($stream)}finally{$hasher.Dispose()}
  }finally{$stream.Dispose()}
  return (([BitConverter]::ToString($bytes))-replace'-','').ToLowerInvariant()
}
function VersionOf([string]$p){if(-not(Test-Path $p -PathType Leaf)){return ''};$info=[Diagnostics.FileVersionInfo]::GetVersionInfo($p);$v=$info.FileVersion;if(-not$v){$v=$info.ProductVersion};if($v){$base=([string]$v).Split('+')[0];if($base-match'^\d+\.\d+\.\d+\.0$'){$base=$base.Substring(0,$base.Length-2)};return $base};''}
function Compare-Version([string]$a,[string]$b){
  function Parts([string]$v){
    $base=([string]$v).Split('+')[0].Split('-')[0].Trim()
    $tokens=@($base.Split('.')|Where-Object{$_-ne''})
    if($tokens.Count-lt1-or$tokens.Count-gt4){return $null}
    $parts=@(0,0,0,0)
    for($i=0;$i-lt$tokens.Count;$i++){$n=0;if(-not[int]::TryParse($tokens[$i],[ref]$n)-or$n-lt0){return $null};$parts[$i]=$n}
    return ,$parts
  }
  $pa=Parts $a;$pb=Parts $b
  if($null-eq$pa-or$null-eq$pb){return -1}
  for($i=0;$i-lt4;$i++){if($pa[$i]-gt$pb[$i]){return 1};if($pa[$i]-lt$pb[$i]){return -1}}
  return 0
}
function Prop($o,[string]$n,$default=$null){if($null-ne$o-and$o.PSObject.Properties.Name-contains$n){return $o.$n};$default}
function Service-Info([string]$name){
  $key="HKLM:\SYSTEM\CurrentControlSet\Services\$name"
  if(-not(Test-Path $key)){return [pscustomobject]@{Installed=$false;State='';ImagePath='';WasRunning=$false;ProcessId=[uint32]0}}
  $image=[string](Get-ItemProperty $key -Name ImagePath -ErrorAction SilentlyContinue).ImagePath
  $svc=Get-CimInstance Win32_Service -Filter ("Name='"+$name+"'") -ErrorAction SilentlyContinue
  [pscustomobject]@{Installed=$true;State=$(if($svc){[string]$svc.State}else{'Unknown'});ImagePath=$image;WasRunning=($svc-and[string]$svc.State-eq'Running');ProcessId=$(if($svc){[uint32]$svc.ProcessId}else{[uint32]0})}
}
function Service-Exe([string]$image){
  if([string]::IsNullOrWhiteSpace($image)){return ''}
  if($image-match'^\s*"([^"]+\.exe)"'){return [string]$Matches[1]}
  if($image-match'^\s*([^\s"]+\.exe)'){return [string]$Matches[1]}
  return ''
}
function Owned([string]$image,[string]$root){
  try{
    $exe=Service-Exe $image
    if([string]::IsNullOrWhiteSpace($exe)){return $false}
    $full=[IO.Path]::GetFullPath($exe)
    $prefix=[IO.Path]::GetFullPath($root).TrimEnd('\')+'\'
    return $full.StartsWith($prefix,[StringComparison]::OrdinalIgnoreCase)
  }catch{return $false}
}
function Quote([string]$v){'"'+$v.Replace('"','\"')+'"'}
function Runtime-Cmd([string]$exe,[string]$cfg){(Quote $exe)+' --config '+(Quote $cfg)}
function Simple-Cmd([string]$exe){Quote $exe}
function Registration-Matches([string]$id,[string]$image,[string]$installed,[string]$dataRoot){
  if([string]::IsNullOrWhiteSpace($image)){return $false}
  $normalized=$image.Trim()
  if($normalized.IndexOf($installed,[StringComparison]::OrdinalIgnoreCase)-lt0){return $false}
  if($id-eq'runtime'){
    $cfg=Join-Path $dataRoot 'runtime\runtime-config.json'
    return $normalized.IndexOf('--config',[StringComparison]::OrdinalIgnoreCase)-ge0-and$normalized.IndexOf($cfg,[StringComparison]::OrdinalIgnoreCase)-ge0
  }
  return $true
}
function Wait-ProcessExit([uint32]$processId,[int]$seconds,[string]$label){
  if($processId-le0){return}
  $deadline=[DateTime]::UtcNow.AddSeconds($seconds)
  while([DateTime]::UtcNow-lt$deadline){if(-not(Get-Process -Id $processId -ErrorAction SilentlyContinue)){return};Start-Sleep -Milliseconds 150}
  $process=Get-Process -Id $processId -ErrorAction SilentlyContinue
  if($process){try{Stop-Process -Id $processId -Force -ErrorAction Stop}catch{}}
  $deadline=[DateTime]::UtcNow.AddSeconds(5)
  while([DateTime]::UtcNow-lt$deadline){if(-not(Get-Process -Id $processId -ErrorAction SilentlyContinue)){return};Start-Sleep -Milliseconds 150}
  throw "$label process did not exit after service stop (PID $processId)."
}
function Get-OwnedProcesses([string]$root){
  if([string]::IsNullOrWhiteSpace($root)){return @()}
  try{$base=[IO.Path]::GetFullPath($root).TrimEnd('\')}catch{return @()}
  $prefix=$base+'\'
  return @(Get-CimInstance Win32_Process -ErrorAction SilentlyContinue|Where-Object{
    $path=[string]$_.ExecutablePath
    -not[string]::IsNullOrWhiteSpace($path)-and($path.Equals($base,[StringComparison]::OrdinalIgnoreCase)-or$path.StartsWith($prefix,[StringComparison]::OrdinalIgnoreCase))
  })
}
function Wait-OwnedProcessesExit([string]$root,[int]$seconds,[bool]$forceAfterTimeout){
  if([string]::IsNullOrWhiteSpace($root)){return}
  $deadline=[DateTime]::UtcNow.AddSeconds($seconds)
  do{$rows=@(Get-OwnedProcesses $root);if($rows.Count-eq0){return};Start-Sleep -Milliseconds 200}while([DateTime]::UtcNow-lt$deadline)
  if($forceAfterTimeout){
    foreach($row in $rows){try{Stop-Process -Id ([int]$row.ProcessId) -Force -ErrorAction Stop}catch{}}
    $deadline=[DateTime]::UtcNow.AddSeconds(5)
    do{$rows=@(Get-OwnedProcesses $root);if($rows.Count-eq0){return};Start-Sleep -Milliseconds 150}while([DateTime]::UtcNow-lt$deadline)
  }
  $detail=($rows|ForEach-Object{([string]$_.Name)+'#'+([string]$_.ProcessId)})-join', '
  throw "Owned process shutdown did not complete under [$root]: $detail"
}
function Stop-Svc([string]$name,[string]$ownedRoot){
  $probe=Service-Info $name
  if(-not$probe.Installed){if(-not[string]::IsNullOrWhiteSpace($ownedRoot)){Wait-OwnedProcessesExit $ownedRoot 1 $true};return}
  $processId=[uint32]$probe.ProcessId
  $svc=Get-Service $name -ErrorAction Stop
  try{
    if($svc.Status-ne'Stopped'){
      try{
        if($svc.Status-ne'StopPending'){Stop-Service -Name $name -ErrorAction Stop}
        $svc.WaitForStatus('Stopped',[TimeSpan]::FromSeconds(30))
      }catch{
        $scmError=Safe ([string]$_.Exception.Message)
        $errorType=$_.Exception.GetType().Name
        $svc.Refresh()
        if($svc.Status-eq'StopPending'){
          try{$svc.WaitForStatus('Stopped',[TimeSpan]::FromSeconds(15))}catch{$svc.Refresh()}
        }
        # Legacy 6.2.10 can crash on SCM Stop while unwinding a thread-affine
        # Mutex. Stop-Service then throws before SCM observes the process exit.
        # Give the same owned PID a bounded window to settle; do not force-kill
        # or mutate any unrelated service. New PID means an intervening restart.
        $svc.Refresh()
        if($svc.Status-ne'Stopped'){
          $settleDeadline=[DateTime]::UtcNow.AddSeconds(18)
          while([DateTime]::UtcNow-lt$settleDeadline){
            $svc.Refresh()
            if($svc.Status-eq'Stopped'){break}
            $observed=Service-Info $name
            if($processId-gt0-and[uint32]$observed.ProcessId-gt0-and[uint32]$observed.ProcessId-ne$processId){
              Event 'service_stop_restart_observed' 'failed' @{service=$name;old_pid=$processId;new_pid=$observed.ProcessId}
              break
            }
            Start-Sleep -Milliseconds 250
          }
          $svc.Refresh()
          Event 'service_stop_settle_poll' $(if($svc.Status-eq'Stopped'){'completed'}else{'failed'}) @{service=$name;pid=$processId;state=[string]$svc.Status}
        }
        if($svc.Status-ne'Stopped'){
          Event 'service_stop_rejected' 'failed' @{
            service=$name;service_state=[string]$svc.Status;
            can_stop=[bool]$svc.CanStop;pid=$processId;
            error_type=$errorType;scm_error=$scmError
          }
          throw "SERVICE_STOP_REJECTED: $name status=$($svc.Status) pid=$processId error_type=$errorType; $scmError"
        }
        Event 'service_stop_reconciled' 'completed' @{service=$name;pid=$processId;scm_error=$scmError}
      }
    }
  }finally{$svc.Dispose()}
  Wait-ProcessExit $processId 15 $name
  if(-not[string]::IsNullOrWhiteSpace($ownedRoot)){Wait-OwnedProcessesExit $ownedRoot 15 $true}
}
function Delete-Svc([string]$name,[string]$ownedRoot){
  $s=Get-Service $name -ErrorAction SilentlyContinue
  if(-not$s){if(-not[string]::IsNullOrWhiteSpace($ownedRoot)){Wait-OwnedProcessesExit $ownedRoot 1 $true};return}
  $s.Dispose();Stop-Svc $name $ownedRoot
  & "$env:SystemRoot\System32\sc.exe" delete $name|Out-Null
  if($LASTEXITCODE-ne0){throw "Service deletion failed: $name"}
  for($i=0;$i-lt100;$i++){$probe=Get-Service $name -ErrorAction SilentlyContinue;if(-not$probe){return};$probe.Dispose();Start-Sleep -Milliseconds 100}
  throw "Service deletion timeout: $name"
}
function Create-Svc([string]$name,[string]$cmd,[string]$display,[bool]$auto){New-Service -Name $name -BinaryPathName $cmd -DisplayName $display -StartupType $(if($auto){'Automatic'}else{'Manual'}) -ErrorAction Stop|Out-Null;if($auto){Set-ItemProperty ("HKLM:\SYSTEM\CurrentControlSet\Services\"+$name) -Name DelayedAutoStart -Type DWord -Value 1 -Force}}
function Start-Svc([string]$name){Start-Service $name -ErrorAction Stop;$s=Get-Service $name -ErrorAction Stop;try{$s.WaitForStatus('Running',[TimeSpan]::FromSeconds(25))}finally{$s.Dispose()}}
function Copy-TreeAtomic([string]$src,[string]$dst){if(-not(Test-Path $src -PathType Container)){throw "Payload root missing: $src"};$parent=[IO.Path]::GetDirectoryName($dst);New-Item -ItemType Directory -Path $parent -Force|Out-Null;$stage=$dst+'.__incoming.'+[guid]::NewGuid().ToString('N');$backup=$dst+'.__old.'+[guid]::NewGuid().ToString('N');Copy-Item $src $stage -Recurse -Force;$old=$false;try{if(Test-Path $dst){Move-Item $dst $backup -Force;$old=$true};Move-Item $stage $dst -Force;if($old-and(Test-Path $backup)){Remove-Item $backup -Recurse -Force}}catch{if(Test-Path $stage){Remove-Item $stage -Recurse -Force -ErrorAction SilentlyContinue};if($old-and-not(Test-Path $dst)-and(Test-Path $backup)){Move-Item $backup $dst -Force};throw}}

# Print files are copied inside their existing owned root; replacing the whole
# folder by rename fails on healthy Windows installations with inherited ACLs.
# Exact file snapshots and readback protect rollback after partial copies.
function Owned-TreeHash([string]$root){
  if(-not(Test-Path -LiteralPath $root -PathType Container)){return ''}
  $prefix=[IO.Path]::GetFullPath($root).TrimEnd('\')+'\'
  $rows=@(Get-ChildItem -LiteralPath $root -File -Recurse|Sort-Object FullName|ForEach-Object{
    $relative=$_.FullName.Substring($prefix.Length).Replace('\','/')
    $hash=(Get-FileHash -LiteralPath $_.FullName -Algorithm SHA256).Hash.ToLowerInvariant()
    ($relative+'='+$hash)
  })
  $sha=[Security.Cryptography.SHA256]::Create()
  try{return ([BitConverter]::ToString($sha.ComputeHash([Text.Encoding]::UTF8.GetBytes(($rows -join [char]10))))).Replace('-','').ToLowerInvariant()}
  finally{$sha.Dispose()}
}
function Copy-PrintTreeInPlace([string]$src,[string]$dst){
  if(-not(Test-Path -LiteralPath $src -PathType Container)){throw 'PRINT_AGENT_PAYLOAD_MISSING'}
  New-Item -ItemType Directory -Path $dst -Force|Out-Null
  $probe=Join-Path $dst ('.sokna-write-probe-'+[guid]::NewGuid().ToString('N'))
  try{[IO.File]::WriteAllText($probe,'probe')}catch{throw ('PRINT_AGENT_DIRECTORY_ACCESS_DENIED: '+$_.Exception.Message)}
  finally{if(Test-Path -LiteralPath $probe){Remove-Item -LiteralPath $probe -Force}}
  $prefix=[IO.Path]::GetFullPath($src).TrimEnd('\')+'\'
  $items=@(Get-ChildItem -LiteralPath $src -File -Recurse)
  foreach($file in $items){
    $rel=$file.FullName.Substring($prefix.Length);$dest=Join-Path $dst $rel
    if(Test-Path -LiteralPath $dest -PathType Leaf){
      try{$f=[IO.File]::Open($dest,[IO.FileMode]::Open,[IO.FileAccess]::ReadWrite,[IO.FileShare]::None);$f.Dispose()}
      catch{throw ('PRINT_AGENT_LOCK_OR_FILE_ACL: '+$rel+' / '+$_.Exception.Message)}
    }
  }
  foreach($file in $items){
    $rel=$file.FullName.Substring($prefix.Length);$dest=Join-Path $dst $rel
    New-Item -ItemType Directory -Path (Split-Path $dest -Parent) -Force|Out-Null
    Copy-Item -LiteralPath $file.FullName -Destination $dest -Force -ErrorAction Stop
    if((Sha $dest)-ne(Sha $file.FullName)){throw ('PRINT_AGENT_COPY_HASH_MISMATCH: '+$rel)}
  }
}
function Restore-PrintTree([string]$backup,[string]$dst,[bool]$existed,[string]$expected){
  if(-not$existed){
    if(Test-Path -LiteralPath $dst){Remove-Item -LiteralPath $dst -Recurse -Force}
    return
  }
  if((Owned-TreeHash $dst)-eq$expected){return}
  Copy-PrintTreeInPlace $backup $dst
  $prefix=[IO.Path]::GetFullPath($dst).TrimEnd('\')+'\'
  foreach($file in @(Get-ChildItem -LiteralPath $dst -File -Recurse)){
    $relative=$file.FullName.Substring($prefix.Length)
    if(-not(Test-Path -LiteralPath (Join-Path $backup $relative) -PathType Leaf)){Remove-Item -LiteralPath $file.FullName -Force}
  }
  if((Owned-TreeHash $dst)-ne$expected){throw 'PRINT_AGENT_ROLLBACK_EXACT_HASH_MISMATCH'}
}

function Snapshot([string]$src,[string]$dst){if(Test-Path $src -PathType Container){Copy-Item $src $dst -Recurse -Force;return $true};$false}
function WriteJson([string]$p,$o){$o|ConvertTo-Json -Depth 12|Set-Content $p -Encoding UTF8}

$PlanFile=Full $PlanFile 'PlanFile';$plan=Get-Content $PlanFile -Raw|ConvertFrom-Json
if([string]$plan.format-ne'sokna-windows-install-plan-v3'-or[int]$plan.schema_version-ne3){throw 'Unsupported install plan.'}
$ShellRoot=Full ([string]$plan.shell_root) 'ShellRoot';$InstallRoot=Full ([string]$plan.install_root) 'InstallRoot';$DataRoot=Full ([string]$plan.data_root) 'DataRoot';$printRootValue=[string]$plan.print_data_root
$serviceEnvironment=@()
try{$serviceEnvironment=@((Get-ItemProperty -LiteralPath 'HKLM:\SYSTEM\CurrentControlSet\Services\SoknaPrintWorker' -Name Environment -ErrorAction Stop).Environment)}catch{}
$printEnvRoots=@()
foreach($item in $serviceEnvironment){
  $eq=([string]$item).IndexOf('=')
  if($eq-gt0-and([string]$item).Substring(0,$eq)-in@('SOKNA_PRINT_WORKER_DATA_ROOT','SOKNA_PRINT_AGENT_DATA_ROOT')){
    $v=([string]$item).Substring($eq+1)
    if($v){$printEnvRoots+=([IO.Path]::GetFullPath([Environment]::ExpandEnvironmentVariables($v)));if([string]::IsNullOrWhiteSpace($printRootValue)){$printRootValue=$v}}
  }
}
foreach($name in @('SOKNA_PRINT_WORKER_DATA_ROOT','SOKNA_PRINT_AGENT_DATA_ROOT')){
  $v=[Environment]::GetEnvironmentVariable($name,'Machine')
  if($v){$printEnvRoots+=([IO.Path]::GetFullPath([Environment]::ExpandEnvironmentVariables($v)));if([string]::IsNullOrWhiteSpace($printRootValue)){$printRootValue=$v}}
}
if([string]::IsNullOrWhiteSpace($printRootValue)){
  foreach($key in @('HKLM:\SOFTWARE\Sokna\Local\PrintWorker','HKLM:\SOFTWARE\Sokna\PrintAgent')){
    try{$v=[string](Get-ItemProperty -Path $key -Name DataRoot -ErrorAction Stop).DataRoot;if($v){$printRootValue=$v;break}}catch{}
  }
  if([string]::IsNullOrWhiteSpace($printRootValue)){$printRootValue=Join-Path ([Environment]::GetFolderPath('CommonApplicationData')) 'SOKNA\print-worker'}
}
$PrintDataRoot=Full $printRootValue 'PrintDataRoot';$Tx=[string]$plan.transaction_id;$Corr=[string]$plan.correlation_id;$Session=[string]$plan.setup_session_id
$TxDir=[IO.Path]::GetDirectoryName($PlanFile);$Events=Join-Path $TxDir 'system-events.jsonl';$Result=Join-Path $TxDir 'install-result.json';$Backup=Join-Path $TxDir 'rollback';New-Item -ItemType Directory -Path $Backup -Force|Out-Null
$CurrentComponent='—';$CurrentPhase='Preflight';$Applied=New-Object Collections.Generic.List[string];$Snapshots=@{}
function Event([string]$name,[string]$result,$data=$null){$row=[ordered]@{format='sokna-installer-event-v1';at_utc=[DateTime]::UtcNow.ToString('o');transaction_id=$Tx;correlation_id=$Corr;setup_session_id=$Session;event_name=$name;result=$result;component=$CurrentComponent;phase=$CurrentPhase;data=$data};Add-Content $Events ($row|ConvertTo-Json -Compress -Depth 8) -Encoding UTF8}
function Finish([string]$status,[int]$code,[string]$summary,[bool]$rollback,[bool]$reboot,[string]$originalComponent='',[string]$originalPhase=''){WriteJson $Result ([ordered]@{format='sokna-install-result-v1';transaction_id=$Tx;correlation_id=$Corr;completed_at_utc=[DateTime]::UtcNow.ToString('o');status=$status;exit_code=$code;summary=(Safe $summary);failed_component=$(if($status-eq'completed'){'—'}elseif($originalComponent){$originalComponent}else{$CurrentComponent});failed_phase=$(if($status-eq'completed'){'—'}elseif($originalPhase){$originalPhase}else{$CurrentPhase});rollback_complete=$rollback;reboot_required=$reboot;components=@($script:Resolved|ForEach-Object{[ordered]@{component_id=$_.Id;action=$_.Action;current_version=$_.CurrentVersion;target_version=$_.TargetVersion;before_sha256=$_.InstalledHash;target_sha256=$_.TargetHash}})})}

$manifest=Get-Content (Join-Path $ShellRoot 'windows-services-component-manifest-v2.json') -Raw|ConvertFrom-Json
if([string]$manifest.format-ne'sokna-windows-component-manifest-v2'-or[int]$manifest.schema_version-ne2-or[string]$manifest.package_version-ne[string]$plan.package_version){throw 'Component manifest mismatch.'}
$statePath=Join-Path $DataRoot 'setup\windows-services-state.json';$oldState=$null
if(Test-Path -LiteralPath $statePath -PathType Leaf){
  try{$oldState=Get-Content -LiteralPath $statePath -Raw|ConvertFrom-Json}catch{throw 'INSTALL_STATE_UNVERIFIED'}
  $stateFormat=[string]$oldState.format
  $stateVersion=$null
  try{$stateVersion=[version][string]$oldState.package_version}catch{throw 'INSTALL_STATE_UNVERIFIED'}
  if($stateFormat-notin@('sokna-windows-services-install-state-v1','sokna-windows-services-install-state-v2')-or[string]$oldState.package_owner-ne'windows-services-packaging'-or-not(Same-Path ([string]$oldState.install_root) $InstallRoot)-or-not(Same-Path ([string]$oldState.data_root) $DataRoot)){throw 'INSTALL_STATE_UNVERIFIED'}
}
$paired=[bool](Prop $oldState 'paired' $false)
if(-not$PrintDataRoot.EndsWith('\print-worker',[StringComparison]::OrdinalIgnoreCase)){throw 'INSTALL_PRINT_DATA_ROOT_CONFLICT'}
$printRegistry=@();$printRegistry64=@()
foreach($view in @(64,32)){
  $base=if($view-eq64){'Registry::HKEY_LOCAL_MACHINE\SOFTWARE\Sokna\Local\PrintWorker'}else{'Registry::HKEY_LOCAL_MACHINE\SOFTWARE\WOW6432Node\Sokna\Local\PrintWorker'}
  foreach($key in @($base,($base.Replace('Local\PrintWorker','PrintAgent')))){
    try{$v=[string](Get-ItemProperty -LiteralPath $key -Name DataRoot -ErrorAction Stop).DataRoot;if($v){$resolved=[IO.Path]::GetFullPath([Environment]::ExpandEnvironmentVariables($v));$printRegistry+=$resolved;if($view-eq64){$printRegistry64+=$resolved}}}catch{}
  }
}
foreach($v in $printRegistry){if(-not$v.Equals($PrintDataRoot,[StringComparison]::OrdinalIgnoreCase)){throw 'INSTALL_PRINT_DATA_ROOT_CONFLICT'}}
foreach($v in $printEnvRoots){if(-not$v.Equals($PrintDataRoot,[StringComparison]::OrdinalIgnoreCase)){throw 'INSTALL_PRINT_DATA_ROOT_CONFLICT'}}
$defaultPrintRoot=Join-Path ([Environment]::GetFolderPath('CommonApplicationData')) 'SOKNA\print-worker'
if(-not$PrintDataRoot.Equals([IO.Path]::GetFullPath($defaultPrintRoot),[StringComparison]::OrdinalIgnoreCase)-and-not(@($printRegistry64|Where-Object{$_.Equals($PrintDataRoot,[StringComparison]::OrdinalIgnoreCase)}).Count-gt0)){throw 'INSTALL_PRINT_CUSTOM_ROOT_UNPROVEN'}
$recordedPrintRoot=[string](Prop $oldState 'print_data_root' '')
if($recordedPrintRoot-and-not([IO.Path]::GetFullPath($recordedPrintRoot).Equals($PrintDataRoot,[StringComparison]::OrdinalIgnoreCase))){throw 'INSTALL_PRINT_DATA_ROOT_CONFLICT'}
if(-not$PrintDataRoot.Equals([IO.Path]::GetFullPath($defaultPrintRoot),[StringComparison]::OrdinalIgnoreCase)){
  $legacyRoot=Split-Path $PrintDataRoot -Parent
  $legacyStatePath=Join-Path $legacyRoot 'setup\windows-services-state.json'
  if(-not(Test-Path -LiteralPath $legacyStatePath -PathType Leaf)){throw 'INSTALL_PRINT_LEGACY_STATE_UNVERIFIED'}
  try{$legacyState=Get-Content -LiteralPath $legacyStatePath -Raw|ConvertFrom-Json}catch{throw 'INSTALL_PRINT_LEGACY_STATE_UNVERIFIED'}
  $legacyVersion=$null;$activeVersion=$null
  try{$legacyVersion=[version][string]$legacyState.package_version;$activeVersion=[version][string]$oldState.package_version}catch{throw 'INSTALL_PRINT_LEGACY_STATE_AMBIGUOUS'}
  $legacyFormat=[string]$legacyState.format
  $legacyPhase=[string](Prop $legacyState 'pairing_phase' '')
  $legacyPending=[string](Prop $legacyState 'pending_pairing_id' '')
  if($legacyFormat-notin@('sokna-windows-services-install-state-v1','sokna-windows-services-install-state-v2')-or[string]$legacyState.package_owner-ne'windows-services-packaging'-or-not([bool]$legacyState.paired)-or-not$paired-or-not([IO.Path]::GetFullPath([string]$legacyState.install_root).Equals($InstallRoot,[StringComparison]::OrdinalIgnoreCase))-or-not([IO.Path]::GetFullPath([string]$legacyState.data_root).Equals([IO.Path]::GetFullPath($legacyRoot),[StringComparison]::OrdinalIgnoreCase))-or$legacyVersion-ge$activeVersion-or$legacyPhase-notin@('','confirmed')-or$legacyPending){throw 'INSTALL_PRINT_LEGACY_STATE_AMBIGUOUS'}
  if((Test-Path -LiteralPath (Join-Path $legacyRoot 'setup\pairing-resume-v1\checkpoint.dpapi'))-or(Test-Path -LiteralPath (Join-Path $legacyRoot 'Installer\disaster-v1\current.json'))-or(Test-Path -LiteralPath (Join-Path $legacyRoot 'setup\maintenance-only-component-receipt-v1.json'))){throw 'INSTALL_PRINT_LEGACY_STATE_AMBIGUOUS'}
  if(-not(Test-Path -LiteralPath (Join-Path $PrintDataRoot 'config.json') -PathType Leaf)-or-not(Test-Path -LiteralPath (Join-Path $PrintDataRoot 'secret.dat') -PathType Leaf)){throw 'INSTALL_PRINT_DATA_ROOT_UNVERIFIED'}
}
function Resolve-One($m){
  $id=[string]$m.component_id;$target=Join-Path $ShellRoot (([string]$m.payload_primary).Replace('/','\'));$installed=Join-Path $InstallRoot (([string]$m.installed_primary).Replace('/','\'));$svcName=[string](Prop $m 'service_name' '');$svc=$(if($svcName){Service-Info $svcName}else{[pscustomobject]@{Installed=(Test-Path $installed);State='n/a';ImagePath='';WasRunning=$false;ProcessId=[uint32]0}});$targetHash=Sha $target;if(-not$targetHash){throw "Target payload missing: $id"};$ih=Sha $installed;$current=VersionOf $installed;$exists=(Test-Path $installed -PathType Leaf)-and($(if($svcName){[bool]$svc.Installed}else{$true}));$action='KEEP';$reason='verified'
  if($svcName-and[bool]$svc.Installed-and-not(Owned ([string]$svc.ImagePath) $InstallRoot)){$action='BLOCKED';$reason='service_image_outside_owned_root'}
  elseif(-not$exists){$action='INSTALL';$reason='missing'}
  else{$cmp=Compare-Version $current ([string]$m.version);if($cmp-gt0){$action='BLOCKED';$reason='installed_newer'}elseif($cmp-lt0){$action='UPDATE';$reason='version_older'}elseif($ih-ne$targetHash){$action='REPAIR';$reason='hash_drift'};if($svcName-and$action-eq'KEEP'){$expected=$(if($id-eq'runtime'){Runtime-Cmd $installed (Join-Path $DataRoot 'runtime\runtime-config.json')}else{Simple-Cmd $installed});if(-not(Registration-Matches $id ([string]$svc.ImagePath) $installed $DataRoot)){$action='REPAIR';$reason='service_registration_drift'}}}
  if([string]$plan.mode-eq'repair'-and$action-eq'KEEP'){$action='REPAIR';$reason='explicit_repair'}
  [pscustomobject]@{Id=$id;Primary=[bool]$m.primary;Parent=[string](Prop $m 'parent_component' '');TargetVersion=[string]$m.version;CurrentVersion=$(if($current){$current}else{'—'});Action=$action;Reason=$reason;TargetPath=$target;InstalledPath=$installed;TargetHash=$targetHash;InstalledHash=$ih;ServiceName=$svcName;Service=$svc;Group=[string]$m.transaction_group}
}
$script:Resolved=@()
try{
  $script:Resolved=@($manifest.components|ForEach-Object{Resolve-One $_})
foreach($child in @($script:Resolved|Where-Object{-not$_.Primary-and$_.Parent})){if($child.Action-eq'BLOCKED'){$p=@($script:Resolved|Where-Object{$_.Id-eq$child.Parent})[0];$p.Action='BLOCKED';$p.Reason='subordinate_blocked'}elseif($child.Action-in@('INSTALL','UPDATE','REPAIR')){$p=@($script:Resolved|Where-Object{$_.Id-eq$child.Parent})[0];if($p.Action-eq'KEEP'){$p.Action='REPAIR';$p.Reason='subordinate_requires_sync'}}}
$recoveryMutation=@($script:Resolved|Where-Object{$_.Id-eq'maintenance-recovery-console'-and$_.Action-ne'KEEP'})|Select-Object -First 1
if($recoveryMutation){throw 'Recovery Console mutation requires a dedicated recovery lifecycle; refusing to mutate Maintenance App.'}
foreach($r in $script:Resolved){if($r.Action-eq'BLOCKED'){throw "Unsafe component state: $($r.Id) / $($r.Reason)"};$u=@($plan.components|Where-Object{[string]$_.component_id-eq$r.Id})|Select-Object -First 1;if(-not$u){throw "Component absent from UI plan: $($r.Id)"};if(([string]$u.action).Replace('_','')-ne([string]$r.Action).Replace('_','')){throw "Component plan changed after elevation: $($r.Id), UI=$($u.action), privileged=$($r.Action)"};if([string]$u.target_sha256-ne$r.TargetHash){throw "Target fingerprint changed after elevation: $($r.Id)"}}
}catch{
  $msg=Safe $_.Exception.Message
  $CurrentComponent='—';$CurrentPhase='Preflight'
  Event 'preflight_failed' 'failed' @{error=$msg}
  Finish 'failed' 2 $msg $false $false
  Write-Error $msg
  exit 2
}
Event 'installed_component_inventory_built' 'completed' @{components=@($script:Resolved|ForEach-Object{@{id=$_.Id;version=$_.CurrentVersion;action=$_.Action;reason=$_.Reason}})}

$runtimeRoot=Join-Path $InstallRoot 'Runtime';$runtimeExe=Join-Path $runtimeRoot 'SoknaRuntimeService.exe';$runtimeCfg=Join-Path $DataRoot 'runtime\runtime-config.json';$printRoot=Join-Path $InstallRoot 'PrintAgent';$printExe=Join-Path $printRoot 'Service\Sokna.PrintAgent.Service.exe';$maintRoot=Join-Path $InstallRoot 'Maintenance';$maintApp=Join-Path $maintRoot 'App';$maintRecovery=Join-Path $maintRoot 'Recovery';$maintExe=Join-Path $maintApp 'SoknaMaintenanceSupervisor.exe'
function SaveSnap([string]$id,[string]$root,[string]$svcName){$dst=Join-Path $Backup $id;$before=Owned-TreeHash $root;$ex=Snapshot $root $dst;if($ex-and(Owned-TreeHash $dst)-ne$before){throw "SNAPSHOT_HASH_MISMATCH: $id"};$svc=$(if($svcName){Service-Info $svcName}else{$null});$Snapshots[$id]=[pscustomobject]@{Root=$root;Backup=$dst;Existed=$ex;BeforeHash=$before;Service=$svcName;WasInstalled=$(if($svc){[bool]$svc.Installed}else{$false});WasRunning=$(if($svc){[bool]$svc.WasRunning}else{$false})}}
function Restore([string]$id){if(-not$Snapshots.ContainsKey($id)){return};$s=$Snapshots[$id];if($s.Service){Delete-Svc $s.Service $s.Root};if($id-eq'print-agent'){Restore-PrintTree $s.Backup $s.Root $s.Existed $s.BeforeHash}else{if(Test-Path $s.Root){Remove-Item $s.Root -Recurse -Force};if($s.Existed){Copy-Item $s.Backup $s.Root -Recurse -Force}};if((Owned-TreeHash $s.Root)-ne$s.BeforeHash){throw "ROLLBACK_FILE_READBACK_FAILED: $id"};if($s.WasInstalled-and$s.Existed){switch($id){'runtime'{Create-Svc 'SoknaRuntime' (Runtime-Cmd $runtimeExe $runtimeCfg) 'SOKNA Runtime' $s.WasRunning;if($s.WasRunning){Start-Svc 'SoknaRuntime'}};'print-agent'{Create-Svc 'SoknaPrintWorker' (Simple-Cmd $printExe) 'SOKNA Print Worker' $true;if($s.WasRunning){Start-Svc 'SoknaPrintWorker'}};'maintenance'{Create-Svc 'SoknaMaintenanceSupervisor' (Simple-Cmd $maintExe) 'SOKNA Maintenance Supervisor' $true;if($s.WasRunning){Start-Svc 'SoknaMaintenanceSupervisor'}}}};$after=$(if($s.Service){Service-Info $s.Service}else{$null});if($s.WasInstalled-and(-not$after.Installed-or([bool]$after.WasRunning-ne[bool]$s.WasRunning))){throw "ROLLBACK_SERVICE_READBACK_FAILED: $id"};if(-not$s.WasInstalled-and$after-and$after.Installed){throw "ROLLBACK_UNEXPECTED_SERVICE: $id"}}
function Rollback(){Event 'rollback_started' 'started';$ok=$true;for($i=$Applied.Count-1;$i-ge0;$i--){$id=$Applied[$i];try{$script:CurrentComponent=$id;$script:CurrentPhase='Rollback';Restore $id;Event 'rollback_step' 'completed'}catch{$ok=$false;Event 'rollback_step' 'failed' @{error=(Safe $_.Exception.Message)}}};Event 'rollback_completed' $(if($ok){'completed'}else{'failed'});$ok}
function ApplyRuntime($r){$script:CurrentComponent='runtime';SaveSnap 'runtime' $runtimeRoot 'SoknaRuntime';$Applied.Add('runtime');$script:CurrentPhase='Service stop';Event 'component_action_started' 'started' @{action=$r.Action};if((Service-Info 'SoknaRuntime').Installed){Stop-Svc 'SoknaRuntime' $runtimeRoot};$script:CurrentPhase='Files';New-Item -ItemType Directory -Path $runtimeRoot -Force|Out-Null;Copy-Item $r.TargetPath $runtimeExe -Force;if((Sha $runtimeExe)-ne$r.TargetHash){throw 'Runtime hash verification failed.'};$script:CurrentPhase='Service registration';Delete-Svc 'SoknaRuntime' $runtimeRoot;Create-Svc 'SoknaRuntime' (Runtime-Cmd $runtimeExe $runtimeCfg) 'SOKNA Runtime' $paired;if($paired){$script:CurrentPhase='Health verification';Start-Svc 'SoknaRuntime'};Event 'component_action_completed' 'completed' @{action=$r.Action;after_sha256=(Sha $runtimeExe);shutdown_proof='service-status+process-exit+owned-process-exit'}}
function ApplyPrint($r){$script:CurrentComponent='print-agent';SaveSnap 'print-agent' $printRoot 'SoknaPrintWorker';$Applied.Add('print-agent');$script:CurrentPhase='Service stop';Event 'component_action_started' 'started' @{action=$r.Action};if((Service-Info 'SoknaPrintWorker').Installed){Stop-Svc 'SoknaPrintWorker' $printRoot};$script:CurrentPhase='Files';$source=(Split-Path (Split-Path $r.TargetPath -Parent) -Parent);Copy-PrintTreeInPlace $source $printRoot;if((Sha $printExe)-ne$r.TargetHash){throw 'Print Agent hash verification failed.'};$script:CurrentPhase='Service registration';Delete-Svc 'SoknaPrintWorker' $printRoot;Create-Svc 'SoknaPrintWorker' (Simple-Cmd $printExe) 'SOKNA Print Worker' $true;$script:CurrentPhase='Health verification';Start-Svc 'SoknaPrintWorker';Event 'component_action_completed' 'completed' @{action=$r.Action;after_sha256=(Sha $printExe);shutdown_proof='service-status+process-exit+owned-process-exit';replacement='owned_root_in_place_acl_preflight'}}
function ApplyMaintenance($r){$script:CurrentComponent='maintenance';SaveSnap 'maintenance' $maintApp 'SoknaMaintenanceSupervisor';$Applied.Add('maintenance');$script:CurrentPhase='Service stop';Event 'component_action_started' 'started' @{action=$r.Action};if((Service-Info 'SoknaMaintenanceSupervisor').Installed){Stop-Svc 'SoknaMaintenanceSupervisor' $maintApp};$script:CurrentPhase='Files';$source=(Split-Path $r.TargetPath -Parent);Copy-TreeAtomic $source $maintApp;if((Sha $maintExe)-ne$r.TargetHash){throw 'Maintenance hash verification failed.'};$script:CurrentPhase='Service registration';Delete-Svc 'SoknaMaintenanceSupervisor' $maintApp;Create-Svc 'SoknaMaintenanceSupervisor' (Simple-Cmd $maintExe) 'SOKNA Maintenance Supervisor' $true;$script:CurrentPhase='Health verification';Start-Svc 'SoknaMaintenanceSupervisor';Event 'component_action_completed' 'completed' @{action=$r.Action;after_sha256=(Sha $maintExe);shutdown_proof='service-status+process-exit+owned-process-exit'}}

try{
 if([string]$plan.mode-eq'uninstall'){$CurrentPhase='Uninstall';foreach($x in @(@('runtime','SoknaRuntime',$runtimeRoot),@('print-agent','SoknaPrintWorker',$printRoot),@('maintenance','SoknaMaintenanceSupervisor',$maintRoot))){$CurrentComponent=$x[0];$svc=Service-Info $x[1];if($svc.Installed-and-not(Owned ([string]$svc.ImagePath) $InstallRoot)){throw "Service ownership boundary mismatch: $($x[1])"};Event 'component_action_started' 'started' @{action='UNINSTALL'};if($svc.Installed){Delete-Svc $x[1] $x[2]};if(Test-Path $x[2]){Remove-Item $x[2] -Recurse -Force};Event 'component_action_completed' 'completed'};$CurrentComponent='—';$CurrentPhase='Commit';Finish 'completed' 0 'Windows-owned services removed; ProgramData and business data preserved.' $false $false;exit 0}
 foreach($r in @($script:Resolved|Where-Object{$_.Primary})){if($r.Action-eq'KEEP'){$CurrentComponent=$r.Id;$CurrentPhase='No mutation';Event 'component_action_completed' 'kept' @{action='KEEP';proof='no_stop_no_copy_no_registration_no_restart'};continue};switch($r.Id){'runtime'{ApplyRuntime $r};'print-agent'{ApplyPrint $r};'maintenance'{ApplyMaintenance $r};default{throw "Unknown primary component: $($r.Id)"}}}
 foreach($r in @($script:Resolved|Where-Object{-not$_.Primary-and$_.Parent-eq'maintenance'})){
   $CurrentComponent=$r.Id
   if($r.Action-eq'KEEP'){$CurrentPhase='No mutation';if((Sha $r.InstalledPath)-ne$r.TargetHash){throw "Maintenance subordinate fingerprint mismatch: $($r.Id)"};Event 'component_action_completed' 'kept' @{action='KEEP';proof='no_stop_no_copy_no_registration_no_restart';after_sha256=(Sha $r.InstalledPath)};continue}
   $CurrentPhase='Health verification'
   if((Sha $r.InstalledPath)-ne$r.TargetHash){throw "Maintenance subordinate fingerprint mismatch: $($r.Id)"}
   Event 'component_action_completed' 'completed' @{action=$r.Action;after_sha256=(Sha $r.InstalledPath)}
 }
 # Record observed component versions only after the existing lifecycle has
 # verified the installed pair. Preserve all business release identities.
 if(@($script:Resolved|Where-Object{$_.Id-eq'maintenance'}).Count-eq1){
   $CurrentComponent='maintenance';$CurrentPhase='Component identity synchronization'
   . (Join-Path $ShellRoot 'maintenance-signed-health-v1.ps1')
   . (Join-Path $ShellRoot 'maintenance-installed-versions-v1.ps1')
   Sync-MaintenanceInstalledVersions -AppRoot $maintApp -EvidenceRoot $TxDir
 }
 $CurrentComponent='—';$CurrentPhase='Commit';New-Item -ItemType Directory -Path (Join-Path $DataRoot 'setup') -Force|Out-Null;$state=[ordered]@{}
  if($null-ne$oldState){foreach($property in $oldState.PSObject.Properties){$state[$property.Name]=$property.Value}}
  $state['format']='sokna-windows-services-install-state-v2'
  $state['package_owner']='windows-services-packaging'
  $state['package_version']=[string]$plan.package_version
  $state['installed_at_utc']=[DateTime]::UtcNow.ToString('o')
  $state['install_root']=$InstallRoot
  $state['data_root']=$DataRoot
  $state['print_data_root']=$PrintDataRoot
  $state['paired']=$paired
  $state['local_base_url']=[string](Prop $oldState 'local_base_url' '')
  $state['paired_at_utc']=[string](Prop $oldState 'paired_at_utc' '')
  $state['pairing_lifecycle']=[string](Prop $oldState 'pairing_lifecycle' '')
  $state['runtime_service']='SoknaRuntime'
  $state['print_service']='SoknaPrintWorker'
  $state['maintenance_service']='SoknaMaintenanceSupervisor'
  $state['component_actions']=@($script:Resolved|Where-Object{$_.Primary}|ForEach-Object{@{component_id=$_.Id;action=$_.Action;version=$(if($_.Action-eq'KEEP'){$_.CurrentVersion}else{$_.TargetVersion});sha256=(Sha $_.InstalledPath)}})
  $state['shutdown_proof']='per-mutated-component:service-status+process-exit+owned-process-exit'
  $state['external_infrastructure_mutated']=$false
  $state['business_data_mutated']=$false
  $state['transaction_id']=$Tx;WriteJson $statePath $state;Event 'transaction_commit_completed' 'completed';Finish 'completed' 0 'Windows Services component plan completed successfully.' $false $false;exit 0
}catch{$failedId=[string]$CurrentComponent;$failedStage=[string]$CurrentPhase;$msg=Safe $_.Exception.Message;Event 'component_action_failed' 'failed' @{error=$msg};$rb=Rollback;Finish 'failed' 2 $msg $rb $false $failedId $failedStage;Write-Error $msg;exit 2}
