<?php
// Tur chiqarish (type inference) chegaraviy holatlari: natija PHP bilan bir xil bo'lishi kerak

// 1) int to'lib ketishi float'ga o'tadi (tiplangan o'zgaruvchi 'n' bo'lishi kerak)
function overflow(): void
{
    $x = PHP_INT_MAX - 2;
    for ($i = 0; $i < 5; $i++) {
        $x++;
        var_dump($x);
    }
    $y = 4611686018427387904;
    $y = $y * 4;
    var_dump($y);
    $z = PHP_INT_MIN;
    $z = -$z;
    var_dump($z);
}
overflow();

// 2) chegaralangan sikl o'zgaruvchisi: <= va > bilan
function bounds(int $n): int
{
    $s = 0;
    for ($i = 1; $i <= 10; $i++) {
        $s += $i;
    }
    for ($j = $n; $j > 0; $j--) {
        $s += $j;
    }
    for ($k = 0; $k < $n; $k += 1) {
        $s ^= $k;
    }
    return $s;
}
var_dump(bounds(7));

// 3) float semantikasi: NAN, INF, bo'lish, aralash taqqoslash
function floats(float $a, float $b): void
{
    $q = $a / $b;
    $nan = sqrt(-1.0);
    var_dump($q, $nan, $nan == $nan, $nan < 1.0, $nan >= 1.0, $q > 1, $q == 2.5);
    $inf = $a * 1e308 * 10;
    var_dump($inf, -$inf, $inf > PHP_INT_MAX);
    $m = 0.1 + 0.2;
    var_dump($m, $m === 0.3, $m == 0.30000000000000004);
    $p = 2.0 ** 0.5;
    $p **= 2;
    var_dump(round($p, 10));
    $c = 7.5;
    $c /= 2;
    $c -= 1;
    $c++;
    --$c;
    var_dump($c);
}
floats(5.0, 2.0);
floats(5, 2); // int -> float parametr

// 4) xatolar tiplangan kodda ham bir xil
function errs(int $a, int $b): void
{
    try {
        echo $a % $b, "\n";
    } catch (DivisionByZeroError $e) {
        echo get_class($e), ': ', $e->getMessage(), "\n";
    }
}
errs(7, 0);
function errs2(int $a): int
{
    $r = $a % 3;
    $r = $r << 2;
    $r = $r >> 1;
    $r = $r | 1;
    $r = $r & 0xFF;
    $r = $r ^ 0x0F;
    return ~$r + intdiv($a, 2);
}
var_dump(errs2(17), errs2(-17));
function shifts(int $s): int
{
    $x = 1;
    return $x << $s;
}
var_dump(shifts(3), shifts(64), shifts(70));
try {
    shifts(-1);
} catch (ArithmeticError $e) {
    echo get_class($e), ': ', $e->getMessage(), "\n";
}
function fdiv0(float $x): float
{
    $y = 0.0;
    return $x / $y;
}
try {
    fdiv0(1.5);
} catch (DivisionByZeroError $e) {
    echo $e->getMessage(), "\n";
}

// 5) turi o'zgaradigan o'zgaruvchi — tiplanmasligi kerak
function mixed_(): void
{
    $v = 1;
    $v = 'satr';
    var_dump($v);
    $w = 1;
    $w .= '2';
    var_dump($w);
    $u = 10;
    $u /= 4;
    var_dump($u);
    $t = 10;
    $t /= 5;
    var_dump($t);
}
mixed_();

// 6) havola orqali o'zgartirish (qayta generatsiya himoyasi)
function addOne(int &$n): void
{
    $n++;
}
function viaRef(): int
{
    $k = 5;
    addOne($k);
    $a = [3, 1, 2];
    $cnt = count($a);
    sort($a);
    return $k * 10 + $cnt;
}
var_dump(viaRef());

// 7) closure: qiymat bo'yicha va havola bo'yicha olish
function closures(): void
{
    $n = 3;
    $f = fn ($x) => $x * $n;
    $n = 100; // $f ga ta'sir qilmaydi
    $acc = 0;
    $g = function ($x) use (&$acc) {
        $acc += $x;
    };
    for ($i = 0; $i < 4; $i++) {
        $g($i);
    }
    var_dump($f(2), $acc, $n);
}
closures();

// 8) boshlang'ich qiymatsiz o'zgaruvchi (aniqlanmagan) — tiplanmasligi kerak
function maybe(bool $c): void
{
    if ($c) {
        $z = 5;
    }
    var_dump(isset($z) ? $z + 1 : 'yo\'q');
}
maybe(true);
maybe(false);

// 9) int -> float parametr, int qaytaruvchi funksiya, aralash ifodalar
function half(int $x): float
{
    return $x / 2;
}
function sq(int $x): int
{
    return $x * $x;
}
function mix(): void
{
    $a = half(7) + sq(3);
    $b = sq(4) % 5 + strlen('salom') + count([1, 2]);
    $c = (int)'42abc' + (int)3.99;
    $d = (float)'1.5e3' / 3;
    $e = abs(-5) + abs(-2.5);
    $f = $b > $a ? $b : $a;
    $g = $c <=> $b;
    echo "$a $b $c $d $e $f $g\n";
    var_dump($a, $b, $c, $d, $e, $f, $g, 1 <=> 2.5, 3 == 3.0, 3 === 3.0, 0 == -0.0);
}
mix();

// 10) string interpolatsiyasi va echo tiplangan qiymatlar bilan
function fmt(): void
{
    $x = 0.1 * 3;
    $n = 1e20;
    $i = -0;
    $big = 1e15;
    echo "$x | $n | $i | $big | ", 7 / 2, ' | ', 1.0, ' | ', -0.0, "\n";
}
fmt();

// 11) rekursiya va ko'p parametrli tiplangan funksiya
function ack(int $m, int $n): int
{
    if ($m === 0) {
        return $n + 1;
    }
    if ($n === 0) {
        return ack($m - 1, 1);
    }
    return ack($m - 1, ack($m, $n - 1));
}
var_dump(ack(2, 3));
function mandel(float $cr, float $ci): int
{
    $zr = 0.0;
    $zi = 0.0;
    for ($k = 0; $k < 50; $k++) {
        $t = $zr * $zr - $zi * $zi + $cr;
        $zi = 2 * $zr * $zi + $ci;
        $zr = $t;
        if ($zr * $zr + $zi * $zi > 4) {
            return $k;
        }
    }
    return 50;
}
$rows = [];
for ($y = -1.0; $y <= 1.0; $y += 0.5) {
    $row = '';
    for ($x = -2.0; $x <= 0.5; $x += 0.25) {
        $row .= mandel($x, $y) >= 50 ? '#' : (string)(mandel($x, $y) % 10);
    }
    $rows[] = $row;
}
echo implode("\n", $rows), "\n";

// 12) asosiy sohadagi o'zgaruvchi funksiyada `global` bilan ishlatilsa — tiplanmaydi
$hisob = 0;
function oshir(): void
{
    global $hisob;
    $hisob .= '!';
}
for ($q = 0; $q < 3; $q++) {
    $hisob++;
}
oshir();
var_dump($hisob, $q);
