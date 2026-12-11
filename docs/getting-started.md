# Installation and first program

!!! tip "Try it without installing"

    The [playground](playground.md) and the [examples gallery](gallery.md) run phpn-compiled programs in the
    browser, next to their source.

## Requirements

| What | Version | When needed |
|---|---|---|
| PHP | 8.1+ | to run the compiler itself |
| GCC or Clang | — | always |
| libpcre2, libsqlite3, libcurl, cairo/X11 | dev packages | `preg_*`, PDO, HTTPS, Linux UI |
| Android NDK r27, SDK 34, JDK | — | Android ([details](platforms/android.md)) |
| mingw-w64, wine | — | Windows ([details](platforms/windows.md)) |

Debian/Ubuntu:

=== "Debian / Ubuntu"

    ```bash
    sudo apt install php-cli php-mbstring gcc libpcre2-dev libsqlite3-dev libcurl4-openssl-dev libcairo2-dev libx11-dev
    ```

=== "macOS"

    ```bash
    brew install php pcre2 pkg-config    # and the Xcode command line tools (clang): xcode-select --install
    ```

    See [macOS](platforms/macos.md).

=== "Windows"

    Build Windows programs from Linux with mingw-w64: see [Windows](platforms/windows.md).

Then get phpn and check the toolchains — [`phpn doctor`](tools/profiling.md#phpn-doctor) prints the exact command
for anything that is missing:

```bash
git clone https://github.com/abbosjon-dev/phpn && cd phpn
bin/phpn doctor            # add --target web, --target android-arm64 ... for other platforms
```

Or download a release archive instead of cloning: see [Install from a release](install.md).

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

Every compile error points at the line, before anything runs:

```bash
bin/phpn check hello.php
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

## In the browser

The same program, compiled to WebAssembly (needs [emscripten](platforms/web.md#requirements)):

```bash
bin/phpn build hello.php --target web -o dist/hello.html    # dist/hello.html + .js + .wasm
cd counter && ../bin/phpn serve-web                          # a UI app with hot reload: http://localhost:8000
```

## Next

A blog in one native binary, ready to run: `phpn new blog myblog && cd myblog && phpn build && ./myblog`
([tutorial](tutorials/first-blog.md)).

Start from a template instead of an empty project: `phpn new --list` shows them with a description each, and
`phpn new my-chat --template chat` creates one (`blank`, `blog`, `blog-reader`, `api`, `chat`, `crud`). On a terminal,
`phpn new` on its own asks for the directory, the template, the languages, Docker and the target platforms
([`phpn new`](cli.md#phpn-new)). Note: `--template blog` is the blog in one binary (the same as `phpn new blog`); the
blog with a reader app is `--template blog-reader`.

- First steps: [Your first blog](tutorials/first-blog.md) — `phpn new blog myblog`: a blog in one native binary, from
  install to Docker
- Tutorials: [Blog with a reader app](tutorials/blog.md) · [Chat](tutorials/chat.md) · [Admin panel (make:crud)](tutorials/crud.md)
- [Project structure](project.md) — how a full app is organized
- [Templates](ui/templates.md) — `.tpl` syntax
- [Server](server/server.md) — `server.php`, controllers; [Routing](server/routing.md), [Configuration](server/config.md)
- [Commands](cli.md)
