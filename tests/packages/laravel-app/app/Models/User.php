<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class User extends Model
{
    protected $fillable = ['name', 'email', 'is_admin', 'settings'];

    protected $hidden = ['email'];

    protected $casts = [
        'is_admin' => 'boolean',
        'settings' => 'array',
    ];

    protected $appends = ['initials'];

    public function posts(): HasMany
    {
        return $this->hasMany(Post::class);
    }

    protected function initials(): Attribute
    {
        return Attribute::get(fn () => collect(explode(' ', $this->name))->map(fn ($p) => $p[0])->implode(''));
    }
}
