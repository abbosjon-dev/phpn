<?php

declare(strict_types=1);

namespace Phpn\Tools;

/**
 * phpn doctor: checks the toolchains, SDKs and prebuilt libraries that every target needs. Each finding comes
 * with the exact command that fixes it.
 *
 *   phpn doctor                      all targets (the exit code only counts native problems)
 *   phpn doctor --target android     one target: the exit code is 1 if anything required for it is missing
 *   phpn doctor --json               machine-readable output
 *   phpn doctor --network            also check that package hosts can be reached (github.com, sqlite.org, ...)
 *
 * The lookups follow the Driver's own rules (ANDROID_NDK_HOME, ANDROID_HOME, EMCC/EMSDK, MINGW_CC, PHPN_CACHE,
 * PHPN_BUNDLETOOL), so the report tells you what a build would find.
 */
final class Doctor
{
    public const TARGETS = ['native', 'web', 'android', 'windows', 'ios'];

    /** minimum Android NDK major version (r25: llvm prebuilt layout, API 24 clang wrappers) */
    private const NDK_MIN = 25;
    private const NDK_URL = 'https://dl.google.com/android/repository/android-ndk-r27c-linux.zip';
    private const JDK_MIN = 17;

    /** @var list<array{target: string, name: string, status: string, detail: string, fix: string, required: bool}> */
    public array $rows = [];
    private ?string $pm = null;

    /** @param array<string, string> $env overrides for getenv() (tests) */
    public function __construct(private readonly string $root, private readonly array $env = [])
    {
    }

    public static function cli(string $root, array $args): int
    {
        $targets = self::TARGETS;
        $json = $network = false;
        $color = function_exists('posix_isatty') && @posix_isatty(STDOUT) && getenv('NO_COLOR') === false;
        for ($i = 0; $i < count($args); $i++) {
            $a = $args[$i];
            if ($a === '--json') {
                $json = true;
            } elseif ($a === '--network') {
                $network = true;
            } elseif ($a === '--no-color') {
                $color = false;
            } elseif ($a === '--target' || str_starts_with($a, '--target=')) {
                $t = str_contains($a, '=') ? substr($a, 9) : ($args[++$i] ?? '');
                $t = self::normalizeTarget($t);
                if ($t === null) {
                    fwrite(STDERR, "phpn doctor: unknown target (" . implode(', ', self::TARGETS) . ")\n");
                    return 2;
                }
                $targets = [$t];
            } elseif ($a === '-h' || $a === '--help') {
                echo "usage: phpn doctor [--target native|web|android|windows|ios] [--json] [--network] [--no-color]\n";
                return 0;
            } else {
                fwrite(STDERR, "phpn doctor: unknown option $a\n");
                return 2;
            }
        }
        $d = new self($root);
        $d->run($targets, $network);
        // without --target only the native toolchain decides the exit code: the other targets are optional
        $strict = count($targets) === 1 ? $targets : ['native'];
        $code = $d->failures($strict) ? 1 : 0;
        if ($json) {
            echo json_encode(['ok' => $code === 0, 'rows' => $d->rows], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), "\n";
        } else {
            echo $d->table($color);
            $f = $d->failures($strict);
            $w = count(array_filter($d->rows, fn ($r) => $r['status'] === 'warn' || ($r['status'] === 'fail' && !in_array($r, $f, true))));
            echo "\n", $code === 0 ? 'ok' : count($f) . ' problem' . (count($f) === 1 ? '' : 's'),
                $w ? ", $w warning" . ($w === 1 ? '' : 's') : '', $code === 0 && count($targets) > 1 ? ' (exit code counts native only; use --target to check another)' : '', "\n";
        }
        return $code;
    }

    public static function normalizeTarget(string $t): ?string
    {
        $t = strtolower($t);
        return match (true) {
            in_array($t, self::TARGETS, true) => $t,
            str_starts_with($t, 'android') => 'android',
            $t === 'windows-x64' || $t === 'win' => 'windows',
            $t === 'wasm' || $t === 'browser' => 'web',
            str_starts_with($t, 'ios') => 'ios',
            default => null,
        };
    }

    /** @param list<string> $targets */
    public function run(array $targets, bool $network = false): void
    {
        $this->php();
        foreach ($targets as $t) {
            $this->{'check' . ucfirst($t)}();
        }
        if ($network) {
            $this->network();
        }
    }

    /** required rows that failed, for the given targets ('all' rows belong to every target) */
    public function failures(array $targets): array
    {
        return array_values(array_filter($this->rows, fn ($r) => $r['status'] === 'fail' && $r['required']
            && ($r['target'] === 'all' || in_array($r['target'], $targets, true))));
    }

    // ---- checks ------------------------------------------------------------------------------------------

    private function php(): void
    {
        $v = PHP_VERSION;
        $ok = version_compare($v, '8.1.0', '>=');
        $this->add('all', 'php', $ok ? 'ok' : 'fail', "$v (" . PHP_BINARY . ')', $ok ? '' : $this->pkg('php'), true);
        $missing = array_values(array_filter(['tokenizer', 'json', 'mbstring'], fn ($e) => !extension_loaded($e)));
        $this->add('all', 'php extensions', $missing ? ($missing === ['mbstring'] ? 'warn' : 'fail') : 'ok',
            $missing ? 'missing: ' . implode(', ', $missing) : 'tokenizer, json, mbstring',
            $missing ? $this->pkg('php-ext', implode(' ', $missing)) : '', in_array('tokenizer', $missing, true) || in_array('json', $missing, true));
    }

    private function checkNative(): void
    {
        $cc = $this->env('CC') ?: ($this->which('cc') ?? $this->which('gcc') ?? $this->which('clang'));
        if ($cc === null || ($cc = $this->which($cc)) === null) {
            $this->add('native', 'C compiler', 'fail', 'no cc, gcc or clang in PATH', $this->pkg('cc'), true);
            return;
        }
        $this->add('native', 'C compiler', 'ok', $cc . ' ' . $this->firstLine([$cc, '--version'], '/(\d+\.\d+(\.\d+)?)/'), '', true);
        foreach ([
            ['pcre2', "#define PCRE2_CODE_UNIT_WIDTH 8\n#include <pcre2.h>", '-lpcre2-8', 'preg_* (always linked)', true],
            ['sqlite3', '#include <sqlite3.h>', '-lsqlite3', "PDO 'sqlite:' and db()", false],
            ['libcurl', '#include <curl/curl.h>', '-lcurl', 'curl_*() and https:// in http()', false],
            ['openssl', '#include <openssl/evp.h>', '-lcrypto', 'Phpn\Jwt RS256/ES256 without mbedTLS', false],
        ] as [$name, $inc, $lib, $use, $req]) {
            $ok = $this->linkProbe($cc, $inc, $lib);
            $this->add('native', $name, $ok ? 'ok' : ($req ? 'fail' : 'warn'), $ok ? "$lib — $use" : "cannot compile/link with $lib — needed for $use",
                $ok ? '' : $this->pkg($name), $req);
        }
        $this->cacheLib('native', 'mbedtls', 'libmbedtls_all.a', 'PHPN_TLS=mbedtls / Jwt (optional)', false);
        $gdb = $this->which('gdb');
        $lldb = $this->which('lldb');
        $this->add('native', 'debugger', $gdb || $lldb ? 'ok' : 'warn', $gdb ? "gdb ($gdb) — phpn debug / phpn dap" : ($lldb ? "lldb only ($lldb): phpn debug --lldb; phpn dap needs gdb" : 'no gdb — phpn debug / phpn dap'),
            $gdb ? '' : $this->pkg('gdb'), false);
    }

    private function checkWeb(): void
    {
        $emcc = $this->emcc();
        if ($emcc === null) {
            $this->add('web', 'emscripten (emcc)', 'fail', 'not found in EMCC, PATH, $EMSDK, /opt/emsdk or ~/emsdk',
                'git clone https://github.com/emscripten-core/emsdk ~/emsdk && cd ~/emsdk && ./emsdk install latest && ./emsdk activate latest && source ./emsdk_env.sh', true);
            return;
        }
        if (!is_file($emcc)) {
            $this->add('web', 'emscripten (emcc)', 'fail', "EMCC=$emcc does not exist", 'unset EMCC  # or point it at emsdk/upstream/emscripten/emcc', true);
            return;
        }
        $ver = $this->firstLine([$emcc, '--version'], '/(\d+\.\d+\.\d+)/', 60);
        $this->add('web', 'emscripten (emcc)', 'ok', trim("$emcc $ver"), '', true);
        $wasmOpt = dirname(realpath($emcc) ?: $emcc, 2) . '/bin/wasm-opt';
        $wasmOpt = is_file($wasmOpt) ? $wasmOpt : $this->which('wasm-opt');
        $this->add('web', 'wasm-opt (Binaryen)', $wasmOpt ? 'ok' : 'fail', $wasmOpt ?? 'not next to emcc nor in PATH',
            $wasmOpt ? '' : 'cd ~/emsdk && ./emsdk install latest && ./emsdk activate latest', true);
        $this->cacheLib('web', 'pcre2', 'libpcre2-8.a', 'preg_* (without it: compiled with PHPN_NO_PCRE)', false);
        $this->cacheLib('web', 'sqlite', 'libsqlite3.a', "PDO 'sqlite:'", false);
    }

    private function checkAndroid(): void
    {
        // NDK
        $ndk = $this->env('ANDROID_NDK_HOME') ?: '/root/android/android-ndk-r27c';
        $sdk = $this->env('ANDROID_HOME') ?: '/root/android/sdk';
        $props = @file_get_contents("$ndk/source.properties");
        if ($props === false) {
            $found = glob("$sdk/ndk/*/source.properties") ?: [];
            rsort($found, SORT_NATURAL);
            $fix = $found ? 'export ANDROID_NDK_HOME=' . dirname($found[0])
                : "curl -LO " . self::NDK_URL . " && unzip -q android-ndk-r27c-linux.zip -d ~/android && export ANDROID_NDK_HOME=~/android/android-ndk-r27c";
            $this->add('android', 'NDK', 'fail', ($this->env('ANDROID_NDK_HOME') ? 'ANDROID_NDK_HOME' : 'default') . " $ndk not found", $fix, true);
        } else {
            preg_match('/Pkg\.Revision\s*=\s*([\d.]+)/', $props, $m);
            $rev = $m[1] ?? '?';
            $major = (int)$rev;
            $clang = "$ndk/toolchains/llvm/prebuilt/linux-x86_64/bin/aarch64-linux-android24-clang";
            if ($major < self::NDK_MIN) {
                $this->add('android', 'NDK', 'fail', "$ndk r$major ($rev): need r" . self::NDK_MIN . '+',
                    "curl -LO " . self::NDK_URL . " && unzip -q android-ndk-r27c-linux.zip -d ~/android && export ANDROID_NDK_HOME=~/android/android-ndk-r27c", true);
            } elseif (!is_file($clang)) {
                $this->add('android', 'NDK', 'fail', "$ndk ($rev): no linux-x86_64 clang (" . basename($clang) . ')', 'use the Linux NDK package: ' . self::NDK_URL, true);
            } else {
                $this->add('android', 'NDK', 'ok', "$ndk ($rev)", '', true);
            }
        }
        // SDK: build-tools + platform (APK builds only; a static binary or .so needs just the NDK)
        $sdkman = "\$ANDROID_HOME/cmdline-tools/latest/bin/sdkmanager --sdk_root=\$ANDROID_HOME";
        if (!is_dir($sdk)) {
            $this->add('android', 'SDK', 'fail', ($this->env('ANDROID_HOME') ? 'ANDROID_HOME' : 'default') . " $sdk not found (needed for .apk/.aab)",
                'mkdir -p ~/android/sdk && export ANDROID_HOME=~/android/sdk  # then install cmdline-tools from https://developer.android.com/studio#command-line-tools-only', true);
        } else {
            $bt = glob("$sdk/build-tools/*", GLOB_ONLYDIR) ?: [];
            usort($bt, 'version_compare');
            $b = end($bt) ?: null;
            $missing = $b === null ? [] : array_values(array_filter(['aapt2', 'd8', 'zipalign', 'apksigner'], fn ($t) => !is_file("$b/$t")));
            $this->add('android', 'SDK build-tools', $b && !$missing ? 'ok' : 'fail',
                $b ? basename($b) . ($missing ? ' (missing ' . implode(', ', $missing) . ')' : '') . " in $sdk" : "none in $sdk/build-tools",
                $b && !$missing ? '' : "$sdkman \"build-tools;34.0.0\"", true);
            $pl = glob("$sdk/platforms/android-*/android.jar") ?: [];
            natsort($pl);
            $p = $pl ? basename(dirname((string)end($pl))) : null;
            $this->add('android', 'SDK platform', $p ? 'ok' : 'fail', $p ? "$p in $sdk" : "no platforms/android-*/android.jar in $sdk",
                $p ? '' : "$sdkman \"platforms;android-34\"", true);
        }
        // JDK: javac for the Java activity, java for apksigner/d8/bundletool
        $javac = $this->javaTool('javac');
        if ($javac === null) {
            $this->add('android', 'JDK', 'fail', 'javac not found (JAVA_HOME or PATH)', $this->pkg('jdk'), true);
        } else {
            $ver = $this->firstLine([$javac, '-version'], '/^javac\s+(\d+[\w.+-]*)/m');
            $major = (int)$ver;
            $this->add('android', 'JDK', $major >= self::JDK_MIN ? 'ok' : 'fail', "$javac $ver" . ($major >= self::JDK_MIN ? '' : ' (need ' . self::JDK_MIN . '+ for build-tools 34)'),
                $major >= self::JDK_MIN ? '' : $this->pkg('jdk'), true);
        }
        $adb = null;
        foreach ([$this->env('ADB'), "$sdk/platform-tools/adb", ($this->env('ANDROID_SDK_ROOT') ?: '/nonexistent') . '/platform-tools/adb'] as $a) {
            if ($a && is_executable($a)) {
                $adb = $a;
                break;
            }
        }
        $adb ??= $this->which('adb');
        $this->add('android', 'adb', $adb ? 'ok' : 'warn', $adb ?? 'not found — phpn run/dev on a device', $adb ? '' : "$sdkman \"platform-tools\"", false);
        $bundle = null;
        foreach ([$this->env('PHPN_BUNDLETOOL'), $this->cache() . '/bundletool.jar', "$sdk/bundletool.jar"] as $j) {
            if ($j && is_file($j)) {
                $bundle = $j;
                break;
            }
        }
        $this->add('android', 'bundletool', $bundle ? 'ok' : 'warn', $bundle ?? 'not found — only needed for .aab',
            $bundle ? '' : 'curl -L -o ' . $this->cache() . '/bundletool.jar https://github.com/google/bundletool/releases/download/1.17.2/bundletool-all-1.17.2.jar', false);
        foreach (['android-arm64', 'android-x86_64'] as $t) {
            $this->cacheLib($t, 'pcre2', 'libpcre2-8.a', 'preg_*', false, 'android');
            $this->cacheLib($t, 'sqlite', 'libsqlite3.a', "PDO 'sqlite:'", false, 'android');
            $this->cacheLib($t, 'mbedtls', 'libmbedtls_all.a', 'https:// in http(), Jwt', false, 'android');
        }
    }

    private function checkWindows(): void
    {
        $cc = $this->env('MINGW_CC') ?: 'x86_64-w64-mingw32-gcc';
        $p = $this->which($cc);
        $this->add('windows', 'mingw-w64', $p ? 'ok' : 'fail', $p ? $p . ' ' . $this->firstLine([$p, '--version'], '/\)\s+(\S+)/') : "$cc not found",
            $p ? '' : $this->pkg('mingw'), true);
        $wine = $this->which('wine') ?? $this->which('wine64');
        $this->add('windows', 'wine', $wine ? 'ok' : 'warn', $wine ? "$wine — phpn run/test --target windows-x64" : 'not found — only needed to run .exe files here',
            $wine ? '' : $this->pkg('wine'), false);
        $this->cacheLib('windows-x64', 'pcre2', 'libpcre2-8.a', 'preg_* (without it: PHPN_NO_PCRE)', false, 'windows');
        $this->cacheLib('windows-x64', 'sqlite', 'libsqlite3.a', "PDO 'sqlite:'", false, 'windows');
        $this->cacheLib('windows-x64', 'mbedtls', 'libmbedtls_all.a', 'https:// in http()', false, 'windows');
    }

    private function checkIos(): void
    {
        if (PHP_OS_FAMILY !== 'Darwin') {
            $this->add('ios', 'Xcode', 'skip', 'needs macOS — phpn ios still exports an Xcode project here', '', false);
            return;
        }
        $dev = trim((string)@shell_exec('xcode-select -p 2>/dev/null'));
        $ver = $this->firstLine(['xcodebuild', '-version'], '/Xcode\s+([\d.]+)/');
        $this->add('ios', 'Xcode', $dev !== '' && $ver !== '' ? 'ok' : 'fail', $dev !== '' && $ver !== '' ? "Xcode $ver ($dev)" : ($dev !== '' ? "only the command line tools ($dev)" : 'not installed'),
            $ver !== '' ? '' : 'install Xcode from the App Store, then: sudo xcode-select -s /Applications/Xcode.app/Contents/Developer', true);
        $xg = $this->which('xcodegen');
        $this->add('ios', 'xcodegen', $xg ? 'ok' : 'warn', $xg ?? 'not found — the exported project.yml needs it', $xg ? '' : 'brew install xcodegen', false);
        foreach (['ios', 'ios-simulator'] as $t) {
            $this->cacheLib($t, 'pcre2', 'libpcre2-8.a', 'preg_* (or --pcre2-src)', false, 'ios');
            $this->cacheLib($t, 'mbedtls', 'libmbedtls_all.a', 'https:// in http()', false, 'ios');
        }
    }

    private function network(): void
    {
        foreach (['github.com' => 'git packages, mbedTLS/PCRE2 sources', 'www.sqlite.org' => 'SQLite amalgamation', 'dl.google.com' => 'Android NDK/SDK'] as $host => $why) {
            $t = microtime(true);
            $ctx = stream_context_create(['http' => ['method' => 'HEAD', 'timeout' => 5, 'ignore_errors' => true, 'follow_location' => 0]]);
            $ok = @file_get_contents("https://$host/", false, $ctx) !== false || !empty($http_response_header ?? []);
            $this->add('network', $host, $ok ? 'ok' : 'warn', $ok ? sprintf('%.0f ms — %s', (microtime(true) - $t) * 1000, $why) : "unreachable — $why",
                $ok ? '' : 'check the proxy settings (HTTPS_PROXY) or the firewall', false);
            unset($http_response_header);
        }
    }

    // ---- helpers -----------------------------------------------------------------------------------------

    private function add(string $target, string $name, string $status, string $detail, string $fix, bool $required): void
    {
        $this->rows[] = compact('target', 'name', 'status', 'detail', 'fix', 'required');
    }

    private function cacheLib(string $target, string $lib, string $file, string $use, bool $required, ?string $group = null): void
    {
        $dir = $this->cache() . "/$target/$lib";
        $ok = is_file("$dir/$file");
        $script = ['pcre2' => 'tools/build-pcre2-android.sh', 'sqlite' => 'tools/build-sqlite-android.sh', 'mbedtls' => 'tools/build-mbedtls.sh'][$lib];
        $src = [
            'pcre2' => ['curl -LO https://github.com/PCRE2Project/pcre2/releases/download/pcre2-10.44/pcre2-10.44.tar.bz2 && tar xf pcre2-10.44.tar.bz2', 'pcre2-10.44'],
            'sqlite' => ['curl -LO https://www.sqlite.org/2024/sqlite-amalgamation-3460100.zip && unzip -q sqlite-amalgamation-3460100.zip', 'sqlite-amalgamation-3460100'],
            'mbedtls' => ['curl -LO https://github.com/Mbed-TLS/mbedtls/releases/download/mbedtls-3.6.2/mbedtls-3.6.2.tar.bz2 && tar xf mbedtls-3.6.2.tar.bz2', 'mbedtls-3.6.2'],
        ][$lib];
        $fix = $ok ? '' : "{$src[0]} && PHPN_TARGET=$target {$this->root}/$script {$src[1]}";
        $this->add($group ?? $target, "$lib ($target)", $ok ? 'ok' : ($required ? 'fail' : 'warn'), ($ok ? $dir : "missing $dir/$file") . " — $use", $fix, $required);
    }

    private function cache(): string
    {
        return $this->env('PHPN_CACHE') ?: ($this->env('XDG_CACHE_HOME') ?: ($this->env('HOME') ?: sys_get_temp_dir()) . '/.cache') . '/phpn';
    }

    private function emcc(): ?string
    {
        if ($e = $this->env('EMCC')) {
            return $e;
        }
        if ($p = $this->which('emcc')) {
            return $p;
        }
        foreach ([$this->env('EMSDK'), '/opt/emsdk', ($this->env('HOME') ?: '') . '/emsdk'] as $sdk) {
            if ($sdk && is_file("$sdk/upstream/emscripten/emcc")) {
                return "$sdk/upstream/emscripten/emcc";
            }
        }
        return null;
    }

    private function javaTool(string $tool): ?string
    {
        $home = $this->env('JAVA_HOME');
        if ($home && is_executable("$home/bin/$tool")) {
            return "$home/bin/$tool";
        }
        return $this->which($tool);
    }

    private function env(string $name): string
    {
        if (array_key_exists($name, $this->env)) {
            return $this->env[$name];
        }
        return (string)getenv($name);
    }

    /** executable path for a command name (or an absolute path), using $PATH */
    public function which(string $cmd): ?string
    {
        if ($cmd === '') {
            return null;
        }
        if (str_contains($cmd, '/')) {
            return is_file($cmd) && is_executable($cmd) ? $cmd : null;
        }
        foreach (explode(PATH_SEPARATOR, $this->env('PATH')) as $dir) {
            if ($dir !== '' && is_file("$dir/$cmd") && is_executable("$dir/$cmd")) {
                return "$dir/$cmd";
            }
        }
        return null;
    }

    /** first match of $re in the command's output (stdout + stderr), '' when it fails */
    private function firstLine(array $cmd, string $re, int $timeout = 10): string
    {
        $out = $this->exec($cmd, $timeout);
        return $out !== null && preg_match($re, $out, $m) ? $m[1] : '';
    }

    private function exec(array $cmd, int $timeout = 10, string $stdin = ''): ?string
    {
        $env = array_merge(getenv(), $this->env);
        $p = @proc_open($cmd, [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes, null, $env);
        if (!is_resource($p)) {
            return null;
        }
        fwrite($pipes[0], $stdin);
        fclose($pipes[0]);
        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);
        $out = '';
        $end = microtime(true) + $timeout;
        while (true) {
            $r = [$pipes[1], $pipes[2]];
            $w = $e = null;
            if (@stream_select($r, $w, $e, 0, 100_000)) {
                foreach ($r as $s) {
                    $out .= (string)fread($s, 65536);
                }
            }
            $st = proc_get_status($p);
            if (!$st['running']) {
                $out .= stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
                proc_close($p);
                return $st['exitcode'] === 0 ? $out : ($out !== '' ? $out : null);
            }
            if (microtime(true) > $end) {
                proc_terminate($p, 9);
                proc_close($p);
                return null;
            }
        }
    }

    /** compiles and links a tiny program against a system library */
    private function linkProbe(string $cc, string $include, string $lib): bool
    {
        $exe = tempnam(sys_get_temp_dir(), 'phpn-doctor-');
        $env = array_merge(getenv(), $this->env);
        $p = @proc_open([$cc, '-x', 'c', '-', '-o', $exe, $lib], [['pipe', 'r'], ['file', '/dev/null', 'w'], ['file', '/dev/null', 'w']], $pipes, null, $env);
        if (!is_resource($p)) {
            @unlink($exe);
            return false;
        }
        fwrite($pipes[0], "$include\nint main(void) { return 0; }\n");
        fclose($pipes[0]);
        $ok = proc_close($p) === 0;
        @unlink($exe);
        return $ok;
    }

    /** the install command for a package on this machine's package manager */
    private function pkg(string $what, string $extra = ''): string
    {
        $this->pm ??= PHP_OS_FAMILY === 'Darwin' ? 'brew' : (array_values(array_filter(['apt-get', 'dnf', 'pacman', 'apk', 'zypper'], fn ($m) => $this->which($m) !== null))[0] ?? 'apt-get');
        $names = [
            //            apt-get                    dnf                      pacman              apk              brew                zypper
            'cc'      => ['build-essential',        'gcc',                   'base-devel',       'build-base',    null,               'gcc'],
            'pcre2'   => ['libpcre2-dev',           'pcre2-devel',           'pcre2',            'pcre2-dev',     'pcre2',            'pcre2-devel'],
            'sqlite3' => ['libsqlite3-dev',         'sqlite-devel',          'sqlite',           'sqlite-dev',    'sqlite',           'sqlite3-devel'],
            'libcurl' => ['libcurl4-openssl-dev',   'libcurl-devel',         'curl',             'curl-dev',      'curl',             'libcurl-devel'],
            'openssl' => ['libssl-dev',             'openssl-devel',         'openssl',          'openssl-dev',   'openssl',          'libopenssl-devel'],
            'gdb'     => ['gdb',                    'gdb',                   'gdb',              'gdb',           'gdb',              'gdb'],
            'mingw'   => ['gcc-mingw-w64-x86-64',   'mingw64-gcc',           'mingw-w64-gcc',    null,            'mingw-w64',        'mingw64-cross-gcc'],
            'wine'    => ['wine',                   'wine',                  'wine',             'wine',          '--cask wine-stable', 'wine'],
            'jdk'     => ['openjdk-17-jdk-headless', 'java-17-openjdk-devel', 'jdk17-openjdk',   'openjdk17',     'openjdk@17',       'java-17-openjdk-devel'],
            'php'     => ['php-cli',                'php-cli',               'php',              'php83',         'php',              'php8'],
            'php-ext' => ['php-mbstring',           'php-mbstring',          'php',              'php83-mbstring', 'php',             'php8-mbstring'],
        ];
        $col = ['apt-get' => 0, 'dnf' => 1, 'pacman' => 2, 'apk' => 3, 'brew' => 4, 'zypper' => 5][$this->pm];
        $name = $names[$what][$col] ?? null;
        if ($what === 'cc' && $this->pm === 'brew') {
            return 'xcode-select --install';
        }
        if ($name === null) {
            return "install $what with your package manager";
        }
        $sudo = $this->pm === 'brew' ? '' : 'sudo ';
        return match ($this->pm) {
            'apt-get' => "{$sudo}apt-get install -y $name",
            'dnf' => "{$sudo}dnf install -y $name",
            'pacman' => "{$sudo}pacman -S --needed $name",
            'apk' => "{$sudo}apk add $name",
            'zypper' => "{$sudo}zypper install -y $name",
            default => "brew install $name",
        };
    }

    // ---- output ------------------------------------------------------------------------------------------

    public function table(bool $color = false): string
    {
        $mark = ['ok' => 'ok', 'warn' => 'warn', 'fail' => 'FAIL', 'skip' => 'skip'];
        $paint = ['ok' => "\e[32m", 'warn' => "\e[33m", 'fail' => "\e[31m", 'skip' => "\e[2m"];
        $w = [0, 0];
        foreach ($this->rows as $r) {
            $w[0] = max($w[0], strlen($r['target']));
            $w[1] = max($w[1], strlen($r['name']));
        }
        $out = sprintf("%-{$w[0]}s  %-{$w[1]}s  %-4s  %s\n", 'TARGET', 'CHECK', '', 'DETAIL');
        $last = null;
        foreach ($this->rows as $r) {
            if ($last !== null && $last !== $r['target']) {
                $out .= "\n";
            }
            $last = $r['target'];
            $st = str_pad($mark[$r['status']], 4);
            if ($color) {
                $st = $paint[$r['status']] . $st . "\e[0m";
            }
            $out .= sprintf("%-{$w[0]}s  %-{$w[1]}s  %s  %s\n", $r['target'], $r['name'], $st, $r['detail']);
            if ($r['fix'] !== '') {
                $out .= str_repeat(' ', $w[0] + $w[1] + 10) . 'fix: ' . $r['fix'] . "\n";
            }
        }
        return $out;
    }
}
