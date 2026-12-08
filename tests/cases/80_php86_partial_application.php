<?php
// PHP 8.6 partial function application: f(1, ?, 3), f(?, ...), named placeholders, methods, static methods,
// bound arguments evaluated once, argument count errors.
// Expected output: produced with PHP 8.6.

function add3(int $a, int $b, int $c = 100): int
{
    return $a + $b + $c;
}

$f = add3(1, ?, 3);
echo $f(2), "\n";
$g = add3(?, ?);
echo $g(1, 2), "\n";
$h = add3(10, ...);
echo $h(20), ' ', $h(20, 30), "\n";
$k = add3(c: 5, a: ?, b: 1);
echo $k(4), "\n";
$r = new ReflectionFunction($f);
echo $r->getNumberOfParameters(), ' ', $r->getNumberOfRequiredParameters(), "\n";
var_dump($f instanceof Closure);

class Calc
{
    public function __construct(private int $base) {}

    public function mul(int $x, int $y): int
    {
        return $this->base * $x * $y;
    }

    public static function neg(int $v): int
    {
        return -$v;
    }

    public function triple(): Closure
    {
        return $this->mul(3, ?);
    }
}

$c = new Calc(2);
$m = $c->mul(3, ?);
echo $m(5), "\n";
echo $c->triple()(4), "\n";
$n = Calc::neg(?);
echo $n(7), "\n";
echo implode(',', array_map(str_pad(?, 3, '0', STR_PAD_LEFT), ['1', '22'])), "\n";
$s = sprintf('%s-%s', ...);
echo $s('a', 'b'), "\n";
$all = max(...);
echo $all(3, 9, 4), "\n";

// bound arguments are evaluated once, when the closure is made
$cnt = 0;
$side = function () use (&$cnt) {
    $cnt++;
    return 5;
};
$p = add3($side(), ?, 0);
echo $p(1), ' ', $p(1), ' calls=', $cnt, "\n";

// the receiver is bound too
$obj = new Calc(10);
$bound = $obj->mul(?, 1);
$obj = new Calc(1000);
echo $bound(2), "\n";

try {
    add3(1, 2, 3, ?);
} catch (ArgumentCountError $e) {
    echo get_class($e), ': ', $e->getMessage(), "\n";
}
try {
    add3(?);
} catch (ArgumentCountError $e) {
    echo $e->getMessage(), "\n";
}
try {
    $f();
} catch (ArgumentCountError $e) {
    echo get_class($e), "\n";
}

// with the pipe operator
echo 'hello' |> str_replace('l', 'L', ?) |> strrev(...), "\n";
echo implode(',', [1, 2, 3] |> array_map(fn ($x) => $x * 2, ?)), "\n";
