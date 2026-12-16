$ErrorActionPreference='Stop'
if($env:RUNNER_ENVIRONMENT-ne'github-hosted' -or $env:RUNNER_OS-ne'Windows'){throw 'DISPOSABLE_ONLY'}
. ./packaging/windows/qa/c51-audit-exact-core.ps1 -ExactDir (Resolve-Path exact1131).Path -Candidate1131
Need ((Get-ExactSha $mp)-ceq'c5aceb3135e276b507754f0797d90a12c164e6aeeb5daae0bb57a510689f0340') 'BASE_1131_MANIFEST_PIN'
Need ((Get-ExactSha $cp)-ceq'452e503dbe4e7dc61e45aaeee5b00ffb93274fb792c065c87e7ef8bd2e8b8363') 'BASE_1131_COMPONENT_MANIFEST_PIN'
$shell=Join-Path $lab 'rebind-shell';New-Item $shell -ItemType Directory|Out-Null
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
$version='1.1.32'
Need ((Get-Content packaging/windows/WINDOWS_SERVICES_VERSION.txt -Raw).Trim()-ceq$version) 'TARGET_SHELL_VERSION'
$c.package_version=$version
$c.rules|Add-Member -NotePropertyName retained_registration_recovery -NotePropertyValue 'EXACT_TREE_STATE_ACL_REGISTRATION_ONLY_NO_ACTIVATION'
$c|ConvertTo-Json -Depth 20|Set-Content (Join-Path $shell 'windows-services-component-manifest-v2.json') -Encoding UTF8
Set-Content (Join-Path $shell 'WINDOWS_SERVICES_VERSION.txt') $version -Encoding UTF8
$rebind=Join-Path $shell 'recover-retained-windows-services.ps1'
Copy-Item packaging/windows/scripts/recover-retained-windows-services.ps1 $rebind
$tokens=$null;$errors=$null
$null=[System.Management.Automation.Language.Parser]::ParseFile($rebind,[ref]$tokens,[ref]$errors)
Need ($errors.Count-eq0) 'REBIND_SCRIPT_PARSE'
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
$allowed=@('SoknaSetupUi.exe','SoknaSetupHost.exe','WINDOWS_SERVICES_VERSION.txt','windows-services-component-manifest-v2.json')
Need (@($changed|Where-Object{$_-notin$allowed}).Count-eq0) 'UNRELATED_PAYLOAD_CHANGED'
Need (@($changed).Count-eq4) 'EXPECTED_SHELL_CHANGES_MISSING'
$m.files=@($m.files)+@([pscustomobject]@{path='recover-retained-windows-services.ps1';size=(Get-Item $rebind).Length;sha256=(Get-ExactSha $rebind)})
Need (@(Get-ChildItem $shell -File -Recurse).Count-eq$m.files.Count) 'UNEXPECTED_PAYLOAD_FILE'
Need ((Get-ExactSha (Join-Path $shell 'setup-windows-components-core-v5.ps1'))-ceq'f9432e052458b61a700075412bb21243e8db924abd075044f10a310e09027960') 'C51_CORE_DRIFT'
$m|ConvertTo-Json -Depth 20|Set-Content (Join-Path $shell 'payload-manifest.json') -Encoding UTF8
CheckServicesAbsent
& ./packaging/windows/scripts/build-installer-v4.ps1 -ShellPayloadRoot $shell -RepoRoot $PWD.Path
$out=Join-Path $PWD 'packaging/windows/installer/out-v4'
$exe=Join-Path $out "SOKNA-Windows-Services-Setup-$version.exe"
Need (Test-Path $exe -PathType Leaf) 'NEW_INSTALLER_MISSING'
$delivery=Join-Path $env:RUNNER_TEMP 'c52-1132';New-Item $delivery -ItemType Directory|Out-Null
Copy-Item $exe,(Join-Path $out 'INSTALLER_BUILD.json'),(Join-Path $shell 'payload-manifest.json'),(Join-Path $shell 'windows-services-component-manifest-v2.json') $delivery
[ordered]@{status='QA_CANDIDATE_NOT_INSTALL';version=$version;source=$env:GITHUB_SHA;installer_sha256=(Get-ExactSha $exe);old_installer_sha256=(Get-ExactSha $ExactExe);changed_files=$changed;new_files=@('recover-retained-windows-services.ps1');all_component_binaries_exact=$true;core_unchanged=$true;native_rebind='NOT_RUN';fresh_windows_restore='NOT_RUN';paired_upgrade='NOT_RUN';production_authorized=$false}|ConvertTo-Json -Depth 8|Set-Content "$delivery/COMPOSITION-QA.json" -Encoding utf8
