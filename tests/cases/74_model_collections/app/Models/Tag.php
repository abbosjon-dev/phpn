<?php

namespace App\Models;

use Phpn\Model;
use Phpn\ModelQuery;

class Tag extends Model
{
    public string $name = '';

    public function posts(): ModelQuery
    {
        return $this->belongsToMany(Post::class)->orderBy('posts.id');
    }
}
