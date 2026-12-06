<?php

namespace App\Models;

use Phpn\Model;
use Phpn\ModelQuery;

class User extends Model
{
    const HIDDEN = ['password', 'created_at', 'updated_at'];
    const APPENDS = ['initial'];

    public ?int $country_id = null;
    public string $name = '';
    public string $password = '';
    public ?int $created_at = null;
    public ?int $updated_at = null;

    public function posts(): ModelQuery
    {
        return $this->hasMany(Post::class)->orderBy('id');
    }

    public function country(): ?Country
    {
        return $this->belongsTo(Country::class);
    }

    public function getInitialAttribute(): string
    {
        return substr($this->name, 0, 1);
    }

    public function scopeNamed(ModelQuery $q, string $prefix): void
    {
        $q->where('name', 'like', "$prefix%");
    }
}
