<?php

namespace App\Models;

use Phpn\Model;
use Phpn\ModelQuery;

class User extends Model
{
    const SOFT_DELETES = true;
    public ?int $country_id = null;
    public string $name = '';
    public ?int $deleted_at = null;

    public function posts(): ModelQuery
    {
        return $this->hasMany(Post::class);
    }

    public function avatar(): ?Image
    {
        return $this->morphOne(Image::class, 'imageable');
    }
}
