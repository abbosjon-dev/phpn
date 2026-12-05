#!/usr/bin/env bash
# Screenshots of a phpn desktop app on a real display, driven by a PHPN_UI_SCRIPT.
#   tools/desktop-screens.sh SCRIPT OUT_DIR PREFIX COMMAND [ARGS...]
# Runs COMMAND (in OUT_DIR, so the script's "shot" files land there) with PHPN_UI_SCRIPT=SCRIPT; at each
# "mark NAME" the app reports (PHPN_UI_MARKS file), the whole screen is captured as OUT_DIR/PREFIXNAME.png:
#   macOS: screencapture -x;  X11 (Linux, wine under Xvfb): import -window root (ImageMagick), else xwd + convert.
# The script must keep the window still for a moment after each mark (tools/desktop-gallery-demo.txt waits 2.5 s).
# Used by .github/workflows/screenshots.yml (desktop jobs). Exit status: the app's.
set -u
script=$(cd "$(dirname "$1")" && pwd)/$(basename "$1")
out=$2
prefix=$3
shift 3
mkdir -p "$out"
out=$(cd "$out" && pwd)
log="$out/${prefix}stderr.txt"
marks_file="$out/${prefix}marks.txt"
rm -f "$marks_file"

capture() {
    if [ "$(uname)" = Darwin ]; then
        screencapture -x "$1"
    elif command -v import > /dev/null; then
        import -window root "$1"
    else
        xwd -root -silent | convert xwd:- "$1"
    fi
}

(cd "$out" && PHPN_UI_SCRIPT="$script" PHPN_UI_MARKS="$marks_file" "$@" 2> "$log") &
app=$!
seen=0
while :; do
    alive=1
    kill -0 "$app" 2> /dev/null || alive=0
    marks=$(grep -a '^\[ui\] mark ' "$marks_file" 2> /dev/null | tr -d '\r' | sed 's/^\[ui\] mark //')
    n=$(printf '%s' "$marks" | grep -c '' || true)
    while [ "$seen" -lt "$n" ]; do
        seen=$((seen + 1))
        name=$(printf '%s\n' "$marks" | sed -n "${seen}p")
        [ "$alive" = 1 ] || { echo "mark $name: the app has exited, no screenshot"; continue; }
        sleep 0.4
        capture "$out/$prefix$name.png" && echo "screenshot: $prefix$name.png"
    done
    [ "$alive" = 1 ] || break
    sleep 0.1
done
wait "$app"
status=$?
echo "exit status: $status"
cat "$log"
exit "$status"
