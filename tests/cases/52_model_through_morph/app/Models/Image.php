<?php

namespace App\Models;

use Phpn\Model;

class Image extends Model
{
    public string $url = '';
    public ?string $imageable_type = null;
    public ?int $imageable_id = null;

    public function imageable(): ?Model
    {
        return $this->morphTo();
    }
}
