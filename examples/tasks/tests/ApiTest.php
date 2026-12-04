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

test('form request returns 422 with an error per field', function () {
    expect(post('/api/tasks', ['title' => str_repeat('x', 201), 'priority' => 'urgent', 'due' => 'tomorrow']))
        ->toHaveStatus(422)
        ->toHaveJson(['error' => 'Validation failed', 'errors' => [
            'title' => 'title must be at most 200 characters',
            'priority' => 'priority must be low, normal or high',
            'due' => 'due must be a valid date (YYYY-MM-DD)',
        ]]);
});

test('update ignores columns outside FILLABLE and checks model RULES', function () {
    $task = json_decode(post('/api/tasks', ['title' => 'Draft'])->body, true);
    $r = put("/api/tasks/{$task['id']}", ['title' => 'Final', 'id' => 999, 'created' => 1]);
    expect($r)->toHaveStatus(200)->toHaveJson(['id' => $task['id'], 'title' => 'Final', 'created' => $task['created']]);
    expect(get('/api/tasks/999'))->toHaveStatus(404);
    expect(put("/api/tasks/{$task['id']}", ['title' => '']))
        ->toHaveStatus(422)
        ->toHaveJson(['errors' => ['title' => 'title is required']]);
});

test('route model binding answers 404 for a missing task', function () {
    expect(get('/api/tasks/12345'))->toHaveStatus(404)->toHaveJson(['error' => 'Not found']);
    expect(patch('/api/tasks/12345'))->toHaveStatus(404);
    expect(delete('/api/tasks/12345'))->toHaveStatus(404);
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
