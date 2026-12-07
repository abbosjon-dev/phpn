# Deploying the playground

The [playground service](../tools/playground.md) (`phpn playground`) compiles PHP to WebAssembly for the
[playground](../playground.md), stores share links and, optionally, runs console programs on the server. This page
puts it on the internet: on Fly.io (by hand or from GitHub Actions), on a server of your own with Docker and Caddy,
or on Render, and then connects the documentation site to it.

![The playground service running from its Docker image: a program compiled by the service and run on the server](../screenshots/playground-service.png)

Whatever the host, the service runs from the image in `tools/playground/Dockerfile`: emscripten, PHP (CLI and
php-fpm), Caddy, phpn, the wasm PCRE2/SQLite libraries and warm caches. No secrets are involved.

```bash
docker build -f tools/playground/Dockerfile -t phpn-playground .     # from the phpn checkout, ~10 minutes the first time
```

| | What it needs |
|---|---|
| CPU | a compile uses one core for 2–10 s; `concurrency` jobs run at once (default 2) |
| Memory | about 1 GB per running compile; 3–4 GB for the default `concurrency` 2 |
| Disk | the image (~3.5 GB, mostly emscripten), a small volume for snippets and compiled programs (256 MB each at most) |
| Network | inbound HTTPS only. The service needs no outbound access at all |

## Reproducible builds

Two builds of the same commit get the same tools:

| What | Pinned to | Where |
|---|---|---|
| emscripten (base image) | `emscripten/emsdk:7.0.3@sha256:703408bd…44a11` (version and multi-arch digest) | `EMSDK_VERSION`, `EMSDK_DIGEST` in `tools/playground/Dockerfile` |
| emscripten in CI | `mymindstorm/setup-emsdk` with `version: 7.0.3`, the same release | every workflow that sets up emsdk; `tests/deploy.php` checks they match the image |
| PHP, php-fpm, Caddy (internal), tini | the Ubuntu 24.04 archive as of `UBUNTU_SNAPSHOT` (`20261201T000000Z`, snapshot.ubuntu.com) | `tools/playground/Dockerfile` |
| PCRE2 10.44, SQLite 3.46.1 | release archives checked against their SHA-256 | `tools/playground/Dockerfile` |
| Caddy (TLS front, compose) | `caddy:2.11.9@sha256:4851e54a…4a75b` | `tools/playground/docker-compose.yml` |
| flyctl (GitHub Actions) | 0.5.27 | `.github/workflows/playground-deploy.yml` |

To move to a newer emscripten, change `EMSDK_VERSION` and `EMSDK_DIGEST` together (`docker buildx imagetools
inspect emscripten/emsdk:<version>` prints the digest) and the `version:` of the workflows; `php tests/deploy.php
--quick` fails until they agree. A newer `UBUNTU_SNAPSHOT` (any date) picks up Ubuntu's security updates.

## Deploy to Fly.io

Fly.io runs the image as one small VM with a volume for the share links, stops it when nobody uses the
playground and starts it again on the next request. The configuration is `fly.toml` at the repository root
(app `phpn`, region `fra`; the build context is the repository root, the image `tools/playground/Dockerfile`):

- `[http_service]` on port 8090 with HTTPS, `auto_stop_machines = "stop"`, `min_machines_running = 0`, and a
  request concurrency limit;
- a health check, `GET /api/health`, every 30 s;
- `[[mounts]]`: the volume `playground_data` at `/var/lib/phpn-playground/data` (snippets and compiled programs
  survive deploys and restarts);
- `[[vm]]`: `shared-cpu-2x` with 4 GB, enough for the default two jobs at a time. The minimum that works is
  **2 GB with `PHPN_PLAY_CONCURRENCY=1`** (measured: the test suite peaks at about 0.4 GB with one job; large UI
  programs need more). Fly's default of 256 MB cannot run emscripten at all;
- `PHPN_PLAY_TRUST_PROXY=1`, so the rate limit counts visitors, not Fly's proxy.

Fly starts images as root and mounts a fresh volume owned by root: the image's entry point
(`tools/playground/entrypoint.sh`) hands the volume to the service user and then drops to it (uid 10001, no
capabilities, `no_new_privs`) before anything else runs.

### Launch from GitHub (Fly UI)

Fly.io's dashboard can create the app straight from the repository: **Launch an App → Launch from GitHub**, pick
the repository and the branch `main`. It reads `fly.toml` at the repository root. In that dialog, check or change:

| Setting | Set it to | Why |
|---|---|---|
| App name | `phpn` (or any free name; then also set the repository variable `FLY_APP`) | `fly.toml` says `phpn` |
| Organization | Personal | |
| Region | Frankfurt, Germany (`fra`) | `primary_region` in `fly.toml`; the volume is created there |
| Internal port | `8090` | where Caddy + php-fpm listen inside the image |
| Machine size / VM | `shared-cpu-2x`, **4 GB** memory (at least 2 GB, then add `PHPN_PLAY_CONCURRENCY=1`) | the default 256 MB is far too small for compiling |
| Environment variables | `PHPN_PLAY_ORIGIN=https://<you>.github.io` (the docs site); keep `PHPN_PLAY_TRUST_PROXY=1` | CORS; per-visitor rate limit behind Fly's proxy |
| Postgres, Redis, Tigris and other add-ons | none | the service needs no database |
| Dockerfile / build | leave as detected: `tools/playground/Dockerfile`, context the repository root | |

The volume `playground_data` (1 GB, for share links) is created on the first deploy from `[[mounts]]`; if the
dialog asks, keep one machine (a volume belongs to one machine). The first build takes about 10 minutes (the image
is ~3.5 GB, mostly emscripten). Then open `https://phpn.fly.dev/api/health`.

After that, deploys run from GitHub Actions (below) or `fly deploy --ha=false` from a checkout.

### What the repository owner does once

1. Create a Fly.io account and install flyctl (`curl -L https://fly.io/install.sh | sh`), then `fly auth login`.
2. Create the app and its volume (skip this when the app was made with *Launch from GitHub* above). The app name
   is global on Fly.io; if `phpn` is taken, pick another and use it everywhere below (and as the repository
   variable `FLY_APP`):

    ```bash
    fly apps create phpn
    fly volumes create playground_data --size 1 --region fra --app phpn --yes
    ```

    The volume's region must be the `primary_region` of `fly.toml` (`fra`; change both to move it).

3. Create a deploy token for that app and store it as a repository secret:

    ```bash
    fly tokens create deploy --app phpn --expiry 8760h
    ```

    GitHub → the repository → Settings → Secrets and variables → Actions → **New repository secret**: name
    `FLY_API_TOKEN`, value: the whole token (it starts with `FlyV1 `).

4. Optional repository **variables** (same page, *Variables* tab): `FLY_APP` (the app name, default
   `phpn`), `PLAYGROUND_ORIGIN` (the docs site allowed to call the API, e.g.
   `https://abbosjon-dev.github.io`; default `*`), `PLAYGROUND_RUN` (`1` to run programs on the server; see below).

### Deploying

GitHub → Actions → **playground-deploy** → *Run workflow* (or push a tag `v*`). The workflow
`.github/workflows/playground-deploy.yml`:

1. builds the image from `tools/playground/Dockerfile` (with the build cache of earlier runs);
2. checks it: starts it as the compose file does (unprivileged, read-only, with server runs) and runs
   `php tests/playground.php --url` against it, then starts it as Fly does (as root on an empty root-owned
   volume) and checks that the volume is handed over and nothing but `tini` runs as root;
3. pushes it to the GitHub Container Registry: `ghcr.io/<owner>/phpn-playground:sha-<commit>` (and `:<tag>`,
   `:latest` for tags);
4. only when the `FLY_API_TOKEN` secret exists: copies the image to Fly's registry, creates the volume if it is
   missing, runs `flyctl deploy --image ... --config fly.toml --ha=false` and waits for
   `https://<app>.fly.dev/api/health`. Without the secret this job is skipped and the run still succeeds.

From your own machine instead (flyctl logged in; the image is built on Fly's builders from your checkout):

```bash
bin/phpn deploy:playground --fly --app phpn --region fra --origin https://you.github.io   # writes deploy/playground/fly.toml, prints the steps
bin/phpn deploy:playground --fly --app phpn --deploy --dry-run                           # shows the flyctl commands
bin/phpn deploy:playground --fly --app phpn --deploy                                     # creates app + volume if missing, deploys, checks /api/health
```

`--image ghcr.io/<owner>/phpn-playground:<tag>` deploys an image built by the workflow instead of building one;
`--org` picks the Fly organization (default `personal`); `--concurrency 3` and more choose a bigger machine. The
plain commands work as well, from the repository root (the build context):

```bash
fly deploy --ha=false
curl https://phpn.fly.dev/api/health
```

### After the first deploy

- `curl https://<app>.fly.dev/api/health` shows the limits and `"network_isolated"`;
  `fly ssh console -C "php /opt/phpn/bin/phpn playground --check"` prints what isolation the VM offers.
- Set `PLAYGROUND_URL` to `https://<app>.fly.dev` (see [Connecting the documentation](#connecting-the-documentation)).
- `php tests/playground.php --url https://<app>.fly.dev` runs the HTTP checks against it (about ten jobs: the
  rate limit, 10 per minute, allows them).
- `fly logs --app <app>` shows the JSON request log; `fly scale count 1` keeps one machine (a volume belongs to
  one machine).

**Server runs on Fly.io.** Fly machines have outbound network access. With `PLAYGROUND_RUN=1` the workflow (and
`deploy:playground --fly --run`) also sets `PHPN_PLAY_NETWORK=require`: the service then refuses to start unless
every compile and run gets a network namespace of its own (no interface at all). If the health check fails after
turning it on, the VM does not allow user namespaces: leave server runs off (programs still run in the visitors'
browsers).

**Costs.** One `shared-cpu-2x` machine with 4 GB, billed while it runs (it stops when idle), a 1 GB volume and the
image in Fly's registry; Fly's pricing page has the current numbers.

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
`playground.env.example`). To use the image the workflow published instead of building one, set
`PLAYGROUND_IMAGE=ghcr.io/<owner>/phpn-playground:<tag>` in `.env` and run `docker compose up -d` without
`--build`. The compose file sets up:

- **Caddy** in front (pinned by digest), the only published container: HTTPS with an automatic certificate for
  `PLAYGROUND_SITE`, compression, a 1 MB request limit, JSON access logs;
- **the playground** on an *internal* Docker network: it can answer Caddy but has no route to the internet. This
  is what keeps programs off the network inside Docker, whose default seccomp profile does not allow the user
  namespaces the service would otherwise use (`"network_isolated": false` in `/api/health` is expected there);
- a **read-only** root file system, `/tmp` as a size-limited tmpfs for the jobs, a volume for snippets and compiled
  programs, all capabilities dropped, `no-new-privileges`, a process limit (`pids_limit`), memory and CPU limits,
  the unprivileged user 10001 from the start, `--trust-proxy` (the client address for the rate limit comes from
  Caddy);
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
| `PLAYGROUND_IMAGE` | `phpn-playground` | the image (built by `--build`, or a published one) |

Other options of the service go into the `environment:` of the `playground` service as `PHPN_PLAY_<NAME>`
(`PHPN_PLAY_RUN_TIMEOUT: 5`, `PHPN_PLAY_MAX_SOURCE: 32768`, ...; the list is in
[Options](../tools/playground.md#options)).

**Updating**: `git pull && docker compose up -d --build`. Compiled programs are cached per compiler version, so
nothing stale is served after an update; snippets stay.

**Backups**: the snippets are files in the `playground-data` volume (`snippets/`); `compiled/` is a cache and can
be dropped.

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

## Security and abuse

The run endpoint and the compiler are sandboxed as described in
[Security model](../tools/playground.md#security-model); in short, per job: wall-clock and CPU-time limits, an
address-space limit (compiles) and a WebAssembly memory cap (runs), an output cap, a file-size and open-files
limit, a process/thread limit inside the job's own user namespace, no network (a network namespace, or the
internal Docker network), no host files (`open_basedir` for the compiler; MEMFS and node's permission model for
runs). Per client: `--rate` jobs a minute (IPv6 counted by /64, the client read safely from `X-Forwarded-For`
behind the proxy), a separate share budget; globally: `--concurrency` jobs and a bounded queue. What remains and
what to do about it is in [Rate limits and abuse](../tools/playground.md#rate-limits-and-abuse).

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
when the service runs programs, the time, output, input and memory limits and that a program reads no host files
and reaches no network. It makes about ten jobs, so the rate limit should allow that many per minute.

What was verified for this page (locally, without a Fly.io account): the image builds from
`tools/playground/Dockerfile` with the pinned versions; started as Fly starts it (as root, a fresh root-owned
volume, user namespaces available) it hands the volume to uid 10001, runs php-fpm, Caddy and the jobs as that user,
and passes `tests/playground.php --url` (27 checks, with server runs and `PHPN_PLAY_NETWORK=require`); behind a
proxy each client gets its own rate-limit budget; with 2 GB of memory, one CPU and `PHPN_PLAY_CONCURRENCY=1` the
suite passes with a peak of about 0.4 GB; `fly.toml` and the generated copies pass
`flyctl config validate --strict`; the workflow passes actionlint. The Fly.io deploy itself needs the account and
token above.
