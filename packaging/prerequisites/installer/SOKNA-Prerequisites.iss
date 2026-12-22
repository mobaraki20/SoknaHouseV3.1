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
  DetectedScmRoot, DetectedShellRoot, RecoveryShellRoot: String;
  ObservedApacheRoot, ObservedMariaRoot, ShellEvidence: String;
  VerifiedLegacyQaLabel: Boolean;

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
  Result := False; ShellEvidence := ''; VerifiedLegacyQaLabel := False;
  if not LocalShellPath(Location) then begin ShellEvidence := 'مسیر معتبر نیست'; Log('SOKNA_SHELL_PATH_UNVERIFIED'); Exit; end;
  Helper := AddBackslash(Location) + 'SoknaPrerequisitesSetup.exe';
  Lock := AddBackslash(Location) + 'release-lock.json';
  if not FileExists(Helper) then begin ShellEvidence := 'فایل SoknaPrerequisitesSetup.exe پیدا نشد'; Log('SOKNA_SHELL_HELPER_MISSING'); Exit; end;
  if not FileExists(Lock) then begin ShellEvidence := 'فایل release-lock.json پیدا نشد'; Log('SOKNA_SHELL_LOCK_MISSING'); Exit; end;
  if not LocalShellPath(Helper) or not LocalShellPath(Lock) then Exit;
  try
    LockDigest := GetSHA256OfFile(Lock);
    Digest := GetSHA256OfFile(Helper);
    { Original 1.0.22 stable and field QA1: identity readback from exact historical installers. }
    if ((CompareText(Digest, '4212f12621044139c702f46750659c469eb9846d12e2da838e93c3413a6c6139') = 0) or
        (CompareText(Digest, '1853c6cba2ca6e12fa48e2deaa6612804babb15ccbcaeca34c0fbc090e698d6a') = 0)) and
        (CompareText(LockDigest, 'd911181a462629459fe9941ae38ff652ac8d4be520185c257b4a68c984738d3b') = 0) then Actual := '1.0.22'
    else if (CompareText(Digest, 'c9119b1d48fcee3cf4cfead0b4a21e0dcffbd3ed4745c9435ee7363391c7ba00') = 0) and (CompareText(LockDigest, 'd911181a462629459fe9941ae38ff652ac8d4be520185c257b4a68c984738d3b') = 0) then Actual := '1.0.23'
    else if (CompareText(Digest, 'cac4fd52e70df696453f3ce2520d2da0dfbf395cf9411698765a278e584728dd') = 0) and (CompareText(LockDigest, 'd911181a462629459fe9941ae38ff652ac8d4be520185c257b4a68c984738d3b') = 0) then Actual := '1.0.24'
    else if (CompareText(Digest, '452cd175b17c4c648515323f1cd5721326545573acde27203638ce8fa5966ee0') = 0) and (CompareText(LockDigest, 'd911181a462629459fe9941ae38ff652ac8d4be520185c257b4a68c984738d3b') = 0) then Actual := '1.0.25'
    else if (CompareText(Digest, '{#Known1026HelperSha256}') = 0) and (CompareText(LockDigest, OriginalLockHash) = 0) then Actual := '1.0.26'
    else if (CompareText(Digest, 'ec4fde9714ec6844a85c2d84a340e2f77c58839851090c78e2429688ff733f24') = 0) and (CompareText(LockDigest, OriginalLockHash) = 0) then Actual := '1.0.27'
    { Two exact previously observed 1.0.28 variants, not a version-label trust shortcut. }
    else if ((CompareText(Digest, '072e0d6df0525ea62f6fe6ede01b9f25e5db89a2f77e6426725908b0db1bc3cf') = 0) or
             (CompareText(Digest, '5083e9d8400ef9d4e5658fba06f0e71272e781da95b6a55d77c104cb383c580f') = 0)) and
             (CompareText(LockDigest, 'd710676304b95094af6d45ad651fd04460437abd5dcf48485eb90da8869dad7d') = 0) then Actual := '1.0.28'
    else if (CompareText(Digest, 'ee951dc20a29b752bc50417088752ecd32746b5c186db6a49ccb250d79f222bb') = 0) and
             (CompareText(LockDigest, 'd710676304b95094af6d45ad651fd04460437abd5dcf48485eb90da8869dad7d') = 0) then Actual := '1.0.29'
    else if (CompareText(Digest, '2df392c78e0d50a62f75f3ec81da3b3d38b580d03bf232aa6f77aa1f076b38b9') = 0) and
             (CompareText(LockDigest, '59ed1ba9e83023ff0ddba0ba2cbe17dd644d91fa2f74f1927618a5d465984229') = 0) then Actual := '1.0.30'
    else if (CompareText(Digest, '4817ecaf91304732e87e2a7c3558a5c2dcb1b581923d9beec7b950d5c7d6d1b6') = 0) and
             (CompareText(LockDigest, '59ed1ba9e83023ff0ddba0ba2cbe17dd644d91fa2f74f1927618a5d465984229') = 0) then Actual := '1.0.31'
    else if (CompareText(Digest, '{#CurrentHelperSha256}') = 0) and (CompareText(LockDigest, '{#CurrentLockSha256}') = 0) then Actual := '{#ProductVersion}'
    else begin ShellEvidence := 'هش فایل اجرایی و قفل نسخه در فهرست معتبر نیست'; Log('SOKNA_SHELL_HASH_PAIR_UNKNOWN'); Exit; end;
    if not GetVersionNumbersString(Helper, Fv) then begin ShellEvidence := 'نسخه فایل اجرایی خوانده نشد'; Log('SOKNA_SHELL_FILE_VERSION_UNREADABLE'); Exit; end;
    if not StrictVersion(Fv, Packed) or not StrictVersion(Actual, Expected) then Exit;
    Result := ComparePackedVersion(Packed, Expected) = 0;
    VerifiedLegacyQaLabel := Result and
      (CompareText(Digest, '1853c6cba2ca6e12fa48e2deaa6612804babb15ccbcaeca34c0fbc090e698d6a') = 0) and
      (CompareText(LockDigest, 'd911181a462629459fe9941ae38ff652ac8d4be520185c257b4a68c984738d3b') = 0);
    if Result then ShellEvidence := 'نسخه معتبر: ' + Actual
    else begin ShellEvidence := 'نسخه فایل با هویت معتبر یکسان نیست: ' + Fv; Log('SOKNA_SHELL_FILE_VERSION_CONFLICT'); end;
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
    if (Trim(Previous) <> '') and (CompareText(Trim(Previous), Actual + ' (x64)') <> 0) and
       not (VerifiedLegacyQaLabel and (CompareText(Trim(Previous), '1.0.22-qa.1') = 0)) then begin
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
  ObservedApacheRoot := ApacheRoot; ObservedMariaRoot := MariaRoot;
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
    else if RecoveryShellRoot <> '' then ShellRoot := RecoveryShellRoot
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
  ObservedApacheRoot := ''; ObservedMariaRoot := ''; ShellEvidence := '';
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
    if not ResolveScmShell(ScmRoot, ShellRoot, ShellRootResolved, Failure) then begin ShellRoot := ShellRootResolved; Exit; end;
    ShellRoot := ShellRootResolved;
  end else if Registered and (ShellRoot = '') then begin
    ShellRoot := ExpandConstant('{autopf}\SOKNA Prerequisites');
    if not ReadExactVersion(ShellRoot, Actual) then begin Failure := 'LOCATION_UNVERIFIED'; Exit; end;
  end else if ShellRoot = '' then ShellRoot := ExpandConstant('{autopf}\SOKNA Prerequisites');
  Failure := CheckShell(ShellRoot, Previous, Registered);
  Result := Failure = '';
end;

function FailureAdvice(const Failure: String): String;
begin
  Result := 'علت توقف در گزارش مشخص شده است. پیش از هر تغییر در نصب موجود، گزارش را بررسی کنید.';
  if Failure = 'SCM_SERVICE_SET_INCOMPLETE' then Result := 'فقط یکی از سرویس‌های Apache و MariaDB سکنا شناسایی شد.' + #13#10 + 'راهکار: نصب جدید انجام ندهید. اگر زیرساخت و داده قبلی باقی مانده‌اند، از مسیر تعمیر یا بازیابی استاندارد برنامه موجود استفاده کنید؛ اگر برنامه باز نمی‌شود، گزارش تشخیصی را ارسال کنید.'
  else if Failure = 'SCM_APACHE_IMAGEPATH_MISSING' then Result := 'مسیر ثبت‌شده سرویس Apache قابل خواندن نیست.' + #13#10 + 'راهکار: از حذف یا ثبت دستی سرویس خودداری کنید؛ گزارش را برای بررسی مسیر تعمیر ارسال کنید.'
  else if Failure = 'SCM_MARIADB_IMAGEPATH_MISSING' then Result := 'مسیر ثبت‌شده سرویس MariaDB قابل خواندن نیست.' + #13#10 + 'راهکار: از تغییر سرویس یا پوشه داده خودداری کنید؛ گزارش را برای بررسی بازیابی ارسال کنید.'
  else if Failure = 'SCM_APACHE_OWNER_UNVERIFIED' then Result := 'مسیر اجرایی Apache با ساختار معتبر سکنا تطبیق ندارد.' + #13#10 + 'راهکار: اگر پوشه جابه‌جا شده، مسیر قبلی و گزارش را بررسی کنید؛ نصب جدید یا کپی دستی فایل‌ها انجام ندهید.'
  else if Failure = 'SCM_MARIADB_OWNER_UNVERIFIED' then Result := 'مسیر اجرایی MariaDB با ساختار معتبر سکنا تطبیق ندارد.' + #13#10 + 'راهکار: پوشه داده را دست نزنید؛ مسیر واقعی را با گزارش تشخیصی بررسی کنید.'
  else if Failure = 'SCM_ROOT_CONFLICT' then Result := 'Apache و MariaDB به دو ریشه متفاوت اشاره می‌کنند.' + #13#10 + 'راهکار: هیچ‌کدام را حذف یا جابه‌جا نکنید. ابتدا مالکیت و مسیر واقعی هر دو سرویس از گزارش بررسی شود.'
  else if Failure = 'SCM_APACHE_CONFIG_OWNER_CONFLICT' then Result := 'فایل تنظیم فعال Apache به مسیر معتبر آن تطبیق داده نشد.' + #13#10 + 'راهکار: گزارش مسیر سرویس را بررسی کنید؛ تنظیم فعال Apache را دستی تغییر ندهید.'
  else if Failure = 'SCM_MARIADB_CONFIG_OWNER_CONFLICT' then Result := 'مسیر تنظیم فعال MariaDB با ریشه سرویس تطبیق ندارد.' + #13#10 + 'راهکار: گزارش را برای بررسی تعمیر یا بازیابی ارسال کنید؛ فایل my.ini یا Data را تغییر ندهید.'
  else if Failure = 'SCM_MULTIPLE_HELPER_LOCATIONS' then Result := 'بیش از یک محل برای برنامه Prerequisites پیدا شد.' + #13#10 + 'راهکار: از حذف هیچ‌کدام خودداری کنید. مسیرهای گزارش باید با نصب فعال تطبیق داده شوند.'
  else if Failure = 'SCM_HELPER_LOCATION_UNRESOLVED' then Result := 'سرویس‌ها شناسایی شدند، اما پوشه برنامه Prerequisites پیدا نشد.' + #13#10 + 'راهکار: اگر محل قبلی برنامه را می‌دانید، در اجرای عادی پوشه آن را انتخاب کنید. اگر پیدا نشد، گزارش تشخیصی را ارسال کنید.'
  else if Failure = 'SCM_SHELL_IDENTITY_UNVERIFIED' then Result := 'فایل برنامه یا مشخصات نسخه آن قابل احراز نیست.' + #13#10 + 'راهکار: از جایگزینی فایل‌ها خودداری کنید. اگر نسخه اصلی را دارید، ابتدا هویت آن با گزارش تطبیق داده شود؛ سپس مسیر تعمیر معتبر مشخص می‌شود.'
  else if Failure = 'TARGET_VERSION_INVALID' then Result := 'نسخه خود نصاب معتبر نیست.' + #13#10 + 'راهکار: از نسخه رسمی صحیح استفاده کنید؛ نصب فعلی را تغییر ندهید.'
  else if Failure = 'LOCATION_UNVERIFIED' then Result := 'محل برنامه نصب موجود معتبر یا قابل خواندن نیست.' + #13#10 + 'راهکار: دسترسی به درایو و پوشه قبلی را بررسی کنید؛ گزارش را برای تشخیص مسیر ارسال کنید.'
  else if Failure = 'DOWNGRADE_REGISTRY' then Result := 'نسخه ثبت‌شده جدیدتر از این نصاب است.' + #13#10 + 'راهکار: این نسخه را نصب نکنید؛ از همان نسخه موجود یا نسخه رسمی جدیدتر استفاده کنید.'
  else if Failure = 'DOWNGRADE_FILE' then Result := 'نسخه فایل برنامه موجود جدیدتر از نصاب است.' + #13#10 + 'راهکار: نسخه فعلی را حفظ کنید و از نصاب هم‌نسخه یا جدیدتر استفاده کنید.'
  else if Failure = 'HELPER_PATH_UNVERIFIED' then Result := 'مسیر فایل اجرایی برنامه قابل اعتماد نیست.' + #13#10 + 'راهکار: از انتقال یا تغییر دستی فایل خودداری کنید؛ مسیرهای گزارش را بررسی کنید.'
  else if Failure = 'HELPER_VERSION_UNKNOWN' then Result := 'نسخه فایل اجرایی برنامه قابل خواندن نیست.' + #13#10 + 'راهکار: فایل اصلی نصب قبلی و گزارش را برای بررسی تعمیر نگه دارید.'
  else if Failure = 'VERSION_CONFLICT' then Result := 'نسخه فایل اجرایی و نسخه ثبت‌شده در Windows یکسان نیستند.' + #13#10 + 'راهکار: گزارش را برای تشخیص نسخه واقعی ارسال کنید؛ رجیستری را دستی تغییر ندهید.'
  else if Failure = 'UNREGISTERED_HELPER_UNVERIFIED' then Result := 'برنامه‌ای بدون ثبت معتبر نصب پیدا شد که هویت آن تأیید نشد.' + #13#10 + 'راهکار: فایل اصلی و گزارش را نگه دارید؛ نصب موازی انجام ندهید.'
  else if Failure = 'UNKNOWN_REGISTERED_VERSION' then Result := 'نسخه نصب ثبت‌شده از منابع موجود قابل احراز نیست.' + #13#10 + 'راهکار: گزارش و نسخه نصاب قبلی را برای تشخیص مسیر تعمیر نگه دارید.'
  else if Failure = 'UNKNOWN_REGISTERED_LABEL' then Result := 'برچسب نسخه ثبت‌شده با فایل معتبر برنامه ناسازگار است.' + #13#10 + 'راهکار: گزارش را برای تشخیص ناسازگاری ارسال کنید؛ برچسب نسخه را دستی تغییر ندهید.'
  else if Failure = 'UNREGISTERED_NONEMPTY_DIRECTORY' then Result := 'پوشه مقصد خالی نیست و نصب معتبر در آن احراز نشد.' + #13#10 + 'راهکار: برای نصب واقعاً جدید، پوشه خالی دیگری انتخاب کنید؛ اگر این پوشه نصب قبلی است، گزارش را بررسی کنید و فایل‌ها را حذف نکنید.'
  else if Failure = 'UNEXPECTED_32BIT_REGISTRATION' then Result := 'ثبت ۳۲ بیتی دیگری برای این برنامه پیدا شد.' + #13#10 + 'راهکار: ابتدا هویت و نسخه هر ثبت با گزارش مشخص شود؛ ثبت‌ها را حذف نکنید.'
  else if Failure = 'SCM_IDENTITY_CHANGED' then Result := 'مسیر سرویس‌ها پس از پیش‌بررسی تغییر کرده است.' + #13#10 + 'راهکار: عملیات دیگر نصب یا تعمیر را کامل کنید و نصاب را مجدداً باز کنید.'
  else if Failure = 'SHELL_ROOT_CHANGED' then Result := 'مسیر برنامه پس از پیش‌بررسی تغییر کرده است.' + #13#10 + 'راهکار: نصاب را ببندید و پس از پایان عملیات دیگر، دوباره اجرا کنید.'
  else if Failure = 'SHELL_IDENTITY_CHANGED' then Result := 'نصب دیگری در فاصله پیش‌بررسی و اجرا شناسایی شد.' + #13#10 + 'راهکار: نصب موازی را ادامه ندهید؛ نصاب را پس از پایان عملیات دیگر دوباره باز کنید.'
  else if Failure = 'HELPER_BUSY' then Result := 'برنامه آماده‌سازی زیرساخت باز است یا وضعیت آن قابل احراز نیست.' + #13#10 + 'راهکار: اگر عملیاتی در جریان است اجازه دهید تمام شود؛ سپس برنامه را عادی ببندید و دوباره تلاش کنید. در صورت تکرار، گزارش را بررسی کنید.';
end;

function AdmissionMessage(const Failure, ShellRoot, ScmRoot, Previous: String): String;
var Items: TArrayOfString; ReportDir, ReportPath, Evidence: String; Saved: Boolean;
begin
  Evidence := 'مسیر برنامه: ' + ShellRoot + #13#10 + 'ریشه سرویس‌ها: ' + ScmRoot + #13#10 + 'نسخه ثبت‌شده: ' + Previous;
  if ObservedApacheRoot <> '' then Evidence := Evidence + #13#10 + 'مسیر Apache: ' + ObservedApacheRoot;
  if ObservedMariaRoot <> '' then Evidence := Evidence + #13#10 + 'مسیر MariaDB: ' + ObservedMariaRoot;
  if ShellEvidence <> '' then Evidence := Evidence + #13#10 + 'شاهد هویت: ' + ShellEvidence;
  Result := FailureAdvice(Failure) + #13#10#13#10 + Evidence + #13#10 + 'کد پشتیبانی: ' + Failure;
  Log('SOKNA_F09_ADMISSION_REFUSED=' + Failure);
  Log('SOKNA_F09_DIAGNOSTIC_SHELL=' + ShellRoot + ' SCM=' + ScmRoot + ' VERSION=' + Previous + ' EVIDENCE=' + ShellEvidence);
  Saved := False;
  try
    ReportDir := ExpandConstant('{localappdata}\SOKNA\Prerequisites\Diagnostics');
    ReportPath := AddBackslash(ReportDir) + 'Setup-' + GetDateTimeString('yyyymmdd-hhnnss', '-', ':') + '.txt';
    SetArrayLength(Items, 4);
    Items[0] := 'SOKNA Prerequisites {#ProductVersion} - preflight only';
    Items[1] := Failure;
    Items[2] := Result;
    Items[3] := 'No service command arguments, configuration contents, passwords or database records collected.';
    if ForceDirectories(ReportDir) then Saved := SaveStringsToUTF8File(ReportPath, Items, False);
  except
    Log('SOKNA_F09_DIAGNOSTIC_WRITE_FAILED');
  end;
  if Saved then begin
    Log('SOKNA_F09_DIAGNOSTIC_REPORT=' + ReportPath);
    Result := Result + #13#10#13#10 + 'گزارش تشخیصی: ' + ReportPath;
  end else Result := Result + #13#10#13#10 + 'گزارش جداگانه ذخیره نشد؛ کد پشتیبانی و تصویر را نگه دارید.';
end;

function InitializeSetup(): Boolean;
var Previous, Failure, SelectedFolder: String; Registered: Boolean;
begin
  DetectedScmRoot := ''; DetectedShellRoot := ''; RecoveryShellRoot := '';
  Result := ReadAdmission(DetectedShellRoot, DetectedScmRoot, Failure, Registered, Previous);
  if not Result and (Failure = 'SCM_HELPER_LOCATION_UNRESOLVED') and not WizardSilent then begin
    SelectedFolder := ExpandConstant('{autopf}');
    if BrowseForFolder('پوشه برنامه Prerequisites نصب قبلی را انتخاب کنید؛ پوشه داده را انتخاب نکنید.', SelectedFolder, False) then begin
      RecoveryShellRoot := RemoveBackslashUnlessRoot(SelectedFolder);
      Result := ReadAdmission(DetectedShellRoot, DetectedScmRoot, Failure, Registered, Previous);
    end;
  end;
  if not Result then begin
    SuppressibleMsgBox(AdmissionMessage(Failure, DetectedShellRoot, DetectedScmRoot, Previous), mbCriticalError, MB_OK, IDOK);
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
    Result := AdmissionMessage('HELPER_BUSY', DetectedShellRoot, DetectedScmRoot, ''); Exit;
  end;
  if not ReadAdmission(ShellRoot, ScmRoot, Failure, Registered, Previous) then begin
    Result := AdmissionMessage(Failure, ShellRoot, ScmRoot, Previous); Exit;
  end;
  if CompareText(ScmRoot, DetectedScmRoot) <> 0 then begin Result := AdmissionMessage('SCM_IDENTITY_CHANGED', ShellRoot, ScmRoot, Previous); Exit; end;
  if DetectedShellRoot <> '' then begin
    if (CompareText(ShellRoot, DetectedShellRoot) <> 0) or (CompareText(ShellRoot, RemoveBackslashUnlessRoot(WizardDirValue)) <> 0) then begin
      Result := AdmissionMessage('SHELL_ROOT_CHANGED', ShellRoot, ScmRoot, Previous); Exit;
    end;
  end else if Registered or (ScmRoot <> '') then begin Result := AdmissionMessage('SHELL_IDENTITY_CHANGED', ShellRoot, ScmRoot, Previous); Exit; end;
  Failure := CheckShell(WizardDirValue, Previous, Registered);
  if Failure <> '' then Result := AdmissionMessage(Failure, WizardDirValue, ScmRoot, Previous);
end;
