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

    /** conditions in the relation method apply to eager loading too */
    public function openTasks(): ModelQuery
    {
        return $this->hasMany(Task::class)->where('done', false)->latest();
    }

    /** custom foreign key: briefs.owner */
    public function brief(): ?Brief
    {
        return $this->hasOne(Brief::class, 'owner');
    }

    public function label(): string
    {
        return strtoupper($this->name);
    }
}
