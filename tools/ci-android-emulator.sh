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
# Needs php with gd (pixel checks), adb with one device. Screenshots, logcat and the dev log go to out-dir; after a
# failed check also zz-*.png / zz-*.txt (screenshot, logcat, dumpsys at that moment).
# No fixed waits for the UI where it can be observed: the app prints its accessibility tree to logcat whenever it
# changes (the property debug.phpn.ui_a11y -> PHPN_UI_A11Y, lib/Ui.php) and the script polls it (the sheet is up,
# the task is listed), and polls screenshots (the typed text is in the field, the card is drawn). The input of
# "add a task" is retried once if its result does not show up.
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
# shellcheck source=tools/ci-android-common.sh
. "$ROOT/tools/ci-android-common.sh"

log() { printf '\033[36m== %s\033[0m\n' "$*"; }
ok() { printf 'ok   %s\n' "$*"; }
bad() {
  printf '\033[31mFAIL %s\033[0m\n' "$*"
  failures=$((failures + 1))
  diagnostics "fail$failures"
}
check() { # check "description" command...
  local what=$1
  shift
  if "$@"; then ok "$what"; else bad "$what"; fi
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
  dismiss_system_dialogs || true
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

# true if the two screenshots differ in the rows from Y1 to Y2 (window dp) [and the columns from X1 to X2]
region_differs() {
  local a b
  a=$(px "$(dp "${5:-0}")" "$(dp "$3")")
  b=$(px "$(dp "${6:-W}")" "$(dp "$4")")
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

# the accessibility tree: the app prints it (lib/Ui.php A11y::dump, one node per line) whenever it changes;
# tree = the newest one. A11Y is set once the app is seen printing it (else: the pixel checks alone)
A11Y=""
tree() { "$ADB" logcat -d -v raw -s phpn:I 2>/dev/null | awk '/^window "/ { t = "" } { t = t $0 "\n" } END { printf "%s", t }'; }
has_tree() { tree | grep '^window "' > /dev/null; }
in_tree() { tree | grep -F -- "$1" > /dev/null; }
# the "New task" sheet fully up: its dialog node ("@x,y wxh" in dp) ends at the bottom of the window (H_DP)
sheet_up() {
  tree | grep -Eo 'dialog "New task" @-?[0-9]+,-?[0-9]+ [0-9]+x[0-9]+' | tail -1 |
    awk -F'[ @,x]+' -v H="$H_DP" '{ y = $(NF - 2); h = $NF; ok = h > 0 && y + h <= H + 1.5 } END { exit !ok }'
}
# the UI has settled after a launch: no new "UI:" line for a second, and the main page is in the tree
ui_settled() {
  local a b
  a=$(phpn_log | grep -c 'UI: ')
  sleep 1
  b=$(phpn_log | grep -c 'UI: ')
  [ "$a" = "$b" ] && { [ -z "$A11Y" ] || in_tree 'button "plus"'; }
}
# settled_on TEXT — the tree shows TEXT and stays the same for a second (no animation running)
settled_on() {
  local a
  a=$(tree)
  printf '%s\n' "$a" | grep -F -- "$1" > /dev/null || return 1
  sleep 1
  [ "$(tree)" = "$a" ]
}
# await SECONDS command... — with the tree: polls the command (false if it never got there); without: waits 2 s
await() { if [ -n "$A11Y" ]; then wait_for "$@"; else sleep 2; fi; }
launched() { # launched "description" [seconds] — after a start: the UI line, the tree, a settled UI, its geometry
  check "$1" wait_for "${2:-60}" ui_ready
  if wait_for 15 has_tree; then A11Y=1; else
    A11Y=""
    echo "::warning::no accessibility tree in logcat (setprop debug.phpn.ui_a11y): pixel checks only"
  fi
  wait_for 20 ui_settled || echo "the UI did not settle in 20 s"
  geometry || bad "UI geometry (logcat)"
}

adb_ready || { echo "no booted device"; exit 1; }
"$ADB" logcat -G 8M > /dev/null 2>&1 || true # room for the accessibility trees between `logcat -c` calls
"$ADB" shell setprop debug.phpn.ui_a11y 1 || true
echo "debug.phpn.ui_a11y=$("$ADB" shell getprop debug.phpn.ui_a11y | tr -d '\r')"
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
launched "app started (UI line in logcat)"
shot 01-launch.png

log "app: add a task (FAB, type, Add)"
# the typed text reached the field: its rows differ from the screenshot taken before typing (columns 60..W-60 dp:
# not the blinking caret at the start of the empty field)
typed() { shot 02-typing.png > /dev/null && region_differs "02-field-$1.png" 02-typing.png "H-210" "H-166" 60 "W-60"; }
task_listed() { in_tree 'button "Emulator task'; }
TYPED=""
add_task() { # add_task TRY — one attempt: true once the task is listed (without the tree: after the taps)
  local try=$1
  geometry > /dev/null
  if [ -z "$A11Y" ] || ! sheet_up; then
    tap "W-48" "H-51" 0.3          # + (FAB): the "New task" sheet slides up
    if [ -z "$A11Y" ]; then sleep 2; elif ! wait_for 10 sheet_up; then
      echo "try $try: the sheet did not open"
      return 1
    fi
  fi
  if [ -z "$TYPED" ]; then
    tap "W/2" "H-188" 0.5          # the Task field (the soft keyboard may resize the window)
    shot "02-field-$try.png" > /dev/null
    "$ADB" shell input text 'Emulator%stask'
    if ! wait_for 10 typed "$try"; then
      echo "try $try: the text did not reach the field"
      return 1
    fi
    TYPED=1
  fi
  geometry > /dev/null             # a soft keyboard (if one shows after all) shrinks the UI: the sheet moves up
  tap "W*0.75" "H-261" 1           # the sheet's title: the field loses focus, the keyboard hides
  geometry
  tap "W/2" "H-54" 0.3             # Add
  [ -n "$A11Y" ] || return 0
  wait_for 15 task_listed || { echo "try $try: the task is not in the list"; return 1; }
}
# a retry needs the tree: it tells whether the sheet is still up (then the FAB position is on the sheet)
if ! add_task 1 && [ -n "$A11Y" ]; then
  echo "::warning::add a task: the first try did not get through, retrying the input once"
  diagnostics add-task-try1
  add_task 2
fi
[ -z "$A11Y" ] || check "accessibility tree: the task is listed" task_listed
card_shown() { # the card's surface at (W*0.75, 230 dp), brighter than the page background
  shot 03-task-added.png > /dev/null && CARD_L=$(lum 03-task-added.png "W*0.75" 230) && [ "$CARD_L" -ge 250 ]
}
CARD_L=""
wait_for 10 card_shown
check "a task card is shown (pixel brightness ${CARD_L:-?})" test "${CARD_L:-0}" -ge 250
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
  launched "app started again (UI line in logcat)"
  FULL_H=$WIN_H
  bars_logged() { phpn_log | grep 'system bars: dark status bar' > /dev/null; }
  check "logcat: dark status bar icons requested" wait_for 10 bars_logged
  bars() { shot "$1" > /dev/null && bar_ok "$1" "$2" "$3"; } # bars FILE status|nav light|dark — a new screenshot
  check "status bar: dark icons over the light app bar" wait_for 5 bars 06-bars-light.png status light
  check "navigation bar: dark icons over the light background" wait_for 5 bars 06-bars-light.png nav light

  log "ime: type with the soft keyboard"
  tap "W-48" "H-51" 0.3              # + (FAB): the "New task" sheet
  await 10 sheet_up || bad "the sheet did not open (accessibility tree)"
  tap "W/2" "H-188" 1                # the Task field: the keyboard shows, the UI shrinks (adjustResize)
  check "soft keyboard shown (dumpsys input_method)" wait_for 10 ime_shown
  check "the UI shrank above the keyboard" wait_for 10 shrunk
  geometry
  shot 07-keyboard.png
  "$ADB" shell input text 'Typed%swith%sIME'
  # the sheet (anchored to the bottom of the UI) sits right above the keyboard: its Task field at H-188
  typed_ime() { shot "$2" > /dev/null && region_differs "$1" "$2" "H-210" "H-166"; } # typed_ime BEFORE AFTER
  check "typed text shown in the field" wait_for 10 typed_ime 07-keyboard.png 08-keyboard-typed.png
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
    check "IME text (o'zbek привет) shown in the field" wait_for 10 typed_ime 10-adbkeyboard.png 11-adbkeyboard-typed.png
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
  tap "W-28" 30 0.3                  # the settings icon in the app bar
  await 10 settled_on 'switch "Dark mode"' || bad "the Settings page did not open (accessibility tree)"
  tap "W-53" 105 0.3                 # the "Dark mode" switch
  await 10 in_tree 'switch "Dark mode" checked' || bad "dark mode not switched on (accessibility tree)"
  tap 28 30 0.3                      # back
  await 10 settled_on 'button "plus"' || bad "back on the main page (accessibility tree)"
  bars_dark_logged() { phpn_log | grep 'system bars: light status bar' > /dev/null; }
  check "logcat: light status bar icons requested" wait_for 10 bars_dark_logged
  check "status bar: light icons over the dark app bar" wait_for 5 bars 13-bars-dark.png status dark
  check "navigation bar: light icons over the dark background" wait_for 5 bars 13-bars-dark.png nav dark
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
  launched "dev app UI up" 90
  pid_before=$("$ADB" shell pidof "$DEV_PKG" | tr -d '\r')
  # done_selected FILE — a new screenshot: the "Done" segment brighter than "All" (DONE_L, ALL_L)
  done_selected() {
    shot "$1" > /dev/null || return 1
    DONE_L=$(lum "$1" "$(seg_x 2)" 94)
    ALL_L=$(lum "$1" "$(seg_x 0)" 94)
    [ "$DONE_L" -gt "$ALL_L" ]
  }
  tap "$(seg_x 2)" 94 0.3          # filter: Done (TaskStore state)
  await 10 in_tree 'radiogroup value="Done"' || bad "filter Done (accessibility tree)"
  wait_for 10 done_selected 04-dev-before.png
  check "filter Done selected before the reload (${DONE_L:-?} > ${ALL_L:-?})" test "${DONE_L:-0}" -gt "${ALL_L:-0}"

  log "reload: change views/pages/Home.tpl"
  sed -i "s/{appbar title=t('app.title')}/{appbar title=\"Reloaded on Android\"}/" "$HOME_TPL"
  grep -q 'Reloaded on Android' "$HOME_TPL" || bad "Home.tpl edit"
  rebuilt() { grep -q 'the app reloads' "$OUT/dev.log"; }
  check "dev server rebuilt the app" wait_for 300 rebuilt
  swapped() { phpn_log | grep -E 'hot reload: build [a-z0-9]+-[2-9]' > /dev/null; }
  check "logcat: the new build was swapped in" wait_for 60 swapped
  if [ -n "$A11Y" ]; then
    check "accessibility tree: the new app bar title" wait_for 15 in_tree 'toolbar "Reloaded on Android"'
    check "accessibility tree: state kept (filter Done)" in_tree 'radiogroup value="Done"'
  fi
  bar_changed() { shot 05-dev-after.png > /dev/null && region_differs 04-dev-before.png 05-dev-after.png 0 56; }
  check "the app bar changed" wait_for 15 bar_changed
  wait_for 5 done_selected 05-dev-after.png
  check "state kept: filter Done still selected (${DONE_L:-?} > ${ALL_L:-?})" test "${DONE_L:-0}" -gt "${ALL_L:-0}"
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
