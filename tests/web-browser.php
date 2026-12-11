<?php

declare(strict_types=1);

/**
 * The web target's deep fiber and generator tests in a real browser: each is built as a page (a program that blocks
 * gets a JSPI build and an ASYNCIFY one, and the page's loader starts the JSPI one where the browser has it), served
 * over http and run in headless Chromium with Playwright (tests/web-browser.js) twice — with JSPI, and with
 * WebAssembly.Suspending removed, so that the loader starts the ASYNCIFY build — and the output is compared with
 * PHP's (or <name>.expected), as tests/run.php does.
 *
 *   php tests/web-browser.php              # 81_gen_yield_from_chain, 83_fiber_web, 86_web_*
 *   php tests/web-browser.php '^86_web_fiber_depth$'
 *
 * Markers of tests/run.php that apply: "phpn-test: ini", "web-node-flags" (V8 flags: Chromium's --js-flags),
 * "web-env PHPN_WEB_STACK_PROBE=0" (Module.phpnNoStackProbe), "web-asyncify" (the ASYNCIFY build only).
 * Needs Playwright with its Chromium (npm install playwright && npx playwright install chromium) and node
 * (PHPN_TEST_NODE, else node from PATH). tests/run.php --target web --browser runs it after the suite.
 */

require __DIR__ . '/refphp.php';
$root = dirname(__DIR__);
$filter = $argv[1] ?? '^(81_gen_yield_from_chain|83_fiber_web|86_web_)';
$node = getenv('PHPN_TEST_NODE') ?: 'node';

$files = array_values(array_filter(glob(__DIR__ . '/cases/*.php'), fn ($f) => preg_match("/$filter/", basename($f, '.php')) === 1));
if (!$files) {
    exit("no test matches $filter\n");
}
$tmp = sys_get_temp_dir() . '/phpn-web-browser-' . getmypid();
@mkdir($tmp, 0777, true);
// release pages with both builds, whatever tests/run.php set for its node builds
foreach (['PHPN_WEB_NODE', 'PHPN_WEB_APP_OPT', 'PHPN_WEB_LINK_OPT', 'PHPN_WEB_ASYNC', 'PHPN_WEB_JSPI'] as $k) {
    putenv($k);
}

$header = fn (string $f) => (string)file_get_contents($f, false, null, 0, 600);
$jobs = $expected = [];
$fail = 0;
foreach ($files as $file) {
    $name = basename($file, '.php');
    $h = $header($file);
    $ini = '';
    if (preg_match('/phpn-test: ini ((?:[\w.]+=\S*[ \t]*)+)/', $h, $m)) {
        foreach (preg_split('/\s+/', trim($m[1])) as $kv) {
            $ini .= '-d ' . escapeshellarg($kv) . ' ';
        }
    }
    if (is_file(__DIR__ . "/cases/$name.expected")) {
        $expected[$name] = [file(__DIR__ . "/cases/$name.expected", FILE_IGNORE_NEW_LINES), 0];
    } else {
        $out = [];
        exec(escapeshellarg(phpnRefPhp()) . " -d xdebug.mode=off -d display_errors=stderr $ini" . escapeshellarg($file) . ' 2>/dev/null', $out, $code);
        $expected[$name] = [$out, $code];
    }
    $asyncOnly = str_contains($h, 'phpn-test: web-asyncify');
    $env = $asyncOnly ? 'PHPN_WEB_ASYNC=asyncify ' : '';
    $out = [];
    exec($env . escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg("$root/bin/phpn") . " build $ini" . escapeshellarg($file)
        . ' --target web -o ' . escapeshellarg("$tmp/$name/index.html") . ' 2>&1', $out, $code);
    if ($code !== 0) {
        echo "FAIL $name (build)\n  " . implode("\n  ", $out) . "\n";
        $fail++;
        continue;
    }
    $flags = preg_match('/phpn-test: web-node-flags ([^\r\n]+)/', $h, $m) ? trim($m[1]) : '';
    $noProbe = (bool)preg_match('/phpn-test: web-env [^\r\n]*PHPN_WEB_STACK_PROBE=0/', $h);
    $modes = is_file("$tmp/$name/index.jspi.js") ? ['jspi', 'asyncify'] : ['asyncify'];
    foreach ($modes as $mode) {
        $jobs[] = ['name' => $name, 'url' => null, 'mode' => $mode, 'jsFlags' => $flags, 'noProbe' => $noProbe, 'timeout' => 180000];
    }
}

// the pages over http (wasm is not fetched from file://)
$sock = stream_socket_server('tcp://127.0.0.1:0');
$port = (int)substr(strrchr(stream_socket_get_name($sock, false), ':'), 1);
fclose($sock);
$server = proc_open([PHP_BINARY, '-S', "127.0.0.1:$port", '-t', $tmp], [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'],
    2 => ['file', '/dev/null', 'w']], $pipes);
for ($i = 0; $i < 100; $i++) {
    if ($c = @stream_socket_client("tcp://127.0.0.1:$port", $en, $es, 0.1)) {
        fclose($c);
        break;
    }
    usleep(50000);
}
foreach ($jobs as &$j) {
    $j['url'] = "http://127.0.0.1:$port/{$j['name']}/index.html";
}
unset($j);
file_put_contents("$tmp/jobs.json", json_encode($jobs));

$pass = 0;
$results = [];
$proc = proc_open([$node, __DIR__ . '/web-browser.js', "$tmp/jobs.json"], [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
while (($line = fgets($pipes[1])) !== false) {
    $r = json_decode($line, true);
    if (!is_array($r)) {
        continue;
    }
    $results[] = $r;
    $r['out'] = array_map('rtrim', $r['out']); // as exec() gives PHP's output
    [$exp, $expCode] = $expected[$r['name']];
    $build = $r['mode'] === 'jspi' ? 'index.jspi.js' : 'index.js';
    $label = "{$r['name']} [{$r['mode']}]";
    if ($r['out'] === $exp && $r['code'] === $expCode && $r['build'] === $build && $r['error'] === null) {
        echo "ok   $label\n";
        $pass++;
    } else {
        echo "FAIL $label (exit: php=$expCode browser=" . json_encode($r['code']) . ', build: ' . json_encode($r['build'])
            . ($r['error'] !== null ? ", error: {$r['error']}" : '') . ")\n";
        file_put_contents("$tmp/{$r['name']}.{$r['mode']}.expected", implode("\n", $exp) . "\n");
        file_put_contents("$tmp/{$r['name']}.{$r['mode']}.actual", implode("\n", $r['out']) . "\n");
        passthru('diff ' . escapeshellarg("$tmp/{$r['name']}.{$r['mode']}.expected") . ' ' . escapeshellarg("$tmp/{$r['name']}.{$r['mode']}.actual") . ' | head -20');
        $fail++;
    }
}
$err = stream_get_contents($pipes[2]);
$runner = proc_close($proc);
proc_terminate($server);
proc_close($server);
if ($runner !== 0 || count($results) !== count($jobs)) {
    echo "FAIL the browser runner (exit $runner, " . count($results) . ' of ' . count($jobs) . " results)\n" . ($err !== '' ? '  ' . trim($err) . "\n" : '');
    $fail++;
}
if (!$fail) {
    exec('rm -rf ' . escapeshellarg($tmp));
} else {
    echo "(the pages and outputs are in $tmp)\n";
}
echo "\nbrowser: $pass passed, $fail failed\n";
exit($fail ? 1 : 0);
