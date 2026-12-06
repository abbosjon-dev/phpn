# shellcheck shell=bash
# Helpers shared by tools/ci-android-emulator.sh and tools/ci-android-screens.sh (sourced; they set ADB and OUT).

# wait_for SECONDS command... — runs the command once a second until it succeeds; false after SECONDS tries
wait_for() {
  local n=$1
  shift
  for _ in $(seq 1 "$n"); do
    "$@" && return 0
    sleep 1
  done
  return 1
}

booted() {
  [ "$("$ADB" shell getprop sys.boot_completed 2>/dev/null | tr -d '\r')" = 1 ] &&
    "$ADB" shell pm path android 2>/dev/null | grep package: > /dev/null # the package manager answers
}

# adb_ready: an adb server, one device online and booted (the emulator action waits for the boot too, but its adb
# connection can drop: "Unable to connect to adb daemon"); restarts the adb server between tries
adb_ready() {
  local try
  for try in 1 2 3; do
    "$ADB" start-server > /dev/null 2>&1 || true
    if timeout 120 "$ADB" wait-for-device && wait_for 300 booted; then
      echo "device ready: $("$ADB" get-serialno 2>/dev/null)"
      # a cold-booted emulator often has a system app (Pixel Launcher) not responding: its "isn't responding"
      # dialog would take the taps meant for the app under test
      "$ADB" shell settings put global hide_error_dialogs 1 > /dev/null 2>&1 || true
      dismiss_system_dialogs
      return 0
    fi
    echo "::warning::adb: no booted device (try $try), restarting the adb server"
    "$ADB" devices -l || true
    "$ADB" kill-server > /dev/null 2>&1 || true
    sleep 5
  done
  return 1
}

# dismiss_system_dialogs: closes an "App isn't responding" / "App keeps stopping" dialog of another app ("Wait"
# through Back); true when one was closed
dismiss_system_dialogs() {
  local closed=1
  for _ in 1 2 3; do
    "$ADB" shell dumpsys window 2>/dev/null | grep -E 'mCurrentFocus=.*(Application Not Responding|Application Error)' > /dev/null || break
    echo "::warning::closing a system dialog: $("$ADB" shell dumpsys window 2>/dev/null | grep -Eo 'mCurrentFocus=[^}]*' | head -1)"
    "$ADB" shell input keyevent KEYCODE_BACK > /dev/null 2>&1 || true
    sleep 1
    closed=0
  done
  return $closed
}

# diagnostics NAME: a screenshot and the logs, for the CI artifact (after a failure)
diagnostics() {
  local name=$1
  "$ADB" exec-out screencap -p > "$OUT/zz-$name.png" 2>/dev/null || true
  "$ADB" logcat -d > "$OUT/zz-$name-logcat.txt" 2>/dev/null || true
  "$ADB" logcat -d -b crash > "$OUT/zz-$name-logcat-crash.txt" 2>/dev/null || true
  {
    echo "--- dumpsys window (focus)"
    "$ADB" shell dumpsys window 2>/dev/null | grep -E 'mCurrentFocus|mFocusedApp|mInputMethodTarget' || true
    echo "--- dumpsys input_method"
    "$ADB" shell dumpsys input_method 2>/dev/null | grep -E 'mInputShown|mCurMethodId|mServedView' || true
    echo "--- top activity"
    "$ADB" shell dumpsys activity top 2>/dev/null | head -20 || true
  } > "$OUT/zz-$name-dumpsys.txt" 2>&1
  echo "diagnostics: $OUT/zz-$name*"
}
