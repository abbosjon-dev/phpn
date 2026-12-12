<?php
// property access: typed and untyped properties, $this->prop in methods, getters/setters, static properties
class Vec
{
    public $tag = 0;          // untyped
    public int $hits = 0;
    public float $x = 0.0;
    public float $y = 0.0;
    private int $count = 0;
    protected ?string $label = null;
    public static int $total = 0;

    public function getCount(): int
    {
        return $this->count;
    }

    public function setCount(int $c): void
    {
        $this->count = $c;
    }

    public function bump(float $dx, float $dy): void
    {
        $this->x += $dx;
        $this->y += $dy;
        $this->count++;
        $this->tag = $this->tag + 1;
        self::$total++;
    }

    public function label(): string
    {
        return $this->label ??= 'v';
    }
}

final class Account
{
    public function __construct(public string $owner, public int $balance = 0, public array $log = [])
    {
    }

    public function deposit(int $n): int
    {
        $this->balance += $n;
        return $this->balance;
    }
}

$vs = [];
for ($i = 0; $i < 100; $i++) {
    $vs[] = new Vec();
}
$acc = new Account('x');
$sum = 0.0;
$n = 0;
for ($r = 0; $r < 30000; $r++) {
    foreach ($vs as $k => $v) {
        $v->x = $v->x + 0.5;             // typed write/read from outside
        $v->hits++;                      // typed ++
        $v->tag = $k;                    // untyped write
        $v->bump(0.25, -0.5);            // $this->prop in a method
        $v->setCount($v->getCount() + 1); // getter/setter
        $sum += $v->y;
        $n += $v->tag;
    }
    $acc->deposit($r & 7);
}
$labels = '';
foreach ($vs as $v) {
    $labels .= $v->label();
}
echo 'props: sum=' . round($sum, 2) . " n=$n hits=" . $vs[0]->hits . ' count=' . $vs[99]->getCount() . ' x=' . $vs[5]->x
    . ' total=' . Vec::$total . " balance={$acc->balance} labels=" . strlen($labels) . "\n";
