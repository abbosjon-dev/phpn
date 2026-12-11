# Deploying a server

`phpn build server.php` makes one native executable. Deploying it means putting that file on a machine, giving it a
place for its data and keeping it running. phpn writes the configuration for the usual ways of doing that:

| Command | Writes | For |
|---|---|---|
| `phpn deploy:docker` | `Dockerfile`, `.dockerignore` | any container platform |
| `phpn deploy:systemd` | `deploy/systemd/`: service and socket units, environment file, `install.sh` | your own Linux server (VPS) |
| `phpn deploy:fly` | `fly.toml` (+ `Dockerfile`) | [Fly.io](https://fly.io) |
| `phpn deploy:playground` | `deploy/playground/`: compose file, `Caddyfile`, `.env`, `fly.toml` | the [playground service](playground.md) |
| `phpn deploy user@host` | — (runs the steps) | build here, upload over SSH, switch releases, migrate, reload |

Existing files are kept; `--force` overwrites them.

## The server side

### Health endpoint: `GET /up`

```php
$server = new Server(port: 8080, db: 'app.db');
$server->health();                    // GET /up -> 200 {"status": "ok"}
```

Project templates (`phpn new`) already have it. With a database, `/up` runs `SELECT 1` first and answers `503`
when that fails. Add your own readiness check with `$server->health('/up', fn () => Cache::ping())` (return
`false` or throw for `503`).

`./server --health` asks the server running on this machine (same `PORT`) and exits with `0` (healthy) or `1`.
Containers use it as their `HEALTHCHECK`, so the image needs no `curl`.

### Environment

| Variable | Meaning |
|---|---|
| `PORT` | listening port (wins over `new Server(port: ...)`) |
| `PHPN_DB` | database: a SQLite path or a DSN (`pgsql:host=...;dbname=...`) — wins over `new Server(db: ...)` |
| `PHPN_WORKERS` | worker processes (wins over `new Server(workers: ...)`) |
| `APP_KEY` | the application key: sessions, signed cookies and URLs, encryption (`phpn key:generate --show`; [Encryption](../server/security.md)) |
| `APP_PREVIOUS_KEYS` | keys `APP_KEY` replaced, still accepted while you rotate ([key rotation](../server/security.md#key-rotation)) |

Relative SQLite paths are relative to the working directory: `/data` in the Docker image, `shared/` with systemd.

### Signals: graceful shutdown and zero-downtime reload

| Signal | What the server does |
|---|---|
| `SIGTERM`, `SIGINT` | stops accepting connections, finishes the requests in progress (up to `shutdownTimeout`, 10 s), closes WebSockets with code 1001, exits with 0 |
| `SIGHUP` | the same, then runs its executable again (`argv[0]`, e.g. `/srv/app/current/server` — the new release after a deploy) with the same listening socket: same pid, no refused connections |
| a second `SIGTERM` | stops at once |

`SIGHUP` reload is for a single-process server; with `workers: N` the supervisor stops the workers gracefully on
`SIGTERM` — use a restart there (with the systemd socket unit connections wait in the kernel queue meanwhile).

The server also takes a listening socket handed over by systemd (socket activation, `LISTEN_FDS`) instead of
opening its own.

### Migrations

Pending migrations run when the database opens (at start-up). `./server --migrate` only does that and exits — `phpn
deploy` runs it before the new release takes traffic, so a failing migration stops the deploy.

## Docker

```bash
phpn deploy:docker                     # server.php; --base auto|static|debian, --port 8080, --ref main
docker build -t myapp .
docker run -p 8080:8080 -v myapp-data:/data myapp
```

Two kinds of image, chosen automatically from what the program uses:

| `--base` | Build stage | Runtime image | Size (example) |
|---|---|---|---|
| `static` (SQLite, PCRE2 only) | Alpine, `CFLAGS=-static` (musl) | `scratch`: the binary, CA certificates, `/data`, `/tmp` | ~8 MB |
| `debian` (libcurl, PostgreSQL, MariaDB) | Debian bookworm | `gcr.io/distroless/base-debian12:nonroot` + the shared libraries `ldd` lists | ~65 MB |

Both run as an unprivileged user (65532), work in `/data` (a volume), expose `PORT`, stop with `SIGTERM` (graceful)
and check `/app/server --health` every 30 s.

phpn itself is fetched in the image from GitHub (`ADD https://github.com/abbosjon-dev/phpn.git#main`, `--ref` picks
a tag). To build with your local phpn checkout instead:

```bash
docker build --build-context phpn=/path/to/phpn -t myapp .
```

Why not always static: glibc's static linking does not support `getaddrinfo()` well and libcurl pulls in a dozen
libraries (TLS, HTTP/2, IDN…) without static builds on Alpine, so programs using the `http()` client or PostgreSQL /
MariaDB use the `debian` image. `ldd build/myapp-server` shows what a binary needs.

## systemd (your own server)

```bash
phpn deploy:systemd                    # --dir /srv/myapp --user myapp --port 8080 --no-socket -o deploy/systemd
scp -r deploy/systemd root@server:/tmp/myapp-units
ssh root@server 'cd /tmp/myapp-units && sh install.sh'   # user, /srv/myapp/{releases,shared}, units (idempotent)
phpn deploy deploy@server              # first release (below)
ssh root@server systemctl start myapp.socket myapp
```

Layout on the server:

```
/srv/myapp/
├── current -> releases/20261205120000     the running release (switched atomically)
├── releases/20261205120000/server
└── shared/                                 working directory: .env, app.db, uploads
```

What the units do:

- **`myapp.socket`** — systemd owns the port (also 80/443 without root), so during a restart connections wait in
  the kernel queue instead of being refused.
- **`myapp.service`** — `ExecStart=/srv/myapp/current/server`, `EnvironmentFile=-/srv/myapp/shared/.env`,
  `ExecReload` sends `SIGHUP` (zero-downtime reload), `KillSignal=SIGTERM` (graceful stop), `Restart=on-failure`,
  logs in the journal (`journalctl -u myapp -f`) and hardening: `NoNewPrivileges`, `ProtectSystem=strict` with only
  `shared/` writable, `PrivateTmp`, `PrivateDevices`, `ProtectKernel*`, `RestrictAddressFamilies`,
  `SystemCallFilter=@system-service`, no capabilities. `systemd-analyze security myapp` rates it about 1.5 ("OK").
- **`myapp.env`** — template for `shared/.env` (no values: put secrets there on the server, `chmod 600`).
  The server also reads `.env` from its working directory by itself ([Configuration](../server/config.md)), so the
  same file applies when it is started by hand; variables systemd already set win.

`systemctl reload myapp` = new code with no downtime, `systemctl restart myapp` = full restart.

## `phpn deploy user@host`

```bash
phpn deploy deploy@server [server.php] [--dir /srv/myapp] [--service myapp] [--keep 5] [--dry-run]
```

1. builds `build/<name>-server` here (`--bin file` uploads a binary you built yourself),
2. `ssh`: creates `releases/<UTC time>/`, `scp` uploads the binary,
3. runs `server --migrate` in `shared/` with `shared/.env` loaded (`--no-migrate` skips it),
4. points `current` at the new release (`ln -sfn` + `mv -T`: atomic),
5. `sudo -n systemctl reload-or-restart <service>` (`--restart "cmd"` replaces it, `--no-restart` skips it),
6. health check: `current/server --health` for up to 15 s — if it fails, `current` goes back to the previous release,
   which is reloaded, and the command exits with 1 (`--no-health` skips the check),
7. keeps the newest `--keep` releases (default 5).

`--dry-run` prints every command and runs nothing. Defaults can live in `phpn.json`:

```json
"deploy": {"host": "deploy@server", "dir": "/srv/myapp", "service": "myapp", "keep": 5}
```

The binary is built on your machine, so the server needs the same CPU architecture and a glibc at least as new as
the build machine's (build on the oldest system you deploy to, or in a container). Options for `ssh`/`scp` go in
`PHPN_SSH` / `PHPN_SCP`: `PHPN_SSH="ssh -p 2222 -i ~/.ssh/deploy"`. The deploy user needs to run
`systemctl reload-or-restart myapp` with sudo without a password, e.g. `/etc/sudoers.d/myapp`:
`deploy ALL=(root) NOPASSWD: /usr/bin/systemctl reload-or-restart myapp`.

## Fly.io

```bash
phpn deploy:fly --region ams            # fly.toml, and the Dockerfile if there is none
fly launch --no-deploy --copy-config
fly volumes create myapp_data --size 1
fly deploy
```

`fly.toml` mounts the volume at `/data`, checks `GET /up` and stops with `SIGTERM` (30 s grace).

## Checked in CI

`php tests/deploy.php` (Linux job) checks the generators, runs `systemd-analyze verify` / `security` on the units,
and runs `phpn deploy` against a simulated server: `PHPN_SSH`/`PHPN_SCP` point at scripts that run the commands
locally in a temporary directory — first release, reload in place (same pid), a broken release that is rolled back,
old releases removed, graceful stop.
