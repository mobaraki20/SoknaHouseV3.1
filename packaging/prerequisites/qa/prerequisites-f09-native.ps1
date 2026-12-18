$ErrorActionPreference='Stop'
if($env:RUNNER_ENVIRONMENT-ne'github-hosted'){throw 'DISPOSABLE_RUNNER_REQUIRED'}
$proof="$env:RUNNER_TEMP/f09-proof"; New-Item -ItemType Directory -Force $proof|Out-Null
$old=(Get-ChildItem exact1026 -Recurse -File -Filter 'SOKNA-Prerequisites-Setup-1.0.26.exe'|Select-Object -First 1).FullName
if((Get-FileHash $old).Hash.ToLowerInvariant()-cne'7cc82e5e03cba623ecbe3f64dbf13579f09bd7a28f7a8a1873e3a98db222b3e3'){throw 'OLD_EXE_PIN'}
$target="$env:RUNNER_TEMP/f09 custom shell"
$key='HKLM:\SOFTWARE\Microsoft\Windows\CurrentVersion\Uninstall\{BF4DB10B-9F11-4A7A-8B02-1B090FC57B31}_is1'
if(Test-Path $key){throw 'UNEXPECTED_HOST_REGISTRATION'}
function Invoke-Shell($exe,$label,$expected){
 $args=@('/VERYSILENT','/SUPPRESSMSGBOXES','/NORESTART','/SP-',('/DIR="'+$target+'"'),('/LOG="'+$proof+'/'+$label+'.log"'),'/TASKS=""')
 $p=Start-Process -FilePath $exe -ArgumentList $args -Wait -PassThru
 if(($p.ExitCode-eq0)-ne$expected){throw ('UNEXPECTED_EXIT:'+$label+':'+$p.ExitCode)}
}
function Pin($p){(Get-FileHash -LiteralPath $p).Hash.ToLowerInvariant()}
Invoke-Shell $old 'original-1026' $true
$helper=Join-Path $target 'SoknaPrerequisitesSetup.exe'
$lock=Join-Path $target 'release-lock.json'
$oldPin=Pin $helper
if($oldPin-cne'15c16bd1f79950bed0b2f015660af7206010f698553e283aa32cc7d3a4811902'){throw 'ORIGINAL_HELPER_PIN'}
if((Pin $lock)-cne'b621cdbfbc75746b2d6a6477d3816f3c452bb6214cbd855cf00cd9f134b63754'){throw 'ORIGINAL_LOCK'}
Set-Content "$target/operator-preserve.txt" 'f09-synthetic-retained' -Encoding utf8NoBOM
$oldBytes=[IO.File]::ReadAllBytes($helper)
if((Get-ItemProperty $key).DisplayVersion-ne'1.0.26'){throw 'ORIGIN_VERSION'}
[ordered]@{original_installer_sha256=(Pin $old);known_1026_helper_sha256=$oldPin;original_lock_sha256=(Pin $lock);production_authorized=$false}|ConvertTo-Json|Set-Content "$proof/origin-pins.json"
choco install innosetup --yes --no-progress
if($LASTEXITCODE-ne0){throw 'INNO_UNAVAILABLE'}
& packaging/prerequisites/scripts/build-installer.ps1 -RepoRoot (Resolve-Path .).Path -OutputRoot "$env:RUNNER_TEMP/f09-build" -Known1026HelperSha256 $oldPin
$exe="$env:RUNNER_TEMP/f09-build/installer/SOKNA-Prerequisites-Setup-1.0.27.exe"
$newHelper="$env:RUNNER_TEMP/f09-build/publish/SoknaPrerequisitesSetup.exe"
$newPin=Pin $newHelper
$actual=@()
foreach($path in @($exe,$newHelper)){
 $vi=(Get-Item $path).VersionInfo
 $actual+=[ordered]@{name=(Split-Path $path -Leaf);file_version=$vi.FileVersion;product_version=$vi.ProductVersion;file_numeric=('{0}.{1}.{2}.{3}' -f $vi.FileMajorPart,$vi.FileMinorPart,$vi.FileBuildPart,$vi.FilePrivatePart);product_numeric=('{0}.{1}.{2}.{3}' -f $vi.ProductMajorPart,$vi.ProductMinorPart,$vi.ProductBuildPart,$vi.ProductPrivatePart)}
}
$actual|ConvertTo-Json -Depth 4|Set-Content "$proof/version-resources.json"
Copy-Item $exe "$proof/"
foreach($row in $actual){if($row.file_numeric-cne'1.0.27.0' -or $row.product_numeric-cne'1.0.27.0' -or $row.product_version.Trim()-cne'1.0.27'){throw 'VERSION_METADATA_MISMATCH'}}

Set-ItemProperty $key DisplayVersion '1.0.26 (x64)'
Invoke-Shell $old 'old-guard-reproduced' $false
if((Pin $helper)-cne$oldPin -or (Pin $lock)-cne(Pin 'packaging/prerequisites/inputs/release-lock.json')){throw 'OLD_GUARD_MUTATED'}
Invoke-Shell $exe 'recover-legacy-label' $true
if((Pin $helper)-cne$newPin -or (Get-ItemProperty $key).DisplayVersion-ne'1.0.27'){throw 'UPGRADE_READBACK'}
if((Get-Content "$target/operator-preserve.txt" -Raw).Trim()-cne'f09-synthetic-retained'){throw 'SENTINEL_LOST'}
Remove-ItemProperty $key DisplayVersion
Invoke-Shell $exe 'same-version-missing-marker' $true
if((Pin $helper)-cne$newPin -or (Get-ItemProperty $key).DisplayVersion-ne'1.0.27'){throw 'MARKER_REPAIR_READBACK'}
foreach($case in @(@('higher-registry','1.0.99'),@('conflicting-registry','1.0.26'),@('unknown-label','future version'))){
 Set-ItemProperty $key DisplayVersion $case[1]
 Invoke-Shell $exe $case[0] $false
 if((Pin $helper)-cne$newPin -or (Get-ItemProperty $key).DisplayVersion-cne$case[1]){throw 'REFUSAL_MUTATED'}
}
Set-ItemProperty $key DisplayVersion '1.0.27'
$good=[IO.File]::ReadAllBytes($helper)
[IO.File]::WriteAllBytes($helper,$oldBytes)
Invoke-Shell $exe 'file-registry-conflict' $false
if((Pin $helper)-cne$oldPin){throw 'CONFLICT_MUTATED'}
[IO.File]::WriteAllBytes($helper,$good)
Remove-Item $key -Recurse
Invoke-Shell $exe 'missing-key-custom-path' $true
if((Pin $helper)-cne$newPin -or (Get-ItemProperty $key).DisplayVersion-ne'1.0.27' -or (Get-Content "$target/operator-preserve.txt" -Raw).Trim()-cne'f09-synthetic-retained'){throw 'CUSTOM_RECOVERY_READBACK'}
Copy-Item $exe "$proof/"
Copy-Item 'packaging/prerequisites/inputs/release-lock.json' "$proof/"
[ordered]@{status='PASS_F09_EXACT_SHELL_IDENTITY_SCOPE';source_commit=$env:GITHUB_SHA;installer_sha256=(Pin $exe);helper_sha256=$newPin;known_1026_helper_sha256=$oldPin;lock_sha256=(Pin $lock);old_guard_reproduced=$true;matching_legacy_label_recovered=$true;missing_version_recovered=$true;missing_key_custom_path_recovered=$true;higher_registry_refused=$true;conflicting_registry_refused=$true;unknown_label_refused=$true;file_registry_conflict_refused=$true;custom_path_and_sentinel_preserved=$true;actual_infrastructure_upgrade_tested=$false;production_authorized=$false}|ConvertTo-Json|Set-Content "$proof/f09-receipt.json"
