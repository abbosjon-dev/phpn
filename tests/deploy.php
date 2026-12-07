<?php

declare(strict_types=1);

/**
 * Deployment tooling checks (host PHP, no network): generators (Dockerfile, systemd, fly.toml, iOS export options,
 * desktop packages, update feed) and `phpn deploy` against a simulated server — PHPN_SSH / PHPN_SCP point at
 * tests/deploy/fake-ssh.sh and fake-scp.sh, which run the remote commands locally in a temporary directory.
 *
 *   php tests/deploy.php            # all (builds one small server: ~30 s the first time)
 *   php tests/deploy.php --quick    # generators only, no build / simulated deploy
 */

$root = dirname(__DIR__);
require $root . '/src/autoload.php';
require_once $root . '/src/Deploy.php';

use Phpn\Deploy;

$quick = in_array('--quick', $argv, true);
$phpn = PHP_BINARY . ' ' . escapeshellarg("$root/bin/phpn");
$tmp = sys_get_temp_dir() . '/phpn-deploy-test-' . getmypid();
@mkdir($tmp, 0777, true);
register_shutdown_function(function () use ($tmp) {
    foreach (glob("$tmp/srv/shared/pid") ?: [] as $pidFile) {
        @posix_kill((int)file_get_contents($pidFile), SIGTERM);
    }
    if (!getenv('PHPN_KEEP_TMP')) {
        exec('rm -rf ' . escapeshellarg($tmp));
    }
});

$pass = $fail = 0;
function check(string $name, bool $ok, string $detail = ''): void
{
    global $pass, $fail;
    echo ($ok ? 'ok   ' : 'FAIL ') . $name . ($ok || $detail === '' ? '' : "\n     $detail") . "\n";
    $ok ? $pass++ : $fail++;
}
function has(string $hay, string ...$needles): bool
{
    foreach ($needles as $n) {
        if (!str_contains($hay, $n)) {
            echo "     missing: $n\n";
            return false;
        }
    }
    return true;
}
function run(string $cmd, ?int &$code = null): string
{
    exec($cmd . ' 2>&1', $out, $code);
    return implode("\n", $out);
}

// a project: phpn new (blank template) + version info in phpn.json
$app = "$tmp/demo";
run("$phpn new " . escapeshellarg($app));
$json = json_decode(file_get_contents("$app/phpn.json"), true);
$json['version'] = '1.4.2';
$json['app'] = ['name' => 'Demo App', 'id' => 'com.example.demo'];
$json['android'] = ['package' => 'com.example.demo'];
file_put_contents("$app/phpn.json", json_encode($json, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
$p = Deploy::project("$app/server.php");
check('project: name, entry, version, build number', $p['name'] === 'demo' && $p['entry'] === 'server.php'
    && $p['version'] === '1.4.2' && $p['build'] === 10402 && $p['title'] === 'Demo App', json_encode($p));
$j2 = ['name' => 'acme/tasks', 'description' => 'Tasks: desktop app + API'];
@mkdir("$tmp/titled");
file_put_contents("$tmp/titled/phpn.json", json_encode($j2));
touch("$tmp/titled/main.php");
check('project: title without app.name is the name (not the description), safe for file names',
    Deploy::project("$tmp/titled/main.php")['title'] === 'Tasks');
check('template server has the /up health endpoint', str_contains(file_get_contents("$app/server.php"), '$server->health();'));

// ---- Docker
$static = Deploy::docker($p, ['modules' => ['web', 'pdo_sqlite', 'http']]);
check('docker auto -> static (musl, FROM scratch)', has($static['Dockerfile'], 'FROM alpine:3.20 AS build', 'CFLAGS=-static',
    "phpn build 'server.php' -o /out/app/server", "FROM scratch\n", 'USER 65532:65532', 'HEALTHCHECK', '"/app/server", "--health"',
    'ADD https://github.com/abbosjon-dev/phpn.git#main /', 'VOLUME ["/data"]', 'STOPSIGNAL SIGTERM'));
$deb = Deploy::docker($p, ['modules' => ['web', 'curl', 'pdo_pgsql'], 'port' => 9000]);
check('docker auto -> debian + ldd libraries on distroless', has($deb['Dockerfile'], 'FROM debian:bookworm-slim AS build',
    'libcurl4-openssl-dev', 'libpq-dev', 'ldd /out/app/server', 'gcr.io/distroless/base-debian12:nonroot', 'EXPOSE 9000', 'ENV PORT=9000'));
check('.dockerignore keeps databases and secrets out', has($static['.dockerignore'], "*.db\n", ".env\n", ".git\n"));
try {
    Deploy::docker($p, ['base' => 'static', 'modules' => ['curl']]);
    check('docker --base static refuses libcurl', false);
} catch (Phpn\CompileError $e) {
    check('docker --base static refuses libcurl', str_contains($e->getMessage(), '--base debian'));
}
$out = run("cd " . escapeshellarg($app) . " && $phpn deploy:docker");
check('phpn deploy:docker writes the files', is_file("$app/Dockerfile") && is_file("$app/.dockerignore") && str_contains($out, 'Created: Dockerfile')
    && str_contains(file_get_contents("$app/Dockerfile"), '(static)'), $out);
$out = run("cd " . escapeshellarg($app) . " && $phpn deploy:docker");
check('phpn deploy:docker keeps existing files', str_contains($out, 'Kept:    Dockerfile'), $out);

// ---- systemd
$units = Deploy::systemd($p, ['port' => 8081]);
check('systemd: service hardening + reload + graceful stop', has($units['demo.service'], 'ExecStart=/srv/demo/current/server',
    'ExecReload=/bin/kill -HUP $MAINPID', 'KillSignal=SIGTERM', 'WorkingDirectory=/srv/demo/shared', 'EnvironmentFile=-/srv/demo/shared/.env',
    'NoNewPrivileges=yes', 'ProtectSystem=strict', 'ReadWritePaths=/srv/demo/shared', 'PrivateTmp=yes', 'Requires=demo.socket',
    'CapabilityBoundingSet=', 'Restart=on-failure', 'LogsDirectory=demo'));
check('systemd: socket unit', has($units['demo.socket'], 'ListenStream=8081', 'WantedBy=sockets.target'));
check('systemd: env template has no values', !preg_match('/^[A-Z_]+=\S/m', $units['demo.env']));
$noSock = Deploy::systemd($p, ['socket' => false, 'dir' => '/opt/demo', 'user' => 'www']);
check('systemd --no-socket', !isset($noSock['demo.socket']) && has($noSock['demo.service'], 'User=www', '/opt/demo/current/server', 'CAP_NET_BIND_SERVICE')
    && !str_contains($noSock['demo.service'], 'Requires=demo.socket'));
$sa = trim((string)shell_exec('command -v systemd-analyze 2>/dev/null'));
if ($sa !== '' && is_dir('/usr/lib/systemd/system')) {
    // offline check in a fake root (the unit's binary must exist and be executable there)
    $r = "$tmp/sdroot";
    @mkdir("$r/srv/demo/current", 0777, true);
    @mkdir("$r/etc/systemd/system", 0777, true);
    @mkdir("$r/bin", 0777, true);
    @mkdir("$r/usr/lib/systemd", 0777, true);
    copy('/bin/true', "$r/srv/demo/current/server");
    chmod("$r/srv/demo/current/server", 0755);
    copy(is_file('/bin/kill') ? '/bin/kill' : '/usr/bin/kill', "$r/bin/kill");
    chmod("$r/bin/kill", 0755);
    run('cp -r /usr/lib/systemd/system ' . escapeshellarg("$r/usr/lib/systemd/"));
    file_put_contents("$r/etc/systemd/system/demo.service", $units['demo.service']);
    file_put_contents("$r/etc/systemd/system/demo.socket", $units['demo.socket']);
    $o = run(escapeshellarg($sa) . ' verify --man=no --root=' . escapeshellarg($r) . ' /etc/systemd/system/demo.service /etc/systemd/system/demo.socket', $code);
    check('systemd-analyze verify', $code === 0, $o);
    $o = run(escapeshellarg($sa) . ' security --offline=yes --root=' . escapeshellarg($r) . ' demo.service');
    preg_match('/Overall exposure level for demo.service: ([\d.]+)/', $o, $m);
    check('systemd-analyze security: exposure below 2.5', isset($m[1]) && (float)$m[1] < 2.5, $m[0] ?? $o);
} else {
    echo "skip systemd-analyze (not installed)\n";
}

// ---- fly
$fly = Deploy::fly($p, ['region' => 'fra']);
check('fly.toml', has($fly['fly.toml'], 'app = "demo"', 'primary_region = "fra"', 'path = "/up"', 'internal_port = 8080',
    'destination = "/data"', 'kill_signal = "SIGTERM"'));

// ---- iOS export options
$ios = Deploy::iosRelease('DemoApp', ['method' => 'ad-hoc', 'team' => 'AB12CD34EF']);
$x = simplexml_load_string($ios['exportOptions.plist']);
check('ios exportOptions.plist (ad-hoc -> release-testing, team)', $x !== false
    && has($ios['exportOptions.plist'], '<string>release-testing</string>', '<string>AB12CD34EF</string>')
    && has($ios['archive.sh'], 'xcodebuild -project DemoApp.xcodeproj -scheme DemoApp', '-exportArchive', 'CODE_SIGNING_ALLOWED=NO'));
check('sh -n archive.sh', (function () use ($ios, $tmp) {
    file_put_contents("$tmp/archive.sh", $ios['archive.sh']);
    run('sh -n ' . escapeshellarg("$tmp/archive.sh"), $c);
    return $c === 0;
})());

// ---- Android options from phpn.json
$opt = Deploy::androidOptions("$app/main.php", [], false);
check('android: versionName/versionCode/package from phpn.json', $opt['versionName'] === '1.4.2' && $opt['versionCode'] === '10402'
    && $opt['package'] === 'com.example.demo', json_encode($opt));
try {
    Deploy::androidOptions("$app/main.php", [], true);
    check('android --release without a keystore is refused', false);
} catch (Phpn\CompileError $e) {
    check('android --release without a keystore is refused', str_contains($e->getMessage(), 'phpn android:keystore'));
}
check('android --version-code wins over phpn.json', Deploy::androidOptions("$app/main.php", ['versionCode' => '7'], false)['versionCode'] === '7');
check('keytool command reads passwords from the environment', implode(' ', Deploy::keystoreCommand('r.jks', 'upload', 'CN=x'))
    === 'keytool -genkeypair -v -keystore r.jks -alias upload -keyalg RSA -keysize 4096 -validity 10000 -dname CN=x -storepass:env PHPN_KS_PASS -keypass:env PHPN_KEY_PASS');

// ---- desktop packages (a stand-in binary: packaging does not care what is inside)
$fakeBin = "$tmp/fake-bin";
file_put_contents($fakeBin, "#!/bin/sh\necho demo\n");
chmod($fakeBin, 0755);
$made = Deploy::package($p, 'linux', $fakeBin, "$tmp/dist");
$tar = run('tar -tzf ' . escapeshellarg("$tmp/dist/demo-1.4.2-linux-" . (php_uname('m') === 'aarch64' ? 'arm64' : 'x86_64') . '.tar.gz'));
check('package linux: tar.gz with binary, .desktop, icon, install.sh', has($tar, '/demo', '/demo.desktop', '/demo.png', '/install.sh')
    && is_file("$tmp/dist/demo.AppDir/AppRun") && is_file("$tmp/dist/demo.AppDir/usr/bin/demo"), $tar);
$deskOk = trim((string)shell_exec('command -v desktop-file-validate 2>/dev/null'));
if ($deskOk !== '') {
    run(escapeshellarg($deskOk) . ' ' . escapeshellarg("$tmp/dist/demo.AppDir/demo.desktop"), $c);
    check('desktop-file-validate', $c === 0);
}
Deploy::package($p, 'windows', $fakeBin, "$tmp/dist");
$zip = run('unzip -l ' . escapeshellarg("$tmp/dist/demo-1.4.2-windows-x64.zip"));
check('package windows: zip + Inno Setup script', has($zip, 'Demo App.exe', 'README.txt')
    && has((string)@file_get_contents("$tmp/dist/demo.iss"), 'AppVersion=1.4.2', 'Source: "demo-1.4.2-windows-x64\\Demo App.exe"')
    && preg_match('/^AppId=\{\{[0-9A-F-]{36}\}\r?$/m', (string)@file_get_contents("$tmp/dist/demo.iss")) === 1, $zip);
Deploy::package($p, 'macos', $fakeBin, "$tmp/dist");
$plist = (string)@file_get_contents("$tmp/dist/Demo App.app/Contents/Info.plist");
$icns = (string)@file_get_contents("$tmp/dist/Demo App.app/Contents/Resources/demo.icns");
check('package macos: .app bundle (Info.plist, executable, .icns)', simplexml_load_string($plist) !== false
    && has($plist, '<string>com.example.demo</string>', '<string>1.4.2</string>', '<string>10402</string>')
    && is_executable("$tmp/dist/Demo App.app/Contents/MacOS/demo")
    && substr($icns, 0, 4) === 'icns' && unpack('N', substr($icns, 4, 4))[1] === strlen($icns) && str_contains($icns, 'ic10'));

// ---- update feed (signed) — Phpn\Update verifies exactly this text (tests/cases/62_update)
if (function_exists('sodium_crypto_sign_keypair')) {
    [$sk, $pk] = Deploy::keygen();
    @mkdir("$tmp/rel");
    file_put_contents("$tmp/rel/demo-linux-x86_64", 'linux build');
    file_put_contents("$tmp/rel/Demo-windows-x64.exe", 'windows build');
    file_put_contents("$tmp/rel/demo-macos-arm64", 'mac build');
    file_put_contents("$tmp/rel/demo-1.4.2-linux-x86_64.tar.gz", 'archive');
    file_put_contents("$tmp/release.key", $sk);
    $out = run("cd " . escapeshellarg($tmp) . " && $phpn release:feed rel --version 1.4.2 --base-url https://example.com/dl --key release.key -o feed.json", $code);
    $feed = json_decode((string)@file_get_contents("$tmp/feed.json"), true);
    $okSig = true;
    foreach ($feed['assets'] ?? [] as $plat => $a) {
        $okSig = $okSig && sodium_crypto_sign_verify_detached(base64_decode($a['signature']),
            "phpn-update-v1\n1.4.2\n$plat\n{$a['sha256']}\n", base64_decode($pk));
    }
    check('release:feed: platforms from file names, archives skipped', $code === 0
        && array_keys($feed['assets'] ?? []) === ['linux-x86_64', 'macos-arm64', 'windows-x64'], $out);
    check('release:feed: urls, sha256, size, Ed25519 signatures', $okSig && ($feed['signed'] ?? false) === true
        && $feed['assets']['windows-x64']['url'] === 'https://example.com/dl/Demo-windows-x64.exe'
        && $feed['assets']['linux-x86_64']['sha256'] === hash('sha256', 'linux build') && $feed['assets']['linux-x86_64']['size'] === 11);
    $out = run("cd " . escapeshellarg($tmp) . " && $phpn release:keygen k1 && cat k1.pub");
    check('release:keygen writes the key pair (secret 0600)', is_file("$tmp/k1") && (fileperms("$tmp/k1") & 0777) === 0600
        && strlen(base64_decode(trim((string)file_get_contents("$tmp/k1.pub")))) === 32, $out);
} else {
    echo "skip update feed signing (no sodium)\n";
}

// ---- phpn deploy:playground (the playground service: compose + Caddy, fly.toml)
$out = run("cd " . escapeshellarg($tmp) . " && $phpn deploy:playground -o play --domain play.example.com --origin https://docs.example.com --run --rate 6", $code);
$dc = (string)@file_get_contents("$tmp/play/docker-compose.yml");
$envf = (string)@file_get_contents("$tmp/play/.env");
$ft = (string)@file_get_contents("$tmp/play/fly.toml");
check('deploy:playground: compose builds from this checkout, internal network, hardened', $code === 0
    && has($dc, 'context: "' . $root . '"', 'dockerfile: tools/playground/Dockerfile', 'internal: true', 'read_only: true', 'cap_drop: [ALL]',
        'no-new-privileges:true', 'pids_limit:', '--trust-proxy', 'playground-data:/var/lib/phpn-playground/data', 'user: "10001:10001"')
    && has((string)@file_get_contents("$tmp/play/Caddyfile"), '{$PLAYGROUND_SITE:localhost}', 'reverse_proxy playground:8090'), $out);
check('deploy:playground: .env and fly.toml carry the options', has($envf, 'PLAYGROUND_SITE=play.example.com', 'PLAYGROUND_ORIGIN=https://docs.example.com',
    'PLAYGROUND_RATE=6', 'PLAYGROUND_RUN=1') && has($ft, 'app = "phpn"', 'primary_region = "fra"', 'internal_port = 8090', 'path = "/api/health"',
    'PHPN_PLAY_RUN = "1"', 'PHPN_PLAY_NETWORK = "require"', 'PHPN_PLAY_TRUST_PROXY = "1"', 'PHPN_PLAY_ORIGIN = "https://docs.example.com"',
    'destination = "/var/lib/phpn-playground/data"', 'auto_stop_machines = "stop"', 'min_machines_running = 0', 'memory = "4gb"'), $ft);
// flyctl reads [build] dockerfile and ignorefile relative to the fly.toml
$flyPath = fn (string $toml, string $key) => preg_match('/^\s*' . $key . ' = "([^"]+)"/m', $toml, $m) ? realpath("$tmp/play/" . $m[1]) : false;
check('deploy:playground: fly.toml finds the Dockerfile and its ignore file relative to itself',
    $flyPath($ft, 'dockerfile') === "$root/tools/playground/Dockerfile" && $flyPath($ft, 'ignorefile') === "$root/tools/playground/Dockerfile.dockerignore", $ft);
$out = run("cd " . escapeshellarg($tmp) . " && $phpn deploy:playground -o play", $code);
check('deploy:playground: existing files are kept without --force', $code === 0 && str_contains($out, 'Kept:    play/.env')
    && str_contains((string)file_get_contents("$tmp/play/.env"), 'PLAYGROUND_RATE=6'), $out);

// ---- phpn deploy:playground --fly (Fly.io: fly.toml only, then flyctl)
$out = run("cd " . escapeshellarg($tmp) . " && $phpn deploy:playground --fly -o flyplay --app 'My Play' --region fra --concurrency 3", $code);
$ft = (string)@file_get_contents("$tmp/flyplay/fly.toml");
check('deploy:playground --fly: only fly.toml, with app, region and a machine sized for the concurrency', $code === 0
    && glob("$tmp/flyplay/*") === ["$tmp/flyplay/fly.toml"] && has($ft, 'app = "my-play"', 'primary_region = "fra"', 'PHPN_PLAY_CONCURRENCY = "3"',
        'PHPN_PLAY_RUN = "0"', 'size = "shared-cpu-4x"', 'memory = "6gb"', 'soft_limit = 12') && !preg_match('/^\s*PHPN_PLAY_NETWORK =/m', $ft)
    && has($out, 'flyctl apps create my-play', 'flyctl volumes create playground_data --size 1 --region fra --app my-play',
        'flyctl deploy ' . $root . ' --config ' . "$tmp/flyplay/fly.toml", '--ha=false', 'https://my-play.fly.dev/api/health'), $out);
$out = run("cd " . escapeshellarg($tmp) . " && PHPN_FLYCTL=/nonexistent/flyctl $phpn deploy:playground --fly -o flyplay --app my-play --deploy --dry-run "
    . "--image ghcr.io/example/phpn-playground:1.0", $code);
check('deploy:playground --fly --deploy --dry-run: the flyctl plan (an existing app and volume are kept), nothing runs', $code === 0
    && has($out, '[1/4] create the app (unless it exists)', '[2/4] create the volume playground_data (unless it exists)',
        '[3/4] deploy ghcr.io/example/phpn-playground:1.0', "'--image' 'ghcr.io/example/phpn-playground:1.0'", '[4/4] health check',
        'dry run: nothing was executed'), $out);
$out = run("cd " . escapeshellarg($tmp) . " && $phpn deploy:playground --fly -o flyplay --region frankfurt --force", $code);
check('deploy:playground --fly: a bad region is refused', $code !== 0 && str_contains($out, 'region'), $out);
$flyctl = trim((string)shell_exec('command -v flyctl 2>/dev/null')) ?: (is_file(getenv('HOME') . '/.fly/bin/flyctl') ? getenv('HOME') . '/.fly/bin/flyctl' : '');
if ($flyctl !== '') {
    // flyctl validates locally; it only wants some token to be set
    $res = [];
    foreach (["$root/fly.toml", "$tmp/play/fly.toml", "$tmp/flyplay/fly.toml"] as $f) {
        exec('FLY_API_TOKEN=${FLY_API_TOKEN:-offline-validation} ' . escapeshellarg($flyctl) . ' config validate --strict --config ' . escapeshellarg($f) . ' 2>&1', $o, $c);
        $res[] = $c;
    }
    check('fly.toml (template and generated): flyctl config validate --strict', $res === [0, 0, 0], implode("\n", $o));
} else {
    echo "skip flyctl config validate (no flyctl)\n";
}

// the repository root's fly.toml (Fly's "Launch from GitHub" reads it; context: the repository root)
$rf = (string)@file_get_contents("$root/fly.toml");
$rootPath = fn (string $key) => preg_match('/^\s*' . $key . ' = "([^"]+)"/m', $rf, $m) ? realpath("$root/" . $m[1]) : false;
check('fly.toml at the repository root: app phpn in fra, the playground Dockerfile, port 8090, health check, volume, 4 GB, stops when idle',
    $rootPath('dockerfile') === "$root/tools/playground/Dockerfile" && $rootPath('ignorefile') === "$root/tools/playground/Dockerfile.dockerignore"
    && has($rf, 'app = "phpn"', 'primary_region = "fra"', 'internal_port = 8090', 'path = "/api/health"', 'destination = "/var/lib/phpn-playground/data"',
        'memory = "4gb"', 'auto_stop_machines = "stop"', 'min_machines_running = 0', 'PHPN_PLAY_TRUST_PROXY = "1"'), $rf);

// ---- the playground image and workflows are reproducible: pinned emscripten, base images and tools
$df = (string)file_get_contents("$root/tools/playground/Dockerfile");
$em = preg_match('/^ARG EMSDK_VERSION=(\d+\.\d+\.\d+)$/m', $df, $m) ? $m[1] : '';
check('playground image: emscripten pinned by version and digest, apt from a snapshot, sources by checksum', $em !== ''
    && preg_match('/^ARG EMSDK_DIGEST=sha256:[0-9a-f]{64}$/m', $df) === 1 && str_contains($df, 'FROM emscripten/emsdk:${EMSDK_VERSION}@${EMSDK_DIGEST}')
    && preg_match('/^ARG UBUNTU_SNAPSHOT=\d{8}T\d{6}Z$/m', $df) === 1 && has($df, 'snapshot.ubuntu.com', 'sha256sum -c')
    && !preg_match('/:latest\b/', $df), $em);
$wf = '';
foreach (glob("$root/.github/workflows/*.yml") as $f) {
    $wf .= file_get_contents($f);
}
preg_match_all('/setup-emsdk@\S+\s*\n\s*with:\s*\n\s*version:\s*(\S+)/', $wf, $mm);
check("CI workflows use the image's emscripten ($em) wherever they set up emsdk", substr_count($wf, 'setup-emsdk@') > 0
    && count($mm[1]) === substr_count($wf, 'setup-emsdk@') && array_unique($mm[1]) === [$em], json_encode($mm[1]));
$dcSrc = (string)file_get_contents("$root/tools/playground/docker-compose.yml");
check('compose: Caddy pinned by version and digest', preg_match('/caddy:\d+\.\d+\.\d+@sha256:[0-9a-f]{64}/', $dcSrc) === 1);
$pd = (string)@file_get_contents("$root/.github/workflows/playground-deploy.yml");
check('playground-deploy workflow: GHCR image, Fly deploy only with FLY_API_TOKEN, manual and on tags', has($pd, 'workflow_dispatch:', 'tags:',
    'ghcr.io', 'packages: write', 'FLY_API_TOKEN', '--config fly.toml', 'tools/playground/Dockerfile'));

// ---- phpn deploy --dry-run
$out = run("cd " . escapeshellarg($app) . " && PHPN_SSH='ssh -p 2222' $phpn deploy deploy@example.com --dry-run --release-name 20261201120000", $code);
check('deploy --dry-run prints every step and runs nothing', $code === 0 && has($out,
    '[build] phpn build server.php -o build/demo-server   (skipped: dry run)',
    "'ssh' '-p' '2222' 'deploy@example.com' 'mkdir -p '\\''/srv/demo/releases/20261201120000'\\''",
    "'scp' '" . "$app/build/demo-server' 'deploy@example.com:/srv/demo/releases/20261201120000/server'",
    '--migrate', 'mv -Tf', 'sudo -n systemctl reload-or-restart demo', '--health', 'keep the last 5 releases', 'dry run: nothing was executed')
    && !is_dir("$app/build"), $out);

if ($quick) {
    echo "\n$pass passed, $fail failed (--quick: no simulated deploy)\n";
    exit($fail ? 1 : 0);
}

// ---- phpn deploy against a simulated server (fake ssh/scp run the commands locally; the "server" is $tmp/srv)
$srv = "$tmp/srv";
$sock = stream_socket_server('tcp://127.0.0.1:0');
$port = (int)substr(strrchr(stream_socket_get_name($sock, false), ':'), 1);
fclose($sock);
@mkdir("$srv/shared", 0777, true);
file_put_contents("$srv/shared/.env", "PORT=$port\n");
$env = 'PHPN_SSH=' . escapeshellarg("$root/tests/deploy/fake-ssh.sh") . ' PHPN_SCP=' . escapeshellarg("$root/tests/deploy/fake-scp.sh");
// restart: reload the running server (SIGHUP: zero-downtime re-exec of current/server) or start it
$restart = "cd $srv/shared && { kill -HUP \$(cat pid 2>/dev/null) 2>/dev/null || { PORT=$port nohup $srv/current/server > server.log 2>&1 & echo \$! > pid; }; }";
$deploy = fn (string $extra) => run("cd " . escapeshellarg($app) . " && $env $phpn deploy deploy@sim --dir " . escapeshellarg($srv)
    . ' --restart ' . escapeshellarg($restart) . " --keep 2 $extra", $code) . "\n(exit $code)";

$t = microtime(true);
$out1 = $deploy('--release-name 20260101000001');
check('deploy #1: build, upload, migrate, switch, start, healthy', str_contains($out1, '(exit 0)') && has($out1, 'migrations: up to date', 'healthy', 'deployed')
    && readlink("$srv/current") === "$srv/releases/20260101000001" && is_file("$srv/shared/app.db"), $out1);
printf("     (%.1fs, including the build)\n", microtime(true) - $t);
$pid = (int)@file_get_contents("$srv/shared/pid");
$get = function (string $path) use ($port): string {
    $c = @stream_socket_client("tcp://127.0.0.1:$port", $en, $es, 2);
    if (!$c) {
        return '';
    }
    fwrite($c, "GET $path HTTP/1.0\r\nHost: x\r\n\r\n");
    $r = stream_get_contents($c);
    fclose($c);
    return (string)$r;
};
check('deployed server answers /up and /api', str_contains($get('/up'), '{"status":"ok"}') && str_contains($get('/api/hello/deploy'), 'deploy'));

$bin = "$app/build/demo-server";
$out2 = $deploy('--bin ' . escapeshellarg($bin) . ' --release-name 20260101000002');
check('deploy #2: reload in place (same pid), new release current', str_contains($out2, '(exit 0)') && has($out2, 'healthy')
    && readlink("$srv/current") === "$srv/releases/20260101000002" && (int)@file_get_contents("$srv/shared/pid") === $pid
    && posix_kill($pid, 0), $out2);

// a broken release: exits at once -> health check fails -> previous release switched back and restarted
$broken = "$tmp/broken-server";
file_put_contents($broken, "#!/bin/sh\n[ \"\$1\" = --migrate ] && echo 'migrations: up to date' && exit 0\nexit 1\n");
chmod($broken, 0755);
$out3 = $deploy('--bin ' . escapeshellarg($broken) . ' --release-name 20260101000003');
$healthyAgain = false;
for ($i = 0; $i < 40 && !$healthyAgain; $i++) {
    $healthyAgain = str_contains($get('/up'), '"ok"');
    $healthyAgain || usleep(100000);
}
check('deploy #3 (broken): health check fails, rolled back, serving again', str_contains($out3, '(exit 1)')
    && has($out3, 'unhealthy: rolled back to 20260101000002') && readlink("$srv/current") === "$srv/releases/20260101000002" && $healthyAgain, $out3);

$out4 = $deploy('--bin ' . escapeshellarg($bin) . ' --release-name 20260101000004');
$rels = array_map('basename', glob("$srv/releases/*") ?: []);
check('deploy #4: --keep 2 removes old releases', str_contains($out4, '(exit 0)') && $rels === ['20260101000003', '20260101000004'], implode(' ', $rels) . "\n$out4");

$out5 = $deploy('--bin ' . escapeshellarg($bin) . ' --release-name 20260101000005 --no-restart');
check('deploy --no-restart: switches without reloading or health check', str_contains($out5, '(exit 0)') && !str_contains($out5, 'health')
    && readlink("$srv/current") === "$srv/releases/20260101000005", $out5);

posix_kill((int)@file_get_contents("$srv/shared/pid"), SIGTERM);
usleep(300000);
check('SIGTERM: graceful stop', !posix_kill($pid, 0) && str_contains((string)@file_get_contents("$srv/shared/server.log"), 'phpn http: stopped'),
    (string)@file_get_contents("$srv/shared/server.log"));

echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
