# Modules

A module is linked automatically depending on what the source uses (`Driver::MODULES`): unused libraries do not end up in the binary.

| Module | Detected by | Provides | C / library |
|---|---|---|---|
| `ui` | `Phpn\Ui` | widgets, backends | `ui_*.c` |
| `view` | `.tpl`, `extends Store` | declarative UI | — |
| `tpl` | template modifiers | `ago`, `money`, … | — |
| `intl`, `intl_text`, `intl_coll`, `intl_translit`, `intl_base` | `NumberFormatter`, `Collator`, `Normalizer`, `Transliterator`, `grapheme_*`, … | PHP intl without ICU → [intl](../language/intl.md) | `mod_intl*.c`, `runtime/intl/*.h` |
| `i18n` | `t('…')`, `\|t`, `\|date` | translations, formats | — |
| `kit` | `filter()`, `group_by()` | helpers | loop |
| `loop` | `PhpnLoop` (required by `ui`, `kit`) | `PhpnLoop`: background tasks (WebSocket, async `http()`) | — |
| `net` | `stream_socket_*`, `fsockopen` | sockets | `net.c` |
| `url` | `parse_url`, `parse_str` | URL | — |
| `http` | `Phpn\Http` | HTTP + WebSocket server | net, url |
| `web` | `db()`, `abort()`, `Phpn\Server`, `Phpn\Route` | `db()`, `Site`, `Cors`, `Log`, `Route` / `route()`, models, auth (`session()`, `auth()`, middleware) | pdo, password |
| `config` | `config()`, `env()`, `Phpn\Config`, a project with `config/` or `.env` | `config/*.php` values, `.env` loading | — |
| `password` | `password_hash()`, `password_verify()` | bcrypt password hashing (`lib/password.php`) | — (`crypt()` is in the runtime) |
| `fetch` | `http('…')`, `ws('…')` | HTTP/WS client, cache, queue | net + curl or tls |
| `tls` | (chosen by fetch) | `https://` | `mod_tls.c`, mbedTLS |
| `fetch_thread` | (chosen by fetch: tls/socket transports) | async `http()` worker threads | `mod_fetch_thread.c` |
| `curl` | `curl_*()` | curl API | `mod_curl.c`, libcurl |
| `pdo` | `PDO` | PDO | — |
| `pdo_sqlite` | `'sqlite:'` | SQLite | `mod_sqlite.c`, libsqlite3 |
| `pdo_pgsql` | `'pgsql:'` | PostgreSQL | `mod_pgsql.c`, libpq |
| `pdo_mysql` | `'mysql:'` | MySQL/MariaDB | `mod_mysql.c`, libmariadb |
| `queue` | `Phpn\Queue`, `Phpn\Job`, `Phpn\Schedule`, `Phpn\Cron` | background jobs, scheduler | web |
| `sign` | `Phpn\Jwt` (required by `push`) | JWT RS256/ES256 signing; P-256 ECDH and AES-GCM for Web Push | `mod_sign.c`, mbedTLS or libcrypto |
| `push` | `Phpn\Push` | FCM / APNs / Web Push, device registry | web, fetch, sign, queue |
| `notify` | `notify()` | local notifications | `mod_notify.c` + UI backends |
| `push_client` | `push_subscribe()`, `on_push()` | receiving pushes in an app (Web Push, UnifiedPush, APNs) | `mod_push.c`, `lib/kit_push.php`; APK: `runtime/android/push/*.java`; iOS: `ios/main.m` |

On cross targets (Android, Windows), C libraries are taken from prebuilt copies in `~/.cache/phpn/<target>/`;
if one is missing, that module is not available on the target.

`phpn build -v` prints the C compiler command (linked files and libraries).
