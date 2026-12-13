using System.Diagnostics;
using System.Net.NetworkInformation;
using System.Security.AccessControl;
using System.Security.Cryptography;
using System.Security.Principal;
using System.Text.Json;
using System.Text.RegularExpressions;

namespace Sokna.Prerequisites.Setup;

// Same-profile, cold recovery of missing services only. No replacement,
// initialization, DB downgrade, firewall mutation, or automatic data restore.
internal sealed class RetainedServiceRecovery
{
    internal sealed record Entry(string Format,string Id,string Identity,string BackupHash,string Phase);
    internal sealed record Witness(string Path,long Size,string Sha256,string Acl);
    const string Format="sokna-retained-service-recovery-v1";
    static readonly AccessControlSections Sections=AccessControlSections.Access|AccessControlSections.Owner|AccessControlSections.Group;
    internal static string Base(string root)=>Path.Combine(root,"Backups","PrerequisiteRecovery");
    static string Journal(string root)=>Path.Combine(Base(root),"current.json");
    static string Backup(string root,Entry entry)=>Path.Combine(Base(root),entry.Id);
    static string Hash(byte[] bytes)=>Convert.ToHexString(SHA256.HashData(bytes));
    static string FileHash(string path){using var s=File.OpenRead(path);return Convert.ToHexString(SHA256.HashData(s));}
    static void Physical(string p){if(PrerequisiteInspection.IsReparsePath(p))throw new InvalidOperationException("RECOVERY_REPARSE_REFUSED");}
    static Entry? Read(string root)
    {
        var path=Journal(root);Physical(path);
        if(!File.Exists(path))return null;
        if(new FileInfo(path).Length is <=0 or >8192)throw new InvalidDataException("RECOVERY_JOURNAL_SIZE");
        var e=JsonSerializer.Deserialize<Entry>(File.ReadAllBytes(path));
        if(e==null||e.Format!=Format||!Regex.IsMatch(e.Id??"",@"\A[0-9a-f]{32}\z")||
           !Regex.IsMatch(e.Identity??"",@"\A[0-9A-F]{64}\z")||!Regex.IsMatch(e.BackupHash??"",@"\A[0-9A-F]{64}\z")||
           e.Phase is not ("backup_ready" or "database_start_intent" or "committed"))
            throw new InvalidDataException("RECOVERY_JOURNAL_INVALID");
        return e;
    }
    internal static bool PendingOrUnreadable(string root){try{return Read(root) is {Phase:not "committed"};}catch{return true;}}
    internal static void RequireNoPending(string root){if(PendingOrUnreadable(root))throw new InvalidOperationException("RETAINED_SERVICE_RECOVERY_PENDING");}
    internal static bool Candidate(InstallObservation x)
    {
        try{
            var pending=Read(x.SelectedRoot);
            bool resume=pending is {Phase:not "committed"};
            if(!resume&&(x.Apache.Status!="not_registered"||x.Maria.Status!="not_registered"))return false;
            if(x.Apache.Status is not ("registered" or "not_registered")||x.Maria.Status is not ("registered" or "not_registered"))return false;
            if(x.LayoutIssues.Any(v=>v is not ("reparse_web" or "apache_managed_include_layout"))||
               x.WebResolutionDetail!="production_sibling_slot"||x.ResolvedWebRoot==null||!x.Web.BindingCurrent||!x.OriginMatches||
               x.StateStatus!="matches"||x.DataStatus!="present"||x.ActualPort==null||x.ActualPort!=x.SavedPort||
               x.LanEnabled==null||x.Wildcard!=x.LanEnabled)return false;
            var root=x.SelectedRoot;
            var conf=Path.Combine(root,"Infrastructure","Apache","conf","httpd.conf");
            var ini=Path.Combine(root,"Data","MariaDB","my.ini");
            var php=Path.Combine(root,"Infrastructure","PHP","php.exe");
            foreach(var f in new[]{conf,ini,php,Path.Combine(root,"Infrastructure","Apache","bin","httpd.exe")})
                if(!File.Exists(f)||PrerequisiteInspection.IsReparsePath(f)||new FileInfo(f).Length==0)return false;
            foreach(var name in new[]{"VERSION.txt",".sokna-installation.json","bootstrap.php","public/index.php","public/login.php"}){
                var file=Path.Combine(x.ResolvedWebRoot!,name.Replace('/',Path.DirectorySeparatorChar));
                if(!File.Exists(file)||PrerequisiteInspection.IsReparsePath(file))return false;
            }
            var a=ApacheLanFiles.Read(conf);
            var policy=LanAccess.Load(Path.Combine(root,"Infrastructure"));
            return a.MatchesPolicy(policy)&&a.Port==x.ActualPort&&
                PrerequisiteInspection.Same(a.DocumentRoot,x.DocumentRoot)&&
                PrerequisiteInspection.Same(x.ActualData,Path.Combine(root,"Data","MariaDB"));
        }catch{return false;}
    }
    internal static void VerifyMariaConfig(string ini,string maria,string data)
    {
        // Cold backup scope cannot claim external tablespaces or includes.
        var text=File.ReadAllText(ini);string group="";
        foreach(var raw in text.Split('\n')){
            var l=raw.Trim();if(l.Length==0||l.StartsWith("#")||l.StartsWith(";"))continue;
            if(l.StartsWith("[")&&l.EndsWith("]")){group=l.ToLowerInvariant();if(group is not ("[mysqld]" or "[mariadbd]" or "[server]" or "[client]"))throw new InvalidDataException("RECOVERY_DB_GROUP_UNSUPPORTED");continue;}
            int k=l.IndexOf('=');if(k<=0)throw new InvalidDataException("RECOVERY_DB_OPTION_UNSUPPORTED");
            string key=l[..k].Trim().Replace('_','-').ToLowerInvariant(),v=l[(k+1)..].Trim().Trim('"','\'');
            bool ok=key switch{
                "port"=>v=="3306",
                "bind-address"=>v=="127.0.0.1",
                "datadir"=>PrerequisiteInspection.Same(v,data),
                "basedir"=>PrerequisiteInspection.Same(v,maria),
                "plugin-dir"=>PrerequisiteInspection.Same(v,Path.Combine(maria,"lib","plugin")),
                "character-set-server"=>v=="utf8mb4",
                "collation-server"=>Regex.IsMatch(v,@"\Autf8mb4_[a-z0-9_]+\z"),
                "log-error"=>PrerequisiteInspection.Same(v,Path.Combine(Path.GetDirectoryName(maria)!,"Logs","mariadb-error.log")),
                _=>false};
            if(!ok||group=="")throw new InvalidDataException("RECOVERY_DB_OPTION_UNSUPPORTED");
        }
    }
    static string Acl(FileSystemInfo f)=>f is DirectoryInfo dir?dir.GetAccessControl(Sections).GetSecurityDescriptorSddlForm(Sections):((FileInfo)f).GetAccessControl(Sections).GetSecurityDescriptorSddlForm(Sections);
    static List<Witness> Tree(string root)
    {
        Physical(root);var rows=new List<Witness>();
        void Visit(DirectoryInfo dir){
            Physical(dir.FullName);rows.Add(new(Path.GetRelativePath(root,dir.FullName),-1,"",Acl(dir)));
            foreach(var f in dir.EnumerateFileSystemInfos().OrderBy(x=>x.Name,StringComparer.Ordinal)){
                Physical(f.FullName);
                if(f is DirectoryInfo child)Visit(child);
                else {var file=(FileInfo)f;if(file.Extension.Equals(".isl",StringComparison.OrdinalIgnoreCase))throw new InvalidDataException("RECOVERY_EXTERNAL_TABLESPACE");rows.Add(new(Path.GetRelativePath(root,f.FullName),file.Length,FileHash(f.FullName),Acl(f)));}
            }
        }
        Visit(new DirectoryInfo(root));return rows;
    }
    static void PrivateDirectory(string path)
    {
        Physical(path);Directory.CreateDirectory(path);
        var acl=new DirectorySecurity();acl.SetAccessRuleProtection(true,false);
        var admins=new SecurityIdentifier("S-1-5-32-544");acl.SetOwner(admins);
        foreach(var sid in new[]{admins,new SecurityIdentifier("S-1-5-18")})
            acl.AddAccessRule(new FileSystemAccessRule(sid,FileSystemRights.FullControl,InheritanceFlags.ContainerInherit|InheritanceFlags.ObjectInherit,PropagationFlags.None,AccessControlType.Allow));
        new DirectoryInfo(path).SetAccessControl(acl);
    }
    static void RequirePrivateDirectory(string path)
    {
        Physical(path);
        var acl=new DirectoryInfo(path).GetAccessControl(Sections);
        if(!acl.AreAccessRulesProtected||acl.GetOwner(typeof(SecurityIdentifier))?.Value!="S-1-5-32-544"||
           acl.GetAccessRules(true,true,typeof(SecurityIdentifier)).Cast<FileSystemAccessRule>().Any(r=>r.AccessControlType==AccessControlType.Allow&&r.IdentityReference.Value is not ("S-1-5-32-544" or "S-1-5-18")))
            throw new InvalidOperationException("RECOVERY_BACKUP_ACL_UNVERIFIED");
    }
    static bool SameContent(IEnumerable<Witness> a,IEnumerable<Witness> b)
        =>a.Select(x=>(x.Path,x.Size,x.Sha256)).SequenceEqual(b.Select(x=>(x.Path,x.Size,x.Sha256)));
    static void VerifyPrivateTree(string path)
    {
        foreach(var row in Tree(path)){
            var descriptor=new RawSecurityDescriptor(row.Acl);
            if(descriptor.DiscretionaryAcl==null||descriptor.Owner?.Value is not ("S-1-5-32-544" or "S-1-5-18")||
               descriptor.DiscretionaryAcl.Cast<GenericAce>().Any(a=>a is QualifiedAce q&&q.AceQualifier==AceQualifier.AccessAllowed&&q.SecurityIdentifier.Value is not ("S-1-5-32-544" or "S-1-5-18")))
                throw new InvalidOperationException("RECOVERY_BACKUP_TREE_ACL_UNVERIFIED");
        }
    }
    static void CopyTree(string src,string dest)
    {
        var before=Tree(src);Directory.CreateDirectory(dest);
        var psi=new ProcessStartInfo(Path.Combine(Environment.SystemDirectory,"robocopy.exe")){UseShellExecute=false,CreateNoWindow=true,RedirectStandardOutput=true,RedirectStandardError=true};
        // Backups must not inherit the original installation's potentially
        // broad ACL. Original owner/group/DACL are stored losslessly in a
        // separate protected manifest. Keep backup bytes admin/SYSTEM-only.
        foreach(var a in new[]{src,dest,"/E","/COPY:DAT","/DCOPY:DAT","/XJ","/R:0","/W:0","/B","/NFL","/NDL","/NJH","/NJS","/NP"})psi.ArgumentList.Add(a);
        using var p=Process.Start(psi)??throw new InvalidOperationException("RECOVERY_BACKUP_START_FAILED");
        var so=p.StandardOutput.ReadToEndAsync();var se=p.StandardError.ReadToEndAsync();
        if(!p.WaitForExit(600000)){p.Kill(true);throw new TimeoutException("RECOVERY_BACKUP_TIMEOUT");}
        Task.WaitAll(so,se);if(p.ExitCode>=8)throw new InvalidOperationException("RECOVERY_BACKUP_COPY_FAILED_"+p.ExitCode);
        // Explicitly fix the backup root and child owner to administrators;
        // never modify the live ACL. DACL remains protected by the private
        // ancestor, and every copied item's effective ACL is checked below.
        var admins=new SecurityIdentifier("S-1-5-32-544");
        foreach(var row in Tree(dest)){
            var f=Path.Combine(dest,row.Path);
            if(row.Size<0){var di=new DirectoryInfo(f);var acl=di.GetAccessControl(Sections);acl.SetOwner(admins);di.SetAccessControl(acl);}
            else{var fi=new FileInfo(f);var acl=fi.GetAccessControl(Sections);acl.SetOwner(admins);fi.SetAccessControl(acl);}
        }
        if(!before.SequenceEqual(Tree(src))||!SameContent(before,Tree(dest)))throw new InvalidOperationException("RECOVERY_BACKUP_CONTENT_OR_SOURCE_ACL_MISMATCH");
        VerifyPrivateTree(dest);
        LanAccess.WriteAtomic(dest+".acl.json",JsonSerializer.SerializeToUtf8Bytes(before));
        var read=JsonSerializer.Deserialize<List<Witness>>(File.ReadAllBytes(dest+".acl.json"));
        if(read==null||!before.SequenceEqual(read))throw new InvalidOperationException("RECOVERY_ACL_MANIFEST_READBACK");
    }
    static List<Witness> ReadManifest(string path)
    {
        Physical(path);return JsonSerializer.Deserialize<List<Witness>>(File.ReadAllBytes(path))??throw new InvalidDataException("RECOVERY_ACL_MANIFEST_INVALID");
    }
    internal static Entry Prepare(string root,string identity,string slot,Action proveCold)
    {
        var existing=Read(root);
        if(existing is {Phase:not "committed"}){
            if(existing.Identity!=identity)throw new InvalidOperationException("RECOVERY_IDENTITY_CHANGED");
            VerifyBackup(root,existing);
            if(existing.Phase=="backup_ready"){
                proveCold();
                if(!Tree(Path.Combine(root,"Data","MariaDB")).SequenceEqual(ReadManifest(Path.Combine(Backup(root,existing),"MariaDB-data.acl.json"))))throw new InvalidOperationException("RECOVERY_COLD_DATA_CHANGED");
            }
            return existing;
        }
        proveCold();
        var parent=Base(root);Physical(parent);
        if(!Directory.Exists(parent))PrivateDirectory(parent);
        RequirePrivateDirectory(parent);
        var id=Guid.NewGuid().ToString("N");var dest=Path.Combine(parent,id);PrivateDirectory(dest);
        CopyTree(Path.Combine(root,"Data","MariaDB"),Path.Combine(dest,"MariaDB-data"));
        CopyTree(Path.Combine(root,"Infrastructure","Apache","conf"),Path.Combine(dest,"Apache-conf"));
        // Config files can contain credentials. Restrict their copied ACL to
        // the protected parent rather than exposing originals in receipts.
        foreach(var (src,name) in new[]{(Path.Combine(root,"config.php"),"config.php"),(Path.Combine(root,"install.lock"),"install.lock"),(Path.Combine(slot,".sokna-installation.json"),"binding.json"),(Path.Combine(root,"Infrastructure","PHP","php.ini"),"php.ini"),(Path.Combine(root,"Infrastructure","infrastructure-state.json"),"infrastructure-state.json")}){
            Physical(src);var pin=FileHash(src);var acl=Acl(new FileInfo(src));File.Copy(src,Path.Combine(dest,name));if(FileHash(Path.Combine(dest,name))!=pin||FileHash(src)!=pin||Acl(new FileInfo(src))!=acl)throw new InvalidOperationException("RECOVERY_CONFIG_BACKUP_CHANGED");
            LanAccess.WriteAtomic(Path.Combine(dest,name+".acl.json"),JsonSerializer.SerializeToUtf8Bytes(acl));
        }
        var lanPath=LanAccess.StatePath(Path.Combine(root,"Infrastructure"));
        if(File.Exists(lanPath)){
            Physical(lanPath);var pin=FileHash(lanPath);var acl=Acl(new FileInfo(lanPath));
            File.Copy(lanPath,Path.Combine(dest,"lan-access-v1.json"));
            if(FileHash(Path.Combine(dest,"lan-access-v1.json"))!=pin||FileHash(lanPath)!=pin||Acl(new FileInfo(lanPath))!=acl)throw new InvalidOperationException("RECOVERY_LAN_BACKUP_CHANGED");
            LanAccess.WriteAtomic(Path.Combine(dest,"lan-access-v1.json.acl.json"),JsonSerializer.SerializeToUtf8Bytes(acl));
        }
        proveCold();
        // Every metadata/config file is also protected. Newly created files
        // can be owned by the elevated user rather than the Administrators group.
        var admins=new SecurityIdentifier("S-1-5-32-544");
        foreach(var row in Tree(dest).Where(x=>x.Size>=0)){
            var f=new FileInfo(Path.Combine(dest,row.Path));var acl=f.GetAccessControl(Sections);acl.SetOwner(admins);f.SetAccessControl(acl);
        }
        VerifyPrivateTree(dest);
        var e=new Entry(Format,id,identity,Hash(JsonSerializer.SerializeToUtf8Bytes(Tree(dest))),"backup_ready");
        LanAccess.WriteAtomic(Journal(root),JsonSerializer.SerializeToUtf8Bytes(e));if(Read(root)!=e)throw new InvalidOperationException("RECOVERY_JOURNAL_READBACK");
        VerifyBackup(root,e);return e;
    }
    internal static void VerifyBackup(string root,Entry e)
    {
        RequirePrivateDirectory(Base(root));RequirePrivateDirectory(Backup(root,e));
        VerifyPrivateTree(Backup(root,e));
        if(Hash(JsonSerializer.SerializeToUtf8Bytes(Tree(Backup(root,e))))!=e.BackupHash)throw new InvalidOperationException("RECOVERY_BACKUP_CHANGED");
    }
    internal static void VerifyColdData(string root,Entry e)
    {
        if(e.Phase!="backup_ready"||Read(root)!=e)throw new InvalidOperationException("RECOVERY_COLD_PHASE_REQUIRED");
        VerifyBackup(root,e);
        if(!Tree(Path.Combine(root,"Data","MariaDB")).SequenceEqual(ReadManifest(Path.Combine(Backup(root,e),"MariaDB-data.acl.json"))))
            throw new InvalidOperationException("RECOVERY_COLD_DATA_CHANGED");
    }
    // NTFS restore needs the already-assigned Windows restore privilege to
    // set the original owner SID, e.g. SYSTEM. Do not assign new rights or
    // substitute the current administrator as owner. Restore previous token
    // state synchronously, including on failure.
    [System.Runtime.InteropServices.StructLayout(System.Runtime.InteropServices.LayoutKind.Sequential)]
    struct RestoreLuid { public uint Low; public int High; }
    [System.Runtime.InteropServices.StructLayout(System.Runtime.InteropServices.LayoutKind.Sequential)]
    struct RestoreTokenPrivileges { public uint Count; public RestoreLuid Luid; public uint Attributes; }
    [System.Runtime.InteropServices.DllImport("advapi32.dll",SetLastError=true)]
    static extern bool OpenProcessToken(IntPtr process,uint access,out Microsoft.Win32.SafeHandles.SafeAccessTokenHandle token);
    [System.Runtime.InteropServices.DllImport("advapi32.dll",SetLastError=true,CharSet=System.Runtime.InteropServices.CharSet.Unicode)]
    static extern bool LookupPrivilegeValue(string? system,string name,out RestoreLuid luid);
    [System.Runtime.InteropServices.DllImport("advapi32.dll",SetLastError=true)]
    static extern bool AdjustTokenPrivileges(Microsoft.Win32.SafeHandles.SafeAccessTokenHandle token,bool disableAll,
        ref RestoreTokenPrivileges state,int size,out RestoreTokenPrivileges previous,out int returned);
    internal static void WithRestorePrivilege(Action action)
    {
        using var process=Process.GetCurrentProcess();
        if(!OpenProcessToken(process.Handle,0x28,out var token))
            throw new System.ComponentModel.Win32Exception(System.Runtime.InteropServices.Marshal.GetLastWin32Error(),"RECOVERY_RESTORE_TOKEN_OPEN");
        using(token){
            if(!LookupPrivilegeValue(null,"SeRestorePrivilege",out var luid))
                throw new System.ComponentModel.Win32Exception(System.Runtime.InteropServices.Marshal.GetLastWin32Error(),"RECOVERY_RESTORE_PRIVILEGE_LOOKUP");
            var requested=new RestoreTokenPrivileges{Count=1,Luid=luid,Attributes=2};
            int size=System.Runtime.InteropServices.Marshal.SizeOf<RestoreTokenPrivileges>();
            bool adjusted=AdjustTokenPrivileges(token,false,ref requested,size,out var previous,out _);
            int err=System.Runtime.InteropServices.Marshal.GetLastWin32Error();
            if(!adjusted||err!=0)throw new System.ComponentModel.Win32Exception(err,"RECOVERY_RESTORE_PRIVILEGE_UNAVAILABLE");
            try{action();}
            finally{
                bool reset=AdjustTokenPrivileges(token,false,ref previous,size,out _,out _);
                int resetError=System.Runtime.InteropServices.Marshal.GetLastWin32Error();
                if(!reset||resetError!=0)throw new System.ComponentModel.Win32Exception(resetError,"RECOVERY_RESTORE_PRIVILEGE_RESET");
            }
        }
    }
    [System.Runtime.InteropServices.DllImport("advapi32.dll",CharSet=System.Runtime.InteropServices.CharSet.Unicode,SetLastError=true)]
    static extern bool SetFileSecurityW(string path,uint information,byte[] descriptor);
    static void RestoreRecordedDescriptor(string path,Witness row)
        =>ApplyRecordedDescriptor(path,row.Acl,row.Size<0);

    internal static void ApplyRecordedDescriptor(string path,string sddl,bool directory)
    {
        Physical(path);
        var original=new RawSecurityDescriptor(sddl);
        // Historical NTFS descriptors may contain inherited ACEs that predate
        // a parent's current ACL (MariaDB vendor installer case). The normal
        // auto-inheriting setter recomputes them. Use the non-propagating
        // Win32 setter for precisely those original non-auto-inherited,
        // unprotected descriptors. It is not a permission reset.
        if((original.ControlFlags&(ControlFlags.DiscretionaryAclAutoInherited|ControlFlags.DiscretionaryAclProtected))==0)
        {
            var bytes=new byte[original.BinaryLength];original.GetBinaryForm(bytes,0);
            if(!SetFileSecurityW(path,7,bytes))
                throw new System.ComponentModel.Win32Exception(System.Runtime.InteropServices.Marshal.GetLastWin32Error(),"RECOVERY_RESTORE_DESCRIPTOR_WRITE");
        }
        else if(directory){var acl=new DirectorySecurity();acl.SetSecurityDescriptorSddlForm(sddl,Sections);new DirectoryInfo(path).SetAccessControl(acl);}
        else{var acl=new FileSecurity();acl.SetSecurityDescriptorSddlForm(sddl,Sections);new FileInfo(path).SetAccessControl(acl);}
    }
    // Restores to an independent fresh sibling only; never overwrites live
    // data, starts an engine, or makes a rollback decision.
    internal static string RestoreIndependentCopy(string root)
    {
        var e=Read(root)??throw new InvalidOperationException("RECOVERY_BACKUP_REQUIRED");
        if(e.Phase!="committed")throw new InvalidOperationException("RECOVERY_COMMITTED_REQUIRED");
        VerifyBackup(root,e);
        var src=Path.Combine(Backup(root,e),"MariaDB-data");
        var expected=ReadManifest(Path.Combine(Backup(root,e),"MariaDB-data.acl.json"));
        if(!SameContent(expected,Tree(src)))throw new InvalidOperationException("RECOVERY_RESTORE_SOURCE_MISMATCH");
        var dest=Path.Combine(root,"Data","MariaDB.restore."+Guid.NewGuid().ToString("N"));
        Physical(dest);if(Directory.Exists(dest)||File.Exists(dest))throw new InvalidOperationException("RECOVERY_RESTORE_DEST_EXISTS");
        Directory.CreateDirectory(dest);
        foreach(var row in expected){
            var from=Path.GetFullPath(Path.Combine(src,row.Path));var to=Path.GetFullPath(Path.Combine(dest,row.Path));
            if(row.Path!="."&&(!from.StartsWith(src+"\\",StringComparison.OrdinalIgnoreCase)||!to.StartsWith(dest+"\\",StringComparison.OrdinalIgnoreCase)))
                throw new InvalidDataException("RECOVERY_RESTORE_PATH_ESCAPE");
            Physical(from);Physical(to);
            if(row.Size<0)Directory.CreateDirectory(to);
            else File.Copy(from,to,false);
        }
        // Apply the original owner, group and DACL top-down on the fresh
        // sibling, with the original parent inheritance context. Verify exact
        // SDDL, not merely a successful SetAccessControl return code.
        WithRestorePrivilege(()=>{
        foreach(var row in expected){
            var to=Path.Combine(dest,row.Path);
            RestoreRecordedDescriptor(to,row);
        }
        });
        var actual=Tree(dest);
        if(!expected.SequenceEqual(actual))
        {
            // Diagnostics must not expose production paths, hashes or ACLs.
            // Full witness is allowed only on the synthetic hosted QA root.
            var temp=Environment.GetEnvironmentVariable("RUNNER_TEMP");
            if(Environment.GetEnvironmentVariable("GITHUB_ACTIONS")=="true"&&Environment.GetEnvironmentVariable("RUNNER_ENVIRONMENT")=="github-hosted"&&
               !string.IsNullOrEmpty(temp)&&PrerequisiteInspection.Same(root,Path.Combine(temp,"c22-retained-app")))
            {
                object? Descriptor(Witness? w)
                {
                    if(w==null)return null;
                    var d=new RawSecurityDescriptor(w.Acl);
                    return new {w.Path,w.Size,w.Sha256,w.Acl,Owner=d.Owner?.Value,Group=d.Group?.Value,Flags=d.ControlFlags.ToString(),
                        Dacl=d.DiscretionaryAcl?.Cast<GenericAce>().Select(ace=>ace is QualifiedAce q?new{Type=ace.AceType.ToString(),Flags=ace.AceFlags.ToString(),Sid=q.SecurityIdentifier.Value,Mask=q.AccessMask}:null).ToArray()};
                }
                int n=0;
                while(n<expected.Count&&n<actual.Count&&expected[n]==actual[n])n++;
                var mismatch=new {ExpectedCount=expected.Count,ActualCount=actual.Count,Index=n,Expected=Descriptor(n<expected.Count?expected[n]:null),Actual=Descriptor(n<actual.Count?actual[n]:null)};
                throw new InvalidOperationException("RECOVERY_RESTORE_CONTENT_OR_ACL_MISMATCH:"+JsonSerializer.Serialize(mismatch));
            }
            throw new InvalidOperationException("RECOVERY_RESTORE_CONTENT_OR_ACL_MISMATCH");
        }
        VerifyBackup(root,e);
        return dest;
    }
    internal static Entry Advance(string root,Entry old,string phase)
    {
        if(Read(root)!=old||!(old.Phase=="backup_ready"&&phase=="database_start_intent"||old.Phase=="database_start_intent"&&phase=="committed"))throw new InvalidOperationException("RECOVERY_JOURNAL_TRANSITION");
        var e=old with{Phase=phase};LanAccess.WriteAtomic(Journal(root),JsonSerializer.SerializeToUtf8Bytes(e));
        if(Read(root)!=e)throw new InvalidOperationException("RECOVERY_JOURNAL_READBACK");return e;
    }
}

internal sealed partial class MainForm
{
    private async Task RecoverRetainedServicesAsync(InstallObservation plan,CancellationToken token,bool showNotice=true,Action? afterDatabaseStartQa=null)
    {
        using var machine=PrerequisiteMutationScope.Acquire("prerequisites-retained-service-recovery");
        using var lan=LanAccess.Lock(InfraPath());
        RetainedRepairJournal.RequireNoPending(InfraPath());
        var root=RootPath();var x=PrerequisiteInspection.Inspect(root);
        if(!x.RetainedServiceRecovery||!PrerequisiteInspection.Same(plan.ResolvedWebRoot,x.ResolvedWebRoot)||plan.Web.WebVersion!=x.Web.WebVersion||x.ActualPort!=ApachePort())throw new InvalidOperationException("RECOVERY_PLAN_CHANGED");
        string exe=ApacheExe(),conf=ApacheConf(),server=FindMariaServer()??throw new InvalidOperationException("RECOVERY_EXISTING_ENGINE_MISSING"),ini=Path.Combine(DataPath(),"my.ini");
        foreach(var f in new[]{exe,conf,server,ini})if(!File.Exists(f)||PrerequisiteInspection.IsReparsePath(f))throw new InvalidOperationException("RECOVERY_COMPONENT_PATH");
        var a=RunProcess(exe,"-v","-v",allowFailure:true);
        var m=RunProcess(server,"--version","--version",allowFailure:true);
        if(!PhpReady(Artifact("php").Version)||a.ExitCode!=0||m.ExitCode!=0||
           !Regex.IsMatch(a.Output+"\n"+a.Error,@"\bApache/"+Regex.Escape(Artifact("apache").Version.Split('-')[0])+@"(?=\s|\(|$)")||
           !Regex.IsMatch(m.Output+"\n"+m.Error,@"(?<![\d.])"+Regex.Escape(Artifact("mariadb").Version)+@"-MariaDB\b"))
            throw new InvalidOperationException("RECOVERY_SAME_PROFILE_REQUIRED");
        RetainedServiceRecovery.VerifyMariaConfig(ini,MariaPath(),DataPath());
        MariaBindPolicy.VerifyDefaults(server,ini);
        var config=ApacheLanFiles.Read(conf);
        var policy=LanAccess.Load(InfraPath());
        if(!config.MatchesPolicy(policy)||config.Port!=ApachePort())throw new InvalidOperationException("RECOVERY_LAN_POLICY_MISMATCH");
        ValidateApacheCandidate(exe,config);
        // Hash the stable installation identity, not current SCM status or
        // database bytes which may legitimately change after start intent.
        InstallObservation Stable(InstallObservation value)=>value with{Apache=new("SoknaApache","registered",exe,conf,root,null),Maria=new("SoknaMariaDB","registered",server,ini,root,null)};
        string identity=RetainedRepairIdentity(Stable(x),config);
        void CheckOwner(){
            var now=PrerequisiteInspection.Inspect(root);
            if(!now.RetainedServiceRecovery||!config.MatchesDisk()||RetainedRepairIdentity(Stable(now),config)!=identity)throw new InvalidOperationException("RECOVERY_IDENTITY_CHANGED");
            if(now.Apache.Status=="registered")LanAccess.VerifyServiceOwner(exe,conf);
            if(now.Maria.Status=="registered"&&!PrerequisiteInspection.Same(MariaBindPolicy.VerifyRegisteredOwner(MariaPath(),ini),server))throw new InvalidOperationException("RECOVERY_MARIA_OWNER_CHANGED");
        }
        void Cold(){
            CheckOwner();
            foreach(var name in new[]{"SoknaApache","SoknaMariaDB"})if(ServiceExists(name)&&ServiceStatus(name)!="STOPPED")throw new InvalidOperationException("RECOVERY_SERVICE_NOT_COLD");
            foreach(var name in new[]{"httpd","mariadbd","mysqld"})foreach(var proc in Process.GetProcessesByName(name)){using(proc){if(!proc.HasExited)throw new InvalidOperationException("RECOVERY_ENGINE_PROCESS_PRESENT");}}
            if(IPGlobalProperties.GetIPGlobalProperties().GetActiveTcpListeners().Any(e=>e.Port==ApachePort()||e.Port==3306))throw new InvalidOperationException("RECOVERY_LISTENER_OCCUPIED");
        }
        token.ThrowIfCancellationRequested();
        // Copy can be long; the two existing mutation locks remain held.
        SetProgress(15,"در حال ثبت پشتیبان سرد و کنترل ACL و هش...");
        var journal=RetainedServiceRecovery.Prepare(root,identity,x.ResolvedWebRoot!,Cold);
        CheckOwner();token.ThrowIfCancellationRequested();
        if(!ServiceExists("SoknaMariaDB"))RegisterExistingMariaServiceIfNeeded();
        CheckOwner();
        if(!ServiceExists("SoknaApache")){
            var result=RunProcess(exe,$"-k install -n \"SoknaApache\" -f \"{conf}\"","register retained Apache",allowFailure:true);
            if(result.ExitCode!=0||!ServiceExists("SoknaApache"))throw new InvalidOperationException("RECOVERY_APACHE_REGISTER_FAILED");
        }
        CheckOwner();
        using var dbScm=new ApacheScm("SoknaMariaDB",_=>{});
        using var webScm=new ApacheScm("SoknaApache",_=>{});
        // Restore only the owned LAN rules while the wildcard listener is stopped.
        // Forward resume with a running listener verifies without removing rules.
        void VerifyLan(){if(policy.Enabled)LanAccess.Firewall(exe,ApachePort(),policy,verifyOnly:true);}
        if(policy.Enabled){
            CheckOwner();
            if(webScm.Read().State==ApacheScm.Running){
                try{VerifyLan();}catch{webScm.Stop();webScm.ProveStopped(exe,ApachePort());throw;}
            }else{
                webScm.ProveStopped(exe,ApachePort());
                LanAccess.Firewall(exe,ApachePort(),policy);
                VerifyLan();
            }
        }
        if(journal.Phase=="backup_ready"){
            Cold();RetainedServiceRecovery.VerifyColdData(root,journal);token.ThrowIfCancellationRequested();
            journal=RetainedServiceRecovery.Advance(root,journal,"database_start_intent");
        }
        // Forward-only after first engine start. Never replace database
        // files or downgrade automatically, including after process death.
        dbScm.Start();VerifyMariaLoopback();
        afterDatabaseStartQa?.Invoke();
        VerifyLan();
        webScm.Start();
        try{
            await ValidateHealthAsync(token);
            await RetainedWebHealth.VerifyAsync(webScm,"SoknaApache",exe,ApachePort(),policy.Enabled,x.Web.WebVersion!,token);
            VerifyLan();
        }catch{
            if(policy.Enabled){CheckOwner();webScm.Stop();webScm.ProveStopped(exe,ApachePort());}
            throw;
        }
        CheckOwner();RetainedServiceRecovery.VerifyBackup(root,journal);
        RetainedServiceRecovery.Advance(root,journal,"committed");
        SetProgress(100,"بازیابی سرویس‌ها با حفظ داده و تنظیمات کامل شد.");
        _lastResult="بازیابی هم‌نسخه؛ پشتیبان سرد نگهداری شد. ارتقای موتور انجام نشد.";
        if(showNotice)ShowNotice("بازیابی سرویس‌ها",_lastResult,false);
    }
    internal static int NativeRetainedRecoveryQa(string root,string receipt)
    {
        var temp=Environment.GetEnvironmentVariable("RUNNER_TEMP");
        if(Environment.GetEnvironmentVariable("GITHUB_ACTIONS")!="true"||Environment.GetEnvironmentVariable("RUNNER_ENVIRONMENT")!="github-hosted"||
           string.IsNullOrWhiteSpace(temp)||!PrerequisiteInspection.Same(root,Path.Combine(temp,"c22-retained-app"))||
           !PrerequisiteInspection.Same(receipt,Path.Combine(temp,"c23-recovery-receipt.json")))return 96;
        using var form=new MainForm(visualTest:true);int code=97;
        form.Shown+=async(_,_)=>{
            var checks=new List<string>();string? error=null;string? independentCopy=null;bool lan=false;
            try{
                form._root.Text=root;
                var before=PrerequisiteInspection.Inspect(root);
                if(!before.RetainedServiceRecovery||before.ActualPort is not int port)throw new InvalidOperationException("QA_RECOVERY_ADMISSION:"+before.Reason);
                form._apachePort.Value=port;
                lan=before.LanEnabled==true;
                if(lan&&Environment.GetEnvironmentVariable("SOKNA_RECOVERY_EXPECT_LEASE_CONFLICT")=="1"){
                    try{await form.RecoverRetainedServicesAsync(before,CancellationToken.None,false);throw new InvalidOperationException("QA_LEASE_CONFLICT_NOT_OBSERVED");}
                    catch(InvalidOperationException ex)when(ex.Message==Sokna.Maintenance.Core.MachineMutationLease.ConflictCode){
                        checks.Add("registered_maintenance_lease_refused_before_mutation");code=0;return;
                    }
                }
                try{
                    await form.RecoverRetainedServicesAsync(before,CancellationToken.None,false,()=>throw new InvalidOperationException("QA_INTERRUPTED_AFTER_DATABASE_START"));
                    throw new InvalidOperationException("QA_INTERRUPT_NOT_OBSERVED");
                }catch(InvalidOperationException e)when(e.Message=="QA_INTERRUPTED_AFTER_DATABASE_START"){
                    checks.Add("intent_persisted_before_database_start_and_interruption_observed");
                }
                var pending=PrerequisiteInspection.Inspect(root);
                if(!pending.RetainedServiceRecovery||!RetainedServiceRecovery.PendingOrUnreadable(root)||pending.CanRepair||pending.CanEnableLan||
                   form.ServiceStatus("SoknaMariaDB")!="RUNNING"||form.ServiceStatus("SoknaApache")!="STOPPED")
                    throw new InvalidOperationException("QA_PENDING_STATE_NOT_PRESERVED");
                await form.RecoverRetainedServicesAsync(pending,CancellationToken.None,false);
                checks.Add("actual_forward_resume_without_database_file_rollback");
                var after=PrerequisiteInspection.Inspect(root);
                if(!after.RetainedLinkedRepair||RetainedServiceRecovery.PendingOrUnreadable(root))throw new InvalidOperationException("QA_RECOVERY_NOT_COMMITTED");
                checks.Add("real_recovery_registered_both_services_from_cold_data");
                checks.Add("cold_backup_hash_and_original_owner_group_dacl_manifest_readback");
                checks.Add("actual_cafe_http_owned_listener_and_current_binding");
                independentCopy=RetainedServiceRecovery.RestoreIndependentCopy(root);
                checks.Add("independent_copy_original_owner_group_dacl_and_bytes_verified");
                code=0;
            }catch(Exception e){error=e.GetType().Name+":"+e.Message;}
            finally{File.WriteAllText(receipt,JsonSerializer.Serialize(new{status=code==0?"PASS_RETAINED_SERVICE_RECOVERY":"FAIL",checks,error,scope=lan?"SAME_PROFILE_LAN":"SAME_PROFILE_LOOPBACK_ONLY",production_authorized=false,upgrade="NOT_RUN",independent_copy=independentCopy,independent_engine_restore="RUN_BY_HARNESS",maintenance_registered="NOT_RUN"}));form.Close();}
        };
        Application.Run(form);return code;
    }
}
