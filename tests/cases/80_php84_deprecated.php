<?php
// #[\Deprecated] (PHP 8.4; on constants PHP 8.5): E_USER_DEPRECATED when the function, method or constant is used.
// Expected output: produced with PHP 8.6.

set_error_handler(function (int $no, string $str) {
    echo "[$no] $str\n";
    return true;
});

#[\Deprecated]
function a()
{
    return 1;
}

#[\Deprecated("use b2()", since: "1.2")]
function b()
{
    return 2;
}

#[\Deprecated(since: '2024-01')]
function c()
{
    return 3;
}

#[\Deprecated(message: 'gone soon')]
const OLD = 5;

class K
{
    #[\Deprecated(since: '2.0')]
    public const X = 6;

    #[\Deprecated]
    public function m()
    {
        return 7;
    }

    #[\Deprecated('call n() instead')]
    public static function s()
    {
        return 8;
    }
}

class K2 extends K {}

echo a(), "\n";
echo b(), "\n";
echo c(), "\n";
echo OLD, "\n";
echo K::X, "\n";
echo K2::X, "\n";
echo (new K())->m(), "\n";
echo (new K2())->m(), "\n";
echo K::s(), "\n";
$f = 'a';
echo $f(), "\n";
echo array_sum(array_map(b(...), [1, 2])), "\n";

// the notice comes before the body runs
#[\Deprecated]
function noisy()
{
    echo "body\n";
}

noisy();
