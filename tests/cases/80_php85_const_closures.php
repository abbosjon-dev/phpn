<?php
// PHP 8.5: static closures and first-class callables in constant expressions, final promoted properties,
// array_first() / array_last(), __PROPERTY__ in hooks.
// Expected output: produced with PHP 8.6.

const UPPER = strtoupper(...);
echo (UPPER)('abc'), "\n";

class Fmt
{
    public const DOUBLE = static function (int $x): int {
        return $x * 2;
    };
    public const REV = strrev(...);
    public static array $filters = [strrev(...), Fmt::shout(...)];

    public static function shout(string $s): string
    {
        return strtoupper($s) . '!';
    }
}

echo (Fmt::DOUBLE)(21), "\n";
echo (Fmt::REV)('xyz'), "\n";
foreach (Fmt::$filters as $f) {
    echo $f('abc'), "\n";
}

function apply(int $v, Closure $f = static function (int $x): int {
    return $x + 1;
}): int {
    return $f($v);
}

echo apply(1), ' ', apply(1, fn ($x) => $x * 10), "\n";

function defaults(callable $c = strlen(...)): int
{
    return $c('four');
}

echo defaults(), "\n";

#[Attribute]
class Validate
{
    public function __construct(public Closure $check) {}
}

class Form
{
    #[Validate(static function (string $v): bool {
        return $v !== '';
    })]
    public string $name = '';
}

// final promoted properties
class Point
{
    public function __construct(final public int $x = 0, final int $y = 0) {}
}

$p = new Point(1, 2);
echo $p->x, $p->y, "\n";

class Point3 extends Point {}

echo (new Point3(4, 5))->x, "\n";

// array_first / array_last
var_dump(array_first(['x' => 1, 'y' => 2]), array_last([1, 2, 3]), array_first([]), array_last([]));
var_dump(array_last(['a' => ['n' => 1]]));

// __PROPERTY__ inside a hook
class Tracked
{
    public array $changes = [];
    public string $title = '' {
        set {
            $this->changes[] = __PROPERTY__;
            $this->title = $value;
        }
    }
}

$t = new Tracked();
$t->title = 'x';
print_r($t->changes);
