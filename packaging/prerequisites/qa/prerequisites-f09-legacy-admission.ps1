# Native split-root shell admission of original 1.0.22 stable / QA1; not a DB upgrade.
$ErrorActionPreference='Stop'
if($env:RUNNER_ENVIRONMENT-ne'github-hosted'){throw 'DISPOSABLE_RUNNER_REQUIRED'}
$proof=Join-Path $env:RUNNER_TEMP 'f09-custom-folder-proof'
New-Item $proof -ItemType Directory -Force|Out-Null
$key='HKLM:\SOFTWARE\Microsoft\Windows\CurrentVersion\Uninstall\{BF4DB10B-9F11-4A7A-8B02-1B090FC57B31}_is1'
$default=Join-Path $env:ProgramFiles 'SOKNA Prerequisites'
$root=Join-Path $env:RUNNER_TEMP 'f09-service-and-data-root'
$custom=Join-Path $env:RUNNER_TEMP 'f09 unknown shell location'
function Need($ok,$code){if(!$ok){throw $code}}
function Hash($p){(Get-FileHash -LiteralPath $p -Algorithm SHA256).Hash.ToLowerInvariant()}
Need (!(Test-Path $key) -and !(Test-Path $default) -and !(Test-Path $root) -and !(Test-Path $custom) -and !(Get-Service SoknaApache,SoknaMariaDB -ErrorAction SilentlyContinue)) 'RUNNER_NOT_CLEAN'
$candidateManifest=Get-Content 'exact1030/kit-manifest.json' -Raw|ConvertFrom-Json
Need ($candidateManifest.source_commit-ceq$env:GITHUB_SHA -and $candidateManifest.version-ceq'1.0.30' -and $candidateManifest.status-ceq'QA_ONLY_NOT_INSTALL' -and !$candidateManifest.production_authorized -and $candidateManifest.files.Count-eq8) 'SAME_RUN_KIT_IDENTITY'
foreach($f in $candidateManifest.files){Need ($f.file-eq[IO.Path]::GetFileName($f.file)) 'KIT_PATH';$p=Join-Path 'exact1030' $f.file;Need ((Get-Item $p).Length-eq$f.size -and (Hash $p)-ceq$f.sha256) ('KIT_PIN_'+$f.file)}
$setup=(Resolve-Path 'exact1030/SOKNA-Prerequisites-Setup-1.0.30.exe').Path
$index=Get-Content 'exact1030/artifact-index.json' -Raw|ConvertFrom-Json
Need ($index.version-ceq'1.0.30' -and (Hash $setup)-ceq$index.sha256 -and (Hash $setup)-ceq$env:F09_TARGET_EXE_SHA) 'EXACT_TARGET_PIN'
Need ($env:F09_TARGET_HELPER_SHA-match'^[0-9a-f]{64}$') 'TARGET_HELPER_PIN_REQUIRED'
$old=(Get-ChildItem legacy -Recurse -File -Filter $env:EXE|Select-Object -First 1).FullName
Need ((Hash $old)-ceq$env:PIN) 'ORIGIN_PIN'
$oldVersion=$env:ORIGIN
$oldHelperPin=$env:ORIGIN_HELPER_PIN
Need ($oldVersion-in@('1.0.22-qa.1','1.0.22','1.0.23','1.0.24','1.0.25') -and $oldHelperPin-match'^[0-9a-f]{64}$') 'ORIGIN_IDENTITY_REQUIRED'
$helper=Join-Path $custom 'SoknaPrerequisitesSetup.exe'
$lock=Join-Path $custom 'release-lock.json'
$checks=[ordered]@{}
$p=Start-Process $old -ArgumentList @('/VERYSILENT','/SUPPRESSMSGBOXES','/NORESTART','/SP-',('/DIR="'+$custom+'"'),'/TASKS=""') -PassThru -Wait
Need ($p.ExitCode-eq0 -and (Hash $helper)-ceq$oldHelperPin -and (Hash $lock)-ceq'd911181a462629459fe9941ae38ff652ac8d4be520185c257b4a68c984738d3b') 'ORIGIN_IDENTITY'
Need ((Get-ItemProperty $key).InstallLocation.TrimEnd('\')-ieq$custom -and (Get-ItemProperty $key).DisplayVersion-ceq$oldVersion) 'ORIGIN_LOCATION_AND_LABEL'
# Real vendor executables and actual SCM registrations, deliberately stopped:
# this is an admission-only test, not a second DB upgrade test.
$apZip=(Resolve-Path 'exact1030/httpd-2.4.72-261209-Win64-VS18.zip').Path
$msi=(Resolve-Path 'exact1030/mariadb-11.4.14-winx64.msi').Path
Need ((Hash $apZip)-ceq'12940ba85884332b3cbf6c0e3b03dd74819087df6bc42032b4105b7d847c61a2' -and (Hash $msi)-ceq'a5ce9558d2af6fd960185719a2b0659a2dd9dc91ef0ef772d22b7ce241a72c3c') 'VENDOR_INPUT_PIN'
$ap=Join-Path $root 'Infrastructure\Apache';$mdb=Join-Path $root 'Infrastructure\MariaDB';$data=Join-Path $root 'Data\MariaDB'
New-Item (Split-Path $ap),$data -ItemType Directory -Force|Out-Null
Expand-Archive $apZip "$root/apache-dist"
Move-Item "$root/apache-dist/Apache24" $ap
$p=Start-Process msiexec.exe -ArgumentList @('/i',('"'+$msi+'"'),('INSTALLDIR="'+$mdb+'"'),'ADDLOCAL=MYSQLSERVER,Client,SharedLibraries','REMOVE=DBInstance,DEVEL,HeidiSQL','/qn','/norestart',('/l*v "'+$proof+'\vendor-msi.log"')) -Wait -PassThru
Need ($p.ExitCode-eq0) 'FIXTURE_VENDOR_INSTALL'
$httpd=Join-Path $ap 'bin\httpd.exe';$conf=Join-Path $ap 'conf\httpd.conf';$ini=Join-Path $data 'my.ini'
$maria=(Get-ChildItem "$mdb/bin" -File|Where-Object Name -in @('mysqld.exe','mariadbd.exe')|Select-Object -First 1).FullName
Need ((Test-Path $httpd) -and (Test-Path $maria)) 'NATIVE_EXECUTABLES_MISSING'
$aps=$ap.Replace('\','/')
@("ServerRoot `"$aps`"",'Listen 127.0.0.1:18080','ServerName 127.0.0.1:18080','LoadModule authz_core_module modules/mod_authz_core.so',"DocumentRoot `"$aps/htdocs`"", "ErrorLog `"$aps/logs/error.log`"")|Set-Content $conf -Encoding ascii
Set-Content $ini "[mysqld]`r`ndatadir=$($data.Replace('\','/'))`r`nport=3306" -Encoding ascii
$sentinel=Join-Path $data 'qa-retained-data.txt';Set-Content $sentinel 'retained, not a database' -Encoding ascii
New-Service -Name SoknaApache -BinaryPathName ('"'+$httpd+'" -k runservice -n SoknaApache -f "'+$conf+'"') -StartupType Manual|Out-Null
New-Service -Name SoknaMariaDB -BinaryPathName ('"'+$maria+'" --defaults-file="'+$ini+'" SoknaMariaDB') -StartupType Manual|Out-Null
$before=@{};foreach($f in @($httpd,$maria,$conf,$ini,$sentinel)){$before[$f]=Hash $f}
$beforeScm=@(Get-CimInstance Win32_Service|Where-Object Name -in @('SoknaApache','SoknaMariaDB')|Sort-Object Name|ForEach-Object {$_.PathName})
$checks.native_service_registrations=$true
function Preserved {
 foreach($f in $before.Keys){Need ((Hash $f)-ceq$before[$f]) ('PROTECTED_FILE_CHANGED:'+ $f)}
 $afterScm=@(Get-CimInstance Win32_Service|Where-Object Name -in @('SoknaApache','SoknaMariaDB')|Sort-Object Name|ForEach-Object {$_.PathName})
 Need (($beforeScm -join "`n")-ceq($afterScm -join "`n") -and (Get-Service SoknaApache).Status-eq'Stopped' -and (Get-Service SoknaMariaDB).Status-eq'Stopped') 'SERVICE_STATE_CHANGED'
 Need (!(Test-Path "$root/SoknaPrerequisitesSetup.exe") -and !(Test-Path $default)) 'PARALLEL_SHELL_CREATED'
}
function RunTarget($label){
 $log=Join-Path $proof ($label+'.log')
 $p=Start-Process $setup -ArgumentList @('/VERYSILENT','/SUPPRESSMSGBOXES','/NORESTART','/SP-',('/LOG="'+$log+'"'),'/TASKS=""') -PassThru -Wait
 return $p.ExitCode
}
try{
 # Negative: a different QA label must not become trusted by numeric normalization.
 $badLabel=if($oldVersion-eq'1.0.22-qa.1'){'1.0.22-qa.2'}else{$oldVersion+'-qa.1'}
 Set-ItemProperty $key DisplayVersion $badLabel
 Need ((RunTarget 'wrong-label')-ne0) 'UNKNOWN_LABEL_ACCEPTED'
 Need ((Get-Content "$proof/wrong-label.log" -Raw)-match 'UNKNOWN_REGISTERED_LABEL') 'WRONG_LABEL_REASON'
 Need ((Hash $helper)-ceq$oldHelperPin -and (Hash $lock)-ceq'd911181a462629459fe9941ae38ff652ac8d4be520185c257b4a68c984738d3b') 'WRONG_LABEL_MUTATED'
 Preserved
 $checks.wrong_label_refused_without_mutation=$true
 Set-ItemProperty $key DisplayVersion $oldVersion
 Need ((RunTarget 'registered-direct-upgrade')-eq0) 'LEGACY_DIRECT_UPGRADE_FAILED'
 $r=Get-ItemProperty $key
 Need ($r.DisplayVersion-ceq'1.0.30' -and $r.InstallLocation.TrimEnd('\')-ieq$custom) 'UPGRADED_LOCATION_VERSION'
 Need ((Hash $helper)-ceq$env:F09_TARGET_HELPER_SHA -and (Hash $lock)-ceq'd710676304b95094af6d45ad651fd04460437abd5dcf48485eb90da8869dad7d') 'UPGRADED_PAYLOAD'
 Preserved
 $checks.exact_original_shell_upgraded_no_parallel_root=$true
 [ordered]@{status='PASS_F09_LEGACY_SPLIT_SHELL_ADMISSION';origin=$oldVersion;source_commit=$env:GITHUB_SHA;origin_helper_sha256=$oldHelperPin;target_exe_sha256=Hash $setup;target_helper_sha256=Hash $helper;checks=$checks;services_started=$false;infrastructure_upgrade_tested=$false;production_authorized=$false}|ConvertTo-Json -Depth 5|Set-Content "$proof/legacy-admission-receipt.json" -Encoding utf8
}finally{
 foreach($svc in @('SoknaApache','SoknaMariaDB')){if(Get-Service $svc -ErrorAction SilentlyContinue){& sc.exe delete $svc|Out-Null}}
}
