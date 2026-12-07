<?php
/**
 * Spoofchecker data (runtime/intl/spoof.h) for runtime/mod_intl_spoof.c and lib/intl_spoof.php (UTS #39):
 *
 *   spoof_conf / spoof_conf_off / spoof_conf_pool  the confusable mappings (prototype strings, UTF-8) of
 *                                                  confusables.txt, sorted by code point: key = cp | length << 21
 *   spoof_sc                                       Script ranges: start | ICU script code << 21
 *   spoof_scx / spoof_scx_pool                     Script_Extensions that differ from the Script: (start, end,
 *                                                  offset of [count, codes...] in the pool)
 *   spoof_ignorable                                Default_Ignorable_Code_Point ranges (start, end)
 *   spoof_soft_dotted                              Soft_Dotted code points
 *   spoof_zeros                                    the zero of each run of decimal digits
 *   spoof_locales                                  the scripts of a locale or script name for setAllowedLocales
 *                                                  ("id:code,code;..."), as ICU's uscript_getCode gives them
 *
 * confusables.txt and ScriptExtensions.txt are those of the host ICU's Unicode version (downloaded from unicode.org
 * once, into the system temp directory); everything else is read from ICU.
 */

declare(strict_types=1);

function spoofUcd(string $path): string
{
    $ver = implode('.', array_slice(IntlChar::getUnicodeVersion(), 0, 3));
    $dir = sys_get_temp_dir() . "/phpn-ucd-$ver";
    @mkdir($dir, 0777, true);
    $file = "$dir/" . basename($path);
    if (!is_file($file)) {
        $url = 'https://www.unicode.org/Public/' . str_replace('VER', $ver, $path);
        $data = @file_get_contents($url);
        if ($data === false || $data === '') {
            fwrite(STDERR, "gen-intl: cannot download $url (put the file into $dir)\n");
            exit(1);
        }
        file_put_contents($file, $data);
    }
    return (string)file_get_contents($file);
}

function genSpoof(string $out, string $stamp): void
{
    // confusables: source > prototype (MA: the single table since Unicode 9)
    $conf = [];
    foreach (explode("\n", spoofUcd('security/VER/confusables.txt')) as $line) {
        $line = preg_replace('/#.*/', '', $line);
        $f = array_map('trim', explode(';', $line));
        if (count($f) < 3 || $f[0] === '') {
            continue;
        }
        $cp = hexdec(ltrim($f[0], "\u{FEFF}"));
        $conf[$cp] = implode('', array_map(fn ($h) => IntlChar::chr(hexdec($h)), preg_split('/\s+/', $f[1])));
    }
    ksort($conf);
    $keys = [];
    $offs = [];
    $pool = '';
    foreach ($conf as $cp => $t) {
        $keys[] = $cp | strlen($t) << 21;
        $offs[] = strlen($pool);
        $pool .= $t;
    }
    // scripts and script extensions
    $sc = [];
    $prev = -1;
    $scOf = [];
    for ($cp = 0; $cp <= 0x10FFFF; $cp++) {
        $s = IntlChar::getIntPropertyValue($cp, IntlChar::PROPERTY_SCRIPT);
        $scOf[$cp] = $s;
        if ($s !== $prev) {
            $sc[] = $cp | $s << 21;
            $prev = $s;
        }
    }
    $scx = [];
    $scxPool = [];
    $setOff = [];
    foreach (explode("\n", spoofUcd('VER/ucd/ScriptExtensions.txt')) as $line) {
        $line = trim(preg_replace('/#.*/', '', $line));
        if ($line === '') {
            continue;
        }
        [$range, $names] = array_map('trim', explode(';', $line));
        $r = explode('..', $range);
        $a = hexdec($r[0]);
        $b = hexdec($r[1] ?? $r[0]);
        $codes = array_map(fn ($n) => IntlChar::getPropertyValueEnum(IntlChar::PROPERTY_SCRIPT, $n), preg_split('/\s+/', $names));
        sort($codes);
        $key = implode(',', $codes);
        if (!isset($setOff[$key])) {
            $setOff[$key] = count($scxPool);
            $scxPool[] = count($codes);
            array_push($scxPool, ...$codes);
        }
        $scx[$a] = [$a, $b, $setOff[$key]];
    }
    ksort($scx);
    // Default_Ignorable_Code_Point, Soft_Dotted, digit zeros
    $ign = [];
    $start = -1;
    $soft = [];
    $zeros = [];
    for ($cp = 0; $cp <= 0x110000; $cp++) {
        $is = $cp <= 0x10FFFF && IntlChar::hasBinaryProperty($cp, IntlChar::PROPERTY_DEFAULT_IGNORABLE_CODE_POINT);
        if ($is && $start < 0) {
            $start = $cp;
        } elseif (!$is && $start >= 0) {
            array_push($ign, $start, $cp - 1);
            $start = -1;
        }
        if ($cp <= 0x10FFFF && IntlChar::hasBinaryProperty($cp, IntlChar::PROPERTY_SOFT_DOTTED)) {
            $soft[] = $cp;
        }
        if ($cp <= 0x10FFFF && IntlChar::charType($cp) === IntlChar::CHAR_CATEGORY_DECIMAL_DIGIT_NUMBER && IntlChar::charDigitValue($cp) === 0) {
            $zeros[] = $cp;
        }
    }
    // the scripts of each locale / script name, probed with ICU's CHAR_LIMIT check on one character of each script
    $samples = [];
    foreach ($scOf as $cp => $s) {
        if ($s > 1 && !isset($samples[$s]) && IntlChar::isdefined($cp) && ($cp < 0xD800 || $cp > 0xDFFF)) {
            $samples[$s] = IntlChar::chr($cp);
        }
    }
    ksort($samples);
    $cands = ResourceBundle::getLocales('');
    foreach (array_keys($samples) as $s) {
        $cands[] = IntlChar::getPropertyValueName(IntlChar::PROPERTY_SCRIPT, $s, IntlChar::SHORT_PROPERTY_NAME);
        $cands[] = IntlChar::getPropertyValueName(IntlChar::PROPERTY_SCRIPT, $s, IntlChar::LONG_PROPERTY_NAME);
    }
    $map = [];
    foreach (array_unique(array_filter($cands)) as $id) {
        $chk = new Spoofchecker();
        $chk->setAllowedLocales($id);
        $chk->setChecks(Spoofchecker::CHAR_LIMIT);
        $got = [];
        foreach ($samples as $s => $ch) {
            if (!$chk->isSuspicious($ch)) {
                $got[] = $s;
            }
        }
        $map[$id] = implode(',', $got);
    }
    // stored: the ids whose scripts differ from those of their parent (sr_Latn: Latin; sr: Cyrillic)
    $entries = [];
    foreach ($map as $id => $scripts) {
        $parent = $id;
        $inherited = null;
        while (($p = strrpos($parent, '_')) !== false) {
            $parent = substr($parent, 0, $p);
            if (isset($map[$parent])) {
                $inherited = $map[$parent];
                break;
            }
        }
        if ($inherited !== $scripts) {
            $entries[] = strtolower($id) . ':' . $scripts;
        }
    }

    $h = "$stamp\n/* UTS #39 data of Unicode " . implode('.', array_slice(IntlChar::getUnicodeVersion(), 0, 3))
        . " for runtime/mod_intl_spoof.c (see tools/gen-intl/spoof.php) */\n";
    $h .= '#define SPOOF_CONF_N ' . count($keys) . "\n";
    $h .= 'static const uint32_t spoof_conf[] = {' . cInts($keys) . "};\n";
    $h .= 'static const uint16_t spoof_conf_off[] = {' . cInts($offs) . "};\n";
    $h .= 'static const char spoof_conf_pool[] = ' . cString($pool) . ";\n";
    $h .= '#define SPOOF_SC_N ' . count($sc) . "\n";
    $h .= 'static const uint32_t spoof_sc[] = {' . cInts($sc) . "};\n";
    $h .= '#define SPOOF_SCX_N ' . count($scx) . "\n";
    $h .= 'static const uint32_t spoof_scx[] = {' . cInts(array_merge(...array_values($scx))) . "};\n";
    $h .= 'static const uint8_t spoof_scx_pool[] = {' . cInts($scxPool) . "};\n";
    $h .= '#define SPOOF_IGNORABLE_N ' . (count($ign) / 2) . "\n";
    $h .= 'static const uint32_t spoof_ignorable[] = {' . cInts($ign) . "};\n";
    $h .= 'static const uint32_t spoof_soft_dotted[] = {' . cInts($soft) . "};\n";
    $h .= 'static const uint32_t spoof_zeros[] = {' . cInts($zeros) . "};\n";
    $h .= 'static const char spoof_locales[] = ' . cString(implode(';', $entries)) . ";\n";
    file_put_contents("$out/spoof.h", $h);
    printf("spoof: %d confusables (%d bytes), %d script ranges, %d extensions, %d locale entries\n", count($keys), strlen($pool),
        count($sc), count($scx), count($entries));
}
