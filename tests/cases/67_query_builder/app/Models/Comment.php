<?php

namespace App\Models;

use Phpn\Model;

class Comment extends Model
{
    public int $post_id = 0;
    public string $body = '';
}
