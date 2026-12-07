# Deploying the playground

The [playground service](../tools/playground.md) (`phpn playground`) compiles PHP to WebAssembly for the
[playground](../playground.md), stores share links and, optionally, runs console programs on the server. This page
puts it on the internet: on a server of your own with Docker and Caddy, on Fly.io or on Render, and then connects
the documentation site to it.

Whatever the host, the service runs from the image in `tools/playground/Dockerfile`: emscripten, PHP (CLI and
php-fpm), Caddy, phpn, the wasm PCRE2/SQLite libraries and warm caches. No secrets are involved.

```bash
docker build -f tools/playground/Dockerfile -t phpn-playground .     # from the phpn checkout, ~10 minutes the first time
```

| | What it needs |
|---|---|
| CPU | a compile uses one core for 2–10 s; `concurrency` jobs run at once (default 2) |
| Memory | about 1 GB per running compile; 3–4 GB for the default `concurrency` 2 |
| Disk | the image (~3 GB, mostly emscripten), a small volume for snippets and compiled programs (256 MB each at most) |
| Network | inbound HTTPS only. The service needs no outbound access at all |

## A server with Docker and Caddy

On any Linux server with Docker (Compose v2) and a DNS name pointing at it:

```bash
git clone https://github.com/abbosjon-dev/phpn.git && cd phpn
bin/phpn deploy:playground --domain play.example.com --origin https://you.github.io   # writes deploy/playground/
cd deploy/playground
docker compose up -d --build
curl https://play.example.com/api/health
```

`phpn deploy:playground` writes `docker-compose.yml`, `Caddyfile`, `.env` and `fly.toml` (options: `-o DIR`,
`--rate N`, `--concurrency N`, `--run`, `--force`). The same files are in `tools/playground/`
(`docker compose -f tools/playground/docker-compose.yml up -d --build` with a `tools/playground/.env` made from
`playground.env.example`). They set up:

- **Caddy** in front, the only published container: HTTPS with an automatic certificate for `PLAYGROUND_SITE`,
  compression, a 1 MB request limit, JSON access logs;
- **the playground** on an *internal* Docker network: it can answer Caddy but has no route to the internet. This
  is what keeps programs off the network inside Docker, whose default seccomp profile does not allow the user
  namespaces the service would otherwise use (`"network_isolated": false` in `/api/health` is expected there);
- a **read-only** root file system, `/tmp` as a size-limited tmpfs for the jobs, a volume for snippets and compiled
  programs, all capabilities dropped, `no-new-privileges`, a process limit, memory and CPU limits, an unprivileged
  user (uid 10001), `--trust-proxy` (the client address for the rate limit comes from Caddy);
- a restart policy and a health check (`GET /api/health`); `docker compose stop` ends running jobs and stops
  cleanly.

Settings live in `.env`:

| Variable | Default | |
|---|---|---|
| `PLAYGROUND_SITE` | `localhost` | the public name (Caddy gets its certificate), or `:80` behind another proxy |
| `PLAYGROUND_ORIGIN` | `*` | the docs site allowed to call the API (`Access-Control-Allow-Origin`) |
| `PLAYGROUND_RATE` | 10 | compiles and runs per client per minute |
| `PLAYGROUND_CONCURRENCY` | 2 | jobs at the same time (about 1 GB and one core each) |
| `PLAYGROUND_RUN` | 0 | 1: also run console programs on the server (`POST /api/run`) |

Other options of the service go into the `environment:` of the `playground` service as `PHPN_PLAY_<NAME>`
(`PHPN_PLAY_RUN_TIMEOUT: 5`, `PHPN_PLAY_MAX_SOURCE: 32768`, ...; the list is in
[Options](../tools/playground.md#options)).

**Updating**: `git pull && docker compose up -d --build`. Compiled programs are cached per compiler version, so
nothing stale is served after an update; snippets stay.

**Backups**: the snippets are files in the `playground-data` volume (`snippets/`); `compiled/` is a cache and can
be dropped.

## Fly.io

`deploy/playground/fly.toml` (from `phpn deploy:playground`) builds the same image on Fly's builders. From the phpn
checkout:

```bash
fly launch --no-deploy --copy-config --config deploy/playground/fly.toml
fly volumes create playground_data --size 1 --config deploy/playground/fly.toml
fly deploy --config deploy/playground/fly.toml --dockerfile tools/playground/Dockerfile .
```

Fly terminates TLS and sets `X-Forwarded-For` (the file sets `PHPN_PLAY_TRUST_PROXY`); the snippets live on the
volume; machines stop when idle and start on the next request (the first compile after a cold start takes a few
seconds longer). Fly machines are small VMs: check what isolation they give with
`fly ssh console -C "php /opt/phpn/bin/phpn playground --check"`. They have outbound network access, so keep
`PLAYGROUND_RUN` off unless `network_namespace` is `true` there.

## Render

Create a **Web Service** from the repository with the **Docker** runtime:

- Dockerfile path: `tools/playground/Dockerfile`, Docker build context: `.`
- Docker command: leave empty (the image's entry point); Render finds port 8090
- Environment: `PHPN_PLAY_ORIGIN=https://you.github.io`, `PHPN_PLAY_TRUST_PROXY=1`, optionally `PHPN_PLAY_RATE`
- Health check path: `/api/health`
- a persistent disk at `/var/lib/phpn-playground/data` (paid plans) keeps share links across deploys; without one
  they last until the next deploy, while links with the code inside (`#code=`) always work

Pick an instance with at least 2 GB of memory (or set `PHPN_PLAY_CONCURRENCY=1`). As on Fly, Render containers have
outbound network access: leave server runs off there.

## Connecting the documentation

Point the docs at the service: set the repository variable `PLAYGROUND_URL` (Settings → Secrets and variables →
Actions → Variables) to its public URL. The docs workflow writes it into `demos/config.json`, and the playground
uses it by default: edited programs compile there, **Share** makes short links, and with `PLAYGROUND_RUN=1` a
*Run on the server* choice appears. Without it the docs stay a static site: the pre-built examples run, and share
links carry the code in the URL. A visitor can also pick a service with `playground/?server=https://play.example.com`.

## Checking a deployment

The HTTP part of the test suite runs against any instance:

```bash
php tests/playground.php --url https://play.example.com
```

It compiles, checks the compile cache, a compile error, the size limits, CORS, shares and fetches a snippet and,
when the service runs programs, the time, output and memory limits and that a program reads no host files and
reaches no network. It makes about ten jobs, so the rate limit should allow that many per minute.

What was verified for this page: the image builds from `tools/playground/Dockerfile` and the compose file above runs
it read-only behind Caddy on an internal network, where the suite above passes (26 checks) and the container cannot
resolve or reach outside hosts; four simultaneous jobs with `concurrency` 2 run two at a time.
