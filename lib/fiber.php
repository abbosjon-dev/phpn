<?php
// Fiber (module 'fiber' in src/Driver.php): each fiber runs on a stack of its own, switched to as a generator's is
// (runtime/gen.c, __phpn_fiber()); Fiber::suspend() returns to the code that started or resumed the fiber.

final class FiberError extends Error
{
}

final class Fiber
{
    /** the fiber's PGen (runtime/gen.c): its own stack, as a generator has */
    private int $h;

    public function __construct(callable $callback)
    {
        $this->h = __phpn_fiber(0, $this, $callback);
    }

    /** var_dump() and print_r() show no properties, as for PHP's Fiber */
    public function __debugInfo(): array
    {
        return [];
    }

    public static function getCurrent(): ?Fiber
    {
        return __phpn_fiber(7);
    }

    public static function suspend(mixed $value = null): mixed
    {
        return __phpn_fiber(6, $value);
    }

    public function start(mixed ...$args): mixed
    {
        return __phpn_fiber(1, $this->h, $args);
    }

    public function resume(mixed $value = null): mixed
    {
        return __phpn_fiber(2, $this->h, $value);
    }

    public function throw(Throwable $exception): mixed
    {
        return __phpn_fiber(3, $this->h, $exception);
    }

    public function getReturn(): mixed
    {
        return __phpn_fiber(4, $this->h);
    }

    public function isStarted(): bool
    {
        return __phpn_fiber(5, $this->h) !== 0;
    }

    public function isSuspended(): bool
    {
        return __phpn_fiber(5, $this->h) === 1;
    }

    public function isRunning(): bool
    {
        return __phpn_fiber(5, $this->h) === 2;
    }

    public function isTerminated(): bool
    {
        return __phpn_fiber(5, $this->h) === 3;
    }
}
