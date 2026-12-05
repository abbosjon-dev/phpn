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
}
