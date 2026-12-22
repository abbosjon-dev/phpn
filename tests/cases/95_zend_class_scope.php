<?php
// self / static / parent and $this where there is no class scope, Foo::{$name}, $x::class
function show(callable $f): void
{
    try {
        $f();
    } catch (Throwable $e) {
        echo get_class($e), ': ', $e->getMessage(), "\n";
    }
}

class Base { public const A = 'base a'; }
class Foo extends Base
{
    public const BAR = 'bar';
    private const P = 'private';
    public static $sp = 1;
    public static function priv(string $n): string { return static::{$n}; }
}

$n = 'BAR';
var_dump(Foo::{$n}, Foo::{'B' . 'AR'}, (new Foo)::{$n}, Foo::priv('P'), Foo::{strtolower('CLASS')});
show(fn () => Foo::{42});
show(fn () => Foo::{'NOPE'});

$c = function (string $k) { return [self::{$k}, static::{$k}, parent::{$k}]; };
var_dump(Closure::bind($c, null, Foo::class)('A'));

show(function () { $x = 42; return $x::class; });
var_dump((new Foo)::class);

show(function () { unset(Foo::$sp); });

$o = new Foo;
$name = 'o';
var_dump($$name::class);
$x = 'v';
$v = 1;
unset($$x);
var_dump(isset($v));
