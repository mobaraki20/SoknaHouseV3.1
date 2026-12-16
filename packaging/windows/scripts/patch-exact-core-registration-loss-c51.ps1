param([Parameter(Mandatory)][string]$Source,[Parameter(Mandatory)][string]$Destination)
$ErrorActionPreference='Stop'
if((Get-FileHash -LiteralPath $Source -Algorithm SHA256).Hash.ToLowerInvariant()-cne'f8d6cbe1c5a72a0eaffa6a31a69d690c0bdbb8d74382fac57280bd4a2e04db2e'){throw 'EXACT_CORE_PIN'}
$s=[IO.File]::ReadAllText($Source)
$a="  elseif(-not"+'$exists'+"){"+'$action'+"='INSTALL';"+'$reason'+"='missing'}"
if(([regex]::Matches($s,[regex]::Escape($a))).Count-ne1){throw 'EXACT_CORE_ANCHOR'}
$b=@'
  elseif($svcName-and-not[bool]$svc.Installed-and(Test-Path -LiteralPath $installed)){$action='BLOCKED';$reason='retained_binary_requires_recovery'}
  elseif($exists-and($current-notmatch'^\d+(\.\d+){0,3}([+-].*)?$'-or$ih-notmatch'^[a-f0-9]{64}$')){$action='BLOCKED';$reason='retained_binary_identity_unknown'}
  elseif(-not$exists){$action='INSTALL';$reason='missing'}
'@
$s=$s.Replace($a,$b.TrimEnd())
[IO.File]::WriteAllText($Destination,$s,[Text.UTF8Encoding]::new($false))
$tokens=$null;$errors=$null
$null=[System.Management.Automation.Language.Parser]::ParseFile($Destination,[ref]$tokens,[ref]$errors)
if($errors.Count){throw 'PATCHED_CORE_PARSE'}
