param([Parameter(Mandatory)][string]$ExactDir,[switch]$ExportPrintOrigin,[switch]$Candidate1131,[switch]$Runtime106Origin,[switch]$R26CoreOrigin)
$Version=if($R26CoreOrigin){'1.1.34'}elseif($Runtime106Origin){'1.1.19'}elseif($Candidate1131){'1.1.31'}else{'1.1.30'}
$ExpectedExe=if($R26CoreOrigin){'8c489d93265b45640a099789c83a7fd4d91b0aa5125e36151070d9bc82fdf545'}elseif($Runtime106Origin){'b16920b8d37261266db9f55e36cf45cafcd77be63b34945d95a6a3d3cfe35442'}elseif($Candidate1131){'334bca1098c542cf364883afb35c3da84d3ee7b849e76a41846b770109c3bd9d'}else{'1ee2e8aa52cb42dc7f2e5c0976c74e67f63e7ed7758a85ba91d2cd0d149fe8da'}
$ExpectedCore=if($R26CoreOrigin){'72fbeda1b5734e082b6fb637ae01f88b66ab12b2519bb91182e507803ef43b1e'}elseif($Candidate1131){'f9432e052458b61a700075412bb21243e8db924abd075044f10a310e09027960'}else{'f8d6cbe1c5a72a0eaffa6a31a69d690c0bdbb8d74382fac57280bd4a2e04db2e'}
if($R26CoreOrigin-and($Runtime106Origin-or$Candidate1131-or$ExportPrintOrigin)){throw 'R26_ORIGIN_MODE_CONFLICT'}
if($Candidate1131-and$ExportPrintOrigin){throw 'ORIGIN_EXPORT_1130_ONLY'}
$ExactExe=Join-Path $ExactDir ("SOKNA-Windows-Services-Setup-"+$Version+".exe")
$ExactIndex=Join-Path $ExactDir $(if($Runtime106Origin){'artifact-index.json'}else{'INSTALLER_BUILD.json'})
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
Need ((Get-ExactSha $ExactExe)-ceq$ExpectedExe) 'PRIOR_SHELL_EXE_SHA'
$idx=Get-Content $ExactIndex -Raw|ConvertFrom-Json
if($Runtime106Origin){
  Need (!$Candidate1131 -and !$ExportPrintOrigin -and (Get-ExactSha $ExactIndex)-ceq'3472f6de4f9c400d1411d65e8691384937a1fd78e12586e00a11f0406991b984') 'RUNTIME106_INDEX_PIN'
  Need ($idx.format-ceq'sokna-windows-release-index-v2' -and $idx.source_commit-ceq'82f4f8d68695534e3660ec98448e5b041f69df54' -and $idx.package_version-ceq'1.1.19' -and $idx.runtime.version-ceq'1.0.6' -and $idx.windows_services.sha256-ceq$ExpectedExe) 'RUNTIME106_INDEX_IDENTITY'
}else{
  Need ($idx.package_version-eq$Version -and $idx.distributable_sha256-ceq(Get-ExactSha $ExactExe)) 'PRIOR_SHELL_INDEX'
}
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
if($Runtime106Origin){
  Need ((Get-ExactSha $mp)-ceq'7673b9aa627048df385cc3292c5d66604aebe79e08b2d56f65a444d070a614ff' -and (Get-ExactSha $cp)-ceq'bef5d0fe472a6a0787688b4900a20721cd415692d40facc579cb7d9b5c9db2fb') 'RUNTIME106_PACKED_MANIFEST_PIN'
}else{
  Need ((Get-ExactSha $mp)-ceq$idx.shell_manifest_sha256 -and (Get-ExactSha $mp)-ceq(Get-ExactSha (Join-Path $ExactDir 'payload-manifest.json')) -and (Get-ExactSha $cp)-ceq(Get-ExactSha (Join-Path $ExactDir 'windows-services-component-manifest-v2.json'))) 'PUBLISHED_SHELL_MANIFEST_DRIFT'
}
$m=Get-Content $mp -Raw|ConvertFrom-Json
$c=Get-Content $cp -Raw|ConvertFrom-Json
Need ($m.format-eq'sokna-windows-services-shell-v3' -and $m.package_version-eq$Version -and $c.package_version-eq$Version) 'PUBLISHED_SHELL_CONTRACT'
if($R26CoreOrigin){Need ((Get-ExactSha $mp)-ceq'e7dc5ac82432509fd94e8c70d2d686719fecf45baa7fd9eba182931d66236300' -and $idx.source_git_sha-ceq'3757aada8a3254a188dba0fe55772c8a7cdcb3c5') 'R26_EXACT_CORE_SOURCE'}

$out=Join-Path $env:RUNNER_TEMP 'c51-exact-core-audit';New-Item $out -ItemType Directory|Out-Null
if($Runtime106Origin){
  $component=@($c.components|Where-Object component_id -eq 'runtime')
  Need ($component.Count-eq1 -and $component[0].version-ceq'1.0.6' -and $component[0].payload_primary-ceq'_payload/runtime/SoknaRuntimeService.exe') 'RUNTIME106_COMPONENT_IDENTITY'
  $row=@($m.files|Where-Object path -eq '_payload/runtime/SoknaRuntimeService.exe')
  Need ($row.Count-eq1) 'RUNTIME106_PRIMARY_COUNT'
  $src=Join-Path $original $row[0].path
  $sha=Get-ExactSha $src
  Need ($sha-ceq$row[0].sha256 -and (Get-Item $src).Length-eq[long]$row[0].size -and ((Get-Item $src -Force).Attributes-band[IO.FileAttributes]::ReparsePoint)-eq0) 'RUNTIME106_PRIMARY_HASH'
  $accepted=@('26deed62524278fa93a9a576d958f9177fe97c878b75829a8dc93a1440955afd','8e05a5deee806bc89cf8f1e8ec1b642d1acf6fae37da12ab0ecb78467132d1f3','7b071b71bcd38c2abcb26bceaf0a3593f2acb1dfbebf2599117aca6d9ce7e456')
  # The target accepted_installed_sha256 list authorizes KEEP, not UPDATE.
  # An exact older released payload is independently pinned by its source
  # manifest and must actually report the older PE version.
  $fileVersion=[Diagnostics.FileVersionInfo]::GetVersionInfo($src).FileVersion
  Need ($fileVersion-match'^1\.0\.6(?:\.0)?$' -and $sha-cne'514772f637aaee832c4f1e03ce3ecbf5dabad7c0e041863ed4d5da9f95ad28ca') 'RUNTIME106_DISTINCT_OLDER_VERSION'
  Write-Host ('RUNTIME106_ORIGIN_VERIFIED '+$sha+' fileVersion='+$fileVersion+' keepFingerprint='+($sha-in$accepted))
  CheckServicesAbsent
  Copy-Item $src (Join-Path $out 'SoknaRuntimeService.exe')
  Copy-Item $mp,$cp,$ExactIndex $out
  [ordered]@{status='EXACT_HISTORICAL_RUNTIME_106_ORIGIN_NOT_INSTALL';source_repo='mobaraki20/SoknaCafeV3';source_commit=$idx.source_commit;source_run_id=39534074096;source_artifact_id=12316872552;installer_sha256=$ExpectedExe;runtime_version='1.0.6';runtime_sha256=$sha;runtime_size=(Get-Item $src).Length;shell_manifest_sha256=(Get-ExactSha $mp);component_manifest_sha256=(Get-ExactSha $cp);target_accepted_keep_fingerprint=($sha-in$accepted);file_version=$fileVersion;native_services_mutated=$false;production_authorized=$false}|ConvertTo-Json -Depth 4|Set-Content "$out/runtime-origin-receipt.json" -Encoding utf8NoBOM
  Write-Host ('PASS_F09_EXACT_HISTORICAL_RUNTIME_106 '+$sha)
  exit 0
}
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
[ordered]@{status=('EXACT_'+$Version.Replace('.','')+'_ELEVATED_CORE_ACQUIRED');installer_sha256=(Get-ExactSha $ExactExe);core_sha256=(Get-ExactSha $corePath);functions=$functions;native_services_mutated=$false;production_authorized=$false}|ConvertTo-Json -Depth 4|Set-Content "$out/audit-receipt.json" -Encoding utf8

if($ExportPrintOrigin){
  Need ((Get-ExactSha $mp)-ceq'a5bfe870e2134a909b48c450414c245f5f00c0c1747d3740782de31842ec875a') 'EXACT_1130_MANIFEST_PIN'
  $origin=Join-Path $PWD 'origin'
  Need (!(Test-Path $origin)) 'ORIGIN_ALREADY_EXISTS'
  $payload=Join-Path $origin 'payload'
  New-Item $payload -ItemType Directory -Force|Out-Null
  $prefix='_payload/print-worker/'
  $rows=@($m.files|Where-Object{([string]$_.path).StartsWith($prefix,[StringComparison]::Ordinal)})
  Need ($rows.Count-eq9) 'EXACT_PRINT_ORIGIN_COUNT'
  $files=@(foreach($row in $rows){
    $rel=([string]$row.path).Substring($prefix.Length)
    Need ($rel-match'^(component-manifest\.json|(Service|Worker)/[a-zA-Z0-9._/-]+)$' -and $rel-notmatch '(^|/)\.\.?(/|$)|//') 'PRINT_ORIGIN_PATH'
    $src=Join-Path $original $row.path
    Need ((Get-ExactSha $src)-ceq$row.sha256 -and (Get-Item $src).Length-eq[long]$row.size) 'PRINT_ORIGIN_PIN'
    $dst=Join-Path $payload $rel
    New-Item -ItemType Directory -Force (Split-Path $dst -Parent)|Out-Null
    Copy-Item $src $dst
    [ordered]@{path=$rel;sha256=$row.sha256;size=[long]$row.size}
  })
  [ordered]@{status='EXACT_1130_CONTROLLED_BASELINE';version='6.2.11';source=$m.source_git_sha;installer_sha256=(Get-ExactSha $ExactExe);shell_manifest_sha256=(Get-ExactSha $mp);field_host_verified=$false;files=$files}|ConvertTo-Json -Depth 8|Set-Content "$origin/origin.json" -Encoding utf8NoBOM
}
