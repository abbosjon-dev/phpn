<?php

namespace App\Jobs;

use App\Models\Task;
use Phpn\Job;
use Phpn\Push;

/**
 * A push notification for a task that is due today, to the owner's devices (guests' tasks: the devices registered
 * without an account). Queued by TaskController and RemindDueTasks; run by `phpn queue:work` (or in the server process,
 * see server.php); in tests the sync queue runs it at once.
 */
final class SendTaskReminder extends Job
{
    public int $tries = 3;
    public int|array $backoff = [30, 300];

    public function __construct(public int $taskId)
    {
    }

    public function handle(): void
    {
        $task = Task::find($this->taskId);
        if ($task === null || $task->done || $task->due !== date('Y-m-d')) {
            return; // deleted, done or moved to another day since it was queued
        }
        $tokens = [];
        foreach (Push::devices($task->user_id) as $d) {
            if ($task->user_id !== null || $d['user_id'] === null) {
                $tokens[] = $d['token'];
            }
        }
        if ($tokens) {
            Push::send($tokens, title: 'Due today', body: $task->title, data: ['task' => $task->id]);
        }
    }
}
