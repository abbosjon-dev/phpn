<?php
// phpn test  — accounts: register / login (API tokens), private task lists, logout, a session login with CSRF, throttling

require __DIR__ . '/../server.php';

use App\Models\User;

/** registers a user and returns the Authorization header with their token */
function account(string $name): array
{
    $r = post('/api/register', ['name' => $name, 'email' => strtolower($name) . '@example.com', 'password' => 'secret-' . $name]);
    return ['Authorization' => 'Bearer ' . json_decode($r->body, true)['token']];
}

test('register returns a token; the password is stored hashed and never returned', function () {
    $r = post('/api/register', ['name' => 'Ann', 'email' => 'Ann@Example.com', 'password' => 'correct horse']);
    expect($r)->toHaveStatus(201)->toHaveJson(['user' => ['name' => 'Ann', 'email' => 'ann@example.com']]);
    $body = json_decode($r->body, true);
    expect($body['token'])->toMatch('/^\d+\|[0-9a-f]{40}$/');
    expect(array_key_exists('password', $body['user']))->toBeFalse();
    expect(password_verify('correct horse', User::find($body['user']['id'])->password))->toBeTrue();
    expect(post('/api/register', ['name' => 'Ann', 'email' => 'ann@example.com', 'password' => 'another one']))
        ->toHaveStatus(422)->toHaveJson(['error' => 'This email is already registered']);
    expect(post('/api/register', ['name' => 'X', 'email' => 'x', 'password' => 'short']))
        ->toHaveStatus(422)->toHaveJson(['errors' => ['email' => 'email must be a valid email address', 'password' => 'password must be at least 8 characters']]);
});

test('login checks the password and returns a new token', function () {
    expect(post('/api/login', ['email' => 'ann@example.com', 'password' => 'wrong']))->toHaveStatus(401)->toHaveJson(['error' => 'Wrong email or password']);
    $r = post('/api/login', ['email' => 'ANN@example.com', 'password' => 'correct horse', 'device' => 'phone']);
    expect($r)->toHaveStatus(200)->toHaveJson(['user' => ['name' => 'Ann']]);
    $auth = ['Authorization' => 'Bearer ' . json_decode($r->body, true)['token']];
    expect(get('/api/me', $auth))->toHaveStatus(200)->toHaveJson(['user' => ['email' => 'ann@example.com']]);
    expect(get('/api/me'))->toHaveStatus(401)->toHaveJson(['error' => 'Unauthenticated']);
    expect(get('/api/me', ['Authorization' => 'Bearer 1|' . str_repeat('0', 40)]))->toHaveStatus(401);
});

test('each user sees and changes only their own tasks; guests keep the shared list', function () {
    $bob = account('Bob');
    $cy = account('Cy');
    $id = json_decode(post('/api/tasks', ['title' => 'Bob private'], $bob)->body, true)['id'];
    post('/api/tasks', ['title' => 'Guest task']);
    expect(get('/api/tasks', $bob))->toHaveStatus(200)->toHaveJson([['title' => 'Bob private']]);
    expect(json_decode(get('/api/tasks', $bob)->body, true))->toHaveCount(1);
    expect(json_decode(get('/api/tasks', $cy)->body, true))->toHaveCount(0);
    expect(array_column(json_decode(get('/api/tasks')->body, true), 'title'))->toContain('Guest task')->not()->toContain('Bob private');
    expect(get("/api/tasks/$id", $cy))->toHaveStatus(404);
    expect(patch("/api/tasks/$id", null, $cy))->toHaveStatus(404);
    expect(delete("/api/tasks/$id", $cy))->toHaveStatus(404);
    expect(get("/api/tasks/$id"))->toHaveStatus(404);
    expect(patch("/api/tasks/$id", null, $bob))->toHaveStatus(200)->toHaveJson(['done' => true, 'user_id' => json_decode(get('/api/me', $bob)->body, true)['user']['id']]);
});

test('logout deletes the token that made the request', function () {
    $dan = account('Dan');
    expect(get('/api/me', $dan))->toHaveStatus(200);
    expect(post('/api/logout', null, $dan))->toHaveStatus(204);
    expect(get('/api/me', $dan))->toHaveStatus(401);
    expect(post('/api/logout'))->toHaveStatus(401);
});

test('actingAs() makes requests as a user', function () {
    actingAs(User::where('email', 'ann@example.com')->first());
    expect(get('/api/me'))->toHaveStatus(200)->toHaveJson(['user' => ['name' => 'Ann']]);
    actingAs(null);
    expect(get('/api/me'))->toHaveStatus(401);
});

test('the web page signs in with a session cookie; forms need the CSRF token', function () {
    clearCookies();
    $page = get('/login');
    expect($page)->toHaveStatus(200);
    expect(preg_match('/name="_token" value="([0-9a-f]+)"/', $page->body, $m))->toBe(1);
    expect(post('/login', ['email' => 'ann@example.com', 'password' => 'correct horse']))->toHaveStatus(419);
    $r = post('/login', ['email' => 'ann@example.com', 'password' => 'wrong', '_token' => $m[1]]);
    expect($r->headers['Location'])->toBe('/login');
    expect(get('/login')->body)->toContain('Wrong email or password');
    $r = post('/login', ['email' => 'ann@example.com', 'password' => 'correct horse', '_token' => $m[1]]);
    expect($r)->toHaveStatus(302);
    expect($r->headers['Set-Cookie'])->toContain('HttpOnly');
    expect(get('/')->body)->toContain('Ann');
    expect(get('/api/me'))->toHaveStatus(200)->toHaveJson(['user' => ['name' => 'Ann']]);
    expect(get('/login'))->toHaveStatus(403); // 'guest' only
    clearCookies();
    expect(get('/api/me'))->toHaveStatus(401);
});

test('login attempts are rate limited (10 per minute)', function () {
    \Phpn\RateLimiter::flush();
    for ($i = 0; $i < 10; $i++) {
        post('/api/login', ['email' => 'ann@example.com', 'password' => 'guess' . $i]);
    }
    $r = post('/api/login', ['email' => 'ann@example.com', 'password' => 'correct horse']);
    expect($r)->toHaveStatus(429)->toHaveJson(['error' => 'Too many requests']);
    expect((int)$r->headers['Retry-After'])->toBeGreaterThan(0);
    \Phpn\RateLimiter::flush();
});
