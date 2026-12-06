# Server (server.php)

The server is PHP: `server.php` creates the server and sets what applies to every request, the routes live in
`routes/web.php` and `routes/api.php` ([Routing](routing.md)), and controllers live in `app/Controllers`.

```php
<?php
// server.php

use Phpn\Server;
use Phpn\Web\Cors;
use Phpn\Web\Log;

$server = new Server(port: 8080, db: (string)config('app.database', 'tasks.db'), workers: 4);
$server->middleware(Cors::class, Log::class);         // global middleware
$server->middlewareGroup('web', ['csrf']);            // every route of routes/web.php
$server->middlewareGroup('api', ['auth']);            // every route of routes/api.php

$server->ws('/live');                                 // for broadcast()
$server->every(60, fn () => db()->tasks->where('done', true)->delete());

$server->run();
```

```php
<?php
// routes/api.php — under /api

use App\Controllers\TaskController;
use Phpn\Route;

Route::get('/tasks', [TaskController::class, 'index'])->name('tasks.index');
Route::post('/tasks', [TaskController::class, 'store'])->name('tasks.store');
Route::get('/tasks/{id}', [TaskController::class, 'show'])->name('tasks.show');
Route::patch('/tasks/{id}', [TaskController::class, 'toggle'])->name('tasks.toggle');
Route::delete('/tasks/{id}', [TaskController::class, 'destroy'])->name('tasks.destroy');
```

```php
<?php
// routes/web.php

use App\Controllers\PageController;
use Phpn\Route;

Route::get('/', [PageController::class, 'home'])->name('home');   // HTML
```

Routes can also be declared in `server.php` itself — `$server->get(...)`, `$server->group('/api', fn (Server $s) => ...)`
— which is handy for a small server. `phpn route:list` shows them all.

```bash
phpn run server.php          # the PORT environment variable overrides the port
phpn build server.php        # -> project-server (no UI code, no X11)
phpn route:list              # every route: method, URI, name, controller, middleware
./project-server --routes    # the same, as JSON, from a built server
```

## `new Server(...)`

| Parameter | Default | Meaning |
|---|---|---|
| `port` | 8080 | the `PORT` environment variable takes precedence |
| `host` | `0.0.0.0` | |
| `db` | — | SQLite file or DSN (`pgsql:…`, `mysql:…`) for `db()`; `PHPN_DB` / `DATABASE_URL` take precedence |
| `workers` | 1 | number of processes (`SO_REUSEPORT`; a crashed worker is restarted) |
| `max` | — | stop after this many requests |
| `log` | true | request log |

## Methods

| Method | Meaning |
|---|---|
| `get\|post\|put\|patch\|delete('/path/{id}', $handler)` | route; `$handler` is `[Class::class, 'method']` or a closure |
| `get('/me', $handler, middleware: ['auth', 'throttle:60,1'], name: 'me')` | route middleware ([built-in names](auth.md#middleware)) and name |
| `->name('tasks.show')` | names the route added last (for `route('tasks.show', [...])`) |
| `group('/prefix', fn (Server $s) => …, middleware: [...], name: 'admin.')` | route group |
| `middleware(Cors::class, 'csrf')` | global middleware (a class, a [built-in name](auth.md#middleware), a group or a closure) |
| `middlewareGroup('web', ['csrf'])` | a named list of middleware; `web` / `api` apply to `routes/web.php` / `routes/api.php` |
| `alias('admin', EnsureAdmin::class)` | a short middleware name (`'admin'`, `'admin:arg'`) |
| `ws('/path', $onMessage, $onOpen, $onClose)` | WebSocket; handlers are optional (e.g. only for `broadcast`). Events to channels, presence, Pusher/Echo clients: [Broadcasting](broadcasting.md) |
| `every(60, fn () => …)` | timer (seconds) |
| `run()` | adds the `routes/` routes, then starts listening (skipped when `Site::$testing = true` in tests) |

## Controllers

Parameters are bound **by name**: `{id}` from the path, the rest from the query or JSON body, `array $data` receives the whole body,
`Request $r` receives the request itself. Types (`int`, `float`, `bool`) are converted automatically.
A [form request](#form-requests) parameter is validated before the call, and a [model](#route-model-binding)
parameter is loaded from the route (`show(Task $task)`).

```php
<?php

namespace App\Controllers;

use Phpn\Http\Request;

class TaskController
{
    // GET /api/tasks?page=2&q=milk
    public function index(int $page = 1, string $q = ''): array
    {
        return db()->tasks->search('title', $q)->latest()->page($page)->all();
    }

    // POST /api/tasks {"title": "..."} -> 201
    public function store(Request $r): array
    {
        return db()->tasks->create(...$r->validate(title: 'required|max:200'));
    }

    public function show(int $id): ?array
    {
        return db()->tasks->find($id);        // null -> 404
    }

    public function destroy(int $id): bool
    {
        db()->tasks->delete($id) || abort(404);
        return true;                          // -> 204
    }
}
```

| Return value | Response |
|---|---|
| array / object | 200 JSON (`POST` → 201) |
| `null` | 404 `{"error": "Not found", "path": …}` |
| `true` | 204 |
| string | 200 HTML/text |
| `view('web/Home', [...])`, `Response` | returned as is |
| `validate` / form request / model `RULES` failure | 422 `{"error": "Validation failed", "errors": {"title": "title is required"}}` |
| form request `authorize()` false | 403 `{"error": "Forbidden"}` |
| bound model not found (`Task $task`) | 404 `{"error": "Not found"}` |
| `abort(403, 'message')` | 403 `{"error": "message"}` |

The controller class and its parameters are checked at compile time: a missing method is a build error.

## Form requests

A form request keeps one endpoint's validation (and authorization) in its own class — `phpn make:request
StoreTaskRequest` creates `app/Http/Requests/StoreTaskRequest.php`:

```php
<?php

namespace App\Http\Requests;

use Phpn\FormRequest;

class StoreTaskRequest extends FormRequest
{
    public function rules(): array
    {
        return ['title' => 'required|string|max:200', 'priority' => 'in:low,normal,high', 'due' => 'nullable|date'];
    }

    // optional: false -> 403 {"error": "Forbidden"}
    public function authorize(): bool
    {
        return bearer($this->request) !== null;
    }

    // optional: 'field.rule' => message for one rule, 'field' => message for any rule of the field
    public function messages(): array
    {
        return ['title.required' => 'Give the task a title'];
    }
}
```

A controller parameter typed with a `Phpn\FormRequest` subclass is built from the request and validated **before**
the method runs; a failure is 422 `{"error": "Validation failed", "errors": {...}}`, like `$r->validate()`:

```php
public function store(StoreTaskRequest $req): Task
{
    return Task::create($req->validated());
}
```

| Member | Meaning |
|---|---|
| `rules(): array` | field → rules (the `validate_rules()` syntax shared with `$r->validate()`, `form()`, `Model::RULES`) |
| `authorize(): bool` | `false` → 403; default `true` |
| `messages(): array` | custom messages; default `[]` |
| `data(): array` | the input that is validated; default `$this->request->all()` (query + form/JSON body) |
| `validated()` | the cleaned fields of `rules()` (`int`, `float`, `bool` cast); absent optional fields are left out |
| `get('field', $default)` | one validated value |
| `input('key', $default)`, `all()` | raw input, including fields without rules |
| `$this->request` | the `Phpn\Http\Request` |

## Route model binding

A controller parameter typed with a `Phpn\Model` subclass is loaded by id from the route parameter of the same name
(or its snake_case form: `{order_item}` for `OrderItem $orderItem`, as `Route::resource()` names it) — or from `{id}` when there is none. A missing row is 404 before the method runs; a nullable type (`?Task $task`)
receives `null` instead.

```php
$s->get('/tasks/{task}', [TaskController::class, 'show']);
$s->put('/tasks/{task}', [TaskController::class, 'update']);
```

```php
public function show(Task $task): Task                    // GET /api/tasks/99 -> 404 {"error": "Not found"}
{
    return $task;
}

public function update(Task $task, Request $r): Task      // Task::FILLABLE limits what the body can change
{
    return $task->update($r->all());
}
```

Bindings are resolved at compile time from the parameter types (`use` imports included), so a binding costs nothing
when the request is handled.

## Middleware

`phpn make:middleware EnsureApiKey` creates `app/Http/Middleware/EnsureApiKey.php`:

```php
<?php

namespace App\Http\Middleware;

use Phpn\Http\Request;

class EnsureApiKey
{
    public static function handle(Request $r, callable $next): mixed
    {
        if (bearer($r) !== env('API_TOKEN')) {
            abort(401);
        }
        return $next($r);
    }
}
```

Use it globally (`$server->middleware(EnsureApiKey::class)`), for a group
(`Route::middleware(EnsureApiKey::class)->group(...)`) or for one route (`->middleware(EnsureApiKey::class)`); the
pipeline, groups, aliases and arguments are described in [Routing](routing.md#middleware).

Built in: `Phpn\Web\Cors`, `Phpn\Web\Log`. `bearer()` returns the `Authorization: Bearer` token of the current request
(`bearer($r)` or `$r->bearerToken()` for a given one), or `null` — in controllers, middleware, form requests and `.tpl` views. A program that declares its own `bearer()` keeps it (the helper is then not linked; `Phpn\Web\bearer()` stays available).
Names for users, sessions, API tokens, CSRF and rate limits (`'auth'`, `'guest'`, `'csrf'`, `'throttle:60,1'` …):
[Authentication and security](auth.md).

## HTML templates

A controller returns `view()`:

```php
public function home(): Response
{
    return view('web/Home', ['tasks' => db()->tasks->latest()->all()]);
}
```

```smarty
{* views/web/Layout.tpl *}
<html><body><main>{block content}{/block}</main></body></html>

{* views/web/Home.tpl *}
{extends "web/Layout"}
{block content}
  {foreach $tasks as $t}
    <li>{$t@iteration}. {$t.title|truncate:60} — {$t.created|ago}</li>
  {foreachelse}
    <li>Empty</li>
  {/foreach}
{/block}
```

Output is escaped automatically; raw HTML: `{$html nofilter}`. Also `{include "web/x" a=1}`, `{literal}…{/literal}`.

![Server](../screenshots/tasks-server.png)

## Testing without a network

```php
<?php
// tests/ApiTest.php — phpn run tests/ApiTest.php
use Phpn\Web\Site;

Site::$testing = true;
require __DIR__ . '/../server.php';

$r = Site::request('POST', '/api/tasks', ['title' => 'Buy bread']);
echo $r->status, ' ', $r->body, "\n";
```

Lower-level API (routes as closures, `Request`/`Response`): [HTTP server](http-server.md).
