param([Parameter(Mandatory)][string]$PriorArtifactDir,[Parameter(Mandatory)][string]$PairDir,[Parameter(Mandatory)][string]$RecoveryDir,[Parameter(Mandatory)][string]$RepoRoot,[Parameter(Mandatory)][string]$OutputRoot)
$PriorExe=Join-Path $PriorArtifactDir 'SOKNA-Windows-Services-Setup-1.1.29.exe'
$PriorIndex=Join-Path $PriorArtifactDir 'INSTALLER_BUILD.json'
$ErrorActionPreference='Stop'
Set-StrictMode -Version Latest
if($env:GITHUB_ACTIONS-ne'true' -or $env:RUNNER_OS-ne'Windows' -or $env:RUNNER_ENVIRONMENT-ne'github-hosted'){throw 'DISPOSABLE_ONLY'}
function Get-ExactSha([string]$p){(Get-FileHash -LiteralPath $p -Algorithm SHA256).Hash.ToLowerInvariant()}
function Need([bool]$b,[string]$why){if(!$b){throw $why}}
function CheckServicesAbsent {
  Need (@(Get-Service -ErrorAction Stop|Where-Object{$_.Name-in@('SoknaRuntime','SoknaPrintWorker','SoknaMaintenanceSupervisor','SoknaApache','SoknaMariaDB')}).Count-eq0) 'REFUSE_EXISTING_SERVICES'
}
CheckServicesAbsent
Need (!(Test-Path (Join-Path ([Environment]::GetFolderPath('CommonApplicationData')) 'SOKNA'))) 'REFUSE_EXISTING_DATA'
Need ((Get-ExactSha $PriorExe)-ceq'68474463891078bb7c73130890279ab1be9bddaa492ec22e1a7d49f0ea1d9326') 'PRIOR_SHELL_EXE_SHA'
$idx=Get-Content $PriorIndex -Raw|ConvertFrom-Json
Need ($idx.package_version-eq'1.1.29' -and $idx.distributable_sha256-ceq(Get-ExactSha $PriorExe)) 'PRIOR_SHELL_INDEX'
$lab=Join-Path $env:RUNNER_TEMP ('sokna-clean-shell-'+[Guid]::NewGuid().ToString('N'))
New-Item -ItemType Directory -Force $lab|Out-Null
$core=Join-Path $lab 'original-core.exe'
$ctx=Join-Path ([Environment]::GetFolderPath('LocalApplicationData')) 'SOKNA/Installer/active-context.json'
$prior=Start-Process -FilePath $PriorExe -PassThru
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
Need ((Get-ExactSha $mp)-ceq$idx.shell_manifest_sha256 -and (Get-ExactSha $mp)-ceq(Get-ExactSha (Join-Path $PriorArtifactDir 'payload-manifest.json')) -and (Get-ExactSha $cp)-ceq(Get-ExactSha (Join-Path $PriorArtifactDir 'windows-services-component-manifest-v2.json'))) 'PUBLISHED_SHELL_MANIFEST_DRIFT'
$m=Get-Content $mp -Raw|ConvertFrom-Json
$c=Get-Content $cp -Raw|ConvertFrom-Json
Need ($m.format-eq'sokna-windows-services-shell-v3' -and $m.package_version-eq'1.1.29' -and $c.package_version-eq'1.1.29') 'PUBLISHED_SHELL_CONTRACT'
$shell=Join-Path $lab 'new-shell';New-Item -ItemType Directory $shell|Out-Null
$before=@{}
foreach($row in $m.files){
  $rel=[string]$row.path
  Need ($rel-notmatch '(^/|\\|(^|/)\.\.(/|$)|:)' -and !$before.ContainsKey($rel)) 'SHELL_MANIFEST_PATH_UNSAFE'
  $src=Join-Path $original $rel
  Need ((Test-Path $src -PathType Leaf) -and (Get-Item $src).Length-eq[long]$row.size -and (Get-ExactSha $src)-ceq$row.sha256) 'PUBLISHED_SHELL_FILE_DRIFT'
  Need (((Get-Item $src -Force).Attributes-band[IO.FileAttributes]::ReparsePoint)-eq0) 'SHELL_REPARSE_FILE'
  $dst=Join-Path $shell $rel;New-Item -ItemType Directory -Force (Split-Path $dst -Parent)|Out-Null
  Copy-Item $src $dst
  $before[$rel]=$row.sha256
}

# Reuse the exact proven lifecycle and unchanged Runtime/Print bytes. Do not
# remove the existing Recovery lifecycle guard: this is a composition candidate.
$version='1.1.30'
Need ((Get-ExactSha $mp)-ceq'08c1d8092bdb34aea7667abc88bc73352014ac6c438a71789b5d40d701e3fb7c') 'BASE_PAYLOAD_PIN'
Need ((Get-ExactSha $cp)-ceq'ae39e3a5343f9289c8b370b768fe112d7bb73c006e850f94983399616ae93f57') 'BASE_COMPONENT_PIN'
$oldPins=@{'runtime'='514772f637aaee832c4f1e03ce3ecbf5dabad7c0e041863ed4d5da9f95ad28ca';'print-agent'='48b9e78c1d4786843625d9cb1e80e2377b76d7a2c2ae92b3db48809d959bb08e';'maintenance'='5d19ef53ff8d75cb1af66f75b496ba40dd83dadcd59871b5e95da9eff6281bad';'maintenance-update-engine'='2ca47985c0f493299cea68bad89b2b4e5ba8bd30f31d0ca1b926145baa8bd660';'maintenance-recovery-console'='6d3f6af078b8b7c484d03b32c5376891216c06f9ec038b12939ae26691508f69'}
foreach($row in $m.components){Need ((Get-ExactSha (Join-Path $shell $row.primary_path))-ceq$oldPins[$row.component_id] -and $row.primary_sha256-ceq$oldPins[$row.component_id]) 'BASE_COMPONENT_DRIFT'}
$pairPins=@{'maintenance'='357d2dfd9b40c3925a8143d1f476f476efed56a658125788794b9e3713170001';'maintenance-update-engine'='e781be1e8d4cd5c1d3036f11bf6f2d14a30b291e1dcd678667c1eda63db64a04'}
$proof=Get-Content (Join-Path $RecoveryDir 'RECOVERY-017-QA.json') -Raw|ConvertFrom-Json
Need ($proof.status-eq'PASS_BUILD_AND_EMPTY_STATE_READONLY_FALLBACK' -and $proof.version-eq'0.1.7') 'RECOVERY_QA_REQUIRED'
foreach($row in $m.components){
  $id=[string]$row.component_id
  if($pairPins.ContainsKey($id)){
    $input=Join-Path $PairDir ([IO.Path]::GetFileName($row.primary_path))
    Need ((Get-ExactSha $input)-ceq$pairPins[$id] -and ([Diagnostics.FileVersionInfo]::GetVersionInfo($input).FileVersion)-ceq'0.3.31.0') 'PAIR_PIN_OR_VERSION'
    Copy-Item $input (Join-Path $shell $row.primary_path) -Force
    $row.version='0.3.31';$row.primary_sha256=$pairPins[$id]
  }elseif($id-eq'maintenance-recovery-console'){
    $input=Join-Path $RecoveryDir 'SoknaMaintenanceRecoveryConsole.exe'
    Need ((Get-ExactSha $input)-ceq$proof.sha256) 'RECOVERY_PIN'
    Copy-Item $input (Join-Path $shell $row.primary_path) -Force
    $row.version='0.1.7';$row.primary_sha256=$proof.sha256
  }
  $cm=@($c.components|Where-Object component_id -eq $id)
  Need ($cm.Count-eq1) 'COMPONENT_MANIFEST_ID'
  $cm[0].version=$row.version
}
foreach($component in $c.components){foreach($dep in @($component.dependencies)){ $target=@($m.components|Where-Object component_id -eq $dep.component_id);Need ($target.Count-eq1) 'DEPENDENCY_ID';$dep.version=$target[0].version }}
$c.package_version=$version
$c|ConvertTo-Json -Depth 20|Set-Content (Join-Path $shell 'windows-services-component-manifest-v2.json') -Encoding UTF8
Set-Content (Join-Path $shell 'WINDOWS_SERVICES_VERSION.txt') $version -Encoding UTF8
Need ((Get-Content (Join-Path $RepoRoot 'packaging/windows/WINDOWS_SERVICES_VERSION.txt') -Raw).Trim()-ceq$version) 'TARGET_VERSION'
& (Join-Path $RepoRoot 'packaging/windows/scripts/build-setup-ui.ps1') -RepoRoot $RepoRoot -OutputPath (Join-Path $shell 'SoknaSetupUi.exe')
& (Join-Path $RepoRoot 'packaging/windows/scripts/build-setup-host.ps1') -RepoRoot $RepoRoot -OutputPath (Join-Path $shell 'SoknaSetupHost.exe')
foreach($n in @('SoknaSetupUi.exe','SoknaSetupHost.exe')){
  $p=Join-Path $shell $n
  Need (([Diagnostics.FileVersionInfo]::GetVersionInfo($p).FileVersion)-ceq($version+'.0')) 'SHELL_PE_VERSION'
}
$m.source_git_sha=$env:GITHUB_SHA;$m.package_version=$version
$changed=@()
foreach($row in $m.files){
  $p=Join-Path $shell $row.path
  $h=Get-ExactSha $p
  if($h-cne$before[$row.path]){$changed+=@($row.path)}
  $row.sha256=$h;$row.size=(Get-Item $p).Length
}
$allowed=@('_payload/maintenance/app/SoknaMaintenanceSupervisor.exe','_payload/maintenance/app/SoknaMaintenanceUpdateEngine.exe','_payload/maintenance/recovery/SoknaMaintenanceRecoveryConsole.exe','SoknaSetupUi.exe','SoknaSetupHost.exe','WINDOWS_SERVICES_VERSION.txt','windows-services-component-manifest-v2.json')
Need (@($changed|Where-Object{$_-notin$allowed}).Count-eq0) 'UNRELATED_PAYLOAD_CHANGED'
Need (@(Get-ChildItem $shell -File -Recurse).Count-eq$m.files.Count) 'UNEXPECTED_PAYLOAD_FILE'
$m|ConvertTo-Json -Depth 20|Set-Content (Join-Path $shell 'payload-manifest.json') -Encoding UTF8
CheckServicesAbsent
& (Join-Path $RepoRoot 'packaging/windows/scripts/build-installer-v4.ps1') -ShellPayloadRoot $shell -RepoRoot $RepoRoot
$out=Join-Path $RepoRoot 'packaging/windows/installer/out-v4'
$exe=Join-Path $out "SOKNA-Windows-Services-Setup-$version.exe"
Need (Test-Path $exe -PathType Leaf) 'NEW_INSTALLER_MISSING'
New-Item -ItemType Directory -Force $OutputRoot|Out-Null
Copy-Item $exe,$(Join-Path $out 'INSTALLER_BUILD.json'),$(Join-Path $shell 'payload-manifest.json'),$(Join-Path $shell 'windows-services-component-manifest-v2.json') $OutputRoot
Copy-Item (Join-Path $RecoveryDir 'RECOVERY-017-QA.json') $OutputRoot
[ordered]@{status='BUILT_QA_ONLY';version=$version;source_git_sha=$env:GITHUB_SHA;installer_sha256=(Get-ExactSha $exe);prior_shell_sha256=(Get-ExactSha $PriorExe);changed_files=$changed;runtime_print_exact=$true;maintenance_pair_exact=$true;recovery_existing_upgrade='NOT_RUN';native_component_activation='NOT_RUN';production_authorized=$false}|ConvertTo-Json -Depth 10|Set-Content (Join-Path $OutputRoot 'COMPOSITION-QA.json') -Encoding utf8NoBOM
