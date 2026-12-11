# Web (WebAssembly)

```bash
phpn build main.php --target web -o dist/index.html     # index.html + index.js + index.wasm (+ PWA files)
cd dist && python3 -m http.server 8000                   # any static server (not file://)
```

The same `main.php` that runs on the desktop and on Android runs in the browser. The program is compiled to
WebAssembly with [emscripten](https://emscripten.org); the UI is drawn by phpn's software renderer into a `<canvas>`.

![Tasks app in the browser](../screenshots/tasks-web.png)

## Requirements

[emsdk](https://emscripten.org/docs/getting_started/downloads.html). `emcc` is looked up in `PATH`, `$EMSDK`,
`/opt/emsdk` and `~/emsdk` (or set `EMCC=/path/to/emcc`).

```bash
git clone https://github.com/emscripten-core/emsdk.git /opt/emsdk
/opt/emsdk/emsdk install latest && /opt/emsdk/emsdk activate latest
```

`preg_*` and the SQLite database need static libraries built once with emcc:

```bash
source /opt/emsdk/emsdk_env.sh
PHPN_TARGET=web tools/build-pcre2-android.sh pcre2-10.44
PHPN_TARGET=web tools/build-sqlite-android.sh sqlite-amalgamation-3460100
```

## What works

| | |
|---|---|
| UI | everything from [Widgets](../ui/widgets.md): pointer, wheel, keyboard (also the phone keyboard), resize, high-DPI |
| Navigation | the browser **Back** button goes back in the app (`back` event) |
| Database | `db()`, models, migrations — SQLite compiled to wasm; files live in `/data`, which is stored in **IndexedDB** (loaded before `main`, saved while the app is idle and when the page is hidden) |
| Network | `http()` over the browser's `fetch()` (http:// and https://; JSON, errors, offline cache and queue — stored in IndexedDB), `ws()` over the browser's `WebSocket` (ws:// and wss://) — see [HTTP client](../network/http.md#in-the-browser-target-web) |
| Language | the whole compiler: classes, exceptions, generators and `Fiber` (emscripten fibers), `preg_*`, `json_*`, `mb_*` … |

## Limitations

- Raw sockets (`stream_socket_client`, `fsockopen`) and the HTTP server do not exist in the browser: `http()` and
  `ws()` go through `fetch()` / `WebSocket` instead.
- **CORS:** `http()` to another origin works only if that server allows it (CORS headers, and an answer to the
  `OPTIONS` preflight for JSON bodies or `Authorization`); otherwise it fails as a network error (status 0). An
  `https://` page cannot call `http://` URLs (mixed content). Serve the API from the page's origin and call
  `http()->get('/api/...')` (no base URL) to avoid both.
- Processes (`pcntl_fork`), `exec()` and the multi-process server do not exist in the browser.
- The output is about 6.7 MB of `.wasm` (≈2.4 MB with gzip, less with brotli — enable compression on the server).
- Recursion depth is bounded by the JavaScript engine's stack, which the page cannot change; deeper recursion throws
  PHP's catchable stack overflow `Error` (see below).

### Fiber and generator depth

A fiber has a C stack of `fiber.stack_size` bytes (the PHP ini setting; 1 MB by default on the web, where the
whole stack is allocated: `phpn build -d fiber.stack_size=8M`, or `ini_set('fiber.stack_size', '8M')` before the
fiber starts); a generator has 256 KB. A PHP call that would go below the stack's floor (its size less a reserve
of 1/16, at most 256 KB, for builtins) throws a catchable `Error` — "Maximum call stack size of N bytes reached.
Infinite recursion?", as PHP throws in a fiber whose stack is used up — instead of overwriting memory, and the
fiber or generator goes on. With ASYNCIFY nothing else limits how deep a fiber can be suspended: the wasm locals
of a fiber's calls are unwound into a scratch buffer sized for the stack beforehand and kept in a buffer of
their own size while the fiber is suspended (in 0.1.0 two fixed 256 KB buffers, and a collection unwound into a
64 KB one: a fiber that collected garbage about 1100 PHP calls deep aborted the program).

What remains is the engine's own stack, which every recursion in the browser shares, inside a fiber or not:
about 7800 calls of a small PHP function in Chrome and node (984 KB), more in Firefox and Safari. With ASYNCIFY a
fiber's calls are on that stack only while it runs (a resumed fiber is rewound onto an otherwise empty one); with
JSPI the main program and each fiber run on stacks of their own of the same size.

The engine's `RangeError` ("Maximum call stack size exceeded") used to end the program. Wasm code cannot catch it
(it unwinds every wasm frame up to the JavaScript that called in), so phpn keeps it from happening where it can
and catches it at that JavaScript boundary where it cannot:

- **Asked before it runs out (ASYNCIFY).** A PHP call from a certain depth on asks the engine whether it has room
  for 512 KB more (128 KB near the end): a JavaScript call with that many arguments, which an engine without the
  room refuses before copying anything. If not, the call throws PHP's catchable `Error` "Maximum call stack size
  of the JavaScript engine reached. Infinite recursion?", and the program goes on: `catch` and `finally` blocks
  run as for any exception. The question is asked only for depths no earlier path was asked at, from about 680
  calls deep (release builds), and costs a few microseconds per 512 KB; `bench/` shows no difference beyond
  noise (a loop of 300 recursions 5000 deep: 58–62 ms against 57–63 ms before).
- **Caught at the boundary.** Where the question is not asked or not enough (deep recursion inside a builtin such
  as `var_dump()` of a deeply nested array, a later path whose calls take much more stack each, the question
  switched off with `PHPN_WEB_STACK_PROBE=0` or `Module.phpnNoStackProbe`), a generator or fiber that runs out ends
  with that `Error`, thrown in the code that resumed it (`Fiber::start()`/`resume()`, the generator's
  `next()`/`foreach`) — with ASYNCIFY the fiber trampoline catches the `RangeError`, with JSPI the promise of the
  fiber's call. Its own `finally` blocks do not run. On the main stack the program ends as with an uncaught
  `Error` (message and exit status 255), not with a JavaScript exception.
- **JSPI.** JavaScript called from a JSPI stack runs on the engine's main stack, so the question would measure the
  wrong stack: JSPI builds only catch at the boundary. A fiber or generator that runs out gives its resumer the
  `Error`; the main program running out ends it as above.

Measured with a release build (`-O3`) of a function that recurses (and in a fiber suspends at the bottom), the
deepest depth that works and what happens one call deeper:

| | before | now |
|---|---:|---:|
| main program, ASYNCIFY, node 22 and 24 | 8961, then `RangeError` (program aborted) | 7835, then catchable `Error` |
| main program, JSPI, node 24 | 9285, then `RangeError` (aborted) | 9283, then uncaught `Error` (exit 255) |
| fiber, ASYNCIFY, `fiber.stack_size` 1 MB | 5112 | 5115 (C stack: `Error` deeper) |
| fiber, JSPI, `fiber.stack_size` 1 MB | 4087 | 4091 (C stack: `Error` deeper) |
| fiber, ASYNCIFY, `fiber.stack_size=64M`, node 22 | 8625, then `RangeError` (aborted) | 7835, then catchable `Error` |
| fiber, ASYNCIFY, `fiber.stack_size=64M`, node 24 | 8727, then `RangeError` (aborted) | 7411, then catchable `Error` |
| fiber, JSPI, `fiber.stack_size=64M`, node 24 | 9285, then `RangeError` (aborted) | 9283, then `Error` in the resumer |
| fiber, JSPI, `fiber.stack_size=64M`, `--stack-size=4000 --wasm-stack-switching-stack-size=4000` | 38980 | 38976 |
| native (x86-64 Linux), default `fiber.stack_size` | 9273 (crashes deeper) | 72523 (8 MB: `Error` deeper) |

The check gives up about 10–15% of the depth an ASYNCIFY build reached before (the room it keeps for making the
`Error`). Earlier releases measured: in 0.1.0 a fiber that collected garbage about 1100 PHP calls deep aborted
the program (ASYNCIFY's fixed 64 KB unwind buffer); now a fiber's wasm locals are unwound into a buffer sized for
its stack.

A suspended generator keeps a few hundred bytes of wasm locals instead of two 64 KB buffers, so a chain of
`yield from` generators is now bounded by memory (256 KB of C stack each, in the 2 GB of a wasm32 heap: about
7000; it aborted past about 1600 before). Tests run with `-O0` program code and `--liftoff-only` use far more
engine stack per call (about 1000 calls in a fiber); the depth tests (`tests/cases/86_web_fiber_depth*.php`:
12000 calls, 200 fibers suspended at once, 2500 nested `yield from` generators, a used-up stack) are built at
`-O3` (`phpn-test: web-release-opt`) and run with `--stack-size=4000 --wasm-stack-switching-stack-size=4000`
(`phpn-test: web-node-flags`); `tests/cases/86_web_stack_overflow*.php` use the engine's stack up on the main
stack, in fibers and in a generator, with the question and without it. `php tests/web-browser.php` runs these
tests in headless Chromium (Playwright), once with JSPI and once with `WebAssembly.Suspending` removed (ASYNCIFY).

## Installable app (PWA), offline

For a UI app built to `.html`, phpn also writes the files of a
[Progressive Web App](https://developer.mozilla.org/en-US/docs/Web/Progressive_web_apps) next to the page:

| File | |
|---|---|
| `manifest.webmanifest` | name (the `App` title, else the project folder name), `display: standalone`, `theme_color` (the theme's `primary`), `background_color` (`bg`), icons |
| `icon-192.png`, `icon-512.png`, `icon-maskable-512.png`, `apple-touch-icon.png` | from the app icon, or generated: the title's first letter on the primary color |
| `sw.js` | service worker: caches the page, `.js`, `.wasm`, manifest and icons and serves them cache-first |

The page links the manifest, sets `theme-color` and the Apple home-screen tags, and registers `sw.js` when it is
served over http(s) (not `file://`; service workers need `https://` or `localhost`). So the browser offers
**Install** (desktop) / **Add to Home Screen** (phone), the app opens in its own window without browser UI and
**works offline** — the code comes from the cache and the data from IndexedDB. An installed app fills its window;
in a browser tab it fills the screen on phones and keeps the size it asked for on large screens.

The cache name contains a hash of the cached files: after you upload a new build, the next visit installs the new
version in the background and deletes the old cache, and the reload after that runs the new build.

**Icon:** `"icon": "assets/icon.png"` in `phpn.json`, or an `icon.png` in the project folder (any square PNG,
JPEG or WebP, ideally 512×512; it is scaled and center-cropped). Without one an icon is generated (needs PHP's GD
extension; without GD phpn's default icon is used).

The theme color and title are read from `main.php` (`new App(title: 'Tasks', theme: Theme(primary: '#7C3AED'))`).
Console programs and `.js` output (`-o app.js`) get no PWA files.

![Tasks as an installed app, reloaded offline](../screenshots/tasks-pwa.png)

## Download size and speed

Web builds are compiled with `-O3` by default: the program, the runtime and the wasm-opt pass that runs at link
time. The page's JavaScript is minified by Closure Compiler and contains no node.js support. `-Oz` is still one
flag away when the download matters more than CPU time:

```bash
phpn build main.php --target web -Oz -o dist/index.html   # smallest .wasm (the -O flag goes after --target web)
```

`examples/tasks` (font subsets):

| | `-O3` (default) | `-Oz` |
|---|---|---|
| `index.wasm` | 7.06 MB (2.32 MB gzip, 1.56 MB brotli) | 6.04 MB (1.98 MB gzip, 1.37 MB brotli) |
| `index.js` | 61 KB (23 KB gzip) | 60 KB (23 KB gzip) |

Size and speed of the [benchmark](../internals/performance.md) programs (wasm under node 22, median of 7
interleaved runs, geometric mean over the 8 programs; sizes are for a program without SQLite):

| Level | `.wasm` | gzip | brotli | speed vs `-Oz` | `fib` | `mandelbrot` | `binary_trees` | `json` | `strings` |
|---|---:|---:|---:|---:|---:|---:|---:|---:|---:|
| `-Oz` | 715 KB | 227 KB | 182 KB | 1.00× | 844 ms | 324 ms | 1480 ms | 1034 ms | 466 ms |
| `-Os` | 743 KB | 240 KB | 192 KB | 1.18× | 370 ms | 211 ms | 1212 ms | 994 ms | 518 ms |
| `-O2` | 782 KB | 248 KB | 200 KB | 1.20× | 370 ms | 221 ms | 1288 ms | 975 ms | 528 ms |
| `-O3` | 782 KB | 253 KB | 201 KB | **1.29×** | 369 ms | 223 ms | 1172 ms | 875 ms | 429 ms |

`-O3` is 1.45–2.3× faster than `-Oz` on numeric code (`fib`, `mandelbrot`: `-Oz` keeps the call overhead of tiny
helpers) and 5–20% faster on object, array and string code (1.29–1.39× in geometric mean over several runs),
for a 10–13% bigger download; `-O2` is as big as `-O3` and slower, `-Os` is 4% bigger than `-Oz` for small
programs but as big as `-O3` for an app. Compiling only the runtime with `-Oz` and the program with `-O3` saved
little for an app (the program and the UI library are most of the code) and lost half of the gain.

Flags that were measured and are **not** used (all within ±5% of `-O3`, the noise level of the machine): `-flto`
(+6% size), `-msimd128`, `-sMALLOC=mimalloc` (+14% size) and `-sMALLOC=emmalloc`, `-sINITIAL_MEMORY=64MB`
(memory still grows on demand: `-sALLOW_MEMORY_GROWTH`).

### ASYNCIFY, no ASYNCIFY, JSPI

A phpn program blocks the way a native one does: the UI loop waits in `poll()`, `http()` waits for `fetch()`,
a generator switches stacks at `yield`. The browser cannot block, so the wasm stack has to be suspended there.
emscripten's **ASYNCIFY** does it by instrumenting every function that may be on the stack during a suspension —
with indirect calls (closures, methods, callbacks) that is most of the program, and it costs speed everywhere.
phpn now links each program in one of three ways:

| Mode | When | Speed (bench/, vs ASYNCIFY) | Browsers |
|---|---|---|---|
| no ASYNCIFY | automatically, when the program cannot block: no UI (`Phpn\Ui`), no `http()`/`ws()`, no generators (`yield`) | **1.33×** (geometric mean; 1.04–1.62×) | all (needs WebAssembly exceptions: Chrome 95, Firefox 100, Safari 15.2) |
| JSPI | automatically, when the program can block and the engine has JSPI (`WebAssembly.Suspending`) | **~1.28×** (1.07–1.58×) | Chrome/Edge 137+, node 24+ |
| ASYNCIFY | when the program can block, in every other engine (the build JSPI falls back to) | 1.0× | all |

`PHPN_WEB_ASYNC=asyncify` (or `PHPN_WEB_JSPI=0`) builds ASYNCIFY alone for every program that can block, `--jspi`
(or `PHPN_WEB_ASYNC=jspi`) JSPI alone for a `.js` output (a page still gets the ASYNCIFY fallback).

**The GC without ASYNCIFY.** ASYNCIFY was also needed by the GC: it called `emscripten_scan_registers` (which
unwinds the stack) to see pointers held in wasm locals. Both new modes instead run Binaryen's `--spill-pointers`
after linking (see *How it works* below), so the conservative C-stack scan sees every pointer that is live across a
call. This costs about 15–20% on allocation-heavy code compared with an unsafe build without any spilling, and
about 25% of `.wasm` code size compared with that; against the ASYNCIFY build the module is about the same size
(−3% for the benchmark programs, +3% with SQLite, +5% for `examples/tasks` with JSPI). It adds a `wasm-opt` run to
the link (~2 s for a small program, ~15 s for `examples/tasks`). The test suite also passes with a collection on
every allocation (`PHPN_GC_STRESS=1`) for the benchmark programs and with `PHPN_GC_STRESS=25` for the whole suite,
in both modes; a build with the spilling switched off fails those stress runs.

All three modes use WebAssembly exception handling for `setjmp`/`longjmp` (PHP exceptions,
`-sSUPPORT_LONGJMP=wasm`) instead of emscripten's JavaScript `invoke_*` trampolines: 3–10% faster without ASYNCIFY;
with ASYNCIFY, code that calls through `try` blocks gets about 20% faster (a generator with `try`/`yield` in a
loop: 22%; every call made inside a `try` used to go out to JavaScript and back) and other code stays the same;
JSPI cannot suspend through JavaScript frames at all. `PHPN_WEB_LONGJMP=js` at build time brings back the
trampolines for ASYNCIFY builds (for a browser without WebAssembly exception handling: Safari before 15.2).
A library that defined a generator only for convenience can force ASYNCIFY on every program that includes it: `PDOStatement` iteration is therefore an `Iterator`, not a generator.

**JSPI** ([JavaScript Promise Integration](https://github.com/WebAssembly/js-promise-integration)) lets the engine
suspend the wasm stack, so no function is instrumented. A program that can block gets two builds, and the engine
picks one when it loads, by whether `WebAssembly.Suspending` exists:

- a page: `index.jspi.js` / `index.jspi.wasm` (JSPI) and the usual ASYNCIFY `index.js` / `index.wasm`; a small
  loader in `index.html` starts the JSPI one where it can. The service worker caches both.
- a `.js` output (`phpn build --target web -o app.js`): `app.jspi.js` / `.wasm` and `app.asyncify.js` / `.wasm`,
  and `app.js` is a loader (788 bytes) that starts one of them: with `require()` in node (node 24 has JSPI
  without flags; node 22's JSPI is an older, incompatible API, so node 22 runs the ASYNCIFY build), with a
  `<script>` tag next to its own in a page, with `importScripts()` in a worker.

Only one build is downloaded; the files on the server are about twice as large (for `bench/`: JSPI 73 KB of
`.js` and 377 KB of `.wasm`, ASYNCIFY 78 KB and 400 KB; the stack check of the previous section added 1.3 KB and
7 KB to the ASYNCIFY build). Generators use JSPI too (see *How it works*). Checked: the whole test suite under node
24 (`php tests/run.php --target web --web-async jspi`, with GC stress), `examples/gallery` and `examples/tasks` in
headless Chromium render the same screenshots as the ASYNCIFY build, and with `WebAssembly.Suspending` removed
the page falls back to the ASYNCIFY build; `tests/web-browser.php` runs the generator and fiber tests in
Chromium both ways. Building twice doubles the link time; the test suite builds ASYNCIFY alone unless asked
(`--web-async jspi|auto`).

Speed per program, CPU time (minimum of 5 runs, node 24, `bench/programs`):

| | `fib` | `mandelbrot` | `binary_trees` | `json` | `strings` | `arrays` | `regex` | `sqlite` |
|---|---:|---:|---:|---:|---:|---:|---:|---:|
| ASYNCIFY | 376 ms | 204 ms | 945 ms | 755 ms | 424 ms | 748 ms | 1448 ms | 1605 ms |
| JSPI | 291 ms | 153 ms | 822 ms | 610 ms | 317 ms | 700 ms | 1115 ms | 1018 ms |

What was tried and is not used: `-sASYNCIFY_IGNORE_INDIRECT` or an `ASYNCIFY_ONLY` list (~1.35× faster, but it
crashes as soon as a collection or a blocking call happens inside a callback); `wasm-opt --flatten` before
spilling (it also covers operand-stack values, but adds ~35 s to the `examples/tasks` link — `WasmSpill` handles
those values directly).

`phpn dev` (`-O0`) and `PHPN_WEB_DEBUG=1` skip Closure Compiler. The `.wasm` is stored uncompressed (the fonts too),
so serve it with gzip or brotli.

**Fonts.** UI apps embed DejaVu Sans and DejaVu Sans Bold. By default these are subsets
(`runtime/web/DejaVuSans*-subset.ttf`, 407 KB / 222 KB gzip for both instead of 1.47 MB / 736 KB): Latin (with
Latin Extended-A/B and Extended Additional, Uzbek `oʻ gʻ`), Greek, Cyrillic, punctuation, currency, letterlike
symbols, number forms, arrows, math operators, box drawing, geometric shapes and a few symbols and dingbats
(`★ ☆ ☐ ☑ ♠ ♥ ⚠ ✓ ✔ ✗ ✘ ❤`). They keep the outlines, metrics and kerning, so text looks exactly as with the full
fonts; only hinting, glyph names and tables the renderer does not use are dropped. At build time phpn checks every
non-ASCII character (and `"\u{…}"` escape) of the program, its templates and the project's files (`lang/*.json`,
`.php`, `.tpl`, `.json`, `.ini`, `.txt`, `.csv`): if one is in DejaVu but not in the subset (Armenian, Hebrew,
Arabic, more symbols…), the full fonts are embedded and the build says so. Text that arrives only at run time
(from a server, user input) is not seen: set `PHPN_WEB_FONTS=full` to always embed the full fonts. The subsets are
generated with fonttools by `tools/subset-fonts.sh` (only needed to change the character set).

## How it works

- **Event loop.** A phpn app is an ordinary blocking loop (`while (true) { $e = poll(); … }`). In the browser
  `poll()` sleeps with `emscripten_sleep`: with ASYNCIFY the wasm stack is unwound, the browser renders and handles
  input, then the stack is rewound and the loop continues; with JSPI (where the engine has it) the engine suspends the
  wasm stack instead. The PHP code does not change.
- **Drawing.** The software renderer records each frame as a display list and redraws only what changed since the
  previous one; `present()` copies just those rectangles to the canvas (`putImageData` with a position), and an
  unchanged frame is not copied at all. See [Performance: UI rendering](../internals/performance.md#ui-rendering).
- **GC.** phpn's collector scans the C stack conservatively. In WebAssembly, locals live in wasm registers that
  are invisible in memory. ASYNCIFY builds call `emscripten_scan_registers` before marking, which unwinds the
  stack into a buffer and scans it (the same approach as the Boehm GC). Builds without ASYNCIFY run Binaryen's
  `--spill-pointers` after linking instead: every pointer-sized local that is live across a call is stored into
  the function's C stack frame before the call, so the ordinary stack scan sees it. `src/WasmSpill.php` prepares
  the module for it: i64 locals (a phpn value keeps its pointer in a 64-bit union) get an i32 shadow of their low
  half, and values that wait on the operand stack while a call runs (`f(g(), h())`) are copied into locals.
- **Network.** `http()` calls `fetch()` from an `EM_ASYNC_JS` function (`runtime/mod_web_net.c`): ASYNCIFY (or
  JSPI) suspends the wasm stack until the promise settles, so the blocking PHP API stays as it is; the body travels
  as bytes (binary-safe). `ws()` keeps a browser `WebSocket` per connection whose events are queued in JavaScript
  and drained by `poll()` every frame.
- **Generators and `Fiber`** run on emscripten fibers with ASYNCIFY. With JSPI each generator or fiber body runs in
  its own suspendable call (`phpn_gen_jspi_start`, a `WebAssembly.promising` export) on its own C stack, and
  `yield`/`Fiber::suspend()`/resume are suspending imports (`runtime/gen.c`); a switch costs about the same as a
  fiber switch (~1 µs). A program that uses `Fiber` is linked with ASYNCIFY. With ASYNCIFY a switch unwinds the
  wasm frames of the side that stops into one shared scratch buffer, made large enough beforehand (an overflow
  would trap halfway through the unwinding), and the side that runs next copies them into the stopped side's own
  buffer, sized to what was unwound; the GC's register scan does the same through a small scanner fiber instead of
  `emscripten_scan_registers` (whose 64 KB buffer limited the depth at which a collection could run). The GC scans
  the C stack of every suspended fiber that is reachable and, with ASYNCIFY, its saved wasm locals; a fiber
  suspended inside a generator that runs in it keeps that generator's locals in the fiber's buffer and its own in
  the generator's caller buffer, and both are scanned. A fiber's stack is freed when it finishes or is collected
  (the part that was used is cleared first, so the next stack made there holds no stale pointers).
- Tests: `php tests/run.php --target web` builds every case for node (`-sNODERAWFS`) and compares the output with PHP.

## Playground

The docs' [playground](../playground.md) and [examples gallery](../gallery.md) run web builds of the examples in the
page: `phpn build x.php --target web -o x.js` (a `.js` output has no page of its own) loaded by
`docs/assets/playground/phpn-run.js` into a sandboxed frame, with `Module.phpnMemfs` set (files in memory instead of
IndexedDB). `phpn playground` compiles edited code on demand: [Playground service](../tools/playground.md).

## Development server

`phpn serve-web` builds the app, serves it on `http://localhost:8000`, rebuilds on file changes
and reloads the page (build errors appear on the page). See [Hot reload](../tools/hot-reload.md#browser-phpn-serve-web).
