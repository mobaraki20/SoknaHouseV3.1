# Qualification of the approved synthetic ACL planner against a newly
# installed, disposable, exact 1.1.29 / 0.3.29 predecessor only.
# No customer data or general-purpose installer entrypoint.
param([Parameter(Mandatory=$true)][string]$RepoRoot,
 [Parameter(Mandatory=$true)][string]$FixtureInfraRoot,
 [Parameter(Mandatory=$true)][string]$ExpectedSupervisor,
 [Parameter(Mandatory=$true)][string]$Output)
$ErrorActionPreference='Stop'
Set-StrictMode -Version Latest
. (Join-Path $RepoRoot 'packaging/windows/scripts/maintenance-state-acl-v1.ps1')
. (Join-Path $RepoRoot 'packaging/windows/scripts/maintenance-signed-health-v1.ps1')
StateAclNeed ($env:GITHUB_ACTIONS-eq'true' -and $env:RUNNER_ENVIRONMENT-eq'github-hosted' -and $env:RUNNER_OS-eq'Windows') 'DISPOSABLE_ONLY'
$infra=[IO.Path]::GetFullPath($FixtureInfraRoot)
StateAclNeed ($infra-eq$env:SOKNA_QA_INFRA_ROOT -and [IO.Path]::GetFileName($infra)-eq('Sokna-Infra-QA-'+$env:GITHUB_RUN_ID) -and [IO.Path]::GetPathRoot($infra)-ne($env:SystemDrive+'\')) 'ACTUAL_FIXTURE_NOT_QUALIFIED'
StateAclSafe $infra
$state=Join-Path ([Environment]::GetFolderPath('CommonApplicationData')) 'SOKNA\Maintenance'
StateAclSafe $state
function HashFile([string]$p){
 $f=[IO.File]::OpenRead($p)
 try{$h=[Security.Cryptography.SHA256]::Create();try{return ([BitConverter]::ToString($h.ComputeHash($f))).Replace('-','').ToLowerInvariant()}finally{$h.Dispose()}}finally{$f.Dispose()}
}
$svc=Get-CimInstance Win32_Service -Filter "Name='SoknaMaintenanceSupervisor'"
StateAclNeed ($null-ne$svc -and $svc.State-eq'Running' -and $svc.StartName-in@('LocalSystem','NT AUTHORITY\SYSTEM','SYSTEM')) 'FIXTURE_SUPERVISOR_NOT_QUALIFIED'
$image=[Environment]::ExpandEnvironmentVariables(([string]$svc.PathName).Trim())
if($image-match'^"([^"]+\.exe)"(?:\s|$)'){$super=$Matches[1]}
elseif($image-match'^([^\s"]+\.exe)(?:\s|$)'){$super=$Matches[1]}
else{throw 'FIXTURE_SERVICE_IMAGE_UNQUALIFIED'}
$super=[IO.Path]::GetFullPath($super)
StateAclNeed ($super-ceq[IO.Path]::GetFullPath($ExpectedSupervisor) -and [IO.Path]::GetFileName($super)-ceq'SoknaMaintenanceSupervisor.exe') 'FIXTURE_SERVICE_IMAGE_DRIFT'
$app=[IO.Path]::GetDirectoryName($super)
$recovery=Join-Path ([IO.Path]::GetDirectoryName($app)) 'Recovery\SoknaMaintenanceRecoveryConsole.exe'
$engine=Join-Path $app 'SoknaMaintenanceUpdateEngine.exe'
foreach($p in @($super,$engine,$recovery)){StateAclSafe $p}
StateAclNeed ((HashFile $super)-ceq'5d19ef53ff8d75cb1af66f75b496ba40dd83dadcd59871b5e95da9eff6281bad' -and (HashFile $engine)-ceq'2ca47985c0f493299cea68bad89b2b4e5ba8bd30f31d0ca1b926145baa8bd660' -and (HashFile $recovery)-ceq'6d3f6af078b8b7c484d03b32c5376891216c06f9ec038b12939ae26691508f69') 'FIXTURE_BINARY_DRIFT'
# This exact fixture uses LocalSystem Apache. Custom account migration must
# receive separate qualification. The existing protected keys are never edited.
$apache=Get-CimInstance Win32_Service -Filter "Name='SoknaApache'"
StateAclNeed ($null-ne$apache -and $apache.StartName-in@('LocalSystem','NT AUTHORITY\SYSTEM','SYSTEM')) 'FIXTURE_APACHE_ACCOUNT_UNQUALIFIED'
$trusted=@(StateAclTrusted)
foreach($p in @((Join-Path $state 'secrets'),(Join-Path $state 'secrets\recovery-console.key'),(Join-Path $state 'secrets\web-adapter.key'),(Join-Path $state 'secrets\engine-delegation.key'))){
 StateAclSafe $p
 $a=StateAclRead $p ([IO.Directory]::Exists($p))
 StateAclOwner $a $trusted
 StateAclNeed ($a.AreAccessRulesProtected -and @(StateAclRules $a|Where-Object{StateAclIsUntrustedWriter $_ $trusted}).Count-eq0) 'FIXTURE_SECRET_ACL_UNQUALIFIED'
}
function AssertQuiescent {
 $ops=Join-Path $state 'operations'
 StateAclSafe $ops
 foreach($file in [IO.Directory]::EnumerateFiles($ops,'op-*.json')){
  StateAclSafe $file
  $o=[IO.File]::ReadAllText($file)|ConvertFrom-Json
  StateAclNeed ($o.format-eq'sokna-maintenance-operation-v1' -and $o.state-in@('committed','failed_pre_mutation','failed','code_only_engine_rolled_back_verified','rolled_back','recovered','cancelled')) 'FIXTURE_OPERATION_NOT_TERMINAL'
 }
 StateAclNeed (@(Get-CimInstance Win32_Process -Filter "Name='SoknaMaintenanceUpdateEngine.exe' OR Name='SoknaMaintenanceRecoveryConsole.exe'").Count-eq0) 'FIXTURE_COMPONENT_BUSY'
}
# Signed request to actual predecessor service, with existing local key.
Assert-MaintenanceSignedHealth -ExpectedVersion '0.3.29' -Attempts 20
AssertQuiescent
$parent=[IO.Path]::GetDirectoryName($state)
$parentBefore=(StateAclRead $parent $true).Sddl
$identity=Join-Path $state 'installed-release-identity.json'
$identityBefore=if([IO.File]::Exists($identity)){HashFile $identity}else{''}
$stopped=$false
try{
 Stop-Service -Name SoknaMaintenanceSupervisor -ErrorAction Stop
 $stopped=$true
 (Get-Service SoknaMaintenanceSupervisor).WaitForStatus('Stopped',[TimeSpan]::FromSeconds(60))
 StateAclNeed ((Get-CimInstance Win32_Service -Filter "Name='SoknaMaintenanceSupervisor'").State-eq'Stopped') 'FIXTURE_STOP_UNPROVEN'
 StateAclNeed (@(Get-CimInstance Win32_Process -Filter "Name='SoknaMaintenanceSupervisor.exe'").Count-eq0) 'FIXTURE_SUPERVISOR_STILL_RUNNING'
 AssertQuiescent
 # All ancestor, owner, reparse, ACL and explicit-writer checks are retained.
 $plan=Get-SoknaMaintenanceStateAclPlan $state
 StateAclNeed ($plan.Changed) 'FIXTURE_INHERITED_WRITER_NOT_PRESENT'
 $beforeHashes=@{}
 foreach($row in $plan.Rows){if(!$row.Directory){$beforeHashes[$row.Path]=HashFile $row.Path}}
 $again=Get-SoknaMaintenanceStateAclPlan $state
 StateAclNeed ($again.Before-ceq$plan.Before -and $again.After-ceq$plan.After -and $again.Rows.Count-eq$plan.Rows.Count) 'FIXTURE_ACL_PREIMAGE_DRIFT'
 for($i=0;$i-lt$plan.Rows.Count;$i++){
  StateAclNeed ($again.Rows[$i].Path-ceq$plan.Rows[$i].Path -and $again.Rows[$i].Sddl-ceq$plan.Rows[$i].Sddl) 'FIXTURE_TREE_DRIFT'
 }
 # Apply ONLY the root candidate DACL on this exact fresh CI installation.
 # Never widen permissions, change owners, reassign keys or restore insecure ACL.
 $acl=StateAclRead $state $true
 $acl.SetSecurityDescriptorSddlForm($plan.After,[Security.AccessControl.AccessControlSections]::Access)
 [IO.Directory]::SetAccessControl($state,$acl)
 $after=StateAclReadTree $state $trusted $false
 StateAclNeed ((StateAclRead $state $true).Sddl-ceq$plan.After -and $after.Count-eq$plan.Rows.Count) 'FIXTURE_ACL_READBACK_FAILED'
 foreach($old in $plan.Rows|Where-Object Protected){
  $row=@($after|Where-Object Path -ceq $old.Path)
  StateAclNeed ($row.Count-eq1 -and $row[0].Sddl-ceq$old.Sddl) 'FIXTURE_PROTECTED_ACL_CHANGED'
 }
 foreach($row in $after){if(!$row.Directory){
  StateAclNeed ($beforeHashes.ContainsKey($row.Path) -and (HashFile $row.Path)-ceq$beforeHashes[$row.Path]) 'FIXTURE_STATE_BYTES_CHANGED'
 }}
 StateAclNeed ((StateAclRead $parent $true).Sddl-ceq$parentBefore) 'FIXTURE_PARENT_ACL_CHANGED'
 StateAclNeed (!(Get-SoknaMaintenanceStateAclPlan $state).Changed) 'FIXTURE_REPLAY_NOT_IDEMPOTENT'
 Write-Output 'PASS REAL PREDECESSOR STATE ACL MIGRATION WHILE QUIESCENT'
}finally{
 if($stopped){
  Start-Service -Name SoknaMaintenanceSupervisor -ErrorAction Stop
  (Get-Service SoknaMaintenanceSupervisor).WaitForStatus('Running',[TimeSpan]::FromSeconds(60))
 }
}
Assert-MaintenanceSignedHealth -ExpectedVersion '0.3.29' -Attempts 30
# The running predecessor atomically renames temporary control-plane files.
# Retry only a disappeared file during this read-only post-restart inventory.
# Every successful attempt must pass the complete original ACL proof.
$verifiedAfterRestart=$false
for($attempt=1;$attempt-le5;$attempt++){
 try{
  StateAclNeed (!(Get-SoknaMaintenanceStateAclPlan $state).Changed) 'FIXTURE_RESTART_STATE_WRITABLE'
  $verifiedAfterRestart=$true
  break
 }catch{
  $err=$_.Exception
  $missing=$false
  while($null-ne$err){
   if($err-is[IO.FileNotFoundException]){$missing=$true;break}
   $err=$err.InnerException
  }
  if(!$missing-or$attempt-eq5){throw}
  Write-Output 'FIXTURE_POST_RESTART_INVENTORY_FILE_DISAPPEARED_RETRY'
  Start-Sleep -Milliseconds (100*$attempt)
 }
}
StateAclNeed $verifiedAfterRestart 'FIXTURE_RESTART_STATE_UNVERIFIED'
$identityAfter=if([IO.File]::Exists($identity)){HashFile $identity}else{''}
StateAclNeed ($identityAfter-ceq$identityBefore) 'FIXTURE_IDENTITY_CHANGED'
StateAclNeed ((HashFile $super)-ceq'5d19ef53ff8d75cb1af66f75b496ba40dd83dadcd59871b5e95da9eff6281bad' -and (HashFile $engine)-ceq'2ca47985c0f493299cea68bad89b2b4e5ba8bd30f31d0ca1b926145baa8bd660' -and (HashFile $recovery)-ceq'6d3f6af078b8b7c484d03b32c5376891216c06f9ec038b12939ae26691508f69') 'FIXTURE_BINARY_CHANGED'
$row=[ordered]@{status='PASS_EXACT_PREDECESSOR_ACL_LAB';root_only_acl_changed=$true;protected_descendants_preserved=$true;state_bytes_preserved_while_quiescent=$true;identity_unchanged=$true;supervisor_restart_healthy=$true;post_restart_state_protected=$true;old_binaries_unchanged=$true;customer_data_used=$false;production_approved=$false}
[IO.File]::WriteAllText($Output,($row|ConvertTo-Json -Depth 4),[Text.UTF8Encoding]::new($false))
