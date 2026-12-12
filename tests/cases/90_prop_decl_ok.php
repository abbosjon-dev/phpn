<?php
// Property declarations PHP accepts: defaults that match the type (int for float), redeclarations with the same type

enum E
{
    case A;
}

interface I
{
}

class A
{
    public const C = 3;
    public mixed $m = null;
    public ?Foo $foo = null;
    public int|null $n = null;
    public int $max = PHP_INT_MAX;
    public int $min = -PHP_INT_MAX - 1;
    public int $neg = -1;
    public string $s = "a" . "b";
    public int $sum = 1 + 1;
    public int $div = 10 / 2;
    public int $mod = 7 % 2;
    public int $line = __LINE__;
    public string $cls = __CLASS__;
    public int $c = self::C;
    public float $f = PHP_INT_MAX;
    public float $f2 = -1;
    public float $shift = 1 << 3;
    public bool $b = !0;
    public iterable $it = [];
    public ?iterable $it2 = null;
    public array $arr = [1, 2, 'x' => [3]];
    public E $e = E::A;
    public ?E $e2 = null;
    public static ?self $inst = null;
    public static float $sf = 2;
    public ?int $ni;
    public self $me;
    public int|string $u;
    public I&Countable $both;
    public $plain = 1;
}

class B extends A
{
    public mixed $m = 1;
    public int|null $n = 5;
    public int $max = 1;
    public static ?A $inst = null;
    public A $me;
    public string|int $u = 'x';
    public Countable&I $both;
    public $plain = 2;
}

class S
{
    public static $x = 1;
}

class T extends S
{
    public static $x = 2;
}

var_dump(get_object_vars(new A()));
var_dump(get_object_vars(new B()));
var_dump(A::$sf, S::$x, T::$x);
