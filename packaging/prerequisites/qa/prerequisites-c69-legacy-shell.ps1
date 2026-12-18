# C69: exact historical shell transitions; no claim of infrastructure upgrade.
$ErrorActionPreference='Stop'
if($env:RUNNER_ENVIRONMENT -ne 'github-hosted'){throw 'DISPOSABLE_RUNNER_REQUIRED'}
$version=$env:C69_ORIGIN_VERSION
if($version -notin @('1.0.23','1.0.24','1.0.25')){throw 'UNEXPECTED_ORIGIN'}
$proof=Join-Path $env:RUNNER_TEMP 'c69-prereq-legacy-proof'
New-Item $proof -ItemType Directory -Force|Out-Null
function Pin($p){(Get-FileHash -LiteralPath $p -Algorithm SHA256).Hash.ToLowerInvariant()}
function Need($ok,$msg){if(-not $ok){throw $msg}}
$old=@(Get-ChildItem legacy -Recurse -File -Filter "SOKNA-Prerequisites-Setup-$version.exe")
$new=@(Get-ChildItem exact1027 -Recurse -File -Filter 'SOKNA-Prerequisites-Setup-1.0.27.exe')
Need ($old.Count -eq 1 -and $new.Count -eq 1) 'EXE_INPUT_COUNT'
Need ((Pin $old[0].FullName) -ceq $env:C69_ORIGIN_SHA) 'ORIGIN_EXE_PIN'
Need ((Pin $new[0].FullName) -ceq 'b1314bfe294fa2d1c55e62182cc9dab67411c61519e4f030867ba195205d2b75') 'TARGET_EXE_PIN'
$key='HKLM:\SOFTWARE\Microsoft\Windows\CurrentVersion\Uninstall\{BF4DB10B-9F11-4A7A-8B02-1B090FC57B31}_is1'
Need (!(Test-Path $key)) 'UNEXPECTED_INSTALLATION'
foreach($svc in @('SoknaApache','SoknaMariaDB','SoknaRuntime','SoknaPrintWorker')){Need (!(Get-Service $svc -ErrorAction SilentlyContinue)) 'UNEXPECTED_SERVICE'}
$root=Join-Path $env:RUNNER_TEMP ('legacy custom location '+$version)
$helper=Join-Path $root 'SoknaPrerequisitesSetup.exe'
function Install($exe,$label,[switch]$first){
 $args=@('/VERYSILENT','/SUPPRESSMSGBOXES','/NORESTART','/SP-',('/LOG="'+$proof+'/'+$label+'.log"'),'/TASKS=""')
 if($first){$args+=('/DIR="'+$root+'"')}
 $p=Start-Process -FilePath $exe -ArgumentList $args -Wait -PassThru
 return $p.ExitCode
}
Need ((Install $old[0].FullName 'legacy' -first) -eq 0) 'LEGACY_SHELL_INSTALL_FAILED'
Need ((Get-ItemProperty $key).DisplayVersion -ceq $version) 'LEGACY_REGISTRY_IDENTITY'
Need ((Get-Item $helper).VersionInfo.ProductVersion -ceq $version) 'LEGACY_FILE_VERSION'
$oldHelperPin=Pin $helper
$sentinel=Join-Path $root 'operator-preserve.txt'
Set-Content $sentinel 'C69 synthetic unrelated data' -Encoding utf8NoBOM
$sentinelPin=Pin $sentinel
Need ((Install $new[0].FullName 'direct-1027') -eq 0) 'DIRECT_1027_NO_DIR_FAILED'
$reg=Get-ItemProperty $key
Need ($reg.DisplayVersion -ceq '1.0.27') 'TARGET_REGISTRY_VERSION'
Need ($reg.InstallLocation.TrimEnd('\') -ieq $root.TrimEnd('\')) 'CUSTOM_ROOT_NOT_AUTOMATICALLY_REUSED'
Need ((Pin $helper) -ceq 'ec4fde9714ec6844a85c2d84a340e2f77c58839851090c78e2429688ff733f24') 'TARGET_HELPER_PIN'
Need ((Pin (Join-Path $root 'release-lock.json')) -ceq 'b621cdbfbc75746b2d6a6477d3816f3c452bb6214cbd855cf00cd9f134b63754') 'TARGET_LOCK_PIN'
Need ((Pin $sentinel) -ceq $sentinelPin) 'RETAINED_FILE_LOST'
[ordered]@{status='PASS_EXACT_LEGACY_REGISTERED_SHELL_DIRECT_1027';origin=$version;origin_exe_sha256=(Pin $old[0].FullName);origin_helper_sha256=$oldHelperPin;target_exe_sha256=(Pin $new[0].FullName);target_helper_sha256=(Pin $helper);custom_location_discovered_without_dir=$true;sentinel_preserved=$true;intermediate_versions_installed=$false;infrastructure_upgrade_tested=$false;missing_all_markers_tested=$false;production_authorized=$false;source_commit=$env:GITHUB_SHA}|ConvertTo-Json -Depth 4|Set-Content "$proof/receipt.json" -Encoding utf8NoBOM
