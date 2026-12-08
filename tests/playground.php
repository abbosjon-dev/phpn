<?php

declare(strict_types=1);

/**
 * phpn playground (src/Tools/Playground.php): compiles real and hostile programs through the sandbox and the HTTP
 * API, runs the results with node (and through POST /api/run), and checks the limits (time, output, memory, source
 * size, rate, queue, concurrency), the compile cache, shared snippets and the structured logs.
 * Needs emscripten (skipped without it) and node.
 *
 *   php tests/playground.php                       # everything, against services this test starts
 *   php tests/playground.php --ui                  # + the browser checks (Playwright: tools/playground/screens.js)
 *   php tests/playground.php --url http://127.0.0.1:8090   # the HTTP checks against a running service (Docker:
 *                                                  #   started with --run; its rate limit should allow ~10/min)
 */

require __DIR__ . '/../src/Tools/Playground.php';

use Phpn\Tools\Playground;

$root = dirname(__DIR__);
$tmp = sys_get_temp_dir() . '/phpn-playground-test-' . getmypid() . '-' . bin2hex(random_bytes(3));
$failures = 0;
$passed = 0;
$args = array_slice($argv, 1);
$ui = in_array('--ui', $args, true);
$external = null;
if (($i = array_search('--url', $args, true)) !== false) {
    $external = rtrim((string)($args[$i + 1] ?? ''), '/');
}

function check(string $what, bool $ok, string $detail = ''): void
{
    global $failures, $passed;
    echo ($ok ? 'ok   ' : 'FAIL ') . $what . ($ok || $detail === '' ? '' : "\n  " . str_replace("\n", "\n  ", $detail)) . "\n";
    $ok ? $passed++ : $failures++;
}

/** one request: [status, body, headers] */
function http(string $method, string $url, ?string $body = null, array $extra = []): array
{
    $ctx = stream_context_create(['http' => ['method' => $method, 'ignore_errors' => true, 'timeout' => 180,
        'header' => "Content-Type: application/json\r\nOrigin: https://example.github.io\r\n" . implode('', array_map(fn ($h) => "$h\r\n", $extra)),
        'content' => $body ?? '']]);
    $res = @file_get_contents($url, false, $ctx);
    $status = 0;
    $headers = $http_response_header ?? [];
    if ($headers && preg_match('#HTTP/\S+ (\d+)#', $headers[0], $m)) {
        $status = (int)$m[1];
    }
    return [$status, (string)$res, implode("\n", $headers)];
}

/**
 * POST many JSON bodies concurrently (curl_multi), each $stagger ms after the previous one (php -S: two
 * connections arriving in the same instant can land on one worker); list of [status, decoded body, ms] in order
 */
function parallel(string $url, array $bodies, int $stagger = 250): array
{
    $mh = curl_multi_init();
    $hs = [];
    $t0 = microtime(true);
    foreach ($bodies as $i => $b) {
        $h = curl_init($url);
        curl_setopt_array($h, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => json_encode($b), CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => ['Content-Type: application/json'], CURLOPT_TIMEOUT => 240, CURLOPT_PROXY => '',
            CURLOPT_FORBID_REUSE => true, CURLOPT_FRESH_CONNECT => true]);
        $hs[$i] = $h;
    }
    $next = 0;
    do {
        if ($next < count($hs) && microtime(true) >= $t0 + $next * $stagger / 1000) {
            curl_multi_add_handle($mh, $hs[$next++]);
        }
        $st = curl_multi_exec($mh, $running);
        curl_multi_select($mh, 0.05);
    } while (($running || $next < count($hs)) && $st === CURLM_OK);
    $out = [];
    foreach ($hs as $i => $h) {
        $out[$i] = [(int)curl_getinfo($h, CURLINFO_RESPONSE_CODE), json_decode((string)curl_multi_getcontent($h), true),
            (int)(curl_getinfo($h, CURLINFO_TOTAL_TIME) * 1000)];
        curl_multi_remove_handle($mh, $h);
    }
    curl_multi_close($mh);
    return $out;
}

/** php -S with the router and this configuration; returns [process, base URL] once /api/health answers */
function startService(Playground $p, string $log, array $env = []): array
{
    global $root;
    static $n = 0;
    $port = 18000 + (getmypid() * 7 + $n++ * 131) % 2000;
    $p->prepareCache();
    $env = array_merge(getenv(), $p->env(), ['PHP_CLI_SERVER_WORKERS' => '8'], $env);
    $server = proc_open([PHP_BINARY, '-q', '-S', "127.0.0.1:$port", "$root/tools/playground/router.php"], [['file', '/dev/null', 'r'],
        ['file', '/dev/null', 'w'], ['file', $log, 'w']], $pipes, null, $env);
    $base = "http://127.0.0.1:$port";
    for ($i = 0; $i < 50 && @file_get_contents("$base/api/health") === false; $i++) {
        usleep(100000);
    }
    return [$server, $base];
}

function stopService($server): void
{
    $st = proc_get_status($server);
    if ($st['running']) {
        posix_kill($st['pid'], SIGTERM);
    }
    proc_close($server);
}

/** the HTTP API checks that also work against a service started elsewhere (--url: Docker) */
function apiChecks(string $base, bool $ownService): void
{
    [$s, $b, $h] = http('GET', "$base/api/health");
    $health = json_decode($b, true) ?: [];
    check('http: GET /api/health (limits, features, busy, request id)', $s === 200 && ($health['ok'] ?? false)
        && isset($health['limits']['max_source'], $health['features']['share'], $health['busy']) && stripos($h, 'X-Request-Id:') !== false, $b);
    $max = (int)($health['limits']['max_source'] ?? 65536);

    $src = "<?php\n// " . bin2hex(random_bytes(6)) . "\necho 6 * 7, \"\\n\";\n";
    [$s, $b] = http('POST', "$base/api/compile", json_encode(['source' => $src]));
    $j = json_decode($b, true);
    check('http: POST /api/compile', $s === 200 && ($j['ok'] ?? false) && ($j['cached'] ?? null) === false
        && base64_decode($j['wasm'] ?? '', true) !== false, substr($b, 0, 300));
    if ($j['ok'] ?? false) {
        [$out] = runNode(['js' => $j['js'], 'wasm' => base64_decode($j['wasm'])], sys_get_temp_dir() . '/phpn-playground-run-' . getmypid());
        check('http: the returned program prints 42', trim($out) === '42', $out);
    }
    $t = microtime(true);
    [$s, $b] = http('POST', "$base/api/compile", json_encode(['source' => $src]));
    $j = json_decode($b, true);
    check('http: the same source again comes from the compile cache (' . round((microtime(true) - $t) * 1000) . ' ms)',
        $s === 200 && ($j['ok'] ?? false) && ($j['cached'] ?? false) === true, substr($b, 0, 200));

    [$s, $b] = http('POST', "$base/api/compile", json_encode(['source' => "<?php\nrequire '/etc/shadow';\n"]));
    check('http: hostile source gives a compile error, no server paths', $s === 200 && !(json_decode($b, true)['ok'] ?? true)
        && !str_contains($b, '/tmp/') && !str_contains($b, '/opt/phpn'), $b);
    [$s, $b] = http('POST', "$base/api/compile", json_encode(['source' => "<?php\n" . str_repeat('// padding', (int)($max / 10) + 10)]));
    check('http: a source over max_source is refused (413)', $s === 413 && str_contains($b, 'too large'), "$s $b");
    [$s] = http('POST', "$base/api/compile", str_repeat('x', $max * 2 + 4096));
    check('http: an oversized body is refused (413)', $s === 413, (string)$s);
    [$s] = http('POST', "$base/api/compile", '{"code": 1}');
    check('http: malformed request (400)', $s === 400, (string)$s);
    [$s] = http('GET', "$base/api/compile");
    check('http: GET /api/compile (405)', $s === 405, (string)$s);
    [$s, $b, $h] = http('OPTIONS', "$base/api/compile");
    check('http: CORS preflight (204)', $s === 204 && str_contains($h, 'Access-Control-Allow-Methods'), $h);
    [$s, $b] = http('GET', "$base/api/nothing");
    check('http: unknown API path: JSON 404', $s === 404 && (json_decode($b, true)['ok'] ?? null) === false, "$s $b");

    // shared snippets
    if ($health['features']['share'] ?? false) {
        $snip = "<?php\necho 'shared " . bin2hex(random_bytes(4)) . " ✓';\n";
        [$s, $b] = http('POST', "$base/api/share", json_encode(['source' => $snip]));
        $id = json_decode($b, true)['id'] ?? '';
        check('share: POST /api/share gives a 10-character id', $s === 200 && preg_match('/^[A-Za-z0-9_-]{10}$/', $id) === 1, $b);
        [$s2, $b2] = http('POST', "$base/api/share", json_encode(['source' => $snip]));
        check('share: the same source gets the same id', (json_decode($b2, true)['id'] ?? '') === $id, $b2);
        [$s, $b, $h] = http('GET', "$base/api/share/$id");
        check('share: GET /api/share/ID returns the source (immutable cache)', $s === 200 && (json_decode($b, true)['source'] ?? '') === $snip
            && str_contains($h, 'immutable'), $b);
        [$s] = http('GET', "$base/api/share/AAAAAAAAAA");
        check('share: unknown id (404)', $s === 404, (string)$s);
        [$s] = http('GET', "$base/api/share/..%2F..%2Fetc%2Fpasswd");
        check('share: no path traversal in ids', $s === 404, (string)$s);
        [$s] = http('POST', "$base/api/share", json_encode(['source' => str_repeat('a', $max + 1)]));
        check('share: a source over max_source is refused (413)', $s === 413, (string)$s);
    }

    // running on the server
    if ($health['features']['run'] ?? false) {
        [$s, $b] = http('POST', "$base/api/run", json_encode(['source' => "<?php\n\$n = trim((string)fgets(STDIN));\necho \"hello \$n\\n\";\nexit(3);\n", 'stdin' => "docker\n"]));
        $j = json_decode($b, true);
        check('run: output, STDIN and the exit code', ($j['ok'] ?? false) && $j['output'] === "hello docker\n" && $j['exit_code'] === 3 && $j['reason'] === 'exit', $b);
        $t = microtime(true);
        [$s, $b] = http('POST', "$base/api/run", json_encode(['source' => "<?php\n\$i = 0;\nwhile (true) { \$i++; }\n"]));
        $j = json_decode($b, true);
        $lim = (int)($health['limits']['run_timeout'] ?? 10);
        check('run: an endless loop is killed at the time limit (' . round(microtime(true) - $t, 1) . ' s)', ($j['reason'] ?? '') === 'timeout'
            && microtime(true) - $t < $lim + 30, $b);
        [$s, $b] = http('POST', "$base/api/run", json_encode(['source' => "<?php\nwhile (true) { echo str_repeat('x', 1000), \"\\n\"; }\n"]));
        $j = json_decode($b, true);
        check('run: endless output is truncated at the output limit', ($j['reason'] ?? '') === 'output' && ($j['truncated'] ?? false)
            && strlen($j['output']) === (int)$health['limits']['run_output'], substr($b, 0, 200) . ' ' . strlen($j['output'] ?? ''));
        [$s, $b] = http('POST', "$base/api/run", json_encode(['source' => "<?php\n\$a = [];\nwhile (true) { \$a[] = str_repeat('y', 1 << 20); }\n"]));
        $j = json_decode($b, true);
        check('run: memory is capped', ($j['reason'] ?? '') === 'memory' && $j['exit_code'] !== 0, substr($b, 0, 300));
        [$s, $b] = http('POST', "$base/api/run", json_encode(['source' => "<?php\nvar_dump(@file_get_contents('/etc/passwd'));\n"
            . "var_dump(@fsockopen('1.1.1.1', 80, \$e, \$m, 2));\nvar_dump(@file_get_contents('http://example.com/'));\n"]));
        $j = json_decode($b, true);
        check('run: no host files, no network', ($j['ok'] ?? false) && substr_count($j['output'], 'bool(false)') === 3
            && !str_contains($j['output'], 'root:'), $b);
        [$s, $b] = http('POST', "$base/api/run", json_encode(['source' => "<?php\necho 1;\n",
            'stdin' => str_repeat('i', (int)($health['limits']['max_stdin'] ?? 65536) + 1)]));
        check('run: STDIN over max_stdin is refused (413)', $s === 413 && str_contains($b, 'too large'), "$s $b");
        [$s, $b] = http('POST', "$base/api/run", json_encode(['source' => "<?php\nuse Phpn\\Ui\\{App, Label};\n(new App('x', 100, 100))->run(new Label('x'));\n"]));
        check('run: UI programs are sent to the browser', !(json_decode($b, true)['ok'] ?? true) && str_contains($b, 'browser'), $b);
    } elseif (!$ownService) {
        echo "note: this service runs without --run: the /api/run checks were skipped\n";
    }

    [$s, $b] = http('GET', "$base/");
    check('http: the playground page (CSP allows the run frame by hash)', $s === 200 && str_contains($b, 'phpn-playground'), substr($b, 0, 200));
    [$s] = http('GET', "$base/assets/playground/../../../../../etc/passwd");
    check('http: no path traversal in static files', $s === 404, (string)$s);
    [$s] = http('GET', "$base/assets/playground/phpn-run.js");
    check('http: static playground files', $s === 200, (string)$s);
}

/** runs a compiled console program with node (MEMFS, as in the browser); returns [stdout+stderr, exit code] */
function runNode(array $r, string $dir, int $timeout = 10): array
{
    @mkdir($dir, 0777, true);
    file_put_contents("$dir/main.js", $r['js']);
    file_put_contents("$dir/main.wasm", $r['wasm']);
    exec('cd ' . escapeshellarg($dir) . " && timeout $timeout node main.js 2>&1", $out, $code);
    Playground::rmrf($dir);
    return [implode("\n", $out), $code];
}

if ($external !== null) {
    echo "against $external\n";
    apiChecks($external, false);
    echo $failures ? "$failures FAILED ($passed passed)\n" : "all $passed passed\n";
    exit($failures ? 1 : 0);
}

$emcc = getenv('EMCC') ?: trim((string)shell_exec('command -v emcc 2>/dev/null'));
foreach ([getenv('EMSDK') ?: '', '/opt/emsdk', (getenv('HOME') ?: '') . '/emsdk'] as $sdk) {
    if ($emcc === '' && $sdk !== '' && is_file("$sdk/upstream/emscripten/emcc")) {
        $emcc = "$sdk/upstream/emscripten/emcc";
    }
}
if ($emcc === '') {
    echo "skipped: emscripten (emcc) not found\n";
    exit(0);
}
register_shutdown_function(fn () => Playground::rmrf($tmp));

$p = new Playground($root, ['state' => $tmp, 'rate' => 3, 'concurrency' => 1, 'max_source' => 4096, 'run' => true,
    'run_timeout' => 3, 'run_output' => 4096, 'run_memory' => 64]);
$p->prepareCache();

// ---------------------------------------------------------------- the compiler sandbox

$t = microtime(true);
$ok = $p->compile("<?php\n\$n = 'World';\necho \"Hello, \$n!\\n\";\nprintf(\"%05.1f\\n\", 3.14159);\n");
check('compile: hello (' . round(microtime(true) - $t, 1) . ' s)', $ok['ok'] && $ok['js'] !== '' && str_starts_with($ok['wasm'], "\0asm") && !$ok['ui'], $ok['error']);
if ($ok['ok']) {
    [$out, $code] = runNode($ok, "$tmp/run-hello");
    check('run: hello under node', $code === 0 && str_contains($out, 'Hello, World!') && str_contains($out, '003.1'), $out);
}

$r = $p->compile("<?php\necho 'a'\necho 'b';\n");
check('compile error: reported with the line, no server paths', !$r['ok'] && str_contains($r['error'], 'main.php:') && !str_contains($r['error'], $tmp)
    && !str_contains($r['error'], $root) && $r['cacheable'], $r['error']);

$r = $p->compile("<?php\nrequire '/etc/passwd';\n");
check('hostile: require /etc/passwd is not readable at compile time', !$r['ok'] && !str_contains($r['error'], 'root:'), $r['error']);

$r = $p->compile("<?php\nrequire '" . $root . "/../../../../etc/hostname';\n");
check('hostile: require with ../ out of the phpn tree', !$r['ok'], $r['error']);

$home = getenv('HOME') ?: '/root';
$r = $p->compile("<?php\nrequire '$home/.cache/phpn/debug.keystore';\n");
check("hostile: the user's phpn cache is not readable", !$r['ok'] && !str_contains($r['error'], "\x30\x82"), substr($r['error'], 0, 300));

$r = $p->compile("<?php\n\$f = @file_get_contents('/etc/passwd');\nvar_dump(\$f);\nvar_dump(@scandir('/root'));\n"
    . "var_dump(@file_put_contents('/tmp/pwned', 'x'));\nvar_dump(@fsockopen('example.com', 80));\n");
check('hostile: file and socket access compiles (it runs in a sandbox)', $r['ok'], $r['error']);
if ($r['ok']) {
    [$out, $code] = runNode($r, "$tmp/run-files");
    check('run: no host file system (MEMFS): reads fail, writes stay in memory', str_contains($out, 'bool(false)') && !str_contains($out, 'root:x:0')
        && !is_file('/tmp/pwned'), $out);
    $s = $p->run($r);
    check('server run: the same program under the node sandbox', $s['reason'] === 'exit' && $s['exit_code'] === 0
        && str_contains($s['output'], 'bool(false)') && !str_contains($s['output'], 'root:x:0'), json_encode($s));
}

$r = $p->compileCached("<?php\nwhile (true) { }\n");
check('hostile: an endless loop compiles', $r['ok'], $r['error']);
if ($r['ok']) {
    [, $code] = runNode($r, "$tmp/run-loop", 2);
    check('run: the endless loop is killed by its time limit (browser: phpn-run.js; here: timeout)', $code === 124);
    $t = microtime(true);
    $s = $p->run($r);
    check('limit: server run: an endless loop is killed after run_timeout (' . round(microtime(true) - $t, 1) . ' s)',
        $s['reason'] === 'timeout' && $s['exit_code'] === 137 && microtime(true) - $t < 6, json_encode($s));
}

$r = $p->compileCached("<?php\nwhile (true) { echo str_repeat('x', 1000), \"\\n\"; }\n");
check('hostile: endless output compiles', $r['ok'], $r['error']);
if ($r['ok']) {
    $s = $p->run($r);
    check('limit: server run: huge output is truncated at run_output and the program stopped', $s['reason'] === 'output'
        && $s['truncated'] && strlen($s['output']) === 4096, json_encode(['reason' => $s['reason'], 'len' => strlen($s['output'])]));
}

$r = $p->compileCached("<?php\n\$a = [];\nfor (\$i = 0; ; \$i++) { \$a[] = str_repeat('m', 1 << 20); }\n");
if ($r['ok']) {
    $s = $p->run($r);
    check('limit: server run: WebAssembly memory is capped at run_memory', $s['reason'] === 'memory' && $s['exit_code'] !== 0, json_encode($s));
}

$cpu = new Playground($root, ['state' => $tmp, 'run' => true, 'run_timeout' => 20, 'run_cpu' => 2]);
$r = $cpu->compileCached("<?php\nwhile (true) { }\n");
if ($r['ok']) {
    $t = microtime(true);
    $s = $cpu->run($r);
    check('limit: server run: CPU time is capped at run_cpu (2 s of CPU, although run_timeout is 20 s: ' . round(microtime(true) - $t, 1) . ' s)',
        $s['reason'] === 'cpu' && $s['exit_code'] !== 0 && microtime(true) - $t < 10, json_encode($s));
}

$r = $p->compileCached("<?php\n\$x = trim((string)fgets(STDIN));\necho strrev(\$x), \"\\n\";\nexit(7);\n");
if ($r['ok']) {
    $s = $p->run($r, "abc\n");
    check('server run: STDIN in, exit code out', $s['output'] === "cba\n" && $s['exit_code'] === 7 && $s['reason'] === 'exit', json_encode($s));
}
$cmd = implode(' ', $p->runCommand("$tmp/jobs/x"));
check('sandbox: the run command (prlimit, timeout' . ($p->isolatedNetwork() ? ', no network' : '') . ($p->nodePermissionFlag() ? ', node permissions' : '') . ')',
    str_contains($cmd, 'timeout -s KILL') && str_contains($cmd, 'prlimit') && (!$p->isolatedNetwork() || str_contains($cmd, 'unshare --user --map-root-user --net'))
    && (!$p->nodePermissionFlag() || str_contains($cmd, '--allow-fs-read=' . "$tmp/jobs/x/")), $cmd);

$r = $p->compile("<?php\n" . str_repeat('// padding padding padding padding padding padding padding padding' . "\n", 100));
check('limit: source larger than max_source is refused', !$r['ok'] && str_contains($r['error'], 'too large'), $r['error']);

$r = $p->compile("<?php\necho \"\xff\xfe\";\n");
check('limit: invalid UTF-8 is refused', !$r['ok'] && str_contains($r['error'], 'UTF-8'), $r['error']);

$deep = "<?php\n\$x = " . str_repeat('(', 20000) . '1' . str_repeat(')', 20000) . ";\n";
$p2 = new Playground($root, ['state' => $tmp, 'max_source' => 100000, 'timeout' => 20]);
$t = microtime(true);
$r = $p2->compile($deep);
check('hostile: 20000 nested parentheses end quickly (' . round(microtime(true) - $t, 1) . ' s)', microtime(true) - $t < 25, $r['error']);

// a source that takes the compiler well over a second (hello world compiles in under one)
$heavy = "<?php\n";
for ($i = 0; strlen($heavy) < 60000; $i++) {
    $heavy .= "function f$i(\$a){return \$a*$i+strlen((string)\$a).str_repeat('x',$i%7);}\n";
}
$heavy .= "echo f1(2);\n";
$slow = new Playground($root, ['state' => $tmp, 'timeout' => 1]);
$r = $slow->compileCached($heavy);
check('limit: wall-clock timeout kills the compiler (and is not cached)', !$r['ok'] && str_contains($r['error'], 'time limit')
    && !$r['cacheable'] && $slow->cached($heavy) === null, $r['error']);

// ---------------------------------------------------------------- the compile cache

$src = "<?php\necho 'cache " . getmypid() . "';\n";
$t = microtime(true);
$a = $p->compileCached($src);
$ta = microtime(true) - $t;
$t = microtime(true);
$b = $p->compileCached($src);
$tb = microtime(true) - $t;
check(sprintf('cache: second compile of a source is a hit (%.1f s -> %d ms)', $ta, $tb * 1000), $a['ok'] && !$a['cached'] && $b['cached']
    && $b['wasm'] === $a['wasm'] && $b['js'] === $a['js'] && $tb < 0.5);
$e1 = $p->compileCached("<?php\necho 'x'\necho 2;\n");
$e2 = $p->compileCached("<?php\necho 'x'\necho 2;\n");
check('cache: compile errors are cached too', !$e1['ok'] && !$e1['cached'] && $e2['cached'] && $e2['error'] === $e1['error'], $e2['error']);
$other = new Playground($root, ['state' => $tmp, 'build_id' => 'another-compiler']);
check('cache: the key includes the compiler build', $other->cacheKey($src) !== $p->cacheKey($src) && $other->cached($src) === null);
$tiny = new Playground($root, ['state' => $tmp, 'compiled_mb' => 1]);
$tiny->compileCached("<?php\necho 'evict me';\n");
$size = 0;
foreach (glob("$tmp/compiled/*") ?: [] as $f) {
    $size += filesize($f);
}
check('cache: trimmed to compiled_mb (least recently used first)', $size <= 1 << 20, (string)$size);

// ---------------------------------------------------------------- snippets

$id = $p->share("<?php\necho 'hi';\n");
check('share: content-addressed id', $id !== null && strlen($id) === 10 && $p->share("<?php\necho 'hi';\n") === $id
    && $p->snippet($id) === "<?php\necho 'hi';\n");
check('share: bad ids are refused', $p->snippet('../../etc/passwd') === null && $p->snippet('short') === null && $p->snippet('ZZZZZZZZZZ') === null);
$full = new Playground($root, ['state' => "$tmp/full", 'share_mb' => 0]);
check('share: storage limit (share_mb)', $full->share("<?php\necho 1;\n") === null);

// ---------------------------------------------------------------- limits

$waits = [];
for ($i = 0; $i < 4; $i++) {
    $waits[] = $p->rateLimit('203.0.113.9');
}
check('limit: rate limit (3 per minute, per client and bucket)', $waits[0] === 0 && $waits[2] === 0 && $waits[3] > 0
    && $p->rateLimit('203.0.113.10') === 0 && $p->rateLimit('203.0.113.9', 'share', 30) === 0, json_encode($waits));

// clients: IPv6 networks and addresses behind proxies
check('limit: IPv6 clients are counted by /64 (IPv4-mapped addresses as IPv4)',
    Playground::rateKey('2001:db8:1:2:aaaa::1') === Playground::rateKey('2001:db8:1:2:bbbb::9')
    && Playground::rateKey('2001:db8:1:3::1') !== Playground::rateKey('2001:db8:1:2::1')
    && Playground::rateKey('::ffff:203.0.113.5') === '203.0.113.5' && Playground::rateKey('203.0.113.5') === '203.0.113.5');
$w = [];
foreach (['2001:db8:9:9::1', '2001:db8:9:9::2', '2001:db8:9:9:ffff::3', '2001:db8:9:9::4'] as $a) {
    $w[] = $p->rateLimit($a, 'v6');
}
check('limit: a client cannot dodge the rate limit with new IPv6 addresses of its /64', $w[0] === 0 && $w[1] === 0 && $w[2] === 0 && $w[3] > 0
    && $p->rateLimit('2001:db8:9:a::1', 'v6') === 0, json_encode($w));
$clientOf = function (Playground $svc, string $peer, ?string $xff): string {
    $_SERVER['REMOTE_ADDR'] = $peer;
    if ($xff === null) {
        unset($_SERVER['HTTP_X_FORWARDED_FOR']);
    } else {
        $_SERVER['HTTP_X_FORWARDED_FOR'] = $xff;
    }
    $ip = $svc->clientIp();
    unset($_SERVER['REMOTE_ADDR'], $_SERVER['HTTP_X_FORWARDED_FOR']);
    return $ip;
};
$px = new Playground($root, ['state' => $tmp, 'trust_proxy' => true]);
$cases = [
    ['172.17.0.1', '203.0.113.7', '203.0.113.7'],                      // Caddy (compose) -> service
    ['127.0.0.1', '203.0.113.7, 172.19.0.2', '203.0.113.7'],           // edge -> Caddy -> the image's own Caddy -> php-fpm
    ['172.17.0.1', '198.51.100.1, 203.0.113.7', '203.0.113.7'],        // an address the client made up is ignored
    ['fdaa:0:1:a7b::3', '2001:db8:1:2::5', '2001:db8:1:2::5'],         // Fly's edge (private IPv6)
    ['203.0.113.99', '198.51.100.1', '203.0.113.99'],                  // a public peer: no proxy in front, the header is ignored
    ['172.17.0.1', 'unknown, 10.1.2.3', '10.1.2.3'],                   // a client on a private network
    ['172.17.0.1', null, '172.17.0.1'],
];
$got = array_map(fn ($c) => $clientOf($px, $c[0], $c[1]), $cases);
check('proxy: the client address is the first non-private X-Forwarded-For entry from the right', $got === array_column($cases, 2), json_encode($got));
check('proxy: without --trust-proxy, X-Forwarded-For is ignored', $clientOf($p, '172.17.0.1', '203.0.113.7') === '172.17.0.1');

// processes: RLIMIT_NPROC inside the job's own user namespace
$pre = $p->namespacePrefix(32);
if ($p->isolatedNetwork()) {
    check('sandbox: compiles and runs get a process limit inside their user namespace', implode(' ', $pre) === 'unshare --user --map-root-user --net -- prlimit --nproc=32 --'
        && str_contains(implode(' ', $p->command("$tmp/jobs/x")), '--net -- prlimit --nproc=256 -- timeout')
        && str_contains(implode(' ', $p->runCommand("$tmp/jobs/x")), '--net -- prlimit --nproc=64 -- timeout'), implode(' ', $pre));
    // root ignores RLIMIT_NPROC: as root, the check runs the job as nobody (the service runs unprivileged anyway)
    $drop = posix_geteuid() !== 0 ? [] : (trim((string)shell_exec('command -v setpriv 2>/dev/null')) !== '' ? ['setpriv', '--reuid=65534', '--regid=65534', '--clear-groups', '--'] : null);
    if ($drop !== null) {
        $bomb = 'i=0; while [ $i -lt 100 ]; do sleep 2 & i=$((i+1)); done; echo "started $i"';
        $forks = function (int $limit) use ($p, $drop, $bomb): string {
            $proc = proc_open(array_merge($drop, $p->namespacePrefix($limit), ['timeout', '-s', 'KILL', '10', 'sh', '-c', $bomb]),
                [['file', '/dev/null', 'r'], ['pipe', 'w'], ['redirect', 1]], $pipes, '/');
            $out = stream_get_contents($pipes[1]);
            fclose($pipes[1]);
            proc_close($proc);
            return trim((string)$out);
        };
        $free = $forks(1000);
        $capped = $forks(16);
        check('limit: a fork bomb in a job stops at the process limit (100 processes: allowed with 1000, refused with 16)',
            str_contains($free, 'started 100') && !str_contains($capped, 'started 100'), "1000: $free\n16: $capped");
    } else {
        echo "note: the fork-bomb check needs a non-root user or setpriv\n";
    }
} else {
    check('sandbox: no user namespaces here, so no per-job process limit (a container relies on its pids limit)', $pre === []);
}

$slot = $p->acquireSlot();
$busy = new Playground($root, ['state' => $tmp, 'concurrency' => 1, 'queue_wait' => 1]);
check('limit: concurrency slots (the second request waits, then gives up)', $slot !== null && $busy->acquireSlot() === null && $busy->busySlots() === 1);
Playground::releaseSlot($slot);

check('isolation: network namespace ' . ($p->isolatedNetwork() ? 'in use' : 'not available here (unshare -rn failed)'), true);
$cmd = implode(' ', $p->command("$tmp/jobs/x"));
check('sandbox command: timeout, open_basedir, no url fopen', str_contains($cmd, 'timeout -s KILL') && str_contains($cmd, 'open_basedir=')
    && str_contains($cmd, 'allow_url_fopen=0'), $cmd);
@mkdir("$tmp/jobs/stale", 0700, true);
touch("$tmp/jobs/stale", time() - 7200);
$p->sweep(3600);
check('cleanup: stale job directories are swept', !is_dir("$tmp/jobs/stale"));

// ---------------------------------------------------------------- the HTTP API (php -S + the router)

$svc = new Playground($root, ['state' => "$tmp/svc", 'rate' => 0, 'concurrency' => 2, 'max_source' => 4096, 'run' => true,
    'run_timeout' => 3, 'run_output' => 4096, 'run_memory' => 64]);
[$server, $base] = startService($svc, "$tmp/server.log");
apiChecks($base, true);
[$s, , $h] = http('GET', "$base/api/health", null, ['X-Request-Id: test-request-0001']);
check('http: X-Request-Id is passed through', str_contains($h, 'X-Request-Id: test-request-0001'), $h);

// concurrency: four different programs at once, two slots: all are compiled, two at a time
$res = parallel("$base/api/run", array_map(fn ($i) => ['source' => "<?php\necho 'job $i ', array_sum(range(1, $i * 1000)), \"\\n\";\n"], range(1, 4)));
check('concurrency: 4 parallel requests on 2 slots all succeed (queued)', count(array_filter($res, fn ($r) => $r[0] === 200
    && ($r[1]['ok'] ?? false) && str_starts_with($r[1]['output'], 'job '))) === 4, json_encode(array_map(fn ($r) => [$r[0], $r[1]['output'] ?? $r[1]['error'] ?? null], $res)));
stopService($server);
$lines = array_values(array_filter(array_map(fn ($l) => json_decode($l, true), file("$tmp/server.log") ?: [])));
$reqs = array_filter($lines, fn ($l) => ($l['event'] ?? '') === 'request');
$first = reset($reqs) ?: [];
check('logs: one JSON line per API request (time, status, ms, client hash, request id)', count($reqs) >= 20
    && isset($first['time'], $first['status'], $first['ms'], $first['client'], $first['request']) && !str_contains((string)file_get_contents("$tmp/server.log"), '127.0.0.1"'),
    json_encode($first));
check('logs: run requests log reason and exit code', (bool)array_filter($reqs, fn ($l) => ($l['path'] ?? '') === '/api/run' && ($l['reason'] ?? '') === 'timeout'));

// the rate limit and the queue through HTTP
$lim = new Playground($root, ['state' => "$tmp/lim", 'rate' => 2, 'concurrency' => 1, 'queue_wait' => 1, 'run' => true, 'run_timeout' => 3]);
[$server, $base] = startService($lim, "$tmp/lim.log");
$res = parallel("$base/api/run", [['source' => "<?php\nwhile (true) {}\n"], ['source' => "<?php\nwhile (true) { usleep(1); }\n"]]);
$codes = array_map(fn ($r) => $r[0], $res);
sort($codes);
check('queue: with 1 slot and queue_wait 1 s, a second parallel request gets 503', $codes === [200, 503], json_encode($res));
[$s, $b, $h] = http('POST', "$base/api/compile", json_encode(['source' => "<?php\necho 1;\n"]));
check('rate limit: the third job within a minute gets 429 + Retry-After', $s === 429 && stripos($h, 'Retry-After:') !== false, "$s $b");
[$s] = http('POST', "$base/api/share", json_encode(['source' => "<?php\necho 1;\n"]));
check('rate limit: sharing has its own budget', $s === 200, (string)$s);
stopService($server);

// the rate limit behind a reverse proxy (--trust-proxy): per client, not per proxy
$prox = new Playground($root, ['state' => "$tmp/prox", 'trust_proxy' => true, 'share_rate' => 1]);
[$server, $base] = startService($prox, "$tmp/prox.log");
$share = fn (string $xff) => http('POST', "$base/api/share", json_encode(['source' => "<?php\necho 1;\n"]), ["X-Forwarded-For: $xff"])[0];
$codes = [$share('203.0.113.20'), $share('198.51.100.5, 203.0.113.20'), $share('203.0.113.21'), $share('2001:db8:7:7::1'), $share('2001:db8:7:7::2')];
check('rate limit behind a proxy: one budget per client (forged X-Forwarded-For entries and new addresses of an IPv6 /64 do not help)',
    $codes === [200, 429, 200, 200, 429], json_encode($codes));
stopService($server);

check('cleanup: no job directories left', count(array_merge(glob("$tmp/jobs/*") ?: [], glob("$tmp/svc/jobs/*") ?: [], glob("$tmp/lim/jobs/*") ?: [])) === 0,
    implode("\n", glob("$tmp/*/jobs/*") ?: []));

// ---------------------------------------------------------------- the browser (Playwright)

if ($ui) {
    $svc = new Playground($root, ['state' => "$tmp/ui", 'rate' => 0, 'run' => true, 'run_timeout' => 3]);
    [$server, $base] = startService($svc, "$tmp/ui.log");
    // the static docs mode: the same page without a service (data-server removed)
    @mkdir("$tmp/static/assets/playground", 0777, true);
    foreach (glob("$root/docs/assets/playground/*") as $f) {
        copy($f, "$tmp/static/assets/playground/" . basename($f));
    }
    file_put_contents("$tmp/static/index.html", str_replace(' data-server="."', '', http('GET', "$base/")[1]));
    $sport = 19000 + getmypid() % 900;
    $static = proc_open([PHP_BINARY, '-q', '-S', "127.0.0.1:$sport", '-t', "$tmp/static"], [['file', '/dev/null', 'r'], ['file', '/dev/null', 'w'],
        ['file', '/dev/null', 'w']], $pipes);
    usleep(300000);
    $shots = getenv('PHPN_SCREENSHOTS') ?: "$tmp/shots";
    @mkdir($shots, 0777, true);
    passthru('NODE_PATH=' . escapeshellarg(getenv('NODE_PATH') ?: '/opt/node-tools/node_modules') . ' node ' . escapeshellarg("$root/tools/playground/screens.js")
        . " $base http://127.0.0.1:$sport " . escapeshellarg($shots), $code);
    check('browser: tools/playground/screens.js', $code === 0);
    stopService($static);
    stopService($server);
}

echo $failures ? "$failures FAILED ($passed passed)\n" : "all $passed passed\n";
exit($failures ? 1 : 0);
