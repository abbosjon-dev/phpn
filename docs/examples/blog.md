# Example app: a blog

[`examples/blog`](https://github.com/abbosjon-dev/phpn/tree/main/examples/blog) is a realistic web application in
plain PHP — no framework, no phpn project conventions — compiled into **one native binary**: a server-rendered site,
an admin area and a JSON API, on SQLite or PostgreSQL, ready to deploy with Docker or Fly.io.

![The home page](../screenshots/blog-home.png)

| | |
|---|---|
| Posts | Markdown rendered on the server (raw HTML escaped, safe links only), slugs, drafts, tags, reading time |
| Comments | validation with messages next to the fields, honeypot field, rate limit per client (`COMMENT_LIMIT=3/60`) |
| Admin | login with `password_hash()`, server-side sessions, CSRF tokens on every form, editor with live preview |
| Browsing | pagination, tag pages, full-text search (SQLite FTS5, otherwise `LIKE` / `ILIKE`), RSS 2.0 |
| API | `GET /api/posts`, `GET /api/posts/{slug}`, `POST/PUT/PATCH/DELETE` with a Bearer token, `/api/health` |
| Database | SQLite by default, PostgreSQL via `DATABASE_URL`; `./blog migrate`, `./blog seed` |
| Languages | English, Uzbek (`lang/*.json`, `?lang=uz`) |

## Build and run

```bash
cd examples/blog
phpn build blog.php -o blog
./blog migrate && ./blog seed       # prints the admin password it generated
./blog serve --port 8080 --workers 2
```

The binary is about 4 MB and needs nothing next to it but its database: the templates, the stylesheet, the
JavaScript and the translations are compiled in.

## How it is put together

```
blog.php                  exit(Blog\Cli::main($argv));
src/Cli.php               serve | migrate | seed | user:create | health
src/Http/App.php          routes + what applies to every request: language, session, admin guard, CSRF, errors
src/Http/*Controller.php  Site, Auth, Admin, Api
src/Posts.php ...         queries and validation on PDO (Database: SQLite / PostgreSQL)
templates/*.php           plain PHP templates
```

`phpn.json` maps the `Blog\` namespace to `src/`, so classes need no `require`. The server is phpn's
[HTTP server](../server/http-server.md) with a single middleware that hands every request to the application:

```php
$server = new Server();
$server->use(static function (Request $r) use (&$app, $config) {
    $app ??= new App($config, new Database($config->databaseUrl));   // per worker process, after the fork
    return $app->handle($r);
});
$server->listen($host, $port, workers: $workers);
```

### Templates

Templates are ordinary PHP files rendered with `extract()` + `include`. The path is computed at run time, so phpn
compiles in every file under `templates/` ([dynamic include](../language/eval-include.md)) and the variables
`extract()` makes are visible to the included file:

```php
private function render(string $__template, array $__data): string
{
    extract($__data, EXTR_SKIP);
    ob_start();
    include __DIR__ . '/../templates/' . $__template . '.php';
    return (string)ob_get_clean();
}
```

Static files are embedded the same way: `include __DIR__ . '/../public/style.css'` inside `ob_start()` gives the
file's contents, compiled into the binary.

![A post with comments](../screenshots/blog-post.png)

### Security

- **Sessions**: a random token in an `HttpOnly`, `SameSite=Lax` cookie (`Secure` behind HTTPS); the database keeps
  its SHA-256, the user and a CSRF token. Logging in issues a new token (no session fixation).
- **CSRF**: every `POST` outside the API needs the session's token (`_token` field or `X-CSRF-Token` header) —
  otherwise `419`. Public comment forms need no session.
- **Rate limits** in the database, shared by all worker processes: comments (`COMMENT_LIMIT`) and failed logins.
- **Headers**: `Content-Security-Policy` (`'self'` only), `X-Frame-Options`, `nosniff`, `Referrer-Policy`.
- **Markdown** escapes raw HTML and allows only `http(s)`, `mailto` and relative link targets.

![The post editor with live preview](../screenshots/blog-admin.png)

### Search

Migration `005_posts_full_text_search` creates an FTS5 index (`posts_fts`, external content, kept in sync by
triggers) when the SQLite library has FTS5. Queries are split into words, each quoted and prefix-matched
(`"compil"*`), and ranked with `bm25()` weighting the title five times the body. Without FTS5, or on PostgreSQL,
every word must appear in the title or body (`LIKE` / `ILIKE`).

## Tests

```bash
php tests/blog.php                                    # SQLite
php tests/blog.php --pgsql postgres://phpn:phpn@127.0.0.1:5432/phpn_test
```

The script builds the binary, migrates and seeds a temporary database, starts the server (two workers) on a free
port and checks about a hundred things over HTTP: pages, pagination, search, comment validation and rate limits,
login and CSRF rejection, creating/editing/deleting posts, the API with and without a token, RSS and the health
check. CI runs it on every push.

## Deploy

`examples/blog/Dockerfile` builds the binary in a first stage and runs it on `debian:bookworm-slim` with only its
shared libraries; `fly.toml` configures Fly.io (region `fra`, a volume for SQLite, health check on `/api/health`).
The steps — `fly launch`, `fly volumes create`, `fly secrets set API_TOKEN=...`, `fly deploy` — are in the
[README](https://github.com/abbosjon-dev/phpn/tree/main/examples/blog#deploy-to-flyio). See also
[Server deploy](../deploy/server.md).
