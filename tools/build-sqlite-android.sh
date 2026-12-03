#!/usr/bin/env bash
# SQLite'ni Android ARM64 uchun statik kutubxona qilib yig'ish (PDO sqlite drayveri uchun).
# Foydalanish: tools/build-sqlite-android.sh <sqlite-amalgamation-papkasi> [chiqish-papka]
#   curl -O https://www.sqlite.org/2024/sqlite-amalgamation-3460100.zip && unzip sqlite-amalgamation-3460100.zip
set -euo pipefail
SRC=${1:?sqlite-amalgamation papkasi kerak}
OUT=${2:-${PHPN_CACHE:-$HOME/.cache/phpn}/android-arm64/sqlite}
NDK=${ANDROID_NDK_HOME:-/root/android/android-ndk-r27c}
CC="$NDK/toolchains/llvm/prebuilt/linux-x86_64/bin/aarch64-linux-android24-clang"
AR="$NDK/toolchains/llvm/prebuilt/linux-x86_64/bin/llvm-ar"
mkdir -p "$OUT/include"
cp "$SRC/sqlite3.h" "$OUT/include/"
"$CC" -O2 -fPIC -DSQLITE_OMIT_LOAD_EXTENSION -DSQLITE_THREADSAFE=1 -DSQLITE_DEFAULT_MEMSTATUS=0 \
      -DSQLITE_ENABLE_FTS5 -DSQLITE_ENABLE_JSON1 -c "$SRC/sqlite3.c" -o "$OUT/sqlite3.o"
rm -f "$OUT/libsqlite3.a"
"$AR" rcs "$OUT/libsqlite3.a" "$OUT/sqlite3.o"
rm -f "$OUT/sqlite3.o"
echo "tayyor: $OUT/libsqlite3.a"
