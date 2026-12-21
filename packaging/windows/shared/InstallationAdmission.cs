using Microsoft.Win32;
using System.Text.Json;
using System.Text.RegularExpressions;

namespace Sokna.WindowsServices;

// Read-only evidence resolver for the existing setup UI, elevated Host and Inno.
// A directory hint is never authority to overwrite an installation. The same
// inspection runs again in the elevated Host before any lifecycle writes.
internal static class InstallationAdmission
{
    internal sealed record Result(string InstallRoot, string DataRoot, string Code, string Detail,
        bool Existing, bool? Paired, string Version, string[] Evidence)
    {
        internal bool Allowed => Code == "OK";
        internal string Message => $"{Detail}\r\nمسیر برنامه: {InstallRoot}\r\nمسیر داده: {DataRoot}\r\nکد بررسی: {Code}\r\nشواهد مسیر:\r\n{string.Join("\r\n", Evidence)}";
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
    private static string Choose(IEnumerable<string> roots, string fallback, string code)
    {
        var distinct = roots.Select(Canonical).Distinct(StringComparer.OrdinalIgnoreCase).ToArray();
        if (distinct.Length > 1) throw new InvalidOperationException(code);
        return distinct.Length == 1 ? distinct[0] : Canonical(fallback);
    }
    private static bool Exists(string path) => WindowsOperationGate.MarkerExists(path);
    private static bool HasData(string root) => Exists(Path.Combine(root, State)) || DataWitnesses.Any(x => Exists(Path.Combine(root, x)));
    private static string Text(JsonElement root, string key) => root.TryGetProperty(key, out var item) && item.ValueKind == JsonValueKind.String ? item.GetString() ?? "" : "";

    internal static Result Inspect(string proposedRoot, bool requireSelectedRoot = true, bool validatePairingGate = true)
    {
        string install = "نامشخص", data = DefaultData;
        bool existing = false; bool? paired = null; string version = "نامشخص";
        var installs = new List<string>(); var dataRoots = new List<string>();
        string[] Evidence() => installs.Select(x => "Program: " + x).Concat(dataRoots.Select(x => "Data: " + x)).Distinct(StringComparer.OrdinalIgnoreCase).ToArray();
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
                _ = Exists(cmd.Exe); // reject inaccessible or redirected executable paths
                if (name == "SoknaRuntime") dataRoots.Add(RuntimeData(cmd.Arguments));
                else if (cmd.Arguments.Length != 0) throw new InvalidOperationException("INSTALL_SERVICE_COMMAND_UNSAFE");
            }
            // Read the same product's uninstall path in both registry views;
            // DisplayVersion is not proof of a committed lifecycle transaction.
            foreach (var view in new[] { RegistryView.Registry64, RegistryView.Registry32 })
            {
                using var hive = RegistryKey.OpenBaseKey(RegistryHive.LocalMachine, view);
                using var registration = hive.OpenSubKey(Uninstall);
                var location = Convert.ToString(registration?.GetValue("InstallLocation"));
                if (!string.IsNullOrWhiteSpace(location)) installs.Add(Canonical(location));
                foreach (var key in new[] { @"SOFTWARE\Sokna\Local\PrintWorker", @"SOFTWARE\Sokna\PrintAgent" })
                {
                    using var print = hive.OpenSubKey(key);
                    var printData = Convert.ToString(print?.GetValue("DataRoot"));
                    if (!string.IsNullOrWhiteSpace(printData)) dataRoots.Add(ParentOfKnown(printData, "print-worker"));
                }
            }
            foreach (var name in new[] { "SOKNA_PRINT_WORKER_DATA_ROOT", "SOKNA_PRINT_AGENT_DATA_ROOT" })
            {
                var value = Environment.GetEnvironmentVariable(name, EnvironmentVariableTarget.Machine);
                if (!string.IsNullOrWhiteSpace(value)) dataRoots.Add(ParentOfKnown(value, "print-worker"));
            }
            install = Choose(installs, proposed, "INSTALL_ROOT_CONFLICT");
            data = Choose(dataRoots, DefaultData, "INSTALL_DATA_ROOT_CONFLICT");
            _ = Exists(install); _ = Exists(data);
            // Separate roots must not overlap. Never admit drive roots or UNC paths.
            if (Same(install, data) || install.StartsWith(data + "\\", StringComparison.OrdinalIgnoreCase) || data.StartsWith(install + "\\", StringComparison.OrdinalIgnoreCase))
                throw new InvalidOperationException("INSTALL_ROOT_OVERLAP");
            if (!Same(data, Canonical(DefaultData)) && HasData(DefaultData))
                throw new InvalidOperationException("INSTALL_DATA_ROOT_CONFLICT");
            if (!Same(install, proposed) && Services.Any(s => Exists(Path.Combine(proposed, s.Relative))))
                throw new InvalidOperationException("INSTALL_ROOT_CONFLICT");
            existing |= Services.Any(s => Exists(Path.Combine(install, s.Relative))) || HasData(data);
            var statePath = Path.Combine(data, State);
            if (Exists(statePath))
            {
                using var doc = WindowsOperationGate.ParseUtf8Json(File.ReadAllBytes(statePath));
                var root = doc.RootElement;
                if (root.ValueKind != JsonValueKind.Object || Text(root, "format") is not ("sokna-windows-services-install-state-v1" or "sokna-windows-services-install-state-v2") ||
                    !root.TryGetProperty("paired", out var status) || status.ValueKind is not (JsonValueKind.True or JsonValueKind.False))
                    throw new InvalidOperationException("INSTALL_STATE_UNVERIFIED");
                var stateInstall = Text(root,"install_root"); var stateData = Text(root,"data_root");
                if ((stateInstall.Length != 0 && !Same(Canonical(stateInstall), install)) || (stateData.Length != 0 && !Same(Canonical(stateData), data)))
                    throw new InvalidOperationException("INSTALL_STATE_ROOT_CONFLICT");
                paired = status.GetBoolean();
                version = Text(root,"package_version"); if (version.Length == 0) version = "نامشخص";
            }
            else if (existing) throw new InvalidOperationException("INSTALL_STATE_MISSING_WITH_EVIDENCE");
            else paired = false;
            if (validatePairingGate)
            {
                WindowsOperationGate.AssertNoDisaster(data);
                WindowsOperationGate.AssertNoPairing(data);
            }
            if (requireSelectedRoot && !Same(install, proposed)) throw new InvalidOperationException("INSTALL_SELECT_DETECTED_ROOT");
            return new(install, data, "OK", existing ? "نصب موجود و مسیرهای واقعی شناسایی شدند؛ برنامه تغییر اجزا جداگانه بررسی می‌شود." : "شاهدی از نصب عملیاتی قبلی یافت نشد؛ مسیر نصب جدید آماده بررسی است.", existing, paired, version, Evidence());
        }
        catch (Exception ex)
        {
            var code = ex is InvalidOperationException && Regex.IsMatch(ex.Message, "^(INSTALL_|WINDOWS_|DISASTER_)[A-Z_]{1,70}$") ? ex.Message : ex is JsonException ? "INSTALL_STATE_UNVERIFIED" : "INSTALL_INSPECTION_FAILED";
            return new(install, data, code, Explain(code), existing, null, version, Evidence());
        }
    }
    internal static string Explain(string code) => code switch
    {
        "INSTALL_ROOT_CONFLICT" => "شواهد مسیر برنامه با یکدیگر تعارض دارند. هیچ نصب یا حذفی انجام ندهید؛ مسیرهای ثبت سرویس و نصب قبلی باید با گزارش عیب‌یابی بررسی شوند.",
        "INSTALL_DATA_ROOT_CONFLICT" or "INSTALL_STATE_ROOT_CONFLICT" => "مسیرهای داده یا هویت ثبت‌شده با هم تعارض دارند؛ داده و اتصال قبلی حفظ می‌شوند. مسیر معتبر باید پیش از تعمیر احراز شود.",
        "INSTALL_STATE_MISSING_WITH_EVIDENCE" => "نصب قبلی شناسایی شد اما اطلاعات قطعی اتصال مفقود است. نصب تازه یا اتصال مجدد خودکار مجاز نیست؛ گزارش تشخیص را نگه دارید تا هویت از نسخه پشتیبان معتبر بررسی شود. نیازی به حذف سرویس یا داده نیست.",
        "INSTALL_STATE_UNVERIFIED" or "WINDOWS_PAIRING_STATE_UNVERIFIED" => "اطلاعات نصب یا اتصال قبلی خوانا یا معتبر نیست؛ قبل از تغییر باید هویت آن از شواهد معتبر بازیابی شود. اطلاعات را حذف نکنید.",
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
        Need(Same(RuntimeData("--config \"E:\\Cafe Data\\runtime\\runtime-config.json\""), @"E:\Cafe Data"));
        Need(Same(Choose(new[]{@"D:\Cafe",@"d:\cafe\"},@"C:\Unused","test"),@"D:\Cafe"));
        Need(Same(Command("\"D:\\Cafe Programs\\Runtime\\SoknaRuntimeService.exe\" --config \"E:\\Cafe Data\\runtime\\runtime-config.json\"").Exe,@"D:\Cafe Programs\Runtime\SoknaRuntimeService.exe"));
        foreach (Action bad in new Action[] { () => Choose(new[]{@"D:\Cafe",@"E:\Cafe"},@"C:\Unused","test"), () => Canonical(@"\\server\share"), () => Command(@"C:\Cafe Programs\Runtime\SoknaRuntimeService.exe"), () => RuntimeData("--config \"E:\\other.json\"") })
        {
            bool refused = false; try { bad(); } catch (InvalidOperationException) { refused = true; } Need(refused);
        }
    }
}
