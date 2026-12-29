# Builds a static PHP for Windows that runs what is appended to it: <directory>\micro.sfx, with NOTICES beside it.
# Needs Visual Studio 2022, Git and Strawberry Perl. build-static-php.sh is for Linux and macOS, and has the same versions.
param([Parameter(Mandatory)][string] $Directory)
$ErrorActionPreference = 'Stop'

function Run {
    $program, $arguments = $args
    & $program @arguments
    if ($LASTEXITCODE -ne 0) { throw "$program ended with $LASTEXITCODE." }
}

New-Item -ItemType Directory -Force "$Directory\php", "$Directory\openssl" | Out-Null
$Directory = (Resolve-Path $Directory).Path
Push-Location $Directory
Run git clone -q --depth 1 -b php-sdk-2.9.0 https://github.com/php/php-sdk-binary-tools sdk

# Runs lines in the shell that PHP's own tools prepare, with the compiler in it.
function Build([string] $Folder, [string[]] $Lines) {
    $task = "$Directory\task.bat"
    Set-Content -Encoding ascii $task (@('@echo off', "cd /d $Folder") + ($Lines | ForEach-Object { $_; 'if errorlevel 1 exit /b 1' }))
    Run "$Directory\sdk\phpsdk-vs17-x64.bat" -t $task
}

Run curl.exe -fsSL -o openssl.tar.gz https://github.com/openssl/openssl/releases/download/openssl-3.5.10/openssl-3.5.10.tar.gz
Run "$env:SystemRoot\System32\tar.exe" -xf openssl.tar.gz --strip-components 1 -C openssl
$perl = 'C:\Strawberry\perl\bin\perl.exe' # Not the one of Git, which writes other paths.
Build "$Directory\openssl" @(
    "$perl Configure VC-WIN64A --prefix=$Directory\libraries --openssldir=C:\nonexistent no-shared no-asm no-module no-dso no-engine no-tests no-apps no-docs no-legacy"
    'nmake /nologo /s install_dev'
)

Run curl.exe -fsSL -o php.tar.gz https://codeload.github.com/php/php-src/tar.gz/refs/tags/php-8.4.29
Run "$env:SystemRoot\System32\tar.exe" -xf php.tar.gz --strip-components 1 -C php
Run git -c core.autocrlf=false clone -q https://github.com/static-php/phpmicro php\sapi\micro
Run git -C php\sapi\micro -c core.autocrlf=false checkout -q fb6d497b6f4cf138ee3851a30c905d64b7b19aed
foreach ($patch in 'static_extensions_win32_84', 'cli_checks_84', 'vcruntime140_80', 'win32_82', 'zend_stream', 'cli_static_84', 'win32_api_84') {
    Run "$Directory\sdk\msys2\usr\bin\patch.exe" --binary -p1 -d php -i "sapi/micro/patches/$patch.patch"
}
Build "$Directory\php" @(
    'call buildconf.bat --force'
    "call configure.bat --disable-all --disable-zts --disable-cli --disable-cgi --disable-phpdbg --with-php-build=$Directory\libraries --enable-micro --enable-phar --enable-mbstring --enable-ctype --enable-filter --with-openssl"
    'nmake /nologo CFLAGS_MICRO="/DZEND_ENABLE_STATIC_TSRMLS_CACHE=1" micro'
)
Copy-Item php\x64\Release\micro.sfx micro.sfx

# What has to go with the program: the licences of everything inside it.
$notices = @(
    'This program contains stripe-fake, stripe-php, PHP, phpmicro and the libraries below.'
    'Each keeps its own licence. The scripts that build it, with the address of all source code, are at'
    'https://github.com/jonobuilds/stripe-fake/tree/main/tools'
)
foreach ($licence in 'LICENSE', 'Zend/LICENSE', 'Zend/asm/LICENSE', 'TSRM/LICENSE', 'ext/date/lib/LICENSE.rst', 'ext/mbstring/libmbfl/LICENSE', 'README.REDIST.BINS', 'sapi/micro/LICENSE') {
    $notices += '', '', "======== PHP: $licence ========", '', (Get-Content -Raw -Encoding utf8 "php/$licence")
}
$notices += '', '', '======== OpenSSL ========', '', (Get-Content -Raw -Encoding utf8 openssl/LICENSE.txt)
Set-Content -Encoding utf8 NOTICES $notices
Pop-Location
