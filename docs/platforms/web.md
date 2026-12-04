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
| Language | the whole compiler: classes, exceptions, generators (emscripten fibers), `preg_*`, `json_*`, `mb_*` … |

## Limitations

- `http()` / `ws()`, sockets and the HTTP server are not available yet (the browser has no raw sockets; a
  `fetch()`-based transport is planned).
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

## Download size

Web builds are optimized for size: the program and runtime are compiled with `-Oz` (wasm-opt runs at the same
level), and the page's JavaScript is minified by Closure Compiler and contains no node.js support. `examples/tasks`:

| | before | now |
|---|---|---|
| `index.wasm` | 7.51 MB (2.62 MB gzip) | 6.65 MB (2.38 MB gzip) |
| `index.js` | 117 KB (32 KB gzip) | 58 KB (22 KB gzip) |

`-Oz` was not measurably slower than `-O2` in a CPU benchmark (loops, arrays, strings, recursion, `usort`). Pass
`-O2`/`-O3` after `--target web` to optimize for speed instead. `phpn dev` (`-O0`) and `PHPN_WEB_DEBUG=1` skip
Closure Compiler. About 1.5 MB of the `.wasm` are the two embedded DejaVu fonts; most of the code is
ASYNCIFY instrumentation (needed by the blocking event loop and the GC's stack scan, see below), so
`-sASYNCIFY_IGNORE_INDIRECT` or an `ASYNCIFY_ONLY` list are not used — they would break the event loop.

## How it works

- **Event loop.** A phpn app is an ordinary blocking loop (`while (true) { $e = poll(); … }`). In the browser
  `poll()` sleeps with `emscripten_sleep` (ASYNCIFY): the wasm stack is unwound, the browser renders and handles
  input, then the stack is rewound and the loop continues — the PHP code does not change.
- **GC.** phpn's collector scans the C stack conservatively. In WebAssembly, locals can live in wasm registers that
  are invisible in memory, so before marking the collector calls `emscripten_scan_registers`, which unwinds the
  stack into a buffer and scans it (the same approach as the Boehm GC).
- **Generators** run on emscripten fibers instead of the assembly context switch used on x86_64/ARM64.
- Tests: `php tests/run.php --target web` builds every case for node (`-sNODERAWFS`) and compares the output with PHP.

## Development server

`phpn serve-web` builds the app, serves it on `http://localhost:8000`, rebuilds on file changes
and reloads the page (build errors appear on the page). See [Hot reload](../tools/hot-reload.md#browser-phpn-serve-web).
