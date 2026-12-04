<?php

declare(strict_types=1);

/**
 * Differential tests: every tests/cases/*.php file is run with real PHP and with phpn,
 * and stdout and the exit code are compared.
 *
 *   php tests/run.php            # all
 *   php tests/run.php strings    # those with "strings" in the name
 *   php tests/run.php --target windows-x64          # mingw + wine
 *   php tests/run.php --target web                  # emscripten + node
 *   php tests/run.php --skip 26_pdo_pg_mysql        # comma-separated list
 */

$root = dirname(__DIR__);
$args = array_slice($argv, 1);
$target = 'native';
if (($i = array_search('--target', $args, true)) !== false) {
    $target = $args[$i + 1];
    array_splice($args, $i, 2);
}
$skipList = [];
if (($i = array_search('--skip', $args, true)) !== false) {
    $skipList = explode(',', $args[$i + 1]);
    array_splice($args, $i, 2);
}
$filter = $args[0] ?? '';
$runner = match ($target) {
    'android-arm64' => 'qemu-aarch64-static ',
    'windows-x64' => 'WINEDEBUG=-all wine ',
    'web' => 'node ',
    default => '',
};
$exe = match ($target) { 'windows-x64' => '.exe', 'web' => '.js', default => '' };
if ($target === 'web') {
    putenv('PHPN_WEB_NODE=1'); // node with direct access to the host file system (NODERAWFS)
}
$targetFlag = $target === 'native' ? '' : ' --target ' . escapeshellarg($target);
// tests: *.php (compared against PHP) and project folders (test.php or main.php + ui.txt) — compared against .expected
$files = array_merge(glob(__DIR__ . '/cases/*.php'), glob(__DIR__ . '/cases/*/test.php'), glob(__DIR__ . '/cases/*/main.php'));
usort($files, fn ($a, $b) => strcmp(testName($a), testName($b)));

function testName(string $f): string
{
    $b = basename($f);
    return in_array($b, ['test.php', 'main.php'], true) ? basename(dirname($f)) : preg_replace('/\.php$/', '', $b);
}
$tmp = sys_get_temp_dir() . '/phpn-tests-' . getmypid();
@mkdir($tmp);

$pass = $fail = $skip = 0;
foreach ($files as $file) {
    $name = testName($file);
    $uiScript = basename($file) === 'main.php' && is_file(dirname($file) . '/ui.txt') ? dirname($file) . '/ui.txt' : null;
    if ($filter !== '' && !str_contains($name, $filter)) {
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
    if (is_file(__DIR__ . "/cases/$name.expected")) {
        // phpn-specific APIs (e.g. Phpn\Http) — the expected output is in a file
        $expected = file(__DIR__ . "/cases/$name.expected", FILE_IGNORE_NEW_LINES);
        $expCode = 0;
    } else {
        exec('php -d xdebug.mode=off -d display_errors=stderr '. escapeshellarg($file) . ' 2>/dev/null', $expected, $expCode);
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
    $env = $uiScript !== null ? 'PHPN_UI_SCRIPT=' . escapeshellarg($uiScript) . ' ' : '';
    $cd = basename($file) === 'test.php' || $uiScript !== null ? 'cd ' . escapeshellarg(dirname($file)) . ' && ' : '';
    $devScript = $uiScript !== null && is_file(dirname($file) . '/dev.txt') ? dirname($file) . '/dev.txt' : null;
    if ($devScript !== null) {
        // hot reload: the first run saves the state, the second (dev.txt) restores it
        $state = "$tmp/$name.state.json";
        @unlink($state);
        $env .= 'PHPN_DEV_STATE=' . escapeshellarg($state) . ' ';
    }
    exec($cd . $env . $runner . escapeshellarg($bin) . ' 2>/dev/null', $actual, $actCode);
    if ($devScript !== null && $actCode === 0) {
        $env2 = str_replace('PHPN_UI_SCRIPT=' . escapeshellarg($uiScript), 'PHPN_UI_SCRIPT=' . escapeshellarg($devScript), $env);
        $actual[] = '--- reload ---';
        exec($cd . $env2 . $runner . escapeshellarg($bin) . ' 2>/dev/null', $actual, $actCode);
    }
    if ($expected === $actual && $expCode === $actCode) {
        echo "ok   $name\n";
        $pass++;
    } else {
        echo "FAIL $name (exit: php=$expCode phpn=$actCode)\n";
        file_put_contents("$tmp/$name.expected", implode("\n", $expected) . "\n");
        file_put_contents("$tmp/$name.actual", implode("\n", $actual) . "\n");
        passthru('diff ' . escapeshellarg("$tmp/$name.expected") . ' ' . escapeshellarg("$tmp/$name.actual") . ' | head -20');
        $fail++;
    }
    $expected = $actual = $buildOut = [];
}
echo "\n$pass passed, $fail failed" . ($skip ? ", $skip skipped" : '') . "\n";
exit($fail ? 1 : 0);
