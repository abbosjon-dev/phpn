<?php

namespace App\Models;

use Phpn\Model;
use Phpn\ModelQuery;

class Project extends Model
{
    public string $name = '';

    public function tasks(): ModelQuery
    {
        return $this->hasMany(Task::class);
    }

    /** custom foreign key: briefs.owner */
    public function brief(): ?Brief
    {
        return $this->hasOne(Brief::class, 'owner');
    }
}
