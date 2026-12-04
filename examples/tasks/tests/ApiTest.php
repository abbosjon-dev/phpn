<?php
// phpn test  — the server from server.php is called in-process (no network, fresh database)

require __DIR__ . '/../server.php';

test('creates a task', function () {
    expect(post('/api/tasks', ['title' => 'Write tests', 'priority' => 'high']))
        ->toHaveStatus(201)
        ->toHaveJson(['title' => 'Write tests', 'priority' => 'high', 'done' => false]);
});

test('validates input', function () {
    expect(post('/api/tasks', ['priority' => 'urgent']))
        ->toHaveStatus(422)
        ->toHaveJson(['errors' => ['title' => 'title is required']]);
});

test('toggles and deletes', function () {
    $id = json_decode(post('/api/tasks', ['title' => 'Temp'])->body, true)['id'];
    expect(patch("/api/tasks/$id"))->toHaveStatus(200)->toHaveJson(['done' => true]);
    expect(delete("/api/tasks/$id"))->toHaveStatus(204);
    expect(get("/api/tasks/$id"))->toHaveStatus(404);
});

test('home page renders html', function () {
    $r = get('/');
    expect($r)->toHaveStatus(200);
    expect($r->body)->toContain('Write tests');
});
