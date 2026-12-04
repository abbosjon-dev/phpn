<?php

namespace App\Controllers;

use App\Http\Requests\StoreTaskRequest;
use App\Models\Project;
use App\Models\Task;
use Phpn\Http\Request;

class TaskController
{
    public function store(Project $project, StoreTaskRequest $req): array
    {
        $task = $project->tasks()->create($req->validated());
        return ['task' => $task, 'validated' => $req->validated(), 'estimate' => $req->get('estimate', 0), 'raw' => $req->input('note', '-')];
    }

    // {id} fallback: the parameter name is not a route parameter
    public function show(Task $task): Task
    {
        return $task;
    }

    // ?Task -> null when missing (null -> 404 from the controller's own return)
    public function find(?Task $task): array
    {
        return ['found' => $task !== null, 'title' => $task?->title];
    }

    public function update(Task $task, Request $r): Task
    {
        return $task->update($r->all());
    }
}
