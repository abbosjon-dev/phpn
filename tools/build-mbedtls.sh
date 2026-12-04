#!/usr/bin/env bash
# Build mbedTLS as a static library for https:// (the http() client, TLS module).
# Usage: PHPN_TARGET=android-arm64|android-x86_64|windows-x64|native|ios|ios-simulator tools/build-mbedtls.sh <mbedtls-source-dir> [output-dir]
#   ios / ios-simulator: UNTESTED — needs macOS with Xcode (xcrun); used by `phpn ios` for https:// in http()
#   curl -LO https://github.com/Mbed-TLS/mbedtls/releases/download/mbedtls-3.6.2/mbedtls-3.6.2.tar.bz2 && tar xf mbedtls-3.6.2.tar.bz2
set -euo pipefail
SRC=${1:?mbedtls source directory required}
TARGET=${PHPN_TARGET:-android-arm64}
OUT=${2:-${PHPN_CACHE:-$HOME/.cache/phpn}/$TARGET/mbedtls}
NDK=${ANDROID_NDK_HOME:-/root/android/android-ndk-r27c}
case "$TARGET" in
  windows-x64) CC=x86_64-w64-mingw32-gcc; AR=x86_64-w64-mingw32-ar ;;
  android-arm64|android-x86_64)
                 CC="$NDK/toolchains/llvm/prebuilt/linux-x86_64/bin/$([ "$TARGET" = android-x86_64 ] && echo x86_64 || echo aarch64)-linux-android24-clang"
                 AR="$NDK/toolchains/llvm/prebuilt/linux-x86_64/bin/llvm-ar" ;;
  ios|ios-simulator)   # untested: written without access to a Mac
    SDK=iphoneos; TRIPLE=arm64-apple-ios15.0
    [ "$TARGET" = ios-simulator ] && SDK=iphonesimulator && TRIPLE=arm64-apple-ios15.0-simulator
    CC="$(xcrun --sdk $SDK -f clang)"; AR="$(xcrun --sdk $SDK -f ar)"
    EXTRA="-target $TRIPLE -isysroot $(xcrun --sdk $SDK --show-sdk-path)" ;;
  *) CC=${CC:-cc}; AR=${AR:-ar} ;;
esac
EXTRA=${EXTRA:-}
mkdir -p "$OUT/include" "$OUT/obj"
cp -r "$SRC/include/mbedtls" "$SRC/include/psa" "$OUT/include/"
for f in "$SRC"/library/*.c; do
  "$CC" $EXTRA -O2 -fPIC -I"$SRC/include" -I"$SRC/library" -c "$f" -o "$OUT/obj/$(basename "${f%.c}").o" &
  while [ "$(jobs -r | wc -l)" -ge "$(nproc)" ]; do sleep 0.05; done
done
wait
rm -f "$OUT/libmbedtls_all.a"
"$AR" rcs "$OUT/libmbedtls_all.a" "$OUT"/obj/*.o
rm -rf "$OUT/obj"
echo "done: $OUT/libmbedtls_all.a"
