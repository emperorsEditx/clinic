<#
.SYNOPSIS
Builds dist\ClinicMS-<version>.exe, the portable desktop launcher. See docs/LAUNCHER.md.

.EXAMPLE
composer launcher:build

.EXAMPLE
powershell -NoProfile -ExecutionPolicy Bypass -File scripts\build-launcher.ps1 -Version 1.2.0 -Download
#>
[CmdletBinding()]
param(
    # Default: NATIVEPHP_APP_VERSION (environment, then .env), then 1.0.0. Same source as the NativePHP build.
    [string]$Version = '',
    # Allow the pinned FrankenPHP archive to be downloaded when it is not in build\launcher\cache yet.
    [switch]$Download,
    # go.exe to use. Default: go on PATH, then build\launcher\go\bin\go.exe.
    [string]$Go = '',
    # Folder that holds the Visual C++ runtime DLLs copied next to frankenphp.exe.
    [string]$VcRuntimeDir = (Join-Path $env:SystemRoot 'System32'),
    # Code signing is skipped unless one of these is given: the thumbprint of a certificate from a CA, or the two
    # files of Azure Artifact Signing (Azure.CodeSigning.Dlib.dll, x64, and metadata.json). Both need signtool.exe.
    [string]$SignThumbprint = $env:CLINIC_SIGN_THUMBPRINT,
    [string]$SignDlib = $env:CLINIC_SIGN_DLIB,
    [string]$SignMetadata = $env:CLINIC_SIGN_METADATA,
    [string]$SignTool = 'signtool.exe',
    # Default: DigiCert for a thumbprint, Microsoft for Artifact Signing.
    [string]$TimestampUrl = '',
    # Stop after the app folder is staged; needs neither Go nor FrankenPHP.
    [switch]$StageOnly
)

Set-StrictMode -Version 2
$ErrorActionPreference = 'Stop'
$ProgressPreference = 'SilentlyContinue'

# ---- Pinned downloads. Change the version, URL, size and checksum together.
$Franken = @{
    Version = '1.13.6'
    Url     = 'https://github.com/php/frankenphp/releases/download/v1.13.6/frankenphp-windows-x86_64.zip'
    Size    = 61121660
    Sha256  = '076c319a28b37a428b9c757ffa11b98dfc6ede42ec064c61629d279a2a9e5ad9'
}

# Keep in step with phpExtensions in launcher/config.go. php_opcache.dll is optional: PHP 8.5 has it built in.
$Extensions = 'curl', 'fileinfo', 'gd', 'intl', 'mbstring', 'openssl', 'pdo_sqlite', 'sqlite3', 'zip'
$OptionalExtensions = @('opcache')
$VcRuntime = 'vcruntime140.dll', 'vcruntime140_1.dll', 'msvcp140.dll'

# Only tracked files below these names are staged, so ignored files (.env, databases, uploads, logs) cannot be.
$StageNames = 'app', 'artisan', 'bootstrap', 'composer.json', 'composer.lock', 'config', 'database', 'public',
    'resources', 'routes', 'storage'
# Needed while the front end is built; removed from the stage afterwards.
$FrontEndNames = 'package.json', 'package-lock.json', 'vite.config.js', '.npmrc'

# Values taken from the developer's .env. Anything else there stays out. APP_KEY must never be added: the
# launcher keeps one key per clinic in its data folder.
$EnvKeys = 'APP_NAME', 'APP_LOCALE', 'APP_FALLBACK_LOCALE', 'APP_FAKER_LOCALE', 'APP_TIMEZONE',
    'APP_MAINTENANCE_DRIVER', 'BCRYPT_ROUNDS', 'CLINIC_NAME', 'LAB_REPORT_MAX_KB', 'NATIVEPHP_APP_AUTHOR',
    'NATIVEPHP_APP_COPYRIGHT', 'NATIVEPHP_APP_DESCRIPTION'

$Root = Split-Path -Parent $PSScriptRoot
$Work = Join-Path $Root 'build\launcher'
$Stage = Join-Path $Work 'stage'
$Cache = Join-Path $Work 'cache'
$App = Join-Path $Stage 'app'
$Bin = Join-Path $Stage 'bin'
$Launcher = Join-Path $Root 'launcher'

function Write-Step([string]$Text) { Write-Host "==> $Text" -ForegroundColor Cyan }

function Invoke-Native([string]$Exe, [string[]]$Arguments, [string]$In) {
    Push-Location $In
    try {
        & $Exe @Arguments | Out-Host
        if ($LASTEXITCODE -ne 0) { throw "$Exe $($Arguments -join ' ') failed with exit code $LASTEXITCODE." }
    } finally { Pop-Location }
}

# The only folders this script deletes are its own, below build\launcher.
function Remove-BuildDir([string]$Path) {
    $full = [IO.Path]::GetFullPath($Path)
    if (-not $full.StartsWith($Work + '\', [StringComparison]::OrdinalIgnoreCase)) { throw "Refusing to delete $full." }
    if (Test-Path -LiteralPath $full) {
        # rd copes with paths over 260 characters and does not follow links.
        cmd /c rd /s /q "\\?\$full"
        if (Test-Path -LiteralPath $full) { throw "Could not delete $full. Close programs that use it and try again." }
    }
}

function Get-DotEnv {
    $values = [ordered]@{}
    $file = Join-Path $Root '.env'
    if (Test-Path -LiteralPath $file) {
        foreach ($line in [IO.File]::ReadAllLines($file)) {
            if ($line -match '^\s*([A-Z0-9_]+)\s*=(.*)$') { $values[$Matches[1]] = $Matches[2].Trim() }
        }
    }
    return $values
}

function Get-Sha256([string]$Path) { (Get-FileHash -LiteralPath $Path -Algorithm SHA256).Hash.ToLowerInvariant() }

function Test-ValidSignature([string]$Path) { (Get-AuthenticodeSignature -LiteralPath $Path).Status -eq 'Valid' }

$CanSign = $false
$SignWith = @()
function Invoke-Sign([string[]]$Files) {
    if (-not $script:CanSign -or $Files.Count -eq 0) { return }
    Invoke-Native $SignTool (@('sign') + $script:SignWith + @('/fd', 'SHA256', '/tr', $TimestampUrl, '/td', 'SHA256') + $Files) $Root
    foreach ($file in $Files) {
        $signature = Get-AuthenticodeSignature -LiteralPath $file
        if ($signature.Status -ne 'Valid') { throw "$file is not validly signed: $($signature.StatusMessage)" }
        # Without a timestamp the signature dies with the certificate: after three days with Artifact Signing.
        if (-not $signature.TimeStamperCertificate) { throw "The signature of $file has no timestamp." }
    }
}

# -Include cannot do this: Windows PowerShell ignores it together with -LiteralPath.
function Get-Programs([string]$Dir) {
    Get-ChildItem -LiteralPath $Dir -Recurse -File | Where-Object { $_.Extension -in '.exe', '.dll' }
}

function Find-Tool([string]$Name) {
    $found = Get-Command $Name -CommandType Application -ErrorAction SilentlyContinue | Select-Object -First 1
    if ($found) { return $found.Source }
    return $null
}

# ---- Checks that need no work, first.
$dotenv = Get-DotEnv
if (-not $Version) { $Version = $env:NATIVEPHP_APP_VERSION }
if (-not $Version -and $dotenv.Contains('NATIVEPHP_APP_VERSION')) { $Version = $dotenv['NATIVEPHP_APP_VERSION'].Trim('"', "'") }
if (-not $Version) { $Version = '1.0.0' }
# Stricter than the launcher: it becomes a folder name, a file name and the Windows version numbers.
if ($Version.Length -gt 32 -or $Version -notmatch '^\d{1,4}(\.\d{1,4}){1,3}(-[0-9A-Za-z]+(\.[0-9A-Za-z]+)*)?$' -or $Version -match '\.(old|partial)$') {
    throw "Version '$Version' is not usable. Use numbers such as 1.2.0 or 1.2.0-beta.1."
}

$git = Find-Tool 'git'; $composer = Find-Tool 'composer.bat'; $npm = Find-Tool 'npm.cmd'; $php = Find-Tool 'php.exe'
foreach ($tool in @(@('git', $git), @('composer', $composer), @('npm', $npm), @('php', $php))) {
    if (-not $tool[1]) { throw "$($tool[0]) is not on PATH." }
}

if (-not $StageOnly) {
    if (-not $Go) { $Go = Find-Tool 'go.exe' }
    if (-not $Go) { $Go = Join-Path $Work 'go\bin\go.exe' }
    if (-not (Test-Path -LiteralPath $Go)) {
        throw "Go was not found. Install Go 1.26 or newer, pass -Go <path to go.exe>, or unpack the Go zip to $Work\go."
    }

    foreach ($dll in $VcRuntime) {
        $path = Join-Path $VcRuntimeDir $dll
        if (-not (Test-Path -LiteralPath $path)) { throw "$dll is not in $VcRuntimeDir. Pass -VcRuntimeDir." }
        if (-not (Test-ValidSignature $path)) { throw "$path has no valid signature." }
    }

    $archive = Join-Path $Cache "frankenphp-$($Franken.Version)-windows-x86_64.zip"
    if (-not (Test-Path -LiteralPath $archive)) {
        if (-not $Download) {
            throw "FrankenPHP is not downloaded yet. Run again with -Download to fetch $($Franken.Url) ($($Franken.Size) bytes), or save it as $archive."
        }
        Write-Step "Downloading $($Franken.Url) ($($Franken.Size) bytes)"
        New-Item -ItemType Directory -Force $Cache | Out-Null
        [Net.ServicePointManager]::SecurityProtocol = [Net.SecurityProtocolType]::Tls12
        Invoke-WebRequest -UseBasicParsing -Uri $Franken.Url -OutFile "$archive.part"
        Move-Item -LiteralPath "$archive.part" -Destination $archive -Force
    }
    $hash = Get-Sha256 $archive
    if ($hash -ne $Franken.Sha256) { throw "$archive has SHA-256 $hash, expected $($Franken.Sha256). Do not use it." }

    if ([bool]$SignDlib -ne [bool]$SignMetadata) { throw 'Azure Artifact Signing needs both -SignDlib and -SignMetadata.' }
    if ($SignThumbprint -and $SignDlib) { throw 'Give a certificate thumbprint or the Artifact Signing files, not both.' }
    if ($SignThumbprint -or $SignDlib) {
        $SignTool = Find-Tool $SignTool
        if (-not $SignTool) { throw 'Code signing was asked for but signtool.exe was not found. Pass -SignTool.' }
        if ($SignDlib) {
            foreach ($path in $SignDlib, $SignMetadata) {
                if (-not (Test-Path -LiteralPath $path -PathType Leaf)) { throw "$path was not found." }
            }
            # Full paths, because signtool runs in the project folder.
            $SignWith = @('/dlib', (Resolve-Path -LiteralPath $SignDlib).ProviderPath, '/dmdf', (Resolve-Path -LiteralPath $SignMetadata).ProviderPath)
            if (-not $TimestampUrl) { $TimestampUrl = 'http://timestamp.acs.microsoft.com' }
        } else {
            $SignWith = @('/sha1', $SignThumbprint)
            if (-not $TimestampUrl) { $TimestampUrl = 'http://timestamp.digicert.com' }
        }
        $CanSign = $true
    }
}

# ---- Stage the app.
Write-Step "Staging ClinicMS $Version"
Remove-BuildDir $Stage
New-Item -ItemType Directory -Force $App, $Bin | Out-Null

Push-Location $Root
try { $tracked = @(& $git -c core.quotepath=off ls-files -- $StageNames $FrontEndNames) } finally { Pop-Location }
if ($LASTEXITCODE -ne 0 -or $tracked.Count -eq 0) { throw 'git ls-files returned nothing.' }
foreach ($name in $tracked) {
    $source = Join-Path $Root $name
    if (-not (Test-Path -LiteralPath $source)) { throw "$name is tracked but missing from the working folder." }
    $target = Join-Path $App $name
    New-Item -ItemType Directory -Force (Split-Path -Parent $target) | Out-Null
    # The .gitignore files only keep empty folders in git; the folder itself is what the app needs.
    if ((Split-Path -Leaf $name) -ne '.gitignore') { Copy-Item -LiteralPath $source -Destination $target }
}

$lines = @()
foreach ($key in $EnvKeys) { if ($dotenv.Contains($key)) { $lines += "$key=$($dotenv[$key])" } }
$lines += 'APP_ENV=production', 'APP_DEBUG=false', 'LOG_LEVEL=warning', "NATIVEPHP_APP_VERSION=$Version", 'CLINIC_DESKTOP_MODE=launcher'
if ($lines -match '^APP_KEY=') { throw 'The bundled .env must not carry APP_KEY.' }
[IO.File]::WriteAllText((Join-Path $App '.env'), ($lines -join "`n") + "`n", (New-Object Text.UTF8Encoding($false)))

Write-Step 'Installing PHP packages (no dev)'
# --no-scripts: discovery would run the app here. The launcher's own cache folder is filled on first start.
Invoke-Native $composer @('install', '--no-dev', '--no-scripts', '--no-interaction', '--no-progress', '--prefer-dist', '--optimize-autoloader', '--classmap-authoritative') $App

Write-Step 'Building the front end'
Invoke-Native $npm @('ci', '--no-fund', '--no-audit') $App
Invoke-Native $npm @('run', 'build') $App

Write-Step 'Removing what the clinic does not need'
$remove = @('node_modules', 'resources\css', 'resources\js', 'vendor\bin', 'public\hot', 'public\storage',
    # Electron and its PHP binaries: 448 MB that only the NativePHP build uses.
    'vendor\nativephp\desktop\resources') + $FrontEndNames
# NativePHP reads this one file on every full page it serves, Electron or not.
$keepFile = Join-Path $App 'vendor\nativephp\desktop\resources\electron\electron-plugin\src\preload\livewire-dispatcher.js'
$keepBytes = [IO.File]::ReadAllBytes($keepFile)
foreach ($name in $remove) {
    $path = Join-Path $App $name
    if (Test-Path -LiteralPath $path -PathType Container) { Remove-BuildDir $path }
    elseif (Test-Path -LiteralPath $path) { Remove-Item -LiteralPath $path -Force }
}
New-Item -ItemType Directory -Force (Split-Path -Parent $keepFile) | Out-Null
[IO.File]::WriteAllBytes($keepFile, $keepBytes)
$junkDirs = 'tests', 'test', 'docs', 'doc', 'examples', '.github', 'benchmarks'
$junkFiles = '*.md', '*.neon', '*.neon.dist', 'phpunit.xml*', '.gitattributes', '.gitignore', '.editorconfig', '.php-cs-fixer*', 'package.json', 'package-lock.json'
foreach ($vendorDir in Get-ChildItem -LiteralPath (Join-Path $App 'vendor') -Directory -Force) {
    if ($vendorDir.Name -eq 'composer') { continue }
    foreach ($package in Get-ChildItem -LiteralPath $vendorDir.FullName -Directory -Force) {
        foreach ($dir in Get-ChildItem -LiteralPath $package.FullName -Directory -Force) {
            if ($junkDirs -contains $dir.Name) { Remove-BuildDir $dir.FullName }
        }
        foreach ($file in Get-ChildItem -LiteralPath $package.FullName -File -Force) {
            foreach ($pattern in $junkFiles) {
                # Licence texts stay: they must travel with the code.
                if ($file.Name -like $pattern -and $file.Name -notlike 'LICEN*') { Remove-Item -LiteralPath $file.FullName -Force; break }
            }
        }
    }
}

Write-Step 'Checking the stage'
foreach ($name in 'artisan', '.env', 'public\index.php', 'public\build\manifest.json', 'vendor\autoload.php') {
    if (-not (Test-Path -LiteralPath (Join-Path $App $name))) { throw "$name is missing from the stage." }
}
$bad = @(Get-ChildItem -LiteralPath $App -Recurse -Force -File | Where-Object {
    $rel = $_.FullName.Substring($App.Length + 1)
    ($rel -like '.env*' -and $rel -ne '.env') -or
    ($rel -notlike 'vendor\*' -and ($_.Extension -in '.sqlite', '.sqlite3', '.db', '.log', '.key', '.pem', '.sql')) -or
    ($rel -like 'bootstrap\cache\*') -or ($rel -like 'storage\*') -or ($rel -like '.git\*')
})
if ($bad.Count) { throw "These files must not be bundled: $(($bad | ForEach-Object { $_.FullName.Substring($App.Length + 1) }) -join ', ')" }
$size = (Get-ChildItem -LiteralPath $App -Recurse -Force -File | Measure-Object Length -Sum)
Write-Host ('    {0:N0} files, {1:N1} MB' -f $size.Count, ($size.Sum / 1MB))
if ($StageOnly) { Write-Step "Stage ready: $App"; return }

# ---- FrankenPHP, PHP and the Visual C++ runtime.
Write-Step "Adding FrankenPHP $($Franken.Version)"
$unpacked = Join-Path $Work 'frankenphp'
Remove-BuildDir $unpacked
Expand-Archive -LiteralPath $archive -DestinationPath $unpacked
$exe = @(Get-ChildItem -LiteralPath $unpacked -Recurse -File -Filter 'frankenphp.exe')
if ($exe.Count -ne 1) { throw "Expected one frankenphp.exe in the archive, found $($exe.Count)." }
$from = $exe[0].DirectoryName
foreach ($name in 'frankenphp.exe', 'php.exe') { Copy-Item -LiteralPath (Join-Path $from $name) -Destination $Bin }
Get-ChildItem -LiteralPath $from -File | Where-Object { $_.Extension -eq '.dll' -or $_.Name -like 'licen*' } | Copy-Item -Destination $Bin
$ext = Join-Path $Bin 'ext'
New-Item -ItemType Directory -Force $ext | Out-Null
foreach ($name in $Extensions) { Copy-Item -LiteralPath (Join-Path $from "ext\php_$name.dll") -Destination $ext }
foreach ($name in $OptionalExtensions) {
    $dll = Join-Path $from "ext\php_$name.dll"
    if (Test-Path -LiteralPath $dll) { Copy-Item -LiteralPath $dll -Destination $ext }
}
foreach ($dll in $VcRuntime) {
    if (-not (Test-Path -LiteralPath (Join-Path $Bin $dll))) {
        $path = Join-Path $VcRuntimeDir $dll
        Copy-Item -LiteralPath $path -Destination $Bin
        Write-Host "    $dll $((Get-Item -LiteralPath $path).VersionInfo.FileVersion)"
    }
}
if ($CanSign) {
    Write-Step 'Signing the bundled programs'
    # Files that already carry a valid signature (Microsoft's runtime) keep it.
    Invoke-Sign @(Get-Programs $Bin | Where-Object { -not (Test-ValidSignature $_.FullName) } | ForEach-Object { $_.FullName })
}

# ---- Pack and compile.
$env:CGO_ENABLED = '0'; $env:GOOS = 'windows'; $env:GOARCH = 'amd64'
# No module is downloaded and Go does not replace itself with another version.
$env:GOPROXY = 'off'; $env:GOTOOLCHAIN = 'local'; $env:GOFLAGS = ''

Write-Step 'Packing the payload'
# With PHP, not a Go helper: Smart App Control can refuse to run a program compiled a moment ago.
$payloadHash = (& $php (Join-Path $Launcher 'tools\pack-payload.php') $Stage (Join-Path $Launcher 'payload\payload.zip') | Out-String).Trim()
if ($LASTEXITCODE -ne 0 -or $payloadHash -notmatch '^[0-9a-f]{64}$') { throw 'pack-payload failed.' }
if ((Get-Sha256 (Join-Path $Launcher 'payload\payload.zip')) -ne $payloadHash) { throw 'payload.zip does not match its hash.' }

Write-Step 'Compiling'
Invoke-Native $Go @('run', './tools/mkres', '-icon', '../public/icon.png', '-version', $Version, '-o', 'rsrc_windows_amd64.syso') $Launcher
$dist = Join-Path $Root 'dist'
New-Item -ItemType Directory -Force $dist | Out-Null
$out = Join-Path $dist "ClinicMS-$Version.exe"
Invoke-Native $Go @('build', '-trimpath', '-ldflags', "-s -w -H windowsgui -X main.version=$Version -X main.payloadHash=$payloadHash", '-o', $out, '.') $Launcher

if ($CanSign) { Write-Step 'Signing'; Invoke-Sign @($out) } else { Write-Host '    Not signed (no certificate given).' }
Write-Step ('{0}  {1:N1} MB' -f $out, ((Get-Item -LiteralPath $out).Length / 1MB))
Write-Host "    SHA-256 $(Get-Sha256 $out)"
