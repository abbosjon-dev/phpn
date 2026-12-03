<?php
// Xotira: keraksiz ma'lumotlar bo'shatilishi kerak (aks holda ~1 GB dan oshadi)
class Resurs
{
    public function __construct(public string $nom) { echo "ochildi {$this->nom}\n"; }
    public function __destruct() { echo "yopildi {$this->nom}\n"; }
}
$a = new Resurs('a');
$b = new Resurs('b');

function churn(int $n): string
{
    $last = '';
    for ($i = 0; $i < $n; $i++) {
        $s = str_repeat('x', 200) . $i;
        $arr = [$i, $s, ['ichki' => [1, 2, 3]], range(1, 10)];
        $o = new stdClass;
        $o->data = $arr;
        $last = $o->data[1];
    }
    return substr($last, -6);
}
echo churn(2000000), "\n";

// sikl (aylanma) havolalar ham tozalanadi
for ($i = 0; $i < 500000; $i++) {
    $x = new stdClass;
    $y = new stdClass;
    $x->y = $y;
    $y->x = $x;
    $x->pad = str_repeat('y', 100);
}

// katta massivlar qayta-qayta yaratiladi
$sum = 0;
for ($k = 0; $k < 30; $k++) {
    $big = range(0, 100000);
    $sum += count($big);
}
echo $sum, "\n";
var_dump(memory_get_peak_usage() < 128 * 1024 * 1024);
echo "oxiri\n";
