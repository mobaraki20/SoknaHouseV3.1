# Dedicated Recovery Console transition. Not part of Maintenance App mutation.
# Candidate scope: exact initial 1.1.29 / 0.3.29 installation, without independent
# Maintenance ancestry receipts. Historical receipt compatibility is a separate gate.
param([Parameter(Mandatory=$true)][string]$PayloadRoot)
$ErrorActionPreference='Stop'
Set-StrictMode -Version Latest
$oldHash='6d3f6af078b8b7c484d03b32c5376891216c06f9ec038b12939ae26691508f69'
$newHash='9de81a7d36470692249967dd92dcdad9dc2d45ccf8c41e32f60a12f1f19f2024'
$expectedPair=@{'SoknaMaintenanceSupervisor.exe'='5d19ef53ff8d75cb1af66f75b496ba40dd83dadcd59871b5e95da9eff6281bad';'SoknaMaintenanceUpdateEngine.exe'='2ca47985c0f493299cea68bad89b2b4e5ba8bd30f31d0ca1b926145baa8bd660'}
function Need([bool]$b,[string]$why){if(!$b){throw $why}}
# Same .NET SHA256 implementation used by the accepted Maintenance installer.
function Sha([string]$p){
  $stream=[IO.File]::OpenRead($p)
  try{
    $algorithm=[Security.Cryptography.SHA256]::Create()
    try{return ([BitConverter]::ToString($algorithm.ComputeHash($stream))).Replace('-','').ToLowerInvariant()}
    finally{$algorithm.Dispose()}
  }finally{$stream.Dispose()}
}
function SafePath([string]$p,[bool]$directory){
  $p=[IO.Path]::GetFullPath($p)
  Need (Test-Path -LiteralPath $p -PathType $(if($directory){'Container'}else{'Leaf'})) 'RECOVERY_REQUIRED_PATH_MISSING'
  $q=$p
  while($q){
    Need (((Get-Item -LiteralPath $q -Force).Attributes-band[IO.FileAttributes]::ReparsePoint)-eq0) 'RECOVERY_REPARSE_PATH_REFUSED'
    $parent=[IO.Path]::GetDirectoryName($q)
    if(!$parent -or $parent-eq$q){break}
    $q=$parent
  }
}
$principal=[Security.Principal.WindowsPrincipal]::new([Security.Principal.WindowsIdentity]::GetCurrent())
Need ($principal.IsInRole([Security.Principal.WindowsBuiltInRole]::Administrator)) 'RECOVERY_ADMIN_REQUIRED'
$trusted=@('S-1-5-18','S-1-5-32-544','S-1-5-80-956008885-3418522649-1831038044-1853292631-2271478464',[Security.Principal.WindowsIdentity]::GetCurrent().User.Value)
# Native .NET Framework ACL read: equivalent owner/DACL checks without
# relying on the PowerShell.Security module loading on the target Windows.
function ReadAcl([string]$p){
  $sections=[Security.AccessControl.AccessControlSections]'Owner,Group,Access'
  if([IO.Directory]::Exists($p)){return [IO.Directory]::GetAccessControl($p,$sections)}
  return [IO.File]::GetAccessControl($p,$sections)
}
function ProtectedAcl([string]$p){
  $acl=ReadAcl $p
  $owner=$acl.GetOwner([Security.Principal.SecurityIdentifier]).Value
  Need ($owner-in$trusted) 'RECOVERY_OWNERSHIP_UNQUALIFIED'
  $write=[Security.AccessControl.FileSystemRights]'WriteData,AppendData,WriteExtendedAttributes,WriteAttributes,DeleteSubdirectoriesAndFiles,Delete,ChangePermissions,TakeOwnership'
  foreach($r in $acl.GetAccessRules($true,$true,[Security.Principal.SecurityIdentifier])){
    if($r.AccessControlType-eq'Allow' -and ($r.FileSystemRights-band$write) -ne0 -and $r.IdentityReference.Value-notin$trusted){
      # Keep the existing admission; identify the precise cause of refusal
      # without printing user-specific SID or identity names.
      $kind=if($r.IdentityReference.Value-eq'S-1-5-32-545'){'BUILTIN_USERS'}elseif($r.IdentityReference.Value-eq'S-1-5-11'){'AUTHENTICATED_USERS'}elseif($r.IdentityReference.Value-eq'S-1-3-0'){'CREATOR_OWNER'}elseif($r.IdentityReference.Value-eq'S-1-1-0'){'EVERYONE'}else{'OTHER_UNQUALIFIED_PRINCIPAL'}
      $category=if($p-eq$root){'INSTALL_ROOT'}elseif($p-eq$maintenance){'MAINTENANCE_ROOT'}elseif($p-eq$app){'APP'}elseif($p-eq$recovery){'RECOVERY'}elseif($p-eq$store){'STATE_ROOT'}elseif($p-eq$update){'UPDATE'}elseif($p-eq$ops){'OPERATIONS'}else{'FILE'}
      throw ('RECOVERY_UNTRUSTED_WRITE_ACL: category='+$category+' principal='+$kind+' rights='+$r.FileSystemRights+' inherited='+$r.IsInherited+' inheritance='+$r.InheritanceFlags+' propagation='+$r.PropagationFlags)
    }
  }
}
function Version([string]$p){[Diagnostics.FileVersionInfo]::GetVersionInfo($p).FileVersion}
function WriteDurable([string]$path,[byte[]]$bytes){
  $f=[IO.FileStream]::new($path,[IO.FileMode]::CreateNew,[IO.FileAccess]::Write,[IO.FileShare]::None,4096,[IO.FileOptions]::WriteThrough)
  try{$f.Write($bytes,0,$bytes.Length);$f.Flush($true)}finally{$f.Dispose()}
}
$PayloadRoot=[IO.Path]::GetFullPath($PayloadRoot)
$source=Join-Path $PayloadRoot 'SoknaMaintenanceRecoveryConsole.exe'
$health=Join-Path $PSScriptRoot 'maintenance-signed-health-v1.ps1'
SafePath $source $false
SafePath $health $false
Need ((Sha $source)-ceq$newHash -and (Version $source)-ceq'0.1.7.0') 'RECOVERY_TARGET_UNQUALIFIED'
. $health
$svc=Get-CimInstance Win32_Service -Filter "Name='SoknaMaintenanceSupervisor'" -ErrorAction Stop
Need ($null-ne$svc -and $svc.State-eq'Running') 'RECOVERY_SUPERVISOR_NOT_RUNNING'
$image=[Environment]::ExpandEnvironmentVariables(([string]$svc.PathName).Trim())
if($image-match'^"([^"]+\.exe)"(?:\s|$)'){$super=$Matches[1]}
elseif($image-match'^([^\s"]+\.exe)(?:\s|$)'){$super=$Matches[1]}
else{throw 'RECOVERY_SERVICE_PATH_UNQUALIFIED'}
$super=[IO.Path]::GetFullPath($super)
$app=Split-Path $super -Parent
$maintenance=Split-Path $app -Parent
$root=Split-Path $maintenance -Parent
Need ((Split-Path $super -Leaf)-ceq'SoknaMaintenanceSupervisor.exe' -and (Split-Path $app -Leaf)-ceq'App' -and (Split-Path $maintenance -Leaf)-ceq'Maintenance') 'RECOVERY_SERVICE_OWNERSHIP_UNQUALIFIED'
$recovery=Join-Path $maintenance 'Recovery'
$dest=Join-Path $recovery 'SoknaMaintenanceRecoveryConsole.exe'
$backup=$dest+'.before-017'
$receipt=Join-Path $recovery 'recovery-transition-013-017.json'
$data=Join-Path ([Environment]::GetFolderPath('CommonApplicationData')) 'SOKNA'
$store=Join-Path $data 'Maintenance'
$update=Join-Path $store 'update'
$ops=Join-Path $store 'operations'
$identity=Join-Path $store 'installed-release-identity.json'
foreach($p in @($root,$maintenance,$app,$recovery,$store,$update,$ops)){SafePath $p $true;ProtectedAcl $p}
foreach($p in @($super,$dest)){SafePath $p $false;ProtectedAcl $p}
$leasePath=Join-Path $update 'machine-mutation.lock'
if(Test-Path -LiteralPath $leasePath){SafePath $leasePath $false;ProtectedAcl $leasePath}
$lease=[IO.File]::Open($leasePath,[IO.FileMode]::OpenOrCreate,[IO.FileAccess]::ReadWrite,[IO.FileShare]::Read)
try{
  # Never rewrite predecessor evidence to pretend it describes new Recovery bytes.
  $setup=Join-Path $data 'setup'
  if(Test-Path -LiteralPath $setup){
    SafePath $setup $true
    $markers=@(Get-ChildItem -LiteralPath $setup -Directory -ErrorAction Stop|Where-Object{$_.Name -like 'maintenance-independent-*' -or $_.Name -in @('maintenance-components-v2','r125-0323-three-component')})
    Need ($markers.Count-eq0) 'RECOVERY_HISTORICAL_LINEAGE_REQUIRES_SEPARATE_ADMISSION'
  }
  $records=@(Get-ChildItem -LiteralPath $ops -Filter 'op-*.json' -File -ErrorAction Stop)
  Need ($records.Count-le20000) 'RECOVERY_OPERATION_LIMIT'
  foreach($file in $records){
    SafePath $file.FullName $false
    $o=Get-Content -LiteralPath $file.FullName -Raw|ConvertFrom-Json
    Need ($o.format-eq'sokna-maintenance-operation-v1' -and [string]$o.operation_id-match'^[a-f0-9]{32}$' -and $file.Name-ceq('op-'+$o.operation_id+'.json') -and $o.state-in@('committed','failed_pre_mutation','failed','code_only_engine_rolled_back_verified','rolled_back','recovered','cancelled')) 'RECOVERY_OPERATION_NOT_TERMINAL'
  }
  $identityBefore=''
  if(Test-Path -LiteralPath $identity){SafePath $identity $false;$identityBefore=Sha $identity}
  $serviceImage=[string]$svc.PathName
  function AssertUnchanged {
    foreach($n in $expectedPair.Keys){
      $p=Join-Path $app $n
      SafePath $p $false;ProtectedAcl $p
      Need ((Sha $p)-ceq$expectedPair[$n] -and (Version $p)-ceq'0.3.29.0') 'RECOVERY_PAIR_UNQUALIFIED_OR_CHANGED'
    }
    $now=Get-CimInstance Win32_Service -Filter "Name='SoknaMaintenanceSupervisor'" -ErrorAction Stop
    Need ($now.State-eq'Running' -and [string]$now.PathName-ceq$serviceImage -and $now.ProcessId-eq$svc.ProcessId) 'RECOVERY_SERVICE_CHANGED'
    $actual=''
    if(Test-Path -LiteralPath $identity){SafePath $identity $false;$actual=Sha $identity}
    Need ($actual-ceq$identityBefore) 'RECOVERY_BUSINESS_IDENTITY_CHANGED'
    Assert-MaintenanceSignedHealth -ExpectedVersion '0.3.29' -Attempts 10
  }
  AssertUnchanged
  Need (@(Get-CimInstance Win32_Process -Filter "Name='SoknaMaintenanceRecoveryConsole.exe'" -ErrorAction Stop).Count-eq0) 'RECOVERY_CLOSE_CONSOLE_FIRST'
  $before=Sha $dest
  $hasBackup=Test-Path -LiteralPath $backup
  if($hasBackup){SafePath $backup $false;ProtectedAcl $backup;Need ((Sha $backup)-ceq$oldHash) 'RECOVERY_BACKUP_UNQUALIFIED'}
  if(Test-Path -LiteralPath $receipt){
    SafePath $receipt $false;ProtectedAcl $receipt
    $prior=Get-Content -LiteralPath $receipt -Raw|ConvertFrom-Json
    Need ($hasBackup -and $before-ceq$newHash -and $prior.format-ceq'sokna-recovery-independent-transition-v1' -and $prior.before_sha256-ceq$oldHash -and $prior.after_sha256-ceq$newHash) 'RECOVERY_EXISTING_RECEIPT_CONFLICT'
    Write-Output 'RECOVERY_ALREADY_VERIFIED_NO_CHANGES'
    return
  }
  $acl=(ReadAcl $dest).Sddl
  if($before-ceq$newHash){
    Need ($hasBackup -and (Version $dest)-ceq'0.1.7.0') 'RECOVERY_TARGET_WITHOUT_TRANSITION_PREIMAGE'
    # File.Replace has already committed; after a crash only reconcile exact
    # old/new bytes and the unchanged baseline. No historical receipt is edited.
    Need ((ReadAcl $backup).Sddl-ceq(ReadAcl $dest).Sddl) 'RECOVERY_RESUME_ACL_UNPROVEN'
    AssertUnchanged
  }else{
    Need (!$hasBackup -and $before-ceq$oldHash -and (Version $dest)-ceq'0.1.3.0') 'RECOVERY_SOURCE_OR_BACKUP_UNQUALIFIED'
    # Prove the old executable is available before staging. File.Replace
    # remains the atomic authority if a new reader arrives after this probe.
    try{
      $probe=[IO.File]::Open($dest,[IO.FileMode]::Open,[IO.FileAccess]::ReadWrite,[IO.FileShare]::None)
      $probe.Dispose()
    }catch{
      $e=$_.Exception
      while($null-ne$e){
        if($e-is[IO.IOException] -and ($e.HResult-band 65535)-in@(32,33)){throw 'RECOVERY_SOURCE_SHARING_LOCK'}
        $e=$e.InnerException
      }
      throw
    }
    $staged=$dest+'.stage.'+[Guid]::NewGuid().ToString('N')
    try{
      $input=[IO.File]::OpenRead($source)
      try{
        $output=[IO.FileStream]::new($staged,[IO.FileMode]::CreateNew,[IO.FileAccess]::Write,[IO.FileShare]::None,65536,[IO.FileOptions]::WriteThrough)
        try{$input.CopyTo($output);$output.Flush($true)}finally{$output.Dispose()}
      }finally{$input.Dispose()}
      SafePath $staged $false;ProtectedAcl $staged
      Need ((Sha $staged)-ceq$newHash -and (Sha $dest)-ceq$oldHash) 'RECOVERY_STAGE_DRIFT'
      # No forced process termination. A sharing violation refuses the update.
      [IO.File]::Replace($staged,$dest,$backup,$false)
      Need ((Sha $backup)-ceq$oldHash -and (Sha $dest)-ceq$newHash -and (Version $dest)-ceq'0.1.7.0') 'RECOVERY_REPLACEMENT_READBACK_FAILED'
      Need ((ReadAcl $dest).Sddl-ceq$acl) 'RECOVERY_ACL_CHANGED'
      Need ((ReadAcl $backup).Sddl-ceq$acl) 'RECOVERY_BACKUP_ACL_CHANGED'
      ProtectedAcl $backup;ProtectedAcl $dest
      AssertUnchanged
    }catch{
      if((Test-Path -LiteralPath $backup -PathType Leaf) -and (Test-Path -LiteralPath $dest -PathType Leaf) -and (Sha $backup)-ceq$oldHash -and (Sha $dest)-ceq$newHash){
        $rejected=$dest+'.rejected.'+[Guid]::NewGuid().ToString('N')
        [IO.File]::Replace($backup,$dest,$rejected,$false)
        Need ((Sha $dest)-ceq$oldHash -and (ReadAcl $dest).Sddl-ceq$acl) 'RECOVERY_ROLLBACK_READBACK_FAILED'
        Write-Output 'RECOVERY_ATOMIC_ROLLBACK_VERIFIED'
      }
      throw
    }finally{
      if(Test-Path -LiteralPath $staged -PathType Leaf){SafePath $staged $false;Remove-Item -LiteralPath $staged -Force}
    }
  }
  $row=[ordered]@{format='sokna-recovery-independent-transition-v1';status='COMMITTED';before_version='0.1.3';after_version='0.1.7';before_sha256=$oldHash;after_sha256=$newHash;maintenance_version='0.3.29';pair_unchanged=$true;supervisor_not_restarted=$true;identity_unchanged=$true;historical_receipts_changed=$false;acl_unchanged=$true;business_data_mutated=$false;at_utc=[DateTimeOffset]::UtcNow.ToString('O')}
  $tmp=$receipt+'.tmp.'+[Guid]::NewGuid().ToString('N')
  WriteDurable $tmp ([Text.UTF8Encoding]::new($false).GetBytes(($row|ConvertTo-Json -Depth 6)))
  [IO.File]::Move($tmp,$receipt)
  ProtectedAcl $receipt
  Write-Output 'RECOVERY_013_017_TRANSITION_COMMITTED'
}finally{$lease.Dispose()}
