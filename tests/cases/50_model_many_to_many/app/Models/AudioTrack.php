<?php

namespace App\Models;

use Phpn\Model;
use Phpn\ModelQuery;

class AudioTrack extends Model
{
    public function tags(): ModelQuery
    {
        return $this->belongsToMany(Tag::class);
    }
}
