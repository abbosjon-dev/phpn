<?php
// PHP 8.5 clone with: clone($obj, ['prop' => value]) — readonly "withers", visibility rules, set hooks, __clone order.
// Expected output: produced with PHP 8.6.

final class Money
{
    public function __construct(
        public readonly int $amount,
        public readonly string $currency,
    ) {}

    public function withAmount(int $amount): static
    {
        return clone($this, ['amount' => $amount]);
    }
}

$m = new Money(10, 'EUR');
$m2 = $m->withAmount(25);
echo $m->amount, ' ', $m2->amount, ' ', $m2->currency, "\n";
var_dump($m === $m2);

// from global scope a public readonly property is protected(set)
try {
    clone($m, ['amount' => 1]);
} catch (Error $e) {
    echo $e->getMessage(), "\n";
}

class Pt
{
    public int $x = 0;
    public int $y = 0;
    private int $secret = 1;
    public string $label {
        set(string $v) {
            echo "set hook: $v\n";
            $this->label = strtoupper($v);
        }
    }

    public function __clone()
    {
        echo "__clone\n";
        $this->y = -1;
    }
}

$p = new Pt();
$p->label = 'a';
$q = clone($p, ['x' => 5, 'label' => 'b']);
echo $q->x, ' ', $q->y, ' ', $q->label, "\n";
$r = clone($p, ['y' => 7]); // after __clone()
echo $r->y, "\n";
$s = clone($p);
echo $s->x, "\n";
try {
    clone($p, ['secret' => 2]);
} catch (Error $e) {
    echo $e->getMessage(), "\n";
}
try {
    clone($p, ['x' => 'nope']);
} catch (TypeError $e) {
    echo $e->getMessage(), "\n";
}

// stdClass: new and integer keys become properties
$o = (object)['a' => 1];
$o2 = clone($o, ['b' => 2, 0 => 'zero']);
print_r($o2);
echo json_encode($o2), "\n";

// clone as a function
$c = clone(...);
echo get_class($c(new Money(1, 'X'))), "\n";
echo implode(',', array_map(fn ($x) => $x->amount, array_map(clone(...), [$m, $m2]))), "\n";
try {
    clone(null);
} catch (TypeError $e) {
    echo $e->getMessage(), "\n";
}
try {
    clone($m, 5);
} catch (TypeError $e) {
    echo $e->getMessage(), "\n";
}
echo (clone(object: $m, withProperties: []))->amount, "\n";
