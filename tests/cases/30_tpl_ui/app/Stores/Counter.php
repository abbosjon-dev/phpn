<?php

namespace App\Stores;

use Phpn\Store;

class Counter extends Store
{
    public int $n;
    public array $log = [];

    public function __construct(int $start)
    {
        $this->n = $start;
        echo "store: $start\n";
    }

    public function increment(int $q = 1): void
    {
        $this->n += $q;
        echo "n = {$this->n}\n";
    }

    public function slow(): string
    {
        echo "await ran\n";
        return 'ready';
    }
}
