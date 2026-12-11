using System.Security.Cryptography;

namespace Sokna.Maintenance.Core;

/// <summary>
/// Read-only, bounded, path-free diagnosis of the installed stable recovery pair.
/// This code NEVER accepts a package or repairs any file. Only the existing
/// StableLocalRecoveryOverlayRepair can alter verified installation state.
/// </summary>
public static class StableLocalRecoveryReadOnlyDiagnostics
{
    private const string Resource = "Sokna.Maintenance.Core.StableLocalRecoveryPhp";
    private static readonly string Relative = Path.Combine("public", "local-recovery.php");

    public static string Summarize(MaintenancePaths paths)
    {
        try
        {
            if (!File.Exists(paths.InstalledReleaseIdentityPath))
                return "STABLE_RECOVERY_DIAG_IDENTITY_MISSING";
            var layout = new LocalSlotManager(paths).InspectCurrent();
            if (!layout.WebIsReparsePoint || layout.ActiveSlotTarget is null)
                return "STABLE_RECOVERY_DIAG_ACTIVE_SLOT_UNBOUND";
            var web = Path.GetFullPath(layout.WebRoot);
            var slot = Path.GetFullPath(layout.ActiveSlotTarget);
            var target = new DirectoryInfo(web).ResolveLinkTarget(true)?.FullName;
            if (target is null || !string.Equals(Path.GetFullPath(target), slot, StringComparison.OrdinalIgnoreCase))
                return "STABLE_RECOVERY_DIAG_WEB_JUNCTION_TARGET_MISMATCH";
            using var resource = typeof(StableLocalRecoveryOverlayRepair).Assembly
                .GetManifestResourceStream(Resource);
            if (resource is null)
                return "STABLE_RECOVERY_DIAG_TRUSTED_RESOURCE_MISSING";
            using var buffer = new MemoryStream();
            resource.CopyTo(buffer);
            if (buffer.Length is < 100 or > 65536)
                return "STABLE_RECOVERY_DIAG_TRUSTED_RESOURCE_SIZE_INVALID";
            var expected = SHA256.HashData(buffer.ToArray());
            var persistent = Path.Combine(layout.PackageRoot, "LocalWeb", "persistent");
            var check = InspectFile(Path.Combine(persistent, Relative), expected, "PERSISTENT");
            if (check != "VERIFIED") return check;
            check = InspectFile(Path.Combine(slot, Relative), expected, "ACTIVE_SLOT");
            if (check != "VERIFIED") return check;
            check = InspectFile(Path.Combine(web, Relative), expected, "WEB_ALIAS");
            if (check != "VERIFIED") return check;
            return "STABLE_RECOVERY_DIAG_ALL_THREE_OVERLAYS_TRUSTED_AT_SNAPSHOT";
        }
        catch (Exception ex) when (ex is IOException or UnauthorizedAccessException or
                                   InvalidDataException or CryptographicException or
                                   ArgumentException)
        {
            // Never emit a filesystem path, exception message, secrets, or a
            // potentially sensitive file's content into the operation receipt.
            return "STABLE_RECOVERY_DIAG_LAYOUT_OR_READ_UNAVAILABLE";
        }
    }

    public static string InspectFile(string path, byte[] trustedHash, string kind)
    {
        if (kind is not ("PERSISTENT" or "ACTIVE_SLOT" or "WEB_ALIAS"))
            throw new ArgumentException("Invalid recovery path kind", nameof(kind));
        if (trustedHash.Length != 32)
            throw new ArgumentException("Trusted SHA256 must be 32 bytes", nameof(trustedHash));
        try
        {
            var parent = Path.GetDirectoryName(path);
            if (parent is null || !Directory.Exists(parent))
                return "STABLE_RECOVERY_DIAG_" + kind + "_PARENT_MISSING";
            // The Web alias intentionally lives below the validated junction.
            // Its immediate public directory must still be a real directory.
            if ((File.GetAttributes(parent) & FileAttributes.ReparsePoint) != 0)
                return "STABLE_RECOVERY_DIAG_" + kind + "_PARENT_REDIRECTED";
            if (Directory.Exists(path))
                return "STABLE_RECOVERY_DIAG_" + kind + "_IS_DIRECTORY";
            if (!File.Exists(path))
                return "STABLE_RECOVERY_DIAG_" + kind + "_FILE_MISSING";
            if ((File.GetAttributes(path) & FileAttributes.ReparsePoint) != 0)
                return "STABLE_RECOVERY_DIAG_" + kind + "_FILE_REDIRECTED";
            if (new FileInfo(path).Length > 65536)
                return "STABLE_RECOVERY_DIAG_" + kind + "_FILE_TOO_LARGE";
            if (!CryptographicOperations.FixedTimeEquals(
                    SHA256.HashData(File.ReadAllBytes(path)), trustedHash))
                return "STABLE_RECOVERY_DIAG_" + kind + "_SHA_MISMATCH";
            return "VERIFIED";
        }
        catch (Exception ex) when (ex is IOException or UnauthorizedAccessException or
                                   InvalidDataException or CryptographicException or
                                   ArgumentException)
        {
            return "STABLE_RECOVERY_DIAG_" + kind + "_READ_ERROR";
        }
    }
}
