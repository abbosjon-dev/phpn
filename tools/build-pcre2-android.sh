#!/usr/bin/env bash
# Build PCRE2 as a static library for Android ARM64 (or PHPN_TARGET=windows-x64 | web) (for the preg_* functions).
# Usage: tools/build-pcre2-android.sh <pcre2-source-dir> [output-dir]
set -euo pipefail
SRC=${1:?pcre2 source directory required (e.g. pcre2-10.44)}
TARGET=${PHPN_TARGET:-android-arm64}   # or windows-x64 (mingw-w64), web (emscripten)
OUT=${2:-${PHPN_CACHE:-$HOME/.cache/phpn}/$TARGET/pcre2}
NDK=${ANDROID_NDK_HOME:-/root/android/android-ndk-r27c}
if [ "$TARGET" = windows-x64 ]; then
  CC=x86_64-w64-mingw32-gcc; AR=x86_64-w64-mingw32-ar
elif [ "$TARGET" = web ]; then
  CC=emcc; AR=emar   # emsdk: source /path/to/emsdk/emsdk_env.sh
else
  CC="$NDK/toolchains/llvm/prebuilt/linux-x86_64/bin/aarch64-linux-android24-clang"
  AR="$NDK/toolchains/llvm/prebuilt/linux-x86_64/bin/llvm-ar"
fi
mkdir -p "$OUT/include" "$OUT/obj"
cp "$SRC/src/config.h.generic" "$OUT/obj/config.h"
cp "$SRC/src/pcre2.h.generic" "$OUT/include/pcre2.h"
cp "$SRC/src/pcre2_chartables.c.dist" "$OUT/obj/pcre2_chartables.c"
FILES="auto_possess chkdint compile config context convert dfa_match error extuni find_bracket jit_compile maketables
       match match_data newline ord2utf pattern_info script_run serialize string_utils study substitute substring tables
       ucd valid_utf xclass"
JIT=-DSUPPORT_JIT
[ "$TARGET" = web ] && JIT=   # no JIT in WebAssembly
for f in $FILES; do
  "$CC" -O2 -fPIC -DHAVE_CONFIG_H -DPCRE2_CODE_UNIT_WIDTH=8 -DSUPPORT_UNICODE $JIT -DPCRE2_STATIC \
        -I "$OUT/obj" -I "$OUT/include" -I "$SRC/src" -c "$SRC/src/pcre2_$f.c" -o "$OUT/obj/$f.o"
done
"$CC" -O2 -fPIC -DHAVE_CONFIG_H -DPCRE2_CODE_UNIT_WIDTH=8 -DSUPPORT_UNICODE -DPCRE2_STATIC -I "$OUT/obj" -I "$OUT/include" \
      -I "$SRC/src" -c "$OUT/obj/pcre2_chartables.c" -o "$OUT/obj/chartables.o"
rm -f "$OUT/libpcre2-8.a"
"$AR" rcs "$OUT/libpcre2-8.a" "$OUT"/obj/*.o
echo "done: $OUT/libpcre2-8.a"
