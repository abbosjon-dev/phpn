<?php

declare(strict_types=1);

namespace Phpn\Dialect;

use Phpn\CompileError;

/**
 * Loyiha rejimi: kirish fayli (main.php / server.php) oddiy PHP, qolgan bog'lanishlar kompilyatsiya vaqtida yaratiladi.
 *
 *   loyiha/
 *     phpn.json        nomi, autoload {"psr-4": {"App\\": "app/"}}
 *     main.php         ilova:  $app = new Phpn\App(...); $app->route('/', 'pages/Bosh'); $app->run();
 *     server.php       server: $s = new Phpn\Server(...); $s->get('/api/x', [XController::class, 'x']); $s->run();
 *     app/             klasslar (Models, Stores, Controllers ...) — PSR-4
 *     views/           shablonlar: pages/, components/ (UI), web/ (HTML)
 *     lang/            tarjimalar (uz.json, en.json ...)
 *
 * Bootstrap kirish faylidan oldin bajariladi:
 *  - ilova:  views/ (web/ dan tashqari) ulanadi, sahifalar reyestri (View::$pages) to'ldiriladi
 *  - server: views/web ulanadi, HTML shablonlar reyestri (Site::$views) va kontroller handler'lari (Site::$handlers)
 *  - ikkalasida: lang/*.json tarjimalari
 */
final class Bootstrap
{
    /** kirish fayli turi: app | server | null (oddiy dastur) */
    public static function kind(string $entry): ?string
    {
        $text = self::entryText($entry);
        if (preg_match('/\bnew\s+\\\\?(?:Phpn\\\\)?App\s*\(/', $text) && preg_match('/Phpn\\\\App\b/', $text)) {
            return 'app';
        }
        if (preg_match('/\bnew\s+\\\\?(?:Phpn\\\\)?Server\s*\(/', $text) && preg_match('/Phpn\\\\Server\b/', $text)) {
            return 'server';
        }
        return null;
    }

    /** kirish fayli va u require qilgan loyiha .php fayllari matni (routes/ ham) */
    private static function entryText(string $entry, array &$seen = []): string
    {
        $real = realpath($entry) ?: $entry;
        if (isset($seen[$real]) || !is_file($real)) {
            return '';
        }
        $seen[$real] = true;
        $src = (string)file_get_contents($real);
        $text = $src . "\n";
        if (preg_match_all('/\b(?:require|include)(?:_once)?\s*\(?\s*(?:__DIR__\s*\.\s*)?[\'"]([^\'"]+\.php)[\'"]/', $src, $m)) {
            foreach ($m[1] as $f) {
                $p = $f[0] === '/' ? $f : dirname($real) . '/' . ltrim($f, '/');
                $text .= self::entryText($p, $seen);
            }
        }
        return $text;
    }

    /** bootstrap PHP kodi (null — kerak emas) */
    public static function generate(string $entry, string $base): ?string
    {
        $kind = self::kind($entry);
        $views = "$base/views";
        $proj = new Project(is_dir($views) ? $views : $base, $base);
        $code = "<?php\n// phpn bootstrap ($kind) — avtomatik yaratilgan\n";
        if ($kind === 'app') {
            foreach ($proj->tpl as $key => $info) {
                if (!str_starts_with($key, 'web/')) {
                    $code .= 'require_once ' . var_export($info['path'], true) . ";\n";
                }
            }
            $short = [];
            foreach ($proj->tpl as $key => $info) {
                $short[basename($key)][] = $key;
            }
            foreach ($proj->tpl as $key => $info) {
                if (str_starts_with($key, 'web/')) {
                    continue;
                }
                $factory = self::pageFactory($info);
                if ($factory === null) {
                    continue; // obyekt props'li komponent — marshrut bo'la olmaydi
                }
                $code .= '\\Phpn\\View\\View::$pages[' . var_export($key, true) . "] = $factory;\n";
                if (count($short[basename($key)]) === 1 && basename($key) !== $key) {
                    $code .= '\\Phpn\\View\\View::$pages[' . var_export(basename($key), true) . '] = \\Phpn\\View\\View::$pages[' . var_export($key, true) . "];\n";
                }
            }
        } elseif ($kind === 'server') {
            foreach ($proj->tpl as $key => $info) {
                if (str_starts_with($key, 'web/')) {
                    $code .= 'require_once ' . var_export($info['path'], true) . ";\n";
                    $code .= '\\Phpn\\Web\\Site::$views[' . var_export($key, true) . "] = fn (array \$__v): string => (new \\{$info['class']}())->render(\$__v);\n";
                }
            }
            $code .= self::handlers($proj, $entry);
        } else {
            return null;
        }
        return $code . self::langs($base);
    }

    /** sahifa fabrikasi: marshrut parametrlari props'larga (turi bo'yicha) */
    private static function pageFactory(array $info): ?string
    {
        $args = [];
        foreach ($info['props'] as $p) {
            $type = ltrim($p['type'], '?');
            if (!in_array($type, ['', 'int', 'float', 'string', 'bool', 'mixed'], true) && $p['def'] === null) {
                return null;
            }
            $v = self::cast($type, "\$__p['{$p['name']}']");
            $args[] = $p['name'] . ': ' . ($p['def'] !== null || str_starts_with($p['type'], '?')
                ? "(isset(\$__p['{$p['name']}']) ? $v : " . ($p['def'] ?? 'null') . ')'
                : $v);
        }
        return "fn (array \$__p, string \$__k): \\Phpn\\Ui\\Widget => \\{$info['class']}::__c(\$__k, []" . ($args ? ', ' . implode(', ', $args) : '') . ')';
    }

    public static function cast(string $type, string $e): string
    {
        return match (ltrim($type, '?')) {
            'int' => "(int)$e",
            'float' => "(float)$e",
            'bool' => "(bool)$e",
            'string' => "(string)$e",
            default => $e,
        };
    }

    /**
     * [XController::class, 'metod'] -> Site::$handlers['App\...\XController::metod'] = fn (Request $r) => ...
     * Parametrlar nomi bo'yicha: Request -> so'rov, yo'l parametri ({id}) yoki query/JSON maydoni, array -> butun tana.
     * Middleware: X::class ning statik handle() metodi bo'lsa — Site::$middleware.
     */
    private static function handlers(Project $proj, string $entry): string
    {
        $code = '';
        $seen = [];
        $files = [];
        self::entryText($entry, $files);
        foreach (array_keys($files) as $f) {
            $src = (string)file_get_contents($f);
            $proj->indexPhp($src, $f);
            $imports = $proj->imports[$f] ?? [];
            preg_match_all('/\[\s*\\\\?([\w\\\\]+)::class\s*,\s*[\'"](\w+)[\'"]\s*\]/', $src, $m, PREG_SET_ORDER);
            foreach ($m as [, $cls, $method]) {
                $full = $proj->fqcn($cls, $imports);
                if (isset($seen["$full::$method"])) {
                    continue;
                }
                $seen["$full::$method"] = true;
                $info = $proj->methods[$full][$method]
                    ?? throw new CompileError("handler topilmadi: $full::$method (app/ ichida shu klass va public metod bormi?)", $f);
                $call = ($info['static'] ? "\\$full::$method" : "(new \\$full())->$method") . '(' . self::inject($info['params']) . ')';
                $code .= '\\Phpn\\Web\\Site::$handlers[' . var_export("$full::$method", true) . "] = fn (\\Phpn\\Http\\Request \$r): mixed => $call;\n";
            }
            // oraliq qatlamlar: X::class, statik handle(Request $r, callable $next) metodi bor klasslar
            preg_match_all('/\\\\?([\\w\\\\]+)::class/', $src, $cm);
            foreach ($cm[1] as $cls) {
                $full = $proj->fqcn($cls, $imports);
                if (isset($seen[$full]) || !($proj->methods[$full]['handle']['static'] ?? false)) {
                    continue;
                }
                $seen[$full] = true;
                $code .= '\\Phpn\\Web\\Site::$middleware[' . var_export($full, true) . "] = fn (\\Phpn\\Http\\Request \$r, callable \$n): mixed => \\$full::handle(\$r, \$n);\n";
            }
        }
        return $code;
    }

    private static function inject(array $params): string
    {
        $args = [];
        foreach ($params as $p) {
            $t = ltrim($p['type'], '?\\');
            $name = $p['name'];
            if (in_array($t, ['Request', 'Phpn\\Http\\Request'], true)) {
                $args[] = '$r';
                continue;
            }
            $def = $p['def'] ?? 'null';
            $fromBody = $t === 'array' ? '$r->all()' : "\$r->input('$name', $def)";
            $args[] = self::cast($t, "(\$r->params['$name'] ?? $fromBody)");
        }
        return implode(', ', $args);
    }

    /** lang/<til>.json tarjimalari dasturga joylanadi (ichma-ich kalitlar nuqta bilan: menu.bosh) */
    public static function langs(string $base): string
    {
        $files = glob($base . '/lang/*.json') ?: [];
        if (!$files) {
            return '';
        }
        $all = [];
        foreach ($files as $f) {
            $j = json_decode((string)file_get_contents($f), true);
            if (!is_array($j)) {
                throw new CompileError("lang: JSON xato — $f: " . json_last_error_msg());
            }
            $flat = [];
            $walk = function (array $a, string $pre) use (&$walk, &$flat) {
                foreach ($a as $k => $v) {
                    is_array($v) ? $walk($v, "$pre$k.") : $flat["$pre$k"] = (string)$v;
                }
            };
            $walk($j, '');
            $all[basename($f, '.json')] = $flat;
        }
        $fb = isset($all['uz']) ? 'uz' : (string)array_key_first($all);
        return '\\Phpn\\I18n::load(' . var_export($all, true) . ', ' . var_export($fb, true) . ");\n";
    }
}
