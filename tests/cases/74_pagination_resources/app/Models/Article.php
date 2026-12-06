<?php

namespace App\Models;

use Phpn\Model;
use Phpn\ModelQuery;

class Article extends Model
{
    public int $author_id = 0;
    public string $title = '';
    public bool $published = false;
    public ?string $secret = null;

    public function author(): ?Author
    {
        return $this->belongsTo(Author::class);
    }

    public function notes(): ModelQuery
    {
        return $this->hasMany(Note::class)->orderBy('id');
    }

    public function labels(): ModelQuery
    {
        return $this->belongsToMany(Label::class)->withPivot('role')->orderBy('labels.id');
    }

    public function slug(): string
    {
        return strtolower(str_replace(' ', '-', $this->title));
    }
}
