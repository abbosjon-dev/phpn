# Project structure

`phpn new <name>` creates the layout below. Full example: [`examples/tasks`](https://github.com/abbosjon-dev/phpn/tree/main/examples/tasks).

```
tasks/
├── phpn.json                 name, autoload: {"psr-4": {"App\\": "app/"}}
├── .env.example              copy to .env: APP_NAME, APP_URL, secrets (read by env())
├── .env                      not committed: APP_KEY (written by phpn new / phpn key:generate) and local values
├── main.php                  app: App, stores, page routes
├── server.php                server: database, global middleware, middleware groups
├── routes/
│   ├── web.php               HTML routes ('web' middleware group)
│   ├── api.php               JSON routes, under /api ('api' middleware group)
│   └── console.php           scheduled tasks and queue setup for phpn schedule:* / queue:* (optional)
├── config/
│   ├── app.php               return ['name' => env('APP_NAME', 'Tasks'), ...]  ->  config('app.name')
│   └── services.php          any other file: config('services.fcm.credentials')
├── app/
│   ├── Models/Task.php
│   ├── Stores/TaskStore.php
│   ├── Controllers/TaskController.php
│   ├── Http/Middleware/      phpn make:middleware
│   ├── Http/Requests/        phpn make:request
│   └── Jobs/                 queued jobs
├── views/
│   ├── pages/Home.tpl        pages (bound to routes)
│   ├── components/TaskCard.tpl
│   └── web/Home.tpl          HTML (server)
├── database/
│   ├── migrations/           schema changes, run automatically once
│   ├── factories/, seeders/  fake data
├── lang/en.json, uz.json     translations
└── tests/ApiTest.php         phpn test
```

| Directory / file | What | Details |
|---|---|---|
| `main.php` | App entry point — PHP | [below](#mainphp) |
| `server.php` | Server entry point — PHP | [Server](server/server.md) |
| `routes/web.php`, `routes/api.php` | Server routes, picked up by convention | [Routing](server/routing.md) |
| `config/*.php`, `.env` | Settings: `config('app.name')`, `env('APP_KEY')` | [Configuration](server/config.md) |
| `app/` | Classes, `App\` namespace, found automatically via PSR-4 | [State](ui/state.md) |
| `app/Http/Middleware/` | Middleware classes | [Routing](server/routing.md#middleware) |
| `views/pages`, `views/components` | UI templates | [Templates](ui/templates.md) |
| `views/web` | HTML templates | [Server](server/server.md#html-templates) |
| `lang/*.json` | Translations | [i18n](ui/i18n.md) |
| `database/migrations/` | Schema changes (`Phpn\Migration`) | [Database](server/database.md#migrations) |
| `tests/` | `*Test.php`, run with `phpn test` | [Testing](tools/testing.md#project-tests-phpn-test) |

Everything is resolved when the program is compiled — there is no autoloader at runtime: `routes/*.php`,
`config/*.php`, controllers, middleware, migrations and templates are compiled into the binary. Only `.env` is read
when the program starts (it holds values that differ per machine, and secrets).

## main.php

```php
<?php

use App\Stores\TaskStore;
use Phpn\App;

$app = new App(title: 'Tasks', width: 420, height: 760, theme: Theme(primary: '#7C3AED', radius: 14));

$app->provide(new TaskStore());             // in templates: {use TaskStore as $store}

$app->route('/', 'pages/Home');             // views/pages/Home.tpl
$app->route('/task/{id}', 'pages/Detail');  // {id} -> the page's {props int $id}
$app->route('/settings', 'Settings');       // a short name works too

$app->run();
```

| `new App(...)` parameter | Default |
|---|---|
| `title` | `'phpn'` |
| `width`, `height` | `420`, `760` (desktop window; full screen on Android) |
| `theme`, `darkTheme` | `Theme(...)`; dark variant is derived automatically |
| `locale` | `'en'` |
| `transition` | `slide` \| `fade` \| `none` |
| `version` | `'1.0'` |

## server.php and routes/

`server.php` creates the server and sets what applies to every request; the routes live in `routes/`:

```php
<?php
// server.php

use Phpn\Server;
use Phpn\Web\Cors;

$server = new Server(port: 8080, db: (string)config('app.database', 'app.db'));
$server->middleware(Cors::class);                  // global middleware
$server->middlewareGroup('web', ['csrf']);         // every route of routes/web.php
$server->middlewareGroup('api', ['throttle:60,1']); // every route of routes/api.php
$server->health();                                  // GET /up
$server->run();
```

```php
<?php
// routes/api.php — every route here is under /api

use App\Controllers\TaskController;
use Phpn\Route;

Route::apiResource('tasks', TaskController::class);           // tasks.index, tasks.store, tasks.show ...
Route::get('/stats', [TaskController::class, 'stats'])->name('tasks.stats')->middleware('auth');
```

Routes can still be written in `server.php` (`$server->get(...)`, `$server->group(...)`); both are listed by
`phpn route:list`. See [Routing](server/routing.md) and [Configuration](server/config.md).

## Name resolution

| Written as | Resolves to |
|---|---|
| `new TaskStore()` (`use App\Stores\TaskStore`) | `app/Stores/TaskStore.php` (PSR-4) |
| `{use TaskStore as $store}` in a template | the class with that name under `app/` |
| `Task::PRIORITIES` in a template | `app/Models/Task.php` — no `use` needed |
| `{TaskCard task=$t}` | `views/components/TaskCard.tpl` |
| `'pages/Home'` or `'Home'` in a route | `views/pages/Home.tpl` |
| `view('web/Home', [...])` in a controller | `views/web/Home.tpl` |
| `[TaskController::class, 'index']` in a route | the method, with its parameters injected (compile time) |
| `config('app.name')` | `config/app.php`, key `name` |

No `require` is needed. Only what is used ends up in the binary: a server build does not include UI code or X11.

## Generators

```bash
phpn make:page Profile            # views/pages/Profile.tpl
phpn make:component Avatar        # views/components/Avatar.tpl
phpn make:view Pricing            # views/web/Pricing.tpl
phpn make:store Cart              # app/Stores/Cart.php
phpn make:controller Admin/User   # app/Controllers/Admin/User.php  (App\Controllers\Admin)
phpn make:model Product           # app/Models/Product.php  (extends Phpn\Model)
phpn make:request StoreProduct    # app/Http/Requests/StoreProduct.php  (extends Phpn\FormRequest)
phpn make:middleware EnsureAdmin  # app/Http/Middleware/EnsureAdmin.php
phpn make:migration create_products_table
phpn make:crud Product name:string price:decimal   # everything for a resource; routes in routes/api.php
phpn route:list                   # every route: method, URI, name, controller, middleware
```

## Building

```bash
phpn run                 # main.php
phpn dev                 # hot reload
phpn run server.php      # server
phpn apk main.php        # Android
phpn build --target windows-x64 main.php
phpn build --target web main.php -o dist/index.html   # browser
phpn test                # tests/*Test.php
```

![Code and result](screenshots/tasks-code.png)
