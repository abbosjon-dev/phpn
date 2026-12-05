<?php

namespace App\Models;

use Phpn\Model;
use Phpn\ModelQuery;

class Author extends Model
{
    public string $name = '';

    public function posts(): ModelQuery
    {
        return $this->hasMany(Post::class);
    }

    public function allPosts(): ModelQuery
    {
        return $this->hasMany(Post::class)->withTrashed()->oldest(); // PostgreSQL returns updated rows in another order without ORDER BY
    }
}
