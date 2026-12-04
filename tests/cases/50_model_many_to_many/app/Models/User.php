<?php

namespace App\Models;

use Phpn\Model;
use Phpn\ModelQuery;

class User extends Model
{
    public string $name = '';

    public function roles(): ModelQuery
    {
        return $this->belongsToMany(Role::class, 'memberships', 'member_id', 'group_id')->withPivot('level', 'id')->oldest();
    }
}
