<?php

declare(strict_types=1);

/**
 * Performance regression check (used by CI): runs a subset of the benchmark suite with `php` and `phpn -O2` on the
 * same machine and compares each program's speed-up over PHP (PHP CPU time / phpn CPU time) with the committed
 * baseline in bench/baseline.json. Absolute times are useless on shared CI runners; the ratio to PHP measured in the
 * same run, interleaved, is much more stable.
 *
 *   php bench/regress.php                    # check: exit 1 if a program regressed beyond the tolerance
 *   php bench/regress.php --tolerance 0.4    # allowed drop of the speed-up (default 0.35 = 35%)
 *   php bench/regress.php --runs 7           # runs per engine (median; default 5)
 *   php bench/regress.php --update           # measure and write the baseline
 *
 * A program fails when its output differs from PHP's, or when speed-up < baseline speed-up * (1 - tolerance).
 */

$benchDir = __DIR__;
$args = array_slice($argv, 1);
$runs = 5;
$tolerance = 0.35;
$update = false;
$only = null;
for ($i = 0; $i < count($args); $i++) {
    match ($args[$i]) {
        '--runs' => $runs = (int)$args[++$i],
        '--tolerance' => $tolerance = (float)$args[++$i],
        '--update' => $update = true,
        '--only' => $only = $args[++$i],
        default => (function () use ($args, $i) {
            fwrite(STDERR, "unknown argument: {$args[$i]}\n");
            exit(2);
        })(),
    };
}

$baselineFile = "$benchDir/baseline.json";
$baseline = is_file($baselineFile) ? json_decode((string)file_get_contents($baselineFile), true) : null;
// the programs checked: everything that needs nothing beyond php-cli and PCRE2 (no SQLite, no WebAssembly)
$programs = $only !== null ? explode(',', $only)
    : ($baseline['programs'] ?? null ? array_keys($baseline['programs'])
        : ['arrays', 'binary_trees', 'fib', 'format', 'json', 'mandelbrot', 'oop', 'regex', 'strings']);

$tmp = tempnam(sys_get_temp_dir(), 'phpn-bench') . '.json';
$cmd = [PHP_BINARY, "$benchDir/run.php", '--engines', 'php,phpn-O2', '--runs', (string)$runs,
    '--only', implode(',', $programs), '--json', $tmp];
passthru(implode(' ', array_map('escapeshellarg', $cmd)), $code);
if ($code !== 0 || !is_file($tmp)) {
    fwrite(STDERR, "bench/run.php failed (exit $code)\n");
    exit(1);
}
$data = json_decode((string)file_get_contents($tmp), true);
@unlink($tmp);

$measured = [];
$failures = [];
foreach ($programs as $p) {
    $r = $data['results'][$p] ?? null;
    $php = $r['engines']['php'] ?? null;
    $phpn = $r['engines']['phpn-O2'] ?? null;
    if ($php === null || $phpn === null || !isset($phpn['cpu_median'])) {
        $failures[] = "$p: no result (build failed?)";
        continue;
    }
    if (!($phpn['correct'] ?? false)) {
        $failures[] = "$p: output differs from PHP";
        continue;
    }
    $measured[$p] = round($php['cpu_median'] / max($phpn['cpu_median'], 1e-6), 3);
}

if ($update) {
    if ($failures) {
        fwrite(STDERR, implode("\n", $failures) . "\nbaseline not written\n");
        exit(1);
    }
    $out = [
        'about' => 'Speed-up of phpn -O2 over PHP (PHP CPU time / phpn CPU time, median of ' . $runs
            . ' runs) per program; checked by bench/regress.php. Regenerate with: php bench/regress.php --update',
        'date' => date('Y-m-d'),
        'machine' => $data['machine']['cpu'] ?? '',
        'php' => $data['machine']['php'] ?? PHP_VERSION,
        'programs' => $measured,
    ];
    file_put_contents($baselineFile, json_encode($out, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
    echo "\nwrote bench/baseline.json\n";
    exit(0);
}

if ($baseline === null) {
    fwrite(STDERR, "no bench/baseline.json: run php bench/regress.php --update\n");
    exit(1);
}
echo "\nSpeed-up over PHP (CPU time), tolerance " . round($tolerance * 100) . "%:\n\n";
printf("  %-14s %9s %9s %9s  %s\n", 'program', 'baseline', 'now', 'minimum', '');
foreach ($measured as $p => $now) {
    $base = $baseline['programs'][$p] ?? null;
    if ($base === null) {
        printf("  %-14s %9s %8.2fx %9s  (not in the baseline)\n", $p, '-', $now, '-');
        continue;
    }
    $min = $base * (1 - $tolerance);
    $ok = $now >= $min;
    printf("  %-14s %8.2fx %8.2fx %8.2fx  %s\n", $p, $base, $now, $min, $ok ? 'ok' : 'REGRESSION');
    if (!$ok) {
        $failures[] = sprintf('%s: speed-up %.2fx, baseline %.2fx (minimum %.2fx)', $p, $now, $base, $min);
    }
}
if ($failures) {
    echo "\nFAILED:\n  " . implode("\n  ", $failures) . "\n";
    exit(1);
}
echo "\nno regression\n";
