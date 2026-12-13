using System.Security.Cryptography;
using System.Text.Json;
using System.Text.RegularExpressions;

namespace Sokna.Prerequisites.Setup;

internal sealed record PrerequisiteUpgradeJournal(
    string Format,
    int SchemaVersion,
    string Id,
    string Root,
    string BackupPath,
    string StagePath,
    string Identity,
    string PhpOriginal,
    string ApacheOriginal,
    string MariaOriginal,
    string Phase,
    bool DatabaseForwardIntent,
    string PhpTarget,
    string ApacheTarget,
    string MariaTarget,
    bool ApacheWasRunning,
    bool MariaWasRunning,
    string? WebRoot,
    string? WebVersionSha256,
    string? BackupManifestSha256,
    string? FailureCode,
    DateTime CreatedAtUtc,
    string? AcquisitionContractSha256 = null);

// Durable transaction boundary shared by the installer and its recovery path.
// Before DATABASE_FORWARD_INTENT a verified cold snapshot permits rollback.
// At and after that marker the database is forward-only and must be resumed.
internal static class PrerequisiteUpgradeTransaction
{
    private const string JournalFormat = "sokna-prerequisite-upgrade-journal-v3";
    private const string JournalName = "prerequisite-upgrade-journal.json";
    private static readonly string[] Phases =
    [
        "prepared", "services_stop_intent", "services_stopped", "backup_ready",
        "php_swap_intent", "php_swapped", "apache_swap_intent", "apache_swapped", "database_not_required",
        "database_forward_intent", "database_upgraded", "services_start_intent",
        "services_started", "committed", "rollback_intent", "rolled_back"
    ];

    internal static string JournalPath(string root) =>
        Path.Combine(Path.GetFullPath(root), "Infrastructure", JournalName);

    internal static bool IsTerminal(string phase) => phase is "committed" or "rolled_back";
    internal static bool IsForwardOnly(PrerequisiteUpgradeJournal journal) => journal.DatabaseForwardIntent;

    internal static bool CanRollback(PrerequisiteUpgradeJournal journal) =>
        !IsTerminal(journal.Phase) && journal.Phase != "rollback_intent" && !journal.DatabaseForwardIntent;

    internal static bool PendingOrUnreadable(string root)
    {
        try { return Read(root) is { } journal && !IsTerminal(journal.Phase); }
        catch { return true; }
    }

    internal static void RequireNoPending(string root)
    {
        if (PendingOrUnreadable(root))
            throw new InvalidOperationException("PREREQUISITE_UPGRADE_RECOVERY_REQUIRED");
    }

    internal static PrerequisiteUpgradeJournal? Read(string root)
    {
        root = Full(root);
        var path = JournalPath(root);
        if (PrerequisiteInspection.IsReparsePath(path))
            throw new InvalidDataException("PREREQUISITE_UPGRADE_JOURNAL_REPARSE");
        if (!File.Exists(path)) return null;
        var info = new FileInfo(path);
        if (info.Length is <= 0 or > 65536)
            throw new InvalidDataException("PREREQUISITE_UPGRADE_JOURNAL_SIZE");

        PrerequisiteUpgradeJournal? value;
        try { value = JsonSerializer.Deserialize<PrerequisiteUpgradeJournal>(File.ReadAllBytes(path)); }
        catch (Exception ex) when (ex is JsonException or IOException)
        { throw new InvalidDataException("PREREQUISITE_UPGRADE_JOURNAL_INVALID", ex); }

        if (value is null ||
            value.Format != JournalFormat ||
            value.SchemaVersion != 3 ||
            !Regex.IsMatch(value.Id ?? "", @"\A[0-9a-f]{32}\z") ||
            !Regex.IsMatch(value.Identity ?? "", @"\A[0-9A-Fa-f]{64}\z") ||
            !ValidVersion(value.PhpOriginal) || !ValidVersion(value.ApacheOriginal) || !ValidVersion(value.MariaOriginal) ||
            !Phases.Contains(value.Phase, StringComparer.Ordinal) ||
            !SamePath(value.Root, root) ||
            !SamePath(value.BackupPath, Path.Combine(root, "Backups", "PrerequisiteUpgrade", value.Id ?? string.Empty)) ||
            !SamePath(value.StagePath, Path.Combine(root, "Infrastructure", ".prerequisite-upgrade", value.Id ?? string.Empty)) ||
            !ValidVersion(value.PhpTarget) ||
            !ValidVersion(value.ApacheTarget) ||
            !ValidVersion(value.MariaTarget) ||
            (value.DatabaseForwardIntent && value.Phase is not ("database_forward_intent" or "database_upgraded" or "services_start_intent" or "services_started" or "committed")) ||
            (!value.DatabaseForwardIntent && (value.Phase is "database_forward_intent" or "database_upgraded")) ||
            (value.WebVersionSha256 is not null && !Regex.IsMatch(value.WebVersionSha256, @"\A[0-9A-Fa-f]{64}\z")) ||
            (value.BackupManifestSha256 is not null && !Regex.IsMatch(value.BackupManifestSha256, @"\A[0-9A-Fa-f]{64}\z")) ||
            (Array.IndexOf(Phases, value.Phase) >= Array.IndexOf(Phases, "backup_ready") &&
             value.Phase is not ("rollback_intent" or "rolled_back") && value.BackupManifestSha256 is null) ||
            (value.AcquisitionContractSha256 is not null && !Regex.IsMatch(value.AcquisitionContractSha256, @"\A[0-9A-Fa-f]{64}\z")) ||
            value.CreatedAtUtc == default)
            throw new InvalidDataException("PREREQUISITE_UPGRADE_JOURNAL_INVALID");

        if (value.WebRoot is not null && !Path.IsPathFullyQualified(value.WebRoot))
            throw new InvalidDataException("PREREQUISITE_UPGRADE_WEB_POINTER_INVALID");
        return value;
    }

    internal static PrerequisiteUpgradeJournal Begin(
        string root,
        string identity,
        string phpOriginal,
        string apacheOriginal,
        string mariaOriginal,
        string phpTarget,
        string apacheTarget,
        string mariaTarget,
        bool apacheWasRunning,
        bool mariaWasRunning,
        string? webRoot,
        string? webVersionSha256,
        string? acquisitionContractSha256 = null)
    {
        root = Full(root);
        var normalizedIdentity = identity ?? throw new InvalidDataException("PREREQUISITE_UPGRADE_IDENTITY_INVALID");
        if (!Regex.IsMatch(normalizedIdentity, @"\A[0-9A-Fa-f]{64}\z") ||
            !ValidVersion(phpOriginal) || !ValidVersion(apacheOriginal) || !ValidVersion(mariaOriginal) ||
            !ValidVersion(phpTarget) || !ValidVersion(apacheTarget) || !ValidVersion(mariaTarget))
            throw new InvalidDataException("PREREQUISITE_UPGRADE_IDENTITY_INVALID");

        var previous = Read(root);
        if (previous is { } p && !IsTerminal(p.Phase))
            throw new InvalidOperationException("PREREQUISITE_UPGRADE_RECOVERY_REQUIRED");

        var id = Guid.NewGuid().ToString("N");
        var entry = new PrerequisiteUpgradeJournal(
            JournalFormat, 3, id, root,
            Path.Combine(root, "Backups", "PrerequisiteUpgrade", id),
            Path.Combine(root, "Infrastructure", ".prerequisite-upgrade", id),
            normalizedIdentity.ToUpperInvariant(), Core(phpOriginal), Core(apacheOriginal), Core(mariaOriginal),
            "prepared", false, Core(phpTarget), Core(apacheTarget), Core(mariaTarget),
            apacheWasRunning, mariaWasRunning, webRoot, webVersionSha256,
            null, null, DateTime.UtcNow, acquisitionContractSha256);
        Write(root, entry);
        return entry;
    }

    internal static PrerequisiteUpgradeJournal Advance(
        string root,
        PrerequisiteUpgradeJournal current,
        string next,
        string? backupManifestSha256 = null,
        string? failureCode = null)
    {
        root = Full(root);
        var disk = Read(root);
        if (disk != current)
            throw new InvalidOperationException("PREREQUISITE_UPGRADE_JOURNAL_CHANGED");
        if (!Phases.Contains(next, StringComparer.Ordinal))
            throw new InvalidOperationException("PREREQUISITE_UPGRADE_PHASE_UNKNOWN");

        bool allowed = next switch
        {
            "services_stop_intent" => current.Phase == "prepared",
            "services_stopped" => current.Phase == "services_stop_intent",
            "backup_ready" => current.Phase == "services_stopped",
            "php_swap_intent" => current.Phase == "backup_ready",
            "php_swapped" => current.Phase == "php_swap_intent",
            "apache_swap_intent" => current.Phase == "php_swapped",
            "apache_swapped" => current.Phase == "apache_swap_intent",
            "database_not_required" => current.Phase == "apache_swapped",
            "database_forward_intent" => current.Phase == "apache_swapped",
            "database_upgraded" => current.Phase == "database_forward_intent",
            "services_start_intent" => current.Phase is "database_upgraded" or "database_not_required",
            "services_started" => current.Phase == "services_start_intent",
            "committed" => current.Phase == "services_started",
            "rollback_intent" => CanRollback(current),
            "rolled_back" => current.Phase == "rollback_intent",
            _ => false
        };
        if (!allowed)
            throw new InvalidOperationException(
                IsForwardOnly(current) && next == "rollback_intent"
                    ? "PREREQUISITE_DATABASE_FORWARD_ONLY"
                    : "PREREQUISITE_UPGRADE_PHASE_TRANSITION_INVALID");

        if (next == "backup_ready" &&
            (backupManifestSha256 is null || !Regex.IsMatch(backupManifestSha256, @"\A[0-9A-Fa-f]{64}\z")))
            throw new InvalidDataException("PREREQUISITE_UPGRADE_BACKUP_MANIFEST_REQUIRED");

        var updated = current with
        {
            Phase = next,
            DatabaseForwardIntent = current.DatabaseForwardIntent || next == "database_forward_intent",
            BackupManifestSha256 = backupManifestSha256 ?? current.BackupManifestSha256,
            FailureCode = failureCode
        };
        Write(root, updated);
        return updated;
    }

    internal static void Write(string root, PrerequisiteUpgradeJournal value)
    {
        root = Full(root);
        if (!SamePath(value.Root, root) ||
            !SamePath(value.BackupPath, Path.Combine(root, "Backups", "PrerequisiteUpgrade", value.Id)) ||
            !SamePath(value.StagePath, Path.Combine(root, "Infrastructure", ".prerequisite-upgrade", value.Id)))
            throw new InvalidDataException("PREREQUISITE_UPGRADE_JOURNAL_PATH_INVALID");

        if (!Regex.IsMatch(value.Id ?? "", @"\A[0-9a-f]{32}\z") ||
            !Phases.Contains(value.Phase, StringComparer.Ordinal))
            throw new InvalidDataException("PREREQUISITE_UPGRADE_JOURNAL_INVALID");
        var path = JournalPath(root);
        var parent = Path.GetDirectoryName(path)!;
        if (PrerequisiteInspection.IsReparsePath(parent) || PrerequisiteInspection.IsReparsePath(path))
            throw new InvalidDataException("PREREQUISITE_UPGRADE_JOURNAL_REPARSE");
        Directory.CreateDirectory(parent);
        if (PrerequisiteInspection.IsReparsePath(parent) || PrerequisiteInspection.IsReparsePath(path))
            throw new InvalidDataException("PREREQUISITE_UPGRADE_JOURNAL_REPARSE");

        var temp = path + "." + Guid.NewGuid().ToString("N") + ".tmp";
        try
        {
            var bytes = JsonSerializer.SerializeToUtf8Bytes(value);
            using (var stream = new FileStream(temp, FileMode.CreateNew, FileAccess.Write, FileShare.None,
                       4096, FileOptions.WriteThrough))
            {
                stream.Write(bytes);
                stream.Flush(true);
            }
            File.Move(temp, path, true);
            var readback = Read(root);
            if (readback != value)
                throw new IOException("PREREQUISITE_UPGRADE_JOURNAL_READBACK");
        }
        finally
        {
            try { if (File.Exists(temp)) File.Delete(temp); } catch { }
        }
    }

    internal static void RequireAcquisitionContract(PrerequisiteUpgradeJournal journal,string actual)
    {
        if(journal.AcquisitionContractSha256 is null || !string.Equals(journal.AcquisitionContractSha256,actual,StringComparison.OrdinalIgnoreCase))
            throw new InvalidOperationException("PREREQUISITE_UPGRADE_ACQUISITION_CONTRACT_MISMATCH");
    }

    internal static int SelfTest()
    {
        var root = Path.Combine(Path.GetTempPath(), "sokna-prerequisite-upgrade-journal-" + Guid.NewGuid().ToString("N"));
        Directory.CreateDirectory(Path.Combine(root, "Infrastructure"));
        try
        {
            var identity = Convert.ToHexString(SHA256.HashData("fixture-identity"u8));
            var first = Begin(root, identity, "8.2.34", "2.4.71", "11.4.12", "8.5.13", "2.4.72", "11.4.14", true, true, null, null);
            if (first.Phase != "prepared" || !CanRollback(first) || IsForwardOnly(first)) return 101;
            first = Advance(root, first, "services_stop_intent");
            first = Advance(root, first, "services_stopped");
            first = Advance(root, first, "backup_ready", new string('A', 64));
            first = Advance(root, first, "php_swap_intent");
            first = Advance(root, first, "php_swapped");
            first = Advance(root, first, "apache_swap_intent");
            first = Advance(root, first, "apache_swapped");
            if (!CanRollback(first)) return 102;
            first = Advance(root, first, "rollback_intent", failureCode: "FIXTURE_PRE_BOUNDARY_FAILURE");
            first = Advance(root, first, "rolled_back");
            if (Read(root)?.Phase != "rolled_back" || PendingOrUnreadable(root)) return 103;

            var second = Begin(root, identity, "8.2.34", "2.4.71", "11.4.12", "8.5.13", "2.4.72", "11.4.14", true, true, null, null, new string('D',64));
            RequireAcquisitionContract(Read(root)!,new string('D',64));
            try{RequireAcquisitionContract(Read(root)!,new string('E',64));return 109;}catch(InvalidOperationException ex)when(ex.Message=="PREREQUISITE_UPGRADE_ACQUISITION_CONTRACT_MISMATCH"){}
            try{RequireAcquisitionContract(first,new string('D',64));return 110;}catch(InvalidOperationException ex)when(ex.Message=="PREREQUISITE_UPGRADE_ACQUISITION_CONTRACT_MISMATCH"){}
            second = Advance(root, second, "services_stop_intent");
            second = Advance(root, second, "services_stopped");
            second = Advance(root, second, "backup_ready", new string('B', 64));
            second = Advance(root, second, "php_swap_intent");
            second = Advance(root, second, "php_swapped");
            second = Advance(root, second, "apache_swap_intent");
            second = Advance(root, second, "apache_swapped");
            second = Advance(root, second, "database_forward_intent");
            if (CanRollback(second) || !IsForwardOnly(second)) return 104;
            try { Advance(root, second, "rollback_intent"); return 105; }
            catch (InvalidOperationException ex) when (ex.Message == "PREREQUISITE_DATABASE_FORWARD_ONLY") { }
            second = Advance(root, second, "database_upgraded");
            second = Advance(root, second, "services_start_intent");
            second = Advance(root, second, "services_started");
            second = Advance(root, second, "committed");
            if (Read(root)?.Phase != "committed" || PendingOrUnreadable(root)) return 106;

            var third=Begin(root,identity,"8.2.34","2.4.71","11.4.14","8.5.13","2.4.72","11.4.14",true,true,null,null);
            third=Advance(root,third,"services_stop_intent");
            third=Advance(root,third,"services_stopped");
            third=Advance(root,third,"backup_ready",new string('C',64));
            third=Advance(root,third,"php_swap_intent");
            third=Advance(root,third,"php_swapped");
            third=Advance(root,third,"apache_swap_intent");
            third=Advance(root,third,"apache_swapped");
            third=Advance(root,third,"database_not_required");
            third=Advance(root,third,"services_start_intent");
            third=Advance(root,third,"services_started");
            if(!CanRollback(third)||IsForwardOnly(third))return 108;
            third=Advance(root,third,"rollback_intent");
            third=Advance(root,third,"rolled_back");

            File.WriteAllText(JournalPath(root), "{}");
            try { Read(root); return 107; }
            catch (InvalidDataException) { }
            return 0;
        }
        finally
        {
            try { Directory.Delete(root, true); } catch { }
        }
    }

    private static string Full(string value) => Path.TrimEndingDirectorySeparator(Path.GetFullPath(value));
    private static bool SamePath(string a, string b) =>
        string.Equals(Full(a), Full(b), StringComparison.OrdinalIgnoreCase);
    private static bool ValidVersion(string value) =>
        Regex.IsMatch(value ?? "", @"\A\d+\.\d+\.\d+(?:-[0-9A-Za-z.-]+)?\z");
    private static string Core(string value) => Regex.Match(value, @"\A\d+\.\d+\.\d+").Value;
}
