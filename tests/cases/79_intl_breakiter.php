<?php
// intl without ICU (docs/language/intl.md): IntlBreakIterator (ICU's break rules: UAX #29 / UAX #14) and
// grapheme_*, compared with PHP + ICU 74.2. Every line ends with " ;" (macOS exec() strips trailing 0xA0 bytes).

function segs(IntlBreakIterator $bi, string $s): string
{
    $bi->setText($s);
    $o = [];
    $p = $bi->first();
    while (($n = $bi->next()) !== IntlBreakIterator::DONE) {
        $o[] = substr($s, $p, $n - $p) . ($bi instanceof IntlRuleBasedBreakIterator ? '{' . $bi->getRuleStatus() . '}' : '');
        $p = $n;
    }
    return implode('|', $o);
}

$texts = [
    "Hello, world! It's 3.14 o'clock. Don't panic.",
    "The quick (\"brown\") fox can't jump 32.3 feet, right?",
    "e-mail: john.doe@example.com, URL https://example.org/a_b?c=1&d=2",
    "Mr. Smith went to Washington. He arrived at 5 p.m. on Jan. 3rd!\nNew paragraph?  Yes...",
    "Привет, мир! Это тест. Ещё одно предложение?",
    "Oʻzbekiston Respublikasi — mustaqil davlat. Toshkent shahri.",
    "Straße, naïve café, coöperate; résumé 1,000,000.50 €",
    "مرحبا بالعالم! هذا اختبار.",
    "שלום עולם, זה מבחן. ה\"ע",
    "한국어 텍스트입니다. 서울특별시!",
    "Emoji 👍🏽 test 👨‍👩‍👧‍👦 family 🇺🇿🇺🇸 flags ❤️ ok",
    "क्षत्रिय नमस्ते दुनिया।",
    "Tab\there\r\nCRLF\rCR\u{2028}LS\u{2029}PS\u{85}NEL end",
    "1st 2nd 3,000 4.5% \$6 (7) [8] {9} 10:30 11/12/2023 #hash @at",
    "\"Quoted.\" (Parenthetical.) 'Single.' «Guillemets.» Ends",
    "a\u{0301}b\u{0308}c \u{1100}\u{1161}\u{11A8} \u{AC00}\u{11A8} e\u{200D}f",
    "",
    "x",
    "   ",
];
$types = ['character' => 'createCharacterInstance', 'word' => 'createWordInstance', 'line' => 'createLineInstance',
    'sentence' => 'createSentenceInstance'];
foreach ($types as $t => $f) {
    echo "== $t ;\n";
    $bi = IntlBreakIterator::$f('en');
    foreach ($texts as $s) {
        echo segs($bi, $s), " ;\n";
    }
}

// locale variants: Japanese / Chinese line breaking, en_US_POSIX words, and locales without own rules
$cjk = "日本語の「テキスト」です。ア、イ・ウー！ 漢字（かんじ）\u{3005}々 中文，标点；测试：“引号”。100円 ﾃｽﾄ";
foreach (['en', 'ja', 'ja_JP', 'zh', 'zh_CN', 'ko', 'ru'] as $loc) {
    $bi = IntlBreakIterator::createLineInstance($loc);
    echo "line $loc: ", segs($bi, $cjk), " ; ", var_export($bi->getLocale(Locale::VALID_LOCALE), true), ' ', var_export($bi->getLocale(Locale::ACTUAL_LOCALE), true), " ;\n";
}
foreach (['en', 'en_US_POSIX', 'de', 'it', 'pt', 'uz', 'tr'] as $loc) {
    $w = IntlBreakIterator::createWordInstance($loc);
    $s = IntlBreakIterator::createSentenceInstance($loc);
    echo "word/sentence $loc: ", segs($w, "can't a.b 1.5 x_y Mr. Ölçek; o'clock? Ναι; σας. ok"), ' / ', segs($s, "Mr. Ölçek; o'clock? Ναι; σας. ok"),
        ' ', var_export($w->getLocale(Locale::VALID_LOCALE), true), ' ', var_export($w->getLocale(Locale::ACTUAL_LOCALE), true), " ;\n";
}

// navigation
$bi = IntlBreakIterator::createWordInstance('en');
var_dump($bi->getText(), $bi->first(), $bi->next(), $bi->current());
var_dump($bi->setText("Hi there, wörld"), $bi->current(), $bi->getText());
$ops = [];
$ops[] = $bi->last();
$ops[] = $bi->next();
$ops[] = $bi->current();
$ops[] = $bi->getRuleStatus();
foreach ([100, -3, 16, 15, 11, 12, 0] as $o) {
    $ops[] = "f$o=" . $bi->following($o) . '/' . $bi->current();
}
foreach ([100, -1, 0, 5, 3, 12, 11] as $o) {
    $ops[] = "p$o=" . $bi->preceding($o) . '/' . $bi->current();
}
foreach ([-1, 4, 3, 12, 11, 100, 16, 0] as $o) {
    $ops[] = "b$o=" . var_export($bi->isBoundary($o), true) . '/' . $bi->current();
}
foreach ([2, -1, 0, -10, 10, 1, 3, -2] as $o) {
    $ops[] = "n$o=" . $bi->next($o) . '/' . $bi->current();
}
$bi->first();
$ops[] = $bi->previous();
$ops[] = $bi->next();
$ops[] = $bi->getRuleStatus();
echo implode(' ', $ops), " ;\n";
var_dump($bi->getRuleStatusVec(), $bi->getLocale(2), $bi->getErrorCode(), $bi->getErrorMessage());

// iteration
$bi->setText("One two. Three!");
foreach ($bi as $k => $v) {
    echo "$k=>$v ";
}
echo ";\n";
$it = $bi->getIterator();
var_dump($it instanceof Iterator, $it->valid(), $it->current(), $it->key());
$it->next();
$it->next();
var_dump($it->current(), $it->key());
foreach ([IntlPartsIterator::KEY_SEQUENTIAL, IntlPartsIterator::KEY_LEFT, IntlPartsIterator::KEY_RIGHT] as $kt) {
    $p = $bi->getPartsIterator($kt);
    foreach ($p as $k => $v) {
        echo "$k=>[$v]", $p->getRuleStatus(), ' ';
    }
    echo get_class($p->getBreakIterator()), ' ', var_export($p->valid(), true), " ;\n";
}
$s = IntlBreakIterator::createSentenceInstance('en');
$s->setText("First one. Second one?\nThird.");
foreach ($s->getPartsIterator() as $k => $v) {
    echo $k, ':', json_encode($v), '{', implode(',', $s->getRuleStatusVec()), '} ';
}
echo ";\n";
$w = IntlBreakIterator::createWordInstance('en');
$w->setText("abc 123 日本 ﾃｽﾄ");
while ($w->next() !== IntlBreakIterator::DONE) {
    echo $w->current(), ':', json_encode($w->getRuleStatusVec()), ' ';
}
echo ";\n";

// code points
$cp = IntlBreakIterator::createCodePointInstance();
var_dump(get_class($cp), $cp->getText(), $cp->first(), $cp->next(), $cp->getLastCodePoint());
var_dump($cp->setText("aé😀b"), $cp->current(), $cp->getLastCodePoint());
$ops = [$cp->next(), $cp->getLastCodePoint(), $cp->next(2), $cp->getLastCodePoint(), $cp->next(5), $cp->current(), $cp->getLastCodePoint(),
    $cp->following(2), $cp->getLastCodePoint(), $cp->following(-1), $cp->current(), $cp->preceding(4), $cp->getLastCodePoint(),
    $cp->preceding(0), $cp->current(), (int)$cp->isBoundary(2), $cp->current(), (int)$cp->isBoundary(3), $cp->previous(),
    $cp->getLastCodePoint(), $cp->last(), $cp->getLastCodePoint(), $cp->previous(), $cp->getLastCodePoint(), $cp->following(100),
    $cp->current(), $cp->preceding(100), $cp->current(), $cp->next(-1), $cp->getLastCodePoint(), $cp->next(0), $cp->getLastCodePoint()];
echo implode(' ', $ops), " ;\n";
foreach ($cp as $k => $v) {
    echo "$k=>$v ";
}
foreach ($cp->getPartsIterator(IntlPartsIterator::KEY_RIGHT) as $k => $v) {
    echo "$k=>", bin2hex($v), ' ';
}
echo ";\n";

// rules
$r = IntlBreakIterator::createWordInstance('en');
var_dump(get_class($r), strlen($r->getRules()) > 1000, str_starts_with($r->getRules(), '!!chain;'), strlen($r->getBinaryRules()) > 1000);
$r2 = new IntlRuleBasedBreakIterator($r->getBinaryRules(), true);
var_dump($r2->getRules() === $r->getRules(), $r2->getLocale(Locale::VALID_LOCALE));
echo segs($r2, "Copy of the rules, 2 words."), " ;\n";
try {
    new IntlRuleBasedBreakIterator("garbage", true);
} catch (IntlException $e) {
    echo get_class($e), ': ', $e->getMessage(), " ;\n";
}

// generated strings (a fixed linear congruential sequence) over characters of every break class
$pool = [0x61, 0x5A, 0x31, 0x39, 0x20, 0x2E, 0x2C, 0x27, 0x22, 0x3A, 0x3B, 0x21, 0x3F, 0x2D, 0x5F, 0x28, 0x29, 0x0A, 0x0D,
    0x09, 0xA0, 0x2019, 0x2018, 0x201C, 0x2014, 0x2026, 0x301, 0x308, 0x200D, 0x200B, 0x2060, 0xAD, 0x5D0, 0x5D1, 0x5F3,
    0x627, 0x661, 0x660, 0x6F1, 0x430, 0x410, 0x3B1, 0x391, 0xE9, 0xC9, 0x1F44D, 0x1F3FD, 0x1F1FA, 0x1F1FF, 0x2764, 0xFE0F,
    0xAC00, 0x1100, 0x1161, 0x11A8, 0x915, 0x94D, 0x937, 0x93F, 0x964, 0x3002, 0xFF0C, 0x300C, 0x300D, 0xFF01, 0x2E, 0x24,
    0x25, 0x20AC, 0x2F, 0x3000, 0x2028, 0x2029, 0x85, 0x0C, 0x2E3A, 0x1F600, 0x1F3F3, 0xFE0E, 0x2E31, 0x3A, 0xFF0E, 0x66B];
$seed = 11;
$rnd = function (int $n) use (&$seed): int {
    $seed = ($seed * 1103515245 + 12345) % 2147483648;
    return intdiv($seed, 65536) % $n;
};
$its = [];
foreach ($types as $t => $f) {
    $its[$t] = IntlBreakIterator::$f('en');
}
$its['line_ja'] = IntlBreakIterator::createLineInstance('ja');
$its['line_zh'] = IntlBreakIterator::createLineInstance('zh');
$its['word_posix'] = IntlBreakIterator::createWordInstance('en_US_POSIX');
$sum = [];
for ($k = 0; $k < 400; $k++) {
    $s = '';
    $len = 1 + $rnd(12);
    for ($i = 0; $i < $len; $i++) {
        $s .= IntlChar::chr($pool[$rnd(count($pool))]);
    }
    $row = [];
    foreach ($its as $t => $bi) {
        $bi->setText($s);
        $b = [];
        foreach ($bi as $pos) {
            $b[] = $pos . '.' . $bi->getRuleStatus();
        }
        $row[] = implode(',', $b);
    }
    echo $k, ' ', bin2hex($s), ' ', implode(' ', $row), " ;\n";
}

// grapheme_*
foreach (["e\u{301}abcdé", "👨‍👩‍👧‍👦🇺🇿x", "क्षत्रिय", "\r\na", "", "abc"] as $s) {
    $parts = function_exists('grapheme_str_split') ? grapheme_str_split($s) : null;
    if ($parts === null) {
        // PHP 8.3: grapheme_str_split() is PHP 8.4; the same clusters with grapheme_extract()
        $parts = [];
        $next = 0;
        while ($next < strlen($s)) {
            $parts[] = grapheme_extract($s, 1, GRAPHEME_EXTR_COUNT, $next, $next);
        }
    }
    echo grapheme_strlen($s), ' ', implode(',', array_map('bin2hex', $parts)), ' ', bin2hex((string)grapheme_substr($s, 1, 2)), ' ',
        bin2hex((string)grapheme_extract($s, 2, GRAPHEME_EXTR_MAXBYTES, 0, $nx)), ' ', $nx, " ;\n";
}

// the title instance (root rules for every locale)
foreach (['en', 'ja', 'xx'] as $loc) {
    $bi = IntlBreakIterator::createTitleInstance($loc);
    echo "title $loc: ", segs($bi, "hello world. It is O'Neil, 3.5 x ÉCOLE d'été"), ' ', var_export($bi->getLocale(Locale::ACTUAL_LOCALE), true), ' ',
        var_export($bi->getLocale(Locale::VALID_LOCALE), true), " ;\n";
}
