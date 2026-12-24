param([Parameter(Mandatory=$true)][string]$HostPath,[Parameter(Mandatory=$true)][string]$CoreInstaller)
$ErrorActionPreference='Stop'
Set-StrictMode -Version Latest
if($env:GITHUB_ACTIONS-ne'true'-or$env:RUNNER_OS-ne'Windows'-or$env:RUNNER_ENVIRONMENT-ne'github-hosted'){throw 'DISPOSABLE_ONLY'}
function Need([bool]$b,[string]$why){if(!$b){throw $why}}
$hostPath=(Resolve-Path $HostPath).Path
$coreInstaller=(Resolve-Path $CoreInstaller).Path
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
function Inspect([string]$selected,[string]$mode,[string]$expected,[string]$dataHint=''){
 if(Test-Path $report){Remove-Item $report -Force}
 $argsList=@('--inspect-installation',('"'+$selected+'"'),$mode)
 if($dataHint){$argsList+=('"'+$dataHint+'"')}
 $p=Start-Process $hostPath -ArgumentList $argsList -Wait -PassThru
 Need (Test-Path $report) 'MISSING_ADMISSION_REPORT'
 $r=Get-Content $report -Raw|ConvertFrom-Json
 Need ($r.code-ceq$expected-and$p.ExitCode-eq$(if($expected-eq'OK'){0}else{64})) ('ADMISSION_'+$expected+'_ACTUAL_'+$r.code+'_EXIT_'+$p.ExitCode)
 return $r
}
function RunCore([string]$dir,[string]$name,[string]$dataHint=''){
 $log=Join-Path $lab ($name+'.log')
 $argsList=@('/VERYSILENT','/SUPPRESSMSGBOXES','/NORESTART','/SP-',('/DIR="'+$dir+'"'),'/NOICONS',('/LOG="'+$log+'"'))
 if($dataHint){$argsList+=('/SOKNA_DATA_ROOT="'+$dataHint+'"')}
 $p=Start-Process $coreInstaller -ArgumentList $argsList -Wait -PassThru
 return [pscustomobject]@{Code=$p.ExitCode;Log=(Get-Content $log -Raw)}
}
function SaveState($s){[IO.File]::WriteAllText($state,($s|ConvertTo-Json -Compress),[Text.UTF8Encoding]::new($true))}
$serviceMade=$false
try{
 $p=Start-Process $hostPath -ArgumentList '--admission-self-test' -Wait -PassThru
 Need ($p.ExitCode-eq0) 'PATH_RULES_SELFTEST'
 $checks.path_rules=$true
 $p=Start-Process $hostPath -ArgumentList '--host-self-test' -Wait -PassThru
 Need ($p.ExitCode-eq0) 'LIFECYCLE_RECEIPT_SELFTEST'
 $checks.lifecycle_receipt_identity_and_atomic_write=$true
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
 $legacy=Join-Path $program 'print-worker/retained-witness.txt'
 New-Item (Split-Path $legacy -Parent) -ItemType Directory -Force|Out-Null
 Set-Content $legacy 'synthetic retained legacy tree'
 $oldLegacy=(Get-FileHash $legacy).Hash
 $r=RunCore $program 'blocked-before-copy'
 Need ($r.Code-ne0-and$r.Log.Contains('INSTALL_STATE_MISSING_WITH_EVIDENCE')-and!(Test-Path (Join-Path $program 'f09-fixture-copy-witness.txt'))-and!(Test-Path $state)-and(Get-FileHash $legacy).Hash-eq$oldLegacy) 'INNO_WROTE_BEFORE_ADMISSION'
 $checks.actual_inno_pre_copy_refusal=$true
 $s=[ordered]@{format='sokna-windows-services-install-state-v2';package_owner='windows-services-packaging';package_version='1.1.29';install_root=$program;data_root=$data;print_data_root=(Join-Path $data 'print-worker');paired=$true;pairing_phase='confirmed'}
 SaveState $s
 $printRoot=Join-Path $data 'print-worker'
 New-Item -ItemType Directory -Force $printRoot|Out-Null
 Set-Content (Join-Path $printRoot 'config.json') '{}' -Encoding UTF8
 [IO.File]::WriteAllBytes((Join-Path $printRoot 'secret.dat'),[byte[]](1,2,3,4))
 New-Item $printKey -Force|Out-Null
 New-ItemProperty $printKey -Name DataRoot -Value $printRoot -Force|Out-Null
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
 $null=Inspect $program 'admit' 'OK'
 $checks.stale_empty_uninstall_hint_ignored=$true
 New-Item -ItemType Directory -Force (Join-Path $wrong 'Runtime')|Out-Null
 $null=Inspect $program 'admit' 'INSTALL_ROOT_CONFLICT'
 $checks.second_program_tree_conflict=$true
 Remove-Item $wrong -Recurse -Force
 Remove-Item $uninstall -Force
 $wrongPrint=Join-Path $wrong 'print-worker'
 New-Item -ItemType Directory -Force $wrongPrint|Out-Null
 Set-Content (Join-Path $wrongPrint 'config.json') '{}' -Encoding UTF8
 [IO.File]::WriteAllBytes((Join-Path $wrongPrint 'secret.dat'),[byte[]](5,6,7,8))
 Set-ItemProperty $printKey -Name DataRoot -Value $wrongPrint
 $s.print_data_root=$wrongPrint;SaveState $s
 $r=Inspect $program 'admit' 'OK'
 Need ($r.print_data_root-eq(Join-Path $wrong 'print-worker')-and$r.data_root-eq$data) 'INDEPENDENT_PRINT_ROOT_NOT_DISCOVERED'
 $checks.independent_print_root_discovered=$true
 $print32='HKLM:\SOFTWARE\WOW6432Node\Sokna\Local\PrintWorker'
 New-Item $print32 -Force|Out-Null
 New-ItemProperty $print32 -Name DataRoot -Value (Join-Path $data 'print-worker') -Force|Out-Null
 $null=Inspect $program 'admit' 'INSTALL_PRINT_DATA_ROOT_CONFLICT'
 $checks.print_data_conflict=$true
 Set-ItemProperty $print32 -Name DataRoot -Value (Join-Path $wrong 'print-worker')
 $null=Inspect $program 'admit' 'OK'
 $checks.consistent_registry_print_root=$true
 $maint=Join-Path $program 'Maintenance/App/SoknaMaintenanceSupervisor.exe'
 New-Item -ItemType Directory -Force (Split-Path $maint -Parent)|Out-Null
 Set-Content $maint 'synthetic never executed'
 try{
  New-Service -Name 'SoknaMaintenanceSupervisor' -BinaryPathName ('"'+$maint+'" --data-root "'+(Join-Path $data 'Maintenance')+'"') -StartupType Manual|Out-Null
  $null=Inspect $program 'admit' 'OK'
  $checks.actual_maintenance_independent_data_argument=$true
  $reg='HKLM:\SYSTEM\CurrentControlSet\Services\SoknaMaintenanceSupervisor'
  Set-ItemProperty $reg -Name ImagePath -Value ('"'+$maint+'"')
  $null=Inspect $program 'admit' 'INSTALL_DATA_ROOT_CONFLICT'
  $checks.maintenance_wrong_default_data_refused=$true
 }finally{
  & sc.exe delete SoknaMaintenanceSupervisor|Out-Null
  for($n=0;$n-lt20-and(Test-Path 'HKLM:\SYSTEM\CurrentControlSet\Services\SoknaMaintenanceSupervisor');$n++){Start-Sleep -Milliseconds 500}
 }
 Need (!(Test-Path 'HKLM:\SYSTEM\CurrentControlSet\Services\SoknaMaintenanceSupervisor')) 'MAINTENANCE_FIXTURE_DELETE_NOT_COMPLETE'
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
 $version=[version][Diagnostics.FileVersionInfo]::GetVersionInfo($hostPath).FileVersion
 $s.package_version=('{0}.{1}.{2}'-f$version.Major,$version.Minor,($version.Build+1));SaveState $s
 $r=RunCore $program 'newer-foundation'
 Need ($r.Code-ne0-and$r.Log.Contains('INSTALL_FOUNDATION_NEWER')-and!(Test-Path (Join-Path $program 'f09-fixture-copy-witness.txt'))) 'NEWER_FOUNDATION_OVERWRITTEN'
 $checks.newer_foundation_blocked_before_copy=$true
 $s.package_version='1.1.29';SaveState $s
 $outside=Join-Path $lab 'External'
 New-Item -ItemType Directory $outside|Out-Null
 $junction=Join-Path $program 'guarded'
 New-Item -ItemType Junction -Path $junction -Target $outside|Out-Null
 try {
   $r=RunCore $program 'junction'
   Need ($r.Code-ne0-and$r.Log.Contains('WINDOWS_OPERATION_REPARSE_REFUSED')-and!(Test-Path (Join-Path $outside 'witness.txt'))) 'COPY_REPARSE_NOT_BLOCKED'
   $checks.copy_reparse_blocked_before_copy=$true
 }finally{[IO.Directory]::Delete($junction)}
 New-Item $uninstall -Force|Out-Null
 New-ItemProperty $uninstall -Name InstallLocation -Value $wrong -Force|Out-Null
 New-ItemProperty $uninstall -Name DisplayVersion -Value '9.9.9' -Force|Out-Null
 $stateBeforeCopy=(Get-FileHash $state).Hash
 $r=RunCore $wrong 'valid-custom-path-copy'
 Need ($r.Code-eq0-and(Test-Path (Join-Path $program 'f09-fixture-copy-witness.txt'))-and!(Test-Path (Join-Path $wrong 'f09-fixture-copy-witness.txt'))) 'INNO_DISCOVERED_ROOT_NOT_USED'
 Need ((Get-FileHash $state).Hash-eq$stateBeforeCopy-and(Get-FileHash $legacy).Hash-eq$oldLegacy-and!(Test-Path $default)-and(Get-Service SoknaRuntime).Status-eq'Stopped') 'INNO_CUSTOM_SHELL_COPY_MUTATED_STATE'
 $checks.actual_inno_selected_real_program_root=$true
 $checks.actual_inno_retained_legacy_and_data=$true
 $checks.stale_registry_version_did_not_block=$true
 & sc.exe delete SoknaRuntime|Out-Null
 for($n=0;$n-lt20-and(Get-Service SoknaRuntime -ErrorAction SilentlyContinue);$n++){Start-Sleep -Milliseconds 500}
 Need (!(Get-Service SoknaRuntime -ErrorAction SilentlyContinue)) 'SCM_DELETE_NOT_COMPLETE'
 $serviceMade=$false
 Remove-Item $uninstall -Force
 $null=Inspect $program 'admit' 'INSTALL_STATE_MISSING_WITH_EVIDENCE'
 $r=Inspect $program 'admit' 'OK' $data
 Need ($r.data_root-eq$data-and$r.paired) 'EXPLICIT_DATA_HINT_NOT_RECOVERED'
 $checks.manual_existing_data_without_scm=$true
 $r=RunCore $program 'manual-data-root' $data
 Need ($r.Code-eq0-and(Get-ItemProperty $uninstall).SoknaDataRoot-eq$data) 'DATA_HINT_NOT_PERSISTED'
 $r=Inspect $program 'admit' 'OK'
 Need ($r.data_root-eq$data-and$r.paired-and(Get-FileHash $state).Hash-eq$stateBeforeCopy) 'RETAINED_DATA_HINT_NOT_VERIFIED'
 $checks.persisted_data_hint_without_scm=$true
 $receipt=[ordered]@{status='PASS_F09_NATIVE_ADMISSION_ONLY';source=$env:GITHUB_SHA;checks=$checks;actual_scm_registration=$true;synthetic_fixture=$true;actual_inno_shell_copy_fixture=$true;actual_install_upgrade=$false;production_authorized=$false}
 $receipt|ConvertTo-Json -Depth 6|Set-Content (Join-Path $env:RUNNER_TEMP 'f09-admission-receipt.json') -Encoding UTF8
 Write-Host ('PASS_F09_NATIVE_ADMISSION_ONLY '+$checks.Count)
}finally{
 if($serviceMade){& sc.exe delete SoknaRuntime|Out-Null}
 foreach($key in @($uninstall,$printKey,'HKLM:\SOFTWARE\WOW6432Node\Sokna\Local\PrintWorker')){if(Test-Path $key){Remove-Item $key -Force}}
 if(Test-Path $lab){Remove-Item $lab -Recurse -Force}
}
