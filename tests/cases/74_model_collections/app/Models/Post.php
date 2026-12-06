<?php

namespace App\Models;

use Phpn\Model;
use Phpn\ModelQuery;
use Phpn\SoftDeletes;

class Post extends Model
{
    use SoftDeletes;

    const HIDDEN = ['created_at', 'updated_at', 'deleted_at'];

    public int $user_id = 0;
    public string $title = '';
    public int $views = 0;
    public bool $published = false;
    public ?int $created_at = null;
    public ?int $updated_at = null;

    public function user(): ?User
    {
        return $this->belongsTo(User::class);
    }

    public function comments(): ModelQuery
    {
        return $this->hasMany(Comment::class)->orderBy('id');
    }

    public function tags(): ModelQuery
    {
        return $this->belongsToMany(Tag::class)->withPivot('note')->orderBy('tags.id');
    }
}
