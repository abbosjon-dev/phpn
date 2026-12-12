<?php

declare(strict_types=1);

/**
 * Benchmark suite: real PHP (with and without the opcache JIT) vs phpn native binaries
 * (-O2, -O3) vs phpn WebAssembly under node.
 *
 *   php bench/run.php                      # all programs, all engines found, 5 runs each
 *   php bench/run.php --runs 9             # more runs (the median is reported)
 *   php bench/run.php --only fib,json      # some programs
 *   php bench/run.php --engines php,phpn-O2
 *   php bench/run.php --no-wasm            # skip the (slow to build) WebAssembly engine
 *   php bench/run.php --chart              # also render docs/screenshots/bench.png (php-gd)
 *   php bench/run.php --chart-only         # re-render the chart from bench/results.json
 *
 * Every engine must print exactly what `php program.php` prints (each program ends with a
 * checksum line); a mismatch is reported and that cell is marked as wrong in the table.
 * Runs are interleaved round-robin across engines, so background load hits all engines alike.
 * Wall time, user+sys CPU time and peak RSS come from bench/tools/measure.c (wait4 rusage).
 */

$benchDir = __DIR__;
$root = dirname(__DIR__);
$buildDir = "$benchDir/.build";
$args = array_slice($argv, 1);

function opt(array &$args, string $name, ?string $default = null): ?string
{
    $i = array_search($name, $args, true);
    if ($i === false) {
        return $default;
    }
    $v = $args[$i + 1] ?? null;
    array_splice($args, $i, 2);
    return $v;
}

function flag(array &$args, string $name): bool
{
    $i = array_search($name, $args, true);
    if ($i === false) {
        return false;
    }
    array_splice($args, $i, 1);
    return true;
}

$runs = (int)opt($args, '--runs', '5');
$only = opt($args, '--only');
$enginesOpt = opt($args, '--engines');
$noWasm = flag($args, '--no-wasm');
$chart = flag($args, '--chart');
$chartOnly = flag($args, '--chart-only');
$jsonOut = opt($args, '--json', "$benchDir/results.json");
$pngOut = opt($args, '--png', "$root/docs/screenshots/bench.png");
if ($args) {
    fwrite(STDERR, 'unknown arguments: ' . implode(' ', $args) . "\n");
    exit(2);
}

if ($chartOnly) {
    $data = json_decode((string)file_get_contents($jsonOut), true);
    renderChart($data, $pngOut);
    exit(0);
}

@mkdir($buildDir, 0777, true);

// ---------------------------------------------------------------- tools

$measure = "$buildDir/measure";
if (!is_file($measure) || filemtime($measure) < filemtime("$benchDir/tools/measure.c")) {
    exec('cc -O2 -o ' . escapeshellarg($measure) . ' ' . escapeshellarg("$benchDir/tools/measure.c") . ' 2>&1', $o, $c);
    if ($c !== 0) {
        fwrite(STDERR, "cannot build bench/tools/measure.c:\n" . implode("\n", $o) . "\n");
        exit(1);
    }
}

/** runs a command, returns [stdout, wall s, cpu s, peak RSS KB, exit code] */
function measure(string $measure, array $cmd, array $env = []): array
{
    $spec = [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w'], 3 => ['pipe', 'w']];
    $p = proc_open(array_merge([$measure], $cmd), $spec, $pipes, null, $env ? array_merge(getenv(), $env) : null);
    $out = stream_get_contents($pipes[1]);
    $err = stream_get_contents($pipes[2]);
    $stat = trim((string)stream_get_contents($pipes[3]));
    foreach ($pipes as $pp) {
        fclose($pp);
    }
    proc_close($p);
    $f = explode(' ', $stat);
    if (count($f) < 4) {
        return [$out . $err, 0.0, 0.0, 0, 255];
    }
    return [$out, (float)$f[0], (float)$f[3], (int)$f[1], (int)$f[2]];
}

function median(array $xs): float
{
    sort($xs);
    $n = count($xs);
    return $n % 2 ? $xs[intdiv($n, 2)] : ($xs[$n / 2 - 1] + $xs[$n / 2]) / 2;
}

// ---------------------------------------------------------------- engines

// the PHP to compare against: $PHPN_PHP, else the newest /opt/php*\/bin/php, else php from PATH (tests/refphp.php)
require dirname(__DIR__) . '/tests/refphp.php';
$phpBin = phpnRefPhp();
$phpVersion = trim((string)shell_exec(escapeshellarg($phpBin) . ' -r ' . escapeshellarg('echo PHP_VERSION;') . ' 2>/dev/null')) ?: PHP_VERSION;
$jitArgs = ['-d', 'opcache.enable_cli=1', '-d', 'opcache.jit=tracing', '-d', 'opcache.jit_buffer_size=64M'];
$jitOk = trim((string)shell_exec(escapeshellarg($phpBin) . ' ' . implode(' ', array_map('escapeshellarg', $jitArgs))
    . ' -r ' . escapeshellarg('echo (function_exists("opcache_get_status") && (opcache_get_status(false)["jit"]["on"] ?? false)) ? 1 : 0;') . ' 2>/dev/null')) === '1';
$node = trim((string)shell_exec('command -v node 2>/dev/null'));
$emcc = trim((string)shell_exec('command -v emcc 2>/dev/null'));
if ($emcc === '' && is_file('/opt/emsdk/upstream/emscripten/emcc')) {
    $emcc = '/opt/emsdk/upstream/emscripten/emcc'; // phpn finds the emsdk itself
}

$engines = [
    'php' => ['label' => 'PHP ' . $phpVersion, 'ok' => true],
    'php-jit' => ['label' => 'PHP + JIT', 'ok' => $jitOk, 'why' => 'opcache JIT not available'],
    'phpn-O2' => ['label' => 'phpn -O2', 'ok' => true],
    'phpn-O3' => ['label' => 'phpn -O3', 'ok' => true],
    'wasm' => ['label' => 'phpn wasm (node)', 'ok' => !$noWasm && $node !== '' && $emcc !== '', 'why' => $noWasm ? '--no-wasm' : 'node or emscripten not found'],
];
if ($enginesOpt !== null) {
    $want = explode(',', $enginesOpt);
    foreach ($engines as $k => &$e) {
        if (!in_array($k, $want, true)) {
            $e['ok'] = false;
            $e['why'] = 'not selected';
        }
    }
    unset($e);
}
foreach ($engines as $k => $e) {
    if (!$e['ok']) {
        echo "skip engine $k: {$e['why']}\n";
    }
}
$active = array_keys(array_filter($engines, fn ($e) => $e['ok']));

// ---------------------------------------------------------------- programs

$programs = glob("$benchDir/programs/*.php");
sort($programs);
if ($only !== null) {
    $sel = explode(',', $only);
    $programs = array_values(array_filter($programs, fn ($p) => in_array(basename($p, '.php'), $sel, true)));
}

$results = [];
$phpn = "$root/bin/phpn";
foreach ($programs as $file) {
    $name = basename($file, '.php');
    echo "== $name\n";
    // the reference output
    exec(escapeshellarg($phpBin) . ' ' . escapeshellarg($file) . ' 2>&1', $refOut, $refCode);
    $expected = implode("\n", $refOut) . "\n";
    $refOut = [];
    // programs/<name>.expected: the output every engine must print (checks the reference PHP too)
    if (is_file("$benchDir/programs/$name.expected") && file_get_contents("$benchDir/programs/$name.expected") !== $expected) {
        echo "  php: OUTPUT DIFFERS FROM programs/$name.expected\n    actual: " . trim(substr($expected, 0, 500)) . "\n";
        $expected = (string)file_get_contents("$benchDir/programs/$name.expected");
    }
    $r = ['expected' => trim($expected), 'engines' => []];
    $cmds = [];
    foreach ($active as $eng) {
        $build = null;
        $cmd = null;
        $env = [];
        if ($eng === 'php') {
            $cmd = [$phpBin, $file];
        } elseif ($eng === 'php-jit') {
            $cmd = array_merge([$phpBin], $jitArgs, [$file]);
        } else {
            [$flags, $out, $run] = match ($eng) {
                'phpn-O2' => [['-O2'], "$buildDir/{$name}_O2", null],
                'phpn-O3' => [['-O3'], "$buildDir/{$name}_O3", null],
                'wasm' => [['--target', 'web'], "$buildDir/{$name}_wasm.js", $node],
            };
            $t0 = microtime(true);
            exec(implode(' ', array_map('escapeshellarg', array_merge([$phpBin, $phpn, 'build', $file, '-o', $out], $flags))) . ' 2>&1', $bo, $bc);
            $build = ['seconds' => round(microtime(true) - $t0, 2), 'ok' => $bc === 0];
            if ($bc !== 0) {
                echo "  $eng: BUILD FAILED\n    " . implode("\n    ", array_slice($bo, 0, 10)) . "\n";
                $r['engines'][$eng] = ['build' => $build, 'error' => implode("\n", $bo)];
                $bo = [];
                continue;
            }
            $bo = [];
            $size = filesize($out) + (is_file(preg_replace('/\.js$/', '.wasm', $out)) && $eng === 'wasm' ? filesize(preg_replace('/\.js$/', '.wasm', $out)) : 0);
            if ($eng === 'wasm' && is_file(preg_replace('/\.js$/', '.asyncify.wasm', $out))) {
                // a program that blocks: a JSPI and an ASYNCIFY build behind a loader (the size of the ASYNCIFY one)
                $size = filesize(preg_replace('/\.js$/', '.asyncify.js', $out)) + filesize(preg_replace('/\.js$/', '.asyncify.wasm', $out));
            }
            $build['bytes'] = $size;
            $cmd = $run !== null ? [$run, $out] : [$out];
            if ($eng === 'wasm') {
                $env = ['PHPN_WEB_NODE' => '1'];
            }
        }
        $cmds[$eng] = [$cmd, $env];
        $r['engines'][$eng] = ['build' => $build, 'wall' => [], 'cpu' => [], 'rss' => []];
    }
    // warm-up run (also checks the output), then interleaved timed runs
    foreach ($cmds as $eng => [$cmd, $env]) {
        [$out, , , , $code] = measure($measure, $cmd, $env);
        $r['engines'][$eng]['correct'] = $out === $expected && $code === 0;
        if (!$r['engines'][$eng]['correct']) {
            echo "  $eng: OUTPUT MISMATCH (exit $code)\n    expected: " . trim($expected) . "\n    actual:   " . trim(substr($out, 0, 500)) . "\n";
            $r['engines'][$eng]['actual'] = trim(substr($out, 0, 2000));
        }
    }
    for ($i = 0; $i < $runs; $i++) {
        foreach ($cmds as $eng => [$cmd, $env]) {
            [, $wall, $cpu, $rss] = measure($measure, $cmd, $env);
            $r['engines'][$eng]['wall'][] = $wall;
            $r['engines'][$eng]['cpu'][] = $cpu;
            $r['engines'][$eng]['rss'][] = $rss;
        }
    }
    foreach ($cmds as $eng => $_) {
        $e = &$r['engines'][$eng];
        $e['wall_median'] = round(median($e['wall']), 4);
        $e['cpu_median'] = round(median($e['cpu']), 4);
        $e['rss_kb'] = max($e['rss']);
        printf("  %-8s %8.1f ms  cpu %8.1f ms  rss %7.1f MB%s\n", $eng, $e['wall_median'] * 1000, $e['cpu_median'] * 1000,
            $e['rss_kb'] / 1024, $e['correct'] ? '' : '  (WRONG OUTPUT)');
        unset($e);
    }
    $results[$name] = $r;
}

// ---------------------------------------------------------------- report

$machine = [
    'cpu' => trim((string)shell_exec("grep -m1 'model name' /proc/cpuinfo | cut -d: -f2")),
    'cores' => (int)trim((string)shell_exec('nproc')),
    'kernel' => php_uname('s') . ' ' . php_uname('r') . ' ' . php_uname('m'),
    'php' => $phpVersion,
    'cc' => trim((string)shell_exec('cc --version 2>/dev/null | head -1')),
    'node' => $node !== '' ? trim((string)shell_exec('node --version')) : null,
    'emcc' => $emcc !== '' ? trim((string)shell_exec(escapeshellarg($emcc) . ' --version 2>/dev/null | head -1')) : null,
];
$data = [
    'date' => date('Y-m-d'),
    'runs' => $runs,
    'machine' => $machine,
    'engines' => array_map(fn ($e) => $e['label'], array_intersect_key($engines, array_flip($active))),
    'results' => $results,
];
file_put_contents($jsonOut, json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");

echo "\n" . markdownTable($data) . "\n";
echo "results: " . (str_starts_with($jsonOut, "$root/") ? substr($jsonOut, strlen($root) + 1) : $jsonOut) . "\n";
if ($chart) {
    renderChart($data, $pngOut);
}

function markdownTable(array $data): string
{
    $engines = array_keys($data['engines']);
    $head = '| Program | ' . implode(' | ', array_map(fn ($e) => $data['engines'][$e], $engines)) . " |\n";
    $head .= '|---|' . str_repeat('---:|', count($engines)) . "\n";
    $time = $head;
    $mem = $head;
    $geo = array_fill_keys($engines, []);
    foreach ($data['results'] as $name => $r) {
        $base = $r['engines']['php']['wall_median'] ?? null;
        $trow = "| $name |";
        $mrow = "| $name |";
        foreach ($engines as $e) {
            $x = $r['engines'][$e] ?? null;
            if ($x === null || !isset($x['wall_median'])) {
                $trow .= ' build failed |';
                $mrow .= ' – |';
                continue;
            }
            $cell = sprintf('%.0f ms', $x['wall_median'] * 1000);
            if ($base && $e !== 'php') {
                $ratio = $base / $x['wall_median'];
                $cell .= sprintf(' (%s)', $ratio >= 1 ? sprintf('%.1f× faster', $ratio) : sprintf('%.1f× slower', 1 / $ratio));
                $geo[$e][] = $ratio;
            }
            if (!$x['correct']) {
                $cell .= ' **wrong output**';
            }
            $trow .= " $cell |";
            $mrow .= sprintf(' %.1f MB |', $x['rss_kb'] / 1024);
        }
        $time .= "$trow\n";
        $mem .= "$mrow\n";
    }
    $grow = '| **geometric mean** |';
    foreach ($engines as $e) {
        if ($e === 'php' || !$geo[$e]) {
            $grow .= ' 1.0× |';
            continue;
        }
        $g = exp(array_sum(array_map('log', $geo[$e])) / count($geo[$e]));
        $grow .= sprintf(' **%s** |', $g >= 1 ? sprintf('%.2f× faster', $g) : sprintf('%.2f× slower', 1 / $g));
    }
    $time .= "$grow\n";
    return "Wall time (median of {$data['runs']} runs; ratio vs PHP without JIT):\n\n$time\nPeak RSS (max over runs):\n\n$mem";
}

// ---------------------------------------------------------------- chart

/** grouped horizontal bars: speed relative to PHP (log scale), one group per program */
function renderChart(array $data, string $png): void
{
    if (!function_exists('imagecreatetruecolor')) {
        fwrite(STDERR, "php-gd is not available: no chart\n");
        return;
    }
    $engines = array_keys($data['engines']);
    $names = array_keys($data['results']);
    $font = null;
    foreach (['/usr/share/fonts/truetype/dejavu/DejaVuSans.ttf', '/usr/share/fonts/truetype/liberation/LiberationSans-Regular.ttf',
        '/usr/share/fonts/TTF/DejaVuSans.ttf', '/System/Library/Fonts/Supplemental/Arial.ttf'] as $f) {
        if (is_file($f) && function_exists('imagettftext')) {
            $font = $f;
            break;
        }
    }
    $palette = ['php' => [0x77, 0x7B, 0xB4], 'php-jit' => [0x4F, 0x5B, 0x93], 'phpn-O2' => [0x7C, 0x3A, 0xED],
        'phpn-O3' => [0xA7, 0x8B, 0xFA], 'wasm' => [0x10, 0xB9, 0x81]];
    $barH = 14;
    $gap = 3;
    $groupGap = 18;
    $left = 130;
    $right = 40;
    $top = 70;
    $plotW = 760;
    $groupH = count($engines) * ($barH + $gap) - $gap;
    $H = $top + count($names) * ($groupH + $groupGap) + 60;
    $W = $left + $plotW + $right;
    $im = imagecreatetruecolor($W, $H);
    imageantialias($im, true);
    $white = imagecolorallocate($im, 255, 255, 255);
    $ink = imagecolorallocate($im, 0x1F, 0x29, 0x37);
    $muted = imagecolorallocate($im, 0x6B, 0x72, 0x80);
    $grid = imagecolorallocate($im, 0xE5, 0xE7, 0xEB);
    $axis = imagecolorallocate($im, 0x9C, 0xA3, 0xAF);
    imagefilledrectangle($im, 0, 0, $W, $H, $white);
    $text = function (int $x, int $y, string $s, int $color, float $size = 10, string $align = 'left') use ($im, $font) {
        if ($font === null) {
            $w = strlen($s) * imagefontwidth(3);
            $x = $align === 'right' ? $x - $w : ($align === 'center' ? $x - intdiv($w, 2) : $x);
            imagestring($im, 3, $x, $y - 11, $s, $color);
            return;
        }
        $b = imagettfbbox($size, 0, $font, $s);
        $w = $b[2] - $b[0];
        $x = $align === 'right' ? $x - $w : ($align === 'center' ? $x - intdiv($w, 2) : $x);
        imagettftext($im, $size, 0, $x, $y, $color, $font, $s);
    };
    // log2 scale covering every ratio, at least 1/2x .. 2x
    $ratios = [];
    foreach ($data['results'] as $r) {
        $base = $r['engines']['php']['wall_median'] ?? null;
        foreach ($r['engines'] as $x) {
            if ($base && !empty($x['wall_median'])) {
                $ratios[] = $base / $x['wall_median'];
            }
        }
    }
    $minL = max(-5, min(-1, (int)floor(log(min($ratios ?: [1]), 2))));
    $maxL = min(6, max(1, (int)ceil(log(max($ratios ?: [1]), 2))));
    $xOf = fn (float $ratio) => $left + (int)round((log(max(min($ratio, 2 ** $maxL), 2 ** $minL), 2) - $minL) / ($maxL - $minL) * $plotW);
    $text($left, 24, 'Speed relative to ' . $data['engines']['php'] . ' without JIT (longer right = faster, log scale)', $ink, 12);
    $text($left, 44, $data['machine']['cpu'] . ', median of ' . $data['runs'] . ' runs, ' . $data['date'], $muted, 9);
    $plotBottom = $H - 50;
    for ($l = $minL; $l <= $maxL; $l++) {
        $x = $xOf(2 ** $l);
        imageline($im, $x, $top - 6, $x, $plotBottom, $l === 0 ? $axis : $grid);
        $label = $l >= 0 ? (2 ** $l) . '×' : '1/' . (2 ** -$l) . '×';
        $text($x, $plotBottom + 16, $label, $muted, 9, 'center');
    }
    $y = $top;
    foreach ($names as $name) {
        $r = $data['results'][$name];
        $base = $r['engines']['php']['wall_median'] ?? null;
        $text($left - 10, $y + intdiv($groupH, 2) + 5, $name, $ink, 10, 'right');
        foreach ($engines as $e) {
            $x = $r['engines'][$e] ?? null;
            if ($base && $x !== null && isset($x['wall_median']) && $x['wall_median'] > 0) {
                $ratio = $base / $x['wall_median'];
                [$cr, $cg, $cb] = $palette[$e] ?? [0x99, 0x99, 0x99];
                $col = imagecolorallocate($im, $cr, $cg, $cb);
                // bars grow from the 1× line: right = faster than PHP, left = slower
                $x0 = $xOf(1.0);
                $x1 = $xOf($ratio);
                imagefilledrectangle($im, min($x0, $x1), $y, max($x0, $x1, min($x0, $x1) + 2), $y + $barH - 1, $col);
                $label = sprintf('%.2f×', $ratio);
                if ($ratio >= 1) {
                    $text(max($x1, $x0 + 2) + 4, $y + $barH - 3, $label, $muted, 8);
                } else {
                    $text($x1 - 4, $y + $barH - 3, $label, $muted, 8, 'right');
                }
            }
            $y += $barH + $gap;
        }
        $y += $groupGap - $gap;
    }
    // legend
    $lx = $left;
    $ly = $H - 18;
    foreach ($engines as $e) {
        [$cr, $cg, $cb] = $palette[$e] ?? [0x99, 0x99, 0x99];
        imagefilledrectangle($im, $lx, $ly - 9, $lx + 11, $ly + 1, imagecolorallocate($im, $cr, $cg, $cb));
        $text($lx + 16, $ly, $data['engines'][$e], $ink, 9);
        $lx += 34 + (int)(strlen($data['engines'][$e]) * 6.5);
    }
    @mkdir(dirname($png), 0777, true);
    imagepng($im, $png);
    echo 'chart: ' . $png . "\n";
}
