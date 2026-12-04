<?php

namespace App\Models;

use Phpn\Model;
use Phpn\ModelQuery;

/** timestamps (declared properties) + soft deletes */
class Post extends Model
{
    const SOFT_DELETES = true;

    public int $author_id = 0;
    public string $title = '';
    public int $views = 0;
    public ?int $created_at = null;
    public ?int $updated_at = null;
    public ?int $deleted_at = null;

    public function author(): ?Author
    {
        return $this->belongsTo(Author::class);
    }

    public function comments(): ModelQuery
    {
        return $this->hasMany(Comment::class);
    }
}
