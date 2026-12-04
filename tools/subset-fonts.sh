#!/bin/sh
# Regenerates the subset DejaVu fonts embedded into web builds (runtime/web/DejaVuSans*-subset.ttf).
# Needs fonttools (pip install fonttools); phpn itself does not need Python: the result is committed.
#
# The subset keeps what runtime/ui_soft.c (stb_truetype) uses: outlines, metrics, the cmap, kerning (GPOS pair
# adjustments and the legacy 'kern' table, stb falls back to it) and the .notdef box. Hinting, glyph names, GSUB
# and MATH are dropped (stb_truetype ignores them). Glyph bitmaps, advances and kerning are identical to the
# full font for every kept character. A project that uses a character outside the subset gets the full fonts
# (src/Driver.php webFonts()).
set -e
root=$(cd "$(dirname "$0")/.." && pwd)
src=${DEJAVU_DIR:-$root/runtime/web}

# Latin (Basic, Latin-1, Extended-A/B, Extended Additional), spacing modifier letters (Uzbek oʻ gʻ: U+02BB,
# U+02BC), combining diacritics, Greek, Cyrillic + Supplement, General Punctuation, super/subscripts, currency,
# letterlike symbols (№ ™ ℃), number forms (⅓ Ⅻ), arrows, math operators, misc technical (⌘ ⌫ ⏎), box drawing,
# block elements, geometric shapes (● ○ ▲ ◆), a few misc symbols and dingbats used as text icons
# (☀ ☁ ★ ☆ ☐ ☑ ☒ ☺ ♠ ♣ ♥ ♦ ♪ ⚠ ⚡ ✓ ✔ ✕ ✖ ✗ ✘ ❤), the replacement character.
unicodes="U+0000-024F,U+02B0-036F,U+0370-03FF,U+0400-052F,U+1E00-1EFF,U+2000-206F,U+2070-209F,U+20A0-20CF"
unicodes="$unicodes,U+2100-214F,U+2150-218F,U+2190-21FF,U+2200-22FF,U+2300-23FF,U+2500-259F,U+25A0-25FF"
unicodes="$unicodes,U+2600-2613,U+2639-263B,U+2660-266F,U+26A0-26A1,U+2713-2718,U+2764,U+FFFD"

for name in DejaVuSans DejaVuSans-Bold; do
    pyftsubset "$src/$name.ttf" --unicodes="$unicodes" --output-file="$root/runtime/web/$name-subset.ttf" \
        --no-hinting --layout-features=kern --legacy-kern --notdef-outline --no-glyph-names \
        --name-IDs='*' --name-languages='*' --drop-tables+=GSUB,MATH,FFTM
    echo "runtime/web/$name-subset.ttf: $(wc -c < "$root/runtime/web/$name-subset.ttf") bytes"
done
