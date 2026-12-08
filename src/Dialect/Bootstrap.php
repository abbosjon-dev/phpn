<?php

declare(strict_types=1);

namespace Phpn\Dialect;

use Phpn\CompileError;

/**
 * Project mode: the entry file (main.php / server.php) is PHP; the remaining wiring is generated at compile time.
 *
 *   project/
 *     phpn.json        name, autoload {"psr-4": {"App\\": "app/"}}
 *     main.php         app:    $app = new Phpn\App(...); $app->route('/', 'pages/Home'); $app->run();
 *     server.php       server: $s = new Phpn\Server(...); $s->middleware(...); $s->run();
 *     routes/          web.php, api.php: Route::get('/x', [XController::class, 'x'])->name('x'); channels.php
 *     config/          *.php files returning arrays: config('app.name'); .env is read at startup (env())
 *     app/             classes (Models, Stores, Controllers, Http/Middleware ...) — PSR-4
 *     views/           templates: pages/, components/ (UI), web/ (HTML)
 *     lang/            translations (en.json, uz.json ...)
 *     assets/          images (embedded in an app)
 *
 * The bootstrap runs before the entry file:
 *  - all:    .env loading (Phpn\Env) and config/*.php registration (Phpn\Config), when the project has them
 *  - app:    styles.php / styles/*.php (Phpn\View\Style), views/ (except web/) are included, the page registry
 *            (View::$pages) is filled
 *  - server: views/web is included, the HTML template registry (Site::$views), controller handlers (Site::$handlers),
 *            middleware classes (Site::$middleware), then routes/web.php and routes/api.php (Phpn\Route), and
 *            routes/channels.php (Phpn\Broadcast::channel(): broadcasting authorization)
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
        $code = "<?php\n// phpn bootstrap ($kind) — auto-generated\n" . self::config($base);
        if ($kind === 'app') {
            // styles.php, styles/*.php: checked and compiled now, loaded before main.php runs (custom theme colors)
            $code .= Styles::bootstrap($base);
            $code .= self::mapConfig($base);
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
            $routes = self::routeFiles($base, $entry);
            $code .= self::handlers($proj, $entry, array_values($routes));
            foreach ($routes as $file => $path) {
                // routes/api.php: the /api prefix and the 'api' middleware group; routes/web.php: the 'web' group
                $code .= '\\Phpn\\Route::open(' . var_export($file === 'api' ? '/api' : '', true) . ', [' . var_export($file, true) . "], '');\n"
                    . 'require_once ' . var_export($path, true) . ";\n\\Phpn\\Route::close();\n";
            }
            // routes/channels.php: Broadcast::channel() authorizations; turns on the broadcasting routes and endpoint
            $channels = realpath("$base/routes/channels.php");
            $seen = [];
            self::entryText($entry, $seen);
            if ($channels !== false && !isset($seen[$channels])) {
                $code .= "\\Phpn\\Broadcast::enable();\nrequire_once " . var_export($channels, true) . ";\n";
            }
        } else {
            // a plain program in a project (e.g. a test file): migrations and translations
            $more = self::migrations($base) . self::factories($base) . self::langs($base) . self::jobs($proj, $entry);
            $cfg = self::config($base);
            return $more === '' && $cfg === '' ? null : $code . $more;
        }
        // queued jobs: server side only (an app does not run workers; job classes may use server-only modules)
        return $code . self::migrations($base) . self::factories($base) . self::langs($base)
            . ($kind === 'app' ? self::assets($base) : self::jobs($proj, $entry));
    }

    /**
     * phpn.json "map": {"tiles": "https://tiles.example.com/{z}/{x}/{y}.png", "attribution": "© Example",
     * "user_agent": "MyApp/1.0 (+https://example.com)", "cache": "dir" | false} — the {map} widget's tile server,
     * the attribution it draws over the tiles, the User-Agent of its requests and its disk cache (lib/View.php Map)
     */
    public static function mapConfig(string $base): string
    {
        $json = is_file("$base/phpn.json") ? json_decode((string)file_get_contents("$base/phpn.json"), true) : null;
        $map = is_array($json) ? ($json['map'] ?? null) : null;
        if ($map === null) {
            return '';
        }
        if (!is_array($map)) {
            throw new CompileError("phpn.json: \"map\" must be an object: {\"tiles\": \"https://…/{z}/{x}/{y}.png\", \"attribution\": \"…\"}");
        }
        $cfg = [];
        foreach (['tiles', 'attribution', 'user_agent'] as $k) {
            if (isset($map[$k])) {
                if (!is_string($map[$k])) {
                    throw new CompileError("phpn.json: \"map\": \"$k\" must be a string");
                }
                $cfg[$k] = $map[$k];
            }
        }
        if (isset($cfg['tiles']) && !str_contains($cfg['tiles'], '{z}')) {
            throw new CompileError("phpn.json: \"map\": \"tiles\" must be a URL template with {z}, {x} and {y}, got \"{$cfg['tiles']}\"");
        }
        if (array_key_exists('cache', $map)) {
            if (!is_string($map['cache']) && $map['cache'] !== false) {
                throw new CompileError('phpn.json: "map": "cache" must be a directory or false');
            }
            $cfg['cache'] = $map['cache'];
        }
        return '\\Phpn\\View\\Map::$config = ' . var_export($cfg, true) . ";\n";
    }

    /**
     * Configuration: with config/*.php or a .env / .env.example file in the project, the program loads .env when it
     * starts (Phpn\Env — the working directory, else this project directory) and registers every config file
     * (each returns an array) for config('file.key'); a file is evaluated the first time it is read.
     */
    public static function config(string $base): string
    {
        $files = glob("$base/config/*.php") ?: [];
        sort($files);
        if (!$files && !is_file("$base/.env") && !is_file("$base/.env.example")) {
            return '';
        }
        $code = '\\Phpn\\Env::boot(' . var_export($base, true) . ");\n";
        foreach ($files as $f) {
            $name = basename($f, '.php');
            if (!preg_match('/^[A-Za-z_][A-Za-z0-9_-]*$/', $name)) {
                throw new CompileError('config file name must be a plain word (config/app.php -> config(\'app.key\'))', $f);
            }
            $code .= '\\Phpn\\Config::$files[' . var_export($name, true) . '] = fn (): array => require ' . var_export($f, true) . ";\n";
        }
        return $code;
    }

    /**
     * routes/web.php and routes/api.php of a server project ('web' / 'api' => path), unless the entry file already
     * requires them itself
     * @return array<string, string>
     */
    public static function routeFiles(string $base, string $entry): array
    {
        $seen = [];
        self::entryText($entry, $seen);
        $out = [];
        foreach (['web', 'api'] as $f) {
            $p = realpath("$base/routes/$f.php");
            if ($p !== false && !isset($seen[$p])) {
                $out[$f] = $p;
            }
        }
        return $out;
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
     * Route::resource('tasks', X::class) / apiResource(): the resource methods X has (index, create, store, show,
     * edit, update, destroy). Middleware: if X::class has a static handle() method — Site::$middleware (and every
     * such class in app/Http/Middleware, so it can also be named by its class name in a string).
     * @param list<string> $extra more files to scan (routes/web.php, routes/api.php)
     */
    private static function handlers(Project $proj, string $entry, array $extra = []): string
    {
        $code = '';
        $seen = [];
        $files = [];
        self::entryText($entry, $files);
        foreach ($extra as $f) {
            self::entryText($f, $files);
        }
        $mwCode = function (string $full) use ($proj, &$seen): string {
            if (isset($seen[$full]) || !($proj->methods[$full]['handle']['static'] ?? false)) {
                return '';
            }
            $seen[$full] = true;
            // handle(Request $r, callable $next, string ...$args): 'X:a,b' passes the arguments
            $more = count($proj->methods[$full]['handle']['params']) > 2;
            return '\\Phpn\\Web\\Site::$middleware[' . var_export($full, true) . '] = fn (\\Phpn\\Http\\Request $r, callable $n'
                . ($more ? ', string ...$a' : '') . "): mixed => \\$full::handle(\$r, \$n" . ($more ? ', ...$a' : '') . ");\n";
        };
        $handler = function (string $full, string $method, string $f, bool $optional = false) use ($proj, &$seen, &$code): void {
            if (isset($seen["$full::$method"])) {
                return;
            }
            $info = $proj->methods[$full][$method] ?? null;
            if ($info === null || ($optional && !$info['public'])) {
                if ($optional) {
                    return;
                }
                throw new CompileError("handler not found: $full::$method (does app/ contain this class with a public method?)", $f);
            }
            $seen["$full::$method"] = true;
            $call = ($info['static'] ? "\\$full::$method" : "(new \\$full())->$method") . '('
                . self::inject($info['params'], $proj, $proj->imports[$proj->classFiles[$full] ?? ''] ?? []) . ')';
            $code .= '\\Phpn\\Web\\Site::$handlers[' . var_export("$full::$method", true) . "] = fn (\\Phpn\\Http\\Request \$r): mixed => $call;\n";
        };
        foreach (array_keys($files) as $f) {
            $src = (string)file_get_contents($f);
            $proj->indexPhp($src, $f);
            $imports = $proj->imports[$f] ?? [];
            preg_match_all('/\[\s*\\\\?([\w\\\\]+)::class\s*,\s*[\'"](\w+)[\'"]\s*\]/', $src, $m, PREG_SET_ORDER);
            foreach ($m as [, $cls, $method]) {
                $handler($proj->fqcn($cls, $imports), $method, $f);
            }
            // Route::resource('tasks', TaskController::class) / Route::apiResource(...): the resource methods it has
            preg_match_all('/\b(?:api)?[Rr]esource\s*\(\s*[\'"][^\'"]+[\'"]\s*,\s*\\\\?([\w\\\\]+)::class/', $src, $rm, PREG_SET_ORDER);
            foreach ($rm as [, $cls]) {
                $full = $proj->fqcn($cls, $imports);
                if (!isset($proj->methods[$full])) {
                    throw new CompileError("resource controller not found: $full (does app/ contain this class?)", $f);
                }
                foreach (['index', 'create', 'store', 'show', 'edit', 'update', 'destroy'] as $method) {
                    $handler($full, $method, $f, true);
                }
            }
            // middleware: X::class, classes with a static handle(Request $r, callable $next) method
            preg_match_all('/\\\\?([\\w\\\\]+)::class/', $src, $cm);
            foreach ($cm[1] as $cls) {
                $code .= $mwCode($proj->fqcn($cls, $imports));
            }
        }
        foreach ($proj->classFiles as $full => $file) {
            if (str_contains(str_replace('\\', '/', $file), '/app/Http/Middleware/')) {
                $code .= $mwCode($full);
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
                    // {orderItem}, {order_item} (Route::resource('order-items', ...)) or {id}
                    $snake = strtolower((string)preg_replace('/(?<=[a-z0-9])([A-Z])/', '_$1', $name));
                    $key = "(\$r->params['$name'] ?? " . ($snake !== $name ? "\$r->params['$snake'] ?? " : '') . "\$r->params['id'] ?? '')";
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
