<?php

namespace App\Models;

use Phpn\Model;

/** synced without soft deletes: a deleted row is kept only as a tombstone in the sync shadow */
class Note extends Model
{
    const TIMESTAMPS = false;

    public string $body = '';
}
