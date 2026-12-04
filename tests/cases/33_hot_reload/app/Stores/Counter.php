<?php

namespace App\Stores;

use Phpn\Store;

class Counter extends Store
{
    public int $n = 0;
    public array $history = [];

    public function increment(): void
    {
        $this->n++;
        $this->history[] = '+1';
        $this->notify();
    }
}
