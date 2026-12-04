<?php

namespace App\Stores;

use Phpn\Store;

class Hisoblagich extends Store
{
    public int $n;
    public array $log = [];

    public function __construct(int $boshi)
    {
        $this->n = $boshi;
        echo "store: $boshi\n";
    }

    public function oshir(int $q = 1): void
    {
        $this->n += $q;
        echo "n = {$this->n}\n";
    }

    public function sekin(): string
    {
        echo "await ishladi\n";
        return 'tayyor';
    }
}
