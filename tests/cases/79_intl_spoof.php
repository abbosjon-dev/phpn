<?php
// intl without ICU (docs/language/intl.md): Spoofchecker (UTS #39 confusables, restriction levels, mixed numbers,
// invisible marks, hidden overlays, allowed locales), compared with PHP + ICU 74.2. Lines end with " ;".

set_error_handler(function (int $no, string $msg): bool {
    echo 'warning: ', $msg, " ;\n";
    return true;
});

$sc = new Spoofchecker();
$ids = ['paypal', 'pаypal', 'Ρaypal', 'аррӏе', 'apple', '日本語のカナ', 'abc中', 'abcабв', 'Ꭺbc', '1١', '١٢٣', '۱۲۳', '١۲',
    'i̇', 'ı̇', 'j̇', 'l̇', 'ḃ̇', 'a̐', 'ä̈', 'a͏̈̈', 'abc​', 'Hello', 'ꓐ', 'Ⅹ', 'x̱', "\xff", '', 'tést', 'Straße', 'σοφία',
    'Ελληνικά', 'Привет', 'Oʻzbek', 'ऑ', 'नमस्ते', 'ㄅㄆ中', '한국어', '한국어abc', 'ひらがなabc', 'カタカナ中文', 'Ꮳ', 'ꭰ', 'ab1٢',
    '𝟏𝟐', '1𝟐', 'g̃', 'a̧̧', 'Ǆ', '①②', 'x.y', 'abcא', 'אבג', 'ǉ', 'ſ', 'ⅰ'];
$configs = [
    'default' => fn () => new Spoofchecker(),
    'ascii' => function () {
        $s = new Spoofchecker();
        $s->setRestrictionLevel(Spoofchecker::ASCII);
        return $s;
    },
    'single' => function () {
        $s = new Spoofchecker();
        $s->setRestrictionLevel(Spoofchecker::SINGLE_SCRIPT_RESTRICTIVE);
        return $s;
    },
    'moderate' => function () {
        $s = new Spoofchecker();
        $s->setRestrictionLevel(Spoofchecker::MODERATELY_RESTRICTIVE);
        return $s;
    },
    'minimal+aux' => function () {
        $s = new Spoofchecker();
        $s->setChecks(Spoofchecker::SINGLE_SCRIPT | 0x40000000 | Spoofchecker::MIXED_NUMBERS);
        $s->setRestrictionLevel(Spoofchecker::MINIMALLY_RESTRICTIVE);
        return $s;
    },
    'en,ru' => function () {
        $s = new Spoofchecker();
        $s->setAllowedLocales('en, ru');
        return $s;
    },
    'ja' => function () {
        $s = new Spoofchecker();
        $s->setAllowedLocales('ja_JP');
        $s->setChecks(Spoofchecker::CHAR_LIMIT | 0x40000000 | Spoofchecker::SINGLE_SCRIPT);
        return $s;
    },
    'invisible' => function () {
        $s = new Spoofchecker();
        $s->setChecks(Spoofchecker::INVISIBLE | Spoofchecker::HIDDEN_OVERLAY);
        return $s;
    },
];
foreach ($configs as $name => $make) {
    $chk = $make();
    $o = [];
    foreach ($ids as $id) {
        $r = $chk->isSuspicious($id, $code);
        $o[] = ($r ? 'S' : '-') . $code;
    }
    echo $name, ': ', implode(' ', $o), " ;\n";
}

// locales and scripts for setAllowedLocales
$probe = ['a', 'я', 'α', '中', 'あ', 'ア', '한', 'ا', 'א', 'अ', 'ক', 'ა', 'Ꭰ', '1', "\u{301}", 'ㄅ', 'ก'];
foreach (['Latn', 'Cyrillic', 'xx', 'en_US', 'zh_Hant', 'zh', 'ja,ko', '', 'en, ru', ' , ', 'sr', 'sr_Latn', 'uz_Cyrl', 'uz', 'Hani',
    'en-US', 'EN', 'hi', 'bn', 'ka', 'chr', 'th', 'ar_EG', 'he', 'en,,ru', 'a,ru', 'mn', 'az_Cyrl', 'pa_Arab', 'Greek, Hebrew'] as $l) {
    $s = new Spoofchecker();
    $s->setAllowedLocales($l);
    $r = [];
    foreach ($probe as $c) {
        $r[] = $s->isSuspicious($c, $e) ? "S$e" : '-';
    }
    echo json_encode($l), ': ', implode(' ', $r), " ;\n";
}

// confusables
$pairs = [['paypal', 'pаypal'], ['scope', 'ѕсоре'], ['a', 'b'], ['l', '1'], ['rn', 'm'], ['0', 'O'], ['Ο', 'O'], ['ω', 'w'],
    ['vv', 'w'], ['ǉ', 'lj'], ['é', 'é'], ['ﬁ', 'fi'], ['Ⅹ', 'X'], ['ab​c', 'abc'], ['google', 'ɡооgⅼе'], ['日本', '曰本'],
    ['ー', '一'], ['カ', '力'], ['ロ', '口'], ['㈠', '(一)'], ['ꓐ', 'B'], ['ı̇', 'i'], ['', ''], ['x', ''], ['Ꭺ', 'A'],
    ['۱', '١'], ['5', 'Ƽ'], ['ß', 'β'], ['ɑ', 'α'], ["\xff", "\u{FFFD}"], ['A', 'Α'], ['AB', 'ΑΒ'], ['a.b', 'a·b']];
foreach ($pairs as [$a, $b]) {
    $r = $sc->areConfusable($a, $b, $code);
    echo json_encode($a), ' ', json_encode($b), ' ', var_export($r, true), ' ', $code, " ;\n";
}
foreach ([Spoofchecker::SINGLE_SCRIPT_CONFUSABLE, Spoofchecker::MIXED_SCRIPT_CONFUSABLE, Spoofchecker::WHOLE_SCRIPT_CONFUSABLE,
    Spoofchecker::MIXED_SCRIPT_CONFUSABLE | Spoofchecker::WHOLE_SCRIPT_CONFUSABLE, Spoofchecker::INVISIBLE] as $checks) {
    $s = new Spoofchecker();
    $s->setChecks($checks);
    $code = -1;
    $o = [];
    foreach ([['paypal', 'pаypal'], ['scope', 'ѕсоре'], ['l', 'I'], ['a', 'b']] as [$a, $b]) {
        $o[] = var_export($s->areConfusable($a, $b, $code), true) . $code;
    }
    echo $checks, ': ', implode(' ', $o), " ;\n";
}
$s = new Spoofchecker();
$s->setChecks(0x80000000);
try {
    $s->setRestrictionLevel(5);
} catch (ValueError $e) {
    echo $e->getMessage(), " ;\n";
}

// every confusable of confusables.txt against its prototype, and against the next one (a digest: one line)
$h = '';
$n = 0;
$ascii = array_merge(range('a', 'z'), range('A', 'Z'), range('0', '9'), ['rn', 'vv', '(', '-', '.', ',', "'", '"', '/', '=']);
for ($cp = 0x20; $cp < 0x1FBFF; $cp++) {
    if (($cp >= 0xD800 && $cp <= 0xDFFF) || ($cp >= 0x3400 && $cp <= 0x9FFF) || ($cp >= 0xAC00 && $cp <= 0xD7FF) || ($cp >= 0xE000 && $cp <= 0xF8FF)
        || ($cp >= 0x10000 && $cp < 0x1D400) || !IntlChar::isdefined($cp)) {
        continue;
    }
    $c = IntlChar::chr($cp);
    $r1 = $sc->areConfusable($c, 'l', $e1);
    $r2 = $sc->areConfusable($c, IntlChar::chr($cp + 1) ?? '', $e2);
    $r3 = $sc->isSuspicious("a$c", $e3);
    $h .= "$e1$e2$e3,";
    foreach ($ascii as $a) {
        if ($sc->areConfusable($c, $a)) {
            $h .= $a;
        }
    }
    $n++;
}
echo $n, ' ', md5($h), " ;\n";
