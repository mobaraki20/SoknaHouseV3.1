using System.Security.Cryptography;
using Sokna.Maintenance.Core;

var tests = 0;
void Need(bool ok, string message)
{
    if (!ok) throw new Exception(message);
    tests++;
}
var root = Path.Combine(Path.GetTempPath(), "sokna-hh-overlay-readonly-" + Guid.NewGuid().ToString("N"));
Directory.CreateDirectory(root);
try
{
    using var resource = typeof(StableLocalRecoveryOverlayRepair).Assembly
        .GetManifestResourceStream("Sokna.Maintenance.Core.StableLocalRecoveryPhp")
        ?? throw new Exception("Trusted resource missing");
    using var ms = new MemoryStream();
    resource.CopyTo(ms);
    var bytes = ms.ToArray();
    var trusted = SHA256.HashData(bytes);
    var sourceBytes = File.ReadAllBytes("windows/maintenance/src/Sokna.Maintenance.Core/StableLocalRecovery.php");
    Console.WriteLine("TRUSTED_RESOURCE_LENGTH=" + bytes.Length +
        " TRUSTED_RESOURCE_SHA=" + Convert.ToHexString(trusted).ToLowerInvariant() +
        " CHECKOUT_SOURCE_LENGTH=" + sourceBytes.Length +
        " CHECKOUT_SOURCE_SHA=" + Convert.ToHexString(SHA256.HashData(sourceBytes)).ToLowerInvariant());
    Need(Convert.ToHexString(trusted).ToLowerInvariant() ==
        "fd36bf0170a357aa3d0a283e9989fa0b442607f238bb70b659c2def8f5791598",
        "0330 maintenance resource hash diverged from owner field observed hash");
    Need(bytes.Length == 7303, "0330 embedded resource length drift");
    var active = Path.Combine(root, "releases", "slot-a", "public");
    var persistent = Path.Combine(root, "persistent", "public");
    Directory.CreateDirectory(active);
    Directory.CreateDirectory(persistent);
    var activeFile = Path.Combine(active, "local-recovery.php");
    var persistentFile = Path.Combine(persistent, "local-recovery.php");
    File.WriteAllBytes(activeFile, bytes);
    File.WriteAllBytes(persistentFile, bytes);
    Need(StableLocalRecoveryReadOnlyDiagnostics.InspectFile(activeFile, trusted, "ACTIVE_SLOT") ==
        "VERIFIED", "valid physical slot rejected");
    Need(StableLocalRecoveryReadOnlyDiagnostics.InspectFile(persistentFile, trusted, "PERSISTENT") ==
        "VERIFIED", "valid persistent overlay rejected");
    File.WriteAllBytes(activeFile, new byte[] { 1, 2, 3 });
    Need(StableLocalRecoveryReadOnlyDiagnostics.InspectFile(activeFile, trusted, "ACTIVE_SLOT") ==
        "STABLE_RECOVERY_DIAG_ACTIVE_SLOT_SHA_MISMATCH", "wrong physical slot hash not identified");
    File.Delete(activeFile);
    Need(StableLocalRecoveryReadOnlyDiagnostics.InspectFile(activeFile, trusted, "ACTIVE_SLOT") ==
        "STABLE_RECOVERY_DIAG_ACTIVE_SLOT_FILE_MISSING", "missing physical file not identified");
    Directory.CreateDirectory(activeFile);
    Need(StableLocalRecoveryReadOnlyDiagnostics.InspectFile(activeFile, trusted, "ACTIVE_SLOT") ==
        "STABLE_RECOVERY_DIAG_ACTIVE_SLOT_IS_DIRECTORY", "directory masquerading as php not identified");
    var missing = Path.Combine(root, "not-existing", "public", "local-recovery.php");
    Need(StableLocalRecoveryReadOnlyDiagnostics.InspectFile(missing, trusted, "ACTIVE_SLOT") ==
        "STABLE_RECOVERY_DIAG_ACTIVE_SLOT_PARENT_MISSING", "missing parent not identified");
    Need(StableLocalRecoveryReadOnlyDiagnostics.InspectFile(persistentFile, trusted, "PERSISTENT") ==
        "VERIFIED", "diagnosis mutated persistent valid bytes");
    Need(SHA256.HashData(File.ReadAllBytes(persistentFile)).SequenceEqual(trusted),
        "diagnosis mutated persistent bytes");
    Console.WriteLine("PASS read-only recovery field test assertions=" + tests +
        " trusted_sha=" + Convert.ToHexString(trusted).ToLowerInvariant());
}
finally
{
    Directory.Delete(root, recursive: true);
}
