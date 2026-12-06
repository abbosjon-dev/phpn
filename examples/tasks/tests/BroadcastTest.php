<?php
// phpn test  — live updates by broadcasting: TaskChanged to the owner's private channel (Broadcast::fake()), and who may
// subscribe to it (routes/channels.php, POST /broadcasting/auth)

require __DIR__ . '/../server.php';

use Phpn\Broadcast;

test("a user's task changes go to their private channel, not to the device that made them", function () {
    $r = post('/api/register', ['name' => 'Ann', 'email' => 'ann@example.com', 'password' => 'secret-ann']);
    $ann = ['Authorization' => 'Bearer ' . json_decode($r->body, true)['token']];
    $id = json_decode(get('/api/me', $ann)->body, true)['user']['id'];
    Broadcast::fake();
    $task = json_decode(post('/api/tasks', ['title' => 'Milk'], $ann + ['X-Socket-ID' => '7.1'])->body, true);
    patch("/api/tasks/{$task['id']}", [], $ann);
    delete("/api/tasks/{$task['id']}", $ann);
    $sent = Broadcast::broadcasted('TaskChanged');
    expect(array_map(fn ($b) => $b['data']['action'], $sent))->toBe(['created', 'updated', 'deleted']);
    expect($sent[0]['channels'])->toBe(["private-App.Models.User.$id"]);
    expect($sent[0]['data']['task']['title'])->toBe('Milk');
    expect($sent[0]['except'])->toBe('7.1');
    expect($sent[1]['data']['task']['done'])->toBeTrue();
});

test("a guest's tasks go to the public channel", function () {
    Broadcast::fake();
    post('/api/tasks', ['title' => 'Bread']);
    expect(Broadcast::broadcasted('TaskChanged')[0]['channels'])->toBe(['tasks']);
});

test('only the owner may subscribe to their channel', function () {
    $r = post('/api/register', ['name' => 'Bob', 'email' => 'bob@example.com', 'password' => 'secret-bob']);
    $bob = ['Authorization' => 'Bearer ' . json_decode($r->body, true)['token']];
    $id = json_decode(get('/api/me', $bob)->body, true)['user']['id'];
    $other = $id + 1;
    expect(post('/broadcasting/auth', ['socket_id' => '1.2', 'channel_name' => "private-App.Models.User.$id"], $bob))->toHaveStatus(200);
    expect(post('/broadcasting/auth', ['socket_id' => '1.2', 'channel_name' => "private-App.Models.User.$other"], $bob))->toHaveStatus(403);
    expect(post('/broadcasting/auth', ['socket_id' => '1.2', 'channel_name' => "private-App.Models.User.$id"]))->toHaveStatus(403);
});
