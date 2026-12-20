$ErrorActionPreference='Stop'
if($env:GITHUB_ACTIONS-ne'true' -or $env:RUNNER_ENVIRONMENT-ne'github-hosted' -or $env:RUNNER_OS-ne'Windows'){throw 'DISPOSABLE_RUNNER_REQUIRED'}
foreach($svc in @('SoknaApache','SoknaMariaDB','SoknaMaintenanceSupervisor')){if(Get-Service $svc -ErrorAction SilentlyContinue){throw 'EXISTING_SERVICE_REFUSED'}}
function C77Require($ok,$code){if(!$ok){throw $code}}
function C77Hash($p){(Get-FileHash $p -Algorithm SHA256).Hash.ToLowerInvariant()}
$kitRoot=(Resolve-Path 'exact-kit').Path
$manifest=Get-Content (Join-Path $kitRoot 'kit-manifest.json') -Raw|ConvertFrom-Json
C77Require ($manifest.source_commit-ceq'873800d0fb6f5fee8fbd633939b3cfe19ea37102' -and $manifest.status-ceq'QA_ONLY_NOT_INSTALL' -and !$manifest.production_authorized -and $manifest.files.Count-eq8) 'EXACT_KIT_SCOPE'
foreach($f in $manifest.files){C77Require ($f.file-eq[IO.Path]::GetFileName($f.file)) 'KIT_PATH';$p=Join-Path $kitRoot $f.file;C77Require ((Get-Item $p).Length-eq$f.size -and (C77Hash $p)-ceq$f.sha256) ('KIT_PIN_'+$f.file)}
C77Require ((C77Hash (Join-Path $kitRoot 'SOKNA-Prerequisites-Setup-1.0.29.exe'))-ceq'48241d69eaa63e31456f57c2c349822ab3e589d78217ea194d21f9de07db2828') 'EXACT_1029_INSTALLER'
C77Require ((C77Hash (Join-Path $kitRoot 'release-lock.json'))-ceq'd710676304b95094af6d45ad651fd04460437abd5dcf48485eb90da8869dad7d') 'EXACT_1029_LOCK'
$case=$env:SOKNA_C77_OFFLINE_CASE
if($case-notin@('absent-runtime','network-only')){throw 'OFFLINE_CASE_REQUIRED'}
$reg='HKLM:\SOFTWARE\Microsoft\VisualStudio\14.0\VC\Runtimes\x64'
function C77RuntimeAbsent {
 $r=Get-ItemProperty $reg -ErrorAction SilentlyContinue
 $dlls=@('vcruntime140.dll','vcruntime140_1.dll','msvcp140.dll')
 return ((!$r -or ($r.Installed-eq0 -and [string]::IsNullOrWhiteSpace($r.Version))) -and @($dlls|Where-Object {Test-Path (Join-Path ([Environment]::SystemDirectory) $_)}).Count-eq0)
}
# Only vendor-supported uninstall in a disposable hosted VM. No registry/DLL deletion.
if($case-eq'absent-runtime' -and !(C77RuntimeAbsent)){
 $paths=@('HKLM:\SOFTWARE\Microsoft\Windows\CurrentVersion\Uninstall\*','HKLM:\SOFTWARE\WOW6432Node\Microsoft\Windows\CurrentVersion\Uninstall\*')
 # Microsoft bundle naming can be 2015-era or v14; retain explicit x64 and signed vendor checks.
 $inventory=@(Get-ItemProperty $paths -ErrorAction SilentlyContinue|Where-Object {$_.DisplayName-match'^Microsoft Visual C\+\+' -and $_.DisplayName-match'(Redistributable|Runtime)'})
 $inventory|ForEach-Object {Write-Host ('VC registration: '+$_.DisplayName+' | '+$_.DisplayVersion+' | '+$_.Publisher)}
 $bundles=@($inventory|Where-Object {$_.DisplayName-match'^Microsoft Visual C\+\+ (?:2015(?:[-–][0-9]+)*|v14) Redistributable \(x64\)(?:\s|$)' -and $_.Publisher-eq'Microsoft Corporation'})
 Write-Host ('Registered x64 bundle records: '+$bundles.Count)
 C77Require ($bundles.Count-ge1 -and $bundles.Count-le4) 'VC_ABSENT_FIXTURE_VENDOR_UNINSTALL_REQUIRED'
 $vendors=@(foreach($bundle in $bundles){
  $cmd=$bundle.QuietUninstallString;if(!$cmd){$cmd=$bundle.UninstallString}
  C77Require ($cmd-match '^\s*"([^"\r\n]+\.exe)"') 'VC_VENDOR_UNINSTALL_PATH'
  $vendor=[IO.Path]::GetFullPath($Matches[1]);$cacheRoot=[IO.Path]::GetFullPath((Join-Path $env:ProgramData 'Package Cache')+'\')
  C77Require ($vendor.StartsWith($cacheRoot,[StringComparison]::OrdinalIgnoreCase) -and (Test-Path $vendor)) 'VC_VENDOR_UNINSTALL_OWNERSHIP'
  $sig=Get-AuthenticodeSignature $vendor
  C77Require ($sig.Status-eq'Valid' -and $sig.SignerCertificate.Subject-like '*Microsoft Corporation*') 'VC_VENDOR_UNINSTALL_SIGNATURE'
  $vendor
 })|Select-Object -Unique
 foreach($vendor in $vendors){
  $u=Start-Process $vendor -ArgumentList @('/uninstall','/quiet','/norestart') -Wait -PassThru
  C77Require ($u.ExitCode-eq0) 'VC_VENDOR_UNINSTALL_FAILED_OR_REBOOT_NEEDED'
 }
 C77Require (C77RuntimeAbsent) 'VC_RUNTIME_NOT_GENUINELY_ABSENT'
}
# Resolve and demonstrate actual external TCP availability before disconnect.
$probeIP=([Net.Dns]::GetHostAddresses('github.com')|Where-Object {$_.AddressFamily-eq'InterNetwork'}|Select-Object -First 1).IPAddressToString
function C77Probe {
 $client=New-Object Net.Sockets.TcpClient
 try{$a=$client.BeginConnect($probeIP,443,$null,$null);if(!$a.AsyncWaitHandle.WaitOne(4000)){return $false};$client.EndConnect($a);return $client.Connected}catch{return $false}finally{$client.Dispose()}
}
C77Require ($probeIP -and (C77Probe)) 'BASELINE_EXTERNAL_TCP_UNAVAILABLE'
$adapters=@(Get-NetAdapter|Where-Object Status -eq 'Up')
C77Require ($adapters.Count-gt0) 'NO_ACTIVE_NETWORK_ADAPTER'
function C77AssertOffline { C77Require (@(Get-NetAdapter|Where-Object Status -eq 'Up').Count-eq0 -and !(C77Probe)) 'NETWORK_NOT_ACTUALLY_DISCONNECTED' }
# Generate the existing native clean UI harness with exact immutable inputs, not a new installer.
$src=Get-Content 'packaging/prerequisites/qa/prerequisites-clean-c36.ps1' -Raw
function C77Replace($s,$a,$b){C77Require ($s.IndexOf($a)-ge0 -and $s.IndexOf($a)-eq$s.LastIndexOf($a)) 'C77_HARNESS_ANCHOR';return $s.Replace($a,$b)}
$first=$src.IndexOf('$outer=');$last=$src.IndexOf('$checks=[ordered]@{')
C77Require ($first-gt0 -and $last-gt$first) 'C77_INPUT_ANCHORS'
$inputs=@'
$outer=Join-Path $kitRoot 'SOKNA-Prerequisites-Setup-1.0.29.exe'
$lockPath=Join-Path $kitRoot 'release-lock.json'
$lock=Get-Content $lockPath -Raw|ConvertFrom-Json
$c72=$true;$f09Retained=$false;$f09Clean=$false
Need ($lock.artifacts.Count-eq4) 'FOUR_DEPENDENCIES_REQUIRED'
foreach($a in $lock.artifacts){
 $dst=Join-Path $kit $a.filename
 Copy-Item (Join-Path $kitRoot $a.filename) $dst
 Need ((Get-Item $dst).Length-eq$a.size -and (Hash $dst)-ceq$a.sha256) ('EXACT_DEPENDENCY_'+$a.dependency)
 if($a.authenticode.required){$sig=Get-AuthenticodeSignature $dst;Need ($sig.Status-eq'Valid' -and $sig.SignerCertificate.Subject-like ('*'+$a.authenticode.publisher_contains+'*')) ('AUTHENTICODE_'+$a.dependency)}
 Need (!(Test-Path (Join-Path $cache $a.filename)) -and !(Test-Path (Join-Path $cache ($a.filename+'.partial')))) 'CACHE_NOT_EMPTY'
}
if($case-eq'absent-runtime'){Need (C77RuntimeAbsent) 'VC_RUNTIME_NOT_GENUINELY_ABSENT_BEFORE_SHELL'}
'@
$src=$src.Substring(0,$first)+$inputs+"`n"+$src.Substring($last)
$first=$src.IndexOf('# Local inputs only:');$last=$src.IndexOf('Add-Type -AssemblyName UIAutomationClient')
C77Require ($first-gt0 -and $last-gt$first) 'C77_OFFLINE_ANCHORS'
$src=$src.Substring(0,$first)+"C77AssertOffline`nif(`$case-eq'absent-runtime'){Need (C77RuntimeAbsent) 'VC_RUNTIME_NOT_ABSENT_AFTER_SHELL'}`n"+$src.Substring($last)
$src=C77Replace $src '072e0d6df0525ea62f6fe6ede01b9f25e5db89a2f77e6426725908b0db1bc3cf' 'ee951dc20a29b752bc50417088752ecd32746b5c186db6a49ccb250d79f222bb'
$src=C77Replace $src 'PASS_EXACT_1028_NATIVE_LOCAL_INPUT_SCOPE' 'PASS_C77_EXACT_1029_NATIVE_DISCONNECTED_NETWORK'
$src=C77Replace $src 'vc_missing_at_start=($priorVersion-eq[version]''0.0.0.0'');vc_compatible_preserved=$preserved;harness_preinstalled_vc=$false;physical_network_disconnected=$false' 'vc_missing_at_start=($case-eq''absent-runtime'' -and $priorVersion-eq[version]''0.0.0.0'');vc_compatible_preserved=$preserved;harness_preinstalled_vc=$false;physical_network_disconnected=$true;test_case=$case'
$src=C77Replace $src "  Set-Content `"`$proof/ui-phase.txt`" 'C72_NATIVE_VALIDATED'" "  C77AssertOffline`n  if(`$case-eq'absent-runtime'){Need (`$vendorRun -and !`$preserved -and `$priorVersion-eq[version]'0.0.0.0') 'ABSENT_VC_NATIVE_VENDOR_NOT_EXECUTED'}`n  Set-Content `"`$proof/ui-phase.txt`" 'C77_NATIVE_VALIDATED'"
# Do not leave a success receipt if final offline verification fails.
$src=C77Replace $src "  [ordered]@{status='PASS_C77_EXACT_1029_NATIVE_DISCONNECTED_NETWORK'" "  C77AssertOffline`n  if(`$case-eq'absent-runtime'){Need (`$vendorRun -and !`$preserved -and `$priorVersion-eq[version]'0.0.0.0') 'ABSENT_VC_NATIVE_VENDOR_NOT_EXECUTED'}`n  [ordered]@{status='PASS_C77_EXACT_1029_NATIVE_DISCONNECTED_NETWORK'"
$generated=Join-Path $env:RUNNER_TEMP 'c77-exact-clean-generated.ps1'
Set-Content $generated $src -Encoding utf8
$tokens=$null;$errors=$null;[void][System.Management.Automation.Language.Parser]::ParseFile($generated,[ref]$tokens,[ref]$errors)
C77Require ($errors.Count-eq0) 'GENERATED_HARNESS_PARSE_ERROR'
# Disable actual VM adapters only for this native test. Independent timed recovery
# restores connectivity even if this process fails before the finally block.
$watchdog=Start-Job -ArgumentList (, @($adapters.Name)) -ScriptBlock {param($names);Start-Sleep -Seconds 1200;foreach($n in $names){Enable-NetAdapter -Name $n -Confirm:$false -ErrorAction SilentlyContinue}}
try{
 foreach($adapter in $adapters){Disable-NetAdapter -Name $adapter.Name -Confirm:$false -ErrorAction Stop}
 C77AssertOffline
 & $generated
 C77AssertOffline
 $r=Get-Content "$env:RUNNER_TEMP/c36-proof/c72-vc-native-receipt.json" -Raw|ConvertFrom-Json
 C77Require ($r.status-ceq'PASS_C77_EXACT_1029_NATIVE_DISCONNECTED_NETWORK' -and $r.test_case-eq$case -and ($case-ne'absent-runtime' -or ($r.vc_missing_at_start -and $r.vc_vendor_process_executed)) -and $r.physical_network_disconnected -and !$r.production_authorized) 'C77_RECEIPT_SCOPE'
}finally{
 foreach($adapter in $adapters){Enable-NetAdapter -Name $adapter.Name -Confirm:$false -ErrorAction SilentlyContinue}
 Stop-Job $watchdog -ErrorAction SilentlyContinue;Remove-Job $watchdog -Force -ErrorAction SilentlyContinue
}
