<?php
// var_dump formati: obyekt id'lari faqat GC bo'lmagan holatda mos keladi, shuning uchun vaqtinchalik obyektlarsiz
class Ota { public $a = 1; protected ?int $b = null; private array $c = ['x' => 1]; public int $u; public readonly string $r; }
class Bola extends Ota { private $c = 'bola'; public $d = [1, [2]]; public function __construct() { $this->ichki = new stdClass; } }
$o = new Bola;
$o->dyn = 'dinamik';
var_dump($o);
print_r($o);
echo "\n";
var_dump([new Ota, 'x' => null]);
