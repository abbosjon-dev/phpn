<?php

namespace App\Models;

use Phpn\Model;
use Phpn\ModelQuery;

class Tag extends Model
{
    public string $name = '';

    public function posts(): ModelQuery
    {
        return $this->morphedByMany(Post::class, 'taggable');
    }

    public function videos(): ModelQuery
    {
        return $this->morphedByMany(Video::class, 'taggable');
    }
}
