# Testing

## Project tests (`phpn test`)

```bash
phpn test              # every tests/*Test.php (or tests/*.php)
phpn test Api          # only files whose path contains "Api"
phpn test -O2          # optimized build (default -O0: faster compile)
```

Each file is compiled and run in a fresh temporary directory (so `app.db` / `tasks.db` start empty). The API is
Pest-style — `test()` runs a closure, `expect()` asserts:

```php
<?php
use App\Models\Task;

test('new task is open', function () {
    $task = new Task(title: 'Buy milk');
    expect($task->done)->toBeFalse();
    expect($task->status())->toBe('status.open');
});

test('saves to the database', function () {
    $task = Task::create(title: 'Saved');
    expect(Task::find($task->id)->title)->toBe('Saved');
    expect(Task::all())->toHaveCount(1);
});
```

Server tests: `require` the entry file — under `phpn test` the server does not listen, and `get()`, `post()`, `put()`,
`patch()`, `delete()`, `call()` send requests to it in-process:

```php
<?php
require __DIR__ . '/../server.php';

test('creates a task', function () {
    expect(post('/api/tasks', ['title' => 'Write tests']))
        ->toHaveStatus(201)
        ->toHaveJson(['title' => 'Write tests', 'done' => false]);
});

test('validates input', function () {
    expect(post('/api/tasks', []))->toHaveStatus(422)->toHaveJson(['errors' => ['title' => 'title is required']]);
});
```

Requests keep cookies between calls like a browser (a session login carries over); `clearCookies()` forgets them.
`actingAs($user)` makes every following request as that user (`actingAs(null)` — a guest again); headers go last:
`get('/api/me', ['Authorization' => "Bearer $token"])` — see [Authentication](../server/auth.md#testing).

| Expectation | |
|---|---|
| `toBe($v)`, `toEqual($v)` | `===`, `==` |
| `toBeTrue()`, `toBeFalse()`, `toBeNull()`, `toBeEmpty()` | |
| `toBeGreaterThan($n)`, `toBeLessThan($n)`, `toBeInstanceOf(X::class)` | |
| `toHaveCount($n)`, `toContain($v)`, `toHaveKey($k)`, `toMatch('/re/')` | arrays and strings |
| `toThrow(X::class, 'message part')` | for `expect(fn () => …)` |
| `toHaveStatus(201)`, `toHaveJson([...])` | HTTP responses (`toHaveJson` checks a subset) |
| `not()` | negates the next expectation: `expect($x)->not()->toBe(0)` |

UI tests: write a [UI script](#ui-script), point `PHPN_UI_SCRIPT` at it and `require` the app's `main.php`. The app
runs headlessly (tests are built with the headless UI), `$app->run()` returns when the script ends, and the tests
check the stores, `app()->path()` or `app()->toasts`:

```php
<?php
use App\Stores\GalleryStore;

file_put_contents('ui.txt', "wait 50\ntap 350 728\nwait 400\nswipe 300 215 40 215 250\nwait 500\n");
putenv('PHPN_UI_SCRIPT=ui.txt');
require __DIR__ . '/../main.php';

test('swipe deletes the first row', function () {
    expect(app()->store(GalleryStore::class)->items)->toHaveCount(999);
});
```

`examples/gallery/tests/UiTest.php` drives every tab this way.

`beforeEach(fn () => …)` runs before every following test. `phpn new` creates `tests/HelloTest.php`.

```
tests/ApiTest.php
  ✓ creates a task
  ✓ validates input
tests/TaskTest.php
  ✓ new task is open
  ✓ saves to the database

Tests: 4 passed, 0 failed (2.7s)
```

## The phpn test suite (`tests/run.php`)

```bash
php tests/run.php                          # native
php tests/run.php 32_fetch                 # filter by name
PHPN_GC_STRESS=5 php tests/run.php         # GC on every 5th allocation
PHPN_GC=incremental PHPN_GC_STRESS=5 php tests/run.php   # incremental GC: tiny marking steps between allocations
PHPN_GC=generational PHPN_GC_STRESS=5 php tests/run.php  # generational GC: minor collections, every 8th a major one
php tests/run.php --modes 'PHPN_GC=stw;PHPN_GC=generational PHPN_GC_STRESS=5'  # each test built once, run per mode
php tests/run.php '^(79|80)_gc'             # a filter starting with ^ is a regular expression
php tests/run.php --target android-arm64   # qemu-aarch64
php tests/run.php --target android-x86_64  # NDK x86_64, static binaries run directly
php tests/run.php --target windows-x64     # wine
php tests/run.php --target web             # emscripten + node (ASYNCIFY builds)
php tests/run.php --target web --web-async jspi   # JSPI builds (node 24+: PHPN_TEST_NODE=/path/to/node)
php tests/run.php --target web --browser   # and then tests/web-browser.php: headless Chromium, JSPI and ASYNCIFY
php tests/run.php --skip 26,27
php tests/run.php -j 8                     # 8 tests at a time (default: the number of CPUs; --db runs one at a time)
php tests/run.php --times                  # the slowest tests at the end
```

Tests run in parallel, each in its own child process (`--only NAME`); the output is printed in suite order. The
slowest tests of the previous run start first (their times are kept in `~/.cache/phpn/test-times-<target>.json`).

Compiled runtime objects are cached in `~/.cache/phpn/runtime-<hash>/` (`$PHPN_CACHE` moves the whole cache),
one object per key: its source, the runtime headers, the compiler, the target and the flags. Programs with
different modules share the objects they have in common; parallel builds wait on a lock instead of compiling an
object twice. Changing a runtime file rebuilds only that object.

The web target builds tests faster than releases: the program's generated C at `-O0` and the link (Binaryen's
`wasm-opt`, `--spill-pointers`) at `-O1`, while the cached runtime objects keep the release level (`-O3`); node
runs them with `--liftoff-only`. The environment variables override it — `PHPN_WEB_APP_OPT=-O3
PHPN_WEB_LINK_OPT=-O3 php tests/run.php --target web` tests release-level builds. `phpn build --target web` is unchanged:
without these variables, both follow `-O` (default `-O3`).

The nightly workflow (`.github/workflows/nightly.yml`, daily and on demand) runs what is too slow for every push:
the whole web suite at the release level (`PHPN_WEB_APP_OPT=-O3 PHPN_WEB_LINK_OPT=-O3`), the whole native suite
under `PHPN_GC_STRESS=5` and under `PHPN_GC=generational`, and a release dry run — it calls
`.github/workflows/release.yml`, whose build jobs run and whose publish job (tags only) is skipped.

## Test kinds (`tests/cases/`)

| Form | Compared against |
|---|---|
| `NAME.php` | real PHP output and exit code, byte for byte |
| `NAME.php` + `NAME.expected` | phpn-specific APIs — against `.expected` |
| `NAME/test.php` | a test inside a project directory, against `.expected` |
| `NAME/main.php` + `ui.txt` | a project (`phpn.json`, `app/`, `views/`) with a headless UI script, against `.expected` |
| `+ dev.txt` | hot reload: run a second time with state preserved |

A `// phpn-test: native-only` line at the top of a file skips it on other targets. `// phpn-test: serial` marks a
test that measures time: a parallel run starts it at the end, alone. `// phpn-test: web-release-opt` builds a test
at the release level on the web target (a limit that depends on it, such as the recursion depth that fits the C
stack). `// phpn-test: web-node-flags --stack-size=4000` adds node flags for the test on the web target (the rest
of the line), e.g. a deeper JavaScript engine stack than a browser's for a test that recurses deeper than it holds.
`// phpn-test: web-only` runs a test on the web target only, `// phpn-test: web-asyncify` builds it with ASYNCIFY
alone whatever `--web-async` says, and `// phpn-test: web-env NAME=value` sets an environment variable for its run.

`--web-async asyncify|jspi|auto` picks the web build of programs that can block: ASYNCIFY (the default for tests:
one link), JSPI, or both with the loader `phpn build` makes. `php tests/web-browser.php [regex]` builds the
generator, fiber and engine-stack tests (`^(81_gen_yield_from_chain|83_fiber_web|86_web_)` by default) as pages,
serves them with `php -S` and runs each in headless Chromium through Playwright (`require('playwright')`), once
with JSPI and once with `WebAssembly.Suspending` removed so that the ASYNCIFY build loads; the output is compared
with PHP's or the `.expected` file. The CI web job runs it after the suite.

`// phpn-test: server router.php` starts a server with real PHP for the test, on a free port, on every target
(`tests/serve.php`): a `*router.php` script runs under `php -S`, any other script as `php script.php <port>`. The test
gets `PHPN_TEST_SERVER` (`http://127.0.0.1:<port>`) and `PHPN_TEST_PORT`; the server gets `PHPN_TEST_STATE` (a file
for its state) and `PHPN_TEST_RESTART` — creating that file makes the server stop and start again 1.5 s later, so
a test can go offline and back. For a deterministic offline phase the test gets `PHPN_TEST_CONTROL` too (the
control port of `tests/serve.php`): `GET /down` answers once the server is stopped and its port refuses
connections, `GET /up` once it accepts them again — no timers, so a slow client (wine, qemu) sees the same
sequence. `40_fetch_server` (http(), offline cache and queue: the control port) and `41_ws_server` (ws(),
reconnecting: the restart file) use them; on the web target they exercise the browser `fetch()` and `WebSocket`
(node).

## UI script

```
wait 300          wait (ms)
tap 180 120       tap (x y, dp)
down/move/up X Y  drag
scroll X Y DY     mouse wheel (DY notches, + = down)
wheel X Y DX DY   trackpad: smooth scrolling by DX, DY pixels
swipe X1 Y1 X2 Y2 [MS]   drag in steps (default 300 ms); "drag" is the same
text Hello        type text
key Enter         key press: Enter, Tab, Escape, Backspace, Delete, Left, Right, Up, Down, Home, End,
                  PageUp, PageDown, Space or a letter, with modifiers: key ctrl+c, key shift+Tab, key ctrl+shift+Left
                  (ctrl = cmd: the shortcut modifier)
clipboard TEXT    put TEXT on the clipboard (as if copied in another app)
mark NAME         print "[ui] mark NAME" (and to the file PHPN_UI_MARKS) — screenshot drivers wait for it
back              Android back
pview 1 load URL  a platform view (webview, video) reports an event: on_load($value = URL) of view #1
dump pviews       print the platform views and their rectangles (docs/ui/platform-views.md)
shot screen.png   screenshot
close             exit
```

Run manually: `phpn build main.php --ui headless -o app && PHPN_UI_SCRIPT=s.txt PHPN_UI_SCALE=2 ./app`.

The headless backend runs the UI on a virtual clock: animations, timers, toasts, long press and fling speed see
time move only with `wait` (stepped frame by frame, like the real event loop) and swipe steps, never while the
machine is busy rendering. A script does the same thing on a fast laptop, a loaded CI runner or under qemu.
`wait` also sleeps the same real time, so real I/O (`http()`, `ws()`, `fetch()` on the web) keeps going.
The clipboard is in memory (`__ui_clipboard_get()` reads what the app or `clipboard TEXT` put there).

The desktop backends (X11, Win32, Cocoa) play the same scripts (`runtime/ui_script.c`) in real time, mixed with the
real input: `PHPN_UI_SCRIPT=s.txt ./app` drives a real window — with the system clipboard, real resizes (`resize W H`
resizes the window) — and `shot` saves the app's frame. `tests/cases/54_desktop_input` (clipboard, selection,
Tab focus, wheel) passes on all of them; CI runs it there in the screenshots workflow (Xvfb, wine, macOS runner),
next to `tools/desktop-screens.sh`, which captures the screen at each `mark`.

## Server tests

```php
use Phpn\Web\Site;

Site::$testing = true;
require 'server.php';
$r = Site::request('POST', '/api/tasks', ['title' => 'a']);   // no network
```

## Status

| Target | Result |
|---|---|
| Linux x86_64 | 49/49 (also with `PHPN_GC_STRESS=5` in CI) |
| Android ARM64 (qemu) | 45/45, 4 are native-only (PostgreSQL/MySQL, fork) |
| Android x86_64 (static binaries run directly) | 45/45; CI also runs the Tasks APK and hot reload in an x86_64 emulator |
| Windows x64 (wine) | 45/45, 4 are native-only |
| Web (emscripten + node) | 44/44, 5 skipped (sockets, PostgreSQL/MySQL, fork); http()/ws() run through fetch()/WebSocket |
| macOS | 46/46 in CI (`macos-latest`, PostgreSQL/MySQL skipped) |
