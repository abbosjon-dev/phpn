<?php

namespace App\Models;

use Phpn\Model;

class Task extends Model
{
    const RULES = ['title' => 'required|string|max:20', 'priority' => 'in:low,normal,high', 'due' => 'nullable|date'];
    const FILLABLE = ['title', 'priority', 'due'];

    public int $project_id = 0;
    public string $title = '';
    public string $priority = 'normal';
    public ?string $due = null;
    public bool $done = false;
    public int $created = 0;
}
