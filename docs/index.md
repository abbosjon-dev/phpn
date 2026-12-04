# phpn

**phpn** is a compiler that turns PHP code into a native binary via C. No interpreter is needed at runtime.
One project builds a desktop app (Linux, Windows, macOS), an Android app and a server.

```
main.php / server.php + app/*.php + views/*.tpl ──► PHP AST ──► C ──► cc ──► native binary
                                                                   + runtime (GC, arrays, objects)
```

## How a project is written

| Part | Files | Language |
|---|---|---|
| Entry point | `main.php` (app), `server.php` (server) | plain PHP |
| Logic | `app/Models`, `app/Stores`, `app/Controllers` | plain PHP, `App\` namespace (PSR-4) |
| UI | `views/pages/*.tpl`, `views/components/*.tpl` | template: widget tree + PHP inside `{script}` |
| Web pages | `views/web/*.tpl` | HTML template |
| Translations | `lang/*.json` | JSON |

The backend and all logic are PHP. A `.tpl` file only describes the screen structure. Details: [Project structure](project.md).

## Features

| Area | What is included |
|---|---|
| Language | PHP 8: classes, traits, enums, generators, closures, namespaces, exceptions, type checks → [PHP](language/php.md) |
| UI | Declarative widgets, stores, forms, overlays, animation, gestures, i18n → [Widgets](ui/widgets.md) |
| Network | `http()` client, offline cache and queue, WebSocket, HTTPS (curl / mbedTLS) → [HTTP](network/http.md) |
| Server | Routes → controllers, middleware, WebSocket, multi-process, SQLite/PostgreSQL/MySQL → [Server](server/server.md) |
| Platforms | Linux x86_64, Android ARM64 (APK/AAB), Windows x64, macOS → [Platforms](platforms/linux.md) |
| Tools | `phpn new`, `make:*`, `phpn dev` (hot reload), tests, precise error messages, PSR-4, VS Code → [Commands](cli.md) |

## In 30 seconds

```bash
git clone https://github.com/abbosjon-dev/phpn && cd phpn
bin/phpn new my-app && cd my-app
../bin/phpn run                 # app (main.php)
../bin/phpn run server.php      # server: http://localhost:8080
../bin/phpn apk main.php        # Android APK
```

![Tasks app](screenshots/tasks-app.png)

Next: [Installation and first program](getting-started.md).
