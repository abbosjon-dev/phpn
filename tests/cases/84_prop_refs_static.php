<?php
// References to static properties: $x = &Cls::$s, Cls::$s = &$x, self::/static::/parent::, by-reference
// arguments, array elements of static properties and typed static properties.

class Counter
{
    public static $count = 0;
    public static $other = 'o';
    public static array $items = ['b' => 2, 'a' => 1];
    protected static $hidden = 'h';
    public static ?int $typed = 1;

    public static function &countRef() { return self::$count; }
    public static function linkHidden(&$x) { static::$hidden = &$x; }
    public static function hidden() { return static::$hidden; }
    public static function bumpSelf() { $r = &self::$count; $r++; }
}

class Sub extends Counter
{
    public static $own = 'own';
    public static function linkOwn() { $o = &parent::$other; $o = 'via parent'; $s = &static::$own; $s = 'via static'; }
}

function bump(&$x) { $x++; }

// $x = &Cls::$s
$c = &Counter::$count;
$c = 5;
var_dump(Counter::$count);
Counter::$count = 6;
var_dump($c);

// Cls::$s = &$x
$x = 'x';
Counter::$other = &$x;
$x = 'x2';
var_dump(Counter::$other, Sub::$other);
Sub::$other = 'through sub';
var_dump($x);

// rebinding detaches $c
$y = 100;
Counter::$count = &$y;
$c = 'detached';
var_dump(Counter::$count);

// self::, static::, parent::
Counter::bumpSelf();
var_dump($y);
Sub::linkOwn();
var_dump($x, Sub::$own);
$h = 'h1';
$hr = &$h;
Counter::linkHidden($h);
$h = 'h2';
var_dump(Counter::hidden());

// returned by reference
$cr = &Counter::countRef();
$cr = 'from function';
var_dump(Counter::$count, $y);

// by-reference arguments
Counter::$count = 1;
bump(Counter::$count);
bump(Counter::$count);
var_dump(Counter::$count);
ksort(Counter::$items);
print_r(Counter::$items);
preg_match_all('/\d/', 'a1b2', Counter::$other);
print_r($x);

// elements of a static array property
$e = &Counter::$items['a'];
$e = 'A';
$n = &Counter::$items['new'];
$n = 'N';
print_r(Counter::$items);
foreach (Counter::$items as $k => &$v) {
    $v = "$k:$v";
}
unset($v);
print_r(Counter::$items);

// a copy taken earlier is not affected
$copy = Counter::$items;
$e = 'changed';
var_dump($copy['a'], Counter::$items['a']);

// typed static property through a reference
$t = &Counter::$typed;
$t = '42';
var_dump(Counter::$typed);
$t = null;
var_dump(Counter::$typed);
try {
    $t = 'not a number';
} catch (TypeError $ex) {
    echo $ex->getMessage(), "\n";
}
var_dump(Counter::$typed);
$u = 7;
Counter::$typed = &$u;
try {
    $u = [];
} catch (TypeError $ex) {
    echo $ex->getMessage(), "\n";
}
var_dump($u);
$u++;
var_dump(Counter::$typed);
