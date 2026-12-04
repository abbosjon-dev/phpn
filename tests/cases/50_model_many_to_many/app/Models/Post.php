<?php

namespace App\Models;

use Phpn\Model;
use Phpn\ModelQuery;

class Post extends Model
{
    public string $title = '';
    public ?int $created_at = null;
    public ?int $updated_at = null;

    /** pivot post_tag (post_id, tag_id) with a note column and timestamps */
    public function tags(): ModelQuery
    {
        return $this->belongsToMany(Tag::class)->withPivot('note')->withTimestamps()->orderBy('name');
    }

    /** the same relation without extra pivot columns or order */
    public function plainTags(): ModelQuery
    {
        return $this->belongsToMany(Tag::class);
    }

    public function notedTags(): ModelQuery
    {
        return $this->tags()->wherePivot('note', '!=', null);
    }
}
