<?php
// Calls: argument counts, by-reference arguments of dynamic calls, callables, named and spread arguments
set_error_handler(function ($no, $msg) { echo "[$no] $msg\n"; return true; });
$clean = fn (string $m) => preg_replace('~ in \S+ on line \d+~', ' in FILE', $m);

// a protected method is reachable from a sibling class through the class that declares it first
abstract class Base { abstract protected function hook(); }
class Left extends Base { protected function hook() { return "left"; } }
class Right extends Base {
    protected function hook() { return "right"; }
    public function callOther(Base $o) { return $o->hook(); }
}
echo (new Right)->callOther(new Left), "\n";

// too few arguments: the message names the call site; the frame is the callee's
function need2($a, $b) { return $a . $b; }
$fn = 'need2';
try { $fn(1); } catch (ArgumentCountError $e) { echo $clean($e->getMessage()), "\n"; }
$cl = function ($x, $y) {};
try { $cl(1); } catch (ArgumentCountError $e) { echo $clean($e->getMessage()), "\n"; }
class Ctor { public function __construct(public int $a, public int $b) {} }
$cn = 'Ctor';
try { new $cn(1); } catch (ArgumentCountError $e) { echo $clean($e->getMessage()), "\n"; }

// by-reference parameters of dynamic calls
function bump(&$v) { $v++; }
$n = 1;
call_user_func('bump', $n);
var_dump($n);
call_user_func_array('bump', [&$n]);
call_user_func_array('bump', [&$n]);
var_dump($n);

// the extra arguments of a call are evaluated
function one($a) { return $a; }
function side() { echo "side effect\n"; return 1; }
$one = 'one';
echo $one(5, side()), "\n";

// is_callable() and its callable name
class Inv { public function __invoke() {} public static function st() {} private function priv() {} }
var_dump(is_callable('strlen', false, $name), $name);
var_dump(is_callable([new Inv, 'st'], false, $name), $name);
var_dump(is_callable(new Inv, false, $name), $name);
var_dump(is_callable(['Inv', 'priv'], false, $name), $name);
var_dump(is_callable('nope::x', true, $name), $name);

// named arguments to closures, and spread with named arguments
$f = function ($a, $b = 2, $c = 3) { return "$a-$b-$c"; };
echo $f(1, c: 9), "\n";
echo $f(...[1], ...['c' => 7]), "\n";
function named($a, $b = 'B', ...$rest) { return $a . $b . json_encode($rest); }
echo named(...['a' => 'x']), " ", named(1, ...[2, 3]), "\n";

// __call answers a callable that names a missing method
class Magic { public function __call($m, $a) { return "$m(" . implode(',', $a) . ")"; } }
echo call_user_func([new Magic, 'anything'], 1, 2), "\n";
var_dump(is_callable([new Magic, 'missing']));

// isset() of an inaccessible static property is false, no error
class Priv { private static $s = 1; protected static $p = 2; public static $pub = 3; }
var_dump(isset(Priv::$s), isset(Priv::$p), isset(Priv::$pub), isset(Priv::$none));

// a static property read as an instance one
class St { public static $v = 1; }
$o = new St;
var_dump($o->v ?? 'unset');
echo @$o->v, "|\n";

// get_class_methods(): PHP's order (the class's own methods first) and the caller's visibility
class GA { public function a() {} private function b() {} protected function c() {} }
class GB extends GA {
    private function bb() {}
    public static function list() { return get_class_methods('GB'); }
}
echo implode(',', get_class_methods('GB')), " / ", implode(',', GB::list()), "\n";

// get_class() without arguments is deprecated
class GC2 { public function name() { return get_class(); } }
echo (new GC2)->name(), "\n";

// dynamic properties of enums and readonly classes are errors
enum Suit { case Hearts; }
readonly class RO { public function __construct(public int $x = 1) {} }
foreach ([Suit::Hearts, new RO] as $obj) {
    try { $obj->dyn = 1; } catch (Error $e) { echo get_class($e), ": ", $e->getMessage(), "\n"; }
}

// error_reporting() changed inside @ stays changed
$old = error_reporting();
@error_reporting(E_ALL & ~E_NOTICE);
var_dump(error_reporting() === (E_ALL & ~E_NOTICE));
error_reporting($old);

// named arguments through call_user_func(), string keys of a Traversable, unknown and duplicate names at run time
$named3 = function ($a = 'a', $b = 'b', $c = 'c') { echo "a=$a b=$b c=$c\n"; };
call_user_func($named3, 'A', c: 'C');
call_user_func($named3, c: 'C', a: 'A');
$named3(...new ArrayIterator(['x', 'c' => 'Z']));
function namedOne($a) { return $a; }
$fnName = 'namedOne';
try { $fnName(...new ArrayIterator(['nope' => 1])); } catch (Error $e) { echo get_class($e), ': ', $e->getMessage(), "\n"; }

// isset() / ?? of a variable variable; .= keeps the left side when __toString() of the right side throws
$vvName = 'vvTarget';
var_dump(isset($$vvName), $$vvName ?? 'unset');
$vvTarget = 7;
var_dump(isset($$vvName), $$vvName ?? 'unset');
class ThrowsOnString { public function __toString(): string { throw new Exception('no string'); } }
$keepInt = 42;
try { $keepInt .= new ThrowsOnString; } catch (Exception $e) { echo $e->getMessage(), "\n"; }
var_dump($keepInt);

// #[\NoDiscard] with a message that is not a literal string
const DISCARD_HINT = 'check it';
#[\NoDiscard(DISCARD_HINT)]
function mustUse(): int { return 1; }
#[\NoDiscard(1234)]
function mustUseInt(): int { return 2; }
mustUse();
mustUseInt();
(void)mustUse();

// a static property read or written as an instance one: a notice, unless __get / __set answer
class StaticWithMagic {
    public static $bar = [];
    public function __set($n, $v) { self::$bar[] = $v; }
    public function __get($n) { return self::$bar[count(self::$bar) - 1]; }
}
class StaticPlain { public static $bar = 1; }
$swm = new StaticWithMagic;
$swm->bar = 5;
var_dump($swm->bar, count(StaticWithMagic::$bar));
$sp = new StaticPlain;
var_dump($sp->bar ?? 'none');
