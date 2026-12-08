<?php
// match, nullsafe, string interpolation, list()/destructuring and operators in code made at run time

$nl = str_repeat("\n", count($argv) + 1); // nothing below is known at compile time

eval($nl . <<<'PHP'
// match: identity comparison, several conditions per arm, no-argument match(true), UnhandledMatchError
function classify($v) {
    return match (true) {
        is_int($v) && $v < 0 => 'negative',
        is_int($v) => 'int',
        is_string($v), is_float($v) => 'scalar',
        default => gettype($v),
    };
}
echo implode(' ', array_map('classify', [-1, 3, 'x', 1.5, [], null])), "\n";
$code = 404;
echo match ($code) { 200, 201 => 'ok', 404 => 'not found', default => 'other' }, "\n";
echo match ('1') { 1 => 'loose', '1' => 'strict', default => 'none' }, "\n";
try {
    echo match (99) { 1 => 'one' };
} catch (\UnhandledMatchError $e) {
    echo get_class($e), ': ', $e->getMessage(), "\n";
}
$fn = fn ($x) => match ($x % 3) { 0 => 'fizz', default => (string)$x };
echo $fn(9), $fn(10), "\n";

// nullsafe: properties, methods, chains that stop at null, with ?? and in string context
class Address { public function __construct(public ?string $city = null) {} public function upper() { return strtoupper($this->city ?? ''); } }
class User { public function __construct(public ?Address $address = null, public array $tags = []) {} public function addr() { return $this->address; } }
$u1 = new User(new Address('Oslo'), ['a']);
$u2 = new User();
$u3 = null;
var_dump($u1?->address?->city, $u2?->address?->city, $u3?->address?->city);
var_dump($u1->addr()?->upper(), $u2->addr()?->upper(), $u3?->addr()->upper());
echo $u2?->address?->city ?? 'unknown', "\n";
echo isset($u1?->address?->city) ? 'set' : 'unset', ' ', isset($u3?->address) ? 'set' : 'unset', "\n";
$calls = 0;
$side = function () use (&$calls) { $calls++; return 1; };
$u3?->method($side());           // the arguments are not evaluated when the chain stops
echo "calls=$calls\n";

// string interpolation: simple and complex syntax, arrays, properties, methods, heredoc, nowdoc, escapes
$name = 'World';
$arr = ['k' => 'v', 3 => 'three', 'nested' => ['x' => 'deep']];
$obj = new Address('Rome');
echo "Hello $name! {$name}s $arr[k] $arr[3] {$arr['nested']['x']} $obj->city {$obj->upper()}\n";
$i = 2;
echo "math: {$arr[3]} \$escaped \x41\u{1F600}\101 tab:\t| {$i}nd\n";
$heredoc = <<<EOT
  Name: $name
    Indented {$arr['k']}
  End
  EOT;
echo $heredoc, "\n";
echo <<<'RAW'
raw $name {$arr}
RAW;
echo "\n", sprintf('%05.2f|%-6s|%x', 3.14159, 'ab', 255), "\n";
$s = 'abc';
echo "{$s[0]}{$s[-1]}", ' ', "$s[1]", "\n";

// list() and [] destructuring: nested, keyed, skipping, swapping, in foreach, with references
[$a, [$b, $c]] = [1, [2, 3]];
['x' => $x, 'y' => $y] = ['y' => 'Y', 'x' => 'X'];
[, $second, , $fourth] = [1, 2, 3, 4];
list($l1, list(, $l2)) = ['L1', ['skip', 'L2']];
echo "$a $b $c $x $y $second $fourth $l1 $l2\n";
$p = 1; $q = 2;
[$p, $q] = [$q, $p];
echo "$p $q\n";
foreach ([[1, 'one'], [2, 'two']] as [$num, $word]) { echo "$num=$word "; }
foreach ([['id' => 7, 'tags' => ['t1', 't2']]] as ['id' => $id, 'tags' => [$t1, $t2]]) { echo "id=$id $t1 $t2"; }
echo "\n";

// operators: spaceship, null coalescing assignment, exponent, integer overflow to float, string increment, ranges
$cfg = ['a' => null];
$cfg['a'] ??= 'default';
$cfg['b'] ??= 'new';
echo json_encode($cfg), ' ', 2 ** 10, ' ', 2 ** -1, ' ', 7 <=> 3, ' ', intdiv(7, 2), ' ', 7 % -3, ' ', fmod(7.5, 2), "\n";
var_dump(PHP_INT_MAX + 1, -PHP_INT_MAX - 2, 0.1 + 0.2 == 0.3, '10' == '1e1', 100 == '1e2', null == false, [] == false);
$z = 'Az'; $z++;
$n9 = 'a9'; $n9++;
echo "$z $n9 ", implode(',', range('a', 'e', 2)), ' ', implode(',', range(5, 1, 2)), "\n";
echo 10 / 4, ' ', 10 / 5, ' ', -7 / 2, ' ', 1e100, ' ', 0.1 + 0.7, ' ', 1/3, "\n";
echo str_repeat('=', 3) . 5 + 3 . "\n";
var_dump(1 <=> 2.5, 'abc' <=> 'abd', [1, 2] <=> [1, 3], true && 'false', 'a' . 1.0, (int)'12abc', (float)'1.5e3x');

// instanceof, clone with __clone, readonly, late static binding of constants, static properties
interface Shape { public function area(): float; }
abstract class Base { const KIND = 'base'; public static function kind() { return static::KIND . '/' . self::KIND; } }
class Leaf extends Base { const KIND = 'leaf'; }
echo Leaf::kind(), ' ', Base::kind(), ' ', Leaf::class, "\n";
final class Sq implements Shape {
    public static int $made = 0;
    public function __construct(public readonly float $side) { static::$made++; }
    public function area(): float { return $this->side ** 2; }
    public function __clone() { self::$made++; }
}
$sq = new Sq(3);
$sq2 = clone $sq;
var_dump($sq instanceof Shape, $sq2 == $sq, $sq2 === $sq, Sq::$made, $sq->area());
try { $sq->side = 4; } catch (Error $e) { echo $e->getMessage(), "\n"; }
PHP);
