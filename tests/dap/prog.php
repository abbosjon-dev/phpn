<?php
function add(int $a, int $b): int
{
    $sum = $a + $b;
    return $sum;
}

class Point
{
    public function __construct(public float $x = 0.0, public float $y = 0.0) {}

    public function len(): float
    {
        $sq = $this->x * $this->x + $this->y * $this->y;
        return sqrt($sq);
    }
}

$name = "world";
$list = [1, 2, 3, 'k' => 'v'];
$p = new Point(3.0, 4.0);
$total = add(2, 3);
echo "hello $name\n";
echo $p->len(), "\n";
echo $total, "\n";
