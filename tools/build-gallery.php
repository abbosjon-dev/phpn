<?php
// Builds the examples of the docs gallery and playground for the browser (WebAssembly) into docs/demos/:
//   <id>.js + <id>.wasm         console programs and single-file UI programs (run by docs/assets/playground/phpn-run.js)
//   apps/<id>/index.html ...    project apps (examples/gallery, examples/tasks): complete pages, shown in an iframe
//   examples.json               the list, with each example's source (read by docs/assets/playground/playground.js)
//   config.json                 {"server": "$PHPN_PLAYGROUND_URL"}: the compile service the playground uses by default
//
//   php tools/build-gallery.php [--out docs/demos] [-j 4] [--only hello,calculator] [--keep-going]
//
// Needs emscripten (and the wasm PCRE2/SQLite libraries, docs/platforms/web.md). CI: .github/workflows/docs.yml.
// docs/demos/ is not committed (.gitignore): the docs work without it, the demos then say they are not built.

declare(strict_types=1);

const EXAMPLES = [
    // id => [kind, path, title, description]
    'hello' => ['console', 'examples/hello.php', 'Hello', 'Strings, arrays, closures and printf.'],
    'types' => ['console', 'examples/types.php', 'Types', 'Parameter, return and property types, union and nullable types; type errors.'],
    'shop' => ['console', 'examples/shop.php', 'Shop', 'Classes, interfaces, inheritance and exceptions.'],
    'orders' => ['console', 'examples/orders.php', 'Orders', 'A trait, an enum and a generator processing an order stream lazily.'],
    'syntax' => ['console', 'examples/syntax.php', 'Syntax tour', 'References, named arguments, an anonymous class, first-class callables, ArrayAccess.'],
    'log_analysis' => ['console', 'examples/log_analysis.php', 'Log analysis', 'Regular expressions (PCRE2), dates, JSON and UTF-8 on a server log.'],
    'bench' => ['console', 'examples/bench.php', 'Benchmark', 'Recursive calls, loops and string building, timed.'],
    'bench_oop' => ['console', 'examples/bench_oop.php', 'Benchmark (objects)', 'Object allocation and method calls, timed.'],
    'calculator' => ['ui', 'examples/calculator.php', 'Calculator', 'Custom widgets drawn by PHP code (Phpn\\Ui).'],
    'tasks_gui' => ['ui', 'examples/tasks_gui.php', 'Task list', 'A small desktop-style app built from Phpn\\Ui widgets.'],
    'contacts' => ['ui', 'examples/contacts.php', 'Contacts', 'A 10,000-row virtual list, animation and a dark theme.'],
    'gallery' => ['app', 'examples/gallery', 'Widget gallery', 'Every widget of the UI library, light and dark, in one project (views/*.tpl).'],
    'tasks' => ['app', 'examples/tasks', 'Tasks app', 'The Tasks app: SQLite in IndexedDB, stores, forms, i18n.'],
];

$root = dirname(__DIR__);
$args = array_slice($argv, 1);
$out = "$root/docs/demos";
$jobs = 2;
$only = null;
$keepGoing = false;
while ($args) {
    $a = array_shift($args);
    match ($a) {
        '--out' => $out = (string)array_shift($args),
        '-j' => $jobs = max(1, (int)array_shift($args)),
        '--only' => $only = explode(',', (string)array_shift($args)),
        '--keep-going' => $keepGoing = true,
        default => exit("usage: php tools/build-gallery.php [--out dir] [-j N] [--only a,b] [--keep-going]\n"),
    };
}
is_dir($out) || mkdir($out, 0777, true);
$out = realpath($out);

$manifestFile = "$out/examples.json";
$old = is_file($manifestFile) ? (json_decode((string)file_get_contents($manifestFile), true)['examples'] ?? []) : [];
$previous = array_column($old, null, 'id');

// the build queue: one `phpn build` process per example, $jobs at a time
$queue = [];
foreach (EXAMPLES as $id => [$kind, $path]) {
    if ($only !== null && !in_array($id, $only, true)) {
        continue;
    }
    $target = $kind === 'app' ? "$out/apps/$id/index.html" : "$out/$id.js";
    if ($kind === 'app') {
        is_dir("$out/apps/$id") || mkdir("$out/apps/$id", 0777, true);
    }
    $queue[$id] = [PHP_BINARY, "$root/bin/phpn", 'build', "$root/$path", '--target', 'web', '-o', $target];
}
// console and UI programs: one ASYNCIFY build (<id>.js + <id>.wasm), as the compile service makes, because
// playground.js hands exactly that pair to phpn-run.js. By default a program that suspends (a generator, a UI)
// would get a JSPI and an ASYNCIFY build with <id>.js as a loader and no <id>.wasm. Apps are complete pages and
// keep both builds (the page picks one).
$programEnv = getenv();
$programEnv['PHPN_WEB_JSPI'] = '0';
unset($programEnv['PHPN_WEB_ASYNC']);
$results = [];
$running = [];
$t0 = microtime(true);
while ($queue || $running) {
    while ($queue && count($running) < $jobs) {
        $id = array_key_first($queue);
        $cmd = array_shift($queue);
        $log = tempnam(sys_get_temp_dir(), 'phpn-gallery');
        $p = proc_open($cmd, [0 => ['file', '/dev/null', 'r'], 1 => ['file', $log, 'w'], 2 => ['file', $log, 'a']], $pipes, $root,
            EXAMPLES[$id][0] === 'app' ? null : $programEnv);
        $running[$id] = [$p, $log, microtime(true)];
        fwrite(STDERR, "building {$id}…\n");
    }
    foreach ($running as $id => [$p, $log, $start]) {
        $st = proc_get_status($p);
        if ($st['running']) {
            continue;
        }
        proc_close($p);
        $text = trim((string)file_get_contents($log));
        unlink($log);
        $results[$id] = ['code' => $st['exitcode'], 'log' => $text, 'secs' => microtime(true) - $start];
        unset($running[$id]);
        fwrite(STDERR, sprintf("%s %s (%.0fs)%s\n", $st['exitcode'] === 0 ? 'ok    ' : 'FAILED', $id, microtime(true) - $start,
            $st['exitcode'] === 0 ? '' : "\n$text"));
    }
    usleep(200000);
}

$list = [];
$failed = [];
foreach (EXAMPLES as $id => [$kind, $path, $title, $description]) {
    $entry = ['id' => $id, 'kind' => $kind, 'title' => $title, 'description' => $description, 'file' => $path];
    $entry['source'] = (string)file_get_contents("$root/" . ($kind === 'app' ? "$path/main.php" : $path));
    if ($kind === 'app') {
        $entry['page'] = "apps/$id/index.html";
        $wasm = "$out/apps/$id/index.wasm";
    } else {
        $entry['js'] = "$id.js";
        $entry['wasm'] = "$id.wasm";
        $wasm = "$out/$id.wasm";
    }
    if (isset($results[$id])) {
        $entry['built'] = $results[$id]['code'] === 0 && is_file($wasm);
        if (!$entry['built']) {
            $entry['error'] = 'build failed';
            $failed[] = $id;
            if ($results[$id]['code'] === 0) {
                fwrite(STDERR, "$id: the build did not write $wasm\n");
            }
        }
    } else {
        $entry['built'] = (bool)($previous[$id]['built'] ?? false) && is_file($wasm);   // --only: keep the others
    }
    $entry['wasm_bytes'] = is_file($wasm) ? filesize($wasm) : 0;
    $list[] = $entry;
}
file_put_contents($manifestFile, json_encode(['generated' => gmdate('c'), 'examples' => $list],
    JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n");
file_put_contents("$out/config.json", json_encode(['server' => (string)getenv('PHPN_PLAYGROUND_URL')], JSON_UNESCAPED_SLASHES) . "\n");
fwrite(STDERR, sprintf("%d examples in %s (%.0fs)%s\n", count($list), $out, microtime(true) - $t0,
    $failed ? ', failed: ' . implode(', ', $failed) : ''));
exit($failed && !$keepGoing ? 1 : 0);
