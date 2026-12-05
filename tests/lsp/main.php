<?php

use App\Models\Task;
use App\Stores\TaskStore;

/**
 * Sum of two integers.
 * phpn keeps both in native registers.
 */
function total(int $a, int $b): int
{
    $sum = $a + $b;
    return $sum;
}

$store = new TaskStore();
$task = $store->add('Write docs');
$task->finish();
echo $task->label(), "\n";
echo total(2, 3), "\n";
echo strlen($task->title), "\n";
foreach ($store->tasks as $t) {
    echo $t->title, "\n";
}
$store->first()?->finish();
$fn = fn (Task $x) => $x->title;
echo $store->remaining(), "\n";
