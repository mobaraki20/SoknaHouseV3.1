#!/usr/bin/env python3
"""Compile the exact existing discovery method in an isolated BCL-only fixture.
No maintenance binary build, Windows service, Apache process, or real-host I/O.
"""
from pathlib import Path
import subprocess
import tempfile

ROOT = Path(__file__).resolve().parents[2]
source = (ROOT / 'windows/maintenance/src/Sokna.Maintenance.Core/LocalSlotManager.cs').read_text(encoding='utf-8')
def between(start, end):
    if source.count(start) != 1 or source.count(end) != 1:
        raise ValueError('EXACT_SOURCE_METHOD_BOUNDARY')
    a,b = source.index(start),source.index(end)
    if a >= b:
        raise ValueError('EXACT_SOURCE_METHOD_ORDER')
    return source[a:b]
discovery = between('    private static string DiscoverHealthUrl(', '    private static string ParseSingleDocumentRoot(')
require_file = between('    private static void RequireFile(', '    private static bool HashEquals(')
with tempfile.TemporaryDirectory() as td:
    p=Path(td)
    (p/'HealthDiscovery.csproj').write_text('<Project Sdk="Microsoft.NET.Sdk"><PropertyGroup><OutputType>Exe</OutputType><TargetFramework>net8.0</TargetFramework><ImplicitUsings>enable</ImplicitUsings><Nullable>enable</Nullable><TreatWarningsAsErrors>true</TreatWarningsAsErrors><NuGetAudit>false</NuGetAudit></PropertyGroup></Project>')
    (p/'NuGet.Config').write_text('<configuration><packageSources><clear /></packageSources></configuration>')
    harness = r'''
using System.Text.RegularExpressions;
static class Program {
''' + discovery + require_file + r'''
    static int Main() {
        string root=Path.Combine(Path.GetTempPath(), "sokna-health-fixture-"+Guid.NewGuid().ToString("N"));
        Directory.CreateDirectory(root);
        int passed=0;
        try {
            var cfg=Path.Combine(root,"httpd.conf");
            var child=Path.Combine(root,"owned.conf");
            const string begin="# BEGIN SOKNA LOCAL MANAGED INCLUDE v1\n";
            const string end="# END SOKNA LOCAL MANAGED INCLUDE v1\n";
            const string header="# SOKNA-MANAGED-APACHE-VHOST v1\n";
            string block=begin+"Include \"owned.conf\"\n"+end;
            void Check(string name,string text,int? port,string? owned=null,Type? error=null) {
                File.WriteAllText(cfg,text);
                if (owned is not null) File.WriteAllText(child,owned);
                else if (File.Exists(child)) File.Delete(child);
                try {
                    string actual=DiscoverHealthUrl(cfg,root);
                    if (port is null || actual!=$"http://127.0.0.1:{port}/login.php")
                        throw new Exception("Unexpected result "+name+": "+actual);
                } catch (Exception ex) when (port is null && ex.GetType()==(error??typeof(InvalidDataException))) {}
                Console.WriteLine("PASS "+name); passed++;
            }
            Check("legacy-bare","Listen 18081\n",18081);
            Check("lan-off","Listen 127.0.0.1:18081\n",18081);
            Check("localhost","Listen localhost:18082\n",18082);
            Check("lan-on-flat","Listen 0.0.0.0:18081\n",18081);
            Check("lan-on-crlf","Listen 0.0.0.0:18083\r\n",18083);
            Check("owned-lan-listener",block,18081,header+"Listen 0.0.0.0:18081\n");
            Check("owned-lan-vhost","Listen 0.0.0.0:18081\n"+block,18081,header+"<VirtualHost *:18081>\n</VirtualHost>\n");
            Check("owned-loopback-vhost","Listen 127.0.0.1:18081\n"+block,18081,header+"<VirtualHost 127.0.0.1:18081>\n</VirtualHost>\n");
            Check("ambiguous","Listen 127.0.0.1:18081\nListen 0.0.0.0:18082\n",null);
            Check("external-address","Listen 192.0.2.1:18081\n",null);
            Check("invalid-port","Listen 0.0.0.0:65536\n",null);
            Check("comment-only","# Listen 0.0.0.0:18081\n",null);
            Check("unowned-include",block,null,"Listen 0.0.0.0:18081\n");
            Check("missing-include",block,null,null,typeof(FileNotFoundException));
            Check("ambiguous-managed-block",block+block,null,header+"Listen 0.0.0.0:18081\n");
            Console.WriteLine($"PASS {passed} exact C# health discovery cases; source-only, not native");
        } finally { Directory.Delete(root,true); }
        return 0;
    }
}
'''
    (p/'Program.cs').write_text(harness,encoding='utf-8')
    subprocess.run(['dotnet','run','--project',str(p/'HealthDiscovery.csproj'),'--configuration','Release'],check=True,cwd=p)
