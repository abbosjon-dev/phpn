#!/usr/bin/env bash
# mbedTLS'ni https:// (http() klient, TLS moduli) uchun statik kutubxona qilib yig'ish.
# Foydalanish: PHPN_TARGET=android-arm64|windows-x64|native tools/build-mbedtls.sh <mbedtls-manba-papkasi> [chiqish-papka]
#   curl -LO https://github.com/Mbed-TLS/mbedtls/releases/download/mbedtls-3.6.2/mbedtls-3.6.2.tar.bz2 && tar xf mbedtls-3.6.2.tar.bz2
set -euo pipefail
SRC=${1:?mbedtls manba papkasi kerak}
TARGET=${PHPN_TARGET:-android-arm64}
OUT=${2:-${PHPN_CACHE:-$HOME/.cache/phpn}/$TARGET/mbedtls}
NDK=${ANDROID_NDK_HOME:-/root/android/android-ndk-r27c}
case "$TARGET" in
  windows-x64) CC=x86_64-w64-mingw32-gcc; AR=x86_64-w64-mingw32-ar ;;
  android-arm64) CC="$NDK/toolchains/llvm/prebuilt/linux-x86_64/bin/aarch64-linux-android24-clang"
                 AR="$NDK/toolchains/llvm/prebuilt/linux-x86_64/bin/llvm-ar" ;;
  *) CC=${CC:-cc}; AR=${AR:-ar} ;;
esac
mkdir -p "$OUT/include" "$OUT/obj"
cp -r "$SRC/include/mbedtls" "$SRC/include/psa" "$OUT/include/"
for f in "$SRC"/library/*.c; do
  "$CC" -O2 -fPIC -I"$SRC/include" -I"$SRC/library" -c "$f" -o "$OUT/obj/$(basename "${f%.c}").o" &
  while [ "$(jobs -r | wc -l)" -ge "$(nproc)" ]; do sleep 0.05; done
done
wait
rm -f "$OUT/libmbedtls_all.a"
"$AR" rcs "$OUT/libmbedtls_all.a" "$OUT"/obj/*.o
rm -rf "$OUT/obj"
echo "tayyor: $OUT/libmbedtls_all.a"
