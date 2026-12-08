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
 *   php tests/run.php --skip 26_pdo_pg_mysql        # comma-separated list
 *   php tests/run.php --modes 'PHPN_GC=stw;PHPN_GC=generational PHPN_GC_STRESS=5'
 *                                                   # every test built once, run once per mode (environment assignments)
 *   php tests/run.php --shard 2/4                   # every 4th test starting at the 2nd (to split long runs)
 *   php tests/run.php --db pgsql                    # the ORM tests ("phpn-test: db") on PostgreSQL
 *   php tests/run.php --db mysql                    # ... on MySQL / MariaDB
 *   php tests/run.php --db 'pgsql:host=…;dbname=…;user=…;password=…'   # another server (the database is emptied!)
 * Servers: "phpn-test: server X" starts X (in the test's folder) with real PHP — php -S for *router.php, else php X <port>;
 * "phpn-test: phpn-server X" builds X with phpn for the same target and runs it (PORT=<port>). The test gets
 * PHPN_TEST_SERVER (its URL), PHPN_TEST_PORT and PHPN_TEST_CONTROL (tests/serve.php).
 * With --db, every test marked "phpn-test: db" runs with PHPN_TEST_DB set to the DSN on an emptied database and is
 * compared against <name>.<driver>.expected when that file exists, otherwise against <name>.expected
 * (on a macOS host, native target: <name>.macos.expected first when it exists).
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
$filter = $args[0] ?? '';
$runner = match ($target) {
    'android-arm64' => 'qemu-aarch64-static ',
    'android-x86_64' => '', // static bionic binaries run directly on x86_64 Linux
    'windows-x64' => 'WINEDEBUG=-all wine ',
    'web' => 'node ',
    default => '',
};
$exe = match ($target) { 'windows-x64' => '.exe', 'web' => '.js', default => '' };
if ($target === 'web') {
    putenv('PHPN_WEB_NODE=1'); // node with direct access to the host file system (NODERAWFS)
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

$tmp = sys_get_temp_dir() . '/phpn-tests-' . getmypid();
@mkdir($tmp);

$pass = $fail = $skip = 0;
if ($filter === '' && ($shard === null || $shard[0] === 1)) { // a full run, or the first shard of one
    foreach (lintRandomness(__DIR__ . '/cases') as $msg) {
        echo "FAIL lint: $msg\n";
        $fail++;
    }
}
if ($shard !== null) {
    $files = array_values(array_filter($files, fn ($k) => $k % $shard[1] === $shard[0] - 1, ARRAY_FILTER_USE_KEY));
}
foreach ($files as $file) {
    $name = testName($file);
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
    if ($target === 'web' && str_contains(file_get_contents($file, false, null, 0, 200), 'phpn-test: no-web')) {
        echo "skip $name (not in WebAssembly)\n";
        $skip++;
        continue;
    }
    if ($testDb !== null && !str_contains(file_get_contents($file, false, null, 0, 300), 'phpn-test: db')) {
        continue; // --db: only the database tests
    }
    $dbDriver = $testDb !== null ? substr($testDb, 0, strpos($testDb, ':')) : '';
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
        exec(escapeshellarg(phpnRefPhp()) . ' -d xdebug.mode=off -d display_errors=stderr '. escapeshellarg($file) . ' 2>/dev/null', $expected, $expCode);
    }
    $bin = "$tmp/$name$exe";
    $uiFlag = $uiScript !== null ? ' --ui headless' : '';
    exec(PHP_BINARY . ' ' . escapeshellarg("$root/bin/phpn") . ' build ' . escapeshellarg($file) . $targetFlag . $uiFlag . ' -o ' . escapeshellarg($bin) . ' 2>&1', $buildOut, $buildCode);
    if ($buildCode !== 0) {
        echo "FAIL $name (build)\n  " . implode("\n  ", $buildOut) . "\n";
        $fail++;
        $expected = $buildOut = [];
        continue;
    }
    foreach ($modes as $mode) {
        $label = count($modes) > 1 ? "$name [$mode]" : $name;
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
            exec(PHP_BINARY . ' ' . escapeshellarg("$root/bin/phpn") . ' build ' . escapeshellarg(dirname($file) . '/' . $sm[1]) . $targetFlag
                . ' -o ' . escapeshellarg($srvBin) . ' 2>&1', $srvOut, $srvCode);
            if ($srvCode !== 0) {
                echo "FAIL $label (server build)\n  " . implode("\n  ", $srvOut) . "\n";
                $fail++;
                $srvOut = [];
                continue;
            }
            $srvRunner = match ($target) { 'windows-x64' => ['wine'], 'android-arm64' => ['qemu-aarch64-static'], 'web' => ['node'], default => [] };
            $server = startServer(dirname($file) . '/' . $sm[1], "$tmp/$name", $srvBin, $srvRunner);
            $env .= 'PHPN_TEST_SERVER=' . escapeshellarg($server['url']) . ' PHPN_TEST_PORT=' . $server['port'] .
                ' PHPN_TEST_CONTROL=' . escapeshellarg($server['control']) . ' ';
        } elseif (preg_match('/phpn-test: server (\S+)/', file_get_contents($file, false, null, 0, 200), $sm)) {
            // the test talks to a real server (real PHP, on a free port): php -S for *router.php, else php script.php <port>
            $server = startServer(dirname($file) . '/' . $sm[1], "$tmp/$name");
            $env .= 'PHPN_TEST_SERVER=' . escapeshellarg($server['url']) . ' PHPN_TEST_PORT=' . $server['port'] .
                ' PHPN_TEST_CONTROL=' . escapeshellarg($server['control']) . ' ';
        }
        exec($cd . $env . $runner . escapeshellarg($bin) . ' 2>/dev/null', $actual, $actCode);
        if ($server !== null) {
            stopServer($server);
        }
        if ($devScript !== null && $actCode === 0) {
            $env2 = str_replace('PHPN_UI_SCRIPT=' . escapeshellarg($uiScript), 'PHPN_UI_SCRIPT=' . escapeshellarg($devScript), $env);
            $actual[] = '--- reload ---';
            exec($cd . $env2 . $runner . escapeshellarg($bin) . ' 2>/dev/null', $actual, $actCode);
        }
        if ($expected === $actual && $expCode === $actCode) {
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
}
echo "\n$pass passed, $fail failed" . ($skip ? ", $skip skipped" : '') . "\n";
exit($fail ? 1 : 0);
