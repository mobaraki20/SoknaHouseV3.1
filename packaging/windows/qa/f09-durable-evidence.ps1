param([Parameter(Mandatory=$true)][string]$CorePath,[Parameter(Mandatory=$true)][string]$WrapperPath,[Parameter(Mandatory=$true)][string]$ReceiptPath)
$ErrorActionPreference='Stop'
Set-StrictMode -Version Latest
if($env:RUNNER_ENVIRONMENT-ne'github-hosted'-or$env:GITHUB_ACTIONS-ne'true'){throw 'DISPOSABLE_ONLY'}
if($PSVersionTable.PSEdition-ne'Desktop'){throw 'WINDOWS_POWERSHELL_51_REQUIRED'}
function Need([bool]$ok,[string]$code){if(!$ok){throw $code}}
function Functions([string]$path){
 $tokens=$null;$errors=$null
 $ast=[System.Management.Automation.Language.Parser]::ParseFile($path,[ref]$tokens,[ref]$errors)
 Need ($errors.Count-eq0) 'F09_DURABLE_PARSE'
 $result=@{}
 foreach($n in $ast.FindAll({param($node) $node-is[System.Management.Automation.Language.FunctionDefinitionAst]},$true)){
  if(!$result.ContainsKey($n.Name)){$result[$n.Name]=$n.Extent.Text}
 }
 return $result
}
$core=Functions $CorePath
$wrapper=Functions $WrapperPath
$common=@('DurablePath','DurableBytes','DurableJson','DurableSha')
foreach($name in $common){
 Need ($core.ContainsKey($name)-and$wrapper.ContainsKey($name)-and$core[$name]-ceq$wrapper[$name]) 'F09_DURABLE_SHARED_IO_DRIFT'
 Invoke-Expression $core[$name]
}
foreach($name in @('DurableTree','SaveDurableSnapshot')){Need ($core.ContainsKey($name)) 'F09_DURABLE_FUNCTION_MISSING';Invoke-Expression $core[$name]}
Invoke-Expression $wrapper['Wait-PidExit']
Wait-PidExit 0 0
$lab=Join-Path $env:RUNNER_TEMP ('f09-durable-evidence-'+[guid]::NewGuid().ToString('N'))
[void][IO.Directory]::CreateDirectory($lab)
$checks=[ordered]@{}
try{
 $source=Join-Path $lab 'source'
 $Backup=Join-Path $lab 'rollback'
 [void][IO.Directory]::CreateDirectory($source)
 [void][IO.Directory]::CreateDirectory($Backup)
 [void][IO.Directory]::CreateDirectory((Join-Path $source 'empty'))
 [IO.File]::WriteAllText((Join-Path $source 'normal.bin'),'synthetic normal')
 [IO.File]::WriteAllText((Join-Path $source 'hidden.bin'),'synthetic hidden')
 [IO.File]::SetAttributes((Join-Path $source 'hidden.bin'),[IO.FileAttributes]::Hidden)
 $tree=DurableTree $source
 Need ($tree.exists-and$tree.rows.Count-eq3-and@($tree.rows|Where-Object{$_.path-eq'hidden.bin'-and$_.kind-eq'file'}).Count-eq1-and@($tree.rows|Where-Object{$_.path-eq'empty'-and$_.kind-eq'directory'}).Count-eq1) 'F09_DURABLE_COMPLETE_TREE'
 $checks.hidden_and_empty_directory_inventory=$true
 $target=Join-Path $Backup 'runtime'
 Copy-Item -LiteralPath $source -Destination $target -Recurse -Force
 $Snapshots=@{runtime=[pscustomobject]@{Root=$source;Backup=$target;Existed=$true;BeforeHash='synthetic-hash';Service='';WasInstalled=$false;WasRunning=$false;ServiceImage='';PrintFence=$null}}
 $Applied=[Collections.Generic.List[string]]::new()
 $Tx='ins-20261222T000000Z-0123456789';$Corr='corr-0123456789abcdef0123456789abcdef'
 SaveDurableSnapshot 'runtime' $tree
 $record=Join-Path $Backup 'runtime.snapshot.json'
 $r=[IO.File]::ReadAllText($record)|ConvertFrom-Json
 Need ($r.transaction_id-ceq$Tx-and$r.sequence-eq0-and$r.tree.rows.Count-eq3-and$r.existed-and-not$r.was_installed) 'F09_DURABLE_SNAPSHOT_RECORD'
 $recordHash=DurableSha $record
 $checks.exact_snapshot_sealed_before_mutation=$true
 $refused=$false
 try{SaveDurableSnapshot 'runtime' $tree}catch{$refused=$_.Exception.Message-match'LIFECYCLE_EVIDENCE_ALREADY_EXISTS'}
 Need ($refused-and(DurableSha $record)-ceq$recordHash) 'F09_DURABLE_IMMUTABLE_RECORD'
 $checks.immutable_snapshot_record=$true
 [IO.File]::WriteAllText((Join-Path $target 'normal.bin'),'tampered fixture')
 $refused=$false
 try{SaveDurableSnapshot 'runtime' $tree}catch{$refused=$_.Exception.Message-match'LIFECYCLE_SNAPSHOT_DURABILITY_MISMATCH'}
 Need ($refused-and(DurableSha $record)-ceq$recordHash) 'F09_DURABLE_TAMPER_REFUSAL'
 $checks.tampered_snapshot_refused=$true
 $absent=DurableTree (Join-Path $lab 'not-created')
 Need (!$absent.exists-and$absent.rows.Count-eq0) 'F09_DURABLE_ABSENCE'
 $checks.absence_is_not_empty_tree=$true
 $outside=Join-Path $lab 'outside'
 [void][IO.Directory]::CreateDirectory($outside)
 $junction=Join-Path $source 'unsafe-link'
 New-Item -ItemType Junction -Path $junction -Target $outside|Out-Null
 try{
  $refused=$false
  try{DurableTree $source|Out-Null}catch{$refused=$_.Exception.Message-match'LIFECYCLE_SNAPSHOT_REPARSE'}
  Need $refused 'F09_DURABLE_REPARSE_REFUSAL'
  $refused=$false
  try{DurableJson (Join-Path $junction 'not-written.json') @{phase='test'}}catch{$refused=$_.Exception.Message-match'LIFECYCLE_EVIDENCE_REPARSE'}
  Need ($refused-and-not[IO.File]::Exists((Join-Path $outside 'not-written.json'))) 'F09_DURABLE_REPARSE_WRITE_REFUSAL'
 }finally{[IO.Directory]::Delete($junction)}
 $checks.reparse_read_and_write_refused=$true
 $result=Join-Path $lab 'result.json'
 DurableJson $result @{status='before'}
 DurableJson $result @{status='after'} $true
 Need (([IO.File]::ReadAllText($result)|ConvertFrom-Json).status-eq'after') 'F09_DURABLE_ATOMIC_REPLACE'
 $checks.atomic_receipt_replace=$true
 # Abruptly terminate only the disposable child after the exact writer
 # returns. Read the persisted bytes from a separate process lifetime.
 $child=Join-Path $lab 'cut-fixture.ps1'
 $cut=Join-Path $lab 'cut-intent.json'
 $body="param([string]"+'$Output'+")"+[Environment]::NewLine+'$ErrorActionPreference="Stop"'+[Environment]::NewLine+(($common|ForEach-Object{$core[$_]}) -join [Environment]::NewLine)
 $body+=[Environment]::NewLine+'DurableJson $Output @{phase="before-mutation";sequence=7}; Start-Sleep -Seconds 60'
 [IO.File]::WriteAllText($child,$body,[Text.UTF8Encoding]::new($true))
 $native=Join-Path $PSHOME 'powershell.exe'
 $p=Start-Process -FilePath $native -ArgumentList @('-NoProfile','-NonInteractive','-ExecutionPolicy','Bypass','-File',('"'+$child+'"'),'-Output',('"'+$cut+'"')) -PassThru
 try{
  for($i=0;$i-lt100-and-not[IO.File]::Exists($cut)-and-not$p.HasExited;$i++){Start-Sleep -Milliseconds 100}
  Need ([IO.File]::Exists($cut)-and-not$p.HasExited) 'F09_DURABLE_CUT_NOT_REACHED'
  $before=DurableSha $cut
  $p.Kill();$p.WaitForExit()
  $r=[IO.File]::ReadAllText($cut)|ConvertFrom-Json
  Need ((DurableSha $cut)-ceq$before-and$r.phase-eq'before-mutation'-and$r.sequence-eq7) 'F09_DURABLE_CUT_EVIDENCE_LOST'
 }finally{if(!$p.HasExited){$p.Kill();$p.WaitForExit()};$p.Dispose()}
 $checks.exact_writer_process_cut_persisted=$true
 $checks.legacy_wait_pid_binding=$true
 # Exercise the actual shipped SaveSnap + Restore, not a second rollback
 # implementation. Disposable runner only, fixed absent service names.
 foreach($name in @('Safe','Sha','Prop','Service-Info','Service-Exe','Owned','Wait-ProcessExit','Get-OwnedProcesses','Wait-OwnedProcessesExit','Stop-Svc','Delete-Svc','Create-Svc','Start-Svc','Owned-TreeHash','Snapshot','SaveSnap','Restore','Read-OwnedStartup','Restore-OwnedStartup','Event')){
  Need ($core.ContainsKey($name)) 'F09_STARTUP_FUNCTION_MISSING'
  Invoke-Expression $core[$name]
 }
 $Events=Join-Path $lab 'startup-events.jsonl';$Session='qa-startup';$CurrentComponent='-';$CurrentPhase='Rollback QA'
 foreach($case in @(
  @{id='runtime';name='SoknaRuntime';start=2;delayed=1;mode='Automatic'},
  @{id='maintenance';name='SoknaMaintenanceSupervisor';start=3;delayed=$null;mode='Manual'},
  @{id='runtime';name='SoknaRuntime';start=4;delayed=0;mode='Disabled'}
 )){
  $name=$case.name;$id=$case.id
  Need (!(Service-Info $name).Installed) 'F09_STARTUP_QA_PREEXISTING_SERVICE'
  $program=Join-Path $lab ('startup-'+$id+'-'+$case.start)
  [void][IO.Directory]::CreateDirectory($program)
  $fake=Join-Path $program 'synthetic.bin.exe'
  [IO.File]::WriteAllText($fake,'synthetic previous program')
  $image='"'+$fake+'"'
  $key='HKLM:\SYSTEM\CurrentControlSet\Services\'+$name
  $Backup=Join-Path $lab ('startup-backup-'+$id+'-'+$case.start);[void][IO.Directory]::CreateDirectory($Backup)
  $Snapshots=@{};$Applied=[Collections.Generic.List[string]]::new()
  try{
   # Never start the synthetic executable.
   Create-Svc $name $image 'SOKNA synthetic startup rollback QA' $false
   Set-Service -Name $name -StartupType $case.mode -ErrorAction Stop
   if($null-ne$case.delayed){Set-ItemProperty -LiteralPath $key -Name DelayedAutoStart -Type DWord -Value ([int]$case.delayed) -ErrorAction Stop}
   elseif((Get-ItemProperty -LiteralPath $key).PSObject.Properties.Name-contains'DelayedAutoStart'){Remove-ItemProperty -LiteralPath $key -Name DelayedAutoStart -ErrorAction Stop}
   $before=DurableSha $fake
   SaveSnap $id $program $name
   $saved=$Snapshots[$id].Registration
   $r=[IO.File]::ReadAllText((Join-Path $Backup ($id+'.snapshot.json')))|ConvertFrom-Json
   Need ($saved.start-eq$case.start-and$saved.delayed-eq$case.delayed-and$r.registration.start-eq$case.start-and$r.registration.delayed-eq$case.delayed-and-not$r.was_running) 'F09_STARTUP_CAPTURE'
   # Mutate both binary and startup policy in this synthetic fixture.
   [IO.File]::WriteAllText($fake,'synthetic replacement program')
   Set-Service -Name $name -StartupType Manual -ErrorAction Stop
   Restore $id
   $after=Read-OwnedStartup $Snapshots[$id]
   Need ($after.start-eq$case.start-and$after.delayed-eq$case.delayed-and$after.image_path-ceq$image-and(DurableSha $fake)-ceq$before-and(Service-Info $name).State-eq'Stopped') 'F09_STARTUP_EXACT_RESTORE'
   $checks['retained_'+$id+'_startup_'+$case.start+'_actual_rollback']=$true
   # A mismatched account or command is not accepted as a prior witness.
   $prior=$Snapshots[$id].Registration;$old=$prior.account
   try{
    $prior.account='synthetic invalid account'
    $refused=$false
    try{Restore-OwnedStartup $Snapshots[$id]}catch{$refused=$_.Exception.Message-match'ROLLBACK_STARTUP_WITNESS_INVALID'}
    Need $refused 'F09_STARTUP_INVALID_WITNESS_ACCEPTED'
   }finally{$prior.account=$old}
  }finally{
   if((Service-Info $name).Installed){
    Need ((Service-Info $name).ImagePath-ceq$image) 'F09_STARTUP_QA_CLEANUP_IDENTITY'
    Delete-Svc $name $program
   }
  }
 }
 $checks.retained_startup_invalid_witness_refused=$true

 [ordered]@{status='PASS_F09_DURABLE_EVIDENCE_NATIVE_ONLY';checks=$checks;core_sha256=(DurableSha $CorePath);wrapper_sha256=(DurableSha $WrapperPath);actual_lifecycle_cut_recovery=$false;production_authorized=$false}|ConvertTo-Json -Depth 6|Set-Content -LiteralPath $ReceiptPath -Encoding UTF8
 Write-Host ('PASS_F09_DURABLE_EVIDENCE_NATIVE_ONLY '+$checks.Count)
}finally{if([IO.Directory]::Exists($lab)){Remove-Item -LiteralPath $lab -Recurse -Force}}
