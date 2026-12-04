<?php
// var_dump format: object ids only match when no GC has happened, hence no temporary objects
class Base { public $a = 1; protected ?int $b = null; private array $c = ['x' => 1]; public int $u; public readonly string $r; }
class Child extends Base { private $c = 'child'; public $d = [1, [2]]; public function __construct() { $this->inner = new stdClass; } }
$o = new Child;
$o->dyn = 'dynamic';
var_dump($o);
print_r($o);
echo "\n";
var_dump([new Base, 'x' => null]);
