<?php
class Vec
{
    public function __construct(public float $x, public float $y) {}
    public function add(Vec $o): Vec { return new Vec($this->x + $o->x, $this->y + $o->y); }
    public function len(): float { return sqrt($this->x * $this->x + $this->y * $this->y); }
}
class Counter
{
    private int $n = 0;
    public function inc(): void { $this->n++; }
    public function get(): int { return $this->n; }
}
$t0 = microtime(true);
$c = new Counter;
for ($i = 0; $i < 5000000; $i++) { $c->inc(); }
$t1 = microtime(true);
$v = new Vec(0, 0);
$d = new Vec(0.5, 0.25);
for ($i = 0; $i < 1000000; $i++) { $v = $v->add($d); }
$t2 = microtime(true);
try { $s = 0; for ($i = 0; $i < 200000; $i++) { try { if ($i % 2) throw new RuntimeException("x"); $s++; } catch (RuntimeException $e) { $s += 2; } } } finally {}
$t3 = microtime(true);
printf("counter=%d len=%.1f s=%d\n", $c->get(), $v->len(), $s);
printf("  method calls    %.3fs\n  object creation %.3fs\n  exceptions      %.3fs\n", $t1 - $t0, $t2 - $t1, $t3 - $t2);
