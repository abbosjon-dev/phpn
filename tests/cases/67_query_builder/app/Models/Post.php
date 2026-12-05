<?php

namespace App\Models;

use Phpn\Model;
use Phpn\ModelQuery;

class Post extends Model
{
    public int $user_id = 0;
    public string $title = '';
    public int $views = 0;
    public bool $published = false;
    public float $price = 0;
    public ?array $tags = null;
    public ?int $created_at = null;
    public ?int $updated_at = null;

    public function user(): ?User
    {
        return $this->belongsTo(User::class);
    }

    public function comments(): ModelQuery
    {
        return $this->hasMany(Comment::class);
    }

    /** local scope: Post::popular(100) */
    public function scopePopular(ModelQuery $q, int $min = 50): void
    {
        $q->where('views', '>=', $min); // changes the query in place (no return needed)
    }

    public function scopePublished(ModelQuery $q): ModelQuery
    {
        return $q->where('published', true);
    }
}
