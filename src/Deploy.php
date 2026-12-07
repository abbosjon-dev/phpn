<?php

declare(strict_types=1);

namespace Phpn;

/**
 * Deployment and release tooling (docs/deploy/*.md):
 *   phpn deploy:docker [server.php]     Dockerfile (static musl binary on an empty image, or Debian + the libraries ldd lists)
 *   phpn deploy:systemd [server.php]    systemd service + socket units, environment file (hardened, zero-downtime reload)
 *   phpn deploy:fly [server.php]        fly.toml (+ Dockerfile)
 *   phpn deploy <user@host> [server.php] [--dry-run]   build, upload, switch releases/<ts> -> current, migrate, reload
 *   phpn package [main.php] --target linux|windows|macos   desktop packages (tar.gz/AppImage, zip + Inno Setup, .app/.dmg)
 *   phpn release:keygen / release:feed  update signing key, update feed for Phpn\Update (lib/Update.php)
 *   phpn android:keystore               release keystore (keytool)
 * Settings come from options, then phpn.json ("version", "build", "app", "android", "ios", "deploy"), then defaults.
 */
final class Deploy
{
    public const PHPN_GIT = 'https://github.com/abbosjon-dev/phpn.git';

    /** @var list<string> output lines (tests read them; the CLI prints them) */
    public static array $log = [];

    // ---------------------------------------------------------------- project

    /**
     * Project facts for an entry file: root, entry (relative to the root), name (slug), title, version, build number
     * and the phpn.json contents.
     * @return array{root: string, entry: string, name: string, title: string, version: string, build: int, json: array}
     */
    public static function project(string $entry): array
    {
        if (!is_file($entry)) {
            throw new CompileError("file not found: $entry");
        }
        $root = Driver::projectRootFor($entry);
        $json = is_file("$root/phpn.json") ? (array)json_decode((string)file_get_contents("$root/phpn.json"), true) : [];
        $abs = realpath($entry) ?: $entry;
        $rel = str_starts_with($abs, "$root/") ? substr($abs, strlen($root) + 1) : basename($entry);
        $raw = (string)($json['deploy']['name'] ?? ($json['name'] ?? basename($root)));
        $name = self::slug(str_contains($raw, '/') ? substr($raw, strrpos($raw, '/') + 1) : $raw);
        $version = (string)($json['version'] ?? '0.1.0');
        return [
            'root' => $root,
            'entry' => $rel,
            'name' => $name,
            // a display name usable in file names (.exe, .app, .desktop); "description" is a sentence, not a name
            'title' => trim(preg_replace('#[/\\\\:*?"<>|]+#', '-', (string)($json['app']['name'] ?? ucfirst($name))), ' .-') ?: ucfirst($name),
            'version' => $version,
            'build' => (int)($json['build'] ?? self::buildNumber($version)),
            'json' => $json,
        ];
    }

    private static function copyFile(string $from, string $to): void
    {
        if (!@copy($from, $to)) {
            throw new CompileError("cannot copy $from to $to");
        }
    }

    /** 1.2.3 -> 10203 (a monotonically growing versionCode / CFBundleVersion when phpn.json has no "build") */
    public static function buildNumber(string $version): int
    {
        if (!preg_match('/^v?(\d+)(?:\.(\d+))?(?:\.(\d+))?/', $version, $m)) {
            return 1;
        }
        return max(1, (int)$m[1] * 10000 + (int)($m[2] ?? 0) * 100 + (int)($m[3] ?? 0));
    }

    public static function slug(string $s): string
    {
        $s = strtolower(trim((string)preg_replace('/[^A-Za-z0-9]+/', '-', $s), '-'));
        return $s !== '' ? $s : 'app';
    }

    /** writes files under $dir; existing files are kept unless $force. @return list<string> written relative paths */
    public static function write(string $dir, array $files, bool $force = false): array
    {
        $done = [];
        foreach ($files as $rel => $content) {
            $path = "$dir/$rel";
            if (is_file($path) && !$force) {
                self::$log[] = "Kept:    $rel (exists; --force overwrites)";
                continue;
            }
            @mkdir(dirname($path), 0777, true);
            if (file_put_contents($path, $content) === false) {
                throw new CompileError("cannot write $path");
            }
            if (str_ends_with($rel, '.sh')) {
                chmod($path, 0755);
            }
            self::$log[] = "Created: $rel";
            $done[] = $rel;
        }
        return $done;
    }

    // ---------------------------------------------------------------- Docker

    /** modules the entry needs (compiles it to C, nothing is built) */
    public static function modules(Driver $d, string $entry): array
    {
        $d->compileToC($entry);
        return array_keys($d->modules);
    }

    /**
     * Dockerfile + .dockerignore. base: static (Alpine, musl, -static, runs FROM scratch: only SQLite/PCRE2 are linked),
     * debian (glibc; the shared libraries ldd lists are copied onto distroless/base), auto (static when possible).
     * @param array{base?: string, port?: int, ref?: string, modules?: list<string>} $o
     * @return array<string, string>
     */
    public static function docker(array $p, array $o = []): array
    {
        $mods = $o['modules'] ?? [];
        $dynamic = array_values(array_intersect($mods, ['curl', 'pdo_pgsql', 'pdo_mysql', 'ui']));
        $base = $o['base'] ?? 'auto';
        if ($base === 'auto') {
            $base = $dynamic ? 'debian' : 'static';
        }
        if (!in_array($base, ['static', 'debian'], true)) {
            throw new CompileError("deploy:docker --base: auto, static or debian (got $base)");
        }
        if ($base === 'static' && $dynamic) {
            throw new CompileError('deploy:docker --base static: ' . implode(', ', $dynamic) . ' cannot be linked statically yet — use --base debian');
        }
        $port = (int)($o['port'] ?? 8080);
        $ref = (string)($o['ref'] ?? 'main');
        $entry = $p['entry'];
        $name = $p['name'];
        $head = "# syntax=docker/dockerfile:1\n"
            . "# Generated by `phpn deploy:docker` ($base). Build and run:\n"
            . "#   docker build -t $name .\n"
            . "#   docker run -p $port:$port -v $name-data:/data $name\n"
            . "# phpn itself comes from GitHub; a local checkout instead: docker build --build-context phpn=/path/to/phpn -t $name .\n"
            . "# Health: GET /up (\$server->health() in $entry); the container checks it with `server --health`.\n\n"
            . "FROM scratch AS phpn\nADD " . self::PHPN_GIT . "#$ref /\n\n";
        $tail = "USER 65532:65532\nWORKDIR /data\nENV PORT=$port\nEXPOSE $port\nVOLUME [\"/data\"]\n"
            . "# SIGTERM: the server stops accepting, finishes the requests in progress and exits\nSTOPSIGNAL SIGTERM\n"
            . "HEALTHCHECK --interval=30s --timeout=5s --start-period=10s --retries=3 CMD [\"/app/server\", \"--health\"]\n"
            . "ENTRYPOINT [\"/app/server\"]\n";
        if ($base === 'static') {
            $df = $head
                . "# build: one static binary (musl libc, SQLite and PCRE2 linked in)\n"
                . "FROM alpine:3.20 AS build\n"
                . "RUN apk add --no-cache php83 php83-mbstring php83-ctype php83-tokenizer gcc musl-dev pcre2-dev sqlite-dev sqlite-static ca-certificates\n"
                . "COPY --from=phpn / /opt/phpn\nWORKDIR /src\nCOPY . .\n"
                . "RUN mkdir -p /out/app /out/data /out/tmp && chmod 1777 /out/tmp \\\n"
                . "    && CFLAGS=-static php83 /opt/phpn/bin/phpn build " . escapeshellarg($entry) . " -o /out/app/server\n\n"
                . "# run: an empty image with the binary, CA certificates (https:// clients), /data and /tmp\n"
                . "FROM scratch\n"
                . "COPY --from=build /etc/ssl/certs/ca-certificates.crt /etc/ssl/certs/ca-certificates.crt\n"
                . "COPY --from=build /out/app /app\n"
                . "COPY --from=build /out/tmp /tmp\n"
                . "COPY --from=build --chown=65532:65532 /out/data /data\n"
                . $tail;
        } else {
            $pkgs = ['php-cli', 'gcc', 'libc6-dev', 'libpcre2-dev', 'libsqlite3-dev', 'ca-certificates'];
            $pkgs = array_merge($pkgs, in_array('curl', $mods, true) ? ['libcurl4-openssl-dev'] : [],
                in_array('pdo_pgsql', $mods, true) ? ['libpq-dev'] : [], in_array('pdo_mysql', $mods, true) ? ['libmariadb-dev'] : []);
            $df = $head
                . "# build: glibc binary; the shared libraries it needs (ldd) are copied next to it\n"
                . "FROM debian:bookworm-slim AS build\n"
                . "RUN apt-get update && apt-get install -y --no-install-recommends " . implode(' ', $pkgs) . " \\\n"
                . "    && rm -rf /var/lib/apt/lists/*\n"
                . "COPY --from=phpn / /opt/phpn\nWORKDIR /src\nCOPY . .\n"
                . "RUN mkdir -p /out/app /out/data && php /opt/phpn/bin/phpn build " . escapeshellarg($entry) . " -o /out/app/server \\\n"
                . "    && lib=/out/usr/lib/\$(gcc -dumpmachine) && mkdir -p \"\$lib\" \\\n"
                . "    && ldd /out/app/server | awk '\$2 == \"=>\" && \$3 ~ /^\\// {print \$1, \$3}' | while read so path; do \\\n"
                . "         case \"\$so\" in libc.so*|libm.so*|ld-linux*|libpthread.so*|libdl.so*|librt.so*) continue;; esac; \\\n"
                . "         cp -L \"\$path\" \"\$lib/\$so\"; done \\\n"
                . "    && ls \"\$lib\"\n\n"
                . "# run: distroless (glibc, CA certificates, no shell) + the copied libraries\n"
                . "FROM gcr.io/distroless/base-debian12:nonroot\n"
                . "COPY --from=build /out/usr /usr\n"
                . "COPY --from=build /out/app /app\n"
                . "COPY --from=build --chown=65532:65532 /out/data /data\n"
                . $tail;
        }
        $ignore = "# Generated by `phpn deploy:docker`: what the image build does not need\n"
            . ".git\n.github\n*.db\n*.db-journal\n*.db-wal\n*.db-shm\n*.apk\n*.aab\n*.ipa\nbuild/\ndist/\nnode_modules/\n.phpn-*\n.env\n.env.*\n"
            . "Dockerfile\n.dockerignore\n";
        return ['Dockerfile' => $df, '.dockerignore' => $ignore];
    }

    // ---------------------------------------------------------------- systemd

    /**
     * systemd units for a server deployed to <dir>/current (phpn deploy): <name>.service (hardened, graceful stop,
     * ExecReload = SIGHUP: zero-downtime reload), <name>.socket (socket activation: the port stays open across
     * restarts), <name>.env (environment file template), install.sh (user, directories, units).
     * @param array{dir?: string, user?: string, port?: int|string, socket?: bool, workers?: int} $o
     * @return array<string, string>
     */
    public static function systemd(array $p, array $o = []): array
    {
        $name = $p['name'];
        $dir = rtrim((string)($o['dir'] ?? ($p['json']['deploy']['dir'] ?? "/srv/$name")), '/');
        $user = (string)($o['user'] ?? $name);
        $port = (string)($o['port'] ?? 8080);
        $socket = $o['socket'] ?? true;
        $svc = "# Generated by `phpn deploy:systemd`. Install: sudo sh install.sh (or see docs/deploy/server.md)\n"
            . "# Logs: journalctl -u $name -f    Reload (zero downtime): systemctl reload $name\n"
            . "[Unit]\n"
            . "Description={$p['title']} (phpn server)\n"
            . "Documentation=https://abbosjon-dev.github.io/phpn/deploy/server/\n"
            . "After=network-online.target\nWants=network-online.target\n"
            . ($socket ? "Requires=$name.socket\nAfter=$name.socket\n" : '')
            . "\n[Service]\n"
            . "Type=simple\n"
            . "User=$user\nGroup=$user\n"
            . "# data (SQLite files, uploads) lives in shared/, the binary in current/ (a symlink to releases/<time>)\n"
            . "WorkingDirectory=$dir/shared\n"
            . "Environment=PORT=$port\n"
            . "EnvironmentFile=-$dir/shared/.env\n"
            . "ExecStart=$dir/current/server\n"
            . "# SIGHUP: finish the requests in progress, then run current/server again with the same listening socket\n"
            . "ExecReload=/bin/kill -HUP \$MAINPID\n"
            . "# SIGTERM: stop accepting, finish the requests in progress (up to 10 s), exit\n"
            . "KillSignal=SIGTERM\nTimeoutStopSec=30\n"
            . "Restart=on-failure\nRestartSec=2\n"
            . "LogsDirectory=$name\n"
            . "LimitNOFILE=65536\n"
            . "UMask=0027\n"
            . "\n# hardening (systemd-analyze security $name)\n"
            . "NoNewPrivileges=yes\nProtectSystem=strict\nReadWritePaths=$dir/shared\nProtectHome=yes\nPrivateTmp=yes\nPrivateDevices=yes\n"
            . "ProtectKernelTunables=yes\nProtectKernelModules=yes\nProtectKernelLogs=yes\nProtectControlGroups=yes\nProtectClock=yes\n"
            . "ProtectHostname=yes\nProtectProc=invisible\nRestrictSUIDSGID=yes\nRestrictRealtime=yes\nRestrictNamespaces=yes\n"
            . "LockPersonality=yes\nRemoveIPC=yes\n"
            . "# PCRE2 falls back from its JIT to the interpreter under this setting\nMemoryDenyWriteExecute=yes\n"
            . "SystemCallArchitectures=native\nSystemCallFilter=@system-service\nSystemCallErrorNumber=EPERM\n"
            . "RestrictAddressFamilies=AF_INET AF_INET6 AF_UNIX\n"
            . ($socket ? "# the socket unit binds the port (even 80/443), the service needs no capabilities\nCapabilityBoundingSet=\n"
                : "# binding a port below 1024 without root needs: AmbientCapabilities=CAP_NET_BIND_SERVICE\nCapabilityBoundingSet=CAP_NET_BIND_SERVICE\n")
            . "\n[Install]\nWantedBy=multi-user.target\n";
        $files = ["$name.service" => $svc];
        if ($socket) {
            $files["$name.socket"] = "# Generated by `phpn deploy:systemd`: systemd holds the listening socket, so connections wait\n"
                . "# in the kernel queue during restarts and reloads instead of being refused (the server takes fd 3: LISTEN_FDS)\n"
                . "[Unit]\nDescription={$p['title']} socket\n\n"
                . "[Socket]\nListenStream=$port\n# ListenStream=0.0.0.0:80\nNoDelay=true\nBacklog=511\nReusePort=false\n\n"
                . "[Install]\nWantedBy=sockets.target\n";
        }
        $files["$name.env"] = "# $dir/shared/.env — read by systemd at every (re)start; keep it private: chmod 600, owner $user\n"
            . "# Never commit real values. PORT comes from the unit (socket activation: the socket unit decides the port).\n"
            . "# PHPN_DB=$dir/shared/app.db          (overrides new Server(db: ...): a path or a DSN, e.g. pgsql:host=...;dbname=...)\n"
            . "# PHPN_WORKERS=" . (int)($o['workers'] ?? 2) . "                         (worker processes)\n"
            . "# APP_KEY=                             (sessions/tokens: head -c 32 /dev/urandom | base64)\n";
        $files['install.sh'] = "#!/bin/sh\n"
            . "# Generated by `phpn deploy:systemd`: run once on the server as root (idempotent). Then deploy: phpn deploy <user@host>\n"
            . "set -eu\n"
            . "id -u $user >/dev/null 2>&1 || useradd --system --home-dir $dir --shell /usr/sbin/nologin $user\n"
            . "mkdir -p $dir/releases $dir/shared\n"
            . "chown $user:$user $dir/shared\nchmod 750 $dir/shared\n"
            . "[ -f $dir/shared/.env ] || install -m 600 -o $user -g $user $name.env $dir/shared/.env\n"
            . "install -m 644 $name.service /etc/systemd/system/$name.service\n"
            . ($socket ? "install -m 644 $name.socket /etc/systemd/system/$name.socket\n" : '')
            . "systemctl daemon-reload\n"
            . ($socket ? "systemctl enable $name.socket $name.service\n" : "systemctl enable $name.service\n")
            . "echo \"installed: $name (deploy a release, then: systemctl start " . ($socket ? "$name.socket " : '') . "$name)\"\n";
        return $files;
    }

    // ---------------------------------------------------------------- Fly.io

    /** fly.toml (the Dockerfile from deploy:docker builds on Fly's builders). @return array<string, string> */
    public static function fly(array $p, array $o = []): array
    {
        $name = (string)($o['app'] ?? $p['name']);
        $region = (string)($o['region'] ?? 'ams');
        $port = (int)($o['port'] ?? 8080);
        $toml = "# Generated by `phpn deploy:fly`. First time: fly launch --no-deploy --copy-config && fly volumes create {$p['name']}_data --size 1\n"
            . "# Deploy: fly deploy    Logs: fly logs\n"
            . "app = \"$name\"\nprimary_region = \"$region\"\nkill_signal = \"SIGTERM\"\nkill_timeout = 30\n\n"
            . "[build]\n  dockerfile = \"Dockerfile\"\n\n"
            . "[env]\n  PORT = \"$port\"\n\n"
            . "[http_service]\n  internal_port = $port\n  force_https = true\n  auto_stop_machines = \"stop\"\n"
            . "  auto_start_machines = true\n  min_machines_running = 0\n\n"
            . "  [[http_service.checks]]\n    grace_period = \"10s\"\n    interval = \"15s\"\n    method = \"GET\"\n"
            . "    path = \"/up\"\n    timeout = \"5s\"\n\n"
            . "# SQLite and other files: a volume at /data (the image's working directory)\n"
            . "[[mounts]]\n  source = \"{$p['name']}_data\"\n  destination = \"/data\"\n\n"
            . "[[vm]]\n  memory = \"256mb\"\n  cpu_kind = \"shared\"\n  cpus = 1\n";
        return ['fly.toml' => $toml];
    }

    // ---------------------------------------------------------------- the playground service

    /**
     * `phpn deploy:playground`: the files to run the playground service (src/Tools/Playground.php) on a server:
     * docker-compose.yml (the service on an internal network + Caddy with TLS), Caddyfile, .env and fly.toml.
     * $phpn is the phpn checkout the image is built from; $dir the directory the files go to (fly.toml names the
     * Dockerfile relative to itself).
     * @param array{site?: string, origin?: string, rate?: int, concurrency?: int, run?: bool, app?: string, region?: string} $o
     * @return array<string, string>
     */
    public static function playground(string $phpn, array $o = [], string $dir = 'deploy/playground'): array
    {
        $site = (string)($o['site'] ?? 'play.example.com');
        $origin = (string)($o['origin'] ?? '*');
        $rate = (int)($o['rate'] ?? 10);
        $conc = (int)($o['concurrency'] ?? 2);
        $run = !empty($o['run']);
        $compose = (string)@file_get_contents("$phpn/tools/playground/docker-compose.yml");
        $caddy = (string)@file_get_contents("$phpn/tools/playground/Caddyfile");
        if ($compose === '' || $caddy === '') {
            throw new CompileError("deploy:playground: $phpn/tools/playground/ is missing (a phpn checkout is needed)");
        }
        // the generated directory builds the image from this phpn checkout
        $compose = "# Generated by `phpn deploy:playground` from $phpn/tools/playground/docker-compose.yml\n"
            . str_replace(["context: ../..\n", 'cp tools/playground/playground.env.example tools/playground/.env',
                'docker compose -f tools/playground/docker-compose.yml up -d --build'],
                ["context: " . json_encode($phpn, JSON_UNESCAPED_SLASHES) . "\n", 'edit .env', 'docker compose up -d --build'], $compose);
        $env = "# Generated by `phpn deploy:playground` (docker compose reads it)\n"
            . "PLAYGROUND_SITE=$site\nPLAYGROUND_ORIGIN=$origin\nPLAYGROUND_RATE=$rate\nPLAYGROUND_CONCURRENCY=$conc\n"
            . 'PLAYGROUND_RUN=' . ($run ? 1 : 0) . "\n";
        return ['docker-compose.yml' => $compose, 'Caddyfile' => $caddy, '.env' => $env] + self::playgroundFly($phpn, $o, $dir);
    }

    /**
     * fly.toml of the playground service, made from fly.toml (the repository root) with the app name, region and
     * service settings of $o. flyctl reads `[build] dockerfile` relative to the fly.toml, so the path to
     * tools/playground/Dockerfile is written relative to $dir. With `run`, PHPN_PLAY_NETWORK = "require": Fly
     * machines have outbound network access, so the service must not start unless jobs get a network namespace.
     * @return array{'fly.toml': string}
     */
    public static function playgroundFly(string $phpn, array $o = [], string $dir = 'deploy/playground'): array
    {
        $toml = (string)@file_get_contents("$phpn/fly.toml");
        if ($toml === '') {
            throw new CompileError("deploy:playground: $phpn/fly.toml is missing (a phpn checkout is needed)");
        }
        $app = self::slug((string)($o['app'] ?? 'phpn'));
        $region = (string)($o['region'] ?? 'fra');
        if (!preg_match('/^[a-z]{3}$/', $region)) {
            throw new CompileError("deploy:playground: --region takes a Fly region code such as ams, fra or iad (got: $region)");
        }
        $conc = max(1, (int)($o['concurrency'] ?? 2));
        $run = !empty($o['run']);
        $set = function (string $key, string $value) use (&$toml): void {
            $n = 0;
            $toml = (string)preg_replace_callback('/^(\s*' . preg_quote($key, '/') . ' = ).*$/m', fn ($m) => $m[1] . $value, $toml, 1, $n);
            if ($n !== 1) {
                throw new CompileError("deploy:playground: fly.toml has no `$key = ...` line");
            }
        };
        $str = fn (string $v): string => (string)json_encode($v, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $set('app', $str($app));
        $set('primary_region', $str($region));
        $set('dockerfile', $str(self::relativePath(self::absolute($dir), "$phpn/tools/playground/Dockerfile")));
        $set('ignorefile', $str(self::relativePath(self::absolute($dir), "$phpn/tools/playground/Dockerfile.dockerignore")));
        $set('PHPN_PLAY_ORIGIN', $str((string)($o['origin'] ?? '*')));
        $set('PHPN_PLAY_RATE', $str((string)(int)($o['rate'] ?? 10)));
        $set('PHPN_PLAY_CONCURRENCY', $str((string)$conc));
        $set('PHPN_PLAY_RUN', $str($run ? '1' : '0') . ($run ? "\n  PHPN_PLAY_NETWORK = \"require\"" : ''));
        $set('soft_limit', (string)($conc * 4));
        $set('hard_limit', (string)($conc * 8));
        // about 1 GB per running compile plus the service: shared-cpu-2x goes up to 4 GB, shared-cpu-4x to 8 GB
        $set('size', $str($conc <= 2 ? 'shared-cpu-2x' : 'shared-cpu-4x'));
        $set('memory', $str(min(8, max(2, $conc * 2)) . 'gb'));
        // the comment of the template describes it; the copy says where it came from
        $toml = (string)preg_replace('/\A(#[^\n]*\n)+/', '', $toml);
        $head = "# Generated by `phpn deploy:playground --fly` from $phpn/fly.toml\n"
            . "# Deploy: phpn deploy:playground --fly --deploy" . ($dir !== 'deploy/playground' ? " -o $dir" : '') . "   Guide: docs/deploy/playground.md\n";
        return ['fly.toml' => $head . $toml];
    }

    /**
     * The steps of `phpn deploy:playground --fly --deploy`: create the app and the volume when they do not exist
     * yet, deploy (built on Fly's builders from the phpn checkout, or an image built elsewhere: --image) and check
     * /api/health. flyctl is PHPN_FLYCTL or flyctl on the PATH, logged in (fly auth login, or FLY_API_TOKEN).
     * @return list<array{0: string, 1: list<string>}>
     */
    public static function playgroundFlyPlan(string $phpn, string $toml, array $o): array
    {
        $fly = self::command(getenv('PHPN_FLYCTL') ?: 'flyctl');
        $sh = self::shellLine($fly);
        $app = self::shellLine([self::slug((string)($o['app'] ?? 'phpn'))]);
        $region = self::shellLine([(string)($o['region'] ?? 'fra')]);
        $org = self::shellLine([(string)($o['org'] ?? 'personal')]);
        $image = (string)($o['image'] ?? '');
        $deploy = array_merge($fly, ['deploy', $phpn, '--config', $toml, '--app', self::slug((string)($o['app'] ?? 'phpn')),
            '--ha=false'], $image !== '' ? ['--image', $image] : []);
        return [
            ['create the app (unless it exists)', ['sh', '-c', "$sh status --app $app >/dev/null 2>&1 || $sh apps create $app --org $org"]],
            ['create the volume playground_data (unless it exists)', ['sh', '-c', "$sh volumes list --app $app | grep -q playground_data || "
                . "$sh volumes create playground_data --size 1 --region $region --app $app --yes"]],
            [$image !== '' ? "deploy $image" : 'deploy (the image is built on Fly from this phpn checkout)', $deploy],
            ['health check', ['sh', '-c', "for i in 1 2 3 4 5 6; do curl -fsS https://$app.fly.dev/api/health && echo && exit 0; sleep 10; done; exit 1"]],
        ];
    }

    /** a command line to show: words quoted only where needed; `sh -c SCRIPT` as the script itself */
    public static function shellLine(array $argv): string
    {
        if (count($argv) === 3 && $argv[0] === 'sh' && $argv[1] === '-c') {
            return $argv[2];
        }
        return implode(' ', array_map(fn ($a) => preg_match('#^[A-Za-z0-9_./:=@%+,-]+$#', (string)$a) ? $a : escapeshellarg((string)$a), $argv));
    }

    /** $path made absolute against the working directory, without . and .. (it need not exist) */
    private static function absolute(string $path): string
    {
        $out = [];
        foreach (explode('/', str_starts_with($path, '/') ? $path : getcwd() . '/' . $path) as $part) {
            if ($part === '..') {
                array_pop($out);
            } elseif ($part !== '' && $part !== '.') {
                $out[] = $part;
            }
        }
        return '/' . implode('/', $out);
    }

    /** the path of the file $to relative to the directory $from */
    public static function relativePath(string $from, string $to): string
    {
        $a = array_values(array_filter(explode('/', self::absolute($from)), 'strlen'));
        $b = array_values(array_filter(explode('/', self::absolute($to)), 'strlen'));
        $i = 0;
        while ($i < count($a) && $i < count($b) - 1 && $a[$i] === $b[$i]) {
            $i++;
        }
        return str_repeat('../', count($a) - $i) . implode('/', array_slice($b, $i));
    }

    // ---------------------------------------------------------------- phpn deploy (ssh)

    /**
     * The remote steps of `phpn deploy`: each item is [description, argv]. Commands run through PHPN_SSH / PHPN_SCP
     * (default: ssh, scp — e.g. PHPN_SSH="ssh -p 2222 -i ~/.ssh/deploy"), one shell command per ssh call.
     * @param array{host: string, dir: string, service: string, bin: string, release: string, keep?: int,
     *              migrate?: bool, restart?: ?string, health?: bool} $o
     * @return list<array{0: string, 1: list<string>}>
     */
    public static function sshPlan(array $o): array
    {
        $ssh = self::command(getenv('PHPN_SSH') ?: 'ssh');
        $scp = self::command(getenv('PHPN_SCP') ?: 'scp');
        $host = $o['host'];
        $dir = rtrim($o['dir'], '/');
        $rel = "$dir/releases/{$o['release']}";
        $q = fn (string $s) => escapeshellarg($s);
        $remote = fn (string $desc, string $cmd) => [$desc, array_merge($ssh, [$host, $cmd])];
        // the release's own environment for one-off commands: shared/.env, run from shared/ (like the systemd unit)
        $env = 'cd ' . $q("$dir/shared") . ' && set -a && { [ ! -f .env ] || . ./.env; } && set +a';
        $steps = [
            $remote('prepare directories', 'mkdir -p ' . $q($rel) . ' ' . $q("$dir/shared")),
            ['upload ' . basename($o['bin']), array_merge($scp, [$o['bin'], "$host:$rel/server"])],
            $remote('mark executable', 'chmod 755 ' . $q("$rel/server")),
        ];
        if ($o['migrate'] ?? true) {
            $steps[] = $remote('run migrations', "$env && " . $q("$rel/server") . ' --migrate');
        }
        $steps[] = $remote('switch current -> ' . $o['release'],
            'ln -sfn ' . $q($rel) . ' ' . $q("$dir/current.next") . ' && mv -Tf ' . $q("$dir/current.next") . ' ' . $q("$dir/current"));
        $restart = $o['restart'] ?? "sudo -n systemctl reload-or-restart {$o['service']}";
        if ($restart !== null && $restart !== '') {
            $steps[] = $remote('reload the service', $restart);
        }
        if (($o['health'] ?? true) && $restart !== null && $restart !== '') {
            // up to 15 s; on failure the previous release is switched back and reloaded
            $steps[] = $remote('health check (GET /up)', "$env && for i in \$(seq 1 30); do " . $q("$dir/current/server")
                . ' --health >/dev/null 2>&1 && echo healthy && exit 0; sleep 0.5; done; '
                . 'prev=$(ls -1 ' . $q("$dir/releases") . ' | sort | grep -v -x ' . $q($o['release']) . ' | tail -n 1); '
                . 'if [ -n "$prev" ]; then ln -sfn ' . $q("$dir/releases/") . '"$prev" ' . $q("$dir/current.next") . ' && mv -Tf '
                . $q("$dir/current.next") . ' ' . $q("$dir/current") . ' && ' . $restart . '; echo "unhealthy: rolled back to $prev" >&2; '
                . 'else echo unhealthy >&2; fi; exit 1');
        }
        $keep = max(1, (int)($o['keep'] ?? 5));
        $steps[] = $remote("keep the last $keep releases",
            'cd ' . $q("$dir/releases") . ' && ls -1 | sort -r | tail -n +' . ($keep + 1) . ' | while read r; do rm -rf -- "$r"; done; ls -1 | sort | tail -n 3');
        return $steps;
    }

    /** "ssh -p 2222" -> ['ssh', '-p', '2222'] */
    private static function command(string $s): array
    {
        return array_values(array_filter(preg_split('/\s+/', trim($s)) ?: [], fn ($x) => $x !== ''));
    }

    /** prints (dry run) or runs the plan; stops at the first failing step. Returns the exit code. */
    public static function runPlan(array $steps, bool $dryRun): int
    {
        $n = count($steps);
        foreach ($steps as $i => [$desc, $argv]) {
            $line = implode(' ', array_map('escapeshellarg', $argv));
            self::out(sprintf('[%d/%d] %s', $i + 1, $n, $desc));
            self::out("  \$ $line");
            if ($dryRun) {
                continue;
            }
            $proc = proc_open($argv, [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
            if (!is_resource($proc)) {
                self::out("  failed to start: {$argv[0]}");
                return 1;
            }
            $out = stream_get_contents($pipes[1]);
            $err = stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            $code = proc_close($proc);
            foreach (array_filter(explode("\n", rtrim($out . $err))) as $l) {
                self::out("  $l");
            }
            if ($code !== 0) {
                self::out("  step failed (exit $code) — the release was not completed");
                return $code ?: 1;
            }
        }
        self::out($dryRun ? 'dry run: nothing was executed' : 'deployed');
        return 0;
    }

    private static function out(string $s): void
    {
        self::$log[] = $s;
        if (!getenv('PHPN_DEPLOY_QUIET')) {
            echo $s, "\n";
        }
    }

    // ---------------------------------------------------------------- Android / iOS

    /**
     * apk/aab options from phpn.json under the command-line ones: versionName = "version", versionCode = "build"
     * (or 1.2.3 -> 10203), android.package/keystore/alias/targetSdk, app.name/icon. release: a real keystore is
     * required (PHPN_KEYSTORE or android.keystore, passwords in PHPN_KS_PASS / PHPN_KEY_PASS).
     */
    public static function androidOptions(string $entry, array $opt, bool $release): array
    {
        $p = self::project($entry);
        $j = $p['json'];
        $a = (array)($j['android'] ?? []);
        $rel = fn (?string $f) => $f === null || $f === '' || $f[0] === '/' ? $f : $p['root'] . '/' . $f;
        $opt['versionName'] ??= $p['version'];
        $opt['versionCode'] ??= (string)($a['versionCode'] ?? $p['build']);
        if (isset($a['package'])) {
            $opt['package'] ??= (string)$a['package'];
        }
        if (isset($j['app']['icon'])) {
            $opt['icon'] ??= $rel((string)$j['app']['icon']);
        }
        if (isset($a['targetSdk'])) {
            $opt['targetSdk'] ??= (string)$a['targetSdk'];
        }
        $ks = $opt['keystore'] ?? (getenv('PHPN_KEYSTORE') ?: (isset($a['keystore']) ? $rel((string)$a['keystore']) : null));
        if ($release || isset($opt['keystore'])) {
            if ($ks === null) {
                throw new CompileError("--release needs a signing key: --keystore release.jks, PHPN_KEYSTORE or \"android\": {\"keystore\": ...} in phpn.json\n"
                    . '  create one: phpn android:keystore release.jks');
            }
            $opt['keystore'] = $ks;
            $opt['alias'] ??= (string)($a['alias'] ?? 'upload');
        }
        if ($release) {
            if (($opt['package'] ?? 'uz.phpn.app') === 'uz.phpn.app') {
                throw new CompileError('--release: set your own application id (--package com.example.app or "android": {"package": ...})');
            }
            if ((int)($opt['targetSdk'] ?? 34) < 35) {
                self::$log[] = 'note: Google Play asks for a recent target API level for new apps and updates — '
                    . 'set "android": {"targetSdk": 35} (needs that platform in the SDK) after testing on it';
            }
        }
        return $opt;
    }

    /** keytool command for a new release (upload) key; passwords via the PHPN_KS_PASS / PHPN_KEY_PASS environment */
    public static function keystoreCommand(string $file, string $alias, string $dname): array
    {
        return ['keytool', '-genkeypair', '-v', '-keystore', $file, '-alias', $alias, '-keyalg', 'RSA', '-keysize', '4096',
            '-validity', '10000', '-dname', $dname, '-storepass:env', 'PHPN_KS_PASS', '-keypass:env', 'PHPN_KEY_PASS'];
    }

    /**
     * iOS release files next to the Xcode project: exportOptions.plist (app-store-connect, release-testing (ad hoc),
     * enterprise, debugging) and archive.sh (xcodegen, xcodebuild archive, -exportArchive). Needs a Mac with Xcode.
     * @return array<string, string>
     */
    public static function iosRelease(string $target, array $o): array
    {
        $method = (string)($o['method'] ?? 'app-store-connect');
        $aliases = ['app-store' => 'app-store-connect', 'ad-hoc' => 'release-testing', 'development' => 'debugging'];
        $method = $aliases[$method] ?? $method;
        if (!in_array($method, ['app-store-connect', 'release-testing', 'enterprise', 'debugging'], true)) {
            throw new CompileError("ios --export-method: app-store-connect, release-testing (ad-hoc), enterprise or debugging (got $method)");
        }
        $team = $o['team'] ?? null;
        $plist = '<?xml version="1.0" encoding="UTF-8"?>' . "\n"
            . '<!DOCTYPE plist PUBLIC "-//Apple//DTD PLIST 1.0//EN" "http://www.apple.com/DTDs/PropertyList-1.0.dtd">' . "\n"
            . "<plist version=\"1.0\">\n<dict>\n"
            . "\t<key>method</key>\n\t<string>$method</string>\n"
            . ($team !== null ? "\t<key>teamID</key>\n\t<string>" . htmlspecialchars((string)$team, ENT_XML1) . "</string>\n" : '')
            . "\t<key>signingStyle</key>\n\t<string>automatic</string>\n"
            . "\t<key>destination</key>\n\t<string>export</string>\n"
            . ($method === 'app-store-connect' ? "\t<key>uploadSymbols</key>\n\t<true/>\n\t<key>manageAppVersionAndBuildNumber</key>\n\t<false/>\n" : '')
            . ($method === 'release-testing' ? "\t<key>thinning</key>\n\t<string>&lt;none&gt;</string>\n" : '')
            . "</dict>\n</plist>\n";
        $sh = "#!/bin/sh\n"
            . "# Generated by `phpn ios --release`: archive and export on a Mac (Xcode, xcodegen: brew install xcodegen).\n"
            . "# Signing: automatic, with the team in project.yml (phpn ios --team ABCDE12345) and an Apple ID signed in to Xcode,\n"
            . "# or in CI: an App Store Connect API key (-authenticationKeyPath/-authenticationKeyID/-authenticationKeyIssuerID).\n"
            . "#   sh archive.sh            archive + export (exportOptions.plist: $method)\n"
            . "#   UNSIGNED=1 sh archive.sh only an unsigned archive (checks that the project builds for devices)\n"
            . "set -eu\ncd \"\$(dirname \"\$0\")\"\n"
            . "xcodegen\n"
            . "if [ \"\${UNSIGNED:-}\" = 1 ]; then\n"
            . "  xcodebuild -project $target.xcodeproj -scheme $target -configuration Release -destination 'generic/platform=iOS' \\\n"
            . "    -archivePath build/$target.xcarchive CODE_SIGNING_ALLOWED=NO archive\n"
            . "  echo \"unsigned archive: build/$target.xcarchive\"\n  exit 0\nfi\n"
            . "xcodebuild -project $target.xcodeproj -scheme $target -configuration Release -destination 'generic/platform=iOS' \\\n"
            . "  -archivePath build/$target.xcarchive -allowProvisioningUpdates archive\n"
            . "xcodebuild -exportArchive -archivePath build/$target.xcarchive -exportOptionsPlist exportOptions.plist \\\n"
            . "  -exportPath build/export -allowProvisioningUpdates\n"
            . "echo \"exported: build/export/$target.ipa\"\n"
            . ($method === 'app-store-connect'
                ? "# upload the .ipa with Apple's Transporter app or Xcode > Window > Organizer > Distribute App,\n"
                . "# or set <key>destination</key> to <string>upload</string> in exportOptions.plist to upload while exporting\n" : '');
        return ['exportOptions.plist' => $plist, 'archive.sh' => $sh];
    }

    // ---------------------------------------------------------------- desktop packages

    /**
     * Desktop package of an already built binary. linux: <name>-<version>-linux-<arch>.tar.gz (binary, .desktop file,
     * icon, install.sh) and an AppDir — turned into an AppImage when appimagetool is found; windows: .zip + Inno Setup
     * script (.iss); macos: <Title>.app (Info.plist, .icns) — and a .dmg when hdiutil exists (macOS).
     * @return list<string> created files
     */
    public static function package(array $p, string $target, string $bin, string $outDir, ?string $icon = null): array
    {
        $icon ??= isset($p['json']['app']['icon']) ? $p['root'] . '/' . $p['json']['app']['icon'] : dirname(__DIR__) . '/runtime/android/icon.png';
        if (!is_file($icon)) {
            throw new CompileError("icon not found: $icon");
        }
        if (!is_file($bin)) {
            throw new CompileError("binary not found: $bin");
        }
        @mkdir($outDir, 0777, true);
        $name = $p['name'];
        $title = $p['title'];
        $v = $p['version'];
        $id = (string)($p['json']['app']['id'] ?? $p['json']['ios']['bundleId'] ?? $p['json']['android']['package'] ?? "com.example.$name");
        $made = [];
        $arch = (string)(php_uname('m') === 'aarch64' || php_uname('m') === 'arm64' ? 'arm64' : 'x86_64');
        switch ($target) {
            case 'linux':
                $base = "$name-$v-linux-$arch";
                $stage = "$outDir/$base";
                self::rmrf($stage);
                @mkdir($stage, 0777, true);
                self::copyFile($bin, "$stage/$name");
                chmod("$stage/$name", 0755);
                copy($icon, "$stage/$name.png");
                $desktop = "[Desktop Entry]\nType=Application\nName=$title\nExec=$name\nIcon=$name\nCategories=Utility;\nTerminal=false\n"
                    . "X-AppImage-Version=$v\n";
                file_put_contents("$stage/$name.desktop", $desktop);
                file_put_contents("$stage/install.sh", "#!/bin/sh\n# installs $title for the current user (~/.local)\nset -eu\ncd \"\$(dirname \"\$0\")\"\n"
                    . "mkdir -p ~/.local/bin ~/.local/share/applications ~/.local/share/icons/hicolor/256x256/apps\n"
                    . "install -m 755 $name ~/.local/bin/$name\ninstall -m 644 $name.png ~/.local/share/icons/hicolor/256x256/apps/$name.png\n"
                    . "sed \"s|^Exec=.*|Exec=\$HOME/.local/bin/$name|\" $name.desktop > ~/.local/share/applications/$name.desktop\n"
                    . "echo \"installed: ~/.local/bin/$name (and the menu entry)\"\n");
                chmod("$stage/install.sh", 0755);
                self::sh('tar -C ' . escapeshellarg($outDir) . ' -czf ' . escapeshellarg("$outDir/$base.tar.gz") . ' ' . escapeshellarg($base));
                $made[] = "$outDir/$base.tar.gz";
                // AppDir (AppImage layout)
                $appdir = "$outDir/$name.AppDir";
                self::rmrf($appdir);
                @mkdir("$appdir/usr/bin", 0777, true);
                self::copyFile($bin, "$appdir/usr/bin/$name");
                chmod("$appdir/usr/bin/$name", 0755);
                copy($icon, "$appdir/$name.png");
                file_put_contents("$appdir/$name.desktop", $desktop);
                file_put_contents("$appdir/AppRun", "#!/bin/sh\nHERE=\"\$(dirname \"\$(readlink -f \"\$0\")\")\"\nexec \"\$HERE/usr/bin/$name\" \"\$@\"\n");
                chmod("$appdir/AppRun", 0755);
                $made[] = $appdir;
                $tool = getenv('PHPN_APPIMAGETOOL') ?: trim((string)@shell_exec('command -v appimagetool 2>/dev/null'));
                if ($tool !== '') {
                    $img = "$outDir/$name-$v-$arch.AppImage";
                    self::sh('ARCH=' . escapeshellarg($arch) . ' ' . escapeshellarg($tool) . ' ' . escapeshellarg($appdir) . ' ' . escapeshellarg($img));
                    $made[] = $img;
                } else {
                    self::$log[] = 'note: appimagetool not found — the AppDir is ready: appimagetool ' . "$name.AppDir";
                }
                self::rmrf($stage);
                break;
            case 'windows':
                $base = "$name-$v-windows-x64";
                $stage = "$outDir/$base";
                self::rmrf($stage);
                @mkdir($stage, 0777, true);
                self::copyFile($bin, "$stage/$title.exe");
                file_put_contents("$stage/README.txt", "$title $v\r\n\r\nRun \"$title.exe\". No installation is needed.\r\n");
                self::sh('cd ' . escapeshellarg($outDir) . ' && rm -f ' . escapeshellarg("$base.zip") . ' && zip -q -r ' . escapeshellarg("$base.zip") . ' ' . escapeshellarg($base));
                $made[] = "$outDir/$base.zip";
                $guid = strtoupper(substr(hash('sha256', $id), 0, 8) . '-' . substr(hash('sha256', $id), 8, 4) . '-' . substr(hash('sha256', $id), 12, 4)
                    . '-' . substr(hash('sha256', $id), 16, 4) . '-' . substr(hash('sha256', $id), 20, 12));
                $iss = "; Inno Setup script generated by `phpn package --target windows` — compile: iscc $name.iss (on Windows, or under wine)\r\n"
                    . "[Setup]\r\nAppId={{" . $guid . "}\r\nAppName=$title\r\nAppVersion=$v\r\nDefaultDirName={autopf}\\$title\r\n"
                    . "DefaultGroupName=$title\r\nOutputBaseFilename=$name-$v-setup\r\nCompression=lzma2\r\nSolidCompression=yes\r\n"
                    . "PrivilegesRequired=lowest\r\nArchitecturesInstallIn64BitMode=x64compatible\r\n\r\n"
                    . "[Files]\r\nSource: \"$base\\$title.exe\"; DestDir: \"{app}\"; Flags: ignoreversion\r\n\r\n"
                    . "[Icons]\r\nName: \"{group}\\$title\"; Filename: \"{app}\\$title.exe\"\r\nName: \"{userdesktop}\\$title\"; Filename: \"{app}\\$title.exe\"; Tasks: desktopicon\r\n\r\n"
                    . "[Tasks]\r\nName: desktopicon; Description: \"Create a desktop icon\"; Flags: unchecked\r\n\r\n"
                    . "[Run]\r\nFilename: \"{app}\\$title.exe\"; Description: \"Start $title\"; Flags: nowait postinstall skipifsilent\r\n";
                file_put_contents("$outDir/$name.iss", $iss);
                $made[] = "$outDir/$name.iss";
                break;
            case 'macos':
                $app = "$outDir/$title.app";
                self::rmrf($app);
                @mkdir("$app/Contents/MacOS", 0777, true);
                @mkdir("$app/Contents/Resources", 0777, true);
                self::copyFile($bin, "$app/Contents/MacOS/$name");
                chmod("$app/Contents/MacOS/$name", 0755);
                file_put_contents("$app/Contents/Resources/$name.icns", self::icns($icon));
                $e = fn (string $s) => htmlspecialchars($s, ENT_XML1 | ENT_QUOTES);
                file_put_contents("$app/Contents/Info.plist", '<?xml version="1.0" encoding="UTF-8"?>' . "\n"
                    . '<!DOCTYPE plist PUBLIC "-//Apple//DTD PLIST 1.0//EN" "http://www.apple.com/DTDs/PropertyList-1.0.dtd">' . "\n"
                    . "<plist version=\"1.0\">\n<dict>\n"
                    . "\t<key>CFBundleExecutable</key>\n\t<string>{$e($name)}</string>\n"
                    . "\t<key>CFBundleIdentifier</key>\n\t<string>{$e($id)}</string>\n"
                    . "\t<key>CFBundleName</key>\n\t<string>{$e($title)}</string>\n"
                    . "\t<key>CFBundleDisplayName</key>\n\t<string>{$e($title)}</string>\n"
                    . "\t<key>CFBundleIconFile</key>\n\t<string>{$e($name)}</string>\n"
                    . "\t<key>CFBundlePackageType</key>\n\t<string>APPL</string>\n"
                    . "\t<key>CFBundleShortVersionString</key>\n\t<string>{$e($v)}</string>\n"
                    . "\t<key>CFBundleVersion</key>\n\t<string>{$p['build']}</string>\n"
                    . "\t<key>LSMinimumSystemVersion</key>\n\t<string>11.0</string>\n"
                    . "\t<key>NSHighResolutionCapable</key>\n\t<true/>\n"
                    . "</dict>\n</plist>\n");
                file_put_contents("$app/Contents/PkgInfo", "APPL????");
                $made[] = $app;
                if (trim((string)@shell_exec('command -v hdiutil 2>/dev/null')) !== '') {
                    $dmg = "$outDir/$name-$v-macos-$arch.dmg";
                    @unlink($dmg);
                    // ad-hoc signature so Apple silicon runs it; distribution needs a Developer ID + notarization (docs)
                    @shell_exec('codesign --force --deep -s - ' . escapeshellarg($app) . ' 2>&1');
                    self::sh('hdiutil create -quiet -volname ' . escapeshellarg($title) . ' -srcfolder ' . escapeshellarg($app)
                        . ' -ov -format UDZO ' . escapeshellarg($dmg));
                    $made[] = $dmg;
                } else {
                    self::$log[] = 'note: hdiutil not found (macOS only) — the .app bundle is ready; a .dmg is made on a Mac';
                }
                break;
            default:
                throw new CompileError("package --target: linux, windows or macos (got $target)");
        }
        return $made;
    }

    /** .icns with PNG entries (ic07..ic10: 128..1024 px); without GD only the given PNG is stored (as ic10) */
    public static function icns(string $png): string
    {
        $entries = [];
        $src = function_exists('imagecreatefrompng') ? @imagecreatefrompng($png) : false;
        if ($src) {
            foreach (['ic07' => 128, 'ic08' => 256, 'ic09' => 512, 'ic10' => 1024] as $type => $px) {
                $dst = imagecreatetruecolor($px, $px);
                imagealphablending($dst, false);
                imagesavealpha($dst, true);
                imagefill($dst, 0, 0, imagecolorallocatealpha($dst, 0, 0, 0, 127));
                imagecopyresampled($dst, $src, 0, 0, 0, 0, $px, $px, imagesx($src), imagesy($src));
                ob_start();
                imagepng($dst, null, 9);
                $entries[$type] = (string)ob_get_clean();
            }
        } else {
            $entries['ic10'] = (string)file_get_contents($png);
        }
        $body = '';
        foreach ($entries as $type => $data) {
            $body .= $type . pack('N', strlen($data) + 8) . $data;
        }
        return 'icns' . pack('N', strlen($body) + 8) . $body;
    }

    // ---------------------------------------------------------------- update feed

    /** Ed25519 key pair for signing update feeds: [secret (base64, keep private), public (base64, goes into the app)] */
    public static function keygen(): array
    {
        if (!function_exists('sodium_crypto_sign_keypair')) {
            throw new CompileError('release:keygen needs PHP with the sodium extension (php -m | grep sodium)');
        }
        $kp = sodium_crypto_sign_keypair();
        return [base64_encode(sodium_crypto_sign_secretkey($kp)), base64_encode(sodium_crypto_sign_publickey($kp))];
    }

    /** platform key from an artifact name: tasks-linux-x86_64, Tasks-windows-x64.exe, app-macos-arm64 ... (null: not an executable) */
    public static function platformOf(string $file): ?string
    {
        $b = strtolower(basename($file));
        if (preg_match('/\.(tar\.gz|tgz|zip|dmg|apk|aab|ipa|appimage|json|txt|iss|sig|sha256)$/', $b)) {
            return null; // archives and installers are not swapped in place by Phpn\Update
        }
        if (preg_match('/(linux|windows|macos|darwin|android)[-_](x86_64|amd64|x64|arm64|aarch64)/', $b, $m)) {
            $os = $m[1] === 'darwin' ? 'macos' : $m[1];
            $arch = match ($m[2]) { 'amd64', 'x64', 'x86_64' => 'x86_64', default => 'arm64' };
            if ($os === 'windows' && $arch === 'x86_64') {
                $arch = 'x64';
            }
            return "$os-$arch";
        }
        return null;
    }

    /**
     * The update feed Phpn\Update::check() reads. $assets: platform => file; $baseUrl: where the files will be served
     * (asset URLs are $baseUrl + file name; empty: relative to the feed). $secretKey (base64): signs each asset.
     */
    public static function feed(string $version, array $assets, string $baseUrl = '', ?string $secretKey = null, string $notes = '', string $name = ''): array
    {
        $sk = null;
        if ($secretKey !== null) {
            if (!function_exists('sodium_crypto_sign_detached')) {
                throw new CompileError('signing needs PHP with the sodium extension');
            }
            $sk = base64_decode(trim($secretKey), true);
            if (!is_string($sk) || strlen($sk) !== 64) {
                throw new CompileError('invalid release key (expected the secret key from phpn release:keygen)');
            }
        }
        $out = [];
        ksort($assets);
        foreach ($assets as $platform => $file) {
            if (!is_file($file)) {
                throw new CompileError("asset not found: $file");
            }
            $sha = hash_file('sha256', $file);
            $a = ['url' => ($baseUrl !== '' ? rtrim($baseUrl, '/') . '/' : '') . rawurlencode(basename($file)), 'sha256' => $sha, 'size' => filesize($file)];
            if ($sk !== null) {
                $a['signature'] = base64_encode(sodium_crypto_sign_detached("phpn-update-v1\n$version\n$platform\n$sha\n", $sk));
            }
            $out[$platform] = $a;
        }
        return array_filter(['name' => $name, 'version' => $version, 'date' => gmdate('Y-m-d\TH:i:s\Z'), 'notes' => $notes,
            'signed' => $sk !== null, 'assets' => $out], fn ($v) => $v !== '');
    }

    // ---------------------------------------------------------------- command line (bin/phpn)

    /** boolean options (everything else that starts with -- takes a value) */
    private const FLAGS = ['--dry-run', '--force', '--run', '--no-socket', '--no-migrate', '--no-restart', '--no-health', '--release', '--sign', '--fly', '--deploy'];

    /** [positional, options]: --key value, --key=value, flags */
    public static function parseArgs(array $args): array
    {
        $pos = [];
        $opt = [];
        while ($args) {
            $a = array_shift($args);
            if (in_array($a, self::FLAGS, true)) {
                $opt[substr($a, 2)] = true;
            } elseif (str_starts_with($a, '--') && str_contains($a, '=')) {
                [$k, $v] = explode('=', substr($a, 2), 2);
                $opt[$k] = $v;
            } elseif ($a === '-o' || str_starts_with($a, '--')) {
                $k = $a === '-o' ? 'o' : substr($a, 2);
                $v = array_shift($args);
                if ($v === null) {
                    throw new CompileError("$a requires a value");
                }
                $opt[$k] = $v;
            } else {
                $pos[] = $a;
            }
        }
        return [$pos, $opt];
    }

    /** phpn deploy*, package, release:*, android:keystore — returns the exit code */
    public static function cli(Driver $driver, string $cmd, array $args): int
    {
        [$pos, $o] = self::parseArgs($args);
        $entry = fn (?string $f, string $default) => $f !== null ? (is_dir($f) ? rtrim($f, '/') . "/$default" : $f) : $default;
        $say = function (array $lines): void {
            foreach ($lines as $l) {
                echo $l, "\n";
            }
        };
        switch ($cmd) {
            case 'deploy:docker':
                $p = self::project($entry($pos[0] ?? null, 'server.php'));
                $mods = ($o['base'] ?? 'auto') === 'auto' ? self::modules($driver, $p['root'] . '/' . $p['entry']) : [];
                self::write($p['root'], self::docker($p, ['base' => $o['base'] ?? 'auto', 'port' => (int)($o['port'] ?? 8080),
                    'ref' => $o['ref'] ?? 'main', 'modules' => $mods]), isset($o['force']));
                $say(self::$log);
                $say(['', 'Next:', "  docker build -t {$p['name']} .",
                    "    (with this phpn checkout: docker build --build-context phpn=" . dirname(__DIR__) . " -t {$p['name']} .)",
                    "  docker run -p 8080:8080 -v {$p['name']}-data:/data {$p['name']}",
                    '  health: GET /up — add $server->health(); to ' . $p['entry'] . ' if it is not there yet']);
                return 0;
            case 'deploy:systemd':
                $p = self::project($entry($pos[0] ?? null, 'server.php'));
                $dir = $o['o'] ?? 'deploy/systemd';
                self::write($p['root'] . '/' . $dir, self::systemd($p, ['dir' => $o['dir'] ?? null, 'user' => $o['user'] ?? null,
                    'port' => $o['port'] ?? 8080, 'socket' => !isset($o['no-socket'])] + array_filter(['dir' => $o['dir'] ?? null, 'user' => $o['user'] ?? null])), isset($o['force']));
                $say(array_map(fn ($l) => str_replace(['Created: ', 'Kept:    '], ["Created: $dir/", "Kept:    $dir/"], $l), self::$log));
                $say(['', 'Next (on the server, as root): copy ' . $dir . '/ there, then: sudo sh install.sh',
                    "  then from here: phpn deploy user@host {$p['entry']}"]);
                return 0;
            case 'deploy:fly':
                $p = self::project($entry($pos[0] ?? null, 'server.php'));
                $files = self::fly($p, ['app' => $o['app'] ?? null, 'region' => $o['region'] ?? 'ams', 'port' => (int)($o['port'] ?? 8080)]
                    + array_filter(['app' => $o['app'] ?? null]));
                if (!is_file($p['root'] . '/Dockerfile')) {
                    $files += self::docker($p, ['modules' => self::modules($driver, $p['root'] . '/' . $p['entry'])]);
                }
                self::write($p['root'], $files, isset($o['force']));
                $say(self::$log);
                $say(['', 'Next: fly launch --no-deploy --copy-config && fly volumes create ' . $p['name'] . '_data --size 1 && fly deploy']);
                return 0;
            case 'deploy:playground':
                $dir = $o['o'] ?? 'deploy/playground';
                $phpn = dirname(__DIR__);
                $opts = ['site' => $o['domain'] ?? 'play.example.com', 'origin' => $o['origin'] ?? '*',
                    'rate' => (int)($o['rate'] ?? 10), 'concurrency' => (int)($o['concurrency'] ?? 2), 'run' => isset($o['run']),
                    'app' => $o['app'] ?? 'phpn', 'region' => $o['region'] ?? 'fra'];
                $rel = fn (array $lines) => array_map(fn ($l) => str_replace(['Created: ', 'Kept:    '], ["Created: $dir/", "Kept:    $dir/"], $l), $lines);
                if (isset($o['fly'])) {
                    // Fly.io only: fly.toml, then (--deploy) the app, its volume and the deploy through flyctl
                    self::write($dir, self::playgroundFly($phpn, $opts, $dir), isset($o['force']));
                    $say($rel(self::$log));
                    $plan = self::playgroundFlyPlan($phpn, self::absolute("$dir/fly.toml"), $opts + ['org' => $o['org'] ?? 'personal',
                        'image' => $o['image'] ?? '']);
                    if (!isset($o['deploy']) && !isset($o['dry-run'])) {
                        $say(['', 'Next, with flyctl logged in (fly auth login), run this again with --deploy, or by hand:']);
                        foreach ($plan as [$desc, $argv]) {
                            $say(["  # $desc", '  ' . self::shellLine($argv)]);
                        }
                        $say(['Guide: docs/deploy/playground.md (Deploy to Fly.io)']);
                        return 0;
                    }
                    self::$log = [];
                    return self::runPlan($plan, isset($o['dry-run']));
                }
                self::write($dir, self::playground($phpn, $opts, $dir), isset($o['force']));
                $say($rel(self::$log));
                $say(['', 'Next (a server with Docker; point the domain at it first):',
                    "  cd $dir && docker compose up -d --build && curl https://" . ($o['domain'] ?? 'play.example.com') . '/api/health',
                    'Fly.io instead: phpn deploy:playground --fly [--app NAME] [--region fra] [--deploy]. Guide: docs/deploy/playground.md']);
                return 0;
            case 'deploy':
                $host = $pos[0] ?? null;
                $p = self::project($entry($pos[1] ?? null, 'server.php'));
                $d = (array)($p['json']['deploy'] ?? []);
                $host ??= $d['host'] ?? throw new CompileError('phpn deploy <user@host> [server.php] [--dir /srv/app] [--dry-run]  (or "deploy": {"host": ...} in phpn.json)');
                $release = $o['release-name'] ?? gmdate('YmdHis');
                $bin = $o['bin'] ?? null;
                if ($bin === null) {
                    $bin = $p['root'] . "/build/{$p['name']}-server";
                    if (isset($o['dry-run'])) {
                        self::out("[build] phpn build {$p['entry']} -o build/{$p['name']}-server   (skipped: dry run)");
                    } else {
                        self::out("[build] {$p['entry']} -> build/{$p['name']}-server");
                        @mkdir(dirname($bin), 0777, true);
                        $driver->build($p['root'] . '/' . $p['entry'], $bin);
                    }
                }
                $restart = isset($o['no-restart']) ? null : ($o['restart'] ?? $d['restart'] ?? null);
                $plan = self::sshPlan(['host' => $host, 'dir' => $o['dir'] ?? $d['dir'] ?? "/srv/{$p['name']}",
                    'service' => $o['service'] ?? $d['service'] ?? $p['name'], 'bin' => $bin, 'release' => $release,
                    'keep' => (int)($o['keep'] ?? $d['keep'] ?? 5), 'migrate' => !isset($o['no-migrate']),
                    'health' => !isset($o['no-health'])] + (isset($o['no-restart']) ? ['restart' => ''] : ($restart !== null ? ['restart' => $restart] : [])));
                return self::runPlan($plan, isset($o['dry-run']));
            case 'package':
                $target = $o['target'] ?? (PHP_OS_FAMILY === 'Darwin' ? 'macos' : (PHP_OS_FAMILY === 'Windows' ? 'windows' : 'linux'));
                $p = self::project($entry($pos[0] ?? null, 'main.php'));
                $out = $o['o'] ?? $p['root'] . '/dist';
                $bin = $o['bin'] ?? null;
                if ($bin === null) {
                    @mkdir($out, 0777, true);
                    $bin = "$out/{$p['name']}" . ($target === 'windows' ? '.exe' : '');
                    if ($target === 'windows') {
                        $driver->setTarget('windows-x64');
                    } elseif ($target === 'macos' && PHP_OS_FAMILY !== 'Darwin') {
                        throw new CompileError('package --target macos: build on a Mac, or pass a binary built there with --bin');
                    }
                    echo "building {$p['entry']} ($target)\n";
                    $driver->build($p['root'] . '/' . $p['entry'], $bin);
                }
                $made = self::package($p, $target, $bin, $out, $o['icon'] ?? null);
                $say(self::$log);
                foreach ($made as $f) {
                    echo 'Package: ', $f, "\n";
                }
                return 0;
            case 'release:keygen':
                [$secret, $public] = self::keygen();
                $file = $pos[0] ?? 'release.key';
                if (is_file($file) && !isset($o['force'])) {
                    throw new CompileError("$file exists (--force overwrites it — apps signed with the old key would stop updating)");
                }
                file_put_contents($file, $secret . "\n");
                chmod($file, 0600);
                file_put_contents("$file.pub", $public . "\n");
                echo "secret key: $file  (keep it out of git; CI: a secret such as PHPN_UPDATE_KEY)\n";
                echo "public key: $file.pub\n\n  Update::\$publicKey = '$public';\n";
                return 0;
            case 'release:feed':
                // phpn release:feed <files or dirs...> --version 1.2.0 [--base-url URL] [--key release.key] [-o feed.json]
                $p = is_file('phpn.json') ? self::project(is_file('main.php') ? 'main.php' : 'phpn.json') : null;
                $version = $o['version'] ?? $p['version'] ?? throw new CompileError('release:feed --version 1.2.0 (or "version" in phpn.json)');
                $assets = [];
                foreach ($pos ?: ['dist'] as $path) {
                    $files = is_dir($path) ? (glob(rtrim($path, '/') . '/*') ?: []) : [$path];
                    foreach ($files as $f) {
                        if (str_contains($f, '=')) {
                            [$plat, $f] = explode('=', $f, 2); // linux-x86_64=build/app
                            $assets[$plat] = $f;
                        } elseif (is_file($f) && ($plat = self::platformOf($f)) !== null) {
                            $assets[$plat] = $f;
                        }
                    }
                }
                foreach ($o as $k => $v) {
                    if (str_starts_with((string)$k, 'asset-')) {
                        $assets[substr((string)$k, 6)] = (string)$v; // --asset-linux-x86_64 build/app
                    }
                }
                if (!$assets) {
                    throw new CompileError('release:feed: no executables found (names like app-linux-x86_64, App-windows-x64.exe, or platform=file)');
                }
                $key = isset($o['key']) ? (string)file_get_contents($o['key']) : (getenv('PHPN_UPDATE_KEY') ?: null);
                $feed = self::feed($version, $assets, $o['base-url'] ?? '', $key, (string)($o['notes'] ?? ''), (string)($o['name'] ?? $p['name'] ?? ''));
                $json = json_encode($feed, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";
                $outFile = $o['o'] ?? 'feed.json';
                file_put_contents($outFile, $json);
                echo "feed: $outFile ($version, " . count($assets) . ' platform(s): ' . implode(', ', array_keys($feed['assets'])) . ')'
                    . ($key !== null ? ', signed' : ', NOT signed (--key release.key or PHPN_UPDATE_KEY)') . "\n";
                return 0;
            case 'android:keystore':
                $file = $pos[0] ?? 'release.jks';
                if (is_file($file)) {
                    throw new CompileError("$file already exists");
                }
                if (!getenv('PHPN_KS_PASS')) {
                    throw new CompileError("set PHPN_KS_PASS (and optionally PHPN_KEY_PASS) first — the passwords are read from the environment:\n"
                        . "  read -rs PHPN_KS_PASS && export PHPN_KS_PASS && phpn android:keystore $file");
                }
                $alias = $o['alias'] ?? 'upload';
                $cmdline = self::keystoreCommand($file, $alias, $o['dname'] ?? 'CN=' . ($o['name'] ?? 'Android release'));
                $env = getenv();
                $env['PHPN_KEY_PASS'] = getenv('PHPN_KEY_PASS') ?: (string)getenv('PHPN_KS_PASS');
                $proc = proc_open($cmdline, [STDIN, STDOUT, STDERR], $pipes, null, $env);
                $code = proc_close($proc);
                if ($code === 0) {
                    echo "\nkeystore: $file (alias: $alias). Back it up and keep it out of git: losing it means no more updates\n"
                        . "(with Play App Signing it is the upload key, and Google can reset it). Use it:\n"
                        . "  phpn aab main.php --release --keystore $file --alias $alias\n"
                        . "  or phpn.json: \"android\": {\"keystore\": \"$file\", \"alias\": \"$alias\"}\n";
                }
                return $code;
        }
        throw new CompileError("unknown command: $cmd");
    }

    // ---------------------------------------------------------------- helpers

    private static function sh(string $cmd): void
    {
        exec($cmd . ' 2>&1', $out, $code);
        if ($code !== 0) {
            throw new CompileError("command failed: $cmd\n" . implode("\n", $out));
        }
    }

    private static function rmrf(string $path): void
    {
        if (file_exists($path) || is_link($path)) {
            exec('rm -rf ' . escapeshellarg($path));
        }
    }
}
