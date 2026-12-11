# phpn

A compiler that turns PHP code into a **native binary** via C. No interpreter is needed.
One codebase builds a Linux, Windows or macOS desktop app, an Android app (APK/AAB), a web app (WebAssembly) and a server.

**[Documentation →](https://abbosjon-dev.github.io/phpn/)** (also in [`docs/`](docs/index.md)) · **[Playground](https://abbosjon-dev.github.io/phpn/playground/)** · **[Examples gallery](https://abbosjon-dev.github.io/phpn/gallery/)**

![Tasks app](docs/screenshots/tasks-app.png)

## Quick start

```bash
git clone https://github.com/abbosjon-dev/phpn && cd phpn
bin/phpn run examples/hello.php            # console program
bin/phpn run examples/tasks                # UI app (main.php)
bin/phpn run examples/gallery              # widget gallery: every UI widget on four tabs
bin/phpn run examples/tasks/server.php     # server (http://localhost:8080)
bin/phpn apk examples/tasks/main.php       # Android APK
bin/phpn build examples/tasks --target web -o dist/index.html   # browser (WebAssembly)
bin/phpn new my-app                        # new project
bin/phpn new blog my-blog                  # a blog in one binary; other templates: phpn new --list
bin/phpn new                               # on a terminal: asks for the directory, template, languages, ...
```

Requirements: PHP 8.1+, GCC or Clang. Details: [Installation](docs/getting-started.md).
Releases ship the toolchain as `phpn-<version>.tar.gz`: [Install from a release](docs/install.md) · [Changelog](CHANGELOG.md).

## Project

Backend and logic are plain PHP. Screens are `.tpl` templates in `views/`.

```
my-app/
├── phpn.json          autoload: {"psr-4": {"App\\": "app/"}}
├── .env.example       copy to .env: per-machine values and secrets (env())
├── .env               not committed: APP_KEY (phpn new / phpn key:generate) and local values
├── main.php           app: App, stores, page routes
├── server.php         server: database, global middleware
├── routes/            web.php (HTML), api.php (JSON, under /api)
├── config/            app.php ... -> config('app.name')
├── app/               Models/, Stores/, Controllers/, Http/Middleware/ (PHP classes)
├── views/             pages/, components/ (UI), web/ (HTML)
├── database/          migrations/ (run automatically once)
├── lang/              en.json, uz.json
└── tests/             *Test.php (phpn test)
```

```php
<?php
// main.php

use App\Stores\TaskStore;
use Phpn\App;

$app = new App(title: 'Tasks', theme: Theme(primary: '#7C3AED'));
$app->provide(new TaskStore());
$app->route('/', 'pages/Home');
$app->route('/task/{id}', 'pages/Detail');
$app->run();
```

```php
<?php
// app/Models/Task.php — the table comes from database/migrations/*_create_tasks_table.php

namespace App\Models;

use Phpn\Model;

class Task extends Model
{
    public string $title = '';
    public bool $done = false;
}
```

```php
<?php
// app/Stores/TaskStore.php

namespace App\Stores;

use App\Models\Task;
use Phpn\Store;

class TaskStore extends Store
{
    /** @var list<Task> */
    public array $tasks = [];

    public function __construct()
    {
        $this->load();
    }

    public function load(): void
    {
        $this->tasks = Task::latest()->get();
    }

    public function add(string $title): void
    {
        Task::create(title: $title);
        $this->load();
    }

    public function remove(int $id): void
    {
        Task::find($id)?->delete();
        $this->load();
    }
}
```

```smarty
{* views/pages/Home.tpl *}
{use TaskStore as $store}
{state $title = ''}

{scaffold}
    {appbar title=t('app.title')}
    {body}
        {input bind=$title hint=t('new.hint') enter=add}
        {list $store->tasks as $t refresh={$store->load()}}
            {card swipe={$store->remove($t->id)}}{text}{$t->title}{/text}{/card}
        {/list}
    {/body}
{/scaffold}

{script}
function add(): void
{
    $store->add($title);
    $title = '';
}
{/script}
```

```php
<?php
// server.php

use Phpn\Server;

$server = new Server(port: 8080, db: (string)config('app.database', 'tasks.db'));
$server->middlewareGroup('api', ['throttle:60,1']);
$server->run();
```

```php
<?php
// routes/api.php — under /api; controller method parameters are bound by name ({id}, query, JSON)

use App\Controllers\TaskController;
use Phpn\Route;

Route::get('/tasks', [TaskController::class, 'index'])->name('tasks.index');
Route::post('/tasks', [TaskController::class, 'store'])->middleware('auth');
```

```php
<?php
// tests/ApiTest.php — phpn test

require __DIR__ . '/../server.php';

test('creates a task', function () {
    expect(post('/api/tasks', ['title' => 'Write tests']))->toHaveStatus(201)->toHaveJson(['done' => false]);
});
```

Generators: `phpn make:page`, `make:component`, `make:view`, `make:store`, `make:controller`, `make:model`,
`make:request`, `make:middleware`, `make:migration`, `make:crud`; `phpn route:list`. Migrations: `phpn migrate`, `migrate:status`, `migrate:rollback`. Tests: `phpn test`. Hot reload: `phpn dev`.
Full project: [`examples/tasks`](examples/tasks); layout: [Project](docs/project.md).

Examples: [`examples/tasks`](examples/tasks) (app + REST server + tests), [`examples/gallery`](examples/gallery)
(every widget, light and dark → [Widget gallery](docs/ui/widgets.md#widget-gallery)), [`examples/blog`](examples/blog)
(a plain PHP blog — HTML site, admin, JSON API, SQLite/PostgreSQL, Docker and Fly.io — in one binary →
[Example app: blog](docs/examples/blog.md)), single files in [`examples/`](examples).

![Widget gallery](docs/screenshots/gallery.png)

![Code and result](docs/screenshots/tasks-code.png)

## Targets

| Target | Command | Output | Tests |
|---|---|---|---|
| Linux x86_64 | `phpn build main.php` | ELF | 49/49 (+ GC stress) |
| Android ARM64 | `phpn apk`, `phpn aab` | APK, AAB, static binary | 45/45 (qemu) |
| Android x86_64 | `--target android-x86_64` | APK (emulators, Chromebooks), static binary | 45/45; CI: Tasks app + hot reload in the emulator |
| Windows x64 | `--target windows-x64` | static `.exe` | 45/45 (wine) |
| macOS | `phpn build main.php` | Mach-O | 46/46 (CI) |
| iOS (experimental) | `phpn ios` | Xcode project (XcodeGen), built on a Mac | CI: simulator build + launch |
| Web | `--target web` | `.html` + `.js` + `.wasm` (canvas, IndexedDB, installable PWA) | 44/44 (node) |

On Android/Windows, 4 tests are native-only (PostgreSQL/MySQL, servers with `fork`); on the web, 5 (also sockets). macOS CI skips PostgreSQL/MySQL.

## Performance

Median wall time vs `php` 8.6 CLI on the same machine ([`bench/`](bench/run.php), 7 runs; >1× is faster than PHP).
Details, memory use and caveats: [Performance](docs/internals/performance.md).

| Program | PHP + JIT | phpn (native, -O2) | phpn (wasm, node) |
|---|---:|---:|---:|
| fib (calls) | 2.6× | **4.6×** | 1.4× |
| mandelbrot (float loops) | 1.4× | **4.9×** | 2.4× |
| binary_trees (objects) | 1.4× | **3.1×** | 1.4× |
| orm (objects, large heap) | 1.0× | **2.0×** | 1.0× |
| arrays | 1.1× | **1.7×** | 0.76× |
| json | 1.0× | **1.7×** | 0.97× |
| strings | 1.2× | **1.4×** | 0.81× |
| regex | 1.1× | **1.1×** | 0.28× |
| sqlite (PDO) | 0.92× | **0.83×** | 0.39× |

## Documentation

| Section | Pages |
|---|---|
| Getting started | [Installation](docs/getting-started.md) · [Commands](docs/cli.md) · [Project structure](docs/project.md) |
| Tutorials | [Blog](docs/tutorials/blog.md) · [Chat](docs/tutorials/chat.md) · [Admin panel (make:crud)](docs/tutorials/crud.md) |
| Language | [PHP support](docs/language/php.md) · [Standard library](docs/language/stdlib.md) · [Limitations](docs/language/limitations.md) |
| UI | [Templates](docs/ui/templates.md) · [Widgets](docs/ui/widgets.md) · [State](docs/ui/state.md) · [Forms](docs/ui/forms.md) · [Navigation](docs/ui/navigation.md) · [Gestures](docs/ui/gestures.md) · [i18n](docs/ui/i18n.md) · [Phpn\Ui](docs/ui/phpn-ui.md) |
| Network | [HTTP client](docs/network/http.md) · [Offline queue](docs/network/queue.md) · [WebSocket](docs/network/websocket.md) · [HTTPS](docs/network/tls.md) |
| Server | [server.php](docs/server/server.md) · [Routing and middleware](docs/server/routing.md) · [Configuration](docs/server/config.md) · [HTTP server](docs/server/http-server.md) · [Database](docs/server/database.md) |
| Platforms | [Linux](docs/platforms/linux.md) · [Android](docs/platforms/android.md) · [Windows](docs/platforms/windows.md) · [macOS](docs/platforms/macos.md) · [iOS (experimental)](docs/platforms/ios.md) · [Web](docs/platforms/web.md) |
| Deploy | [Servers (Docker, systemd, SSH)](docs/deploy/server.md) · [App stores and desktop packages](docs/deploy/stores.md) · [Automatic updates](docs/deploy/updates.md) |
| Tools | [Hot reload](docs/tools/hot-reload.md) · [Testing](docs/tools/testing.md) · [Errors](docs/tools/errors.md) · [Packages](docs/tools/packages.md) · [VS Code and CI](docs/tools/editor.md) |
| Internals | [Architecture](docs/internals/architecture.md) · [Runtime](docs/internals/runtime.md) · [Modules](docs/internals/modules.md) · [Performance](docs/internals/performance.md) |

To view as a site: `pip install mkdocs-material && mkdocs serve`.

## License

[Apache 2.0](LICENSE). Third-party: `stb_truetype.h`, `stb_image.h`, `stb_image_write.h` (Sean Barrett, public domain / MIT).
