#!/usr/bin/env bash
# Short APK summary: signature, package, architecture, contents, JNI exports
set -euo pipefail
APK=${1:?apk file required}
SDK=${ANDROID_HOME:-/root/android/sdk}
BT=$(ls -d "$SDK"/build-tools/* | sort -V | tail -1)
NDK=${ANDROID_NDK_HOME:-/root/android/android-ndk-r27c}
echo "APK: $APK ($(du -h "$APK" | cut -f1))"
"$BT/apksigner" verify --verbose "$APK" 2>/dev/null | grep -E "^Verifies|v2 scheme|v3 scheme" | sed 's/^/  signature: /'
"$BT/aapt2" dump badging "$APK" 2>/dev/null | grep -E "^package|^sdkVersion|^launchable|^native-code" | sed -E "s/ (versionCode|platformBuild|compileSdk)[^ ]*//g; s/^/  /"
"$BT/aapt2" dump xmltree --file AndroidManifest.xml "$APK" 2>/dev/null | grep -o 'label(0x01010001)="[^"]*"' | sed 's/.*="/  label: /; s/"$//'
echo "  contents:"; unzip -l "$APK" | awk 'NR>3 && $4 != "" && $4 !~ /^-+$/ {printf "    %9s  %s\n", $1, $4}'
TMP=$(mktemp -d); unzip -q -o "$APK" 'lib/*' -d "$TMP"
for so in "$TMP"/lib/*/*.so; do
  echo "  $(basename "$(dirname "$so")")/$(basename "$so"): $(file -b "$so" | cut -d, -f1-2)"
  "$NDK"/toolchains/llvm/prebuilt/linux-x86_64/bin/llvm-nm -D --defined-only "$so" | awk '/Java_|phpn_app_main/ {print "    export: " $3}'
done
rm -rf "$TMP"
