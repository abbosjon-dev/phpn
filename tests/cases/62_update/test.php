<?php
// phpn-test: server router.php
// phpn-test: no-web
// Phpn\Update against a local feed server: check, verify (Ed25519 + SHA-256), atomic replace, the running
// executable replaced in place (Windows: rename-the-running-exe), restart with arguments.

use Phpn\Update;
use Phpn\UpdateError;

if (($argv[1] ?? '') === 'restarted') {
    echo "restarted: ", implode(' | ', array_slice($argv, 2)), "\n";
    exit(0);
}

$base = getenv('PHPN_TEST_SERVER') ?: 'http://127.0.0.1:8080';
Update::$publicKey = '6kpsY+KcUgq+9VB7Ey7F+ZVHdq6+vnuSQh7qaRRG0iw='; // test seed, see router.php

echo 'platform: ', preg_match('/^(linux|windows|macos|android)-(x86_64|x64|arm64)$/', Update::platform()) ? 'ok' : Update::platform(), "\n";
echo 'executable: ', is_file(Update::executable()) ? 'found' : 'missing', "\n";

// versions
foreach ([['1.10.0', '1.9.2'], ['2.0.0', '2.0.0'], ['1.0.0', '1.0.0-beta.2'], ['1.0.0-beta.10', '1.0.0-beta.9'], ['v1.2', '1.2.0'], ['0.9', '1.0']] as [$a, $b]) {
    echo "compare($a, $b) = ", Update::compare($a, $b), "\n";
}

echo 'old feed: ', Update::check("$base/old.json", '1.0.0') === null ? 'up to date' : 'update?!', "\n";
echo 'same version: ', Update::check("$base/feed.json", '2.0.0') === null ? 'up to date' : 'update?!', "\n";

$dir = sys_get_temp_dir() . '/phpn-update-test-' . getmypid();
@mkdir($dir);
$target = "$dir/app";
file_put_contents($target, "old version\n");

$r = Update::check("$base/feed.json", '1.4.2');
echo 'new: ', $r->version, ' (', $r->notes, '), size ', $r->size, ', url ', str_starts_with($r->url, $base . '/files/') ? 'resolved' : $r->url, "\n";
$file = Update::download($r, $target);
echo 'downloaded: ', basename(dirname($file)) === basename($dir) ? 'next to the target' : $file, ', ', filesize($file), " bytes\n";
$backup = Update::apply($file, $target, backup: true);
echo 'installed: ', substr((string)file_get_contents($target), 0, 26), "\n";
echo 'backup: ', $backup !== null ? trim((string)file_get_contents($backup)) : 'none', "\n";
echo 'temp file left: ', is_file($file) ? 'yes' : 'no', "\n";

// redirect (relative Location)
$r2 = Update::check("$base/redirect.json", '1.0.0');
$f2 = Update::download($r2, $target);
echo 'via redirect: ', hash_file_sha256($f2) === $r2->sha256 ? 'verified' : 'bad', "\n";
unlink($f2);

foreach (['tampered.json', 'badsig.json'] as $feed) {
    try {
        $x = Update::check("$base/$feed", '1.0.0');
        Update::download($x, $target);
        echo "$feed: accepted?!\n";
    } catch (UpdateError $e) {
        echo "$feed: rejected — ", str_replace(Update::platform(), 'PLATFORM', $e->getMessage()), "\n";
    }
}
try {
    Update::check("$base/feed.json", '1.0.0', publicKey: base64_encode(str_repeat("\x01", 32)));
    echo "wrong key: accepted?!\n";
} catch (UpdateError $e) {
    echo "wrong key: rejected\n";
}
try {
    Update::check("$base/missing.json", '1.0.0');
} catch (UpdateError $e) {
    echo 'missing feed: ', $e->getMessage() === "HTTP 404: $base/missing.json" ? 'HTTP 404' : $e->getMessage(), "\n";
}
echo 'leftovers removed: ', Update::cleanup($target), " (the backup)\n";

// the running executable replaced by a copy of itself (Windows: the running .exe is renamed to .old first)
$exe = Update::executable();
$copy = dirname($exe) . '/.' . basename($exe) . '.update-selftest';
copy($exe, $copy);
$old = Update::apply($copy, $exe);
echo 'self replaced: ', is_file($exe) && !is_file($copy) ? 'yes' : 'no', "\n";
// POSIX: one rename, nothing left over; Windows: the running .exe was moved to .old (removed at the next start)
$win = str_starts_with(Update::platform(), 'windows-');
echo 'old copy: ', ($win ? $old !== null && is_file($old) : $old === null) ? 'as expected for this platform' : 'unexpected', "\n";
if ($old !== null) {
    @unlink($old); // fails on Windows while this process runs from it; cleanup() at the next start removes it
}

foreach (glob("$dir/*") ?: [] as $f) {
    unlink($f);
}
rmdir($dir);

echo "restarting\n";
Update::restart(['restarted', 'a b', 'c"d'], wait: true);

function hash_file_sha256(string $f): string
{
    return hash('sha256', (string)file_get_contents($f));
}
