using System.Runtime.InteropServices;
using System.Security.Cryptography.X509Certificates;

namespace Sokna.Prerequisites.Setup;

internal static class AuthenticodePolicy
{
    private static readonly Guid GenericVerifyV2=new("00AAC56B-CD44-11d0-8CC2-00C04FC295EE");
    private const uint UiNone=2,ChoiceFile=1,StateVerify=1,StateClose=2;
    private static string _lastFailure="NOT_RUN";
    internal static string LastFailure=>_lastFailure;

    [StructLayout(LayoutKind.Sequential,CharSet=CharSet.Unicode)]
    private struct WinTrustFileInfo
    {
        public uint cbStruct;
        public IntPtr pcwszFilePath;
        public IntPtr hFile;
        public IntPtr pgKnownSubject;
    }

    [StructLayout(LayoutKind.Sequential,CharSet=CharSet.Unicode)]
    private struct WinTrustData
    {
        public uint cbStruct;
        public IntPtr pPolicyCallbackData;
        public IntPtr pSIPClientData;
        public uint dwUIChoice;
        public uint fdwRevocationChecks;
        public uint dwUnionChoice;
        public IntPtr pFile;
        public uint dwStateAction;
        public IntPtr hWVTStateData;
        public IntPtr pwszURLReference;
        public uint dwProvFlags;
        public uint dwUIContext;
        public IntPtr pSignatureSettings;
    }

    [DllImport("wintrust.dll",ExactSpelling=true,SetLastError=true)]
    private static extern uint WinVerifyTrust(IntPtr hwnd,ref Guid action,ref WinTrustData data);

    internal static bool Verify(string path,string publisherContains)
    {
        _lastFailure="NOT_RUN";
        if(!OperatingSystem.IsWindows()){_lastFailure="PLATFORM_NOT_WINDOWS";return false;}
        if(string.IsNullOrWhiteSpace(publisherContains)){_lastFailure="PUBLISHER_EXPECTATION_MISSING";return false;}
        if(!File.Exists(path)){_lastFailure="SIGNED_FILE_MISSING:"+path;return false;}
        IntPtr pathPtr=IntPtr.Zero,fileInfoPtr=IntPtr.Zero;
        var data=new WinTrustData();
        bool stateOpened=false;
        try
        {
            path=Path.GetFullPath(path);
            pathPtr=Marshal.StringToCoTaskMemUni(path);
            var fileInfo=new WinTrustFileInfo
            {
                cbStruct=(uint)Marshal.SizeOf<WinTrustFileInfo>(),
                pcwszFilePath=pathPtr,
                hFile=IntPtr.Zero,
                pgKnownSubject=IntPtr.Zero
            };
            fileInfoPtr=Marshal.AllocHGlobal(Marshal.SizeOf<WinTrustFileInfo>());
            Marshal.StructureToPtr(fileInfo,fileInfoPtr,false);
            data=new WinTrustData
            {
                cbStruct=(uint)Marshal.SizeOf<WinTrustData>(),
                dwUIChoice=UiNone,
                fdwRevocationChecks=0,
                dwUnionChoice=ChoiceFile,
                pFile=fileInfoPtr,
                dwStateAction=StateVerify,
                dwProvFlags=0x00001000, // cache-only retrieval; never prompt or depend on an interactive UI
                dwUIContext=0
            };
            var action=GenericVerifyV2;
            var result=WinVerifyTrust(IntPtr.Zero,ref action,ref data);
            stateOpened=true;
            if(result!=0){_lastFailure="WINVERIFYTRUST_RESULT=0x"+result.ToString("X8");return false;}

            using var raw=X509Certificate.CreateFromSignedFile(path);
            using var cert=new X509Certificate2(raw);
            var publisher=cert.Subject+" "+cert.GetNameInfo(X509NameType.SimpleName,false);
            if(!publisher.Contains(publisherContains,StringComparison.OrdinalIgnoreCase))
            {_lastFailure="PUBLISHER_MISMATCH:"+publisher;return false;}
            _lastFailure="PASS:"+publisher;
            return true;
        }
        catch(Exception ex){_lastFailure=ex.GetType().Name+":"+ex.Message;return false;}
        finally
        {
            if(stateOpened)
            {
                data.dwStateAction=StateClose;
                try{var closeAction=GenericVerifyV2;WinVerifyTrust(IntPtr.Zero,ref closeAction,ref data);}catch{}
            }
            if(fileInfoPtr!=IntPtr.Zero)Marshal.FreeHGlobal(fileInfoPtr);
            if(pathPtr!=IntPtr.Zero)Marshal.FreeCoTaskMem(pathPtr);
        }
    }

    internal static int SelfTest()
    {
        var candidates=new[]{
            Path.Combine(Environment.SystemDirectory,@"WindowsPowerShell\v1.0\powershell.exe"),
            Path.Combine(Environment.SystemDirectory,"notepad.exe"),
            Path.Combine(Environment.SystemDirectory,"cmd.exe")
        };
        var failures=new List<string>();
        foreach(var path in candidates.Distinct(StringComparer.OrdinalIgnoreCase))
        {
            if(!File.Exists(path))continue;
            if(Verify(path,"Microsoft"))return 0;
            failures.Add(path+"|"+LastFailure);
        }
        var detail=failures.Count==0?"NO_SIGNED_WINDOWS_CANDIDATE_FOUND":string.Join(Environment.NewLine,failures);
        var name="c29-authenticode-selftest-error.txt";
        try{File.WriteAllText(Path.Combine(AppContext.BaseDirectory,name),detail,new System.Text.UTF8Encoding(false));}catch{}
        try
        {
            var temp=Environment.GetEnvironmentVariable("RUNNER_TEMP")??Path.GetTempPath();
            File.WriteAllText(Path.Combine(temp,name),detail,new System.Text.UTF8Encoding(false));
        }
        catch{}
        return 1;
    }
}
