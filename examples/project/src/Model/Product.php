<?php

namespace App\Model;

final class Product
{
    public function __construct(
        public readonly string $name,
        public readonly int $price,
        public int $qty = 0,
    ) {
        if ($price <= 0) {
            throw new \InvalidArgumentException("Price must be positive: $name");
        }
    }

    public function total(): int
    {
        return $this->price * $this->qty;
    }
}
