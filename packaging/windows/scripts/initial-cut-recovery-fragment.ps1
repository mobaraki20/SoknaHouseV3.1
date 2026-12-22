# Consume a protected, freshly validated Host request using the existing
# rollback implementation. Only previously absent initial program trees may
# be removed. The original plan, snapshots and result are never replaced.
function Assert-RequestedTree([string]$root,$expected){
 $actual=DurableTree $root
 if($expected.exists-isnot[bool]-or$actual.exists-ne$expected.exists-or@($actual.rows).Count-ne@($expected.rows).Count){throw 'INITIAL_CUT_TREE_CHANGED'}
 $map=@{}
 foreach($row in @($expected.rows)){
  if($map.ContainsKey([string]$row.path)){throw 'INITIAL_CUT_DUPLICATE_TREE_ROW'}
  $map[[string]$row.path]=$row
 }
 foreach($row in @($actual.rows)){
  $e=$map[[string]$row.path]
  if($null-eq$e-or[string]$e.path-cne[string]$row.path-or[string]$e.kind-cne[string]$row.kind){throw 'INITIAL_CUT_TREE_CHANGED'}
  if($row.kind-eq'file'-and([long]$e.size-ne[long]$row.size-or[string]$e.sha256-cne[string]$row.sha256)){throw 'INITIAL_CUT_TREE_CHANGED'}
 }
}
function Recover-InterruptedInitialInstall {
 $ErrorActionPreference='Stop'
 if(-not([Security.Principal.WindowsPrincipal]::new([Security.Principal.WindowsIdentity]::GetCurrent()).IsInRole([Security.Principal.WindowsBuiltInRole]::Administrator))){throw 'INITIAL_CUT_ADMIN_REQUIRED'}
 $req=Full $RecoveryRequest 'RecoveryRequest';DurablePath $req
 if(-not([IO.Path]::GetDirectoryName($req)).Equals($TxDir,[StringComparison]::OrdinalIgnoreCase)-or[IO.Path]::GetFileName($req)-notmatch'^initial-rollback-request-[a-f0-9]{32}\.json$'-or$RecoveryRequestSha-notmatch'^[a-f0-9]{64}$'-or(DurableSha $req)-cne$RecoveryRequestSha){throw 'INITIAL_CUT_REQUEST_INVALID'}
 $r=[IO.File]::ReadAllText($req)|ConvertFrom-Json
 if([string]$r.format-cne'sokna-windows-initial-cut-request-v1'-or[string]$r.transaction_id-cne$Tx-or[string]$r.correlation_id-cne$Corr-or[string]$r.plan_sha256-cne(DurableSha $PlanFile)-or[string]$r.core_intent_sha256-cne(DurableSha (Join-Path $TxDir 'core-intent.json'))-or[string]$r.wrapper_intent_sha256-cne(DurableSha (Join-Path $TxDir 'wrapper-intent.json'))-or[string]$r.core_sha256-cne(DurableSha $PSCommandPath)-or[string]$plan.mode-cne'install'-or-not$ShellRoot.Equals($InstallRoot,[StringComparison]::OrdinalIgnoreCase)){throw 'INITIAL_CUT_REQUEST_IDENTITY'}
 $core=[IO.File]::ReadAllText((Join-Path $TxDir 'core-intent.json'))|ConvertFrom-Json
 $wrapper=[IO.File]::ReadAllText((Join-Path $TxDir 'wrapper-intent.json'))|ConvertFrom-Json
 if($core.old_state_exists-isnot[bool]-or$core.old_state_exists-or$core.first_recovery_provision-isnot[bool]-or-not$core.first_recovery_provision-or$null-ne$wrapper.legacy_snapshot-or[string]$wrapper.core_sha256-cne[string]$r.core_sha256-or[string]$core.old_state_sha256){throw 'INITIAL_CUT_NOT_FRESH'}
 function Assert-NoInitialCommit {
  foreach($name in @('state-commit-intent.json','legacy-retirement-intent.json','wrapper-core-exited.json','initial-rollback-reconciled.json','install-result.json','rollback\windows-services-state.before.json','rollback\windows-services-state.target.json')){if(Test-Path -LiteralPath (Join-Path $TxDir $name)){throw 'INITIAL_CUT_COMMIT_OR_TERMINAL_EXISTS'}}
  $default=Join-Path ([Environment]::GetFolderPath('CommonApplicationData')) 'SOKNA'
  foreach($base in @($DataRoot,$default)|Select-Object -Unique){
   foreach($rel in @('setup\windows-services-state.json','setup\previous-windows-services-version.txt','setup\maintenance-only-component-receipt-v1.json','setup\pairing-resume-v1','runtime\runtime-config.json','runtime\runtime-token.private','runtime\local-token.private','print-worker\config.json','print-worker\secret.dat','Maintenance','Installer\disaster-v1\current.json')){
    $p=Join-Path $base $rel;DurablePath $p;if(Test-Path -LiteralPath $p){throw 'INITIAL_CUT_DATA_OR_IDENTITY_PRESENT'}
   }
  }
  if((Service-Info 'SoknaPrintAgent6').Installed-or(Service-Info 'SoknaMaintenanceSupervisor').Installed){throw 'INITIAL_CUT_LATER_SERVICE_PRESENT'}
 }
 Assert-NoInitialCommit
 $fixed=[ordered]@{
  'recovery-initial'=@('Maintenance\Recovery','','')
  'runtime'=@('Runtime','SoknaRuntime','Runtime\SoknaRuntimeService.exe')
  'print-agent'=@('PrintAgent','SoknaPrintWorker','PrintAgent\Service\Sokna.PrintAgent.Service.exe')
  'maintenance'=@('Maintenance\App','SoknaMaintenanceSupervisor','Maintenance\App\SoknaMaintenanceSupervisor.exe')
 }
 $ids=@($fixed.Keys);$seen=@{};$index=0
 foreach($item in @($r.snapshots)){
  $id=[string]$item.id
  if($index-ge$ids.Count-or$id-cne$ids[$index]){throw 'INITIAL_CUT_SNAPSHOT_ORDER'}
  $def=$fixed[$id];$root=Join-Path $InstallRoot $def[0];$bak=Join-Path $Backup $id;$snap=Join-Path $Backup ($id+'.snapshot.json')
  if((DurableSha $snap)-cne[string]$item.snapshot_sha256-or(Test-Path -LiteralPath $bak)){throw 'INITIAL_CUT_SNAPSHOT_CHANGED'}
  $s=[IO.File]::ReadAllText($snap)|ConvertFrom-Json
  if([string]$s.format-cne'sokna-windows-component-snapshot-v1'-or[string]$s.transaction_id-cne$Tx-or[string]$s.correlation_id-cne$Corr-or[int]$s.sequence-ne$index-or[string]$s.component_id-cne$id-or-not([string]$s.root).Equals($root,[StringComparison]::OrdinalIgnoreCase)-or-not([string]$s.backup).Equals($bak,[StringComparison]::OrdinalIgnoreCase)-or[string]$s.service-cne$def[1]-or$s.existed-isnot[bool]-or$s.existed-or$s.was_installed-isnot[bool]-or$s.was_installed-or$s.was_running-isnot[bool]-or$s.was_running-or[string]$s.before_tree_sha256-or$null-ne$s.registration-or$null-ne$s.print_fence-or$s.tree.exists-isnot[bool]-or$s.tree.exists-or@($s.tree.rows).Count-ne0){throw 'INITIAL_CUT_SNAPSHOT_NOT_ABSENT'}
  Assert-RequestedTree $root $item.tree
  if($def[1]){
   $svc=Service-Info $def[1]
   if([bool]$svc.Installed-ne[bool]$item.service_installed-or($svc.Installed-and([string]$svc.ImagePath-cne[string]$item.service_image-or-not(Registration-Matches $id ([string]$svc.ImagePath) (Join-Path $InstallRoot $def[2]) $DataRoot)))){throw 'INITIAL_CUT_SCM_CHANGED'}
  }
  $Snapshots[$id]=[pscustomobject]@{Root=$root;Backup=$bak;Existed=$false;BeforeHash='';Service=$def[1];WasInstalled=$false;WasRunning=$false;ServiceImage='';PrintFence=$null}
  $Applied.Add($id);$seen[$id]=$true;$index++
 }
 foreach($id in $ids){if(-not$seen.ContainsKey($id)){
  $def=$fixed[$id];$root=Join-Path $InstallRoot $def[0]
  if((DurableTree $root).exists-or(Test-Path -LiteralPath (Join-Path $Backup ($id+'.snapshot.json')))-or($def[1]-and(Service-Info $def[1]).Installed)){throw 'INITIAL_CUT_UNRECORDED_MUTATION'}
 }}
 $stagePaths=@()
 foreach($item in @($r.stages)){
  $name=[string]$item.intent_name
  if($name-notin@('recovery-initial-intent.json','maintenance-copy-intent.json')){throw 'INITIAL_CUT_STAGE_UNKNOWN'}
  $intent=Join-Path $TxDir $name
  if((DurableSha $intent)-cne[string]$item.intent_sha256){throw 'INITIAL_CUT_STAGE_INTENT_CHANGED'}
  $d=[IO.File]::ReadAllText($intent)|ConvertFrom-Json;$stage=[string]$d.stage
  $parent=Join-Path $InstallRoot 'Maintenance';$prefix=if($name-eq'recovery-initial-intent.json'){'Recovery.__initial.'}else{'App.__incoming.'}
  if([string]$d.transaction_id-cne$Tx-or-not([IO.Path]::GetDirectoryName($stage)).Equals($parent,[StringComparison]::OrdinalIgnoreCase)-or[IO.Path]::GetFileName($stage)-notmatch('^'+[regex]::Escape($prefix)+'[a-f0-9]{32}$')-or$stagePaths-contains$stage){throw 'INITIAL_CUT_STAGE_SCOPE'}
  Assert-RequestedTree $stage $item.tree;$stagePaths+=@($stage)
 }
 $maint=Join-Path $InstallRoot 'Maintenance'
 if((DurableTree $maint).exists){foreach($entry in [IO.Directory]::EnumerateFileSystemEntries($maint)){
  if($entry-notin(@((Join-Path $maint 'App'),(Join-Path $maint 'Recovery'))+$stagePaths)){throw 'INITIAL_CUT_UNKNOWN_MAINTENANCE_ENTRY'}
 }}
 # Complete proof before the first destructive action. Rollback uses its
 # original reverse order and SCM/owned-process checks; no DataRoot removal.
 Assert-NoInitialCommit
 if((DurableSha $req)-cne$RecoveryRequestSha){throw 'INITIAL_CUT_REQUEST_CHANGED'}
 if(-not(Rollback)){throw 'INITIAL_CUT_ROLLBACK_INCOMPLETE'}
 foreach($stage in $stagePaths){DurablePath $stage;if(Test-Path -LiteralPath $stage){Remove-Item -LiteralPath $stage -Recurse -Force -ErrorAction Stop}}
 if(Test-Path -LiteralPath $maint){[IO.Directory]::Delete($maint,$false)}
 foreach($id in $ids){$def=$fixed[$id];if((DurableTree (Join-Path $InstallRoot $def[0])).exists-or($def[1]-and(Service-Info $def[1]).Installed)){throw 'INITIAL_CUT_ROLLBACK_READBACK'}}
 Assert-NoInitialCommit
 DurableJson (Join-Path $TxDir 'initial-rollback-reconciled.json') ([ordered]@{format='sokna-windows-initial-cut-rollback-v1';transaction_id=$Tx;correlation_id=$Corr;plan_sha256=[string]$r.plan_sha256;core_intent_sha256=[string]$r.core_intent_sha256;wrapper_intent_sha256=[string]$r.wrapper_intent_sha256;request_sha256=$RecoveryRequestSha;rollback_complete=$true;original_host_exit_unknown=$true;completed_at_utc=[DateTime]::UtcNow.ToString('o')})
 Write-Output 'INITIAL_CUT_ROLLBACK_VERIFIED'
}
if($RecoveryRequest){Recover-InterruptedInitialInstall;exit 0}
