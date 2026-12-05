<?php

namespace App\Models;

use Phpn\Model;

class Task extends Model
{
    const PRIORITIES = ['low', 'normal', 'high'];
    const RULES = ['title' => 'required|string|max:200', 'priority' => 'in:low,normal,high', 'due' => 'nullable|date'];
    const FILLABLE = ['title', 'priority', 'done', 'due'];

    public int $project_id = 0;
    public string $title = '';
    public string $priority = 'normal';
    public bool $done = false;
    public ?string $due = null;
    public ?int $created_at = null;
    public ?int $updated_at = null;

    public function project(): ?Project
    {
        return $this->belongsTo(Project::class);
    }

    public function overdue(): bool
    {
        return !$this->done && $this->due !== null && $this->due < gmdate('Y-m-d');
    }
}
