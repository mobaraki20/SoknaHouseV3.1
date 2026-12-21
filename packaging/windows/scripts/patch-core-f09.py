"""Deterministic, scoped patch to the accepted 1.1.33 lifecycle core.
Preserve the accepted Print stop/rollback implementation and all component binaries.
"""
from pathlib import Path
import hashlib, sys
BASE='d6f8c0db60e1834f4d6ba1616e2cb4bd0e59d0938dbf459b78d1d59e547b6f8b'
def sha(data): return hashlib.sha256(data).hexdigest()
# Single source for both elevated first-install gates; the exact shipped
# wrapper otherwise rejects the custom root before the lifecycle core runs.
FIRST_RECOVERY_OLD=r"""    if(-not$shell.Equals($install,[StringComparison]::OrdinalIgnoreCase)-or-not$data.Equals((Join-Path ([Environment]::GetFolderPath('CommonApplicationData')) 'SOKNA'),[StringComparison]::OrdinalIgnoreCase)){return $false}"""
FIRST_RECOVERY_NEW=r"""    if(-not$shell.Equals($install,[StringComparison]::OrdinalIgnoreCase)-or$shell.Equals($data,[StringComparison]::OrdinalIgnoreCase)-or$shell.StartsWith($data+'\',[StringComparison]::OrdinalIgnoreCase)-or$data.StartsWith($shell+'\',[StringComparison]::OrdinalIgnoreCase)){return $false}
    $default=Join-Path ([Environment]::GetFolderPath('CommonApplicationData')) 'SOKNA'
    if(-not$data.Equals($default,[StringComparison]::OrdinalIgnoreCase)){
      $proof=$false;$expectedPrint=Join-Path $data 'print-worker'
      $hive=[Microsoft.Win32.RegistryKey]::OpenBaseKey([Microsoft.Win32.RegistryHive]::LocalMachine,[Microsoft.Win32.RegistryView]::Registry64)
      try{foreach($key in @('SOFTWARE\Sokna\Local\PrintWorker','SOFTWARE\Sokna\PrintAgent')){
        $k=$hive.OpenSubKey($key);if($null-eq$k){continue}
        try{$v=[string]$k.GetValue('DataRoot');if($v){if(-not[IO.Path]::GetFullPath($v).TrimEnd('\').Equals($expectedPrint,[StringComparison]::OrdinalIgnoreCase)){return $false};$proof=$true}}finally{$k.Dispose()}
      }}finally{$hive.Dispose()}
      if(-not$proof){return $false}
      foreach($rel in @('setup\windows-services-state.json','setup\maintenance-only-component-receipt-v1.json','runtime\runtime-config.json','print-worker\secret.dat','print-worker\config.json','setup\pairing-resume-v1\checkpoint.dpapi','Installer\disaster-v1\current.json')){if(Test-Path -LiteralPath (Join-Path $default $rel) -ErrorAction Stop){return $false}}
    }"""
WRAPPER_BASE='a6f42e75257bdeb2bd9146e96d1ed12bb2846a58ef35bf126773c43235980939'
def patch_wrapper(raw):
    if sha(raw)!=WRAPPER_BASE: raise ValueError('F09_EXACT_R6_WRAPPER_REQUIRED')
    s=raw.decode('utf-8-sig'); bom=raw.startswith(b'\xef\xbb\xbf')
    if s.count(FIRST_RECOVERY_OLD)!=1: raise ValueError('F09_WRAPPER_GUARD_ANCHOR')
    s=s.replace(FIRST_RECOVERY_OLD,FIRST_RECOVERY_NEW)
    return (b'\xef\xbb\xbf' if bom else b'')+s.encode('utf-8')
def patch(raw):
    if sha(raw)!=BASE: raise ValueError('F09_EXACT_R6_CORE_REQUIRED')
    s=raw.decode('utf-8-sig'); bom=raw.startswith(b'\xef\xbb\xbf')
    def rep(a,b):
        nonlocal s
        if s.count(a)!=1: raise ValueError('F09_CORE_ANCHOR '+a[:90])
        s=s.replace(a,b)
    rep(FIRST_RECOVERY_OLD,FIRST_RECOVERY_NEW)
    a="$statePath=Join-Path $DataRoot 'setup\\windows-services-state.json';$oldState=$null;if(Test-Path $statePath){try{$oldState=Get-Content $statePath -Raw|ConvertFrom-Json}catch{}};$paired=[bool](Prop $oldState 'paired' $false)"
    b=r'''$statePath=Join-Path $DataRoot 'setup\windows-services-state.json';$oldState=$null;$oldStateBytes=$null;$oldStateSha='';$stateCommitted=$false;$committedStateSha=''
function StateBytesSha([byte[]]$bytes){$h=[Security.Cryptography.SHA256]::Create();try{return ([BitConverter]::ToString($h.ComputeHash($bytes))).Replace('-','').ToLowerInvariant()}finally{$h.Dispose()}}
function WriteStateAtomically([string]$path,[byte[]]$bytes){
 $tmp=$path+'.'+[guid]::NewGuid().ToString('N')+'.tmp'
 try{
  $fs=[IO.FileStream]::new($tmp,[IO.FileMode]::CreateNew,[IO.FileAccess]::Write,[IO.FileShare]::None,4096,[IO.FileOptions]::WriteThrough)
  try{$fs.Write($bytes,0,$bytes.Length);$fs.Flush($true)}finally{$fs.Dispose()}
  if(Test-Path -LiteralPath $path -PathType Leaf){[IO.File]::Replace($tmp,$path,[System.Management.Automation.Language.NullString]::Value)}else{[IO.File]::Move($tmp,$path)}
 }finally{if(Test-Path -LiteralPath $tmp){Remove-Item -LiteralPath $tmp -Force -ErrorAction SilentlyContinue}}
}
function Assert-OldStateUnchanged {
 if($oldStateSha){if((Sha $statePath)-cne$oldStateSha){throw 'INSTALL_STATE_CHANGED_AFTER_ADMISSION'}}
 elseif(Test-Path -LiteralPath $statePath){throw 'INSTALL_STATE_CHANGED_AFTER_ADMISSION'}
}
$script:Resolved=@()
try{
if(Test-Path -LiteralPath $statePath){
 try{
  if(-not(Test-Path -LiteralPath $statePath -PathType Leaf)-or([IO.File]::GetAttributes($statePath)-band[IO.FileAttributes]::ReparsePoint)){throw 'state path'}
  $oldStateBytes=[IO.File]::ReadAllBytes($statePath);$oldStateSha=StateBytesSha $oldStateBytes
  $oldState=([Text.Encoding]::UTF8.GetString($oldStateBytes)).TrimStart([char]0xfeff)|ConvertFrom-Json -ErrorAction Stop
  if($null-eq$oldState-or$oldState-isnot[pscustomobject]-or([string](Prop $oldState 'format' ''))-notin@('sokna-windows-services-install-state-v1','sokna-windows-services-install-state-v2')-or([string](Prop $oldState 'package_owner' ''))-cne'windows-services-packaging'-or(Prop $oldState 'paired' $null)-isnot[bool]){throw 'state identity'}
  if(-not([IO.Path]::GetFullPath([string](Prop $oldState 'install_root' '')).TrimEnd('\').Equals($InstallRoot.TrimEnd('\'),[StringComparison]::OrdinalIgnoreCase))-or-not([IO.Path]::GetFullPath([string](Prop $oldState 'data_root' '')).TrimEnd('\').Equals($DataRoot.TrimEnd('\'),[StringComparison]::OrdinalIgnoreCase))){throw 'state roots'}
  $phase=[string](Prop $oldState 'pairing_phase' '')
  if([string](Prop $oldState 'pending_pairing_id' '')-or$phase-notin@('','confirmed')-or($phase-eq'confirmed'-and-not[bool]$oldState.paired)){throw 'state pending'}
 }catch{throw 'INSTALL_STATE_UNVERIFIED'}
}else{
 $installedWitness=$false
 foreach($name in @('SoknaRuntime','SoknaPrintWorker','SoknaMaintenanceSupervisor')){if(Test-Path -LiteralPath ('HKLM:\SYSTEM\CurrentControlSet\Services\'+$name)){$installedWitness=$true}}
 foreach($rel in @('Runtime','PrintAgent','Maintenance')){if(Test-Path -LiteralPath (Join-Path $InstallRoot $rel)){$installedWitness=$true}}
 foreach($rel in @('runtime\runtime-config.json','print-worker\secret.dat','print-worker\config.json','setup\pairing-resume-v1\checkpoint.dpapi','setup\maintenance-only-component-receipt-v1.json')){if(Test-Path -LiteralPath (Join-Path $DataRoot $rel)){$installedWitness=$true}}
 if($installedWitness){throw 'INSTALL_STATE_MISSING_WITH_EVIDENCE'}
}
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
}catch{
 $msg=Safe $_.Exception.Message;Event 'preflight_failed' 'failed' @{error=$msg};Finish 'failed' 2 $msg $false $false;Write-Error $msg;exit 2
}'''
    rep(a,b)
    # Newer components are preserved only under exact explicit compatibility pins;
    # Maintenance's coupled pair retains its existing independent receipt rule.
    a="if($cmp-gt0){if(Verified-IndependentMaintenancePair $m $ih){$action='KEEP';$reason='verified_independent_maintenance_newer'}else{$action='BLOCKED';$reason='installed_newer'}}"
    b="if($cmp-gt0){if(Verified-IndependentMaintenancePair $m $ih){$action='KEEP';$reason='verified_independent_maintenance_newer'}elseif($id-in@('runtime','print-agent','maintenance-recovery-console')-and$ih-match'^[a-f0-9]{64}$'-and@((Prop $m 'accepted_installed_sha256' @())|Where-Object{[string]$_-ceq$ih}).Count-gt0-and(-not$svcName-or(Registration-Matches $id ([string]$svc.ImagePath) $installed $DataRoot))){$action='KEEP';$reason='accepted_newer_fingerprint'}else{$action='BLOCKED';$reason='installed_newer'}}"
    rep(a,b)
    rep("-and$id-ne'maintenance-recovery-console'-and -not(Verified-IndependentMaintenancePair $m $ih)){$action='REPAIR';$reason='explicit_repair'}", "-and$id-ne'maintenance-recovery-console'-and$reason-ne'accepted_newer_fingerprint'-and -not(Verified-IndependentMaintenancePair $m $ih)){$action='REPAIR';$reason='explicit_repair'}")
    # Custom Maintenance data is a real supported CLI contract; default command
    # remains unchanged. The rollback must retain the exact prior ImagePath.
    a=r"""function Simple-Cmd([string]$exe){Quote $exe}
function Registration-Matches([string]$id,[string]$image,[string]$installed,[string]$dataRoot){
  if([string]::IsNullOrWhiteSpace($image)){return $false}
  $normalized=$image.Trim()
  if($normalized.IndexOf($installed,[StringComparison]::OrdinalIgnoreCase)-lt0){return $false}
  if($id-eq'runtime'){
    $cfg=Join-Path $dataRoot 'runtime\runtime-config.json'
    return $normalized.IndexOf('--config',[StringComparison]::OrdinalIgnoreCase)-ge0-and$normalized.IndexOf($cfg,[StringComparison]::OrdinalIgnoreCase)-ge0
  }
  return $true
}"""
    b=r"""function Simple-Cmd([string]$exe){Quote $exe}
function Maintenance-Cmd([string]$exe,[string]$dataRoot){
 $default=Join-Path ([Environment]::GetFolderPath('CommonApplicationData')) 'SOKNA'
 if([IO.Path]::GetFullPath($dataRoot).TrimEnd('\').Equals($default.TrimEnd('\'),[StringComparison]::OrdinalIgnoreCase)){return (Simple-Cmd $exe)}
 return ((Simple-Cmd $exe)+' --data-root '+(Quote (Join-Path $dataRoot 'Maintenance')))
}
function Registration-Matches([string]$id,[string]$image,[string]$installed,[string]$dataRoot){
 try{
  if($image-notmatch '^\s*(?:"(?<exe>[^"]+\.exe)"|(?<exe>[^\s"]+\.exe))(?<args>\s.*|$)'){return $false}
  $exe=[Environment]::ExpandEnvironmentVariables([string]$Matches.exe);$arguments=([string]$Matches.args).Trim()
  if(-not([IO.Path]::GetFullPath($exe).Equals([IO.Path]::GetFullPath($installed),[StringComparison]::OrdinalIgnoreCase))){return $false}
  if($id-eq'print-agent'){return ($arguments.Length-eq0)}
  if($id-eq'Runtime'){$flag='--config';$expected=Join-Path $dataRoot 'runtime\runtime-config.json'}
  elseif($id-eq'maintenance'){
   $default=Join-Path ([Environment]::GetFolderPath('CommonApplicationData')) 'SOKNA'
   if($arguments.Length-eq0){return ([IO.Path]::GetFullPath($dataRoot).TrimEnd('\').Equals($default.TrimEnd('\'),[StringComparison]::OrdinalIgnoreCase))}
   $flag='--data-root';$expected=Join-Path $dataRoot 'Maintenance'
  }else{return $false}
  if($arguments-notmatch ('^'+$flag+'\s+(?:"(?<path>[^"]+)"|(?<path>[^\s"]+))$')){return $false}
  return ([IO.Path]::GetFullPath([Environment]::ExpandEnvironmentVariables([string]$Matches.path)).TrimEnd('\').Equals([IO.Path]::GetFullPath($expected).TrimEnd('\'),[StringComparison]::OrdinalIgnoreCase))
 }catch{return $false}
}"""
    rep(a,b)
    rep("WasRunning=$(if($svc){[bool]$svc.WasRunning}else{$false});PrintFence=", "WasRunning=$(if($svc){[bool]$svc.WasRunning}else{$false});ServiceImage=$(if($svc){[string]$svc.ImagePath}else{''});PrintFence=")
    rep("'runtime'{Create-Svc 'SoknaRuntime' (Runtime-Cmd $runtimeExe $runtimeCfg)", "'runtime'{Create-Svc 'SoknaRuntime' $s.ServiceImage")
    rep("'maintenance'{Create-Svc 'SoknaMaintenanceSupervisor' (Simple-Cmd $maintExe)", "'maintenance'{Create-Svc 'SoknaMaintenanceSupervisor' $s.ServiceImage")
    rep("Create-Svc 'SoknaMaintenanceSupervisor' (Simple-Cmd $maintExe) 'SOKNA Maintenance Supervisor' $true;$script:CurrentPhase", "Create-Svc 'SoknaMaintenanceSupervisor' (Maintenance-Cmd $maintExe $DataRoot) 'SOKNA Maintenance Supervisor' $true;$script:CurrentPhase")
    # Preserve all existing stable pairing/identity attributes; the new lifecycle
    # commit overlays only its own known fields. Never guess a missing marker.
    rep("$state=[ordered]@{format='sokna-windows-services-install-state-v2';package_owner='windows-services-packaging';package_version=", "$state=[ordered]@{};if($null-ne$oldState){foreach($p in $oldState.PSObject.Properties){$state[$p.Name]=$p.Value}};$newFields=[ordered]@{format='sokna-windows-services-install-state-v2';package_owner='windows-services-packaging';package_version=")
    rep("transaction_id=$Tx};WriteJson $statePath $state;Event 'transaction_commit_completed' 'completed';", "transaction_id=$Tx};foreach($k in $newFields.Keys){$state[$k]=$newFields[$k]};Assert-OldStateUnchanged;$encoding=[Text.UTF8Encoding]::new($true);$commitBytes=[byte[]]($encoding.GetPreamble()+$encoding.GetBytes(($state|ConvertTo-Json -Depth 12)));$committedStateSha=StateBytesSha $commitBytes;WriteStateAtomically $statePath $commitBytes;$stateCommitted=$true;Event 'transaction_commit_completed' 'completed';")
    rep("$rb=Rollback;if($firstRecoveryProvision", "$rb=Rollback;if($stateCommitted){try{if((Sha $statePath)-cne$committedStateSha){throw 'INSTALL_STATE_CHANGED_AFTER_COMMIT'};if($null-ne$oldStateBytes){WriteStateAtomically $statePath $oldStateBytes}else{Remove-Item -LiteralPath $statePath -Force -ErrorAction Stop};Event 'install_state_rollback' 'completed'}catch{$rb=$false;Event 'install_state_rollback' 'failed' @{error=(Safe $_.Exception.Message)}}};if($firstRecoveryProvision")
    return (b'\xef\xbb\xbf' if bom else b'')+s.encode('utf-8')
if __name__=='__main__':
    if len(sys.argv)==3 and sys.argv[1]=='--wrapper':
        path=Path(sys.argv[2]); result=patch_wrapper(path.read_bytes()); label='F09_WRAPPER_SHA256='
    elif len(sys.argv)==2:
        path=Path(sys.argv[1]); result=patch(path.read_bytes()); label='F09_CORE_SHA256='
    else: raise ValueError('F09_PATCH_ARGUMENTS')
    path.write_bytes(result); print(label+sha(result))
