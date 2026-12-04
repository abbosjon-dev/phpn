<?php

namespace App\Models;

use Phpn\Model;
use Phpn\ModelQuery;

class Video extends Model
{
    public string $title = '';

    public function comments(): ModelQuery
    {
        return $this->morphMany(Comment::class, 'commentable')->oldest();
    }

    public function tags(): ModelQuery
    {
        return $this->morphToMany(Tag::class, 'taggable');
    }
}
