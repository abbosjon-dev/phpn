#!/usr/bin/env bash
# SQLite'ni Android ARM64 (yoki PHPN_TARGET=windows-x64) uchun statik kutubxona qilib yig'ish (PDO sqlite drayveri uchun).
# Foydalanish: tools/build-sqlite-android.sh <sqlite-amalgamation-papkasi> [chiqish-papka]
#   curl -O https://www.sqlite.org/2024/sqlite-amalgamation-3460100.zip && unzip sqlite-amalgamation-3460100.zip
set -euo pipefail
SRC=${1:?sqlite-amalgamation papkasi kerak}
TARGET=${PHPN_TARGET:-android-arm64}   # yoki windows-x64 (mingw-w64)
OUT=${2:-${PHPN_CACHE:-$HOME/.cache/phpn}/$TARGET/sqlite}
NDK=${ANDROID_NDK_HOME:-/root/android/android-ndk-r27c}
if [ "$TARGET" = windows-x64 ]; then
  CC=x86_64-w64-mingw32-gcc; AR=x86_64-w64-mingw32-ar
else
  CC="$NDK/toolchains/llvm/prebuilt/linux-x86_64/bin/aarch64-linux-android24-clang"
  AR="$NDK/toolchains/llvm/prebuilt/linux-x86_64/bin/llvm-ar"
fi
mkdir -p "$OUT/include"
cp "$SRC/sqlite3.h" "$OUT/include/"
C="$SRC/sqlite3.c"
if [ "$TARGET" = windows-x64 ]; then
  # Windows: ochiq baza faylini o'chirish mumkin bo'lsin (POSIX kabi) — FILE_SHARE_DELETE
  C="$OUT/sqlite3_win.c"
  sed 's/dwShareMode = FILE_SHARE_READ | FILE_SHARE_WRITE;/dwShareMode = FILE_SHARE_READ | FILE_SHARE_WRITE | FILE_SHARE_DELETE;/' "$SRC/sqlite3.c" > "$C"
fi
"$CC" -O2 -fPIC -DSQLITE_OMIT_LOAD_EXTENSION -DSQLITE_THREADSAFE=1 -DSQLITE_DEFAULT_MEMSTATUS=0 \
      -DSQLITE_ENABLE_FTS5 -DSQLITE_ENABLE_JSON1 -c "$C" -o "$OUT/sqlite3.o"
rm -f "$OUT/libsqlite3.a"
"$AR" rcs "$OUT/libsqlite3.a" "$OUT/sqlite3.o"
rm -f "$OUT/sqlite3.o" "$OUT/sqlite3_win.c"
echo "tayyor: $OUT/libsqlite3.a"
