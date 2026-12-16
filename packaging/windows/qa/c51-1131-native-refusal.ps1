$ErrorActionPreference='Stop'
if($env:RUNNER_ENVIRONMENT-ne'github-hosted' -or $env:RUNNER_OS-ne'Windows'){throw 'DISPOSABLE_ONLY'}
. ./packaging/windows/qa/c51-audit-exact-core.ps1 -ExactDir (Resolve-Path exact1131).Path -Candidate1131
Need ((Get-ExactSha $mp)-ceq'c5aceb3135e276b507754f0797d90a12c164e6aeeb5daae0bb57a510689f0340') 'EXACT_1131_MANIFEST'
Need ((Get-ExactSha $cp)-ceq'452e503dbe4e7dc61e45aaeee5b00ffb93274fb792c065c87e7ef8bd2e8b8363') 'EXACT_1131_COMPONENT_MANIFEST'
foreach($r in $m.files){
  $rel=[string]$r.path
  Need ($rel-notmatch '(^/|\\|(^|/)\.\.(/|$)|:)') 'MANIFEST_PATH'
  $f=Join-Path $original $rel
  Need ((Get-ExactSha $f)-ceq$r.sha256 -and (Get-Item $f).Length-eq[long]$r.size) 'FINAL_PAYLOAD_MISMATCH'
}
$install=Join-Path $lab 'retained-exact-components';$data=Join-Path $lab 'retained-data'
New-Item $install,$data -ItemType Directory|Out-Null
$files=@{}
foreach($r in $c.components){
  $target=Join-Path $original $r.payload_primary
  $dest=Join-Path $install $r.installed_primary
  New-Item (Split-Path $dest -Parent) -ItemType Directory -Force|Out-Null
  Copy-Item $target $dest
  $files[$dest]=Get-ExactSha $dest
}
# Preserve complete Print payload tree, including its manifest, not just PE.
$printRoot=Join-Path $install 'PrintAgent'
foreach($row in @($m.files|Where-Object path -like '_payload/print-worker/*')){
  $rel=([string]$row.path).Substring('_payload/print-worker/'.Length)
  $dest=Join-Path $printRoot $rel
  New-Item (Split-Path $dest -Parent) -ItemType Directory -Force|Out-Null
  Copy-Item (Join-Path $original $row.path) $dest -Force
  $files[$dest]=Get-ExactSha $dest
}
$sentinel=Join-Path $data 'retained-witness.txt';Set-Content $sentinel 'synthetic retained witness' -Encoding utf8
$files[$sentinel]=Get-ExactSha $sentinel
$rows=@(foreach($r in $c.components){
  [ordered]@{component_id=$r.component_id;action='INSTALL';target_sha256=(Get-ExactSha (Join-Path $original $r.payload_primary))}
})
$checks=@()
foreach($mode in @('install','repair')){
  $tx=Join-Path $lab ('tx-'+$mode);New-Item $tx -ItemType Directory|Out-Null
  $plan=Join-Path $tx 'plan.json'
  [ordered]@{format='sokna-windows-install-plan-v3';schema_version=3;package_version='1.1.31';shell_root=$original;install_root=$install;data_root=$data;mode=$mode;transaction_id=[guid]::NewGuid().ToString('N');correlation_id=[guid]::NewGuid().ToString('N');setup_session_id=[guid]::NewGuid().ToString('N');components=$rows}|ConvertTo-Json -Depth 10|Set-Content $plan -Encoding utf8
  # The intentionally stale UI plan is a synthetic negative test, never a deployment.
  # The actual packed privileged core must refuse before service/file mutation.
  $proc=Start-Process powershell.exe -ArgumentList @('-NoProfile','-NonInteractive','-File',('"' + $corePath + '"'),'-PlanFile',('"' + $plan + '"')) -Wait -PassThru -RedirectStandardOutput (Join-Path $tx 'stdout.log') -RedirectStandardError (Join-Path $tx 'stderr.log')
  Need ($proc.ExitCode-ne0) 'UNSAFE_PLAN_ACCEPTED'
  $result=Get-Content (Join-Path $tx 'install-result.json') -Raw|ConvertFrom-Json
  $print=@($result.components|Where-Object component_id -eq 'print-agent')
  Need ($result.status-eq'failed' -and $result.failed_phase-eq'Preflight' -and $print.Count-eq1 -and $print[0].action-eq'BLOCKED' -and $print[0].current_version-eq'6.2.13') 'FULL_CORE_REFUSAL_NOT_PROVEN'
  foreach($file in $files.Keys){Need ((Get-ExactSha $file)-ceq$files[$file]) 'RETAINED_FILE_MUTATED'}
  CheckServicesAbsent
  $checks+=@([ordered]@{mode=$mode;packed_core_refused=$true;preflight_only=$true;print_retained_6213=$true;all_retained_witness_hashes_unchanged=$true;all_services_absent=$true;resolved_components=$result.components})
}
$out=Join-Path $env:RUNNER_TEMP 'c51-1131-native-refusal';New-Item $out -ItemType Directory|Out-Null
[ordered]@{status='PASS_EXACT_1131_PACKED_CORE_REGISTRATION_LOSS_REFUSAL';installer_sha256=$ExpectedExe;core_sha256=$ExpectedCore;manifest_sha256=(Get-ExactSha $mp);checks=$checks;rebind=$false;paired_upgrade=$false;production_authorized=$false}|ConvertTo-Json -Depth 12|Set-Content "$out/receipt.json" -Encoding utf8
