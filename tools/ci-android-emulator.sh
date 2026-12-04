#!/usr/bin/env bash
# shellcheck disable=SC2016 # php -r code in single quotes
# The Tasks example on a running Android emulator or device (CI: .github/workflows/ci.yml, job android-emulator):
#   1. app    — install the APK, launch it, screenshot, add a task with adb input (tap/text), screenshot, check logcat
#               (no soft keyboard: the IMEs are disabled);
#   2. ime    — with the soft keyboard: the system bars' icons are dark over the light theme, tapping the task field
#               shows the keyboard (the UI shrinks), typed text reaches the field, Enter hides the keyboard;
#               non-ASCII text ("o'zbek привет") through ADBKeyBoard, an IME that commits text sent with
#               `am broadcast` (the app gets it like any IME's text; skipped if its APK can't be fetched);
#               dark mode on the Settings page -> light icons over the dark bars;
#   3. reload — `phpn dev --target <target>` (installs the dev APK itself, adb reverse), change views/pages/Home.tpl,
#               wait for the swapped-in build and check that the UI changed while the state (the "Done" filter of
#               TaskStore) and the process were kept.
# Usage: tools/ci-android-emulator.sh <tasks.apk> [out-dir]
#   env: ADB (default: adb from PATH or the SDK), PHPN_TARGET (dev target, default android-x86_64), PHPN_EMU_SKIP_RELOAD=1,
#        PHPN_EMU_SKIP_IME=1, PHPN_ADB_KEYBOARD_APK (path or URL of the ADBKeyBoard APK; default: its GitHub repository)
# Needs php with gd (pixel checks), adb with one device. Screenshots, logcat and the dev log go to out-dir.
# Taps are given in the app's logical pixels (dp): the layout of examples/tasks, measured with the headless backend
# (bin/phpn build examples/tasks --ui headless; PHPN_UI_SCRIPT) — the sheet is anchored to the bottom of the UI.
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

# the app's UI: WIN_W WIN_H (pixels), LEFT TOP (its position on the screen) and DENSITY from the newest
# "UI: WxH pixels at X,Y, density D" line (runtime/ui_android.c logs one whenever the UI's area changes: the
# window's content rect, without the system bars and the soft keyboard); LEFT TOP 0,0 in the older format
geometry() {
  local line
  line=$(phpn_log | grep -Eo 'UI: [0-9]+x[0-9]+ pixels( at [0-9]+,[0-9]+)?, density [0-9.]+' | tail -1)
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
IMES=$("$ADB" shell ime list -s 2>/dev/null | tr -d '\r')
echo "input methods: $(echo "$IMES" | tr '\n' ' ')"
ime_off() {
  for ime in $("$ADB" shell ime list -s 2>/dev/null | tr -d '\r'); do
    "$ADB" shell ime disable "$ime" > /dev/null 2>&1 || true
  done
  "$ADB" shell settings put secure show_ime_with_hard_keyboard 0 > /dev/null 2>&1 || true
}
ime_off

# ------------------------------------------------------------------ 1. the app
log "app: install and launch $APK"
"$ADB" uninstall "$PKG" > /dev/null 2>&1 || true
check "adb install" "$ADB" install -r "$APK"
"$ADB" logcat -c
"$ADB" logcat -b crash -c 2>/dev/null || true
"$ADB" shell am start -W -n "$PKG/android.app.NativeActivity"
check "app started (UI line in logcat)" wait_for 60 ui_ready
sleep 3
geometry || bad "UI geometry (logcat)"
shot 01-launch.png

log "app: add a task (FAB, type, Add)"
tap "W-48" "H-51" 2                # + (FAB): the "New task" sheet
tap "W/2" "H-188" 1                # the Task field (the soft keyboard may resize the window)
"$ADB" shell input text 'Emulator%stask'
sleep 1
shot 02-typing.png
geometry > /dev/null   # a soft keyboard (if one shows after all) shrinks the UI: the sheet moves up
tap "W*0.75" "H-261" 2             # the sheet's title: the field loses focus, the keyboard hides
geometry
tap "W/2" "H-54" 2                 # Add
shot 03-task-added.png
l=$(lum 03-task-added.png "W*0.75" 230)
check "a task card is shown (pixel brightness $l)" test "$l" -ge 250
check "app still running" running "$PKG"
check "no crash in logcat" no_crash "$PKG"
"$ADB" logcat -d > "$OUT/logcat-app.txt" 2>/dev/null
"$ADB" shell am force-stop "$PKG"

# ------------------------------------------------------------------ 2. soft keyboard and system bars
# the status bar band (screen rows 0..TOP) and the navigation bar band (below the UI) of a screenshot:
# "bg lo hi" brightness (median, 1st and 99th percentile) -> true if the icons stand out the right way:
# dark icons over a light band, light icons over a dark one ($3: light|dark — the expected band)
bar_ok() {
  local file=$1 band=$2 want=$3 y1 y2
  if [ "$band" = status ]; then y1=0 y2=$TOP; else y1=$((TOP + WIN_H)) y2=100000; fi
  php -r '[, $f, $y1, $y2, $want, $what] = $argv; $i = imagecreatefrompng($f); $l = [];
    for ($y = (int)$y1; $y < min((int)$y2, imagesy($i)); $y++)
      for ($x = 0; $x < imagesx($i); $x += 2) { $c = imagecolorat($i, $x, $y);
        $l[] = (int)((($c >> 16) & 255) * 0.3 + (($c >> 8) & 255) * 0.59 + ($c & 255) * 0.11); }
    if (count($l) < 100) { echo "$what bar: no band\n"; exit(1); }
    sort($l); $n = count($l); $bg = $l[intdiv($n, 2)]; $lo = $l[intdiv($n, 100)]; $hi = $l[$n - 1 - intdiv($n, 100)];
    echo "$what bar: rows $y1..$y2, background $bg, icons $lo..$hi\n";
    exit($want === "light" ? ($bg >= 160 && $lo <= $bg - 90 ? 0 : 1) : ($bg <= 96 && $hi >= $bg + 90 ? 0 : 1));' \
    "$OUT/$file" "$y1" "$y2" "$want" "$band"
}

ime_shown() { "$ADB" shell dumpsys input_method 2>/dev/null | grep 'mInputShown=true' > /dev/null; }
ime_hidden() { ! ime_shown; }
ui_height() { phpn_log | grep -Eo 'UI: [0-9]+x[0-9]+ pixels' | tail -1 | sed -E 's/UI: [0-9]+x([0-9]+).*/\1/'; }
shrunk() { local h; h=$(ui_height); [ -n "$h" ] && [ "$h" -lt "$FULL_H" ]; }
full() { [ "$(ui_height)" = "$FULL_H" ]; }

# ADBKeyBoard (github.com/senzhk/ADBKeyBoard): `am broadcast -a ADB_INPUT_B64 --es msg <base64>` -> commitText
adb_keyboard() {
  local src=${PHPN_ADB_KEYBOARD_APK:-https://github.com/senzhk/ADBKeyBoard/raw/master/ADBKeyboard.apk}
  local apk="$OUT/ADBKeyboard.apk"
  if [ -f "$src" ]; then cp "$src" "$apk"; else curl -fsSL --retry 2 -o "$apk" "$src" || return 1; fi
  "$ADB" install -r "$apk" > /dev/null || return 1
  # the input method service is registered a moment after the install ("Unknown input method" until then)
  local i
  for i in $(seq 1 20); do
    if "$ADB" shell ime list -a -s 2> /dev/null | grep -q adbkeyboard; then
      "$ADB" shell ime enable com.android.adbkeyboard/.AdbIME > /dev/null \
        && "$ADB" shell ime set com.android.adbkeyboard/.AdbIME > /dev/null && return 0
    fi
    sleep 1
  done
  echo "ADBKeyBoard was installed but not listed as an input method after ${i}s"
  return 1
}

if [ -n "${PHPN_EMU_SKIP_IME:-}" ]; then
  echo "skip the soft keyboard (PHPN_EMU_SKIP_IME)"
else
  log "ime: the system's keyboard back on, light theme: dark icons in the system bars"
  first_ime=""
  for ime in $IMES; do
    "$ADB" shell ime enable "$ime" > /dev/null 2>&1 || true
    [ -n "$first_ime" ] || first_ime=$ime
  done
  # a keyboard rather than e.g. voice input
  if echo "$IMES" | grep -q 'inputmethod.latin'; then first_ime=$(echo "$IMES" | grep 'inputmethod.latin' | head -1); fi
  [ -z "$first_ime" ] || "$ADB" shell ime set "$first_ime" > /dev/null 2>&1 || true
  # the emulator may report a hardware keyboard: show the soft one anyway
  "$ADB" shell settings put secure show_ime_with_hard_keyboard 1 > /dev/null 2>&1 || true
  "$ADB" logcat -c
  "$ADB" shell am start -W -n "$PKG/android.app.NativeActivity"
  check "app started again (UI line in logcat)" wait_for 60 ui_ready
  sleep 3
  geometry || bad "UI geometry (logcat)"
  FULL_H=$WIN_H
  shot 06-bars-light.png
  bars_logged() { phpn_log | grep 'system bars: dark status bar' > /dev/null; }
  check "logcat: dark status bar icons requested" bars_logged
  check "status bar: dark icons over the light app bar" bar_ok 06-bars-light.png status light
  check "navigation bar: dark icons over the light background" bar_ok 06-bars-light.png nav light

  log "ime: type with the soft keyboard"
  tap "W-48" "H-51" 2                # + (FAB): the "New task" sheet
  tap "W/2" "H-188" 1                # the Task field: the keyboard shows, the UI shrinks (adjustResize)
  check "soft keyboard shown (dumpsys input_method)" wait_for 10 ime_shown
  check "the UI shrank above the keyboard" wait_for 10 shrunk
  geometry
  shot 07-keyboard.png
  "$ADB" shell input text 'Typed%swith%sIME'
  sleep 2
  shot 08-keyboard-typed.png
  # the sheet (anchored to the bottom of the UI) sits right above the keyboard: its Task field at H-188
  check "typed text shown in the field" region_differs 07-keyboard.png 08-keyboard-typed.png "H-210" "H-166"
  "$ADB" shell input keyevent KEYCODE_BACK    # Back: the keyboard goes down (the IME takes it), the sheet stays
  check "Back: the keyboard hidden" wait_for 10 ime_hidden
  check "Back: the UI back to its full height" wait_for 10 full
  geometry
  tap "W/2" "H-188" 1                # the field (still focused): the keyboard comes back
  check "tap on the focused field: the keyboard shown again" wait_for 10 ime_shown
  wait_for 10 shrunk
  "$ADB" shell input keyevent KEYCODE_ENTER   # Enter: the field loses the focus, the keyboard hides
  check "Enter: the keyboard hidden" wait_for 10 ime_hidden
  check "Enter: the UI back to its full height" wait_for 10 full
  geometry
  shot 09-keyboard-hidden.png

  log "ime: non-ASCII text from an IME (ADBKeyBoard)"
  if adb_keyboard; then
    tap "W/2" "H-188" 2              # the Task field again (ADBKeyBoard: a small keyboard view)
    geometry
    shot 10-adbkeyboard.png
    msg=$(printf '%s' " o'zbek привет" | base64 | tr -d '\n')
    "$ADB" shell am broadcast -a ADB_INPUT_B64 --es msg "$msg" > /dev/null
    sleep 2
    shot 11-adbkeyboard-typed.png
    check "IME text (o'zbek привет) shown in the field" region_differs 10-adbkeyboard.png 11-adbkeyboard-typed.png "H-210" "H-166"
    tap "W*0.75" "H-261" 2           # the sheet's title: the field loses focus, the keyboard hides
    "$ADB" shell ime set "${first_ime:-com.android.inputmethod.latin/.LatinIME}" > /dev/null 2>&1 || true
    "$ADB" shell ime disable com.android.adbkeyboard/.AdbIME > /dev/null 2>&1 || true
  else
    echo "skip: no ADBKeyBoard APK (PHPN_ADB_KEYBOARD_APK)"
  fi
  geometry
  tap "W*0.75" "H-261" 2             # the sheet's title: the field loses focus
  tap "W/2" "H-54" 2                 # Add
  shot 12-ime-task-added.png

  log "ime: dark mode (Settings) -> light icons over the dark bars"
  geometry
  tap "W-28" 30 2                    # the settings icon in the app bar
  tap "W-53" 105 2                   # the "Dark mode" switch
  tap 28 30 2                        # back
  shot 13-bars-dark.png
  bars_dark_logged() { phpn_log | grep 'system bars: light status bar' > /dev/null; }
  check "logcat: light status bar icons requested" bars_dark_logged
  check "status bar: light icons over the dark app bar" bar_ok 13-bars-dark.png status dark
  check "navigation bar: light icons over the dark background" bar_ok 13-bars-dark.png nav dark
  check "app still running (ime)" running "$PKG"
  check "no crash in logcat (ime)" no_crash "$PKG"
  phpn_log > "$OUT/logcat-ime-phpn.txt"
  "$ADB" logcat -d > "$OUT/logcat-ime.txt" 2>/dev/null
  "$ADB" shell am force-stop "$PKG"
  ime_off
fi

# ------------------------------------------------------------------ 3. hot reload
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
  geometry || bad "UI geometry (dev, logcat)"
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
