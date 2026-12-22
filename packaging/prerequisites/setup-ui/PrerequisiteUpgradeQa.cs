using System.Text;
using System.Text.Json;
using System.Windows.Forms;
using Sokna.Maintenance.Core;

namespace Sokna.Prerequisites.Setup;

internal sealed partial class MainForm
{
    private static bool _qaLeaseProbeRequired;
    private static bool _qaLeaseProbePassed;

    internal static void AssertSharedLease(IDisposable? heldLease)
    {
        if(!_qaLeaseProbeRequired)return;
        if(heldLease is null)throw new InvalidOperationException("C30_SHARED_MAINTENANCE_LEASE_NOT_ACQUIRED");
        var root=Path.GetFullPath(Environment.GetEnvironmentVariable("C29_MAINTENANCE_DATA_ROOT")??"");
        var temp=Path.TrimEndingDirectorySeparator(Path.GetFullPath(Environment.GetEnvironmentVariable("RUNNER_TEMP")??""));
        if(!root.StartsWith(temp+"\\",StringComparison.OrdinalIgnoreCase)||!Directory.Exists(root))
            throw new InvalidOperationException("C30_MAINTENANCE_LEASE_FIXTURE_ROOT_INVALID");
        try
        {
            using var competing=MachineMutationLease.Acquire(new MaintenancePaths(root),"c30-maintenance-contender");
            throw new InvalidOperationException("C30_SHARED_MAINTENANCE_LEASE_DID_NOT_BLOCK_COMPETITOR");
        }
        catch(InvalidOperationException ex) when(ex.Message==MachineMutationLease.ConflictCode)
        {
            _qaLeaseProbePassed=true;
        }
    }

    internal static int RunMariaOwnerContractQa(string root,string ini,string receipt)
    {
        try
        {
            if(Environment.GetEnvironmentVariable("GITHUB_ACTIONS")!="true"||Environment.GetEnvironmentVariable("RUNNER_ENVIRONMENT")!="github-hosted")return 96;
            var temp=Path.TrimEndingDirectorySeparator(Path.GetFullPath(Environment.GetEnvironmentVariable("RUNNER_TEMP")??""));
            root=Path.GetFullPath(root);ini=Path.GetFullPath(ini);receipt=Path.GetFullPath(receipt);
            if(new[]{root,ini,receipt}.Any(p=>!p.StartsWith(temp+"\\",StringComparison.OrdinalIgnoreCase)))return 96;
            string Cmd(string p,string f)=>"\""+p+"\" --defaults-file=\""+f+"\" SoknaMariaDB";
            var mysql=Path.Combine(root,"bin","mysqld.exe");var maria=Path.Combine(root,"bin","mariadbd.exe");
            foreach(var exe in new[]{mysql,maria})
                if(MariaBindPolicy.VerifyOwnerCommand(root,ini,Cmd(exe,ini))!=exe)throw new InvalidOperationException("C32_ALIAS_NOT_ADMITTED");
            var negatives=new[]{Cmd(Path.Combine(temp,"outside","mysqld.exe"),ini),Cmd(mysql,ini+".other"),
                Cmd("mysqld.exe",ini),Cmd(mysql,"my.ini"),Cmd(mysql,ini)+" --port=3307",
                Cmd(mysql,ini)+" --defaults-file=\""+ini+"\""};
            foreach(var cmd in negatives)
            {
                bool rejected=false;try{MariaBindPolicy.VerifyOwnerCommand(root,ini,cmd);}catch(InvalidOperationException){rejected=true;}
                if(!rejected)throw new InvalidOperationException("C32_INVALID_OWNER_ADMITTED");
            }
            using var k=Microsoft.Win32.Registry.LocalMachine.OpenSubKey(@"SYSTEM\CurrentControlSet\Services\SoknaMariaDB");
            var actual=MariaBindPolicy.VerifyRegisteredOwner(root,ini);
            WriteQaReceipt(receipt,new{status="PASS_BOTH_MARIADB_SERVICE_NAMES_AND_INVALID_OWNER_REJECTION",
                registered_image=k?.GetValue("ImagePath") as string,registered_executable=actual,
                preferred_executable=File.Exists(maria)?maria:mysql,config=ini,aliases=new[]{mysql,maria},invalid_cases=negatives.Length,
                source_commit=Environment.GetEnvironmentVariable("GITHUB_SHA"),production_authorized=false});
            return 0;
        }
        catch(Exception e){try{File.WriteAllText(receipt+".error",e.ToString());}catch{}return 97;}
    }

    internal static int RunNativeUpgradeQa(string mode,string[] args)
    {
        string? receipt=null;
        MainForm? form=null;
        int exitCode=97;
        try
        {
            if(Environment.GetEnvironmentVariable("GITHUB_ACTIONS")!="true"||
               Environment.GetEnvironmentVariable("RUNNER_ENVIRONMENT")!="github-hosted")return 96;
            var temp=Path.TrimEndingDirectorySeparator(Path.GetFullPath(Environment.GetEnvironmentVariable("RUNNER_TEMP")??""));
            int expectedArgs=mode switch
            {
                "rollback-crash" or "crash-before-maria" or "normal" or "partial-stop"=>6,
                "rollback-resume"=>3,
                "resume-crash-after-maria" or "resume"=>4,
                _=>-1
            };
            if(expectedArgs<0||args.Length!=expectedArgs)return 96;
            var root=Path.GetFullPath(args[0]);
            if(!root.StartsWith(temp+"\\",StringComparison.OrdinalIgnoreCase))return 96;
            if(!int.TryParse(args[1],out var port)||port is <1024 or >65535)return 96;
            var maintenanceRoot=Path.GetFullPath(Environment.GetEnvironmentVariable("C29_MAINTENANCE_DATA_ROOT")??"");
            if(!maintenanceRoot.StartsWith(temp+"\\",StringComparison.OrdinalIgnoreCase)||!Directory.Exists(maintenanceRoot))return 96;

            string phpZip="",apacheZip="",mariaMsi="";
            if(mode is "rollback-crash" or "crash-before-maria" or "normal" or "partial-stop")
            {
                phpZip=Path.GetFullPath(args[2]);apacheZip=Path.GetFullPath(args[3]);mariaMsi=Path.GetFullPath(args[4]);receipt=args[5];
                foreach(var path in new[]{phpZip,apacheZip,mariaMsi})
                    if(!File.Exists(path)||!path.StartsWith(temp+"\\",StringComparison.OrdinalIgnoreCase))return 96;
            }
            else if(mode is "resume-crash-after-maria" or "resume")
            {
                mariaMsi=Path.GetFullPath(args[2]);receipt=args[3];
                if(!File.Exists(mariaMsi)||!mariaMsi.StartsWith(temp+"\\",StringComparison.OrdinalIgnoreCase))return 96;
            }
            else receipt=args[2];
            receipt=Path.GetFullPath(receipt);
            if(!receipt.StartsWith(temp+"\\",StringComparison.OrdinalIgnoreCase))return 96;

            ApplicationConfiguration.Initialize();
            form=new MainForm(visualTest:true)
            {
                ShowInTaskbar=false,
                Opacity=0,
                StartPosition=FormStartPosition.Manual,
                Location=new System.Drawing.Point(-32000,-32000)
            };
            form._root.Text=root;
            form._apachePort.Value=port;
            form._install.Checked=false;
            form._repair.Checked=true;
            form._recover.Checked=false;

            InstallObservation? plan=null;
            string? originalPhp=null,originalApache=null,originalMaria=null;
            if(mode is "rollback-crash" or "crash-before-maria" or "normal" or "partial-stop")
            {
                plan=PrerequisiteInspection.Inspect(root);
                if(!plan.CanRepair||plan.RetainedServiceRecovery||plan.Apache.Status!="registered"||plan.Maria.Status!="registered")
                    throw new InvalidOperationException("C30_NATIVE_UPGRADE_FIXTURE_NOT_ADMITTED");
                if(form.ServiceStatus("SoknaApache")!="RUNNING"||form.ServiceStatus("SoknaMariaDB")!="RUNNING")
                    throw new InvalidOperationException("C30_NATIVE_UPGRADE_FIXTURE_SERVICES_NOT_RUNNING");
                if(form.ServiceStatus("SoknaMaintenanceSupervisor")!="STOPPED")
                    throw new InvalidOperationException("C30_MAINTENANCE_SUPERVISOR_FIXTURE_STATE_INVALID");
                originalPhp=form.CurrentVendorVersion("php")??throw new InvalidOperationException("C30_NATIVE_OLD_PHP_VERSION_MISSING");
                originalApache=form.CurrentVendorVersion("apache")??throw new InvalidOperationException("C30_NATIVE_OLD_APACHE_VERSION_MISSING");
                originalMaria=form.CurrentVendorVersion("mariadb")??throw new InvalidOperationException("C30_NATIVE_OLD_MARIADB_VERSION_MISSING");
                if(form.Artifact("php").Version!="8.5.13"||
                   PrerequisiteUpgradeVersionPolicy.CoreVersion(form.Artifact("apache").Version)!="2.4.72"||
                   form.Artifact("mariadb").Version!="11.4.14")
                    throw new InvalidOperationException("C30_NATIVE_TARGET_PROFILE_MISMATCH");
                foreach(var pair in new[]{("php",phpZip),("apache",apacheZip),("mariadb",mariaMsi)})
                {
                    var artifact=form.Artifact(pair.Item1);
                    if(!VerifyFile(pair.Item2,artifact))
                        throw new InvalidOperationException("C30_NATIVE_TARGET_INPUT_PIN_OR_SIGNATURE_FAILED:"+pair.Item1);
                    form._stagedArtifacts.Add(pair.Item1,new FileStream(pair.Item2,FileMode.Open,FileAccess.Read,FileShare.Read));
                }
                form._observed=plan;
            }
            else
            {
                var journal=PrerequisiteUpgradeTransaction.Read(root)
                    ??throw new InvalidOperationException("C30_NATIVE_RECOVERY_JOURNAL_MISSING");
                if(mode=="rollback-resume")
                {
                    if(journal.DatabaseForwardIntent||journal.Phase!="apache_swapped")
                        throw new InvalidOperationException("C30_PRE_DATABASE_ROLLBACK_JOURNAL_NOT_AT_EXPECTED_BOUNDARY");
                    originalPhp=journal.PhpOriginal;originalApache=journal.ApacheOriginal;originalMaria=journal.MariaOriginal;
                }
                else
                {
                    if(!journal.DatabaseForwardIntent||journal.Phase!="database_forward_intent")
                        throw new InvalidOperationException("C30_FORWARD_JOURNAL_NOT_AT_EXPECTED_BOUNDARY");
                    if(form.Artifact("php").Version!="8.5.13"||
                       PrerequisiteUpgradeVersionPolicy.CoreVersion(form.Artifact("apache").Version)!="2.4.72"||
                       form.Artifact("mariadb").Version!="11.4.14")
                        throw new InvalidOperationException("C30_NATIVE_TARGET_PROFILE_MISMATCH");
                    if(!VerifyFile(mariaMsi,form.Artifact("mariadb")))
                        throw new InvalidOperationException("C30_NATIVE_RESUME_MARIADB_PIN_OR_SIGNATURE_FAILED");
                    form._stagedArtifacts.Add("mariadb",new FileStream(mariaMsi,FileMode.Open,FileAccess.Read,FileShare.Read));
                }
            }

            _qaLeaseProbeRequired=true;
            _qaLeaseProbePassed=false;
            form._qaLastError=null;
            if(mode=="partial-stop")_qaFailAfterApacheStop=true;
            if(mode=="rollback-crash")_qaCrashBeforeDatabaseForwardIntent=true;
            if(mode=="crash-before-maria")_qaCrashAfterDatabaseForwardIntentBeforeMaria=true;
            if(mode=="resume-crash-after-maria")_qaCrashAfterMariaUpgradeBeforeJournalAdvance=true;

            form.Shown+=async (_,_) =>
            {
                try
                {
                    bool measureRecovery=mode is "rollback-resume" or "resume";
                    using var heartbeat=new System.Windows.Forms.Timer{Interval=100};
                    var watch=System.Diagnostics.Stopwatch.StartNew();
                    long lastTick=0,maxGapMs=0;
                    int heartbeatSamples=0;
                    heartbeat.Tick+=(_,_)=>{
                        long now=watch.ElapsedMilliseconds;
                        maxGapMs=Math.Max(maxGapMs,now-lastTick);lastTick=now;heartbeatSamples++;
                    };
                    if(measureRecovery)heartbeat.Start();
                    try { await form.RunAsync(); }
                    finally { heartbeat.Stop();maxGapMs=Math.Max(maxGapMs,watch.ElapsedMilliseconds-lastTick); }
                    if(mode=="partial-stop")
                    {
                        var stopped=PrerequisiteUpgradeTransaction.Read(root);
                        if(form._qaLastError is null||!form._qaLastError.Contains("QA_FAIL_AFTER_APACHE_STOP_BEFORE_MARIA")||
                            !form._qaLastError.Contains("PREREQUISITE_UPGRADE_FAILED_BEFORE_SNAPSHOT_SERVICES_RECOVERED")||
                            stopped is null||stopped.Phase!="rolled_back"||stopped.DatabaseForwardIntent||stopped.BackupManifestSha256 is not null||
                            form.ServiceStatus("SoknaApache")!="RUNNING"||form.ServiceStatus("SoknaMariaDB")!="RUNNING"||!_qaLeaseProbePassed)
                            throw new InvalidOperationException("C32_PARTIAL_STOP_COMPENSATION_NOT_PROVEN:"+form._qaLastError);
                        await form.ValidateHealthAsync(CancellationToken.None);
                        WriteQaReceipt(receipt,new{status="PASS_NATIVE_PARTIAL_STOP_COMPENSATION_WITHOUT_SNAPSHOT",
                            phase=stopped.Phase,backup_manifest_sha256=stopped.BackupManifestSha256,
                            database_forward_intent=stopped.DatabaseForwardIntent,services="RUNNING",
                            source_commit=Environment.GetEnvironmentVariable("GITHUB_SHA"),production_authorized=false});
                        exitCode=0;return;
                    }
                    // If the product failed before a crash point, retain the actual product error.
                    if(form._qaLastError is not null)
                        throw new InvalidOperationException("C30_NATIVE_RUNASYNC_FAILED",new InvalidOperationException(form._qaLastError));
                    if(measureRecovery&&(heartbeatSamples==0||maxGapMs>5000))
                        throw new InvalidOperationException($"1031_RECOVERY_UI_MESSAGE_LOOP_UNRESPONSIVE:samples={heartbeatSamples};gap_ms={maxGapMs}");
                    if(mode is "rollback-crash" or "crash-before-maria" or "resume-crash-after-maria")
                        throw new InvalidOperationException("C30_NATIVE_PROCESS_CRASH_FAILPOINT_NOT_REACHED:"+mode);
                    if(!_qaLeaseProbePassed)
                        throw new InvalidOperationException("C30_SHARED_MAINTENANCE_LEASE_PROBE_NOT_PASSED");
                    var journal=PrerequisiteUpgradeTransaction.Read(root)
                        ??throw new InvalidOperationException("C30_NATIVE_FINAL_JOURNAL_MISSING");
                    if(mode=="rollback-resume")
                    {
                        if(journal.Phase!="rolled_back"||journal.DatabaseForwardIntent||journal.BackupManifestSha256 is null)
                            throw new InvalidOperationException("C30_PRE_DATABASE_ROLLBACK_STATE_INVALID");
                        var nowPhp=form.CurrentVendorVersion("php");
                        var nowApache=form.CurrentVendorVersion("apache");
                        var nowMaria=form.CurrentVendorVersion("mariadb");
                        if(nowPhp!=originalPhp||nowApache!=originalApache||nowMaria!=originalMaria)
                            throw new InvalidOperationException("C30_PRE_DATABASE_ROLLBACK_VENDOR_VERSION_MISMATCH");
                        if(form.ServiceStatus("SoknaApache")!="RUNNING"||form.ServiceStatus("SoknaMariaDB")!="RUNNING"||
                           form.ServiceStatus("SoknaMaintenanceSupervisor")!="STOPPED")
                            throw new InvalidOperationException("C30_PRE_DATABASE_ROLLBACK_SERVICE_STATE_INVALID");
                        await form.ValidateHealthAsync(CancellationToken.None);
                        WriteQaReceipt(receipt,new
                        {
                            status="PASS_NATIVE_PRE_DATABASE_ROLLBACK_AFTER_PROCESS_RESTART",
                            phase=journal.Phase,database_forward_intent=journal.DatabaseForwardIntent,
                            backup_manifest_sha256=journal.BackupManifestSha256,
                            original_versions=new{php=originalPhp,apache=originalApache,mariadb=originalMaria},
                            restored_versions=new{php=nowPhp,apache=nowApache,mariadb=nowMaria},
                            service_state="RUNNING",maintenance_service_state="STOPPED",
                            shared_maintenance_lease_conflict_verified=_qaLeaseProbePassed,
                            recovery_ui_heartbeat_samples=heartbeatSamples,recovery_ui_max_gap_ms=maxGapMs,
                            source_commit=Environment.GetEnvironmentVariable("GITHUB_SHA"),production_authorized=false
                        });
                    }
                    else if(mode is "resume" or "normal")
                    {
                        if(journal.Phase!="committed"||!journal.DatabaseForwardIntent)
                            throw new InvalidOperationException("C30_FORWARD_RESUME_COMMIT_INVALID");
                        var php=form.CurrentVendorVersion("php");
                        var apache=form.CurrentVendorVersion("apache");
                        var maria=form.CurrentVendorVersion("mariadb");
                        if(php!="8.5.13"||PrerequisiteUpgradeVersionPolicy.CoreVersion(apache??"")!="2.4.72"||maria!="11.4.14")
                            throw new InvalidOperationException("C30_FORWARD_RESUME_TARGET_VERSION_MISMATCH");
                        if(form.ServiceStatus("SoknaApache")!="RUNNING"||form.ServiceStatus("SoknaMariaDB")!="RUNNING"||
                           form.ServiceStatus("SoknaMaintenanceSupervisor")!="STOPPED")
                            throw new InvalidOperationException("C30_FORWARD_RESUME_SERVICE_STATE_INVALID");
                        await form.ValidateHealthAsync(CancellationToken.None);
                        WriteQaReceipt(receipt,new
                        {
                            status=mode=="normal"?"PASS_NATIVE_UNINTERRUPTED_UPGRADE":"PASS_NATIVE_DATABASE_FORWARD_RESUME_AFTER_TWO_PROCESS_INTERRUPTS",
                            original_versions=new{php=journal.PhpOriginal,apache=journal.ApacheOriginal,mariadb=journal.MariaOriginal},
                            acquisition_contract_sha256=journal.AcquisitionContractSha256,
                            phase=journal.Phase,database_forward_intent=journal.DatabaseForwardIntent,
                            backup_manifest_sha256=journal.BackupManifestSha256,
                            versions=new{php,apache,mariadb=maria},
                            service_state="RUNNING",maintenance_service_state="STOPPED",
                            shared_maintenance_lease_conflict_verified=_qaLeaseProbePassed,
                            recovery_ui_heartbeat_samples=heartbeatSamples,recovery_ui_max_gap_ms=maxGapMs,
                            source_commit=Environment.GetEnvironmentVariable("GITHUB_SHA"),production_authorized=false
                        });
                    }
                    exitCode=0;
                }
                catch(Exception ex)
                {
                    try{File.WriteAllText(receipt+".error",ex.ToString(),new UTF8Encoding(false));}catch{}
                    exitCode=97;
                }
                finally
                {
                    foreach(var stream in form._stagedArtifacts.Values)stream.Dispose();
                    form._stagedArtifacts.Clear();
                    _qaLeaseProbeRequired=false;
                    form.Close();
                }
            };
            Application.Run(form);
            return exitCode;
        }
        catch(Exception ex)
        {
            if(receipt is not null)try{File.WriteAllText(receipt+".error",ex.ToString(),new UTF8Encoding(false));}catch{}
            return 97;
        }
        finally
        {
            if(form is not null)
            {
                foreach(var stream in form._stagedArtifacts.Values)stream.Dispose();
                form._stagedArtifacts.Clear();
                form.Dispose();
            }
            _qaLeaseProbeRequired=false;
        }
    }

    private static void WriteQaReceipt(string path,object value)
    {
        var bytes=JsonSerializer.SerializeToUtf8Bytes(value,new JsonSerializerOptions{WriteIndented=true});
        using var output=new FileStream(path,FileMode.Create,FileAccess.Write,FileShare.None,8192,FileOptions.WriteThrough);
        output.Write(bytes);output.Flush(true);
    }
}
