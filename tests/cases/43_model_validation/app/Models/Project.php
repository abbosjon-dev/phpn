<?php

namespace App\Models;

use Phpn\Model;
use Phpn\ModelQuery;

/** GUARDED instead of FILLABLE: everything but id and owner */
class Project extends Model
{
    const RULES = ['name' => 'required|min:2'];
    const GUARDED = ['id', 'owner'];

    public string $name = '';
    public string $owner = '';

    public function tasks(): ModelQuery
    {
        return $this->hasMany(Task::class);
    }
}
