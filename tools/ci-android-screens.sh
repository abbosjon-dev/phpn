#!/usr/bin/env bash
# Screenshots of the gallery and Tasks examples on a running Android emulator or device
# (CI: .github/workflows/screenshots.yml, job android):
#   gallery — every bottom tab (Basics / Inputs / Overlays / Lists), light, then dark (the moon in the app bar);
#   tasks   — the main screen after adding three tasks and ticking one (as tools/ios-tasks-demo.txt).
# Usage: tools/ci-android-screens.sh <gallery.apk> <tasks.apk> [out-dir]
#   env: ADB (default: adb from PATH or the SDK)
# Needs adb with one device. Writes gallery-<tab>-<light|dark>.png, tasks.png and logcat files to out-dir.
# Taps are given in the app's logical pixels (dp) as expressions of W and H (the app's area in dp), with the same
# layout rules as tools/ios-gallery-demo.txt: bottom tabs at y = H-32, x = W/8, 3W/8, 5W/8, 7W/8; the dark mode
# switch at (W-30, 30). dp -> screen pixels with the app's logcat line "UI: WxH pixels at X,Y, density D"
# (runtime/ui_android.c). Check coordinates with the headless backend (see tools/ios-gallery-demo.txt).
set -uo pipefail

GALLERY_APK=${1:?usage: tools/ci-android-screens.sh <gallery.apk> <tasks.apk> [out-dir]}
TASKS_APK=${2:?usage: tools/ci-android-screens.sh <gallery.apk> <tasks.apk> [out-dir]}
OUT=${3:-android-screens}
ADB=${ADB:-$(command -v adb || echo "${ANDROID_HOME:-${ANDROID_SDK_ROOT:-}}/platform-tools/adb")}
GALLERY_PKG=com.example.gallery
TASKS_PKG=com.example.tasks
mkdir -p "$OUT"
OUT=$(cd "$OUT" && pwd)
failures=0

log() { printf '\033[36m== %s\033[0m\n' "$*"; }
bad() { printf '\033[31mFAIL %s\033[0m\n' "$*"; failures=$((failures + 1)); }

# shellcheck source=tools/ci-android-common.sh
. "$(dirname "$0")/ci-android-common.sh"

phpn_log() { "$ADB" logcat -d -s phpn:I 2>/dev/null || true; }
# (grep reads all of its input: with pipefail, grep -q could fail the pipe by closing it early)
ui_ready() { phpn_log | grep 'UI: [0-9]*x[0-9]* pixels' > /dev/null; }

# the app prints its accessibility tree (lib/Ui.php) to logcat whenever it changes (the property
# debug.phpn.ui_a11y, set below): tree = the newest one. A11Y is set once a launched app is seen printing it.
A11Y=""
tree() { "$ADB" logcat -d -v raw -s phpn:I 2>/dev/null | awk '/^window "/ { t = "" } { t = t $0 "\n" } END { printf "%s", t }'; }
in_tree() { tree | grep -F -- "$1" > /dev/null; }
unchanged() { # the tree stays the same for a second (no animation running)
  local a
  a=$(tree)
  sleep 1
  [ "$(tree)" = "$a" ]
}
# settle [fallback seconds] — wait until the UI is still (with the tree, at most 10 s), else a fixed wait
settle() { if [ -n "$A11Y" ]; then sleep 0.3 && wait_for 10 unchanged; else sleep "${1:-1.5}"; fi; }

# the app's area from the newest "UI: WxH pixels at X,Y, density D" line: WIN_W WIN_H LEFT TOP DENSITY, W_DP H_DP
geometry() {
  local line
  line=$(phpn_log | grep -Eo 'UI: [0-9]+x[0-9]+ pixels( at [0-9]+,[0-9]+)?, density [0-9.]+' | tail -1)
  [ -n "$line" ] || return 1
  WIN_W=$(echo "$line" | sed -E 's/UI: ([0-9]+)x.*/\1/')
  WIN_H=$(echo "$line" | sed -E 's/UI: [0-9]+x([0-9]+).*/\1/')
  DENSITY=$(echo "$line" | sed -E 's/.*density ([0-9.]+).*/\1/')
  LEFT=0
  TOP=0
  if echo "$line" | grep ' at ' > /dev/null; then
    LEFT=$(echo "$line" | sed -E 's/.* at ([0-9]+),.*/\1/')
    TOP=$(echo "$line" | sed -E 's/.* at [0-9]+,([0-9]+).*/\1/')
  fi
  W_DP=$(awk -v w="$WIN_W" -v d="$DENSITY" 'BEGIN { printf "%.1f", w / d }')
  H_DP=$(awk -v h="$WIN_H" -v d="$DENSITY" 'BEGIN { printf "%.1f", h / d }')
  echo "UI: ${WIN_W}x${WIN_H} px at ($LEFT,$TOP), density $DENSITY -> ${W_DP}x${H_DP} dp"
}

# dp in the app's area -> screen pixels "X Y"
px() { awk -v x="$1" -v y="$2" -v d="$DENSITY" -v l="$LEFT" -v t="$TOP" 'BEGIN { printf "%d %d", l + x * d + 0.5, t + y * d + 0.5 }'; }
# expression of W and H (the app's area in dp), e.g. "W-48" -> number
dp() { awk -v W="$W_DP" -v H="$H_DP" "BEGIN { printf \"%.1f\", $1 }"; }
tap() { # tap X-EXPR Y-EXPR [seconds to wait after, without the tree] — then waits until the UI is still
  local p
  p=$(px "$(dp "$1")" "$(dp "$2")")
  dismiss_system_dialogs || true
  # shellcheck disable=SC2086 # "X Y"
  "$ADB" shell input tap $p
  settle "${3:-1.5}"
}
shot() { "$ADB" exec-out screencap -p > "$OUT/$1" && echo "screenshot: $1"; }

# true if two screenshots differ (a tap that missed leaves the screen unchanged)
differs() { ! cmp -s "$OUT/$1" "$OUT/$2"; }

no_crash() { # no Java/native crash of the package in logcat
  local pkg=$1
  "$ADB" logcat -d -b crash > "$OUT/logcat-crash-$pkg.txt" 2>/dev/null
  "$ADB" logcat -d > "$OUT/logcat-$pkg.txt" 2>/dev/null
  ! grep -q "$pkg" "$OUT/logcat-crash-$pkg.txt" && ! grep -Eq ">>> $pkg <<<|Process $pkg .*has died" "$OUT/logcat-$pkg.txt"
}

launch() { # launch APK PKG: install, start, wait for the UI and read its geometry
  local apk=$1 pkg=$2
  log "$pkg: install and launch $apk"
  "$ADB" uninstall "$pkg" > /dev/null 2>&1 || true
  "$ADB" install -r "$apk" || { bad "adb install $apk"; return 1; }
  "$ADB" logcat -c
  "$ADB" logcat -b crash -c 2>/dev/null || true
  "$ADB" shell am start -W -n "$pkg/android.app.NativeActivity"
  wait_for 60 ui_ready || { bad "$pkg: no UI line in logcat"; return 1; }
  if wait_for 15 in_tree 'window "'; then A11Y=1; else
    A11Y=""
    echo "::warning::$pkg: no accessibility tree in logcat (setprop debug.phpn.ui_a11y): fixed waits"
  fi
  settle 3
  geometry || { bad "$pkg: UI geometry (logcat)"; return 1; }
}

adb_ready || { echo "no booted device"; exit 1; }
"$ADB" logcat -G 8M > /dev/null 2>&1 || true # room for the accessibility trees between `logcat -c` calls
"$ADB" shell setprop debug.phpn.ui_a11y 1 || true
"$ADB" shell wm size
"$ADB" shell wm density
"$ADB" shell settings put system screen_off_timeout 1800000 > /dev/null 2>&1 || true
"$ADB" shell input keyevent KEYCODE_WAKEUP > /dev/null 2>&1 || true
"$ADB" shell wm dismiss-keyguard > /dev/null 2>&1 || true
# a clean status bar: the system's demo mode (fixed clock, full battery, no notifications)
"$ADB" shell settings put global sysui_demo_allowed 1 > /dev/null 2>&1 || true
"$ADB" shell am broadcast -a com.android.systemui.demo -e command enter > /dev/null 2>&1 || true
"$ADB" shell am broadcast -a com.android.systemui.demo -e command clock -e hhmm 0941 > /dev/null 2>&1 || true
"$ADB" shell am broadcast -a com.android.systemui.demo -e command battery -e level 100 -e plugged false > /dev/null 2>&1 || true
"$ADB" shell am broadcast -a com.android.systemui.demo -e command notifications -e visible false > /dev/null 2>&1 || true
# no soft keyboard: `adb shell input text` goes straight to the app and the window keeps its size
for ime in $("$ADB" shell ime list -s 2>/dev/null | tr -d '\r'); do
  "$ADB" shell ime disable "$ime" > /dev/null 2>&1 || true
done
"$ADB" shell settings put secure show_ime_with_hard_keyboard 0 > /dev/null 2>&1 || true

# ------------------------------------------------------------------ gallery
tab_x() { case $1 in basics) echo "W/8" ;; inputs) echo "W*3/8" ;; overlays) echo "W*5/8" ;; lists) echo "W*7/8" ;; esac; }
if launch "$GALLERY_APK" "$GALLERY_PKG"; then
  shot gallery-basics-light.png
  for t in inputs overlays lists; do
    tap "$(tab_x $t)" "H-32"
    shot "gallery-$t-light.png"
  done
  tap "W-30" 30 # dark mode
  shot gallery-lists-dark.png
  for t in overlays inputs basics; do
    tap "$(tab_x $t)" "H-32"
    shot "gallery-$t-dark.png"
  done
  differs gallery-basics-light.png gallery-inputs-light.png || bad "gallery: the Inputs tab did not open"
  differs gallery-lists-light.png gallery-lists-dark.png || bad "gallery: dark mode did not switch"
  no_crash "$GALLERY_PKG" || bad "gallery: crash in logcat"
  "$ADB" shell am force-stop "$GALLERY_PKG"
fi

# ------------------------------------------------------------------ tasks
if launch "$TASKS_APK" "$TASKS_PKG"; then
  shot tasks-empty.png
  n=0
  for text in 'Buy%smilk' 'Try%sphpn%son%sAndroid' 'Call%sthe%sdentist'; do
    n=$((n + 1))
    tap "W-48" "H-51" 1.5   # + (FAB): the "New task" sheet
    tap "W/2" "H-188" 1     # the Task field
    "$ADB" shell input text "$text"
    sleep 0.5               # (the field's text is not in the tree)
    geometry > /dev/null    # a soft keyboard (if one shows after all) shrinks the UI: the sheet moves up
    tap "W*0.75" "H-261" 1  # the sheet's title: the field loses focus, a keyboard hides
    geometry > /dev/null
    tap "W/2" "H-54" 1.5    # Add
    if [ -n "$A11Y" ] && ! wait_for 10 in_tree "list value=\"$n items\""; then
      bad "tasks: task $n not in the list (accessibility tree)"
      diagnostics "tasks-$n"
    fi
  done
  tap 38 360
  sleep 4                   # tick a task; then the "Added: ..." toast (2.4 s) is gone
  shot tasks.png
  differs tasks-empty.png tasks.png || bad "tasks: no task was added"
  no_crash "$TASKS_PKG" || bad "tasks: crash in logcat"
  "$ADB" shell am force-stop "$TASKS_PKG"
fi

"$ADB" shell am broadcast -a com.android.systemui.demo -e command exit > /dev/null 2>&1 || true
echo
if [ "$failures" -gt 0 ]; then
  echo "$failures check(s) failed — see $OUT"
  exit 1
fi
echo "all screenshots taken"
