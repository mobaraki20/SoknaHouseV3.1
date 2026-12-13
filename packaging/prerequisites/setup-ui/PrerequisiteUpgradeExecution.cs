using System.IO.Compression;
using System.Security.Cryptography;
using System.Text;
using System.Text.RegularExpressions;

namespace Sokna.Prerequisites.Setup;

internal sealed partial class MainForm
{
    private static bool _qaCrashBeforeDatabaseForwardIntent;
    private static bool _qaCrashAfterDatabaseForwardIntentBeforeMaria;
    private static bool _qaCrashAfterMariaUpgradeBeforeJournalAdvance;
    private sealed record UpgradeCandidates(string? Php,string? Apache,bool Maria);

    private static void ExitForNativeQa(int code,string marker)
    {
        if(Environment.GetEnvironmentVariable("GITHUB_ACTIONS")!="true"||
           Environment.GetEnvironmentVariable("RUNNER_ENVIRONMENT")!="github-hosted")
            throw new InvalidOperationException("PREREQUISITE_UPGRADE_QA_FAILPOINT_OUTSIDE_DISPOSABLE_RUNNER");
        try{File.WriteAllText(Path.Combine(Environment.GetEnvironmentVariable("RUNNER_TEMP")??Path.GetTempPath(),"c29-failpoint-"+code+".txt"),marker);}
        catch{}
        Environment.Exit(code);
    }

    private string? CurrentVendorVersion(string dependency)
    {
        string executable,args,pattern;
        switch(dependency)
        {
            case "php":
                executable=Path.Combine(PhpPath(),"php.exe");args="-v";
                pattern=@"(?m)^PHP[ \t]+(?<v>\d+\.\d+\.\d+)(?=[ \t]|$)";
                break;
            case "apache":
                executable=ApacheExe();args="-v";
                pattern=@"(?m)^Server version: Apache/(?<v>\d+\.\d+\.\d+)(?=[ \(]|$)";
                break;
            case "mariadb":
                executable=FindMariaServer()??"";
                args="--version";
                pattern=@"(?i)(?<v>\d+\.\d+\.\d+)-MariaDB\b";
                break;
            default: throw new ArgumentOutOfRangeException(nameof(dependency));
        }
        if(string.IsNullOrWhiteSpace(executable)||!File.Exists(executable))return null;
        var result=RunProcess(executable,args,args,allowFailure:true);
        var match=Regex.Match(result.Output+"\n"+result.Error,pattern,RegexOptions.CultureInvariant);
        if(result.ExitCode!=0||!match.Success)
            throw new InvalidOperationException("PREREQUISITE_EXISTING_VERSION_UNVERIFIED:"+dependency);
        return match.Groups["v"].Value;
    }

    private bool VendorNeedsUpgrade(string dependency)
    {
        var current=CurrentVendorVersion(dependency);
        if(current is null)return false;
        var target=PrerequisiteUpgradeVersionPolicy.CoreVersion(Artifact(dependency).Version);
        var compare=PrerequisiteUpgradeVersionPolicy.Compare(current,target);
        if(compare>0)
            throw new InvalidOperationException($"PREREQUISITE_LOCK_WOULD_DOWNGRADE:{dependency}:{current}:{target}");
        return compare<0;
    }

    private void ValidateExistingVendorVersionsForUpgrade()
    {
        foreach(var dependency in new[]{"php","apache","mariadb"})
            _=VendorNeedsUpgrade(dependency);
    }

    private bool NeedsUpgradeTransaction(OperationMode mode,InstallObservation plan)
    {
        if(mode!=OperationMode.Repair||!plan.CanRepair||plan.RetainedServiceRecovery)return false;
        return VendorNeedsUpgrade("php")||VendorNeedsUpgrade("apache")||VendorNeedsUpgrade("mariadb");
    }

    private string UpgradeIdentity(InstallObservation observation)
    {
        var fields=new List<string>
        {
            Path.GetFullPath(observation.SelectedRoot),
            observation.Apache.Name,observation.Apache.Executable??"",observation.Apache.Config??"",
            observation.Maria.Name,observation.Maria.Executable??"",observation.Maria.Config??"",
            observation.DocumentRoot??"",observation.ActualData??"",observation.DataStatus,
            observation.ActualPort?.ToString()??"",observation.Wildcard?.ToString()??"",
            observation.Web.State,observation.Web.WebVersion??"",observation.ResolvedWebRoot??"",
            observation.LanEnabled?.ToString()??"",observation.LanNetwork??"",
            CurrentVendorVersion("php")??"",CurrentVendorVersion("apache")??"",CurrentVendorVersion("mariadb")??""
        };
        foreach(var path in new[]{
            Path.Combine(RootPath(),"config.php"),
            Path.Combine(RootPath(),"install.lock"),
            Path.Combine(PhpPath(),"php.ini"),
            ApacheConf(),
            Path.Combine(DataPath(),"my.ini"),
            StatePath(),
            LanAccess.StatePath(InfraPath())
        })
            fields.Add(path+"|"+UpgradeFileHashOrMissing(path));
        return Convert.ToHexString(SHA256.HashData(Encoding.UTF8.GetBytes(string.Join("\n",fields))));
    }

    private static string UpgradeFileHashOrMissing(string path)
    {
        if(!File.Exists(path))return "<missing>";
        using var stream=File.OpenRead(path);
        return Convert.ToHexString(SHA256.HashData(stream));
    }

    private string UpgradeWebRoot(InstallObservation plan)
    {
        if(!string.IsNullOrWhiteSpace(plan.ResolvedWebRoot))return Path.GetFullPath(plan.ResolvedWebRoot);
        if(!string.IsNullOrWhiteSpace(plan.DocumentRoot)&&Directory.GetParent(Path.GetFullPath(plan.DocumentRoot)) is { } parent)
            return parent.FullName;
        var fallback=Path.Combine(RootPath(),"Web");
        if(Directory.Exists(fallback))return fallback;
        throw new InvalidOperationException("PREREQUISITE_UPGRADE_WEB_ROOT_UNVERIFIED");
    }

    private string AcquisitionContractSha256() => Convert.ToHexString(SHA256.HashData(System.Text.Json.JsonSerializer.SerializeToUtf8Bytes(_lock)));

    private void VerifyUpgradeInput(string dependency,CancellationToken token)
    {
        var artifact=Artifact(dependency);
        var path=RequireStagedArtifact(artifact,token);
        if(!VerifyFile(path,artifact))throw new InvalidOperationException("PREREQUISITE_UPGRADE_INPUT_PIN_OR_SIGNATURE_INVALID:"+dependency);
    }

    private async Task UpgradeExistingAsync(InstallObservation plan,CancellationToken token)
    {
        var root=RootPath();
        if(!plan.CanRepair||plan.RetainedServiceRecovery)
            throw new InvalidOperationException("PREREQUISITE_UPGRADE_REPAIR_ADMISSION_REQUIRED");
        if(plan.Apache.Status!="registered"||plan.Maria.Status!="registered")
            throw new InvalidOperationException("PREREQUISITE_UPGRADE_SERVICE_OWNERSHIP_REQUIRED");
        if(ServiceStatus("SoknaApache")!="RUNNING"||ServiceStatus("SoknaMariaDB")!="RUNNING")
            throw new InvalidOperationException("PREREQUISITE_UPGRADE_REQUIRES_RUNNING_OWNED_SERVICES");
        var identity=UpgradeIdentity(plan);
        var webRoot=UpgradeWebRoot(plan);
        var versionFile=Path.Combine(webRoot,"VERSION.txt");
        if(!File.Exists(versionFile))throw new InvalidOperationException("PREREQUISITE_UPGRADE_WEB_VERSION_MISSING");
        var webVersionHash=UpgradeFileHashOrMissing(versionFile);
        var phpOriginal=CurrentVendorVersion("php")??throw new InvalidOperationException("PREREQUISITE_UPGRADE_PHP_ORIGINAL_VERSION_MISSING");
        var apacheOriginal=CurrentVendorVersion("apache")??throw new InvalidOperationException("PREREQUISITE_UPGRADE_APACHE_ORIGINAL_VERSION_MISSING");
        var mariaOriginal=CurrentVendorVersion("mariadb")??throw new InvalidOperationException("PREREQUISITE_UPGRADE_MARIADB_ORIGINAL_VERSION_MISSING");
        var phpTarget=PrerequisiteUpgradeVersionPolicy.CoreVersion(Artifact("php").Version);
        var apacheTarget=PrerequisiteUpgradeVersionPolicy.CoreVersion(Artifact("apache").Version);
        var mariaTarget=PrerequisiteUpgradeVersionPolicy.CoreVersion(Artifact("mariadb").Version);
        // Validate exact held inputs before the journal or any service mutation.
        if(VendorNeedsUpgrade("php"))VerifyUpgradeInput("php",token);
        if(VendorNeedsUpgrade("apache")||VendorNeedsUpgrade("php"))VerifyUpgradeInput("apache",token);
        if(VendorNeedsUpgrade("mariadb"))VerifyUpgradeInput("mariadb",token);
        var journal=PrerequisiteUpgradeTransaction.Begin(root,identity,phpOriginal,apacheOriginal,mariaOriginal,phpTarget,apacheTarget,mariaTarget,
            apacheWasRunning:true,mariaWasRunning:true,webRoot:webRoot,webVersionSha256:webVersionHash,acquisitionContractSha256:AcquisitionContractSha256());

        try
        {
            Directory.CreateDirectory(journal.StagePath);
            var candidates=PrepareUpgradeCandidates(journal,token);
            PrerequisiteUpgradeSnapshot.EnsureFreeSpace(root);
            token.ThrowIfCancellationRequested();

            journal=PrerequisiteUpgradeTransaction.Advance(root,journal,"services_stop_intent");
            StopUpgradeServices();
            journal=PrerequisiteUpgradeTransaction.Advance(root,journal,"services_stopped");

            var backupHash=PrerequisiteUpgradeSnapshot.Capture(root,journal,webRoot);
            journal=PrerequisiteUpgradeTransaction.Advance(root,journal,"backup_ready",backupHash);
            journal=PrerequisiteUpgradeTransaction.Read(root)
                ??throw new InvalidDataException("PREREQUISITE_UPGRADE_BACKUP_JOURNAL_READBACK_MISSING");
            if(journal.Phase!="backup_ready"||!string.Equals(journal.BackupManifestSha256,backupHash,StringComparison.OrdinalIgnoreCase))
                throw new InvalidDataException("PREREQUISITE_UPGRADE_BACKUP_JOURNAL_READBACK_MISMATCH");
            PrerequisiteUpgradeSnapshot.VerifyBackup(root,journal,backupHash);

            journal=PrerequisiteUpgradeTransaction.Advance(root,journal,"php_swap_intent");
            if(candidates.Php is not null)SwapUpgradeDirectory(PhpPath(),candidates.Php,journal.StagePath,"php");
            journal=PrerequisiteUpgradeTransaction.Advance(root,journal,"php_swapped");

            journal=PrerequisiteUpgradeTransaction.Advance(root,journal,"apache_swap_intent");
            if(candidates.Apache is not null)SwapUpgradeDirectory(ApachePath(),candidates.Apache,journal.StagePath,"apache");
            journal=PrerequisiteUpgradeTransaction.Advance(root,journal,"apache_swapped");
            if(_qaCrashBeforeDatabaseForwardIntent)
                ExitForNativeQa(74,"QA_CRASH_AFTER_APACHE_SWAP_BEFORE_DATABASE_FORWARD_INTENT");

            if(candidates.Maria)
            {
                PrerequisiteUpgradeTransaction.RequireAcquisitionContract(journal,AcquisitionContractSha256());
                VerifyUpgradeInput("mariadb",token);
                journal=PrerequisiteUpgradeTransaction.Advance(root,journal,"database_forward_intent");
                if(_qaCrashAfterDatabaseForwardIntentBeforeMaria)
                    ExitForNativeQa(72,"QA_CRASH_AFTER_DATABASE_FORWARD_INTENT_BEFORE_MSI");
                RunMariaUpgrade(journal,token);
                if(_qaCrashAfterMariaUpgradeBeforeJournalAdvance)
                {
                    _qaCrashAfterMariaUpgradeBeforeJournalAdvance=false;
                    ExitForNativeQa(73,"QA_CRASH_AFTER_MSI_BEFORE_DATABASE_UPGRADED_JOURNAL_ADVANCE");
                }
                journal=PrerequisiteUpgradeTransaction.Advance(root,journal,"database_upgraded");
            }
            else
                journal=PrerequisiteUpgradeTransaction.Advance(root,journal,"database_not_required");

            journal=PrerequisiteUpgradeTransaction.Advance(root,journal,"services_start_intent");
            await StartAndVerifyUpgradeServicesAsync(journal,token);
            journal=PrerequisiteUpgradeTransaction.Advance(root,journal,"services_started");
            WriteState(OperationMode.Repair);
            journal=PrerequisiteUpgradeTransaction.Advance(root,journal,"committed");
            DeleteUpgradeStage(journal.StagePath);

            SetProgress(100,"ارتقای تراکنشی پیش‌نیازها با موفقیت پایان یافت.");
            _lastResult="ارتقای PHP، Apache و MariaDB با حفظ داده و تنظیمات تأیید شد.";
            _status.AppendText("\n✓ ارتقای تراکنشی پیش‌نیازها تأیید شد.\n");
            ShowNotice("ارتقای پیش‌نیازها تکمیل شد","نسخه‌ها، سرویس‌ها، اتصال HTTP و هویت Web بررسی شدند. پشتیبان سرد مستقل حفظ شده است.",false);
        }
        catch(Exception failure)
        {
            var latest=PrerequisiteUpgradeTransaction.Read(root)??journal;
            if(latest.DatabaseForwardIntent)
            {
                Log("DATABASE_FORWARD_INTENT is durable; automatic rollback is prohibited. Forward resume is required.");
                throw new InvalidOperationException("PREREQUISITE_UPGRADE_FORWARD_RESUME_REQUIRED",failure);
            }
            try
            {
                await RollbackUpgradeAsync(latest,CancellationToken.None);
            }
            catch(Exception rollback)
            {
                throw new InvalidOperationException("PREREQUISITE_UPGRADE_ROLLBACK_INCOMPLETE; journal and cold backup retained.",
                    new AggregateException(failure,rollback));
            }
            throw new InvalidOperationException("PREREQUISITE_UPGRADE_FAILED_AND_ROLLED_BACK",failure);
        }
    }

    private UpgradeCandidates PrepareUpgradeCandidates(PrerequisiteUpgradeJournal journal,CancellationToken token)
    {
        string? phpCandidate=null,apacheCandidate=null;
        bool phpNeeded=VendorNeedsUpgrade("php");
        bool apacheNeeded=VendorNeedsUpgrade("apache")||phpNeeded;
        bool mariaNeeded=VendorNeedsUpgrade("mariadb");
        Directory.CreateDirectory(journal.StagePath);

        if(phpNeeded)
        {
            var extract=Path.Combine(journal.StagePath,"extract-php");
            Directory.CreateDirectory(extract);
            var zip=RequireStagedArtifact(Artifact("php"),token);
            ZipFile.ExtractToDirectory(zip,extract,true);
            EnsurePhysicalTree(extract);
            var package=FindRootContaining(extract,"php.exe")??throw new InvalidOperationException("PREREQUISITE_UPGRADE_PHP_PACKAGE_LAYOUT_INVALID");
            phpCandidate=Path.Combine(journal.StagePath,"PHP-candidate");
            EnsurePhysicalTree(PhpPath());
            CopyDirectory(PhpPath(),phpCandidate);
            CopyDirectory(package,phpCandidate);
            var oldIni=Path.Combine(PhpPath(),"php.ini");
            if(!File.Exists(oldIni))throw new InvalidOperationException("PREREQUISITE_UPGRADE_PHP_INI_MISSING");
            File.Copy(oldIni,Path.Combine(phpCandidate,"php.ini"),true);
            PrerequisiteUpgradeSnapshot.ApplyExistingAcl(PhpPath(),phpCandidate);
            ValidatePhpUpgradeCandidate(phpCandidate,journal.StagePath);
            DeleteUpgradeStage(extract);
        }

        if(apacheNeeded)
        {
            var extract=Path.Combine(journal.StagePath,"extract-apache");
            Directory.CreateDirectory(extract);
            var zip=RequireStagedArtifact(Artifact("apache"),token);
            ZipFile.ExtractToDirectory(zip,extract,true);
            EnsurePhysicalTree(extract);
            var package=FindRootContaining(extract,Path.Combine("bin","httpd.exe"))
                ??throw new InvalidOperationException("PREREQUISITE_UPGRADE_APACHE_PACKAGE_LAYOUT_INVALID");
            apacheCandidate=Path.Combine(journal.StagePath,"Apache-candidate");
            EnsurePhysicalTree(ApachePath());
            CopyDirectory(ApachePath(),apacheCandidate);
            CopyDirectory(package,apacheCandidate);
            var oldConf=Path.Combine(ApachePath(),"conf");
            var candidateConf=Path.Combine(apacheCandidate,"conf");
            if(!Directory.Exists(oldConf))throw new InvalidOperationException("PREREQUISITE_UPGRADE_APACHE_CONFIG_MISSING");
            CopyDirectory(oldConf,candidateConf);
            PrerequisiteUpgradeSnapshot.ApplyExistingAcl(ApachePath(),apacheCandidate);
            ValidateApacheUpgradeCandidate(apacheCandidate,phpCandidate??PhpPath(),journal.StagePath);
            DeleteUpgradeStage(extract);
        }

        if(mariaNeeded&&!_stagedArtifacts.ContainsKey("mariadb"))
            throw new InvalidOperationException("PREREQUISITE_UPGRADE_MARIADB_MSI_NOT_STAGED");
        return new(phpCandidate,apacheCandidate,mariaNeeded);
    }

    private void ValidatePhpUpgradeCandidate(string candidate,string stageRoot)
    {
        var php=Path.Combine(candidate,"php.exe");
        var target=PrerequisiteUpgradeVersionPolicy.CoreVersion(Artifact("php").Version);
        // The copied production ini can still name the live old extension directory.
        // Probe the new executable without loading any ini; validate modules separately below.
        var version=RunProcess(php,"-n -v","-n -v",allowFailure:true);
        var match=Regex.Match(version.Output+"\n"+version.Error,@"(?m)^PHP[ \t]+(?<v>\d+\.\d+\.\d+)(?=[ \t]|$)");
        if(version.ExitCode!=0||!match.Success||match.Groups["v"].Value!=target)
            throw new InvalidOperationException("PREREQUISITE_UPGRADE_PHP_CANDIDATE_VERSION_INVALID");
        var ini=Path.Combine(candidate,"php.ini");
        if(!File.Exists(ini))throw new InvalidOperationException("PREREQUISITE_UPGRADE_PHP_CANDIDATE_INI_MISSING");
        var qaIniDir=Path.Combine(stageRoot,"php-validation-config");
        Directory.CreateDirectory(qaIniDir);
        var qaIni=Path.Combine(qaIniDir,"php.ini");
        var text=File.ReadAllText(ini,Encoding.UTF8);
        var extensionDir=$"extension_dir = \"{Slash(Path.Combine(candidate,"ext"))}\"";
        var pattern=@"(?im)^[ \t]*;?[ \t]*extension_dir[ \t]*=.*$";
        text=Regex.IsMatch(text,pattern)?Regex.Replace(text,pattern,_=>extensionDir):text+Environment.NewLine+extensionDir;
        File.WriteAllText(qaIni,text,new UTF8Encoding(false));
        var modules=RunProcess(php,$"-c \"{qaIni}\" -m",$"-c \"{qaIni}\" -m",allowFailure:true);
        if(modules.ExitCode!=0)throw new InvalidOperationException("PREREQUISITE_UPGRADE_PHP_CANDIDATE_MODULES_FAILED");
        var loaded=modules.Output.Split(['\r','\n'],StringSplitOptions.RemoveEmptyEntries)
            .Select(x=>x.Trim()).ToHashSet(StringComparer.OrdinalIgnoreCase);
        foreach(var ext in new[]{"pdo_mysql","fileinfo","openssl","sodium","mbstring","zip"})
            if(!loaded.Contains(ext))throw new InvalidOperationException("PREREQUISITE_UPGRADE_PHP_CANDIDATE_EXTENSION_MISSING:"+ext);
    }

    private void ValidateApacheUpgradeCandidate(string candidate,string phpRoot,string stageRoot)
    {
        var httpd=Path.Combine(candidate,"bin","httpd.exe");
        var target=PrerequisiteUpgradeVersionPolicy.CoreVersion(Artifact("apache").Version);
        var version=RunProcess(httpd,"-v","-v",allowFailure:true);
        var match=Regex.Match(version.Output+"\n"+version.Error,@"(?m)^Server version: Apache/(?<v>\d+\.\d+\.\d+)(?=[ \(]|$)");
        if(version.ExitCode!=0||!match.Success||match.Groups["v"].Value!=target)
            throw new InvalidOperationException("PREREQUISITE_UPGRADE_APACHE_CANDIDATE_VERSION_INVALID");
        var conf=Path.Combine(candidate,"conf","httpd.conf");
        if(!File.Exists(conf))throw new InvalidOperationException("PREREQUISITE_UPGRADE_APACHE_CANDIDATE_CONFIG_MISSING");
        var text=File.ReadAllText(conf,Encoding.UTF8);
        text=text.Replace(Slash(ApachePath()),Slash(candidate),StringComparison.OrdinalIgnoreCase)
                 .Replace(ApachePath(),candidate,StringComparison.OrdinalIgnoreCase)
                 .Replace(Slash(PhpPath()),Slash(phpRoot),StringComparison.OrdinalIgnoreCase)
                 .Replace(PhpPath(),phpRoot,StringComparison.OrdinalIgnoreCase);
        text=Regex.Replace(text,@"(?im)^[ \t]*Define[ \t]+SRVROOT[ \t]+""[^""]*""[ \t]*$",
            _=>$"Define SRVROOT \"{Slash(candidate)}\"");
        // When PHP is also staged, Apache must load the same isolated validation ini,
        // not the unchanged candidate production ini which points at the live root.
        var qaIniDir=Path.Combine(stageRoot,"php-validation-config");
        if(File.Exists(Path.Combine(qaIniDir,"php.ini")))
        {
            const string iniDirPattern=@"(?im)^[ \t]*PHPIniDir[ \t]+.*$";
            if(!Regex.IsMatch(text,iniDirPattern))
                throw new InvalidOperationException("PREREQUISITE_UPGRADE_APACHE_PHP_INI_DIR_MISSING");
            text=Regex.Replace(text,iniDirPattern,_=>$"PHPIniDir \"{Slash(qaIniDir)}\"");
        }
        var qaConf=Path.Combine(stageRoot,"apache-validation.conf");
        File.WriteAllText(qaConf,text,new UTF8Encoding(false));
        var syntax=RunProcess(httpd,$"-t -f \"{qaConf}\"",$"-t -f \"{qaConf}\"",allowFailure:true);
        if(syntax.ExitCode!=0)throw new InvalidOperationException("PREREQUISITE_UPGRADE_APACHE_CANDIDATE_SYNTAX_FAILED");
        var modules=RunProcess(httpd,$"-M -f \"{qaConf}\"",$"-M -f \"{qaConf}\"",allowFailure:true);
        if(modules.ExitCode!=0||
           !Regex.IsMatch(modules.Output,@"(?im)^\s*php_module\s")||
           !Regex.IsMatch(modules.Output,@"(?im)^\s*rewrite_module\s"))
            throw new InvalidOperationException("PREREQUISITE_UPGRADE_APACHE_CANDIDATE_MODULES_FAILED");
    }

    private void SwapUpgradeDirectory(string active,string candidate,string stageRoot,string name)
    {
        if(!Directory.Exists(active)||!Directory.Exists(candidate))
            throw new InvalidOperationException("PREREQUISITE_UPGRADE_SWAP_SOURCE_MISSING:"+name);
        var original=Path.Combine(stageRoot,"original-"+name);
        if(Directory.Exists(original)||File.Exists(original))
            throw new InvalidOperationException("PREREQUISITE_UPGRADE_SWAP_ALREADY_STARTED:"+name);
        Directory.Move(active,original);
        try { Directory.Move(candidate,active); }
        catch
        {
            if(!Directory.Exists(active)&&Directory.Exists(original))Directory.Move(original,active);
            throw;
        }
    }

    private void RunMariaUpgrade(PrerequisiteUpgradeJournal journal,CancellationToken token)
    {
        PrerequisiteUpgradeTransaction.RequireAcquisitionContract(journal,AcquisitionContractSha256());
        VerifyUpgradeInput("mariadb",token);
        var artifact=Artifact("mariadb");
        var msi=RequireStagedArtifact(artifact,token);
        var ini=Path.Combine(DataPath(),"my.ini");
        if(!File.Exists(ini))throw new InvalidOperationException("PREREQUISITE_UPGRADE_MARIADB_CONFIG_MISSING");
        if(!AuthenticodePolicy.Verify(msi,string.IsNullOrWhiteSpace(artifact.Authenticode.PublisherContains)?"MariaDB":artifact.Authenticode.PublisherContains))
            throw new InvalidOperationException("PREREQUISITE_UPGRADE_MARIADB_AUTHENTICODE_INVALID");
        var iniHash=UpgradeFileHashOrMissing(ini);
        var log=Path.Combine(LogsPath(),"mariadb-upgrade-"+journal.Id+".log");
        var args=$"/i \"{msi}\" INSTALLDIR=\"{MariaPath()}\" ADDLOCAL=MYSQLSERVER,Client,SharedLibraries REMOVE=DBInstance,DEVEL,HeidiSQL /qn /norestart /l*v \"{log}\"";
        var safe=$"/i \"{msi}\" INSTALLDIR=\"{MariaPath()}\" ADDLOCAL=MYSQLSERVER,Client,SharedLibraries REMOVE=DBInstance,DEVEL,HeidiSQL /qn /norestart /l*v \"{log}\"";
        var result=RunProcess("msiexec.exe",args,safe,timeoutMs:1200000,allowFailure:true);
        if(result.ExitCode==3010)throw new InvalidOperationException("PREREQUISITE_UPGRADE_MARIADB_REBOOT_REQUIRED");
        if(result.ExitCode!=0)throw new InvalidOperationException("PREREQUISITE_UPGRADE_MARIADB_MSI_FAILED_"+result.ExitCode);
        var actual=CurrentVendorVersion("mariadb");
        var target=PrerequisiteUpgradeVersionPolicy.CoreVersion(artifact.Version);
        if(actual!=target)throw new InvalidOperationException("PREREQUISITE_UPGRADE_MARIADB_TARGET_VERSION_MISMATCH");
        if(UpgradeFileHashOrMissing(ini)!=iniHash)
            throw new InvalidOperationException("PREREQUISITE_UPGRADE_MARIADB_CONFIG_CHANGED");
        PrerequisiteUpgradeSnapshot.VerifyServices(journal);
        PrerequisiteUpgradeSnapshot.VerifyColdDataUnchanged(RootPath(),journal);
        UpdateArtifactProgress("mariadb",100,"ارتقای MSI انجام شد؛ Data و سرویس موجود حفظ شده‌اند.");
    }

    private void StopUpgradeServices()
    {
        using(var apache=new ApacheScm("SoknaApache",o=>Log($"Apache upgrade SCM {o.Action} state={o.State} pid={o.Pid}")))
        {
            apache.Stop();
            apache.ProveStopped(ApacheExe(),ApachePort());
        }
        var server=FindMariaServer()??throw new InvalidOperationException("PREREQUISITE_UPGRADE_MARIADB_SERVER_MISSING");
        StopOwnedMaria(server);
        if(ServiceStatus("SoknaMariaDB")!="STOPPED"||TcpOpen(3306))
            throw new InvalidOperationException("PREREQUISITE_UPGRADE_MARIADB_COLD_STOP_NOT_PROVEN");
    }

    private void StartUpgradeMaria()
    {
        var server=FindMariaServer()??throw new InvalidOperationException("PREREQUISITE_UPGRADE_MARIADB_SERVER_MISSING");
        var owner=MariaBindPolicy.VerifyRegisteredOwner(MariaPath(),Path.Combine(DataPath(),"my.ini"));
        if(!string.Equals(owner,server,StringComparison.OrdinalIgnoreCase))
            throw new InvalidOperationException("PREREQUISITE_UPGRADE_MARIADB_SERVICE_OWNER_CHANGED");
        if(ServiceStatus("SoknaMariaDB")!="RUNNING")
        {
            var start=RunProcess("sc.exe","start SoknaMariaDB","start SoknaMariaDB",allowFailure:true);
            if(start.ExitCode!=0&&ServiceStatus("SoknaMariaDB")!="RUNNING")
                throw new InvalidOperationException("PREREQUISITE_UPGRADE_MARIADB_START_FAILED");
        }
        if(!WaitForPort(3306,TimeSpan.FromSeconds(60)))
            throw new InvalidOperationException("PREREQUISITE_UPGRADE_MARIADB_PORT_NOT_READY");
        VerifyMariaLoopback();
    }

    private void StartUpgradeApache()
    {
        using var apache=new ApacheScm("SoknaApache",o=>Log($"Apache upgrade SCM {o.Action} state={o.State} pid={o.Pid}"));
        apache.Start();
        if(!WaitForPort(ApachePort(),TimeSpan.FromSeconds(45)))
            throw new InvalidOperationException("PREREQUISITE_UPGRADE_APACHE_PORT_NOT_READY");
    }

    private async Task StartAndVerifyUpgradeServicesAsync(PrerequisiteUpgradeJournal journal,CancellationToken token,bool expectTarget=true)
    {
        StartUpgradeMaria();
        StartUpgradeApache();
        var expectedPhp=expectTarget?journal.PhpTarget:journal.PhpOriginal;
        var expectedApache=expectTarget?journal.ApacheTarget:journal.ApacheOriginal;
        var expectedMaria=expectTarget?journal.MariaTarget:journal.MariaOriginal;
        if(CurrentVendorVersion("php")!=expectedPhp||CurrentVendorVersion("apache")!=expectedApache||CurrentVendorVersion("mariadb")!=expectedMaria)
            throw new InvalidOperationException("PREREQUISITE_UPGRADE_VENDOR_VERSION_POSTCHECK_FAILED");
        await ValidateHealthAsync(token);
        if(string.IsNullOrWhiteSpace(journal.WebRoot))throw new InvalidOperationException("PREREQUISITE_UPGRADE_WEB_ROOT_MISSING");
        var versionFile=Path.Combine(journal.WebRoot,"VERSION.txt");
        if(!File.Exists(versionFile))throw new InvalidOperationException("PREREQUISITE_UPGRADE_WEB_VERSION_MISSING");
        var webVersion=File.ReadAllText(versionFile,Encoding.UTF8).Trim();
        if(string.IsNullOrWhiteSpace(webVersion))throw new InvalidOperationException("PREREQUISITE_UPGRADE_WEB_VERSION_INVALID");
        var apacheConfig=ApacheLanFiles.Read(ApacheConf());
        using(var scm=new ApacheScm("SoknaApache",o=>Log($"Apache HTTP acceptance {o.Action} state={o.State} pid={o.Pid}")))
            await RetainedWebHealth.VerifyAsync(scm,"SoknaApache",ApacheExe(),ApachePort(),apacheConfig.Enabled,webVersion,token);
        if(journal.BackupManifestSha256 is not null)
        {
            PrerequisiteUpgradeSnapshot.VerifyServices(journal);
            PrerequisiteUpgradeSnapshot.VerifyWebPointer(journal);
        }
    }

    private async Task RecoverPendingUpgradeAsync(PrerequisiteUpgradeJournal journal,CancellationToken token)
    {
        if(journal.DatabaseForwardIntent)
        {
            await ResumeForwardUpgradeAsync(journal,token);
            return;
        }
        await RollbackUpgradeAsync(journal,token);
    }

    private async Task ResumeForwardUpgradeAsync(PrerequisiteUpgradeJournal journal,CancellationToken token)
    {
        if(!journal.DatabaseForwardIntent)throw new InvalidOperationException("PREREQUISITE_UPGRADE_FORWARD_RESUME_NOT_AUTHORIZED");
        PrerequisiteUpgradeTransaction.RequireAcquisitionContract(journal,AcquisitionContractSha256());
        if(PrerequisiteUpgradeVersionPolicy.CoreVersion(Artifact("php").Version)!=journal.PhpTarget||
           PrerequisiteUpgradeVersionPolicy.CoreVersion(Artifact("apache").Version)!=journal.ApacheTarget||
           PrerequisiteUpgradeVersionPolicy.CoreVersion(Artifact("mariadb").Version)!=journal.MariaTarget)
            throw new InvalidOperationException("PREREQUISITE_UPGRADE_RESUME_TARGET_MISMATCH");
        if(journal.Phase=="database_forward_intent")
        {
            string? current=null;
            try { current=CurrentVendorVersion("mariadb"); }
            catch(InvalidOperationException) { }
            var target=journal.MariaTarget;
            if(current is not null&&PrerequisiteUpgradeVersionPolicy.Compare(current,target)>0)
                throw new InvalidOperationException("PREREQUISITE_LOCK_WOULD_DOWNGRADE:mariadb");
            if(current!=target)
            {
                await EnsureStagedArtifactAsync("mariadb",token);
                RunMariaUpgrade(journal,token);
                if(_qaCrashAfterMariaUpgradeBeforeJournalAdvance)
                {
                    _qaCrashAfterMariaUpgradeBeforeJournalAdvance=false;
                    ExitForNativeQa(73,"QA_CRASH_AFTER_MSI_BEFORE_DATABASE_UPGRADED_JOURNAL_ADVANCE");
                }
            }
            else
            {
                PrerequisiteUpgradeSnapshot.VerifyServices(journal);
                PrerequisiteUpgradeSnapshot.VerifyColdDataUnchanged(RootPath(),journal);
            }
            journal=PrerequisiteUpgradeTransaction.Advance(RootPath(),journal,"database_upgraded");
        }
        if(journal.Phase=="database_upgraded")
            journal=PrerequisiteUpgradeTransaction.Advance(RootPath(),journal,"services_start_intent");
        if(journal.Phase=="services_start_intent")
        {
            await StartAndVerifyUpgradeServicesAsync(journal,token);
            journal=PrerequisiteUpgradeTransaction.Advance(RootPath(),journal,"services_started");
        }
        if(journal.Phase=="services_started")
        {
            await StartAndVerifyUpgradeServicesAsync(journal,token);
            WriteState(OperationMode.Repair);
            journal=PrerequisiteUpgradeTransaction.Advance(RootPath(),journal,"committed");
            DeleteUpgradeStage(journal.StagePath);
        }
        if(journal.Phase!="committed")
            throw new InvalidOperationException("PREREQUISITE_UPGRADE_FORWARD_RESUME_PHASE_UNSUPPORTED:"+journal.Phase);
        _lastResult="تراکنش ارتقا پس از مرز قطعی دیتابیس به‌صورت forward تکمیل شد.";
        ShowNotice("ادامه ارتقا تکمیل شد","نسخه MariaDB، سرویس‌ها و پاسخ HTTP بررسی شدند.",false);
    }

    private async Task RollbackUpgradeAsync(PrerequisiteUpgradeJournal journal,CancellationToken token)
    {
        if(journal.DatabaseForwardIntent)
            throw new InvalidOperationException("PREREQUISITE_DATABASE_FORWARD_ONLY");
        var originalPhase=journal.Phase;
        if(journal.Phase!="rollback_intent")
            journal=PrerequisiteUpgradeTransaction.Advance(RootPath(),journal,"rollback_intent",failureCode:"PRE_DATABASE_FAILURE");
        if(originalPhase!="prepared"||journal.BackupManifestSha256 is not null)
        {
            StopUpgradeServices();
            if(journal.BackupManifestSha256 is not null)
            {
                PrerequisiteUpgradeSnapshot.Restore(RootPath(),journal);
                PrerequisiteUpgradeSnapshot.VerifyLive(RootPath(),journal);
            }
            if(journal.ApacheWasRunning||journal.MariaWasRunning)
                await StartAndVerifyUpgradeServicesAsync(journal,token,expectTarget:false);
        }
        journal=PrerequisiteUpgradeTransaction.Advance(RootPath(),journal,"rolled_back");
        DeleteUpgradeStage(journal.StagePath);
        _lastResult="ارتقای پیش از مرز دیتابیس ناموفق بود؛ نسخه قبلی و تنظیمات از پشتیبان سرد بازیابی شدند.";
        ShowNotice("بازگشت امن انجام شد","تغییرات پیش از مرز دیتابیس بازگردانی شدند. پشتیبان سرد حفظ شده است.",false);
    }

    private async Task EnsureStagedArtifactAsync(string dependency,CancellationToken token)
    {
        if(_stagedArtifacts.ContainsKey(dependency))return;
        var artifact=Artifact(dependency);
        var path=await DownloadVerifiedAsync(artifact,token);
        var handle=new FileStream(path,FileMode.Open,FileAccess.Read,FileShare.Read);
        try
        {
            if(handle.Length!=artifact.Size||
               !string.Equals(Convert.ToHexString(await Task.Run(()=>SHA256.HashData(handle),token)),artifact.Sha256,StringComparison.OrdinalIgnoreCase))
                throw new InvalidOperationException("PREREQUISITE_UPGRADE_RESUME_ARTIFACT_MISMATCH:"+dependency);
            if(dependency=="mariadb"&&!AuthenticodePolicy.Verify(path,string.IsNullOrWhiteSpace(artifact.Authenticode.PublisherContains)?"MariaDB":artifact.Authenticode.PublisherContains))
                throw new InvalidOperationException("PREREQUISITE_UPGRADE_RESUME_AUTHENTICODE_INVALID");
            handle.Position=0;
            _stagedArtifacts.Add(dependency,handle);
        }
        catch { handle.Dispose();throw; }
    }

    private static void EnsurePhysicalTree(string root)
    {
        if(!Directory.Exists(root)||PrerequisiteInspection.IsReparsePath(root))
            throw new InvalidOperationException("PREREQUISITE_UPGRADE_REPARSE_OR_MISSING_TREE");
        void Visit(string directory)
        {
            foreach(var entry in Directory.EnumerateFileSystemEntries(directory))
            {
                if((File.GetAttributes(entry)&FileAttributes.ReparsePoint)!=0)
                    throw new InvalidOperationException("PREREQUISITE_UPGRADE_REPARSE_TREE_ENTRY");
                if(Directory.Exists(entry))Visit(entry);
            }
        }
        Visit(root);
    }

    private static void DeleteUpgradeStage(string path)
    {
        if(!Directory.Exists(path))return;
        EnsurePhysicalTree(path);
        Directory.Delete(path,true);
    }
}
