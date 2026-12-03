<?php

declare(strict_types=1);

/**
 * Differensial testlar: har bir tests/cases/*.php fayli haqiqiy PHP va phpn
 * bilan ishga tushiriladi, stdout va exit kodi solishtiriladi.
 *
 *   php tests/run.php            # hammasi
 *   php tests/run.php strings    # nomida "strings" bo'lganlar
 *   php tests/run.php --target windows-x64          # mingw + wine
 *   php tests/run.php --skip 26_pdo_pg_mysql        # vergul bilan ajratilgan ro'yxat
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
    default => '',
};
$exe = $target === 'windows-x64' ? '.exe' : '';
$targetFlag = $target === 'native' ? '' : ' --target ' . escapeshellarg($target);
$files = glob(__DIR__ . '/cases/*.php');
sort($files);
$tmp = sys_get_temp_dir() . '/phpn-tests-' . getmypid();
@mkdir($tmp);

$pass = $fail = $skip = 0;
foreach ($files as $file) {
    $name = basename($file, '.php');
    if ($filter !== '' && !str_contains($name, $filter)) {
        continue;
    }
    if (in_array($name, $skipList, true)) {
        echo "skip $name (--skip)\n";
        $skip++;
        continue;
    }
    if ($target !== 'native' && str_contains(file_get_contents($file, false, null, 0, 200), 'phpn-test: native-only')) {
        echo "skip $name (faqat native)\n";
        $skip++;
        continue;
    }
    if (is_file(__DIR__ . "/cases/$name.expected")) {
        // phpn'ga xos API (masalan, Phpn\Http) — kutilgan natija faylda
        $expected = file(__DIR__ . "/cases/$name.expected", FILE_IGNORE_NEW_LINES);
        $expCode = 0;
    } else {
        exec('php -d xdebug.mode=off -d display_errors=stderr '. escapeshellarg($file) . ' 2>/dev/null', $expected, $expCode);
    }
    $bin = "$tmp/$name$exe";
    exec(PHP_BINARY . ' ' . escapeshellarg("$root/bin/phpn") . ' build ' . escapeshellarg($file) . $targetFlag . ' -o ' . escapeshellarg($bin) . ' 2>&1', $buildOut, $buildCode);
    if ($buildCode !== 0) {
        echo "FAIL $name (build)\n  " . implode("\n  ", $buildOut) . "\n";
        $fail++;
        $expected = $buildOut = [];
        continue;
    }
    exec($runner . escapeshellarg($bin) . ' 2>/dev/null', $actual, $actCode);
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
