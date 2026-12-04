<?php

namespace App\Service;

use App\Model\Product;
use Text\Table;
use function Text\money;

final class Inventory
{
    /** @var Product[] */
    private array $products = [];

    public function add(string $name, int $price, int $qty): void
    {
        $this->products[] = new Product($name, $price, $qty);
    }

    public function report(): Table
    {
        $t = new Table(['Product', 'Price', 'Qty', 'Total']);
        foreach ($this->products as $p) {
            $t->row([$p->name, money($p->price), $p->qty, money($p->total())]);
        }
        return $t;
    }
}
