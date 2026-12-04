<?php

namespace App\Models;

use Phpn\Model;

/** Task model: table "tasks" (database/migrations), Task::all(), Task::find($id), $task->save() */
class Task extends Model
{
    const PRIORITIES = ['low', 'normal', 'high'];
    /** checked by save() / create() / update(): invalid -> 422 with per-field errors */
    const RULES = ['title' => 'required|string|max:200', 'priority' => 'in:low,normal,high', 'due' => 'nullable|date'];
    /** mass assignment: Task::create($data) / $task->update($data) take only these columns (not id, created) */
    const FILLABLE = ['title', 'priority', 'due', 'done'];

    public string $title = '';
    public bool $done = false;
    public int $created = 0;
    public string $priority = 'normal';
    public string $due = '';

    /** translation key of the status: t($task->status()) */
    public function status(): string
    {
        return $this->done ? 'status.done' : 'status.open';
    }

    public function color(): string
    {
        return match ($this->priority) {
            'high' => 'danger',
            'low' => 'muted',
            default => 'primary',
        };
    }

    public function overdue(): bool
    {
        return !$this->done && $this->due !== '' && $this->due < date('Y-m-d');
    }
}
