<?php

namespace App\Models;

use Phpn\Model;
use Phpn\ModelQuery;

class User extends Model
{
    public string $name = '';
    public string $email = '';
    public string $role = 'reader';
    public ?int $created_at = null;
    public ?int $updated_at = null;

    public function posts(): ModelQuery
    {
        return $this->hasMany(Post::class);
    }
}
