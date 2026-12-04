# Project structure

`phpn new <name>` creates the layout below. Full example: [`examples/tasks`](https://github.com/abbosjon-dev/phpn/tree/main/examples/tasks).

```
tasks/
├── phpn.json                 name, autoload: {"psr-4": {"App\\": "app/"}}
├── main.php                  app: App, stores, routes
├── server.php                server: routes -> controllers
├── app/
│   ├── Models/Task.php
│   ├── Stores/TaskStore.php
│   └── Controllers/TaskController.php
├── views/
│   ├── pages/Home.tpl        pages (bound to routes)
│   ├── components/TaskCard.tpl
│   └── web/Home.tpl          HTML (server)
├── database/migrations/      schema changes, run automatically once
├── lang/en.json, uz.json     translations
└── tests/ApiTest.php         phpn test
```

| Directory / file | What | Details |
|---|---|---|
| `main.php` | App entry point — plain PHP | [below](#mainphp) |
| `server.php` | Server entry point — plain PHP | [Server](server/server.md) |
| `app/` | Classes, `App\` namespace, found automatically via PSR-4 | [State](ui/state.md) |
| `views/pages`, `views/components` | UI templates | [Templates](ui/templates.md) |
| `views/web` | HTML templates | [Server](server/server.md#html-templates) |
| `lang/*.json` | Translations | [i18n](ui/i18n.md) |
| `database/migrations/` | Schema changes (`Phpn\Migration`) | [Database](server/database.md#migrations) |
| `tests/` | `*Test.php`, run with `phpn test` | [Testing](tools/testing.md#project-tests-phpn-test) |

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

## Name resolution

| Written as | Resolves to |
|---|---|
| `new TaskStore()` (`use App\Stores\TaskStore`) | `app/Stores/TaskStore.php` (PSR-4) |
| `{use TaskStore as $store}` in a template | the class with that name under `app/` |
| `Task::PRIORITIES` in a template | `app/Models/Task.php` — no `use` needed |
| `{TaskCard task=$t}` | `views/components/TaskCard.tpl` |
| `'pages/Home'` or `'Home'` in a route | `views/pages/Home.tpl` |
| `view('web/Home', [...])` in a controller | `views/web/Home.tpl` |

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
phpn make:migration create_products_table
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
