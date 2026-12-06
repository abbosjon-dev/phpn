<?php

namespace App\Models;

use Phpn\Model;
use Phpn\ModelQuery;

class Project extends Model
{
    const RULES = ['name' => 'required|string|max:100'];
    const FILLABLE = ['name', 'description', 'archived'];

    public string $name = '';
    public string $description = '';
    public bool $archived = false;
    public ?int $created_at = null;
    public ?int $updated_at = null;

    public function tasks(): ModelQuery
    {
        return $this->hasMany(Task::class)->oldest();
    }

    /** the task counts ProjectResource shows (tasks_count, open_tasks_count): Project::withTaskCounts()->paginate() */
    public function scopeWithTaskCounts(ModelQuery $q): void
    {
        $q->withCount('tasks', ['tasks as open_tasks_count' => fn (ModelQuery $t) => $t->where('done', false)]);
    }

    /** the same counts for a project already in hand (after create / update) */
    public function loadTaskCounts(): static
    {
        return $this->loadCount('tasks', ['tasks as open_tasks_count' => fn (ModelQuery $t) => $t->where('done', false)]);
    }
}
