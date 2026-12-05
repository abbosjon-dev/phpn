<?php

declare(strict_types=1);

/**
 * phpn doctor: runs it against fake toolchains (an NDK, an Android SDK, a JDK, mingw and prebuilt libraries in a
 * temporary PHPN_CACHE) and checks the table, the JSON output, the fix hints and the exit code.
 *
 *   php tests/doctor.php
 */

$root = dirname(__DIR__);
$tmp = sys_get_temp_dir() . '/phpn-doctor-test-' . getmypid();
$failures = 0;
function check(string $what, bool $ok, string $detail = ''): void
{
    global $failures;
    echo ($ok ? 'ok   ' : 'FAIL ') . $what . ($ok || $detail === '' ? '' : "\n" . $detail) . "\n";
    $failures += $ok ? 0 : 1;
}

function put(string $path, string $content = '', bool $exec = false): void
{
    @mkdir(dirname($path), 0777, true);
    file_put_contents($path, $content);
    if ($exec) {
        chmod($path, 0755);
    }
}

/** runs `phpn doctor ...` with only the given environment (plus HOME) and returns [exit code, stdout] */
function doctor(array $args, array $env): array
{
    global $root, $tmp;
    $env += ['HOME' => "$tmp/home", 'PATH' => "$tmp/bin", 'NO_COLOR' => '1'];
    $p = proc_open(array_merge([PHP_BINARY, "$root/bin/phpn", 'doctor'], $args), [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes, $tmp, $env);
    fclose($pipes[0]);
    $out = stream_get_contents($pipes[1]);
    $err = stream_get_contents($pipes[2]);
    return [proc_close($p), $out . $err];
}

function row(array $json, string $name): ?array
{
    foreach ($json['rows'] ?? [] as $r) {
        if ($r['name'] === $name) {
            return $r;
        }
    }
    return null;
}

// ---- fake toolchains ------------------------------------------------------------------------------------
@mkdir("$tmp/bin", 0777, true);
@mkdir("$tmp/home", 0777, true);
$ndk = "$tmp/ndk";
put("$ndk/source.properties", "Pkg.Desc = Android NDK\nPkg.Revision = 27.2.12479018\n");
put("$ndk/toolchains/llvm/prebuilt/linux-x86_64/bin/aarch64-linux-android24-clang", "#!/bin/sh\n", true);
$sdk = "$tmp/sdk";
foreach (['aapt2', 'd8', 'zipalign', 'apksigner'] as $t) {
    put("$sdk/build-tools/34.0.0/$t", "#!/bin/sh\n", true);
}
put("$sdk/platforms/android-34/android.jar", 'PK');
put("$tmp/jdk/bin/javac", "#!/bin/sh\necho 'Picked up JAVA_TOOL_OPTIONS: -Dx=1' >&2\necho 'javac 17.0.9' >&2\n", true);
put("$tmp/jdk11/bin/javac", "#!/bin/sh\necho 'javac 11.0.2'\n", true);
$cache = "$tmp/cache";
put("$cache/android-arm64/pcre2/libpcre2-8.a", '!<arch>');
put("$cache/android-arm64/sqlite/libsqlite3.a", '!<arch>');
put("$tmp/bin/x86_64-w64-mingw32-gcc", "#!/bin/sh\necho 'x86_64-w64-mingw32-gcc (GCC) 13-win32'\n", true);
$android = ['ANDROID_NDK_HOME' => $ndk, 'ANDROID_HOME' => $sdk, 'JAVA_HOME' => "$tmp/jdk", 'PHPN_CACHE' => $cache];

// ---- android: everything required is there --------------------------------------------------------------
[$code, $out] = doctor(['--target', 'android', '--json'], $android);
$j = json_decode($out, true);
check('android --json parses', is_array($j), $out);
check('android: exit code 0 when the required tools exist', $code === 0 && ($j['ok'] ?? null) === true, $out);
check('NDK version from source.properties', str_contains(row($j, 'NDK')['detail'] ?? '', '27.2.12479018') && row($j, 'NDK')['status'] === 'ok', $out);
check('SDK build-tools found', (row($j, 'SDK build-tools')['status'] ?? '') === 'ok' && str_contains(row($j, 'SDK build-tools')['detail'], '34.0.0'));
check('SDK platform found', str_contains(row($j, 'SDK platform')['detail'] ?? '', 'android-34'));
check('JDK version (JAVA_HOME, noise on stderr ignored)', (row($j, 'JDK')['status'] ?? '') === 'ok' && str_contains(row($j, 'JDK')['detail'], '17.0.9'), $out);
check('prebuilt pcre2 found in PHPN_CACHE', (row($j, 'pcre2 (android-arm64)')['status'] ?? '') === 'ok');
$mb = row($j, 'mbedtls (android-arm64)');
check('missing prebuilt mbedtls is a warning with a build command', ($mb['status'] ?? '') === 'warn' && str_contains($mb['fix'], 'PHPN_TARGET=android-arm64')
    && str_contains($mb['fix'], 'tools/build-mbedtls.sh') && !$mb['required'], json_encode($mb));
check('adb missing: warning with sdkmanager command', (row($j, 'adb')['status'] ?? '') === 'warn' && str_contains(row($j, 'adb')['fix'], 'sdkmanager'));
check('php row', (row($j, 'php')['status'] ?? '') === 'ok' && str_contains(row($j, 'php')['detail'], PHP_VERSION));

// ---- android: broken setups -----------------------------------------------------------------------------
[$code, $out] = doctor(['--target', 'android'], ['ANDROID_NDK_HOME' => "$tmp/none", 'ANDROID_HOME' => "$tmp/none2"] + $android);
check('missing NDK and SDK: exit code 1', $code === 1, $out);
check('table marks FAIL and prints fix lines', (bool)preg_match('/^android\s+NDK\s+FAIL\s+ANDROID_NDK_HOME .*none not found$/m', $out)
    && str_contains($out, 'fix: curl -LO https://dl.google.com/android/repository/android-ndk-r27c-linux.zip'), $out);
check('summary line counts problems', (bool)preg_match('/^2 problems, \d+ warnings$/m', $out), $out);

put("$sdk/ndk/27.1.12297006/source.properties", "Pkg.Revision = 27.1.12297006\n");
[$code, $out] = doctor(['--target', 'android', '--json'], ['ANDROID_NDK_HOME' => "$tmp/none"] + $android);
check('NDK installed by sdkmanager: suggests ANDROID_NDK_HOME', str_contains(row(json_decode($out, true), 'NDK')['fix'] ?? '', "export ANDROID_NDK_HOME=$sdk/ndk/27.1.12297006"), $out);

put("$tmp/oldndk/source.properties", "Pkg.Revision = 23.1.7779620\n");
[$code, $out] = doctor(['--target', 'android-arm64', '--json'], ['ANDROID_NDK_HOME' => "$tmp/oldndk", 'JAVA_HOME' => "$tmp/jdk11"] + $android);
$j = json_decode($out, true);
check('old NDK (r23) fails with a version message', $code === 1 && str_contains(row($j, 'NDK')['detail'] ?? '', 'need r25+'), $out);
check('JDK 11 fails (needs 17)', (row($j, 'JDK')['status'] ?? '') === 'fail' && str_contains(row($j, 'JDK')['detail'], 'need 17+'), $out);
unlink("$sdk/build-tools/34.0.0/d8");
[$code, $out] = doctor(['--target', 'android', '--json'], $android);
check('build-tools without d8 fails', $code === 1 && str_contains(row(json_decode($out, true), 'SDK build-tools')['detail'] ?? '', 'missing d8'), $out);

// ---- windows ------------------------------------------------------------------------------------------
[$code, $out] = doctor(['--target', 'windows-x64', '--json'], ['PHPN_CACHE' => $cache]);
$j = json_decode($out, true);
check('mingw found in PATH with its version', $code === 0 && str_contains(row($j, 'mingw-w64')['detail'] ?? '', '13-win32'), $out);
check('wine missing is only a warning', (row($j, 'wine')['status'] ?? '') === 'warn' && (row($j, 'wine')['fix'] ?? '') !== '', $out);
[$code, $out] = doctor(['--target', 'windows', '--json'], ['PHPN_CACHE' => $cache, 'MINGW_CC' => 'no-such-mingw-gcc']);
check('MINGW_CC that does not exist: exit 1 and an install command', $code === 1 && str_contains(row(json_decode($out, true), 'mingw-w64')['fix'] ?? '', 'install'), $out);

// ---- web ----------------------------------------------------------------------------------------------
[$code, $out] = doctor(['--target', 'web', '--json'], ['EMCC' => "$tmp/none/emcc", 'PHPN_CACHE' => $cache]);
check('EMCC pointing nowhere fails', $code === 1 && (row(json_decode($out, true), 'emscripten (emcc)')['status'] ?? '') === 'fail', $out);
put("$tmp/emsdk/upstream/emscripten/emcc", "#!/bin/sh\necho 'emcc (Emscripten gcc/clang-like replacement) 3.1.74 (abc)'\n", true);
put("$tmp/emsdk/upstream/bin/wasm-opt", "#!/bin/sh\n", true);
[$code, $out] = doctor(['--target', 'web', '--json'], ['EMSDK' => "$tmp/emsdk", 'PHPN_CACHE' => $cache]);
$j = json_decode($out, true);
check('emcc found through EMSDK, with version and wasm-opt', $code === 0 && str_contains(row($j, 'emscripten (emcc)')['detail'] ?? '', '3.1.74')
    && (row($j, 'wasm-opt (Binaryen)')['status'] ?? '') === 'ok', $out);

// ---- native and the default run ---------------------------------------------------------------------------
[$code, $out] = doctor(['--target', 'native', '--json'], ['PATH' => "$tmp/bin"]);
$j = json_decode($out, true);
check('no C compiler: exit 1', $code === 1 && (row($j, 'C compiler')['status'] ?? '') === 'fail' && row($j, 'C compiler')['fix'] !== '', $out);
[$code, $out] = doctor([], ['PATH' => (string)getenv('PATH'), 'ANDROID_NDK_HOME' => "$tmp/none"] + $android);
$hasCc = trim((string)shell_exec('command -v cc gcc clang 2>/dev/null')) !== '';
$pcre = $hasCc && trim((string)shell_exec("printf '#define PCRE2_CODE_UNIT_WIDTH 8\\n#include <pcre2.h>\\nint main(void){return 0;}' | cc -x c - -o /dev/null -lpcre2-8 2>&1 && echo ok")) === 'ok';
check('all targets: an Android problem does not change the exit code', !$pcre || $code === 0, $out);
check('all targets: every section is printed', (bool)preg_match('/^native\s/m', $out) && (bool)preg_match('/^web\s/m', $out)
    && (bool)preg_match('/^android\s/m', $out) && (bool)preg_match('/^windows\s/m', $out) && (bool)preg_match('/^ios\s/m', $out), $out);
[$code, $out] = doctor(['--target', 'symbian'], []);
check('unknown target: exit 2', $code === 2 && str_contains($out, 'unknown target'), $out);

exec('rm -rf ' . escapeshellarg($tmp));
echo $failures === 0 ? "\nall doctor tests passed\n" : "\n$failures failed\n";
exit($failures === 0 ? 0 : 1);
