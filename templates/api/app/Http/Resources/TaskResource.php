<?php

namespace App\Http\Resources;

use Phpn\Http\Request;
use Phpn\JsonResource;

/**
 * API resources turn models into the JSON clients see — the shape is decided here, not by the table, so columns can
 * change without breaking clients. TaskResource::make($task) is one task, TaskResource::collection($tasks) a list
 * (or a page, with "links" and "meta"); a controller returns either and the server sends {"data": ...}.
 */
class TaskResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'projectId' => $this->project_id,
            'title' => $this->title,
            'priority' => $this->priority,
            'done' => $this->done,
            'due' => $this->due,
            'overdue' => $this->overdue(),
            'url' => "/api/tasks/{$this->id}",
        ];
    }

    /** unix seconds -> ISO 8601 (UTC), null stays null */
    public static function time(?int $ts): ?string
    {
        return $ts === null ? null : gmdate('Y-m-d\TH:i:s\Z', $ts);
    }
}
