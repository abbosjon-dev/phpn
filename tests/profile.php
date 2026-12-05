<?php

declare(strict_types=1);

/**
 * Profiler smoke test: PHPN_PROFILE on a built program (folded stacks + per-line file), `phpn profile`
 * (flame graph HTML, top table), PHPN_GC_STATS output, and that a program without PHPN_PROFILE writes nothing.
 *
 *   php tests/profile.php
 */

$root = dirname(__DIR__);
$tmp = sys_get_temp_dir() . '/phpn-profile-test-' . getmypid();
@mkdir($tmp, 0777, true);
$app = __DIR__ . '/profile/app.php';
$failures = 0;
function check(string $what, bool $ok, string $detail = ''): void
{
    global $failures;
    echo ($ok ? 'ok   ' : 'FAIL ') . $what . ($ok || $detail === '' ? '' : "\n" . $detail) . "\n";
    $failures += $ok ? 0 : 1;
}

$phpn = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg("$root/bin/phpn");
exec("$phpn build " . escapeshellarg($app) . ' -o ' . escapeshellarg("$tmp/app") . ' 2>&1', $o, $code);
check('build', $code === 0, implode("\n", $o));

// off: no profile file, same output
$out = shell_exec('cd ' . escapeshellarg($tmp) . ' && ./app 2>&1');
check('runs without PHPN_PROFILE', trim((string)$out) === 'done', (string)$out);
check('no profile written when off', glob("$tmp/*.folded") === []);

// PHPN_PROFILE=...
$out = shell_exec('cd ' . escapeshellarg($tmp) . ' && PHPN_PROFILE=' . escapeshellarg("$tmp/p.folded") . ' PHPN_GC_STATS=1 ./app 2>&1');
check('runs with PHPN_PROFILE', str_contains((string)$out, 'done'), (string)$out);
check('PHPN_GC_STATS line', (bool)preg_match('/\[gc\] runs=\d+ time=[\d.]+ms max_pause=[\d.]+ms avg_pause=[\d.]+ms live=\d+KB peak=\d+KB/', (string)$out), (string)$out);
$folded = (string)@file_get_contents("$tmp/p.folded");
check('folded stacks written', $folded !== '' && (bool)preg_match('/^\{main\}(;[^ ;]+)* \d+$/m', $folded), $folded);
check('nested stack {main};handle;Parser->parse', str_contains($folded, '{main};handle;Parser->parse'), $folded);
check('hashAll sampled', str_contains($folded, '{main};hashAll'), $folded);
$lines = (string)@file_get_contents("$tmp/p.folded.lines");
check('per-line samples', (bool)preg_match('/^\d+\t\S+\t.*app\.php:\d+$/m', $lines), $lines);

// phpn profile: html + table
$cmd = "cd " . escapeshellarg($tmp) . " && $phpn profile " . escapeshellarg($app) . ' -o ' . escapeshellarg("$tmp/run") . ' 2>&1';
$out = (string)shell_exec($cmd);
check('phpn profile output: top table', str_contains($out, 'self') && str_contains($out, 'hashAll') && str_contains($out, 'flame graph:'), $out);
$html = (string)@file_get_contents("$tmp/run.html");
check('flame graph html: inline svg, frames, tables', str_contains($html, '<svg') && str_contains($html, 'Parser-&gt;parse')
    && str_contains($html, 'Top functions') && !preg_match('/<(script|link)[^>]+(src|href)=/', $html), substr($html, 0, 300));
check('lines table: paths relative to the program', (bool)preg_match('/^\s+[\d.]+%\s+app\.php:\d+\s+\(/m', $out), $out);

// phpn profile --from: page and table from an earlier PHPN_PROFILE run
$out = (string)shell_exec("cd " . escapeshellarg($tmp) . " && $phpn profile --from p.folded --top 10 2>&1");
check('profile --from writes p.html and prints the table', is_file("$tmp/p.html") && str_contains($out, 'hashAll') && str_contains($out, 'p.html'), $out);

array_map('unlink', glob("$tmp/*"));
@rmdir($tmp);
echo $failures ? "\n$failures failed\n" : "\nall passed\n";
exit($failures ? 1 : 0);
