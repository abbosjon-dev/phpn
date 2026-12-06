# Routing and middleware

A server's routes live in two files that are picked up by convention:

| File | Prefix | Middleware group |
|---|---|---|
| `routes/web.php` | — | `web` |
| `routes/api.php` | `/api` | `api` |

Both are included when the server is compiled (there is no runtime autoloader) and their routes are added when
`$server->run()` starts the server — after the routes `server.php` declares itself. Both files are optional (a
server can keep all its routes in `server.php`), and an entry file that `require`s a routes file itself does not get
it twice. Tests that `require 'server.php'` get the same routes.

```php
<?php
// routes/web.php

use App\Controllers\PageController;
use App\Controllers\PostController;
use Phpn\Route;

Route::get('/', [PageController::class, 'home'])->name('home');
Route::get('/posts/{post}', [PostController::class, 'show'])->name('posts.show');
Route::post('/contact', [PageController::class, 'contact'])->middleware('throttle:5,1');
Route::view('/about', 'web/About', ['title' => 'About us']);     // a template without a controller
Route::redirect('/blog', '/', 301);
```

## Declaring routes

| Call | Meaning |
|---|---|
| `Route::get\|post\|put\|patch\|delete($uri, $handler)` | one route; `$handler` is `[Controller::class, 'method']` or a closure |
| `Route::match(['GET', 'POST'], $uri, $handler)`, `Route::any($uri, $handler)` | several methods |
| `->name('posts.show')` | a name for `route()` |
| `->middleware('auth', 'throttle:60,1')` | route middleware (after the group's) |
| `Route::view($uri, 'web/About', [...])` | renders `views/web/About.tpl` |
| `Route::redirect($from, $to, 302)`, `Route::permanentRedirect($from, $to)` | redirects |
| `Route::apiResource('tasks', TaskController::class)` | JSON resource routes (below) |
| `Route::resource('photos', PhotoController::class)` | the same plus the HTML form pages `create` and `edit` |

`{name}` in a URI is a route parameter: it fills the controller parameter with the same name (`int $post`, or a
model — [route model binding](server.md#route-model-binding)). Controllers, their methods and parameter types are
checked when the program is compiled: a missing method is a build error.

### Groups

```php
Route::prefix('/admin')->middleware('auth')->name('admin.')->group(function () {
    Route::get('/users', [AdminController::class, 'users'])->name('users');             // GET /admin/users, admin.users
    Route::prefix('/reports')->name('reports.')->group(function () {
        Route::get('/{year}', [ReportController::class, 'year'])->name('year');         // admin.reports.year
    });
});

Route::middleware(['auth', 'verified'])->group(function () { /* ... */ });
```

`prefix()`, `middleware()` and `name()` can be combined in any order and nest; prefixes and name prefixes are joined,
middleware lists are added up (outer first).

### Resources

```php
Route::apiResource('tasks', TaskController::class);
Route::apiResource('tasks', TaskController::class, only: ['index', 'show']);
```

| Method | URI | Action | Name |
|---|---|---|---|
| GET | `/tasks` | `index` | `tasks.index` |
| GET | `/tasks/create` | `create` (`resource()` only) | `tasks.create` |
| POST | `/tasks` | `store` | `tasks.store` |
| GET | `/tasks/{task}` | `show` | `tasks.show` |
| GET | `/tasks/{task}/edit` | `edit` (`resource()` only) | `tasks.edit` |
| PUT, PATCH | `/tasks/{task}` | `update` | `tasks.update` |
| DELETE | `/tasks/{task}` | `destroy` | `tasks.destroy` |

Only the actions the controller has are added — the compiler reads the class. The parameter is the singular of the
last URI segment (`order-items` → `{order_item}`, which binds `OrderItem $orderItem`).

### Routes in server.php

The same routes can be declared on the server object, which suits a small server:

```php
$server->get('/health/db', [HealthController::class, 'db'], middleware: 'auth', name: 'health.db');
$server->post('/tasks', [TaskController::class, 'store'])->name('tasks.store');
$server->group('/admin', function (Server $s) {
    $s->get('/users', [AdminController::class, 'users'])->name('users');                 // admin.users
}, middleware: ['auth'], name: 'admin.');
```

## URLs: route()

```php
route('home')                                     // "/"
route('posts.show', ['post' => 5])                // "/posts/5"
route('posts.show', 5)                            // the same: values fill the placeholders in order
route('posts.show', [$post])                      // a model fills a placeholder with its id
route('admin.reports.year', [2026, 'format' => 'csv'])   // "/admin/reports/2026?format=csv"
route('posts.show', [5], absolute: true)          // "https://example.com/posts/5" (APP_URL, default http://localhost)
```

Values are URL-encoded; parameters that do not fill a placeholder become the query string. An unknown name or a
missing parameter throws `InvalidArgumentException`. `Route::has('posts.show')` checks a name. In templates:
`<a href="{route('posts.show', ['post' => $p.id])}">`.

## Middleware

A middleware runs around the handler: it can answer by itself (stop the request) or pass it on with `$next($r)` and
change the response on the way back. `phpn make:middleware EnsureAdmin` creates `app/Http/Middleware/EnsureAdmin.php`:

```php
<?php

namespace App\Http\Middleware;

use Phpn\Http\Request;
use Phpn\Http\Response;

class EnsureAdmin
{
    public static function handle(Request $r, callable $next): mixed
    {
        if (!(auth()->user()?->is_admin ?? false)) {
            return Response::json(['error' => 'Forbidden'], 403);
        }
        $response = $next($r);
        return $response->header('Cache-Control', 'no-store');
    }
}
```

| Where | How | Runs |
|---|---|---|
| every request | `$server->middleware(Cors::class, EnsureAdmin::class, 'log')` | first (also for 404 / 405) |
| a middleware group | `$server->middlewareGroup('web', ['csrf'])` — `web` / `api` cover `routes/web.php` / `routes/api.php` | then |
| a route group | `Route::middleware(EnsureAdmin::class)->group(...)`, `group(..., middleware: [...])` | then |
| one route | `->middleware(EnsureAdmin::class)`, `get(..., middleware: [...])` | last, right before the handler |

A middleware is one of:

- a class with a static `handle(Request $r, callable $next)` method, written as `X::class` — classes in
  `app/Http/Middleware/` can also be named by their full class name in a string;
- a [built-in name](auth.md#middleware): `auth`, `guest`, `csrf`, `throttle:60,1`, `cors`, `log`, `signed`,
  `verified`, `2fa`, `ability:x`;
- a middleware group name (`web`, `api`, or your own from `middlewareGroup()`; groups can contain groups);
- an alias: `$server->alias('admin', EnsureAdmin::class)` (or a closure), then `'admin'`;
- a closure `fn (Request $r, callable $next): mixed`.

Arguments follow a colon and are passed after `$next`:

```php
$server->alias('role', EnsureRole::class);
Route::get('/billing', [BillingController::class, 'show'])->middleware('role:owner,admin');
// or without an alias: ->middleware(EnsureRole::class . ':owner,admin')

class EnsureRole
{
    public static function handle(Request $r, callable $next, string ...$roles): mixed
    {
        return in_array(auth()->user()?->role, $roles, true) ? $next($r) : abort(403);
    }
}
```

The middleware classes are found at compile time, so the pipeline is plain function calls when a request runs.

## phpn route:list

```bash
phpn route:list                       # server.php of the project in the current directory
phpn route:list --method=POST --path=api --name=tasks
phpn route:list examples/tasks/server.php --json
```

```
METHOD     URI                NAME           ACTION                                  MIDDLEWARE
GET        /up                               Closure
GET        /                  home           App\Controllers\PageController@home     csrf
GET        /api/tasks         tasks.index    App\Controllers\TaskController@index    throttle:60,1
PUT|PATCH  /api/tasks/{task}  tasks.update   App\Controllers\TaskController@update   throttle:60,1
WS         /live                             WebSocket
```

The command compiles the server (cached until a project file changes) and runs it with `--routes`, which prints the
route table as JSON without opening the database or listening; any built server answers `./server --routes` too.
