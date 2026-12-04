<?php

declare(strict_types=1);

namespace Phpn;

/**
 * Project generators:
 *   phpn new <name>               new project (main.php, server.php, app/, views/, lang/)
 *   phpn make:page <Name>         views/pages/Name.tpl
 *   phpn make:component <Name>    views/components/Name.tpl
 *   phpn make:view <Name>         views/web/Name.tpl (HTML)
 *   phpn make:store <Name>        app/Stores/Name.php
 *   phpn make:controller <Name>   app/Controllers/Name.php
 *   phpn make:model <Name>        app/Models/Name.php
 *   phpn make:request <Name>      app/Http/Requests/Name.php
 *   phpn make:migration <name>    database/migrations/<date>_<name>.php
 *   phpn make:factory <Name>      database/factories/NameFactory.php
 *   phpn make:seeder <Name>       database/seeders/NameSeeder.php
 */
final class Scaffold
{
    /** @return list<string> created files */
    public static function project(string $dir): array
    {
        if (file_exists($dir) && (scandir($dir) ?: []) !== ['.', '..']) {
            throw new CompileError("$dir already exists and is not empty");
        }
        $name = basename($dir);
        $title = ucfirst(str_replace(['-', '_'], ' ', $name));
        $files = [
            'phpn.json' => json_encode([
                'name' => 'app/' . strtolower($name),
                'description' => $title,
                'autoload' => ['psr-4' => ['App\\' => 'app/']],
                'require' => new \stdClass(),
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n",
            '.gitignore' => "/build/\n/vendor/\n*.db\n*.apk\n*.aab\n",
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

                use App\Controllers\HelloController;
                use Phpn\Server;
                use Phpn\Web\Cors;

                $server = new Server(port: 8080, db: 'app.db');
                $server->middleware(Cors::class);

                $server->group('/api', function (Server $s) {
                    $s->get('/hello/{name}', [HelloController::class, 'hello']);
                });

                $server->get('/', [HelloController::class, 'page']);

                $server->run();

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
                        return view('web/Home', ['title' => 'phpn server', 'time' => date('H:i')]);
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
                  <p>Server time: {$time}. API: <a href="/api/hello/Ali">/api/hello/Ali</a></p>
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
                ```

                | Path | What |
                |---|---|
                | `main.php` | app: App, stores, routes |
                | `server.php` | server: routes -> controllers |
                | `app/` | PHP classes (`App\\` namespace): Models, Stores, Controllers |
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
            self::write("$dir/$rel", $content);
            $out[] = "$dir/$rel";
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
            [$migUp, $migDown] = str_starts_with($name, 'create_') || !preg_match('/^add_(\w+?)_to_/', $name, $mc)
                ? [$blueprint('create', ['$t->id();', "\$t->string('name');", '$t->timestamps();']), "Schema::dropIfExists('$migTable');"]
                : [$blueprint('table', ["\$t->string('{$mc[1]}')->nullable();"]), $blueprint('table', ["\$t->dropColumn('{$mc[1]}');"])];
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

                /** server.php: \$server->get('/path', [$short::class, 'index']); */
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
                    public string \$name = '';
                    public ?int \$created_at = null;
                    public ?int \$updated_at = null;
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
            default => throw new CompileError("make:$kind — unknown (page, component, view, store, controller, model, request, migration, factory, seeder)"),
        };
        $path = "$root/$rel";
        if (file_exists($path)) {
            throw new CompileError("$rel already exists");
        }
        self::write($path, $content);
        return $rel;
    }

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
