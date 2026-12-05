<?php

namespace App\Models;

use Phpn\Model;

class Note extends Model
{
    const FILLABLE = ['text'];

    public int $user_id = 0;
    public string $text = '';
}
