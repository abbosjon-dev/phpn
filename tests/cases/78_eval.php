<?php
// eval() of code known at compile time: compiled in place, sharing the caller's variables

var_dump(eval('return 1 + 2;'));
$x = 5;
eval('$y = $x * 2; $x++;');
echo "x=$x y=$y\n";
var_dump(eval('$z = 1;'));                 // no return: null
echo eval('return "con" . "cat";'), "\n";

// declarations
eval('function from_eval(string $a): string { return strtoupper($a) . "!"; }');
echo from_eval('hi'), "\n";
eval('class EvalPoint { public function __construct(public int $x = 0, public int $y = 0) {} '
    . 'public function len(): float { return sqrt($this->x ** 2 + $this->y ** 2); } }');
echo (new EvalPoint(3, 4))->len(), "\n";

// leaving PHP mode
eval('?>inline <b>html</b> <?php echo $x, "\n";');

// inside a function: the function's locals
function calc(int $a, int $b): int
{
    $sum = 0;
    eval('$sum = $a + $b; return;');
    return eval('return $sum * 10;');
}
echo calc(2, 3), "\n";

// a closure made by eval
$double = eval('return fn (int $n): int => $n * 2;');
echo implode(',', array_map($double, [1, 2, 3])), "\n";

// a namespace-free scope: names in eval code are global
namespace_test();
function namespace_test(): void
{
    echo eval('return \strlen("abcd") + count([1, 2]);'), "\n";
}

// syntax errors throw ParseError when the eval runs
try {
    eval('return 1 +;');
} catch (ParseError $e) {
    echo get_class($e), "\n";
}
echo "done\n";
