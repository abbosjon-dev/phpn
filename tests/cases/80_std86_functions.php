<?php
// standard functions, constants and enums added in PHP 8.3 - 8.6

echo "== array_first / array_last (8.5)\n";
var_dump(array_first([3 => 'a', 1 => 'b']), array_last([3 => 'a', 1 => 'b']), array_first([]), array_last([]));
$a = [1, 2, 3];
unset($a[2]);
var_dump(array_last($a), array_first(['k' => ['x']]));

echo "== array_find & co (8.4)\n";
$people = ['ann' => 31, 'bob' => 17, 'cy' => 45];
var_dump(array_find($people, fn ($age) => $age > 40), array_find_key($people, fn ($age, $name) => strlen($name) === 3 && $age < 20),
    array_any($people, fn ($age) => $age < 18), array_all($people, fn ($age) => $age > 10), array_find([], fn () => true));

echo "== clamp (8.6)\n";
var_dump(clamp(5, 1, 10), clamp(-5, 1, 10), clamp(50, 1, 10), clamp(1.5, 1, 2), clamp('b', 'a', 'c'), clamp('z', 'a', 'c'), clamp(5, 5.0, 10));
var_dump(clamp(NAN, 0, 1));
foreach ([[1, 10, 1], [1, NAN, 2], [1, 0, NAN]] as [$v, $lo, $hi]) {
    try {
        var_dump(clamp($v, $lo, $hi));
    } catch (Throwable $e) {
        echo get_class($e), ': ', $e->getMessage(), "\n";
    }
}

echo "== fpow (8.4)\n";
var_dump(fpow(2, 10), fpow(0, -1), fpow(-8, 1 / 3), fpow(2.5, 2));

echo "== round modes (8.4)\n";
foreach ([2.5, -2.5, 1.55, -1.55, 0.285, 1.005, 5.045, 5.055, 3] as $v) {
    $row = [];
    foreach (RoundingMode::cases() as $m) {
        $row[] = $m->name . '=' . round($v, $v === 1.55 || $v === -1.55 ? 1 : ($v > 1 && $v < 6 && $v != 2.5 ? 2 : 0), $m);
    }
    echo $v, ': ', implode(' ', $row), "\n";
}
var_dump(round(1234.5678, -2), round(-0.5), round(0.49999999999999994), round(1.95583, 2), round(5.0449999, 2), round(1241757, -3));
var_dump(round(2.5, 0, PHP_ROUND_HALF_EVEN), round(-1.5, 0, PHP_ROUND_HALF_ODD), round(1.45, 1, PHP_ROUND_HALF_DOWN));
try {
    round(1.5, 0, 99);
} catch (ValueError $e) {
    echo $e->getMessage(), "\n";
}
var_dump(number_format(1234.5678, -2), number_format(0.285, 2), number_format(-0.4), number_format(1.005, 2));

echo "== trim with form feed (8.6)\n";
var_dump(trim("\f x \f"), rtrim("a\f"), ltrim("\fa"), trim("\f", ''));

echo "== str_increment / str_decrement (8.3)\n";
foreach (['a', 'Az', 'zz', 'Zz', '9', 'a9', 'zZ9'] as $s) {
    echo $s, ' -> ', str_increment($s), ' -> ', str_decrement(str_increment($s)), "\n";
}
foreach (['b', 'Ba', 'aaa', '10', 'AAa'] as $s) {
    echo $s, ' -> ', str_decrement($s), "\n";
}
foreach ([fn () => str_increment(''), fn () => str_increment('a-b'), fn () => str_decrement('a'), fn () => str_decrement('0'), fn () => str_decrement('A')] as $f) {
    try {
        var_dump($f());
    } catch (ValueError $e) {
        echo $e->getMessage(), "\n";
    }
}

echo "== handlers (8.5)\n";
var_dump(get_error_handler(), get_exception_handler());
set_error_handler(fn () => true);
var_dump(get_error_handler() instanceof Closure);
set_exception_handler('strlen');
var_dump(get_exception_handler());
restore_exception_handler();
restore_error_handler();
var_dump(get_exception_handler(), get_error_handler());

echo "== constants and enums\n";
var_dump(ARRAY_FILTER_USE_VALUE, ARRAY_FILTER_USE_KEY, ARRAY_FILTER_USE_BOTH);
var_dump(array_filter([1, 0, 2], fn ($v) => $v, ARRAY_FILTER_USE_VALUE));
try {
    array_filter([1], null, 5);
} catch (ValueError $e) {
    echo $e->getMessage(), "\n";
}
var_dump(SortDirection::Ascending, SortDirection::cases());
var_dump(is_string(PHP_BUILD_DATE) && PHP_BUILD_DATE !== '');
var_dump(http_get_last_response_headers());
http_clear_last_response_headers();

echo "== DateTime::createFromTimestamp (8.4)\n";
$d = DateTime::createFromTimestamp(1700000000);
echo $d->format('Y-m-d H:i:s.u P'), ' ', get_class($d), "\n";
$d = DateTimeImmutable::createFromTimestamp(1700000000.25);
echo $d->format('Y-m-d H:i:s.u P'), ' ', $d->getMicrosecond(), "\n";
echo DateTimeImmutable::createFromTimestamp(-1.5)->format('Y-m-d H:i:s.u'), "\n";

echo "== pathinfo flags, argument checks (8.6)\n";
foreach (['/a/b.c.txt', 'x', '/a/b', '.hidden', '/'] as $p) {
    echo json_encode([pathinfo($p, PATHINFO_DIRNAME), pathinfo($p, PATHINFO_BASENAME), pathinfo($p, PATHINFO_EXTENSION), pathinfo($p, PATHINFO_FILENAME)]), "\n";
}
foreach ([fn () => pathinfo('a', 0), fn () => pathinfo('a', 3), fn () => pathinfo('a', 16), fn () => array_change_key_case(['A' => 1], 2), fn () => scandir('.', 5)] as $f) {
    try {
        $f();
    } catch (ValueError $e) {
        echo $e->getMessage(), "\n";
    }
}
var_dump(array_change_key_case(['Ab' => 1], CASE_UPPER));

echo "== the PHP version (8.6.x)\n";
var_dump(PHP_MAJOR_VERSION, PHP_MINOR_VERSION, intdiv(PHP_VERSION_ID, 100), PHP_VERSION_ID >= 80600, PHP_EXTRA_VERSION);
var_dump(PHP_VERSION === phpversion(), PHP_VERSION === PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION . '.' . PHP_RELEASE_VERSION . PHP_EXTRA_VERSION);
var_dump(version_compare(PHP_VERSION, '8.6.0', '>='), version_compare(PHP_VERSION, '8.7', '<'), PHP_VERSION_ID === PHP_MAJOR_VERSION * 10000 + PHP_MINOR_VERSION * 100 + PHP_RELEASE_VERSION);
