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
| Editor | image uploads (type checked by the bytes, random names), autosaved drafts with a restore prompt |
| 2FA | TOTP (RFC 6238) with a QR code drawn in PHP, recovery codes, rate-limited code step |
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
src/Cli.php               serve | migrate | seed | user:create | user:2fa-off | 2fa:code | health
src/Http/App.php          routes + what applies to every request: language, session, admin guard, CSRF, errors
src/Http/*Controller.php  Site, Auth, Admin, Security, Api
src/Uploads.php           image checks (magic bytes, dimensions), random names, UPLOAD_DIR; Multipart.php parses bodies
src/Totp.php, TwoFactor.php, QrCode.php   RFC 6238 codes, recovery codes, a QR encoder that draws SVG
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

- **Sessions**: a random token in an `HttpOnly`, `SameSite=Lax` cookie (`Secure` behind HTTPS), signed with the
  application key; the database keeps its SHA-256, the user and a CSRF token. Logging in issues a new token (no
  session fixation).
- **Application key** (`APP_KEY`, `./blog key:generate`): encrypts the 2FA secrets and signs the session cookie
  with `Phpn\Encrypter` ([Security](../server/security.md)). The container image (`APP_ENV=production`) refuses to
  start without it; in development a missing key is generated into `.env`. `APP_PREVIOUS_KEYS` and `./blog
  secrets:reencrypt` rotate it (examples/blog/README.md, *Key rotation*).
- **CSRF**: every `POST` outside the API needs the session's token (`_token` field or `X-CSRF-Token` header) —
  otherwise `419`. Public comment forms need no session.
- **Rate limits** in the database, shared by all worker processes: comments (`COMMENT_LIMIT`) and failed logins.
- **Headers**: `Content-Security-Policy` (`'self'` only), `X-Frame-Options`, `nosniff`, `Referrer-Policy`.
- **Markdown** escapes raw HTML and allows only `http(s)`, `mailto` and relative link targets.
- **Uploads**: only JPEG, PNG, WebP and GIF, recognised by their first bytes (SVG, HTML and polyglots are refused);
  stored under random names in `UPLOAD_DIR`, served only by name from the `uploads` table with the stored type,
  `nosniff` and a sandboxing CSP. JPEG and PNG images also get 400 and 1200 pixel wide copies
  (phpn's [GD functions](../language/image.md)): upright from the EXIF orientation, without metadata, shown through
  `srcset` with their `width` and `height`.
- **Two-factor authentication**: the secret is stored encrypted (XChaCha20-Poly1305, bound to the user), TOTP codes cannot be replayed (the used time step is stored), recovery codes are
  SHA-256 hashes used once, the code step allows 5 tries per 5 minutes, and the password step rotates the session
  token. Turning 2FA off needs the password.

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
port and checks about 170 things over HTTP: pages, pagination, search, comment validation and rate limits,
login and CSRF rejection, creating/editing/deleting posts, image uploads (malicious files included), autosave,
two-factor authentication (RFC 6238 test vectors, recovery codes, replay, rate limits), the API with and without a
token, RSS and the health check. CI runs it on every push.

## Deploy

### Container image

`examples/blog/Dockerfile` builds the binary in a `debian:bookworm-slim` stage and runs it on
`gcr.io/distroless/base-debian12` (glibc, OpenSSL, CA certificates; no shell) with only the shared libraries `ldd`
lists for it: about 55 MB on disk, 15 MB compressed. The blog runs as uid 65532; the container starts as root only
so that its `blog` command (`examples/blog/docker/entrypoint.c`) can hand a root-owned volume to that user before it
drops root. The SQLite database lives on the `/data` volume and `blog serve --migrate` migrates it on start.

```bash
# from a phpn checkout (phpn from the checkout; `docker build -t phpn-blog .` in examples/blog fetches it from GitHub)
docker build --build-context phpn=. -t phpn-blog examples/blog
docker volume create blog-data
key=$(docker run --rm phpn-blog key:generate --show)   # APP_KEY: keep it with your secrets
docker run --rm -v blog-data:/data phpn-blog migrate
docker run --rm -v blog-data:/data -e ADMIN_PASSWORD=choose-a-long-one phpn-blog seed
docker run -d --name blog -p 8080:8080 -v blog-data:/data -e APP_KEY="$key" -e API_TOKEN=$(openssl rand -hex 32) phpn-blog
curl localhost:8080/api/health
```

`tests/blog-docker.sh --build` builds the image and checks it against a real Docker engine: `migrate` and `seed` on
a volume, `/`, a post page, `/api/health`, `/feed.xml` and an API write from the host, non-root processes, the
Docker health check, `docker exec`, data surviving `docker restart` and a new container, a clean exit on SIGTERM and a
fresh root-owned volume, and that the server refuses to start without `APP_KEY`. CI runs it on every push (the `blog-docker` job of `.github/workflows/ci.yml`).

### Fly.io

`examples/blog/fly.toml` configures Fly.io (region `fra`, the `blog_data` volume for SQLite, health check on
`/api/health`). Two ways to deploy:

- **GitHub Actions**: `.github/workflows/blog-deploy.yml` (run it from the Actions tab, or push a `blog-v*` tag)
  builds the image from the same commit and runs `tests/blog-docker.sh` on it. When the repository has a
  `FLY_API_TOKEN` secret it then creates the app and the volume if needed, pushes that image to `registry.fly.io`
  and runs `flyctl deploy --image ... --ha=false`; without the secret it only builds and checks. Optional:
  the `BLOG_API_TOKEN` and `BLOG_APP_KEY` secrets (the app's `API_TOKEN` and `APP_KEY`; an app without `APP_KEY`
  gets a generated one) and the `BLOG_FLY_APP`, `BLOG_FLY_ORG`, `BLOG_APP_URL`
  variables.
- **By hand**: `fly launch --no-deploy --copy-config`, `fly volumes create blog_data`, `fly secrets set
  APP_KEY=base64:$(openssl rand -base64 32) API_TOKEN=...`, `fly deploy --ha=false`, then `fly ssh console -C "blog seed"`.

The exact commands are in the
[README](https://github.com/abbosjon-dev/phpn/tree/main/examples/blog#deploy-to-flyio). See also
[Server deploy](../deploy/server.md).
