#!/usr/bin/env bash
# Builds a static PHP that runs what is appended to it: <directory>/sapi/micro/micro.sfx.
# Needs a C compiler, make, perl, autoconf, bison and re2c. For Linux and macOS. build-static-php.ps1 is for Windows.
# On a Mac with Apple Silicon, x86_64 as the second argument builds it for Macs with an Intel processor. That needs Rosetta.
set -euo pipefail

directory=${1:?Give the directory to build in.}
mkdir -p "$directory"
cd "$directory"
directory=$PWD
jobs=$(getconf _NPROCESSORS_ONLN)
if [ "$(uname)" = Darwin ]; then
    # The oldest macOS that it has to run on.
    export MACOSX_DEPLOYMENT_TARGET=13.0
    processor=${2:-$(uname -m)}
    export CC="cc -arch $processor"
    system=darwin64-$processor-cc
    # Not --host, with which configure would guess what it can also try out.
    build=--build=${processor/arm64/aarch64}-apple-darwin$(uname -r)
fi

# Downloads a source, and stops when it is not the one that this script was written for.
download() {
    curl -fsSL -o source.tar.gz "$2"
    echo "$1  source.tar.gz" | shasum -a 256 -c -
    tar xzf source.tar.gz --strip-components 1 -C "$3"
    rm source.tar.gz
}

# For webhooks to https:// addresses. Without the parts that load files from the computer, because the program has to work on any.
mkdir -p openssl
download 809c73022dfbda5dc7c6c6908cb838d59cbbace61c02f4e6b5cbf0b3c456ca03 https://github.com/openssl/openssl/releases/download/openssl-3.5.10/openssl-3.5.10.tar.gz openssl
(
    cd openssl
    ./Configure ${system:-} --prefix="$directory/libraries" --libdir=lib --openssldir=/nonexistent no-shared no-module no-dso no-engine no-tests no-apps no-docs no-legacy -Os
    make -j"$jobs" > make.log 2>&1 || { tail -50 make.log; exit 1; }
    make install_dev > /dev/null
)

# For the SQL of Sigma, on a database in memory. Its own tools make one C file of the source.
mkdir -p sqlite
download 41bba7dd1793db5a7c2c24de168226d30c4cc969b3d786c353afe55e49d7e5bf https://codeload.github.com/sqlite/sqlite/tar.gz/refs/tags/version-3.54.1 sqlite
(
    cd sqlite
    { CC=cc ./configure --disable-shared --disable-tcl --disable-readline && make sqlite3.c; } > make.log 2>&1 || { tail -50 make.log; exit 1; }
    ${CC:-cc} -Os -DSQLITE_THREADSAFE=0 -DSQLITE_OMIT_LOAD_EXTENSION -c sqlite3.c
    ar rcs "$directory/libraries/lib/libsqlite3.a" sqlite3.o
    cp sqlite3.h "$directory/libraries/include"
)

download 563b2914bab4de9c06b192021ad310a9134f426792021ba2242e2c8dc3a54d03 https://codeload.github.com/php/php-src/tar.gz/refs/tags/php-8.4.29 .
git clone -q https://github.com/static-php/phpmicro sapi/micro
git -C sapi/micro checkout -q fb6d497b6f4cf138ee3851a30c905d64b7b19aed
# A program for Linux has everything in it. macOS does not have that, and always has the libraries that this one needs.
kind=yes
if [ "$(uname)" = Linux ]; then kind=all-static; fi
for patch in cli_checks_84 cli_static_84; do
    patch -p1 < "sapi/micro/patches/$patch.patch"
done
./buildconf --force
./configure ${build:-} --disable-all --disable-cli --disable-cgi --disable-phpdbg --enable-micro=$kind --enable-phar --enable-mbstring --disable-mbregex --enable-ctype --enable-filter --with-openssl --with-sqlite3 CFLAGS=-Os \
    OPENSSL_CFLAGS="-I$directory/libraries/include" OPENSSL_LIBS="-L$directory/libraries/lib -lssl -lcrypto" \
    SQLITE_CFLAGS="-I$directory/libraries/include" SQLITE_LIBS="-L$directory/libraries/lib -lsqlite3 -lm"
make -j"$jobs" micro
if [ "$(uname)" = Darwin ]; then
    echo 'Functions that an older macOS may not have:'
    nm -mu sapi/micro/micro.sfx | grep weak || echo none
fi

# What has to go with the program: the licences of everything inside it.
{
    printf 'This program contains stripe-fake, stripe-php, PHP, phpmicro and the libraries below.\n'
    printf 'Each keeps its own licence. The scripts that build it, with the address of all source code, are at\n'
    printf 'https://github.com/jonobuilds/stripe-fake/tree/main/tools\n'
    for licence in LICENSE Zend/LICENSE Zend/asm/LICENSE TSRM/LICENSE ext/date/lib/LICENSE.rst ext/mbstring/libmbfl/LICENSE README.REDIST.BINS sapi/micro/LICENSE; do
        printf '\n\n======== PHP: %s ========\n\n' "$licence"
        cat "$licence"
    done
    printf '\n\n======== OpenSSL ========\n\n'
    cat openssl/LICENSE.txt
    printf '\n\n======== SQLite ========\n\n'
    cat sqlite/LICENSE.md
    if [ "$kind" = all-static ]; then
        printf '\n\n======== GNU C Library ========\n\n'
        cat /usr/share/doc/libc6/copyright /usr/share/common-licenses/LGPL-2.1
    fi
} > NOTICES
