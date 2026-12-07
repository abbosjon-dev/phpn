<?php

declare(strict_types=1);

/**
 * Scripted Language Server Protocol session against `phpn lsp` on the fixture project tests/lsp/:
 * diagnostics, hover, definition, completion, signature help, symbols, references, rename — .php and .tpl.
 *
 *   php tests/lsp.php
 */

$root = dirname(__DIR__);
$fx = realpath(__DIR__ . '/lsp');
$proc = proc_open([PHP_BINARY, "$root/bin/phpn", 'lsp'], [['pipe', 'r'], ['pipe', 'w'], STDERR], $pipes, $fx, getenv() + ['PHPN_LSP_DEBOUNCE' => '0.2']);
stream_set_blocking($pipes[1], false);
$buf = '';
$id = 0;
$notes = [];
$failures = 0;
$passed = 0;

function uri(string $rel): string
{
    global $fx;
    return 'file://' . $fx . '/' . $rel;
}

function sendMsg(array $m): void
{
    global $pipes;
    $json = json_encode(['jsonrpc' => '2.0'] + $m, JSON_UNESCAPED_SLASHES);
    fwrite($pipes[0], 'Content-Length: ' . strlen($json) . "\r\n\r\n" . $json);
    fflush($pipes[0]);
}

function readOne(float $timeout): ?array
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
        if (microtime(true) > $end) {
            return null;
        }
        $r = [$pipes[1]];
        $w = $e = null;
        stream_select($r, $w, $e, 0, 100000);
        $c = fread($pipes[1], 1 << 16);
        if ($c !== false) {
            $buf .= $c;
        }
    }
}

function req(string $method, array $params, float $timeout = 60): mixed
{
    global $id, $notes;
    $my = ++$id;
    sendMsg(['id' => $my, 'method' => $method, 'params' => $params]);
    while (($m = readOne($timeout)) !== null) {
        if (($m['id'] ?? null) === $my) {
            if (isset($m['error'])) {
                return ['__error' => $m['error']];
            }
            return $m['result'];
        }
        $notes[] = $m;
    }
    throw new RuntimeException("no response to $method");
}

function note(string $method, array $params): void
{
    sendMsg(['method' => $method, 'params' => $params]);
}

/** wait for publishDiagnostics for $uri matching $pred */
function diagnostics(string $uri, callable $pred, float $timeout = 60): ?array
{
    global $notes;
    $end = microtime(true) + $timeout;
    while (microtime(true) < $end) {
        foreach ($notes as $i => $n) {
            if (($n['method'] ?? '') === 'textDocument/publishDiagnostics' && $n['params']['uri'] === $uri) {
                unset($notes[$i]);
                if ($pred($n['params']['diagnostics'])) {
                    return $n['params']['diagnostics'];
                }
            }
        }
        $m = readOne(0.5);
        if ($m !== null) {
            $notes[] = $m;
        }
    }
    return null;
}

function check(string $what, bool $ok, mixed $got = null): void
{
    global $failures, $passed;
    $ok ? $passed++ : $failures++;
    echo ($ok ? 'ok   ' : 'FAIL ') . $what . (!$ok && $got !== null ? ': ' . substr(json_encode($got, JSON_UNESCAPED_SLASHES), 0, 1500) : '') . "\n";
}

function openDoc(string $rel, ?string $text = null): string
{
    global $fx;
    $u = uri($rel);
    note('textDocument/didOpen', ['textDocument' => ['uri' => $u, 'languageId' => str_ends_with($rel, '.tpl') ? 'phpn-tpl' : 'php', 'version' => 1,
        'text' => $text ?? file_get_contents("$fx/$rel")]]);
    return $u;
}

/** position of the $n-th occurrence of $needle (+ $delta characters) in a fixture file */
function fxpos(string $rel, string $needle, int $delta = 0, int $n = 1): array
{
    global $fx;
    $lines = file("$fx/$rel");
    foreach ($lines as $i => $l) {
        $off = -1;
        while (($off = strpos($l, $needle, $off + 1)) !== false) {
            if (--$n === 0) {
                return ['line' => $i, 'character' => $off + $delta];
            }
        }
    }
    throw new RuntimeException("$needle not in $rel");
}

function hoverText(string $rel, string $needle, int $delta = 1, int $n = 1): string
{
    $h = req('textDocument/hover', ['textDocument' => ['uri' => uri($rel)], 'position' => fxpos($rel, $needle, $delta, $n)]);
    return is_array($h) ? (string)($h['contents']['value'] ?? '') : '';
}

function defAt(string $rel, string $needle, int $delta = 1, int $n = 1): ?array
{
    $d = req('textDocument/definition', ['textDocument' => ['uri' => uri($rel)], 'position' => fxpos($rel, $needle, $delta, $n)]);
    if (is_array($d) && isset($d[0])) {
        $d = $d[0];
    }
    return is_array($d) && isset($d['uri']) ? $d : null;
}

function labels(mixed $res): array
{
    $items = is_array($res) && isset($res['items']) ? $res['items'] : (is_array($res) ? $res : []);
    return array_map(fn ($i) => $i['label'], $items);
}

function complete(string $uri, array $pos): array
{
    return labels(req('textDocument/completion', ['textDocument' => ['uri' => $uri], 'position' => $pos]));
}

try {
    $init = req('initialize', ['processId' => getmypid(), 'rootUri' => 'file://' . $fx, 'capabilities' => new stdClass()], 120);
    $caps = $init['capabilities'] ?? [];
    check('initialize: capabilities', !empty($caps['hoverProvider']) && !empty($caps['definitionProvider']) && isset($caps['completionProvider'])
        && !empty($caps['renameProvider']) && isset($caps['signatureHelpProvider']), $caps);
    note('initialized', []);

    // ---- diagnostics
    $main = openDoc('main.php');
    $d = diagnostics($main, fn ($ds) => true);
    check('main.php: no diagnostics', $d === [], $d);
    $bad = openDoc('bad.php');
    $d = diagnostics($bad, fn ($ds) => count($ds) >= 1);
    $msgs = array_column((array)$d, 'message');
    $warn = array_values(array_filter((array)$d, fn ($x) => $x['severity'] === 2));
    check('bad.php: eval() of run-time code is a hint, not a warning', (bool)array_filter((array)$d, fn ($x) => str_contains($x['message'], 'eval()') && $x['severity'] === 3), $d);
    check('bad.php: no unsupported warning for eval or dynamic include', !array_filter((array)$d, fn ($x) => ($x['code'] ?? '') === 'unsupported'), $d);
    check('bad.php: $$name is supported now (no warning)', !array_filter($msgs, fn ($m) => stripos($m, 'variable variables') !== false), $d);
    $ev = array_values(array_filter((array)$d, fn ($x) => str_contains($x['message'], 'eval()')))[0] ?? null;
    check('bad.php: range of eval', $ev !== null && $ev['range']['start'] === ['line' => 4, 'character' => 5], $ev);
    $first = $d;
    $hasErr = fn ($ds) => (bool)array_filter((array)$ds, fn ($x) => $x['severity'] === 1);
    $d = $hasErr($first) ? $first : diagnostics($bad, $hasErr); // the full check may already be in the first publish
    check('bad.php: compile error from phpn check', (bool)array_filter((array)$d, fn ($x) => $x['severity'] === 1 && str_contains($x['message'], 'undefined function')), $d);
    // an unsaved edit with a syntax error, then fixed
    note('textDocument/didChange', ['textDocument' => ['uri' => $main, 'version' => 2], 'contentChanges' => [['text' => "<?php\n\$x = ;\n"]]]);
    $d = diagnostics($main, fn ($ds) => count($ds) > 0);
    check('didChange: syntax error at line 2', ($d[0]['range']['start']['line'] ?? -1) === 1 && $d[0]['severity'] === 1, $d);
    note('textDocument/didChange', ['textDocument' => ['uri' => $main, 'version' => 3], 'contentChanges' => [['text' => "<?php\necho undefined_fn(1);\n"]]]);
    $d = diagnostics($main, fn ($ds) => (bool)array_filter($ds, fn ($x) => str_contains($x['message'], 'undefined function')));
    check('debounced full check: undefined function (unsaved buffer)', $d !== null && $d[0]['range']['start']['line'] === 1 && $d[0]['range']['start']['character'] === 5, $d);
    note('textDocument/didChange', ['textDocument' => ['uri' => $main, 'version' => 4], 'contentChanges' => [['text' => file_get_contents("$fx/main.php")]]]);
    $d = diagnostics($main, fn ($ds) => $ds === []);
    check('fixed: diagnostics cleared', $d === [], $d);

    // ---- hover
    $h = hoverText('main.php', 'total(2', 1);
    check('hover: user function signature + docblock', str_contains($h, 'function total(int $a, int $b): int') && str_contains($h, 'Sum of two integers'), $h);
    $h = hoverText('main.php', '$sum = ', 2);
    check('hover: type + phpn native storage of a local', str_contains($h, 'int $sum') && str_contains($h, 'kept in a register'), $h);
    $h = hoverText('main.php', '$task = ', 2);
    check('hover: variable type from assignment (method return type)', str_contains($h, 'Task $task'), $h);
    $h = hoverText('main.php', 'finish();', 1);
    check('hover: method signature', str_contains($h, 'public function finish(): static') && str_contains($h, 'Mark the task as done'), $h);
    $h = hoverText('main.php', 'strlen(', 1);
    check('hover: builtin signature', str_contains($h, 'strlen(string $string): int') && str_contains($h, 'phpn builtin'), $h);
    $h = hoverText('main.php', '$t->title', 1);
    check('hover: foreach element type from @var list<Task>', str_contains($h, 'Task $t'), $h);
    $h = hoverText('main.php', '->title;', 3);
    check('hover: promoted property', str_contains($h, 'public string $title'), $h);
    $h = hoverText('main.php', 'TaskStore();', 1);
    check('hover: class', str_contains($h, 'class App\\Stores\\TaskStore'), $h);

    // ---- definition
    $d = defAt('main.php', 'total(2', 1);
    check('definition: function', $d !== null && $d['uri'] === $main && $d['range']['start']['line'] === 9, $d);
    $d = defAt('main.php', 'finish();', 1);
    check('definition: method in another file', $d !== null && str_ends_with($d['uri'], 'app/Models/Task.php') && $d['range']['start']['line'] === 17, $d);
    $d = defAt('main.php', 'TaskStore();', 2);
    check('definition: class', $d !== null && str_ends_with($d['uri'], 'app/Stores/TaskStore.php') && $d['range']['start']['line'] === 6, $d);
    $d = defAt('main.php', 'echo $task', 7);
    check('definition: variable -> first assignment', $d !== null && $d['range']['start']['line'] === 16, $d);
    $d = defAt('main.php', '->tasks as', 3);
    check('definition: property', $d !== null && str_ends_with($d['uri'], 'TaskStore.php') && $d['range']['start']['line'] === 9, $d);

    // ---- completion
    $edit = "<?php\nuse App\\Stores\\TaskStore;\n\$s = new TaskStore();\nTaskSt\n\$s->add('a')->la\nstr_re\n\$s->\n\$s->first()->\n";
    note('textDocument/didChange', ['textDocument' => ['uri' => $main, 'version' => 5], 'contentChanges' => [['text' => $edit]]]);
    $c = complete($main, ['line' => 6, 'character' => 4]);
    check('completion: members after ->', in_array('add', $c, true) && in_array('tasks', $c, true) && in_array('remaining', $c, true), $c);
    $c = complete($main, ['line' => 7, 'character' => 13]);
    check('completion: members of a nullable return type', in_array('finish', $c, true) && in_array('label', $c, true), $c);
    $c = complete($main, ['line' => 3, 'character' => 6]);
    check('completion: classes', in_array('TaskStore', $c, true), $c);
    $c = complete($main, ['line' => 4, 'character' => 16]);
    check('completion: prefix filter on a chain', $c === ['label'], $c);
    $res = req('textDocument/completion', ['textDocument' => ['uri' => $main], 'position' => ['line' => 5, 'character' => 6]]);
    $items = $res['items'] ?? [];
    $sr = array_values(array_filter($items, fn ($i) => $i['label'] === 'str_repeat'))[0] ?? null;
    check('completion: builtins with signatures', $sr !== null && str_contains($sr['detail'] ?? '', '$times'), $sr);
    note('textDocument/didChange', ['textDocument' => ['uri' => $main, 'version' => 6], 'contentChanges' => [['text' => "<?php\nTask::\n\$x = new Ta\n"]]]);
    $c = complete($main, ['line' => 1, 'character' => 6]);
    check('completion: static members after ::', in_array('PRIORITIES', $c, true) && in_array('class', $c, true), $c);
    $res = req('textDocument/completion', ['textDocument' => ['uri' => $main], 'position' => ['line' => 2, 'character' => 11]]);
    $task = array_values(array_filter($res['items'] ?? [], fn ($i) => $i['label'] === 'Task'))[0] ?? null;
    check('completion: class after new adds a use import', $task !== null && str_contains($task['additionalTextEdits'][0]['newText'] ?? '', 'use App\\Models\\Task;'), $task);
    note('textDocument/didChange', ['textDocument' => ['uri' => $main, 'version' => 7], 'contentChanges' => [['text' => file_get_contents("$fx/main.php")]]]);

    // ---- signature help
    $sh = req('textDocument/signatureHelp', ['textDocument' => ['uri' => $main], 'position' => fxpos('main.php', 'total(2, 3)', 9)]);
    check('signature help: active parameter', ($sh['activeParameter'] ?? -1) === 1 && str_contains($sh['signatures'][0]['label'] ?? '', 'total(int $a, int $b): int'), $sh);
    $sh = req('textDocument/signatureHelp', ['textDocument' => ['uri' => $main], 'position' => fxpos('main.php', "add('Write", 4)]);
    check('signature help: method', str_contains($sh['signatures'][0]['label'] ?? '', 'add(string $title): Task'), $sh);

    // ---- symbols
    $store = openDoc('app/Stores/TaskStore.php');
    $syms = req('textDocument/documentSymbol', ['textDocument' => ['uri' => $store]]);
    $cls = $syms[0] ?? [];
    check('document symbols: class with members', ($cls['name'] ?? '') === 'TaskStore' && in_array('add', array_column($cls['children'] ?? [], 'name'), true)
        && in_array('$tasks', array_column($cls['children'] ?? [], 'name'), true), $syms);
    $ws = req('workspace/symbol', ['query' => 'remain']);
    check('workspace symbols', in_array('remaining', array_column($ws, 'name'), true), $ws);
    $ws = req('workspace/symbol', ['query' => 'TaskCard']);
    check('workspace symbols: templates', in_array('components/TaskCard.tpl', array_column($ws, 'name'), true), $ws);

    // ---- references and rename
    $refs = req('textDocument/references', ['textDocument' => ['uri' => $main], 'position' => fxpos('main.php', 'finish();', 1), 'context' => ['includeDeclaration' => true]]);
    $files = array_map(fn ($r) => basename($r['uri']), $refs);
    check('references: method across files', count($refs) === 3 && in_array('Task.php', $files, true) && count(array_keys($files, 'main.php')) === 2, $refs);
    $r = req('textDocument/rename', ['textDocument' => ['uri' => $main], 'position' => fxpos('main.php', '$sum', 1), 'newName' => 'result']);
    $edits = $r['changes'][$main] ?? [];
    check('rename: local variable (2 edits, function scope only)', count($edits) === 2 && $edits[0]['newText'] === 'result', $r);
    $r = req('textDocument/rename', ['textDocument' => ['uri' => $main], 'position' => fxpos('main.php', 'remaining()', 1), 'newName' => 'left']);
    check('rename: method in declaring file and callers', count($r['changes'] ?? []) === 2 && count($r['changes'][$main] ?? []) === 1, $r);
    $r = req('textDocument/prepareRename', ['textDocument' => ['uri' => $main], 'position' => fxpos('main.php', 'strlen', 1)]);
    check('prepareRename: builtins are refused', isset($r['__error']), $r);

    // ---- templates
    $card = openDoc('views/components/TaskCard.tpl');
    $d = diagnostics($card, fn ($ds) => true);
    check('tpl: no diagnostics', $d === [], $d);
    $c = complete($card, fxpos('views/components/TaskCard.tpl', '{checkbox', 1));
    check('tpl completion: tags (widgets, components)', in_array('checkbox', $c, true) && in_array('card', $c, true), $c);
    $c = complete($card, fxpos('views/components/TaskCard.tpl', 'gap=12', 0));
    check('tpl completion: widget attributes', in_array('gap', $c, true) && in_array('row', $c, true), $c);
    $c = complete($card, fxpos('views/components/TaskCard.tpl', '$task->done', 7));
    check('tpl completion: members of a typed prop', in_array('done', $c, true) && in_array('finish', $c, true), $c);
    $h = hoverText('views/components/TaskCard.tpl', '$task->title', 2);
    check('tpl hover: prop type', str_contains($h, 'Task $task'), $h);
    $d = defAt('views/components/TaskCard.tpl', 'click=toggle', 8);
    check('tpl definition: event -> {script} function', $d !== null && $d['range']['start']['line'] === 11, $d);
    $d = defAt('views/components/TaskCard.tpl', '$task->finish', 8);
    check('tpl definition: method of a prop inside {script}', $d !== null && str_ends_with($d['uri'], 'Task.php'), $d);
    $home = openDoc('views/pages/Home.tpl');
    $d = defAt('views/pages/Home.tpl', '{TaskCard', 2);
    check('tpl definition: component', $d !== null && str_ends_with($d['uri'], 'views/components/TaskCard.tpl'), $d);
    $d = defAt('views/pages/Home.tpl', 'TaskStore as', 2);
    check('tpl definition: store class', $d !== null && str_ends_with($d['uri'], 'TaskStore.php'), $d);
    $d = defAt('views/pages/Home.tpl', 'remaining()', 2);
    check('tpl definition: store method', $d !== null && str_ends_with($d['uri'], 'TaskStore.php') && $d['range']['start']['line'] === 23, $d);
    $h = hoverText('views/pages/Home.tpl', '{TaskCard', 3);
    check('tpl hover: component props', str_contains($h, 'Task $task') && str_contains($h, 'components/TaskCard'), $h);
    $h = hoverText('views/pages/Home.tpl', 'task=$t', 6);
    check('tpl hover: foreach variable typed from list<Task>', str_contains($h, 'Task $t'), $h);
    $c = complete($home, fxpos('views/pages/Home.tpl', '{TaskCard', 10));
    check('tpl completion: component props', in_array('task', $c, true) && in_array('compact', $c, true), $c);
    $sy = req('textDocument/documentSymbol', ['textDocument' => ['uri' => $card]]);
    check('tpl symbols: props, state, store, script functions', array_column($sy, 'name') === ['$task', '$compact', '$store', '$open', 'toggle'], $sy);
    note('textDocument/didChange', ['textDocument' => ['uri' => $home, 'version' => 2], 'contentChanges' => [['text' => "{scaffold}\n{bogus_widget}\n{/scaffold}\n"]]]);
    $d = diagnostics($home, fn ($ds) => count($ds) > 0);
    check('tpl diagnostics: unknown tag on its line', ($d[0]['range']['start']['line'] ?? -1) === 1 && str_contains($d[0]['message'], 'bogus_widget'), $d);
    // classes from styles.php: completion inside class="...", hover on a class name
    note('textDocument/didChange', ['textDocument' => ['uri' => $home, 'version' => 3], 'contentChanges' => [['text' => "{scaffold}\n{text class=\"mt-2 ba\"}hi{/text}\n{/scaffold}\n"]]]);
    $c = complete($home, ['line' => 1, 'character' => 20]);
    check('tpl completion: stylesheet class in class="..."', in_array('badge', $c, true) && !in_array('mt-2', $c, true), $c);
    $c = complete($home, ['line' => 1, 'character' => 15]);
    check('tpl completion: utility classes', in_array('mt-2', $c, true), $c);
    note('textDocument/didChange', ['textDocument' => ['uri' => $home, 'version' => 4], 'contentChanges' => [['text' => "{scaffold}\n{text class=\"badge p-4\"}hi{/text}\n{/scaffold}\n"]]]);
    $h = req('textDocument/hover', ['textDocument' => ['uri' => $home], 'position' => ['line' => 1, 'character' => 15]]);
    $h = (string)($h['contents']['value'] ?? '');
    check('tpl hover: class rules', str_contains($h, '.badge') && str_contains($h, ':hover') && str_contains($h, 'primary_soft'), $h);
    $h = req('textDocument/hover', ['textDocument' => ['uri' => $home], 'position' => ['line' => 1, 'character' => 20]]);
    $h = (string)($h['contents']['value'] ?? '');
    check('tpl hover: utility class', str_contains($h, 'utility') && str_contains($h, '16'), $h);
    $st = openDoc('styles.php', "<?php\nreturn ['.badge' => ['pad");
    $c = complete($st, ['line' => 1, 'character' => 27]);
    check('styles.php completion: properties', in_array('pad_x', $c, true) && !in_array('color', $c, true), $c);

    req('shutdown', []);
    note('exit', []);
} catch (Throwable $e) {
    check('session', false, $e->getMessage() . ' @' . $e->getLine());
}
fclose($pipes[0]);
$status = proc_close($proc);
check('exit code 0 after shutdown', $status === 0, $status);
echo "\n$passed passed, $failures failed\n";
exit($failures ? 1 : 0);
