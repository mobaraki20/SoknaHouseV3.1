using System.Diagnostics;
using System.Net;
using System.Net.NetworkInformation;
using System.Net.Sockets;
using System.Buffers.Binary;
using System.Text;
using System.Text.Json;
using System.Text.RegularExpressions;

namespace Sokna.Prerequisites.Setup;

internal sealed record AdapterObservation(int Index,string Kind,string Address,int Prefix,string Subnet,string Category,string? SuggestedUrl,bool Candidate)
{
    public override string ToString()=>Address+"/"+Prefix+"  |  "+Subnet+"  |  "+Kind+"  |  "+Category;
}

internal sealed record SecurityObservation(string MariaScope,string FirewallState,string[] DisabledProfiles,bool FirewallQualified,bool FirewallAdmitted=false)
{
    public bool CanConsiderLan=>MariaScope=="loopback"&&FirewallAdmitted;
    public string DatabaseText=>MariaScope switch {
        "loopback"=>"شنونده متعلق به MariaDB فقط محلی است.",
        "non_loopback"=>"هشدار: MariaDB روی آدرس غیرمحلی گوش می‌دهد. اتصال از دستگاه دیگر آزموده نشده است.",
        _=>"مالکیت یا محدودیت شنونده پایگاه داده احراز نشده است."};
    public string FirewallText=>FirewallState switch {
        "disabled"=>"هشدار: فایروال خاموش است ("+string.Join(" / ",DisabledProfiles)+"). دسترسی در شبکه مورد اعتماد مجاز است؛ حفاظت معادل فایروال وجود ندارد.",
        "qualified"=>"فایروال روشن است؛ قواعد اختصاصی هنگام اعمال بررسی می‌شوند.",
        "policy_review"=>"سیاست فعال فایروال یا پذیرش قواعد اختصاصی نیازمند بررسی است.",
        _=>"وضعیت فایروال احراز نشده است؛ قواعد اختصاصی باید قابل بررسی باشند."};
}

internal static class PrerequisiteDiagnostics
{
    internal static SecurityObservation Security(JsonElement? report)
    {
        string db="unknown",fw="unknown";string[] disabled=Array.Empty<string>();bool qualified=false,admitted=false;
        if(report is not { } j||j.ValueKind!=JsonValueKind.Object)return new(db,fw,disabled,qualified);
        try{
            var svc=j.GetProperty("services").EnumerateArray().Where(a=>a.GetProperty("name").GetString()=="SoknaMariaDB"&&a.GetProperty("state").GetString()=="Running").ToArray();
            var ls=j.GetProperty("listeners").EnumerateArray().Where(a=>a.GetProperty("port").GetInt32()==3306).ToArray();
            if(svc.Length==1&&ls.Length>0&&ls.All(a=>a.GetProperty("pid").GetInt32()==svc[0].GetProperty("pid").GetInt32()&&a.GetProperty("mariadb_executable_match").GetBoolean()))
                db=ls.All(a=>a.GetProperty("address").GetString()=="127.0.0.1")?"loopback":"non_loopback";
        }catch{}
        try{
            if(j.GetProperty("firewall_status").GetString()=="observed")
            {
                var profiles=j.GetProperty("profiles").EnumerateArray().ToArray();
                var names=profiles.Select(a=>a.GetProperty("name").GetString()??"").ToArray();
                disabled=profiles.Where(a=>a.GetProperty("enabled").GetString()=="False").Select(a=>a.GetProperty("name").GetString()??"").ToArray();
                qualified=names.Length==3&&new[]{"Private","Public","Domain"}.All(names.Contains)&&profiles.All(a=>LanAccess.FirewallProfileReady(a.GetProperty("name").GetString(),a.GetProperty("enabled").GetString(),a.GetProperty("default_inbound").GetString(),a.GetProperty("local_rules").GetString(),a.GetProperty("inbound_rules").GetString()));
                admitted=names.Length==3&&new[]{"Private","Public","Domain"}.All(names.Contains)&&profiles.All(a=>LanAccess.FirewallProfileAdmitted(a.GetProperty("name").GetString(),a.GetProperty("enabled").GetString(),a.GetProperty("default_inbound").GetString(),a.GetProperty("local_rules").GetString(),a.GetProperty("inbound_rules").GetString()));
                fw=!admitted?"policy_review":disabled.Length>0?"disabled":qualified?"qualified":"policy_review";
            }
        }catch{}
        return new(db,fw,disabled,qualified,admitted);
    }

    internal static bool ProfileAdmitted(JsonElement? report,string? category)
    {
        if(!LanAccess.SupportedProfile(category)||report is not { } j)return false;
        try{
            if(j.GetProperty("firewall_status").GetString()!="observed")return false;
            var rows=j.GetProperty("profiles").EnumerateArray().Where(a=>a.GetProperty("name").GetString()==category).ToArray();
            if(rows.Length!=1)return false;
            var a=rows[0];
            return LanAccess.SelectedProfileAdmitted(category,a.GetProperty("enabled").GetString(),a.GetProperty("default_inbound").GetString(),a.GetProperty("local_rules").GetString(),a.GetProperty("inbound_rules").GetString());
        }catch{return false;}
    }

    internal static bool PolicyAdapterPresent(JsonElement? report,int? port,LanPolicy policy)
        => policy.Enabled && ProfileAdmitted(report,policy.Profile) &&
           Network(report,port).Any(a=>a.Candidate && a.Category==policy.Profile && a.Subnet==policy.Network);

    internal static AdapterObservation[] Network(JsonElement? report,int? port)
    {
        var categories=new Dictionary<int,string>();
        try{
            if(report is { } j&&j.GetProperty("firewall_status").GetString()=="observed")
                foreach(var n in j.GetProperty("connection_profiles").EnumerateArray())
                {
                    int index=n.GetProperty("interface_index").GetInt32();var category=n.GetProperty("category").GetString();
                    var valid=category is "Private" or "Public"?category:category=="DomainAuthenticated"?"Domain":"Unknown";
                    if(categories.TryGetValue(index,out var old)&&old!=valid)categories[index]="Unknown";else categories[index]=valid;
                }
        }catch{}
        var rows=new List<AdapterObservation>();
        try{
            foreach(var nic in NetworkInterface.GetAllNetworkInterfaces())
            {
                if(nic.OperationalStatus!=OperationalStatus.Up||nic.NetworkInterfaceType==NetworkInterfaceType.Loopback)continue;
                try{
                    var ipProps=nic.GetIPProperties();int index=ipProps.GetIPv4Properties()?.Index??-1;
                    var kind=nic.NetworkInterfaceType.ToString();var category=categories.GetValueOrDefault(index,"Unknown");
                    foreach(var u in ipProps.UnicastAddresses)
                    {
                        if(u.Address.AddressFamily!=AddressFamily.InterNetwork||IPAddress.IsLoopback(u.Address)||u.Address.Equals(IPAddress.Any))continue;
                        int prefix=u.PrefixLength;if(prefix<0||prefix>32)continue;
                        uint ip=BinaryPrimitives.ReadUInt32BigEndian(u.Address.GetAddressBytes()),mask=prefix==0?0u:uint.MaxValue<<(32-prefix),baseIp=ip&mask;
                        var bytes=new byte[4];BinaryPrimitives.WriteUInt32BigEndian(bytes,baseIp);
                        var subnet=new IPAddress(bytes)+"/"+prefix;
                        bool privateIp=(ip&0xff000000u)==0x0a000000u||(ip&0xfff00000u)==0xac100000u||(ip&0xffff0000u)==0xc0a80000u;
                        bool validSubnet=false;
                        if(privateIp&&prefix is >=16 and <=30)try{LanAccess.Parse(subnet);validSubnet=true;}catch{}
                        bool candidate=validSubnet&&LanAccess.SupportedProfile(category)&&nic.NetworkInterfaceType!=NetworkInterfaceType.Tunnel;
                        // Public is a Windows profile, not a public IP range.
                        // Unknown/Domain profiles remain visible but ineligible.
                        var url=candidate&&port is >=1024 and <=65535?$"http://{u.Address}:{port}/":null;
                        rows.Add(new(index,kind,u.Address.ToString(),prefix,subnet,category,url,candidate));
                    }
                }catch{}
            }
        }catch{}
        return rows.Distinct().OrderByDescending(a=>a.Candidate).ThenBy(a=>a.Index).ThenBy(a=>a.Address,StringComparer.Ordinal).ToArray();
    }

    // Bounded, read-only effective-store observation. Do not copy raw registry
    // arguments, ini files, credentials, command lines or logs into support.
    internal static JsonElement ReadRuntime(InstallObservation x)
    {
        const string script="""
$ErrorActionPreference='Stop'
$services=@(Get-CimInstance Win32_Service|Where-Object Name -in @('SoknaApache','SoknaMariaDB')|ForEach-Object{[pscustomobject]@{name=$_.Name;state=$_.State;pid=$_.ProcessId}})
$ports=@(3306)
if($env:SOKNA_WEB_PORT){$ports+= [int]$env:SOKNA_WEB_PORT}
$listeners=@(Get-NetTCPConnection -State Listen |Where-Object LocalPort -in $ports|ForEach-Object{
  $t=$_
  $p=Get-CimInstance Win32_Process -Filter ('ProcessId='+$t.OwningProcess) -ErrorAction SilentlyContinue
  [pscustomobject]@{address=$t.LocalAddress;port=$t.LocalPort;pid=$t.OwningProcess;process=$p.Name;parent_pid=$p.ParentProcessId;apache_executable_match=($null -ne $p -and $p.ExecutablePath -ieq $env:SOKNA_WEB_EXE);mariadb_executable_match=($null -ne $p -and $p.ExecutablePath -ieq $env:SOKNA_DB_EXE)}
})
$firewallStatus='observed'
$profiles=@();$rules=@();$network=@()
try{
  $profiles=@(Get-NetFirewallProfile -PolicyStore ActiveStore|ForEach-Object{[pscustomobject]@{name=$_.Name;enabled="$($_.Enabled)";default_inbound="$($_.DefaultInboundAction)";local_rules="$($_.AllowLocalFirewallRules)";inbound_rules="$($_.AllowInboundRules)"}})
  $network=@(Get-NetConnectionProfile|ForEach-Object{[pscustomobject]@{interface_index=$_.InterfaceIndex;category="$($_.NetworkCategory)"}})
  $rules=@(Get-NetFirewallRule -PolicyStore ActiveStore -Group 'SOKNA Local LAN v1' -ErrorAction SilentlyContinue|ForEach-Object{
    $r=$_;$p=$r|Get-NetFirewallPortFilter;$a=$r|Get-NetFirewallApplicationFilter;$addr=$r|Get-NetFirewallAddressFilter
    [pscustomobject]@{name=$r.Name;enabled="$($r.Enabled)";profile="$($r.Profile)";direction="$($r.Direction)";action="$($r.Action)";protocol="$($p.Protocol)";local_port=@($p.LocalPort);apache_executable_match=($a.Program -ieq $env:SOKNA_WEB_EXE);local_address=@($addr.LocalAddress);remote_address=@($addr.RemoteAddress);edge_traversal="$($r.EdgeTraversalPolicy)"}
  })
}catch{$firewallStatus='unknown'}
[pscustomobject]@{status='observed';services=$services;listeners=$listeners;firewall_status=$firewallStatus;profiles=$profiles;connection_profiles=$network;owned_lan_rules=$rules;effective_connectivity_verified=$false}|ConvertTo-Json -Depth 7 -Compress
""";
        try
        {
            using var p=new Process{StartInfo=new ProcessStartInfo{FileName=Path.Combine(Environment.SystemDirectory,@"WindowsPowerShell\v1.0\powershell.exe"),UseShellExecute=false,CreateNoWindow=true,RedirectStandardOutput=true,RedirectStandardError=true}};
            foreach(var a in new[]{"-NoProfile","-NonInteractive","-Command",script})p.StartInfo.ArgumentList.Add(a);
            p.StartInfo.Environment["SOKNA_WEB_PORT"]=x.ActualPort?.ToString()??"";
            p.StartInfo.Environment["SOKNA_WEB_EXE"]=x.Apache.Executable??"";
            p.StartInfo.Environment["SOKNA_DB_EXE"]=x.Maria.Executable??"";
            p.Start();var so=p.StandardOutput.ReadToEndAsync();var se=p.StandardError.ReadToEndAsync();
            if(!p.WaitForExit(30000)){p.Kill(true);throw new TimeoutException();}
            Task.WaitAll(so,se);if(p.ExitCode!=0)throw new InvalidOperationException();
            using var j=JsonDocument.Parse(so.Result,new JsonDocumentOptions{MaxDepth=20});return j.RootElement.Clone();
        }catch{return JsonSerializer.SerializeToElement(new{status="unknown",reason="runtime_probe_unavailable",effective_connectivity_verified=false});}
    }

    internal static string ServiceHealth(JsonElement runtime,string name,int? port)
    {
        try{
            if(!runtime.TryGetProperty("services",out var ss)||!runtime.TryGetProperty("listeners",out var ls))return "نامشخص";
            var found=ss.EnumerateArray().Where(s=>s.GetProperty("name").GetString()==name).ToArray();
            if(found.Length==0)return "ثبت نشده";
            if(found.Length!=1)return "نامشخص";
            var s=found[0];var state=s.GetProperty("state").GetString();
            if(state!="Running")return state=="Stopped"?"متوقف":"نیازمند بررسی";
            if(port==null)return "در حال اجرا؛ پورت نامشخص";
            int pid=s.GetProperty("pid").GetInt32();
            var owned=ls.EnumerateArray().Where(t=>t.GetProperty("port").GetInt32()==port.Value).ToArray();
            if(owned.Length==0)return "در حال اجرا؛ بدون شنونده";
            if(name=="SoknaMariaDB"&&owned.All(t=>t.GetProperty("pid").GetInt32()==pid&&t.GetProperty("mariadb_executable_match").GetBoolean()&&t.GetProperty("address").GetString()=="127.0.0.1"))return "در حال اجرا · محلی";
            if(name=="SoknaApache"&&owned.All(t=>t.GetProperty("apache_executable_match").GetBoolean()&&(t.GetProperty("pid").GetInt32()==pid||(t.TryGetProperty("parent_pid",out var parent)&&parent.ValueKind==JsonValueKind.Number&&parent.GetInt32()==pid))))return "در حال اجرا";
            return "شنونده نیازمند بررسی";
        }catch{return "نامشخص";}
    }
}

internal sealed partial class MainForm
{
    private JsonElement? _runtime;
    private void ApplyRuntime(JsonElement report,InstallObservation x)
    {
        _runtime=report;
        foreach(var (dep,name,port) in new (string,string,int?)[]{("apache","SoknaApache",x.ActualPort),("mariadb","SoknaMariaDB",3306)})
        {
            var h=PrerequisiteDiagnostics.ServiceHealth(report,name,port);_componentHealth[dep].Text=h=="شنونده نیازمند بررسی"?"نیازمند بررسی":h;_detailsTip.SetToolTip(_componentHealth[dep],h);_componentHealth[dep].ForeColor=h is "در حال اجرا" or "در حال اجرا · محلی"?SetupPalette.Good:SetupPalette.Warning;
        }
        // PHP is an executable, not an independent Windows service. File
        // metadata alone cannot claim the interpreter or Web login is healthy.
        _componentHealth["php"].Text=File.Exists(Path.Combine(x.SelectedRoot,"Infrastructure","PHP","php.exe"))?"فایل موجود":"پیدا نشد";
        var security=PrerequisiteDiagnostics.Security(report);
        var adapters=PrerequisiteDiagnostics.Network(report,x.ActualPort);
        _lanStatus.Text=x.Wildcard==true?"شبکه: شنونده فعال؛ اتصال تأیید نشده":!security.CanConsiderLan?"شبکه: پیش‌شرط امنیتی نیازمند بررسی":x.CanEnableLan?"شبکه: خاموش؛ آماده بررسی تنظیم":"شبکه: خاموش / هویت نیازمند بررسی";
        _lanStatus.ForeColor=!security.CanConsiderLan||!x.CanEnableLan?SetupPalette.Warning:SetupPalette.BrandDark;
        RenderDiagnosticSummary(x,report,adapters);
        _status.Text=JsonSerializer.Serialize(new{observation=x,runtime=report,security,network=adapters,scope="read-only; connectivity not verified"},new JsonSerializerOptions{WriteIndented=true});
    }

    private static bool VerifyLoginSurface(string origin,string expectedVersion)
    {
        // Only used after an explicitly authorized network change, NOT in
        // read-only discovery. Local PHP may start a session. No credentials,
        // mutation endpoint, external redirect, Setup or internal API request.
        try
        {
            using var client=new HttpClient(new SocketsHttpHandler{UseProxy=false,AllowAutoRedirect=false}){Timeout=TimeSpan.FromSeconds(8),MaxResponseContentBufferSize=1024*1024};
            var baseUri=new Uri(origin,UriKind.Absolute);
            using var response=client.GetAsync(new Uri(baseUri,"login.php")).GetAwaiter().GetResult();
            if(response.StatusCode!=HttpStatusCode.OK||!response.Headers.TryGetValues("X-Sokna-Build",out var versions)||!versions.Contains(expectedVersion,StringComparer.Ordinal))return false;
            using var stream=response.Content.ReadAsStream();
            using var reader=new StreamReader(stream,Encoding.UTF8);
            var buffer=new char[512*1024+1];int n=reader.ReadBlock(buffer,0,buffer.Length);
            if(n>=buffer.Length)return false;
            string html=new(buffer,0,n);
            if(!html.Contains("data-login-form",StringComparison.Ordinal)||!html.Contains("data-login-root",StringComparison.Ordinal))return false;
            var urls=new List<Uri>();
            foreach(Match m in Regex.Matches(html,@"(?i)(?:src|href)\s*=\s*[""']([^""']+)[""']"))
            {
                if(!Uri.TryCreate(baseUri,WebUtility.HtmlDecode(m.Groups[1].Value),out var u)||u.Scheme!=baseUri.Scheme||u.Host!=baseUri.Host||u.Port!=baseUri.Port)continue;
                if((u.AbsolutePath.StartsWith("/assets/",StringComparison.OrdinalIgnoreCase)&&(u.AbsolutePath.EndsWith(".js",StringComparison.OrdinalIgnoreCase)||u.AbsolutePath.EndsWith(".css",StringComparison.OrdinalIgnoreCase)))||u.AbsolutePath=="/scds.php")
                    urls.Add(u);
            }
            var js=urls.FirstOrDefault(u=>u.AbsolutePath.EndsWith("/login.js",StringComparison.OrdinalIgnoreCase));
            var css=urls.FirstOrDefault(u=>u.AbsolutePath.EndsWith(".css",StringComparison.OrdinalIgnoreCase)||u.AbsolutePath=="/scds.php");
            if(js==null||css==null)return false;
            foreach(var u in new[]{js,css})
            {
                using var asset=client.GetAsync(u).GetAwaiter().GetResult();
                if(asset.StatusCode!=HttpStatusCode.OK)return false;
                string type=asset.Content.Headers.ContentType?.MediaType??"";
                if(u==js?!type.Contains("javascript",StringComparison.OrdinalIgnoreCase):!type.Contains("css",StringComparison.OrdinalIgnoreCase))return false;
                using var body=asset.Content.ReadAsStream();if(body.ReadByte()<0)return false;
            }
            return true;
        }catch{return false;}
    }
}
