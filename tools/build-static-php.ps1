# Builds a static PHP for Windows that runs what is appended to it: <directory>\micro.sfx, with NOTICES beside it.
# Needs Visual Studio 2022, Git and Strawberry Perl. build-static-php.sh is for Linux and macOS, and has the same versions.
param([Parameter(Mandatory)][string] $Directory)
$ErrorActionPreference = 'Stop'

function Run {
    $program, $arguments = $args
    & $program @arguments
    if ($LASTEXITCODE -ne 0) { throw "$program ended with $LASTEXITCODE." }
}

# Downloads a source, and stops when it is not the one that this script was written for.
function Download([string] $Hash, [string] $Address, [string] $Folder) {
    Run curl.exe -fsSL -o source.tar.gz $Address
    if ((Get-FileHash -Algorithm SHA256 source.tar.gz).Hash -ne $Hash) { throw "The checksum of $Address is wrong." }
    Run "$env:SystemRoot\System32\tar.exe" -xf source.tar.gz --strip-components 1 -C $Folder
    Remove-Item source.tar.gz
}

New-Item -ItemType Directory -Force "$Directory\php", "$Directory\openssl" | Out-Null
$Directory = (Resolve-Path $Directory).Path
Push-Location $Directory
Run git clone -q https://github.com/php/php-sdk-binary-tools sdk
Run git -C sdk checkout -q 81b356186db123ce9cd65149cee4683211a59ebd # php-sdk-2.9.0

# Runs lines in the shell that PHP's own tools prepare, with the compiler in it.
function Build([string] $Folder, [string[]] $Lines) {
    $task = "$Directory\task.bat"
    Set-Content -Encoding ascii $task (@('@echo off', "cd /d $Folder") + ($Lines | ForEach-Object { $_; 'if errorlevel 1 exit /b 1' }))
    Run "$Directory\sdk\phpsdk-vs17-x64.bat" -t $task
}

Download 809c73022dfbda5dc7c6c6908cb838d59cbbace61c02f4e6b5cbf0b3c456ca03 https://github.com/openssl/openssl/releases/download/openssl-3.5.10/openssl-3.5.10.tar.gz openssl
$perl = 'C:\Strawberry\perl\bin\perl.exe' # Not the one of Git, which writes other paths.
Build "$Directory\openssl" @(
    "$perl Configure VC-WIN64A --prefix=$Directory\libraries --openssldir=C:\nonexistent no-shared no-asm no-module no-dso no-engine no-tests no-apps no-docs no-legacy"
    'nmake /nologo /s install_dev'
)

# For the SQL of Sigma, on a database in memory. Its own tools make one C file of the source.
New-Item -ItemType Directory -Force "$Directory\sqlite" | Out-Null
Download 41bba7dd1793db5a7c2c24de168226d30c4cc969b3d786c353afe55e49d7e5bf https://codeload.github.com/sqlite/sqlite/tar.gz/refs/tags/version-3.54.1 sqlite
Build "$Directory\sqlite" @(
    'nmake /nologo /f Makefile.msc NO_TCL=1 sqlite3.c'
    'cl /nologo /c /O1 /MT /DSQLITE_THREADSAFE=0 /DSQLITE_OMIT_LOAD_EXTENSION sqlite3.c'
    "lib /nologo /out:$Directory\libraries\lib\libsqlite3_a.lib sqlite3.obj"
    "copy sqlite3.h $Directory\libraries\include"
    "copy sqlite3ext.h $Directory\libraries\include"
)

Download 563b2914bab4de9c06b192021ad310a9134f426792021ba2242e2c8dc3a54d03 https://codeload.github.com/php/php-src/tar.gz/refs/tags/php-8.4.29 php
Run git -c core.autocrlf=false clone -q https://github.com/static-php/phpmicro php\sapi\micro
Run git -C php\sapi\micro -c core.autocrlf=false checkout -q fb6d497b6f4cf138ee3851a30c905d64b7b19aed
foreach ($patch in 'static_extensions_win32_84', 'cli_checks_84', 'vcruntime140_80', 'win32_82', 'zend_stream', 'cli_static_84', 'win32_api_84') {
    Run "$Directory\sdk\msys2\usr\bin\patch.exe" --binary -p1 -d php -i "sapi/micro/patches/$patch.patch"
}
Build "$Directory\php" @(
    'call buildconf.bat --force'
    "call configure.bat --disable-all --disable-zts --disable-cli --disable-cgi --disable-phpdbg --with-php-build=$Directory\libraries --enable-micro --enable-phar --enable-mbstring --enable-ctype --enable-filter --with-openssl --with-sqlite3"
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
$notices += '', '', '======== SQLite ========', '', (Get-Content -Raw -Encoding utf8 sqlite/LICENSE.md)
Set-Content -Encoding utf8 NOTICES $notices
Pop-Location
