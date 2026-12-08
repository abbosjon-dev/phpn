<?php

declare(strict_types=1);

/**
 * eval() interpreter benchmarks (docs/language/eval-include.md): each bench/interp/*.php program builds its workload
 * as a string at run time and eval()s it, so a phpn build runs it in the interpreter. Compared with PHP 8.3 (`php`
 * in PATH, no JIT: opcache is off in the CLI) and PHP 8.6 when /opt/php86/bin/php exists.
 *
 *   php bench/interp/run.php                  # all programs, 5 runs each (median)
 *   php bench/interp/run.php --runs 9 fib     # programs whose name contains "fib"
 *   php bench/interp/run.php --bin DIR        # also time the binaries in DIR (e.g. built before a change)
 *   php bench/interp/run.php --json out.json  # write the medians
 *   php bench/interp/run.php --no-build       # reuse the binaries of the previous run
 *   php bench/interp/chart.php results.json   # draw docs/screenshots/interp-speed.png from --json output
 *
 * Times are CPU time (user + system) of the whole process, startup included: steadier than wall time on a loaded
 * machine.
 *
 * The twig program needs twig/twig: it is installed into bench/interp/.build/twig with `phpn install` (from the
 * package cache or Packagist) and skipped when that fails.
 */

$dir = __DIR__;
$root = dirname($dir, 2);
$build = "$dir/.build";
@mkdir($build, 0777, true);
$args = array_slice($argv, 1);
$opt = function (string $name, ?string $def = null) use (&$args): ?string {
    $i = array_search($name, $args, true);
    if ($i === false) {
        return $def;
    }
    $v = $args[$i + 1] ?? $def;
    array_splice($args, $i, 2);
    return $v;
};
$runs = (int)$opt('--runs', '5');
$binDir = $opt('--bin');
$json = $opt('--json');
$noBuild = ($i = array_search('--no-build', $args, true)) !== false;
if ($noBuild) {
    array_splice($args, $i, 1);
}
$filter = $args[0] ?? '';

function sh(string $cmd, ?int &$code = null): string
{
    exec($cmd . ' 2>&1', $out, $code);
    return implode("\n", $out);
}

/** CPU time (user + system, from the children's rusage) of one run in ms, and its output: steadier than wall time on
 * a loaded machine */
function timed(string $cmd, string $cwd): array
{
    $cpu = function (): float {
        $r = getrusage(1); // RUSAGE_CHILDREN
        return $r['ru_utime.tv_sec'] * 1e3 + $r['ru_utime.tv_usec'] / 1e3 + $r['ru_stime.tv_sec'] * 1e3 + $r['ru_stime.tv_usec'] / 1e3;
    };
    $t = $cpu();
    $out = sh('cd ' . escapeshellarg($cwd) . ' && ' . $cmd, $code);
    return [$cpu() - $t, $code === 0 ? $out : "exit $code: $out"];
}

$phpn = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg("$root/bin/phpn");
$engines = ['php 8.3' => 'php'];
if (is_executable('/opt/php86/bin/php')) {
    $engines['php 8.6'] = '/opt/php86/bin/php';
}

$programs = [];
foreach (glob("$dir/*.php") as $f) {
    $name = basename($f, '.php');
    if ($name === 'run' || $name === 'chart' || ($filter !== '' && !str_contains($name, $filter))) {
        continue;
    }
    $programs[$name] = ['src' => $f, 'cwd' => $dir];
}
// twig: a project with twig/twig installed
if ($filter === '' || str_contains('twig', $filter)) {
    $tw = "$build/twig";
    @mkdir($tw, 0777, true);
    copy("$dir/twig/main.php", "$tw/main.php");
    copy("$dir/twig/phpn.json", "$tw/phpn.json");
    if (!is_dir("$tw/vendor/twig") && trim(sh("cd " . escapeshellarg($tw) . " && $phpn install", $c)) !== '' && $c !== 0) {
        echo "skip twig (twig/twig could not be installed)\n";
    } else {
        $programs['twig'] = ['src' => "$tw/main.php", 'cwd' => $tw];
    }
}

$results = [];
foreach ($programs as $name => $p) {
    @mkdir("$build/bin");
    $bin = "$build/bin/$name";
    $code = 0;
    $out = $noBuild && is_executable($bin) ? ''
        : sh('cd ' . escapeshellarg($p['cwd']) . " && $phpn build " . escapeshellarg($p['src']) . ' -o ' . escapeshellarg($bin), $code);
    if ($code !== 0) {
        echo "$name: build failed\n$out\n";
        continue;
    }
    $cmds = [];
    foreach ($engines as $label => $php) {
        $cmds[$label] = escapeshellarg($php) . ' ' . escapeshellarg($p['src']);
    }
    if ($binDir !== null && is_executable("$binDir/$name")) {
        $cmds['phpn before'] = escapeshellarg("$binDir/$name");
    }
    $cmds['phpn'] = escapeshellarg($bin);
    $times = array_fill_keys(array_keys($cmds), []);
    $expected = null;
    for ($r = 0; $r < $runs; $r++) {
        foreach ($cmds as $label => $cmd) {
            [$ms, $o] = timed($cmd, $p['cwd']);
            $expected ??= $o;
            if ($o !== $expected) {
                echo "$name: $label prints a different result:\n$o\nexpected:\n$expected\n";
                $ms = NAN;
            }
            $times[$label][] = $ms;
        }
    }
    $line = sprintf('%-8s', $name);
    foreach ($times as $label => $t) {
        sort($t);
        $med = $t[intdiv(count($t), 2)];
        $results[$name][$label] = round($med, 1);
        $line .= sprintf('  %s %7.1f ms', $label, $med);
    }
    echo $line, "\n";
}
if ($json !== null) {
    file_put_contents($json, json_encode($results, JSON_PRETTY_PRINT) . "\n");
}
