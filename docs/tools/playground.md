# Playground service

The [playground](../playground.md) on this site runs the examples that CI compiled to WebAssembly. To run code
you type, it needs a **playground service**: `phpn playground` compiles the source with `phpn build --target web`
and sends back the `.js` and `.wasm`, which then run in the browser. It also stores **share links** and, when
started with `--run`, runs console programs **on the server** in a sandbox.

```bash
bin/phpn playground                          # http://localhost:8090 — the playground page + the API
bin/phpn playground --run --rate 30          # also run programs on the server; options: bin/phpn playground --help
```

![The playground page of the service: a snippet compiled by the service and run in the browser](../screenshots/playground-run.png)

It needs what any [web build](../platforms/web.md#requirements) needs: PHP 8.1+ and emscripten (`emcc`), plus the
wasm PCRE2 and SQLite libraries for `preg_*` and PDO; `--run` also needs node (20+; the one in emscripten's SDK
works). At start it compiles a few small programs (console, generator, database, UI) to fill its cache; after
that a compile takes about 2 seconds for a console program (`-O1`) and longer for a UI program. Compiled programs
are **cached by the hash of their source** (and of the compiler), so an example or a shared link compiles once.

Open `http://localhost:8090/`, or connect the docs playground to it: **Pre-compiled examples only** → enter the
URL → **Connect** (kept in that browser's `localStorage`), or open `playground/?server=http://localhost:8090`.
To put it on the internet, see [Deploying the playground](../deploy/playground.md).

## API

| Request | Answer |
|---|---|
| `POST /api/compile` with `{"source": "<?php ..."}` | `{"ok": true, "ui": false, "js": "...", "wasm": "<base64>", "compile_ms": 2100, "wasm_bytes": 1151436, "cached": false}` |
| | `{"ok": false, "error": "main.php:3: ..."}` — a compile error (HTTP 200) |
| `POST /api/run` with `{"source": "...", "stdin": "..."}` (`--run`) | `{"ok": true, "output": "...", "exit_code": 0, "reason": "exit", "truncated": false, "run_ms": 80, "compile_ms": 1900, "cached": false}` |
| | `reason`: `exit`, `timeout`, `output` (cut at the output limit), `memory`, `cpu` (CPU-time limit), `signal`; 404 without `--run` |
| `POST /api/share` with `{"source": "..."}` | `{"ok": true, "id": "G5D9NzDbQd"}` — the page links it as `?s=G5D9NzDbQd` |
| `GET /api/share/ID` | `{"ok": true, "id": "...", "source": "..."}`, or 404 |
| `GET /api/health` (also `/healthz`) | `{"ok": true, "limits": {...}, "features": {"run": false, "share": true}, "busy": 0, "network_isolated": true, "build": "..."}` |
| `GET /` | the playground page (`docs/assets/playground/`) and, when built, the examples (`docs/demos/`) |

Errors are JSON too: 400 bad request, 413 source or input too large, 429 rate limit (`Retry-After`), 503 every
slot busy for longer than the queue wait (`Retry-After`), 507 snippet storage full, 500 with a request id. Every
answer carries `X-Request-Id` (taken from the request when it sends a sane one) and
`Access-Control-Allow-Origin` (`--origin`, default `*`), so a page on another origin (the GitHub Pages docs) can
call it; the API uses no cookies or credentials. `ui` says whether the program uses the UI library: the page then
runs it on a `<canvas>` instead of in a worker (UI programs never run on the server).

## Share links and snippets

**Share** in the playground offers two links:

- a short link, `playground/?s=ID`, when a service is connected: the source is stored by the service (`--snippets`
  directory). The id is the start of the source's SHA-256, so the same program always gets the same link, and a
  stored snippet never changes;
- a link with the code inside, `playground/#code=...` (the source deflated and base64url-encoded in the URL
  fragment, which browsers do not send to any server). It needs nothing on the server, so it also works on the
  static docs site.

![The share dialog](../screenshots/playground-share.png)

The **examples** list has the pre-built examples (when the docs were built with them) and a few snippets
(classes, enums, generators, arrays, regular expressions, SQLite, STDIN, an endless loop) that the service
compiles.

## Options

Every option can also be set with an environment variable `PHPN_PLAY_<NAME>` (`PHPN_PLAY_RATE=30`,
`PHPN_PLAY_RUN=1`, ...), which is how the container is configured; `PORT` sets the port.

| Option | Default | |
|---|---|---|
| `--host`, `--port` | `127.0.0.1`, `8090` | where to listen (`0.0.0.0` in a container) |
| `--server auto\|builtin\|fpm` | `auto` | `builtin`: `php -S`; `fpm`: php-fpm behind Caddy (needs both; `auto` picks it when they are installed) |
| `--concurrency N` | 2 | compiles and runs at the same time; more requests wait in a queue |
| `--queue-wait S` | 30 | seconds a request waits for a free slot before 503 |
| `--rate N` | 10 | compiles and runs per client address per minute (`0`: no limit); cached compiles are free |
| `--timeout S` | 90 | wall-clock seconds per compile |
| `--memory MB` | 4096 | address-space limit of each compiler process (`0`: none) |
| `--procs N` | 256 | processes and threads per compile, inside its user namespace (`0`: none) |
| `--max-source BYTES` | 65536 | largest accepted source |
| `--origin URL` | `*` | `Access-Control-Allow-Origin`, e.g. `https://you.github.io` |
| `--trust-proxy` | off | take the client address from `X-Forwarded-For` (only behind your own proxy; see [Rate limits](#rate-limits-and-abuse)) |
| `--network auto\|off\|require` | `auto` | cut compiles and runs off the network with a user namespace |
| `--run` | off | `POST /api/run`: run console programs on the server |
| `--run-timeout S` | 10 | wall-clock seconds per run |
| `--run-cpu S` | 10 | CPU seconds per run (`"reason": "cpu"` when used up) |
| `--run-procs N` | 64 | processes and threads per run (node's own threads), inside its user namespace (`0`: none) |
| `--run-memory MB` | 256 | WebAssembly memory per run |
| `--run-output BYTES` | 65536 | output kept per run; the program is stopped there |
| `--no-share` | | no `POST /api/share` (share links then carry the code) |
| `--state DIR` | `<tmp>/phpn-playground` | job directories, queue and rate-limit files |
| `--cache DIR` | `<state>/cache` | the compiler cache of the jobs (runtime objects, wasm libraries) |
| `--compiled DIR`, `--compiled-mb N` | `<state>/compiled`, 256 | compiled programs by source hash, least recently used dropped first (`0`: no cache) |
| `--snippets DIR` | `<state>/snippets` | shared snippets: put it on a persistent volume (`PHPN_PLAY_SHARE_MB`: 256) |
| `--compile FILE` | | compile one file in the sandbox, print the result as JSON, exit (for testing) |
| `--check` | | print the isolation this host offers (namespaces, prlimit, node permissions), exit |

`--server builtin` (`php -S` with workers) is fine for one person, but a `php -S` worker can accept two
connections at the same moment and then answer them one after the other, so a request can wait behind someone
else's compile. The container uses `--server fpm`: a fixed php-fpm pool (every request gets an idle worker)
behind Caddy, which also limits the request size and the header read time.

## Logs

The service writes one JSON line per API request to stderr (the container's log):

```json
{"time":"2026-12-07T09:54:42Z","level":"info","event":"request","request":"94a806b2109227b0","method":"POST","path":"/api/run","status":200,"ms":10113,"client":"9f2563f658","bytes":67,"cached":false,"compiled":true,"reason":"exit","exit_code":0,"run_ms":2353}
```

`client` is a hash of the client address, never the address. Start, stop and unexpected errors
(`"level":"error","event":"exception"` with the cause) are JSON lines too. Stale job directories (left by a worker
that was killed) and old rate-limit files are swept at start and now and then.

## Security model

The service accepts PHP from anyone who can reach it, so it is built on two rules: **compiling a program cannot
do more than produce a `.wasm`**, and **a program only ever runs as WebAssembly in a sandbox** — in the visitor's
browser, or (with `--run`) in a locked-down node process on the server. A program is never compiled to native
code on the server.

**Running in the browser** happens in a sandbox with a few extra walls
(`docs/assets/playground/phpn-run.js`):

- every run gets a fresh `<iframe sandbox="allow-scripts">`: an opaque origin, so the program cannot read the
  page, its cookies, `localStorage` or IndexedDB, and cannot navigate the page;
- its Content Security Policy is `connect-src 'none'` (and nothing else is allowed to load): no `fetch()`,
  WebSocket or images to anywhere, so a program cannot send what it computes;
- a console program runs in a Web Worker inside that frame: an endless loop does not block the page, and the
  run is stopped after 15 seconds of wall time or 1 MB of output by removing the frame;
- the file system is emscripten's in-memory MEMFS: `file_get_contents('/etc/passwd')` finds nothing, and every
  file disappears with the frame.

The service's own page has a strict CSP of its own; the run frame inherits it, so it allows the frame's one inline
script by its hash, `blob:` scripts and WebAssembly compilation, nothing more.

**Running on the server** (`--run`, `POST /api/run`) uses the same `.wasm` (and the same cache) and runs it with
node in a fresh job directory (`tools/playground/runner.cjs`):

| Threat | Defence |
|---|---|
| Reading or writing server files | the program sees only emscripten's MEMFS; node runs with its permission model (`--permission`: it may read only the job directory and the runner; no writes, child processes, worker threads or native addons) |
| Network access | WebAssembly has no sockets of its own; with user namespaces node runs in a new network namespace (`unshare --user --net`: no interface at all). In a container, run the service on an internal network (the compose file does) |
| Endless loops, CPU | `--run-timeout` wall clock (the process group is killed), `prlimit` CPU seconds |
| Memory | `--run-memory`: the runner refuses to grow the WebAssembly memory past it (the program fails with "out of memory"), and V8's heap is capped |
| Endless output | the service reads at most `--run-output` bytes, then kills the program; the answer says `"truncated": true` |
| Endless CPU without an endless wall clock (threads) | `--run-cpu` CPU seconds (`prlimit --cpu`); the answer says `"reason": "cpu"` |
| Fork bombs, files | node may not start processes (permission model); `--run-procs` processes and threads, counted inside the run's own user namespace (`prlimit --nproc` after `unshare`, Linux 5.14+); `prlimit` file size (1 MB) and open files. Without user namespaces (Docker's default seccomp profile) the container's `pids_limit` caps them instead |
| Abuse | the same rate limit and queue as compiles; `--max-stdin` |

**Compiling** runs `phpn build main.php --target web -O1 -o out/main.js` as a separate process for each request:

| Threat | Defence |
|---|---|
| Reading server files at compile time (`require '/etc/passwd'`, `include` of a guessed path) | PHP `open_basedir`: the compiler can open only phpn itself, the job directory, the jobs' cache (`--cache`: runtime objects and wasm libraries, nothing private), the emscripten SDK and the DejaVu fonts. The user's own `~/.cache/phpn` (which can hold signing keys) is not readable: the wasm libraries are copied out of it |
| Running code at compile time | phpn does not run the program while compiling (no `eval`, no build scripts or compile-time hooks); it parses, type-checks and generates C. Nothing from the request becomes a command-line argument: the source is always `main.php` |
| A slow or endless compile, huge memory | `timeout -s KILL` on the whole process group (`--timeout`), `prlimit` CPU time and address space (`--memory`), at most `--concurrency` jobs at once, a queue that answers 503 after `--queue-wait` |
| Too many processes | `--procs` processes and threads per compile, counted inside the job's user namespace, so the service's own processes do not count against it (the container's `pids_limit` without namespaces) |
| Filling the disk | `prlimit --fsize` 64 MB per file, `--max-source`, a limit on the output size (32 MB), each job directory is deleted when the request ends, the compile cache and the snippet store have size limits |
| Network access from the compiler | with user namespaces (`unshare --user --net`) the compiler has no network interface at all; `--network require` refuses to start without them |
| Leaking secrets from the environment | the compiler and the runner get a fresh environment (`PATH`, `HOME`/`TMPDIR` in the job directory, the cache and SDK paths); under php-fpm the pool gets only the service's own variables (`clear_env`); error messages have the server's paths removed |
| Writing into shared state | jobs write only to their own directory and emscripten's link cache (a per-service copy whose system libraries are a read-only link to the SDK) |
| Abuse and floods | `--rate` jobs per client per minute (`Retry-After`), a separate budget for shares, `--max-source`, the queue limit, Caddy's request size limit; see [Rate limits and abuse](#rate-limits-and-abuse) |

### Rate limits and abuse

- **Per client.** `--rate` counts compiles and runs per client address and minute (a sliding window); compiles
  served from the cache are free, shares have their own budget (`PHPN_PLAY_SHARE_RATE`, 30). An IPv6 client is
  counted by its /64 network, because one subscriber usually gets a whole /64 and could otherwise use a fresh
  address for every request.
- **Behind a proxy** (`--trust-proxy`, set by the compose file and fly.toml) the client is read from
  `X-Forwarded-For` from the right: the private and loopback entries there are the service's own proxies (Caddy,
  Fly's edge), and the first other address is the client. Addresses a client puts into the header itself stand
  further left and are never used, so a forged header buys no new budget. Without a proxy in front (the peer is a
  public address) the header is ignored. Never set `--trust-proxy` on a service the internet reaches directly
  *and* through private addresses.
- **Globally.** `--concurrency` jobs run at once and the rest wait at most `--queue-wait` seconds (then 503 with
  `Retry-After`): a flood from many addresses makes the service slow, not the host unstable. The compile cache
  and the snippet store have fixed sizes.
- **What is left.** Someone with many addresses (a botnet, a large IPv6 allocation) can keep the queue full; put
  the service behind a CDN or WAF with its own limits if that happens, lower `--rate`, or turn server runs off
  (`--run` is the most expensive endpoint: a compile plus up to `--run-timeout` seconds). The service logs a
  hash of the client address with every request, so floods can be seen in the logs without storing addresses.

What it does **not** do: it is not a container or VM by itself. A bug in phpn, emscripten, clang or V8 that a
crafted source can exploit would run with the service user's rights inside those limits — so deploy it as in
[Deploying the playground](../deploy/playground.md): as an unprivileged user in a read-only container without
secrets, on a network without a route out, behind a reverse proxy with TLS. `phpn playground --check` prints what
the host offers. For a stronger wall, run the container with gVisor (`docker run --runtime=runsc`).
