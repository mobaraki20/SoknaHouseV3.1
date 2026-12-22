param([Parameter(Mandatory)][string]$ExactDir)
$f09=$env:SOKNA_F09_REBIND-eq'YES'
$Version=if($f09){'1.1.34'}else{'1.1.33'}
$ExpectedCore=if($f09){'2e6ba88e8325f6e064c725ea05830ca2fe61b75c4e5ef958349cbe78c7a91095'}else{'f9432e052458b61a700075412bb21243e8db924abd075044f10a310e09027960'}
$ExactExe=Join-Path $ExactDir ("SOKNA-Windows-Services-Setup-"+$Version+".exe")
$ExactIndex=Join-Path $ExactDir 'INSTALLER_BUILD.json'
$composition=Get-Content (Join-Path $ExactDir 'COMPOSITION-QA.json') -Raw|ConvertFrom-Json
$sameRun=$f09-and$env:SOKNA_F09_SAME_RUN-eq'YES'
$expectedSource=if($sameRun){$env:GITHUB_SHA}elseif($f09){'6122850a41df0062cce33e3a097844cdbebed9a6'}else{'bf5f3a65575eeaef259b1cf134249911b8208a8f'}
if($composition.source-cne$expectedSource -or $composition.status-ne'QA_CANDIDATE_NOT_INSTALL' -or !$composition.all_component_binaries_exact -or $composition.core_unchanged-eq$f09 -or $composition.production_authorized){throw 'EXACT_C52_PRODUCER'}
$ExpectedExe=$composition.installer_sha256
$requiredExe=if($sameRun){$ExpectedExe}elseif($f09){'d548f250a16b215bb43a43da2b219b9eb7b5b5ccf52aa2ec7219ed8e4f32685b'}else{'80588aa66a9d14b78eea9afa3653b7a58665d8001836313d55b22d534441af94'}
if($ExpectedExe-cne$requiredExe){throw 'EXACT_C52_EXE_PIN'}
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
if($sameRun){
 Need ($idx.source_git_sha-ceq$env:GITHUB_SHA-and$ExpectedExe-match'^[a-f0-9]{64}$'-and$composition.core_sha256-ceq$ExpectedCore) 'F09_SAME_RUN_SOURCE_PIN'
 $manifest=Get-Content (Join-Path $ExactDir 'payload-manifest.json') -Raw|ConvertFrom-Json
 $recover=@($manifest.files|Where-Object path -eq 'recover-retained-windows-services.ps1')
 Need ($manifest.source_git_sha-ceq$env:GITHUB_SHA-and$recover.Count-eq1-and$recover[0].sha256-ceq(Get-ExactSha (Join-Path $PWD 'packaging/windows/scripts/recover-retained-windows-services.ps1'))) 'F09_SAME_RUN_RECOVERY_SCRIPT_PIN'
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
$original=Join-Path ([Environment]::GetFolderPath('ProgramFiles')) $(if($f09){'SOKNA F09 Custom Program'}else{'SOKNA Windows Services'})
Need (!(Test-Path $original)) 'REFUSE_EXISTING_INSTALL_ROOT'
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


# Exact final installer shell was installed by its own Inno core. Populate
# only the disposable retained-component/data fixture; never a live host.
foreach($r in $m.files){
 $rel=[string]$r.path
 Need ($rel-notmatch '(^/|\\|(^|/)\.\.(/|$)|:)') 'MANIFEST_PATH'
 $f=Join-Path $original $rel
 Need ((Get-ExactSha $f)-ceq$r.sha256 -and (Get-Item $f).Length-eq[long]$r.size) 'FINAL_PAYLOAD_MISMATCH'
}
$trees=@{
 '_payload/runtime'='Runtime'
 '_payload/print-worker'='PrintAgent'
 '_payload/maintenance/app'='Maintenance/App'
 '_payload/maintenance/recovery'='Maintenance/Recovery'
}
foreach($prefix in $trees.Keys){
 $dest=Join-Path $original $trees[$prefix]
 Need (!(Test-Path $dest)) 'FIXTURE_COMPONENT_EXISTS'
 New-Item $dest -ItemType Directory -Force|Out-Null
 Copy-Item (Join-Path $original ($prefix+'/*')) $dest -Recurse
}
$data=Join-Path ([Environment]::GetFolderPath('CommonApplicationData')) $(if($f09){'SOKNA F09 Custom Data'}else{'SOKNA'})
if($f09){
 Need (!(Test-Path $data)) 'F09_CUSTOM_DATA_EXISTS'
 New-Item $data -ItemType Directory|Out-Null
 $key='HKLM:\SOFTWARE\Sokna\Local\PrintWorker'
 Need (!(Test-Path $key)) 'F09_PRINT_REGISTRY_EXISTS'
 New-Item $key -Force|Out-Null
 New-ItemProperty $key -Name DataRoot -Value (Join-Path $data 'print-worker') -PropertyType String|Out-Null
}
# C51 Inno setup already made only its own setup markers in this lab.
Need (@(Get-ChildItem -LiteralPath $data -Directory|Where-Object Name -ne 'setup').Count-eq0) 'FIXTURE_UNEXPECTED_DATA'
& icacls.exe $data /inheritance:r /grant:r '*S-1-5-18:(OI)(CI)F' '*S-1-5-32-544:(OI)(CI)F' /T|Out-Null
Need ($LASTEXITCODE-eq0) 'FIXTURE_ACL_PROTECT'
New-Item (Join-Path $data 'setup'),(Join-Path $data 'runtime\state'),(Join-Path $data 'print-worker\work'),(Join-Path $data 'Maintenance\secrets') -ItemType Directory -Force|Out-Null
[ordered]@{format='sokna-windows-services-install-state-v2';package_owner='windows-services-packaging';package_version=$Version;install_root=$original;data_root=$data;paired=$true;local_base_url='http://127.0.0.1:18080/';paired_at_utc='2026-12-15T00:00:00Z';pairing_lifecycle='independent-v1';runtime_service='SoknaRuntime';print_service='SoknaPrintWorker';maintenance_service='SoknaMaintenanceSupervisor'}|ConvertTo-Json|Set-Content (Join-Path $data 'setup\windows-services-state.json') -Encoding utf8
# Synthetic pairing state is intentionally not an actual Local connection.
# It verifies byte preservation and that registration-only does not activate.
[ordered]@{contractVersion=1;instanceId='runtime-c52-retained-fixture';dataRoot=(Join-Path $data 'runtime\state');healthPort=17621;runtimeTokenFile=(Join-Path $data 'runtime\runtime-token.private');localTokenFile=(Join-Path $data 'runtime\local-token.private');localBaseUrl='http://127.0.0.1:18080/';printAgentServiceName='SoknaPrintWorker';supervisePrintAgent=$true;triggers=@()}|ConvertTo-Json -Depth 6|Set-Content (Join-Path $data 'runtime\runtime-config.json') -Encoding utf8
foreach($n in @('runtime-token.private','local-token.private')){
 [IO.File]::WriteAllText((Join-Path $data ('runtime\'+$n)),('synthetic-'+[guid]::NewGuid().ToString('N')))
}
foreach($n in @('web-adapter.key','recovery-console.key','engine-delegation.key')){
 $bytes=New-Object byte[] 32;$rng=[Security.Cryptography.RandomNumberGenerator]::Create();try{$rng.GetBytes($bytes)}finally{$rng.Dispose()}
 [IO.File]::WriteAllText((Join-Path $data ('Maintenance\secrets\'+$n)),[Convert]::ToBase64String($bytes))
}
'{"server_base_url":"http://127.0.0.1:18080/","agent_name":"synthetic-retained","local_bridge_enabled":false}'|Set-Content (Join-Path $data 'print-worker\config.json') -Encoding utf8
[IO.File]::WriteAllBytes((Join-Path $data 'print-worker\secret.dat'),[Text.Encoding]::UTF8.GetBytes('synthetic opaque old machine ciphertext witness'))
[IO.File]::WriteAllText((Join-Path $data 'print-worker\work\retained.dat'),'synthetic work witness')
python -c "import sqlite3,sys; c=sqlite3.connect(sys.argv[1]); c.execute('create table local_jobs(attempt_id integer primary key,state text,local_receipt_id text)'); c.execute('insert into local_jobs values(991,?,?)',('Reserved','synthetic-retained-receipt'));c.commit();c.close()" (Join-Path $data 'print-worker\queue.db')
Need ($LASTEXITCODE-eq0) 'SYNTHETIC_QUEUE_FIXTURE'
# Only the disposable fixture's own roots; never change system ancestors.
$trustedIds=@('S-1-5-18','S-1-5-32-544',[Security.Principal.WindowsIdentity]::GetCurrent().User.Value)
# F09 now tests natural Program Files servicing inheritance from the actual
# installer. Retain that program DACL; only the synthetic data root is private.
if($f09){
 $acl=Get-Acl -LiteralPath $original
 $servicing='S-1-5-80-956008885-3418522649-1831038044-1853292631-2271478464'
 $inherited=@($acl.GetAccessRules($false,$true,[Security.Principal.SecurityIdentifier])|Where-Object{$_.IdentityReference.Value-eq$servicing-and$_.IsInherited-and$_.AccessControlType-eq'Allow'-and($_.FileSystemRights-band[Security.AccessControl.FileSystemRights]::WriteData)})
 Need ($inherited.Count-gt0) 'F09_NATURAL_SERVICING_ACE_MISSING'
}
$fixturePrivateRoots=if($f09){@($data)}else{@($original,$data)}
foreach($base in $fixturePrivateRoots){
 $acl=Get-Acl -LiteralPath $base
 $acl.SetAccessRuleProtection($true,$false)
 foreach($rule in @($acl.Access)){[void]$acl.RemoveAccessRuleSpecific($rule)}
 foreach($id in $trustedIds){
  $sid=[Security.Principal.SecurityIdentifier]::new($id)
  $rule=[Security.AccessControl.FileSystemAccessRule]::new($sid,'FullControl','ContainerInherit,ObjectInherit','None','Allow')
  $acl.AddAccessRule($rule)
 }
 Set-Acl -LiteralPath $base -AclObject $acl
 foreach($item in Get-ChildItem -LiteralPath $base -Recurse -Force){
  $acl=Get-Acl -LiteralPath $item.FullName
  $acl.SetAccessRuleProtection($false,$false)
  foreach($rule in @($acl.Access|Where-Object {!$_.IsInherited})){[void]$acl.RemoveAccessRuleSpecific($rule)}
  Set-Acl -LiteralPath $item.FullName -AclObject $acl
 }
}
# Read-only diagnostic of every relevant ACL; do not alter ancestors.
$diagnostic=@()
$paths=@($original,$data)+@(Get-ChildItem -LiteralPath $original -Recurse -Force|ForEach-Object FullName)+@(Get-ChildItem -LiteralPath $data -Recurse -Force|ForEach-Object FullName)
foreach($base in @($original,$data)){
 for($q=Split-Path -Parent $base;$q;){$paths+=@($q);$next=Split-Path -Parent $q;if(!$next-or$next-eq$q){break};$q=$next}
}
foreach($q in $paths|Select-Object -Unique){
 $acl=Get-Acl -LiteralPath $q
 $diagnostic+=@([ordered]@{path=$q;owner=$acl.Owner;rules=@($acl.GetAccessRules($true,$true,[Security.Principal.SecurityIdentifier])|ForEach-Object{[ordered]@{sid=$_.IdentityReference.Value;rights=[string]$_.FileSystemRights;type=[string]$_.AccessControlType;propagation=[string]$_.PropagationFlags;inherited=$_.IsInherited}})})
}
$proof=Join-Path $env:RUNNER_TEMP 'c52-native-rebind-proof'
New-Item $proof -ItemType Directory -Force|Out-Null
$diagnostic|ConvertTo-Json -Depth 8|Set-Content "$proof/fixture-acls.json" -Encoding utf8
CheckServicesAbsent
$env:C52_EXACT_INSTALLER_SHA=$ExpectedExe
$env:C52_FIXTURE_INSTALL=$original
$env:C52_FIXTURE_DATA=$data
python ./packaging/windows/qa/c52-native-registration-recovery.py
Need ($LASTEXITCODE-eq0) 'C52_NATIVE_REGISTRATION_RECOVERY_FAILED'
