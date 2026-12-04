<?php

namespace App\Models;

use Phpn\Model;
use Phpn\ModelQuery;

class Post extends Model
{
    const SOFT_DELETES = true;
    public int $user_id = 0;
    public string $title = '';
    public ?int $deleted_at = null;

    public function comments(): ModelQuery
    {
        return $this->morphMany(Comment::class, 'commentable');
    }

    public function image(): ?Image
    {
        return $this->morphOne(Image::class, 'imageable');
    }

    public function tags(): ModelQuery
    {
        return $this->morphToMany(Tag::class, 'taggable')->withPivot('note');
    }
}
