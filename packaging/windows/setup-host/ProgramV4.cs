using System.Diagnostics;
using Sokna.WindowsServices;
using System.Security.Cryptography;
using System.Security.AccessControl;
using System.Security.Principal;
using System.Text.Json;
using System.Text.RegularExpressions;

namespace Sokna.SetupHost;

internal sealed class SetupPlanV3
{
    public string format { get; set; } = "";
    public int schema_version { get; set; }
    public string transaction_id { get; set; } = "";
    public string correlation_id { get; set; } = "";
    public string setup_session_id { get; set; } = "";
    public string mode { get; set; } = "";
    public string shell_root { get; set; } = "";
    public string install_root { get; set; } = "";
    public string data_root { get; set; } = "";
    public string print_data_root { get; set; } = "";
    public string package_version { get; set; } = "";
    public List<ComponentPlanV3> components { get; set; } = [];
}
internal sealed class ComponentPlanV3
{
    public string component_id { get; set; } = "";
    public bool primary { get; set; }
    public string current_version { get; set; } = "";
    public string target_version { get; set; } = "";
    public string health { get; set; } = "";
    public string update_state { get; set; } = "";
    public string action { get; set; } = "";
    public string reason { get; set; } = "";
    public string installed_sha256 { get; set; } = "";
    public string target_sha256 { get; set; } = "";
    public string service_name { get; set; } = "";
    public string transaction_group { get; set; } = "";
}

internal static class ProgramV4
{
    private static readonly JsonSerializerOptions Json = new() { PropertyNameCaseInsensitive = false, WriteIndented = true };
    private static string systemDir = "";
    private static SetupPlanV3? activePlan;

    public static int Main(string[] args)
    {
        try
        {
            if (!OperatingSystem.IsWindows()) return FailConsole("این برنامه فقط روی ویندوز قابل اجرا است.", 2);
            if (args.Length == 1 && args[0].Equals("--pairing-self-test", StringComparison.OrdinalIgnoreCase))
            {
                // The csproj StartupObject is ProgramV4. Running a Pairing
                // self-test must NOT fall through to setup plan parsing.
                try
                {
                    PairingClient.SelfTest();
                    Console.WriteLine("SOKNA Setup Host v4 pairing self-test PASS");
                    return 0;
                }
                catch (Exception error)
                {
                    // ASCII diagnostic only: never log a pairing code/secret.
                    Console.Error.WriteLine("PAIRING_SELF_TEST_FAILED type=" + error.GetType().Name +
                        " reason=" + (error.Message.StartsWith("pairing_selftest_", StringComparison.Ordinal)
                            ? error.Message : "unexpected_pairing_exception"));
                    return 2;
                }
            }
            if (args.Length == 1 && args[0].Equals("--host-self-test", StringComparison.OrdinalIgnoreCase)) { SelfTest(); Console.WriteLine("SOKNA Setup Host v4 self-test PASS"); return 0; }
            if (args.Length == 1 && args[0] == "--admission-self-test") { InstallationAdmission.SelfTest(); Console.WriteLine("SOKNA Setup Host admission self-test PASS"); return 0; }
            if ((args.Length is 3 or 4) && args[0] == "--inspect-installation" && (args[2] is "discover" or "admit" or "admit-shell"))
                return InspectInstallation(args[1], args[2], args.Length == 4 ? args[3] : null);
            if (args.Length == 2 && args[0] == "--restore-install-state") return RestoreInitialState(args[1]);
            if (args.Length == 2 && args[0] == "--reconcile-install-commit") return ReconcileInitialCommit(args[1]);
            if (args.Length == 2 && args[0] == "--rollback-interrupted-initial-install") return RollbackInterruptedInitialInstall(args[1]);
            var sourcePlanPath = ReadPlanArgument(args);
            var plan = LoadAndValidate(sourcePlanPath, out var sourcePlanBytes);
            activePlan = plan;
            // Do not create a transaction directory on a guessed data root.
            using var operation = WindowsOperationGate.Acquire();
            VerifyNoLifecycleOrphan();
            var admission = InstallationAdmission.CheckTargetVersion(InstallationAdmission.Inspect(plan.install_root), plan.package_version);
            if (!admission.Allowed) throw new HostPlanException(admission.Message);
            try { InstallationAdmission.AssertOperationalRoots(admission); }
            catch (InvalidOperationException e) { throw new HostPlanException(InstallationAdmission.Explain(e.Message)); }
            if (!string.Equals(InstallationAdmission.Canonical(plan.data_root), admission.DataRoot, StringComparison.OrdinalIgnoreCase))
                throw new HostPlanException(InstallationAdmission.Explain("INSTALL_DATA_ROOT_CONFLICT"));
            if (!string.Equals(InstallationAdmission.Canonical(plan.print_data_root), admission.PrintDataRoot, StringComparison.OrdinalIgnoreCase))
                throw new HostPlanException(InstallationAdmission.Explain("INSTALL_PRINT_DATA_ROOT_CONFLICT"));
            if (!string.Equals(InstallationAdmission.Canonical(plan.shell_root), InstallationAdmission.Canonical(AppContext.BaseDirectory), StringComparison.OrdinalIgnoreCase))
                throw new HostPlanException("مسیر بسته با Host اجراشده یکسان نیست.");
            if (!admission.Existing)
                CreatePrivateDataRoot(admission.DataRoot);
            var transactionDirectory = Path.Combine(plan.data_root, "Installer", "logs", plan.transaction_id);
            // A new operation may not overwrite a previous transaction's plan,
            // snapshots or receipt. Protect the directory before privileged I/O.
            CreatePrivateTransaction(transactionDirectory);
            systemDir = transactionDirectory;
            CopyBootstrapEvidence(sourcePlanPath, sourcePlanBytes, plan);
            Event("setup_host_started", "started", new { process_id = Environment.ProcessId, mode = plan.mode, package_version = plan.package_version });
            // Recheck the existing gates before launching the lifecycle.
            WindowsOperationGate.AssertNoDisaster(plan.data_root);
            WindowsOperationGate.AssertNoPairing(plan.data_root);
            VerifyPackage(plan);
            Event("package_identity_verified", "completed", new { package_version = plan.package_version });
            return RunPowerShell(plan);
        }
        catch (HostPlanException e)
        {
            EventBestEffort("preflight_blocked", "blocked", new { error = Redact(e.Message) });
            WriteResultBestEffort("failed", e.Message, "—", "Preflight", false, false, 64);
            return FailConsole(e.Message, 64);
        }
        catch (Exception e)
        {
            EventBestEffort("setup_failed", "failed", new { error = Redact(e.Message), exception = e.GetType().Name });
            WriteResultBestEffort("failed", e.Message, "—", "Setup Host", false, false, 2);
            return FailConsole("عملیات سرویس‌های سکنا کامل نشد: " + e.Message, 2);
        }
    }

    private static int RestoreInitialState(string selected)
    {
        using var operation = WindowsOperationGate.Acquire();
        var admission = InstallationAdmission.Inspect(selected, true, false);
        if (admission.Code != "INSTALL_STATE_RECOVERABLE" ||
            !string.Equals(InstallationAdmission.Canonical(selected), admission.InstallRoot, StringComparison.OrdinalIgnoreCase))
            throw new HostPlanException(InstallationAdmission.Explain(admission.Code));
        VerifyNoLifecycleOrphan();
        var proof = InstallationAdmission.ProveMissingInitialState(admission.InstallRoot, admission.DataRoot);
        if (proof.Paired)
        {
            VerifyLivePairing(proof);
            var rechecked = InstallationAdmission.ProveMissingInitialState(admission.InstallRoot, admission.DataRoot);
            if (!rechecked.Paired || rechecked.WitnessSha != proof.WitnessSha || !rechecked.Bytes.SequenceEqual(proof.Bytes))
                throw new HostPlanException("PAIRING_CONFIRMED_WITNESS_CHANGED");
        }
        // Only create the missing marker, never replace a current one.
        // The private transaction and exact plan/commit/SCM evidence are
        // independently revalidated above under the existing operation mutex.
        WriteResultAtomically(proof.Path, proof.Bytes, mustBeNew: true);
        if (!File.ReadAllBytes(proof.Path).SequenceEqual(proof.Bytes))
            throw new HostPlanException("INSTALL_INITIAL_STATE_READBACK_FAILED");
        var verified = InstallationAdmission.Inspect(proof.InstallRoot, true, true);
        if (!verified.Allowed || !verified.Existing || verified.Paired != proof.Paired ||
            !string.Equals(verified.DataRoot, proof.DataRoot, StringComparison.OrdinalIgnoreCase) ||
            !string.Equals(verified.PrintDataRoot, InstallationAdmission.ResolvePrintDataRoot(proof.DataRoot), StringComparison.OrdinalIgnoreCase))
            throw new HostPlanException("INSTALL_INITIAL_STATE_READBACK_FAILED");
        InstallationAdmission.AssertOperationalRoots(verified);
        return 0;
    }

    private static int RollbackInterruptedInitialInstall(string selected)
    {
        using var operation = WindowsOperationGate.Acquire();
        VerifyNoLifecycleOrphan();
        var admission = InstallationAdmission.Inspect(selected, true, false);
        bool retainedPrint = admission.Code == "INSTALL_RETAINED_PRINT_ROLLBACK_AVAILABLE";
        bool retainedMaintenance = admission.Code == "INSTALL_RETAINED_MAINTENANCE_ROLLBACK_AVAILABLE";
        bool retained = retainedPrint || retainedMaintenance || admission.Code == "INSTALL_RETAINED_RUNTIME_ROLLBACK_AVAILABLE";
        if ((!retained && admission.Code != "INSTALL_INITIAL_ROLLBACK_AVAILABLE") ||
            !string.Equals(InstallationAdmission.Canonical(selected), admission.InstallRoot, StringComparison.OrdinalIgnoreCase))
            throw new HostPlanException(InstallationAdmission.Explain(admission.Code));
        // Re-prove all absence, payload, tree and SCM evidence under the gate.
        var proof = retained ? InstallationAdmission.ProveRetainedRuntimeCut(admission.InstallRoot, admission.DataRoot,
            forwardPrint: retainedMaintenance, maintenanceCut: retainedMaintenance) : InstallationAdmission.ProveInitialCut(admission.InstallRoot, admission.DataRoot);
        var txdir = Path.GetDirectoryName(proof.PlanPath)!;
        _ = RunInterruptedCoreRecovery(proof, retained && !retainedPrint && !retainedMaintenance, retainedPrint, retainedMaintenance, false);
        var result = InstallationAdmission.Inspect(proof.InstallRoot, true, true);
        if (!result.Allowed || result.Existing != retained || result.Paired != retained ||
            !string.Equals(result.DataRoot, proof.DataRoot, StringComparison.OrdinalIgnoreCase) ||
            !string.Equals(result.PrintDataRoot, InstallationAdmission.ResolvePrintDataRoot(proof.DataRoot), StringComparison.OrdinalIgnoreCase) ||
            !File.Exists(Path.Combine(txdir, "initial-rollback-reconciled.json")))
            throw new HostPlanException("INITIAL_CUT_ROLLBACK_READBACK_FAILED");
        return 0;
    }

    private static string RunInterruptedCoreRecovery(InstallationAdmission.InitialCutProof proof,
        bool retainedRuntime, bool retainedPrint, bool retainedMaintenance, bool forwardMaintenance)
    {
        var txdir = Path.GetDirectoryName(proof.PlanPath)!;
        var request = Path.Combine(txdir, "initial-rollback-request-" + Guid.NewGuid().ToString("N") + ".json");
        var bytes = JsonSerializer.SerializeToUtf8Bytes(new
        {
            format = "sokna-windows-initial-cut-request-v1", transaction_id = proof.Transaction, correlation_id = proof.Correlation,
            plan_sha256 = proof.PlanSha, core_sha256 = proof.CoreSha, core_intent_sha256 = proof.CoreIntentSha,
            wrapper_intent_sha256 = proof.WrapperIntentSha, snapshots = proof.Snapshots, stages = proof.Stages,
            retained_runtime = retainedRuntime, retained_print = retainedPrint, retained_maintenance = retainedMaintenance, maintenance_forward = forwardMaintenance
        }, Json);
        var sha = Convert.ToHexStringLower(SHA256.HashData(bytes));
        WriteResultAtomically(request, bytes, mustBeNew: true);
        if (!File.ReadAllBytes(request).SequenceEqual(bytes)) throw new HostPlanException("INITIAL_CUT_REQUEST_READBACK_FAILED");
        var script = Path.Combine(proof.InstallRoot, "setup-windows-components-core-v5.ps1");
        if (Convert.ToHexStringLower(SHA256.HashData(File.ReadAllBytes(script))) != proof.CoreSha)
            throw new HostPlanException("INITIAL_CUT_CORE_CHANGED");
        var powershell = Path.Combine(Environment.GetFolderPath(Environment.SpecialFolder.System), "WindowsPowerShell", "v1.0", "powershell.exe");
        var psi = new ProcessStartInfo(powershell) { UseShellExecute = false, CreateNoWindow = true,
            RedirectStandardOutput = true, RedirectStandardError = true, WorkingDirectory = proof.InstallRoot };
        psi.Environment["PSModulePath"] = Path.Combine(Path.GetDirectoryName(powershell)!, "Modules");
        foreach (var a in new[] { "-NoProfile", "-NonInteractive", "-ExecutionPolicy", "Bypass", "-File", script,
            "-PlanFile", proof.PlanPath, "-RecoveryRequest", request, "-RecoveryRequestSha", sha }) psi.ArgumentList.Add(a);
        using var process = Process.Start(psi) ?? throw new HostPlanException("INITIAL_CUT_CORE_START_FAILED");
        var output = process.StandardOutput.ReadToEndAsync(); var error = process.StandardError.ReadToEndAsync();
        if (!process.WaitForExit(300000))
        {
            // Do not release an active privileged writer as though rollback
            // were complete. Preserve intent; the next attempt must re-prove.
            try { process.Kill(true); process.WaitForExit(15000); } catch { }
            throw new HostPlanException("INITIAL_CUT_ROLLBACK_TIMEOUT");
        }
        Task.WaitAll(output, error);
        var expected = forwardMaintenance ? "RETAINED_MAINTENANCE_RECOVERY_VERIFIED" : "INITIAL_CUT_ROLLBACK_VERIFIED";
        if (process.ExitCode != 0 || !output.Result.Split('\n').Any(x => x.Trim() == expected))
        {
            var code = Regex.Match(error.Result, @"\b(?:INITIAL_CUT|RETAINED_RUNTIME|RETAINED_PRINT|RETAINED_MAINTENANCE)_[A-Z_]{1,60}\b").Value;
            if (code.Length == 0) code = "INITIAL_CUT_ROLLBACK_UNVERIFIED";
            // Separate, immutable diagnostic; never replace the original transaction evidence.
            WriteResultAtomically(Path.Combine(txdir, "initial-rollback-diagnostic-" + Guid.NewGuid().ToString("N") + ".json"),
                JsonSerializer.SerializeToUtf8Bytes(new {
                    format = "sokna-windows-initial-cut-diagnostic-v1", transaction_id = proof.Transaction,
                    request_sha256 = sha, code, exit_code = process.ExitCode
                }, Json), mustBeNew: true);
            throw new HostPlanException(code);
        }
        return sha;
    }

    private static int ReconcileInitialCommit(string selected)
    {
        using var operation = WindowsOperationGate.Acquire();
        var admission = InstallationAdmission.Inspect(selected, true, false);
        if (admission.Code is "INSTALL_RETAINED_PRINT_FORWARD_AVAILABLE" or "INSTALL_RETAINED_MAINTENANCE_FORWARD_AVAILABLE")
        {
            if (!string.Equals(InstallationAdmission.Canonical(selected), admission.InstallRoot, StringComparison.OrdinalIgnoreCase))
                throw new HostPlanException("INSTALL_RETAINED_PREFIX_ROOT_MISMATCH");
            VerifyNoLifecycleOrphan();
            bool maintenance = admission.Code == "INSTALL_RETAINED_MAINTENANCE_FORWARD_AVAILABLE";
            var prefix = InstallationAdmission.ProveRetainedRuntimeCut(admission.InstallRoot, admission.DataRoot, forwardPrint: true,
                maintenanceCut: maintenance, forwardMaintenance: maintenance);
            return ReconcileRetainedPrintPrefix(prefix, maintenance);
        }
        if (admission.Code != "INSTALL_COMMIT_RECONCILABLE" ||
            !string.Equals(InstallationAdmission.Canonical(selected), admission.InstallRoot, StringComparison.OrdinalIgnoreCase))
            throw new HostPlanException(InstallationAdmission.Explain(admission.Code));
        VerifyNoLifecycleOrphan();
        var proof = InstallationAdmission.ProveMissingInitialState(admission.InstallRoot, admission.DataRoot, reconcileCommit: true);
        // Keep the original result, state and all event bytes untouched.
        // This is a new observation of a committed transaction, NOT a
        // manufactured exit code for the interrupted original Host.
        var receipt = Path.Combine(proof.DataRoot, "Installer", "logs", proof.Transaction, "host-reconciled.json");
        var bytes = JsonSerializer.SerializeToUtf8Bytes(new
        {
            format = "sokna-windows-host-reconciled-v1",
            transaction_id = proof.Transaction, correlation_id = proof.Correlation,
            plan_sha256 = proof.PlanSha, result_sha256 = proof.ResultSha,
            state_sha256 = Convert.ToHexStringLower(SHA256.HashData(proof.Bytes)),
            receipt_verified = true, original_host_exit_unknown = true,
            reconciled_at_utc = DateTimeOffset.UtcNow.ToString("O")
        }, Json);
        WriteResultAtomically(receipt, bytes, mustBeNew: true);
        if (!File.ReadAllBytes(receipt).SequenceEqual(bytes))
            throw new HostPlanException("INSTALL_COMMIT_RECONCILIATION_READBACK_FAILED");
        var verified = InstallationAdmission.Inspect(proof.InstallRoot, true, true);
        if (!verified.Allowed || !verified.Existing || verified.Paired != proof.Paired ||
            !File.ReadAllBytes(proof.Path).SequenceEqual(proof.Bytes))
            throw new HostPlanException("INSTALL_COMMIT_RECONCILIATION_READBACK_FAILED");
        return 0;
    }

    private static int ReconcileRetainedPrintPrefix(InstallationAdmission.InitialCutProof proof, bool maintenance = false)
    {
        // Use the existing operation gate and exact read-only proof. The
        // new Print binary may already have processed queue records, so
        // neither rollback nor reactivation is performed here.
        var dir = Path.GetDirectoryName(proof.PlanPath)!;
        string? maintenanceRequestSha = maintenance ? RunInterruptedCoreRecovery(proof, false, false, true, true) : null;
        if (maintenance)
        {
            using var md = JsonDocument.Parse(File.ReadAllBytes(Path.Combine(dir, "maintenance-recovery-reconciled.json")));
            var row = md.RootElement;
            string Read(string key) => row.GetProperty(key).GetString() ?? "";
            if (Read("format") != "sokna-windows-retained-maintenance-recovery-v1" ||
                Read("transaction_id") != proof.Transaction || Read("correlation_id") != proof.Correlation ||
                Read("plan_sha256") != proof.PlanSha || Read("request_sha256") != maintenanceRequestSha ||
                Read("snapshot_sha256") != proof.Snapshots.Single(x => x.id == "maintenance").snapshot_sha256 ||
                Read("copy_intent_sha256") != proof.Stages.Single(x => x.intent_name == "maintenance-copy-intent.json").intent_sha256 ||
                row.GetProperty("forward").ValueKind != JsonValueKind.True)
                throw new HostPlanException("RETAINED_MAINTENANCE_RECEIPT_UNVERIFIED");
        }
        var powershell = Path.Combine(Environment.GetFolderPath(Environment.SpecialFolder.System), "WindowsPowerShell", "v1.0", "powershell.exe");
        var psi = new ProcessStartInfo(powershell) { UseShellExecute = false, CreateNoWindow = true,
            RedirectStandardOutput = true, RedirectStandardError = true };
        psi.Environment["PSModulePath"] = Path.Combine(Path.GetDirectoryName(powershell)!, "Modules");
        const string verify = """
$ErrorActionPreference='Stop'
$s=Get-CimInstance Win32_Service -Filter "Name='SoknaPrintWorker'"
if($null-eq$s-or$s.State-ne'Running'-or[int]$s.ProcessId-le0){throw 'RETAINED_PRINT_NOT_RUNNING'}
$p=Get-Process -Id ([int]$s.ProcessId) -ErrorAction Stop
$expected=[IO.Path]::Combine($env:SOKNA_PREFIX_INSTALL,'PrintAgent\Service\Sokna.PrintAgent.Service.exe')
if(-not[string]::Equals([IO.Path]::GetFullPath($p.Path),[IO.Path]::GetFullPath($expected),[StringComparison]::OrdinalIgnoreCase)){throw 'RETAINED_PRINT_PROCESS_IDENTITY'}
if($env:SOKNA_MAINTENANCE_PREFIX-eq'1'){
 $m=Get-CimInstance Win32_Service -Filter "Name='SoknaMaintenanceSupervisor'"
 if($null-eq$m-or$m.State-ne'Running'-or[int]$m.ProcessId-le0){throw 'RETAINED_MAINTENANCE_NOT_RUNNING'}
 $mp=Get-Process -Id ([int]$m.ProcessId) -ErrorAction Stop
 $me=[IO.Path]::Combine($env:SOKNA_PREFIX_INSTALL,'Maintenance\App\SoknaMaintenanceSupervisor.exe')
 if(-not[string]::Equals([IO.Path]::GetFullPath($mp.Path),[IO.Path]::GetFullPath($me),[StringComparison]::OrdinalIgnoreCase)){throw 'RETAINED_MAINTENANCE_PROCESS_IDENTITY'}
}
'PRINT_PREFIX_VERIFIED'
""";
        psi.Environment["SOKNA_PREFIX_INSTALL"] = proof.InstallRoot;
        psi.Environment["SOKNA_MAINTENANCE_PREFIX"] = maintenance ? "1" : "0";
        foreach (var a in new[] { "-NoProfile", "-NonInteractive", "-Command", verify }) psi.ArgumentList.Add(a);
        using var process = Process.Start(psi) ?? throw new HostPlanException("INSTALL_RETAINED_PREFIX_PROCESS_UNVERIFIED");
        var output = process.StandardOutput.ReadToEndAsync(); var error = process.StandardError.ReadToEndAsync();
        if (!process.WaitForExit(30000))
        {
            try { process.Kill(true); process.WaitForExit(5000); } catch { }
            throw new HostPlanException("INSTALL_RETAINED_PREFIX_PROCESS_UNVERIFIED");
        }
        Task.WaitAll(output, error);
        if (process.ExitCode != 0 || output.Result.Trim() != "PRINT_PREFIX_VERIFIED")
            throw new HostPlanException("INSTALL_RETAINED_PREFIX_PROCESS_UNVERIFIED");
        string Hash(string rel) => Convert.ToHexStringLower(SHA256.HashData(File.ReadAllBytes(Path.Combine(dir, rel))));
        var previous = Hash(@"rollback\windows-services-state.before.json");
        var statePath = Path.Combine(proof.DataRoot, "setup", "windows-services-state.json");
        if (Convert.ToHexStringLower(SHA256.HashData(File.ReadAllBytes(statePath))) != previous)
            throw new HostPlanException("INSTALL_RETAINED_PREFIX_STATE_CHANGED");
        var bytes = JsonSerializer.SerializeToUtf8Bytes(new
        {
            format = "sokna-windows-retained-prefix-reconciled-v1",
            transaction_id = proof.Transaction, correlation_id = proof.Correlation, plan_sha256 = proof.PlanSha,
            core_intent_sha256 = proof.CoreIntentSha, wrapper_intent_sha256 = proof.WrapperIntentSha,
            prior_state_sha256 = previous, snapshot_sha256 = proof.Snapshots.Single(x => x.id == "print-agent").snapshot_sha256,
            intent_sha256 = proof.Stages.Single(x => x.intent_name == "retained-print-cut-intent.json").intent_sha256,
            activation_sha256 = proof.Stages.Single(x => x.intent_name == "print-registration-intent.json").intent_sha256,
            events_sha256 = Hash("system-events.jsonl"),
            maintenance_snapshot_sha256 = maintenance ? Hash(@"rollback\maintenance.snapshot.json") : null,
            maintenance_copy_sha256 = maintenance ? Hash("maintenance-copy-intent.json") : null,
            maintenance_activation_sha256 = maintenance ? Hash("maintenance-registration-intent.json") : null,
            maintenance_recovery_sha256 = maintenance ? Hash("maintenance-recovery-reconciled.json") : null,
            retained_component = maintenance ? "maintenance" : "print-agent", maintenance_mode = maintenance ? "forward" : null, remaining_upgrade_required = true,
            original_host_exit_unknown = true, reconciled_at_utc = DateTimeOffset.UtcNow.ToString("O")
        }, Json);
        var receipt = Path.Combine(dir, "retained-prefix-reconciled.json");
        WriteResultAtomically(receipt, bytes, mustBeNew: true);
        if (!File.ReadAllBytes(receipt).SequenceEqual(bytes))
            throw new HostPlanException("INSTALL_RETAINED_PREFIX_READBACK_FAILED");
        var result = InstallationAdmission.Inspect(proof.InstallRoot, true, true);
        if (!result.Allowed || !result.Existing || result.Paired != true ||
            Convert.ToHexStringLower(SHA256.HashData(File.ReadAllBytes(statePath))) != previous)
            throw new HostPlanException("INSTALL_RETAINED_PREFIX_READBACK_FAILED");
        return 0;
    }

    private static void VerifyNoLifecycleOrphan()
    {
        // A killed Host releases the mutex but its PS descendants may remain.
        // Refuse rather than killing an unknown process or racing its writes.
        var powershell = Path.Combine(Environment.GetFolderPath(Environment.SpecialFolder.System), "WindowsPowerShell", "v1.0", "powershell.exe");
        var psi = new ProcessStartInfo(powershell) { UseShellExecute = false, CreateNoWindow = true,
            RedirectStandardOutput = true, RedirectStandardError = true };
        psi.Environment["PSModulePath"] = Path.Combine(Path.GetDirectoryName(powershell)!, "Modules");
        const string command = """
$ErrorActionPreference='Stop'
$names=@('setup-windows-components-v4.ps1','setup-windows-components-core-v5.ps1','queue-local-slot-adoption-r8.ps1','recover-retained-windows-services.ps1','pair-windows-services.ps1')
foreach($p in @(Get-CimInstance Win32_Process -Filter "Name='powershell.exe' OR Name='pwsh.exe'" -ErrorAction Stop)){
 if([int]$p.ProcessId-eq$PID){continue}
 if(-not$p.CommandLine){throw 'LIFECYCLE_PROCESS_IDENTITY_UNVERIFIED'}
 foreach($name in $names){if(([string]$p.CommandLine).IndexOf($name,[StringComparison]::OrdinalIgnoreCase)-ge0){throw 'LIFECYCLE_PROCESS_STILL_ACTIVE'}}
}
'NO_LIFECYCLE_ORPHAN'
""";
        foreach (var a in new[] { "-NoProfile", "-NonInteractive", "-Command", command }) psi.ArgumentList.Add(a);
        using var p = Process.Start(psi) ?? throw new HostPlanException("LIFECYCLE_PROCESS_IDENTITY_UNVERIFIED");
        var output = p.StandardOutput.ReadToEndAsync();
        var error = p.StandardError.ReadToEndAsync();
        if (!p.WaitForExit(30000))
        {
            try { p.Kill(true); p.WaitForExit(5000); } catch { }
            throw new HostPlanException("LIFECYCLE_PROCESS_IDENTITY_UNVERIFIED");
        }
        Task.WaitAll(output, error);
        if (p.ExitCode != 0 || output.Result.Trim() != "NO_LIFECYCLE_ORPHAN")
            throw new HostPlanException("LIFECYCLE_PROCESS_STILL_ACTIVE_OR_UNVERIFIED");
    }

    private static void VerifyLivePairing(InstallationAdmission.InitialStateProof proof)
    {
        // The script's exact payload hash and protected path have already
        // been checked by ProveMissingInitialState. Use its existing DPAPI
        // and authenticated read-only probe, under this Host's operation gate.
        var powershell = Path.Combine(Environment.GetFolderPath(Environment.SpecialFolder.System), "WindowsPowerShell", "v1.0", "powershell.exe");
        var script = Path.Combine(proof.InstallRoot, "pair-windows-services.ps1");
        var psi = new ProcessStartInfo(powershell) { UseShellExecute = false, CreateNoWindow = true,
            RedirectStandardOutput = true, RedirectStandardError = true, WorkingDirectory = proof.InstallRoot };
        foreach (var a in new[] { "-NoProfile", "-NonInteractive", "-ExecutionPolicy", "Bypass", "-File", script,
            "-VerifyConfirmedState", "-VerifyInstallRoot", proof.InstallRoot, "-VerifyDataRoot", proof.DataRoot,
            "-VerifyPrintDataRoot", InstallationAdmission.ResolvePrintDataRoot(proof.DataRoot),
            "-VerifyWitnessSha", proof.WitnessSha }) psi.ArgumentList.Add(a);
        using var p = Process.Start(psi) ?? throw new HostPlanException("PAIRING_CONFIRMED_WITNESS_PROBE_REFUSED");
        var output = p.StandardOutput.ReadToEndAsync();
        var error = p.StandardError.ReadToEndAsync();
        if (!p.WaitForExit(60000))
        {
            try { p.Kill(true); p.WaitForExit(5000); } catch { }
            throw new HostPlanException("PAIRING_CONFIRMED_WITNESS_PROBE_TIMEOUT");
        }
        Task.WaitAll(output, error);
        // Never publish arbitrary native output or credential material.
        if (p.ExitCode != 0 || output.Result.Trim() != "PAIRING_CONFIRMED_WITNESS_PROBE_OK")
            throw new HostPlanException("PAIRING_CONFIRMED_WITNESS_PROBE_REFUSED");
    }

    private static int InspectInstallation(string selected, string mode, string? dataHint)
    {
        // Called by elevated Inno, before [Files] or [InstallDelete].
        // Reports are confined to the extracted Host's own temporary directory.
        var r = InstallationAdmission.Inspect(selected, mode != "discover", selectedData: dataHint);
        if (mode != "discover") r = InstallationAdmission.CheckTargetVersion(r, FileVersionInfo.GetVersionInfo(Environment.ProcessPath!).FileVersion ?? "");
        if (mode == "admit-shell") r = InstallationAdmission.CheckShellCopyTargets(r, Path.Combine(AppContext.BaseDirectory, "payload-manifest.json"));
        var directory = AppContext.BaseDirectory;
        void Save(string name, string content)
        {
            var path = Path.Combine(directory, name);
            _ = WindowsOperationGate.MarkerExists(path);
            File.WriteAllText(path, content);
        }
        Save("sokna-admission.txt", r.Message);
        Save("sokna-admission.code", r.Code);
        Save("sokna-admission.version", r.Allowed && r.Version != "نامشخص" ? r.Version : "");
        Save("sokna-admission.json", JsonSerializer.Serialize(new { allowed = r.Allowed, code = r.Code, install_root = r.InstallRoot, data_root = r.DataRoot, print_data_root = r.PrintDataRoot, existing = r.Existing, paired = r.Paired, version = r.Version, shell_version = r.ShellVersion, evidence = r.Evidence }, Json));
        Save("sokna-admission.root", r.Allowed ? r.InstallRoot : "");
        Save("sokna-admission.data", r.Allowed ? r.DataRoot : "");
        Save("sokna-admission.print-data", r.Allowed ? r.PrintDataRoot : "");
        return r.Allowed ? 0 : 64;
    }

    private static string ReadPlanArgument(string[] args)
    {
        if (args.Length != 2 || !args[0].Equals("--plan-file", StringComparison.OrdinalIgnoreCase)) throw new HostPlanException("فایل برنامه نصب مشخص نشده است.");
        var path = Path.GetFullPath(args[1]); if (!File.Exists(path)) throw new HostPlanException("فایل برنامه نصب وجود ندارد."); return path;
    }

    private static SetupPlanV3 LoadAndValidate(string path, out byte[] sourceBytes)
    {
        var info = new FileInfo(path); if (info.Length is < 50 or > 1024 * 1024) throw new HostPlanException("اندازه فایل برنامه نصب معتبر نیست.");
        sourceBytes = File.ReadAllBytes(path);
        if (sourceBytes.Length is < 50 or > 1024 * 1024) throw new HostPlanException("اندازه فایل برنامه نصب معتبر نیست.");
        using var doc = WindowsOperationGate.ParseUtf8Json(sourceBytes);
        var p = doc.RootElement.Deserialize<SetupPlanV3>(Json) ?? throw new HostPlanException("فایل برنامه نصب قابل خواندن نیست.");
        if (p.format != "sokna-windows-install-plan-v3" || p.schema_version != 3) throw new HostPlanException("نسخه برنامه نصب پشتیبانی نمی‌شود.");
        if (!Regex.IsMatch(p.transaction_id, "^ins-[0-9]{8}T[0-9]{6}Z-[a-f0-9]{10}$")) throw new HostPlanException("شناسه transaction معتبر نیست.");
        if (!Regex.IsMatch(p.correlation_id, "^corr-[a-f0-9]{32}$") || !Regex.IsMatch(p.setup_session_id, "^ui-[a-f0-9]{32}$")) throw new HostPlanException("شناسه correlation/session معتبر نیست.");
        p.mode = p.mode.Trim().ToLowerInvariant(); if (p.mode is not ("install" or "repair" or "uninstall" or "rebind")) throw new HostPlanException("حالت lifecycle معتبر نیست.");
        p.shell_root = Absolute(p.shell_root, "ShellRoot"); p.install_root = Absolute(p.install_root, "InstallRoot"); p.data_root = Absolute(p.data_root, "DataRoot");
        p.print_data_root = string.IsNullOrWhiteSpace(p.print_data_root)
            ? Path.Combine(Environment.GetFolderPath(Environment.SpecialFolder.CommonApplicationData), "SOKNA", "print-worker") : Absolute(p.print_data_root, "PrintDataRoot");
        if (!Regex.IsMatch(p.package_version, "^\\d+\\.\\d+\\.\\d+(?:-[0-9A-Za-z.-]+)?$")) throw new HostPlanException("نسخه package معتبر نیست.");
        if (p.components.Count is < 3 or > 12) throw new HostPlanException("فهرست componentهای برنامه نصب معتبر نیست.");
        var ids = new HashSet<string>(StringComparer.Ordinal);
        foreach (var c in p.components)
        {
            var componentId = c.component_id ?? "";
            if (!Regex.IsMatch(componentId, "^[a-z][a-z0-9-]{1,63}$") || !ids.Add(componentId)) throw new HostPlanException("شناسه component تکراری یا نامعتبر است.");
            c.component_id = componentId;
            if (c.action is not ("KEEP" or "INSTALL" or "UPDATE" or "REPAIR" or "BLOCKED" or "PENDINGRESTART" or "PENDING_RESTART" or "NOACTIONOPTIONAL" or "NO_ACTION_OPTIONAL" or "REBIND")) throw new HostPlanException("اقدام component معتبر نیست: " + c.component_id);
            if (c.action == "BLOCKED") throw new HostPlanException("برنامه شامل component مسدود است: " + c.component_id);
            if (!string.IsNullOrEmpty(c.target_sha256) && !Regex.IsMatch(c.target_sha256, "^[a-f0-9]{64}$")) throw new HostPlanException("هش هدف component معتبر نیست: " + c.component_id);
        }
        foreach (var required in new[] { "runtime", "print-agent", "maintenance", "maintenance-update-engine", "maintenance-recovery-console" }) if (!ids.Contains(required)) throw new HostPlanException("component ضروری در plan وجود ندارد: " + required);
        if (p.mode == "rebind")
        {
            static bool Same(string a, string b) => string.Equals(InstallationAdmission.Canonical(a), InstallationAdmission.Canonical(b), StringComparison.OrdinalIgnoreCase);
            // The common elevated admission re-attests the actual data root.
            // Retained Rebind still requires the installed shell itself.
            if (!Same(p.shell_root, p.install_root) || !Same(AppContext.BaseDirectory, p.install_root))
                throw new HostPlanException("مسیر بازیابی با ریشه معتبر نصب یکسان نیست.");
            if (p.components.Count != 5 || p.components.Any(x => x.action is not ("KEEP" or "REBIND")) || !p.components.Any(x => x.action == "REBIND"))
                throw new HostPlanException("بازیابی ثبت فقط برای KEEP و REBIND مجاز است.");
        }
        else if (p.components.Any(x => x.action == "REBIND")) throw new HostPlanException("REBIND فقط در حالت بازیابی ثبت مجاز است.");
        return p;
    }

    private static void VerifyPackage(SetupPlanV3 p)
    {
        var manifestPath = Path.Combine(p.shell_root, "windows-services-component-manifest-v2.json"); if (!File.Exists(manifestPath)) throw new HostPlanException("مانیفست componentهای بسته وجود ندارد.");
        using var d = JsonDocument.Parse(File.ReadAllText(manifestPath)); var r = d.RootElement;
        if (r.GetProperty("format").GetString() != "sokna-windows-component-manifest-v2" || r.GetProperty("schema_version").GetInt32() != 2) throw new HostPlanException("مانیفست componentهای بسته معتبر نیست.");
        if (!string.Equals(r.GetProperty("package_version").GetString(), p.package_version, StringComparison.Ordinal)) throw new HostPlanException("نسخه package در plan و manifest یکسان نیست.");
        var targets = r.GetProperty("components").EnumerateArray().ToDictionary(x => x.GetProperty("component_id").GetString()!, StringComparer.Ordinal);
        foreach (var c in p.components)
        {
            if (!targets.TryGetValue(c.component_id, out var t)) throw new HostPlanException("component plan در manifest هدف وجود ندارد: " + c.component_id);
            var rel = (t.GetProperty("payload_primary").GetString() ?? "").Replace('/', Path.DirectorySeparatorChar); var full = Path.GetFullPath(Path.Combine(p.shell_root, rel));
            if (!Under(full, p.shell_root) || !File.Exists(full)) throw new HostPlanException("payload هدف component وجود ندارد: " + c.component_id);
            var hash = Hash(full); if (!string.Equals(hash, c.target_sha256, StringComparison.OrdinalIgnoreCase)) throw new HostPlanException("payload هدف بعد از ایجاد plan تغییر کرده است: " + c.component_id);
            if (!string.Equals(t.GetProperty("version").GetString(), c.target_version, StringComparison.Ordinal)) throw new HostPlanException("نسخه هدف component با manifest یکسان نیست: " + c.component_id);
        }
        var script = Path.Combine(p.shell_root, p.mode == "rebind" ? "recover-retained-windows-services.ps1" : "setup-windows-components-v4.ps1"); if (!File.Exists(script)) throw new HostPlanException("lifecycle engine جدید داخل بسته وجود ندارد.");
        if (p.mode == "rebind")
        {
            var proofPath = Path.Combine(p.shell_root, "payload-manifest.json");
            foreach (var path in new[] { script, proofPath, manifestPath })
                for (var item = path; !string.IsNullOrEmpty(item); item = Path.GetDirectoryName(item))
                    if ((File.GetAttributes(item) & FileAttributes.ReparsePoint) != 0)
                        throw new HostPlanException("مسیر بازیابی دارای reparse point است.");
            using var proof = JsonDocument.Parse(File.ReadAllText(proofPath));
            if (proof.RootElement.GetProperty("format").GetString() != "sokna-windows-services-shell-v3" || proof.RootElement.GetProperty("package_version").GetString() != p.package_version)
                throw new HostPlanException("مانیفست بسته بازیابی معتبر نیست.");
            var row = proof.RootElement.GetProperty("files").EnumerateArray().Single(x => x.GetProperty("path").GetString() == "recover-retained-windows-services.ps1");
            if (row.GetProperty("sha256").GetString() != Hash(script) || row.GetProperty("size").GetInt64() != new FileInfo(script).Length)
                throw new HostPlanException("هویت اسکریپت بازیابی تغییر کرده است.");
        }
    }

    private static int RunPowerShell(SetupPlanV3 p)
    {
        var copiedPlan = Path.Combine(systemDir, "update-plan.json");
        var script = Path.Combine(p.shell_root, p.mode == "rebind" ? "recover-retained-windows-services.ps1" : "setup-windows-components-v4.ps1");
        var powershell = Path.Combine(Environment.GetFolderPath(Environment.SpecialFolder.System), "WindowsPowerShell", "v1.0", "powershell.exe");
        Event("preflight_completed", "completed", new { component_count = p.components.Count });
        var psi = new ProcessStartInfo(powershell) { UseShellExecute = false, CreateNoWindow = true, RedirectStandardOutput = true, RedirectStandardError = true, WorkingDirectory = p.shell_root };
        foreach (var a in new[] { "-NoProfile", "-NonInteractive", "-ExecutionPolicy", "Bypass", "-File", script, "-PlanFile", copiedPlan }) psi.ArgumentList.Add(a);
        Event("powershell_lifecycle_started", "started");
        using var process = Process.Start(psi) ?? throw new InvalidOperationException("PowerShell lifecycle اجرا نشد.");
        var outTask = process.StandardOutput.ReadToEndAsync(); var errTask = process.StandardError.ReadToEndAsync(); process.WaitForExit(); Task.WaitAll(outTask, errTask);
        var stdout = Redact(outTask.Result); var stderr = Redact(errTask.Result);
        File.WriteAllText(Path.Combine(systemDir, "powershell-stdout.log"), Limit(stdout, 200_000)); File.WriteAllText(Path.Combine(systemDir, "powershell-stderr.log"), Limit(stderr, 200_000));
        var resultPath = Path.Combine(systemDir, "install-result.json");
        // A child exit alone is not a commit receipt. Preserve the original
        // child evidence if the outer wrapper contradicts it or it is invalid.
        bool verified = false;
        try
        {
            if (WindowsOperationGate.MarkerExists(resultPath))
            {
                var info = new FileInfo(resultPath);
                if (info.Length is > 0 and <= 1024 * 1024)
                    verified = LifecycleReceiptMatches(File.ReadAllBytes(resultPath), p.transaction_id, p.correlation_id, process.ExitCode);
            }
        }
        catch { verified = false; }
        int outcome = process.ExitCode;
        if (!verified)
        {
            outcome = outcome == 0 ? 2 : outcome;
            Event("powershell_lifecycle_result_unverified", "failed", new { child_exit_code = process.ExitCode, exit_code = outcome });
            if (WindowsOperationGate.MarkerExists(resultPath))
            {
                var evidence = Path.Combine(systemDir, "lifecycle-child-result.json");
                if (WindowsOperationGate.MarkerExists(evidence))
                    throw new InvalidOperationException("LIFECYCLE_RESULT_EVIDENCE_CONFLICT");
                File.Move(resultPath, evidence);
            }
            WriteResultBestEffort("failed", "نتیجه قطعی عملیات ویندوز احراز نشد؛ نصب موفق یا بازگشت کامل تأیید نشده است. گزارش همین تراکنش را نگه دارید.", "—", "Lifecycle", false, false, outcome);
        }
        Event("powershell_lifecycle_completed", verified && outcome == 0 ? "completed" : "failed", new { exit_code = outcome, child_exit_code = process.ExitCode, receipt_verified = verified });
        return outcome;
    }

    private static bool LifecycleReceiptMatches(byte[] bytes, string transaction, string correlation, int childExit)
    {
        try
        {
            using var doc = WindowsOperationGate.ParseUtf8Json(bytes);
            var r = doc.RootElement;
            if (r.ValueKind != JsonValueKind.Object) return false;
            var names = new HashSet<string>(StringComparer.Ordinal);
            if (r.EnumerateObject().Any(x => !names.Add(x.Name))) return false;
            return r.GetProperty("format").GetString() == "sokna-install-result-v1" &&
                r.GetProperty("transaction_id").GetString() == transaction &&
                r.GetProperty("correlation_id").GetString() == correlation &&
                r.GetProperty("exit_code").TryGetInt32(out var code) && code == childExit &&
                r.GetProperty("status").GetString() == (childExit == 0 ? "completed" : "failed") &&
                (r.GetProperty("rollback_complete").ValueKind is JsonValueKind.True or JsonValueKind.False);
        }
        catch { return false; }
    }

    private static void WriteResultAtomically(string path, byte[] bytes, bool mustBeNew = false)
    {
        bool existed = WindowsOperationGate.MarkerExists(path);
        if (mustBeNew && existed) throw new InvalidOperationException("INSTALL_STATE_ALREADY_EXISTS");
        var tmp = path + "." + Guid.NewGuid().ToString("N") + ".tmp";
        try
        {
            using (var f = new FileStream(tmp, FileMode.CreateNew, FileAccess.Write, FileShare.None, 4096, FileOptions.WriteThrough))
            {
                f.Write(bytes);
                f.Flush(true);
            }
            if (WindowsOperationGate.MarkerExists(path) != existed)
                throw new InvalidOperationException("LIFECYCLE_RESULT_CHANGED");
            if (existed) File.Replace(tmp, path, null); else File.Move(tmp, path);
        }
        finally { if (File.Exists(tmp)) File.Delete(tmp); }
    }

    private static void CreatePrivateTransaction(string path)
    {
        if (WindowsOperationGate.MarkerExists(path))
            throw new HostPlanException("این تراکنش از قبل وجود دارد؛ گزارش و پشتیبان آن نباید جایگزین شود. (LIFECYCLE_TRANSACTION_EXISTS)");
        var parent = Path.GetDirectoryName(path)!;
        Directory.CreateDirectory(parent);
        _ = WindowsOperationGate.MarkerExists(parent);
        using var identity = WindowsIdentity.GetCurrent();
        var trusted = new[] { identity.User!.Value, "S-1-5-18", "S-1-5-32-544" };
        var ancestors = trusted.Append("S-1-5-80-956008885-3418522649-1831038044-1853292631-2271478464").ToArray();
        const FileSystemRights replace = FileSystemRights.DeleteSubdirectoriesAndFiles | FileSystemRights.Delete | FileSystemRights.ChangePermissions | FileSystemRights.TakeOwnership;
        for (string? dir = parent; dir != null; dir = Path.GetDirectoryName(dir))
        {
            var acl = new DirectoryInfo(dir).GetAccessControl(AccessControlSections.Owner | AccessControlSections.Access);
            if (!acl.AreAccessRulesCanonical || !ancestors.Contains(acl.GetOwner(typeof(SecurityIdentifier)).Value) ||
                acl.GetAccessRules(true, true, typeof(SecurityIdentifier)).Cast<FileSystemAccessRule>().Any(x =>
                    x.AccessControlType == AccessControlType.Allow && !ancestors.Contains(x.IdentityReference.Value) &&
                    (x.PropagationFlags & PropagationFlags.InheritOnly) == 0 && (x.FileSystemRights & replace) != 0))
                throw new HostPlanException("مالکیت یا حفاظت پوشه تراکنش قابل تأیید نیست. (LIFECYCLE_TRANSACTION_PARENT_UNSAFE)");
        }
        var security = new DirectorySecurity();
        security.SetAccessRuleProtection(true, false);
        foreach (var sid in trusted.Distinct())
            security.AddAccessRule(new FileSystemAccessRule(new SecurityIdentifier(sid), FileSystemRights.FullControl, InheritanceFlags.ContainerInherit | InheritanceFlags.ObjectInherit, PropagationFlags.None, AccessControlType.Allow));
        if (WindowsOperationGate.MarkerExists(path)) throw new HostPlanException("LIFECYCLE_TRANSACTION_EXISTS");
        new DirectoryInfo(path).Create(security);
        _ = WindowsOperationGate.MarkerExists(path);
        var actual = new DirectoryInfo(path).GetAccessControl(AccessControlSections.Owner | AccessControlSections.Access);
        if (!actual.AreAccessRulesProtected || !actual.AreAccessRulesCanonical || !trusted.Contains(actual.GetOwner(typeof(SecurityIdentifier)).Value) ||
            actual.GetAccessRules(true, true, typeof(SecurityIdentifier)).Cast<FileSystemAccessRule>().Any(x => x.AccessControlType == AccessControlType.Allow && !trusted.Contains(x.IdentityReference.Value)) ||
            Directory.EnumerateFileSystemEntries(path).Any())
            throw new HostPlanException("LIFECYCLE_TRANSACTION_PRIVATE_ACL_UNVERIFIED");
    }


    private static void CreatePrivateDataRoot(string path)
    {
        path = Path.GetFullPath(path);
        var parent = Path.GetDirectoryName(path);
        if (string.IsNullOrWhiteSpace(parent) || !Directory.Exists(parent))
            throw new HostPlanException("DATA_ROOT_PARENT_MISSING");
        using var identity = WindowsIdentity.GetCurrent();
        var userSid = identity.User?.Value;
        if (string.IsNullOrWhiteSpace(userSid))
            throw new HostPlanException("DATA_ROOT_IDENTITY_UNAVAILABLE");
        var trusted = new HashSet<string>(new[] { userSid, "S-1-5-18", "S-1-5-32-544" }, StringComparer.Ordinal);
        var ancestors = new HashSet<string>(trusted, StringComparer.Ordinal)
        {
            "S-1-5-80-956008885-3418522649-1831038044-1853292631-2271478464"
        };
        const FileSystemRights replace = FileSystemRights.DeleteSubdirectoriesAndFiles | FileSystemRights.Delete |
            FileSystemRights.ChangePermissions | FileSystemRights.TakeOwnership;
        for (string? dir = parent; dir != null; dir = Path.GetDirectoryName(dir))
        {
            var current = new DirectoryInfo(dir);
            if (!current.Exists || (current.Attributes & FileAttributes.ReparsePoint) != 0)
                throw new HostPlanException("DATA_ROOT_PARENT_UNSAFE");
            var acl = current.GetAccessControl(AccessControlSections.Owner | AccessControlSections.Access);
            if (!acl.AreAccessRulesCanonical ||
                !ancestors.Contains(acl.GetOwner(typeof(SecurityIdentifier)).Value) ||
                acl.GetAccessRules(true, true, typeof(SecurityIdentifier)).Cast<FileSystemAccessRule>().Any(x =>
                    x.AccessControlType == AccessControlType.Allow && !ancestors.Contains(x.IdentityReference.Value) &&
                    (x.PropagationFlags & PropagationFlags.InheritOnly) == 0 && (x.FileSystemRights & replace) != 0))
                throw new HostPlanException("DATA_ROOT_PARENT_UNSAFE");
        }

        if (File.Exists(path))
            throw new HostPlanException("DATA_ROOT_NOT_DIRECTORY");
        if (!Directory.Exists(path))
            Directory.CreateDirectory(path);
        var root = new DirectoryInfo(path);
        if ((root.Attributes & FileAttributes.ReparsePoint) != 0)
            throw new HostPlanException("DATA_ROOT_REPARSE_POINT");
        var rootAcl = root.GetAccessControl(AccessControlSections.Owner | AccessControlSections.Access);
        if (!trusted.Contains(rootAcl.GetOwner(typeof(SecurityIdentifier)).Value))
            throw new HostPlanException("DATA_ROOT_OWNER_UNTRUSTED");

        var setup = Path.Combine(path, "setup");
        if (File.Exists(setup))
            throw new HostPlanException("DATA_ROOT_SETUP_NOT_DIRECTORY");
        // ProgramData/SOKNA is also used by the independent Prerequisites
        // installer. Recognize only its established sibling directories;
        // never change their contents or inherited ACLs to install Services.
        var defaultRoot = Path.Combine(Environment.GetFolderPath(Environment.SpecialFolder.CommonApplicationData), "SOKNA");
        var isDefaultRoot = StringComparer.OrdinalIgnoreCase.Equals(path.TrimEnd(Path.DirectorySeparatorChar), defaultRoot.TrimEnd(Path.DirectorySeparatorChar));
        var sharedPrerequisites = false;
        foreach (var entry in Directory.EnumerateFileSystemEntries(path))
        {
            var name = Path.GetFileName(entry);
            if (StringComparer.OrdinalIgnoreCase.Equals(name, "setup")) continue;
            if (!isDefaultRoot || !(StringComparer.OrdinalIgnoreCase.Equals(name, "Prerequisites") ||
                StringComparer.OrdinalIgnoreCase.Equals(name, "PrerequisiteCache")) || !Directory.Exists(entry) ||
                (File.GetAttributes(entry) & FileAttributes.ReparsePoint) != 0)
                throw new HostPlanException("DATA_ROOT_PREEXISTING_CONTENT");
            sharedPrerequisites = true;
        }
        // Shared-root security is the same strict ancestor contract used for
        // private transactions. Protect the service-owned setup below, not
        // the independent product's sibling directories.
        if (sharedPrerequisites && (!rootAcl.AreAccessRulesCanonical ||
            rootAcl.GetAccessRules(true, true, typeof(SecurityIdentifier)).Cast<FileSystemAccessRule>().Any(x =>
                x.AccessControlType == AccessControlType.Allow && !trusted.Contains(x.IdentityReference.Value) &&
                (x.PropagationFlags & PropagationFlags.InheritOnly) == 0 && (x.FileSystemRights & replace) != 0)))
            throw new HostPlanException("DATA_ROOT_SHARED_PARENT_UNSAFE");

        var markerNames = new HashSet<string>(StringComparer.OrdinalIgnoreCase)
        {
            "previous-windows-services-version.txt",
            "last-bootstrap-transaction.txt"
        };
        if (Directory.Exists(setup))
        {
            var setupInfo = new DirectoryInfo(setup);
            if ((setupInfo.Attributes & FileAttributes.ReparsePoint) != 0)
                throw new HostPlanException("DATA_ROOT_SETUP_REPARSE_POINT");
            var setupAcl = setupInfo.GetAccessControl(AccessControlSections.Owner | AccessControlSections.Access);
            if (!trusted.Contains(setupAcl.GetOwner(typeof(SecurityIdentifier)).Value))
                throw new HostPlanException("DATA_ROOT_SETUP_OWNER_UNTRUSTED");
            foreach (var entry in Directory.EnumerateFileSystemEntries(setup))
            {
                if (!markerNames.Contains(Path.GetFileName(entry)) || Directory.Exists(entry) ||
                    (File.GetAttributes(entry) & FileAttributes.ReparsePoint) != 0)
                    throw new HostPlanException("DATA_ROOT_SETUP_PREEXISTING_CONTENT");
                var markerAcl = new FileInfo(entry).GetAccessControl(AccessControlSections.Owner | AccessControlSections.Access);
                if (!trusted.Contains(markerAcl.GetOwner(typeof(SecurityIdentifier)).Value))
                    throw new HostPlanException("DATA_ROOT_MARKER_OWNER_UNTRUSTED");
            }
        }
        else
        {
            Directory.CreateDirectory(setup);
        }

        void ApplyDirectoryAcl(string target)
        {
            var security = new DirectorySecurity();
            security.SetAccessRuleProtection(true, false);
            foreach (var sid in trusted)
                security.AddAccessRule(new FileSystemAccessRule(new SecurityIdentifier(sid), FileSystemRights.FullControl,
                    InheritanceFlags.ContainerInherit | InheritanceFlags.ObjectInherit, PropagationFlags.None, AccessControlType.Allow));
            new DirectoryInfo(target).SetAccessControl(security);
        }
        void ApplyFileAcl(string target)
        {
            var security = new FileSecurity();
            security.SetAccessRuleProtection(true, false);
            foreach (var sid in trusted)
                security.AddAccessRule(new FileSystemAccessRule(new SecurityIdentifier(sid), FileSystemRights.FullControl, AccessControlType.Allow));
            new FileInfo(target).SetAccessControl(security);
        }
        void VerifyDirectoryAcl(string target)
        {
            var actual = new DirectoryInfo(target).GetAccessControl(AccessControlSections.Owner | AccessControlSections.Access);
            if (!actual.AreAccessRulesProtected || !actual.AreAccessRulesCanonical ||
                !trusted.Contains(actual.GetOwner(typeof(SecurityIdentifier)).Value) ||
                actual.GetAccessRules(true, true, typeof(SecurityIdentifier)).Cast<FileSystemAccessRule>().Any(x =>
                    x.AccessControlType == AccessControlType.Allow && !trusted.Contains(x.IdentityReference.Value)))
                throw new HostPlanException("DATA_ROOT_PRIVATE_ACL_UNVERIFIED");
        }
        void VerifyFileAcl(string target)
        {
            var actual = new FileInfo(target).GetAccessControl(AccessControlSections.Owner | AccessControlSections.Access);
            if (!actual.AreAccessRulesProtected || !actual.AreAccessRulesCanonical ||
                !trusted.Contains(actual.GetOwner(typeof(SecurityIdentifier)).Value) ||
                actual.GetAccessRules(true, true, typeof(SecurityIdentifier)).Cast<FileSystemAccessRule>().Any(x =>
                    x.AccessControlType == AccessControlType.Allow && !trusted.Contains(x.IdentityReference.Value)))
                throw new HostPlanException("DATA_ROOT_PRIVATE_ACL_UNVERIFIED");
        }

        if (!sharedPrerequisites) ApplyDirectoryAcl(path);
        ApplyDirectoryAcl(setup);
        foreach (var marker in markerNames.Select(name => Path.Combine(setup, name)).Where(File.Exists))
            ApplyFileAcl(marker);
        if (!sharedPrerequisites) VerifyDirectoryAcl(path);
        VerifyDirectoryAcl(setup);
        foreach (var marker in markerNames.Select(name => Path.Combine(setup, name)).Where(File.Exists))
            VerifyFileAcl(marker);
        Console.WriteLine(sharedPrerequisites ? "DATA_ROOT_SHARED_PREREQUISITES_PRESERVED" : "DATA_ROOT_PRIVATE_ACL_APPLIED");
    }

    private static void CopyBootstrapEvidence(string sourcePlanPath, byte[] sourcePlanBytes, SetupPlanV3 p)
    {
        var userDir = Path.GetDirectoryName(sourcePlanPath)!;
        var expectedRoot = Path.Combine(Environment.GetFolderPath(Environment.SpecialFolder.LocalApplicationData), "SOKNA", "Installer", "logs", p.transaction_id);
        if (!string.Equals(Path.GetFullPath(userDir).TrimEnd(Path.DirectorySeparatorChar), Path.GetFullPath(expectedRoot).TrimEnd(Path.DirectorySeparatorChar), StringComparison.OrdinalIgnoreCase)) throw new HostPlanException("plan خارج از پوشه bootstrap مورد انتظار است.");
        var target = Path.Combine(systemDir, "update-plan.json");
        // Use exactly the bytes already parsed and validated; never reread the
        // caller-controlled original after admission.
        if (WindowsOperationGate.MarkerExists(target)) throw new HostPlanException("LIFECYCLE_TRANSACTION_PLAN_EXISTS");
        WriteResultAtomically(target, sourcePlanBytes);
        var events = Path.Combine(userDir, "bootstrap-events.jsonl");
        if (WindowsOperationGate.MarkerExists(events) && new FileInfo(events).Length <= 1024 * 1024)
            File.Copy(events, Path.Combine(systemDir, "bootstrap-events.jsonl"), false);
    }

    private static void Event(string name, string result, object? data = null)
    {
        if (activePlan is null || string.IsNullOrWhiteSpace(systemDir)) return;
        var row = new { format = "sokna-installer-event-v1", at_utc = DateTimeOffset.UtcNow, transaction_id = activePlan.transaction_id, correlation_id = activePlan.correlation_id, setup_session_id = activePlan.setup_session_id, event_name = name, result, data };
        File.AppendAllText(Path.Combine(systemDir, "system-events.jsonl"), JsonSerializer.Serialize(row) + Environment.NewLine);
    }
    private static void EventBestEffort(string name, string result, object? data = null) { try { Event(name, result, data); } catch { } }

    private static void WriteResultBestEffort(string status, string summary, string component, string phase, bool rollback, bool reboot, int exitCode)
    {
        try
        {
            if (activePlan is null || string.IsNullOrWhiteSpace(systemDir)) return;
            var result = new { format = "sokna-install-result-v1", transaction_id = activePlan.transaction_id, correlation_id = activePlan.correlation_id, completed_at_utc = DateTimeOffset.UtcNow, status, exit_code = exitCode, summary = Redact(summary), failed_component = component, failed_phase = phase, rollback_complete = rollback, reboot_required = reboot };
            WriteResultAtomically(Path.Combine(systemDir, "install-result.json"), JsonSerializer.SerializeToUtf8Bytes(result, Json));
        }
        catch { }
    }

    private static string Absolute(string value, string label) { if (string.IsNullOrWhiteSpace(value) || !Path.IsPathFullyQualified(value)) throw new HostPlanException(label + " باید مسیر کامل باشد."); return Path.GetFullPath(value); }
    private static bool Under(string path, string root) { root = Path.GetFullPath(root).TrimEnd(Path.DirectorySeparatorChar) + Path.DirectorySeparatorChar; return Path.GetFullPath(path).StartsWith(root, StringComparison.OrdinalIgnoreCase); }
    private static string Hash(string path) { using var s = File.OpenRead(path); return Convert.ToHexString(SHA256.HashData(s)).ToLowerInvariant(); }
    private static int FailConsole(string message, int code) { Console.Error.WriteLine(Redact(message)); return code; }
    private static string Limit(string value, int max) => value.Length <= max ? value : value[..max];
    private static string Redact(string value)
    {
        value = (value ?? "").Replace('\0', ' ');
        value = Regex.Replace(value, @"ws1_[a-f0-9]{24}_[a-f0-9]{48}", "[PAIRING_CODE_REDACTED]", RegexOptions.IgnoreCase);
        value = Regex.Replace(value, @"(?i)(token|secret|credential|password)(\s*[:=]\s*)[^\s,;\}\]]+", "$1$2[REDACTED]");
        return Limit(value, 200_000);
    }

    private static void SelfTest()
    {
        WindowsOperationGate.SelfTest();
        const string tx = "ins-20261222T000000Z-0123456789", corr = "corr-0123456789abcdef0123456789abcdef";
        byte[] Receipt(string status, int code, string transaction = tx, string correlation = corr) =>
            JsonSerializer.SerializeToUtf8Bytes(new { format = "sokna-install-result-v1", transaction_id = transaction, correlation_id = correlation, status, exit_code = code, rollback_complete = false });
        var ok = Receipt("completed", 0);
        var failed = Receipt("failed", 2);
        if (!LifecycleReceiptMatches(ok, tx, corr, 0) ||
            !LifecycleReceiptMatches(failed, tx, corr, 2) ||
            !LifecycleReceiptMatches(new byte[] { 0xef, 0xbb, 0xbf }.Concat(ok).ToArray(), tx, corr, 0) ||
            LifecycleReceiptMatches([], tx, corr, 0) ||
            LifecycleReceiptMatches(System.Text.Encoding.UTF8.GetBytes("{invalid"), tx, corr, 0) ||
            LifecycleReceiptMatches(ok, tx, corr, 23) ||
            LifecycleReceiptMatches(failed, tx, corr, 0) ||
            LifecycleReceiptMatches(Receipt("completed", 0, "wrong"), tx, corr, 0) ||
            LifecycleReceiptMatches(Receipt("completed", 0, tx, "wrong"), tx, corr, 0) ||
            LifecycleReceiptMatches(Receipt("failed", 0), tx, corr, 0) ||
            LifecycleReceiptMatches(System.Text.Encoding.UTF8.GetBytes(System.Text.Encoding.UTF8.GetString(ok)[..^1] + ",\"status\":\"completed\"}"), tx, corr, 0))
            throw new InvalidOperationException("lifecycle_receipt_selftest_failed");
        var dir = Path.Combine(Path.GetTempPath(), "sokna-result-selftest-" + Guid.NewGuid().ToString("N"));
        Directory.CreateDirectory(dir);
        try
        {
            var result = Path.Combine(dir, "install-result.json");
            WriteResultAtomically(result, ok);
            if (!File.ReadAllBytes(result).SequenceEqual(ok)) throw new InvalidOperationException("lifecycle_receipt_create_selftest_failed");
            WriteResultAtomically(result, failed);
            if (!File.ReadAllBytes(result).SequenceEqual(failed)) throw new InvalidOperationException("lifecycle_receipt_replace_selftest_failed");
        }
        finally { Directory.Delete(dir, true); }
        if (Environment.GetEnvironmentVariable("RUNNER_ENVIRONMENT") == "github-hosted")
        {
            var privateTx = Path.Combine(Environment.GetFolderPath(Environment.SpecialFolder.CommonApplicationData), "SOKNA-F09-transaction-selftest-" + Guid.NewGuid().ToString("N"));
            try
            {
                CreatePrivateTransaction(privateTx);
                var witness = Path.Combine(privateTx, "install-result.json");
                WriteResultAtomically(witness, ok);
                bool refused = false;
                try { CreatePrivateTransaction(privateTx); } catch (HostPlanException) { refused = true; }
                if (!refused || !File.ReadAllBytes(witness).SequenceEqual(ok)) throw new InvalidOperationException("lifecycle_existing_transaction_selftest_failed");
            }
            finally { if (Directory.Exists(privateTx)) Directory.Delete(privateTx, true); }
        }
        var sample = Redact("token=abc123 ws1_0123456789abcdef01234567_0123456789abcdef0123456789abcdef0123456789abcdef");
        if (sample.Contains("abc123") || sample.Contains("ws1_")) throw new InvalidOperationException("redaction_selftest_failed");
    }
}

internal sealed class HostPlanException(string message) : Exception(message);
