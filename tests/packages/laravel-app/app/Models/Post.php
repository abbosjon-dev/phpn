<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

class Post extends Model
{
    protected $fillable = ['title', 'body', 'views', 'published_at', 'meta'];

    protected function casts(): array
    {
        return [
            'views' => 'integer',
            'published_at' => 'datetime',
            'meta' => 'collection',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function comments(): HasMany
    {
        return $this->hasMany(Comment::class);
    }

    public function scopePublished(Builder $q): void
    {
        $q->whereNotNull('published_at');
    }

    public function getExcerptAttribute(): string
    {
        return Str::limit((string)$this->body, 24);
    }
}
