# Commands (CLI)

| Command | Purpose |
|---|---|
| `phpn new <name>` | New project: `main.php`, `server.php`, `app/`, `views/`, `lang/` → [Project](project.md) |
| `phpn new <name> --template <t>` | Start from a template: `blank`, `blog`, `chat`, `crud`, `api` → [Tutorials](tutorials/blog.md) |
| `phpn new --list` | List the templates |
| `phpn make:crud <Model> field:type ...` | Migration, model, factory, controller, API routes, list and form pages, test (types: `string`, `email`, `text`, `integer`, `decimal`, `boolean`, `date`; `?` = nullable) → [Admin panel](tutorials/crud.md) |
| `phpn make:page <Name>` | `views/pages/Name.tpl` |
| `phpn make:component <Name>` | `views/components/Name.tpl` |
| `phpn make:view <Name>` | `views/web/Name.tpl` (HTML) |
| `phpn make:store <Name>` | `app/Stores/Name.php` |
| `phpn make:controller <Name>` | `app/Controllers/Name.php` (`Admin/User` — nested namespace) |
| `phpn make:model <Name>` | `app/Models/Name.php` (`Phpn\Model`) → [Database](server/database.md#models) |
| `phpn make:request <Name>` | `app/Http/Requests/Name.php` (`Phpn\FormRequest`) → [Form requests](server/server.md#form-requests) |
| `phpn make:migration <name>` | `database/migrations/<date>_<name>.php` → [Migrations](server/database.md#migrations) |
| `phpn migrate [dir] [--db path]` | Run pending migrations of the project → [Migration commands](server/database.md#commands) |
| `phpn migrate:rollback [dir] [--db path]` | Undo the last batch of migrations |
| `phpn migrate:status [dir] [--db path]` | List migrations with their batch: Ran / Pending |
| `phpn migrate:fresh [dir] [--db path] [--seed]` | Drop every table and run all migrations again (`--seed`: then `DatabaseSeeder`) |
| `phpn migrate --seed [--seeder X]` | Migrate, then run the seeders → [Seeders](server/database.md#seeders) |
| `phpn db:seed [dir] [--class X] [--db path]` | Run `database/seeders/DatabaseSeeder.php` (or `--class=UserSeeder`) |
| `phpn make:factory <Name>` | `database/factories/NameFactory.php` (`Post::factory()->count(3)->create()`) → [Factories](server/database.md#factories) |
| `phpn make:seeder <Name>` | `database/seeders/NameSeeder.php` |
| `phpn run [file.php] [args]` | Compile and run (defaults to `main.php`) |
| `phpn build [file.php] -o <name>` | Build a binary (`--target web` → `.html` + `.js` + `.wasm`, see [Web](platforms/web.md)) |
| `phpn dev [-O1] [file.php]` | Rebuild on file change and restart while keeping state (`-O0` by default) → [Hot reload](tools/hot-reload.md) |
| `phpn dev --target android [file.php] [--port 8100] [--lan] [--reinstall]` | Android: install a dev APK (adb), swap new builds into the running app while keeping state → [Hot reload](tools/hot-reload.md#android-phpn-dev-target-android) |
| `phpn serve-web [dir] [--port 8000] [-o dist]` | Build for the browser, serve on localhost, rebuild and reload the page on change → [Hot reload](tools/hot-reload.md#browser-phpn-serve-web) |
| `phpn test [filter]` | Compile and run the project's `tests/*Test.php` → [Testing](tools/testing.md#project-tests-phpn-test) |
| `phpn apk <file> -o app.apk` | Signed Android APK |
| `phpn aab <file> -o app.aab` | App Bundle for Google Play |
| `phpn ios <file> -o Dir` | Xcode project for iOS (experimental, built on a Mac) → [iOS](platforms/ios.md#options) |
| `phpn check <file> [--format=json]` | Check only (JSON output for editors) |
| `phpn emit-c <file>` | Print the generated C code |
| `phpn emit-php <template.tpl>` | Show the PHP a template compiles to |
| `phpn init [name]` | Create `phpn.json` |
| `phpn install` | Install dependencies into `vendor/` |

## `build` / `run` options

| Option | Values |
|---|---|
| `--target` | `native` (default), `android-arm64`, `android-x86_64`, `windows-x64`, `web` |
| `--ui` | `x11`, `headless`, `win32`, `cocoa`, `web` |
| `-O0` … `-O3`, `-Os`, `-Oz` | C optimization level (default `-O2`; `--target web`: `-O3`, put `-Oz` after `--target web` for the smallest `.wasm`) |
| `--cc` | C compiler |
| `-v` | Print executed commands |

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
| `--keystore`, `--alias` | `release.jks`, `upload` (passwords: `PHPN_KS_PASS`, `PHPN_KEY_PASS`) |

## Environment variables

| Variable | Purpose |
|---|---|
| `CC`, `CFLAGS` | C compiler and flags |
| `PHPN_CACHE` | Runtime cache (default `~/.cache/phpn`) |
| `PHPN_KEEP_C=1` | Keep the generated `.c` file |
| `PHPN_TLS=mbedtls` | Use mbedTLS instead of curl on native → [TLS](network/tls.md) |
| `PHPN_CA_FILE` | CA certificates file |
| `PHPN_GC_STRESS=N`, `PHPN_GC_DEBUG=1` | GC stress mode / statistics |
| `PHPN_UI_SCALE`, `PHPN_UI_SCRIPT`, `PHPN_UI_FONT` | UI scale, headless script, font |
| `PHPN_COLOR=1`, `NO_COLOR` | Colored error output |
