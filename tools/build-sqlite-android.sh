#!/usr/bin/env bash
# Build SQLite as a static library for Android ARM64 (or PHPN_TARGET=android-x86_64 | windows-x64 | web) (for the PDO sqlite driver).
# Usage: tools/build-sqlite-android.sh <sqlite-amalgamation-dir> [output-dir]
#   curl -O https://www.sqlite.org/2024/sqlite-amalgamation-3460100.zip && unzip sqlite-amalgamation-3460100.zip
set -euo pipefail
SRC=${1:?sqlite-amalgamation directory required}
TARGET=${PHPN_TARGET:-android-arm64}   # or android-x86_64, windows-x64 (mingw-w64), web (emscripten)
OUT=${2:-${PHPN_CACHE:-$HOME/.cache/phpn}/$TARGET/sqlite}
NDK=${ANDROID_NDK_HOME:-/root/android/android-ndk-r27c}
if [ "$TARGET" = windows-x64 ]; then
  CC=x86_64-w64-mingw32-gcc; AR=x86_64-w64-mingw32-ar
elif [ "$TARGET" = web ]; then
  CC=emcc; AR=emar   # emsdk: source /path/to/emsdk/emsdk_env.sh
else
  TRIPLE=aarch64-linux-android
  [ "$TARGET" = android-x86_64 ] && TRIPLE=x86_64-linux-android   # emulators, Chromebooks
  CC="$NDK/toolchains/llvm/prebuilt/linux-x86_64/bin/${TRIPLE}24-clang"
  AR="$NDK/toolchains/llvm/prebuilt/linux-x86_64/bin/llvm-ar"
fi
mkdir -p "$OUT/include"
cp "$SRC/sqlite3.h" "$OUT/include/"
C="$SRC/sqlite3.c"
if [ "$TARGET" = windows-x64 ]; then
  # Windows: allow deleting an open database file (like POSIX) — FILE_SHARE_DELETE
  C="$OUT/sqlite3_win.c"
  sed 's/dwShareMode = FILE_SHARE_READ | FILE_SHARE_WRITE;/dwShareMode = FILE_SHARE_READ | FILE_SHARE_WRITE | FILE_SHARE_DELETE;/' "$SRC/sqlite3.c" > "$C"
fi
"$CC" -O2 -fPIC -DSQLITE_OMIT_LOAD_EXTENSION -DSQLITE_THREADSAFE=$([ "$TARGET" = web ] && echo 0 || echo 1) -DSQLITE_DEFAULT_MEMSTATUS=0 \
      -DSQLITE_ENABLE_FTS5 -DSQLITE_ENABLE_JSON1 -c "$C" -o "$OUT/sqlite3.o"
rm -f "$OUT/libsqlite3.a"
"$AR" rcs "$OUT/libsqlite3.a" "$OUT/sqlite3.o"
rm -f "$OUT/sqlite3.o" "$OUT/sqlite3_win.c"
echo "done: $OUT/libsqlite3.a"
