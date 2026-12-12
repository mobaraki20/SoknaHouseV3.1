$ErrorActionPreference='Stop'
if($env:RUNNER_ENVIRONMENT-ne'github-hosted'){throw 'DISPOSABLE_RUNNER_REQUIRED'}
$work=Join-Path $env:RUNNER_TEMP 'c18-native-shell'
New-Item $work -ItemType Directory -Force | Out-Null
$out=Join-Path $env:RUNNER_TEMP 'c18-native-receipts'
New-Item $out -ItemType Directory -Force | Out-Null
$checks=[ordered]@{}
$target=Join-Path $work 'helper-install'
$helper=Join-Path $target 'SoknaPrerequisitesSetup.exe'
$old=(Resolve-Path 'previous/SOKNA-Prerequisites-Setup-1.0.24.exe').Path
$new=(Resolve-Path 'candidate/SOKNA-Prerequisites-Setup-1.0.25.exe').Path
function AssertHash($p,$h){if((Get-FileHash $p -Algorithm SHA256).Hash.ToLowerInvariant()-cne$h){throw "HASH_MISMATCH: $p"}}
AssertHash $old 'ad936d58d67d07df015419c4690588d4fde247df7332f299cf551325816473df'
AssertHash $new '119ff3df46792dca930561e84d2d747c0d5a01886cad7f5f051c63f6574de8f6'
function Install($exe,$name){
    $log=Join-Path $out "$name.log"
    $p=Start-Process -FilePath $exe -ArgumentList @('/VERYSILENT','/SUPPRESSMSGBOXES','/NORESTART','/SP-',('/DIR="'+$target+'"'),('/LOG="'+$log+'"'),'/TASKS=""') -Wait -PassThru
    return $p.ExitCode
}
if((Install $old 'baseline-124')-ne0 -or !(Test-Path $helper)){throw 'BASELINE_FIXTURE_FAILED'}
$oldHash=(Get-FileHash $helper).Hash.ToLowerInvariant()
$sentinel=Join-Path $target 'operator-preserve.txt'
Set-Content $sentinel 'C18 disposable sentinel' -Encoding utf8NoBOM
$sentinelHash=(Get-FileHash $sentinel).Hash.ToLowerInvariant()
$app=Start-Process -FilePath $helper -PassThru
try {
    for($i=0;$i-lt30;$i++){$app.Refresh();if($app.HasExited){throw 'HELPER_EXITED'};if($app.MainWindowHandle-ne0){break};Start-Sleep -Seconds 1}
    if($app.MainWindowHandle-eq0){throw 'HELPER_WINDOW_NOT_READY'}
    $blocked=Install $new '125-open-helper'
    $app.Refresh()
    if($blocked-eq0 -or $app.HasExited -or (Get-Content "$out/125-open-helper.log" -Raw)-notmatch'SOKNA_SETUP_BLOCKED_HELPER_OPEN_OR_UNVERIFIED'){throw 'OPEN_HELPER_GUARD_FAILED'}
    AssertHash $helper $oldHash
    $checks.upgrade_open_helper_blocked=$true
}finally{
    if(!$app.HasExited){if(!$app.CloseMainWindow() -or !$app.WaitForExit(30000)){throw 'HELPER_CLOSE_FAILED'}}
    $app.Dispose()
}
if((Install $new '125-upgrade')-ne0){throw 'UPGRADE_FAILED'}
$newHash=(Get-FileHash $helper).Hash.ToLowerInvariant()
if($newHash-ceq$oldHash -or (Get-Item $helper).VersionInfo.ProductVersion-cne'1.0.25'){throw 'VERSION_MISMATCH'}
AssertHash (Join-Path $target 'release-lock.json') 'd911181a462629459fe9941ae38ff652ac8d4be520185c257b4a68c984738d3b'
AssertHash $sentinel $sentinelHash
$checks.upgrade_124_to_125_exact_qa_installer=$true
if((Install $old '125-downgrade')-eq0 -or (Get-Content "$out/125-downgrade.log" -Raw)-notmatch'SOKNA_SETUP_BLOCKED_DOWNGRADE'){throw 'DOWNGRADE_GUARD_FAILED'}
AssertHash $helper $newHash
$checks.downgrade_refused=$true
if((Install $new '125-reinstall')-ne0){throw 'REINSTALL_FAILED'}
AssertHash $helper $newHash
AssertHash $sentinel $sentinelHash
$checks.reinstall_exact_bytes_and_unrelated_file_preserved=$true
[ordered]@{status='PASS_EXACT_C18_HELPER_SHELL_ONLY';source_commit=$env:GITHUB_SHA;installer_sha256='119ff3df46792dca930561e84d2d747c0d5a01886cad7f5f051c63f6574de8f6';installed_helper_sha256=$newHash;checks=$checks;actual_infrastructure_upgrade=$false;production_authorized=$false}|ConvertTo-Json -Depth 5|Set-Content "$out/native-shell-receipt.json" -Encoding utf8NoBOM
