<?php

namespace App\Models;

use Phpn\Model;

/** only created_at (no updated_at property), soft deletes */
class Comment extends Model
{
    const SOFT_DELETES = true;

    public int $post_id = 0;
    public string $body = '';
    public ?int $created_at = null;
    public ?int $deleted_at = null;

    public function post(): ?Post
    {
        return $this->belongsTo(Post::class);
    }
}
