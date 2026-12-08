<?php
// PHP 8.4: closures are named {closure:<where>:<line>} — in __FUNCTION__, stack traces, type errors and reflection
namespace App\Svc;

function strip(string $s): string
{
    return str_replace(__DIR__ . '/', '', $s);
}

$top = function () {
    return __FUNCTION__;
};
echo strip($top()), "\n";
$arrow = fn () => __FUNCTION__;
echo strip($arrow()), "\n";

function outer(): array
{
    $f = function () {
        $g = fn () => [__FUNCTION__, __METHOD__];
        return $g();
    };
    return array_merge([(function () { return __FUNCTION__; })()], $f());
}
echo strip(json_encode(outer())), "\n";

trait Greets
{
    public function greeter(): \Closure
    {
        return fn () => __FUNCTION__ . ' | ' . __METHOD__;
    }
}

class Worker
{
    use Greets;

    public function run(): string
    {
        $c = function () {
            return __FUNCTION__ . ' | ' . __METHOD__ . ' | ' . __CLASS__;
        };
        return $c();
    }

    public static function make(): \Closure
    {
        return static fn (int $x): int => $x * 2;
    }

    public function trace(): array
    {
        $c = function () {
            throw new \LogicException('trace');
        };
        try {
            $c();
        } catch (\LogicException $e) {
            return array_map(fn ($f) => ($f['class'] ?? '') . ($f['type'] ?? '') . $f['function'], $e->getTrace());
        }
        return [];
    }
}

$w = new Worker();
echo strip($w->run()), "\n";
echo strip(($w->greeter())()), "\n";
echo strip(json_encode($w->trace())), "\n";
try {
    Worker::make()('x');
} catch (\TypeError $e) {
    echo strip($e->getMessage()), "\n";
}
$variadic = function (int ...$n) {
};
try {
    $variadic(1, 'two');
} catch (\TypeError $e) {
    echo strip($e->getMessage()), "\n";
}
$r = new \ReflectionFunction($top);
echo strip($r->getName()), ' ', json_encode($r->isClosure()), "\n";
try {
    (function () {
        throw new \RuntimeException('boom');
    })();
} catch (\RuntimeException $e) {
    echo strip($e->getTrace()[0]['function']), "\n";
}
$nested = function () {
    return function () {
        return __FUNCTION__;
    };
};
echo strip($nested()()), "\n";
