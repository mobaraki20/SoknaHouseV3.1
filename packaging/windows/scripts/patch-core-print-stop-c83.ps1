param([Parameter(Mandatory)][string]$CorePath)
$ErrorActionPreference='Stop'
Set-StrictMode -Version Latest
$oldHash='f9432e052458b61a700075412bb21243e8db924abd075044f10a310e09027960'
if((Get-FileHash -LiteralPath $CorePath -Algorithm SHA256).Hash.ToLowerInvariant()-cne$oldHash){throw 'C83_CORE_BASE_DRIFT'}
$script:code=[IO.File]::ReadAllText($CorePath)
function ReplaceExact([string]$old,[string]$new){
    $new=$new.Replace("`r`n","`n")
    $i=$script:code.IndexOf($old,[StringComparison]::Ordinal)
    if($i-lt0-or$script:code.IndexOf($old,$i+$old.Length,[StringComparison]::Ordinal)-ge0){throw 'C83_PATCH_ANCHOR_DRIFT'}
    $script:code=$script:code.Substring(0,$i)+$new+$script:code.Substring($i+$old.Length)
}
$functions=@'
# The unchanged Runtime supervises Print Worker every two seconds. Fence the
# owned SCM registration before stopping it, so neither Runtime nor SCM
# recovery can restart the old executable during an installer transaction.
function Read-PrintFenceState([string]$root){
  $probe=Service-Info 'SoknaPrintWorker'
  $expected=Join-Path $root 'Service\Sokna.PrintAgent.Service.exe'
  if(-not$probe.Installed-or-not(Owned $probe.ImagePath $root)-or-not[IO.Path]::GetFullPath((Service-Exe $probe.ImagePath)).Equals([IO.Path]::GetFullPath($expected),[StringComparison]::OrdinalIgnoreCase)){throw 'PRINT_STOP_OWNERSHIP_UNVERIFIED'}
  $p=Get-ItemProperty -LiteralPath 'HKLM:\SYSTEM\CurrentControlSet\Services\SoknaPrintWorker' -ErrorAction Stop
  $start=[int]$p.Start;$delayed=Prop $p 'DelayedAutoStart' $null
  if($start-notin@(2,3,4)-or($null-ne$delayed-and[int]$delayed-notin@(0,1))){throw 'PRINT_STOP_STARTUP_UNVERIFIED'}
  [pscustomobject]@{Start=$start;Delayed=$delayed;ImagePath=$probe.ImagePath}
}
function Fence-PrintStop([string]$root){
  $before=Read-PrintFenceState $root
  if($before.Start-ne4){Set-Service -Name 'SoknaPrintWorker' -StartupType Disabled -ErrorAction Stop}
  $after=Read-PrintFenceState $root
  if($after.Start-ne4-or$after.ImagePath-ne$before.ImagePath){throw 'PRINT_STOP_FENCE_UNVERIFIED'}
  Event 'print_stop_restart_fenced' 'completed' @{service='SoknaPrintWorker';startup_disabled=$true;runtime_untouched=$true}
}
function Restore-PrintStartup($snapshot){
  $prior=$snapshot.PrintFence;$now=Read-PrintFenceState $snapshot.Root
  if($now.ImagePath-ne$prior.ImagePath){throw 'PRINT_ROLLBACK_REGISTRATION_CHANGED'}
  $svc=Get-Service 'SoknaPrintWorker' -ErrorAction Stop
  try{
    if($snapshot.WasRunning){
      if($svc.Status-eq'StopPending'){$svc.WaitForStatus('Stopped',[TimeSpan]::FromSeconds(30))}
      if($svc.Status-eq'StartPending'){$svc.WaitForStatus('Running',[TimeSpan]::FromSeconds(25))}
      if($svc.Status-eq'Stopped'){
        Set-Service -Name 'SoknaPrintWorker' -StartupType Manual -ErrorAction Stop
        Start-Svc 'SoknaPrintWorker'
      }
    }elseif($svc.Status-ne'Stopped'){Stop-Svc 'SoknaPrintWorker' $snapshot.Root}
  }finally{$svc.Dispose()}
  $mode=switch($prior.Start){2{'Automatic'};3{'Manual'};4{'Disabled'};default{throw 'PRINT_ROLLBACK_STARTUP_INVALID'}}
  Set-Service -Name 'SoknaPrintWorker' -StartupType $mode -ErrorAction Stop
  $key='HKLM:\SYSTEM\CurrentControlSet\Services\SoknaPrintWorker'
  if($null-ne$prior.Delayed){Set-ItemProperty -LiteralPath $key -Name DelayedAutoStart -Type DWord -Value ([int]$prior.Delayed) -ErrorAction Stop}
  elseif((Get-ItemProperty -LiteralPath $key).PSObject.Properties.Name-contains'DelayedAutoStart'){Remove-ItemProperty -LiteralPath $key -Name DelayedAutoStart -ErrorAction Stop}
  $check=Read-PrintFenceState $snapshot.Root;$status=Service-Info 'SoknaPrintWorker'
  if($check.Start-ne$prior.Start-or$check.Delayed-ne$prior.Delayed-or$check.ImagePath-ne$prior.ImagePath-or($snapshot.WasRunning-and$status.State-ne'Running')-or(-not$snapshot.WasRunning-and$status.State-ne'Stopped')){throw 'PRINT_ROLLBACK_STARTUP_READBACK_FAILED'}
  Event 'print_stop_startup_restored' 'completed' @{service='SoknaPrintWorker';startup_restored=$true}
}
'@
ReplaceExact 'function Stop-Svc([string]$name,[string]$ownedRoot){' ($functions+"`nfunction Stop-Svc([string]`$name,[string]`$ownedRoot){")
ReplaceExact '  $processId=[uint32]$probe.ProcessId' @'
  if($name-eq'SoknaPrintWorker'){
    Fence-PrintStop $ownedRoot
    $probe=Service-Info $name
    if(-not$probe.Installed){throw 'PRINT_STOP_REGISTRATION_LOST'}
  }
  $processId=[uint32]$probe.ProcessId
'@
ReplaceExact 'WasRunning=$(if($svc){[bool]$svc.WasRunning}else{$false})}}' 'WasRunning=$(if($svc){[bool]$svc.WasRunning}else{$false});PrintFence=$(if($id-eq''print-agent''-and$svc.Installed){Read-PrintFenceState $root}else{$null})}}'
ReplaceExact '$s=$Snapshots[$id];if($s.Service){Delete-Svc $s.Service $s.Root}' @'
$s=$Snapshots[$id];if($id-eq'print-agent'-and$null-ne$s.PrintFence-and(Owned-TreeHash $s.Root)-eq$s.BeforeHash){$present=Service-Info 'SoknaPrintWorker';if($present.Installed-and$present.ImagePath-eq$s.PrintFence.ImagePath){Restore-PrintStartup $s;Event 'print_rollback_original_registration_preserved' 'completed';return}};if($s.Service){Delete-Svc $s.Service $s.Root}
'@
ReplaceExact "'print-agent'{Create-Svc 'SoknaPrintWorker' (Simple-Cmd `$printExe) 'SOKNA Print Worker' `$true;if(`$s.WasRunning){Start-Svc 'SoknaPrintWorker'}}" "'print-agent'{Create-Svc 'SoknaPrintWorker' `$s.PrintFence.ImagePath 'SOKNA Print Worker' `$false;Restore-PrintStartup `$s}"
[IO.File]::WriteAllText($CorePath,$script:code,[Text.UTF8Encoding]::new($false))
$tokens=$null;$errors=$null
$null=[System.Management.Automation.Language.Parser]::ParseFile($CorePath,[ref]$tokens,[ref]$errors)
if($errors.Count-ne0){throw 'C83_PATCHED_CORE_PARSE'}
