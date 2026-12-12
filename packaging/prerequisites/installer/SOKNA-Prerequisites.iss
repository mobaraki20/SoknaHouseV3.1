#ifndef SourceRoot
  #error SourceRoot is required
#endif
#ifndef ProductVersion
  #define ProductVersion "0.0.0-dev"
#endif

[Setup]
AppId={{BF4DB10B-9F11-4A7A-8B02-1B090FC57B31}
AppName=SOKNA Prerequisites
UninstallDisplayName=SOKNA Prerequisites Setup
AppVersion={#ProductVersion}
VersionInfoVersion=1.0.25.0
VersionInfoTextVersion=1.0.25
VersionInfoProductVersion=1.0.25.0
VersionInfoProductTextVersion=1.0.25
AppPublisher=SOKNA
DefaultDirName={autopf}\SOKNA Prerequisites
DefaultGroupName=SOKNA
AllowNoIcons=yes
DisableProgramGroupPage=no
UninstallDisplayIcon={app}\Sokna.ico
PrivilegesRequired=admin
ArchitecturesAllowed=x64compatible
ArchitecturesInstallIn64BitMode=x64compatible
MinVersion=10.0
OutputBaseFilename=SOKNA-Prerequisites-Setup-{#ProductVersion}
Compression=lzma2
SolidCompression=yes
WizardStyle=modern
SetupLogging=yes
UninstallLogging=yes
CloseApplications=no
RestartApplications=no
SetupIconFile={#SourceRoot}\Sokna.ico

[Files]
Source: "{#SourceRoot}\*"; DestDir: "{app}"; Flags: ignoreversion recursesubdirs createallsubdirs

[Tasks]
Name: "startmenuicon"; Description: "ایجاد میانبر در منوی Start"; GroupDescription: "میانبرهای برنامه:"; Flags: checkedonce
Name: "desktopicon"; Description: "ایجاد میانبر روی دسکتاپ"; GroupDescription: "میانبرهای برنامه:"; Flags: unchecked

[Icons]
Name: "{group}\آماده‌سازی زیرساخت سکنا"; Filename: "{app}\SoknaPrerequisitesSetup.exe"; IconFilename: "{app}\Sokna.ico"; Tasks: startmenuicon
Name: "{autodesktop}\آماده‌سازی زیرساخت سکنا"; Filename: "{app}\SoknaPrerequisitesSetup.exe"; IconFilename: "{app}\Sokna.ico"; Tasks: desktopicon

[Run]
Filename: "{app}\SoknaPrerequisitesSetup.exe"; Parameters: "--source-directory ""{src}\."""; Description: "آماده‌سازی PHP، Apache و MariaDB"; Flags: postinstall nowait skipifsilent runascurrentuser


[Code]
function ExistingHelperOpen(): Boolean;
var Locator, Services, Processes: Variant;
begin
  { Do not terminate an active helper, which may be repairing a database. }
  Result := True;
  try
    Locator := CreateOleObject('WbemScripting.SWbemLocator');
    Services := Locator.ConnectServer('.', 'root\cimv2');
    Processes := Services.ExecQuery('SELECT ProcessId FROM Win32_Process WHERE Name = ''SoknaPrerequisitesSetup.exe''');
    Result := Processes.Count > 0;
  except
    Log('SOKNA_HELPER_PROCESS_CHECK_UNAVAILABLE');
  end;
end;

function PrepareToInstall(var NeedsRestart: Boolean): String;
begin
  Result := '';
  if ExistingHelperOpen() then begin
    Log('SOKNA_SETUP_BLOCKED_HELPER_OPEN_OR_UNVERIFIED');
    Result := 'برنامه آماده‌سازی زیرساخت سکنا را ببندید و سپس دوباره نصب را اجرا کنید. اگر عملیاتی در حال انجام است، ابتدا اجازه دهید آن عملیات کامل شود.';
  end;
end;

function InitializeSetup(): Boolean;
var Previous: String; OldVersion, NewVersion: Int64;
begin
  Result := True;
  Previous := '';
  if RegQueryStringValue(HKLM64, 'Software\Microsoft\Windows\CurrentVersion\Uninstall\{BF4DB10B-9F11-4A7A-8B02-1B090FC57B31}_is1', 'DisplayVersion', Previous) then begin
    if not StrToVersion(Previous, OldVersion) then begin
      Log('SOKNA_SETUP_UNKNOWN_PREVIOUS_VERSION');
      SuppressibleMsgBox('نسخه نصب‌شده قابل تشخیص نیست. برای جلوگیری از جایگزینی نادرست، نصب متوقف شد.', mbCriticalError, MB_OK, IDOK);
      Result := False; Exit;
    end;
    if not StrToVersion('{#ProductVersion}', NewVersion) then begin Result := False; Exit; end;
    if ComparePackedVersion(OldVersion, NewVersion) > 0 then begin
      Log('SOKNA_SETUP_BLOCKED_DOWNGRADE');
      SuppressibleMsgBox('نسخه جدیدتری نصب شده است. بازگشت به نسخه قدیمی از این نصاب مجاز نیست.', mbCriticalError, MB_OK, IDOK);
      Result := False; Exit;
    end;
  end;
end;
