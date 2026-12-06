# Playground service

The [playground](../playground.md) on this site runs the examples that CI compiled to WebAssembly. To run code
you type, it needs a **compile service**: `phpn playground` compiles the source with `phpn build --target web` and
sends back the `.js` and `.wasm`, which then run in the browser. The service never runs the program.

```bash
bin/phpn playground                          # http://localhost:8090 — the playground page + the API
bin/phpn playground --port 9000 --rate 30    # options: bin/phpn playground --help
```

It needs what any [web build](../platforms/web.md#requirements) needs: PHP 8.1+ and emscripten (`emcc`), plus the
wasm PCRE2 and SQLite libraries for `preg_*` and PDO. At start it compiles a few small programs (console,
generator, database, UI) to fill its cache; after that a compile takes about 2 seconds for a console program
(`-O1`) and longer for a UI program.

Open `http://localhost:8090/`, or connect the docs playground to it: **Pre-compiled examples only** → enter the
URL → **Connect** (kept in that browser's `localStorage`), or open `playground/?server=http://localhost:8090`.

## API

| Request | Answer |
|---|---|
| `POST /api/compile` with `{"source": "<?php ..."}` | `{"ok": true, "ui": false, "js": "...", "wasm": "<base64>", "compile_ms": 2100, "wasm_bytes": 1151436}` |
| | `{"ok": false, "error": "main.php:3: ..."}` — a compile error (HTTP 200) |
| | 400 bad request, 413 source too large, 429 rate limit (`Retry-After`), 503 busy |
| `GET /api/health` | `{"ok": true, "service": "phpn playground", "limits": {...}}` |
| `GET /` | the playground page (`docs/assets/playground/`) and, when built, the examples (`docs/demos/`) |

`ui` says whether the program uses the UI library: the page then runs it on a `<canvas>` instead of in a worker.
Every answer carries `Access-Control-Allow-Origin` (`--origin`, default `*`), so a page on another origin (the
GitHub Pages docs) can call it; the API uses no cookies or credentials.

## Options

| Option | Default | |
|---|---|---|
| `--host`, `--port` | `127.0.0.1`, `8090` | where to listen (`0.0.0.0` in a container) |
| `--concurrency N` | 2 | compiles at the same time; more requests wait in a queue |
| `--rate N` | 10 | compiles per client address per minute (`0`: no limit) |
| `--timeout S` | 90 | wall-clock seconds per compile |
| `--memory MB` | 4096 | address-space limit of each compiler process (`0`: none) |
| `--max-source BYTES` | 65536 | largest accepted source |
| `--origin URL` | `*` | `Access-Control-Allow-Origin`, e.g. `https://you.github.io` |
| `--trust-proxy` | off | take the client address from `X-Forwarded-For` (only behind your own proxy) |
| `--network auto\|off\|require` | `auto` | cut compiles off the network with a user namespace |
| `--state DIR` | `<tmp>/phpn-playground` | job directories, rate-limit and queue files |
| `--cache DIR` | `<state>/cache` | the compiler cache of the jobs (runtime objects, wasm libraries) |
| `--compile FILE` | | compile one file in the sandbox, print the result as JSON, exit (for testing) |

## Security model

The service accepts PHP from anyone who can reach it, so it is built on two rules: **the program is never run on
the server**, and **compiling a program cannot do more than produce a `.wasm`**.

**Running** happens in the visitor's browser, which is already a sandbox, plus a few extra walls
(`docs/assets/playground/phpn-run.js`):

- every run gets a fresh `<iframe sandbox="allow-scripts">`: an opaque origin, so the program cannot read the
  page, its cookies, `localStorage` or IndexedDB, and cannot navigate the page;
- its Content Security Policy is `connect-src 'none'` (and nothing else is allowed to load): no `fetch()`,
  WebSocket or images to anywhere, so a program cannot send what it computes;
- a console program runs in a Web Worker inside that frame: an endless loop does not block the page, and the
  run is stopped after 15 seconds of wall time or 1 MB of output by removing the frame;
- the file system is emscripten's in-memory MEMFS: `file_get_contents('/etc/passwd')` finds nothing, and every
  file disappears with the frame.

**Compiling** runs `phpn build main.php --target web -O1 -o out/main.js` as a separate process for each request:

| Threat | Defence |
|---|---|
| Reading server files at compile time (`require '/etc/passwd'`, `include` of a guessed path) | PHP `open_basedir`: the compiler can open only phpn itself, the job directory, the jobs' cache (`--cache`: runtime objects and wasm libraries, nothing private), the emscripten SDK and the DejaVu fonts. The user's own `~/.cache/phpn` (which can hold signing keys) is not readable: the wasm libraries are copied out of it |
| Running code at compile time | phpn does not run the program while compiling (no `eval`, no build scripts or compile-time hooks); it parses, type-checks and generates C. Nothing from the request becomes a command-line argument: the source is always `main.php` |
| A slow or endless compile, huge memory | `timeout -s KILL` on the whole process group (`--timeout`), `prlimit` CPU time and address space (`--memory`), at most `--concurrency` compiles at once, a queue that answers 503 after 30 s |
| Filling the disk | `prlimit --fsize` 64 MB per file, `--max-source`, a limit on the output size (32 MB), and each job directory is deleted when the request ends |
| Network access from the compiler | with user namespaces (`unshare --user --net`) the compiler has no network interface at all; `--network require` refuses to start without them |
| Leaking secrets from the environment | the compiler gets a fresh environment (`PATH`, `HOME`/`TMPDIR` in the job directory, the cache and SDK paths); error messages have the server's paths removed |
| Writing into shared state | jobs write only to their own directory and emscripten's link cache (a per-service copy whose system libraries are a read-only link to the SDK) |
| Abuse and floods | `--rate` compiles per client per minute (`Retry-After`), `--max-source`, the queue limit |

What it does **not** do: it is not a container or VM by itself. A bug in phpn, emscripten or clang that a crafted
source can exploit would run with the service user's rights inside those limits — so deploy it as below, as an
unprivileged user in a container without secrets, and put a reverse proxy with TLS in front of it.

## Deploying with Docker

`tools/playground/Dockerfile` builds an image with emscripten, PHP, phpn, the wasm PCRE2/SQLite libraries and warm
caches (no secrets are involved):

```bash
docker build -f tools/playground/Dockerfile -t phpn-playground .
docker run -d --name phpn-playground -p 127.0.0.1:8090:8090 \
  --read-only --tmpfs /tmp:rw,size=512m,exec \
  -v phpn-playground-cache:/var/lib/phpn-playground \
  --cap-drop ALL --security-opt no-new-privileges --pids-limit 256 --memory 3g --cpus 2 \
  phpn-playground --origin https://you.github.io --rate 6 --trust-proxy
```

- The service runs as an unprivileged user (`play`, uid 10001), the root file system is read-only; only `/tmp`
  (jobs) and the cache volume are writable.
- Docker's default seccomp profile usually blocks user namespaces, so inside the container the compiler keeps the
  container's network. Give the container no route out: run it on an internal network
  (`docker network create --internal play`) that only your reverse proxy also joins, or pass `--network require`
  together with a seccomp profile that allows `unshare`.
- `--trust-proxy` only behind a proxy that sets `X-Forwarded-For`; otherwise every client could pick its address.

Then point the docs at it: set the repository variable `PLAYGROUND_URL` (Settings → Secrets and variables →
Actions → Variables) to the service's public URL; the docs workflow writes it into `demos/config.json`, and the
playground uses it by default.
