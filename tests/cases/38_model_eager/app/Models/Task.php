<?php

namespace App\Models;

use Phpn\Model;

class Task extends Model
{
    public int $project_id = 0;
    public string $title = '';
    public bool $done = false;

    public function project(): ?Project
    {
        return $this->belongsTo(Project::class);
    }
}
