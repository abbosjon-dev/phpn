<?php
// intl without ICU (docs/language/intl.md): NumberFormatter, Locale, compared with PHP + ICU 74.2
$locs = ['en', 'en_US', 'en_GB', 'de_DE', 'fr', 'fr_FR', 'es', 'ru', 'ru_RU', 'uz', 'uz_UZ', 'uz_Cyrl', 'tr_TR', 'ar', 'ar_SA', 'ja_JP', 'zh_CN', 'en_US_POSIX'];
$vals = [0, 1, -1, 1234, -1234.5, 1234567.891, 0.5, 2.675, 0.125, 1e20, 0.0001, -0.0001, 999.9999, 12345678901234, 1.5, 2.5, 0.005];
foreach ($locs as $l) {
    foreach ([NumberFormatter::DECIMAL, NumberFormatter::CURRENCY, NumberFormatter::PERCENT, NumberFormatter::SCIENTIFIC, NumberFormatter::CURRENCY_ACCOUNTING] as $st) {
        $f = new NumberFormatter($l, $st);
        $o = [];
        foreach ($vals as $v) {
            $o[] = $f->format($v);
        }
        echo "$l/$st: ", implode(' | ', $o), "\n";
    }
    $f = new NumberFormatter($l, NumberFormatter::CURRENCY);
    echo "$l cur: ", $f->formatCurrency(1234.5, 'USD'), ' | ', $f->formatCurrency(1234.5, 'EUR'), ' | ', $f->formatCurrency(1234.5, 'JPY'), ' | ', $f->formatCurrency(-1234.5, 'UZS'), ' | ', $f->formatCurrency(1234.5, 'RUB'), ' | ', $f->getSymbol(NumberFormatter::CURRENCY_SYMBOL), ' ', $f->getSymbol(NumberFormatter::INTL_CURRENCY_SYMBOL), ' ', $f->getTextAttribute(NumberFormatter::CURRENCY_CODE), "\n";
    echo "$l loc: ", $f->getLocale(), ' ', $f->getLocale(Locale::VALID_LOCALE), "\n";
}
$f = new NumberFormatter('en', NumberFormatter::DECIMAL);
$f->setAttribute(NumberFormatter::FRACTION_DIGITS, 2);
echo $f->format(3.14159), ' ', $f->format(3), ' ', $f->getPattern(), "\n";
$f->setAttribute(NumberFormatter::GROUPING_USED, 0);
echo $f->format(1234567.5), "\n";
$f->setAttribute(NumberFormatter::ROUNDING_MODE, NumberFormatter::ROUND_DOWN);
echo $f->format(2.999), "\n";
$f = new NumberFormatter('en', NumberFormatter::PATTERN_DECIMAL, '#,##0.00;(#,##0.00)');
echo $f->format(-5.5), ' ', $f->format(5.5), "\n";
$f = new NumberFormatter('en', NumberFormatter::PATTERN_DECIMAL, '00000');
echo $f->format(42), "\n";
$f = new NumberFormatter('en', NumberFormatter::PATTERN_DECIMAL, '@@@');
echo $f->format(12345), ' ', $f->format(0.0012345), ' ', $f->format(1.5), "\n";
$f = new NumberFormatter('de', NumberFormatter::DECIMAL);
var_dump($f->parse('1.234,56'), $f->parse('-12'), $f->parse('abc'), intl_get_error_code(), intl_get_error_message(), $f->parse('42', NumberFormatter::TYPE_INT64));
$f = new NumberFormatter('en_US', NumberFormatter::CURRENCY);
var_dump($f->parseCurrency('$1,234.50', $cur), $cur);
$f = new NumberFormatter('en', NumberFormatter::PERCENT);
var_dump($f->parse('45%'));
foreach ([NumberFormatter::PARSE_INT_ONLY, NumberFormatter::GROUPING_USED, NumberFormatter::MAX_INTEGER_DIGITS, NumberFormatter::MIN_INTEGER_DIGITS, NumberFormatter::MAX_FRACTION_DIGITS, NumberFormatter::MIN_FRACTION_DIGITS, NumberFormatter::FRACTION_DIGITS, NumberFormatter::MULTIPLIER, NumberFormatter::GROUPING_SIZE, NumberFormatter::ROUNDING_MODE, NumberFormatter::SECONDARY_GROUPING_SIZE] as $a) {
    echo $a, '=', var_export((new NumberFormatter('en', NumberFormatter::CURRENCY))->getAttribute($a), true), ' ';
}
echo "\n";
echo numfmt_format(numfmt_create('ru', NumberFormatter::DECIMAL), 1234.5), "\n";
echo (new NumberFormatter('en', NumberFormatter::DECIMAL))->format(NAN), ' ', (new NumberFormatter('en', NumberFormatter::DECIMAL))->format(INF), ' ', (new NumberFormatter('en', NumberFormatter::DECIMAL))->format(-INF), ' ', (new NumberFormatter('en', NumberFormatter::DECIMAL))->format(-0.0), "\n";

$vals = [0, 1, 2, 3, 11, 12, 13, 21, 22, 23, 100, 101, 111, 999, 1000, 1001, 1234, 2000, 10000, 21000, 100000, 1000000, 1234567, 1000000000, -5, -1234, 0.5, 1.25, 3.14159, 1234567.25, 0.05, 1999, 2024, 1e15];
foreach (['en', 'en_GB', 'ru', 'uz', 'uz_Cyrl', 'de', 'fr', 'es', 'tr', 'ar', 'ja', 'zh'] as $l) {
    foreach ([NumberFormatter::SPELLOUT, NumberFormatter::ORDINAL, NumberFormatter::DURATION] as $st) {
        $f = new NumberFormatter($l, $st);
        $o = [];
        foreach ($vals as $v) {
            $o[] = $f->format($v);
        }
        echo "$l/$st: ", implode(' | ', $o), " ;\n"; // end marker: macOS exec() strips a trailing 0xA0 byte
    }
    $f = new NumberFormatter($l, NumberFormatter::SPELLOUT);
    echo "$l rulesets: ", $f->getTextAttribute(NumberFormatter::DEFAULT_RULESET), "\n";
    foreach (['%spellout-ordinal', '%spellout-numbering-year', '%spellout-cardinal-feminine', '%spellout-ordinal-masculine'] as $rs) {
        $g = new NumberFormatter($l, NumberFormatter::SPELLOUT);
        if (@$g->setTextAttribute(NumberFormatter::DEFAULT_RULESET, $rs)) {
            $o = [];
            foreach ([1, 2, 3, 21, 102, 1999, 2024] as $v) {
                $o[] = $g->format($v);
            }
            echo "$l $rs: ", implode(' | ', $o), "\n";
        }
    }
}
