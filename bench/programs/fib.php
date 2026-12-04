<?php
// function calls and recursion: naive Fibonacci
function fib(int $n): int
{
    return $n < 2 ? $n : fib($n - 1) + fib($n - 2);
}

$sum = 0;
for ($i = 0; $i < 5; $i++) {
    $sum += fib(32);
}
echo "fib: $sum\n";
