<?php

declare(strict_types=1);

/**
 * Garbage collector modes compared on the bench programs: every program is built once (native, phpn's default -O2)
 * and run with each PHPN_GC mode, interleaved round-robin, with PHPN_GC_STATS=1.
 *
 *   php bench/gc_modes.php                       # all programs, 5 runs per mode
 *   php bench/gc_modes.php --runs 7 --only orm,json
 *   php bench/gc_modes.php --modes stw,generational
 *   php bench/gc_modes.php --json bench/gc_modes.json
 *
 * Reported (medians): the longest pause, the 99th percentile pause, the total GC time (all pauses), the CPU time
 * (user + sys: includes the write barrier's traps, which no pause counts), the peak RSS, and for the generational
 * modes the number of minor/major collections. tools/gc-modes-chart.py renders the JSON as a chart.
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

$runs = (int)opt($args, '--runs', '5');
$only = opt($args, '--only');
$modes = explode(',', opt($args, '--modes', 'stw,incremental,generational,generational+incremental'));
$jsonOut = opt($args, '--json', "$benchDir/gc_modes.json");
$env = opt($args, '--env'); // extra environment for every run, e.g. "PHPN_GC_NURSERY=8388608"
if ($args) {
    fwrite(STDERR, 'unknown arguments: ' . implode(' ', $args) . "\n");
    exit(2);
}
$extraEnv = [];
foreach ($env ? explode(' ', $env) : [] as $kv) {
    [$k, $v] = explode('=', $kv, 2);
    $extraEnv[$k] = $v;
}

@mkdir($buildDir, 0777, true);
$measure = "$buildDir/measure";
if (!is_file($measure) || filemtime($measure) < filemtime("$benchDir/tools/measure.c")) {
    exec('cc -O2 -o ' . escapeshellarg($measure) . ' ' . escapeshellarg("$benchDir/tools/measure.c") . ' 2>&1', $o, $c);
    if ($c !== 0) {
        fwrite(STDERR, "cannot build bench/tools/measure.c\n");
        exit(1);
    }
}

// the programs that collect at all (fib, mandelbrot, sqlite barely allocate)
$programs = ['service', 'orm', 'json', 'strings', 'regex', 'format', 'arrays', 'binary_trees'];
if ($only !== null) {
    $programs = array_values(array_intersect($programs, explode(',', $only)));
}

function median(array $xs): float
{
    sort($xs);
    $n = count($xs);
    return $n ? ($n % 2 ? $xs[intdiv($n, 2)] : ($xs[$n / 2 - 1] + $xs[$n / 2]) / 2) : 0.0;
}

$bins = $expected = [];
foreach ($programs as $p) {
    $src = "$benchDir/programs/$p.php";
    $bin = "$buildDir/gc-$p";
    exec(PHP_BINARY . ' ' . escapeshellarg("$root/bin/phpn") . ' build ' . escapeshellarg($src) . ' -o ' . escapeshellarg($bin) . ' 2>&1', $o, $c);
    if ($c !== 0) {
        fwrite(STDERR, "build failed: $p\n" . implode("\n", $o) . "\n");
        exit(1);
    }
    $bins[$p] = $bin;
    exec('php ' . escapeshellarg($src), $out);
    $expected[$p] = implode("\n", $out);
    $out = [];
    fwrite(STDERR, "built $p\n");
}

$samples = [];
for ($r = 0; $r < $runs; $r++) {
    foreach ($programs as $p) {
        foreach ($modes as $m) {
            $spec = [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w'], 3 => ['pipe', 'w']];
            $e = array_merge(getenv(), $extraEnv, ['PHPN_GC' => $m, 'PHPN_GC_STATS' => '1']);
            $proc = proc_open([$measure, $bins[$p]], $spec, $pipes, $buildDir, $e);
            $out = stream_get_contents($pipes[1]);
            $err = stream_get_contents($pipes[2]);
            $stat = explode(' ', trim((string)stream_get_contents($pipes[3])));
            foreach ($pipes as $pp) {
                fclose($pp);
            }
            proc_close($proc);
            if (rtrim($out) !== rtrim($expected[$p]) || ($stat[2] ?? '1') !== '0') {
                fwrite(STDERR, "WRONG OUTPUT: $p ($m)\n$err\n");
                exit(1);
            }
            preg_match('/time=([\d.]+)ms max_pause=([\d.]+)ms.*p99=([\d.]+)ms/', $err, $g);
            preg_match('/generational: minor=(\d+) major=(\d+)/', $err, $gen);
            preg_match('/traps=(\d+)/', $err, $tr);
            $samples[$p][$m][] = [
                'gc_ms' => (float)($g[1] ?? 0), 'max_pause_ms' => (float)($g[2] ?? 0), 'p99_ms' => (float)($g[3] ?? 0),
                'cpu_s' => (float)$stat[3], 'wall_s' => (float)$stat[0], 'rss_mb' => (int)$stat[1] / 1024,
                'minor' => (int)($gen[1] ?? 0), 'major' => (int)($gen[2] ?? 0), 'traps' => (int)($tr[1] ?? 0),
            ];
        }
    }
    fwrite(STDERR, 'run ' . ($r + 1) . "/$runs done\n");
}

$result = ['runs' => $runs, 'modes' => $modes, 'env' => $extraEnv, 'programs' => []];
printf("%-13s %-25s %9s %8s %9s %7s %8s %7s %s\n", 'program', 'mode', 'max pause', 'p99', 'GC time', 'CPU', 'peak RSS', 'traps', 'minor/major');
foreach ($programs as $p) {
    foreach ($modes as $m) {
        $med = [];
        foreach (array_keys($samples[$p][$m][0]) as $k) {
            $med[$k] = median(array_column($samples[$p][$m], $k));
        }
        $result['programs'][$p][$m] = $med;
        printf("%-13s %-25s %7.2fms %6.2fms %7.1fms %6.2fs %6.0fMB %7d %s\n", $p, $m, $med['max_pause_ms'], $med['p99_ms'],
            $med['gc_ms'], $med['cpu_s'], $med['rss_mb'], $med['traps'], $med['minor'] ? "{$med['minor']}/{$med['major']}" : '');
    }
}
file_put_contents($jsonOut, json_encode($result, JSON_PRETTY_PRINT) . "\n");
fwrite(STDERR, "wrote $jsonOut\n");
