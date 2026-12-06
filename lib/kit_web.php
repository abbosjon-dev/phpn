<?php
// phpn kit (server): db(), abort(), view(), broadcast(), session(), auth(), csrf_token(), csrf_field(), route()

/** default database: new Server(db: '...') or PHPN_DB / DATABASE_URL / DB_CONNECTION + DB_HOST ..., otherwise app.db (SQLite) */
function db(): \Phpn\Web\Db
{
    return \Phpn\Web\Db::$default ?? \Phpn\Web\Db::connect(getenv('PHPN_DB') ?: (\Phpn\Web\Db::envDsn() ?? 'app.db'));
}

/** stop the request with an error: abort(404), abort(403, 'Access denied') */
function abort(int $code, string $message = ''): void
{
    $default = match ($code) {
        400 => 'Bad request', 401 => 'Unauthorized', 403 => 'Forbidden', 404 => 'Not found', 405 => 'Method not allowed',
        409 => 'Conflict', 419 => 'CSRF token mismatch', 422 => 'Validation failed', 429 => 'Too many requests', 500 => 'Internal server error', default => 'Error',
    };
    throw new \Phpn\Http\HttpError($message !== '' ? $message : $default, $code);
}

/** message to WebSocket clients: broadcast('/live', ['type' => 'updated']) — returns the number sent */
function broadcast(string $path, mixed $data): int
{
    $s = \Phpn\Web\Site::$server;
    return $s === null ? 0 : $s->broadcast($path, is_string($data) ? $data : json_encode($data, JSON_UNESCAPED_UNICODE));
}

/** HTML response: return view('web/Home', ['tasks' => $t]) — views/web/Home.tpl */
function view(string $name, array $data = []): \Phpn\Http\Response
{
    return \Phpn\Http\Response::html(\Phpn\Web\Site::view($name, $data));
}

/** fake data for factories and seeders: fake()->name(), fake()->email(), fake()->seed(42) — see lib/Factory.php */
function fake(?string $locale = null): \Phpn\Faker
{
    return \Phpn\Faker::instance();
}

/** the session of the current request (lib/Auth.php): session()->put('k', $v); session('k') — a value; session('k', 'default') */
function session(?string $key = null, mixed $default = null): mixed
{
    $s = \Phpn\Session::current();
    return $key === null ? $s : $s->get($key, $default);
}

/** the authenticated user of the current request: auth()->user(), auth()->id(), auth()->check(), auth()->attempt($email, $password) */
function auth(): \Phpn\Auth
{
    return \Phpn\Auth::instance();
}

/** the current request's CSRF token (the session's) */
function csrf_token(): string
{
    return \Phpn\Session::current()->token();
}

/** <input type="hidden" name="_token" value="..."> for HTML forms — in templates: {csrf} */
function csrf_field(): string
{
    return '<input type="hidden" name="_token" value="' . csrf_token() . '">';
}

/** URL of a named route: route('tasks.show', ['task' => 5]) -> "/api/tasks/5"; extra parameters -> the query string */
function route(string $name, mixed $params = [], bool $absolute = false): string
{
    return \Phpn\Route::url($name, $params, $absolute);
}

/** a Phpn\Collection of $items: collect([1, 2, 3])->map(fn ($x) => $x * 2)->sum() — see lib/Collection.php */
function collect(mixed $items = []): \Phpn\Collection
{
    return \Phpn\Collection::make($items);
}
