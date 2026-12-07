<?php
/**
 * Break iterator data (runtime/intl/brk.h, brk_<variant>.h, brk.json) for runtime/mod_intl_brk.c and
 * lib/intl_brk.php: ICU's compiled rule-based break iterator rules (UAX #29 words / sentences / grapheme clusters,
 * UAX #14 lines, with ICU's tailorings), taken verbatim from IntlRuleBasedBreakIterator::getBinaryRules() of the
 * host ICU. A blob holds the forward state table, the character category trie (UCPTrie), the rule status values and
 * the rule source; the C side runs ICU's state machine over it.
 *
 *   brk.h            the root rules of the four types, and the table of ICU's break iterator locales: for each, the
 *                    locale ICU reports as the actual locale per type and the variant whose rules it uses
 *   brk_<v>.h        the rules of a locale that differ from the root (ja / ko / zh lines, en_US_POSIX words), linked
 *                    when one of the program's locales uses them (brk.json, read by Driver::intlExtraTables)
 *
 * Rules that ICU runs with a dictionary (Thai, Lao, Khmer, Myanmar, Chinese / Japanese words) are not given a
 * dictionary: each run of such characters stays one segment.
 */

declare(strict_types=1);

const BRK_TYPES = ['character' => 'createCharacterInstance', 'word' => 'createWordInstance', 'line' => 'createLineInstance',
    'sentence' => 'createSentenceInstance'];

function genBreak(string $out, string $stamp): void
{
    $generated = array_keys(json_decode((string)file_get_contents("$out/locales.json"), true)['locales']);
    $root = [];
    foreach (BRK_TYPES as $t => $f) {
        $root[$t] = IntlBreakIterator::$f('root')->getBinaryRules();
    }
    // ICU's break iterator locales: those that are their own valid locale for some type
    $set = [];
    foreach (array_merge(ResourceBundle::getLocales(''), $generated) as $l) {
        foreach (BRK_TYPES as $t => $f) {
            $bi = IntlBreakIterator::$f($l);
            $valid = $bi->getLocale(Locale::VALID_LOCALE);
            if ($valid !== '' && $valid !== false) {
                $set[$valid] = true;
            }
        }
    }
    ksort($set);
    // per locale and type: the actual locale and the variant of the rules (root, or a stored variant)
    $variants = [];   // name => [type, blob]
    $byHash = [];
    $rows = [];
    $json = [];
    foreach (array_keys($set) as $l) {
        $row = [$l];
        foreach (BRK_TYPES as $t => $f) {
            $bi = IntlBreakIterator::$f($l);
            $actual = (string)$bi->getLocale(Locale::ACTUAL_LOCALE);
            $blob = $bi instanceof IntlRuleBasedBreakIterator ? $bi->getBinaryRules() : $root[$t];
            $v = '';
            if ($blob !== $root[$t]) {
                $h = md5($blob);
                // stored only when one of the generated locales uses these rules
                $users = array_filter($generated, function ($g) use ($f, $blob) {
                    $b = IntlBreakIterator::$f($g);
                    return $b instanceof IntlRuleBasedBreakIterator && $b->getBinaryRules() === $blob;
                });
                if ($users) {
                    if (!isset($byHash[$h])) {
                        $byHash[$h] = preg_replace('/\W/', '_', $actual) . "_$t";
                        $variants[$byHash[$h]] = [$t, $blob];
                        $json[$byHash[$h]] = array_values($users);
                    }
                    $v = $byHash[$h];
                }
            }
            $row[] = $actual;
            $row[] = $v;
        }
        $rows[] = $row;
    }
    $h = "$stamp\n/* break iterator rules for runtime/mod_intl_brk.c (see tools/gen-intl/brk.php) */\n";
    foreach ($root as $t => $blob) {
        $h .= brkBlob("brk_root_$t", $blob);
    }
    // the (deprecated) title rules: the same for every locale
    $h .= brkBlob('brk_root_title', IntlBreakIterator::createTitleInstance('root')->getBinaryRules());
    $h .= "/* ICU's break iterator locales: id, then per type (character, word, line, sentence) the actual locale and the\n"
        . " * variant of its rules (\"\": the root rules) */\n";
    $h .= "static const char *const brk_locales[][9] = {\n";
    foreach ($rows as $r) {
        $h .= '    {' . implode(', ', array_map(fn ($s) => '"' . $s . '"', $r)) . "},\n";
    }
    $h .= "    {0}};\n";
    file_put_contents("$out/brk.h", $h);
    foreach ($variants as $name => [$t, $blob]) {
        file_put_contents("$out/brk_$name.h", "$stamp\n/* the $t break rules of " . implode(', ', $json[$name])
            . " (linked with those locales: Driver::intlExtraTables) */\n" . brkBlob("phpn_brk_$name", $blob, false));
    }
    file_put_contents("$out/brk.json", json_encode($json, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
    printf("brk: %d bytes of root rules, %d locales, variants: %s\n", array_sum(array_map('strlen', $root)), count($rows),
        implode(', ', array_keys($variants)));
}

/** a blob as a 4-byte aligned C array (the rules are read in place as 16- and 32-bit words) */
function brkBlob(string $name, string $blob, bool $static = true): string
{
    $words = array_values(unpack('V*', str_pad($blob, (strlen($blob) + 3) & ~3, "\0")));
    return ($static ? 'static ' : '') . "const uint32_t {$name}[] = {\n    " . cInts(array_map(fn ($w) => sprintf('0x%x', $w), $words), 12)
        . "};\n#define {$name}_len " . strlen($blob) . "\n";
}
