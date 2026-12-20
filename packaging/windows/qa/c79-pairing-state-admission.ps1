# Native PowerShell state admission only; no SCM or remote endpoint is touched.
$ErrorActionPreference='Stop'
$source=Join-Path $PSScriptRoot '../scripts/pair-windows-services.ps1'
$tokens=$null;$errors=$null
$ast=[System.Management.Automation.Language.Parser]::ParseFile((Resolve-Path $source).Path,[ref]$tokens,[ref]$errors)
if($errors.Count){throw ($errors|Out-String)}
$helperNames=@('Read-PairingAdmission','Enter-PairingGate','Exit-PairingGate','Initialize-PairingIdentity')
$helperText=@{}
foreach($helperName in $helperNames){
    $fn=$ast.Find({param($n) $n -is [System.Management.Automation.Language.FunctionDefinitionAst] -and $n.Name -eq $helperName},$true)
    if($null-eq$fn){throw "HELPER_MISSING: $helperName"}
    $helperText[$helperName]=$fn.Extent.Text
    . ([scriptblock]::Create($fn.Extent.Text))
}
$root=Join-Path ([IO.Path]::GetTempPath()) ('c79-pair-'+[guid]::NewGuid().ToString('N'))
New-Item -ItemType Directory -Path $root|Out-Null
$path=Join-Path $root 'state.json';$install=Join-Path $root 'install';$data=Join-Path $root 'data'
$checks=[ordered]@{}
function Write-State($v){$v|ConvertTo-Json -Depth 6|Set-Content -LiteralPath $path -Encoding UTF8}
function Base-State {return @{format='sokna-windows-services-install-state-v1';package_owner='windows-services-packaging';install_root=$install;data_root=$data;paired=$false}}
function Need($condition,[string]$name){if(-not $condition){throw $name};$checks[$name]=$true}
function Refuse([string]$name,[string]$error){
    $before=Get-FileHash -LiteralPath $path
    $got='';try{$null=Read-PairingAdmission $path $install $data}catch{$got=$_.Exception.Message}
    Need ($got-eq$error -and (Get-FileHash -LiteralPath $path).Hash-eq$before.Hash) $name
}
try{
    $empty=Read-PairingAdmission $path $install $data;Need ($empty.Count-eq0) 'new_install_no_state'
    $v=Base-State;Write-State $v;$v2=Read-PairingAdmission $path $install $data;Need ($v2['paired']-eq$false) 'unpaired_install'
    $v['paired']=$true;$v['pairing_phase']='confirmed';Write-State $v;$v2=Read-PairingAdmission $path $install $data;Need ($v2['paired']-eq$true) 'stable_confirmed_state'
    foreach($phase in @('credentials_pending','confirm_pending','confirm_unknown','confirmed_start_pending')){
        $v=Base-State;$v['pairing_phase']=$phase;$v['pending_pairing_id']='wsp-test';Write-State $v;Refuse ('refuse_'+$phase) 'PAIRING_RECOVERY_REQUIRED_BEFORE_EXCHANGE'
    }
    $v=Base-State;$v['pending_pairing_id']='wsp-test';Write-State $v;Refuse 'refuse_pending_without_phase' 'PAIRING_RECOVERY_REQUIRED_BEFORE_EXCHANGE'
    $v=Base-State;$v['data_root']=Join-Path $root 'different';Write-State $v;Refuse 'refuse_wrong_root' 'PAIRING_STATE_ROOT_MISMATCH'
    $v=Base-State;$v['package_owner']='foreign';Write-State $v;Refuse 'refuse_wrong_owner' 'PAIRING_STATE_OWNER_MISMATCH'
    '{not-json'|Set-Content -LiteralPath $path;Refuse 'refuse_corrupt_state' 'PAIRING_STATE_INVALID'
    $v=Base-State;$v['pairing_phase']='unknown';Write-State $v;Refuse 'refuse_unknown_phase' 'PAIRING_STATE_INVALID'
    $main=$ast.EndBlock.Statements|Where-Object {$_ -is [System.Management.Automation.Language.TryStatementAst] -and $_.Body.Extent.Text -match '\$exchange=Post-Pairing'}|Select-Object -Last 1
    $body=$main.Body.Extent.Text;$a=$body.IndexOf('$state=Read-PairingAdmission');$b=$body.IndexOf('$exchange=Post-Pairing');Need ($a-ge0 -and $a-lt$b) 'admission_before_exchange'
    # Fresh-install crash marker must be accepted as known pending, not malformed.
    $v=[ordered]@{}
    Initialize-PairingIdentity $v $install $data
    $v['paired']=$false;$v['pairing_phase']='credentials_pending';$v['pending_pairing_id']='wsp-test'
    Write-State $v;Refuse 'fresh_pending_identity_bound' 'PAIRING_RECOVERY_REQUIRED_BEFORE_EXCHANGE'
    # Actual distinct-process contention against an isolated test-only named mutex.
    $gateName='Global\SoknaPairingGateQA-'+[guid]::NewGuid().ToString('N')
    $held=$null;$job=$null
    try{
        $held=Enter-PairingGate $gateName
        $job=Start-Job -ArgumentList $helperText['Enter-PairingGate'],$helperText['Exit-PairingGate'],$gateName -ScriptBlock {
            param($enter,$exit,$name)
            . ([scriptblock]::Create($enter));. ([scriptblock]::Create($exit))
            $g=$null
            try{$g=Enter-PairingGate $name;'UNEXPECTED_GATE_ADMISSION'}catch{$_.Exception.Message}finally{Exit-PairingGate $g}
        }
        $null=Wait-Job -Job $job -Timeout 30
        Need ($job.State-eq'Completed') 'distinct_process_gate_job_completed'
        $out=@(Receive-Job -Job $job)
        Need ($out.Count-eq1 -and $out[0]-eq'PAIRING_CONCURRENT_OPERATION') 'distinct_process_gate_refused'
    }finally{
        if($null-ne$job){Remove-Job -Job $job -Force}
        Exit-PairingGate $held
    }
    $again=Enter-PairingGate $gateName
    try{Need ($null-ne$again) 'gate_released_after_exit'}finally{Exit-PairingGate $again}
    $gpos=$body.IndexOf('$gate=Enter-PairingGate')
    $ipos=$body.IndexOf('Initialize-PairingIdentity $state')
    $savepos=$body.IndexOf('Save-PairingState $state')
    Need ($gpos-ge0 -and $gpos-lt$a -and $ipos-gt$a -and $ipos-lt$b -and $ipos-lt$savepos) 'gate_and_identity_before_exchange'
    Need ($main.Finally.Extent.Text.Contains('Exit-PairingGate $gate')) 'gate_release_in_finally'
    [ordered]@{status='PASS_NATIVE_PS_STATE_ADMISSION_AND_PROCESS_GATE_ONLY';checks=$checks;native_scm_tested=$false;resume_tested=$false;production_authorized=$false;source_commit=$env:GITHUB_SHA}|ConvertTo-Json -Compress
}finally{Remove-Item -LiteralPath $root -Recurse -Force}
