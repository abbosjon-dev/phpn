<?php

namespace App\Jobs;

use Phpn\Job;

/** fails its first $failTimes attempts */
final class Flaky extends Job
{
    public int $tries = 3;
    public int|array $backoff = [10, 30];
    /** @var array<string, int> */
    public static array $runs = [];

    public function __construct(public string $name, public int $failTimes)
    {
    }

    public function handle(): void
    {
        self::$runs[$this->name] = (self::$runs[$this->name] ?? 0) + 1;
        if (self::$runs[$this->name] <= $this->failTimes) {
            throw new \RuntimeException("{$this->name} broke (run " . self::$runs[$this->name] . ')');
        }
        echo "  {$this->name} worked on attempt {$this->attempts()}\n";
    }
}
