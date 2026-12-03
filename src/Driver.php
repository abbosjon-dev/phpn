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
        'http' => ['title' => 'HTTP server', 'detect' => '/Phpn\\\\Http\\b/', 'lib' => ['lib/Http.php'], 'requires' => ['net', 'url', 'kit']],
        'curl' => ['title' => 'curl (libcurl)', 'detect' => '/\\bcurl_\\w+\\s*\\(/', 'lib' => ['lib/curl.php'], 'c' => ['mod_curl.c'],
            'libs' => ['-lcurl'], 'native_only' => true],
        'pdo' => ['title' => 'PDO', 'detect' => '/\\bPDO(Statement|Exception)?\\b/', 'lib' => ['lib/pdo.php']],
        // PDO drayverlari: DSN prefiksi bo'yicha; PDO ishlatilib, drayver topilmasa — sqlite
        'pdo_sqlite' => ['title' => 'PDO SQLite', 'detect' => '/[\'"]sqlite:/', 'lib' => ['lib/pdo_sqlite.php'], 'c' => ['mod_sqlite.c'], 'libs' => ['-lsqlite3'],
            'requires' => ['pdo'], 'native_only' => true,
            // Android: NDK bilan yig'ilgan statik kutubxona (tools/build-sqlite-android.sh)
            'android' => ['dir' => 'sqlite', 'a' => 'libsqlite3.a', 'script' => 'tools/build-sqlite-android.sh <sqlite-amalgamation>']],
        'pdo_pgsql' => ['title' => 'PDO PostgreSQL', 'detect' => '/[\'"]pgsql:/', 'lib' => ['lib/pdo_pgsql.php'], 'c' => ['mod_pgsql.c'],
            'libs' => ['-lpq'], 'cflags' => ['-I/usr/include/postgresql'], 'requires' => ['pdo'], 'native_only' => true],
        'pdo_mysql' => ['title' => 'PDO MySQL', 'detect' => '/[\'"]mysql:/', 'lib' => ['lib/pdo_mysql.php'], 'c' => ['mod_mysql.c'],
            'libs' => ['-lmariadb'], 'cflags' => ['-I/usr/include/mariadb'], 'requires' => ['pdo'], 'native_only' => true],
        // .tpl/.phpn loyihalari: umumiy yordamchilar, deklarativ UI, server + ma'lumotlar bazasi
        'kit' => ['title' => 'phpn kit', 'detect' => '/\\b(filter|remove_where|group_by)\\s*\\(/', 'lib' => ['lib/kit.php']],
        'view' => ['title' => 'deklarativ UI (.tpl)', 'detect' => '/Phpn\\\\View\\b|\\bextends\\s+Store\\b/', 'lib' => ['lib/View.php', 'lib/kit_view.php'],
            'requires' => ['ui', 'kit', 'url', 'i18n']],
        'web' => ['title' => 'db() va server yordamchilari', 'detect' => '/Phpn\\\\Web\\b|\\b(db|abort)\\s*\\(/', 'lib' => ['lib/Web.php', 'lib/kit_web.php'],
            'requires' => ['http', 'kit', 'pdo', 'pdo_sqlite']],
        // https:// Android/Windows'da (va PHPN_TLS=mbedtls bilan native'da): tools/build-mbedtls.sh
        'tls' => ['title' => 'TLS (mbedTLS)', 'detect' => '/(?!)/', 'c' => ['mod_tls.c'], 'native_only' => true,
            'android' => ['dir' => 'mbedtls', 'a' => 'libmbedtls_all.a', 'script' => 'tools/build-mbedtls.sh <mbedtls-manba>']],
        'fetch' => ['title' => 'HTTP klient (http())', 'detect' => '/(?<![\\w$>:])(http|ws)\\s*\\(\\s*[\'"$]|Phpn\\\\Net\\b/', 'lib' => ['lib/Fetch.php', 'lib/Ws.php', 'lib/kit_fetch.php'],
            'requires' => ['net', 'url', 'kit']],
        'i18n' => ['title' => "ko'p tillilik (t(), lang/*.json)", 'detect' => '/(?<![\\w$>:\\\\])t\\(\\s*[\'"]|Phpn\\\\I18n\\b|__tpl_m_(t|date|number)\\s*\\(/',
            'lib' => ['lib/i18n.php']],
        'tpl' => ['title' => 'shablon modifikatorlari', 'detect' => '/\\b__tpl_(m_\\w+|e)\\s*\\(/', 'lib' => ['lib/tpl.php'], 'requires' => ['url']],
    ];

    /** UI backend: x11 (desktop, cairo), headless (dasturiy renderer + PNG), android (NativeActivity) */
    public ?string $uiBackend = null;

    public function uiBackendName(): string
    {
        return $this->uiBackend ?? match (true) {
            $this->target === 'android-arm64' => $this->shared ? 'android' : 'headless',
            $this->target === 'windows-x64' => 'win32',
            PHP_OS_FAMILY === 'Darwin' => 'cocoa',
            default => 'x11',
        };
    }

    /** @return array{0: string[], 1: string[]} [C fayllar, linker flaglari] */
    private function uiParts(): array
    {
        return match ($this->uiBackendName()) {
            'x11' => [['ui_x11.c', 'ui_image.c'], ['-lX11', '-lcairo']],
            'headless' => [['ui_soft.c', 'ui_image.c', 'ui_headless.c'], []],
            'android' => [['ui_soft.c', 'ui_image.c', 'ui_android.c'], ['-landroid']],
            'win32' => [['ui_soft.c', 'ui_image.c', 'ui_win32.c'], ['-lgdi32', '-luser32', '-mwindows', '-mconsole']],
            'cocoa' => [['ui_soft.c', 'ui_image.c', 'ui_cocoa.m'], ['-framework', 'Cocoa']],
            default => throw new CompileError("noma'lum UI backend: {$this->uiBackend} (x11, headless, android, win32, cocoa)"),
        };
    }

    private function moduleC(string $m): array
    {
        return $m === 'ui' ? $this->uiParts()[0] : (self::MODULES[$m]['c'] ?? []);
    }

    private function moduleLibs(string $m): array
    {
        if ($m === 'ui') {
            return $this->uiParts()[1];
        }
        if (($this->target !== 'native' || $m === 'tls') && ($dir = $this->androidModuleDir($m)) !== null) {
            return ["$dir/" . self::MODULES[$m]['android']['a']];
        }
        return self::MODULES[$m]['libs'] ?? [];
    }

    /** Cross-target (android-arm64, windows-x64) uchun oldindan yig'ilgan modul kutubxonasi papkasi (yo'q bo'lsa null) */
    private function androidModuleDir(string $m): ?string
    {
        $a = self::MODULES[$m]['android'] ?? null;
        if ($a === null) {
            return null;
        }
        $d = $this->cacheDir() . '/' . $this->target . '/' . $a['dir'];
        return is_file("$d/{$a['a']}") ? $d : null;
    }

    /** modul C fayliga xos qo'shimcha flaglar (masalan, -I/usr/include/postgresql) */
    private function srcCflags(string $src): array
    {
        foreach (self::MODULES as $name => $m) {
            if (in_array(basename($src), $m['c'] ?? [], true)) {
                if (($this->target !== 'native' || $name === 'tls') && ($dir = $this->androidModuleDir($name)) !== null) {
                    return ['-I', "$dir/include"];
                }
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
        if (!in_array($target, ['native', 'android-arm64', 'windows-x64'], true)) {
            throw new CompileError("unknown target: $target (native, android-arm64, windows-x64)");
        }
        $this->target = $target;
        if ($target === 'windows-x64') {
            $this->cc = getenv('MINGW_CC') ?: 'x86_64-w64-mingw32-gcc';
            if (trim((string)shell_exec('command -v ' . escapeshellarg($this->cc))) === '') {
                throw new CompileError("mingw-w64 topilmadi: {$this->cc} (apt install gcc-mingw-w64-x86-64)");
            }
        }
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
        $src = $this->sourceOf($file);
        $tokens = (new Lexer($src, $file))->tokenize();
        $parser = new Parser($tokens, $file);
        $stmts = $parser->parseProgram();
        if ($parser->strictTypes) {
            $this->strictFiles[realpath($file) ?: $file] = true;
        }
        return $stmts;
    }

    /** @var array<string, string> fayl -> PHP manbasi (.phpn/.tpl uchun — o'girilgan kod) */
    private array $sources = [];

    /** Fayl manbasi PHP ko'rinishida: .phpn (dialekt) va .tpl (shablon) avval PHP'ga o'giriladi */
    public function sourceOf(string $file): string
    {
        $real = realpath($file) ?: $file;
        if (isset($this->sources[$real])) {
            return $this->sources[$real];
        }
        $src = @file_get_contents($file);
        if ($src === false) {
            throw new CompileError("cannot read file: $file");
        }
        $ext = strtolower(pathinfo($file, PATHINFO_EXTENSION));
        if ($ext === 'phpn') {
            $src = self::autoUse(\Phpn\Dialect\PhpnSyntax::toPhp($src, $real));
        } elseif ($ext === 'tpl') {
            $src = \Phpn\Dialect\Tpl::compileFile($real, $this->projectRoot ?? dirname($real));
        }
        return $this->sources[$real] = $src;
    }

    /** .phpn: Request/Response/HttpError ishlatilsa va import qilinmagan bo'lsa — avtomatik `use` (birinchi qatorga) */
    private static function autoUse(string $php): string
    {
        $uses = '';
        foreach (['Request' => 'Http', 'Response' => 'Http', 'HttpError' => 'Http', 'FetchError' => 'Net'] as $c => $ns) {
            if (preg_match('/(?<![\\\\\w$>])' . $c . '\\b/', $php) && !preg_match('/\\buse\\s+[\\\\\w]*\\\\' . $c . '\\s*;/', $php)) {
                $uses .= "use Phpn\\$ns\\$c; ";
            }
        }
        if ($uses === '') {
            return $php;
        }
        if (preg_match('/^<\\?php\\s+((?:declare\\([^)]*\\);\\s*)?namespace\\s+[\\w\\\\]+\\s*;)/', $php, $m)) {
            return str_replace($m[1], $m[1] . ' ' . $uses, $php);
        }
        return preg_replace('/^<\\?php\\s?/', '<?php ' . $uses, $php, 1);
    }

    /** .tpl/.phpn loyihasining ildizi (kirish fayli papkasi) */
    public ?string $projectRoot = null;

    /** loyiha ildizi: main.tpl / server.tpl / phpn.json bor eng yaqin yuqori papka (bo'lmasa — fayl papkasi) */
    public static function projectRootFor(string $file): string
    {
        $start = dirname(realpath($file) ?: $file);
        for ($d = $start; $d !== dirname($d); $d = dirname($d)) {
            foreach (['main.tpl', 'server.tpl', 'phpn.json'] as $m) {
                if (is_file("$d/$m")) {
                    return $d;
                }
            }
        }
        return $start;
    }

    public function compileToC(string $file): string
    {
        if (in_array(strtolower(pathinfo($file, PATHINFO_EXTENSION)), ['tpl', 'phpn'], true)) {
            $this->projectRoot ??= self::projectRootFor($file);
        }
        $exp = new IncludeExpander(fn (string $f) => $this->parseFile($f));
        $ast = $exp->load($file);
        $prelude = $exp->load($this->root . '/src/prelude.php');
        $ast = $this->autoload($exp, $file, $ast, $prelude);
        // Modullar: manbada ishlatilgan bo'lsa, PHP kutubxonasi qo'shiladi va C qismi/kutubxonalari ulanadi
        $this->modules = [];
        $text = '';
        foreach ($exp->files as $f) {
            $text .= $this->sources[$f] ?? (string)@file_get_contents($f);
            $text .= "\n";
        }
        foreach (self::MODULES as $name => $m) {
            if ($name === 'fetch' && preg_match('/\\bfunction\\s+http\\s*\\(/i', $text) && !preg_match('/Phpn\\\\Net\\b/', $text)) {
                continue; // foydalanuvchining o'z http() funksiyasi bor
            }
            if ($name === 'i18n' && preg_match('/\\bfunction\\s+(t|locale)\\s*\\(/i', $text) && !preg_match('/Phpn\\\\I18n\\b/', $text)) {
                continue;
            }
            if (preg_match($m['detect'], $text)) {
                $this->enableModule($name);
            }
        }
        if (isset($this->modules['pdo']) && !isset($this->modules['pdo_pgsql']) && !isset($this->modules['pdo_mysql'])) {
            $this->enableModule('pdo_sqlite'); // DSN o'zgaruvchida bo'lsa ham eski xatti-harakat saqlanadi
        }
        $this->useUi = isset($this->modules['ui']);
        if (isset($this->modules['fetch'])) {
            // https:// — libcurl (faqat native), qolgan target'larda faqat http://
            // https:// transporti: native — libcurl; boshqa target'lar (yoki PHPN_TLS=mbedtls) — mbedTLS; bo'lmasa faqat http://
            $mbed = $this->target !== 'native' || getenv('PHPN_TLS') === 'mbedtls';
            $kind = $mbed ? ($this->androidModuleDir('tls') !== null ? 'tls' : 'sock') : 'curl';
            if ($kind !== 'sock') {
                $this->enableModule($kind === 'tls' ? 'tls' : 'curl');
            }
            $prelude = array_merge($prelude, $exp->load($this->root . '/lib/fetch_' . $kind . '.php'));
        }
        foreach (array_keys($this->modules) as $name) {
            $m = self::MODULES[$name];
            if (!empty($m['native_only']) && $this->target !== 'native' && $name !== 'tls' && $this->androidModuleDir($name) === null) {
                $hint = isset($m['android']) ? " — avval yig'ing: PHPN_TARGET={$this->target} {$m['android']['script']}" : '';
                throw new CompileError("'$name' moduli ({$m['title']}) hozircha {$this->target} uchun mavjud emas$hint");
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

    /** @return string haqiqiy chiqish fayli (windows-x64 uchun .exe qo'shiladi) */
    public function build(string $file, string $output): string
    {
        if ($this->target === 'windows-x64' && !$this->shared && !str_ends_with(strtolower($output), '.exe')) {
            $output .= '.exe';
        }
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
        return $output;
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
        } elseif ($this->target === 'windows-x64') {
            $pcre = $this->pcreDir();
            $f = array_merge($f, $pcre ? ['-I', "$pcre/include", '-DPCRE2_STATIC'] : ['-DPHPN_NO_PCRE']);
        } elseif (PHP_OS_FAMILY === 'Darwin') {
            $f = array_merge($f, $this->pkgConfig('--cflags'));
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
        if ($this->target === 'windows-x64') {
            $pcre = $this->pcreDir();
            $libs = $pcre ? ["$pcre/libpcre2-8.a"] : [];
            foreach (array_keys($this->modules) as $m) {
                $libs = array_merge($libs, $this->moduleLibs($m));
            }
            $sys = isset($this->modules['tls']) ? ['-lcrypt32', '-lbcrypt'] : [];
            return array_merge(['-static'], $libs, $sys, ['-lws2_32', '-lpthread', '-lm']);
        }
        $libs = array_merge(['-lm'], PHP_OS_FAMILY === 'Darwin' ? $this->pkgConfig('--libs') : ['-lpcre2-8']);
        foreach (array_keys($this->modules) as $m) {
            $libs = array_merge($libs, $this->moduleLibs($m));
        }
        return $libs;
    }

    /** macOS (Homebrew): PCRE2 yo'llari pkg-config orqali */
    private function pkgConfig(string $what): array
    {
        $out = trim((string)@shell_exec('pkg-config ' . $what . ' libpcre2-8 2>/dev/null'));
        if ($out !== '') {
            return preg_split('/\s+/', $out);
        }
        return $what === '--libs' ? ['-lpcre2-8'] : [];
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
            $obj = $dir . '/' . pathinfo($src, PATHINFO_FILENAME) . '.o';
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
    /**
     * Android ilovasi: .apk (o'rnatishga tayyor) yoki .aab (Google Play uchun App Bundle).
     * $opt: package, icon (PNG), versionCode, versionName, permissions (string[]),
     *       keystore, alias (release imzo; parollar PHPN_KS_PASS / PHPN_KEY_PASS muhit o'zgaruvchilarida)
     */
    public function buildApk(string $file, string $output, string $appName, array $opt = []): void
    {
        $package = $opt['package'] ?? 'uz.phpn.app';
        if (!preg_match('/^[a-zA-Z][\w]*(\.[a-zA-Z][\w]*)+$/', $package)) {
            throw new CompileError("noto'g'ri paket nomi: $package (masalan, uz.mening.ilovam)");
        }
        $aab = str_ends_with(strtolower($output), '.aab');
        $this->setTarget('android-arm64');
        $this->shared = true;
        $sdk = $this->sdk();
        $bt = glob("$sdk/build-tools/*");
        rsort($bt);
        $bt = $bt[0] ?? throw new CompileError("Android SDK build-tools topilmadi ($sdk)");
        $plat = glob("$sdk/platforms/android-*/android.jar");
        rsort($plat);
        $androidJar = $plat[0] ?? throw new CompileError("Android SDK platformasi topilmadi ($sdk)");
        $icon = $opt['icon'] ?? $this->root . '/runtime/android/icon.png';
        if (!is_file($icon) || @getimagesize($icon)[2] !== IMAGETYPE_PNG) {
            throw new CompileError("ikonka PNG fayl bo'lishi kerak: $icon");
        }

        $work = $this->cacheDir() . '/apk-' . md5($file . microtime());
        @mkdir("$work/lib/arm64-v8a", 0777, true);
        @mkdir("$work/classes", 0777, true);
        @mkdir("$work/java", 0777, true);
        @mkdir("$work/res/mipmap-xxxhdpi", 0777, true);
        @mkdir("$work/flat", 0777, true);
        try {
            $this->build($file, "$work/lib/arm64-v8a/libphpnapp.so");

            $tpl = $this->root . '/runtime/android';
            // UI ilovasi: Java kodsiz NativeActivity (ui_android.c); aks holda konsol uchun Java Activity + JNI
            $native = isset($this->modules['ui']) && $this->uiBackendName() === 'android';
            // ruxsatlar: tarmoq modullari ishlatilsa INTERNET avtomatik qo'shiladi
            $perms = $opt['permissions'] ?? [];
            if (array_intersect(array_keys($this->modules), ['net', 'http', 'curl', 'pdo_pgsql', 'pdo_mysql'])) {
                array_push($perms, 'INTERNET', 'ACCESS_NETWORK_STATE');
            }
            $permXml = '';
            foreach (array_unique($perms) as $perm) {
                $perm = str_contains($perm, '.') ? $perm : "android.permission.$perm";
                $permXml .= '    <uses-permission android:name="' . htmlspecialchars($perm, ENT_QUOTES) . "\" />\n";
            }
            $manifest = str_replace(['{{PACKAGE}}', '{{LABEL}}', '{{VCODE}}', '{{VNAME}}', "{{PERMS}}\n"],
                [$package, htmlspecialchars($appName, ENT_QUOTES), (string)(int)($opt['versionCode'] ?? 1),
                    htmlspecialchars((string)($opt['versionName'] ?? '1.0'), ENT_QUOTES), $permXml],
                file_get_contents($native ? "$tpl/AndroidManifest-native.xml" : "$tpl/AndroidManifest.xml"));
            file_put_contents("$work/AndroidManifest.xml", $manifest);
            copy($icon, "$work/res/mipmap-xxxhdpi/ic_launcher.png");
            $this->run(["$bt/aapt2", 'compile', '-o', "$work/flat", "$work/res/mipmap-xxxhdpi/ic_launcher.png"], 'aapt2 compile failed');
            $this->run(array_merge(["$bt/aapt2", 'link', '-o', "$work/base.apk", '-I', $androidJar, '--manifest', "$work/AndroidManifest.xml",
                '--min-sdk-version', '24', '--target-sdk-version', '34'], $aab ? ['--proto-format'] : [], glob("$work/flat/*.flat")),
                'aapt2 link failed');
            if (!$native) {
                $javaDir = "$work/java/" . str_replace('.', '/', $package);
                @mkdir($javaDir, 0777, true);
                file_put_contents("$javaDir/MainActivity.java", str_replace('{{PACKAGE}}', $package, file_get_contents("$tpl/MainActivity.java")));
                $this->run(['javac', '--release', '8', '-classpath', $androidJar, '-d', "$work/classes", "$javaDir/MainActivity.java"],
                    'javac failed');
                $classes = glob("$work/classes/" . str_replace('.', '/', $package) . '/*.class');
                $this->run(array_merge(["$bt/d8", '--min-api', '24', '--lib', $androidJar, '--output', $work], $classes), 'd8 failed');
            }
            [$ks, $alias, $ksPass, $keyPass] = $this->signingKey($opt);
            if ($aab) {
                // App Bundle moduli: manifest/, dex/, lib/, res/, resources.pb
                $mod = "$work/module";
                @mkdir("$mod/manifest", 0777, true);
                $this->run(['unzip', '-q', '-o', "$work/base.apk", '-d', $mod], 'unzip failed');
                rename("$mod/AndroidManifest.xml", "$mod/manifest/AndroidManifest.xml");
                if (!$native) {
                    @mkdir("$mod/dex");
                    rename("$work/classes.dex", "$mod/dex/classes.dex");
                }
                @mkdir("$mod/lib/arm64-v8a", 0777, true);
                copy("$work/lib/arm64-v8a/libphpnapp.so", "$mod/lib/arm64-v8a/libphpnapp.so");
                $this->run(['bash', '-c', 'cd ' . escapeshellarg($mod) . ' && zip -q -r ../base.zip .'], 'zip failed');
                @unlink($output);
                $this->run(['java', '-jar', $this->bundletool(), 'build-bundle', '--modules=' . "$work/base.zip", '--output=' . $output],
                    'bundletool build-bundle failed');
                $this->run(['jarsigner', '-keystore', $ks, '-storepass:env', 'PHPN_KS_PASS', '-keypass:env', 'PHPN_KEY_PASS',
                    '-sigalg', 'SHA256withRSA', '-digestalg', 'SHA-256', $output, $alias], 'jarsigner failed', $ksPass, $keyPass);
                return;
            }
            if (!$native) {
                $this->run(['bash', '-c', 'cd ' . escapeshellarg($work) . ' && zip -q base.apk classes.dex'], 'zip failed');
            }
            $this->run(['bash', '-c', 'cd ' . escapeshellarg($work) . ' && zip -q -0 base.apk lib/arm64-v8a/libphpnapp.so'], 'zip failed');
            $this->run(["$bt/zipalign", '-f', '-p', '4', "$work/base.apk", "$work/aligned.apk"], 'zipalign failed');
            $this->run(["$bt/apksigner", 'sign', '--ks', $ks, '--ks-key-alias', $alias, '--ks-pass', 'env:PHPN_KS_PASS',
                '--key-pass', 'env:PHPN_KEY_PASS', '--out', $output, "$work/aligned.apk"], 'apksigner failed', $ksPass, $keyPass);
        } finally {
            if (!getenv('PHPN_KEEP_C')) {
                exec('rm -rf ' . escapeshellarg($work));
            }
        }
    }

    /** @return array{0: string, 1: string, 2: string, 3: string} keystore, alias, keystore paroli, kalit paroli */
    private function signingKey(array $opt): array
    {
        if (isset($opt['keystore'])) {
            if (!is_file($opt['keystore'])) {
                throw new CompileError("keystore topilmadi: {$opt['keystore']}");
            }
            $pass = getenv('PHPN_KS_PASS');
            if ($pass === false || $pass === '') {
                throw new CompileError('release imzo uchun PHPN_KS_PASS (va kerak bo\'lsa PHPN_KEY_PASS) muhit o\'zgaruvchisini o\'rnating');
            }
            return [$opt['keystore'], $opt['alias'] ?? 'release', $pass, getenv('PHPN_KEY_PASS') ?: $pass];
        }
        $ks = $this->cacheDir() . '/debug.keystore';
        if (!is_file($ks)) {
            $this->run(['keytool', '-genkeypair', '-keystore', $ks, '-storepass', 'android', '-keypass', 'android', '-alias', 'phpn',
                '-keyalg', 'RSA', '-keysize', '2048', '-validity', '10000', '-dname', 'CN=phpn debug'], 'keytool failed');
        }
        return [$ks, 'phpn', 'android', 'android'];
    }

    private function bundletool(): string
    {
        foreach ([getenv('PHPN_BUNDLETOOL') ?: '', $this->cacheDir() . '/bundletool.jar', $this->sdk() . '/bundletool.jar'] as $j) {
            if ($j !== '' && is_file($j)) {
                return $j;
            }
        }
        throw new CompileError("bundletool topilmadi. Yuklab oling: https://github.com/google/bundletool/releases va\n"
            . '  ' . $this->cacheDir() . '/bundletool.jar ga qo\'ying (yoki PHPN_BUNDLETOOL=... o\'rnating)');
    }

    /** $ksPass/$keyPass — imzo parollari buyruq qatorida ko'rinmasligi uchun muhit orqali uzatiladi */
    private function run(array $cmd, string $errorMsg, ?string $ksPass = null, ?string $keyPass = null): void
    {
        $line = implode(' ', array_map('escapeshellarg', $cmd));
        if ($this->verbose) {
            fwrite(STDERR, "+ $line\n");
        }
        if ($ksPass !== null) {
            $line = 'PHPN_KS_PASS=' . escapeshellarg($ksPass) . ' PHPN_KEY_PASS=' . escapeshellarg($keyPass ?? $ksPass) . ' ' . $line;
        }
        exec($line . ' 2>&1', $out, $code);
        if ($code !== 0) {
            throw new CompileError("$errorMsg:\n" . implode("\n", array_slice($out, 0, 40)));
        }
    }
}
