using System.Reflection;
using System.Text.Json;
using System.Diagnostics;
if(Environment.GetEnvironmentVariable("RUNNER_ENVIRONMENT")!="github-hosted" || !OperatingSystem.IsWindows()) throw new Exception("DISPOSABLE_ONLY");
var shell=args[0];var root=args[1];var data=args[2];
using var doc=JsonDocument.Parse(File.ReadAllText(Path.Combine(shell,"windows-services-component-manifest-v2.json")));
var print=doc.RootElement.GetProperty("components").EnumerateArray().Single(x=>x.GetProperty("component_id").GetString()=="print-agent");
var pe=Path.Combine(root,print.GetProperty("installed_primary").GetString()!);
if(FileVersionInfo.GetVersionInfo(pe).FileVersion!="6.2.13.0") throw new Exception("PE_VERSION");
static (string action,string state,string version) Row(Type t, JsonElement c,string s,string i,string d,bool repair) {
 var m=t.GetMethod("BuildRow",BindingFlags.NonPublic|BindingFlags.Static)!;
 var r=m.Invoke(null,new object[]{c,s,i,d,false,repair})!;
 string P(string n)=>r.GetType().GetProperty(n)!.GetValue(r)!.ToString()!;
 return (P("Action"),P("UpdateState"),P("CurrentVersion"));
}
foreach(var repair in new[]{false,true}){
 var o=Row(typeof(Sokna.LegacyPlanner.ComponentUpdatePlanner),print,shell,root,data,repair);
 var n=Row(typeof(Sokna.SetupUi.ComponentUpdatePlanner),print,shell,root,data,repair);
 if(o.action!="Install" || o.version!="6.2.13" || n.action!="Blocked" || n.state!="retained_binary_requires_recovery") throw new Exception("NEWER_RETAINED_REGRESSION");
}
var empty=Path.Combine(Path.GetDirectoryName(root)!,"fresh-empty");
Directory.CreateDirectory(empty);
if(Row(typeof(Sokna.SetupUi.ComponentUpdatePlanner),print,shell,empty,data,false).action!="Install") throw new Exception("FRESH_INSTALL_REGRESSION");
Console.WriteLine("PASS original and patched Planner with actual PE and absent SCM; fresh action preserved");
