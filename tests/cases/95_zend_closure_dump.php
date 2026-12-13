<?php
// var_dump() / print_r() of a Closure: name, file, line, static (used and static variables), this, parameter
function plain($a, &$b = 1, ...$rest) { static $calls; $calls++; }

class Point
{
    public function __construct(public int $x = 1) {}
    public function scaler(int $f) { return function (int $v, $w = 2) use ($f) { return $v * $f * $this->x; }; }
    public static function make(float $x, $y = null) {}
    public function show(string $s) {}
}

$n = 3;
$self = function () use (&$self, $n) { static $count; $count++; return $count; };
var_dump(basename(__FILE__));
// (object ids differ where PHP reuses the id of a freed temporary closure)
$dump = function ($v) { ob_start(); var_dump($v); echo preg_replace('/#\d+/', '#N', str_replace(__FILE__, 'FILE', ob_get_clean())); };
$dump($self);
$self();
$dump($self);
$dump(plain(...));
plain($n);
$dump(plain(...));
$dump(strrev(...));
$dump(str_replace(...));
$p = new Point(2);
$dump($p->scaler(5));
$dump($p->show(...));
$dump(Point::make(...));
$dump(fn (int ...$xs) => $xs);
$dump([function () {}, 'k' => static fn () => 1]);
echo str_replace(__FILE__, 'FILE', print_r($p->scaler(4), true)), "\n";
echo str_replace(__FILE__, 'FILE', print_r(plain(...), true)), "\n";
$c = function () {};
echo spl_object_id($c) > 0 ? "id\n" : "no id\n";

// a Closure has no properties
set_error_handler(function ($no, $msg) { echo "error: $msg\n"; return true; });
var_dump($c->missing);
try {
    $c->x = 1;
} catch (Error $e) {
    echo get_class($e), ': ', $e->getMessage(), "\n";
}
foreach ($c as $k => $v) {
    echo "never\n";
}
echo "done\n";
