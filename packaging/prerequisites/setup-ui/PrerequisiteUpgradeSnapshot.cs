using Microsoft.Win32;
using System.Diagnostics;
using System.Security.AccessControl;
using System.Security.Cryptography;
using System.Security.Principal;
using System.Text.Json;

namespace Sokna.Prerequisites.Setup;

internal sealed record PrerequisiteSnapshotArea(string Name,string RelativePath,bool IsDirectory,bool Present);
internal sealed record PrerequisiteSnapshotWitness(string Area,string Path,long Size,string Sha256,string Acl,string Owner,string Group,string Dacl,int Attributes,long LastWriteUtcTicks);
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
// are recorded. Robocopy copies bytes/attributes/timestamps; the existing
// restore-privilege path then copies and verifies NTFS owner, group and DACL.
internal static class PrerequisiteUpgradeSnapshot
{
    private const string Format="sokna-prerequisite-upgrade-snapshot-v1";
    private const AccessControlSections Sections=AccessControlSections.Access|AccessControlSections.Owner|AccessControlSections.Group;

    private static readonly (string Name,string Relative,bool Directory,bool Required)[] SourceAreas =
    [
        ("php","Infrastructure\\PHP",true,true),
        ("apache","Infrastructure\\Apache",true,true),
        ("mariadb","Infrastructure\\MariaDB",true,true),
        ("data","Data\\MariaDB",true,true),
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
                var sourceMismatch=FirstWitnessMismatch(spec.Name,before,after,ignoreDirectoryLastWrite:true);
                if(sourceMismatch is not null)
                    throw new InvalidOperationException("PREREQUISITE_UPGRADE_COLD_SOURCE_CHANGED:"+spec.Name+"; "+sourceMismatch);
                SyncDirectoryMetadata(src,dst);
                copied=Tree(spec.Name,dst);
                var copyMismatch=FirstWitnessMismatch(spec.Name,after,copied);
                if(copyMismatch is not null)
                    throw new InvalidOperationException("PREREQUISITE_UPGRADE_COLD_BACKUP_MISMATCH:"+spec.Name+"; "+copyMismatch);
                items.AddRange(after);
            }
            else
            {
                Directory.CreateDirectory(Path.GetDirectoryName(dst)!);
                var before=FileWitness(spec.Name,".",src);
                CopyFile(src,dst);
                var after=FileWitness(spec.Name,".",src);
                var copied=FileWitness(spec.Name,".",dst);
                var sourceMismatch=FirstWitnessMismatch(spec.Name,new[]{before},new[]{after});
                if(sourceMismatch is not null)
                    throw new InvalidOperationException("PREREQUISITE_UPGRADE_COLD_SOURCE_CHANGED:"+spec.Name+"; "+sourceMismatch);
                var copyMismatch=FirstWitnessMismatch(spec.Name,new[]{before},new[]{copied});
                if(copyMismatch is not null)
                    throw new InvalidOperationException("PREREQUISITE_UPGRADE_COLD_BACKUP_MISMATCH:"+spec.Name+"; "+copyMismatch);
                items.Add(before);
            }
        }

        var services=captureServices
            ?new[]{CaptureService("SoknaApache"),CaptureService("SoknaMariaDB"),CaptureServiceIfExists("SoknaMaintenanceSupervisor")}
                .Where(x=>x is not null).Cast<PrerequisiteSnapshotService>().ToArray()
            :Array.Empty<PrerequisiteSnapshotService>();
        var web=CaptureWeb(root,webRoot);
        var manifest=new PrerequisiteSnapshotManifest(Format,2,journal.Id,root,areas.ToArray(),
            items.OrderBy(x=>x.Area,StringComparer.Ordinal).ThenBy(x=>x.Path,StringComparer.Ordinal).ToArray(),
            services,web,DateTime.UtcNow);
        var bytes=JsonSerializer.SerializeToUtf8Bytes(manifest);
        var path=Path.Combine(journal.BackupPath,"manifest.json");
        using(var stream=new FileStream(path,FileMode.CreateNew,FileAccess.Write,FileShare.None,8192,FileOptions.WriteThrough))
        {stream.Write(bytes);stream.Flush(true);}
        var hash=Hash(bytes);
        VerifyCapturedBackup(root,journal,manifest,hash);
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
        if(value.Format!=Format||value.SchemaVersion is not (1 or 2)||value.Id!=journal.Id||
           !PrerequisiteInspection.Same(value.Root,root)||value.CreatedAtUtc==default||
           value.Areas.Length!=SourceAreas.Length||(value.Services.Length!=0&&value.Services.Length!=2&&value.Services.Length!=3))
            throw new InvalidDataException("PREREQUISITE_UPGRADE_MANIFEST_INVALID");
        // v1 held the whole Data tree. It remains readable, but live
        // restore and verification are restricted to the owned MariaDB subtree.
        if(!value.Areas.Select(a=> (a.Name,a.RelativePath,a.IsDirectory)).SequenceEqual(
            SourceAreas.Select(s=>(s.Name,value.SchemaVersion==1&&s.Name=="data"?"Data":s.Relative,s.Directory))) ||
           value.Areas.Any(a=>SourceAreas.Single(s=>s.Name==a.Name).Required&&!a.Present))
            throw new InvalidDataException("PREREQUISITE_UPGRADE_MANIFEST_SCOPE_INVALID");
        return value;
    }

    private static (string Relative,string Backup,PrerequisiteSnapshotWitness[] Items) LiveScope(
        PrerequisiteSnapshotManifest manifest,PrerequisiteSnapshotArea area)
    {
        var rows=manifest.Items.Where(x=>x.Area==area.Name).ToArray();
        if(manifest.SchemaVersion!=1||area.Name!="data")return (area.RelativePath,area.Name,rows);
        var scoped=rows.Where(x=>x.Path=="MariaDB"||x.Path.StartsWith("MariaDB\\",StringComparison.Ordinal))
            .Select(x=>x with {Path=x.Path=="MariaDB"?".":x.Path.Substring("MariaDB\\".Length)})
            .OrderBy(x=>x.Path,StringComparer.Ordinal).ToArray();
        if(scoped.Count(x=>x.Path=="."&&x.Size<0)!=1)
            throw new InvalidDataException("PREREQUISITE_UPGRADE_LEGACY_MARIADB_SCOPE_MISSING");
        return ("Data\\MariaDB",Path.Combine(area.Name,"MariaDB"),scoped);
    }

    internal static void ApplyExistingAcl(string source,string destination)
    {
        Physical(source);Physical(destination);
        if(!Directory.Exists(source)||!Directory.Exists(destination))
            throw new InvalidOperationException("PREREQUISITE_UPGRADE_ACL_SOURCE_OR_DESTINATION_MISSING");
        CopyAclTree(source,destination);
        var before=Tree("acl-source",source,includeContent:false);
        var after=Tree("acl-stage",destination,includeContent:false).ToDictionary(x=>x.Path,StringComparer.OrdinalIgnoreCase);
        foreach(var item in before)
            if(!after.TryGetValue(item.Path,out var staged)||item.Acl!=staged.Acl||item.Owner!=staged.Owner||
               item.Group!=staged.Group||item.Dacl!=staged.Dacl)
                throw new InvalidOperationException("PREREQUISITE_UPGRADE_ACL_READBACK_MISMATCH:"+item.Path);
    }

    private static void VerifyCapturedBackup(string root,PrerequisiteUpgradeJournal journal,
        PrerequisiteSnapshotManifest expected,string expectedHash)
    {
        VerifyJournalPaths(root,journal);
        var path=Path.Combine(journal.BackupPath,"manifest.json");
        Physical(path);
        var bytes=File.ReadAllBytes(path);
        if(!string.Equals(Hash(bytes),expectedHash,StringComparison.OrdinalIgnoreCase))
            throw new InvalidDataException("PREREQUISITE_UPGRADE_CAPTURED_MANIFEST_READBACK_HASH_MISMATCH");
        var persisted=JsonSerializer.Deserialize<PrerequisiteSnapshotManifest>(bytes)
            ??throw new InvalidDataException("PREREQUISITE_UPGRADE_CAPTURED_MANIFEST_INVALID");
        if(persisted.Format!=Format||persisted.SchemaVersion!=expected.SchemaVersion||persisted.Id!=journal.Id||
           !PrerequisiteInspection.Same(persisted.Root,root)||persisted.CreatedAtUtc!=expected.CreatedAtUtc||
           !persisted.Areas.SequenceEqual(expected.Areas)||!persisted.Items.SequenceEqual(expected.Items)||
           !persisted.Services.SequenceEqual(expected.Services)||persisted.Web!=expected.Web)
            throw new InvalidDataException("PREREQUISITE_UPGRADE_CAPTURED_MANIFEST_CONTENT_MISMATCH");
        VerifyManifestContents(root,journal,persisted);
    }

    internal static void VerifyBackup(string root,PrerequisiteUpgradeJournal journal,string? expectedHash=null)
    {
        var manifest=ReadManifest(root,journal);
        if(expectedHash is not null&&!string.Equals(expectedHash,journal.BackupManifestSha256,StringComparison.OrdinalIgnoreCase))
            throw new InvalidDataException("PREREQUISITE_UPGRADE_BACKUP_HASH_UNEXPECTED");
        VerifyManifestContents(root,journal,manifest);
    }

    private static void VerifyManifestContents(string root,PrerequisiteUpgradeJournal journal,PrerequisiteSnapshotManifest manifest)
    {
        foreach(var area in manifest.Areas)
        {
            var path=Path.Combine(journal.BackupPath,area.Name);
            if(!area.Present)continue;
            if(area.IsDirectory)
            {
                var expected=manifest.Items.Where(x=>x.Area==area.Name).ToArray();
                var actual=Tree(area.Name,path);
                var mismatch=FirstWitnessMismatch(area.Name,expected,actual);
                if(mismatch is not null)
                    throw new InvalidDataException("PREREQUISITE_UPGRADE_BACKUP_AREA_MISMATCH:"+area.Name+"; "+mismatch);
            }
            else
            {
                var expected=manifest.Items.Single(x=>x.Area==area.Name);
                var actual=FileWitness(area.Name,".",path);
                var mismatch=FirstWitnessMismatch(area.Name,new[]{expected},new[]{actual});
                if(mismatch is not null)
                    throw new InvalidDataException("PREREQUISITE_UPGRADE_BACKUP_AREA_MISMATCH:"+area.Name+"; "+mismatch);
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
        var scope=LiveScope(manifest,area);
        var expected=scope.Items;
        var actual=Tree(area.Name,Path.Combine(root,scope.Relative));
        if(!expected.SequenceEqual(actual))
            throw new InvalidOperationException("PREREQUISITE_UPGRADE_MARIADB_DATA_CHANGED_BEFORE_START");
    }

    internal static void VerifyServices(PrerequisiteUpgradeJournal journal)
    {
        var manifest=ReadManifest(journal.Root,journal);
        VerifyServices(manifest.Services);
    }

    private static (string Values,string? Description) SeparateDescription(PrerequisiteSnapshotService service)
    {
        // Preserve the full captured registry serialization. Remove exactly
        // the one REG_SZ Description row, not arbitrary fields or subkeys.
        var text="\n"+service.Values+"\n";
        var entry="\nDescription|String|"+service.Description+"\n";
        int pos=text.IndexOf(entry,StringComparison.Ordinal);
        if(pos<0)
        {
            if(service.Description!="<absent>"||text.Contains("\nDescription|",StringComparison.OrdinalIgnoreCase))
                throw new InvalidOperationException("PREREQUISITE_UPGRADE_DESCRIPTION_TYPE_UNSUPPORTED");
            return (service.Values,null);
        }
        if(text.IndexOf(entry,pos+1,StringComparison.Ordinal)>=0)
            throw new InvalidOperationException("PREREQUISITE_UPGRADE_DESCRIPTION_AMBIGUOUS");
        var remainder=text.Remove(pos+1,entry.Length-1);
        if(remainder.Contains("\nDescription|",StringComparison.OrdinalIgnoreCase))
            throw new InvalidOperationException("PREREQUISITE_UPGRADE_DESCRIPTION_AMBIGUOUS");
        return (remainder[1..^1],service.Description);
    }

    internal static void RestoreApacheDescriptionAfterVerifiedStart(PrerequisiteUpgradeJournal journal)
    {
        var manifest=ReadManifest(journal.Root,journal);
        // Every other service and every other field must match the verified
        // cold manifest before the single description-only SCM operation.
        var expected=manifest.Services.Single(s=>s.Name=="SoknaApache");
        VerifyServices(manifest.Services.Where(s=>s.Name!="SoknaApache").ToArray());
        var current=CaptureService(expected.Name);
        if(current==expected)return;
        var original=SeparateDescription(expected);
        var observed=SeparateDescription(current);
        if((current with { Description=expected.Description,Values=observed.Values })!=
           (expected with { Values=original.Values }))
            throw new InvalidOperationException("PREREQUISITE_UPGRADE_APACHE_NON_DESCRIPTION_DRIFT");
        // Re-read to avoid overwriting a different SCM contract discovered
        // between verification and the description operation.
        if(CaptureService(expected.Name)!=current)
            throw new InvalidOperationException("PREREQUISITE_UPGRADE_APACHE_DESCRIPTION_CONCURRENT_CHANGE");
        ApacheScm.RestoreProductDescription(original.Description);
        // Retain full equality, including Description, value type and ACL.
        VerifyServices(manifest.Services);
    }

    internal static void VerifyWebPointer(PrerequisiteUpgradeJournal journal)
    {
        var manifest=ReadManifest(journal.Root,journal);
        VerifyWeb(journal.Root,manifest.Web);
    }

    internal static int ExportDatabaseForNativeQa(string sourceRoot,string destinationRoot)
    {
        if(Environment.GetEnvironmentVariable("GITHUB_ACTIONS")!="true"||
           Environment.GetEnvironmentVariable("RUNNER_ENVIRONMENT")!="github-hosted")return 96;
        string? report=null;
        try
        {
            var temp=Path.TrimEndingDirectorySeparator(Path.GetFullPath(Environment.GetEnvironmentVariable("RUNNER_TEMP")??""));
            var root=Path.TrimEndingDirectorySeparator(Path.GetFullPath(sourceRoot));
            var destination=Path.TrimEndingDirectorySeparator(Path.GetFullPath(destinationRoot));
            if(!root.StartsWith(temp+"\\",StringComparison.OrdinalIgnoreCase)||
               !destination.StartsWith(temp+"\\",StringComparison.OrdinalIgnoreCase)||
               destination.StartsWith(root+"\\",StringComparison.OrdinalIgnoreCase)||
               root.StartsWith(destination+"\\",StringComparison.OrdinalIgnoreCase)||
               PrerequisiteInspection.Same(root,destination)||Directory.Exists(destination)||File.Exists(destination)||
               PrerequisiteInspection.IsReparsePath(destination))return 96;
            var journal=PrerequisiteUpgradeTransaction.Read(root)
                ??throw new InvalidDataException("C31_NATIVE_RESTORE_JOURNAL_MISSING");
            if(journal.Phase!="apache_swapped"||journal.DatabaseForwardIntent||journal.BackupManifestSha256 is null)
                throw new InvalidDataException("C31_NATIVE_RESTORE_SOURCE_NOT_COLD_PRE_BOUNDARY");
            var manifest=ReadManifest(root,journal);
            VerifyBackup(root,journal);
            Directory.CreateDirectory(destination);
            report=Path.Combine(destination,"copy-receipt.json");
            foreach(var name in new[]{"mariadb","data"})
            {
                var area=manifest.Areas.Single(x=>x.Name==name&&x.Present&&x.IsDirectory);
                var scope=LiveScope(manifest,area);
                var target=Path.Combine(destination,scope.Relative);
                CopyTree(Path.Combine(journal.BackupPath,scope.Backup),target);
                var expected=scope.Items;
                var actual=Tree(name,target);
                var mismatch=FirstWitnessMismatch(name,expected,actual);
                if(mismatch is not null)throw new InvalidDataException("C31_NATIVE_RESTORE_COPY_MISMATCH:"+mismatch);
            }
            File.WriteAllBytes(report,JsonSerializer.SerializeToUtf8Bytes(new{
                status="PASS_EXACT_INDEPENDENT_DATABASE_BINARY_DATA_ACL_COPY",
                source_journal_id=journal.Id,backup_manifest_sha256=journal.BackupManifestSha256,
                original_mariadb=journal.MariaOriginal,source_commit=Environment.GetEnvironmentVariable("GITHUB_SHA"),
                real_database_started=false,production_authorized=false
            }));
            return 0;
        }
        catch(Exception ex)
        {
            try{File.WriteAllText(report is null?Path.Combine(Environment.GetEnvironmentVariable("RUNNER_TEMP")!,"c31-restore-copy.error"):report+".error",ex.ToString());}catch{}
            return 97;
        }
    }

    internal static void Restore(string root,PrerequisiteUpgradeJournal journal)
    {
        root=Path.GetFullPath(root);
        var manifest=ReadManifest(root,journal);
        VerifyBackup(root,journal);
        foreach(var area in manifest.Areas)
        {
            var scope=LiveScope(manifest,area);
            var source=Path.Combine(root,scope.Relative);
            var backup=Path.Combine(journal.BackupPath,scope.Backup);
            if(!area.Present)
            {
                if(area.IsDirectory?Directory.Exists(source):File.Exists(source))
                    Quarantine(source,journal.BackupPath,"rollback-current-"+area.Name,area.IsDirectory);
                continue;
            }

            if(area.IsDirectory)
            {
                var expected=scope.Items;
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
                Directory.CreateDirectory(Path.GetDirectoryName(source)!);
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
            var scope=LiveScope(manifest,area);
            var path=Path.Combine(root,scope.Relative);
            bool present=area.IsDirectory?Directory.Exists(path):File.Exists(path);
            if(present!=area.Present)throw new InvalidOperationException("PREREQUISITE_UPGRADE_LIVE_AREA_PRESENCE_MISMATCH:"+area.Name);
            if(!present)continue;
            if(area.IsDirectory)
            {
                var expected=scope.Items;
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
            var aclSource=Path.Combine(root,"acl-live-source");var aclStage=Path.Combine(root,"acl-live-stage");
            Directory.CreateDirectory(aclSource);Directory.CreateDirectory(aclStage);
            var activeLog=Path.Combine(aclSource,"access_log");
            File.WriteAllText(activeLog,"qa-active-log");File.Copy(activeLog,Path.Combine(aclStage,"access_log"));
            using(var writer=new FileStream(activeLog,FileMode.Open,FileAccess.Write,FileShare.ReadWrite))
            {
                bool blocked=false;
                try{using var probe=File.OpenRead(activeLog);}catch(IOException){blocked=true;}
                if(!blocked)return 119;
                ApplyExistingAcl(aclSource,aclStage);
            }
            if(File.ReadAllText(Path.Combine(aclStage,"access_log"))!="qa-active-log")return 120;
            Directory.Delete(aclSource,true);Directory.Delete(aclStage,true);
            File.WriteAllText(Path.Combine(root,"Infrastructure/infrastructure-state.json"),"state-original");
            File.WriteAllText(Path.Combine(root,"Infrastructure/lan-access-v1.json"),"lan-original");
            var fixtureUser=WindowsIdentity.GetCurrent().User??throw new InvalidOperationException("SNAPSHOT_FIXTURE_USER_SID_MISSING");
            var protectedDirectory=new DirectoryInfo(Path.Combine(root,"Infrastructure/Apache/conf"));
            var directorySecurity=protectedDirectory.GetAccessControl(Sections);
            directorySecurity.SetAccessRuleProtection(true,false);
            directorySecurity.SetAccessRule(new FileSystemAccessRule(fixtureUser,FileSystemRights.FullControl,
                InheritanceFlags.ContainerInherit|InheritanceFlags.ObjectInherit,PropagationFlags.None,AccessControlType.Allow));
            protectedDirectory.SetAccessControl(directorySecurity);
            var protectedFile=new FileInfo(Path.Combine(root,"Infrastructure/PHP/php.ini"));
            var fileSecurity=protectedFile.GetAccessControl(Sections);
            fileSecurity.SetAccessRuleProtection(true,false);
            fileSecurity.SetAccessRule(new FileSystemAccessRule(fixtureUser,FileSystemRights.FullControl,AccessControlType.Allow));
            protectedFile.SetAccessControl(fileSecurity);
            var identity=Convert.ToHexString(SHA256.HashData("snapshot-fixture"u8));
            var journal=PrerequisiteUpgradeTransaction.Begin(root,identity,"8.2.34","2.4.71","11.4.12","8.5.13","2.4.72","11.4.14",true,true,null,null);
            journal=PrerequisiteUpgradeTransaction.Advance(root,journal,"services_stop_intent");
            journal=PrerequisiteUpgradeTransaction.Advance(root,journal,"services_stopped");
            var queue=Path.Combine(root,"Data/print-worker/queue.db");
            Directory.CreateDirectory(Path.GetDirectoryName(queue)!);
            File.WriteAllText(queue,"original-queue");
            using var queueWriter=new FileStream(queue,FileMode.Open,FileAccess.ReadWrite,FileShare.None);
            bool queueLocked=false;
            try{using var probe=File.OpenRead(queue);}catch(IOException){queueLocked=true;}
            if(!queueLocked)return 121;
            EnsureFreeSpace(root);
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
            var changedQueue="new-print-job-after-backup"u8.ToArray();
            queueWriter.SetLength(0);queueWriter.Write(changedQueue);queueWriter.Flush(true);
            Restore(root,journal);
            VerifyColdDataUnchanged(root,journal);
            queueWriter.Position=0;
            using(var reader=new MemoryStream()){queueWriter.CopyTo(reader);if(!reader.ToArray().SequenceEqual(changedQueue))return 122;}
            var scopedManifest=ReadManifest(root,journal);
            if(scopedManifest.SchemaVersion!=2||scopedManifest.Areas.Single(x=>x.Name=="data").RelativePath!="Data\\MariaDB"||
               scopedManifest.Items.Any(x=>x.Path.Contains("print-worker",StringComparison.OrdinalIgnoreCase)))return 123;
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

    private static PrerequisiteSnapshotWitness[] Tree(string area,string root,bool includeContent=true)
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
                    rows.Add(FileWitness(area,Path.GetRelativePath(root,file.FullName),file.FullName,includeContent));
                }
            }
        }
        Visit(new DirectoryInfo(root));
        return rows.OrderBy(x=>x.Path,StringComparer.Ordinal).ToArray();
    }

    private static (string Acl,string Owner,string Group,string Dacl) Descriptor(FileSystemSecurity security)
    {
        var acl=security.GetSecurityDescriptorSddlForm(Sections);
        var owner=security.GetOwner(typeof(SecurityIdentifier))?.Value??"<null>";
        var group=security.GetGroup(typeof(SecurityIdentifier))?.Value??"<null>";
        var dacl=security.GetSecurityDescriptorSddlForm(AccessControlSections.Access);
        return (acl,owner,group,dacl);
    }

    private static PrerequisiteSnapshotWitness DirectoryWitness(string area,string relative,DirectoryInfo dir)
    {
        var descriptor=Descriptor(dir.GetAccessControl(Sections));
        return new(area,relative,-1,"",descriptor.Acl,descriptor.Owner,descriptor.Group,descriptor.Dacl,
            (int)dir.Attributes,dir.LastWriteTimeUtc.Ticks);
    }

    private static PrerequisiteSnapshotWitness FileWitness(string area,string relative,string path,bool includeContent=true)
    {
        Physical(path);
        var file=new FileInfo(path);
        string hash="";
        if(includeContent){
            try{using var stream=file.OpenRead();hash=Convert.ToHexString(SHA256.HashData(stream));}
            catch(IOException ex){throw new IOException("PREREQUISITE_UPGRADE_SNAPSHOT_FILE_READ_FAILED:"+area,ex);}
        }
        var descriptor=Descriptor(file.GetAccessControl(Sections));
        return new(area,relative,file.Length,hash,descriptor.Acl,descriptor.Owner,descriptor.Group,descriptor.Dacl,
            (int)file.Attributes,file.LastWriteTimeUtc.Ticks);
    }

    private static string? FirstWitnessMismatch(string area,IEnumerable<PrerequisiteSnapshotWitness> expectedRows,
        IEnumerable<PrerequisiteSnapshotWitness> actualRows,bool ignoreDirectoryLastWrite=false)
    {
        var expected=expectedRows.ToDictionary(x=>x.Path,StringComparer.OrdinalIgnoreCase);
        var actual=actualRows.ToDictionary(x=>x.Path,StringComparer.OrdinalIgnoreCase);
        foreach(var path in expected.Keys.Union(actual.Keys,StringComparer.OrdinalIgnoreCase).OrderBy(x=>x,StringComparer.OrdinalIgnoreCase))
        {
            expected.TryGetValue(path,out var e);actual.TryGetValue(path,out var a);
            if(e is not null&&a is not null&&e.Area==a.Area&&e.Path==a.Path&&e.Size==a.Size&&e.Sha256==a.Sha256&&
               e.Acl==a.Acl&&e.Owner==a.Owner&&e.Group==a.Group&&e.Dacl==a.Dacl&&e.Attributes==a.Attributes&&
               (ignoreDirectoryLastWrite&&e.Size<0||e.LastWriteUtcTicks==a.LastWriteUtcTicks))continue;
            string V(PrerequisiteSnapshotWitness? row,Func<PrerequisiteSnapshotWitness,string> get)
                =>row is null?"<missing>":get(row);
            return "area="+area+"; relative_path="+path+
                "; expected_sha256="+V(e,x=>x.Sha256)+"; actual_sha256="+V(a,x=>x.Sha256)+
                "; expected_size="+V(e,x=>x.Size.ToString())+"; actual_size="+V(a,x=>x.Size.ToString())+
                "; expected_acl="+V(e,x=>x.Acl)+"; actual_acl="+V(a,x=>x.Acl)+
                "; expected_owner="+V(e,x=>x.Owner)+"; actual_owner="+V(a,x=>x.Owner)+
                "; expected_group="+V(e,x=>x.Group)+"; actual_group="+V(a,x=>x.Group)+
                "; expected_dacl="+V(e,x=>x.Dacl)+"; actual_dacl="+V(a,x=>x.Dacl)+
                "; expected_attributes="+V(e,x=>x.Attributes.ToString())+"; actual_attributes="+V(a,x=>x.Attributes.ToString())+
                "; expected_last_write_utc_ticks="+V(e,x=>x.LastWriteUtcTicks.ToString())+
                "; actual_last_write_utc_ticks="+V(a,x=>x.LastWriteUtcTicks.ToString());
        }
        return null;
    }

    private static void CopyTree(string source,string destination)
    {
        Physical(source);
        if(Directory.Exists(destination)||File.Exists(destination))
            throw new InvalidOperationException("PREREQUISITE_UPGRADE_COPY_DEST_EXISTS");
        Directory.CreateDirectory(Path.GetDirectoryName(destination)!);
        RunRobocopy(source,destination,null);
        CopyAclTree(source,destination);
        SyncDirectoryMetadata(source,destination);
    }

    private static void CopyFile(string source,string destination)
    {
        Physical(source);
        if(File.Exists(destination)||Directory.Exists(destination))
            throw new InvalidOperationException("PREREQUISITE_UPGRADE_COPY_DEST_EXISTS");
        var destinationDirectory=Path.GetDirectoryName(destination)!;
        Directory.CreateDirectory(destinationDirectory);
        var staged=Path.Combine(destinationDirectory,Path.GetFileName(source));
        if(File.Exists(staged)||Directory.Exists(staged))
            throw new InvalidOperationException("PREREQUISITE_UPGRADE_COPY_STAGE_EXISTS:"+staged);
        RunRobocopy(Path.GetDirectoryName(source)!,destinationDirectory,Path.GetFileName(source));
        if(!File.Exists(staged))
            throw new IOException("PREREQUISITE_UPGRADE_COPY_FILE_MISSING:"+source+"; staged="+staged+"; destination="+destination);
        if(!PrerequisiteInspection.Same(staged,destination))File.Move(staged,destination,false);
        if(!File.Exists(destination))throw new IOException("PREREQUISITE_UPGRADE_COPY_FILE_RENAME_MISSING:"+destination);
        CopyFileAcl(source,destination);
    }

    private static void CopyAclTree(string source,string destination)
    {
        Physical(source);Physical(destination);
        if(!Directory.Exists(source)||!Directory.Exists(destination))
            throw new InvalidOperationException("PREREQUISITE_UPGRADE_ACL_TREE_MISMATCH");
        var entries=new List<(string Source,string Destination,bool Directory)>();
        void Collect(string from,string to)
        {
            Physical(from);Physical(to);
            entries.Add((from,to,true));
            foreach(var directory in Directory.EnumerateDirectories(from).OrderBy(x=>Path.GetFileName(x),StringComparer.OrdinalIgnoreCase))
            {
                var target=Path.Combine(to,Path.GetFileName(directory));
                if(!Directory.Exists(target))throw new InvalidOperationException("PREREQUISITE_UPGRADE_ACL_DIRECTORY_MISSING:"+target);
                Collect(directory,target);
            }
            foreach(var file in Directory.EnumerateFiles(from).OrderBy(x=>Path.GetFileName(x),StringComparer.OrdinalIgnoreCase))
            {
                var target=Path.Combine(to,Path.GetFileName(file));
                if(!File.Exists(target))throw new InvalidOperationException("PREREQUISITE_UPGRADE_ACL_FILE_MISSING:"+target);
                Physical(file);Physical(target);
                entries.Add((file,target,false));
            }
        }
        Collect(source,destination);
        RetainedServiceRecovery.WithRestorePrivilege(() =>
        {
            foreach(var entry in entries)
            {
                var sddl=entry.Directory
                    ?new DirectoryInfo(entry.Source).GetAccessControl(Sections).GetSecurityDescriptorSddlForm(Sections)
                    :new FileInfo(entry.Source).GetAccessControl(Sections).GetSecurityDescriptorSddlForm(Sections);
                RetainedServiceRecovery.ApplyRecordedDescriptor(entry.Destination,sddl,entry.Directory);
            }
        });
    }

    private static void SyncDirectoryMetadata(string source,string destination)
    {
        Physical(source);Physical(destination);
        var directories=new List<(string Source,string Destination,int Depth)>();
        void Collect(string from,string to,int depth)
        {
            Physical(from);Physical(to);
            directories.Add((from,to,depth));
            foreach(var child in Directory.EnumerateDirectories(from))
            {
                var target=Path.Combine(to,Path.GetFileName(child));
                if(!Directory.Exists(target))throw new InvalidOperationException("PREREQUISITE_UPGRADE_DIRECTORY_METADATA_TARGET_MISSING:"+target);
                Collect(child,target,depth+1);
            }
        }
        Collect(source,destination,0);
        // Apply child metadata first and the root last so parent timestamps
        // are not changed by later directory operations.
        foreach(var entry in directories.OrderByDescending(x=>x.Depth))
        {
            var attributes=File.GetAttributes(entry.Source)&~FileAttributes.Directory;
            Directory.SetLastWriteTimeUtc(entry.Destination,Directory.GetLastWriteTimeUtc(entry.Source));
            File.SetAttributes(entry.Destination,attributes);
        }
    }

    private static void CopyFileAcl(string source,string destination)
    {
        Physical(source);Physical(destination);
        if(!File.Exists(source)||!File.Exists(destination))
            throw new InvalidOperationException("PREREQUISITE_UPGRADE_ACL_FILE_MISSING:"+destination);
        var sddl=new FileInfo(source).GetAccessControl(Sections).GetSecurityDescriptorSddlForm(Sections);
        RetainedServiceRecovery.WithRestorePrivilege(()=>
            RetainedServiceRecovery.ApplyRecordedDescriptor(destination,sddl,false));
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
        {
            var current=CaptureService(row.Name);
            if(row==current)continue;
            var fields=typeof(PrerequisiteSnapshotService).GetProperties()
                .Where(p=>!Equals(p.GetValue(row),p.GetValue(current))).Select(p=>p.Name).ToArray();
            static string DiffNames(string before,string after)
            {
                static Dictionary<string,string> Map(string values)=>values.Split('\n',StringSplitOptions.RemoveEmptyEntries)
                    .GroupBy(v=>v.Split('|')[0],StringComparer.OrdinalIgnoreCase)
                    .ToDictionary(g=>g.Key,g=>string.Join("\n",g),StringComparer.OrdinalIgnoreCase);
                var a=Map(before);var b=Map(after);
                return string.Join(",",a.Keys.Concat(b.Keys).Distinct(StringComparer.OrdinalIgnoreCase)
                    .Where(k=>!a.TryGetValue(k,out var x)||!b.TryGetValue(k,out var y)||x!=y).OrderBy(k=>k));
            }
            // Field and value names only; never emit registry data or service secrets.
            throw new InvalidOperationException("PREREQUISITE_UPGRADE_SERVICE_CONFIG_CHANGED:"+row.Name+
                ";fields="+string.Join(",",fields)+";registry_values="+DiffNames(row.Values,current.Values)+
                ";parameters="+DiffNames(row.ParametersValues,current.ParametersValues)+
                ";subkeys="+DiffNames(row.SubKeys,current.SubKeys));
        }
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
