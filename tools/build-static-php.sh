#!/usr/bin/env bash
# Builds a static PHP that runs what is appended to it: <directory>/sapi/micro/micro.sfx.
# Needs a C compiler, make, autoconf, bison and re2c. For Linux and macOS.
set -euo pipefail

directory=${1:?Give the directory to build in.}
mkdir -p "$directory"
cd "$directory"
curl -fsSL https://codeload.github.com/php/php-src/tar.gz/refs/tags/php-8.4.29 | tar xz --strip-components 1
git clone -q https://github.com/static-php/phpmicro sapi/micro
git -C sapi/micro checkout -q fb6d497b6f4cf138ee3851a30c905d64b7b19aed
# A program for Linux has everything in it. macOS does not have that, and always has the libraries that this one needs.
kind=yes
if [ "$(uname)" = Linux ]; then kind=all-static; fi
for patch in cli_checks_84 cli_static_84; do
    patch -p1 < "sapi/micro/patches/$patch.patch"
done
./buildconf --force
./configure --disable-all --disable-cli --disable-cgi --disable-phpdbg --enable-micro=$kind --enable-phar --enable-filter --enable-mbstring --disable-mbregex --enable-ctype CFLAGS=-Os
make -j"$(getconf _NPROCESSORS_ONLN)" micro
