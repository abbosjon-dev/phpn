<?php
// Fiber (module 'fiber' in src/Driver.php): phpn has no separate fiber stacks, so a Fiber cannot be started; the
// class exists for libraries that only ask whether they run inside one (Fiber::getCurrent() is always null).

final class FiberError extends Error
{
}

final class Fiber
{
    private $callback;

    public function __construct(callable $callback)
    {
        $this->callback = $callback;
    }

    public static function getCurrent(): ?Fiber
    {
        return null;
    }

    public static function suspend(mixed $value = null): mixed
    {
        throw new FiberError('Cannot suspend outside of fiber');
    }

    public function start(mixed ...$args): mixed
    {
        throw new FiberError('Fibers are not supported by phpn');
    }

    public function resume(mixed $value = null): mixed
    {
        throw new FiberError('Cannot resume a fiber that is not suspended');
    }

    public function throw(Throwable $exception): mixed
    {
        throw new FiberError('Cannot resume a fiber that is not suspended');
    }

    public function getReturn(): mixed
    {
        throw new FiberError('Cannot get fiber return value: The fiber has not been started');
    }

    public function isStarted(): bool
    {
        return false;
    }

    public function isSuspended(): bool
    {
        return false;
    }

    public function isRunning(): bool
    {
        return false;
    }

    public function isTerminated(): bool
    {
        return false;
    }
}
