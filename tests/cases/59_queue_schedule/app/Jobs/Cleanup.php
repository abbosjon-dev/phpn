<?php

namespace App\Jobs;

final class Cleanup extends BaseJob
{
    public static int $count = 0;

    public function handle(): void
    {
        self::$count++;
        echo "  cleanup #" . self::$count . "\n";
    }
}
