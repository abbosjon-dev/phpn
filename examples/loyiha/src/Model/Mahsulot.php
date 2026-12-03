<?php

namespace App\Model;

final class Mahsulot
{
    public function __construct(
        public readonly string $nom,
        public readonly int $narx,
        public int $soni = 0,
    ) {
        if ($narx <= 0) {
            throw new \InvalidArgumentException("Narx musbat bo'lishi kerak: $nom");
        }
    }

    public function jami(): int
    {
        return $this->narx * $this->soni;
    }
}
