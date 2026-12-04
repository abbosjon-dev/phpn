<?php

namespace App\Models;

use Phpn\Model;
use Phpn\ModelQuery;

class Role extends Model
{
    public string $name = '';

    public function users(): ModelQuery
    {
        return $this->belongsToMany(User::class, 'memberships', 'group_id', 'member_id')->latest();
    }
}
