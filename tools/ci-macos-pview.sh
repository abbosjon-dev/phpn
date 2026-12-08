#!/usr/bin/env bash
# examples/pview as a macOS app (Cocoa backend; CI: .github/workflows/ci.yml, job macos-ui): platform views as real
# AppKit views — {webview} a WKWebView, {video} an AVPlayerView, {map} an MKMapView (runtime/ui_cocoa.m, ui_mapkit.m).
# Checks (stdout/stderr of the app, PHPN_UI_TRACE): the three native views are created and placed, the page loads
# (on_load) and its JavaScript reaches PHP through the bridge (on_message "ready"), eval= runs (on_result 42); takes
# screenshots of the window (screencapture -l: with the native views, unlike the app's own "shot") and of the screen.
# Then text input: a second run with tools/pview-input.txt clicks into the page's text field and types (AppKit mouse
# and key events through the window: pview-tap / pview-type), and the page posts the text back (on_message).
# Usage: tools/ci-macos-pview.sh [out-dir]
set -uo pipefail

OUT=${1:-macos-pview}
ROOT=$(cd "$(dirname "$0")/.." && pwd)
mkdir -p "$OUT"
OUT=$(cd "$OUT" && pwd)
failures=0
ok() { printf 'ok   %s\n' "$*"; }
bad() {
  printf 'FAIL %s\n' "$*"
  failures=$((failures + 1))
}
check() {
  local what=$1
  shift
  if "$@"; then ok "$what"; else bad "$what"; fi
}
wait_for() {
  local n=$1
  shift
  for _ in $(seq 1 "$n"); do
    "$@" && return 0
    sleep 1
  done
  return 1
}
in_out() { grep -qF -- "$1" "$OUT/stdout.txt" "$OUT/stderr.txt" 2> /dev/null; }

php "$ROOT/bin/phpn" build "$ROOT/examples/pview" -o "$OUT/pview" || { echo "build failed"; exit 1; }
PHPN_UI_TRACE=1 "$OUT/pview" > "$OUT/stdout.txt" 2> "$OUT/stderr.txt" &
pid=$!
check "app started (window number)" wait_for 30 in_out '[ui] Cocoa: window number'
check "a WKWebView is placed" wait_for 20 in_out 'native WKWebView at'
check "an AVPlayerView is placed" wait_for 10 in_out 'native AVPlayerView at'
check "an MKMapView is placed" wait_for 10 in_out 'native MKMapView at'
check "the page loaded (on_load)" wait_for 30 in_out 'pview: webview load'
check "the page's JavaScript reached PHP (on_message: ready)" wait_for 20 in_out 'pview: message ready'
check "eval= ran in the page (on_result: 42)" wait_for 20 in_out 'pview: webview result 42'
wait_for 20 in_out 'pview: video load' || echo "::warning::the video did not load (network?)"
sleep 5 # map tiles, the video's first frame
win=$(grep -Eo 'window number [0-9]+' "$OUT/stderr.txt" | head -1 | grep -Eo '[0-9]+$')
if [ -n "$win" ] && screencapture -x -o -l "$win" "$OUT/macos-pview.png"; then
  echo "screenshot: $OUT/macos-pview.png"
else
  echo "::warning::screencapture of window $win failed"
fi
screencapture -x "$OUT/macos-pview-screen.png" || echo "::warning::screencapture of the screen failed"
check "app still running" kill -0 "$pid"
kill "$pid" 2> /dev/null
wait "$pid" 2> /dev/null
echo "--- stdout"
cat "$OUT/stdout.txt"
echo "--- stderr (pview lines)"
grep -E 'pview|Cocoa' "$OUT/stderr.txt" | head -60

# text input into the WKWebView (a scripted run: it closes when the script ends)
in_typed() { grep -qF -- "$1" "$OUT/typed-stdout.txt" "$OUT/typed-stderr.txt" 2> /dev/null; }
PHPN_UI_TRACE=1 PHPN_UI_SCRIPT="$ROOT/tools/pview-input.txt" "$OUT/pview" > "$OUT/typed-stdout.txt" 2> "$OUT/typed-stderr.txt" &
pid=$!
check "scripted run: the page loaded" wait_for 40 in_typed 'pview: webview load'
check "scripted run: the click and the text were sent" wait_for 40 in_typed '[ui] mark typed'
win=$(grep -Eo 'window number [0-9]+' "$OUT/typed-stderr.txt" | head -1 | grep -Eo '[0-9]+$')
[ -z "$win" ] || screencapture -x -o -l "$win" "$OUT/macos-pview-typed.png" || echo "::warning::screencapture failed"
grep -E 'pview-(tap|type)' "$OUT/typed-stderr.txt" || true
check "typed text reached the page and came back (on_message: typed:hello web)" wait_for 10 in_typed 'pview: message typed:hello web'
wait_for 30 bash -c "! kill -0 $pid 2> /dev/null" || kill "$pid" 2> /dev/null
wait "$pid" 2> /dev/null
echo
if [ "$failures" -gt 0 ]; then
  echo "macOS pview: $failures check(s) failed"
  exit 1
fi
echo "macOS pview: all checks passed"
