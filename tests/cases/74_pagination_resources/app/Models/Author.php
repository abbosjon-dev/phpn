<?php

namespace App\Models;

use Phpn\Model;
use Phpn\ModelQuery;

class Author extends Model
{
    public string $name = '';
    public string $email = '';

    public function articles(): ModelQuery
    {
        return $this->hasMany(Article::class)->orderBy('id');
    }
}
