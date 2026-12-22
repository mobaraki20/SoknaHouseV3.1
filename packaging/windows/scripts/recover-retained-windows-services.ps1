param([Parameter(Mandatory=$true)][string]$PlanFile)
# Registration-only recovery. No copy, overwrite, downgrade, secret rotation,
# data mutation or service start. Full activation is a separate verified step.
$ErrorActionPreference='Stop'
Set-StrictMode -Version Latest
function Need([bool]$ok,[string]$code){if(!$ok){throw $code}}
function Sha([string]$p){
 # Use the same SHA256 algorithm without relying on discovery of the
 # Get-FileHash script command in the elevated Host's PowerShell environment.
 $stream=[IO.File]::Open($p,[IO.FileMode]::Open,[IO.FileAccess]::Read,[IO.FileShare]::Read)
 try{
  $sha256=[Security.Cryptography.SHA256]::Create()
  try{return [BitConverter]::ToString($sha256.ComputeHash($stream)).Replace('-','').ToLowerInvariant()}
  finally{$sha256.Dispose()}
 }finally{$stream.Dispose()}
}
function Full([string]$p){[IO.Path]::GetFullPath($p).TrimEnd('\')}
function Same([string]$a,[string]$b){(Full $a).Equals((Full $b),[StringComparison]::OrdinalIgnoreCase)}
function ReadJson([string]$p){Get-Content -LiteralPath $p -Raw|ConvertFrom-Json}
function Attr([string]$p){[IO.File]::GetAttributes($p)}
function AssertLocalPath([string]$p){
 $p=Full $p
 Need ($p-match'^[A-Za-z]:\\' -and !$p.Substring(3).Contains(':')) 'RECOVERY_LOCAL_PATH_REQUIRED'
 $drive=[IO.DriveInfo]::new([IO.Path]::GetPathRoot($p))
 Need ($drive.DriveType-eq'Fixed' -and $drive.DriveFormat-eq'NTFS') 'RECOVERY_NTFS_REQUIRED'
 for($q=$p;$q;){
  Need (((Attr $q)-band[IO.FileAttributes]::ReparsePoint)-eq0) 'RECOVERY_REPARSE_REFUSED'
  $parent=[IO.Path]::GetDirectoryName($q);if(!$parent-or$parent-eq$q){break};$q=$parent
 }
}
$principal=[Security.Principal.WindowsPrincipal]::new([Security.Principal.WindowsIdentity]::GetCurrent())
Need ($principal.IsInRole([Security.Principal.WindowsBuiltInRole]::Administrator)) 'RECOVERY_ADMIN_REQUIRED'
$trusted=@('S-1-5-18','S-1-5-32-544',[Security.Principal.WindowsIdentity]::GetCurrent().User.Value)
$ancestors=@($trusted)+@('S-1-5-80-956008885-3418522649-1831038044-1853292631-2271478464')
$write=[Security.AccessControl.FileSystemRights]'WriteData,AppendData,WriteExtendedAttributes,WriteAttributes,DeleteSubdirectoriesAndFiles,Delete,ChangePermissions,TakeOwnership'
$replace=[Security.AccessControl.FileSystemRights]'DeleteSubdirectoriesAndFiles,Delete,ChangePermissions,TakeOwnership'
# Recognize inherited Windows servicing authority only on directories of the
# verified program tree, with an unbroken inherited chain to its trusted parent.
# Never accept an explicit servicing writer here, a data-root ACE, or a file ACE.
function Test-InheritedProgramServicing([string]$path,[string]$programRoot,$rule){
    $sid='S-1-5-80-956008885-3418522649-1831038044-1853292631-2271478464'
    $path=Full $path;$programRoot=Full $programRoot
    if((!(Same $path $programRoot))-and!$path.StartsWith($programRoot+'\',[StringComparison]::OrdinalIgnoreCase)){return $false}
    if(-not$rule.IsInherited-or$rule.AccessControlType-ne'Allow'-or$rule.IdentityReference.Value-ne$sid){return $false}
    $full=[Security.AccessControl.FileSystemRights]::FullControl
    $sections=[Security.AccessControl.AccessControlSections]'Owner,Access'
    for($q=$path;$q;){
        $attr=Attr $q
        if(($attr-band[IO.FileAttributes]::Directory)-eq0-or($attr-band[IO.FileAttributes]::ReparsePoint)-ne0){return $false}
        $acl=[IO.Directory]::GetAccessControl($q,$sections)
        if(-not$acl.AreAccessRulesCanonical-or$acl.GetOwner([Security.Principal.SecurityIdentifier]).Value-notin$trusted-or$acl.AreAccessRulesProtected){return $false}
        $inheritedFull=$false
        foreach($ace in $acl.GetAccessRules($true,$true,[Security.Principal.SecurityIdentifier])){
            if($ace.AccessControlType-ne'Allow'){continue}
            $id=$ace.IdentityReference.Value
            if($id-eq$sid){
                if(-not$ace.IsInherited){return $false}
                if(($ace.PropagationFlags-band[Security.AccessControl.PropagationFlags]::InheritOnly)-eq0-and($ace.FileSystemRights-band$full)-eq$full){$inheritedFull=$true}
            }elseif($id-notin$trusted-and($ace.PropagationFlags-band[Security.AccessControl.PropagationFlags]::InheritOnly)-eq0-and($ace.FileSystemRights-band$write)-ne0){return $false}
        }
        if(!$inheritedFull){return $false}
        $parent=[IO.Path]::GetDirectoryName($q)
        if(!$parent){return $false}
        if(Same $q $programRoot){
            $acl=[IO.Directory]::GetAccessControl($parent,$sections)
            if(-not$acl.AreAccessRulesCanonical-or$acl.GetOwner([Security.Principal.SecurityIdentifier]).Value-ne$sid){return $false}
            foreach($ace in $acl.GetAccessRules($true,$true,[Security.Principal.SecurityIdentifier])){
                if($ace.AccessControlType-eq'Allow'-and$ace.IdentityReference.Value-eq$sid-and($ace.PropagationFlags-band[Security.AccessControl.PropagationFlags]::InheritOnly)-eq0-and($ace.FileSystemRights-band$full)-eq$full){return $true}
            }
            return $false
        }
        $q=$parent
    }
    return $false
}
function AssertAcl([string]$p,[bool]$ancestor=$false){
 $directory=((Attr $p)-band[IO.FileAttributes]::Directory)-ne0
 $sections=[Security.AccessControl.AccessControlSections]'Owner,Group,Access'
 $acl=if($directory){[IO.Directory]::GetAccessControl($p,$sections)}else{[IO.File]::GetAccessControl($p,$sections)}
 $allow=if($ancestor){$ancestors}else{$trusted}
 $mask=if($ancestor){$replace}else{$write}
 Need ($acl.GetOwner([Security.Principal.SecurityIdentifier]).Value-in$allow -and $acl.AreAccessRulesCanonical) 'RECOVERY_ACL_OWNER_UNQUALIFIED'
 foreach($rule in $acl.GetAccessRules($true,$true,[Security.Principal.SecurityIdentifier])){
  if($rule.AccessControlType-eq'Allow' -and $rule.IdentityReference.Value-notin$allow -and ($rule.PropagationFlags-band[Security.AccessControl.PropagationFlags]::InheritOnly)-eq0){
   Need ((($rule.FileSystemRights-band$mask)-eq0)-or(-not$ancestor-and(Test-InheritedProgramServicing $p $install $rule))) 'RECOVERY_ACL_UNTRUSTED_WRITER'
  }
 }
}
function AssertProtected([string]$p){
 AssertLocalPath $p;AssertAcl $p
 for($q=[IO.Path]::GetDirectoryName((Full $p));$q;){
  AssertAcl $q $true
  $next=[IO.Path]::GetDirectoryName($q);if(!$next-or$next-eq$q){break};$q=$next
 }
}
$plan=ReadJson $PlanFile
$install=Full ([string]$plan.install_root)
$data=Full ([string]$plan.data_root)
$defaultData=Full (Join-Path ([Environment]::GetFolderPath('CommonApplicationData')) 'SOKNA')
Need ((!(Same $install $data))-and!$install.StartsWith($data+'\',[StringComparison]::OrdinalIgnoreCase)-and!$data.StartsWith($install+'\',[StringComparison]::OrdinalIgnoreCase)) 'RECOVERY_ROOT_OVERLAP'
Need ($plan.format-eq'sokna-windows-install-plan-v3' -and [int]$plan.schema_version-eq3 -and $plan.mode-eq'rebind') 'RECOVERY_PLAN_FORMAT'
Need ((Same $plan.install_root $install)-and(Same $plan.shell_root $install)-and(Same $plan.data_root $data)-and(Same $PSScriptRoot $install)) 'RECOVERY_OWNED_ROOT_REQUIRED'
$tx=Split-Path -Parent (Full $PlanFile)
Need ((Same $tx (Join-Path $data ('Installer\logs\'+$plan.transaction_id)))) 'RECOVERY_TRANSACTION_ROOT'
$rows=@($plan.components)
Need ($rows.Count-eq5 -and @($rows.component_id|Select-Object -Unique).Count-eq5 -and @($rows|Where-Object action -notin @('KEEP','REBIND')).Count-eq0) 'RECOVERY_PLAN_SCOPE'
$result=Join-Path $tx 'install-result.json'
$script:created=[Collections.Generic.List[object]]::new()
$script:checked=@()
$script:phase='MUTEX_ACQUIRE'
$script:componentId='-'
$script:diagnostic=$null
function RecoveryDiagnostic([System.Management.Automation.ErrorRecord]$record){
 # Never serialize ErrorRecord, InvocationInfo, target objects or exception text.
 $type=$record.Exception.GetType().FullName
 if($type-notmatch'^[A-Za-z][A-Za-z0-9_.]{0,159}$'){$type='UnknownException'}
 $id=[string]$record.FullyQualifiedErrorId
 $parts=$id.Split(',')
 $safeIds=@('MethodInvocationException','PropertyNotFoundStrict','VariableIsUndefined','ParameterBindingException','ParameterArgumentValidationError','CommandNotFoundException','InvalidOperation','InvalidArgument','UnauthorizedAccessException','AccessDenied','ObjectNotFound','PathNotFound','ItemNotFound','RuntimeException','InvalidCastException','InvalidOperationException','CannotConvertArgumentNoMessage','ArgumentTransformationMetadataException','InvalidOperationException','InvalidOperation','CimException','NoMatchingEventsFound','Win32Exception','ParameterBindingValidationException','NamedParameterNotFound','AmbiguousParameterSet','TypeNotFound')
 $safeId='UNCLASSIFIED'
 if($parts[0]-in$safeIds){$safeId=$parts[0]}
 elseif($parts[0]-match'^RECOVERY_[A-Z0-9_]{1,100}$'){$safeId=$parts[0]}
 if($parts.Count-eq2 -and $parts[1]-match'^Microsoft\.PowerShell\.Commands\.[A-Za-z]{1,80}$'){$safeId+=','+$parts[1]}
 return [ordered]@{phase=$script:phase;component_id=$script:componentId;exception_type=$type;error_id=$safeId;script_line=[int]$record.InvocationInfo.ScriptLineNumber;checked_count=$script:checked.Count;created_count=$script:created.Count}
}
function Receipt([string]$status,[int]$code,[string]$summary,[bool]$rollback){
 [ordered]@{format='sokna-install-result-v1';transaction_id=$plan.transaction_id;correlation_id=$plan.correlation_id;completed_at_utc=[DateTime]::UtcNow.ToString('o');status=$status;exit_code=$code;summary=$summary;failed_component=$(if($code){$script:componentId}else{'-'});failed_phase=$(if($code){$script:phase}else{'-'});diagnostic=$script:diagnostic;rollback_complete=$rollback;reboot_required=$false;components=$script:checked;registration_only=$true;service_activation_performed=$false;binary_replacement=$false;state_replacement=$false;field_accepted=$false}|ConvertTo-Json -Depth 10|Set-Content -LiteralPath $result -Encoding UTF8
}
# Exact accepted C51 component bytes; the recovered files cannot authorize
# themselves through a copied manifest or a caller-provided version label.
$pins=[ordered]@{
 'Runtime/SoknaRuntimeService.exe'='514772f637aaee832c4f1e03ce3ecbf5dabad7c0e041863ed4d5da9f95ad28ca'
 'Maintenance/App/aspnetcorev2_inprocess.dll'='ee34b6502773db17be67b7e30e3692723b811bdcef8c0b357031a7c3392f458a'
 'Maintenance/App/SoknaMaintenanceSupervisor.exe'='357d2dfd9b40c3925a8143d1f476f476efed56a658125788794b9e3713170001'
 'Maintenance/App/SoknaMaintenanceSupervisor.staticwebassets.endpoints.json'='c1686417e8d5c31bba969f12b6f3d2b35e6609adb5ca42f212261a3a02771aac'
 'Maintenance/App/SoknaMaintenanceUpdateEngine.exe'='e781be1e8d4cd5c1d3036f11bf6f2d14a30b291e1dcd678667c1eda63db64a04'
 'Maintenance/App/web.config'='36250b9d006f6374eb1d0993211bb54603b6d38a14ea0437f10705bc86f24d75'
 'Maintenance/Recovery/SoknaMaintenanceRecoveryConsole.exe'='9de81a7d36470692249967dd92dcdad9dc2d45ccf8c41e32f60a12f1f19f2024'
 'PrintAgent/component-manifest.json'='18e6c8c3d9127885f0c40348eccdac644fc7da44d3fb6293762f3926258faf4c'
 'PrintAgent/Service/e_sqlite3.dll'='b7385d722c83fb52142a00477a726723745916d22a555711ee89834c1111fb2e'
 'PrintAgent/Service/packages.lock.json'='c79f29ff36fca1b1597fc64df6fd3796b71b69d96a9b5f91f8cc453a57955894'
 'PrintAgent/Service/Sokna.PrintAgent.Service.exe'='22b35ade1053dc5b3b9e9a8cf10c0897c4f5b6ffb536d6a160f6ba1cc7370995'
 'PrintAgent/Worker/e_sqlite3.dll'='b7385d722c83fb52142a00477a726723745916d22a555711ee89834c1111fb2e'
 'PrintAgent/Worker/Fonts/OFL.txt'='e6f4ce7b6c830d5a25a4f8ac777c267cd7d3c180bc2a7150ca57cbb9b280c4b7'
 'PrintAgent/Worker/Fonts/Vazirmatn-Bold.ttf'='f635fdbea28f265de395ba83b4b1570dcf2f58d13c65469e61903b1c2d2ae723'
 'PrintAgent/Worker/Fonts/Vazirmatn-Regular.ttf'='b69fd4c680b8f3f225feabcc655a2c585d97627b8f5f5c0f9985e894069f3a56'
 'PrintAgent/Worker/Sokna.PrintAgent.Worker.exe'='6363bd24aeee396efeda150954e17f496024451e256bfa850002386dc1e7c419'
}
$cfg=Join-Path $data 'runtime\runtime-config.json'
$components=@(
 @{id='runtime';relative='Runtime/SoknaRuntimeService.exe';version='1.0.7';service='SoknaRuntime';display='SOKNA Runtime'}
 @{id='print-agent';relative='PrintAgent/Service/Sokna.PrintAgent.Service.exe';version='6.2.13';service='SoknaPrintWorker';display='SOKNA Print Worker'}
 @{id='maintenance';relative='Maintenance/App/SoknaMaintenanceSupervisor.exe';version='0.3.31';service='SoknaMaintenanceSupervisor';display='SOKNA Maintenance Supervisor'}
 @{id='maintenance-update-engine';relative='Maintenance/App/SoknaMaintenanceUpdateEngine.exe';version='0.3.31';service='';display=''}
 @{id='maintenance-recovery-console';relative='Maintenance/Recovery/SoknaMaintenanceRecoveryConsole.exe';version='0.1.7';service='';display=''}
)
function Command($component){
 $exe=Join-Path $install ($component.relative.Replace('/','\'))
 $cmd='"'+$exe+'"'
 if($component.id-eq'runtime'){$cmd+=' --config "'+$cfg+'"'}
 if($component.id-eq'maintenance'-and!(Same $data $defaultData)){$cmd+=' --data-root "'+(Join-Path $data 'Maintenance')+'"'}
 return $cmd
}
function Service([string]$name){Get-CimInstance Win32_Service -Filter ("Name='"+$name+"'") -ErrorAction Stop}
function AssertTree {
 AssertProtected $install
 $seen=@{}
 foreach($top in @('Runtime','PrintAgent','Maintenance\App','Maintenance\Recovery')){
  AssertProtected (Join-Path $install $top)
  $stack=[Collections.Generic.Stack[string]]::new();$stack.Push((Join-Path $install $top))
  while($stack.Count){
   $p=$stack.Pop();Need (((Attr $p)-band[IO.FileAttributes]::ReparsePoint)-eq0) 'RECOVERY_COMPONENT_REPARSE'
   AssertAcl $p
   if((Attr $p)-band[IO.FileAttributes]::Directory){foreach($child in [IO.Directory]::EnumerateFileSystemEntries($p)){$stack.Push($child)};continue}
   $rel=$p.Substring($install.Length+1).Replace('\','/')
   Need ($pins.Contains($rel)-and!$seen.ContainsKey($rel)) 'RECOVERY_UNRECOGNIZED_FILE'
   Need ((Sha $p)-ceq$pins[$rel]) 'RECOVERY_COMPONENT_HASH_MISMATCH'
   $seen[$rel]=$true
  }
 }
 Need ($seen.Count-eq$pins.Count) 'RECOVERY_COMPONENT_TREE_INCOMPLETE'
}
$statePath=Join-Path $data 'setup\windows-services-state.json'
$stateFiles=@{}
function AssertState {
 AssertProtected $statePath
 $s=ReadJson $statePath
 Need ($s.format-in@('sokna-windows-services-install-state-v1','sokna-windows-services-install-state-v2') -and $s.package_owner-eq'windows-services-packaging' -and $s.package_version-in@('1.1.30','1.1.31','1.1.32','1.1.33','1.1.34') -and (Same $s.install_root $install) -and(Same $s.data_root $data)) 'RECOVERY_RETAINED_STATE_IDENTITY'
 Need ($s.paired-is[bool]) 'RECOVERY_PAIRING_STATE_UNVERIFIED'
 if($s.PSObject.Properties.Name-contains'pairing_phase'){Need ($s.pairing_phase-in@('','confirmed')-and($s.pairing_phase-ne'confirmed'-or$s.paired)) 'RECOVERY_PAIRING_STATE_UNVERIFIED'}
 if($s.PSObject.Properties.Name-contains'pending_pairing_id'){Need (![string]$s.pending_pairing_id) 'RECOVERY_PAIRING_STATE_UNVERIFIED'}
 $check=@($statePath)
 foreach($name in @('web-adapter.key','recovery-console.key','engine-delegation.key')){
  $key=Join-Path $data ('Maintenance\secrets\'+$name)
  AssertProtected $key
  Need ([Convert]::FromBase64String([IO.File]::ReadAllText($key).Trim()).Length-eq32) 'RECOVERY_MAINTENANCE_KEY_INVALID'
  $check+=@($key)
 }
 if([bool]$s.paired){
  $check+=@($cfg,(Join-Path $data 'runtime\runtime-token.private'),(Join-Path $data 'runtime\local-token.private'),(Join-Path $data 'print-worker\config.json'),(Join-Path $data 'print-worker\secret.dat'),(Join-Path $data 'print-worker\queue.db'))
  $runtime=ReadJson $cfg
  $url=$null
  Need ([Uri]::TryCreate([string]$runtime.localBaseUrl,[UriKind]::Absolute,[ref]$url)-and$url.IsLoopback-and$url.AbsolutePath-eq'/'-and$url.Scheme-in@('http','https')-and!$url.UserInfo-and!$url.Query-and!$url.Fragment) 'RECOVERY_RUNTIME_ORIGIN'
  Need ((Same $runtime.runtimeTokenFile (Join-Path $data 'runtime\runtime-token.private'))-and(Same $runtime.localTokenFile (Join-Path $data 'runtime\local-token.private'))-and(Same $runtime.dataRoot (Join-Path $data 'runtime\state'))-and$runtime.printAgentServiceName-eq'SoknaPrintWorker') 'RECOVERY_RUNTIME_PATH_IDENTITY'
 }
 foreach($p in $check){AssertProtected $p;$hash=Sha $p;if($stateFiles.ContainsKey($p)){Need ($stateFiles[$p]-ceq$hash) 'RECOVERY_STATE_CHANGED'}else{$stateFiles[$p]=$hash}}
 # A custom root must retain a real 64-bit machine registry override.
 $proof=$false
 foreach($view in @([Microsoft.Win32.RegistryView]::Registry64,[Microsoft.Win32.RegistryView]::Registry32)){
  $hive=[Microsoft.Win32.RegistryKey]::OpenBaseKey([Microsoft.Win32.RegistryHive]::LocalMachine,$view)
  try{foreach($key in @('SOFTWARE\Sokna\Local\PrintWorker','SOFTWARE\Sokna\PrintAgent')){
   $k=$hive.OpenSubKey($key);if($null-eq$k){continue}
   try{$v=[string]$k.GetValue('DataRoot');if($v){Need (Same $v (Join-Path $data 'print-worker')) 'RECOVERY_PRINT_DATA_ROOT_CONFLICT';if($view-eq[Microsoft.Win32.RegistryView]::Registry64){$proof=$true}}}finally{$k.Dispose()}
  }}finally{$hive.Dispose()}
 }
 foreach($n in @('SOKNA_PRINT_WORKER_DATA_ROOT','SOKNA_PRINT_AGENT_DATA_ROOT')){
  $v=[Environment]::GetEnvironmentVariable($n,'Machine');if($v){Need (Same $v (Join-Path $data 'print-worker')) 'RECOVERY_PRINT_DATA_ROOT_CONFLICT'}
 }
 Need ((Same $data $defaultData)-or$proof) 'RECOVERY_PRINT_DATA_ROOT_UNPROVEN'
}
$mutex=[Threading.Mutex]::new($false,'Global\SOKNA.WindowsServices.RegistrationRecovery')
$locked=$false
try {
 $locked=$mutex.WaitOne(0);Need $locked 'RECOVERY_ALREADY_RUNNING'
 $script:phase='INITIAL_TREE';AssertTree
 $script:phase='INITIAL_STATE';AssertState
 $script:phase='INBOX_CIM_MODULE'
 # This module is part of Windows PowerShell; resolve only the installed
 # inbox manifest, never a caller-controlled PSModulePath entry.
 $cimManifest=Join-Path $PSHOME 'Modules\CimCmdlets\CimCmdlets.psd1'
 Need ([IO.File]::Exists($cimManifest)) 'RECOVERY_INBOX_CIM_MODULE_MISSING'
 Import-Module -Name $cimManifest -ErrorAction Stop
 $script:phase='LEGACY_SERVICE_PROBE'
 Need ($null-eq(Service 'SoknaPrintAgent6')) 'RECOVERY_LEGACY_SERVICE_PRESENT'
 $missing=@()
 foreach($component in $components){
  $script:componentId=$component.id;$script:phase='COMPONENT_PLAN_ROW'
  $row=@($rows|Where-Object component_id -eq $component.id);Need ($row.Count-eq1) 'RECOVERY_PLAN_COMPONENTS'
  $script:phase='COMPONENT_IDENTITY'
  $exe=Join-Path $install ($component.relative.Replace('/','\'))
  Need (([Diagnostics.FileVersionInfo]::GetVersionInfo($exe).FileVersion)-ceq($component.version+'.0') -and $row[0].installed_sha256-ceq$pins[$component.relative] -and $row[0].target_sha256-ceq$pins[$component.relative] -and $row[0].current_version-ceq$component.version -and $row[0].target_version-ceq$component.version) 'RECOVERY_EXACT_VERSION_OR_PLAN_DRIFT'
  $action='KEEP'
  if($component.service){
   $script:phase='COMPONENT_SCM_PROBE'
   $s=Service $component.service
   $reg='HKLM:\SYSTEM\CurrentControlSet\Services\'+$component.service
   if($null-eq$s){Need (!(Test-Path -LiteralPath $reg)) 'RECOVERY_SCM_REGISTRY_CONFLICT';$action='REBIND';$missing+=@($component)}
   else{Need ($s.PathName-ceq(Command $component)-and$s.StartName-eq'LocalSystem'-and$s.State-eq'Stopped') 'RECOVERY_EXISTING_SERVICE_NOT_QUIESCENT_OR_FOREIGN'}
  }
  $script:phase='COMPONENT_ACTION'
  Need ($row[0].action-ceq$action) 'RECOVERY_SCM_PLAN_CHANGED'
  $script:checked+=@([ordered]@{component_id=$component.id;action=$action;current_version=$component.version;target_version=$component.version;before_sha256=$pins[$component.relative];target_sha256=$pins[$component.relative]})
 }
 $script:componentId='-';$script:phase='MISSING_COUNT'
 Need ($missing.Count-gt0) 'RECOVERY_NO_MISSING_REGISTRATION'
 # No in-flight owned process, even if a service registration was lost.
 $script:phase='OWNED_PROCESS_PROBE'
 $owned=@(Get-CimInstance Win32_Process -ErrorAction Stop|Where-Object{$_.ExecutablePath -and ([string]$_.ExecutablePath).StartsWith($install+'\',[StringComparison]::OrdinalIgnoreCase) -and ([string]$_.ExecutablePath).Substring($install.Length+1) -match '^(Runtime|PrintAgent|Maintenance)\\'})
 Need ($owned.Count-eq0) 'RECOVERY_OWNED_PROCESS_RUNNING'
 $script:phase='PRECOMMIT_TREE';AssertTree
 $script:phase='PRECOMMIT_STATE';AssertState
 foreach($component in $missing){
  $script:componentId=$component.id;$script:phase='SCM_PRECREATE'
  Need ($null-eq(Service $component.service)) 'RECOVERY_SERVICE_ARRIVED'
  $script:phase='SCM_CREATE'
  New-Service -Name $component.service -BinaryPathName (Command $component) -DisplayName $component.display -StartupType Manual -ErrorAction Stop|Out-Null
  $script:created.Add($component)
  $script:phase='SCM_READBACK'
  $s=Service $component.service
  Need ($s.PathName-ceq(Command $component)-and$s.StartName-eq'LocalSystem'-and$s.State-eq'Stopped'-and$s.StartMode-eq'Manual') 'RECOVERY_REGISTRATION_READBACK'
 }
 $script:componentId='-';$script:phase='POSTCOMMIT_TREE';AssertTree
 $script:phase='POSTCOMMIT_STATE';AssertState
 $script:phase='RECEIPT'
 Receipt 'completed' 0 'Exact retained component registrations restored; all recovered services remain stopped pending activation and recovery checks.' $false
 exit 0
}catch{
 $script:diagnostic=RecoveryDiagnostic $_
 $code=[string]$_.Exception.Message
 if($code-notmatch'^RECOVERY_[A-Z0-9_]+$'){$code='RECOVERY_EXECUTION_FAILED'}
 $rollback=$true
 for($i=$script:created.Count-1;$i-ge0;$i--){
  $component=$script:created[$i]
  try{
   $s=Service $component.service
   Need ($null-ne$s-and$s.PathName-ceq(Command $component)-and$s.State-eq'Stopped') 'RECOVERY_ROLLBACK_OWNERSHIP'
   & "$env:SystemRoot\System32\sc.exe" delete $component.service|Out-Null
   Need ($LASTEXITCODE-eq0) 'RECOVERY_ROLLBACK_DELETE'
   for($k=0;$k-lt50-and$null-ne(Service $component.service);$k++){Start-Sleep -Milliseconds 100}
   Need ($null-eq(Service $component.service)) 'RECOVERY_ROLLBACK_READBACK'
  }catch{$rollback=$false}
 }
 Receipt 'failed' 2 $code $rollback
 Write-Error $code;exit 2
}finally{if($locked){$mutex.ReleaseMutex()};$mutex.Dispose()}
