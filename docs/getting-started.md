# Installation and first program

## Requirements

| What | Version | When needed |
|---|---|---|
| PHP | 8.1+ | to run the compiler itself |
| GCC or Clang | — | always |
| libpcre2, libsqlite3, libcurl, cairo/X11 | dev packages | `preg_*`, PDO, HTTPS, Linux UI |
| Android NDK r27, SDK 34, JDK | — | Android ([details](platforms/android.md)) |
| mingw-w64, wine | — | Windows ([details](platforms/windows.md)) |

Debian/Ubuntu:

```bash
apt install php-cli gcc libpcre2-dev libsqlite3-dev libcurl4-openssl-dev libcairo2-dev libx11-dev
```

## Console program

```php
<?php
$name = $argv[1] ?? 'world';
echo "Hello, $name!\n";
```

```bash
bin/phpn run hello.php Alice        # compile + run
bin/phpn build hello.php -o hello   # binary
./hello Alice
```

## UI app

```bash
bin/phpn new counter && cd counter
```

`main.php`:

```php
<?php

use Phpn\App;

$app = new App(title: 'Counter');
$app->route('/', 'pages/Home');
$app->run();
```

`views/pages/Home.tpl`:

```smarty
{state $n = 0}
{scaffold}
    {appbar title="Counter"}
    {body}
        {center}{title}{$n}{/title}{/center}
        {button primary full click=increment}+1{/button}
    {/body}
{/scaffold}

{script}
function increment(): void
{
    $n++;
}
{/script}
```

```bash
../bin/phpn run          # desktop window (main.php)
../bin/phpn dev          # with hot reload
../bin/phpn apk main.php # Android APK
```

## Next

Start from a template instead of an empty project: `phpn new --list` shows them, `phpn new my-blog --template blog` creates one (`blank`, `blog`, `chat`, `crud`, `api`).

- Tutorials: [Blog](tutorials/blog.md) · [Chat](tutorials/chat.md) · [Admin panel (make:crud)](tutorials/crud.md)
- [Project structure](project.md) — how a full app is organized
- [Templates](ui/templates.md) — `.tpl` syntax
- [Server](server/server.md) — `server.php`, controllers; [Routing](server/routing.md), [Configuration](server/config.md)
- [Commands](cli.md)
