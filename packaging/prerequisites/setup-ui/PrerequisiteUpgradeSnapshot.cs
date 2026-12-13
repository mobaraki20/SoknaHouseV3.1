using Microsoft.Win32;
using System.Diagnostics;
using System.Security.AccessControl;
using System.Security.Cryptography;
using System.Text.Json;

namespace Sokna.Prerequisites.Setup;

internal sealed record PrerequisiteSnapshotArea(string Name,string RelativePath,bool IsDirectory,bool Present);
internal sealed record PrerequisiteSnapshotWitness(string Area,string Path,long Size,string Sha256,string Acl,int Attributes,long LastWriteUtcTicks);
internal sealed record PrerequisiteSnapshotService(
    string Name,string ImagePath,string Start,string ObjectName,string Type,string ErrorControl,
    string DisplayName,string Description,string Values,string ParametersValues,string SubKeys,
    string KeyAcl,string ParametersAcl);
internal sealed record PrerequisiteSnapshotWeb(
    string? ResolvedRoot,string? VersionSha256,string? BindingSha256,string? LinkTarget,bool IsReparse);
internal sealed record PrerequisiteSnapshotManifest(
    string Format,int SchemaVersion,string Id,string Root,
    PrerequisiteSnapshotArea[] Areas,PrerequisiteSnapshotWitness[] Items,
    PrerequisiteSnapshotService[] Services,PrerequisiteSnapshotWeb Web,DateTime CreatedAtUtc);

// A cold, byte- and ACL-verifiable snapshot of the mutable prerequisite surface.
// Web payload is deliberately excluded; only its pointer and immutable markers
// are recorded. Robocopy /COPYALL preserves original NTFS descriptors.
internal static class PrerequisiteUpgradeSnapshot
{
    private const string Format="sokna-prerequisite-upgrade-snapshot-v1";
    private const AccessControlSections Sections=AccessControlSections.Access|AccessControlSections.Owner|AccessControlSections.Group;

    private static readonly (string Name,string Relative,bool Directory,bool Required)[] SourceAreas =
    [
        ("php","Infrastructure\\PHP",true,true),
        ("apache","Infrastructure\\Apache",true,true),
        ("mariadb","Infrastructure\\MariaDB",true,true),
        ("data","Data",true,true),
        ("config","config.php",false,true),
        ("install-lock","install.lock",false,true),
        ("infrastructure-state","Infrastructure\\infrastructure-state.json",false,false),
        ("lan-policy","Infrastructure\\lan-access-v1.json",false,false)
    ];

    internal static void EnsureFreeSpace(string root)
    {
        root=Path.GetFullPath(root);
        long bytes=0;
        foreach(var spec in SourceAreas)
        {
            var path=Path.Combine(root,spec.Relative);
            if(spec.Directory&&Directory.Exists(path))bytes=checked(bytes+MeasureTree(path));
            else if(!spec.Directory&&File.Exists(path))bytes=checked(bytes+new FileInfo(path).Length);
        }
        var volume=Path.GetPathRoot(root)??throw new InvalidOperationException("PREREQUISITE_UPGRADE_VOLUME_UNKNOWN");
        var drive=new DriveInfo(volume);
        var margin=Math.Max(1024L*1024*1024,bytes/5);
        if(drive.AvailableFreeSpace<checked(bytes+margin))
            throw new IOException("PREREQUISITE_UPGRADE_BACKUP_SPACE_INSUFFICIENT");
    }

    private static long MeasureTree(string root)
    {
        Physical(root);
        long total=0;
        foreach(var entry in Directory.EnumerateFileSystemEntries(root))
        {
            Physical(entry);
            if(Directory.Exists(entry))total=checked(total+MeasureTree(entry));
            else total=checked(total+new FileInfo(entry).Length);
        }
        return total;
    }

    internal static string Capture(string root,PrerequisiteUpgradeJournal journal,string? webRoot,bool captureServices=true)
    {
        root=Path.GetFullPath(root);
        if(Directory.Exists(journal.BackupPath)||File.Exists(journal.BackupPath))
            throw new InvalidOperationException("PREREQUISITE_UPGRADE_BACKUP_ALREADY_EXISTS");
        Directory.CreateDirectory(Path.GetDirectoryName(journal.BackupPath)!);
        Directory.CreateDirectory(journal.BackupPath);
        Physical(journal.BackupPath);

        var areas=new List<PrerequisiteSnapshotArea>();
        var items=new List<PrerequisiteSnapshotWitness>();
        foreach(var spec in SourceAreas)
        {
            var src=Path.Combine(root,spec.Relative);
            bool present=spec.Directory?Directory.Exists(src):File.Exists(src);
            if(!present&&spec.Required)throw new InvalidOperationException("PREREQUISITE_UPGRADE_BACKUP_SOURCE_MISSING:"+spec.Name);
            areas.Add(new(spec.Name,spec.Relative,spec.Directory,present));
            if(!present)continue;
            Physical(src);
            var dst=Path.Combine(journal.BackupPath,spec.Name);
            if(spec.Directory)
            {
                var before=Tree(spec.Name,src);
                CopyTree(src,dst);
                var after=Tree(spec.Name,src);
                var copied=Tree(spec.Name,dst);
                if(!before.SequenceEqual(after)||!before.SequenceEqual(copied))
                    throw new InvalidOperationException("PREREQUISITE_UPGRADE_COLD_BACKUP_MISMATCH:"+spec.Name);
                items.AddRange(before);
            }
            else
            {
                Directory.CreateDirectory(Path.GetDirectoryName(dst)!);
                CopyFile(src,dst);
                var before=FileWitness(spec.Name,".",src);
                var after=FileWitness(spec.Name,".",src);
                var copied=FileWitness(spec.Name,".",dst);
                if(before!=after||before!=copied)
                    throw new InvalidOperationException("PREREQUISITE_UPGRADE_COLD_BACKUP_MISMATCH:"+spec.Name);
                items.Add(before);
            }
        }

        var services=captureServices
            ?new[]{CaptureService("SoknaApache"),CaptureService("SoknaMariaDB"),CaptureServiceIfExists("SoknaMaintenanceSupervisor")}
                .Where(x=>x is not null).Cast<PrerequisiteSnapshotService>().ToArray()
            :Array.Empty<PrerequisiteSnapshotService>();
        var web=CaptureWeb(root,webRoot);
        var manifest=new PrerequisiteSnapshotManifest(Format,1,journal.Id,root,areas.ToArray(),
            items.OrderBy(x=>x.Area,StringComparer.Ordinal).ThenBy(x=>x.Path,StringComparer.Ordinal).ToArray(),
            services,web,DateTime.UtcNow);
        var bytes=JsonSerializer.SerializeToUtf8Bytes(manifest);
        var path=Path.Combine(journal.BackupPath,"manifest.json");
        using(var stream=new FileStream(path,FileMode.CreateNew,FileAccess.Write,FileShare.None,8192,FileOptions.WriteThrough))
        {stream.Write(bytes);stream.Flush(true);}
        var hash=Hash(bytes);
        VerifyBackup(root,journal,hash);
        return hash;
    }

    internal static PrerequisiteSnapshotManifest ReadManifest(string root,PrerequisiteUpgradeJournal journal)
    {
        VerifyJournalPaths(root,journal);
        var path=Path.Combine(journal.BackupPath,"manifest.json");
        Physical(path);
        if(!File.Exists(path)||new FileInfo(path).Length is <=0 or >32*1024*1024)
            throw new InvalidDataException("PREREQUISITE_UPGRADE_MANIFEST_MISSING_OR_LARGE");
        var bytes=File.ReadAllBytes(path);
        if(journal.BackupManifestSha256 is null||!string.Equals(Hash(bytes),journal.BackupManifestSha256,StringComparison.OrdinalIgnoreCase))
            throw new InvalidDataException("PREREQUISITE_UPGRADE_MANIFEST_HASH_MISMATCH");
        var value=JsonSerializer.Deserialize<PrerequisiteSnapshotManifest>(bytes)
            ??throw new InvalidDataException("PREREQUISITE_UPGRADE_MANIFEST_INVALID");
        if(value.Format!=Format||value.SchemaVersion!=1||value.Id!=journal.Id||
           !PrerequisiteInspection.Same(value.Root,root)||value.CreatedAtUtc==default||
           value.Areas.Length!=SourceAreas.Length||(value.Services.Length!=0&&value.Services.Length!=2&&value.Services.Length!=3))
            throw new InvalidDataException("PREREQUISITE_UPGRADE_MANIFEST_INVALID");
        return value;
    }

    internal static void ApplyExistingAcl(string source,string destination)
    {
        Physical(source);Physical(destination);
        if(!Directory.Exists(source)||!Directory.Exists(destination))
            throw new InvalidOperationException("PREREQUISITE_UPGRADE_ACL_SOURCE_OR_DESTINATION_MISSING");
        CopyAclTree(source,destination);
        var before=Tree("acl-source",source);
        var after=Tree("acl-stage",destination).ToDictionary(x=>x.Path,StringComparer.OrdinalIgnoreCase);
        foreach(var item in before)
            if(!after.TryGetValue(item.Path,out var staged)||!string.Equals(item.Acl,staged.Acl,StringComparison.Ordinal))
                throw new InvalidOperationException("PREREQUISITE_UPGRADE_ACL_READBACK_MISMATCH:"+item.Path);
    }

    private static void CopyAclTree(string source,string destination)
    {
        Physical(source);Physical(destination);
        if(!Directory.Exists(source)||!Directory.Exists(destination))
            throw new InvalidOperationException("PREREQUISITE_UPGRADE_ACL_TREE_MISMATCH");
        foreach(var file in Directory.EnumerateFiles(source))
        {
            var target=Path.Combine(destination,Path.GetFileName(file));
            if(!File.Exists(target))throw new InvalidOperationException("PREREQUISITE_UPGRADE_ACL_FILE_MISSING");
            CopyFileAcl(file,target);
        }
        foreach(var directory in Directory.EnumerateDirectories(source))
        {
            var target=Path.Combine(destination,Path.GetFileName(directory));
            if(!Directory.Exists(target))throw new InvalidOperationException("PREREQUISITE_UPGRADE_ACL_DIRECTORY_MISSING");
            CopyAclTree(directory,target);
        }
        var sourceSecurity=new DirectoryInfo(source).GetAccessControl(Sections);
        new DirectoryInfo(destination).SetAccessControl(sourceSecurity);
    }

    private static void CopyFileAcl(string source,string destination)
    {
        Physical(source);Physical(destination);
        var security=new FileInfo(source).GetAccessControl(Sections);
        new FileInfo(destination).SetAccessControl(security);
    }

    internal static void VerifyBackup(string root,PrerequisiteUpgradeJournal journal,string? expectedHash=null)
    {
        var manifest=ReadManifest(root,journal);
        if(expectedHash is not null&&!string.Equals(expectedHash,journal.BackupManifestSha256,StringComparison.OrdinalIgnoreCase))
            throw new InvalidDataException("PREREQUISITE_UPGRADE_BACKUP_HASH_UNEXPECTED");
        foreach(var area in manifest.Areas)
        {
            var path=Path.Combine(journal.BackupPath,area.Name);
            if(!area.Present)continue;
            if(area.IsDirectory)
            {
                var expected=manifest.Items.Where(x=>x.Area==area.Name).ToArray();
                var actual=Tree(area.Name,path);
                if(!expected.SequenceEqual(actual))
                    throw new InvalidDataException("PREREQUISITE_UPGRADE_BACKUP_AREA_MISMATCH:"+area.Name);
            }
            else
            {
                var expected=manifest.Items.Single(x=>x.Area==area.Name);
                if(expected!=FileWitness(area.Name,".",path))
                    throw new InvalidDataException("PREREQUISITE_UPGRADE_BACKUP_AREA_MISMATCH:"+area.Name);
            }
        }
        if(manifest.Services.Length>0)VerifyServices(manifest.Services);
        VerifyWeb(root,manifest.Web);
    }

    internal static void VerifyColdDataUnchanged(string root,PrerequisiteUpgradeJournal journal)
    {
        var manifest=ReadManifest(root,journal);
        var area=manifest.Areas.Single(x=>x.Name=="data");
        if(!area.Present)throw new InvalidDataException("PREREQUISITE_UPGRADE_DATA_BACKUP_REQUIRED");
        var expected=manifest.Items.Where(x=>x.Area==area.Name).ToArray();
        var actual=Tree(area.Name,Path.Combine(root,area.RelativePath));
        if(!expected.SequenceEqual(actual))
            throw new InvalidOperationException("PREREQUISITE_UPGRADE_MARIADB_DATA_CHANGED_BEFORE_START");
    }

    internal static void VerifyServices(PrerequisiteUpgradeJournal journal)
    {
        var manifest=ReadManifest(journal.Root,journal);
        VerifyServices(manifest.Services);
    }

    internal static void VerifyWebPointer(PrerequisiteUpgradeJournal journal)
    {
        var manifest=ReadManifest(journal.Root,journal);
        VerifyWeb(journal.Root,manifest.Web);
    }

    internal static void Restore(string root,PrerequisiteUpgradeJournal journal)
    {
        root=Path.GetFullPath(root);
        var manifest=ReadManifest(root,journal);
        VerifyBackup(root,journal);
        foreach(var area in manifest.Areas)
        {
            var source=Path.Combine(root,area.RelativePath);
            var backup=Path.Combine(journal.BackupPath,area.Name);
            if(!area.Present)
            {
                if(area.IsDirectory?Directory.Exists(source):File.Exists(source))
                    Quarantine(source,journal.BackupPath,"rollback-current-"+area.Name,area.IsDirectory);
                continue;
            }

            if(area.IsDirectory)
            {
                var expected=manifest.Items.Where(x=>x.Area==area.Name).ToArray();
                if(Directory.Exists(source)&&expected.SequenceEqual(Tree(area.Name,source)))continue;
                var stage=Path.Combine(journal.BackupPath,"restore-stage-"+area.Name);
                if(Directory.Exists(stage))SafeDelete(stage);
                CopyTree(backup,stage);
                if(!expected.SequenceEqual(Tree(area.Name,stage)))
                    throw new InvalidOperationException("PREREQUISITE_UPGRADE_RESTORE_STAGE_MISMATCH:"+area.Name);
                if(Directory.Exists(source))
                {
                    var quarantine=Path.Combine(journal.BackupPath,"rollback-current-"+area.Name);
                    if(Directory.Exists(quarantine))throw new InvalidOperationException("PREREQUISITE_UPGRADE_ROLLBACK_QUARANTINE_EXISTS:"+area.Name);
                    Directory.Move(source,quarantine);
                }
                Directory.Move(stage,source);
                if(!expected.SequenceEqual(Tree(area.Name,source)))
                    throw new InvalidOperationException("PREREQUISITE_UPGRADE_RESTORE_READBACK_MISMATCH:"+area.Name);
            }
            else
            {
                var expected=manifest.Items.Single(x=>x.Area==area.Name);
                if(File.Exists(source)&&expected==FileWitness(area.Name,".",source))continue;
                Directory.CreateDirectory(Path.GetDirectoryName(source)!);
                var stage=source+".sokna-restore-"+journal.Id;
                if(File.Exists(stage))File.Delete(stage);
                CopyFile(backup,stage);
                if(expected!=FileWitness(area.Name,".",stage))
                    throw new InvalidOperationException("PREREQUISITE_UPGRADE_RESTORE_STAGE_MISMATCH:"+area.Name);
                var quarantine=Path.Combine(journal.BackupPath,"rollback-current-"+area.Name);
                if(File.Exists(source))
                {
                    if(File.Exists(quarantine))throw new InvalidOperationException("PREREQUISITE_UPGRADE_ROLLBACK_QUARANTINE_EXISTS:"+area.Name);
                    File.Move(source,quarantine);
                }
                File.Move(stage,source);
                if(expected!=FileWitness(area.Name,".",source))
                    throw new InvalidOperationException("PREREQUISITE_UPGRADE_RESTORE_READBACK_MISMATCH:"+area.Name);
            }
        }
        VerifyLive(root,journal);
    }

    internal static void VerifyLive(string root,PrerequisiteUpgradeJournal journal)
    {
        var manifest=ReadManifest(root,journal);
        foreach(var area in manifest.Areas)
        {
            var path=Path.Combine(root,area.RelativePath);
            bool present=area.IsDirectory?Directory.Exists(path):File.Exists(path);
            if(present!=area.Present)throw new InvalidOperationException("PREREQUISITE_UPGRADE_LIVE_AREA_PRESENCE_MISMATCH:"+area.Name);
            if(!present)continue;
            if(area.IsDirectory)
            {
                var expected=manifest.Items.Where(x=>x.Area==area.Name).ToArray();
                if(!expected.SequenceEqual(Tree(area.Name,path)))
                    throw new InvalidOperationException("PREREQUISITE_UPGRADE_LIVE_AREA_MISMATCH:"+area.Name);
            }
            else if(manifest.Items.Single(x=>x.Area==area.Name)!=FileWitness(area.Name,".",path))
                throw new InvalidOperationException("PREREQUISITE_UPGRADE_LIVE_AREA_MISMATCH:"+area.Name);
        }
        VerifyServices(manifest.Services);
        VerifyWeb(root,manifest.Web);
    }

    internal static int SelfTest()
    {
        var root=Path.Combine(Path.GetTempPath(),"sokna-upgrade-snapshot-"+Guid.NewGuid().ToString("N"));
        var independent=Path.Combine(Path.GetTempPath(),"sokna-upgrade-snapshot-restore-"+Guid.NewGuid().ToString("N"));
        try
        {
            foreach(var path in new[]{"Infrastructure/PHP","Infrastructure/Apache/conf","Infrastructure/MariaDB/bin","Data/MariaDB/mysql"})
                Directory.CreateDirectory(Path.Combine(root,path));
            File.WriteAllText(Path.Combine(root,"Infrastructure/PHP/php.ini"),"php-original");
            File.WriteAllText(Path.Combine(root,"Infrastructure/Apache/conf/httpd.conf"),"apache-original");
            File.WriteAllText(Path.Combine(root,"Infrastructure/MariaDB/bin/mariadbd.exe"),"mariadb-original");
            File.WriteAllText(Path.Combine(root,"Data/MariaDB/mysql/user.frm"),"accounts-and-grants-original");
            File.WriteAllText(Path.Combine(root,"config.php"),"config-original");
            File.WriteAllText(Path.Combine(root,"install.lock"),"install-lock-original");
            File.WriteAllText(Path.Combine(root,"Infrastructure/infrastructure-state.json"),"state-original");
            File.WriteAllText(Path.Combine(root,"Infrastructure/lan-access-v1.json"),"lan-original");
            var identity=Convert.ToHexString(SHA256.HashData("snapshot-fixture"u8));
            var journal=PrerequisiteUpgradeTransaction.Begin(root,identity,"8.2.34","2.4.71","11.4.12","8.5.13","2.4.72","11.4.14",true,true,null,null);
            journal=PrerequisiteUpgradeTransaction.Advance(root,journal,"services_stop_intent");
            journal=PrerequisiteUpgradeTransaction.Advance(root,journal,"services_stopped");
            var hash=Capture(root,journal,null,captureServices:false);
            journal=PrerequisiteUpgradeTransaction.Advance(root,journal,"backup_ready",hash);
            journal=PrerequisiteUpgradeTransaction.Advance(root,journal,"php_swap_intent");
            File.WriteAllText(Path.Combine(root,"Infrastructure/PHP/php.ini"),"mutated");
            File.WriteAllText(Path.Combine(root,"Infrastructure/PHP/new-file.dll"),"new");
            File.WriteAllText(Path.Combine(root,"Infrastructure/Apache/conf/httpd.conf"),"mutated");
            File.WriteAllText(Path.Combine(root,"Infrastructure/MariaDB/bin/mariadbd.exe"),"mutated");
            File.WriteAllText(Path.Combine(root,"Data/MariaDB/mysql/user.frm"),"mutated");
            File.WriteAllText(Path.Combine(root,"config.php"),"mutated");
            File.WriteAllText(Path.Combine(root,"install.lock"),"mutated");
            File.WriteAllText(Path.Combine(root,"Infrastructure/infrastructure-state.json"),"mutated");
            File.WriteAllText(Path.Combine(root,"Infrastructure/lan-access-v1.json"),"mutated");
            journal=PrerequisiteUpgradeTransaction.Advance(root,journal,"php_swapped");
            journal=PrerequisiteUpgradeTransaction.Advance(root,journal,"apache_swap_intent");
            journal=PrerequisiteUpgradeTransaction.Advance(root,journal,"apache_swapped");
            journal=PrerequisiteUpgradeTransaction.Advance(root,journal,"rollback_intent");
            Restore(root,journal);
            journal=PrerequisiteUpgradeTransaction.Advance(root,journal,"rolled_back");
            VerifyLive(root,journal);
            if(File.ReadAllText(Path.Combine(root,"Infrastructure/PHP/php.ini"))!="php-original"||
               File.Exists(Path.Combine(root,"Infrastructure/PHP/new-file.dll"))||
               File.ReadAllText(Path.Combine(root,"Data/MariaDB/mysql/user.frm"))!="accounts-and-grants-original"||
               File.ReadAllText(Path.Combine(root,"config.php"))!="config-original"||
               File.ReadAllText(Path.Combine(root,"install.lock"))!="install-lock-original")
                return 91;

            // Restore the same cold image into a separate destination root.
            var sourceManifest=ReadManifest(root,journal);
            var independentJournal=PrerequisiteUpgradeTransaction.Begin(independent,identity,
                "8.2.34","2.4.71","11.4.12","8.5.13","2.4.72","11.4.14",true,true,null,null);
            Directory.CreateDirectory(independentJournal.BackupPath);
            foreach(var area in sourceManifest.Areas.Where(x=>x.Present))
            {
                var source=Path.Combine(journal.BackupPath,area.Name);
                var destination=Path.Combine(independentJournal.BackupPath,area.Name);
                if(area.IsDirectory)CopyTree(source,destination);
                else CopyFile(source,destination);
            }
            var independentManifest=sourceManifest with
            {
                Id=independentJournal.Id,
                Root=independent,
                Services=Array.Empty<PrerequisiteSnapshotService>(),
                CreatedAtUtc=DateTime.UtcNow
            };
            var independentBytes=JsonSerializer.SerializeToUtf8Bytes(independentManifest);
            var independentManifestPath=Path.Combine(independentJournal.BackupPath,"manifest.json");
            using(var output=new FileStream(independentManifestPath,FileMode.CreateNew,FileAccess.Write,FileShare.None,8192,FileOptions.WriteThrough))
            {output.Write(independentBytes);output.Flush(true);}
            independentJournal=PrerequisiteUpgradeTransaction.Advance(independent,independentJournal,"services_stop_intent");
            independentJournal=PrerequisiteUpgradeTransaction.Advance(independent,independentJournal,"services_stopped");
            independentJournal=PrerequisiteUpgradeTransaction.Advance(independent,independentJournal,"backup_ready",Hash(independentBytes));
            VerifyBackup(independent,independentJournal);
            Restore(independent,independentJournal);
            VerifyLive(independent,independentJournal);
            if(File.ReadAllText(Path.Combine(independent,"Data/MariaDB/mysql/user.frm"))!="accounts-and-grants-original"||
               File.ReadAllText(Path.Combine(independent,"Infrastructure/Apache/conf/httpd.conf"))!="apache-original"||
               File.ReadAllText(Path.Combine(independent,"config.php"))!="config-original")
                return 93;
            return 0;
        }
        catch(Exception ex)
        {
            try{File.WriteAllText(Path.Combine(Path.GetTempPath(),"sokna-upgrade-snapshot-selftest-error.txt"),ex.ToString());}catch{}
            return 92;
        }
        finally{try{if(Directory.Exists(root))Directory.Delete(root,true);}catch{}try{if(Directory.Exists(independent))Directory.Delete(independent,true);}catch{}}
    }

    private static PrerequisiteSnapshotWitness[] Tree(string area,string root)
    {
        Physical(root);
        var rows=new List<PrerequisiteSnapshotWitness>();
        void Visit(DirectoryInfo dir)
        {
            Physical(dir.FullName);
            rows.Add(DirectoryWitness(area,Path.GetRelativePath(root,dir.FullName),dir));
            foreach(var entry in dir.EnumerateFileSystemInfos().OrderBy(x=>x.Name,StringComparer.Ordinal))
            {
                Physical(entry.FullName);
                if(entry is DirectoryInfo child)Visit(child);
                else
                {
                    var file=(FileInfo)entry;
                    if(file.Extension.Equals(".isl",StringComparison.OrdinalIgnoreCase))
                        throw new InvalidDataException("PREREQUISITE_UPGRADE_EXTERNAL_TABLESPACE_UNSUPPORTED");
                    rows.Add(FileWitness(area,Path.GetRelativePath(root,file.FullName),file.FullName));
                }
            }
        }
        Visit(new DirectoryInfo(root));
        return rows.OrderBy(x=>x.Path,StringComparer.Ordinal).ToArray();
    }

    private static PrerequisiteSnapshotWitness DirectoryWitness(string area,string relative,DirectoryInfo dir)
    {
        var acl=dir.GetAccessControl(Sections).GetSecurityDescriptorSddlForm(Sections);
        return new(area,relative,-1,"",acl,(int)dir.Attributes,dir.LastWriteTimeUtc.Ticks);
    }

    private static PrerequisiteSnapshotWitness FileWitness(string area,string relative,string path)
    {
        Physical(path);
        var file=new FileInfo(path);
        using var stream=file.OpenRead();
        var hash=Convert.ToHexString(SHA256.HashData(stream));
        var acl=file.GetAccessControl(Sections).GetSecurityDescriptorSddlForm(Sections);
        return new(area,relative,file.Length,hash,acl,(int)file.Attributes,file.LastWriteTimeUtc.Ticks);
    }

    private static void CopyTree(string source,string destination)
    {
        Physical(source);
        if(Directory.Exists(destination)||File.Exists(destination))
            throw new InvalidOperationException("PREREQUISITE_UPGRADE_COPY_DEST_EXISTS");
        Directory.CreateDirectory(Path.GetDirectoryName(destination)!);
        RunRobocopy(source,destination,null);
    }

    private static void CopyFile(string source,string destination)
    {
        Physical(source);
        if(File.Exists(destination)||Directory.Exists(destination))
            throw new InvalidOperationException("PREREQUISITE_UPGRADE_COPY_DEST_EXISTS");
        Directory.CreateDirectory(Path.GetDirectoryName(destination)!);
        RunRobocopy(Path.GetDirectoryName(source)!,Path.GetDirectoryName(destination)!,Path.GetFileName(source));
        if(!File.Exists(destination))throw new IOException("PREREQUISITE_UPGRADE_COPY_FILE_MISSING");
    }

    private static void RunRobocopy(string source,string destination,string? file)
    {
        var exe=Path.Combine(Environment.SystemDirectory,"robocopy.exe");
        var psi=new ProcessStartInfo(exe){UseShellExecute=false,CreateNoWindow=true,RedirectStandardOutput=true,RedirectStandardError=true};
        psi.ArgumentList.Add(source);psi.ArgumentList.Add(destination);
        if(file is not null)psi.ArgumentList.Add(file);
        else psi.ArgumentList.Add("/E");
        var directoryCopy="/DCOPY:DAT";
        foreach(var a in new[]{"/COPY:DAT",directoryCopy,"/XJ","/B","/R:0","/W:0","/NFL","/NDL","/NJH","/NJS","/NP"})psi.ArgumentList.Add(a);
        using var p=Process.Start(psi)??throw new InvalidOperationException("PREREQUISITE_UPGRADE_ROBOCOPY_START_FAILED");
        var so=p.StandardOutput.ReadToEndAsync();var se=p.StandardError.ReadToEndAsync();
        if(!p.WaitForExit(1200000)){p.Kill(true);throw new TimeoutException("PREREQUISITE_UPGRADE_ROBOCOPY_TIMEOUT");}
        Task.WaitAll(so,se);
        if(p.ExitCode>=8)throw new InvalidOperationException("PREREQUISITE_UPGRADE_ROBOCOPY_FAILED_"+p.ExitCode+":"+so.Result+se.Result);
    }

    private static PrerequisiteSnapshotService? CaptureServiceIfExists(string name)
    {
        using var key=Registry.LocalMachine.OpenSubKey(@"SYSTEM\CurrentControlSet\Services\"+name);
        return key is null?null:CaptureService(name);
    }

    private static PrerequisiteSnapshotService CaptureService(string name)
    {
        using var key=Registry.LocalMachine.OpenSubKey(@"SYSTEM\CurrentControlSet\Services\"+name)
            ??throw new InvalidOperationException("PREREQUISITE_UPGRADE_SERVICE_CONFIG_MISSING:"+name);
        using var parameters=key.OpenSubKey("Parameters");
        string Value(RegistryKey k,string field)
        {
            if(!k.GetValueNames().Contains(field,StringComparer.OrdinalIgnoreCase))return "<absent>";
            var value=k.GetValue(field,null,RegistryValueOptions.DoNotExpandEnvironmentNames);
            return value switch
            {
                null=>"<null>",
                byte[] bytes=>"base64:"+Convert.ToBase64String(bytes),
                string[] array=>"multi:"+string.Join("\u001f",array),
                _=>value.ToString()??""
            };
        }
        string Values(RegistryKey k)=>string.Join("\n",k.GetValueNames().OrderBy(x=>x,StringComparer.OrdinalIgnoreCase)
            .Select(n=>n+"|"+k.GetValueKind(n)+"|"+Value(k,n)));
        string Sddl(RegistryKey k)=>k.GetAccessControl(AccessControlSections.Access|AccessControlSections.Owner|AccessControlSections.Group)
            .GetSecurityDescriptorSddlForm(AccessControlSections.Access|AccessControlSections.Owner|AccessControlSections.Group);
        return new(name,Value(key,"ImagePath"),Value(key,"Start"),Value(key,"ObjectName"),Value(key,"Type"),
            Value(key,"ErrorControl"),Value(key,"DisplayName"),Value(key,"Description"),Values(key),
            parameters is null?"<absent>":Values(parameters),
            string.Join("\n",key.GetSubKeyNames().OrderBy(x=>x,StringComparer.OrdinalIgnoreCase)),
            Sddl(key),parameters is null?"<absent>":Sddl(parameters));
    }

    private static void VerifyServices(PrerequisiteSnapshotService[] expected)
    {
        foreach(var row in expected)
            if(row!=CaptureService(row.Name))
                throw new InvalidOperationException("PREREQUISITE_UPGRADE_SERVICE_CONFIG_CHANGED:"+row.Name);
    }

    private static PrerequisiteSnapshotWeb CaptureWeb(string root,string? webRoot)
    {
        var link=Path.Combine(root,"Web");
        bool reparse=false;string? target=null;
        try
        {
            reparse=(File.GetAttributes(link)&FileAttributes.ReparsePoint)!=0;
            target=new DirectoryInfo(link).LinkTarget;
        }
        catch(FileNotFoundException){}
        catch(DirectoryNotFoundException){}
        string? version=null,binding=null;
        if(!string.IsNullOrWhiteSpace(webRoot))
        {
            var versionPath=Path.Combine(webRoot,"VERSION.txt");
            var bindingPath=Path.Combine(webRoot,".sokna-installation.json");
            if(File.Exists(versionPath))version=FileHash(versionPath);
            if(File.Exists(bindingPath))binding=FileHash(bindingPath);
        }
        return new(webRoot,version,binding,target,reparse);
    }

    private static void VerifyWeb(string root,PrerequisiteSnapshotWeb expected)
    {
        var actual=CaptureWeb(root,expected.ResolvedRoot);
        if(actual!=expected)throw new InvalidOperationException("PREREQUISITE_UPGRADE_WEB_POINTER_CHANGED");
        if(expected.ResolvedRoot is null)return;
        var observed=PrerequisiteInspection.Inspect(root);
        if(!PrerequisiteInspection.Same(observed.ResolvedWebRoot,expected.ResolvedRoot))
            throw new InvalidOperationException("PREREQUISITE_UPGRADE_WEB_RESOLUTION_CHANGED");
    }

    private static string FileHash(string path)
    {
        Physical(path);using var stream=File.OpenRead(path);return Convert.ToHexString(SHA256.HashData(stream));
    }
    private static string Hash(byte[] bytes)=>Convert.ToHexString(SHA256.HashData(bytes));
    private static void Physical(string path)
    {
        if(PrerequisiteInspection.IsReparsePath(path))
            throw new InvalidOperationException("PREREQUISITE_UPGRADE_REPARSE_PATH_REFUSED");
    }
    private static void VerifyJournalPaths(string root,PrerequisiteUpgradeJournal journal)
    {
        if(!PrerequisiteInspection.Same(root,journal.Root)||
           !PrerequisiteInspection.Same(journal.BackupPath,Path.Combine(root,"Backups","PrerequisiteUpgrade",journal.Id)))
            throw new InvalidDataException("PREREQUISITE_UPGRADE_BACKUP_PATH_INVALID");
    }
    private static void Quarantine(string source,string backupRoot,string name,bool directory)
    {
        var dest=Path.Combine(backupRoot,name);
        if(directory)
        {
            if(Directory.Exists(dest))throw new InvalidOperationException("PREREQUISITE_UPGRADE_ROLLBACK_QUARANTINE_EXISTS");
            Directory.Move(source,dest);
        }
        else
        {
            if(File.Exists(dest))throw new InvalidOperationException("PREREQUISITE_UPGRADE_ROLLBACK_QUARANTINE_EXISTS");
            File.Move(source,dest);
        }
    }
    private static void SafeDelete(string path)
    {
        Physical(path);
        if(Directory.Exists(path))
        {
            foreach(var entry in Directory.EnumerateFileSystemEntries(path))
                if((File.GetAttributes(entry)&FileAttributes.ReparsePoint)!=0)
                    throw new InvalidOperationException("PREREQUISITE_UPGRADE_DELETE_REPARSE_REFUSED");
            Directory.Delete(path,true);
        }
        else if(File.Exists(path))File.Delete(path);
    }
}
