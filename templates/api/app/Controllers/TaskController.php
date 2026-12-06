<?php

namespace App\Controllers;

use App\Http\Requests\TaskRequest;
use App\Http\Resources\TaskResource;
use App\Models\Project;
use App\Models\Task;
use Phpn\Http\Response;
use Phpn\JsonResource;

class TaskController
{
    // GET /api/projects/1/tasks?done=0
    public function index(Project $project, string $done = ''): JsonResource
    {
        $query = $project->tasks();
        if ($done !== '') {
            $query = $query->where('done', in_array($done, ['1', 'true'], true));
        }
        return TaskResource::collection($query->get());
    }

    public function show(Task $task): JsonResource
    {
        return TaskResource::make($task);
    }

    // POST /api/projects/1/tasks -> 201
    public function store(Project $project, TaskRequest $req): Response
    {
        $task = $project->tasks()->create($req->validated());
        return TaskResource::make($task)->response(201)->header('Location', "/api/tasks/{$task->id}");
    }

    public function update(Task $task, TaskRequest $req): JsonResource
    {
        return TaskResource::make($task->update($req->validated()));
    }

    public function destroy(Task $task): bool
    {
        $task->delete();
        return true;
    }
}
