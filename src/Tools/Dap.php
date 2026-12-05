<?php

declare(strict_types=1);

namespace Phpn\Tools;

use Phpn\CompileError;
use Phpn\Driver;

require_once __DIR__ . '/Debug.php';

/**
 * phpn dap — Debug Adapter Protocol server (stdio) that debugs a phpn program with gdb in MI mode.
 *
 * launch {program: "app.php", args, cwd, stopOnEntry, gdbPath}: the program is built with `phpn debug` settings
 * (-O0 -g, `#line` directives so the line table points at the PHP source), then run under gdb with the
 * pretty-printers from tools/gdb/phpn.py (Value -> PHP-style values, arrays/objects expandable).
 *
 *  - breakpoints: PHP file:line (gdb resolves them through the #line mapping)
 *  - call stack: native frames whose source is a .php/.tpl file, C names mapped back to PHP names
 *  - variables: PHP locals (v_*), $this, globals (g_*) — gdb variable objects, children from the pretty-printer
 *  - step over = gdb next; step in = next with a temporary breakpoint on phpn_frame_push (every PHP function pushes
 *    a frame, also when called through the runtime's method dispatch, which has no line info) then finish;
 *    step out = finish until a PHP frame is on top
 */
final class Dap
{
    /** @var resource|null */
    private $gdb = null;
    /** @var array<int, resource> */
    private array $gdbPipes = [];
    private string $gdbBuf = '';
    private int $token = 100;
    private int $seq = 1;
    private string $inBuf = '';
    /** @var list<array> async gdb records received while waiting for a command result */
    private array $pending = [];
    private bool $running = false;
    private bool $launched = false;
    private bool $exited = false;
    private bool $quit = false;
    private ?string $op = null;
    private int $settle = 0;
    private ?string $stepTbreak = null;
    private string $stopReason = 'step';
    /** @var array<string, list<array{gdb: string, id: int, line: int}>> source path -> breakpoints */
    private array $breakpoints = [];
    private int $bpId = 1;
    /** @var array<int, array> variablesReference -> what to list */
    private array $refs = [];
    private int $refN = 1;
    /** @var list<string> varobjs created since the last stop */
    private array $varobjs = [];
    private ?string $bin = null;
    private ?string $outFile = null;
    private ?string $errFile = null;
    private int $outPos = 0;
    private int $errPos = 0;
    private bool $stopOnEntry = false;
    private ?string $entryTbreak = null;
    /** @var resource */
    private $in;
    /** @var resource */
    private $out;
    private ?string $log;

    public function __construct(private readonly string $root, $in = null, $out = null)
    {
        $this->in = $in ?? STDIN;
        $this->out = $out ?? STDOUT;
        $this->log = getenv('PHPN_DAP_LOG') ?: null;
    }

    public function run(): int
    {
        stream_set_blocking($this->in, false);
        while (!$this->quit) {
            $r = [$this->in];
            if ($this->gdb !== null) {
                $r[] = $this->gdbPipes[1];
            }
            $w = $e = null;
            $n = @stream_select($r, $w, $e, 0, 50000);
            if ($n === false) {
                break;
            }
            foreach ($r as $s) {
                if ($s === $this->in) {
                    $chunk = fread($this->in, 65536);
                    if ($chunk === '' || $chunk === false) {
                        if (feof($this->in)) {
                            $this->shutdown();
                            return 0;
                        }
                        continue;
                    }
                    $this->inBuf .= $chunk;
                    while (($msg = $this->nextMessage()) !== null) {
                        $this->dispatch($msg);
                    }
                } else {
                    $this->readGdb();
                }
            }
            $this->drainPending();
            $this->pumpOutput();
        }
        $this->shutdown();
        return 0;
    }

    // ------------------------------------------------------------------ DAP transport

    private function nextMessage(): ?array
    {
        $p = strpos($this->inBuf, "\r\n\r\n");
        if ($p === false) {
            return null;
        }
        if (!preg_match('/Content-Length:\s*(\d+)/i', substr($this->inBuf, 0, $p), $m)) {
            $this->inBuf = substr($this->inBuf, $p + 4);
            return null;
        }
        $len = (int)$m[1];
        if (strlen($this->inBuf) < $p + 4 + $len) {
            return null;
        }
        $body = substr($this->inBuf, $p + 4, $len);
        $this->inBuf = substr($this->inBuf, $p + 4 + $len);
        $this->trace("<- $body");
        $msg = json_decode($body, true);
        return is_array($msg) ? $msg : null;
    }

    private function send(array $msg): void
    {
        $msg['seq'] = $this->seq++;
        $json = json_encode($msg, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        $this->trace("-> $json");
        fwrite($this->out, 'Content-Length: ' . strlen($json) . "\r\n\r\n" . $json);
        fflush($this->out);
    }

    private function respond(array $req, array $body = [], bool $ok = true, string $message = ''): void
    {
        $r = ['type' => 'response', 'request_seq' => $req['seq'] ?? 0, 'success' => $ok, 'command' => $req['command'] ?? ''];
        if ($body) {
            $r['body'] = $body;
        }
        if (!$ok) {
            $r['message'] = $message;
            $r['body'] = ['error' => ['id' => 1, 'format' => $message]];
        }
        $this->send($r);
    }

    private function event(string $name, array $body = []): void
    {
        $e = ['type' => 'event', 'event' => $name];
        if ($body) {
            $e['body'] = $body;
        }
        $this->send($e);
    }

    private function output(string $text, string $category = 'console'): void
    {
        $this->event('output', ['category' => $category, 'output' => $text]);
    }

    private function trace(string $s): void
    {
        if ($this->log !== null) {
            file_put_contents($this->log, $s . "\n", FILE_APPEND);
        }
    }

    // ------------------------------------------------------------------ requests

    private function dispatch(array $req): void
    {
        if (($req['type'] ?? '') !== 'request') {
            return;
        }
        $args = $req['arguments'] ?? [];
        try {
            switch ($req['command']) {
                case 'initialize':
                    $this->respond($req, [
                        'supportsConfigurationDoneRequest' => true,
                        'supportsEvaluateForHovers' => true,
                        'supportsTerminateRequest' => true,
                        'supportsSetVariable' => false,
                        'supportsStepBack' => false,
                        'supportsConditionalBreakpoints' => false,
                    ]);
                    break;
                case 'launch':
                    $this->launch($req, $args);
                    break;
                case 'setBreakpoints':
                    $this->respond($req, ['breakpoints' => $this->setBreakpoints($args)]);
                    break;
                case 'setExceptionBreakpoints':
                case 'setFunctionBreakpoints':
                    $this->respond($req, ['breakpoints' => []]);
                    break;
                case 'configurationDone':
                    $this->respond($req);
                    $this->start();
                    break;
                case 'threads':
                    $this->respond($req, ['threads' => [['id' => 1, 'name' => 'main']]]);
                    break;
                case 'stackTrace':
                    $this->respond($req, $this->stackTrace($args));
                    break;
                case 'scopes':
                    $this->respond($req, ['scopes' => $this->scopes((int)($args['frameId'] ?? 1))]);
                    break;
                case 'variables':
                    $this->respond($req, ['variables' => $this->variables((int)($args['variablesReference'] ?? 0))]);
                    break;
                case 'evaluate':
                    $res = $this->evaluate((string)($args['expression'] ?? ''), (int)($args['frameId'] ?? 1));
                    $res === null ? $this->respond($req, [], false, 'cannot evaluate') : $this->respond($req, $res);
                    break;
                case 'continue':
                    $this->respond($req, ['allThreadsContinued' => true]);
                    $this->resume('-exec-continue', 'run');
                    break;
                case 'next':
                    $this->respond($req);
                    $this->stepOver();
                    break;
                case 'stepIn':
                    $this->respond($req);
                    $this->stepIn();
                    break;
                case 'stepOut':
                    $this->respond($req);
                    $this->stepOut();
                    break;
                case 'pause':
                    $this->respond($req);
                    if ($this->running) {
                        $this->op = 'pause';
                        $this->mi('-exec-interrupt');
                    }
                    break;
                case 'terminate':
                case 'disconnect':
                    $this->respond($req);
                    $this->shutdown();
                    $this->quit = true;
                    break;
                default:
                    $this->respond($req, [], false, "unsupported request: {$req['command']}");
            }
        } catch (\Throwable $e) {
            $this->respond($req, [], false, $e->getMessage());
        }
    }

    private function launch(array $req, array $args): void
    {
        $program = (string)($args['program'] ?? '');
        if ($program === '') {
            $this->respond($req, [], false, 'launch: "program" (the PHP entry file) is required');
            return;
        }
        $cwd = (string)($args['cwd'] ?? dirname($program));
        if (!str_starts_with($program, '/') && is_file("$cwd/$program")) {
            $program = "$cwd/$program";
        }
        if (is_dir($program)) {
            $program = rtrim($program, '/') . '/main.php';
        }
        $this->stopOnEntry = (bool)($args['stopOnEntry'] ?? false);
        $dir = sys_get_temp_dir() . '/phpn-dap-' . getmypid();
        @mkdir($dir, 0777, true);
        $out = $dir . '/' . preg_replace('/\.php$/', '', basename($program));
        if (str_ends_with($program, '.php') || is_dir($program)) {
            $this->output("phpn: building $program (debug)\n");
            try {
                $driver = new Driver($this->root);
                $this->bin = Debug::build($driver, $program, $out);
            } catch (CompileError $e) {
                $this->output($e->pretty() . "\n", 'stderr');
                $this->respond($req, [], false, 'build failed: ' . $e->getMessage());
                return;
            } catch (\Throwable $e) {
                $this->output($e->getMessage() . "\n", 'stderr');
                $this->respond($req, [], false, 'build failed: ' . strtok($e->getMessage(), "\n"));
                return;
            }
        } else {
            $this->bin = $program; // an already built (phpn debug --build-only) binary
        }
        $gdbPath = (string)($args['gdbPath'] ?? 'gdb');
        $this->gdb = proc_open([$gdbPath, '--interpreter=mi3', '-q', '-nx'], [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $this->gdbPipes);
        if (!is_resource($this->gdb)) {
            $this->respond($req, [], false, "cannot start $gdbPath (install gdb: sudo apt install gdb)");
            return;
        }
        stream_set_blocking($this->gdbPipes[1], false);
        stream_set_blocking($this->gdbPipes[2], false);
        $this->mi('-gdb-set mi-async on');
        $this->mi('-enable-pretty-printing');
        $this->mi('-gdb-set breakpoint pending on');
        $this->mi('-gdb-set print object on');
        $this->console('source ' . $this->root . '/tools/gdb/phpn.py');
        $this->console('skip -gfi ' . $this->root . '/runtime/*');
        $r = $this->mi('-file-exec-and-symbols ' . self::miQuote($this->bin));
        if ($r['class'] === 'error') {
            $this->respond($req, [], false, 'gdb: ' . ($r['results']['msg'] ?? 'cannot load the program'));
            return;
        }
        $this->outFile = $dir . '/stdout';
        $this->errFile = $dir . '/stderr';
        file_put_contents($this->outFile, '');
        file_put_contents($this->errFile, '');
        $argv = implode(' ', array_map('escapeshellarg', array_map('strval', $args['args'] ?? [])));
        $this->mi('-exec-arguments ' . $argv . ' < /dev/null > ' . escapeshellarg($this->outFile) . ' 2> ' . escapeshellarg($this->errFile));
        if (is_dir($cwd)) {
            $this->mi('-environment-cd ' . self::miQuote($cwd));
        }
        foreach ((array)($args['env'] ?? []) as $k => $v) {
            $this->console('set environment ' . $k . '=' . $v);
        }
        $this->launched = true;
        $this->respond($req);
        $this->event('initialized');
    }

    private function start(): void
    {
        if (!$this->launched || $this->running) {
            return;
        }
        if ($this->stopOnEntry) {
            $r = $this->mi('-break-insert -t phpn_main');
            $this->entryTbreak = $r['results']['bkpt']['number'] ?? null;
            $this->op = 'entry';
        } else {
            $this->op = 'run';
        }
        $r = $this->mi('-exec-run');
        if ($r['class'] === 'error') {
            $this->output('gdb: ' . ($r['results']['msg'] ?? 'run failed') . "\n", 'stderr');
            $this->finish(1);
            return;
        }
        $this->running = true;
    }

    private function setBreakpoints(array $args): array
    {
        $path = (string)($args['source']['path'] ?? '');
        $real = realpath($path) ?: $path;
        foreach ($this->breakpoints[$real] ?? [] as $bp) {
            $this->mi('-break-delete ' . $bp['gdb']);
        }
        $this->breakpoints[$real] = [];
        $result = [];
        foreach ($args['breakpoints'] ?? [] as $b) {
            $line = (int)$b['line'];
            $id = $this->bpId++;
            $r = $this->gdb !== null ? $this->mi('-break-insert -f ' . self::miQuote("$real:$line")) : ['class' => 'error', 'results' => []];
            $bk = $r['results']['bkpt'] ?? null;
            if ($r['class'] !== 'done' || $bk === null) {
                $result[] = ['id' => $id, 'verified' => false, 'line' => $line, 'message' => $r['results']['msg'] ?? 'not set'];
                continue;
            }
            $actual = (int)($bk['line'] ?? ($bk['locations'][0]['line'] ?? $line));
            $pending = isset($bk['pending']) || ($bk['addr'] ?? '') === '<PENDING>';
            $this->breakpoints[$real][] = ['gdb' => (string)$bk['number'], 'id' => $id, 'line' => $actual];
            $result[] = ['id' => $id, 'verified' => !$pending, 'line' => $actual ?: $line, 'source' => ['path' => $path]]
                + ($pending ? ['message' => 'no code on this line'] : []);
        }
        return $result;
    }

    // ------------------------------------------------------------------ execution control

    private function resume(string $cmd, string $op): void
    {
        if ($this->running || $this->exited) {
            return;
        }
        $this->clearVars();
        $this->op = $op;
        $this->settle = 0;
        $r = $this->mi($cmd);
        if ($r['class'] === 'error') {
            // e.g. "finish" not meaningful in the outermost frame: just continue
            $this->op = 'run';
            $this->mi('-exec-continue');
        }
        $this->running = true;
    }

    private function stepOver(): void
    {
        $this->stopReason = 'step';
        if (!$this->topIsPhp()) {
            $this->resume('-exec-finish', 'settle');
            return;
        }
        $this->resume('-exec-next', 'settle');
    }

    private function stepIn(): void
    {
        $this->stopReason = 'step';
        if (!$this->topIsPhp()) {
            $this->resume('-exec-finish', 'settle');
            return;
        }
        $r = $this->mi('-break-insert -t phpn_frame_push');
        $this->stepTbreak = isset($r['results']['bkpt']['number']) ? (string)$r['results']['bkpt']['number'] : null;
        $this->resume('-exec-next', 'stepIn');
    }

    private function stepOut(): void
    {
        $this->stopReason = 'step';
        $this->resume('-exec-finish', 'settle');
    }

    private function onStopped(array $rec): void
    {
        $this->running = false;
        $reason = (string)($rec['reason'] ?? '');
        if (str_starts_with($reason, 'exited')) {
            $this->finish((int)($rec['exit-code'] ?? ($reason === 'exited-normally' ? 0 : 1)), $reason === 'exited-signalled' ? (string)($rec['signal-name'] ?? '') : '');
            return;
        }
        $bkpt = (string)($rec['bkptno'] ?? '');
        if ($this->stepTbreak !== null && $this->op !== 'stepIn') {
            $this->mi('-break-delete ' . $this->stepTbreak);
            $this->stepTbreak = null;
        }
        if ($reason === 'breakpoint-hit' && ($ids = $this->userBreakpoint($bkpt)) !== null) {
            $this->cleanupStep();
            $this->op = null;
            $this->stopped('breakpoint', $ids);
            return;
        }
        if ($reason === 'signal-received' && ($rec['signal-name'] ?? '') !== 'SIGINT') {
            $this->cleanupStep();
            $this->op = null;
            $this->stopped('exception', [], (string)($rec['signal-name'] ?? '') . ': ' . (string)($rec['signal-meaning'] ?? ''));
            return;
        }
        switch ($this->op) {
            case 'pause':
                $this->op = null;
                $this->stopped('pause');
                return;
            case 'entry':
                $this->entryTbreak = null;
                $this->op = null;
                $this->stopped('entry');
                return;
            case 'stepIn':
                $hit = $reason === 'breakpoint-hit' && $bkpt === $this->stepTbreak;
                $this->cleanupStep();
                if ($hit) {
                    $this->op = 'settle';
                    $this->running = true;
                    $this->mi('-exec-finish');
                    return;
                }
                break;
        }
        // settle: stop only with PHP source on top; finish out of runtime/generated helpers
        $frame = $this->topFrame();
        if ($frame !== null && self::isPhpFile($frame['fullname'] ?? $frame['file'] ?? '')) {
            $this->op = null;
            $this->stopped($this->stopReason);
            return;
        }
        if (++$this->settle > 40) {
            $this->op = null;
            $this->stopped('pause');
            return;
        }
        $this->running = true;
        if ($frame === null || ($frame['func'] ?? '') === 'main' || $this->op === 'run') {
            $this->op = 'run';
            $this->mi('-exec-continue');
        } else {
            $r = $this->mi('-exec-finish');
            if ($r['class'] === 'error') {
                $this->op = 'run';
                $this->mi('-exec-continue');
            }
        }
    }

    private function cleanupStep(): void
    {
        if ($this->stepTbreak !== null) {
            $this->mi('-break-delete ' . $this->stepTbreak);
            $this->stepTbreak = null;
        }
    }

    private function userBreakpoint(string $gdbNo): ?array
    {
        foreach ($this->breakpoints as $list) {
            foreach ($list as $bp) {
                if ($bp['gdb'] === $gdbNo) {
                    return [$bp['id']];
                }
            }
        }
        return null;
    }

    private function stopped(string $reason, array $ids = [], string $text = ''): void
    {
        // the program's stdout is fully buffered when it is not a terminal: flush it so the output up to here shows
        $this->mi('-data-evaluate-expression "((int (*)(void *))fflush)(0)"');
        $this->pumpOutput();
        $this->clearVars();
        $b = ['reason' => $reason, 'threadId' => 1, 'allThreadsStopped' => true];
        if ($ids) {
            $b['hitBreakpointIds'] = $ids;
        }
        if ($text !== '') {
            $b['text'] = $text;
            $b['description'] = $text;
        }
        $this->event('stopped', $b);
    }

    private function finish(int $code, string $signal = ''): void
    {
        if ($this->exited) {
            return;
        }
        $this->exited = true;
        $this->running = false;
        $this->pumpOutput();
        if ($signal !== '') {
            $this->output("program terminated by $signal\n", 'stderr');
        }
        $this->event('exited', ['exitCode' => $code]);
        $this->event('terminated');
    }

    private function shutdown(): void
    {
        if ($this->gdb === null) {
            return;
        }
        if ($this->running) {
            @fwrite($this->gdbPipes[0], "-exec-interrupt\n");
            usleep(100000);
        }
        @fwrite($this->gdbPipes[0], "kill\n-gdb-exit\n");
        @fflush($this->gdbPipes[0]);
        usleep(100000);
        foreach ($this->gdbPipes as $p) {
            @fclose($p);
        }
        @proc_terminate($this->gdb);
        @proc_close($this->gdb);
        $this->gdb = null;
        if ($this->bin !== null && str_starts_with($this->bin, sys_get_temp_dir() . '/phpn-dap-')) {
            $dir = dirname($this->bin);
            array_map('unlink', glob("$dir/*") ?: []);
            @rmdir($dir);
        }
    }

    private function pumpOutput(): void
    {
        foreach ([[$this->outFile, &$this->outPos, 'stdout'], [$this->errFile, &$this->errPos, 'stderr']] as [$f, &$pos, $cat]) {
            if ($f === null || !is_file($f)) {
                continue;
            }
            clearstatcache(true, $f);
            $size = filesize($f);
            if ($size > $pos) {
                $h = fopen($f, 'r');
                fseek($h, $pos);
                $data = fread($h, $size - $pos);
                fclose($h);
                $pos = $size;
                $this->output($data, $cat);
            }
        }
    }

    // ------------------------------------------------------------------ stack and variables

    private function topFrame(): ?array
    {
        $r = $this->mi('-stack-info-frame');
        return $r['class'] === 'done' ? ($r['results']['frame'] ?? null) : null;
    }

    private function topIsPhp(): bool
    {
        $f = $this->topFrame();
        return $f !== null && self::isPhpFile($f['fullname'] ?? $f['file'] ?? '');
    }

    private static function isPhpFile(string $f): bool
    {
        return (bool)preg_match('/\.(php|tpl)$/i', $f);
    }

    private function stackTrace(array $args): array
    {
        $r = $this->mi('-stack-list-frames');
        $frames = [];
        foreach ($r['results']['stack'] ?? [] as $f) {
            $f = $f['frame'] ?? $f;
            $file = $f['fullname'] ?? $f['file'] ?? '';
            if (!self::isPhpFile($file)) {
                continue;
            }
            $frames[] = [
                'id' => (int)$f['level'] + 1,
                'name' => Debug::phpName((string)($f['func'] ?? '?')),
                'source' => ['name' => basename($file), 'path' => $file],
                'line' => (int)($f['line'] ?? 0),
                'column' => 1,
            ];
        }
        $start = (int)($args['startFrame'] ?? 0);
        $levels = (int)($args['levels'] ?? 0);
        $total = count($frames);
        $frames = array_slice($frames, $start, $levels > 0 ? $levels : null);
        return ['stackFrames' => $frames, 'totalFrames' => $total];
    }

    private function scopes(int $frameId): array
    {
        $level = $frameId - 1;
        $local = $this->ref(['kind' => 'locals', 'level' => $level]);
        $global = $this->ref(['kind' => 'globals', 'level' => $level]);
        $r = $this->mi("-stack-info-frame --thread 1 --frame $level");
        $isMain = ($r['results']['frame']['func'] ?? '') === 'phpn_main';
        $scopes = [];
        if (!$isMain) {
            $scopes[] = ['name' => 'Locals', 'variablesReference' => $local, 'expensive' => false, 'presentationHint' => 'locals'];
        }
        $scopes[] = ['name' => 'Globals', 'variablesReference' => $global, 'expensive' => false];
        return $scopes;
    }

    private function ref(array $what): int
    {
        $n = $this->refN++;
        $this->refs[$n] = $what;
        return $n;
    }

    private function clearVars(): void
    {
        foreach ($this->varobjs as $v) {
            $this->mi('-var-delete ' . $v);
        }
        $this->varobjs = [];
        $this->refs = [];
        $this->refN = 1;
    }

    private function variables(int $ref): array
    {
        $what = $this->refs[$ref] ?? null;
        if ($what === null) {
            return [];
        }
        if ($what['kind'] === 'varobj') {
            return $this->varChildren($what['name']);
        }
        $level = $what['level'];
        $names = [];
        if ($what['kind'] === 'locals') {
            $r = $this->mi("-stack-list-variables --thread 1 --frame $level --simple-values");
            $seen = [];
            foreach ($r['results']['variables'] ?? [] as $v) {
                $seen[$v['name']] = $v['type'] ?? '';
            }
            foreach ($seen as $c => $type) {
                $php = Debug::phpVar($c);
                if ($php === null && str_starts_with($c, 'pv_') && !isset($seen['v_' . substr($c, 3)])) {
                    $php = Debug::phpVar(substr($c, 1)); // typed parameter not copied to a native local
                }
                if ($php !== null) {
                    $names[$php] = [$c, $type];
                }
            }
        } else {
            $r = $this->mi('-symbol-info-variables --name ^g_');
            foreach ($r['results']['symbols']['debug'] ?? [] as $file) {
                if ($this->bin !== null && !str_starts_with((string)($file['fullname'] ?? $file['filename'] ?? ''), $this->bin)
                    && !self::isPhpFile((string)($file['fullname'] ?? ''))) {
                    continue;
                }
                foreach ($file['symbols'] ?? [] as $s) {
                    $php = Debug::phpVar((string)$s['name']);
                    if ($php !== null) {
                        $names[$php] = [(string)$s['name'], (string)($s['type'] ?? '')];
                    }
                }
            }
            ksort($names);
        }
        $out = [];
        foreach ($names as $php => [$c, $type]) {
            $expr = str_contains($type, '*') && str_starts_with($type, 'Value') ? "*$c" : $c;
            $v = $this->varCreate($expr, $level);
            if ($v === null) {
                continue;
            }
            $out[] = $this->dapVar($php, $v);
        }
        return $out;
    }

    private function varCreate(string $expr, int $level): ?array
    {
        $r = $this->mi("-var-create --thread 1 --frame $level - * " . self::miQuote($expr));
        if ($r['class'] !== 'done') {
            return null;
        }
        $this->varobjs[] = (string)$r['results']['name'];
        return $r['results'];
    }

    private function varChildren(string $name): array
    {
        $r = $this->mi('-var-list-children --all-values ' . $name . ' 0 500');
        $out = [];
        foreach ($r['results']['children'] ?? [] as $c) {
            $c = $c['child'] ?? $c;
            $out[] = $this->dapVar((string)($c['exp'] ?? $c['name']), $c);
        }
        return $out;
    }

    private function dapVar(string $name, array $v): array
    {
        $value = (string)($v['value'] ?? '');
        $type = (string)($v['type'] ?? '');
        $expandable = preg_match('/^array\((\d+)\)/', $value, $m) ? (int)$m[1] > 0
            : (bool)preg_match('/^[\w\\\\]+#\d+$|^Closure\(/', $value);
        if ($type === 'int64_t' || $type === 'long') {
            $type = 'int';
        } elseif ($type === 'double') {
            $type = 'float';
        } else {
            $type = self::phpType($value);
        }
        return [
            'name' => $name,
            'value' => $value,
            'type' => $type,
            'variablesReference' => $expandable ? $this->ref(['kind' => 'varobj', 'name' => (string)$v['name']]) : 0,
            'evaluateName' => $name,
        ];
    }

    private static function phpType(string $value): string
    {
        return match (true) {
            $value === 'null' => 'null',
            $value === 'true' || $value === 'false' => 'bool',
            (bool)preg_match('/^-?\d+$/', $value) => 'int',
            is_numeric($value) || in_array($value, ['INF', '-INF', 'NAN', 'inf', '-inf', 'nan'], true) => 'float',
            str_starts_with($value, '"') => 'string',
            str_starts_with($value, 'array(') => 'array',
            str_starts_with($value, 'Closure(') => 'Closure',
            (bool)preg_match('/^([\w\\\\]+)#\d+$/', $value, $m) => $m[1],
            default => '',
        };
    }

    private function evaluate(string $expr, int $frameId): ?array
    {
        $level = max(0, $frameId - 1);
        $expr = trim($expr);
        if (preg_match('/^\$(\w+)$/', $expr, $m)) {
            $cands = $m[1] === 'this' ? ['this_'] : ['v_' . \Phpn\Compiler\CodeGen::mangle($m[1]), '*v_' . \Phpn\Compiler\CodeGen::mangle($m[1]),
                'g_' . \Phpn\Compiler\CodeGen::mangle($m[1]), '*g_' . \Phpn\Compiler\CodeGen::mangle($m[1])];
            foreach ($cands as $c) {
                $v = $this->varCreate($c, $level);
                if ($v !== null && !(str_starts_with($c, '*') ? false : str_contains((string)($v['type'] ?? ''), '*'))) {
                    $d = $this->dapVar($expr, $v);
                    return ['result' => $d['value'], 'type' => $d['type'], 'variablesReference' => $d['variablesReference']];
                }
            }
            return null;
        }
        $r = $this->mi("-data-evaluate-expression --thread 1 --frame $level " . self::miQuote($expr));
        if ($r['class'] !== 'done') {
            return ['result' => (string)($r['results']['msg'] ?? 'error'), 'variablesReference' => 0];
        }
        return ['result' => (string)$r['results']['value'], 'variablesReference' => 0];
    }

    // ------------------------------------------------------------------ gdb/MI

    private function console(string $cmd): array
    {
        return $this->mi('-interpreter-exec console ' . self::miQuote($cmd));
    }

    private static function miQuote(string $s): string
    {
        return '"' . addcslashes($s, "\"\\\n") . '"';
    }

    /** run an MI command and wait for its result record; async records are queued */
    private function mi(string $cmd): array
    {
        if ($this->gdb === null) {
            return ['class' => 'error', 'results' => ['msg' => 'gdb is not running']];
        }
        $tok = (string)++$this->token;
        $this->trace("gdb<- $tok$cmd");
        fwrite($this->gdbPipes[0], "$tok$cmd\n");
        fflush($this->gdbPipes[0]);
        $deadline = microtime(true) + 30;
        while (microtime(true) < $deadline) {
            while (($line = $this->gdbLine()) !== null) {
                $rec = Mi::parseRecord($line);
                if ($rec === null) {
                    continue;
                }
                if ($rec['kind'] === 'result' && $rec['token'] === $tok) {
                    return $rec;
                }
                $this->pending[] = $rec;
            }
            $r = [$this->gdbPipes[1]];
            $w = $e = null;
            if (@stream_select($r, $w, $e, 0, 200000) === false) {
                break;
            }
            $this->fillGdb();
            if (feof($this->gdbPipes[1])) {
                break;
            }
        }
        return ['class' => 'error', 'results' => ['msg' => "gdb did not answer: $cmd"], 'kind' => 'result', 'token' => $tok];
    }

    private function fillGdb(): void
    {
        $chunk = fread($this->gdbPipes[1], 1 << 20);
        if ($chunk !== false && $chunk !== '') {
            $this->gdbBuf .= $chunk;
        }
        $err = fread($this->gdbPipes[2], 1 << 16);
        if ($err !== false && $err !== '') {
            $this->trace("gdb stderr: $err");
        }
    }

    private function gdbLine(): ?string
    {
        $p = strpos($this->gdbBuf, "\n");
        if ($p === false) {
            return null;
        }
        $line = rtrim(substr($this->gdbBuf, 0, $p), "\r");
        $this->gdbBuf = substr($this->gdbBuf, $p + 1);
        $this->trace("gdb-> $line");
        return $line;
    }

    private function readGdb(): void
    {
        $this->fillGdb();
        while (($line = $this->gdbLine()) !== null) {
            $rec = Mi::parseRecord($line);
            if ($rec !== null) {
                $this->pending[] = $rec;
            }
        }
        if ($this->gdb !== null && feof($this->gdbPipes[1]) && !$this->exited) {
            $this->finish(1);
        }
    }

    private function drainPending(): void
    {
        while ($this->pending) {
            $rec = array_shift($this->pending);
            if ($rec['kind'] === 'exec' && $rec['class'] === 'stopped') {
                $this->onStopped($rec['results']);
            } elseif ($rec['kind'] === 'exec' && $rec['class'] === 'running') {
                $this->running = true;
            } elseif ($rec['kind'] === 'stream' && $rec['type'] === '@') {
                $this->output($rec['text'], 'stdout');
            }
        }
    }
}

/** gdb/MI output parser: records and the value syntax (c-strings, {tuples}, [lists]) */
final class Mi
{
    private int $p = 0;

    private function __construct(private readonly string $s)
    {
    }

    /** @return ?array{kind: string, token: string, class?: string, results?: array, type?: string, text?: string} */
    public static function parseRecord(string $line): ?array
    {
        if ($line === '' || str_starts_with($line, '(gdb)')) {
            return null;
        }
        if (!preg_match('/^(\d*)([\^*+=~@&])(.*)$/s', $line, $m)) {
            return null;
        }
        [$token, $type, $rest] = [$m[1], $m[2], $m[3]];
        if ($type === '~' || $type === '@' || $type === '&') {
            $p = new self($rest);
            return ['kind' => 'stream', 'token' => $token, 'type' => $type, 'text' => $p->cstring()];
        }
        $comma = strpos($rest, ',');
        $class = $comma === false ? $rest : substr($rest, 0, $comma);
        $results = [];
        if ($comma !== false) {
            $p = new self(substr($rest, $comma + 1));
            $results = $p->results('');
        }
        $kind = match ($type) { '^' => 'result', '*' => 'exec', '+' => 'status', default => 'notify' };
        return ['kind' => $kind, 'token' => $token, 'class' => $class, 'results' => $results];
    }

    private function results(string $end): array
    {
        $out = [];
        $list = [];
        $isList = false;
        while ($this->p < strlen($this->s) && ($end === '' || $this->s[$this->p] !== $end)) {
            $c = $this->s[$this->p];
            if ($c === '"' || $c === '{' || $c === '[') {
                $list[] = $this->value();
                $isList = true;
            } else {
                $eq = strpos($this->s, '=', $this->p);
                if ($eq === false) {
                    break;
                }
                $name = substr($this->s, $this->p, $eq - $this->p);
                $this->p = $eq + 1;
                $val = $this->value();
                if (array_key_exists($name, $out) || $end === ']') {
                    $isList = true;
                    $list[] = [$name => $val];
                } else {
                    $out[$name] = $val;
                    $list[] = [$name => $val];
                }
            }
            if ($this->p < strlen($this->s) && $this->s[$this->p] === ',') {
                $this->p++;
            }
        }
        return $isList ? $list : $out;
    }

    private function value(): mixed
    {
        $c = $this->s[$this->p] ?? '';
        if ($c === '"') {
            return $this->cstring();
        }
        if ($c === '{') {
            $this->p++;
            $r = $this->results('}');
            $this->p++;
            return $r;
        }
        if ($c === '[') {
            $this->p++;
            $r = $this->results(']');
            $this->p++;
            return array_values($r);
        }
        return '';
    }

    private function cstring(): string
    {
        $s = $this->s;
        if (($s[$this->p] ?? '') !== '"') {
            return '';
        }
        $this->p++;
        $out = '';
        $n = strlen($s);
        while ($this->p < $n) {
            $c = $s[$this->p++];
            if ($c === '"') {
                break;
            }
            if ($c === '\\' && $this->p < $n) {
                $e = $s[$this->p++];
                if ($e >= '0' && $e <= '7') {
                    $oct = $e;
                    while (strlen($oct) < 3 && $this->p < $n && $s[$this->p] >= '0' && $s[$this->p] <= '7') {
                        $oct .= $s[$this->p++];
                    }
                    $out .= chr(octdec($oct) & 255);
                    continue;
                }
                $out .= match ($e) { 'n' => "\n", 't' => "\t", 'r' => "\r", 'e' => "\e", 'a' => "\x07", 'b' => "\x08", 'f' => "\f", 'v' => "\v", default => $e };
                continue;
            }
            $out .= $c;
        }
        return $out;
    }
}
