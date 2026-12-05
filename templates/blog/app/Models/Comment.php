<?php

namespace App\Models;

use Phpn\Model;

class Comment extends Model
{
    const RULES = ['author' => 'required|string|max:80', 'body' => 'required|string|min:2|max:2000'];
    const FILLABLE = ['author', 'body'];

    public int $post_id = 0;
    public string $author = '';
    public string $body = '';
    public ?int $created_at = null;
    public ?int $updated_at = null;

    public function post(): ?Post
    {
        return $this->belongsTo(Post::class);
    }
}
