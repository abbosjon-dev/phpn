<?php

namespace App\Models;

use Phpn\Model;

/** TIMESTAMPS = false: the columns exist and are declared, but are not filled */
class Account extends Model
{
    const TIMESTAMPS = false;

    public string $name = '';
    public int $balance = 0;
    public ?int $created_at = null;
    public ?int $updated_at = null;
}
