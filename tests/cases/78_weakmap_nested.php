<?php
// WeakMap: writes into an element ($map[$obj][] = ...) change the stored value, as in PHP
class K {}
class Holder
{
    private ?WeakMap $m = null;
    public function add(object $k, string $v): void
    {
        $this->m ??= new WeakMap();
        if (!isset($this->m[$k])) {
            $this->m[$k] = [];
        }
        $this->m[$k][] = $v;
    }
    public function get(object $k): array
    {
        return $this->m[$k] ?? [];
    }
}
$a = new K();
$b = new K();
$h = new Holder();
$h->add($a, 'x');
$h->add($a, 'y');
$h->add($b, 'z');
var_dump($h->get($a), $h->get($b));
$w = new WeakMap();
$w[$a] = [];
$w[$a]['k'] = 1;
$w[$a]['j'] = 2;
$w[$b] = 5;
$w[$b] += 3;
var_dump($w[$a], $w[$b], count($w));
$w2 = new WeakMap(); try { $w2[$a][] = 1; } catch (Error $e) { echo get_class($e), "\n"; }
