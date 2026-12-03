#!/usr/bin/env bash
# Tur chiqarish (type inference) uchun fuzz: tasodifiy sonli dasturlar PHP va phpn bilan solishtiriladi.
#   tests/fuzz.sh [soni]
set -u
root=$(cd "$(dirname "$0")/.." && pwd)
tmp=$(mktemp -d)
n=${1:-100}
fails=0
for s in $(seq 1 "$n"); do
    php "$root/tests/fuzz_numeric.php" "$s" > "$tmp/t.php"
    php -d xdebug.mode=off -d display_errors=stderr "$tmp/t.php" > "$tmp/exp.txt" 2>/dev/null
    if ! php "$root/bin/phpn" build "$tmp/t.php" -o "$tmp/t" > "$tmp/build.txt" 2>&1; then
        echo "seed $s: build"; head -5 "$tmp/build.txt"; fails=$((fails + 1)); continue
    fi
    "$tmp/t" > "$tmp/act.txt" 2>/dev/null
    if ! cmp -s "$tmp/exp.txt" "$tmp/act.txt"; then
        echo "seed $s: farq"; diff "$tmp/exp.txt" "$tmp/act.txt" | head -8; fails=$((fails + 1))
    fi
done
rm -rf "$tmp"
echo "$n ta dastur, $fails ta farq"
[ "$fails" -eq 0 ]
