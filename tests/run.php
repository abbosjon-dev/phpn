<?php

declare(strict_types=1);

/**
 * Differential tests: every tests/cases/*.php file is run with real PHP and with phpn,
 * and stdout and the exit code are compared.
 *
 *   php tests/run.php            # all
 *   php tests/run.php strings    # those with "strings" in the name (^...: a regular expression)
 *   php tests/run.php --target windows-x64          # mingw + wine
 *   php tests/run.php --target android-x86_64       # NDK, run directly (android-arm64: qemu)
 *   php tests/run.php --target web                  # emscripten + node
 *   php tests/run.php --target web --web-async jspi # the JSPI builds (node 24+; PHPN_TEST_NODE: the node binary)
 *   php tests/run.php --target web --browser        # also the deep fiber tests in headless Chromium (tests/web-browser.php)
 *   php tests/run.php --skip 26_pdo_pg_mysql        # comma-separated list
 *   php tests/run.php --modes 'PHPN_GC=stw;PHPN_GC=generational PHPN_GC_STRESS=5'
 *                                                   # every test built once, run once per mode (environment assignments)
 *   php tests/run.php --shard 2/4                   # every 4th test starting at the 2nd (to split long runs)
 *   php tests/run.php --db pgsql                    # the ORM tests ("phpn-test: db") on PostgreSQL
 *   php tests/run.php --db mysql                    # ... on MySQL / MariaDB
 *   php tests/run.php --db 'pgsql:host=…;dbname=…;user=…;password=…'   # another server (the database is emptied!)
 *   php tests/run.php -j 8                          # 8 tests at a time (default: the number of CPUs; --db: 1)
 *   php tests/run.php --times                       # the slowest tests at the end
 *   php tests/run.php --max-output 1000000 --timeout 60   # a test program writing more (bytes; default 16 MB,
 *                                                   # PHPN_TEST_MAX_OUTPUT) or running longer (s; default 600,
 *                                                   # PHPN_TEST_TIMEOUT) is killed and fails ("output limit", "timeout")
 * "phpn-test: serial" in a test's first lines: it measures time, so a parallel run starts it at the end, alone.
 * Web: the program's C is compiled at -O0 and linked at -O1 (PHPN_WEB_APP_OPT / PHPN_WEB_LINK_OPT override it,
 * e.g. both -O3 for release-level builds); the runtime objects keep their release level and are cached.
 * "phpn-test: web-release-opt": this test is built at the release level anyway.
 * "phpn-test: web-node-flags --stack-size=4000": node flags for this test (web; e.g. a deeper JavaScript stack).
 * "phpn-test: web-env PHPN_WEB_STACK_PROBE=0": environment variables of the run (web).
 * "phpn-test: skip-mode PHPN_GC_STRESS": with --modes, the modes that set that variable are skipped for this test
 * (a test too slow for them; GC stress is covered by the others); so is the whole test when the variable is set in
 * the environment of tests/run.php itself.
 * "phpn-test: compile-error": PHP rejects the file with a compile-time fatal error; the test passes when phpn's build
 * fails with the same message and line ("Fatal error: msg in file on line N", as PHP's display_errors=1 shows it).
 * "phpn-test: web-asyncify": the ASYNCIFY build whatever --web-async says; "phpn-test: web-only": web target only.
 * "phpn-test: web-jspi-only": on the web, only with --web-async jspi (an ASYNCIFY build of a program that suspends
 * scans every wasm local, dead ones included, so a dropped object can be destructed later than in PHP).
 * Servers: "phpn-test: server X" starts X (in the test's folder) with real PHP — php -S for *router.php, else php X <port>;
 * "phpn-test: phpn-server X" builds X with phpn for the same target and runs it (PORT=<port>). The test gets
 * PHPN_TEST_SERVER (its URL), PHPN_TEST_PORT and PHPN_TEST_CONTROL (tests/serve.php).
 * With --db, every test marked "phpn-test: db" runs with PHPN_TEST_DB set to the DSN on an emptied database and is
 * compared against <name>.<driver>.expected when that file exists, otherwise against <name>.expected
 * (on a macOS host, native target: <name>.macos.expected first when it exists).
 * "phpn-test: stderr" in a test's first lines: stderr is compared too (merged into stdout), with the reference PHP
 * logging its errors there as phpn does ("PHP Fatal error:  ...", display_errors=0, log_errors=1, error_reporting=E_ALL).
 * "phpn-test: ini name=value ..." in a test's first lines: ini settings, given to the reference PHP and to the build as
 * -d name=value (e.g. zend.assertions=1, which only php.ini or the build can set).
 * The reference PHP: $PHPN_PHP, else the newest /opt/php*\/bin/php, else php from PATH (tests/refphp.php).
 */

require __DIR__ . '/refphp.php';
$root = dirname(__DIR__);
$args = array_slice($argv, 1);
$target = 'native';
if (($i = array_search('--target', $args, true)) !== false) {
    $target = $args[$i + 1];
    array_splice($args, $i, 2);
}
$modes = [''];
if (($i = array_search('--modes', $args, true)) !== false) {
    $modes = array_map('trim', explode(';', $args[$i + 1]));
    array_splice($args, $i, 2);
}
$skipList = [];
if (($i = array_search('--skip', $args, true)) !== false) {
    $skipList = explode(',', $args[$i + 1]);
    array_splice($args, $i, 2);
}
$shard = null; // --shard i/n: run every n-th test starting at the i-th (1-based), to split long runs
if (($i = array_search('--shard', $args, true)) !== false) {
    $shard = array_map('intval', explode('/', $args[$i + 1]));
    array_splice($args, $i, 2);
}
$testDb = null;
if (($i = array_search('--db', $args, true)) !== false) {
    $testDb = match ($args[$i + 1] ?? '') {
        'pgsql' => getenv('PHPN_TEST_PGSQL') ?: 'pgsql:host=127.0.0.1;port=5432;dbname=phpn_test;user=phpn;password=phpn',
        'mysql' => getenv('PHPN_TEST_MYSQL') ?: 'mysql:host=127.0.0.1;port=3306;dbname=phpn_test;user=phpn;password=phpn',
        default => $args[$i + 1],
    };
    array_splice($args, $i, 2);
    putenv('PHPN_PDO=' . substr($testDb, 0, strpos($testDb, ':'))); // the DSN comes from the environment: link its driver
}
$jobs = null; // -j N: tests run in N child processes (one per test)
foreach ($args as $i => $a) {
    if (preg_match('/^-j(\d*)$/', $a, $jm)) {
        $jobs = max(1, (int)($jm[1] !== '' ? $jm[1] : ($args[$i + 1] ?? 1)));
        array_splice($args, $i, $jm[1] !== '' ? 1 : 2);
        break;
    }
}
// web: which builds of a program that blocks are tested — asyncify (the default: one link per test), jspi, or auto
// (both, and the loader picks the one node can run)
$webAsync = 'asyncify';
if (($i = array_search('--web-async', $args, true)) !== false) {
    $webAsync = $args[$i + 1];
    array_splice($args, $i, 2);
}
$browser = false;
if (($i = array_search('--browser', $args, true)) !== false) {
    $browser = true;
    array_splice($args, $i, 1);
}
// --max-output N (bytes; PHPN_TEST_MAX_OUTPUT): a test program writing more is killed and fails with "output limit";
// --timeout S (PHPN_TEST_TIMEOUT): one that runs longer is killed and fails with "timeout"
$maxOutput = (int)(getenv('PHPN_TEST_MAX_OUTPUT') ?: 16 << 20);
if (($i = array_search('--max-output', $args, true)) !== false) {
    $maxOutput = (int)$args[$i + 1];
    array_splice($args, $i, 2);
}
$runTimeout = (int)(getenv('PHPN_TEST_TIMEOUT') ?: 600);
if (($i = array_search('--timeout', $args, true)) !== false) {
    $runTimeout = (int)$args[$i + 1];
    array_splice($args, $i, 2);
}
putenv("PHPN_TEST_MAX_OUTPUT=$maxOutput"); // the children of a parallel run
putenv("PHPN_TEST_TIMEOUT=$runTimeout");
$times = false;
if (($i = array_search('--times', $args, true)) !== false) {
    $times = true;
    array_splice($args, $i, 1);
}
$only = null; // --only NAME: exactly this test (a child of a parallel run; no lint)
if (($i = array_search('--only', $args, true)) !== false) {
    $only = $args[$i + 1];
    array_splice($args, $i, 2);
}
$filter = $args[0] ?? '';
$jobs ??= $testDb !== null || $only !== null ? 1 : cpuCount();
if ($testDb !== null) {
    $jobs = 1; // one shared database
}
$runner = match ($target) {
    'android-arm64' => 'qemu-aarch64-static ',
    'android-x86_64' => '', // static bionic binaries run directly on x86_64 Linux
    'windows-x64' => 'WINEDEBUG=-all wine ',
    // V8's baseline compiler only: the optimizing tier spends seconds on the big unoptimized test builds
    // (PHPN_WEB_LINK_OPT=-O1) and buys nothing for programs that run for a second
    'web' => escapeshellarg(getenv('PHPN_TEST_NODE') ?: 'node') . ' --liftoff-only ',
    default => '',
};
$exe = match ($target) { 'windows-x64' => '.exe', 'web' => '.js', default => '' };
if ($target === 'web') {
    putenv('PHPN_WEB_NODE=1'); // node with direct access to the host file system (NODERAWFS)
    match ($webAsync) {
        'asyncify' => getenv('PHPN_WEB_ASYNC') === false && getenv('PHPN_WEB_JSPI') === false ? putenv('PHPN_WEB_JSPI=0') : null,
        'jspi' => putenv('PHPN_WEB_ASYNC=jspi'),
        'auto' => null,
        default => exit("--web-async: asyncify, jspi or auto\n"),
    };
    // fast test builds: the program's C at -O0 (~10x faster to compile than -O3 for the big ORM / server tests) and
    // the link at -O1 (wasm-opt -O3 over an ASYNCIFY module takes 30 s and more); the runtime objects stay -O3.
    // -O1 for the program's C is no faster than -O3, and with a -O1 link its ASYNCIFY functions get too many locals
    foreach (['PHPN_WEB_APP_OPT' => '-O0', 'PHPN_WEB_LINK_OPT' => '-O1'] as $k => $v) {
        if (getenv($k) === false) {
            putenv("$k=$v");
        }
    }
}
// UI tests measure text: pin the bundled DejaVu font so widths match on every host (macOS would pick Arial)
foreach (['PHPN_UI_FONT' => 'DejaVuSans.ttf', 'PHPN_UI_FONT_BOLD' => 'DejaVuSans-Bold.ttf', 'PHPN_UI_FONT_FALLBACK' => 'DejaVuSans.ttf'] as $k => $f) {
    if (getenv($k) === false) {
        putenv("$k=" . dirname(__DIR__) . "/runtime/web/$f");
    }
}
$targetFlag = $target === 'native' ? '' : ' --target ' . escapeshellarg($target);
// tests: *.php (compared against PHP) and project folders (test.php or main.php + ui.txt) — compared against .expected
$files = array_merge(glob(__DIR__ . '/cases/*.php'), glob(__DIR__ . '/cases/*/test.php'), glob(__DIR__ . '/cases/*/main.php'));
usort($files, fn ($a, $b) => strcmp(testName($a), testName($b)));

/** "phpn-test: ini a=1 b=2" in the first lines of a test: "-d a=1 -d b=2 " */
function testIni(string $file): string
{
    if (!preg_match('/phpn-test: ini ((?:[\w.]+=\S*[ \t]*)+)/', file_get_contents($file, false, null, 0, 300), $m)) {
        return '';
    }
    $out = '';
    foreach (preg_split('/\s+/', trim($m[1])) as $kv) {
        $out .= '-d ' . escapeshellarg($kv) . ' ';
    }
    return $out;
}

/**
 * Lint: a test whose output depends on unseeded randomness is flaky. rand(), mt_rand(), shuffle(), str_shuffle() and
 * array_rand() need mt_srand()/srand() in the same file; random_int(), lcg_value() and a Random\Randomizer without a
 * seeded engine cannot be seeded at all. A line whose output does not depend on the values (a range check, say)
 * opts out with a "random-ok" comment. Returns "file:line: message" for each finding.
 */
function lintRandomness(string $dir): array
{
    $found = [];
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS));
    foreach ($it as $f) {
        if ($f->getExtension() !== 'php') {
            continue;
        }
        $src = file_get_contents($f->getPathname());
        $seeded = (bool)preg_match('/\b(mt_)?srand\s*\(/', $src);
        foreach (explode("\n", $src) as $n => $line) {
            if (str_contains($line, 'random-ok') || preg_match('~^\s*(//|\*|#)~', $line)) {
                continue;
            }
            $why = null;
            if (!$seeded && preg_match('/(?<![\w>:$\\\\])(rand|mt_rand|shuffle|str_shuffle|array_rand)\s*\(/', $line, $m)) {
                $why = "$m[1]() without mt_srand() in the file";
            } elseif (preg_match('/(?<![\w>:$\\\\])(random_int|lcg_value)\s*\(/', $line, $m)) {
                $why = "$m[1]() cannot be seeded";
            } elseif (preg_match('/new\s+\\\\?(Random\\\\)?Randomizer\s*\(\s*(\)|new\s+\\\\?(Random\\\\)?(Engine\\\\)?(Secure|Mt19937\s*\(\s*\)|PcgOneseq128XslRr64\s*\(\s*\)|Xoshiro256StarStar\s*\(\s*\)))/', $line)) {
                $why = 'a Randomizer without a seeded engine';
            }
            if ($why !== null) {
                $found[] = substr($f->getPathname(), strlen(dirname($dir, 2)) + 1) . ':' . ($n + 1) . ": $why (seed it, or mark the line random-ok when the output does not depend on it)";
            }
        }
    }
    sort($found);
    return $found;
}

/**
 * Runs a shell command like exec() (stdout as lines, trailing whitespace of each line dropped; stderr discarded), but
 * with at most $maxBytes of output and $timeout seconds: past either the program is killed and $limit says why.
 * The command's last program should be started with `exec`, so that the kill reaches it rather than a shell.
 * @return array{0: string[], 1: int, 2: ?string}
 */
function runCapped(string $cmd, int $maxBytes, int $timeout): array
{
    $p = proc_open($cmd, [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
    if (!is_resource($p)) {
        return [[], -1, 'could not start'];
    }
    stream_set_blocking($pipes[1], false);
    $out = '';
    $limit = null;
    $t0 = microtime(true);
    while (true) {
        $r = [$pipes[1]];
        $w = $e = null;
        if (@stream_select($r, $w, $e, 0, 200000)) {
            $chunk = fread($pipes[1], 1 << 16);
            if (($chunk === '' || $chunk === false) && feof($pipes[1])) {
                break;
            }
            $out .= $chunk;
            if (strlen($out) > $maxBytes) {
                $limit = 'output limit: more than ' . $maxBytes . ' bytes';
                break;
            }
        } elseif (feof($pipes[1])) {
            break;
        }
        if (microtime(true) - $t0 > $timeout) {
            $limit = "timeout: more than {$timeout} s";
            break;
        }
    }
    if ($limit !== null) {
        proc_terminate($p, 9);
        $out = substr($out, 0, $maxBytes);
    }
    fclose($pipes[1]);
    $code = -1;
    for ($i = 0; $i < 500; $i++) {
        $st = proc_get_status($p);
        if (!$st['running']) {
            $code = $st['exitcode'];
            break;
        }
        usleep(10000);
    }
    $c = proc_close($p);
    if ($code === -1) {
        $code = $c;
    }
    $lines = $out === '' ? [] : explode("\n", $out);
    if ($lines && end($lines) === '') {
        array_pop($lines);
    }
    return [array_map(fn ($l) => rtrim($l, " \t\n\r\v\f"), $lines), $code, $limit];
}

function removeTree(string $dir): void
{
    if (!is_dir($dir) || is_link($dir)) {
        @unlink($dir);
        return;
    }
    foreach (scandir($dir) ?: [] as $f) {
        if ($f !== '.' && $f !== '..') {
            removeTree("$dir/$f");
        }
    }
    @rmdir($dir);
}

function cpuCount(): int
{
    $n = (int)trim((string)@shell_exec('nproc 2>/dev/null || sysctl -n hw.ncpu 2>/dev/null'));
    return max(1, $n);
}

/** --db: drops everything in the test database (real PHP's PDO), so every test starts from an empty one */
function resetTestDb(string $dsn): void
{
    $kv = [];
    foreach (explode(';', substr($dsn, strpos($dsn, ':') + 1)) as $part) {
        if (str_contains($part, '=')) {
            [$k, $v] = explode('=', $part, 2);
            $kv[trim($k)] = trim($v);
        }
    }
    $pdo = new PDO($dsn, $kv['user'] ?? null, $kv['password'] ?? null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    if (str_starts_with($dsn, 'pgsql:')) {
        $pdo->exec('DROP SCHEMA public CASCADE');
        $pdo->exec('CREATE SCHEMA public');
    } else {
        $pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
        foreach ($pdo->query('SHOW FULL TABLES')->fetchAll(PDO::FETCH_NUM) as $r) {
            $pdo->exec(($r[1] === 'VIEW' ? 'DROP VIEW `' : 'DROP TABLE `') . str_replace('`', '``', $r[0]) . '`');
        }
    }
}

function testName(string $f): string
{
    $b = basename($f);
    return in_array($b, ['test.php', 'main.php'], true) ? basename(dirname($f)) : preg_replace('/\.php$/', '', $b);
}
/** the test's server on a free port (tests/serve.php: the router can ask for a restart to simulate going offline) */
function startServer(string $router, string $prefix, ?string $bin = null, array $runner = []): array
{
    // two free ports: the server's and the control port of tests/serve.php (GET /down, GET /up)
    $sock = stream_socket_server('tcp://127.0.0.1:0');
    $csock = stream_socket_server('tcp://127.0.0.1:0');
    $port = (int)substr(strrchr(stream_socket_get_name($sock, false), ':'), 1);
    $cport = (int)substr(strrchr(stream_socket_get_name($csock, false), ':'), 1);
    fclose($sock);
    fclose($csock);
    $state = "$prefix.server.json";
    $flag = "$prefix.restart";
    @unlink($state);
    @unlink($flag);
    $env = array_merge(getenv(), ['PHPN_TEST_STATE' => $state, 'PHPN_TEST_RESTART' => $flag]);
    if ($bin !== null) {
        $env['PHPN_TEST_SERVER_BIN'] = $bin;
        $env['PHPN_TEST_SERVER_RUNNER'] = json_encode($runner);
        $env['WINEDEBUG'] = '-all';
    }
    $proc = proc_open([phpnRefPhp(), __DIR__ . '/serve.php', (string)$port, $router, $flag, (string)$cport],
        [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes, dirname($router), $env);
    foreach ([$port, $cport] as $p) {
        for ($i = 0; $i < ($bin !== null ? 600 : 100); $i++) { // a compiled server under wine / qemu starts slowly
            $c = @stream_socket_client("tcp://127.0.0.1:$p", $en, $es, 0.1);
            if ($c) {
                fclose($c);
                break;
            }
            usleep(50000);
        }
    }
    return ['proc' => $proc, 'port' => $port, 'url' => "http://127.0.0.1:$port", 'control' => "http://127.0.0.1:$cport"];
}

function stopServer(array $s): void
{
    proc_terminate($s['proc']);
    proc_close($s['proc']);
}

// the children of a parallel run share their parent's directory
$tmp = $only !== null && getenv('PHPN_TESTS_TMP') ? getenv('PHPN_TESTS_TMP') : sys_get_temp_dir() . '/phpn-tests-' . getmypid();
@mkdir($tmp);
if ($only === null && !getenv('PHPN_TESTS_KEEP')) {
    // the test binaries and outputs go when the run ends (PHPN_TESTS_KEEP=1 keeps them), also on Ctrl-C / kill
    register_shutdown_function(fn () => removeTree($tmp));
    if (function_exists('pcntl_async_signals')) {
        pcntl_async_signals(true);
        foreach ([SIGINT, SIGTERM, SIGHUP] as $sig) {
            pcntl_signal($sig, fn () => exit(130));
        }
    }
}

$pass = $fail = $skip = 0;
if ($filter === '' && $only === null && ($shard === null || $shard[0] === 1)) { // a full run, or the first shard of one
    foreach (lintRandomness(__DIR__ . '/cases') as $msg) {
        echo "FAIL lint: $msg\n";
        $fail++;
    }
}
if ($shard !== null) {
    $files = array_values(array_filter($files, fn ($k) => $k % $shard[1] === $shard[0] - 1, ARRAY_FILTER_USE_KEY));
}
$files = array_values(array_filter($files, function ($f) use ($filter, $only) {
    $name = testName($f);
    if ($only !== null) {
        return $name === $only;
    }
    return $filter === '' || ($filter[0] === '^' ? preg_match("/$filter/", $name) : str_contains($name, $filter));
}));
$durations = [];
if ($jobs > 1 && count($files) > 1) {
    // parallel: every test in its own child process (`--only NAME`), at most $jobs at a time; the slowest of the
    // previous run start first (<cache>/test-times-<target>.json), the output is printed in suite order
    $timesFile = (getenv('PHPN_CACHE') ?: (getenv('XDG_CACHE_HOME') ?: (getenv('HOME') ?: sys_get_temp_dir()) . '/.cache') . '/phpn')
        . "/test-times-$target.json";
    $prevTimes = json_decode((string)@file_get_contents($timesFile), true);
    $prevTimes = is_array($prevTimes) ? $prevTimes : [];
    $childArgs = ['--target', $target, '--web-async', $webAsync];
    if ($modes !== ['']) {
        $childArgs = array_merge($childArgs, ['--modes', implode(';', $modes)]);
    }
    if ($skipList) {
        $childArgs = array_merge($childArgs, ['--skip', implode(',', $skipList)]);
    }
    putenv("PHPN_TESTS_TMP=$tmp");
    $queue = $files;
    usort($queue, fn ($a, $b) => ($prevTimes[testName($b)] ?? PHP_INT_MAX) <=> ($prevTimes[testName($a)] ?? PHP_INT_MAX));
    // "phpn-test: serial" (a test that measures time): at the end, alone
    $serialQueue = array_values(array_filter($queue, fn ($f) => str_contains(file_get_contents($f, false, null, 0, 300), 'phpn-test: serial')));
    $queue = array_values(array_diff($queue, $serialQueue));
    $running = $done = [];
    $next = 0; // index of the next test to print
    while ($queue || $serialQueue || $running) {
        while (($queue && count($running) < $jobs) || (!$queue && !$running && $serialQueue)) {
            $f = $queue ? array_shift($queue) : array_shift($serialQueue);
            $name = testName($f);
            $log = "$tmp/$name.log";
            $proc = proc_open(array_merge([PHP_BINARY, __FILE__], $childArgs, ['--only', $name]),
                [0 => ['file', '/dev/null', 'r'], 1 => ['file', $log, 'w'], 2 => ['file', "$log.err", 'w']], $pipes);
            $running[$name] = ['proc' => $proc, 'log' => $log, 'start' => microtime(true)];
        }
        usleep(20000);
        foreach ($running as $name => $r) {
            $st = proc_get_status($r['proc']);
            if ($st['running']) {
                continue;
            }
            proc_close($r['proc']);
            $durations[$name] = microtime(true) - $r['start'];
            $out = (string)file_get_contents($r['log']);
            $err = trim((string)file_get_contents($r['log'] . '.err'));
            @unlink($r['log']);
            @unlink($r['log'] . '.err');
            if (preg_match('/\n?(\d+) passed, (\d+) failed(?:, (\d+) skipped)?\n*$/', $out, $m, PREG_OFFSET_CAPTURE)) {
                $pass += (int)$m[1][0];
                $fail += (int)$m[2][0];
                $skip += (int)($m[3][0] ?? 0);
                $out = substr($out, 0, $m[0][1]);
            } else {
                $out .= "FAIL $name (the test runner exited with code {$st['exitcode']})\n" . ($err !== '' ? "  $err\n" : '');
                $fail++;
            }
            $done[$name] = rtrim($out, "\n") . "\n";
            unset($running[$name]);
        }
        while ($next < count($files) && isset($done[$name = testName($files[$next])])) {
            echo $done[$name];
            unset($done[$name]);
            $next++;
        }
    }
    @mkdir(dirname($timesFile), 0777, true);
    @file_put_contents($timesFile, json_encode(array_map(fn ($t) => round($t, 1), array_merge($prevTimes, $durations)), JSON_PRETTY_PRINT));
    $files = [];
}
foreach ($files as $file) {
    $name = testName($file);
    $started = microtime(true);
    $uiScript = basename($file) === 'main.php' && is_file(dirname($file) . '/ui.txt') ? dirname($file) . '/ui.txt' : null;
    if ($filter !== '' && !($filter[0] === '^' ? preg_match("/$filter/", $name) : str_contains($name, $filter))) {
        continue;
    }
    if (in_array($name, $skipList, true)) {
        echo "skip $name (--skip)\n";
        $skip++;
        continue;
    }
    if ($target !== 'native' && str_contains(file_get_contents($file, false, null, 0, 200), 'phpn-test: native-only')) {
        echo "skip $name (native only)\n";
        $skip++;
        continue;
    }
    if ($target !== 'web' && str_contains(file_get_contents($file, false, null, 0, 200), 'phpn-test: web-only')) {
        echo "skip $name (WebAssembly only)\n";
        $skip++;
        continue;
    }
    if ($target === 'web' && str_contains(file_get_contents($file, false, null, 0, 200), 'phpn-test: no-web')) {
        echo "skip $name (not in WebAssembly)\n";
        $skip++;
        continue;
    }
    if ($target === 'web' && $webAsync !== 'jspi' && str_contains(file_get_contents($file, false, null, 0, 300), 'phpn-test: web-jspi-only')) {
        echo "skip $name (web: JSPI builds only)\n";
        $skip++;
        continue;
    }
    if ($testDb !== null && !str_contains(file_get_contents($file, false, null, 0, 300), 'phpn-test: db')) {
        continue; // --db: only the database tests
    }
    $dbDriver = $testDb !== null ? substr($testDb, 0, strpos($testDb, ':')) : '';
    $compileErr = false;
    if ($testDb !== null && is_file(__DIR__ . "/cases/$name.$dbDriver.expected")) {
        $expected = file(__DIR__ . "/cases/$name.$dbDriver.expected", FILE_IGNORE_NEW_LINES);
        $expCode = 0;
    } elseif ($target === 'native' && PHP_OS_FAMILY === 'Darwin' && is_file(__DIR__ . "/cases/$name.macos.expected")) {
        // macOS-specific UI conventions (e.g. ⌘ shortcuts in menus)
        $expected = file(__DIR__ . "/cases/$name.macos.expected", FILE_IGNORE_NEW_LINES);
        $expCode = 0;
    } elseif (is_file(__DIR__ . "/cases/$name.expected")) {
        // phpn-specific APIs (e.g. Phpn\Http) — the expected output is in a file
        $expected = file(__DIR__ . "/cases/$name.expected", FILE_IGNORE_NEW_LINES);
        $expCode = 0;
    } else {
        // "phpn-test: compile-error": PHP stops with a compile-time fatal error (shown on stdout here), phpn's build
        // must fail with the same message and line (compared as PHP shows it, exit code 255)
        $compileErr = str_contains(file_get_contents($file, false, null, 0, 300), 'phpn-test: compile-error');
        $withStderr = str_contains(file_get_contents($file, false, null, 0, 300), 'phpn-test: stderr');
        [$expected, $expCode, $refLimit] = runCapped('exec ' . escapeshellarg(phpnRefPhp()) . ' -d xdebug.mode=off -d display_errors='
            . ($compileErr ? '1 -d log_errors=0 -d fatal_error_backtraces=0 '
                : ($withStderr ? '0 -d log_errors=1 -d error_log= -d error_reporting=E_ALL ' : 'stderr '))
            . testIni($file) . escapeshellarg($file) . ($withStderr ? ' 2>&1' : ''), $maxOutput, $runTimeout);
        if ($refLimit !== null) {
            echo "FAIL $name (reference PHP: $refLimit; it was stopped)\n";
            $fail++;
            continue;
        }
    }
    $bin = "$tmp/$name$exe";
    $uiFlag = $uiScript !== null ? ' --ui headless' : '';
    // web: "phpn-test: web-release-opt" — built at the release level (a test whose limits depend on it, such as
    // the recursion depth that fits the C stack)
    $optEnv = $target === 'web' && str_contains(file_get_contents($file, false, null, 0, 300), 'phpn-test: web-release-opt')
        ? 'PHPN_WEB_APP_OPT= PHPN_WEB_LINK_OPT= ' : '';
    // web: "phpn-test: web-asyncify" — the ASYNCIFY build whatever --web-async says (a test of what JSPI cannot do)
    if ($target === 'web' && str_contains(file_get_contents($file, false, null, 0, 400), 'phpn-test: web-asyncify')) {
        $optEnv .= 'PHPN_WEB_ASYNC=asyncify ';
    }
    exec($optEnv . PHP_BINARY . ' ' . escapeshellarg("$root/bin/phpn") . ' build ' . testIni($file) . escapeshellarg($file) . $targetFlag . $uiFlag . ' -o ' . escapeshellarg($bin) . ' 2>&1', $buildOut, $buildCode);
    if ($compileErr) {
        // phpn's "error: msg" + "--> file:line", as PHP's display_errors shows a compile-time fatal error
        $actual = [];
        if ($buildCode !== 0 && preg_match('/^error: (.*)$/m', implode("\n", $buildOut), $em)
            && preg_match('/^\s*--> (.*?):(\d+)(?::\d+)?$/m', implode("\n", $buildOut), $lm)) {
            $actual = ['', "Fatal error: {$em[1]} in {$lm[1]} on line {$lm[2]}"];
        }
        $actCode = $buildCode !== 0 ? 255 : 0;
        if ($expected === $actual && $expCode === $actCode) {
            echo "ok   $name\n";
            $pass++;
        } else {
            echo "FAIL $name (compile error: php=$expCode phpn=$buildCode)\n  -" . implode("\n  -", $expected) . "\n  +"
                . implode("\n  +", $actual ?: $buildOut) . "\n";
            $fail++;
        }
        $expected = $actual = $buildOut = [];
        continue;
    }
    if ($buildCode !== 0) {
        echo "FAIL $name (build)\n  " . implode("\n  ", $buildOut) . "\n";
        $fail++;
        $expected = $buildOut = [];
        continue;
    }
    foreach ($modes as $mode) {
        $label = count($modes) > 1 ? "$name [$mode]" : $name;
        // (the variable set for this run of tests/run.php, as CI's `PHPN_GC_STRESS=5 php tests/run.php`, counts too:
        // the programs inherit it)
        if (preg_match('/phpn-test: skip-mode (\w+)/', file_get_contents($file, false, null, 0, 600), $sm)
            && (preg_match('/(^|\s)' . preg_quote($sm[1], '/') . '=/', $mode) || (getenv($sm[1]) ?: '') !== '')) {
            echo "skip $label (skip-mode {$sm[1]})\n";
            $skip++;
            continue;
        }
        $env = $uiScript !== null ? 'PHPN_UI_SCRIPT=' . escapeshellarg($uiScript) . ' ' : '';
        foreach (preg_split('/\s+/', $mode, -1, PREG_SPLIT_NO_EMPTY) as $kv) { // KEY=value, as given
            [$k, $v] = explode('=', $kv, 2) + [1 => ''];
            $env .= $k . '=' . escapeshellarg($v) . ' ';
        }
        $cd = basename($file) === 'test.php' || $uiScript !== null ? 'cd ' . escapeshellarg(dirname($file)) . ' && ' : '';
        $devScript = $uiScript !== null && is_file(dirname($file) . '/dev.txt') ? dirname($file) . '/dev.txt' : null;
        if ($devScript !== null) {
            // hot reload: the first run saves the state, the second (dev.txt) restores it
            $state = "$tmp/$name.state.json";
            @unlink($state);
            $env .= 'PHPN_DEV_STATE=' . escapeshellarg($state) . ' ';
        }
        if ($testDb !== null) {
            resetTestDb($testDb);
            $env .= 'PHPN_TEST_DB=' . escapeshellarg($testDb) . ' ';
        }
        $server = null;
        if (preg_match('/phpn-test: phpn-server (\S+)/', file_get_contents($file, false, null, 0, 200), $sm)) {
            // the test talks to a server compiled with phpn (same target; PORT in its environment, run in the test's folder)
            $srvBin = "$tmp/$name.server$exe";
            $srvCode = 0;
            if (!is_file($srvBin)) { // built once, run once per mode
                exec(PHP_BINARY . ' ' . escapeshellarg("$root/bin/phpn") . ' build ' . escapeshellarg(dirname($file) . '/' . $sm[1]) . $targetFlag
                    . ' -o ' . escapeshellarg($srvBin) . ' 2>&1', $srvOut, $srvCode);
            }
            if ($srvCode !== 0) {
                echo "FAIL $label (server build)\n  " . implode("\n  ", $srvOut) . "\n";
                $fail++;
                $srvOut = [];
                continue;
            }
            $srvRunner = match ($target) { 'windows-x64' => ['wine'], 'android-arm64' => ['qemu-aarch64-static'], 'web' => [getenv('PHPN_TEST_NODE') ?: 'node', '--liftoff-only'], default => [] };
            $server = startServer(dirname($file) . '/' . $sm[1], "$tmp/$name", $srvBin, $srvRunner);
            $env .= 'PHPN_TEST_SERVER=' . escapeshellarg($server['url']) . ' PHPN_TEST_PORT=' . $server['port'] .
                ' PHPN_TEST_CONTROL=' . escapeshellarg($server['control']) . ' ';
        } elseif (preg_match('/phpn-test: server (\S+)/', file_get_contents($file, false, null, 0, 200), $sm)) {
            // the test talks to a real server (real PHP, on a free port): php -S for *router.php, else php script.php <port>
            $server = startServer(dirname($file) . '/' . $sm[1], "$tmp/$name");
            $env .= 'PHPN_TEST_SERVER=' . escapeshellarg($server['url']) . ' PHPN_TEST_PORT=' . $server['port'] .
                ' PHPN_TEST_CONTROL=' . escapeshellarg($server['control']) . ' ';
        }
        // web: "phpn-test: web-node-flags X" — node flags for this test (e.g. --stack-size=4000: a deeper JavaScript
        // engine stack than a browser's, for a test that recurses deeper than ~8000 PHP calls)
        $testRunner = $runner;
        if ($target === 'web' && preg_match('/phpn-test: web-node-flags ([^\r\n]+)/', file_get_contents($file, false, null, 0, 400), $nm)) {
            $testRunner .= trim($nm[1]) . ' ';
        }
        // web: "phpn-test: web-env K=V ..." — environment of the run (e.g. PHPN_WEB_STACK_PROBE=0)
        if ($target === 'web' && preg_match('/phpn-test: web-env ((?:\w+=\S*[ \t]*)+)/', file_get_contents($file, false, null, 0, 400), $em)) {
            foreach (preg_split('/\s+/', trim($em[1])) as $kv) {
                [$k, $v] = explode('=', $kv, 2);
                $testRunner = "$k=" . escapeshellarg($v) . ' ' . $testRunner;
            }
        }
        $stderrRedir = str_contains(file_get_contents($file, false, null, 0, 300), 'phpn-test: stderr') ? ' 2>&1' : '';
        [$actual, $actCode, $limit] = runCapped($cd . 'exec env ' . $env . $testRunner . escapeshellarg($bin) . $stderrRedir, $maxOutput, $runTimeout);
        if ($server !== null) {
            stopServer($server);
        }
        if ($devScript !== null && $actCode === 0) {
            $env2 = str_replace('PHPN_UI_SCRIPT=' . escapeshellarg($uiScript), 'PHPN_UI_SCRIPT=' . escapeshellarg($devScript), $env);
            [$more, $actCode, $limit] = runCapped($cd . 'exec env ' . $env2 . $runner . escapeshellarg($bin), $maxOutput, $runTimeout);
            $actual = array_merge($actual, ['--- reload ---'], $more);
        }
        if ($limit !== null) {
            echo "FAIL $label ($limit; the program was stopped)\n";
            $fail++;
        } elseif ($expected === $actual && $expCode === $actCode) {
            echo "ok   $label\n";
            $pass++;
        } else {
            echo "FAIL $label (exit: php=$expCode phpn=$actCode)\n";
            file_put_contents("$tmp/$name.expected", implode("\n", $expected) . "\n");
            file_put_contents("$tmp/$name.actual", implode("\n", $actual) . "\n");
            passthru('diff ' . escapeshellarg("$tmp/$name.expected") . ' ' . escapeshellarg("$tmp/$name.actual") . ' | head -20');
            $fail++;
        }
        $actual = [];
    }
    $expected = $actual = $buildOut = [];
    $durations[$name] = microtime(true) - $started;
}
if ($times && $durations) {
    arsort($durations);
    echo "\nslowest:\n";
    foreach (array_slice($durations, 0, 15, true) as $name => $sec) {
        printf("  %6.1f s  %s\n", $sec, $name);
    }
}
if ($browser && $target === 'web' && $only === null) {
    // the deep fiber tests in headless Chromium, with JSPI and with ASYNCIFY
    echo "\n";
    passthru(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/web-browser.php'), $browserCode);
    if ($browserCode !== 0) {
        $fail++;
    }
}
echo "\n$pass passed, $fail failed" . ($skip ? ", $skip skipped" : '') . "\n";
exit($fail ? 1 : 0);
