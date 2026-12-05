<?php

namespace App\Jobs;

use Phpn\Job;

final class SendReport extends Job
{
    public function __construct(public int $userId, public string $format = 'pdf', public ?string $note = null)
    {
    }

    public function handle(): void
    {
        echo "  report for user {$this->userId} as {$this->format}" . ($this->note !== null ? " ({$this->note})" : '') . " (attempt {$this->attempts()})\n";
    }
}
