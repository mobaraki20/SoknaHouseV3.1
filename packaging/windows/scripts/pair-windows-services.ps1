param(
    [Parameter(Mandatory=$true)][string]$PlanFile
)
$ErrorActionPreference='Stop'
$RuntimeService='SoknaRuntime'
$PrintService='SoknaPrintWorker'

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
    & icacls.exe $path /inheritance:r /grant:r 'SYSTEM:(F)' 'Administrators:(F)'|Out-Null
}
function Write-PrivateJson([string]$path,[string]$json){
    New-Item -ItemType Directory -Path ([IO.Path]::GetDirectoryName($path)) -Force|Out-Null
    [IO.File]::WriteAllText($path,$json,(New-Object Text.UTF8Encoding($false)))
    & icacls.exe $path /inheritance:r /grant:r 'SYSTEM:(F)' 'Administrators:(F)'|Out-Null
}
function Read-BytesOrNull([string]$path){if(Test-Path -LiteralPath $path -PathType Leaf){return [IO.File]::ReadAllBytes($path)};return $null}
function Restore-Bytes([string]$path,$bytes){
    if($null-eq$bytes){Remove-Item -LiteralPath $path -Force -ErrorAction SilentlyContinue;return}
    New-Item -ItemType Directory -Path ([IO.Path]::GetDirectoryName($path)) -Force|Out-Null
    [IO.File]::WriteAllBytes($path,[byte[]]$bytes)
}
function Post-Pairing([Uri]$endpoint,[string]$action,[string]$code){
    $body=@{action=$action;pairing_code=$code}|ConvertTo-Json -Compress
    $headers=@{'X-Sokna-Windows-Services-Pairing'='1'}
    try{return Invoke-RestMethod -Method Post -Uri $endpoint -Headers $headers -ContentType 'application/json' -Body $body -TimeoutSec 12}
    catch{throw "Local Web pairing request failed ($action): $($_.Exception.Message)"}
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
function Read-PairingAdmission([string]$path,[string]$install,[string]$data){
    $state=[ordered]@{}
    if(-not(Test-Path -LiteralPath $path)){return ,$state}
    if(-not(Test-Path -LiteralPath $path -PathType Leaf)){throw 'PAIRING_STATE_INVALID'}
    try{
        $obj=Get-Content -LiteralPath $path -Raw -ErrorAction Stop|ConvertFrom-Json -ErrorAction Stop
        if($null-eq$obj -or $obj -isnot [pscustomobject]){throw 'invalid object'}
        foreach($p in $obj.PSObject.Properties){$state[$p.Name]=$p.Value}
    }catch{throw 'PAIRING_STATE_INVALID'}
    if([string]$state['format']-cne'sokna-windows-services-install-state-v1'){throw 'PAIRING_STATE_INVALID'}
    if([string]$state['package_owner']-cne'windows-services-packaging'){throw 'PAIRING_STATE_OWNER_MISMATCH'}
    if($state['paired'] -isnot [bool]){throw 'PAIRING_STATE_INVALID'}
    foreach($check in @(@('install_root',$install),@('data_root',$data))){
        $recorded=[string]$state[$check[0]]
        if([string]::IsNullOrWhiteSpace($recorded)){throw 'PAIRING_STATE_ROOT_MISMATCH'}
        if(-not([IO.Path]::GetFullPath($recorded).Equals([IO.Path]::GetFullPath([string]$check[1]),[StringComparison]::OrdinalIgnoreCase))){throw 'PAIRING_STATE_ROOT_MISMATCH'}
    }
    $phase=[string]$state['pairing_phase']
    $pending=[string]$state['pending_pairing_id']
    if($pending -or $phase -in @('credentials_pending','confirm_pending','confirm_unknown','confirmed_start_pending')){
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
function Initialize-PairingIdentity($state,[string]$install,[string]$data){
    $state['format']='sokna-windows-services-install-state-v1'
    $state['package_owner']='windows-services-packaging'
    $state['install_root']=$install
    $state['data_root']=$data
}

function Save-PairingState($state){
    # Atomic replacement on the same volume; never publish partial JSON.
    $tmp=$statePath+'.'+[guid]::NewGuid().ToString('N')+'.tmp'
    try{
        [IO.File]::WriteAllText($tmp,($state|ConvertTo-Json -Depth 8),(New-Object Text.UTF8Encoding($false)))
        if(Test-Path -LiteralPath $statePath -PathType Leaf){[IO.File]::Replace($tmp,$statePath,$null)}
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
$PlanFile=Full $PlanFile 'PlanFile'
if(-not(Test-Path -LiteralPath $PlanFile -PathType Leaf)){throw 'Pairing plan file not found.'}
$plan=Get-Content -LiteralPath $PlanFile -Raw|ConvertFrom-Json
if([string]$plan.format-ne'sokna-windows-services-pair-plan-v1'-or[int]$plan.schema_version-ne1){throw 'Pairing plan format is unsupported.'}
$InstallRoot=Full ([string]$plan.install_root) 'InstallRoot'
$DataRoot=Full ([string]$plan.data_root) 'DataRoot'
$baseUrl=([string]$plan.pairing_base_url).Trim()
$code=([string]$plan.pairing_code).Trim()
$startWhenPaired=[bool]$plan.start_when_paired
if(-not(Is-LoopbackOrigin $baseUrl)){throw 'Local Web address must be a loopback origin.'}
if($code-notmatch'^ws1_[a-f0-9]{24}_[a-f0-9]{48}$'){throw 'Windows Services pairing code is invalid.'}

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
$printDataRoot=Join-Path $DataRoot 'print-worker'
$transientRoot=Join-Path $DataRoot 'setup\transient-pairing'
$statePath=Join-Path $DataRoot 'setup\windows-services-state.json'
$baseUri=[Uri]$baseUrl
$endpoint=New-Object Uri($baseUri,'internal/windows-services/v1/pairing.php')
$exchanged=$false
$quiescing=$false
$credentialsChanged=$false
$confirmAttempted=$false
$confirmed=$false
$state=$null
$pairingId=''
$private=''
$gate=$null
try{
    $gate=Enter-PairingGate
    $state=Read-PairingAdmission $statePath $InstallRoot $DataRoot
    Initialize-PairingIdentity $state $InstallRoot $DataRoot
    New-Item -ItemType Directory -Path $runtimeDir,$transientRoot,(Split-Path -Parent $statePath) -Force|Out-Null
    $backupState=Read-BytesOrNull $statePath
    $runtimeServiceProbe=Get-Service -Name $RuntimeService -ErrorAction Stop
    try{$runtimeWasRunning=$runtimeServiceProbe.Status-eq'Running'}finally{$runtimeServiceProbe.Dispose()}
    $printServiceProbe=Get-Service -Name $PrintService -ErrorAction Stop
    try{$printWasRunning=$printServiceProbe.Status-eq'Running'}finally{$printServiceProbe.Dispose()}
    $runtimeStartup=Get-StartupSnapshot $RuntimeService
    $printStartup=Get-StartupSnapshot $PrintService
    $exchange=Post-Pairing $endpoint 'exchange' $code
    if(-not[bool]$exchange.success){throw 'Local Web did not accept the pairing code.'}
    $exchanged=$true
    $bundle=$exchange.bundle
    Validate-Bundle $bundle $baseUri
    $pairingId=[string]$exchange.pairing_id
    if($pairingId -cne ('wsp-'+$code.Substring(4,24))){throw 'Pairing response identity mismatch.'}

    # Fence both writers across process failure and reboot before any credential
    # replacement. Runtime must not supervise an unconfirmed Print Agent.
    $quiescing=$true
    Set-Service -Name $RuntimeService -StartupType Disabled -ErrorAction Stop
    Set-Service -Name $PrintService -StartupType Disabled -ErrorAction Stop
    Stop-ServiceSafe $RuntimeService
    Stop-ServiceSafe $PrintService

    $state['paired']=$false
    $state['pairing_phase']='credentials_pending'
    $state['pending_pairing_id']=$pairingId
    Save-PairingState $state
    $credentialsChanged=$true

    Write-Secret $runtimeToken ([string]$bundle.runtime_token)
    Write-Secret $localToken ([string]$bundle.local_token)

    $instanceId='runtime-'+[guid]::NewGuid().ToString('N')
    $healthPort=17621
    if(Test-Path -LiteralPath $runtimeConfig -PathType Leaf){
        try{
            $old=Get-Content -LiteralPath $runtimeConfig -Raw|ConvertFrom-Json
            if([string]$old.instanceId){$instanceId=[string]$old.instanceId}
            if([int]$old.healthPort-ge1024-and[int]$old.healthPort-le65535){$healthPort=[int]$old.healthPort}
        }catch{}
    }
    $cfg=[ordered]@{
        contractVersion=1
        instanceId=$instanceId
        dataRoot=(Join-Path $runtimeDir 'state')
        healthPort=$healthPort
        runtimeTokenFile=$runtimeToken
        localTokenFile=$localToken
        localBaseUrl=[string]$bundle.local_base_url
        printAgentServiceName=$PrintService
        supervisePrintAgent=$true
        triggers=@($bundle.runtime_triggers)
    }
    $cfg|ConvertTo-Json -Depth 8|Set-Content -LiteralPath $runtimeConfig -Encoding UTF8

    $private=Join-Path $transientRoot ('sokna-print-pair-'+[guid]::NewGuid().ToString('N')+'.json')
    $printPair=[ordered]@{server_base_url=[string]$bundle.local_base_url;token=[string]$bundle.print_agent_token;agent_name=$env:COMPUTERNAME;local_bridge_allowed_origin=[string]$bundle.local_bridge_allowed_origin}|ConvertTo-Json -Compress
    Write-PrivateJson $private $printPair
    & $printExe --provision-file $private|Out-Null
    if($LASTEXITCODE-ne0){throw 'Print Agent pairing failed.'}

    $state['pairing_phase']='confirm_pending'
    Save-PairingState $state
    $confirmAttempted=$true
    $confirm=Confirm-Pairing $endpoint $code $pairingId
    $confirmed=$true
    $state['pairing_phase']='confirmed_start_pending'
    Save-PairingState $state

    $packageVersion=''
    $manifestPath=Join-Path $InstallRoot 'payload-manifest.json'
    if(Test-Path -LiteralPath $manifestPath -PathType Leaf){
        try{$packageVersion=([string](Get-Content -LiteralPath $manifestPath -Raw|ConvertFrom-Json).package_version).Trim()}catch{}
    }
    if(-not$packageVersion){
        $versionPath=Join-Path $InstallRoot 'WINDOWS_SERVICES_VERSION.txt'
        if(Test-Path -LiteralPath $versionPath -PathType Leaf){$packageVersion=(Get-Content -LiteralPath $versionPath -Raw).Trim()}
    }
    $state['format']='sokna-windows-services-install-state-v1'
    $state['package_owner']='windows-services-packaging'
    if($packageVersion){$state['package_version']=$packageVersion}
    $state['install_root']=$InstallRoot
    $state['data_root']=$DataRoot
    $state['print_data_root']=$printDataRoot
    $state['paired']=$false
    $state['paired_at_utc']=[DateTime]::UtcNow.ToString('o')
    $state['local_base_url']=[string]$bundle.local_base_url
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
    Save-PairingState $state

    [ordered]@{success=$true;mode='pair';paired=$true;pairing_lifecycle='independent-v1';service_reinstall=$false;payload_replacement=$false;runtime_started=$startWhenPaired;print_agent_started=$true}|ConvertTo-Json -Compress
}
catch{
    # Once any credential could have changed, a rollback of only the Runtime
    # files cannot restore the DPAPI Print Agent secret. After an attempted
    # confirm it can also resurrect a server-revoked token. Fail closed instead.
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
        # Do not cancel a possibly committed server-side token rotation.
        if($exchanged -and -not $confirmAttempted){try{Post-Pairing $endpoint 'cancel' $code|Out-Null}catch{}}
    }else{
        if($exchanged){try{Post-Pairing $endpoint 'cancel' $code|Out-Null}catch{}}
        if($quiescing){
            # No credentials were changed. Restore the exact previous startup
            # policy and the state marker; only restart previously running services.
            try{
                Restore-Bytes $statePath $backupState
                Restore-Startup $PrintService $printStartup
                Restore-Startup $RuntimeService $runtimeStartup
                if($printWasRunning){Start-ServiceSafe $PrintService}
                if($runtimeWasRunning){Start-ServiceSafe $RuntimeService}
            }catch{}
        }
    }
    throw
}
finally{
    if($private){Remove-Item -LiteralPath $private -Force -ErrorAction SilentlyContinue}
    try{Remove-Item -LiteralPath $PlanFile -Force -ErrorAction SilentlyContinue}finally{Exit-PairingGate $gate}
}
