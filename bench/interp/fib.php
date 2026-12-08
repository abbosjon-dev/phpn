<?php
// eval() interpreter benchmark: recursive function calls (naive Fibonacci).
// The code is built at run time, so phpn runs it in the interpreter (docs/language/eval-include.md).
$n = 26 + count($argv);
$code = <<<'PHP'
function fib($n) { return $n < 2 ? $n : fib($n - 1) + fib($n - 2); }
return fib(@N@);
PHP;
echo 'fib: ', eval(str_replace('@N@', (string)$n, $code)), "\n";
