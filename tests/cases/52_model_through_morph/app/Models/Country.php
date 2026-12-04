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
        return $this->hasManyThrough(Post::class, User::class);
    }

    /** explicit keys and a condition chained in the relation */
    public function recentPosts(): ModelQuery
    {
        return $this->hasManyThrough(Post::class, User::class, 'country_id', 'user_id', 'id', 'id')->latest();
    }

    public function firstPost(): ?Post
    {
        return $this->hasOneThrough(Post::class, User::class);
    }
}
