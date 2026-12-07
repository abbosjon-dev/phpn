<?php
// intl without ICU (docs/language/intl.md): MessageFormatter, compared with PHP + ICU 74.2
date_default_timezone_set('UTC');
$ts = 1700000000;
$cases = [
    ['en', 'Hello {name}, you have {count, plural, =0{no messages} one{# message} other{# messages}}.', [['name' => 'Ann', 'count' => 0], ['name' => 'Bob', 'count' => 1], ['name' => 'Cy', 'count' => 1234]]],
    ['ru', '{n, plural, one{# файл} few{# файла} many{# файлов} other{# файла}}', [['n' => 1], ['n' => 3], ['n' => 5], ['n' => 21], ['n' => 1.5], ['n' => 11]]],
    ['uz', '{n, plural, one{# ta kitob} other{# ta kitob}}', [['n' => 1], ['n' => 7]]],
    ['ar', '{n, plural, zero{لا شيء} one{واحد} two{اثنان} few{# قليلة} many{# كثيرة} other{# أخرى}}', [['n' => 0], ['n' => 1], ['n' => 2], ['n' => 5], ['n' => 11], ['n' => 100]]],
    ['en', '{gender, select, female{She} male{He} other{They}} liked it', [['gender' => 'female'], ['gender' => 'male'], ['gender' => 'x']]],
    ['en', 'The {n, selectordinal, one{#st} two{#nd} few{#rd} other{#th}} place', [['n' => 1], ['n' => 2], ['n' => 3], ['n' => 4], ['n' => 11], ['n' => 22], ['n' => 103]]],
    ['en', '{0} and {1} and {2}', [[1234.5678, 'str', -7], [1e20, 0.1, PHP_INT_MAX]]],
    ['de', '{0, number} | {1, number, integer} | {0, number, percent} | {0, number, currency} | {0, number, #,##0.0}', [[1234.5678, 1234.5678], [-0.25, -0.25]]],
    ['en_US', '{0, number, currency} {0, number, ::currency/EUR} {0, number, ::percent} {0, number, ::.00}', [[1234.5]]],
    ['en_US', '{0, date} | {0, date, short} | {0, date, medium} | {0, date, long} | {0, date, full} | {0, time} | {0, time, short} | {0, date, yyyy-MM-dd HH:mm}', [[$ts]]],
    ['ru', 'Дата: {d, date, long}, время {d, time, short}', [['d' => $ts]]],
    ['fr', '{0, spellout} | {0, ordinal} | {0, duration}', [[42], [1234]]],
    ['en', "It''s '{escaped}' and '{0}' {0} '' 'quoted text' # #", [[5]]],
    ['en', "{n, plural, one{'#' is # } other{'#' are #}}", [['n' => 1], ['n' => 2]]],
    ['en', '{n, plural, offset:1 =0{nobody} =1{only {name}} one{{name} and # other} other{{name} and # others}}', [['n' => 0, 'name' => 'A'], ['n' => 1, 'name' => 'A'], ['n' => 2, 'name' => 'A'], ['n' => 5, 'name' => 'A']]],
    ['en', '{a, plural, other{{b, select, x{X#} other{O#}}}}', [['a' => 3, 'b' => 'x'], ['a' => 4, 'b' => 'y']]],
    ['en', 'missing {x} and {0}', [['y' => 1]]],
    ['en', '{0,choice,0#no files|1#one file|1<many files}', [[0], [1], [5]]],
    ['ja', '{n, plural, other{#個}}', [['n' => 3]]],
    ['en', '{n, number} {n, plural, one{# item} other{# items}}', [['n' => 1.0], ['n' => '1'], ['n' => '2.50']]],
    ['en', '{d, date, medium}', [['d' => new DateTime('2020-02-03 04:05:06', new DateTimeZone('Asia/Tashkent'))]]],
    ['tr', '{n, plural, one{# elma} other{# elma}} {n, number}', [['n' => 1234567]]],
];
foreach ($cases as [$l, $p, $argsets]) {
    $f = new MessageFormatter($l, $p);
    foreach ($argsets as $a) {
        $r = $f->format($a);
        echo "$l: ", var_export($r, true), $r === false ? ' ' . $f->getErrorMessage() : '', "\n";
    }
}
echo MessageFormatter::formatMessage('en', '{0, number, integer} apples', [3.7]), "\n";
echo msgfmt_format_message('de', '{0, number}', [1234.5]), "\n";
$f = new MessageFormatter('en_US', '{0} x {1, number}');
echo $f->getPattern(), ' | ', $f->getLocale(), "\n";
var_dump($f->setPattern('{a} b'), $f->getPattern(), $f->format(['a' => 'z']));
try {
    new MessageFormatter('en', '{0, plural, one{x}');
} catch (Throwable $e) {
    echo get_class($e), ': ', $e->getMessage(), "\n";
}
var_dump(msgfmt_create('en', '{bad'), intl_get_error_code(), intl_get_error_message());
var_dump(MessageFormatter::formatMessage('en', '{0', [1]), intl_get_error_message());
$f = new MessageFormatter('en', '{0, number} items cost {1, number}');
var_dump($f->parse('1,234 items cost 5.5'));
var_dump(MessageFormatter::parseMessage('en', '{0} and {1}', '3 and abc'));
$f = new MessageFormatter('en', 'x');
var_dump($f->format([]), $f->getErrorCode());
