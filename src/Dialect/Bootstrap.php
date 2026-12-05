<?php

declare(strict_types=1);

namespace Phpn\Dialect;

use Phpn\CompileError;

/**
 * Project mode: the entry file (main.php / server.php) is plain PHP; the remaining wiring is generated at compile time.
 *
 *   project/
 *     phpn.json        name, autoload {"psr-4": {"App\\": "app/"}}
 *     main.php         app:    $app = new Phpn\App(...); $app->route('/', 'pages/Home'); $app->run();
 *     server.php       server: $s = new Phpn\Server(...); $s->get('/api/x', [XController::class, 'x']); $s->run();
 *     app/             classes (Models, Stores, Controllers ...) — PSR-4
 *     views/           templates: pages/, components/ (UI), web/ (HTML)
 *     lang/            translations (en.json, uz.json ...)
 *     assets/          images (embedded in an app)
 *
 * The bootstrap runs before the entry file:
 *  - app:    views/ (except web/) are included, the page registry (View::$pages) is filled
 *  - server: views/web is included, the HTML template registry (Site::$views) and controller handlers (Site::$handlers)
 *  - both:   lang/*.json translations
 *  - app:    assets/ images (View\Assets)
 */
final class Bootstrap
{
    /** entry file kind: app | server | null (plain program) */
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

    /** text of the entry file and the project .php files it requires (routes/ too) */
    private static function entryText(string $entry, array &$seen = []): string
    {
        $real = realpath($entry) ?: $entry;
        if (isset($seen[$real]) || !is_file($real)) {
            return '';
        }
        $seen[$real] = true;
        $src = (string)file_get_contents($real);
        $text = $src . "\n";
        if (preg_match_all('/\b(?:require|include)(?:_once)?\s*\(?\s*(__DIR__\s*\.\s*)?[\'"]([^\'"]+\.php)[\'"]/', $src, $m, PREG_SET_ORDER)) {
            foreach ($m as [, $dir, $f]) {
                $p = $f[0] === '/' && $dir === '' ? $f : dirname($real) . '/' . ltrim($f, '/');
                $text .= self::entryText($p, $seen);
            }
        }
        return $text;
    }

    /** bootstrap PHP code (null — not needed) */
    public static function generate(string $entry, string $base): ?string
    {
        $kind = self::kind($entry);
        $views = "$base/views";
        $proj = new Project(is_dir($views) ? $views : $base, $base);
        $code = "<?php\n// phpn bootstrap ($kind) — auto-generated\n";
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
                    continue; // component with object props — cannot be a route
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
            // a plain program in a project (e.g. a test file): migrations and translations
            $more = self::migrations($base) . self::factories($base) . self::langs($base) . self::jobs($proj, $entry);
            return $more === '' ? null : $code . $more;
        }
        // queued jobs: server side only (an app does not run workers; job classes may use server-only modules)
        return $code . self::migrations($base) . self::factories($base) . self::langs($base)
            . ($kind === 'app' ? self::assets($base) : self::jobs($proj, $entry));
    }

    /** assets/ images are embedded in an app, so {image src="assets/photo.jpg"} works on every platform (web, Android, iOS) */
    public static function assets(string $base): string
    {
        $code = '';
        foreach (glob("$base/assets/*") ?: [] as $f) {
            if (!is_file($f) || !preg_match('/\.(png|jpe?g|gif|bmp)$/i', $f)) {
                continue;
            }
            if (filesize($f) > 8 << 20) {
                throw new CompileError('assets: image is larger than 8 MB — ' . $f);
            }
            $code .= '\\Phpn\\View\\Assets::$files[' . var_export('assets/' . basename($f), true) . '] = base64_decode('
                . var_export(base64_encode((string)file_get_contents($f)), true) . ");\n";
        }
        return $code;
    }

    /**
     * database/migrations/*.php — each file holds one class extending Phpn\Migration;
     * registered by file name (= run order), Phpn\Migrator runs the pending ones when the database is opened.
     */
    public static function migrations(string $base): string
    {
        $files = glob("$base/database/migrations/*.php") ?: [];
        sort($files);
        $code = '';
        foreach ($files as $f) {
            $src = (string)file_get_contents($f);
            if (!preg_match('/\bclass\s+(\w+)\s+extends\s+[\w\\\\]*Migration\b/', $src, $m)) {
                throw new CompileError('migration file must declare a class extending Phpn\Migration', $f);
            }
            $ns = preg_match('/^\s*namespace\s+([\w\\\\]+)\s*;/m', $src, $n) ? '\\' . $n[1] : '';
            $code .= 'require_once ' . var_export($f, true) . ";\n";
            $code .= '\\Phpn\\Migrator::$migrations[' . var_export(basename($f, '.php'), true) . "] = fn (): \\Phpn\\Migration => new $ns\\{$m[1]}();\n";
        }
        return $code;
    }

    /**
     * database/factories/*.php (classes extending Phpn\Factory) and database/seeders/*.php (Phpn\Seeder):
     * included and registered by class name, so Post::factory() and phpn db:seed find them without a runtime autoloader
     */
    public static function factories(string $base): string
    {
        $code = '';
        foreach (['factories' => 'Factory', 'seeders' => 'Seeder'] as $dir => $kind) {
            $files = array_merge(glob("$base/database/$dir/*.php") ?: [], glob("$base/database/$dir/*/*.php") ?: []);
            sort($files);
            foreach ($files as $f) {
                $src = (string)file_get_contents($f);
                $ns = preg_match('/^\s*namespace\s+([\w\\\\]+)\s*;/m', $src, $n) ? $n[1] . '\\' : '';
                $code .= 'require_once ' . var_export($f, true) . ";\n";
                preg_match_all('/^\s*(abstract\s+|final\s+)?class\s+(\w+)\s+extends\s+[\w\\\\]*' . $kind . '\b/m', $src, $m, PREG_SET_ORDER);
                foreach ($m as [, $mod, $cls]) {
                    if (trim($mod) === 'abstract') {
                        continue;
                    }
                    $code .= "\\Phpn\\$kind::\$$dir" . '[' . var_export($ns . $cls, true) . "] = fn (): \\Phpn\\$kind => new \\$ns$cls();\n";
                }
            }
        }
        return $code;
    }

    /**
     * queued jobs: every class under app/ (or in the entry file and the files it requires) extending Phpn\Job is
     * registered in Queue::$jobs with a factory (stored args -> new X(...), by constructor parameter name) and a
     * serializer (X -> [param => $job->param]: constructor-promoted public properties). A worker can then rebuild a job
     * from its class name without a runtime autoloader or reflection.
     */
    public static function jobs(Project $proj, string $entry): string
    {
        $files = [];
        self::entryText($entry, $files);
        $sources = [];
        foreach (array_keys($files) as $f) {
            $src = (string)file_get_contents($f);
            if (!isset($proj->imports[$f])) {
                $proj->indexPhp($src, $f);
            }
        }
        $code = '';
        foreach ($proj->classFiles as $cls => $f) {
            if (strcasecmp($cls, 'Phpn\\Job') === 0 || !$proj->isA($cls, 'Phpn\\Job')) {
                continue;
            }
            $sources[$f] ??= (string)file_get_contents($f);
            $short = substr($cls, (int)strrpos('\\' . $cls, '\\'));
            if (preg_match('/\babstract\s+class\s+' . preg_quote($short, '/') . '\b/', $sources[$f])) {
                continue;
            }
            $params = [];
            for ($c = $cls, $i = 0; $c !== '' && $i < 16; $c = $proj->parents[$c] ?? '', $i++) {
                if (isset($proj->methods[$c]['__construct'])) {
                    $params = $proj->methods[$c]['__construct']['params'];
                    break;
                }
            }
            $make = [];
            $args = [];
            foreach ($params as $p) {
                $n = $p['name'];
                $v = str_starts_with($p['type'], '?') ? "\$__a['$n']" : self::cast($p['type'], "\$__a['$n']");
                $def = $p['def'] ?? (str_starts_with($p['type'], '?') ? 'null' : null);
                $make[] = "$n: " . ($def !== null ? "(array_key_exists('$n', \$__a) ? $v : $def)" : $v);
                $args[] = var_export($n, true) . " => \$__j->$n";
            }
            $code .= '\\Phpn\\Queue::$jobs[' . var_export($cls, true) . '] = [fn (array $__a): \\Phpn\\Job => new \\' . $cls . '(' . implode(', ', $make)
                . "), fn (\\$cls \$__j): array => [" . implode(', ', $args) . "]];\n";
        }
        return $code;
    }

    /** page factory: route parameters -> props (by type) */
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
     * [XController::class, 'method'] -> Site::$handlers['App\...\XController::method'] = fn (Request $r) => ...
     * Parameters by name: Request -> the request, a path parameter ({id}) or a query/JSON field, array -> the whole body.
     * By type: a Phpn\FormRequest subclass -> built and validated (403 / 422) before the call;
     * a Phpn\Model subclass -> route model binding: {task} (or {id}) -> Task::findOrFail() (404; ?Task -> null).
     * Middleware: if X::class has a static handle() method — Site::$middleware.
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
                    ?? throw new CompileError("handler not found: $full::$method (does app/ contain this class with a public method?)", $f);
                $call = ($info['static'] ? "\\$full::$method" : "(new \\$full())->$method") . '('
                    . self::inject($info['params'], $proj, $proj->imports[$proj->classFiles[$full] ?? ''] ?? []) . ')';
                $code .= '\\Phpn\\Web\\Site::$handlers[' . var_export("$full::$method", true) . "] = fn (\\Phpn\\Http\\Request \$r): mixed => $call;\n";
            }
            // middleware: X::class, classes with a static handle(Request $r, callable $next) method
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

    private static function inject(array $params, Project $proj, array $imports): string
    {
        $args = [];
        foreach ($params as $p) {
            $t = ltrim($p['type'], '?\\');
            $name = $p['name'];
            if (in_array($t, ['Request', 'Phpn\\Http\\Request'], true)) {
                $args[] = '$r';
                continue;
            }
            if (!in_array(strtolower($t), ['', 'int', 'float', 'string', 'bool', 'array', 'mixed'], true)) {
                $cls = $proj->fqcn($t, $imports);
                if ($proj->isA($cls, 'Phpn\\FormRequest')) {
                    $args[] = "(new \\$cls())->resolve(\$r)";
                    continue;
                }
                if ($proj->isA($cls, 'Phpn\\Model')) {
                    $key = "(\$r->params['$name'] ?? \$r->params['id'] ?? '')";
                    $args[] = str_starts_with($p['type'], '?') ? "\\$cls::find($key)" : "\\$cls::findOrFail($key)";
                    continue;
                }
            }
            $def = $p['def'] ?? 'null';
            $fromBody = $t === 'array' ? '$r->all()' : "\$r->input('$name', $def)";
            $args[] = self::cast($t, "(\$r->params['$name'] ?? $fromBody)");
        }
        return implode(', ', $args);
    }

    /** lang/<lang>.json translations are embedded in the program (nested keys joined with dots: menu.home) */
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
                throw new CompileError("lang: invalid JSON — $f: " . json_last_error_msg());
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
        $fb = isset($all['en']) ? 'en' : (isset($all['uz']) ? 'uz' : (string)array_key_first($all));
        return '\\Phpn\\I18n::load(' . var_export($all, true) . ', ' . var_export($fb, true) . ");\n";
    }
}
