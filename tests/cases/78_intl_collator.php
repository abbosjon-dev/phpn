<?php
// intl without ICU (docs/language/intl.md): Collator, compared with PHP + ICU 74.2
$k = fn ($c, $s) => bin2hex($c->getSortKey($s));
$words = ['apple', 'Apple', 'APPLE', 'äpfel', 'Äpfel', 'zebra', 'Zürich', 'cote', 'coté', 'côte', 'côté', 'résumé', 'resume', 'Résumé',
    'naïve', 'naive', 'ñandú', 'nandu', 'chico', 'cosa', 'llama', 'luz', 'oʻrik', 'olma', 'gʻoz', 'go', 'shahar', 'sabzi', 'choy', 'cho',
    'ıspanak', 'ispanak', 'İstanbul', 'Istanbul', 'çay', 'cay', 'şeker', 'seker', 'ğ', 'g', 'Ä', 'ae', 'b', 'a-b', 'ab', 'a b', 'a_b',
    'яблоко', 'Яблоко', 'ёж', 'ежевика', 'еж', 'Москва', 'мост', 'й', 'и', 'apple2', 'apple10', 'apple1', 'x9', 'x10', '٣', '3',
    'Ölçek', 'olcek', 'Ö', 'O', 'ǅ', 'Ǆ', 'ǆ', 'ﬁ', 'fi', 'ⅻ', 'xii', '①', '1', '½', 'Ω', 'ω', 'α', 'Ä€', '$', '€', '@', '!', '?', '',
    'kitob', 'Kitob', 'китоб', 'ўқиш', 'уқиш', 'қалам', 'калам', 'ҳа', 'ха', 'ғоз', 'гоз', 'あい', 'アイ', 'かな', 'がな', 'ｱｲ',
    'مرحبا', 'كتاب', 'ب', 'ا', '한국', '가', 'ㄱ', 'שלום', 'ไทย', 'हिन्दी', '😀', '👍', 'a😀', 'Straße', 'strasse', 'STRASSE', 'ß', 'ss',
    'ĳ', 'ij', 'Æ', 'ae', 'Ø', 'o', 'Å', 'Ł', 'l', 'L·l', 'l·l', 'Œ', 'œuvre', 'oeuvre', "\u{0301}a", "a\u{0301}", 'á', 'A', 'a', '0', '00', '000123', '123',
    '-1', '1.5', '1,5', '+', 'ẞ', 'ſ', 'ǰ', 'ﬀ', 'Ǳ', 'ǈ', 'ŉ', "\t", ' ', "\n", '·', 'ʻ', '’', "'", '"', '`', '´', '¨'];
$locales = ['root', 'en', 'en_US', 'ru', 'uz', 'uz_Cyrl', 'tr', 'es', 'de', 'fr', 'ar', 'ja', 'zh', 'de@collation=phonebook', 'es@collation=traditional', 'en_US_POSIX', 'xx', 'ru_RU', 'fr_CA'];
foreach ($locales as $l) {
    $c = new Collator($l);
    echo "== $l ", $c->getLocale(Locale::ACTUAL_LOCALE), ' ', $c->getLocale(Locale::VALID_LOCALE), "\n";
    $w = array_values(array_filter($words, fn ($x) => !is_numeric($x) && $x !== "a\u{301}"));
    $c->sort($w);
    echo implode('|', $w), "\n";
    $h = '';
    foreach ($words as $x) {
        $h .= $k($c, $x) . ',';
    }
    echo md5($h), "\n";
}
// keys per word (root, ru, uz, tr, es, ja)
foreach (['root', 'ru', 'uz', 'tr', 'es', 'ja', 'ar'] as $l) {
    $c = new Collator($l);
    foreach ($words as $x) {
        echo $l, ' ', json_encode($x), ' ', $k($c, $x), "\n";
    }
}
// attributes
$c = new Collator('en');
foreach ([[Collator::STRENGTH, 0], [Collator::STRENGTH, 1], [Collator::STRENGTH, 3], [Collator::STRENGTH, 15], [Collator::ALTERNATE_HANDLING, Collator::SHIFTED],
    [Collator::CASE_FIRST, Collator::UPPER_FIRST], [Collator::CASE_FIRST, Collator::LOWER_FIRST], [Collator::NUMERIC_COLLATION, Collator::ON], [Collator::FRENCH_COLLATION, Collator::ON]] as [$a, $v]) {
    $c = new Collator('en');
    $c->setAttribute($a, $v);
    $w = array_values(array_filter($words, fn ($x) => !is_numeric($x) && $x !== "a\u{301}"));
    ($a === 1 || ($a === 5 && $v < 2)) || $c->sort($w);
    echo "attr $a=$v: ", implode('|', $w), "\n";
    foreach (['a-B', 'é', 'côté', 'a b', '12', '0012', '123456789012', 'x1y22z333', 'Ab', 'aB', 'ÄB', "a\u{0301}\u{0327}"] as $x) {
        echo ' ', $k($c, $x);
    }
    echo "\n";
}
$c->setStrength(Collator::QUATERNARY);
$c->setAttribute(Collator::ALTERNATE_HANDLING, Collator::SHIFTED);
foreach (['a-b', 'ab', '-a', 'a--b', 'a -b', 'a̐-b'] as $x) {
    echo ' ', $k($c, $x);
}
echo "\n";
$c = new Collator('en');
var_dump($c->compare('a', 'b'), $c->compare('b', 'a'), $c->compare('a', 'A'), $c->compare('á', "a\u{301}"), collator_compare($c, 'x', 'x'));
$a = ['b' => 'banana', 'a' => 'Äpfel', 'c' => 'apple', 'd' => 'Zoo'];
$c->asort($a);
var_dump($a);
$a = ['banana', 'Äpfel', 'apple', 'Zoo'];
collator_sort_with_sort_keys($c, $a);
var_dump($a);
$a = ['10', '9', '2', '1'];
$c->sort($a, Collator::SORT_NUMERIC);
echo implode(',', $a), "\n";
$a = ['10', '9', '2', '1'];
$c->sort($a, Collator::SORT_STRING);
echo implode(',', $a), "\n";
$a = ['10', '9', 'b', 'a'];
$c->sort($a);
echo implode(',', $a), "\n";
var_dump($c->getAttribute(Collator::STRENGTH), $c->setAttribute(Collator::STRENGTH, 99), $c->getErrorCode(), $c->getErrorMessage(), $c->setAttribute(Collator::STRENGTH, Collator::DEFAULT_VALUE), $c->getStrength());
var_dump(collator_get_locale(collator_create('de_DE'), Locale::VALID_LOCALE), collator_get_strength($c));
