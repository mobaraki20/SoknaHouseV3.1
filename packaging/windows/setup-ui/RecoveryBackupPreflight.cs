using System.Globalization;
using System.Security.Cryptography;
using System.Text;
using System.Text.Json;
using System.Text.RegularExpressions;

namespace Sokna.SetupUi;

// This is ONLY the read-only, file-integrity first step for the existing
// sokna-recovery-set-v1 manifest. It never authenticates the ciphertext,
// declares target compatibility, imports an identity, or permits restore.
internal sealed record RecoveryBackupFileCheck(string Sha256, long Bytes, DateTimeOffset RecordedCreatedAt);

internal static class RecoveryBackupPreflight
{
    private const int ManifestLimit = 64 * 1024;
    private static readonly byte[] Magic = Encoding.ASCII.GetBytes("SOKNA-SKB1\n");

    private static JsonElement Unique(JsonElement obj, string name)
    {
        if (obj.ValueKind != JsonValueKind.Object) throw new InvalidDataException("manifest_object");
        var matches = obj.EnumerateObject().Where(p => p.NameEquals(name)).ToArray();
        if (matches.Length != 1) throw new InvalidDataException("manifest_field");
        return matches[0].Value;
    }

    private static string RequiredString(JsonElement obj, string name)
    {
        var v = Unique(obj, name);
        if (v.ValueKind != JsonValueKind.String || string.IsNullOrWhiteSpace(v.GetString()))
            throw new InvalidDataException("manifest_string");
        return v.GetString()!;
    }

    private static FileStream OpenReadOnly(string path)
    {
        // Do not follow a selected link/reparse path or open devices.
        var full = Path.GetFullPath(path);
        if (!Path.IsPathFullyQualified(full)) throw new InvalidDataException("not_absolute");
        var attrs = File.GetAttributes(full);
        if ((attrs & (FileAttributes.Directory | FileAttributes.ReparsePoint | FileAttributes.Device)) != 0)
            throw new InvalidDataException("unsafe_file");
        for (var parent = Directory.GetParent(full); parent is not null; parent = parent.Parent)
            if ((parent.Attributes & FileAttributes.ReparsePoint) != 0)
                throw new InvalidDataException("unsafe_parent");
        return new FileStream(full, FileMode.Open, FileAccess.Read, FileShare.Read, 65536, FileOptions.SequentialScan);
    }

    internal static RecoveryBackupFileCheck Check(string manifestPath)
    {
        var full = Path.GetFullPath(manifestPath);
        const string suffix = ".recovery.json";
        var file = Path.GetFileName(full);
        if (!file.EndsWith(suffix, StringComparison.OrdinalIgnoreCase))
            throw new InvalidDataException("manifest_extension");
        var expectedName = file[..^suffix.Length] + ".skbf";
        if (!Regex.IsMatch(expectedName, @"\Abusiness-[0-9]{8}-[0-9]{6}-[a-f0-9]{6}\.skbf\z", RegexOptions.CultureInvariant))
            throw new InvalidDataException("manifest_name");

        using var manifest = OpenReadOnly(full);
        if (manifest.Length <= 0 || manifest.Length > ManifestLimit) throw new InvalidDataException("manifest_size");
        using var doc = JsonDocument.Parse(manifest, new JsonDocumentOptions { MaxDepth = 16 });
        var root = doc.RootElement;
        if (RequiredString(root, "format") != "sokna-recovery-set-v1")
            throw new InvalidDataException("manifest_format");
        _ = RequiredString(root, "source_installation_id");
        if (!DateTimeOffset.TryParse(RequiredString(root, "created_at"), CultureInfo.InvariantCulture,
              DateTimeStyles.None, out var created))
            throw new InvalidDataException("manifest_date");
        var backup = Unique(root, "business_backup");
        var name = RequiredString(backup, "path");
        if (!string.Equals(name, expectedName, StringComparison.Ordinal))
            throw new InvalidDataException("manifest_path");
        var expected = RequiredString(backup, "sha256");
        if (!Regex.IsMatch(expected, @"\A[a-fA-F0-9]{64}\z", RegexOptions.CultureInvariant))
            throw new InvalidDataException("manifest_hash");
        using var stream = OpenReadOnly(Path.Combine(Path.GetDirectoryName(full)!, name));
        if (stream.Length < 64) throw new InvalidDataException("backup_too_short");
        var header = new byte[Magic.Length];
        stream.ReadExactly(header);
        if (!header.AsSpan().SequenceEqual(Magic)) throw new InvalidDataException("backup_magic");
        stream.Position = 0;
        var actual = SHA256.HashData(stream);
        if (!CryptographicOperations.FixedTimeEquals(actual, Convert.FromHexString(expected)))
            throw new InvalidDataException("backup_hash_mismatch");
        return new RecoveryBackupFileCheck(Convert.ToHexString(actual).ToLowerInvariant(), stream.Length, created);
    }
}

internal sealed class RecoveryBackupPreflightDialog : Form
{
    private readonly Button choose = new() { Text = "انتخاب فایل مشخصات پشتیبان…", AutoSize = true };
    private readonly Button close = new() { Text = "بستن", AutoSize = true };
    private readonly Label status = new() { AutoSize = false, Dock = DockStyle.Fill, TextAlign = ContentAlignment.MiddleRight };
    private readonly Func<string?> pick;
    internal bool IsChecking { get; private set; }
    internal bool? FileIntegrityMatches { get; private set; }
    internal bool FullRecoveryReady => false;

    internal RecoveryBackupPreflightDialog(Func<string?>? testPicker = null)
    {
        pick = testPicker ?? PickManifest;
        Text = "سکنا | بررسی اولیه پشتیبان مستقل";
        StartPosition = FormStartPosition.CenterParent;
        ClientSize = new Size(690, 300);
        MinimumSize = new Size(600, 310);
        Font = SetupPalette.Font(10f);
        BackColor = SetupPalette.Canvas;
        ForeColor = SetupPalette.Text;
        RightToLeft = RightToLeft.Yes;
        var root = new TableLayoutPanel { Dock = DockStyle.Fill, ColumnCount = 1, RowCount = 4, Padding = new Padding(18) };
        root.RowStyles.Add(new RowStyle(SizeType.AutoSize));
        root.RowStyles.Add(new RowStyle(SizeType.AutoSize));
        root.RowStyles.Add(new RowStyle(SizeType.Percent, 100));
        root.RowStyles.Add(new RowStyle(SizeType.AutoSize));
        root.Controls.Add(new Label { AutoSize = true, Font = SetupPalette.Font(13f, FontStyle.Bold), Text = "مرحله اول بازیابی: کنترل فایل پشتیبان" }, 0, 0);
        root.Controls.Add(new Label { AutoSize = true, MaximumSize = new Size(625, 0), Text = "فایل recovery.json موجود را از محل نگهداری پشتیبان انتخاب کنید. فایل skbf هم‌نام باید کنار آن باشد. این مرحله فقط خواندنی است و هیچ نصب یا بازیابی انجام نمی‌دهد." }, 0, 1);
        status.Text = "آمادگی کامل بازیابی: احراز نشده.";
        root.Controls.Add(status, 0, 2);
        var buttons = new FlowLayoutPanel { Dock = DockStyle.Fill, AutoSize = true, FlowDirection = FlowDirection.RightToLeft, WrapContents = false };
        choose.BackColor = SetupPalette.Brand; choose.ForeColor = Color.White;
        choose.FlatStyle = FlatStyle.Flat; choose.Padding = new Padding(12, 4, 12, 4);
        close.FlatStyle = FlatStyle.Flat; close.Padding = new Padding(12, 4, 12, 4);
        buttons.Controls.Add(choose); buttons.Controls.Add(close);
        root.Controls.Add(buttons, 0, 3);
        Controls.Add(root);
        choose.Click += async (_, _) => await CheckSelection();
        close.Click += (_, _) => Close();
        FormClosing += (_, e) => { if (IsChecking) e.Cancel = true; };
    }

    private string? PickManifest()
    {
        using var dlg = new OpenFileDialog { Filter = "مشخصات پشتیبان سکنا (*.recovery.json)|*.recovery.json", CheckFileExists = true, Multiselect = false, RestoreDirectory = true };
        return dlg.ShowDialog(this) == DialogResult.OK ? dlg.FileName : null;
    }

    private async Task CheckSelection()
    {
        if (IsChecking) return;
        var selected = pick();
        if (selected is null) return;
        IsChecking = true; FileIntegrityMatches = null; choose.Enabled = false; close.Enabled = false;
        status.Text = "در حال بررسی یکپارچگی فایل؛ لطفاً پنجره را باز نگه دارید.";
        try
        {
            var result = await Task.Run(() => RecoveryBackupPreflight.Check(selected));
            FileIntegrityMatches = true;
            status.Text = $"هش فایل با مشخصات ثبت‌شده مطابق است.\nزمان ثبت‌شده در مشخصات: {result.RecordedCreatedAt:yyyy-MM-dd HH:mm zzz}\nحجم: {result.Bytes:N0} بایت.\nآمادگی کامل احراز نشده: رمز، محتوای داخلی، سازگاری مقصد و هویت ماشین هنوز باید بررسی شوند.";
        }
        catch (Exception ex) when (ex is InvalidDataException or IOException or UnauthorizedAccessException or JsonException or FormatException or ArgumentException or NotSupportedException)
        {
            FileIntegrityMatches = false;
            status.Text = "فایل یا مشخصات پشتیبان ناقص، غیرقابل‌خواندن یا ناسازگار است. هیچ عملیاتی انجام نشد.\nآمادگی کامل بازیابی: احراز نشده.";
        }
        finally { IsChecking = false; choose.Enabled = true; close.Enabled = true; }
    }

    internal void ClickCheckForNativeTest() => choose.PerformClick();
}

internal static class RecoveryBackupPreflightSelfTest
{
    internal static int Run(string output)
    {
        Directory.CreateDirectory(output);
        var work = Path.Combine(Path.GetTempPath(), "sokna-c56-" + Guid.NewGuid().ToString("N"));
        Directory.CreateDirectory(work);
        var result = new Dictionary<string, bool>();
        try
        {
            // Deliberately synthetic envelope: this tests the read-only byte check,
            // NOT cryptographic authentication or a genuine restore.
            var id = "business-20261217-080000-aabbcc";
            var name = id + ".skbf";
            var manifest = Path.Combine(work, id + ".recovery.json");
            var backup = Path.Combine(work, name);
            var bytes = Encoding.ASCII.GetBytes("SOKNA-SKB1\n" + new string('x', 128));
            var sha = Convert.ToHexString(SHA256.HashData(bytes)).ToLowerInvariant();
            void WriteManifest(string path, string digest) => File.WriteAllText(manifest,
                JsonSerializer.Serialize(new { format = "sokna-recovery-set-v1", created_at = "2026-12-17T08:00:00+00:00", source_installation_id = "fixture", business_backup = new { path, sha256 = digest }, excluded_machine_identity = new[] { "runtime_machine_secret", "print_agent_identity", "tls_private_key" } }));
            WriteManifest(name, sha); File.WriteAllBytes(backup, bytes);
            result["valid_manifest_bytes_match"] = RecoveryBackupPreflight.Check(manifest).Sha256 == sha;
            using (var form = new RecoveryBackupPreflightDialog(() => manifest))
            {
                form.Show(); Application.DoEvents(); form.ClickCheckForNativeTest();
                var until = DateTime.UtcNow.AddSeconds(15);
                while (form.IsChecking && DateTime.UtcNow < until) { Application.DoEvents(); Thread.Sleep(20); }
                result["actual_native_button_matching_bytes"] = !form.IsChecking && form.FileIntegrityMatches == true;
                result["matching_bytes_not_full_readiness"] = !form.FullRecoveryReady;
                using (var bmp = new Bitmap(form.ClientSize.Width, form.ClientSize.Height))
                {
                    form.DrawToBitmap(bmp, new Rectangle(Point.Empty, form.ClientSize));
                    bmp.Save(Path.Combine(output, "backup-preflight-native.png"));
                }
                File.AppendAllText(backup, "tamper");
                form.ClickCheckForNativeTest(); until = DateTime.UtcNow.AddSeconds(15);
                while (form.IsChecking && DateTime.UtcNow < until) { Application.DoEvents(); Thread.Sleep(20); }
                result["actual_native_button_refuses_tampered_bytes"] = !form.IsChecking && form.FileIntegrityMatches == false && !form.FullRecoveryReady;
                form.Close();
            }
            bool Reject()
            {
                try { _ = RecoveryBackupPreflight.Check(manifest); return false; }
                catch (Exception ex) when (ex is InvalidDataException or IOException or UnauthorizedAccessException or JsonException or ArgumentException) { return true; }
            }
            result["hash_mismatch_rejected"] = Reject();
            File.Delete(backup); result["missing_backup_rejected"] = Reject();
            File.WriteAllBytes(backup, bytes); WriteManifest("../" + name, sha); result["traversal_rejected"] = Reject();
            WriteManifest(name, sha); File.WriteAllBytes(backup, new byte[10]); result["truncation_rejected"] = Reject();
            var pass = result.Values.All(x => x) && result.Count == 8;
            File.WriteAllText(Path.Combine(output, "receipt.json"), JsonSerializer.Serialize(new { status = pass ? "PASS_C56_NATIVE_BACKUP_FILE_PREFLIGHT_ONLY" : "FAIL", checks = result, synthetic_fixture = true, full_recovery_ready = false, authentication_tested = false, production_authorized = false }, new JsonSerializerOptions { WriteIndented = true }));
            return pass ? 0 : 56;
        }
        catch (Exception ex)
        {
            File.WriteAllText(Path.Combine(output, "error.txt"), ex.ToString());
            return 57;
        }
        finally { try { Directory.Delete(work, true); } catch { } }
    }
}
