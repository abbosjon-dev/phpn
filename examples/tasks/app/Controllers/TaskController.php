<?php

namespace App\Controllers;

use App\Events\TaskChanged;
use App\Http\Requests\StoreTaskRequest;
use App\Jobs\SendTaskReminder;
use App\Models\Task;
use Phpn\Collection;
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
    public function index(int $page = 1, string $q = ''): Collection
    {
        return Task::ownedBy(auth()->id())->search('title', $q)->latest()->page($page)->get();
    }

    // POST /api/tasks  {"title": "..."}  -> 201
    public function store(StoreTaskRequest $req): Task
    {
        $task = Task::createWith(['user_id' => auth()->id()], $req->validated());
        $this->changed($task, 'created');
        $this->remind($task);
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
        $due = $task->due;
        $this->own($task)->update($r->all());
        $this->changed($task, 'updated');
        if ($task->due !== $due) {
            $this->remind($task);
        }
        return $task;
    }

    public function toggle(Task $task): Task
    {
        $this->own($task)->update(done: !$task->done);
        $this->changed($task, 'updated');
        return $task;
    }

    // -> 204
    public function destroy(Task $task): bool
    {
        $this->own($task)->delete();
        $this->changed($task, 'deleted');
        return true;
    }

    /**
     * live updates: a frame for the app's sync connection (/live), and the TaskChanged event for the owner's other
     * pages and devices (broadcasting; toOthers() leaves out the client that made this request)
     */
    private function changed(Task $task, string $action): void
    {
        broadcast('/live', $action === 'created' ? ['type' => 'created', 'title' => $task->title] : ['type' => $action, 'id' => $task->id]);
        broadcast(new TaskChanged($task, $action))->toOthers();
    }

    /** due today: a push reminder now (tasks due later get theirs from the daily RemindDueTasks run, server.php) */
    private function remind(Task $task): void
    {
        if ($task->due === date('Y-m-d') && !$task->done) {
            dispatch(new SendTaskReminder($task->id));
        }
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
