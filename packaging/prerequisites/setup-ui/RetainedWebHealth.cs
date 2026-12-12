using System.Diagnostics;
using System.Net;
using System.Text;
using System.Text.Json;
using System.Text.RegularExpressions;

namespace Sokna.Prerequisites.Setup;

// Scope: only the already registered Apache's start transition. This is
// NOT a database upgrade journal and never authorizes binary replacement.
internal sealed class RetainedRepairJournal
{
    private sealed record Entry(string Format,string Id,string Identity,string Phase);
    private const string Format="sokna-prerequisites-retained-start-v1";
    private readonly string path;
    private readonly Entry entry;
    private RetainedRepairJournal(string path,Entry entry){this.path=path;this.entry=entry;}
    private static string PathFor(string infra)=>Path.Combine(infra,"retained-repair-journal.json");
    private static Entry? Read(string path)
    {
        if(PrerequisiteInspection.IsReparsePath(path))throw new InvalidDataException("RETAINED_REPAIR_JOURNAL_REPARSE");
        if(!File.Exists(path))return null;
        if(new FileInfo(path).Length is <=0 or >8192)throw new InvalidDataException("RETAINED_REPAIR_JOURNAL_SIZE");
        var e=JsonSerializer.Deserialize<Entry>(File.ReadAllBytes(path));
        if(e==null||e.Format!=Format||!Regex.IsMatch(e.Id??"",@"\A[0-9a-f]{32}\z")||
           !Regex.IsMatch(e.Identity??"",@"\A[0-9A-F]{64}\z")||e.Phase is not ("pending" or "committed" or "rolled_back"))
            throw new InvalidDataException("RETAINED_REPAIR_JOURNAL_INVALID");
        return e;
    }
    internal static void RequireNoPending(string infra)
    {
        if(Read(PathFor(infra))?.Phase=="pending")throw new InvalidOperationException("RETAINED_REPAIR_RECOVERY_REQUIRED");
    }
    internal static RetainedRepairJournal? Open(string infra,string identity)
    {
        var path=PathFor(infra);var e=Read(path);
        if(e?.Phase!="pending")return null;
        if(e.Identity!=identity)throw new InvalidOperationException("RETAINED_REPAIR_PENDING_IDENTITY_CHANGED");
        return new(path,e);
    }
    internal static RetainedRepairJournal Begin(string infra,string identity)
    {
        var path=PathFor(infra);
        if(Read(path)?.Phase=="pending")throw new InvalidOperationException("RETAINED_REPAIR_PENDING_EXISTS");
        var e=new Entry(Format,Guid.NewGuid().ToString("N"),identity,"pending");
        LanAccess.WriteAtomic(path,JsonSerializer.SerializeToUtf8Bytes(e));
        if(Read(path)!=e)throw new InvalidOperationException("RETAINED_REPAIR_INTENT_READBACK");
        return new(path,e);
    }
    internal void Finish(string phase)
    {
        if(phase is not ("committed" or "rolled_back")||Read(path)!=entry)throw new InvalidOperationException("RETAINED_REPAIR_JOURNAL_CHANGED");
        var e=entry with{Phase=phase};
        LanAccess.WriteAtomic(path,JsonSerializer.SerializeToUtf8Bytes(e));
        if(Read(path)!=e)throw new InvalidOperationException("RETAINED_REPAIR_TERMINAL_READBACK");
    }
}
internal static class RetainedWebHealth
{
    internal static async Task VerifyAsync(ApacheScm scm,string service,string exe,int port,bool wildcard,string version,CancellationToken ct)
    {
        await VerifyListenerAsync(scm,service,exe,port,wildcard,ct);
        using var client=new HttpClient(new SocketsHttpHandler{UseProxy=false,AllowAutoRedirect=false}){Timeout=TimeSpan.FromSeconds(10)};
        using var request=new HttpRequestMessage(HttpMethod.Get,$"http://127.0.0.1:{port}/login.php");
        request.Headers.CacheControl=new System.Net.Http.Headers.CacheControlHeaderValue{NoCache=true,NoStore=true};
        using var response=await client.SendAsync(request,HttpCompletionOption.ResponseHeadersRead,ct);
        if(response.StatusCode!=HttpStatusCode.OK ||
           response.Content.Headers.ContentType?.MediaType!="text/html" ||
           !response.Headers.TryGetValues("X-Sokna-Build",out var builds)||!builds.SequenceEqual(new[]{version}) ||
           !response.Headers.TryGetValues("X-Sokna-Runtime",out var runtime)||!runtime.SequenceEqual(new[]{"php-ready"}))
            throw new InvalidOperationException("RETAINED_WEB_HTTP_IDENTITY_MISMATCH");
        using var stream=await response.Content.ReadAsStreamAsync(ct);
        using var data=new MemoryStream();var buffer=new byte[8192];
        using var timeout=CancellationTokenSource.CreateLinkedTokenSource(ct);timeout.CancelAfter(TimeSpan.FromSeconds(10));
        while(true){int n=await stream.ReadAsync(buffer.AsMemory(),timeout.Token);if(n==0)break;if(data.Length+n>2*1024*1024)throw new InvalidOperationException("RETAINED_WEB_HTTP_BODY_LIMIT");data.Write(buffer,0,n);}
        var html=Encoding.UTF8.GetString(data.ToArray());
        if(!html.Contains("data-login-root",StringComparison.Ordinal)||!html.Contains("data-login-form",StringComparison.Ordinal))
            throw new InvalidOperationException("RETAINED_WEB_LOGIN_NOT_READY");
        await VerifyListenerAsync(scm,service,exe,port,wildcard,ct);
    }
    private static async Task VerifyListenerAsync(ApacheScm scm,string service,string exe,int port,bool wildcard,CancellationToken ct)
    {
        var before=scm.Read("VERIFY_HTTP_OWNER");
        if(before.State!=ApacheScm.Running||before.Pid==0)throw new InvalidOperationException("RETAINED_WEB_SCM_NOT_RUNNING");
        const string query="""
$ErrorActionPreference='Stop'
$s=Get-CimInstance Win32_Service -Filter ("Name='"+$env:SOKNA_CHECK_SERVICE+"'")
if(!$s -or $s.State-ne'Running' -or [string]$s.ProcessId-ne$env:SOKNA_CHECK_PID){exit 2}
$root=Get-CimInstance Win32_Process -Filter ('ProcessId='+$s.ProcessId)
if(!$root -or $root.ExecutablePath-ine$env:SOKNA_CHECK_EXE){exit 3}
$t=@(Get-NetTCPConnection -State Listen | Where-Object LocalPort -eq ([int]$env:SOKNA_CHECK_PORT))
if(!$t.Count){exit 4}
$wanted=if($env:SOKNA_CHECK_WILDCARD-eq'1'){'0.0.0.0'}else{'127.0.0.1'}
if(@($t|Where-Object LocalAddress -eq $wanted).Count-eq0){exit 5}
foreach($listener in $t){
 if($listener.LocalAddress-ne$wanted -and !($wanted-eq'127.0.0.1' -and $listener.LocalAddress-eq'::1')){exit 6}
 $id=[uint32]$listener.OwningProcess
 $owned=$false
 for($n=0;$n-lt5;$n++){
  $p=Get-CimInstance Win32_Process -Filter ('ProcessId='+$id)
  if(!$p -or $p.ExecutablePath-ine$env:SOKNA_CHECK_EXE -or $p.CreationDate-lt$root.CreationDate){exit 7}
  if($id-eq$s.ProcessId){$owned=$true;break}
  $id=$p.ParentProcessId
 }
 if(!$owned){exit 8}
}
Write-Output 'SOKNA_OWNED_APACHE_HTTP'
""";
        var start=new ProcessStartInfo(Path.Combine(Environment.SystemDirectory,@"WindowsPowerShell\v1.0\powershell.exe")){UseShellExecute=false,CreateNoWindow=true,RedirectStandardOutput=true,RedirectStandardError=true};
        foreach(var arg in new[]{"-NoProfile","-NonInteractive","-Command",query})start.ArgumentList.Add(arg);
        start.Environment["SOKNA_CHECK_SERVICE"]=service;start.Environment["SOKNA_CHECK_PID"]=before.Pid.ToString(System.Globalization.CultureInfo.InvariantCulture);
        start.Environment["SOKNA_CHECK_EXE"]=exe;start.Environment["SOKNA_CHECK_PORT"]=port.ToString(System.Globalization.CultureInfo.InvariantCulture);
        start.Environment["SOKNA_CHECK_WILDCARD"]=wildcard?"1":"0";
        using var proc=Process.Start(start)??throw new InvalidOperationException("RETAINED_WEB_OWNER_CHECK_START");
        var stdout=proc.StandardOutput.ReadToEndAsync();var stderr=proc.StandardError.ReadToEndAsync();
        using var timeout=CancellationTokenSource.CreateLinkedTokenSource(ct);timeout.CancelAfter(TimeSpan.FromSeconds(20));
        try{await proc.WaitForExitAsync(timeout.Token);}catch{if(!proc.HasExited)proc.Kill(true);throw;}
        var output=await stdout;await stderr;
        var after=scm.Read("VERIFY_HTTP_OWNER_END");
        if(proc.ExitCode!=0||output.Trim()!="SOKNA_OWNED_APACHE_HTTP"||after.State!=ApacheScm.Running||after.Pid!=before.Pid)
            throw new InvalidOperationException("RETAINED_WEB_LISTENER_OWNER_UNVERIFIED");
    }
}
