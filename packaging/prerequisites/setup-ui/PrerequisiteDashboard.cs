using System.Diagnostics;
using System.Text.Json;
namespace Sokna.Prerequisites.Setup;

internal static class SetupPalette
{
    internal static readonly Color Canvas = Color.FromArgb(247, 246, 243);
    internal static readonly Color Surface = Color.White;
    internal static readonly Color Brand = Color.FromArgb(20, 91, 84);
    internal static readonly Color BrandDark = Color.FromArgb(12, 67, 62);
    internal static readonly Color BrandSoft = Color.FromArgb(234, 245, 242);
    internal static readonly Color Text = Color.FromArgb(33, 42, 41);
    internal static readonly Color Muted = Color.FromArgb(99, 108, 106);
    internal static readonly Color Border = Color.FromArgb(216, 222, 220);
    internal static readonly Color Good = Color.FromArgb(35, 116, 77);
    internal static readonly Color Warning = Color.FromArgb(158, 96, 10);
    internal static readonly Color Danger = Color.FromArgb(164, 53, 53);
    internal static readonly Color DangerSoft = Color.FromArgb(255, 245, 245);

    internal static Font Font(float size, FontStyle style = FontStyle.Regular)
    {
        var preferred = FontFamily.Families.FirstOrDefault(x => x.Name.Equals("Vazirmatn", StringComparison.OrdinalIgnoreCase))
            ?? FontFamily.Families.FirstOrDefault(x => x.Name.Equals("Vazir", StringComparison.OrdinalIgnoreCase));
        return new Font(preferred ?? new FontFamily("Segoe UI"), size, style, GraphicsUnit.Point);
    }
}


// Shared palette copied verbatim from the active Windows Services reference
// 3466686ee6ba21cb5851d23a5e4c748baa4c600f, namespace only changed.
internal sealed partial class MainForm
{
    private InstallObservation? _observed;
    private readonly RichTextBox _diagnosticSummary=new(){Dock=DockStyle.Fill,ReadOnly=true,BorderStyle=BorderStyle.None,RightToLeft=RightToLeft.Yes,BackColor=SetupPalette.Surface,ForeColor=SetupPalette.Text};
    private readonly Button _technicalToggle=new(){Text="جزئیات تخصصی",AutoSize=true};
    private bool _technicalVisible;
    private readonly bool _visualTest;
    private bool _refreshing;
    private bool _busy;
    private string _lastResult="هنوز عملیاتی اجرا نشده است.";
    private readonly TabControl _tabs=new(){Dock=DockStyle.Fill};
    private readonly Label _installStatus=new(){Dock=DockStyle.Fill,AutoEllipsis=true};
    private readonly Label _installReason=new(){Dock=DockStyle.Fill,AutoEllipsis=true};
    private readonly Label _webStatus=new(){Dock=DockStyle.Fill,AutoEllipsis=true};
    private readonly Label _lanStatus=new(){Dock=DockStyle.Fill,AutoEllipsis=true};
    private readonly Button _useDetectedRoot=new(){Text="مسیر واقعی",AutoSize=true};
    private readonly TextBox _localAddress=new(){ReadOnly=true,Dock=DockStyle.Fill,RightToLeft=RightToLeft.No};
    private readonly Dictionary<string,Label> _currentVersions=new();
    private readonly Dictionary<string,Label> _componentHealth=new();
    private readonly ToolTip _detailsTip=new(){AutoPopDelay=20000};
    private static string CompactVersion(string s)=>s.Length>16?s.Split('-')[0]:s;
    private readonly Panel _passwordPanel=new(){Dock=DockStyle.Fill,Visible=false};
    private readonly Label _footerTime=new(){AutoSize=true,ForeColor=SetupPalette.Muted};
    private static string ShortVersion=>Application.ProductVersion.Split('+')[0];
    private static string BuildIdentity=>ShortVersion+" · "+(System.Reflection.Assembly.GetExecutingAssembly().GetCustomAttributes(typeof(System.Reflection.AssemblyMetadataAttribute),false).OfType<System.Reflection.AssemblyMetadataAttribute>().FirstOrDefault(a=>a.Key=="SoknaSourceCommit")?.Value??"unknown");
    private static Label Caption(string text,bool bold=false, bool technical=false)=>new(){Text=text,AutoSize=false,Dock=DockStyle.Fill,TextAlign=ContentAlignment.MiddleLeft,RightToLeft=technical?RightToLeft.No:RightToLeft.Yes,AutoEllipsis=true,Font=SetupPalette.Font(bold?10.8f:10.0f,bold?FontStyle.Bold:FontStyle.Regular),ForeColor=bold?SetupPalette.BrandDark:SetupPalette.Text,Margin=new Padding(3)};
    private static Panel Card(Control body)=>new(){Dock=DockStyle.Fill,BackColor=SetupPalette.Surface,BorderStyle=BorderStyle.FixedSingle,Padding=new Padding(12),Margin=new Padding(4),Controls={body}};
    private static TableLayoutPanel Table(int cols,int rows)=>new(){Dock=DockStyle.Fill,ColumnCount=cols,RowCount=rows,Margin=Padding.Empty,RightToLeft=RightToLeft.No,BackColor=SetupPalette.Surface};
    private static FlowLayoutPanel Flow(params Control[] cs)
    {
        var f=new FlowLayoutPanel{Dock=DockStyle.Fill,AutoSize=true,FlowDirection=FlowDirection.RightToLeft,WrapContents=true,RightToLeft=RightToLeft.No,Margin=Padding.Empty,Padding=Padding.Empty};
        foreach(var c in cs){c.Margin=new Padding(4,3,4,3);f.Controls.Add(c);}return f;
    }
    private static void StyleButton(Button b,bool primary=false)
    {
        b.AutoSize=true;b.MinimumSize=new Size(primary?116:86,34);b.Padding=new Padding(8,3,8,3);b.FlatStyle=FlatStyle.Flat;b.FlatAppearance.BorderSize=primary?0:1;b.FlatAppearance.BorderColor=SetupPalette.Border;b.BackColor=primary?SetupPalette.Brand:SetupPalette.Surface;b.ForeColor=primary?Color.White:SetupPalette.BrandDark;b.Font=SetupPalette.Font(9f,FontStyle.Bold);b.Cursor=Cursors.Hand;
        void PaintState(){b.BackColor=b.Enabled?(primary?SetupPalette.Brand:SetupPalette.Surface):Color.FromArgb(230,232,230);b.ForeColor=b.Enabled?(primary?Color.White:SetupPalette.BrandDark):Color.FromArgb(93,101,98);b.Cursor=b.Enabled?Cursors.Hand:Cursors.Default;}
        b.EnabledChanged+=(_,_)=>PaintState();PaintState();
    }
    private static IEnumerable<Control> Desc(Control root)
    {foreach(Control c in root.Controls){yield return c;foreach(var n in Desc(c))yield return n;}}
    private static void StyleTree(Control root)
    {
        foreach(var c in Desc(root))
        {
            if(c is Button b)StyleButton(b,b.Text is "شروع" or "اعمال تنظیم شبکه" or "اجرای عملیات");
            else if(c is GroupBox){c.BackColor=SetupPalette.Surface;c.ForeColor=SetupPalette.BrandDark;}
            else if(c is TextBox or RichTextBox){c.BackColor=SetupPalette.Surface;c.ForeColor=SetupPalette.Text;}
            else if(c is TabPage){c.BackColor=SetupPalette.Canvas;}
        }
    }

    // The forms are constructed in code at the current system DPI. Scale fixed
    // logical layout units explicitly, without shrinking point-sized fonts.
    private int UiPx(int logical)=>Math.Max(1,(int)Math.Ceiling(logical*DeviceDpi/96d));
    private bool LargeDpi=>DeviceDpi>96;
    private Control BuildDashboard()
    {
        var root=Table(1,4);root.BackColor=SetupPalette.Canvas;root.Padding=new Padding(16,12,16,10);
        root.RowStyles.Add(new RowStyle(SizeType.Absolute,UiPx(86)));root.RowStyles.Add(new RowStyle(SizeType.Percent,100));root.RowStyles.Add(new RowStyle(SizeType.Absolute,UiPx(42)));root.RowStyles.Add(new RowStyle(SizeType.Absolute,UiPx(44)));
        var head=Table(2,1);head.BackColor=SetupPalette.Brand;head.Padding=new Padding(16,5,16,5);head.Margin=new Padding(0,0,0,8);head.RowStyles.Add(new RowStyle(SizeType.Percent,100));head.ColumnStyles.Add(new ColumnStyle(SizeType.Absolute,UiPx(196)));head.ColumnStyles.Add(new ColumnStyle(SizeType.Percent,100));
        var badge=Caption("Prerequisites "+ShortVersion,true,true);badge.ForeColor=SetupPalette.BrandDark;badge.BackColor=Color.White;badge.TextAlign=ContentAlignment.MiddleCenter;badge.Dock=DockStyle.Fill;badge.AutoSize=false;badge.Margin=new Padding(6,7,12,7);badge.Padding=new Padding(4);head.Controls.Add(badge,0,0);
        var titles=Table(1,2);titles.AutoSize=false;titles.BackColor=SetupPalette.Brand;titles.RowStyles.Add(new RowStyle(SizeType.Absolute,UiPx(36)));titles.RowStyles.Add(new RowStyle(SizeType.Percent,100));
        var title=Caption("زیرساخت سامانه سکنا",true);title.ForeColor=Color.White;title.Font=SetupPalette.Font(16f,FontStyle.Bold);title.RightToLeft=RightToLeft.Yes;title.TextAlign=ContentAlignment.MiddleLeft;title.AutoEllipsis=false;
        var sub=Caption("نصب، وضعیت، تعمیر و دسترسی شبکه داخلی");sub.ForeColor=Color.FromArgb(221,239,236);sub.RightToLeft=RightToLeft.Yes;sub.TextAlign=ContentAlignment.MiddleLeft;sub.AutoEllipsis=false;titles.Controls.Add(title,0,0);titles.Controls.Add(sub,0,1);head.Controls.Add(titles,1,0);root.Controls.Add(head,0,0);
        _tabs.RightToLeft=RightToLeft.Yes;_tabs.RightToLeftLayout=true;_tabs.Font=SetupPalette.Font(10.2f,FontStyle.Bold);_tabs.Padding=new Point(16,6);
        var overview=new TabPage("وضعیت و عملیات"){Padding=new Padding(4)};
        var sources=new TabPage("فایل‌های پیش‌نیاز"){Padding=new Padding(8)};
        var details=new TabPage("جزئیات و عیب‌یابی"){Padding=new Padding(8)};
        _tabs.TabPages.AddRange([overview,sources,details]);root.Controls.Add(_tabs,0,1);
        var body=Table(2,1);body.BackColor=SetupPalette.Canvas;body.ColumnStyles.Add(new ColumnStyle(SizeType.Percent,52));body.ColumnStyles.Add(new ColumnStyle(SizeType.Percent,48));
        var operationCard=Card(BuildOperationCard());var statusCard=Card(BuildStatusCard());
        body.Controls.Add(operationCard,0,0);body.Controls.Add(statusCard,1,0);
        if(!LargeDpi)overview.Controls.Add(body);
        else
        {
            var viewport=new Panel{Dock=DockStyle.Fill,AutoScroll=true,BackColor=SetupPalette.Canvas,RightToLeft=RightToLeft.No};
            body.Dock=DockStyle.Top;viewport.Controls.Add(body);overview.Controls.Add(viewport);
            bool? stacked=null;
            void Arrange()
            {
                bool narrow=viewport.ClientSize.Width<UiPx(860);
                if(stacked!=narrow)
                {
                    body.SuspendLayout();
                    body.Controls.Clear();body.RowStyles.Clear();body.ColumnStyles.Clear();
                    body.ColumnCount=narrow?1:2;body.RowCount=narrow?2:1;
                    body.ColumnStyles.Add(new ColumnStyle(SizeType.Percent,narrow?100:52));
                    if(!narrow)body.ColumnStyles.Add(new ColumnStyle(SizeType.Percent,48));
                    body.RowStyles.Add(new RowStyle(SizeType.Percent,narrow?50:100));
                    if(narrow)body.RowStyles.Add(new RowStyle(SizeType.Percent,50));
                    body.Controls.Add(operationCard,0,0);body.Controls.Add(statusCard,narrow?0:1,narrow?1:0);
                    body.Height=UiPx(narrow?900:450);
                    stacked=narrow;body.ResumeLayout(true);
                }
            }
            viewport.SizeChanged+=(_,_)=>Arrange();Arrange();
        }
        sources.Controls.Add(BuildArtifactSourcesBox());
        var diagnostic=Table(1,3);diagnostic.RowStyles.Add(new RowStyle(SizeType.Absolute,UiPx(34)));diagnostic.RowStyles.Add(new RowStyle(SizeType.Percent,100));diagnostic.RowStyles.Add(new RowStyle(SizeType.Absolute,UiPx(44)));
        var identity=Table(2,1);identity.ColumnStyles.Add(new ColumnStyle(SizeType.Percent,100));identity.ColumnStyles.Add(new ColumnStyle(SizeType.Absolute,UiPx(100)));
        var build=Caption(BuildIdentity,false,true);build.AutoEllipsis=true;_detailsTip.SetToolTip(build,BuildIdentity);identity.Controls.Add(build,0,0);identity.Controls.Add(Caption("هویت ساخت"),1,0);
        diagnostic.Controls.Add(identity,0,0);
        var diagnosticBody=new Panel{Dock=DockStyle.Fill,BackColor=SetupPalette.Surface,Padding=new Padding(8)};
        _diagnosticSummary.Font=SetupPalette.Font(11f);_diagnosticSummary.Text="برای مشاهده وضعیت واقعی، «بررسی وضعیت» را اجرا کنید.";
        _status.BorderStyle=BorderStyle.FixedSingle;_status.Font=new Font("Consolas",9.5f);_status.RightToLeft=RightToLeft.No;_status.SelectionAlignment=HorizontalAlignment.Left;
        _status.Dock=DockStyle.Fill;_status.Visible=false;diagnosticBody.Controls.Add(_status);diagnosticBody.Controls.Add(_diagnosticSummary);
        diagnostic.Controls.Add(diagnosticBody,0,1);
        var copyDetails=new Button{Text="کپی گزارش"};
        _technicalToggle.Click+=(_,_)=>ShowTechnical(!_technicalVisible);
        copyDetails.Click+=(_,_)=>{
            // Copy only structured sanitized observation, not operation logs.
            string value=_technicalVisible&&_observed is { } o?JsonSerializer.Serialize(new{observation=o,runtime=_runtime,security=PrerequisiteDiagnostics.Security(_runtime),network=PrerequisiteDiagnostics.Network(_runtime,o.ActualPort)},new JsonSerializerOptions{WriteIndented=true}):_diagnosticSummary.Text;
            if(!string.IsNullOrWhiteSpace(value))Clipboard.SetText(value);
        };
        diagnostic.Controls.Add(Flow(_logs,_support,_technicalToggle,copyDetails),0,2);details.Controls.Add(diagnostic);
        var progress=Table(2,1);progress.BackColor=SetupPalette.Canvas;progress.ColumnStyles.Add(new ColumnStyle(SizeType.Percent,28));progress.ColumnStyles.Add(new ColumnStyle(SizeType.Percent,72));
        _progress.Height=18;_progress.Dock=DockStyle.Fill;_progress.Margin=new Padding(8,11,8,11);_progressText.AutoSize=false;_progressText.AutoEllipsis=true;_progressText.ForeColor=SetupPalette.Muted;progress.Controls.Add(_progress,0,0);progress.Controls.Add(_progressText,1,0);root.Controls.Add(progress,0,2);
        var footer=Table(2,1);footer.BackColor=SetupPalette.Canvas;footer.ColumnStyles.Add(new ColumnStyle(SizeType.Percent,60));footer.ColumnStyles.Add(new ColumnStyle(SizeType.Percent,40));footer.Controls.Add(Flow(_run,_analyze,_cancel),0,0);footer.Controls.Add(_footerTime,1,0);_footerTime.Dock=DockStyle.Fill;_footerTime.RightToLeft=RightToLeft.Yes;_footerTime.TextAlign=ContentAlignment.MiddleLeft;_footerTime.Font=SetupPalette.Font(9.5f);root.Controls.Add(footer,0,3);
        if(LargeDpi)
        {
            // Keep the operation buttons accessible even on a narrow display.
            root.RowStyles[3].Height=UiPx(72);
            footer.Controls.Clear();footer.ColumnStyles.Clear();footer.RowStyles.Clear();
            footer.ColumnCount=1;footer.RowCount=2;
            footer.ColumnStyles.Add(new ColumnStyle(SizeType.Percent,100));
            footer.RowStyles.Add(new RowStyle(SizeType.Absolute,UiPx(44)));
            footer.RowStyles.Add(new RowStyle(SizeType.Percent,100));
            footer.Controls.Add(Flow(_run,_analyze,_cancel),0,0);footer.Controls.Add(_footerTime,0,1);
            _footerTime.AutoSize=false;
        }
        StyleTree(root);StyleButton(_run,true);return root;
    }

    private Control BuildOperationCard()
    {
        var t=Table(1,9);
        foreach(int h in new[]{26,24,42,42,34,32,28})t.RowStyles.Add(new RowStyle(SizeType.Absolute,UiPx(h)));
        t.RowStyles.Add(new RowStyle(SizeType.Percent,100));t.RowStyles.Add(new RowStyle(SizeType.Absolute,UiPx(40)));
        t.Controls.Add(Caption("مسیر و برنامه عملیات",true),0,0);
        t.Controls.Add(Caption("پوشه اصلی سامانه (زیرساخت، Web و داده)"),0,1);
        var path=Table(2,1);path.ColumnStyles.Add(new ColumnStyle(SizeType.Absolute,UiPx(112)));path.ColumnStyles.Add(new ColumnStyle(SizeType.Percent,100));_root.RightToLeft=RightToLeft.No;_root.TextAlign=HorizontalAlignment.Left;_root.Dock=DockStyle.Fill;_root.Margin=new Padding(4,6,4,4);path.Controls.Add(_browse,0,0);path.Controls.Add(_root,1,0);t.Controls.Add(path,0,2);
        var port=Table(3,1);port.ColumnStyles.Add(new ColumnStyle(SizeType.Absolute,UiPx(154)));port.ColumnStyles.Add(new ColumnStyle(SizeType.Percent,100));port.ColumnStyles.Add(new ColumnStyle(SizeType.Absolute,UiPx(94)));port.Controls.Add(_useDetectedRoot,0,0);_apachePort.RightToLeft=RightToLeft.No;_apachePort.Dock=DockStyle.Fill;_apachePort.Margin=new Padding(8,6,8,4);port.Controls.Add(_apachePort,1,0);port.Controls.Add(Caption("پورت Apache"),2,0);t.Controls.Add(port,0,3);
        var modes=Flow(_install,_repair,_recover);t.Controls.Add(modes,0,4);t.SetRowSpan(modes,2);
        _modeHelp.AutoSize=false;_modeHelp.Padding=Padding.Empty;_modeHelp.AutoEllipsis=false;_modeHelp.TextAlign=ContentAlignment.TopLeft;_modeHelp.ForeColor=SetupPalette.Muted;t.Controls.Add(_modeHelp,0,6);
        var pw=Table(2,3);pw.ColumnStyles.Add(new ColumnStyle(SizeType.Percent,100));pw.ColumnStyles.Add(new ColumnStyle(SizeType.Absolute,UiPx(126)));pw.RowStyles.Add(new RowStyle(SizeType.Absolute,UiPx(30)));pw.RowStyles.Add(new RowStyle(SizeType.Absolute,UiPx(30)));pw.RowStyles.Add(new RowStyle(SizeType.Percent,100));
        foreach(var p in new[]{_password,_password2}){p.Dock=DockStyle.Fill;p.RightToLeft=RightToLeft.No;}
        pw.Controls.Add(_password,0,0);pw.Controls.Add(Caption("رمز مدیر MariaDB"),1,0);pw.Controls.Add(_password2,0,1);pw.Controls.Add(Caption("تکرار رمز"),1,1);pw.Controls.Add(_showPassword,0,2);_passwordPanel.Controls.Add(pw);t.Controls.Add(_passwordPanel,0,7);
        var hint=Caption("نصب یا تعمیر فقط پس از بررسی مسیر و تأیید برنامه عملیات.");hint.ForeColor=SetupPalette.Muted;t.Controls.Add(hint,0,8);
        _useDetectedRoot.Click+=(_,_)=>{if(_observed?.DetectedRoot is { } p){_root.Text=p;RefreshInspection(true);}};
        return t;
    }

    private Control BuildStatusCard()
    {
        var t=Table(1,8);int[] heights=[24,30,44,24,30,104,28,38];
        for(int i=0;i<heights.Length;i++)t.RowStyles.Add(new RowStyle(i==2?SizeType.Percent:SizeType.Absolute,i==2?100:UiPx(heights[i])));
        t.Controls.Add(Caption("وضعیت نصب شناسایی‌شده",true),0,0);
        _installStatus.Font=SetupPalette.Font(12f,FontStyle.Bold);_installStatus.RightToLeft=RightToLeft.Yes;_installStatus.TextAlign=ContentAlignment.MiddleLeft;t.Controls.Add(_installStatus,0,1);
        _installReason.ForeColor=SetupPalette.Text;_installReason.RightToLeft=RightToLeft.Yes;_installReason.TextAlign=ContentAlignment.TopLeft;_installReason.AutoEllipsis=false;t.Controls.Add(_installReason,0,2);
        _webStatus.RightToLeft=RightToLeft.Yes;_webStatus.TextAlign=ContentAlignment.MiddleLeft;_webStatus.Font=SetupPalette.Font(9.5f,FontStyle.Bold);t.Controls.Add(_webStatus,0,3);
        _localAddress.Margin=new Padding(2,5,2,5);t.Controls.Add(_localAddress,0,4);
        var grid=Table(4,4);grid.ColumnStyles.Add(new ColumnStyle(SizeType.Percent,26));grid.ColumnStyles.Add(new ColumnStyle(SizeType.Percent,24));grid.ColumnStyles.Add(new ColumnStyle(SizeType.Percent,24));grid.ColumnStyles.Add(new ColumnStyle(SizeType.Percent,26));
        for(int i=0;i<4;i++)grid.RowStyles.Add(new RowStyle(SizeType.Percent,25));
        string[] labels=["وضعیت","نسخه هدف","نسخه فعلی","جزء"];for(int c=0;c<4;c++)grid.Controls.Add(Caption(labels[c],true),c,0);
        int row=1;
        foreach(var dep in new[]{"php","apache","mariadb"})
        {
            var health=Caption("بررسی نشده");var current=Caption("—",false,true);_componentHealth[dep]=health;_currentVersions[dep]=current;
            grid.Controls.Add(health,0,row);var target=Caption(CompactVersion(Artifact(dep).Version),false,true);_detailsTip.SetToolTip(target,Artifact(dep).Version);grid.Controls.Add(target,1,row);grid.Controls.Add(current,2,row);grid.Controls.Add(Caption(DependencyDisplayName(dep),true),3,row);row++;
        }
        t.Controls.Add(grid,0,5);_lanStatus.RightToLeft=RightToLeft.Yes;_lanStatus.TextAlign=ContentAlignment.MiddleLeft;t.Controls.Add(_lanStatus,0,6);t.Controls.Add(Flow(_lan),0,7);
        return t;
    }

    private static string InstallLabel(string state)=>state switch{"new"=>"آماده نصب جدید","existing"=>"زیرساخت موجود","recoverable"=>"آماده بازیابی","path_conflict"=>"مسیر ناسازگار","settings_review"=>"تطبیق تنظیمات نیازمند بررسی","review"=>"نیازمند بررسی",_=>"نامشخص"};
    private void RefreshInspection(bool chooseMode)
    {
        if(_refreshing||_visualTest)return;
        try{_refreshing=true;ApplyObservation(PrerequisiteInspection.Inspect(RootPath()),chooseMode);}
        catch{ApplyInspectionUnavailable();}
        finally{_refreshing=false;}
    }
    private void ApplyInspectionUnavailable()
    {
        _observed=null;_installStatus.Text="مسیر یا وضعیت نامشخص";_installReason.Text="مسیر را بررسی کنید؛ اگر تراکنش ارتقا نیمه‌تمام باشد، فقط بازیابی آن مجاز است.";_run.Enabled=!_busy&&PrerequisiteUpgradeTransaction.PendingOrUnreadable(_root.Text);_install.Enabled=_repair.Enabled=_recover.Enabled=false;
    }
    private async Task RefreshAfterOperationAsync()
    {
        if(_refreshing||_visualTest)return;
        try
        {
            _refreshing=true;
            var selected=RootPath();
            var observation=await Task.Run(()=>PrerequisiteInspection.Inspect(selected));
            ApplyObservation(observation,true);
        }
        catch{ApplyInspectionUnavailable();}
        finally{_refreshing=false;}
    }
    private void ApplyObservation(InstallObservation x,bool chooseMode)
    {
        _observed=x;_runtime=null;
        _installStatus.Text=InstallLabel(x.State);_installStatus.ForeColor=x.State is "new" or "existing" or "recoverable"?SetupPalette.BrandDark:SetupPalette.Warning;
        _installReason.Text=x.Reason;
        if(PrerequisiteInspection.IsVerifiedProductionLinkOnly(x))
        {
            _installStatus.Text="زیرساخت موجود؛ پیوند Web معتبر";
            _installStatus.ForeColor=SetupPalette.BrandDark;
            _installReason.Text=x.RetainedLinkedRepair
                ?"پیوند نسخه فعال Web معتبر است. تعمیر محدود سرویس موجود بدون بازنویسی تنظیمات یا باینری‌ها مجاز است؛ ارتقا و بازیابی کامل مستقل‌اند."
                :"پیوند نسخه فعال Web معتبر است و نیاز به حذف ندارد. تعمیر کامل و بازیابی هنوز مجاز نیست.";
        }
        _webStatus.Text="وب محلی: "+PrerequisiteInspection.WebLabel(x.Web.State);
        _webStatus.ForeColor=x.Web.State=="installed"?SetupPalette.Good:SetupPalette.Muted;
        if((x.ActualPort??x.SavedPort) is int port&&port>=_apachePort.Minimum&&port<=_apachePort.Maximum)_apachePort.Value=port;
        _localAddress.Text=x.ActualPort!=null?$"http://127.0.0.1:{x.ActualPort}/":x.SavedPort!=null?$"http://127.0.0.1:{x.SavedPort}/ (ثبت‌شده)":x.CanInstall?LocalWebUrl():"آدرس احراز نشد";
        _lanStatus.Text=x.Wildcard==true?"شبکه: تنظیم شنونده فعال؛ اتصال نیازمند بررسی":x.CanEnableLan?"شبکه: خاموش؛ آماده تنظیم":"شبکه: "+(x.Wildcard==false?"خاموش":"نیازمند بررسی");
        _lanStatus.ForeColor=x.CanEnableLan?SetupPalette.BrandDark:SetupPalette.Warning;
        _useDetectedRoot.Enabled=!_busy&&x.DetectedRoot!=null&&!PrerequisiteInspection.Same(x.DetectedRoot,x.SelectedRoot);
        _install.Enabled=!_busy&&x.CanInstall;_repair.Enabled=!_busy&&x.CanRepair;_recover.Enabled=!_busy&&x.CanRecover;
        _apachePort.Enabled=!_busy&&x.CanInstall;
        SelectAdmittedMode(x,chooseMode);
        _run.Enabled=!_busy&&(ModeAllowed(SelectedMode(),x)||PrerequisiteUpgradeTransaction.PendingOrUnreadable(_root.Text));
        _passwordPanel.Visible=x.CanInstall&&_install.Checked;
        foreach(var dep in new[]{"php","apache","mariadb"})
        {
            var exe=dep=="php"?Path.Combine(x.SelectedRoot,"Infrastructure","PHP","php.exe"):dep=="apache"?x.Apache.Executable:x.Maria.Executable;
            if(exe!=null&&File.Exists(exe))
            {
                try{var full=FileVersionInfo.GetVersionInfo(exe).FileVersion??"نامشخص";_currentVersions[dep].Text=CompactVersion(full);_detailsTip.SetToolTip(_currentVersions[dep],full);}catch{_currentVersions[dep].Text="نامشخص";}
                _componentHealth[dep].Text="فایل موجود؛ بررسی نشده";
            }
            else{_currentVersions[dep].Text="—";_componentHealth[dep].Text="پیدا نشد / نامشخص";}
        }
        _footerTime.Text="آخرین بررسی: "+Sokna.Shared.IranPresentation.Display(DateTimeOffset.UtcNow);
        _status.Text=JsonSerializer.Serialize(new{observation=x,runtime_status="unknown"},new JsonSerializerOptions{WriteIndented=true});
        RenderDiagnosticSummary(x,null,Array.Empty<AdapterObservation>());
        RefreshModeHelp();
    }
    private void SelectAdmittedMode(InstallObservation x,bool choose)
    {
        if(!choose&&((_install.Checked&&x.CanInstall)||(_repair.Checked&&x.CanRepair)||(_recover.Checked&&x.CanRecover)))return;
        // Set only the intended radio, last; do not sequentially clear other
        // WinForms group members after selecting the admitted action.
        _install.Checked=false;_repair.Checked=false;_recover.Checked=false;
        if(x.CanRepair)_repair.Checked=true;else if(x.CanRecover)_recover.Checked=true;else if(x.CanInstall)_install.Checked=true;
    }
    private void ShowTechnical(bool visible)
    {
        _technicalVisible=visible;_status.Visible=visible;_diagnosticSummary.Visible=!visible;
        if(visible)_status.BringToFront();else _diagnosticSummary.BringToFront();
        _technicalToggle.Text=visible?"بازگشت به خلاصه":"جزئیات تخصصی";
    }
    private static string NetworkCategoryFa(string category)=>category switch{"Private"=>"خصوصی","Public"=>"عمومی","Domain"=>"دامنه سازمانی",_=>"نامشخص"};
    private void RenderDiagnosticSummary(InstallObservation x,JsonElement? report,AdapterObservation[] adapters)
    {
        var sec=PrerequisiteDiagnostics.Security(report);
        _diagnosticSummary.Clear();
        void Line(string title,string state,string next,bool warn=false)
        {
            _diagnosticSummary.SelectionColor=warn?SetupPalette.Warning:SetupPalette.BrandDark;
            _diagnosticSummary.SelectionFont=SetupPalette.Font(11.5f,FontStyle.Bold);_diagnosticSummary.AppendText(title+"\n");
            _diagnosticSummary.SelectionColor=SetupPalette.Text;_diagnosticSummary.SelectionFont=SetupPalette.Font(10.5f);_diagnosticSummary.AppendText(state+"\n");
            _diagnosticSummary.SelectionColor=SetupPalette.Muted;_diagnosticSummary.AppendText("اقدام: "+next+"\n\n");
        }
        Line("پایگاه داده",sec.DatabaseText+" وضعیت داده: "+(x.DataStatus=="present"?"موجود":x.DataStatus=="missing"?"یافت نشد":"نامشخص"),
            sec.MariaScope=="non_loopback"?(x.MariaRepairReason=="ready"?"در مدیریت شبکه، اصلاح محدود MariaDB را انتخاب کنید؛ نیازی به تعمیر PHP و Apache نیست.":PrerequisiteInspection.MariaRepairLabel(x.MariaRepairReason)):"پورت 3306 باید فقط محلی بماند.",sec.MariaScope!="loopback");
        Line("وضعیت فایروال",sec.FirewallText,"روشن بودن توصیه می‌شود؛ خاموش بودن مانع نیست. سیاست عمومی ویندوز تغییر نمی‌کند.",!sec.FirewallQualified);
        Line("مسیر و نصب",x.StandardLayout?"مسیرهای زیرساخت با قرارداد استاندارد منطبق‌اند.":x.Reason,
            x.StandardLayout?(x.CanRepair?"در صورت نیاز پس از بکاپ معتبر، تعمیر نصب موجود را انتخاب کنید.":"وضعیت نصب را بررسی کنید."):"هیچ نصب جدید یا تعمیر روی مسیر نامطمئن انجام ندهید؛ بسته پشتیبانی بسازید.",!x.StandardLayout);
        Line("هویت Local Web",PrerequisiteInspection.WebLabel(x.Web.State)+"؛ "+(x.Web.State=="unknown"?"خواندن هویت در یکی از مراحل ناموفق بود.":x.Web.State=="installed"?"هویت، قفل و اتصال نسخه منطبق‌اند.":"هویت یا اتصال نسخه نیازمند بررسی است."),
            x.Web.State=="installed"?"در صورت نیاز از آدرس محلی وارد سامانه شوید.":"اطلاعات پالایش‌شده در جزئیات تخصصی و بسته پشتیبانی؛ config.php را ارسال نکنید.",x.Web.State!="installed");
        string apache=report is { } r?PrerequisiteDiagnostics.ServiceHealth(r,"SoknaApache",x.ActualPort):"وضعیت واقعی هنوز خوانده نشده";
        string php=File.Exists(Path.Combine(x.SelectedRoot,"Infrastructure","PHP","php.exe"))?"فایل PHP موجود؛ اجرای مفسر در این بررسی آزموده نشده.":"وجود فایل PHP احراز نشده.";
        Line("Apache و PHP",apache+"؛ "+php+(x.ActualPort is int p?"\nآدرس روی کامپیوتر: "+Technical($"http://127.0.0.1:{p}/"):"\nپورت واقعی احراز نشد."),"در صورت خطا پس از بررسی مسیر، از تعمیر استاندارد استفاده کنید.");
        string net=adapters.Length==0?"رابط IPv4 فعال احراز نشده یا هنوز بررسی نشده.":string.Join("\n",adapters.Select(a=>Technical(a.Address+"/"+a.Prefix+" | "+a.Subnet)+" — "+NetworkCategoryFa(a.Category)));
        Line("شبکه داخلی",(x.Wildcard==true?"شنونده شبکه تنظیم شده؛ اتصال واقعی تأیید نشده.":x.Wildcard==false?"شنونده Apache محلی است؛ LAN خاموش.":"وضعیت شنونده نامشخص.")+"\n"+net,
            "مدیریت شبکه داخلی برای مشاهده آدرس‌ها؛ آدرس پیشنهادی به معنای تأیید اتصال نیست.",!sec.CanConsiderLan||!x.CanEnableLan);
        _diagnosticSummary.SelectionStart=0;_diagnosticSummary.ScrollToCaret();
    }
    private static bool ModeAllowed(OperationMode mode,InstallObservation x)=>mode switch{OperationMode.Install=>x.CanInstall,OperationMode.Repair=>x.CanRepair,_=>x.CanRecover};
    private string ObservedDetails(InstallObservation x)=>$"مسیر انتخابی: {Technical(x.SelectedRoot)}\nمسیر شناسایی‌شده: {Technical(x.DetectedRoot??"نامشخص")}\nوضعیت: {InstallLabel(x.State)}\n{ x.Reason }\nApache: {Technical(x.Apache.Executable??"نامشخص")}\nپیکربندی: {Technical(x.Apache.Config??"نامشخص")}\nDocumentRoot: {Technical(x.DocumentRoot??"نامشخص")}\nپورت واقعی تنظیم‌شده: {x.ActualPort?.ToString()??"نامشخص"}\nMariaDB: {Technical(x.Maria.Executable??"نامشخص")}\nData: {Technical(x.ActualData??"نامشخص")}\nتشخیص داده: {x.DataStatus}\nWeb: {PrerequisiteInspection.WebLabel(x.Web.State)} / {x.Web.Error??"OK"}\nMarker: config={x.Web.ConfigPresent}, lock={x.Web.LockPresent}, binding={x.Web.BindingPresent}, valid={x.Web.BindingValid}, current={x.Web.BindingCurrent}\nLAN: {PrerequisiteInspection.LanReason(x)}\n{_lastResult}";

    private Form BuildPlanDialog(OperationMode mode,InstallObservation x,OperationPreview? preview=null)
    {
        string kind=preview?.Kind??(mode==OperationMode.Install?"نصب زیرساخت جدید":mode==OperationMode.Recover?"بازیابی سرویس‌های موجود":x.RetainedLinkedRepair?"تعمیر محدود زیرساخت":"تعمیر زیرساخت موجود");
        var f=new Form{Text="برنامه عملیات زیرساخت",ClientSize=new Size(780,530),MinimumSize=new Size(680,460),StartPosition=FormStartPosition.CenterParent,Font=SetupPalette.Font(10f),BackColor=SetupPalette.Canvas,ForeColor=SetupPalette.Text,RightToLeft=RightToLeft.Yes,RightToLeftLayout=false,AutoScaleMode=AutoScaleMode.Dpi,ShowInTaskbar=false,Icon=Icon};
        var t=Table(1,5);t.Padding=new Padding(20);t.BackColor=SetupPalette.Canvas;
        foreach(int h in new[]{UiPx(44),72,172})t.RowStyles.Add(new RowStyle(SizeType.Absolute,h));
        t.RowStyles.Add(new RowStyle(SizeType.Percent,100));t.RowStyles.Add(new RowStyle(SizeType.Absolute,48));
        var title=Caption(kind,true);title.Font=SetupPalette.Font(16f,FontStyle.Bold);t.Controls.Add(title,0,0);
        var paths=Table(2,2);paths.ColumnStyles.Add(new ColumnStyle(SizeType.Percent,100));paths.ColumnStyles.Add(new ColumnStyle(SizeType.Absolute,UiPx(128)));
        for(int i=0;i<2;i++)paths.RowStyles.Add(new RowStyle(SizeType.Percent,50));
        paths.Controls.Add(Caption(x.SelectedRoot,false,true),0,0);paths.Controls.Add(Caption("مسیر زیرساخت",true),1,0);
        var address=x.ActualPort is int port?$"http://127.0.0.1:{port}/":mode==OperationMode.Install?LocalWebUrl():"آدرس احراز نشد";
        paths.Controls.Add(Caption(address,false,true),0,1);paths.Controls.Add(Caption("آدرس محلی",true),1,1);t.Controls.Add(paths,0,1);
        var grid=Table(4,5);foreach(int width in new[]{36,21,21,22})grid.ColumnStyles.Add(new ColumnStyle(SizeType.Percent,width));
        for(int i=0;i<5;i++)grid.RowStyles.Add(new RowStyle(SizeType.Percent,20));
        string[] labels=["اقدام برنامه‌ریزی‌شده","نسخه هدف","نسخه فعلی","جزء"];for(int i=0;i<4;i++){var h=Caption(labels[i],true);h.BackColor=SetupPalette.BrandSoft;grid.Controls.Add(h,i,0);}
        var rows=preview?.Components??new[]{
            new ComponentPlan("PHP","نمونه",Artifact("php").Version,"بررسی سلامت"),
            new ComponentPlan("Apache","نمونه",CompactVersion(Artifact("apache").Version),"بررسی سرویس"),
            new ComponentPlan("MariaDB","نمونه",Artifact("mariadb").Version,"حفظ داده"),
            new ComponentPlan("VC++ x64","نمونه",Artifact("vc_runtime").Version,"بررسی سازگاری")};
        for(int i=0;i<rows.Length;i++){var r=rows[i];grid.Controls.Add(Caption(r.Action),0,i+1);grid.Controls.Add(Caption(r.Target,false,true),1,i+1);grid.Controls.Add(Caption(r.Current,false,true),2,i+1);grid.Controls.Add(Caption(r.Name,true,true),3,i+1);}
        t.Controls.Add(grid,0,2);
        var box=new RichTextBox{Dock=DockStyle.Fill,ReadOnly=true,BorderStyle=BorderStyle.None,RightToLeft=RightToLeft.Yes,BackColor=SetupPalette.Surface,Font=SetupPalette.Font(10f),TabStop=false};
        string impact=preview?.Upgrade==true?"سرویس‌های متعلق به نصب موقتاً متوقف می‌شوند. پیش از جایگزینی، پشتیبان سرد با هش و مجوز معتبر ثبت می‌شود. داده، حساب‌ها، Web و پورت موجود حفظ می‌شوند.":
            x.RetainedServiceRecovery?"پشتیبان سرد و کنترل مجوز و هش پیش از شروع موتور؛ بازیابی هم‌نسخه. پس از شروع موتور، بازگشت خودکار داده مجاز نیست.":
            x.RetainedLinkedRepair?"بررسی سلامت؛ فقط Apache ثبت‌شده در صورت توقف راه‌اندازی می‌شود. Web، تنظیمات، حساب‌ها و داده جایگزین نمی‌شوند.":
            mode==OperationMode.Install?"اجزای زیرساخت نصب می‌شوند؛ برنامه Local Web و حساب‌های کاربردی در این مرحله ایجاد نمی‌شوند.":
            "فایل‌ها و سرویس‌های زیرساخت در صورت نیاز ترمیم می‌شوند؛ داده و پورت موجود حفظ می‌شوند. توقف موقت سرویس ممکن است.";
        box.Text="محدوده عملیات\n"+impact+"\n\nپیش از اجرا\n"+(mode==OperationMode.Install?"مسیر و پورت انتخابی را بررسی کنید.":"وجود پشتیبان مستقل داده در این پنجره احراز نشده است؛ آن را بررسی کنید.")+
            "\nدر صورت نیاز به راه‌اندازی مجدد ویندوز یا تغییر طرح، ادامه عملیات متوقف می‌شود. "+Technical("Visual C++")+" مطابق اقدام جدول بررسی می‌شود.";
        t.Controls.Add(box,0,3);
        var proceed=new Button{Text=preview?.Upgrade==true?"شروع ارتقا":mode==OperationMode.Install?"شروع نصب":mode==OperationMode.Recover?"شروع بازیابی":"شروع تعمیر",DialogResult=DialogResult.OK,Enabled=ModeAllowed(mode,x)};
        var cancel=new Button{Text="انصراف",DialogResult=DialogResult.Cancel};t.Controls.Add(Flow(proceed,cancel),0,4);f.Controls.Add(t);StyleTree(f);StyleButton(proceed,true);
        f.CancelButton=cancel;f.ActiveControl=cancel;return f;
    }

    private Form BuildMariaRepairDialog(InstallObservation x)
    {
        var f=new Form{Text="اصلاح محدود MariaDB",ClientSize=new Size(650,350),MinimumSize=new Size(600,340),StartPosition=FormStartPosition.CenterParent,Font=SetupPalette.Font(9.5f),BackColor=SetupPalette.Canvas,ForeColor=SetupPalette.Text,RightToLeft=RightToLeft.Yes,RightToLeftLayout=false,AutoScaleMode=AutoScaleMode.Dpi,ShowInTaskbar=false,Icon=Icon};
        var t=Table(1,4);t.Padding=new Padding(20);t.BackColor=SetupPalette.Canvas;
        t.RowStyles.Add(new RowStyle(SizeType.Absolute,42));t.RowStyles.Add(new RowStyle(SizeType.Percent,100));t.RowStyles.Add(new RowStyle(SizeType.Absolute,38));t.RowStyles.Add(new RowStyle(SizeType.Absolute,44));
        var title=Caption("فقط محدودسازی پایگاه داده به کامپیوتر",true);title.Font=SetupPalette.Font(14f,FontStyle.Bold);t.Controls.Add(title,0,0);
        var msg=new RichTextBox{Dock=DockStyle.Fill,ReadOnly=true,BorderStyle=BorderStyle.None,RightToLeft=RightToLeft.Yes,Text="سرویس MariaDB برای مدت کوتاهی متوقف می‌شود. از فایل تنظیمات نسخه پشتیبان تهیه می‌شود و پس از اعتبارسنجی، فقط شنونده پایگاه داده به localhost محدود خواهد شد.\n\nداده، حساب‌ها، پورت 3306، PHP، Apache و سیاست عمومی فایروال تغییر نمی‌کنند. در صورت شکست، بازگشت امن اجرا می‌شود؛ راه‌اندازی مجدد ناامن خودکار انجام نمی‌شود.\n\nمسیر داده: "+Technical(x.ActualData??"نامشخص")};
        t.Controls.Add(msg,0,1);
        var backup=new CheckBox{Text="از داده‌های سامانه نسخه پشتیبان معتبر دارم.",AutoSize=true,Dock=DockStyle.Fill};t.Controls.Add(backup,0,2);
        var ok=new Button{Text="اصلاح MariaDB",DialogResult=DialogResult.OK,Enabled=false};var cancel=new Button{Text="انصراف",DialogResult=DialogResult.Cancel};
        backup.CheckedChanged+=(_,_)=>ok.Enabled=backup.Checked;
        t.Controls.Add(Flow(ok,cancel),0,3);f.Controls.Add(t);StyleTree(f);f.CancelButton=cancel;f.ActiveControl=cancel;return f;
    }

    private Form BuildLanDialog(InstallObservation x,bool preview,bool firewallOffPreview=false)
    {
        bool canDisable=x.CanDisableLan;
        JsonElement? observedRuntime=preview?VisualRuntime(x.Web.State=="unknown"||!x.CanEnableLan,x.LanWarnings.Length>0,firewallOffPreview):null;
        AdapterObservation[] current=Array.Empty<AdapterObservation>();
        var f=new Form{Text="مدیریت دسترسی شبکه داخلی",ClientSize=new Size(780,620),MinimumSize=new Size(700,590),StartPosition=FormStartPosition.CenterParent,Font=SetupPalette.Font(9.5f),BackColor=SetupPalette.Canvas,ForeColor=SetupPalette.Text,RightToLeft=RightToLeft.Yes,RightToLeftLayout=false,AutoScaleMode=AutoScaleMode.Dpi,ShowInTaskbar=false,Icon=Icon};
        var t=Table(1,11);t.Padding=new Padding(16);t.BackColor=SetupPalette.Canvas;
        foreach(int h in new[]{UiPx(40),62,UiPx(28),34,UiPx(28),40,UiPx(28),UiPx(40),38})t.RowStyles.Add(new RowStyle(SizeType.Absolute,h));
        t.RowStyles.Add(new RowStyle(SizeType.Percent,100));t.RowStyles.Add(new RowStyle(SizeType.Absolute,44));
        var heading=Caption("دسترسی شبکه داخلی",true);heading.Font=SetupPalette.Font(16f,FontStyle.Bold);t.Controls.Add(heading,0,0);
        var status=Caption(PrerequisiteInspection.LanReason(x));status.AutoEllipsis=false;status.ForeColor=SetupPalette.Warning;status.TextAlign=ContentAlignment.TopLeft;t.Controls.Add(status,0,1);
        t.Controls.Add(Caption("آدرس روی خود کامپیوتر",true),0,2);
        var local=new TextBox{ReadOnly=true,Dock=DockStyle.Fill,RightToLeft=RightToLeft.No,Text=x.ActualPort is int port?$"http://127.0.0.1:{port}/":"آدرس احراز نشد"};local.Margin=new Padding(4);t.Controls.Add(local,0,3);
        t.Controls.Add(Caption("رابط و IP شناسایی‌شده (پیش‌نمایش، نه تأیید اتصال)",true),0,4);
        var addrRow=Table(1,1);addrRow.ColumnStyles.Add(new ColumnStyle(SizeType.Percent,100));
        var addresses=new ComboBox{Dock=DockStyle.Fill,RightToLeft=RightToLeft.No,DropDownStyle=ComboBoxStyle.DropDownList,Margin=new Padding(4,6,4,4)};
        addrRow.Controls.Add(addresses,0,0);t.Controls.Add(addrRow,0,5);
        t.Controls.Add(Caption("آدرس دستگاه‌های دیگر (اتصال هنوز نیازمند آزمون است)",true),0,6);
        var urlRow=Table(2,1);urlRow.ColumnStyles.Add(new ColumnStyle(SizeType.Absolute,UiPx(110)));urlRow.ColumnStyles.Add(new ColumnStyle(SizeType.Percent,100));
        var copy=new Button{Text="کپی آدرس",Enabled=false};var peerUrl=new TextBox{ReadOnly=true,Dock=DockStyle.Fill,RightToLeft=RightToLeft.No,Margin=new Padding(4,6,4,4)};
        urlRow.Controls.Add(copy,0,0);urlRow.Controls.Add(peerUrl,1,0);t.Controls.Add(urlRow,0,7);
        var row=Table(2,1);row.ColumnStyles.Add(new ColumnStyle(SizeType.Percent,43));row.ColumnStyles.Add(new ColumnStyle(SizeType.Percent,57));
        var enabled=new CheckBox{Text="اجازه دسترسی از شبکه داخلی",AutoSize=true,Checked=x.Wildcard==true&&x.LanEnabled==true,Enabled=false,Anchor=AnchorStyles.Right};
        var network=new TextBox{Dock=DockStyle.Fill,RightToLeft=RightToLeft.No,ReadOnly=true,Text=x.LanNetwork??"",Margin=new Padding(4,6,4,4),PlaceholderText="زیرشبکه رابط انتخابی"};
        row.Controls.Add(network,0,0);row.Controls.Add(enabled,1,0);t.Controls.Add(row,0,8);
        var hint=new RichTextBox{Dock=DockStyle.Fill,ReadOnly=true,BorderStyle=BorderStyle.None,BackColor=SetupPalette.Canvas,ForeColor=SetupPalette.Text,RightToLeft=RightToLeft.Yes};t.Controls.Add(hint,0,9);
        var apply=new Button{Text="اعمال تنظیم شبکه",Enabled=false};var close=new Button{Text="بستن",DialogResult=DialogResult.Cancel};
        var repairDb=new Button{Text="اصلاح MariaDB",Enabled=false,Visible=false};
        var firewallSettings=new Button{Text="تنظیمات فایروال",Enabled=false};
        bool observing=false,applying=false,setting=false,closed=false;
        int observationGeneration=0;
        bool CanEnable()=>x.CanEnableLan&&PrerequisiteDiagnostics.Security(observedRuntime).CanConsiderLan&&current.Any(a=>a.Candidate);
        void RefreshControls()
        {
            var sec=PrerequisiteDiagnostics.Security(observedRuntime);
            bool allowed=CanEnable();
            status.Text=applying?"در حال اعمال تنظیم شبکه...":allowed?"شبکه داخلی مورد اعتماد را انتخاب و تنظیم را اعمال کنید.":x.Wildcard==true?"شنونده شبکه تنظیم شده؛ حفاظت یا اتصال هنوز احراز نشده است.":observedRuntime==null?"وضعیت واقعی هنوز احراز نشده است.":"شبکه خاموش است؛ موارد لازم را در زیر بررسی کنید.";
            bool needsRepair=sec.MariaScope=="non_loopback"&&x.MariaRepairReason=="ready";
            repairDb.Visible=needsRepair;repairDb.Enabled=!applying&&needsRepair;
            status.ForeColor=allowed?SetupPalette.Good:SetupPalette.Warning;
            enabled.Enabled=!applying&&(allowed||canDisable);network.Enabled=!applying&&allowed&&enabled.Checked;addresses.Enabled=!applying;
            var selectedEligible=addresses.SelectedItem is AdapterObservation {Candidate:true} adapter&&adapter.Subnet==network.Text.Trim()&&PrerequisiteDiagnostics.ProfileAdmitted(observedRuntime,adapter.Category);
            apply.Enabled=!applying&&(enabled.Checked?allowed&&selectedEligible:canDisable);
            var selected=addresses.SelectedItem as AdapterObservation;
            peerUrl.Text=selected is {Candidate:true,SuggestedUrl:not null}?selected.SuggestedUrl:"";
            copy.Enabled=!preview&&!applying&&peerUrl.Text.Length>0;
            firewallSettings.Enabled=!applying&&!sec.FirewallQualified;
            string proposed=selected is {Candidate:true}?"آدرس بالا پیشنهادی است؛ پس از اعمال تنظیم، از دستگاه دوم امتحان کنید.":"یک زیرشبکه IPv4 خصوصی معتبر با پروفایل Private یا Public انتخاب کنید؛ اتصال هنوز احراز نشده.";
            hint.Text=proposed+"\n"+(selected==null?"رابط شبکه فعال احراز نشده.":"نوع شبکه: "+NetworkCategoryFa(selected.Category)+"؛ زیرشبکه: "+Technical(selected.Subnet))+"\n"+
                (!x.CanEnableLan?PrerequisiteInspection.LanReason(x)+"\n":"")+
                (x.ResolvedWebRoot==null&&x.WebResolutionDetail!=null?"مقصد Web: "+PrerequisiteInspection.WebResolutionLabel(x.WebResolutionDetail)+"\n":"")+
                (x.LanWarnings.Length>0?"توصیه: "+string.Join("؛ ",x.LanWarnings)+"\n":"")+
                string.Join("\n",x.PathLinks.Select(p=>Technical(p.Path)+(p.Target!=null?" ← "+Technical(p.Target):" — مقصد احراز نشد")).Distinct())+(x.PathLinks.Length>0?"\n":"")+
                "\nامنیت پایگاه داده\n"+sec.DatabaseText+"\n"+(sec.MariaScope=="non_loopback"?(x.MariaRepairReason=="ready"?"اقدام: دکمه اصلاح MariaDB؛ بدون تعمیر سایر اجزا.":PrerequisiteInspection.MariaRepairLabel(x.MariaRepairReason))+"\n":"")+
                "\nوضعیت فایروال\n"+sec.FirewallText+"\n"+
                (!sec.FirewallAdmitted?"اقدام: وضعیت قواعد اختصاصی یا سیاست فعال را بررسی کنید؛ سیاست سازمانی خودکار تغییر نمی‌کند.\n":"")+
                (selected?.Category=="Public"?"هشدار: پروفایل Public؛ فقط در شبکه داخلی مورد اعتماد و جدا از مهمانان فعال کنید.\n":"")+
                (selected is {Candidate:true}&&!PrerequisiteDiagnostics.ProfileAdmitted(observedRuntime,selected.Category)?"سیاست فعال پروفایل انتخابی اجازه قواعد ورودی را نمی‌دهد.\n":"")+
                "توصیه: HTTP بدون رمزنگاری است؛ در صورت تغییر شبکه یا پروفایل، LAN را خاموش و دوباره بررسی کنید.";
        }
        void RefreshAddresses(AdapterObservation[] rows)
        {
            current=rows;
            var previous=addresses.SelectedItem as AdapterObservation;
            setting=true;
            addresses.BeginUpdate();
            try{
                addresses.Items.Clear();
                foreach(var a in current)addresses.Items.Add(a);
                if(current.Length>0){
                    var found=previous==null?Array.FindIndex(current,a=>a.Candidate&&a.Subnet==network.Text):Array.FindIndex(current,a=>a.Index==previous.Index&&a.Subnet==previous.Subnet);
                    if(found<0||!current[found].Candidate)found=Array.FindIndex(current,a=>a.Candidate);
                    addresses.SelectedIndex=found>=0?found:0;
                }
                // A suggestion is derived only from a real identified supported
                // interface. Never present an invented default as observation.
                network.Text=addresses.SelectedItem is AdapterObservation {Candidate:true} adapter?adapter.Subnet:"";
            }finally{addresses.EndUpdate();setting=false;}
            RefreshControls();
        }
        enabled.CheckedChanged+=(_,_)=>{if(!setting)RefreshControls();};
        network.TextChanged+=(_,_)=>{if(!setting)RefreshControls();};
        addresses.SelectedIndexChanged+=(_,_)=>{if(!setting){network.Text=addresses.SelectedItem is AdapterObservation {Candidate:true} adapter?adapter.Subnet:"";RefreshControls();}};
        repairDb.Click+=(_,_)=>{if(!preview){f.DialogResult=DialogResult.Retry;f.Close();}};
        copy.Click+=(_,_)=>{if(!preview&&peerUrl.Text.Length>0)Clipboard.SetText(peerUrl.Text);};
        firewallSettings.Click+=(_,_)=>{if(preview)return;try{Process.Start(new ProcessStartInfo(Path.Combine(Environment.SystemDirectory,"control.exe"),"/name Microsoft.WindowsFirewall"){UseShellExecute=true});}catch(Exception ex){using var error=BuildNotice("تنظیمات فایروال باز نشد","از Windows Security بخش Firewall & network protection را باز کنید. "+ex.GetType().Name,true);error.ShowDialog(f);}};
        var timer=new System.Windows.Forms.Timer{Interval=8000};
        // A pending read-only refresh does not invalidate the last
        // trustworthy observation or disable controls.
        void AcceptNetworkObservation(JsonElement? report,AdapterObservation[] rows)
        {
            var before=PrerequisiteDiagnostics.Security(observedRuntime);
            var after=PrerequisiteDiagnostics.Security(report);
            bool changed=before.MariaScope!=after.MariaScope||before.FirewallState!=after.FirewallState||
                before.FirewallAdmitted!=after.FirewallAdmitted||before.FirewallQualified!=after.FirewallQualified||
                !before.DisabledProfiles.SequenceEqual(after.DisabledProfiles);
            observedRuntime=report;
            if(!current.SequenceEqual(rows))RefreshAddresses(rows);
            else RefreshControls();
        }
        async Task ObserveNetwork()
        {
            if(preview||observing||applying||closed)return;
            observing=true;int generation=observationGeneration;
            try{
                var result=await Task.Run(()=>{var report=PrerequisiteDiagnostics.ReadRuntime(x);return (report,rows:PrerequisiteDiagnostics.Network(report,x.ActualPort));});
                if(closed||f.IsDisposed||applying||generation!=observationGeneration)return;
                AcceptNetworkObservation(result.report,result.rows);
            }catch{
                if(!closed&&!f.IsDisposed&&!applying&&generation==observationGeneration)
                    AcceptNetworkObservation(null,PrerequisiteDiagnostics.Network(null,x.ActualPort));
            }finally{observing=false;}
        }
        void ShowOperationStage(string message)
        {
            status.Text=message;status.ForeColor=SetupPalette.Warning;
            // Progress<T> posts only stage messages on the UI thread;
            // the actual transaction runs with frozen paths off-thread.
            if(!closed&&!f.IsDisposed)status.Refresh();
        }
        if(preview)f.Tag=(Action<JsonElement?,AdapterObservation[]>)AcceptNetworkObservation;
        apply.Click+=async(_,_)=>
        {
            if(preview||applying)return;
            try{
                timer.Stop();applying=true;observationGeneration++;close.Enabled=false;f.UseWaitCursor=true;RefreshControls();
                var selectedAdapter=addresses.SelectedItem as AdapterObservation;
                var requested=LanAccess.Validate(new LanPolicy(enabled.Checked,network.Text.Trim(),selectedAdapter?.Category));
                var now=PrerequisiteInspection.Inspect(RootPath());
                if(now.ApacheLanReason!="ready"||now.ActualPort!=x.ActualPort||!PrerequisiteInspection.Same(now.DocumentRoot,x.DocumentRoot))throw new InvalidOperationException("مالکیت Apache یا مسیر و پورت پس از بررسی تغییر کرده است؛ دوباره بررسی کنید.");
                if(requested.Enabled&&(!now.CanEnableLan||!CanEnable()||!PrerequisiteInspection.Same(now.ResolvedWebRoot,x.ResolvedWebRoot)||addresses.SelectedItem is not AdapterObservation {Candidate:true} selected||(selected.Subnet!=requested.Network||selected.Category!=requested.Profile||!PrerequisiteDiagnostics.ProfileAdmitted(observedRuntime,selected.Category))))throw new InvalidOperationException("شبکه انتخابی، مقصد Web یا شرایط حفاظت احراز نشده است. "+PrerequisiteInspection.LanReason(now));
                if(!requested.Enabled&&!now.CanDisableLan)throw new InvalidOperationException("شنونده شبکه تحت مدیریت احراز نشد؛ تغییری اعمال نشد.");
                if(requested.Enabled&&requested.Profile=="Public"&&MessageBox.Show(f,
                    "فقط اگر این شبکه داخلی تحت کنترل و جدا از دستگاه‌های مهمان است ادامه دهید. HTTP رمزنگاری نشده است. در صورت تغییر شبکه LAN را خاموش کنید.",
                    "تأیید اعتماد به شبکه Public",MessageBoxButtons.YesNo,MessageBoxIcon.Warning,MessageBoxDefaultButton.Button2)!=DialogResult.Yes)return;
                var selectedRoot=RootPath();
                using var mutationLease=PrerequisiteMutationScope.Acquire("prerequisites-lan");
                using var guard=LanAccess.Lock(Path.Combine(selectedRoot,"Infrastructure"));
                RetainedServiceRecovery.RequireNoPending(selectedRoot);
                await ApplyLanPolicyAsync(selectedRoot,requested,new Progress<string>(message=>{if(applying&&!closed&&!f.IsDisposed)ShowOperationStage(message);}));
                applying=false;f.DialogResult=DialogResult.OK;f.Close();
            }catch(Exception ex){_lastResult="تغییر شبکه ناموفق؛ "+ex.GetType().Name;Log("LAN apply failed: "+ex);using var error=BuildNotice("تغییر شبکه انجام نشد",ex.Message,true);error.ShowDialog(f);}
            finally{applying=false;if(!closed&&!f.IsDisposed){close.Enabled=true;f.UseWaitCursor=false;await ObserveNetwork();if(!closed)timer.Start();RefreshControls();}}
        };
        f.Shown+=async(_,_)=>{if(!preview){await ObserveNetwork();if(!closed)timer.Start();}};
        timer.Tick+=async(_,_)=>await ObserveNetwork();
        f.FormClosing+=(_,e)=>{if(applying)e.Cancel=true;};
        f.FormClosed+=(_,_)=>{closed=true;timer.Stop();};
        f.Disposed+=(_,_)=>{closed=true;timer.Stop();timer.Dispose();};
        t.Controls.Add(Flow(apply,repairDb,firewallSettings,close),0,10);f.Controls.Add(t);StyleTree(f);f.CancelButton=close;
        RefreshAddresses(preview?VisualAdapters(x.ActualPort):PrerequisiteDiagnostics.Network(null,x.ActualPort));f.ActiveControl=close;return f;
    }

    private Form BuildNotice(string title,string message,bool isError,string? technical=null)
    {
        var f=new Form{Text=isError?"عملیات کامل نشد":"نتیجه عملیات",ClientSize=new Size(740,technical==null?285:400),MinimumSize=new Size(640,technical==null?250:360),StartPosition=FormStartPosition.CenterParent,Font=SetupPalette.Font(10.5f),BackColor=SetupPalette.Canvas,ForeColor=SetupPalette.Text,RightToLeft=RightToLeft.Yes,RightToLeftLayout=false,AutoScaleMode=AutoScaleMode.Dpi,ShowInTaskbar=false,Icon=Icon};
        var t=Table(1,technical==null?3:5);t.BackColor=SetupPalette.Canvas;t.Padding=new Padding(20);
        t.RowStyles.Add(new RowStyle(SizeType.Absolute,UiPx(48)));t.RowStyles.Add(new RowStyle(SizeType.Percent,100));
        var h=Caption(title,true);h.ForeColor=isError?SetupPalette.Danger:SetupPalette.Good;h.Font=SetupPalette.Font(15f,FontStyle.Bold);t.Controls.Add(h,0,0);
        var msg=new RichTextBox{Dock=DockStyle.Fill,ReadOnly=true,ScrollBars=RichTextBoxScrollBars.Vertical,BorderStyle=BorderStyle.None,RightToLeft=RightToLeft.Yes,BackColor=SetupPalette.Surface,ForeColor=SetupPalette.Text,Font=SetupPalette.Font(11f),TabStop=false,Text=message};
        t.Controls.Add(msg,0,1);
        var ok=new Button{Text="بستن",DialogResult=DialogResult.OK};
        if(technical!=null){
            t.RowStyles.Add(new RowStyle(SizeType.Absolute,UiPx(30)));t.RowStyles.Add(new RowStyle(SizeType.Absolute,82));
            t.Controls.Add(Caption("جزئیات فنی / مسیر گزارش",true),0,2);
            var tech=new TextBox{Dock=DockStyle.Fill,Multiline=true,ReadOnly=true,ScrollBars=ScrollBars.Vertical,RightToLeft=RightToLeft.No,TextAlign=HorizontalAlignment.Left,Text=technical,Font=new Font("Consolas",9.5f),TabStop=false};
            t.Controls.Add(tech,0,3);t.RowStyles.Add(new RowStyle(SizeType.Absolute,UiPx(48)));
            var copy=new Button{Text="کپی جزئیات"};copy.Click+=(_,_)=>Clipboard.SetText(technical);
            t.Controls.Add(Flow(ok,copy),0,4);
        }else{t.RowStyles.Add(new RowStyle(SizeType.Absolute,UiPx(48)));t.Controls.Add(Flow(ok),0,2);}
        f.Controls.Add(t);StyleTree(f);StyleButton(ok,true);f.AcceptButton=ok;f.CancelButton=ok;f.ActiveControl=ok;return f;
    }
}
