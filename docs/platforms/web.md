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
| Language | the whole compiler: classes, exceptions, generators (emscripten fibers), `preg_*`, `json_*`, `mb_*` … |

## Limitations

- Raw sockets (`stream_socket_client`, `fsockopen`) and the HTTP server do not exist in the browser: `http()` and
  `ws()` go through `fetch()` / `WebSocket` instead.
- **CORS:** `http()` to another origin works only if that server allows it (CORS headers, and an answer to the
  `OPTIONS` preflight for JSON bodies or `Authorization`); otherwise it fails as a network error (status 0). An
  `https://` page cannot call `http://` URLs (mixed content). Serve the API from the page's origin and call
  `http()->get('/api/...')` (no base URL) to avoid both.
- Processes (`pcntl_fork`), `exec()` and the multi-process server do not exist in the browser.
- The output is about 6.7 MB of `.wasm` (≈2.4 MB with gzip, less with brotli — enable compression on the server).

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

**ASYNCIFY** is the biggest remaining cost: linking the same programs without it makes them about 1.8× faster
and 25% smaller (only `fib`/`mandelbrot` still run: the GC needs it). It cannot be narrowed safely:

- the GC calls `emscripten_scan_registers` (it unwinds the whole stack to see pointers held in wasm locals) from
  every allocation, so almost every function can be on the stack during an unwind;
- even without that, every function that makes an indirect call (closures, methods, callbacks, destructors) has to
  be instrumented, because a callback may block (`http()` in a click handler, a generator's `yield`): an
  `ASYNCIFY_ADVISE` build instruments ~440 of ~760 functions either way;
- `-sASYNCIFY_IGNORE_INDIRECT` (or an `ASYNCIFY_ONLY` list) is ~1.35× faster but crashes as soon as a collection
  runs inside a callback (e.g. the SQLite program), so it is not used.

[JSPI](https://github.com/WebAssembly/js-promise-integration) (`-sJSPI`) would remove most of this cost (code that
does not suspend runs uninstrumented), but it needs a different GC root scan and generator implementation
(`emscripten_scan_registers` and emscripten fibers are ASYNCIFY-only), node 22 has it only behind
`--experimental-wasm-jspi`, and not every browser ships it, so phpn stays on ASYNCIFY for now.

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
  `poll()` sleeps with `emscripten_sleep` (ASYNCIFY): the wasm stack is unwound, the browser renders and handles
  input, then the stack is rewound and the loop continues — the PHP code does not change.
- **GC.** phpn's collector scans the C stack conservatively. In WebAssembly, locals can live in wasm registers that
  are invisible in memory, so before marking the collector calls `emscripten_scan_registers`, which unwinds the
  stack into a buffer and scans it (the same approach as the Boehm GC).
- **Network.** `http()` calls `fetch()` from an `EM_ASYNC_JS` function (`runtime/mod_web_net.c`): ASYNCIFY suspends
  the wasm stack until the promise settles, so the blocking PHP API stays as it is; the body travels as bytes
  (binary-safe). `ws()` keeps a browser `WebSocket` per connection whose events are queued in JavaScript and drained
  by `poll()` every frame.
- **Generators** run on emscripten fibers instead of the assembly context switch used on x86_64/ARM64.
- Tests: `php tests/run.php --target web` builds every case for node (`-sNODERAWFS`) and compares the output with PHP.

## Development server

`phpn serve-web` builds the app, serves it on `http://localhost:8000`, rebuilds on file changes
and reloads the page (build errors appear on the page). See [Hot reload](../tools/hot-reload.md#browser-phpn-serve-web).
