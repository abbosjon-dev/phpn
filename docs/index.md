# phpn

**phpn** is a compiler that turns PHP code into a native binary via C. No interpreter is needed at runtime.
One project builds a desktop app (Linux, Windows, macOS), an Android app, an iOS app (experimental),
a web app (WebAssembly, installable PWA) and a server.

```
main.php / server.php + app/ + views/*.tpl
   ──► PHP AST ──► C ──► cc / NDK / mingw / emcc / Xcode
   ──► native binary + runtime (GC, arrays, objects)
```

## How a project is written

| Part | Files | Language |
|---|---|---|
| Entry point | `main.php` (app), `server.php` (server) | PHP |
| Server routes | `routes/web.php`, `routes/api.php` | PHP (`Route::get(...)`, groups, names, middleware) |
| Settings | `config/*.php`, `.env` | PHP arrays, `config()` / `env()` |
| Logic | `app/Models`, `app/Stores`, `app/Controllers`, `app/Http/Middleware` | PHP, `App\` namespace (PSR-4) |
| UI | `views/pages/*.tpl`, `views/components/*.tpl` | template: widget tree + PHP inside `{script}` |
| Web pages | `views/web/*.tpl` | HTML template |
| Translations | `lang/*.json` | JSON |

The backend and all logic are PHP. A `.tpl` file only describes the screen structure. Details: [Project structure](project.md).

## Features

| Area | What is included |
|---|---|
| Language | PHP 8: classes, traits, enums, generators, closures, namespaces, exceptions, type checks → [PHP](language/php.md) |
| UI | Declarative widgets, stores, forms, overlays, animation, gestures, i18n → [Widgets](ui/widgets.md) |
| Network | `http()` client, offline cache and queue, WebSocket, HTTPS (curl / mbedTLS / browser fetch) → [HTTP](network/http.md) |
| Server | Routes (`routes/web.php`, `routes/api.php`, named, grouped) → controllers, middleware pipeline, `config()` / `.env`, WebSocket, multi-process, SQLite/PostgreSQL/MySQL → [Server](server/server.md) |
| Data | SQLite, PostgreSQL, MySQL; models (Active Record), relations, eager loading, casts, events, scopes, pagination, migrations → [Database](server/database.md), [Query builder](server/query-builder.md) |
| Platforms | Linux x86_64, Android ARM64 (APK/AAB), Windows x64, macOS, iOS (Xcode project), Web (WebAssembly, PWA) → [Platforms](platforms/linux.md) |
| Tools | `phpn new`, `make:*`, `phpn dev` / `serve-web` (hot reload), `phpn test`, `phpn migrate`, precise errors, PSR-4, VS Code → [Commands](cli.md) |

## In 30 seconds

```bash
git clone https://github.com/abbosjon-dev/phpn && cd phpn
bin/phpn new my-app && cd my-app
../bin/phpn run                 # app (main.php)
../bin/phpn run server.php      # server: http://localhost:8080
../bin/phpn apk main.php        # Android APK
../bin/phpn serve-web           # browser: http://localhost:8000
../bin/phpn test                # tests/*Test.php
```

![Tasks app](screenshots/tasks-app.png)

Next: [Installation and first program](getting-started.md).
