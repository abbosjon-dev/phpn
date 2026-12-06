<?php

declare(strict_types=1);

/**
 * phpn playground (src/Tools/Playground.php): compiles real and hostile programs through the sandbox and the HTTP
 * API, runs the results with node, and checks the limits. Needs emscripten (skipped without it) and node.
 *
 *   php tests/playground.php
 */

require __DIR__ . '/../src/Tools/Playground.php';

use Phpn\Tools\Playground;

$root = dirname(__DIR__);
$tmp = sys_get_temp_dir() . '/phpn-playground-test-' . getmypid();
$failures = 0;
function check(string $what, bool $ok, string $detail = ''): void
{
    global $failures;
    echo ($ok ? 'ok   ' : 'FAIL ') . $what . ($ok || $detail === '' ? '' : "\n  " . str_replace("\n", "\n  ", $detail)) . "\n";
    $failures += $ok ? 0 : 1;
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

$p = new Playground($root, ['state' => $tmp, 'rate' => 3, 'concurrency' => 1, 'max_source' => 4096]);
$p->prepareCache();

/** runs a compiled console program with node (MEMFS, as in the browser); returns [stdout+stderr, exit code] */
function runNode(array $r, string $dir, int $timeout = 10): array
{
    @mkdir($dir, 0777, true);
    file_put_contents("$dir/main.js", $r['js']);
    file_put_contents("$dir/main.wasm", $r['wasm']);
    exec('cd ' . escapeshellarg($dir) . " && timeout $timeout node main.js 2>&1", $out, $code);
    return [implode("\n", $out), $code];
}

$t = microtime(true);
$ok = $p->compile("<?php\n\$n = 'World';\necho \"Hello, \$n!\\n\";\nprintf(\"%05.1f\\n\", 3.14159);\n");
check('compile: hello (' . round(microtime(true) - $t, 1) . ' s)', $ok['ok'] && $ok['js'] !== '' && str_starts_with($ok['wasm'], "\0asm") && !$ok['ui'], $ok['error']);
if ($ok['ok']) {
    [$out, $code] = runNode($ok, "$tmp/run-hello");
    check('run: hello under node', $code === 0 && str_contains($out, 'Hello, World!') && str_contains($out, '003.1'), $out);
}

$r = $p->compile("<?php\necho 'a'\necho 'b';\n");
check('compile error: reported with the line, no server paths', !$r['ok'] && str_contains($r['error'], 'main.php:') && !str_contains($r['error'], $tmp)
    && !str_contains($r['error'], $root), $r['error']);

$r = $p->compile("<?php\nrequire '/etc/passwd';\n");
check('hostile: require /etc/passwd is not readable at compile time', !$r['ok'] && !str_contains($r['error'], 'root:'), $r['error']);

$r = $p->compile("<?php\nrequire '" . $root . "/../../../../etc/hostname';\n");
check('hostile: require with ../ out of the phpn tree', !$r['ok'], $r['error']);

$home = getenv('HOME') ?: '/root';
$r = $p->compile("<?php\nrequire '$home/.cache/phpn/debug.keystore';\n");
check("hostile: the user's phpn cache is not readable", !$r['ok'] && !str_contains($r['error'], "\x30\x82"), substr($r['error'], 0, 300));

$r = $p->compile("<?php\n\$f = @file_get_contents('/etc/passwd');\nvar_dump(\$f);\nvar_dump(@scandir('/root'));\n"
    . "var_dump(@file_put_contents('/tmp/pwned', 'x'));\nvar_dump(@fsockopen('example.com', 80));\n");
check('hostile: file and socket access compiles (it runs in the browser sandbox)', $r['ok'], $r['error']);
if ($r['ok']) {
    [$out, $code] = runNode($r, "$tmp/run-files");
    check('run: no host file system (MEMFS): reads fail, writes stay in memory', str_contains($out, 'bool(false)') && !str_contains($out, 'root:x:0')
        && !is_file('/tmp/pwned'), $out);
}

$r = $p->compile("<?php\nwhile (true) { }\n");
check('hostile: an endless loop compiles (the browser stops it: phpn-run.js timeout)', $r['ok'], $r['error']);
if ($r['ok']) {
    [, $code] = runNode($r, "$tmp/run-loop", 2);
    check('run: the endless loop is killed by its time limit', $code === 124);
}

$r = $p->compile("<?php\nwhile (true) { echo str_repeat('x', 1000), \"\\n\"; }\n");
check('hostile: endless output compiles (the browser caps it at 1 MB)', $r['ok'], $r['error']);

$r = $p->compile("<?php\n" . str_repeat('// padding padding padding padding padding padding padding padding' . "\n", 100));
check('limit: source larger than max_source is refused', !$r['ok'] && str_contains($r['error'], 'too large'), $r['error']);

$r = $p->compile("<?php\necho \"\xff\xfe\";\n");
check('limit: invalid UTF-8 is refused', !$r['ok'] && str_contains($r['error'], 'UTF-8'), $r['error']);

$deep = "<?php\n\$x = " . str_repeat('(', 20000) . '1' . str_repeat(')', 20000) . ";\n";
$p2 = new Playground($root, ['state' => $tmp, 'max_source' => 100000, 'timeout' => 20]);
$t = microtime(true);
$r = $p2->compile($deep);
check('hostile: 20000 nested parentheses end quickly (' . round(microtime(true) - $t, 1) . ' s)', microtime(true) - $t < 25, $r['error']);

$slow = new Playground($root, ['state' => $tmp, 'timeout' => 1]);
$r = $slow->compile("<?php\necho 1;\n");
check('limit: wall-clock timeout kills the compiler', !$r['ok'] && str_contains($r['error'], 'time limit'), $r['error']);

$waits = [];
for ($i = 0; $i < 4; $i++) {
    $waits[] = $p->rateLimit('203.0.113.9');
}
check('limit: rate limit (3 per minute)', $waits[0] === 0 && $waits[2] === 0 && $waits[3] > 0 && $p->rateLimit('203.0.113.10') === 0, json_encode($waits));

$slot = $p->acquireSlot();
$busy = new Playground($root, ['state' => $tmp, 'concurrency' => 1, 'queue_wait' => 1]);
check('limit: concurrency slots (the second request waits, then gives up)', $slot !== null && $busy->acquireSlot() === null);
flock($slot, LOCK_UN);
fclose($slot);

check('isolation: network namespace ' . ($p->isolatedNetwork() ? 'in use' : 'not available here (unshare -rn failed)'), true);
$cmd = implode(' ', $p->command("$tmp/jobs/x"));
check('sandbox command: timeout, open_basedir, no url fopen', str_contains($cmd, 'timeout -s KILL') && str_contains($cmd, 'open_basedir=')
    && str_contains($cmd, 'allow_url_fopen=0'), $cmd);

// the HTTP API through php -S and the router
$port = 18000 + getmypid() % 1000;
$env = array_merge(getenv(), $p->env(), ['PHPN_PLAY_RATE' => '2']);
$server = proc_open([PHP_BINARY, '-S', "127.0.0.1:$port", "$root/tools/playground/router.php"], [['file', '/dev/null', 'r'],
    ['file', '/dev/null', 'w'], ['file', "$tmp/server.log", 'w']], $pipes, null, $env);
$base = "http://127.0.0.1:$port";
for ($i = 0; $i < 50 && @file_get_contents("$base/api/health") === false; $i++) {
    usleep(100000);
}
function http(string $method, string $url, ?string $body = null): array
{
    $ctx = stream_context_create(['http' => ['method' => $method, 'ignore_errors' => true, 'timeout' => 120,
        'header' => "Content-Type: application/json\r\nOrigin: https://example.github.io\r\n", 'content' => $body ?? '']]);
    $res = @file_get_contents($url, false, $ctx);
    $status = 0;
    $headers = $http_response_header ?? [];
    if ($headers && preg_match('#HTTP/\S+ (\d+)#', $headers[0], $m)) {
        $status = (int)$m[1];
    }
    return [$status, (string)$res, implode("\n", $headers)];
}
[$s, $b, $h] = http('GET', "$base/api/health");
check('http: GET /api/health', $s === 200 && (json_decode($b, true)['ok'] ?? false) && str_contains($h, 'Access-Control-Allow-Origin: *'), $b);
[$s, $b] = http('POST', "$base/api/compile", json_encode(['source' => "<?php\necho 6 * 7, \"\\n\";\n"]));
$j = json_decode($b, true);
check('http: POST /api/compile', $s === 200 && ($j['ok'] ?? false) && base64_decode($j['wasm'] ?? '', true) !== false, substr($b, 0, 300));
if ($j['ok'] ?? false) {
    [$out] = runNode(['js' => $j['js'], 'wasm' => base64_decode($j['wasm'])], "$tmp/run-http");
    check('http: the returned program prints 42', trim($out) === '42', $out);
}
[$s, $b] = http('POST', "$base/api/compile", json_encode(['source' => "<?php\nrequire '/etc/shadow';\n"]));
check('http: hostile source gives a compile error', $s === 200 && !(json_decode($b, true)['ok'] ?? true) && !str_contains($b, $tmp), $b);
[$s, $b, $h] = http('POST', "$base/api/compile", json_encode(['source' => "<?php\necho 1;\n"]));
check('http: third compile within a minute is rate limited (429, Retry-After)', $s === 429 && stripos($h, 'Retry-After:') !== false, "$s $b");
[$s] = http('POST', "$base/api/compile", str_repeat('x', 20000));
check('http: oversized body is refused (413)', $s === 413, (string)$s);
[$s] = http('POST', "$base/api/compile", '{"code": 1}');
check('http: malformed request (400)', $s === 400, (string)$s);
[$s] = http('GET', "$base/api/compile");
check('http: GET /api/compile (405)', $s === 405, (string)$s);
[$s, $b, $h] = http('OPTIONS', "$base/api/compile");
check('http: CORS preflight (204)', $s === 204 && str_contains($h, 'Access-Control-Allow-Methods'), $h);
[$s, $b] = http('GET', "$base/");
check('http: the playground page', $s === 200 && str_contains($b, 'phpn-playground'), substr($b, 0, 200));
[$s] = http('GET', "$base/assets/playground/../../../../../etc/passwd");
check('http: no path traversal in static files', $s === 404, (string)$s);
[$s] = http('GET', "$base/assets/playground/phpn-run.js");
check('http: static playground files', $s === 200, (string)$s);
proc_terminate($server);
proc_close($server);

check('cleanup: no job directories left', count(glob("$tmp/jobs/*") ?: []) === 0, implode("\n", glob("$tmp/jobs/*") ?: []));
Playground::rmrf($tmp);
echo $failures ? "$failures FAILED\n" : "all passed\n";
exit($failures ? 1 : 0);
