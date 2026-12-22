using Microsoft.Win32;
using System.Diagnostics;
using System.IO.Compression;
using System.Net;
using System.Net.Http.Headers;
using System.Net.Sockets;
using System.Security.Cryptography;
using System.Text;
using System.Text.Json;
using System.Text.Json.Serialization;
using System.Text.RegularExpressions;

namespace Sokna.Prerequisites.Setup;

internal sealed class InfrastructurePolicy
{
    [JsonPropertyName("format")] public string Format { get; init; } = "";
    [JsonPropertyName("schema_version")] public int SchemaVersion { get; init; }
    [JsonPropertyName("automatic_download_allowed")] public bool AutomaticDownloadAllowed { get; init; }
    [JsonPropertyName("automatic_install_allowed")] public bool AutomaticInstallAllowed { get; init; }
    [JsonPropertyName("local_web_payload_allowed")] public bool LocalWebPayloadAllowed { get; init; }
    [JsonPropertyName("database_application_provisioning_allowed")] public bool DatabaseApplicationProvisioningAllowed { get; init; }
}

internal sealed class ReleaseLock
{
    [JsonPropertyName("format")] public string Format { get; init; } = "";
    [JsonPropertyName("schema_version")] public int SchemaVersion { get; init; }
    [JsonPropertyName("release_frozen")] public bool ReleaseFrozen { get; init; }
    [JsonPropertyName("artifacts")] public List<LockedArtifact> Artifacts { get; init; } = [];
}

internal sealed class AuthenticodeRequirement
{
    [JsonPropertyName("required")] public bool Required { get; init; }
    [JsonPropertyName("publisher_contains")] public string PublisherContains { get; init; } = "";
}

internal sealed class LockedArtifact
{
    [JsonPropertyName("dependency")] public string Dependency { get; init; } = "";
    [JsonPropertyName("version")] public string Version { get; init; } = "";
    [JsonPropertyName("filename")] public string FileName { get; init; } = "";
    [JsonPropertyName("source_url")] public string SourceUrl { get; init; } = "";
    [JsonPropertyName("fallback_urls")] public List<string> FallbackUrls { get; init; } = [];
    [JsonPropertyName("sha256")] public string Sha256 { get; init; } = "";
    [JsonPropertyName("size")] public long Size { get; init; }
    [JsonPropertyName("authenticode")] public AuthenticodeRequirement Authenticode { get; init; } = new();
}


internal static class PrerequisiteUpgradeVersionPolicy
{
    internal static int Compare(string current,string target)
    {
        if(!Version.TryParse(current,out var c)||!Version.TryParse(target,out var t))throw new InvalidOperationException("PREREQUISITE_VERSION_UNPARSEABLE");
        return c.CompareTo(t);
    }
    internal static string CoreVersion(string value)
    {
        var match=Regex.Match(value??"",@"^\d+\.\d+\.\d+");
        if(!match.Success)throw new InvalidOperationException("PREREQUISITE_LOCK_VERSION_UNPARSEABLE");
        return match.Value;
    }
    internal static void RequireExactTarget(string dependency,string current,string target)
    {
        var cmp=Compare(current,target);
        if(cmp>0)throw new InvalidOperationException($"PREREQUISITE_LOCK_WOULD_DOWNGRADE:{dependency}:{current}:{target}");
        if(cmp<0)throw new InvalidOperationException($"PREREQUISITE_TRANSACTION_REQUIRED:{dependency}:{current}:{target}");
    }
    internal static int SelfTest()
    {
        if(Compare("11.4.14","11.4.12")<=0)return 81;
        if(Compare("8.5.13","8.2.34")<=0)return 82;
        if(Compare("2.4.72","2.4.71")<=0)return 83;
        if(CoreVersion("2.4.71-261112-vs18-x64")!="2.4.71")return 87;
        try{RequireExactTarget("mariadb","11.4.14","11.4.12");return 84;}catch(InvalidOperationException e)when(e.Message.StartsWith("PREREQUISITE_LOCK_WOULD_DOWNGRADE:")){}
        try{RequireExactTarget("mariadb","11.4.10","11.4.12");return 85;}catch(InvalidOperationException e)when(e.Message.StartsWith("PREREQUISITE_TRANSACTION_REQUIRED:")){}
        if(RequireExactTargetSafe("apache","2.4.72","2.4.72")!=0)return 86;
        return 0;
    }
    private static int RequireExactTargetSafe(string d,string c,string t){RequireExactTarget(d,c,t);return 0;}
}

internal enum OperationMode { Install, Repair, Recover }

internal sealed record ProcessResult(int ExitCode, string Output, string Error);

internal static class LocalEndpointPortPolicy
{
    public static readonly int[] FallbackCandidates = [18081, 18082, 18083, 8080, 8081, 8088, 8000, 8888];

    public static int SelectPort(int selected, Func<int, bool> canBind)
    {
        if (selected is < 1024 or > 65535) return 0;
        if (canBind(selected)) return selected;
        foreach (var candidate in FallbackCandidates)
            if (candidate != selected && canBind(candidate)) return candidate;
        return 0;
    }

    public static bool CanBindLoopback(int port, out string? error)
    {
        TcpListener? listener = null;
        try
        {
            if (port is < 1024 or > 65535)
            {
                error = "Port outside Local Web allowed range.";
                return false;
            }
            listener = new TcpListener(IPAddress.Loopback, port);
            listener.Start();
            error = null;
            return true;
        }
        catch (SocketException ex)
        {
            error = $"SocketError={ex.SocketErrorCode}; NativeError={ex.ErrorCode}; {ex.Message}";
            return false;
        }
        catch (Exception ex)
        {
            error = ex.Message;
            return false;
        }
        finally
        {
            try { listener?.Stop(); } catch { }
        }
    }

    public static int SelfTest()
    {
        if (SelectPort(18080, p => p == 18080) != 18080) return 11;
        if (SelectPort(18080, p => p == 18081) != 18081) return 12;
        if (SelectPort(18080, _ => false) != 0) return 13;
        if (SelectPort(80, _ => true) != 0) return 14;

        using var occupied = new TcpListener(IPAddress.Loopback, 0);
        occupied.Start();
        var occupiedPort = ((IPEndPoint)occupied.LocalEndpoint).Port;
        if (CanBindLoopback(occupiedPort, out _)) return 15;
        occupied.Stop();

        if (!CanBindLoopback(occupiedPort, out _)) return 16;
        return 0;
    }
}

// Narrow correction of the previously specified MariaDB bind contract.
// No user/database changes, no firewall modification or service replacement.
internal static class MariaBindPolicy
{
    private static readonly UTF8Encoding Utf8 = new(false,true);
    private static readonly Regex Binding = new(@"(?im)^[ \t]*(?:loose[-_])?bind[-_]address[ \t]*=[ \t]*([^\r\n;#]*)");
    internal static byte[] Render(byte[] original)
    {
        if(original.Length==0 || original.Length>1024*1024 || original.Contains((byte)0))
            throw new InvalidOperationException("Unsupported MariaDB configuration encoding/size.");
        var text=Utf8.GetString(original).TrimStart('\uFEFF');
        if(Regex.IsMatch(text,@"(?im)^[ \t]*!include") || !Regex.IsMatch(text,@"(?im)^[ \t]*\[(?:mysqld|mariadbd|server)\][ \t]*\r?$"))
            throw new InvalidOperationException("Unsupported MariaDB configuration topology; no automatic change.");
        var matches=Binding.Matches(text);
        // Only append one final server group. Other directives and exact
        // original bytes, including BOM and line endings, remain untouched.
        if(matches.Count>0 && matches[matches.Count-1].Groups[1].Value.Trim().Trim('"','\'')=="127.0.0.1")
            return original;
        var nl=text.Contains("\r\n")?"\r\n":"\n";
        return original.Concat(Utf8.GetBytes(nl+"[mysqld]"+nl+"bind-address=127.0.0.1"+nl)).ToArray();
    }

    [System.Runtime.InteropServices.DllImport("shell32.dll",CharSet=System.Runtime.InteropServices.CharSet.Unicode,SetLastError=true)]
    private static extern IntPtr CommandLineToArgvW(string commandLine,out int argc);
    [System.Runtime.InteropServices.DllImport("kernel32.dll")]
    private static extern IntPtr LocalFree(IntPtr hMem);
    internal static string[] Argv(string line)
    {
        var ptr=CommandLineToArgvW(line,out int n);
        if(ptr==IntPtr.Zero || n<1)throw new InvalidOperationException("MariaDB service command cannot be parsed.");
        try
        {
            return Enumerable.Range(0,n).Select(i=>System.Runtime.InteropServices.Marshal.PtrToStringUni(System.Runtime.InteropServices.Marshal.ReadIntPtr(ptr,i*IntPtr.Size))??"").ToArray();
        }
        finally { LocalFree(ptr); }
    }

    internal static string VerifyRegisteredOwner(string mariaRoot,string ini)
    {
        using var key=Registry.LocalMachine.OpenSubKey(@"SYSTEM\CurrentControlSet\Services\SoknaMariaDB")
            ?? throw new InvalidOperationException("SoknaMariaDB service not found.");
        return VerifyOwnerCommand(mariaRoot,ini,key.GetValue("ImagePath") as string??"");
    }

    internal static string VerifyOwnerCommand(string mariaRoot,string ini,string command)
    {
        var image=Environment.ExpandEnvironmentVariables(command).Trim();
        if(image.Length==0)throw new InvalidOperationException("MariaDB service ImagePath missing.");
        var args=Argv(image);
        if(args.Length==0||!Path.IsPathFullyQualified(args[0]))
            throw new InvalidOperationException("MariaDB service executable must be absolute.");
        var exe=Path.GetFullPath(args[0]);
        var allowed=new[]{"mysqld.exe","mariadbd.exe"}.Select(n=>Path.GetFullPath(Path.Combine(mariaRoot,"bin",n)));
        if(!allowed.Contains(exe,StringComparer.OrdinalIgnoreCase)||!File.Exists(exe))
            throw new InvalidOperationException("MariaDB service executable is outside the selected SOKNA installation.");
        var opts=args.Skip(1).ToArray();
        var defaults=opts.Where(a=>a.StartsWith("--defaults-file=",StringComparison.OrdinalIgnoreCase)).ToArray();
        if(defaults.Length!=1 || !Path.IsPathFullyQualified(defaults[0]["--defaults-file=".Length..]) || !string.Equals(Path.GetFullPath(defaults[0]["--defaults-file=".Length..]),Path.GetFullPath(ini),StringComparison.OrdinalIgnoreCase) ||
           opts.Any(a=>!a.StartsWith("--defaults-file=",StringComparison.OrdinalIgnoreCase)&&!string.Equals(a,"SoknaMariaDB",StringComparison.OrdinalIgnoreCase)))
            throw new InvalidOperationException("MariaDB active config/command-line overrides are not the standard SOKNA contract.");
        return exe;
    }

    private static (int Code,string Output) ReadOnly(string exe,IEnumerable<string> args,string? expectedExe=null)
    {
        using var p=new Process {StartInfo=new ProcessStartInfo {FileName=exe,UseShellExecute=false,CreateNoWindow=true,RedirectStandardOutput=true,RedirectStandardError=true}};
        foreach(var a in args)p.StartInfo.ArgumentList.Add(a);
        if(expectedExe!=null)p.StartInfo.Environment["SOKNA_EXPECTED_DB_EXE"]=expectedExe;
        p.Start();
        var output=p.StandardOutput.ReadToEndAsync();var error=p.StandardError.ReadToEndAsync();
        if(!p.WaitForExit(60000)){p.Kill(true);throw new TimeoutException("MariaDB diagnostic timed out.");}
        Task.WaitAll(output,error);
        return (p.ExitCode,output.Result);
    }

    internal static void VerifyDefaults(string server,string ini)
    {
        var r=ReadOnly(server,new[]{"--defaults-file="+ini,"--print-defaults"});
        var matches=Regex.Matches(r.Output,@"(?i)(?:^|\s)--(?:loose[-_])?bind[-_]address=(?:""([^""]*)""|(\S+))");
        if(r.Code!=0 || matches.Count==0)
            throw new InvalidOperationException("MariaDB vendor defaults preflight could not verify bind-address.");
        var last=matches[matches.Count-1];
        if((last.Groups[1].Success?last.Groups[1].Value:last.Groups[2].Value)!="127.0.0.1")
            throw new InvalidOperationException("MariaDB vendor defaults are not loopback-only.");
    }

    internal static bool Isolated(string server)
    {
        // Read-only SCM, process and TCP ownership check. No firewall mutation.
        const string query="""
$ErrorActionPreference='Stop'
$s=Get-CimInstance Win32_Service -Filter "Name='SoknaMariaDB'"
if(!$s -or $s.State -ne 'Running' -or !$s.ProcessId){exit 2}
$p=Get-CimInstance Win32_Process -Filter ('ProcessId='+$s.ProcessId)
if(!$p -or $p.ExecutablePath -ine $env:SOKNA_EXPECTED_DB_EXE){exit 3}
$t=@(Get-NetTCPConnection -State Listen|Where-Object LocalPort -eq 3306)
if(!$t.Count -or @($t|Where-Object {$_.OwningProcess -ne $s.ProcessId -or $_.LocalAddress -ne '127.0.0.1'}).Count){exit 4}
Write-Output 'SOKNA_DB_LOOPBACK_OWNED'
""";
        var r=ReadOnly(Path.Combine(Environment.SystemDirectory,@"WindowsPowerShell\v1.0\powershell.exe"),new[]{"-NoProfile","-NonInteractive","-Command",query},server);
        return r.Code==0 && r.Output.Trim()=="SOKNA_DB_LOOPBACK_OWNED";
    }

    internal static int SelfTest()
    {
        var old=Utf8.GetBytes("[mysqld]\r\nport=3306\r\ndatadir=D:/SOKNA/Data/MariaDB\r\n[client]\r\nport=3306\r\n");
        var result=Render(old);
        if(!result.Take(old.Length).SequenceEqual(old)||!Utf8.GetString(result).EndsWith("bind-address=127.0.0.1\r\n"))return 31;
        if(!Render(result).SequenceEqual(result))return 32;
        var wildcard=Utf8.GetBytes("[mysqld]\nbind-address=0.0.0.0\n");
        if(!Render(wildcard).Take(wildcard.Length).SequenceEqual(wildcard))return 33;
        try{Render(Utf8.GetBytes("[mysqld]\n!includedir other\n"));return 34;}catch(InvalidOperationException){}
        var bom=new byte[]{0xef,0xbb,0xbf}.Concat(old).ToArray();
        if(!Render(bom).Take(bom.Length).SequenceEqual(bom))return 35;
        return 0;
    }
}

internal static class Program
{
    [STAThread]
    static int Main(string[] args)
    {
        if (args.Any(x => string.Equals(x, "--self-test-upgrade-version-policy", StringComparison.OrdinalIgnoreCase)))
            return PrerequisiteUpgradeVersionPolicy.SelfTest();

        if (args.Length == 1 && args[0] == "--self-test-vc-runtime-policy")return VcRuntimePolicy.SelfTest();

        if (args.Length == 1 && args[0] == "--self-test-upgrade-transaction")
            return PrerequisiteUpgradeTransaction.SelfTest();

        if (args.Length == 1 && args[0] == "--self-test-upgrade-snapshot")
            return PrerequisiteUpgradeSnapshot.SelfTest();

        if (args.Length == 2 && args[0] == "--self-test-authenticode")
            return AuthenticodePolicy.SelfTest(args[1]);

        if(args.Length==3&&args[0]=="--self-test-prerequisites-export-native-database")
            return PrerequisiteUpgradeSnapshot.ExportDatabaseForNativeQa(args[1],args[2]);

        if(args.Length==4&&args[0]=="--self-test-upgrade-maria-owner")
            return MainForm.RunMariaOwnerContractQa(args[1],args[2],args[3]);

        if(args.Length>0&&args[0]=="--self-test-prerequisites-upgrade-partial-stop")
            return MainForm.RunNativeUpgradeQa("partial-stop",args.Skip(1).ToArray());

        if(args.Length>0&&args[0]=="--self-test-prerequisites-upgrade-normal")
            return MainForm.RunNativeUpgradeQa("normal",args.Skip(1).ToArray());

        if(args.Length>0&&args[0]=="--self-test-prerequisites-upgrade-crash-before-database")
            return MainForm.RunNativeUpgradeQa("rollback-crash",args.Skip(1).ToArray());

        if(args.Length>0&&args[0]=="--self-test-prerequisites-upgrade-rollback-resume")
            return MainForm.RunNativeUpgradeQa("rollback-resume",args.Skip(1).ToArray());

        if(args.Length>0&&args[0]=="--self-test-prerequisites-upgrade-crash-before-maria")
            return MainForm.RunNativeUpgradeQa("crash-before-maria",args.Skip(1).ToArray());

        if(args.Length>0&&args[0]=="--self-test-prerequisites-upgrade-resume-crash-after-maria")
            return MainForm.RunNativeUpgradeQa("resume-crash-after-maria",args.Skip(1).ToArray());

        if(args.Length>0&&args[0]=="--self-test-prerequisites-upgrade-resume")
            return MainForm.RunNativeUpgradeQa("resume",args.Skip(1).ToArray());

        if (args.Any(x => string.Equals(x, "--self-test-endpoint-port", StringComparison.OrdinalIgnoreCase)))
            return LocalEndpointPortPolicy.SelfTest();

        if (args.Any(x => string.Equals(x, "--self-test-lan-policy", StringComparison.OrdinalIgnoreCase)))
            return LanAccess.SelfTest();

        if (args.Any(x => string.Equals(x, "--self-test-mariadb-bind", StringComparison.OrdinalIgnoreCase)))
            return MariaBindPolicy.SelfTest();

        if (args.Length==1 && args[0]=="--self-test-inspection")return PrerequisiteInspection.SelfTest();
        if (args.Length==1 && args[0]=="--self-test-mutation-lease")return PrerequisiteMutationScope.SelfTest();
        if (args.Length==3 && args[0]=="--self-test-managed-apache-native")return ApacheLanFiles.NativeSyntaxTest(args[1],args[2]);
        if (args.Length==5 && args[0]=="--self-test-apache-scm" && int.TryParse(args[3],out int testPort))return ApacheScm.NativeTest(args[1],args[2],testPort,args[4]);
        ApplicationConfiguration.Initialize();
        if(args.Length==2&&args[0]=="--layout-self-test")return PrerequisiteVisualQa.Run(args[1]);
        if(args.Length==3&&args[0]=="--self-test-retained-web-native")return MainForm.NativeRetainedRepairQa(args[1],args[2]);
        if(args.Length==3&&args[0]=="--self-test-retained-recovery-native")return MainForm.NativeRetainedRecoveryQa(args[1],args[2]);
        // One helper per machine; no concurrent writers to the shared cache.
        var cache = Path.Combine(Environment.GetFolderPath(Environment.SpecialFolder.CommonApplicationData), "SOKNA", "PrerequisiteCache");
        Directory.CreateDirectory(cache);
        FileStream helperLock;
        try { helperLock = new FileStream(Path.Combine(cache, ".helper.lock"), FileMode.OpenOrCreate, FileAccess.ReadWrite, FileShare.None); }
        catch (IOException)
        {
            MessageBox.Show("برنامه دیگری در حال مدیریت پیش‌نیازهاست. همان برنامه را ادامه دهید.", "SOKNA Prerequisites");
            return 2;
        }
        using (helperLock) Application.Run(new MainForm());
        return 0;
    }
}

internal sealed partial class MainForm : Form
{
    private readonly InfrastructurePolicy _policy;
    private readonly ReleaseLock _lock;
    private readonly HttpClient _http = new(new SocketsHttpHandler { AutomaticDecompression = DecompressionMethods.None })
    {
        Timeout = TimeSpan.FromMinutes(30)
    };
    private CancellationTokenSource? _operationCts;
    private readonly Button _downloadAll = new() { Text = "دریافت همه فایل‌ها", AutoSize = true };
    private readonly List<Button> _downloadButtons = [];
    private readonly Dictionary<string, FileStream> _stagedArtifacts = new(StringComparer.OrdinalIgnoreCase);
    private bool _downloadOnly;
    private bool _closeAfterDownload;
    private static readonly string[] DownloadDependencies = ["php", "apache", "mariadb", "vc_runtime"];
    private sealed record ResumeIdentity(string Source, string Sha256, long Size, string ETag, string EffectiveUriSha256);
    private static string UriFingerprint(Uri uri) => Convert.ToHexString(SHA256.HashData(Encoding.UTF8.GetBytes(uri.AbsoluteUri)));
    private static void ResetPartial(string partial)
    {
        // If either deletion fails, do not append or promote any bytes.
        File.Delete(partial);
        File.Delete(partial + ".resume.json");
    }

    private readonly TextBox _root = new();
    private readonly NumericUpDown _apachePort = new() { Minimum = 1024, Maximum = 65535, Value = 18080, Width = 110, TextAlign = HorizontalAlignment.Left };
    private readonly RadioButton _install = new() { Text = "نصب جدید", Checked = true, AutoSize = true };
    private readonly RadioButton _repair = new() { Text = "تعمیر نصب موجود", AutoSize = true };
    private readonly RadioButton _recover = new() { Text = "بازیابی بعد از نصب مجدد ویندوز", AutoSize = true };
    private readonly TextBox _password = new() { UseSystemPasswordChar = true };
    private readonly TextBox _password2 = new() { UseSystemPasswordChar = true };
    private readonly CheckBox _showPassword = new() { Text = "نمایش رمز", AutoSize = true };
    private readonly Label _paths = new() { AutoSize = true, Dock = DockStyle.Fill, TextAlign = ContentAlignment.TopRight, RightToLeft = RightToLeft.Yes };
    private readonly Label _modeHelp = new() { AutoSize = true, Dock = DockStyle.Fill, TextAlign = ContentAlignment.TopRight, RightToLeft = RightToLeft.Yes, Padding = new Padding(0, 6, 0, 8) };
    private readonly RichTextBox _status = new() { ReadOnly = true, Dock = DockStyle.Fill, BackColor = SystemColors.Window, BorderStyle = BorderStyle.FixedSingle, RightToLeft = RightToLeft.Yes, DetectUrls = false };
    private readonly ProgressBar _progress = new() { Dock = DockStyle.Fill, Minimum = 0, Maximum = 100 };
    private readonly Label _progressText = new() { AutoSize = true, Dock = DockStyle.Fill, TextAlign = ContentAlignment.MiddleRight };
    private readonly Button _run = new() { Text = "شروع", AutoSize = true, Padding = new Padding(14, 7, 14, 7) };
    private readonly Button _analyze = new() { Text = "بررسی وضعیت", AutoSize = true, Padding = new Padding(14, 7, 14, 7) };
    private readonly Button _browse = new() { Text = "انتخاب مسیر", AutoSize = true };
    private readonly Button _lan = new() { Text = "مدیریت دسترسی شبکه داخلی", AutoSize = true };
    private readonly Button _logs = new() { Text = "باز کردن لاگ‌ها", AutoSize = true };
    private readonly Button _support = new() { Text = "ساخت بسته پشتیبانی", AutoSize = true };
    private readonly Button _cancel = new() { Text = "لغو عملیات", AutoSize = true, Enabled = false };
    private readonly Button _offlineFolder = new() { Text = "انتخاب پوشه آفلاین", AutoSize = true };
    private readonly Dictionary<string, Label> _artifactStatusLabels = new(StringComparer.OrdinalIgnoreCase);
    private readonly Dictionary<string, ProgressBar> _artifactProgressBars = new(StringComparer.OrdinalIgnoreCase);
    private readonly Dictionary<string, Button> _artifactSelectButtons = new(StringComparer.OrdinalIgnoreCase);
    private string? _currentLog;
    private string? _qaLastError;
    private readonly string _sessionLog = Path.Combine(Environment.GetFolderPath(Environment.SpecialFolder.CommonApplicationData), "SOKNA", "Prerequisites", "Logs", $"ui-{DateTime.Now:yyyyMMdd-HHmmss}.log");

    public MainForm(bool visualTest=false)
    {
        _visualTest=visualTest;
        Text = "آماده‌سازی زیرساخت SOKNA";
        ClientSize = new Size(1100, 660);
        MinimumSize = new Size(940, 580);
        BackColor=SetupPalette.Canvas; ForeColor=SetupPalette.Text;
        StartPosition = FormStartPosition.CenterScreen;
        AutoScaleMode = AutoScaleMode.Dpi;
        RightToLeft = RightToLeft.Yes;
        RightToLeftLayout = false;
        Font = PickFont();
        Icon = TryLoadIcon();

        _http.DefaultRequestHeaders.UserAgent.Add(new ProductInfoHeaderValue("SOKNA-Prerequisites", Application.ProductVersion));
        _policy = LoadJson<InfrastructurePolicy>("infrastructure-prerequisites.json", "سیاست زیرساخت");
        _lock = LoadJson<ReleaseLock>("release-lock.json", "فهرست نسخه‌های قفل‌شده");
        ValidateContracts();
        if (!visualTest) RememberInstallerSource();

        _root.Text = visualTest?@"D:\SOKNA":DefaultRoot();
        _root.TextChanged += (_, _) => { if(!_visualTest&&!_refreshing){_observed=null;_run.Enabled=false;_installReason.Text="مسیر تغییر کرد؛ بررسی وضعیت را اجرا کنید.";} };
        _root.Leave += (_, _) => { if(!_busy)RefreshInspection(true); };
        _apachePort.ValueChanged += (_, _) => RefreshPathSummary();
        _browse.Click += (_, _) => BrowseRoot();
        _lan.Click += (_, _) => OpenLanDialog();
        _analyze.Click += async (_, _) => await AnalyzeAsync();
        _run.Click += async (_, _) => await RunAsync();
        _logs.Click += (_, _) => OpenLogs();
        _support.Click += async (_, _) => await CreateSupportBundleAsync();
        _cancel.Click += (_, _) => {if(_operationCts is null)return;_cancel.Enabled=false;_progressText.Text="درخواست توقف ثبت شد؛ در نقطه امن متوقف می‌شود.";_operationCts.Cancel();};
        _offlineFolder.Click += async (_, _) => await SelectOfflineFolderAsync();
        _downloadAll.Click += async (_, _) => await DownloadOnlyAsync(DownloadDependencies);
        _showPassword.CheckedChanged += (_, _) => _password.UseSystemPasswordChar = _password2.UseSystemPasswordChar = !_showPassword.Checked;
        _install.CheckedChanged += (_, _) => RefreshModeHelp();
        _repair.CheckedChanged += (_, _) => RefreshModeHelp();
        _recover.CheckedChanged += (_, _) => RefreshModeHelp();

        Controls.Add(BuildUi());
        if(!visualTest){
            Load += (_, _) => FitToWorkingArea();
            Shown += async (_,_) => await AnalyzeAsync();
            EnsureSessionLog();
            Log($"Prerequisites UI started. Version={Application.ProductVersion}");
            RefreshInspection(true);
        }
        RefreshPathSummary();
        RefreshModeHelp();
        RefreshArtifactSourceStatus();
    }

    private static Font PickFont()
    {
        try { return SetupPalette.Font(9.5f); } catch { }
        foreach (var name in new[] { "Tahoma", "Segoe UI" })
        {
            try
            {
                using var f = new Font(name, 10.0f, FontStyle.Regular, GraphicsUnit.Point);
                if (string.Equals(f.Name, name, StringComparison.OrdinalIgnoreCase))
                    return new Font(name, 10.0f, FontStyle.Regular, GraphicsUnit.Point);
            }
            catch { }
        }
        return SystemFonts.MessageBoxFont is Font systemFont ? (Font)systemFont.Clone() : new Font(FontFamily.GenericSansSerif, 10.0f);
    }

    private Icon? TryLoadIcon()
    {
        try
        {
            var p = Path.Combine(AppContext.BaseDirectory, "Sokna.ico");
            return File.Exists(p) ? new Icon(p) : null;
        }
        catch { return null; }
    }

    private Control BuildUi() => BuildDashboard();

    private readonly Dictionary<string,Label> _artifactMetrics=new(StringComparer.OrdinalIgnoreCase);
    private readonly Dictionary<string,Button> _artifactDownloadActions=new(StringComparer.OrdinalIgnoreCase);
    private readonly Dictionary<string,long> _artifactBytes=new(StringComparer.OrdinalIgnoreCase);
    private readonly HashSet<string> _verifiedArtifactFiles=new(StringComparer.OrdinalIgnoreCase);
    private readonly Label _artifactSummary=Caption("وضعیت فایل‌ها هنوز بررسی نشده است",true);
    private readonly Label _artifactByteSummary=Caption("",false,true);
    private readonly ProgressBar _artifactTotal=new(){Dock=DockStyle.Fill,Minimum=0,Maximum=100,Margin=new Padding(8,3,8,3)};

    private Control BuildArtifactSourcesBox()
    {
        var outer=Table(1,4);outer.BackColor=SetupPalette.Canvas;
        outer.RowStyles.Add(new RowStyle(SizeType.Absolute,UiPx(33)));outer.RowStyles.Add(new RowStyle(SizeType.Absolute,UiPx(12)));
        outer.RowStyles.Add(new RowStyle(SizeType.Absolute,UiPx(46)));outer.RowStyles.Add(new RowStyle(SizeType.Percent,100));
        var summary=Table(2,1);summary.ColumnStyles.Add(new ColumnStyle(SizeType.Percent,45));summary.ColumnStyles.Add(new ColumnStyle(SizeType.Percent,55));
        _artifactSummary.Font=SetupPalette.Font(12f,FontStyle.Bold);_artifactSummary.AutoEllipsis=false;
        _artifactByteSummary.Font=SetupPalette.Font(10f);summary.Controls.Add(_artifactByteSummary,0,0);summary.Controls.Add(_artifactSummary,1,0);outer.Controls.Add(summary,0,0);
        outer.Controls.Add(_artifactTotal,0,1);
        var toolbar=Table(3,1);toolbar.RowStyles.Add(new RowStyle(SizeType.Absolute,UiPx(46)));
        toolbar.ColumnStyles.Add(new ColumnStyle(SizeType.Absolute,UiPx(180)));toolbar.ColumnStyles.Add(new ColumnStyle(SizeType.Absolute,UiPx(180)));toolbar.ColumnStyles.Add(new ColumnStyle(SizeType.Percent,100));
        foreach(var button in new[]{_downloadAll,_offlineFolder}){button.Dock=DockStyle.Fill;button.Margin=new Padding(3,3,3,3);}
        toolbar.Controls.Add(_offlineFolder,0,0);toolbar.Controls.Add(_downloadAll,1,0);
        var help=Caption("توقف دانلود، فایل ناقص را حفظ می‌کند.");help.AutoEllipsis=false;
        toolbar.Controls.Add(help,2,0);outer.Controls.Add(toolbar,0,2);
        var scroll=new Panel{Dock=DockStyle.Fill,AutoScroll=true,BackColor=SetupPalette.Surface,Margin=new Padding(0,4,0,0)};
        var list=new TableLayoutPanel{Dock=DockStyle.Top,AutoSize=true,ColumnCount=3,RowCount=5,RightToLeft=RightToLeft.No,BackColor=SetupPalette.Surface,Padding=new Padding(5)};
        list.ColumnStyles.Add(new ColumnStyle(SizeType.Absolute,UiPx(LargeDpi?168:212)));list.ColumnStyles.Add(new ColumnStyle(SizeType.Percent,64));list.ColumnStyles.Add(new ColumnStyle(SizeType.Percent,36));
        list.RowStyles.Add(new RowStyle(SizeType.Absolute,UiPx(32)));
        for(int i=0;i<4;i++)list.RowStyles.Add(new RowStyle(SizeType.Absolute,UiPx(LargeDpi?88:62)));
        string[] columns=["عملیات فایل","وضعیت دریافت و اعتبارسنجی","جزء / نسخه و حجم"];
        for(int i=0;i<3;i++){var h=Caption(columns[i],true);h.BackColor=SetupPalette.BrandSoft;list.Controls.Add(h,i,0);}
        int row=1;
        foreach(var dependency in DownloadDependencies)
        {
            var artifact=Artifact(dependency);
            var select=new Button{Text="انتخاب فایل",AutoSize=true};var download=new Button{Text="دریافت",AutoSize=true};
            _artifactSelectButtons[dependency]=select;_artifactDownloadActions[dependency]=download;_downloadButtons.Add(download);
            select.Click+=async(_,_)=>await ImportOnlyAsync(dependency);download.Click+=async(_,_)=>await DownloadOnlyAsync([dependency]);
            if(LargeDpi)
            {
                var buttons=Table(1,2);buttons.ColumnStyles.Add(new ColumnStyle(SizeType.Percent,100));buttons.RowStyles.Add(new RowStyle(SizeType.Percent,50));buttons.RowStyles.Add(new RowStyle(SizeType.Percent,50));
                download.Dock=select.Dock=DockStyle.Fill;download.Margin=select.Margin=new Padding(3);
                buttons.Controls.Add(download,0,0);buttons.Controls.Add(select,0,1);list.Controls.Add(buttons,0,row);
            }
            else
            {
                var buttons=Flow(download,select);buttons.WrapContents=false;buttons.Padding=new Padding(0,7,0,0);
                list.Controls.Add(buttons,0,row);
            }
            var state=Table(1,3);state.Margin=new Padding(6,2,6,2);state.BackColor=row%2==0?SetupPalette.Canvas:SetupPalette.Surface;
            state.RowStyles.Add(new RowStyle(SizeType.Absolute,UiPx(23)));state.RowStyles.Add(new RowStyle(SizeType.Absolute,UiPx(11)));state.RowStyles.Add(new RowStyle(SizeType.Percent,100));
            var status=Caption("در انتظار بررسی");status.AutoEllipsis=false;status.Margin=new Padding(3,0,3,0);
            var bar=new ProgressBar{Minimum=0,Maximum=100,Dock=DockStyle.Fill,Margin=new Padding(3,1,3,1)};
            var metrics=Caption("",false,true);metrics.Margin=new Padding(3,0,3,0);
            _artifactProgressBars[dependency]=bar;_artifactStatusLabels[dependency]=status;_artifactMetrics[dependency]=metrics;
            state.Controls.Add(status,0,0);state.Controls.Add(bar,0,1);state.Controls.Add(metrics,0,2);list.Controls.Add(state,1,row);
            var label=Table(1,2);label.Margin=new Padding(6,4,6,4);label.BackColor=state.BackColor;
            label.RowStyles.Add(new RowStyle(SizeType.Percent,54));label.RowStyles.Add(new RowStyle(SizeType.Percent,46));
            var name=Caption(dependency=="vc_runtime"?"Visual C++ Runtime x64":DependencyDisplayName(dependency),true,true);name.TextAlign=ContentAlignment.MiddleRight;
            var detail=Caption($"{CompactVersion(artifact.Version)}  •  {FormatBytes(artifact.Size)}",false,true);detail.TextAlign=ContentAlignment.MiddleRight;_detailsTip.SetToolTip(detail,artifact.Version+" | "+artifact.FileName);
            label.Controls.Add(name,0,0);label.Controls.Add(detail,0,1);list.Controls.Add(label,2,row);row++;
        }
        scroll.Controls.Add(list);outer.Controls.Add(scroll,0,3);return outer;
    }

    private long ReadArtifactBytes(LockedArtifact artifact)
    {
        try{
            var final=Path.Combine(PrerequisiteCacheRoot(),artifact.FileName);var partial=final+".partial";
            return File.Exists(final)?Math.Min(artifact.Size,new FileInfo(final).Length):
                File.Exists(partial)?Math.Min(artifact.Size,new FileInfo(partial).Length):0;
        }catch(IOException){return 0;}catch(UnauthorizedAccessException){return 0;}
    }
    private void RefreshArtifactSummary()
    {
        long total=DownloadDependencies.Sum(dep=>Artifact(dep).Size);
        long received=DownloadDependencies.Sum(dep=>Math.Clamp(_artifactBytes.GetValueOrDefault(dep),0,Artifact(dep).Size));
        int percent=total<=0?0:(int)Math.Clamp(received*100L/total,0,100);
        _artifactSummary.Text=$"{_verifiedArtifactFiles.Count} از {DownloadDependencies.Length} فایل تأیید شده";
        _artifactByteSummary.Text=$"{FormatBytes(received)} / {FormatBytes(total)}   •   {percent}%";
        _artifactTotal.Value=percent;
        if(_downloadOnly){_progress.Value=percent;_progressText.Text=received==total&&_verifiedArtifactFiles.Count<DownloadDependencies.Length?"دریافت کامل؛ بررسی اعتبار فایل‌ها ادامه دارد":$"دریافت فایل‌ها: {_verifiedArtifactFiles.Count} از ۴ فایل تأیید شده؛ باقی‌مانده {Technical(FormatBytes(total-received))}";}
    }
    private void MarkArtifactReady(string dependency,string source)
    {
        if(InvokeRequired){BeginInvoke(new Action(()=>MarkArtifactReady(dependency,source)));return;}
        _verifiedArtifactFiles.Add(dependency);
        _artifactBytes[dependency]=Artifact(dependency).Size;
        UpdateArtifactProgress(dependency,100,"فایل تأیید شد — "+source);
    }

    private static string DependencyDisplayName(string dependency) => dependency switch
    {
        "php" => "PHP",
        "apache" => "Apache",
        "mariadb" => "MariaDB",
        "vc_runtime" => "Visual C++ Runtime x64 (نصب خودکار در صورت نیاز)",
        _ => dependency
    };

    private static string FormatBytes(long bytes)
    {
        if (bytes >= 1024L * 1024L * 1024L) return $"{bytes / 1024d / 1024d / 1024d:0.00} GB";
        if (bytes >= 1024L * 1024L) return $"{bytes / 1024d / 1024d:0.0} MB";
        if (bytes >= 1024L) return $"{bytes / 1024d:0.0} KB";
        return $"{bytes} B";
    }

    private static string FormatSpeed(double bytesPerSecond)
    {
        if (bytesPerSecond <= 0) return "—";
        return FormatBytes((long)bytesPerSecond) + "/s";
    }

    private static string FormatEta(double seconds)
    {
        if (double.IsNaN(seconds) || double.IsInfinity(seconds) || seconds < 0) return "—";
        var t = TimeSpan.FromSeconds(seconds);
        if (t.TotalHours >= 1) return $"{(int)t.TotalHours}:{t.Minutes:00}:{t.Seconds:00}";
        return $"{t.Minutes:00}:{t.Seconds:00}";
    }

    private static string PrerequisiteCacheRoot() =>
        Path.Combine(Environment.GetFolderPath(Environment.SpecialFolder.CommonApplicationData), "SOKNA", "PrerequisiteCache");

    // This path acquires files only; it deliberately does not call ValidateInputs,
    // PreparePersistentLayout, service control, MSI, or a Web/DB mutation.
    private async Task DownloadOnlyAsync(IEnumerable<string> dependencies)
    {
        if (_busy) return;
        _downloadOnly = true;
        _operationCts = new CancellationTokenSource();
        SetBusy(true, "دریافت مستقل فایل‌ها...");
        try
        {
            var failures = new List<string>();
            foreach (var dependency in dependencies)
            {
                _operationCts.Token.ThrowIfCancellationRequested();
                try { await DownloadVerifiedAsync(Artifact(dependency), _operationCts.Token); }
                catch (Exception ex) when (ex is not OperationCanceledException)
                { failures.Add(DependencyDisplayName(dependency) + ": " + ex.Message); }
            }
            if (failures.Count == 0)
                ShowNotice("دریافت کامل", "فایل‌ها با اندازه و SHA-256 معتبر در Cache قرار گرفتند. هیچ سرویس یا فایلی از سامانه تغییر نکرد.", false);
            else ShowNotice("دریافت ناقص", string.Join(Environment.NewLine, failures), true);
        }
        catch (OperationCanceledException) when (_operationCts.IsCancellationRequested)
        {
            AppendStatus("\nدانلود متوقف شد. برای ادامه دوباره دریافت را انتخاب کنید.\n");
        }
        catch (Exception ex) { ShowError(ex); }
        finally
        {
            _operationCts.Dispose();
            _operationCts = null;
            _downloadOnly = false;
            SetBusy(false, "آماده");
            if (_closeAfterDownload) { _closeAfterDownload = false; Close(); }
        }
    }

    private async Task ImportOnlyAsync(string dependency)
    {
        if (_busy) return;
        SetBusy(true, "بررسی فایل...");
        try { await SelectManualArtifactAsync(dependency, false); }
        catch (Exception ex) { ShowError(ex); }
        finally { SetBusy(false, "آماده"); }
    }

    private static string? LocalSourceDirectory(string? path)
    {
        try
        {
            if (string.IsNullOrWhiteSpace(path) || !Path.IsPathFullyQualified(path)) return null;
            var full = Path.GetFullPath(path);
            var drive = Path.GetPathRoot(full);
            if (drive is null || drive.Length != 3 || !char.IsAsciiLetter(drive[0]) || drive[1] != ':' ||
                new DriveInfo(drive).DriveType is not (DriveType.Fixed or DriveType.Removable) ||
                !Directory.Exists(full) || PrerequisiteInspection.IsReparsePath(full)) return null;
            return full;
        }
        catch (Exception ex) when (ex is IOException or UnauthorizedAccessException or ArgumentException or NotSupportedException) { return null; }
    }

    private static string SourceHintPath(string kind) => Path.Combine(
        Environment.GetFolderPath(Environment.SpecialFolder.LocalApplicationData), "SOKNA", "Prerequisites", kind + "-source.txt");

    private static void RememberSourceDirectory(string kind, string? path)
    {
        // This is a local discovery hint, never a trusted install input.
        if (LocalSourceDirectory(path) is not { } full) return;
        try
        {
            var file = SourceHintPath(kind);
            var directory = Path.GetDirectoryName(file)!;
            Directory.CreateDirectory(directory);
            if (PrerequisiteInspection.IsReparsePath(directory) || PrerequisiteInspection.IsReparsePath(file)) return;
            var temp = file + "." + Guid.NewGuid().ToString("N");
            try { File.WriteAllText(temp, full, new UTF8Encoding(false)); File.Move(temp, file, true); }
            finally { File.Delete(temp); }
        }
        catch (Exception ex) when (ex is IOException or UnauthorizedAccessException) { }
    }

    private static string? ReadSourceDirectory(string kind)
    {
        try
        {
            var file = SourceHintPath(kind);
            if (!File.Exists(file) || new FileInfo(file).Length > 32768 || PrerequisiteInspection.IsReparsePath(file)) return null;
            return LocalSourceDirectory(File.ReadAllText(file));
        }
        catch (Exception ex) when (ex is IOException or UnauthorizedAccessException) { return null; }
    }

    private static IEnumerable<string> InstallerSourceArguments()
    {
        var args = Environment.GetCommandLineArgs();
        for (var i = 1; i + 1 < args.Length; i++)
            if (args[i] == "--source-directory" && LocalSourceDirectory(args[i + 1]) is { } source) yield return source;
    }

    private static void RememberInstallerSource()
    {
        foreach (var source in InstallerSourceArguments()) RememberSourceDirectory("installer", source);
    }

    private static IEnumerable<string> AutomaticArtifactCandidates(LockedArtifact artifact)
    {
        var roots = new List<string> { AppContext.BaseDirectory };
        roots.AddRange(InstallerSourceArguments());
        foreach (var kind in new[] { "installer", "offline", "manual" })
            if (ReadSourceDirectory(kind) is { } source) roots.Add(source);
        foreach (var root in roots.Select(LocalSourceDirectory).OfType<string>().Distinct(StringComparer.OrdinalIgnoreCase))
            foreach (var sub in new[] { "", "Offline Kit", "OfflineKit", "Offline-Kit", "dependencies" })
            {
                var candidate = Path.Combine(root, sub, artifact.FileName);
                if (!PrerequisiteInspection.IsReparsePath(candidate)) yield return candidate;
            }
    }

    private void RefreshArtifactSourceStatus()
    {
        foreach (var dependency in DownloadDependencies)
        {
            var artifact = Artifact(dependency);
            var cached = Path.Combine(PrerequisiteCacheRoot(), artifact.FileName);
            _artifactBytes[dependency]=ReadArtifactBytes(artifact);
            if (File.Exists(cached) && new FileInfo(cached).Length == artifact.Size)
                UpdateArtifactProgress(dependency, 0, "ذخیره شده؛ اعتبارسنجی نشده");
            else if(_artifactBytes[dependency]>0)
                UpdateArtifactProgress(dependency,0,"دانلود ناقص؛ امکان ادامه دریافت");
            else UpdateArtifactProgress(dependency, 0, "دریافت نشده؛ دریافت آنلاین یا انتخاب فایل");
        }
    }

    private void UpdateArtifactProgress(string dependency, int percent, string status)
    {
        if (InvokeRequired)
        {
            BeginInvoke(new Action(() => UpdateArtifactProgress(dependency, percent, status)));
            return;
        }

        var artifact=Artifact(dependency);
        if(percent==0){_artifactBytes[dependency]=ReadArtifactBytes(artifact);_verifiedArtifactFiles.Remove(dependency);}
        long bytes=Math.Clamp(_artifactBytes.GetValueOrDefault(dependency),0,artifact.Size);
        int actual=artifact.Size<=0?0:(int)(bytes*100L/artifact.Size);
        if (_artifactProgressBars.TryGetValue(dependency, out var progress))progress.Value=actual;
        if (_artifactStatusLabels.TryGetValue(dependency, out var label)){
            label.Text=status;label.ForeColor=_verifiedArtifactFiles.Contains(dependency)?SetupPalette.Good:SetupPalette.Text;
            _detailsTip.SetToolTip(label,status);
        }
        if(_artifactMetrics.TryGetValue(dependency,out var metrics))metrics.Text=$"{FormatBytes(bytes)} / {FormatBytes(artifact.Size)}   •   {actual}%";
        if(_artifactDownloadActions.TryGetValue(dependency,out var button))button.Text=_verifiedArtifactFiles.Contains(dependency)?"بررسی فایل":bytes>0&&bytes<artifact.Size?"ادامه دانلود":"دریافت";
        RefreshArtifactSummary();
    }

    private async Task<string?> SelectManualArtifactAsync(string dependency, bool fallbackFromDownload)
    {
        var artifact = Artifact(dependency);
        using var dialog = new OpenFileDialog
        {
            CheckFileExists = true,
            Multiselect = false,
            Title = $"انتخاب فایل {DependencyDisplayName(dependency)} — نسخه {artifact.Version}",
            FileName = artifact.FileName,
            Filter = $"فایل مورد انتظار ({artifact.FileName})|{artifact.FileName}|همه فایل‌ها (*.*)|*.*"
        };

        if (dialog.ShowDialog(this) != DialogResult.OK)
        {
            if (fallbackFromDownload)
                UpdateArtifactProgress(dependency, 0, "دانلود آنلاین ناموفق بود؛ فایل دستی انتخاب نشد.");
            return null;
        }

        var imported = await ImportVerifiedArtifactAsync(artifact, dialog.FileName);
        RememberSourceDirectory("manual", Path.GetDirectoryName(dialog.FileName));
        return imported;
    }

    private async Task<string> ImportVerifiedArtifactAsync(LockedArtifact artifact, string sourcePath)
    {
        UpdateArtifactProgress(artifact.Dependency, 5, "در حال بررسی اندازه فایل...");
        var info = new FileInfo(sourcePath);
        if (!info.Exists)
            throw new FileNotFoundException("فایل انتخاب‌شده پیدا نشد.", sourcePath);
        if (info.Length != artifact.Size)
        {
            UpdateArtifactProgress(artifact.Dependency, 0, $"حجم فایل معتبر نیست؛ انتظار: {FormatBytes(artifact.Size)}");
            throw new InvalidOperationException($"حجم فایل انتخاب‌شده برای {DependencyDisplayName(artifact.Dependency)} معتبر نیست. انتظار: {FormatBytes(artifact.Size)}؛ دریافت‌شده: {FormatBytes(info.Length)}.");
        }

        UpdateArtifactProgress(artifact.Dependency, 35, "اندازه درست است؛ در حال بررسی SHA-256...");
        var verified = await Task.Run(() => VerifyFile(sourcePath, artifact));
        if (!verified)
        {
            UpdateArtifactProgress(artifact.Dependency, 0, "SHA-256 با نسخه تأییدشده تطبیق ندارد.");
            throw new InvalidOperationException($"فایل انتخاب‌شده برای {DependencyDisplayName(artifact.Dependency)} با SHA-256 نسخه تأییدشده تطبیق ندارد. هیچ فایلی نصب یا اجرا نشد.");
        }

        var cache = PrerequisiteCacheRoot();
        Directory.CreateDirectory(cache);
        var final = Path.Combine(cache, artifact.FileName);
        var sourceFull = Path.GetFullPath(sourcePath);
        var finalFull = Path.GetFullPath(final);
        if (!string.Equals(sourceFull, finalFull, StringComparison.OrdinalIgnoreCase))
        {
            var temp = final + ".importing-" + Guid.NewGuid().ToString("N");
            try
            {
                await Task.Run(()=>File.Copy(sourceFull,temp,true));
                // Verify the exact copied bytes, not merely the earlier source.
                if (!await Task.Run(() => VerifyFile(temp, artifact)))
                    throw new InvalidOperationException("فایل هنگام کپی تغییر کرد؛ Cache جایگزین نشد.");
                File.Move(temp, final, true);
            }
            finally
            {
                try { if (File.Exists(temp)) File.Delete(temp); } catch { }
            }
        }

        var partial = final + ".partial";
        try { if (File.Exists(partial)) File.Delete(partial); } catch { }
        try { File.Delete(partial + ".resume.json"); } catch { }
        MarkArtifactReady(artifact.Dependency,"فایل محلی");
        Log($"Manual artifact accepted: {artifact.Dependency}; file={artifact.FileName}; sha256={artifact.Sha256}");
        return final;
    }

    private async Task SelectOfflineFolderAsync()
    {
        using var dialog = new FolderBrowserDialog
        {
            Description = "پوشه شامل چهار فایل رسمی PHP، Apache، MariaDB و Visual C++ را انتخاب کنید.",
            ShowNewFolderButton = false
        };
        if (dialog.ShowDialog(this) != DialogResult.OK) return;

        SetBusy(true, "در حال بررسی پوشه آفلاین...");
        try
        {
            var accepted = new List<string>();
            var missing = new List<string>();
            var invalid = new List<string>();

            foreach (var dependency in DownloadDependencies)
            {
                var artifact = Artifact(dependency);
                UpdateArtifactProgress(dependency, 2, "در حال جست‌وجوی فایل در Offline Kit...");
                var candidates = Directory.EnumerateFiles(dialog.SelectedPath, artifact.FileName,
                    new EnumerationOptions { RecurseSubdirectories = true, IgnoreInaccessible = true,
                        AttributesToSkip = FileAttributes.ReparsePoint, MaxRecursionDepth = 8 }).ToArray();
                var candidate = await Task.Run(() => candidates.FirstOrDefault(path => VerifyFile(path, artifact)));
                if (candidate is null && candidates.Length > 0)
                {
                    invalid.Add(artifact.FileName + ": هیچ نسخه معتبر یافت نشد.");
                    UpdateArtifactProgress(dependency, 0, "فایل پیدا شد ولی معتبر نیست.");
                    continue;
                }
                if (candidate is null)
                {
                    missing.Add(artifact.FileName);
                    UpdateArtifactProgress(dependency, 0, "فایل در پوشه انتخاب‌شده پیدا نشد.");
                    continue;
                }

                try
                {
                    await ImportVerifiedArtifactAsync(artifact, candidate);
                    accepted.Add(artifact.FileName);
                }
                catch (Exception ex)
                {
                    invalid.Add($"{artifact.FileName}: {ex.Message}");
                }
            }

            var summary = new StringBuilder();
            if (accepted.Count > 0) RememberSourceDirectory("offline", dialog.SelectedPath);
            summary.AppendLine($"فایل‌های تأییدشده: {accepted.Count} از {DownloadDependencies.Length}");
            if (accepted.Count > 0) summary.AppendLine("\nتأیید شد:\n" + string.Join("\n", accepted));
            if (missing.Count > 0) summary.AppendLine("\nپیدا نشد:\n" + string.Join("\n", missing));
            if (invalid.Count > 0) summary.AppendLine("\nنامعتبر:\n" + string.Join("\n", invalid));
            ShowNotice("بررسی Offline Kit", summary.ToString(), invalid.Count > 0);
        }
        catch (Exception ex) { ShowError(ex); }
        finally { SetBusy(false, "آماده"); }
    }

    private void RefreshModeHelp()
    {
        _modeHelp.Text=!_install.Checked&&!_repair.Checked&&!_recover.Checked?"هیچ عملیات تغییردهنده‌ای انتخاب یا مجاز نشده است؛ ابتدا وضعیت را بررسی کنید.":SelectedMode() switch
        {
            OperationMode.Install=>"نصب اجزای زیرساخت؛ Web جداگانه نصب می‌شود.",
            OperationMode.Repair=>"تعمیر زیرساخت با حفظ داده و پورت موجود.",
            _=>"ثبت مجدد سرویس‌ها با داده و فایل‌های موجود."
        };
        _passwordPanel.Visible=_observed?.CanInstall==true&&_install.Checked;
        if(_observed!=null)_run.Enabled=!_busy&&(ModeAllowed(SelectedMode(),_observed)||PrerequisiteUpgradeTransaction.PendingOrUnreadable(RootPath()));
    }

    private void FitToWorkingArea()
    {
        var work = Screen.FromControl(this).WorkingArea;
        var width = Math.Min(1120, Math.Max(MinimumSize.Width, work.Width - 48));
        var height = Math.Min(720, Math.Max(MinimumSize.Height, work.Height - 48));
        Size = new Size(width, height);
        Location = new Point(work.Left + Math.Max(0, (work.Width - Width) / 2), work.Top + Math.Max(0, (work.Height - Height) / 2));
    }

    private void EnsureSessionLog()
    {
        try
        {
            Directory.CreateDirectory(Path.GetDirectoryName(_sessionLog)!);
            if (!File.Exists(_sessionLog))
                File.WriteAllText(_sessionLog, $"[{DateTime.Now:yyyy-MM-dd HH:mm:ss.fff}] SOKNA Prerequisites UI session started.{Environment.NewLine}", new UTF8Encoding(false));
        }
        catch { }
    }

    private OperationMode SelectedMode() => _recover.Checked ? OperationMode.Recover : _repair.Checked ? OperationMode.Repair : OperationMode.Install;

    private void BrowseRoot()
    {
        using var d = new FolderBrowserDialog { Description = "پوشه ریشه SOKNA را انتخاب کنید", SelectedPath = _root.Text, ShowNewFolderButton = true };
        if (d.ShowDialog(this) == DialogResult.OK)
        {
            _root.Text = d.SelectedPath;
            RefreshInspection(true);
        }
    }

    private static string DefaultRoot()
    {
        if(PrerequisiteInspection.SuggestedRoot() is { } registered)return registered;
        try
        {
            var systemRoot = Path.GetPathRoot(Environment.SystemDirectory);
            var drive = DriveInfo.GetDrives()
                .Where(d => d.DriveType == DriveType.Fixed && d.IsReady && !string.Equals(d.RootDirectory.FullName, systemRoot, StringComparison.OrdinalIgnoreCase))
                .OrderByDescending(d => d.AvailableFreeSpace)
                .FirstOrDefault();
            if (drive is not null) return Path.Combine(drive.RootDirectory.FullName, "SOKNA");
        }
        catch { }
        var root = Path.GetPathRoot(Environment.SystemDirectory) ?? "C:\\";
        return Path.Combine(root, "SOKNA");
    }

    private int ApachePort() => _workerInputs.Value?.Port??(int)_apachePort.Value;

    private string LocalWebUrl() => $"http://127.0.0.1:{ApachePort()}/";

    private void TryLoadExistingApachePort()
    {
        try
        {
            var root = Path.GetFullPath(Environment.ExpandEnvironmentVariables(_root.Text.Trim()));
            var conf = Path.Combine(root, "Infrastructure", "Apache", "conf", "httpd.conf");
            if (!File.Exists(conf)) return;
            var text = File.ReadAllText(conf, Encoding.UTF8);
            var match = Regex.Match(text, @"(?im)^\s*Listen\s+(?:127\.0\.0\.1|0\.0\.0\.0):(\d+)\s*$");
            if (!match.Success || !int.TryParse(match.Groups[1].Value, out var port)) return;
            if (port < (int)_apachePort.Minimum || port > (int)_apachePort.Maximum)
            {
                Log($"Existing Apache port {port} is outside the SOKNA Local Web allowed range; keeping default {ApachePort()} for repair/migration.");
                return;
            }
            _apachePort.Value = port;
        }
        catch { }
    }


    private sealed record WorkerInputs(string Root,int Port,string Password,string Password2);
    private readonly AsyncLocal<WorkerInputs?> _workerInputs=new();
    private WorkerInputs FreezeInputs()=>_workerInputs.Value??new(RootPath(),ApachePort(),_password.Text,_password2.Text);
    private Task<T> RunWorkerAsync<T>(Func<T> work)
    {
        var input=FreezeInputs();
        return Task.Run(()=>{var prior=_workerInputs.Value;_workerInputs.Value=input;try{return work();}finally{_workerInputs.Value=prior;}});
    }
    private Task RunWorkerAsync(Action work)=>RunWorkerAsync(()=>{work();return true;});
    private Task RunWorkerTaskAsync(Func<Task> work)
    {
        var input=FreezeInputs();
        return Task.Run(async()=>{var prior=_workerInputs.Value;_workerInputs.Value=input;try{await work();}finally{_workerInputs.Value=prior;}});
    }
    private string OperationPassword()=>_workerInputs.Value?.Password??_password.Text;
    private string OperationPassword2()=>_workerInputs.Value?.Password2??_password2.Text;
    private void AppendStatus(string message)
    {
        if(InvokeRequired){BeginInvoke(new Action(()=>AppendStatus(message)));return;}
        _status.AppendText(message);
    }


    private sealed record ComponentPlan(string Name,string Current,string Target,string Action);
    private sealed record OperationPreview(string Kind,bool Upgrade,string CoreKey,VcRuntimePolicy.Action RuntimeAction,ComponentPlan[] Components);
    private OperationPreview CreateOperationPreview(OperationMode mode,InstallObservation x)
    {
        var rows=new List<ComponentPlan>();
        bool upgrade=false;
        foreach(var dependency in new[]{"php","apache","mariadb"})
        {
            var current=CurrentVendorVersion(dependency);
            var target=PrerequisiteUpgradeVersionPolicy.CoreVersion(Artifact(dependency).Version);
            int cmp=current==null?0:PrerequisiteUpgradeVersionPolicy.Compare(current,target);
            if(cmp>0)throw new InvalidOperationException($"PREREQUISITE_LOCK_WOULD_DOWNGRADE:{dependency}:{current}:{target}");
            bool older=current!=null&&cmp<0;
            upgrade|=mode==OperationMode.Repair&&x.CanRepair&&!x.RetainedServiceRecovery&&older;
            rows.Add(new(DependencyDisplayName(dependency),current??"یافت نشد",target,older?"نیازمند ارتقا":current==null?"نیازمند نصب":"هم‌نسخه؛ بررسی سلامت"));
        }
        if(x.RetainedServiceRecovery&&rows.Any(r=>r.Action=="نیازمند ارتقا"||r.Current=="یافت نشد"))
            throw new InvalidOperationException("RECOVERY_SAME_PROFILE_REQUIRED");
        string kind=x.RetainedServiceRecovery?"بازیابی سرویس‌های موجود":mode==OperationMode.Install?"نصب زیرساخت جدید":
            upgrade?"ارتقای زیرساخت موجود":x.RetainedLinkedRepair?"تعمیر محدود زیرساخت":"تعمیر یا بازیابی زیرساخت";
        if(upgrade&&rows[0].Action=="نیازمند ارتقا"&&rows[1].Current==rows[1].Target)
            rows[1]=rows[1] with { Action="بازسازی ماژول سازگار PHP" };
        if(upgrade&&rows[2].Current==rows[2].Target)rows[2]=rows[2] with { Action="حفظ موتور؛ توقف و کنترل سلامت" };
        if(x.RetainedLinkedRepair&&!upgrade)rows[1]=rows[1] with { Action="بررسی؛ شروع سرویس در صورت توقف" };
        var runtime=VcRuntimePolicy.Observe();
        var action=VcRuntimePolicy.Decide(runtime,VcRuntimePolicy.Target(Artifact("vc_runtime")));
        if(action==VcRuntimePolicy.Action.Refuse)throw new InvalidOperationException("VC_RUNTIME_IDENTITY_OR_NEWER_VERSION_UNVERIFIED");
        rows.Add(new("Visual C++ x64",runtime.Registered?.ToString()??"یافت نشد",Artifact("vc_runtime").Version,
            action==VcRuntimePolicy.Action.Preserve?"حفظ نسخه سازگار":action==VcRuntimePolicy.Action.Repair?"تعمیر":"نصب"));
        string key=string.Join("|",new[]{kind,mode.ToString(),x.SelectedRoot,x.DetectedRoot??"",x.ActualPort?.ToString()??"",x.Web.WebVersion??"",x.ResolvedWebRoot??"",
            x.Apache.ToString(),x.Maria.ToString(),x.LanEnabled?.ToString()??"",x.LanNetwork??"",x.DataStatus,
            string.Join(";",rows.Take(3).Select(r=>r.Current+":"+r.Action)),upgrade?UpgradeIdentity(x):""});
        return new(kind,upgrade,key,action,rows.ToArray());
    }
    private string RootPath() => _workerInputs.Value?.Root??Path.GetFullPath(Environment.ExpandEnvironmentVariables(_root.Text.Trim()));
    private string InfraPath() => Path.Combine(RootPath(), "Infrastructure");
    private string PhpPath() => Path.Combine(InfraPath(), "PHP");
    private string ApachePath() => Path.Combine(InfraPath(), "Apache");
    private string MariaPath() => Path.Combine(InfraPath(), "MariaDB");
    private string LogsPath() => Path.Combine(InfraPath(), "Logs");
    private string WebPath() => Path.Combine(RootPath(), "Web");
    private string WebPublicPath() => Path.Combine(WebPath(), "public");
    private string DataPath() => Path.Combine(RootPath(), "Data", "MariaDB");
    private string StatePath() => Path.Combine(InfraPath(), "infrastructure-state.json");

    private void RefreshPathSummary()
    {
        try
        {
            _paths.Text =
                $"زیرساخت: {Technical(InfraPath())}\n" +
                $"داده MariaDB: {Technical(DataPath())}\n" +
                $"Local Web Root: {Technical(WebPath())}\n" +
                $"Apache DocumentRoot: {Technical(WebPublicPath())}\n" +
                $"آدرس Local Web: {Technical(LocalWebUrl())}\n" +
                "Local Web در این مرحله نصب نمی‌شود.";
        }
        catch { _paths.Text = "مسیر واردشده معتبر نیست."; }
    }

    private void ValidateContracts()
    {
        if (_policy.Format != "sokna-infrastructure-prerequisites-v1" || _policy.SchemaVersion != 1 ||
            !_policy.AutomaticDownloadAllowed || !_policy.AutomaticInstallAllowed ||
            _policy.LocalWebPayloadAllowed || _policy.DatabaseApplicationProvisioningAllowed)
            throw new InvalidOperationException("قرارداد مستقل زیرساخت معتبر نیست.");
        if (_lock.Format != "sokna-windows-prerequisite-lock-v1" || _lock.SchemaVersion != 1 || !_lock.ReleaseFrozen)
            throw new InvalidOperationException("release-lock پیش‌نیازها معتبر نیست.");
        _=VcRuntimePolicy.Target(Artifact("vc_runtime"));
        foreach (var dep in DownloadDependencies)
        {
            var artifact = _lock.Artifacts.SingleOrDefault(x => x.Dependency == dep)
                ?? throw new InvalidOperationException($"artifact قفل‌شده برای {dep} وجود ندارد.");
            if (artifact.Size <= 0 || !Regex.IsMatch(artifact.Sha256, @"\A[0-9a-fA-F]{64}\z") ||
                string.IsNullOrWhiteSpace(artifact.FileName) || Path.GetFileName(artifact.FileName) != artifact.FileName ||
                artifact.FileName is "." or ".." || artifact.FileName.IndexOfAny(Path.GetInvalidFileNameChars()) >= 0 ||
                new[] { artifact.SourceUrl }.Concat(artifact.FallbackUrls ?? []).Any(url =>
                    !Uri.TryCreate(url, UriKind.Absolute, out var u) || u.Scheme != Uri.UriSchemeHttps))
                throw new InvalidOperationException("تعریف فایل قفل‌شده نامعتبر است: " + dep);
        }
    }

    private T LoadJson<T>(string file, string title)
    {
        var p = Path.Combine(AppContext.BaseDirectory, file);
        if (!File.Exists(p)) throw new FileNotFoundException($"{title} پیدا نشد.", p);
        return JsonSerializer.Deserialize<T>(File.ReadAllText(p, Encoding.UTF8)) ?? throw new InvalidOperationException($"{title} قابل خواندن نیست.");
    }

    private async Task AnalyzeAsync()
    {
        try
        {
            SetBusy(true,"در حال بررسی وضعیت واقعی...");
            var selected=RootPath();
            var x=await Task.Run(()=>PrerequisiteInspection.Inspect(selected));
            _refreshing=true;try{ApplyObservation(x,true);}finally{_refreshing=false;}
            var report=await Task.Run(()=>PrerequisiteDiagnostics.ReadRuntime(x));
            ApplyRuntime(report,x);
        }
        catch(Exception ex){ShowError(ex);}
        finally{SetBusy(false,"بررسی تمام شد.");}
    }

    private async Task RunAsync()
    {
        try
        {
            _operationCts?.Dispose();
            _operationCts = new CancellationTokenSource();
            var token = _operationCts.Token;
            SetBusy(true, "در حال بررسی ورودی‌ها...");

            // A durable journal takes precedence over ordinary inspection: an
            // interrupted transaction must be rolled back or resumed before
            // any other operation is admitted.
            var pending=await RunWorkerAsync(()=>PrerequisiteUpgradeTransaction.Read(RootPath()));
            if(pending is { } unfinished && !PrerequisiteUpgradeTransaction.IsTerminal(unfinished.Phase))
            {
                SetProgress(1,"در حال بررسی و بازیابی تراکنش نیمه‌تمام...");
                await RunWorkerTaskAsync(async()=>{
                    using var recoveryLease=PrerequisiteMutationScope.Acquire("prerequisites-upgrade-recovery");
                    AssertSharedLease(recoveryLease);
                    using var recoveryLanGuard=LanAccess.Lock(InfraPath());
                    StartLog(OperationMode.Repair);
                    // A pending upgrade already ran the runtime preflight. If OS
                    // identity changed afterwards, stop without mutating its journal.
                    if(VcRuntimePolicy.Decide(VcRuntimePolicy.Observe(),VcRuntimePolicy.Target(Artifact("vc_runtime")))!=VcRuntimePolicy.Action.Preserve)
                        throw new InvalidOperationException("VC_RUNTIME_NOT_READY_FOR_PENDING_UPGRADE");
                    await RecoverPendingUpgradeAsync(unfinished,token);
                });
                return;
            }

            if(!_install.Checked&&!_repair.Checked&&!_recover.Checked)
                throw new InvalidOperationException("ابتدا عملیات مجاز را انتخاب کنید.");
            var mode = SelectedMode();
            var plan=await RunWorkerAsync(()=>ValidateInputs(mode));
            var preview=await RunWorkerAsync(()=>CreateOperationPreview(mode,plan));
            if(!_visualTest)
            {
                using var confirm=BuildPlanDialog(mode,plan,preview);
                if(confirm.ShowDialog(this)!=DialogResult.OK)return;
            }
            var verifiedPlan=await RunWorkerAsync(()=>ValidateInputs(mode));
            var verifiedPreview=await RunWorkerAsync(()=>CreateOperationPreview(mode,verifiedPlan));
            if(preview.CoreKey!=verifiedPreview.CoreKey||preview.RuntimeAction!=verifiedPreview.RuntimeAction)
                throw new InvalidOperationException("PREREQUISITE_CONFIRMED_PLAN_CHANGED");
            token.ThrowIfCancellationRequested();
            await EnsureVcRuntimeAsync(token,preview.RuntimeAction);
            var currentPlan=await RunWorkerAsync(()=>ValidateInputs(mode));
            var currentPreview=await RunWorkerAsync(()=>CreateOperationPreview(mode,currentPlan));
            if(preview.CoreKey!=currentPreview.CoreKey)
                throw new InvalidOperationException("PREREQUISITE_CONFIRMED_PLAN_CHANGED");
            if(plan.RetainedServiceRecovery)
            {
                if(mode!=OperationMode.Recover)throw new InvalidOperationException("RETAINED_RECOVERY_MODE_REQUIRED");
                await RunWorkerTaskAsync(()=>RecoverRetainedServicesAsync(plan,token));
                return;
            }

            RetainedServiceRecovery.RequireNoPending(RootPath());
            RetainedRepairJournal.RequireNoPending(InfraPath());
            await RunWorkerAsync(ValidateExistingVendorVersions);

            if(preview.Upgrade)
            {
                await StageRequiredArtifactsAsync(token);
                await RunWorkerAsync(AssertRequiredArtifactsStaged);
                using var upgradeLease=PrerequisiteMutationScope.Acquire("prerequisites-upgrade");
                AssertSharedLease(upgradeLease);
                using var upgradeLanGuard=LanAccess.Lock(InfraPath());
                var upgradePlan=await RunWorkerAsync(()=>PrerequisiteInspection.Inspect(RootPath()));
                if(!await RunWorkerAsync(()=>string.Equals(UpgradeIdentity(plan),UpgradeIdentity(upgradePlan),StringComparison.Ordinal)))
                    throw new InvalidOperationException("PREREQUISITE_UPGRADE_IDENTITY_CHANGED_AFTER_STAGING");
                StartLog(mode);
                await RunWorkerTaskAsync(()=>UpgradeExistingAsync(plan,token));
                return;
            }

            if(plan.RetainedLinkedRepair)
            {
                if(mode!=OperationMode.Repair)throw new InvalidOperationException("RETAINED_WEB_REPAIR_MODE_REQUIRED");
                await RunWorkerTaskAsync(()=>RepairRetainedLinkedWebAsync(plan,token));
                return;
            }

            await StageRequiredArtifactsAsync(token);
            using var mutationLease = PrerequisiteMutationScope.Acquire("prerequisites-full");
            var stagedPlan=await RunWorkerAsync(()=>ValidateInputs(mode));
            if (!PrerequisiteInspection.ReplacementPlanUnchanged(plan, stagedPlan))
                throw new InvalidOperationException("INFRASTRUCTURE_PLAN_CHANGED_AFTER_STAGING");
            RetainedRepairJournal.RequireNoPending(InfraPath());
            await RunWorkerAsync(AssertRequiredArtifactsStaged);
            _progressText.Text = "شروع عملیات...";
            await RunWorkerAsync(()=>PreparePersistentLayout(mode));
            StartLog(mode);

            Log($"Mode={mode}; Root={RootPath()}");
            Log("Local Web payload is explicitly out of scope.");
            if (mode == OperationMode.Install && MariaDataInitialized())
                throw new InvalidOperationException("در مسیر انتخاب‌شده Data قبلی MariaDB وجود دارد. برای جلوگیری از overwrite، «تعمیر» یا «بازیابی بعد از ویندوز» را انتخاب کنید.");

            using var lanGuard = LanAccess.Lock(InfraPath());
            RetainedServiceRecovery.RequireNoPending(RootPath());
            var savedLan = LanAccess.Load(InfraPath());
            await RunWorkerTaskAsync(async()=>{
                PrepareLanForInfrastructure(savedLan);
                await InstallPhpAsync(token);
                await InstallApacheAsync(token);
                await InstallMariaAsync(mode,token);
                await ValidateHealthAsync(token);
            });
            if (savedLan.Enabled && InstalledLocalWeb())
                await RunWorkerAsync(()=>ApplyLanPolicy(savedLan,persist:true));
            else if(savedLan.Enabled)
                Log("Saved LAN policy retained; not re-enabled because installed Web identity was not established.");
            WriteState(mode);

            SetProgress(100, "زیرساخت آماده است.");
            AppendStatus("\n✓ زیرساخت آماده شد.\n");
            _lastResult="عملیات زیرساخت با موفقیت پایان یافت؛ پذیرش Web و شبکه جداست.";
            var after=await RunWorkerAsync(()=>PrerequisiteInspection.Inspect(RootPath()));
            var next=after.Web.State=="installed"?"نسخه Web موجود حفظ شد. از آدرس محلی وارد سامانه شوید.":after.Web.State=="new"?"Local Web را فقط اگر نصب جدید است، جداگانه در مسیر Web قرار دهید.":"وضعیت نصب Web نیازمند بررسی است. نصب مجدد یا بازنویسی داده انجام ندهید.";
            ShowNotice("زیرساخت آماده شد",next+"\n"+Technical(LocalWebUrl()),false);
        }
        catch (OperationCanceledException)
        {
            _lastResult="عملیات لغو شد؛ وضعیت اجزا دوباره بررسی شود.";
            Log("Operation cancelled by user.");
            AppendStatus("\nعملیات توسط کاربر لغو شد.\n");
        }
        catch (Exception ex)
        {
            Log("ERROR: " + ex);
            ShowError(ex);
        }
        finally
        {
            foreach (var file in _stagedArtifacts.Values) file.Dispose();
            _stagedArtifacts.Clear();
            _operationCts?.Dispose();
            _operationCts = null;
            _cancel.Enabled=false;
            try { await RefreshAfterOperationAsync(); }
            finally { SetBusy(false, "آماده"); }
        }
    }

    private async Task RepairRetainedLinkedWebAsync(InstallObservation plan, CancellationToken token, bool showNotice = true)
    {
        using var machineLease = PrerequisiteMutationScope.Acquire("prerequisites-retained-web-repair");
        using var lanGuard = LanAccess.Lock(InfraPath());
        RetainedServiceRecovery.RequireNoPending(RootPath());
        var now = PrerequisiteInspection.Inspect(RootPath());
        if (!now.RetainedLinkedRepair || !PrerequisiteInspection.Same(plan.SelectedRoot, now.SelectedRoot) ||
            !PrerequisiteInspection.Same(plan.ResolvedWebRoot, now.ResolvedWebRoot) ||
            plan.Web.WebVersion != now.Web.WebVersion || plan.ActualPort != now.ActualPort ||
            now.ActualPort != ApachePort() || plan.Wildcard != now.Wildcard ||
            plan.LanEnabled != now.LanEnabled || plan.LanNetwork != now.LanNetwork)
            throw new InvalidOperationException("RETAINED_WEB_REPAIR_IDENTITY_CHANGED");
        token.ThrowIfCancellationRequested();

        // No binary replacement, configuration rewrite, registry replacement,
        // database startup, firewall mutation, or Web directory creation here.
        // Version changes and a stopped/unregistered DB require the separate
        // backed-up upgrade/recovery transaction.
        var httpd = now.Apache.Executable!;
        var conf = now.Apache.Config!;
        var maria = now.Maria.Executable!;
        var ini = now.Maria.Config!;
        var savedLan = LanAccess.Load(InfraPath());
        if (savedLan.Enabled != now.Wildcard || savedLan.Enabled != now.LanEnabled)
            throw new InvalidOperationException("RETAINED_WEB_LAN_POLICY_MISMATCH");
        var phpExe = Path.Combine(PhpPath(), "php.exe");
        var phpIni = Path.Combine(PhpPath(), "php.ini");
        foreach (var file in new[] { phpExe, phpIni, httpd, conf, maria, ini })
            if (!File.Exists(file) || PrerequisiteInspection.IsReparsePath(file))
                throw new InvalidOperationException("RETAINED_WEB_BINARY_OR_CONFIG_UNVERIFIED");
        if (!PhpReady(Artifact("php").Version))
            throw new InvalidOperationException("نسخه یا تنظیم PHP نیازمند ارتقای مستقل و پشتیبان‌گیری است؛ تغییری انجام نشد.");
        var apacheVersion = RunProcess(httpd, "-v", "-v", allowFailure: true);
        var expectedApache = Artifact("apache").Version.Split('-')[0];
        if (apacheVersion.ExitCode != 0 || !Regex.IsMatch(apacheVersion.Output + "\n" + apacheVersion.Error,
            @"\bApache/" + Regex.Escape(expectedApache) + @"(?=\s|\(|$)"))
            throw new InvalidOperationException("نسخه Apache نیازمند ارتقای مستقل است؛ تغییری انجام نشد.");
        var mariaVersion = RunProcess(maria, "--version", "--version", allowFailure: true);
        if (mariaVersion.ExitCode != 0 || !Regex.IsMatch(mariaVersion.Output + "\n" + mariaVersion.Error,
            @"(?<![\d.])" + Regex.Escape(Artifact("mariadb").Version) + @"-MariaDB\b"))
            throw new InvalidOperationException("نسخه MariaDB نیازمند ارتقای مستقل است؛ تغییری انجام نشد.");
        if (!string.Equals(ServiceStatus("SoknaMariaDB"), "RUNNING", StringComparison.OrdinalIgnoreCase))
            throw new InvalidOperationException("MariaDB متوقف است؛ بازیابی داده با پشتیبان مستقل لازم است. تغییری انجام نشد.");
        VerifyMariaLoopback();

        // Validate the effective existing Apache config before changing SCM
        // state. Record exact config bytes and the resolved Web link.
        var configBytes = File.ReadAllBytes(conf);
        var iniBytes = File.ReadAllBytes(ini);
        var phpIniBytes = File.ReadAllBytes(phpIni);
        var versionBytes = File.ReadAllBytes(Path.Combine(now.ResolvedWebRoot!, "VERSION.txt"));
        var apacheFiles = ApacheLanFiles.Read(conf);
        if (!apacheFiles.MatchesPolicy(savedLan) || apacheFiles.Port != ApachePort())
            throw new InvalidOperationException("RETAINED_WEB_APACHE_POLICY_MISMATCH");
        var identity = RetainedRepairIdentity(now, apacheFiles);
        LanAccess.VerifyServiceOwner(httpd, conf);
        var syntax = RunProcess(httpd, $"-t -f \"{conf}\"", "-t (retained config)", allowFailure: true);
        var modules = RunProcess(httpd, $"-M -f \"{conf}\"", "-M (retained config)", allowFailure: true);
        if (syntax.ExitCode != 0 || modules.ExitCode != 0 ||
            !Regex.IsMatch(modules.Output + "\n" + modules.Error, @"\brewrite_module\s+\(shared\)") ||
            !Regex.IsMatch(modules.Output + "\n" + modules.Error, @"\bphp_module\s+\(shared\)"))
            throw new InvalidOperationException("RETAINED_WEB_APACHE_PREFLIGHT_FAILED");
        using var scm = new ApacheScm("SoknaApache", e => Log("Apache SCM: " + e.Action + " state=" + e.State));
        var prior = scm.Read();
        if (prior.State is not (ApacheScm.Running or ApacheScm.Stopped))
            throw new InvalidOperationException("RETAINED_WEB_APACHE_STATE_UNSTABLE");
        bool starting = prior.State == ApacheScm.Stopped;
        if (starting) scm.ProveStopped(httpd, ApachePort());
        token.ThrowIfCancellationRequested();
        var journal = RetainedRepairJournal.Open(InfraPath(), identity);
        if (starting && journal == null) journal = RetainedRepairJournal.Begin(InfraPath(), identity);
        bool startAttempted = false;
        try
        {
            if (starting)
            {
                // Durable intent precedes the only service mutation.
                startAttempted = true;
                scm.Start();
            }
            await ValidateHealthAsync(token);
            await RetainedWebHealth.VerifyAsync(scm, "SoknaApache", httpd, ApachePort(), savedLan.Enabled, now.Web.WebVersion!, token);
            var after = PrerequisiteInspection.Inspect(RootPath());
            if (!after.RetainedLinkedRepair || !PrerequisiteInspection.Same(after.ResolvedWebRoot, now.ResolvedWebRoot) ||
                after.Web.WebVersion != now.Web.WebVersion || after.ActualPort != now.ActualPort ||
                after.Wildcard != now.Wildcard || after.LanEnabled != now.LanEnabled ||
                after.LanNetwork != now.LanNetwork || after.Apache != now.Apache || after.Maria != now.Maria ||
                !apacheFiles.MatchesDisk() || RetainedRepairIdentity(after, apacheFiles) != identity ||
                !configBytes.SequenceEqual(File.ReadAllBytes(conf)) || !iniBytes.SequenceEqual(File.ReadAllBytes(ini)) ||
                !phpIniBytes.SequenceEqual(File.ReadAllBytes(phpIni)) ||
                !versionBytes.SequenceEqual(File.ReadAllBytes(Path.Combine(now.ResolvedWebRoot!, "VERSION.txt"))))
                throw new InvalidOperationException("RETAINED_WEB_READBACK_MISMATCH");
            journal?.Finish("committed");
        }
        catch
        {
            // Do not stop a service owned by a different installation, or
            // one that was already running when this invocation began.
            if (startAttempted)
            {
                var check = PrerequisiteInspection.Inspect(RootPath());
                if (check.RetainedLinkedRepair && apacheFiles.MatchesDisk() &&
                    RetainedRepairIdentity(check, apacheFiles) == identity)
                {
                    scm.Stop();
                    scm.ProveStopped(httpd, ApachePort());
                    journal?.Finish("rolled_back");
                }
            }
            throw;
        }
        SetProgress(100, "بررسی و تعمیر محدود سرویس موجود موفق بود؛ هیچ فایل یا داده‌ای جایگزین نشد.");
        _lastResult = "تعمیر محدود پیوند معتبر Web؛ تنظیمات و نسخه فعال حفظ شدند. ارتقای باینری و بازیابی کامل مستقل‌اند.";
        if (showNotice) ShowNotice("تعمیر محدود انجام شد", _lastResult, false);
    }

    private static string RetainedRepairIdentity(InstallObservation x, ApacheLanFiles config)
    {
        string root = x.SelectedRoot;
        string slot = x.ResolvedWebRoot ?? throw new InvalidOperationException("RETAINED_WEB_SLOT_REQUIRED");
        string HashFile(string path)
        {
            if (PrerequisiteInspection.IsReparsePath(path) || !File.Exists(path))
                throw new InvalidOperationException("RETAINED_WEB_IDENTITY_FILE_UNVERIFIED");
            using var stream = File.OpenRead(path);
            return Convert.ToHexString(SHA256.HashData(stream));
        }
        var paths = new[] { Path.Combine(root,"config.php"), Path.Combine(root,"install.lock"),
            Path.Combine(slot,"VERSION.txt"), Path.Combine(slot,".sokna-installation.json"),
            Path.Combine(root,"Infrastructure","infrastructure-state.json"),
            Path.Combine(root,"Infrastructure","PHP","php.exe"), Path.Combine(root,"Infrastructure","PHP","php.ini"),
            x.Apache.Executable!, x.Maria.Executable!, x.Maria.Config! };
        var lan = LanAccess.StatePath(Path.Combine(root,"Infrastructure"));
        return Convert.ToHexString(SHA256.HashData(JsonSerializer.SerializeToUtf8Bytes(new {
            x.SelectedRoot, x.ResolvedWebRoot, x.Apache, x.Maria, x.ActualPort, x.Wildcard, x.LanEnabled, x.LanNetwork,
            config = config.Fingerprint(), files = paths.Select(f => new {path=f,hash=HashFile(f)}).ToArray(),
            lan = File.Exists(lan) ? HashFile(lan) : "absent"
        })));
    }

    // Only the disposable GitHub runner can exercise the actual MainForm
    // repair path without an interactive confirmation. No test hooks in the
    // production mutation routine, and no authorization for a real host.
    internal static int NativeRetainedRepairQa(string root, string receipt)
    {
        var temp = Environment.GetEnvironmentVariable("RUNNER_TEMP");
        if (Environment.GetEnvironmentVariable("GITHUB_ACTIONS")!="true" ||
            Environment.GetEnvironmentVariable("RUNNER_ENVIRONMENT")!="github-hosted" ||
            string.IsNullOrWhiteSpace(temp) || !PrerequisiteInspection.Same(root,Path.Combine(temp,"c22-retained-app")) ||
            !PrerequisiteInspection.Same(receipt,Path.Combine(temp,"c22-retained-receipt.json"))) return 96;
        using var form = new MainForm(visualTest:true);
        int result = 97;
        form.Shown += async (_,_) => {
            var checks = new List<string>();
            string? error = null;
            try
            {
                form._root.Text = root;
                var before = PrerequisiteInspection.Inspect(root);
                if (!before.RetainedLinkedRepair || before.ActualPort is not int port) throw new InvalidOperationException("QA_ADMISSION:" + before.Reason);
                form._apachePort.Value = port;
                if (form.ServiceStatus("SoknaApache")!="STOPPED") throw new InvalidOperationException("QA_EXPECT_STOPPED");
                await form.RepairRetainedLinkedWebAsync(before,CancellationToken.None,false);
                checks.Add("actual_repair_started_owned_apache_and_verified_app");
                var after = PrerequisiteInspection.Inspect(root);
                if (!PrerequisiteInspection.Same(before.ResolvedWebRoot,after.ResolvedWebRoot)) throw new InvalidOperationException("QA_POINTER_CHANGED");
                var snapshot = ApacheLanFiles.Read(after.Apache.Config!);
                var identity = RetainedRepairIdentity(after,snapshot);
                // Simulate process interruption after durable intent and start.
                // This writes only the disposable fixture's journal.
                var pending = RetainedRepairJournal.Begin(form.InfraPath(),identity);
                await form.RepairRetainedLinkedWebAsync(after,CancellationToken.None,false);
                if (RetainedRepairJournal.Open(form.InfraPath(),identity)!=null) throw new InvalidOperationException("QA_PENDING_NOT_RESOLVED");
                checks.Add("resume_pending_start_with_verified_running_app");
                checks.Add("web_pointer_and_config_identity_preserved");
                result=0;
            }
            catch(Exception e){error=e.GetType().Name+":"+e.Message;}
            finally{
                File.WriteAllText(receipt,JsonSerializer.Serialize(new{status=result==0?"PASS_ACTUAL_RETAINED_WEB_REPAIR":"FAIL",checks,error,production_authorized=false,scope="START_ONLY_REPAIR_NO_ENGINE_UPGRADE"}));
                form.Close();
            }
        };
        Application.Run(form);
        return result;
    }


    private void ValidateExistingVendorVersions()
    {
        ValidateExistingVendorVersionsForUpgrade();
    }

    private async Task EnsureVcRuntimeAsync(CancellationToken ct,VcRuntimePolicy.Action? confirmed=null)
    {
        var artifact=Artifact("vc_runtime");var target=VcRuntimePolicy.Target(artifact);
        var action=await RunWorkerAsync(()=>VcRuntimePolicy.Decide(VcRuntimePolicy.Observe(),target));
        if(confirmed.HasValue&&confirmed.Value!=action)throw new InvalidOperationException("PREREQUISITE_CONFIRMED_PLAN_CHANGED");
        if(action==VcRuntimePolicy.Action.Preserve)
        {
            Log("VC_RUNTIME_PRESERVED_COMPATIBLE");
            SetProgress(5,"Visual C++ سازگار موجود حفظ شد.");return;
        }
        if(action==VcRuntimePolicy.Action.Refuse)throw new InvalidOperationException("VC_RUNTIME_IDENTITY_OR_NEWER_VERSION_UNVERIFIED");
        var path=await DownloadVerifiedAsync(artifact,ct);
        // Keep the verified original bytes open until the official vendor process exits.
        using var pin=new FileStream(path,FileMode.Open,FileAccess.Read,FileShare.Read);
        if(!await Task.Run(()=>VerifyFile(path,artifact),ct))throw new InvalidOperationException("VC_RUNTIME_INPUT_PIN_OR_SIGNATURE_INVALID");
        using var lease=PrerequisiteMutationScope.Acquire("prerequisites-vc-runtime");
        AssertSharedLease(lease);
        ct.ThrowIfCancellationRequested();
        action=VcRuntimePolicy.Decide(VcRuntimePolicy.Observe(),target);
        if(confirmed.HasValue&&action!=confirmed.Value&&action!=VcRuntimePolicy.Action.Preserve)throw new InvalidOperationException("PREREQUISITE_CONFIRMED_PLAN_CHANGED");
        if(action==VcRuntimePolicy.Action.Preserve){Log("VC_RUNTIME_PRESERVED_AFTER_STAGING");return;}
        if(action==VcRuntimePolicy.Action.Refuse)throw new InvalidOperationException("VC_RUNTIME_IDENTITY_CHANGED_AFTER_STAGING");
        SetProgress(6,"در حال نصب یا تعمیر Visual C++...");
        var args=(action==VcRuntimePolicy.Action.Repair?"/repair":"/install")+" /quiet /norestart";
        var result=await Task.Run(()=>RunProcess(path,args,args,timeoutMs:900000,allowFailure:true));
        Log("VC_RUNTIME_VENDOR_EXIT="+result.ExitCode);
        // Do not advance to infrastructure mutation while a reboot is required.
        if(result.ExitCode is 3010 or 1641)throw new InvalidOperationException("Visual C++ Runtime آماده ادامه نیست؛ ویندوز را راه‌اندازی مجدد و همین عملیات را ادامه دهید.");
        if(result.ExitCode!=0&&result.ExitCode!=1638)throw new InvalidOperationException("VC_RUNTIME_VENDOR_INSTALL_FAILED:"+result.ExitCode);
        if(VcRuntimePolicy.Decide(VcRuntimePolicy.Observe(),target)!=VcRuntimePolicy.Action.Preserve)
            throw new InvalidOperationException("VC_RUNTIME_READBACK_FAILED");
        SetProgress(7,"Visual C++ آماده است.");
        Log("VC_RUNTIME_VERIFIED_AFTER_VENDOR_SETUP");
    }

    private IEnumerable<string> RequiredReplacementArtifacts()
    {
        var phpReplacement = VendorNeedsUpgrade("php") || !PhpReady(Artifact("php").Version);
        if (phpReplacement) yield return "php";
        // A PHP ABI change requires a matching Apache module profile.
        if (phpReplacement || VendorNeedsUpgrade("apache") || LanAccess.Load(InfraPath()).Enabled || !ApacheReady(startIfNeeded: false)) yield return "apache";
        if (VendorNeedsUpgrade("mariadb") || FindMariaServer() is null) yield return "mariadb";
    }

    private async Task StageRequiredArtifactsAsync(CancellationToken ct)
    {
        var required = await RunWorkerAsync(()=>RequiredReplacementArtifacts().ToArray());
        foreach (var dependency in required)
        {
            var artifact = Artifact(dependency);
            if(_stagedArtifacts.TryGetValue(dependency,out var preStaged))
            {
                if(preStaged.Length!=artifact.Size)throw new InvalidOperationException("PREREQUISITE_STAGED_ARTIFACT_SIZE_MISMATCH:"+dependency);
                preStaged.Position=0;
                var stagedHash=Convert.ToHexString(await Task.Run(()=>SHA256.HashData(preStaged),ct));
                preStaged.Position=0;
                if(!string.Equals(stagedHash,artifact.Sha256,StringComparison.OrdinalIgnoreCase))
                    throw new InvalidOperationException("PREREQUISITE_STAGED_ARTIFACT_HASH_MISMATCH:"+dependency);
                continue;
            }
            var path = await DownloadVerifiedAsync(artifact, ct);
            // On Windows FileShare.Read prevents replacement/deletion while the
            // verified archive is held through the entire operation.
            var handle = new FileStream(path, FileMode.Open, FileAccess.Read, FileShare.Read);
            try
            {
                if (handle.Length != artifact.Size ||
                    !string.Equals(Convert.ToHexString(await Task.Run(() => SHA256.HashData(handle), ct)), artifact.Sha256, StringComparison.OrdinalIgnoreCase))
                    throw new InvalidOperationException("فایل آماده‌شده دیگر معتبر نیست: " + artifact.FileName);
                handle.Position = 0;
                _stagedArtifacts.Add(dependency, handle);
            }
            catch { handle.Dispose(); throw; }
        }
    }

    private void AssertRequiredArtifactsStaged()
    {
        foreach (var dependency in RequiredReplacementArtifacts())
            if (!_stagedArtifacts.ContainsKey(dependency))
                throw new InvalidOperationException("وضعیت نصب هنگام دانلود تغییر کرد؛ هیچ تغییر زیرساختی آغاز نشد.");
    }

    private string RequireStagedArtifact(LockedArtifact artifact, CancellationToken ct)
    {
        ct.ThrowIfCancellationRequested();
        if (!_stagedArtifacts.TryGetValue(artifact.Dependency, out var file))
            throw new InvalidOperationException("فایل از پیش آماده نشده است؛ دانلود پس از آغاز تغییر سرویس مجاز نیست: " + artifact.FileName);
        return file.Name;
    }

    private InstallObservation ValidateInputs(OperationMode mode)
    {
        var root = RootPath();
        if (string.IsNullOrWhiteSpace(root) || Path.GetPathRoot(root) is null) throw new InvalidOperationException("مسیر ریشه معتبر نیست.");
        var observation=PrerequisiteInspection.Inspect(root);
        if(!ModeAllowed(mode,observation))throw new InvalidOperationException(observation.Reason);
        if(mode!=OperationMode.Install&&(observation.ActualPort??observation.SavedPort) is int actual&&actual!=ApachePort())throw new InvalidOperationException("پورت موجود را حفظ کنید؛ انتقال آدرس از مسیر تعمیر مجاز نیست.");
        if (mode == OperationMode.Install && !MariaDataInitialized())
        {
            if (OperationPassword().Length < 10) throw new InvalidOperationException("برای نصب جدید، رمز root ماریا‌دی‌بی حداقل ۱۰ نویسه باشد.");
            if (OperationPassword().Contains('"') || OperationPassword().Contains('\r') || OperationPassword().Contains('\n'))
                throw new InvalidOperationException("رمز root نباید شامل علامت نقل‌قول یا خط جدید باشد.");
            if (OperationPassword() != OperationPassword2()) throw new InvalidOperationException("رمز و تکرار آن یکسان نیستند.");
        }
        return observation;
    }

    private void PreparePersistentLayout(OperationMode mode)
    {
        Directory.CreateDirectory(InfraPath());
        Directory.CreateDirectory(LogsPath());
        // Existing Web belongs to Maintenance, not to the infrastructure helper.
        // Never create a directory through an existing link, even if its target is absent.
        if (mode == OperationMode.Install || !Directory.Exists(WebPath()))
        {
            if (PrerequisiteInspection.IsReparsePath(WebPath()))
                throw new InvalidOperationException("WEB_LAYOUT_REPARSE_UNVERIFIED");
            Directory.CreateDirectory(WebPath());
            Directory.CreateDirectory(WebPublicPath());
        }
        Directory.CreateDirectory(Path.Combine(RootPath(), "Data"));
        Directory.CreateDirectory(Path.Combine(RootPath(), "Backups"));
    }

    private void StartLog(OperationMode mode)
    {
        _currentLog = Path.Combine(LogsPath(), $"prerequisites-{DateTime.Now:yyyyMMdd-HHmmss}.log");
        Log($"SOKNA Prerequisites Setup {Application.ProductVersion} | {mode}");
    }

    private async Task InstallPhpAsync(CancellationToken ct)
    {
        SetProgress(5, "PHP: بررسی وضعیت...");

        var a = Artifact("php");
        if (PhpReady(a.Version))
        {
            Log($"PHP {a.Version} already ready; install step skipped.");
            SetProgress(25, "PHP از قبل آماده است؛ ادامه نصب...");

            return;
        }

        StopApacheForMaintenance();
        SetProgress(8, "PHP: دریافت و بررسی فایل رسمی...");
        var zip = RequireStagedArtifact(a, ct);
        var tmp = NewTemp("php");
        try
        {
            ZipFile.ExtractToDirectory(zip, tmp, true);
            var source = FindRootContaining(tmp, "php.exe") ?? throw new InvalidOperationException("php.exe داخل بسته پیدا نشد.");
            CopyDirectory(source, PhpPath());
            ConfigurePhp();
            if (!PhpReady(a.Version))
                throw new InvalidOperationException("PHP بعد از نصب یا تنظیم extensionهای لازم آماده نشد.");
            Log($"PHP {a.Version} ready.");
            SetProgress(25, "PHP آماده شد.");

        }
        finally { SafeDelete(tmp); }
    }

    private bool PhpReady(string expectedVersion)
    {
        var php = Path.Combine(PhpPath(), "php.exe");
        if (!File.Exists(php)) return false;
        var ini = Path.Combine(PhpPath(), "php.ini");
        var expectedExtensionDir = $"extension_dir = \"{Slash(Path.Combine(PhpPath(), "ext"))}\"";
        if (!File.Exists(ini) || !File.ReadLines(ini).Any(line => string.Equals(line.Trim(), expectedExtensionDir, StringComparison.OrdinalIgnoreCase))) return false;
        var version = RunProcess(php, "-v", "-v", allowFailure: true);
        var reported = Regex.Match(version.Output, @"(?m)^PHP[ \t]+(?<v>\d+\.\d+\.\d+)(?=[ \t]|$)", RegexOptions.CultureInvariant);
        if (version.ExitCode != 0 || !reported.Success || !string.Equals(reported.Groups["v"].Value, expectedVersion, StringComparison.Ordinal))
            return false;
        var modules = RunProcess(php, "-m", "-m", allowFailure: true);
        if (modules.ExitCode != 0) return false;
        var loaded = modules.Output.Split(['\r', '\n'], StringSplitOptions.RemoveEmptyEntries)
            .Select(x => x.Trim())
            .ToHashSet(StringComparer.OrdinalIgnoreCase);
        return new[] { "pdo_mysql", "fileinfo", "openssl", "sodium", "mbstring", "zip" }.All(loaded.Contains);
    }

    private void ConfigurePhp()
    {
        var ini = Path.Combine(PhpPath(), "php.ini");
        if (!File.Exists(ini))
        {
            var source = Path.Combine(PhpPath(), "php.ini-production");
            if (!File.Exists(source)) throw new InvalidOperationException("php.ini-production پیدا نشد.");
            File.Copy(source, ini, true);
        }
        else BackupFile(ini);

        var text = File.ReadAllText(ini, Encoding.UTF8);
        var extensionDir = $"extension_dir = \"{Slash(Path.Combine(PhpPath(), "ext"))}\"";
        var extensionDirPattern = @"(?im)^[ \t]*;?[ \t]*extension_dir[ \t]*=.*$";
        text = Regex.IsMatch(text, extensionDirPattern)
            ? Regex.Replace(text, extensionDirPattern, _ => extensionDir)
            : text + Environment.NewLine + extensionDir;
        foreach (var dll in new[] { "php_fileinfo.dll", "php_mbstring.dll", "php_mysqli.dll", "php_pdo_mysql.dll", "php_openssl.dll", "php_sodium.dll", "php_zip.dll" })
        {
            if (!File.Exists(Path.Combine(PhpPath(), "ext", dll))) continue;
            var rx = new Regex(@"(?im)^\s*;?\s*extension\s*=\s*" + Regex.Escape(dll) + @"\s*$");
            if (rx.IsMatch(text)) text = rx.Replace(text, $"extension={dll}", 1);
            else text += Environment.NewLine + $"extension={dll}";
        }
        File.WriteAllText(ini, text, new UTF8Encoding(false));
    }

    private async Task InstallApacheAsync(CancellationToken ct)
    {
        SetProgress(30, "Apache: بررسی وضعیت...");

        if (ApacheReady())
        {
            Log("Apache already ready; install step skipped.");
            SetProgress(55, "Apache از قبل آماده است؛ ادامه به MariaDB...");

            return;
        }

        StopApacheForMaintenance();
        EnsureApachePortAvailableWithFallback();
        SetProgress(34, "Apache: دریافت و آماده‌سازی...");
        var a = Artifact("apache");
        var zip = RequireStagedArtifact(a, ct);
        var tmp = NewTemp("apache");
        try
        {
            ZipFile.ExtractToDirectory(zip, tmp, true);
            var source = FindRootContaining(tmp, Path.Combine("bin", "httpd.exe")) ?? throw new InvalidOperationException("httpd.exe داخل بسته Apache پیدا نشد.");
            CopyDirectory(source, ApachePath());
            ConfigureApache();

            var httpd = Path.Combine(ApachePath(), "bin", "httpd.exe");
            var conf = Path.Combine(ApachePath(), "conf", "httpd.conf");
            var syntax = RunProcess(httpd, $"-t -f \"{conf}\"", $"-t -f \"{conf}\"");
            if (syntax.ExitCode != 0) throw new InvalidOperationException("Apache config معتبر نیست: " + syntax.Error + syntax.Output);

            ReinstallApacheService(httpd, conf);
            if (!WaitForPort(ApachePort(), TimeSpan.FromSeconds(30)))
                throw new InvalidOperationException($"سرویس Apache ثبت شد اما روی پورت {ApachePort()} پاسخ نداد.");
            SetProgress(55, "Apache و سرویس SoknaApache آماده شدند.");

        }
        finally { SafeDelete(tmp); }
    }

    private bool ApacheReady(bool startIfNeeded = true)
    {
        var httpd = Path.Combine(ApachePath(), "bin", "httpd.exe");
        var conf = Path.Combine(ApachePath(), "conf", "httpd.conf");
        if (!File.Exists(httpd) || !File.Exists(conf) || !ServiceExists("SoknaApache")) return false;
        var syntax = RunProcess(httpd, $"-t -f \"{conf}\"", $"-t -f \"{conf}\"", allowFailure: true);
        if (syntax.ExitCode != 0) return false;
        var modules = RunProcess(httpd, $"-M -f \"{conf}\"", $"-M -f \"{conf}\"", allowFailure: true);
        if (modules.ExitCode != 0 || !Regex.IsMatch(modules.Output + "\n" + modules.Error, @"\brewrite_module\s+\(shared\)"))
            return false;
        if (!string.Equals(ServiceStatus("SoknaApache"), "RUNNING", StringComparison.OrdinalIgnoreCase))
        {
            if (!startIfNeeded) return false;
            RunProcess("sc.exe", "start SoknaApache", "start SoknaApache", allowFailure: true);
        }
        return WaitForPort(ApachePort(), TimeSpan.FromSeconds(12));
    }

    private void StopApacheForMaintenance()
    {
        if (!ServiceExists("SoknaApache")) return;
        var status = ServiceStatus("SoknaApache");
        if (string.Equals(status, "STOPPED", StringComparison.OrdinalIgnoreCase)) return;
        Log("Stopping SoknaApache before updating PHP/Apache files.");
        RunProcess("sc.exe", "stop SoknaApache", "stop SoknaApache", allowFailure: true);
        var until = DateTime.UtcNow.AddSeconds(30);
        while (DateTime.UtcNow < until)
        {
            if (string.Equals(ServiceStatus("SoknaApache"), "STOPPED", StringComparison.OrdinalIgnoreCase))
            {
                Thread.Sleep(500);
                return;
            }
            Thread.Sleep(500);
        }
        throw new InvalidOperationException("Apache برای به‌روزرسانی فایل‌ها متوقف نشد. لطفاً چند ثانیه صبر کنید و دوباره تلاش کنید.");
    }

    private void EnsureApachePortAvailableWithFallback()
    {
        var selected = ApachePort();
        if (LocalEndpointPortPolicy.CanBindLoopback(selected, out _)) return;

        var detail = DescribePortConflict(selected);
        if (SelectedMode()!=OperationMode.Install || HasExistingWebEvidence()) throw new InvalidOperationException("پورت نصب‌شده اشغال است؛ تغییر خودکار origin در نصب موجود مجاز نیست. " + detail);
        var fallback = LocalEndpointPortPolicy.FallbackCandidates
            .FirstOrDefault(p => p != selected && LocalEndpointPortPolicy.CanBindLoopback(p, out _));

        if (fallback > 0)
        {
            var answer = MessageBox.Show(
                this,
                $"Apache نمی‌تواند روی پورت {selected} اجرا شود.\n\n{detail}\n\nپورت {fallback} آزاد است. آیا Setup از پورت {fallback} استفاده کند؟\n\nآدرس Local Web در این حالت {($"http://127.0.0.1:{fallback}/")} خواهد بود.",
                "پورت Apache در دسترس نیست",
                MessageBoxButtons.YesNo,
                MessageBoxIcon.Warning,
                MessageBoxDefaultButton.Button1,
                MessageBoxOptions.RtlReading | MessageBoxOptions.RightAlign);
            if (answer == DialogResult.Yes)
            {
                _apachePort.Value = fallback;
                Log($"Apache port changed from {selected} to {fallback} after bind preflight.");
                return;
            }
        }

        throw new InvalidOperationException(
            $"Apache نمی‌تواند روی پورت {selected} اجرا شود. {detail} " +
            "پورت Apache را آزاد کنید یا یک پورت آزاد دیگر در فیلد «پورت Apache» وارد کنید.");
    }

    private string DescribePortConflict(int port)
    {
        try
        {
            var netstat = RunProcess("netstat.exe", "-ano -p tcp", "-ano -p tcp", allowFailure: true);
            foreach (var raw in netstat.Output.Split(['\r', '\n'], StringSplitOptions.RemoveEmptyEntries))
            {
                var line = raw.Trim();
                if (!line.StartsWith("TCP", StringComparison.OrdinalIgnoreCase) || !line.Contains("LISTENING", StringComparison.OrdinalIgnoreCase))
                    continue;
                var parts = Regex.Split(line, @"\s+");
                if (parts.Length < 5) continue;
                var local = parts[1];
                if (!local.EndsWith($":{port}", StringComparison.OrdinalIgnoreCase)) continue;
                if (!int.TryParse(parts[^1], out var pid)) continue;
                var processName = "نامشخص";
                try { processName = Process.GetProcessById(pid).ProcessName; } catch { }
                if (pid == 4)
                    return $"پورت {port} در اختیار Windows HTTP.sys/System (PID 4) است؛ معمولاً IIS یا یکی از سرویس‌های وب ویندوز از آن استفاده می‌کند.";
                return $"پورت {port} توسط فرایند «{processName}» با PID {pid} استفاده می‌شود.";
            }
        }
        catch (Exception ex)
        {
            Log("Port owner diagnostic failed: " + ex.Message);
        }

        return $"Windows اجازه bind روی 127.0.0.1:{port} را نمی‌دهد. ممکن است پورت رزرو شده باشد یا یک سرویس سیستمی آن را در اختیار داشته باشد.";
    }

    private string ApacheConf() => Path.Combine(ApachePath(), "conf", "httpd.conf");
    private string ApacheExe() => Path.Combine(ApachePath(), "bin", "httpd.exe");
    private bool InstalledLocalWeb(){var w=PrerequisiteInspection.Markers(RootPath(),WebPath());return w.LockValid&&w.BindingValid&&(w.State is "installed" or "legacy" or "existing");}
    private bool HasExistingWebEvidence()=>PrerequisiteInspection.Markers(RootPath(),WebPath()).State!="new";
    private async void OpenLanDialog()
    {
        try
        {
            while(true)
            {
                var observation=PrerequisiteInspection.Inspect(RootPath());
                _refreshing=true;try{ApplyObservation(observation,false);}finally{_refreshing=false;}
                DialogResult result;
                using(var dialog=BuildLanDialog(observation,false))result=dialog.ShowDialog(this);
                if(result==DialogResult.OK)
                {
                    _lastResult="تنظیم شبکه اعمال شد؛ آزمون دستگاه دوم هنوز لازم است.";
                    RefreshInspection(false);break;
                }
                if(result!=DialogResult.Retry||!await RepairMariaOnlyAsync())break;
                // A successful DB-only repair returns directly to fresh LAN
                // management; no full infrastructure repair is requested.
            }
        }
        catch(Exception ex){ShowError(ex);}
    }

    // Reuse the accepted MariaDB transaction. No setup, PHP/Apache repair,
    // service re-registration, data initialization or firewall changes.
    private async Task<bool> RepairMariaOnlyAsync()
    {
        if(_busy||_visualTest)return false;
        var selected=RootPath();
        try
        {
            SetBusy(true,"در حال احراز مالکیت MariaDB...");
            var before=await Task.Run(()=>PrerequisiteInspection.Inspect(selected));
            var runtime=await Task.Run(()=>PrerequisiteDiagnostics.ReadRuntime(before));
            if(before.MariaRepairReason!="ready")throw new InvalidOperationException(PrerequisiteInspection.MariaRepairLabel(before.MariaRepairReason));
            if(PrerequisiteDiagnostics.Security(runtime).MariaScope!="non_loopback")
                throw new InvalidOperationException("نیاز به اصلاح شنونده متعلق به MariaDB احراز نشد. وضعیت را دوباره بررسی کنید.");
            MariaBindPolicy.VerifyRegisteredOwner(MariaPath(),Path.Combine(DataPath(),"my.ini"));
            using(var confirm=BuildMariaRepairDialog(before))
                if(confirm.ShowDialog(this)!=DialogResult.OK)return false;
            // Revalidate after the operator's confirmation, under the same
            // existing exclusive infrastructure-operation lock.
            using var mutationLease=PrerequisiteMutationScope.Acquire("prerequisites-maria-repair");
            using var guard=LanAccess.Lock(InfraPath());
            RetainedServiceRecovery.RequireNoPending(RootPath());
            var now=PrerequisiteInspection.Inspect(selected);
            if(!PrerequisiteInspection.Same(selected,RootPath())||now.MariaRepairReason!="ready"||
               !PrerequisiteInspection.Same(before.Maria.Executable,now.Maria.Executable)||
               !PrerequisiteInspection.Same(before.Maria.Config,now.Maria.Config)||
               !PrerequisiteInspection.Same(before.ActualData,now.ActualData))
                throw new InvalidOperationException("مالکیت یا مسیر MariaDB تغییر کرده است؛ هیچ اصلاحی اعمال نشد.");
            if(PrerequisiteDiagnostics.Security(PrerequisiteDiagnostics.ReadRuntime(now)).MariaScope!="non_loopback")
                throw new InvalidOperationException("وضعیت شنونده تغییر کرده است؛ دوباره بررسی کنید.");
            EnsureMariaLoopback();
            _lastResult="MariaDB فقط روی localhost پاسخ می‌دهد؛ PHP، Apache و سیاست فایروال تغییر نکردند.";
            var after=PrerequisiteInspection.Inspect(selected);
            ApplyObservation(after,false);
            ApplyRuntime(PrerequisiteDiagnostics.ReadRuntime(after),after);
            ShowNotice("اصلاح محدود MariaDB انجام شد",_lastResult,false);
            return true;
        }
        catch(Exception ex){ShowError(ex);return false;}
        finally{SetBusy(false,"آماده");}
    }

    private void ValidateApacheCandidate(string httpd, ApacheLanFiles candidate)
    {
        candidate.Validate(tmp=>{
            var result = RunProcess(httpd, $"-t -f \"{tmp}\"", $"-t -f \"{tmp}\"", allowFailure: true);
            if (result.ExitCode != 0) throw new InvalidOperationException("Apache config validation failed: " + TrimLog(result.Error + result.Output));
        });
    }

    private void StartApacheAt(ApacheScm scm,string root,int port,LanPolicy expected,bool verifyWeb=false)
    {
        scm.Start();
        if (!WaitForPort(port, TimeSpan.FromSeconds(30)) ||
            scm.Read("VERIFY_RUNNING").State!=ApacheScm.Running)
            throw new InvalidOperationException("Apache روی پورت واقعی localhost پاسخ نداد.");
        var listeners = System.Net.NetworkInformation.IPGlobalProperties.GetIPGlobalProperties().GetActiveTcpListeners().Where(x => x.Port == port).ToArray();
        if (expected.Enabled != listeners.Any(x => x.Address.Equals(IPAddress.Any)) ||
            (!expected.Enabled && listeners.Any(x => !IPAddress.IsLoopback(x.Address))))
            throw new InvalidOperationException("شنونده واقعی Apache با سیاست شبکه تطبیق ندارد.");
        if (expected.Enabled)
        {
            var current=PrerequisiteInspection.Inspect(root);
            if(!current.CanEnableLan||PrerequisiteDiagnostics.ServiceHealth(PrerequisiteDiagnostics.ReadRuntime(current),"SoknaApache",port)!="در حال اجرا")
                throw new InvalidOperationException("مالکیت شنونده و هویت Web پس از راه‌اندازی احراز نشد.");
            var ips = PrerequisiteDiagnostics.Network(PrerequisiteDiagnostics.ReadRuntime(current),port)
                .Where(a=>a.Candidate&&a.Subnet==expected.Network&&a.Category==expected.Profile).Select(a=>a.Address).ToArray();
            if (ips.Length == 0) throw new InvalidOperationException("IP شبکه انتخاب‌شده دیگر موجود نیست.");
            var version=PrerequisiteInspection.Markers(root,Path.Combine(root,"Web")).WebVersion;
            if(verifyWeb&&(string.IsNullOrWhiteSpace(version)||!VerifyLoginSurface($"http://127.0.0.1:{port}/",version)||!ips.Any(ip=>VerifyLoginSurface($"http://{ip}:{port}/",version))))
                throw new InvalidOperationException("صفحه ورود معتبر و منابع ضروری Web از آدرس محلی و شبکه پاسخ ندادند؛ تنظیم بازگردانده می‌شود.");
        }
    }

    private static void VerifyLanDatabaseIsolation(InstallObservation x)
    {
        // Unlike repair, LAN changes do not write the DB config or data.
        // Confirm exact selected service ownership and the live loopback
        // listener; a historical data/config location is not a veto.
        if(!x.MariaLanOwner||x.Maria.Executable==null||!MariaBindPolicy.Isolated(x.Maria.Executable))
            throw new InvalidOperationException("مالکیت یا محدودسازی واقعی شنونده MariaDB احراز نشد. در صورت نیاز اصلاح مستقل پایگاه داده را اجرا کنید.");
    }

    // Only the existing Apache service and our own firewall rules are affected.
    // Always install a safe loopback configuration before changing rules.
    private sealed class LanOperationReceipt
    {
        public DateTime StartedUtc {get;init;}=DateTime.UtcNow;
        public string Stage {get;set;}="preflight";
        public string? PrimaryStage {get;set;}
        public string? PrimaryCode {get;set;}
        public int? PrimaryNativeError {get;set;}
        public string Rollback {get;set;}="not_required";
        public string? RollbackCode {get;set;}
        public int? RollbackNativeError {get;set;}
        public string Result {get;set;}="in_progress";
        public List<ApacheScm.Observation> ServiceEvents {get;init;}=new();
    }
    private LanOperationReceipt? _lastLanOperation;
    private static string FailureCode(Exception e)=>e is ApacheScm.Failure f?f.Code:e.GetType().Name;
    private static string LanReceiptPath(string root)
    {
        string key=Convert.ToHexString(SHA256.HashData(Encoding.UTF8.GetBytes(Path.GetFullPath(root).ToUpperInvariant()))).ToLowerInvariant();
        return Path.Combine(Environment.GetFolderPath(Environment.SpecialFolder.CommonApplicationData),"SOKNA","Prerequisites","lan-operation-"+key+".json");
    }
    private static LanOperationReceipt? ReadLanReceipt(string root)
    {
        try{
            string path=LanReceiptPath(root);
            if(!File.Exists(path)||PrerequisiteInspection.IsReparsePath(path)||new FileInfo(path).Length>256*1024)return null;
            return JsonSerializer.Deserialize<LanOperationReceipt>(File.ReadAllText(path));
        }catch{return null;}
    }
    private static void SaveLanReceipt(string root,LanOperationReceipt receipt)
    {
        try{
            string path=LanReceiptPath(root);
            Directory.CreateDirectory(Path.GetDirectoryName(path)!);
            if(PrerequisiteInspection.IsReparsePath(path))return;
            LanAccess.WriteAtomic(path,JsonSerializer.SerializeToUtf8Bytes(receipt));
        }catch{} // support retains in-session receipt if persistence fails
    }
    private void ApplyLanPolicy(LanPolicy requested,bool persist)
    {
        int port=ExecuteLanPolicy(RootPath(),requested,persist,null);
        if(_workerInputs.Value is { } frozen)_workerInputs.Value=frozen with{Port=port};
        if(InvokeRequired)Invoke(new Action(()=>_apachePort.Value=port));else _apachePort.Value=port;
    }
    private async Task ApplyLanPolicyAsync(string root,LanPolicy requested,IProgress<string> progress)
    {
        _apachePort.Value=await Task.Run(()=>ExecuteLanPolicy(root,requested,true,progress.Report));
    }
    private int ExecuteLanPolicy(string root,LanPolicy requested,bool persist,Action<string>? progress)
    {
        var receipt=new LanOperationReceipt();_lastLanOperation=receipt;
        void Stage(string code,string message){receipt.Stage=code;progress?.Invoke(message);}
        void Record(ApacheScm.Observation o){if(receipt.ServiceEvents.Count<1000)receipt.ServiceEvents.Add(o);}
        void Primary(Exception e){receipt.PrimaryStage??=receipt.Stage;receipt.PrimaryCode??=FailureCode(e);receipt.PrimaryNativeError??=(e as ApacheScm.Failure)?.NativeError;}
        try{
            int port=ApplyLanPolicyCore(root,requested,persist,Stage,Record,Primary,receipt);
            receipt.Result="success";return port;
        }catch(Exception e){Primary(e);receipt.Result="failure";throw;}
        finally{SaveLanReceipt(root,receipt);}
    }
    private int ApplyLanPolicyCore(string root,LanPolicy requested,bool persist,Action<string,string> stage,Action<ApacheScm.Observation> record,Action<Exception> primary,LanOperationReceipt receipt)
    {
        stage("preflight","۱. بررسی هویت نصب و شرایط شبکه");
        requested = LanAccess.Validate(requested);
        var observed=PrerequisiteInspection.Inspect(root);
        if(observed.ApacheLanReason!="ready"||observed.DocumentRoot==null)
            throw new InvalidOperationException(PrerequisiteInspection.LanReason(observed));
        if(requested.Enabled)
        {
            if(!observed.CanEnableLan)throw new InvalidOperationException(PrerequisiteInspection.LanReason(observed));
            VerifyLanDatabaseIsolation(observed);
            var runtime=PrerequisiteDiagnostics.ReadRuntime(observed);
            if(!PrerequisiteDiagnostics.Security(runtime).CanConsiderLan||!PrerequisiteDiagnostics.PolicyAdapterPresent(runtime,observed.ActualPort,requested))
                throw new InvalidOperationException("پروفایل و زیرشبکه انتخابی، سیاست ورودی یا محدودسازی MariaDB احراز نشد؛ هیچ تنظیمی تغییر نکرد.");
            if(PrerequisiteDiagnostics.ServiceHealth(runtime,"SoknaApache",observed.ActualPort)!="در حال اجرا")
                throw new InvalidOperationException("مالکیت شنونده فعال Apache احراز نشد؛ هیچ تنظیمی تغییر نکرد.");
            // An old binding version is not a security veto by itself.
            // Verify the live canonical login, actual build and assets before
            // any network exposure or service interruption.
            if(string.IsNullOrWhiteSpace(observed.Web.WebVersion)||!VerifyLoginSurface($"http://127.0.0.1:{observed.ActualPort}/",observed.Web.WebVersion))
                throw new InvalidOperationException("صفحه ورود محلی یا هویت ساخت و منابع آن تأیید نشد؛ شبکه تغییر نکرد.");
        }
        var conf=Path.Combine(root,"Infrastructure","Apache","conf","httpd.conf");var httpd=Path.Combine(root,"Infrastructure","Apache","bin","httpd.exe");
        var webPublic=observed.DocumentRoot;
        LanAccess.VerifyServiceOwner(httpd, conf);
        var original=ApacheLanFiles.Read(conf);
        var before=(original.Port,original.Enabled);
         LanPolicy previous;
        try{previous=LanAccess.Load(Path.Combine(root,"Infrastructure"));}
        catch when(!requested.Enabled){previous=LanPolicy.Off;}
        if (before.Enabled && !original.MatchesPolicy(previous) && requested.Enabled)
            throw new InvalidOperationException("هویت سیاست شبکه قبلی نامشخص است؛ ابتدا شبکه را غیرفعال کنید.");
        using var scm=new ApacheScm("SoknaApache",record);
        var wasRunning=scm.Read("ORIGINAL_STATE").State==ApacheScm.Running;
        stage("validate_config","۲. بررسی و اعتبارسنجی تنظیم Apache");
        var safe=original.Render(webPublic,LanPolicy.Off);
        var target=original.Render(webPublic,requested);
        ValidateApacheCandidate(httpd,safe);
        ValidateApacheCandidate(httpd,target);
        var rechecked=PrerequisiteInspection.Inspect(root);
        if(rechecked.ApacheLanReason!="ready"||!PrerequisiteInspection.Same(observed.DocumentRoot,rechecked.DocumentRoot)||
           rechecked.ActualPort!=observed.ActualPort||!original.MatchesDisk()||
           (requested.Enabled&&(!rechecked.CanEnableLan||!PrerequisiteInspection.Same(observed.ResolvedWebRoot,rechecked.ResolvedWebRoot)||
             rechecked.Web.WebVersion!=observed.Web.WebVersion)))
            throw new InvalidOperationException("مسیر، مقصد Web یا تنظیم فعال تغییر کرده است؛ عملیات انجام نشد.");
        var suffix = ".sokna-lan-backup-" + DateTime.UtcNow.ToString("yyyyMMdd-HHmmssfff") + "-" + Guid.NewGuid().ToString("N");
        original.Backup(suffix);
        var statePath=LanAccess.StatePath(Path.Combine(root,"Infrastructure")); var oldState=File.Exists(statePath)?File.ReadAllBytes(statePath):null;
        if(oldState != null) File.WriteAllBytes(statePath+suffix,oldState);
        bool mutationStarted=false;
        try
        {
            stage("stop_apache","۳. توقف Apache و بررسی بسته‌شدن شنونده");
            scm.Stop();scm.ProveStopped(httpd,before.Port);
            if(!original.MatchesDisk())
                throw new InvalidOperationException("پیکربندی Apache هم‌زمان تغییر کرد؛ فایل‌ها تغییر نکردند.");
            stage("safe_config","۴. ثبت تنظیم محلی امن");
            mutationStarted=true;
            safe.Write();
            if(!safe.MatchesDisk())throw new InvalidOperationException("بازخوانی پیکربندی محلی Apache ناموفق بود.");
            scm.ProveStopped(httpd,before.Port);
            stage("owned_rules","۵. بررسی قواعد اختصاصی شبکه");
            LanAccess.Firewall(httpd,before.Port,requested);
            if(requested.Enabled)
            {
                var ready=PrerequisiteInspection.Inspect(root);
                if(!ready.CanEnableLan||!PrerequisiteInspection.Same(ready.ResolvedWebRoot,observed.ResolvedWebRoot)||
                   ready.Web.WebVersion!=observed.Web.WebVersion)
                    throw new InvalidOperationException("مقصد یا هویت Web هنگام عملیات تغییر کرد؛ بازگشت لازم است.");
                VerifyLanDatabaseIsolation(ready);
            }
            stage("write_target","۶. ثبت تنظیم نهایی شبکه");
            scm.ProveStopped(httpd,before.Port);
            target.Write();
            if(!target.MatchesDisk())throw new InvalidOperationException("بازخوانی پیکربندی نهایی Apache ناموفق بود.");
            stage("start_apache","۷. راه‌اندازی Apache و بررسی صفحه ورود");
            StartApacheAt(scm,root,before.Port,requested,verifyWeb:requested.Enabled);
            stage("verify","۸. بررسی نهایی هویت Web و پایگاه داده");
            if(requested.Enabled)
            {
                var actual=PrerequisiteInspection.Inspect(root);
                if(!actual.CanEnableLan||!PrerequisiteInspection.Same(actual.ResolvedWebRoot,observed.ResolvedWebRoot)||actual.Web.WebVersion!=observed.Web.WebVersion)
                    throw new InvalidOperationException("مقصد Web پس از راه‌اندازی تغییر کرد؛ بازگشت لازم است.");
                VerifyLanDatabaseIsolation(actual);
                var finalRuntime=PrerequisiteDiagnostics.ReadRuntime(actual);
                if(!PrerequisiteDiagnostics.Security(finalRuntime).CanConsiderLan||!PrerequisiteDiagnostics.PolicyAdapterPresent(finalRuntime,actual.ActualPort,requested))
                    throw new InvalidOperationException("پروفایل و حفاظت شبکه پس از راه‌اندازی احراز نشد؛ بازگشت لازم است.");
            }
            if (persist) LanAccess.Save(Path.Combine(root,"Infrastructure"),requested);
            Log($"LAN policy applied. Enabled={requested.Enabled}; Port={before.Port}; Network={requested.Network}");
            return before.Port;
        }
        catch(Exception failure)
        {
            primary(failure);
            // No config or owned firewall rule was changed before a proven
            // stop. Preserve the original failure; do not retry stopping.
            if(!mutationStarted)
            {
                receipt.Rollback="not_required_no_mutation";
                try{
                    var state=scm.Read("FAILURE_NO_MUTATION");
                    if(wasRunning&&state.State==ApacheScm.Stopped&&original.MatchesDisk()){
                        stage("restore_original_service","بازگرداندن سرویس با تنظیم قبلی");
                        scm.ProveStopped(httpd,before.Port);scm.Start();receipt.Rollback="original_service_restarted_no_mutation";
                    }
                    else if(wasRunning&&state.State!=ApacheScm.Running)receipt.Rollback="service_transition_unresolved_no_mutation";
                }catch(Exception recovery){receipt.Rollback="service_recovery_failed_no_mutation";receipt.RollbackCode=FailureCode(recovery);receipt.RollbackNativeError=(recovery as ApacheScm.Failure)?.NativeError;}
                throw new InvalidOperationException("تنظیم شبکه تغییر نکرد. علت اصلی: "+failure.Message,failure);
            }
            try
            {
                stage("rollback_stop","بازگشت: احراز توقف Apache");
                // Stop only if the service has actually restarted.
                if(scm.Read("ROLLBACK_STATE").State!=ApacheScm.Stopped)scm.Stop();
                scm.ProveStopped(httpd,before.Port);
                stage("rollback_safe","بازگشت: ثبت تنظیم محلی امن");
                safe.Write();
                if(!safe.MatchesDisk())throw new InvalidOperationException("rollback config readback failed");
                // Always recover loopback on a failed LAN transaction.
                // This avoids restoring a stale exposed policy.
                LanAccess.Save(Path.Combine(root,"Infrastructure"),LanPolicy.Off);
                try{LanAccess.Firewall(httpd,before.Port,LanPolicy.Off);}
                catch(Exception rules){receipt.RollbackCode=FailureCode(rules);receipt.RollbackNativeError=(rules as ApacheScm.Failure)?.NativeError;}
                if(wasRunning)StartApacheAt(scm,root,before.Port,LanPolicy.Off);
                receipt.Rollback=receipt.RollbackCode==null?"loopback_restored":"loopback_restored_rules_review";
                Log("LAN change failed; loopback configuration restored.");
            }
            catch(Exception rollback)
            {
                receipt.Rollback="failed";receipt.RollbackCode=FailureCode(rollback);receipt.RollbackNativeError=(rollback as ApacheScm.Failure)?.NativeError;
                // Never issue a third stop or write while ownership/stop
                // is uncertain. Exact original configuration backups remain.
                throw new InvalidOperationException("علت اصلی: "+failure.Message+"؛ بازگشت کامل احراز نشد: "+rollback.Message,failure);
            }
            throw new InvalidOperationException("علت اصلی: "+failure.Message+"؛ تنظیم محلی بازگردانده شد.",failure);
        }
    }

    private void PrepareLanForInfrastructure(LanPolicy saved)
    {
        var conf=ApacheConf();
        if (!File.Exists(conf)) return;
        var text=File.ReadAllText(conf,Encoding.UTF8);
        // Old installations stay unchanged; 109 owns only its managed LAN
        // policy and does not change legacy/custom third-party listeners.
        if (!saved.Enabled && !text.Contains("# BEGIN SOKNA LAN ACCESS",StringComparison.Ordinal)&&!ApacheLanFiles.HasManagedInclude(text))
        {
            var legacy = Regex.Match(text,@"(?im)^[ \t]*Listen[ \t]+127\.0\.0\.1:([0-9]+)[ \t]*\r?$");
            if (HasExistingWebEvidence() && legacy.Success && int.TryParse(legacy.Groups[1].Value,out int port) && port!=ApachePort())
                throw new InvalidOperationException("تغییر پورت نصب موجود از مسیر LAN انجام نمی‌شود؛ پورت ثبت‌شده را حفظ کنید.");
            return;
        }
        var current=ApacheLanFiles.Read(conf);
        if (HasExistingWebEvidence() && current.Port!=ApachePort())
            throw new InvalidOperationException("پورت نصب موجود از قرارداد Local جدا نیست؛ تغییر پورت ضمن تعمیر مجاز نیست.");
        if (!current.Enabled) return;
        if(ServiceExists("SoknaApache"))
            ApplyLanPolicy(LanPolicy.Off,persist:false);
        else
        {
            // Recover after reinstall: close old wildcard config before any
            // service registration/start; restore approved policy at the end.
            var safe=current.Render(current.DocumentRoot??WebPublicPath(),LanPolicy.Off);
            if(File.Exists(ApacheExe())) ValidateApacheCandidate(ApacheExe(),safe);
            current.Backup(".sokna-lan-backup-"+Guid.NewGuid().ToString("N"));
            safe.Write();
            LanAccess.Firewall(ApacheExe(),current.Port,LanPolicy.Off);
        }
    }

    private void ConfigureApache()
    {
        var conf = Path.Combine(ApachePath(), "conf", "httpd.conf");
        if (!File.Exists(conf)) throw new InvalidOperationException("httpd.conf پیدا نشد.");
        BackupFile(conf);

        var a = Slash(ApachePath());
        var p = Slash(PhpPath());
        var w = Slash(WebPublicPath());
        var text = File.ReadAllText(conf, Encoding.UTF8);
        text = Regex.Replace(text, "(?im)^\\s*Define\\s+SRVROOT\\s+\\\".*?\\\"\\s*$", $"Define SRVROOT \"{a}\"");
        text = new Regex(@"(?im)^\s*Listen\s+.*$").Replace(text, $"Listen 127.0.0.1:{ApachePort()}", 1);
        text = new Regex("(?im)^\\s*DocumentRoot\\s+\\\".*?\\\"\\s*$").Replace(text, $"DocumentRoot \"{w}\"", 1);
        text = Regex.Replace(text, @"(?is)\r?\n# BEGIN SOKNA MANAGED.*?# END SOKNA MANAGED\r?\n?", Environment.NewLine);
        // The exact Local Web .htaccess uses RewriteEngine unconditionally.
        // Apache Lounge ships mod_rewrite but leaves its LoadModule commented.
        // Enable the vendor module exactly once, retaining all other directives.
        if (!File.Exists(Path.Combine(ApachePath(), "modules", "mod_rewrite.so")))
            throw new InvalidOperationException("Apache mod_rewrite module is missing.");
        var rewrite = new Regex(@"(?im)^[ \t]*#[ \t]*LoadModule[ \t]+rewrite_module[ \t]+modules/mod_rewrite\.so[ \t]*\r?$");
        if (!Regex.IsMatch(text, @"(?im)^[ \t]*LoadModule[ \t]+rewrite_module[ \t]+"))
        {
            if (rewrite.IsMatch(text)) text = rewrite.Replace(text, "LoadModule rewrite_module modules/mod_rewrite.so", 1);
            else text += Environment.NewLine + "LoadModule rewrite_module modules/mod_rewrite.so" + Environment.NewLine;
        }
        text += $"""
# BEGIN SOKNA MANAGED
ServerName 127.0.0.1:{ApachePort()}
LoadModule php_module "{p}/php8apache2_4.dll"
PHPIniDir "{p}"
<FilesMatch \.php$>
    SetHandler application/x-httpd-php
</FilesMatch>
<Directory "{w}">
    Options Indexes FollowSymLinks
    AllowOverride All
    Require all granted
</Directory>
DirectoryIndex index.php index.html
# END SOKNA MANAGED

""";
        File.WriteAllText(conf, text, new UTF8Encoding(false));
    }

    private void ReinstallApacheService(string httpd, string conf)
    {
        if (ServiceExists("SoknaApache"))
        {
            RunProcess("sc.exe", "stop SoknaApache", "stop SoknaApache", allowFailure: true);
            RunProcess(httpd, "-k uninstall -n \"SoknaApache\"", "-k uninstall -n \"SoknaApache\"", allowFailure: true);
        }
        var install = RunProcess(httpd, $"-k install -n \"SoknaApache\" -f \"{conf}\"", $"-k install -n \"SoknaApache\" -f \"{conf}\"", allowFailure: true);
        if (install.ExitCode != 0 && !ServiceExists("SoknaApache"))
            throw new InvalidOperationException("ثبت سرویس Apache ناموفق بود: " + install.Error + install.Output);
        if (install.ExitCode != 0)
            Log("Apache service exists but httpd -k install returned a non-zero config/start preflight result: " + TrimLog(install.Error + " " + install.Output));
        RunProcess("sc.exe", "config SoknaApache start= auto", "config SoknaApache start= auto", allowFailure: true);
        var start = RunProcess("sc.exe", "start SoknaApache", "start SoknaApache", allowFailure: true);
        if (start.ExitCode != 0 && !string.Equals(ServiceStatus("SoknaApache"), "RUNNING", StringComparison.OrdinalIgnoreCase))
            throw new InvalidOperationException($"سرویس Apache ثبت شد اما شروع نشد. پورت انتخاب‌شده: {ApachePort()}. جزئیات: {TrimLog(start.Error + " " + start.Output)}");
    }

    private async Task InstallMariaAsync(OperationMode mode, CancellationToken ct)
    {
        SetProgress(60, "MariaDB: آماده‌سازی binary...");

        await EnsureMariaBinariesAsync(ct);
        var initialized = MariaDataInitialized();

        if (!initialized)
        {
            if (mode != OperationMode.Install)
                throw new InvalidOperationException("Data قبلی MariaDB پیدا نشد. برای ساخت دیتای جدید، حالت «نصب جدید» را انتخاب کنید.");
            Directory.CreateDirectory(DataPath());
            var init = FindMariaInstallDb() ?? throw new InvalidOperationException("mariadb-install-db.exe پیدا نشد.");
            // The vendor Windows initializer creates my.ini; provide the
            // existing contract's bind setting before any service can start.
            var templateDir = NewTemp("mariadb-loopback");
            try
            {
                var template = Path.Combine(templateDir, "my.ini");
                File.WriteAllText(template, "[mysqld]\r\nbind-address=127.0.0.1\r\n", new UTF8Encoding(false));
                var args = $"--datadir=\"{DataPath()}\" --service=SoknaMariaDB --password=\"{OperationPassword()}\" --port=3306 --config=\"{template}\" --silent";
                var safe = $"--datadir=\"{DataPath()}\" --service=SoknaMariaDB --password=<redacted> --port=3306 --config=\"{template}\" --silent";
                var r = RunProcess(init, args, safe, timeoutMs: 180000);
                if (r.ExitCode != 0) throw new InvalidOperationException("Initialize اولیه MariaDB ناموفق بود: " + r.Error + r.Output);
            }
            finally { SafeDelete(templateDir); }
            Log("MariaDB data initialized once.");
        }
        else
        {
            Log("Existing MariaDB data detected; initialization skipped.");
            if (ServiceExists("SoknaMariaDB")) MariaBindPolicy.VerifyRegisteredOwner(MariaPath(), Path.Combine(DataPath(), "my.ini"));
            EnsureMariaConfigForExistingData();
            RegisterExistingMariaServiceIfNeeded();
        }

        EnsureMariaLoopback();
        RunProcess("sc.exe", "config SoknaMariaDB start= auto", "config SoknaMariaDB start= auto", allowFailure: true);
        SetProgress(82, "MariaDB آماده شد؛ Data موجود حفظ شده است.");

    }

    private void VerifyMariaLoopback()
    {
        var server = MariaBindPolicy.VerifyRegisteredOwner(MariaPath(), Path.Combine(DataPath(), "my.ini"));
        if (!MariaBindPolicy.Isolated(server))
            throw new InvalidOperationException("MariaDB باید فقط از localhost روی پورت 3306 در دسترس باشد. در مدیریت شبکه، پس از احراز مالکیت، اصلاح محدود MariaDB را اجرا کنید.");
    }

    private void StopOwnedMaria(string server)
    {
        if (!string.Equals(MariaBindPolicy.VerifyRegisteredOwner(MariaPath(), Path.Combine(DataPath(), "my.ini")),server,StringComparison.OrdinalIgnoreCase))
            throw new InvalidOperationException("MariaDB service owner changed during repair.");
        if (string.Equals(ServiceStatus("SoknaMariaDB"), "STOPPED", StringComparison.OrdinalIgnoreCase)) return;
        // A graceful SCM stop only; never kill the database process.
        RunProcess("sc.exe", "stop SoknaMariaDB", "stop SoknaMariaDB", allowFailure: true);
        var until=DateTime.UtcNow.AddSeconds(90);
        while(DateTime.UtcNow<until)
        {
            if(string.Equals(ServiceStatus("SoknaMariaDB"),"STOPPED",StringComparison.OrdinalIgnoreCase)) return;
            Thread.Sleep(500);
        }
        throw new InvalidOperationException("توقف ایمن MariaDB ناموفق بود؛ تنظیمات تغییر نکرد.");
    }

    private void EnsureMariaLoopback()
    {
        var ini=Path.Combine(DataPath(),"my.ini");
        var server=MariaBindPolicy.VerifyRegisteredOwner(MariaPath(),ini);
        var original=File.ReadAllBytes(ini);
        var candidate=MariaBindPolicy.Render(original);
        var running=string.Equals(ServiceStatus("SoknaMariaDB"),"RUNNING",StringComparison.OrdinalIgnoreCase);
        var wasIsolated=running && MariaBindPolicy.Isolated(server);
        if (original.SequenceEqual(candidate) && wasIsolated) return;
        var temp=ini+".sokna-bind-"+Guid.NewGuid().ToString("N")+".tmp";
        var backup=ini+".sokna-bind-backup-"+DateTime.UtcNow.ToString("yyyyMMdd-HHmmssfff")+"-"+Guid.NewGuid().ToString("N");
        bool replaced=false, startedHere=false;
        try
        {
            // Validate effective vendor defaults before stopping the service.
            // Never print defaults (they may contain credentials).
            File.WriteAllBytes(temp,candidate);
            MariaBindPolicy.VerifyDefaults(server,temp);
            if(running) StopOwnedMaria(server);
            else if(!string.Equals(ServiceStatus("SoknaMariaDB"),"STOPPED",StringComparison.OrdinalIgnoreCase))
                throw new InvalidOperationException("وضعیت MariaDB پایدار نیست؛ تنظیمات تغییر نکرد.");
            if(!original.SequenceEqual(File.ReadAllBytes(ini)))
                throw new InvalidOperationException("تنظیمات MariaDB هم‌زمان تغییر کرده است؛ تعمیر متوقف شد.");
            if(!original.SequenceEqual(candidate))
            {
                // Atomic replacement preserves destination ACL; the original
                // exact config is backed up beside the owned my.ini.
                File.Replace(temp,ini,backup);
                replaced=true;
            }
            startedHere=true;
            RunProcess("sc.exe","start SoknaMariaDB","start SoknaMariaDB",allowFailure:true);
            if(!WaitForPort(3306,TimeSpan.FromSeconds(45)))
                throw new InvalidOperationException("MariaDB پس از اصلاح روی localhost پاسخ نداد.");
            VerifyMariaLoopback();
            Log("MariaDB loopback binding verified; existing data, accounts and service registration retained.");
        }
        catch(Exception failure)
        {
            if(replaced)
            {
                try
                {
                    StopOwnedMaria(server);
                    LanAccess.WriteAtomic(ini,original);
                    if(!original.SequenceEqual(File.ReadAllBytes(ini)))throw new InvalidOperationException("MariaDB configuration rollback readback mismatch.");
                    // Do not automatically restart a previously non-isolated
                    // listener. Restore exact config and retain backup, but
                    // leave the service stopped and report explicit failure.
                    if(wasIsolated)
                    {
                        RunProcess("sc.exe","start SoknaMariaDB","start SoknaMariaDB",allowFailure:true);
                        if(!WaitForPort(3306,TimeSpan.FromSeconds(45)))throw new InvalidOperationException("MariaDB rollback startup failed.");
                        VerifyMariaLoopback();
                    }
                }
                catch(Exception rollback)
                {throw new InvalidOperationException("بازگشت کامل تنظیم MariaDB ناموفق بود. پشتیبان تنظیمات حفظ شد؛ از عملیات دیگر خودداری کنید.",new AggregateException(failure,rollback));}
            }
            else if(startedHere && !wasIsolated)
            {
                // A failed new startup must not leave an unverified listener.
                // Do not stop a previously running DB on preflight failure.
                try { StopOwnedMaria(server); }
                catch(Exception stopFailure) { throw new InvalidOperationException("MariaDB isolation not established and graceful stop failed.",new AggregateException(failure,stopFailure)); }
            }
            throw new InvalidOperationException("اصلاح محدود MariaDB موفق نشد. راه‌اندازی مجدد ناامن خودکار انجام نمی‌شود.",failure);
        }
        finally { if(File.Exists(temp))File.Delete(temp); }
    }

    private async Task EnsureMariaBinariesAsync(CancellationToken ct)
    {
        if (FindMariaServer() is not null)
        {
            Log("MariaDB binaries already present; MSI binary install skipped.");
            return;
        }

        var a = Artifact("mariadb");
        var msi = RequireStagedArtifact(a, ct);
        Directory.CreateDirectory(MariaPath());
        var msiLog = Path.Combine(LogsPath(), $"mariadb-msi-{DateTime.Now:yyyyMMdd-HHmmss}.log");
        var args = $"/i \"{msi}\" INSTALLDIR=\"{MariaPath()}\" ADDLOCAL=MYSQLSERVER,Client,SharedLibraries REMOVE=DBInstance,DEVEL,HeidiSQL /qn /norestart /l*v \"{msiLog}\"";
        var r = RunProcess("msiexec.exe", args, args, timeoutMs: 600000);
        if (r.ExitCode is not (0 or 3010))
            throw new InvalidOperationException($"نصب binary ماریا‌دی‌بی ناموفق بود (Exit {r.ExitCode}). لاگ MSI: {msiLog}");
        if (FindMariaServer() is null) throw new InvalidOperationException("MariaDB MSI پایان یافت ولی mariadbd.exe در مسیر انتخاب‌شده پیدا نشد.");
    }

    private void EnsureMariaConfigForExistingData()
    {
        var ini = Path.Combine(DataPath(), "my.ini");
        if (File.Exists(ini)) return;
        var server = FindMariaServer() ?? throw new InvalidOperationException("mariadbd.exe پیدا نشد.");
        var baseDir = Directory.GetParent(Path.GetDirectoryName(server)!)!.FullName;
        var log = Slash(Path.Combine(LogsPath(), "mariadb-error.log"));
        var text = $"[mysqld]\r\nbasedir={Slash(baseDir)}\r\ndatadir={Slash(DataPath())}\r\nport=3306\r\nbind-address=127.0.0.1\r\ncharacter-set-server=utf8mb4\r\ncollation-server=utf8mb4_unicode_ci\r\nlog-error={log}\r\n";
        File.WriteAllText(ini, text, new UTF8Encoding(false));
    }

    private void RegisterExistingMariaServiceIfNeeded()
    {
        if (ServiceExists("SoknaMariaDB")) return;
        var server = FindMariaServer() ?? throw new InvalidOperationException("mariadbd.exe پیدا نشد.");
        var ini = Path.Combine(DataPath(), "my.ini");
        // MariaDB 11.4 Windows winmain.cc dispatches service installation only when argv[1] is --install.
        // Never initialize existing data: the already-owned my.ini is retained.
        var r = RunProcess(server, $"--install SoknaMariaDB --defaults-file=\"{ini}\"", $"--install SoknaMariaDB --defaults-file=\"{ini}\"");
        if (r.ExitCode != 0) throw new InvalidOperationException("ثبت مجدد سرویس MariaDB ناموفق بود: " + r.Error + r.Output);
        Log("Existing MariaDB data reattached to Windows service without reinitialization.");
    }

    private async Task ValidateHealthAsync(CancellationToken ct)
    {
        SetProgress(86, "Health check نهایی...");
        await Task.Delay(1500, ct);

        var php = RunProcess(Path.Combine(PhpPath(), "php.exe"), "-m", "-m");
        if (php.ExitCode != 0) throw new InvalidOperationException("PHP health check ناموفق بود.");
        foreach (var ext in new[] { "pdo_mysql", "fileinfo", "openssl", "sodium", "mbstring", "zip" })
            if (!php.Output.Split('\n').Any(x => string.Equals(x.Trim(), ext, StringComparison.OrdinalIgnoreCase)))
                throw new InvalidOperationException($"PHP extension آماده نیست: {ext}");

        if (!ServiceExists("SoknaApache")) throw new InvalidOperationException("سرویس SoknaApache ثبت نشده است.");
        if (!ServiceExists("SoknaMariaDB")) throw new InvalidOperationException("سرویس SoknaMariaDB ثبت نشده است.");

        var until = DateTime.UtcNow.AddSeconds(30);
        while (DateTime.UtcNow < until && (!TcpOpen(ApachePort()) || !TcpOpen(3306)))
        {
            await Task.Delay(1000, ct);
        }
        if (!TcpOpen(ApachePort())) throw new InvalidOperationException($"Apache روی 127.0.0.1:{ApachePort()} پاسخ نمی‌دهد. از «باز کردن لاگ‌ها» استفاده کنید.");
        if (!TcpOpen(3306)) throw new InvalidOperationException("MariaDB روی 127.0.0.1:3306 پاسخ نمی‌دهد. از «باز کردن لاگ‌ها» استفاده کنید.");
        VerifyMariaLoopback();

        SetProgress(96, "Health check موفق بود.");
    }

    private void WriteState(OperationMode mode)
    {
        var state = new
        {
            format = "sokna-infrastructure-state-v1",
            schema_version = 1,
            updated_at_utc = DateTime.UtcNow,
            last_operation = mode.ToString().ToLowerInvariant(),
            root = RootPath(),
            paths = new { infrastructure = InfraPath(), php = PhpPath(), apache = ApachePath(), mariadb = MariaPath(), mariadb_data = DataPath(), local_web_root = WebPath(), apache_document_root = WebPublicPath(), logs = LogsPath() },
            services = new { apache = "SoknaApache", mariadb = "SoknaMariaDB" },
            endpoints = new
            {
                local_web = new { scheme = "http", host = "127.0.0.1", port = ApachePort(), base_url = LocalWebUrl(), origin = LocalWebUrl().TrimEnd('/') },
                mariadb = "127.0.0.1:3306"
            },
            safeguards = new { local_web_payload_managed = false, sokna_database_managed = false, existing_mariadb_data_reinitialized = false }
        };
        File.WriteAllText(StatePath(), JsonSerializer.Serialize(state, new JsonSerializerOptions { WriteIndented = true }), new UTF8Encoding(false));
    }

    private LockedArtifact Artifact(string dependency) =>
        _lock.Artifacts.Single(x => string.Equals(x.Dependency, dependency, StringComparison.OrdinalIgnoreCase));

    private async Task<string> DownloadVerifiedAsync(LockedArtifact artifact, CancellationToken ct)
    {
        var cache = PrerequisiteCacheRoot();
        Directory.CreateDirectory(cache);
        var final = Path.Combine(cache, artifact.FileName);
        var partial = final + ".partial";

        if (File.Exists(partial) && new FileInfo(partial).Length == artifact.Size)
        {
            UpdateArtifactProgress(artifact.Dependency, 94, "فایل ناقص قبلی به حجم کامل رسیده؛ در حال بررسی SHA-256...");
            if (await Task.Run(() => VerifyFile(partial, artifact), ct))
            {
                File.Move(partial, final, true);
                MarkArtifactReady(artifact.Dependency,"دانلود قبلی");
                return final;
            }
            try { File.Delete(partial); } catch { }
            Log($"Completed partial artifact failed hash and was removed: {artifact.FileName}");
        }

        if (File.Exists(final))
        {
            UpdateArtifactProgress(artifact.Dependency, 20, "فایل Cache پیدا شد؛ در حال بررسی SHA-256...");
            if (await Task.Run(() => VerifyFile(final, artifact), ct))
            {
                Log($"Cache hit verified: {artifact.FileName}");
                MarkArtifactReady(artifact.Dependency,"حافظه محلی");
                return final;
            }
            _verifiedArtifactFiles.Remove(artifact.Dependency);_artifactBytes[artifact.Dependency]=0;
            Log($"Cache artifact invalid and removed: {artifact.FileName}");
            try { File.Delete(final); } catch { }
        }

        foreach (var candidate in AutomaticArtifactCandidates(artifact))
        {
            ct.ThrowIfCancellationRequested();
            if (!File.Exists(candidate)) continue;
            try
            {
                if (await Task.Run(() => VerifyFile(candidate, artifact), ct))
                    return await ImportVerifiedArtifactAsync(artifact, candidate);
            }
            catch (Exception ex) when (ex is IOException or UnauthorizedAccessException)
            { Log("Offline candidate unavailable: " + artifact.FileName + "; " + ex.Message); }
        }

        var urls = new[] { artifact.SourceUrl }
            .Concat(artifact.FallbackUrls ?? [])
            .Where(x => !string.IsNullOrWhiteSpace(x))
            .Distinct(StringComparer.OrdinalIgnoreCase)
            .ToList();

        var failures = new List<string>();
        for (var i = 0; i < urls.Count; i++)
        {
            ct.ThrowIfCancellationRequested();
            var url = urls[i];
            var host = new Uri(url).Host;
            try
            {
                UpdateArtifactProgress(artifact.Dependency, 1, $"بررسی دسترسی به منبع {i + 1} از {urls.Count}: {host}");
                Log($"Download probe/start: {artifact.Dependency} from {url}");
                for (var attempt = 1; ; attempt++)
                {
                    try { await DownloadArtifactResumableAsync(artifact, url, partial, ct); break; }
                    catch (Exception ex) when (attempt < 3 && !ct.IsCancellationRequested &&
                        (ex is IOException or TimeoutException || ex is HttpRequestException httpError &&
                         (httpError.StatusCode is null || (int)httpError.StatusCode.Value is 408 or 429 or >= 500)))
                    {
                        UpdateArtifactProgress(artifact.Dependency, 0, $"{host}: {ex.Message} — تلاش مجدد {attempt + 1}/3");
                        await Task.Delay(TimeSpan.FromSeconds(attempt * 2), ct);
                    }
                }

                var file = new FileInfo(partial);
                if (!file.Exists || file.Length != artifact.Size)
                    throw new InvalidOperationException($"حجم نهایی دانلود صحیح نیست. انتظار: {FormatBytes(artifact.Size)}؛ دریافت‌شده: {(file.Exists ? FormatBytes(file.Length) : "0 B")}.");

                _artifactBytes[artifact.Dependency]=artifact.Size;
                UpdateArtifactProgress(artifact.Dependency,96,"دریافت کامل؛ در حال اعتبارسنجی SHA-256");
                if (!await Task.Run(() => VerifyFile(partial, artifact), ct))
                {
                    try { File.Delete(partial); } catch { }
                    throw new InvalidOperationException("SHA-256 فایل دانلودشده با نسخه قفل‌شده تطبیق ندارد؛ فایل ناقص/خراب حذف شد.");
                }

                File.Move(partial, final, true);
                try { File.Delete(partial + ".resume.json"); } catch { }
                MarkArtifactReady(artifact.Dependency,"دریافت آنلاین");
                return final;
            }
            catch (OperationCanceledException) when (ct.IsCancellationRequested)
            {
                UpdateArtifactProgress(artifact.Dependency,0,"دانلود متوقف شد؛ فایل ناقص حفظ شده است");
                throw;
            }
            catch (Exception ex)
            {
                var message = $"{host}: {ex.Message}";
                failures.Add(message);
                Log($"Download source failed: {artifact.Dependency}; {message}");
                UpdateArtifactProgress(artifact.Dependency, 0, $"منبع {i + 1} در دسترس نبود؛ {(i + 1 < urls.Count ? "در حال تلاش از منبع بعدی..." : "دانلود آنلاین ناموفق بود.")}");
            }
        }

        var choose = MessageBox.Show(
            this,
            $"دانلود آنلاین «{artifact.FileName}» از هیچ منبع تأییدشده‌ای ممکن نشد.\n\nمی‌توانید همین فایل را با مرورگر، فیلترشکن، کامپیوتر دیگر یا فلش تهیه کنید و اکنون به برنامه تحویل دهید. فایل قبل از استفاده با حجم و SHA-256 بررسی می‌شود.\n\nفایل را از کامپیوتر انتخاب می‌کنید؟",
            "دریافت آنلاین ممکن نشد",
            MessageBoxButtons.YesNo,
            MessageBoxIcon.Information,
            MessageBoxDefaultButton.Button1,
            MessageBoxOptions.RtlReading | MessageBoxOptions.RightAlign);

        if (choose == DialogResult.Yes)
        {
            var manual = await SelectManualArtifactAsync(artifact.Dependency, true);
            if (!string.IsNullOrWhiteSpace(manual)) return manual;
        }

        throw new InvalidOperationException(
            $"فایل {artifact.FileName} به‌صورت آنلاین در دسترس نبود. از بخش «فایل‌های پیش‌نیاز و نصب آفلاین» فایل دستی یا Offline Kit را انتخاب کنید. " +
            string.Join(" | ", failures));
    }

    private async Task DownloadArtifactResumableAsync(LockedArtifact artifact, string sourceUrl, string partial, CancellationToken ct)
    {
        if (!Uri.TryCreate(sourceUrl, UriKind.Absolute, out var sourceUri) || sourceUri.Scheme != Uri.UriSchemeHttps || sourceUri.UserInfo.Length != 0)
            throw new InvalidOperationException("منبع دریافت باید HTTPS باشد.");
        var resumePath = partial + ".resume.json";
        ResumeIdentity? resume = null;
        try { if (File.Exists(resumePath) && new FileInfo(resumePath).Length <= 8192) resume = JsonSerializer.Deserialize<ResumeIdentity>(File.ReadAllText(resumePath)); }
        catch (Exception ex) when (ex is IOException or JsonException) { }
        var existing = File.Exists(partial) ? new FileInfo(partial).Length : 0L;
        // An interrupted final read may already have produced the entire file.
        if (existing == artifact.Size && File.Exists(partial))
        {
            if (await Task.Run(() => VerifyFile(partial, artifact), ct)) return;
            ResetPartial(partial);
            existing = 0;
        }
        EntityTagHeaderValue? validator = null;
        if (existing > 0 && (resume is null || resume.Source != sourceUrl || resume.Size != artifact.Size ||
            !string.Equals(resume.Sha256, artifact.Sha256, StringComparison.OrdinalIgnoreCase) ||
            resume.EffectiveUriSha256 is null || !Regex.IsMatch(resume.EffectiveUriSha256, @"\A[0-9a-fA-F]{64}\z") ||
            !EntityTagHeaderValue.TryParse(resume.ETag, out validator) || validator is null || validator.IsWeak || validator.Tag == "*"))
        {
            // A partial from another representation or without a strong validator
            // cannot be safely appended. Only the exact pinned full file is usable.
            ResetPartial(partial);
            existing = 0;
            validator = null;
        }
        if (existing < 0 || existing > artifact.Size)
        {
            try { File.Delete(partial); } catch { }
            existing = 0;
        }

        using var request = new HttpRequestMessage(HttpMethod.Get, sourceUrl);
        request.Headers.Accept.Add(new MediaTypeWithQualityHeaderValue("application/octet-stream"));
        request.Headers.Accept.Add(new MediaTypeWithQualityHeaderValue("*/*"));
        request.Headers.AcceptEncoding.Add(new StringWithQualityHeaderValue("identity"));
        if (existing > 0)
        {
            request.Headers.Range = new RangeHeaderValue(existing, null);
            request.Headers.IfRange = new RangeConditionHeaderValue(validator!);
        }

        HttpResponseMessage response;
        using (var headerCts = CancellationTokenSource.CreateLinkedTokenSource(ct))
        {
            headerCts.CancelAfter(TimeSpan.FromSeconds(7));
            try
            {
                response = await _http.SendAsync(request, HttpCompletionOption.ResponseHeadersRead, headerCts.Token);
            }
            catch (OperationCanceledException) when (!ct.IsCancellationRequested)
            {
                throw new TimeoutException("سرور ظرف ۷ ثانیه پاسخ اولیه نداد.");
            }
        }

        using (response)
        {
            var effectiveUri = response.RequestMessage?.RequestUri;
            if (effectiveUri is null || effectiveUri.Scheme != Uri.UriSchemeHttps || effectiveUri.UserInfo.Length != 0)
                throw new InvalidOperationException("مسیر دانلود از HTTPS خارج شد یا نامعتبر است؛ دریافت متوقف شد.");
            var effectiveUriSha256 = UriFingerprint(effectiveUri);
            if (existing > 0 && response.StatusCode == HttpStatusCode.RequestedRangeNotSatisfiable)
            {
                ResetPartial(partial);
                // The existing bounded retry loop may request a full representation.
                throw new IOException("سرور ادامه دانلود را نپذیرفت (416)؛ تلاش بعدی از ابتدا خواهد بود.");
            }

            if (!response.IsSuccessStatusCode)
                throw new HttpRequestException($"سرور کد {(int)response.StatusCode} ({response.ReasonPhrase}) برگرداند.", null, response.StatusCode);

            if (response.Content.Headers.ContentEncoding.Any(x => !string.Equals(x, "identity", StringComparison.OrdinalIgnoreCase)))
                throw new InvalidOperationException("پاسخ فشرده برای دریافت بایت‌های قفل‌شده پذیرفته نیست.");
            if (response.StatusCode != HttpStatusCode.OK && response.StatusCode != HttpStatusCode.PartialContent)
                throw new InvalidOperationException("وضعیت پاسخ دریافت فایل معتبر نیست.");
            if (response.StatusCode == HttpStatusCode.PartialContent)
            {
                var range = response.Content.Headers.ContentRange;
                var tag = response.Headers.ETag;
                if (existing <= 0 || range is null || range.Unit != "bytes" ||
                    range.From != existing || range.To != artifact.Size - 1 || range.Length != artifact.Size ||
                    tag is null || tag.IsWeak || !tag.Equals(validator) ||
                    !string.Equals(resume?.EffectiveUriSha256, effectiveUriSha256, StringComparison.OrdinalIgnoreCase))
                {
                    // ETags are validators for a resource, not globally unique.
                    // Never append bytes from a changed redirect/representation.
                    if (existing > 0)
                    {
                        ResetPartial(partial);
                        throw new IOException("Content-Range، ETag یا مقصد نهایی تغییر کرده است؛ تلاش بعدی از ابتدا خواهد بود.");
                    }
                    throw new InvalidOperationException("پاسخ 206 بدون درخواست ادامه معتبر پذیرفته نیست.");
                }
            }
            if (existing > 0 && response.StatusCode != HttpStatusCode.PartialContent)
            {
                Log($"Server does not support resume for {artifact.Dependency}; restarting file from zero.");
                existing = 0;
                try { if (File.Exists(partial)) File.Delete(partial); } catch { }
            }

            var expectedTransfer = artifact.Size - existing;
            var serverLength = response.Content.Headers.ContentLength;
            if (serverLength.HasValue && serverLength.Value != expectedTransfer)
                throw new InvalidOperationException($"حجم اعلام‌شده توسط سرور ({FormatBytes(serverLength.Value)}) با حجم مورد انتظار این مرحله ({FormatBytes(expectedTransfer)}) یکسان نیست.");

            if (existing == 0)
            {
                // Do not leave an old partial paired with a new validator, even
                // if the process terminates between writing metadata and bytes.
                File.Delete(partial);
                File.Delete(resumePath);
                if (response.Headers.ETag is { IsWeak: false } tag && tag.Tag != "*")
                {
                    var tempMeta = resumePath + "." + Guid.NewGuid().ToString("N");
                    try
                    {
                        File.WriteAllText(tempMeta, JsonSerializer.Serialize(new ResumeIdentity(sourceUrl, artifact.Sha256, artifact.Size, tag.ToString(), effectiveUriSha256)));
                        File.Move(tempMeta, resumePath, true);
                    }
                    finally { if (File.Exists(tempMeta)) File.Delete(tempMeta); }
                }
            }
            var mode = existing > 0 ? FileMode.Append : FileMode.Create;
            await using var input = await response.Content.ReadAsStreamAsync(ct);
            await using var output = new FileStream(partial, mode, FileAccess.Write, FileShare.None, 256 * 1024, true);

            var buffer = new byte[256 * 1024];
            long done = existing;
            long sampledBytes = 0;
            var sample = Stopwatch.StartNew();
            double lastSpeed = 0;

            UpdateDownloadUi(artifact, done, lastSpeed, serverLength);

            while (true)
            {
                int read;
                try
                {
                    using var readCts = CancellationTokenSource.CreateLinkedTokenSource(ct);
                    readCts.CancelAfter(TimeSpan.FromSeconds(20));
                    read = await input.ReadAsync(buffer.AsMemory(0, buffer.Length), readCts.Token);
                }
                catch (OperationCanceledException) when (!ct.IsCancellationRequested)
                {
                    throw new TimeoutException("در ۲۰ ثانیه گذشته هیچ داده‌ای از سرور دریافت نشد.");
                }

                if (read <= 0) break;
                if (read > artifact.Size - done)
                    throw new InvalidOperationException("حجم داده از اندازه نسخه تأییدشده بیشتر شد.");
                await output.WriteAsync(buffer.AsMemory(0, read), ct);
                done += read;
                sampledBytes += read;

                if (done > artifact.Size)
                    throw new InvalidOperationException("حجم داده دریافت‌شده از اندازه نسخه تأییدشده بیشتر شد.");

                if (sample.ElapsedMilliseconds >= 500)
                {
                    lastSpeed = sampledBytes / Math.Max(sample.Elapsed.TotalSeconds, 0.001);
                    sampledBytes = 0;
                    sample.Restart();
                    UpdateDownloadUi(artifact, done, lastSpeed, serverLength);
                }
            }

            await output.FlushAsync(ct);
            if (done != artifact.Size)
                throw new IOException("ارتباط قبل از دریافت حجم کامل قطع شد؛ ادامه دانلود محفوظ است.");
            UpdateDownloadUi(artifact, done, lastSpeed, serverLength);
        }
    }

    private void UpdateDownloadUi(LockedArtifact artifact, long done, double bytesPerSecond, long? serverLength)
    {
        if (InvokeRequired)
        {
            BeginInvoke(new Action(() => UpdateDownloadUi(artifact, done, bytesPerSecond, serverLength)));
            return;
        }

        var pct = artifact.Size <= 0 ? 0 : (int)Math.Clamp(done * 100L / artifact.Size, 0, 100);
        var remaining = Math.Max(0, artifact.Size - done);
        var eta = bytesPerSecond > 0 ? remaining / bytesPerSecond : double.NaN;
        _artifactBytes[artifact.Dependency]=Math.Clamp(done,0,artifact.Size);
        _verifiedArtifactFiles.Remove(artifact.Dependency);
        UpdateArtifactProgress(artifact.Dependency,Math.Max(1,pct),"در حال دریافت • زمان باقی‌مانده "+Technical(FormatEta(eta)));
        if(_artifactMetrics.TryGetValue(artifact.Dependency,out var metrics))
            metrics.Text=$"{FormatBytes(done)} / {FormatBytes(artifact.Size)}   •   {pct}%   •   {FormatSpeed(bytesPerSecond)}";
        if(!_downloadOnly)_progressText.Text="در حال دریافت ورودی معتبر: "+Technical(artifact.Dependency);
    }

    private static bool VerifyFile(string path, LockedArtifact a)
    {
        var fi = new FileInfo(path);
        if (!fi.Exists || (a.Size > 0 && fi.Length != a.Size)) return false;
        using var s = File.OpenRead(path);
        var hash = Convert.ToHexString(SHA256.HashData(s)).ToLowerInvariant();
        if(!string.Equals(hash,a.Sha256,StringComparison.OrdinalIgnoreCase))return false;
        var required=a.Authenticode.Required||string.Equals(a.Dependency,"mariadb",StringComparison.OrdinalIgnoreCase);
        if(!required)return true;
        var publisher=string.IsNullOrWhiteSpace(a.Authenticode.PublisherContains)?"MariaDB":a.Authenticode.PublisherContains;
        return AuthenticodePolicy.Verify(path,publisher);
    }

    private string? FindMariaServer()
    {
        var candidates = new[]
        {
            Path.Combine(MariaPath(), "bin", "mariadbd.exe"),
            Path.Combine(MariaPath(), "bin", "mysqld.exe")
        };
        return candidates.FirstOrDefault(File.Exists);
    }

    private string? FindMariaInstallDb()
    {
        foreach (var name in new[] { "mariadb-install-db.exe", "mysql_install_db.exe" })
        {
            var p = Path.Combine(MariaPath(), "bin", name);
            if (File.Exists(p)) return p;
        }
        return null;
    }

    private bool MariaDataInitialized() => Directory.Exists(Path.Combine(DataPath(), "mysql"));

    private static string? FindRootContaining(string root, string relative)
    {
        if (File.Exists(Path.Combine(root, relative))) return root;
        foreach (var d in Directory.EnumerateDirectories(root, "*", SearchOption.AllDirectories))
            if (File.Exists(Path.Combine(d, relative))) return d;
        return null;
    }

    private static void CopyDirectory(string source, string dest)
    {
        Directory.CreateDirectory(dest);
        foreach (var file in Directory.GetFiles(source))
            File.Copy(file, Path.Combine(dest, Path.GetFileName(file)), true);
        foreach (var dir in Directory.GetDirectories(source))
            CopyDirectory(dir, Path.Combine(dest, Path.GetFileName(dir)));
    }

    private static string NewTemp(string name)
    {
        var p = Path.Combine(Path.GetTempPath(), $"sokna-prereq-{name}-{Guid.NewGuid():N}");
        Directory.CreateDirectory(p);
        return p;
    }

    private static void SafeDelete(string path)
    {
        try { if (Directory.Exists(path)) Directory.Delete(path, true); } catch { }
    }

    private void BackupFile(string file)
    {
        if (!File.Exists(file)) return;
        var backup = file + ".sokna-backup-" + DateTime.Now.ToString("yyyyMMdd-HHmmss");
        File.Copy(file, backup, true);
    }

    private ProcessResult RunProcess(string file, string args, string safeArgs, int timeoutMs = 120000, bool allowFailure = false)
    {
        Log($"RUN {file} {safeArgs}");
        using var p = new Process
        {
            StartInfo = new ProcessStartInfo
            {
                FileName = file,
                Arguments = args,
                UseShellExecute = false,
                CreateNoWindow = true,
                RedirectStandardOutput = true,
                RedirectStandardError = true,
                WorkingDirectory = Path.GetDirectoryName(file) is { Length: > 0 } d && Directory.Exists(d) ? d : Environment.CurrentDirectory
            }
        };
        p.Start();
        var so = p.StandardOutput.ReadToEndAsync();
        var se = p.StandardError.ReadToEndAsync();
        if (!p.WaitForExit(timeoutMs))
        {
            try { p.Kill(true); } catch { }
            throw new TimeoutException($"زمان اجرای {Path.GetFileName(file)} تمام شد.");
        }
        Task.WaitAll(so, se);
        var r = new ProcessResult(p.ExitCode, so.Result, se.Result);
        Log($"EXIT {p.ExitCode} | {TrimLog(r.Output)} | {TrimLog(r.Error)}");
        if (!allowFailure && r.ExitCode != 0) return r;
        return r;
    }

    private static string TrimLog(string s)
    {
        s = s.Replace("\r", " ").Replace("\n", " ").Trim();
        return s.Length <= 700 ? s : s[..700] + "...";
    }

    private bool ServiceExists(string name)
    {
        var r = RunProcess("sc.exe", $"query \"{name}\"", $"query \"{name}\"", allowFailure: true);
        return r.ExitCode == 0;
    }

    private string ServiceStatus(string name)
    {
        var r = RunProcess("sc.exe", $"query \"{name}\"", $"query \"{name}\"", allowFailure: true);
        if (r.ExitCode != 0) return "ثبت نشده";
        var m = Regex.Match(r.Output, @"STATE\s*:\s*\d+\s+(\w+)", RegexOptions.IgnoreCase);
        return m.Success ? m.Groups[1].Value : "ثبت شده";
    }

    private static bool TcpOpen(int port)
    {
        try
        {
            using var c = new TcpClient();
            var t = c.ConnectAsync("127.0.0.1", port);
            return t.Wait(TimeSpan.FromMilliseconds(700)) && c.Connected;
        }
        catch { return false; }
    }

    private static bool WaitForPort(int port, TimeSpan timeout)
    {
        var until = DateTime.UtcNow + timeout;
        while (DateTime.UtcNow < until)
        {
            if (TcpOpen(port)) return true;
            Thread.Sleep(500);
        }
        return TcpOpen(port);
    }

    private static string Slash(string p) => p.Replace('\\', '/');
    private static string Technical(string value) => "\u200E" + value + "\u200E";
    private static string FirstLine(string s) => s.Split(['\r', '\n'], StringSplitOptions.RemoveEmptyEntries).FirstOrDefault() ?? "";

    private void SetBusy(bool busy, string message)
    {
        _busy=busy;
        _root.Enabled=!busy;
        _run.Enabled = !busy&&((_observed!=null&&ModeAllowed(SelectedMode(),_observed))||PrerequisiteUpgradeTransaction.PendingOrUnreadable(RootPath()));
        _analyze.Enabled = !busy;
        _browse.Enabled = !busy;
        _lan.Enabled = !busy;
        _cancel.Enabled = busy && _operationCts is not null;
        _cancel.Text = _downloadOnly ? "توقف دانلود" : "درخواست توقف امن";
        _downloadAll.Enabled = !busy;
        foreach (var button in _downloadButtons) button.Enabled = !busy;
        _offlineFolder.Enabled = !busy;
        _support.Enabled=!busy; _logs.Enabled=!busy;
        _install.Enabled=!busy&&_observed?.CanInstall==true;
        _repair.Enabled=!busy&&_observed?.CanRepair==true;
        _recover.Enabled=!busy&&_observed?.CanRecover==true;
        if(!busy&&_observed is { } current){SelectAdmittedMode(current,false);RefreshModeHelp();}
        _apachePort.Enabled=!busy&&_observed?.CanInstall==true;
        _useDetectedRoot.Enabled=!busy&&_observed?.DetectedRoot!=null&&!PrerequisiteInspection.Same(_observed.DetectedRoot,_observed.SelectedRoot);
        foreach (var button in _artifactSelectButtons.Values) button.Enabled = !busy;
        _progressText.Text = message;
        UseWaitCursor = false;
    }

    private void SetProgress(int value, string text)
    {
        if (InvokeRequired) { BeginInvoke(new Action(() => SetProgress(value, text))); return; }
        _progress.Value = Math.Clamp(value, 0, 100);
        _progressText.Text = text;
        AppendStatus(text + Environment.NewLine);
        Log(text);
    }

    private void Log(string line)
    {
        var record = $"[{DateTime.Now:yyyy-MM-dd HH:mm:ss.fff}] {line}{Environment.NewLine}";
        try
        {
            EnsureSessionLog();
            File.AppendAllText(_sessionLog, record, new UTF8Encoding(false));
        }
        catch { }

        if (string.IsNullOrWhiteSpace(_currentLog) || string.Equals(_currentLog, _sessionLog, StringComparison.OrdinalIgnoreCase))
            return;

        try
        {
            Directory.CreateDirectory(Path.GetDirectoryName(_currentLog)!);
            File.AppendAllText(_currentLog, record, new UTF8Encoding(false));
        }
        catch { }
    }

    private void OpenLogs()
    {
        try
        {
            string target;
            try
            {
                Directory.CreateDirectory(LogsPath());
                target = LogsPath();
            }
            catch
            {
                EnsureSessionLog();
                target = Path.GetDirectoryName(_sessionLog)!;
            }
            Process.Start(new ProcessStartInfo("explorer.exe", $"\"{target}\"") { UseShellExecute = true });
        }
        catch (Exception ex) { ShowError(ex); }
    }

    // Only allowlisted structural diagnostics, never raw exception messages,
    // command lines, credentials or file contents in the support archive.
    private object? _lastFailureDiagnostic;
    private static object DescribeFailure(Exception ex)
    {
        var chain=new List<object>();
        void Add(Exception e)
        {
            if(chain.Count>=12)return;
            string first=e.Message.Split(':',';','\r','\n')[0];
            var code=System.Text.RegularExpressions.Regex.IsMatch(first,@"\A(?:PREREQUISITE_|VC_RUNTIME_|COLD_)[A-Z0-9_]{1,120}\z")?first:null;
            var area=code=="PREREQUISITE_UPGRADE_SNAPSHOT_FILE_READ_FAILED"?
                e.Message.Split(':').LastOrDefault():null;
            if(area is not ("php" or "apache" or "mariadb" or "data" or "config" or "install-lock" or "infrastructure-state" or "lan-policy"))area=null;
            chain.Add(new {type=e.GetType().Name,code,area,hresult=$"0x{unchecked((uint)e.HResult):X8}"});
            if(e is AggregateException a){foreach(var inner in a.InnerExceptions)Add(inner);}
            else if(e.InnerException is { } inner)Add(inner);
        }
        Add(ex);
        return new {captured_at_utc=DateTime.UtcNow,chain};
    }

    private async Task CreateSupportBundleAsync()
    {
        try
        {
            SetBusy(true,"در حال ساخت بسته پشتیبانی...");
            var root=RootPath();
            var result=await Task.Run(()=>
            {
                var observation=PrerequisiteInspection.Inspect(root);
                var runtime=PrerequisiteDiagnostics.ReadRuntime(observation);
                var support=Path.Combine(Environment.GetFolderPath(Environment.SpecialFolder.CommonApplicationData),"SOKNA","Prerequisites","Support");
                Directory.CreateDirectory(support);
                var temp=NewTemp("support");
                try{
                    // Export only structured allowlisted observations. No raw
                    // config.php, install.lock, logs, state files or secrets.
                    var report=new {format="sokna-prerequisites-support-v2",created_at_utc=DateTime.UtcNow,version=ShortVersion,build=BuildIdentity,
                        executable_sha256=Environment.ProcessPath is { } exe?Convert.ToHexString(SHA256.HashData(File.ReadAllBytes(exe))).ToLowerInvariant():null,
                        observation,runtime,security=PrerequisiteDiagnostics.Security(runtime),network=PrerequisiteDiagnostics.Network(runtime,observation.ActualPort),last_result=_lastResult,last_failure=_lastFailureDiagnostic,lan_operation=ReadLanReceipt(root)??_lastLanOperation,notes="No raw credentials, application data, logs or command lines. Effective LAN connectivity is not inferred."};
                    File.WriteAllText(Path.Combine(temp,"diagnostics.json"),JsonSerializer.Serialize(report,new JsonSerializerOptions{WriteIndented=true}),new UTF8Encoding(false));
                    var zip=Path.Combine(support,$"SOKNA-Prerequisites-Support-{DateTime.Now:yyyyMMdd-HHmmssfff}.zip");
                    ZipFile.CreateFromDirectory(temp,zip,CompressionLevel.Optimal,false);
                    return (zip,observation,runtime);
                }finally{SafeDelete(temp);}
            });
            ApplyObservation(result.observation,false);ApplyRuntime(result.runtime,result.observation);
            ShowNotice("بسته پشتیبانی ساخته شد",Technical(result.zip)+"\n\nفقط اطلاعات تشخیصی مجاز؛ بدون رمز، فایل config.php یا لاگ خام.",false);
            Process.Start(new ProcessStartInfo("explorer.exe",$"/select,\"{result.zip}\""){UseShellExecute=true});
        }
        catch(Exception ex){ShowError(ex);}
        finally{SetBusy(false,"آماده");}
    }

    private static string ExplainOperationError(Exception ex)
    {
        string code=ex.Message;
        string details=ex.ToString();
        if(code.StartsWith("PREREQUISITE_UPGRADE_FAILED_BEFORE_SNAPSHOT_SERVICES_RECOVERED",StringComparison.Ordinal))
            return "ارتقا پیش از ایجاد پشتیبان سرد متوقف شد. فایل‌ها یا داده از پشتیبان بازنویسی نشده‌اند.\n\n"+
                (details.Contains("access_log",StringComparison.OrdinalIgnoreCase)?"علت: فایل گزارش Apache در اختیار یک فرایند دیگر بود.\n":details.Contains("PREREQUISITE_UPGRADE_SNAPSHOT_FILE_READ_FAILED",StringComparison.Ordinal)?"علت: خواندن یکی از فایل‌های محدوده پشتیبان سرد ناموفق بود؛ کد علت در بسته پشتیبانی ثبت می‌شود.\n":details.Contains("BACKUP_SPACE_INSUFFICIENT",StringComparison.Ordinal)?"علت: فضای آزاد برای پشتیبان سرد کافی نیست.\n":"علت: آماده‌سازی یا کنترل ورودی‌ها ناموفق بود.\n")+
                "اقدام: وضعیت سرویس‌ها و سامانه محلی را بررسی کنید. گزارش را برای پشتیبانی نگه دارید؛ فایل فعال یا سرویس را دستی حذف نکنید.";
        if(code.StartsWith("PREREQUISITE_UPGRADE_FAILED_AND_ROLLED_BACK",StringComparison.Ordinal))
            return "ارتقا کامل نشد؛ تغییرات پیش از مرز قطعی پایگاه داده بازگردانی شدند. پشتیبان سرد حفظ شده است.\n\nاقدام: سلامت سامانه را بررسی و گزارش را نگه دارید؛ تا مشخص شدن علت، ارتقا را تکرار نکنید.";
        if(code.StartsWith("PREREQUISITE_UPGRADE_FORWARD_RESUME_REQUIRED",StringComparison.Ordinal))
            return "ارتقا از مرز تغییر موتور پایگاه داده عبور کرده اما کامل نشده است. بازگردانی خودکار فایل‌های داده مجاز نیست.\n\nاقدام: از مسیر ادامه تراکنش در همین نصاب و با فایل‌های معتبر استفاده کنید. داده‌ها و پشتیبان را حذف نکنید.";
        if(code.Contains("ROLLBACK_INCOMPLETE")||code.Contains("SERVICE_RECOVERY_INCOMPLETE"))
            return "بازگشت کامل احراز نشد. دفترچه تراکنش و پشتیبان موجود حفظ شده‌اند.\n\nاقدام: عملیات دیگری اجرا نکنید و بسته پشتیبانی تهیه کنید.";
        if(code.Contains("BACKUP_SPACE_INSUFFICIENT"))
            return "فضای آزاد برای پشتیبان سرد کافی نیست.\n\nاقدام: فضای آزاد همان درایو را افزایش دهید؛ پوشه داده و پشتیبان‌های معتبر را حذف نکنید.";
        if(code.Contains("PLAN_CHANGED")||code.Contains("IDENTITY_CHANGED"))
            return "وضعیت نصب پس از بررسی تغییر کرده است.\n\nاقدام: دوباره «بررسی وضعیت» را اجرا و طرح جدید را تأیید کنید.";
        if(code.Contains("LOCK_WOULD_DOWNGRADE"))
            return "نسخه موجود یکی از اجزا از نسخه این بسته جدیدتر است. جایگزینی با نسخه قدیمی مجاز نیست.\n\nاقدام: از بسته سازگار و جدیدتر استفاده کنید.";
        if(code.Contains("VC_RUNTIME_IDENTITY"))
            return "هویت یا سازگاری Visual C++ موجود احراز نشد.\n\nاقدام: نسخه ثبت‌شده و فایل‌های سیستم را بررسی کنید؛ Runtime مشترک را دستی حذف نکنید.";
        return code.Any(c=>c>='\u0600'&&c<='\u06ff')?code+"\n\nاقدام: در صورت تداوم مشکل، بسته پشتیبانی تهیه کنید.":
            "عملیات کامل نشد و مرحله موفقیت تأیید نشده است.\n\nاقدام: وضعیت نصب را بررسی کنید و جزئیات فنی را با بسته پشتیبانی ارسال کنید.";
    }

    private void ShowError(Exception ex)
    {
        _lastFailureDiagnostic=DescribeFailure(ex);
        if(_visualTest)_qaLastError=ex.ToString();
        _lastResult="آخرین عملیات ناموفق بود؛ نوع خطا: "+ex.GetType().Name;
        Log("ERROR: "+ex);AppendStatus("\nخطا: "+ex.Message+"\n");
        var logPath=!string.IsNullOrWhiteSpace(_currentLog)?_currentLog:_sessionLog;
        if(_visualTest)return;
        using var dialog=BuildNotice("عملیات زیرساخت کامل نشد",ExplainOperationError(ex),true,ex.Message+"\r\n\r\n"+logPath);
        dialog.ShowDialog(this);
    }

    private void ShowNotice(string title,string message,bool isError)
    {
        if(InvokeRequired){Invoke(new Action(()=>ShowNotice(title,message,isError)));return;}
        if(_visualTest){Log("QA_NOTICE "+(isError?"ERROR ":"")+title+": "+message);return;}
        using var dialog=BuildNotice(title,message,isError);
        dialog.ShowDialog(this);
    }

    protected override void OnFormClosing(FormClosingEventArgs e)
    {
        if (_busy)
        {
            // Keep the form alive until cancellation and file handles complete.
            // Do not terminate an ongoing service operation or import.
            if (_downloadOnly)
            {
                _closeAfterDownload = true;
                _operationCts?.Cancel();
            }
            e.Cancel = true;
        }
        base.OnFormClosing(e);
    }
}
