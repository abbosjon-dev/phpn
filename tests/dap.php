<?php

declare(strict_types=1);

/**
 * Scripted Debug Adapter Protocol session against `phpn dap` (gdb): breakpoints, call stack, variables
 * (locals, globals, array/object children), step in/out/over, program output and exit.
 *
 *   php tests/dap.php          (needs gdb; skipped with exit 0 when gdb is missing)
 */

$root = dirname(__DIR__);
if (trim((string)shell_exec('command -v gdb')) === '') {
    echo "SKIP dap: gdb not installed\n";
    exit(0);
}
$prog = realpath(__DIR__ . '/dap/prog.php');
$env = getenv();
if (getenv('PHPN_DAP_TEST_LOG')) {
    $env['PHPN_DAP_LOG'] = getenv('PHPN_DAP_TEST_LOG');
}
$proc = proc_open([PHP_BINARY, "$root/bin/phpn", 'dap'], [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes, $root, $env);
stream_set_blocking($pipes[1], false);
$seq = 1;
$buf = '';
$events = [];
$failures = 0;
$passed = 0;

function send(string $cmd, array $args = []): int
{
    global $pipes, $seq;
    $msg = ['seq' => $seq, 'type' => 'request', 'command' => $cmd, 'arguments' => (object)$args];
    $json = json_encode($msg, JSON_UNESCAPED_SLASHES);
    fwrite($pipes[0], 'Content-Length: ' . strlen($json) . "\r\n\r\n" . $json);
    fflush($pipes[0]);
    return $seq++;
}

/** next message from the adapter (or null on timeout) */
function readMsg(float $timeout): ?array
{
    global $pipes, $buf;
    $end = microtime(true) + $timeout;
    while (true) {
        $p = strpos($buf, "\r\n\r\n");
        if ($p !== false && preg_match('/Content-Length: (\d+)/', substr($buf, 0, $p), $m) && strlen($buf) >= $p + 4 + (int)$m[1]) {
            $body = substr($buf, $p + 4, (int)$m[1]);
            $buf = substr($buf, $p + 4 + (int)$m[1]);
            return json_decode($body, true);
        }
        $left = $end - microtime(true);
        if ($left <= 0) {
            return null;
        }
        $r = [$pipes[1]];
        $w = $e = null;
        stream_select($r, $w, $e, 0, (int)min(200000, $left * 1e6));
        $chunk = fread($pipes[1], 65536);
        if ($chunk !== false) {
            $buf .= $chunk;
        }
        if (feof($pipes[1]) && $chunk === '') {
            return null;
        }
    }
}

function request(string $cmd, array $args = [], float $timeout = 60): array
{
    global $events;
    $id = send($cmd, $args);
    while (($m = readMsg($timeout)) !== null) {
        if ($m['type'] === 'response' && $m['request_seq'] === $id) {
            return $m;
        }
        $events[] = $m;
    }
    throw new RuntimeException("no response to $cmd");
}

/** a step or continue request: a 'stopped' event still queued from before belongs to an earlier stop, not this one */
function resume(string $cmd): array
{
    global $events;
    $events = array_values(array_filter($events, fn ($e) => ($e['event'] ?? '') !== 'stopped'));
    return request($cmd, ['threadId' => 1]);
}

function waitEvent(string $name, float $timeout = 60): ?array
{
    global $events;
    foreach ($events as $i => $e) {
        if ($e['event'] === $name) {
            array_splice($events, $i, 1);
            return $e;
        }
    }
    while (($m = readMsg($timeout)) !== null) {
        if (($m['type'] ?? '') === 'event' && $m['event'] === $name) {
            return $m;
        }
        $events[] = $m;
    }
    return null;
}

function check(string $what, bool $ok, mixed $got = null): void
{
    global $failures, $passed;
    if ($ok) {
        $passed++;
        echo "ok   $what\n";
    } else {
        $failures++;
        echo "FAIL $what" . ($got !== null ? ': ' . json_encode($got, JSON_UNESCAPED_SLASHES) : '') . "\n";
    }
}

function vars(int $ref): array
{
    $out = [];
    foreach (request('variables', ['variablesReference' => $ref])['body']['variables'] as $v) {
        $out[$v['name']] = $v;
    }
    return $out;
}

function topFrame(): array
{
    return request('stackTrace', ['threadId' => 1])['body']['stackFrames'];
}

$allOutput = function () use (&$events): string {
    $s = '';
    foreach ($events as $e) {
        if (($e['event'] ?? '') === 'output' && in_array($e['body']['category'] ?? '', ['stdout'], true)) {
            $s .= $e['body']['output'];
        }
    }
    return $s;
};

try {
    $init = request('initialize', ['adapterID' => 'phpn', 'linesStartAt1' => true, 'columnsStartAt1' => true]);
    check('initialize', $init['success'] && !empty($init['body']['supportsConfigurationDoneRequest']));
    $launch = request('launch', ['program' => $prog, 'cwd' => dirname($prog)], 180);
    check('launch (debug build)', $launch['success'], $launch['message'] ?? null);
    check('initialized event', waitEvent('initialized', 10) !== null);
    $bps = request('setBreakpoints', ['source' => ['path' => $prog], 'breakpoints' => [['line' => 5], ['line' => 24]]]);
    $b = $bps['body']['breakpoints'];
    check('breakpoints verified', count($b) === 2 && $b[0]['verified'] && $b[1]['verified'] && $b[0]['line'] === 5 && $b[1]['line'] === 24, $b);
    request('configurationDone');

    $st = waitEvent('stopped');
    check('stopped at breakpoint', ($st['body']['reason'] ?? '') === 'breakpoint', $st);
    $frames = topFrame();
    check('stack: add() at line 5', $frames[0]['name'] === 'add' && $frames[0]['line'] === 5 && $frames[0]['source']['path'] === $prog, $frames[0] ?? null);
    check('stack: {main} at line 22', ($frames[1]['name'] ?? '') === '{main}' && ($frames[1]['line'] ?? 0) === 22, $frames[1] ?? null);
    $scopes = request('scopes', ['frameId' => $frames[0]['id']])['body']['scopes'];
    check('scopes: Locals, Globals', array_column($scopes, 'name') === ['Locals', 'Globals'], $scopes);
    $locals = vars($scopes[0]['variablesReference']);
    check('locals: $sum = 5, $a = 2, $b = 3', ($locals['$sum']['value'] ?? '') === '5' && ($locals['$a']['value'] ?? '') === '2'
        && ($locals['$b']['value'] ?? '') === '3', array_map(fn ($v) => $v['value'], $locals));
    $ev = request('evaluate', ['expression' => '$sum', 'frameId' => $frames[0]['id'], 'context' => 'hover']);
    check('evaluate $sum', ($ev['body']['result'] ?? '') === '5', $ev);

    resume('continue');
    $st = waitEvent('stopped');
    $frames = topFrame();
    check('continue -> breakpoint at line 24', ($st['body']['reason'] ?? '') === 'breakpoint' && $frames[0]['line'] === 24, $frames[0] ?? null);
    $scopes = request('scopes', ['frameId' => $frames[0]['id']])['body']['scopes'];
    $globals = vars($scopes[count($scopes) - 1]['variablesReference']);
    check('globals: $name = "world"', ($globals['$name']['value'] ?? '') === '"world"', array_map(fn ($v) => $v['value'], $globals));
    check('globals: $list = array(4), expandable', ($globals['$list']['value'] ?? '') === 'array(4)' && $globals['$list']['variablesReference'] > 0, $globals['$list'] ?? null);
    $items = vars($globals['$list']['variablesReference']);
    check('array children', array_map(fn ($v) => $v['value'], $items) === ['[0]' => '1', '[1]' => '2', '[2]' => '3', '["k"]' => '"v"'], array_map(fn ($v) => $v['value'], $items));
    check('globals: $p = Point#1', ($globals['$p']['value'] ?? '') === 'Point#1' && ($globals['$p']['type'] ?? '') === 'Point', $globals['$p'] ?? null);
    $props = vars($globals['$p']['variablesReference']);
    check('object properties x=3, y=4', ($props['[x]']['value'] ?? '') === '3' && ($props['[y]']['value'] ?? '') === '4', array_map(fn ($v) => $v['value'], $props));
    check('output so far: hello world', str_contains($allOutput(), "hello world\n"), $allOutput());

    resume('stepIn');
    $st = waitEvent('stopped');
    $frames = topFrame();
    check('step in -> Point->len() line 14', ($frames[0]['name'] ?? '') === 'Point->len' && $frames[0]['line'] === 14, $frames[0] ?? null);
    resume('next');
    waitEvent('stopped');
    $frames = topFrame();
    check('next -> line 15', $frames[0]['line'] === 15, $frames[0]);
    $scopes = request('scopes', ['frameId' => $frames[0]['id']])['body']['scopes'];
    $locals = vars($scopes[0]['variablesReference']);
    check('locals: $sq = 25, $this = Point#1', ($locals['$sq']['value'] ?? '') === '25' && ($locals['$this']['value'] ?? '') === 'Point#1',
        array_map(fn ($v) => $v['value'], $locals));
    resume('stepOut');
    waitEvent('stopped');
    $frames = topFrame();
    check('step out -> {main} line 24', ($frames[0]['name'] ?? '') === '{main}' && $frames[0]['line'] === 24, $frames[0] ?? null);
    resume('next');
    waitEvent('stopped');
    $frames = topFrame();
    check('next -> line 25', $frames[0]['line'] === 25, $frames[0]);

    resume('continue');
    $ex = waitEvent('exited');
    check('exited with code 0', ($ex['body']['exitCode'] ?? -1) === 0, $ex);
    check('terminated event', waitEvent('terminated', 10) !== null);
    check('program output', $allOutput() === "hello world\n5\n5\n", $allOutput());
    request('disconnect', []);
} catch (Throwable $e) {
    check('session', false, $e->getMessage());
}
@fclose($pipes[0]);
proc_terminate($proc);
proc_close($proc);
echo "\n$passed passed, $failures failed\n";
exit($failures ? 1 : 0);
