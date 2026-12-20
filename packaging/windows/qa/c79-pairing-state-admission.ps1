# Native PowerShell state admission only; no SCM or remote endpoint is touched.
$ErrorActionPreference='Stop'
$source=Join-Path $PSScriptRoot '../scripts/pair-windows-services.ps1'
$tokens=$null;$errors=$null
$ast=[System.Management.Automation.Language.Parser]::ParseFile((Resolve-Path $source).Path,[ref]$tokens,[ref]$errors)
if($errors.Count){throw ($errors|Out-String)}
$helperNames=@('Read-PairingAdmission','Enter-PairingGate','Exit-PairingGate','Initialize-PairingIdentity','Is-LoopbackOrigin','Assert-PairingLocalPath','Assert-PairingPrivateAcl','Open-PairingPrivateDirectory','Assert-PairingPrintRoot','Assert-NoDisasterRecovery','Pairing-Digest','Save-PairingCheckpoint','Read-PairingCheckpoint','Assert-PairingCheckpointIdentity','Get-PairingCheckpointStage','Get-PairingStateHash','Assert-PairingBinaryProof','Get-PairingCredentialProof','Assert-PairingCredentialProof','Read-ProvisionedPrintToken','Assert-PairingPrintProbe')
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
    $resumeDir=Join-Path $root 'protected'
    $journalPath=Join-Path $resumeDir 'checkpoint.dpapi'
    $ticket='ws1_'+('a'*24)+'_'+('b'*48)
    $id='wsp-'+('a'*24)
    $proofFile=Join-Path $root 'credential.fixture'
    [IO.File]::WriteAllText($proofFile,'synthetic credential')
    $proofPaths=[ordered]@{fixture=$proofFile}
    $record=[ordered]@{format='sokna-pairing-resume-v1';pairing_id=$id;code=$ticket;origin='http://127.0.0.1:18080/';install_root=$install;data_root=$data;start_runtime=$true;runtime_startup=@{Start=3;Delayed=0};hashes=(Get-PairingCredentialProof $proofPaths)}
    Save-PairingCheckpoint $journalPath $record
    $saved=Read-PairingCheckpoint $journalPath
    Need ($saved.code-ceq$ticket -and $saved.pairing_id-ceq$id -and -not([Text.Encoding]::UTF8.GetString([IO.File]::ReadAllBytes($journalPath))).Contains($ticket)) 'dpapi_checkpoint_roundtrip'
    $v=Base-State;$v['pairing_phase']='confirm_pending';$v['pending_pairing_id']=$id;Write-State $v
    $pending=Read-PairingAdmission $path $install $data -AllowCheckpoint
    Assert-PairingCheckpointIdentity $saved $pending $install $data '' ''
    Assert-PairingCredentialProof $saved $proofPaths
    Need $true 'same_ticket_checkpoint_admitted'
    function Expect-Refusal([scriptblock]$action,[string]$expected,[string]$name){
        $got='';try{&$action|Out-Null}catch{$got=$_.Exception.Message}
        Need ($got-eq$expected) $name
    }
    Expect-Refusal {Assert-PairingCheckpointIdentity $saved $pending $install $data ('ws1_'+('c'*24)+'_'+('d'*48)) ''} 'PAIRING_CHECKPOINT_TICKET_MISMATCH' 'different_ticket_refused'
    Expect-Refusal {Assert-PairingCheckpointIdentity $saved $pending $install $data '' 'http://127.0.0.1:18081/'} 'PAIRING_CHECKPOINT_ORIGIN_MISMATCH' 'different_origin_refused'
    Expect-Refusal {Assert-PairingCheckpointIdentity $saved $pending (Join-Path $root 'elsewhere') $data '' ''} 'PAIRING_CHECKPOINT_ROOT_MISMATCH' 'different_root_refused'
    [IO.File]::WriteAllText($proofFile,'tampered')
    Expect-Refusal {Assert-PairingCredentialProof $saved $proofPaths} 'PAIRING_CREDENTIAL_PROOF_MISMATCH' 'credential_tamper_refused'
    $raw=[IO.File]::ReadAllBytes($journalPath);$raw[($raw.Length-1)]=$raw[($raw.Length-1)]-bxor1;[IO.File]::WriteAllBytes($journalPath,$raw)
    Expect-Refusal {Read-PairingCheckpoint $journalPath} 'PAIRING_CHECKPOINT_INVALID' 'checkpoint_tamper_refused'
    # Only early stages can exchange/provision; ready (including C80 legacy)
    # must continue the same Confirm without either operation.
    $readyPos=$body.IndexOf('}elseif($stage-eq''ready''){')
    $readyEnd=$body.IndexOf('}else{throw ''PAIRING_CHECKPOINT_STAGE_INVALID''}',$readyPos)
    $readyBody=$body.Substring($readyPos,$readyEnd-$readyPos)
    Need ($readyPos-ge0-and$readyEnd-gt$readyPos-and-not$readyBody.Contains('Post-Pairing')-and-not$readyBody.Contains('--provision-file')-and$readyBody.Contains('Assert-PairingCredentialProof')) 'ready_resume_never_exchanges_or_provisions'
    $early=[pscustomobject][ordered]@{format='sokna-pairing-resume-v1';stage='exchange_pending';pairing_id=$id;code=$ticket;origin='http://127.0.0.1:18080/';install_root=$install;data_root=$data;start_runtime=$true;runtime_startup=@{Start=3;Delayed=0};runtime_instance='runtime-test';runtime_health_port=17621;runtime_exe_sha=('a'*64);print_exe_sha=('b'*64);bundle=$null;hashes=$null;previous_state_sha=''}
    $v=Base-State;Write-State $v;$stable=Read-PairingAdmission $path $install $data;$early.previous_state_sha=Get-PairingStateHash $path
    Assert-PairingCheckpointIdentity $early $stable $install $data '' '' $early.previous_state_sha
    Need $true 'early_same_predecessor_admitted'
    Expect-Refusal {Assert-PairingCheckpointIdentity $early $stable $install $data '' '' ('f'*64)} 'PAIRING_CHECKPOINT_STATE_MISMATCH' 'early_wrong_predecessor_refused'
    Expect-Refusal {Assert-PairingCheckpointIdentity $early $pending $install $data '' '' $early.previous_state_sha} 'PAIRING_CHECKPOINT_STATE_MISMATCH' 'exchange_stage_cannot_replay_pending'
    $early.stage='provision_pending'
    $v['pairing_phase']='credentials_pending';$v['pending_pairing_id']=$id;Write-State $v
    $earlyPending=Read-PairingAdmission $path $install $data -AllowCheckpoint
    Assert-PairingCheckpointIdentity $early $earlyPending $install $data '' '' (Get-PairingStateHash $path)
    Need $true 'provision_pending_same_ticket_admitted'
    Expect-Refusal {Assert-PairingCheckpointIdentity $early $pending $install $data '' '' (Get-PairingStateHash $path)} 'PAIRING_CHECKPOINT_STATE_MISMATCH' 'provision_stage_cannot_replay_confirm'
    $earlyPath=Join-Path $resumeDir 'early.dpapi';$early.stage='exchange_pending'
    Save-PairingCheckpoint $earlyPath $early
    $early.stage='provision_pending';$early.bundle=[pscustomobject]@{synthetic_secret=('a'*64)}
    Save-PairingCheckpoint $earlyPath $early -Replace
    $savedEarly=Read-PairingCheckpoint $earlyPath
    Need ($savedEarly.stage-ceq'provision_pending'-and$savedEarly.bundle.synthetic_secret-ceq('a'*64)) 'dpapi_atomic_stage_advance'
    $early.stage='ready';$early.bundle=$null
    Save-PairingCheckpoint $earlyPath $early -Replace
    $savedEarly=Read-PairingCheckpoint $earlyPath
    Need ($savedEarly.stage-ceq'ready'-and$null-eq$savedEarly.bundle) 'dpapi_bundle_removed_at_ready'
    $pre=$body.IndexOf('Save-PairingCheckpoint $checkpointPath $journal')
    $bundleSave=$body.IndexOf('Save-PairingCheckpoint $checkpointPath $journal -Replace',$b)
    $marker=$body.IndexOf('Save-PairingState $state')
    Need ($pre-ge0-and$pre-lt$b-and$bundleSave-gt$b-and$bundleSave-lt$marker) 'journal_before_exchange_and_mutation'
    $confirmPos=$body.IndexOf('Confirm-Pairing $endpoint $code $pairingId')
    $probePos=$body.IndexOf('Assert-PairingPrintProbe $baseUri $printProofToken')
    $startPos=$body.IndexOf('Set-DelayedAuto $PrintService',$probePos)
    Need ($confirmPos-ge0-and$probePos-gt$confirmPos-and$startPos-gt$probePos) 'confirmed_and_live_probe_before_start'
    # The actual setup-windows-components-v5 lifecycle writes v2.
    $v=Base-State;$v['format']='sokna-windows-services-install-state-v2';$v['transaction_id']='ins-synthetic';$v['component_actions']=@(@{component_id='runtime';action='KEEP'})
    Write-State $v
    $v2=Read-PairingAdmission $path $install $data
    Initialize-PairingIdentity $v2 $install $data
    Need ($v2['format']-ceq'sokna-windows-services-install-state-v2'-and$v2['transaction_id']-ceq'ins-synthetic'-and$v2['component_actions'][0].action-ceq'KEEP') 'v2_installer_receipt_preserved'
    $v['format']='sokna-windows-services-install-state-v3';Write-State $v;Refuse 'unknown_install_state_format_refused' 'PAIRING_STATE_INVALID'
    $defaultRoot=Join-Path $data 'print-worker';$customRoot=Join-Path $root 'custom-print'
    Assert-PairingPrintRoot $defaultRoot $defaultRoot @()
    Need $true 'default_print_root_admitted'
    Assert-PairingPrintRoot $customRoot $defaultRoot @($customRoot)
    Need $true 'bound_custom_print_root_admitted'
    Expect-Refusal {Assert-PairingPrintRoot $customRoot $defaultRoot @()} 'PAIRING_PRINT_DATA_ROOT_UNPROVEN' 'unbound_custom_print_root_refused'
    Expect-Refusal {Assert-PairingPrintRoot $customRoot $defaultRoot @($customRoot,$defaultRoot)} 'PAIRING_PRINT_DATA_ROOT_CONFLICT' 'conflicting_print_root_refused'
    Need ($body.IndexOf('Assert-PairingServiceBindings $runtimeExe')-lt$b -and $body.IndexOf('Assert-PairingServiceBindings $runtimeExe')-ge0) 'scm_and_data_root_proof_before_exchange'
    $recoveryRoot=Join-Path $root 'disaster-root'
    $otherRoot=Join-Path $root 'disaster-default'
    Assert-NoDisasterRecovery $recoveryRoot $otherRoot
    Need $true 'no_disaster_journal_admitted'
    $dir=Join-Path $otherRoot 'Installer\disaster-v1'
    New-Item -ItemType Directory -Path $dir -Force|Out-Null
    [IO.File]::WriteAllText((Join-Path $dir 'current.json'),'{}')
    Expect-Refusal {Assert-NoDisasterRecovery $recoveryRoot $otherRoot} 'DISASTER_RECOVERY_PENDING' 'default_disaster_journal_blocks_custom_pairing'
    Remove-Item -LiteralPath (Join-Path $dir 'current.json')
    $dir=Join-Path $recoveryRoot 'Installer\disaster-v1'
    New-Item -ItemType Directory -Path (Join-Path $dir 'current.json') -Force|Out-Null
    Expect-Refusal {Assert-NoDisasterRecovery $recoveryRoot $otherRoot} 'DISASTER_RECOVERY_PENDING' 'disaster_directory_marker_blocks_pairing'
    $disasterPos=$body.IndexOf('Assert-NoDisasterRecovery $DataRoot')
    Need ($disasterPos-gt$gpos-and$disasterPos-lt$a) 'privileged_disaster_guard_before_admission'
    [ordered]@{status='PASS_NATIVE_PS_CHECKPOINT_ADMISSION_AND_DPAPI_ONLY';checks=$checks;native_scm_tested=$false;resume_tested=$false;production_authorized=$false;source_commit=$env:GITHUB_SHA}|ConvertTo-Json -Compress
}finally{Remove-Item -LiteralPath $root -Recurse -Force}
