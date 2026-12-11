<?php
// class_alias(): constant arguments are resolved at compile time, others at run time
namespace App\Models;

interface Shape { public function area(): float; }
class Square implements Shape {
    public function __construct(public float $side = 2) {}
    public function area(): float { return $this->side ** 2; }
    public static function make(float $s): static { return new static($s); }
    const KIND = 'square';
}
class_alias(Square::class, 'Box');
class_alias('App\Models\Shape', 'App\Models\Figure');

function describe(\Box $b): string { return get_class($b) . ' ' . $b->area(); }
$b = new \Box(3);
echo describe($b), "\n";
echo \Box::class, " ", \Box::KIND, " ", get_class(\Box::make(4)), "\n";
var_dump($b instanceof \Box, $b instanceof Figure, $b instanceof Square);
var_dump(class_exists('Box'), class_exists('box'), interface_exists('App\Models\Figure'));
$name = 'Box';
$o = new $name(5);
echo get_class($o), " ", $o->area(), "\n";
var_dump(class_alias('Nope', 'Other'));
$n = 'App\Models\Square'; $al = 'Dyn' . 'Alias';
var_dump(class_alias($n, $al));
$d = new $al(1.5);
var_dump($d instanceof Square, get_class($d), is_a($d, 'DynAlias'), is_subclass_of($d, 'App\Models\Figure'));
try { throw new \LogicException('x'); } catch (\Error|\LogicException $e) { echo get_class($e), "\n"; }
class Sub extends \Box { }
echo get_parent_class(new Sub), "\n";
echo (new \ReflectionClass('Box'))->getName(), "\n";
