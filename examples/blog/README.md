# Blog: HTML site + JSON API in one native binary

A small but complete blog written in plain PHP 8.6 (no framework) and compiled by phpn into a single binary:

- posts in Markdown (rendered on the server, raw HTML escaped), slugs, drafts, tags, reading time
- comments with validation, a honeypot field and per-client rate limiting
- admin login (`password_hash()`, server-side sessions in the database, signed `HttpOnly` / `SameSite` cookies, CSRF
  tokens on every form) with a post editor and a live Markdown preview
- image uploads in the editor (JPEG, PNG, WebP, GIF checked by their bytes; random file names; served with their
  type and a year of caching; resized, upright copies without metadata, served through `srcset`), autosaved drafts with a restore prompt, and two-factor authentication (TOTP with a
  QR code, recovery codes; the secrets encrypted with the application key)
- pagination, full-text search (SQLite FTS5 when available, `LIKE` / `ILIKE` otherwise), tag pages, RSS 2.0
- JSON API: `/api/posts`, `/api/posts/{slug}`, Bearer-token writes, `/api/health`
- SQLite by default, PostgreSQL through `DATABASE_URL`; migrations and a seed command
- English UI with an Uzbek translation (`lang/en.json`, `lang/uz.json`; `?lang=uz`)

Screenshots and a walk through the code: [docs/examples/blog.md](../../docs/examples/blog.md).

## Layout

```
blog/
├── blog.php            entry point: the command line (serve, migrate, seed, user:create, health)
├── phpn.json           name, PSR-4 autoload (Blog\ -> src/), templates compiled in
├── src/                Config, Database, Migrator, Seeder, Posts, Comments, Users, Markdown, Feed, View,
│                       Uploads, Multipart, Drafts, Totp, TwoFactor, QrCode ...
│   └── Http/           App (routes, sessions, CSRF, errors), Router, Context, controllers
├── templates/          plain PHP templates (layout, home, post, search, login, admin/)
├── public/             style.css, admin.js, favicon.svg (embedded in the binary)
├── lang/               en.json, uz.json (embedded in the binary)
├── Dockerfile          the container image (tests/blog-docker.sh checks it)
├── docker/entrypoint.c the image's `blog` command: drops root, then runs the binary
├── fly.toml            Fly.io (.github/workflows/blog-deploy.yml deploys with it)
└── .env.example
```

Templates, static files and translations are compiled into the binary: the server needs nothing next to it but
its database and the uploads directory.

## Run it

```bash
phpn build blog.php -o blog          # about a minute; the result is one ~4 MB file
./blog key:generate                  # the application key (APP_KEY) in .env (made for you in development when missing)
./blog migrate                       # creates blog.db (DATABASE_URL, default sqlite:blog.db)
./blog seed                          # demo posts and an admin account; prints a generated password
./blog serve --port 8080             # http://127.0.0.1:8080, admin at /admin
```

| Command | What it does |
|---|---|
| `./blog serve [--host H] [--port P] [--workers N] [--migrate]` | web server; `HOST`, `PORT`, `WEB_CONCURRENCY` work too |
| `./blog migrate` / `./blog migrate:status` | run / list the migrations |
| `./blog seed` | demo content; `ADMIN_EMAIL`, `ADMIN_PASSWORD` set the account (a password is generated when unset) |
| `BLOG_PASSWORD=... ./blog user:create you@example.com "Your Name"` | create an admin or reset a password (reads stdin without `BLOG_PASSWORD`) |
| `./blog user:2fa-off you@example.com` | turn off two-factor authentication of an account (lost phone and recovery codes) |
| `./blog 2fa:code <secret> [--time T]` | the TOTP code of a Base32 secret, to check an authenticator app |
| `./blog key:generate [--show] [--force] [--rotate]` | write a new `APP_KEY` to `.env` (`--show`: only print one; `--rotate`: see *Application key*) |
| `./blog secrets:reencrypt` | encrypt the stored 2FA secrets with the current `APP_KEY` (after a key rotation) |
| `./blog health` | exit 0 when the local server answers `/api/health` (container health checks) |

Settings come from the environment or a `.env` file in the working directory (see `.env.example`):
`DATABASE_URL`, `APP_URL`, `BLOG_TITLE`, `API_TOKEN`, `POSTS_PER_PAGE`, `COMMENT_LIMIT` (`3/60`: 3 comments per
60 seconds), `TRUST_PROXY`, `SECURE_COOKIES`, `UPLOAD_DIR` (default `uploads` in the working directory),
`UPLOAD_MAX_MB` (default 5), `APP_KEY`, `APP_PREVIOUS_KEYS`, `APP_ENV` (see below).

## Application key

`APP_KEY` (`base64:` and 32 random bytes) encrypts the two-factor secrets in `users.totp_secret` and signs the
session cookie. It is made with `./blog key:generate` (into `.env`) or `./blog key:generate --show` (printed only,
for a secret store). It uses `Phpn\Encrypter` (docs/server/security.md): XChaCha20-Poly1305 with a key id and the
user id as associated data, so a database copy alone does not reveal the secrets, a secret copied to another
account does not decrypt, and a cookie whose signature is wrong is ignored before the database is asked.

- **Production** (`APP_ENV=production`, set in the container image): `serve` refuses to start without `APP_KEY`.
  A key made up at start would change on every deploy and lock everybody with 2FA out. Keep the key with your
  other secrets and back it up with the database: without it the 2FA secrets cannot be decrypted (the accounts
  then need `./blog user:2fa-off`).
- **Development** (any other `APP_ENV`): a missing key is generated, written to `.env` in the working directory
  and announced with a warning on stderr.
- **Upgrading**: migration `009_encrypt_totp_secrets` encrypts the 2FA secrets stored in plain text by earlier
  versions (and widens the column on PostgreSQL). It needs `APP_KEY` when there are such secrets, and changes
  nothing without one.

### Key rotation

When the key may have leaked, or as routine:

```bash
./blog key:generate --rotate          # new APP_KEY in .env; the old one moves to APP_PREVIOUS_KEYS
./blog secrets:reencrypt              # every 2FA secret re-encrypted with the new key
# restart the server; once every server runs with the new key, remove APP_PREVIOUS_KEYS
```

`APP_PREVIOUS_KEYS` is a comma-separated list, newest first: values made with those keys still decrypt (and a
2FA secret is re-encrypted with the current key the next time it is used), and their session cookies stay valid.
Removing the old key signs out the sessions it signed. On Fly.io:

```bash
fly secrets set APP_KEY=base64:$(openssl rand -base64 32) APP_PREVIOUS_KEYS=<the old APP_KEY>
fly ssh console -C "blog secrets:reencrypt"
fly secrets unset APP_PREVIOUS_KEYS                       # later
```

PostgreSQL:

```bash
DATABASE_URL=postgres://blog:secret@localhost:5432/blog ./blog migrate
DATABASE_URL=postgres://blog:secret@localhost:5432/blog ./blog serve
```

## Admin: images, autosave, two-factor authentication

**Images.** The editor has an *Images* panel. With JavaScript the file goes to `POST /admin/uploads`
(multipart/form-data, `X-CSRF-Token` header) and the answer's Markdown (`![name](/uploads/<name>.png)`) is put in
the text at the cursor; dropping an image on the text does the same. Without JavaScript the same form posts
normally and the editor shows the Markdown to paste.

- The type comes from the file's first bytes: JPEG, PNG, WebP or GIF, with width and height read from the headers
  (at most 12000 pixels a side). The name and the browser's Content-Type are ignored, so SVG, HTML, scripts and
  image/HTML polyglots are refused (422); files over `UPLOAD_MAX_MB` get 413.
- Files are stored in `UPLOAD_DIR` as 32 random hex digits plus the extension of the detected type (written to a
  temporary name, then renamed). The uploaded name is kept only as the image's alt text, with path and markup
  characters removed. `/uploads/<name>` serves only names recorded in the `uploads` table, with the stored type,
  `Cache-Control: public, max-age=31536000, immutable`, an `ETag`, `nosniff` and a sandboxing CSP.
- An image belongs to the post it was uploaded for (images uploaded for a new post are attached when the post is
  saved and uses them) and is deleted, file and row, with the post.
- Resized copies: JPEG and PNG images wider than 400 or 1200 pixels get `<name>-400.<ext>` and
  `<name>-1200.<ext>`, made with the GD functions (phpn's built-in image module; on PHP, ext/gd). They are turned
  upright from the EXIF orientation, scaled with area averaging and re-encoded without metadata (no EXIF, no GPS
  position; JPEG quality 82, PNG with its transparency). Post pages show `/uploads/<name>-1200.jpg` with a `srcset`
  of the copies, `sizes`, and the upright `width` / `height`, so the browser loads the smallest sharp copy and the
  page does not jump. The copies are listed in the `variants` column, served like the original, and deleted with it.
  The original is kept and served as uploaded. GIF (animations) and WebP are not resized, because phpn reads no WebP.
  Images over 40 megapixels are not decoded.

**Autosave.** Every 5 seconds (when something changed), when a field loses focus and when the tab is hidden, the
editor posts its fields to `POST /admin/drafts` (CSRF header) and shows *Draft saved at 14:03:21*. Opening the
editor again while an autosaved version differs from the saved post shows *Restore it* / *Discard it*; these are
a link and a form, so the prompt works without JavaScript, as does saving the post itself. Saving the post removes
the autosaved version.

**Two-factor authentication** (*Security* in the admin, `/admin/security`):

- *Set up* creates a 160-bit secret, kept in the session (encrypted with `APP_KEY`) and shown as a QR code (an SVG drawn by
  `src/QrCode.php`, a small QR encoder in plain PHP), as text and as the `otpauth://totp/...` URI. The first right
  code from the app turns 2FA on (RFC 6238: HMAC-SHA-1, 30-second steps, 6 digits, one step of clock drift
  either way) and shows ten recovery codes once; they are stored as SHA-256 hashes, the secret encrypted with the
  application key.
- Login: after the right password the session gets a new token and remembers the user for 5 minutes; `/login/2fa`
  asks for a code or a recovery code. A code's time step is recorded, so it cannot be used twice; a recovery code
  works once. Five wrong codes block the account's code step for 5 minutes (429 with `Retry-After`).
- New recovery codes and turning 2FA off ask for the password. Lost the phone and the codes:
  `blog user:2fa-off you@example.com` on the server.

## API

```bash
curl localhost:8080/api/health
curl 'localhost:8080/api/posts?page=1&per_page=10&tag=web&q=search'
curl localhost:8080/api/posts/writing-posts-in-markdown

# writes need API_TOKEN (set on the server) as a Bearer token
curl -X POST localhost:8080/api/posts -H "Authorization: Bearer $API_TOKEN" -H 'Content-Type: application/json' \
     -d '{"title": "Hello", "body": "From **curl**", "tags": ["api"], "published": true}'
curl -X PATCH localhost:8080/api/posts/hello -H "Authorization: Bearer $API_TOKEN" -d '{"published": false}'
curl -X DELETE localhost:8080/api/posts/hello -H "Authorization: Bearer $API_TOKEN"
```

Errors are JSON: `401` without a valid token, `404`, `422 {"error": "Validation failed", "errors": {"title": "..."}}`.

## Tests

`php tests/blog.php` (from the repository root) builds the binary, migrates and seeds a temporary database, starts
the server on a free port and checks the pages, search, comments, login and CSRF, the admin, the API, RSS and the
health check over HTTP. That includes uploads (every accepted type, malicious files such as SVG, HTML, polyglots
and oversized or traversal-named files being refused, caching headers, deletion with the post, the resized copies:
EXIF orientation applied, metadata stripped, PNG transparency kept, `srcset` on the post page), autosave and its
restore prompt, and two-factor authentication: the RFC 6238 test vectors, enrolment, login with a code and with
recovery codes, replay, rate limiting and turning it off. The application key: the secret stored encrypted, signed
session cookies (a wrong signature or a bare token is no session), no start in production without `APP_KEY`, a key
generated in development, migration 009 encrypting plain secrets, and a key rotation with `secrets:reencrypt`. `--pgsql postgres://user:pass@host/db` repeats the database checks on PostgreSQL. CI runs
both.

## Docker

From this directory (phpn is fetched from GitHub), or from a phpn checkout with that checkout as phpn:

```bash
docker build -t phpn-blog .                                                      # examples/blog
docker build --build-context phpn=. -t phpn-blog examples/blog                   # repository root (what CI does)

docker volume create blog-data
key=$(docker run --rm phpn-blog key:generate --show)                            # APP_KEY: keep it safe
docker run --rm -v blog-data:/data phpn-blog migrate                             # the tables (serve --migrate too)
docker run --rm -v blog-data:/data -e ADMIN_PASSWORD=choose-a-long-one phpn-blog seed   # demo posts + admin
docker run -d --name blog -p 8080:8080 -v blog-data:/data -e APP_KEY="$key" -e API_TOKEN=$(openssl rand -hex 32) phpn-blog
curl localhost:8080/api/health
docker exec blog blog migrate:status                                             # commands in the running container
echo 'a-long-password' | docker exec -i blog blog user:create you@example.com "Your Name"
```

The image (about 55 MB on disk, 15 MB compressed):

- **build stage** (`debian:bookworm-slim`): PHP, gcc and the library headers; `phpn build blog.php` makes the
  binary, `ldd` lists the shared libraries it needs (SQLite, PCRE2, libpq and libpq's own Kerberos/LDAP/SASL
  dependencies) and they are copied next to it.
- **run stage** (`gcr.io/distroless/base-debian12`): glibc, OpenSSL and CA certificates only, no shell or package
  manager, plus the copied libraries and the binary (`/app/blog`). Templates, CSS and translations are inside it.
- **user**: the blog always runs as uid 65532. The container starts as root only for `/usr/local/bin/blog`
  ([docker/entrypoint.c](docker/entrypoint.c), a few lines of C), which hands `/data` and the database files in it
  to 65532, drops root and runs `/app/blog`. That is what makes a volume that is mounted root-owned (Fly.io does
  this) usable, and keeps `docker exec <c> blog seed` (root by default) from leaving files the server cannot
  write. `docker run --user 65532:65532` works too; it skips the hand-over.
- **data**: `DATABASE_URL=sqlite:/data/blog.db` and `UPLOAD_DIR=/data/uploads` on the `/data` volume, so the
  database and the uploaded images survive new containers; `blog serve --migrate` (the default command) runs
  pending migrations before it listens on `0.0.0.0:8080`. With PostgreSQL and several machines, put
  `UPLOAD_DIR` on storage they share.
- **health**: `HEALTHCHECK` runs `/app/blog health` (a request to `/api/health`); `docker stop` sends SIGTERM and
  the server finishes the requests in progress and exits with 0.

Behind a TLS-intercepting proxy, add `--secret id=ca,src=/path/to/ca.crt` (and `--build-arg HTTPS_PROXY=...`).

### Smoke test

`tests/blog-docker.sh` (from the repository root) checks the image against a real Docker engine: `migrate` and
`seed` on a named volume, `/`, a post page, `/api/health`, `/feed.xml`, an API write with and without the token,
that every process in the container runs as 65532, the Docker health check, `docker exec`, an image upload through
the admin (and an SVG refused, and a wider PNG getting its resized copy), data and images surviving `docker restart` and a new container on the same volume,
a clean exit on SIGTERM, and a fresh root-owned volume.

```bash
tests/blog-docker.sh --build                 # builds phpn-blog:test from the checkout, then runs the checks
tests/blog-docker.sh --image phpn-blog       # checks an image built before
```

CI runs it on every push (`blog-docker` in `.github/workflows/ci.yml`).

## Deploy to Fly.io

`fly.toml` is ready: app `phpn-blog` (change it to a name of your own), region `fra`, a volume `blog_data` mounted at
`/data` for SQLite, and an HTTP health check on `/api/health`.

### From GitHub Actions

`.github/workflows/blog-deploy.yml` runs on demand (Actions, *blog-deploy*, *Run workflow*) and on tags named
`blog-v*`. It builds the image with phpn from the same commit, runs `tests/blog-docker.sh` against it and then:

- without a `FLY_API_TOKEN` repository secret: stops there (the checked image is kept as a workflow artifact);
- with it: creates the app if it does not exist yet, validates `fly.toml`, creates the `blog_data` volume once,
  pushes the checked image to `registry.fly.io` and runs `flyctl deploy --image ... --ha=false`, then waits for
  `https://<app>.fly.dev/api/health`.

Settings (repository *Settings*, *Secrets and variables*, *Actions*); nothing secret is in the repository:

| Name | Kind | |
|---|---|---|
| `FLY_API_TOKEN` | secret | `fly tokens create deploy --app <app>` (or an org token if the workflow creates the app) |
| `BLOG_API_TOKEN` | secret | optional: becomes the app's `API_TOKEN` secret (API writes) |
| `BLOG_APP_KEY` | secret | optional: becomes the app's `APP_KEY` secret; without it an app with no `APP_KEY` gets a generated one |
| `BLOG_FLY_APP` | variable | the app name (default `phpn-blog`) |
| `BLOG_FLY_ORG` | variable | the organization a new app is created in (default `personal`) |
| `BLOG_APP_URL` | variable | optional: `APP_URL`, absolute links in the RSS feed |

### From your machine

From this directory (flyctl builds the Dockerfile, with phpn from GitHub):

```bash
fly launch --no-deploy --copy-config --name your-blog     # creates the app from fly.toml
fly volumes create blog_data --size 1 --region fra        # the SQLite volume (one machine)
fly secrets set APP_KEY=base64:$(openssl rand -base64 32) # required: the application key (2FA secrets, cookies)
fly secrets set API_TOKEN=$(openssl rand -hex 32)         # enables API writes
fly secrets set APP_URL=https://your-blog.fly.dev         # absolute links in RSS (optional)
fly deploy --ha=false                                     # builds the image, migrates on start
curl https://your-blog.fly.dev/api/health

# the admin account and demo posts (prints a generated password); `blog` drops to the app user by itself
fly ssh console -C "blog seed"
# or only an account (the password is read from the terminal)
fly ssh console --pty -C "blog user:create you@example.com Admin"
```

To deploy the image built from your own phpn checkout instead, build it locally and push it:

```bash
docker build --build-context phpn=/path/to/phpn -t registry.fly.io/your-blog:v1 .
fly auth docker && docker push registry.fly.io/your-blog:v1
fly deploy --image registry.fly.io/your-blog:v1 --ha=false
```

Secrets are passed as environment variables; never put them in `fly.toml`. A volume belongs to one machine, so with
SQLite run exactly one (`--ha=false`). To scale out, use PostgreSQL: `fly secrets set DATABASE_URL=postgres://...`
(for example a Fly Postgres or another managed database), run `fly ssh console -C "blog migrate"` once and remove
the `[[mounts]]` section.
