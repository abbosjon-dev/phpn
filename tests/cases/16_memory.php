<?php
// Memory: garbage must be freed (otherwise usage exceeds ~1 GB)
class Resource
{
    public function __construct(public string $name) { echo "opened {$this->name}\n"; }
    public function __destruct() { echo "closed {$this->name}\n"; }
}
$a = new Resource('a');
$b = new Resource('b');

function churn(int $n): string
{
    $last = '';
    for ($i = 0; $i < $n; $i++) {
        $s = str_repeat('x', 200) . $i;
        $arr = [$i, $s, ['inner' => [1, 2, 3]], range(1, 10)];
        $o = new stdClass;
        $o->data = $arr;
        $last = $o->data[1];
    }
    return substr($last, -6);
}
echo churn(2000000), "\n";

// reference cycles are collected too
for ($i = 0; $i < 500000; $i++) {
    $x = new stdClass;
    $y = new stdClass;
    $x->y = $y;
    $y->x = $x;
    $x->pad = str_repeat('y', 100);
}

// large arrays are created over and over
$sum = 0;
for ($k = 0; $k < 30; $k++) {
    $big = range(0, 100000);
    $sum += count($big);
}
echo $sum, "\n";
var_dump(memory_get_peak_usage() < 128 * 1024 * 1024);
echo "end\n";
