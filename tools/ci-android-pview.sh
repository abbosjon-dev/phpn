#!/usr/bin/env bash
# shellcheck disable=SC2016 # php -r code in single quotes
# examples/pview on a running Android emulator or device (CI: .github/workflows/ci.yml, job android-emulator):
# platform views ({webview}, {video}) as real Android views (runtime/android/pview/PlatformViews.java).
#   1. views  — the app starts; PlatformViews shows an android.webkit.WebView and an android.widget.VideoView (logcat,
#               two popup windows in dumpsys window); the page's JavaScript reaches PHP (logcat "pview: message
#               ready", printed by the app's on_message); a screenshot has the page's color (#E11D48) where the
#               web view is (not the fallback phpn would draw);
#   2. focus  — a tap on the page's text field makes the web view focused: the soft keyboard shows, typed text
#               reaches the page and comes back through on_message (logcat, the app's accessibility tree),
#               `uiautomator dump` finds android.webkit.WebView; Back hides the keyboard and gives the focus back to
#               the app (the app keeps running, the page stays); a tap on the app's own surface does that too.
# Usage: tools/ci-android-pview.sh <pview.apk> [out-dir]     env: ADB (default: adb from PATH or the SDK)
# Needs php with gd, adb with one device. Screenshots and logs go to out-dir (zz-* after a failed check).
set -uo pipefail

APK=${1:?usage: tools/ci-android-pview.sh <pview.apk> [out-dir]}
OUT=${2:-android-pview}
ADB=${ADB:-$(command -v adb || echo "${ANDROID_HOME:-${ANDROID_SDK_ROOT:-}}/platform-tools/adb")}
ROOT=$(cd "$(dirname "$0")/.." && pwd)
PKG=com.example.pview
mkdir -p "$OUT"
OUT=$(cd "$OUT" && pwd)
failures=0
# shellcheck source=tools/ci-android-common.sh
. "$ROOT/tools/ci-android-common.sh"

log() { printf '\033[36m== %s\033[0m\n' "$*"; }
ok() { printf 'ok   %s\n' "$*"; }
bad() {
  printf '\033[31mFAIL %s\033[0m\n' "$*"
  failures=$((failures + 1))
  diagnostics "pview-fail$failures"
}
warn() { echo "::warning::$*"; }
check() { # check "description" command...
  local what=$1
  shift
  if "$@"; then ok "$what"; else bad "$what"; fi
}
shot() { "$ADB" exec-out screencap -p > "$OUT/$1" && echo "screenshot: $OUT/$1"; }
phpn_log() { "$ADB" logcat -d -s phpn:I 2>/dev/null || true; }
in_log() { phpn_log | grep -F -- "$1" > /dev/null; }
count_log() { phpn_log | grep -cF -- "$1"; }
tree() { "$ADB" logcat -d -v raw -s phpn:I 2>/dev/null | awk '/^window "/ { t = "" } { t = t $0 "\n" } END { printf "%s", t }'; }
in_tree() { tree | grep -F -- "$1" > /dev/null; }
running() { [ -n "$("$ADB" shell pidof "$PKG" 2>/dev/null | tr -d '\r')" ]; }
focus() { "$ADB" shell dumpsys window 2>/dev/null | grep -Eo 'mCurrentFocus=[^}]*' | head -1; }
popup_focused() { focus | grep -q PopupWindow; }
app_focused() { focus | grep -q "$PKG" && ! popup_focused; }
ime_shown() { "$ADB" shell dumpsys input_method 2>/dev/null | grep 'mInputShown=true' > /dev/null; }
ime_hidden() { ! ime_shown; }
no_crash() {
  "$ADB" logcat -d -b crash > "$OUT/logcat-crash.txt" 2>/dev/null
  "$ADB" logcat -d > "$OUT/logcat-main.txt" 2>/dev/null
  ! grep -q "$PKG" "$OUT/logcat-crash.txt" && ! grep -Eq ">>> $PKG <<<|Process $PKG .*has died" "$OUT/logcat-main.txt"
}

# the UI's geometry (runtime/ui_android.c logs "UI: WxH pixels at X,Y, density D"): DENSITY, LEFT, TOP
geometry() {
  local line
  line=$(phpn_log | grep -Eo 'UI: [0-9]+x[0-9]+ pixels( at [0-9]+,[0-9]+)?, density [0-9.]+' | tail -1)
  [ -n "$line" ] || return 1
  DENSITY=$(echo "$line" | sed -E 's/.*density ([0-9.]+).*/\1/')
  LEFT=0
  TOP=0
  if echo "$line" | grep ' at ' > /dev/null; then
    LEFT=$(echo "$line" | sed -E 's/.* at ([0-9]+),.*/\1/')
    TOP=$(echo "$line" | sed -E 's/.* at [0-9]+,([0-9]+).*/\1/')
  fi
  echo "$line"
}
ui_ready() { geometry > /dev/null; }
# tap X Y — in the app's logical pixels (dp)
tap() {
  local p
  p=$(awk -v x="$1" -v y="$2" -v d="$DENSITY" -v l="$LEFT" -v t="$TOP" 'BEGIN { printf "%d %d", l + x * d + 0.5, t + y * d + 0.5 }')
  dismiss_system_dialogs || true
  # shellcheck disable=SC2086 # "X Y"
  "$ADB" shell input tap $p
  sleep "${3:-1}"
}

# the web view's box in dp (WX WY WW WH) from the accessibility tree; the layout's values without one
web_box() {
  local b
  b=$(tree | grep -Eo 'group "Web page" @[0-9.]+,[0-9.]+ [0-9.]+x[0-9.]+' | tail -1 | sed -E 's/.*@([0-9.]+),([0-9.]+) ([0-9.]+)x([0-9.]+)/\1 \2 \3 \4/')
  # shellcheck disable=SC2086
  set -- ${b:-16 76 368 200}
  WX=$1 WY=$2 WW=$3 WH=$4
  echo "web view box: ${WX},${WY} ${WW}x${WH} dp${b:+ (accessibility tree)}"
}

# pixels of the page's color (#E11D48) inside the web view's box of screenshot $1 (every 2nd pixel) > $2
page_color() {
  php -r '[, $f, $d, $l, $t, $x, $y, $w, $h, $min] = $argv; $i = imagecreatefrompng($f); $n = 0;
    $x0 = (int)($l + $x * $d); $y0 = (int)($t + $y * $d); $x1 = (int)($l + ($x + $w) * $d); $y1 = (int)($t + ($y + $h) * $d);
    for ($yy = $y0; $yy < min($y1, imagesy($i)); $yy += 2) for ($xx = $x0; $xx < min($x1, imagesx($i)); $xx += 2) {
      $c = imagecolorat($i, $xx, $yy);
      $n += abs((($c >> 16) & 255) - 225) < 24 && abs((($c >> 8) & 255) - 29) < 24 && abs(($c & 255) - 72) < 24; }
    echo "$n pixels of #E11D48 in the web view box\n"; exit($n > (int)$min ? 0 : 1);' \
    "$OUT/$1" "$DENSITY" "$LEFT" "$TOP" "$WX" "$WY" "$WW" "$WH" "$2"
}

# uiautomator dump [--windows] -> $OUT/$1; true if it lists an android.webkit.WebView
ui_dump_has_webview() {
  "$ADB" shell rm -f /sdcard/pview-ui.xml > /dev/null 2>&1
  "$ADB" shell uiautomator dump "${@:2}" /sdcard/pview-ui.xml > /dev/null 2>&1
  "$ADB" pull /sdcard/pview-ui.xml "$OUT/$1" > /dev/null 2>&1 || return 1
  grep -q 'class="android.webkit.WebView"' "$OUT/$1"
}

adb_ready || { echo "no booted device"; exit 1; }
"$ADB" logcat -G 8M > /dev/null 2>&1 || true
"$ADB" shell setprop debug.phpn.ui_a11y 1 || true
"$ADB" shell settings put system screen_off_timeout 1800000 > /dev/null 2>&1 || true
"$ADB" shell input keyevent KEYCODE_WAKEUP > /dev/null 2>&1 || true
"$ADB" shell wm dismiss-keyguard > /dev/null 2>&1 || true

# ------------------------------------------------------------------ 1. the native views
log "views: install and launch $APK"
"$ADB" uninstall "$PKG" > /dev/null 2>&1 || true
check "adb install" "$ADB" install -r "$APK"
"$ADB" logcat -c
"$ADB" logcat -b crash -c 2>/dev/null || true
"$ADB" shell am start -W -n "$PKG/android.app.NativeActivity"
check "app started (UI line in logcat)" wait_for 60 ui_ready
check "logcat: a WebView is shown (PlatformViews)" wait_for 30 in_log 'android.webkit.WebView shown'
check "logcat: a VideoView is shown (PlatformViews)" wait_for 15 in_log 'android.widget.VideoView shown'
check "logcat: the page loaded (on_load)" wait_for 30 in_log 'pview: webview load'
check "logcat: the page's JavaScript reached PHP (on_message: ready)" wait_for 30 in_log 'pview: message ready'
popups=$("$ADB" shell dumpsys window windows 2>/dev/null | grep -c 'Window{[^}]*PopupWindow')
check "dumpsys window: two popup windows ($popups)" test "$popups" -ge 2
wait_for 15 in_tree 'group "Web page"' || warn "no accessibility tree in logcat"
web_box
geometry
UI_H=$(phpn_log | grep -Eo 'UI: [0-9]+x[0-9]+ pixels' | tail -1 | sed -E 's/UI: [0-9]+x([0-9]+).*/\1/')
in_log 'pview: video load' || wait_for 20 in_log 'pview: video load' || warn "the video did not load (network?)"
check "logcat: the eval attribute ran in the page (on_result: 42)" wait_for 20 in_log 'pview: webview result 42'
# the map draws OSM raster tiles fetched by PlatformViews.fetch (HttpURLConnection); a fetch needs the network
in_log 'pview: map load' || wait_for 30 in_log 'pview: map load' || warn "no OSM map tiles loaded (network?)"
sleep 2
shot 20-pview.png
check "screenshot: the page's color where the web view is" page_color 20-pview.png 3000
if ui_dump_has_webview 21-ui-unfocused.xml; then
  echo "uiautomator dump lists the web view before it is focused"
else
  echo "uiautomator dump (active window only) does not list the unfocused popup window"
fi

# ------------------------------------------------------------------ 2. keyboard focus into the web view
log "focus: the system's keyboard on, tap the page's text field"
first_ime=""
for ime in $("$ADB" shell ime list -s 2>/dev/null | tr -d '\r'); do
  "$ADB" shell ime enable "$ime" > /dev/null 2>&1 || true
  [ -n "$first_ime" ] || first_ime=$ime
  case $ime in *inputmethod.latin*) first_ime=$ime ;; esac
done
[ -z "$first_ime" ] || "$ADB" shell ime set "$first_ime" > /dev/null 2>&1 || true
"$ADB" shell settings put secure show_ime_with_hard_keyboard 1 > /dev/null 2>&1 || true
tap "$(awk -v x="$WX" -v w="$WW" 'BEGIN { print x + w / 2 }')" "$(awk -v y="$WY" 'BEGIN { print y + 68 }')" 2
check "logcat: the web view took the focus" wait_for 10 in_log 'platform views: web view focused'
check "the focused window is the web view's popup ($(focus))" wait_for 10 popup_focused
check "soft keyboard shown (dumpsys input_method)" wait_for 15 ime_shown
# the keyboard is drawn: the bottom third of the screen differs from the screenshot before the tap
kb_drawn() {
  shot 22-pview-keyboard.png > /dev/null && php -r '[, $f1, $f2] = $argv; $i = imagecreatefrompng($f1); $j = imagecreatefrompng($f2); $n = 0;
    $h = min(imagesy($i), imagesy($j)); $w = min(imagesx($i), imagesx($j));
    for ($y = (int)($h * 0.7); $y < $h - 200; $y += 4) for ($x = 0; $x < $w; $x += 4) $n += imagecolorat($i, $x, $y) !== imagecolorat($j, $x, $y);
    echo "keyboard area: $n pixels differ\n"; exit($n > 2000 ? 0 : 1);' "$OUT/20-pview.png" "$OUT/22-pview-keyboard.png"
}
check "the soft keyboard is drawn (screenshot)" wait_for 10 kb_drawn
ui_shrunk() { phpn_log | grep -Eo 'UI: [0-9]+x[0-9]+ pixels' | tail -1 | awk -F'[ x]' -v h="$UI_H" '{ exit !($3 < h) }'; }
wait_for 5 ui_shrunk && echo "the UI shrank above the keyboard: $(geometry)" || warn "the UI did not shrink above the keyboard"
"$ADB" shell input text 'hello%sweb'
check "typed text reached the page and came back (on_message: typed:hello web)" wait_for 15 in_log 'pview: message typed:hello web'
check "accessibility tree: the app shows the typed text" wait_for 10 in_tree 'Typed in the page: hello web'
shot 23-pview-typed.png
check "uiautomator dump: android.webkit.WebView in the focused window" ui_dump_has_webview 24-ui-focused.xml
"$ADB" shell input keyevent KEYCODE_BACK
check "Back: the keyboard hidden" wait_for 10 ime_hidden
check "Back: the web view gave the focus back to the app ($(focus))" wait_for 10 app_focused
check "Back: the app is still running" running
check "Back: the web view is still shown" test "$("$ADB" shell dumpsys window windows 2>/dev/null | grep -c 'Window{[^}]*PopupWindow')" -ge 2

log "focus: a tap on the app's surface takes the focus back"
before=$(count_log 'platform views: web view unfocused')
tap "$(awk -v x="$WX" -v w="$WW" 'BEGIN { print x + w / 2 }')" "$(awk -v y="$WY" 'BEGIN { print y + 68 }')" 2
check "tap on the page: focused again" wait_for 10 popup_focused
tap "$(awk -v x="$WX" -v w="$WW" 'BEGIN { print x + w / 2 }')" 30 2 # the app bar
unfocused() { [ "$(count_log 'platform views: web view unfocused')" -gt "$before" ]; }
check "tap on the app bar: the web view unfocused (logcat)" wait_for 10 unfocused
check "tap on the app bar: the app has the focus ($(focus))" wait_for 10 app_focused
check "keyboard hidden" wait_for 10 ime_hidden
shot 25-pview-after.png
check "app still running" running
check "no crash in logcat" no_crash
phpn_log > "$OUT/logcat-pview-phpn.txt"
"$ADB" logcat -d > "$OUT/logcat-pview.txt" 2>/dev/null
"$ADB" shell am force-stop "$PKG"

echo
if [ "$failures" -gt 0 ]; then
  echo "pview: $failures check(s) failed — see $OUT"
  exit 1
fi
echo "pview: all checks passed"
