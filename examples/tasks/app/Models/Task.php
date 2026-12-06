<?php

namespace App\Models;

use Phpn\Model;
use Phpn\ModelQuery;

/**
 * Task model: table "tasks" (database/migrations), Task::all(), Task::find($id), $task->save().
 * Synced between devices by Phpn\Sync (column uuid); delete() only sets deleted_at, so deletions sync too.
 */
class Task extends Model
{
    const SOFT_DELETES = true;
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
    public ?int $updated_at = null;
    public ?int $deleted_at = null;
    /** the owner (users.id; null — a guest's task); set by the server, never mass-assigned */
    public ?int $user_id = null;

    /** local scope — a user's tasks (null: the shared guest list): Task::ownedBy(auth()->id())->latest()->get() */
    public function scopeOwnedBy(ModelQuery $q, ?int $userId): void
    {
        $q->where('user_id', $userId);
    }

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
