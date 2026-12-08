<?php
// bcmath functions and BcMath\Number (PHP 8.4) with its operators
use BcMath\Number;

function t(callable $f) {
    try { $r = $f(); if (is_object($r)) { print_r($r); echo "\n"; } else var_dump($r); } catch (\Throwable $e) { echo get_class($e), ': ', $e->getMessage(), "\n"; }
}

$nums = ['0', '1', '-1', '1.5', '-1.5', '0.001', '-0.001', '123456789012345678901234567890.123456789', '+7', '00012.3400', '.5', '5.', '-0', '-0.000', '2', '3', '10', '0.0001'];
foreach ([0, 2, 5] as $s) {
    foreach (['bcadd', 'bcsub', 'bcmul', 'bcdiv', 'bcmod', 'bccomp'] as $fn) {
        $out = [];
        foreach (['1.5', '-7', '0.001', '123456789.987654321'] as $a) {
            foreach (['3', '-0.25', '1.5', '0', '7.0001'] as $b) {
                try { $out[] = $fn($a, $b, $s); } catch (\Throwable $e) { $out[] = get_class($e) . ':' . $e->getMessage(); }
            }
        }
        echo "$fn/$s: ", implode(' ', $out), "\n";
    }
}
foreach ($nums as $n) {
    echo $n, ': ', bcadd($n, '0', 3), ' ', bcfloor($n), ' ', bcceil($n), ' ', bcround($n, 1), ' ', bcround($n, -1), ' ';
    try { echo bcsqrt($n, 6); } catch (\Throwable $e) { echo $e->getMessage(); }
    echo "\n";
}
foreach (['2', '0.5', '-3', '1.1', '10', '0'] as $b) {
    foreach (['0', '1', '3', '-2', '10', '2.0'] as $e) {
        t(fn() => bcpow($b, $e, 4));
    }
}
t(fn() => bcpow('2', '1.5'));
t(fn() => bcpow('2', '99999999999999999999'));
t(fn() => bcpow('2', '200'));
t(fn() => bcsqrt('2', 50));
t(fn() => bcsqrt('0.0002', 10));
t(fn() => bcsqrt('1000000', 3));
t(fn() => bcsqrt('99999999999999999999.5', 20));
t(fn() => bcsqrt('-4'));
t(fn() => bcpowmod('4', '13', '497'));
t(fn() => bcpowmod('-4', '3', '7'));
t(fn() => bcpowmod('5', '0', '3', 2));
t(fn() => bcpowmod('5', '3', '1'));
t(fn() => bcpowmod('5.5', '3', '7'));
t(fn() => bcpowmod('5', '-3', '7'));
t(fn() => bcpowmod('5', '3', '0'));
t(fn() => bcadd('1x', '2'));
t(fn() => bcadd('1', ' 2'));
t(fn() => bcadd('1', '2', -1));
t(fn() => bcdiv('1', '0'));
t(fn() => bcmod('1', '0.000'));
t(fn() => bcdivmod('10.5', '3', 2));
t(fn() => bcdivmod('-10.5', '3'));
t(fn() => bcscale());
t(fn() => bcscale(4));
t(fn() => bcadd('1', '2'));
t(fn() => bcdiv('1', '3'));
t(fn() => bcscale(0));
foreach (RoundingMode::cases() as $m) {
    $r = [];
    foreach (['2.5', '-2.5', '3.5', '2.51', '-2.45', '0.05', '1.95', '1234.5678', '5', '-0.4'] as $n) {
        $r[] = bcround($n, 1, $m) . '|' . bcround($n, 0, $m) . '|' . bcround($n, -2, $m);
    }
    echo $m->name, ': ', implode(' ', $r), "\n";
}
echo bcround('0.1', -3, RoundingMode::AwayFromZero), ' ', bcround('-0.1', -3, RoundingMode::NegativeInfinity), ' ', bcround('1.955', 2), ' ', bcround('1.5', 3), "\n";

// BcMath\Number
$a = new Number('1.50');
$b = new Number(3);
print_r($a); print_r($b); echo "\n";
echo $a, ' ', $a->scale, ' ', $a->value, "\n";
foreach ([$a->add($b), $a->sub('0.125'), $a->mul($b), $a->div($b), $a->div('7'), $b->div('4'), $a->mod('0.4'), $a->pow(3), $a->pow(-2), $a->pow(0), $b->sqrt(), $a->sqrt(3), new Number('2')->sqrt()] as $r) {
    echo $r->value, ' (', $r->scale, ")\n";
}
$r = $a + $b; echo get_class($r), ' ', $r, "\n";
echo $a - 1, ' ', $a * '2.25', ' ', $a / 4, ' ', 10 % new Number('3'), ' ', $a ** 2, ' ', 2 ** new Number(10), ' ', -$a, "\n";
$x = new Number('0.1'); $x += '0.2'; echo $x, "\n";
var_dump($a == '1.5', $a == new Number('1.500'), $a < $b, $a > 2, $a <=> $b, $b == 3, $a != $b, max($a, $b)->value);
[$q, $m] = new Number('10.5')->divmod('3');
echo $q, ' ', $m, ' ', $q->scale, ' ', $m->scale, "\n";
echo new Number('4')->powmod(13, 497), ' ', new Number('-1.25')->floor(), ' ', new Number('-1.25')->ceil(), ' ', new Number('1.255')->round(2), ' ', new Number('1.255')->round(2, RoundingMode::HalfEven), "\n";
echo $a->compare('1.5'), $a->compare('1.51'), $a->compare('1.51', 1), "\n";
echo serialize($a), "\n";
print_r(unserialize(serialize($a))); echo "\n";
t(fn() => new Number('abc'));
t(fn() => $a + 'abc');
t(fn() => 'abc' - $a);
t(fn() => $a / 0);
t(fn() => $a % '0');
t(fn() => $a ** '1.5');
t(fn() => $a->add('x'));
t(fn() => $a->value = '3');
t(fn() => $a + null);
t(fn() => $a + 2.0);
t(fn() => $a->sqrt() && new Number('-1')->sqrt());
t(fn() => (string)new Number('-0.00'));
t(fn() => new Number('0')->pow(-1));
t(fn() => (string)$a->add('1', 5));
t(fn() => (string)$a->div('3', 3));
t(fn() => (string)new Number('1')->div('8'));
t(fn() => (string)new Number('1.0')->div('3'));
t(fn() => (string)new Number('2')->pow('-3'));
t(fn() => (string)new Number('0.1')->pow(30));
t(fn() => $a instanceof Stringable);

// generated operands (a fixed linear congruential sequence)
$seed = 12345;
function rnd2(): int { global $seed; $seed = ($seed * 1103515245 + 12345) % 2147483648; return $seed; }
function num(): string {
    $il = rnd2() % 8; $fl = rnd2() % 8;
    $s = (rnd2() % 3 == 0) ? '-' : '';
    for ($i = 0; $i < $il; $i++) $s .= rnd2() % 10;
    if ($fl) { $s .= '.'; for ($i = 0; $i < $fl; $i++) $s .= rnd2() % 10; }
    if ($s === '' || $s === '-') $s .= '0';
    return $s;
}
$modes = RoundingMode::cases();
for ($k = 0; $k < 400; $k++) {
    $a = num(); $b = num(); $sc = rnd2() % 12;
    $line = [$a, $b, $sc, bcadd($a, $b, $sc), bcsub($a, $b, $sc), bcmul($a, $b, $sc), bccomp($a, $b, $sc)];
    try { $line[] = bcdiv($a, $b, $sc); $line[] = bcmod($a, $b, $sc); } catch (Throwable $e) { $line[] = 'E'; }
    try { $line[] = bcsqrt(ltrim($a, '-'), $sc); } catch (Throwable $e) { $line[] = 'E'; }
    $p = rnd2() % 9 - 4;
    $line[] = bcround($a, $p, $modes[rnd2() % 8]);
    $line[] = bcpow($a, (string)(rnd2() % 7 - 2), $sc);
    $x = new BcMath\Number($a); $y = new BcMath\Number($b);
    $line[] = ($x + $y)->value . '/' . ($x * $y)->value . '/' . ($x - $y)->value;
    try { $line[] = ($x / $y)->value . '/' . ($x % $y)->value; } catch (Throwable $e) { $line[] = 'E'; }
    try { $line[] = $x->sqrt()->value; } catch (Throwable $e) { $line[] = 'E'; }
    $line[] = ($x ** (rnd2() % 7 - 3))->value ?? '';
    echo implode(' ', $line), "\n";
}
