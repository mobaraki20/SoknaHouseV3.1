$ErrorActionPreference='Stop'
if($env:RUNNER_ENVIRONMENT-ne'github-hosted'){throw 'DISPOSABLE_RUNNER_REQUIRED'}
$out=Join-Path $env:RUNNER_TEMP 'c18-native-receipts'
New-Item $out -ItemType Directory -Force | Out-Null
$work=Join-Path $env:RUNNER_TEMP 'c18-lease-worker'
New-Item $work -ItemType Directory -Force | Out-Null
$core=(Resolve-Path 'windows/maintenance/src/Sokna.Maintenance.Core/Sokna.Maintenance.Core.csproj').Path
$actual=git rev-parse HEAD:windows/maintenance/src/Sokna.Maintenance.Core/MachineMutationLease.cs
if($actual-cne'372d9b40935674b553bd4f278da4b0a34d212b26'){throw 'LEASE_SOURCE_DRIFT'}
$xml=[Security.SecurityElement]::Escape($core)
@"
<Project Sdk="Microsoft.NET.Sdk"><PropertyGroup><OutputType>Exe</OutputType><TargetFramework>net10.0-windows</TargetFramework><ImplicitUsings>enable</ImplicitUsings><Nullable>enable</Nullable></PropertyGroup><ItemGroup><ProjectReference Include="$xml" /></ItemGroup></Project>
"@ | Set-Content "$work/LeaseWorker.csproj" -Encoding utf8NoBOM
@'
using Sokna.Maintenance.Core;
var paths = new MaintenancePaths(args[0]);
try
{
    using var lease = MachineMutationLease.Acquire(paths, args[1]);
    if (args.Length == 3)
    {
        File.WriteAllText(args[2], Environment.ProcessId.ToString());
        Thread.Sleep(TimeSpan.FromMinutes(3));
    }
    return 0;
}
catch (InvalidOperationException ex) when (ex.Message == MachineMutationLease.ConflictCode) { return 73; }
'@ | Set-Content "$work/Program.cs" -Encoding utf8NoBOM
dotnet build "$work/LeaseWorker.csproj" -c Release -o "$work/bin"
if($LASTEXITCODE-ne0){throw 'LEASE_WORKER_BUILD_FAILED'}
$exe=Join-Path $work 'bin/LeaseWorker.exe'
$root=Join-Path $work 'custom maintenance data'
$ready=Join-Path $work 'holder-ready'
$lock=Join-Path $root 'update/machine-mutation.lock'
function Attempt($owner){$p=Start-Process -FilePath $exe -ArgumentList @(('"' + $root + '"'),$owner) -Wait -PassThru;return $p.ExitCode}
$holder=Start-Process -FilePath $exe -ArgumentList @(('"'+$root+'"'),'maintenance-worker',('"'+$ready+'"')) -PassThru
try{
    for($i=0;$i-lt30 -and !(Test-Path $ready);$i++){if($holder.HasExited){throw 'HOLDER_EXITED'};Start-Sleep -Seconds 1}
    if(!(Test-Path $ready) -or !(Test-Path $lock)){throw 'HOLDER_NOT_READY'}
    $pidWitness=[int](Get-Content $ready -Raw)
    if($pidWitness-ne$holder.Id){throw 'PID_WITNESS_MISMATCH'}
    if((Attempt 'prerequisites-worker')-ne73){throw 'CROSS_PROCESS_CONFLICT_NOT_ENFORCED'}
    if((Get-Content $lock -Raw)-notmatch'owner=maintenance-worker'){throw 'LOCK_OWNER_CHANGED'}
}finally{
    # Kill only the isolated QA child started above, never any installed service.
    if(!$holder.HasExited){$holder.Kill();$holder.WaitForExit()}
    $holder.Dispose()
}
if(!(Test-Path $lock) -or (Attempt 'prerequisites-worker')-ne0){throw 'CRASH_RELEASE_NOT_RECOVERABLE'}
if(!(Test-Path $lock)){throw 'LOCK_FILE_REMOVED'}
[ordered]@{status='PASS_NATIVE_CROSS_PROCESS_CORE_LEASE';source_commit=$env:GITHUB_SHA;lease_git_blob=$actual;fixture_path_only=$true;cross_process_contention=$true;crash_release=$true;retained_lock_file=$true;registered_scm_scope='NOT_RUN';production_authorized=$false}|ConvertTo-Json|Set-Content "$out/cross-process-lease-receipt.json" -Encoding utf8NoBOM
