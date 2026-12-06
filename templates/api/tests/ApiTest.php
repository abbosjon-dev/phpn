<?php
// phpn test — server.php in-process (no network, a fresh database for this file)

use App\Models\Project;
use App\Models\Task;

require __DIR__ . '/../server.php';

const AUTH = ['Authorization' => 'Bearer dev-token'];

test('GET /api describes the API', function () {
    expect(get('/api'))->toHaveStatus(200)->toHaveJson(['version' => '1.0']);
});

test('writing needs the token', function () {
    expect(post('/api/projects', ['name' => 'Launch']))->toHaveStatus(401)->toHaveJson(['error' => 'Missing or wrong API token']);
    expect(post('/api/projects', ['name' => 'Launch'], ['Authorization' => 'Bearer nope']))->toHaveStatus(401);
    expect(Project::count())->toBe(0);
});

test('creates a project: 201, Location, the resource shape', function () {
    $r = post('/api/projects', ['name' => 'Launch', 'description' => 'v1.0'], AUTH);
    expect($r)->toHaveStatus(201)->toHaveJson(['data' => [
        'id' => 1, 'name' => 'Launch', 'description' => 'v1.0', 'archived' => false,
        'tasks' => ['total' => 0, 'open' => 0], 'url' => '/api/projects/1',
    ]]);
    expect($r->headers['Location'])->toBe('/api/projects/1');
    expect(json_decode($r->body, true)['data']['createdAt'])->toMatch('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ$/');
});

test('validation: 422 with a message per field', function () {
    expect(post('/api/projects', ['description' => 5], AUTH))->toHaveStatus(422)
        ->toHaveJson(['errors' => ['name' => 'Give the project a name', 'description' => 'description must be a string']]);
    expect(patch('/api/projects/1', ['name' => 'x'], AUTH))->toHaveStatus(422)
        ->toHaveJson(['errors' => ['name' => 'name must be at least 2 characters']]);
});

test('PATCH changes only the fields sent', function () {
    expect(patch('/api/projects/1', ['archived' => true], AUTH))->toHaveStatus(200)
        ->toHaveJson(['data' => ['name' => 'Launch', 'archived' => true]]);
    expect(patch('/api/projects/99', ['name' => 'Nope'], AUTH))->toHaveStatus(404);
});

test('lists projects: search, filter, pagination meta and links', function () {
    fake()->seed(4);
    Project::factory()->count(24)->create(['archived' => false]);
    $r = json_decode(get('/api/projects?per=10&page=2')->body, true);
    expect($r['meta'])->toBe(['page' => 2, 'perPage' => 10, 'total' => 25, 'lastPage' => 3, 'from' => 11, 'to' => 20]);
    expect($r['links'])->toBe([
        'first' => '/api/projects?per=10&page=1', 'last' => '/api/projects?per=10&page=3',
        'prev' => '/api/projects?per=10&page=1', 'next' => '/api/projects?per=10&page=3',
    ]);
    expect($r['data'])->toHaveCount(10);
    // no N+1: the page and its total are two queries, the task counts ride along as subqueries (withCount)
    $n = db()->queryCount;
    get('/api/projects?per=25');
    expect(db()->queryCount - $n)->toBe(2);
    expect(json_decode(get('/api/projects?q=launch')->body, true)['meta']['total'])->toBe(1);
    expect(json_decode(get('/api/projects?archived=1')->body, true)['data'][0]['name'])->toBe('Launch');
});

test('tasks: create, filter, update, delete; deleting a project deletes its tasks', function () {
    expect(post('/api/projects/1/tasks', ['title' => 'Write docs', 'priority' => 'high', 'due' => '2000-01-01'], AUTH))
        ->toHaveStatus(201)->toHaveJson(['data' => ['projectId' => 1, 'title' => 'Write docs', 'done' => false, 'overdue' => true]]);
    expect(post('/api/projects/1/tasks', ['title' => 'Ship', 'priority' => 'urgent', 'due' => 'soon'], AUTH))->toHaveStatus(422)
        ->toHaveJson(['errors' => ['priority' => 'priority must be one of: low, normal, high', 'due' => 'due must be a valid date (YYYY-MM-DD)']]);
    expect(post('/api/projects/99/tasks', ['title' => 'x'], AUTH))->toHaveStatus(404);
    post('/api/projects/1/tasks', ['title' => 'Ship'], AUTH);

    expect(patch('/api/tasks/1', ['done' => true], AUTH))->toHaveJson(['data' => ['done' => true, 'overdue' => false, 'title' => 'Write docs']]);
    expect(json_decode(get('/api/projects/1/tasks?done=0')->body, true)['data'])->toHaveCount(1);
    expect(get('/api/projects/1'))->toHaveJson(['data' => ['tasks' => ['total' => 2, 'open' => 1, 'items' => [['title' => 'Write docs'], ['title' => 'Ship']]]]]);

    expect(delete('/api/tasks/2', AUTH))->toHaveStatus(204);
    expect(get('/api/tasks/2'))->toHaveStatus(404);
    expect(delete('/api/projects/1', AUTH))->toHaveStatus(204);
    expect(Task::count())->toBe(0);
});

test('the seeder: projects with tasks', function () {
    Phpn\Seeder::seed();
    expect(Task::count())->toBe(24);
});
