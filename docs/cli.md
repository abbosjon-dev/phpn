# Commands (CLI)

| Command | Purpose |
|---|---|
| `phpn new` | On a terminal: asks for the directory, template, languages, Docker and target platforms → [`phpn new`](#phpn-new) |
| `phpn new <name>` | New project: `main.php`, `server.php`, `routes/`, `config/`, `app/`, `views/`, `lang/`, `.env.example`, `.env` with a new `APP_KEY` → [Project](project.md) |
| `phpn new <name> --template <t>` | Start from a template: `blank`, `blog`, `blog-reader`, `api`, `chat`, `crud` → [Templates](#templates) |
| `phpn new blog <dir> [--name "My blog"] [--lang en,uz] [--no-docker]` | The blog in one native binary (the same as `--template blog`): posts, admin login and editor, SQLite, layout templates, `lang/en.json` + `lang/uz.json`, `Dockerfile`, `README.md`, `tests/BlogTest.php`; `phpn build && ./<dir>` runs it → [Your first blog](tutorials/first-blog.md) |
| `phpn new --list` | The templates, with a one-line description each |
| `phpn new --help` | The options of `phpn new` |
| `phpn make:crud <Model> field:type ...` | Migration, model, factory, controller, API routes, list and form pages, test (types: `string`, `email`, `text`, `integer`, `decimal`, `boolean`, `date`; `?` = nullable) → [Admin panel](tutorials/crud.md) |
| `phpn make:page <Name>` | `views/pages/Name.tpl` |
| `phpn make:component <Name>` | `views/components/Name.tpl` |
| `phpn make:view <Name>` | `views/web/Name.tpl` (HTML) |
| `phpn make:store <Name>` | `app/Stores/Name.php` |
| `phpn make:controller <Name>` | `app/Controllers/Name.php` (`Admin/User` — nested namespace) |
| `phpn make:model <Name>` | `app/Models/Name.php` (`Phpn\Model`) → [Database](server/database.md#models) |
| `phpn make:request <Name>` | `app/Http/Requests/Name.php` (`Phpn\FormRequest`) → [Form requests](server/server.md#form-requests) |
| `phpn make:middleware <Name>` | `app/Http/Middleware/Name.php` (a static `handle()` around the request) → [Middleware](server/routing.md#middleware) |
| `phpn route:list [dir\|server.php] [--json] [--method=GET] [--name=x] [--path=x]` | Every route of the server: method, URI, name, controller, middleware → [Routing](server/routing.md#phpn-routelist) |
| `phpn make:migration <name>` | `database/migrations/<date>_<name>.php` → [Migrations](server/database.md#migrations) |
| `phpn migrate [dir] [--db path] [--step]` | Run pending migrations of the project as one batch (`--step`: one batch each) → [Migration commands](server/database.md#commands) |
| `phpn migrate:rollback [dir] [--db path] [--step=N]` | Undo the last batch of migrations (`--step=N`: the last N migrations) |
| `phpn migrate:reset [dir] [--db path]` | Undo every migration (calls each `down()`, newest first) |
| `phpn migrate:refresh [dir] [--db path] [--seed]` | `migrate:reset`, then `migrate` (`--seed`: then `DatabaseSeeder`) |
| `phpn migrate:status [dir] [--db path]` | List migrations with their batch: Ran / Pending |
| `phpn migrate:fresh [dir] [--db path] [--seed]` | Drop every table and run all migrations again (`--seed`: then `DatabaseSeeder`) |
| `phpn migrate --seed [--seeder X]` | Migrate, then run the seeders → [Seeders](server/database.md#seeders) |
| `phpn db:seed [dir] [--class X] [--db path]` | Run `database/seeders/DatabaseSeeder.php` (or `--class=UserSeeder`) |
| `phpn make:factory <Name>` | `database/factories/NameFactory.php` (`Post::factory()->count(3)->create()`) → [Factories](server/database.md#factories) |
| `phpn make:seeder <Name>` | `database/seeders/NameSeeder.php` |
| `phpn queue:work [--once] [--queue=a,b] [--sleep=3] [--stop-when-empty] [--max-jobs=N] [--max-time=S]` | Run queued jobs (`Queue::use('database')` in `server.php`) → [Background jobs](server/queue-jobs.md) |
| `phpn queue:failed` | List failed jobs |
| `phpn queue:retry <id\|all>` / `queue:forget <id\|all>` | Put failed jobs back on their queue / delete them |
| `phpn queue:clear [--queue=x]` | Delete the waiting jobs of a queue |
| `phpn schedule:run` | Run the scheduled tasks due now (from the system cron, every minute) → [Scheduler](server/scheduler.md) |
| `phpn key:generate [--show] [--force] [--rotate] [--env FILE]` | Write a new application key (`APP_KEY=base64:…`) into the project's `.env` (an existing key is kept; `--rotate` moves it to `APP_PREVIOUS_KEYS`, `--force` replaces it; `--show` only prints a key) → [Encryption](server/security.md#the-application-key) |
| `phpn schedule:work` / `schedule:list` | Run the scheduler every minute in the foreground / list tasks and their next run |
| `phpn run [file.php] [args]` | Compile and run (defaults to `main.php`) |
| `phpn build [file.php] -o <name>` | Build a binary (`--target web` → `.html` + `.js` + `.wasm`, see [Web](platforms/web.md)) |
| `phpn dev [-O1] [file.php]` | Rebuild on file change and restart while keeping state (`-O0` by default) → [Hot reload](tools/hot-reload.md) |
| `phpn dev --target android [file.php] [--port 8100] [--lan] [--reinstall]` | Android: install a dev APK (adb), swap new builds into the running app while keeping state → [Hot reload](tools/hot-reload.md#android-phpn-dev-target-android) |
| `phpn serve-web [dir] [--port 8000] [-o dist]` | Build for the browser, serve on localhost, rebuild and reload the page on change → [Hot reload](tools/hot-reload.md#browser-phpn-serve-web) |
| `phpn playground [--port 8090] [--rate N] [--origin URL] [--run]` | Playground service: PHP source in, `.js` + `.wasm` out; share links; with `--run` console programs run on the server (sandboxed, rate-limited, cached) → [Playground service](tools/playground.md) |
| `phpn test [filter]` | Compile and run the project's `tests/*Test.php` → [Testing](tools/testing.md#project-tests-phpn-test) |
| `phpn apk <file> -o app.apk` | Signed Android APK |
| `phpn aab <file> -o app.aab [--release]` | App Bundle for Google Play (`--release`: upload key and versions from `phpn.json` required) → [App stores](deploy/stores.md#google-play-android-app-bundle) |
| `phpn android:keystore [release.jks]` | Create an upload key with `keytool` (password from `PHPN_KS_PASS`) |
| `phpn ios <file> -o Dir [--release]` | Xcode project for iOS (experimental, built on a Mac; `--release`: `exportOptions.plist` + `archive.sh`) → [iOS](platforms/ios.md#options), [App stores](deploy/stores.md#apple-app-store-and-testflight-ios) |
| `phpn package [file] --target linux\|windows\|macos` | Desktop packages: tar.gz/AppImage, zip + Inno Setup script, `.app` + `.dmg` → [Desktop packages](deploy/stores.md#desktop-packages) |
| `phpn deploy:docker [server.php]` | `Dockerfile` (static scratch or distroless image) and `.dockerignore` → [Server deploy](deploy/server.md#docker) |
| `phpn deploy:systemd [server.php]` | systemd service and socket units, env file, `install.sh` → [systemd](deploy/server.md#systemd-your-own-server) |
| `phpn deploy:fly [server.php]` | `fly.toml` (and a `Dockerfile`) → [Fly.io](deploy/server.md#flyio) |
| `phpn deploy:playground [-o DIR] [--domain D] [--origin URL] [--run]` | the playground service for a server: `docker-compose.yml` + `Caddyfile` (TLS), `.env`, `fly.toml` → [Deploying the playground](deploy/playground.md) |
| `phpn deploy:playground --fly [--app NAME] [--region fra] [--deploy] [--dry-run]` | Fly.io: `fly.toml` only; with `--deploy` it creates the app and its volume when missing, runs `flyctl deploy` and checks `/api/health` → [Deploy to Fly.io](deploy/playground.md#deploy-to-flyio) |
| `phpn deploy user@host [server.php] [--dry-run]` | Build, upload over SSH to `releases/<time>`, migrate, switch `current`, reload, health check with rollback → [phpn deploy](deploy/server.md#phpn-deploy-userhost) |
| `phpn release:keygen` | Ed25519 key pair for update feeds → [Updates](deploy/updates.md) |
| `phpn push:vapid` | VAPID key pair for Web Push (`Push::vapid()`, `push_subscribe()`) → [Push](server/push.md#web-push) |
| `phpn release:feed <files> --version X [--key k] [--base-url u]` | Signed update feed (`feed.json`) for `Phpn\Update` → [Updates](deploy/updates.md#publishing-a-release) |
| `phpn check <file> [--format=json]` | Check only (JSON output for editors) |
| `phpn lsp` | Language server over stdio (LSP 3.17) for `.php` and `.tpl`: diagnostics, hover, definition, completion, symbols, rename → [Language server](tools/lsp.md) |
| `phpn debug [file.php] [-o out] [--build-only] [--lldb] [args]` | Build with `-g` and `#line` mapping and start gdb with phpn's pretty-printers → [Debugging](tools/debugging.md) |
| `phpn dap` | Debug Adapter Protocol server over stdio (drives gdb), for VS Code and other DAP clients → [Debugging](tools/debugging.md#vs-code) |
| `phpn profile [file.php] [-o prefix] [--hz N] [--top N] [-- args]` | Sampling profiler: folded stacks, flame graph HTML and a top-N table → [Profiling](tools/profiling.md) |
| `phpn doctor [--target T] [--json] [--network]` | Check toolchains, SDKs and prebuilt libraries, with the command that fixes each problem → [Doctor](tools/profiling.md#phpn-doctor) |
| `phpn emit-c <file>` | Print the generated C code |
| `phpn emit-php <template.tpl>` | Show the PHP a template compiles to |
| `phpn init [name]` | Create `phpn.json` |
| `phpn add <vendor/pkg[:constraint]>... [--dev]` | Add dependencies from Packagist or your `repositories`, update `phpn.json` and `phpn.lock`, install into `vendor/` → [Packages](tools/packages.md) |
| `phpn remove <vendor/pkg>...` | Remove dependencies (and packages nothing needs any more) |
| `phpn update [vendor/pkg...] [--no-dev]` | Newest versions the constraints allow — all, or only the named packages (wildcards: `acme/*`) |
| `phpn install [--no-dev]` | Install exactly what `phpn.lock` says (resolves first when there is no lock or `phpn.json` changed) |
| `phpn outdated [--direct]` | Locked packages that have newer versions |
| `phpn --version` | The phpn release and the PHP version built programs report: `phpn 0.1.0 (PHP 8.6.0)` |

## `phpn new`

```bash
phpn new                                   # on a terminal: asks (see below)
phpn new my-app                            # blank: an app (main.php) and a server (server.php)
phpn new my-api --template api             # any template: phpn new --list
phpn new blog my-blog                      # the blog in one native binary (= --template blog)
phpn new my-app --lang uz --docker --platform native,web,android
```

### Templates

`phpn new --list` prints them with the description from each `templates/<name>/template.json`:

| Template | What it makes | Tutorial |
|---|---|---|
| `blank` (default) | An app and a server: a counter page, a hello API, `lang/en.json` + `lang/uz.json`, a test | [Project](project.md) |
| `blog` | A blog in one native binary: posts, admin login and editor, SQLite, en/uz, `Dockerfile`; `phpn build && ./<dir>` | [Your first blog](tutorials/first-blog.md) |
| `blog-reader` | A blog with a reader app: server-rendered HTML (Markdown posts, tags, comments, admin, pagination, RSS), a JSON API and a native reader app (desktop, web, Android) | [Blog with a reader app](tutorials/blog.md) |
| `api` | A JSON-only server: resources, form request validation, token auth, tests | |
| `chat` | Real-time rooms over the Pusher-protocol WebSocket, a browser page and a chat app | [Chat](tutorials/chat.md) |
| `crud` | An admin app over a JSON API; `phpn make:crud` adds resources | [Admin panel](tutorials/crud.md) |

!!! note "Renamed templates"

    `blog` used to be the framework-style blog with a reader app; that one is now `blog-reader`, and `blog` is
    the starter that `phpn new blog <dir>` makes (it was also called `blog-starter`, which still works). Using
    `--template blog` or `--template blog-starter` prints a one-line note about this on stderr.

### Options

| Option | |
|---|---|
| `-t`, `--template <t>` | The template (default `blank`) |
| `--lang en,uz` | The languages to keep (`lang/*.json`; templates that have translations: `blank`, `blog`); the first is the blog's default language |
| `--docker` / `--no-docker` | A `Dockerfile` and `.dockerignore`. The blog has its own (on by default); for the other templates `--docker` writes the one [`phpn deploy:docker`](deploy/server.md) makes (Debian base, `server.php`) |
| `--platform native,web,...` | Adds the build commands for these platforms to the next steps (`native`, `windows`, `web`, `android`, `ios`; each template lists the ones it supports in `template.json`; the blog: `native`, `android`; `api`: `native`, `windows`) |
| `--name "My blog"` | The blog's site title (default: from the directory name) |
| `-i`, `--interactive` | Ask even when stdin is not a terminal (answers can be piped in) |
| `-n`, `--no-interaction` | Never ask: a missing directory is an error |

### Interactive mode

When `phpn new` runs on a terminal (stdin and stdout) without a directory — `phpn new`, `phpn new --template chat`,
or `phpn new blog` — it asks for what the command line did not give, then shows a summary and asks before creating
anything:

```
$ phpn new
Create a new phpn project. Press Enter to keep the default in [brackets].
Project directory [my-app]: shop

Templates:
   1) blank        App + server starter: a counter page, a hello API, en/uz texts and a test
   2) blog         Blog in one native binary (the default blog; phpn new blog <dir>): ...
   ...
Template (number or name) [blank]: 6
Add a Dockerfile (container image of the server)? [y/N]: y

Target platforms:
   1) native    this computer (a native binary)
   2) windows   Windows (x64 .exe, cross-compiled)
   3) web       the browser (WebAssembly)
   4) android   Android
   5) ios       iOS (an Xcode project; builds on a Mac)
Platforms (numbers or names, comma-separated) [native]: 1,3,4

  directory  shop
  template   crud
  docker     yes
  platforms  native,web,android
Create the project? [Y/n]:
```

Templates with translations also ask for the languages (`en,uz`). Choices are numbers or names; Enter keeps the
default; a wrong answer is asked again. The prompts read plain lines from stdin, so they work in any console,
Windows included. Nothing is asked when stdin is not a terminal (pipes, scripts), when `CI` is set, or with
`--no-interaction`: then `phpn new` without a directory fails as before. `--interactive` asks anyway, which lets a
script pipe the answers in:

```bash
printf 'shop\ncrud\ny\n1,3\n\n' | phpn new --interactive
```

## `build` / `run` options

| Option | Values |
|---|---|
| `--target` | `native` (default), `android-arm64`, `android-x86_64`, `windows-x64`, `web` |
| `--ui` | `x11`, `headless`, `win32`, `cocoa`, `web` |
| `-O0` … `-O3`, `-Os`, `-Oz` | C optimization level (default `-O2`; `--target web`: `-O3`, put `-Oz` after `--target web` for the smallest `.wasm`) |
| `--cc` | C compiler |
| `-v` | Print executed commands |
| `-d name=value` | ini setting the program starts with (`ini_set()` can change it, as in PHP): `zend.assertions` (`-1` compiles `assert()` out), `zend.exception_ignore_args`, `zend.exception_string_param_max_len`, `precision`, `serialize_precision` (`run` takes it before the file) |

`run --target android-arm64` runs the binary through qemu-aarch64, `run --target android-x86_64` directly (a static binary), `run --target windows-x64` through wine.

## `apk` / `aab` options

| Option | Example |
|---|---|
| `--name` | `"Tasks"` |
| `--package` | `com.example.tasks` |
| `--icon` | `icon.png` |
| `--version-code`, `--version-name` | `3`, `1.2` |
| `--permission` | `CAMERA` (repeatable) |
| `--target` | `android-x86_64` (default `android-arm64`): the APK's ABI |
| `--keystore`, `--alias` | `release.jks`, `upload` (passwords: `PHPN_KS_PASS`, `PHPN_KEY_PASS`; keystore also `PHPN_KEYSTORE`) |
| `--release` | store build: requires a keystore and your own package; versions from `phpn.json` (`version`, `build`) |
| `--target-sdk` | `35` (default 34; also `android.targetSdk` in `phpn.json`) |

## `deploy` options

| Option | Commands | Meaning |
|---|---|---|
| `--force` | `deploy:*`, `package` | overwrite existing files |
| `--port` | `deploy:*` | listening port (default 8080) |
| `--base auto\|static\|debian`, `--ref main` | `deploy:docker` | runtime image kind, phpn git ref fetched in the image |
| `--dir`, `--user`, `--no-socket`, `-o` | `deploy:systemd` | install directory, service user, no socket unit, output directory |
| `--app`, `--region` | `deploy:fly` | Fly app name and primary region |
| `--dir`, `--service`, `--keep`, `--bin`, `--restart cmd`, `--no-restart`, `--no-migrate`, `--no-health`, `--dry-run` | `deploy` | see [phpn deploy](deploy/server.md#phpn-deploy-userhost); `PHPN_SSH`, `PHPN_SCP` replace `ssh`/`scp` |

## Environment variables

| Variable | Purpose |
|---|---|
| `CC`, `CFLAGS` | C compiler and flags |
| `PHPN_CACHE` | Runtime cache (default `~/.cache/phpn`) |
| `PHPN_KEEP_C=1` | Keep the generated `.c` file |
| `PHPN_STRIP=0` | Keep the symbol table in the binary (`--debug` keeps it too; by default native builds are stripped) → [Binary size](internals/performance.md#binary-size) |
| `PHPN_ALL_FUNCTIONS=1` | Link every builtin function into the binary, as phpn.json `"functions": "all"` does → [Binary size](internals/performance.md#binary-size) |
| `PHPN_PACKAGES_CACHE` | Package downloads and metadata (default `~/.cache/phpn/packages`) → [Packages](tools/packages.md#cache-and-offline-use) |
| `PHPN_OFFLINE=1` | Package commands use only the cache |
| `GITHUB_TOKEN` | Sent to `api.github.com` for package downloads (higher rate limits) |
| `PHPN_TLS=mbedtls` | Use mbedTLS instead of curl on native → [TLS](network/tls.md) |
| `PHPN_CA_FILE` | CA certificates file |
| `PHPN_GC_STRESS=N`, `PHPN_GC_DEBUG=1` | GC stress mode / statistics |
| `PHPN_GC_STATS=1` | Print one GC summary line at exit (runs, total, max, p50 and p99 pause, live and peak heap) → [Profiling](tools/profiling.md#gc-statistics) |
| `PHPN_GC_GROWTH=N`, `PHPN_GC_HUGE=0` | Fixed heap growth between collections (percent of the surviving heap; default adaptive, 100–150); no transparent huge pages for the heap → [Runtime](internals/runtime.md#memory) |
| `PHPN_GC_THREADS=N` | Threads that mark big heaps (default: one per idle CPU, at most 8; 1 = no helper threads) |
| `PHPN_GC=incremental` / `stw` / `auto` | Collector mode: incremental marking (short pauses, write barrier by page protection; native targets), stop-the-world, or `auto` (default: stop-the-world that becomes generational on Linux while minor collections pay off; phpn.json `"gc"` sets the default of a build) → [Runtime](internals/runtime.md#default-mode-generational-when-it-pays-off) |
| `PHPN_GC=generational` / `generational+incremental` | Generational collection: minor collections of the young blocks, major ones stop-the-world or incremental (native targets; the web target ignores it) → [Runtime](internals/runtime.md#generational-mode) |
| `PHPN_GC_NURSERY=bytes`, `PHPN_GC_ADAPT=0`, `PHPN_GC_AUTO_MIN=bytes` | Generational: allocation between minor collections (4 MB); keep minor collections even when they do not pay off; the live heap from which the default mode becomes generational (64 MB) |
| `PHPN_GC_STEP`, `PHPN_GC_PAUSE`, `PHPN_GC_THRESHOLD` | Incremental pacing: allocation between steps, target pause, minimum allocation between collections → [Runtime](internals/runtime.md#incremental-mode) |
| `PHPN_PROFILE=out.folded` | Any phpn binary: sample PHP stacks with `SIGPROF` and write folded stacks (and `out.folded.lines`) at exit; costs nothing when unset → [Profiling](tools/profiling.md#phpn_profile-any-binary) |
| `PHPN_PROFILE_HZ=N` | Sampling rate for `PHPN_PROFILE` (default 997) |
| `PHPN_UI_SCALE`, `PHPN_UI_SCRIPT`, `PHPN_UI_FONT` | UI scale, headless script, font |
| `PHPN_COLOR=1`, `NO_COLOR` | Colored error output |
| `PORT`, `PHPN_DB`, `PHPN_WORKERS` | Server port, database and worker count at run time → [Server deploy](deploy/server.md#environment) |
| `APP_KEY`, `APP_PREVIOUS_KEYS` | The application key (sessions, signed cookies and URLs, `Phpn\Crypt`) and the keys it replaced, at run time → [Encryption](server/security.md) |
| `PHPN_CRYPTO_SOFT=1` | Use the portable AES code even where the CPU has AES-NI (tests) |
| `PHPN_SSH`, `PHPN_SCP` | Commands used by `phpn deploy` (`ssh -p 2222 -i key`) |
| `PHPN_UPDATE_KEY` | Secret key for `release:feed` (instead of `--key`) |
