param([Parameter(Mandatory)][ValidateSet('source','target')][string]$Mode)
$ErrorActionPreference='Stop'
Set-StrictMode -Version Latest
if($env:GITHUB_ACTIONS-ne'true'-or$env:RUNNER_ENVIRONMENT-ne'github-hosted'-or$env:RUNNER_OS-ne'Windows'){throw 'DISPOSABLE_ONLY'}
function Need([bool]$b,[string]$code){if(!$b){throw $code}}
function Sha([string]$p){(Get-FileHash -LiteralPath $p -Algorithm SHA256).Hash.ToLowerInvariant()}
function TextSha([string]$v){$h=[Security.Cryptography.SHA256]::Create();try{[BitConverter]::ToString($h.ComputeHash([Text.Encoding]::UTF8.GetBytes($v))).Replace('-','').ToLowerInvariant()}finally{$h.Dispose()}}
$machine=TextSha ([string](Get-ItemProperty 'HKLM:\SOFTWARE\Microsoft\Cryptography').MachineGuid)
$root=Join-Path $env:RUNNER_TEMP ('sokna-c53-dpapi-'+$Mode)
Need (!(Test-Path $root)) 'FIXTURE_ROOT_EXISTS'
New-Item $root -ItemType Directory|Out-Null
Need (@(Get-Service -ErrorAction Stop|Where-Object{$_.Name-in@('SoknaRuntime','SoknaPrintWorker','SoknaMaintenanceSupervisor','SoknaApache','SoknaMariaDB')}).Count-eq0) 'REFUSE_EXISTING_SERVICES'
# Use the exact independently accepted 6.2.13 files, not a rebuild.
$agentZip=@(Get-ChildItem agent-input -Recurse -File -Filter '*.zip'|Where-Object{$_.Name-match'6\.2\.13|6213'})
Need ($agentZip.Count-eq1) 'AGENT_ARCHIVE_AMBIGUOUS'
$payload=Join-Path $root 'agent'
Expand-Archive -LiteralPath $agentZip[0].FullName -DestinationPath $payload
$exe=Join-Path $payload 'payload\Service\Sokna.PrintAgent.Service.exe'
Need ((Sha $exe)-ceq'22b35ade1053dc5b3b9e9a8cf10c0897c4f5b6ffb536d6a160f6ba1cc7370995') 'EXACT_AGENT_BINARY'
$state=Join-Path $root 'state'
New-Item $state -ItemType Directory|Out-Null
$env:SOKNA_PRINT_WORKER_DATA_ROOT=$state
$env:SOKNA_PRINT_AGENT_DATA_ROOT=$state
Add-Type -AssemblyName System.Security
$entropy=[Text.Encoding]::UTF8.GetBytes('Sokna.PrintAgent.v6.DPAPI')
function Provision([string]$label){
 $private=Join-Path $root 'provision-private.json'
 $dummy='DISPOSABLE-NONAUTHENTICATING-'+[guid]::NewGuid().ToString('N')
 [ordered]@{server_base_url='http://127.0.0.1:19876/';token=$dummy;agent_name='C53 disposable fixture';local_bridge_allowed_origin='http://127.0.0.1:19876/'}|ConvertTo-Json -Compress|Set-Content $private -Encoding utf8NoBOM
 try{
  & $exe --provision-file $private|Out-Null
  Need ($LASTEXITCODE-eq0) 'EXACT_PROVISION_FAILED'
  $bytes=[Security.Cryptography.ProtectedData]::Unprotect([IO.File]::ReadAllBytes((Join-Path $state 'secret.dat')),$entropy,[Security.Cryptography.DataProtectionScope]::LocalMachine)
  Need ([Text.Encoding]::UTF8.GetString($bytes)-ceq$dummy) 'PROVISION_READBACK'
 }finally{Remove-Item -LiteralPath $private -Force}
}
if($Mode-eq'source'){
 # Actual shipped agent provisioned a non-authenticating disposable token.
 Provision 'source'
 # Create a separate synthetic lease with the actual DPAPI contract.
 $dummyLease=[Text.Encoding]::UTF8.GetBytes('DISPOSABLE-LEASE-'+[guid]::NewGuid().ToString('N'))
 $lease=[Security.Cryptography.ProtectedData]::Protect($dummyLease,$entropy,[Security.Cryptography.DataProtectionScope]::LocalMachine)
 $out=Join-Path $env:RUNNER_TEMP 'c53-dpapi-source'
 New-Item $out -ItemType Directory|Out-Null
 Copy-Item (Join-Path $state 'secret.dat') $out
 [IO.File]::WriteAllBytes((Join-Path $out 'old-lease.dpapi'),$lease)
 [ordered]@{status='SYNTHETIC_OLD_MACHINE_DPAPI_FIXTURE';machine_sha256=$machine;agent_sha256=(Sha $exe);old_secret_sha256=(Sha (Join-Path $out 'secret.dat'));old_lease_sha256=(Sha (Join-Path $out 'old-lease.dpapi'));actual_provision_readback=$true;real_credentials=$false;production_authorized=$false}|ConvertTo-Json|Set-Content "$out/receipt.json" -Encoding utf8
}else{
 $origin=(Resolve-Path old-machine).Path
 $r=Get-Content (Join-Path $origin 'receipt.json') -Raw|ConvertFrom-Json
 Need ($r.status-eq'SYNTHETIC_OLD_MACHINE_DPAPI_FIXTURE' -and !$r.real_credentials -and $r.machine_sha256-cne$machine -and $r.agent_sha256-ceq(Sha $exe)) 'DISTINCT_MACHINE_PROOF'
 Need ((Sha (Join-Path $origin 'secret.dat'))-ceq$r.old_secret_sha256 -and (Sha (Join-Path $origin 'old-lease.dpapi'))-ceq$r.old_lease_sha256) 'ORIGIN_CIPHERTEXT_PIN'
 Copy-Item (Join-Path $origin 'secret.dat') $state
 $refusals=0
 foreach($file in @('secret.dat','old-lease.dpapi')){
  try{$null=[Security.Cryptography.ProtectedData]::Unprotect([IO.File]::ReadAllBytes((Join-Path $origin $file)),$entropy,[Security.Cryptography.DataProtectionScope]::LocalMachine)}
  catch [Security.Cryptography.CryptographicException]{$refusals++}
 }
 Need ($refusals-eq2) 'OLD_MACHINE_CIPHERTEXT_UNEXPECTEDLY_READABLE'
 # A nonempty SQLite witness and protected lease, not an actual business queue.
 $queue=Join-Path $state 'queue.db'
 python -c "import sqlite3,sys,base64,pathlib; c=sqlite3.connect(sys.argv[1]); c.execute('create table recovery_witness(attempt_id integer primary key,state text,lease_ciphertext text)'); c.execute('insert into recovery_witness values(?,?,?)',(991,'Reserved',base64.b64encode(pathlib.Path(sys.argv[2]).read_bytes()).decode())); c.commit(); c.close()" $queue (Join-Path $origin 'old-lease.dpapi')
 Need ($LASTEXITCODE-eq0) 'SQLITE_WITNESS_FAILED'
 $before=Sha $queue
 Provision 'target'
 Need ((Sha $queue)-ceq$before -and (Sha (Join-Path $state 'secret.dat'))-cne$r.old_secret_sha256) 'PROVISION_PRESERVATION'
 $out=Join-Path $env:RUNNER_TEMP 'c53-dpapi-target'
 New-Item $out -ItemType Directory|Out-Null
 [ordered]@{status='PASS_EXACT_AGENT_CROSS_MACHINE_DPAPI_REPROVISION_SCOPE';different_machine=$true;agent_sha256=(Sha $exe);old_secret_refused=$true;old_lease_refused=$true;actual_new_provision_readback=$true;synthetic_sqlite_witness_byte_preserved=$true;actual_local_rotation_tested=$false;business_database_restore_tested=$false;service_activation_tested=$false;full_windows_restore=$false;production_authorized=$false}|ConvertTo-Json|Set-Content "$out/receipt.json" -Encoding utf8
}
