<?php

namespace App\Models;

use Database\Factories\LabelFactory;
use Phpn\Factory;
use Phpn\Model;

/** its factory does not follow the naming convention */
class Tag extends Model
{
    public string $name = '';

    protected static function newFactory(): ?Factory
    {
        return LabelFactory::new();
    }
}
