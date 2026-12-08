<?php
// PHP 8.4 asymmetric visibility (public private(set), protected(set), promoted, static in PHP 8.5) and the readonly
// rules that came with it (public readonly = protected(set): a child class may initialize it).
// Expected output: produced with PHP 8.6.

class Account
{
    public private(set) int $balance = 0;
    public protected(set) array $log = [];
    private(set) string $owner; // the get visibility defaults to public

    public function __construct(string $owner, public private(set) string $currency = 'EUR')
    {
        $this->owner = $owner;
    }

    public function deposit(int $n): void
    {
        $this->balance += $n;
        $this->log[] = "+$n";
    }
}

class Savings extends Account
{
    public function bonus(): void
    {
        $this->log[] = 'bonus';
        try {
            $this->balance += 1;
        } catch (Error $e) {
            echo $e->getMessage(), "\n";
        }
    }
}

$a = new Savings('ann');
$a->deposit(10);
$a->deposit(5);
$a->bonus();
echo $a->balance, ' ', $a->owner, ' ', $a->currency, ' ', implode(',', $a->log), "\n";
foreach ([
    fn () => $a->balance = 99,
    fn () => $a->balance++,
    fn () => $a->log[] = 'x',
    fn () => $a->currency = 'USD',
    function () use ($a) { unset($a->owner); },
    function () use ($a) { $r = &$a->balance; },
] as $f) {
    try {
        $f();
        echo "no error\n";
    } catch (Error $e) {
        echo $e->getMessage(), "\n";
    }
}
var_dump($a);

// an object in a private(set) property is still mutable through it
class Box
{
    public private(set) ArrayObject $items;
    public function __construct()
    {
        $this->items = new ArrayObject([1]);
    }
}

$b = new Box();
$b->items[] = 2;
$b->items->append(3);
echo count($b->items), "\n";

// static properties (PHP 8.5)
class Counter
{
    public static private(set) int $count = 0;
    protected static protected(set) string $tag = 't';
    public static function hit(): int
    {
        return ++self::$count;
    }
}

Counter::hit();
Counter::hit();
echo Counter::$count, "\n";
try {
    Counter::$count = 10;
} catch (Error $e) {
    echo $e->getMessage(), "\n";
}
try {
    Counter::$count++;
} catch (Error $e) {
    echo $e->getMessage(), "\n";
}

// readonly: the variations of PHP's own test (Zend/tests/readonly_props/variation.phpt)
class Test
{
    public readonly int $prop;
    public readonly array $array;

    public function init()
    {
        $this->prop = 1;
        $this->array = [];
    }

    public function r()
    {
        echo $this->prop;
    }

    public function w()
    {
        $this->prop = 1;
        echo 'done';
    }

    public function rw()
    {
        $this->prop += 1;
        echo 'done';
    }

    public function im()
    {
        $this->prop[] = 1;
        echo 'done';
    }

    public function is_set()
    {
        echo (int)isset($this->prop);
    }

    public function us()
    {
        unset($this->prop);
        echo 'done';
    }
}

function r($test)
{
    echo $test->prop;
}

function w($test)
{
    $test->prop = 0;
    echo 'done';
}

function rw($test)
{
    $test->prop += 1;
    echo 'done';
}

function im($test)
{
    $test->prop[] = 1;
    echo 'done';
}

function is_set($test)
{
    echo (int)isset($test->prop);
}

function us($test)
{
    unset($test->prop);
    echo 'done';
}

foreach ([true, false] as $init) {
    foreach ([true, false] as $scope) {
        foreach (['r', 'w', 'rw', 'im', 'is_set', 'us'] as $op) {
            $test = new Test();
            if ($init) {
                $test->init();
            }
            echo 'Init: ' . ((int)$init) . ', scope: ' . ((int)$scope) . ', op: ' . $op . ': ';
            try {
                if ($scope) {
                    $test->{$op}();
                } else {
                    $op($test);
                }
            } catch (Error $e) {
                echo $e->getMessage();
            }
            echo "\n";
        }
    }
}

// a child class may initialize its parent's public readonly property (protected(set))
class P
{
    public readonly int $x;
}

class C extends P
{
    public function __construct()
    {
        $this->x = 2;
    }
}

echo (new C())->x, "\n";
try {
    $pp = new P();
    $pp->x = 3;
} catch (Error $e) {
    echo $e->getMessage(), "\n";
}

// readonly in __clone()
class Pt
{
    public function __construct(public readonly int $x, public readonly int $y) {}
    public function __clone()
    {
        $this->y = $this->y * 10;
    }
}

$p2 = clone new Pt(1, 2);
echo $p2->x, ' ', $p2->y, "\n";
