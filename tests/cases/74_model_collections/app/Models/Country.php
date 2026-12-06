<?php

namespace App\Models;

use Phpn\Model;
use Phpn\ModelQuery;

class Country extends Model
{
    public string $name = '';

    public function users(): ModelQuery
    {
        return $this->hasMany(User::class);
    }

    public function posts(): ModelQuery
    {
        return $this->hasManyThrough(Post::class, User::class)->orderBy('posts.id');
    }
}
