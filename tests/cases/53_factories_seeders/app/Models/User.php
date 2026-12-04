<?php

namespace App\Models;

use Phpn\Model;
use Phpn\ModelQuery;

class User extends Model
{
    public string $name = '';
    public string $email = '';
    public bool $admin = false;
    public ?int $created_at = null;
    public ?int $updated_at = null;

    public function posts(): ModelQuery
    {
        return $this->hasMany(Post::class);
    }

    public function profile(): ?Profile
    {
        return $this->hasOne(Profile::class);
    }

    public function comments(): ModelQuery
    {
        return $this->morphMany(Comment::class, 'commentable');
    }
}
