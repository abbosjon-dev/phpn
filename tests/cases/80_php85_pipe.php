<?php
// PHP 8.5 pipe operator |>: left to right, binds tighter than comparison and looser than '.' and arithmetic.
// Expected output: produced with PHP 8.6.

function double(int $x): int
{
    return $x * 2;
}

class Str
{
    public static function shout(string $s): string
    {
        return strtoupper($s) . '!';
    }

    public function wrap(string $s): string
    {
        return "[$s]";
    }
}

echo 5 |> double(...), "\n";
echo 5 |> double(...) |> double(...), "\n";
echo 'hello' |> strtoupper(...) |> strrev(...), "\n";
echo 'hi' |> Str::shout(...), "\n";
echo 'x' |> (new Str())->wrap(...), "\n";
echo 'abc' |> (fn ($s) => str_repeat($s, 2)), "\n";
$len = 'strlen';
echo 'four' |> $len, "\n";
echo [3, 1, 2] |> array_reverse(...) |> (fn ($a) => implode(',', $a)), "\n";
echo 'a' . 'b' |> strtoupper(...), "\n";      // ('a' . 'b') |> strtoupper(...)
echo 1 + 2 |> double(...), "\n";             // (1 + 2) |> double(...)
var_dump(10 |> double(...) == 20);           // (10 |> double(...)) == 20
var_dump('x' |> is_string(...) && true);

$log = [];
$step = function (string $name) use (&$log) {
    return function ($v) use ($name, &$log) {
        $log[] = $name;
        return $v + 1;
    };
};
echo 0 |> $step('a') |> $step('b') |> $step('c'), "\n";
echo implode(',', $log), "\n";

// with a partial application (PHP 8.6) on the right
echo 'banana' |> str_replace('a', 'o', ?), "\n";
echo implode(' ', [1, 2, 3] |> array_map(fn ($x) => $x * $x, ?)), "\n";

// the callable gets the left side as its only argument
function show(mixed ...$args): string
{
    return json_encode($args);
}

echo [1, 2] |> show(...), "\n";
