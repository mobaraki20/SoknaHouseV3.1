# Retained Runtime: atomic replacement while the original SCM registration is fenced.
# Recovery is limited to the first changed component, before registration replacement.
function RuntimeCutMeta([string]$path){
 DurablePath $path
 $f=Get-Item -LiteralPath $path -Force -ErrorAction Stop
 $acl=Get-Acl -LiteralPath $path -ErrorAction Stop
 [ordered]@{sddl=$acl.GetSecurityDescriptorSddlForm([Security.AccessControl.AccessControlSections]'Owner,Group,Access');attributes=[int]$f.Attributes;creation_ticks=$f.CreationTimeUtc.Ticks;write_ticks=$f.LastWriteTimeUtc.Ticks}
}
# File.Replace may set only SE_DACL_AUTO_INHERITED (0x0400) on a leaf.
# Owner/group and the complete ordered binary DACL must still be identical.
function RuntimeCutAclEqual([string]$before,[string]$after){
 if($before-ceq$after){return $true}
 $a=[Security.AccessControl.RawSecurityDescriptor]::new($before);$b=[Security.AccessControl.RawSecurityDescriptor]::new($after)
 if(([int]$a.ControlFlags-bxor[int]$b.ControlFlags)-ne0x0400-or$a.Owner.Value-cne$b.Owner.Value-or$a.Group.Value-cne$b.Group.Value-or$null-eq$a.DiscretionaryAcl-or$null-eq$b.DiscretionaryAcl-or$null-ne$a.SystemAcl-or$null-ne$b.SystemAcl){return $false}
 if($a.DiscretionaryAcl.BinaryLength-ne$b.DiscretionaryAcl.BinaryLength){return $false}
 $aa=New-Object byte[] $a.DiscretionaryAcl.BinaryLength;$bb=New-Object byte[] $b.DiscretionaryAcl.BinaryLength
 $a.DiscretionaryAcl.GetBinaryForm($aa,0);$b.DiscretionaryAcl.GetBinaryForm($bb,0)
 return ([Convert]::ToBase64String($aa)-ceq[Convert]::ToBase64String($bb))
}
function RuntimeCutFileMetaEqual($before,$after){
 return ((RuntimeCutAclEqual ([string]$before.sddl) ([string]$after.sddl))-and[int]$before.attributes-eq[int]$after.attributes-and[long]$before.creation_ticks-eq[long]$after.creation_ticks-and[long]$before.write_ticks-eq[long]$after.write_ticks)
}
function Save-RetainedRuntimeCut($r){
 $s=$Snapshots['runtime']
 if(-not$s.Existed-or-not$s.WasInstalled-or$null-eq$s.Registration-or$Applied.Count-ne1){return}
 $state=Join-Path $Backup 'windows-services-state.before.json'
 if(-not(Test-Path -LiteralPath $state -PathType Leaf)){return}
 $priorState=[IO.File]::ReadAllText($state)|ConvertFrom-Json
 $wrap=[IO.File]::ReadAllText((Join-Path $TxDir 'wrapper-intent.json'))|ConvertFrom-Json
 if($priorState.paired-isnot[bool]-or-not$priorState.paired-or$null-ne$wrap.legacy_snapshot-or[string]$plan.mode-notin@('install','repair')){return}
 $old=DurableTree $s.Root
 if(-not$old.exists-or@($old.rows).Count-ne1-or$old.rows[0].path-cne'SoknaRuntimeService.exe'-or$old.rows[0].kind-cne'file'){return}
 $file=Join-Path $s.Root 'SoknaRuntimeService.exe';$prior=$s.Registration
 if(-not(Registration-Matches 'runtime' ([string]$prior.image_path) $file $DataRoot)){return}
 if($old.rows[0].sha256-cne[string]$r.InstalledHash-or(DurableSha $r.TargetPath)-cne[string]$r.TargetHash){throw 'RETAINED_RUNTIME_HASH_CHANGED'}
 $stage=Join-Path $s.Root ('SoknaRuntimeService.exe.__sokna-'+$Tx)
 if(Test-Path -LiteralPath $stage){throw 'RETAINED_RUNTIME_STAGE_EXISTS'}
 $intent=Join-Path $TxDir 'retained-runtime-cut-intent.json'
 DurableJson $intent ([ordered]@{format='sokna-windows-retained-runtime-cut-v1';transaction_id=$Tx;correlation_id=$Corr;plan_sha256=(DurableSha $PlanFile);snapshot_sha256=(DurableSha (Join-Path $Backup 'runtime.snapshot.json'));old_state_sha256=(DurableSha $state);old_sha256=$old.rows[0].sha256;target_sha256=[string]$r.TargetHash;old_size=$old.rows[0].size;target_size=(Get-Item -LiteralPath $r.TargetPath).Length;file_meta=(RuntimeCutMeta $file);root_meta=(RuntimeCutMeta $s.Root)})
 $s|Add-Member -NotePropertyName RuntimeCut -NotePropertyValue $intent -Force
 # Persist the fence before stopping/copying. The replacement cannot execute on reboot before registration intent.
 Set-Service -Name 'SoknaRuntime' -StartupType Disabled -ErrorAction Stop
 if([int](Get-ItemProperty -LiteralPath 'HKLM:\SYSTEM\CurrentControlSet\Services\SoknaRuntime').Start-ne4){throw 'RETAINED_RUNTIME_FENCE_FAILED'}
}
function RuntimeCutPrefix([string]$path,[string]$source,[string]$actualHash){
 $size=(Get-Item -LiteralPath $path).Length
 if($size-gt(Get-Item -LiteralPath $source).Length){return $false}
 $stream=[IO.File]::OpenRead($source);$hash=[Security.Cryptography.SHA256]::Create()
 try{
  $buf=New-Object byte[] 65536;$left=$size
  while($left-gt0){$n=$stream.Read($buf,0,[int][Math]::Min($left,$buf.Length));if($n-le0){return $false};[void]$hash.TransformBlock($buf,0,$n,$buf,0);$left-=$n}
  [void]$hash.TransformFinalBlock($buf,0,0)
  return (([BitConverter]::ToString($hash.Hash)).Replace('-','').ToLowerInvariant()-ceq$actualHash)
 }finally{$hash.Dispose();$stream.Dispose()}
}
function RuntimeCutReplace([string]$source,[string]$file,[string]$stage,[string]$expected){
 DurablePath $source;DurablePath $file;DurablePath $stage
 if(Test-Path -LiteralPath $stage){throw 'RETAINED_RUNTIME_STAGE_EXISTS'}
 if((DurableSha $source)-cne$expected){throw 'RETAINED_RUNTIME_INPUT_CHANGED'}
 $src=[IO.File]::OpenRead($source)
 try{$dst=[IO.FileStream]::new($stage,[IO.FileMode]::CreateNew,[IO.FileAccess]::Write,[IO.FileShare]::None,65536,[IO.FileOptions]::WriteThrough);try{$src.CopyTo($dst);$dst.Flush($true)}finally{$dst.Dispose()}}finally{$src.Dispose()}
 if((DurableSha $stage)-cne$expected){throw 'RETAINED_RUNTIME_STAGE_HASH'}
 # ReplaceFile preserves the destination ACL and avoids modifying other hardlinks to its former inode.
 [IO.File]::Replace($stage,$file,[System.Management.Automation.Language.NullString]::Value)
 if((DurableSha $file)-cne$expected){throw 'RETAINED_RUNTIME_REPLACEMENT_READBACK'}
}
function Copy-RetainedRuntimeTarget($s,$r){
 $intent=[IO.File]::ReadAllText($s.RuntimeCut)|ConvertFrom-Json
 Assert-RetainedRuntimeBoundary
 $file=Join-Path $s.Root 'SoknaRuntimeService.exe';$stage=$file+'.__sokna-'+$Tx
 $live=Service-Info 'SoknaRuntime';$reg=Get-ItemProperty -LiteralPath 'HKLM:\SYSTEM\CurrentControlSet\Services\SoknaRuntime'
 if(-not$live.Installed-or$live.State-ne'Stopped'-or$live.ImagePath-cne[string]$s.Registration.image_path-or[int]$reg.Start-ne4-or(DurableSha $file)-cne[string]$intent.old_sha256){throw 'RETAINED_RUNTIME_COPY_BOUNDARY'}
 if(((RuntimeCutMeta $file)|ConvertTo-Json -Compress)-cne($intent.file_meta|ConvertTo-Json -Compress)-or((RuntimeCutMeta $s.Root)|ConvertTo-Json -Compress)-cne($intent.root_meta|ConvertTo-Json -Compress)){throw 'RETAINED_RUNTIME_METADATA_CHANGED'}
 Wait-OwnedProcessesExit $s.Root 15 $true
 RuntimeCutReplace $r.TargetPath $file $stage ([string]$intent.target_sha256)
 if(-not(RuntimeCutAclEqual ([string]$intent.file_meta.sddl) ([string](RuntimeCutMeta $file).sddl))){throw 'RETAINED_RUNTIME_REPLACEMENT_ACL'}
 # This must precede any deletion/recreation of the prior registration.
 DurableJson (Join-Path $TxDir 'runtime-registration-intent.json') ([ordered]@{format='sokna-windows-runtime-registration-intent-v1';transaction_id=$Tx;correlation_id=$Corr;replacement_sha256=(DurableSha $file)})
}
function Assert-RetainedRuntimeBoundary {
 foreach($rel in @('runtime-registration-intent.json','state-commit-intent.json','legacy-retirement-intent.json','wrapper-core-exited.json','initial-rollback-reconciled.json','install-result.json','maintenance-copy-intent.json','recovery-initial-intent.json','rollback\windows-services-state.target.json')){if(Test-Path -LiteralPath (Join-Path $TxDir $rel)){throw 'RETAINED_RUNTIME_LATE_BOUNDARY'}}
 if(@(Get-ChildItem -LiteralPath $Backup -Filter '*.snapshot.json' -Force).Count-ne1){throw 'RETAINED_RUNTIME_SNAPSHOT_SCOPE'}
 $state=Join-Path $DataRoot 'setup\windows-services-state.json'
 if((DurableSha $state)-cne(DurableSha (Join-Path $Backup 'windows-services-state.before.json'))){throw 'RETAINED_RUNTIME_STATE_CHANGED'}
}
function Restore-RetainedRuntime($s,$intent){
 $file=Join-Path $s.Root 'SoknaRuntimeService.exe';$old=Join-Path $s.Backup 'SoknaRuntimeService.exe'
 $target=Join-Path $ShellRoot '_payload\runtime\SoknaRuntimeService.exe';$stage=$file+'.__sokna-'+$Tx
 Assert-RetainedRuntimeBoundary
 if((DurableSha $old)-cne[string]$intent.old_sha256-or(DurableSha $target)-cne[string]$intent.target_sha256){throw 'RETAINED_RUNTIME_INPUT_CHANGED'}
 $tree=DurableTree $s.Root
 if(-not$tree.exists-or@($tree.rows|Where-Object{$_.kind-ne'file'-or$_.path-notin@('SoknaRuntimeService.exe',[IO.Path]::GetFileName($stage))}).Count-ne0){throw 'RETAINED_RUNTIME_TREE_CHANGED'}
 $meta=RuntimeCutMeta $file;$rootMeta=RuntimeCutMeta $s.Root
 if(-not(RuntimeCutAclEqual ([string]$intent.file_meta.sddl) ([string]$meta.sddl))-or$rootMeta.sddl-cne[string]$intent.root_meta.sddl-or$rootMeta.attributes-ne[int]$intent.root_meta.attributes){throw 'RETAINED_RUNTIME_ACL_CHANGED'}
 $prior=$s.Registration;$live=Service-Info 'SoknaRuntime';$reg=Get-ItemProperty -LiteralPath 'HKLM:\SYSTEM\CurrentControlSet\Services\SoknaRuntime'
 $current=DurableSha $file;$isOld=$current-ceq[string]$intent.old_sha256
 if(-not$live.Installed-or$live.ImagePath-cne[string]$prior.image_path-or[string]$reg.ObjectName-ine'LocalSystem'-or-not(Registration-Matches 'runtime' $live.ImagePath $file $DataRoot)){throw 'RETAINED_RUNTIME_REGISTRATION_CHANGED'}
 if($isOld){if([int]$reg.Start-notin@([int]$prior.start,3,4)){throw 'RETAINED_RUNTIME_START_CHANGED'}}
 elseif($current-cne[string]$intent.target_sha256-or[int]$reg.Start-ne4-or$live.State-ne'Stopped'){throw 'RETAINED_RUNTIME_WRITER_OR_HASH'}
 if(Test-Path -LiteralPath $stage){
  $h=DurableSha $stage
  if(-not((RuntimeCutPrefix $stage $target $h)-or(RuntimeCutPrefix $stage $old $h))){throw 'RETAINED_RUNTIME_UNKNOWN_STAGE'}
  # Only this transaction's verified staging file can be removed.
  Remove-Item -LiteralPath $stage -Force -ErrorAction Stop
 }
 if(-not$isOld){Wait-OwnedProcessesExit $s.Root 15 $true;RuntimeCutReplace $old $file $stage ([string]$intent.old_sha256)}
 [IO.File]::SetAttributes($file,[IO.FileAttributes][int]$intent.file_meta.attributes)
 [IO.File]::SetCreationTimeUtc($file,[DateTime]::new([long]$intent.file_meta.creation_ticks,[DateTimeKind]::Utc))
 [IO.File]::SetLastWriteTimeUtc($file,[DateTime]::new([long]$intent.file_meta.write_ticks,[DateTimeKind]::Utc))
 [IO.Directory]::SetCreationTimeUtc($s.Root,[DateTime]::new([long]$intent.root_meta.creation_ticks,[DateTimeKind]::Utc))
 [IO.Directory]::SetLastWriteTimeUtc($s.Root,[DateTime]::new([long]$intent.root_meta.write_ticks,[DateTimeKind]::Utc))
 if((DurableSha $file)-cne[string]$intent.old_sha256-or-not(RuntimeCutFileMetaEqual $intent.file_meta (RuntimeCutMeta $file))-or((RuntimeCutMeta $s.Root)|ConvertTo-Json -Compress)-cne($intent.root_meta|ConvertTo-Json -Compress)){throw 'RETAINED_RUNTIME_FILE_READBACK'}
 Restore-OwnedStartup $s
 Assert-RetainedRuntimeBoundary
}

function Recover-InterruptedRetainedRuntime {
 $ErrorActionPreference='Stop'
 if(-not([Security.Principal.WindowsPrincipal]::new([Security.Principal.WindowsIdentity]::GetCurrent()).IsInRole([Security.Principal.WindowsBuiltInRole]::Administrator))){throw 'RETAINED_RUNTIME_ADMIN_REQUIRED'}
 $req=Full $RecoveryRequest 'RecoveryRequest';DurablePath $req
 if(-not([IO.Path]::GetDirectoryName($req)).Equals($TxDir,[StringComparison]::OrdinalIgnoreCase)-or[IO.Path]::GetFileName($req)-notmatch'^initial-rollback-request-[a-f0-9]{32}\.json$'-or$RecoveryRequestSha-notmatch'^[a-f0-9]{64}$'-or(DurableSha $req)-cne$RecoveryRequestSha){throw 'RETAINED_RUNTIME_REQUEST_INVALID'}
 $r=[IO.File]::ReadAllText($req)|ConvertFrom-Json
 if([string]$r.format-cne'sokna-windows-initial-cut-request-v1'-or$r.retained_runtime-isnot[bool]-or-not$r.retained_runtime-or[string]$r.transaction_id-cne$Tx-or[string]$r.correlation_id-cne$Corr-or[string]$r.plan_sha256-cne(DurableSha $PlanFile)-or[string]$r.core_intent_sha256-cne(DurableSha (Join-Path $TxDir 'core-intent.json'))-or[string]$r.wrapper_intent_sha256-cne(DurableSha (Join-Path $TxDir 'wrapper-intent.json'))-or[string]$r.core_sha256-cne(DurableSha $PSCommandPath)-or[string]$plan.mode-notin@('install','repair')-or-not$ShellRoot.Equals($InstallRoot,[StringComparison]::OrdinalIgnoreCase)){throw 'RETAINED_RUNTIME_REQUEST_IDENTITY'}
 $core=[IO.File]::ReadAllText((Join-Path $TxDir 'core-intent.json'))|ConvertFrom-Json
 $wrap=[IO.File]::ReadAllText((Join-Path $TxDir 'wrapper-intent.json'))|ConvertFrom-Json
 $prior=Join-Path $Backup 'windows-services-state.before.json'
 $state=[IO.File]::ReadAllText($prior)|ConvertFrom-Json
 if($core.old_state_exists-isnot[bool]-or-not$core.old_state_exists-or$core.first_recovery_provision-isnot[bool]-or$core.first_recovery_provision-or$state.paired-isnot[bool]-or-not$state.paired-or$null-ne$wrap.legacy_snapshot-or[string]$wrap.core_sha256-cne[string]$r.core_sha256-or[string]$core.old_state_sha256-cne(DurableSha $prior)){throw 'RETAINED_RUNTIME_PRIOR_STATE'}
 Assert-RetainedRuntimeBoundary
 $intentPath=Join-Path $TxDir 'retained-runtime-cut-intent.json'
 $snap=Join-Path $Backup 'runtime.snapshot.json';$root=Join-Path $InstallRoot 'Runtime';$bak=Join-Path $Backup 'runtime'
 if(@($r.snapshots).Count-ne1-or@($r.stages).Count-ne1-or$r.snapshots[0].id-cne'runtime'-or$r.stages[0].intent_name-cne'retained-runtime-cut-intent.json'-or(DurableSha $snap)-cne[string]$r.snapshots[0].snapshot_sha256-or(DurableSha $intentPath)-cne[string]$r.stages[0].intent_sha256){throw 'RETAINED_RUNTIME_REQUEST_EVIDENCE'}
 $s=[IO.File]::ReadAllText($snap)|ConvertFrom-Json;$intent=[IO.File]::ReadAllText($intentPath)|ConvertFrom-Json
 if([string]$intent.format-cne'sokna-windows-retained-runtime-cut-v1'-or[string]$intent.transaction_id-cne$Tx-or[string]$intent.correlation_id-cne$Corr-or[string]$intent.plan_sha256-cne[string]$r.plan_sha256-or[string]$intent.snapshot_sha256-cne(DurableSha $snap)-or[string]$intent.old_state_sha256-cne(DurableSha $prior)){throw 'RETAINED_RUNTIME_INTENT_IDENTITY'}
 if([string]$s.format-cne'sokna-windows-component-snapshot-v1'-or[string]$s.transaction_id-cne$Tx-or[string]$s.correlation_id-cne$Corr-or[int]$s.sequence-ne0-or[string]$s.component_id-cne'runtime'-or-not([string]$s.root).Equals($root,[StringComparison]::OrdinalIgnoreCase)-or-not([string]$s.backup).Equals($bak,[StringComparison]::OrdinalIgnoreCase)-or[string]$s.service-cne'SoknaRuntime'-or$s.existed-isnot[bool]-or-not$s.existed-or$s.was_installed-isnot[bool]-or-not$s.was_installed-or$s.was_running-isnot[bool]-or$null-eq$s.registration-or$null-ne$s.print_fence){throw 'RETAINED_RUNTIME_SNAPSHOT_IDENTITY'}
 $old=DurableTree $bak
 if(-not$old.exists-or@($old.rows).Count-ne1-or$old.rows[0].path-cne'SoknaRuntimeService.exe'-or$old.rows[0].kind-cne'file'-or$old.rows[0].sha256-cne[string]$intent.old_sha256-or$old.rows[0].size-ne[long]$intent.old_size-or(Owned-TreeHash $bak)-cne[string]$s.before_tree_sha256){throw 'RETAINED_RUNTIME_BACKUP_CHANGED'}
 $Snapshots['runtime']=[pscustomobject]@{Root=$root;Backup=$bak;Existed=$true;BeforeHash=[string]$s.before_tree_sha256;Service='SoknaRuntime';WasInstalled=$true;WasRunning=[bool]$s.was_running;ServiceImage=[string]$s.registration.image_path;PrintFence=$null;Registration=$s.registration;RuntimeCut=$intentPath}
 $Applied.Add('runtime')
 if((DurableSha $req)-cne$RecoveryRequestSha){throw 'RETAINED_RUNTIME_REQUEST_CHANGED'}
 if(-not(Rollback)){throw 'RETAINED_RUNTIME_ROLLBACK_INCOMPLETE'}
 Assert-RetainedRuntimeBoundary
 DurableJson (Join-Path $TxDir 'initial-rollback-reconciled.json') ([ordered]@{format='sokna-windows-initial-cut-rollback-v1';transaction_id=$Tx;correlation_id=$Corr;plan_sha256=[string]$r.plan_sha256;core_intent_sha256=[string]$r.core_intent_sha256;wrapper_intent_sha256=[string]$r.wrapper_intent_sha256;request_sha256=$RecoveryRequestSha;retained_runtime=$true;rollback_complete=$true;original_host_exit_unknown=$true;completed_at_utc=[DateTime]::UtcNow.ToString('o')})
 Write-Output 'INITIAL_CUT_ROLLBACK_VERIFIED'
}
