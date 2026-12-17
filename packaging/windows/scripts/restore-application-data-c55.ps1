param(
 [Parameter(Mandatory)][string]$BackupRoot,
 [Parameter(Mandatory)][string]$ManifestSha256,
 [Parameter(Mandatory)][string]$LocalRoot,
 [switch]$Apply
)
# Exact scoped application file recovery following an independently verified
# logical SQL restore. Does not install, start/stop services, change ACL,
# restore physical MariaDB files, or edit business/configuration data.
$ErrorActionPreference='Stop'
Set-StrictMode -Version Latest
function Need([bool]$ok,[string]$code){if(!$ok){throw $code}}
function Full([string]$p){[IO.Path]::GetFullPath($p).TrimEnd('\')}
function Same([string]$a,[string]$b){(Full $a).Equals((Full $b),[StringComparison]::OrdinalIgnoreCase)}
function Sha([string]$p){
 $f=[IO.File]::Open($p,[IO.FileMode]::Open,[IO.FileAccess]::Read,[IO.FileShare]::Read)
 try{$h=[Security.Cryptography.SHA256]::Create();try{[BitConverter]::ToString($h.ComputeHash($f)).Replace('-','').ToLowerInvariant()}finally{$h.Dispose()}}finally{$f.Dispose()}
}
function SafePath([string]$p){
 $p=Full $p
 Need ($p-match'^[A-Za-z]:\\' -and !$p.Substring(3).Contains(':')) 'LOCAL_ABSOLUTE_PATH_REQUIRED'
 for($q=$p;$q;){
  if([IO.File]::Exists($q)-or[IO.Directory]::Exists($q)){
   Need (([IO.File]::GetAttributes($q)-band[IO.FileAttributes]::ReparsePoint)-eq0) 'REPARSE_REFUSED'
  }elseif(Test-Path -LiteralPath $q){throw 'UNKNOWN_PATH_TYPE'}
  $next=[IO.Path]::GetDirectoryName($q);if(!$next-or$next-eq$q){break};$q=$next
 }
}
$phase='preflight';$copied=0;$existing=0;$excluded=0
try{
 $principal=[Security.Principal.WindowsPrincipal]::new([Security.Principal.WindowsIdentity]::GetCurrent())
 Need ($principal.IsInRole([Security.Principal.WindowsBuiltInRole]::Administrator)) 'ADMIN_REQUIRED'
 $backup=Full $BackupRoot;$root=Full $LocalRoot
 foreach($p in @($backup,$root)){SafePath $p;Need ([IO.Directory]::Exists($p)) 'ROOT_MISSING'}
 Need (!(Same $backup $root)-and !$backup.StartsWith($root+'\',[StringComparison]::OrdinalIgnoreCase)-and !$root.StartsWith($backup+'\',[StringComparison]::OrdinalIgnoreCase)) 'BACKUP_DESTINATION_OVERLAP'
 $data=Join-Path $root 'Data';$dbdir=Join-Path $data 'MariaDB'
 $src=Join-Path $backup 'local\Data';$manifest=Join-Path $backup 'source.json'
 foreach($p in @($data,$dbdir,$src,$manifest)){SafePath $p;Need (Test-Path -LiteralPath $p) 'REQUIRED_PATH_MISSING'}
 Need ($ManifestSha256-match'^[a-f0-9]{64}$'-and(Sha $manifest)-ceq$ManifestSha256) 'MANIFEST_SHA_MISMATCH'
 $m=Get-Content -LiteralPath $manifest -Raw|ConvertFrom-Json
 $pins=@{};foreach($x in $m.files.PSObject.Properties){Need (!$pins.ContainsKey($x.Name)-and([string]$x.Value)-match'^[a-f0-9]{64}$') 'MANIFEST_PIN_FORMAT';$pins[$x.Name]=[string]$x.Value}
 foreach($n in @('config.php','install.lock','.sokna-installation.json')){
  $p=if($n-eq'.sokna-installation.json'){Join-Path $root ('Web\'+$n)}else{Join-Path $root $n}
  SafePath $p;Need ($pins.ContainsKey('local/'+$n)-and(Sha $p)-ceq$pins['local/'+$n]) 'RETAINED_IDENTITY_MISMATCH'
 }
 $php=Join-Path $root 'Infrastructure\PHP\php.exe';SafePath $php
 Need ([IO.File]::Exists($php)) 'EXACT_LOCAL_PHP_REQUIRED'
 # Actual active MariaDB datadir, via the retained Local config, without
 # putting the password in arguments, environment variables, or receipts.
 $probe=@'
$c=require $argv[1];$d=$c['db'];if(($d['host']??null)!=='127.0.0.1'||!preg_match('/^[A-Za-z0-9_]+$/D',(string)$d['name']))exit(2);
$p=new PDO('mysql:host=127.0.0.1;port='.(int)$d['port'].';dbname='.$d['name'].';charset=utf8mb4',$d['user'],$d['pass'],[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
echo json_encode(['datadir'=>$p->query('SELECT @@datadir')->fetchColumn(),'migrations'=>(int)$p->query('SELECT COUNT(*) FROM schema_migrations')->fetchColumn()]);
'@
 $json=& $php -c (Join-Path (Split-Path $php -Parent) 'php.ini') -d display_errors=0 -d log_errors=0 -r $probe (Join-Path $root 'config.php') 2>$null
 Need ($LASTEXITCODE-eq0) 'ACTUAL_DB_PROBE_FAILED'
 $actual=$json|ConvertFrom-Json
 Need ((Same ([string]$actual.datadir) $dbdir)-and[int]$actual.migrations-eq97) 'ACTUAL_DATADIR_OR_LEDGER_MISMATCH'
 foreach($name in @('SoknaApache','SoknaRuntime','SoknaPrintWorker','SoknaMaintenanceSupervisor')){
  $svc=Get-Service -Name $name -ErrorAction SilentlyContinue
  if($svc){Need ($svc.Status-eq'Stopped') 'APPLICATION_WRITER_NOT_QUIESCENT'}
 }
 $phase='inventory';$rows=@();$seen=@{}
 foreach($k in $pins.Keys){
  if(!$k.StartsWith('local/Data/',[StringComparison]::Ordinal)){continue}
  $rel=$k.Substring('local/Data/'.Length)
  $parts=$rel.Split('/')
  Need ($parts.Count-gt0 -and @($parts|Where-Object{!$_-or$_-in@('.','..')-or$_-match'[:\\<>"|?*]'-or$_.EndsWith('.')-or$_.EndsWith(' ')-or$_-match'^(CON|PRN|AUX|NUL|COM[1-9]|LPT[1-9])(\.|$)'}).Count-eq0) 'UNSAFE_RELATIVE_PATH'
  Need (!$seen.ContainsKey($rel)) 'DUPLICATE_PATH';$seen[$rel]=$true
  if($parts[0]-ieq'MariaDB'){$excluded++;continue}
  $f=Join-Path $src ($rel.Replace('/','\'));$d=Join-Path $data ($rel.Replace('/','\'))
  SafePath $f;SafePath $d
  Need ((Full $d).StartsWith((Full $data)+'\',[StringComparison]::OrdinalIgnoreCase)-and !(Full $d).StartsWith((Full $dbdir)+'\',[StringComparison]::OrdinalIgnoreCase)-and !(Same $d $dbdir)) 'DESTINATION_SCOPE'
  Need ([IO.File]::Exists($f)-and(Sha $f)-ceq$pins[$k]) 'SOURCE_APP_HASH_MISMATCH'
  if([IO.File]::Exists($d)){Need ((Sha $d)-ceq$pins[$k]) 'DESTINATION_CONFLICT';$existing++}
  else{Need (![IO.Directory]::Exists($d)) 'DESTINATION_CONFLICT'}
  $rows+=@([pscustomobject]@{source=$f;target=$d;sha=$pins[$k]})
 }
 Need ($rows.Count-gt0) 'EMPTY_APPLICATION_SCOPE'
 $phase='apply'
 if($Apply){
  foreach($r in $rows){
   SafePath $r.source;SafePath $r.target
   Need ((Sha $r.source)-ceq$r.sha) 'SOURCE_CHANGED_BEFORE_COPY'
   if(![IO.File]::Exists($r.target)){
    [void][IO.Directory]::CreateDirectory([IO.Path]::GetDirectoryName($r.target));SafePath $r.target
    [IO.File]::Copy($r.source,$r.target,$false);$copied++
   }
   Need ((Sha $r.target)-ceq$r.sha) 'DESTINATION_READBACK'
  }
 }
 [ordered]@{status=$(if($Apply){'PASS_SCOPED_APPLICATION_FILE_RESTORE'}else{'READY_SCOPED_APPLICATION_FILE_RESTORE'});application_files=$rows.Count;physical_database_files_excluded=$excluded;existing_identical=$existing;copied=$copied;manifest_sha256=$ManifestSha256;actual_datadir_verified=$true;ledger=97;physical_db_written=$false;acl_changed=$false;service_activation=$false}|ConvertTo-Json -Compress
}catch{
 $code=[string]$_.Exception.Message;if($code-notmatch'^[A-Z0-9_]{1,100}$'){$code='UNCLASSIFIED'}
 [ordered]@{status='REFUSED_OR_PARTIAL';phase=$phase;code=$code;type=$_.Exception.GetType().FullName;line=$_.InvocationInfo.ScriptLineNumber;copied=$copied;physical_db_written=$false;service_activation=$false}|ConvertTo-Json -Compress
 exit 2
}
