<?php
// Eratosfen g'alviri
function primes(int $n): array {
    $sieve = array_fill(0, $n + 1, true);
    $sieve[0] = $sieve[1] = false;
    for ($i = 2; $i * $i <= $n; $i++) {
        if (!$sieve[$i]) continue;
        for ($j = $i * $i; $j <= $n; $j += $i) $sieve[$j] = false;
    }
    return array_keys(array_filter($sieve));
}
$p = primes(100);
echo count($p), ": ", implode(" ", $p), "\n";
echo count(primes(100000)), "\n";

// Bubble sort
function bubble(array $a): array {
    $n = count($a);
    for ($i = 0; $i < $n; $i++)
        for ($j = 0; $j < $n - $i - 1; $j++)
            if ($a[$j] > $a[$j + 1]) { $t = $a[$j]; $a[$j] = $a[$j + 1]; $a[$j + 1] = $t; }
    return $a;
}
$data = [64, 34, 25, 12, 22, 11, 90, 5];
echo implode(",", bubble($data)), " | original: ", implode(",", $data), "\n";

// Quicksort (rekursiv, funksional)
function qsort(array $a): array {
    if (count($a) < 2) return $a;
    $pivot = array_shift($a);
    $left = array_filter($a, fn($x) => $x < $pivot);
    $right = array_filter($a, fn($x) => $x >= $pivot);
    return array_merge(qsort($left), [$pivot], qsort($right));
}
echo implode(",", qsort([3, 6, 1, 8, 2, 9, 4, 7, 5, 0])), "\n";

// Matritsa ko'paytirish
function matmul($a, $b) {
    $n = count($a); $m = count($b[0]); $k = count($b);
    $c = [];
    for ($i = 0; $i < $n; $i++)
        for ($j = 0; $j < $m; $j++) {
            $s = 0;
            for ($x = 0; $x < $k; $x++) $s += $a[$i][$x] * $b[$x][$j];
            $c[$i][$j] = $s;
        }
    return $c;
}
echo json_encode(matmul([[1, 2], [3, 4]], [[5, 6], [7, 8]])), "\n";

// So'zlar chastotasi
$text = "olma nok olma uzum nok olma gilos";
$freq = [];
foreach (explode(" ", $text) as $w) {
    if (!isset($freq[$w])) $freq[$w] = 0;
    $freq[$w]++;
}
arsort($freq);
foreach ($freq as $w => $c) echo "$w: ", str_repeat("*", $c), "\n";

// Memoizatsiya bilan fibonachchi
function fibm(int $n, array &$memo = []): int {
    if ($n < 2) return $n;
    if (isset($memo[$n])) return $memo[$n];
    return $memo[$n] = fibm($n - 1, $memo) + fibm($n - 2, $memo);
}
$memo = [];
echo fibm(90, $memo), "\n";

// Hanoi minoralari
function hanoi(int $n, string $from, string $to, string $via, int &$moves): void {
    if ($n == 0) return;
    hanoi($n - 1, $from, $via, $to, $moves);
    $moves++;
    hanoi($n - 1, $via, $to, $from, $moves);
}
$moves = 0;
hanoi(16, 'A', 'C', 'B', $moves);
echo "hanoi: $moves\n";

// Bank hisobi (massivlar bilan "obyekt")
function hisob_yarat(string $egasi): array { return ['egasi' => $egasi, 'balans' => 0, 'tarix' => []]; }
function kirim(array $h, int $summa): array { $h['balans'] += $summa; $h['tarix'][] = "+$summa"; return $h; }
function chiqim(array $h, int $summa): array {
    if ($summa > $h['balans']) { $h['tarix'][] = "rad:$summa"; return $h; }
    $h['balans'] -= $summa; $h['tarix'][] = "-$summa"; return $h;
}
$h = hisob_yarat("Abbos");
$h = kirim($h, 1000);
$h = chiqim($h, 300);
$h = chiqim($h, 5000);
printf("%s: %s so'm (%s)\n", $h['egasi'], number_format($h['balans'], 0, '.', ' '), implode(", ", $h['tarix']));

// Collatz
$maxLen = 0; $best = 0;
for ($i = 1; $i < 30000; $i++) {
    $n = $i; $len = 1;
    while ($n != 1) { $n = $n % 2 == 0 ? $n / 2 : 3 * $n + 1; $len++; }
    if ($len > $maxLen) { $maxLen = $len; $best = $i; }
}
echo "collatz: $best ($maxLen)\n";
