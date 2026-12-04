# Web (WebAssembly)

```bash
phpn build main.php --target web -o dist/index.html     # index.html + index.js + index.wasm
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
- The output is about 7 MB of `.wasm` (≈2 MB with gzip/brotli on the server).

## How it works

- **Event loop.** A phpn app is an ordinary blocking loop (`while (true) { $e = poll(); … }`). In the browser
  `poll()` sleeps with `emscripten_sleep` (ASYNCIFY): the wasm stack is unwound, the browser renders and handles
  input, then the stack is rewound and the loop continues — the PHP code does not change.
- **GC.** phpn's collector scans the C stack conservatively. In WebAssembly, locals can live in wasm registers that
  are invisible in memory, so before marking the collector calls `emscripten_scan_registers`, which unwinds the
  stack into a buffer and scans it (the same approach as the Boehm GC).
- **Generators** run on emscripten fibers instead of the assembly context switch used on x86_64/ARM64.
- Tests: `php tests/run.php --target web` builds every case for node (`-sNODERAWFS`) and compares the output with PHP.
