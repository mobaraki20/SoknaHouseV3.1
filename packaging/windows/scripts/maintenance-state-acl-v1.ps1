# Candidate ACL admission and narrowly scoped inherited-rights migration.
# NOT wired into a customer installer. Mutation entrypoint is fixture-only.
# Windows PowerShell 5.1 / .NET Framework, no module-dependent Get-Acl.
Set-StrictMode -Version Latest
$script:StateAclSections=[Security.AccessControl.AccessControlSections]'Owner,Group,Access'
$script:StateAclWrite=[Security.AccessControl.FileSystemRights]'WriteData,AppendData,WriteExtendedAttributes,WriteAttributes,DeleteSubdirectoriesAndFiles,Delete,ChangePermissions,TakeOwnership'
$script:StateAclParentReplace=[Security.AccessControl.FileSystemRights]'DeleteSubdirectoriesAndFiles,Delete,ChangePermissions,TakeOwnership'
function StateAclNeed([bool]$ok,[string]$code){if(!$ok){throw $code}}
function StateAclTrusted {
 @('S-1-5-18','S-1-5-32-544',[Security.Principal.WindowsIdentity]::GetCurrent().User.Value)
}
function StateAclRead([string]$p,[bool]$directory){
 if($directory){return [IO.Directory]::GetAccessControl($p,$script:StateAclSections)}
 return [IO.File]::GetAccessControl($p,$script:StateAclSections)
}
function StateAclRules($acl){
 @($acl.GetAccessRules($true,$true,[Security.Principal.SecurityIdentifier]))
}
function StateAclSafe([string]$p){
 $p=[IO.Path]::GetFullPath($p)
 StateAclNeed ($p-match'^[A-Za-z]:\\' -and !$p.Substring(3).Contains(':')) 'STATE_ACL_LOCAL_FIXED_PATH_REQUIRED'
 $drive=[IO.DriveInfo]::new([IO.Path]::GetPathRoot($p))
 StateAclNeed ($drive.DriveType-eq[IO.DriveType]::Fixed -and $drive.DriveFormat-eq'NTFS') 'STATE_ACL_NTFS_REQUIRED'
 for($q=$p;$q;){
  StateAclNeed (([IO.File]::GetAttributes($q)-band[IO.FileAttributes]::ReparsePoint)-eq0) 'STATE_ACL_REPARSE_REFUSED'
  $parent=[IO.Path]::GetDirectoryName($q)
  if(!$parent -or $parent-eq$q){break}
  $q=$parent
 }
}
function StateAclOwner($acl,[string[]]$trusted,[string]$category='STATE_TREE'){
 $owner=$acl.GetOwner([Security.Principal.SecurityIdentifier]).Value
 if($owner-notin$trusted){
  $kind=if($owner-eq'S-1-5-80-956008885-3418522649-1831038044-1853292631-2271478464'){'TRUSTED_INSTALLER'}elseif($owner-eq'S-1-5-32-545'){'BUILTIN_USERS'}elseif($owner-eq'S-1-5-11'){'AUTHENTICATED_USERS'}else{'OTHER_UNQUALIFIED_OWNER'}
  throw ('STATE_ACL_OWNER_UNQUALIFIED: category='+$category+' owner='+$kind)
 }
 StateAclNeed ($acl.AreAccessRulesCanonical) 'STATE_ACL_NONCANONICAL'
}
function StateAclIsUntrustedWriter($rule,[string[]]$trusted){
 return ($rule.AccessControlType-eq[Security.AccessControl.AccessControlType]::Allow -and $rule.IdentityReference.Value-notin$trusted -and ($rule.FileSystemRights-band$script:StateAclWrite)-ne0)
}
function StateAclKnownInherited($rule){
 # Only the standard inherited directory write grants are candidates.
 # No explicit writer, custom SID, deny ACE, or protected descendant is rewritten.
 return ($rule.IsInherited -and $rule.IdentityReference.Value-in@('S-1-5-32-545','S-1-5-11','S-1-3-0'))
}
function StateAclReadTree([string]$root,[string[]]$trusted,[bool]$allowInherited){
 $stack=[Collections.Generic.Stack[string]]::new()
 $stack.Push($root)
 $rows=[Collections.Generic.List[object]]::new()
 while($stack.Count-gt0){
  $p=$stack.Pop()
  StateAclNeed ($rows.Count-lt20000) 'STATE_ACL_TREE_LIMIT'
  $attrs=[IO.File]::GetAttributes($p)
  StateAclNeed (($attrs-band[IO.FileAttributes]::ReparsePoint)-eq0) 'STATE_ACL_REPARSE_REFUSED'
  $dir=($attrs-band[IO.FileAttributes]::Directory)-ne0
  $acl=StateAclRead $p $dir
  StateAclOwner $acl $trusted $(if($p-eq$root){'STATE_ROOT'}elseif($dir){'STATE_DIRECTORY'}else{'STATE_FILE'})
  $writers=@(StateAclRules $acl|Where-Object{StateAclIsUntrustedWriter $_ $trusted})
  foreach($rule in $writers){
   StateAclNeed ($allowInherited -and !$acl.AreAccessRulesProtected -and (StateAclKnownInherited $rule)) 'STATE_ACL_EXPLICIT_OR_UNKNOWN_WRITER'
  }
  $rows.Add([pscustomobject]@{Path=$p;Directory=$dir;Sddl=$acl.Sddl;Protected=$acl.AreAccessRulesProtected;UntrustedWrites=$writers.Count})
  if($dir){foreach($child in [IO.Directory]::EnumerateFileSystemEntries($p)){$stack.Push($child)}}
 }
 return ,$rows.ToArray()
}
function Get-SoknaMaintenanceStateAclPlan([string]$StateRoot){
 $root=[IO.Path]::GetFullPath($StateRoot)
 StateAclSafe $root
 StateAclNeed ([IO.Directory]::Exists($root)) 'STATE_ACL_ROOT_REQUIRED'
 $trusted=@(StateAclTrusted)
 # The immediate parent must not permit untrusted replacement of the root.
 # Ancestor replacement of that parent is separately checked up to volume root.
 $ancestorLevel=0
 # TrustedInstaller is an OS-controlled owner for Windows ancestors only,
 # not permission to accept foreign owners in Maintenance state.
 $ancestorTrusted=@($trusted)+@('S-1-5-80-956008885-3418522649-1831038044-1853292631-2271478464')
 for($p=[IO.Path]::GetDirectoryName($root);$p;){
  $ancestorLevel++
  $a=StateAclRead $p $true
  StateAclOwner $a $ancestorTrusted ('ANCESTOR_'+$ancestorLevel)
  foreach($rule in (StateAclRules $a)){
   if($rule.AccessControlType-eq'Allow' -and $rule.IdentityReference.Value-notin$ancestorTrusted -and ($rule.PropagationFlags-band[Security.AccessControl.PropagationFlags]::InheritOnly)-eq0){
    StateAclNeed (($rule.FileSystemRights-band$script:StateAclParentReplace)-eq0) 'STATE_ACL_ANCESTOR_REPLACEMENT_UNQUALIFIED'
   }
  }
  $next=[IO.Path]::GetDirectoryName($p)
  if(!$next -or $next-eq$p){break};$p=$next
 }
 $rows=StateAclReadTree $root $trusted $true
 $acl=StateAclRead $root $true
 $remove=@(StateAclRules $acl|Where-Object{StateAclIsUntrustedWriter $_ $trusted})
 if($remove.Count-eq0){
  StateAclNeed (@($rows|Where-Object UntrustedWrites -gt 0).Count-eq0) 'STATE_ACL_DESCENDANT_WRITER_WITHOUT_ROOT_SOURCE'
  return [pscustomobject]@{Root=$root;Before=$acl.Sddl;After=$acl.Sddl;Changed=$false;Rows=$rows}
 }
 StateAclNeed (!$acl.AreAccessRulesProtected) 'STATE_ACL_ROOT_ALREADY_PROTECTED_BUT_WRITABLE'
 # Filter the underlying DACL before freezing inheritance. RemoveAccessRuleSpecific
 # on converted inherited entries can silently retain a writer on Windows.
 # Every retained ACE is copied byte-for-byte except the inherited marker;
 # the candidate must still be canonical and pass the normal rights check.
 $raw=[Security.AccessControl.RawSecurityDescriptor]::new($acl.GetSecurityDescriptorBinaryForm(),0)
 StateAclNeed ($null-ne$raw.DiscretionaryAcl) 'STATE_ACL_NULL_DACL_REFUSED'
 $filtered=[Security.AccessControl.RawAcl]::new($raw.DiscretionaryAcl.Revision,$raw.DiscretionaryAcl.Count)
 $deleted=0
 $mask=[int64]$script:StateAclWrite -bor 0x50000000
 foreach($ace in $raw.DiscretionaryAcl){
  StateAclNeed ($ace -is [Security.AccessControl.CommonAce] -and !$ace.IsCallback -and $ace.AceQualifier-in@([Security.AccessControl.AceQualifier]::AccessAllowed,[Security.AccessControl.AceQualifier]::AccessDenied)) 'STATE_ACL_UNSUPPORTED_ACE'
  if($ace.AceQualifier-eq[Security.AccessControl.AceQualifier]::AccessAllowed -and $ace.SecurityIdentifier.Value-notin$trusted -and ([int64]$ace.AccessMask-band$mask)-ne0){
   StateAclNeed (($ace.AceFlags-band[Security.AccessControl.AceFlags]::Inherited)-ne0 -and $ace.SecurityIdentifier.Value-in@('S-1-5-32-545','S-1-5-11','S-1-3-0')) 'STATE_ACL_RAW_WRITER_UNQUALIFIED'
   $deleted++
   continue
  }
  $bytes=New-Object byte[] $ace.BinaryLength
  $ace.GetBinaryForm($bytes,0)
  $copy=[Security.AccessControl.GenericAce]::CreateFromBinaryForm($bytes,0)
  $copy.AceFlags=[Security.AccessControl.AceFlags]([int]$copy.AceFlags-band(-bnot [int][Security.AccessControl.AceFlags]::Inherited))
  $filtered.InsertAce($filtered.Count,$copy)
 }
 StateAclNeed ($deleted-eq$remove.Count) 'STATE_ACL_RAW_WRITER_COUNT_MISMATCH'
 $raw.DiscretionaryAcl=$filtered
 $raw.SetFlags($raw.ControlFlags-bor[Security.AccessControl.ControlFlags]::DiscretionaryAclProtected)
 $candidateBytes=New-Object byte[] $raw.BinaryLength
 $raw.GetBinaryForm($candidateBytes,0)
 $candidate=[Security.AccessControl.DirectorySecurity]::new()
 $candidate.SetSecurityDescriptorBinaryForm($candidateBytes,$script:StateAclSections)
 $acl=$candidate
 StateAclNeed (@(StateAclRules $acl|Where-Object{StateAclIsUntrustedWriter $_ $trusted}).Count-eq0) 'STATE_ACL_CANDIDATE_WRITER'
 StateAclNeed ($acl.AreAccessRulesProtected -and $acl.AreAccessRulesCanonical) 'STATE_ACL_CANDIDATE_INVALID'
 # Ensure SYSTEM and Administrators retain inheritable FullControl.
 foreach($sid in @('S-1-5-18','S-1-5-32-544')){
  $grant=@(StateAclRules $acl|Where-Object{
   $_.IdentityReference.Value-eq$sid -and $_.AccessControlType-eq'Allow' -and
   ($_.FileSystemRights-band[Security.AccessControl.FileSystemRights]::FullControl)-eq[Security.AccessControl.FileSystemRights]::FullControl -and
   ($_.InheritanceFlags-band[Security.AccessControl.InheritanceFlags]'ContainerInherit,ObjectInherit')-eq[Security.AccessControl.InheritanceFlags]'ContainerInherit,ObjectInherit' -and
   ($_.PropagationFlags-band[Security.AccessControl.PropagationFlags]::InheritOnly)-eq0})
  StateAclNeed ($grant.Count-ge1) 'STATE_ACL_TRUSTED_FULL_CONTROL_MISSING'
 }
 return [pscustomobject]@{Root=$root;Before=$rows[0].Sddl;After=$acl.Sddl;Changed=$true;Rows=$rows}
}
function Invoke-SoknaStateAclFixtureOnly([string]$StateRoot){
 # This mutation is intentionally inaccessible on an installed customer system.
 StateAclNeed ($env:GITHUB_ACTIONS-eq'true' -and $env:RUNNER_ENVIRONMENT-eq'github-hosted' -and $env:RUNNER_OS-eq'Windows') 'STATE_ACL_DISPOSABLE_ONLY'
 $root=[IO.Path]::GetFullPath($StateRoot)
 $labParent=[IO.Path]::GetDirectoryName($root)
 $hostRoot=[IO.Path]::GetDirectoryName($labParent)
 $allowed=@([IO.Path]::GetFullPath($env:RUNNER_TEMP).TrimEnd('\'),[IO.Path]::GetFullPath([Environment]::GetFolderPath('ProgramFiles')).TrimEnd('\'))
 StateAclNeed ($hostRoot-in$allowed -and [IO.Path]::GetFileName($root)-eq'Maintenance' -and [IO.Path]::GetFileName($labParent)-match'^sokna-state-acl-lab-[0-9a-f]{32}$') 'STATE_ACL_FIXTURE_ROOT_REQUIRED'
 $plan=Get-SoknaMaintenanceStateAclPlan $root
 if(!$plan.Changed){return $plan}
 # Re-read all preimages immediately before applying. This is a disposable
 # quiescent fixture, not an authorization contract for a running Supervisor.
 $again=Get-SoknaMaintenanceStateAclPlan $root
 StateAclNeed ($again.Before-ceq$plan.Before -and $again.After-ceq$plan.After -and $again.Rows.Count-eq$plan.Rows.Count) 'STATE_ACL_PREIMAGE_DRIFT'
 for($i=0;$i-lt$plan.Rows.Count;$i++){
  StateAclNeed ($again.Rows[$i].Path-ceq$plan.Rows[$i].Path -and $again.Rows[$i].Sddl-ceq$plan.Rows[$i].Sddl) 'STATE_ACL_TREE_DRIFT'
 }
 $acl=StateAclRead $root $true
 $acl.SetSecurityDescriptorSddlForm($plan.After,[Security.AccessControl.AccessControlSections]::Access)
 [IO.Directory]::SetAccessControl($root,$acl)
 $after=StateAclReadTree $root @(StateAclTrusted) $false
 StateAclNeed ((StateAclRead $root $true).Sddl-ceq$plan.After -and $after.Count-eq$plan.Rows.Count) 'STATE_ACL_READBACK_FAILED'
 foreach($old in $plan.Rows|Where-Object Protected){
  $row=@($after|Where-Object Path -ceq $old.Path)
  StateAclNeed ($row.Count-eq1 -and $row[0].Sddl-ceq$old.Sddl) 'STATE_ACL_PROTECTED_CHILD_CHANGED'
 }
 return $plan
}
