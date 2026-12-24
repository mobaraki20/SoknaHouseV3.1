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
# F09 durable evidence extends the already accepted deterministic patch.
# This stage does not implement unattended rollback or infer identity from logs.
DURABLE_IO = r'''function DurablePath([string]$path){
 for($p=[IO.Path]::GetFullPath($path);$p;$p=[IO.Path]::GetDirectoryName($p)){
  try{if([IO.File]::GetAttributes($p)-band[IO.FileAttributes]::ReparsePoint){throw 'LIFECYCLE_EVIDENCE_REPARSE'}}catch [IO.FileNotFoundException]{}catch [IO.DirectoryNotFoundException]{}
 }
}
function DurableBytes([string]$path,[byte[]]$bytes,[bool]$replace=$false){
 DurablePath $path
 $exists=[IO.File]::Exists($path)
 if($exists-and-not$replace){throw 'LIFECYCLE_EVIDENCE_ALREADY_EXISTS'}
 $tmp=$path+'.'+[guid]::NewGuid().ToString('N')+'.tmp'
 try{
  $fs=[IO.FileStream]::new($tmp,[IO.FileMode]::CreateNew,[IO.FileAccess]::Write,[IO.FileShare]::None,4096,[IO.FileOptions]::WriteThrough)
  try{$fs.Write($bytes,0,$bytes.Length);$fs.Flush($true)}finally{$fs.Dispose()}
  DurablePath $path
  if($exists){[IO.File]::Replace($tmp,$path,[System.Management.Automation.Language.NullString]::Value)}else{[IO.File]::Move($tmp,$path)}
 }finally{if([IO.File]::Exists($tmp)){[IO.File]::Delete($tmp)}}
}
function DurableJson([string]$path,$value,[bool]$replace=$false){
 $bytes=[Text.UTF8Encoding]::new($false).GetBytes(($value|ConvertTo-Json -Depth 20))
 DurableBytes $path $bytes $replace
}
function DurableSha([string]$path){
 DurablePath $path
 $stream=[IO.File]::OpenRead($path);$hash=[Security.Cryptography.SHA256]::Create()
 try{return ([BitConverter]::ToString($hash.ComputeHash($stream))).Replace('-','').ToLowerInvariant()}
 finally{$hash.Dispose();$stream.Dispose()}
}
'''
DURABLE_TREE = r'''function DurableTree([string]$root,[bool]$flush=$false){
 DurablePath $root
 if(-not[IO.Directory]::Exists($root)){
  if([IO.File]::Exists($root)){throw 'LIFECYCLE_SNAPSHOT_ROOT_NOT_DIRECTORY'}
  return [ordered]@{exists=$false;rows=@()}
 }
 $base=[IO.Path]::GetFullPath($root).TrimEnd('\')+'\'
 $stack=[Collections.Generic.Stack[string]]::new();$stack.Push($root)
 $rows=[Collections.Generic.List[object]]::new()
 while($stack.Count){
  $dir=$stack.Pop()
  foreach($p in [IO.Directory]::EnumerateFileSystemEntries($dir)){
   $attr=[IO.File]::GetAttributes($p)
   if($attr-band[IO.FileAttributes]::ReparsePoint){throw 'LIFECYCLE_SNAPSHOT_REPARSE'}
   $rel=$p.Substring($base.Length).Replace('\','/')
   if($attr-band[IO.FileAttributes]::Directory){$rows.Add([ordered]@{path=$rel;kind='directory'});$stack.Push($p);continue}
   if($flush){$fs=[IO.File]::Open($p,[IO.FileMode]::Open,[IO.FileAccess]::ReadWrite,[IO.FileShare]::Read);try{$fs.Flush($true)}finally{$fs.Dispose()}}
   $rows.Add([ordered]@{path=$rel;kind='file';size=([IO.FileInfo]::new($p)).Length;sha256=(DurableSha $p)})
  }
 }
 return [ordered]@{exists=$true;rows=@($rows.ToArray()|Sort-Object {$_.path})}
}
function SaveDurableSnapshot([string]$id,$source){
 $s=$Snapshots[$id]
 $actual=DurableTree $s.Backup $true
 $before=$source|ConvertTo-Json -Compress -Depth 8
 if(($actual|ConvertTo-Json -Compress -Depth 8)-cne$before-or((DurableTree $s.Root)|ConvertTo-Json -Compress -Depth 8)-cne$before){throw 'LIFECYCLE_SNAPSHOT_DURABILITY_MISMATCH'}
 $registration=$null
 if($s.WasInstalled){
  $reg=Get-ItemProperty -LiteralPath ('HKLM:\SYSTEM\CurrentControlSet\Services\'+$s.Service) -ErrorAction Stop
  $registration=[ordered]@{image_path=$s.ServiceImage;start=[int]$reg.Start;delayed=(Prop $reg 'DelayedAutoStart' $null);account=[string](Prop $reg 'ObjectName' '')}
 }
 $record=[ordered]@{format='sokna-windows-component-snapshot-v1';transaction_id=$Tx;correlation_id=$Corr;sequence=$Applied.Count;component_id=$id;root=$s.Root;backup=$s.Backup;before_tree_sha256=$s.BeforeHash;existed=$s.Existed;service=$s.Service;was_installed=$s.WasInstalled;was_running=$s.WasRunning;registration=$registration;print_fence=$s.PrintFence;tree=$actual}
 DurableJson (Join-Path $Backup ($id+'.snapshot.json')) $record
}
'''

def durable_extension(raw, wrapper=False):
    expected = '3db41c752a7e3167e643233d5d45ea443cce274f8ffce4abeeb7e6d928d6aa2b' if wrapper else '2e6ba88e8325f6e064c725ea05830ca2fe61b75c4e5ef958349cbe78c7a91095'
    if sha(raw) != expected:
        raise ValueError('F09_DURABLE_BASE_PIN')
    return durable_text(raw, wrapper)

def durable_text(raw, wrapper=False):
    s=raw.decode('utf-8-sig'); bom=raw.startswith(b'\xef\xbb\xbf')
    def rep(a,b):
        nonlocal s
        if s.count(a)!=1: raise ValueError('F09_DURABLE_ANCHOR '+a[:100])
        s=s.replace(a,b)
    if wrapper:
        a="function Write-Json([string]$path,$value){$value|ConvertTo-Json -Depth 14|Set-Content -LiteralPath $path -Encoding UTF8}"
        rep(a,DURABLE_IO+"function Write-Json([string]$path,$value){DurableJson $path $value $true}")
        a="try{$LegacySnapshot=Get-LegacySnapshot;Quiesce-Legacy $LegacySnapshot}"
        b="try{$LegacySnapshot=Get-LegacySnapshot;DurableJson (Join-Path $TxDir 'wrapper-intent.json') ([ordered]@{format='sokna-windows-wrapper-intent-v1';transaction_id=$Tx;correlation_id=$Corr;plan_sha256=(DurableSha $PlanFile);core_sha256=(DurableSha $core);legacy_snapshot=$LegacySnapshot});Quiesce-Legacy $LegacySnapshot}"
        rep(a,b)
        rep('  if([int]$coreProcess.ExitCode-ne0){Restore-Legacy $LegacySnapshot;exit [int]$coreProcess.ExitCode}',"  DurableJson (Join-Path $TxDir 'wrapper-core-exited.json') ([ordered]@{format='sokna-windows-core-exit-v1';transaction_id=$Tx;exit_code=[int]$coreProcess.ExitCode})\n  if([int]$coreProcess.ExitCode-ne0){Restore-Legacy $LegacySnapshot;exit [int]$coreProcess.ExitCode}")
        rep('  Retire-Legacy $LegacySnapshot\n',"  DurableJson (Join-Path $TxDir 'legacy-retirement-intent.json') ([ordered]@{format='sokna-windows-legacy-retirement-v1';transaction_id=$Tx;legacy_present=($null-ne$LegacySnapshot)})\n  Retire-Legacy $LegacySnapshot\n  DurableJson (Join-Path $TxDir 'legacy-retirement-completed.json') ([ordered]@{format='sokna-windows-legacy-retirement-v1';transaction_id=$Tx;legacy_present=($null-ne$LegacySnapshot);completed=$true})\n")
        # The PowerShell automatic $PID variable is read-only (case insensitive).
        start=s.index('function Wait-PidExit('); end=s.index('function Quiesce-Legacy(',start)
        wait=s[start:end]
        if wait.count('$pid')!=6: raise ValueError('F09_DURABLE_LEGACY_PID_ANCHOR')
        s=s[:start]+wait.replace('$pid','$processId')+s[end:]
        # A committed core may already have enabled the replacement worker.
        # Never restart the old worker merely because post-commit recording failed.
        rep("  try{Restore-Legacy $LegacySnapshot}catch{Add-Event 'legacy_print_rollback_failed'", "  try{if($null-eq$coreProcess-or[int]$coreProcess.ExitCode-ne0){Restore-Legacy $LegacySnapshot}}catch{Add-Event 'legacy_print_rollback_failed'")
    else:
        a='function WriteJson([string]$p,$o){$o|ConvertTo-Json -Depth 12|Set-Content $p -Encoding UTF8}'
        rep(a,DURABLE_IO+"function WriteJson([string]$p,$o){DurableJson $p $o $true}")
        rep('function SaveSnap([string]$id,[string]$root,[string]$svcName){$dst=',DURABLE_TREE+'function SaveSnap([string]$id,[string]$root,[string]$svcName){$tree=DurableTree $root;$dst=')
        # Insert at the end of the exact existing snapshot function (one line).
        lines=s.splitlines(keepends=True); hits=[i for i,l in enumerate(lines) if l.startswith('function SaveSnap(')]
        if len(hits)!=1 or not lines[hits[0]].rstrip('\r\n').endswith('}}'): raise ValueError('F09_DURABLE_SNAPSHOT_END')
        i=hits[0]; line=lines[i]; body=line.rstrip('\r\n'); lines[i]=body[:-1]+';SaveDurableSnapshot $id $tree}'+line[len(body):]; s=''.join(lines)
        a="try{\n if([string]$plan.mode-eq'uninstall')"
        b="""try{
 # Preserve exact previous identity bytes and intent before any component mutation.
 Assert-OldStateUnchanged
 if($null-ne$oldStateBytes){DurableBytes (Join-Path $Backup 'windows-services-state.before.json') $oldStateBytes}
 DurableJson (Join-Path $TxDir 'core-intent.json') ([ordered]@{format='sokna-windows-core-intent-v1';transaction_id=$Tx;correlation_id=$Corr;install_root=$InstallRoot;data_root=$DataRoot;plan_sha256=(DurableSha $PlanFile);old_state_exists=($null-ne$oldStateBytes);old_state_sha256=$oldStateSha;mode=[string]$plan.mode;first_recovery_provision=$firstRecoveryProvision})
 if([string]$plan.mode-eq'uninstall')"""
        rep(a,b)
        a="$stage=$dst+'.__incoming.'+[guid]::NewGuid().ToString('N');$backup=$dst+'.__old.'+[guid]::NewGuid().ToString('N');Copy-Item $src $stage"
        b="$stage=$dst+'.__incoming.'+[guid]::NewGuid().ToString('N');$backup=$dst+'.__old.'+[guid]::NewGuid().ToString('N');DurableJson (Join-Path $TxDir 'maintenance-copy-intent.json') ([ordered]@{format='sokna-windows-tree-copy-v1';transaction_id=$Tx;target=$dst;stage=$stage;old_tree=$backup;source_tree=(DurableTree $src)});Copy-Item $src $stage"
        rep(a,b)
        # The initial independent Recovery directory uses a separate atomic move.
        a="   New-Item -ItemType Directory -Path $maintRoot -ErrorAction Stop|Out-Null\r\n   $stage=Join-Path $maintRoot ('Recovery.__initial.'+[guid]::NewGuid().ToString('N'))"
        b="   $stage=Join-Path $maintRoot ('Recovery.__initial.'+[guid]::NewGuid().ToString('N'))\r\n   DurableJson (Join-Path $TxDir 'recovery-initial-intent.json') ([ordered]@{format='sokna-windows-tree-copy-v1';transaction_id=$Tx;target=$maintRecovery;stage=$stage;source_tree=(DurableTree $src)})\r\n   New-Item -ItemType Directory -Path $maintRoot -ErrorAction Stop|Out-Null"
        rep(a,b)
        a='WriteStateAtomically $statePath $commitBytes;$stateCommitted=$true;'
        b="DurableBytes (Join-Path $Backup 'windows-services-state.target.json') $commitBytes;DurableJson (Join-Path $TxDir 'state-commit-intent.json') ([ordered]@{format='sokna-windows-state-commit-intent-v1';transaction_id=$Tx;correlation_id=$Corr;before_sha256=$oldStateSha;target_sha256=$committedStateSha});"+a
        rep(a,b)
    return (b'\xef\xbb\xbf' if bom else b'')+s.encode('utf-8')

def initial_cut_extension(raw):
    if sha(raw) != '105c8a93567ab830ca2a04d0a1d293fcaea7c320dabf10b2414f984414776469':
        raise ValueError('F09_INITIAL_CUT_BASE_PIN')
    s=raw.decode('utf-8-sig'); bom=raw.startswith(b'\xef\xbb\xbf')
    def rep(a,b):
        nonlocal s
        if s.count(a)!=1: raise ValueError('F09_INITIAL_CUT_ANCHOR '+a[:100])
        s=s.replace(a,b)
    rep('param([Parameter(Mandatory=$true)][string]$PlanFile)', 'param([Parameter(Mandatory=$true)][string]$PlanFile,[string]$RecoveryRequest="",[string]$RecoveryRequestSha="")')
    rep("$Backup=Join-Path $TxDir 'rollback';New-Item -ItemType Directory -Path $Backup -Force|Out-Null", "$Backup=Join-Path $TxDir 'rollback';if($RecoveryRequest){DurablePath $Backup;if(-not[IO.Directory]::Exists($Backup)){throw 'INITIAL_CUT_BACKUP_MISSING'}}else{New-Item -ItemType Directory -Path $Backup -Force|Out-Null}")
    # Move the existing function definitions, not their implementations.
    a=s.index('function DurableTree('); b=s.index('function ApplyRuntime(',a)
    block=s[a:b]; s=s[:a]+s[b:]
    fragment=Path(__file__).with_name('initial-cut-recovery-fragment.ps1').read_bytes().decode('utf-8').replace('\r\n','\n')
    anchor="$manifest=Get-Content (Join-Path $ShellRoot 'windows-services-component-manifest-v2.json') -Raw|ConvertFrom-Json"
    rep(anchor,block+fragment+anchor)
    return (b'\xef\xbb\xbf' if bom else b'')+s.encode('utf-8')

# Input/output exactly checked outside this transformation.
HELPER=r'''# Keep prior SCM startup policy independent from the prior Running state.
function Read-OwnedStartup($snapshot){
 $name=[string]$snapshot.Service
 $live=Service-Info $name
 if(-not$live.Installed-or[string]$live.ImagePath-cne[string]$snapshot.ServiceImage){throw 'ROLLBACK_STARTUP_REGISTRATION_UNVERIFIED'}
 $reg=Get-ItemProperty -LiteralPath ('HKLM:\SYSTEM\CurrentControlSet\Services\'+$name) -ErrorAction Stop
 $start=[int]$reg.Start;$delay=Prop $reg 'DelayedAutoStart' $null;$account=[string](Prop $reg 'ObjectName' '')
 if($start-notin@(2,3,4)-or($null-ne$delay-and[int]$delay-notin@(0,1))-or$account-ine'LocalSystem'){throw 'ROLLBACK_STARTUP_POLICY_UNSUPPORTED'}
 if($live.State-notin@('Running','Stopped')-or[bool]$live.WasRunning-ne[bool]$snapshot.WasRunning){throw 'ROLLBACK_STARTUP_STATE_CHANGED'}
 return [ordered]@{image_path=$snapshot.ServiceImage;start=$start;delayed=$delay;account=$account}
}
function Restore-OwnedStartup($snapshot){
 $prior=$snapshot.Registration;$name=[string]$snapshot.Service
 if($null-eq$prior-or[int]$prior.start-notin@(2,3,4)-or($null-ne$prior.delayed-and[int]$prior.delayed-notin@(0,1))-or[string]$prior.account-ine'LocalSystem'-or[string]$prior.image_path-cne[string]$snapshot.ServiceImage){throw 'ROLLBACK_STARTUP_WITNESS_INVALID'}
 $live=Service-Info $name
 $key='HKLM:\SYSTEM\CurrentControlSet\Services\'+$name
 $reg=Get-ItemProperty -LiteralPath $key -ErrorAction Stop
 if(-not$live.Installed-or[string]$live.ImagePath-cne[string]$prior.image_path-or[string](Prop $reg 'ObjectName' '')-ine'LocalSystem'){throw 'ROLLBACK_STARTUP_REGISTRATION_CHANGED'}
 $svc=Get-Service -Name $name -ErrorAction Stop
 try{
  if($snapshot.WasRunning){
   if($svc.Status-eq'StopPending'){$svc.WaitForStatus('Stopped',[TimeSpan]::FromSeconds(30))}
   if($svc.Status-eq'StartPending'){$svc.WaitForStatus('Running',[TimeSpan]::FromSeconds(25))}
   if($svc.Status-eq'Stopped'){Set-Service -Name $name -StartupType Manual -ErrorAction Stop;Start-Svc $name}
  }elseif($svc.Status-ne'Stopped'){Stop-Svc $name $snapshot.Root}
 }finally{$svc.Dispose()}
 $mode=switch([int]$prior.start){2{'Automatic'};3{'Manual'};4{'Disabled'}}
 Set-Service -Name $name -StartupType $mode -ErrorAction Stop
 if($null-ne$prior.delayed){Set-ItemProperty -LiteralPath $key -Name DelayedAutoStart -Type DWord -Value ([int]$prior.delayed) -ErrorAction Stop}
 elseif((Get-ItemProperty -LiteralPath $key).PSObject.Properties.Name-contains'DelayedAutoStart'){Remove-ItemProperty -LiteralPath $key -Name DelayedAutoStart -ErrorAction Stop}
 $after=Read-OwnedStartup $snapshot
 if([int]$after.start-ne[int]$prior.start-or$after.delayed-ne$prior.delayed-or[string]$after.image_path-cne[string]$prior.image_path-or[string]$after.account-ine[string]$prior.account){throw 'ROLLBACK_STARTUP_POLICY_READBACK_FAILED'}
}
'''
def retained_startup_extension(raw):
    if sha(raw)!='ead0d0ee4c30f0edf7ad1e78405a8aa8677f1b786c2277120a4f2ed02d06e46a': raise ValueError('F09_RETAINED_STARTUP_BASE_PIN')
    s=raw.decode('utf-8-sig');bom=raw.startswith(b'\xef\xbb\xbf')
    def rep(a,b):
        nonlocal s
        if s.count(a)!=1: raise ValueError('F09_RETAINED_STARTUP_ANCHOR '+a[:90])
        s=s.replace(a,b)
    rep('function SaveDurableSnapshot([string]$id,$source){',HELPER+'function SaveDurableSnapshot([string]$id,$source){')
    rep("  $reg=Get-ItemProperty -LiteralPath ('HKLM:\\SYSTEM\\CurrentControlSet\\Services\\'+$s.Service) -ErrorAction Stop\n  $registration=[ordered]@{image_path=$s.ServiceImage;start=[int]$reg.Start;delayed=(Prop $reg 'DelayedAutoStart' $null);account=[string](Prop $reg 'ObjectName' '')}","  $registration=Read-OwnedStartup $s\n  if($id-eq'print-agent'-and($null-eq$s.PrintFence-or[int]$registration.start-ne[int]$s.PrintFence.Start-or$registration.delayed-ne$s.PrintFence.Delayed-or[string]$registration.image_path-cne[string]$s.PrintFence.ImagePath)){throw 'ROLLBACK_PRINT_STARTUP_SNAPSHOT_CHANGED'}")
    rep(' $record=[ordered]@{format=\'sokna-windows-component-snapshot-v1\';'," $s|Add-Member -NotePropertyName Registration -NotePropertyValue $registration -Force\n $record=[ordered]@{format='sokna-windows-component-snapshot-v1';")
    rep("'runtime'{Create-Svc 'SoknaRuntime' $s.ServiceImage 'SOKNA Runtime' $s.WasRunning;if($s.WasRunning){Start-Svc 'SoknaRuntime'}}", "'runtime'{Create-Svc 'SoknaRuntime' $s.ServiceImage 'SOKNA Runtime' $false;Restore-OwnedStartup $s}")
    rep("'maintenance'{Create-Svc 'SoknaMaintenanceSupervisor' $s.ServiceImage 'SOKNA Maintenance Supervisor' $true;if($s.WasRunning){Start-Svc 'SoknaMaintenanceSupervisor'}}", "'maintenance'{Create-Svc 'SoknaMaintenanceSupervisor' $s.ServiceImage 'SOKNA Maintenance Supervisor' $false;Restore-OwnedStartup $s}")
    return (b'\xef\xbb\xbf' if bom else b'')+s.encode('utf-8')

def retained_runtime_extension(raw,fragment):
    if hashlib.sha256(raw).hexdigest()!='5acf3ecaa837030bc1d059dc0b063ae1250e03724bae84ca373bad9ebd917f40': raise ValueError('F09_RETAINED_RUNTIME_BASE_PIN')
    s=raw.decode('utf-8-sig');bom=raw.startswith(b'\xef\xbb\xbf')
    def rep(a,b):
        nonlocal s
        if s.count(a)!=1: raise ValueError('F09_RETAINED_RUNTIME_ANCHOR '+a[:90])
        s=s.replace(a,b)
    rep('function Restore([string]$id){if(-not$Snapshots.ContainsKey($id)){return};$s=$Snapshots[$id];',fragment+'function Restore([string]$id){if(-not$Snapshots.ContainsKey($id)){return};$s=$Snapshots[$id];if($id-eq\'runtime\'-and(Prop $s \'RuntimeCut\' \'\')-and-not(Test-Path -LiteralPath (Join-Path $TxDir \'runtime-registration-intent.json\'))){Restore-RetainedRuntime $s ([IO.File]::ReadAllText($s.RuntimeCut)|ConvertFrom-Json);return};')
    rep('if($RecoveryRequest){Recover-InterruptedInitialInstall;exit 0}',"if($RecoveryRequest){$requestKind=[IO.File]::ReadAllText((Full $RecoveryRequest 'RecoveryRequest'))|ConvertFrom-Json;if((Prop $requestKind 'retained_runtime' $false)-eq$true){Recover-InterruptedRetainedRuntime}else{Recover-InterruptedInitialInstall};exit 0}")
    rep("SaveSnap 'runtime' $runtimeRoot 'SoknaRuntime';$Applied.Add('runtime');", "SaveSnap 'runtime' $runtimeRoot 'SoknaRuntime';$Applied.Add('runtime');Save-RetainedRuntimeCut $r;")
    rep('Copy-Item $r.TargetPath $runtimeExe -Force;',"if(Prop $Snapshots['runtime'] 'RuntimeCut' ''){Copy-RetainedRuntimeTarget $Snapshots['runtime'] $r}else{Copy-Item $r.TargetPath $runtimeExe -Force};")
    return (b'\xef\xbb\xbf' if bom else b'')+s.encode('utf-8')

def retained_print_extension(raw,fragment):
    if hashlib.sha256(raw).hexdigest()!='72fbeda1b5734e082b6fb637ae01f88b66ab12b2519bb91182e507803ef43b1e':raise ValueError('F09_RETAINED_PRINT_BASE_PIN')
    s=raw.decode('utf-8-sig');bom=raw.startswith(b'\xef\xbb\xbf')
    def rep(a,b):
        nonlocal s
        if s.count(a)!=1:raise ValueError('F09_RETAINED_PRINT_ANCHOR '+a[:120])
        s=s.replace(a,b)
    rep('function Copy-PrintTreeInPlace([string]$src,[string]$dst){','function Copy-PrintTreeInPlace([string]$src,[string]$dst,[bool]$durableCut=$false){')
    rep("  $probe=Join-Path $dst ('.sokna-write-probe-'+[guid]::NewGuid().ToString('N'))","  $probe=Join-Path $dst ('.sokna-write-probe-'+$(if($durableCut){$Tx}else{[guid]::NewGuid().ToString('N')}))\n  if(Test-Path -LiteralPath $probe){throw 'PRINT_AGENT_PROBE_EXISTS'}")
    rep('    Copy-Item -LiteralPath $file.FullName -Destination $dest -Force -ErrorAction Stop','    if($durableCut){RuntimeCutReplace $file.FullName $dest ($dest+\'.__sokna-\'+$Tx) (Sha $file.FullName) $true}else{Copy-Item -LiteralPath $file.FullName -Destination $dest -Force -ErrorAction Stop}')
    rep('function RuntimeCutReplace([string]$source,[string]$file,[string]$stage,[string]$expected){','function RuntimeCutReplace([string]$source,[string]$file,[string]$stage,[string]$expected,[bool]$allowNew=$false){')
    rep(" if(Test-Path -LiteralPath $stage){throw 'RETAINED_RUNTIME_STAGE_EXISTS'}\n if((DurableSha $source)"," if(Test-Path -LiteralPath $stage){throw 'RETAINED_RUNTIME_STAGE_EXISTS'}\n $existed=[IO.File]::Exists($file);if(-not$existed-and-not$allowNew){throw 'RETAINED_RUNTIME_DESTINATION_MISSING'}\n if((DurableSha $source)")
    rep(' [IO.File]::Replace($stage,$file,[System.Management.Automation.Language.NullString]::Value)'," if($existed){[IO.File]::Replace($stage,$file,[System.Management.Automation.Language.NullString]::Value)}else{[IO.File]::Move($stage,$file)}")
    anchor='function Restore([string]$id){if(-not$Snapshots.ContainsKey($id)){return};$s=$Snapshots[$id];'
    rep(anchor,fragment+anchor+"if($id-eq'print-agent'-and(Prop $s 'PrintCut' '')-and-not(Test-Path -LiteralPath (Join-Path $TxDir 'print-registration-intent.json'))){Restore-RetainedPrint $s ([IO.File]::ReadAllText($s.PrintCut)|ConvertFrom-Json);return};")
    rep("SaveSnap 'print-agent' $printRoot 'SoknaPrintWorker';$Applied.Add('print-agent');", "SaveSnap 'print-agent' $printRoot 'SoknaPrintWorker';$Applied.Add('print-agent');Save-RetainedPrintCut $r;")
    rep('Copy-PrintTreeInPlace $source $printRoot;if((Sha $printExe)',"Copy-PrintTreeInPlace $source $printRoot ([bool](Prop $Snapshots['print-agent'] 'PrintCut' ''));if((Sha $printExe)")
    rep("Delete-Svc 'SoknaPrintWorker' $printRoot;Create-Svc 'SoknaPrintWorker' (Simple-Cmd $printExe) 'SOKNA Print Worker' $true;$script:CurrentPhase='Health verification';", "if(Prop $Snapshots['print-agent'] 'PrintCut' ''){Activate-RetainedPrint $Snapshots['print-agent']}else{Delete-Svc 'SoknaPrintWorker' $printRoot;Create-Svc 'SoknaPrintWorker' (Simple-Cmd $printExe) 'SOKNA Print Worker' $true};$script:CurrentPhase='Health verification';")
    rep("-or$r.retained_runtime-isnot[bool]-or-not$r.retained_runtime-or[string]$r.transaction_id", "-or((Prop $r 'retained_runtime' $false)-isnot[bool])-or((Prop $r 'retained_print' $false)-isnot[bool])-or([bool](Prop $r 'retained_runtime' $false)-eq[bool](Prop $r 'retained_print' $false))-or[string]$r.transaction_id")
    rep(" Assert-RetainedRuntimeBoundary\n $intentPath=Join-Path $TxDir 'retained-runtime-cut-intent.json'", " if((Prop $r 'retained_print' $false)-eq$true){Recover-RetainedPrintFromRequest $r $core $wrap $prior;return}\n Assert-RetainedRuntimeBoundary\n $intentPath=Join-Path $TxDir 'retained-runtime-cut-intent.json'")
    rep("if((Prop $requestKind 'retained_runtime' $false)-eq$true){Recover-InterruptedRetainedRuntime}", "if((Prop $requestKind 'retained_runtime' $false)-eq$true-or(Prop $requestKind 'retained_print' $false)-eq$true){Recover-InterruptedRetainedRuntime}")
    return (b'\xef\xbb\xbf' if bom else b'')+s.encode('utf-8')
def retained_maintenance_extension(raw,fragment):
    if hashlib.sha256(raw).hexdigest()!='6497fc17defe9478f8a6929650caa133d3f89082f050c4dc9aa936c2d64a926e':
        raise ValueError('F09_RETAINED_MAINTENANCE_BASE_PIN')
    s=raw.decode('utf-8-sig');bom=raw.startswith(b'\xef\xbb\xbf')
    def rep(a,b):
        nonlocal s
        if s.count(a)!=1: raise ValueError('F09_RETAINED_MAINTENANCE_ANCHOR '+a[:120]+' '+str(s.count(a)))
        s=s.replace(a,b)
    anchor='function Restore([string]$id){if(-not$Snapshots.ContainsKey($id)){return};$s=$Snapshots[$id];'
    rep(anchor,fragment.rstrip('\n')+'\n'+anchor)
    rep("-or([bool](Prop $r 'retained_runtime' $false)-eq[bool](Prop $r 'retained_print' $false))", "-or((Prop $r 'retained_maintenance' $false)-isnot[bool])-or(@(@((Prop $r 'retained_runtime' $false),(Prop $r 'retained_print' $false),(Prop $r 'retained_maintenance' $false))|Where-Object{$_-eq$true}).Count-ne1)")
    anchor=" if((Prop $r 'retained_print' $false)-eq$true){Recover-RetainedPrintFromRequest $r $core $wrap $prior;return}"
    rep(anchor," if((Prop $r 'retained_maintenance' $false)-eq$true){Recover-RetainedMaintenanceFromRequest $r $core $wrap $prior;return}\n"+anchor)
    rep("if((Prop $requestKind 'retained_runtime' $false)-eq$true-or(Prop $requestKind 'retained_print' $false)-eq$true){Recover-InterruptedRetainedRuntime}","if((Prop $requestKind 'retained_runtime' $false)-eq$true-or(Prop $requestKind 'retained_print' $false)-eq$true-or(Prop $requestKind 'retained_maintenance' $false)-eq$true){Recover-InterruptedRetainedRuntime}")
    anchor="function ApplyMaintenance($r){$script:CurrentComponent='maintenance';SaveSnap 'maintenance' $maintApp 'SoknaMaintenanceSupervisor';$Applied.Add('maintenance');"
    rep(anchor,anchor+"$s=$Snapshots['maintenance'];$retained=$paired-and$s.WasInstalled-and$s.Existed-and(Registration-Matches 'maintenance' $s.ServiceImage $maintExe $DataRoot)-and(Test-Path -LiteralPath (Join-Path $TxDir 'print-registration-intent.json'))-and-not(Test-Path -LiteralPath (Join-Path $TxDir 'retained-runtime-cut-intent.json'));if($retained){Set-Service -Name 'SoknaMaintenanceSupervisor' -StartupType Disabled -ErrorAction Stop};")
    anchor="$script:CurrentPhase='Service registration';Delete-Svc 'SoknaMaintenanceSupervisor' $maintApp;Create-Svc 'SoknaMaintenanceSupervisor' (Maintenance-Cmd $maintExe $DataRoot) 'SOKNA Maintenance Supervisor' $true;"
    rep(anchor,"$script:CurrentPhase='Service registration';if($retained){$copy=Join-Path $TxDir 'maintenance-copy-intent.json';$c=[IO.File]::ReadAllText($copy)|ConvertFrom-Json;$null=DurableTree $maintApp $true;Assert-RequestedTree $maintApp $c.source_tree;$engine=@($script:Resolved|Where-Object Id -eq 'maintenance-update-engine');if($engine.Count-ne1-or(Sha $engine[0].InstalledPath)-cne$engine[0].TargetHash){throw 'MAINTENANCE_UPDATE_ENGINE_READBACK'};$live=Service-Info 'SoknaMaintenanceSupervisor';if($live.State-ne'Stopped'-or$live.ImagePath-cne$s.ServiceImage){throw 'RETAINED_MAINTENANCE_ACTIVATION_BOUNDARY'};DurableJson (Join-Path $TxDir 'maintenance-registration-intent.json') ([ordered]@{format='sokna-windows-maintenance-activation-intent-v1';transaction_id=$Tx;correlation_id=$Corr;plan_sha256=(DurableSha $PlanFile);snapshot_sha256=(DurableSha (Join-Path $Backup 'maintenance.snapshot.json'));copy_intent_sha256=(DurableSha $copy);target_tree_sha256=(Owned-TreeHash $maintApp);image_path=$s.ServiceImage});Set-Service -Name 'SoknaMaintenanceSupervisor' -StartupType Automatic -ErrorAction Stop;Set-ItemProperty -LiteralPath 'HKLM:\\SYSTEM\\CurrentControlSet\\Services\\SoknaMaintenanceSupervisor' -Name DelayedAutoStart -Type DWord -Value 1 -ErrorAction Stop}else{Delete-Svc 'SoknaMaintenanceSupervisor' $maintApp;Create-Svc 'SoknaMaintenanceSupervisor' (Maintenance-Cmd $maintExe $DataRoot) 'SOKNA Maintenance Supervisor' $true};")
    # Protect a potentially activated retained component against ordinary caught-error rollback.
    marker="function Rollback(){Event 'rollback_started' 'started';"
    rep(marker,"""# The activation intent is durable before a retained target can run.
# Generic rollback must not downgrade an executable that may have processed data.
function Has-ActivatedRetainedPrefix {
 foreach($name in @('runtime-registration-intent.json','print-registration-intent.json','maintenance-registration-intent.json')){
  if(Test-Path -LiteralPath (Join-Path $TxDir $name)){return $true}
 }
 return $false
}
function Rollback(){if(Has-ActivatedRetainedPrefix){Event 'rollback_deferred_after_activation' 'blocked' @{code='RETAINED_ACTIVATED_PREFIX_REQUIRES_FORWARD_RECOVERY'};return $false};Event 'rollback_started' 'started';""")
    rep(";$rb=Rollback;if($stateCommitted){try{if((Sha $statePath)-cne$committedStateSha)",";$rb=Rollback;if($stateCommitted-and-not(Has-ActivatedRetainedPrefix)){try{if((Sha $statePath)-cne$committedStateSha)")
    anchor='function Copy-TreeAtomic([string]$src,[string]$dst){'
    rep(anchor,r'''# Windows CopyFile may preallocate the final length before all bytes arrive.
# Retained Maintenance staging instead writes only actual sequential bytes.
function Copy-RetainedMaintenanceStage([string]$src,[string]$stage,$tree){
 DurablePath $src;DurablePath $stage
 if(Test-Path -LiteralPath $stage){throw 'RETAINED_MAINTENANCE_STAGE_EXISTS'}
 [void][IO.Directory]::CreateDirectory($stage)
 foreach($row in @($tree.rows|Where-Object kind -eq 'directory')){
  $rel=[string]$row.path
  if($rel-notmatch'^[A-Za-z0-9._/-]+

-or@($rel.Split('/')|Where-Object{$_-in@('','.','..')}).Count){throw 'RETAINED_MAINTENANCE_STAGE_PATH'}
  $dest=Join-Path $stage ($rel.Replace('/','\'));DurablePath $dest
  [void][IO.Directory]::CreateDirectory($dest)
 }
 $buf=New-Object byte[] 1048576
 foreach($row in @($tree.rows|Where-Object kind -eq 'file')){
  $rel=[string]$row.path
  if($rel-notmatch'^[A-Za-z0-9._/-]+

-or@($rel.Split('/')|Where-Object{$_-in@('','.','..')}).Count){throw 'RETAINED_MAINTENANCE_STAGE_PATH'}
  $source=Join-Path $src ($rel.Replace('/','\'));$dest=Join-Path $stage ($rel.Replace('/','\'));DurablePath $source;DurablePath $dest
  if((DurableSha $source)-cne[string]$row.sha256){throw 'RETAINED_MAINTENANCE_SOURCE_CHANGED'}
  $input=[IO.File]::OpenRead($source)
  try{
   $out=[IO.FileStream]::new($dest,[IO.FileMode]::CreateNew,[IO.FileAccess]::Write,[IO.FileShare]::None,65536,[IO.FileOptions]::WriteThrough)
   try{while(($n=$input.Read($buf,0,$buf.Length))-gt0){$out.Write($buf,0,$n)};$out.Flush($true)}finally{$out.Dispose()}
  }finally{$input.Dispose()}
  if((DurableSha $dest)-cne[string]$row.sha256-or([IO.FileInfo]::new($dest)).Length-ne[long]$row.size){throw 'RETAINED_MAINTENANCE_STAGE_HASH'}
 }
 Assert-RequestedTree $stage $tree
}
'''+ 'function Copy-TreeAtomic([string]$src,[string]$dst,[bool]$retained=$false){')
    rep(";DurableJson (Join-Path $TxDir 'maintenance-copy-intent.json') ([ordered]@{format='sokna-windows-tree-copy-v1';transaction_id=$Tx;target=$dst;stage=$stage;old_tree=$backup;source_tree=(DurableTree $src)});Copy-Item $src $stage -Recurse -Force;$old=$false;", ";$sourceTree=DurableTree $src;DurableJson (Join-Path $TxDir 'maintenance-copy-intent.json') ([ordered]@{format='sokna-windows-tree-copy-v1';transaction_id=$Tx;target=$dst;stage=$stage;old_tree=$backup;source_tree=$sourceTree});if($retained){Copy-RetainedMaintenanceStage $src $stage $sourceTree}else{Copy-Item $src $stage -Recurse -Force};$old=$false;")
    rep('Copy-TreeAtomic $source $maintApp;if((Sha $maintExe)', 'Copy-TreeAtomic $source $maintApp $retained;if((Sha $maintExe)')
    return (b'\xef\xbb\xbf' if bom else b'')+s.encode('utf-8')

if __name__=='__main__':
    if len(sys.argv)==3 and sys.argv[1]=='--retained-maintenance-core':
        path=Path(sys.argv[2]); fragment=Path(__file__).with_name('retained-maintenance-cut.ps1').read_text(encoding='utf-8'); result=retained_maintenance_extension(path.read_bytes(),fragment); label='F09_RETAINED_MAINTENANCE_CORE_SHA256='
    elif len(sys.argv)==3 and sys.argv[1]=='--retained-print-core':
        path=Path(sys.argv[2]); fragment=Path(__file__).with_name('retained-print-cut.ps1').read_bytes().decode('utf-8').replace('\r\n','\n'); result=retained_print_extension(path.read_bytes(),fragment); label='F09_RETAINED_PRINT_CORE_SHA256='
    elif len(sys.argv)==3 and sys.argv[1]=='--retained-runtime-core':
        path=Path(sys.argv[2]); fragment=Path(__file__).with_name('retained-runtime-cut.ps1').read_bytes().decode('utf-8').replace('\r\n','\n'); result=retained_runtime_extension(path.read_bytes(),fragment); label='F09_RETAINED_RUNTIME_CORE_SHA256='
    elif len(sys.argv)==3 and sys.argv[1]=='--retained-startup-core':
        path=Path(sys.argv[2]); result=retained_startup_extension(path.read_bytes()); label='F09_RETAINED_STARTUP_CORE_SHA256='
    elif len(sys.argv)==3 and sys.argv[1]=='--initial-cut-core':
        path=Path(sys.argv[2]); result=initial_cut_extension(path.read_bytes()); label='F09_INITIAL_CUT_CORE_SHA256='
    elif len(sys.argv)==3 and sys.argv[1] in ('--durable-core','--durable-wrapper'):
        path=Path(sys.argv[2]); result=durable_extension(path.read_bytes(),sys.argv[1]=='--durable-wrapper'); label='F09_DURABLE_SHA256='
    elif len(sys.argv)==3 and sys.argv[1]=='--wrapper':
        path=Path(sys.argv[2]); result=patch_wrapper(path.read_bytes()); label='F09_WRAPPER_SHA256='
    elif len(sys.argv)==2:
        path=Path(sys.argv[1]); result=patch(path.read_bytes()); label='F09_CORE_SHA256='
    else: raise ValueError('F09_PATCH_ARGUMENTS')
    path.write_bytes(result); print(label+sha(result))
