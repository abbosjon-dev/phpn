<?php

namespace App\Controllers;

use App\Models\Task;
use Phpn\Http\Request;

/** REST API: parameters are bound by name ({id} from the path, the rest from the query or JSON body) */
class TaskController
{
    // GET /api/tasks?page=2&q=milk
    public function index(int $page = 1, string $q = ''): array
    {
        return Task::query()->search('title', $q)->latest()->page($page)->get();
    }

    // POST /api/tasks  {"title": "..."}  -> 201
    public function store(Request $r): Task
    {
        $d = $r->validate(title: 'required|max:200', priority: 'in:low,normal,high', due: 'date');
        $task = Task::create(title: $d['title'], priority: $d['priority'] ?? 'normal', due: $d['due'] ?? '');
        broadcast('/live', ['type' => 'created', 'title' => $task->title]);
        return $task;
    }

    // not found -> 404
    public function show(int $id): ?Task
    {
        return Task::find($id);
    }

    public function toggle(int $id): Task
    {
        $task = Task::findOrFail($id);
        $task->update(done: !$task->done);
        broadcast('/live', ['type' => 'updated', 'id' => $id]);
        return $task;
    }

    // -> 204
    public function destroy(int $id): bool
    {
        Task::findOrFail($id)->delete();
        broadcast('/live', ['type' => 'deleted', 'id' => $id]);
        return true;
    }
}
