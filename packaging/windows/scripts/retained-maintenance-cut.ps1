# Retained Maintenance shares the original install journal and recovery request.
# Once the activation intent exists the verified target is never downgraded by
# interrupted-install recovery. Print and Runtime are not stopped or restarted.
function Recover-RetainedMaintenanceFromRequest($r,$core,$wrap,$prior){
 $ErrorActionPreference='Stop'
 $forward=Prop $r 'maintenance_forward' $false
 if($forward-isnot[bool]){throw 'RETAINED_MAINTENANCE_MODE'}
 $name='SoknaMaintenanceSupervisor';$root=Join-Path $InstallRoot 'Maintenance\App';$bak=Join-Path $Backup 'maintenance'
 $snap=Join-Path $Backup 'maintenance.snapshot.json';$copy=Join-Path $TxDir 'maintenance-copy-intent.json';$activation=Join-Path $TxDir 'maintenance-registration-intent.json'
 $print=Service-Info 'SoknaPrintWorker';$runtime=Service-Info 'SoknaRuntime'
 if(!$print.WasRunning-or!$runtime.WasRunning){throw 'RETAINED_MAINTENANCE_PREFIX_NOT_RUNNING'}
 $state=Join-Path $DataRoot 'setup\windows-services-state.json'
 foreach($rel in @('runtime-registration-intent.json','state-commit-intent.json','legacy-retirement-intent.json','wrapper-core-exited.json','initial-rollback-reconciled.json','retained-prefix-reconciled.json','install-result.json','rollback\windows-services-state.target.json')){if(Test-Path -LiteralPath (Join-Path $TxDir $rel)){throw 'RETAINED_MAINTENANCE_LATE_BOUNDARY'}}
 if((DurableSha $state)-cne(DurableSha $prior)-or@($r.snapshots).Count-ne2-or@($r.stages).Count-ne$(if($forward){5}else{4})){throw 'RETAINED_MAINTENANCE_EVIDENCE'}
 $ms=@($r.snapshots|Where-Object id -eq 'maintenance');$ps=@($r.snapshots|Where-Object id -eq 'print-agent')
 if($ms.Count-ne1-or$ps.Count-ne1-or$ms[0].snapshot_sha256-cne(DurableSha $snap)-or$ps[0].snapshot_sha256-cne(DurableSha (Join-Path $Backup 'print-agent.snapshot.json'))){throw 'RETAINED_MAINTENANCE_SNAPSHOT_HASH'}
 Assert-RequestedTree (Join-Path $InstallRoot 'PrintAgent') $ps[0].tree
 Assert-RequestedTree $root $ms[0].tree
 foreach($item in @($r.stages)){if($item.intent_name-notin@('retained-print-cut-intent.json','print-registration-intent.json','maintenance-copy-intent.json','maintenance-old-tree','maintenance-registration-intent.json')){throw 'RETAINED_MAINTENANCE_STAGE_NAME'};if($item.intent_name-ne'maintenance-old-tree'-and$item.intent_sha256-cne(DurableSha (Join-Path $TxDir $item.intent_name))){throw 'RETAINED_MAINTENANCE_INTENT_HASH'}}
 $s=[IO.File]::ReadAllText($snap)|ConvertFrom-Json;$c=[IO.File]::ReadAllText($copy)|ConvertFrom-Json
 if($s.format-cne'sokna-windows-component-snapshot-v1'-or$s.transaction_id-cne$Tx-or$s.correlation_id-cne$Corr-or$s.component_id-cne'maintenance'-or[int]$s.sequence-ne1-or$s.root-cne$root-or$s.backup-cne$bak-or$s.service-cne$name-or$s.existed-isnot[bool]-or!$s.existed-or$s.was_installed-isnot[bool]-or!$s.was_installed-or$s.was_running-isnot[bool]-or$null-eq$s.registration-or$null-ne$s.print_fence){throw 'RETAINED_MAINTENANCE_SNAPSHOT_IDENTITY'}
 if($c.format-cne'sokna-windows-tree-copy-v1'-or$c.transaction_id-cne$Tx-or$c.target-cne$root){throw 'RETAINED_MAINTENANCE_COPY_IDENTITY'}
 $stage=[string]$c.stage;$old=[string]$c.old_tree
 $parent=[IO.Path]::GetFullPath((Join-Path $InstallRoot 'Maintenance'));$stageFull=[IO.Path]::GetFullPath($stage);$oldFull=[IO.Path]::GetFullPath($old)
 if(-not([IO.Path]::GetDirectoryName($stageFull).Equals($parent,[StringComparison]::OrdinalIgnoreCase))-or[IO.Path]::GetFileName($stageFull)-notmatch'^App\.__incoming\.[a-f0-9]{32}
 $cs=@($r.stages|Where-Object intent_name -eq 'maintenance-copy-intent.json');$os=@($r.stages|Where-Object intent_name -eq 'maintenance-old-tree')
 if($cs.Count-ne1-or$os.Count-ne1-or$os[0].intent_sha256-cne$cs[0].intent_sha256){throw 'RETAINED_MAINTENANCE_STAGE_EVIDENCE'}
 Assert-RequestedTree $stage $cs[0].tree;Assert-RequestedTree $old $os[0].tree;Assert-RequestedTree $bak $s.tree
 if((Owned-TreeHash $bak)-cne$s.before_tree_sha256){throw 'RETAINED_MAINTENANCE_BACKUP_CHANGED'}
 $source=Join-Path $InstallRoot '_payload\maintenance\app';Assert-RequestedTree $source $c.source_tree
 $live=Service-Info $name;$regPath='HKLM:\SYSTEM\CurrentControlSet\Services\'+$name
 if(!$live.Installed-or$live.ImagePath-cne$s.registration.image_path-or!(Registration-Matches 'maintenance' $live.ImagePath (Join-Path $root 'SoknaMaintenanceSupervisor.exe') $DataRoot)){throw 'RETAINED_MAINTENANCE_REGISTRATION'}
 $reg=Get-ItemProperty -LiteralPath $regPath -ErrorAction Stop
 if([string]$reg.ObjectName-ine'LocalSystem'-or[int]$reg.Start-notin@(2,4)-or(DurableSha $RecoveryRequest)-cne$RecoveryRequestSha){throw 'RETAINED_MAINTENANCE_REGISTRATION_OR_REQUEST'}
 if($forward){
  $a=[IO.File]::ReadAllText($activation)|ConvertFrom-Json
  if($a.format-cne'sokna-windows-maintenance-activation-intent-v1'-or$a.transaction_id-cne$Tx-or$a.correlation_id-cne$Corr-or$a.plan_sha256-cne$r.plan_sha256-or$a.snapshot_sha256-cne(DurableSha $snap)-or$a.copy_intent_sha256-cne(DurableSha $copy)-or$a.target_tree_sha256-cne(Owned-TreeHash $root)-or$a.image_path-cne$live.ImagePath-or(Test-Path -LiteralPath $stage)-or(Test-Path -LiteralPath $old)){throw 'RETAINED_MAINTENANCE_ACTIVATION'}
  Assert-RequestedTree $root $c.source_tree
  if($live.State-notin@('Running','Stopped')-or($live.State-eq'Running'-and[int]$reg.Start-ne2)){throw 'RETAINED_MAINTENANCE_SERVICE_STATE'}
  if(!$live.WasRunning){Wait-OwnedProcessesExit $root 15 $true;Set-Service -Name $name -StartupType Automatic -ErrorAction Stop;Set-ItemProperty -LiteralPath $regPath -Name DelayedAutoStart -Type DWord -Value 1 -ErrorAction Stop;Start-Svc $name}
  $after=Service-Info $name
  if(!$after.WasRunning-or$after.ImagePath-cne$live.ImagePath-or!(Get-Process -Id $after.ProcessId -ErrorAction Stop).Path.Equals((Join-Path $root 'SoknaMaintenanceSupervisor.exe'),[StringComparison]::OrdinalIgnoreCase)){throw 'RETAINED_MAINTENANCE_FORWARD_READBACK'}
 }else{
  if((Test-Path -LiteralPath $activation)-or$live.State-ne'Stopped'-or$live.ProcessId-ne0-or[int]$reg.Start-ne4){throw 'RETAINED_MAINTENANCE_NOT_FENCED'}
  Wait-OwnedProcessesExit $root 15 $true
  if((Owned-TreeHash $root)-cne$s.before_tree_sha256){if(Test-Path -LiteralPath $root){Remove-Item -LiteralPath $root -Recurse -Force -ErrorAction Stop};Copy-Item -LiteralPath $bak -Destination $root -Recurse -ErrorAction Stop}
  Assert-RequestedTree $root $s.tree
  foreach($p in @($stage,$old)){if(Test-Path -LiteralPath $p){Remove-Item -LiteralPath $p -Recurse -Force -ErrorAction Stop}}
  $snapshot=[pscustomobject]@{Root=$root;Service=$name;ServiceImage=[string]$s.registration.image_path;Registration=$s.registration;WasRunning=[bool]$s.was_running}
  Restore-OwnedStartup $snapshot
 }
 if((Service-Info 'SoknaPrintWorker').ProcessId-ne$print.ProcessId-or(Service-Info 'SoknaRuntime').ProcessId-ne$runtime.ProcessId-or(DurableSha $state)-cne(DurableSha $prior)){throw 'RETAINED_MAINTENANCE_PREFIX_CHANGED'}
 $receipt=[ordered]@{format='sokna-windows-retained-maintenance-recovery-v1';transaction_id=$Tx;correlation_id=$Corr;plan_sha256=[string]$r.plan_sha256;request_sha256=$RecoveryRequestSha;snapshot_sha256=(DurableSha $snap);copy_intent_sha256=(DurableSha $copy);forward=$forward;print_process_id=[int]$print.ProcessId;runtime_process_id=[int]$runtime.ProcessId;maintenance_process_id=[int](Service-Info $name).ProcessId;completed_at_utc=[DateTime]::UtcNow.ToString('o')}
 DurableJson (Join-Path $TxDir 'maintenance-recovery-reconciled.json') $receipt
 if(!$forward){DurableJson (Join-Path $TxDir 'initial-rollback-reconciled.json') ([ordered]@{format='sokna-windows-initial-cut-rollback-v1';transaction_id=$Tx;correlation_id=$Corr;plan_sha256=[string]$r.plan_sha256;core_intent_sha256=[string]$r.core_intent_sha256;wrapper_intent_sha256=[string]$r.wrapper_intent_sha256;request_sha256=$RecoveryRequestSha;retained_maintenance=$true;rollback_complete=$true;original_host_exit_unknown=$true;completed_at_utc=[DateTime]::UtcNow.ToString('o')});Write-Output 'INITIAL_CUT_ROLLBACK_VERIFIED'}
 Write-Output 'RETAINED_MAINTENANCE_RECOVERY_VERIFIED'
}
-or-not([IO.Path]::GetDirectoryName($oldFull).Equals($parent,[StringComparison]::OrdinalIgnoreCase))-or[IO.Path]::GetFileName($oldFull)-notmatch'^App\.__old\.[a-f0-9]{32}
 $cs=@($r.stages|Where-Object intent_name -eq 'maintenance-copy-intent.json');$os=@($r.stages|Where-Object intent_name -eq 'maintenance-old-tree')
 if($cs.Count-ne1-or$os.Count-ne1-or$os[0].intent_sha256-cne$cs[0].intent_sha256){throw 'RETAINED_MAINTENANCE_STAGE_EVIDENCE'}
 Assert-RequestedTree $stage $cs[0].tree;Assert-RequestedTree $old $os[0].tree;Assert-RequestedTree $bak $s.tree
 if((Owned-TreeHash $bak)-cne$s.before_tree_sha256){throw 'RETAINED_MAINTENANCE_BACKUP_CHANGED'}
 $source=Join-Path $InstallRoot '_payload\maintenance\app';Assert-RequestedTree $source $c.source_tree
 $live=Service-Info $name;$regPath='HKLM:\SYSTEM\CurrentControlSet\Services\'+$name
 if(!$live.Installed-or$live.ImagePath-cne$s.registration.image_path-or!(Registration-Matches 'maintenance' $live.ImagePath (Join-Path $root 'SoknaMaintenanceSupervisor.exe') $DataRoot)){throw 'RETAINED_MAINTENANCE_REGISTRATION'}
 $reg=Get-ItemProperty -LiteralPath $regPath -ErrorAction Stop
 if([string]$reg.ObjectName-ine'LocalSystem'-or[int]$reg.Start-notin@(2,4)-or(DurableSha $RecoveryRequest)-cne$RecoveryRequestSha){throw 'RETAINED_MAINTENANCE_REGISTRATION_OR_REQUEST'}
 if($forward){
  $a=[IO.File]::ReadAllText($activation)|ConvertFrom-Json
  if($a.format-cne'sokna-windows-maintenance-activation-intent-v1'-or$a.transaction_id-cne$Tx-or$a.correlation_id-cne$Corr-or$a.plan_sha256-cne$r.plan_sha256-or$a.snapshot_sha256-cne(DurableSha $snap)-or$a.copy_intent_sha256-cne(DurableSha $copy)-or$a.target_tree_sha256-cne(Owned-TreeHash $root)-or$a.image_path-cne$live.ImagePath-or(Test-Path -LiteralPath $stage)-or(Test-Path -LiteralPath $old)){throw 'RETAINED_MAINTENANCE_ACTIVATION'}
  Assert-RequestedTree $root $c.source_tree
  if($live.State-notin@('Running','Stopped')-or($live.State-eq'Running'-and[int]$reg.Start-ne2)){throw 'RETAINED_MAINTENANCE_SERVICE_STATE'}
  if(!$live.WasRunning){Wait-OwnedProcessesExit $root 15 $true;Set-Service -Name $name -StartupType Automatic -ErrorAction Stop;Set-ItemProperty -LiteralPath $regPath -Name DelayedAutoStart -Type DWord -Value 1 -ErrorAction Stop;Start-Svc $name}
  $after=Service-Info $name
  if(!$after.WasRunning-or$after.ImagePath-cne$live.ImagePath-or!(Get-Process -Id $after.ProcessId -ErrorAction Stop).Path.Equals((Join-Path $root 'SoknaMaintenanceSupervisor.exe'),[StringComparison]::OrdinalIgnoreCase)){throw 'RETAINED_MAINTENANCE_FORWARD_READBACK'}
 }else{
  if((Test-Path -LiteralPath $activation)-or$live.State-ne'Stopped'-or$live.ProcessId-ne0-or[int]$reg.Start-ne4){throw 'RETAINED_MAINTENANCE_NOT_FENCED'}
  Wait-OwnedProcessesExit $root 15 $true
  if((Owned-TreeHash $root)-cne$s.before_tree_sha256){if(Test-Path -LiteralPath $root){Remove-Item -LiteralPath $root -Recurse -Force -ErrorAction Stop};Copy-Item -LiteralPath $bak -Destination $root -Recurse -ErrorAction Stop}
  Assert-RequestedTree $root $s.tree
  foreach($p in @($stage,$old)){if(Test-Path -LiteralPath $p){Remove-Item -LiteralPath $p -Recurse -Force -ErrorAction Stop}}
  $snapshot=[pscustomobject]@{Root=$root;Service=$name;ServiceImage=[string]$s.registration.image_path;Registration=$s.registration;WasRunning=[bool]$s.was_running}
  Restore-OwnedStartup $snapshot
 }
 if((Service-Info 'SoknaPrintWorker').ProcessId-ne$print.ProcessId-or(Service-Info 'SoknaRuntime').ProcessId-ne$runtime.ProcessId-or(DurableSha $state)-cne(DurableSha $prior)){throw 'RETAINED_MAINTENANCE_PREFIX_CHANGED'}
 $receipt=[ordered]@{format='sokna-windows-retained-maintenance-recovery-v1';transaction_id=$Tx;correlation_id=$Corr;plan_sha256=[string]$r.plan_sha256;request_sha256=$RecoveryRequestSha;snapshot_sha256=(DurableSha $snap);copy_intent_sha256=(DurableSha $copy);forward=$forward;print_process_id=[int]$print.ProcessId;runtime_process_id=[int]$runtime.ProcessId;maintenance_process_id=[int](Service-Info $name).ProcessId;completed_at_utc=[DateTime]::UtcNow.ToString('o')}
 DurableJson (Join-Path $TxDir 'maintenance-recovery-reconciled.json') $receipt
 if(!$forward){DurableJson (Join-Path $TxDir 'initial-rollback-reconciled.json') ([ordered]@{format='sokna-windows-initial-cut-rollback-v1';transaction_id=$Tx;correlation_id=$Corr;plan_sha256=[string]$r.plan_sha256;core_intent_sha256=[string]$r.core_intent_sha256;wrapper_intent_sha256=[string]$r.wrapper_intent_sha256;request_sha256=$RecoveryRequestSha;retained_maintenance=$true;rollback_complete=$true;original_host_exit_unknown=$true;completed_at_utc=[DateTime]::UtcNow.ToString('o')});Write-Output 'INITIAL_CUT_ROLLBACK_VERIFIED'}
 Write-Output 'RETAINED_MAINTENANCE_RECOVERY_VERIFIED'
}
){throw 'RETAINED_MAINTENANCE_STAGE_SCOPE'}
 DurablePath $stageFull;DurablePath $oldFull
 $cs=@($r.stages|Where-Object intent_name -eq 'maintenance-copy-intent.json');$os=@($r.stages|Where-Object intent_name -eq 'maintenance-old-tree')
 if($cs.Count-ne1-or$os.Count-ne1-or$os[0].intent_sha256-cne$cs[0].intent_sha256){throw 'RETAINED_MAINTENANCE_STAGE_EVIDENCE'}
 Assert-RequestedTree $stage $cs[0].tree;Assert-RequestedTree $old $os[0].tree;Assert-RequestedTree $bak $s.tree
 if((Owned-TreeHash $bak)-cne$s.before_tree_sha256){throw 'RETAINED_MAINTENANCE_BACKUP_CHANGED'}
 $source=Join-Path $InstallRoot '_payload\maintenance\app';Assert-RequestedTree $source $c.source_tree
 $live=Service-Info $name;$regPath='HKLM:\SYSTEM\CurrentControlSet\Services\'+$name
 if(!$live.Installed-or$live.ImagePath-cne$s.registration.image_path-or!(Registration-Matches 'maintenance' $live.ImagePath (Join-Path $root 'SoknaMaintenanceSupervisor.exe') $DataRoot)){throw 'RETAINED_MAINTENANCE_REGISTRATION'}
 $reg=Get-ItemProperty -LiteralPath $regPath -ErrorAction Stop
 if([string]$reg.ObjectName-ine'LocalSystem'-or[int]$reg.Start-notin@(2,4)-or(DurableSha $RecoveryRequest)-cne$RecoveryRequestSha){throw 'RETAINED_MAINTENANCE_REGISTRATION_OR_REQUEST'}
 if($forward){
  $a=[IO.File]::ReadAllText($activation)|ConvertFrom-Json
  if($a.format-cne'sokna-windows-maintenance-activation-intent-v1'-or$a.transaction_id-cne$Tx-or$a.correlation_id-cne$Corr-or$a.plan_sha256-cne$r.plan_sha256-or$a.snapshot_sha256-cne(DurableSha $snap)-or$a.copy_intent_sha256-cne(DurableSha $copy)-or$a.target_tree_sha256-cne(Owned-TreeHash $root)-or$a.image_path-cne$live.ImagePath-or(Test-Path -LiteralPath $stage)-or(Test-Path -LiteralPath $old)){throw 'RETAINED_MAINTENANCE_ACTIVATION'}
  Assert-RequestedTree $root $c.source_tree
  if($live.State-notin@('Running','Stopped')-or($live.State-eq'Running'-and[int]$reg.Start-ne2)){throw 'RETAINED_MAINTENANCE_SERVICE_STATE'}
  if(!$live.WasRunning){Wait-OwnedProcessesExit $root 15 $true;Set-Service -Name $name -StartupType Automatic -ErrorAction Stop;Set-ItemProperty -LiteralPath $regPath -Name DelayedAutoStart -Type DWord -Value 1 -ErrorAction Stop;Start-Svc $name}
  $after=Service-Info $name
  if(!$after.WasRunning-or$after.ImagePath-cne$live.ImagePath-or!(Get-Process -Id $after.ProcessId -ErrorAction Stop).Path.Equals((Join-Path $root 'SoknaMaintenanceSupervisor.exe'),[StringComparison]::OrdinalIgnoreCase)){throw 'RETAINED_MAINTENANCE_FORWARD_READBACK'}
 }else{
  if((Test-Path -LiteralPath $activation)-or$live.State-ne'Stopped'-or$live.ProcessId-ne0-or[int]$reg.Start-ne4){throw 'RETAINED_MAINTENANCE_NOT_FENCED'}
  Wait-OwnedProcessesExit $root 15 $true
  if((Owned-TreeHash $root)-cne$s.before_tree_sha256){if(Test-Path -LiteralPath $root){Remove-Item -LiteralPath $root -Recurse -Force -ErrorAction Stop};Copy-Item -LiteralPath $bak -Destination $root -Recurse -ErrorAction Stop}
  Assert-RequestedTree $root $s.tree
  foreach($p in @($stage,$old)){if(Test-Path -LiteralPath $p){Remove-Item -LiteralPath $p -Recurse -Force -ErrorAction Stop}}
  $snapshot=[pscustomobject]@{Root=$root;Service=$name;ServiceImage=[string]$s.registration.image_path;Registration=$s.registration;WasRunning=[bool]$s.was_running}
  Restore-OwnedStartup $snapshot
 }
 if((Service-Info 'SoknaPrintWorker').ProcessId-ne$print.ProcessId-or(Service-Info 'SoknaRuntime').ProcessId-ne$runtime.ProcessId-or(DurableSha $state)-cne(DurableSha $prior)){throw 'RETAINED_MAINTENANCE_PREFIX_CHANGED'}
 $receipt=[ordered]@{format='sokna-windows-retained-maintenance-recovery-v1';transaction_id=$Tx;correlation_id=$Corr;plan_sha256=[string]$r.plan_sha256;request_sha256=$RecoveryRequestSha;snapshot_sha256=(DurableSha $snap);copy_intent_sha256=(DurableSha $copy);forward=$forward;print_process_id=[int]$print.ProcessId;runtime_process_id=[int]$runtime.ProcessId;maintenance_process_id=[int](Service-Info $name).ProcessId;completed_at_utc=[DateTime]::UtcNow.ToString('o')}
 DurableJson (Join-Path $TxDir 'maintenance-recovery-reconciled.json') $receipt
 if(!$forward){DurableJson (Join-Path $TxDir 'initial-rollback-reconciled.json') ([ordered]@{format='sokna-windows-initial-cut-rollback-v1';transaction_id=$Tx;correlation_id=$Corr;plan_sha256=[string]$r.plan_sha256;core_intent_sha256=[string]$r.core_intent_sha256;wrapper_intent_sha256=[string]$r.wrapper_intent_sha256;request_sha256=$RecoveryRequestSha;retained_maintenance=$true;rollback_complete=$true;original_host_exit_unknown=$true;completed_at_utc=[DateTime]::UtcNow.ToString('o')});Write-Output 'INITIAL_CUT_ROLLBACK_VERIFIED'}
 Write-Output 'RETAINED_MAINTENANCE_RECOVERY_VERIFIED'
}
