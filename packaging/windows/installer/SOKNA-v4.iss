#ifndef SourceRoot
  #error SourceRoot is required
#endif
#ifndef ProductVersion
  #define ProductVersion "0.0.0"
#endif

[Setup]
AppId={{7D6E9D44-9A2B-4D7E-8FB1-53C9375A84F1}
AppName=SOKNA Windows Services
UninstallDisplayName=SOKNA Windows Services
AppVersion={#ProductVersion}
AppVerName=SOKNA Windows Services {#ProductVersion}
VersionInfoVersion={#ProductVersion}
AppPublisher=SOKNA
DefaultDirName={autopf}\SOKNA Windows Services
DefaultGroupName=SOKNA
AllowNoIcons=yes
DisableProgramGroupPage=no
UsePreviousAppDir=yes
UninstallDisplayIcon={app}\Sokna.ico
PrivilegesRequired=admin
ArchitecturesAllowed=x64compatible
ArchitecturesInstallIn64BitMode=x64compatible
MinVersion=10.0
OutputBaseFilename=SOKNA-Windows-Services-Core-{#ProductVersion}
Compression=lzma2/ultra64
SolidCompression=yes
WizardStyle=modern
SetupLogging=yes
UninstallLogging=yes
CloseApplications=no
RestartApplications=no
SetupIconFile={#SourceRoot}\Sokna.ico

; Legacy root entries are retained until their ownership is established by lifecycle repair.
[Files]
Source: "{#SourceRoot}\SoknaSetupHost.exe"; Flags: dontcopy noencryption
Source: "{#SourceRoot}\payload-manifest.json"; Flags: dontcopy noencryption
Source: "{#SourceRoot}\*"; DestDir: "{app}"; Flags: ignoreversion recursesubdirs createallsubdirs

[Tasks]
Name: "startmenuicon"; Description: "ایجاد میانبر در منوی Start"; GroupDescription: "میانبرهای برنامه:"; Flags: checkedonce
Name: "desktopicon"; Description: "ایجاد میانبر روی دسکتاپ"; GroupDescription: "میانبرهای برنامه:"; Flags: unchecked

[Icons]
Name: "{group}\مدیریت سرویس‌های سکنا"; Filename: "{app}\SoknaSetupUi.exe"; IconFilename: "{app}\Sokna.ico"; Tasks: startmenuicon
Name: "{autodesktop}\مدیریت سرویس‌های سکنا"; Filename: "{app}\SoknaSetupUi.exe"; IconFilename: "{app}\Sokna.ico"; Tasks: desktopicon

[Run]
Filename: "{app}\SoknaSetupUi.exe"; Description: "مدیریت سرویس‌های ویندوز سکنا"; Flags: postinstall nowait skipifsilent

[Code]
var
  PreviousInstalledVersion: String;
  InstallModeText: String;
  PreviousVersionComparison: Integer;
  BootstrapTransaction: String;
  AdmittedDataRoot: String;
  RequestedDataRoot: String;

function CompareInstalledToCurrent(const InstalledVersion: String): Integer;
var InstalledPacked, CurrentPacked: Int64;
begin
  Result := 0;
  if not StrToVersion(InstalledVersion, InstalledPacked) then Exit;
  if not StrToVersion('{#ProductVersion}', CurrentPacked) then Exit;
  Result := ComparePackedVersion(InstalledPacked, CurrentPacked);
end;

function ReadNamedParam(const Name: String): String;
var I: Integer; Prefix, Value: String;
begin
  Result := '';
  Prefix := '/' + Name + '=';
  for I := 1 to ParamCount do begin
    Value := ParamStr(I);
    if Pos(Prefix, Value) = 1 then begin Result := Copy(Value, Length(Prefix) + 1, MaxInt); Exit; end;
  end;
end;

function InitializeSetup(): Boolean;
var UninstallKey: String;
begin
  BootstrapTransaction := ReadNamedParam('SOKNA_TX');
  RequestedDataRoot := ReadNamedParam('SOKNA_DATA_ROOT');
  if BootstrapTransaction <> '' then Log('SOKNA_BOOTSTRAP_TRANSACTION=' + BootstrapTransaction);
  PreviousInstalledVersion := ''; PreviousVersionComparison := 0; InstallModeText := 'نصب جدید';
  UninstallKey := 'Software\Microsoft\Windows\CurrentVersion\Uninstall\{7D6E9D44-9A2B-4D7E-8FB1-53C9375A84F1}_is1';
  RegQueryStringValue(HKLM64, UninstallKey, 'DisplayVersion', PreviousInstalledVersion);
  if PreviousInstalledVersion <> '' then begin
    PreviousVersionComparison := CompareInstalledToCurrent(PreviousInstalledVersion);
    if PreviousVersionComparison > 0 then Log('SOKNA_REGISTRY_VERSION_NEWER_HINT_ONLY');
    if PreviousVersionComparison < 0 then InstallModeText := 'آماده‌سازی بسته {#ProductVersion}؛ نسخهٔ عملیاتی در Dashboard بررسی می‌شود' else InstallModeText := 'بررسی اجزای بسته {#ProductVersion}';
  end;
  Log('SOKNA_PREVIOUS_VERSION=' + PreviousInstalledVersion); Log('SOKNA_INSTALL_MODE=' + InstallModeText); Result := True;
end;

function ReadAdmissionFile(const Name: String): String;
var S: AnsiString;
begin
  Result := '';
  if LoadStringFromFile(ExpandConstant('{tmp}\') + Name, S) then Result := Utf8Decode(S);
end;

function InspectInstallation(const Selected, Mode: String): String;
var Code: Integer; Host, Args: String;
begin
  Result := 'بررسی اولیه نصب اجرا نشد؛ هیچ فایلی جایگزین نمی‌شود. گزارش نصب را بررسی کنید.';
  try
    Host := ExpandConstant('{tmp}\SoknaSetupHost.exe');
    if not FileExists(Host) then ExtractTemporaryFile('SoknaSetupHost.exe');
    if not FileExists(ExpandConstant('{tmp}\payload-manifest.json')) then ExtractTemporaryFile('payload-manifest.json');
    DeleteFile(ExpandConstant('{tmp}\sokna-admission.txt'));
    DeleteFile(ExpandConstant('{tmp}\sokna-admission.root'));
    DeleteFile(ExpandConstant('{tmp}\sokna-admission.data'));
    DeleteFile(ExpandConstant('{tmp}\sokna-admission.code'));
    DeleteFile(ExpandConstant('{tmp}\sokna-admission.version'));
    Args := '--inspect-installation "' + Selected + '" ' + Mode;
    if RequestedDataRoot <> '' then Args := Args + ' "' + RequestedDataRoot + '"';
    if Exec(Host, Args, ExpandConstant('{tmp}'), SW_HIDE, ewWaitUntilTerminated, Code) then begin
      Log('SOKNA_INSTALLATION_ADMISSION_EXIT=' + IntToStr(Code));
      if ReadAdmissionFile('sokna-admission.txt') <> '' then begin
        Log(ReadAdmissionFile('sokna-admission.txt'));
        if Code = 0 then begin
          AdmittedDataRoot := ReadAdmissionFile('sokna-admission.data');
          if (AdmittedDataRoot <> '') and (ReadAdmissionFile('sokna-admission.root') <> '') then begin
            Result := '';
            if Mode = 'admit-shell' then PreviousInstalledVersion := ReadAdmissionFile('sokna-admission.version');
          end;
        end else Result := ReadAdmissionFile('sokna-admission.txt');
      end;
    end;
  except
    Log('SOKNA_INSTALLATION_ADMISSION_EXCEPTION');
  end;
end;

procedure InitializeWizard();
begin
  if InspectInstallation(WizardDirValue, 'discover') = '' then
    WizardForm.DirEdit.Text := ReadAdmissionFile('sokna-admission.root');
  WizardForm.Caption := 'سکنا | ' + InstallModeText;
  if PreviousInstalledVersion = '' then begin
    WizardForm.WelcomeLabel1.Caption := 'نصب SOKNA Windows Services {#ProductVersion}';
    WizardForm.WelcomeLabel2.Caption := 'اجزای Runtime، Print و Maintenance سرویس‌های ویندوزی سوکنا نصب می‌شوند.' + #13#10 + #13#10 + 'پس از کپی امن فایل‌ها، Dashboard باز می‌شود و قبل از هر تغییر سرویس، وضعیت هر component را جداگانه بررسی می‌کند.';
  end else if PreviousVersionComparison < 0 then begin
    WizardForm.WelcomeLabel1.Caption := 'به‌روزرسانی سرویس‌های ویندوزی سوکنا';
    WizardForm.WelcomeLabel2.Caption := 'رجیستری ویندوز آخرین بستهٔ کپی‌شده را ' + PreviousInstalledVersion + ' نشان می‌دهد؛ این شماره اثبات نصب موفق نیست.' + #13#10 + #13#10 + 'نسخهٔ عملیاتی و برنامهٔ تغییر هر سرویس در Dashboard از وضعیت قطعی Lifecycle بررسی می‌شود.';
  end else begin
    WizardForm.WelcomeLabel1.Caption := 'بررسی بستهٔ Windows Services {#ProductVersion}';
    WizardForm.WelcomeLabel2.Caption := 'شمارهٔ ثبت‌شده در رجیستری ممکن است متعلق به تلاش نصب ناموفق باشد. Dashboard نسخهٔ قطعی و وضعیت Runtime، Print و Maintenance را مستقلاً بررسی می‌کند.';
  end;
end;

procedure CurPageChanged(CurPageID: Integer);
begin if CurPageID = wpReady then WizardForm.ReadyLabel.Caption := InstallModeText + ':'; end;

procedure CurStepChanged(CurStep: TSetupStep);
var MarkerDir, MarkerPath, TxPath: String;
begin
  if CurStep = ssPostInstall then begin
    if AdmittedDataRoot = '' then Exit;
    if not RegWriteStringValue(HKLM64, 'Software\Microsoft\Windows\CurrentVersion\Uninstall\{7D6E9D44-9A2B-4D7E-8FB1-53C9375A84F1}_is1', 'SoknaDataRoot', AdmittedDataRoot) then Log('SOKNA_DATA_HINT_WRITE_FAILED');
    MarkerDir := AdmittedDataRoot + '\setup'; ForceDirectories(MarkerDir);
    MarkerPath := MarkerDir + '\previous-windows-services-version.txt';
    if PreviousInstalledVersion <> '' then SaveStringToFile(MarkerPath, PreviousInstalledVersion, False);
    if BootstrapTransaction <> '' then begin TxPath := MarkerDir + '\last-bootstrap-transaction.txt'; SaveStringToFile(TxPath, BootstrapTransaction, False); end;
  end;
end;


function ExistingServicesSetupOpen(): Boolean;
var Locator, Services, Processes: Variant;
begin
  Result := True;
  try
    Locator := CreateOleObject('WbemScripting.SWbemLocator');
    Services := Locator.ConnectServer('.', 'root\cimv2');
    Processes := Services.ExecQuery('SELECT ProcessId FROM Win32_Process WHERE Name = ''SoknaSetupUi.exe'' OR Name = ''SoknaSetupHost.exe''');
    Result := Processes.Count > 0;
  except
    Log('SOKNA_SETUP_PROCESS_CHECK_UNAVAILABLE');
  end;
end;

function PrepareToInstall(var NeedsRestart: Boolean): String;
var Chosen, AdmissionCode, Host, RepairCommand, RepairMessage: String; Code: Integer;
begin
  Result := '';
  if ExistingServicesSetupOpen() then begin
    Log('SOKNA_SETUP_BLOCKED_DASHBOARD_OPEN_OR_UNVERIFIED');
    Result := 'پنجره مدیریت سرویس‌های ویندوز سکنا را ببندید و سپس دوباره نصب را اجرا کنید. اگر عملیاتی در حال اجراست ابتدا اجازه دهید کامل شود.';
    Exit;
  end;
  AdmittedDataRoot := '';
  Result := InspectInstallation(WizardDirValue, 'admit-shell');
  AdmissionCode := ReadAdmissionFile('sokna-admission.code');
  if (Result <> '') and ((AdmissionCode = 'INSTALL_STATE_RECOVERABLE') or (AdmissionCode = 'INSTALL_COMMIT_RECONCILABLE') or (AdmissionCode = 'INSTALL_INITIAL_ROLLBACK_AVAILABLE') or (AdmissionCode = 'INSTALL_RETAINED_RUNTIME_ROLLBACK_AVAILABLE') or (AdmissionCode = 'INSTALL_RETAINED_PRINT_ROLLBACK_AVAILABLE') or (AdmissionCode = 'INSTALL_RETAINED_PRINT_FORWARD_AVAILABLE') or (AdmissionCode = 'INSTALL_RETAINED_MAINTENANCE_ROLLBACK_AVAILABLE') or (AdmissionCode = 'INSTALL_RETAINED_MAINTENANCE_FORWARD_AVAILABLE')) and not WizardSilent then begin
    if AdmissionCode = 'INSTALL_RETAINED_MAINTENANCE_FORWARD_AVAILABLE' then begin
      RepairCommand := '--reconcile-install-commit';
      RepairMessage := 'نسخه جدید Maintenance و Update Engine احراز شده است. فقط ادامه رو به جلو مجاز است؛ عامل چاپ و اطلاعات حفظ می‌شوند. ادامه می‌دهید؟';
    end else if AdmissionCode = 'INSTALL_RETAINED_MAINTENANCE_ROLLBACK_AVAILABLE' then begin
      RepairCommand := '--rollback-interrupted-initial-install';
      RepairMessage := 'فقط Maintenance نیمه‌تمام از شواهد همان تراکنش بازیابی می‌شود؛ عامل چاپ و صف آن حفظ می‌شوند. ادامه می‌دهید؟';
    end else if AdmissionCode = 'INSTALL_RETAINED_PRINT_FORWARD_AVAILABLE' then begin
      RepairCommand := '--reconcile-install-commit';
      RepairMessage := 'عامل چاپ جدید فعال و احراز شده است. نسخه قبلی بازگردانده نمی‌شود. پس از تأیید مرحله تکمیل‌شده، ارتقای سایر اجزا ادامه پیدا می‌کند. اطلاعات و صف چاپ تغییر نمی‌کنند. ادامه می‌دهید؟';
    end else if AdmissionCode = 'INSTALL_RETAINED_PRINT_ROLLBACK_AVAILABLE' then begin
      RepairCommand := '--rollback-interrupted-initial-install';
      RepairMessage := 'نسخه قبلی عامل چاپ و وضعیت سرویس از شواهد همین تراکنش بازیابی می‌شوند. صف چاپ و اتصال قبلی حفظ می‌شوند. ادامه می‌دهید؟';
    end else if AdmissionCode = 'INSTALL_RETAINED_RUNTIME_ROLLBACK_AVAILABLE' then begin
      RepairCommand := '--rollback-interrupted-initial-install';
      RepairMessage := 'نسخه قبلی Runtime و وضعیت سرویس از شواهد همین تراکنش بازیابی می‌شوند. داده‌ها و اتصال قبلی حفظ می‌شوند. ادامه می‌دهید؟';
    end else if AdmissionCode = 'INSTALL_INITIAL_ROLLBACK_AVAILABLE' then begin
      RepairCommand := '--rollback-interrupted-initial-install';
      RepairMessage := 'فقط اجزای ایجادشده در نصب اولیه نیمه‌تمام پس از احراز دقیق بازگردانده می‌شوند. پوشه داده و اطلاعات قبلی حذف نمی‌شوند. ادامه می‌دهید؟';
    end else if AdmissionCode = 'INSTALL_COMMIT_RECONCILABLE' then begin
      RepairCommand := '--reconcile-install-commit';
      RepairMessage := 'اجزا نصب شده‌اند و نتیجه آن‌ها احراز شده است. فقط تأیید نهایی همان تراکنش ثبت می‌شود. ادامه می‌دهید؟';
    end else begin
      RepairCommand := '--restore-install-state';
      RepairMessage := 'نشانگر نصب از شواهد معتبر قابل بازگردانی است. در نصب متصل، اعتبار اتصال نیز بررسی می‌شود. فقط همان اطلاعات نصب بازیابی می‌شود؛ سرویس یا داده‌ای جایگزین نمی‌شود. ادامه می‌دهید؟';
    end;
    if MsgBox(RepairMessage, mbConfirmation, MB_YESNO or MB_DEFBUTTON2) = IDYES then begin
      Host := ExpandConstant('{tmp}\SoknaSetupHost.exe');
      if Exec(Host, RepairCommand + ' "' + WizardDirValue + '"', ExpandConstant('{tmp}'), SW_HIDE, ewWaitUntilTerminated, Code) and (Code = 0) then
        Result := InspectInstallation(WizardDirValue, 'admit-shell')
      else Result := 'بازیابی تراکنش کامل احراز نشد؛ نصب مجدد آغاز نمی‌شود. گزارش نصب را نگه دارید.';
      AdmissionCode := ReadAdmissionFile('sokna-admission.code');
    end;
  end;
  if (Result <> '') and not WizardSilent and ((AdmissionCode = 'INSTALL_STATE_MISSING_WITH_EVIDENCE') or (AdmissionCode = 'INSTALL_SELECTED_DATA_UNVERIFIED')) then begin
    Chosen := RequestedDataRoot;
    if BrowseForFolder('پوشه داده نصب قبلی را انتخاب کنید؛ اطلاعات اتصال باید در آن موجود باشد.', Chosen, False) then begin
      RequestedDataRoot := Chosen;
      Result := InspectInstallation(WizardDirValue, 'admit-shell');
    end;
  end;
end;
