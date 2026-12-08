<?php
// debug_backtrace() (Laravel's once() / withoutRecursion() read the caller's file, line, class and object from it),
// ReflectionFunction::getClosureUsedVariables(), and the file:line of exceptions and trace frames across files

$check = (require __DIR__ . '/helpers.php')(1);
echo "closure returned $check\n";

class Model
{
    public function __construct(public string $name)
    {
    }

    public function touchOwners(): string
    {
        return $this->withoutRecursion(fn () => 'touched ' . $this->name);
    }

    protected function withoutRecursion(callable $callback): string
    {
        $trace = debug_backtrace(DEBUG_BACKTRACE_PROVIDE_OBJECT, 2);
        echo frames($trace), "\n";
        echo 'caller object is $this: ', var_export(($trace[1]['object'] ?? null) === $this, true), "\n";
        $ignored = debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS);
        echo frames($ignored), "\n";
        return $callback();
    }

    public static function make(string $n): static
    {
        return (new static($n))->log();
    }

    public function log(): static
    {
        echo frames(debug_backtrace(0)), "\n";
        return $this;
    }
}

class Post extends Model
{
}

function outer(Model $m): string
{
    return $m->touchOwners();
}

echo outer(new Post('p1')), "\n";
Post::make('p2');
echo count(debug_backtrace()), " frames at the top level\n";

$prefix = 'id';
$count = 3;
$obj = new Post('captured');
$byRef = 1;
$fn = function (int $x) use ($prefix, &$byRef, $obj) {
    return $prefix . $x . $byRef . $obj->name;
};
$byRef = 2;
foreach ((new ReflectionFunction($fn))->getClosureUsedVariables() as $k => $v) {
    echo "$k = ", is_object($v) ? get_class($v) : var_export($v, true), "\n";
}
$arrow = fn ($y) => $prefix . $count . $y;
$used = (new ReflectionFunction($arrow))->getClosureUsedVariables();
ksort($used);
echo json_encode($used), "\n";
echo json_encode((new ReflectionFunction(fn () => 1))->getClosureUsedVariables()), "\n";

$returned = require __DIR__ . '/helpers.php';
try {
    $returned(5);
} catch (RuntimeException $e) {
    echo get_class($e), ': ', $e->getMessage(), ' at ', basename($e->getFile()), ':', $e->getLine(), "\n";
    echo frames($e->getTrace()), "\n";
}

function deep(int $n): void
{
    if ($n === 0) {
        throw new LogicException('bottom');
    }
    deep(
        $n - 1
    );
}
try {
    deep(2);
} catch (LogicException $e) {
    echo basename($e->getFile()), ':', $e->getLine(), ' ', frames($e->getTrace()), "\n";
}
