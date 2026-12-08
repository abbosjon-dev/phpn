#!/usr/bin/env bash
# WebView2Loader.dll (x64) from the Microsoft.Web.WebView2 NuGet package into phpn's cache, where
# `phpn build --target windows-x64` finds it and copies it next to an app that uses {webview} (src/Driver.php).
# The app loads it at run time (runtime/ui_webview2.c); the WebView2 Runtime itself comes with Windows 11 and
# current Windows 10 (else: https://developer.microsoft.com/microsoft-edge/webview2/).
# Usage: tools/fetch-webview2.sh [version]      env: PHPN_CACHE (default ~/.cache/phpn)
set -euo pipefail

VERSION=${1:-1.0.2903.40}
CACHE=${PHPN_CACHE:-${XDG_CACHE_HOME:-$HOME/.cache}/phpn}
DEST="$CACHE/windows-x64/webview2"
TMP=$(mktemp -d)
trap 'rm -rf "$TMP"' EXIT

curl -fsSL -o "$TMP/webview2.nupkg" "https://www.nuget.org/api/v2/package/Microsoft.Web.WebView2/$VERSION"
unzip -q -o "$TMP/webview2.nupkg" 'build/native/x64/WebView2Loader.dll' 'LICENSE.txt' -d "$TMP/pkg" 2> /dev/null \
  || unzip -q -o "$TMP/webview2.nupkg" 'build/native/x64/WebView2Loader.dll' -d "$TMP/pkg"
mkdir -p "$DEST"
cp "$TMP/pkg/build/native/x64/WebView2Loader.dll" "$DEST/WebView2Loader.dll"
[ ! -f "$TMP/pkg/LICENSE.txt" ] || cp "$TMP/pkg/LICENSE.txt" "$DEST/LICENSE.txt"
echo "$VERSION" > "$DEST/VERSION"
echo "WebView2Loader.dll $VERSION -> $DEST"
