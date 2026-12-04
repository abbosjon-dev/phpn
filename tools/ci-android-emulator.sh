#!/usr/bin/env bash
# shellcheck disable=SC2016 # php -r code in single quotes
# The Tasks example on a running Android emulator or device (CI: .github/workflows/ci.yml, job android-emulator):
#   1. app    — install the APK, launch it, screenshot, add a task with adb input (tap/text), screenshot, check logcat;
#   2. reload — `phpn dev --target <target>` (installs the dev APK itself, adb reverse), change views/pages/Home.tpl,
#               wait for the swapped-in build and check that the UI changed while the state (the "Done" filter of
#               TaskStore) and the process were kept.
# Usage: tools/ci-android-emulator.sh <tasks.apk> [out-dir]
#   env: ADB (default: adb from PATH or the SDK), PHPN_TARGET (dev target, default android-x86_64), PHPN_EMU_SKIP_RELOAD=1
# Needs php with gd (pixel checks), adb with one device. Screenshots, logcat and the dev log go to out-dir.
# Taps are given in the app's logical pixels (dp): the layout of examples/tasks, measured with the headless backend
# (bin/phpn build examples/tasks --ui headless; PHPN_UI_SCRIPT) — the sheet is anchored to the bottom of the window.
set -uo pipefail

APK=${1:?usage: tools/ci-android-emulator.sh <tasks.apk> [out-dir]}
OUT=${2:-android-emulator}
ADB=${ADB:-$(command -v adb || echo "${ANDROID_HOME:-${ANDROID_SDK_ROOT:-}}/platform-tools/adb")}
export ADB # phpn dev uses the same adb
TARGET=${PHPN_TARGET:-android-x86_64}
ROOT=$(cd "$(dirname "$0")/.." && pwd)
PKG=com.example.tasks
DEV_PKG=com.example.tasksdev
mkdir -p "$OUT"
OUT=$(cd "$OUT" && pwd)
failures=0

log() { printf '\033[36m== %s\033[0m\n' "$*"; }
ok() { printf 'ok   %s\n' "$*"; }
bad() { printf '\033[31mFAIL %s\033[0m\n' "$*"; failures=$((failures + 1)); }
check() { # check "description" command...
  local what=$1
  shift
  if "$@"; then ok "$what"; else bad "$what"; fi
}

# wait_for SECONDS command... — polls once a second
wait_for() {
  local n=$1
  shift
  for _ in $(seq 1 "$n"); do
    "$@" && return 0
    sleep 1
  done
  return 1
}

shot() { "$ADB" exec-out screencap -p > "$OUT/$1" && echo "screenshot: $OUT/$1"; }

phpn_log() { "$ADB" logcat -d -s phpn:I 2>/dev/null || true; }

# the app's window: WIN_W WIN_H (pixels) and DENSITY from its "UI: WxH pixels, density D" line,
# LEFT TOP (screen position) from uiautomator (the decor view's bounds), else just below a 24dp status bar
geometry() {
  local pkg=$1 line bounds
  line=$(phpn_log | grep -o 'UI: [0-9]*x[0-9]* pixels, density [0-9.]*' | tail -1)
  WIN_W=$(echo "$line" | sed -E 's/UI: ([0-9]+)x.*/\1/')
  WIN_H=$(echo "$line" | sed -E 's/UI: [0-9]+x([0-9]+).*/\1/')
  DENSITY=$(echo "$line" | sed -E 's/.*density ([0-9.]+).*/\1/')
  LEFT=0
  TOP=$(awk -v d="$DENSITY" 'BEGIN { printf "%d", 24 * d + 0.5 }')
  if "$ADB" shell uiautomator dump /sdcard/phpn-ui.xml > /dev/null 2>&1; then
    "$ADB" exec-out cat /sdcard/phpn-ui.xml > "$OUT/ui-$pkg.xml" 2>/dev/null
    bounds=$(grep -o "package=\"$pkg\"[^>]*bounds=\"\[[0-9]*,[0-9]*\]" "$OUT/ui-$pkg.xml" | head -1 | grep -o '\[[0-9]*,[0-9]*\]$')
    if [ -n "$bounds" ]; then
      LEFT=$(echo "$bounds" | sed -E 's/\[([0-9]+),.*/\1/')
      TOP=$(echo "$bounds" | sed -E 's/.*,([0-9]+)\]/\1/')
    fi
  fi
  W_DP=$(awk -v w="$WIN_W" -v d="$DENSITY" 'BEGIN { printf "%.1f", w / d }')
  H_DP=$(awk -v h="$WIN_H" -v d="$DENSITY" 'BEGIN { printf "%.1f", h / d }')
  echo "window: ${WIN_W}x${WIN_H} px at ($LEFT,$TOP), density $DENSITY -> ${W_DP}x${H_DP} dp"
  [ -n "$line" ]
}

# dp in the window -> screen pixels (X Y)
px() { awk -v x="$1" -v y="$2" -v d="$DENSITY" -v l="$LEFT" -v t="$TOP" 'BEGIN { printf "%d %d", l + x * d + 0.5, t + y * d + 0.5 }'; }
# expression with W and H (the window in dp), e.g. "W-48" -> number
dp() { awk -v W="$W_DP" -v H="$H_DP" "BEGIN { printf \"%.1f\", $1 }"; }
tap() {
  local p
  p=$(px "$(dp "$1")" "$(dp "$2")")
  # shellcheck disable=SC2086 # "X Y"
  "$ADB" shell input tap $p
  sleep "${3:-1}"
}

# brightness (0..255) of a screenshot pixel given in window dp
lum() {
  local p
  p=$(px "$(dp "$2")" "$(dp "$3")")
  # shellcheck disable=SC2086
  php -r '$i = imagecreatefrompng($argv[1]); $c = imagecolorat($i, (int)$argv[2], (int)$argv[3]);
    echo (int)((($c >> 16) & 255) * 0.3 + (($c >> 8) & 255) * 0.59 + ($c & 255) * 0.11);' "$OUT/$1" $p
}

# true if the two screenshots differ in the rows from Y1 to Y2 (window dp)
region_differs() {
  local a b
  a=$(px 0 "$(dp "$3")")
  b=$(px "$W_DP" "$(dp "$4")")
  # shellcheck disable=SC2086
  php -r '[, $f1, $f2, $x1, $y1, $x2, $y2] = $argv; $i = imagecreatefrompng($f1); $j = imagecreatefrompng($f2); $n = 0;
    for ($y = (int)$y1; $y < min((int)$y2, imagesy($i), imagesy($j)); $y += 2)
      for ($x = (int)$x1; $x < min((int)$x2, imagesx($i), imagesx($j)); $x += 2)
        $n += imagecolorat($i, $x, $y) !== imagecolorat($j, $x, $y);
    echo "$n pixels differ\n"; exit($n > 50 ? 0 : 1);' "$OUT/$1" "$OUT/$2" $a $b
}

# the segmented filter (All / Active / Done): 18dp side padding, a third each; a point beside the label
seg_x() { dp "18 + (W - 36) * ($1 + 0.5) / 3 + 35"; }

no_crash() { # no Java/native crash of the package in logcat
  local pkg=$1
  "$ADB" logcat -d -b crash > "$OUT/logcat-crash.txt" 2>/dev/null
  "$ADB" logcat -d > "$OUT/logcat-main.txt" 2>/dev/null
  ! grep -q "$pkg" "$OUT/logcat-crash.txt" && ! grep -Eq ">>> $pkg <<<|Process $pkg .*has died" "$OUT/logcat-main.txt"
}

running() { [ -n "$("$ADB" shell pidof "$1" 2>/dev/null | tr -d '\r')" ]; }

# (grep reads all of its input: with pipefail, grep -q could fail the pipe by closing it early)
ui_ready() { phpn_log | grep 'UI: [0-9]*x[0-9]* pixels' > /dev/null; }

"$ADB" wait-for-device
"$ADB" shell wm size
"$ADB" shell getprop ro.product.cpu.abilist
"$ADB" shell settings put system screen_off_timeout 1800000 > /dev/null 2>&1 || true
"$ADB" shell input keyevent KEYCODE_WAKEUP > /dev/null 2>&1 || true
"$ADB" shell wm dismiss-keyguard > /dev/null 2>&1 || true
# no soft keyboard: key events from `adb shell input text` go straight to the app (and the window keeps its size)
for ime in $("$ADB" shell ime list -s 2>/dev/null | tr -d '\r'); do
  "$ADB" shell ime disable "$ime" > /dev/null 2>&1 || true
done
"$ADB" shell settings put secure show_ime_with_hard_keyboard 0 > /dev/null 2>&1 || true

# ------------------------------------------------------------------ 1. the app
log "app: install and launch $APK"
"$ADB" uninstall "$PKG" > /dev/null 2>&1 || true
check "adb install" "$ADB" install -r "$APK"
"$ADB" logcat -c
"$ADB" logcat -b crash -c 2>/dev/null || true
"$ADB" shell am start -W -n "$PKG/android.app.NativeActivity"
check "app started (UI line in logcat)" wait_for 60 ui_ready
sleep 3
geometry "$PKG" || bad "window geometry"
shot 01-launch.png

log "app: add a task (FAB, type, Add)"
tap "W-48" "H-51" 2                # + (FAB): the "New task" sheet
tap "W/2" "H-188" 1                # the Task field (the soft keyboard may resize the window)
"$ADB" shell input text 'Emulator%stask'
sleep 1
shot 02-typing.png
if "$ADB" shell dumpsys input_method 2>/dev/null | grep 'mInputShown=true' > /dev/null; then
  "$ADB" shell input keyevent KEYCODE_BACK   # a soft keyboard is up after all: Back hides it (the IME takes it)
  sleep 1
fi
tap "W*0.75" "H-261" 2             # the sheet's title: the field loses focus, the keyboard hides
tap "W/2" "H-54" 2                 # Add
shot 03-task-added.png
l=$(lum 03-task-added.png "W*0.75" 230)
check "a task card is shown (pixel brightness $l)" test "$l" -ge 250
check "app still running" running "$PKG"
check "no crash in logcat" no_crash "$PKG"
"$ADB" logcat -d > "$OUT/logcat-app.txt" 2>/dev/null
"$ADB" shell am force-stop "$PKG"

# ------------------------------------------------------------------ 2. hot reload
if [ -n "${PHPN_EMU_SKIP_RELOAD:-}" ]; then
  echo "skip hot reload (PHPN_EMU_SKIP_RELOAD)"
else
  log "reload: phpn dev --target $TARGET"
  HOME_TPL="$ROOT/examples/tasks/views/pages/Home.tpl"
  cp "$HOME_TPL" "$OUT/Home.tpl.orig"
  "$ADB" uninstall "$DEV_PKG" > /dev/null 2>&1 || true
  "$ADB" logcat -c
  setsid php "$ROOT/bin/phpn" dev --target "$TARGET" "$ROOT/examples/tasks" --package "$DEV_PKG" --name TasksDev \
    -o "$OUT/tasks-dev.apk" > "$OUT/dev.log" 2>&1 < /dev/null &
  dev_pid=$!
  cleanup() {
    cp "$OUT/Home.tpl.orig" "$HOME_TPL"
    kill -TERM -- "-$dev_pid" 2>/dev/null || kill "$dev_pid" 2>/dev/null || true
  }
  trap cleanup EXIT
  installed() { grep -q 'installed and started' "$OUT/dev.log"; }
  check "dev APK built, installed and started" wait_for 600 installed
  check "dev app UI up" wait_for 90 ui_ready
  sleep 3
  geometry "$DEV_PKG" || bad "window geometry (dev)"
  pid_before=$("$ADB" shell pidof "$DEV_PKG" | tr -d '\r')
  tap "$(seg_x 2)" 94 2            # filter: Done (TaskStore state)
  shot 04-dev-before.png
  done_l=$(lum 04-dev-before.png "$(seg_x 2)" 94)
  all_l=$(lum 04-dev-before.png "$(seg_x 0)" 94)
  check "filter Done selected before the reload ($done_l > $all_l)" test "$done_l" -gt "$all_l"

  log "reload: change views/pages/Home.tpl"
  sed -i "s/{appbar title=t('app.title')}/{appbar title=\"Reloaded on Android\"}/" "$HOME_TPL"
  grep -q 'Reloaded on Android' "$HOME_TPL" || bad "Home.tpl edit"
  rebuilt() { grep -q 'the app reloads' "$OUT/dev.log"; }
  check "dev server rebuilt the app" wait_for 300 rebuilt
  swapped() { phpn_log | grep -E 'hot reload: build [a-z0-9]+-[2-9]' > /dev/null; }
  check "logcat: the new build was swapped in" wait_for 60 swapped
  sleep 4
  shot 05-dev-after.png
  check "the app bar changed" region_differs 04-dev-before.png 05-dev-after.png 0 56
  done_l=$(lum 05-dev-after.png "$(seg_x 2)" 94)
  all_l=$(lum 05-dev-after.png "$(seg_x 0)" 94)
  check "state kept: filter Done still selected ($done_l > $all_l)" test "$done_l" -gt "$all_l"
  pid_after=$("$ADB" shell pidof "$DEV_PKG" | tr -d '\r')
  check "same process ($pid_before -> $pid_after)" test -n "$pid_before" -a "$pid_before" = "$pid_after"
  check "no crash in logcat (dev)" no_crash "$DEV_PKG"
  phpn_log > "$OUT/logcat-dev-phpn.txt"
  "$ADB" logcat -d > "$OUT/logcat-dev.txt" 2>/dev/null
fi

echo
if [ "$failures" -gt 0 ]; then
  echo "$failures check(s) failed — see $OUT"
  exit 1
fi
echo "all checks passed"
