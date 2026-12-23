# Retained first-component Print replacement uses the existing atomic leaf
# copy, rollback journal and Print SCM fence. No data directory is changed.
function PrintCutPath([string]$root,[string]$rel){
 if(!$rel-or$rel-notmatch'^[A-Za-z0-9._/-]+$'-or@($rel.Split('/')|Where-Object{$_-in@('','.','..')}).Count){throw 'RETAINED_PRINT_PATH'}
 $p=Join-Path $root ($rel.Replace('/','\'));DurablePath $p;return $p
}
function PrintCutMap($tree){
 if(-not$tree.exists-or@($tree.rows).Count-gt512){throw 'RETAINED_PRINT_TREE_INVALID'}
 $map=@{}
 foreach($row in @($tree.rows)){
  $rel=[string]$row.path
  if(!$rel-or$rel-notmatch'^[A-Za-z0-9._/-]+$'-or@($rel.Split('/')|Where-Object{$_-in@('','.','..')}).Count-or$map.ContainsKey($rel)-or$row.kind-notin@('file','directory')){throw 'RETAINED_PRINT_TREE_ROW'}
  if($row.kind-eq'file'-and([string]$row.sha256-notmatch'^[a-f0-9]{64}$'-or[long]$row.size-lt0)){throw 'RETAINED_PRINT_TREE_HASH'}
  $map[$rel]=$row
 }
 return $map
}
function Assert-RetainedPrintBoundary {
 Assert-RetainedRuntimeBoundary
 foreach($name in @('print-registration-intent.json','retained-runtime-cut-intent.json')){if(Test-Path -LiteralPath (Join-Path $TxDir $name)){throw 'RETAINED_PRINT_LATE_BOUNDARY'}}
}
function Save-RetainedPrintCut($r){
 $s=$Snapshots['print-agent'];if(-not$s.Existed-or-not$s.WasInstalled-or$null-eq$s.Registration-or$null-eq$s.PrintFence-or$Applied.Count-ne1){return}
 $state=Join-Path $Backup 'windows-services-state.before.json';if(-not(Test-Path -LiteralPath $state -PathType Leaf)){return}
 $prior=[IO.File]::ReadAllText($state)|ConvertFrom-Json;$wrap=[IO.File]::ReadAllText((Join-Path $TxDir 'wrapper-intent.json'))|ConvertFrom-Json
 if($prior.paired-isnot[bool]-or-not$prior.paired-or$null-ne$wrap.legacy_snapshot-or[string]$plan.mode-notin@('install','repair')){return}
 if(-not(Registration-Matches 'print-agent' ([string]$s.Registration.image_path) (Join-Path $s.Root 'Service\Sokna.PrintAgent.Service.exe') $DataRoot)){return}
 $source=Join-Path $ShellRoot '_payload\print-worker';$old=DurableTree $s.Root;$target=DurableTree $source
 $om=PrintCutMap $old;$tm=PrintCutMap $target
 $primary='Service/Sokna.PrintAgent.Service.exe'
 if(!$om.ContainsKey($primary)-or!$tm.ContainsKey($primary)-or$om[$primary].sha256-cne[string]$r.InstalledHash-or$tm[$primary].sha256-cne[string]$r.TargetHash){throw 'RETAINED_PRINT_PRIMARY_HASH'}
 $suffix='.__sokna-'+$Tx;$probe='.sokna-write-probe-'+$Tx
 foreach($rel in @($om.Keys)+@($tm.Keys)){
  if($rel.EndsWith($suffix,[StringComparison]::OrdinalIgnoreCase)-or$rel-ieq$probe-or($om.ContainsKey($rel)-and$tm.ContainsKey($rel)-and$om[$rel].kind-ne$tm[$rel].kind)){throw 'RETAINED_PRINT_PATH_CONFLICT'}
 }
 $meta=@([ordered]@{path='';kind='directory';meta=(RuntimeCutMeta $s.Root)})
 foreach($row in @($old.rows)){$meta+=@([ordered]@{path=$row.path;kind=$row.kind;meta=(RuntimeCutMeta (PrintCutPath $s.Root $row.path))})}
 $intent=Join-Path $TxDir 'retained-print-cut-intent.json'
 DurableJson $intent ([ordered]@{format='sokna-windows-retained-print-cut-v1';transaction_id=$Tx;correlation_id=$Corr;plan_sha256=(DurableSha $PlanFile);snapshot_sha256=(DurableSha (Join-Path $Backup 'print-agent.snapshot.json'));old_state_sha256=(DurableSha $state);old_tree=$old;target_tree=$target;metadata=$meta})
 $s|Add-Member -NotePropertyName PrintCut -NotePropertyValue $intent -Force
}
function Read-RetainedPrintTree($s,$intent){
 Assert-RetainedPrintBoundary
 $source=Join-Path $ShellRoot '_payload\print-worker';$old=$intent.old_tree;$target=$intent.target_tree
 if(((DurableTree $s.Backup)|ConvertTo-Json -Compress -Depth 8)-cne($old|ConvertTo-Json -Compress -Depth 8)-or((DurableTree $source)|ConvertTo-Json -Compress -Depth 8)-cne($target|ConvertTo-Json -Compress -Depth 8)-or(Owned-TreeHash $s.Backup)-cne$s.BeforeHash){throw 'RETAINED_PRINT_INPUT_CHANGED'}
 $om=PrintCutMap $old;$tm=PrintCutMap $target;$live=DurableTree $s.Root;$lm=PrintCutMap $live
 $meta=@{};foreach($x in @($intent.metadata)){if($meta.ContainsKey([string]$x.path)){throw 'RETAINED_PRINT_META_DUPLICATE'};$meta[[string]$x.path]=$x}
 if($meta.Count-ne($om.Count+1)-or!$meta.ContainsKey('')){throw 'RETAINED_PRINT_META_SCOPE'}
 $changed=$false;$stages=@();$added=@();$suffix='.__sokna-'+$Tx;$probe='.sokna-write-probe-'+$Tx
 foreach($rel in @('')+@($om.Keys)){
  if(!$meta.ContainsKey($rel)-or($rel-and(!$lm.ContainsKey($rel)-or$lm[$rel].kind-ne$om[$rel].kind))){throw 'RETAINED_PRINT_ORIGINAL_PATH_MISSING'}
  $p=if($rel){PrintCutPath $s.Root $rel}else{$s.Root};$m=$meta[$rel];$before=$m.meta;$now=RuntimeCutMeta $p
  if($m.kind-ne$(if($rel){$om[$rel].kind}else{'directory'})){throw 'RETAINED_PRINT_META_KIND'}
  if($m.kind-eq'directory'){if($now.sddl-cne[string]$before.sddl-or$now.attributes-ne[int]$before.attributes){throw 'RETAINED_PRINT_DIRECTORY_ACL'};if(($now|ConvertTo-Json -Compress)-cne($before|ConvertTo-Json -Compress)){$changed=$true}}
  else{if(-not(RuntimeCutAclEqual ([string]$before.sddl) ([string]$now.sddl))){throw 'RETAINED_PRINT_LEAF_ACL'};if(-not(RuntimeCutFileMetaEqual $before $now)){$changed=$true}}
 }
 foreach($rel in @($lm.Keys)){
  $row=$lm[$rel];$p=PrintCutPath $s.Root $rel
  if($rel-ceq$probe){if($row.kind-ne'file'-or$row.size-gt5){throw 'RETAINED_PRINT_PROBE'};$bytes=[IO.File]::ReadAllBytes($p);$expected=[Text.Encoding]::UTF8.GetBytes('probe');for($i=0;$i-lt$bytes.Length;$i++){if($bytes[$i]-ne$expected[$i]){throw 'RETAINED_PRINT_PROBE'}};$stages+=@($rel);$changed=$true;continue}
  if($rel.EndsWith($suffix,[StringComparison]::OrdinalIgnoreCase)){
   $name=$rel.Substring(0,$rel.Length-$suffix.Length);$ok=$false
   if($row.kind-ne'file'){throw 'RETAINED_PRINT_STAGE_KIND'}
   if($om.ContainsKey($name)-and$om[$name].kind-eq'file'){$ok=RuntimeCutPrefix $p (PrintCutPath $s.Backup $name) $row.sha256}
   if(-not$ok-and$tm.ContainsKey($name)-and$tm[$name].kind-eq'file'){$ok=RuntimeCutPrefix $p (PrintCutPath $source $name) $row.sha256}
   if(-not$ok){throw 'RETAINED_PRINT_UNKNOWN_STAGE'};$stages+=@($rel);$changed=$true;continue
  }
  $isOld=$om.ContainsKey($rel)-and$om[$rel].kind-eq$row.kind-and($row.kind-eq'directory'-or($om[$rel].size-eq$row.size-and$om[$rel].sha256-ceq$row.sha256))
  $isTarget=$tm.ContainsKey($rel)-and$tm[$rel].kind-eq$row.kind-and($row.kind-eq'directory'-or($tm[$rel].size-eq$row.size-and$tm[$rel].sha256-ceq$row.sha256))
  if(-not$isOld-and-not$isTarget){throw 'RETAINED_PRINT_UNKNOWN_TREE'}
  if(-not$isOld){$changed=$true};if(!$om.ContainsKey($rel)){$added+=@($rel)}
 }
 return [pscustomobject]@{Changed=$changed;Stages=$stages;Added=$added;Old=$om;Live=$lm;Meta=$meta}
}
function Restore-RetainedPrint($s,$intent){
 $proof=Read-RetainedPrintTree $s $intent;$prior=$s.Registration;$name='SoknaPrintWorker';$live=Service-Info $name
 $reg=Get-ItemProperty -LiteralPath ('HKLM:\SYSTEM\CurrentControlSet\Services\'+$name)
 if(-not$live.Installed-or$live.ImagePath-cne[string]$prior.image_path-or[string]$reg.ObjectName-ine'LocalSystem'-or-not(Registration-Matches 'print-agent' $live.ImagePath (Join-Path $s.Root 'Service\Sokna.PrintAgent.Service.exe') $DataRoot)){throw 'RETAINED_PRINT_REGISTRATION_CHANGED'}
 if($proof.Changed){
  if([int]$reg.Start-ne4-or$live.State-ne'Stopped'){throw 'RETAINED_PRINT_NOT_FENCED'}
  Wait-OwnedProcessesExit $s.Root 15 $true
  foreach($rel in $proof.Stages){[IO.File]::Delete((PrintCutPath $s.Root $rel))}
  foreach($rel in @($proof.Old.Keys|Sort-Object)){
   $row=$proof.Old[$rel];if($row.kind-eq'file'-and$proof.Live[$rel].sha256-cne$row.sha256){$p=PrintCutPath $s.Root $rel;RuntimeCutReplace (PrintCutPath $s.Backup $rel) $p ($p+'.__sokna-'+$Tx) $row.sha256}
  }
  foreach($rel in @($proof.Added|Sort-Object {$_.Length} -Descending)){$p=PrintCutPath $s.Root $rel;if($proof.Live[$rel].kind-eq'directory'){[IO.Directory]::Delete($p,$false)}else{[IO.File]::Delete($p)}}
  foreach($rel in @($proof.Meta.Keys|Sort-Object {$_.Length} -Descending)){
   $p=if($rel){PrintCutPath $s.Root $rel}else{$s.Root};$entry=$proof.Meta[$rel];$m=$entry.meta
   if($entry.kind-eq'directory'){[IO.Directory]::SetCreationTimeUtc($p,[DateTime]::new([long]$m.creation_ticks,[DateTimeKind]::Utc));[IO.Directory]::SetLastWriteTimeUtc($p,[DateTime]::new([long]$m.write_ticks,[DateTimeKind]::Utc));if(((RuntimeCutMeta $p)|ConvertTo-Json -Compress)-cne($m|ConvertTo-Json -Compress)){throw 'RETAINED_PRINT_DIRECTORY_READBACK'}}
   else{[IO.File]::SetAttributes($p,[IO.FileAttributes][int]$m.attributes);[IO.File]::SetCreationTimeUtc($p,[DateTime]::new([long]$m.creation_ticks,[DateTimeKind]::Utc));[IO.File]::SetLastWriteTimeUtc($p,[DateTime]::new([long]$m.write_ticks,[DateTimeKind]::Utc));if(-not(RuntimeCutFileMetaEqual $m (RuntimeCutMeta $p))){throw 'RETAINED_PRINT_FILE_READBACK'}}
  }
 }elseif([int]$reg.Start-notin@([int]$prior.start,3,4)){throw 'RETAINED_PRINT_START_CHANGED'}
 if(((DurableTree $s.Root)|ConvertTo-Json -Compress -Depth 8)-cne($intent.old_tree|ConvertTo-Json -Compress -Depth 8)){throw 'RETAINED_PRINT_TREE_READBACK'}
 Restore-PrintStartup $s;Assert-RetainedPrintBoundary
}
function Activate-RetainedPrint($s){
 $intent=[IO.File]::ReadAllText($s.PrintCut)|ConvertFrom-Json;$proof=Read-RetainedPrintTree $s $intent
 if($proof.Stages.Count){throw 'RETAINED_PRINT_STAGING_RETAINED'}
 foreach($row in @($intent.target_tree.rows)){if(!$proof.Live.ContainsKey([string]$row.path)-or$proof.Live[[string]$row.path].kind-ne$row.kind-or($row.kind-eq'file'-and$proof.Live[[string]$row.path].sha256-cne$row.sha256)){throw 'RETAINED_PRINT_TARGET_READBACK'}}
 $live=Service-Info 'SoknaPrintWorker';$reg=Get-ItemProperty -LiteralPath 'HKLM:\SYSTEM\CurrentControlSet\Services\SoknaPrintWorker'
 if(-not$live.Installed-or$live.State-ne'Stopped'-or$live.ImagePath-cne[string]$s.Registration.image_path-or[int]$reg.Start-ne4-or[string]$reg.ObjectName-ine'LocalSystem'){throw 'RETAINED_PRINT_ACTIVATION_BOUNDARY'}
 # The old registration is still valid. Persist the boundary BEFORE enabling
 # it, rather than deleting/recreating it with potential loss of settings.
 DurableJson (Join-Path $TxDir 'print-registration-intent.json') ([ordered]@{format='sokna-windows-print-activation-intent-v1';transaction_id=$Tx;correlation_id=$Corr;target_tree_sha256=(Owned-TreeHash $s.Root)})
 Set-Service -Name 'SoknaPrintWorker' -StartupType Automatic -ErrorAction Stop
 Set-ItemProperty -LiteralPath 'HKLM:\SYSTEM\CurrentControlSet\Services\SoknaPrintWorker' -Name DelayedAutoStart -Type DWord -Value 1 -ErrorAction Stop
 Event 'print_registration_preserved' 'completed' @{registration_preserved=$true}
}
function Recover-RetainedPrintFromRequest($r,$core,$wrap,$prior){
 Assert-RetainedPrintBoundary
 $snap=Join-Path $Backup 'print-agent.snapshot.json';$intentPath=Join-Path $TxDir 'retained-print-cut-intent.json';$root=Join-Path $InstallRoot 'PrintAgent';$bak=Join-Path $Backup 'print-agent'
 if(@($r.snapshots).Count-ne1-or@($r.stages).Count-ne1-or$r.snapshots[0].id-cne'print-agent'-or$r.stages[0].intent_name-cne'retained-print-cut-intent.json'-or(DurableSha $snap)-cne[string]$r.snapshots[0].snapshot_sha256-or(DurableSha $intentPath)-cne[string]$r.stages[0].intent_sha256){throw 'RETAINED_PRINT_REQUEST_EVIDENCE'}
 $s=[IO.File]::ReadAllText($snap)|ConvertFrom-Json;$intent=[IO.File]::ReadAllText($intentPath)|ConvertFrom-Json
 if($intent.format-cne'sokna-windows-retained-print-cut-v1'-or$intent.transaction_id-cne$Tx-or$intent.correlation_id-cne$Corr-or$intent.plan_sha256-cne$r.plan_sha256-or$intent.snapshot_sha256-cne(DurableSha $snap)-or$intent.old_state_sha256-cne(DurableSha $prior)){throw 'RETAINED_PRINT_INTENT_IDENTITY'}
 if($s.format-cne'sokna-windows-component-snapshot-v1'-or$s.transaction_id-cne$Tx-or$s.correlation_id-cne$Corr-or[int]$s.sequence-ne0-or$s.component_id-cne'print-agent'-or-not([string]$s.root).Equals($root,[StringComparison]::OrdinalIgnoreCase)-or-not([string]$s.backup).Equals($bak,[StringComparison]::OrdinalIgnoreCase)-or$s.service-cne'SoknaPrintWorker'-or$s.existed-isnot[bool]-or-not$s.existed-or$s.was_installed-isnot[bool]-or-not$s.was_installed-or$s.was_running-isnot[bool]-or$null-eq$s.registration-or$null-eq$s.print_fence){throw 'RETAINED_PRINT_SNAPSHOT_IDENTITY'}
 if($s.registration.image_path-cne$s.print_fence.ImagePath-or[int]$s.registration.start-ne[int]$s.print_fence.Start-or$s.registration.delayed-ne$s.print_fence.Delayed-or$s.registration.account-ine'LocalSystem'-or($s.tree|ConvertTo-Json -Compress -Depth 8)-cne($intent.old_tree|ConvertTo-Json -Compress -Depth 8)){throw 'RETAINED_PRINT_SNAPSHOT_BINDING'}
 $rows=@($plan.components|Where-Object component_id -eq 'print-agent');$rt=@($plan.components|Where-Object component_id -eq 'runtime')
 if($rows.Count-ne1-or$rows[0].action-notin@('UPDATE','REPAIR')-or$rt.Count-ne1-or$rt[0].action-cne'KEEP'){throw 'RETAINED_PRINT_PLAN_SCOPE'}
 $old=PrintCutMap $intent.old_tree;$target=PrintCutMap $intent.target_tree;$primary='Service/Sokna.PrintAgent.Service.exe'
 if(!$old.ContainsKey($primary)-or!$target.ContainsKey($primary)-or$old[$primary].sha256-cne$rows[0].installed_sha256-or$target[$primary].sha256-cne$rows[0].target_sha256){throw 'RETAINED_PRINT_PLAN_HASH'}
 $Snapshots['print-agent']=[pscustomobject]@{Root=$root;Backup=$bak;Existed=$true;BeforeHash=[string]$s.before_tree_sha256;Service='SoknaPrintWorker';WasInstalled=$true;WasRunning=[bool]$s.was_running;ServiceImage=[string]$s.registration.image_path;PrintFence=$s.print_fence;Registration=$s.registration;PrintCut=$intentPath}
 $Applied.Add('print-agent')
 if((DurableSha $RecoveryRequest)-cne$RecoveryRequestSha){throw 'RETAINED_PRINT_REQUEST_CHANGED'}
 if(-not(Rollback)){throw 'RETAINED_PRINT_ROLLBACK_INCOMPLETE'}
 Assert-RetainedPrintBoundary
 DurableJson (Join-Path $TxDir 'initial-rollback-reconciled.json') ([ordered]@{format='sokna-windows-initial-cut-rollback-v1';transaction_id=$Tx;correlation_id=$Corr;plan_sha256=[string]$r.plan_sha256;core_intent_sha256=[string]$r.core_intent_sha256;wrapper_intent_sha256=[string]$r.wrapper_intent_sha256;request_sha256=$RecoveryRequestSha;retained_runtime=$false;retained_print=$true;rollback_complete=$true;original_host_exit_unknown=$true;completed_at_utc=[DateTime]::UtcNow.ToString('o')})
 Write-Output 'INITIAL_CUT_ROLLBACK_VERIFIED'
}
