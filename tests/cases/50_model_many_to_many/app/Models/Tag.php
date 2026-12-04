<?php

namespace App\Models;

use Phpn\Model;
use Phpn\ModelQuery;

class Tag extends Model
{
    const SOFT_DELETES = true;

    public string $name = '';
    public ?int $deleted_at = null;

    public function posts(): ModelQuery
    {
        return $this->belongsToMany(Post::class)->orderBy('title');
    }
}
