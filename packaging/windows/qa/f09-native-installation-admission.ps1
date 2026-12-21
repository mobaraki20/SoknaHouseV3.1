param([Parameter(Mandatory=$true)][string]$HostPath)
$ErrorActionPreference='Stop'
Set-StrictMode -Version Latest
if($env:GITHUB_ACTIONS-ne'true'-or$env:RUNNER_OS-ne'Windows'-or$env:RUNNER_ENVIRONMENT-ne'github-hosted'){throw 'DISPOSABLE_ONLY'}
function Need([bool]$b,[string]$why){if(!$b){throw $why}}
$hostPath=(Resolve-Path $HostPath).Path
$report=Join-Path (Split-Path $hostPath -Parent) 'sokna-admission.json'
$lab=Join-Path $env:RUNNER_TEMP ('sokna-f09-'+[guid]::NewGuid().ToString('N'))
$program=Join-Path $lab 'Existing Programs'
$data=Join-Path $lab 'Separate Data'
$wrong=Join-Path $lab 'Other Program'
$state=Join-Path $data 'setup/windows-services-state.json'
$cfg=Join-Path $data 'runtime/runtime-config.json'
$runtime=Join-Path $program 'Runtime/SoknaRuntimeService.exe'
$printKey='HKLM:\SOFTWARE\Sokna\Local\PrintWorker'
$uninstall='HKLM:\SOFTWARE\Microsoft\Windows\CurrentVersion\Uninstall\{7D6E9D44-9A2B-4D7E-8FB1-53C9375A84F1}_is1'
$default=Join-Path ([Environment]::GetFolderPath('CommonApplicationData')) 'SOKNA'
Need (!(Test-Path $default)-and!(Test-Path $printKey)-and!(Test-Path $uninstall)) 'EXISTING_FIXTURE_STATE'
Need (@(Get-Service | Where-Object Name -in @('SoknaRuntime','SoknaPrintWorker','SoknaMaintenanceSupervisor')).Count-eq0) 'EXISTING_SOKNA_SERVICES'
$checks=[ordered]@{}
function Inspect([string]$selected,[string]$mode,[string]$expected){
 if(Test-Path $report){Remove-Item $report -Force}
 $p=Start-Process $hostPath -ArgumentList @('--inspect-installation',('"'+$selected+'"'),$mode) -Wait -PassThru
 Need (Test-Path $report) 'MISSING_ADMISSION_REPORT'
 $r=Get-Content $report -Raw|ConvertFrom-Json
 Need ($r.code-ceq$expected-and$p.ExitCode-eq$(if($expected-eq'OK'){0}else{64})) ('ADMISSION_'+$expected+'_ACTUAL_'+$r.code+'_EXIT_'+$p.ExitCode)
 return $r
}
function SaveState($s){[IO.File]::WriteAllText($state,($s|ConvertTo-Json -Compress),[Text.UTF8Encoding]::new($true))}
$serviceMade=$false
try{
 $p=Start-Process $hostPath -ArgumentList '--admission-self-test' -Wait -PassThru
 Need ($p.ExitCode-eq0) 'PATH_RULES_SELFTEST'
 $checks.path_rules=$true
 $r=Inspect $program 'admit' 'OK'
 Need (!$r.existing-and$r.paired-eq$false-and$r.data_root-eq$default) 'FRESH_CLASSIFICATION'
 $checks.clean_no_evidence=$true
 New-Item -ItemType Directory -Force (Split-Path $runtime -Parent),(Split-Path $cfg -Parent),(Split-Path $state -Parent)|Out-Null
 Set-Content $runtime 'synthetic retained file; never executed' -Encoding UTF8
 Set-Content $cfg '{}' -Encoding UTF8
 New-Service -Name 'SoknaRuntime' -BinaryPathName ('"'+$runtime+'" --config "'+$cfg+'"') -StartupType Manual | Out-Null
 $serviceMade=$true
 $r=Inspect $wrong 'discover' 'INSTALL_STATE_MISSING_WITH_EVIDENCE'
 Need ($r.install_root-eq$program-and$r.data_root-eq$data-and$null-eq$r.paired-and!(Test-Path $state)) 'MISSING_STATE_NOT_FRESH'
 $checks.actual_scm_missing_marker_refused=$true
 $s=[ordered]@{format='sokna-windows-services-install-state-v2';package_owner='windows-services-packaging';package_version='1.1.29';install_root=$program;data_root=$data;paired=$true;pairing_phase='confirmed'}
 SaveState $s
 $before=(Get-FileHash $state).Hash
 $r=Inspect $wrong 'discover' 'OK'
 Need ($r.install_root-eq$program-and$r.data_root-eq$data-and$r.paired-and$r.version-eq'1.1.29') 'CUSTOM_DISCOVERY'
 $checks.actual_scm_independent_paths_and_bom=$true
 $null=Inspect $wrong 'admit' 'INSTALL_SELECT_DETECTED_ROOT'
 $checks.wrong_target_refused=$true
 $r=Inspect $program 'admit' 'OK'
 Need ($r.paired-and(Get-FileHash $state).Hash-eq$before) 'PAIRING_MARKER_UNCHANGED'
 $checks.exact_target_readonly=$true
 New-Item $uninstall -Force|Out-Null
 New-ItemProperty $uninstall -Name InstallLocation -Value $wrong -Force|Out-Null
 $null=Inspect $program 'admit' 'INSTALL_ROOT_CONFLICT'
 $checks.stale_uninstall_conflict=$true
 Remove-Item $uninstall -Force
 New-Item $printKey -Force|Out-Null
 New-ItemProperty $printKey -Name DataRoot -Value (Join-Path $wrong 'print-worker') -Force|Out-Null
 $null=Inspect $program 'admit' 'INSTALL_DATA_ROOT_CONFLICT'
 $checks.print_data_conflict=$true
 Set-ItemProperty $printKey -Name DataRoot -Value (Join-Path $data 'print-worker')
 $null=Inspect $program 'admit' 'OK'
 $checks.consistent_registry_data=$true
 $s.data_root=$wrong;SaveState $s
 $null=Inspect $program 'admit' 'INSTALL_STATE_ROOT_CONFLICT'
 $checks.marker_root_conflict=$true
 $s.data_root=$data;$s.Remove('package_version');SaveState $s
 $r=Inspect $program 'admit' 'OK'
 Need ($r.paired-and$r.version-ne'1.1.29') 'UNKNOWN_VERSION_NOT_GUESSED'
 $checks.version_missing_identity_stable=$true
 Set-Content $state '{invalid' -Encoding UTF8
 $bad=(Get-FileHash $state).Hash
 $null=Inspect $program 'admit' 'INSTALL_STATE_UNVERIFIED'
 Need ((Get-FileHash $state).Hash-eq$bad) 'CORRUPT_MARKER_MUTATED'
 $checks.corrupt_state_refused=$true
 $s.package_version='1.1.29';SaveState $s
 $checkpoint=Join-Path $data 'setup/pairing-resume-v1/checkpoint.dpapi'
 New-Item (Split-Path $checkpoint -Parent) -ItemType Directory -Force|Out-Null
 Set-Content $checkpoint 'synthetic checkpoint; never decrypted'
 $null=Inspect $program 'admit' 'WINDOWS_PAIRING_PENDING'
 $checks.pending_pairing_fence_preserved=$true
 Remove-Item $checkpoint
 Need ((Get-Service SoknaRuntime).Status-eq'Stopped'-and!(Test-Path $default)) 'READ_ONLY_SERVICE_OR_DEFAULT_DATA_CHANGED'
 $checks.no_service_start_or_default_root_created=$true
 $receipt=[ordered]@{status='PASS_F09_NATIVE_ADMISSION_ONLY';source=$env:GITHUB_SHA;checks=$checks;actual_scm_registration=$true;synthetic_fixture=$true;actual_install_upgrade=$false;production_authorized=$false}
 $receipt|ConvertTo-Json -Depth 6|Set-Content (Join-Path $env:RUNNER_TEMP 'f09-admission-receipt.json') -Encoding UTF8
 Write-Host ('PASS_F09_NATIVE_ADMISSION_ONLY '+$checks.Count)
}finally{
 if($serviceMade){& sc.exe delete SoknaRuntime|Out-Null}
 foreach($key in @($uninstall,$printKey)){if(Test-Path $key){Remove-Item $key -Force}}
 if(Test-Path $lab){Remove-Item $lab -Recurse -Force}
}
