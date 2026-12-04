<?php

namespace App\Stores;

use Phpn\Store;

class Hisob extends Store
{
    public int $n = 0;
    public array $tarix = [];

    public function oshir(): void
    {
        $this->n++;
        $this->tarix[] = '+1';
        $this->notify();
    }
}
