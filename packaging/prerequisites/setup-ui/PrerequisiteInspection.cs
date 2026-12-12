using Microsoft.Win32;
using System.Diagnostics;
using System.Security.AccessControl;
using System.Security.Principal;
using System.Text;
using System.Text.Json;
using System.Text.RegularExpressions;

namespace Sokna.Prerequisites.Setup;

// Read-only detection. No PHP execution, setup requests, credentials in receipts,
// automatic adoption, migrations, directory creation, or service modification.
internal sealed record PathLinkObservation(string Path,string Scope,string Status,string? Target);
internal sealed record RegisteredService(string Name,string Status,string? Executable,string? Config,string? Root,string? Error);
internal sealed record InstallMarkers(string State,bool ConfigPresent,bool LockPresent,bool BindingPresent,bool LockValid,bool BindingValid,bool BindingCurrent,bool Legacy,string? AppData,string? WebVersion,string? Error)
{
    public string? LocalOrigin { get; init; }
    public string DbEndpointStatus { get; init; }="unknown";
    public string? IdentityStage { get; init; }
    public string? IdentityDetail { get; init; }
    public int? SyntaxOffset { get; init; }
}
internal sealed record InstallObservation(string SelectedRoot,string? DetectedRoot,RegisteredService Apache,RegisteredService Maria,string? DocumentRoot,int? ActualPort,bool? Wildcard,string? ActualData,string DataStatus,InstallMarkers Web,string State,string Reason,bool StandardLayout,bool CanInstall,bool CanRepair,bool CanRecover,bool CanEnableLan,string? LanNetwork,bool? LanEnabled,string StateStatus)
{
    public int? SavedPort { get; init; }
    public bool OriginMatches { get; init; }
    public string? LastOperation { get; init; }
    public string[] LayoutIssues { get; init; }=Array.Empty<string>();
    public bool RetainedLinkedRepair { get; init; }
    public bool RetainedServiceRecovery { get; init; }
    public string OriginStatus { get; init; }="unknown";
    public PathLinkObservation[] PathLinks { get; init; }=Array.Empty<PathLinkObservation>();
    public string MariaRepairReason { get; init; }="not_verified";
    public string ApacheLanReason { get; init; }="not_verified";
    public bool CanDisableLan { get; init; }
    public bool MariaLanOwner { get; init; }
    public string? ResolvedWebRoot { get; init; }
    public string? WebResolutionDetail { get; init; }
    public string? ApacheTopologyDetail { get; init; }
    public string[] LanWarnings { get; init; }=Array.Empty<string>();
}

internal static class PrerequisiteInspection
{
    internal static bool ReplacementPlanUnchanged(InstallObservation before, InstallObservation after)
    {
        return !before.RetainedLinkedRepair && !after.RetainedLinkedRepair && !before.RetainedServiceRecovery && !after.RetainedServiceRecovery &&
            before.StandardLayout && after.StandardLayout &&
            Same(before.SelectedRoot, after.SelectedRoot) &&
            before.Apache == after.Apache && before.Maria == after.Maria &&
            before.Web == after.Web && before.ActualPort == after.ActualPort &&
            before.SavedPort == after.SavedPort && before.Wildcard == after.Wildcard &&
            before.DataStatus == after.DataStatus && before.StateStatus == after.StateStatus &&
            before.LanEnabled == after.LanEnabled && before.LanNetwork == after.LanNetwork &&
            before.CanInstall == after.CanInstall && before.CanRepair == after.CanRepair &&
            before.CanRecover == after.CanRecover;
    }

    internal static string? Full(string? value)
    {
        if(string.IsNullOrWhiteSpace(value))return null;
        try { var x=Environment.ExpandEnvironmentVariables(value.Trim().Trim('"'));return Path.IsPathFullyQualified(x)?Path.TrimEndingDirectorySeparator(Path.GetFullPath(x)):null; }catch{return null;}
    }
    internal static bool Same(string? a,string? b) => Full(a) is { } left&&Full(b) is { } right&&string.Equals(left,right,StringComparison.OrdinalIgnoreCase);
    private static string? StandardRoot(string? exe,string component,string[] names)
    {
        if(exe==null||!names.Contains(Path.GetFileName(exe),StringComparer.OrdinalIgnoreCase))return null;
        var bin=Directory.GetParent(exe);
        var comp=bin?.Parent;var infra=comp?.Parent;var root=infra?.Parent;
        return bin?.Name.Equals("bin",StringComparison.OrdinalIgnoreCase)==true&&comp?.Name.Equals(component,StringComparison.OrdinalIgnoreCase)==true&&infra?.Name.Equals("Infrastructure",StringComparison.OrdinalIgnoreCase)==true?root?.FullName:null;
    }
    internal static RegisteredService Service(string name)
    {
        try
        {
            using var k=Registry.LocalMachine.OpenSubKey(@"SYSTEM\CurrentControlSet\Services\"+name);
            if(k==null)return new(name,"not_registered",null,null,null,null);
            var image=k.GetValue("ImagePath") as string;
            if(string.IsNullOrWhiteSpace(image))return new(name,"unknown",null,null,null,"service_image_missing");
            var argv=MariaBindPolicy.Argv(Environment.ExpandEnvironmentVariables(image));
            var exe=Full(argv.FirstOrDefault());
            var root=name=="SoknaApache"?StandardRoot(exe,"Apache",["httpd.exe"]):StandardRoot(exe,"MariaDB",["mysqld.exe","mariadbd.exe"]);
            var configs=new List<string>();
            var args=argv.Skip(1).ToList();
            using var pk=k.OpenSubKey("Parameters");
            if(pk?.GetValue("ConfigArgs") is string[] arr)args.AddRange(arr);
            else if(pk?.GetValue("ConfigArgs") is string raw&&!string.IsNullOrWhiteSpace(raw))args.AddRange(MariaBindPolicy.Argv("dummy.exe "+raw).Skip(1));
            for(int i=0;i<args.Count;i++)
            {
                string? f=null;
                if(name=="SoknaApache"&&args[i]=="-f"&&i+1<args.Count)f=args[++i];
                else if(name=="SoknaMariaDB"&&args[i].StartsWith("--defaults-file=",StringComparison.OrdinalIgnoreCase))f=args[i]["--defaults-file=".Length..];
                if(f!=null)configs.Add(Full(f)??"");
            }
            var unique=configs.Distinct(StringComparer.OrdinalIgnoreCase).ToArray();
            string? config=unique.Length==1&&unique[0].Length>0?unique[0]:null;
            return new(name,"registered",exe,config,root,exe==null?"service_executable_unresolved":config==null?"service_config_unresolved":null);
        }
        catch{return new(name,"unknown",null,null,null,"service_registry_unreadable");}
    }
    internal static string? SuggestedRoot()
    {
        var a=Service("SoknaApache");var m=Service("SoknaMariaDB");
        if(a.Status=="unknown"||m.Status=="unknown")return null;
        if(a.Status=="registered"&&m.Status=="registered")return Same(a.Root,m.Root)?a.Root:null;
        return a.Status=="registered"?a.Root:m.Status=="registered"?m.Root:null;
    }
    private static bool Present(string p) => File.Exists(p);
    private static bool Nonempty(string p) => Directory.Exists(p)&&Directory.EnumerateFileSystemEntries(p).Any();
    private static string Small(string p)
    {
        if(new FileInfo(p).Length>1024*1024)throw new InvalidDataException("file_too_large");
        return File.ReadAllText(p,new UTF8Encoding(false,true));
    }
    private static JsonDocument ReadJson(string p)=>JsonDocument.Parse(Small(p),new JsonDocumentOptions{MaxDepth=32});
    private static string? J(JsonElement e,string k) => e.ValueKind==JsonValueKind.Object&&e.TryGetProperty(k,out var v)&&v.ValueKind==JsonValueKind.String?v.GetString():null;
    internal static bool IsReparsePath(string path)=>Reparse(path);
    private static bool Reparse(string path)
    {
        var p=path;
        while(p!=null)
        {
            // Existence checks follow links and can hide a dangling reparse point.
            // Inspect the object itself; access failures must not qualify a path.
            try { if((File.GetAttributes(p)&FileAttributes.ReparsePoint)!=0)return true; }
            catch(FileNotFoundException) { }
            catch(DirectoryNotFoundException) { }
            p=Path.GetDirectoryName(p);
        }
        return false;
    }

    // Directory links are accepted only for an existing read-only Web target.
    // The operator-selected root and all mutable Apache/DB paths retain the
    // existing ownership contract. Resolve one directory link at a time,
    // reject network/device paths, loops, file links and non-fixed volumes.
    private static string? LocalFixedPath(string? path)
    {
        if(string.IsNullOrWhiteSpace(path))return null;
        if(path.StartsWith(@"\\?\",StringComparison.Ordinal)||path.StartsWith(@"\??\",StringComparison.Ordinal))path=path[4..];
        var p=Full(path);
        if(p==null||p.Length<3||!char.IsAsciiLetter(p[0])||p[1]!=':'||p[2]!='\\'||p[2..].Contains(':'))return null;
        try{return new DriveInfo(Path.GetPathRoot(p)!).DriveType==DriveType.Fixed?p:null;}catch{return null;}
    }
    private static bool TrustedDirectoryOwner(string path,bool inheritedProductionSlot=false)
    {
        // The extra check is for a linked directory, not every ordinary
        // directory of an existing installation. No ACL is changed.
        try
        {
            using var identity=WindowsIdentity.GetCurrent();
            var allowed=new HashSet<string>(StringComparer.OrdinalIgnoreCase){"S-1-5-18","S-1-5-32-544"};
            if(identity.User is { } user)allowed.Add(user.Value);
            var acl=new DirectoryInfo(path).GetAccessControl(AccessControlSections.Owner|AccessControlSections.Access);
            if(acl.GetOwner(typeof(SecurityIdentifier)) is not SecurityIdentifier owner||!allowed.Contains(owner.Value))return false;
            const FileSystemRights change=FileSystemRights.WriteData|FileSystemRights.AppendData|FileSystemRights.WriteAttributes|FileSystemRights.WriteExtendedAttributes|FileSystemRights.Delete|FileSystemRights.DeleteSubdirectoriesAndFiles|FileSystemRights.ChangePermissions|FileSystemRights.TakeOwnership;
            foreach(FileSystemAccessRule rule in acl.GetAccessRules(true,true,typeof(SecurityIdentifier)))
                if(rule.AccessControlType==AccessControlType.Allow&&(rule.PropagationFlags&PropagationFlags.InheritOnly)==0&&
                   (rule.FileSystemRights&change)!=0&&!allowed.Contains(((SecurityIdentifier)rule.IdentityReference).Value)&&
                   !(inheritedProductionSlot&&rule.IsInherited))return false;
            return true;
        }
        catch{return false;}
    }
    internal static string? ResolveWebDirectory(string root,string web)=>ResolveWebDirectory(root,web,out _);
    internal static string? ResolveWebDirectory(string root,string web,out string detail)
    {
        detail="web_boundary_mismatch";
        // Only a directory junction/symlink at the known Web boundary is
        // supported in this transaction. Never adopt another installation.
        if(!Same(web,Path.Combine(root,"Web")))return null;
        try
        {
            var p=LocalFixedPath(web);
            detail="web_root_not_physical_fixed";
            if(p==null||Reparse(root))return null;
            detail="web_directory_missing";
            var attributes=File.GetAttributes(p);
            if((attributes&FileAttributes.Directory)==0)return null;
            if((attributes&FileAttributes.ReparsePoint)==0){detail="physical";return Directory.Exists(p)?p:null;}
            detail="web_link_unresolved";
            var info=new DirectoryInfo(p);
            if((info.Attributes&FileAttributes.ReparsePoint)==0||string.IsNullOrWhiteSpace(info.LinkTarget))return null;
            string raw=info.LinkTarget!;
            bool extended=raw.StartsWith(@"\\?\",StringComparison.Ordinal)||raw.StartsWith(@"\??\",StringComparison.Ordinal);
            if(extended){raw=raw[4..];if(raw.Length<3||!char.IsAsciiLetter(raw[0])||raw[1]!=':'||raw[2]!='\\')return null;}
            if(Path.IsPathRooted(raw)&&!Path.IsPathFullyQualified(raw))return null;
            var target=LocalFixedPath(Path.IsPathFullyQualified(raw)?raw:Path.Combine(root,raw));
            if(target==null||Same(target,p)||Reparse(target)||!Directory.Exists(target))return null;
            // Do not accept a directory that can replace the selected root,
            // Infrastructure, or Data. The target must be an independent Web.
            bool Within(string a,string b)=>Same(a,b)||a.StartsWith(Path.TrimEndingDirectorySeparator(b)+"\\",StringComparison.OrdinalIgnoreCase);
            if(Within(root,target)||Within(target,Path.Combine(root,"Infrastructure"))||Within(target,Path.Combine(root,"Data")))return null;
            var actual=info.ResolveLinkTarget(false);
            if(actual==null||!Same(LocalFixedPath(actual.FullName),target))return null;
            // Maintenance creates a physical direct sibling release using
            // Directory.CreateDirectory + mklink /J, without rewriting the
            // inherited ACL. Keep exact namespace, version, owner, and
            // explicit write-ACE checks. Existing inherited permissions on
            // the standard installation are not changed by LAN admission.
            bool productionSlot=Same(Path.GetDirectoryName(target),root)&&
                Regex.IsMatch(Path.GetFileName(target),@"^Web\.release\.(?:[0-9]+[a-z]+|local)-[0-9a-f]{12}$",RegexOptions.IgnoreCase|RegexOptions.CultureInvariant);
            if(productionSlot)
            {
                detail="web_slot_version_unverified";
                var versionFile=Path.Combine(target,"VERSION.txt");
                if(!File.Exists(versionFile)||Reparse(versionFile))return null;
                var version=Small(versionFile).Trim();
                var token=Regex.Match(version,@"\.(?<v>\d+[a-z]+)(?:-|$)",RegexOptions.IgnoreCase|RegexOptions.CultureInvariant).Groups["v"].Value;
                if(token.Length==0)token="local";
                if(!Path.GetFileName(target).StartsWith("Web.release."+token+"-",StringComparison.OrdinalIgnoreCase))return null;
            }
            detail="web_link_owner_or_acl";
            if(!TrustedDirectoryOwner(root,productionSlot)||!TrustedDirectoryOwner(p,productionSlot)||!TrustedDirectoryOwner(target,productionSlot))return null;
            detail=productionSlot?"production_sibling_slot":"trusted_link";
            return target;
        }
        catch{return null;}
    }
    private static bool WebFilesSafe(string web)
    {
        try{
            return new[]{"VERSION.txt",".sokna-installation.json","bootstrap.php","public/index.php","public/login.php"}
                .Select(n=>Path.Combine(web,n.Replace('/',Path.DirectorySeparatorChar)))
                .All(p=>File.Exists(p)&&!Reparse(p));
        }catch{return false;}
    }
    private static string ApacheLanAdmission(string root,RegisteredService a,string? doc,int? port,out string? detail)
    {
        detail=null;
        if(a.Status!="registered"||!Same(a.Root,root)||!Same(a.Executable,Path.Combine(root,"Infrastructure","Apache","bin","httpd.exe"))||
           !Same(a.Config,Path.Combine(root,"Infrastructure","Apache","conf","httpd.conf")))return "apache_owner";
        try{
            if(a.Config==null||a.Executable==null||!File.Exists(a.Executable)||Reparse(a.Config)||Reparse(a.Executable)||
               Reparse(Path.Combine(root,"Infrastructure"))||Reparse(LanAccess.StatePath(Path.Combine(root,"Infrastructure")))||
               Reparse(Path.Combine(root,"Infrastructure","lan-access.lock")))return "apache_mutable_path";
            // Exact managed topology is validated again before mutation;
            // no need to have full installation-state metadata here.
            var config=ApacheLanFiles.Read(a.Config);
            if(doc==null||port==null||config.Port!=port||!Same(doc,config.DocumentRoot))return "apache_state";
            config.Render(doc,LanPolicy.Off);
            return "ready";
        }catch(InvalidDataException ex){detail=ex.Message.StartsWith("apache_",StringComparison.Ordinal)?ex.Message:"apache_config_unreadable";return "apache_topology";}
        catch{detail="apache_config_unreadable";return "apache_topology";}
    }
    private static string ApacheLanLabel(string reason)=>reason switch{
        "apache_owner"=>"مالکیت Apache یا فایل تنظیم فعال آن با نصب انتخابی احراز نشد.",
        "apache_state"=>"پورت یا ریشه Web قابل احراز نیست.",
        "apache_mutable_path"=>"مسیر قابل تغییر Apache یا فایل سیاست شبکه دارای پیوند تأییدنشده است.",
        "apache_topology"=>"ساختار مدیریت‌شده Apache برای تغییر ایمن شبکه احراز نشد.",
        _=>"مالکیت یا تنظیم Apache نیازمند بررسی است."};

    // Inspect an existing reparse object without adopting, writing or
    // traversing an unknown/remote target. Record the exact object, not just
    // the names of all descendant scopes affected by the same link.
    private static PathLinkObservation[] InspectLinks(string scope,string path)
    {
        var rows=new List<PathLinkObservation>();
        for(string? p=path;p!=null;p=Path.GetDirectoryName(p))
        {
            try
            {
                if(!File.Exists(p)&&!Directory.Exists(p))continue;
                var attributes=File.GetAttributes(p);
                if((attributes&FileAttributes.ReparsePoint)==0)continue;
                FileSystemInfo info=(attributes&FileAttributes.Directory)!=0?new DirectoryInfo(p):new FileInfo(p);
                string? target=info.LinkTarget;
                // Do not follow a target to the network. A reported target
                // remains an observation, not an ownership/ACL admission.
                if(string.IsNullOrWhiteSpace(target))
                    rows.Add(new(p,scope,"unsupported_reparse",null));
                else
                {
                    var absolute=Full(Path.IsPathFullyQualified(target)?target:Path.Combine(Path.GetDirectoryName(p)??p,target));
                    bool local=absolute!=null&&absolute.Length>=3&&char.IsAsciiLetter(absolute[0])&&absolute[1]==':'&&absolute[2]=='\\';
                    rows.Add(new(p,scope,local?"local_target_reported":"target_not_local_or_unknown",local?absolute:null));
                }
            }
            catch{rows.Add(new(p,scope,"attributes_unavailable",null));}
        }
        return rows.ToArray();
    }

    // An independent MariaDB-only operation does not rewrite Web, PHP,
    // Apache, installation markers, or infrastructure-state. Its admission
    // depends only on the already supported MariaDB ownership contract.
    internal static string MariaRepairAdmission(InstallObservation x)
    {
        try
        {
            string root=x.SelectedRoot;
            string maria=Path.Combine(root,"Infrastructure","MariaDB"),data=Path.Combine(root,"Data","MariaDB"),ini=Path.Combine(data,"my.ini");
            if(x.Maria.Status!="registered"||!Same(x.Maria.Root,root)||!Same(x.Maria.Config,ini)||!Same(x.ActualData,data))return "owner_or_path_unknown";
            if(x.DataStatus!="present"||!Directory.Exists(Path.Combine(data,"mysql"))||!File.Exists(ini)||x.Maria.Executable==null||!File.Exists(x.Maria.Executable))return "data_or_config_unknown";
            if(Reparse(ini)||Reparse(x.Maria.Executable)||Reparse(data)||Reparse(Path.Combine(data,"mysql")))return "mariadb_path_link";
            if(!new[]{"mysqld.exe","mariadbd.exe"}.Any(n=>Same(x.Maria.Executable,Path.Combine(maria,"bin",n))))return "owner_or_path_unknown";
            return "ready";
        }
        catch{return "path_access_unknown";}
    }
    internal static string MariaRepairLabel(string reason)=>reason switch{
        "ready"=>"فقط مسیر و داده متعلق به MariaDB شناسایی شده‌اند.",
        "mariadb_path_link"=>"مسیر خود MariaDB دارای پیوند فایل‌سیستم است؛ مقصد و مالکیت برای تغییر هنوز احراز نشده.",
        "data_or_config_unknown"=>"فایل تنظیم یا داده موجود MariaDB احراز نشد.",
        "owner_or_path_unknown"=>"مالکیت سرویس و مسیر داده MariaDB با نصب انتخابی احراز نشد.",
        _=>"دسترسی یا ساختار مسیر MariaDB قابل احراز نیست."};

    // Only the literal config emitted by Local setup (var_export or literal [])
    // is accepted. Never evaluate PHP or copy/adopt legacy files here.
    private sealed class PhpLiteral
    {
        private readonly string s;private int i;private int items;
        internal PhpLiteral(string text){s=text.TrimStart('\uFEFF');}
        internal int Offset=>i;
        private void White()
        {
            while(i<s.Length)
            {
                if(char.IsWhiteSpace(s[i])){i++;continue;}
                if(s.AsSpan(i).StartsWith("/*",StringComparison.Ordinal))
                {
                    int end=s.IndexOf("*/",i+2,StringComparison.Ordinal);
                    if(end<0)throw new InvalidDataException("config_comment_unterminated");
                    i=end+2;continue;
                }
                if(s.AsSpan(i).StartsWith("//",StringComparison.Ordinal)||s[i]=='#')
                {while(i<s.Length&&s[i]!='\r'&&s[i]!='\n')i++;continue;}
                break;
            }
        }
        private bool Eat(string value){White();if(!s.AsSpan(i).StartsWith(value,StringComparison.Ordinal))return false;i+=value.Length;return true;}
        private void Need(string value){if(!Eat(value))throw new InvalidDataException("config_literal_unrecognized");}
        private string Quote()
        {
            White();if(i>=s.Length||s[i] is not ('\'' or '"'))throw new InvalidDataException("config_literal_unrecognized");
            char quote=s[i++];var b=new StringBuilder();
            while(i<s.Length)
            {
                char c=s[i++];
                if(c==quote)return b.ToString();
                if(quote=='"'&&c=='$')throw new InvalidDataException("config_string_interpolation_unsupported");
                if(c=='\\'&&i<s.Length)
                {
                    char n=s[i];
                    if(n=='\\'||n==quote){b.Append(n);i++;continue;}
                    if(quote=='"')
                    {
                        if(n=='$'){b.Append('$');i++;continue;}
                        if(n is 'n' or 'r' or 't' or 'v' or 'e' or 'f')
                        {b.Append(n switch{'n'=>'\n','r'=>'\r','t'=>'\t','v'=>'\v','e'=>'\u001b',_=>'\f'});i++;continue;}
                        // Octal, hex and Unicode escapes require PHP byte-string
                        // decoding; reject rather than infer a different identity.
                        if(char.IsAsciiDigit(n)||n is 'x' or 'u')throw new InvalidDataException("config_string_escape_unsupported");
                    }
                }
                b.Append(c);
            }
            throw new InvalidDataException("config_literal_unterminated");
        }
        private object? Value(int depth)
        {
            if(depth>24||++items>10000)throw new InvalidDataException("config_literal_bounds");
            White();
            if(i<s.Length&&s[i] is '\'' or '"')return Quote();
            string? end=null;
            if(Eat("array")){Need("(");end=")";}else if(Eat("["))end="]";
            if(end!=null)
            {
                var d=new Dictionary<string,object?>(StringComparer.Ordinal);int index=0;
                if(Eat(end))return d;
                while(true)
                {
                    var first=Value(depth+1);string key;object? value;
                    if(Eat("=>")){key=first switch{string t=>t,long n=>n.ToString(System.Globalization.CultureInfo.InvariantCulture),_=>throw new InvalidDataException("config_key_invalid")};value=Value(depth+1);}
                    else{key=(index++).ToString(System.Globalization.CultureInfo.InvariantCulture);value=first;}
                    if(!d.TryAdd(key,value))throw new InvalidDataException("config_duplicate_key");
                    if(Eat(end))return d;
                    Need(",");if(Eat(end))return d;
                }
            }
            if(Eat("true"))return true;if(Eat("false"))return false;if(Eat("NULL")||Eat("null"))return null;
            White();int start=i;if(i<s.Length&&s[i]=='-')i++;
            while(i<s.Length&&char.IsAsciiDigit(s[i]))i++;
            if(i<s.Length&&(s[i]=='.'||s[i]=='e'||s[i]=='E'))
            {
                if(s[i]=='.'){i++;while(i<s.Length&&char.IsAsciiDigit(s[i]))i++;}
                if(i<s.Length&&s[i] is 'e' or 'E'){i++;if(i<s.Length&&s[i] is '+' or '-')i++;while(i<s.Length&&char.IsAsciiDigit(s[i]))i++;}
                if(double.TryParse(s[start..i],System.Globalization.NumberStyles.Float,System.Globalization.CultureInfo.InvariantCulture,out double real)&&double.IsFinite(real))return real;
                throw new InvalidDataException("config_number_invalid");
            }
            if(i>start&&long.TryParse(s[start..i],System.Globalization.NumberStyles.AllowLeadingSign,System.Globalization.CultureInfo.InvariantCulture,out var number))return number;
            throw new InvalidDataException("config_literal_unrecognized");
        }
        internal Dictionary<string,object?> Parse()
        {
            Need("<?php");if(Eat("declare")){Need("(");Need("strict_types");Need("=");Need("1");Need(")");Need(";");}
            Need("return");var d=Value(0) as Dictionary<string,object?>??throw new InvalidDataException("config_not_array");Need(";");Eat("?>");White();
            if(i!=s.Length)throw new InvalidDataException("config_extra_code");return d;
        }
    }
    private static string? Get(Dictionary<string,object?> d,string section,string key)
        =>d.TryGetValue(section,out var obj)&&obj is Dictionary<string,object?> sub&&sub.TryGetValue(key,out var v)&&v is string t?t:null;

    internal static InstallMarkers Markers(string root,string web)
    {
        var config=Path.Combine(root,"config.php");var marker=Path.Combine(root,"install.lock");var logicalWeb=web;
        bool legacy=false, c=false,l=false,b=false,lv=false,bv=false,current=false;
        string? version=null,data=null;string stage="paths";PhpLiteral? parser=null;
        try
        {
            if(!Present(config)&&!Present(marker)&&Same(logicalWeb,Path.Combine(root,"Web"))&&Directory.GetParent(root) is { } parent)
            {
                var oldC=Path.Combine(parent.FullName,"config.php");var oldL=Path.Combine(parent.FullName,"install.lock");
                if(Present(oldC)||Present(oldL)){config=oldC;marker=oldL;legacy=true;}
            }
            c=Present(config);l=Present(marker);
            if(Reparse(logicalWeb))web=ResolveWebDirectory(root,logicalWeb)??throw new InvalidDataException("identity_reparse_path");
            var binding=Path.Combine(web,".sokna-installation.json");b=Present(binding);
            if(Present(Path.Combine(web,"VERSION.txt")))version=Small(Path.Combine(web,"VERSION.txt")).Trim();
            if(!c&&!l&&!b)return new("new",c,l,b,false,false,false,legacy,null,version,null);
            if(!c)return new("inconsistent",c,l,b,false,false,false,legacy,null,version,"config_missing");
            if(Reparse(config)||(l&&Reparse(marker))||(b&&Reparse(binding)))throw new InvalidDataException("identity_reparse_path");
            stage="config_read";var configText=Small(config);
            stage="config_parse";parser=new PhpLiteral(configText);var cfg=parser.Parse();
            stage="identity_fields";var id=Get(cfg,"installation","id")?.Trim();
            data=Full(Get(cfg,"app","data_dir"));
            var origin=Get(cfg,"runtime","local_base_url");
            var host=Get(cfg,"db","host");
            var dbEndpoint=cfg.TryGetValue("db",out var dbo)&&dbo is Dictionary<string,object?> db&&db.TryGetValue("port",out var dbp)&&Convert.ToString(dbp,System.Globalization.CultureInfo.InvariantCulture)=="3306"&&host is "127.0.0.1" or "localhost"?"loopback":"unknown";
            if(string.IsNullOrWhiteSpace(id)||!cfg.ContainsKey("db")||!cfg.ContainsKey("app"))
                return new("partial",c,l,b,false,false,false,legacy,data,version,"config_identity_missing");
            stage="lock_read";if(l){using var j=ReadJson(marker);lv=J(j.RootElement,"format")=="sokna-install-lock-v3"&&J(j.RootElement,"installation_id")?.Trim()==id;}
            stage="binding_read";if(b){using var j=ReadJson(binding);bv=lv&&J(j.RootElement,"format")=="sokna-local-installation-binding-v1"&&J(j.RootElement,"installation_id")?.Trim()==id;current=bv&&!string.IsNullOrWhiteSpace(version)&&J(j.RootElement,"web_version")?.Trim()==version;}
            var state=!lv?"partial":b&&!bv?"inconsistent":current?"installed":"existing";
            if(legacy&&state=="installed")state="legacy";
            if(bv&&(!Present(Path.Combine(web,"public","index.php"))||!Present(Path.Combine(web,"public","login.php"))||!Present(Path.Combine(web,"bootstrap.php"))))
                return new("partial",c,l,b,lv,bv,current,legacy,data,version,"web_payload_incomplete");
            return new InstallMarkers(state,c,l,b,lv,bv,current,legacy,data,version,state=="installed"?null:state=="legacy"?"legacy_parent_markers":state=="existing"?"binding_not_current":"identity_not_verified"){LocalOrigin=CanonicalOrigin(origin),DbEndpointStatus=dbEndpoint};
        }
        catch(Exception ex)
        {
            // Export only allowlisted parser codes and a numeric offset.
            // Never export token contents, exception messages or config bytes.
            string detail=ex switch {
                InvalidDataException e when e.Message.StartsWith("config_",StringComparison.Ordinal)||e.Message is "identity_reparse_path" or "file_too_large"=>e.Message,
                UnauthorizedAccessException=>"access_denied",System.Text.DecoderFallbackException=>"invalid_utf8",
                JsonException=>"invalid_json",IOException=>"io_error",_=>"inspection_error"};
            return new InstallMarkers("unknown",c,l,b,lv,bv,current,legacy,data,version,"identity_unreadable_or_unsupported")
                {IdentityStage=stage,IdentityDetail=detail,SyntaxOffset=stage=="config_parse"?parser?.Offset:null};
        }
    }

    internal static string? CanonicalOrigin(string? input)
    {
        if(!Uri.TryCreate(input,UriKind.Absolute,out var uri)||uri.Scheme!="http"||uri.Host is not ("127.0.0.1" or "localhost" or "[::1]" or "::1")||uri.Port<1024||uri.Port>65535||uri.AbsolutePath!="/"||uri.Query!=""||uri.Fragment!=""||uri.UserInfo!="")return null;
        return $"http://127.0.0.1:{uri.Port}/";
    }
    internal static InstallObservation Inspect(string selected)
    {
        var a=Service("SoknaApache");var m=Service("SoknaMariaDB");
        return Inspect(selected,a,m);
    }
    private static InstallObservation Inspect(string selected,RegisteredService a,RegisteredService m)
    {
        var root=Full(selected)??throw new InvalidOperationException("مسیر ریشه معتبر نیست.");
        var detected=a.Status=="registered"&&m.Status=="registered"?(Same(a.Root,m.Root)?a.Root:null):a.Status=="registered"?a.Root:m.Status=="registered"?m.Root:null;
        string? conf= a.Status=="registered"?a.Config:Path.Combine(root,"Infrastructure","Apache","conf","httpd.conf");
        string? ini= m.Status=="registered"?m.Config:Path.Combine(root,"Data","MariaDB","my.ini");
        string? doc=null,dat=null,network=null;int? port=null;bool? wildcard=null,lanEnabled=null;
        bool managedInclude=false;
        var statePath=Path.Combine(root,"Infrastructure","infrastructure-state.json");
        var stateStatus="missing";bool stateMatches=true;int? savedPort=null;string? lastOperation=null;
        try{
            if(Present(statePath)){
                using var j=ReadJson(statePath);var s=j.RootElement;
                stateMatches=J(s,"format")=="sokna-infrastructure-state-v1"&&Same(J(s,"root"),root);
                if(stateMatches&&s.TryGetProperty("paths",out var p)){
                    stateMatches=Same(J(p,"apache"),Path.Combine(root,"Infrastructure","Apache"))&&Same(J(p,"mariadb"),Path.Combine(root,"Infrastructure","MariaDB"))&&Same(J(p,"local_web_root"),Path.Combine(root,"Web"))&&Same(J(p,"mariadb_data"),Path.Combine(root,"Data","MariaDB"));
                }
                else stateMatches=false;
                if(stateMatches&&s.TryGetProperty("endpoints",out var endpoints)&&endpoints.TryGetProperty("local_web",out var ep)&&ep.TryGetProperty("port",out var pv)&&pv.TryGetInt32(out int sp)&&sp>=1024&&sp<=65535&&J(ep,"host")=="127.0.0.1")savedPort=sp;
                if(J(s,"last_operation") is string op&&op is "install" or "repair" or "recover")lastOperation=op;
                stateStatus=stateMatches?"matches":"mismatch";
            }
        }catch{stateMatches=false;stateStatus="unreadable";}
        try{
            if(conf!=null&&Present(conf)){
                var text=Small(conf);
                managedInclude=ApacheLanFiles.HasManagedInclude(text);
                if(managedInclude)
                {
                    // Same exact discovery and admission as the LAN
                    // transaction; never infer Web identity from htdocs.
                    try{
                        var config=ApacheLanFiles.Read(conf);
                        doc=config.DocumentRoot;port=config.Port;wildcard=config.Enabled;
                    }catch{}
                }
                else{
                var docs=Regex.Matches(text,"(?im)^[ \\t]*DocumentRoot[ \\t]+\"([^\"]+)\"[ \\t]*\\r?$");
                if(docs.Count==1)doc=Full(docs[0].Groups[1].Value);
                var listener=Regex.Matches(text,@"(?im)^[ \t]*Listen[ \t]+(127\.0\.0\.1|0\.0\.0\.0):([0-9]+)[ \t]*\r?$");
                if(listener.Count==1&&Regex.Matches(text,@"(?im)^[ \t]*Listen[ \t]+").Count==1&&int.TryParse(listener[0].Groups[2].Value,out int p)&&p>=1024&&p<=65535){port=p;wildcard=listener[0].Groups[1].Value=="0.0.0.0";}
                }
            }
        }catch{}
        try{
            if(ini!=null&&Present(ini)){
                var iniText=Small(ini);
                if(!Regex.IsMatch(iniText,@"(?im)^[ \t]*!include")){
                    var matches=Regex.Matches(iniText,@"(?im)^[ \t]*datadir[ \t]*=[ \t]*([^\r\n;#]+)");
                    if(matches.Count>0){var dirs=matches.Select(x=>Full(x.Groups[1].Value)).Distinct(StringComparer.OrdinalIgnoreCase).ToArray();if(dirs.Length==1)dat=dirs[0];}
                }
            }
        }catch{}
        var expectedWeb=Path.Combine(root,"Web");var expectedData=Path.Combine(root,"Data","MariaDB");
        var resolvedWeb=ResolveWebDirectory(root,expectedWeb,out var webResolutionDetail);
        bool docOwned=resolvedWeb!=null&&(Same(doc,Path.Combine(expectedWeb,"public"))||Same(doc,Path.Combine(resolvedWeb,"public")));
        // The configured DocumentRoot must resolve to the selected Web;
        // never infer the installation owner from an unrelated document root.
        var web=Markers(root,expectedWeb);
        var dataStatus="unknown";
        try{
            if(dat!=null)dataStatus=Directory.Exists(Path.Combine(dat,"mysql"))?"present":Nonempty(dat)?"unknown":"missing";
            else if(m.Status=="not_registered")dataStatus=Directory.Exists(Path.Combine(expectedData,"mysql"))?"present":Nonempty(expectedData)?"unknown":"missing";
        }catch{}
        bool servicesAbsent=a.Status=="not_registered"&&m.Status=="not_registered";
        bool knownA=a.Status=="not_registered"||(a.Status=="registered"&&Same(a.Root,root)&&Same(a.Config,Path.Combine(root,"Infrastructure","Apache","conf","httpd.conf")));
        bool knownM=m.Status=="not_registered"||(m.Status=="registered"&&Same(m.Root,root)&&Same(m.Config,Path.Combine(expectedData,"my.ini"))&&Same(dat,expectedData));
        var issues=new List<string>();
        // Keep every original admission predicate. Record the exact failed
        // comparison independently of config.php identity parsing.
        if(!knownA)
        {
            if(a.Status!="registered")issues.Add("apache_registry_unknown");
            else {if(!Same(a.Root,root))issues.Add("apache_root_mismatch");if(!Same(a.Config,Path.Combine(root,"Infrastructure","Apache","conf","httpd.conf")))issues.Add(a.Config==null?"apache_config_unknown":"apache_config_mismatch");}
        }
        if(!knownM)
        {
            if(m.Status!="registered")issues.Add("mariadb_registry_unknown");
            else {if(!Same(m.Root,root))issues.Add("mariadb_root_mismatch");if(!Same(m.Config,Path.Combine(expectedData,"my.ini")))issues.Add(m.Config==null?"mariadb_config_unknown":"mariadb_config_mismatch");if(!Same(dat,expectedData))issues.Add(dat==null?"mariadb_datadir_unknown":"mariadb_datadir_mismatch");}
        }
        if(!stateMatches)issues.Add("infrastructure_state_"+stateStatus);
        if(!(doc==null?a.Status=="not_registered":Same(doc,Path.Combine(expectedWeb,"public"))))issues.Add(doc==null?"document_root_unknown":"document_root_mismatch");
        if(!(dat==null?m.Status=="not_registered":Same(dat,expectedData))&&!issues.Any(i=>i.StartsWith("mariadb_datadir_",StringComparison.Ordinal)))issues.Add(dat==null?"mariadb_datadir_unknown":"mariadb_datadir_mismatch");
        if(port!=null&&savedPort!=null&&port!=savedPort)issues.Add("saved_port_mismatch");
        int? webPort=web.LocalOrigin!=null?new Uri(web.LocalOrigin).Port:null;
        if(webPort!=null&&((port!=null&&port!=webPort)||(savedPort!=null&&savedPort!=webPort)))issues.Add("web_origin_port_mismatch");
        savedPort??=webPort;
        var links=new List<PathLinkObservation>();
        foreach(var (label,path) in new[]{("root",root),("web",expectedWeb),("data",expectedData),("infra",Path.Combine(root,"Infrastructure"))})
        {try{if(Reparse(path)){issues.Add("reparse_"+label);links.AddRange(InspectLinks(label,path));}}catch{issues.Add("path_access_unknown_"+label);}}
        if(a.Config!=null)links.AddRange(InspectLinks("apache_config",a.Config));
        if(m.Config!=null)links.AddRange(InspectLinks("mariadb_config",m.Config));
        // The LAN transaction supports the managed include. Do not
        // implicitly admit full infrastructure rewriting of that layout.
        if(managedInclude)issues.Add("apache_managed_include_layout");
        bool layout=issues.Count==0;
        bool footprints=true;
        try{footprints=Nonempty(Path.Combine(root,"Infrastructure"))||Nonempty(expectedWeb)||Nonempty(Path.Combine(root,"Data"))||web.State!="new"||Present(statePath);}catch{}
        bool fresh=servicesAbsent&&layout&&!footprints&&dataStatus=="missing";
        bool knownPort=port!=null||savedPort!=null||web.State=="new";
        bool repair=layout&&knownPort&&dataStatus=="present"&&(!servicesAbsent);
        bool recover=layout&&knownPort&&dataStatus=="present"&&servicesAbsent;
        var state=fresh?"new":!layout?(issues.Any(i=>i.EndsWith("_mismatch",StringComparison.Ordinal)&&i!="saved_port_mismatch"&&i!="web_origin_port_mismatch")?"path_conflict":"settings_review"):recover?"recoverable":repair?"existing":"review";
        try{
            var lp=LanAccess.Load(Path.Combine(root,"Infrastructure"));lanEnabled=lp.Enabled;network=lp.Enabled?lp.Network:null;
        }catch{}
        bool originMatches=port!=null&&webPort==port&&web.DbEndpointStatus=="loopback";
        string apacheLan=ApacheLanAdmission(root,a,doc,port,out var apacheTopologyDetail);
        bool mariaLanOwner=false;
        try{mariaLanOwner=m.Status=="registered"&&Same(m.Root,root)&&m.Executable!=null&&File.Exists(m.Executable)&&!Reparse(m.Executable)&&new[]{"mysqld.exe","mariadbd.exe"}.Any(n=>Same(m.Executable,Path.Combine(root,"Infrastructure","MariaDB","bin",n)));}catch{}
        bool webOwned=docOwned&&resolvedWeb!=null&&WebFilesSafe(resolvedWeb)&&web.LockValid&&web.BindingValid&&
            (web.State is "installed" or "legacy" or "existing")&&!string.IsNullOrWhiteSpace(web.WebVersion);
        // Binding identity is essential. Binding version drift alone is a
        // warning; before opening the listener the actual login/build is
        // validated. Never accept missing or inconsistent identity.
        bool canLan=apacheLan=="ready"&&mariaLanOwner&&webOwned&&originMatches&&lanEnabled!=null;
        var lanWarnings=new List<string>();
        if(!knownM||dataStatus!="present")lanWarnings.Add("مسیر یا وضعیت داده نیازمند بررسی جداگانه است؛ عملیات LAN آن را تغییر نمی‌دهد.");
        if(!stateMatches||issues.Contains("saved_port_mismatch"))lanWarnings.Add("ثبت وضعیت قبلی زیرساخت با مشاهده فعلی متفاوت است؛ تغییر شبکه آن را بازنویسی نمی‌کند.");
        if(web.BindingValid&&!web.BindingCurrent)lanWarnings.Add("نسخه ثبت‌شده binding متفاوت است؛ صفحه ورود و هویت ساخت واقعی پیش از تغییر بررسی می‌شود.");
        if(web.Legacy)lanWarnings.Add("هویت معتبر از نشانگرهای تاریخی خوانده شد؛ هیچ انتقال یا adoption انجام نمی‌شود.");
        if(resolvedWeb!=null&&!Same(resolvedWeb,expectedWeb))lanWarnings.Add("مسیر Web به مقصد محلی معتبر متصل است: "+resolvedWeb);
        var reason=!layout?string.Join("؛ ",issues.Select(LayoutLabel).Distinct())+"؛ تعمیر کامل یا بازیابی نیازمند بررسی است.":state=="new"?"زیرساخت موجود در این مسیر شناسایی نشد.":state=="recoverable"?"داده موجود است؛ مسیر بازیابی زیرساخت را انتخاب کنید.":state=="existing"?"زیرساخت موجود شناسایی شد؛ نصب جدید مجاز نیست.":"وضعیت نصب ناقص یا نامشخص است؛ ابتدا جزئیات را بررسی کنید.";
        var result=new InstallObservation(root,detected,a,m,doc,port,wildcard,dat??(servicesAbsent?expectedData:null),dataStatus,web,state,reason,layout,fresh,repair,recover,canLan,network,lanEnabled,stateStatus){SavedPort=savedPort,OriginMatches=originMatches,LastOperation=lastOperation,LayoutIssues=issues.ToArray(),PathLinks=links.Distinct().ToArray(),ApacheLanReason=apacheLan,MariaLanOwner=mariaLanOwner,CanDisableLan=apacheLan=="ready"&&wildcard==true,ResolvedWebRoot=docOwned?resolvedWeb:null,WebResolutionDetail=resolvedWeb!=null&&!docOwned?"web_document_root_mismatch":webResolutionDetail,ApacheTopologyDetail=apacheTopologyDetail,LanWarnings=lanWarnings.ToArray(),OriginStatus=originMatches?"matches":port==null||webPort==null||web.DbEndpointStatus=="unknown"?"unknown":"mismatch"};
        result = result with {MariaRepairReason=MariaRepairAdmission(result)};
        // A valid Maintenance sibling junction may use a narrowly scoped
        // repair of the already registered services. Do not admit full
        // replacement or recovery with unknown ownership or missing SCM.
        if (IsVerifiedProductionLinkOnly(result) && result.StateStatus=="matches" &&
            result.Web.BindingCurrent && result.MariaRepairReason=="ready" &&
            result.ActualPort!=null && result.SavedPort==result.ActualPort &&
            result.LanEnabled!=null && result.LanEnabled==result.Wildcard)
            result=result with {RetainedLinkedRepair=true,CanRepair=true,State="existing",
                Reason="پیوند معتبر نسخه فعال Web؛ فقط تعمیر محدود سرویس موجود بدون جایگزینی فایل یا داده مجاز است."};
        // Missing SCM does not make an authenticated retained Web a fresh install.
        // Recovery is a separate, cold, same-profile route, never the legacy
        // overlay. Pending recovery is admitted only by its durable identity.
        if (RetainedServiceRecovery.Candidate(result))
            result=result with {RetainedServiceRecovery=true,RetainedLinkedRepair=false,CanInstall=false,CanRepair=false,CanRecover=true,CanEnableLan=false,CanDisableLan=false,State="recoverable",
                Reason="بازیابی سرویس‌های مفقود با حفظ فایل‌ها، پشتیبان سرد و نسخه موتور موجود."};
        else if (RetainedServiceRecovery.PendingOrUnreadable(root))
            result=result with {CanInstall=false,CanRepair=false,CanRecover=false,CanEnableLan=false,CanDisableLan=false,
                Reason="بازیابی نیمه‌تمام یا journal نامعتبر؛ هیچ جایگزینی مجاز نیست."};
        return result;
    }

    // Separate normal updater-created Web layout from full-repair admission.
    // Never silently admit arbitrary links or unqualified infrastructure repair.
    internal static bool IsVerifiedProductionLinkOnly(InstallObservation x)
        => x.LayoutIssues.Length==1 && x.LayoutIssues[0]=="reparse_web" &&
           x.WebResolutionDetail=="production_sibling_slot" && x.ResolvedWebRoot!=null &&
           x.Web.LockValid && x.Web.BindingValid && x.CanEnableLan && x.DataStatus=="present";

    internal static string WebResolutionLabel(string? code)=>code switch{
        "web_root_not_physical_fixed"=>"ریشه نصب باید در مسیر محلی ثابت و بدون پیوند ناشناخته باشد.",
        "web_directory_missing"=>"پوشه Web احراز نشد.",
        "web_link_unresolved"=>"مقصد واقعی پیوند Web احراز نشد.",
        "web_slot_version_unverified"=>"نسخه پوشه انتشار با نام مقصد پیوند تطبیق ندارد.",
        "web_link_owner_or_acl"=>"مالکیت یا مجوزهای اختصاصی مقصد پیوند Web احراز نشد.",
        "web_document_root_mismatch"=>"ریشه فعال Apache با مقصد Web متفاوت است.",
        _=>"مقصد معتبر Web هنوز احراز نشده است."};
    private static string ApacheTopologyLabel(string? code)=>code switch{
        "apache_listener_ambiguous"=>"شنونده یا پورت فعال یکتا و پشتیبانی‌شده نیست.",
        "apache_unverified_include"=>"Apache فایل تنظیمات تکمیلی دارد که ساختار و اثر آن هنوز احراز نشده است.",
        "apache_include_marker_ambiguous" or "apache_include_header_unverified"=>"نشانگر یا سرآیند فایل تنظیم مدیریت‌شده Apache معتبر نیست.",
        "apache_vendor_include_unverified" or "apache_vendor_include_changed"=>"فایل استاندارد تکمیلی Apache تغییر غیرقابل احراز دارد.",
        "apache_lan_policy_mismatch"=>"قواعد ثبت‌شده شبکه با شنونده فعلی Apache تطبیق ندارد." ,
        "apache_include_path_unverified" or "apache_server_root_unverified"=>"مسیر محلی و مالکیت فایل تنظیم تکمیلی Apache قابل احراز نیست.",
        "apache_managed_include_acl_override"=>"قواعد دسترسی دیگری در پیکربندی تکمیلی Apache وجود دارد که هنوز قابل تطبیق نیست.",
        "apache_unverified_vhost"=>"VirtualHost فعال خارج از قرارداد فعلی تغییر شبکه است.",
        "apache_remoteip_unsupported"=>"تنظیم RemoteIP می‌تواند اعتبار آدرس مبدأ را تغییر دهد.",
        "apache_managed_marker_ambiguous" or "apache_lan_marker_ambiguous"=>"بخش مدیریت‌شده تنظیم Apache تکراری یا ناقص است.",
        "apache_unmanaged_wildcard"=>"شنونده فراگیر تحت مدیریت احراز نشد.",
        "apache_document_root_ambiguous" or "apache_document_root_mismatch"=>"ریشه Web در تنظیم Apache یکتا یا منطبق نیست.",
        "apache_legacy_acl_override" or "apache_web_directory_acl_ambiguous" or "apache_web_directory_acl_unsupported" or "apache_web_directory_acl_mismatch"=>"کنترل دسترسی پوشه Web یا قواعد مؤثر آن قابل احراز نیست.",
        _=>"پیکربندی Apache قابل تطبیق نیست."};
    internal static string LanReason(InstallObservation x)
    {
        if(x.ApacheLanReason!="ready")return x.ApacheLanReason=="apache_topology"?ApacheTopologyLabel(x.ApacheTopologyDetail):ApacheLanLabel(x.ApacheLanReason);
        if(x.ResolvedWebRoot==null)return "مقصد واقعی Web با نصب انتخابی تطبیق ندارد یا مالکیت پیوند احراز نشد.";
        if(!x.MariaLanOwner)return "مالکیت سرویس MariaDB برای احراز شنونده محلی قابل تأیید نیست.";
        if(x.LanEnabled==null)return "سیاست ذخیره‌شده شبکه قابل خواندن نیست؛ فعال‌سازی مجاز نیست، ولی خاموش‌کردن شنونده مدیریت‌شده مستقل است.";
        if(!x.Web.LockValid||!x.Web.BindingValid||x.Web.State is "unknown" or "inconsistent" or "partial" or "new")
            return "هویت Local Web: "+WebLabel(x.Web.State)+"؛ نشانگرهای معتبر لازم‌اند. نصب مجدد انجام ندهید.";
        if(!x.OriginMatches)return "آدرس محلی ثبت‌شده یا اتصال پایگاه داده با پورت واقعی تطبیق ندارد.";
        if(!x.CanEnableLan)return "مالکیت اجزای لازم یا فایل‌های Web برای تغییر ایمن شبکه احراز نشد.";
        return "آماده بررسی شبکه داخلی مورد اعتماد؛ خاموش بودن فایروال هشدار است.";
    }
    internal static string LayoutLabel(string issue)=>issue switch
    {
        "apache_managed_include_layout"=>"Apache از فایل تنظیم مدیریت‌شده جداگانه استفاده می‌کند؛ مدیریت LAN مستقل است",
        "apache_root_mismatch"=>"ریشه سرویس Apache با مسیر انتخابی متفاوت است", "apache_config_mismatch"=>"مسیر فایل تنظیم Apache متفاوت است", "apache_config_unknown"=>"فایل تنظیم فعال Apache احراز نشد", "apache_registry_unknown"=>"ثبت سرویس Apache قابل خواندن نیست",
        "mariadb_root_mismatch"=>"ریشه سرویس MariaDB متفاوت است", "mariadb_config_mismatch"=>"مسیر فایل تنظیم فعال MariaDB متفاوت است", "mariadb_config_unknown"=>"فایل تنظیم فعال MariaDB احراز نشد", "mariadb_registry_unknown"=>"ثبت سرویس MariaDB قابل خواندن نیست",
        "mariadb_datadir_mismatch"=>"مسیر داده MariaDB متفاوت است", "mariadb_datadir_unknown"=>"مسیر داده MariaDB احراز نشد", "document_root_mismatch"=>"ریشه Web در تنظیم Apache متفاوت است", "document_root_unknown"=>"ریشه Web احراز نشد",
        "infrastructure_state_mismatch"=>"مسیرهای ثبت‌شده زیرساخت متفاوت‌اند", "infrastructure_state_unreadable"=>"فایل وضعیت زیرساخت قابل خواندن نیست", "saved_port_mismatch"=>"پورت تنظیم‌شده با پورت ثبت‌شده متفاوت است", "web_origin_port_mismatch"=>"آدرس ثبت‌شده Web با پورت زیرساخت متفاوت است",
        _ when issue.StartsWith("reparse_",StringComparison.Ordinal)=>"یکی از مسیرها پیوند یا نقطه انتقال فایل‌سیستم دارد؛ تطبیق ایمن نیازمند بررسی است",
        _ when issue.StartsWith("path_access_unknown_",StringComparison.Ordinal)=>"ویژگی‌های مسیر قابل احراز نیست", _=>"یکی از شرایط ساختار نصب احراز نشد"
    };
    internal static string WebLabel(string state)=>state switch{"installed"=>"نصب معتبر","existing"=>"نصب موجود؛ نیازمند تکمیل","legacy"=>"نصب تاریخی معتبر","partial"=>"نصب ناقص","inconsistent"=>"هویت ناسازگار","new"=>"نصب شناسایی نشد",_=>"نامشخص"};

    // Exact marker/header and versioned Web contract from Maintenance.
    // The following tests change only temporary fixture files, not service,
    // firewall or real network settings.
    private static int ManagedIncludeFixture(string root,string conf,string doc,RegisteredService a,RegisteredService m)
    {
        string ap=Path.GetDirectoryName(Path.GetDirectoryName(conf)!)!.Replace('\\','/');
        string w=doc.Replace('\\','/');
        string inc=Path.Combine(Path.GetDirectoryName(conf)!,"extra","sokna-local-vhost.conf");
        Directory.CreateDirectory(Path.GetDirectoryName(inc)!);
        string mainPrefix="Define SRVROOT \""+ap+"\"\r\nServerRoot \"$"+"{SRVROOT}\"\r\nDocumentRoot \""+ap+"/htdocs\"\r\n<Directory \"/\">\r\nRequire all denied\r\n</Directory>\r\n";
        string vendorFile=Path.Combine(Path.GetDirectoryName(inc)!,"proxy-html.conf");
        string vendorText="ProxyHTMLLinks a href\r\nProxyHTMLEvents onclick onload\r\n";
        File.WriteAllText(vendorFile,vendorText);
        string vendorBlock="<IfModule proxy_html_module>\r\nInclude conf/extra/proxy-html.conf\r\n</IfModule>\r\n";
        mainPrefix+=vendorBlock;
        string mainInclude="# BEGIN SOKNA LOCAL MANAGED INCLUDE v1\r\nInclude \"$"+"{SRVROOT}/conf/extra/sokna-local-vhost.conf\"\r\n# END SOKNA LOCAL MANAGED INCLUDE v1\r\n";
        string childBody="<VirtualHost 127.0.0.1:18081>\r\nServerName localhost\r\nDocumentRoot \""+w+"\"\r\n<Directory \""+w+"\">\r\nOptions Indexes FollowSymLinks\r\nAllowOverride All\r\nRequire local\r\n</Directory>\r\nDirectoryIndex index.php index.html\r\n</VirtualHost>\r\n";
        string head="# SOKNA-MANAGED-APACHE-VHOST v1\r\n";
        foreach(bool listenerInMain in new[]{true,false})
        {
            string originalMain=mainPrefix+(listenerInMain?"Listen 127.0.0.1:18081\r\n":"")+mainInclude;
            string originalChild=head+(listenerInMain?"":"Listen 127.0.0.1:18081\r\n")+childBody;
            File.WriteAllText(conf,originalMain);File.WriteAllText(inc,originalChild);
            var observed=Inspect(root,a,m);
            if(!observed.CanEnableLan||observed.ActualPort!=18081||!Same(observed.DocumentRoot,doc)||observed.ApacheLanReason!="ready")return 75;
            var old=ApacheLanFiles.Read(conf);var safe=old.Render(doc,LanPolicy.Off);var on=old.Render(doc,new(true,"192.168.1.0/24"));
            if(!on.Text.Contains(vendorBlock.TrimEnd(),StringComparison.Ordinal))return 96;
            File.WriteAllText(vendorFile,vendorText+"Require all granted\r\n");
            if(old.MatchesDisk()||Inspect(root,a,m).CanEnableLan)return 97;
            File.WriteAllText(vendorFile,vendorText+"# harmless vendor comment\r\n");
            if(old.MatchesDisk()||!Inspect(root,a,m).CanEnableLan)return 98;
            File.WriteAllText(vendorFile,vendorText);
            if(!old.MatchesDisk())return 99;
            if(!old.MatchesDisk()||!on.Enabled||on.Port!=18081||!on.Text.Contains("<VirtualHost *:18081>")||
               !on.Text.Contains("Require ip 127.0.0.1 ::1 192.168.1.0/24")||!on.Text.Contains("/internal")||
               !on.Text.Contains("AuthMerging And")||safe.Enabled)return 76;
            on.Validate(tmp=>{
                string v=File.ReadAllText(tmp);
                if(!v.Contains("Include \"")||v.Contains("conf/extra/sokna-local-vhost.conf"))throw new InvalidOperationException("validation include substitution");
                var generated=Regex.Match(v,@"(?im)^[ \t]*Include[ \t]+""([^""]+)""");
                if(!generated.Success||!File.Exists(generated.Groups[1].Value)||!File.ReadAllText(generated.Groups[1].Value).Contains("<VirtualHost *:18081>"))throw new InvalidOperationException("candidate child missing");
            });
            old.Backup(".fixture-backup");
            safe.Write();on.Write();
            if(!on.MatchesDisk()||old.MatchesDisk()||!Inspect(root,a,m).CanDisableLan)return 77;
            var off=ApacheLanFiles.Read(conf).Render(doc,LanPolicy.Off);off.Write();
            if(!off.MatchesDisk()||off.Enabled||off.Text.Contains("192.168.1.0/24")||!off.Text.Contains("<VirtualHost 127.0.0.1:18081>"))return 78;
            old.Write();
            if(!old.MatchesDisk()||File.ReadAllText(conf)!=originalMain||File.ReadAllText(inc)!=originalChild||
               File.ReadAllText(conf+".fixture-backup")!=originalMain||File.ReadAllText(inc+".fixture-backup")!=originalChild||
               File.ReadAllText(vendorFile)!=vendorText)return 79;
            File.WriteAllText(inc,originalChild+"\r\nInclude conf/foreign.conf\r\n");
            if(Inspect(root,a,m).CanEnableLan)return 80;
            File.WriteAllText(inc,originalChild.Replace(head,"# foreign header\r\n"));
            if(Inspect(root,a,m).CanEnableLan)return 81;
            File.WriteAllText(inc,originalChild.Replace(w,Path.Combine(root,"foreign","public").Replace('\\','/')));
            if(Inspect(root,a,m).CanEnableLan)return 82;
            File.WriteAllText(inc,originalChild+"\r\nListen 127.0.0.1:18082\r\n");
            if(Inspect(root,a,m).CanEnableLan)return 83;
            File.WriteAllText(inc,originalChild);
            File.WriteAllText(conf,originalMain+"\r\nInclude conf/foreign.conf\r\n");
            if(Inspect(root,a,m).CanEnableLan)return 84;
        }
        return 0;
    }

    // Fixture-only test: no service reads or writes, no PHP execution.
    internal static int SelfTest()
    {
        var tmp=Path.Combine(Path.GetTempPath(),"sokna-identity-qa-"+Guid.NewGuid().ToString("N"));
        try{
            var root=Path.Combine(tmp,"SOKNA");var web=Path.Combine(root,"Web");Directory.CreateDirectory(Path.Combine(web,"public"));
            if(Markers(root,web).State!="new")return 41;
            const string cfg="<?php\ndeclare(strict_types=1);\nreturn array ('app'=>array ('data_dir'=>'D:/SOKNA/Data'), 'db'=>array ('host'=>'127.0.0.1','port'=>3306,'pass'=>'qa-only'), 'runtime'=>array ('local_base_url'=>'http://127.0.0.1:18081/'), 'installation'=>array ('id'=>'local-fixture'));";
            var c=Path.Combine(root,"config.php");var l=Path.Combine(root,"install.lock");var b=Path.Combine(web,".sokna-installation.json");
            var lockText="{\"format\":\"sokna-install-lock-v3\",\"installation_id\":\"local-fixture\"}";
            File.WriteAllText(c,cfg);if(Markers(root,web).State!="partial")return 42;
            File.WriteAllText(l,lockText);if(Markers(root,web).State!="existing")return 43;
            File.WriteAllText(Path.Combine(web,"VERSION.txt"),"test-version");
            foreach(var n in new[]{"public/index.php","public/login.php","bootstrap.php"})File.WriteAllText(Path.Combine(web,n),"fixture");
            File.WriteAllText(b,"{\"format\":\"sokna-local-installation-binding-v1\",\"installation_id\":\"local-fixture\",\"web_version\":\"test-version\"}");
            if(Markers(root,web).State!="installed")return 44;
            File.Move(c,Path.Combine(tmp,"config.php"));File.Move(l,Path.Combine(tmp,"install.lock"));
            if(Markers(root,web).State!="legacy"||File.Exists(c)||File.Exists(l))return 45;
            File.Move(Path.Combine(tmp,"config.php"),c);File.Move(Path.Combine(tmp,"install.lock"),l);
            File.WriteAllText(b,"{\"format\":\"sokna-local-installation-binding-v1\",\"installation_id\":\"wrong\",\"web_version\":\"test-version\"}");
            if(Markers(root,web).State!="inconsistent")return 46;
            File.Delete(c);if(Markers(root,web).State!="inconsistent")return 47;
            File.WriteAllText(c,"<?php file_put_contents('bad','bad'); return [];");if(Markers(root,web).State!="unknown"||Markers(root,web).IdentityStage!="config_parse")return 48;
            File.WriteAllText(c,cfg);File.WriteAllText(b,"{\"format\":\"sokna-local-installation-binding-v1\",\"installation_id\":\"local-fixture\",\"web_version\":\"old\"}");
            if(Markers(root,web).State!="existing")return 49;
            File.WriteAllText(b,"{\"format\":\"sokna-local-installation-binding-v1\",\"installation_id\":\"local-fixture\",\"web_version\":\"test-version\"}");
            var infra=Path.Combine(root,"Infrastructure");var ap=Path.Combine(infra,"Apache");var db=Path.Combine(root,"Data","MariaDB");var doc=Path.Combine(web,"public");
            Directory.CreateDirectory(Path.Combine(ap,"conf"));Directory.CreateDirectory(Path.Combine(db,"mysql"));
            var conf=Path.Combine(ap,"conf","httpd.conf");var ini=Path.Combine(db,"my.ini");
            File.WriteAllText(conf,"Listen 127.0.0.1:18081\nDocumentRoot \""+doc.Replace('\\','/')+"\"\n# BEGIN SOKNA MANAGED\n<Directory \""+doc.Replace('\\','/')+"\">\nRequire all granted\n</Directory>\n# END SOKNA MANAGED\n");
            File.WriteAllText(ini,"[mysqld]\ndatadir="+db.Replace('\\','/')+"\nbind-address=127.0.0.1\n");
            var a=new RegisteredService("SoknaApache","registered",Path.Combine(ap,"bin","httpd.exe"),conf,root,null);
            var m=new RegisteredService("SoknaMariaDB","registered",Path.Combine(infra,"MariaDB","bin","mysqld.exe"),ini,root,null);
            Directory.CreateDirectory(Path.GetDirectoryName(a.Executable!)!);File.WriteAllText(a.Executable!,"synthetic");
            Directory.CreateDirectory(Path.GetDirectoryName(m.Executable!)!);File.WriteAllText(m.Executable!,"synthetic");
            var existing=Inspect(root,a,m);if(existing.State!="existing"||existing.ActualPort!=18081||!existing.CanEnableLan||existing.CanInstall||!existing.CanRepair)return 50;
            var wrong=Inspect(Path.Combine(tmp,"Other"),a,m);if(wrong.State!="path_conflict"||wrong.CanInstall||wrong.CanRepair||wrong.CanEnableLan)return 51;
            var absentA=new RegisteredService("SoknaApache","not_registered",null,null,null,null);
            var absentM=new RegisteredService("SoknaMariaDB","not_registered",null,null,null,null);
            var recovery=Inspect(root,absentA,absentM);if(!recovery.CanRecover||recovery.CanInstall||recovery.CanEnableLan)return 52;
            var fresh=Inspect(Path.Combine(tmp,"Empty"),absentA,absentM);if(!fresh.CanInstall)return 53;
            File.WriteAllText(ini,"[mysqld]\ndatadir="+Path.Combine(tmp,"OtherData").Replace('\\','/')+"\n");
            if(Inspect(root,a,m).State!="path_conflict")return 54;
            if(CanonicalOrigin("http://10.2.3.4:18081/")!=null||CanonicalOrigin("http://localhost:18081/")!="http://127.0.0.1:18081/")return 55;
            // Exact 231gw/231hg writers emit the same literal PHP and v3/v1
            // marker schemas. Historical valid literals may contain comments,
            // quoted scalar strings and additional finite decimal metadata.
            foreach(var version in new[]{"3.0.0-g6.2-workspace.231gw-a23-59-followup-qa-20261202","3.0.0-g6.2-workspace.231hg-user-seed-free-qa-20261204"})
            {
                File.WriteAllText(Path.Combine(web,"VERSION.txt"),version);
                File.WriteAllText(b,System.Text.Json.JsonSerializer.Serialize(new{format="sokna-local-installation-binding-v1",installation_id="local-fixture",web_version=version}));
                File.WriteAllText(c,cfg.Replace("return array (","/* historical literal metadata */\nreturn array ('extra'=>array ('ratio'=>1.25, 'exp'=>1.0E-6, 'value'=>\"literal\"), "));
                var parsed=Markers(root,web);
                if(parsed.State!="installed"||!parsed.BindingCurrent)return 56;
            }
            File.WriteAllText(ini,"[mysqld]\ndatadir="+db.Replace('\\','/')+"\nbind-address=127.0.0.1\n");
            var mismatched=Inspect(root,a,m with {Config=Path.Combine(tmp,"unexpected.ini")});
            if(!mismatched.LayoutIssues.Contains("mariadb_config_mismatch")||mismatched.CanRepair||!mismatched.CanEnableLan)return 57;
            var unsafeCfg=cfg.Replace("'local-fixture'","getenv('SOKNA_INSTALLATION')");
            File.WriteAllText(c,unsafeCfg);
            var unverified=Inspect(root,a,m);
            if(!unverified.StandardLayout||unverified.CanEnableLan||unverified.Web.State!="unknown"||unverified.Web.IdentityStage!="config_parse")return 58;
            // The component-only admission is independent of unrelated
            // Web identity, Apache mismatch and firewall observations.
            Directory.CreateDirectory(Path.GetDirectoryName(m.Executable!)!);
            File.WriteAllText(m.Executable!,"synthetic");
            var owned=Inspect(root,a,m);
            if(owned.MariaRepairReason!="ready"||owned.CanEnableLan)return 59;
            var foreign=Inspect(Path.Combine(tmp,"Other"),a,m);
            if(foreign.MariaRepairReason=="ready")return 60;
            var unrelated=Inspect(root,a with{Config=Path.Combine(tmp,"other-httpd.conf")},m);
            if(unrelated.MariaRepairReason!="ready"||unrelated.CanRepair||unrelated.CanEnableLan)return 61;
            var wrongDb=Inspect(root,a,m with {Config=Path.Combine(tmp,"other-db.ini")});
            if(wrongDb.MariaRepairReason=="ready")return 62;
            // Unrelated infrastructure-state metadata and stale Web binding
            // version cannot veto LAN admission where actual ownership and
            // identity are established. Invalid identity still blocks.
            File.WriteAllText(c,cfg);
            File.WriteAllText(b,"{\"format\":\"sokna-local-installation-binding-v1\",\"installation_id\":\"local-fixture\",\"web_version\":\"old\"}");
            File.WriteAllText(Path.Combine(infra,"infrastructure-state.json"),"{}");
            var scoped=Inspect(root,a,m);
            if(scoped.StandardLayout||scoped.CanRepair||!scoped.CanEnableLan||scoped.LanWarnings.Length<2)return 63;
            if(Inspect(root,a with{Config=Path.Combine(tmp,"other-httpd.conf")},m).CanEnableLan)return 64;
            File.WriteAllText(b,"{\"format\":\"sokna-local-installation-binding-v1\",\"installation_id\":\"wrong\",\"web_version\":\"old\"}");
            if(Inspect(root,a,m).CanEnableLan)return 65;
            var originalApache=File.ReadAllText(conf);
            File.WriteAllText(conf,LanAccess.Render(originalApache,doc,new LanPolicy(true,"10.0.0.0/24")));
            File.WriteAllText(LanAccess.StatePath(infra),"{invalid");
            var closing=Inspect(root,a,m);
            if(!closing.CanDisableLan||closing.CanEnableLan)return 70;
            File.Delete(LanAccess.StatePath(infra));File.WriteAllText(conf,originalApache);
            File.WriteAllText(b,"{\"format\":\"sokna-local-installation-binding-v1\",\"installation_id\":\"local-fixture\",\"web_version\":\"test-version\"}");
            File.WriteAllText(Path.Combine(web,"VERSION.txt"),"test-version");
            const string fieldVersion="3.0.0-g6.2-workspace.231gw-a23-59-followup-qa-20261202";
            File.WriteAllText(Path.Combine(web,"VERSION.txt"),fieldVersion);
            File.WriteAllText(b,System.Text.Json.JsonSerializer.Serialize(new{format="sokna-local-installation-binding-v1",installation_id="local-fixture",web_version=fieldVersion}));
            var target=Path.Combine(root,"Web.release.231gw-d71dbad69b35");
            Directory.Move(web,target);
            var identity=WindowsIdentity.GetCurrent();
            using(identity)
            {
                var sid=identity.User??throw new InvalidOperationException("fixture owner missing");
                var security=new DirectorySecurity();
                security.SetOwner(sid);security.SetAccessRuleProtection(true,false);
                foreach(var principal in new[]{sid,new SecurityIdentifier("S-1-5-18"),new SecurityIdentifier("S-1-5-32-544")}.Distinct())
                    security.AddAccessRule(new FileSystemAccessRule(principal,FileSystemRights.FullControl,InheritanceFlags.ContainerInherit|InheritanceFlags.ObjectInherit,PropagationFlags.None,AccessControlType.Allow));
                // The inherited Modify entry models the normal filesystem
                // ACL carried by updater-created releases in a disposable
                // fixture. No real installation permissions are changed.
                security.AddAccessRule(new FileSystemAccessRule(new SecurityIdentifier("S-1-5-11"),FileSystemRights.Modify,InheritanceFlags.ContainerInherit|InheritanceFlags.ObjectInherit,PropagationFlags.None,AccessControlType.Allow));
                new DirectoryInfo(tmp).SetAccessControl(security);
                var staging=Path.Combine(tmp,"slot-staging");
                Directory.Move(target,staging);
                Directory.CreateDirectory(target);
                foreach(var dir in Directory.GetDirectories(staging,"*",SearchOption.AllDirectories))
                    Directory.CreateDirectory(Path.Combine(target,Path.GetRelativePath(staging,dir)));
                foreach(var file in Directory.GetFiles(staging,"*",SearchOption.AllDirectories))
                    File.Copy(file,Path.Combine(target,Path.GetRelativePath(staging,file)));
                Directory.Delete(staging,true);
            }
            // Native directory link, no actual service, listener or firewall.
            var start=new ProcessStartInfo{FileName=Path.Combine(Environment.SystemDirectory,"cmd.exe"),UseShellExecute=false,CreateNoWindow=true,RedirectStandardOutput=true,RedirectStandardError=true};
            foreach(var arg in new[]{"/d","/c","mklink","/J",web,target})start.ArgumentList.Add(arg);
            using(var proc=Process.Start(start)??throw new InvalidOperationException("junction fixture start failed"))
            {
                var so=proc.StandardOutput.ReadToEndAsync();var se=proc.StandardError.ReadToEndAsync();
                if(!proc.WaitForExit(15000)){proc.Kill(true);return 66;}Task.WaitAll(so,se);if(proc.ExitCode!=0)return 66;
            }
            try{
                bool inheritedModify=new DirectoryInfo(target).GetAccessControl(AccessControlSections.Access)
                    .GetAccessRules(true,true,typeof(SecurityIdentifier)).Cast<FileSystemAccessRule>()
                    .Any(r=>r.IsInherited&&((SecurityIdentifier)r.IdentityReference).Value=="S-1-5-11"&&r.AccessControlType==AccessControlType.Allow&&(r.FileSystemRights&FileSystemRights.WriteData)!=0);
                if(!inheritedModify)return 73;
                var linked=Inspect(root,a,m);
                if(!Same(linked.ResolvedWebRoot,target)||linked.WebResolutionDetail!="production_sibling_slot"||!linked.CanEnableLan||linked.StandardLayout||linked.CanRepair)return 67;
                // The earlier case intentionally left an unrelated invalid
                // infrastructure-state fixture. A valid Web link must not hide that.
                if(IsVerifiedProductionLinkOnly(linked)||!linked.LayoutIssues.Contains("infrastructure_state_mismatch"))return 101;
                File.Delete(Path.Combine(infra,"infrastructure-state.json"));
                var linkedOnly=Inspect(root,a,m);
                if(!IsVerifiedProductionLinkOnly(linkedOnly)||linkedOnly.CanRepair||linkedOnly.CanRecover)return 102;
                // Exact retained state + current binding and known service
                // owners, matching port and LAN: only scoped repair.
                var stateFile=Path.Combine(infra,"infrastructure-state.json");
                File.WriteAllText(stateFile,JsonSerializer.Serialize(new{format="sokna-infrastructure-state-v1",root,
                    paths=new{apache=ap,mariadb=Path.Combine(infra,"MariaDB"),local_web_root=web,mariadb_data=db},
                    endpoints=new{local_web=new{host="127.0.0.1",port=18081}}}));
                var retained=Inspect(root,a,m);
                if(!retained.RetainedLinkedRepair||!retained.CanRepair||retained.CanRecover||retained.CanInstall||retained.StandardLayout)return 105;
                var ordinary=retained with{RetainedLinkedRepair=false,StandardLayout=true};
                if(!ReplacementPlanUnchanged(ordinary,ordinary))return 108;
                if(ReplacementPlanUnchanged(ordinary,retained)||ReplacementPlanUnchanged(retained,ordinary))return 109;
                if(ReplacementPlanUnchanged(ordinary,ordinary with{SavedPort=18082})||
                   ReplacementPlanUnchanged(ordinary,ordinary with{Maria=absentM})||
                   ReplacementPlanUnchanged(ordinary,ordinary with{DataStatus="changed"})||
                   ReplacementPlanUnchanged(ordinary,ordinary with{LanEnabled=!ordinary.LanEnabled}))return 110;
                if(Inspect(root,absentA,absentM).CanRecover||Inspect(root,a,absentM).RetainedLinkedRepair)return 106;
                File.WriteAllText(stateFile,"{}");
                if(Inspect(root,a,m).RetainedLinkedRepair||Inspect(root,a,m).CanRepair)return 107;
                File.Delete(stateFile);
                // A missing junction target must not be interpreted as a fresh Web layout.
                var heldTarget=target+".fixture-held";
                Directory.Move(target,heldTarget);
                try{
                    if(!IsReparsePath(web))return 103;
                    var dangling=Inspect(root,a,m);
                    if(dangling.CanInstall||dangling.CanRepair||dangling.CanRecover||dangling.CanEnableLan)return 104;
                }finally{Directory.Move(heldTarget,target);}
                var targetVersion=Path.Combine(target,"VERSION.txt");
                File.WriteAllText(targetVersion,fieldVersion.Replace(".231gw-",".231zz-"));
                if(Inspect(root,a,m).CanEnableLan)return 74;
                File.WriteAllText(targetVersion,fieldVersion);
                var legacyConf=File.ReadAllText(conf);
                File.WriteAllText(conf,legacyConf.Replace("# BEGIN SOKNA MANAGED\n","").Replace("# END SOKNA MANAGED\n",""));
                var historical=Inspect(root,a,m);
                if(!historical.CanEnableLan||historical.ApacheLanReason!="ready")return 71;
                File.WriteAllText(conf,File.ReadAllText(conf)+"\nInclude conf/foreign.conf\n");
                var foreignInclude=Inspect(root,a,m);
                if(foreignInclude.CanEnableLan||foreignInclude.ApacheTopologyDetail!="apache_unverified_include")return 72;
                File.WriteAllText(conf,legacyConf);
                int managedResult=ManagedIncludeFixture(root,conf,doc,a,m);
                if(managedResult!=0)return managedResult;
                File.WriteAllText(conf,legacyConf);
                var foreignDoc=Path.Combine(tmp,"OtherWeb","public");Directory.CreateDirectory(foreignDoc);
                var oldConf=File.ReadAllText(conf);
                File.WriteAllText(conf,oldConf.Replace(doc.Replace('\\','/'),foreignDoc.Replace('\\','/')));
                if(Inspect(root,a,m).CanEnableLan)return 68;
                File.WriteAllText(conf,oldConf);
                File.WriteAllText(Path.Combine(target,".sokna-installation.json"),"{\"format\":\"sokna-local-installation-binding-v1\",\"installation_id\":\"wrong\",\"web_version\":\"test-version\"}");
                if(Inspect(root,a,m).CanEnableLan)return 69;
            }finally{Directory.Delete(web);}
            return 0;
        }finally{Directory.Delete(tmp,true);}
    }
}
