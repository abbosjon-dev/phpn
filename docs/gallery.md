---
title: Examples gallery
---

# Examples gallery

Every program in [`examples/`](https://github.com/abbosjon-dev/phpn/tree/main/examples), compiled by phpn. When this
site is built, CI compiles each one to WebAssembly (`tools/build-gallery.php`, `phpn build --target web`): press
**Run in the browser** to start it next to its source. The same source builds a native binary — the screenshots
show the native builds. To change a program and run it again, open it in the [playground](playground.md).

<span class="phpn-kind">console</span> programs print to the output box (they run in a Web Worker, stopped after
30 seconds), <span class="phpn-kind">ui</span> programs draw into a `<canvas>`, and the two
<span class="phpn-kind">app</span> projects are complete web builds with their own page.

## Console programs

### Hello

<span class="phpn-kind">console</span> Strings, arrays, closures and `printf`; the first program of [Getting started](getting-started.md).

<div class="phpn-demo" data-base="../demos/" data-id="hello" data-playground="../playground/?example=hello"></div>

```php title="examples/hello.php"
--8<-- "examples/hello.php"
```

### Types

<span class="phpn-kind">console</span> Parameter, return and property types, union and nullable types — and what a type error looks like at run time.

<div class="phpn-demo" data-base="../demos/" data-id="types" data-playground="../playground/?example=types"></div>

??? example "Source: examples/types.php"

    ```php
    --8<-- "examples/types.php"
    ```

### Shop

<span class="phpn-kind">console</span> Classes, interfaces, inheritance and exceptions in a small order system.

<div class="phpn-demo" data-base="../demos/" data-id="shop" data-playground="../playground/?example=shop"></div>

??? example "Source: examples/shop.php"

    ```php
    --8<-- "examples/shop.php"
    ```

### Orders

<span class="phpn-kind">console</span> A trait, a backed enum and a generator that processes an order stream lazily.

<div class="phpn-demo" data-base="../demos/" data-id="orders" data-playground="../playground/?example=orders"></div>

??? example "Source: examples/orders.php"

    ```php
    --8<-- "examples/orders.php"
    ```

### Syntax tour

<span class="phpn-kind">console</span> References, named arguments, an anonymous class, first-class callables and `ArrayAccess`.

<div class="phpn-demo" data-base="../demos/" data-id="syntax" data-playground="../playground/?example=syntax"></div>

??? example "Source: examples/syntax.php"

    ```php
    --8<-- "examples/syntax.php"
    ```

### Log analysis

<span class="phpn-kind">console</span> Regular expressions (PCRE2, compiled to WebAssembly too), dates, JSON and UTF-8 on a server log.

<div class="phpn-demo" data-base="../demos/" data-id="log_analysis" data-playground="../playground/?example=log_analysis"></div>

??? example "Source: examples/log_analysis.php"

    ```php
    --8<-- "examples/log_analysis.php"
    ```

### Benchmarks

<span class="phpn-kind">console</span> Function calls, loops, strings and objects, timed. In the browser this is WebAssembly; the native numbers are in
[Performance](internals/performance.md).

<div class="phpn-demo" data-base="../demos/" data-id="bench" data-playground="../playground/?example=bench"></div>

<div class="phpn-demo" data-base="../demos/" data-id="bench_oop" data-playground="../playground/?example=bench_oop"></div>

=== "examples/bench.php"

    ```php
    --8<-- "examples/bench.php"
    ```

=== "examples/bench_oop.php"

    ```php
    --8<-- "examples/bench_oop.php"
    ```

## UI programs

Single-file programs built from the `Phpn\Ui` widgets. Natively they open a window (X11, Win32, Cocoa) or an
Android activity; in the browser they draw into a canvas.

### Calculator

<span class="phpn-kind">ui</span> Custom widgets (`Key`, `Display`) that inherit from `Widget` and draw themselves.

<div class="phpn-demo" data-base="../demos/" data-id="calculator" data-height="660" data-playground="../playground/?example=calculator"></div>

=== "Native screenshot"

    ![The calculator, native Linux build (headless backend), after 12 × 8 =](screenshots/native-calculator.png){ .phpn-native }

=== "Source"

    ```php title="examples/calculator.php"
    --8<-- "examples/calculator.php"
    ```

### Task list

<span class="phpn-kind">ui</span> A small desktop-style app: text input, checkboxes, buttons and a status line.

<div class="phpn-demo" data-base="../demos/" data-id="tasks_gui" data-height="540" data-playground="../playground/?example=tasks_gui"></div>

=== "Native screenshot"

    ![The task list, native Linux build](screenshots/native-tasks-gui.png){ .phpn-native }

=== "Source"

    ```php title="examples/tasks_gui.php"
    --8<-- "examples/tasks_gui.php"
    ```

### Contacts

<span class="phpn-kind">ui</span> A 10,000-row virtual list, an image, animation and a dark theme switch.

<div class="phpn-demo" data-base="../demos/" data-id="contacts" data-height="760" data-playground="../playground/?example=contacts"></div>

=== "Native screenshot"

    ![Contacts, native Linux build](screenshots/native-contacts.png){ .phpn-native }

=== "Source"

    ```php title="examples/contacts.php"
    --8<-- "examples/contacts.php"
    ```

The native screenshots are taken with the headless backend, the same renderer as the desktop:
`phpn build examples/calculator.php --ui headless -o calc` and `PHPN_UI_SCRIPT=script.txt ./calc` with `shot` lines
(see [Testing](tools/testing.md)).

## Apps

Complete projects (`main.php`, `views/*.tpl`, stores, translations) built with
`phpn build examples/<app> --target web -o index.html`: the page, its `.js`/`.wasm` and the PWA files.

### Widget gallery

<span class="phpn-kind">app</span> Every widget of the UI library on four tabs, light and dark, plus text editing, reordering, right-to-left layout and
[platform views](ui/platform-views.md) (a web view, a video, a map).

<div class="phpn-demo" data-base="../demos/" data-id="gallery" data-height="780"></div>

=== "Native screenshots"

    ![The widget gallery on Linux](screenshots/gallery.png)

    <div class="phpn-shots" markdown>
    ![Text editing](screenshots/gallery-text.png)
    ![Drag to reorder](screenshots/gallery-reorder.png)
    ![Right to left](screenshots/gallery-rtl.png)
    ![Platform views: web views and a video](screenshots/gallery-platform-views.png)
    ![Platform views: a map with markers](screenshots/gallery-platform-views-map.png)
    ![Platform views in the browser: a real iframe and video](screenshots/gallery-platform-views-web.png)
    </div>

    The same screens on Android, iOS, the web and Linux: [Screenshots (every platform)](platform-screenshots.md).

=== "main.php"

    ```php title="examples/gallery/main.php"
    --8<-- "examples/gallery/main.php"
    ```

=== "views/pages/Basics.tpl"

    ```smarty title="examples/gallery/views/pages/Basics.tpl"
    --8<-- "examples/gallery/views/pages/Basics.tpl"
    ```

=== "views/pages/Native.tpl"

    ```smarty title="examples/gallery/views/pages/Native.tpl"
    --8<-- "examples/gallery/views/pages/Native.tpl"
    ```

### Tasks

<span class="phpn-kind">app</span> The Tasks app: SQLite (stored in IndexedDB in the browser), stores, forms, i18n and optional sync with
`examples/tasks/server.php`. In the browser it works offline; there is no sync server behind this page.

<div class="phpn-demo" data-base="../demos/" data-id="tasks" data-height="780"></div>

=== "Native screenshots"

    <div class="phpn-shots" markdown>
    ![Tasks on Linux](screenshots/tasks-app.png)
    ![Tasks on iOS](screenshots/tasks-ios.png)
    ![Tasks installed as a web app](screenshots/tasks-pwa.png)
    </div>

=== "main.php"

    ```php title="examples/tasks/main.php"
    --8<-- "examples/tasks/main.php"
    ```

=== "views/pages/Home.tpl"

    ```smarty title="examples/tasks/views/pages/Home.tpl"
    --8<-- "examples/tasks/views/pages/Home.tpl"
    ```

=== "app/Stores/TaskStore.php"

    ```php title="examples/tasks/app/Stores/TaskStore.php"
    --8<-- "examples/tasks/app/Stores/TaskStore.php"
    ```

## Servers (native only)

These listen on a TCP port, which a browser page cannot do: build and run them natively.

??? example "WebSocket chat — examples/chat.php"

    ```bash
    bin/phpn build examples/chat.php -o chat && ./chat 8080    # open http://127.0.0.1:8080 in two windows
    ```

    ```php
    --8<-- "examples/chat.php"
    ```

??? example "Tasks REST API with SQLite — examples/task_api.php"

    ```bash
    bin/phpn build examples/task_api.php -o task_api && ./task_api 8080
    ```

    ```php
    --8<-- "examples/task_api.php"
    ```
