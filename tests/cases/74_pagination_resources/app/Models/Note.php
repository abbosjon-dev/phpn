<?php

namespace App\Models;

use Phpn\Model;

class Note extends Model
{
    public int $article_id = 0;
    public string $text = '';
}
