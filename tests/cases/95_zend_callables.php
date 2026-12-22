<?php
// array callables, functions that cannot be called dynamically, abstract methods
function show(callable|Closure|string|array|int $f, ...$args): void
{
    try {
        var_dump($f(...$args));
    } catch (Throwable $e) {
        echo get_class($e), ': ', $e->getMessage(), "\n";
    }
}

abstract class A
{
    abstract public function m();
    public static function hello(string $who): string { return "hello $who"; }
}
class B extends A
{
    public function m() { return 'B::m'; }
}
class Magic { public function __call($n, $a) { return "__call $n"; } }

show(fn () => (['A', 'hello'])('x'));
show(fn () => (['A'])('x'));
show(fn () => ([1 => 'A', 2 => 'hello'])('x'));
show(fn () => ([42, 'hello'])('x'));
show(fn () => (['A', 42])('x'));
show('compact', 'x');
show('extract', []);
show('func_get_args');
var_dump(is_callable(['A', 'm']), is_callable([new B, 'm']), is_callable([new Magic, 'anything']));
var_dump(is_callable('func_get_args'));

$cl = function ($x) { return $x * 2; };
var_dump(call_user_func([$cl, '__invoke'], 21));

$f = 'strtoupper';
$g = 'f';
var_dump($$g('abc'));
$m = 'hello';
$mm = 'm';
var_dump(A::$$mm('there'));
var_dump(A::{'hel' . 'lo'}('braces'));

$c2 = clone $cl;
var_dump($c2(5));
