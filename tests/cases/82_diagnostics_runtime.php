<?php
// The warnings, notices and deprecations PHP 8.6 reports while code runs, captured by an error handler (the
// conformance work against php-src's .phpt tests: docs/language/conformance.md)

set_error_handler(function (int $no, string $msg, string $file, int $line): bool {
    echo "  [$no] $msg (line $line)\n";
    return true;
});

function show(string $title, callable $f): void
{
    echo "$title\n";
    try {
        $r = $f();
        echo '  => ', var_export($r, true), "\n";
    } catch (Throwable $e) {
        echo '  ', get_class($e), ': ', $e->getMessage(), "\n";
    }
}

show('undefined variable', function () {
    return $nope;
});
show('undefined key and property in a compound assignment', function () {
    $a = [];
    $a['x'] += 1;
    $a[3] .= 's';
    $a['y']++;
    $a['w']['v'] += 2;
    $o = new stdClass();
    $o->p .= 'q';
    $o->n++;
    return [$a, (array)$o];
});
show('null as an array offset', function () {
    $a = [];
    $a[null] = 1;
    $k = null;
    $b = [$k => 2];
    return [$a[null], isset($a[null]), array_key_exists(null, $b)];
});
show('constant redefined', function () {
    define('C82_ONE', 1);
    define('C82_ONE', 2);
    return C82_ONE;
});
show('next element occupied', function () {
    $a = [PHP_INT_MAX => 1];
    $a[] = 2;
});
show('array_push past PHP_INT_MAX', function () {
    $a = [PHP_INT_MAX - 1 => 1];
    $a[] = 2;
    array_push($a, 3);
});
show('objects compared with numbers', function () {
    $o = new stdClass();
    return [$o == 1, $o == 2.5, $o < 2, (int)$o, (float)$o];
});
show('lossy float to int', function () {
    $f = 1.5;
    return [$f % 2, 7 % $f, $f | 1, $f << 1, ~$f, '1.5' | 1, str_repeat('x', $f)];
});
show('increment and decrement', function () {
    $s = 'a';
    $s++;
    $e = '';
    $e--;
    $n = null;
    $n--;
    $b = true;
    $b++;
    return [$s, $e, $n, $b];
});
show('string bitwise operators', function () {
    return [bin2hex('ab' & 'c'), bin2hex('ab' | 'c'), bin2hex('ab' ^ 'c'), bin2hex(~'ab')];
});
show('string offsets', function () {
    $s = 'abc';
    return [$s['1x'], $s[1.7], $s[true]];
});
show('base conversion', function () {
    return [bindec('10x1'), hexdec(' ff '), octdec('0o17'), base_convert('z!z', 36, 10)];
});
show('value names in messages', function () {
    return strlen(false === false ? [] : '');
});
