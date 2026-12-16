$ErrorActionPreference='Stop'
if($env:RUNNER_ENVIRONMENT-ne'github-hosted' -or $env:RUNNER_OS-ne'Windows'){throw 'DISPOSABLE_ONLY'}
. ./packaging/windows/qa/c51-audit-exact-core.ps1 -ExactDir (Resolve-Path exact1130).Path
Need ((Get-ExactSha $mp)-ceq'a5bfe870e2134a909b48c450414c245f5f00c0c1747d3740782de31842ec875a') 'BASE_1130_MANIFEST_PIN'
Need ((Get-ExactSha $cp)-ceq'e95fae39e383bb7eb94e0dfe8a038626424e687e1b7d0a810c047857e24ff4b4') 'BASE_1130_COMPONENT_MANIFEST_PIN'
$shell=Join-Path $lab 'fixed-shell';New-Item $shell -ItemType Directory|Out-Null
$before=@{}
foreach($row in $m.files){
  $rel=[string]$row.path
  Need ($rel-notmatch '(^/|\\|(^|/)\.\.(/|$)|:)' -and !$before.ContainsKey($rel)) 'SHELL_MANIFEST_PATH_UNSAFE'
  $src=Join-Path $original $rel
  Need ((Get-ExactSha $src)-ceq$row.sha256 -and (Get-Item $src).Length-eq[long]$row.size) 'ORIGINAL_FILE_DRIFT'
  Need (((Get-Item $src -Force).Attributes-band[IO.FileAttributes]::ReparsePoint)-eq0) 'SHELL_REPARSE_FILE'
  $dst=Join-Path $shell $rel;New-Item -ItemType Directory -Force (Split-Path $dst -Parent)|Out-Null
  Copy-Item $src $dst
  $before[$rel]=$row.sha256
}
# Use the tested exact privileged-core patch; no core reconstruction.
& ./packaging/windows/scripts/patch-exact-core-registration-loss-c51.ps1 -Source (Join-Path $original 'setup-windows-components-core-v5.ps1') -Destination (Join-Path $shell 'setup-windows-components-core-v5.ps1')
Need ((Get-ExactSha (Join-Path $shell 'setup-windows-components-core-v5.ps1'))-ceq'f9432e052458b61a700075412bb21243e8db924abd075044f10a310e09027960') 'TESTED_CORE_PIN'
$agent='accepted-agent/SOKNA-PrintAgent-6.2.13-Independent-Update.zip'
Need ((Get-ExactSha $agent)-ceq'73db185eb97a7647aa67d0386510f5e941505da3ed32bf3ea6e4aa36d97d2cf7') 'EXACT_ACCEPTED_6213_PIN'
$agentRoot=Join-Path $lab 'accepted-agent';Expand-Archive $agent $agentRoot
$targetManifest=Get-Content "$agentRoot/component-manifest.json" -Raw|ConvertFrom-Json
Need ($targetManifest.version-eq'6.2.13' -and @($targetManifest.files).Count-eq8) 'AGENT_MANIFEST_SCOPE'
$pinMap=@{};foreach($r in $targetManifest.files){$pinMap[[string]$r.path]=$r}
$prefix='_payload/print-worker/'
$printRows=@($m.files|Where-Object{([string]$_.path).StartsWith($prefix,[StringComparison]::Ordinal)})
Need ($printRows.Count-eq9) 'PRINT_PATHSET'
foreach($r in $printRows){
 $rel=([string]$r.path).Substring($prefix.Length);$src=Join-Path "$agentRoot/payload" $rel
 if($rel-eq'component-manifest.json'){Need ((Get-ExactSha $src)-ceq(Get-ExactSha "$agentRoot/component-manifest.json")) 'PRINT_ROOT_MANIFEST'}
 else{Need ($pinMap.ContainsKey($rel) -and (Get-ExactSha $src)-ceq$pinMap[$rel].sha256 -and (Get-Item $src).Length-eq[long]$pinMap[$rel].size) 'PRINT_PAYLOAD_PIN'}
 Copy-Item $src (Join-Path $shell $r.path) -Force
}
$version='1.1.31'
Need ((Get-Content packaging/windows/WINDOWS_SERVICES_VERSION.txt -Raw).Trim()-ceq$version) 'TARGET_SHELL_VERSION'
$print=@($m.components|Where-Object component_id -eq 'print-agent')[0]
$print.version='6.2.13';$print.primary_sha256=Get-ExactSha (Join-Path $shell $print.primary_path)
Need ($print.primary_sha256-ceq'22b35ade1053dc5b3b9e9a8cf10c0897c4f5b6ffb536d6a160f6ba1cc7370995') 'PRINT_PRIMARY_PIN'
$pc=@($c.components|Where-Object component_id -eq 'print-agent')[0];$pc.version='6.2.13'
# Do not treat any old .11 fingerprint as a .13 compatible fingerprint.
$pc.accepted_installed_sha256=@()
$c.package_version=$version
$c.rules|Add-Member -NotePropertyName retained_binary_without_scm -NotePropertyValue 'BLOCKED_REQUIRES_RECOVERY'
$c.rules|Add-Member -NotePropertyName retained_binary_identity_unknown -NotePropertyValue 'BLOCKED'
$c|ConvertTo-Json -Depth 20|Set-Content (Join-Path $shell 'windows-services-component-manifest-v2.json') -Encoding UTF8
Set-Content (Join-Path $shell 'WINDOWS_SERVICES_VERSION.txt') $version -Encoding UTF8
& ./packaging/windows/scripts/build-setup-ui.ps1 -RepoRoot $PWD.Path -OutputPath (Join-Path $shell 'SoknaSetupUi.exe')
& ./packaging/windows/scripts/build-setup-host.ps1 -RepoRoot $PWD.Path -OutputPath (Join-Path $shell 'SoknaSetupHost.exe')
foreach($n in @('SoknaSetupUi.exe','SoknaSetupHost.exe')){
 Need (([Diagnostics.FileVersionInfo]::GetVersionInfo((Join-Path $shell $n)).FileVersion)-ceq($version+'.0')) 'UI_HOST_PE_VERSION'
}
$m.source_git_sha=$env:GITHUB_SHA;$m.package_version=$version
$changed=@()
foreach($r in $m.files){
 $p=Join-Path $shell $r.path;$h=Get-ExactSha $p
 if($h-cne$before[$r.path]){$changed+=@([string]$r.path)}
 $r.sha256=$h;$r.size=(Get-Item $p).Length
}
$allowed=@('setup-windows-components-core-v5.ps1','SoknaSetupUi.exe','SoknaSetupHost.exe','WINDOWS_SERVICES_VERSION.txt','windows-services-component-manifest-v2.json')+@($printRows.path)
Need (@($changed|Where-Object{$_-notin$allowed}).Count-eq0) 'UNRELATED_PAYLOAD_CHANGED'
Need (@(Get-ChildItem $shell -File -Recurse).Count-eq$m.files.Count) 'UNEXPECTED_PAYLOAD_FILE'
$m|ConvertTo-Json -Depth 20|Set-Content (Join-Path $shell 'payload-manifest.json') -Encoding UTF8
CheckServicesAbsent
& ./packaging/windows/scripts/build-installer-v4.ps1 -ShellPayloadRoot $shell -RepoRoot $PWD.Path
$out=Join-Path $PWD 'packaging/windows/installer/out-v4'
$exe=Join-Path $out "SOKNA-Windows-Services-Setup-$version.exe"
Need (Test-Path $exe -PathType Leaf) 'NEW_INSTALLER_MISSING'
$delivery=Join-Path $env:RUNNER_TEMP 'c51-1131';New-Item $delivery -ItemType Directory|Out-Null
Copy-Item $exe,(Join-Path $out 'INSTALLER_BUILD.json'),(Join-Path $shell 'payload-manifest.json'),(Join-Path $shell 'windows-services-component-manifest-v2.json') $delivery
[ordered]@{status='QA_CANDIDATE_NOT_INSTALL';version=$version;source=$env:GITHUB_SHA;installer_sha256=(Get-ExactSha $exe);old_installer_sha256=(Get-ExactSha $ExactExe);changed_files=$changed;runtime_maintenance_recovery_exact=$true;print_target_6213_exact=$true;core_registration_loss_resolver_pin='f9432e052458b61a700075412bb21243e8db924abd075044f10a310e09027960';exact_final_installer_native='NOT_RUN';rebind='NOT_RUN';production_authorized=$false}|ConvertTo-Json -Depth 8|Set-Content "$delivery/COMPOSITION-QA.json" -Encoding utf8
