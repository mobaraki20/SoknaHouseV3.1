param(
  [Parameter(Mandatory=$true)][string]$CoreScript,
  [Parameter(Mandatory=$true)][string]$ComponentExecutable,
  [string]$PackageVersion='1.1.34'
)
# QA-only native transaction against the exact packaged core extracted from the accepted shell and patched for F10.
# Synthetic C/D roots only; this does not touch production services, files, or business data.
$ErrorActionPreference='Stop'
Set-StrictMode -Version Latest
function Need([bool]$b,[string]$why){if(!$b){throw $why}}
function Hash([string]$p){(Get-FileHash -LiteralPath $p -Algorithm SHA256).Hash.ToLowerInvariant()}
function TreeHash([string]$root){if(!(Test-Path -LiteralPath $root)){return 'absent'};$base=[IO.Path]::GetFullPath($root).TrimEnd('\\')+'\\';$rows=New-Object 'System.Collections.Generic.List[string]';foreach($item in Get-ChildItem -LiteralPath $root -Force -Recurse -ErrorAction Stop|Sort-Object FullName){if($item.Attributes-band[IO.FileAttributes]::ReparsePoint){throw 'TREE_HASH_REPARSE'};$rel=$item.FullName.Substring($base.Length);if($item.PSIsContainer){$rows.Add('D|'+$rel)}else{$rows.Add('F|'+$rel+'|'+(Hash $item.FullName))}};$bytes=[Text.Encoding]::UTF8.GetBytes(($rows -join "`n"));$h=[Security.Cryptography.SHA256]::Create();try{return ([BitConverter]::ToString($h.ComputeHash($bytes))).Replace('-','').ToLowerInvariant()}finally{$h.Dispose()}}
function SaveJson([string]$p,$o){$o|ConvertTo-Json -Depth 12|Set-Content -LiteralPath $p -Encoding UTF8}
function Same([string]$a,[string]$b){[IO.Path]::GetFullPath($a).TrimEnd('\').Equals([IO.Path]::GetFullPath($b).TrimEnd('\'),[StringComparison]::OrdinalIgnoreCase)}
$CoreScript=(Resolve-Path -LiteralPath $CoreScript).Path
$ComponentExecutable=(Resolve-Path -LiteralPath $ComponentExecutable).Path
$id=[guid]::NewGuid().ToString('N')
$lab=Join-Path $env:RUNNER_TEMP ('sokna-f10-core-dual-root-'+$id)
$program=Join-Path $env:ProgramFiles ('SOKNA-F10-CORE-'+$id)
$mainData=Join-Path $env:ProgramData ('SOKNA-F10-CORE-'+$id)
$printParent=Join-Path $lab 'D-SOKNA\Data'
$printData=Join-Path $printParent 'print-worker'
$shell=Join-Path $lab 'shell'
$tx=Join-Path $lab 'transaction'
$activeStatePath=Join-Path $mainData 'setup\windows-services-state.json'
$legacyStatePath=Join-Path $printParent 'setup\windows-services-state.json'
$legacyRuntime=Join-Path $printParent 'runtime\runtime-config.json'
$maintenanceReceipt=Join-Path $mainData 'setup\maintenance-only-component-receipt-v1.json'
$runtimeExe=Join-Path $program 'Runtime\SoknaRuntimeService.exe'
$printExe=Join-Path $program 'PrintAgent\Service\Sokna.PrintAgent.Service.exe'
$runtimeConfig=Join-Path $mainData 'runtime\runtime-config.json'
$printConfig=Join-Path $printData 'config.json'
$printSecret=Join-Path $printData 'secret.dat'
$queueDb=Join-Path $printData 'queue.db'
$printKey='HKLM:\SOFTWARE\Sokna\Local\PrintWorker'
$print32='HKLM:\SOFTWARE\WOW6432Node\Sokna\Local\PrintWorker'
$made=@()
$default=Join-Path ([Environment]::GetFolderPath('CommonApplicationData')) 'SOKNA'
$checks=[ordered]@{}
try{
  $defaultPrintRoot=Join-Path $default 'print-worker'
  $defaultPrintBefore=TreeHash $defaultPrintRoot
  Need (@(Get-Service -ErrorAction SilentlyContinue|Where-Object Name -in @('SoknaRuntime','SoknaPrintWorker','SoknaMaintenanceSupervisor')).Count-eq0) 'EXISTING_SOKNA_SERVICES'
  $componentVersion=[string][Diagnostics.FileVersionInfo]::GetVersionInfo($ComponentExecutable).FileVersion
  if($componentVersion-match'^\d+\.\d+\.\d+\.0$'){$componentVersion=$componentVersion.Substring(0,$componentVersion.Length-2)}
  Need ($componentVersion-match'^\d+\.\d+\.\d+$') 'COMPONENT_FILE_VERSION_INVALID'
  New-Item -ItemType Directory -Force (Split-Path $runtimeExe -Parent),(Split-Path $printExe -Parent),(Split-Path $runtimeConfig -Parent),(Split-Path $activeStatePath -Parent),(Split-Path $legacyStatePath -Parent),(Split-Path $legacyRuntime -Parent),$printData,(Join-Path $shell 'Runtime'),(Join-Path $shell 'PrintAgent\Service'),$tx|Out-Null
  Copy-Item -LiteralPath $ComponentExecutable -Destination $runtimeExe -Force
  Copy-Item -LiteralPath $ComponentExecutable -Destination $printExe -Force
  Copy-Item -LiteralPath $ComponentExecutable -Destination (Join-Path $shell 'Runtime\SoknaRuntimeService.exe') -Force
  Copy-Item -LiteralPath $ComponentExecutable -Destination (Join-Path $shell 'PrintAgent\Service\Sokna.PrintAgent.Service.exe') -Force
  Set-Content -LiteralPath $runtimeConfig -Value '{"synthetic":true}' -Encoding UTF8
  Set-Content -LiteralPath $legacyRuntime -Value '{"synthetic":true,"root":"D"}' -Encoding UTF8
  Set-Content -LiteralPath $maintenanceReceipt -Value '{"format":"synthetic-maintenance-receipt-v1","no_mutation":true}' -Encoding UTF8
  Set-Content -LiteralPath $printConfig -Value '{"server_base_url":"https://example.invalid","agent_name":"F10 synthetic"}' -Encoding UTF8
  [IO.File]::WriteAllBytes($printSecret,[byte[]](9,8,7,6,5,4,3,2,1))
  Set-Content -LiteralPath $queueDb -Value 'synthetic queue database witness; never opened' -Encoding UTF8
  $active=[ordered]@{
    format='sokna-windows-services-install-state-v2'
    package_owner='windows-services-packaging'
    package_version='1.1.27'
    installed_at_utc='2026-12-01T00:00:00Z'
    install_root=$program
    data_root=$mainData
    paired=$true
    local_base_url='https://example.invalid'
    paired_at_utc='2026-12-01T00:00:00Z'
    pairing_lifecycle='paired-v1'
    pairing_phase=''
    pending_pairing_id=''
    last_pairing_id='F10-PRESERVE-PAIRING-MARKER'
    runtime_service='SoknaRuntime'
    print_service='SoknaPrintWorker'
    maintenance_service='SoknaMaintenanceSupervisor'
    transaction_id='legacy-active-state'
  }
  $legacy=[ordered]@{
    format='sokna-windows-services-install-state-v1'
    package_owner='windows-services-packaging'
    package_version='1.0.17'
    install_root=$program
    data_root=$printParent
    paired=$true
    pairing_phase=''
    pending_pairing_id=''
  }
  SaveJson $activeStatePath $active
  SaveJson $legacyStatePath $legacy
  New-Item -ItemType Directory -Force $printKey|Out-Null
  New-ItemProperty -Path $printKey -Name DataRoot -Value $printData -PropertyType String -Force|Out-Null
  $runtimeCmd='"'+$runtimeExe+'" --config "'+$runtimeConfig+'"'
  $printCmd='"'+$printExe+'"'
  New-Service -Name 'SoknaRuntime' -BinaryPathName $runtimeCmd -DisplayName 'SOKNA Runtime F10 fixture' -StartupType Manual|Out-Null
  $made+= 'SoknaRuntime'
  New-Service -Name 'SoknaPrintWorker' -BinaryPathName $printCmd -DisplayName 'SOKNA Print Worker F10 fixture' -StartupType Manual|Out-Null
  $made+= 'SoknaPrintWorker'
  $manifest=[ordered]@{
    format='sokna-windows-component-manifest-v2'
    schema_version=2
    package_version=$PackageVersion
    components=@(
      [ordered]@{component_id='runtime';version=$componentVersion;payload_primary='Runtime/SoknaRuntimeService.exe';installed_primary='Runtime/SoknaRuntimeService.exe';service_name='SoknaRuntime';primary=$true;parent_component='';transaction_group='runtime'},
      [ordered]@{component_id='print-agent';version=$componentVersion;payload_primary='PrintAgent/Service/Sokna.PrintAgent.Service.exe';installed_primary='PrintAgent/Service/Sokna.PrintAgent.Service.exe';service_name='SoknaPrintWorker';primary=$true;parent_component='';transaction_group='print-agent'}
    )
  }
  SaveJson (Join-Path $shell 'windows-services-component-manifest-v2.json') $manifest
  $runtimeHash=Hash (Join-Path $shell 'Runtime\SoknaRuntimeService.exe')
  $printHash=Hash (Join-Path $shell 'PrintAgent\Service\Sokna.PrintAgent.Service.exe')
  $plan=[ordered]@{
    format='sokna-windows-install-plan-v3'
    schema_version=3
    package_version=$PackageVersion
    mode='update'
    shell_root=$shell
    install_root=$program
    data_root=$mainData
    print_data_root=$printData
    transaction_id=('f10-core-'+$id)
    correlation_id=('f10-core-corr-'+$id)
    setup_session_id=('f10-core-session-'+$id)
    components=@(
      [ordered]@{component_id='runtime';action='KEEP';target_sha256=$runtimeHash},
      [ordered]@{component_id='print-agent';action='KEEP';target_sha256=$printHash}
    )
  }
  $planPath=Join-Path $tx 'plan.json'
  SaveJson $planPath $plan
  $before=@{}
  foreach($p in @($legacyStatePath,$legacyRuntime,$maintenanceReceipt,$printConfig,$printSecret,$queueDb,$runtimeConfig)){ $before[$p]=Hash $p }
  $registryBefore=[string](Get-ItemProperty -Path $printKey -Name DataRoot).DataRoot
  $proc=Start-Process -FilePath "$env:SystemRoot\System32\WindowsPowerShell\v1.0\powershell.exe" -ArgumentList @('-NoProfile','-ExecutionPolicy','Bypass','-File',$CoreScript,'-PlanFile',$planPath) -Wait -PassThru -NoNewWindow
  Need ($proc.ExitCode-eq0) ('CORE_NOOP_EXIT_'+$proc.ExitCode)
  $result=Get-Content (Join-Path $tx 'install-result.json') -Raw|ConvertFrom-Json
  Need ($result.status-eq'completed'-and$result.exit_code-eq0) 'CORE_NOOP_RESULT_NOT_COMPLETED'
  $after=Get-Content $activeStatePath -Raw|ConvertFrom-Json
  Need (([string]$after.package_version)-eq$PackageVersion-and(Same ([string]$after.print_data_root) $printData)-and(Same ([string]$after.install_root) $program)-and(Same ([string]$after.data_root) $mainData)-and[bool]$after.paired) 'CORE_NOOP_ACTIVE_STATE_NOT_COMMITTED'
  Need (([string]$after.last_pairing_id)-eq'F10-PRESERVE-PAIRING-MARKER'-and([string]$after.pairing_phase)-eq''-and([string]$after.pending_pairing_id)-eq''-and([string]$after.pairing_lifecycle)-eq'paired-v1') 'CORE_NOOP_PAIRING_METADATA_LOST'
  foreach($p in @($legacyStatePath,$legacyRuntime,$maintenanceReceipt,$printConfig,$printSecret,$queueDb,$runtimeConfig)){Need ((Hash $p)-eq$before[$p]) ('CORE_NOOP_DATA_MUTATED_'+[IO.Path]::GetFileName($p))}
  $registryAfter=[string](Get-ItemProperty -Path $printKey -Name DataRoot).DataRoot
  Need ($registryAfter.Equals($registryBefore,[StringComparison]::OrdinalIgnoreCase)-and$registryAfter.Equals($printData,[StringComparison]::OrdinalIgnoreCase)) 'CORE_NOOP_REGISTRY_BINDING_CHANGED'
  Need ((TreeHash $defaultPrintRoot)-eq$defaultPrintBefore) 'CORE_NOOP_DEFAULT_PRINT_ROOT_CHANGED'
  foreach($name in $made){$svc=Get-Service $name -ErrorAction Stop;Need ($svc.Status-eq'Stopped') ('CORE_NOOP_SERVICE_STATE_CHANGED_'+$name)}
  $coreIntent=Get-Content (Join-Path $tx 'core-intent.json') -Raw|ConvertFrom-Json
  $commitIntent=Get-Content (Join-Path $tx 'state-commit-intent.json') -Raw|ConvertFrom-Json
  Need ((Same ([string]$coreIntent.print_data_root) $printData)-and([string]$coreIntent.legacy_print_state_sha256)-eq$before[$legacyStatePath]) 'CORE_NOOP_INTENT_PRINT_ROOT_MISMATCH'
  Need (Same ([string]$commitIntent.print_data_root) $printData) 'CORE_NOOP_COMMIT_INTENT_PRINT_ROOT_MISMATCH'
  $checks.active_and_legacy_state_verified=$true
  $checks.distinct_c_and_d_roots_committed=$true
  $checks.pairing_metadata_preserved=$true
  $checks.legacy_d_state_unchanged=$true
  $checks.print_config_secret_and_queue_unchanged=$true
  $checks.runtime_config_unchanged=$true
  $checks.registry_binding_preserved=$true
  $checks.services_not_stopped_or_started=$true
  $checks.all=($checks.Count-eq8-and@($checks.Values|Where-Object{-not$_}).Count-eq0)
  Need $checks.all 'CORE_NOOP_CHECKS_FAILED'
  $receipt=[ordered]@{status='PASS_F10_PACKAGED_CORE_DUAL_ROOT_NOOP';source='exact-packaged-core';package_version=$PackageVersion;component_file_version=$componentVersion;checks=$checks;synthetic_fixture=$true;source_core_sha256=(Hash $CoreScript);component_executable_sha256=(Hash $ComponentExecutable);component_actions='KEEP_ONLY';actual_component_upgrade=$false;production_authorized=$false}
  SaveJson (Join-Path $env:RUNNER_TEMP 'f10-core-dual-root-noop-receipt.json') $receipt
  Write-Host 'PASS_F10_PACKAGED_CORE_DUAL_ROOT_NOOP'
}catch{
  $receipt=[ordered]@{status='FAIL_F10_PACKAGED_CORE_DUAL_ROOT_NOOP';error_type=$_.Exception.GetType().FullName;error=$_.Exception.Message;synthetic_fixture=$true}
  SaveJson (Join-Path $env:RUNNER_TEMP 'f10-core-dual-root-noop-receipt.json') $receipt
  throw
}finally{
  foreach($name in $made){
    & sc.exe delete $name|Out-Null
    for($i=0;$i-lt20-and(Get-Service -Name $name -ErrorAction SilentlyContinue);$i++){Start-Sleep -Milliseconds 250}
  }
  foreach($key in @($printKey,$print32)){if(Test-Path $key){Remove-Item $key -Recurse -Force}}
  foreach($path in @($program,$mainData,$lab)){if(Test-Path $path){Remove-Item $path -Recurse -Force}}
}
