param(
    [Parameter(Mandatory=$true,ParameterSetName='Pair')][string]$PlanFile,
    [Parameter(Mandatory=$true,ParameterSetName='Verify')][switch]$VerifyConfirmedState,
    [Parameter(Mandatory=$true,ParameterSetName='Verify')][string]$VerifyInstallRoot,
    [Parameter(Mandatory=$true,ParameterSetName='Verify')][string]$VerifyDataRoot,
    [Parameter(Mandatory=$true,ParameterSetName='Verify')][string]$VerifyPrintDataRoot,
    [Parameter(Mandatory=$true,ParameterSetName='Verify')][string]$VerifyWitnessSha
)
$ErrorActionPreference='Stop'
$RuntimeService='SoknaRuntime'
$PrintService='SoknaPrintWorker'
$script:recovery=$null

# The shipped GUI invokes the system Windows PowerShell, not pwsh.
# A caller can inherit the PowerShell 7 module path (C53/C82). Load the
# inbox Windows modules from this engine's own directory, never a caller-
# supplied or user-writable module path during an elevated transaction.
if($PSVersionTable.PSEdition-eq'Desktop'){
    $nativeModules=[IO.Path]::Combine($PSHOME,'Modules')
    $env:PSModulePath=$nativeModules
    try{
        foreach($module in @('Microsoft.PowerShell.Management','Microsoft.PowerShell.Utility','Microsoft.PowerShell.Security','CimCmdlets')){
            $manifest=[IO.Path]::Combine($nativeModules,$module,($module+'.psd1'))
            if(-not[IO.File]::Exists($manifest)){throw 'PAIRING_NATIVE_MODULE_MISSING'}
            Import-Module -Name $manifest -ErrorAction Stop
        }
        $null=Get-Command -Name Get-Acl -Module Microsoft.PowerShell.Security -ErrorAction Stop
        $null=Get-Command -Name Get-CimInstance -Module CimCmdlets -ErrorAction Stop
    }catch{throw 'PAIRING_NATIVE_MODULE_UNAVAILABLE'}
}

# This script is launched elevated from the Windows Services GUI. Keep the implementation
# console hidden; all user-visible status belongs to the Dashboard and logs remain intact.
try {
    if(-not('SoknaSupport.ConsoleWindow' -as [type])){
        Add-Type -TypeDefinition @'
using System;
using System.Runtime.InteropServices;
namespace SoknaSupport {
  public static class ConsoleWindow {
    [DllImport("kernel32.dll")] public static extern IntPtr GetConsoleWindow();
    [DllImport("user32.dll")] public static extern bool ShowWindow(IntPtr hWnd, int nCmdShow);
  }
}
'@ -Language CSharp -ErrorAction Stop
    }
    $console=[SoknaSupport.ConsoleWindow]::GetConsoleWindow()
    if($console-ne[IntPtr]::Zero){[void][SoknaSupport.ConsoleWindow]::ShowWindow($console,0)}
}catch{}

function Assert-Admin {
    $id=[Security.Principal.WindowsIdentity]::GetCurrent()
    $principal=New-Object Security.Principal.WindowsPrincipal($id)
    if(-not $principal.IsInRole([Security.Principal.WindowsBuiltInRole]::Administrator)){throw 'Administrator elevation is required.'}
}
function Test-FullyQualifiedPath([string]$path){
    if([string]::IsNullOrWhiteSpace($path)){return $false}
    try{
        $root=[IO.Path]::GetPathRoot($path)
        if([string]::IsNullOrWhiteSpace($root)){return $false}
        if($root -match '^[A-Za-z]:[\\/]'){return $true}
        if($root.StartsWith('\\')){return $true}
    }catch{return $false}
    return $false
}
function Full([string]$path,[string]$label){
    if(-not(Test-FullyQualifiedPath $path)){throw "$label must be an absolute path."}
    return [IO.Path]::GetFullPath($path)
}
function Is-LoopbackOrigin([string]$value){
    if($null-eq$value){$value=''}
    $uri=$null
    if(-not[Uri]::TryCreate($value.Trim(),[UriKind]::Absolute,[ref]$uri)){return $false}
    if(-not$uri.IsLoopback){return $false}
    if($uri.Scheme-ne'http'-and$uri.Scheme-ne'https'){return $false}
    if($uri.Port-lt1024-or$uri.Port-gt65535){return $false}
    if($uri.AbsolutePath-ne'/'-or-not[string]::IsNullOrEmpty($uri.Query)-or-not[string]::IsNullOrEmpty($uri.Fragment)-or-not[string]::IsNullOrEmpty($uri.UserInfo)){return $false}
    return $true
}
function Service-Image([string]$name){
    try{return [string](Get-ItemProperty -LiteralPath ("HKLM:\SYSTEM\CurrentControlSet\Services\"+$name) -ErrorAction Stop).ImagePath}catch{return ''}
}
function Normalize-CommandPath([string]$command){
    if($null-eq$command){$command=''}
    $value=$command.Trim()
    if($value.StartsWith('"')){
        $end=$value.IndexOf('"',1)
        if($end-gt1){return $value.Substring(1,$end-1)}
    }
    $space=$value.IndexOf(' ')
    if($space-gt0){return $value.Substring(0,$space)}
    return $value
}
function Stop-ServiceSafe([string]$name){
    $svc=Get-Service -Name $name -ErrorAction SilentlyContinue
    if(-not$svc){throw "Required service is not installed: $name"}
    try{
        if($svc.Status-ne'Stopped'){
            Stop-Service -Name $name -ErrorAction Stop
            $svc.WaitForStatus('Stopped',[TimeSpan]::FromSeconds(30))
        }
    }finally{$svc.Dispose()}
}
function Start-ServiceSafe([string]$name){
    $svc=Get-Service -Name $name -ErrorAction Stop
    try{
        if($svc.Status-ne'Running'){
            Start-Service -Name $name -ErrorAction Stop
            $svc.WaitForStatus('Running',[TimeSpan]::FromSeconds(20))
        }
    }finally{$svc.Dispose()}
}
function Write-Secret([string]$path,[string]$value){
    if([string]::IsNullOrWhiteSpace($value)-or$value.Length-lt32-or$value.Length-gt512){throw 'Pairing secret length is invalid.'}
    New-Item -ItemType Directory -Path ([IO.Path]::GetDirectoryName($path)) -Force|Out-Null
    [IO.File]::WriteAllText($path,$value,(New-Object Text.UTF8Encoding($false)))
    & icacls.exe $path /inheritance:r /grant:r '*S-1-5-18:(F)' '*S-1-5-32-544:(F)'|Out-Null
    if($LASTEXITCODE-ne0){throw 'PAIRING_CREDENTIAL_ACL_FAILED'}
}
function Write-PrivateJson([string]$path,[string]$json){
    New-Item -ItemType Directory -Path ([IO.Path]::GetDirectoryName($path)) -Force|Out-Null
    [IO.File]::WriteAllText($path,$json,(New-Object Text.UTF8Encoding($false)))
    & icacls.exe $path /inheritance:r /grant:r '*S-1-5-18:(F)' '*S-1-5-32-544:(F)'|Out-Null
    if($LASTEXITCODE-ne0){throw 'PAIRING_CREDENTIAL_ACL_FAILED'}
}
function Read-BytesOrNull([string]$path){if(Test-Path -LiteralPath $path -PathType Leaf){return [IO.File]::ReadAllBytes($path)};return $null}
function Restore-Bytes([string]$path,$bytes){
    if($null-eq$bytes){Remove-Item -LiteralPath $path -Force -ErrorAction SilentlyContinue;return}
    New-Item -ItemType Directory -Path ([IO.Path]::GetDirectoryName($path)) -Force|Out-Null
    [IO.File]::WriteAllBytes($path,[byte[]]$bytes)
}
function Post-Pairing([Uri]$endpoint,[string]$action,[string]$code){
    if($null-ne$script:recovery){return Invoke-RecoveryBridge $action @{code=$code}}
    $body=@{action=$action;pairing_code=$code}|ConvertTo-Json -Compress
    $headers=@{'X-Sokna-Windows-Services-Pairing'='1'}
    try{return Invoke-RestMethod -Method Post -Uri $endpoint -Headers $headers -ContentType 'application/json' -Body $body -MaximumRedirection 0 -TimeoutSec 12}
    catch{throw "Local Web pairing request failed ($action)."} 
}
# Confirm is idempotent on Local Web. A missing response does not imply
# that the server left the old Print Agent token in force.
function Confirm-Pairing([Uri]$endpoint,[string]$code,[string]$pairingId){
    for($attempt=1;$attempt -le 3;$attempt++){
        try{
            $response=Post-Pairing $endpoint 'confirm' $code
            if($response.success -eq $true -and $response.confirmed -eq $true -and [string]$response.pairing_id -ceq $pairingId){return $response}
        }catch{}
        if($attempt -lt 3){Start-Sleep -Seconds 1}
    }
    throw 'PAIRING_CONFIRM_NOT_VERIFIED: services remain stopped; reconnect to the same agent.'
}
function Get-StartupSnapshot([string]$name){
    $p=Get-ItemProperty -LiteralPath ("HKLM:\SYSTEM\CurrentControlSet\Services\"+$name) -ErrorAction Stop
    if([int]$p.Start -notin @(2,3,4)){throw "Unsupported startup type: $name"}
    return @{Start=[int]$p.Start;Delayed=[int]$p.DelayedAutoStart}
}
function Restore-Startup([string]$name,$snapshot){
    $mode=switch($snapshot.Start){2{'Automatic'} 3{'Manual'} 4{'Disabled'} default{throw 'Invalid startup snapshot.'}}
    Set-Service -Name $name -StartupType $mode -ErrorAction Stop
    if($snapshot.Start -eq 2){
        Set-ItemProperty -LiteralPath ("HKLM:\SYSTEM\CurrentControlSet\Services\"+$name) -Name DelayedAutoStart -Type DWord -Value $snapshot.Delayed -Force -ErrorAction Stop
    }
}
# Reconcile persisted local state before the irreversible server exchange.
# A prior in-flight pairing needs the original durable recovery path, not a new
# ticket. Refusal here preserves the original state, tokens and SCM policy.
function Read-PairingAdmission([string]$path,[string]$install,[string]$data,[string]$printDataRoot,[switch]$AllowCheckpoint){
    $state=[ordered]@{}
    if(-not(Test-Path -LiteralPath $path)){return ,$state}
    if(-not(Test-Path -LiteralPath $path -PathType Leaf)){throw 'PAIRING_STATE_INVALID'}
    try{
        $obj=Get-Content -LiteralPath $path -Raw -ErrorAction Stop|ConvertFrom-Json -ErrorAction Stop
        if($null-eq$obj -or $obj -isnot [pscustomobject]){throw 'invalid object'}
        foreach($p in $obj.PSObject.Properties){$state[$p.Name]=$p.Value}
    }catch{throw 'PAIRING_STATE_INVALID'}
    if([string]$state['format']-cnotin@('sokna-windows-services-install-state-v1','sokna-windows-services-install-state-v2')){throw 'PAIRING_STATE_INVALID'}
    if([string]$state['package_owner']-cne'windows-services-packaging'){throw 'PAIRING_STATE_OWNER_MISMATCH'}
    if($state['paired'] -isnot [bool]){throw 'PAIRING_STATE_INVALID'}
    foreach($check in @(@('install_root',$install),@('data_root',$data))){
        $recorded=[string]$state[$check[0]]
        if([string]::IsNullOrWhiteSpace($recorded)){throw 'PAIRING_STATE_ROOT_MISMATCH'}
        if(-not([IO.Path]::GetFullPath($recorded).Equals([IO.Path]::GetFullPath([string]$check[1]),[StringComparison]::OrdinalIgnoreCase))){throw 'PAIRING_STATE_ROOT_MISMATCH'}
    }
    if([string]$state['print_data_root'] -and -not([IO.Path]::GetFullPath([string]$state['print_data_root']).Equals([IO.Path]::GetFullPath($printDataRoot),[StringComparison]::OrdinalIgnoreCase))){throw 'PAIRING_STATE_PRINT_ROOT_MISMATCH'}
    $phase=[string]$state['pairing_phase']
    $pending=[string]$state['pending_pairing_id']
    if($pending -or $phase -in @('credentials_pending','confirm_pending','confirm_unknown','confirmed_start_pending')){
        if($AllowCheckpoint-and$state['paired']-eq$false-and$pending-match'^wsp-[a-f0-9]{24}$'-and$phase-in@('credentials_pending','confirm_pending','confirm_unknown','confirmed_start_pending')){return ,$state}
        throw 'PAIRING_RECOVERY_REQUIRED_BEFORE_EXCHANGE'
    }
    if($phase -notin @('','confirmed') -or ($phase -eq 'confirmed' -and -not $state['paired'])){throw 'PAIRING_STATE_INVALID'}
    return ,$state
}

# Serialise privileged Pairing processes machine-wide, including different
# plan/data roots. This gate does not replace the durable recovery journal.
function Enter-PairingGate([string]$name='Global\SoknaWindowsServicesPairingV1'){
    $security=[System.Security.AccessControl.MutexSecurity]::new()
    foreach($sid in @('S-1-5-18','S-1-5-32-544')){
        $identity=[System.Security.Principal.SecurityIdentifier]::new($sid)
        $rule=[System.Security.AccessControl.MutexAccessRule]::new($identity,[System.Security.AccessControl.MutexRights]::FullControl,[System.Security.AccessControl.AccessControlType]::Allow)
        $security.AddAccessRule($rule)
    }
    $created=$false
    $gate=[System.Threading.Mutex]::new($false,$name,[ref]$created,$security)
    try{
        try{$owned=$gate.WaitOne(0)}catch [System.Threading.AbandonedMutexException]{
            $gate.ReleaseMutex()
            throw 'PAIRING_GATE_ABANDONED_RECOVERY_REQUIRED'
        }
        if(-not$owned){throw 'PAIRING_CONCURRENT_OPERATION'}
        return $gate
    }catch{$gate.Dispose();throw}
}
function Exit-PairingGate($gate){
    if($null-ne$gate){try{$gate.ReleaseMutex()}finally{$gate.Dispose()}}
}
# On a fresh install the first durable credentials_pending marker must
# already satisfy the same format/owner/root checks as any other marker.
function Initialize-PairingIdentity($state,[string]$install,[string]$data,[string]$printDataRoot){
    # The existing lifecycle installer writes v2 with component and transaction
    # receipts; pairing must preserve that format and all unrelated fields.
    if(-not$state['format']){$state['format']='sokna-windows-services-install-state-v1'}
    $state['package_owner']='windows-services-packaging'
    $state['install_root']=$install
    $state['data_root']=$data
    $state['print_data_root']=$printDataRoot
}

# Same-machine protected transaction, from before Exchange through Confirm.
# Earlier legacy/pending operations without this proof still fail closed.
function Assert-PairingLocalPath([string]$path){
    $full=[IO.Path]::GetFullPath($path)
    if($full-notmatch'^[A-Za-z]:\\'){throw 'PAIRING_LOCAL_PATH_REQUIRED'}
    $p=$full
    while($p){
        if(Test-Path -LiteralPath $p){
            $attr=[IO.File]::GetAttributes($p)
            if(($attr-band[IO.FileAttributes]::ReparsePoint)-or($attr-band[IO.FileAttributes]::Device)){throw 'PAIRING_REPARSE_REFUSED'}
        }
        $parent=[IO.Path]::GetDirectoryName($p)
        if($parent-eq$p){break};$p=$parent
    }
}
function Assert-PairingPrivateAcl([string]$path,[bool]$directory){
    Assert-PairingLocalPath $path
    $acl=Get-Acl -LiteralPath $path -ErrorAction Stop
    if($directory-and-not$acl.AreAccessRulesProtected){throw 'PAIRING_PRIVATE_ACL_REQUIRED'}
    $owner=$acl.GetOwner([Security.Principal.SecurityIdentifier]).Value
    if($owner-notin@('S-1-5-18','S-1-5-32-544')){throw 'PAIRING_PRIVATE_OWNER_REQUIRED'}
    foreach($rule in $acl.GetAccessRules($true,$true,[Security.Principal.SecurityIdentifier])){
        if($rule.AccessControlType-eq[Security.AccessControl.AccessControlType]::Allow-and$rule.IdentityReference.Value-notin@('S-1-5-18','S-1-5-32-544')){throw 'PAIRING_PRIVATE_ACL_UNTRUSTED'}
    }
}
function Open-PairingPrivateDirectory([string]$path){
    Assert-PairingLocalPath $path
    if(-not(Test-Path -LiteralPath $path)){
        $acl=[Security.AccessControl.DirectorySecurity]::new()
        $acl.SetAccessRuleProtection($true,$false)
        $acl.SetOwner([Security.Principal.SecurityIdentifier]::new('S-1-5-32-544'))
        foreach($sid in @('S-1-5-18','S-1-5-32-544')){
            $rule=[Security.AccessControl.FileSystemAccessRule]::new([Security.Principal.SecurityIdentifier]::new($sid),[Security.AccessControl.FileSystemRights]::FullControl,([Security.AccessControl.InheritanceFlags]::ContainerInherit-bor[Security.AccessControl.InheritanceFlags]::ObjectInherit),[Security.AccessControl.PropagationFlags]::None,[Security.AccessControl.AccessControlType]::Allow)
            $acl.AddAccessRule($rule)
        }
        [void][IO.Directory]::CreateDirectory($path,$acl)
    }
    if(-not(Test-Path -LiteralPath $path -PathType Container)){throw 'PAIRING_PRIVATE_DIRECTORY_REQUIRED'}
    Assert-PairingPrivateAcl $path $true
}
# Pairing may not provision an Agent using a different configured data root.
# Match the current AgentPaths contract; never change environment/registry here.
function Assert-PairingPrintRoot([string]$expected,[string]$defaultRoot,[string[]]$overrides){
    Assert-PairingLocalPath $expected
    $seen=$false
    foreach($raw in @($overrides)){
        if([string]::IsNullOrWhiteSpace($raw)){continue}
        $value=[Environment]::ExpandEnvironmentVariables($raw.Trim())
        Assert-PairingLocalPath $value
        if(-not([IO.Path]::GetFullPath($value).TrimEnd('\')).Equals([IO.Path]::GetFullPath($expected).TrimEnd('\'),[StringComparison]::OrdinalIgnoreCase)){throw 'PAIRING_PRINT_DATA_ROOT_CONFLICT'}
        $seen=$true
    }
    if(-not$seen-and-not([IO.Path]::GetFullPath($defaultRoot).TrimEnd('\')).Equals([IO.Path]::GetFullPath($expected).TrimEnd('\'),[StringComparison]::OrdinalIgnoreCase)){throw 'PAIRING_PRINT_DATA_ROOT_UNPROVEN'}
}
function Assert-PairingServiceBindings([string]$runtimeExe,[string]$runtimeConfig,[string]$printExe,[string]$printRoot){
    $runtime=Get-ItemProperty -LiteralPath 'HKLM:\SYSTEM\CurrentControlSet\Services\SoknaRuntime' -ErrorAction Stop
    $print=Get-ItemProperty -LiteralPath 'HKLM:\SYSTEM\CurrentControlSet\Services\SoknaPrintWorker' -ErrorAction Stop
    $expectedRuntime='"'+$runtimeExe+'" --config "'+$runtimeConfig+'"'
    $expectedPrint='"'+$printExe+'"'
    if(-not([string]$runtime.ImagePath).Trim().Equals($expectedRuntime,[StringComparison]::OrdinalIgnoreCase)-or-not([string]$print.ImagePath).Trim().Equals($expectedPrint,[StringComparison]::OrdinalIgnoreCase)){throw 'PAIRING_SCM_BINDING_MISMATCH'}
    foreach($svc in @($runtime,$print)){
        if([string]$svc.ObjectName-notin@('LocalSystem','NT AUTHORITY\SYSTEM')){throw 'PAIRING_SCM_ACCOUNT_UNSUPPORTED'}
    }
    $names=@('SOKNA_PRINT_WORKER_DATA_ROOT','SOKNA_PRINT_AGENT_DATA_ROOT')
    $values=@()
    foreach($name in $names){
        foreach($scope in @('Process','Machine')){$values+=@([Environment]::GetEnvironmentVariable($name,$scope))}
        foreach($entry in @($print.Environment)){if(([string]$entry).StartsWith($name+'=',[StringComparison]::OrdinalIgnoreCase)){$values+=@(([string]$entry).Substring($name.Length+1))}}
    }
    foreach($key in @('HKLM:\SOFTWARE\Sokna\Local\PrintWorker','HKLM:\SOFTWARE\Sokna\PrintAgent')){
        if(Test-Path -LiteralPath $key){$values+=@((Get-Item -LiteralPath $key).GetValue('DataRoot'))}
    }
    $default=Join-Path ([Environment]::GetFolderPath('CommonApplicationData')) 'SOKNA\print-worker'
    Assert-PairingPrintRoot $printRoot $default $values
    # A custom root must be shared by service and provisioner, not just an
    # inherited process variable that disappears when SCM starts the service.
    if(-not([IO.Path]::GetFullPath($default).TrimEnd('\')).Equals([IO.Path]::GetFullPath($printRoot).TrimEnd('\'),[StringComparison]::OrdinalIgnoreCase)){
        $persistent=@()
        foreach($key in @('HKLM:\SOFTWARE\Sokna\Local\PrintWorker','HKLM:\SOFTWARE\Sokna\PrintAgent')){if(Test-Path -LiteralPath $key){$persistent+=@((Get-Item -LiteralPath $key).GetValue('DataRoot'))}}
        foreach($name in $names){$persistent+=@([Environment]::GetEnvironmentVariable($name,'Machine'))}
        Assert-PairingPrintRoot $printRoot $default $persistent
        # The provisioner actually resolves process environment then registry,
        # not service-specific or newly set machine variables.
        $provision=@()
        foreach($name in $names){$provision+=@([Environment]::GetEnvironmentVariable($name,'Process'))}
        foreach($key in @('HKLM:\SOFTWARE\Sokna\Local\PrintWorker','HKLM:\SOFTWARE\Sokna\PrintAgent')){if(Test-Path -LiteralPath $key){$provision+=@((Get-Item -LiteralPath $key).GetValue('DataRoot'))}}
        Assert-PairingPrintRoot $printRoot $default $provision
    }
}

function Assert-NoDisasterRecovery([string]$data,[string]$defaultData=(Join-Path ([Environment]::GetFolderPath('CommonApplicationData')) 'SOKNA')){
    foreach($root in @($data,$defaultData)|Select-Object -Unique){
        $path=Join-Path $root 'Installer\disaster-v1\current.json'
        Assert-PairingLocalPath $path
        # A file OR directory at the journal path blocks ordinary pairing.
        if(Test-Path -LiteralPath $path -ErrorAction Stop){throw 'DISASTER_RECOVERY_PENDING'}
    }
}
# Same trusted-owner and write/ancestor-replace checks as retained SCM rebind.
# Recognize only existing inherited Windows servicing authority at the exact
# program root; its verified parent already admits this system principal.
function Test-InheritedProgramServicing([string]$path,[string]$programRoot,$rule){
    $sid='S-1-5-80-956008885-3418522649-1831038044-1853292631-2271478464'
    if(-not$path.Equals($programRoot,[StringComparison]::OrdinalIgnoreCase)-or-not$rule.IsInherited-or$rule.AccessControlType-ne'Allow'-or$rule.IdentityReference.Value-ne$sid){return $false}
    $parent=[IO.Path]::GetDirectoryName($path)
    if(!$parent){return $false}
    $acl=[IO.Directory]::GetAccessControl($parent,[Security.AccessControl.AccessControlSections]'Owner,Access')
    if(-not$acl.AreAccessRulesCanonical-or$acl.GetOwner([Security.Principal.SecurityIdentifier]).Value-ne$sid){return $false}
    $full=[Security.AccessControl.FileSystemRights]::FullControl
    foreach($ace in $acl.GetAccessRules($true,$true,[Security.Principal.SecurityIdentifier])){
        if($ace.AccessControlType-eq'Allow'-and$ace.IdentityReference.Value-eq$sid-and($ace.PropagationFlags-band[Security.AccessControl.PropagationFlags]::InheritOnly)-eq0-and($ace.FileSystemRights-band$full)-eq$full){return $true}
    }
    return $false
}
function Assert-RecoveryCustomPath([string]$path){
    Assert-PairingLocalPath $path
    $path=[IO.Path]::GetFullPath($path).TrimEnd('\')
    if(-not(Test-Path -LiteralPath $path)){throw 'RECOVERY_CUSTOM_PATH_MISSING'}
    $drive=[IO.DriveInfo]::new([IO.Path]::GetPathRoot($path))
    if($drive.DriveType-ne'Fixed'-or$drive.DriveFormat-ne'NTFS'){throw 'RECOVERY_NTFS_REQUIRED'}
    $trusted=@('S-1-5-18','S-1-5-32-544',[Security.Principal.WindowsIdentity]::GetCurrent().User.Value)
    $ancestors=@($trusted)+@('S-1-5-80-956008885-3418522649-1831038044-1853292631-2271478464')
    $write=[Security.AccessControl.FileSystemRights]'WriteData,AppendData,WriteExtendedAttributes,WriteAttributes,DeleteSubdirectoriesAndFiles,Delete,ChangePermissions,TakeOwnership'
    $replace=[Security.AccessControl.FileSystemRights]'DeleteSubdirectoriesAndFiles,Delete,ChangePermissions,TakeOwnership'
    for($q=$path;$q;){
        $acl=Get-Acl -LiteralPath $q
        $first=$q.Equals($path,[StringComparison]::OrdinalIgnoreCase)
        $allow=if($first){$trusted}else{$ancestors};$mask=if($first){$write}else{$replace}
        if(-not$acl.AreAccessRulesCanonical-or$acl.GetOwner([Security.Principal.SecurityIdentifier]).Value-notin$allow){throw 'RECOVERY_CUSTOM_OWNER_UNVERIFIED'}
        foreach($rule in $acl.GetAccessRules($true,$true,[Security.Principal.SecurityIdentifier])){
            if($rule.AccessControlType-eq'Allow'-and$rule.IdentityReference.Value-notin$allow-and($rule.PropagationFlags-band[Security.AccessControl.PropagationFlags]::InheritOnly)-eq0-and($rule.FileSystemRights-band$mask)-ne0-and-not($first-and(Test-InheritedProgramServicing $q ([IO.Path]::GetFullPath($PSScriptRoot).TrimEnd('\')) $rule))){throw 'RECOVERY_CUSTOM_UNTRUSTED_WRITER'}
        }
        $next=[IO.Path]::GetDirectoryName($q);if(!$next-or$next-eq$q){break};$q=$next
    }
}
# Privileged offline recovery uses the same Local pairing/printing service
# methods through the exact HN5 CLI bridge; Apache remains fenced throughout.
function Read-RecoveryPairingContext([string]$tx,[string]$install,[string]$data,[string]$printDataRoot){
    $ownedInstall=Join-Path ([Environment]::GetFolderPath('ProgramFiles')) 'SOKNA Windows Services'
    $ownedData=Join-Path ([Environment]::GetFolderPath('CommonApplicationData')) 'SOKNA'
    if($tx-notmatch'^[a-f0-9]{32}$'-or-not$install.Equals([IO.Path]::GetFullPath($PSScriptRoot).TrimEnd('\'),[StringComparison]::OrdinalIgnoreCase)){throw 'RECOVERY_PAIRING_ROOT_MISMATCH'}
    $ownedPrint=Join-Path $ownedData 'print-worker'
    $customInstall=-not$install.Equals($ownedInstall,[StringComparison]::OrdinalIgnoreCase)
    $customData=-not$data.Equals($ownedData,[StringComparison]::OrdinalIgnoreCase)
    $customPrint=-not$printDataRoot.Equals($ownedPrint,[StringComparison]::OrdinalIgnoreCase)
    $custom=$customInstall-or$customData-or$customPrint
    if($custom){
        if($install.Equals($data,[StringComparison]::OrdinalIgnoreCase)-or$install.StartsWith($data+'\',[StringComparison]::OrdinalIgnoreCase)-or$data.StartsWith($install+'\',[StringComparison]::OrdinalIgnoreCase)){throw 'RECOVERY_PAIRING_ROOT_MISMATCH'}
        if($customData-and(Test-Path -LiteralPath (Join-Path $ownedData 'Installer\disaster-v1\current.json'))){throw 'RECOVERY_WINDOWS_ROOT_CONFLICT'}
        if($customInstall){
            foreach($path in @($install,(Join-Path $install 'pair-windows-services.ps1'),(Join-Path $install 'recovery-pairing-bridge.php'))){Assert-RecoveryCustomPath $path}
        }
        if($customData){
            foreach($path in @($data,(Join-Path $data 'setup\windows-services-state.json'))){Assert-RecoveryCustomPath $path}
            foreach($rel in @('setup','runtime','Installer','Installer\disaster-v1','Maintenance')){
                $path=Join-Path $data $rel
                if(Test-Path -LiteralPath $path){Assert-RecoveryCustomPath $path}
            }
        }
        if($customPrint){
            $printParent=Split-Path $printDataRoot -Parent
            if(-not$printParent.Equals($data,[StringComparison]::OrdinalIgnoreCase)-and(Test-Path -LiteralPath (Join-Path $printParent 'Installer\disaster-v1\current.json'))){throw 'RECOVERY_WINDOWS_PRINT_ROOT_CONFLICT'}
            # The GUI has archived the old queue before activation_pairing.
            # An absent destination is expected, but its parent must be
            # protected; a present root must still pass the original checks.
            Assert-PairingLocalPath $printDataRoot
            if(Test-Path -LiteralPath $printDataRoot){Assert-RecoveryCustomPath $printDataRoot}
            else{Assert-RecoveryCustomPath $printParent}
            foreach($rel in @('config.json','secret.dat','queue.db','health.json')){
                $path=Join-Path $printDataRoot $rel
                if(Test-Path -LiteralPath $path){Assert-RecoveryCustomPath $path}
            }
            $legacyPrintState=Join-Path $printParent 'setup\windows-services-state.json'
            if(Test-Path -LiteralPath $legacyPrintState){Assert-RecoveryCustomPath $legacyPrintState}
        }
        $null=Read-PairingAdmission (Join-Path $data 'setup\windows-services-state.json') $install $data $printDataRoot -AllowCheckpoint:(Test-Path -LiteralPath (Join-Path $data 'setup\pairing-resume-v1\checkpoint.dpapi'))
    }
    $dir=Join-Path $data 'Installer\disaster-v1'
    $journal=Join-Path $dir 'current.json'
    Assert-PairingLocalPath $journal
    if(-not(Test-Path -LiteralPath $journal -PathType Leaf)){throw 'RECOVERY_JOURNAL_MISSING'}
    $acl=Get-Acl -LiteralPath $dir
    $trusted=@('S-1-5-18','S-1-5-32-544',[Security.Principal.WindowsIdentity]::GetCurrent().User.Value)
    if(-not$acl.AreAccessRulesProtected){throw 'RECOVERY_PRIVATE_ACL_REQUIRED'}
    foreach($path in @($dir,$journal)){
        $a=Get-Acl -LiteralPath $path
        if($a.GetOwner([Security.Principal.SecurityIdentifier]).Value-notin$trusted){throw 'RECOVERY_PRIVATE_OWNER_REQUIRED'}
        foreach($r in $a.GetAccessRules($true,$true,[Security.Principal.SecurityIdentifier])){
            if($r.AccessControlType-eq'Allow'-and$r.IdentityReference.Value-notin$trusted){throw 'RECOVERY_PRIVATE_ACL_UNTRUSTED'}
        }
    }
    # The existing GUI owns its recovery operation.lock during the child call.
    $lock=Join-Path $dir 'operation.lock'
    Assert-PairingLocalPath $lock
    if(-not(Test-Path -LiteralPath $lock -PathType Leaf)){throw 'RECOVERY_COORDINATOR_LOCK_MISSING'}
    try{$f=[IO.File]::Open($lock,'Open','ReadWrite','None');$f.Dispose();throw 'RECOVERY_COORDINATOR_NOT_ACTIVE'}
    catch{
        # Windows PowerShell wraps File.Open's IOException in a method
        # invocation exception. Only the original sharing/lock violation
        # proves another process holds the exclusive coordinator lock.
        $e=$_.Exception
        while($null-ne$e-and$e-isnot[IO.IOException]){$e=$e.InnerException}
        if($null-eq$e-or($e.HResult-band0xffff)-notin@(32,33)){throw}
    }
    $j=Get-Content -LiteralPath $journal -Raw|ConvertFrom-Json
    $hasRoots=($j.PSObject.Properties.Name-contains'WindowsInstallRoot')-and($j.PSObject.Properties.Name-contains'WindowsDataRoot')-and$null-ne$j.WindowsInstallRoot-and$null-ne$j.WindowsDataRoot
    if(($custom-and-not$hasRoots)-or($hasRoots-and(-not$install.Equals([string]$j.WindowsInstallRoot,[StringComparison]::OrdinalIgnoreCase)-or-not$data.Equals([string]$j.WindowsDataRoot,[StringComparison]::OrdinalIgnoreCase)))){throw 'RECOVERY_JOURNAL_WINDOWS_ROOT_CONFLICT'}
    if($j.Transaction-cne$tx-or$j.Phase-cne'activation_pairing'-or$j.CommitProtocol-cne'sokna-bound-disaster-commit-v1'-or[string]$j.RestoreOperation-notmatch'^[a-f0-9]{16}$'-or[string]$j.SourceSha-notmatch'^[a-f0-9]{64}$'-or[string]$j.ActivationPairingId-notmatch'^wsp-[a-f0-9]{24}$'-or[int]$j.ActivationAgentId-lt1-or-not(Is-LoopbackOrigin ([string]$j.ActivationOrigin))){throw 'RECOVERY_PAIRING_JOURNAL_INVALID'}
    # Bind the third root to the protected journal as well as install/data.
    if($null-eq$j.WindowsPrintDataRoot){
        if($customPrint){throw 'RECOVERY_JOURNAL_PRINT_ROOT_UNVERIFIED'}
    }elseif(-not$printDataRoot.Equals([string]$j.WindowsPrintDataRoot,[StringComparison]::OrdinalIgnoreCase)){throw 'RECOVERY_JOURNAL_PRINT_ROOT_CONFLICT'}
    if($customPrint-and-not(Test-Path -LiteralPath $printDataRoot)){
        $expectedArchive=Join-Path (Join-Path $dir $tx) 'print-worker'
        if(-not$expectedArchive.Equals([string]$j.ArchivePath,[StringComparison]::OrdinalIgnoreCase)){throw 'RECOVERY_QUEUE_ARCHIVE_CONFLICT'}
        Assert-PairingLocalPath $expectedArchive
        if(Test-Path -LiteralPath $expectedArchive){
            if(-not(Test-Path -LiteralPath $expectedArchive -PathType Container)){throw 'RECOVERY_QUEUE_ARCHIVE_CONFLICT'}
            $archiveParent=Split-Path $expectedArchive -Parent
            Assert-RecoveryCustomPath $archiveParent
            $archiveAcl=Get-Acl -LiteralPath $archiveParent
            if(-not$archiveAcl.AreAccessRulesProtected){throw 'RECOVERY_PRIVATE_ACL_REQUIRED'}
            foreach($r in $archiveAcl.GetAccessRules($true,$true,[Security.Principal.SecurityIdentifier])){
                if($r.AccessControlType-eq'Allow'-and$r.IdentityReference.Value-notin$trusted){throw 'RECOVERY_PRIVATE_ACL_UNTRUSTED'}
            }
        }
        elseif($null-ne$j.QueueFiles-and@($j.QueueFiles.PSObject.Properties).Count-ne0){throw 'RECOVERY_QUEUE_ARCHIVE_MISSING'}
    }
    foreach($name in @('SoknaApache','SoknaMaintenanceSupervisor','SoknaPrintAgent6')){
        $svc=Get-Service $name -ErrorAction SilentlyContinue
        if($svc){try{if($svc.Status-ne'Stopped'-or[int](Get-ItemProperty -LiteralPath ('HKLM:\SYSTEM\CurrentControlSet\Services\'+$name)).Start-ne4){throw 'RECOVERY_WRITER_NOT_FENCED'}}finally{$svc.Dispose()}}
    }
    foreach($path in @([string]$j.Root,(Join-Path $j.Root 'Infrastructure\PHP\php.exe'),(Join-Path $j.Root 'Infrastructure\PHP\php.ini'),(Join-Path $install 'recovery-pairing-bridge.php'))){Assert-PairingLocalPath $path;if(-not(Test-Path -LiteralPath $path)){throw 'RECOVERY_BRIDGE_INPUT_MISSING'}}
    return $j
}
function Read-RecoveryPairingCode($j){
    Add-Type -AssemblyName System.Security
    $plain=$null
    try{
        $entropy=[Text.Encoding]::UTF8.GetBytes('Sokna.DisasterRecovery.Pairing.Code.v1')
        $plain=[Security.Cryptography.ProtectedData]::Unprotect([Convert]::FromBase64String([string]$j.ActivationCodeProtected),$entropy,[Security.Cryptography.DataProtectionScope]::LocalMachine)
        $value=[Text.Encoding]::UTF8.GetString($plain)
        if($value-notmatch'^ws1_[a-f0-9]{24}_[a-f0-9]{48}$'-or('wsp-'+$value.Substring(4,24))-cne[string]$j.ActivationPairingId){throw 'bad code'}
        return $value
    }catch{throw 'RECOVERY_PAIRING_CODE_UNVERIFIED'}finally{if($null-ne$plain){[Array]::Clear($plain,0,$plain.Length)}}
}
function Invoke-RecoveryBridge([string]$action,$fields){
    $j=$script:recovery
    $req=[ordered]@{action=$action;transaction=[string]$j.Transaction;restore_operation=[string]$j.RestoreOperation;target=[string]$j.TargetId;source_sha=[string]$j.SourceSha;agent_id=[int]$j.ActivationAgentId;pairing_id=[string]$j.ActivationPairingId}
    foreach($key in $fields.Keys){$req[$key]=$fields[$key]}
    $php=Join-Path $j.Root 'Infrastructure\PHP\php.exe'
    $ini=Join-Path $j.Root 'Infrastructure\PHP\php.ini'
    $bridge=Join-Path $InstallRoot 'recovery-pairing-bridge.php'
    $psi=[Diagnostics.ProcessStartInfo]::new()
    $psi.FileName=$php;$psi.Arguments='-c "'+$ini+'" "'+$bridge+'" "'+[string]$j.Root+'"'
    $psi.UseShellExecute=$false;$psi.CreateNoWindow=$true;$psi.RedirectStandardInput=$true;$psi.RedirectStandardOutput=$true;$psi.RedirectStandardError=$true
    $psi.WorkingDirectory=Join-Path $j.Root 'Web'
    $proc=[Diagnostics.Process]::Start($psi)
    $bytes=[Text.Encoding]::UTF8.GetBytes(($req|ConvertTo-Json -Compress -Depth 10))
    try{
        $output=$proc.StandardOutput.ReadToEndAsync();$errorOutput=$proc.StandardError.ReadToEndAsync()
        $proc.StandardInput.BaseStream.Write($bytes,0,$bytes.Length);$proc.StandardInput.BaseStream.Flush();$proc.StandardInput.Close()
        if(-not$proc.WaitForExit(60000)){try{$proc.Kill()}catch{};throw 'RECOVERY_PAIRING_BRIDGE_TIMEOUT'}
        if($proc.ExitCode-ne0){
            $diagnostic=$errorOutput.GetAwaiter().GetResult().Trim()
            if($diagnostic-match'^RECOVERY_[A-Z0-9_]{1,90}$'){throw $diagnostic}
            throw 'RECOVERY_PAIRING_BRIDGE_REFUSED'
        }
        return ($output.GetAwaiter().GetResult()|ConvertFrom-Json -ErrorAction Stop)
    }finally{[Array]::Clear($bytes,0,$bytes.Length);$proc.Dispose()}
}
function Pairing-Digest([string]$path){
    Assert-PairingLocalPath $path
    if(-not(Test-Path -LiteralPath $path -PathType Leaf)){throw 'PAIRING_CREDENTIAL_FILE_MISSING'}
    return (Get-FileHash -LiteralPath $path -Algorithm SHA256 -ErrorAction Stop).Hash.ToLowerInvariant()
}
function Write-PairingPrivateBytes([string]$path,[byte[]]$bytes,[switch]$Replace){
    $dir=[IO.Path]::GetDirectoryName($path)
    Open-PairingPrivateDirectory $dir
    if($Replace){Assert-PairingPrivateAcl $path $false}
    elseif(Test-Path -LiteralPath $path){throw 'PAIRING_CHECKPOINT_ALREADY_EXISTS'}
    $tmp=Join-Path $dir ([guid]::NewGuid().ToString('N')+'.tmp')
    try{
        $fs=[IO.FileStream]::new($tmp,[IO.FileMode]::CreateNew,[IO.FileAccess]::Write,[IO.FileShare]::None,4096,[IO.FileOptions]::WriteThrough)
        try{$fs.Write($bytes,0,$bytes.Length);$fs.Flush($true)}finally{$fs.Dispose()}
        $acl=Get-Acl -LiteralPath $tmp
        $acl.SetOwner([Security.Principal.SecurityIdentifier]::new('S-1-5-32-544'))
        Set-Acl -LiteralPath $tmp -AclObject $acl -ErrorAction Stop
        Assert-PairingPrivateAcl $tmp $false
        if($Replace){[IO.File]::Replace($tmp,$path,[System.Management.Automation.Language.NullString]::Value)}
        else{[IO.File]::Move($tmp,$path)}
        Assert-PairingPrivateAcl $path $false
        $hash=[Security.Cryptography.SHA256]::Create();try{if([Convert]::ToBase64String($hash.ComputeHash([IO.File]::ReadAllBytes($path)))-cne[Convert]::ToBase64String($hash.ComputeHash($bytes))){throw 'PAIRING_PRIVATE_WRITE_READBACK'}}finally{$hash.Dispose()}
    }finally{
        if(Test-Path -LiteralPath $tmp){Remove-Item -LiteralPath $tmp -Force -ErrorAction SilentlyContinue}
    }
}
function Save-PairingCheckpoint([string]$path,$record,[switch]$Replace){
    Add-Type -AssemblyName System.Security
    $plain=[Text.Encoding]::UTF8.GetBytes(($record|ConvertTo-Json -Depth 10 -Compress))
    $entropy=[Text.Encoding]::UTF8.GetBytes('Sokna.WindowsServices.Pairing.Resume.v1')
    try{
        $encrypted=[Security.Cryptography.ProtectedData]::Protect($plain,$entropy,[Security.Cryptography.DataProtectionScope]::LocalMachine)
        Write-PairingPrivateBytes $path $encrypted -Replace:$Replace
    }finally{[Array]::Clear($plain,0,$plain.Length)}
}
function Read-PairingCheckpoint([string]$path){
    Add-Type -AssemblyName System.Security
    Open-PairingPrivateDirectory ([IO.Path]::GetDirectoryName($path))
    Assert-PairingPrivateAcl $path $false
    if((Get-Item -LiteralPath $path).Length-gt65536){throw 'PAIRING_CHECKPOINT_INVALID'}
    $plain=$null
    try{
        $entropy=[Text.Encoding]::UTF8.GetBytes('Sokna.WindowsServices.Pairing.Resume.v1')
        $plain=[Security.Cryptography.ProtectedData]::Unprotect([IO.File]::ReadAllBytes($path),$entropy,[Security.Cryptography.DataProtectionScope]::LocalMachine)
        return ([Text.Encoding]::UTF8.GetString($plain)|ConvertFrom-Json -ErrorAction Stop)
    }catch{throw 'PAIRING_CHECKPOINT_INVALID'}finally{if($null-ne$plain){[Array]::Clear($plain,0,$plain.Length)}}
}
function Assert-PairingCheckpointIdentity($j,$state,[string]$install,[string]$data,[string]$printDataRoot,[string]$inputCode,[string]$inputOrigin,[string]$stateHash=''){
    if([string]$j.format-cne'sokna-pairing-resume-v1'-or[string]$j.code-notmatch'^ws1_[a-f0-9]{24}_[a-f0-9]{48}$'){throw 'PAIRING_CHECKPOINT_INVALID'}
    $id='wsp-'+([string]$j.code).Substring(4,24)
    if([string]$j.pairing_id-cne$id){throw 'PAIRING_CHECKPOINT_IDENTITY_MISMATCH'}
    if(-not([string]$j.install_root).Equals($install,[StringComparison]::OrdinalIgnoreCase)-or-not([string]$j.data_root).Equals($data,[StringComparison]::OrdinalIgnoreCase)-or-not([string]$j.print_data_root).Equals($printDataRoot,[StringComparison]::OrdinalIgnoreCase)){throw 'PAIRING_CHECKPOINT_ROOT_MISMATCH'}
    if($inputCode-and$inputCode-cne[string]$j.code){throw 'PAIRING_CHECKPOINT_TICKET_MISMATCH'}
    if(-not(Is-LoopbackOrigin ([string]$j.origin))){throw 'PAIRING_CHECKPOINT_ORIGIN_INVALID'}
    if($inputOrigin-and([Uri]$inputOrigin).GetLeftPart([UriPartial]::Authority)-cne([Uri][string]$j.origin).GetLeftPart([UriPartial]::Authority)){throw 'PAIRING_CHECKPOINT_ORIGIN_MISMATCH'}
    if($j.start_runtime-isnot[bool]-or[int]$j.runtime_startup.Start-notin@(2,3,4)-or[int]$j.runtime_startup.Delayed-notin@(0,1)){throw 'PAIRING_CHECKPOINT_STARTUP_INVALID'}
    $pending=([string]$state['pending_pairing_id']-ceq$id-and$state['paired']-eq$false-and[string]$state['pairing_phase']-in@('credentials_pending','confirm_pending','confirm_unknown','confirmed_start_pending'))
    $completed=([string]$state['last_pairing_id']-ceq$id-and$state['paired']-eq$true-and[string]$state['pairing_phase']-eq'confirmed')
    $stage=Get-PairingCheckpointStage $j
    if($stage-eq'ready'){
        if(-not($pending-or$completed)){throw 'PAIRING_CHECKPOINT_STATE_MISMATCH'}
        return
    }
    # Before any mutation, bind the protected transaction to the exact prior
    # state (including the absence of a state on a new installation).
    $before=[string]$j.previous_state_sha
    if($before-notmatch'^(absent|[a-f0-9]{64})$'){throw 'PAIRING_CHECKPOINT_PREDECESSOR_INVALID'}
    $sameBefore=($stateHash-ceq$before-and-not[string]$state['pending_pairing_id']-and[string]$state['pairing_phase']-in@('','confirmed'))
    if($stage-eq'exchange_pending'){
        if(-not$sameBefore){throw 'PAIRING_CHECKPOINT_STATE_MISMATCH'}
    }elseif(-not($sameBefore-or($pending-and[string]$state['pairing_phase']-eq'credentials_pending'))){
        throw 'PAIRING_CHECKPOINT_STATE_MISMATCH'
    }
    if([string]::IsNullOrWhiteSpace([string]$j.runtime_instance)-or[int]$j.runtime_health_port-lt1024-or[int]$j.runtime_health_port-gt65535){throw 'PAIRING_CHECKPOINT_RUNTIME_INVALID'}
    foreach($k in @('runtime_exe_sha','print_exe_sha')){if([string]$j.$k-notmatch'^[a-f0-9]{64}$'){throw 'PAIRING_CHECKPOINT_BINARY_INVALID'}}
}
function Get-PairingCheckpointStage($j){
    $stage=[string]$j.stage
    if(-not$stage){return 'ready'} # C80 compatible, only after full proof
    if($stage-notin@('exchange_pending','provision_pending','ready')){throw 'PAIRING_CHECKPOINT_STAGE_INVALID'}
    return $stage
}
function Get-PairingStateHash([string]$path){
    if(-not(Test-Path -LiteralPath $path)){return 'absent'}
    return Pairing-Digest $path
}
function Assert-PairingBinaryProof($j,[string]$runtimeExe,[string]$printExe){
    if((Pairing-Digest $runtimeExe)-cne[string]$j.runtime_exe_sha-or(Pairing-Digest $printExe)-cne[string]$j.print_exe_sha){throw 'PAIRING_CHECKPOINT_BINARY_MISMATCH'}
}
function Remove-StalePairingPlan([string]$path,[string]$printExe){
    # A killed parent must not race an orphaned provisioner from the same
    # installation. Do not terminate an unidentified process.
    foreach($proc in @(Get-CimInstance Win32_Process -Filter "Name='Sokna.PrintAgent.Service.exe'" -ErrorAction Stop)){
        if(-not$proc.ExecutablePath){throw 'PAIRING_PRINT_PROCESS_UNPROVEN'}
        if(([string]$proc.ExecutablePath).Equals($printExe,[StringComparison]::OrdinalIgnoreCase)){throw 'PAIRING_PRINT_PROCESS_STILL_ACTIVE'}
    }
    if(Test-Path -LiteralPath $path){
        Assert-PairingLocalPath $path
        if(-not(Test-Path -LiteralPath $path -PathType Leaf)){throw 'PAIRING_PROVISION_PLAN_INVALID'}
        Remove-Item -LiteralPath $path -Force -ErrorAction Stop
    }

}
function Read-ProvisionedPrintToken([string]$path){
    Add-Type -AssemblyName System.Security
    Assert-PairingLocalPath $path
    $plain=$null
    try{
        $entropy=[Text.Encoding]::UTF8.GetBytes('Sokna.PrintAgent.v6.DPAPI')
        $plain=[Security.Cryptography.ProtectedData]::Unprotect([IO.File]::ReadAllBytes($path),$entropy,[Security.Cryptography.DataProtectionScope]::LocalMachine)
        $token=[Text.Encoding]::UTF8.GetString($plain)
        if($token.Length-lt32-or$token.Length-gt512){throw 'bad token'}
        return $token
    }catch{throw 'PAIRING_PRINT_DPAPI_READBACK_FAILED'}finally{if($null-ne$plain){[Array]::Clear($plain,0,$plain.Length)}}
}
function Get-PairingCredentialProof($paths){
    $proof=[ordered]@{}
    foreach($k in $paths.Keys){$proof[$k]=Pairing-Digest ([string]$paths[$k])}
    return ,$proof
}
function Assert-PairingCredentialProof($record,$paths){
    $current=Get-PairingCredentialProof $paths
    if($null-eq$record.hashes-or@($record.hashes.PSObject.Properties).Count-ne$current.Count){throw 'PAIRING_CREDENTIAL_PROOF_INVALID'}
    foreach($k in $current.Keys){
        if([string]$record.hashes.$k-cne[string]$current[$k]){throw 'PAIRING_CREDENTIAL_PROOF_MISMATCH'}
    }
}
function Assert-PairingPrintProbe([Uri]$origin,[string]$token){
    if($null-ne$script:recovery){
        $r=Invoke-RecoveryBridge 'probe' @{token=$token}
        if($r.success-isnot[bool]-or-not$r.success-or[int]$r.agent_id-ne[int]$script:recovery.ActivationAgentId-or@($r.capabilities)-notcontains'durable_claim'-or[string]$r.runtime_sha256-cne(Pairing-Digest $runtimeToken)-or[string]$r.local_sha256-cne(Pairing-Digest $localToken)){throw 'RECOVERY_PAIRING_PROBE_NOT_VERIFIED'}
        return
    }
    # Existing read-only authenticated probe: no claim, heartbeat, or print.
    $endpoint=New-Object Uri($origin,'print-agent/v4/api.php?action=probe')
    try{
        $r=Invoke-RestMethod -Method Post -Uri $endpoint -Headers @{Authorization=('Bearer '+$token)} -ContentType 'application/json' -Body '{"action":"probe","agent_version":"6.2.13"}' -MaximumRedirection 0 -TimeoutSec 12
        if($r.success-isnot[bool]-or-not$r.success-or@($r.capabilities)-notcontains'durable_claim'){throw 'unverified'}
    }catch{throw 'PAIRING_PRINT_PROBE_NOT_VERIFIED'}
}


# A confirmed witness is a copy of the exact state bytes plus fingerprints,
# not a second credential store. Only a protected R19+ completed initial
# transaction may seed one. Older/multiple-transaction histories are not guessed.
function Save-ConfirmedStateWitness($state,[string]$id,$paths,[string]$printDataRoot){
    $tx=[string]$state['transaction_id']
    if($tx-notmatch'^ins-[0-9]{8}T[0-9]{6}Z-[a-f0-9]{10}$'){return}
    $txdir=Join-Path $DataRoot ('Installer\logs\'+$tx)
    $target=Join-Path $txdir 'rollback\windows-services-state.target.json'
    $commitPath=Join-Path $txdir 'state-commit-intent.json'
    $manifestPath=Join-Path $InstallRoot 'payload-manifest.json'
    if(-not(Test-Path -LiteralPath $target -PathType Leaf)-or-not(Test-Path -LiteralPath $commitPath -PathType Leaf)-or-not(Test-Path -LiteralPath $manifestPath -PathType Leaf)){return}
    $commit=Get-Content -LiteralPath $commitPath -Raw|ConvertFrom-Json
    $base=Get-Content -LiteralPath $target -Raw|ConvertFrom-Json
    if([string]$commit.format-cne'sokna-windows-state-commit-intent-v1'-or[string]$commit.transaction_id-cne$tx-or[string]$commit.before_sha256-or[string]$commit.target_sha256-cne(Pairing-Digest $target)-or$base.paired-isnot[bool]-or$base.paired){return}
    if([string]$base.transaction_id-cne$tx-or[string]$base.package_version-cne[string]$state['package_version']){return}
    # Refuse unknown state properties; no token, bundle or pairing code can be
    # copied into this state-only witness. The encrypted pending checkpoint is
    # still the sole owner of in-flight pairing.
    $allowed=@('format','package_owner','package_version','installed_at_utc','install_root','data_root','paired','local_base_url','paired_at_utc','pairing_lifecycle','runtime_service','print_service','maintenance_service','component_actions','shutdown_proof','external_infrastructure_mutated','business_data_mutated','transaction_id','print_data_root','pairing_phase','last_pairing_id')
    if(@($state.Keys|Where-Object{$_-notin$allowed}).Count){return}
    $bytes=[IO.File]::ReadAllBytes($statePath)
    if($bytes.Length-gt65536){throw 'PAIRING_CONFIRMED_WITNESS_SIZE'}
    $record=[ordered]@{format='sokna-pairing-confirmed-state-v1';transaction_id=$tx;pairing_id=$id;origin=[string]$state['local_base_url'];install_root=$InstallRoot;data_root=$DataRoot;print_data_root=$printDataRoot;manifest_sha256=(Pairing-Digest $manifestPath);initial_state_sha256=[string]$commit.target_sha256;state_sha256=(Pairing-Digest $statePath);state_base64=[Convert]::ToBase64String($bytes);hashes=(Get-PairingCredentialProof $paths)}
    $path=Join-Path $checkpointDir 'confirmed-state.json'
    $json=[Text.UTF8Encoding]::new($false).GetBytes(($record|ConvertTo-Json -Depth 10 -Compress))
    Write-PairingPrivateBytes $path $json -Replace:(Test-Path -LiteralPath $path)
}
function Verify-ConfirmedStateReadOnly([string]$install,[string]$data,[string]$printDataRoot,[string]$sha){
    # Called only by elevated Setup Host while it owns the existing mutex.
    # This command performs no write, SCM change, exchange, confirm or start.
    if($sha-notmatch'^[a-f0-9]{64}$'){throw 'PAIRING_CONFIRMED_WITNESS_HASH_INVALID'}
    $InstallRoot=Full $install 'InstallRoot';$DataRoot=Full $data 'DataRoot';$PrintDataRoot=Full $printDataRoot 'PrintDataRoot'
    $path=Join-Path $DataRoot 'setup\pairing-resume-v1\confirmed-state.json'
    Assert-PairingPrivateAcl ([IO.Path]::GetDirectoryName($path)) $true
    Assert-PairingPrivateAcl $path $false
    if((Pairing-Digest $path)-cne$sha-or(Get-Item -LiteralPath $path).Length-gt131072){throw 'PAIRING_CONFIRMED_WITNESS_UNVERIFIED'}
    if(Test-Path -LiteralPath (Join-Path $DataRoot 'setup\pairing-resume-v1\checkpoint.dpapi')){throw 'PAIRING_RECOVERY_REQUIRED_BEFORE_EXCHANGE'}
    $w=Get-Content -LiteralPath $path -Raw|ConvertFrom-Json
    if([string]$w.format-cne'sokna-pairing-confirmed-state-v1'-or[string]$w.pairing_id-notmatch'^wsp-[a-f0-9]{24}$'-or-not(Is-LoopbackOrigin ([string]$w.origin))){throw 'PAIRING_CONFIRMED_WITNESS_UNVERIFIED'}
    if(-not([string]$w.install_root).Equals($InstallRoot,[StringComparison]::OrdinalIgnoreCase)-or-not([string]$w.data_root).Equals($DataRoot,[StringComparison]::OrdinalIgnoreCase)-or-not([string]$w.print_data_root).Equals($PrintDataRoot,[StringComparison]::OrdinalIgnoreCase)){throw 'PAIRING_CONFIRMED_WITNESS_ROOTS'}
    $runtimeExe=Join-Path $InstallRoot 'Runtime\SoknaRuntimeService.exe'
    $printExe=Join-Path $InstallRoot 'PrintAgent\Service\Sokna.PrintAgent.Service.exe'
    $runtimeDir=Join-Path $DataRoot 'runtime';$printRoot=$PrintDataRoot
    $runtimeConfig=Join-Path $runtimeDir 'runtime-config.json'
    $runtimeToken=Join-Path $runtimeDir 'runtime-token.private';$localToken=Join-Path $runtimeDir 'local-token.private'
    $printSecret=Join-Path $printRoot 'secret.dat'
    $paths=[ordered]@{runtime_config=$runtimeConfig;runtime_token=$runtimeToken;local_token=$localToken;print_config=(Join-Path $printRoot 'config.json');print_secret=$printSecret;runtime_exe=$runtimeExe;print_exe=$printExe}
    Assert-PairingServiceBindings $runtimeExe $runtimeConfig $printExe $printRoot
    Assert-PairingCredentialProof $w $paths
    if((Pairing-Digest (Join-Path $InstallRoot 'payload-manifest.json'))-cne[string]$w.manifest_sha256){throw 'PAIRING_CONFIRMED_WITNESS_MANIFEST'}
    # Verify both the existing machine-protected credential and current active
    # server authorization, without exchanging/confirming the consumed ticket.
    Assert-PairingPrintProbe ([Uri][string]$w.origin) (Read-ProvisionedPrintToken $printSecret)
    Assert-PairingCredentialProof $w $paths
    if((Pairing-Digest $path)-cne$sha){throw 'PAIRING_CONFIRMED_WITNESS_CHANGED'}
    Write-Output 'PAIRING_CONFIRMED_WITNESS_PROBE_OK'
}

function Save-PairingState($state){
    # Atomic replacement on the same volume; never publish partial JSON.
    $tmp=$statePath+'.'+[guid]::NewGuid().ToString('N')+'.tmp'
    try{
        $bytes=[Text.Encoding]::UTF8.GetBytes(($state|ConvertTo-Json -Depth 12))
        $fs=[IO.FileStream]::new($tmp,[IO.FileMode]::CreateNew,[IO.FileAccess]::Write,[IO.FileShare]::None,4096,[IO.FileOptions]::WriteThrough)
        try{$fs.Write($bytes,0,$bytes.Length);$fs.Flush($true)}finally{$fs.Dispose()}
        if(Test-Path -LiteralPath $statePath -PathType Leaf){[IO.File]::Replace($tmp,$statePath,[System.Management.Automation.Language.NullString]::Value)}
        else{[IO.File]::Move($tmp,$statePath)}
    }finally{if(Test-Path -LiteralPath $tmp){Remove-Item -LiteralPath $tmp -Force -ErrorAction SilentlyContinue}}
}
function Validate-Bundle($bundle,[Uri]$baseUri){
    if($null-eq$bundle){throw 'Local Web did not return a pairing bundle.'}
    if([string]$bundle.format-ne'sokna-windows-services-pairing-v1'-or[int]$bundle.schema_version-ne1){throw 'Pairing bundle format is unsupported.'}
    foreach($name in @('runtime_token','local_token','print_agent_token')){
        $value=[string]$bundle.$name
        if([string]::IsNullOrWhiteSpace($value)-or$value.Length-lt32-or$value.Length-gt512-or$value.StartsWith('REPLACE_',[StringComparison]::OrdinalIgnoreCase)){throw "Pairing bundle contains an invalid secret: $name"}
    }
    if(-not(Is-LoopbackOrigin ([string]$bundle.local_base_url))){throw 'Pairing bundle local_base_url is invalid.'}
    if(-not(Is-LoopbackOrigin ([string]$bundle.local_bridge_allowed_origin))){throw 'Pairing bundle bridge origin is invalid.'}
    $bundleBase=[Uri]([string]$bundle.local_base_url)
    $bundleBridge=[Uri]([string]$bundle.local_bridge_allowed_origin)
    if($bundleBase.GetLeftPart([UriPartial]::Authority)-ne$baseUri.GetLeftPart([UriPartial]::Authority)-or$bundleBridge.GetLeftPart([UriPartial]::Authority)-ne$baseUri.GetLeftPart([UriPartial]::Authority)){throw 'Pairing bundle origin does not match Local Web.'}
    $triggers=@($bundle.runtime_triggers)
    if($triggers.Count-lt1-or$triggers.Count-gt64){throw 'Pairing bundle runtime trigger list is invalid.'}
}
function Set-DelayedAuto([string]$name){
    Set-Service -Name $name -StartupType Automatic -ErrorAction Stop
    Set-ItemProperty -LiteralPath ("HKLM:\SYSTEM\CurrentControlSet\Services\"+$name) -Name DelayedAutoStart -Type DWord -Value 1 -Force
}

if($env:OS-ne'Windows_NT'){throw 'Windows Services pairing runs on Windows only.'}
Assert-Admin
if($VerifyConfirmedState){
    try{Verify-ConfirmedStateReadOnly $VerifyInstallRoot $VerifyDataRoot $VerifyPrintDataRoot $VerifyWitnessSha;exit 0}
    catch{[Console]::Error.WriteLine('PAIRING_CONFIRMED_WITNESS_PROBE_REFUSED');exit 64}
}
$PlanFile=Full $PlanFile 'PlanFile'
if(-not(Test-Path -LiteralPath $PlanFile -PathType Leaf)){throw 'Pairing plan file not found.'}
$plan=Get-Content -LiteralPath $PlanFile -Raw|ConvertFrom-Json
if([string]$plan.format-ne'sokna-windows-services-pair-plan-v1'-or[int]$plan.schema_version-ne1){throw 'Pairing plan format is unsupported.'}
$InstallRoot=Full ([string]$plan.install_root) 'InstallRoot'
$DataRoot=Full ([string]$plan.data_root) 'DataRoot'
$PrintDataRoot=if([string]$plan.print_data_root){Full ([string]$plan.print_data_root) 'PrintDataRoot'}else{Join-Path ([Environment]::GetFolderPath('CommonApplicationData')) 'SOKNA\print-worker'}
if(-not$PrintDataRoot.EndsWith('\print-worker',[StringComparison]::OrdinalIgnoreCase)){throw 'PAIRING_PRINT_DATA_ROOT_INVALID'}
$baseUrl=([string]$plan.pairing_base_url).Trim()
$code=([string]$plan.pairing_code).Trim()
$startWhenPaired=[bool]$plan.start_when_paired
if($baseUrl-and-not(Is-LoopbackOrigin $baseUrl)){throw 'Local Web address must be a loopback origin.'}
if($code-and$code-notmatch'^ws1_[a-f0-9]{24}_[a-f0-9]{48}$'){throw 'Windows Services pairing code is invalid.'}

$runtimeRoot=Join-Path $InstallRoot 'Runtime'
$printRoot=Join-Path $InstallRoot 'PrintAgent'
$runtimeExe=Join-Path $runtimeRoot 'SoknaRuntimeService.exe'
$printExe=Join-Path $printRoot 'Service\Sokna.PrintAgent.Service.exe'
if(-not(Test-Path -LiteralPath $runtimeExe -PathType Leaf)-or-not(Test-Path -LiteralPath $printExe -PathType Leaf)){throw 'Windows Services must be installed before pairing.'}
$runtimeRegistered=Normalize-CommandPath (Service-Image $RuntimeService)
$printRegistered=Normalize-CommandPath (Service-Image $PrintService)
if(-not$runtimeRegistered.Equals($runtimeExe,[StringComparison]::OrdinalIgnoreCase)-or-not$printRegistered.Equals($printExe,[StringComparison]::OrdinalIgnoreCase)){throw 'Installed Windows Services ownership does not match this installation root.'}

$runtimeDir=Join-Path $DataRoot 'runtime'
$runtimeConfig=Join-Path $runtimeDir 'runtime-config.json'
$runtimeToken=Join-Path $runtimeDir 'runtime-token.private'
$localToken=Join-Path $runtimeDir 'local-token.private'
$printDataRoot=$PrintDataRoot
$statePath=Join-Path $DataRoot 'setup\windows-services-state.json'
$checkpointDir=Join-Path $DataRoot 'setup\pairing-resume-v1'
$checkpointPath=Join-Path $checkpointDir 'checkpoint.dpapi'
$printSecret=Join-Path $printDataRoot 'secret.dat'
$printConfig=Join-Path $printDataRoot 'config.json'
$proofPaths=[ordered]@{runtime_config=$runtimeConfig;runtime_token=$runtimeToken;local_token=$localToken;print_config=$printConfig;print_secret=$printSecret;runtime_exe=$runtimeExe;print_exe=$printExe}
$baseUri=$null
$endpoint=$null
$printProofToken=$null
$credentialsChanged=$false
$confirmAttempted=$false
$confirmed=$false
$state=$null
$pairingId=''
$private=''
$gate=$null
try{
    $gate=Enter-PairingGate
    if($plan.PSObject.Properties.Name-contains'recovery_transaction'){
        $script:recovery=Read-RecoveryPairingContext ([string]$plan.recovery_transaction) $InstallRoot $DataRoot $PrintDataRoot
        if($code-or$baseUrl){throw 'RECOVERY_PAIRING_PLAN_SECRET_REFUSED'}
        $code=Read-RecoveryPairingCode $script:recovery
        $baseUrl=[string]$script:recovery.ActivationOrigin
        $startWhenPaired=$true
    }else{Assert-NoDisasterRecovery $DataRoot}
    Assert-PairingLocalPath $InstallRoot
    Assert-PairingLocalPath $DataRoot
    Assert-PairingLocalPath $statePath
    foreach($path in $proofPaths.Values){Assert-PairingLocalPath ([string]$path)}
    Assert-PairingServiceBindings $runtimeExe $runtimeConfig $printExe $printDataRoot
    $resume=Test-Path -LiteralPath $checkpointPath
    if(-not(Test-Path -LiteralPath $statePath -PathType Leaf)){throw "INSTALL_STATE_MISSING_WITH_EVIDENCE"}
    $state=Read-PairingAdmission $statePath $InstallRoot $DataRoot $PrintDataRoot -AllowCheckpoint:$resume
    Initialize-PairingIdentity $state $InstallRoot $DataRoot $PrintDataRoot
    $stateHash=Get-PairingStateHash $statePath
    if($null-ne$script:recovery-and-not(Test-Path -LiteralPath $printDataRoot)){
        # Keep the archive untouched. Recreate only the verified destination
        # with SYSTEM/Administrators access before the existing provisioner.
        Open-PairingPrivateDirectory $printDataRoot
        Assert-PairingPrivateAcl $printDataRoot $true
    }
    if($null-ne$script:recovery-and-not$resume-and$state['paired']-eq$true-and[string]$state['pairing_phase']-ceq'confirmed'-and[string]$state['last_pairing_id']-ceq[string]$script:recovery.ActivationPairingId){
        # A parent can die after pairing committed but before its own receipt.
        # Re-prove the existing credential, never exchange or rotate again.
        try{
            Set-Service -Name $RuntimeService -StartupType Disabled -ErrorAction Stop
            Set-Service -Name $PrintService -StartupType Disabled -ErrorAction Stop
            Stop-ServiceSafe $RuntimeService;Stop-ServiceSafe $PrintService
            Assert-PairingPrintProbe ([Uri]$baseUrl) (Read-ProvisionedPrintToken $printSecret)
            Set-DelayedAuto $PrintService;Start-ServiceSafe $PrintService
            Set-DelayedAuto $RuntimeService;Start-ServiceSafe $RuntimeService
            [ordered]@{success=$true;paired=$true;recovery_reconciled=$true}|ConvertTo-Json -Compress
            return
        }catch{
            foreach($n in @($RuntimeService,$PrintService)){try{Set-Service -Name $n -StartupType Disabled -ErrorAction Stop;Stop-ServiceSafe $n}catch{}}
            throw
        }
    }
    if($resume){
        $journal=Read-PairingCheckpoint $checkpointPath
        Assert-PairingCheckpointIdentity $journal $state $InstallRoot $DataRoot $PrintDataRoot $code $baseUrl $stateHash
        $code=[string]$journal.code
        $baseUrl=[string]$journal.origin
        $pairingId=[string]$journal.pairing_id
        $startWhenPaired=[bool]$journal.start_runtime
        $runtimeStartup=$journal.runtime_startup
        $stage=Get-PairingCheckpointStage $journal
        if($stage-ne'ready'){Assert-PairingBinaryProof $journal $runtimeExe $printExe}
    }else{
        if(-not$code-or-not(Is-LoopbackOrigin $baseUrl)){throw 'PAIRING_NEW_CODE_REQUIRED'}
        New-Item -ItemType Directory -Path $runtimeDir,(Split-Path -Parent $statePath) -Force|Out-Null
        Open-PairingPrivateDirectory $checkpointDir
        $pairingId='wsp-'+$code.Substring(4,24)
        $runtimeStartup=Get-StartupSnapshot $RuntimeService
        $instanceId='runtime-'+[guid]::NewGuid().ToString('N')
        $healthPort=17621
        if(Test-Path -LiteralPath $runtimeConfig -PathType Leaf){
            try{
                $old=Get-Content -LiteralPath $runtimeConfig -Raw|ConvertFrom-Json
                if([string]$old.instanceId){$instanceId=[string]$old.instanceId}
                if([int]$old.healthPort-ge1024-and[int]$old.healthPort-le65535){$healthPort=[int]$old.healthPort}
            }catch{}
        }
        $journal=[pscustomobject][ordered]@{
            format='sokna-pairing-resume-v1';stage='exchange_pending';pairing_id=$pairingId;code=$code
            origin=$baseUrl;install_root=$InstallRoot;data_root=$DataRoot;print_data_root=$PrintDataRoot;start_runtime=$startWhenPaired
            runtime_startup=$runtimeStartup;previous_state_sha=$stateHash;runtime_instance=$instanceId;runtime_health_port=$healthPort
            runtime_exe_sha=(Pairing-Digest $runtimeExe);print_exe_sha=(Pairing-Digest $printExe);bundle=$null;hashes=$null
        }
        # The protected same-ticket record precedes even the reversible Exchange.
        Save-PairingCheckpoint $checkpointPath $journal
        $stage='exchange_pending'
    }
    # A pending checkpoint is authoritative. Remove any older confirmed state
    # witness before any Exchange or credential change, including resume.
    $priorWitness=Join-Path $checkpointDir 'confirmed-state.json'
    if(Test-Path -LiteralPath $priorWitness){
        Assert-PairingPrivateAcl $priorWitness $false
        Remove-Item -LiteralPath $priorWitness -Force -ErrorAction Stop
    }
    $baseUri=[Uri]$baseUrl
    $endpoint=New-Object Uri($baseUri,'internal/windows-services/v1/pairing.php')
    if($stage-eq'exchange_pending'){
        # A lost Exchange response can be retried only before provisioning or
        # Confirm. Local returns the original bundle for the unconfirmed ticket.
        $exchange=Post-Pairing $endpoint 'exchange' $code
        if($exchange.success-isnot[bool]-or-not$exchange.success){throw 'Local Web did not accept the pairing code.'}
        if([string]$exchange.pairing_id-cne$pairingId){throw 'Pairing response identity mismatch.'}
        Validate-Bundle $exchange.bundle $baseUri
        $journal.bundle=$exchange.bundle
        $journal.stage='provision_pending'
        Save-PairingCheckpoint $checkpointPath $journal -Replace
        $stage='provision_pending'
    }
    if($stage-eq'provision_pending'){
        $bundle=$journal.bundle
        Validate-Bundle $bundle $baseUri
        # Mark the exact transaction before any SCM or credential mutation.
        # If interrupted now, the protected bundle remains authoritative.
        $credentialsChanged=$true
        $state['paired']=$false
        $state['pairing_phase']='credentials_pending'
        $state['pending_pairing_id']=$pairingId
        Save-PairingState $state
        Set-Service -Name $RuntimeService -StartupType Disabled -ErrorAction Stop
        Set-Service -Name $PrintService -StartupType Disabled -ErrorAction Stop
        Stop-ServiceSafe $RuntimeService
        Stop-ServiceSafe $PrintService
        $private=Join-Path $checkpointDir ('provision-'+$pairingId+'.json')
        Remove-StalePairingPlan $private $printExe
        Write-Secret $runtimeToken ([string]$bundle.runtime_token)
        Write-Secret $localToken ([string]$bundle.local_token)
        $cfg=[ordered]@{
            contractVersion=1
            instanceId=[string]$journal.runtime_instance
            dataRoot=(Join-Path $runtimeDir 'state')
            healthPort=[int]$journal.runtime_health_port
            runtimeTokenFile=$runtimeToken
            localTokenFile=$localToken
            localBaseUrl=[string]$bundle.local_base_url
            printAgentServiceName=$PrintService
            supervisePrintAgent=$true
            triggers=@($bundle.runtime_triggers)
        }
        $cfg|ConvertTo-Json -Depth 8|Set-Content -LiteralPath $runtimeConfig -Encoding UTF8
        $printPair=[ordered]@{server_base_url=[string]$bundle.local_base_url;token=[string]$bundle.print_agent_token;agent_name=$env:COMPUTERNAME;local_bridge_allowed_origin=[string]$bundle.local_bridge_allowed_origin}|ConvertTo-Json -Compress
        Write-PrivateJson $private $printPair
        & $printExe --provision-file $private|Out-Null
        if($LASTEXITCODE-ne0){throw 'Print Agent pairing failed.'}
        Remove-Item -LiteralPath $private -Force -ErrorAction Stop
        $private=''
        $printProofToken=Read-ProvisionedPrintToken $printSecret
        if($printProofToken-cne[string]$bundle.print_agent_token){throw 'PAIRING_PRINT_DPAPI_TOKEN_MISMATCH'}
        if([IO.File]::ReadAllText($runtimeToken)-cne[string]$bundle.runtime_token-or[IO.File]::ReadAllText($localToken)-cne[string]$bundle.local_token){throw 'PAIRING_RUNTIME_TOKEN_READBACK_MISMATCH'}
        # Drop the recoverable plaintext bundle from the protected checkpoint
        # only once all credential bytes have been verified.
        $journal.hashes=Get-PairingCredentialProof $proofPaths
        $journal.bundle=$null
        $journal.stage='ready'
        Save-PairingCheckpoint $checkpointPath $journal -Replace
        $stage='ready'
    }elseif($stage-eq'ready'){
        # Never exchange or reprovision a ticket that could have committed.
        $credentialsChanged=$true
        $confirmAttempted=$true
        Set-Service -Name $RuntimeService -StartupType Disabled -ErrorAction Stop
        Set-Service -Name $PrintService -StartupType Disabled -ErrorAction Stop
        Stop-ServiceSafe $RuntimeService
        Stop-ServiceSafe $PrintService
        Assert-PairingCredentialProof $journal $proofPaths
        $printProofToken=Read-ProvisionedPrintToken $printSecret
    }else{throw 'PAIRING_CHECKPOINT_STAGE_INVALID'}

    $state['paired']=$false
    $state['pending_pairing_id']=$pairingId
    $state['pairing_phase']='confirm_pending'
    Save-PairingState $state
    $confirmAttempted=$true
    $confirm=Confirm-Pairing $endpoint $code $pairingId
    $confirmed=$true
    $state['pairing_phase']='confirmed_start_pending'
    Save-PairingState $state
    Assert-PairingCredentialProof (Read-PairingCheckpoint $checkpointPath) $proofPaths
    Assert-PairingPrintProbe $baseUri $printProofToken

    $packageVersion=''
    $manifestPath=Join-Path $InstallRoot 'payload-manifest.json'
    if(Test-Path -LiteralPath $manifestPath -PathType Leaf){
        try{$packageVersion=([string](Get-Content -LiteralPath $manifestPath -Raw|ConvertFrom-Json).package_version).Trim()}catch{}
    }
    if(-not$packageVersion){
        $versionPath=Join-Path $InstallRoot 'WINDOWS_SERVICES_VERSION.txt'
        if(Test-Path -LiteralPath $versionPath -PathType Leaf){$packageVersion=(Get-Content -LiteralPath $versionPath -Raw).Trim()}
    }
    Initialize-PairingIdentity $state $InstallRoot $DataRoot $PrintDataRoot
    if($packageVersion){$state['package_version']=$packageVersion}
    $state['install_root']=$InstallRoot
    $state['data_root']=$DataRoot
    $state['print_data_root']=$printDataRoot
    $state['paired']=$false
    $state['paired_at_utc']=[DateTime]::UtcNow.ToString('o')
    $state['local_base_url']=$baseUrl
    $state['runtime_service']=$RuntimeService
    $state['print_service']=$PrintService
    $state['pairing_lifecycle']='independent-v1'
    $state['external_infrastructure_mutated']=$false
    $state['business_data_mutated']=$false
    Save-PairingState $state

    # Only a verified confirm for this exact ticket authorizes writers to start.
    Set-DelayedAuto $PrintService
    Start-ServiceSafe $PrintService
    if($startWhenPaired){Set-DelayedAuto $RuntimeService;Start-ServiceSafe $RuntimeService}
    else{Restore-Startup $RuntimeService $runtimeStartup}
    $state['paired']=$true
    $state['pairing_phase']='confirmed'
    $state.Remove('pending_pairing_id')
    $state['last_pairing_id']=$pairingId
    Save-PairingState $state
    Save-ConfirmedStateWitness $state $pairingId $proofPaths $PrintDataRoot
    Remove-Item -LiteralPath $checkpointPath -Force -ErrorAction Stop

    [ordered]@{success=$true;mode='pair';paired=$true;pairing_lifecycle='independent-v1';service_reinstall=$false;payload_replacement=$false;runtime_started=$startWhenPaired;print_agent_started=$true}|ConvertTo-Json -Compress
}
catch{
    # Only emit a bounded error type, source line and internal error code;
    # never forward native output, credentials, command arguments or paths.
    if($plan.PSObject.Properties.Name-contains'recovery_transaction'){
        $kind=$_.Exception.GetType().Name
        $line=[int]$_.InvocationInfo.ScriptLineNumber
        $code=[string]$_.Exception.Message
        if($kind-notmatch'^[A-Za-z][A-Za-z0-9]{0,60}$'){$kind='UnknownException'}
        if($code-notmatch'^(RECOVERY|PAIRING)_[A-Z0-9_]{1,90}$'){$code='UNCLASSIFIED'}
        [Console]::Error.WriteLine(('SOKNA_PAIRING_DIAG {0} {1} {2}' -f $kind,$line,$code))
    }
    # Before the first mutation the original stable state and SCM are intact.
    # After it, never cancel or roll back only half a credential rotation.
    # The protected stage remains the authority for a retry of the SAME ticket.
    if($credentialsChanged -or $confirmAttempted){
        try{Set-Service -Name $RuntimeService -StartupType Disabled -ErrorAction Stop}catch{}
        try{Set-Service -Name $PrintService -StartupType Disabled -ErrorAction Stop}catch{}
        try{Stop-ServiceSafe $RuntimeService}catch{}
        try{Stop-ServiceSafe $PrintService}catch{}
        if($null-ne$state){
            $state['paired']=$false
            $state['pairing_phase']=if($confirmed){'confirmed_start_pending'}elseif($confirmAttempted){'confirm_unknown'}else{'credentials_pending'}
            $state['pending_pairing_id']=$pairingId
            try{Save-PairingState $state}catch{}
        }
    }
    throw
}
finally{
    $printProofToken=$null
    if($private){Remove-Item -LiteralPath $private -Force -ErrorAction SilentlyContinue}
    try{Remove-Item -LiteralPath $PlanFile -Force -ErrorAction SilentlyContinue}finally{Exit-PairingGate $gate}
}
