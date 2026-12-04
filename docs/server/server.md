# Server (server.php)

The server is plain PHP: `server.php` maps routes to controllers, and controllers live in `app/Controllers`.

```php
<?php

use App\Controllers\PageController;
use App\Controllers\TaskController;
use App\Http\Auth;
use Phpn\Server;
use Phpn\Web\Cors;
use Phpn\Web\Log;

$server = new Server(port: 8080, db: 'tasks.db', workers: 4);
$server->middleware(Cors::class, Log::class);

$server->group('/api', function (Server $s) {
    $s->get('/tasks', [TaskController::class, 'index']);
    $s->post('/tasks', [TaskController::class, 'store']);
    $s->get('/tasks/{id}', [TaskController::class, 'show']);
    $s->patch('/tasks/{id}', [TaskController::class, 'toggle']);
    $s->delete('/tasks/{id}', [TaskController::class, 'destroy']);
}, middleware: [Auth::class]);

$server->ws('/live');                                         // for broadcast()
$server->every(60, fn () => db()->tasks->where('done', true)->delete());
$server->get('/', [PageController::class, 'home']);           // HTML

$server->run();
```

```bash
phpn run server.php          # the PORT environment variable overrides the port
phpn build server.php        # -> project-server (no UI code, no X11)
```

## `new Server(...)`

| Parameter | Default | Meaning |
|---|---|---|
| `port` | 8080 | the `PORT` environment variable takes precedence |
| `host` | `0.0.0.0` | |
| `db` | — | SQLite file or DSN (`pgsql:…`, `mysql:…`) for `db()` |
| `workers` | 1 | number of processes (`SO_REUSEPORT`; a crashed worker is restarted) |
| `max` | — | stop after this many requests |
| `log` | true | request log |

## Methods

| Method | Meaning |
|---|---|
| `get\|post\|put\|patch\|delete('/path/{id}', $handler)` | route; `$handler` is `[Class::class, 'method']` or a closure |
| `group('/prefix', fn (Server $s) => …, middleware: [...])` | route group |
| `middleware(Cors::class, Auth::class)` | global middleware |
| `ws('/path', $onMessage, $onOpen, $onClose)` | WebSocket; handlers are optional (e.g. only for `broadcast`) |
| `every(60, fn () => …)` | timer (seconds) |
| `run()` | start listening (skipped when `Site::$testing = true` in tests) |

## Controllers

Parameters are bound **by name**: `{id}` from the path, the rest from the query or JSON body, `array $data` receives the whole body,
`Request $r` receives the request itself. Types (`int`, `float`, `bool`) are converted automatically.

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
| `validate` failure | 422 `{"error": "Validation failed", "errors": {"title": "title is required"}}` |
| `abort(403, 'message')` | 403 `{"error": "message"}` |

The controller class and its parameters are checked at compile time: a missing method is a build error.

## Middleware

```php
<?php

namespace App\Http;

use Phpn\Http\Request;

class Auth
{
    public static function handle(Request $r, callable $next): mixed
    {
        if (bearer($r) !== getenv('API_TOKEN')) {
            abort(401);
        }
        return $next($r);
    }
}
```

Built in: `Phpn\Web\Cors`, `Phpn\Web\Log`. `bearer($r)` returns the `Authorization: Bearer` value.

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
