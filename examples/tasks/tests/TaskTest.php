<?php
// phpn test  — model unit tests (plain classes, no server)

use App\Models\Task;

test('new task is open with normal priority', function () {
    $task = new Task(title: 'Buy milk');
    expect($task->done)->toBeFalse();
    expect($task->priority)->toBe('normal');
    expect($task->status())->toBe('status.open');
});

test('priority maps to a theme color', function () {
    expect((new Task(title: 'a', priority: 'high'))->color())->toBe('danger');
    expect((new Task(title: 'a', priority: 'low'))->color())->toBe('muted');
    expect(Task::PRIORITIES)->toHaveCount(3)->toContain('high');
});

test('only open tasks with a past due date are overdue', function () {
    expect((new Task(title: 'a', due: '2000-01-01'))->overdue())->toBeTrue();
    expect((new Task(title: 'a', done: true, due: '2000-01-01'))->overdue())->toBeFalse();
    expect((new Task(title: 'a'))->overdue())->toBeFalse();
});

test('saves, finds and deletes through the database', function () {
    $task = Task::create(title: 'Saved', priority: 'low');
    expect($task->id)->toBeGreaterThan(0);
    expect(Task::find($task->id)->title)->toBe('Saved');
    $task->update(done: true);
    expect(Task::where('done', true)->count())->toBe(1);
    expect(Task::all())->toHaveCount(1);
    expect($task->delete())->toBeTrue();
    expect(Task::find($task->id))->toBeNull();
});

test('validate() and errors() check RULES without throwing; fill() keeps to FILLABLE', function () {
    $task = new Task(priority: 'urgent');
    expect($task->validate())->toBeFalse();
    expect($task->errors())->toBe(['title' => 'title is required', 'priority' => 'priority must be one of: low, normal, high']);
    $task->fill(['title' => 'Ok', 'priority' => 'low', 'id' => 7, 'created' => 1]);
    expect($task->validate())->toBeTrue();
    expect($task->errors())->toBe([]);
    expect($task->id)->toBe(0);
    expect($task->created)->toBe(0);
});

test('factories build valid tasks; states override the definition', function () {
    fake()->seed(1);
    $tasks = Task::factory()->count(3)->done()->create();
    expect($tasks)->toHaveCount(3);
    expect(Task::where('done', true)->count())->toBe(3);
    $urgent = Task::factory()->urgent()->make(['title' => 'Now']);
    expect($urgent->id)->toBe(0);
    expect($urgent->priority)->toBe('high');
    expect($urgent->title)->toBe('Now');
    expect($urgent->validate())->toBeTrue();
});
