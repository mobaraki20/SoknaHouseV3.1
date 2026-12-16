$ErrorActionPreference='Stop'
if($env:RUNNER_ENVIRONMENT-ne'github-hosted' -or $env:RUNNER_OS-ne'Windows'){throw 'DISPOSABLE_ONLY'}
. ./packaging/windows/qa/c51-audit-exact-core.ps1 -ExactDir (Resolve-Path exact1130).Path
$shell=$original
$base=Join-Path $env:RUNNER_TEMP 'c51-guard'
New-Item $base -ItemType Directory|Out-Null
$out=Join-Path $env:RUNNER_TEMP 'c51-guard-proof'
New-Item $out -ItemType Directory|Out-Null
$src=Join-Path $shell 'setup-windows-components-core-v5.ps1'
$fixed=Join-Path $base 'fixed-core.ps1'
& ./packaging/windows/scripts/patch-exact-core-registration-loss-c51.ps1 -Source $src -Destination $fixed
$agent='accepted-agent/SOKNA-PrintAgent-6.2.13-Independent-Update.zip'
Need ((Get-ExactSha $agent)-ceq'73db185eb97a7647aa67d0386510f5e941505da3ed32bf3ea6e4aa36d97d2cf7') 'AGENT_PIN'
Expand-Archive $agent "$base/agent"
$root=Join-Path $base 'installed';$dr=Join-Path $base 'data'
New-Item $root,$dr -ItemType Directory|Out-Null
$manifest=Get-Content (Join-Path $shell 'windows-services-component-manifest-v2.json') -Raw|ConvertFrom-Json
$print=@($manifest.components|Where-Object component_id -eq 'print-agent')[0]
$pe=Join-Path $root $print.installed_primary
New-Item (Split-Path $pe -Parent) -ItemType Directory -Force|Out-Null
Copy-Item "$base/agent/payload/Service/Sokna.PrintAgent.Service.exe" $pe
$pin=Get-ExactSha $pe
Need (([Diagnostics.FileVersionInfo]::GetVersionInfo($pe).FileVersion)-ceq'6.2.13.0') 'NEWER_PE_VERSION'
$ShellRoot=$shell;$InstallRoot=$root;$DataRoot=$dr
function Load-Resolver([string]$path){
 $tk=$null;$er=$null;$ast=[System.Management.Automation.Language.Parser]::ParseFile($path,[ref]$tk,[ref]$er)
 Need ($er.Count-eq0) 'RESOLVER_PARSE'
 # Load function definitions only. The original top-level installer is never run.
 $ast.EndBlock.Statements|Where-Object{$_ -is [System.Management.Automation.Language.FunctionDefinitionAst]}|ForEach-Object{$_.Extent.Text}
}
$checks=[ordered]@{}
foreach($mode in @('install','repair')){
 $plan=[pscustomobject]@{mode=$mode}
 foreach($def in (Load-Resolver $src)){. ([scriptblock]::Create($def))}
 $old=Resolve-One $print
 Need ($old.Action-eq'INSTALL' -and $old.CurrentVersion-eq'6.2.13') 'ORIGINAL_MISCLASSIFICATION_NOT_REPRODUCED'
 $checks[('old_'+$mode+'_misclassifies_newer')]= $true
 foreach($def in (Load-Resolver $fixed)){. ([scriptblock]::Create($def))}
 $new=Resolve-One $print
 Need ($new.Action-eq'BLOCKED' -and $new.Reason-eq'retained_binary_requires_recovery' -and $new.InstalledHash-ceq$pin) 'ELEVATED_GUARD_FAILED'
 $checks[('fixed_'+$mode+'_blocks_newer')]= $true
}
# Compile the actual old and patched Planner in a standalone read-only test
# assembly. It reads real PE versions and native SCM, not mocked version values.
$project=Join-Path $base 'planner'
dotnet new console --framework net10.0 -o $project --no-restore|Out-Null
if($LASTEXITCODE-ne0){throw 'TEST_PROJECT'}
$planner='packaging/windows/setup-ui/ComponentUpdatePlanner.cs'
Copy-Item $planner "$project/ComponentUpdatePlanner.cs"
$oldSource=Get-Content old-source/packaging/windows/setup-ui/ComponentUpdatePlanner.cs -Raw
$oldSource.Replace('namespace Sokna.SetupUi;','namespace Sokna.LegacyPlanner;')|Set-Content "$project/LegacyPlanner.cs" -Encoding utf8
Copy-Item packaging/windows/qa/c51-planner-proof.cs "$project/Program.cs" -Force
dotnet run --project $project -- $shell $root $dr
if($LASTEXITCODE-ne0){throw 'COMPILED_PLANNER_REGRESSION'}
$checks.compiled_old_and_new_planner_real_pe_scm=$true
Need ((Get-ExactSha $pe)-ceq$pin) 'RETAINED_FILE_CHANGED'
CheckServicesAbsent
$checks.retained_bytes_unchanged=$true
$checks.all_services_absent=$true
Copy-Item $fixed "$out/patched-core.ps1"
[ordered]@{status='PASS_C51_REAL_PE_SCM_ABSENCE_RESOLVER_SCOPE';checks=$checks;original_core_sha256=(Get-ExactSha $src);patched_core_sha256=(Get-ExactSha $fixed);retained_print_sha256=$pin;retained_print_version='6.2.13';product_installer_built=$false;production_authorized=$false;rebind_tested=$false}|ConvertTo-Json -Depth 6|Set-Content "$out/receipt.json" -Encoding utf8
