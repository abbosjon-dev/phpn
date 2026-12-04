<?php

namespace App\Models;

use Phpn\Model;

class Comment extends Model
{
    public string $body = '';
    public string $commentable_type = '';
    public int $commentable_id = 0;

    public function commentable(): ?Model
    {
        return $this->morphTo();
    }

    /** explicit name and columns */
    public function parent(): ?Model
    {
        return $this->morphTo('commentable', 'commentable_type', 'commentable_id');
    }
}
