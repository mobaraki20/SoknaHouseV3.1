param([Parameter(Mandatory=$true)][string]$HostPath)
$ErrorActionPreference='Stop'
Set-StrictMode -Version Latest
if($env:GITHUB_ACTIONS-ne'true'-or$env:RUNNER_OS-ne'Windows'-or$env:RUNNER_ENVIRONMENT-ne'github-hosted'){throw 'DISPOSABLE_ONLY'}
$HostPath=(Resolve-Path $HostPath).Path
$report=Join-Path (Split-Path $HostPath -Parent) 'sokna-admission.json'
$id=[guid]::NewGuid().ToString('N')
$lab=Join-Path $env:RUNNER_TEMP ('sokna-f10-dual-root-'+$id)
$program=Join-Path $env:ProgramFiles ('SOKNA-F10-'+$id)
$mainData=Join-Path $env:ProgramData ('SOKNA-F10-'+$id)
$printParent=Join-Path $lab 'D-SOKNA\Data'
$printData=Join-Path $printParent 'print-worker'
$runtime=Join-Path $program 'Runtime\SoknaRuntimeService.exe'
$print=Join-Path $program 'PrintAgent\Service\Sokna.PrintAgent.Service.exe'
$maintenance=Join-Path $program 'Maintenance\App\SoknaMaintenanceSupervisor.exe'
$runtimeConfig=Join-Path $mainData 'runtime\runtime-config.json'
$activeStatePath=Join-Path $mainData 'setup\windows-services-state.json'
$legacyStatePath=Join-Path $printParent 'setup\windows-services-state.json'
$printConfig=Join-Path $printData 'config.json'
$printSecret=Join-Path $printData 'secret.dat'
$queueDb=Join-Path $printData 'queue.db'
$printKey='HKLM:\SOFTWARE\Sokna\Local\PrintWorker'
$print32='HKLM:\SOFTWARE\WOW6432Node\Sokna\Local\PrintWorker'
$uninstall='HKLM:\SOFTWARE\Microsoft\Windows\CurrentVersion\Uninstall\{7D6E9D44-9A2B-4D7E-8FB1-53C9375A84F1}_is1'
$made=@()
$checks=[ordered]@{}
function Need([bool]$b,[string]$why){if(!$b){throw $why}}
function Hash([string]$p){(Get-FileHash -LiteralPath $p -Algorithm SHA256).Hash}
function SaveJson([string]$p,$o){New-Item -ItemType Directory -Force (Split-Path $p -Parent)|Out-Null;$o|ConvertTo-Json -Depth 10|Set-Content -LiteralPath $p -Encoding UTF8}
function Inspect([string]$expected){
 if(Test-Path $report){Remove-Item $report -Force}
 $argsList=@('--inspect-installation',('"'+$program+'"'),'admit')
 $p=Start-Process -FilePath $HostPath -ArgumentList $argsList -Wait -PassThru
 Need (Test-Path $report) 'MISSING_ADMISSION_REPORT'
 $r=Get-Content $report -Raw|ConvertFrom-Json
 Need ($r.code-ceq$expected-and$p.ExitCode-eq$(if($expected-eq'OK'){0}else{64})) ('ADMISSION_'+$expected+'_ACTUAL_'+$r.code+'_EXIT_'+$p.ExitCode)
 return $r
}
try{
 Need (!(Test-Path (Join-Path ([Environment]::GetFolderPath('CommonApplicationData')) 'SOKNA'))) 'DEFAULT_ROOT_ALREADY_PRESENT'
 Need (@(Get-Service -ErrorAction SilentlyContinue|Where-Object Name -in @('SoknaRuntime','SoknaPrintWorker','SoknaMaintenanceSupervisor')).Count-eq0) 'EXISTING_SOKNA_SERVICES'
 foreach($p in @($runtime,$print,$maintenance,$runtimeConfig,$printConfig)){New-Item -ItemType Directory -Force (Split-Path $p -Parent)|Out-Null;Set-Content -LiteralPath $p -Value 'synthetic fixture only; never executed' -Encoding UTF8}
 [IO.File]::WriteAllBytes($printSecret,[byte[]](1,2,3,4,5,6,7,8))
  Set-Content -LiteralPath $queueDb -Value 'synthetic queue database witness; never opened' -Encoding UTF8
 $state=[ordered]@{
  format='sokna-windows-services-install-state-v2'
  package_owner='windows-services-packaging'
  package_version='1.1.27'
  installed_at_utc='2026-12-01T10:00:00Z'
  install_root=$program
  data_root=$mainData
  paired=$true
  local_base_url='http://127.0.0.1:18080'
  paired_at_utc='2026-12-01T10:00:00Z'
  pairing_lifecycle='independent-v1'
  pairing_phase=''
  pending_pairing_id=''
  last_pairing_id='wsp-0123456789abcdef01234567'
  runtime_service='SoknaRuntime'
  print_service='SoknaPrintWorker'
  maintenance_service='SoknaMaintenanceSupervisor'
  transaction_id='ins-20261201T100000Z-0123456789'
 }
 SaveJson $activeStatePath $state
 $legacy=[ordered]@{
  format='sokna-windows-services-install-state-v1'
  package_version='1.0.17'
  install_root=$program
  data_root=$printParent
  paired=$true
 }
 SaveJson $legacyStatePath $legacy
 $legacyRuntime=Join-Path $printParent 'runtime\runtime-config.json'
 New-Item -ItemType Directory -Force (Split-Path $legacyRuntime -Parent)|Out-Null
 Set-Content -LiteralPath $legacyRuntime -Value '{"legacy":true}' -Encoding UTF8
 New-Service -Name 'SoknaRuntime' -BinaryPathName ('"'+$runtime+'" --config "'+$runtimeConfig+'"') -DisplayName 'SOKNA Runtime F10' -StartupType Manual|Out-Null;$made+=,'SoknaRuntime'
 New-Service -Name 'SoknaPrintWorker' -BinaryPathName ('"'+$print+'"') -DisplayName 'SOKNA Print F10' -StartupType Manual|Out-Null;$made+=,'SoknaPrintWorker'
 New-Service -Name 'SoknaMaintenanceSupervisor' -BinaryPathName ('"'+$maintenance+'" --data-root "'+(Join-Path $mainData 'Maintenance')+'"') -DisplayName 'SOKNA Maintenance F10' -StartupType Manual|Out-Null;$made+=,'SoknaMaintenanceSupervisor'
 New-Item $printKey -Force|Out-Null
 New-ItemProperty $printKey -Name DataRoot -Value $printData -Force|Out-Null
 New-Item $uninstall -Force|Out-Null
 New-ItemProperty $uninstall -Name InstallLocation -Value $program -Force|Out-Null
 New-ItemProperty $uninstall -Name DisplayVersion -Value '1.1.27' -Force|Out-Null
 $before=@{}
 foreach($p in @($activeStatePath,$legacyStatePath,$runtimeConfig,$legacyRuntime,$printConfig,$printSecret,$queueDb)){ $before[$p]=Hash $p }
 $activeStateBytes=[IO.File]::ReadAllBytes($activeStatePath)
 $r=Inspect 'OK'
 Need ($r.install_root-eq$program-and$r.data_root-eq$mainData-and$r.print_data_root-eq$printData-and$r.version-eq'1.1.27'-and$r.paired-eq$true) 'DUAL_ROOT_CLASSIFICATION'
 $checks.dual_root_install_classified=$true
 Need (@($r.evidence|Where-Object{$_ -like '*Historical v1 state retained at separate PrintWorker root*'}).Count -gt 0) 'LEGACY_PRINT_STATE_NOT_RECORDED_AS_HISTORICAL'
 $checks.legacy_v1_state_retained_not_authoritative=$true
 Need (((Hash $activeStatePath)-eq$before[$activeStatePath])-and((Hash $legacyStatePath)-eq$before[$legacyStatePath])-and((Hash $runtimeConfig)-eq$before[$runtimeConfig])-and((Hash $legacyRuntime)-eq$before[$legacyRuntime])-and((Hash $printConfig)-eq$before[$printConfig])-and((Hash $printSecret)-eq$before[$printSecret])-and((Hash $queueDb)-eq$before[$queueDb])) 'READ_ONLY_ADMISSION_MUTATED_DATA'
 $checks.all_roots_read_only=$true
 New-Item $print32 -Force|Out-Null
 New-ItemProperty $print32 -Name DataRoot -Value (Join-Path $lab 'Wrong\print-worker') -Force|Out-Null
 $null=Inspect 'INSTALL_PRINT_DATA_ROOT_CONFLICT'
 $checks.conflicting_registry_views_refused=$true
 Remove-Item $print32 -Recurse -Force
 $legacyBytes=[IO.File]::ReadAllBytes($legacyStatePath)
 $bad=[ordered]@{}
 foreach($k in $legacy.Keys){$bad[$k]=$legacy[$k]}
 $bad.install_root=(Join-Path $lab 'OtherProgram');SaveJson $legacyStatePath $bad
 $null=Inspect 'INSTALL_PRINT_LEGACY_STATE_AMBIGUOUS'
 $checks.legacy_marker_wrong_install_refused=$true
 [IO.File]::WriteAllBytes($legacyStatePath,$legacyBytes)
 $checkpoint=Join-Path $printParent 'setup\pairing-resume-v1\checkpoint.dpapi'
 New-Item -ItemType Directory -Force (Split-Path $checkpoint -Parent)|Out-Null
 [IO.File]::WriteAllBytes($checkpoint,[byte[]](1,2,3))
 $null=Inspect 'INSTALL_PRINT_LEGACY_STATE_AMBIGUOUS'
 $checks.pending_legacy_pairing_refused=$true
 Remove-Item $checkpoint -Force
 Remove-Item $printSecret -Force
 $null=Inspect 'INSTALL_PRINT_DATA_ROOT_UNVERIFIED'
 $checks.paired_missing_print_secret_refused=$true
 $state['print_data_root']=(Join-Path $lab 'Wrong\print-worker');SaveJson $activeStatePath $state
 $null=Inspect 'INSTALL_PRINT_DATA_ROOT_CONFLICT'
 $checks.active_state_root_mismatch_refused=$true
 [IO.File]::WriteAllBytes($activeStatePath,$activeStateBytes)
 $printSecretBytes=[byte[]](1,2,3,4,5,6,7,8);[IO.File]::WriteAllBytes($printSecret,$printSecretBytes)
 $registryRoot=[string](Get-ItemProperty -Path $printKey -Name DataRoot -ErrorAction Stop).DataRoot
 $checks.all_roots_unchanged_after_refusals=($registryRoot.Equals($printData,[StringComparison]::OrdinalIgnoreCase)-and!(Test-Path $print32)-and((Hash $activeStatePath)-eq$before[$activeStatePath])-and((Hash $legacyStatePath)-eq$before[$legacyStatePath])-and((Hash $runtimeConfig)-eq$before[$runtimeConfig])-and((Hash $legacyRuntime)-eq$before[$legacyRuntime])-and((Hash $printConfig)-eq$before[$printConfig])-and((Hash $printSecret)-eq$before[$printSecret])-and((Hash $queueDb)-eq$before[$queueDb]))
 $checks.all=($checks.Count -eq 9 -and @($checks.Values|Where-Object{$_ -ne $true}).Count -eq 0)
 $receipt=[ordered]@{status=$(if($checks.all){'PASS_F10_DUAL_PRINT_ROOT_ADMISSION'}else{'FAIL_F10_DUAL_PRINT_ROOT_ADMISSION'});checks=$checks;fixture_only=$true;actual_install=$false;production_authorized=$false;active_root=$mainData;print_root=$printData}
 $receipt|ConvertTo-Json -Depth 8|Set-Content (Join-Path $env:RUNNER_TEMP 'f10-dual-root-admission-receipt.json') -Encoding UTF8
 Need $checks.all 'F10_CHECKS_FAILED'
 Write-Host ('PASS_F10_DUAL_PRINT_ROOT_ADMISSION '+$checks.Count)
}finally{
 foreach($name in $made){
  & sc.exe delete $name|Out-Null
  for($i=0;$i-lt20-and(Get-Service -Name $name -ErrorAction SilentlyContinue);$i++){Start-Sleep -Milliseconds 250}
 }
 foreach($key in @($uninstall,$printKey,$print32)){if(Test-Path $key){Remove-Item $key -Recurse -Force}}
 foreach($path in @($program,$mainData,$lab)){if(Test-Path $path){Remove-Item $path -Recurse -Force}}
}
