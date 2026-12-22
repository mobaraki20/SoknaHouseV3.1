using Microsoft.Win32;
using System.Diagnostics;
using System.Text.Json;
using System.Text.RegularExpressions;
using System.Security.AccessControl;
using System.Security.Principal;
using System.Security.Cryptography;

namespace Sokna.WindowsServices;

// Read-only evidence resolver for the existing setup UI, elevated Host and Inno.
// A directory hint is never authority to overwrite an installation. The same
// inspection runs again in the elevated Host before any lifecycle writes.
internal static class InstallationAdmission
{
    internal sealed record Result(string InstallRoot, string DataRoot, string Code, string Detail,
        bool Existing, bool? Paired, string Version, string ShellVersion, string[] Evidence)
    {
        internal bool Allowed => Code == "OK";
        internal string Message => $"{Detail}\r\nمسیر برنامه: {InstallRoot}\r\nمسیر داده: {DataRoot}\r\nنسخه قطعی: {Version}؛ نسخه رابط: {ShellVersion}\r\nکد بررسی: {Code}\r\nشواهد مسیر:\r\n{string.Join("\r\n", Evidence)}";
    }

    private static readonly (string Name, string Relative)[] Services =
    [
        ("SoknaRuntime", @"Runtime\SoknaRuntimeService.exe"),
        ("SoknaPrintWorker", @"PrintAgent\Service\Sokna.PrintAgent.Service.exe"),
        ("SoknaMaintenanceSupervisor", @"Maintenance\App\SoknaMaintenanceSupervisor.exe")
    ];
    private static readonly string[] DataWitnesses =
    [@"runtime\runtime-config.json", @"print-worker\secret.dat", @"print-worker\config.json",
     @"setup\pairing-resume-v1\checkpoint.dpapi", @"setup\maintenance-only-component-receipt-v1.json"];
    private const string State = @"setup\windows-services-state.json";
    private const string Uninstall = @"SOFTWARE\Microsoft\Windows\CurrentVersion\Uninstall\{7D6E9D44-9A2B-4D7E-8FB1-53C9375A84F1}_is1";
    private static string DefaultData => Path.Combine(Environment.GetFolderPath(Environment.SpecialFolder.CommonApplicationData), "SOKNA");

    internal static string Canonical(string input)
    {
        if (string.IsNullOrWhiteSpace(input) || !Path.IsPathFullyQualified(input) || input.StartsWith(@"\\", StringComparison.Ordinal))
            throw new InvalidOperationException("INSTALL_PATH_INVALID");
        var full = Path.GetFullPath(input).TrimEnd(Path.DirectorySeparatorChar, Path.AltDirectorySeparatorChar);
        if (full.Length <= 3 || full.IndexOf(':', 2) >= 0 || full.Any(char.IsControl) || full.IndexOfAny(Path.GetInvalidPathChars()) >= 0) throw new InvalidOperationException("INSTALL_PATH_INVALID");
        return full;
    }
    private static bool Same(string a, string b) => string.Equals(a, b, StringComparison.OrdinalIgnoreCase);
    private static string ParentOfKnown(string path, string relative)
    {
        var full = Canonical(path);
        var suffix = "\\" + relative;
        if (!full.EndsWith(suffix, StringComparison.OrdinalIgnoreCase)) throw new InvalidOperationException("INSTALL_SERVICE_PATH_UNRECOGNIZED");
        return Canonical(full[..^suffix.Length]);
    }
    private static (string Exe, string Arguments) Command(string image)
    {
        var m = Regex.Match(image, "^\\s*(?:\"(?<exe>[^\"]+\\.exe)\"|(?<exe>[^\\s\"]+\\.exe))(?<rest>\\s.*|$)", RegexOptions.IgnoreCase);
        if (!m.Success) throw new InvalidOperationException("INSTALL_SERVICE_COMMAND_UNSAFE");
        return (Canonical(Environment.ExpandEnvironmentVariables(m.Groups["exe"].Value)), m.Groups["rest"].Value.Trim());
    }
    private static string RuntimeData(string args)
    {
        var m = Regex.Match(args, "^--config\\s+(?:\"(?<cfg>[^\"]+)\"|(?<cfg>[^\\s\"]+))$", RegexOptions.IgnoreCase);
        if (!m.Success) throw new InvalidOperationException("INSTALL_RUNTIME_CONFIG_UNRECOGNIZED");
        return ParentOfKnown(Environment.ExpandEnvironmentVariables(m.Groups["cfg"].Value), @"runtime\runtime-config.json");
    }
    private static string MaintenanceData(string args)
    {
        if (args.Length == 0) return Canonical(DefaultData);
        var m = Regex.Match(args, "^--data-root\\s+(?:\"(?<root>[^\"]+)\"|(?<root>[^\\s\"]+))$", RegexOptions.IgnoreCase);
        if (!m.Success) throw new InvalidOperationException("INSTALL_MAINTENANCE_CONFIG_UNRECOGNIZED");
        return ParentOfKnown(Environment.ExpandEnvironmentVariables(m.Groups["root"].Value), "Maintenance");
    }
    internal static bool RegistrationMatches(string id, string image, string executable, string dataRoot)
    {
        try
        {
            var cmd = Command(image);
            if (!Same(cmd.Exe, Canonical(executable))) return false;
            return id switch
            {
                "runtime" => Same(RuntimeData(cmd.Arguments), Canonical(dataRoot)),
                "maintenance" => Same(MaintenanceData(cmd.Arguments), Canonical(dataRoot)),
                "print-agent" => cmd.Arguments.Length == 0,
                _ => false
            };
        }
        catch { return false; }
    }
    // Print Agent uses its own process environment/registry. A non-default
    // lifecycle root must have a durable, 64-bit machine registry override
    // (not a caller's process-only environment) before services can be recreated.
    internal static void AssertOperationalRoots(Result r)
    {
        if (!r.Allowed) throw new InvalidOperationException(r.Code);
        if (Same(Canonical(DefaultData), r.DataRoot)) return;
        using var hive = RegistryKey.OpenBaseKey(RegistryHive.LocalMachine, RegistryView.Registry64);
        var witnessed = false;
        foreach (var key in new[] { @"SOFTWARE\Sokna\Local\PrintWorker", @"SOFTWARE\Sokna\PrintAgent" })
        {
            using var k = hive.OpenSubKey(key);
            var value = Convert.ToString(k?.GetValue("DataRoot"));
            if (string.IsNullOrWhiteSpace(value)) continue;
            if (!Same(ParentOfKnown(value, "print-worker"), r.DataRoot)) throw new InvalidOperationException("INSTALL_DATA_ROOT_CONFLICT");
            witnessed = true;
        }
        if (!witnessed) throw new InvalidOperationException("INSTALL_PRINT_CUSTOM_ROOT_UNPROVEN");
    }
    private static string Choose(IEnumerable<string> roots, string fallback, string code)
    {
        var distinct = roots.Select(Canonical).Distinct(StringComparer.OrdinalIgnoreCase).ToArray();
        if (distinct.Length > 1) throw new InvalidOperationException(code);
        return distinct.Length == 1 ? distinct[0] : Canonical(fallback);
    }
    private static bool Exists(string path) => WindowsOperationGate.MarkerExists(path);
    private static bool HasData(string root) => Exists(Path.Combine(root, State)) || DataWitnesses.Any(x => Exists(Path.Combine(root, x)));
    private static string Text(JsonElement root, string key) => root.TryGetProperty(key, out var item) && item.ValueKind == JsonValueKind.String ? item.GetString() ?? "" : "";

    private static bool HasProgram(string root) => Services.Any(x => Exists(Path.Combine(root, x.Relative))) ||
        new[] { "Runtime", "PrintAgent", "Maintenance" }.Any(x => Exists(Path.Combine(root, x)));
    private static bool HasShell(string root) => Exists(Path.Combine(root, "SoknaSetupUi.exe")) && Exists(Path.Combine(root, "payload-manifest.json"));
    private static string ComparableVersion(string value)
    {
        if (!Regex.IsMatch(value, @"^\d+\.\d+\.\d+(?:\.\d+)?$") || !System.Version.TryParse(value, out var v)) return "نامشخص";
        return new System.Version(v.Major, v.Minor, Math.Max(0, v.Build), Math.Max(0, v.Revision)).ToString();
    }
    internal static Result CheckTargetVersion(Result r, string target)
    {
        if (!r.Allowed) return r;
        var canonical = ComparableVersion(target);
        if (!System.Version.TryParse(canonical, out var t)) return r with { Code = "INSTALL_SHELL_VERSION_UNVERIFIED", Detail = Explain("INSTALL_SHELL_VERSION_UNVERIFIED") };
        if (new[] { r.Version, r.ShellVersion }.Any(x => System.Version.TryParse(ComparableVersion(x), out var v) && v > t))
            return r with { Code = "INSTALL_FOUNDATION_NEWER", Detail = Explain("INSTALL_FOUNDATION_NEWER") };
        return r;
    }

    // The existing installer manifest describes every staged target. Check
    // all existing destination ancestors before Inno can write any payload.
    internal static Result CheckShellCopyTargets(Result r, string manifestPath)
    {
        if (!r.Allowed) return r;
        try
        {
            using var doc = WindowsOperationGate.ParseUtf8Json(File.ReadAllBytes(manifestPath));
            var manifest = doc.RootElement;
            if (Text(manifest,"format") != "sokna-windows-services-shell-v3" || !manifest.TryGetProperty("files", out var rows) ||
                rows.ValueKind != JsonValueKind.Array || rows.GetArrayLength() is < 1 or > 2048)
                throw new InvalidOperationException("INSTALL_COPY_MANIFEST_INVALID");
            var paths = new HashSet<string>(StringComparer.OrdinalIgnoreCase);
            foreach (var row in rows.EnumerateArray())
            {
                var rel = Text(row,"path").Replace('/', '\\');
                if (rel.Length == 0 || Path.IsPathRooted(rel) || rel.Contains(':') || rel.Split('\\').Any(x => x is "" or "." or "..") || !paths.Add(rel))
                    throw new InvalidOperationException("INSTALL_COPY_MANIFEST_INVALID");
                var target = Canonical(Path.Combine(r.InstallRoot, rel));
                if (!target.StartsWith(r.InstallRoot + "\\", StringComparison.OrdinalIgnoreCase)) throw new InvalidOperationException("INSTALL_COPY_MANIFEST_INVALID");
                _ = Exists(target);
            }
            foreach (var rel in new[] { "payload-manifest.json", @"setup\previous-windows-services-version.txt", @"setup\last-bootstrap-transaction.txt" })
                _ = Exists(Path.Combine(rel == "payload-manifest.json" ? r.InstallRoot : r.DataRoot, rel));
            return r;
        }
        catch (Exception ex)
        {
            var code = ex is InvalidOperationException && ex.Message == "WINDOWS_OPERATION_REPARSE_REFUSED" ? ex.Message : "INSTALL_COPY_MANIFEST_INVALID";
            return r with { Code = code, Detail = Explain(code) };
        }
    }


    // Recover only the exact, single completed first-install state produced by
    // the protected R19 lifecycle. No reconstruction from version numbers,
    // registry hints or component presence. Paired and ambiguous history
    // remain blocked until an independent current pairing witness is available.
    internal sealed record InitialStateProof(string Path, byte[] Bytes, string Transaction, string DataRoot, string InstallRoot, bool Paired, string WitnessSha, string Correlation, string PlanSha, string ResultSha);
    static void RequireInitial(bool condition, [System.Runtime.CompilerServices.CallerLineNumber] int line = 0)
    {
        if (!condition) throw new InvalidOperationException("INSTALL_INITIAL_STATE_PROOF_UNVERIFIED_" + line);
    }
    static string RecoveryHash(string path)
    {
        RequireInitial(Exists(path) && (File.GetAttributes(path) & FileAttributes.Directory) == 0);
        using var stream = File.OpenRead(path);
        return Convert.ToHexStringLower(SHA256.HashData(stream));
    }
    static JsonDocument ReadRecoveryJson(string path, int limit = 1024 * 1024)
    {
        RequireInitial(Exists(path) && (File.GetAttributes(path) & FileAttributes.Directory) == 0);
        var info = new FileInfo(path);
        RequireInitial(info.Length > 0 && info.Length <= limit);
        return ParseProofJson(File.ReadAllBytes(path));
    }
    static JsonDocument ParseProofJson(byte[] bytes)
    {
        var doc = WindowsOperationGate.ParseUtf8Json(bytes);
        try
        {
            void Unique(JsonElement el)
            {
                if (el.ValueKind == JsonValueKind.Object)
                {
                    var names = new HashSet<string>(StringComparer.Ordinal);
                    foreach (var p in el.EnumerateObject()) { RequireInitial(names.Add(p.Name)); Unique(p.Value); }
                }
                else if (el.ValueKind == JsonValueKind.Array)
                    foreach (var item in el.EnumerateArray()) Unique(item);
            }
            RequireInitial(doc.RootElement.ValueKind == JsonValueKind.Object);
            Unique(doc.RootElement);
            return doc;
        }
        catch { doc.Dispose(); throw; }
    }
    static bool ExactBool(JsonElement el, string key, bool value) =>
        el.TryGetProperty(key, out var p) && p.ValueKind == (value ? JsonValueKind.True : JsonValueKind.False);

    // The journal itself must be private, not merely present. Check every
    // ancestor for reparse, replacement rights and trusted ownership. Program
    // files may inherit Windows servicing authority but not other writers.
    static void AssertProofPath(string path, bool privateLeaf, bool program = false, bool ancestorOnly = false)
    {
        RequireInitial(Exists(path));
        using var identity = WindowsIdentity.GetCurrent();
        var trusted = new[] { identity.User!.Value, "S-1-5-18", "S-1-5-32-544" };
        const string servicing = "S-1-5-80-956008885-3418522649-1831038044-1853292631-2271478464";
        const FileSystemRights replace = FileSystemRights.DeleteSubdirectoriesAndFiles | FileSystemRights.Delete | FileSystemRights.ChangePermissions | FileSystemRights.TakeOwnership;
        const FileSystemRights write = replace | FileSystemRights.WriteData | FileSystemRights.AppendData | FileSystemRights.WriteExtendedAttributes | FileSystemRights.WriteAttributes;
        for (string? p = path; p != null; p = Path.GetDirectoryName(p))
        {
            bool leaf = Same(p, path) && !ancestorOnly;
            var acl = (File.GetAttributes(p) & FileAttributes.Directory) != 0
                ? (FileSystemSecurity)new DirectoryInfo(p).GetAccessControl(AccessControlSections.Owner | AccessControlSections.Access)
                : new FileInfo(p).GetAccessControl(AccessControlSections.Owner | AccessControlSections.Access);
            var owner = acl.GetOwner(typeof(SecurityIdentifier)).Value;
            RequireInitial(acl.AreAccessRulesCanonical && (trusted.Contains(owner) || (!leaf && owner == servicing)));
            if (leaf && privateLeaf) RequireInitial(acl.AreAccessRulesProtected);
            foreach (FileSystemAccessRule ace in acl.GetAccessRules(true, true, typeof(SecurityIdentifier)))
            {
                if (ace.AccessControlType != AccessControlType.Allow || trusted.Contains(ace.IdentityReference.Value) ||
                    (ace.PropagationFlags & PropagationFlags.InheritOnly) != 0) continue;
                if (!leaf && ace.IdentityReference.Value == servicing) continue;
                if (leaf && program && ace.IdentityReference.Value == servicing && ace.IsInherited) continue;
                RequireInitial(!(leaf && privateLeaf) && (ace.FileSystemRights & (leaf ? write : replace)) == 0);
            }
        }
    }
    internal static InitialStateProof ProveMissingInitialState(string install, string data, bool reconcileCommit = false)
    {
        install = Canonical(install); data = Canonical(data);
        RequireInitial(!Same(install, data) && !install.StartsWith(data + "\\", StringComparison.OrdinalIgnoreCase) &&
            !data.StartsWith(install + "\\", StringComparison.OrdinalIgnoreCase));
        var drive = new DriveInfo(Path.GetPathRoot(data)!);
        var programDrive = new DriveInfo(Path.GetPathRoot(install)!);
        RequireInitial(drive.DriveType == DriveType.Fixed && drive.DriveFormat == "NTFS" &&
            programDrive.DriveType == DriveType.Fixed && programDrive.DriveFormat == "NTFS");
        var state = Path.Combine(data, State);
        RequireInitial(Exists(state) == reconcileCommit);
        // Only a new, protected confirmed witness can extend the exact
        // initial-install proof to a paired installation. Existing credentials
        // alone remain insufficient; pending pairing/disaster always blocks.
        WindowsOperationGate.AssertNoDisaster(data);
        WindowsOperationGate.AssertNoPairing(data);
        var witnessPath = Path.Combine(data, @"setup\pairing-resume-v1\confirmed-state.json");
        bool pairedWitness = Exists(witnessPath);
        RequireInitial(!reconcileCommit || !pairedWitness);
        foreach (var root in new[] { data, DefaultData }.Distinct(StringComparer.OrdinalIgnoreCase))
        {
            foreach (var rel in new[] { @"setup\maintenance-only-component-receipt-v1.json", @"Installer\disaster-v1\current.json" })
                RequireInitial(!Exists(Path.Combine(root, rel)));
            if (!pairedWitness || !Same(root, data))
                foreach (var rel in new[] { @"runtime\runtime-config.json", @"runtime\runtime-token.private", @"runtime\local-token.private",
                    @"print-worker\secret.dat", @"print-worker\config.json", @"setup\pairing-resume-v1" })
                    RequireInitial(!Exists(Path.Combine(root, rel)));
        }
        // Prevent deleting/replacing the proof or the recovered state via a
        // writable parent. No existing directory ACL is altered by recovery.
        AssertProofPath(Path.GetDirectoryName(state)!, false, ancestorOnly: true);
        var logs = Path.Combine(data, "Installer", "logs");
        AssertProofPath(logs, false, ancestorOnly: true);
        var candidates = new List<string>();
        foreach (var dir in Directory.EnumerateDirectories(logs, "ins-*"))
        {
            RequireInitial(Regex.IsMatch(Path.GetFileName(dir), "^ins-[0-9]{8}T[0-9]{6}Z-[a-f0-9]{10}$"));
            _ = Exists(dir);
            // A second plan or durable intent makes the history ambiguous.
            if (Exists(Path.Combine(dir, "update-plan.json")) || Exists(Path.Combine(dir, "wrapper-intent.json")) ||
                Exists(Path.Combine(dir, "core-intent.json"))) candidates.Add(dir);
            RequireInitial(candidates.Count <= 1);
        }
        RequireInitial(candidates.Count == 1);
        var txdir = candidates.Single();
        var tx = Path.GetFileName(txdir);
        AssertProofPath(txdir, true);
        string Evidence(string rel)
        {
            var path = Path.Combine(txdir, rel);
            AssertProofPath(path, false);
            return path;
        }
        using var planDoc = ReadRecoveryJson(Evidence("update-plan.json"));
        var plan = planDoc.RootElement;
        var corr = Text(plan, "correlation_id");
        var version = Text(plan, "package_version");
        RequireInitial(Text(plan, "format") == "sokna-windows-install-plan-v3" && plan.GetProperty("schema_version").GetInt32() == 3 &&
            Text(plan, "transaction_id") == tx && Regex.IsMatch(corr, "^corr-[a-f0-9]{32}$") && Text(plan, "mode") == "install" &&
            Same(Canonical(Text(plan, "install_root")), install) && Same(Canonical(Text(plan, "shell_root")), install) &&
            Same(Canonical(Text(plan, "data_root")), data) && Regex.IsMatch(version, @"^\d+\.\d+\.\d+$"));
        var planSha = RecoveryHash(Evidence("update-plan.json"));
        using var coreDoc = ReadRecoveryJson(Evidence("core-intent.json"));
        using var wrapDoc = ReadRecoveryJson(Evidence("wrapper-intent.json"));
        using var commitDoc = ReadRecoveryJson(Evidence("state-commit-intent.json"));
        var core = coreDoc.RootElement; var wrapper = wrapDoc.RootElement; var commit = commitDoc.RootElement;
        foreach (var el in new[] { core, wrapper, commit })
            RequireInitial(Text(el, "transaction_id") == tx && Text(el, "correlation_id") == corr);
        RequireInitial(Text(core, "format") == "sokna-windows-core-intent-v1" &&
            Text(core, "plan_sha256") == planSha && Text(core, "mode") == "install" &&
            Same(Canonical(Text(core, "install_root")), install) && Same(Canonical(Text(core, "data_root")), data) &&
            ExactBool(core, "old_state_exists", false) && Text(core, "old_state_sha256") == "" && ExactBool(core, "first_recovery_provision", true));
        RequireInitial(Text(wrapper, "format") == "sokna-windows-wrapper-intent-v1" &&
            Text(wrapper, "plan_sha256") == planSha && wrapper.GetProperty("legacy_snapshot").ValueKind == JsonValueKind.Null);
        RequireInitial(Text(commit, "format") == "sokna-windows-state-commit-intent-v1" && Text(commit, "before_sha256") == "");
        RequireInitial(!Exists(Path.Combine(txdir, @"rollback\windows-services-state.before.json")) &&
            !Exists(Path.Combine(txdir, "lifecycle-child-result.json")));
        var targetPath = Evidence(@"rollback\windows-services-state.target.json");
        RequireInitial(new FileInfo(targetPath).Length is > 0 and <= 1024 * 1024);
        var bytes = File.ReadAllBytes(targetPath);
        RequireInitial(Text(commit, "target_sha256") == Convert.ToHexStringLower(SHA256.HashData(bytes)));
        if (reconcileCommit)
        {
            AssertProofPath(state, false);
            RequireInitial(File.ReadAllBytes(state).SequenceEqual(bytes));
        }
        using var stateDoc = ReadRecoveryJson(targetPath);
        var marker = stateDoc.RootElement;
        RequireInitial(Text(marker, "format") == "sokna-windows-services-install-state-v2" &&
            Text(marker, "package_owner") == "windows-services-packaging" && Text(marker, "package_version") == version &&
            Text(marker, "transaction_id") == tx && ExactBool(marker, "paired", false) &&
            Text(marker, "local_base_url") == "" && Text(marker, "paired_at_utc") == "" &&
            Text(marker, "pairing_lifecycle") == "" && !marker.TryGetProperty("last_pairing_id", out _) &&
            !marker.TryGetProperty("pending_pairing_id", out _) && !marker.TryGetProperty("pairing_phase", out _) &&
            ExactBool(marker, "external_infrastructure_mutated", false) && ExactBool(marker, "business_data_mutated", false) &&
            Same(Canonical(Text(marker, "install_root")), install) && Same(Canonical(Text(marker, "data_root")), data));
        var resultPath = Evidence("install-result.json");
        var resultSha = RecoveryHash(resultPath);
        using var resultDoc = ReadRecoveryJson(resultPath);
        var result = resultDoc.RootElement;
        RequireInitial(Text(result, "format") == "sokna-install-result-v1" && Text(result, "transaction_id") == tx &&
            Text(result, "correlation_id") == corr && Text(result, "status") == "completed" &&
            result.GetProperty("exit_code").GetInt32() == 0 && ExactBool(result, "rollback_complete", false));
        using var exitDoc = ReadRecoveryJson(Evidence("wrapper-core-exited.json"));
        using var retireDoc = ReadRecoveryJson(Evidence("legacy-retirement-completed.json"));
        RequireInitial(Text(exitDoc.RootElement, "format") == "sokna-windows-core-exit-v1" &&
            Text(exitDoc.RootElement, "transaction_id") == tx && exitDoc.RootElement.GetProperty("exit_code").GetInt32() == 0 &&
            Text(retireDoc.RootElement, "format") == "sokna-windows-legacy-retirement-v1" &&
            Text(retireDoc.RootElement, "transaction_id") == tx && ExactBool(retireDoc.RootElement, "legacy_present", false) &&
            ExactBool(retireDoc.RootElement, "completed", true));
        // The outer Host must have verified the exact child result. A core
        // commit alone is not enough to recover a missing installation marker.
        var eventPath = Evidence("system-events.jsonl");
        RequireInitial(new FileInfo(eventPath).Length is > 0 and <= 4 * 1024 * 1024);
        int completed = 0, queueRecorded = 0;
        foreach (var line in File.ReadLines(eventPath))
        {
            if (string.IsNullOrWhiteSpace(line)) continue;
            using var ev = JsonDocument.Parse(line);
            var e = ev.RootElement;
            if (Text(e, "event_name") == "local_adoption_queue_recorded")
            {
                RequireInitial(Text(e, "transaction_id") == tx && Text(e, "correlation_id") == corr);
                queueRecorded++;
            }
            if (Text(e, "event_name") != "powershell_lifecycle_completed") continue;
            RequireInitial(Text(e, "transaction_id") == tx && Text(e, "correlation_id") == corr &&
                Text(e, "result") == "completed" && e.GetProperty("data").GetProperty("exit_code").GetInt32() == 0 &&
                ExactBool(e.GetProperty("data"), "receipt_verified", true));
            completed++;
        }
        var reconciledPath = Path.Combine(txdir, "host-reconciled.json");
        bool hasReconciled = Exists(reconciledPath);
        if (reconcileCommit || hasReconciled)
        {
            // Only a fully completed, unambiguous wrapper can be reconciled.
            // This does not invent an exit code for a killed Host or rerun
            // any Local adoption, writer, or component action.
            RequireInitial(completed == 0 && queueRecorded == 1);
            var post = result.GetProperty("post_install_local_adoption");
            RequireInitial(Text(post, "state") is "queued" or "skipped" or "deferred");
            RequireInitial(ExactBool(post, "windows_components_committed", true) &&
                ExactBool(post, "windows_rollback_performed", false) &&
                ExactBool(post, "activation_performed", false) &&
                ExactBool(post, "database_mutation_performed", false) &&
                ExactBool(post, "public_mutation_performed", false) &&
                ExactBool(post, "legacy_print_service_retired", false));
            if (reconcileCommit) RequireInitial(!hasReconciled);
            else
            {
                using var rd = ReadRecoveryJson(Evidence("host-reconciled.json"));
                RequireInitial(ReconciledReceiptMatches(rd.RootElement, tx, corr, planSha, resultSha, Text(commit, "target_sha256")));
            }
        }
        else RequireInitial(completed == 1);

        string ProgramFile(string relative)
        {
            relative = relative.Replace('/', '\\');
            RequireInitial(!Path.IsPathRooted(relative) && !relative.Contains(':') &&
                relative.Split('\\').All(x => x is not ("" or "." or "..")));
            var p = Canonical(Path.Combine(install, relative));
            RequireInitial(p.StartsWith(install + "\\", StringComparison.OrdinalIgnoreCase));
            AssertProofPath(p, false, program: true);
            return p;
        }
        using var payloadDoc = ReadRecoveryJson(ProgramFile("payload-manifest.json"));
        var payload = payloadDoc.RootElement;
        RequireInitial(Text(payload, "format") == "sokna-windows-services-shell-v3" && Text(payload, "package_version") == version);
        var files = payload.GetProperty("files").EnumerateArray().ToDictionary(x => Text(x, "path"), StringComparer.OrdinalIgnoreCase);
        RequireInitial(files.Count == 36);
        foreach (var (rel, row) in files)
        {
            var p = ProgramFile(rel);
            RequireInitial(row.GetProperty("size").GetInt64() == new FileInfo(p).Length &&
                Text(row, "sha256") == RecoveryHash(p));
        }
        RequireInitial(Text(wrapper, "core_sha256") == Text(files["setup-windows-components-core-v5.ps1"], "sha256"));
        using var manifestDoc = ReadRecoveryJson(ProgramFile("windows-services-component-manifest-v2.json"));
        var manifest = manifestDoc.RootElement;
        RequireInitial(Text(manifest, "format") == "sokna-windows-component-manifest-v2" &&
            Text(manifest, "package_version") == version);
        var ids = new Dictionary<string, string>(StringComparer.Ordinal)
        {
            ["runtime"] = @"Runtime\SoknaRuntimeService.exe",
            ["print-agent"] = @"PrintAgent\Service\Sokna.PrintAgent.Service.exe",
            ["maintenance"] = @"Maintenance\App\SoknaMaintenanceSupervisor.exe",
            ["maintenance-update-engine"] = @"Maintenance\App\SoknaMaintenanceUpdateEngine.exe",
            ["maintenance-recovery-console"] = @"Maintenance\Recovery\SoknaMaintenanceRecoveryConsole.exe"
        };
        var planned = plan.GetProperty("components").EnumerateArray().ToDictionary(x => Text(x, "component_id"), StringComparer.Ordinal);
        var done = result.GetProperty("components").EnumerateArray().ToDictionary(x => Text(x, "component_id"), StringComparer.Ordinal);
        var actual = manifest.GetProperty("components").EnumerateArray().ToDictionary(x => Text(x, "component_id"), StringComparer.Ordinal);
        var stateActions = marker.GetProperty("component_actions").EnumerateArray().ToDictionary(x => Text(x, "component_id"), StringComparer.Ordinal);
        RequireInitial(planned.Count == 5 && done.Count == 5 && actual.Count == 5 && stateActions.Count == 3);
        foreach (var (id, relative) in ids)
        {
            var m = actual[id]; var u = planned[id]; var receipt = done[id];
            RequireInitial(Text(m, "installed_primary").Replace('/', '\\') == relative && Text(u, "action") == "INSTALL" &&
                Text(receipt, "action") == "INSTALL" && Text(u, "installed_sha256") == "" &&
                Text(receipt, "before_sha256") == "" && Text(u, "target_version") == Text(m, "version") &&
                Text(receipt, "target_version") == Text(m, "version"));
            var pin = Text(files[Text(m, "payload_primary")], "sha256");
            var exe = ProgramFile(relative);
            RequireInitial(pin == Text(u, "target_sha256") && pin == Text(receipt, "target_sha256") && pin == RecoveryHash(exe));
            if (id is "runtime" or "print-agent" or "maintenance")
            {
                var action = stateActions[id];
                RequireInitial(Text(action, "action") == "INSTALL" && Text(action, "version") == Text(m, "version") && Text(action, "sha256") == pin);
                var serviceName = Text(m, "service_name");
                var requiredName = id == "runtime" ? "SoknaRuntime" : id == "print-agent" ? "SoknaPrintWorker" : "SoknaMaintenanceSupervisor";
                RequireInitial(serviceName == requiredName);
                using var k = Registry.LocalMachine.OpenSubKey(@"SYSTEM\CurrentControlSet\Services\" + serviceName);
                RequireInitial(k != null && RegistrationMatches(id, Convert.ToString(k.GetValue("ImagePath")) ?? "", exe, data));
                if (id == "runtime") RequireInitial(Convert.ToInt32(k!.GetValue("Start", -1)) == 3 ||
                    (pairedWitness && Convert.ToInt32(k.GetValue("Start", -1)) == 2));
                if (pairedWitness && id == "print-agent") RequireInitial(Convert.ToInt32(k!.GetValue("Start", -1)) == 2);
            }
        }
        // Current durable Print root must match, including custom installations.
        AssertOperationalRoots(new Result(install, data, "OK", "", true, false, version, version, []));
        // Re-read the exact target after all evidence checks; do not restore a
        // file whose bytes changed during proof construction.
        RequireInitial(Exists(state) == reconcileCommit && RecoveryHash(targetPath) == Text(commit, "target_sha256") &&
            RecoveryHash(resultPath) == resultSha);
        if (reconcileCommit) RequireInitial(File.ReadAllBytes(state).SequenceEqual(bytes));
        if (!pairedWitness) return new InitialStateProof(state, bytes, tx, data, install, false, "", corr, planSha, resultSha);

        // The confirmed witness lives in the same private pairing directory.
        // It contains no token/ticket, only the exact marker and hashes.
        AssertProofPath(Path.GetDirectoryName(witnessPath)!, true);
        AssertProofPath(witnessPath, false);
        var witnessBytes = File.ReadAllBytes(witnessPath);
        RequireInitial(witnessBytes.Length is > 0 and <= 131072);
        using var witnessDoc = ParseProofJson(witnessBytes);
        var witness = witnessDoc.RootElement;
        string witnessSha = Convert.ToHexStringLower(SHA256.HashData(witnessBytes));
        var pairingId = Text(witness, "pairing_id");
        var origin = Text(witness, "origin");
        RequireInitial(Text(witness, "format") == "sokna-pairing-confirmed-state-v1" &&
            Text(witness, "transaction_id") == tx && Regex.IsMatch(pairingId, "^wsp-[a-f0-9]{24}$") &&
            Same(Canonical(Text(witness, "install_root")), install) && Same(Canonical(Text(witness, "data_root")), data) &&
            Text(witness, "initial_state_sha256") == Text(commit, "target_sha256") &&
            Text(witness, "manifest_sha256") == RecoveryHash(ProgramFile("payload-manifest.json")));
        RequireInitial(Uri.TryCreate(origin, UriKind.Absolute, out var uri) && uri.IsLoopback &&
            uri.Scheme is "http" or "https" && uri.Port is >= 1024 and <= 65535 &&
            uri.AbsolutePath == "/" && uri.Query == "" && uri.Fragment == "" && uri.UserInfo == "");
        var pairedBytes = Convert.FromBase64String(Text(witness, "state_base64"));
        RequireInitial(pairedBytes.Length is > 0 and <= 65536 && Text(witness, "state_sha256") == Convert.ToHexStringLower(SHA256.HashData(pairedBytes)));
        using var pairedDoc = ParseProofJson(pairedBytes);
        var pairedState = pairedDoc.RootElement;
        var changed = new HashSet<string>(StringComparer.Ordinal)
        { "paired", "paired_at_utc", "local_base_url", "pairing_lifecycle", "pairing_phase", "last_pairing_id", "print_data_root" };
        foreach (var p in marker.EnumerateObject())
            if (!changed.Contains(p.Name))
                RequireInitial(pairedState.TryGetProperty(p.Name, out var next) && JsonElement.DeepEquals(p.Value, next));
        foreach (var p in pairedState.EnumerateObject())
            RequireInitial(changed.Contains(p.Name) || marker.TryGetProperty(p.Name, out _));
        RequireInitial(ExactBool(pairedState, "paired", true) && Text(pairedState, "pairing_phase") == "confirmed" &&
            Text(pairedState, "last_pairing_id") == pairingId && Text(pairedState, "pairing_lifecycle") == "independent-v1" &&
            Text(pairedState, "local_base_url") == origin && DateTimeOffset.TryParse(Text(pairedState, "paired_at_utc"), out _) &&
            Same(Canonical(Text(pairedState, "print_data_root")), Path.Combine(data, "print-worker")));
        var paths = new Dictionary<string, string>(StringComparer.Ordinal)
        {
            ["runtime_config"] = Path.Combine(data, @"runtime\runtime-config.json"),
            ["runtime_token"] = Path.Combine(data, @"runtime\runtime-token.private"),
            ["local_token"] = Path.Combine(data, @"runtime\local-token.private"),
            ["print_config"] = Path.Combine(data, @"print-worker\config.json"),
            ["print_secret"] = Path.Combine(data, @"print-worker\secret.dat"),
            ["runtime_exe"] = ProgramFile(ids["runtime"]),
            ["print_exe"] = ProgramFile(ids["print-agent"])
        };
        var credentialHashes = witness.GetProperty("hashes");
        RequireInitial(credentialHashes.ValueKind == JsonValueKind.Object && credentialHashes.EnumerateObject().Count() == paths.Count);
        foreach (var (key, file) in paths)
        {
            AssertProofPath(file, false, program: key.EndsWith("_exe", StringComparison.Ordinal));
            RequireInitial(Text(credentialHashes, key) == RecoveryHash(file));
        }
        RequireInitial(!Exists(state) && RecoveryHash(witnessPath) == witnessSha);
        // Eligibility is read-only. Elevated Host additionally requires the
        // authenticated live Print probe before it can create the marker.
        return new InitialStateProof(state, pairedBytes, tx, data, install, true, witnessSha, corr, planSha, resultSha);
    }

    static bool ReconciledReceiptMatches(JsonElement row, string tx, string corr, string planSha, string resultSha, string stateSha) =>
        Text(row, "format") == "sokna-windows-host-reconciled-v1" &&
        Text(row, "transaction_id") == tx && Text(row, "correlation_id") == corr &&
        Text(row, "plan_sha256") == planSha && Text(row, "result_sha256") == resultSha &&
        Text(row, "state_sha256") == stateSha && ExactBool(row, "receipt_verified", true) &&
        ExactBool(row, "original_host_exit_unknown", true);

    // Check only the current committed transaction, never select a historical
    // transaction by timestamp. Older products without durable intents keep
    // their existing admission behavior.
    static bool NeedsHostReconciliation(string data, string tx)
    {
        if (!Regex.IsMatch(tx, "^ins-[0-9]{8}T[0-9]{6}Z-[a-f0-9]{10}$")) return false;
        var dir = Path.Combine(data, "Installer", "logs", tx);
        var commit = Path.Combine(dir, "state-commit-intent.json");
        if (!Exists(commit)) return false;
        var events = Path.Combine(dir, "system-events.jsonl");
        if (Exists(events))
        {
            RequireInitial(new FileInfo(events).Length is > 0 and <= 4 * 1024 * 1024);
            foreach (var line in File.ReadLines(events))
            {
                if (string.IsNullOrWhiteSpace(line)) continue;
                using var d = JsonDocument.Parse(line);
                var e = d.RootElement;
                if (Text(e, "event_name") == "powershell_lifecycle_completed" &&
                    Text(e, "transaction_id") == tx && Text(e, "result") == "completed" &&
                    e.GetProperty("data").GetProperty("exit_code").GetInt32() == 0 &&
                    ExactBool(e.GetProperty("data"), "receipt_verified", true)) return false;
            }
        }
        var reconciled = Path.Combine(dir, "host-reconciled.json");
        if (Exists(reconciled))
        {
            AssertProofPath(dir, true);
            AssertProofPath(reconciled, false);
            using var r = ReadRecoveryJson(reconciled);
            using var c = ReadRecoveryJson(commit);
            RequireInitial(ReconciledReceiptMatches(r.RootElement, tx, Text(c.RootElement, "correlation_id"),
                RecoveryHash(Path.Combine(dir, "update-plan.json")), RecoveryHash(Path.Combine(dir, "install-result.json")),
                Text(c.RootElement, "target_sha256")));
            return false;
        }
        return true;
    }

    static bool CanRestoreInitialState(string install, string data, out string diagnostic)
    {
        try { _ = ProveMissingInitialState(install, data); diagnostic = "INITIAL_STATE_PROOF_OK"; return true; }
        catch (Exception ex)
        {
            diagnostic = Regex.IsMatch(ex.Message, "^INSTALL_INITIAL_STATE_PROOF_UNVERIFIED_[0-9]{1,5}$") ? ex.Message : "INSTALL_INITIAL_STATE_PROOF_" + ex.GetType().Name;
            return false;
        }
    }

    internal static Result Inspect(string proposedRoot, bool requireSelectedRoot = true, bool validatePairingGate = true, string? selectedData = null)
    {
        string install = "نامشخص", data = DefaultData;
        bool existing = false; bool? paired = null; string version = "نامشخص", shellVersion = "نامشخص";
        var installs = new List<string>(); var dataRoots = new List<string>();
        var registryInstalls = new List<string>(); var registryData = new List<string>(); var notes = new List<string>();
        bool printService = false; var printRoots = new List<string>();
        string[] Evidence() => installs.Select(x => "Program (SCM/state): " + x).Concat(dataRoots.Select(x => "Data: " + x))
            .Concat(registryInstalls.Select(x => "Program (registry): " + x)).Concat(registryData.Select(x => "Data (registry hint): " + x))
            .Concat(notes).Distinct(StringComparer.OrdinalIgnoreCase).ToArray();
        try
        {
            var proposed = Canonical(proposedRoot);
            foreach (var (name, relative) in Services)
            {
                using var service = Registry.LocalMachine.OpenSubKey(@"SYSTEM\CurrentControlSet\Services\" + name);
                if (service == null) continue;
                existing = true;
                var cmd = Command(Convert.ToString(service.GetValue("ImagePath")) ?? "");
                installs.Add(ParentOfKnown(cmd.Exe, relative));
                _ = Exists(cmd.Exe);
                if (name == "SoknaRuntime") dataRoots.Add(RuntimeData(cmd.Arguments));
                else if (name == "SoknaMaintenanceSupervisor") dataRoots.Add(MaintenanceData(cmd.Arguments));
                else if (cmd.Arguments.Length != 0) throw new InvalidOperationException("INSTALL_SERVICE_COMMAND_UNSAFE");
                if (name == "SoknaPrintWorker")
                {
                    printService = true;
                    if (service.GetValue("Environment") is string[] serviceEnvironment)
                        foreach (var item in serviceEnvironment)
                        {
                            var eq = item.IndexOf('=');
                            if (eq > 0 && (item[..eq].Equals("SOKNA_PRINT_WORKER_DATA_ROOT", StringComparison.OrdinalIgnoreCase) || item[..eq].Equals("SOKNA_PRINT_AGENT_DATA_ROOT", StringComparison.OrdinalIgnoreCase)))
                                printRoots.Add(ParentOfKnown(item[(eq + 1)..], "print-worker"));
                        }
                }
            }
            foreach (var view in new[] { RegistryView.Registry64, RegistryView.Registry32 })
            {
                using var hive = RegistryKey.OpenBaseKey(RegistryHive.LocalMachine, view);
                using var registration = hive.OpenSubKey(Uninstall);
                var location = Convert.ToString(registration?.GetValue("InstallLocation"));
                if (!string.IsNullOrWhiteSpace(location)) registryInstalls.Add(Canonical(location));
                var priorData = Convert.ToString(registration?.GetValue("SoknaDataRoot"));
                if (!string.IsNullOrWhiteSpace(priorData)) registryData.Add(Canonical(priorData));
                foreach (var key in new[] { @"SOFTWARE\Sokna\Local\PrintWorker", @"SOFTWARE\Sokna\PrintAgent" })
                {
                    using var print = hive.OpenSubKey(key);
                    var printData = Convert.ToString(print?.GetValue("DataRoot"));
                    if (!string.IsNullOrWhiteSpace(printData)) printRoots.Add(ParentOfKnown(printData, "print-worker"));
                }
            }
            foreach (var name in new[] { "SOKNA_PRINT_WORKER_DATA_ROOT", "SOKNA_PRINT_AGENT_DATA_ROOT" })
            {
                var value = Environment.GetEnvironmentVariable(name, EnvironmentVariableTarget.Machine);
                if (!string.IsNullOrWhiteSpace(value)) printRoots.Add(ParentOfKnown(value, "print-worker"));
            }
            if (printService && printRoots.Count == 0) printRoots.Add(Canonical(DefaultData));
            dataRoots.AddRange(printRoots);
            // Weak registration hints only count as data candidates if real
            // Windows Services evidence is retained at that exact directory.
            foreach (var hint in registryData.Distinct(StringComparer.OrdinalIgnoreCase))
                if (HasData(hint)) dataRoots.Add(hint); else notes.Add("Stale empty data hint ignored: " + hint);
            if (HasData(DefaultData)) dataRoots.Add(Canonical(DefaultData));
            if (!string.IsNullOrWhiteSpace(selectedData))
            {
                var hint = Canonical(selectedData);
                if (!Exists(Path.Combine(hint, State))) throw new InvalidOperationException("INSTALL_SELECTED_DATA_UNVERIFIED");
                dataRoots.Add(hint);
            }
            data = Choose(dataRoots, DefaultData, "INSTALL_DATA_ROOT_CONFLICT");
            _ = Exists(data);
            string? recordedInstall = null;
            string committedTransaction = "";
            var statePath = Path.Combine(data, State);
            bool stateExists = Exists(statePath);
            if (stateExists)
            {
                existing = true;
                using var doc = WindowsOperationGate.ParseUtf8Json(File.ReadAllBytes(statePath));
                var state = doc.RootElement;
                if (state.ValueKind != JsonValueKind.Object || Text(state, "format") is not ("sokna-windows-services-install-state-v1" or "sokna-windows-services-install-state-v2") ||
                    Text(state, "package_owner") != "windows-services-packaging" ||
                    !state.TryGetProperty("paired", out var status) || status.ValueKind is not (JsonValueKind.True or JsonValueKind.False))
                    throw new InvalidOperationException("INSTALL_STATE_UNVERIFIED");
                var stateInstall = Text(state,"install_root"); var stateData = Text(state,"data_root");
                if (stateInstall.Length == 0 || stateData.Length == 0 || !Same(Canonical(stateData), data))
                    throw new InvalidOperationException("INSTALL_STATE_ROOT_CONFLICT");
                recordedInstall = Canonical(stateInstall);
                if (installs.Any(x => !Same(x, recordedInstall))) throw new InvalidOperationException("INSTALL_STATE_ROOT_CONFLICT");
                installs.Add(recordedInstall);
                paired = status.GetBoolean();
                committedTransaction = Text(state, "transaction_id");
                var v = ComparableVersion(Text(state,"package_version"));
                version = v.EndsWith(".0", StringComparison.Ordinal) ? v[..^2] : v;
            }
            // SCM and committed state are stronger than an uninstall path.
            // A second real program tree is a conflict, an empty stale hint is not.
            var strong = installs.Distinct(StringComparer.OrdinalIgnoreCase).ToArray();
            if (strong.Length > 0)
            {
                install = Choose(strong, proposed, "INSTALL_ROOT_CONFLICT");
                foreach (var hint in registryInstalls.Distinct(StringComparer.OrdinalIgnoreCase))
                    if (!Same(hint, install))
                    {
                        if (HasProgram(hint)) throw new InvalidOperationException("INSTALL_ROOT_CONFLICT");
                        notes.Add("Stale program registration ignored: " + hint);
                    }
                if (!Same(install, proposed) && HasProgram(proposed)) throw new InvalidOperationException("INSTALL_ROOT_CONFLICT");
            }
            else
            {
                var physical = registryInstalls.Append(proposed).Distinct(StringComparer.OrdinalIgnoreCase).Where(HasProgram).ToArray();
                var shellHints = registryInstalls.Append(proposed).Distinct(StringComparer.OrdinalIgnoreCase).Where(HasShell).ToArray();
                install = Choose(physical.Length > 0 ? physical : shellHints, proposed, "INSTALL_ROOT_CONFLICT");
            }
            _ = Exists(install);
            if (Same(install, data) || install.StartsWith(data + "\\", StringComparison.OrdinalIgnoreCase) || data.StartsWith(install + "\\", StringComparison.OrdinalIgnoreCase))
                throw new InvalidOperationException("INSTALL_ROOT_OVERLAP");
            existing |= HasProgram(install) || HasData(data);
            if (!stateExists && existing)
            {
                if (!requireSelectedRoot || Same(install, proposed))
                {
                    if (CanRestoreInitialState(install, data, out var diagnostic))
                        throw new InvalidOperationException("INSTALL_STATE_RECOVERABLE");
                    notes.Add(diagnostic);
                }
                throw new InvalidOperationException("INSTALL_STATE_MISSING_WITH_EVIDENCE");
            }
            if (!stateExists) paired = false;
            if (stateExists && paired == false && (!requireSelectedRoot || Same(install, proposed)) &&
                NeedsHostReconciliation(data, committedTransaction))
            {
                try { _ = ProveMissingInitialState(install, data, reconcileCommit: true); }
                catch { throw new InvalidOperationException("INSTALL_COMMIT_UNVERIFIED"); }
                throw new InvalidOperationException("INSTALL_COMMIT_RECONCILABLE");
            }
            var uiPath = Path.Combine(install, "SoknaSetupUi.exe");
            if (Exists(uiPath))
            {
                var v = ComparableVersion(FileVersionInfo.GetVersionInfo(uiPath).FileVersion ?? "");
                shellVersion = v.EndsWith(".0", StringComparison.Ordinal) ? v[..^2] : v;
                if (shellVersion == "نامشخص" && version == "نامشخص") throw new InvalidOperationException("INSTALL_SHELL_VERSION_UNVERIFIED");
            }
            if (validatePairingGate)
            {
                WindowsOperationGate.AssertNoDisaster(data);
                WindowsOperationGate.AssertNoPairing(data);
            }
            if (requireSelectedRoot && !Same(install, proposed)) throw new InvalidOperationException("INSTALL_SELECT_DETECTED_ROOT");
            return new(install, data, "OK", existing ? "نصب موجود و مسیرهای واقعی شناسایی شدند؛ برنامه تغییر اجزا جداگانه بررسی می‌شود." : "شاهدی از نصب عملیاتی قبلی یافت نشد؛ مسیر نصب جدید آماده بررسی است.", existing, paired, version, shellVersion, Evidence());
        }
        catch (Exception ex)
        {
            var code = ex is InvalidOperationException && Regex.IsMatch(ex.Message, "^(INSTALL_|WINDOWS_|DISASTER_)[A-Z_]{1,70}$") ? ex.Message : ex is JsonException ? "INSTALL_STATE_UNVERIFIED" : "INSTALL_INSPECTION_FAILED";
            return new(install, data, code, Explain(code), existing, null, version, shellVersion, Evidence());
        }
    }
    internal static string Explain(string code) => code switch
    {
        "INSTALL_ROOT_CONFLICT" => "شواهد مسیر برنامه با یکدیگر تعارض دارند. هیچ نصب یا حذفی انجام ندهید؛ مسیرهای ثبت سرویس و نصب قبلی باید با گزارش عیب‌یابی بررسی شوند.",
        "INSTALL_DATA_ROOT_CONFLICT" or "INSTALL_STATE_ROOT_CONFLICT" => "مسیرهای داده یا هویت ثبت‌شده با هم تعارض دارند؛ داده و اتصال قبلی حفظ می‌شوند. مسیر معتبر باید پیش از تعمیر احراز شود.",
        "INSTALL_COMMIT_RECONCILABLE" => "نصب اجزا کامل و احراز شده اما تأیید نهایی Host ثبت نشده است. می‌توانید تأیید همان تراکنش را تکمیل کنید؛ فایل یا سرویس تغییر نمی‌کند.",
        "INSTALL_COMMIT_UNVERIFIED" => "نتیجه قطعی تراکنش قبل احراز نشد. نصب یا حذف مجدد را اجرا نکنید؛ گزارش همان تراکنش محفوظ است.",
        "INSTALL_STATE_RECOVERABLE" => "نشانگر نصب مفقود شده ولی تراکنش کامل و شواهد هویت فعلی احراز شدند. برای نصب متصل، اعتبار اتصال نیز پیش از بازگردانی بررسی می‌شود؛ هیچ سرویس یا داده‌ای جایگزین نمی‌شود.",
        "INSTALL_STATE_MISSING_WITH_EVIDENCE" => "نصب قبلی شناسایی شد اما اطلاعات قطعی اتصال مفقود است. نصب تازه یا اتصال مجدد خودکار مجاز نیست؛ گزارش تشخیص را نگه دارید تا هویت از نسخه پشتیبان معتبر بررسی شود. نیازی به حذف سرویس یا داده نیست.",
        "INSTALL_STATE_UNVERIFIED" or "WINDOWS_PAIRING_STATE_UNVERIFIED" => "اطلاعات نصب یا اتصال قبلی خوانا یا معتبر نیست؛ قبل از تغییر باید هویت آن از شواهد معتبر بازیابی شود. اطلاعات را حذف نکنید.",
        "INSTALL_COPY_MANIFEST_INVALID" => "مسیر یکی از فایل‌های بسته یا مانیفست کپی قابل تأیید نیست؛ پیش از هر جایگزینی متوقف شد. بسته معتبر و مسیر نصب را بررسی کنید.",
        "INSTALL_SELECTED_DATA_UNVERIFIED" => "پوشه انتخاب‌شده نشانگر معتبر نصب قبلی ندارد؛ پوشه واقعی داده را انتخاب کنید. هیچ داده‌ای ساخته یا جایگزین نمی‌شود.",
        "INSTALL_PRINT_CUSTOM_ROOT_UNPROVEN" => "مسیر سفارشی داده شناسایی شد اما مسیر پایدار عامل چاپ در رجیستری معتبر نیست؛ قبل از تغییر سرویس باید همین مسیر احراز و بازیابی شود. از نصب تازه یا انتقال دستی صف چاپ خودداری کنید.",
        "INSTALL_MAINTENANCE_CONFIG_UNRECOGNIZED" => "مسیر داده سرویس Maintenance قابل احراز نیست؛ گزارش مسیر سرویس را بررسی کنید. هیچ سرویس جایگزین نمی‌شود.",
        "INSTALL_FOUNDATION_NEWER" => "نسخه قطعی نصب یا رابط فعلی از این نصاب جدیدتر است؛ برای حفظ نصب موجود بسته هم‌نسخه یا جدیدتر را به کار ببرید.",
        "INSTALL_SHELL_VERSION_UNVERIFIED" => "نسخه رابط موجود و هویت نسخه قبلی قابل تأیید نیست؛ برای جلوگیری از جایگزینی نادرست، گزارش را بررسی کنید.",
        "INSTALL_SELECT_DETECTED_ROOT" => "مسیر واقعی نصب قبلی شناسایی شد. پوشه برنامه نشان‌داده‌شده را در نصاب انتخاب کنید؛ پوشه جدید نسازید.",
        "INSTALL_SERVICE_COMMAND_UNSAFE" or "INSTALL_SERVICE_PATH_UNRECOGNIZED" or "INSTALL_RUNTIME_CONFIG_UNRECOGNIZED" => "مسیر اجرایی یا تنظیمات سرویس با قرارداد شناخته‌شده سکنا تطبیق ندارد. ثبت سرویس و پوشه واقعی باید بررسی شوند؛ سرویس دیگری جایگزین نمی‌شود.",
        "INSTALL_PATH_INVALID" or "INSTALL_ROOT_OVERLAP" or "WINDOWS_OPERATION_REPARSE_REFUSED" or "WINDOWS_OPERATION_ROOT_INVALID" => "مسیر نصب یا داده ایمن نیست. پوشه مستقل و معتبر انتخاب کنید؛ مسیرهای شبکه، پیوندها و ریشه مشترک پذیرفته نمی‌شوند.",
        "WINDOWS_PAIRING_PENDING" => "اتصال قبلی ناتمام است؛ از مسیر ادامه اتصال استفاده کنید. نصب یا حذف مجدد مجاز نیست.",
        "DISASTER_RECOVERY_PENDING" => "بازیابی حادثه ناتمام است؛ از مسیر پشتیبان و بازیابی ادامه دهید. نصب عادی مجاز نیست.",
        _ => "بررسی نصب کامل نشد. دسترسی Administrator و گزارش عیب‌یابی را بررسی کنید؛ نصب یا حذف کورکورانه انجام ندهید."
    };
    internal static void SelfTest()
    {
        static void Need(bool b) { if (!b) throw new InvalidOperationException("installation_admission_selftest_failed"); }
        Need(Same(ParentOfKnown(@"D:\Cafe Programs\Runtime\SoknaRuntimeService.exe", Services[0].Relative), @"D:\Cafe Programs"));
        Need(Same(MaintenanceData("--data-root \"E:\\Cafe Data\\Maintenance\""), @"E:\Cafe Data"));
        Need(RegistrationMatches("maintenance", "\"D:\\Cafe Programs\\Maintenance\\App\\SoknaMaintenanceSupervisor.exe\" --data-root \"E:\\Cafe Data\\Maintenance\"", @"D:\Cafe Programs\Maintenance\App\SoknaMaintenanceSupervisor.exe", @"E:\Cafe Data"));
        Need(!RegistrationMatches("maintenance", "\"D:\\Cafe Programs\\Maintenance\\App\\SoknaMaintenanceSupervisor.exe\"", @"D:\Cafe Programs\Maintenance\App\SoknaMaintenanceSupervisor.exe", @"E:\Cafe Data"));
        Need(Same(RuntimeData("--config \"E:\\Cafe Data\\runtime\\runtime-config.json\""), @"E:\Cafe Data"));
        Need(Same(Choose(new[]{@"D:\Cafe",@"d:\cafe\"},@"C:\Unused","test"),@"D:\Cafe"));
        Need(Same(Command("\"D:\\Cafe Programs\\Runtime\\SoknaRuntimeService.exe\" --config \"E:\\Cafe Data\\runtime\\runtime-config.json\"").Exe,@"D:\Cafe Programs\Runtime\SoknaRuntimeService.exe"));
        foreach (Action bad in new Action[] { () => Choose(new[]{@"D:\Cafe",@"E:\Cafe"},@"C:\Unused","test"), () => Canonical(@"\\server\share"), () => Command(@"C:\Cafe Programs\Runtime\SoknaRuntimeService.exe"), () => RuntimeData("--config \"E:\\other.json\"") })
        {
            bool refused = false; try { bad(); } catch (InvalidOperationException) { refused = true; } Need(refused);
        }
    }
}
