$ErrorActionPreference='Stop'
if($env:RUNNER_ENVIRONMENT-ne'github-hosted'){throw 'DISPOSABLE_RUNNER_REQUIRED'}
$proof=Join-Path $env:RUNNER_TEMP 'c75-f09-proof'
New-Item $proof -ItemType Directory -Force|Out-Null
function HashFile($p){(Get-FileHash -LiteralPath $p -Algorithm SHA256).Hash.ToLowerInvariant()}
function Need($ok,$code){if(!$ok){throw $code}}
$old=(Get-ChildItem exact1026 -Recurse -File -Filter 'SOKNA-Prerequisites-Setup-1.0.26.exe'|Select-Object -First 1).FullName
$build=Join-Path $env:RUNNER_TEMP 'c75-f09-build'
$new=(Get-ChildItem (Join-Path $build 'installer') -File -Filter 'SOKNA-Prerequisites-Setup-1.0.28.exe'|Select-Object -First 1).FullName
$helperBuilt=(Join-Path $build 'publish/SoknaPrerequisitesSetup.exe')
$lock=(Join-Path $build 'publish/release-lock.json')
Need (Test-Path $new) 'CURRENT_1028_BUILD_MISSING'
Need (Test-Path $helperBuilt) 'CURRENT_1028_HELPER_MISSING'
Need ((HashFile $old)-ceq'7cc82e5e03cba623ecbe3f64dbf13579f09bd7a28f7a8a1873e3a98db222b3e3') 'ORIGIN_1026_INSTALLER_PIN'
$newHash=HashFile $new
$builtHelperHash=HashFile $helperBuilt
$lockHash=HashFile $lock
Need ($lockHash-ceq'd710676304b95094af6d45ad651fd04460437abd5dcf48485eb90da8869dad7d') 'TARGET_1028_LOCK_PIN'
Need ((Get-Item $new).VersionInfo.ProductVersion -like '1.0.28*') 'TARGET_1028_PRODUCT_VERSION'
$target=Join-Path $env:RUNNER_TEMP 'f09 custom prerequisites root'
$key='HKLM:\SOFTWARE\Microsoft\Windows\CurrentVersion\Uninstall\{BF4DB10B-9F11-4A7A-8B02-1B090FC57B31}_is1'
$default=Join-Path $env:ProgramFiles 'SOKNA Prerequisites'
Need (!(Test-Path $key) -and !(Test-Path $default) -and !(Get-Service SoknaApache,SoknaMariaDB -ErrorAction SilentlyContinue)) 'RUNNER_NOT_CLEAN'
function Invoke-Setup($file,$label,$expected,$customPath=$null){
 $args=@('/VERYSILENT','/SUPPRESSMSGBOXES','/NORESTART','/SP-','/TASKS=""',('/LOG="'+(Join-Path $proof ($label+'.log'))+'"'))
 if($customPath){$args+=('/DIR="'+$customPath+'"')}
 $p=Start-Process -FilePath $file -ArgumentList $args -Wait -PassThru
 Need (($p.ExitCode-eq0)-eq$expected) ('UNEXPECTED_EXIT_'+$label+'_'+$p.ExitCode)
 return $p.ExitCode
}
$checks=[ordered]@{}
Invoke-Setup $old 'origin-1026-custom-root' $true $target|Out-Null
$helper=Join-Path $target 'SoknaPrerequisitesSetup.exe'
$installedLock=Join-Path $target 'release-lock.json'
$oldHelperBytes=[IO.File]::ReadAllBytes($helper)
$oldHelperHash=HashFile $helper
Need ($oldHelperHash-ceq'15c16bd1f79950bed0b2f015660af7206010f698553e283aa32cc7d3a4811902') 'ORIGIN_1026_HELPER_PIN'
Need ((HashFile $installedLock)-ceq'b621cdbfbc75746b2d6a6477d3816f3c452bb6214cbd855cf00cd9f134b63754') 'ORIGIN_1026_LOCK_PIN'
Set-Content (Join-Path $target 'owner-preserve.txt') 'C75 F09 disposable sentinel' -Encoding utf8NoBOM
$registered=Get-ItemProperty $key
Need ($registered.DisplayVersion-eq'1.0.26' -and [IO.Path]::GetFullPath($registered.InstallLocation).TrimEnd('\')-ieq$target.TrimEnd('\')) 'ORIGIN_REGISTRATION_NOT_CUSTOM_ROOT'
$checks.exact_1026_custom_root_installed=$true
Invoke-Setup $new 'upgrade-to-exact-1028' $true
$newHelperHash=HashFile $helper
Need ((Get-ItemProperty $key).DisplayVersion-eq'1.0.28' -and $newHelperHash-eq$builtHelperHash -and (HashFile $installedLock)-ceq$lockHash) 'EXACT_1028_UPGRADE_READBACK'
Need ((Get-Content (Join-Path $target 'owner-preserve.txt') -Raw).Trim()-ceq'C75 F09 disposable sentinel') 'SENTINEL_LOST_DURING_UPGRADE'
$newHelperBytes=[IO.File]::ReadAllBytes($helper)
$checks.exact_1028_upgrade_and_custom_root_preserved=$true
$checks.current_installer_built_from_modified_source=$true

# A missing DisplayVersion is recoverable only from exact current helper + lock.
Remove-ItemProperty $key DisplayVersion
Invoke-Setup $new 'missing-version-marker' $true
Need ((Get-ItemProperty $key).DisplayVersion-eq'1.0.28' -and (HashFile $helper)-ceq$newHelperHash) 'MISSING_VERSION_MARKER_NOT_RECOVERED'
$checks.missing_version_marker_recovered_from_exact_binary_and_lock=$true
# Unknown or newer versions must fail without changing helper, lock, or registry.
foreach($case in @(@('unknown-label','future version'),@('higher-version','1.0.99'))){
 Set-ItemProperty $key DisplayVersion $case[1]
 $beforeHelper=HashFile $helper;$beforeLock=HashFile $installedLock
 Invoke-Setup $new $case[0] $false
 Need ((HashFile $helper)-ceq$beforeHelper -and (HashFile $installedLock)-ceq$beforeLock -and (Get-ItemProperty $key).DisplayVersion-ceq$case[1]) ('REFUSAL_MUTATED_'+$case[0])
 $checks[$case[0]+'_refused_without_mutation']=$true
}
# A lower registered version conflicting with the installed higher helper must refuse.
Set-ItemProperty $key DisplayVersion '1.0.26'
Invoke-Setup $new 'registry-helper-conflict' $false
Need ((HashFile $helper)-ceq$newHelperHash -and (Get-ItemProperty $key).DisplayVersion-eq'1.0.26') 'REGISTRY_HELPER_CONFLICT_MUTATED'
$checks.registry_helper_version_conflict_refused=$true
# A binary/registry mismatch is also refused; restore exact bytes afterwards.
Set-ItemProperty $key DisplayVersion '1.0.28'
[IO.File]::WriteAllBytes($helper,$oldHelperBytes)
Invoke-Setup $new 'file-registry-conflict' $false
Need ((HashFile $helper)-ceq$oldHelperHash -and (Get-ItemProperty $key).DisplayVersion-eq'1.0.28') 'FILE_REGISTRY_CONFLICT_MUTATED'
[IO.File]::WriteAllBytes($helper,$newHelperBytes)
Need ((HashFile $helper)-ceq$newHelperHash) 'HELPER_RESTORE_FAILED'
$checks.file_registry_conflict_refused_without_mutation=$true
# Remove only the synthetic uninstall registration; retain exact helper, lock, and custom-root SCM ownership.
Remove-Item $key -Recurse -Force
$infra=Join-Path $target 'Infrastructure'
$apacheBin=Join-Path $infra 'Apache\bin';$apacheConf=Join-Path $infra 'Apache\conf'
$mariaBin=Join-Path $infra 'MariaDB\bin';$data=Join-Path $target 'Data\MariaDB'
New-Item $apacheBin,$apacheConf,$mariaBin,$data -ItemType Directory -Force|Out-Null
$httpd=Join-Path $apacheBin 'httpd.exe';$mysqld=Join-Path $mariaBin 'mysqld.exe'
Copy-Item $env:ComSpec $httpd;Copy-Item $env:ComSpec $mysqld
$conf=Join-Path $apacheConf 'httpd.conf';$ini=Join-Path $data 'my.ini'
Set-Content $conf 'ServerRoot "."' -Encoding ascii;Set-Content $ini '[mysqld]' -Encoding ascii
New-Service -Name SoknaApache -BinaryPathName ('"'+$httpd+'" -k runservice -n SoknaApache -f "'+$conf+'"') -StartupType Manual|Out-Null
New-Service -Name SoknaMariaDB -BinaryPathName ('"'+$mysqld+'" --defaults-file="'+$ini+'" SoknaMariaDB') -StartupType Manual|Out-Null
$apacheSvc=Get-CimInstance Win32_Service -Filter "Name='SoknaApache'"
$mariaSvc=Get-CimInstance Win32_Service -Filter "Name='SoknaMariaDB'"
Need ($apacheSvc -and $mariaSvc -and $apacheSvc.PathName.Contains($target) -and $mariaSvc.PathName.Contains($target)) 'SCM_CUSTOM_ROOT_FIXTURE_NOT_REGISTERED'
Need (!(Test-Path $key)) 'UNINSTALL_KEY_NOT_REMOVED'
Need (!(Test-Path $default)) 'DEFAULT_ROOT_PREEXISTS'
# Invoke with no /DIR. A universal installer must use the exact, matching SCM root or refuse safely.
$exit=Invoke-Setup $new 'missing-uninstall-with-custom-scm' $true
$defaultHelper=Join-Path $default 'SoknaPrerequisitesSetup.exe'
$defaultCreated=Test-Path $defaultHelper
$customUnchanged=(HashFile $helper)-ceq$newHelperHash
$customIdentityStillValid=(Test-Path $helper) -and (Test-Path $installedLock) -and $customUnchanged

# Conflicting or partial SCM ownership must fail closed without touching either root.
$serviceKey='HKLM:\SYSTEM\CurrentControlSet\Services\SoknaMariaDB'
$originalMariaImage=(Get-ItemProperty $serviceKey).ImagePath
$otherRoot=Join-Path $env:RUNNER_TEMP 'f09 conflicting maria root'
$otherBin=Join-Path $otherRoot 'Infrastructure\MariaDB\bin'
$otherData=Join-Path $otherRoot 'Data\MariaDB'
New-Item $otherBin,$otherData -ItemType Directory -Force|Out-Null
$otherExe=Join-Path $otherBin 'mysqld.exe';$otherIni=Join-Path $otherData 'my.ini'
Copy-Item $env:ComSpec $otherExe;Set-Content $otherIni '[mysqld]' -Encoding ascii
$conflictingImage='"'+$otherExe+'" --defaults-file="'+$otherIni+'" SoknaMariaDB'
Set-ItemProperty $serviceKey ImagePath $conflictingImage
Invoke-Setup $new 'conflicting-scm-roots' $false
Need ((HashFile $helper)-ceq$newHelperHash -and (Get-ItemProperty $key).DisplayVersion-eq'1.0.28' -and !(Test-Path $default)) 'SCM_ROOT_CONFLICT_MUTATED'
$checks.conflicting_scm_roots_refused_without_mutation=$true
Set-ItemProperty $serviceKey ImagePath $originalMariaImage
Remove-ItemProperty $serviceKey ImagePath
Invoke-Setup $new 'partial-scm-identity' $false
Need ((HashFile $helper)-ceq$newHelperHash -and (Get-ItemProperty $key).DisplayVersion-eq'1.0.28' -and !(Test-Path $default)) 'SCM_PARTIAL_IDENTITY_MUTATED'
$checks.partial_scm_identity_refused_without_mutation=$true
Set-ItemProperty $serviceKey ImagePath $originalMariaImage

$receipt=[ordered]@{
 format='scm-ops-prerequisites-c75-f09-v1'
 source_commit=$env:GITHUB_SHA
 status=if($defaultCreated -and $customIdentityStillValid){'FAIL_F09_SCM_OWNER_IGNORED_PARALLEL_INSTALL'}elseif($customIdentityStillValid -and !$defaultCreated -and $exit-ne0){'PASS_F09_SCM_OWNER_FAIL_CLOSED'}elseif($customIdentityStillValid -and !$defaultCreated -and $exit-eq0 -and (Test-Path $key) -and [IO.Path]::GetFullPath((Get-ItemProperty $key).InstallLocation).TrimEnd('\')-ieq$target.TrimEnd('\')){'PASS_F09_SCM_ROOT_RECOVERED'}else{'FAIL_F09_UNEXPECTED_POST_STATE'}
 exact_1026_installer_sha256=(HashFile $old)
 exact_1028_installer_sha256=$newHash
 exact_1028_helper_sha256=$builtHelperHash
 exact_1028_lock_sha256=$lockHash
 installed_custom_root=$target
 scm_apache_image=$apacheSvc.PathName
 scm_mariadb_image=$mariaSvc.PathName
 setup_exit_code=$exit
 default_root_created=$defaultCreated
 custom_root_identity_preserved=$customIdentityStillValid
 checks=$checks
 production_authorized=$false
}|ConvertTo-Json -Depth 8
$receipt|Set-Content (Join-Path $proof 'f09-receipt.json') -Encoding utf8NoBOM
if($receipt -notmatch 'PASS_F09_'){throw $receipt}
