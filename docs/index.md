---
title: phpn — PHP compiled to native code
hide:
  - toc
---

<div class="phpn-hero" markdown>

<h1>PHP, compiled to <span class="phpn-hero__accent">native</span> code</h1>

<p class="phpn-hero__lead">
<strong>phpn</strong> is an ahead-of-time compiler that turns PHP into C and then into a native binary — no interpreter
at run time. One project builds a desktop app (Linux, Windows, macOS), an Android app, an iOS app (experimental), a
web app (WebAssembly, installable PWA) and a server.
</p>

<div class="phpn-hero__buttons" markdown>
[Get started](getting-started.md){ .md-button .md-button--primary }
[Try the playground](playground.md){ .md-button }
[Examples gallery](gallery.md){ .md-button }
[GitHub](https://github.com/abbosjon-dev/phpn){ .md-button }
</div>

<div class="phpn-pipeline">
<span>main.php · server.php · app/ · views/*.tpl</span><i>→</i><span>PHP AST</span><i>→</i><span>C</span><i>→</i>
<span>cc · NDK · mingw · emcc · Xcode</span><i>→</i><span>native binary + runtime (GC, arrays, objects)</span>
</div>

</div>

## What you get

<div class="grid cards" markdown>

-   :material-language-php:{ .lg .middle } **PHP 8, ahead of time**

    ---

    Classes, traits, enums, generators, closures, namespaces, exceptions and type checks — compiled to C, with
    precise compile errors before anything runs.

    [:octicons-arrow-right-24: PHP support](language/php.md)

-   :material-speedometer:{ .lg .middle } **Fast native binaries**

    ---

    2× faster than PHP 8.6 overall and 4.5–5× on function calls and numeric loops; a single small executable
    with its own garbage collector.

    [:octicons-arrow-right-24: Performance](internals/performance.md)

-   :material-cellphone-link:{ .lg .middle } **One UI for every platform**

    ---

    Declarative widgets in `.tpl` templates, stores, forms, animation, gestures, i18n and accessibility — the same
    code on the desktop, Android, iOS and in the browser.

    [:octicons-arrow-right-24: Widgets](ui/widgets.md)

-   :material-server:{ .lg .middle } **Servers included**

    ---

    Routes, controllers, middleware, `config()` and `.env`, WebSocket, queues, a scheduler, mail and push —
    a multi-process HTTP server written in PHP.

    [:octicons-arrow-right-24: Server](server/server.md)

-   :material-database:{ .lg .middle } **Data and network**

    ---

    SQLite, PostgreSQL and MySQL with models, relations and migrations; an `http()` client with offline cache,
    queue and sync.

    [:octicons-arrow-right-24: Database](server/database.md)

-   :material-web:{ .lg .middle } **WebAssembly and PWA**

    ---

    `--target web` builds the same app for the browser: a canvas UI, SQLite in IndexedDB, offline support and an
    install button.

    [:octicons-arrow-right-24: Web target](platforms/web.md)

-   :material-tools:{ .lg .middle } **Tooling**

    ---

    `phpn new` templates, `make:*` generators, hot reload, tests, a language server, a debugger, a profiler and
    `phpn doctor`.

    [:octicons-arrow-right-24: Commands](cli.md)

-   :material-play-circle:{ .lg .middle } **Try it in the browser**

    ---

    The examples, compiled to WebAssembly, run next to their source. Connect a compile service and edit them.

    [:octicons-arrow-right-24: Playground](playground.md)

</div>

## Speed

<div class="phpn-bench" markdown>
<div markdown>

The [benchmark suite](internals/performance.md) runs sixteen programs with PHP 8.6 (with and without the JIT) and
with phpn binaries. phpn is **4.5–5× faster on function calls and numeric loops**, **about 3× faster on objects and
method calls**, about **1.4–2× faster on arrays, formatting, JSON and an ORM-like workload**, and about as fast as PHP
on code that spends its time in string, regex and SQLite library calls. The WebAssembly build trades speed for running anywhere.

```bash
php bench/run.php --runs 7 --chart
```

[:octicons-arrow-right-24: How it is measured](internals/performance.md)

</div>

![Speed relative to PHP 8.6: phpn -O2 and -O3 are up to 5x faster](screenshots/bench.png)

</div>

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

<div class="phpn-shots" markdown>
<figure markdown>
![The Tasks app on the desktop](screenshots/tasks-app.png)
<figcaption>Tasks on the Linux desktop</figcaption>
</figure>
<figure markdown>
![The Tasks app in the browser](screenshots/tasks-web.png)
<figcaption>The same app as WebAssembly</figcaption>
</figure>
<figure markdown>
![The widget gallery](screenshots/gallery.png)
<figcaption>The widget gallery</figcaption>
</figure>
</div>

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

Next: [Installation and first program](getting-started.md), then [your first blog](tutorials/first-blog.md) —
`phpn new blog myblog`, a server in one binary, step by step.
