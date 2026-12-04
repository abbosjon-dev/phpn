#!/usr/bin/env bash
# Build PCRE2 as a static library for Android ARM64 (or PHPN_TARGET=android-x86_64 | windows-x64 | web | ios | ios-simulator)
# (for the preg_* functions).
# Usage: tools/build-pcre2-android.sh <pcre2-source-dir> [output-dir]
# ios / ios-simulator: UNTESTED — needs macOS with Xcode (xcrun). For `phpn ios` the simpler route is
#   `phpn ios main.php --pcre2-src <pcre2-source-dir>` (Xcode then compiles PCRE2 itself).
set -euo pipefail
SRC=${1:?pcre2 source directory required (e.g. pcre2-10.44)}
TARGET=${PHPN_TARGET:-android-arm64}   # or android-x86_64, windows-x64 (mingw-w64), web (emscripten), ios, ios-simulator (Xcode)
OUT=${2:-${PHPN_CACHE:-$HOME/.cache/phpn}/$TARGET/pcre2}
NDK=${ANDROID_NDK_HOME:-/root/android/android-ndk-r27c}
if [ "$TARGET" = windows-x64 ]; then
  CC=x86_64-w64-mingw32-gcc; AR=x86_64-w64-mingw32-ar
elif [ "$TARGET" = web ]; then
  CC=emcc; AR=emar   # emsdk: source /path/to/emsdk/emsdk_env.sh
elif [ "$TARGET" = ios ] || [ "$TARGET" = ios-simulator ]; then
  # untested: written without access to a Mac
  SDK=iphoneos; TRIPLE=arm64-apple-ios15.0
  [ "$TARGET" = ios-simulator ] && SDK=iphonesimulator && TRIPLE=arm64-apple-ios15.0-simulator
  CC="$(xcrun --sdk $SDK -f clang)"; AR="$(xcrun --sdk $SDK -f ar)"
  EXTRA="-target $TRIPLE -isysroot $(xcrun --sdk $SDK --show-sdk-path)"
else
  TRIPLE=aarch64-linux-android
  [ "$TARGET" = android-x86_64 ] && TRIPLE=x86_64-linux-android   # emulators, Chromebooks
  CC="$NDK/toolchains/llvm/prebuilt/linux-x86_64/bin/${TRIPLE}24-clang"
  AR="$NDK/toolchains/llvm/prebuilt/linux-x86_64/bin/llvm-ar"
fi
mkdir -p "$OUT/include" "$OUT/obj"
cp "$SRC/src/config.h.generic" "$OUT/obj/config.h"
cp "$SRC/src/pcre2.h.generic" "$OUT/include/pcre2.h"
cp "$SRC/src/pcre2_chartables.c.dist" "$OUT/obj/pcre2_chartables.c"
FILES="auto_possess chkdint compile config context convert dfa_match error extuni find_bracket jit_compile maketables
       match match_data newline ord2utf pattern_info script_run serialize string_utils study substitute substring tables
       ucd valid_utf xclass"
EXTRA=${EXTRA:-}
JIT=-DSUPPORT_JIT
[ "$TARGET" = web ] && JIT=   # no JIT in WebAssembly
case "$TARGET" in ios*) JIT= ;; esac   # iOS apps may not map executable memory
for f in $FILES; do
  "$CC" $EXTRA -O2 -fPIC -DHAVE_CONFIG_H -DPCRE2_CODE_UNIT_WIDTH=8 -DSUPPORT_UNICODE $JIT -DPCRE2_STATIC \
        -I "$OUT/obj" -I "$OUT/include" -I "$SRC/src" -c "$SRC/src/pcre2_$f.c" -o "$OUT/obj/$f.o"
done
"$CC" $EXTRA -O2 -fPIC -DHAVE_CONFIG_H -DPCRE2_CODE_UNIT_WIDTH=8 -DSUPPORT_UNICODE -DPCRE2_STATIC -I "$OUT/obj" -I "$OUT/include" \
      -I "$SRC/src" -c "$OUT/obj/pcre2_chartables.c" -o "$OUT/obj/chartables.o"
rm -f "$OUT/libpcre2-8.a"
"$AR" rcs "$OUT/libpcre2-8.a" "$OUT"/obj/*.o
echo "done: $OUT/libpcre2-8.a"
