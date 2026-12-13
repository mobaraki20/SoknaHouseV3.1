using Microsoft.Win32;
using System.Buffers.Binary;
using System.Diagnostics;
using System.Net;
using System.Net.NetworkInformation;
using System.Net.Sockets;
using System.Text;
using System.Text.Json;
using System.Text.RegularExpressions;

namespace Sokna.Prerequisites.Setup;

// Owned by Prerequisites only. No Web, database, service registration or
// operational credential changes. Disabled unless the Windows operator opts in.
internal sealed record LanPolicy(bool Enabled, string Network, string? Profile = "Private")
{
    public static LanPolicy Off => new(false, "");
}

internal static class LanAccess
{
    private const string Marker = "SOKNA Local LAN v1";
    private static readonly Regex Listen = new(@"(?im)^[ \t]*Listen[ \t]+(127\.0\.0\.1|0\.0\.0\.0):([0-9]+)[ \t]*\r?$");
    private static readonly Regex AnyListen = new(@"(?im)^[ \t]*Listen[ \t]+[^\r\n]+");
    private static readonly Regex Managed = new(@"(?ms)^# BEGIN SOKNA MANAGED\r?\n.*?^# END SOKNA MANAGED[ \t]*\r?$");
    private static readonly Regex LanBlock = new(@"(?ms)^# BEGIN SOKNA LAN ACCESS\r?\n.*?^# END SOKNA LAN ACCESS[ \t]*\r?\n?");
    private static readonly Regex Access = new(@"(?im)^([ \t]*)Require[ \t]+(?:all[ \t]+granted|ip[ \t]+127\.0\.0\.1[ \t]+::1(?:[ \t]+[0-9./]+)?)[ \t]*\r?$");
    internal static string StatePath(string infra) => Path.Combine(infra, "lan-access-v1.json");

    internal static FileStream Lock(string infra)
    {
        Directory.CreateDirectory(infra);
        return new FileStream(Path.Combine(infra, "lan-access.lock"), FileMode.OpenOrCreate, FileAccess.ReadWrite, FileShare.None);
    }

    private static uint Num(IPAddress ip) => BinaryPrimitives.ReadUInt32BigEndian(ip.GetAddressBytes());
    private static string Ip(uint n) => new IPAddress(new byte[] { (byte)(n >> 24), (byte)(n >> 16), (byte)(n >> 8), (byte)n }).ToString();
    private static bool Private(uint n) => (n & 0xff000000u) == 0x0a000000u || (n & 0xfff00000u) == 0xac100000u || (n & 0xffff0000u) == 0xc0a80000u;

    internal static (uint First, uint Last, int Prefix) Parse(string network)
    {
        var p = network.Split('/');
        if (p.Length != 2 || !IPAddress.TryParse(p[0], out var ip) || ip.AddressFamily != AddressFamily.InterNetwork || ip.ToString() != p[0] ||
            !int.TryParse(p[1], out int prefix) || prefix < 16 || prefix > 30 || p[1] != prefix.ToString())
            throw new InvalidOperationException("شبکه مجاز باید یک زیرشبکه IPv4 خصوصی مشخص مانند 192.168.1.0/24 باشد (پیشوند 16 تا 30).");
        uint first = Num(ip), mask = uint.MaxValue << (32 - prefix), last = first | ~mask;
        if ((first & mask) != first || !Private(first) || !Private(last))
            throw new InvalidOperationException("آدرس شبکه مجاز باید canonical و کاملاً داخل بازه خصوصی IPv4 باشد.");
        return (first, last, prefix);
    }

    internal static LanPolicy Validate(LanPolicy p)
    {
        if (!p.Enabled) return LanPolicy.Off;
        Parse(p.Network);
        // Missing profile is the historical private-only policy.
        var profile = p.Profile ?? "Private";
        if (!SupportedProfile(profile)) throw new InvalidOperationException("پروفایل شبکه برای دسترسی داخلی مجاز نیست.");
        return p with { Profile = profile };
    }

    internal static bool SupportedProfile(string? profile) => profile is "Private" or "Public";

    internal static LanPolicy Load(string infra)
    {
        var path = StatePath(infra);
        if (!File.Exists(path)) return LanPolicy.Off;
        var p = JsonSerializer.Deserialize<LanPolicy>(File.ReadAllText(path, Encoding.UTF8))
            ?? throw new InvalidOperationException("تنظیمات شبکه داخلی قابل خواندن نیست.");
        return Validate(p);
    }

    internal static void WriteAtomic(string path, byte[] bytes)
    {
        var tmp = path + ".sokna-lan-" + Guid.NewGuid().ToString("N") + ".tmp";
        try
        {
            using (var stream = new FileStream(tmp, FileMode.CreateNew, FileAccess.Write, FileShare.None, 4096, FileOptions.WriteThrough))
            { stream.Write(bytes); stream.Flush(true); }
            if (File.Exists(path)) File.Replace(tmp, path, null);
            else File.Move(tmp, path);
        }
        finally { if (File.Exists(tmp)) File.Delete(tmp); }
    }

    internal static void Save(string infra, LanPolicy p) =>
        WriteAtomic(StatePath(infra), JsonSerializer.SerializeToUtf8Bytes(Validate(p)));

    private static InvalidDataException Topology(string code)=>new(code);
    private static Match LegacyWebBlock(string text,string? expected=null)
    {
        var roots=Regex.Matches(text,"(?im)^[ \\t]*DocumentRoot[ \\t]+\"([^\"]+)\"[ \\t]*\\r?$");
        if(roots.Count!=1)throw Topology("apache_document_root_ambiguous");
        string path=roots[0].Groups[1].Value;
        if(expected!=null&&!PrerequisiteInspection.Same(path,expected))throw Topology("apache_document_root_mismatch");
        if(Regex.IsMatch(text,@"(?im)^[ \t]*<(?:Location(?:Match)?|DirectoryMatch)\b"))
            throw Topology("apache_legacy_acl_override");
        var blocks=Regex.Matches(text,"(?ims)^[ \\t]*<Directory[ \\t]+\"([^\"]+)\">[ \\t]*\\r?\\n.*?^[ \\t]*</Directory>[ \\t]*\\r?$")
            .Cast<Match>().Where(m=>PrerequisiteInspection.Same(m.Groups[1].Value,path)).ToArray();
        if(blocks.Length!=1||Access.Matches(blocks[0].Value).Count!=1)throw Topology("apache_web_directory_acl_ambiguous");
        var block=blocks[0];
        foreach(var line in block.Value.Split('\n').Skip(1).SkipLast(1))
        {
            var directive=line.Trim();
            if(directive.Length==0||directive.StartsWith("#",StringComparison.Ordinal))continue;
            if(Regex.IsMatch(directive,@"(?i)^(?:Options[ \t]+[A-Za-z+\- \t]+|AllowOverride[ \t]+(?:All|None)|DirectoryIndex[ \t]+[A-Za-z0-9._ \t]+)$"))continue;
            if(Access.IsMatch(directive))continue;
            throw Topology("apache_web_directory_acl_unsupported");
        }
        // Reject more-specific physical directory grants in an unmarked
        // topology. The canonical managed LAN block is removed by caller.
        var prefix=PrerequisiteInspection.Full(path)??throw Topology("apache_document_root_mismatch");
        foreach(Match m in Regex.Matches(text,"(?im)^[ \\t]*<Directory[ \\t]+\"([^\"]+)\">"))
        {
            var candidate=PrerequisiteInspection.Full(m.Groups[1].Value);
            if(candidate!=null&&candidate.StartsWith(prefix+"\\",StringComparison.OrdinalIgnoreCase))
                throw Topology("apache_legacy_acl_override");
        }
        return block;
    }
    internal static (int Port, bool Enabled) ReadListener(string text)
    {
        var matches = Listen.Matches(text);
        // This is the standard SOKNA-owned HTTP configuration, not an arbitrary
        // third-party vhost/reverse proxy. Fail closed on unmanaged topology.
        if(matches.Count!=1||AnyListen.Matches(text).Count!=1||
           !int.TryParse(matches[0].Groups[2].Value,out var port)||port<1024||port>65535||port==3306)
            throw Topology("apache_listener_ambiguous");
        if(Regex.IsMatch(text,@"(?im)^[ \t]*Include(?:Optional)?[ \t]+"))throw Topology("apache_unverified_include");
        if(Regex.IsMatch(text,@"(?im)^[ \t]*<VirtualHost\b"))throw Topology("apache_unverified_vhost");
        if(Regex.IsMatch(text,@"(?im)^[ \t]*(?:LoadModule[ \t]+remoteip_module\b|RemoteIP\w+\b)"))throw Topology("apache_remoteip_unsupported");
        int managed=Managed.Matches(text).Count;
        int begins=Regex.Matches(text,@"(?m)^# BEGIN SOKNA MANAGED[ \t]*\r?$").Count;
        int ends=Regex.Matches(text,@"(?m)^# END SOKNA MANAGED[ \t]*\r?$").Count;
        if(managed>1||managed!=begins||managed!=ends)throw Topology("apache_managed_marker_ambiguous");
        bool enabled=matches[0].Groups[1].Value=="0.0.0.0";
        if(enabled&&LanBlock.Matches(text).Count!=1)throw Topology("apache_unmanaged_wildcard");
        if(LanBlock.Matches(text).Count>1)throw Topology("apache_lan_marker_ambiguous");
        // Pre-marker flat configurations are accepted only with one
        // explicit Local DocumentRoot and its exact simple ACL stanza.
        if(managed==0)LegacyWebBlock(LanBlock.Replace(text,""));
        return (port, enabled);
    }

    internal static string Render(string text, string webPublicPath, LanPolicy policy)
    {
        policy = Validate(policy);
        var (port, _) = ReadListener(text);
        text = LanBlock.Replace(text, "");
        var match=Managed.Match(text);
        if(!match.Success)match=LegacyWebBlock(text,webPublicPath);
        var block=match.Value;
        if(Access.Matches(block).Count!=1||
           !Regex.Matches(block,"(?im)^[ \\t]*<Directory[ \\t]+\"([^\"]+)\">").Cast<Match>().Any(m=>PrerequisiteInspection.Same(m.Groups[1].Value,webPublicPath)))
            throw Topology("apache_web_directory_acl_mismatch");
        var replacement = "Require ip 127.0.0.1 ::1" + (policy.Enabled ? " " + policy.Network : "");
        block = Access.Replace(block, m => m.Groups[1].Value + replacement, 1);
        text = text[..match.Index] + block + text[(match.Index + match.Length)..];
        text = Listen.Replace(text, "Listen " + (policy.Enabled ? "0.0.0.0" : "127.0.0.1") + ":" + port, 1);
        var w = webPublicPath.Replace('\\', '/');
        // Keep bootstrap and internal service APIs loopback-only. Do not
        // repurpose H341's separately configured HTTPS staff gateway.
        text += "\r\n# BEGIN SOKNA LAN ACCESS\r\n";
        foreach (var sub in new[] { "setup", "internal", "lan-staff" })
            text += "<Directory \"" + w + "/" + sub + "\">\r\n    Require ip 127.0.0.1 ::1\r\n</Directory>\r\n";
        return text + "# END SOKNA LAN ACCESS\r\n";
    }

    internal static string[] Addresses(string? network = null)
    {
        var range = network == null ? (0u, uint.MaxValue, 0) : Parse(network);
        return NetworkInterface.GetAllNetworkInterfaces()
            .Where(n => n.OperationalStatus == OperationalStatus.Up && n.NetworkInterfaceType != NetworkInterfaceType.Loopback && n.NetworkInterfaceType != NetworkInterfaceType.Tunnel)
            .SelectMany(n => n.GetIPProperties().UnicastAddresses)
            .Where(a => a.Address.AddressFamily == AddressFamily.InterNetwork && Private(Num(a.Address)) && Num(a.Address) >= range.Item1 && Num(a.Address) <= range.Item2 && (network == null || a.PrefixLength <= range.Item3))
            .Select(a => a.Address.ToString()).Distinct().OrderBy(x => x).ToArray();
    }

    internal static string SuggestedNetwork()
    {
        foreach (var n in NetworkInterface.GetAllNetworkInterfaces().Where(n => n.OperationalStatus == OperationalStatus.Up && n.NetworkInterfaceType != NetworkInterfaceType.Loopback && n.NetworkInterfaceType != NetworkInterfaceType.Tunnel))
            foreach (var a in n.GetIPProperties().UnicastAddresses)
                if (a.Address.AddressFamily == AddressFamily.InterNetwork && Private(Num(a.Address)) && a.PrefixLength is >= 16 and <= 30)
                    return Ip(Num(a.Address) & (uint.MaxValue << (32 - a.PrefixLength))) + "/" + a.PrefixLength;
        return "";
    }

    // Complement of the approved network and loopback; explicit block rules
    // also take precedence over a stale broad allow rule from another program.
    internal static string[] Outside(string? network)
    {
        var excluded = new List<(uint First, uint Last)> { (0x7f000000u, 0x7fffffffu) };
        if (network != null) { var p = Parse(network); excluded.Add((p.First, p.Last)); }
        ulong next = 0;
        var result = new List<string>();
        foreach (var e in excluded.OrderBy(x => x.First))
        {
            if (next < e.First) AddRange(next, (ulong)e.First - 1);
            next = (ulong)e.Last + 1;
        }
        if (next <= uint.MaxValue) AddRange(next, uint.MaxValue);
        return result.ToArray();

        void AddRange(ulong start, ulong end)
        {
            // Canonical CIDR decomposition, no special "Any" keyword.
            while (start <= end)
            {
                ulong size = start == 0 ? 1UL << 32 : start & (~start + 1);
                while (size > end - start + 1) size >>= 1;
                int prefix = 32 - System.Numerics.BitOperations.Log2(size);
                result.Add(Ip((uint)start) + "/" + prefix);
                start += size;
            }
        }
    }

    internal static void VerifyServiceOwner(string httpd, string conf)
    {
        using var key = Registry.LocalMachine.OpenSubKey(@"SYSTEM\CurrentControlSet\Services\SoknaApache")
            ?? throw new InvalidOperationException("سرویس SoknaApache ثبت نشده است.");
        var cmd = Environment.ExpandEnvironmentVariables(key.GetValue("ImagePath") as string ?? "").Trim();
        if (!cmd.StartsWith("\"" + httpd + "\" ", StringComparison.OrdinalIgnoreCase) &&
            !cmd.StartsWith(httpd + " ", StringComparison.OrdinalIgnoreCase))
            throw new InvalidOperationException("مالک سرویس Apache با مسیر انتخاب‌شده یکی نیست.");
        using var parameters = key.OpenSubKey("Parameters");
        var args = parameters?.GetValue("ConfigArgs");
        var values = args is string[] a ? string.Join(" ", a) : args as string ?? "";
        var all = cmd + " " + values;
        // The existing installer registers the absolute -f path. Reject an
        // alternate config rather than reconfiguring an unrelated service.
        var f = Regex.Match(all, @"(?:^|\s)-f\s+(?:""([^""]+)""|([^\s]+))", RegexOptions.IgnoreCase);
        if (f.Success && !string.Equals(Path.GetFullPath(f.Groups[1].Success ? f.Groups[1].Value : f.Groups[2].Value), conf, StringComparison.OrdinalIgnoreCase))
            throw new InvalidOperationException("پیکربندی فعال سرویس Apache قابل تطبیق نیست.");
    }

    // Readiness describes effective firewall protection, not LAN permission.
    // Owner accepts trusted-network HTTP when profiles are disabled; keep
    // scoped owned rules for when the firewall is enabled again. No global
    // profile changes and no override of active organizational restrictions.
    internal static bool FirewallProfileReady(string? name,string? enabled,string? inboundDefault,string? localRules,string? inboundRules)
    {
        if(name is not ("Private" or "Public" or "Domain")||enabled!="True"||inboundDefault!="Block")return false;
        if(name!="Private"&&inboundRules=="False")return true;
        return (localRules is "True" or "NotConfigured")&&(inboundRules is "True" or "NotConfigured");
    }

    internal static bool FirewallProfileAdmitted(string? name,string? enabled,string? inboundDefault,string? localRules,string? inboundRules)
    {
        if(name is not ("Private" or "Public" or "Domain"))return false;
        return enabled=="False" || FirewallProfileReady(name,enabled,inboundDefault,localRules,inboundRules);
    }

    // A selected Public profile must actually admit local inbound rules.
    // Shielded, unselected profiles can remain blocked by organizational policy.
    internal static bool SelectedProfileAdmitted(string? name,string? enabled,string? inboundDefault,string? localRules,string? inboundRules)
        => SupportedProfile(name) && (enabled=="False" || (enabled=="True" && inboundDefault=="Block" &&
            (localRules is "True" or "NotConfigured") && (inboundRules is "True" or "NotConfigured")));

    internal static void Firewall(string httpd, int port, LanPolicy policy, bool verifyOnly = false)
    {
        policy = Validate(policy);
        if (port < 1024 || port > 65535 || port == 3306) throw new InvalidOperationException("پورت شبکه معتبر نیست.");
        if (policy.Enabled && Addresses(policy.Network).Length == 0)
            throw new InvalidOperationException("هیچ رابط IPv4 فعال در شبکه انتخاب‌شده وجود ندارد.");
        using var proc = new Process();
        proc.StartInfo = new ProcessStartInfo {
            FileName = Path.Combine(Environment.SystemDirectory, @"WindowsPowerShell\v1.0\powershell.exe"),
            UseShellExecute = false, CreateNoWindow = true, RedirectStandardOutput = true, RedirectStandardError = true
        };
        foreach (var arg in new[] { "-NoProfile", "-NonInteractive", "-Command", FirewallScript }) proc.StartInfo.ArgumentList.Add(arg);
        var env = proc.StartInfo.Environment;
        env["SOKNA_LAN_HTTPD"] = httpd;
        env["SOKNA_LAN_PORT"] = port.ToString();
        env["SOKNA_LAN_ENABLE"] = policy.Enabled ? "1" : "0";
        env["SOKNA_LAN_VERIFY_ONLY"] = verifyOnly ? "1" : "0";
        env["SOKNA_LAN_NETWORK"] = policy.Network;
        env["SOKNA_LAN_PROFILE"] = policy.Profile ?? "Private";
        env["SOKNA_LAN_IPS"] = string.Join(",", policy.Enabled ? Addresses(policy.Network) : Array.Empty<string>());
        env["SOKNA_LAN_OUTSIDE"] = string.Join(",", Outside(policy.Enabled ? policy.Network : null));
        env["SOKNA_LAN_NONLOOPBACK"] = string.Join(",", Outside(null));
        proc.Start();
        var output = proc.StandardOutput.ReadToEndAsync(); var error = proc.StandardError.ReadToEndAsync();
        if (!proc.WaitForExit(90000)) { proc.Kill(true); throw new TimeoutException("Windows Firewall policy timed out."); }
        Task.WaitAll(output, error);
        if (proc.ExitCode != 0 || !output.Result.Contains("SOKNA_LAN_FIREWALL_OK", StringComparison.Ordinal))
            throw new InvalidOperationException("Windows Firewall: " + error.Result.Trim() + " " + output.Result.Trim());
    }

    private const string FirewallScript = """
$ErrorActionPreference='Stop'
$group='SOKNA Local LAN v1'
$names=@('SOKNA-LAN-v1-RemoteBlock','SOKNA-LAN-v1-LocalBlock','SOKNA-LAN-v1-ProfileBlock','SOKNA-LAN-v1-PrivateAllow')
$enable=$env:SOKNA_LAN_ENABLE -eq '1'
$selectedProfile=$env:SOKNA_LAN_PROFILE
if($enable){
  if($selectedProfile -notin @('Private','Public')){throw 'Unsupported LAN profile.'}
  $blockedProfiles=@('Private','Public','Domain'|Where-Object {$_ -ne $selectedProfile})
  $profiles=@(Get-NetFirewallProfile -PolicyStore ActiveStore)
  # Disabled profiles are advisory, not a veto, by explicit owner decision.
  # Preserve active profile restrictions; do not change global policy.
  # Still configure and verify the four scoped owned rules for future use.
  $namesSeen=@($profiles|ForEach-Object {"$($_.Name)"})
  if($profiles.Count -ne 3 -or @('Private','Public','Domain'|Where-Object {$_ -notin $namesSeen}).Count){throw 'Firewall profile identity is incomplete; policy not changed.'}
  foreach($profile in $profiles){
    $name="$($profile.Name)"
    if("$($profile.Enabled)" -eq 'False'){continue}
    if("$($profile.Enabled)" -ne 'True' -or "$($profile.DefaultInboundAction)" -ne 'Block'){throw "Active firewall policy for $name does not admit the scoped LAN rules; policy not changed."}
    $shielded=$name -ne 'Private' -and $name -ne $selectedProfile -and "$($profile.AllowInboundRules)" -eq 'False'
    if(-not $shielded -and ("$($profile.AllowLocalFirewallRules)" -notin @('True','NotConfigured') -or "$($profile.AllowInboundRules)" -notin @('True','NotConfigured'))){throw "Scoped firewall rule admission not established for $name; policy not changed."}
  }
  $connected=@(Get-NetConnectionProfile|Where-Object NetworkCategory -eq $selectedProfile)
  $ips=@($env:SOKNA_LAN_IPS.Split(',')|Where-Object {$_})
  if(-not @((Get-NetIPAddress -AddressFamily IPv4)|Where-Object { $_.IPAddress -in $ips -and $_.InterfaceIndex -in $connected.InterfaceIndex }).Count){throw 'No connected interface in the approved subnet and profile.'}
}
foreach($name in $names){
  $old=Get-NetFirewallRule -PolicyStore PersistentStore -Name $name -ErrorAction SilentlyContinue
  if($old -and $old.Group -ne $group){throw 'Firewall rule name belongs to another owner.'}
}
if($env:SOKNA_LAN_VERIFY_ONLY-ne'1'){
foreach($name in $names){
  Get-NetFirewallRule -PolicyStore PersistentStore -Name $name -ErrorAction SilentlyContinue | Remove-NetFirewallRule -ErrorAction Stop
}}
if($enable){
  $base=@{PolicyStore='PersistentStore';Group=$group;Direction='Inbound';Enabled='True';Program=$env:SOKNA_LAN_HTTPD;Protocol='TCP';LocalPort=[int]$env:SOKNA_LAN_PORT}
  $outside=$env:SOKNA_LAN_OUTSIDE.Split(',')
  $nonloop=$env:SOKNA_LAN_NONLOOPBACK.Split(',')
  if($env:SOKNA_LAN_VERIFY_ONLY-ne'1'){
  New-NetFirewallRule @base -Name $names[0] -DisplayName $names[0] -Action Block -Profile Any -RemoteAddress $outside|Out-Null
  New-NetFirewallRule @base -Name $names[1] -DisplayName $names[1] -Action Block -Profile Any -LocalAddress $outside|Out-Null
  New-NetFirewallRule @base -Name $names[2] -DisplayName $names[2] -Action Block -Profile $blockedProfiles -RemoteAddress $nonloop|Out-Null
  New-NetFirewallRule @base -Name $names[3] -DisplayName $names[3] -Action Allow -Profile $selectedProfile -LocalAddress $env:SOKNA_LAN_NETWORK -RemoteAddress $env:SOKNA_LAN_NETWORK -EdgeTraversalPolicy Block|Out-Null
  }
  # The effective store must contain all four rules with their exact owner,
  # profile, port, program, direction and action. Never relax other rules.
  function AddrKey($s){
    $s=[string]$s
    if($s -match '^(.+)/(\d+\.\d+\.\d+\.\d+)$'){
      $bits=([System.Net.IPAddress]::Parse($Matches[2]).GetAddressBytes()|ForEach-Object {[Convert]::ToString($_,2).PadLeft(8,'0')}) -join ''
      return $Matches[1]+'/'+(@($bits.ToCharArray()|Where-Object {$_ -eq '1'}).Count)
    }
    return $s
  }
  function SameAddresses($actual,$expected){
    $a=@($actual|ForEach-Object {AddrKey $_}|Sort-Object)
    $b=@($expected|ForEach-Object {AddrKey $_}|Sort-Object)
    return ($a.Count -eq $b.Count -and -not @(Compare-Object $a $b).Count)
  }
  for($i=0;$i -lt 4;$i++){
    $r=Get-NetFirewallRule -PolicyStore ActiveStore -Name $names[$i] -ErrorAction Stop
    $p=$r|Get-NetFirewallPortFilter; $app=$r|Get-NetFirewallApplicationFilter; $addr=$r|Get-NetFirewallAddressFilter
    $action=if($i -eq 3){'Allow'}else{'Block'}
    if("$($r.Enabled)" -ne 'True' -or "$($r.Direction)" -ne 'Inbound' -or "$($r.Action)" -ne $action -or $r.Group -ne $group -or $app.Program -ine $env:SOKNA_LAN_HTTPD -or "$($p.Protocol)" -notin @('TCP','6') -or "$($p.LocalPort)" -ne $env:SOKNA_LAN_PORT){throw 'Effective firewall filter mismatch.'}
    if($i -lt 2 -and "$($r.Profile)" -ne 'Any'){throw 'Block profile mismatch.'}
    if($i -eq 0 -and -not (SameAddresses $addr.RemoteAddress $outside)){throw 'Remote block scope mismatch.'}
    if($i -eq 1 -and -not (SameAddresses $addr.LocalAddress $outside)){throw 'Local block scope mismatch.'}
    if($i -eq 2 -and (@(Compare-Object @($blockedProfiles|Sort-Object) @("$($r.Profile)" -split ',\s*'|Sort-Object)).Count -or -not (SameAddresses $addr.RemoteAddress $nonloop))){throw 'Unselected profile block scope mismatch.'}
    if($i -eq 3 -and ("$($r.Profile)" -ne $selectedProfile -or "$($r.EdgeTraversalPolicy)" -ne 'Block' -or -not (SameAddresses $addr.LocalAddress @($env:SOKNA_LAN_NETWORK)) -or -not (SameAddresses $addr.RemoteAddress @($env:SOKNA_LAN_NETWORK)))){throw 'Selected profile allow scope mismatch.'}
  }
}else{
  foreach($name in $names){if(Get-NetFirewallRule -PolicyStore ActiveStore -Name $name -ErrorAction SilentlyContinue){throw 'Owned firewall rule remains in effective store.'}}
}
Write-Output 'SOKNA_LAN_FIREWALL_OK'
""";

    internal static int SelfTest()
    {
        if(!FirewallProfileReady("Private","True","Block","True","True")||
           !FirewallProfileReady("Public","True","Block","False","False")||
           !FirewallProfileReady("Domain","True","Block","False","False")||
           FirewallProfileReady("Private","True","Block","False","False")||
           FirewallProfileReady("Domain","False","Block","False","False")||
           FirewallProfileReady("Public","True","Allow","False","False")||
           FirewallProfileReady("Public","True","Block","False","True")||
           FirewallProfileReady("Private","True","Block",null,"True"))return 28;
        foreach(var name in new[]{"Private","Public","Domain"})
        {
            if(!FirewallProfileAdmitted(name,"False","Allow","False","False")||
               FirewallProfileReady(name,"False","Block","True","True")||
               FirewallProfileAdmitted(name,null,"Block","True","True"))return 29;
        }
        if(FirewallProfileAdmitted("Unknown","False","Block","True","True")||
           FirewallProfileAdmitted("Private","True","Block","False","False")||
           !FirewallProfileAdmitted("Private","True","Block","True","True"))return 30;
        if(!SelectedProfileAdmitted("Public","True","Block","True","True")||
           !SelectedProfileAdmitted("Public","False","Allow","False","False")||
           SelectedProfileAdmitted("Public","True","Block","False","False")||
           SelectedProfileAdmitted("Domain","True","Block","True","True")||
           SelectedProfileAdmitted("Unknown","False","Block","True","True"))return 35;
        var legacy=JsonSerializer.Deserialize<LanPolicy>("{\"Enabled\":true,\"Network\":\"192.168.1.0/24\"}");
        if(legacy==null||Validate(legacy).Profile!="Private"||
           Validate(new(true,"192.168.1.0/24","Public")).Profile!="Public")return 36;
        try{Validate(new(true,"192.168.1.0/24","Domain"));return 37;}catch(InvalidOperationException){}
        var p = Parse("192.168.1.0/24");
        if (Ip(p.First) != "192.168.1.0" || Ip(p.Last) != "192.168.1.255") return 21;
        foreach (var invalid in new[] {"0.0.0.0/0","8.8.8.0/24","192.168.1.1/24","192.168.0.0/8","127.0.0.0/24","::/0","192.168.1.0/24;foo"})
        { try { Parse(invalid); return 22; } catch (InvalidOperationException) {} }
        var outside = Outside("192.168.1.0/24");
        ulong total = 0;
        foreach (var n in outside)
        {
            var a=n.Split('/'); uint start=Num(IPAddress.Parse(a[0])); var size=1UL << (32-int.Parse(a[1]));
            ulong end=(ulong)start+size-1;
            if ((start <= p.Last && end >= p.First) || (start <= 0x7fffffffu && end >= 0x7f000000u)) return 23;
            total+=size;
        }
        if (total != (1UL<<32)-(1UL<<24)-256) return 24;
        var original="Listen 127.0.0.1:18081\r\n# BEGIN SOKNA MANAGED\r\n<Directory \"C:/SOKNA/Web/public\">\r\n    Require all granted\r\n</Directory>\r\n# END SOKNA MANAGED\r\n";
        var yes=Render(original,@"C:\SOKNA\Web\public",new(true,"192.168.1.0/24"));
        if (ReadListener(yes)!=(18081,true) || !yes.Contains("Require ip 127.0.0.1 ::1 192.168.1.0/24") || !yes.Contains("/setup")) return 25;
        var no=Render(yes,@"C:\SOKNA\Web\public",LanPolicy.Off);
        if (ReadListener(no)!=(18081,false) || no.Contains("192.168.1.0/24") || LanBlock.Matches(no).Count!=1) return 26;
        try { Render(original+"Listen 80\n",@"C:\SOKNA\Web\public",LanPolicy.Off); return 27; } catch(InvalidDataException) {}
        var historical="Listen 127.0.0.1:18080\r\nDocumentRoot \"C:/SOKNA/Web/public\"\r\n<Directory \"C:/SOKNA/Web/public\">\r\nOptions Indexes FollowSymLinks\r\nAllowOverride All\r\nRequire all granted\r\n</Directory>\r\n";
        var historicalOn=Render(historical,@"C:\SOKNA\Web\public",new(true,"192.168.1.0/24"));
        if(ReadListener(historicalOn)!=(18080,true)||!historicalOn.Contains("Require ip 127.0.0.1 ::1 192.168.1.0/24")||
           !historicalOn.Contains("Options Indexes FollowSymLinks")||!historicalOn.Contains("/internal"))return 31;
        var historicalOff=Render(historicalOn,@"C:\SOKNA\Web\public",LanPolicy.Off);
        if(ReadListener(historicalOff)!=(18080,false)||historicalOff.Contains("192.168.1.0/24"))return 32;
        try{Render(historical+"Include conf/extra/unknown.conf\n",@"C:\SOKNA\Web\public",LanPolicy.Off);return 33;}catch(InvalidDataException e){if(e.Message!="apache_unverified_include")return 34;}
        return 0;
    }
}
