<?php
// object creation: constructor property promotion, readonly, defaults, `new` in a loop, value objects
final class Point
{
    public function __construct(public readonly int $x, public readonly int $y)
    {
    }

    public function plus(Point $o): Point
    {
        return new Point($this->x + $o->x, $this->y + $o->y);
    }
}

class Money
{
    public int $cents = 0;
    public string $currency = 'USD';
    public array $tags = [];
    public ?Money $prev = null;

    public static function of(int $c): static
    {
        $m = new static();
        $m->cents = $c;
        return $m;
    }
}

class Event
{
    public function __construct(
        public string $name,
        public int $at,
        public array $data = [],
        public bool $handled = false,
    ) {
    }
}

$p = new Point(0, 0);
$step = new Point(1, 2);
$total = 0;
$events = 0;
for ($i = 0; $i < 1500000; $i++) {
    $p = $p->plus($step);
    $m = Money::of($i);
    $total += $m->cents & 255;
    $e = new Event('tick', $i);
    if (!$e->handled) {
        $events++;
    }
    $o = new stdClass();
    $o->v = $i;
    $total += $o->v & 1;
}
echo "newobj: x={$p->x} y={$p->y} total=$total events=$events\n";
