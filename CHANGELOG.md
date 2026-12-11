# Changelog

All notable changes to phpn are documented in this file. The format is based on
[Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and phpn follows [Semantic Versioning](https://semver.org/)
(before 1.0, a minor version may change behaviour).

## [Unreleased]

### Changed

- Fibers can recurse and suspend much deeper. Web target (ASYNCIFY): a fiber switch unwinds the wasm locals into a
  scratch buffer sized for the stack beforehand, and a suspended fiber or generator keeps them in a buffer of their
  own size, instead of two fixed 256 KB (fiber) / 64 KB (generator) buffers; the GC's register scan uses the same
  scratch buffer instead of `emscripten_scan_registers` and its 64 KB. A fiber that collected garbage at depth used
  to abort at about 1100 PHP calls; it now goes as deep as its stack and the JavaScript engine's stack allow (about
  4300 with the default 1 MB, about 7000 with a larger `fiber.stack_size` in node's default engine stack, 28000 with
  `node --stack-size=4000`). Chains of `yield from` generators no longer abort past about 1600 (now bounded by
  memory: about 7000). Native targets: a fiber's stack is 8 MB of reserved address space (was 1 MB from the GC heap,
  which crashed at about 9300 calls; now about 72000 calls, then a catchable `Error`), mapped when the fiber starts
  and given back (to a pool of 8, else unmapped) when it finishes or is collected: making a fiber is about 4x faster
  natively and 6x on the web.
- `fiber.stack_size` ini setting (as in PHP): the size of a fiber's stack, set at build time
  (`phpn build -d fiber.stack_size=16M`) or with `ini_set()` before the fiber starts; default 8 MB on native
  targets, 1 MB on the web.

### Fixed

- Recursion that uses up the stack of a fiber or a generator throws a catchable `Error` ("Maximum call stack size
  of N bytes reached. Infinite recursion?", as PHP does in a fiber) instead of crashing (native) or overwriting
  memory (web); the fiber or generator goes on.
- Web: fibers dropped while suspended were never collected (their saved wasm locals were scanned as GC roots), so
  a program that abandoned suspended fibers ran out of memory.

## [0.1.0] - 2026-12-09

The first release. `phpn --version` prints `phpn 0.1.0 (PHP 8.6.0)`: the phpn release, then the PHP version that
compiled programs report.

### Added

#### Compiler

- Ahead-of-time compiler from PHP to C to a native binary; no PHP interpreter at run time. The compiler itself runs on
  PHP 8.1+ and needs GCC or Clang (plus the NDK, mingw-w64, emcc or Xcode for the other targets).
- Type inference: `int`/`float` locals and parameters compile to `int64_t`/`double`; compile errors with line and
  column before anything runs (`phpn check`, also as JSON for editors).
- Commands: `build`, `run`, `check`, `dev` (hot reload, `-O0` program code), `test`, `doctor` (checks the toolchains of
  each target), `profile` (sampling profiler with flame graphs), `lsp` and `dap` (language server and gdb-based debug
  adapter; VS Code extension in `editors/vscode`).

#### PHP compatibility

- Targets PHP 8.6: built programs report `PHP_VERSION` `8.6.0` and `PHP_VERSION_ID` `80600`.
- Language features through 8.6: enums, readonly, match, named arguments, first-class callables, property hooks and
  asymmetric visibility (8.4), the pipe operator, clone-with and `#[\NoDiscard]` (8.5), partial function application
  (8.6), generators, fibers, closures, traits, namespaces, references (including array element references),
  exceptions, `$$var` and `goto`. Lazy objects are not supported.
- Standard library: strings, arrays, math, JSON, PCRE (`preg_*` via PCRE2), DateTime and time zones, serialize,
  output buffering, streams and files, sockets, processes, bcmath, `Random\Randomizer`, ext/uri, and intl
  (NumberFormatter, IntlDateFormatter, MessageFormatter, Collator, Normalizer, Transliterator, IntlBreakIterator,
  Spoofchecker, IntlChar) from generated tables, without ICU.
- Differential test suite: each `tests/cases/*.php` program runs under PHP 8.6 and under phpn and the outputs are
  compared, on every target.
- `eval()` and dynamic `include`: paths and code known at build time are compiled in; an optional run-time interpreter
  (bytecode VM) handles code that exists only at run time. Twig templates and Carbon translations work.

#### Targets

- Linux x86_64 (ELF), macOS (Mach-O, `.app` and `.dmg`), Windows x64 (static `.exe` via mingw-w64, Inno
  Setup script).
- Android ARM64 and x86_64: APK and AAB with release signing, icons, permissions and versions; static binaries; hot
  reload on a device or emulator.
- iOS (experimental): `phpn ios` exports an Xcode project (XcodeGen), built and signed on a Mac.
- Web: WebAssembly via Emscripten, `.html` + `.js` + `.wasm`, canvas UI, IndexedDB storage, installable PWA with an
  offline service worker; `phpn serve-web` with live reload; ASYNCIFY only when the program can block, optional JSPI.

#### UI toolkit

- Screens written as `.tpl` templates (`views/`) with stores, state, routing, forms, gestures, animations, dialogs,
  bottom sheets, tabs, virtual lists, images, date pickers, maps, and native platform views (`{webview}`, `{video}`).
- Backends: X11/cairo (Linux), Win32 and WebView2 (Windows), Cocoa and MapKit (macOS/iOS), Android, canvas (web), and a
  headless renderer for tests.
- Stylesheets (`styles.php`) with classes, states, breakpoints, dark mode and utility classes; themes; i18n;
  right-to-left layouts; accessibility labels; text input with IME support; notifications.

#### Server and data

- `Phpn\Server`: event-loop HTTP server with keep-alive, multi-process workers, WebSocket, routing with named routes,
  middleware groups, throttling, `routes/web.php` and `routes/api.php`, `config/` with `.env`.
- PDO for SQLite, PostgreSQL and MySQL; `Phpn\Model` ORM with relations (including through and polymorphic),
  eager loading, scopes, soft deletes, timestamps, pagination, collections, API resources, factories and seeders;
  schema builder and migrations (`phpn migrate`, `migrate:rollback`, `migrate:status`, `migrate:fresh`, `db:seed`).
- Auth (bcrypt, sessions, CSRF, tokens, OAuth, two-factor), mail, queued jobs and a scheduler, push notifications,
  real-time broadcasting (Pusher-protocol server, Echo clients).
- HTTP client (`http()`, also async), HTTPS through mbedTLS, WebSocket client, offline request queue and sync.
- Scaffolding: `phpn new` with templates (blank, blog, chat, crud, api), `make:*` generators, `make:crud`,
  `route:list`.

#### Packages

- Composer-compatible package manager: `phpn add`, `remove`, `install`, `update`, `outdated` with Packagist, Composer
  and VCS repositories, a lock file, and PSR-4 autoloading compiled ahead of time.

#### Runtime

- Garbage collector: stop-the-world marking with parallel marker threads, an incremental mode with a page-protection
  write barrier (`PHPN_GC=incremental`) and a generational mode; `PHPN_GC_STRESS` and statistics for testing.
- Binary size: a hello world is about 227 KB on x86-64 Linux (dead builtins dropped with `--gc-sections`, stripped by
  default; `"functions": "all"` keeps every builtin callable by name).
- Performance: faster than the PHP 8.6 CLI on most of `bench/` (for example fib 4.6x, mandelbrot 4.9x, binary_trees
  3.1x natively); see `docs/internals/performance.md`.

#### Release and deployment

- `phpn package` (Linux `.desktop`/AppDir, Windows Inno Setup, macOS `.dmg`), server deployment (`phpn deploy:docker`,
  `deploy:systemd`, `deploy:fly`, `phpn deploy` over SSH), signed automatic updates (`Phpn\Update`, `phpn release:feed`).
- A self-hostable playground service and a documentation site with an examples gallery.
- Release archives `phpn-0.1.0.tar.gz` and `phpn-0.1.0.zip` with the toolchain, and `SHA256SUMS`
  (see `docs/install.md`).

[0.1.0]: https://github.com/abbosjon-dev/phpn/releases/tag/v0.1.0
