using System.Security.AccessControl;
using System.Security.Principal;
using System.Text.Json;
using System.Threading;

namespace Sokna.WindowsServices;

// Shared with pair-windows-services.ps1. This is a process admission gate,
// not a substitute for the existing durable pairing/recovery receipts.
internal sealed class WindowsOperationGate : IDisposable
{
    internal const string Name = @"Global\SoknaWindowsServicesPairingV1";
    readonly Mutex mutex;
    bool held;
    WindowsOperationGate(Mutex value) { mutex = value; held = true; }
    internal static WindowsOperationGate Acquire(string name = Name)
    {
        var security = new MutexSecurity();
        security.SetAccessRuleProtection(true, false);
        foreach (var sid in new[] { WellKnownSidType.LocalSystemSid, WellKnownSidType.BuiltinAdministratorsSid })
            security.AddAccessRule(new MutexAccessRule(new SecurityIdentifier(sid, null), MutexRights.FullControl, AccessControlType.Allow));
        var m = MutexAcl.Create(false, name, out _, security);
        try
        {
            bool acquired;
            try { acquired = m.WaitOne(0); }
            catch (AbandonedMutexException) { m.ReleaseMutex(); throw new InvalidOperationException("WINDOWS_OPERATION_ABANDONED"); }
            if (!acquired) throw new InvalidOperationException("WINDOWS_OPERATION_CONCURRENT");
            return new WindowsOperationGate(m);
        }
        catch { m.Dispose(); throw; }
    }

    // Don't use File.Exists alone: it silently treats inaccessible paths as absent.
    internal static bool MarkerExists(string path)
    {
        path = Path.GetFullPath(path);
        if (!Path.IsPathFullyQualified(path) || path.StartsWith(@"\\", StringComparison.Ordinal))
            throw new InvalidOperationException("WINDOWS_OPERATION_ROOT_INVALID");
        for (string? p = path; p != null; p = Path.GetDirectoryName(p))
        {
            try
            {
                if ((File.GetAttributes(p) & FileAttributes.ReparsePoint) != 0)
                    throw new InvalidOperationException("WINDOWS_OPERATION_REPARSE_REFUSED");
            }
            catch (FileNotFoundException) { }
            catch (DirectoryNotFoundException) { }
        }
        try { _ = File.GetAttributes(path); return true; }
        catch (FileNotFoundException) { return false; }
        catch (DirectoryNotFoundException) { return false; }
    }
    static string DefaultData => Path.Combine(Environment.GetFolderPath(Environment.SpecialFolder.CommonApplicationData), "SOKNA");
    internal static void AssertNoDisaster(string dataRoot)
    {
        foreach (var root in new[] { dataRoot, DefaultData }.Distinct(StringComparer.OrdinalIgnoreCase))
            if (MarkerExists(Path.Combine(root,"Installer","disaster-v1","current.json")))
                throw new InvalidOperationException("DISASTER_RECOVERY_PENDING");
    }
    internal static void AssertNoPairing(string dataRoot)
    {
        foreach (var root in new[] { dataRoot, DefaultData }.Distinct(StringComparer.OrdinalIgnoreCase))
        {
            if (MarkerExists(Path.Combine(root,"setup","pairing-resume-v1","checkpoint.dpapi")))
                throw new InvalidOperationException("WINDOWS_PAIRING_PENDING");
            var state = Path.Combine(root,"setup","windows-services-state.json");
            if (!MarkerExists(state)) continue;
            try
            {
                AssertStablePairingState(File.ReadAllBytes(state));
            }
            catch (InvalidOperationException ex) when (ex.Message == "WINDOWS_PAIRING_PENDING") { throw; }
            catch { throw new InvalidOperationException("WINDOWS_PAIRING_STATE_UNVERIFIED"); }
        }
    }
    // The pinned lifecycle core runs in Windows PowerShell 5.1 and writes
    // valid UTF-8 JSON with a BOM. Strip only that marker, not malformed JSON.
    internal static JsonDocument ParseUtf8Json(byte[] bytes)
    {
        int offset = bytes.Length >= 3 && bytes[0] == 0xef && bytes[1] == 0xbb && bytes[2] == 0xbf ? 3 : 0;
        return JsonDocument.Parse(bytes.AsMemory(offset));
    }
    static void AssertStablePairingState(byte[] bytes)
    {
        using var doc = ParseUtf8Json(bytes);
        var el = doc.RootElement;
        if (el.ValueKind != JsonValueKind.Object) throw new InvalidOperationException();
        string Value(string key) => el.TryGetProperty(key, out var prop) && prop.ValueKind == JsonValueKind.String ? prop.GetString() ?? "" : "";
        var phase = Value("pairing_phase");
        bool pending = el.TryGetProperty("pending_pairing_id", out var pendingValue) &&
            (pendingValue.ValueKind != JsonValueKind.String || !string.IsNullOrEmpty(pendingValue.GetString()));
        if (pending || phase is "credentials_pending" or "confirm_pending" or "confirm_unknown" or "confirmed_start_pending")
            throw new InvalidOperationException("WINDOWS_PAIRING_PENDING");
        if (el.TryGetProperty("pairing_phase", out var phaseValue) && phaseValue.ValueKind != JsonValueKind.String)
            throw new InvalidOperationException();
        if (phase != "" && phase != "confirmed") throw new InvalidOperationException();
        if (phase == "confirmed" && (!el.TryGetProperty("paired", out var paired) || paired.ValueKind != JsonValueKind.True))
            throw new InvalidOperationException();
    }

    internal static void SelfTest()
    {
        static byte[] Encode(string value, bool bom) =>
            (bom ? new byte[] { 0xef, 0xbb, 0xbf } : Array.Empty<byte>()).Concat(System.Text.Encoding.UTF8.GetBytes(value)).ToArray();
        const string installed = "{\"format\":\"sokna-windows-services-install-state-v2\",\"package_owner\":\"windows-services-packaging\",\"package_version\":\"1.1.32\",\"paired\":false}";
        const string paired = "{\"format\":\"sokna-windows-services-install-state-v2\",\"paired\":true,\"pairing_phase\":\"confirmed\"}";
        foreach (bool bom in new[] { false, true })
        {
            AssertStablePairingState(Encode(installed,bom));
            AssertStablePairingState(Encode(paired,bom));
            foreach (string phase in new[] { "credentials_pending","confirm_pending","confirm_unknown","confirmed_start_pending" })
            {
                bool refused = false;
                try { AssertStablePairingState(Encode("{\"paired\":false,\"pairing_phase\":\""+phase+"\"}",bom)); }
                catch (InvalidOperationException ex) when (ex.Message=="WINDOWS_PAIRING_PENDING") { refused=true; }
                if (!refused) throw new InvalidOperationException("pairing_pending_guard_selftest_failed");
            }
            bool invalidRefused = false;
            try { AssertStablePairingState(Encode("{not json",bom)); }
            catch (JsonException) { invalidRefused=true; }
            if (!invalidRefused) throw new InvalidOperationException("pairing_json_guard_selftest_failed");
        }
    }
    public void Dispose()
    {
        if (held) { held = false; try { mutex.ReleaseMutex(); } finally { mutex.Dispose(); } }
    }
}
