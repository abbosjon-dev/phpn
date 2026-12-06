<?php

declare(strict_types=1);

namespace Phpn\Tools;

/**
 * `phpn playground`: a small compile service for the browser playground (docs/playground.md).
 *
 * POST /api/compile  {"source": "<?php ..."}  ->  {"ok": true, "ui": false, "js": "...", "wasm": "<base64>", ...}
 *                                                  {"ok": false, "error": "main.php:3: ..."}
 * GET  /api/health                             ->  {"ok": true, "limits": {...}}
 * GET  /                                       ->  a stand-alone playground page (docs/assets/playground/)
 *
 * The service only compiles. The program itself runs in the visitor's browser (a sandboxed frame + Web Worker,
 * docs/assets/playground/phpn-run.js), never on the server. Each compile runs `phpn build --target web` as a
 * separate process in a fresh temporary directory, with:
 *   - a wall-clock limit (timeout -s KILL, the whole process group) and rlimits (prlimit: CPU, address space,
 *     file size, open files);
 *   - PHP's open_basedir: the compiler can read only phpn itself, the job directory, the prebuilt runtime and the
 *     emscripten SDK (so `require '/etc/passwd'` fails), and a scrubbed environment;
 *   - no network when user namespaces are available (unshare -rn);
 *   - limits on the source size, the output size, concurrent compiles and compiles per client per minute.
 * See docs/tools/playground.md (security model) and tools/playground/Dockerfile.
 */
final class Playground
{
    /** @var array<string, int|string|bool> */
    public array $cfg;
    private ?bool $userns = null;
    private ?string $emCache = null;

    public const DEFAULTS = [
        'state' => '',             // jobs, rate-limit and slot files (default: <tmp>/phpn-playground)
        'cache' => '',             // the compiler's runtime cache (default: <state>/cache; only it is readable by jobs)
        'max_source' => 65536,     // bytes of PHP source
        'max_output' => 33554432,  // bytes of .js + .wasm
        'timeout' => 90,           // seconds of wall time per compile
        'cpu' => 180,              // seconds of CPU time per process (rlimit)
        'memory' => 4096,          // MB of address space per process (rlimit; 0: none)
        'concurrency' => 2,        // compiles at the same time
        'queue_wait' => 30,        // seconds a request waits for a free slot before 503
        'rate' => 10,              // compiles per client per minute (0: unlimited)
        'origin' => '*',           // Access-Control-Allow-Origin
        'trust_proxy' => false,    // take the client address from X-Forwarded-For (behind a reverse proxy)
        'opt' => '-O1',            // optimization level of playground builds (fast to compile)
        'network' => 'auto',       // auto: unshare -rn when user namespaces work; off: never; require: fail without
    ];

    public function __construct(private string $root, array $cfg = [])
    {
        $this->cfg = array_merge(self::DEFAULTS, $cfg);
        if ($this->cfg['state'] === '') {
            $this->cfg['state'] = sys_get_temp_dir() . '/phpn-playground';
        }
        if ($this->cfg['cache'] === '') {
            $this->cfg['cache'] = $this->cfg['state'] . '/cache';
        }
    }

    /** configuration from PHPN_PLAY_* environment variables (set by `phpn playground` for its router) */
    public static function fromEnv(string $root): self
    {
        $cfg = [];
        foreach (self::DEFAULTS as $k => $v) {
            $e = getenv('PHPN_PLAY_' . strtoupper($k));
            if ($e !== false && $e !== '') {
                $cfg[$k] = is_int($v) ? (int)$e : (is_bool($v) ? in_array(strtolower($e), ['1', 'true', 'yes'], true) : $e);
            }
        }
        return new self($root, $cfg);
    }

    /** @return array<string, string> the configuration as PHPN_PLAY_* variables */
    public function env(): array
    {
        $env = [];
        foreach ($this->cfg as $k => $v) {
            $env['PHPN_PLAY_' . strtoupper($k)] = is_bool($v) ? ($v ? '1' : '0') : (string)$v;
        }
        return $env;
    }

    // ---------------------------------------------------------------- command line

    public const USAGE = <<<TXT
phpn playground [--host 127.0.0.1] [--port 8090] [options]
  Compile service for the browser playground: POST /api/compile, GET / (a playground page).
  --host H            address to listen on (0.0.0.0 in a container)
  --port N            port (default 8090)
  --concurrency N     compiles at the same time (default 2)
  --rate N            compiles per client per minute (default 10, 0: unlimited)
  --timeout S         wall-clock seconds per compile (default 90)
  --memory MB         address-space limit per compiler process (default 4096, 0: none)
  --max-source BYTES  largest accepted source (default 65536)
  --origin URL        Access-Control-Allow-Origin (default *; e.g. https://you.github.io)
  --trust-proxy       client address from X-Forwarded-For (only behind your own reverse proxy)
  --network auto|off|require   cut compiles off the network with user namespaces (default auto)
  --state DIR         job and rate-limit files (default: <tmp>/phpn-playground)
  --cache DIR         the jobs' compiler cache (default: <state>/cache)
  --no-warmup         start without the warm-up compiles (the first requests are then slow)
  --warmup-only       run the warm-up compiles (fills --cache) and exit
  --warm-sdk          build the warm-up programs without the sandbox (fills emscripten's own cache) and exit
  --compile FILE      compile FILE once in the sandbox, print the result as JSON and exit

TXT;

    /** `phpn playground ...` */
    public static function cli(string $root, array $args): never
    {
        $host = '127.0.0.1';
        $port = 8090;
        $cfg = [];
        $warm = true;
        $once = null;
        $warmOnly = false;
        $opts = ['--concurrency' => 'concurrency', '--rate' => 'rate', '--timeout' => 'timeout', '--memory' => 'memory',
            '--max-source' => 'max_source', '--origin' => 'origin', '--network' => 'network', '--state' => 'state',
            '--cache' => 'cache', '--cpu' => 'cpu'];
        while ($args) {
            $a = array_shift($args);
            $val = function () use (&$args, $a): string {
                $v = array_shift($args);
                if ($v === null) {
                    fwrite(STDERR, "phpn playground: $a requires a value\n");
                    exit(1);
                }
                return $v;
            };
            if ($a === '--host') {
                $host = $val();
            } elseif ($a === '--port') {
                $port = (int)$val();
            } elseif (isset($opts[$a])) {
                $k = $opts[$a];
                $v = $val();
                $cfg[$k] = is_int(self::DEFAULTS[$k]) ? (int)$v : $v;
            } elseif ($a === '--trust-proxy') {
                $cfg['trust_proxy'] = true;
            } elseif ($a === '--no-warmup') {
                $warm = false;
            } elseif ($a === '--warmup-only') {
                $warmOnly = true;
            } elseif ($a === '--warm-sdk') {
                exit(self::warmSdk($root));
            } elseif ($a === '--compile') {
                $once = $val();
            } elseif ($a === '-h' || $a === '--help') {
                fwrite(STDOUT, self::USAGE);
                exit(0);
            } else {
                fwrite(STDERR, "phpn playground: unknown argument: $a\n\n" . self::USAGE);
                exit(1);
            }
        }
        if (!in_array($cfg['network'] ?? 'auto', ['auto', 'off', 'require'], true)) {
            fwrite(STDERR, "phpn playground: --network auto|off|require\n");
            exit(1);
        }
        $p = new self($root, $cfg);
        $p->prepareCache();
        $isolated = $p->isolatedNetwork();
        if ($once !== null) {
            $src = @file_get_contents($once);
            if ($src === false) {
                fwrite(STDERR, "phpn playground: cannot read $once\n");
                exit(1);
            }
            $r = $p->compile($src);
            $r['js_bytes'] = strlen($r['js']);
            $r['wasm_bytes'] = strlen($r['wasm']);
            unset($r['js'], $r['wasm']);
            echo json_encode($r, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE), "\n";
            exit($r['ok'] ? 0 : 1);
        }
        is_dir($p->cfg['state']) || mkdir($p->cfg['state'], 0700, true);
        fwrite(STDERR, 'phpn playground: compiles are ' . ($isolated ? 'cut off from the network (user namespace)' : 'NOT network-isolated (no user namespaces)') . "\n");
        if ($warm || $warmOnly) {
            foreach (self::WARMUP as $name => $src) {
                $t = microtime(true);
                $r = $p->compile($src);
                fwrite(STDERR, sprintf("phpn playground: warm-up %-9s %s (%.1fs)\n", $name, $r['ok'] ? 'ok' : 'FAILED', microtime(true) - $t));
                if (!$r['ok']) {
                    fwrite(STDERR, $r['error'] . "\n");
                    exit(1);
                }
            }
            if ($warmOnly) {
                exit(0);
            }
        }
        // one PHP worker per running compile, plus a few for health checks and static files
        $env = array_merge(getenv(), $p->env(), ['PHP_CLI_SERVER_WORKERS' => (string)((int)$p->cfg['concurrency'] + 4)]);
        $server = proc_open([PHP_BINARY, '-S', "$host:$port", $root . '/tools/playground/router.php'],
            [STDIN, ['file', '/dev/null', 'w'], STDERR], $pipes, null, $env);
        if (!is_resource($server)) {
            fwrite(STDERR, "phpn playground: could not start the server\n");
            exit(1);
        }
        $shown = $host === '0.0.0.0' ? 'localhost' : $host;
        fwrite(STDERR, "phpn playground: http://$shown:$port  (POST /api/compile; Ctrl+C to quit)\n");
        $code = proc_close($server);
        exit($code === 0 ? 0 : 1);
    }

    /**
     * --warm-sdk: build the warm-up programs once without the sandbox, so emscripten builds the system libraries
     * each kind of program needs into the SDK's cache (a sandboxed job cannot write there). For container images.
     */
    private static function warmSdk(string $root): int
    {
        $dir = sys_get_temp_dir() . '/phpn-playground-warm-' . getmypid();
        mkdir($dir, 0700, true);
        $failed = 0;
        foreach (self::WARMUP as $name => $src) {
            file_put_contents("$dir/$name.php", $src);
            $cmd = [PHP_BINARY, "$root/bin/phpn", 'build', "$dir/$name.php", '--target', 'web', '-O1', '-o', "$dir/$name.js"];
            $p = proc_open($cmd, [1 => STDOUT, 2 => STDERR], $pipes);
            $code = proc_close($p);
            fwrite(STDERR, "phpn playground: SDK warm-up $name " . ($code === 0 ? 'ok' : 'FAILED') . "\n");
            $failed += $code === 0 ? 0 : 1;
        }
        self::rmrf($dir);
        return $failed ? 1 : 0;
    }

    /** compiled at start-up: fills the runtime caches for each kind of program (plain, ASYNCIFY, UI) */
    public const WARMUP = [
        'console' => "<?php\necho json_encode(['ok' => preg_match('/k/', 'ok')]), \"\\n\";\n",
        'generator' => "<?php\nfunction g() { yield 1; }\nforeach (g() as \$v) { echo \$v, \"\\n\"; }\n",
        'database' => "<?php\n\$db = new PDO('sqlite::memory:');\necho \$db->query('SELECT 1')->fetchColumn(), \"\\n\";\n",
        'ui' => "<?php\nuse Phpn\\Ui\\{App, Label};\n(new App('Warm-up', 200, 100))->run(new Label('Hello'));\n",
    ];

    // ---------------------------------------------------------------- HTTP (router for php -S)

    public function handle(): void
    {
        $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
        $path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
        header('Access-Control-Allow-Origin: ' . $this->cfg['origin']);
        header('Vary: Origin');
        header('X-Content-Type-Options: nosniff');
        if ($method === 'OPTIONS') {
            header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
            header('Access-Control-Allow-Headers: Content-Type');
            header('Access-Control-Max-Age: 86400');
            http_response_code(204);
            return;
        }
        if ($path === '/api/health') {
            $this->json(200, ['ok' => true, 'service' => 'phpn playground', 'limits' => $this->limits()]);
            return;
        }
        if ($path === '/api/compile') {
            if ($method !== 'POST') {
                header('Allow: POST, OPTIONS');
                $this->json(405, ['ok' => false, 'error' => 'POST a JSON body: {"source": "<?php ..."}']);
                return;
            }
            $this->compileRequest();
            return;
        }
        if ($method === 'GET' || $method === 'HEAD') {
            $this->serveStatic($path);
            return;
        }
        $this->json(404, ['ok' => false, 'error' => 'not found']);
    }

    /** @return array<string, int> */
    public function limits(): array
    {
        return [
            'max_source' => (int)$this->cfg['max_source'],
            'timeout' => (int)$this->cfg['timeout'],
            'rate_per_minute' => (int)$this->cfg['rate'],
            'concurrency' => (int)$this->cfg['concurrency'],
        ];
    }

    private function compileRequest(): void
    {
        $t0 = microtime(true);
        $ip = $this->clientIp();
        $max = (int)$this->cfg['max_source'];
        $len = (int)($_SERVER['CONTENT_LENGTH'] ?? 0);
        if ($len > $max * 2 + 1024) {   // JSON escaping can double the size
            $this->json(413, ['ok' => false, 'error' => "the source is too large (limit: $max bytes)"]);
            return;
        }
        $in = fopen('php://input', 'rb');
        $body = (string)stream_get_contents($in, $max * 2 + 1025);
        fclose($in);
        $data = json_decode($body, true);
        $source = is_array($data) && is_string($data['source'] ?? null) ? $data['source'] : null;
        if ($source === null) {
            $this->json(400, ['ok' => false, 'error' => 'expected a JSON body: {"source": "<?php ..."}']);
            return;
        }
        if (strlen($source) > $max) {
            $this->json(413, ['ok' => false, 'error' => "the source is too large (limit: $max bytes)"]);
            return;
        }
        $wait = $this->rateLimit($ip);
        if ($wait > 0) {
            header("Retry-After: $wait");
            $this->json(429, ['ok' => false, 'error' => "too many compiles, try again in {$wait} s"]);
            $this->log($ip, 429, strlen($source), $t0);
            return;
        }
        $slot = $this->acquireSlot();
        if ($slot === null) {
            header('Retry-After: 10');
            $this->json(503, ['ok' => false, 'error' => 'the compile service is busy, try again in a few seconds']);
            $this->log($ip, 503, strlen($source), $t0);
            return;
        }
        try {
            $r = $this->compile($source);
        } finally {
            flock($slot, LOCK_UN);
            fclose($slot);
        }
        if ($r['ok']) {
            $out = ['ok' => true, 'ui' => $r['ui'], 'js' => $r['js'], 'wasm' => base64_encode($r['wasm']),
                'compile_ms' => $r['ms'], 'wasm_bytes' => strlen($r['wasm'])];
            if ($r['warnings'] !== '') {
                $out['warnings'] = $r['warnings'];
            }
            $this->json(200, $out);
        } else {
            $this->json(200, ['ok' => false, 'error' => $r['error'], 'compile_ms' => $r['ms']]);
        }
        $this->log($ip, $r['ok'] ? 200 : 422, strlen($source), $t0);
    }

    private function serveStatic(string $path): void
    {
        if ($path === '/' || $path === '/index.html') {
            header('Content-Type: text/html; charset=utf-8');
            header('Content-Security-Policy: ' . "default-src 'self'; script-src 'self'; style-src 'self' 'unsafe-inline'; "
                . "img-src 'self' data:; frame-src 'self' about: blob: data:; connect-src 'self'");
            echo $this->page();
            return;
        }
        // the playground's own files and, when they were built (tools/build-gallery.php), the pre-built examples
        $map = ['/assets/playground/' => $this->root . '/docs/assets/playground/', '/demos/' => $this->root . '/docs/demos/'];
        foreach ($map as $prefix => $dir) {
            if (!str_starts_with($path, $prefix) || !is_dir($dir)) {
                continue;
            }
            $file = realpath($dir . substr(rawurldecode($path), strlen($prefix)));
            if ($file !== false && str_starts_with($file, realpath($dir) . '/') && is_file($file)) {
                $types = ['js' => 'text/javascript', 'css' => 'text/css', 'wasm' => 'application/wasm', 'json' => 'application/json',
                    'html' => 'text/html; charset=utf-8', 'png' => 'image/png', 'svg' => 'image/svg+xml', 'webmanifest' => 'application/manifest+json'];
                header('Content-Type: ' . ($types[pathinfo($file, PATHINFO_EXTENSION)] ?? 'application/octet-stream'));
                header('Cache-Control: no-cache');
                readfile($file);
                return;
            }
        }
        http_response_code(404);
        header('Content-Type: text/plain');
        echo "not found\n";
    }

    /** the stand-alone page served at / (the docs page uses the same scripts) */
    private function page(): string
    {
        $demos = is_file($this->root . '/docs/demos/examples.json') ? 'demos/' : '';
        return <<<HTML
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>phpn playground</title>
<link rel="stylesheet" href="assets/playground/playground.css">
<style>
  body { margin: 0; font: 15px/1.5 system-ui, sans-serif; background: var(--phpn-bg, #fff); color: var(--phpn-fg, #1f2328); }
  header { display: flex; align-items: baseline; gap: 12px; padding: 14px 20px; border-bottom: 1px solid #8884; }
  header h1 { margin: 0; font-size: 18px; }
  header span { opacity: .7; font-size: 13px; }
  main { padding: 16px 20px; }
  @media (prefers-color-scheme: dark) { body { --phpn-bg: #1e2129; --phpn-fg: #e3e6ed; } }
</style>
</head>
<body>
<header><h1>phpn playground</h1><span>PHP compiled to WebAssembly by this server, run in your browser</span></header>
<main><div id="phpn-playground" data-base="$demos" data-server="."></div></main>
<script src="assets/playground/phpn-run.js"></script>
<script src="assets/playground/playground.js"></script>
</body>
</html>
HTML;
    }

    // ---------------------------------------------------------------- compiling

    /**
     * Compile one program for the browser in a sandboxed child process.
     * @return array{ok: bool, ui: bool, js: string, wasm: string, error: string, warnings: string, ms: int}
     */
    public function compile(string $source): array
    {
        $t0 = microtime(true);
        $res = ['ok' => false, 'ui' => false, 'js' => '', 'wasm' => '', 'error' => '', 'warnings' => '', 'ms' => 0];
        if (!mb_check_encoding($source, 'UTF-8')) {
            $res['error'] = 'the source is not valid UTF-8';
            return $res;
        }
        if (strlen($source) > (int)$this->cfg['max_source']) {
            $res['error'] = 'the source is too large (limit: ' . $this->cfg['max_source'] . ' bytes)';
            return $res;
        }
        $job = $this->jobDir();
        try {
            file_put_contents("$job/main.php", $source);
            mkdir("$job/out", 0700);
            mkdir("$job/build", 0700);
            mkdir("$job/tmp", 0700);
            $log = "$job/log.txt";
            $proc = proc_open($this->command($job), [0 => ['file', '/dev/null', 'r'], 1 => ['file', $log, 'w'], 2 => ['file', $log, 'a']],
                $pipes, $job, $this->childEnv($job));
            if (!is_resource($proc)) {
                $res['error'] = 'internal error: could not start the compiler';
                return $res;
            }
            $code = proc_close($proc);
            $res['ms'] = (int)round((microtime(true) - $t0) * 1000);
            $output = $this->clean((string)@file_get_contents($log, false, null, 0, 65536), $job);
            $js = "$job/out/main.js";
            $wasm = "$job/out/main.wasm";
            if ($code !== 0 || !is_file($js) || !is_file($wasm)) {
                // timeout -s KILL signals its whole process group, itself included: the status is then 9 (or 137)
                $timedOut = in_array($code, [9, 124, 137], true) && $res['ms'] >= (int)$this->cfg['timeout'] * 1000 - 500;
                $res['error'] = match (true) {
                    $timedOut => 'compile time limit exceeded (' . $this->cfg['timeout'] . ' s)',
                    in_array($code, [9, 24, 137, 152], true) => 'the compiler was stopped by a resource limit (CPU time or memory)',
                    trim($output) !== '' => trim($output),
                    default => "the compiler failed (exit code $code)",
                };
                return $res;
            }
            if (filesize($js) + filesize($wasm) > (int)$this->cfg['max_output']) {
                $res['error'] = 'the compiled program is too large';
                return $res;
            }
            $res['js'] = (string)file_get_contents($js);
            $res['wasm'] = (string)file_get_contents($wasm);
            $res['ui'] = str_contains($res['js'], 'phpn-canvas');
            $res['warnings'] = trim($output);
            $res['ok'] = true;
            return $res;
        } finally {
            self::rmrf($job);
        }
    }

    /** @return list<string> the sandboxed `phpn build` command line */
    public function command(string $job): array
    {
        $cmd = [];
        if ($this->hasCommand('prlimit')) {
            $cmd = ['prlimit', '--cpu=' . (int)$this->cfg['cpu'], '--fsize=' . (64 << 20), '--nofile=1024', '--core=0'];
            if ((int)$this->cfg['memory'] > 0) {
                $cmd[] = '--as=' . ((int)$this->cfg['memory'] << 20);
            }
            $cmd[] = '--';
        }
        if ($this->isolatedNetwork()) {
            $cmd = array_merge($cmd, ['unshare', '--user', '--map-root-user', '--net', '--']);
        }
        $cmd = array_merge($cmd, ['timeout', '-s', 'KILL', (string)(int)$this->cfg['timeout']]);
        return array_merge($cmd, [
            PHP_BINARY,
            '-d', 'open_basedir=' . implode(PATH_SEPARATOR, $this->readablePaths($job)),
            '-d', 'memory_limit=1G',
            '-d', 'display_errors=stderr',
            '-d', 'error_reporting=' . (E_ALL & ~E_WARNING & ~E_NOTICE & ~E_DEPRECATED),
            '-d', 'allow_url_fopen=0',
            '-d', 'allow_url_include=0',
            $this->root . '/bin/phpn', 'build', 'main.php', '--target', 'web', (string)$this->cfg['opt'], '-o', 'out/main.js',
        ]);
    }

    /** whether compiles run without network access (a new network namespace) */
    public function isolatedNetwork(): bool
    {
        $mode = (string)$this->cfg['network'];
        if ($mode === 'off') {
            return false;
        }
        if ($this->userns === null) {
            $out = [];
            $code = 1;
            if ($this->hasCommand('unshare')) {
                @exec('unshare --user --map-root-user --net -- true 2>/dev/null', $out, $code);
            }
            $this->userns = $code === 0;
        }
        if (!$this->userns && $mode === 'require') {
            throw new \RuntimeException('phpn playground: user namespaces are not available (unshare -rn failed), so compiles '
                . 'cannot be cut off from the network; run with --network off to accept that');
        }
        return $this->userns;
    }

    /** @return list<string> the only paths the compiler process may open (PHP open_basedir) */
    private function readablePaths(string $job): array
    {
        $paths = [$this->root . '/', $job . '/', $this->cacheDir() . '/', '/usr/share/fonts/truetype/dejavu/'];
        $emcc = getenv('EMCC') ?: trim((string)shell_exec('command -v emcc 2>/dev/null'));
        foreach ([$emcc !== '' ? dirname(realpath($emcc) ?: $emcc, 3) : '', getenv('EMSDK') ?: '', '/opt/emsdk', (getenv('HOME') ?: '/nonexistent') . '/emsdk'] as $sdk) {
            if ($sdk !== '' && is_dir($sdk)) {
                $paths[] = rtrim($sdk, '/') . '/';
            }
        }
        $paths[] = '/dev/null';
        return array_values(array_unique($paths));
    }

    /** @return array<string, string> a scrubbed environment for the compiler (no secrets of the service leak in) */
    private function childEnv(string $job): array
    {
        $env = [
            'PATH' => getenv('PATH') ?: '/usr/local/bin:/usr/bin:/bin',
            'HOME' => "$job/tmp",
            'TMPDIR' => "$job/tmp",
            'LANG' => 'C.UTF-8',
            'PHPN_CACHE' => $this->cacheDir(),
            'PHPN_BUILD_DIR' => "$job/build",
        ];
        foreach (['EMSDK', 'EMCC', 'EM_CONFIG', 'EMSDK_NODE', 'EMSDK_PYTHON'] as $k) {
            if (($v = getenv($k)) !== false && $v !== '') {
                $env[$k] = $v;
            }
        }
        $this->emCache ??= $this->emCache() ?? '';
        if ($this->emCache !== '') {
            $env['EM_CACHE'] = $this->emCache;
        }
        return $env;
    }

    /**
     * The compiler cache of the jobs: a directory of its own (not the user's ~/.cache/phpn, which may hold signing
     * keys), so it can be readable by every job. The prebuilt wasm libraries (PCRE2, SQLite: tools/build-*.sh with
     * PHPN_TARGET=web) are copied into it from the user's cache.
     */
    public function cacheDir(): string
    {
        $dir = (string)$this->cfg['cache'];
        if (!is_dir("$dir/web")) {
            @mkdir("$dir/web", 0755, true);
        }
        return realpath($dir) ?: $dir;
    }

    public function prepareCache(): void
    {
        $user = getenv('PHPN_CACHE') ?: (getenv('XDG_CACHE_HOME') ?: (getenv('HOME') ?: sys_get_temp_dir()) . '/.cache') . '/phpn';
        $dst = $this->cacheDir() . '/web';
        foreach (['pcre2', 'sqlite'] as $lib) {
            if (is_dir("$user/web/$lib") && realpath("$user/web/$lib") !== realpath("$dst/$lib")) {
                self::copyTree("$user/web/$lib", "$dst/$lib");
            }
        }
    }

    /**
     * emscripten writes into its cache on every link (js_output/, symbol_lists/): the jobs get a cache of their own
     * whose sysroot (headers and system libraries, read-only) is a link to the SDK's, so a job never writes into
     * the SDK. A system library that is not in the SDK's cache yet cannot be built by a job: the warm-up builds
     * (or a `phpn build --target web` run outside the service) put them there first.
     */
    public function emCache(): ?string
    {
        $sdkCache = getenv('EM_CACHE') ?: null;
        if ($sdkCache === null) {
            $emcc = getenv('EMCC') ?: trim((string)shell_exec('command -v emcc 2>/dev/null'));
            foreach ([$emcc, (getenv('EMSDK') ?: '/nonexistent') . '/upstream/emscripten/emcc', '/opt/emsdk/upstream/emscripten/emcc',
                (getenv('HOME') ?: '/nonexistent') . '/emsdk/upstream/emscripten/emcc'] as $c) {
                if ($c !== '' && is_file($c)) {
                    $sdkCache = dirname(realpath($c) ?: $c) . '/cache';
                    break;
                }
            }
        }
        if ($sdkCache === null || !is_dir("$sdkCache/sysroot")) {
            return null;
        }
        $dir = $this->cfg['state'] . '/emscripten';
        is_dir($dir) || mkdir($dir, 0700, true);
        if (!is_link("$dir/sysroot")) {
            @symlink(realpath("$sdkCache/sysroot") ?: "$sdkCache/sysroot", "$dir/sysroot");
        }
        foreach (['sysroot_install.stamp', 'sanity.txt'] as $f) {
            if (is_file("$sdkCache/$f") && !is_file("$dir/$f")) {
                copy("$sdkCache/$f", "$dir/$f");
            }
        }
        return $dir;
    }

    private static function copyTree(string $src, string $dst): void
    {
        is_dir($dst) || mkdir($dst, 0755, true);
        foreach (scandir($src) ?: [] as $f) {
            if ($f === '.' || $f === '..' || is_link("$src/$f")) {
                continue;
            }
            if (is_dir("$src/$f")) {
                self::copyTree("$src/$f", "$dst/$f");
            } elseif (!is_file("$dst/$f") || filemtime("$dst/$f") < filemtime("$src/$f")) {
                copy("$src/$f", "$dst/$f");
            }
        }
    }

    private function jobDir(): string
    {
        $base = $this->cfg['state'] . '/jobs';
        is_dir($base) || @mkdir($base, 0700, true);
        $dir = $base . '/' . bin2hex(random_bytes(12));
        mkdir($dir, 0700);
        return $dir;
    }

    /** compiler output with the service's paths removed */
    private function clean(string $out, string $job): string
    {
        $out = str_replace(["$job/out/", "$job/build/", "$job/tmp/", "$job/"], '', $out);
        $out = str_replace([$this->root . '/', $this->cacheDir() . '/'], ['phpn/', 'cache/'], $out);
        $out = (string)preg_replace('/\e\[[0-9;]*m/', '', $out);
        return strlen($out) > 16384 ? substr($out, 0, 16384) . "\n…" : $out;
    }

    private function hasCommand(string $name): bool
    {
        static $found = [];
        return $found[$name] ??= trim((string)shell_exec('command -v ' . escapeshellarg($name) . ' 2>/dev/null')) !== '';
    }

    public static function rmrf(string $dir): void
    {
        if (!is_dir($dir) || is_link($dir)) {
            @unlink($dir);
            return;
        }
        foreach (scandir($dir) ?: [] as $f) {
            if ($f !== '.' && $f !== '..') {
                self::rmrf("$dir/$f");
            }
        }
        @rmdir($dir);
    }

    // ---------------------------------------------------------------- limits

    public function clientIp(): string
    {
        $ip = (string)($_SERVER['REMOTE_ADDR'] ?? '?');
        if ($this->cfg['trust_proxy'] && !empty($_SERVER['HTTP_X_FORWARDED_FOR'])) {
            $parts = array_map('trim', explode(',', (string)$_SERVER['HTTP_X_FORWARDED_FOR']));
            $ip = (string)end($parts);   // the address the (trusted) proxy saw
        }
        return $ip;
    }

    /** sliding window of compiles per client per minute; returns the seconds to wait (0: allowed, and counted) */
    public function rateLimit(string $ip): int
    {
        $rate = (int)$this->cfg['rate'];
        if ($rate <= 0) {
            return 0;
        }
        $dir = $this->cfg['state'] . '/rate';
        is_dir($dir) || @mkdir($dir, 0700, true);
        $f = fopen("$dir/" . sha1($ip) . '.json', 'c+');
        if ($f === false) {
            return 0;
        }
        flock($f, LOCK_EX);
        $now = time();
        $hits = array_values(array_filter((array)json_decode((string)stream_get_contents($f), true), fn ($t) => is_int($t) && $t > $now - 60));
        $wait = 0;
        if (count($hits) >= $rate) {
            $wait = max(1, $hits[0] + 60 - $now);
        } else {
            $hits[] = $now;
        }
        ftruncate($f, 0);
        rewind($f);
        fwrite($f, json_encode($hits));
        flock($f, LOCK_UN);
        fclose($f);
        return $wait;
    }

    /** one of `concurrency` slot locks, waiting up to queue_wait seconds; null when all stay busy */
    public function acquireSlot()
    {
        $dir = $this->cfg['state'] . '/slots';
        is_dir($dir) || @mkdir($dir, 0700, true);
        $n = max(1, (int)$this->cfg['concurrency']);
        $deadline = microtime(true) + (int)$this->cfg['queue_wait'];
        do {
            for ($i = 0; $i < $n; $i++) {
                $f = fopen("$dir/slot-$i.lock", 'c');
                if ($f !== false && flock($f, LOCK_EX | LOCK_NB)) {
                    return $f;
                }
                if ($f !== false) {
                    fclose($f);
                }
            }
            usleep(250000);
        } while (microtime(true) < $deadline);
        return null;
    }

    private function json(int $status, array $data): void
    {
        http_response_code($status);
        header('Content-Type: application/json');
        header('Cache-Control: no-store');
        echo json_encode($data, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    }

    private function log(string $ip, int $status, int $bytes, float $t0): void
    {
        file_put_contents('php://stderr', sprintf("[%s] compile %s %d %dB %dms\n", date('H:i:s'), substr(sha1($ip), 0, 8),
            $status, $bytes, (int)((microtime(true) - $t0) * 1000)));
    }
}
