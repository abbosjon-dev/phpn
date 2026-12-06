<?php

namespace App\Models;

use App\Scopes\ApprovedScope;
use Phpn\Model;

class Comment extends Model
{
    const GLOBAL_SCOPES = [ApprovedScope::class];

    public int $post_id = 0;
    public string $body = '';
    public bool $approved = true;

    public function post(): ?Post
    {
        return $this->belongsTo(Post::class);
    }
}
