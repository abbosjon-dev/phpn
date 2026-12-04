<?php

namespace App\Models;

use Phpn\Model;

class Brief extends Model
{
    public int $owner = 0;
    public string $text = '';

    public function project(): ?Project
    {
        return $this->belongsTo(Project::class, 'owner');
    }
}
