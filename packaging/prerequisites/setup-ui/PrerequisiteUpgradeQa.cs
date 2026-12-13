using System.Text;
using System.Text.Json;
using System.Windows.Forms;

namespace Sokna.Prerequisites.Setup;

internal sealed partial class MainForm
{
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
            int expectedArgs=mode=="resume"?3:6;
            if(args.Length!=expectedArgs)return 96;
            var root=Path.GetFullPath(args[0]);
            if(!root.StartsWith(temp+"\\",StringComparison.OrdinalIgnoreCase))return 96;
            if(!int.TryParse(args[1],out var port)||port is <1024 or >65535)return 96;
            string phpZip="",apacheZip="",mariaMsi="";
            if(mode=="resume")receipt=args[2];
            else
            {
                phpZip=Path.GetFullPath(args[2]);apacheZip=Path.GetFullPath(args[3]);mariaMsi=Path.GetFullPath(args[4]);receipt=args[5];
                foreach(var path in new[]{phpZip,apacheZip,mariaMsi})
                    if(!File.Exists(path)||!path.StartsWith(temp+"\\",StringComparison.OrdinalIgnoreCase))return 96;
            }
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
            if(mode!="resume")
            {
                plan=PrerequisiteInspection.Inspect(root);
                if(!plan.CanRepair||plan.RetainedServiceRecovery||plan.Apache.Status!="registered"||plan.Maria.Status!="registered")
                    throw new InvalidOperationException("C29_NATIVE_UPGRADE_FIXTURE_NOT_ADMITTED");
                if(form.ServiceStatus("SoknaApache")!="RUNNING"||form.ServiceStatus("SoknaMariaDB")!="RUNNING")
                    throw new InvalidOperationException("C29_NATIVE_UPGRADE_FIXTURE_SERVICES_NOT_RUNNING");
                originalPhp=form.CurrentVendorVersion("php")??throw new InvalidOperationException("C29_NATIVE_OLD_PHP_VERSION_MISSING");
                originalApache=form.CurrentVendorVersion("apache")??throw new InvalidOperationException("C29_NATIVE_OLD_APACHE_VERSION_MISSING");
                originalMaria=form.CurrentVendorVersion("mariadb")??throw new InvalidOperationException("C29_NATIVE_OLD_MARIADB_VERSION_MISSING");
                if(form.Artifact("php").Version!="8.5.13"||
                   PrerequisiteUpgradeVersionPolicy.CoreVersion(form.Artifact("apache").Version)!="2.4.72"||
                   form.Artifact("mariadb").Version!="11.4.14")
                    throw new InvalidOperationException("C29_NATIVE_TARGET_PROFILE_MISMATCH");
                foreach(var pair in new[]{("php",phpZip),("apache",apacheZip),("mariadb",mariaMsi)})
                {
                    var artifact=form.Artifact(pair.Item1);
                    if(!VerifyFile(pair.Item2,artifact))
                        throw new InvalidOperationException("C29_NATIVE_TARGET_INPUT_PIN_OR_SIGNATURE_FAILED:"+pair.Item1);
                    form._stagedArtifacts.Add(pair.Item1,new FileStream(pair.Item2,FileMode.Open,FileAccess.Read,FileShare.Read));
                }
                form._observed=plan;
            }
            else
            {
                var journal=PrerequisiteUpgradeTransaction.Read(root)
                    ??throw new InvalidOperationException("C29_NATIVE_FORWARD_JOURNAL_MISSING");
                if(!journal.DatabaseForwardIntent||journal.Phase!="database_forward_intent")
                    throw new InvalidOperationException("C29_NATIVE_FORWARD_JOURNAL_NOT_AT_EXPECTED_BOUNDARY");
                if(form.Artifact("php").Version!="8.5.13"||
                   PrerequisiteUpgradeVersionPolicy.CoreVersion(form.Artifact("apache").Version)!="2.4.72"||
                   form.Artifact("mariadb").Version!="11.4.14")
                    throw new InvalidOperationException("C29_NATIVE_TARGET_PROFILE_MISMATCH");
            }

            form.StartLog(OperationMode.Repair);
            form.Shown+=async (_,_) =>
            {
                try
                {
                    if(mode=="rollback")
                    {
                        _qaFailBeforeDatabaseForwardIntent=true;
                        try
                        {
                            await form.UpgradeExistingAsync(plan!,CancellationToken.None);
                            throw new InvalidOperationException("C29_PRE_DATABASE_FAILURE_INJECTION_NOT_REACHED");
                        }
                        catch(InvalidOperationException ex) when(ex.Message=="PREREQUISITE_UPGRADE_FAILED_AND_ROLLED_BACK"){}
                        var journal=PrerequisiteUpgradeTransaction.Read(root)
                            ??throw new InvalidOperationException("C29_ROLLBACK_JOURNAL_MISSING");
                        if(journal.Phase!="rolled_back"||journal.DatabaseForwardIntent||journal.BackupManifestSha256 is null)
                            throw new InvalidOperationException("C29_PRE_DATABASE_ROLLBACK_STATE_INVALID");
                        var nowPhp=form.CurrentVendorVersion("php");
                        var nowApache=form.CurrentVendorVersion("apache");
                        var nowMaria=form.CurrentVendorVersion("mariadb");
                        if(nowPhp!=originalPhp||nowApache!=originalApache||nowMaria!=originalMaria)
                            throw new InvalidOperationException("C29_PRE_DATABASE_ROLLBACK_VENDOR_VERSION_MISMATCH");
                        if(form.ServiceStatus("SoknaApache")!="RUNNING"||form.ServiceStatus("SoknaMariaDB")!="RUNNING")
                            throw new InvalidOperationException("C29_PRE_DATABASE_ROLLBACK_SERVICE_STATE_INVALID");
                        await form.ValidateHealthAsync(CancellationToken.None);
                        WriteQaReceipt(receipt,new
                        {
                            status="PASS_NATIVE_PRE_DATABASE_ROLLBACK",
                            phase=journal.Phase,
                            database_forward_intent=journal.DatabaseForwardIntent,
                            backup_manifest_sha256=journal.BackupManifestSha256,
                            original_versions=new{php=originalPhp,apache=originalApache,mariadb=originalMaria},
                            restored_versions=new{php=nowPhp,apache=nowApache,mariadb=nowMaria},
                            service_state="RUNNING",
                            source_commit=Environment.GetEnvironmentVariable("GITHUB_SHA"),
                            production_authorized=false
                        });
                    }
                    else if(mode=="crash")
                    {
                        _qaCrashAfterMariaUpgradeBeforeJournalAdvance=true;
                        await form.UpgradeExistingAsync(plan!,CancellationToken.None);
                        throw new InvalidOperationException("C29_DATABASE_FORWARD_CRASH_INJECTION_NOT_REACHED");
                    }
                    else if(mode=="resume")
                    {
                        var journal=PrerequisiteUpgradeTransaction.Read(root)
                            ??throw new InvalidOperationException("C29_FORWARD_RESUME_JOURNAL_MISSING");
                        await form.ResumeForwardUpgradeAsync(journal,CancellationToken.None);
                        var committed=PrerequisiteUpgradeTransaction.Read(root)
                            ??throw new InvalidOperationException("C29_FORWARD_RESUME_COMMITTED_JOURNAL_MISSING");
                        if(committed.Phase!="committed"||!committed.DatabaseForwardIntent)
                            throw new InvalidOperationException("C29_FORWARD_RESUME_COMMIT_INVALID");
                        var php=form.CurrentVendorVersion("php");
                        var apache=form.CurrentVendorVersion("apache");
                        var maria=form.CurrentVendorVersion("mariadb");
                        if(php!="8.5.13"||PrerequisiteUpgradeVersionPolicy.CoreVersion(apache??"")!="2.4.72"||maria!="11.4.14")
                            throw new InvalidOperationException("C29_FORWARD_RESUME_TARGET_VERSION_MISMATCH");
                        if(form.ServiceStatus("SoknaApache")!="RUNNING"||form.ServiceStatus("SoknaMariaDB")!="RUNNING")
                            throw new InvalidOperationException("C29_FORWARD_RESUME_SERVICE_STATE_INVALID");
                        await form.ValidateHealthAsync(CancellationToken.None);
                        WriteQaReceipt(receipt,new
                        {
                            status="PASS_NATIVE_DATABASE_FORWARD_RESUME",
                            phase=committed.Phase,
                            database_forward_intent=committed.DatabaseForwardIntent,
                            backup_manifest_sha256=committed.BackupManifestSha256,
                            versions=new{php,apache,mariadb=maria},
                            service_state="RUNNING",
                            source_commit=Environment.GetEnvironmentVariable("GITHUB_SHA"),
                            production_authorized=false
                        });
                    }
                    else throw new InvalidOperationException("C29_NATIVE_UPGRADE_QA_MODE_INVALID");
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
        }
    }

    private static void WriteQaReceipt(string path,object value)
    {
        var bytes=JsonSerializer.SerializeToUtf8Bytes(value,new JsonSerializerOptions{WriteIndented=true});
        using var output=new FileStream(path,FileMode.Create,FileAccess.Write,FileShare.None,8192,FileOptions.WriteThrough);
        output.Write(bytes);output.Flush(true);
    }
}
