<?php

namespace App\Http\Resources;

use Phpn\Http\Request;
use Phpn\JsonResource;

/**
 * a project — the task counts come from withCount() (Project::withTaskCounts(): the counts of a whole page are one
 * query, not two per project) and the tasks themselves only when they were eager loaded (whenLoaded)
 */
class ProjectResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'description' => $this->description,
            'archived' => $this->archived,
            'tasks' => [
                'total' => $this->whenCounted('tasks', default: 0),
                'open' => $this->whenAggregated('open_tasks_count', default: 0),
                'items' => TaskResource::collection($this->whenLoaded('tasks')),
            ],
            'createdAt' => TaskResource::time($this->created_at),
            'url' => "/api/projects/{$this->id}",
        ];
    }
}
