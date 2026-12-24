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

 # Native retained-runtime recovery consumer with different synthetic old
 # and new bytes, exact shipped Core and real (stopped) SCM registration.
 # This test does not execute the synthetic executable or simulate a real
 # process cut; the separate packed GUI test covers the actual cut.
 foreach($name in @('Registration-Matches','RuntimeCutMeta','RuntimeCutAclEqual','RuntimeCutFileMetaEqual','Save-RetainedRuntimeCut','RuntimeCutPrefix','RuntimeCutReplace','Copy-RetainedRuntimeTarget','Assert-RetainedRuntimeBoundary','Restore-RetainedRuntime')){
  Need ($core.ContainsKey($name)) 'F09_RETAINED_RUNTIME_FUNCTION_MISSING'
  Invoke-Expression $core[$name]
 }
 $InstallRoot=Join-Path $lab 'retained-program';$ShellRoot=$InstallRoot;$DataRoot=Join-Path $lab 'retained-data'
 $Tx='ins-20261223T000000Z-1234567890';$Corr='corr-1234567890abcdef1234567890abcdef';$Session='qa-retained-runtime'
 $TxDir=Join-Path $DataRoot ('Installer\logs\'+$Tx);$Backup=Join-Path $TxDir 'rollback';$Events=Join-Path $TxDir 'system-events.jsonl';$PlanFile=Join-Path $TxDir 'update-plan.json'
 $program=Join-Path $InstallRoot 'Runtime';$payload=Join-Path $ShellRoot '_payload\runtime'
 foreach($d in @($program,$payload,$Backup,(Join-Path $DataRoot 'setup'))){[void][IO.Directory]::CreateDirectory($d)}
 $file=Join-Path $program 'SoknaRuntimeService.exe';$target=Join-Path $payload 'SoknaRuntimeService.exe'
 [IO.File]::WriteAllText($file,'SYNTHETIC_OLD_RUNTIME_NOT_EXECUTABLE')
 [IO.File]::WriteAllText($target,'SYNTHETIC_NEW_RUNTIME_NOT_EXECUTABLE_AND_DIFFERENT')
 $image='"'+$file+'" --config "'+(Join-Path $DataRoot 'runtime\runtime-config.json')+'"'
 $oldSha=DurableSha $file;$newSha=DurableSha $target
 $statePath=Join-Path $DataRoot 'setup\windows-services-state.json'
 DurableJson $statePath ([ordered]@{format='sokna-windows-services-install-state-v2';package_owner='windows-services-packaging';package_version='1.1.34';install_root=$InstallRoot;data_root=$DataRoot;paired=$true})
 $oldStateSha=DurableSha $statePath
 [IO.File]::Copy($statePath,(Join-Path $Backup 'windows-services-state.before.json'))
 $plan=[ordered]@{format='sokna-windows-install-plan-v3';schema_version=3;mode='repair';package_version='1.1.34';transaction_id=$Tx;correlation_id=$Corr;setup_session_id=$Session;install_root=$InstallRoot;shell_root=$ShellRoot;data_root=$DataRoot}
 DurableJson $PlanFile $plan
 $coreIntent=Join-Path $TxDir 'core-intent.json';$wrapIntent=Join-Path $TxDir 'wrapper-intent.json'
 DurableJson $coreIntent ([ordered]@{format='sokna-windows-core-intent-v1';transaction_id=$Tx;correlation_id=$Corr;plan_sha256=(DurableSha $PlanFile);old_state_exists=$true;old_state_sha256=$oldStateSha;first_recovery_provision=$false})
 DurableJson $wrapIntent ([ordered]@{format='sokna-windows-wrapper-intent-v1';transaction_id=$Tx;correlation_id=$Corr;plan_sha256=(DurableSha $PlanFile);core_sha256=(DurableSha $CorePath);legacy_snapshot=$null})
 $Snapshots=@{};$Applied=[Collections.Generic.List[string]]::new()
 $name='SoknaRuntime';$reg='HKLM:\SYSTEM\CurrentControlSet\Services\SoknaRuntime'
 Need (!(Service-Info $name).Installed) 'F09_RETAINED_RUNTIME_QA_PREEXISTING_SERVICE'
 try{
  Create-Svc $name $image 'SOKNA synthetic retained runtime QA' $true
  # The SCM registration is real but never start this synthetic executable.
  $priorMeta=RuntimeCutMeta $file;$priorRoot=RuntimeCutMeta $program
  SaveSnap 'runtime' $program $name;$Applied.Add('runtime')
  $r=[pscustomobject]@{TargetPath=$target;TargetHash=$newSha;InstalledHash=$oldSha}
  Save-RetainedRuntimeCut $r
  $intent=Join-Path $TxDir 'retained-runtime-cut-intent.json';$snap=Join-Path $Backup 'runtime.snapshot.json'
  Need ((Test-Path -LiteralPath $intent)-and[int](Get-ItemProperty -LiteralPath $reg).Start-eq4-and(Service-Info $name).State-eq'Stopped') 'F09_RETAINED_RUNTIME_FENCE'
  $checks.retained_runtime_durable_fence_before_copy=$true
  $stage=$file+'.__sokna-'+$Tx
  RuntimeCutReplace $target $file $stage $newSha
  $afterMeta=RuntimeCutMeta $file
  $diag=[ordered]@{new_hash=((DurableSha $file)-ceq$newSha);acl_exact=($afterMeta.sddl-ceq$priorMeta.sddl);stage_absent=(-not(Test-Path -LiteralPath $stage));registration_intent_absent=(-not(Test-Path -LiteralPath (Join-Path $TxDir 'runtime-registration-intent.json')))}
  # SDDL is from an ephemeral synthetic runner, not operator data. Emit
  # only structural comparison of security descriptor sections.
  $oldAcl=[Security.AccessControl.RawSecurityDescriptor]::new([string]$priorMeta.sddl)
  $newAcl=[Security.AccessControl.RawSecurityDescriptor]::new([string]$afterMeta.sddl)
  $diag.owner_equal=($oldAcl.Owner-eq$newAcl.Owner);$diag.group_equal=($oldAcl.Group-eq$newAcl.Group)
  $diag.flags_before=[int]$oldAcl.ControlFlags;$diag.flags_after=[int]$newAcl.ControlFlags
  $diag.dacl_before_count=$oldAcl.DiscretionaryAcl.Count;$diag.dacl_after_count=$newAcl.DiscretionaryAcl.Count
  $diag.dacl_before_flags=@($oldAcl.DiscretionaryAcl|ForEach-Object{[int]$_.AceFlags})
  $diag.dacl_after_flags=@($newAcl.DiscretionaryAcl|ForEach-Object{[int]$_.AceFlags})
  Write-Host ('F09_RETAINED_RUNTIME_ATOMIC_DIAGNOSTIC '+($diag|ConvertTo-Json -Compress))
  Need $diag.new_hash 'F09_RETAINED_RUNTIME_ATOMIC_HASH'
  Need (RuntimeCutAclEqual $priorMeta.sddl $afterMeta.sddl) 'F09_RETAINED_RUNTIME_ATOMIC_ACL'
  $checks.retained_runtime_leaf_dacl_exact_except_autoinherited_bookkeeping=$true
  # Deliberately change an access mask in the synthetic descriptor, not the live ACL.
  $ace=$newAcl.DiscretionaryAcl[0];$ace.AccessMask=$ace.AccessMask-bxor1
  Need (-not(RuntimeCutAclEqual $priorMeta.sddl ($newAcl.GetSddlForm([Security.AccessControl.AccessControlSections]'Owner,Group,Access')))) 'F09_RETAINED_RUNTIME_CHANGED_ACCESS_MASK_ACCEPTED'
  $checks.retained_runtime_changed_access_mask_refused=$true
  Need $diag.stage_absent 'F09_RETAINED_RUNTIME_ATOMIC_STAGE'
  Need $diag.registration_intent_absent 'F09_RETAINED_RUNTIME_ATOMIC_REGISTRATION'
  $checks.retained_runtime_atomic_replacement_distinct_bytes_acl_preserved=$true
  $request=Join-Path $TxDir ('initial-rollback-request-'+[guid]::NewGuid().ToString('N')+'.json')
  DurableJson $request ([ordered]@{format='sokna-windows-initial-cut-request-v1';transaction_id=$Tx;correlation_id=$Corr;plan_sha256=(DurableSha $PlanFile);core_sha256=(DurableSha $CorePath);core_intent_sha256=(DurableSha $coreIntent);wrapper_intent_sha256=(DurableSha $wrapIntent);retained_runtime=$true;snapshots=@(@{id='runtime';snapshot_sha256=(DurableSha $snap)});stages=@(@{intent_name='retained-runtime-cut-intent.json';intent_sha256=(DurableSha $intent)})})
  $requestSha=DurableSha $request
  function Invoke-RetainedRuntimeCore {
   # Windows PowerShell turns native stderr into a terminating ErrorRecord
   # under Stop; expected negative cases must capture exit status first.
   $priorPreference=$ErrorActionPreference
   try{
    $ErrorActionPreference='Continue'
    $output=& $native -NoProfile -NonInteractive -ExecutionPolicy Bypass -File $CorePath -PlanFile $PlanFile -RecoveryRequest $request -RecoveryRequestSha $requestSha 2>&1
    $code=$LASTEXITCODE
   }finally{$ErrorActionPreference=$priorPreference}
   $eventsText=if(Test-Path -LiteralPath $Events){[IO.File]::ReadAllText($Events)}else{''}
   $eventCodes=@([regex]::Matches($eventsText,'(?:RETAINED_RUNTIME|INITIAL_CUT|ROLLBACK)_[A-Z_]{1,60}')|ForEach-Object Value|Sort-Object -Unique)
   Write-Host ('F09_RETAINED_RUNTIME_QA_EVENT_CODES '+($eventCodes -join ','))
   # Only bounded synthetic error codes are logged, no raw request.
   $codes=@([regex]::Matches(($output|Out-String),'(?:RETAINED_RUNTIME|INITIAL_CUT|ROLLBACK)_[A-Z_]{1,60}')|ForEach-Object Value|Sort-Object -Unique)
   Write-Host ('F09_RETAINED_RUNTIME_QA_CORE_EXIT '+$code+' '+($codes -join ','))
   return $code
  }
  $receipt=Join-Path $TxDir 'initial-rollback-reconciled.json'
  $snapSha=DurableSha $snap;$intentSha=DurableSha $intent
  [IO.File]::WriteAllText($stage,'unrelated fixture content')
  Need ((Invoke-RetainedRuntimeCore)-ne0-and[IO.File]::ReadAllText($stage)-ceq'unrelated fixture content'-and(DurableSha $file)-ceq$newSha-and-not(Test-Path -LiteralPath $receipt)) 'F09_RETAINED_RUNTIME_UNKNOWN_STAGE_REFUSAL'
  $checks.retained_runtime_unknown_stage_refused=$true
  Remove-Item -LiteralPath $stage -Force
  # A prefix left by another interrupted replacement is distinguishable from
  # unrelated data. The real consumer may clear only this known stage.
  [IO.File]::WriteAllText($stage,'SYNTHETIC_OLD_RUNTIME')
  Need ((Invoke-RetainedRuntimeCore)-eq0-and(Test-Path -LiteralPath $receipt)-and(DurableSha $file)-ceq$oldSha-and-not(Test-Path -LiteralPath $stage)) 'F09_RETAINED_RUNTIME_CONSUMER'
  $receiptDoc=[IO.File]::ReadAllText($receipt)|ConvertFrom-Json
  Need ($receiptDoc.retained_runtime-and$receiptDoc.rollback_complete-and$receiptDoc.original_host_exit_unknown-and$receiptDoc.request_sha256-ceq$requestSha) 'F09_RETAINED_RUNTIME_RECEIPT'
  Need ((RuntimeCutFileMetaEqual $priorMeta (RuntimeCutMeta $file))-and((RuntimeCutMeta $program)|ConvertTo-Json -Compress)-ceq($priorRoot|ConvertTo-Json -Compress)) 'F09_RETAINED_RUNTIME_EXACT_METADATA'
  Need ((DurableSha $statePath)-ceq$oldStateSha-and(DurableSha $snap)-ceq$snapSha-and(DurableSha $intent)-ceq$intentSha-and(Service-Info $name).ImagePath-ceq$image-and(Service-Info $name).State-eq'Stopped'-and[int](Get-ItemProperty -LiteralPath $reg).Start-eq2-and[int](Get-ItemProperty -LiteralPath $reg).DelayedAutoStart-eq1) 'F09_RETAINED_RUNTIME_EXACT_PRIOR_STATE'
  $checks.retained_runtime_original_file_metadata_scm_state_recovered=$true
  $receiptSha=DurableSha $receipt
  Need ((Invoke-RetainedRuntimeCore)-ne0-and(DurableSha $receipt)-ceq$receiptSha) 'F09_RETAINED_RUNTIME_REPEAT_REFUSAL'
  $checks.retained_runtime_closed_request_refused=$true
 }finally{
  if((Service-Info $name).Installed){
   Need ((Service-Info $name).ImagePath-ceq$image) 'F09_RETAINED_RUNTIME_QA_CLEANUP_IDENTITY'
   Delete-Svc $name $program
  }
 }

 # Existing Rollback function, with a synthetic Restore/Event observer.
 # No services or real files are touched by this targeted guard test.
 if($core.ContainsKey('Recover-RetainedMaintenanceFromRequest')){
  Need ($core.ContainsKey('Has-ActivatedRetainedPrefix')-and$core.ContainsKey('Rollback')) 'F09_ACTIVATED_PREFIX_GUARD_MISSING'
  & {
   $TxDir=Join-Path $lab 'activated-rollback-guard'
   [void][IO.Directory]::CreateDirectory($TxDir)
   $Applied=[Collections.Generic.List[string]]::new()
   $Applied.Add('print-agent');$Applied.Add('maintenance')
   $observed=[Collections.Generic.List[string]]::new()
   function Restore([string]$id){$observed.Add($id)}
   function Event([string]$name,[string]$result,$data=$null){}
   Invoke-Expression $core['Has-ActivatedRetainedPrefix']
   Invoke-Expression $core['Rollback']
   Need ((Rollback)-eq$true-and$observed.Count-eq2-and$observed[0]-ceq'maintenance'-and$observed[1]-ceq'print-agent') 'F09_PREACTIVATION_ROLLBACK_CHANGED'
   foreach($name in @('runtime-registration-intent.json','print-registration-intent.json','maintenance-registration-intent.json')){
    $observed.Clear()
    $marker=Join-Path $TxDir $name
    DurableJson $marker @{format='synthetic-activation-boundary'}
    $before=DurableSha $marker
    Need ((Rollback)-eq$false-and$observed.Count-eq0-and(DurableSha $marker)-ceq$before) 'F09_ACTIVATED_PREFIX_DOWNGRADE_REFUSED'
    Remove-Item -LiteralPath $marker -Force
   }
  }
  Need ([IO.File]::ReadAllText($CorePath).Contains('if($stateCommitted-and-not(Has-ActivatedRetainedPrefix))')) 'F09_ACTIVATED_STATE_ROLLBACK_GUARD_MISSING'
  $checks.activated_retained_prefix_generic_downgrade_refused=$true
 }
 [ordered]@{status='PASS_F09_DURABLE_EVIDENCE_NATIVE_ONLY';checks=$checks;core_sha256=(DurableSha $CorePath);wrapper_sha256=(DurableSha $WrapperPath);actual_lifecycle_cut_recovery=$false;production_authorized=$false}|ConvertTo-Json -Depth 6|Set-Content -LiteralPath $ReceiptPath -Encoding UTF8
 Write-Host ('PASS_F09_DURABLE_EVIDENCE_NATIVE_ONLY '+$checks.Count)
}finally{if([IO.Directory]::Exists($lab)){Remove-Item -LiteralPath $lab -Recurse -Force}}
