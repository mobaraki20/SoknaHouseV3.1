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
DefaultDirName={code:DefaultInstallDir}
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
var
  DetectedScmRoot, DetectedShellRoot: String;

function DefaultInstallDir(Param: String): String;
begin
  if DetectedShellRoot <> '' then Result := DetectedShellRoot
  else Result := ExpandConstant('{autopf}\SOKNA Prerequisites');
end;

procedure InitializeWizard();
begin
  if DetectedShellRoot <> '' then begin
    WizardForm.DirEdit.Text := DetectedShellRoot;
    WizardForm.DirEdit.Enabled := False;
  end;
end;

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
  if not LocalShellPath(Location) then begin Log('SOKNA_SHELL_PATH_UNVERIFIED'); Exit; end;
  Helper := AddBackslash(Location) + 'SoknaPrerequisitesSetup.exe';
  Lock := AddBackslash(Location) + 'release-lock.json';
  if not FileExists(Helper) then begin Log('SOKNA_SHELL_HELPER_MISSING'); Exit; end;
  if not FileExists(Lock) then begin Log('SOKNA_SHELL_LOCK_MISSING'); Exit; end;
  if not LocalShellPath(Helper) or not LocalShellPath(Lock) then Exit;
  try
    LockDigest := GetSHA256OfFile(Lock);
    Digest := GetSHA256OfFile(Helper);
    if (CompareText(Digest, '{#Known1026HelperSha256}') = 0) and (CompareText(LockDigest, OriginalLockHash) = 0) then Actual := '1.0.26'
    else if (CompareText(Digest, 'ec4fde9714ec6844a85c2d84a340e2f77c58839851090c78e2429688ff733f24') = 0) and (CompareText(LockDigest, OriginalLockHash) = 0) then Actual := '1.0.27'
    { Two exact previously observed 1.0.28 variants, not a version-label trust shortcut. }
    else if ((CompareText(Digest, '072e0d6df0525ea62f6fe6ede01b9f25e5db89a2f77e6426725908b0db1bc3cf') = 0) or
             (CompareText(Digest, '5083e9d8400ef9d4e5658fba06f0e71272e781da95b6a55d77c104cb383c580f') = 0)) and
             (CompareText(LockDigest, 'd710676304b95094af6d45ad651fd04460437abd5dcf48485eb90da8869dad7d') = 0) then Actual := '1.0.28'
    else if (CompareText(Digest, 'ee951dc20a29b752bc50417088752ecd32746b5c186db6a49ccb250d79f222bb') = 0) and
             (CompareText(LockDigest, 'd710676304b95094af6d45ad651fd04460437abd5dcf48485eb90da8869dad7d') = 0) then Actual := '1.0.29'
    else if (CompareText(Digest, '{#CurrentHelperSha256}') = 0) and (CompareText(LockDigest, '{#CurrentLockSha256}') = 0) then Actual := '{#ProductVersion}'
    else begin Log('SOKNA_SHELL_HASH_PAIR_UNKNOWN'); Exit; end;
    if not GetVersionNumbersString(Helper, Fv) then begin Log('SOKNA_SHELL_FILE_VERSION_UNREADABLE'); Exit; end;
    if not StrictVersion(Fv, Packed) or not StrictVersion(Actual, Expected) then Exit;
    Result := ComparePackedVersion(Packed, Expected) = 0;
    if not Result then Log('SOKNA_SHELL_FILE_VERSION_CONFLICT');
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

function CountOccurrences(const Value, Needle: String): Integer;
var Rest, LowerNeedle: String; P: Integer;
begin
  Result := 0;
  Rest := Lowercase(Value);
  LowerNeedle := Lowercase(Needle);
  if LowerNeedle = '' then Exit;
  repeat
    P := Pos(LowerNeedle, Rest);
    if P = 0 then Break;
    Result := Result + 1;
    Delete(Rest, 1, P + Length(LowerNeedle) - 1);
  until False;
end;

function RootFromServiceImage(const Image, Suffix: String; var Root: String): Boolean;
var I, AfterSuffix: Integer; Candidate, LowerImage: String;
begin
  Result := False;
  Root := '';
  LowerImage := Lowercase(Image);
  I := Pos(Lowercase(Suffix), LowerImage);
  if I <= 1 then Exit;
  if Pos(Lowercase(Suffix), Copy(LowerImage, I + Length(Suffix), Length(LowerImage))) > 0 then Exit;
  AfterSuffix := I + Length(Suffix);
  if (AfterSuffix <= Length(Image)) and (Image[AfterSuffix] <> '"') and
     (Image[AfterSuffix] <> ' ') and (Image[AfterSuffix] <> #9) then Exit;
  Candidate := Trim(Copy(Image, 1, I - 1));
  if (Length(Candidate) > 0) and (Candidate[1] = '"') then Delete(Candidate, 1, 1);
  Candidate := RemoveBackslashUnlessRoot(Candidate);
  if not LocalShellPath(Candidate) then Exit;
  if (Pos(' ', Candidate) > 0) and ((Length(Image) = 0) or (Image[1] <> '"')) then Exit;
  if not FileExists(AddBackslash(Candidate) + Copy(Suffix, 2, Length(Suffix))) then Exit;
  Root := Candidate;
  Result := True;
end;

{ A missing Uninstall key may be recovered only when both real SCM service
  ImagePath values identify the same exact, locally verified SOKNA root. }
{ Apache's native -k install records service options in REG_MULTI_SZ
  Parameters\ConfigArgs rather than necessarily in ImagePath. Accept only the
  exact registered executable and the exact single configuration argument. }
function ApacheConfigOwned(const Image, Root: String): Boolean;
var Exe, Conf, Tail, Args, ParamKey, LowerImage: String; HasArgs, ExactArgs: Boolean;
begin
  Result := False;
  Exe := Lowercase(AddBackslash(Root) + 'Infrastructure\Apache\bin\httpd.exe');
  Conf := AddBackslash(Root) + 'Infrastructure\Apache\conf\httpd.conf';
  if not LocalShellPath(Conf) or not FileExists(Conf) then Exit;
  LowerImage := Lowercase(Trim(Image));
  if Pos('"' + Exe + '" ', LowerImage) = 1 then
    Tail := Copy(LowerImage, Length(Exe) + 4, Length(LowerImage))
  else if (Pos(' ', Exe) = 0) and (Pos(Exe + ' ', LowerImage) = 1) then
    Tail := Copy(LowerImage, Length(Exe) + 2, Length(LowerImage))
  else Exit;
  ParamKey := 'SYSTEM\CurrentControlSet\Services\SoknaApache\Parameters';
  HasArgs := RegValueExists(HKLM64, ParamKey, 'ConfigArgs');
  ExactArgs := False;
  if HasArgs then begin
    if not RegQueryMultiStringValue(HKLM64, ParamKey, 'ConfigArgs', Args) then Exit;
    while (Length(Args) > 0) and (Args[Length(Args)] = #0) do
      Delete(Args, Length(Args), 1);
    { httpd accepts / and \ path separators on Windows; the actual fixture
      passes -f with forward slashes. Normalize separators only, not ownership. }
    StringChangeEx(Args, '/', '\', True);
    ExactArgs := (CompareText(Args, '-f' + #0 + Conf) = 0) or
      (CompareText(Args, '-f' + #0 + '"' + Conf + '"') = 0);
    if not ExactArgs then Log('SOKNA_F09_APACHE_CONFIGARGS_NOT_EXACT_LENGTH=' + IntToStr(Length(Args)));
    if not ExactArgs then Exit;
  end;
  if Tail = '-k runservice' then begin
    Result := HasArgs and ExactArgs;
    if Result then Log('SOKNA_F09_APACHE_NATIVE_CONFIGARGS_VERIFIED');
  end else begin
    Result := (Tail = '-k runservice -n soknaapache -f "' + Lowercase(Conf) + '"') or
       ((Pos(' ', Conf) = 0) and (Tail = '-k runservice -n soknaapache -f ' + Lowercase(Conf)));
  end;
end;

function ObserveScmRoot(var Root, Failure: String): Boolean;
var HasApache, HasMaria: Boolean; ApacheImage, MariaImage, ApacheRoot, MariaRoot,
    Conf, Ini: String; LowerApache, LowerMaria: String;
begin
  Result := False;
  Root := '';
  Failure := '';
  HasApache := RegKeyExists(HKLM64, 'SYSTEM\CurrentControlSet\Services\SoknaApache');
  HasMaria := RegKeyExists(HKLM64, 'SYSTEM\CurrentControlSet\Services\SoknaMariaDB');
  if not HasApache and not HasMaria then Exit;
  if not HasApache or not HasMaria then begin Failure := 'SCM_SERVICE_SET_INCOMPLETE'; Exit; end;
  if not RegQueryStringValue(HKLM64, 'SYSTEM\CurrentControlSet\Services\SoknaApache', 'ImagePath', ApacheImage) then begin
    Failure := 'SCM_APACHE_IMAGEPATH_MISSING'; Exit;
  end;
  if not RegQueryStringValue(HKLM64, 'SYSTEM\CurrentControlSet\Services\SoknaMariaDB', 'ImagePath', MariaImage) then begin
    Failure := 'SCM_MARIADB_IMAGEPATH_MISSING'; Exit;
  end;
  if not RootFromServiceImage(ApacheImage, '\Infrastructure\Apache\bin\httpd.exe', ApacheRoot) then begin
    Failure := 'SCM_APACHE_OWNER_UNVERIFIED'; Exit;
  end;
  if not RootFromServiceImage(MariaImage, '\Infrastructure\MariaDB\bin\mysqld.exe', MariaRoot) and
     not RootFromServiceImage(MariaImage, '\Infrastructure\MariaDB\bin\mariadbd.exe', MariaRoot) then begin
    Failure := 'SCM_MARIADB_OWNER_UNVERIFIED'; Exit;
  end;
  if CompareText(RemoveBackslashUnlessRoot(ApacheRoot), RemoveBackslashUnlessRoot(MariaRoot)) <> 0 then begin
    Failure := 'SCM_ROOT_CONFLICT'; Exit;
  end;
  LowerApache := Lowercase(ApacheImage);
  LowerMaria := Lowercase(MariaImage);
  Conf := Lowercase(AddBackslash(ApacheRoot) + 'Infrastructure\Apache\conf\httpd.conf');
  Ini := Lowercase(AddBackslash(ApacheRoot) + 'Data\MariaDB\my.ini');
  if not ApacheConfigOwned(ApacheImage, ApacheRoot) then begin
    Failure := 'SCM_APACHE_CONFIG_OWNER_CONFLICT'; Exit;
  end;
  if (CountOccurrences(LowerMaria, '--defaults-file=') <> 1) or
     (Pos('--defaults-file=', LowerMaria) = 0) or (Pos(Ini, LowerMaria) = 0) or
     (Pos('soknamariadb', LowerMaria) = 0) then begin
    Failure := 'SCM_MARIADB_CONFIG_OWNER_CONFLICT'; Exit;
  end;
  Root := ApacheRoot;
  Log('SOKNA_F09_SCM_SERVICE_ROOT_VERIFIED=' + Root);
  Result := True;
end;

{ The shell is installed separately from the service/data root in standard installs.
  Keep SCM ownership checks and exact helper/lock identity, but resolve the shell
  from the existing registration or an unambiguous exact historical location. }
function ResolveScmShell(const ScmRoot, RegisteredLocation: String; var ShellRoot, Failure: String): Boolean;
var DefaultRoot, Actual: String; ScmHelper, DefaultHelper: Boolean;
begin
  Result := False; ShellRoot := ''; Failure := '';
  DefaultRoot := ExpandConstant('{autopf}\SOKNA Prerequisites');
  ScmHelper := FileExists(AddBackslash(ScmRoot) + 'SoknaPrerequisitesSetup.exe');
  DefaultHelper := FileExists(AddBackslash(DefaultRoot) + 'SoknaPrerequisitesSetup.exe');
  if RegisteredLocation <> '' then begin
    ShellRoot := RegisteredLocation;
    if (CompareText(ShellRoot, ScmRoot) <> 0) and ScmHelper then begin
      Failure := 'SCM_MULTIPLE_HELPER_LOCATIONS'; Exit;
    end;
    if (CompareText(ShellRoot, DefaultRoot) <> 0) and DefaultHelper then begin
      Failure := 'SCM_MULTIPLE_HELPER_LOCATIONS'; Exit;
    end;
  end else begin
    if (CompareText(ScmRoot, DefaultRoot) <> 0) and ScmHelper and DefaultHelper then begin
      Failure := 'SCM_MULTIPLE_HELPER_LOCATIONS'; Exit;
    end;
    if ScmHelper then ShellRoot := ScmRoot
    else if DefaultHelper then ShellRoot := DefaultRoot
    else begin Failure := 'SCM_HELPER_LOCATION_UNRESOLVED'; Exit; end;
  end;
  if not ReadExactVersion(ShellRoot, Actual) then begin
    Failure := 'SCM_SHELL_IDENTITY_UNVERIFIED'; Exit;
  end;
  Log('SOKNA_F09_SCM_ROOT_OBSERVED=' + ScmRoot + ' SHELL_ROOT=' + ShellRoot + ' VERSION=' + Actual);
  Result := True;
end;

function ReadAdmission(var ShellRoot, ScmRoot, Failure: String; var Registered: Boolean; var Previous: String): Boolean;
var ScmFound: Boolean; ShellRootResolved, Actual: String;
begin
  Result := False; ShellRoot := ''; ScmRoot := ''; Failure := ''; Previous := '';
  Registered := RegKeyExists(HKLM64, UninstallKey);
  if RegKeyExists(HKLM32, UninstallKey) then begin Failure := 'UNEXPECTED_32BIT_REGISTRATION'; Exit; end;
  ScmFound := ObserveScmRoot(ScmRoot, Failure);
  if Failure <> '' then Exit;
  if Registered then begin
    RegQueryStringValue(HKLM64, UninstallKey, 'DisplayVersion', Previous);
    RegQueryStringValue(HKLM64, UninstallKey, 'InstallLocation', ShellRoot);
    ShellRoot := RemoveBackslashUnlessRoot(Trim(ShellRoot));
  end;
  if ScmFound then begin
    { Do not alias the output to the const argument in Pascal Script. }
    if not ResolveScmShell(ScmRoot, ShellRoot, ShellRootResolved, Failure) then Exit;
    ShellRoot := ShellRootResolved;
  end else if Registered and (ShellRoot = '') then begin
    ShellRoot := ExpandConstant('{autopf}\SOKNA Prerequisites');
    if not ReadExactVersion(ShellRoot, Actual) then begin Failure := 'LOCATION_UNVERIFIED'; Exit; end;
  end else if ShellRoot = '' then ShellRoot := ExpandConstant('{autopf}\SOKNA Prerequisites');
  Failure := CheckShell(ShellRoot, Previous, Registered);
  Result := Failure = '';
end;

function InitializeSetup(): Boolean;
var Previous, Failure: String; Registered: Boolean;
begin
  DetectedScmRoot := ''; DetectedShellRoot := '';
  Result := ReadAdmission(DetectedShellRoot, DetectedScmRoot, Failure, Registered, Previous);
  if not Result then begin
    Log('SOKNA_F09_ADMISSION_REFUSED=' + Failure);
    SuppressibleMsgBox('هویت یا مسیر نصب موجود احراز نشد. برای جلوگیری از جایگزینی نادرست نصب متوقف شد. کد: ' + Failure, mbCriticalError, MB_OK, IDOK);
    Exit;
  end;
  { A clean install may select a new destination; a verified existing shell may not. }
  if not Registered and (DetectedScmRoot = '') then DetectedShellRoot := '';
end;

function PrepareToInstall(var NeedsRestart: Boolean): String;
var Previous, Failure, ScmRoot, ShellRoot: String; Registered: Boolean;
begin
  Result := '';
  if ExistingHelperOpen() then begin
    Log('SOKNA_SETUP_BLOCKED_HELPER_OPEN_OR_UNVERIFIED');
    Result := 'برنامه آماده‌سازی زیرساخت سکنا را ببندید. اگر عملیاتی در حال انجام است، ابتدا اجازه دهید کامل شود.'; Exit;
  end;
  if not ReadAdmission(ShellRoot, ScmRoot, Failure, Registered, Previous) then begin
    Log('SOKNA_F09_ADMISSION_REFUSED=' + Failure);
    Result := 'هویت نصب موجود احراز نشد. کد: ' + Failure; Exit;
  end;
  if CompareText(ScmRoot, DetectedScmRoot) <> 0 then begin Result := 'هویت سرویس‌ها پس از بررسی تغییر کرده است. کد: SCM_IDENTITY_CHANGED'; Exit; end;
  if DetectedShellRoot <> '' then begin
    if (CompareText(ShellRoot, DetectedShellRoot) <> 0) or (CompareText(ShellRoot, RemoveBackslashUnlessRoot(WizardDirValue)) <> 0) then begin
      Result := 'مسیر برنامه نصب قبلی تغییر کرده است. کد: SHELL_ROOT_CHANGED'; Exit;
    end;
  end else if Registered or (ScmRoot <> '') then begin Result := 'نصب دیگری پس از بررسی شناسایی شد. کد: SHELL_IDENTITY_CHANGED'; Exit; end;
  Failure := CheckShell(WizardDirValue, Previous, Registered);
  if Failure <> '' then begin Log('SOKNA_F09_ADMISSION_REFUSED=' + Failure); Result := 'هویت مقصد احراز نشد. کد: ' + Failure; end;
end;
