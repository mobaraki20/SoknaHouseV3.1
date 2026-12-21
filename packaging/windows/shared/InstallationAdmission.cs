using Microsoft.Win32;
using System.Diagnostics;
using System.Text.Json;
using System.Text.RegularExpressions;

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
            if (!stateExists && existing) throw new InvalidOperationException("INSTALL_STATE_MISSING_WITH_EVIDENCE");
            if (!stateExists) paired = false;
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
