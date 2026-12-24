<?php

declare(strict_types=1);

/**
 * Runs PHP's own .phpt tests (from a php-src checkout) with phpn and reports how many pass.
 *
 *   php tools/phpt.php --src ~/php-src Zend/tests tests/lang ext/standard/tests/array
 *   php tools/phpt.php --src ~/php-src -j 8 --json out.json Zend/tests
 *   php tools/phpt.php --src ~/php-src --filter '^Zend/tests/closures/' Zend/tests
 *   php tools/phpt.php --src ~/php-src -v Zend/tests/foo.phpt       # show the diff of each failure
 *   php tools/phpt.php --report out.json [--group] [--dirs]         # print a saved run again
 *
 * Paths are relative to --src (or $PHPN_PHP_SRC). Each test: the --SKIPIF-- section runs with the reference PHP
 * (tests/refphp.php) and a "skip" result skips the test; tests that need a section, an extension or an ini setting
 * phpn cannot provide are skipped too. The --FILE-- section is written next to the .phpt (as run-tests.php does,
 * so relative includes work), compiled with phpn, run with a timeout and compared with --EXPECT-- / --EXPECTF-- /
 * --EXPECTREGEX-- exactly the way run-tests.php compares. The binary runs with PHPN_DISPLAY_ERRORS=1 (warnings and
 * fatal errors on stdout, formatted like PHP's display_errors=1); a compile error of phpn is shown the way PHP shows
 * a compile-time fatal error ("Fatal error: <message> in <file> on line <n>").
 * The reference PHP runs every test as well (with run-tests.php's ini settings): "ref" counts the tests it passes,
 * so the phpn rate can be read against what PHP 8.6 itself passes with this checkout.
 * Limits: a program (phpn's or the reference PHP's) that runs past --timeout (10 s), writes more than --max-output
 * bytes to stdout/stderr (16 MB, $PHPN_PHPT_MAX_OUTPUT) or a file larger than --max-file (256 MB, $PHPN_PHPT_MAX_FILE)
 * is killed, and the test fails with "timeout" / "output limit". The temporary directory goes when the run ends.
 * Never run against a php-src checkout you do not trust: its test files are executed.
 */

require __DIR__ . '/../tests/refphp.php';

const RUN_TESTS_INI = [
    'output_handler' => '', 'open_basedir' => '', 'disable_functions' => '', 'output_buffering' => 'Off',
    'error_reporting' => '32767', 'fatal_error_backtraces' => 'Off', 'display_errors' => '1', 'display_startup_errors' => '1',
    'error_include_args' => '0', 'log_errors' => '0', 'html_errors' => '0', 'report_zend_debug' => '0', 'docref_root' => '',
    'docref_ext' => '.html', 'error_prepend_string' => '', 'error_append_string' => '', 'auto_prepend_file' => '',
    'auto_append_file' => '', 'ignore_repeated_errors' => '0', 'precision' => '14', 'serialize_precision' => '-1',
    'memory_limit' => '128M', 'zend.assertions' => '1', 'zend.exception_ignore_args' => '0',
    'zend.exception_string_param_max_len' => '15', 'short_open_tag' => '0', 'date.timezone' => 'UTC',
];

/** ini settings a test may set: those phpn honours (set with ini_set() before the test's code) */
const INI_HONOURED = ['precision', 'serialize_precision', 'error_reporting', 'display_errors', 'date.timezone', 'memory_limit',
    'internal_encoding', 'mbstring.language', 'mbstring.substitute_character', 'mbstring.detect_order', 'mbstring.strict_detection'];
/** ini settings the build takes (phpn build -d name=value, Driver::$ini) */
const INI_BUILD = ['zend.assertions', 'zend.exception_ignore_args', 'zend.exception_string_param_max_len', 'fatal_error_backtraces'];
/** ini settings that make no difference to a phpn binary (or are already phpn's behaviour) */
const INI_IGNORED = [
    'html_errors', 'log_errors', 'output_handler', 'open_basedir', 'docref_root', 'docref_ext', 'report_memleaks',
    'display_startup_errors', 'track_errors', 'zend.enable_gc', 'opcache.*',
    'error_log', 'max_execution_time', 'report_zend_debug',
    'error_include_args', 'xdebug.*', 'pcre.jit', 'session.*', 'zend.signal_check',
    'allow_url_fopen', 'default_charset', 'user_agent', 'auto_detect_line_endings', 'zend.max_allowed_stack_size',
    'zend.reserved_stack_size',
];
/** extensions (as in --EXTENSIONS-- and extension_loaded()) phpn provides */
const PHPN_EXTENSIONS = [
    'core', 'standard', 'date', 'pcre', 'json', 'spl', 'ctype', 'mbstring', 'random', 'reflection', 'bcmath', 'hash',
    'intl', 'uri', 'filter', 'pdo', 'pdo_sqlite', 'sqlite3', 'calendar', 'iconv', 'tokenizer', 'zlib', 'posix',
    'pcntl', 'sockets', 'curl', 'openssl',
];
/** sections that need a SAPI or a debugger phpn has no counterpart for */
const UNSUPPORTED_SECTIONS = [
    'CGI', 'GET', 'POST', 'POST_RAW', 'PUT', 'COOKIE', 'GZIP_POST', 'DEFLATE_POST', 'EXPECTHEADERS', 'PHPDBG',
    'REDIRECTTEST', 'HEADERS', 'EXPECT_EXTERNAL', 'EXPECTF_EXTERNAL', 'EXPECTREGEX_EXTERNAL',
];

$args = array_slice($argv, 1);
$opt = ['j' => max(1, (int)(trim((string)@shell_exec('nproc')) ?: 4)), 'src' => getenv('PHPN_PHP_SRC') ?: '',
    'json' => null, 'filter' => null, 'v' => false, 'timeout' => 10, 'report' => null, 'group' => false, 'ref' => true,
    'one' => null, 'tmp' => null, 'O' => '-O1', 'failures' => true, 'resume' => false,
    'max-output' => (int)(getenv('PHPN_PHPT_MAX_OUTPUT') ?: 16 << 20), 'max-file' => (int)(getenv('PHPN_PHPT_MAX_FILE') ?: 256 << 20)];
$paths = [];
while ($args) {
    $a = array_shift($args);
    match ($a) {
        '-j' => $opt['j'] = (int)array_shift($args),
        '--src' => $opt['src'] = array_shift($args),
        '--json' => $opt['json'] = array_shift($args),
        '--filter' => $opt['filter'] = array_shift($args),
        '--timeout' => $opt['timeout'] = (int)array_shift($args),
        '--max-output' => $opt['max-output'] = (int)array_shift($args),
        '--max-file' => $opt['max-file'] = (int)array_shift($args),
        '--report' => $opt['report'] = array_shift($args),
        '--group' => $opt['group'] = true,
        '--no-ref' => $opt['ref'] = false,
        '--no-failures' => $opt['failures'] = false,
        '--one' => $opt['one'] = array_shift($args),
        '--resume' => $opt['resume'] = true,
        '--tmp' => $opt['tmp'] = array_shift($args),
        '-v' => $opt['v'] = true,
        default => preg_match('/^-O[0-3]$/', $a) ? $opt['O'] = $a : ($a[0] === '-' ? usage("unknown option $a") : $paths[] = $a),
    };
}

// a test program's output (stdout + stderr) and the files it writes are capped: past either it is killed and fails
define('MAX_OUTPUT', max(1024, $opt['max-output']));
define('MAX_FILE', max(1 << 20, $opt['max-file']));

function usage(string $msg): never
{
    fwrite(STDERR, "$msg\nusage: php tools/phpt.php --src <php-src> [-j N] [--json out.json] [--filter re] [-v] [--no-ref]\n"
        . "         [--timeout S] [--max-output BYTES] [--max-file BYTES] <dirs or .phpt files>\n"
        . "       php tools/phpt.php --report out.json [--group]\n");
    exit(2);
}

if ($opt['one'] !== null) { // worker: one test, the result as JSON on stdout
    echo json_encode(runOne($opt['one'], $opt), JSON_INVALID_UTF8_SUBSTITUTE), "\n";
    exit(0);
}
if ($opt['report'] !== null) {
    $results = json_decode(file_get_contents($opt['report']), true);
    report($results, $opt);
    exit(0);
}
if ($opt['src'] === '' || !is_dir($opt['src']) || !$paths) {
    usage('--src <php-src checkout> and at least one test directory or file are required');
}
$opt['src'] = rtrim(realpath($opt['src']), '/');

$files = [];
foreach ($paths as $p) {
    $abs = str_starts_with($p, '/') ? $p : $opt['src'] . '/' . $p;
    if (is_file($abs)) {
        $files[] = realpath($abs);
        continue;
    }
    if (!is_dir($abs)) {
        usage("no such test directory: $p");
    }
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($abs, FilesystemIterator::SKIP_DOTS));
    foreach ($it as $f) {
        if (str_ends_with($f->getFilename(), '.phpt')) {
            $files[] = $f->getPathname();
        }
    }
}
$files = array_values(array_unique($files));
sort($files);
if ($opt['filter'] !== null) {
    $files = array_values(array_filter($files, fn ($f) => preg_match('~' . $opt['filter'] . '~', relName($f, $opt['src']))));
}

$tmp = $opt['tmp'] ?? sys_get_temp_dir() . '/phpn-phpt-' . getmypid();
@mkdir($tmp, 0777, true);
// the binaries and the workers' results go when the run ends, also on Ctrl-C / kill (a --tmp given stays)
$running = [];
register_shutdown_function(function () use ($tmp, $opt, &$running): void {
    foreach ($running as $r) {
        if (is_resource($r['p'])) {
            proc_terminate($r['p'], 9);
        }
    }
    if ($opt['tmp'] === null) {
        removeTree($tmp);
    }
});
if (function_exists('pcntl_async_signals')) {
    pcntl_async_signals(true);
    foreach ([SIGINT, SIGTERM, SIGHUP] as $sig) {
        pcntl_signal($sig, fn () => exit(130));
    }
}
$results = [];
// --json: every result is also appended to <json>.partial as it comes in; --resume skips the tests already there
$partial = $opt['json'] !== null ? $opt['json'] . '.partial' : null;
if ($partial !== null && $opt['resume'] && is_file($partial)) {
    foreach (file($partial, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $l) {
        if (is_array($r = json_decode($l, true))) {
            $results[$r['file']] = $r;
        }
    }
    $files = array_values(array_filter($files, fn ($f) => !isset($results[relName($f, $opt['src'])])));
} elseif ($partial !== null) {
    @unlink($partial);
}
$results = array_values($results);
$queue = $files;
$total = count($files);
$done = 0;
$start = microtime(true);
while ($queue || $running) {
    while ($queue && count($running) < $opt['j']) {
        $f = array_shift($queue);
        $cmd = [PHP_BINARY, __FILE__, '--one', $f, '--src', $opt['src'], '--tmp', $tmp, '--timeout', (string)$opt['timeout'], $opt['O'],
            '--max-output', (string)MAX_OUTPUT, '--max-file', (string)MAX_FILE];
        if (!$opt['ref']) {
            $cmd[] = '--no-ref';
        }
        $out = tempnam($tmp, 'res');
        $p = proc_open($cmd, [0 => ['file', '/dev/null', 'r'], 1 => ['file', $out, 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
        $running[] = ['p' => $p, 'f' => $f, 'out' => $out, 't' => microtime(true)];
    }
    usleep(20000);
    foreach ($running as $k => $r) {
        $st = proc_get_status($r['p']);
        if ($st['running'] && microtime(true) - $r['t'] < 600) {
            continue;
        }
        if ($st['running']) {
            proc_terminate($r['p'], 9);
        }
        proc_close($r['p']);
        $res = json_decode((string)file_get_contents($r['out']), true);
        @unlink($r['out']);
        $res ??= ['status' => 'FAIL', 'reason' => 'runner crashed'];
        $res['diff'] ??= '';
        $res['file'] = relName($r['f'], $opt['src']);
        $results[] = $res;
        if ($partial !== null) {
            file_put_contents($partial, json_encode($res, JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_SLASHES) . "\n", FILE_APPEND);
        }
        unset($running[$k]);
        $done++;
        if ($opt['v'] && $res['status'] === 'FAIL') {
            echo "FAIL {$res['file']}: {$res['reason']}\n{$res['diff']}\n";
        }
        if (stream_isatty(STDERR)) {
            fprintf(STDERR, "\r%d/%d  %.0fs ", $done, $total, microtime(true) - $start);
        }
    }
}
if (stream_isatty(STDERR)) {
    fwrite(STDERR, "\n");
}
usort($results, fn ($a, $b) => strcmp($a['file'], $b['file']));
if ($opt['json'] !== null) {
    file_put_contents($opt['json'], json_encode($results, JSON_PRETTY_PRINT | JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_SLASHES));
    @unlink($partial);
}
report($results, $opt);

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

function relName(string $f, string $src): string
{
    return str_starts_with($f, $src . '/') ? substr($f, strlen($src) + 1) : $f;
}

/** the group a test is counted in: Zend/tests/<sub>, tests/lang, ext/standard/tests/<sub> */
function groupOf(string $file): string
{
    $d = dirname($file);
    if (preg_match('~^(Zend/tests|ext/\w+/tests)/[^/]+~', $d, $m)) {
        return $m[0];
    }
    return preg_match('~^(Zend/tests|ext/\w+/tests|tests/\w+)~', $d, $m) ? $m[0] : $d;
}

function report(array $results, array $opt): void
{
    $by = [];
    foreach ($results as $r) {
        $g = groupOf($r['file']);
        $by[$g] ??= ['PASS' => 0, 'FAIL' => 0, 'SKIP' => 0, 'ref' => 0, 'both' => 0];
        $by[$g][$r['status']]++;
        if ($r['status'] !== 'SKIP' && ($r['ref'] ?? false)) {
            $by[$g]['ref']++;
            $by[$g]['both'] += $r['status'] === 'PASS' ? 1 : 0;
        }
    }
    ksort($by);
    $fmt = "%-46s %6s %6s %6s %7s %6s %7s\n";
    printf($fmt, 'directory', 'pass', 'fail', 'skip', 'rate', 'ref', 'of-ref');
    $sum = ['PASS' => 0, 'FAIL' => 0, 'SKIP' => 0, 'ref' => 0, 'both' => 0];
    $line = function (string $name, array $c) use ($fmt): void {
        $run = $c['PASS'] + $c['FAIL'];
        printf($fmt, $name, $c['PASS'], $c['FAIL'], $c['SKIP'], $run ? sprintf('%.1f%%', 100 * $c['PASS'] / $run) : '-',
            $c['ref'], $c['ref'] ? sprintf('%.1f%%', 100 * $c['both'] / $c['ref']) : '-');
    };
    foreach ($by as $g => $c) {
        $line($g, $c);
        foreach ($c as $k => $v) {
            $sum[$k] += $v;
        }
    }
    $line('total', $sum);
    if ($opt['group']) {
        $groups = [];
        foreach ($results as $r) {
            if ($r['status'] === 'FAIL') {
                $groups[failureKey($r)][] = $r['file'];
            }
        }
        uasort($groups, fn ($a, $b) => count($b) <=> count($a));
        echo "\nfailure causes (most common first):\n";
        foreach ($groups as $k => $fs) {
            printf("%5d  %s\n       e.g. %s\n", count($fs), $k, implode(' ', array_slice($fs, 0, 3)));
        }
    } elseif ($opt['failures']) {
        echo "\nfailures:\n";
        foreach ($results as $r) {
            if ($r['status'] === 'FAIL') {
                echo "  {$r['file']}: {$r['reason']}\n";
            }
        }
    }
}

/** a short key that groups failures with the same cause: the reason, else the first differing output line */
function failureKey(array $r): string
{
    if ($r['reason'] !== 'output differs') {
        return preg_replace(['~/\S+~', '/\d+/', '/"[^"]*"/', "/'[^']*'/"], ['<path>', 'N', '"…"', "'…'"], $r['reason']);
    }
    $got = (string)($r['first'] ?? '');
    $got = preg_replace(['~ in /\S+ on line \d+~', '~/\S+~', '/\d+/'], [' in %s on line %d', '<path>', 'N'], $got);
    return 'got: ' . mb_strimwidth($got, 0, 140, '…');
}

/** parses a .phpt file into its sections */
function parsePhpt(string $file): ?array
{
    $sections = [];
    $cur = null;
    foreach (preg_split('/(?<=\n)/', file_get_contents($file)) as $line) {
        if (preg_match('/^--([_A-Z]+)--\r?\n?$/', $line, $m)) {
            $cur = $m[1];
            $sections[$cur] = '';
            continue;
        }
        if ($cur !== null) {
            $sections[$cur] .= $line;
        }
    }
    if (isset($sections['FILEEOF'])) {
        $sections['FILE'] = preg_replace("/[\r\n]+$/", '', $sections['FILEEOF']);
    }
    foreach (['FILE', 'EXPECT', 'EXPECTF', 'EXPECTREGEX'] as $k) {
        if (isset($sections[$k . '_EXTERNAL'])) {
            $f = dirname($file) . '/' . trim(str_replace('..', '', $sections[$k . '_EXTERNAL']));
            if (!is_file($f)) {
                return null;
            }
            $sections[$k] = file_get_contents($f);
            unset($sections[$k . '_EXTERNAL']);
        }
    }
    return isset($sections['FILE']) ? $sections : null;
}

/** "key=value" lines of an --INI-- section */
function parseIni(string $s): array
{
    $ini = [];
    foreach (preg_split('/\r?\n/', $s) as $l) {
        if (trim($l) === '' || $l[0] === ';' || !str_contains($l, '=')) {
            continue;
        }
        [$k, $v] = explode('=', $l, 2);
        $ini[trim($k)] = trim(trim($v), '"');
    }
    return $ini;
}

function iniIgnored(string $k): bool
{
    foreach (INI_IGNORED as $p) {
        if ($p === $k || (str_ends_with($p, '*') && str_starts_with($k, substr($p, 0, -1)))) {
            return true;
        }
    }
    return false;
}

/**
 * Runs a command with a timeout; stdout and stderr together (as run-tests.php captures them), at most MAX_OUTPUT
 * bytes of it: past the limit or the timeout the program is killed. On Linux and macOS it also runs under
 * `ulimit -f` (MAX_FILE), so a runaway program cannot fill the disk with a file either (it gets SIGXFSZ).
 * @return array{0: string, 1: int, 2: ?string, 3: int} output, exit code, why it was stopped (null: it was not), signal
 */
function runCmd(array $cmd, string $cwd, ?string $stdin, array $env, int $timeout): array
{
    if (PHP_OS_FAMILY !== 'Windows' && is_executable('/bin/sh')) {
        // 512-byte blocks (POSIX; bash counts 1024-byte ones, a looser limit)
        $cmd = ['/bin/sh', '-c', 'ulimit -f ' . max(1, intdiv(MAX_FILE, 512)) . ' 2>/dev/null; exec "$@"', 'sh', ...$cmd];
    }
    $p = proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['redirect', 1]], $pipes, $cwd, $env);
    if (!$p) {
        return ['', -1, 'could not start', 0];
    }
    if ($stdin !== null) {
        fwrite($pipes[0], $stdin);
    }
    fclose($pipes[0]);
    stream_set_blocking($pipes[1], false);
    $out = '';
    $t0 = microtime(true);
    $stopped = null;
    while (true) {
        $r = [$pipes[1]];
        $w = $e = null;
        if (@stream_select($r, $w, $e, 0, 100000)) {
            $chunk = fread($pipes[1], 65536);
            if (($chunk === '' || $chunk === false) && feof($pipes[1])) {
                break;
            }
            $out .= $chunk;
            if (strlen($out) > MAX_OUTPUT) {
                $stopped = 'output limit (more than ' . MAX_OUTPUT . ' bytes)';
                $out = substr($out, 0, MAX_OUTPUT);
                break;
            }
        }
        if (feof($pipes[1])) {
            break;
        }
        if (microtime(true) - $t0 > $timeout) {
            $stopped = "timeout ({$timeout} s)";
            break;
        }
    }
    if ($stopped !== null) {
        proc_terminate($p, 9);
    }
    fclose($pipes[1]);
    $signal = 0;
    for ($i = 0; $i < 200; $i++) { // the exit status (a signal is a crash; exit codes are the program's own)
        $st = proc_get_status($p);
        if (!$st['running']) {
            $code = $st['exitcode'];
            $signal = $st['signaled'] ? $st['termsig'] : 0;
            break;
        }
        usleep(10000);
    }
    $c = proc_close($p);
    if ($stopped === null && $signal === 25) { // SIGXFSZ: a file grew past MAX_FILE
        $stopped = 'output limit (a file of more than ' . MAX_FILE . ' bytes)';
    }
    return [$out, $code ?? $c, $stopped, $signal];
}

function refArgs(array $ini): array
{
    $a = ['-n'];
    foreach ($ini as $k => $v) {
        $a[] = '-d';
        $a[] = "$k=$v";
    }
    return $a;
}

/** run-tests.php's comparison */
function matches(array $t, string $out): bool
{
    $output = preg_replace("/\r\n/", "\n", trim($out));
    if (isset($t['EXPECTF']) || isset($t['EXPECTREGEX'])) {
        $wanted = preg_replace('/\r\n/', "\n", trim($t['EXPECTF'] ?? $t['EXPECTREGEX']));
        $re = isset($t['EXPECTF']) ? expectfToRegex($wanted) : $wanted;
        return (bool)@preg_match('/^' . $re . '$/s', $output);
    }
    return $output === preg_replace('/\r\n/', "\n", trim($t['EXPECT'] ?? ''));
}

function expectfToRegex(string $wanted): string
{
    $temp = '';
    $start = 0;
    $len = strlen($wanted);
    while ($start < $len) {
        $s = strpos($wanted, '%r', $start);
        if ($s !== false) {
            $e = strpos($wanted, '%r', $s + 2);
            if ($e === false) {
                $e = $s = $len;
            }
        } else {
            $s = $e = $len;
        }
        $temp .= preg_quote(substr($wanted, $start, $s - $start), '/');
        if ($e > $s) {
            $temp .= '(' . substr($wanted, $s + 2, $e - $s - 2) . ')';
        }
        $start = $e + 2;
    }
    return strtr($temp, [
        '%e' => preg_quote(DIRECTORY_SEPARATOR, '/'), '%s' => '[^\r\n]+', '%S' => '[^\r\n]*', '%a' => '.+?', '%A' => '.*?',
        '%w' => '\s*', '%i' => '[+-]?\d+', '%d' => '\d+', '%x' => '[0-9a-fA-F]+',
        '%f' => '[+-]?(?:\d+|(?=\.\d))(?:\.\d+)?(?:[Ee][+-]?\d+)?', '%c' => '.', '%0' => '\x00',
    ]);
}

/** the first line where the output and the expectation part (for grouping and -v) */
function firstDiff(array $t, string $out): array
{
    $got = explode("\n", preg_replace("/\r\n/", "\n", trim($out)));
    $exp = explode("\n", preg_replace("/\r\n/", "\n", trim($t['EXPECT'] ?? $t['EXPECTF'] ?? $t['EXPECTREGEX'] ?? '')));
    $isF = isset($t['EXPECTF']);
    $n = max(count($got), count($exp));
    for ($i = 0; $i < $n; $i++) {
        $g = $got[$i] ?? '<end of output>';
        $e = $exp[$i] ?? '<end of expectation>';
        $same = $isF ? (bool)@preg_match('/^' . expectfToRegex($e) . '$/', $g) : $g === $e;
        if (!$same) {
            if ($isF && str_contains($e, '%') && preg_match('/%[aA]/', $e)) {
                break; // %a can span lines: the line view stops here
            }
            return [$i + 1, $g, $e];
        }
    }
    return [0, $got[$i] ?? '', $exp[$i] ?? ''];
}

function runOne(string $file, array $opt): array
{
    $t = parsePhpt($file);
    if ($t === null) {
        return ['status' => 'SKIP', 'reason' => 'unparsable'];
    }
    foreach (UNSUPPORTED_SECTIONS as $s) {
        if (isset($t[$s])) {
            return ['status' => 'SKIP', 'reason' => "section $s"];
        }
    }
    if (!isset($t['EXPECT']) && !isset($t['EXPECTF']) && !isset($t['EXPECTREGEX'])) {
        return ['status' => 'SKIP', 'reason' => 'no expectation'];
    }
    foreach (preg_split('/\s+/', trim($t['EXTENSIONS'] ?? ''), -1, PREG_SPLIT_NO_EMPTY) as $ext) {
        if (!in_array(strtolower($ext), PHPN_EXTENSIONS, true)) {
            return ['status' => 'SKIP', 'reason' => "extension $ext"];
        }
    }
    $ini = RUN_TESTS_INI;
    $set = [];
    foreach (parseIni($t['INI'] ?? '') as $k => $v) {
        $ini[$k] = $v;
        if (in_array($k, INI_HONOURED, true)) {
            $set[$k] = $v;
        } elseif (!in_array($k, INI_BUILD, true) && !iniIgnored($k)) {
            return ['status' => 'SKIP', 'reason' => "ini $k"];
        }
    }
    if (isset($t['SKIPIF']) && trim($t['SKIPIF']) !== '') {
        $skf = dirname($file) . '/' . basename($file, '.phpt') . '.skip.php';
        file_put_contents($skf, $t['SKIPIF']);
        [$sk] = runCmd([phpnRefPhp(), ...refArgs($ini), '-f', $skf], dirname($file), null, getenv(), 20);
        @unlink($skf);
        if (preg_match('/^\s*skip/i', $sk)) {
            return ['status' => 'SKIP', 'reason' => 'skipif: ' . trim(substr(trim($sk), 4), " :\n")];
        }
    }
    $dir = dirname($file);
    $base = basename($file, '.phpt');
    $php = "$dir/$base.php";
    file_put_contents($php, $t['FILE']);
    $phpnSrc = $t['FILE'];
    if ($set) { // the honoured ini settings, on the first line so the line numbers stay
        $pre = '';
        foreach ($set as $k => $v) {
            $pre .= 'ini_set(' . var_export($k, true) . ', ' . var_export($v, true) . '); ';
        }
        $phpnSrc = preg_match('/^<\?php\s/', $phpnSrc) ? preg_replace('/^<\?php(\s)/', "<?php $pre\$1", $phpnSrc, 1) : "<?php $pre?>" . $phpnSrc;
    }
    $env = getenv();
    // as run-tests.php: tests that start PHP themselves (proc_open, shell_exec) run the reference PHP
    $env['TEST_PHP_EXECUTABLE'] = phpnRefPhp();
    $env['TEST_PHP_EXECUTABLE_ESCAPED'] = escapeshellarg(phpnRefPhp());
    $env['TEST_PHP_EXTRA_ARGS'] = '-n';
    foreach (preg_split('/\r?\n/', trim($t['ENV'] ?? '')) as $l) {
        if (str_contains($l, '=')) {
            [$k, $v] = explode('=', $l, 2);
            $env[trim($k)] = trim($v);
        }
    }
    $argv = isset($t['ARGS']) ? preg_split('/\s+/', trim($t['ARGS']), -1, PREG_SPLIT_NO_EMPTY) : [];
    $stdin = $t['STDIN'] ?? null;
    $res = ['status' => 'FAIL', 'reason' => '', 'ref' => null];

    if ($opt['ref']) {
        [$rout] = runCmd([phpnRefPhp(), ...refArgs($ini), '-f', $php, '--', ...$argv], $dir, $stdin, $env, $opt['timeout']);
        $res['ref'] = matches($t, $rout);
        cleanUp($t, $file, $ini, $env);
    }

    // build: the same path as the test (__FILE__, __DIR__ and messages name it), with the ini prelude
    file_put_contents($php, $phpnSrc);
    $bin = $opt['tmp'] . '/' . md5($file);
    $out = null;
    try {
        require_once __DIR__ . '/../src/autoload.php';
        putenv('PHPN_LATE_ERRORS=1'); // errors PHP raises at run time are thrown at run time
        $d = new Phpn\Driver(dirname(__DIR__));
        $d->appOptLevel = $opt['O'];
        $d->ini = array_intersect_key($ini, array_flip(INI_BUILD));
        ob_start();
        $d->build($php, $bin);
        ob_end_clean();
    } catch (Phpn\CompileError $e) {
        ob_end_clean();
        // shown as PHP shows a compile-time error: a parse error (lexer, syntax) or a fatal error
        $kind = str_ends_with($e->getFile(), 'Lexer.php') || str_starts_with($e->getMessage(), 'syntax error') ? 'Parse error' : 'Fatal error';
        $out = "\n$kind: " . $e->getMessage() . ' in ' . ($e->srcFile ?: $php) . ' on line ' . $e->srcLine . "\n";
        $res['compile_error'] = true;
    } catch (Throwable $e) {
        while (ob_get_level()) {
            ob_end_clean();
        }
        @unlink($php);
        $msg = strtok(trim($e->getMessage()), "\n");
        return $res + ['reason' => 'build failed: ' . mb_strimwidth((string)$msg, 0, 200), 'diff' => ''];
    }
    if ($out === null) {
        $env['PHPN_DISPLAY_ERRORS'] = '1';
        [$out, $code, $stopped, $signal] = runCmd([$bin, ...$argv], $dir, $stdin, $env, $opt['timeout']);
        @unlink($bin);
        if ($stopped !== null) {
            $res['reason'] = $stopped;
        } elseif ($signal) {
            $res['reason'] = 'crashed (signal ' . $signal . ')';
        }
    }
    cleanUp($t, $file, $ini, $env);
    @unlink($php);
    if (($stopped ?? null) === null && matches($t, $out)) {
        $res['status'] = 'PASS';
        return $res;
    }
    $res['reason'] = $res['reason'] ?: 'output differs';
    [$line, $got, $exp] = firstDiff($t, $out);
    $res['first'] = $got;
    $res['diff'] = "  line $line\n  -" . mb_strimwidth($exp, 0, 300) . "\n  +" . mb_strimwidth($got, 0, 300);
    return $res;
}

function cleanUp(array $t, string $file, array $ini, array $env): void
{
    if (isset($t['CLEAN']) && trim($t['CLEAN']) !== '') {
        $cf = dirname($file) . '/' . basename($file, '.phpt') . '.clean.php';
        file_put_contents($cf, $t['CLEAN']);
        runCmd([phpnRefPhp(), ...refArgs($ini), '-f', $cf], dirname($file), null, $env, 20);
        @unlink($cf);
    }
}
