<?php

namespace App\Stores;

use App\Models\Task;

class TaskStore
{
    /** @var list<Task> */
    public array $tasks = [];

    public function add(string $title): Task
    {
        $task = new Task($title);
        $this->tasks[] = $task;
        return $task;
    }

    public function first(): ?Task
    {
        return $this->tasks[0] ?? null;
    }

    public function remaining(): int
    {
        $n = 0;
        foreach ($this->tasks as $t) {
            if (!$t->done) {
                $n++;
            }
        }
        return $n;
    }
}
