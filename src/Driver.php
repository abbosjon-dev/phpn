<?php

declare(strict_types=1);

namespace Phpn;

use Phpn\Compiler\CodeGen;

/**
 * Kompilyatsiya quvuri: manba -> tokenlar -> AST -> C -> native binary.
 * Target'lar: native (joriy kompyuter), android-arm64 (NDK: statik binary, .so yoki .apk).
 */
final class Driver
{
    public string $cc;
    public string $optLevel = '-O2';
    public array $extraCflags = [];
    public bool $verbose = false;
    public bool $useUi = false;
    /** @var array<string, true> yoqilgan modullar */
    public array $modules = [];

    /**
     * Ixtiyoriy modullar: faqat dastur ishlatsa qo'shiladi.
     * detect — manbada qidiriladigan regex; lib — PHP'da yozilgan qismi; c — runtime C fayllari; libs — linker flaglari.
     */
    private const MODULES = [
        // C fayllari va kutubxonalari backend'ga bog'liq — uiParts()
        'ui' => ['title' => 'Phpn\\Ui GUI', 'detect' => '/Phpn\\\\Ui\\b/', 'lib' => ['lib/Ui.php']],
        'net' => ['title' => 'socketlar', 'detect' => '/\\b(stream_socket_\\w+|fsockopen|stream_select)\\s*\\(|Phpn\\\\Http\\b/', 'lib' => ['lib/net.php']],
        'url' => ['title' => 'URL funksiyalari', 'detect' => '/\\b(parse_str|parse_url|rawurl(en|de)code)\\s*\\(|PHP_URL_/', 'lib' => ['lib/url.php']],
        'http' => ['title' => 'HTTP server', 'detect' => '/Phpn\\\\Http\\b/', 'lib' => ['lib/Http.php'], 'requires' => ['net', 'url']],
        'curl' => ['title' => 'curl (libcurl)', 'detect' => '/\\bcurl_\\w+\\s*\\(/', 'lib' => ['lib/curl.php'], 'c' => ['mod_curl.c'],
            'libs' => ['-lcurl'], 'native_only' => true],
        'pdo' => ['title' => 'PDO', 'detect' => '/\\bPDO(Statement|Exception)?\\b/', 'lib' => ['lib/pdo.php'], 'native_only' => true],
        // PDO drayverlari: DSN prefiksi bo'yicha; PDO ishlatilib, drayver topilmasa — sqlite
        'pdo_sqlite' => ['title' => 'PDO SQLite', 'detect' => '/[\'"]sqlite:/', 'lib' => ['lib/pdo_sqlite.php'], 'c' => ['mod_sqlite.c'], 'libs' => ['-lsqlite3'],
            'requires' => ['pdo'], 'native_only' => true],
        'pdo_pgsql' => ['title' => 'PDO PostgreSQL', 'detect' => '/[\'"]pgsql:/', 'lib' => ['lib/pdo_pgsql.php'], 'c' => ['mod_pgsql.c'],
            'libs' => ['-lpq'], 'cflags' => ['-I/usr/include/postgresql'], 'requires' => ['pdo'], 'native_only' => true],
        'pdo_mysql' => ['title' => 'PDO MySQL', 'detect' => '/[\'"]mysql:/', 'lib' => ['lib/pdo_mysql.php'], 'c' => ['mod_mysql.c'],
            'libs' => ['-lmariadb'], 'cflags' => ['-I/usr/include/mariadb'], 'requires' => ['pdo'], 'native_only' => true],
    ];

    /** UI backend: x11 (desktop, cairo), headless (dasturiy renderer + PNG), android (NativeActivity) */
    public ?string $uiBackend = null;

    public function uiBackendName(): string
    {
        return $this->uiBackend ?? ($this->target === 'android-arm64' ? ($this->shared ? 'android' : 'headless') : 'x11');
    }

    /** @return array{0: string[], 1: string[]} [C fayllar, linker flaglari] */
    private function uiParts(): array
    {
        return match ($this->uiBackendName()) {
            'x11' => [['ui_x11.c'], ['-lX11', '-lcairo']],
            'headless' => [['ui_soft.c', 'ui_headless.c'], []],
            'android' => [['ui_soft.c', 'ui_android.c'], ['-landroid']],
            default => throw new CompileError("noma'lum UI backend: {$this->uiBackend} (x11, headless, android)"),
        };
    }

    private function moduleC(string $m): array
    {
        return $m === 'ui' ? $this->uiParts()[0] : (self::MODULES[$m]['c'] ?? []);
    }

    private function moduleLibs(string $m): array
    {
        return $m === 'ui' ? $this->uiParts()[1] : (self::MODULES[$m]['libs'] ?? []);
    }

    /** modul C fayliga xos qo'shimcha flaglar (masalan, -I/usr/include/postgresql) */
    private function srcCflags(string $src): array
    {
        foreach (self::MODULES as $m) {
            if (in_array(basename($src), $m['c'] ?? [], true)) {
                return $m['cflags'] ?? [];
            }
        }
        return [];
    }

    private function enableModule(string $name): void
    {
        foreach (self::MODULES[$name]['requires'] ?? [] as $r) {
            $this->enableModule($r);
        }
        $this->modules[$name] = true;
    }
    public string $target = 'native';
    /** true: dastur o'rniga umumiy kutubxona (.so) — Android ilovasi uchun */
    public bool $shared = false;
    /** @var array<string, true> declare(strict_types=1) bo'lgan fayllar */
    private array $strictFiles = [];

    public function __construct(private readonly string $root)
    {
        $this->cc = getenv('CC') ?: 'cc';
        $extra = getenv('CFLAGS');
        if ($extra) {
            $this->extraCflags = preg_split('/\s+/', trim($extra));
        }
    }

    public function setTarget(string $target): void
    {
        if (!in_array($target, ['native', 'android-arm64'], true)) {
            throw new CompileError("unknown target: $target (native, android-arm64)");
        }
        $this->target = $target;
        if ($target === 'android-arm64') {
            $clang = $this->ndk() . '/toolchains/llvm/prebuilt/linux-x86_64/bin/aarch64-linux-android24-clang';
            if (!is_file($clang)) {
                throw new CompileError("Android NDK topilmadi: $clang (ANDROID_NDK_HOME ni o'rnating)");
            }
            $this->cc = $clang;
        }
    }

    private function ndk(): string
    {
        return getenv('ANDROID_NDK_HOME') ?: '/root/android/android-ndk-r27c';
    }

    private function sdk(): string
    {
        return getenv('ANDROID_HOME') ?: '/root/android/sdk';
    }

    public function parseFile(string $file): array
    {
        $src = @file_get_contents($file);
        if ($src === false) {
            throw new CompileError("cannot read file: $file");
        }
        $tokens = (new Lexer($src, $file))->tokenize();
        $parser = new Parser($tokens, $file);
        $stmts = $parser->parseProgram();
        if ($parser->strictTypes) {
            $this->strictFiles[realpath($file) ?: $file] = true;
        }
        return $stmts;
    }

    public function compileToC(string $file): string
    {
        $exp = new IncludeExpander(fn (string $f) => $this->parseFile($f));
        $ast = $exp->load($file);
        $prelude = $exp->load($this->root . '/src/prelude.php');
        $ast = $this->autoload($exp, $file, $ast, $prelude);
        // Modullar: manbada ishlatilgan bo'lsa, PHP kutubxonasi qo'shiladi va C qismi/kutubxonalari ulanadi
        $this->modules = [];
        $text = '';
        foreach ($exp->files as $f) {
            $text .= (string)@file_get_contents($f) . "\n";
        }
        foreach (self::MODULES as $name => $m) {
            if (preg_match($m['detect'], $text)) {
                $this->enableModule($name);
            }
        }
        if (isset($this->modules['pdo']) && !isset($this->modules['pdo_pgsql']) && !isset($this->modules['pdo_mysql'])) {
            $this->enableModule('pdo_sqlite'); // DSN o'zgaruvchida bo'lsa ham eski xatti-harakat saqlanadi
        }
        $this->useUi = isset($this->modules['ui']);
        foreach (array_keys($this->modules) as $name) {
            $m = self::MODULES[$name];
            if (!empty($m['native_only']) && $this->target !== 'native') {
                throw new CompileError("'$name' moduli ({$m['title']}) hozircha {$this->target} uchun mavjud emas");
            }
            foreach ($m['lib'] ?? [] as $lib) {
                $prelude = array_merge($prelude, $exp->load($this->root . '/' . $lib));
            }
        }
        $gen = new CodeGen($file);
        $gen->files = $exp->files;
        $gen->modules = array_keys($this->modules);
        foreach ($exp->files as $i => $f) {
            if (isset($this->strictFiles[$f])) {
                $gen->strictFiles[$i] = true;
            }
        }
        return $gen->generate($ast, $prelude);
    }

    /**
     * Kompilyatsiya vaqtidagi autoload: phpn.json/composer.json'dagi "files" va
     * kodda ishlatilgan, lekin e'lon qilinmagan klasslar uchun PSR-4 fayllari.
     */
    private function autoload(IncludeExpander $exp, string $file, array $ast, array $prelude): array
    {
        $pk = Packages::forFile($file);
        if (!$pk->psr4 && !$pk->files) {
            return $ast;
        }
        $extra = [];
        foreach ($pk->files as $f) {
            if (!in_array(realpath($f) ?: $f, $exp->files, true)) {
                $extra = array_merge($extra, $exp->load($f));
            }
        }
        $declared = Packages::classDecls(array_merge($prelude, $ast, $extra));
        $pending = Packages::classRefs(array_merge($ast, $extra));
        $tried = [];
        while ($pending) {
            $next = [];
            foreach ($pending as $lc => $name) {
                if (isset($declared[$lc]) || isset($tried[$lc])) {
                    continue;
                }
                $tried[$lc] = true;
                $f = $pk->resolveClass($name);
                if ($f === null || in_array($f, $exp->files, true)) {
                    continue;
                }
                if ($this->verbose) {
                    fwrite(STDERR, "autoload: $name -> $f\n");
                }
                $stmts = $exp->load($f);
                $extra = array_merge($extra, $stmts);
                Packages::classDecls($stmts, $declared);
                Packages::classRefs($stmts, $next);
            }
            $pending = $next;
        }
        return array_merge($extra, $ast);
    }

    public function build(string $file, string $output): void
    {
        $c = $this->compileToC($file);
        $buildDir = $this->cacheDir() . '/build';
        @mkdir($buildDir, 0777, true);
        $cFile = $buildDir . '/' . md5($file . microtime()) . '.c';
        file_put_contents($cFile, $c);
        try {
            $objs = $this->runtimeObjects();
            $cmd = array_merge([$this->cc], $this->baseFlags(), ['-w', '-I', $this->root . '/runtime', $cFile], $objs,
                ['-o', $output], $this->linkFlags());
            $this->run($cmd, 'C compilation failed (this is a phpn bug — please report it with the source file)');
        } finally {
            if (!getenv('PHPN_KEEP_C')) {
                @unlink($cFile);
            } else {
                fwrite(STDERR, "phpn: C fayl saqlandi: $cFile\n");
            }
        }
    }

    private function pcreDir(): ?string
    {
        if ($this->target === 'native') {
            return null;
        }
        $d = $this->cacheDir() . '/' . $this->target . '/pcre2';
        return is_file("$d/libpcre2-8.a") ? $d : null;
    }

    private function baseFlags(): array
    {
        $f = ['-std=gnu11', $this->optLevel];
        if ($this->target === 'android-arm64') {
            $pcre = $this->pcreDir();
            $f = array_merge($f, ['-fno-emulated-tls'], $pcre ? ['-I', "$pcre/include", '-DPCRE2_STATIC'] : ['-DPHPN_NO_PCRE']);
            if ($this->shared) {
                $f = array_merge($f, ['-fPIC', '-DPHPN_LIB']);
            }
        }
        return array_merge($f, $this->extraCflags);
    }

    private function linkFlags(): array
    {
        if ($this->target === 'android-arm64') {
            $pcre = $this->pcreDir();
            $libs = $pcre ? ["$pcre/libpcre2-8.a"] : [];
            foreach (array_keys($this->modules) as $m) {
                $libs = array_merge($libs, $this->moduleLibs($m));
            }
            if ($this->shared) {
                return array_merge(['-shared', '-Wl,-soname,libphpnapp.so'], $libs, ['-lm', '-llog']);
            }
            return array_merge(['-static'], $libs, ['-lm']);
        }
        $libs = ['-lm', '-lpcre2-8'];
        foreach (array_keys($this->modules) as $m) {
            $libs = array_merge($libs, $this->moduleLibs($m));
        }
        return $libs;
    }

    private function cacheDir(): string
    {
        return getenv('PHPN_CACHE') ?: (getenv('XDG_CACHE_HOME') ?: (getenv('HOME') ?: sys_get_temp_dir()) . '/.cache') . '/phpn';
    }

    /** Runtime fayllarini bir marta kompilyatsiya qilib keshlaydi */
    private function runtimeObjects(): array
    {
        $sources = array_values(array_filter(glob($this->root . '/runtime/*.c'),
            fn ($f) => !str_starts_with(basename($f), 'ui_') && !str_starts_with(basename($f), 'mod_')));
        foreach (array_keys($this->modules) as $m) {
            foreach ($this->moduleC($m) as $c) {
                $sources[] = $this->root . '/runtime/' . $c;
            }
        }
        if ($this->shared && $this->target === 'android-arm64' && !(isset($this->modules['ui']) && $this->uiBackendName() === 'android')) {
            $sources[] = $this->root . '/runtime/android/jni_glue.c';
        }
        sort($sources);
        $hash = md5(implode('|', array_merge(
            array_map('md5_file', $sources),
            [md5_file($this->root . '/runtime/phpn.h'), $this->cc, $this->target],
            $this->baseFlags(),
        )));
        $dir = $this->cacheDir() . "/runtime-$hash";
        $objs = [];
        foreach ($sources as $src) {
            $obj = $dir . '/' . basename($src, '.c') . '.o';
            $objs[] = $obj;
            if (is_file($obj)) {
                continue;
            }
            @mkdir($dir, 0777, true);
            $tmp = $obj . '.' . getmypid() . '.tmp';
            $this->run(array_merge([$this->cc], $this->baseFlags(), $this->srcCflags($src), ['-Wall', '-I', $this->root . '/runtime', '-c', $src, '-o', $tmp]),
                'runtime compilation failed');
            rename($tmp, $obj);
        }
        return $objs;
    }

    /**
     * Android ilovasi (.apk): PHP kodi -> libphpnapp.so (ARM64) + Java Activity, imzolangan.
     */
    public function buildApk(string $file, string $output, string $appName, string $package = 'uz.phpn.app'): void
    {
        $this->setTarget('android-arm64');
        $this->shared = true;
        $sdk = $this->sdk();
        $bt = glob("$sdk/build-tools/*");
        rsort($bt);
        $bt = $bt[0] ?? throw new CompileError("Android SDK build-tools topilmadi ($sdk)");
        $plat = glob("$sdk/platforms/android-*/android.jar");
        rsort($plat);
        $androidJar = $plat[0] ?? throw new CompileError("Android SDK platformasi topilmadi ($sdk)");

        $work = $this->cacheDir() . '/apk-' . md5($file . microtime());
        @mkdir("$work/lib/arm64-v8a", 0777, true);
        @mkdir("$work/classes", 0777, true);
        @mkdir("$work/java", 0777, true);
        try {
            $this->build($file, "$work/lib/arm64-v8a/libphpnapp.so");

            $tpl = $this->root . '/runtime/android';
            // UI ilovasi: Java kodsiz NativeActivity (ui_android.c); aks holda konsol uchun Java Activity + JNI
            $native = isset($this->modules['ui']) && $this->uiBackendName() === 'android';
            $manifest = str_replace(['{{PACKAGE}}', '{{LABEL}}'], [$package, htmlspecialchars($appName, ENT_QUOTES)],
                file_get_contents($native ? "$tpl/AndroidManifest-native.xml" : "$tpl/AndroidManifest.xml"));
            file_put_contents("$work/AndroidManifest.xml", $manifest);
            $this->run(["$bt/aapt2", 'link', '-o', "$work/base.apk", '-I', $androidJar, '--manifest', "$work/AndroidManifest.xml",
                '--min-sdk-version', '24', '--target-sdk-version', '34'], 'aapt2 link failed');
            $files = 'lib/arm64-v8a/libphpnapp.so';
            if (!$native) {
                $javaDir = "$work/java/" . str_replace('.', '/', $package);
                @mkdir($javaDir, 0777, true);
                file_put_contents("$javaDir/MainActivity.java", str_replace('{{PACKAGE}}', $package, file_get_contents("$tpl/MainActivity.java")));
                $this->run(['javac', '--release', '8', '-classpath', $androidJar, '-d', "$work/classes", "$javaDir/MainActivity.java"],
                    'javac failed');
                $classes = glob("$work/classes/" . str_replace('.', '/', $package) . '/*.class');
                $this->run(array_merge(["$bt/d8", '--min-api', '24', '--lib', $androidJar, '--output', $work], $classes), 'd8 failed');
                $this->run(['bash', '-c', 'cd ' . escapeshellarg($work) . ' && zip -q base.apk classes.dex'], 'zip failed');
            }
            $this->run(['bash', '-c', 'cd ' . escapeshellarg($work) . ' && zip -q -0 base.apk ' . $files], 'zip failed');
            $this->run(["$bt/zipalign", '-f', '-p', '4', "$work/base.apk", "$work/aligned.apk"], 'zipalign failed');
            $ks = $this->cacheDir() . '/debug.keystore';
            if (!is_file($ks)) {
                $this->run(['keytool', '-genkeypair', '-keystore', $ks, '-storepass', 'android', '-keypass', 'android', '-alias', 'phpn',
                    '-keyalg', 'RSA', '-keysize', '2048', '-validity', '10000', '-dname', 'CN=phpn debug'], 'keytool failed');
            }
            $this->run(["$bt/apksigner", 'sign', '--ks', $ks, '--ks-pass', 'pass:android', '--key-pass', 'pass:android',
                '--out', $output, "$work/aligned.apk"], 'apksigner failed');
        } finally {
            if (!getenv('PHPN_KEEP_C')) {
                exec('rm -rf ' . escapeshellarg($work));
            }
        }
    }

    private function run(array $cmd, string $errorMsg): void
    {
        $line = implode(' ', array_map('escapeshellarg', $cmd));
        if ($this->verbose) {
            fwrite(STDERR, "+ $line\n");
        }
        exec($line . ' 2>&1', $out, $code);
        if ($code !== 0) {
            throw new CompileError("$errorMsg:\n" . implode("\n", array_slice($out, 0, 40)));
        }
    }
}
