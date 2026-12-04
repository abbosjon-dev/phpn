<?php

declare(strict_types=1);

/**
 * `phpn dev --target android` without a device or emulator:
 *  1. loader — runtime/android/dev_loader.c built for Linux (mock NDK headers in mock/), driven like the Android
 *     framework by harness.c, with stand-in app libraries (mock_payload.c) served by tools/dev-android-router.php:
 *     a new build is swapped in with the window/input queue handed over and the state kept, a broken build is
 *     skipped, a cold start resumes the newest build of the session, a new session starts clean;
 *  2. http   — runtime/android/dev_http.h on Linux, as a static android-arm64 binary under qemu-aarch64-static and
 *              as a static android-x86_64 binary (runs directly);
 *  3. cli    — phpn dev --target android --no-adb on tests/cases/33_hot_reload: dev APK, rebuild on change, served builds;
 *              --target android-x86_64: the dev APK carries lib/x86_64 (emulator images).
 *
 *   php tests/android_dev/run.php            # all (2: needs the NDK + qemu, 3: the NDK + SDK — skipped otherwise)
 *   php tests/android_dev/run.php loader     # only the parts whose name contains "loader"
 */

$root = dirname(__DIR__, 2);
$filter = $argv[1] ?? '';
$tmp = sys_get_temp_dir() . '/phpn-android-dev-test-' . getmypid();
@mkdir($tmp, 0777, true);
$ndkCc = (getenv('ANDROID_NDK_HOME') ?: '/root/android/android-ndk-r27c') . '/toolchains/llvm/prebuilt/linux-x86_64/bin/aarch64-linux-android24-clang';
$pass = $fail = 0;

function check(bool $ok, string $what, string $detail = ''): void
{
    global $pass, $fail;
    echo ($ok ? 'ok   ' : 'FAIL ') . $what . (!$ok && $detail !== '' ? "\n  " . str_replace("\n", "\n  ", $detail) : '') . "\n";
    $ok ? $pass++ : $fail++;
}

function sh(array $cmd): array
{
    exec(implode(' ', array_map('escapeshellarg', $cmd)) . ' 2>&1', $out, $code);
    return [$code, implode("\n", $out)];
}

function freePort(): int
{
    $s = stream_socket_server('tcp://127.0.0.1:0');
    $port = (int)substr(strrchr(stream_socket_get_name($s, false), ':'), 1);
    fclose($s);
    return $port;
}

/** tools/dev-android-router.php on a free port, serving $dir */
function startRouter(string $root, string $dir): array
{
    $port = freePort();
    $p = proc_open([PHP_BINARY, '-S', "127.0.0.1:$port", "$root/tools/dev-android-router.php"],
        [['file', '/dev/null', 'r'], ['file', '/dev/null', 'w'], ['file', '/dev/null', 'w']], $pipes, null,
        getenv() + ['PHPN_SERVE_DIR' => $dir, 'PHPN_DEV_APK' => "$dir/none.apk"]);
    for ($i = 0; $i < 100 && !($c = @stream_socket_client("tcp://127.0.0.1:$port", $en, $es, 0.1)); $i++) {
        usleep(50000);
    }
    return [$p, $port];
}

function publish(string $dir, string $build, ?string $so): void
{
    if ($so !== null) {
        copy($so, "$dir/app-$build.so");
    }
    file_put_contents("$dir/.phpn-build", json_encode(['build' => $build, 'version' => 1, 'error' => null]));
}

/** runs the harness; $cmd() sends one command and returns the output lines up to its "ok" */
function harness(string $bin, string $data): array
{
    $p = proc_open([$bin, $data], [['pipe', 'r'], ['pipe', 'w'], ['file', '/dev/null', 'w']], $pipes);
    $cmd = function (string $line) use ($pipes): array {
        fwrite($pipes[0], "$line\n");
        fflush($pipes[0]);
        $out = [];
        while (($l = fgets($pipes[1])) !== false) {
            $l = rtrim($l, "\n");
            if ($l === "ok $line") {
                break;
            }
            $out[] = $l;
        }
        usleep(150000); // lets the stand-in programs' threads print
        stream_set_blocking($pipes[1], false);
        while (($l = fgets($pipes[1])) !== false) {
            $out[] = rtrim($l, "\n");
        }
        stream_set_blocking($pipes[1], true);
        $GLOBALS['harnessLog'] = array_merge($GLOBALS['harnessLog'] ?? [], $out);
        return $out;
    };
    return [$p, $pipes, $cmd];
}

function has(array $lines, string ...$want): bool
{
    foreach ($want as $w) {
        if (!in_array($w, $lines, true)) {
            return false;
        }
    }
    return true;
}

function before(array $lines, string $a, string $b): bool
{
    $i = array_search($a, $lines, true);
    $j = array_search($b, $lines, true);
    return $i !== false && $j !== false && $i < $j;
}

// ------------------------------------------------------------------ 1. loader
if ($filter === '' || str_contains('loader', $filter)) {
    echo "== loader (dev_loader.c on Linux)\n";
    $here = __DIR__;
    foreach (['v1', 'v2', 'v3'] as $v) {
        [$code, $out] = sh(['cc', '-std=gnu11', '-Wall', '-Werror', '-fPIC', '-shared', '-pthread', '-I', "$here/mock",
            "-DNAME=\"$v\"", "$here/mock_payload.c", '-o', "$tmp/$v.so"]);
        $code === 0 || exit("mock payload: $out\n");
    }
    $serve = "$tmp/serve";
    @mkdir($serve);
    publish($serve, 'sess-1', null);
    [$router, $port] = startRouter($root, $serve);
    $harnessBin = function (string $build) use ($here, $tmp, $port): string {
        $bin = "$tmp/harness-$build";
        [$code, $out] = sh(['cc', '-std=gnu11', '-Wall', '-Wextra', '-Werror', '-pthread', '-I', "$here/mock",
            "-DPHPN_DEV_PORT=$port", '-DPHPN_DEV_HOSTS="127.0.0.2,127.0.0.1"', "-DPHPN_DEV_BUILD=\"$build\"",
            "-DPHPN_DEV_PAYLOAD=\"$tmp/v1.so\"", '-DPHPN_DEV_POLL_MS=100', "$here/harness.c", '-o', $bin, '-ldl']);
        $code === 0 || exit("harness: $out\n");
        return $bin;
    };
    $data = "$tmp/data";
    @mkdir($data);
    [$h, $pipes, $cmd] = harness($harnessBin('sess-1'), $data);

    $o = $cmd('start');
    check(has($o, 'v1: create #1', 'v1: resume', 'v1: queue 0x51', 'v1: window 0x77', 'v1: rect 0,66,1080,2208', 'v1: program starts, taps=0'),
        'bundled build starts, gets the input queue and the window', implode("\n", $o));
    $cmd('tap');
    $o = $cmd('tap');
    check(has($o, 'v1: tap, taps=2'), 'callbacks reach the app library', implode("\n", $o));

    publish($serve, 'sess-2', "$tmp/v2.so");
    $o = $cmd('wait sess-2');
    check(has($o, 'v1: queue gone 0x51', 'v1: window gone 0x77', 'v1: destroy', 'v1: program ends, taps=2',
        'v2: create #1', 'v2: resume', 'v2: queue 0x51', 'v2: window 0x77', 'v2: rect 0,66,1080,2208', 'v2: program starts, taps=2', 'running sess-2'),
        'new build swapped in: window, queue and content rect handed over, state kept', implode("\n", $o));
    check(before($o, 'v1: program ends, taps=2', 'v2: create #1') && before($o, 'v2: queue 0x51', 'v2: window 0x77'),
        'the old program ends before the new one starts', implode("\n", $o));
    $o = $cmd('tap');
    check(has($o, 'v2: tap, taps=3') && !preg_grep('/^v1:/', $o), 'only the new build gets the callbacks', implode("\n", $o));

    file_put_contents("$tmp/broken.so", "not an ELF file\n");
    publish($serve, 'sess-3', "$tmp/broken.so");
    $o = $cmd('wait sess-3');
    check((bool)preg_grep('/hot reload: cannot load build sess-3/', $o) && has($o, 'running sess-2') && !preg_grep('/^v2: destroy/', $o),
        'a broken build is skipped, the running one stays', implode("\n", $o));
    $o = $cmd('tap');
    check(has($o, 'v2: tap, taps=4'), 'still running after the broken build', implode("\n", $o));

    publish($serve, 'sess-4', "$tmp/v3.so");
    $o = $cmd('wait sess-4');
    check(has($o, 'v2: program ends, taps=4', 'v3: create #1', 'v3: window 0x77', 'v3: program starts, taps=4', 'running sess-4'),
        'next build after a broken one', implode("\n", $o));
    check((bool)preg_grep('/^log phpn: hot reload: connected to 127\.0\.0\.1:\d+$/', $harnessLog),
        'unreachable dev host skipped, the next one used', implode("\n", preg_grep('/^log/', $harnessLog)));
    $o = $cmd('ls');
    $files = preg_grep('/^files:/', $o);
    $files = $files ? explode(' ', trim(substr(reset($files), 6))) : [];
    sort($files);
    check($files === ['app-sess-4.so', 'current', 'state-sess.json'], 'old builds removed', implode(' ', $files));
    $cmd('quit');
    proc_close($h);

    // the app is started again (same session): the newest downloaded build, with its state
    [$h, $pipes, $cmd] = harness($harnessBin('sess-1'), $data);
    $o = $cmd('start');
    $o = array_merge($o, $cmd('wait sess-4'));
    check(has($o, 'v3: create #1', 'v3: program starts, taps=4', 'running sess-4') && !preg_grep('/^v1:/', $o),
        'cold start: the newest build of the session, state kept', implode("\n", $o));
    $cmd('quit');
    proc_close($h);

    // a new phpn dev session: the bundled build, no state, the old session's files removed
    publish($serve, 'new-1', null);
    [$h, $pipes, $cmd] = harness($harnessBin('new-1'), $data);
    $o = $cmd('start');
    check(has($o, 'v1: create #1', 'v1: program starts, taps=0'), 'new session: bundled build, fresh state', implode("\n", $o));
    $o = $cmd('ls');
    check(has($o, 'files:'), 'new session: files of the old session removed', implode("\n", $o));
    $cmd('quit');
    proc_close($h);
    proc_terminate($router);
    proc_close($router);
}

// ------------------------------------------------------------------ 2. http client (Linux, qemu)
if ($filter === '' || str_contains('http', $filter)) {
    echo "== http (dev_http.h)\n";
    $serve = "$tmp/serve-http";
    @mkdir($serve);
    $blob = random_bytes(3 << 20); // larger than any socket buffer
    file_put_contents("$tmp/blob.so", $blob);
    publish($serve, 'h-7', "$tmp/blob.so");
    [$router, $port] = startRouter($root, $serve);
    $bins = [];
    [$code, $out] = sh(['cc', '-std=gnu11', '-Wall', '-Wextra', '-Werror', __DIR__ . '/http_get.c', '-o', "$tmp/http_get"]);
    check($code === 0, 'builds for Linux', $out);
    $bins['linux'] = '';
    if (is_file($ndkCc) && trim((string)shell_exec('command -v qemu-aarch64-static')) !== '') {
        [$code, $out] = sh([$ndkCc, '-std=gnu11', '-Wall', '-Wextra', '-Werror', '-static', '-fno-emulated-tls', __DIR__ . '/http_get.c', '-o', "$tmp/http_get_arm64"]);
        check($code === 0, 'builds for android-arm64 (static)', $out);
        $bins['android-arm64 (qemu)'] = 'qemu-aarch64-static ';
    } else {
        echo "skip android-arm64 (NDK or qemu-aarch64-static not found)\n";
    }
    $ndkCcX64 = str_replace('/aarch64-linux-android24-clang', '/x86_64-linux-android24-clang', $ndkCc);
    if (is_file($ndkCcX64) && php_uname('m') === 'x86_64') {
        [$code, $out] = sh([$ndkCcX64, '-std=gnu11', '-Wall', '-Wextra', '-Werror', '-static', '-fno-emulated-tls', __DIR__ . '/http_get.c', '-o', "$tmp/http_get_x86_64"]);
        check($code === 0, 'builds for android-x86_64 (static)', $out);
        $bins['android-x86_64'] = "$tmp/http_get_x86_64";
    }
    foreach ($bins as $name => $runner) {
        $bin = match (true) {
            $runner === '' => escapeshellarg("$tmp/http_get"),
            str_starts_with($runner, '/') => escapeshellarg($runner), // a binary that runs directly
            default => $runner . escapeshellarg("$tmp/http_get_arm64"),
        };
        $out = trim((string)shell_exec("$bin 127.0.0.1 $port /__phpn/build"));
        check($out === 'status 200 build h-7', "$name: build id", $out);
        @unlink("$tmp/dl.so");
        $out = trim((string)shell_exec("$bin 127.0.0.1 $port /__phpn/app-h-7.so " . escapeshellarg("$tmp/dl.so")));
        check($out === 'status 200 bytes ' . strlen($blob) && file_get_contents("$tmp/dl.so") === $blob, "$name: download", $out);
        $out = trim((string)shell_exec("$bin 127.0.0.1 $port /__phpn/app-h-8.so " . escapeshellarg("$tmp/dl.so")));
        check(str_starts_with($out, 'status 404'), "$name: missing build -> 404", $out);
        $out = trim((string)shell_exec("$bin 127.0.0.1 " . freePort() . ' /__phpn/build'));
        check($out === 'status -1 build', "$name: no server -> -1", $out);
    }
    proc_terminate($router);
    proc_close($router);
}

// ------------------------------------------------------------------ 3. phpn dev --target android
if ($filter === '' || str_contains('cli', $filter)) {
    echo "== cli (phpn dev --target android --no-adb)\n";
    $sdk = getenv('ANDROID_HOME') ?: '/root/android/sdk';
    if (!is_file($ndkCc) || !glob("$sdk/build-tools/*/aapt2")) {
        echo "skip (Android NDK/SDK not found)\n";
    } else {
        $proj = "$tmp/proj";
        sh(['cp', '-r', "$root/tests/cases/33_hot_reload", $proj]);
        $port = freePort();
        $apk = "$tmp/dev.apk";
        $log = "$tmp/dev.log";
        // own process group: the dev server (php -S) is stopped with it
        $p = proc_open(['setsid', PHP_BINARY, "$root/bin/phpn", 'dev', '--target', 'android', '--no-adb', '--port', (string)$port, '-o', $apk],
            [['file', '/dev/null', 'r'], ['file', $log, 'w'], ['file', $log, 'w']], $pipes, $proj);
        $pgid = proc_get_status($p)['pid'];
        $state = function () use ($port): array {
            return json_decode((string)@file_get_contents("http://127.0.0.1:$port/__phpn/build"), true) ?: [];
        };
        $waitVersion = function (int $v) use ($state): array {
            for ($i = 0; $i < 600; $i++) {
                $b = $state();
                if (($b['version'] ?? 0) >= $v) {
                    return $b;
                }
                usleep(300000);
            }
            return [];
        };
        $b = $waitVersion(1);
        check(array_key_exists('error', $b) && $b['error'] === null && preg_match('/^[a-z0-9]+-1$/', $b['build'] ?? '') === 1, 'first build served', json_encode($b) . "\n" . @file_get_contents($log));
        [, $list] = sh(['unzip', '-l', $apk]);
        check(str_contains($list, 'lib/arm64-v8a/libphpndev.so') && str_contains($list, 'lib/arm64-v8a/libphpnapp.so'), 'dev APK: loader + app library', $list);
        $manifest = (string)shell_exec('unzip -p ' . escapeshellarg($apk) . ' AndroidManifest.xml');
        check(str_contains($manifest, mb_convert_encoding('phpndev', 'UTF-16LE')) && str_contains($manifest, mb_convert_encoding('android.permission.INTERNET', 'UTF-16LE')),
            'dev APK manifest: lib_name phpndev, INTERNET');
        $so1 = @file_get_contents("http://127.0.0.1:$port/__phpn/app-{$b['build']}.so");
        check($so1 !== false && $so1 === shell_exec('unzip -p ' . escapeshellarg($apk) . ' lib/arm64-v8a/libphpnapp.so'), 'served build = the APK\'s app library');
        $first = $b['build'];
        file_put_contents("$proj/views/pages/Home.tpl", str_replace('title="Home"', 'title="Home 2"', file_get_contents("$proj/views/pages/Home.tpl")));
        $b = $waitVersion(2);
        $so2 = @file_get_contents("http://127.0.0.1:$port/__phpn/app-" . ($b['build'] ?? '') . '.so');
        check(array_key_exists('error', $b) && $b['error'] === null && $so2 !== false && str_contains($so2, 'Home 2') && str_starts_with($so2, "\x7fELF"),
            'change -> new build served', json_encode($b));
        check(@file_get_contents("http://127.0.0.1:$port/__phpn/app-$first.so") === false, 'previous build no longer served');
        file_put_contents("$proj/app/Stores/Counter.php", "<?php\nbroken(\n");
        $b = $waitVersion(3);
        check(str_contains((string)($b['error'] ?? ''), 'syntax error') && str_ends_with((string)($b['build'] ?? ''), '-2'),
            'build error reported, last good build kept', json_encode($b));
        posix_kill(-$pgid, SIGTERM);
        proc_close($p);
        exec('rm -rf ' . escapeshellarg(sys_get_temp_dir() . '/phpn-android-dev-' . md5(realpath($proj) ?: $proj)));

        // --target android-x86_64 (emulator images): the same dev APK for the x86_64 ABI
        if (is_file(str_replace('/aarch64-linux-android24-clang', '/x86_64-linux-android24-clang', $ndkCc))) {
            $proj = "$tmp/proj-x86_64";
            sh(['cp', '-r', "$root/tests/cases/33_hot_reload", $proj]);
            $port = freePort();
            $apk = "$tmp/dev-x86_64.apk";
            $p = proc_open(['setsid', PHP_BINARY, "$root/bin/phpn", 'dev', '--target', 'android-x86_64', '--no-adb', '--port', (string)$port, '-o', $apk],
                [['file', '/dev/null', 'r'], ['file', $log, 'w'], ['file', $log, 'w']], $pipes, $proj);
            $pgid = proc_get_status($p)['pid'];
            for ($i = 0, $b = []; $i < 600 && ($b['version'] ?? 0) < 1; $i++) {
                usleep(300000);
                $b = json_decode((string)@file_get_contents("http://127.0.0.1:$port/__phpn/build"), true) ?: [];
            }
            [, $list] = sh(['unzip', '-l', $apk]);
            check(array_key_exists('error', $b) && $b['error'] === null && str_contains($list, 'lib/x86_64/libphpndev.so') && str_contains($list, 'lib/x86_64/libphpnapp.so')
                && !str_contains($list, 'arm64-v8a'), 'android-x86_64: dev APK with lib/x86_64', json_encode($b) . "\n$list\n" . @file_get_contents($log));
            $so = (string)@file_get_contents("http://127.0.0.1:$port/__phpn/app-" . ($b['build'] ?? '') . '.so');
            check(strlen($so) > 20 && unpack('v', $so, 18)[1] === 62, 'android-x86_64: served build is an x86-64 ELF'); // e_machine EM_X86_64
            posix_kill(-$pgid, SIGTERM);
            proc_close($p);
            exec('rm -rf ' . escapeshellarg(sys_get_temp_dir() . '/phpn-android-dev-' . md5(realpath($proj) ?: $proj)));
        }
    }
}

exec('rm -rf ' . escapeshellarg($tmp));
echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
