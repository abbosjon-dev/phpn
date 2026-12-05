<?php

namespace App\Http\Resources;

use App\Models\Task;

class TaskResource extends Resource
{
    public static function make(Task $t): array
    {
        return [
            'id' => $t->id,
            'projectId' => $t->project_id,
            'title' => $t->title,
            'priority' => $t->priority,
            'done' => $t->done,
            'due' => $t->due,
            'overdue' => $t->overdue(),
            'url' => "/api/tasks/{$t->id}",
        ];
    }

    /** @param list<Task> $tasks */
    public static function collection(array $tasks): array
    {
        return array_map(fn (Task $t) => TaskResource::make($t), $tasks);
    }
}
