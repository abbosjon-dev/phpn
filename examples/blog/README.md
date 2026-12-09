# Blog: HTML site + JSON API in one native binary

A small but complete blog written in plain PHP 8.6 (no framework) and compiled by phpn into a single binary:

- posts in Markdown (rendered on the server, raw HTML escaped), slugs, drafts, tags, reading time
- comments with validation, a honeypot field and per-client rate limiting
- admin login (`password_hash()`, server-side sessions in the database, `HttpOnly` / `SameSite` cookies, CSRF
  tokens on every form) with a post editor and a live Markdown preview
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
├── src/                Config, Database, Migrator, Seeder, Posts, Comments, Users, Markdown, Feed, View ...
│   └── Http/           App (routes, sessions, CSRF, errors), Router, Context, controllers
├── templates/          plain PHP templates (layout, home, post, search, login, admin/)
├── public/             style.css, admin.js, favicon.svg (embedded in the binary)
├── lang/               en.json, uz.json (embedded in the binary)
├── Dockerfile, fly.toml
└── .env.example
```

Templates, static files and translations are compiled into the binary: the server needs nothing next to it but
its database.

## Run it

```bash
phpn build blog.php -o blog          # about a minute; the result is one ~4 MB file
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
| `./blog health` | exit 0 when the local server answers `/api/health` (container health checks) |

Settings come from the environment or a `.env` file in the working directory (see `.env.example`):
`DATABASE_URL`, `APP_URL`, `BLOG_TITLE`, `API_TOKEN`, `POSTS_PER_PAGE`, `COMMENT_LIMIT` (`3/60`: 3 comments per
60 seconds), `TRUST_PROXY`, `SECURE_COOKIES`.

PostgreSQL:

```bash
DATABASE_URL=postgres://blog:secret@localhost:5432/blog ./blog migrate
DATABASE_URL=postgres://blog:secret@localhost:5432/blog ./blog serve
```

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
health check over HTTP. `--pgsql postgres://user:pass@host/db` repeats the database checks on PostgreSQL. CI runs
both.

## Docker

```bash
docker build -t phpn-blog .
docker run -p 8080:8080 -v blog-data:/data -e API_TOKEN=$(openssl rand -hex 32) phpn-blog
docker exec -it <container> blog seed
```

The first stage installs PHP and a C compiler and builds the binary with phpn (fetched from GitHub; use
`--build-context phpn=/path/to/phpn` for a local checkout). The second is `debian:bookworm-slim` with only the
shared libraries the binary uses (SQLite, PCRE2, libpq) and the binary itself, running as an unprivileged user. It
runs pending migrations on start (`blog serve --migrate`), keeps the SQLite database on the `/data` volume and
checks itself with `blog health`.

## Deploy to Fly.io

`fly.toml` is ready: app `phpn-blog` (change it to a name of your own), region `fra`, a volume `blog_data` mounted at
`/data` for SQLite, and an HTTP health check on `/api/health`. From this directory:

```bash
fly launch --no-deploy --copy-config --name your-blog     # creates the app from fly.toml
fly volumes create blog_data --size 1 --region fra        # the SQLite volume (one machine)
fly secrets set API_TOKEN=$(openssl rand -hex 32)         # enables API writes
fly secrets set APP_URL=https://your-blog.fly.dev         # absolute links in RSS (optional)
fly deploy --ha=false                                     # builds the image, migrates on start
curl https://your-blog.fly.dev/api/health

# the admin account (and optional demo posts); run as the app user so the database files stay writable
fly ssh console --user blog -C "blog seed"
# or only an account:
fly ssh console --user blog -C "sh -c 'BLOG_PASSWORD=choose-a-long-one blog user:create you@example.com You'"
```

Secrets are passed as environment variables; never put them in `fly.toml`. A volume belongs to one machine, so with
SQLite run exactly one (`--ha=false`). To scale out, use PostgreSQL: `fly secrets set DATABASE_URL=postgres://...`
(for example a Fly Postgres or another managed database), run `fly ssh console -C "blog migrate"` once and remove
the `[[mounts]]` section.
