<?php
// Dynamic class constant fetch: Foo::{expr}
class Foo { const BAR = 'bar'; private const P = 'p'; static function t() { $n = 'P'; return static::{$n}; } }
$n = 'BAR';
var_dump(Foo::{$n}, Foo::{'BA' . 'R'});
$f = new Foo;
var_dump($f::{$n});
var_dump(Foo::t());
try { var_dump(Foo::{42}); } catch (TypeError $e) { echo $e->getMessage(), "\n"; }
try { var_dump(Foo::{'NOPE'}); } catch (Error $e) { echo $e->getMessage(), "\n"; }
var_dump(Foo::{strtolower('CLASS')});

// A TypeError for a call made by an internal function has no "called in"
function f(int $x) { return $x; }
try { array_map("f", ["a"]); } catch (TypeError $e) { echo $e->getMessage(), "\n"; }

// By-reference parameters given a value by an internal function warn
function ref(&$r) { var_dump($r); $r = 1; }
$args = [5];
call_user_func_array("ref", $args);
$c = function (&$a, &$b) { return $a + $b; };
var_dump(array_reduce([1, 2], $c, 0));
$x = 1;
var_dump($c($x, $x));

// file_get_contents() offset and length
var_dump(file_get_contents(__FILE__, false, null, 6, 7));
var_dump(strlen(file_get_contents(__FILE__, false, null, -10)));
try { file_get_contents(__FILE__, false, null, 0, -1); } catch (ValueError $e) { echo $e->getMessage(), "\n"; }

// Generator::getReturn() on a generator that has not started
function g() { return 5; yield; }
try { var_dump(g()->getReturn()); } catch (Exception $e) { echo get_class($e), ": ", $e->getMessage(), "\n"; }

// is_callable() of a missing static method: __call needs an object, __callStatic does not
class WithCall { public function __call($m, $a) {} }
class WithCallStatic { public static function __callStatic($m, $a) {} }
var_dump(is_callable(['WithCall', 'foo']), is_callable('WithCall::foo'), is_callable([new WithCall, 'foo']));
var_dump(is_callable(['WithCallStatic', 'foo']), is_callable('WithCallStatic::foo'));

// An abstract class may implement Traversable and leave Iterator / IteratorAggregate to a subclass
abstract class AbstractTraversable implements Traversable {}
class ConcreteTraversable extends AbstractTraversable implements IteratorAggregate {
    public function getIterator(): Traversable { yield 'foo'; yield 'bar'; }
}
foreach (new ConcreteTraversable as $v) echo $v, "\n";

// A global constant may hold an (object) cast
const OBJ = (object) ['a' => 1];
var_dump(get_class(OBJ), OBJ->a);

// Serializable without __serialize() / __unserialize() is deprecated
class OldSer implements Serializable {
    function serialize() { return "x"; }
    function unserialize($s) {}
}
class NewSer extends OldSer {
    function __serialize(): array { return []; }
    function __unserialize(array $a): void {}
}

// unserialize(): a Warning for bad data, and for extra data after the value
var_dump(unserialize("i:5;xx"));
var_dump(unserialize("a:1:{i:0;i:1;"));

// copy() onto itself, feof() before the first read
$tmp = sys_get_temp_dir() . '/phpn_95_zend_' . getmypid() . '.txt';
file_put_contents($tmp, "abc");
var_dump(copy($tmp, $tmp), file_get_contents($tmp));
$fh = fopen($tmp, 'r');
var_dump(feof($fh));
fseek($fh, 0, SEEK_END);
var_dump(feof($fh), fgetc($fh), feof($fh));
rewind($fh);
var_dump(feof($fh), fread($fh, 10), feof($fh));
fclose($fh);
unlink($tmp);

