<?php
// eval() interpreter benchmark: objects, property access, method calls (interpreted and compiled classes).
$n = 299999 + count($argv);
// a compiled class that the interpreted code extends and calls
abstract class Shape
{
    public function __construct(public float $x = 0.0, public float $y = 0.0) {}
    public function moveBy(float $dx, float $dy): void { $this->x += $dx; $this->y += $dy; }
    abstract public function area(): float;
}
$code = <<<'PHP'
class Vec {
    public $x; public $y;
    public function __construct($x, $y) { $this->x = $x; $this->y = $y; }
    public function add(Vec $o) { return new Vec($this->x + $o->x, $this->y + $o->y); }
    public function dot(Vec $o) { return $this->x * $o->x + $this->y * $o->y; }
    public function len2() { return $this->dot($this); }
}
class Rect extends Shape {
    private $w; private $h;
    public function __construct($w, $h) { parent::__construct(); $this->w = $w; $this->h = $h; }
    public function area(): float { return $this->w * $this->h; }
}
class Counter { private $n = 0; public function inc() { $this->n++; return $this; } public function get() { return $this->n; } }
$acc = new Vec(0, 0);
$d = new Vec(1, 2);
$c = new Counter();
$total = 0.0;
$r = new Rect(2, 3);
for ($i = 0; $i < @N@; $i++) {
    $acc = $acc->add($d);
    $total += $acc->dot($d) % 13;
    $c->inc()->inc();
    $r->moveBy(1, 0.5);
    $total += $r->area();
}
return $acc->x . ' ' . $acc->y . ' ' . $total . ' ' . $c->get() . ' ' . $acc->len2() . ' ' . $r->x;
PHP;
echo 'objects: ', eval(str_replace('@N@', (string)$n, $code)), "\n";
