# C68 narrow source regression. No real service or production endpoint.
$ErrorActionPreference='Stop'
$path=Join-Path $PSScriptRoot '../scripts/pair-windows-services.ps1'
$tokens=$null;$errors=$null
$ast=[System.Management.Automation.Language.Parser]::ParseFile((Resolve-Path $path).Path,[ref]$tokens,[ref]$errors)
if($errors.Count){throw ($errors|Out-String)}
function Need($condition,[string]$message){if(-not $condition){throw $message}}
$fn=$ast.Find({param($n) $n -is [System.Management.Automation.Language.FunctionDefinitionAst] -and $n.Name -eq 'Confirm-Pairing'},$true)
Need ($null-ne$fn) 'CONFIRM_HELPER_MISSING'
. ([scriptblock]::Create($fn.Extent.Text))
$script:attempts=0;$script:mode='lost_then_confirmed'
function Start-Sleep {param([int]$Seconds)}
function Post-Pairing {param($endpoint,$action,$code)
    $script:attempts++
    if($script:mode -eq 'lost_then_confirmed' -and $script:attempts -eq 1){throw 'synthetic lost response'}
    if($script:mode -eq 'lost_then_confirmed'){return @{success=$true;confirmed=$true;pairing_id='wsp-test';idempotent=$true}}
    if($script:mode -eq 'wrong_identity'){return @{success=$true;confirmed=$true;pairing_id='wsp-other'}}
    if($script:mode -eq 'not_confirmed'){return @{success=$true;confirmed=$false;pairing_id='wsp-test'}}
    throw 'synthetic timeout'
}
$uri=[uri]'http://127.0.0.1:8080/'
$v=Confirm-Pairing $uri 'synthetic' 'wsp-test'
Need ($v.idempotent -and $script:attempts -eq 2) 'IDEMPOTENT_CONFIRM_RETRY_FAILED'
foreach($m in @('wrong_identity','not_confirmed','timeout')){
    $script:mode=$m;$script:attempts=0;$refused=$false
    try{$null=Confirm-Pairing $uri 'synthetic' 'wsp-test'}catch{$refused=$_.Exception.Message -like 'PAIRING_CONFIRM_NOT_VERIFIED*'}
    Need ($refused -and $script:attempts -eq 3) "UNVERIFIED_CONFIRM_ADMITTED: $m"
}
$main=$ast.EndBlock.Statements|Where-Object {$_ -is [System.Management.Automation.Language.TryStatementAst] -and $_.Body.Extent.Text -match '\$exchange=Post-Pairing'}|Select-Object -Last 1
Need ($null-ne$main) 'MAIN_PAIRING_TRY_MISSING'
$b=$main.Body.Extent.Text
$anchors=@('$journal.stage=''provision_pending''','Save-PairingCheckpoint $checkpointPath $journal -Replace','$credentialsChanged=$true','$state[''pairing_phase'']=''credentials_pending''','Save-PairingState $state','Set-Service -Name $RuntimeService -StartupType Disabled','Set-Service -Name $PrintService -StartupType Disabled','Stop-ServiceSafe $RuntimeService','Stop-ServiceSafe $PrintService','Write-Secret $runtimeToken','--provision-file','$journal.stage=''ready''','Save-PairingCheckpoint $checkpointPath $journal -Replace','$confirmAttempted=$true','Confirm-Pairing $endpoint $code $pairingId','$confirmed=$true','Assert-PairingPrintProbe $baseUri $printProofToken','Set-DelayedAuto $PrintService','Start-ServiceSafe $PrintService','$state[''paired'']=$true')
$previous=$b.IndexOf('$exchange=Post-Pairing',[StringComparison]::Ordinal)
Need ($previous-ge0) 'NEW_PAIRING_EXCHANGE_MISSING'
foreach($anchor in $anchors){$pos=$b.IndexOf($anchor,$previous+1,[StringComparison]::Ordinal);Need ($pos-gt$previous) "ORDER_VIOLATION: $anchor";$previous=$pos}
$catch=$main.CatchClauses[0].Body.Extent.Text
Need ($catch.Contains('if($credentialsChanged -or $confirmAttempted)')) 'AMBIGUOUS_CONFIRM_NOT_FENCED'
Need (-not $catch.Contains("Post-Pairing")) 'AMBIGUOUS_TICKET_CANCEL_FORBIDDEN'
Need (-not $catch.Contains('Restore-Bytes $runtimeToken')) 'UNSAFE_TOKEN_ROLLBACK'
[ordered]@{status='PASS_SOURCE_CONFIRM_RETRY_AND_ORDER_ONLY';native_service_start_tested=$false;native_pairing_tested=$false;operational_ready=$false;production_authorized=$false;source_commit=$env:GITHUB_SHA}|ConvertTo-Json -Compress
