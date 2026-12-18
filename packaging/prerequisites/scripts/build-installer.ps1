param(
  [string]$RepoRoot=(Resolve-Path (Join-Path $PSScriptRoot '..\..\..')).Path,
  [string]$OutputRoot='',
  [string]$IsccExe='',
  [string]$Known1026HelperSha256='15c16bd1f79950bed0b2f015660af7206010f698553e283aa32cc7d3a4811902'
)
$ErrorActionPreference='Stop'
$version=(Get-Content (Join-Path $RepoRoot 'packaging\prerequisites\VERSION.txt') -Raw).Trim()
if($version -notmatch '^\d+\.\d+\.\d+$'){throw 'Unsupported prerequisite setup version'}
if(-not $OutputRoot){$OutputRoot=Join-Path $RepoRoot 'packaging\prerequisites\out'}
$publish=Join-Path $OutputRoot 'publish'
$installerOut=Join-Path $OutputRoot 'installer'
if(Test-Path $OutputRoot){Remove-Item $OutputRoot -Recurse -Force}
New-Item -ItemType Directory -Path $publish,$installerOut -Force|Out-Null

if($Known1026HelperSha256.ToLowerInvariant()-cne'15c16bd1f79950bed0b2f015660af7206010f698553e283aa32cc7d3a4811902'){throw 'Known 1.0.26 helper identity mismatch.'}
dotnet publish (Join-Path $RepoRoot 'packaging\prerequisites\setup-ui\Sokna.Prerequisites.Setup.csproj') -c Release -o $publish "-p:Version=$version" "-p:AssemblyVersion=$version.0" "-p:FileVersion=$version.0"
if($LASTEXITCODE -ne 0){throw 'Prerequisites Setup UI publish failed.'}
$lockedInput=Join-Path $RepoRoot 'packaging\prerequisites\inputs\release-lock.json'
$publishedLock=Join-Path $publish 'release-lock.json'
if(!(Test-Path -LiteralPath $publishedLock -PathType Leaf)){throw 'Published prerequisite lock missing.'}
if((Get-FileHash -LiteralPath $lockedInput -Algorithm SHA256).Hash -cne (Get-FileHash -LiteralPath $publishedLock -Algorithm SHA256).Hash){throw 'Published prerequisite lock differs from dedicated input.'}

if(-not $IsccExe){
  $candidates=@("${env:ProgramFiles(x86)}\Inno Setup 6\ISCC.exe","$env:ProgramFiles\Inno Setup 6\ISCC.exe")
  $IsccExe=$candidates|Where-Object{$_ -and (Test-Path -LiteralPath $_ -PathType Leaf)}|Select-Object -First 1
}
if(-not $IsccExe){throw 'Inno Setup 6 ISCC.exe was not found.'}
$iss=Join-Path $RepoRoot 'packaging\prerequisites\installer\SOKNA-Prerequisites.iss'
$currentHelperSha=(Get-FileHash (Join-Path $publish 'SoknaPrerequisitesSetup.exe')).Hash.ToLowerInvariant()
$currentLockSha=(Get-FileHash $publishedLock -Algorithm SHA256).Hash.ToLowerInvariant()
& $IsccExe "/DCurrentLockSha256=$currentLockSha" "/DSourceRoot=$publish" "/DProductVersion=$version" "/DKnown1026HelperSha256=$Known1026HelperSha256" "/DCurrentHelperSha256=$currentHelperSha" "/O$installerOut" $iss
if($LASTEXITCODE -ne 0){throw 'Prerequisites installer build failed.'}
$setup=Get-ChildItem $installerOut -Filter "SOKNA-Prerequisites-Setup-$version.exe" -File|Select-Object -First 1
if(-not $setup){throw 'Prerequisites Setup.exe was not produced.'}
[ordered]@{
 format='sokna-prerequisites-artifact-v1'
 schema_version=1
 version=$version
 file=$setup.Name
 sha256=(Get-FileHash $setup.FullName -Algorithm SHA256).Hash.ToLowerInvariant()
}|ConvertTo-Json|Set-Content (Join-Path $installerOut 'artifact-index.json') -Encoding UTF8
Write-Host "SOKNA Prerequisites installer build complete: $($setup.FullName)"
