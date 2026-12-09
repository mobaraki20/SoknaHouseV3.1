param([Parameter(Mandatory)][string]$PriorExe,[Parameter(Mandatory)][string]$PriorIndex,[Parameter(Mandatory)][string]$PriorArtifactDir,[Parameter(Mandatory)][string]$RepoRoot,[Parameter(Mandatory)][string]$OutputRoot)
$ErrorActionPreference='Stop'
Set-StrictMode -Version Latest
if($env:GITHUB_ACTIONS-ne'true' -or $env:RUNNER_OS-ne'Windows'){throw 'DISPOSABLE_ONLY'}
function Get-ExactSha([string]$p){(Get-FileHash -LiteralPath $p -Algorithm SHA256).Hash.ToLowerInvariant()}
function Need([bool]$b,[string]$why){if(!$b){throw $why}}
function CheckServicesAbsent {
  Need (@(Get-Service -ErrorAction Stop|Where-Object{$_.Name-in@('SoknaRuntime','SoknaPrintWorker','SoknaMaintenanceSupervisor','SoknaApache','SoknaMariaDB')}).Count-eq0) 'REFUSE_EXISTING_SERVICES'
}
CheckServicesAbsent
Need (!(Test-Path (Join-Path ([Environment]::GetFolderPath('CommonApplicationData')) 'SOKNA'))) 'REFUSE_EXISTING_DATA'
Need ((Get-ExactSha $PriorExe)-ceq'4b16f5ef6c0b710d4f3039f425ac72ce5e57de54c12047901054d7cdeea7b415') 'PRIOR_SHELL_EXE_SHA'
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
# Exact prior build already includes the authorized first-provision contract.
# Its real SetupHost failed because Get-FileHash is unavailable in the lifecycle.
# Use the existing .NET SHA256 implementation, keeping all hash checks.
$version='1.1.29'
foreach($n in @('SoknaSetupUi.exe','SoknaSetupHost.exe')){
  $p=Join-Path $shell $n
  Need (([Diagnostics.FileVersionInfo]::GetVersionInfo($p).ProductVersion)-ceq$version) 'SHELL_PRODUCT_VERSION_MISMATCH'
  Need (([Diagnostics.FileVersionInfo]::GetVersionInfo($p).FileVersion)-ceq($version+'.0')) 'SHELL_FILE_VERSION_MISMATCH'
}
$coreScript=Join-Path $shell 'setup-windows-components-core-v5.ps1'
$k=[IO.File]::ReadAllText($coreScript)
Need ($k.Contains('function Test-FirstRecoveryInstall') -and $k.Contains('recovery_initial_provision_completed') -and $k.Contains('function Sha([string]$p)')) 'FIRST_PROVISION_CONTRACT_DRIFT'
$old='    $hash=(Get-FileHash -LiteralPath $_.FullName -Algorithm SHA256).Hash.ToLowerInvariant()'
$new='    $hash=Sha $_.FullName;if($hash-notmatch''^[a-f0-9]{64}$''){throw ''OWNED_TREE_FILE_HASH_MISSING''}'
Need (([regex]::Matches($k,[regex]::Escape($old))).Count-eq1) 'OWNED_TREE_HASH_ANCHOR_DRIFT'
$k=$k.Replace($old,$new)
Need (!$k.Contains('Get-FileHash')) 'UNAVAILABLE_HASH_COMMAND_REMAINS'
# A failed first provision must not leave the empty directory created by this
# transaction and thereby block a legitimate retry. Never delete nonempty roots.
$old=';$rb=Rollback;Finish ''failed'' 2 $msg $rb $false $failedId $failedStage;'
$new=';$rb=Rollback;if($firstRecoveryProvision-and$rb-and(Test-Path -LiteralPath $maintRoot -PathType Container)){try{if((Get-Item -LiteralPath $maintRoot -Force).Attributes-band[IO.FileAttributes]::ReparsePoint){throw ''RECOVERY_ROLLBACK_ROOT_REPARSE''};[IO.Directory]::Delete($maintRoot,$false);Event ''initial_recovery_empty_root_removed'' ''completed''}catch{$rb=$false;Event ''initial_recovery_empty_root_cleanup'' ''failed'' @{error=(Safe $_.Exception.Message)}}};Finish ''failed'' 2 $msg $rb $false $failedId $failedStage;'
Need (([regex]::Matches($k,[regex]::Escape($old))).Count-eq1) 'RECOVERY_ROLLBACK_ANCHOR_DRIFT'
$k=$k.Replace($old,$new)
[IO.File]::WriteAllText($coreScript,$k,(New-Object Text.UTF8Encoding($true)))
$tokens=$null;$errors=$null
[void][System.Management.Automation.Language.Parser]::ParseFile($coreScript,[ref]$tokens,[ref]$errors)
Need (@($errors).Count-eq0) 'LIFECYCLE_PARSE_FAILED'
# No change to the five component binaries or Host; all are checked again.
$pins=@{'runtime'='514772f637aaee832c4f1e03ce3ecbf5dabad7c0e041863ed4d5da9f95ad28ca';'print-agent'='48b9e78c1d4786843625d9cb1e80e2377b76d7a2c2ae92b3db48809d959bb08e';'maintenance'='5d19ef53ff8d75cb1af66f75b496ba40dd83dadcd59871b5e95da9eff6281bad';'maintenance-update-engine'='2ca47985c0f493299cea68bad89b2b4e5ba8bd30f31d0ca1b926145baa8bd660';'maintenance-recovery-console'='6d3f6af078b8b7c484d03b32c5376891216c06f9ec038b12939ae26691508f69'}
foreach($row in $m.components){Need ((Get-ExactSha (Join-Path $shell $row.primary_path))-ceq$pins[$row.component_id] -and $row.primary_sha256-ceq$pins[$row.component_id]) 'UNCHANGED_COMPONENT_DRIFT'}
$m.source_git_sha=$env:GITHUB_SHA
$changed=@()
foreach($row in $m.files){
  $p=Join-Path $shell $row.path
  $h=Get-ExactSha $p
  if($h-cne$before[$row.path]){$changed+=@($row.path)}
  $row.sha256=$h;$row.size=(Get-Item $p).Length
}
$expected=@('setup-windows-components-core-v5.ps1')
Need ($changed.Count-eq1 -and @($changed|Where-Object{$_-notin$expected}).Count-eq0) 'UNRELATED_SHELL_PAYLOAD_CHANGED'
$m|ConvertTo-Json -Depth 20|Set-Content (Join-Path $shell 'payload-manifest.json') -Encoding UTF8
# Call the existing full Windows Services builder, never republish a component.
Set-Content (Join-Path $RepoRoot 'packaging/windows/WINDOWS_SERVICES_VERSION.txt') $version -Encoding UTF8
& (Join-Path $RepoRoot 'packaging/windows/scripts/build-installer-v4.ps1') -ShellPayloadRoot $shell -RepoRoot $RepoRoot
Need ($LASTEXITCODE-eq0) 'EXISTING_BUILDER_FAILED'
$out=Join-Path $RepoRoot 'packaging/windows/installer/out-v4'
$exe=Join-Path $out "SOKNA-Windows-Services-Setup-$version.exe"
Need (Test-Path $exe -PathType Leaf) 'CLEAN_SERVICES_SETUP_MISSING'
New-Item -ItemType Directory -Force $OutputRoot|Out-Null
Copy-Item $exe $OutputRoot
Copy-Item (Join-Path $out 'INSTALLER_BUILD.json') $OutputRoot
Copy-Item (Join-Path $shell 'payload-manifest.json') $OutputRoot
Copy-Item (Join-Path $shell 'windows-services-component-manifest-v2.json') $OutputRoot
@{status='BUILT_QA_ONLY';source_prior_installer_sha256=(Get-ExactSha $PriorExe);source_prior_index_sha256=(Get-ExactSha $PriorIndex);output_installer_sha256=(Get-ExactSha $exe);changed_payload_files=$changed;unchanged_payload_files=$before.Count-$changed.Count;unchanged_component_sha256=$pins;initial_recovery_provision_contract=$true;owned_tree_sha256_uses_existing_stream_hash=$true;initial_empty_root_rollback_cleanup=$true;shell_pe_identity_verified=$true;ui_product_version=$version;host_product_version=$version;prior_rejected_candidate_sha256='4b16f5ef6c0b710d4f3039f425ac72ce5e57de54c12047901054d7cdeea7b415';component_activation_tested=$false;production_authorized=$false}|ConvertTo-Json -Depth 10|Set-Content (Join-Path $OutputRoot 'CLEAN-SHELL-BUILD-QA.json') -Encoding UTF8
