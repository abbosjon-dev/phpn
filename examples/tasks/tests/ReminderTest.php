<?php
// phpn test  — reminders: device registration, the queued push for tasks due today, the daily scheduled run.
// Under `phpn test` the queue is synchronous (jobs run at once) and Push::fake() keeps pushes in memory.

use App\Jobs\RemindDueTasks;
use App\Models\Task;
use Phpn\Push;
use Phpn\Queue;
use Phpn\Schedule;

require __DIR__ . '/../server.php';

beforeEach(function () {
    Push::fake();
});

test('the app registers its device token', function () {
    expect(post('/api/devices', ['token' => 'device-1', 'platform' => 'android']))->toHaveStatus(201);
    expect(post('/api/devices', ['token' => '', 'platform' => 'android']))->toHaveStatus(422);
    expect(array_column(Push::devices(), 'token'))->toContain('device-1');
});

test('a task due today sends a push at once', function () {
    post('/api/devices', ['token' => 'device-2', 'platform' => 'android']);
    expect(post('/api/tasks', ['title' => 'Pay rent', 'due' => date('Y-m-d')]))->toHaveStatus(201);
    $sent = Push::sent('device-2');
    expect($sent)->toHaveCount(1);
    expect($sent[0]['title'])->toBe('Due today');
    expect($sent[0]['body'])->toBe('Pay rent');
});

test('a task due later waits for its day', function () {
    post('/api/tasks', ['title' => 'Later', 'due' => date('Y-m-d', time() + 3 * 86400)]);
    expect(Push::sent())->toHaveCount(0);
});

test('the daily run reminds every open task due today', function () {
    Task::create(title: 'Open today', due: date('Y-m-d'));
    Task::create(title: 'Done today', due: date('Y-m-d'), done: true);
    $n = dispatch_sync(new RemindDueTasks());
    expect($n)->toBeGreaterThan(0);
    $bodies = array_column(Push::sent(), 'body');
    expect($bodies)->toContain('Open today');
    expect(in_array('Done today', $bodies, true))->toBeFalse();
});

test('the schedule runs the reminder job at 09:00', function () {
    $names = array_column(Schedule::list(), 'name');
    expect($names)->toContain('remind due tasks');
    expect(Schedule::$tasks[0]->expression())->toBe('0 9 * * *');
    expect(Queue::defaultConnection())->toBe('sync');
});
