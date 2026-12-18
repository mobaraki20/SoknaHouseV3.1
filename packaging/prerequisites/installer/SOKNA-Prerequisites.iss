#ifndef SourceRoot
  #error SourceRoot is required
#endif
#ifndef ProductVersion
  #error ProductVersion is required
#endif
#ifndef Known1026HelperSha256
  #error Known1026HelperSha256 is required
#endif
#ifndef CurrentLockSha256
  #error CurrentLockSha256 is required
#endif
#ifndef CurrentHelperSha256
  #error CurrentHelperSha256 is required
#endif

[Setup]
AppId={{BF4DB10B-9F11-4A7A-8B02-1B090FC57B31}
AppName=SOKNA Prerequisites
UninstallDisplayName=SOKNA Prerequisites Setup
AppVersion={#ProductVersion}
VersionInfoVersion={#ProductVersion}.0
VersionInfoTextVersion={#ProductVersion}
VersionInfoProductVersion={#ProductVersion}.0
VersionInfoProductTextVersion={#ProductVersion}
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

{ Version evidence: only exact known payload + unchanged dedicated lock
  can recover a missing or recognized legacy registry label. }
const
  UninstallKey = 'Software\Microsoft\Windows\CurrentVersion\Uninstall\{BF4DB10B-9F11-4A7A-8B02-1B090FC57B31}_is1';
  OriginalLockHash = 'b621cdbfbc75746b2d6a6477d3816f3c452bb6214cbd855cf00cd9f134b63754';

function ShellAttributes(const Path: String): LongWord;
external 'GetFileAttributesW@kernel32.dll stdcall';

function LocalShellPath(const Path: String): Boolean;
var P, Parent: String; A: LongWord;
begin
  Result := False;
  if (Length(Path) < 3) or (Path[2] <> ':') or (Path[3] <> '\') then Exit;
  P := ExpandFileName(Path);
  if CompareText(RemoveBackslashUnlessRoot(Path), RemoveBackslashUnlessRoot(P)) <> 0 then Exit;
  while P <> '' do begin
    A := ShellAttributes(P);
    if A <> $FFFFFFFF then begin
      if (A and $400) <> 0 then Exit;
    end;
    Parent := ExtractFileDir(P);
    if (Parent = P) or (Parent = '') then Break;
    P := Parent;
  end;
  Result := True;
end;

function StrictVersion(const Raw: String; var Packed: Int64): Boolean;
var S: String; I, Parts, Digits: Integer;
begin
  Result := False; S := Trim(Raw); Parts := 1; Digits := 0;
  if S = '' then Exit;
  for I := 1 to Length(S) do begin
    if S[I] = '.' then begin
      if Digits = 0 then Exit;
      Parts := Parts + 1; Digits := 0;
    end else begin
      if (S[I] < '0') or (S[I] > '9') then Exit;
      Digits := Digits + 1;
    end;
  end;
  if (Digits = 0) or (Parts < 3) or (Parts > 4) then Exit;
  Result := StrToVersion(S, Packed);
end;

function ReadExactVersion(const Location: String; var Actual: String): Boolean;
var Helper, Lock, Digest, LockDigest, Fv: String; Packed, Expected: Int64;
begin
  Result := False;
  if not LocalShellPath(Location) then Exit;
  Helper := AddBackslash(Location) + 'SoknaPrerequisitesSetup.exe';
  Lock := AddBackslash(Location) + 'release-lock.json';
  if not FileExists(Helper) or not FileExists(Lock) then Exit;
  if not LocalShellPath(Helper) or not LocalShellPath(Lock) then Exit;
  try
    LockDigest := GetSHA256OfFile(Lock);
    Digest := GetSHA256OfFile(Helper);
    if (CompareText(Digest, '{#Known1026HelperSha256}') = 0) and (CompareText(LockDigest, OriginalLockHash) = 0) then Actual := '1.0.26'
    else if (CompareText(Digest, 'ec4fde9714ec6844a85c2d84a340e2f77c58839851090c78e2429688ff733f24') = 0) and (CompareText(LockDigest, OriginalLockHash) = 0) then Actual := '1.0.27'
    else if (CompareText(Digest, '{#CurrentHelperSha256}') = 0) and (CompareText(LockDigest, '{#CurrentLockSha256}') = 0) then Actual := '{#ProductVersion}'
    else Exit;
    if not GetVersionNumbersString(Helper, Fv) then Exit;
    if not StrictVersion(Fv, Packed) or not StrictVersion(Actual, Expected) then Exit;
    Result := ComparePackedVersion(Packed, Expected) = 0;
  except
    Result := False;
  end;
end;

function DirectoryHasEntries(const Location: String): Boolean;
var Rec: TFindRec;
begin
  Result := False;
  if FindFirst(AddBackslash(Location) + '*', Rec) then begin
    try
      repeat
        if (Rec.Name <> '.') and (Rec.Name <> '..') then begin Result := True; Exit; end;
      until not FindNext(Rec);
    finally
      FindClose(Rec);
    end;
  end;
end;

function CheckShell(const Location, Previous: String; Registered: Boolean): String;
var NewPacked, OldPacked, FilePacked: Int64; Actual, Helper, Fv: String; Valid, Exact: Boolean;
begin
  Result := '';
  if not StrictVersion('{#ProductVersion}', NewPacked) then begin Result := 'TARGET_VERSION_INVALID'; Exit; end;
  if not LocalShellPath(Location) then begin Result := 'LOCATION_UNVERIFIED'; Exit; end;
  Valid := StrictVersion(Previous, OldPacked);
  if Valid then
    if ComparePackedVersion(OldPacked, NewPacked) > 0 then begin Result := 'DOWNGRADE_REGISTRY'; Exit; end;
  Helper := AddBackslash(Location) + 'SoknaPrerequisitesSetup.exe';
  Exact := ReadExactVersion(Location, Actual);
  if FileExists(Helper) then begin
    if not LocalShellPath(Helper) then begin Result := 'HELPER_PATH_UNVERIFIED'; Exit; end;
    if not GetVersionNumbersString(Helper, Fv) or not StrictVersion(Fv, FilePacked) then begin Result := 'HELPER_VERSION_UNKNOWN'; Exit; end;
    if ComparePackedVersion(FilePacked, NewPacked) > 0 then begin Result := 'DOWNGRADE_FILE'; Exit; end;
    if Valid then
      if ComparePackedVersion(FilePacked, OldPacked) <> 0 then begin Result := 'VERSION_CONFLICT'; Exit; end;
    if not Registered and not Exact then begin Result := 'UNREGISTERED_HELPER_UNVERIFIED'; Exit; end;
  end;
  if Registered and not Valid then begin
    if not Exact then begin Result := 'UNKNOWN_REGISTERED_VERSION'; Exit; end;
    if (Trim(Previous) <> '') and (CompareText(Trim(Previous), Actual + ' (x64)') <> 0) then begin
      Result := 'UNKNOWN_REGISTERED_LABEL'; Exit;
    end;
    Log('SOKNA_F09_EXACT_SHELL_IDENTITY_RECOVERED=' + Actual);
  end;
  if not Registered and FileExists(Helper) and Exact then Log('SOKNA_F09_UNREGISTERED_EXACT_SHELL=' + Actual);
  if not Registered and not FileExists(Helper) and DirectoryHasEntries(Location) then Result := 'UNREGISTERED_NONEMPTY_DIRECTORY';
end;

function InitializeSetup(): Boolean;
var Previous, Location, Failure, Actual: String; Registered: Boolean;
begin
  Result := False;
  Previous := ''; Location := '';
  Registered := RegKeyExists(HKLM64, UninstallKey);
  if RegKeyExists(HKLM32, UninstallKey) then begin
    Log('SOKNA_F09_ADMISSION_REFUSED=UNEXPECTED_32BIT_REGISTRATION');
    SuppressibleMsgBox('ثبت نصب متعارض یافت شد. کد: UNEXPECTED_32BIT_REGISTRATION', mbCriticalError, MB_OK, IDOK); Exit;
  end;
  if Registered then begin
    RegQueryStringValue(HKLM64, UninstallKey, 'DisplayVersion', Previous);
    RegQueryStringValue(HKLM64, UninstallKey, 'InstallLocation', Location);
    Location := RemoveBackslashUnlessRoot(Trim(Location));
    if Location = '' then begin
      Location := ExpandConstant('{autopf}\SOKNA Prerequisites');
      if not ReadExactVersion(Location, Actual) then begin
        Log('SOKNA_F09_ADMISSION_REFUSED=LOCATION_UNVERIFIED');
        SuppressibleMsgBox('مسیر نصب قبلی احراز نشد. کد: LOCATION_UNVERIFIED', mbCriticalError, MB_OK, IDOK); Exit;
      end;
    end;
  end else Location := ExpandConstant('{autopf}\SOKNA Prerequisites');
  Failure := CheckShell(Location, Previous, Registered);
  if Failure <> '' then begin
    Log('SOKNA_F09_ADMISSION_REFUSED=' + Failure);
    SuppressibleMsgBox('هویت یا نسخه نصب موجود احراز نشد. برای جلوگیری از جایگزینی یا Downgrade نصب متوقف شد. کد: ' + Failure, mbCriticalError, MB_OK, IDOK);
    Exit;
  end;
  Result := True;
end;

function PrepareToInstall(var NeedsRestart: Boolean): String;
var Previous, Location, Failure: String; Registered: Boolean;
begin
  Result := '';
  if ExistingHelperOpen() then begin
    Log('SOKNA_SETUP_BLOCKED_HELPER_OPEN_OR_UNVERIFIED');
    Result := 'برنامه آماده‌سازی زیرساخت سکنا را ببندید. اگر عملیاتی در حال انجام است، ابتدا اجازه دهید کامل شود.';
    Exit;
  end;
  if RegKeyExists(HKLM32, UninstallKey) then begin Result := 'ثبت نصب متعارض یافت شد. کد: UNEXPECTED_32BIT_REGISTRATION'; Exit; end;
  Registered := RegKeyExists(HKLM64, UninstallKey);
  Previous := ''; Location := '';
  if Registered then begin
    RegQueryStringValue(HKLM64, UninstallKey, 'DisplayVersion', Previous);
    RegQueryStringValue(HKLM64, UninstallKey, 'InstallLocation', Location);
    if Trim(Location) = '' then Location := ExpandConstant('{autopf}\SOKNA Prerequisites');
    if CompareText(RemoveBackslashUnlessRoot(Location), RemoveBackslashUnlessRoot(WizardDirValue)) <> 0 then begin
      Result := 'مسیر نصب قبلی و مقصد متفاوت است. کد: PATH_CONFLICT'; Exit;
    end;
  end;
  Failure := CheckShell(WizardDirValue, Previous, Registered);
  if Failure <> '' then begin
    Log('SOKNA_F09_ADMISSION_REFUSED=' + Failure);
    Result := 'هویت مقصد احراز نشد. کد: ' + Failure;
  end;
end;
