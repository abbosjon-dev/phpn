<?php

namespace App\Jobs;

final class AlwaysFails extends BaseJob
{
    public int|array $backoff = 5;

    public function __construct(public string $why = 'no reason', public array $tags = [])
    {
    }

    public function handle(): void
    {
        throw new \LogicException($this->why);
    }

    public function failed(\Throwable $e): void
    {
        echo '  failed() called: ' . get_class($e) . ': ' . $e->getMessage() . ' tags=' . implode(',', $this->tags) . "\n";
    }
}
