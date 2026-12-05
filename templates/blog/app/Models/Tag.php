<?php

namespace App\Models;

use Phpn\Model;
use Phpn\ModelQuery;

class Tag extends Model
{
    public string $name = '';
    public string $slug = '';

    public function posts(): ModelQuery
    {
        return $this->belongsToMany(Post::class);
    }

    /** the tag with this name (by slug), created when missing */
    public static function named(string $name): Tag
    {
        $slug = trim((string)preg_replace('/[^a-z0-9]+/', '-', strtolower($name)), '-');
        return Tag::where('slug', $slug)->first() ?? Tag::create(name: $name, slug: $slug);
    }
}
