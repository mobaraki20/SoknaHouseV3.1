using Microsoft.Win32;
using Sokna.Maintenance.Core;

namespace Sokna.Prerequisites.Setup;

// Use the very same file-handle lease and path contract as Maintenance.
// This helper does not stop or register Maintenance and does not create its
// state on standalone clean installations.
internal static class PrerequisiteMutationScope
{
    private const string SupervisorServiceKey = @"SYSTEM\CurrentControlSet\Services\SoknaMaintenanceSupervisor";

    internal static IDisposable? Acquire(string owner)
    {
        using var key = Registry.LocalMachine.OpenSubKey(SupervisorServiceKey);
        var root = MaintenancePaths.DefaultDataRoot();
        if (key != null)
        {
            var image = key.GetValue("ImagePath") as string;
            if (string.IsNullOrWhiteSpace(image))
                throw new InvalidOperationException("MAINTENANCE_SUPERVISOR_IMAGE_UNVERIFIED");
            root = ResolveDataRoot(MariaBindPolicy.Argv(Environment.ExpandEnvironmentVariables(image)), root);
        }
        root = RequireFixedPath(root);
        if (!RequirePhysicalDirectory(root))
        {
            if (key != null) throw new InvalidOperationException("MAINTENANCE_DATA_ROOT_UNAVAILABLE");
            return null;
        }
        var paths = new MaintenancePaths(root);
        RequirePhysicalDirectory(paths.UpdateRoot);
        // Reject even dangling or non-directory reparse objects before Acquire.
        RequirePhysicalPath(paths.MachineMutationLockPath);
        return MachineMutationLease.Acquire(paths, owner);
    }

    internal static string ResolveDataRoot(string[] argv, string defaultRoot)
    {
        if (argv.Length == 0 || !Path.IsPathFullyQualified(argv[0]) ||
            !string.Equals(Path.GetFileName(argv[0]), "SoknaMaintenanceSupervisor.exe", StringComparison.OrdinalIgnoreCase))
            throw new InvalidOperationException("MAINTENANCE_SUPERVISOR_IMAGE_UNVERIFIED");
        string? configured = null;
        for (int i = 1; i < argv.Length; i++)
        {
            if (!string.Equals(argv[i], "--data-root", StringComparison.OrdinalIgnoreCase)) continue;
            if (configured != null || ++i >= argv.Length || !Path.IsPathFullyQualified(argv[i]))
                throw new InvalidOperationException("MAINTENANCE_DATA_ROOT_UNVERIFIED");
            configured = argv[i];
        }
        return configured ?? defaultRoot;
    }

    private static string RequireFixedPath(string path)
    {
        if (!Path.IsPathFullyQualified(path)) throw new InvalidOperationException("MAINTENANCE_DATA_ROOT_UNVERIFIED");
        var full = Path.GetFullPath(path);
        var volume = Path.GetPathRoot(full);
        if (volume == null || volume.Length != 3 || volume[1] != ':' ||
            full.Length <= volume.Length || new DriveInfo(volume).DriveType != DriveType.Fixed)
            throw new InvalidOperationException("MAINTENANCE_DATA_ROOT_UNVERIFIED");
        return full;
    }

    private static FileAttributes? RequirePhysicalPath(string path)
    {
        FileAttributes? actual = null;
        for (string? p = path; p != null; p = Path.GetDirectoryName(p))
        {
            FileAttributes attr;
            try { attr = File.GetAttributes(p); }
            catch (FileNotFoundException) { continue; }
            catch (DirectoryNotFoundException) { continue; }
            if ((attr & FileAttributes.ReparsePoint) != 0)
                throw new InvalidOperationException("MAINTENANCE_MUTATION_LEASE_REPARSE_PATH");
            if (string.Equals(p, path, StringComparison.OrdinalIgnoreCase)) actual = attr;
            else if ((attr & FileAttributes.Directory) == 0)
                throw new InvalidOperationException("MAINTENANCE_MUTATION_LEASE_INVALID_PATH");
        }
        return actual;
    }

    private static bool RequirePhysicalDirectory(string path)
    {
        var attr = RequirePhysicalPath(path);
        if (attr is null) return false;
        if ((attr.Value & FileAttributes.Directory) == 0)
            throw new InvalidOperationException("MAINTENANCE_MUTATION_LEASE_INVALID_PATH");
        return true;
    }

    // Disposable fixture only: never interrogate or alter the host service.
    internal static int SelfTest()
    {
        var root = Path.Combine(Path.GetTempPath(), "sokna-prerequisite-lease-" + Guid.NewGuid().ToString("N"));
        Directory.CreateDirectory(root);
        try
        {
            var exe = Path.Combine(root, "SoknaMaintenanceSupervisor.exe");
            var custom = Path.Combine(root, "custom data");
            if (ResolveDataRoot(new[] { exe }, root) != root) return 111;
            if (ResolveDataRoot(new[] { exe, "--data-root", custom, "--port", "17631" }, root) != custom) return 112;
            try { ResolveDataRoot(new[] { exe, "--data-root", custom, "--data-root", root }, root); return 113; }
            catch (InvalidOperationException) { }
            try { ResolveDataRoot(new[] { exe, "--data-root", "relative" }, root); return 114; }
            catch (InvalidOperationException) { }
            var paths = new MaintenancePaths(root);
            using (MachineMutationLease.Acquire(paths, "maintenance-fixture"))
            {
                try { using var other = MachineMutationLease.Acquire(paths, "prerequisites-fixture"); return 115; }
                catch (InvalidOperationException ex) when (ex.Message == MachineMutationLease.ConflictCode) { }
            }
            if (!File.Exists(paths.MachineMutationLockPath)) return 116;
            using (MachineMutationLease.Acquire(paths, "prerequisites-fixture")) { }
            if (!File.Exists(paths.MachineMutationLockPath)) return 117;
            if (RequirePhysicalDirectory(Path.Combine(root, "missing"))) return 118;
            var file = Path.Combine(root, "not-a-directory");
            File.WriteAllText(file, "fixture");
            try { RequirePhysicalDirectory(file); return 119; }
            catch (InvalidOperationException) { }
            return 0;
        }
        finally { Directory.Delete(root, true); }
    }
}
