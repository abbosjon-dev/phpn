<?php

namespace App\Controllers;

use App\Http\Requests\StoreTaskRequest;
use App\Models\Task;
use Phpn\Http\Request;

/**
 * REST API: parameters are bound by name ({id} from the path, the rest from the query or JSON body);
 * a FormRequest parameter is validated before the call, a model parameter ({task}) is loaded by id (404 if missing).
 */
class TaskController
{
    // GET /api/tasks?page=2&q=milk
    public function index(int $page = 1, string $q = ''): array
    {
        return Task::query()->search('title', $q)->latest()->page($page)->get();
    }

    // POST /api/tasks  {"title": "..."}  -> 201
    public function store(StoreTaskRequest $req): Task
    {
        $task = Task::create($req->validated());
        broadcast('/live', ['type' => 'created', 'title' => $task->title]);
        return $task;
    }

    // not found -> 404 (route model binding)
    public function show(Task $task): Task
    {
        return $task;
    }

    // PUT /api/tasks/{task}  — mass assignment: only Task::FILLABLE columns, checked against Task::RULES
    public function update(Task $task, Request $r): Task
    {
        $task->update($r->all());
        broadcast('/live', ['type' => 'updated', 'id' => $task->id]);
        return $task;
    }

    public function toggle(Task $task): Task
    {
        $task->update(done: !$task->done);
        broadcast('/live', ['type' => 'updated', 'id' => $task->id]);
        return $task;
    }

    // -> 204
    public function destroy(Task $task): bool
    {
        $task->delete();
        broadcast('/live', ['type' => 'deleted', 'id' => $task->id]);
        return true;
    }
}
