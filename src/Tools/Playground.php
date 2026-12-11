<?php

declare(strict_types=1);

namespace Phpn\Tools;

/**
 * `phpn playground`: the service behind the browser playground (docs/playground.md, docs/tools/playground.md).
 *
 * POST /api/compile  {"source": "<?php ..."}  ->  {"ok": true, "ui": false, "js": "...", "wasm": "<base64>", "cached": false, ...}
 *                                                  {"ok": false, "error": "main.php:3: ..."}
 * POST /api/run      {"source": "...", "stdin": ""}  ->  {"ok": true, "output": "...", "exit_code": 0, "reason": "exit", ...}
 *                                                  (only with --run: console programs run on the server, sandboxed)
 * POST /api/share    {"source": "..."}            ->  {"ok": true, "id": "Ab3dE5fG7h"}
 * GET  /api/share/ID                             ->  {"ok": true, "source": "..."}
 * GET  /api/health                               ->  {"ok": true, "limits": {...}, "features": {...}, "busy": 0}
 * GET  /                                         ->  a stand-alone playground page (docs/assets/playground/)
 *
 * Programs normally run in the visitor's browser (a sandboxed frame + Web Worker, docs/assets/playground/phpn-run.js).
 * Each compile runs `phpn build --target web` as a separate process in a fresh temporary directory, with:
 *   - a wall-clock limit (timeout -s KILL, the whole process group) and rlimits (prlimit: CPU, address space,
 *     file size, open files);
 *   - PHP's open_basedir: the compiler can read only phpn itself, the job directory, the prebuilt runtime and the
 *     emscripten SDK (so `require '/etc/passwd'` fails), and a scrubbed environment;
 *   - no network when user namespaces are available (unshare -rn);
 *   - limits on the source size, the output size, concurrent jobs (a queue) and jobs per client per minute.
 * Compiled programs are cached by the hash of their source (and of the compiler), so a shared link or an example
 * compiles once. With --run, the same .wasm runs under node with its permission model (no host files, no
 * processes), in the same namespaces and limits, plus a WebAssembly memory cap and an output cap.
 * See docs/tools/playground.md (security model) and tools/playground/Dockerfile.
 */
final class Playground
{
    /** @var array<string, int|string|bool> */
    public array $cfg;
    private ?bool $userns = null;
    private ?string $emCache = null;
    private ?string $nodePerm = null;
    private string $requestId = '';

    public const DEFAULTS = [
        'state' => '',             // jobs, rate-limit and slot files (default: <tmp>/phpn-playground)
        'cache' => '',             // the compiler's runtime cache (default: <state>/cache; only it is readable by jobs)
        'compiled' => '',          // compiled programs by source hash (default: <state>/compiled)
        'compiled_mb' => 256,      // size of that cache (0: no cache)
        'snippets' => '',          // shared snippets (default: <state>/snippets; keep it on a volume)
        'share' => true,           // POST /api/share, GET /api/share/ID
        'share_rate' => 30,        // shares per client per minute
        'share_mb' => 256,         // total size of the stored snippets (507 when full)
        'max_source' => 65536,     // bytes of PHP source
        'max_stdin' => 65536,      // bytes of STDIN for /api/run
        'max_output' => 33554432,  // bytes of .js + .wasm
        'timeout' => 90,           // seconds of wall time per compile
        'cpu' => 180,              // seconds of CPU time per process (rlimit)
        'memory' => 4096,          // MB of address space per compiler process (rlimit; 0: none)
        'concurrency' => 2,        // compiles (and runs) at the same time
        'procs' => 256,            // processes + threads per compile (RLIMIT_NPROC inside the job's user namespace; 0: none)
        'queue_wait' => 30,        // seconds a request waits for a free slot before 503
        'rate' => 10,              // compiles and runs per client per minute (0: unlimited); cached compiles are free
        'origin' => '*',           // Access-Control-Allow-Origin
        'trust_proxy' => false,    // take the client address from X-Forwarded-For (behind a reverse proxy)
        'opt' => '-O1',            // optimization level of playground builds (fast to compile)
        'network' => 'auto',       // auto: unshare -rn when user namespaces work; off: never; require: fail without
        'run' => false,            // POST /api/run: run console programs on the server (node, sandboxed)
        'run_timeout' => 10,       // seconds of wall time per run
        'run_cpu' => 10,           // seconds of CPU time per run (rlimit)
        'run_memory' => 256,       // MB of WebAssembly memory per run
        'run_output' => 65536,     // bytes of output kept from a run (the run is stopped there)
        'run_procs' => 64,         // processes + threads per run (node's own threads; RLIMIT_NPROC as for procs)
        'build_id' => '',          // the compiler's fingerprint for the cache key (default: computed from phpn's files)
    ];

    public function __construct(private string $root, array $cfg = [])
    {
        $this->cfg = array_merge(self::DEFAULTS, $cfg);
        if ($this->cfg['state'] === '') {
            $this->cfg['state'] = sys_get_temp_dir() . '/phpn-playground';
        }
        foreach (['cache', 'compiled', 'snippets'] as $k) {
            if ($this->cfg[$k] === '') {
                $this->cfg[$k] = $this->cfg['state'] . '/' . $k;
            }
        }
    }

    /** configuration from PHPN_PLAY_* environment variables (set by `phpn playground` for its router) */
    public static function fromEnv(string $root): self
    {
        $cfg = [];
        foreach (self::DEFAULTS as $k => $v) {
            $e = getenv('PHPN_PLAY_' . strtoupper($k));
            if ($e !== false && $e !== '') {
                $cfg[$k] = is_int($v) ? (int)$e : (is_bool($v) ? in_array(strtolower($e), ['1', 'true', 'yes', 'on'], true) : $e);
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
  The playground service: compiles PHP to WebAssembly for the browser playground, shares snippets and,
  with --run, runs console programs on the server in a sandbox. Every option also reads PHPN_PLAY_<NAME>.
  --host H            address to listen on (0.0.0.0 in a container)
  --port N            port (default 8090)
  --concurrency N     compiles/runs at the same time (default 2); more requests wait in a queue
  --queue-wait S      seconds a request waits for a free slot before 503 (default 30)
  --rate N            compiles/runs per client per minute (default 10, 0: unlimited; cached compiles are free)
  --timeout S         wall-clock seconds per compile (default 90)
  --memory MB         address-space limit per compiler process (default 4096, 0: none)
  --procs N           processes + threads per compile, with user namespaces (default 256, 0: none)
  --max-source BYTES  largest accepted source (default 65536)
  --origin URL        Access-Control-Allow-Origin (default *; e.g. https://you.github.io)
  --trust-proxy       client address from X-Forwarded-For (only behind your own reverse proxy)
  --network auto|off|require   cut compiles and runs off the network with user namespaces (default auto)
  --run               also run console programs on the server: POST /api/run (node, sandboxed)
  --run-timeout S     wall-clock seconds per run (default 10)
  --run-memory MB     WebAssembly memory per run (default 256)
  --run-output BYTES  output kept per run; the run is stopped there (default 65536)
  --run-cpu S         CPU seconds per run (default 10)
  --run-procs N       processes + threads per run, with user namespaces (default 64, 0: none)
  --no-share          disable POST /api/share (share links then live in the URL only)
  --state DIR         job, queue and rate-limit files (default: <tmp>/phpn-playground)
  --cache DIR         the jobs' compiler cache (default: <state>/cache)
  --compiled DIR      compiled programs by source hash (default: <state>/compiled; --compiled-mb, 0: off)
  --snippets DIR      shared snippets (default: <state>/snippets; keep it on a persistent volume)
  --no-warmup         start without the warm-up compiles (the first requests are then slow)
  --warmup-only       run the warm-up compiles (fills --cache) and exit
  --warm-sdk          build the warm-up programs without the sandbox (fills emscripten's own cache) and exit
  --compile FILE      compile FILE once in the sandbox, print the result as JSON and exit
  --server auto|builtin|fpm   builtin: php -S; fpm: php-fpm behind caddy (for a public service; auto: fpm
                      when php-fpm and caddy are installed, as in the container image)
  --check             print the sandbox this host offers (namespaces, prlimit, node permissions) and exit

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
        $check = false;
        $server = 'auto';
        $opts = ['--concurrency' => 'concurrency', '--rate' => 'rate', '--timeout' => 'timeout', '--memory' => 'memory',
            '--max-source' => 'max_source', '--origin' => 'origin', '--network' => 'network', '--state' => 'state',
            '--cache' => 'cache', '--cpu' => 'cpu', '--queue-wait' => 'queue_wait', '--compiled' => 'compiled',
            '--compiled-mb' => 'compiled_mb', '--snippets' => 'snippets', '--share-rate' => 'share_rate',
            '--share-mb' => 'share_mb', '--run-timeout' => 'run_timeout', '--run-cpu' => 'run_cpu',
            '--run-memory' => 'run_memory', '--run-output' => 'run_output', '--max-stdin' => 'max_stdin', '--opt' => 'opt',
            '--procs' => 'procs', '--run-procs' => 'run_procs'];
        // the environment first (PHPN_PLAY_*: containers, Fly/Render settings), then the command line
        $cfg = self::fromEnv($root)->cfg;
        foreach (['state', 'cache', 'compiled', 'snippets'] as $k) {
            if (getenv('PHPN_PLAY_' . strtoupper($k)) === false || getenv('PHPN_PLAY_' . strtoupper($k)) === '') {
                unset($cfg[$k]);   // derived from --state below unless given
            }
        }
        if (($p = getenv('PORT')) !== false && ctype_digit($p)) {
            $port = (int)$p;       // Render, Fly, Heroku-style platforms
        }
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
            } elseif ($a === '--run') {
                $cfg['run'] = true;
            } elseif ($a === '--no-share') {
                $cfg['share'] = false;
            } elseif ($a === '--no-warmup') {
                $warm = false;
            } elseif ($a === '--warmup-only') {
                $warmOnly = true;
            } elseif ($a === '--warm-sdk') {
                exit(self::warmSdk($root));
            } elseif ($a === '--compile') {
                $once = $val();
            } elseif ($a === '--server') {
                $server = $val();
            } elseif ($a === '--check') {
                $check = true;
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
        if (!in_array($server, ['auto', 'builtin', 'fpm'], true)) {
            fwrite(STDERR, "phpn playground: --server auto|builtin|fpm\n");
            exit(1);
        }
        if ($server === 'auto') {
            $server = self::fpmBinaries() !== null ? 'fpm' : 'builtin';
        }
        $p = new self($root, $cfg);
        $p->cfg['build_id'] = $p->buildId();
        try {
            $isolated = $p->isolatedNetwork();
        } catch (\RuntimeException $e) {
            fwrite(STDERR, $e->getMessage() . "\n");
            exit(1);
        }
        if ($check) {
            echo json_encode($p->sandboxInfo(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), "\n";
            exit(0);
        }
        $p->prepareCache();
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
        foreach (['state', 'snippets', 'compiled'] as $k) {
            is_dir($p->cfg[$k]) || @mkdir($p->cfg[$k], 0700, true);
        }
        $p->sweep(0);
        if ($p->cfg['run'] && $p->node() === null) {
            fwrite(STDERR, "phpn playground: --run needs node (PHPN_NODE, EMSDK_NODE or node on PATH)\n");
            exit(1);
        }
        $p->log('info', 'start', ['network_isolated' => $isolated, 'run' => (bool)$p->cfg['run'],
            'node_permission' => $p->cfg['run'] ? $p->nodePermissionFlag() !== '' : null, 'build_id' => $p->cfg['build_id']]);
        if (!$isolated) {
            fwrite(STDERR, "phpn playground: user namespaces are not available: jobs keep this host's network "
                . "(see docs/tools/playground.md, \"Security model\")\n");
        }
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
        $code = $server === 'fpm' ? $p->serveFpm($host, $port) : $p->serveBuiltin($host, $port);
        $p->log('info', 'stop', ['code' => $code]);
        exit($code);
    }

    /** `--server` auto: php-fpm + Caddy when both are installed (the container), else php -S */
    public static function fpmBinaries(): ?array
    {
        $fpm = null;
        foreach (['php-fpm' . PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION, 'php-fpm'] as $n) {
            foreach (['', '/usr/sbin/', '/usr/local/sbin/'] as $dir) {
                $c = $dir === '' ? trim((string)shell_exec('command -v ' . escapeshellarg($n) . ' 2>/dev/null')) : $dir . $n;
                if ($c !== '' && is_executable($c)) {
                    $fpm ??= $c;
                }
            }
        }
        $caddy = trim((string)shell_exec('command -v caddy 2>/dev/null'));
        return $fpm !== null && $caddy !== '' ? ['fpm' => $fpm, 'caddy' => $caddy] : null;
    }

    /**
     * php -S with workers: simple, but a worker can accept two connections at once and then answers them one
     * after the other (a request can wait behind a long compile although other workers are free). Fine for
     * one person; a public service uses --server fpm.
     */
    private function serveBuiltin(string $host, int $port): int
    {
        // one PHP worker per running job, plus a few for health checks, shares and static files; -q: no access log
        // lines from php -S (the service writes one JSON line per request itself)
        $env = array_merge(getenv(), $this->env(), ['PHP_CLI_SERVER_WORKERS' => (string)((int)$this->cfg['concurrency'] + 6)]);
        $server = proc_open([PHP_BINARY, '-q', '-S', "$host:$port", $this->root . '/tools/playground/router.php'],
            [STDIN, ['file', '/dev/null', 'w'], STDERR], $pipes, null, $env);
        if (!is_resource($server)) {
            fwrite(STDERR, "phpn playground: could not start the server\n");
            return 1;
        }
        $this->onStop([$server]);
        $shown = $host === '0.0.0.0' ? 'localhost' : $host;
        fwrite(STDERR, "phpn playground: http://$shown:$port  (php -S; POST /api/compile; Ctrl+C to quit)\n");
        $code = proc_close($server);
        return $code === 0 || $code === 143 || $code === -1 ? 0 : 1;
    }

    /**
     * php-fpm (a fixed pool: every request gets an idle worker) behind Caddy (HTTP, request size limit, timeouts),
     * both started and stopped by this process. Their configuration goes into <state>/server/.
     */
    private function serveFpm(string $host, int $port): int
    {
        $bin = self::fpmBinaries();
        if ($bin === null) {
            fwrite(STDERR, "phpn playground: --server fpm needs php-fpm and caddy on the PATH\n");
            return 1;
        }
        $dir = $this->cfg['state'] . '/server';
        is_dir($dir) || mkdir($dir, 0700, true);
        $sock = "$dir/fpm.sock";
        $workers = (int)$this->cfg['concurrency'] + 6;
        $hard = (int)$this->cfg['timeout'] + (int)$this->cfg['queue_wait'] + (int)$this->cfg['run_timeout'] + 60;
        $env = '';
        foreach ($this->env() as $k => $v) {
            $env .= "env[$k] = " . json_encode($v, JSON_UNESCAPED_SLASHES) . "\n";
        }
        foreach (['PATH', 'EMSDK', 'EMSDK_NODE', 'EM_CONFIG', 'EMCC', 'PHPN_NODE', 'PHPN_CACHE', 'HOME'] as $k) {
            if (($v = getenv($k)) !== false && $v !== '') {
                $env .= "env[$k] = " . json_encode($v, JSON_UNESCAPED_SLASHES) . "\n";
            }
        }
        file_put_contents("$dir/php-fpm.conf", <<<INI
[global]
error_log = /proc/self/fd/2
log_level = warning
log_limit = 65536
daemonize = no

[playground]
listen = $sock
listen.mode = 0600
pm = static
pm.max_children = $workers
pm.max_requests = 500
request_terminate_timeout = {$hard}s
catch_workers_output = yes
decorate_workers_output = no
clear_env = yes
$env
INI);
        $max = (int)$this->cfg['max_source'] * 2 + (int)$this->cfg['max_stdin'] * 2 + 4096;
        $bind = $host === '0.0.0.0' ? '' : "\n\tbind $host";
        // behind a reverse proxy (--trust-proxy: Caddy of docker-compose.yml, Fly's edge), this Caddy keeps the
        // X-Forwarded-For it gets from private addresses and appends its peer; otherwise it would replace the
        // header with the proxy's address and every visitor would share one rate-limit budget (clientIp())
        $trusted = $this->cfg['trust_proxy'] ? "\n\t\ttrusted_proxies private_ranges" : '';
        file_put_contents("$dir/Caddyfile", <<<CADDY
{
	admin off
	auto_https off
	servers {
		timeouts {
			read_header 10s
			idle 60s
		}
	}
}

http://:$port {{$bind}
	request_body {
		max_size $max
	}
	root * {$this->root}/tools/playground
	rewrite * /router.php
	php_fastcgi unix/$sock {{$trusted}
		read_timeout {$hard}s
		write_timeout {$hard}s
	}
}
CADDY);
        $fpm = proc_open(array_merge([$bin['fpm'], '-F', '-y', "$dir/php-fpm.conf"], function_exists('posix_geteuid') && posix_geteuid() === 0 ? ['-R'] : []),
            [['file', '/dev/null', 'r'], STDERR, STDERR], $pipes);
        for ($i = 0; $i < 100 && !file_exists($sock); $i++) {
            usleep(50000);
        }
        $caddy = proc_open([$bin['caddy'], 'run', '--adapter', 'caddyfile', '--config', "$dir/Caddyfile"], [['file', '/dev/null', 'r'],
            ['file', '/dev/null', 'w'], ['file', "$dir/caddy.log", 'w']], $pipes2, null,
            ['PATH' => getenv('PATH') ?: '/usr/bin:/bin', 'HOME' => $dir, 'XDG_DATA_HOME' => "$dir/data", 'XDG_CONFIG_HOME' => "$dir/config"]);
        if (!is_resource($fpm) || !is_resource($caddy)) {
            fwrite(STDERR, "phpn playground: could not start php-fpm or caddy\n");
            return 1;
        }
        $this->onStop([$fpm, $caddy]);
        $shown = $host === '0.0.0.0' ? 'localhost' : $host;
        fwrite(STDERR, "phpn playground: http://$shown:$port  (php-fpm, $workers workers, behind caddy; POST /api/compile)\n");
        // when one of the two ends, stop the other
        while (true) {
            $a = proc_get_status($fpm);
            $b = proc_get_status($caddy);
            if (!$a['running'] || !$b['running']) {
                if (!$b['running']) {
                    fwrite(STDERR, "phpn playground: caddy stopped: " . trim((string)@file_get_contents("$dir/caddy.log", false, null, 0, 4000)) . "\n");
                }
                foreach ([$a, $b] as $st) {
                    if ($st['running']) {
                        @posix_kill($st['pid'], SIGTERM);
                    }
                }
                $code = !$a['running'] ? $a['exitcode'] : $b['exitcode'];
                proc_close($fpm);
                proc_close($caddy);
                return $this->stopping || in_array($code, [0, -1, 143], true) ? 0 : 1;
            }
            usleep(200000);
        }
    }

    private bool $stopping = false;

    /** docker stop / Ctrl+C: stop the server processes (and their workers) and leave */
    private function onStop(array $procs): void
    {
        if (!function_exists('pcntl_signal')) {
            return;
        }
        $stop = function () use ($procs): void {
            $this->stopping = true;
            foreach ($procs as $proc) {
                $st = proc_get_status($proc);
                if ($st['running']) {
                    @posix_kill($st['pid'], SIGTERM);
                }
            }
        };
        pcntl_async_signals(true);
        pcntl_signal(SIGTERM, $stop);
        pcntl_signal(SIGINT, $stop);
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
        $t0 = microtime(true);
        $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
        $path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
        $rid = (string)($_SERVER['HTTP_X_REQUEST_ID'] ?? '');
        $this->requestId = preg_match('/^[A-Za-z0-9._-]{8,64}$/', $rid) ? $rid : bin2hex(random_bytes(8));
        header('X-Request-Id: ' . $this->requestId);
        header('Access-Control-Allow-Origin: ' . $this->cfg['origin']);
        header('Access-Control-Expose-Headers: X-Request-Id, Retry-After');
        header('Vary: Origin');
        header('X-Content-Type-Options: nosniff');
        header('Referrer-Policy: no-referrer');
        try {
            $this->route($method, $path);
        } catch (\Throwable $e) {
            // never a PHP error page: one JSON answer and one log line with the cause
            $this->log('error', 'exception', ['path' => $path, 'error' => $e->getMessage(), 'at' => basename($e->getFile()) . ':' . $e->getLine()]);
            if (!headers_sent()) {
                $this->json(500, ['ok' => false, 'error' => 'internal error (request ' . $this->requestId . ')']);
            }
        }
        if (random_int(1, 200) === 1) {
            $this->sweep(3600);   // now and then: stale job directories and rate-limit files
        }
        if (str_starts_with($path, '/api/') && $method !== 'OPTIONS') {
            $this->log('info', 'request', ['method' => $method, 'path' => strlen($path) > 64 ? substr($path, 0, 64) : $path,
                'status' => http_response_code(), 'ms' => (int)((microtime(true) - $t0) * 1000), 'client' => $this->clientHash()]
                + $this->logFields);
        }
    }

    /** @var array<string, mixed> extra fields of this request's log line */
    private array $logFields = [];

    private function route(string $method, string $path): void
    {
        if ($method === 'OPTIONS') {
            header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
            header('Access-Control-Allow-Headers: Content-Type, X-Request-Id');
            header('Access-Control-Max-Age: 86400');
            http_response_code(204);
            return;
        }
        if ($path === '/api/health' || $path === '/healthz') {
            $this->json(200, $this->health());
            return;
        }
        $post = ['/api/compile' => 'compileRequest', '/api/run' => 'runRequest', '/api/share' => 'shareRequest'];
        if (isset($post[$path])) {
            if ($method !== 'POST') {
                header('Allow: POST, OPTIONS');
                $this->json(405, ['ok' => false, 'error' => 'POST a JSON body: {"source": "<?php ..."}']);
                return;
            }
            $this->{$post[$path]}();
            return;
        }
        if (preg_match('#^/api/share/([A-Za-z0-9_-]+)$#', $path, $m)) {
            $this->snippetRequest($m[1]);
            return;
        }
        if (str_starts_with($path, '/api/')) {
            $this->json(404, ['ok' => false, 'error' => 'no such API: ' . $path]);
            return;
        }
        if ($method === 'GET' || $method === 'HEAD') {
            $this->serveStatic($path);
            return;
        }
        $this->json(405, ['ok' => false, 'error' => 'method not allowed']);
    }

    /** @return array<string, mixed> GET /api/health */
    public function health(): array
    {
        return ['ok' => true, 'service' => 'phpn playground', 'build' => substr((string)$this->cfg['build_id'] ?: $this->buildId(), 0, 12),
            'limits' => $this->limits(), 'features' => ['compile' => true, 'run' => (bool)$this->cfg['run'], 'share' => (bool)$this->cfg['share']],
            'busy' => $this->busySlots(), 'network_isolated' => $this->isolatedNetwork()];
    }

    /** @return array<string, int> */
    public function limits(): array
    {
        $l = [
            'max_source' => (int)$this->cfg['max_source'],
            'timeout' => (int)$this->cfg['timeout'],
            'rate_per_minute' => (int)$this->cfg['rate'],
            'concurrency' => (int)$this->cfg['concurrency'],
            'queue_wait' => (int)$this->cfg['queue_wait'],
        ];
        if ($this->cfg['run']) {
            $l += ['run_timeout' => (int)$this->cfg['run_timeout'], 'run_cpu' => (int)$this->cfg['run_cpu'],
                'run_memory_mb' => (int)$this->cfg['run_memory'], 'run_output' => (int)$this->cfg['run_output'],
                'max_stdin' => (int)$this->cfg['max_stdin']];
        }
        return $l;
    }

    /**
     * The JSON body of a POST, with "source" checked (and "stdin" when $stdin). Answers 400/413 itself.
     * @return array{source: string, stdin: string}|null
     */
    private function readSource(bool $stdin = false): ?array
    {
        $max = (int)$this->cfg['max_source'];
        $limit = $max * 2 + ($stdin ? (int)$this->cfg['max_stdin'] * 2 : 0) + 1024;   // JSON escaping can double the size
        $len = (int)($_SERVER['CONTENT_LENGTH'] ?? 0);
        if ($len > $limit) {
            $this->json(413, ['ok' => false, 'error' => "the source is too large (limit: $max bytes)"]);
            return null;
        }
        $in = fopen('php://input', 'rb');
        $body = (string)stream_get_contents($in, $limit + 1);
        fclose($in);
        if (strlen($body) > $limit) {
            $this->json(413, ['ok' => false, 'error' => "the source is too large (limit: $max bytes)"]);
            return null;
        }
        $data = json_decode($body, true);
        $source = is_array($data) && is_string($data['source'] ?? null) ? $data['source'] : null;
        $in = is_array($data) && is_string($data['stdin'] ?? null) ? $data['stdin'] : '';
        if ($source === null) {
            $this->json(400, ['ok' => false, 'error' => 'expected a JSON body: {"source": "<?php ..."}']);
            return null;
        }
        $this->logFields['bytes'] = strlen($source);
        if (strlen($source) > $max) {
            $this->json(413, ['ok' => false, 'error' => "the source is too large (limit: $max bytes)"]);
            return null;
        }
        if (strlen($in) > (int)$this->cfg['max_stdin']) {
            $this->json(413, ['ok' => false, 'error' => 'the input is too large (limit: ' . $this->cfg['max_stdin'] . ' bytes)']);
            return null;
        }
        if (!mb_check_encoding($source, 'UTF-8')) {
            $this->json(400, ['ok' => false, 'error' => 'the source is not valid UTF-8']);
            return null;
        }
        return ['source' => $source, 'stdin' => $in];
    }

    /** 429 with Retry-After when the client used up its budget; true when the request may go on */
    private function admit(string $bucket, int $rate): bool
    {
        $wait = $this->rateLimit($this->clientIp(), $bucket, $rate);
        if ($wait > 0) {
            header("Retry-After: $wait");
            $this->json(429, ['ok' => false, 'error' => "too many requests, try again in {$wait} s"]);
            return false;
        }
        return true;
    }

    private function busy503(): void
    {
        header('Retry-After: 10');
        $this->json(503, ['ok' => false, 'error' => 'the playground is busy, try again in a few seconds']);
    }

    private function compileRequest(): void
    {
        $in = $this->readSource();
        if ($in === null) {
            return;
        }
        $r = $this->cached($in['source']);
        if ($r === null) {
            if (!$this->admit('compile', (int)$this->cfg['rate'])) {
                return;
            }
            $slot = $this->acquireSlot();
            if ($slot === null) {
                $this->busy503();
                return;
            }
            try {
                $r = $this->compileCached($in['source']);
            } finally {
                self::releaseSlot($slot);
            }
        }
        $this->logFields += ['cached' => $r['cached'], 'compiled' => $r['ok']];
        if ($r['ok']) {
            $out = ['ok' => true, 'ui' => $r['ui'], 'js' => $r['js'], 'wasm' => base64_encode($r['wasm']),
                'compile_ms' => $r['ms'], 'wasm_bytes' => strlen($r['wasm']), 'cached' => $r['cached']];
            if ($r['warnings'] !== '') {
                $out['warnings'] = $r['warnings'];
            }
            $this->json(200, $out);
        } else {
            $this->json(200, ['ok' => false, 'error' => $r['error'], 'compile_ms' => $r['ms'], 'cached' => $r['cached']]);
        }
    }

    private function runRequest(): void
    {
        if (!$this->cfg['run']) {
            $this->json(404, ['ok' => false, 'error' => 'this service does not run programs (start it with --run); they run in your browser']);
            return;
        }
        $in = $this->readSource(true);
        if ($in === null || !$this->admit('compile', (int)$this->cfg['rate'])) {
            return;
        }
        $slot = $this->acquireSlot();
        if ($slot === null) {
            $this->busy503();
            return;
        }
        try {
            $c = $this->compileCached($in['source']);
            if (!$c['ok']) {
                $this->logFields += ['cached' => $c['cached'], 'compiled' => false];
                $this->json(200, ['ok' => false, 'error' => $c['error'], 'compile_ms' => $c['ms'], 'cached' => $c['cached']]);
                return;
            }
            if ($c['ui']) {
                $this->json(200, ['ok' => false, 'error' => 'UI programs (Phpn\Ui, Phpn\App) run in the browser only: use /api/compile']);
                return;
            }
            $r = $this->run($c, $in['stdin']);
        } finally {
            self::releaseSlot($slot);
        }
        $this->logFields += ['cached' => $c['cached'], 'compiled' => true, 'reason' => $r['reason'], 'exit_code' => $r['exit_code'],
            'run_ms' => $r['ms']];
        $this->json(200, ['ok' => true, 'output' => $r['output'], 'exit_code' => $r['exit_code'], 'reason' => $r['reason'],
            'truncated' => $r['truncated'], 'run_ms' => $r['ms'], 'compile_ms' => $c['ms'], 'cached' => $c['cached']]);
    }

    private function shareRequest(): void
    {
        if (!$this->cfg['share']) {
            $this->json(404, ['ok' => false, 'error' => 'sharing is disabled on this service: share links carry the source in the URL']);
            return;
        }
        $in = $this->readSource();
        if ($in === null || !$this->admit('share', (int)$this->cfg['share_rate'])) {
            return;
        }
        $id = $this->share($in['source']);
        if ($id === null) {
            $this->json(507, ['ok' => false, 'error' => 'the snippet storage is full']);
            return;
        }
        $this->logFields['snippet'] = $id;
        $this->json(200, ['ok' => true, 'id' => $id]);
    }

    private function snippetRequest(string $id): void
    {
        $src = $this->snippet($id);
        if ($src === null) {
            $this->json(404, ['ok' => false, 'error' => 'no such snippet']);
            return;
        }
        header('Cache-Control: public, max-age=31536000, immutable');   // an id names one source, forever
        http_response_code(200);
        header('Content-Type: application/json');
        echo json_encode(['ok' => true, 'id' => $id, 'source' => $src], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    private function serveStatic(string $path): void
    {
        if ($path === '/' || $path === '/index.html') {
            header('Content-Type: text/html; charset=utf-8');
            header('Cache-Control: no-cache');
            header('Content-Security-Policy: ' . $this->pageCsp());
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
                header('Content-Length: ' . filesize($file));
                if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'HEAD') {
                    readfile($file);
                }
                return;
            }
        }
        http_response_code(404);
        header('Content-Type: text/plain');
        echo "not found\n";
    }

    /**
     * The page's Content Security Policy. A run's frame (phpn-run.js: <iframe srcdoc sandbox>) inherits it, so it
     * has to allow what the frame does: its one inline script (allowed by its hash, not 'unsafe-inline'), the
     * program as a blob: script or worker, and compiling WebAssembly.
     */
    public function pageCsp(): string
    {
        $js = (string)@file_get_contents($this->root . '/docs/assets/playground/phpn-run.js');
        $inline = "'unsafe-inline'";
        if (preg_match('/\n  var FRAME = (function \(\) \{.*?\n  \});\n/s', $js, $m)) {
            // the frame runs '(' + String(FRAME) + ')();' — Function.prototype.toString is the exact source text
            $inline = "'sha256-" . base64_encode(hash('sha256', '(' . $m[1] . ')();', true)) . "'";
        }
        return "default-src 'self'; script-src 'self' $inline blob: 'wasm-unsafe-eval'; worker-src blob:; "
            . "style-src 'self' 'unsafe-inline'; img-src 'self' data: blob:; font-src 'self' data: blob:; "
            . "frame-src 'self' about: blob: data:; connect-src 'self'; base-uri 'none'; form-action 'none'";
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
<link rel="icon" href="data:,">
<link rel="stylesheet" href="assets/playground/playground.css">
<style>
  body { margin: 0; font: 15px/1.5 system-ui, sans-serif; background: var(--phpn-bg, #fff); color: var(--phpn-fg, #1f2328); }
  header { display: flex; align-items: baseline; gap: 12px; padding: 14px 20px; border-bottom: 1px solid #8884; flex-wrap: wrap; }
  header h1 { margin: 0; font-size: 18px; }
  header span { opacity: .7; font-size: 13px; }
  main { padding: 16px 20px; }
  @media (prefers-color-scheme: dark) { body { --phpn-bg: #1e2129; --phpn-fg: #e3e6ed; } }
</style>
</head>
<body>
<header><h1>phpn playground</h1><span>PHP compiled ahead of time to WebAssembly by this server, run in your browser</span></header>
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
     * @return array{ok: bool, ui: bool, js: string, wasm: string, error: string, warnings: string, ms: int, cacheable: bool}
     */
    public function compile(string $source): array
    {
        $t0 = microtime(true);
        $res = ['ok' => false, 'ui' => false, 'js' => '', 'wasm' => '', 'error' => '', 'warnings' => '', 'ms' => 0, 'cacheable' => false];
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
                $limited = in_array($code, [9, 24, 137, 152], true);
                $res['error'] = match (true) {
                    $timedOut => 'compile time limit exceeded (' . $this->cfg['timeout'] . ' s)',
                    $limited => 'the compiler was stopped by a resource limit (CPU time or memory)',
                    trim($output) !== '' => trim($output),
                    default => "the compiler failed (exit code $code)",
                };
                // an error in main.php is a property of the source; a limit, a crash or a broken runtime build is not
                $res['cacheable'] = !$timedOut && !$limited && $code === 1 && str_contains($output, 'main.php');
                return $res;
            }
            if (filesize($js) + filesize($wasm) > (int)$this->cfg['max_output']) {
                $res['error'] = 'the compiled program is too large';
                $res['cacheable'] = true;
                return $res;
            }
            $res['js'] = (string)file_get_contents($js);
            $res['wasm'] = (string)file_get_contents($wasm);
            $res['ui'] = str_contains($res['js'], 'phpn-canvas');
            $res['warnings'] = trim($output);
            $res['ok'] = true;
            $res['cacheable'] = true;
            return $res;
        } finally {
            self::rmrf($job);
        }
    }

    /** the cache key of a source: the source, the build options and the compiler's own fingerprint */
    public function cacheKey(string $source): string
    {
        return hash('sha256', $this->cfg['opt'] . "\0" . ((string)$this->cfg['build_id'] ?: $this->buildId()) . "\0" . $source);
    }

    /**
     * A fingerprint of the compiler (phpn's sources, runtime and library: sizes and modification times), so
     * cached programs are rebuilt after an update. `phpn playground` computes it once at start.
     */
    public function buildId(): string
    {
        $h = hash_init('sha256');
        foreach (['bin', 'src', 'runtime', 'lib'] as $d) {
            if (!is_dir("$this->root/$d")) {
                continue;
            }
            $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator("$this->root/$d", \FilesystemIterator::SKIP_DOTS));
            $files = [];
            foreach ($it as $f) {
                $files[(string)$f] = $f->getSize() . ':' . $f->getMTime();
            }
            ksort($files);
            foreach ($files as $name => $stat) {
                hash_update($h, substr($name, strlen($this->root)) . "=$stat\n");
            }
        }
        return hash_final($h);
    }

    /**
     * The cached result of a source, or null. @return array{ok: bool, ui: bool, js: string, wasm: string, error: string,
     * warnings: string, ms: int, cacheable: bool, cached: bool}|null
     */
    public function cached(string $source): ?array
    {
        if ((int)$this->cfg['compiled_mb'] <= 0) {
            return null;
        }
        $base = $this->cfg['compiled'] . '/' . $this->cacheKey($source);
        $meta = @file_get_contents("$base.json");
        $m = $meta === false ? null : json_decode($meta, true);
        if (!is_array($m)) {
            return null;
        }
        $r = ['ok' => (bool)$m['ok'], 'ui' => (bool)$m['ui'], 'js' => '', 'wasm' => '', 'error' => (string)$m['error'],
            'warnings' => (string)$m['warnings'], 'ms' => (int)$m['ms'], 'cacheable' => true, 'cached' => true];
        if ($r['ok']) {
            $js = @file_get_contents("$base.js");
            $wasm = @file_get_contents("$base.wasm");
            if ($js === false || $wasm === false) {
                return null;
            }
            [$r['js'], $r['wasm']] = [$js, $wasm];
        }
        @touch("$base.json");   // least recently used goes first
        return $r;
    }

    /** compile() through the cache @return array{ok: bool, ui: bool, js: string, wasm: string, error: string, warnings: string, ms: int, cacheable: bool, cached: bool} */
    public function compileCached(string $source): array
    {
        $hit = $this->cached($source);
        if ($hit !== null) {
            return $hit;
        }
        $r = $this->compile($source) + ['cached' => false];
        if ($r['cacheable'] && (int)$this->cfg['compiled_mb'] > 0) {
            $dir = (string)$this->cfg['compiled'];
            is_dir($dir) || @mkdir($dir, 0700, true);
            $base = $dir . '/' . $this->cacheKey($source);
            $tmp = '.' . bin2hex(random_bytes(6));
            if ($r['ok']) {
                @file_put_contents("$base.js$tmp", $r['js']) && @rename("$base.js$tmp", "$base.js");
                @file_put_contents("$base.wasm$tmp", $r['wasm']) && @rename("$base.wasm$tmp", "$base.wasm");
            }
            // the .json last: it is what makes an entry visible
            $meta = json_encode(['ok' => $r['ok'], 'ui' => $r['ui'], 'error' => $r['error'], 'warnings' => $r['warnings'], 'ms' => $r['ms']]);
            @file_put_contents("$base.json$tmp", $meta) && @rename("$base.json$tmp", "$base.json");
            $this->trimCache();
        }
        return $r;
    }

    /** keeps the compiled programs under compiled_mb: the least recently used go first */
    private function trimCache(): void
    {
        $max = (int)$this->cfg['compiled_mb'] << 20;
        $entries = [];
        $total = 0;
        foreach (glob($this->cfg['compiled'] . '/*.json') ?: [] as $meta) {
            $base = substr($meta, 0, -5);
            $size = (int)@filesize($meta) + (int)@filesize("$base.js") + (int)@filesize("$base.wasm");
            $entries[$base] = [(int)@filemtime($meta), $size];
            $total += $size;
        }
        if ($total <= $max) {
            return;
        }
        uasort($entries, fn ($a, $b) => $a[0] <=> $b[0]);
        foreach ($entries as $base => [, $size]) {
            if ($total <= $max * 0.8) {
                break;
            }
            @unlink("$base.json");
            @unlink("$base.js");
            @unlink("$base.wasm");
            $total -= $size;
        }
    }

    /** the PHP command-line binary for the compiler (under php-fpm, PHP_BINARY is php-fpm itself) */
    public static function phpCli(): string
    {
        if (PHP_SAPI === 'cli') {
            return PHP_BINARY;
        }
        foreach ([PHP_BINDIR . '/php', PHP_BINDIR . '/php' . PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION, '/usr/bin/php', '/usr/local/bin/php'] as $c) {
            if (is_executable($c)) {
                return $c;
            }
        }
        return 'php';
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
        $cmd = array_merge($cmd, $this->namespacePrefix((int)$this->cfg['procs']));
        $cmd = array_merge($cmd, ['timeout', '-s', 'KILL', (string)(int)$this->cfg['timeout']]);
        return array_merge($cmd, [
            self::phpCli(),
            '-d', 'open_basedir=' . implode(PATH_SEPARATOR, $this->readablePaths($job)),
            '-d', 'memory_limit=1G',
            '-d', 'display_errors=stderr',
            '-d', 'error_reporting=' . (E_ALL & ~E_WARNING & ~E_NOTICE & ~E_DEPRECATED),
            '-d', 'allow_url_fopen=0',
            '-d', 'allow_url_include=0',
            $this->root . '/bin/phpn', 'build', 'main.php', '--target', 'web', (string)$this->cfg['opt'], '-o', 'out/main.js',
        ]);
    }

    // ---------------------------------------------------------------- running on the server (--run)

    /** node for --run: PHPN_NODE, EMSDK_NODE or node on the PATH */
    public function node(): ?string
    {
        foreach ([getenv('PHPN_NODE') ?: '', getenv('EMSDK_NODE') ?: ''] as $n) {
            if ($n !== '' && is_executable($n)) {
                return $n;
            }
        }
        $n = trim((string)shell_exec('command -v node 2>/dev/null'));
        return $n !== '' ? $n : null;
    }

    /** --permission (node 22.13+, 23.5+) or --experimental-permission (node 20+), or '' when node has neither */
    public function nodePermissionFlag(): string
    {
        if ($this->nodePerm === null) {
            $this->nodePerm = '';
            $node = $this->node();
            foreach (['--permission', '--experimental-permission'] as $flag) {
                if ($node === null) {
                    break;
                }
                $out = [];
                $code = 1;
                @exec(escapeshellarg($node) . " $flag -e \"try { require('fs').readFileSync('/etc/hostname'); process.exit(3) } catch (e) { process.exit(e.code === 'ERR_ACCESS_DENIED' ? 0 : 4) }\" 2>/dev/null", $out, $code);
                if ($code === 0) {
                    $this->nodePerm = $flag;
                    break;
                }
            }
        }
        return $this->nodePerm;
    }

    /**
     * The part of a job's command line that cuts it off: a new user + network namespace (no interface at all) and,
     * inside it, a limit on processes and threads. RLIMIT_NPROC is counted per user namespace (Linux 5.14+), so
     * the limit covers only this job, not the service's other processes running as the same user; outside a
     * namespace it would count all of them, so it is only set together with one (a container relies on its pids
     * limit instead: docker-compose.yml). Empty without user namespaces.
     * @return list<string>
     */
    public function namespacePrefix(int $procs): array
    {
        if (!$this->isolatedNetwork()) {
            return [];
        }
        $cmd = ['unshare', '--user', '--map-root-user', '--net', '--'];
        if ($procs > 0 && $this->hasCommand('prlimit')) {
            $cmd = array_merge($cmd, ['prlimit', '--nproc=' . $procs, '--']);
        }
        return $cmd;
    }

    /** @return list<string> the sandboxed command that runs a compiled program in $job */
    public function runCommand(string $job): array
    {
        $runner = $this->root . '/tools/playground/runner.cjs';
        $cmd = [];
        if ($this->hasCommand('prlimit')) {
            // no address-space limit: V8 reserves large virtual ranges for WebAssembly memories (the runner caps
            // the memory a program can actually grow instead). CPU: SIGXCPU at the soft limit (reported as
            // "reason": "cpu"), SIGKILL one second later at the hard limit
            $cpu = max(1, (int)$this->cfg['run_cpu']);
            $cmd = ['prlimit', "--cpu=$cpu:" . ($cpu + 1), '--fsize=' . (1 << 20), '--nofile=64', '--core=0', '--'];
        }
        $cmd = array_merge($cmd, $this->namespacePrefix((int)$this->cfg['run_procs']));
        $cmd = array_merge($cmd, ['timeout', '-s', 'KILL', (string)((int)$this->cfg['run_timeout'] + 1), (string)$this->node()]);
        $perm = $this->nodePermissionFlag();
        if ($perm !== '') {
            // read: only the job and the runner; no writes, child processes, workers or native addons
            $cmd = array_merge($cmd, [$perm, '--allow-fs-read=' . $job . '/', '--allow-fs-read=' . $runner]);
        }
        return array_merge($cmd, ['--max-old-space-size=128', '--disallow-code-generation-from-strings', $runner, $job,
            (string)(int)$this->cfg['run_memory']]);
    }

    /**
     * Runs a compiled console program (compile()'s result) on the server with the run limits.
     * @return array{output: string, exit_code: int, reason: string, truncated: bool, ms: int}
     *   reason: exit (it ended by itself), timeout, output (stopped at run_output bytes), memory, cpu (run_cpu
     *   seconds of CPU time used up), signal
     */
    public function run(array $compiled, string $stdin = ''): array
    {
        $job = $this->jobDir();
        $t0 = microtime(true);
        $res = ['output' => '', 'exit_code' => -1, 'reason' => 'exit', 'truncated' => false, 'ms' => 0];
        try {
            file_put_contents("$job/main.js", $compiled['js']);
            file_put_contents("$job/main.wasm", $compiled['wasm']);
            file_put_contents("$job/stdin.txt", $stdin);
            mkdir("$job/tmp", 0700);
            $env = ['PATH' => getenv('PATH') ?: '/usr/local/bin:/usr/bin:/bin', 'HOME' => "$job/tmp", 'TMPDIR' => "$job/tmp", 'LANG' => 'C.UTF-8'];
            $proc = proc_open($this->runCommand($job), [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['redirect', 1]],
                $pipes, $job, $env);
            if (!is_resource($proc)) {
                $res['output'] = 'internal error: could not start the program';
                return $res;
            }
            $pid = proc_get_status($proc)['pid'];
            $limit = (int)$this->cfg['run_output'];
            $deadline = $t0 + (int)$this->cfg['run_timeout'];
            $out = '';
            $killed = null;
            $exit = null;
            stream_set_blocking($pipes[1], false);
            while (true) {
                $r = [$pipes[1]];
                $w = $e = null;
                if (@stream_select($r, $w, $e, 0, 100000)) {
                    $chunk = fread($pipes[1], 65536);
                    if ($chunk !== false && $chunk !== '') {
                        $out .= $chunk;
                        if (strlen($out) > $limit) {
                            $killed = 'output';
                        }
                    } elseif (feof($pipes[1])) {
                        break;   // the program (and everything it started) closed the pipe
                    }
                }
                if ($killed === null && microtime(true) > $deadline) {
                    $killed = 'timeout';
                }
                if ($killed !== null) {
                    self::killGroup($proc, $pid);
                    break;
                }
            }
            fclose($pipes[1]);
            // the pipe closes a moment before the process is reaped: wait for it (up to 2 s), so a death by signal
            // (SIGXCPU: the CPU limit) is told apart from an exit code
            $st = proc_get_status($proc);
            for ($i = 0; $i < 200 && $st['running']; $i++) {
                usleep(10000);
                $st = proc_get_status($proc);
            }
            $code = proc_close($proc);
            $exit = $st['running'] ? $code : ($st['signaled'] ? 128 + $st['termsig'] : $st['exitcode']);
            if ($exit === -1) {
                $exit = $code;
            }
            $res['ms'] = (int)round((microtime(true) - $t0) * 1000);
            if (strlen($out) > $limit) {
                $out = substr($out, 0, $limit);
                $res['truncated'] = true;
            }
            $res['output'] = mb_scrub($out, 'UTF-8');
            $res['exit_code'] = $killed !== null ? 137 : (int)$exit;
            $res['reason'] = $killed ?? match (true) {
                str_contains($out, '[playground] memory limit reached') => 'memory',
                // the CPU-time rlimit (prlimit --cpu: SIGXCPU = 128 + 24)
                $exit === 152 => 'cpu',
                // timeout -s KILL (the backstop) or a SIGKILL
                in_array($exit, [124, 137], true) => $res['ms'] >= (int)$this->cfg['run_timeout'] * 1000 ? 'timeout' : 'signal',
                $exit > 128 => 'signal',
                default => 'exit',
            };
            return $res;
        } finally {
            self::rmrf($job);
        }
    }

    /** stops a sandboxed job: timeout made itself the leader of a process group, which is killed as a whole */
    private static function killGroup($proc, int $pid): void
    {
        if (function_exists('posix_kill')) {
            @posix_kill(-$pid, 9);
            @posix_kill($pid, 9);
        } else {
            proc_terminate($proc, 9);
        }
    }

    /** whether compiles and runs have no network access (a new network namespace) */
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
            throw new \RuntimeException('phpn playground: user namespaces are not available (unshare -rn failed), so jobs '
                . 'cannot be cut off from the network; run with --network off to accept that');
        }
        return $this->userns;
    }

    /** @return array<string, mixed> what isolation this host offers (`phpn playground --check`) */
    public function sandboxInfo(): array
    {
        $node = $this->node();
        return [
            'network_namespace' => $this->isolatedNetwork(),
            'prlimit' => $this->hasCommand('prlimit'),
            'timeout' => $this->hasCommand('timeout'),
            'node' => $node,
            'node_permission' => $node !== null ? ($this->nodePermissionFlag() ?: false) : false,
            'emcc' => (getenv('EMCC') ?: trim((string)shell_exec('command -v emcc 2>/dev/null'))) ?: null,
            'emscripten_cache' => $this->emCache(),
            'user' => function_exists('posix_geteuid') ? posix_geteuid() : null,
        ];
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
            // one build (out/main.js, which phpn-run.js loads), no JSPI one beside it: half the link time
            'PHPN_WEB_JSPI' => '0',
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

    /**
     * Removes job directories older than $age seconds (left by a worker that was killed mid-request; 0: all, at
     * start) and rate-limit files nobody used for two minutes.
     */
    public function sweep(int $age): void
    {
        $now = time();
        foreach (glob($this->cfg['state'] . '/jobs/*', GLOB_ONLYDIR) ?: [] as $d) {
            if ($age === 0 || (int)@filemtime($d) < $now - $age) {
                self::rmrf($d);
            }
        }
        foreach (glob($this->cfg['state'] . '/rate/*.json') ?: [] as $f) {
            if ((int)@filemtime($f) < $now - 120) {
                @unlink($f);
            }
        }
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

    // ---------------------------------------------------------------- shared snippets

    /**
     * Stores a source and returns its id: the first 10 characters of its SHA-256 in base64url (content-addressed:
     * the same source always gets the same id; longer on the rare collision). null when the storage is full.
     */
    public function share(string $source): ?string
    {
        $hash = rtrim(strtr(base64_encode(hash('sha256', $source, true)), '+/', '-_'), '=');
        foreach ([10, 16, 43] as $len) {
            $id = substr($hash, 0, $len);
            $file = $this->snippetFile($id);
            $have = @file_get_contents($file);
            if ($have === $source) {
                @touch($file);
                return $id;
            }
            if ($have !== false) {
                continue;   // another source with the same prefix
            }
            if ($this->snippetBytes() + strlen($source) > (int)$this->cfg['share_mb'] << 20) {
                return null;
            }
            is_dir(dirname($file)) || @mkdir(dirname($file), 0700, true);
            $tmp = $file . '.' . bin2hex(random_bytes(6));
            file_put_contents($tmp, $source);
            rename($tmp, $file);
            $this->snippetBytes(strlen($source));
            return $id;
        }
        return null;
    }

    /** the source of a shared snippet, or null */
    public function snippet(string $id): ?string
    {
        if (!preg_match('/^[A-Za-z0-9_-]{8,43}$/', $id)) {
            return null;
        }
        $s = @file_get_contents($this->snippetFile($id));
        return $s === false ? null : $s;
    }

    private function snippetFile(string $id): string
    {
        return $this->cfg['snippets'] . '/' . substr($id, 0, 2) . "/$id.php";
    }

    /** the bytes stored in snippets (a counter file, recounted when missing); $add adds to it */
    private function snippetBytes(int $add = 0): int
    {
        $dir = (string)$this->cfg['snippets'];
        is_dir($dir) || @mkdir($dir, 0700, true);
        $f = @fopen("$dir/.bytes", 'c+');
        if ($f === false) {
            return 0;
        }
        flock($f, LOCK_EX);
        $raw = stream_get_contents($f);
        if ($raw === '' || $raw === false) {
            $n = 0;
            foreach (glob("$dir/*/*.php") ?: [] as $s) {
                $n += (int)@filesize($s);
            }
        } else {
            $n = (int)$raw;
        }
        $n += $add;
        ftruncate($f, 0);
        rewind($f);
        fwrite($f, (string)$n);
        flock($f, LOCK_UN);
        fclose($f);
        return $n;
    }

    // ---------------------------------------------------------------- limits

    /**
     * The client's address. With trust_proxy, X-Forwarded-For is read from the right: each proxy appends the
     * address it saw, so the entries on the right are the service's own proxies (Caddy, Fly's edge, the Docker
     * network: private or loopback addresses), and the first other address from the right is the client.
     * Entries further left are whatever the client sent and are not used. When every hop is private (a client on
     * a private network), the leftmost one. Without trust_proxy, or when the peer itself is a public address (no
     * proxy in front after all), the peer.
     */
    public function clientIp(): string
    {
        $ip = (string)($_SERVER['REMOTE_ADDR'] ?? '?');
        if ($this->cfg['trust_proxy'] && !empty($_SERVER['HTTP_X_FORWARDED_FOR']) && self::isProxyHop($ip)) {
            $parts = array_values(array_filter(array_map('trim', explode(',', (string)$_SERVER['HTTP_X_FORWARDED_FOR'])),
                fn ($p) => filter_var($p, FILTER_VALIDATE_IP) !== false));
            for ($i = count($parts) - 1; $i >= 0; $i--) {
                if (!self::isProxyHop($parts[$i])) {
                    return $parts[$i];
                }
            }
            if ($parts) {
                $ip = $parts[0];
            }
        }
        return $ip;
    }

    /** a private or loopback address: one of the service's own proxies (or a client on a private network) */
    private static function isProxyHop(string $ip): bool
    {
        return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE) === false
            || str_starts_with($ip, '127.') || $ip === '::1' || str_starts_with(strtolower($ip), '::ffff:127.');
    }

    /**
     * The rate-limit key of an address: IPv4 as is, IPv6 by its /64 network (one subscriber usually gets a whole
     * /64, so counting single IPv6 addresses would let one client pick a fresh address for every request).
     */
    public static function rateKey(string $ip): string
    {
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false && ($bin = @inet_pton($ip)) !== false) {
            if (str_starts_with($bin, str_repeat("\0", 10) . "\xff\xff")) {
                return (string)inet_ntop(substr($bin, 12));   // ::ffff:a.b.c.d is an IPv4 client
            }
            return (string)inet_ntop(substr($bin, 0, 8) . str_repeat("\0", 8)) . '/64';
        }
        return $ip;
    }

    /** the client in logs: a short hash, not the address */
    private function clientHash(): string
    {
        return substr(hash('sha256', 'phpn-playground:' . $this->clientIp()), 0, 10);
    }

    /** sliding window of requests per client per minute; returns the seconds to wait (0: allowed, and counted) */
    public function rateLimit(string $ip, string $bucket = 'compile', ?int $rate = null): int
    {
        $rate ??= (int)$this->cfg['rate'];
        if ($rate <= 0) {
            return 0;
        }
        $dir = $this->cfg['state'] . '/rate';
        is_dir($dir) || @mkdir($dir, 0700, true);
        $f = fopen("$dir/" . sha1($bucket . ':' . self::rateKey($ip)) . '.json', 'c+');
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
            usleep(100000 + random_int(0, 100000));
        } while (microtime(true) < $deadline);
        return null;
    }

    public static function releaseSlot($slot): void
    {
        flock($slot, LOCK_UN);
        fclose($slot);
    }

    /** how many slots are taken right now */
    public function busySlots(): int
    {
        $busy = 0;
        for ($i = 0; $i < max(1, (int)$this->cfg['concurrency']); $i++) {
            $f = @fopen($this->cfg['state'] . "/slots/slot-$i.lock", 'c');
            if ($f === false) {
                continue;
            }
            if (flock($f, LOCK_EX | LOCK_NB)) {
                flock($f, LOCK_UN);
            } else {
                $busy++;
            }
            fclose($f);
        }
        return $busy;
    }

    private function json(int $status, array $data): void
    {
        http_response_code($status);
        header('Content-Type: application/json');
        header('Cache-Control: no-store');
        echo json_encode($data, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    }

    /** one JSON line on stderr: {"time", "level", "event", "request", ...fields} */
    public function log(string $level, string $event, array $fields = []): void
    {
        $line = ['time' => gmdate('Y-m-d\TH:i:s\Z'), 'level' => $level, 'event' => $event] + ($this->requestId !== '' ? ['request' => $this->requestId] : []) + $fields;
        file_put_contents('php://stderr', json_encode($line, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE) . "\n");
    }
}
