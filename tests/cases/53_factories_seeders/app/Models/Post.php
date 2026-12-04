<?php

namespace App\Models;

use Phpn\Model;
use Phpn\ModelQuery;

class Post extends Model
{
    const RULES = ['title' => 'required|max:60'];
    public int $user_id = 0;
    public string $title = '';
    public string $body = '';
    public bool $published = false;
    public string $status = 'new';
    public ?int $created_at = null;
    public ?int $updated_at = null;

    public function user(): ?User
    {
        return $this->belongsTo(User::class);
    }

    public function author(): ?User
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function comments(): ModelQuery
    {
        return $this->morphMany(Comment::class, 'commentable');
    }

    public function tags(): ModelQuery
    {
        return $this->belongsToMany(Tag::class)->withPivot('note');
    }
}
