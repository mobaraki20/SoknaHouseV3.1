param([Parameter(Mandatory)][string]$ExactDir,[switch]$ExportPrintOrigin,[switch]$Candidate1131)
$Version=if($Candidate1131){'1.1.31'}else{'1.1.30'}
$ExpectedExe=if($Candidate1131){'334bca1098c542cf364883afb35c3da84d3ee7b849e76a41846b770109c3bd9d'}else{'1ee2e8aa52cb42dc7f2e5c0976c74e67f63e7ed7758a85ba91d2cd0d149fe8da'}
$ExpectedCore=if($Candidate1131){'f9432e052458b61a700075412bb21243e8db924abd075044f10a310e09027960'}else{'f8d6cbe1c5a72a0eaffa6a31a69d690c0bdbb8d74382fac57280bd4a2e04db2e'}
if($Candidate1131-and$ExportPrintOrigin){throw 'ORIGIN_EXPORT_1130_ONLY'}
$ExactExe=Join-Path $ExactDir ("SOKNA-Windows-Services-Setup-"+$Version+".exe")
$ExactIndex=Join-Path $ExactDir 'INSTALLER_BUILD.json'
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
