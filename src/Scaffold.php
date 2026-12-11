<?php

declare(strict_types=1);

namespace Phpn;

/**
 * Project generators:
 *   phpn new <name>               new project (main.php, server.php, routes/, config/, app/, views/, lang/)
 *   phpn new <name> --template X  new project from templates/X/ (blog, blog-reader, chat, crud, api); phpn new --list
 *   phpn new blog <dir> [--name "My blog"] [--lang en,uz] [--no-docker]   starter blog: templates/blog/
 *   phpn new                      on a terminal: asks for the directory, template, languages, Docker and platforms
 *   phpn make:crud Product name:string price:decimal ...   resource: migration, model, factory, API, app pages, test
 *   phpn make:page <Name>         views/pages/Name.tpl
 *   phpn make:component <Name>    views/components/Name.tpl
 *   phpn make:view <Name>         views/web/Name.tpl (HTML)
 *   phpn make:store <Name>        app/Stores/Name.php
 *   phpn make:controller <Name>   app/Controllers/Name.php
 *   phpn make:model <Name>        app/Models/Name.php
 *   phpn make:request <Name>      app/Http/Requests/Name.php
 *   phpn make:middleware <Name>   app/Http/Middleware/Name.php
 *   phpn make:migration <name>    database/migrations/<date>_<name>.php
 *   phpn make:factory <Name>      database/factories/NameFactory.php
 *   phpn make:seeder <Name>       database/seeders/NameSeeder.php
 */
final class Scaffold
{
    /** the starter generated below; the other templates are the directories in templates/ */
    public const BLANK = 'App + server starter: a counter page, a hello API, en/uz texts and a test';

    /** old template names that still work: old name => current name */
    public const ALIASES = ['blog-starter' => 'blog'];

    /** the platforms a template.json can list ("platforms": {"<platform>": "next-step command"}), as phpn doctor names them */
    public const PLATFORMS = [
        'native' => 'this computer (a native binary)',
        'windows' => 'Windows (x64 .exe, cross-compiled)',
        'web' => 'the browser (WebAssembly)',
        'android' => 'Android',
        'ios' => 'iOS (an Xcode project; builds on a Mac)',
    ];

    /** @return array<string, string> template name -> description (phpn new --list): blank, the blogs, then the rest by name */
    public static function templates(): array
    {
        $out = ['blank' => self::BLANK];
        $files = glob(self::templateDir() . '/*/template.json') ?: [];
        $key = fn (string $f): array => [!str_starts_with(basename(dirname($f)), 'blog'), basename(dirname($f))];
        usort($files, fn ($a, $b) => $key($a) <=> $key($b));
        foreach ($files as $f) {
            $out[basename(dirname($f))] = (string)(json_decode((string)file_get_contents($f), true)['description'] ?? '');
        }
        return $out;
    }

    public static function templateDir(): string
    {
        return dirname(__DIR__) . '/templates';
    }

    /** the current name of a template ('blog-starter' -> 'blog'); unknown names are returned as they are */
    public static function canonical(string $template): string
    {
        return self::ALIASES[$template] ?? $template;
    }

    /**
     * template.json of a template: description, crud (make:crud specs run after copying), next (commands to show),
     * platforms (platform => the command that builds for it), docker (true: the template has its own Dockerfile).
     */
    public static function templateInfo(string $template): array
    {
        $template = self::canonical($template);
        if ($template === 'blank') {
            return ['description' => self::BLANK,
                'next' => ['phpn run              # app', 'phpn run server.php   # server'],
                'platforms' => self::appPlatforms()];
        }
        $f = self::templateDir() . "/$template/template.json";
        return is_file($f) ? (array)json_decode((string)file_get_contents($f), true) : [];
    }

    /** the platform commands of a template with an app (main.php) and a server (server.php) */
    private static function appPlatforms(): array
    {
        return [
            'native' => 'phpn build main.php && phpn build server.php',
            'windows' => 'phpn build main.php --target windows-x64',
            'web' => 'phpn serve-web             # http://localhost:8000',
            'android' => 'phpn apk main.php',
            'ios' => 'phpn ios main.php          # on a Mac',
        ];
    }

    /** @return list<string> the platforms a template builds for (the first is the default) */
    public static function platforms(string $template): array
    {
        return array_keys(self::templateInfo($template)['platforms'] ?? ['native' => '']);
    }

    /** @return list<string> the languages a template has texts for (lang/*.json); [] if it has none */
    public static function languages(string $template): array
    {
        $template = self::canonical($template);
        if ($template === 'blank') {
            return ['en', 'uz'];
        }
        return array_map(fn ($f) => basename($f, '.json'), glob(self::templateDir() . "/$template/lang/*.json") ?: []);
    }

    /** whether a template exists (blank, a directory in templates/ or an old name) */
    public static function exists(string $template): bool
    {
        $template = self::canonical($template);
        return $template === 'blank' || (preg_match('/^[a-z][a-z0-9_-]*$/', $template) && is_file(self::templateDir() . "/$template/template.json"));
    }

    /**
     * New project. blank: generated here; blog: blog() below; any other template: templates/<name>/ copied with
     * __APP_NAME__ (directory name, lowercase) and __APP_TITLE__ replaced, gitignore renamed to .gitignore, then its
     * make:crud specs run.
     * @param ?list<string> $locales the lang/*.json files to keep (null: all the template has)
     * @param ?bool $docker true: a Dockerfile (the blog's own, or the one `phpn deploy:docker` writes); null: the
     *                      template's default (the blog: yes, the others: no)
     * Every project gets a .env with a new application key (APP_KEY); .gitignore keeps it out of git.
     * @return list<string> created files
     */
    public static function project(string $dir, string $template = 'blank', ?array $locales = null, ?bool $docker = null): array
    {
        $template = self::canonical($template);
        if ($template === self::BLOG) {
            return self::blog($dir, null, $locales ?? self::blogLocales(), $docker ?? true);
        }
        if (!self::exists($template)) {
            throw new CompileError("unknown template: $template (phpn new --list: " . implode(', ', array_keys(self::templates())) . ')');
        }
        if (file_exists($dir) && (scandir($dir) ?: []) !== ['.', '..']) {
            throw new CompileError("$dir already exists and is not empty");
        }
        $skip = null;
        if ($locales !== null) {
            $available = self::languages($template);
            if (!$available) {
                throw new CompileError("--lang: the $template template has no translations (lang/)");
            }
            $locales = self::checkLocales($locales, $available);
            $skip = static fn (string $rel): bool => preg_match('#^lang/([a-z_]+)\.json$#', $rel, $m) === 1 && !in_array($m[1], $locales, true);
        }
        $name = basename($dir);
        $title = ucfirst(str_replace(['-', '_'], ' ', $name));
        $out = $template !== 'blank'
            ? self::copyTemplate($template, $dir, strtolower($name), $title, [], $skip)
            : self::blank($dir, $name, $title, $skip);
        if ($docker) {
            if (!is_file("$dir/server.php")) {
                throw new CompileError("--docker: the $template template has no server.php");
            }
            require_once __DIR__ . '/Deploy.php';
            // debian: links whatever the server needs (curl, PostgreSQL ...) without compiling it first
            foreach (Deploy::docker(Deploy::project("$dir/server.php"), ['base' => 'debian']) as $rel => $content) {
                self::write("$dir/$rel", $content);
                $out[] = "$dir/$rel";
            }
        }
        return $out;
    }

    /** @param list<string> $locales @param list<string> $available @return list<string> trimmed, lowercase, unique */
    private static function checkLocales(array $locales, array $available): array
    {
        $locales = array_values(array_unique(array_filter(array_map('strtolower', array_map('trim', $locales)), 'strlen')));
        if (!$locales || array_diff($locales, $available)) {
            throw new CompileError('--lang: a comma-separated list of ' . implode(', ', $available) . ' (got: ' . (implode(',', $locales) ?: 'nothing') . ')');
        }
        return $locales;
    }

    /**
     * the blank template (generated here)
     * @param ?callable(string): bool $skip files not to write
     * @return list<string> created files
     */
    private static function blank(string $dir, string $name, string $title, ?callable $skip): array
    {
        $files = [
            'phpn.json' => json_encode([
                'name' => 'app/' . strtolower($name),
                'description' => $title,
                'autoload' => ['psr-4' => ['App\\' => 'app/']],
                'require' => new \stdClass(),
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n",
            '.gitignore' => "/build/\n/vendor/\n*.db\n*.apk\n*.aab\n.env\n",
            '.env.example' => <<<ENV
                # copy to .env (not committed; phpn new put a new APP_KEY there): read when the program starts; real environment variables win
                APP_NAME="$title"
                APP_ENV=local
                APP_DEBUG=true
                APP_URL=http://localhost:8080
                # the application key: encryption (Crypt), signed cookies and URLs. phpn key:generate makes one
                APP_KEY=
                # PHPN_DB=app.db   (a path or a DSN: pgsql:host=...;dbname=...; overrides new Server(db: ...))

                ENV,
            'config/app.php' => <<<PHP
                <?php
                // config('app.name') — every config/*.php file returns an array; env() reads .env and the environment

                return [
                    'name' => env('APP_NAME', '$title'),
                    'env' => env('APP_ENV', 'production'),
                    'debug' => (bool)env('APP_DEBUG', false),
                    'url' => env('APP_URL', 'http://localhost:8080'),
                ];

                PHP,
            'main.php' => <<<PHP
                <?php
                // App: phpn run main.php  |  phpn dev  |  phpn apk main.php

                use App\Stores\CounterStore;
                use Phpn\App;

                \$app = new App(
                    title: '$title',
                    width: 420,
                    height: 760,
                    theme: Theme(primary: '#4F46E5', radius: 12),
                );

                \$app->provide(new CounterStore());

                \$app->route('/', 'pages/Home');
                \$app->route('/about/{name}', 'pages/About');

                \$app->run();

                PHP,
            'server.php' => <<<'PHP'
                <?php
                // Server: phpn run server.php  ->  http://localhost:8080
                // Routes are in routes/web.php (pages) and routes/api.php (JSON, under /api): phpn route:list

                use Phpn\Server;
                use Phpn\Web\Cors;

                $server = new Server(port: 8080, db: 'app.db');
                $server->middleware(Cors::class);   // global middleware (phpn make:middleware X for your own)
                $server->middlewareGroup('web', []); // e.g. ['csrf'] once the pages have forms
                $server->middlewareGroup('api', ['throttle:60,1']);
                $server->health(); // GET /up -> {"status": "ok"}: load balancers, Docker HEALTHCHECK, phpn deploy

                $server->run();

                PHP,
            'routes/web.php' => <<<'PHP'
                <?php
                // Pages (HTML). Included at compile time; the 'web' middleware group applies to every route here.

                use App\Controllers\HelloController;
                use Phpn\Route;

                Route::get('/', [HelloController::class, 'page'])->name('home');

                PHP,
            'routes/api.php' => <<<'PHP'
                <?php
                // JSON API. Every route here gets the /api prefix and the 'api' middleware group.

                use App\Controllers\HelloController;
                use Phpn\Route;

                Route::get('/hello/{name}', [HelloController::class, 'hello'])->name('hello');

                PHP,
            'app/Stores/CounterStore.php' => <<<'PHP'
                <?php

                namespace App\Stores;

                use Phpn\Store;

                /** App state: in pages use {use CounterStore as $counter} */
                class CounterStore extends Store
                {
                    public int $n = 0;

                    public function increment(int $step = 1): void
                    {
                        $this->n += $step;
                    }

                    public function reset(): void
                    {
                        $this->n = 0;
                        toast(t('counter.wasReset'));
                    }
                }

                PHP,
            'app/Controllers/HelloController.php' => <<<'PHP'
                <?php

                namespace App\Controllers;

                use Phpn\Http\Response;

                /** Parameters are injected by name: {name} from the path, the rest from the query or JSON body */
                class HelloController
                {
                    // GET /api/hello/Ali?lang=uz -> {"message": "Salom, Ali!"}
                    public function hello(string $name, string $lang = 'en'): array
                    {
                        return ['message' => $lang === 'uz' ? "Salom, $name!" : "Hello, $name!"];
                    }

                    // GET / -> views/web/Home.tpl
                    public function page(): Response
                    {
                        return view('web/Home', ['title' => config('app.name'), 'time' => date('H:i'), 'api' => route('hello', ['name' => 'Ali'])]);
                    }
                }

                PHP,
            'views/pages/Home.tpl' => <<<'TPL'
                {use CounterStore as $counter}
                {state $name = ''}

                {scaffold}
                    {appbar title=t('app.title')}
                    {body gap=12}
                        {Card title=t('counter.title')}
                            {row}
                                {title}{$counter->n}{/title}
                                {spacer}
                                {button click={$counter->reset()}}{'counter.reset'|t}{/button}
                                {button primary click={$counter->increment()}}+1{/button}
                            {/row}
                        {/Card}
                        {input bind=$name hint=t('home.name') enter=greet}
                        {button full icon=info click=greet}{'home.open'|t}{/button}
                    {/body}
                {/scaffold}

                {script}
                function greet(): void
                {
                    go('/about/' . rawurlencode($name !== '' ? $name : 'guest'));
                }
                {/script}

                TPL,
            'views/pages/About.tpl' => <<<'TPL'
                {props string $name}

                {scaffold}
                    {appbar title=t('about.title') back}
                    {body}
                        {center}
                            {title}{t('about.hello', name: $name)}{/title}
                        {/center}
                    {/body}
                {/scaffold}

                TPL,
            'views/components/Card.tpl' => <<<'TPL'
                {props string $title}

                {card gap=8}
                    {text size=13 muted bold}{$title}{/text}
                    {slot}
                {/card}

                TPL,
            'views/web/Home.tpl' => <<<'TPL'
                <!doctype html>
                <html lang="en">
                <head><meta charset="utf-8"><title>{$title}</title></head>
                <body>
                  <h1>{$title}</h1>
                  <p>Server time: {$time}. API: <a href="{$api}">{$api}</a></p>
                </body>
                </html>

                TPL,
            'lang/en.json' => json_encode([
                'app' => ['title' => $title],
                'counter' => ['title' => 'Counter', 'reset' => 'Reset', 'wasReset' => 'Reset to zero'],
                'home' => ['name' => 'Your name', 'open' => 'Open'],
                'about' => ['title' => 'About', 'hello' => 'Hello, {name}!'],
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) . "\n",
            'lang/uz.json' => json_encode([
                'app' => ['title' => $title],
                'counter' => ['title' => 'Hisoblagich', 'reset' => 'Nol', 'wasReset' => 'Nolga tushirildi'],
                'home' => ['name' => 'Ismingiz', 'open' => 'Ochish'],
                'about' => ['title' => 'Haqida', 'hello' => 'Salom, {name}!'],
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) . "\n",
            'tests/HelloTest.php' => <<<'PHP'
                <?php
                // phpn test — every tests/*Test.php is compiled and run; server.php is called in-process

                use App\Stores\CounterStore;

                require __DIR__ . '/../server.php';

                test('says hello', function () {
                    expect(get('/api/hello/Ali'))->toHaveStatus(200)->toHaveJson(['message' => 'Hello, Ali!']);
                    expect(get('/api/hello/Ali?lang=uz'))->toHaveJson(['message' => 'Salom, Ali!']);
                });

                test('counter store', function () {
                    $c = new CounterStore();
                    $c->increment(5);
                    expect($c->n)->toBe(5);
                });

                PHP,
            'README.md' => <<<MD
                # $title

                ```bash
                phpn run main.php      # app (desktop)
                phpn dev               # hot reload
                phpn apk main.php      # Android
                phpn run server.php    # server: http://localhost:8080
                phpn test              # tests/*Test.php
                phpn route:list        # the server's routes
                ```

                | Path | What |
                |---|---|
                | `main.php` | app: App, stores, page routes |
                | `server.php` | server: global middleware, middleware groups, database |
                | `routes/web.php`, `routes/api.php` | server routes -> controllers (`api.php` under `/api`) |
                | `config/` | `config('app.name')`; values from `.env` via `env()` (copy `.env.example` to `.env`; `phpn new` put a new `APP_KEY` there) |
                | `app/` | PHP classes (`App\\` namespace): Models, Stores, Controllers, Http/Middleware |
                | `views/pages`, `views/components` | UI templates (.tpl) |
                | `views/web` | HTML templates (server) |
                | `lang/` | translations |
                | `database/migrations/` | schema changes (`phpn make:migration create_x_table`) |
                | `database/factories/`, `database/seeders/` | fake data (`phpn make:factory X`, `phpn make:seeder X`, `phpn db:seed`) |
                | `tests/` | `phpn test` |

                MD,
        ];
        $out = [];
        foreach ($files as $rel => $content) {
            if ($skip !== null && $skip($rel)) {
                continue;
            }
            self::write("$dir/$rel", $content);
            $out[] = "$dir/$rel";
        }
        return self::envFile($dir, $out);
    }

    /**
     * .env of a new project: a new APP_KEY ("base64:" + 32 random bytes, the format phpn key:generate writes), readable
     * only by the owner; the other settings keep their defaults until copied from .env.example. Inserted into $files
     * before .env.example.
     * @param list<string> $files
     * @return list<string>
     */
    private static function envFile(string $dir, array $files): array
    {
        require_once dirname(__DIR__) . '/lib/Crypt.php';
        $env = "$dir/.env";
        if (!is_file($env)) {
            self::write($env, "# not committed (.gitignore); settings from .env.example go here. Real environment variables win.\n"
                . "# APP_KEY: the application key (phpn key:generate) — keep it secret, and keep it: what it encrypted needs it\n");
        }
        \Phpn\AppKey::writeEnv($env);
        $at = array_search("$dir/.env.example", $files, true);
        array_splice($files, $at === false ? 0 : (int)$at, 0, [$env]);
        return array_values(array_unique($files));
    }

    /** the starter blog: `phpn new blog <dir>`, --template blog (templates/blog/; it was called blog-starter) */
    public const BLOG = 'blog';

    /**
     * phpn new blog <dir>: a small blog in one native binary (templates/blog/): posts, admin login and
     * editor, SQLite, translations, a Dockerfile and a test.
     * @param ?string $title   the site title (--name; default: from the directory name)
     * @param list<string> $locales  the lang/*.json files to keep (--lang en,uz); the first is the default language
     * @param bool $docker     false: no Dockerfile / .dockerignore (--no-docker)
     * @return list<string> created files
     */
    public static function blog(string $dir, ?string $title = null, array $locales = ['en', 'uz'], bool $docker = true): array
    {
        if (file_exists($dir) && (scandir($dir) ?: []) !== ['.', '..']) {
            throw new CompileError("$dir already exists and is not empty");
        }
        $name = strtolower(basename($dir));
        if (!preg_match('/^[a-z0-9][a-z0-9._-]*$/', $name)) {
            throw new CompileError("$dir: the directory name becomes the binary's name: use letters, digits, '.', '-' and '_'");
        }
        $title ??= ucfirst(str_replace(['-', '_'], ' ', basename($dir)));
        if (trim($title) === '' || preg_match('/[\x00-\x1f\x7f]/', $title)) {
            throw new CompileError('--name: a title on one line');
        }
        $locales = self::checkLocales($locales, self::blogLocales());
        $skip = static function (string $rel) use ($locales, $docker): bool {
            if (preg_match('#^lang/([a-z_]+)\.json$#', $rel, $m)) {
                return !in_array($m[1], $locales, true);
            }
            return !$docker && in_array($rel, ['Dockerfile', '.dockerignore'], true);
        };
        $vars = ['__APP_LOCALE__' => $locales[0], '__APP_LANGS__' => implode(', ', $locales)];
        return self::copyTemplate(self::BLOG, $dir, $name, $title, $vars, $skip);
    }

    /** @return list<string> the languages the starter blog has texts for (templates/blog/lang/*.json) */
    public static function blogLocales(): array
    {
        return self::languages(self::BLOG);
    }

    /**
     * @param array<string, string> $extra more placeholders
     * @param ?callable(string): bool $skip files (relative paths in the template) not to copy
     * @return list<string> created files
     */
    private static function copyTemplate(string $template, string $dir, string $name, string $title, array $extra = [], ?callable $skip = null): array
    {
        $src = self::templateDir() . "/$template";
        if (!preg_match('/^[a-z][a-z0-9_-]*$/', $template) || !is_file("$src/template.json")) {
            throw new CompileError("unknown template: $template (phpn new --list: " . implode(', ', array_keys(self::templates())) . ')');
        }
        // the title as it is (Markdown, comments) and escaped for a PHP '...' string, a JSON "..." string and .env
        $vars = $extra + ['__APP_NAME__' => $name, '__APP_TITLE__' => $title,
            '__APP_TITLE_PHP__' => addcslashes($title, "'\\"),
            '__APP_TITLE_JSON__' => substr((string)json_encode($title, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 1, -1),
            '__APP_TITLE_ENV__' => addcslashes($title, '"\\$')];
        $out = [];
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($src, \FilesystemIterator::SKIP_DOTS));
        $files = [];
        foreach ($it as $f) {
            $files[] = substr($f->getPathname(), strlen($src) + 1);
        }
        sort($files);
        foreach ($files as $rel) {
            if ($rel === 'template.json' || ($skip !== null && $skip($rel))) {
                continue;
            }
            $content = (string)file_get_contents("$src/$rel");
            if (!preg_match('/\.(png|jpe?g|gif|ico|db)$/i', $rel)) {
                $content = strtr($content, $vars);
            }
            $target = $rel === 'gitignore' ? '.gitignore' : $rel;
            self::write("$dir/$target", $content);
            $out[] = "$dir/$target";
        }
        foreach (self::templateInfo($template)['crud'] ?? [] as $spec) {
            $words = preg_split('/\s+/', trim($spec));
            foreach (self::crud(array_shift($words), $words, $dir, date: '2026_01_01_000100') as $rel) {
                $out[] = "$dir/$rel";
            }
        }
        return self::envFile($dir, array_values(array_unique($out)));
    }

    /**
     * make:model Name with flags — the model plus, on request, what goes with it:
     *   -m (--migration)  database/migrations/<date>_create_<table>_table.php
     *   -f (--factory)    database/factories/NameFactory.php
     *   -s (--seed)       database/seeders/NameSeeder.php
     *   -c (--controller) app/Controllers/NameController.php (an empty controller)
     *   -r (--resource)   app/Controllers/NameController.php (a JSON API controller: index / show / store / update / destroy,
     *                     paginated) and app/Http/Resources/NameResource.php (Phpn\JsonResource)
     *   -a (--all)        -m -f -s -r
     * Flags combine: -mf, -mfsr.
     * @return list<string> the created files (relative to $root)
     */
    public static function model(string $name, array $flags, string $root): array
    {
        $known = ['-m' => 'm', '--migration' => 'm', '-f' => 'f', '--factory' => 'f', '-s' => 's', '--seed' => 's', '--seeder' => 's',
            '-c' => 'c', '--controller' => 'c', '-r' => 'r', '--resource' => 'r', '--api' => 'r', '-a' => 'a', '--all' => 'a'];
        $on = [];
        foreach ($flags as $flag) {
            if (isset($known[$flag])) {
                $on[$known[$flag]] = true;
            } elseif (preg_match('/^-([mfscra]{2,})$/', $flag, $mm)) {
                foreach (str_split($mm[1]) as $ch) {
                    $on[$ch] = true;
                }
            } else {
                throw new CompileError("make:model: unknown option $flag (-m migration, -f factory, -s seeder, -c controller, -r API resource controller, -a all)");
            }
        }
        if (isset($on['a'])) {
            $on += ['m' => true, 'f' => true, 's' => true, 'r' => true];
        }
        $out = [self::make('model', $name, $root)];
        $short = basename($name);
        if (isset($on['m'])) {
            $out[] = self::make('migration', 'create_' . self::table($short) . '_table', $root);
        }
        if (isset($on['f'])) {
            $out[] = self::make('factory', $name, $root);
        }
        if (isset($on['s'])) {
            $out[] = $seeder = self::make('seeder', $name, $root);
            if (isset($on['f'])) {
                $cls = '\\App\\Models\\' . str_replace('/', '\\', $name);
                $code = (string)file_get_contents("$root/$seeder");
                file_put_contents("$root/$seeder", str_replace('// Model::factory()->count(10)->create();', "$cls::factory()->count(10)->create();", $code));
            }
        }
        if (isset($on['r'])) {
            $out[] = self::make('resource', "{$short}Resource", $root);
            $out[] = self::make('api-controller', $name, $root);
        } elseif (isset($on['c'])) {
            $out[] = self::make('controller', "{$short}Controller", $root);
        }
        return $out;
    }

    /** make:* — create a file in the project root (phpn.json) */
    public static function make(string $kind, string $name, string $root): string
    {
        if ($kind === 'migration') {
            // make:migration create_tasks_table | add_due_to_tasks_table
            if (!preg_match('/^[a-z][a-z0-9_]*$/', $name)) {
                throw new CompileError("migration name must be snake_case: $name (e.g. create_tasks_table)");
            }
            $snake = $name;
            $studly = str_replace('_', '', ucwords($name, '_'));
            $migTable = preg_match('/^create_(\w+?)_table$/', $name, $mm) || preg_match('/_(?:to|from|in)_(\w+?)(?:_table)?$/', $name, $mm) ? $mm[1] : 'items';
            // create_x_table: creates / drops the table; add_col_to_x_table: adds / drops a column (Blueprint, lib/Schema.php)
            $blueprint = fn (string $fn, array $lines): string => "Schema::$fn('$migTable', function (Blueprint \$t) {\n"
                . implode('', array_map(fn ($l) => "            $l\n", $lines)) . '        });';
            // drop_x_from_t_table: drops / re-adds a column; another name with a table (change_x_in_t_table ...): an empty Schema::table()
            [$migUp, $migDown] = match (true) {
                (bool)preg_match('/^add_(\w+?)_to_/', $name, $mc) => [$blueprint('table', ["\$t->string('{$mc[1]}')->nullable();"]), $blueprint('table', ["\$t->dropColumn('{$mc[1]}');"])],
                (bool)preg_match('/^drop_(\w+?)_from_/', $name, $mc) => [$blueprint('table', ["\$t->dropColumn('{$mc[1]}');"]),
                    $blueprint('table', ["\$t->string('{$mc[1]}')->nullable(); // the column as it was"])],
                !str_starts_with($name, 'create_') && $migTable !== 'items' => [$blueprint('table', ["// \$t->string('title', 500)->nullable()->change();  \$t->renameColumn('a', 'b');"]),
                    $blueprint('table', ['// undo up()'])],
                default => [$blueprint('create', ['$t->id();', "\$t->string('name');", '$t->timestamps();']), "Schema::dropIfExists('$migTable');"],
            };
            foreach (glob("$root/database/migrations/*_$name.php") ?: [] as $dup) {
                throw new CompileError('migration already exists: ' . basename($dup));
            }
        } elseif (!preg_match('/^[A-Z][A-Za-z0-9_]*(\/[A-Z][A-Za-z0-9_]*)*$/', $name)) {
            throw new CompileError("name must be PascalCase: $name (e.g. TaskCard)");
        }
        if ($kind === 'factory' && !str_ends_with($name, 'Factory')) {
            $name .= 'Factory'; // make:factory Post -> PostFactory
        }
        if ($kind === 'seeder' && !str_ends_with($name, 'Seeder')) {
            $name .= 'Seeder';
        }
        $short = basename($name);
        $table = self::table($short);
        $model = $kind === 'factory' ? substr($short, 0, -7) : '';
        $modelNs = 'App\\Models' . (str_contains($name, '/') ? '\\' . str_replace('/', '\\', dirname($name)) : '');
        $sub = str_contains($name, '/') ? '\\' . str_replace('/', '\\', dirname($name)) : '';
        $var = lcfirst($short); // api-controller: the route-bound model parameter
        [$rel, $content] = match ($kind) {
            'page' => ["views/pages/$name.tpl", <<<TPL
                {state \$n = 0}

                {scaffold}
                    {appbar title="$short" back}
                    {body}
                        {text}$short page: {\$n}{/text}
                        {button primary click=increment}+1{/button}
                    {/body}
                {/scaffold}

                {script}
                function increment(): void
                {
                    \$n++;
                }
                {/script}

                TPL],
            'component' => ["views/components/$name.tpl", <<<TPL
                {props string \$title = '$short'}

                {card}
                    {text bold}{\$title}{/text}
                    {slot}
                {/card}

                TPL],
            'view' => ["views/web/$name.tpl", <<<TPL
                <!doctype html>
                <html lang="en">
                <head><meta charset="utf-8"><title>{\$title|default:'$short'}</title></head>
                <body>
                  <h1>{\$title|default:'$short'}</h1>
                </body>
                </html>

                TPL],
            'store' => ["app/Stores/$name.php", <<<PHP
                <?php

                namespace App\\Stores$sub;

                use Phpn\\Store;

                /** main.php: \$app->provide(new $short());  in templates: {use $short as \$s} */
                class $short extends Store
                {
                    public array \$items = [];

                    public function add(string \$item): void
                    {
                        \$this->items[] = \$item;
                    }
                }

                PHP],
            'controller' => ["app/Controllers/$name.php", <<<PHP
                <?php

                namespace App\\Controllers$sub;

                use Phpn\\Http\\Request;

                /** routes/web.php or routes/api.php: Route::get('/path', [$short::class, 'index'])->name('path.index'); */
                class $short
                {
                    public function index(int \$page = 1): array
                    {
                        return ['page' => \$page];
                    }

                    public function store(Request \$r): array
                    {
                        return \$r->validate(name: 'required|max:100');
                    }
                }

                PHP],
            'model' => ["app/Models/$name.php", <<<PHP
                <?php

                namespace App\\Models$sub;

                use Phpn\\Model;

                /** table: {$table}  —  $short::all(), $short::find(\$id), $short::create(name: '...'), \$m->save() */
                class $short extends Model
                {
                    /** checked by create() / update() / save(): 422 with an error per field */
                    const RULES = ['name' => 'required|string|max:255'];
                    /** mass assignment: create(\$r->all()) / update(...) take only these columns */
                    const FILLABLE = ['name'];

                    public string \$name = '';
                    public ?int \$created_at = null;
                    public ?int \$updated_at = null;
                }

                PHP],
            'resource' => ["app/Http/Resources/$name.php", str_ends_with($short, 'Collection') ? <<<PHP
                <?php

                namespace App\\Http\\Resources$sub;

                use Phpn\\Http\\Request;
                use Phpn\\ResourceCollection;

                /** new $short(\$models) or a page (paginate()): {"data": [...]} (+ "links" and "meta" for a page) */
                class $short extends ResourceCollection
                {
                    /** the resource class each item is wrapped in ('' — the model's toArray()) */
                    public string \$collects = '';

                    public function toArray(Request \$request): array
                    {
                        return parent::toArray(\$request);
                    }
                }

                PHP : <<<PHP
                <?php

                namespace App\\Http\\Resources$sub;

                use Phpn\\Http\\Request;
                use Phpn\\JsonResource;

                /**
                 * the JSON of one model: $short::make(\$model), $short::collection(\$models or a page) — a controller returns
                 * either and the client gets {"data": ...}. Conditional fields: \$this->when(...), whenLoaded('relation'),
                 * whenCounted('relation'), mergeWhen(...)
                 */
                class $short extends JsonResource
                {
                    public function toArray(Request \$request): array
                    {
                        return [
                            'id' => \$this->id,
                            'name' => \$this->name,
                            'createdAt' => \$this->created_at,
                        ];
                    }
                }

                PHP],
            'api-controller' => ["app/Controllers/{$name}Controller.php", <<<PHP
                <?php

                namespace App\\Controllers$sub;

                use App\\Http\\Resources\\{$short}Resource;
                use $modelNs\\$short;
                use Phpn\\Http\\Request;
                use Phpn\\JsonResource;

                /**
                 * JSON API of $table — routes/api.php: Route::apiResource('$table', {$short}Controller::class);
                 * validation: $short::RULES (422), mass assignment: $short::FILLABLE, a missing row: 404
                 */
                class {$short}Controller
                {
                    // GET /$table?page=2 -> {"data": [...], "links": {...}, "meta": {...}}
                    public function index(): JsonResource
                    {
                        return {$short}Resource::collection($short::query()->latest()->paginate());
                    }

                    // GET /$table/1
                    public function show($short \${$var}): JsonResource
                    {
                        return {$short}Resource::make(\${$var});
                    }

                    // POST /$table -> 201
                    public function store(Request \$r): JsonResource
                    {
                        return {$short}Resource::make($short::create(\$r->all()));
                    }

                    // PUT | PATCH /$table/1 — only the fields sent change
                    public function update($short \${$var}, Request \$r): JsonResource
                    {
                        return {$short}Resource::make(\${$var}->update(\$r->all()));
                    }

                    // DELETE /$table/1 -> 204
                    public function destroy($short \${$var}): bool
                    {
                        \${$var}->delete();
                        return true;
                    }
                }

                PHP],
            'request' => ["app/Http/Requests/$name.php", <<<PHP
                <?php

                namespace App\Http\Requests$sub;

                use Phpn\FormRequest;

                /** controller: public function store($short \$req) — validated before the call (403 / 422); \$req->validated() */
                class $short extends FormRequest
                {
                    public function rules(): array
                    {
                        return ['name' => 'required|string|max:100'];
                    }

                    /** false -> 403 Forbidden (\$this->request is the Phpn\Http\Request) */
                    public function authorize(): bool
                    {
                        return true;
                    }

                    /** custom messages: 'field.rule' or 'field' */
                    public function messages(): array
                    {
                        return [];
                    }
                }

                PHP],
            'migration' => ['database/migrations/' . date('Y_m_d_His') . "_$snake.php", <<<PHP
                <?php

                use Phpn\\Blueprint;
                use Phpn\\Migration;
                use Phpn\\Schema;
                use Phpn\\Web\\Db;

                /** runs once, when the database is opened (phpn migrate:rollback runs down()) */
                class $studly extends Migration
                {
                    public function up(Db \$db): void
                    {
                        $migUp
                    }

                    public function down(Db \$db): void
                    {
                        $migDown
                    }
                }

                PHP],
            'factory' => ["database/factories/$name.php", <<<PHP
                <?php

                namespace Database\\Factories$sub;

                use $modelNs\\$model;
                use Phpn\\Factory;

                /** $model::factory()->create();  $model::factory()->count(3)->make();  (fake(): lib/Factory.php) */
                class $short extends Factory
                {
                    protected string \$model = $model::class;

                    public function definition(): array
                    {
                        return [
                            'name' => fake()->name(),
                        ];
                    }
                }

                PHP],
            'seeder' => ["database/seeders/$name.php", <<<PHP
                <?php

                namespace Database\\Seeders$sub;

                use Phpn\\Seeder;

                /** phpn db:seed --class=$short  (or from DatabaseSeeder: \$this->call($short::class)) */
                class $short extends Seeder
                {
                    public function run(): void
                    {
                        // Model::factory()->count(10)->create();
                    }
                }

                PHP],
            'middleware' => ["app/Http/Middleware/$name.php", <<<PHP
                <?php

                namespace App\\Http\\Middleware$sub;

                use Phpn\\Http\\Request;
                use Phpn\\Http\\Response;

                /**
                 * Middleware: runs around a request — before the handler (return a Response to stop it there) and after it.
                 *   one route:   Route::get('/admin', [AdminController::class, 'index'])->middleware($short::class);
                 *   a group:     Route::middleware($short::class)->group(function () { ... });
                 *   every route: \$server->middleware($short::class);           (server.php)
                 *   by name:     \$server->alias('name', $short::class);  then ->middleware('name') or 'name:a,b'
                 *                (the arguments arrive after \$next: handle(Request \$r, callable \$next, string ...\$args))
                 */
                class $short
                {
                    public static function handle(Request \$r, callable \$next): mixed
                    {
                        // before: e.g. if (\$r->header('x-api-key') !== env('API_KEY')) { return Response::json(['error' => 'Unauthorized'], 401); }
                        \$response = \$next(\$r);
                        // after: e.g. \$response->header('X-Frame-Options', 'DENY');
                        return \$response;
                    }
                }

                PHP],
            default => throw new CompileError("make:$kind — unknown (page, component, view, store, controller, model, request, resource, middleware, migration, factory, seeder)"),
        };
        $path = "$root/$rel";
        if (file_exists($path)) {
            throw new CompileError("$rel already exists");
        }
        self::write($path, $content);
        return $rel;
    }

    /** make:crud field types: column (Blueprint), PHP type, default, rule, fake() value */
    private const CRUD_TYPES = [
        'string' => ["string('%s')", 'string', "''", 'string|max:255', "ucfirst(fake()->words(2, true))"],
        'email' => ["string('%s')", 'string', "''", 'email|max:255', 'fake()->unique()->safeEmail()'],
        'text' => ["text('%s')", 'string', "''", 'string', 'fake()->paragraph()'],
        'integer' => ["integer('%s')", 'int', '0', 'int', 'fake()->numberBetween(0, 100)'],
        'decimal' => ["decimal('%s', 10, 2)", 'float', '0.0', 'float', 'fake()->randomFloat(2, 1, 500)'],
        'boolean' => ["boolean('%s')", 'bool', 'false', 'bool', 'fake()->boolean()'],
        'date' => ["date('%s')", 'string', "''", 'date', "fake()->date('Y-m-d')"],
    ];
    private const CRUD_ALIASES = ['str' => 'string', 'int' => 'integer', 'float' => 'decimal', 'double' => 'decimal', 'bool' => 'boolean'];

    /**
     * make:crud Product name:string price:decimal stock:integer description:text? active:boolean
     * Writes the migration, model (RULES, FILLABLE, SEARCH, SORTABLE), factory, API controller, app store and pages
     * (list with search / sort / pagination, form with validation, delete with confirmation) and a test, and adds
     * the routes to server.php and main.php (at the "phpn make:crud" marker comments, otherwise before ->run()).
     * @param list<string> $specs name:type, name:type? (nullable)
     * @return list<string> files created or updated (relative)
     */
    public static function crud(string $model, array $specs, string $root, ?string $date = null): array
    {
        if (!preg_match('/^[A-Z][A-Za-z0-9]*$/', $model)) {
            throw new CompileError("make:crud: the model name must be PascalCase: $model (e.g. Product)");
        }
        if (!$specs) {
            throw new CompileError("make:crud $model: give the fields, e.g. phpn make:crud $model name:string price:decimal active:boolean");
        }
        $fields = [];
        foreach ($specs as $spec) {
            if (!preg_match('/^([a-z][a-z0-9_]*):([a-z]+)(\?|:nullable)?$/', $spec, $m)) {
                throw new CompileError("make:crud: bad field '$spec' (name:type or name:type? — types: " . implode(', ', array_keys(self::CRUD_TYPES)) . ')');
            }
            $type = self::CRUD_ALIASES[$m[2]] ?? $m[2];
            if (!isset(self::CRUD_TYPES[$type]) || in_array($m[1], ['id', 'created_at', 'updated_at'], true)) {
                throw new CompileError("make:crud: field '$spec': " . (isset(self::CRUD_TYPES[$type]) ? 'the name is reserved' : 'unknown type (' . implode(', ', array_keys(self::CRUD_TYPES)) . ')'));
            }
            $fields[$m[1]] = ['type' => $type, 'nullable' => ($m[3] ?? '') !== '' && $type !== 'boolean'];
        }
        $table = self::table($model);
        $path = str_replace('_', '-', $table);
        $plural = ucfirst(str_replace('_', ' ', $table));
        $var = '$' . lcfirst($model);
        $store = "{$model}Store";
        $storeVar = '$' . lcfirst(str_replace('_', '', ucwords($table, '_')));
        $label = fn (string $f) => ucfirst(str_replace('_', ' ', $f));
        // the field a row is called by in lists and dialogs: the first string / email field
        $titleField = null;
        foreach ($fields as $f => $d) {
            if ($titleField === null && in_array($d['type'], ['string', 'email'], true)) {
                $titleField = $f;
            }
        }
        $migration = ['$t->id();'];
        $props = [];
        $rules = [];
        $ruleOf = [];
        $fake = [];
        $search = [];
        $sortable = ["'id'"];
        foreach ($fields as $f => $d) {
            [$col, $php, $default, $rule, $faker] = self::CRUD_TYPES[$d['type']];
            $migration[] = '$t->' . sprintf($col, $f) . ($d['nullable'] ? '->nullable()' : ($d['type'] === 'boolean' ? '->default(false)' : '')) . ';';
            $props[] = $d['nullable'] ? "    public ?$php \$$f = null;" : "    public $php \$$f = $default;";
            $ruleOf[$f] = ($d['nullable'] ? 'nullable|' : ($d['type'] === 'boolean' ? '' : 'required|')) . $rule;
            $rules[] = "'$f' => '{$ruleOf[$f]}'";
            $fake[] = "            '$f' => $faker,";
            if (in_array($d['type'], ['string', 'email', 'text'], true)) {
                $search[] = "'$f'";
            }
            if ($d['type'] !== 'text') {
                $sortable[] = "'$f'";
            }
        }
        $sortable[] = "'created_at'";
        $fillable = implode(', ', array_map(fn ($f) => "'$f'", array_keys($fields)));
        $date ??= date('Y_m_d_His');
        $vars = [
            '%Model%' => $model, '%table%' => $table, '%path%' => $path, '%Plural%' => $plural, '%var%' => $var,
            '%Store%' => $store, '%store%' => $storeVar, '%studly%' => 'Create' . str_replace('_', '', ucwords($table, '_')) . 'Table',
            '%migration%' => implode("\n            ", $migration), '%props%' => implode("\n", $props),
            '%rules%' => implode(",\n        ", $rules), '%fillable%' => $fillable,
            '%search%' => implode(', ', $search), '%sortable%' => implode(', ', $sortable), '%fake%' => implode("\n", $fake),
            '%singular%' => strtolower($label(lcfirst(preg_replace('/(?<=[a-z0-9])([A-Z])/', '_$1', $model)))),
        ];
        $written = [];
        $put = function (string $rel, string $content) use ($root, &$vars, &$written) {
            if (file_exists("$root/$rel")) {
                throw new CompileError("make:crud: $rel already exists");
            }
            self::write("$root/$rel", strtr($content, $vars));
            $written[] = $rel;
        };
        // check every target first, so a clash leaves nothing half-written
        $targets = ["app/Models/$model.php", "database/factories/{$model}Factory.php", "app/Controllers/{$model}Controller.php",
            "app/Stores/$store.php", "views/pages/$plural.tpl", "views/pages/{$model}Form.tpl", "tests/{$model}Test.php"];
        foreach ($targets as $rel) {
            if (file_exists("$root/" . str_replace(' ', '', $rel))) {
                throw new CompileError("make:crud: $rel already exists");
            }
        }
        foreach (glob("$root/database/migrations/*_create_{$table}_table.php") ?: [] as $dup) {
            throw new CompileError('make:crud: migration already exists: ' . basename($dup));
        }
        $pages = str_replace(' ', '', $plural);
        $vars['%Pages%'] = $pages;
        $put("database/migrations/{$date}_create_{$table}_table.php", self::CRUD_MIGRATION);
        $put("app/Models/$model.php", self::CRUD_MODEL);
        $put("database/factories/{$model}Factory.php", self::CRUD_FACTORY);
        $put("app/Controllers/{$model}Controller.php", self::CRUD_CONTROLLER);
        if (!is_file("$root/app/Stores/ResourceStore.php")) {
            $put('app/Stores/ResourceStore.php', self::CRUD_RESOURCE_STORE);
        }
        $put("app/Stores/$store.php", self::CRUD_STORE);

        // pages: the list (title + summary of the other fields) and the form (one widget per field)
        $title = $titleField !== null ? "{\$row.$titleField}" : "#{\$row.id}";
        $summary = [];
        $inputs = [];
        $formRules = [];
        $bools = [];
        $nullable = [];
        foreach ($fields as $f => $d) {
            $l = $label($f);
            if ($d['nullable']) {
                $nullable[] = "'$f'";
            }
            if ($d['type'] === 'boolean') {
                $bools[$f] = $l;
                $summary[] = "$l: {\$row['$f'] ? 'yes' : 'no'}";
                $inputs[] = "        {toggle label=\"$l\" bind=\$$f}";
                continue;
            }
            $formRules[] = "$f: '{$ruleOf[$f]}'";
            if ($f !== $titleField && $d['type'] !== 'text') {
                $summary[] = $d['type'] === 'decimal' ? "$l: {\$row.$f|number_format:2}" : "$l: {\$row.$f}";
            }
            $inputs[] = $d['type'] === 'date'
                ? "        {date_picker form=\$f name=$f label=\"$l\"" . ($d['nullable'] ? ' clearable' : '') . ' full}'
                : "        {input form=\$f name=$f label=\"$l\" full}";
        }
        $state = '';
        $assign = '';
        foreach ($bools as $f => $l) {
            $state .= ", \$$f = (bool)(%store%->row(\$id)['$f'] ?? false)";
            $assign .= "    \$data['$f'] = \$$f;\n";
        }
        $sortOptions = "'id' => 'Newest'";
        foreach ($fields as $f => $d) {
            if ($d['type'] !== 'text') {
                $sortOptions .= ", '$f' => '" . $label($f) . "'";
            }
        }
        $vars += [
            '%title%' => $title, '%summary%' => implode(' · ', $summary) ?: 'Created {$row.created_at|ago}',
            '%inputs%' => implode("\n", $inputs), '%formRules%' => implode(', ', $formRules), '%boolState%' => strtr($state, ['%store%' => $storeVar]),
            '%boolAssign%' => $assign, '%nullable%' => implode(', ', $nullable), '%sortOptions%' => $sortOptions,
            '%firstField%' => (string)array_key_first($fields),
        ];
        $put("views/pages/$pages.tpl", self::CRUD_LIST_PAGE);
        $put("views/pages/{$model}Form.tpl", self::CRUD_FORM_PAGE);

        // the test: a valid row from the factory; the required field it leaves out; search on the first searchable field
        $required = null;
        foreach ($fields as $f => $d) {
            if ($required === null && !$d['nullable'] && $d['type'] !== 'boolean') {
                $required = $f;
            }
        }
        $vars += [
            '%required%' => $required ?? '', '%searchField%' => $titleField ?? '',
            '%sortField%' => $titleField ?? (string)array_key_first($fields),
            '%searchValue%' => $titleField !== null && $fields[$titleField]['type'] === 'email' ? 'zebra.unique@example.com' : 'Zebra unique 123',
        ];
        $test = self::CRUD_TEST;
        if ($required === null) {
            $test = (string)preg_replace('/\ntest\(\'validates[\s\S]*?\n\}\);\n/', "\n", $test);
        }
        if ($titleField === null) {
            $test = (string)preg_replace('/\ntest\(\'searches[\s\S]*?\n\}\);\n/', "\n", $test);
        }
        $put("tests/{$model}Test.php", $test);

        // routes: server.php (API) and main.php (pages, store), and the menu of the crud template's home page
        $controller = "App\\Controllers\\{$model}Controller";
        $routes = "\$s->get('/$path', [{$model}Controller::class, 'index']);\n"
            . "\$s->post('/$path', [{$model}Controller::class, 'store']);\n"
            . "\$s->get('/$path/{" . lcfirst($model) . "}', [{$model}Controller::class, 'show']);\n"
            . "\$s->put('/$path/{" . lcfirst($model) . "}', [{$model}Controller::class, 'update']);\n"
            . "\$s->delete('/$path/{" . lcfirst($model) . "}', [{$model}Controller::class, 'destroy']);\n";
        if (is_file("$root/routes/api.php")) {
            // routes/api.php (the /api prefix is added there): GET/POST /path, GET/PUT|PATCH/DELETE /path/{model}
            $resource = "Route::apiResource('$path', {$model}Controller::class);\n";
            if (self::insertCode("$root/routes/api.php", '// phpn make:crud: api routes', $resource, '', $resource, $controller)) {
                $written[] = 'routes/api.php (routes)';
            }
        } elseif (self::insertCode("$root/server.php", '// phpn make:crud: api routes', $routes, '$server->run();',
            "\$server->group('/api', function (Phpn\\Server \$s) {\n" . preg_replace('/^/m', '    ', $routes) . "});\n\n", $controller)) {
            $written[] = 'server.php (routes)';
        }
        $pageRoutes = "\$app->route('/$path', 'pages/$pages');\n"
            . "\$app->route('/$path/new', 'pages/{$model}Form');\n"
            . "\$app->route('/$path/{id}', 'pages/{$model}Form');\n";
        if (is_file("$root/main.php")) {
            self::insertCode("$root/main.php", '// phpn make:crud: providers', "\$app->provide(new $store());\n", '$app->route(',
                "\$app->provide(new $store());\n\n", "App\\Stores\\$store");
            self::insertCode("$root/main.php", '// phpn make:crud: pages', $pageRoutes, '$app->run();', $pageRoutes . "\n", null);
            $written[] = 'main.php (store, pages)';
        }
        $menu = "{card row gap=12 tap={go('/$path')}}\n    {icon name=list color=primary}\n    {text bold grow}$plural{/text}\n"
            . "    {icon name=chevron-right size=18 muted}\n{/card}\n";
        if (is_file("$root/views/pages/Home.tpl") && self::insertCode("$root/views/pages/Home.tpl", '{* phpn make:crud: menu *}', $menu, null, null, null)) {
            $written[] = 'views/pages/Home.tpl (menu)';
        }
        return $written;
    }

    /**
     * Insert $code before the line holding $marker (indented like it); without the marker, insert $fallback before
     * the line holding $before. $use: a class to import after the file's last "use" line. Returns whether it changed.
     */
    private static function insertCode(string $file, string $marker, string $code, ?string $before, ?string $fallback, ?string $use): bool
    {
        $src = (string)file_get_contents($file);
        $at = strpos($src, $marker);
        if ($at !== false) {
            $lineStart = strrpos(substr($src, 0, $at), "\n");
            $lineStart = $lineStart === false ? 0 : $lineStart + 1;
            $indent = substr($src, $lineStart, $at - $lineStart);
            $src = substr($src, 0, $lineStart) . preg_replace('/^(?=.)/m', $indent, $code) . substr($src, $lineStart);
        } elseif ($before === '' && $fallback !== null) {
            $src = rtrim($src, "\n") . "\n" . $fallback; // no marker: append
        } elseif ($before !== null && $fallback !== null && ($at = strpos($src, $before)) !== false) {
            $lineStart = strrpos(substr($src, 0, $at), "\n");
            $lineStart = $lineStart === false ? 0 : $lineStart + 1;
            $src = substr($src, 0, $lineStart) . $fallback . substr($src, $lineStart);
        } else {
            return false;
        }
        if ($use !== null && !str_contains($src, "use $use;") && preg_match_all('/^use [^;]+;$/m', $src, $m, PREG_OFFSET_CAPTURE)) {
            $last = end($m[0]);
            $pos = $last[1] + strlen($last[0]);
            $src = substr($src, 0, $pos) . "\nuse $use;" . substr($src, $pos);
            // keep the imports sorted
            $src = (string)preg_replace_callback('/(?:^use [^;]+;\n)+/m', function ($b) {
                $lines = explode("\n", rtrim($b[0], "\n"));
                sort($lines);
                return implode("\n", $lines) . "\n";
            }, $src, 1);
        }
        file_put_contents($file, $src);
        return true;
    }

    private const CRUD_MIGRATION = <<<'PHP'
        <?php

        use Phpn\Blueprint;
        use Phpn\Migration;
        use Phpn\Schema;
        use Phpn\Web\Db;

        /** phpn make:crud %Model% */
        class %studly% extends Migration
        {
            public function up(Db $db): void
            {
                Schema::create('%table%', function (Blueprint $t) {
                    %migration%
                    $t->timestamps();
                });
            }

            public function down(Db $db): void
            {
                Schema::dropIfExists('%table%');
            }
        }

        PHP;

    private const CRUD_MODEL = <<<'PHP'
        <?php

        namespace App\Models;

        use Phpn\Model;

        /** table %table% (phpn make:crud): %Model%::all(), %Model%::find($id), %Model%::create([...]), $row->update([...]) */
        class %Model% extends Model
        {
            /** checked by create() / update() / save(): invalid -> 422 with an error per field */
            const RULES = [
                %rules%,
            ];
            /** what create($data) / update($data) take from request data */
            const FILLABLE = [%fillable%];
            /** columns the list searches (q=, LIKE) and may sort by (sort=) */
            const SEARCH = [%search%];
            const SORTABLE = [%sortable%];

        %props%
            public ?int $created_at = null;
            public ?int $updated_at = null;
        }

        PHP;

    private const CRUD_FACTORY = <<<'PHP'
        <?php

        namespace Database\Factories;

        use Phpn\Factory;

        /** %Model%::factory()->count(10)->create();  %Model%::factory()->raw() — the attributes only */
        class %Model%Factory extends Factory
        {
            public function definition(): array
            {
                return [
        %fake%
                ];
            }
        }

        PHP;

    private const CRUD_CONTROLLER = <<<'PHP'
        <?php

        namespace App\Controllers;

        use App\Models\%Model%;
        use Phpn\Http\HttpError;
        use Phpn\Http\Request;
        use Phpn\Paginator;

        /**
         * JSON API of %table% (phpn make:crud): validation comes from %Model%::RULES (422), a missing row is 404.
         *   GET    /api/%path%?q=text&sort=column&dir=asc|desc&page=1&per=10
         *   POST   /api/%path%            GET | PUT | DELETE /api/%path%/{id}
         */
        class %Model%Controller
        {
            public function index(string $q = '', string $sort = 'id', string $dir = 'desc', int $page = 1, int $per = 10): Paginator
            {
                $query = %Model%::query();
                $q = trim($q);
                if ($q !== '') {
                    $ids = [];
                    foreach (%Model%::SEARCH as $col) {
                        $ids = array_merge($ids, %Model%::query()->search($col, $q)->pluck('id'));
                    }
                    $query = $query->whereIn('id', array_values(array_unique($ids)));
                }
                $sort = in_array($sort, %Model%::SORTABLE, true) ? $sort : 'id';
                return $query->orderBy($sort, $dir === 'asc' ? 'asc' : 'desc')->paginate($page, max(1, min(100, $per)));
            }

            public function show(%Model% %var%): %Model%
            {
                return %var%;
            }

            public function store(Request $r): %Model%
            {
                return %Model%::create(self::input($r));
            }

            // PUT sends every field (as the app's form does)
            public function update(%Model% %var%, Request $r): %Model%
            {
                return %var%->update(self::input($r));
            }

            public function destroy(%Model% %var%): bool
            {
                %var%->delete();
                return true;
            }

            /** the request checked against %Model%::RULES and cast ("12.5" -> 12.5), or 422 with an error per field */
            private static function input(Request $r): array
            {
                $all = $r->all();
                [$data, $errors] = validate_rules($all, %Model%::RULES);
                if ($errors) {
                    throw HttpError::validation($errors);
                }
                foreach (%Model%::RULES as $field => $rules) {
                    if (str_starts_with($rules, 'nullable') && array_key_exists($field, $all) && !array_key_exists($field, $data)) {
                        $data[$field] = null; // sent empty: cleared
                    }
                }
                return $data;
            }
        }

        PHP;

    private const CRUD_RESOURCE_STORE = <<<'PHP'
        <?php

        namespace App\Stores;

        use Phpn\Net\Client;
        use Phpn\Net\FetchError;
        use Phpn\Store;
        use Phpn\View\Form;

        /**
         * Base of the stores phpn make:crud writes: one resource of the server's JSON API, rows as the API returns them.
         *   GET /api/<path>?q=&sort=&dir=&page=   POST /api/<path>   PUT | DELETE /api/<path>/{id}
         */
        abstract class ResourceStore extends Store
        {
            /** the API server of every resource ('' — API_SERVER, otherwise http://127.0.0.1:8080) */
            public static string $server = '';
            public string $path = '';
            /** @var list<array> the rows of this page */
            public array $rows = [];
            public int $page = 1;
            public int $lastPage = 1;
            public int $total = 0;
            public string $q = '';
            public string $sort = 'id';
            public string $dir = 'desc';
            public bool $loading = false;
            public bool $loaded = false;
            public string $error = '';

            public function __construct(string $path)
            {
                $this->path = $path;
            }

            public static function server(): string
            {
                return ResourceStore::$server !== '' ? ResourceStore::$server : (getenv('API_SERVER') ?: 'http://127.0.0.1:8080');
            }

            public function api(): Client
            {
                return http(ResourceStore::server());
            }

            /** the first load, when a page shows the list: {$ready = $products->ensure()} */
            public function ensure(): bool
            {
                if (!$this->loaded) {
                    $this->loaded = true;
                    $this->load(1);
                }
                return true;
            }

            /** a page of rows (0: the current one) with the current search and order */
            public function load(int $page = 0): void
            {
                $this->loading = true;
                $query = ['q' => $this->q, 'sort' => $this->sort, 'dir' => $this->dir, 'page' => $page > 0 ? $page : $this->page];
                $this->api()->async()->get('/api/' . $this->path, $query)
                    ->then(function (array $p) {
                        $this->rows = $p['data'];
                        $this->page = $p['page'];
                        $this->lastPage = $p['lastPage'];
                        $this->total = $p['total'];
                        $this->error = '';
                    })
                    ->catch(function (FetchError $e) {
                        $this->error = $e->offline() ? 'Cannot reach ' . ResourceStore::server() . ' — start the server: phpn run server.php' : $e->getMessage();
                    })
                    ->finally(fn () => $this->loading = false);
            }

            public function search(string $q): void
            {
                $this->q = trim($q);
                $this->load(1);
            }

            /** sort by a column; the same column again flips the direction */
            public function sortBy(string $col): void
            {
                if ($this->sort === $col) {
                    $this->dir = $this->dir === 'asc' ? 'desc' : 'asc';
                } else {
                    $this->sort = $col;
                    $this->dir = $col === 'id' ? 'desc' : 'asc';
                }
                $this->load(1);
            }

            /** a row of the loaded page ([] when it is not there) */
            public function row(int $id): array
            {
                foreach ($this->rows as $r) {
                    if ($r['id'] === $id) {
                        return $r;
                    }
                }
                return [];
            }

            /** create ($id 0) or update; the server's 422 errors are shown on the form, success goes back to the list */
            public function save(int $id, array $data, Form $form): void
            {
                $api = $this->api()->async();
                $pending = $id > 0 ? $api->put("/api/{$this->path}/$id", $data) : $api->post("/api/{$this->path}", $data);
                $pending
                    ->then(function ($row) use ($id) {
                        toast($id > 0 ? 'Saved' : 'Created');
                        $this->load();
                        back();
                    })
                    ->catch(function (FetchError $e) use ($form) {
                        if ($e->status === 422) {
                            $form->serverErrors($e->fields());
                        } else {
                            toast($e->getMessage());
                        }
                    });
            }

            /** delete; $leave: go back afterwards (from the form page) */
            public function remove(int $id, bool $leave = false): void
            {
                $this->api()->async()->delete("/api/{$this->path}/$id")
                    ->then(function ($r) use ($leave) {
                        toast('Deleted');
                        $this->load();
                        if ($leave) {
                            back();
                        }
                    })
                    ->catch(fn (FetchError $e) => toast($e->getMessage()));
            }
        }

        PHP;

    private const CRUD_STORE = <<<'PHP'
        <?php

        namespace App\Stores;

        /** %table% from the API (phpn make:crud): main.php provides it, the %Pages% and %Model%Form pages use it */
        class %Store% extends ResourceStore
        {
            public function __construct()
            {
                parent::__construct('%path%');
            }
        }

        PHP;

    private const CRUD_LIST_PAGE = <<<'TPL'
        {* phpn make:crud %Model%: search, sort, pages of rows; tap a row to edit it *}
        {use %Store% as %store%}
        {state $q = '', $sorting = false, $confirm = false, $confirmId = 0}

        {$ready = %store%->ensure()}
        {scaffold}
            {appbar title="%Plural%" back}
                {icon_button icon=plus click={go('/%path%/new')}}
            {/appbar}
            {body gap=10 refresh=reloadRows}
                {row gap=8}
                    {input bind=$q hint="Search" grow enter=search}
                    {icon_button icon="search" click=search}
                    {icon_button icon=menu click={$sorting = true}}
                {/row}
                {text size=13 muted}{%store%->total} total{if %store%->q} matching “{%store%->q}”{/if} · sorted by {sortName()} {%store%->dir === 'asc' ? '↑' : '↓'}{/text}
                {if %store%->error}
                    {card gap=8}
                        {text wrap color=danger}{%store%->error}{/text}
                        {button small click={%store%->load()}}Retry{/button}
                    {/card}
                {/if}
                {foreach %store%->rows as $row}
                    {card row gap=10 tap={go('/%path%/' . $row['id'])}}
                        {column grow gap=4}
                            {text bold}%title%{/text}
                            {text size=13 muted wrap}%summary%{/text}
                        {/column}
                        {icon_button icon=trash ghost size=36 click={$confirmId = $row['id']; $confirm = true}}
                    {/card}
                {foreachelse}
                    {if %store%->loading}
                        {center}{spinner}{/center}
                    {elseif !%store%->error}
                        {empty_state icon=list title="Nothing here yet" subtitle="Tap + to add the first one"}
                    {/if}
                {/foreach}
                {row gap=8}
                    {button small disabled=(%store%->page <= 1) click={%store%->load(%store%->page - 1)}}Previous{/button}
                    {spacer}
                    {text size=13 muted}Page {%store%->page} of {%store%->lastPage}{/text}
                    {spacer}
                    {button small disabled=(%store%->page >= %store%->lastPage) click={%store%->load(%store%->page + 1)}}Next{/button}
                {/row}
            {/body}

            {sheet bind=$sorting title="Sort by"}
                {foreach sortOptions() as $col => $name}
                    {button full click={%store%->sortBy($col); $sorting = false}}{$name}{if %store%->sort === $col} {%store%->dir === 'asc' ? '↑' : '↓'}{/if}{/button}
                {/foreach}
            {/sheet}

            {dialog bind=$confirm title="Delete this %singular%?"}
                {text muted}This cannot be undone.{/text}
                {row gap=8}
                    {spacer}
                    {button ghost click={$confirm = false}}Cancel{/button}
                    {button danger click={$confirm = false; %store%->remove($confirmId)}}Delete{/button}
                {/row}
            {/dialog}
        {/scaffold}

        {script}
        function sortOptions(): array
        {
            return [%sortOptions%];
        }

        function sortName(): string
        {
            return sortOptions()[%store%->sort] ?? %store%->sort;
        }

        function search(): void
        {
            %store%->search($q);
        }

        function reloadRows(): void
        {
            %store%->load();
        }
        {/script}

        TPL;

    private const CRUD_FORM_PAGE = <<<'TPL'
        {* phpn make:crud %Model%: new (/%path%/new) or edit (/%path%/{id}); rules as in %Model%::RULES, the server checks them too *}
        {props int $id = 0}
        {use %Store% as %store%}
        {state $f = form(%formRules%)->fill(%store%->row($id)), $confirm = false%boolState%}

        {scaffold}
            {appbar title=($id > 0 ? 'Edit %singular%' : 'New %singular%') back}
            {body gap=12}
        %inputs%
                {button primary full icon=check click={$f->submit(save)}}Save{/button}
                {if $id > 0}
                    {button danger full icon=trash click={$confirm = true}}Delete{/button}
                {/if}
            {/body}

            {dialog bind=$confirm title="Delete this %singular%?"}
                {text muted}This cannot be undone.{/text}
                {row gap=8}
                    {spacer}
                    {button ghost click={$confirm = false}}Cancel{/button}
                    {button danger click={$confirm = false; %store%->remove($id, true)}}Delete{/button}
                {/row}
            {/dialog}
        {/scaffold}

        {script}
        function save(array $data): bool
        {
        %boolAssign%    foreach ([%nullable%] as $k) {
                if (($data[$k] ?? '') === '') {
                    $data[$k] = null;
                }
            }
            %store%->save($id, $data, $f);
            return false; // the store goes back to the list once the server accepted it
        }
        {/script}

        TPL;

    private const CRUD_TEST = <<<'PHP'
        <?php
        // phpn test — the %table% API (phpn make:crud %Model%); server.php runs in-process with a fresh database

        use App\Models\%Model%;

        require __DIR__ . '/../server.php';

        test('creates a %singular% from valid data', function () {
            fake()->seed(1);
            expect(post('/api/%path%', %Model%::factory()->raw()))->toHaveStatus(201)->toHaveJson(['id' => 1]);
            expect(%Model%::count())->toBe(1);
        });

        test('validates the input', function () {
            $data = %Model%::factory()->raw();
            unset($data['%required%']);
            expect(post('/api/%path%', $data))->toHaveStatus(422)->toHaveJson(['errors' => ['%required%' => '%required% is required']]);
        });

        test('lists with pagination and sorting', function () {
            %Model%::factory()->count(14)->create();
            expect(get('/api/%path%?per=10'))->toHaveStatus(200)->toHaveJson(['total' => 15, 'lastPage' => 2, 'perPage' => 10]);
            expect(json_decode(get('/api/%path%?per=10&page=2')->body, true)['data'])->toHaveCount(5);
            $values = array_column(json_decode(get('/api/%path%?sort=%sortField%&dir=asc&per=100')->body, true)['data'], '%sortField%');
            $sorted = $values;
            usort($sorted, fn ($a, $b) => $a <=> $b);
            expect($values)->toBe($sorted);
            expect(json_decode(get('/api/%path%?sort=nope')->body, true)['data'][0]['id'])->toBe(15);
        });

        test('searches', function () {
            $one = %Model%::factory()->create(['%searchField%' => '%searchValue%']);
            $found = json_decode(get('/api/%path%?q=zebra')->body, true);
            expect($found['total'])->toBe(1);
            expect($found['data'][0]['id'])->toBe($one->id);
        });

        test('shows, updates and deletes', function () {
            $row = %Model%::factory()->create();
            expect(get("/api/%path%/{$row->id}"))->toHaveStatus(200)->toHaveJson(['id' => $row->id]);
            $new = %Model%::factory()->raw();
            expect(put("/api/%path%/{$row->id}", $new))->toHaveStatus(200)->toHaveJson(['id' => $row->id, '%firstField%' => $new['%firstField%']]);
            expect(delete("/api/%path%/{$row->id}"))->toHaveStatus(204);
            expect(get("/api/%path%/{$row->id}"))->toHaveStatus(404);
            expect(delete('/api/%path%/999999'))->toHaveStatus(404);
        });

        PHP;

    /** class -> table name, as Phpn\Model::table() does it: Task -> tasks, OrderItem -> order_items */
    private static function table(string $class): string
    {
        $snake = strtolower((string)preg_replace('/(?<=[a-z0-9])([A-Z])/', '_$1', $class));
        return match (true) {
            str_ends_with($snake, 'y') && !preg_match('/[aeiou]y$/', $snake) => substr($snake, 0, -1) . 'ies',
            (bool)preg_match('/(s|x|z|ch|sh)$/', $snake) => $snake . 'es',
            default => $snake . 's',
        };
    }

    private static function write(string $path, string $content): void
    {
        @mkdir(dirname($path), 0777, true);
        file_put_contents($path, $content);
    }
}
