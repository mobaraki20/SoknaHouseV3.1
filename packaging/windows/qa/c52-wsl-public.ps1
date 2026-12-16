$ErrorActionPreference='Stop'
Set-StrictMode -Version Latest
if($env:GITHUB_ACTIONS-ne'true'-or$env:RUNNER_ENVIRONMENT-ne'github-hosted'-or$env:RUNNER_OS-ne'Windows'){throw 'DISPOSABLE_ONLY'}
$out=Join-Path $env:RUNNER_TEMP 'c52-wsl-proof'
New-Item $out -ItemType Directory -Force|Out-Null
$r=[ordered]@{status='NOT_QUALIFIED';wsl_imported=$false;php=$null;linux_public_installed=$false;windows_loopback_reachable=$false;paired=$false;production_authorized=$false;failure=$null}
$distro='SoknaC52-'+$env:GITHUB_RUN_ID+'-'+$env:GITHUB_RUN_ATTEMPT
$owned=Join-Path $env:RUNNER_TEMP $distro
function Need([bool]$b,[string]$why){if(!$b){throw $why}}
function Wsl([string[]]$argsList){
 $raw=& wsl.exe -d $distro -u root -- @argsList
 Need ($LASTEXITCODE-eq0) 'WSL_COMMAND_FAILED'
 return $raw
}
try{
 $archive=(Resolve-Path 'linux-fixture/rootfs.tar.gz').Path
 $expected=((Get-Content 'linux-fixture/SHA256SUMS' -Raw)-split '\s+')[0]
 Need ((Get-FileHash $archive).Hash.ToLowerInvariant()-ceq$expected) 'ROOTFS_DIGEST'
 $kd=@(Get-ChildItem exact-kd -Filter '*.zip' -File|Where-Object{(Get-FileHash $_.FullName).Hash.ToLowerInvariant()-ceq'ba331122eada5935e374ddb878807bf36fdcd850e24f6cd833d3e9f4c0573422'})
 Need ($kd.Count-eq1) 'EXACT_KD_CLEAN_NOT_FOUND'
 Need (!(Test-Path $owned)) 'FIXTURE_ROOT_EXISTS'
 New-Item $owned -ItemType Directory|Out-Null
 & wsl.exe --import $distro $owned $archive --version 1
 Need ($LASTEXITCODE-eq0) 'WSL1_IMPORT_FAILED'
 $r.wsl_imported=$true
 $r.php=(Wsl @('php','-r','echo PHP_VERSION;'))-join ''
 $linuxZip=(Wsl @('wslpath','-a',($kd[0].FullName.Replace('\','/'))))-join ''
 $script=(Wsl @('wslpath','-a',((Resolve-Path 'packaging/windows/qa/c52-wsl-public.sh').Path.Replace('\','/'))))-join ''
 # Git checkout on Windows can use CRLF. Normalize only the lab shell script.
 $tempScript=Join-Path $env:RUNNER_TEMP 'c52-wsl-lf.sh'
 $raw=Get-Content 'packaging/windows/qa/c52-wsl-public.sh' -Raw
 [IO.File]::WriteAllText($tempScript,$raw.Replace("`r`n","`n"),[Text.UTF8Encoding]::new($false))
 $script=(Wsl @('wslpath','-a',($tempScript.Replace('\','/'))))-join ''
 Wsl @('bash',$script,$linuxZip)|Write-Host
 $s=Invoke-RestMethod 'http://127.0.0.1:18080/setup/api.php?action=status' -TimeoutSec 10
 Need ([bool]$s.success -and [bool]$s.setup.installed) 'WINDOWS_LOOPBACK_KD_STATUS'
 $r.linux_public_installed=$true
 $r.windows_loopback_reachable=$true
 $r.status='PASS_LINUX_PUBLIC_KD_WSL1_FIXTURE_NOT_PAIRED'
}catch{
 $r.failure=$_.Exception.Message
 throw
}finally{
 $r|ConvertTo-Json -Depth 6|Set-Content "$out/receipt.json" -Encoding utf8
 if($r.wsl_imported){& wsl.exe --terminate $distro|Out-Null;& wsl.exe --unregister $distro|Out-Null}
}
