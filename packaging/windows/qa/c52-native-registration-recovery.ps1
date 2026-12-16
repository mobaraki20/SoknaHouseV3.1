param([Parameter(Mandatory)][string]$ExactDir)
$Version='1.1.32'
$ExpectedCore='f9432e052458b61a700075412bb21243e8db924abd075044f10a310e09027960'
$ExactExe=Join-Path $ExactDir ("SOKNA-Windows-Services-Setup-"+$Version+".exe")
$ExactIndex=Join-Path $ExactDir 'INSTALLER_BUILD.json'
$composition=Get-Content (Join-Path $ExactDir 'COMPOSITION-QA.json') -Raw|ConvertFrom-Json
if($composition.source-cne'd1e30c20e4c0c171d3dec0254ca8043b0affd269' -or $composition.status-ne'QA_CANDIDATE_NOT_INSTALL' -or !$composition.all_component_binaries_exact -or !$composition.core_unchanged -or $composition.production_authorized){throw 'EXACT_C52_PRODUCER'}
$ExpectedExe=$composition.installer_sha256
if($ExpectedExe-notmatch'^[a-f0-9]{64}$'){throw 'EXACT_C52_EXE_PIN'}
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
$original=Join-Path ([Environment]::GetFolderPath('ProgramFiles')) 'SOKNA Windows Services'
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
$data=Join-Path ([Environment]::GetFolderPath('CommonApplicationData')) 'SOKNA'
# C51 Inno setup already made only its own setup markers in this lab.
Need (@(Get-ChildItem -LiteralPath $data -Directory|Where-Object Name -ne 'setup').Count-eq0) 'FIXTURE_UNEXPECTED_DATA'
& icacls.exe $data /inheritance:r /grant:r '*S-1-5-18:(OI)(CI)F' '*S-1-5-32-544:(OI)(CI)F' /T|Out-Null
Need ($LASTEXITCODE-eq0) 'FIXTURE_ACL_PROTECT'
New-Item (Join-Path $data 'setup'),(Join-Path $data 'runtime\state'),(Join-Path $data 'print-worker\work'),(Join-Path $data 'Maintenance\secrets') -ItemType Directory -Force|Out-Null
[ordered]@{format='sokna-windows-services-install-state-v2';package_owner='windows-services-packaging';package_version='1.1.31';install_root=$original;data_root=$data;paired=$true;local_base_url='http://127.0.0.1:18080/';paired_at_utc='2026-12-15T00:00:00Z';pairing_lifecycle='independent-v1';runtime_service='SoknaRuntime';print_service='SoknaPrintWorker';maintenance_service='SoknaMaintenanceSupervisor'}|ConvertTo-Json|Set-Content (Join-Path $data 'setup\windows-services-state.json') -Encoding utf8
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
foreach($base in @($original,$data)){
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
# Execute only the exact candidate's read-only preflight definitions in the
# same Windows PowerShell edition as SetupHost; do not enter mutation/rollback.
$scriptPath=Join-Path $original 'recover-retained-windows-services.ps1'
$source=Get-Content -LiteralPath $scriptPath -Raw
$cut=$source.IndexOf('$mutex=[Threading.Mutex]::new')
Need ($cut-gt0) 'READONLY_PROBE_ANCHOR'
$probe=Join-Path $original 'c52-lab-readonly-preflight.ps1'
$probeTx=Join-Path $data 'Installer\logs\c52-readonly'
New-Item $probeTx -ItemType Directory -Force|Out-Null
$probePlan=Join-Path $probeTx 'plan.json'
[ordered]@{format='sokna-windows-install-plan-v3';schema_version=3;mode='rebind';install_root=$original;shell_root=$original;data_root=$data;transaction_id='c52-readonly';correlation_id='c52-readonly';components=@('runtime','print-agent','maintenance','maintenance-update-engine','maintenance-recovery-console'|ForEach-Object{[ordered]@{component_id=$_;action='KEEP'}})}|ConvertTo-Json -Depth 6|Set-Content $probePlan -Encoding utf8
$source.Substring(0,$cut)+@'

try {
 AssertTree
 AssertState
 Write-Output 'READONLY_PREFLIGHT_PASS'
}catch{
 Write-Output ('READONLY_EXCEPTION_TYPE='+$_.Exception.GetType().FullName)
 Write-Output ('READONLY_EXCEPTION_MESSAGE='+$_.Exception.Message)
 Write-Output ('READONLY_LINE='+$_.InvocationInfo.ScriptLineNumber)
 Write-Output ('READONLY_STACK='+$_.ScriptStackTrace)
 exit 44
}
'@|Set-Content -LiteralPath $probe -Encoding utf8
try{
 $output=& "$env:SystemRoot\System32\WindowsPowerShell\v1.0\powershell.exe" -NoLogo -NoProfile -File $probe -PlanFile $probePlan 2>&1
 $exit=$LASTEXITCODE
 $output|Out-String|Set-Content "$proof/read-only-diagnostic.txt" -Encoding utf8
 $output|Write-Host
 Need ($exit-eq0) 'READONLY_PREFLIGHT_DIAGNOSTIC_FAILED'
}finally{Remove-Item -LiteralPath $probe -Force;Remove-Item -LiteralPath $probeTx -Recurse -Force}
# A disposable negative-only diagnostic: exact script with one additional
# diagnostic write in its catch; all product validation and mutation code
# remains identical. This is diagnostic only, never acceptance evidence.
$diag=Join-Path $original 'c52-lab-diagnostic-recovery.ps1'
$diagSource=$source.Replace('$code=[string]$_.Exception.Message', '$code=[string]$_.Exception.Message;[IO.File]::WriteAllText((Join-Path $tx "diagnostic-error.txt"),($_.Exception.GetType().FullName+"`n"+$_.Exception.Message+"`n"+$_.ScriptStackTrace))')
Need ($diagSource-cne$source) 'DIAGNOSTIC_CATCH_ANCHOR'
$diagTx=Join-Path $data 'Installer\logs\c52-negative-diagnostic'
New-Item $diagTx -ItemType Directory -Force|Out-Null
$diagPlan=Join-Path $diagTx 'plan.json'
[ordered]@{format='sokna-windows-install-plan-v3';schema_version=3;mode='rebind';install_root=$original;shell_root=$original;data_root=$data;transaction_id='c52-negative-diagnostic';correlation_id='c52-negative-diagnostic';components=@('runtime','print-agent','maintenance','maintenance-update-engine','maintenance-recovery-console'|ForEach-Object{[ordered]@{component_id=$_;action='KEEP'}})}|ConvertTo-Json -Depth 6|Set-Content $diagPlan -Encoding utf8
# The extra file must fail the full tree gate even before the plan is read.
$extra=Join-Path $original 'PrintAgent\Worker\c52-diagnostic-extra.dat'
[IO.File]::WriteAllText($extra,'disposable diagnostic only')
[IO.File]::WriteAllText($diag,$diagSource,[Text.UTF8Encoding]::new($true))
try{
 $saved=$ErrorActionPreference;$ErrorActionPreference='Continue'
 try{& "$env:SystemRoot\System32\WindowsPowerShell\v1.0\powershell.exe" -NoLogo -NoProfile -File $diag -PlanFile $diagPlan 2>&1|Out-String|Write-Host;$diagExit=$LASTEXITCODE}finally{$ErrorActionPreference=$saved}
 Need ($diagExit-ne0) 'DIAGNOSTIC_UNEXPECTED_SUCCESS'
 CheckServicesAbsent
 if(Test-Path (Join-Path $diagTx 'diagnostic-error.txt')){
  Copy-Item (Join-Path $diagTx 'diagnostic-error.txt') "$proof/full-negative-diagnostic.txt"
  Get-Content "$proof/full-negative-diagnostic.txt"|Write-Host
 }else{throw 'DIAGNOSTIC_ERROR_MISSING'}
}finally{Remove-Item -LiteralPath $extra,$diag -Force;Remove-Item -LiteralPath $diagTx -Recurse -Force}
CheckServicesAbsent
$env:C52_EXACT_INSTALLER_SHA=$ExpectedExe
$env:C52_FIXTURE_INSTALL=$original
$env:C52_FIXTURE_DATA=$data
python ./packaging/windows/qa/c52-native-registration-recovery.py
Need ($LASTEXITCODE-eq0) 'C52_NATIVE_REGISTRATION_RECOVERY_FAILED'
