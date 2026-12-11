param([Parameter(Mandatory=$true)][string]$RepoRoot,[Parameter(Mandatory=$true)][string]$Output)
$ErrorActionPreference='Stop'
Set-StrictMode -Version Latest
. (Join-Path $RepoRoot 'packaging/windows/scripts/maintenance-state-acl-v1.ps1')
StateAclNeed ($env:GITHUB_ACTIONS-eq'true' -and $env:RUNNER_ENVIRONMENT-eq'github-hosted' -and $env:RUNNER_OS-eq'Windows') 'DISPOSABLE_ONLY'
# Runner's data drive may have an unqualified owner or replace rights.
# A new, uniquely named fixture directly under the normal Program Files
# security boundary is tested with the same full ancestor checks.
$parent=Join-Path ([Environment]::GetFolderPath('ProgramFiles')) ('sokna-state-acl-lab-'+[Guid]::NewGuid().ToString('N'))
$root=Join-Path $parent 'Maintenance'
StateAclNeed (![IO.Directory]::Exists($parent) -and ![IO.File]::Exists($parent)) 'FIXTURE_ALREADY_EXISTS'
[IO.Directory]::CreateDirectory($parent)|Out-Null
$acl=[Security.AccessControl.DirectorySecurity]::new()
$acl.SetSecurityDescriptorSddlForm('O:BAG:BAD:P(A;OICI;FA;;;SY)(A;OICI;FA;;;BA)(A;CI;0x120116;;;BU)(A;OICI;FR;;;BU)')
[IO.Directory]::SetAccessControl($parent,$acl)
[IO.Directory]::CreateDirectory($root)|Out-Null
$update=Join-Path $root 'update'
$ops=Join-Path $root 'operations'
$secrets=Join-Path $root 'secrets'
foreach($p in @($update,$ops,$secrets)){[IO.Directory]::CreateDirectory($p)|Out-Null}
$secretAcl=[Security.AccessControl.DirectorySecurity]::new()
$secretAcl.SetSecurityDescriptorSddlForm('O:BAG:BAD:P(A;OICI;FA;;;SY)(A;OICI;FA;;;BA)')
[IO.Directory]::SetAccessControl($secrets,$secretAcl)
# Synthetic bytes only. No installed state, no key material, no service.
$files=@((Join-Path $root 'state.json'),(Join-Path $ops 'op-test.json'),(Join-Path $update 'machine-mutation.lock'),(Join-Path $secrets 'synthetic-protected.txt'))
foreach($p in $files){[IO.File]::WriteAllText($p,'SYNTHETIC_ACL_FIXTURE')}
$oldParent=(StateAclRead $parent $true).Sddl
$oldRoot=(StateAclRead $root $true).Sddl
$oldSecret=(StateAclRead $secrets $true).Sddl
$oldSecretFile=(StateAclRead $files[3] $false).Sddl
$plan=Get-SoknaMaintenanceStateAclPlan $root
StateAclNeed ($plan.Changed -and $plan.Before-ceq$oldRoot -and $plan.After-cne$oldRoot) 'INHERITED_WRITER_NOT_DETECTED'
# Explicit unexpected writer must be refused without changing any ACL.
$bad=StateAclRead $ops $true
$rule=[Security.AccessControl.FileSystemAccessRule]::new([Security.Principal.SecurityIdentifier]::new('S-1-1-0'),[Security.AccessControl.FileSystemRights]::Write,[Security.AccessControl.AccessControlType]::Allow)
$bad.AddAccessRule($rule)
[IO.Directory]::SetAccessControl($ops,$bad)
$beforeBad=(StateAclRead $ops $true).Sddl
$refused=$false
try{Invoke-SoknaStateAclFixtureOnly $root|Out-Null}catch{if($_.Exception.Message-eq'STATE_ACL_EXPLICIT_OR_UNKNOWN_WRITER'){$refused=$true}else{throw}}
StateAclNeed ($refused -and (StateAclRead $root $true).Sddl-ceq$oldRoot -and (StateAclRead $ops $true).Sddl-ceq$beforeBad) 'EXPLICIT_WRITER_REFUSAL_NOT_PROVEN'
$bad=StateAclRead $ops $true
# The fixture added its only Everyone grant; remove that synthetic principal's grant.
$bad.RemoveAccessRuleAll($rule)
[IO.Directory]::SetAccessControl($ops,$bad)
$done=Invoke-SoknaStateAclFixtureOnly $root
StateAclNeed ($done.Changed -and (StateAclRead $parent $true).Sddl-ceq$oldParent) 'PARENT_CHANGED'
StateAclNeed ((StateAclRead $secrets $true).Sddl-ceq$oldSecret -and (StateAclRead $files[3] $false).Sddl-ceq$oldSecretFile) 'SECRET_FIXTURE_ACL_CHANGED'
foreach($p in $files){StateAclNeed ([IO.File]::ReadAllText($p)-ceq'SYNTHETIC_ACL_FIXTURE') 'FIXTURE_BYTES_CHANGED'}
$future=Join-Path $update 'future.json'
[IO.File]::WriteAllText($future,'NEW_SYNTHETIC_FILE')
$stable=Get-SoknaMaintenanceStateAclPlan $root
StateAclNeed (!$stable.Changed) 'FUTURE_CHILD_OR_REPLAY_WRITABLE'
$users=@(StateAclRules (StateAclRead $root $true)|Where-Object{$_.IdentityReference.Value-eq'S-1-5-32-545' -and $_.AccessControlType-eq'Allow' -and ($_.FileSystemRights-band[Security.AccessControl.FileSystemRights]::ReadData)-ne0})
StateAclNeed ($users.Count-ge1) 'READ_ONLY_GRANT_LOST'
$again=Invoke-SoknaStateAclFixtureOnly $root
StateAclNeed (!$again.Changed) 'IDEMPOTENCE_FAILED'
$row=[ordered]@{status='PASS_STATE_ACL_SYNTHETIC_POLICY';inherited_write_detected=$true;explicit_writer_refused=$true;root_only_change=$true;parent_unchanged=$true;protected_child_unchanged=$true;read_grant_retained=$true;fixture_bytes_preserved=$true;future_child_protected=$true;idempotent=$true;real_service_tested=$false;production_approved=$false}
[IO.File]::WriteAllText($Output,($row|ConvertTo-Json -Depth 4),[Text.UTF8Encoding]::new($false))
Write-Output 'PASS STATE ACL SYNTHETIC POLICY'
