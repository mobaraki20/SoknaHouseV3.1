param([Parameter(Mandatory=$true)][string]$Installer,[Parameter(Mandatory=$true)][string]$NextInstaller,[Parameter(Mandatory=$true)][string]$NextPairDir,[Parameter(Mandatory=$true)][string]$BuildRoot,[Parameter(Mandatory=$true)][string]$Output,[Parameter(Mandatory=$true)][string]$PriorInstaller,[Parameter(Mandatory=$true)][string]$FixedPairDir,[Parameter(Mandatory=$true)][string]$Prior0329Installer,[Parameter(Mandatory=$true)][string]$NewPairDir)
$ErrorActionPreference='Stop';Set-StrictMode -Version Latest
$origin=$env:SOKNA_QA_ORIGIN
if($origin-notin@('0.3.29','0.3.30')){throw 'QA_ORIGIN_REQUIRED'}
if($env:GITHUB_ACTIONS-ne'true' -or $env:RUNNER_OS-ne'Windows'){throw 'DISPOSABLE_GITHUB_WINDOWS_ONLY'}
if(Get-Service -Name 'SoknaMaintenanceSupervisor' -ErrorAction SilentlyContinue){throw 'REFUSE_EXISTING_SERVICE'}
$data=Join-Path ([Environment]::GetFolderPath('CommonApplicationData')) 'SOKNA'
if(Test-Path (Join-Path $data 'Maintenance/installed-release-identity.json')){throw 'REFUSE_EXISTING_INSTALLED_IDENTITY'}
function Hash([string]$p){(Get-FileHash -LiteralPath $p -Algorithm SHA256).Hash.ToLowerInvariant()}
function Need([bool]$ok,[string]$label){if(-not$ok){throw ('REAL_0330_SERVICE_QA_'+$label)};Write-Host ('PASS '+$label)}
function Json([string]$p,[object]$o){New-Item -ItemType Directory -Path (Split-Path -Parent $p) -Force|Out-Null;$o|ConvertTo-Json -Depth 20|Set-Content -LiteralPath $p -Encoding UTF8}
function Install(){ $p=Start-Process -FilePath $Installer -ArgumentList @('/VERYSILENT','/SUPPRESSMSGBOXES','/NORESTART','/SP-') -Wait -PassThru;if($null-eq$p){throw 'INSTALL_PROCESS_FAILED'};return $p.ExitCode}
Need ((Install)-ne0) 'UNKNOWN_HOST_REJECTED'
$pNext=Start-Process $NextInstaller -ArgumentList @('/VERYSILENT','/SUPPRESSMSGBOXES','/NORESTART','/SP-') -Wait -PassThru
Need ($pNext.ExitCode-ne0) '0331_UNKNOWN_HOST_REJECTED'
Need (-not(Get-Service -Name 'SoknaMaintenanceSupervisor' -ErrorAction SilentlyContinue) -and -not(Test-Path (Join-Path $data 'Maintenance/installed-release-identity.json'))) 'UNKNOWN_HOST_NO_SERVICE_OR_IDENTITY_MUTATION'
$dir=Join-Path $env:RUNNER_TEMP 'sokna-0330-native-service'
$layout=if($env:SOKNA_QA_LAYOUT-eq'extended'){'SOKNA '+[char]0x0633+[char]0x06A9+[char]0x0646+[char]0x0627+' Windows Services'}else{'SOKNA Windows Services'}
$install=Join-Path $dir $layout
$names=@('Maintenance/App/SoknaMaintenanceSupervisor.exe','Maintenance/App/SoknaMaintenanceUpdateEngine.exe','Maintenance/Recovery/SoknaMaintenanceRecoveryConsole.exe')
$old=@('old-0/SoknaMaintenanceSupervisor.exe','old-1/SoknaMaintenanceUpdateEngine.exe','recovery/SoknaMaintenanceRecoveryConsole.exe')
$before=@('v25-0/SoknaMaintenanceSupervisor.exe','v25-1/SoknaMaintenanceUpdateEngine.exe')
foreach($i in 0..2){
 $dest=Join-Path $install $names[$i];New-Item -ItemType Directory -Force (Split-Path -Parent $dest)|Out-Null
 Copy-Item -LiteralPath (Join-Path $BuildRoot $old[$i]) -Destination $dest -Force
}
$recoveryHash=Hash (Join-Path $install $names[2])
$binaryHashes=@((Hash (Join-Path $install $names[0])),(Hash (Join-Path $install $names[1])))
Need ($binaryHashes[0]-eq'88ba73a97e273a4f818f0200bcc32f7b8cc9df4522b554cca6b88e32e0832aae' -and
      $binaryHashes[1]-eq'd9f8295976a1a549191797303f6a6046877a96d3f1e23fe022bf3ebcfce61199') 'PUBLISHED_BASELINE_SHA'
$identity=Join-Path $data 'Maintenance/installed-release-identity.json'
Json $identity @{
 maintenance_supervisor_version='0.3.26';update_engine_version='0.3.26'
 local=@{release_id='qa-r112';version='synthetic-R112';managed_tree_sha256=('a'*64)}
 public=@{release_id='qa-r149';version='synthetic-R149';managed_tree_sha256=('b'*64)}
}
$localSentinel=Join-Path $data 'SOKNA-R125-KEEP-LOCAL-SENTINEL'
Json $localSentinel @{local='PRESERVE';public='PRESERVE';business_data_never_tested=$true}
$localHash=Hash $localSentinel
$markerRoot=Join-Path $data 'setup/maintenance-independent-pair-v1'
$id='abcdef0123456789abcdef0123456789'
$tx=Join-Path $markerRoot ('tx-'+$id)
$archive=Join-Path $tx 'before'
New-Item -ItemType Directory -Force $archive|Out-Null
Json (Join-Path $markerRoot 'active.json') @{
 format='sokna-maintenance-independent-transaction-v1';id=$id;phase='COMMITTED'
 baseline='0.3.25';target='0.3.26';database_mutated=$false;local_mutated=$false;public_mutated=$false;print_mutated=$false
}
$approved=@();$original=@()
for($i=0;$i-lt2;$i++){
 $dest=Join-Path $archive ([IO.Path]::GetFileName($names[$i]))
 Copy-Item (Join-Path $BuildRoot $before[$i]) $dest
 $approved+=@{path=$names[$i];bytes=(Get-Item (Join-Path $install $names[$i])).Length;sha256=$binaryHashes[$i]}
 $original+=@{name=$names[$i];sha256=(Hash $dest)}
}
$preimage=Join-Path $archive 'installed-release-identity.json'
Json $preimage @{
 maintenance_supervisor_version='0.3.25';update_engine_version='0.3.25'
 local=@{release_id='qa-r112';version='synthetic-R112';managed_tree_sha256=('a'*64)}
 public=@{release_id='qa-r149';version='synthetic-R149';managed_tree_sha256=('b'*64)}
}
Json (Join-Path $tx 'snapshot.json') @{
 format='sokna-maintenance-independent-snapshot-v1';identity_sha256=(Hash $preimage)
 recovery_sha256=$recoveryHash;files=$original
}
$versionInfo=[Diagnostics.FileVersionInfo]::GetVersionInfo((Join-Path $install $names[2]))
$recVer="$($versionInfo.FileMajorPart).$($versionInfo.FileMinorPart).$($versionInfo.FileBuildPart)"
Json (Join-Path $tx 'result.json') @{
 format='sokna-maintenance-independent-result-v1';status='COMMITTED'
 supervisor_version='0.3.26';engine_version='0.3.26';source_version='0.3.25';source_commit='aba774d67e9d3890aa0f69d00f214ae82b395927'
 recovery_console_version=$recVer;recovery_preserved=$true;archive_reconciled=$false
 database_mutated=$false;local_mutated=$false;public_mutated=$false;print_mutated=$false;files=$approved
}
New-Item -ItemType Directory -Force (Join-Path $data 'Maintenance/operations')|Out-Null
$oldMarkerHash=Hash (Join-Path $markerRoot 'active.json')
$oldIdentityHash=Hash $identity
$svc=$null
try {
 $exe=Join-Path $install $names[0]
 $svc=New-Service -Name SoknaMaintenanceSupervisor -BinaryPathName ('"'+$exe+'"') -StartupType Automatic
 Start-Service SoknaMaintenanceSupervisor
 . ./packaging/windows/scripts/maintenance-signed-health-v1.ps1
 Assert-MaintenanceSignedHealth -ExpectedVersion '0.3.26' -Attempts 40
 Need $true 'PINNED_0326_ACTUAL_WINDOWS_SERVICE_SIGNED_HEALTH'

 # The previous release is used only to establish the exact baseline and
 # its authentic committed receipt; previous QA is not repeated.
 Need ((Hash $PriorInstaller)-ceq'cd55273e84cba349cc59fc260a7457f720f3b2752876277ad4f404868e598dd5') 'PINNED_PRIOR_INSTALLER'
 $p=Start-Process $PriorInstaller -ArgumentList @('/VERYSILENT','/SUPPRESSMSGBOXES','/NORESTART','/SP-') -Wait -PassThru
 Need ($p.ExitCode-eq0) 'BASELINE_0327_ESTABLISHED_BY_REAL_INSTALLER'
 Assert-MaintenanceSignedHealth -ExpectedVersion '0.3.27' -Attempts 40
 $previous=Join-Path $data 'setup/maintenance-independent-pair-027-v1'
 $previousMarker=Join-Path $previous 'active.json'
 $previousMarkerSha=Hash $previousMarker
 $prior=Get-Content $previousMarker -Raw|ConvertFrom-Json
 Need ($prior.phase-eq'COMMITTED' -and $prior.target-eq'0.3.27') 'BASELINE_0327_RECEIPT'
 $priorResult=Join-Path $previous ('tx-'+$prior.id+'/result.json')
 $priorResultSha=Hash $priorResult
 # Establish the exact 0.3.29 predecessor by running the original installer once.
 Need ((Hash $Prior0329Installer)-ceq'ff5829ff5246bb5aea1ddd9b4f97fb0a7d897563568e3d1a672f85c1e1ece184') 'PINNED_0329_INSTALLER'
 $p29=Start-Process $Prior0329Installer -ArgumentList @('/VERYSILENT','/SUPPRESSMSGBOXES','/NORESTART','/SP-') -Wait -PassThru
 Need ($p29.ExitCode-eq0) 'BASELINE_0329_ESTABLISHED_BY_REAL_INSTALLER'
 Assert-MaintenanceSignedHealth -ExpectedVersion '0.3.29' -Attempts 40
 $oldPair=Get-Content (Join-Path $FixedPairDir 'BUILD-QA.json') -Raw|ConvertFrom-Json
 $expected29=@{'SoknaMaintenanceSupervisor.exe'='5d19ef53ff8d75cb1af66f75b496ba40dd83dadcd59871b5e95da9eff6281bad';'SoknaMaintenanceUpdateEngine.exe'='2ca47985c0f493299cea68bad89b2b4e5ba8bd30f31d0ca1b926145baa8bd660'}
 Need ($oldPair.version-eq'0.3.29' -and @($oldPair.files).Count-eq2) 'FIXED_0329_RECEIPT'
 foreach($file in $oldPair.files){Need ($expected29[$file.file]-ceq$file.sha256 -and (Hash (Join-Path $install ('Maintenance/App/'+$file.file)))-ceq$file.sha256) 'FROZEN_0329_INSTALLED_SHA'}
 $previous29=Join-Path $data 'setup/maintenance-independent-pair-029-v1'
 $previous29Marker=Join-Path $previous29 'active.json'
 $prior29=Get-Content $previous29Marker -Raw|ConvertFrom-Json
 Need ($prior29.phase-eq'COMMITTED' -and $prior29.baseline-eq'0.3.27' -and $prior29.target-eq'0.3.29') '0329_COMMITTED_RECEIPT'
 $previous29Result=Join-Path $previous29 ('tx-'+$prior29.id+'/result.json')
 $previous29MarkerSha=Hash $previous29Marker
 $previous29ResultSha=Hash $previous29Result
 $beforeId=Hash $identity
 $beforePair=@((Hash (Join-Path $install $names[0])),(Hash (Join-Path $install $names[1])))
 # Exercise actual production error-classification functions, without running
 # installer top-level code or injecting fake production failures.
 $tokens=$null;$errors=$null
 $ast=[System.Management.Automation.Language.Parser]::ParseFile((Resolve-Path './packaging/windows/scripts/invoke-maintenance-independent-0331-r2.ps1').Path,[ref]$tokens,[ref]$errors)
 Need ($errors.Count-eq0) 'R2_PRODUCTION_SCRIPT_PARSE'
 foreach($name in @('IsSharingViolation','GetTransactionFailureCode')){
  $fn=$ast.Find({param($node) $node-is[System.Management.Automation.Language.FunctionDefinitionAst] -and $node.Name-eq$name},$false)
  Need ($null-ne$fn) ('R2_PRODUCTION_FUNCTION_'+$name)
  . ([scriptblock]::Create($fn.Extent.Text))
 }
 $cases=@(
  @{code=32;expected='MAINTENANCE_COMPONENT_SHARING_VIOLATION';retry=$true},
  @{code=33;expected='MAINTENANCE_COMPONENT_SHARING_VIOLATION';retry=$true},
  @{code=5;expected='MAINTENANCE_COMPONENT_ACCESS_DENIED';retry=$false},
  @{code=19;expected='MAINTENANCE_COMPONENT_WRITE_PROTECTED';retry=$false},
  @{code=112;expected='MAINTENANCE_COMPONENT_DISK_FULL';retry=$false},
  @{code=3;expected='MAINTENANCE_COMPONENT_PATH_UNAVAILABLE';retry=$false},
  @{code=206;expected='MAINTENANCE_COMPONENT_PATH_TOO_LONG';retry=$false}
 )
 foreach($case in $cases){
  $ex=[IO.IOException]::new('Synthetic Win32 HRESULT for classifier test',([int](-2147024896+$case.code)))
  Need ((GetTransactionFailureCode $ex)-eq$case.expected -and (IsSharingViolation $ex)-eq$case.retry) ('R2_ERROR_CLASSIFICATION_'+$case.code)
 }
 Need ((GetTransactionFailureCode ([UnauthorizedAccessException]::new()))-eq'MAINTENANCE_COMPONENT_ACCESS_DENIED') 'R2_ACCESS_DENIED_EXCEPTION'
 if($origin-eq'0.3.30'){
 $engineFile=Join-Path $install $names[1]
 $held=[IO.File]::Open($engineFile,[IO.FileMode]::Open,[IO.FileAccess]::Read,[IO.FileShare]::Read)
 try{Need ((Install)-ne0) '0330_LOCKED_ENGINE_REFUSAL'}finally{$held.Dispose()}
 Assert-MaintenanceSignedHealth -ExpectedVersion '0.3.29' -Attempts 40
 Need ((Hash $identity)-eq$beforeId -and (Hash (Join-Path $install $names[0]))-eq$beforePair[0] -and (Hash $engineFile)-eq$beforePair[1]) '0330_ROLLBACK_EXACT'
 # A permanently locked Supervisor must fail before changing either executable.
 $supervisorFile=Join-Path $install $names[0]
 $held=[IO.File]::Open($supervisorFile,[IO.FileMode]::Open,[IO.FileAccess]::Read,[IO.FileShare]::Read)
 try{Need ((Install)-ne0) '0330_R2_LOCKED_SUPERVISOR_REFUSAL'}finally{$held.Dispose()}
 Assert-MaintenanceSignedHealth -ExpectedVersion '0.3.29' -Attempts 40
 Need ((Hash $identity)-eq$beforeId -and (Hash $supervisorFile)-eq$beforePair[0] -and (Hash $engineFile)-eq$beforePair[1]) '0330_R2_SUPERVISOR_ROLLBACK_EXACT'
 $marker30=Join-Path $data 'setup/maintenance-independent-pair-030-v1/active.json'
 $priorFailure=Get-Content $marker30 -Raw|ConvertFrom-Json
 Need ($priorFailure.phase-eq'ROLLED_BACK') '0330_R2_TERMINAL_FAILURE'
 # Emulate a lingering external handle after SCM stops. Release only after
 # the installer durably enters the new quiescence stage, not on a blind timer.
 $held=[IO.File]::Open($supervisorFile,[IO.FileMode]::Open,[IO.FileAccess]::Read,[IO.FileShare]::Read)
 $process=$null
 try{
  $process=Start-Process -FilePath $Installer -ArgumentList @('/VERYSILENT','/SUPPRESSMSGBOXES','/NORESTART','/SP-') -PassThru
  $seen=$false
  for($i=0;$i-lt600;$i++){
   if($process.HasExited){break}
   try{
    $current=Get-Content $marker30 -Raw|ConvertFrom-Json
    if($current.id-ne$priorFailure.id -and $current.phase-eq'WAITING_FOR_COMPONENTS' -and (Get-Service SoknaMaintenanceSupervisor).Status-eq'Stopped'){$seen=$true;break}
   }catch{}
   Start-Sleep -Milliseconds 100
  }
  Need $seen '0330_R2_TEMPORARY_SUPERVISOR_LOCK_OBSERVED_AFTER_STOP'
  Start-Sleep -Seconds 2
 }finally{$held.Dispose()}
 if(!$process.WaitForExit(180000)){throw '0330_R2_INSTALL_TIMEOUT'}
 Need ($process.ExitCode-eq0) 'REAL_EXE_0330_INSTALL'
 Need $true '0330_R2_TRANSIENT_SUPERVISOR_LOCK_RECOVERED'
 Assert-MaintenanceSignedHealth -ExpectedVersion '0.3.30' -Attempts 40
 $new=Get-Content $identity -Raw|ConvertFrom-Json
 Need ($new.maintenance_supervisor_version-eq'0.3.30' -and $new.update_engine_version-eq'0.3.30' -and $new.local.version-eq'synthetic-R112' -and $new.public.version-eq'synthetic-R149') '0330_IDENTITY_SCOPE'
 $pair=Get-Content (Join-Path $NewPairDir 'BUILD-QA.json') -Raw|ConvertFrom-Json
 $expected30=@{'SoknaMaintenanceSupervisor.exe'='be966c65c11a4266dd2e5d86c1bc93e3a767dbf5d4d869b74e30517afe957801';'SoknaMaintenanceUpdateEngine.exe'='12f4fda443a524e8531d96b8f9b37f1d5a27d5f1319374d918b24297fc82a42c'}
 Need ($pair.version-eq'0.3.30' -and $pair.source_git_sha-eq'6c66603d5ceb18c2fa95f43f0093b525ea93775f' -and @($pair.files).Count-eq2) 'FIXED_0330_RECEIPT'
 foreach($file in $pair.files){Need ($expected30[$file.file]-ceq$file.sha256 -and (Hash (Join-Path $install ('Maintenance/App/'+$file.file)))-ceq$file.sha256) 'FROZEN_0330_INSTALLED_SHA'}
 Need ((Hash (Join-Path $install $names[2]))-eq$recoveryHash -and (Hash $localSentinel)-eq$localHash) 'RECOVERY_AND_SYNTHETIC_SENTINEL_UNCHANGED'
 Need ((Hash $previous29Marker)-eq$previous29MarkerSha -and (Hash $previous29Result)-eq$previous29ResultSha -and (Hash $previousMarker)-eq$previousMarkerSha -and (Hash $priorResult)-eq$priorResultSha -and (Hash (Join-Path $markerRoot 'active.json'))-eq$oldMarkerHash) 'HISTORICAL_RECEIPTS_UNCHANGED'
 $committedPath=Join-Path $data 'setup/maintenance-independent-pair-030-v1/active.json'
 $committed=Get-Content $committedPath -Raw|ConvertFrom-Json
 Need ($committed.phase-eq'COMMITTED' -and $committed.baseline-eq'0.3.29' -and $committed.target-eq'0.3.30') '0330_COMMITTED_RECEIPT'
 $committedSha=Hash $committedPath;$newId=Hash $identity
 Need ((Install)-eq0) '0330_REPLAY'
 Assert-MaintenanceSignedHealth -ExpectedVersion '0.3.30' -Attempts 40
 Need ((Hash $committedPath)-eq$committedSha -and (Hash $identity)-eq$newId) '0330_REPLAY_UNCHANGED'
 Json (Join-Path $env:RUNNER_TEMP 'REAL-SERVICE-0330-PRIOR-ON-0331-RUN.json') @{format='sokna-0330-native-windows-service-qa-v1';installer_sha256=(Hash $Installer);origin='0.3.29';target='0.3.30';source_git_sha=$pair.source_git_sha;wrapper_source_commit=$env:GITHUB_SHA;real_service_activation='PASS';locked_binary_rollback='PASS';locked_supervisor_rollback='PASS';temporary_supervisor_lock_recovered='PASS';installer_revision='R2';error_classifier='PASS';qa_layout=$layout;qa_runner_os=$env:RUNNER_OS;rerun_idempotent='PASS';unknown_host_rejection='PASS';fixed_binary_hashes=$pair.files;recovery_sha_preserved=$true;local_public_identity_preserved=$true;historical_receipts_retained=$true;physical_cafe_tested=$false;business_database_tested=$false}

 }else{
  Need (-not(Test-Path (Join-Path $data 'setup/maintenance-independent-pair-030-v1'))) 'DIRECT_0329_NO_0330_TRANSACTION'
  Assert-MaintenanceSignedHealth -ExpectedVersion '0.3.29' -Attempts 40
 }
 # Exact source service and immutable original recovery are now established
 # by the archived 0.3.30 installer, with full preexisting chain receipts.
 function InstallNext(){
   $p=Start-Process -FilePath $NextInstaller -ArgumentList @('/VERYSILENT','/SUPPRESSMSGBOXES','/NORESTART','/SP-') -Wait -PassThru
   if($null-eq$p){throw 'NEXT_INSTALL_PROCESS_FAILED'}
   return $p.ExitCode
 }
 $current30Sha=@((Hash (Join-Path $install $names[0])),(Hash (Join-Path $install $names[1])))
 $before31IdentitySha=Hash $identity
 if($origin-eq'0.3.30'){$before30MarkerSha=Hash $committedPath}
 $engine31=Join-Path $install $names[1]
 $held=[IO.File]::Open($engine31,[IO.FileMode]::Open,[IO.FileAccess]::Read,[IO.FileShare]::Read)
 try{Need ((InstallNext)-ne0) '0331_LOCKED_ENGINE_REFUSAL'}finally{$held.Dispose()}
 Assert-MaintenanceSignedHealth -ExpectedVersion $origin -Attempts 40
 Need ((Hash $identity)-eq$before31IdentitySha -and
       (Hash (Join-Path $install $names[0]))-eq$current30Sha[0] -and
       (Hash $engine31)-eq$current30Sha[1]) '0331_LOCKED_ENGINE_EXACT_ROLLBACK'
 $supervisor31=Join-Path $install $names[0]
 $held=[IO.File]::Open($supervisor31,[IO.FileMode]::Open,[IO.FileAccess]::Read,[IO.FileShare]::Read)
 try{Need ((InstallNext)-ne0) '0331_LOCKED_SUPERVISOR_REFUSAL'}finally{$held.Dispose()}
 Assert-MaintenanceSignedHealth -ExpectedVersion $origin -Attempts 40
 Need ((Hash $identity)-eq$before31IdentitySha -and
       (Hash $supervisor31)-eq$current30Sha[0] -and
       (Hash $engine31)-eq$current30Sha[1]) '0331_LOCKED_SUPERVISOR_EXACT_ROLLBACK'
 Need ((InstallNext)-eq0) '0331_REAL_SERVICE_INSTALL_COMMITTED'
 Assert-MaintenanceSignedHealth -ExpectedVersion '0.3.31' -Attempts 40
 $new31=Get-Content $identity -Raw|ConvertFrom-Json
 Need ($new31.maintenance_supervisor_version-eq'0.3.31' -and
       $new31.update_engine_version-eq'0.3.31' -and
       $new31.local.version-eq'synthetic-R112' -and
       $new31.public.version-eq'synthetic-R149') '0331_IDENTITY_SCOPE_PRESERVED'
 $pair31=Get-Content (Join-Path $NextPairDir 'BUILD-QA.json') -Raw|ConvertFrom-Json
 $pinned31=@{'SoknaMaintenanceSupervisor.exe'='357d2dfd9b40c3925a8143d1f476f476efed56a658125788794b9e3713170001';'SoknaMaintenanceUpdateEngine.exe'='e781be1e8d4cd5c1d3036f11bf6f2d14a30b291e1dcd678667c1eda63db64a04'}
 Need ($pair31.version-eq'0.3.31' -and
       $pair31.source_git_sha-eq'a7a850f5cf5028d00359f48ca8fafb835f5c5ade' -and
       $pair31.trusted_recovery_php_sha256-eq'fd36bf0170a357aa3d0a283e9989fa0b442607f238bb70b659c2def8f5791598' -and
       @($pair31.files).Count-eq2) '0331_PINNED_PAIR_RECEIPT'
 foreach($file in $pair31.files){
   Need ($pinned31[$file.file]-ceq$file.sha256 -and
         (Hash (Join-Path $install ('Maintenance/App/'+$file.file)))-ceq$file.sha256) '0331_PHYSICAL_BINARY_PIN'
 }
 Need ((Hash (Join-Path $install $names[2]))-eq$recoveryHash -and
       (Hash $localSentinel)-eq$localHash) '0331_RECOVERY_AND_DATA_UNTOUCHED'
 if($origin-eq'0.3.30'){Need ((Hash $committedPath)-eq$before30MarkerSha) '0331_PRIOR_0330_RECEIPT_UNCHANGED'}else{Need (-not(Test-Path (Join-Path $data 'setup/maintenance-independent-pair-030-v1'))) '0331_DIRECT_0329_NO_INTERMEDIATE_INSTALL'}
 Need ((Hash $previous29Marker)-eq$previous29MarkerSha -and (Hash $previous29Result)-eq$previous29ResultSha -and (Hash $priorResult)-eq$priorResultSha -and (Hash $previousMarker)-eq$previousMarkerSha -and (Hash (Join-Path $markerRoot 'active.json'))-eq$oldMarkerHash) '0331_HISTORICAL_ANCESTRY_UNCHANGED'
 $marker31=Join-Path $data 'setup/maintenance-independent-pair-031-v1/active.json'
 $final=Get-Content $marker31 -Raw|ConvertFrom-Json
 Need ($final.phase-eq'COMMITTED' -and $final.baseline-eq$origin -and
       $final.target-eq'0.3.31') '0331_COMMITTED_RECEIPT'
 $marker31Hash=Hash $marker31;$identity31Hash=Hash $identity
 Need ((InstallNext)-eq0) '0331_IDEMPOTENT_REPLAY'
 Need ((Hash $marker31)-eq$marker31Hash -and
       (Hash $identity)-eq$identity31Hash) '0331_REPLAY_UNCHANGED'
 Assert-MaintenanceSignedHealth -ExpectedVersion '0.3.31' -Attempts 40
 Json $Output @{
   format='sokna-0331-native-windows-service-qa-v1'
   installer_sha256=(Hash $NextInstaller)
   origin=$origin
   target='0.3.31'
   source_git_sha=$pair31.source_git_sha
   wrapper_source_commit=$env:GITHUB_SHA
   qa_layout=$layout
   qa_runner_os=$env:RUNNER_OS
   field_host_tested=$false
   actual_local_hh_activation_tested=$false
   real_service_activation='PASS'
   locked_engine_rollback='PASS'
   locked_supervisor_rollback='PASS'
   idempotent_replay='PASS'
   trusted_recovery_hash='fd36bf0170a357aa3d0a283e9989fa0b442607f238bb70b659c2def8f5791598'
   prior_0330_receipt_preserved=($origin-eq'0.3.30')
   direct_0329_without_intermediate=($origin-eq'0.3.29')
   recovery_console_preserved=$true
   local_public_identity_preserved=$true
   business_database_tested=$false
   fixed_binary_hashes=$pair31.files
   production_approved=$false
 }

}finally{
 try{Stop-Service SoknaMaintenanceSupervisor -ErrorAction SilentlyContinue}catch{}
 & sc.exe delete SoknaMaintenanceSupervisor|Out-Null
}
