<?php

namespace App\Http\Resources;

use App\Models\Project;

class ProjectResource extends Resource
{
    public static function make(Project $p, bool $withTasks = false): array
    {
        $out = [
            'id' => $p->id,
            'name' => $p->name,
            'description' => $p->description,
            'archived' => $p->archived,
            'tasks' => ['total' => $p->tasks()->count(), 'open' => $p->tasks()->where('done', false)->count()],
            'createdAt' => self::time($p->created_at),
            'url' => "/api/projects/{$p->id}",
        ];
        if ($withTasks) {
            $out['tasks']['items'] = TaskResource::collection($p->tasks()->get());
        }
        return $out;
    }

    /** @param list<Project> $projects */
    public static function collection(array $projects): array
    {
        return array_map(fn (Project $p) => ProjectResource::make($p), $projects);
    }
}
