<?php

namespace App\Models;

use Phpn\Model;
use Phpn\ModelQuery;

class User extends Model
{
    public string $name = '';
    public string $email = '';
    public ?string $country = null;
    public bool $vip = false;
    public int $score = 0;
    public ?array $meta = null;

    public function posts(): ModelQuery
    {
        return $this->hasMany(Post::class);
    }

    public function publishedPosts(): ModelQuery
    {
        return $this->hasMany(Post::class)->where('published', true);
    }
}
