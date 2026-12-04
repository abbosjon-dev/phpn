<?php

namespace App\Models;

use Phpn\Model;

class Mechanic extends Model
{
    public string $name = '';

    public function carOwner(): ?Owner
    {
        return $this->hasOneThrough(Owner::class, Car::class);
    }
}
