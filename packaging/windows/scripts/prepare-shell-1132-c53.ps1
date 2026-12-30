param([switch]$PairingFixture,[switch]$ComposeNext,[switch]$PatchPrintStop,[switch]$UniversalAdmission,[switch]$F10CoreSnapshot,[switch]$F10Compose,[switch]$RuntimePushCompose)
$Version=if($RuntimePushCompose){'1.1.36'}elseif($PatchPrintStop-or$UniversalAdmission){'1.1.33'}else{'1.1.32'}
$ExpectedExe=if($RuntimePushCompose){'70a2cd642a4ef4c2a071f659b6d4e663febf1e66b13af537d52da2004c28f0c7'}elseif($UniversalAdmission){'b7bc45ab180c246bfc30ca70600e01aab9e2ef1d84a5cacd23121a40705d5a7d'}elseif($PatchPrintStop){'80588aa66a9d14b78eea9afa3653b7a58665d8001836313d55b22d534441af94'}elseif($PairingFixture-or$ComposeNext){'4344d81aec24d9e6b984b2266a392d8998083a31c0de567c516692773f900e23'}else{'af251494ff70614bbb5b1babc439e3c6570c7ea64f9293304b3a0ce1e147bb5e'}
$ExpectedCore=if($RuntimePushCompose){'65e5ee48d21fc825497f9bad60338856034a0c6d4c8898a9d282cc2dd2725711'}elseif($UniversalAdmission){'d6f8c0db60e1834f4d6ba1616e2cb4bd0e59d0938dbf459b78d1d59e547b6f8b'}else{'f9432e052458b61a700075412bb21243e8db924abd075044f10a310e09027960'}
$ExactDir=(Resolve-Path exact1132).Path
$ExactExe=Join-Path $ExactDir ("SOKNA-Windows-Services-Setup-"+$Version+".exe")
$ExactIndex=Join-Path $ExactDir 'INSTALLER_BUILD.json'
$ErrorActionPreference='Stop'
Set-StrictMode -Version Latest
if($env:GITHUB_ACTIONS-ne'true' -or $env:RUNNER_OS-ne'Windows' -or $env:RUNNER_ENVIRONMENT-ne'github-hosted'){throw 'DISPOSABLE_ONLY'}
if($F10Compose-and(-not$UniversalAdmission-or$F10CoreSnapshot-or$env:GITHUB_REF-cne'refs/heads/fix/windows-dual-root-admission-20261224')){throw 'F10_COMPOSE_SCOPE'}
function Get-ExactSha([string]$p){(Get-FileHash -LiteralPath $p -Algorithm SHA256).Hash.ToLowerInvariant()}
function Need([bool]$b,[string]$why){if(!$b){throw $why}}
function CheckServicesAbsent {
  Need (@(Get-Service -ErrorAction Stop|Where-Object{$_.Name-in@('SoknaRuntime','SoknaPrintWorker','SoknaMaintenanceSupervisor','SoknaApache','SoknaMariaDB')}).Count-eq0) 'REFUSE_EXISTING_SERVICES'
}
CheckServicesAbsent
Need (!(Test-Path (Join-Path ([Environment]::GetFolderPath('CommonApplicationData')) 'SOKNA'))) 'REFUSE_EXISTING_DATA'
Need ((Get-ExactSha $ExactExe)-ceq$ExpectedExe) 'PRIOR_SHELL_EXE_SHA'
$idx=Get-Content $ExactIndex -Raw|ConvertFrom-Json
Need ($idx.package_version-eq$Version -and $idx.distributable_sha256-ceq(Get-ExactSha $ExactExe)) 'PRIOR_SHELL_INDEX'
$lab=Join-Path $env:RUNNER_TEMP ('sokna-clean-shell-'+[Guid]::NewGuid().ToString('N'))
New-Item -ItemType Directory -Force $lab|Out-Null
$core=Join-Path $lab 'original-core.exe'
$ctx=Join-Path ([Environment]::GetFolderPath('LocalApplicationData')) 'SOKNA/Installer/active-context.json'
$prior=Start-Process -FilePath $ExactExe -PassThru
try{
  $ready=$false;$child=$null
  for($i=0;$i-lt240;$i++){
    if($prior.HasExited){throw 'PRIOR_BOOTSTRAP_EXITED'}
    if(Test-Path $ctx){
      try{
        $c=Get-Content $ctx -Raw|ConvertFrom-Json
        $events=Join-Path $c.log_directory 'bootstrap-events.jsonl'
        if(Test-Path $events){
          $rows=@(Get-Content $events|ForEach-Object{$_|ConvertFrom-Json})
          $started=@($rows|Where-Object event_name -eq 'setup_bootstrap_started')
          $e=@($rows|Where-Object event_name -eq 'elevation_succeeded')
          if($started.Count-eq1 -and $started[0].data.process_id-eq$prior.Id -and $e.Count-eq1){
            $child=Get-Process -Id $e[0].data.child_process_id -ErrorAction Stop
            $path=Join-Path ([IO.Path]::GetTempPath()) ('SOKNA/Installer/'+$c.transaction_id+'/SOKNA-Windows-Services-Core.exe')
            if((Test-Path $path) -and (Get-Item $path).Length-gt100000000){
              Copy-Item $path $core
              Need ((Get-ExactSha $core)-ceq(Get-ExactSha $path)) 'CORE_CAPTURE_CHANGED'
              $ready=$true;break
            }
          }
        }
      }catch{if($_.Exception.Message-eq'CORE_CAPTURE_CHANGED'){throw}}
    }
    Start-Sleep -Milliseconds 500
  }
  Need $ready 'PRIOR_BOOTSTRAP_CORE_UNAVAILABLE'
}finally{
  # Stop only the two exact processes of the disposable original installer.
  # No UI install button has been pressed, and no service action is started.
  if(!$prior.HasExited){Stop-Process -Id $prior.Id -Force}
  if($child -and !$child.HasExited){Stop-Process -Id $child.Id -Force}
}
CheckServicesAbsent
$original=Join-Path $lab 'original-shell'
$p=Start-Process -FilePath $core -ArgumentList @('/VERYSILENT','/SUPPRESSMSGBOXES','/NORESTART','/SP-',('/DIR="'+$original+'"'),'/NOICONS') -Wait -PassThru
Need ($p.ExitCode-eq0) 'PRIOR_CORE_SHELL_COPY_FAILED'
CheckServicesAbsent
$mp=Join-Path $original 'payload-manifest.json'
$cp=Join-Path $original 'windows-services-component-manifest-v2.json'
Need ((Get-ExactSha $mp)-ceq$idx.shell_manifest_sha256 -and (Get-ExactSha $mp)-ceq(Get-ExactSha (Join-Path $ExactDir 'payload-manifest.json')) -and (Get-ExactSha $cp)-ceq(Get-ExactSha (Join-Path $ExactDir 'windows-services-component-manifest-v2.json'))) 'PUBLISHED_SHELL_MANIFEST_DRIFT'
$m=Get-Content $mp -Raw|ConvertFrom-Json
$c=Get-Content $cp -Raw|ConvertFrom-Json
Need ($m.format-eq'sokna-windows-services-shell-v3' -and $m.package_version-eq$Version -and $c.package_version-eq$Version) 'PUBLISHED_SHELL_CONTRACT'

$out=Join-Path $env:RUNNER_TEMP 'c51-exact-core-audit';New-Item $out -ItemType Directory|Out-Null
$corePath=Join-Path $original 'setup-windows-components-core-v5.ps1'
$row=@($m.files|Where-Object path -eq 'setup-windows-components-core-v5.ps1')
Need ($row.Count-eq1 -and $row[0].sha256-ceq$ExpectedCore -and (Get-ExactSha $corePath)-ceq$row[0].sha256) 'EXACT_PRIVILEGED_CORE_PIN'
Copy-Item $corePath $out
Copy-Item $mp,$cp $out
# Validate syntax without executing the mutation script.
$tokens=$null;$errors=$null
$ast=[System.Management.Automation.Language.Parser]::ParseFile($corePath,[ref]$tokens,[ref]$errors)
Need ($errors.Count-eq0) 'EXACT_CORE_PARSE'
$functions=@($ast.FindAll({param($n) $n -is [System.Management.Automation.Language.FunctionDefinitionAst]},$true)|ForEach-Object{$_.Name})
CheckServicesAbsent
[ordered]@{status=('EXACT_'+$Version.Replace('.','')+'_ELEVATED_CORE_ACQUIRED');installer_sha256=(Get-ExactSha $ExactExe);core_sha256=(Get-ExactSha $corePath);functions=$functions;native_production_services_mutated=$false;synthetic_services_created=$true;production_authorized=$false}|ConvertTo-Json -Depth 4|Set-Content "$out/audit-receipt.json" -Encoding utf8



if($RuntimePushCompose){
  Need ($env:GITHUB_REF-ceq'refs/heads/fix/windows-dual-root-admission-20261224' -and !$UniversalAdmission -and !$F10Compose) 'PUSH_COMPOSE_SCOPE'
  Need ($idx.source_git_sha-ceq'3b75a993864a8d3c045b76b04fdc91d4470506bf' -and (Get-ExactSha $mp)-ceq'c79728a260d61a8ee1a150af7063ded1d8b2a8c91a859ba804a870ad3b4138c9' -and (Get-ExactSha $core)-ceq'dbaa259365f5ec06a4395ba0c794bd64332cfd70ab0ac271215d0e6257a9236b') 'PUSH_F10_SOURCE_PIN'
  $nextVersion='1.1.37'
  Need ((Get-Content packaging/windows/WINDOWS_SERVICES_VERSION.txt -Raw).Trim()-ceq$nextVersion) 'PUSH_TARGET_VERSION'
  $shell=Join-Path $lab 'runtime-push-shell';New-Item $shell -ItemType Directory|Out-Null
  $before=@{}
  foreach($row in $m.files){
    $rel=[string]$row.path
    Need ($rel-notmatch '(^/|\\|(^|/)\.\.(/|$)|:)'-and-not$before.ContainsKey($rel)) 'PUSH_PATH_UNSAFE'
    $src=Join-Path $original $rel
    Need ((Get-ExactSha $src)-ceq$row.sha256-and(Get-Item $src).Length-eq[long]$row.size-and((Get-Item $src -Force).Attributes-band[IO.FileAttributes]::ReparsePoint)-eq0) 'PUSH_BASE_DRIFT'
    $dst=Join-Path $shell $rel;New-Item -ItemType Directory -Force (Split-Path $dst -Parent)|Out-Null
    Copy-Item $src $dst;$before[$rel]=$row.sha256
  }
  Need ($m.files.Count-eq36-and@(Get-ChildItem $shell -File -Recurse).Count-eq36) 'PUSH_PAYLOAD_COUNT'
  $runtimeRel='_payload/runtime/SoknaRuntimeService.exe'
  Need ($before[$runtimeRel]-ceq'514772f637aaee832c4f1e03ce3ecbf5dabad7c0e041863ed4d5da9f95ad28ca') 'PUSH_OLD_RUNTIME_PIN'
  $archive=Join-Path (Resolve-Path 'runtime-push-exact').Path 'SoknaRuntime-1.0.8-win-x64.zip'
  Need ((Get-ExactSha $archive)-ceq'dd451a1be194d5a1ccffcb9a617b5d90ff1e436b9a286c78b1eee9fb8fa55348') 'PUSH_RUNTIME_ARCHIVE_PIN'
  $expanded=Join-Path $lab 'runtime-expanded';Expand-Archive -LiteralPath $archive -DestinationPath $expanded
  $runtime=Join-Path $expanded 'SoknaRuntimeService.exe'
  Need (@(Get-ChildItem $expanded -File -Recurse).Count-eq1-and (Get-ExactSha $runtime)-ceq'f3fa647fac88249be3083f7c65582350e1e9cbaf2de980f7ae67f9467b91760b') 'PUSH_RUNTIME_EXE_PIN'
  Need (([Diagnostics.FileVersionInfo]::GetVersionInfo($runtime).FileVersion)-ceq'1.0.8.0') 'PUSH_RUNTIME_PE_VERSION'
  Copy-Item -LiteralPath $runtime -Destination (Join-Path $shell $runtimeRel) -Force
  $r=@($m.components|Where-Object component_id -eq 'runtime');$d=@($c.components|Where-Object component_id -eq 'runtime')
  Need ($r.Count-eq1-and$d.Count-eq1-and$r[0].version-ceq'1.0.7'-and$d[0].version-ceq'1.0.7') 'PUSH_RUNTIME_MANIFEST'
  $r[0].version='1.0.8';$r[0].primary_sha256=Get-ExactSha $runtime
  $d[0].version='1.0.8';$d[0].accepted_installed_sha256=@($d[0].accepted_installed_sha256)+@($before[$runtimeRel])
  $c.package_version=$nextVersion
  $c|ConvertTo-Json -Depth 20|Set-Content (Join-Path $shell 'windows-services-component-manifest-v2.json') -Encoding utf8
  Set-Content (Join-Path $shell 'WINDOWS_SERVICES_VERSION.txt') $nextVersion -Encoding utf8
  & ./packaging/windows/scripts/build-setup-ui.ps1 -RepoRoot $PWD.Path -OutputPath (Join-Path $shell 'SoknaSetupUi.exe')
  & ./packaging/windows/scripts/build-setup-host.ps1 -RepoRoot $PWD.Path -OutputPath (Join-Path $shell 'SoknaSetupHost.exe')
  foreach($n in @('SoknaSetupUi.exe','SoknaSetupHost.exe')){
    Need (([Diagnostics.FileVersionInfo]::GetVersionInfo((Join-Path $shell $n)).FileVersion)-ceq($nextVersion+'.0')) 'PUSH_UI_HOST_PE_VERSION'
  }
  foreach($argument in @('--host-self-test','--admission-self-test')){
    $hostTest=Start-Process (Join-Path $shell 'SoknaSetupHost.exe') -ArgumentList $argument -Wait -PassThru
    Need ($hostTest.ExitCode-eq0) 'PUSH_HOST_SELFTEST'
  }
  $changed=@()
  foreach($row in $m.files){
    $p=Join-Path $shell $row.path;$h=Get-ExactSha $p
    if($h-cne$before[$row.path]){$changed+=@([string]$row.path)}
    $row.sha256=$h;$row.size=(Get-Item $p).Length
  }
  $allowed=@($runtimeRel,'SoknaSetupUi.exe','SoknaSetupHost.exe','WINDOWS_SERVICES_VERSION.txt','windows-services-component-manifest-v2.json')
  Need ($changed.Count-eq$allowed.Count-and@($changed|Where-Object{$_-notin$allowed}).Count-eq0) 'PUSH_UNRELATED_DELTA'
  Need (@(Get-ChildItem $shell -File -Recurse).Count-eq36) 'PUSH_UNEXPECTED_FILE'
  $m.package_version=$nextVersion;$m.source_git_sha=$env:GITHUB_SHA
  $m|ConvertTo-Json -Depth 20|Set-Content (Join-Path $shell 'payload-manifest.json') -Encoding utf8
  CheckServicesAbsent
  & ./packaging/windows/scripts/build-installer-v4.ps1 -ShellPayloadRoot $shell -RepoRoot $PWD.Path
  $out=Join-Path $PWD 'packaging/windows/installer/out-v4'
  $exe=Join-Path $out "SOKNA-Windows-Services-Setup-$nextVersion.exe"
  Need (Test-Path $exe -PathType Leaf) 'PUSH_NEW_INSTALLER_MISSING'
  $delivery=Join-Path $env:RUNNER_TEMP 'f10-1137-runtime-push';New-Item $delivery -ItemType Directory|Out-Null
  Copy-Item $exe,(Join-Path $out 'INSTALLER_BUILD.json'),(Join-Path $shell 'payload-manifest.json'),(Join-Path $shell 'windows-services-component-manifest-v2.json') $delivery
  [ordered]@{status='QA_CANDIDATE_NOT_INSTALL';version=$nextVersion;source=$env:GITHUB_SHA;installer_sha256=(Get-ExactSha $exe);old_installer_sha256=(Get-ExactSha $ExactExe);changed_files=$changed;runtime_source_run=52625484770;runtime_artifact_id=18187224107;runtime_sha256=(Get-ExactSha $runtime);other_component_binaries_exact=$true;core_unchanged=$true;core_sha256=(Get-ExactSha $corePath);paired_upgrade='NOT_RUN';fresh_windows_restore='NOT_RUN';production_authorized=$false;distribution_authorized=$false}|ConvertTo-Json -Depth 8|Set-Content "$delivery/COMPOSITION-QA.json" -Encoding utf8
  return
}

if($UniversalAdmission){
  Need ($idx.source_git_sha-ceq'0ec2187df9f69772d5029898afac9df3d4e1e3e4' -and (Get-ExactSha $mp)-ceq'4b44c6962e058f28bdeb6d62f252620fa34a1c4b1e2b1ce0734bc4cb1bf8af98') 'F09_R6_SOURCE_PIN'
  $nextVersion=if($F10Compose-or$F10CoreSnapshot){'1.1.36'}else{'1.1.34'}
  Need ((Get-Content packaging/windows/WINDOWS_SERVICES_VERSION.txt -Raw).Trim()-ceq$nextVersion) 'F09_TARGET_VERSION'
  $shell=Join-Path $lab 'f09-shell';New-Item $shell -ItemType Directory|Out-Null
  $before=@{}
  foreach($row in $m.files){
    $rel=[string]$row.path
    Need ($rel-notmatch '(^/|\\|(^|/)\.\.(/|$)|:)'-and-not$before.ContainsKey($rel)) 'F09_PATH_UNSAFE'
    $src=Join-Path $original $rel
    Need ((Get-ExactSha $src)-ceq$row.sha256-and(Get-Item $src).Length-eq[long]$row.size-and((Get-Item $src -Force).Attributes-band[IO.FileAttributes]::ReparsePoint)-eq0) 'F09_BASE_DRIFT'
    $dst=Join-Path $shell $rel;New-Item -ItemType Directory -Force (Split-Path $dst -Parent)|Out-Null
    Copy-Item $src $dst;$before[$rel]=$row.sha256
  }
  Need ($m.files.Count-eq36-and@(Get-ChildItem $shell -File -Recurse).Count-eq36) 'F09_PAYLOAD_COUNT'
  $coreDst=Join-Path $shell 'setup-windows-components-core-v5.ps1'
  & python ./packaging/windows/scripts/patch-core-f09.py $coreDst
  Need ($LASTEXITCODE-eq0-and(Get-ExactSha $coreDst)-ceq'2e6ba88e8325f6e064c725ea05830ca2fe61b75c4e5ef958349cbe78c7a91095') 'F09_CORE_PIN'
  $wrapperDst=Join-Path $shell 'setup-windows-components-v4.ps1'
  & python ./packaging/windows/scripts/patch-core-f09.py --wrapper $wrapperDst
  Need ($LASTEXITCODE-eq0-and(Get-ExactSha $wrapperDst)-ceq'3db41c752a7e3167e643233d5d45ea443cce274f8ffce4abeeb7e6d928d6aa2b') 'F09_WRAPPER_PIN'
  # Extend only the exact accepted F09 intermediate scripts, with independent
  # Workspace-computed final pins. No component binary is rebuilt.
  & python ./packaging/windows/scripts/patch-core-f09.py --durable-core $coreDst
  Need ($LASTEXITCODE-eq0-and(Get-ExactSha $coreDst)-ceq'105c8a93567ab830ca2a04d0a1d293fcaea7c320dabf10b2414f984414776469') 'F09_DURABLE_CORE_PIN'
  & python ./packaging/windows/scripts/patch-core-f09.py --initial-cut-core $coreDst
  Need ($LASTEXITCODE-eq0-and(Get-ExactSha $coreDst)-ceq'ead0d0ee4c30f0edf7ad1e78405a8aa8677f1b786c2277120a4f2ed02d06e46a') 'F09_INITIAL_CUT_CORE_PIN'
  & python ./packaging/windows/scripts/patch-core-f09.py --retained-startup-core $coreDst
  Need ($LASTEXITCODE-eq0-and(Get-ExactSha $coreDst)-ceq'5acf3ecaa837030bc1d059dc0b063ae1250e03724bae84ca373bad9ebd917f40') 'F09_RETAINED_STARTUP_CORE_PIN'
  & python ./packaging/windows/scripts/patch-core-f09.py --retained-runtime-core $coreDst
  Need ($LASTEXITCODE-eq0-and(Get-ExactSha $coreDst)-ceq'72fbeda1b5734e082b6fb637ae01f88b66ab12b2519bb91182e507803ef43b1e') 'F09_RETAINED_RUNTIME_CORE_PIN'
  & python ./packaging/windows/scripts/patch-core-f09.py --retained-print-core $coreDst
  Need ($LASTEXITCODE-eq0-and(Get-ExactSha $coreDst)-ceq'6497fc17defe9478f8a6929650caa133d3f89082f050c4dc9aa936c2d64a926e') 'F09_RETAINED_PRINT_CORE_PIN'
  & python ./packaging/windows/scripts/patch-core-f09.py --retained-maintenance-core $coreDst
  Need ($LASTEXITCODE-eq0-and(Get-ExactSha $coreDst)-ceq'5e742874b484a28b4f845cfc331c981ad2cf09f815fd57573425197747138463') 'F09_RETAINED_MAINTENANCE_CORE_PIN'
  & python ./packaging/windows/scripts/patch-core-f09.py --durable-wrapper $wrapperDst
  Need ($LASTEXITCODE-eq0-and(Get-ExactSha $wrapperDst)-ceq'bf3f80e5e2c0d1a92b4e3416c73840802c122277c6beae56aa157b48c044ace8') 'F09_DURABLE_WRAPPER_PIN'
  $durableQa=Join-Path $lab 'durable-evidence-qa.json'
  $nativePS=Join-Path $env:SystemRoot 'System32\WindowsPowerShell\v1.0\powershell.exe'
  if($F10Compose){
    # Use the exact core and wrapper from the successful native F10 snapshot run.
    # This is composition only; never reinterpret the synthetic receipts as product acceptance.
    $snapshot=(Resolve-Path -LiteralPath 'f10-tested-core').Path
    $receipt=Get-Content (Join-Path $snapshot 'snapshot-receipt.json') -Raw|ConvertFrom-Json
    Need ($receipt.status-ceq'PASS_F10_PACKAGED_CORE_PATCH_AND_DUAL_ROOT_NOOP_UPDATE'-and $receipt.production_authorized-eq$false) 'F10_SNAPSHOT_STATUS'
    Need ($receipt.source_installer_sha256-ceq(Get-ExactSha $ExactExe)-and $receipt.source_shell_manifest_sha256-ceq(Get-ExactSha $mp)) 'F10_SNAPSHOT_SOURCE_PIN'
    $testedCore=Join-Path $snapshot 'setup-windows-components-core-v5.ps1'
    $testedWrapper=Join-Path $snapshot 'setup-windows-components-v4.ps1'
    Need ((Get-ExactSha $testedCore)-ceq'65e5ee48d21fc825497f9bad60338856034a0c6d4c8898a9d282cc2dd2725711'-and $receipt.core_sha256-ceq(Get-ExactSha $testedCore)) 'F10_TESTED_CORE_PIN'
    Need ((Get-ExactSha $testedWrapper)-ceq'bf3f80e5e2c0d1a92b4e3416c73840802c122277c6beae56aa157b48c044ace8'-and $receipt.wrapper_sha256-ceq(Get-ExactSha $testedWrapper)-and (Get-ExactSha $wrapperDst)-ceq(Get-ExactSha $testedWrapper)) 'F10_TESTED_WRAPPER_PIN'
    $noop=Join-Path $snapshot 'f10-core-dual-root-noop-receipt.json'
    $update=Join-Path $snapshot 'f10-core-dual-root-update-receipt.json'
    Need ((Get-ExactSha $noop)-ceq$receipt.dual_root_noop_receipt_sha256-and (Get-ExactSha $update)-ceq$receipt.dual_root_update_receipt_sha256) 'F10_RECEIPT_HASH'
    $n=Get-Content $noop -Raw|ConvertFrom-Json;$u=Get-Content $update -Raw|ConvertFrom-Json
    Need ($n.status-ceq'PASS_F10_PACKAGED_CORE_DUAL_ROOT_NOOP'-and $u.status-ceq'PASS_F10_PACKAGED_CORE_DUAL_ROOT_RUNTIME_UPDATE'-and $n.checks.all-eq$true-and $u.checks.all-eq$true-and $u.source_core_sha256-ceq(Get-ExactSha $testedCore)) 'F10_RECEIPT_SCOPE'
    Copy-Item -LiteralPath $testedCore -Destination $coreDst -Force
    Copy-Item -LiteralPath (Join-Path $snapshot 'durable-evidence-qa.json') -Destination $durableQa
    Need ((Get-ExactSha $coreDst)-ceq(Get-ExactSha $testedCore)) 'F10_COMPOSE_CORE_DRIFT'
    Write-Host 'PASS_F10_REUSED_EXACT_CORE_AND_SYNTHETIC_RECEIPTS'
  }else{
  $previousModules=$env:PSModulePath
  try{
    $env:PSModulePath=Join-Path (Split-Path $nativePS -Parent) 'Modules'
    & $nativePS -NoProfile -NonInteractive -ExecutionPolicy Bypass -File ./packaging/windows/qa/f09-durable-evidence.ps1 -CorePath $coreDst -WrapperPath $wrapperDst -ReceiptPath $durableQa
    Need ($LASTEXITCODE-eq0-and[IO.File]::Exists($durableQa)) 'F09_NATIVE_DURABLE_EVIDENCE_QA'
  }finally{$env:PSModulePath=$previousModules}
  }

  if($F10CoreSnapshot){
    CheckServicesAbsent
    & (Join-Path $PSScriptRoot 'patch-core-f10.ps1') -CorePath $coreDst
    CheckServicesAbsent
    & (Join-Path $PSScriptRoot '..\qa\f10-packaged-core-dual-root-noop.ps1') -CoreScript $coreDst -ComponentExecutable (Join-Path $shell '_payload\runtime\SoknaRuntimeService.exe') -PackageVersion $nextVersion
    CheckServicesAbsent
    $fixtureRoot=Join-Path $env:RUNNER_TEMP 'f10-service-fixtures';$oldSrc=Join-Path $fixtureRoot 'old-src';$newSrc=Join-Path $fixtureRoot 'new-src';$oldOut=Join-Path $fixtureRoot 'old';$newOut=Join-Path $fixtureRoot 'new'
    New-Item -ItemType Directory -Force $oldSrc,$newSrc,$oldOut,$newOut|Out-Null
    foreach($src in @('F10ServiceFixture.csproj','Program.cs')){Copy-Item -LiteralPath (Join-Path $PSScriptRoot ('..\qa\f10-service-fixture\'+$src)) -Destination $oldSrc;Copy-Item -LiteralPath (Join-Path $PSScriptRoot ('..\qa\f10-service-fixture\'+$src)) -Destination $newSrc}
    & dotnet publish (Join-Path $oldSrc 'F10ServiceFixture.csproj') -c Release -r win-x64 --self-contained true -p:PublishSingleFile=true -p:IncludeNativeLibrariesForSelfExtract=true -p:Version=1.0.6 -p:AssemblyVersion=1.0.6.0 -p:FileVersion=1.0.6.0 -p:InformationalVersion=1.0.6 -o $oldOut
    if($LASTEXITCODE -ne 0){throw 'F10_OLD_SERVICE_FIXTURE_BUILD_FAILED'}
    & dotnet publish (Join-Path $newSrc 'F10ServiceFixture.csproj') -c Release -r win-x64 --self-contained true -p:PublishSingleFile=true -p:IncludeNativeLibrariesForSelfExtract=true -p:Version=1.0.7 -p:AssemblyVersion=1.0.7.0 -p:FileVersion=1.0.7.0 -p:InformationalVersion=1.0.7 -o $newOut
    if($LASTEXITCODE -ne 0){throw 'F10_NEW_SERVICE_FIXTURE_BUILD_FAILED'}
    & (Join-Path $PSScriptRoot '..\qa\f10-packaged-core-dual-root-update.ps1') -CoreScript $coreDst -OldRuntimeExecutable (Join-Path $oldOut 'SoknaRuntimeService.exe') -NewRuntimeExecutable (Join-Path $newOut 'SoknaRuntimeService.exe') -PrintAgentExecutable (Join-Path $shell '_payload\print-worker\Service\Sokna.PrintAgent.Service.exe') -PackageVersion $nextVersion
    CheckServicesAbsent
    $snapshot=Join-Path $env:RUNNER_TEMP 'f10-core-snapshot';New-Item -ItemType Directory -Force $snapshot|Out-Null
    Copy-Item -LiteralPath $coreDst -Destination (Join-Path $snapshot 'setup-windows-components-core-v5.ps1')
    Copy-Item -LiteralPath $wrapperDst -Destination (Join-Path $snapshot 'setup-windows-components-v4.ps1')
    Copy-Item -LiteralPath $durableQa -Destination $snapshot
    Copy-Item -LiteralPath (Join-Path $env:RUNNER_TEMP 'f10-core-dual-root-noop-receipt.json') -Destination $snapshot
    Copy-Item -LiteralPath (Join-Path $env:RUNNER_TEMP 'f10-core-dual-root-update-receipt.json') -Destination $snapshot
    [ordered]@{status='PASS_F10_PACKAGED_CORE_PATCH_AND_DUAL_ROOT_NOOP_UPDATE';source_installer_sha256=(Get-ExactSha $ExactExe);source_shell_manifest_sha256=(Get-ExactSha $mp);core_sha256=(Get-ExactSha $coreDst);wrapper_sha256=(Get-ExactSha $wrapperDst);core_bytes=(Get-Item $coreDst).Length;wrapper_bytes=(Get-Item $wrapperDst).Length;dual_root_noop_receipt_sha256=(Get-ExactSha (Join-Path $snapshot 'f10-core-dual-root-noop-receipt.json'));dual_root_update_receipt_sha256=(Get-ExactSha (Join-Path $snapshot 'f10-core-dual-root-update-receipt.json'));services_mutated=$false;production_authorized=$false}|ConvertTo-Json -Depth 6|Set-Content (Join-Path $snapshot 'snapshot-receipt.json') -Encoding UTF8
    return
  }

  $c.package_version=$nextVersion
  $c|ConvertTo-Json -Depth 20|Set-Content (Join-Path $shell 'windows-services-component-manifest-v2.json') -Encoding UTF8
  Set-Content (Join-Path $shell 'WINDOWS_SERVICES_VERSION.txt') $nextVersion -Encoding UTF8
  foreach($name in @('pair-windows-services.ps1','recover-retained-windows-services.ps1')){
    Copy-Item (Join-Path 'packaging/windows/scripts' $name) (Join-Path $shell $name) -Force
  }
  $parseNames=@('pair-windows-services.ps1','recover-retained-windows-services.ps1','setup-windows-components-core-v5.ps1','setup-windows-components-v4.ps1')
  if($F10Compose){
    $supportMap=@{'collect-support-v2.ps1'='collect-support-v2-core.ps1';'collect-support-v3.ps1'='collect-support-v2.ps1'}
    foreach($name in $supportMap.Keys){
      $target=$supportMap[$name]
      Need ($before.ContainsKey($target)) 'F10_SUPPORT_NOT_IN_BASE_MANIFEST'
      Copy-Item -LiteralPath (Join-Path $PSScriptRoot $name) -Destination (Join-Path $shell $target) -Force
      $parseNames+=@($target)
    }
  }
  foreach($name in $parseNames){
    $tokens=$null;$errors=$null
    $null=[System.Management.Automation.Language.Parser]::ParseFile((Join-Path $shell $name),[ref]$tokens,[ref]$errors)
    if($errors.Count-ne0){$errors|ForEach-Object{Write-Host $_.Message};throw 'F09_NATIVE_SCRIPT_PARSE'}
  }
  & ./packaging/windows/scripts/build-setup-ui.ps1 -RepoRoot $PWD.Path -OutputPath (Join-Path $shell 'SoknaSetupUi.exe')
  & ./packaging/windows/scripts/build-setup-host.ps1 -RepoRoot $PWD.Path -OutputPath (Join-Path $shell 'SoknaSetupHost.exe')
  foreach($n in @('SoknaSetupUi.exe','SoknaSetupHost.exe')){
    Need (([Diagnostics.FileVersionInfo]::GetVersionInfo((Join-Path $shell $n)).FileVersion)-ceq($nextVersion+'.0')) 'F09_UI_HOST_PE_VERSION'
  }
  foreach($argument in @('--host-self-test','--admission-self-test')){
    $hostTest=Start-Process (Join-Path $shell 'SoknaSetupHost.exe') -ArgumentList $argument -Wait -PassThru
    Need ($hostTest.ExitCode-eq0) 'F09_HOST_SELFTEST'
  }
  $changed=@()
  foreach($row in $m.files){
    $p=Join-Path $shell $row.path;$h=Get-ExactSha $p
    if($h-cne$before[$row.path]){$changed+=@([string]$row.path)}
    $row.sha256=$h;$row.size=(Get-Item $p).Length
  }
  $allowed=@('SoknaSetupUi.exe','SoknaSetupHost.exe','WINDOWS_SERVICES_VERSION.txt','windows-services-component-manifest-v2.json','pair-windows-services.ps1','recover-retained-windows-services.ps1','setup-windows-components-core-v5.ps1','setup-windows-components-v4.ps1')
  if($F10Compose){$allowed+=@('collect-support-v2-core.ps1','collect-support-v2.ps1')}
  Need ($changed.Count-eq$allowed.Count-and@($changed|Where-Object{$_-notin$allowed}).Count-eq0) 'F09_UNRELATED_DELTA'
  Need (@(Get-ChildItem $shell -File -Recurse).Count-eq36) 'F09_UNEXPECTED_FILE'
  $m.package_version=$nextVersion;$m.source_git_sha=$env:GITHUB_SHA
  $m|ConvertTo-Json -Depth 20|Set-Content (Join-Path $shell 'payload-manifest.json') -Encoding UTF8
  CheckServicesAbsent
  & ./packaging/windows/scripts/build-installer-v4.ps1 -ShellPayloadRoot $shell -RepoRoot $PWD.Path
  $out=Join-Path $PWD 'packaging/windows/installer/out-v4'
  $exe=Join-Path $out "SOKNA-Windows-Services-Setup-$nextVersion.exe"
  Need (Test-Path $exe -PathType Leaf) 'NEW_INSTALLER_MISSING'
  $delivery=Join-Path $env:RUNNER_TEMP $(if($F10Compose){'f10-1136'}else{'f09-1134'});New-Item $delivery -ItemType Directory|Out-Null
  Copy-Item -LiteralPath $durableQa -Destination $delivery
  if($F10Compose){Copy-Item -LiteralPath $noop,$update,(Join-Path $snapshot 'snapshot-receipt.json') -Destination $delivery}
  Copy-Item $exe,(Join-Path $out 'INSTALLER_BUILD.json'),(Join-Path $shell 'payload-manifest.json'),(Join-Path $shell 'windows-services-component-manifest-v2.json') $delivery
  [ordered]@{status='QA_CANDIDATE_NOT_INSTALL';version=$nextVersion;source=$env:GITHUB_SHA;installer_sha256=(Get-ExactSha $exe);old_installer_sha256=(Get-ExactSha $ExactExe);changed_files=$changed;new_files=@();all_component_binaries_exact=$true;core_unchanged=$false;core_sha256=(Get-ExactSha $coreDst);wrapper_sha256=(Get-ExactSha $wrapperDst);durable_evidence_qa=$true;f10_tested_core_reused=[bool]$F10Compose;f10_snapshot_run_id=$(if($F10Compose){'51661227013'}else{$null});synthetic_core_qa_only=[bool]$F10Compose;native_rebind='NOT_RUN';fresh_windows_restore='NOT_RUN';paired_upgrade='NOT_RUN';production_authorized=$false}|ConvertTo-Json -Depth 8|Set-Content "$delivery/COMPOSITION-QA.json" -Encoding utf8
  return
}

if($PatchPrintStop){
  # Use the exact accepted R5 shell; never rebuild its component binaries,
  # UI, Host, recovery adapter or pairing code. Change only the stop fence
  # in the existing privileged lifecycle and repack with the same builder.
  Need ($idx.source_git_sha-ceq'bf5f3a65575eeaef259b1cf134249911b8208a8f' -and (Get-ExactSha $mp)-ceq'9dbd637f1aec77ecbac179327832faeaf1c20db407935771820083e839eed457') 'C83_R5_SOURCE_PIN'
  $shell=Join-Path $lab 'c83-shell';New-Item $shell -ItemType Directory|Out-Null
  $seen=@{}
  foreach($r in $m.files){
    $rel=[string]$r.path
    Need ($rel-notmatch '(^/|\\|(^|/)\.\.(/|$)|:)'-and-not$seen.ContainsKey($rel)) 'C83_MANIFEST_PATH_UNSAFE'
    $src=Join-Path $original $rel
    Need ((Get-ExactSha $src)-ceq$r.sha256-and(Get-Item $src).Length-eq[long]$r.size-and((Get-Item $src -Force).Attributes-band[IO.FileAttributes]::ReparsePoint)-eq0) 'C83_R5_FILE_DRIFT'
    $dst=Join-Path $shell $rel;New-Item -ItemType Directory -Force (Split-Path $dst -Parent)|Out-Null
    Copy-Item $src $dst;$seen[$rel]=$r.sha256
  }
  Need (@(Get-ChildItem $shell -File -Recurse).Count-eq36 -and $m.files.Count-eq36) 'C83_R5_PAYLOAD_COUNT'
  $coreDst=Join-Path $shell 'setup-windows-components-core-v5.ps1'
  & ./packaging/windows/scripts/patch-core-print-stop-c83.ps1 -CorePath $coreDst
  Need ((Get-ExactSha $coreDst)-ceq'd6f8c0db60e1834f4d6ba1616e2cb4bd0e59d0938dbf459b78d1d59e547b6f8b') 'C83_PATCHED_CORE_PIN'
  $changed=@()
  foreach($r in $m.files){
    $p=Join-Path $shell $r.path;$h=Get-ExactSha $p
    if($h-cne$seen[$r.path]){$changed+=@([string]$r.path)}
    $r.sha256=$h;$r.size=(Get-Item $p).Length
  }
  Need ($changed.Count-eq1-and$changed[0]-eq'setup-windows-components-core-v5.ps1') 'C83_UNRELATED_DELTA'
  $m.source_git_sha=$env:GITHUB_SHA
  $m|ConvertTo-Json -Depth 20|Set-Content (Join-Path $shell 'payload-manifest.json') -Encoding UTF8
  CheckServicesAbsent
  & ./packaging/windows/scripts/build-installer-v4.ps1 -ShellPayloadRoot $shell -RepoRoot $PWD.Path
  $out=Join-Path $PWD 'packaging/windows/installer/out-v4'
  $exe=Join-Path $out "SOKNA-Windows-Services-Setup-$Version.exe"
  Need (Test-Path $exe -PathType Leaf) 'NEW_INSTALLER_MISSING'
  $delivery=Join-Path $env:RUNNER_TEMP 'c81-1133';New-Item $delivery -ItemType Directory|Out-Null
  Copy-Item $exe,(Join-Path $out 'INSTALLER_BUILD.json'),(Join-Path $shell 'payload-manifest.json'),(Join-Path $shell 'windows-services-component-manifest-v2.json') $delivery
  [ordered]@{status='QA_CANDIDATE_NOT_INSTALL';version=$Version;source=$env:GITHUB_SHA;installer_sha256=(Get-ExactSha $exe);old_installer_sha256=(Get-ExactSha $ExactExe);changed_files=$changed;new_files=@();all_component_binaries_exact=$true;core_unchanged=$false;previous_core_sha256=$ExpectedCore;core_sha256=(Get-ExactSha $coreDst);fresh_recovery_r5_evidence_reused=$true;registration_only_r5_evidence_reused=$true;paired_upgrade='NOT_RUN';production_authorized=$false}|ConvertTo-Json -Depth 8|Set-Content "$delivery/COMPOSITION-QA.json" -Encoding utf8
  return
}

if($PairingFixture){
  # The accepted C53 package is an immutable fixture only. Do not build or
  # replace any component; exercise current Pairing with its exact binaries.
  & python ./packaging/windows/qa/c80-native-pairing-resume.py $original
  if($LASTEXITCODE-ne0){throw 'C80_NATIVE_PAIRING_FIXTURE_FAILED'}
  CheckServicesAbsent
  return
}
if($ComposeNext){
  # Use only the exact accepted C53 bytes and the existing installer builder.
  # Keep all five component binaries and privileged lifecycle core unchanged.
  $nextVersion='1.1.33'
  Need ((Get-Content packaging/windows/WINDOWS_SERVICES_VERSION.txt -Raw).Trim()-ceq$nextVersion) 'TARGET_SHELL_VERSION'
  $shell=Join-Path $lab 'c81-shell';New-Item $shell -ItemType Directory|Out-Null
  $before=@{}
  foreach($row in $m.files){
    $rel=[string]$row.path
    Need ($rel-notmatch '(^/|\\|(^|/)\.\.(/|$)|:)'-and-not$before.ContainsKey($rel)) 'SHELL_MANIFEST_PATH_UNSAFE'
    $src=Join-Path $original $rel
    Need ((Get-ExactSha $src)-ceq$row.sha256-and(Get-Item $src).Length-eq[long]$row.size) 'ORIGINAL_FILE_DRIFT'
    Need (((Get-Item $src -Force).Attributes-band[IO.FileAttributes]::ReparsePoint)-eq0) 'SHELL_REPARSE_FILE'
    $dst=Join-Path $shell $rel;New-Item -ItemType Directory -Force (Split-Path $dst -Parent)|Out-Null
    Copy-Item $src $dst;$before[$rel]=$row.sha256
  }
  $c.package_version=$nextVersion
  $c|ConvertTo-Json -Depth 20|Set-Content (Join-Path $shell 'windows-services-component-manifest-v2.json') -Encoding UTF8
  Set-Content (Join-Path $shell 'WINDOWS_SERVICES_VERSION.txt') $nextVersion -Encoding UTF8
  foreach($name in @('pair-windows-services.ps1','recover-retained-windows-services.ps1','recovery-pairing-bridge.php')){
    Copy-Item (Join-Path 'packaging/windows/scripts' $name) (Join-Path $shell $name) -Force
  }
  foreach($name in @('pair-windows-services.ps1','recover-retained-windows-services.ps1')){
    $tokens=$null;$errors=$null
    $null=[System.Management.Automation.Language.Parser]::ParseFile((Join-Path $shell $name),[ref]$tokens,[ref]$errors)
    Need ($errors.Count-eq0) 'C81_SCRIPT_PARSE'
  }
  & ./packaging/windows/scripts/build-setup-ui.ps1 -RepoRoot $PWD.Path -OutputPath (Join-Path $shell 'SoknaSetupUi.exe')
  & ./packaging/windows/scripts/build-setup-host.ps1 -RepoRoot $PWD.Path -OutputPath (Join-Path $shell 'SoknaSetupHost.exe')
  foreach($n in @('SoknaSetupUi.exe','SoknaSetupHost.exe')){
    Need (([Diagnostics.FileVersionInfo]::GetVersionInfo((Join-Path $shell $n)).FileVersion)-ceq($nextVersion+'.0')) 'UI_HOST_PE_VERSION'
  }
  # Exercise the actual built host's existing self-test, including native
  # PS 5.1 BOM legacy state and rejection of pending/malformed variants.
  $hostTest=Start-Process (Join-Path $shell 'SoknaSetupHost.exe') -ArgumentList '--host-self-test' -Wait -PassThru
  Need ($hostTest.ExitCode-eq0) 'C82_WINDOWS_OPERATION_STATE_COMPATIBILITY'
  Write-Host 'PASS_C82_LEGACY_UTF8_BOM_STATE_COMPATIBILITY'
  $changed=@()
  foreach($r in $m.files){
    $p=Join-Path $shell $r.path;$h=Get-ExactSha $p
    if($h-cne$before[$r.path]){$changed+=@([string]$r.path)}
    $r.sha256=$h;$r.size=(Get-Item $p).Length
  }
  $allowed=@('SoknaSetupUi.exe','SoknaSetupHost.exe','WINDOWS_SERVICES_VERSION.txt','windows-services-component-manifest-v2.json','pair-windows-services.ps1','recover-retained-windows-services.ps1')
  Need ($changed.Count-eq$allowed.Count-and@($changed|Where-Object{$_-notin$allowed}).Count-eq0) 'UNEXPECTED_PAYLOAD_DELTA'
  Need (-not$before.ContainsKey('recovery-pairing-bridge.php')) 'BRIDGE_ALREADY_IN_BASE'
  $bridge=Join-Path $shell 'recovery-pairing-bridge.php'
  $m.files=@($m.files)+@([pscustomobject]@{path='recovery-pairing-bridge.php';size=(Get-Item $bridge).Length;sha256=(Get-ExactSha $bridge)})
  Need (@(Get-ChildItem $shell -File -Recurse).Count-eq$m.files.Count) 'UNEXPECTED_PAYLOAD_FILE'
  Need ((Get-ExactSha (Join-Path $shell 'setup-windows-components-core-v5.ps1'))-ceq$ExpectedCore) 'EXACT_CORE_DRIFT'
  $m.package_version=$nextVersion;$m.source_git_sha=$env:GITHUB_SHA
  $m|ConvertTo-Json -Depth 20|Set-Content (Join-Path $shell 'payload-manifest.json') -Encoding UTF8
  CheckServicesAbsent
  & ./packaging/windows/scripts/build-installer-v4.ps1 -ShellPayloadRoot $shell -RepoRoot $PWD.Path
  $out=Join-Path $PWD 'packaging/windows/installer/out-v4'
  $exe=Join-Path $out "SOKNA-Windows-Services-Setup-$nextVersion.exe"
  Need (Test-Path $exe -PathType Leaf) 'NEW_INSTALLER_MISSING'
  $delivery=Join-Path $env:RUNNER_TEMP 'c81-1133';New-Item $delivery -ItemType Directory|Out-Null
  Copy-Item $exe,(Join-Path $out 'INSTALLER_BUILD.json'),(Join-Path $shell 'payload-manifest.json'),(Join-Path $shell 'windows-services-component-manifest-v2.json') $delivery
  [ordered]@{status='QA_CANDIDATE_NOT_INSTALL';version=$nextVersion;source=$env:GITHUB_SHA;installer_sha256=(Get-ExactSha $exe);old_installer_sha256=(Get-ExactSha $ExactExe);changed_files=$changed;new_files=@('recovery-pairing-bridge.php');all_component_binaries_exact=$true;core_unchanged=$true;native_rebind='NOT_RUN';fresh_windows_restore='NOT_RUN';paired_upgrade='NOT_RUN';production_authorized=$false}|ConvertTo-Json -Depth 8|Set-Content "$delivery/COMPOSITION-QA.json" -Encoding utf8
  return
}
Need ((Get-ExactSha $mp)-ceq'c6b9b8d2ecf4da1dccedd8bef0b7e220d12b2ca684382892c4e880e2e0c7a8b5') 'C52_MANIFEST_PIN'
$shell=Join-Path $lab 'c53-shell'
New-Item $shell -ItemType Directory|Out-Null
foreach($row in $m.files){
 $rel=[string]$row.path
 Need ($rel-notmatch '(^/|\\|(^|/)\.\.(/|$)|:)') 'SHELL_MANIFEST_PATH_UNSAFE'
 $src=Join-Path $original $rel
 Need ((Get-ExactSha $src)-ceq$row.sha256 -and (Get-Item $src).Length-eq[long]$row.size) 'ORIGINAL_FILE_DRIFT'
 $dst=Join-Path $shell $rel
 New-Item -ItemType Directory -Force (Split-Path $dst -Parent)|Out-Null
 Copy-Item $src $dst
}
$rebind=Join-Path $shell 'recover-retained-windows-services.ps1'
Copy-Item packaging/windows/scripts/recover-retained-windows-services.ps1 $rebind -Force
$tokens=$null;$errors=$null
$null=[System.Management.Automation.Language.Parser]::ParseFile($rebind,[ref]$tokens,[ref]$errors)
Need ($errors.Count-eq0) 'REBIND_SCRIPT_PARSE'
$changed=@()
foreach($r in $m.files){
 $p=Join-Path $shell $r.path;$h=Get-ExactSha $p
 if($h-cne$r.sha256){$changed+=@([string]$r.path)}
 $r.sha256=$h;$r.size=(Get-Item $p).Length
}
Need ($changed.Count-eq1 -and $changed[0]-eq'recover-retained-windows-services.ps1') 'UNRELATED_PAYLOAD_CHANGED'
Need (@(Get-ChildItem $shell -File -Recurse).Count-eq$m.files.Count) 'UNEXPECTED_PAYLOAD_FILE'
$m.source_git_sha=$env:GITHUB_SHA
$m|ConvertTo-Json -Depth 20|Set-Content (Join-Path $shell 'payload-manifest.json') -Encoding UTF8
CheckServicesAbsent
& ./packaging/windows/scripts/build-installer-v4.ps1 -ShellPayloadRoot $shell -RepoRoot $PWD.Path
$out=Join-Path $PWD 'packaging/windows/installer/out-v4'
$exe=Join-Path $out "SOKNA-Windows-Services-Setup-$Version.exe"
Need (Test-Path $exe -PathType Leaf) 'NEW_INSTALLER_MISSING'
$delivery=Join-Path $env:RUNNER_TEMP 'c53-1132'
New-Item $delivery -ItemType Directory|Out-Null
Copy-Item $exe,(Join-Path $out 'INSTALLER_BUILD.json'),(Join-Path $shell 'payload-manifest.json'),(Join-Path $shell 'windows-services-component-manifest-v2.json') $delivery
[ordered]@{status='QA_CANDIDATE_NOT_INSTALL';version=$Version;source=$env:GITHUB_SHA;installer_sha256=(Get-ExactSha $exe);old_installer_sha256=(Get-ExactSha $ExactExe);changed_files=$changed;all_component_binaries_exact=$true;core_unchanged=$true;native_rebind='NOT_RUN';fresh_windows_restore='NOT_RUN';paired_upgrade='NOT_RUN';production_authorized=$false}|ConvertTo-Json -Depth 8|Set-Content "$delivery/COMPOSITION-QA.json" -Encoding utf8
