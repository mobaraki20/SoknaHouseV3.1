using System.Diagnostics;
using Sokna.WindowsServices;
using System.Runtime.InteropServices;
using System.Security.AccessControl;
using System.Security.Cryptography;
using System.Security.Principal;
using System.Text;
using System.Text.Json;
using Microsoft.Win32;

namespace Sokna.SetupUi;

// C58: exact HN4 schema3 integration with the existing backup/restore CLIs.
// No automatic elevation, no alternate DB implementation, no overwrite of
// a retained non-pristine DB. Local data restore is NOT operational readiness.
internal static class DisasterRecoveryWorkflow
{
    internal const string Version = "3.0.0-g6.2-workspace.231hn4-disaster-recovery-20261217";
    const string Tree = "f1ae4ad75b52ed7e82bc8e82d1f0b90a0f8dab5cce83ae0b01267f5a2bd21bfa";
    // New engine source identity; not an installation authorization. HN4 stays exact.
    internal const string BoundVersion = "3.0.0-g6.2-workspace.231hn5-bound-recovery-20261218";
    const string BoundTree = "c7fcbac5fe0172330ae1025328d99336e65b155014c302f9a550727f01165638";
    const string BoundProtocol = "sokna-bound-disaster-commit-v1";
    static readonly string[] Writers = ["SoknaMaintenanceSupervisor","SoknaRuntime","SoknaPrintWorker","SoknaPrintAgent6","SoknaApache"];
    static readonly string DefaultDataRoot = Path.Combine(Environment.GetFolderPath(Environment.SpecialFolder.CommonApplicationData),"SOKNA");
    static readonly string DefaultPrintDataRoot = Path.Combine(DefaultDataRoot,"print-worker");
    static readonly string DefaultServicesRoot = Path.Combine(Environment.GetFolderPath(Environment.SpecialFolder.ProgramFiles),"SOKNA Windows Services");
    static string DataRoot = DefaultDataRoot;
    static string PrintDataRoot = DefaultPrintDataRoot;
    static string ServicesRoot = DefaultServicesRoot;
    static bool rootsConfigured;
    static bool CustomRoots => !Eq(DataRoot,DefaultDataRoot)||!Eq(PrintDataRoot,DefaultPrintDataRoot)||!Eq(ServicesRoot,DefaultServicesRoot);
    static string JournalDir => Path.Combine(DataRoot,"Installer","disaster-v1");
    static string JournalPath => Path.Combine(JournalDir,"current.json");
    static string Queue => PrintDataRoot;
    record Service(string Name,string Image,int Start,uint State);
    internal sealed record Bound(string Root,string Web,string Php,string Ini,string TargetId,bool BoundCommit);
    internal sealed record Result(string Code,bool StreamVerified,bool TargetReady,bool Restored,bool OperationalReady,string? Manifest=null,string? AgentChoices=null);
    sealed record Journal(string Transaction,string Root,string TargetId,string SourceSha,string Phase,string ArchivePath,Dictionary<string,string> QueueFiles,Dictionary<string,int> OriginalStartup,string? CommitProtocol=null,string? RestoreOperation=null,int ActivationAgentId=0,string? ActivationFingerprint=null,string? ActivationArchiveDigest=null,string? ActivationPairingId=null,string? ActivationOrigin=null,string? ActivationCodeProtected=null,string? ActivationAuditHighwater=null,string? ActivationProjectionHighwater=null,string? ActivationReportsTarget=null,string? WindowsInstallRoot=null,string? WindowsDataRoot=null,string? WindowsPrintDataRoot=null);
    static void Need(bool b,string code){if(!b)throw new InvalidOperationException(code);}
    static bool Eq(string a,string b)=>string.Equals(a,b,StringComparison.OrdinalIgnoreCase);
    static bool Under(string path,string root)=>Path.GetFullPath(path).StartsWith(Path.GetFullPath(root).TrimEnd('\\')+"\\",StringComparison.OrdinalIgnoreCase);
    static string Hash(string path){using var f=File.Open(path,FileMode.Open,FileAccess.Read,FileShare.Read);return Convert.ToHexString(SHA256.HashData(f)).ToLowerInvariant();}
    static string S(JsonElement x,string name)=>x.GetProperty(name).GetString()??"";
    static bool B(JsonElement x,string name)=>x.TryGetProperty(name,out var v)&&v.ValueKind==JsonValueKind.True;
    static JsonElement Json(string path){SafePath(path);using var d=WindowsOperationGate.ParseUtf8Json(File.ReadAllBytes(path));return d.RootElement.Clone();}
    static void SafePath(string path)
    {
        var full=Path.GetFullPath(path);
        Need(Path.IsPathFullyQualified(full)&&!full.StartsWith(@"\\",StringComparison.Ordinal),"LOCAL_PATH_REQUIRED");
        for(string? p=full;p!=null;p=Path.GetDirectoryName(p))
        {
            if(File.Exists(p)||Directory.Exists(p))
                Need((File.GetAttributes(p)&(FileAttributes.ReparsePoint|FileAttributes.Device))==0,"REPARSE_OR_DEVICE_REFUSED");
        }
    }
    static void Admin()
    {
        using var id=WindowsIdentity.GetCurrent();
        Need(new WindowsPrincipal(id).IsInRole(WindowsBuiltInRole.Administrator),"ADMINISTRATOR_SESSION_REQUIRED");
    }
    // The existing rebind trust model: a custom path is not a trusted
    // installation simply because its name matches. No ACL is relaxed.
    // Windows servicing can already replace children of a TrustedInstaller-owned
    // parent. Recognize only its inherited ACE at the exact program root;
    // this neither grants a new authority nor admits a writer in the data tree.
    const string ServicingSid = "S-1-5-80-956008885-3418522649-1831038044-1853292631-2271478464";
    static bool ExistingInheritedProgramServicing(string path, FileSystemAccessRule rule)
    {
        if(!Eq(path,ServicesRoot)||!rule.IsInherited||rule.AccessControlType!=AccessControlType.Allow||
           rule.IdentityReference.Value!=ServicingSid)return false;
        var parent=Path.GetDirectoryName(path);
        if(parent==null)return false;
        var acl=new DirectoryInfo(parent).GetAccessControl(AccessControlSections.Owner|AccessControlSections.Access);
        return acl.AreAccessRulesCanonical&&acl.GetOwner(typeof(SecurityIdentifier)).Value==ServicingSid&&
            acl.GetAccessRules(true,true,typeof(SecurityIdentifier)).Cast<FileSystemAccessRule>().Any(x=>
                x.AccessControlType==AccessControlType.Allow&&x.IdentityReference.Value==ServicingSid&&
                (x.PropagationFlags&PropagationFlags.InheritOnly)==0&&
                (x.FileSystemRights&FileSystemRights.FullControl)==FileSystemRights.FullControl);
    }
    static void ProtectedCustomPath(string path)
    {
        path=InstallationAdmission.Canonical(path);
        Need(WindowsOperationGate.MarkerExists(path),"RECOVERY_CUSTOM_PATH_MISSING");
        var drive=new DriveInfo(Path.GetPathRoot(path)!);
        Need(drive.DriveType==DriveType.Fixed&&drive.DriveFormat=="NTFS","RECOVERY_NTFS_REQUIRED");
        using var id=WindowsIdentity.GetCurrent();
        var trusted=new[]{id.User!.Value,"S-1-5-18","S-1-5-32-544"};
        var ancestors=trusted.Append(ServicingSid).ToArray();
        const FileSystemRights replace=FileSystemRights.DeleteSubdirectoriesAndFiles|FileSystemRights.Delete|FileSystemRights.ChangePermissions|FileSystemRights.TakeOwnership;
        const FileSystemRights write=replace|FileSystemRights.WriteData|FileSystemRights.AppendData|FileSystemRights.WriteExtendedAttributes|FileSystemRights.WriteAttributes;
        for(string? p=path;p!=null;p=Path.GetDirectoryName(p))
        {
            bool ancestor=!Eq(p,path);
            var acl=(File.GetAttributes(p)&FileAttributes.Directory)!=0
                ? (FileSystemSecurity)new DirectoryInfo(p).GetAccessControl(AccessControlSections.Owner|AccessControlSections.Access)
                : new FileInfo(p).GetAccessControl(AccessControlSections.Owner|AccessControlSections.Access);
            var allow=ancestor?ancestors:trusted;var mask=ancestor?replace:write;
            Need(acl.AreAccessRulesCanonical&&allow.Contains(acl.GetOwner(typeof(SecurityIdentifier)).Value),"RECOVERY_CUSTOM_OWNER_UNVERIFIED");
            foreach(FileSystemAccessRule rule in acl.GetAccessRules(true,true,typeof(SecurityIdentifier)))
                Need(rule.AccessControlType!=AccessControlType.Allow||allow.Contains(rule.IdentityReference.Value)||(rule.PropagationFlags&PropagationFlags.InheritOnly)!=0||(rule.FileSystemRights&mask)==0||(!ancestor&&ExistingInheritedProgramServicing(p,rule)),"RECOVERY_CUSTOM_UNTRUSTED_WRITER");
        }
    }
    static void VerifyInstalledRoots()
    {
        var proof=InstallationAdmission.Inspect(ServicesRoot,true,false);
        Need(proof.Allowed&&proof.Existing&&proof.Paired.HasValue&&Eq(proof.InstallRoot,ServicesRoot)&&Eq(proof.DataRoot,DataRoot)&&Eq(proof.PrintDataRoot,PrintDataRoot),"RECOVERY_WINDOWS_ROOT_UNVERIFIED");
        InstallationAdmission.AssertOperationalRoots(proof);
        if(!Eq(DataRoot,DefaultDataRoot))Need(!WindowsOperationGate.MarkerExists(Path.Combine(DefaultDataRoot,"Installer","disaster-v1","current.json")),"RECOVERY_WINDOWS_ROOT_CONFLICT");
        var printParent=Path.GetDirectoryName(PrintDataRoot)!;
        if(!Eq(PrintDataRoot,DefaultPrintDataRoot)&&!Eq(printParent,DataRoot))Need(!WindowsOperationGate.MarkerExists(Path.Combine(printParent,"Installer","disaster-v1","current.json")),"RECOVERY_WINDOWS_PRINT_ROOT_CONFLICT");
        if(!Eq(ServicesRoot,DefaultServicesRoot))
            foreach(var path in new[]{ServicesRoot,Path.Combine(ServicesRoot,"SoknaSetupUi.exe"),Path.Combine(ServicesRoot,"payload-manifest.json"),Path.Combine(ServicesRoot,"pair-windows-services.ps1"),Path.Combine(ServicesRoot,"recovery-pairing-bridge.php")})
                ProtectedCustomPath(path);
        if(!Eq(DataRoot,DefaultDataRoot))
        {
            foreach(var path in new[]{DataRoot,Path.Combine(DataRoot,"setup","windows-services-state.json")})ProtectedCustomPath(path);
            foreach(var rel in new[]{"setup","runtime","Installer","Installer\\disaster-v1","Maintenance"})
            {
                var path=Path.Combine(DataRoot,rel);
                if(WindowsOperationGate.MarkerExists(path))ProtectedCustomPath(path);
            }
        }
        if(!Eq(PrintDataRoot,DefaultPrintDataRoot))
        {
            foreach(var path in new[]{PrintDataRoot,Path.Combine(PrintDataRoot,"config.json"),Path.Combine(PrintDataRoot,"secret.dat"),Path.Combine(PrintDataRoot,"queue.db"),Path.Combine(PrintDataRoot,"health.json")})
                if(WindowsOperationGate.MarkerExists(path))ProtectedCustomPath(path);
            var legacyPrintParent=Path.GetDirectoryName(PrintDataRoot)!;
            var legacyPrintState=Path.Combine(legacyPrintParent,"setup","windows-services-state.json");
            if(WindowsOperationGate.MarkerExists(legacyPrintState))ProtectedCustomPath(legacyPrintState);
        }
    }
    internal static void ConfigureInstalledRoots()
    {
        Admin();
        var proof=InstallationAdmission.Inspect(InstallationAdmission.Canonical(AppContext.BaseDirectory),true,false);
        Need(proof.Allowed&&proof.Existing&&proof.Paired.HasValue,"RECOVERY_WINDOWS_ROOT_UNVERIFIED");
        InstallationAdmission.AssertOperationalRoots(proof);
        ServicesRoot=proof.InstallRoot;DataRoot=proof.DataRoot;PrintDataRoot=proof.PrintDataRoot;
        VerifyInstalledRoots();
        rootsConfigured=true;
    }
    static DirectorySecurity PrivateAcl()
    {
        var acl=new DirectorySecurity();acl.SetAccessRuleProtection(true,false);
        using var id=WindowsIdentity.GetCurrent();
        foreach(var sid in new[]{id.User!,new SecurityIdentifier(WellKnownSidType.LocalSystemSid,null),new SecurityIdentifier(WellKnownSidType.BuiltinAdministratorsSid,null)}.Distinct())
            acl.AddAccessRule(new FileSystemAccessRule(sid,FileSystemRights.FullControl,InheritanceFlags.ContainerInherit|InheritanceFlags.ObjectInherit,PropagationFlags.None,AccessControlType.Allow));
        return acl;
    }
    static void PrivateDirectory(string path)
    {
        SafePath(path);
        if(!Directory.Exists(path))new DirectoryInfo(path).Create(PrivateAcl());
        SafePath(path);
        var acl=new DirectoryInfo(path).GetAccessControl();
        Need(acl.AreAccessRulesProtected,"PRIVATE_ACL_REQUIRED");
        using var id=WindowsIdentity.GetCurrent();
        var trusted=new[]{id.User!.Value,"S-1-5-18","S-1-5-32-544"};
        foreach(FileSystemAccessRule rule in acl.GetAccessRules(true,true,typeof(SecurityIdentifier)))
            Need(rule.AccessControlType!=AccessControlType.Allow||trusted.Contains(rule.IdentityReference.Value),"PRIVATE_ACL_UNTRUSTED");
    }
    static IEnumerable<string> Files(string dir)
    {
        SafePath(dir);
        foreach(var p in Directory.EnumerateFiles(dir)){SafePath(p);yield return p;}
        foreach(var d in Directory.EnumerateDirectories(dir))foreach(var p in Files(d))yield return p;
    }
    static Dictionary<string,string> Inventory(string dir)=>Files(dir).ToDictionary(p=>Path.GetRelativePath(dir,p).Replace('\\','/'),Hash,StringComparer.Ordinal);
    static bool Same(Dictionary<string,string>a,Dictionary<string,string>b)=>a.Count==b.Count&&a.All(x=>b.TryGetValue(x.Key,out var h)&&h==x.Value);
    static Bound Bind(string root)
    {
        if(rootsConfigured)VerifyInstalledRoots();
        root=Path.GetFullPath(root).TrimEnd('\\');SafePath(root);
        var web=Path.Combine(root,"Web");var php=Path.Combine(root,"Infrastructure","PHP","php.exe");var ini=Path.Combine(root,"Infrastructure","PHP","php.ini");
        foreach(var p in new[]{web,php,ini,Path.Combine(root,"Data"),Path.Combine(root,"config.php"),Path.Combine(root,"install.lock")})SafePath(p);
        var infra=Json(Path.Combine(root,"Infrastructure","infrastructure-state.json"));
        Need(Eq(S(infra,"root"),root),"INFRASTRUCTURE_ROOT_MISMATCH");
        var files=Inventory(web);Need(files.Remove(".sokna-installation.json"),"INSTALLATION_BINDING_MISSING");
        Need(files.Count==638,"HN4_INVENTORY_MISMATCH");
        var digest=Convert.ToHexString(SHA256.HashData(Encoding.UTF8.GetBytes(string.Concat(files.OrderBy(x=>x.Key,StringComparer.Ordinal).Select(x=>x.Key+"\0"+x.Value+"\n"))))).ToLowerInvariant();
        var actualVersion=File.ReadAllText(Path.Combine(web,"VERSION.txt")).Trim();
        var boundCommit=digest==BoundTree&&actualVersion==BoundVersion;
        Need(boundCommit||(digest==Tree&&actualVersion==Version),"EXACT_SUPPORTED_RECOVERY_WEB_REQUIRED");
        var l=Json(Path.Combine(root,"install.lock"));var b=Json(Path.Combine(web,".sokna-installation.json"));var target=S(l,"installation_id");
        Need(S(l,"format")=="sokna-install-lock-v3"&&S(b,"format")=="sokna-local-installation-binding-v1"&&S(b,"installation_id")==target&&S(b,"web_version")==actualVersion&&target.Length>0,"TARGET_IDENTITY_MISMATCH");
        var db=Probe("SoknaMariaDB",root);
        Need(db!=null&&db.State==4,"OWNED_MARIADB_NOT_RUNNING");
        var result=new Bound(root,web,php,ini,target,boundCommit);
        // Check the configured DB endpoint BEFORE connecting, and prove that the
        // physical datadir and identity belong to this root. Never connect to Public.
        var raw=RunPhp(result,null,"-r",DbProof,Path.Combine(root,"config.php"),Path.Combine(root,"Data"),target);
        Need(B(raw,"success"),"DATABASE_BINDING_UNVERIFIED");
        return result;
    }
    const string DbProof=@"$c=require $argv[1];$d=$c['db']??[];if(!is_array($c)||!in_array($d['host']??'', ['127.0.0.1','localhost'],true)||(string)($d['port']??'')!=='3306'||!preg_match('/^[A-Za-z0-9_]+$/D',(string)($d['name']??''))||($c['installation']['id']??'')!==$argv[3]||strcasecmp((string)realpath($c['app']['data_dir']??''),(string)realpath($argv[2]))!==0)exit(21);$p=new PDO('mysql:host=127.0.0.1;port=3306;dbname='.$d['name'].';charset=utf8mb4',$d['user'],$d['pass'],[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);$dir=$p->query('SELECT @@datadir')->fetchColumn();if(strcasecmp((string)realpath($dir),(string)realpath($argv[2].DIRECTORY_SEPARATOR.'MariaDB'))!==0||$p->query(""SELECT setting_value FROM settings WHERE setting_key='installation.id'"")->fetchColumn()!==$argv[3]||(int)$p->query('SELECT COUNT(*) FROM schema_migrations')->fetchColumn()!==98)exit(22);echo json_encode(['success'=>true]);";
    static JsonElement RunPhp(Bound b,string? pass,params string[] args)
    {
        var psi=new ProcessStartInfo(b.Php){UseShellExecute=false,CreateNoWindow=true,RedirectStandardInput=true,RedirectStandardOutput=true,RedirectStandardError=true,WorkingDirectory=b.Web,StandardInputEncoding=new UTF8Encoding(false),StandardOutputEncoding=Encoding.UTF8};
        psi.ArgumentList.Add("-c");psi.ArgumentList.Add(b.Ini);
        foreach(var a in args)psi.ArgumentList.Add(a);
        using var p=Process.Start(psi)??throw new InvalidOperationException("PHP_START_FAILED");
        var stdout=p.StandardOutput.ReadToEndAsync();var stderr=p.StandardError.ReadToEndAsync();
        // Write the exact UTF-8 bytes, not through the text writer or console encoding.
        // No newline, BOM, shell argument or persistent secret is introduced.
        if(pass!=null)
        {
            var bytes=new UTF8Encoding(false,true).GetBytes(pass);
            try{p.StandardInput.BaseStream.Write(bytes,0,bytes.Length);p.StandardInput.BaseStream.Flush();}
            finally{CryptographicOperations.ZeroMemory(bytes);}
        }
        p.StandardInput.Close();
        p.WaitForExit();Task.WaitAll(stdout,stderr);
        // No raw stdout/stderr is persisted or displayed (may contain credentials).
        if(p.ExitCode!=0)
        {
            // Expose only a stable stage and numeric exit, never process output or secrets.
            string stage=args.Contains("verify-disaster-commit")?"VERIFY_COMMIT":args.Contains("inspect")?"INSPECT":args[0]=="-r"?"BIND":args.Contains("restore-disaster")?"RESTORE":"EXPORT";
            string code="";
            foreach(var line in stderr.Result.Split('\n').Reverse())
            {
                try
                {
                    var json=line.Trim();if(json.StartsWith("SOKNA_DIAG ",StringComparison.Ordinal))json=json[11..];
                    using var error=JsonDocument.Parse(json);var el=error.RootElement;
                    if(el.TryGetProperty("code",out var cv)&&cv.ValueKind==JsonValueKind.String&&System.Text.RegularExpressions.Regex.IsMatch(cv.GetString()??"","^[a-z0-9_]{1,80}$"))code="_"+cv.GetString()!.ToUpperInvariant();
                    if(el.TryGetProperty("file",out var fv)&&fv.ValueKind==JsonValueKind.String&&System.Text.RegularExpressions.Regex.IsMatch(fv.GetString()??"","^[A-Za-z0-9_.-]{1,80}$")&&el.TryGetProperty("line",out var lv)&&lv.TryGetInt32(out var ln))
                        code+="_"+fv.GetString()!.ToUpperInvariant().Replace('.','_').Replace('-','_')+"_"+ln;
                    if(code!="")break;
                }catch(JsonException){}
            }
            throw new InvalidOperationException("BACKUP_ENGINE_"+stage+"_EXIT_"+p.ExitCode.ToString(System.Globalization.CultureInfo.InvariantCulture)+code);
        }
        using var doc=JsonDocument.Parse(stdout.Result);return doc.RootElement.Clone();
    }
    static string SourcePath(string manifest)=>manifest[..^".recovery.json".Length]+".skbf";
    static void Password(string pass)=>Need(Encoding.UTF8.GetByteCount(pass) is >=12 and <=1024&&!pass.Contains('\r')&&!pass.Contains('\n'),"PASSPHRASE_LENGTH_OR_FORMAT");
    static (RecoveryBackupFileCheck check,JsonElement authenticated) Authenticate(Bound b,string manifest,string pass)
    {
        Password(pass);
        var check=RecoveryBackupPreflight.Check(manifest);var src=SourcePath(manifest);
        // Preserve the exact existing CLI, but catch its uncaught exceptions without leaking paths or data.
        const string inspectWrapper=@"register_shutdown_function(function(){$e=error_get_last();if($e!==null&&in_array($e['type'],[E_ERROR,E_PARSE,E_CORE_ERROR,E_COMPILE_ERROR],true))fwrite(STDERR,'SOKNA_DIAG '.json_encode(['kind'=>'fatal','file'=>basename($e['file']),'line'=>$e['line']]).PHP_EOL);});try{if($argc!==4||$argv[3]!=='inspect')throw new RuntimeException('invalid inspect arguments');$pass=stream_get_contents(STDIN,1027);if(!is_string($pass)||strlen($pass)<12||strlen($pass)>1024)throw new RuntimeException('invalid passphrase');$cfg=require dirname($argv[1],1).'/config.php';require $argv[1].'/bootstrap.php';if(!is_array($cfg))throw new RuntimeException('invalid configuration');$result=sokna_local_bootstrap($cfg)->businessBackup()->inspectEncrypted($argv[2],$pass);unset($pass);echo json_encode($result,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR).PHP_EOL;}catch(Throwable $e){$c=$e instanceof \Sokna\Local\Domain\Recovery\RecoveryException?$e->errorCode:'inspect_uncaught';fwrite(STDERR,'SOKNA_DIAG '.json_encode(['code'=>$c,'kind'=>get_class($e),'file'=>basename($e->getFile()),'line'=>$e->getLine()]).PHP_EOL);exit(1);}";
        var x=RunPhp(b,pass,"-r",inspectWrapper,"--",b.Web,src,"inspect");
        Need(B(x,"stream_verified")&&x.GetProperty("schema_version").GetInt32()==3&&S(x,"recovery_profile")=="disaster-no-print-replay-v1","SCHEMA3_AUTHENTICATION_REQUIRED");
        Need(S(x,"source_installation_id")==S(Json(manifest),"source_installation_id")&&Hash(src)==check.Sha256,"BACKUP_IDENTITY_OR_HASH_CHANGED");
        return(check,x);
    }
    internal static Result Inspect(string root,string manifest,string pass)
    {
        Admin();using var operation=WindowsOperationGate.Acquire();WindowsOperationGate.AssertNoPairing(DataRoot);
        var b=Bind(root);var (_,x)=Authenticate(b,manifest,pass);
        return new("AUTHENTICATED_SCHEMA3",true,B(x,"target_ready"),false,false,manifest);
    }
    internal static Result Export(string root,string destination,string pass)
    {
        Admin();Password(pass);using var operation=WindowsOperationGate.Acquire();WindowsOperationGate.AssertNoPairing(DataRoot);
        var b=Bind(root);destination=Path.GetFullPath(destination);SafePath(destination);
        Need(Directory.Exists(destination)&&!Under(destination,b.Root)&&!Eq(destination,b.Root),"BACKUP_DESTINATION_MUST_BE_OUTSIDE_INSTALLATION");
        Need(!File.Exists(JournalPath),"UNRESOLVED_RECOVERY_JOURNAL");
        var id="business-"+DateTime.UtcNow.ToString("yyyyMMdd-HHmmss",System.Globalization.CultureInfo.InvariantCulture)+"-"+Convert.ToHexString(RandomNumberGenerator.GetBytes(3)).ToLowerInvariant();
        var src=Path.Combine(destination,id+".skbf");var meta=Path.Combine(destination,id+".recovery.json");
        Need(!File.Exists(src)&&!File.Exists(meta),"BACKUP_OUTPUT_ALREADY_EXISTS");
        var x=RunPhp(b,pass,Path.Combine(b.Web,"tools","business-backup.php"),"create-disaster","--passphrase-stdin","--output="+src,"--recovery-set="+meta);
        Need(B(x,"stream_verified")&&!B(x,"operational_ready")&&x.GetProperty("schema_version").GetInt32()==3,"EXPORT_NOT_VERIFIED");
        var (check,auth)=Authenticate(b,meta,pass);Need(S(x,"sha256")==check.Sha256,"EXPORT_HASH_MISMATCH");
        return new("EXPORT_AUTHENTICATED_SCHEMA3",true,B(auth,"target_ready"),false,false,meta);
    }
    [StructLayout(LayoutKind.Sequential)]struct ServiceStatus{public uint Type,State,Controls,Win32Exit,ServiceExit,Checkpoint,WaitHint;}
    [DllImport("advapi32.dll",CharSet=CharSet.Unicode,SetLastError=true)]static extern IntPtr OpenSCManager(string? machine,string? database,uint access);
    [DllImport("advapi32.dll",CharSet=CharSet.Unicode,SetLastError=true)]static extern IntPtr OpenService(IntPtr scm,string name,uint access);
    [DllImport("advapi32.dll",SetLastError=true)]static extern bool QueryServiceStatus(IntPtr service,out ServiceStatus status);
    [DllImport("advapi32.dll")]static extern bool CloseServiceHandle(IntPtr handle);
    static uint State(string name)
    {
        var scm=OpenSCManager(null,null,1);Need(scm!=IntPtr.Zero,"SCM_UNAVAILABLE");
        try{var s=OpenService(scm,name,4);Need(s!=IntPtr.Zero,"SERVICE_QUERY_FAILED");try{Need(QueryServiceStatus(s,out var st),"SERVICE_STATUS_FAILED");return st.State;}finally{CloseServiceHandle(s);}}finally{CloseServiceHandle(scm);}
    }
    static Service? Probe(string name,string root)
    {
        using var k=Registry.LocalMachine.OpenSubKey(@"SYSTEM\CurrentControlSet\Services\"+name);if(k==null)return null;
        var image=Environment.ExpandEnvironmentVariables(Convert.ToString(k.GetValue("ImagePath"))??"").Trim();
        var exe=image.StartsWith('"')?image.Split('"')[1]:image.Split(' ')[0];
        Need(Path.IsPathFullyQualified(exe)&&File.Exists(exe),"SERVICE_IMAGE_UNVERIFIED");SafePath(exe);
        var file=Path.GetFileName(exe);
        bool owned=name switch{
            "SoknaApache"=>Eq(exe,Path.Combine(root,"Infrastructure","Apache","bin","httpd.exe")),
            "SoknaMariaDB"=>Under(exe,Path.Combine(root,"Infrastructure","MariaDB"))&&(Eq(file,"mariadbd.exe")||Eq(file,"mysqld.exe")),
            "SoknaRuntime"=>Eq(exe,Path.Combine(ServicesRoot,"Runtime","SoknaRuntimeService.exe")),
            "SoknaPrintWorker"=>Eq(exe,Path.Combine(ServicesRoot,"PrintAgent","Service","Sokna.PrintAgent.Service.exe")),
            "SoknaMaintenanceSupervisor"=>Eq(exe,Path.Combine(ServicesRoot,"Maintenance","App","SoknaMaintenanceSupervisor.exe")),
            _=>Under(exe,ServicesRoot)
        };
        Need(owned,"SERVICE_OWNERSHIP_MISMATCH");
        if(CustomRoots&&name is "SoknaRuntime" or "SoknaPrintWorker" or "SoknaMaintenanceSupervisor")
        {
            var id=name=="SoknaRuntime"?"runtime":name=="SoknaPrintWorker"?"print-agent":"maintenance";
            Need(InstallationAdmission.RegistrationMatches(id,image,exe,DataRoot),"RECOVERY_CUSTOM_SERVICE_BINDING_MISMATCH");
            Need(Convert.ToString(k.GetValue("ObjectName")) is "LocalSystem" or "NT AUTHORITY\\SYSTEM","RECOVERY_CUSTOM_SERVICE_ACCOUNT_UNVERIFIED");
            ProtectedCustomPath(exe);
        }
        return new(name,exe,Convert.ToInt32(k.GetValue("Start")),State(name));
    }
    static void Sc(params string[] args)
    {
        var psi=new ProcessStartInfo(Path.Combine(Environment.GetFolderPath(Environment.SpecialFolder.System),"sc.exe")){UseShellExecute=false,CreateNoWindow=true,RedirectStandardOutput=true,RedirectStandardError=true};
        foreach(var a in args)psi.ArgumentList.Add(a);
        using var p=Process.Start(psi)??throw new InvalidOperationException("SCM_COMMAND_START_FAILED");
        var o=p.StandardOutput.ReadToEndAsync();var e=p.StandardError.ReadToEndAsync();p.WaitForExit();Task.WaitAll(o,e);
        Need(p.ExitCode==0,"SCM_COMMAND_FAILED");
    }
    static void FenceWriters(Bound b)
    {
        foreach(var name in Writers)
        {
            var s=Probe(name,b.Root);if(s==null)continue;
            if(s.Start!=4)Sc("config",name,"start=","disabled");
            if(State(name)!=1&&State(name)!=3)Sc("stop",name);
            var until=DateTime.UtcNow.AddSeconds(90);while(State(name)!=1&&DateTime.UtcNow<until)Thread.Sleep(250);
            var now=Probe(name,b.Root);Need(now!=null&&now.State==1&&now.Start==4,"WRITER_NOT_DURABLY_FENCED");
        }
        Need(Probe("SoknaMariaDB",b.Root)?.State==4,"DATABASE_NOT_RUNNING_AFTER_FENCE");
    }
    static void VerifyJournalRoots(Journal j)
    {
        // Old journals belong only to the historic default roots.
        if(j.WindowsInstallRoot==null&&j.WindowsDataRoot==null&&j.WindowsPrintDataRoot==null){Need(!CustomRoots,"RECOVERY_JOURNAL_WINDOWS_ROOT_UNVERIFIED");return;}
        Need(j.WindowsInstallRoot!=null&&j.WindowsDataRoot!=null&&Eq(j.WindowsInstallRoot,ServicesRoot)&&Eq(j.WindowsDataRoot,DataRoot),"RECOVERY_JOURNAL_WINDOWS_ROOT_CONFLICT");
        if(j.WindowsPrintDataRoot==null)Need(Eq(PrintDataRoot,DefaultPrintDataRoot),"RECOVERY_JOURNAL_PRINT_ROOT_UNVERIFIED");
        else Need(Eq(j.WindowsPrintDataRoot,PrintDataRoot),"RECOVERY_JOURNAL_PRINT_ROOT_CONFLICT");
    }
    static Journal ReadJournal()
    {
        SafePath(JournalPath);
        if(CustomRoots)ProtectedCustomPath(JournalPath);
        var j=JsonSerializer.Deserialize<Journal>(File.ReadAllBytes(JournalPath))??throw new InvalidOperationException("JOURNAL_INVALID");
        VerifyJournalRoots(j);return j;
    }
    static void WriteJournal(Journal j)
    {
        j=j with{WindowsInstallRoot=ServicesRoot,WindowsDataRoot=DataRoot,WindowsPrintDataRoot=PrintDataRoot};
        var tmp=JournalPath+"."+Guid.NewGuid().ToString("N")+".tmp";
        using(var f=new FileStream(tmp,FileMode.CreateNew,FileAccess.Write,FileShare.None,4096,FileOptions.WriteThrough))
        {JsonSerializer.Serialize(f,j);f.Flush(true);}
        File.Move(tmp,JournalPath,true);
    }
    internal static bool JournalExists(string? selectedData=null)
    {
        try
        {
            return new[]{selectedData??DataRoot,DefaultDataRoot,Path.GetDirectoryName(PrintDataRoot)!}.Distinct(StringComparer.OrdinalIgnoreCase)
                .Any(root=>WindowsOperationGate.MarkerExists(Path.Combine(root,"Installer","disaster-v1","current.json")));
        }
        catch{return true;} // unreadable or reparse journal is never proof of absence
    }
    static void VerifyArchivedQueue(Journal j,bool allowNewQueue=false,bool queueStopped=true)
    {
        Need(System.Text.RegularExpressions.Regex.IsMatch(j.Transaction,"^[a-f0-9]{32}$"),"JOURNAL_TRANSACTION_INVALID");
        Need(Eq(j.ArchivePath,Path.Combine(JournalDir,j.Transaction,"print-worker")),"JOURNAL_ARCHIVE_INVALID");
        SafePath(j.ArchivePath);SafePath(Queue);
        if(!allowNewQueue)Need(!Directory.Exists(Queue)&&!File.Exists(Queue),"ACTIVE_QUEUE_REAPPEARED");
        else if(queueStopped&&File.Exists(Path.Combine(Queue,"queue.db"))&&j.QueueFiles.TryGetValue("queue.db",out var oldQueue))Need(Hash(Path.Combine(Queue,"queue.db"))!=oldQueue,"OLD_ACTIVE_QUEUE_REFUSED");
        Need((Directory.Exists(j.ArchivePath)&&Same(j.QueueFiles,Inventory(j.ArchivePath)))||
             (!Directory.Exists(j.ArchivePath)&&j.QueueFiles.Count==0),"QUEUE_ARCHIVE_UNVERIFIED");
    }

    static bool ProtocolMatches(Bound b,Journal j)=>j.CommitProtocol==(b.BoundCommit?BoundProtocol:null);
    // The bound CLI authenticates the exact ciphertext, DB witness, rows,
    // media and used/completed seed. A positive proof never starts Restore.
    static Journal VerifyBoundCommit(Bound b,Journal j,string manifest,string pass)
    {
        Need(b.BoundCommit&&ProtocolMatches(b,j)&&j.Phase=="restore_started","BOUND_COMMIT_PROTOCOL_REQUIRED");
        FenceWriters(b);VerifyArchivedQueue(j);
        var proof=RunPhp(b,pass,Path.Combine(b.Web,"tools","restore-business-backup.php"),
            "verify-disaster-commit","--confirm-services-stopped","--target-installation="+b.TargetId,
            "--input="+SourcePath(manifest),"--sha256="+j.SourceSha,"--restore-transaction="+j.Transaction,"--passphrase-stdin");
        Need(B(proof,"success")&&B(proof,"commit_proven")&&B(proof,"media_verified")&&B(proof,"rows_verified")&&
             B(proof,"pairing_pending")&&!B(proof,"operational_ready")&&S(proof,"transaction_id")==j.Transaction&&
             S(proof,"source_sha256")==j.SourceSha&&S(proof,"target_installation_id")==b.TargetId,"BOUND_COMMIT_RECEIPT_UNVERIFIED");
        var operation=S(proof,"restore_operation");
        Need(System.Text.RegularExpressions.Regex.IsMatch(operation,"^[a-f0-9]{16}$"),"BOUND_COMMIT_OPERATION_UNVERIFIED");
        FenceWriters(b);VerifyArchivedQueue(j);
        return j with{Phase="local_restore_committed_pairing_pending",RestoreOperation=operation};
    }

    // Recovery pairing is a separate, explicit path. Re-prove the existing
    // transaction rather than re-running Restore or trusting a phase string.
    // This stage must not start Apache or any writer, and grants no operational readiness.
    internal static Result VerifyPairingPending(string root,string manifest,string pass,bool confirmed)
    {
        Admin();Need(confirmed,"OPERATOR_CONFIRMATION_REQUIRED");Password(pass);
        using var operation=WindowsOperationGate.Acquire();WindowsOperationGate.AssertNoPairing(DataRoot);
        var b=Bind(root);PrivateDirectory(JournalDir);
        using var gate=new FileStream(Path.Combine(JournalDir,"operation.lock"),FileMode.OpenOrCreate,FileAccess.ReadWrite,FileShare.None);
        Need(File.Exists(JournalPath),"RECOVERY_JOURNAL_MISSING");SafePath(JournalPath);
        var j=ReadJournal();
        Need(b.BoundCommit&&ProtocolMatches(b,j)&&Eq(j.Root,b.Root)&&j.TargetId==b.TargetId&&j.Phase=="local_restore_committed_pairing_pending","RECOVERY_PAIRING_NOT_ADMITTED");
        Need(System.Text.RegularExpressions.Regex.IsMatch(j.RestoreOperation??"","^[a-f0-9]{16}$"),"RESTORE_OPERATION_UNVERIFIED");
        FenceWriters(b);VerifyArchivedQueue(j);
        var first=Authenticate(b,manifest,pass);Need(first.check.Sha256==j.SourceSha,"BACKUP_IDENTITY_OR_HASH_CHANGED");
        var reproven=VerifyBoundCommit(b,j with{Phase="restore_started"},manifest,pass);
        Need(reproven.RestoreOperation==j.RestoreOperation,"RESTORE_OPERATION_CHANGED");
        // Preserve the original journal and its transaction byte for byte.
        const string agentsPhp=@"$c=require dirname($argv[1]).'/config.php';require $argv[1].'/bootstrap.php';$core=\Sokna\Local\Core\Bootstrap::fromArray($c);$rows=$core->database()->query(""SELECT id,name FROM print_agents WHERE active=1 AND retired_at IS NULL AND last_error='disaster_reenrollment_required' ORDER BY id"")->fetchAll(PDO::FETCH_ASSOC);echo json_encode(['agents'=>$rows],JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);";
        var agents=RunPhp(b,null,"-r",agentsPhp,"--",b.Web);
        var choices=string.Join(" | ",agents.GetProperty("agents").EnumerateArray().Select(x=>x.GetProperty("id").ToString()+": "+S(x,"name")));
        return new("RECOVERY_PAIRING_PENDING_REPROVEN_WRITERS_FENCED",true,false,true,false,manifest,choices);
    }

    // Offline pairing adapter. The backup engine remains authoritative for
    // restore proof; Local's ordinary Auth/Pairing/Printing domains own all
    // credential changes. No Apache or Public intake is opened during pairing.
    static string ServicesState => Path.Combine(DataRoot,"setup","windows-services-state.json");
    static string PairingCheckpoint => Path.Combine(DataRoot,"setup","pairing-resume-v1","checkpoint.dpapi");
    static void CheckRecoveryPayload()
    {
        var manifest=Json(Path.Combine(ServicesRoot,"payload-manifest.json"));
        Need(S(manifest,"format")=="sokna-windows-services-shell-v3","RECOVERY_PAYLOAD_MANIFEST_INVALID");
        foreach(var name in new[]{"pair-windows-services.ps1","recovery-pairing-bridge.php"})
        {
            var rows=manifest.GetProperty("files").EnumerateArray().Where(x=>S(x,"path")==name).ToArray();
            var path=Path.Combine(ServicesRoot,name);SafePath(path);if(CustomRoots)ProtectedCustomPath(path);
            Need(rows.Length==1&&Hash(path)==S(rows[0],"sha256")&&new FileInfo(path).Length==rows[0].GetProperty("size").GetInt64(),"RECOVERY_PAIRING_PAYLOAD_UNVERIFIED");
        }
    }
    static JsonElement Bridge(Bound b,Journal j,string action,Dictionary<string,object?>? fields=null)
    {
        var args=new Dictionary<string,object?>{{"action",action},{"transaction",j.Transaction},{"restore_operation",j.RestoreOperation},{"target",j.TargetId},{"source_sha",j.SourceSha},{"agent_id",j.ActivationAgentId},{"pairing_id",j.ActivationPairingId},{"audit_hi",j.ActivationAuditHighwater},{"outbox_hi",j.ActivationProjectionHighwater},{"reports_target",j.ActivationReportsTarget}};
        if(fields!=null)foreach(var x in fields)args[x.Key]=x.Value;
        var result=RunPhp(b,JsonSerializer.Serialize(args),Path.Combine(ServicesRoot,"recovery-pairing-bridge.php"),b.Root);
        Need(B(result,"success"),"RECOVERY_PAIRING_BRIDGE_UNVERIFIED");return result;
    }
    static void CheckSnapshot(JsonElement snap,Journal j)
    {
        Need(S(snap,"audit_hi")==j.ActivationAuditHighwater&&S(snap,"outbox_hi")==j.ActivationProjectionHighwater&&S(snap,"reports_target")==j.ActivationReportsTarget&&S(snap,"fingerprint")==j.ActivationFingerprint&&S(snap,"archive_digest")==j.ActivationArchiveDigest,"RECOVERY_BUSINESS_OR_ARCHIVE_CHANGED");
        Need(snap.GetProperty("agents").EnumerateArray().Count(a=>a.GetProperty("id").GetInt32()==j.ActivationAgentId)==1,"RECOVERY_AGENT_ID_MISMATCH");
    }
    static void CheckPairingState(Journal j)
    {
        Need(!WindowsOperationGate.MarkerExists(PairingCheckpoint),"RECOVERY_PAIRING_STILL_PENDING");
        var state=Json(ServicesState);
        Need(B(state,"paired")&&S(state,"pairing_phase")=="confirmed"&&S(state,"last_pairing_id")==j.ActivationPairingId&&Eq(S(state,"install_root"),ServicesRoot)&&Eq(S(state,"data_root"),DataRoot)&&Eq(S(state,"print_data_root"),PrintDataRoot),"RECOVERY_PAIRING_STATE_UNVERIFIED");
    }
    static string ProtectRecoveryCode(string code)
    {
        var plain=Encoding.UTF8.GetBytes(code);
        try{return Convert.ToBase64String(ProtectedData.Protect(plain,Encoding.UTF8.GetBytes("Sokna.DisasterRecovery.Pairing.Code.v1"),DataProtectionScope.LocalMachine));}
        finally{CryptographicOperations.ZeroMemory(plain);}
    }
    static JsonElement ProbeRestoredAgent(Bound b,Journal j,bool afterAuthorization)
    {
        var secretPath=Path.Combine(Queue,"secret.dat");SafePath(secretPath);
        byte[] plain=ProtectedData.Unprotect(File.ReadAllBytes(secretPath),Encoding.UTF8.GetBytes("Sokna.PrintAgent.v6.DPAPI"),DataProtectionScope.LocalMachine);
        try
        {
            var result=Bridge(b,j,afterAuthorization?"post_probe":"probe",new(){{"token",Encoding.UTF8.GetString(plain)},{"archive_digest",j.ActivationArchiveDigest}});
            Need(result.GetProperty("agent_id").GetInt32()==j.ActivationAgentId&&S(result,"runtime_sha256")==Hash(Path.Combine(DataRoot,"runtime","runtime-token.private"))&&S(result,"local_sha256")==Hash(Path.Combine(DataRoot,"runtime","local-token.private")),"RECOVERY_TOKEN_READBACK_MISMATCH");
            return result;
        }
        finally{CryptographicOperations.ZeroMemory(plain);}
    }
    static void RequireRecoveryComponents(Bound b)
    {
        foreach(var name in new[]{"SoknaRuntime","SoknaPrintWorker","SoknaMaintenanceSupervisor","SoknaApache"})Need(Probe(name,b.Root)!=null,"RECOVERY_REQUIRED_SERVICE_MISSING");
    }
    static void StartOwned(Bound b,string name,int startup=2)
    {
        var s=Probe(name,b.Root);Need(s!=null,"RECOVERY_REQUIRED_SERVICE_MISSING");
        if(s!.Start!=startup)Sc("config",name,"start=",startup==2?"auto":"demand");
        if(State(name)!=4&&State(name)!=2)Sc("start",name);
        var until=DateTime.UtcNow.AddSeconds(90);while(State(name)!=4&&DateTime.UtcNow<until)Thread.Sleep(250);
        Need(Probe(name,b.Root)?.State==4,"RECOVERY_SERVICE_NOT_RUNNING");
    }
    static void RunRecoveryPairingChild(Journal j)
    {
        var dir=Path.GetDirectoryName(j.ArchivePath)!;PrivateDirectory(dir);
        var plan=Path.Combine(dir,"activation-plan-"+Guid.NewGuid().ToString("N")+".json");
        try
        {
            // The only code copy on disk is machine-protected in current.json.
            File.WriteAllText(plan,JsonSerializer.Serialize(new{format="sokna-windows-services-pair-plan-v1",schema_version=1,install_root=ServicesRoot,data_root=DataRoot,print_data_root=PrintDataRoot,pairing_base_url="",pairing_code="",start_when_paired=true,recovery_transaction=j.Transaction}));
            var psi=new ProcessStartInfo(Path.Combine(Environment.GetFolderPath(Environment.SpecialFolder.System),"WindowsPowerShell","v1.0","powershell.exe")){UseShellExecute=false,CreateNoWindow=true,RedirectStandardOutput=true,RedirectStandardError=true,WorkingDirectory=ServicesRoot};
            foreach(var x in new[]{"-NoProfile","-NonInteractive","-ExecutionPolicy","Bypass","-File",Path.Combine(ServicesRoot,"pair-windows-services.ps1"),"-PlanFile",plan})psi.ArgumentList.Add(x);
            using var p=Process.Start(psi)??throw new InvalidOperationException("RECOVERY_PAIRING_START_FAILED");
            var o=p.StandardOutput.ReadToEndAsync();var e=p.StandardError.ReadToEndAsync();
            p.WaitForExit();Task.WaitAll(o,e);
            if(p.ExitCode!=0)
            {
                var diagnostic=System.Text.RegularExpressions.Regex.Match(e.Result,@"(?m)^SOKNA_PAIRING_DIAG ([A-Za-z][A-Za-z0-9]{0,60}) ([0-9]{1,6}) ((?:RECOVERY|PAIRING)_[A-Z0-9_]{1,90}|UNCLASSIFIED)\r?$");
                throw new InvalidOperationException("RECOVERY_PAIRING_CHILD_REFUSED"+(diagnostic.Success?"_"+diagnostic.Groups[1].Value+"_"+diagnostic.Groups[2].Value+"_"+diagnostic.Groups[3].Value:""));
            }
        }
        finally{File.Delete(plan);}
    }
    internal static Result PrepareRestoredPairing(string root,string manifest,string pass,string username,string password,int requestedAgent,bool confirmed)
    {
        Admin();Need(confirmed,"OPERATOR_CONFIRMATION_REQUIRED");Password(pass);
        PrivateDirectory(JournalDir);using var gate=new FileStream(Path.Combine(JournalDir,"operation.lock"),FileMode.OpenOrCreate,FileAccess.ReadWrite,FileShare.None);
        Journal j;Bound b;
        using(WindowsOperationGate.Acquire())
        {
            b=Bind(root);CheckRecoveryPayload();RequireRecoveryComponents(b);
            j=ReadJournal();
            Need(b.BoundCommit&&ProtocolMatches(b,j)&&Eq(j.Root,b.Root)&&j.TargetId==b.TargetId&&j.Phase is "local_restore_committed_pairing_pending" or "activation_prepared" or "activation_pairing","RECOVERY_PAIRING_NOT_ADMITTED");
            var first=Authenticate(b,manifest,pass);Need(first.check.Sha256==j.SourceSha,"BACKUP_IDENTITY_OR_HASH_CHANGED");
            FenceWriters(b);
            if(j.Phase=="local_restore_committed_pairing_pending")
            {
                WindowsOperationGate.AssertNoPairing(DataRoot);VerifyArchivedQueue(j);
                var proof=VerifyBoundCommit(b,j with{Phase="restore_started"},manifest,pass);
                Need(proof.RestoreOperation==j.RestoreOperation,"RESTORE_OPERATION_CHANGED");
                var snap=Bridge(b,j,"snapshot");
                var ids=snap.GetProperty("agents").EnumerateArray().Where(x=>B(x,"reenrollment_required")).Select(x=>x.GetProperty("id").GetInt32()).ToArray();
                int selected=requestedAgent==0&&ids.Length==1?ids[0]:requestedAgent;
                Need(selected>0&&ids.Contains(selected),"RECOVERY_SELECT_RESTORED_AGENT_ID");
                j=j with{Phase="activation_prepared",ActivationAgentId=selected,ActivationFingerprint=S(snap,"fingerprint"),ActivationArchiveDigest=S(snap,"archive_digest"),ActivationAuditHighwater=S(snap,"audit_hi"),ActivationProjectionHighwater=S(snap,"outbox_hi"),ActivationReportsTarget=S(snap,"reports_target")};
                WriteJournal(j); // proof BEFORE login or token rotation
            }
            else Need(requestedAgent==0||requestedAgent==j.ActivationAgentId,"RECOVERY_AGENT_ID_MISMATCH");
            VerifyArchivedQueue(j,j.Phase=="activation_pairing");
            if(j.Phase=="activation_pairing"&&Directory.Exists(Queue))
            {
                var state=Json(ServicesState);
                string Optional(string k)=>state.TryGetProperty(k,out var v)&&v.ValueKind==JsonValueKind.String?v.GetString()??"":"";
                Need(Optional("pending_pairing_id")==j.ActivationPairingId||Optional("last_pairing_id")==j.ActivationPairingId,"RECOVERY_NEW_QUEUE_LINEAGE_UNVERIFIED");
            }
            CheckSnapshot(Bridge(b,j,"snapshot"),j);
            if(j.Phase=="activation_prepared")
            {
                var ticket=Bridge(b,j,"issue",new(){{"username",username},{"password",password}});
                var code=S(ticket,"pairing_code");var pid=S(ticket,"pairing_id");var origin=S(ticket,"local_base_url");
                Need(System.Text.RegularExpressions.Regex.IsMatch(code,"^ws1_[a-f0-9]{24}_[a-f0-9]{48}$")&&pid=="wsp-"+code.Substring(4,24),"RECOVERY_PAIRING_TICKET_INVALID");
                j=j with{Phase="activation_pairing",ActivationPairingId=pid,ActivationOrigin=origin,ActivationCodeProtected=ProtectRecoveryCode(code)};
                WriteJournal(j);
            }
        }
        // Do not hold the shared SCM mutex across the child which acquires it.
        // The existing exclusive operation.lock and current journal are held.
        RunRecoveryPairingChild(j);
        using(WindowsOperationGate.Acquire())
        {
            try
            {
                CheckPairingState(j);VerifyArchivedQueue(j,true,false);
                CheckSnapshot(Bridge(b,j,"snapshot"),j);ProbeRestoredAgent(b,j,false);
                Need(Probe("SoknaRuntime",b.Root)?.State==4&&Probe("SoknaPrintWorker",b.Root)?.State==4,"RECOVERY_SCM_UNVERIFIED");
                Need(Probe("SoknaApache",b.Root) is {State:1,Start:4}&&Probe("SoknaMaintenanceSupervisor",b.Root) is {State:1,Start:4},"RECOVERY_WEB_WRITER_NOT_FENCED");
                WriteJournal(j with{Phase="activation_ready",ActivationCodeProtected=null});
            }
            catch { FenceWriters(b); throw; }
        }
        return new("RECOVERY_SCM_PAIRED_WEB_STILL_FENCED",true,false,true,false,manifest);
    }
    internal static Result ActivateRestoredLocal(string root,string manifest,string pass,bool confirmed)
    {
        Admin();Need(confirmed,"OPERATOR_CONFIRMATION_REQUIRED");Password(pass);PrivateDirectory(JournalDir);
        using var operation=WindowsOperationGate.Acquire();
        using var gate=new FileStream(Path.Combine(JournalDir,"operation.lock"),FileMode.OpenOrCreate,FileAccess.ReadWrite,FileShare.None);
        var b=Bind(root);CheckRecoveryPayload();RequireRecoveryComponents(b);
        var j=ReadJournal();
        Need(b.BoundCommit&&ProtocolMatches(b,j)&&Eq(j.Root,b.Root)&&j.TargetId==b.TargetId&&j.Phase is "activation_ready" or "activation_authorized" or "activation_complete","RECOVERY_ACTIVATION_NOT_ADMITTED");
        var first=Authenticate(b,manifest,pass);Need(first.check.Sha256==j.SourceSha,"BACKUP_IDENTITY_OR_HASH_CHANGED");
        CheckPairingState(j);VerifyArchivedQueue(j,true,false);
        if(j.Phase=="activation_ready")
        {
            Need(Probe("SoknaApache",b.Root) is {State:1,Start:4},"RECOVERY_WEB_WRITER_NOT_FENCED");
            CheckSnapshot(Bridge(b,j,"snapshot"),j);ProbeRestoredAgent(b,j,false);
            // Durable explicit authorization precedes the first opening of Local.
            j=j with{Phase="activation_authorized"};WriteJournal(j);
        }
        else ProbeRestoredAgent(b,j,true); // new orders are allowed after authorization; old archive must not change
        StartOwned(b,"SoknaPrintWorker");StartOwned(b,"SoknaRuntime");
        StartOwned(b,"SoknaApache",j.OriginalStartup.TryGetValue("SoknaApache",out var a)&&a==3?3:2);
        StartOwned(b,"SoknaMaintenanceSupervisor",j.OriginalStartup.TryGetValue("SoknaMaintenanceSupervisor",out var m)&&m==3?3:2);
        VerifyArchivedQueue(j,true,false);ProbeRestoredAgent(b,j,true);
        Need(Uri.TryCreate(j.ActivationOrigin,UriKind.Absolute,out var origin)&&origin.IsLoopback&&(origin.Scheme=="http"||origin.Scheme=="https")&&origin.AbsolutePath=="/"&&origin.UserInfo==""&&origin.Query==""&&origin.Fragment=="","RECOVERY_LOCAL_ORIGIN_INVALID");
        using(var client=new HttpClient(new HttpClientHandler{AllowAutoRedirect=false,UseProxy=false}){Timeout=TimeSpan.FromSeconds(15)})
        {
            using var response=client.GetAsync(new Uri(origin!,"manifest.php")).GetAwaiter().GetResult();
            Need(response.IsSuccessStatusCode&&response.Content.Headers.ContentType?.MediaType=="application/manifest+json","RECOVERY_LOCAL_HTTP_NOT_HEALTHY");
        }
        // Keep the entire receipt and old queue under the same transaction.
        // Public authority remains independently fenced; do not claim readiness.
        j=j with{Phase="activation_complete"};WriteJournal(j);
        var complete=Path.Combine(Path.GetDirectoryName(j.ArchivePath)!,"activation-receipt.json");
        Need(!File.Exists(complete),"RECOVERY_ACTIVATION_RECEIPT_CONFLICT");File.Move(JournalPath,complete);
        return new("LOCAL_RECOVERY_ACTIVATED_PUBLIC_REENROLLMENT_REQUIRED",true,false,true,false,manifest);
    }

    // Existing PHP engine owns the proof of rollback. This action never
    // starts a restore. A bound committed operation can advance only to
    // pairing-pending, never directly to operational readiness.
    internal static Result ReconcileInterrupted(string root,string manifest,string pass,bool confirmed)
    {
        Admin();Need(confirmed,"OPERATOR_CONFIRMATION_REQUIRED");Password(pass);
        using var operation=WindowsOperationGate.Acquire();WindowsOperationGate.AssertNoPairing(DataRoot);
        var b=Bind(root);PrivateDirectory(JournalDir);
        using var gate=new FileStream(Path.Combine(JournalDir,"operation.lock"),FileMode.OpenOrCreate,FileAccess.ReadWrite,FileShare.None);
        Need(File.Exists(JournalPath),"RECOVERY_JOURNAL_MISSING");SafePath(JournalPath);
        var j=ReadJournal();
        Need(Eq(j.Root,b.Root)&&j.TargetId==b.TargetId&&j.Phase=="restore_started"&&ProtocolMatches(b,j),"RECONCILIATION_NOT_ADMITTED");
        FenceWriters(b);VerifyArchivedQueue(j);
        var first=Authenticate(b,manifest,pass);Need(first.check.Sha256==j.SourceSha,"BACKUP_IDENTITY_OR_HASH_CHANGED");
        if(b.BoundCommit)
        {
            try
            {
                var committed=VerifyBoundCommit(b,j,manifest,pass);
                WriteJournal(committed);
                return new("LOCAL_COMMIT_PROVEN_WRITERS_FENCED_PAIRING_PENDING",true,false,true,false,manifest);
            }
            catch(InvalidOperationException ex) when(ex.Message=="BACKUP_ENGINE_VERIFY_COMMIT_EXIT_1_RESTORE_COMMIT_NOT_PROVEN")
            {
                // A missing/mismatched commit witness is NOT proof of rollback.
                // If the original seed is already verified intact (e.g. killed
                // before invoking PHP), only then may a new confirmation rearm.
                // Otherwise the existing offline reconciliation must prove the
                // original seed/empty target and restore media, below.
                if(B(first.authenticated,"target_ready"))
                {
                    var original=Authenticate(b,manifest,pass);
                    Need(original.check.Sha256==j.SourceSha&&B(original.authenticated,"target_ready"),"TARGET_NOT_PRISTINE_AFTER_RECONCILIATION");
                    FenceWriters(b);VerifyArchivedQueue(j);
                    WriteJournal(j with{Phase="queue_archived"});
                    return new("ROLLBACK_PROVEN_NEW_CONFIRMATION_REQUIRED",true,true,false,false,manifest);
                }
            }
        }
        // The exact existing CLI uses the immutable used receipt, recovery
        // lock, media lock, and exact original seed/empty proof. In particular
        // a committed or indeterminate operation cannot rearm the journal.
        var outcome=RunPhp(b,null,Path.Combine(b.Web,"tools","reconcile-interrupted-backup.php"),"--confirm-services-stopped");
        var proof=outcome.GetProperty("reconciliation");
        Need(B(outcome,"success")&&B(proof,"reconciled")&&B(proof,"retry_requires_new_confirmation")&&
             (B(proof,"target_matches_original_seed")||B(proof,"target_matches_original_empty")),"ROLLBACK_NOT_PROVEN");
        var second=Authenticate(b,manifest,pass);
        Need(second.check.Sha256==j.SourceSha&&B(second.authenticated,"target_ready"),"TARGET_NOT_PRISTINE_AFTER_RECONCILIATION");
        FenceWriters(b);VerifyArchivedQueue(j);
        // Delete only stale plaintext inputs bound to this proven rolled-back
        // transaction, never backups or archived queue files.
        var txDir=Path.GetDirectoryName(j.ArchivePath)!;PrivateDirectory(txDir);
        foreach(var file in Directory.EnumerateFiles(txDir,"pass-*.tmp"))
        {
            Need(System.Text.RegularExpressions.Regex.IsMatch(Path.GetFileName(file),"^pass-[a-f0-9]{32}\\.tmp$"),"UNEXPECTED_PASSPHRASE_FILE");
            SafePath(file);File.Delete(file);
        }
        WriteJournal(j with{Phase="queue_archived"});
        return new("ROLLBACK_PROVEN_NEW_CONFIRMATION_REQUIRED",true,true,false,false,manifest);
    }
    // Continue only before restore invocation. Unknown commit is never replayed.
    internal static Result RestorePrepared(string root,string manifest,string pass,bool confirmed)
    {
        Admin();Need(confirmed,"OPERATOR_CONFIRMATION_REQUIRED");Password(pass);
        using var operation=WindowsOperationGate.Acquire();WindowsOperationGate.AssertNoPairing(DataRoot);
        var b=Bind(root);var (check,auth)=Authenticate(b,manifest,pass);
        Need(B(auth,"target_ready"),"TARGET_NOT_PRISTINE_NO_OVERWRITE");
        PrivateDirectory(JournalDir);
        using var gate=new FileStream(Path.Combine(JournalDir,"operation.lock"),FileMode.OpenOrCreate,FileAccess.ReadWrite,FileShare.None);
        Journal j;
        if(File.Exists(JournalPath))
        {
            j=ReadJournal();
            Need(Eq(j.Root,b.Root)&&j.TargetId==b.TargetId&&j.SourceSha==check.Sha256&&ProtocolMatches(b,j),"OTHER_RECOVERY_PENDING");
            Need(j.Phase is "prepared" or "writers_fenced" or "archive_planned" or "queue_archived","COMMIT_UNKNOWN_OR_RESTORE_ALREADY_DONE");
            Need(Eq(j.ArchivePath,Path.Combine(JournalDir,j.Transaction,"print-worker")),"JOURNAL_ARCHIVE_INVALID");
        }
        else
        {
            var tx=Guid.NewGuid().ToString("N");var dir=Path.Combine(JournalDir,tx);PrivateDirectory(dir);
            var original=Writers.Select(n=>Probe(n,b.Root)).Where(s=>s!=null).ToDictionary(s=>s!.Name,s=>s!.Start);
            j=new(tx,b.Root,b.TargetId,check.Sha256,"prepared",Path.Combine(dir,"print-worker"),new(),original,b.BoundCommit?BoundProtocol:null,WindowsInstallRoot:ServicesRoot,WindowsDataRoot:DataRoot);WriteJournal(j);
        }
        FenceWriters(b);
        var fresh=Authenticate(b,manifest,pass);Need(fresh.check.Sha256==j.SourceSha&&B(fresh.authenticated,"target_ready"),"TARGET_CHANGED_AFTER_FENCE");
        if(j.Phase is "prepared" or "writers_fenced")
        {j=j with{Phase="writers_fenced"};WriteJournal(j);
         var files=Directory.Exists(Queue)?Inventory(Queue):new Dictionary<string,string>();
         j=j with{QueueFiles=files,Phase="archive_planned"};WriteJournal(j);}
        if(j.Phase=="archive_planned")
        {
            SafePath(j.ArchivePath);SafePath(Queue);
            if(Directory.Exists(Queue))
            {
                Need(!Directory.Exists(j.ArchivePath)&&Same(j.QueueFiles,Inventory(Queue)),"QUEUE_CHANGED_BEFORE_ARCHIVE");
                try{Directory.Move(Queue,j.ArchivePath);}
                catch(IOException ex){throw new InvalidOperationException("QUEUE_ARCHIVE_IO_"+(ex.HResult&0xffff));}
                catch(UnauthorizedAccessException){throw new InvalidOperationException("QUEUE_ARCHIVE_ACCESS_REFUSED");}
            }
            Need(!Directory.Exists(Queue)&&((Directory.Exists(j.ArchivePath)&&Same(j.QueueFiles,Inventory(j.ArchivePath)))||(!Directory.Exists(j.ArchivePath)&&j.QueueFiles.Count==0)),"QUEUE_ARCHIVE_UNVERIFIED");
            j=j with{Phase="queue_archived"};WriteJournal(j);
        }
        VerifyArchivedQueue(j);
        if(b.BoundCommit)
        {
            // Use the journal transaction as the authenticated engine binding;
            // the passphrase never becomes a file, command argument or receipt.
            j=j with{Phase="restore_started"};WriteJournal(j);
            var outcome=RunPhp(b,pass,Path.Combine(b.Web,"tools","restore-business-backup.php"),
                "restore-disaster","--confirm-services-stopped","--target-installation="+b.TargetId,
                "--input="+SourcePath(manifest),"--sha256="+j.SourceSha,"--restore-transaction="+j.Transaction,"--passphrase-stdin");
            Need(B(outcome,"success")&&B(outcome,"restored")&&!B(outcome,"operational_ready")&&
                 S(outcome,"target_installation_id")==b.TargetId&&S(outcome,"source_sha256")==j.SourceSha&&
                 B(outcome.GetProperty("recovery"),"disaster_print_archive"),"RESTORE_RECEIPT_UNVERIFIED");
            // Even a returned success requires independent positive proof
            // while writers are still fenced. An interruption leaves
            // restore_started and can be resolved without executing Restore.
            var committed=VerifyBoundCommit(b,j,manifest,pass);
            WriteJournal(committed);
            return new("LOCAL_COMMIT_PROVEN_WRITERS_FENCED_PAIRING_PENDING",true,false,true,false,manifest);
        }
        // The existing HN4 restore CLI requires a passphrase file. Private directory
        // has explicit non-inherited ACL. Never record the passphrase in the journal.
        var privateDir=Path.GetDirectoryName(j.ArchivePath)!;PrivateDirectory(privateDir);
        var passFile=Path.Combine(privateDir,"pass-"+Guid.NewGuid().ToString("N")+".tmp");
        using(var f=new FileStream(passFile,FileMode.CreateNew,FileAccess.Write,FileShare.None)){f.Write(Encoding.UTF8.GetBytes(pass));f.Flush(true);}
        try
        {
            j=j with{Phase="restore_started"};WriteJournal(j);
            var result=RunPhp(b,null,Path.Combine(b.Web,"tools","restore-business-backup.php"),"restore-disaster","--confirm-services-stopped","--target-installation="+b.TargetId,"--input="+SourcePath(manifest),"--sha256="+j.SourceSha,"--passphrase-file="+passFile);
            Need(B(result,"success")&&B(result,"restored")&&!B(result,"operational_ready")&&S(result,"target_installation_id")==b.TargetId&&S(result,"source_sha256")==j.SourceSha&&B(result.GetProperty("recovery"),"disaster_print_archive"),"RESTORE_RECEIPT_UNVERIFIED");
            var receipt=result.GetProperty("recovery");
            Need(!B(receipt,"recovery_receipt_finalization_pending"),"RESTORE_RECEIPT_FINALIZATION_PENDING");
            FenceWriters(b);Need(!Directory.Exists(Queue),"ACTIVE_QUEUE_REAPPEARED");
            j=j with{Phase="local_restore_committed_pairing_pending"};WriteJournal(j);
            return new("LOCAL_RESTORED_WRITERS_FENCED_PAIRING_PENDING",true,false,true,false,manifest);
        }
        finally{File.Delete(passFile);}
    }
}

internal sealed class DisasterRecoveryDialog : Form
{
    readonly TextBox root=new(){Dock=DockStyle.Fill};
    readonly TextBox manifest=new(){Dock=DockStyle.Fill};
    readonly TextBox secret=new(){Dock=DockStyle.Fill,UseSystemPasswordChar=true};
    readonly TextBox adminUser=new(){Dock=DockStyle.Fill};
    readonly TextBox adminPassword=new(){Dock=DockStyle.Fill,UseSystemPasswordChar=true};
    readonly NumericUpDown agentId=new(){Minimum=0,Maximum=int.MaxValue,Width=120};
    readonly Button connectRestored=new(){Text="اتصال عامل بازیابی‌شده",AutoSize=true},activateLocal=new(){Text="فعال‌سازی Local",AutoSize=true};
    readonly Label status=new(){Dock=DockStyle.Fill,TextAlign=ContentAlignment.TopRight};
    readonly Button pickRoot=new(){Text="انتخاب ریشه Local",AutoSize=true},pickBackup=new(){Text="انتخاب پشتیبان",AutoSize=true},export=new(){Text="ساخت پشتیبان",AutoSize=true},inspect=new(){Text="احراز پشتیبان",AutoSize=true},restore=new(){Text="بازیابی مقصد آماده",AutoSize=true},reconcile=new(){Text="بررسی عملیات ناتمام",AutoSize=true},pairingPending=new(){Text="احراز مرحله اتصال مجدد",AutoSize=true},close=new(){Text="بستن",AutoSize=true};
    bool busy;internal bool Busy=>busy;internal int StartedCount{get;private set;} internal int CompletedCount{get;private set;}internal DisasterRecoveryWorkflow.Result? LastResult{get;private set;} internal string LastCode{get;private set;}="";
    internal DisasterRecoveryDialog(Func<bool>? confirm = null, Func<string?>? outputPicker = null)
    {
        Text="سکنا | پشتیبان و بازیابی حادثه";ClientSize=new Size(850,560);MinimumSize=new Size(810,500);StartPosition=FormStartPosition.CenterParent;RightToLeft=RightToLeft.Yes;Font=SetupPalette.Font(10);BackColor=SetupPalette.Canvas;
        var g=new TableLayoutPanel{Dock=DockStyle.Fill,Padding=new Padding(18),ColumnCount=2,RowCount=10};g.ColumnStyles.Add(new(SizeType.Percent,100));g.ColumnStyles.Add(new(SizeType.AutoSize));
        var intro=new Label{AutoSize=true,MaximumSize=new Size(730,0),Text="بازیابی schema3 فقط روی نسخه دقیق پشتیبانی‌شده Local و مقصد خالیِ احرازشده انجام می‌شود. در بازیابی، سرویس‌های نویسنده متوقف و صف فیزیکی قبلی بایگانی می‌شود. اتصال مجدد و آمادگی بهره‌برداری جداگانه است."};g.Controls.Add(intro,0,0);g.SetColumnSpan(intro,2);
        g.Controls.Add(root,0,1);g.Controls.Add(pickRoot,1,1);g.Controls.Add(manifest,0,2);g.Controls.Add(pickBackup,1,2);
        g.Controls.Add(secret,0,3);g.Controls.Add(new Label{Text="عبارت رمز پشتیبان",AutoSize=true},1,3);
        g.Controls.Add(adminUser,0,4);g.Controls.Add(new Label{Text="نام کاربری مدیر Local",AutoSize=true},1,4);
        g.Controls.Add(adminPassword,0,5);g.Controls.Add(new Label{Text="رمز مدیر Local",AutoSize=true},1,5);
        g.Controls.Add(agentId,0,6);g.Controls.Add(new Label{Text="شناسه عامل چاپ (۰: تنها عامل)",AutoSize=true},1,6);
        var buttons=new FlowLayoutPanel{AutoSize=true,Dock=DockStyle.Fill,WrapContents=true};buttons.Controls.AddRange([export,inspect,restore,reconcile,pairingPending,connectRestored,activateLocal,close]);g.Controls.Add(buttons,0,7);g.SetColumnSpan(buttons,2);
        for(int i=0;i<=7;i++)g.RowStyles.Add(new(SizeType.AutoSize));g.RowStyles.Add(new(SizeType.Percent,100));g.Controls.Add(status,0,8);g.SetColumnSpan(status,2);
        Controls.Add(g);status.Text="هنوز هیچ بازیابی یا احراز محتوا انجام نشده است.";
        pickRoot.Click+=(_,_)=>{using var f=new FolderBrowserDialog();if(f.ShowDialog(this)==DialogResult.OK)root.Text=f.SelectedPath;};
        pickBackup.Click+=(_,_)=>{using var f=new OpenFileDialog{Filter="مشخصات پشتیبان (*.recovery.json)|*.recovery.json",CheckFileExists=true,Multiselect=false};if(f.ShowDialog(this)==DialogResult.OK)manifest.Text=f.FileName;};
        inspect.Click+=async(_,_)=>await Execute((r,m,p)=>DisasterRecoveryWorkflow.Inspect(r,m,p));
        export.Click+=async(_,_)=>{string? dest;if(outputPicker!=null)dest=outputPicker();else{using var f=new FolderBrowserDialog();dest=f.ShowDialog(this)==DialogResult.OK?f.SelectedPath:null;}if(dest!=null)await Execute((r,m,p)=>DisasterRecoveryWorkflow.Export(r,dest,p));};
        restore.Click+=async(_,_)=>{if(!(confirm?.Invoke()??(MessageBox.Show(this,"بازیابی فقط مقصد آماده و خالی را می‌پذیرد. سرویس‌های نویسنده غیرفعال می‌شوند و صف قبلی بایگانی خواهد شد. ادامه؟","تأیید بازیابی حادثه",MessageBoxButtons.YesNo,MessageBoxIcon.Warning,MessageBoxDefaultButton.Button2)==DialogResult.Yes)))return;await Execute((r,m,p)=>DisasterRecoveryWorkflow.RestorePrepared(r,m,p,true));};
        reconcile.Click+=async(_,_)=>{if(MessageBox.Show(this,"فقط تطبیق ایمن عملیات ناتمام انجام می‌شود. بازیابی مجدد خودکار نیست. ادامه؟","تطبیق بازیابی",MessageBoxButtons.YesNo,MessageBoxIcon.Warning,MessageBoxDefaultButton.Button2)!=DialogResult.Yes)return;await Execute((r,m,p)=>DisasterRecoveryWorkflow.ReconcileInterrupted(r,m,p,true));};
        pairingPending.Click+=async(_,_)=>{if(!(confirm?.Invoke()??(MessageBox.Show(this,"فقط احراز اتصال مجدد انجام می‌شود؛ سرویس‌های نویسنده متوقف می‌مانند. ادامه؟","احراز مرحله اتصال مجدد",MessageBoxButtons.YesNo,MessageBoxIcon.Warning,MessageBoxDefaultButton.Button2)==DialogResult.Yes)))return;await Execute((r,m,p)=>DisasterRecoveryWorkflow.VerifyPairingPending(r,m,p,true));};
        connectRestored.Click+=async(_,_)=>{if(!(confirm?.Invoke()??(MessageBox.Show(this,"اتصال همان عامل چاپ بازیابی‌شده انجام شود؟ Local Web تا احراز و تأیید جداگانه بسته می‌ماند.","اتصال بازیابی",MessageBoxButtons.YesNo,MessageBoxIcon.Warning,MessageBoxDefaultButton.Button2)==DialogResult.Yes)))return;var user=adminUser.Text;var pwd=adminPassword.Text;var id=(int)agentId.Value;await Execute((r,m,p)=>DisasterRecoveryWorkflow.PrepareRestoredPairing(r,m,p,user,pwd,id,true));};
        activateLocal.Click+=async(_,_)=>{if(!(confirm?.Invoke()??(MessageBox.Show(this,"پس از احراز اتصال، Local برای کار آماده می‌شود. اتصال Public همچنان باید جداگانه ثبت شود. ادامه؟","فعال‌سازی Local",MessageBoxButtons.YesNo,MessageBoxIcon.Warning,MessageBoxDefaultButton.Button2)==DialogResult.Yes)))return;await Execute((r,m,p)=>DisasterRecoveryWorkflow.ActivateRestoredLocal(r,m,p,true));};
        close.Click+=(_,_)=>Close();FormClosing+=(_,a)=>{if(busy)a.Cancel=true;};
    }
    async Task Execute(Func<string,string,string,DisasterRecoveryWorkflow.Result> action)
    {
        if(busy)return;busy=true;StartedCount++;LastResult=null;LastCode="";foreach(Control c in new Control[]{root,manifest,secret,adminUser,adminPassword,agentId,pickRoot,pickBackup,export,inspect,restore,reconcile,pairingPending,connectRestored,activateLocal,close})c.Enabled=false;
        var r=root.Text;var m=manifest.Text;var p=secret.Text;status.Text="در حال اجرای موتور واقعی پشتیبان و بازیابی…";
        try{LastResult=await Task.Run(()=>action(r,m,p));if(LastResult.Manifest!=null)manifest.Text=LastResult.Manifest;status.Text=LastResult.Code=="RECOVERY_SCM_PAIRED_WEB_STILL_FENCED"?"عامل بازیابی‌شده و سرویس‌ها احراز شدند. Local Web بسته است؛ برای بازگشت به کار، فعال‌سازی Local را انتخاب کنید.":LastResult.Code=="LOCAL_RECOVERY_ACTIVATED_PUBLIC_REENROLLMENT_REQUIRED"?"Local فعال شد. صف قدیمی محفوظ است؛ ثبت مجدد Public جداگانه لازم است.":LastResult.Code=="RECOVERY_PAIRING_PENDING_REPROVEN_WRITERS_FENCED"?"بازیابی ثبت‌شده و هویت مقصد دوباره احراز شد. صف قدیمی بایگانی است؛ اتصال مجدد و فعال‌سازی عملیاتی هنوز انجام نشده‌اند.":LastResult.Code=="ROLLBACK_PROVEN_NEW_CONFIRMATION_REQUIRED"?"بازگشت مقصد با شاهد معتبر احراز شد. برای بازیابی جدید، تأیید جداگانه لازم است.":LastResult.Restored?"داده Local بازیابی شد. صف قدیمی فعال نیست. سرویس‌های نویسنده غیرفعال مانده‌اند؛ اتصال مجدد هنوز احراز نشده است.":LastResult.TargetReady?"محتوا و رمز schema3 احراز شد؛ مقصد آماده است. هنوز بازیابی انجام نشده است.":"محتوای schema3 احراز شد؛ مقصد برای بازیابی آماده نیست یا نیاز به اتصال مجدد دارد.";if(!string.IsNullOrEmpty(LastResult.AgentChoices))status.Text+="\nعامل‌های بازیابی‌شده: "+LastResult.AgentChoices;}
        catch(Exception ex){LastCode=ex is InvalidOperationException&&System.Text.RegularExpressions.Regex.IsMatch(ex.Message,"^[A-Z0-9_]+$")?ex.Message:"RECOVERY_REFUSED_OR_FAILED";status.Text="عملیات تأیید نشد: "+LastCode+"\nاگر journal ایجاد شده، سرویس‌ها خودکار فعال نمی‌شوند.";}
        finally{secret.Clear();adminPassword.Clear();foreach(Control c in new Control[]{root,manifest,secret,adminUser,adminPassword,agentId,pickRoot,pickBackup,export,inspect,restore,reconcile,pairingPending,connectRestored,activateLocal,close})c.Enabled=true;CompletedCount++;busy=false;}
    }
    // Real button handlers for disposable native acceptance, no backend mock.
    internal void FillTest(string r,string m,string p){root.Text=r;manifest.Text=m;secret.Text=p;if(!string.Equals(secret.Text,p,StringComparison.Ordinal))throw new InvalidOperationException("NATIVE_PASSWORD_CONTROL_CHANGED_INPUT");}
    internal void ClickInspectForTest()=>inspect.PerformClick();
    internal void ClickRestoreForTest()=>restore.PerformClick();
    internal void ClickExportForTest()=>export.PerformClick();
    internal void ClickPairingPendingForTest()=>pairingPending.PerformClick();
}


internal static class DisasterRecoveryNativeSelfTest
{
    internal static int Run(string output)
    {
        if(Environment.GetEnvironmentVariable("GITHUB_ACTIONS")!="true"||Environment.GetEnvironmentVariable("RUNNER_ENVIRONMENT")!="github-hosted"||Environment.GetEnvironmentVariable("SOKNA_C58_NATIVE")!="YES")return 91;
        var root=Environment.GetEnvironmentVariable("SOKNA_C50_FIXTURE_ROOT")??"";
        var temp=Path.GetFullPath(Environment.GetEnvironmentVariable("RUNNER_TEMP")??"");
        if(!Path.GetFullPath(root).StartsWith(temp+Path.DirectorySeparatorChar,StringComparison.OrdinalIgnoreCase)||!Path.GetFullPath(output).StartsWith(temp+Path.DirectorySeparatorChar,StringComparison.OrdinalIgnoreCase))return 92;
        var pass=Environment.GetEnvironmentVariable("SOKNA_C58_QA_BACKUP_PASSWORD")??"";
        var phase=Environment.GetEnvironmentVariable("SOKNA_C58_PHASE")??"";
        var destination=Path.Combine(temp,"c58-backup");
        var checks=new Dictionary<string,bool>();var codes=new Dictionary<string,string>();
        Directory.CreateDirectory(output);Directory.CreateDirectory(destination);
        try
        {
            // Each action gets its own visible dialog and an independently
            // witnessed start/completion, so a no-op click or stale result
            // can never be counted as a valid or invalid passphrase.
            DisasterRecoveryWorkflow.Result? InvokeAction(string label,string m,string password,Action<DisasterRecoveryDialog> click)
            {
                using var f=new DisasterRecoveryDialog(()=>true,()=>destination);
                f.Show();f.Activate();Application.DoEvents();
                f.FillTest(root,m,password);Application.DoEvents();
                var startDeadline=DateTime.UtcNow.AddSeconds(15);
                var until=DateTime.UtcNow.AddMinutes(15);
                f.BeginInvoke(new Action(()=>click(f)));
                while((f.StartedCount!=1||f.CompletedCount!=1||f.Busy)&&DateTime.UtcNow<until)
                {
                    Application.DoEvents();Thread.Sleep(30);
                    if(f.StartedCount==0&&DateTime.UtcNow>startDeadline)throw new InvalidOperationException("GUI_ACTION_NOT_STARTED");
                    if(f.StartedCount>1||f.CompletedCount>1)throw new InvalidOperationException("GUI_ACTION_DUPLICATE");
                }
                checks[label+"_executed_once"]=f.StartedCount==1&&f.CompletedCount==1&&!f.Busy;
                if(!checks[label+"_executed_once"])throw new InvalidOperationException("GUI_ACTION_NOT_COMPLETED");
                codes[label]=f.LastCode;
                using(var bmp=new Bitmap(f.ClientSize.Width,f.ClientSize.Height))
                {f.DrawToBitmap(bmp,new Rectangle(Point.Empty,f.ClientSize));bmp.Save(Path.Combine(output,label+".png"));}
                var result=f.LastResult;f.Close();Application.DoEvents();return result;
            }
            if(phase=="export")
            {
                var result=InvokeAction("export","",pass,f=>f.ClickExportForTest());
                checks["real_gui_export_authenticated_schema3"]=result is {StreamVerified:true,Restored:false,OperationalReady:false,Manifest:not null};
                if(result?.Manifest!=null)File.WriteAllText(Path.Combine(output,"manifest-path.txt"),result.Manifest);
            }
            else if(phase=="corrupt-cross")
            {
                var manifest=Environment.GetEnvironmentVariable("SOKNA_C58_QA_MANIFEST")??"";
                var corrupt=InvokeAction("corrupt_authenticated_stream",manifest,pass,f=>f.ClickInspectForTest());
                checks["corrupt_stream_refused"]=corrupt==null&&codes["corrupt_authenticated_stream"].Contains("BACKUP_ENGINE_INSPECT_EXIT_",StringComparison.Ordinal)&&!DisasterRecoveryWorkflow.JournalExists();
            }
            else if(phase=="restore-cross")
            {
                var manifest=Environment.GetEnvironmentVariable("SOKNA_C58_QA_MANIFEST")??"";
                var good=InvokeAction("cross_machine_inspect",manifest,pass,f=>f.ClickInspectForTest());
                checks["authenticated_pristine_cross_machine_target"]=good is {StreamVerified:true,TargetReady:true,OperationalReady:false};
                if(checks["authenticated_pristine_cross_machine_target"])
                {
                    var restored=InvokeAction("cross_machine_restore",manifest,pass,f=>f.ClickRestoreForTest());
                    checks["cross_machine_schema3_restored"]=restored is {StreamVerified:true,Restored:true,OperationalReady:false};
                    checks["durable_journal_after_commit"]=DisasterRecoveryWorkflow.JournalExists();
                }
            }
            else if(phase=="pairing-pending-proof")
            {
                var manifest=Environment.GetEnvironmentVariable("SOKNA_C58_QA_MANIFEST")??"";
                var good=InvokeAction("pairing_pending_proof",manifest,pass,f=>f.ClickPairingPendingForTest());
                checks["recovery_pairing_admission"]=good is {StreamVerified:true,Restored:true,OperationalReady:false,Code:"RECOVERY_PAIRING_PENDING_REPROVEN_WRITERS_FENCED"};
                var wrong=InvokeAction("pairing_pending_wrong_password",manifest,"wrong-fixture-passphrase",f=>f.ClickPairingPendingForTest());
                checks["wrong_password_refused"]=wrong==null&&codes["pairing_pending_wrong_password"].Contains("BACKUP_AUTH_FAILED",StringComparison.Ordinal);
                var retry=InvokeAction("pairing_pending_retry",manifest,pass,f=>f.ClickPairingPendingForTest());
                checks["repeated_proof_no_activation"]=retry is {StreamVerified:true,Restored:true,OperationalReady:false,Code:"RECOVERY_PAIRING_PENDING_REPROVEN_WRITERS_FENCED"}&&DisasterRecoveryWorkflow.JournalExists();
            }
            else if(phase=="archive-blocked")
            {
                var manifest=Environment.GetEnvironmentVariable("SOKNA_C58_QA_MANIFEST")??"";
                var blocked=InvokeAction("archive_blocked",manifest,pass,f=>f.ClickRestoreForTest());
                checks["real_sharing_violation_refused"]=blocked==null&&(codes["archive_blocked"]=="QUEUE_ARCHIVE_IO_32"||codes["archive_blocked"]=="QUEUE_ARCHIVE_IO_5"||codes["archive_blocked"]=="QUEUE_ARCHIVE_ACCESS_REFUSED")&&DisasterRecoveryWorkflow.JournalExists();
            }
            else if(phase=="restore"||phase=="resume")
            {
                var manifest=Environment.GetEnvironmentVariable("SOKNA_C58_QA_MANIFEST")??"";
                var good=InvokeAction("first_valid_passphrase",manifest,pass,f=>f.ClickInspectForTest());
                checks["first_valid_inspection"]=good is {StreamVerified:true,TargetReady:true,OperationalReady:false};
                var wrong=InvokeAction("wrong_passphrase",manifest,"wrong-fixture-passphrase",f=>f.ClickInspectForTest());
                checks["wrong_passphrase_refused"]=wrong==null&&codes["wrong_passphrase"].Contains("BACKUP_AUTH_FAILED",StringComparison.Ordinal)&&(DisasterRecoveryWorkflow.JournalExists()==(phase=="resume"));
                if(!checks["first_valid_inspection"]||!checks["wrong_passphrase_refused"])
                {
                    File.WriteAllText(Path.Combine(output,"gui-receipt.json"),JsonSerializer.Serialize(new{status="FAIL",phase,checks,codes,fixture_only=true,operational_ready=false,production_authorized=false},new JsonSerializerOptions{WriteIndented=true}));
                    return 94;
                }
                var again=InvokeAction("correct_passphrase",manifest,pass,f=>f.ClickInspectForTest());
                checks["authenticated_pristine_target"]=again is {StreamVerified:true,TargetReady:true,OperationalReady:false};
                var restored=InvokeAction("restore",manifest,pass,f=>f.ClickRestoreForTest());
                checks["actual_gui_schema3_restore"]=restored is {StreamVerified:true,Restored:true,OperationalReady:false};
                checks["durable_journal_after_commit"]=DisasterRecoveryWorkflow.JournalExists();
                var duplicate=InvokeAction("duplicate",manifest,pass,f=>f.ClickRestoreForTest());
                checks["duplicate_restore_refused"]=duplicate==null&&DisasterRecoveryWorkflow.JournalExists();
            }
            else return 93;
            var passAll=checks.Count>0&&checks.Values.All(x=>x);
            File.WriteAllText(Path.Combine(output,"gui-receipt.json"),JsonSerializer.Serialize(new{status=passAll?"PASS":"FAIL",phase,checks,codes,fixture_only=true,operational_ready=false,production_authorized=false},new JsonSerializerOptions{WriteIndented=true}));
            return passAll?0:94;
        }catch(Exception ex){File.WriteAllText(Path.Combine(output,"safe-error.txt"),ex is InvalidOperationException&&System.Text.RegularExpressions.Regex.IsMatch(ex.Message,"^[A-Z0-9_]+$")?ex.Message:ex.GetType().Name);File.WriteAllText(Path.Combine(output,"gui-receipt.json"),JsonSerializer.Serialize(new{status="FAIL",phase,checks,codes,fixture_only=true,operational_ready=false,production_authorized=false}));return 95;}
    }
}
