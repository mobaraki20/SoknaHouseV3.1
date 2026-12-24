param(
 [Parameter(Mandatory=$true)][string]$CoreScript,
 [Parameter(Mandatory=$true)][string]$OldRuntimeExecutable,
 [Parameter(Mandatory=$true)][string]$NewRuntimeExecutable,
 [Parameter(Mandatory=$true)][string]$PrintAgentExecutable,
 [string]$PackageVersion='1.1.34'
)
$ErrorActionPreference='Stop'
Set-StrictMode -Version Latest
function Need([bool]$b,[string]$why){if(!$b){throw $why}}
function Hash([string]$p){(Get-FileHash -LiteralPath $p -Algorithm SHA256).Hash.ToLowerInvariant()}
function SaveJson([string]$p,$o){$o|ConvertTo-Json -Depth 12|Set-Content -LiteralPath $p -Encoding UTF8}
function Same([string]$a,[string]$b){[IO.Path]::GetFullPath($a).TrimEnd('\').Equals([IO.Path]::GetFullPath($b).TrimEnd('\'),[StringComparison]::OrdinalIgnoreCase)}
function Version3([string]$p){$v=[string][Diagnostics.FileVersionInfo]::GetVersionInfo($p).FileVersion;if($v-match'^\d+\.\d+\.\d+\.0$'){$v=$v.Substring(0,$v.Length-2)};Need ($v-match'^\d+\.\d+\.\d+$') 'FIXTURE_VERSION_INVALID';return $v}
function TreeHash([string]$root){
 if(!(Test-Path -LiteralPath $root)){return 'absent'}
 $base=[IO.Path]::GetFullPath($root).TrimEnd('\')+'\';$rows=New-Object 'System.Collections.Generic.List[string]'
 foreach($item in Get-ChildItem -LiteralPath $root -Force -Recurse -ErrorAction Stop|Sort-Object FullName){
  if($item.Attributes-band[IO.FileAttributes]::ReparsePoint){throw 'TREE_HASH_REPARSE'}
  $rel=$item.FullName.Substring($base.Length);if($item.PSIsContainer){$rows.Add('D|'+$rel)}else{$rows.Add('F|'+$rel+'|'+(Hash $item.FullName))}
 }
 $bytes=[Text.Encoding]::UTF8.GetBytes(($rows -join ([char]10).ToString()));$h=[Security.Cryptography.SHA256]::Create()
 try{return ([BitConverter]::ToString($h.ComputeHash($bytes))).Replace('-','').ToLowerInvariant()}finally{$h.Dispose()}
}
$CoreScript=(Resolve-Path -LiteralPath $CoreScript).Path
$OldRuntimeExecutable=(Resolve-Path -LiteralPath $OldRuntimeExecutable).Path
$NewRuntimeExecutable=(Resolve-Path -LiteralPath $NewRuntimeExecutable).Path
$PrintAgentExecutable=(Resolve-Path -LiteralPath $PrintAgentExecutable).Path
$oldVersion=Version3 $OldRuntimeExecutable;$newVersion=Version3 $NewRuntimeExecutable;$printVersion=Version3 $PrintAgentExecutable
Need ([version]$newVersion -gt [version]$oldVersion) 'FIXTURE_NOT_UPGRADE'
$id=[guid]::NewGuid().ToString('N');$lab=Join-Path $env:RUNNER_TEMP ('sokna-f10-core-update-'+$id)
$program=Join-Path $env:ProgramFiles ('SOKNA-F10-UPDATE-'+$id);$mainData=Join-Path $env:ProgramData ('SOKNA-F10-UPDATE-'+$id)
$printParent=Join-Path $lab 'D-SOKNA\Data';$printData=Join-Path $printParent 'print-worker';$shell=Join-Path $lab 'shell';$tx=Join-Path $lab 'transaction'
$activeStatePath=Join-Path $mainData 'setup\windows-services-state.json';$legacyStatePath=Join-Path $printParent 'setup\windows-services-state.json'
$legacyRuntime=Join-Path $printParent 'runtime\runtime-config.json';$maintenanceReceipt=Join-Path $mainData 'setup\maintenance-only-component-receipt-v1.json'
$runtimeExe=Join-Path $program 'Runtime\SoknaRuntimeService.exe';$printExe=Join-Path $program 'PrintAgent\Service\Sokna.PrintAgent.Service.exe'
$runtimeConfig=Join-Path $mainData 'runtime\runtime-config.json';$printConfig=Join-Path $printData 'config.json';$printSecret=Join-Path $printData 'secret.dat';$queueDb=Join-Path $printData 'queue.db'
$printKey='HKLM:\SOFTWARE\Sokna\Local\PrintWorker';$print32='HKLM:\SOFTWARE\WOW6432Node\Sokna\Local\PrintWorker'
$runtimeServiceKey='HKLM:\SYSTEM\CurrentControlSet\Services\SoknaRuntime';$printServiceKey='HKLM:\SYSTEM\CurrentControlSet\Services\SoknaPrintWorker'
$defaultPrintRoot=Join-Path ([Environment]::GetFolderPath('CommonApplicationData')) 'SOKNA\print-worker'
$made=@();$checks=[ordered]@{}
try{
 Need (@(Get-Service -ErrorAction SilentlyContinue|Where-Object Name -in @('SoknaRuntime','SoknaPrintWorker','SoknaMaintenanceSupervisor')).Count-eq0) 'EXISTING_SOKNA_SERVICES'
 New-Item -ItemType Directory -Force (Split-Path $runtimeExe -Parent),(Split-Path $printExe -Parent),(Split-Path $runtimeConfig -Parent),(Split-Path $activeStatePath -Parent),(Split-Path $legacyStatePath -Parent),(Split-Path $legacyRuntime -Parent),$printData,(Join-Path $shell 'Runtime'),(Join-Path $shell 'PrintAgent\Service'),$tx|Out-Null
 Copy-Item $OldRuntimeExecutable $runtimeExe -Force
 Copy-Item $NewRuntimeExecutable (Join-Path $shell 'Runtime\SoknaRuntimeService.exe') -Force
 Copy-Item $PrintAgentExecutable $printExe -Force
 Copy-Item $PrintAgentExecutable (Join-Path $shell 'PrintAgent\Service\Sokna.PrintAgent.Service.exe') -Force
 Set-Content $runtimeConfig '{"synthetic":true,"fixture":"F10-runtime"}' -Encoding UTF8
 Set-Content $legacyRuntime '{"synthetic":true,"root":"D"}' -Encoding UTF8
 Set-Content $maintenanceReceipt '{"format":"synthetic-maintenance-receipt-v1","no_mutation":true}' -Encoding UTF8
 Set-Content $printConfig '{"server_base_url":"https://example.invalid","agent_name":"F10 synthetic"}' -Encoding UTF8
 [IO.File]::WriteAllBytes($printSecret,[byte[]](9,8,7,6,5,4,3,2,1))
 Set-Content $queueDb 'synthetic queue database witness; never opened' -Encoding UTF8
 $active=[ordered]@{format='sokna-windows-services-install-state-v2';package_owner='windows-services-packaging';package_version='1.1.27';installed_at_utc='2026-12-01T00:00:00Z';install_root=$program;data_root=$mainData;paired=$true;local_base_url='https://example.invalid';paired_at_utc='2026-12-01T00:00:00Z';pairing_lifecycle='paired-v1';pairing_phase='';pending_pairing_id='';last_pairing_id='F10-PRESERVE-PAIRING-MARKER';runtime_service='SoknaRuntime';print_service='SoknaPrintWorker';maintenance_service='SoknaMaintenanceSupervisor';transaction_id='legacy-active-state'}
 $legacy=[ordered]@{format='sokna-windows-services-install-state-v1';package_version='1.0.17';install_root=$program;data_root=$printParent;paired=$true;pairing_phase='';pending_pairing_id=''}
 SaveJson $activeStatePath $active;SaveJson $legacyStatePath $legacy
 New-Item -ItemType Directory -Force $printKey|Out-Null
 New-ItemProperty -Path $printKey -Name DataRoot -Value $printData -PropertyType String -Force|Out-Null
 $runtimeCmd='"'+$runtimeExe+'" --config "'+$runtimeConfig+'"';$printCmd='"'+$printExe+'"'
 New-Service -Name 'SoknaRuntime' -BinaryPathName $runtimeCmd -DisplayName 'SOKNA Runtime F10 update fixture' -StartupType Manual|Out-Null;$made+='SoknaRuntime'
 New-Service -Name 'SoknaPrintWorker' -BinaryPathName $printCmd -DisplayName 'SOKNA Print Worker F10 update fixture' -StartupType Manual|Out-Null;$made+='SoknaPrintWorker'
 $manifest=[ordered]@{format='sokna-windows-component-manifest-v2';schema_version=2;package_version=$PackageVersion;components=@(
  [ordered]@{component_id='runtime';version=$newVersion;payload_primary='Runtime/SoknaRuntimeService.exe';installed_primary='Runtime/SoknaRuntimeService.exe';service_name='SoknaRuntime';primary=$true;parent_component='';transaction_group='runtime';accepted_installed_sha256=@((Hash $runtimeExe))},
  [ordered]@{component_id='print-agent';version=$printVersion;payload_primary='PrintAgent/Service/Sokna.PrintAgent.Service.exe';installed_primary='PrintAgent/Service/Sokna.PrintAgent.Service.exe';service_name='SoknaPrintWorker';primary=$true;parent_component='';transaction_group='print-agent';accepted_installed_sha256=@((Hash $printExe))}
 )}
 SaveJson (Join-Path $shell 'windows-services-component-manifest-v2.json') $manifest
 $oldRuntimeHash=Hash $runtimeExe;$newRuntimeHash=Hash (Join-Path $shell 'Runtime\SoknaRuntimeService.exe');$printHash=Hash (Join-Path $shell 'PrintAgent\Service\Sokna.PrintAgent.Service.exe')
 $plan=[ordered]@{format='sokna-windows-install-plan-v3';schema_version=3;package_version=$PackageVersion;mode='update';shell_root=$shell;install_root=$program;data_root=$mainData;print_data_root=$printData;transaction_id=('f10-update-'+$id);correlation_id=('f10-update-corr-'+$id);setup_session_id=('f10-update-session-'+$id);components=@(
  [ordered]@{component_id='runtime';action='UPDATE';target_sha256=$newRuntimeHash},
  [ordered]@{component_id='print-agent';action='KEEP';target_sha256=$printHash}
 )}
 $planPath=Join-Path $tx 'plan.json';SaveJson $planPath $plan
 $wrapperIntent=[ordered]@{format='sokna-windows-wrapper-intent-v1';transaction_id=$plan.transaction_id;correlation_id=$plan.correlation_id;plan_sha256=(Hash $planPath);core_sha256=(Hash $CoreScript);legacy_snapshot=$null}
 SaveJson (Join-Path $tx 'wrapper-intent.json') $wrapperIntent
 $tracked=@($legacyStatePath,$legacyRuntime,$maintenanceReceipt,$printConfig,$printSecret,$queueDb,$runtimeConfig);$before=@{};foreach($p in $tracked){$before[$p]=Hash $p}
 $defaultBefore=TreeHash $defaultPrintRoot;$registryBefore=[string](Get-ItemProperty -Path $printKey -Name DataRoot).DataRoot;$printImageBefore=[string](Get-ItemProperty -LiteralPath $printServiceKey -Name ImagePath).ImagePath
 $proc=Start-Process -FilePath "$env:SystemRoot\System32\WindowsPowerShell\v1.0\powershell.exe" -ArgumentList @('-NoProfile','-ExecutionPolicy','Bypass','-File',$CoreScript,'-PlanFile',$planPath) -Wait -PassThru -NoNewWindow
 if($proc.ExitCode-ne0){$rp=Join-Path $tx 'install-result.json';$ep=Join-Path $tx 'events.jsonl';$rt=if(Test-Path $rp){Get-Content $rp -Raw}else{'<no-result>'};$et=if(Test-Path $ep){(Get-Content $ep -Tail 12)-join ' | '}else{'<no-events>'};throw ('CORE_UPDATE_EXIT_'+$proc.ExitCode+' RESULT='+$rt+' EVENTS='+$et)}
 $result=Get-Content (Join-Path $tx 'install-result.json') -Raw|ConvertFrom-Json
 Need ($result.status-eq'completed'-and$result.exit_code-eq0) 'CORE_UPDATE_RESULT_NOT_COMPLETED'
 $after=Get-Content $activeStatePath -Raw|ConvertFrom-Json
 Need (([string]$after.package_version)-eq$PackageVersion-and(Same ([string]$after.print_data_root) $printData)-and(Same ([string]$after.install_root) $program)-and(Same ([string]$after.data_root) $mainData)-and[bool]$after.paired) 'CORE_UPDATE_ACTIVE_STATE_NOT_COMMITTED'
 Need (([string]$after.last_pairing_id)-eq'F10-PRESERVE-PAIRING-MARKER'-and([string]$after.pairing_phase)-eq''-and([string]$after.pending_pairing_id)-eq''-and([string]$after.pairing_lifecycle)-eq'paired-v1') 'CORE_UPDATE_PAIRING_METADATA_LOST'
 Need ((Hash $runtimeExe)-eq$newRuntimeHash-and(Version3 $runtimeExe)-eq$newVersion) 'CORE_UPDATE_RUNTIME_TARGET_NOT_INSTALLED'
 Need ((Get-Service SoknaRuntime).Status-eq'Running') 'CORE_UPDATE_RUNTIME_SERVICE_NOT_RUNNING'
 $runtimeImageAfter=[string](Get-ItemProperty -LiteralPath $runtimeServiceKey -Name ImagePath).ImagePath
 Need ($runtimeImageAfter.IndexOf($runtimeExe,[StringComparison]::OrdinalIgnoreCase)-ge0) 'CORE_UPDATE_RUNTIME_REGISTRATION_MISMATCH'
 Need ((Get-Service SoknaPrintWorker).Status-eq'Stopped') 'CORE_UPDATE_PRINT_SERVICE_STATE_CHANGED'
 $printImageAfter=[string](Get-ItemProperty -LiteralPath $printServiceKey -Name ImagePath).ImagePath
 Need ($printImageAfter-eq$printImageBefore) 'CORE_UPDATE_PRINT_REGISTRATION_CHANGED'
 $backup=Join-Path $tx 'rollback\runtime\SoknaRuntimeService.exe'
 Need ((Test-Path -LiteralPath $backup -PathType Leaf)-and(Hash $backup)-eq$oldRuntimeHash) 'CORE_UPDATE_OLD_RUNTIME_BACKUP_MISSING'
 $registryAfter=[string](Get-ItemProperty -Path $printKey -Name DataRoot).DataRoot
 Need ($registryAfter.Equals($registryBefore,[StringComparison]::OrdinalIgnoreCase)-and$registryAfter.Equals($printData,[StringComparison]::OrdinalIgnoreCase)) 'CORE_UPDATE_PRINT_REGISTRY_CHANGED'
 Need ((TreeHash $defaultPrintRoot)-eq$defaultBefore) 'CORE_UPDATE_DEFAULT_PRINT_ROOT_CHANGED'
 foreach($p in $tracked){Need ((Hash $p)-eq$before[$p]) ('CORE_UPDATE_DATA_MUTATED_'+[IO.Path]::GetFileName($p))}
 $coreIntent=Get-Content (Join-Path $tx 'core-intent.json') -Raw|ConvertFrom-Json;$commitIntent=Get-Content (Join-Path $tx 'state-commit-intent.json') -Raw|ConvertFrom-Json
 Need ((Same ([string]$coreIntent.print_data_root) $printData)-and([string]$coreIntent.legacy_print_state_sha256)-eq$before[$legacyStatePath]) 'CORE_UPDATE_INTENT_PRINT_ROOT_MISMATCH'
 Need (Same ([string]$commitIntent.print_data_root) $printData) 'CORE_UPDATE_COMMIT_INTENT_PRINT_ROOT_MISMATCH'
 $runtimeAction=@($result.components|Where-Object component_id -eq 'runtime');$printAction=@($result.components|Where-Object component_id -eq 'print-agent')
 Need ($runtimeAction.Count-eq1-and$runtimeAction[0].action-eq'UPDATE'-and$printAction.Count-eq1-and$printAction[0].action-eq'KEEP') 'CORE_UPDATE_COMPONENT_ACTIONS_MISMATCH'
 $checks.runtime_component_replaced=$true
 $checks.runtime_service_started=$true
 $checks.old_runtime_backup_verified=$true
 $checks.split_c_and_d_roots_committed=$true
 $checks.pairing_metadata_preserved=$true
 $checks.legacy_d_state_and_runtime_config_unchanged=$true
 $checks.print_config_secret_and_queue_unchanged=$true
 $checks.c_runtime_config_and_maintenance_receipt_unchanged=$true
 $checks.print_worker_kept_stopped_and_registered=$true
 $checks.registry_binding_preserved=$true
 $checks.default_print_root_unchanged=$true
 $checks.all=($checks.Count-eq11-and@($checks.Values|Where-Object{$_-ne$true}).Count-eq0)
 Need $checks.all 'CORE_UPDATE_CHECKS_FAILED'
 $receipt=[ordered]@{status='PASS_F10_PACKAGED_CORE_DUAL_ROOT_RUNTIME_UPDATE';source='exact-packaged-core';package_version=$PackageVersion;old_runtime_version=$oldVersion;new_runtime_version=$newVersion;old_runtime_sha256=$oldRuntimeHash;new_runtime_sha256=$newRuntimeHash;source_core_sha256=(Hash $CoreScript);checks=$checks;synthetic_fixture=$true;component_actions='RUNTIME_UPDATE_PRINT_KEEP';production_authorized=$false}
 SaveJson (Join-Path $env:RUNNER_TEMP 'f10-core-dual-root-update-receipt.json') $receipt
 Write-Host 'PASS_F10_PACKAGED_CORE_DUAL_ROOT_RUNTIME_UPDATE'
}catch{
 $receipt=[ordered]@{status='FAIL_F10_PACKAGED_CORE_DUAL_ROOT_RUNTIME_UPDATE';error_type=$_.Exception.GetType().FullName;error=$_.Exception.Message;synthetic_fixture=$true}
 SaveJson (Join-Path $env:RUNNER_TEMP 'f10-core-dual-root-update-receipt.json') $receipt
 throw
}finally{
 foreach($name in $made){
  try{if((Get-Service -Name $name -ErrorAction Stop).Status-ne'Stopped'){Stop-Service -Name $name -Force -ErrorAction Stop}}catch{}
  & sc.exe delete $name|Out-Null
  for($i=0;$i-lt20-and(Get-Service -Name $name -ErrorAction SilentlyContinue);$i++){Start-Sleep -Milliseconds 250}
 }
 foreach($key in @($printKey,$print32)){if(Test-Path $key){Remove-Item $key -Recurse -Force}}
 foreach($path in @($program,$mainData,$lab)){if(Test-Path $path){Remove-Item $path -Recurse -Force}}
}
