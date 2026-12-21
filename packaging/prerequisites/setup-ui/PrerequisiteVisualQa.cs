using System.Drawing.Imaging;
using System.Runtime.InteropServices;
using System.Text.Json;

namespace Sokna.Prerequisites.Setup;

internal sealed partial class MainForm
{
    // Synthetic presentation fixture only. No actual host paths, secrets,
    // service mutation or claims about native connectivity.
    internal static JsonElement VisualRuntime(bool field,bool shielded=false,bool firewallOff=false)
    {
        return JsonSerializer.SerializeToElement(new{
            status="observed",
            services=new[]{new{name="SoknaApache",state="Running",pid=100},new{name="SoknaMariaDB",state="Running",pid=101}},
            listeners=new[]{
                new{address="127.0.0.1",port=field?18080:18081,pid=100,parent_pid=0,apache_executable_match=true,mariadb_executable_match=false},
                new{address=field?"0.0.0.0":"127.0.0.1",port=3306,pid=101,parent_pid=0,apache_executable_match=false,mariadb_executable_match=true}},
            firewall_status="observed",
            profiles=new[]{"Private","Public","Domain"}.Select(n=>new{name=n,enabled=firewallOff||field&&n!="Public"?"False":"True",default_inbound="Block",local_rules=shielded&&n!="Private"?"False":"True",inbound_rules=shielded&&n!="Private"?"False":"True"}).ToArray(),
            connection_profiles=new[]{new{interface_index=15,category="Private"}},
            owned_lan_rules=Array.Empty<object>(),effective_connectivity_verified=false});
    }
    internal static AdapterObservation[] VisualAdapters(int? port)=>new[]{new AdapterObservation(15,"Wireless80211","10.23.40.8",24,"10.23.40.0/24","Private",port!=null?$"http://10.23.40.8:{port}/":null,true)};
    internal static InstallObservation VisualFixture(string state)
    {
        const string root=@"D:\SOKNA";
        if(state=="linked"){
            var v=VisualFixture("existing");
            return v with {StandardLayout=false,CanRepair=false,CanEnableLan=true,ApacheLanReason="ready",ResolvedWebRoot=@"E:\SoknaWeb",LayoutIssues=new[]{"reparse_web"},LanWarnings=new[]{"مقصد محلی Web معتبر است؛ هویت و صفحه ورود پیش از تغییر بررسی می‌شوند."},PathLinks=new[]{new PathLinkObservation(@"D:\SOKNA\Web","web","local_target_reported",@"E:\SoknaWeb")}};
        }
        if(state=="field"){
            var v=VisualFixture("existing");
            return v with {ActualPort=18080,SavedPort=18080,State="settings_review",StandardLayout=false,CanRepair=false,CanEnableLan=false,Reason="تطبیق یکی از تنظیمات نصب احراز نشده است؛ نصب جدید یا تعمیر مجاز نیست.",LayoutIssues=new[]{"reparse_web"},PathLinks=new[]{new PathLinkObservation(@"D:\SOKNA\Web","web","local_target_reported",@"E:\SoknaWeb")},MariaRepairReason="ready",OriginStatus="unknown",OriginMatches=false,Web=v.Web with {State="unknown",BindingValid=false,BindingCurrent=false,LockValid=false,WebVersion="3.0.0-g6.2-workspace.231gw-a23-59-followup-qa-20261202",Error="identity_unreadable_or_unsupported",IdentityStage="config_parse",IdentityDetail="config_literal_unrecognized"}};
        }
        bool fresh=state=="new",conflict=state=="path_conflict",recover=state=="recoverable";
        string real=conflict?@"E:\SOKNA":root;
        var a=new RegisteredService("SoknaApache",fresh||recover?"not_registered":"registered",fresh||recover?null:real+@"\Infrastructure\Apache\bin\httpd.exe",fresh||recover?null:real+@"\Infrastructure\Apache\conf\httpd.conf",fresh||recover?null:real,null);
        var m=new RegisteredService("SoknaMariaDB",fresh||recover?"not_registered":"registered",fresh||recover?null:real+@"\Infrastructure\MariaDB\bin\mysqld.exe",fresh||recover?null:real+@"\Data\MariaDB\my.ini",fresh||recover?null:real,null);
        var webState=fresh?"new":state=="partial"?"partial":"installed";
        var markers=new InstallMarkers(webState,!fresh,!fresh&&webState=="installed",!fresh,!fresh&&webState=="installed",webState=="installed",webState=="installed",false,fresh?null:real+@"\Data","3.0.0-qa-fixture",webState=="partial"?"identity_not_verified":null){LocalOrigin="http://127.0.0.1:18081/",DbEndpointStatus="loopback"};
        return new(root,fresh?null:real,a,m,fresh?null:real+@"\Web\public",fresh?null:18081,false,fresh?null:real+@"\Data\MariaDB",fresh?"missing":"present",markers,state,
            conflict?"مسیر انتخابی با سرویس ثبت‌شده تطبیق ندارد؛ مسیر شناسایی‌شده را انتخاب کنید.":recover?"داده موجود است؛ سرویس‌های ویندوز باید بازیابی شوند.":fresh?"زیرساخت موجود در مسیر انتخابی شناسایی نشد.":"زیرساخت موجود شناسایی شد؛ نصب جدید مجاز نیست.",
            !conflict,fresh,!fresh&&!conflict&&!recover,recover,!fresh&&!conflict&&!recover&&webState=="installed",null,false,fresh?"missing":"matches"){SavedPort=fresh?null:18081,OriginMatches=!fresh,ApacheLanReason=!fresh&&!conflict&&!recover?"ready":"not_verified",ResolvedWebRoot=!fresh&&!conflict?real+@"\Web":null};
    }
    internal void VisualState(string state,int tab=0,bool busy=false)
    {
        var x=VisualFixture(state);if(state=="new")_apachePort.Value=18080;_refreshing=true;try{ApplyObservation(x,true);}finally{_refreshing=false;}
        if(state!="new")
        {
            foreach(var d in new[]{"php","apache","mariadb"}){_currentVersions[d].Text=CompactVersion(Artifact(d).Version);_componentHealth[d].Text=state=="recoverable"?"ثبت نشده":d=="php"?"فایل موجود":"در حال اجرا";_componentHealth[d].ForeColor=state=="recoverable"?SetupPalette.Warning:SetupPalette.Good;}
        }
        if(state=="field"||state=="existing"){
            var runtime=VisualRuntime(state=="field");_runtime=runtime;
            if(state=="field"){_componentHealth["mariadb"].Text="نیازمند بررسی";_componentHealth["mariadb"].ForeColor=SetupPalette.Warning;_lanStatus.Text="شبکه: پیش‌شرط امنیتی نیازمند بررسی";_lanStatus.ForeColor=SetupPalette.Warning;}
            RenderDiagnosticSummary(x,runtime,VisualAdapters(x.ActualPort));
            _status.Text=JsonSerializer.Serialize(new{observation=x,runtime,security=PrerequisiteDiagnostics.Security(runtime),network=VisualAdapters(x.ActualPort)},new JsonSerializerOptions{WriteIndented=true});
        }
        ShowTechnical(false);_tabs.SelectedIndex=tab;
        if(busy){_progress.Value=62;_progressText.Text="در حال دریافت فایل‌های تأییدشده — ۶۲٪";_run.Enabled=false;_cancel.Enabled=true;UpdateArtifactProgress("apache",62,"در حال دریافت — ۸٫۵ از ۱۳٫۸ MB");}
        else{_progress.Value=0;_progressText.Text="آماده";_cancel.Enabled=false;}
    }
    internal void VisualDownloadState(string kind)
    {
        VisualState("existing",1);
        _artifactBytes.Clear();_verifiedArtifactFiles.Clear();
        foreach(var dep in DownloadDependencies)UpdateArtifactProgress(dep,1,"دریافت نشده");
        if(kind!="idle"){
            MarkArtifactReady("apache","فایل محلی");MarkArtifactReady("mariadb","دریافت آنلاین");MarkArtifactReady("vc_runtime","حافظه محلی");
            var a=Artifact("php");
            if(kind=="complete")MarkArtifactReady("php","دریافت آنلاین");
            else if(kind=="validating"){_artifactBytes["php"]=a.Size;UpdateArtifactProgress("php",96,"در حال اعتبارسنجی SHA-256");}
            else if(kind=="paused"){_artifactBytes["php"]=a.Size/3;UpdateArtifactProgress("php",33,"دانلود متوقف شد؛ فایل ناقص حفظ شده است");}
            else if(kind=="error"){_artifactBytes["php"]=a.Size/5;UpdateArtifactProgress("php",20,"منبع در دسترس نیست؛ فایل محلی را انتخاب کنید");}
            else UpdateDownloadUi(a,a.Size/3,1200000,a.Size);
        }
        _downloadOnly=kind=="active"||kind=="validating";
        SetBusy(_downloadOnly,_downloadOnly?"در حال دریافت":"آماده");
        _cancel.Enabled=_downloadOnly;_run.Enabled=!_downloadOnly;
        RefreshArtifactSummary();
        _downloadOnly=false;
    }
    internal Form VisualDetailedPlan(string kind)
    {
        var mode=kind=="install"?OperationMode.Install:kind=="recovery"?OperationMode.Recover:OperationMode.Repair;
        var x=VisualFixture(kind=="install"?"new":kind=="recovery"?"recoverable":"existing");
        bool upgrade=kind=="upgrade";
        string[] old={"8.2.34","2.4.68","11.4.12"};
        string[] deps={"php","apache","mariadb"};
        var rows=deps.Select((dep,i)=>new ComponentPlan(dep.ToUpperInvariant(),kind=="install"?"—":old[i],PrerequisiteUpgradeVersionPolicy.CoreVersion(Artifact(dep).Version),kind=="install"?"نصب":upgrade?"ارتقا":"حفظ و بررسی")).ToList();
        rows.Add(new ComponentPlan("VC++ x64","14.51.36247.0",Artifact("vc_runtime").Version,"حفظ نسخه سازگار"));
        return BuildPlanDialog(mode,x,new OperationPreview(upgrade?"ارتقای زیرساخت موجود":kind=="install"?"نصب زیرساخت جدید":kind=="recovery"?"بازیابی زیرساخت":"تعمیر زیرساخت موجود",upgrade,"fixture",VcRuntimePolicy.Action.Preserve,rows.ToArray()));
    }
    internal Form VisualPlan(bool recovery)=>BuildPlanDialog(recovery?OperationMode.Recover:OperationMode.Repair,VisualFixture(recovery?"recoverable":"existing"));
    internal Form VisualLan(bool blocked)=>BuildLanDialog(VisualFixture(blocked?"field":"existing"),true);
    internal Form VisualLinkedLan()=>BuildLanDialog(VisualFixture("linked"),true);
    internal Form VisualFirewallOffLan()=>BuildLanDialog(VisualFixture("existing"),true,true);
    internal void VisualTechnical()=>ShowTechnical(true);
    internal Form VisualMariaRepair()=>BuildMariaRepairDialog(VisualFixture("field"));
    internal Form BuildVisualFailure()=>BuildNotice("عملیات زیرساخت کامل نشد","ارتقا پیش از ایجاد نسخه پشتیبان متوقف شد. فایل‌ها و داده‌های قبلی جایگزین نشده‌اند.\r\nپس از بررسی گزارش، دوباره تلاش کنید.",true,"PREREQUISITE_UPGRADE_FAILED_BEFORE_SNAPSHOT_SERVICES_RECOVERED\r\nD:\\QA\\Infrastructure\\Logs\\prerequisites.log");
    internal Form VisualResult(string kind)=>kind switch
    {
        "success"=>BuildNotice("زیرساخت آماده شد","تعمیر زیرساخت با حفظ داده و پورت انجام شد.\nLocal Web موجود حفظ شد. از آدرس محلی وارد سامانه شوید.",false),
        "support"=>BuildNotice("بسته پشتیبانی ساخته شد",@"C:\ProgramData\SOKNA\Prerequisites\Support\SOKNA-Prerequisites-Support-QA.zip"+"\nفقط اطلاعات تشخیصی مجاز؛ بدون رمز یا فایل پیکربندی.",false),
        _=>BuildNotice("مسیر نصب ناسازگار","سرویس ثبت‌شده به مسیر دیگری اشاره می‌کند. مسیر شناسایی‌شده را انتخاب کنید؛ نصب جدید انجام ندهید.",true)
    };
}

internal static class PrerequisiteVisualQa
{
    [DllImport("user32.dll")]private static extern bool ShowWindow(IntPtr hwnd,int cmd);
    [DllImport("user32.dll")]private static extern bool UpdateWindow(IntPtr hwnd);
    private static IEnumerable<Control> Desc(Control root){foreach(Control c in root.Controls){yield return c;foreach(var n in Desc(c))yield return n;}}
    private static void NativePaintReady(Form form)
    {
        form.Show();_ = form.Handle;ShowWindow(form.Handle,4);UpdateWindow(form.Handle);
        foreach(var c in Desc(form).Reverse().ToArray())c.PerformLayout();
        form.PerformLayout();form.Invalidate(true);form.Update();Application.DoEvents();Thread.Sleep(60);
    }
    private static IEnumerable<string> Audit(Control root)
    {
        foreach(var c in Desc(root).Where(c=>c.Visible))
        {
            if(c.Parent!=null&&c.Parent is not TabControl&&c.Parent is not ScrollableControl{AutoScroll:true}&&
              (c.Left< -2||c.Top< -2||c.Right>c.Parent.ClientSize.Width+2||c.Bottom>c.Parent.ClientSize.Height+2))
                yield return $"overflow:{c.GetType().Name}:{c.Text}:{c.Bounds}:parent={c.Parent.ClientSize}";
            if(c is Button or CheckBox or RadioButton or TextBox or Label && (c.ClientSize.Width<=2||c.ClientSize.Height<=2))
                yield return $"collapsed:{c.GetType().Name}:{c.Text}";
            if(c is Button b&&(b.ClientSize.Width+4<b.PreferredSize.Width||b.ClientSize.Height+4<b.PreferredSize.Height))
                yield return $"button-clipped:{b.Text}:{b.ClientSize}:{b.PreferredSize}";
            if(c is Label l&&!l.AutoSize&&!l.AutoEllipsis&&l.PreferredSize.Height>l.ClientSize.Height+4)
                yield return $"label-clipped:{l.Text}";
        }
        foreach(var parent in Desc(root).Prepend(root))
        {
            var children=parent.Controls.Cast<Control>().Where(c=>c.Visible&&(c is Button or Label or TextBox or CheckBox or RadioButton or NumericUpDown or ComboBox)).ToArray();
            for(int i=0;i<children.Length;i++)for(int j=i+1;j<children.Length;j++){
                var intersection=Rectangle.Intersect(children[i].Bounds,children[j].Bounds);
                if(intersection.Width>3&&intersection.Height>3)yield return $"overlap:{children[i].Text}:{children[j].Text}";
            }
        }
    }
    private static object Capture(Form form,string output,string label)
    {
        form.StartPosition=FormStartPosition.Manual;form.Location=new Point(8,8);
        NativePaintReady(form);
        var errors=Audit(form).ToArray();
        using var img=new Bitmap(Math.Max(1,form.Width),Math.Max(1,form.Height),PixelFormat.Format32bppArgb);
        form.DrawToBitmap(img,new Rectangle(Point.Empty,form.Size));
        var file=label+".png";img.Save(Path.Combine(output,file),ImageFormat.Png);
        ShowWindow(form.Handle,0);
        return new{label,file,width=form.ClientSize.Width,height=form.ClientSize.Height,dpi=form.DeviceDpi,image_width=img.Width,image_height=img.Height,errors};
    }
    internal static int Run(string output)
    {
        if(Environment.GetEnvironmentVariable("GITHUB_ACTIONS")!="true")return 71;
        Directory.CreateDirectory(output);var rows=new List<object>();
        try
        {
            var fieldSecurity=PrerequisiteDiagnostics.Security(MainForm.VisualRuntime(true));
            var off=PrerequisiteDiagnostics.Security(MainForm.VisualRuntime(false,false,true));
            if(!off.CanConsiderLan||off.FirewallQualified||!off.FirewallAdmitted||off.DisabledProfiles.Length!=3||off.FirewallState!="disabled")return 85;
            if(PrerequisiteDiagnostics.Security(MainForm.VisualRuntime(true,false,true)).CanConsiderLan)return 86;
            if(!PrerequisiteDiagnostics.Security(MainForm.VisualRuntime(false,true)).CanConsiderLan)return 79;
            if(fieldSecurity.CanConsiderLan||fieldSecurity.MariaScope!="non_loopback"||fieldSecurity.FirewallState!="disabled"||fieldSecurity.DisabledProfiles.Length!=2||!PrerequisiteDiagnostics.Security(MainForm.VisualRuntime(false)).CanConsiderLan)return 74;
            foreach(var size in new[]{new Size(960,600),new Size(1100,660),new Size(1280,720)})
            {
                using var f=new MainForm(true){ClientSize=size};f.VisualState("existing");
                rows.Add(Capture(f,output,$"existing-{size.Width}x{size.Height}"));
                if(size.Width!=1100){f.VisualDownloadState("active");rows.Add(Capture(f,output,$"download-active-{size.Width}x{size.Height}"));}
                if(size.Width==1100)
                {
                    foreach(var state in new[]{"new","path_conflict","recoverable","partial","linked"}){f.VisualState(state);rows.Add(Capture(f,output,"overview-"+state));}
                    foreach(var state in new[]{"idle","active","paused","validating","error","complete"}){f.VisualDownloadState(state);rows.Add(Capture(f,output,"download-"+state));}
                    foreach(var kind in new[]{"install","upgrade","recovery"}){using var p=f.VisualDetailedPlan(kind);rows.Add(Capture(p,output,"plan-"+kind));}
                    foreach(var kind in new[]{"success","support","error"}){using var p=f.VisualResult(kind);rows.Add(Capture(p,output,"notice-"+kind));}
                    using(var p=f.BuildVisualFailure())rows.Add(Capture(p,output,"notice-upgrade-failure"));
                    f.VisualState("field");rows.Add(Capture(f,output,"field-overview"));
                    f.VisualState("field",2);rows.Add(Capture(f,output,"field-diagnostics-summary"));
                    f.VisualTechnical();rows.Add(Capture(f,output,"field-technical-ltr"));
                    using(var p=f.VisualPlan(false))rows.Add(Capture(p,output,"repair-plan"));
                    using(var p=f.VisualLan(false)){
                        NativePaintReady(p);
                        if(Desc(p).OfType<Button>().Single(b=>b.Text=="اصلاح MariaDB").Visible)return 100;
                        if(Desc(p).OfType<Button>().Single(b=>b.Text=="تنظیمات فایروال").Enabled)return 83;
                        if(!Desc(p).OfType<TextBox>().Any(b=>b.Text=="http://10.23.40.8:18081/"&&b.ReadOnly))return 84;
                        rows.Add(Capture(p,output,"lan-ready"));
                    }
                    using(var p=f.VisualFirewallOffLan()){
                        var checkbox=Desc(p).OfType<CheckBox>().Single();
                        var apply=Desc(p).OfType<Button>().Single(b=>b.Text=="اعمال تنظیم شبکه");
                        if(!checkbox.Enabled||apply.Enabled)return 87;
                        checkbox.Checked=true;if(!apply.Enabled)return 88;
                        if(!Desc(p).OfType<RichTextBox>().Any(r=>r.Text.Contains("حفاظت معادل فایروال وجود ندارد")))return 89;
                        rows.Add(Capture(p,output,"lan-all-firewall-off-ready"));
                        var update=(Action<JsonElement?,AdapterObservation[]>)p.Tag!;
                        var adapter=MainForm.VisualAdapters(18081);
                        var combo=Desc(p).OfType<ComboBox>().Single();
                        int events=0;
                        apply.EnabledChanged+=(_,_)=>events++;
                        combo.SelectedIndexChanged+=(_,_)=>events++;
                        for(int i=0;i<4;i++)update(MainForm.VisualRuntime(false,false,true),adapter);
                        if(events!=0||!checkbox.Checked||!apply.Enabled||combo.SelectedIndex!=0)return 90;
                        update(MainForm.VisualRuntime(true,false,true),adapter);
                        if(apply.Enabled||!checkbox.Checked||combo.SelectedIndex!=0)return 91;
                        update(MainForm.VisualRuntime(false,false,true),adapter);
                        if(!apply.Enabled||!checkbox.Checked||combo.SelectedIndex!=0)return 92;
                        var publicAdapter=adapter.Select(a=>a with { Category="Public" }).ToArray();
                        update(MainForm.VisualRuntime(false,false,true),publicAdapter);
                        if(!apply.Enabled||!checkbox.Checked||!Desc(p).OfType<RichTextBox>().Any(r=>r.Text.Contains("پروفایل Public")))return 94;
                        rows.Add(Capture(p,output,"lan-public-firewall-off-ready"));
                        update(MainForm.VisualRuntime(false,true,false),publicAdapter);
                        if(apply.Enabled)return 95;
                        update(null,Array.Empty<AdapterObservation>());
                        if(apply.Enabled)return 93;
                    }
                    using(var p=f.VisualLan(true)){
                        var combo=Desc(p).OfType<ComboBox>().Single();
                        var apply=Desc(p).OfType<Button>().Single(b=>b.Text=="اعمال تنظیم شبکه");
                        if(combo.Items.Count!=1||apply.Enabled||combo.Items[0] is not AdapterObservation {SuggestedUrl:not null})return 75;
                        var db=Desc(p).OfType<Button>().Single(b=>b.Text=="اصلاح MariaDB");
                        NativePaintReady(p);
                        if(!db.Enabled||!db.Visible)return 76;
                        var firewall=Desc(p).OfType<Button>().Single(b=>b.Text=="تنظیمات فایروال");
                        var peer=Desc(p).OfType<TextBox>().Single(b=>b.Text=="http://10.23.40.8:18080/");
                        if(!firewall.Enabled||!peer.ReadOnly||peer.RightToLeft!=RightToLeft.No)return 82;
                        rows.Add(Capture(p,output,"field-lan-blocked"));
                    }
                    using(var linked=f.VisualLinkedLan()){
                        var checkbox=Desc(linked).OfType<CheckBox>().Single();
                        var apply=Desc(linked).OfType<Button>().Single(b=>b.Text=="اعمال تنظیم شبکه");
                        if(!checkbox.Enabled||apply.Enabled)return 80;
                        checkbox.Checked=true;if(!apply.Enabled)return 81;
                        rows.Add(Capture(linked,output,"linked-web-lan-ready"));
                    }
                    using(var db=f.VisualMariaRepair()){
                        var proceed=Desc(db).OfType<Button>().Single(b=>b.Text=="اصلاح MariaDB");
                        var confirm=Desc(db).OfType<CheckBox>().Single();
                        if(proceed.Enabled)return 77;confirm.Checked=true;if(!proceed.Enabled)return 78;confirm.Checked=false;
                        rows.Add(Capture(db,output,"mariadb-only-confirmation"));
                    }
                }
            }
            var json=JsonSerializer.SerializeToElement(rows);
            bool pass=json.EnumerateArray().All(r=>r.GetProperty("errors").GetArrayLength()==0);
            File.WriteAllText(Path.Combine(output,"visual-receipt.json"),JsonSerializer.Serialize(new{status=pass?"PASS_NATIVE_LAYOUT_FIXTURES":"FAIL_LAYOUT",scope="REAL_COMPILED_WINFORMS_SYNTHETIC_STATE_ONLY",version=Application.ProductVersion,production_authorized=false,lan_native_tested=false,cases=rows},new JsonSerializerOptions{WriteIndented=true}));
            return pass?0:72;
        }catch(Exception ex){File.WriteAllText(Path.Combine(output,"visual-error.txt"),ex.ToString());return 73;}
    }
}
