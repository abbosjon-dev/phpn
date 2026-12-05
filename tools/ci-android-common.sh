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
      return 0
    fi
    echo "::warning::adb: no booted device (try $try), restarting the adb server"
    "$ADB" devices -l || true
    "$ADB" kill-server > /dev/null 2>&1 || true
    sleep 5
  done
  return 1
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
