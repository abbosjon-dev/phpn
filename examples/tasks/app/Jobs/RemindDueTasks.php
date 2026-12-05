<?php

namespace App\Jobs;

use App\Models\Task;
use Phpn\Job;

/** scheduled daily (server.php): one SendTaskReminder per open task due today */
final class RemindDueTasks extends Job
{
    public function handle(): int
    {
        $n = 0;
        foreach (Task::where('due', date('Y-m-d'))->where('done', false)->get() as $task) {
            dispatch(new SendTaskReminder($task->id));
            $n++;
        }
        return $n;
    }
}
