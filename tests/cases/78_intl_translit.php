<?php
// intl without ICU (docs/language/intl.md): Transliterator, compared with PHP + ICU 74.2
$texts = ['Привет, Мир! Съешь же ещё этих мягких французских булок, да выпей чаю.', 'ЁЛКА Ёлка ЩИ щука Юля', 'Ўзбекистон Республикаси пойтахти Тошкент шаҳри.',
    'Ўзбекистон Ғалаба Шаҳар ёш Ҳаёт чой ЕР ер Енг маъно ҚЎҒИРЧОҚ', 'Oʻzbekiston Respublikasi poytaxti Toshkent shahri. Gʻalaba, choy, yoshlar, Sentabr, yer, ishq.',
    "O'zbekiston g'alaba SHAHAR Shahar CHOY", 'Ærøskøbing straße “quotes” — dash… œuvre ½ ™ © ﬁ ǅ Ł đ Ħ ı', 'Crème brûlée à la française, naïve café, Ñandú, Ğüşİöç',
    'Ελληνικά ΕΛΛΗΝΙΚΑ Αθήνα', '東京 日本語。中国人 東京abc a東京', 'ひらがな カタカナ がっこう きって ｶﾀｶﾅ', '안녕하세요 한국어 서울', 'مرحبا بالعالم', 'שלום עולם',
    'Հայաստան', 'საქართველო', 'हिन्दी नमस्ते', 'Hello Привет 123', ''];
$ids = ['Any-Latin', 'Latin-ASCII', 'Cyrillic-Latin', 'Latin-Cyrillic', 'uz_Cyrl-uz_Latn', 'uz_Latn-uz_Cyrl', 'Any-Latin; Latin-ASCII', 'Any-Latin; Latin-ASCII; Lower()',
    'Any-Lower', 'Any-Upper', 'Title', 'NFD; [:Nonspacing Mark:] Remove; NFC', 'NFD; [:Mn:] Remove; NFC', '[:Latin:] Upper', '[^a-c] Upper', 'Greek-Latin', 'Han-Latin',
    'Hiragana-Katakana', 'Katakana-Hiragana', 'Hiragana-Latin', 'Katakana-Latin', 'Hangul-Latin', 'Arabic-Latin', 'Any-Hex', 'Null', 'Remove', 'Any-NFD', 'NFKC',
    'Latin-ASCII; Any-Upper', 'Cyrillic-Latin; Latin-ASCII'];
foreach ($ids as $id) {
    $t = Transliterator::create($id);
    $inv = $t->createInverse();
    echo "== $id [", $t->id, '] inv=', $inv ? $inv->id : 'null', "\n";
    foreach ($texts as $s) {
        echo '  ', $t->transliterate($s), "\n";
    }
}
foreach (['Bogus-Id', 'Any-Latin; Bogus', ''] as $id) {
    var_dump(Transliterator::create($id), intl_get_error_code(), intl_get_error_message());
}
$t = Transliterator::create('Cyrillic-Latin', Transliterator::REVERSE);
echo $t->id, ' ', $t->transliterate('Privet, mir'), "\n";
echo transliterator_transliterate('Any-Latin', 'Привет', 1, 3), "\n";
var_dump(transliterator_transliterate('Any-Latin', 'Привет', 2, 99), intl_get_error_message());
$r = Transliterator::createFromRules('a > b; c > d; x > \'y z\';');
var_dump($r->id, $r->transliterate('abcxax'));
$r = Transliterator::createFromRules(':: Lower; ä > ae; ö > oe; ü > ue; ß > ss;');
var_dump($r->transliterate('Größe Übung'));
var_dump(Transliterator::createFromRules('a > b; [', 0), intl_get_error_message());
$ids = Transliterator::listIDs();
var_dump(in_array('Any-Latin', $ids), in_array('Latin-ASCII', $ids), in_array('uz_Cyrl-uz_Latn', $ids), in_array('Cyrillic-Latin', $ids));
$t = transliterator_create('Any-Latin');
echo transliterator_transliterate($t, 'Москва'), ' ', transliterator_get_error_code($t), ' ', transliterator_get_error_message($t), "\n";
echo transliterator_create_inverse(transliterator_create('Latin-Cyrillic'))->id, "\n";
