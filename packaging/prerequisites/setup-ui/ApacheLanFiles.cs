using System.Text;
using System.Diagnostics;
using System.Text.Json;
using System.Text.RegularExpressions;

namespace Sokna.Prerequisites.Setup;

// The existing Maintenance LocalSlotManager managed-include contract.
// This is a bounded configuration transaction, not general Include expansion.
internal sealed class ApacheLanFiles
{
    private const string Begin="# BEGIN SOKNA LOCAL MANAGED INCLUDE v1", End="# END SOKNA LOCAL MANAGED INCLUDE v1", Header="# SOKNA-MANAGED-APACHE-VHOST v1";
    private const string Srvroot="$"+"{SRVROOT}";
    private static readonly Regex Includes=new(@"(?im)^[ \t]*Include(?:Optional)?\b");
    // Exact conditional supplied by the pinned Apache Lounge template.
    // The block is masked ONLY for the existing flat topology parser;
    // all actual Apache candidate/config bytes retain the original include.
    private const string VendorMask="# SOKNA INTERNAL VERIFIED VENDOR INCLUDE MASK";
    private static readonly Regex VendorBlock=new(@"(?im)^[ \t]*<IfModule[ \t]+proxy_html_module>[ \t]*\r?\n[ \t]*Include[ \t]+(?:""([^""\r\n]+)""|([^ \t\r\n]+))[ \t]*\r?\n[ \t]*</IfModule>[ \t]*\r?$");
    private static readonly Regex IncludeLine=new(@"(?im)^[ \t]*Include[ \t]+(?:""([^""\r\n]+)""|([^ \t\r\n]+))[ \t]*\r?$");
    private static readonly Regex AllListen=new(@"(?im)^[ \t]*Listen\b");
    private static readonly Regex Listener=new(@"(?im)^[ \t]*Listen[ \t]+(127\.0\.0\.1|localhost|0\.0\.0\.0):([0-9]+)[ \t]*\r?$");
    private static readonly Regex Vhost=new(@"(?im)^[ \t]*<VirtualHost[ \t]+(\*|127\.0\.0\.1|localhost):([0-9]+)>[ \t]*\r?$");
    private static readonly Regex VhostEnd=new(@"(?im)^[ \t]*</VirtualHost>[ \t]*\r?$");
    private static readonly Regex LanBlock=new(@"(?ms)^# BEGIN SOKNA LAN ACCESS\r?\n.*?^# END SOKNA LAN ACCESS[ \t]*\r?\n?");
    private static readonly Regex Access=new(@"(?im)^([ \t]*)Require[ \t]+(?:all[ \t]+granted|local|ip[ \t]+127\.0\.0\.1(?:[ \t]+::1(?:[ \t]+[0-9./]+)?)?)[ \t]*\r?$");
    private static readonly Regex Dir=new(@"(?ims)^[ \t]*<Directory[ \t]+(?:""([^""]+)""|([^ \t\r\n>]+))>[ \t]*\r?\n.*?^[ \t]*</Directory>[ \t]*\r?$");
    private static readonly Regex Doc=new(@"(?im)^[ \t]*DocumentRoot[ \t]+(?:""([^""\r\n]+)""|([^ \t\r\n]+))[ \t]*\r?$");
    private static readonly UTF8Encoding Utf8=new(false,true);
    private readonly byte[] mainBytes;
    private readonly byte[]? childBytes;
    private readonly string? vendorPath;
    private readonly byte[]? vendorBytes;
    private readonly string parserMain;
    private readonly string mainText, apacheRoot;
    private readonly string? childText;
    internal string MainPath {get;}
    internal string? ChildPath {get;}
    internal int Port {get;}
    internal bool Enabled {get;}
    internal string? DocumentRoot {get;}
    internal bool HasLanBlock=>LanBlock.IsMatch(mainText)||childText!=null&&LanBlock.IsMatch(childText);
    internal string Text=>mainText+"\n"+childText;
    internal bool IsManagedInclude=>ChildPath!=null;
    private readonly string? activeNetwork;
    private static InvalidDataException Bad(string code)=>new(code);
    private static byte[] ReadBytes(string path)
    {
        if(!File.Exists(path)||PrerequisiteInspection.IsReparsePath(path)||new FileInfo(path).Length>1024*1024)
            throw Bad("apache_include_path_unverified");
        return File.ReadAllBytes(path);
    }
    private static string Decode(byte[] b)=>Utf8.GetString(b).TrimStart('\uFEFF');
    internal static bool HasManagedInclude(string text)=>text.Contains(Begin,StringComparison.Ordinal)||text.Contains(End,StringComparison.Ordinal);
    private static Match VendorMatch(string text)
    {
        if(text.Contains(VendorMask,StringComparison.Ordinal)||VendorBlock.Matches(text).Count>1)
            throw Bad("apache_vendor_include_unverified");
        return VendorBlock.Match(text);
    }
    private static string MaskVendor(string text)
    {
        var m=VendorMatch(text);
        return m.Success?text[..m.Index]+VendorMask+text[(m.Index+m.Length)..]:text;
    }
    private string RestoreVendor(string text)
    {
        var m=VendorMatch(mainText);
        if(!m.Success)return text;
        if(Regex.Matches(text,Regex.Escape(VendorMask)).Count!=1)throw Bad("apache_vendor_include_unverified");
        return text.Replace(VendorMask,m.Value,StringComparison.Ordinal);
    }
    private static void VerifyProxyHtml(byte[] bytes)
    {
        // Vendor file may differ in comments/line endings/HTML attribute
        // definitions on historical Apache versions. Only the two benign
        // directive families are allowed, never another Include, listener,
        // access rule, mapping, module load or proxy route.
        string pending="";
        foreach(string raw in Decode(bytes).Split('\n'))
        {
            string l=raw.Trim();
            if(l.Length==0||l.StartsWith("#",StringComparison.Ordinal))
            {
                if(pending.Length!=0)throw Bad("apache_vendor_include_unverified");
                continue;
            }
            bool more=l.EndsWith("\\",StringComparison.Ordinal);
            if(more&&!raw.TrimEnd('\r').EndsWith("\\",StringComparison.Ordinal))
                throw Bad("apache_vendor_include_unverified");
            if(pending.Length!=0&&(raw.Length==0||!char.IsWhiteSpace(raw[0])))
                throw Bad("apache_vendor_include_unverified");
            if(more)l=l[..^1].TrimEnd();
            pending+=(pending.Length==0?"":" ")+l;
            if(more)
            {
                if(!pending.StartsWith("ProxyHTMLEvents",StringComparison.OrdinalIgnoreCase))
                    throw Bad("apache_vendor_include_unverified");
                continue;
            }
            if(!Regex.IsMatch(pending,@"(?i)^(?:ProxyHTMLLinks[ \t]+[A-Za-z][A-Za-z0-9_:-]*(?:[ \t]+[A-Za-z][A-Za-z0-9_:-]*)+|ProxyHTMLEvents(?:[ \t]+on[A-Za-z0-9_:-]+)+)$"))
                throw Bad("apache_vendor_include_unverified");
            pending="";
        }
        if(pending.Length!=0)throw Bad("apache_vendor_include_unverified");
    }
    private static Match FindInclude(string text)
    {
        if(Regex.Matches(text,Regex.Escape(Begin)).Count!=1||Regex.Matches(text,Regex.Escape(End)).Count!=1)
            throw Bad("apache_include_marker_ambiguous");
        var block=Regex.Match(text,@"(?ms)^"+Regex.Escape(Begin)+@"[ \t]*\r?\n(.*?)^"+Regex.Escape(End)+@"[ \t]*\r?$");
        if(!block.Success||Includes.Matches(MaskVendor(text)).Count!=1)throw Bad("apache_unverified_include");
        var m=IncludeLine.Matches(block.Groups[1].Value);
        var lines=block.Groups[1].Value.Split('\n').Select(l=>l.Trim()).Where(l=>l.Length>0&&!l.StartsWith("#",StringComparison.Ordinal)).ToArray();
        if(m.Count!=1||lines.Length!=1||lines[0]!=m[0].Value.Trim())throw Bad("apache_include_marker_ambiguous");
        // The known vendor block may appear earlier. Return the actual
        // Include directive within the SOKNA marker, not the first Include.
        return IncludeLine.Matches(text).Cast<Match>().Single(line=>line.Index>=block.Index&&line.Index+line.Length<=block.Index+block.Length);
    }
    private static string Arg(Match m)=>m.Groups[1].Success?m.Groups[1].Value:m.Groups[2].Value;
    private static string Resolve(string raw,string root,string main)
    {
        if(raw.Contains(Srvroot,StringComparison.Ordinal)||!Path.IsPathFullyQualified(raw))
        {
            var def=Regex.Matches(main,@"(?im)^[ \t]*Define[ \t]+SRVROOT[ \t]+""([^""]+)""[ \t]*\r?$");
            var srv=Regex.Matches(main,@"(?im)^[ \t]*ServerRoot[ \t]+""([^""]+)""[ \t]*\r?$");
            bool defined=def.Count==1&&PrerequisiteInspection.Same(def[0].Groups[1].Value,root);
            if(srv.Count!=1||def.Count>1||
               (!PrerequisiteInspection.Same(srv[0].Groups[1].Value,root)&&!(defined&&srv[0].Groups[1].Value==Srvroot))||
               (raw.Contains(Srvroot,StringComparison.Ordinal)&&!defined))
                throw Bad("apache_server_root_unverified");
            raw=raw.Replace(Srvroot,root,StringComparison.Ordinal);
        }
        if(raw.Contains('$')||raw.Contains('%')||raw.Contains('*')||raw.Contains('?')||raw.Contains('"')||
           (raw.Length>2&&raw[2..].Contains(':'))||
           raw.Any(char.IsControl)||raw.StartsWith(@"\\",StringComparison.Ordinal))
            throw Bad("apache_include_path_unverified");
        return PrerequisiteInspection.Full(Path.IsPathFullyQualified(raw)?raw:Path.Combine(root,raw))
            ??throw Bad("apache_include_path_unverified");
    }
    internal static ApacheLanFiles Read(string path)
    {
        var main=ReadBytes(path);string text=Decode(main);string? childPath=null;byte[]? child=null;
        if(HasManagedInclude(text))
        {
            string root=Directory.GetParent(Path.GetDirectoryName(path)!)!.FullName;
            childPath=Resolve(Arg(FindInclude(text)),root,text);
            string prefix=Path.TrimEndingDirectorySeparator(Path.GetDirectoryName(path)!)+"\\";
            if(!childPath.StartsWith(prefix,StringComparison.OrdinalIgnoreCase)||PrerequisiteInspection.Same(childPath,path))
                throw Bad("apache_include_path_unverified");
            child=ReadBytes(childPath);
        }
        return new(path,main,childPath,child);
    }
    private ApacheLanFiles(string path,byte[] main,string? include,byte[]? child)
    {
        MainPath=path;ChildPath=include;mainBytes=main;childBytes=child;
        mainText=Decode(main);childText=child==null?null:Decode(child);
        apacheRoot=Directory.GetParent(Path.GetDirectoryName(path)!)!.FullName;
        var vendor=VendorMatch(mainText);
        parserMain=MaskVendor(mainText);
        if(vendor.Success)
        {
            vendorPath=Resolve(Arg(vendor),apacheRoot,mainText);
            if(!PrerequisiteInspection.Same(vendorPath,Path.Combine(apacheRoot,"conf","extra","proxy-html.conf")))
                throw Bad("apache_vendor_include_unverified");
            vendorBytes=ReadBytes(vendorPath);
            VerifyProxyHtml(vendorBytes);
        }
        if(childText==null)
        {
            var state=LanAccess.ReadListener(parserMain);
            Port=state.Port;Enabled=state.Enabled;
            var docs=Doc.Matches(mainText);DocumentRoot=docs.Count==1?PrerequisiteInspection.Full(Arg(docs[0])):null;
            return;
        }
        if(!Regex.IsMatch(childText,@"\A[ \t\r\n]*"+Regex.Escape(Header)+@"[ \t]*\r?$",RegexOptions.Multiline)||Includes.IsMatch(childText))
            throw Bad("apache_include_header_unverified");
        string clean=LanBlock.Replace(childText,"");
        if(LanBlock.Matches(childText).Count>1||LanBlock.IsMatch(mainText)||
           Regex.Matches(childText,@"(?m)^# BEGIN SOKNA LAN ACCESS[ \t]*\r?$").Count!=LanBlock.Matches(childText).Count||
           Regex.Matches(childText,@"(?m)^# END SOKNA LAN ACCESS[ \t]*\r?$").Count!=LanBlock.Matches(childText).Count)
            throw Bad("apache_lan_marker_ambiguous");
        if(Regex.IsMatch(mainText+"\n"+clean,@"(?im)^[ \t]*(?:LoadModule[ \t]+(?:remoteip|macro)_module\b|RemoteIP\w+\b|ProxyPass\w*\b|<Proxy\b|<Location(?:Match)?\b|<DirectoryMatch\b|AuthMerging\b)"))
            throw Bad("apache_managed_include_acl_override");
        if(Regex.IsMatch(mainText,@"(?im)^[ \t]*</?VirtualHost\b"))throw Bad("apache_unverified_vhost");
        VerifyTopLevel(parserMain);
        VerifyTopLevel(clean);
        var all=mainText+"\n"+clean;var listen=Listener.Matches(all);
        if(listen.Count!=1||AllListen.Matches(all).Count!=1||!int.TryParse(listen[0].Groups[2].Value,out int port)||port<1024||port>65535||port==3306)
            throw Bad("apache_listener_ambiguous");
        Port=port;Enabled=listen[0].Groups[1].Value=="0.0.0.0";
        if(Enabled&&!HasLanBlock)throw Bad("apache_unmanaged_wildcard");
        var vh=Vhost.Matches(clean);var ve=VhostEnd.Matches(clean);
        if(vh.Count!=ve.Count||vh.Count>1||Regex.Matches(clean,@"(?im)^[ \t]*<VirtualHost\b").Count!=vh.Count||
           (vh.Count==1&&(vh[0].Index>=ve[0].Index||vh[0].Groups[2].Value!=port.ToString()||(Enabled&&vh[0].Groups[1].Value!="*"))))
            throw Bad("apache_unverified_vhost");
        var docsChild=Doc.Matches(clean);
        if(docsChild.Count!=1)throw Bad("apache_document_root_ambiguous");
        DocumentRoot=Resolve(Arg(docsChild[0]),apacheRoot,mainText);
        var directory=FindDirectory(clean);
        var managedBlock=LanBlock.Match(childText);
        if(managedBlock.Success)
        {
            var acl=Access.Match(directory.Value).Value.Trim();
            const string local="Require ip 127.0.0.1 ::1";
            string? net=acl.StartsWith(local+" ",StringComparison.Ordinal)?acl[(local.Length+1)..]:null;
            if(acl!=local&&net==null)throw Bad("apache_lan_policy_mismatch");
            var owned=net==null?LanPolicy.Off:LanAccess.Validate(new(true,net));
            if(Enabled&&!owned.Enabled)throw Bad("apache_lan_policy_mismatch");
            if(Normalized(managedBlock.Value)!=Normalized(BuildLanBlock(DocumentRoot,owned)))
                throw Bad("apache_lan_policy_mismatch");
            // If interrupted between writes, a loopback listener may still
            // have the former subnet ACL. Closing it is still safe.
            activeNetwork=owned.Enabled?owned.Network:null;
        }
        if(vh.Count==1&&(docsChild[0].Index<vh[0].Index||docsChild[0].Index>ve[0].Index||
            directory.Index<vh[0].Index||directory.Index+directory.Length>ve[0].Index))
            throw Bad("apache_unverified_vhost");
        if(vh.Count==0)
        {
            var docsMain=Doc.Matches(mainText);
            if(docsMain.Count>1||docsMain.Count==1&&!PrerequisiteInspection.Same(Resolve(Arg(docsMain[0]),apacheRoot,mainText),DocumentRoot))
                throw Bad("apache_document_root_ambiguous");
        }
        foreach(var source in new[]{mainText,clean})
            foreach(Match m in Dir.Matches(source))
            {
                string raw=Arg(m);if(raw=="/")continue;
                string d=Resolve(raw,apacheRoot,mainText);
                if(d.StartsWith(DocumentRoot+"\\",StringComparison.OrdinalIgnoreCase)||
                   (source==mainText&&PrerequisiteInspection.Same(d,DocumentRoot)))
                    throw Bad("apache_managed_include_acl_override");
            }
        if(Regex.IsMatch(clean,@"(?im)^[ \t]*(?:Alias(?:Match)?|ScriptAlias(?:Match)?|Redirect\w*|Define|UnDefine|ServerRoot|Use|<Macro\b|<If\w*\b)[ \t]+"))
            throw Bad("apache_managed_include_acl_override");
        // A PHP handler or deny-only Files section is compatible with the
        // existing application. Other file-scoped grants are not admitted.
        foreach(Match files in Regex.Matches(clean,@"(?ims)^[ \t]*<Files(?:Match)?\b[^\r\n]*\r?\n(.*?)^[ \t]*</Files(?:Match)?>[ \t]*\r?$"))
            foreach(string l in files.Groups[1].Value.Split('\n'))
            {
                string v=l.Trim();
                if(v.Length==0||v.StartsWith("#",StringComparison.Ordinal)||
                   Regex.IsMatch(v,@"(?i)^(?:SetHandler[ \t]+application/x-httpd-php|Require[ \t]+all[ \t]+denied)$"))continue;
                throw Bad("apache_managed_include_acl_override");
            }
    }
    private static void VerifyTopLevel(string text)
    {
        var stack=new Stack<string>();
        foreach(string raw in text.Split('\n'))
        {
            string l=raw.Trim();if(l.Length==0||l.StartsWith("#",StringComparison.Ordinal))continue;
            // Apache accepts line continuation. Refuse ambiguous active
            // syntax instead of overlooking directives across lines.
            if(l.EndsWith("\\",StringComparison.Ordinal))throw Bad("apache_managed_include_acl_override");
            if(Regex.IsMatch(l,@"(?i)^(?:Listen|Include(?:Optional)?|Define|UnDefine|ServerRoot)\b")&&stack.Count!=0)
                throw Bad("apache_managed_include_acl_override");
            if(!l.StartsWith("<",StringComparison.Ordinal))continue;
            var m=Regex.Match(l,@"^<(/?)([A-Za-z][A-Za-z0-9]*)\b.*>[ \t]*$");
            if(!m.Success)throw Bad("apache_managed_include_acl_override");
            string tag=m.Groups[2].Value;
            if(m.Groups[1].Value=="/")
            {
                if(stack.Count==0||!stack.Pop().Equals(tag,StringComparison.OrdinalIgnoreCase))throw Bad("apache_managed_include_acl_override");
            }
            else{
                if(tag.Equals("VirtualHost",StringComparison.OrdinalIgnoreCase)&&stack.Count!=0)throw Bad("apache_unverified_vhost");
                stack.Push(tag);
            }
        }
        if(stack.Count!=0)throw Bad("apache_managed_include_acl_override");
    }
    private static string Normalized(string value)=>value.Replace("\r\n","\n").Trim();
    internal bool MatchesPolicy(LanPolicy policy)
    {
        if(Enabled!=policy.Enabled)return false;
        if(!Enabled)return true;
        return IsManagedInclude?activeNetwork==policy.Network:
            Regex.IsMatch(mainText,@"(?m)^\s*Require ip 127\.0\.0\.1 ::1 "+Regex.Escape(policy.Network)+@"[ \t]*\r?$");
    }
    private Match FindDirectory(string text)
    {
        var dirs=Dir.Matches(text).Cast<Match>().Where(m=>
            Arg(m)!="/"&&PrerequisiteInspection.Same(Resolve(Arg(m),apacheRoot,mainText),DocumentRoot)).ToArray();
        if(dirs.Length!=1||Access.Matches(dirs[0].Value).Count!=1)throw Bad("apache_web_directory_acl_ambiguous");
        foreach(var line in dirs[0].Value.Split('\n').Skip(1).SkipLast(1))
        {
            var v=line.Trim();
            if(v.Length==0||v.StartsWith("#",StringComparison.Ordinal)||Access.IsMatch(v)||
                Regex.IsMatch(v,@"(?i)^(?:Options[ \t]+[A-Za-z+\- \t]+|AllowOverride[ \t]+(?:All|None)|DirectoryIndex[ \t]+[A-Za-z0-9._ \t]+)$"))continue;
            throw Bad("apache_web_directory_acl_unsupported");
        }
        return dirs[0];
    }
    internal ApacheLanFiles Render(string webPublic,LanPolicy policy)
    {
        policy=LanAccess.Validate(policy);
        if(childText==null)return new(MainPath,Utf8.GetBytes(RestoreVendor(LanAccess.Render(parserMain,webPublic,policy))),null,null);
        if(!PrerequisiteInspection.Same(DocumentRoot,webPublic))throw Bad("apache_document_root_mismatch");
        string child=LanBlock.Replace(childText,""),main=mainText;
        var directory=FindDirectory(child);
        string allow="Require ip 127.0.0.1 ::1"+(policy.Enabled?" "+policy.Network:"");
        string updated=Access.Replace(directory.Value,m=>m.Groups[1].Value+allow,1);
        child=child[..directory.Index]+updated+child[(directory.Index+directory.Length)..];
        string listener="Listen "+(policy.Enabled?"0.0.0.0":"127.0.0.1")+":"+Port;
        if(Listener.IsMatch(main))main=Listener.Replace(main,listener,1);
        else child=Listener.Replace(child,listener,1);
        if(Vhost.IsMatch(child))child=Vhost.Replace(child,"<VirtualHost "+(policy.Enabled?"*":"127.0.0.1")+":"+Port+">",1);
        string block=BuildLanBlock(webPublic,policy);
        var end=VhostEnd.Match(child);
        child=end.Success?child.Insert(end.Index,block):child.TrimEnd('\r','\n')+"\r\n"+block;
        return new(MainPath,main==mainText?mainBytes:Utf8.GetBytes(main),ChildPath,Utf8.GetBytes(child));
    }
    private static string BuildLanBlock(string webPublic,LanPolicy policy)
    {
        string w=webPublic.Replace('\\','/');
        string allow="Require ip 127.0.0.1 ::1"+(policy.Enabled?" "+policy.Network:"");
        var block=new StringBuilder("# BEGIN SOKNA LAN ACCESS\r\n");
        foreach(string sub in new[]{"setup","internal","lan-staff"})
            block.Append("<Directory \"").Append(w).Append('/').Append(sub).Append("\">\r\n    Require ip 127.0.0.1 ::1\r\n</Directory>\r\n");
        // And preserves preceding authorization, rather than granting access.
        block.Append("<Location \"/\">\r\n    AuthMerging And\r\n    ").Append(allow).Append("\r\n</Location>\r\n");
        block.Append("<LocationMatch \"(?i)^/(?:setup|internal|lan-staff)(?:/|$)\">\r\n    AuthMerging And\r\n    Require ip 127.0.0.1 ::1\r\n</LocationMatch>\r\n");
        return block.Append("# END SOKNA LAN ACCESS\r\n").ToString();
    }
    internal string Fingerprint() => Convert.ToHexString(System.Security.Cryptography.SHA256.HashData(JsonSerializer.SerializeToUtf8Bytes(new {
        MainPath, ChildPath, vendorPath, mainBytes, childBytes, vendorBytes
    })));
    internal bool MatchesDisk()
    {
        try{
            var now=Read(MainPath);
            return (ChildPath==null?now.ChildPath==null:PrerequisiteInspection.Same(ChildPath,now.ChildPath))&&
                mainBytes.SequenceEqual(now.mainBytes)&&(childBytes==null?now.childBytes==null:now.childBytes!=null&&childBytes.SequenceEqual(now.childBytes))&&
                (vendorBytes==null?now.vendorBytes==null:now.vendorBytes!=null&&PrerequisiteInspection.Same(vendorPath,now.vendorPath)&&vendorBytes.SequenceEqual(now.vendorBytes));
        }catch{return false;}
    }
    internal void Backup(string suffix)
    {
        File.WriteAllBytes(MainPath+suffix,mainBytes);
        if(ChildPath!=null)File.WriteAllBytes(ChildPath+suffix,childBytes!);
    }
    internal void Write()
    {
        // Caller holds the existing operation lock and Apache is stopped.
        // On enable restrict the include before opening a main listener.
        // On disable close the main listener first.
        if(vendorPath!=null&&!vendorBytes!.SequenceEqual(ReadBytes(vendorPath)))throw Bad("apache_vendor_include_changed");
        if(ChildPath==null){Put(MainPath,mainBytes);return;}
        if(Enabled){Put(ChildPath,childBytes!);Put(MainPath,mainBytes);}
        else{Put(MainPath,mainBytes);Put(ChildPath,childBytes!);}
    }
    private static void Put(string p,byte[] b)
    {
        if(!b.SequenceEqual(ReadBytes(p)))LanAccess.WriteAtomic(p,b);
    }
    internal void Validate(Action<string> validateMain)
    {
        string tmp=Path.Combine(Path.GetDirectoryName(MainPath)!,"httpd.sokna-lan-"+Guid.NewGuid().ToString("N")+".conf");
        string? ctmp=null;
        try{
            string text=mainText;
            if(ChildPath!=null)
            {
                ctmp=Path.Combine(Path.GetDirectoryName(ChildPath)!,"sokna-lan-"+Guid.NewGuid().ToString("N")+".conf");
                File.WriteAllBytes(ctmp,childBytes!);
                var m=FindInclude(text);
                text=text[..m.Index]+"Include \""+ctmp.Replace('\\','/')+"\""+text[(m.Index+m.Length)..];
            }
            File.WriteAllText(tmp,text,Utf8);
            validateMain(tmp);
        }finally{
            File.Delete(tmp);
            if(ctmp!=null)File.Delete(ctmp);
        }
    }

    // Actual pinned Apache syntax only. No listener, service, network or
    // firewall operation. Only uniquely named temporary fixture files.
    internal static int NativeSyntaxTest(string apacheRoot,string receipt)
    {
        apacheRoot=Path.GetFullPath(apacheRoot);
        string id=Guid.NewGuid().ToString("N");
        string main=Path.Combine(apacheRoot,"conf","httpd.sokna-qa-"+id+".conf");
        string child=Path.Combine(apacheRoot,"conf","extra","sokna-qa-"+id+".conf");
        string web=Path.Combine(Path.GetTempPath(),"sokna-apache-layout-"+id,"Web.release.231gw-d71dbad69b35","public");
        string httpd=Path.Combine(apacheRoot,"bin","httpd.exe");
        var checks=new List<string>();
        var diagnostics=new List<string>();
        try
        {
            Directory.CreateDirectory(web);
            foreach(string sub in new[]{"setup","internal","lan-staff"})Directory.CreateDirectory(Path.Combine(web,sub));
            string vendor=File.ReadAllText(Path.Combine(apacheRoot,"conf","httpd.conf"),Utf8);
            string ap=apacheRoot.Replace('\\','/'),w=web.Replace('\\','/');
            var def=new Regex(@"(?im)^[ \t]*Define[ \t]+SRVROOT[ \t]+""[^""]+""[ \t]*\r?$");
            var listen=new Regex(@"(?im)^[ \t]*Listen[ \t]+[^\r\n]+");
            if(def.Matches(vendor).Count!=1||listen.Matches(vendor).Count!=1||Doc.Matches(vendor).Count!=1)
                throw Bad("apache_vendor_template_unexpected");
            vendor=def.Replace(vendor,_=>"Define SRVROOT \""+ap+"\"",1);
            // The flat source-writer shape over the pinned vendor template.
            // Admission only, no PHP module load or PHP execution.
            string flat=listen.Replace(vendor,"Listen 127.0.0.1:18081",1);
            flat=Doc.Replace(flat,_=>"DocumentRoot \""+w+"\"",1);
            flat+="\r\n# BEGIN SOKNA MANAGED\r\nServerName 127.0.0.1:18081\r\nLoadModule php_module \""+ap+"/../PHP/php8apache2_4.dll\"\r\nPHPIniDir \""+ap+"/../PHP\"\r\n<FilesMatch \\.php$>\r\nSetHandler application/x-httpd-php\r\n</FilesMatch>\r\n<Directory \""+w+"\">\r\nOptions Indexes FollowSymLinks\r\nAllowOverride All\r\nRequire all granted\r\n</Directory>\r\nDirectoryIndex index.php index.html\r\n# END SOKNA MANAGED\r\n";
            File.WriteAllText(main,flat,Utf8);
            var direct=Read(main);var directOn=direct.Render(web,new(true,"192.168.1.0/24"));
            var vendorConditional=VendorMatch(vendor);
            if(direct.Port!=18081||direct.Enabled||!PrerequisiteInspection.Same(direct.DocumentRoot,web)||!directOn.Enabled||
               !vendorConditional.Success||!directOn.Text.Contains(vendorConditional.Value,StringComparison.Ordinal)||!direct.MatchesDisk())
                throw Bad("apache_vendor_flat_admission_failed");
            checks.Add("PINNED_VENDOR_FLAT_WRITER_SHAPE_ADMITTED");
            foreach(bool listenerInMain in new[]{true,false})
            {
                string mainTemplate=listen.Replace(vendor,listenerInMain?"Listen 127.0.0.1:18081":"# SOKNA test listener in owned include",1);
                mainTemplate+="\r\nServerName 127.0.0.1:18081\r\n"+Begin+"\r\nInclude \""+Srvroot+"/conf/extra/"+Path.GetFileName(child)+"\"\r\n"+End+"\r\n";
                string include=Header+"\r\n"+(listenerInMain?"":"Listen 127.0.0.1:18081\r\n")+
                    "<VirtualHost 127.0.0.1:18081>\r\nServerName localhost\r\nDocumentRoot \""+w+"\"\r\n<Directory \""+w+"\">\r\nOptions Indexes FollowSymLinks\r\nAllowOverride All\r\nRequire local\r\n</Directory>\r\n<FilesMatch \\.php$>\r\nSetHandler application/x-httpd-php\r\n</FilesMatch>\r\nDirectoryIndex index.php index.html\r\n</VirtualHost>\r\n";
                File.WriteAllText(main,mainTemplate,Utf8);File.WriteAllText(child,include,Utf8);
                var original=Read(main);
                foreach(var candidate in new[]{original.Render(web,LanPolicy.Off),original.Render(web,new(true,"192.168.1.0/24"))})
                {
                    candidate.Validate(path=>{
                        var psi=new ProcessStartInfo(httpd){UseShellExecute=false,CreateNoWindow=true,RedirectStandardOutput=true,RedirectStandardError=true,WorkingDirectory=apacheRoot};
                        psi.ArgumentList.Add("-t");psi.ArgumentList.Add("-f");psi.ArgumentList.Add(path);
                        using var process=Process.Start(psi)??throw new InvalidOperationException("Apache syntax test could not start");
                        var so=process.StandardOutput.ReadToEndAsync();var se=process.StandardError.ReadToEndAsync();
                        if(!process.WaitForExit(30000)){process.Kill(true);throw new TimeoutException("Apache syntax test timed out");}
                        Task.WaitAll(so,se);diagnostics.Add((so.Result+se.Result).Trim());
                        if(process.ExitCode!=0)throw Bad("apache_native_syntax_failed");
                    });
                    checks.Add((listenerInMain?"MAIN_LISTEN":"INCLUDE_LISTEN")+(candidate.Enabled?"_LAN_ON":"_LAN_OFF"));
                }
                if(!original.MatchesDisk())throw Bad("apache_candidate_validation_mutated_original");
            }
            File.WriteAllText(receipt,JsonSerializer.Serialize(new{status="PASS",checks,diagnostics,native_listener_started=false,native_firewall_mutation=false,peer_connection=false,production_authorized=false}),Utf8);
            return 0;
        }
        catch(Exception ex)
        {
            File.WriteAllText(receipt,JsonSerializer.Serialize(new{status="INCOMPLETE",checks,diagnostics,error=ex.Message,native_listener_started=false,native_firewall_mutation=false,production_authorized=false}),Utf8);
            return 95;
        }
        finally
        {
            File.Delete(main);File.Delete(child);
            var temp=Path.GetDirectoryName(Path.GetDirectoryName(web)!)!;
            if(Directory.Exists(temp))Directory.Delete(temp,true);
        }
    }
}
