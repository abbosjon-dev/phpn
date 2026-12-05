<?php

namespace App\Controllers;

use App\Http\Requests\StoreTaskRequest;
use App\Models\Task;
use Phpn\Http\Request;

/**
 * REST API: parameters are bound by name ({id} from the path, the rest from the query or JSON body);
 * a FormRequest parameter is validated before the call, a model parameter ({task}) is loaded by id (404 if missing).
 * Accounts: a signed-in user (Bearer token or session) sees and changes only their own tasks (tasks.user_id);
 * guests share the tasks without a user.
 */
class TaskController
{
    // GET /api/tasks?page=2&q=milk
    public function index(int $page = 1, string $q = ''): array
    {
        return Task::where('user_id', auth()->id())->search('title', $q)->latest()->page($page)->get();
    }

    // POST /api/tasks  {"title": "..."}  -> 201
    public function store(StoreTaskRequest $req): Task
    {
        $task = Task::createWith(['user_id' => auth()->id()], $req->validated());
        broadcast('/live', ['type' => 'created', 'title' => $task->title]);
        return $task;
    }

    // not found -> 404 (route model binding)
    public function show(Task $task): Task
    {
        return $this->own($task);
    }

    // PUT /api/tasks/{task}  — mass assignment: only Task::FILLABLE columns, checked against Task::RULES
    public function update(Task $task, Request $r): Task
    {
        $this->own($task)->update($r->all());
        broadcast('/live', ['type' => 'updated', 'id' => $task->id]);
        return $task;
    }

    public function toggle(Task $task): Task
    {
        $this->own($task)->update(done: !$task->done);
        broadcast('/live', ['type' => 'updated', 'id' => $task->id]);
        return $task;
    }

    // -> 204
    public function destroy(Task $task): bool
    {
        $this->own($task)->delete();
        broadcast('/live', ['type' => 'deleted', 'id' => $task->id]);
        return true;
    }

    /** another user's task is answered like a missing one (404), so ids of other users' tasks are not revealed */
    private function own(Task $task): Task
    {
        if ($task->user_id !== auth()->id()) {
            abort(404);
        }
        return $task;
    }
}
