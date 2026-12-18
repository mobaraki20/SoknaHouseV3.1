using Microsoft.Win32;
using System.Diagnostics;

namespace Sokna.Prerequisites.Setup;

// The VC redistributable is a machine-wide shared vendor component, not a
// SOKNA service. Never uninstall it, alter its registry, or downgrade it.
internal static class VcRuntimePolicy
{
    internal enum Action { Preserve, Install, Repair, Refuse }
    internal sealed record Observation(Version? Registered, bool RegistrationValid, Version[] Files, bool AllFilesPresent);
    private static readonly string[] Names = ["vcruntime140.dll","vcruntime140_1.dll","msvcp140.dll"];

    internal static Action Decide(Observation o, Version target)
    {
        if(!o.RegistrationValid)return Action.Refuse;
        if(o.Registered is { } current)
        {
            if(current>=target)
            {
                if(o.AllFilesPresent && o.Files.All(v=>v>=target))return Action.Preserve;
                if(current>target || o.Files.Any(v=>v>target))return Action.Refuse;
                return Action.Repair;
            }
        }
        // An unregistered or older installation with newer system DLLs is
        // ambiguous. Do not run a lower-version installer over those files.
        return o.Files.Any(v=>v>target)?Action.Refuse:Action.Install;
    }

    internal static Observation Observe()
    {
        using var machine=RegistryKey.OpenBaseKey(RegistryHive.LocalMachine,RegistryView.Registry64);
        using var key=machine.OpenSubKey(@"SOFTWARE\Microsoft\VisualStudio\14.0\VC\Runtimes\x64");
        Version? registered=null;bool valid=true;
        if(key!=null)
        {
            var installed=key.GetValue("Installed");
            var raw=key.GetValue("Version") as string;
            if(installed is int n && n==1 && Version.TryParse(raw?.TrimStart('v','V'),out var parsed)
                && parsed.Major==14 && parsed.Revision>=0)registered=parsed;
            else if(installed is not int zero || zero!=0 || !string.IsNullOrEmpty(raw))valid=false;
        }
        var files=new List<Version>();
        foreach(var name in Names)
        {
            var path=Path.Combine(Environment.SystemDirectory,name);
            if(!File.Exists(path))continue;
            var f=FileVersionInfo.GetVersionInfo(path);
            if(f.FileMajorPart!=14){valid=false;continue;}
            files.Add(new Version(f.FileMajorPart,f.FileMinorPart,f.FileBuildPart,f.FilePrivatePart));
        }
        return new(registered,valid,files.ToArray(),files.Count==Names.Length);
    }

    internal static Version Target(LockedArtifact a)
    {
        if(a.Dependency!="vc_runtime" || !Version.TryParse(a.Version,out var target) || target.Major!=14 || target.Revision<0 ||
           a.FileName!="VC_redist.x64.exe" || !a.Authenticode.Required || a.Authenticode.PublisherContains!="Microsoft Corporation")
            throw new InvalidOperationException("VC_RUNTIME_LOCK_INVALID");
        return target;
    }

    // Pure decision matrix; no system mutation or simulated native success.
    internal static int SelfTest()
    {
        var t=new Version(14,51,36247,0);var low=new Version(14,40,1,0);var high=new Version(14,52,1,0);
        Observation O(Version? v,bool ok,Version[] f,bool all)=>new(v,ok,f,all);
        var cases=new[]{
            (O(null,true,[],false),Action.Install),
            (O(low,true,[low,low,low],true),Action.Install),
            (O(t,true,[t,t,t],true),Action.Preserve),
            (O(high,true,[high,high,high],true),Action.Preserve),
            (O(t,true,[t],false),Action.Repair),
            (O(high,true,[high],false),Action.Refuse),
            (O(null,true,[high],false),Action.Refuse),
            (O(low,true,[high],false),Action.Refuse),
            (O(null,false,[],false),Action.Refuse),
            (O(t,true,[t,low,low],true),Action.Repair)
        };
        return cases.All(c=>Decide(c.Item1,t)==c.Item2)?0:1;
    }
}
