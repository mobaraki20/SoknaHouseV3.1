$ErrorActionPreference='Stop'
if($env:RUNNER_ENVIRONMENT-ne'github-hosted' -or $env:RUNNER_OS-ne'Windows'){throw 'LAB_ONLY'}
$source='accepted-agent/SOKNA-PrintAgent-6.2.13-Independent-Update.zip'
if((Get-FileHash $source).Hash.ToLowerInvariant()-cne'73db185eb97a7647aa67d0386510f5e941505da3ed32bf3ea6e4aa36d97d2cf7'){throw 'ACCEPTED_6213_PIN'}
Expand-Archive $source -DestinationPath package
$old=Get-Content package/origin.json -Raw|ConvertFrom-Json
$new=Get-Content origin/origin.json -Raw|ConvertFrom-Json
$oldMap=@{};foreach($r in $old.files){$oldMap[$r.path]=$r.sha256}
$diff=@($new.files|Where-Object{$oldMap[$_.path]-cne$_.sha256}|ForEach-Object{$_.path}|Sort-Object)
if(($diff-join '|')-cne'component-manifest.json|Service/Sokna.PrintAgent.Service.exe|Worker/Sokna.PrintAgent.Worker.exe'){throw 'ALTERNATE_ORIGIN_DRIFT'}
Copy-Item origin/origin.json package/origin.json -Force
$originPin=(Get-FileHash package/origin.json).Hash.ToLowerInvariant()
$s=Get-Content package/Update-PrintAgent.ps1 -Raw
$anchor='$origin.status-eq''EXACT_PUBLISHED_BASELINE'''
if(([regex]::Matches($s,[regex]::Escape($anchor))).Count-ne1){throw 'UPDATER_ANCHOR_DRIFT'}
$replacement='$origin.status-eq''EXACT_1130_CONTROLLED_BASELINE'' -and (Sha (Join-Path $PSScriptRoot ''origin.json''))-ceq'''+$originPin+''''
$s=$s.Replace($anchor,$replacement)
Set-Content package/Update-PrintAgent.ps1 $s -Encoding utf8BOM -NoNewline
Set-Content package/README.txt 'Controlled exact 1.1.30-origin independent update ONLY. Verify external SHA256 and eight component files and the root manifest; extract to administrator-controlled protected folder. Existing SoknaPrintWorker required. Run START-UPDATE.cmd as Administrator during maintenance window. No bypass. Rollback: Update-PrintAgent.ps1 -Rollback as Administrator. No clean install or field approval.' -Encoding utf8
Remove-Item package/qualification.json
& ./cafe-source/release-ops/qa-local-public-field-ux-20261202/scm-ops-c02/agent-test-c05.ps1 -Package (Resolve-Path package).Path
if(!(Test-Path agent-update-receipt.json)){throw 'RECEIPT_MISSING'}
$r=Get-Content agent-update-receipt.json -Raw|ConvertFrom-Json
if($r.result-ne'PASS' -or !$r.manual_rollback -or !$r.queue_reserved_record_preserved -or !$r.automatic_original_recovery -or $r.live_host_verified){throw 'ALTERNATE_ORIGIN_RECEIPT_INVALID'}
$r|Add-Member -NotePropertyName origin_shell_sha256 -NotePropertyValue $new.installer_sha256
$r|Add-Member -NotePropertyName origin_contract_sha256 -NotePropertyValue $originPin
$r|Add-Member -NotePropertyName accepted_target_zip_sha256 -NotePropertyValue '73db185eb97a7647aa67d0386510f5e941505da3ed32bf3ea6e4aa36d97d2cf7'
$r|Add-Member -NotePropertyName scope -NotePropertyValue 'EXACT_1130_TO_6213_NATIVE_NOT_FIELD'
$r|ConvertTo-Json -Depth 8|Set-Content package/qualification.json -Encoding utf8
New-Item delivery -ItemType Directory|Out-Null
Compress-Archive -Path package/* -DestinationPath delivery/SOKNA-PrintAgent-6.2.13-Independent-Update-1130-Origin.zip
Copy-Item package/qualification.json,package/origin.json delivery/
(Get-FileHash delivery/SOKNA-PrintAgent-6.2.13-Independent-Update-1130-Origin.zip).Hash.ToLowerInvariant()|Set-Content delivery/SHA256.txt
