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
    internal sealed record Result(string InstallRoot, string DataRoot, string PrintDataRoot, string Code, string Detail,
        bool Existing, bool? Paired, string Version, string ShellVersion, string[] Evidence)
    {
        internal bool Allowed => Code == "OK";
        internal string Message => $"{Detail}\r\nمسیر برنامه: {InstallRoot}\r\nمسیر داده اصلی: {DataRoot}\r\nمسیر داده PrintWorker: {PrintDataRoot}\r\nنسخه قطعی: {Version}؛ نسخه رابط: {ShellVersion}\r\nکد بررسی: {Code}\r\nشواهد مسیر:\r\n{string.Join("\r\n", Evidence)}";
    }

    private static readonly (string Name, string Relative)[] Services =
    [
        ("SoknaRuntime", @"Runtime\SoknaRuntimeService.exe"),
        ("SoknaPrintWorker", @"PrintAgent\Service\Sokna.PrintAgent.Service.exe"),
        ("SoknaMaintenanceSupervisor", @"Maintenance\App\SoknaMaintenanceSupervisor.exe")
    ];
    private static readonly string[] DataWitnesses =
    [@"runtime\runtime-config.json", @"setup\pairing-resume-v1\checkpoint.dpapi",
     @"setup\maintenance-only-component-receipt-v1.json"];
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
    private static string PrintDataPath(string path)
    {
        var full = Canonical(Environment.ExpandEnvironmentVariables(path));
        _ = ParentOfKnown(full, "print-worker");
        return full;
    }

    // Resolve only durable machine/service bindings. Process-only environment
    // inherited by the UI is not authority for a Windows service root.
    internal static string ResolvePrintDataRoot(string dataRoot)
    {
        dataRoot = Canonical(dataRoot);
        var roots = new List<string>();
        foreach (var view in new[] { RegistryView.Registry64, RegistryView.Registry32 })
        {
            using var hive = RegistryKey.OpenBaseKey(RegistryHive.LocalMachine, view);
            foreach (var key in new[] { @"SOFTWARE\Sokna\Local\PrintWorker", @"SOFTWARE\Sokna\PrintAgent" })
            {
                using var k = hive.OpenSubKey(key, false);
                var value = Convert.ToString(k?.GetValue("DataRoot"));
                if (!string.IsNullOrWhiteSpace(value)) roots.Add(PrintDataPath(value));
            }
        }
        foreach (var name in new[] { "SOKNA_PRINT_WORKER_DATA_ROOT", "SOKNA_PRINT_AGENT_DATA_ROOT" })
        {
            var value = Environment.GetEnvironmentVariable(name, EnvironmentVariableTarget.Machine);
            if (!string.IsNullOrWhiteSpace(value)) roots.Add(PrintDataPath(value));
        }
        using (var service = Registry.LocalMachine.OpenSubKey(@"SYSTEM\CurrentControlSet\Services\SoknaPrintWorker", false))
            if (service?.GetValue("Environment") is string[] environment)
                foreach (var item in environment)
                {
                    var eq = item.IndexOf('=');
                    if (eq > 0 && (item[..eq].Equals("SOKNA_PRINT_WORKER_DATA_ROOT", StringComparison.OrdinalIgnoreCase) ||
                        item[..eq].Equals("SOKNA_PRINT_AGENT_DATA_ROOT", StringComparison.OrdinalIgnoreCase)))
                        roots.Add(PrintDataPath(item[(eq + 1)..]));
                }
        return Choose(roots, Path.Combine(DefaultData, "print-worker"), "INSTALL_PRINT_DATA_ROOT_CONFLICT");
    }

    // Print Agent owns an independent data directory. A custom root must be
    // persisted in the 64-bit machine registry used by the service process;
    // all other durable hints must agree with that exact print-worker path.
    internal static void AssertOperationalRoots(Result r)
    {
        if (!r.Allowed) throw new InvalidOperationException(r.Code);
        var expected = PrintDataPath(r.PrintDataRoot);
        var defaultRoot = Canonical(Path.Combine(DefaultData, "print-worker"));
        var witnessed64 = false;
        foreach (var view in new[] { RegistryView.Registry64, RegistryView.Registry32 })
        {
            using var hive = RegistryKey.OpenBaseKey(RegistryHive.LocalMachine, view);
            foreach (var key in new[] { @"SOFTWARE\Sokna\Local\PrintWorker", @"SOFTWARE\Sokna\PrintAgent" })
            {
                using var k = hive.OpenSubKey(key, false);
                var value = Convert.ToString(k?.GetValue("DataRoot"));
                if (string.IsNullOrWhiteSpace(value)) continue;
                if (!Same(PrintDataPath(value), expected)) throw new InvalidOperationException("INSTALL_PRINT_DATA_ROOT_CONFLICT");
                if (view == RegistryView.Registry64) witnessed64 = true;
            }
        }
        foreach (var name in new[] { "SOKNA_PRINT_WORKER_DATA_ROOT", "SOKNA_PRINT_AGENT_DATA_ROOT" })
        {
            var value = Environment.GetEnvironmentVariable(name, EnvironmentVariableTarget.Machine);
            if (!string.IsNullOrWhiteSpace(value) && !Same(PrintDataPath(value), expected))
                throw new InvalidOperationException("INSTALL_PRINT_DATA_ROOT_CONFLICT");
        }
        using (var service = Registry.LocalMachine.OpenSubKey(@"SYSTEM\CurrentControlSet\Services\SoknaPrintWorker", false))
            if (service?.GetValue("Environment") is string[] environment)
                foreach (var item in environment)
                {
                    var eq = item.IndexOf('=');
                    if (eq > 0 && (item[..eq].Equals("SOKNA_PRINT_WORKER_DATA_ROOT", StringComparison.OrdinalIgnoreCase) ||
                        item[..eq].Equals("SOKNA_PRINT_AGENT_DATA_ROOT", StringComparison.OrdinalIgnoreCase)) &&
                        !Same(PrintDataPath(item[(eq + 1)..]), expected))
                        throw new InvalidOperationException("INSTALL_PRINT_DATA_ROOT_CONFLICT");
                }
        if (!Same(expected, defaultRoot) && !witnessed64)
            throw new InvalidOperationException("INSTALL_PRINT_CUSTOM_ROOT_UNPROVEN");
    }

    private static void ValidateLegacyPrintState(string printDataRoot, string installRoot, string activeDataRoot,
        string activeVersion, List<string> notes)
    {
        var legacyRoot = ParentOfKnown(printDataRoot, "print-worker");
        if (Same(legacyRoot, activeDataRoot)) return;
        var path = Path.Combine(legacyRoot, State);
        if (!Exists(path)) return;
        try
        {
            using var doc = WindowsOperationGate.ParseUtf8Json(File.ReadAllBytes(path));
            var state = doc.RootElement;
            var legacyVersion = ComparableVersion(Text(state, "package_version"));
            if (state.ValueKind != JsonValueKind.Object ||
                Text(state, "format") != "sokna-windows-services-install-state-v1" ||
                !ExactBool(state, "paired", true) ||
                !Same(Canonical(Text(state, "install_root")), installRoot) ||
                !Same(Canonical(Text(state, "data_root")), legacyRoot) ||
                !Version.TryParse(legacyVersion, out var oldVersion) ||
                !Version.TryParse(ComparableVersion(activeVersion), out var currentVersion) ||
                oldVersion >= currentVersion ||
                Text(state, "pending_pairing_id") != "" ||
                Text(state, "pairing_phase") is not ("" or "confirmed") ||
                Exists(Path.Combine(legacyRoot, @"setup\pairing-resume-v1\checkpoint.dpapi")) ||
                Exists(Path.Combine(legacyRoot, @"Installer\disaster-v1\current.json")))
                throw new InvalidOperationException("INSTALL_PRINT_LEGACY_STATE_AMBIGUOUS");
            notes.Add("Historical v1 state retained at separate PrintWorker root; not used as active installation identity (version " + legacyVersion + ").");
        }
        catch (InvalidOperationException ex) when (ex.Message == "INSTALL_PRINT_LEGACY_STATE_AMBIGUOUS") { throw; }
        catch { throw new InvalidOperationException("INSTALL_PRINT_LEGACY_STATE_AMBIGUOUS"); }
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
        // For a completed retained transaction, observe the exact current
        // marker; never reconstruct it or change its pairing identity.
        bool retainedCommit = false;
        string retainedTx = "";
        if (reconcileCommit)
        {
            AssertProofPath(state, false);
            using var current = ReadRecoveryJson(state);
            retainedCommit = ExactBool(current.RootElement, "paired", true);
            RequireInitial(retainedCommit || ExactBool(current.RootElement, "paired", false));
            if (retainedCommit) retainedTx = Text(current.RootElement, "transaction_id");
        }
        // Only a new, protected confirmed witness can extend the exact
        // initial-install proof to a paired installation. Existing credentials
        // alone remain insufficient; pending pairing/disaster always blocks.
        WindowsOperationGate.AssertNoDisaster(data);
        WindowsOperationGate.AssertNoPairing(data);
        var printData = ResolvePrintDataRoot(data);
        var printParent = ParentOfKnown(printData, "print-worker");
        if (!Same(printParent, data))
        {
            WindowsOperationGate.AssertNoDisaster(printParent);
            WindowsOperationGate.AssertNoPairing(printParent);
        }
        var witnessPath = Path.Combine(data, @"setup\pairing-resume-v1\confirmed-state.json");
        bool pairedWitness = !retainedCommit && Exists(witnessPath);
        RequireInitial(!reconcileCommit || !pairedWitness);
        foreach (var root in new[] { data, DefaultData }.Distinct(StringComparer.OrdinalIgnoreCase))
        {
            foreach (var rel in new[] { @"setup\maintenance-only-component-receipt-v1.json", @"Installer\disaster-v1\current.json" })
                RequireInitial(!Exists(Path.Combine(root, rel)));
            if ((!pairedWitness && !retainedCommit) || !Same(root, data))
                foreach (var rel in new[] { @"runtime\runtime-config.json", @"runtime\runtime-token.private", @"runtime\local-token.private",
                    @"setup\pairing-resume-v1" })
                    RequireInitial(!Exists(Path.Combine(root, rel)));
            if ((!pairedWitness && !retainedCommit) || !Same(root, data))
                RequireInitial(!Exists(Path.Combine(root, @"print-worker\secret.dat")) && !Exists(Path.Combine(root, @"print-worker\config.json")));
        }
        if (!pairedWitness && !retainedCommit)
            RequireInitial(!Exists(Path.Combine(printData, "secret.dat")) && !Exists(Path.Combine(printData, "config.json")));
        else
            RequireInitial(Exists(Path.Combine(printData, "secret.dat")) && Exists(Path.Combine(printData, "config.json")));
        // Prevent deleting/replacing the proof or the recovered state via a
        // writable parent. No existing directory ACL is altered by recovery.
        AssertProofPath(Path.GetDirectoryName(state)!, false, ancestorOnly: true);
        var logs = Path.Combine(data, "Installer", "logs");
        AssertProofPath(logs, false, ancestorOnly: true);
        var candidates = new List<string>();
        if (retainedCommit)
        {
            RequireInitial(Regex.IsMatch(retainedTx, "^ins-[0-9]{8}T[0-9]{6}Z-[a-f0-9]{10}$") &&
                InterruptedLifecycle(data, install, retainedTx) == retainedTx && NeedsHostReconciliation(data, retainedTx));
            candidates.Add(Path.Combine(logs, retainedTx));
        }
        else
        foreach (var dir in Directory.EnumerateDirectories(logs, "ins-*"))
        {
            RequireInitial(Regex.IsMatch(Path.GetFileName(dir), "^ins-[0-9]{8}T[0-9]{6}Z-[a-f0-9]{10}$"));
            _ = Exists(dir);
            // A second plan or durable intent makes the history ambiguous.
            if (InitialRollbackClosed(dir)) continue;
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
            Text(plan, "transaction_id") == tx && Regex.IsMatch(corr, "^corr-[a-f0-9]{32}$") &&
            (Text(plan, "mode") == "install" || (retainedCommit && Text(plan, "mode") == "repair")) &&
            Same(Canonical(Text(plan, "install_root")), install) && Same(Canonical(Text(plan, "shell_root")), install) &&
            Same(Canonical(Text(plan, "data_root")), data) &&
            (Text(plan, "print_data_root").Length == 0 ? Same(printData, ResolvePrintDataRoot(data)) : Same(PrintDataPath(Text(plan, "print_data_root")), printData)) &&
            Regex.IsMatch(version, @"^\d+\.\d+\.\d+$"));
        var planSha = RecoveryHash(Evidence("update-plan.json"));
        using var coreDoc = ReadRecoveryJson(Evidence("core-intent.json"));
        using var wrapDoc = ReadRecoveryJson(Evidence("wrapper-intent.json"));
        using var commitDoc = ReadRecoveryJson(Evidence("state-commit-intent.json"));
        var core = coreDoc.RootElement; var wrapper = wrapDoc.RootElement; var commit = commitDoc.RootElement;
        foreach (var el in new[] { core, wrapper, commit })
            RequireInitial(Text(el, "transaction_id") == tx && Text(el, "correlation_id") == corr);
        RequireInitial(Text(core, "format") == "sokna-windows-core-intent-v1" &&
            Text(core, "plan_sha256") == planSha && Text(core, "mode") == Text(plan, "mode") &&
            Same(Canonical(Text(core, "install_root")), install) && Same(Canonical(Text(core, "data_root")), data) &&
            (Text(core, "print_data_root").Length == 0 ? Same(printData, ResolvePrintDataRoot(data)) :
                Same(PrintDataPath(Text(core, "print_data_root")), printData)) &&
            ExactBool(core, "old_state_exists", retainedCommit) && ExactBool(core, "first_recovery_provision", !retainedCommit));
        if (core.TryGetProperty("legacy_print_state_sha256", out var legacyPrintShaElement))
        {
            var legacyPrintParent = Directory.GetParent(printData)?.FullName ?? "";
            if (!Same(legacyPrintParent, data))
            {
                var legacyPrintState = Path.Combine(legacyPrintParent, "setup", "windows-services-state.json");
                var expectedLegacySha = legacyPrintShaElement.GetString() ?? "";
                RequireInitial(expectedLegacySha.Length == 0
                    ? !File.Exists(legacyPrintState)
                    : File.Exists(legacyPrintState) && RecoveryHash(legacyPrintState) == expectedLegacySha);
            }
        }
        RequireInitial(Text(wrapper, "format") == "sokna-windows-wrapper-intent-v1" &&
            Text(wrapper, "plan_sha256") == planSha &&
            (Text(wrapper, "print_data_root").Length == 0 ? Same(printData, ResolvePrintDataRoot(data)) :
                Same(PrintDataPath(Text(wrapper, "print_data_root")), printData)) &&
            wrapper.GetProperty("legacy_snapshot").ValueKind == JsonValueKind.Null);
        RequireInitial(Text(commit, "format") == "sokna-windows-state-commit-intent-v1" &&
            Text(commit, "before_sha256") == Text(core, "old_state_sha256") &&
            (Text(commit, "print_data_root").Length == 0 ? Same(printData, ResolvePrintDataRoot(data)) :
                Same(PrintDataPath(Text(commit, "print_data_root")), printData)));
        RequireInitial(!Exists(Path.Combine(txdir, "lifecycle-child-result.json")));
        var beforePath = Path.Combine(txdir, @"rollback\windows-services-state.before.json");
        if (retainedCommit)
        {
            AssertProofPath(beforePath, false);
            RequireInitial(Text(commit, "before_sha256") == RecoveryHash(beforePath));
        }
        else RequireInitial(Text(commit, "before_sha256") == "" && !Exists(beforePath));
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
            Text(marker, "transaction_id") == tx && ExactBool(marker, "paired", retainedCommit) &&
            ExactBool(marker, "external_infrastructure_mutated", false) && ExactBool(marker, "business_data_mutated", false) &&
            Same(Canonical(Text(marker, "install_root")), install) && Same(Canonical(Text(marker, "data_root")), data) &&
            (Text(marker, "print_data_root").Length == 0 ? Same(printData, ResolvePrintDataRoot(data)) :
                Same(PrintDataPath(Text(marker, "print_data_root")), printData)));
        if (retainedCommit)
        {
            using var priorDoc = ReadRecoveryJson(beforePath);
            var prior = priorDoc.RootElement;
            RequireInitial((Text(prior, "format") is "sokna-windows-services-install-state-v1" or "sokna-windows-services-install-state-v2") &&
                Text(prior, "package_owner") == "windows-services-packaging" && ExactBool(prior, "paired", true) &&
                Same(Canonical(Text(prior, "install_root")), install) && Same(Canonical(Text(prior, "data_root")), data) &&
                Text(prior, "transaction_id") != tx && Text(prior, "pending_pairing_id") == "" &&
                (Text(prior, "pairing_phase") is "" or "confirmed") && Text(prior, "local_base_url") != "" &&
                Text(marker, "local_base_url") == Text(prior, "local_base_url") &&
                Text(marker, "paired_at_utc") == Text(prior, "paired_at_utc") &&
                Text(marker, "pairing_lifecycle") == Text(prior, "pairing_lifecycle"));
            // Core overlays only these lifecycle fields. All other existing
            // state, including optional pairing ID/phase, must be identical.
            var lifecycleFields = new HashSet<string>(StringComparer.Ordinal)
            { "format", "package_owner", "package_version", "installed_at_utc", "install_root", "data_root", "print_data_root",
              "paired", "local_base_url", "paired_at_utc", "pairing_lifecycle", "runtime_service", "print_service",
              "maintenance_service", "component_actions", "shutdown_proof", "external_infrastructure_mutated",
              "business_data_mutated", "transaction_id" };
            foreach (var property in prior.EnumerateObject())
                if (!lifecycleFields.Contains(property.Name))
                    RequireInitial(marker.TryGetProperty(property.Name, out var next) && JsonElement.DeepEquals(property.Value, next));
            foreach (var property in marker.EnumerateObject())
                RequireInitial(lifecycleFields.Contains(property.Name) || prior.TryGetProperty(property.Name, out _));
            RequireInitial(Text(marker, "runtime_service") == "SoknaRuntime" && Text(marker, "print_service") == "SoknaPrintWorker" &&
                Text(marker, "maintenance_service") == "SoknaMaintenanceSupervisor");
        }
        else RequireInitial(Text(marker, "local_base_url") == "" && Text(marker, "paired_at_utc") == "" &&
            Text(marker, "pairing_lifecycle") == "" && !marker.TryGetProperty("last_pairing_id", out _) &&
            !marker.TryGetProperty("pending_pairing_id", out _) && !marker.TryGetProperty("pairing_phase", out _));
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
            var plannedAction = Text(u, "action");
            RequireInitial(Text(m, "installed_primary").Replace('/', '\\') == relative &&
                (retainedCommit ? plannedAction is "KEEP" or "UPDATE" or "REPAIR" : plannedAction == "INSTALL") &&
                Text(receipt, "action") == plannedAction && Text(receipt, "before_sha256") == Text(u, "installed_sha256") &&
                (retainedCommit ? Regex.IsMatch(Text(u, "installed_sha256"), "^[a-f0-9]{64}$") : Text(u, "installed_sha256") == "") &&
                Text(u, "target_version") == Text(m, "version") && Text(receipt, "target_version") == Text(m, "version"));
            var pin = Text(files[Text(m, "payload_primary")], "sha256");
            var exe = ProgramFile(relative);
            RequireInitial(pin == Text(u, "target_sha256") && pin == Text(receipt, "target_sha256") && pin == RecoveryHash(exe));
            if (retainedCommit && plannedAction == "KEEP") RequireInitial(pin == Text(u, "installed_sha256"));
            if (id is "runtime" or "print-agent" or "maintenance")
            {
                var action = stateActions[id];
                RequireInitial(Text(action, "action") == plannedAction && Text(action, "version") == Text(m, "version") && Text(action, "sha256") == pin);
                var serviceName = Text(m, "service_name");
                var requiredName = id == "runtime" ? "SoknaRuntime" : id == "print-agent" ? "SoknaPrintWorker" : "SoknaMaintenanceSupervisor";
                RequireInitial(serviceName == requiredName);
                using var k = Registry.LocalMachine.OpenSubKey(@"SYSTEM\CurrentControlSet\Services\" + serviceName);
                RequireInitial(k != null && RegistrationMatches(id, Convert.ToString(k.GetValue("ImagePath")) ?? "", exe, data));
                if (id == "runtime") RequireInitial(Convert.ToInt32(k!.GetValue("Start", -1)) == 3 ||
                    ((pairedWitness || retainedCommit) && Convert.ToInt32(k.GetValue("Start", -1)) == 2));
                if ((pairedWitness || retainedCommit) && id == "print-agent") RequireInitial(Convert.ToInt32(k!.GetValue("Start", -1)) == 2);
                if (retainedCommit && id == "maintenance") RequireInitial(Convert.ToInt32(k!.GetValue("Start", -1)) == 2);
            }
        }
        // Current durable Print root must match, including custom installations.
        AssertOperationalRoots(new Result(install, data, ResolvePrintDataRoot(data), "OK", "", true, retainedCommit, version, version, []));
        // Re-read the exact target after all evidence checks; do not restore a
        // file whose bytes changed during proof construction.
        RequireInitial(Exists(state) == reconcileCommit && RecoveryHash(targetPath) == Text(commit, "target_sha256") &&
            RecoveryHash(resultPath) == resultSha);
        if (reconcileCommit) RequireInitial(File.ReadAllBytes(state).SequenceEqual(bytes));
        if (!pairedWitness) return new InitialStateProof(state, bytes, tx, data, install, retainedCommit, "", corr, planSha, resultSha);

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
            Same(PrintDataPath(Text(pairedState, "print_data_root")), printData));
        var paths = new Dictionary<string, string>(StringComparer.Ordinal)
        {
            ["runtime_config"] = Path.Combine(data, @"runtime\runtime-config.json"),
            ["runtime_token"] = Path.Combine(data, @"runtime\runtime-token.private"),
            ["local_token"] = Path.Combine(data, @"runtime\local-token.private"),
            ["print_config"] = Path.Combine(printData, "config.json"),
            ["print_secret"] = Path.Combine(printData, "secret.dat"),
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


    internal sealed record CutTreeRow(string path, string kind, long size, string sha256);
    internal sealed record CutTree(bool exists, CutTreeRow[] rows);
    internal sealed record CutSnapshot(string id, string snapshot_sha256, CutTree tree, bool service_installed, string service_image);
    internal sealed record CutStage(string intent_name, string intent_sha256, CutTree tree);
    internal sealed record InitialCutProof(string InstallRoot, string DataRoot, string Transaction, string Correlation,
        string PlanPath, string PlanSha, string CoreSha, string CoreIntentSha, string WrapperIntentSha,
        CutSnapshot[] Snapshots, CutStage[] Stages);

    // Every durable lifecycle is closed by its own authenticated local
    // receipt, not by the presence of an older installation marker.
    static bool InitialRollbackClosed(string dir)
    {
        var path = Path.Combine(dir, "initial-rollback-reconciled.json");
        if (!Exists(path)) return false;
        AssertProofPath(dir, true);
        AssertProofPath(path, false);
        using var r = ReadRecoveryJson(path);
        using var p = ReadRecoveryJson(Path.Combine(dir, "update-plan.json"));
        var row = r.RootElement; var plan = p.RootElement;
        var tx = Path.GetFileName(dir);
        RequireInitial(Text(row, "format") == "sokna-windows-initial-cut-rollback-v1" &&
            Text(row, "transaction_id") == tx && Text(plan, "transaction_id") == tx &&
            Text(row, "correlation_id") == Text(plan, "correlation_id") &&
            Text(row, "plan_sha256") == RecoveryHash(Path.Combine(dir, "update-plan.json")) &&
            Text(row, "core_intent_sha256") == RecoveryHash(Path.Combine(dir, "core-intent.json")) &&
            Text(row, "wrapper_intent_sha256") == RecoveryHash(Path.Combine(dir, "wrapper-intent.json")) &&
            ExactBool(row, "rollback_complete", true) && ExactBool(row, "original_host_exit_unknown", true));
        var requestSha = Text(row, "request_sha256");
        RequireInitial(Regex.IsMatch(requestSha, "^[a-f0-9]{64}$"));
        var requests = Directory.EnumerateFiles(dir, "initial-rollback-request-*.json").Where(f => RecoveryHash(f) == requestSha).ToArray();
        RequireInitial(requests.Length == 1);
        AssertProofPath(requests[0], false);
        using var request = ReadRecoveryJson(requests[0], 4 * 1024 * 1024);
        RequireInitial(Text(request.RootElement, "format") == "sokna-windows-initial-cut-request-v1" &&
            Text(request.RootElement, "transaction_id") == tx &&
            Text(request.RootElement, "plan_sha256") == Text(row, "plan_sha256"));
        if (ExactBool(request.RootElement, "retained_maintenance", true))
        {
            var mrPath = Path.Combine(dir, "maintenance-recovery-reconciled.json"); AssertProofPath(mrPath, false);
            using var md = ReadRecoveryJson(mrPath); var mr = md.RootElement;
            RequireInitial(ExactBool(row, "retained_maintenance", true) && Text(mr, "format") == "sokna-windows-retained-maintenance-recovery-v1" &&
                Text(mr, "transaction_id") == tx && Text(mr, "correlation_id") == Text(row, "correlation_id") &&
                Text(mr, "plan_sha256") == Text(row, "plan_sha256") && Text(mr, "request_sha256") == requestSha &&
                Text(mr, "snapshot_sha256") == RecoveryHash(Path.Combine(dir, @"rollback\maintenance.snapshot.json")) &&
                Text(mr, "copy_intent_sha256") == RecoveryHash(Path.Combine(dir, "maintenance-copy-intent.json")) && ExactBool(mr, "forward", false));
        }
        return true;
    }

    static bool RetainedPrefixClosed(string dir)
    {
        var path = Path.Combine(dir, "retained-prefix-reconciled.json");
        if (!Exists(path)) return false;
        AssertProofPath(dir, true); AssertProofPath(path, false);
        using var d = ReadRecoveryJson(path); var row = d.RootElement;
        using var p = ReadRecoveryJson(Path.Combine(dir, "update-plan.json")); var plan = p.RootElement;
        var tx = Path.GetFileName(dir);
        RequireInitial(Text(row, "format") == "sokna-windows-retained-prefix-reconciled-v1" &&
            Text(row, "transaction_id") == tx && Text(plan, "transaction_id") == tx &&
            Text(row, "correlation_id") == Text(plan, "correlation_id") &&
            (Text(row, "retained_component") is "print-agent" or "maintenance") &&
            ExactBool(row, "remaining_upgrade_required", true) && ExactBool(row, "original_host_exit_unknown", true));
        foreach (var (rel, field) in new (string, string)[] {
            ("update-plan.json","plan_sha256"),("core-intent.json","core_intent_sha256"),("wrapper-intent.json","wrapper_intent_sha256"),
            (@"rollback\windows-services-state.before.json","prior_state_sha256"), (@"rollback\print-agent.snapshot.json","snapshot_sha256"),
            ("retained-print-cut-intent.json","intent_sha256"),("print-registration-intent.json","activation_sha256"),("system-events.jsonl","events_sha256") })
        {
            var evidence = Path.Combine(dir, rel); AssertProofPath(evidence, false);
            RequireInitial(Text(row, field) == RecoveryHash(evidence));
        }
        if (Text(row, "retained_component") == "maintenance")
        {
            foreach (var (rel, field) in new[] { (@"rollback\maintenance.snapshot.json","maintenance_snapshot_sha256"),
                ("maintenance-copy-intent.json","maintenance_copy_sha256"), ("maintenance-registration-intent.json","maintenance_activation_sha256"),
                ("maintenance-recovery-reconciled.json","maintenance_recovery_sha256") })
            {
                var pth = Path.Combine(dir, rel); AssertProofPath(pth, false);
                RequireInitial(Text(row, field) == RecoveryHash(pth));
            }
            using var md = ReadRecoveryJson(Path.Combine(dir, "maintenance-recovery-reconciled.json"));
            RequireInitial(Text(md.RootElement, "format") == "sokna-windows-retained-maintenance-recovery-v1" &&
                Text(md.RootElement, "transaction_id") == tx && Text(md.RootElement, "correlation_id") == Text(row, "correlation_id") &&
                Text(md.RootElement, "plan_sha256") == Text(row, "plan_sha256") &&
                Text(md.RootElement, "snapshot_sha256") == Text(row, "maintenance_snapshot_sha256") &&
                Text(md.RootElement, "copy_intent_sha256") == Text(row, "maintenance_copy_sha256") && ExactBool(md.RootElement, "forward", true));
            var requestSha = Text(md.RootElement, "request_sha256");
            RequireInitial(Regex.IsMatch(requestSha, "^[a-f0-9]{64}$"));
            var requests = Directory.EnumerateFiles(dir, "initial-rollback-request-*.json").Where(f => RecoveryHash(f) == requestSha).ToArray();
            RequireInitial(requests.Length == 1); AssertProofPath(requests[0], false);
            using var rd = ReadRecoveryJson(requests[0], 4 * 1024 * 1024);
            RequireInitial(Text(rd.RootElement, "transaction_id") == tx && Text(rd.RootElement, "plan_sha256") == Text(row, "plan_sha256") &&
                ExactBool(rd.RootElement, "retained_maintenance", true) && ExactBool(rd.RootElement, "maintenance_forward", true));
        }
        RequireInitial(!Exists(Path.Combine(dir, "install-result.json")) &&
            !Exists(Path.Combine(dir, "state-commit-intent.json")) &&
            !Exists(Path.Combine(dir, "initial-rollback-reconciled.json")));
        return true;
    }

    static string? InterruptedLifecycle(string data, string install, string committedTx)
    {
        var logs = Path.Combine(data, "Installer", "logs");
        if (!Exists(logs)) return null;
        var pending = new List<string>();
        foreach (var dir in Directory.EnumerateDirectories(logs, "ins-*"))
        {
            _ = Exists(dir);
            var corePath = Path.Combine(dir, "core-intent.json");
            var wrapPath = Path.Combine(dir, "wrapper-intent.json");
            if (!Exists(corePath) && !Exists(wrapPath)) continue;
            var tx = Path.GetFileName(dir);
            RequireInitial(Regex.IsMatch(tx, "^ins-[0-9]{8}T[0-9]{6}Z-[a-f0-9]{10}$"));
            AssertProofPath(dir, true);
            if (InitialRollbackClosed(dir) || RetainedPrefixClosed(dir)) continue;
            var planPath = Path.Combine(dir, "update-plan.json");
            AssertProofPath(planPath, false);
            using var pd = ReadRecoveryJson(planPath);
            var plan = pd.RootElement;
            var corr = Text(plan, "correlation_id"); var planSha = RecoveryHash(planPath);
            RequireInitial(Text(plan, "transaction_id") == tx && Regex.IsMatch(corr, "^corr-[a-f0-9]{32}$") &&
                Same(Canonical(Text(plan, "data_root")), data) && Same(Canonical(Text(plan, "install_root")), install));
            foreach (var path in new[] { corePath, wrapPath }.Where(Exists))
            {
                AssertProofPath(path, false);
                using var d = ReadRecoveryJson(path);
                RequireInitial(Text(d.RootElement, "transaction_id") == tx &&
                    Text(d.RootElement, "correlation_id") == corr && Text(d.RootElement, "plan_sha256") == planSha);
            }
            bool safePreflight = false;
            if (!Exists(corePath) && Exists(wrapPath))
            {
                using var wd = ReadRecoveryJson(wrapPath);
                safePreflight = wd.RootElement.GetProperty("legacy_snapshot").ValueKind == JsonValueKind.Null &&
                    !Exists(Path.Combine(dir, "state-commit-intent.json")) &&
                    (!Exists(Path.Combine(dir, "rollback")) || !Directory.EnumerateFileSystemEntries(Path.Combine(dir, "rollback")).Any());
            }
            bool closed = false;
            var resultPath = Path.Combine(dir, "install-result.json");
            var eventsPath = Path.Combine(dir, "system-events.jsonl");
            if (Exists(resultPath) && Exists(eventsPath))
            {
                AssertProofPath(resultPath, false); AssertProofPath(eventsPath, false);
                using var rd = ReadRecoveryJson(resultPath);
                var result = rd.RootElement;
                if (Text(result, "format") == "sokna-install-result-v1" &&
                    Text(result, "transaction_id") == tx && Text(result, "correlation_id") == corr &&
                    result.TryGetProperty("exit_code", out var x) && x.TryGetInt32(out int exit) &&
                    ((exit == 0 && Text(result, "status") == "completed") ||
                     (exit != 0 && Text(result, "status") == "failed" && (ExactBool(result, "rollback_complete", true) || safePreflight))))
                {
                    RequireInitial(new FileInfo(eventsPath).Length <= 4 * 1024 * 1024);
                    foreach (var line in File.ReadLines(eventsPath))
                    {
                        if (string.IsNullOrWhiteSpace(line)) continue;
                        using var ed = JsonDocument.Parse(line);
                        var e = ed.RootElement;
                        if (Text(e, "event_name") == "powershell_lifecycle_completed" &&
                            Text(e, "transaction_id") == tx && Text(e, "correlation_id") == corr &&
                            Text(e, "result") == (exit == 0 ? "completed" : "failed") &&
                            e.GetProperty("data").GetProperty("exit_code").GetInt32() == exit &&
                            ExactBool(e.GetProperty("data"), "receipt_verified", true)) closed = true;
                    }
                    if (!closed && exit == 0 && Exists(Path.Combine(dir, "host-reconciled.json")))
                        closed = !NeedsHostReconciliation(data, tx);
                }
            }
            if (!closed) pending.Add(tx);
        }
        RequireInitial(pending.Count <= 1);
        return pending.SingleOrDefault();
    }

    // Only the known initial package tree (or a byte prefix left by an
    // interrupted copy) can be removed. Unknown files, reparse points,
    // extra directories and untrusted writers block the entire operation.
    static CutTree ProveInitialCutTree(string root, string source, Dictionary<string, (long Size, string Sha)> files)
    {
        if (!Exists(root)) return new(false, []);
        AssertProofPath(root, false, program: true);
        RequireInitial(Directory.Exists(root));
        var rows = new List<CutTreeRow>();
        var stack = new Stack<string>(); stack.Push(root);
        while (stack.Count > 0)
        {
            foreach (var file in Directory.EnumerateFileSystemEntries(stack.Pop()))
            {
                AssertProofPath(file, false, program: true);
                string rel = Path.GetRelativePath(root, file).Replace('\\', '/');
                if ((File.GetAttributes(file) & FileAttributes.Directory) != 0)
                {
                    RequireInitial(files.Keys.Any(x => x.StartsWith(rel + "/", StringComparison.OrdinalIgnoreCase)));
                    rows.Add(new(rel, "directory", 0, "")); stack.Push(file); continue;
                }
                RequireInitial(files.TryGetValue(rel, out var expected));
                var size = new FileInfo(file).Length; var hash = RecoveryHash(file);
                RequireInitial(size >= 0 && size <= expected.Size);
                if (size == expected.Size) RequireInitial(hash == expected.Sha);
                else
                {
                    // A true prefix of the verified payload is an incomplete
                    // copy, not evidence of an unrelated pre-existing file.
                    using var actual = File.OpenRead(file);
                    using var original = File.OpenRead(Path.Combine(source, rel.Replace('/', '\\')));
                    var a = new byte[65536]; var b = new byte[65536];
                    long left = size;
                    while (left > 0)
                    {
                        int n = (int)Math.Min(left, a.Length);
                        actual.ReadExactly(a.AsSpan(0, n)); original.ReadExactly(b.AsSpan(0, n));
                        RequireInitial(a.AsSpan(0, n).SequenceEqual(b.AsSpan(0, n))); left -= n;
                    }
                }
                rows.Add(new(rel, "file", size, hash));
                RequireInitial(rows.Count <= 512);
            }
        }
        return new(true, rows.OrderBy(x => x.path, StringComparer.OrdinalIgnoreCase).ToArray());
    }

    internal static InitialCutProof ProveInitialCut(string install, string data, string? pending = null)
    {
        install = Canonical(install); data = Canonical(data);
        RequireInitial(!Same(install, data) && !install.StartsWith(data + "\\", StringComparison.OrdinalIgnoreCase) &&
            !data.StartsWith(install + "\\", StringComparison.OrdinalIgnoreCase));
        foreach (var root in new[] { install, data })
        {
            var drive = new DriveInfo(Path.GetPathRoot(root)!);
            RequireInitial(drive.DriveType == DriveType.Fixed && drive.DriveFormat == "NTFS");
        }
        WindowsOperationGate.AssertNoPairing(data); WindowsOperationGate.AssertNoDisaster(data);
        var printData = ResolvePrintDataRoot(data);
        var printParent = ParentOfKnown(printData, "print-worker");
        if (!Same(printParent, data))
        {
            WindowsOperationGate.AssertNoPairing(printParent); WindowsOperationGate.AssertNoDisaster(printParent);
        }
        foreach (var root in new[] { data, DefaultData }.Distinct(StringComparer.OrdinalIgnoreCase))
            foreach (var rel in new[] { State, @"setup\previous-windows-services-version.txt", @"setup\maintenance-only-component-receipt-v1.json",
                @"setup\pairing-resume-v1", @"runtime\runtime-config.json", @"runtime\runtime-token.private", @"runtime\local-token.private",
                "Maintenance" })
                RequireInitial(!Exists(Path.Combine(root, rel)));
        RequireInitial(!Exists(Path.Combine(printData, "config.json")) && !Exists(Path.Combine(printData, "secret.dat")));
        foreach (var name in new[] { "SoknaPrintAgent6", "SoknaMaintenanceSupervisor" })
        {
            using var k = Registry.LocalMachine.OpenSubKey(@"SYSTEM\CurrentControlSet\Services\" + name);
            RequireInitial(k == null);
        }
        AssertOperationalRoots(new Result(install, data, ResolvePrintDataRoot(data), "OK", "", false, null, "نامشخص", "1.1.34", []));
        var tx = pending ?? InterruptedLifecycle(data, install, "") ?? "";
        RequireInitial(Regex.IsMatch(tx, "^ins-[0-9]{8}T[0-9]{6}Z-[a-f0-9]{10}$"));
        var dir = Path.Combine(data, "Installer", "logs", tx);
        AssertProofPath(dir, true);
        foreach (var rel in new[] { "state-commit-intent.json", "legacy-retirement-intent.json", "wrapper-core-exited.json",
            "initial-rollback-reconciled.json", "install-result.json", @"rollback\windows-services-state.before.json", @"rollback\windows-services-state.target.json" })
            RequireInitial(!Exists(Path.Combine(dir, rel)));
        string Evidence(string rel)
        {
            var p = Path.Combine(dir, rel); AssertProofPath(p, false); return p;
        }
        var planPath = Evidence("update-plan.json");
        var planSha = RecoveryHash(planPath);
        using var pd = ReadRecoveryJson(planPath);
        var plan = pd.RootElement; var corr = Text(plan, "correlation_id");
        RequireInitial(Text(plan, "format") == "sokna-windows-install-plan-v3" && plan.GetProperty("schema_version").GetInt32() == 3 &&
            Text(plan, "transaction_id") == tx && Regex.IsMatch(corr, "^corr-[a-f0-9]{32}$") &&
            Text(plan, "mode") == "install" && (Text(plan, "package_version") is "1.1.34" or "1.1.35" or "1.1.36") &&
            Same(Canonical(Text(plan, "install_root")), install) && Same(Canonical(Text(plan, "shell_root")), install) &&
            Same(Canonical(Text(plan, "data_root")), data) &&
            (Text(plan, "print_data_root").Length == 0 ? Same(printData, ResolvePrintDataRoot(data)) : Same(PrintDataPath(Text(plan, "print_data_root")), printData)));
        var corePath = Evidence("core-intent.json"); var wrapPath = Evidence("wrapper-intent.json");
        using var cd = ReadRecoveryJson(corePath); using var wd = ReadRecoveryJson(wrapPath);
        var c = cd.RootElement; var w = wd.RootElement;
        foreach (var e in new[] { c, w })
            RequireInitial(Text(e, "transaction_id") == tx && Text(e, "correlation_id") == corr && Text(e, "plan_sha256") == planSha);
        RequireInitial(Text(c, "format") == "sokna-windows-core-intent-v1" && Text(c, "mode") == "install" &&
            Same(Canonical(Text(c, "install_root")), install) && Same(Canonical(Text(c, "data_root")), data) &&
            ExactBool(c, "old_state_exists", false) && Text(c, "old_state_sha256") == "" && ExactBool(c, "first_recovery_provision", true) &&
            Text(w, "format") == "sokna-windows-wrapper-intent-v1" && w.GetProperty("legacy_snapshot").ValueKind == JsonValueKind.Null);
        string ProgramFile(string rel)
        {
            rel = rel.Replace('/', '\\');
            RequireInitial(!Path.IsPathRooted(rel) && !rel.Contains(':') && rel.Split('\\').All(x => x is not ("" or "." or "..")));
            var p = Canonical(Path.Combine(install, rel));
            RequireInitial(p.StartsWith(install + "\\", StringComparison.OrdinalIgnoreCase));
            AssertProofPath(p, false, program: true); return p;
        }
        using var manifest = ReadRecoveryJson(ProgramFile("payload-manifest.json"));
        RequireInitial(Text(manifest.RootElement, "format") == "sokna-windows-services-shell-v3" &&
            Text(manifest.RootElement, "package_version") == Text(plan, "package_version"));
        var files = manifest.RootElement.GetProperty("files").EnumerateArray().ToDictionary(x => Text(x, "path"),
            x => (Size: x.GetProperty("size").GetInt64(), Sha: Text(x, "sha256")), StringComparer.OrdinalIgnoreCase);
        RequireInitial(files.Count == 36);
        foreach (var (rel, row) in files)
        {
            var p = ProgramFile(rel);
            RequireInitial(new FileInfo(p).Length == row.Size && RecoveryHash(p) == row.Sha);
        }
        var coreSha = files["setup-windows-components-core-v5.ps1"].Sha;
        RequireInitial(coreSha == Text(w, "core_sha256") && (coreSha is "ead0d0ee4c30f0edf7ad1e78405a8aa8677f1b786c2277120a4f2ed02d06e46a" or "5acf3ecaa837030bc1d059dc0b063ae1250e03724bae84ca373bad9ebd917f40" or "72fbeda1b5734e082b6fb637ae01f88b66ab12b2519bb91182e507803ef43b1e" or "6497fc17defe9478f8a6929650caa133d3f89082f050c4dc9aa936c2d64a926e" or "f8564a1b72591783e0f1de09c42f1da41a610ec0401b468d8d1decfb90cad643" or "5e742874b484a28b4f845cfc331c981ad2cf09f815fd57573425197747138463" or "7728ce4925769716451fdb04a200882bc7b75d08f9edc1135b45ebbc4379017f" or "65e5ee48d21fc825497f9bad60338856034a0c6d4c8898a9d282cc2dd2725711"));
        using var componentDoc = ReadRecoveryJson(ProgramFile("windows-services-component-manifest-v2.json"));
        RequireInitial(Text(componentDoc.RootElement, "format") == "sokna-windows-component-manifest-v2" &&
            Text(componentDoc.RootElement, "package_version") == Text(plan, "package_version"));
        var component = componentDoc.RootElement.GetProperty("components").EnumerateArray().ToDictionary(x => Text(x, "component_id"));
        var planned = plan.GetProperty("components").EnumerateArray().ToDictionary(x => Text(x, "component_id"));
        var ids = new[] { "runtime", "print-agent", "maintenance", "maintenance-update-engine", "maintenance-recovery-console" };
        RequireInitial(component.Count == 5 && planned.Count == 5);
        foreach (var id in ids)
            RequireInitial(Text(planned[id], "action") == "INSTALL" && Text(planned[id], "installed_sha256") == "" &&
                Text(planned[id], "target_version") == Text(component[id], "version") &&
                Text(planned[id], "target_sha256") == files[Text(component[id], "payload_primary")].Sha);

        var definitions = new (string Id, string Root, string Source, string Service, string Primary)[]
        {
            ("recovery-initial", @"Maintenance\Recovery", "_payload/maintenance/recovery", "", ""),
            ("runtime", "Runtime", "_payload/runtime", "SoknaRuntime", @"Runtime\SoknaRuntimeService.exe"),
            ("print-agent", "PrintAgent", "_payload/print-worker", "SoknaPrintWorker", @"PrintAgent\Service\Sokna.PrintAgent.Service.exe"),
            ("maintenance", @"Maintenance\App", "_payload/maintenance/app", "SoknaMaintenanceSupervisor", @"Maintenance\App\SoknaMaintenanceSupervisor.exe")
        };
        CutTree Tree(string root, string source)
        {
            var allowed = files.Where(x => x.Key.StartsWith(source + "/", StringComparison.OrdinalIgnoreCase))
                .ToDictionary(x => x.Key[(source.Length + 1)..], x => x.Value, StringComparer.OrdinalIgnoreCase);
            RequireInitial(allowed.Count > 0);
            return ProveInitialCutTree(root, Path.Combine(install, source.Replace('/', '\\')), allowed);
        }
        var snapshots = new List<CutSnapshot>(); bool gap = false;
        var backup = Evidence("rollback");
        for (int i = 0; i < definitions.Length; i++)
        {
            var d = definitions[i]; var root = Path.Combine(install, d.Root);
            var snap = Path.Combine(backup, d.Id + ".snapshot.json");
            string image = ""; bool registered = false;
            if (d.Service != "")
            {
                using var k = Registry.LocalMachine.OpenSubKey(@"SYSTEM\CurrentControlSet\Services\" + d.Service);
                registered = k != null;
                if (registered)
                {
                    image = Convert.ToString(k!.GetValue("ImagePath")) ?? "";
                    RequireInitial(RegistrationMatches(d.Id, image, Path.Combine(install, d.Primary), data) &&
                        string.Equals(Convert.ToString(k.GetValue("ObjectName")), "LocalSystem", StringComparison.OrdinalIgnoreCase));
                    var start = Convert.ToInt32(k.GetValue("Start", -1));
                    RequireInitial(d.Id == "runtime" ? start == 3 : d.Id == "print-agent" && start is 2 or 4);
                }
            }
            if (!Exists(snap))
            {
                gap = true;
                RequireInitial(!Exists(root) && !registered);
                continue;
            }
            RequireInitial(!gap && !Exists(Path.Combine(backup, d.Id)));
            AssertProofPath(snap, false);
            using var sd = ReadRecoveryJson(snap);
            var row = sd.RootElement;
            RequireInitial(Text(row, "format") == "sokna-windows-component-snapshot-v1" &&
                Text(row, "transaction_id") == tx && Text(row, "correlation_id") == corr &&
                row.GetProperty("sequence").GetInt32() == i && Text(row, "component_id") == d.Id &&
                Same(Canonical(Text(row, "root")), root) && Same(Canonical(Text(row, "backup")), Path.Combine(backup, d.Id)) &&
                Text(row, "service") == d.Service && Text(row, "before_tree_sha256") == "" &&
                ExactBool(row, "existed", false) && ExactBool(row, "was_installed", false) && ExactBool(row, "was_running", false) &&
                row.GetProperty("registration").ValueKind == JsonValueKind.Null && row.GetProperty("print_fence").ValueKind == JsonValueKind.Null &&
                ExactBool(row.GetProperty("tree"), "exists", false) && row.GetProperty("tree").GetProperty("rows").GetArrayLength() == 0);
            snapshots.Add(new(d.Id, RecoveryHash(snap), Tree(root, d.Source), registered, image));
        }
        var stages = new List<CutStage>(); var maintenance = Path.Combine(install, "Maintenance");
        var allowedMaintenance = new HashSet<string>(StringComparer.OrdinalIgnoreCase)
            { Path.Combine(maintenance, "App"), Path.Combine(maintenance, "Recovery") };
        foreach (var (name, prefix, target, source) in new[]
        {
            ("recovery-initial-intent.json", "Recovery.__initial.", Path.Combine(maintenance, "Recovery"), "_payload/maintenance/recovery"),
            ("maintenance-copy-intent.json", "App.__incoming.", Path.Combine(maintenance, "App"), "_payload/maintenance/app")
        })
        {
            if (!Exists(Path.Combine(dir, name))) continue;
            var intent = Evidence(name);
            using var sd = ReadRecoveryJson(intent);
            var row = sd.RootElement; var stage = Canonical(Text(row, "stage"));
            RequireInitial(Text(row, "format") == "sokna-windows-tree-copy-v1" && Text(row, "transaction_id") == tx &&
                Same(Canonical(Text(row, "target")), target) && Same(Path.GetDirectoryName(stage)!, maintenance) &&
                Regex.IsMatch(Path.GetFileName(stage), "^" + Regex.Escape(prefix) + "[a-f0-9]{32}$") && allowedMaintenance.Add(stage));
            if (name == "maintenance-copy-intent.json")
            {
                var old = Canonical(Text(row, "old_tree"));
                RequireInitial(Same(Path.GetDirectoryName(old)!, maintenance) &&
                    Regex.IsMatch(Path.GetFileName(old), "^App\\.__old\\.[a-f0-9]{32}$") && !Exists(old));
            }
            stages.Add(new(name, RecoveryHash(intent), Tree(stage, source)));
        }
        if (Exists(maintenance))
        {
            AssertProofPath(maintenance, false, program: true);
            RequireInitial(Directory.EnumerateFileSystemEntries(maintenance).All(allowedMaintenance.Contains));
        }
        return new(install, data, tx, corr, planPath, planSha, coreSha, RecoveryHash(corePath), RecoveryHash(wrapPath),
            snapshots.ToArray(), stages.ToArray());
    }


    // The first retained Runtime replacement is reversible before registration
    // replacement. Its original service, prior state and ACL must still exist.
    // No claim is made for a later component or an already-started new binary.
    internal static InitialCutProof ProveRetainedRuntimeCut(string install, string data, string? pending = null, bool forwardPrint = false, bool maintenanceCut = false, bool forwardMaintenance = false)
    {
        install = Canonical(install); data = Canonical(data);
        RequireInitial(!Same(install, data) && !install.StartsWith(data + "\\", StringComparison.OrdinalIgnoreCase) &&
            !data.StartsWith(install + "\\", StringComparison.OrdinalIgnoreCase));
        foreach (var root in new[] { install, data })
        {
            var drive = new DriveInfo(Path.GetPathRoot(root)!);
            RequireInitial(drive.DriveType == DriveType.Fixed && drive.DriveFormat == "NTFS");
        }
        WindowsOperationGate.AssertNoPairing(data); WindowsOperationGate.AssertNoDisaster(data);
        var printData = ResolvePrintDataRoot(data);
        var printParent = ParentOfKnown(printData, "print-worker");
        if (!Same(printParent, data)) { WindowsOperationGate.AssertNoPairing(printParent); WindowsOperationGate.AssertNoDisaster(printParent); }
        AssertOperationalRoots(new Result(install, data, printData, "OK", "", true, true, "1.1.34", "1.1.34", []));
        var statePath = Path.Combine(data, State); AssertProofPath(statePath, false);
        using var stateDoc = ReadRecoveryJson(statePath); var state = stateDoc.RootElement;
        RequireInitial((Text(state, "format") is "sokna-windows-services-install-state-v1" or "sokna-windows-services-install-state-v2") &&
            Text(state, "package_owner") == "windows-services-packaging" && ExactBool(state, "paired", true) &&
            Same(Canonical(Text(state, "install_root")), install) && Same(Canonical(Text(state, "data_root")), data) &&
            (Text(state, "print_data_root").Length == 0 || Same(PrintDataPath(Text(state, "print_data_root")), printData)) &&
            string.IsNullOrEmpty(Text(state, "pending_pairing_id")));
        var tx = pending ?? InterruptedLifecycle(data, install, Text(state, "transaction_id")) ?? "";
        RequireInitial(Regex.IsMatch(tx, "^ins-[0-9]{8}T[0-9]{6}Z-[a-f0-9]{10}$") && tx != Text(state, "transaction_id"));
        var dir = Path.Combine(data, "Installer", "logs", tx);
        AssertProofPath(dir, true);
        RequireInitial(Exists(Path.Combine(dir, "print-registration-intent.json")) == forwardPrint &&
            Exists(Path.Combine(dir, "maintenance-copy-intent.json")) == maintenanceCut &&
            Exists(Path.Combine(dir, "maintenance-registration-intent.json")) == forwardMaintenance &&
            (!maintenanceCut || forwardPrint) && (!forwardMaintenance || maintenanceCut) &&
            !Exists(Path.Combine(dir, "retained-prefix-reconciled.json")));
        foreach (var rel in new[] { "runtime-registration-intent.json", "state-commit-intent.json", "legacy-retirement-intent.json",
            "wrapper-core-exited.json", "initial-rollback-reconciled.json", "install-result.json",
            "recovery-initial-intent.json", @"rollback\windows-services-state.target.json" })
            RequireInitial(!Exists(Path.Combine(dir, rel)));
        string Evidence(string rel)
        {
            var p = Path.Combine(dir, rel); AssertProofPath(p, false); return p;
        }
        var planPath = Evidence("update-plan.json"); var planSha = RecoveryHash(planPath);
        using var pd = ReadRecoveryJson(planPath); var plan = pd.RootElement; var corr = Text(plan, "correlation_id");
        RequireInitial(Text(plan, "format") == "sokna-windows-install-plan-v3" && plan.GetProperty("schema_version").GetInt32() == 3 &&
            Text(plan, "transaction_id") == tx && Regex.IsMatch(corr, "^corr-[a-f0-9]{32}$") &&
            (Text(plan, "mode") is "install" or "repair") && (Text(plan, "package_version") is "1.1.34" or "1.1.35" or "1.1.36") &&
            Same(Canonical(Text(plan, "install_root")), install) && Same(Canonical(Text(plan, "shell_root")), install) &&
            Same(Canonical(Text(plan, "data_root")), data) &&
            (Text(plan, "print_data_root").Length == 0 ? Same(printData, ResolvePrintDataRoot(data)) : Same(PrintDataPath(Text(plan, "print_data_root")), printData)));
        var corePath = Evidence("core-intent.json"); var wrapPath = Evidence("wrapper-intent.json");
        using var cd = ReadRecoveryJson(corePath); using var wd = ReadRecoveryJson(wrapPath);
        var c = cd.RootElement; var w = wd.RootElement;
        foreach (var e in new[] { c, w })
            RequireInitial(Text(e, "transaction_id") == tx && Text(e, "correlation_id") == corr && Text(e, "plan_sha256") == planSha);
        var before = Evidence(@"rollback\windows-services-state.before.json"); var oldStateSha = RecoveryHash(before);
        RequireInitial(RecoveryHash(statePath) == oldStateSha && Text(c, "old_state_sha256") == oldStateSha &&
            Text(c, "format") == "sokna-windows-core-intent-v1" && Text(c, "mode") == Text(plan, "mode") &&
            Same(Canonical(Text(c, "install_root")), install) && Same(Canonical(Text(c, "data_root")), data) &&
            ExactBool(c, "old_state_exists", true) && ExactBool(c, "first_recovery_provision", false) &&
            Text(w, "format") == "sokna-windows-wrapper-intent-v1" && w.GetProperty("legacy_snapshot").ValueKind == JsonValueKind.Null);
        string ProgramFile(string rel)
        {
            rel = rel.Replace('/', '\\');
            RequireInitial(!Path.IsPathRooted(rel) && !rel.Contains(':') && rel.Split('\\').All(x => x is not ("" or "." or "..")));
            var p = Canonical(Path.Combine(install, rel));
            RequireInitial(p.StartsWith(install + "\\", StringComparison.OrdinalIgnoreCase));
            AssertProofPath(p, false, program: true); return p;
        }
        using var manifest = ReadRecoveryJson(ProgramFile("payload-manifest.json"));
        RequireInitial(Text(manifest.RootElement, "format") == "sokna-windows-services-shell-v3" &&
            Text(manifest.RootElement, "package_version") == Text(plan, "package_version"));
        var files = manifest.RootElement.GetProperty("files").EnumerateArray().ToDictionary(x => Text(x, "path"),
            x => (Size: x.GetProperty("size").GetInt64(), Sha: Text(x, "sha256")), StringComparer.OrdinalIgnoreCase);
        RequireInitial(files.Count == 36);
        foreach (var (rel, row) in files)
        {
            var p = ProgramFile(rel);
            RequireInitial(new FileInfo(p).Length == row.Size && RecoveryHash(p) == row.Sha);
        }
        var coreSha = files["setup-windows-components-core-v5.ps1"].Sha;
        RequireInitial(coreSha == Text(w, "core_sha256") && (coreSha is "72fbeda1b5734e082b6fb637ae01f88b66ab12b2519bb91182e507803ef43b1e" or "6497fc17defe9478f8a6929650caa133d3f89082f050c4dc9aa936c2d64a926e" or "f8564a1b72591783e0f1de09c42f1da41a610ec0401b468d8d1decfb90cad643" or "5e742874b484a28b4f845cfc331c981ad2cf09f815fd57573425197747138463" or "7728ce4925769716451fdb04a200882bc7b75d08f9edc1135b45ebbc4379017f" or "65e5ee48d21fc825497f9bad60338856034a0c6d4c8898a9d282cc2dd2725711"));
        using var componentDoc = ReadRecoveryJson(ProgramFile("windows-services-component-manifest-v2.json"));
        RequireInitial(Text(componentDoc.RootElement, "format") == "sokna-windows-component-manifest-v2" &&
            Text(componentDoc.RootElement, "package_version") == Text(plan, "package_version"));
        var components = componentDoc.RootElement.GetProperty("components").EnumerateArray().ToDictionary(x => Text(x, "component_id"));
        var planned = plan.GetProperty("components").EnumerateArray().ToDictionary(x => Text(x, "component_id"));
        var ids = new[] { "runtime", "print-agent", "maintenance", "maintenance-update-engine", "maintenance-recovery-console" };
        RequireInitial(components.Count == 5 && planned.Count == 5);
        foreach (var id in ids)
            RequireInitial(Text(planned[id], "target_version") == Text(components[id], "version") &&
                Text(planned[id], "target_sha256") == files[Text(components[id], "payload_primary")].Sha &&
                (Text(planned[id], "action") is "KEEP" or "UPDATE" or "REPAIR" or "INSTALL"));
        var backup = Evidence("rollback");
        RequireInitial(Directory.EnumerateFiles(backup, "*.snapshot.json").Count() == (maintenanceCut ? 2 : 1));
        // Share the original transaction, prior marker, protected package and
        // plan proof above; the Print leaf-tree strategy differs from Runtime.
        if (Exists(Path.Combine(dir, "retained-print-cut-intent.json")))
        {
            RequireInitial((coreSha is "6497fc17defe9478f8a6929650caa133d3f89082f050c4dc9aa936c2d64a926e" or "f8564a1b72591783e0f1de09c42f1da41a610ec0401b468d8d1decfb90cad643" or "5e742874b484a28b4f845cfc331c981ad2cf09f815fd57573425197747138463" or "7728ce4925769716451fdb04a200882bc7b75d08f9edc1135b45ebbc4379017f" or "65e5ee48d21fc825497f9bad60338856034a0c6d4c8898a9d282cc2dd2725711") &&
                (!maintenanceCut || coreSha is "f8564a1b72591783e0f1de09c42f1da41a610ec0401b468d8d1decfb90cad643" or "5e742874b484a28b4f845cfc331c981ad2cf09f815fd57573425197747138463" or "7728ce4925769716451fdb04a200882bc7b75d08f9edc1135b45ebbc4379017f" or "65e5ee48d21fc825497f9bad60338856034a0c6d4c8898a9d282cc2dd2725711") && !Exists(Path.Combine(dir, "retained-runtime-cut-intent.json")) &&
                Text(planned["runtime"], "action") == "KEEP" && (Text(planned["print-agent"], "action") is "UPDATE" or "REPAIR"));
            const string primary = "Service/Sokna.PrintAgent.Service.exe";
            const string prefix = "_payload/print-worker/";
            RequireInitial(Text(components["print-agent"], "payload_primary") == prefix + primary &&
                Text(components["print-agent"], "installed_primary") == "PrintAgent/" + primary);
            var psnap = Evidence(@"rollback\print-agent.snapshot.json");
            var pintent = Evidence("retained-print-cut-intent.json");
            using var sdPrint = ReadRecoveryJson(psnap, 4 * 1024 * 1024);
            using var idPrint = ReadRecoveryJson(pintent, 4 * 1024 * 1024);
            var ps = sdPrint.RootElement; var pi = idPrint.RootElement;
            var proot = Path.Combine(install, "PrintAgent"); var pbak = Path.Combine(backup, "print-agent");
            var psource = Path.Combine(install, "_payload", "print-worker");
            RequireInitial(Text(ps, "format") == "sokna-windows-component-snapshot-v1" &&
                Text(ps, "transaction_id") == tx && Text(ps, "correlation_id") == corr && ps.GetProperty("sequence").GetInt32() == 0 &&
                Text(ps, "component_id") == "print-agent" && Same(Canonical(Text(ps, "root")), proot) &&
                Same(Canonical(Text(ps, "backup")), pbak) && Text(ps, "service") == "SoknaPrintWorker" &&
                ExactBool(ps, "existed", true) && ExactBool(ps, "was_installed", true) &&
                (ps.GetProperty("was_running").ValueKind is JsonValueKind.True or JsonValueKind.False));
            RequireInitial(Text(pi, "format") == "sokna-windows-retained-print-cut-v1" &&
                Text(pi, "transaction_id") == tx && Text(pi, "correlation_id") == corr && Text(pi, "plan_sha256") == planSha &&
                Text(pi, "snapshot_sha256") == RecoveryHash(psnap) && Text(pi, "old_state_sha256") == oldStateSha);
            bool ValidRel(string rel) => Regex.IsMatch(rel, "^[A-Za-z0-9._/-]+$") &&
                rel.Split('/').All(x => x is not ("" or "." or ".."));
            string Leaf(string root, string rel)
            {
                RequireInitial(ValidRel(rel));
                return Path.Combine(root, rel.Replace('/', '\\'));
            }
            CutTree ReadTree(string root, bool program)
            {
                AssertProofPath(root, false, program: program);
                RequireInitial(Directory.Exists(root));
                var printRows = new List<CutTreeRow>(); var stack = new Stack<string>(); stack.Push(root);
                while (stack.Count > 0)
                {
                    foreach (var p in Directory.EnumerateFileSystemEntries(stack.Pop()))
                    {
                        AssertProofPath(p, false, program: program);
                        var rel = Path.GetRelativePath(root, p).Replace('\\', '/');
                        RequireInitial(ValidRel(rel));
                        if (Directory.Exists(p)) { printRows.Add(new(rel, "directory", 0, "")); stack.Push(p); }
                        else printRows.Add(new(rel, "file", new FileInfo(p).Length, RecoveryHash(p)));
                        RequireInitial(printRows.Count <= 512);
                    }
                }
                RequireInitial(printRows.Select(x => x.path).Distinct(StringComparer.OrdinalIgnoreCase).Count() == printRows.Count);
                return new(true, printRows.OrderBy(x => x.path, StringComparer.OrdinalIgnoreCase).ToArray());
            }
            CutTree Recorded(JsonElement tree)
            {
                RequireInitial(ExactBool(tree, "exists", true));
                var recordedRows = tree.GetProperty("rows").EnumerateArray().Select(x =>
                {
                    string rel = Text(x, "path"), kind = Text(x, "kind");
                    RequireInitial(ValidRel(rel) && (kind is "file" or "directory"));
                    if (kind == "directory") return new CutTreeRow(rel, kind, 0, "");
                    long len = x.GetProperty("size").GetInt64(); string hash = Text(x, "sha256");
                    RequireInitial(len >= 0 && Regex.IsMatch(hash, "^[a-f0-9]{64}$"));
                    return new CutTreeRow(rel, kind, len, hash);
                }).OrderBy(x => x.path, StringComparer.OrdinalIgnoreCase).ToArray();
                RequireInitial(recordedRows.Length <= 512 && recordedRows.Select(x => x.path).Distinct(StringComparer.OrdinalIgnoreCase).Count() == recordedRows.Length);
                return new(true, recordedRows);
            }
            var pold = ReadTree(pbak, false); var ptarget = ReadTree(psource, true);
            RequireInitial(pold.rows.SequenceEqual(Recorded(ps.GetProperty("tree")).rows) &&
                pold.rows.SequenceEqual(Recorded(pi.GetProperty("old_tree")).rows) &&
                ptarget.rows.SequenceEqual(Recorded(pi.GetProperty("target_tree")).rows));
            var om = pold.rows.ToDictionary(x => x.path, StringComparer.OrdinalIgnoreCase);
            var tm = ptarget.rows.ToDictionary(x => x.path, StringComparer.OrdinalIgnoreCase);
            var plannedPrint = planned["print-agent"];
            RequireInitial(om.ContainsKey(primary) && tm.ContainsKey(primary) &&
                om[primary].sha256 == Text(plannedPrint, "installed_sha256") &&
                tm[primary].sha256 == Text(plannedPrint, "target_sha256"));
            var targetFiles = files.Where(x => x.Key.StartsWith(prefix, StringComparison.OrdinalIgnoreCase))
                .ToDictionary(x => x.Key[prefix.Length..], x => x.Value, StringComparer.OrdinalIgnoreCase);
            RequireInitial(targetFiles.Count == tm.Values.Count(x => x.kind == "file"));
            foreach (var row in tm.Values.Where(x => x.kind == "file"))
                RequireInitial(targetFiles.TryGetValue(row.path, out var exact) && exact.Size == row.size && exact.Sha == row.sha256);
            var oldHash = Convert.ToHexStringLower(SHA256.HashData(System.Text.Encoding.UTF8.GetBytes(
                string.Join("\n", pold.rows.Where(x => x.kind == "file").Select(x => x.path + "=" + x.sha256)))));
            RequireInitial(oldHash == Text(ps, "before_tree_sha256"));
            string suffix = ".__sokna-" + tx, probe = ".sokna-write-probe-" + tx;
            foreach (var row in om.Values.Concat(tm.Values))
                RequireInitial(!row.path.EndsWith(suffix, StringComparison.OrdinalIgnoreCase) && !row.path.Equals(probe, StringComparison.OrdinalIgnoreCase) &&
                    (!om.TryGetValue(row.path, out var o) || !tm.TryGetValue(row.path, out var n) || o.kind == n.kind));
            var plive = ReadTree(proot, true);
            var lm = plive.rows.ToDictionary(x => x.path, StringComparer.OrdinalIgnoreCase);
            var metadata = pi.GetProperty("metadata").EnumerateArray().ToDictionary(x => Text(x, "path"), StringComparer.OrdinalIgnoreCase);
            RequireInitial(metadata.Count == om.Count + 1 && metadata.ContainsKey(""));
            bool changed = false;
            foreach (var rel in om.Keys.Prepend(""))
            {
                var kind = rel == "" ? "directory" : om[rel].kind;
                RequireInitial(metadata.ContainsKey(rel) && Text(metadata[rel], "kind") == kind &&
                    (rel == "" || (lm.TryGetValue(rel, out var liveRow) && liveRow.kind == kind)));
                var p = rel == "" ? proot : Leaf(proot, rel);
                var meta = metadata[rel].GetProperty("meta");
                const AccessControlSections sections = AccessControlSections.Owner | AccessControlSections.Group | AccessControlSections.Access;
                var acl = kind == "directory" ? (FileSystemSecurity)new DirectoryInfo(p).GetAccessControl(sections) : new FileInfo(p).GetAccessControl(sections);
                var observed = acl.GetSecurityDescriptorSddlForm(sections); var priorAcl = Text(meta, "sddl");
                if (observed != priorAcl)
                {
                    RequireInitial(kind == "file");
                    var a = new RawSecurityDescriptor(priorAcl); var b = new RawSecurityDescriptor(observed);
                    RequireInitial((a.ControlFlags ^ b.ControlFlags) == ControlFlags.DiscretionaryAclAutoInherited &&
                        Equals(a.Owner, b.Owner) && Equals(a.Group, b.Group) && a.SystemAcl == null && b.SystemAcl == null &&
                        a.DiscretionaryAcl != null && b.DiscretionaryAcl != null && a.DiscretionaryAcl.BinaryLength == b.DiscretionaryAcl.BinaryLength);
                    var aa = new byte[a.DiscretionaryAcl!.BinaryLength]; var bb = new byte[b.DiscretionaryAcl!.BinaryLength];
                    a.DiscretionaryAcl.GetBinaryForm(aa, 0); b.DiscretionaryAcl.GetBinaryForm(bb, 0);
                    RequireInitial(aa.SequenceEqual(bb));
                }
                int attrs = meta.GetProperty("attributes").GetInt32();
                long creation = meta.GetProperty("creation_ticks").GetInt64(), write = meta.GetProperty("write_ticks").GetInt64();
                RequireInitial(creation >= DateTime.MinValue.Ticks && creation <= DateTime.MaxValue.Ticks &&
                    write >= DateTime.MinValue.Ticks && write <= DateTime.MaxValue.Ticks &&
                    (kind != "directory" || attrs == (int)File.GetAttributes(p)));
                changed |= attrs != (int)File.GetAttributes(p) || creation != File.GetCreationTimeUtc(p).Ticks || write != File.GetLastWriteTimeUtc(p).Ticks;
            }
            bool PrefixOf(string candidateFile, string candidateSource)
            {
                long left = new FileInfo(candidateFile).Length;
                if (left > new FileInfo(candidateSource).Length) return false;
                using var a = File.OpenRead(candidateFile); using var b = File.OpenRead(candidateSource);
                var aa = new byte[65536]; var bb = new byte[65536];
                while (left > 0)
                {
                    int n = (int)Math.Min(left, aa.Length); a.ReadExactly(aa.AsSpan(0, n)); b.ReadExactly(bb.AsSpan(0, n));
                    if (!aa.AsSpan(0, n).SequenceEqual(bb.AsSpan(0, n))) return false;
                    left -= n;
                }
                return true;
            }
            foreach (var row in plive.rows)
            {
                if (row.path == probe)
                {
                    RequireInitial(row.kind == "file" && row.size <= 5 && File.ReadAllBytes(Leaf(proot, row.path)).SequenceEqual(System.Text.Encoding.UTF8.GetBytes("probe").Take((int)row.size)));
                    changed = true; continue;
                }
                if (row.path.EndsWith(suffix, StringComparison.OrdinalIgnoreCase))
                {
                    string rel = row.path[..^suffix.Length]; var p = Leaf(proot, row.path);
                    RequireInitial(row.kind == "file" &&
                        ((om.TryGetValue(rel, out var oldRow) && oldRow.kind == "file" && PrefixOf(p, Leaf(pbak, rel))) ||
                         (tm.TryGetValue(rel, out var newRow) && newRow.kind == "file" && PrefixOf(p, Leaf(psource, rel)))));
                    changed = true; continue;
                }
                bool isOld = om.TryGetValue(row.path, out var orow) && row == orow;
                bool isTarget = tm.TryGetValue(row.path, out var trow) && row == trow;
                RequireInitial(isOld || isTarget); changed |= !isOld;
            }
            var preg = ps.GetProperty("registration"); var fence = ps.GetProperty("print_fence");
            string imagePath = Text(preg, "image_path");
            int priorStart = preg.GetProperty("start").GetInt32();
            RequireInitial((priorStart is 2 or 3 or 4) && priorStart == fence.GetProperty("Start").GetInt32() &&
                imagePath == Text(fence, "ImagePath") && JsonElement.DeepEquals(preg.GetProperty("delayed"), fence.GetProperty("Delayed")) &&
                Text(preg, "account").Equals("LocalSystem", StringComparison.OrdinalIgnoreCase) &&
                RegistrationMatches("print-agent", imagePath, Leaf(proot, primary), data));
            using var pk = Registry.LocalMachine.OpenSubKey(@"SYSTEM\CurrentControlSet\Services\SoknaPrintWorker");
            RequireInitial(pk != null && Convert.ToString(pk.GetValue("ImagePath")) == imagePath &&
                string.Equals(Convert.ToString(pk.GetValue("ObjectName")), "LocalSystem", StringComparison.OrdinalIgnoreCase));
            int pstart = Convert.ToInt32(pk!.GetValue("Start", -1));
            if (forwardPrint)
            {
                RequireInitial(pstart == 2 && Convert.ToInt32(pk.GetValue("DelayedAutoStart", -1)) == 1 &&
                    !lm.Keys.Any(x => x == probe || x.EndsWith(suffix, StringComparison.OrdinalIgnoreCase)));
                foreach (var row in tm.Values) RequireInitial(lm.TryGetValue(row.path, out var actual) && actual == row);
                string activation = Evidence("print-registration-intent.json");
                using var ad = ReadRecoveryJson(activation); var act = ad.RootElement;
                var liveTreeHash = Convert.ToHexStringLower(SHA256.HashData(System.Text.Encoding.UTF8.GetBytes(
                    string.Join("\n", plive.rows.Where(x => x.kind == "file").Select(x => x.path + "=" + x.sha256)))));
                RequireInitial(Text(act, "format") == "sokna-windows-print-activation-intent-v1" &&
                    Text(act, "transaction_id") == tx && Text(act, "correlation_id") == corr &&
                    Text(act, "target_tree_sha256") == liveTreeHash);
                var eventPath = Evidence("system-events.jsonl");
                RequireInitial(new FileInfo(eventPath).Length is > 0 and <= 4 * 1024 * 1024);
                int printStarted = 0, printRegistered = 0, printCompleted = 0, runtimeKept = 0;
                int maintenanceStarted = 0, maintenanceCompleted = 0, engineCompleted = 0, recoveryKept = 0;
                foreach (var line in File.ReadLines(eventPath))
                {
                    if (string.IsNullOrWhiteSpace(line)) continue;
                    using var ed = JsonDocument.Parse(line); var e = ed.RootElement;
                    RequireInitial(Text(e, "transaction_id") == tx && Text(e, "correlation_id") == corr);
                    string name = Text(e, "event_name"), id = Text(e, "component"), result = Text(e, "result");
                    RequireInitial(!name.StartsWith("rollback_", StringComparison.Ordinal) &&
                        name is not ("component_action_failed" or "powershell_lifecycle_completed"));
                    if (name == "component_action_started")
                    {
                        RequireInitial(result == "started");
                        if (id == "print-agent") { RequireInitial(runtimeKept == 1 && printStarted == 0); printStarted++; }
                        else { RequireInitial(maintenanceCut && id == "maintenance" && printCompleted == 1 && maintenanceStarted == 0); maintenanceStarted++; }
                    }
                    if (name == "print_registration_preserved") { RequireInitial(id == "print-agent" && result == "completed" && printStarted == 1); printRegistered++; }
                    if (name == "component_action_completed")
                    {
                        if (id == "runtime") { RequireInitial(result == "kept" && printStarted == 0); runtimeKept++; }
                        else if (id == "print-agent")
                        {
                            RequireInitial(result == "completed" && printRegistered == 1 && printCompleted == 0 &&
                                Text(e.GetProperty("data"), "action") == Text(plannedPrint, "action") &&
                                Text(e.GetProperty("data"), "after_sha256") == tm[primary].sha256);
                            printCompleted++;
                        }
                        else
                        {
                            RequireInitial(maintenanceCut && forwardMaintenance && maintenanceStarted == 1 &&
                                (id is "maintenance" or "maintenance-update-engine" or "maintenance-recovery-console"));
                            var row = e.GetProperty("data"); var action = Text(planned[id], "action");
                            RequireInitial(Text(row, "action") == action && Text(row, "after_sha256") == Text(planned[id], "target_sha256") &&
                                result == (action == "KEEP" ? "kept" : "completed"));
                            if (id == "maintenance") { RequireInitial(maintenanceCompleted == 0); maintenanceCompleted++; }
                            else if (id == "maintenance-update-engine") { RequireInitial(maintenanceCompleted == 1 && engineCompleted == 0); engineCompleted++; }
                            else { RequireInitial(maintenanceCompleted == 1 && recoveryKept == 0 && action == "KEEP"); recoveryKept++; }
                        }
                    }
                }
                RequireInitial(runtimeKept == 1 && printStarted == 1 && printRegistered == 1 && printCompleted == 1);
                RequireInitial(!maintenanceCut || maintenanceStarted == 1);
                foreach (var id in ids.Where(x => x != "print-agent" && (!maintenanceCut || x is "runtime" or "maintenance-recovery-console")))
                {
                    var previous = Text(planned[id], "installed_sha256");
                    RequireInitial(Regex.IsMatch(previous, "^[a-f0-9]{64}$") &&
                        RecoveryHash(ProgramFile(Text(components[id], "installed_primary"))) == previous &&
                        Text(planned[id], "action") != "INSTALL");
                }
                if (maintenanceCut)
                {
                    RequireInitial((Text(planned["maintenance"], "action") is "UPDATE" or "REPAIR") &&
                        (Text(planned["maintenance-update-engine"], "action") is "UPDATE" or "REPAIR" or "KEEP") &&
                        Text(planned["maintenance-recovery-console"], "action") == "KEEP");
                    var msnap = Evidence(@"rollback\maintenance.snapshot.json"); var mcopy = Evidence("maintenance-copy-intent.json");
                    using var md = ReadRecoveryJson(msnap, 4 * 1024 * 1024); using var mcd = ReadRecoveryJson(mcopy, 4 * 1024 * 1024);
                    var ms = md.RootElement; var mc = mcd.RootElement;
                    var mparent = Path.Combine(install, "Maintenance"); var mroot = Path.Combine(mparent, "App");
                    var mbak = Path.Combine(backup, "maintenance"); var msource = Path.Combine(install, "_payload", "maintenance", "app");
                    RequireInitial(Text(ms, "format") == "sokna-windows-component-snapshot-v1" &&
                        Text(ms, "transaction_id") == tx && Text(ms, "correlation_id") == corr && ms.GetProperty("sequence").GetInt32() == 1 &&
                        Text(ms, "component_id") == "maintenance" && Same(Canonical(Text(ms, "root")), mroot) &&
                        Same(Canonical(Text(ms, "backup")), mbak) && Text(ms, "service") == "SoknaMaintenanceSupervisor" &&
                        ExactBool(ms, "existed", true) && ExactBool(ms, "was_installed", true) &&
                        (ms.GetProperty("was_running").ValueKind is JsonValueKind.True or JsonValueKind.False) &&
                        ms.GetProperty("registration").ValueKind == JsonValueKind.Object && ms.GetProperty("print_fence").ValueKind == JsonValueKind.Null);
                    var mold = ReadTree(mbak, false); var mtarg = ReadTree(msource, true);
                    string TreeSha(CutTree t) => Convert.ToHexStringLower(SHA256.HashData(System.Text.Encoding.UTF8.GetBytes(
                        string.Join("\n", t.rows.Where(x => x.kind == "file").Select(x => x.path + "=" + x.sha256)))));
                    RequireInitial(mold.rows.SequenceEqual(Recorded(ms.GetProperty("tree")).rows) && TreeSha(mold) == Text(ms, "before_tree_sha256"));
                    foreach (var (id, name) in new[] { ("maintenance","SoknaMaintenanceSupervisor.exe"), ("maintenance-update-engine","SoknaMaintenanceUpdateEngine.exe") })
                    {
                        RequireInitial(mold.rows.Single(x => x.path == name).sha256 == Text(planned[id], "installed_sha256") &&
                            mtarg.rows.Single(x => x.path == name).sha256 == Text(planned[id], "target_sha256"));
                    }
                    const string mprefix = "_payload/maintenance/app/";
                    var mfiles = files.Where(x => x.Key.StartsWith(mprefix, StringComparison.OrdinalIgnoreCase))
                        .ToDictionary(x => x.Key[mprefix.Length..], x => x.Value, StringComparer.OrdinalIgnoreCase);
                    RequireInitial(mfiles.Count == mtarg.rows.Count(x => x.kind == "file"));
                    foreach (var row in mtarg.rows.Where(x => x.kind == "file"))
                        RequireInitial(mfiles.TryGetValue(row.path, out var exact) && exact.Size == row.size && exact.Sha == row.sha256);
                    RequireInitial(Text(mc, "format") == "sokna-windows-tree-copy-v1" && Text(mc, "transaction_id") == tx &&
                        Same(Canonical(Text(mc, "target")), mroot) && mtarg.rows.SequenceEqual(Recorded(mc.GetProperty("source_tree")).rows));
                    string StagePath(string key, string marker)
                    {
                        var p = Canonical(Text(mc, key)); var n = Path.GetFileName(p);
                        RequireInitial(Same(Path.GetDirectoryName(p)!, mparent) && n.StartsWith(marker, StringComparison.OrdinalIgnoreCase) &&
                            Guid.TryParseExact(n[marker.Length..], "N", out _));
                        AssertProofPath(mparent, false, program: true);
                        if (Exists(p)) AssertProofPath(p, false, program: true);
                        return p;
                    }
                    var mStage = StagePath("stage", "App.__incoming."); var moved = StagePath("old_tree", "App.__old.");
                    CutTree MaybeTree(string p) => Exists(p) ? ReadTree(p, true) : new(false, []);
                    var mlive = MaybeTree(mroot); var movedTree = MaybeTree(moved);
                    var stageTree = ProveInitialCutTree(mStage, msource, mfiles);
                    if (movedTree.exists) RequireInitial(movedTree.rows.SequenceEqual(mold.rows));
                    var allowed = new HashSet<string>(StringComparer.OrdinalIgnoreCase) { "App", "Recovery", Path.GetFileName(mStage), Path.GetFileName(moved) };
                    foreach (var p in Directory.EnumerateFileSystemEntries(mparent)) RequireInitial(allowed.Contains(Path.GetFileName(p)));
                    var recovery = ReadTree(Path.Combine(mparent, "Recovery"), true);
                    // Independent Recovery 013 -> 017 retains its exact backup and
                    // immutable receipt alongside the executable. Verify them, never
                    // delete them or mistake them for an unrelated App staging file.
                    var recRows = recovery.rows.ToDictionary(x => x.path, StringComparer.OrdinalIgnoreCase);
                    const string recExe = "SoknaMaintenanceRecoveryConsole.exe";
                    const string recBackup = recExe + ".before-017";
                    const string recReceipt = "recovery-transition-013-017.json";
                    RequireInitial(recRows.TryGetValue(recExe, out var recPrimary) && recPrimary.kind == "file" &&
                        recPrimary.sha256 == Text(planned["maintenance-recovery-console"], "installed_sha256"));
                    if (recRows.Count != 1)
                    {
                        const string before017 = "6d3f6af078b8b7c484d03b32c5376891216c06f9ec038b12939ae26691508f69";
                        const string after017 = "9de81a7d36470692249967dd92dcdad9dc2d45ccf8c41e32f60a12f1f19f2024";
                        RequireInitial(recRows.Count == 3 && recPrimary!.sha256 == after017 &&
                            recRows.TryGetValue(recBackup, out var recOld) && recOld.kind == "file" && recOld.sha256 == before017 &&
                            recRows.TryGetValue(recReceipt, out var recProof) && recProof.kind == "file");
                        using var rd = ReadRecoveryJson(Path.Combine(mparent, "Recovery", recReceipt));
                        var rr = rd.RootElement;
                        RequireInitial(Text(rr, "format") == "sokna-recovery-independent-transition-v1" &&
                            Text(rr, "status") == "COMMITTED" && Text(rr, "before_version") == "0.1.3" &&
                            Text(rr, "after_version") == "0.1.7" && Text(rr, "before_sha256") == before017 &&
                            Text(rr, "after_sha256") == after017 && Text(rr, "maintenance_version") == "0.3.29" &&
                            ExactBool(rr, "pair_unchanged", true) && ExactBool(rr, "supervisor_not_restarted", true) &&
                            ExactBool(rr, "identity_unchanged", true) && ExactBool(rr, "historical_receipts_changed", false) &&
                            ExactBool(rr, "acl_unchanged", true) && ExactBool(rr, "business_data_mutated", false));
                    }
                    var mr = ms.GetProperty("registration"); var mImage = Text(mr, "image_path");
                    RequireInitial((mr.GetProperty("start").GetInt32() is 2 or 3 or 4) &&
                        Text(mr, "account").Equals("LocalSystem", StringComparison.OrdinalIgnoreCase) &&
                        RegistrationMatches("maintenance", mImage, Path.Combine(mroot, "SoknaMaintenanceSupervisor.exe"), data));
                    using var mk = Registry.LocalMachine.OpenSubKey(@"SYSTEM\CurrentControlSet\Services\SoknaMaintenanceSupervisor");
                    RequireInitial(mk != null && Convert.ToString(mk.GetValue("ImagePath")) == mImage &&
                        string.Equals(Convert.ToString(mk.GetValue("ObjectName")), "LocalSystem", StringComparison.OrdinalIgnoreCase));
                    int mStart = Convert.ToInt32(mk!.GetValue("Start", -1));
                    var stages = new List<CutStage> {
                        new("retained-print-cut-intent.json", RecoveryHash(pintent), plive),
                        new("print-registration-intent.json", RecoveryHash(activation), plive),
                        new("maintenance-copy-intent.json", RecoveryHash(mcopy), stageTree),
                        new("maintenance-old-tree", RecoveryHash(mcopy), movedTree) };
                    if (forwardMaintenance)
                    {
                        RequireInitial((mStart is 2 or 4) && mlive.exists && mlive.rows.SequenceEqual(mtarg.rows) && !stageTree.exists && !movedTree.exists);
                        var maPath = Evidence("maintenance-registration-intent.json"); using var mad = ReadRecoveryJson(maPath);
                        var ma = mad.RootElement;
                        RequireInitial(Text(ma, "format") == "sokna-windows-maintenance-activation-intent-v1" &&
                            Text(ma, "transaction_id") == tx && Text(ma, "correlation_id") == corr && Text(ma, "plan_sha256") == planSha &&
                            Text(ma, "snapshot_sha256") == RecoveryHash(msnap) && Text(ma, "copy_intent_sha256") == RecoveryHash(mcopy) &&
                            Text(ma, "target_tree_sha256") == TreeSha(mlive) && Text(ma, "image_path") == mImage);
                        stages.Add(new("maintenance-registration-intent.json", RecoveryHash(maPath), mlive));
                    }
                    else RequireInitial(mStart == 4 && (!mlive.exists || mlive.rows.SequenceEqual(mold.rows) || mlive.rows.SequenceEqual(mtarg.rows)) &&
                        (mlive.exists || movedTree.exists));
                    return new(install, data, tx, corr, planPath, planSha, coreSha, RecoveryHash(corePath), RecoveryHash(wrapPath),
                        [new("print-agent", RecoveryHash(psnap), plive, true, imagePath), new("maintenance", RecoveryHash(msnap), mlive, true, mImage)], stages.ToArray());
                }
                RequireInitial(!Exists(Path.Combine(backup, "maintenance.snapshot.json")));
                return new(install, data, tx, corr, planPath, planSha, coreSha, RecoveryHash(corePath), RecoveryHash(wrapPath),
                    [new("print-agent", RecoveryHash(psnap), plive, true, imagePath)],
                    [new("retained-print-cut-intent.json", RecoveryHash(pintent), plive), new("print-registration-intent.json", RecoveryHash(activation), plive)]);
            }
            RequireInitial(changed ? pstart == 4 : pstart == priorStart || pstart is 3 or 4);
            return new(install, data, tx, corr, planPath, planSha, coreSha, RecoveryHash(corePath), RecoveryHash(wrapPath),
                [new("print-agent", RecoveryHash(psnap), plive, true, imagePath)], [new("retained-print-cut-intent.json", RecoveryHash(pintent), plive)]);
        }
        RequireInitial(!forwardPrint && !Exists(Path.Combine(dir, "print-registration-intent.json")));
        var runtime = planned["runtime"]; const string source = "_payload/runtime/SoknaRuntimeService.exe";
        RequireInitial((Text(runtime, "action") is "UPDATE" or "REPAIR") &&
            Text(components["runtime"], "payload_primary") == source &&
            Text(components["runtime"], "installed_primary") == "Runtime/SoknaRuntimeService.exe");
        var snap = Evidence(@"rollback\runtime.snapshot.json");
        using var sd = ReadRecoveryJson(snap); var rowSnap = sd.RootElement;
        var rootPath = Path.Combine(install, "Runtime"); var bak = Path.Combine(backup, "runtime");
        var old = Path.Combine(bak, "SoknaRuntimeService.exe"); AssertProofPath(bak, false); AssertProofPath(old, false);
        RequireInitial(Directory.EnumerateFileSystemEntries(bak).Count() == 1);
        var oldSha = RecoveryHash(old); var oldSize = new FileInfo(old).Length;
        var treeSha = Convert.ToHexStringLower(SHA256.HashData(System.Text.Encoding.UTF8.GetBytes("SoknaRuntimeService.exe=" + oldSha)));
        RequireInitial(oldSha == Text(runtime, "installed_sha256") && oldSize > 0 &&
            Text(rowSnap, "format") == "sokna-windows-component-snapshot-v1" && Text(rowSnap, "transaction_id") == tx &&
            Text(rowSnap, "correlation_id") == corr && rowSnap.GetProperty("sequence").GetInt32() == 0 &&
            Text(rowSnap, "component_id") == "runtime" && Same(Canonical(Text(rowSnap, "root")), rootPath) &&
            Same(Canonical(Text(rowSnap, "backup")), bak) && Text(rowSnap, "service") == "SoknaRuntime" &&
            Text(rowSnap, "before_tree_sha256") == treeSha && ExactBool(rowSnap, "existed", true) &&
            ExactBool(rowSnap, "was_installed", true) && (rowSnap.GetProperty("was_running").ValueKind is JsonValueKind.True or JsonValueKind.False) &&
            rowSnap.GetProperty("print_fence").ValueKind == JsonValueKind.Null);
        var oldTree = rowSnap.GetProperty("tree"); var oldRows = oldTree.GetProperty("rows");
        RequireInitial(ExactBool(oldTree, "exists", true) && oldRows.GetArrayLength() == 1 &&
            Text(oldRows[0], "path") == "SoknaRuntimeService.exe" && Text(oldRows[0], "kind") == "file" &&
            Text(oldRows[0], "sha256") == oldSha && oldRows[0].GetProperty("size").GetInt64() == oldSize);
        var registration = rowSnap.GetProperty("registration"); var image = Text(registration, "image_path");
        var file = ProgramFile("Runtime/SoknaRuntimeService.exe");
        RequireInitial(RegistrationMatches("runtime", image, file, data) &&
            Text(registration, "account").Equals("LocalSystem", StringComparison.OrdinalIgnoreCase) &&
            (registration.GetProperty("start").GetInt32() is 2 or 3 or 4));
        var intentPath = Evidence("retained-runtime-cut-intent.json");
        using var idoc = ReadRecoveryJson(intentPath); var intent = idoc.RootElement;
        var target = ProgramFile(source); var targetSha = files[source].Sha;
        RequireInitial(Text(intent, "format") == "sokna-windows-retained-runtime-cut-v1" && Text(intent, "transaction_id") == tx &&
            Text(intent, "correlation_id") == corr && Text(intent, "plan_sha256") == planSha && Text(intent, "snapshot_sha256") == RecoveryHash(snap) &&
            Text(intent, "old_state_sha256") == oldStateSha && Text(intent, "old_sha256") == oldSha &&
            Text(intent, "target_sha256") == targetSha && intent.GetProperty("old_size").GetInt64() == oldSize &&
            intent.GetProperty("target_size").GetInt64() == files[source].Size);
        void Meta(string p, JsonElement expected, bool directory)
        {
            const AccessControlSections sections = AccessControlSections.Owner | AccessControlSections.Group | AccessControlSections.Access;
            var acl = directory ? (FileSystemSecurity)new DirectoryInfo(p).GetAccessControl(sections) : new FileInfo(p).GetAccessControl(sections);
            var observed = acl.GetSecurityDescriptorSddlForm(sections);
            var prior = Text(expected, "sddl");
            bool EquivalentLeafAcl()
            {
                if (observed == prior) return true;
                var a = new RawSecurityDescriptor(prior); var b = new RawSecurityDescriptor(observed);
                if ((a.ControlFlags ^ b.ControlFlags) != ControlFlags.DiscretionaryAclAutoInherited ||
                    !Equals(a.Owner, b.Owner) || !Equals(a.Group, b.Group) ||
                    a.SystemAcl != null || b.SystemAcl != null || a.DiscretionaryAcl == null || b.DiscretionaryAcl == null ||
                    a.DiscretionaryAcl.BinaryLength != b.DiscretionaryAcl.BinaryLength) return false;
                var aa = new byte[a.DiscretionaryAcl.BinaryLength]; var bb = new byte[b.DiscretionaryAcl.BinaryLength];
                a.DiscretionaryAcl.GetBinaryForm(aa, 0); b.DiscretionaryAcl.GetBinaryForm(bb, 0);
                return aa.SequenceEqual(bb);
            }
            RequireInitial((directory ? observed == prior : EquivalentLeafAcl()) &&
                (!directory || (int)File.GetAttributes(p) == expected.GetProperty("attributes").GetInt32()));
            foreach (var k in new[] { "creation_ticks", "write_ticks" })
                RequireInitial(expected.GetProperty(k).GetInt64() >= DateTime.MinValue.Ticks && expected.GetProperty(k).GetInt64() <= DateTime.MaxValue.Ticks);
        }
        Meta(file, intent.GetProperty("file_meta"), false); Meta(rootPath, intent.GetProperty("root_meta"), true);
        var liveHash = RecoveryHash(file); var liveSize = new FileInfo(file).Length;
        RequireInitial((liveHash == oldSha && liveSize == oldSize) || (liveHash == targetSha && liveSize == files[source].Size));
        using var key = Registry.LocalMachine.OpenSubKey(@"SYSTEM\CurrentControlSet\Services\SoknaRuntime");
        RequireInitial(key != null && Convert.ToString(key.GetValue("ImagePath")) == image &&
            string.Equals(Convert.ToString(key.GetValue("ObjectName")), "LocalSystem", StringComparison.OrdinalIgnoreCase));
        var start = Convert.ToInt32(key!.GetValue("Start", -1));
        RequireInitial(liveHash == oldSha ? start == registration.GetProperty("start").GetInt32() || start is 3 or 4 : start == 4);
        var stage = file + ".__sokna-" + tx;
        RequireInitial(Directory.EnumerateFileSystemEntries(rootPath).All(p => Same(p, file) || Same(p, stage)));
        var rows = new List<CutTreeRow> { new("SoknaRuntimeService.exe", "file", liveSize, liveHash) };
        if (Exists(stage))
        {
            AssertProofPath(stage, false, program: true);
            long size = new FileInfo(stage).Length;
            bool Prefix(string candidate)
            {
                if (size > new FileInfo(candidate).Length) return false;
                using var a = File.OpenRead(stage); using var b = File.OpenRead(candidate);
                var aa = new byte[65536]; var bb = new byte[65536]; long left = size;
                while (left > 0)
                {
                    int n = (int)Math.Min(left, aa.Length);
                    a.ReadExactly(aa.AsSpan(0, n)); b.ReadExactly(bb.AsSpan(0, n));
                    if (!aa.AsSpan(0, n).SequenceEqual(bb.AsSpan(0, n))) return false;
                    left -= n;
                }
                return true;
            }
            RequireInitial(Prefix(target) || Prefix(old));
            rows.Add(new(Path.GetFileName(stage), "file", size, RecoveryHash(stage)));
        }
        var live = new CutTree(true, rows.OrderBy(x => x.path, StringComparer.OrdinalIgnoreCase).ToArray());
        return new(install, data, tx, corr, planPath, planSha, coreSha, RecoveryHash(corePath), RecoveryHash(wrapPath),
            [new("runtime", RecoveryHash(snap), live, true, image)], [new("retained-runtime-cut-intent.json", RecoveryHash(intentPath), live)]);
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
        string install = "نامشخص", data = DefaultData, printData = Path.Combine(DefaultData, "print-worker");
        bool existing = false; bool? paired = null; string version = "نامشخص", shellVersion = "نامشخص";
        var installs = new List<string>(); var dataRoots = new List<string>();
        var registryInstalls = new List<string>(); var registryData = new List<string>(); var notes = new List<string>();
        var printRoots = new List<string>();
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
                    if (service.GetValue("Environment") is string[] serviceEnvironment)
                        foreach (var item in serviceEnvironment)
                        {
                            var eq = item.IndexOf('=');
                            if (eq > 0 && (item[..eq].Equals("SOKNA_PRINT_WORKER_DATA_ROOT", StringComparison.OrdinalIgnoreCase) || item[..eq].Equals("SOKNA_PRINT_AGENT_DATA_ROOT", StringComparison.OrdinalIgnoreCase)))
                                printRoots.Add(PrintDataPath(item[(eq + 1)..]));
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
                    var configuredPrintData = Convert.ToString(print?.GetValue("DataRoot"));
                    if (!string.IsNullOrWhiteSpace(configuredPrintData)) printRoots.Add(PrintDataPath(configuredPrintData));
                }
            }
            foreach (var name in new[] { "SOKNA_PRINT_WORKER_DATA_ROOT", "SOKNA_PRINT_AGENT_DATA_ROOT" })
            {
                var value = Environment.GetEnvironmentVariable(name, EnvironmentVariableTarget.Machine);
                if (!string.IsNullOrWhiteSpace(value)) printRoots.Add(PrintDataPath(value));
            }
            // The main lifecycle root is resolved from Runtime/Maintenance and
            // the committed state. PrintWorker's registry root is independent.
            if (HasData(DefaultData)) dataRoots.Add(Canonical(DefaultData));
            if (!string.IsNullOrWhiteSpace(selectedData))
            {
                var hint = Canonical(selectedData);
                if (!Exists(Path.Combine(hint, State))) throw new InvalidOperationException("INSTALL_SELECTED_DATA_UNVERIFIED");
                dataRoots.Add(hint);
            }
            data = Choose(dataRoots, DefaultData, "INSTALL_DATA_ROOT_CONFLICT");
            var printParents = printRoots.Select(x => ParentOfKnown(x, "print-worker")).ToArray();
            foreach (var hint in registryData.Distinct(StringComparer.OrdinalIgnoreCase))
            {
                if (dataRoots.Count > 0 && printParents.Any(x => Same(x, hint)) && !Same(hint, data))
                {
                    notes.Add("Separate PrintWorker data-root registration is not a main lifecycle root: " + hint);
                    continue;
                }
                if (HasData(hint)) dataRoots.Add(hint); else notes.Add("Stale empty data hint ignored: " + hint);
            }
            data = Choose(dataRoots, DefaultData, "INSTALL_DATA_ROOT_CONFLICT");
            printData = Choose(printRoots, Path.Combine(DefaultData, "print-worker"), "INSTALL_PRINT_DATA_ROOT_CONFLICT");
            _ = Exists(printData);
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
                var recordedPrint = Text(state, "print_data_root");
                if (recordedPrint.Length > 0 && !Same(PrintDataPath(recordedPrint), printData))
                    throw new InvalidOperationException("INSTALL_PRINT_DATA_ROOT_CONFLICT");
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
            if (Same(printData, install) || printData.StartsWith(install + "\\", StringComparison.OrdinalIgnoreCase) ||
                install.StartsWith(printData + "\\", StringComparison.OrdinalIgnoreCase))
                throw new InvalidOperationException("INSTALL_PRINT_DATA_ROOT_CONFLICT");
            if (Same(install, data) || install.StartsWith(data + "\\", StringComparison.OrdinalIgnoreCase) || data.StartsWith(install + "\\", StringComparison.OrdinalIgnoreCase))
                throw new InvalidOperationException("INSTALL_ROOT_OVERLAP");
            existing |= HasProgram(install) || HasData(data);
            ValidateLegacyPrintState(printData, install, data, version, notes);
            if (paired == true &&
                (!Exists(Path.Combine(printData, "secret.dat")) || !Exists(Path.Combine(printData, "config.json"))))
                throw new InvalidOperationException("INSTALL_PRINT_DATA_ROOT_UNVERIFIED");
            string? interrupted;
            try { interrupted = InterruptedLifecycle(data, install, committedTransaction); }
            catch { throw new InvalidOperationException("INSTALL_INTERRUPTED_TRANSACTION"); }
            if (interrupted != null && stateExists && interrupted == committedTransaction && paired == true &&
                (!requireSelectedRoot || Same(install, proposed)))
            {
                try { _ = ProveMissingInitialState(install, data, reconcileCommit: true); }
                catch (Exception ex)
                {
                    notes.Add(Regex.IsMatch(ex.Message, "^INSTALL_INITIAL_STATE_PROOF_UNVERIFIED_[0-9]{1,5}$") ? ex.Message : "INSTALL_RETAINED_COMMIT_PROOF_" + ex.GetType().Name);
                    throw new InvalidOperationException("INSTALL_COMMIT_UNVERIFIED");
                }
                throw new InvalidOperationException("INSTALL_COMMIT_RECONCILABLE");
            }
            if (interrupted != null && (!stateExists || interrupted != committedTransaction || paired != false))
            {
                existing = true;
                if (!stateExists && (!requireSelectedRoot || Same(install, proposed)))
                {
                    try { _ = ProveInitialCut(install, data, interrupted); }
                    catch (Exception ex)
                    {
                        notes.Add(Regex.IsMatch(ex.Message, "^INSTALL_INITIAL_STATE_PROOF_UNVERIFIED_[0-9]{1,5}$") ? ex.Message : "INSTALL_INITIAL_CUT_PROOF_" + ex.GetType().Name);
                        throw new InvalidOperationException("INSTALL_INTERRUPTED_TRANSACTION");
                    }
                    throw new InvalidOperationException("INSTALL_INITIAL_ROLLBACK_AVAILABLE");
                }
                if (stateExists && paired == true && (!requireSelectedRoot || Same(install, proposed)))
                {
                    InitialCutProof retainedProof;
                    var pendingDir = Path.Combine(data, "Installer", "logs", interrupted);
                    bool forwardPrint = Exists(Path.Combine(pendingDir, "print-registration-intent.json"));
                    bool maintenanceCut = Exists(Path.Combine(pendingDir, "maintenance-copy-intent.json"));
                    bool forwardMaintenance = Exists(Path.Combine(pendingDir, "maintenance-registration-intent.json"));
                    try { retainedProof = ProveRetainedRuntimeCut(install, data, interrupted, forwardPrint, maintenanceCut, forwardMaintenance); }
                    catch (Exception ex)
                    {
                        notes.Add(Regex.IsMatch(ex.Message, "^INSTALL_INITIAL_STATE_PROOF_UNVERIFIED_[0-9]{1,5}$") ? ex.Message : "INSTALL_RETAINED_RUNTIME_PROOF_" + ex.GetType().Name);
                        throw new InvalidOperationException("INSTALL_INTERRUPTED_TRANSACTION");
                    }
                    if (maintenanceCut) throw new InvalidOperationException(forwardMaintenance ? "INSTALL_RETAINED_MAINTENANCE_FORWARD_AVAILABLE" : "INSTALL_RETAINED_MAINTENANCE_ROLLBACK_AVAILABLE");
                    if (forwardPrint) throw new InvalidOperationException("INSTALL_RETAINED_PRINT_FORWARD_AVAILABLE");
                    throw new InvalidOperationException(retainedProof.Snapshots[0].id == "print-agent" ? "INSTALL_RETAINED_PRINT_ROLLBACK_AVAILABLE" : "INSTALL_RETAINED_RUNTIME_ROLLBACK_AVAILABLE");
                }
                throw new InvalidOperationException("INSTALL_INTERRUPTED_TRANSACTION");
            }
            if (interrupted != null && stateExists && !NeedsHostReconciliation(data, committedTransaction))
                throw new InvalidOperationException("INSTALL_INTERRUPTED_TRANSACTION");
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
                var printParent = ParentOfKnown(printData, "print-worker");
                if (!Same(printParent, data))
                {
                    WindowsOperationGate.AssertNoDisaster(printParent);
                    WindowsOperationGate.AssertNoPairing(printParent);
                }
            }
            if (requireSelectedRoot && !Same(install, proposed)) throw new InvalidOperationException("INSTALL_SELECT_DETECTED_ROOT");
            var result = new Result(install, data, printData, "OK",
                existing ? "نصب موجود و مسیرهای اصلی و مستقل PrintWorker شناسایی شدند؛ برنامه تغییر اجزا جداگانه بررسی می‌شود." : "شاهدی از نصب عملیاتی قبلی یافت نشد؛ مسیر نصب جدید آماده بررسی است.",
                existing, paired, version, shellVersion, Evidence());
            AssertOperationalRoots(result);
            return result;
        }
        catch (Exception ex)
        {
            var code = ex is InvalidOperationException && Regex.IsMatch(ex.Message, "^(INSTALL_|WINDOWS_|DISASTER_)[A-Z_]{1,70}$") ? ex.Message : ex is JsonException ? "INSTALL_STATE_UNVERIFIED" : "INSTALL_INSPECTION_FAILED";
            return new(install, data, printData, code, Explain(code), existing, null, version, shellVersion, Evidence());
        }
    }
    internal static string Explain(string code) => code switch
    {
        "INSTALL_ROOT_CONFLICT" => "شواهد مسیر برنامه با یکدیگر تعارض دارند. هیچ نصب یا حذفی انجام ندهید؛ مسیرهای ثبت سرویس و نصب قبلی باید با گزارش عیب‌یابی بررسی شوند.",
        "INSTALL_DATA_ROOT_CONFLICT" or "INSTALL_STATE_ROOT_CONFLICT" => "مسیر داده اصلی یا هویت نصب ثبت‌شده با هم تعارض دارند؛ داده و اتصال قبلی حفظ می‌شوند. مسیر معتبر باید پیش از تعمیر احراز شود.",
        "INSTALL_PRINT_DATA_ROOT_CONFLICT" => "چند منبع پایدار برای مسیر داده PrintWorker مسیرهای متفاوتی معرفی می‌کنند؛ هیچ تنظیمی بازنویسی نمی‌شود.",
        "INSTALL_PRINT_DATA_ROOT_UNVERIFIED" => "نصب متصل است اما تنظیمات و اعتبارنامه‌های PrintWorker در مسیر معرفی‌شده احراز نشدند؛ از مسیر دیگر کپی یا اتصال مجدد خودکار انجام نمی‌شود.",
        "INSTALL_PRINT_CUSTOM_ROOT_UNPROVEN" => "مسیر سفارشی PrintWorker در رجیستری ۶۴ بیتی پایدار احراز نشد؛ پیش از تغییر سرویس باید همان مسیر تأیید شود.",
        "INSTALL_PRINT_LEGACY_STATE_AMBIGUOUS" => "در مسیر مستقل PrintWorker یک سابقه نصب قدیمی پیدا شد که رابطه آن با نصب اصلی قابل اثبات نیست؛ هیچ‌یک از دو سابقه تغییر نمی‌کند.",
        "INSTALL_RETAINED_MAINTENANCE_FORWARD_AVAILABLE" => "نسخه جدید Maintenance و Update Engine احراز شده است؛ فقط ادامه رو به جلو مجاز است.",
        "INSTALL_RETAINED_MAINTENANCE_ROLLBACK_AVAILABLE" => "کپی Maintenance پیش از فعال‌سازی قطع شده است؛ فقط همان مؤلفه بازگردانی می‌شود.",
        "INSTALL_RETAINED_PRINT_FORWARD_AVAILABLE" => "عامل چاپ جدید فعال و احراز شده است. نسخه قبلی بازگردانده نمی‌شود؛ تأیید مرحله تکمیل‌شده و ادامه ارتقای اجزای باقی‌مانده امکان‌پذیر است.",
        "INSTALL_RETAINED_PRINT_ROLLBACK_AVAILABLE" => "ارتقای عامل چاپ پیش از فعال شدن نسخه جدید قطع شده است. بازگردانی فایل‌ها و ثبت قبلی سرویس با حفظ صف چاپ امکان‌پذیر است.",
        "INSTALL_RETAINED_RUNTIME_ROLLBACK_AVAILABLE" => "ارتقای Runtime پیش از جایگزینی ثبت سرویس قطع شده است. بازگردانی نسخه قبلی با حفظ اتصال و اطلاعات امکان‌پذیر است.",
        "INSTALL_INITIAL_ROLLBACK_AVAILABLE" => "نصب اولیه پیش از ثبت نهایی قطع شده است. می‌توانید اجزای همان تراکنش را به وضعیت پیش از نصب بازگردانید. اطلاعات و پوشه داده دست‌نخورده می‌مانند.",
        "INSTALL_INTERRUPTED_TRANSACTION" => "تراکنش قبلی کامل یا بازگردانده‌شده احراز نشد. نصب یا حذف مجدد مجاز نیست؛ شواهد تراکنش و داده‌ها محفوظ‌اند.",
        "INSTALL_COMMIT_RECONCILABLE" => "نصب اجزا کامل و احراز شده اما تأیید نهایی Host ثبت نشده است. می‌توانید تأیید همان تراکنش را تکمیل کنید؛ فایل یا سرویس تغییر نمی‌کند.",
        "INSTALL_COMMIT_UNVERIFIED" => "نتیجه قطعی تراکنش قبل احراز نشد. نصب یا حذف مجدد را اجرا نکنید؛ گزارش همان تراکنش محفوظ است.",
        "INSTALL_STATE_RECOVERABLE" => "نشانگر نصب مفقود شده ولی تراکنش کامل و شواهد هویت فعلی احراز شدند. برای نصب متصل، اعتبار اتصال نیز پیش از بازگردانی بررسی می‌شود؛ هیچ سرویس یا داده‌ای جایگزین نمی‌شود.",
        "INSTALL_STATE_MISSING_WITH_EVIDENCE" => "نصب قبلی شناسایی شد اما اطلاعات قطعی اتصال مفقود است. نصب تازه یا اتصال مجدد خودکار مجاز نیست؛ گزارش تشخیص را نگه دارید تا هویت از نسخه پشتیبان معتبر بررسی شود. نیازی به حذف سرویس یا داده نیست.",
        "INSTALL_STATE_UNVERIFIED" or "WINDOWS_PAIRING_STATE_UNVERIFIED" => "اطلاعات نصب یا اتصال قبلی خوانا یا معتبر نیست؛ قبل از تغییر باید هویت آن از شواهد معتبر بازیابی شود. اطلاعات را حذف نکنید.",
        "INSTALL_COPY_MANIFEST_INVALID" => "مسیر یکی از فایل‌های بسته یا مانیفست کپی قابل تأیید نیست؛ پیش از هر جایگزینی متوقف شد. بسته معتبر و مسیر نصب را بررسی کنید.",
        "INSTALL_SELECTED_DATA_UNVERIFIED" => "پوشه انتخاب‌شده نشانگر معتبر نصب قبلی ندارد؛ پوشه واقعی داده را انتخاب کنید. هیچ داده‌ای ساخته یا جایگزین نمی‌شود.",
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
        static void Need(bool b, [System.Runtime.CompilerServices.CallerLineNumber] int line = 0) { if (!b) throw new InvalidOperationException("installation_admission_selftest_failed_" + line); }
        Need(Same(ParentOfKnown(@"D:\Cafe Programs\Runtime\SoknaRuntimeService.exe", Services[0].Relative), @"D:\Cafe Programs"));
        // Parsing does not depend on any installed drive letter.
        Need(Same(ParentOfKnown(@"X:\Cafe Programs\Runtime\SoknaRuntimeService.exe", Services[0].Relative), @"X:\Cafe Programs"));
        Need(Same(RuntimeData("--config \"Y:\\Cafe Data\\runtime\\runtime-config.json\""), @"Y:\Cafe Data"));
        Need(Same(PrintDataPath(@"Z:\Cafe Print\print-worker"), @"Z:\Cafe Print\print-worker"));
        Need(RegistrationMatches("maintenance", "\"X:\\Cafe Programs\\Maintenance\\App\\SoknaMaintenanceSupervisor.exe\" --data-root \"Y:\\Cafe Data\\Maintenance\"", @"X:\Cafe Programs\Maintenance\App\SoknaMaintenanceSupervisor.exe", @"Y:\Cafe Data"));
        Need(Same(PrintDataPath(@"D:\SOKNA\Data\print-worker"), @"D:\SOKNA\Data\print-worker"));
        var defaultPrintRoot = Path.Combine(Environment.GetFolderPath(Environment.SpecialFolder.CommonApplicationData), "SOKNA", "print-worker");
        Need(Same(PrintDataPath(defaultPrintRoot), defaultPrintRoot));
        Need(Same(ParentOfKnown(@"D:\SOKNA\Data\print-worker", "print-worker"), @"D:\SOKNA\Data"));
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
