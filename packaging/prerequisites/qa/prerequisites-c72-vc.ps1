$ErrorActionPreference='Stop'
if($env:RUNNER_ENVIRONMENT-ne'github-hosted'){throw 'DISPOSABLE_RUNNER_REQUIRED'}
$proof="$env:RUNNER_TEMP/c72-vc-proof";New-Item $proof -ItemType Directory|Out-Null
function Hash($p){(Get-FileHash $p -Algorithm SHA256).Hash.ToLowerInvariant()}
$old=(Get-ChildItem exact1027 -Recurse -File -Filter 'SOKNA-Prerequisites-Setup-1.0.27.exe'|Select-Object -First 1).FullName
if((Hash $old)-cne'b1314bfe294fa2d1c55e62182cc9dab67411c61519e4f030867ba195205d2b75'){throw 'OLD_EXE_PIN'}
choco install innosetup --yes --no-progress
if($LASTEXITCODE-ne0){throw 'INNO_UNAVAILABLE'}
& packaging/prerequisites/scripts/build-installer.ps1 -RepoRoot (Resolve-Path .).Path -OutputRoot "$env:RUNNER_TEMP/c72-build"
$exe="$env:RUNNER_TEMP/c72-build/installer/SOKNA-Prerequisites-Setup-1.0.28.exe"
$helper="$env:RUNNER_TEMP/c72-build/publish/SoknaPrerequisitesSetup.exe"
$lock="$env:RUNNER_TEMP/c72-build/publish/release-lock.json"
$loc="$env:RUNNER_TEMP/c72 custom shell"
$key='HKLM:\SOFTWARE\Microsoft\Windows\CurrentVersion\Uninstall\{BF4DB10B-9F11-4A7A-8B02-1B090FC57B31}_is1'
if(Test-Path $key){throw 'EXISTING_REGISTRATION_REFUSED'}
function Setup($file,$extra,$ok){
 $p=Start-Process $file -ArgumentList (@('/VERYSILENT','/SUPPRESSMSGBOXES','/NORESTART','/SP-','/TASKS=""')+$extra) -Wait -PassThru
 if(($p.ExitCode-eq0)-ne$ok){throw ('SHELL_EXIT_'+$p.ExitCode)}
}
Setup $old @(('/DIR="'+$loc+'"')) $true
if((Hash "$loc/SoknaPrerequisitesSetup.exe")-cne'ec4fde9714ec6844a85c2d84a340e2f77c58839851090c78e2429688ff733f24'){throw 'OLD_HELPER_PIN'}
Set-Content "$loc/operator-preserve.txt" 'disposable-preserve'
Remove-ItemProperty $key DisplayVersion
Setup $exe @() $true
if((Hash "$loc/SoknaPrerequisitesSetup.exe")-cne(Hash $helper) -or (Hash "$loc/release-lock.json")-cne(Hash $lock) -or (Get-ItemProperty $key).DisplayVersion-ne'1.0.28' -or (Get-Content "$loc/operator-preserve.txt")-ne'disposable-preserve'){throw 'UPGRADE_READBACK'}
$p=Start-Process "$loc/SoknaPrerequisitesSetup.exe" -ArgumentList '--self-test-vc-runtime-policy' -Wait -PassThru
if($p.ExitCode-ne0){throw 'VC_POLICY_MATRIX'}
Remove-ItemProperty $key DisplayVersion
Setup $exe @() $true
if((Get-ItemProperty $key).DisplayVersion-ne'1.0.28'){throw 'CURRENT_IDENTITY_REPAIR'}
Set-ItemProperty $key DisplayVersion '1.0.99'
Setup $exe @() $false
if((Hash "$loc/SoknaPrerequisitesSetup.exe")-cne(Hash $helper) -or (Get-ItemProperty $key).DisplayVersion-ne'1.0.99'){throw 'DOWNGRADE_MUTATION'}
Set-ItemProperty $key DisplayVersion '1.0.28'
Copy-Item $exe,$lock "$proof/"
[ordered]@{status='PASS_C72_VC_POLICY_AND_EXACT_SHELL_SCOPE';installer_sha256=(Hash $exe);helper_sha256=(Hash $helper);lock_sha256=(Hash $lock);policy_matrix_10=$true;direct_1027_missing_label_custom_shell=$true;same_version_marker_repair=$true;higher_refused=$true;native_vc_install_tested=$false;offline_native_tested=$false;production_authorized=$false;source_commit=$env:GITHUB_SHA}|ConvertTo-Json|Set-Content "$proof/receipt.json"
