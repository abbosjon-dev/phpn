<?php
// objects: interface dispatch, getters/setters, property updates, static calls
interface Shape
{
    public function area(): float;
    public function name(): string;
}

abstract class Base implements Shape
{
    protected int $hits = 0;
    public static int $created = 0;

    public function __construct(protected float $x, protected float $y)
    {
        self::$created++;
    }

    public function move(float $dx, float $dy): static
    {
        $this->x += $dx;
        $this->y += $dy;
        $this->hits++;
        return $this;
    }

    public function getX(): float
    {
        return $this->x;
    }

    public function hits(): int
    {
        return $this->hits;
    }
}

final class Circle extends Base
{
    public function __construct(float $x, float $y, private float $r)
    {
        parent::__construct($x, $y);
    }

    public function area(): float
    {
        return 3.14159 * $this->r * $this->r;
    }

    public function name(): string
    {
        return 'circle';
    }
}

final class Rect extends Base
{
    public function __construct(float $x, float $y, private float $w, private float $h)
    {
        parent::__construct($x, $y);
    }

    public function area(): float
    {
        return $this->w * $this->h;
    }

    public function name(): string
    {
        return 'rect';
    }
}

class Counter
{
    public array $byName = [];
    public int $total = 0;

    public function add(Shape $s): void
    {
        $n = $s->name();
        $this->byName[$n] = ($this->byName[$n] ?? 0) + 1;
        $this->total++;
    }
}

$shapes = [];
for ($i = 0; $i < 2000; $i++) {
    $shapes[] = $i % 3 === 0 ? new Rect($i, $i, 2.0 + $i % 7, 1.5) : new Circle($i, -$i, 1.0 + $i % 5);
}
$counter = new Counter();
$area = 0.0;
$xs = 0.0;
for ($round = 0; $round < 1000; $round++) {
    foreach ($shapes as $s) {
        $area += $s->area();
        $s->move(0.5, -0.25);
        $xs += $s->getX();
        $counter->add($s);
    }
}
$hits = 0;
foreach ($shapes as $s) {
    $hits += $s->hits();
}
ksort($counter->byName);
echo 'oop: area=' . round($area, 2) . ' xs=' . round($xs, 2) . " hits=$hits total={$counter->total} created=" . Base::$created
    . ' names=' . json_encode($counter->byName) . "\n";
