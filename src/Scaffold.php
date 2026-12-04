<?php

declare(strict_types=1);

namespace Phpn;

/**
 * Loyiha generatorlari:
 *   phpn new <nom>                yangi loyiha (main.php, server.php, app/, views/, lang/)
 *   phpn make:page <Nom>          views/pages/Nom.tpl
 *   phpn make:component <Nom>     views/components/Nom.tpl
 *   phpn make:view <Nom>          views/web/Nom.tpl (HTML)
 *   phpn make:store <Nom>         app/Stores/Nom.php
 *   phpn make:controller <Nom>    app/Controllers/Nom.php
 *   phpn make:model <Nom>         app/Models/Nom.php
 */
final class Scaffold
{
    /** @return list<string> yaratilgan fayllar */
    public static function project(string $dir): array
    {
        if (file_exists($dir) && (scandir($dir) ?: []) !== ['.', '..']) {
            throw new CompileError("$dir allaqachon mavjud va bo'sh emas");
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
                // Ilova: phpn run main.php  |  phpn dev  |  phpn apk main.php

                use App\Stores\HisobStore;
                use Phpn\App;

                \$app = new App(
                    title: '$title',
                    width: 420,
                    height: 760,
                    theme: Theme(primary: '#4F46E5', radius: 12),
                );

                \$app->provide(new HisobStore());

                \$app->route('/', 'pages/Bosh');
                \$app->route('/haqida/{nom}', 'pages/Haqida');

                \$app->run();

                PHP,
            'server.php' => <<<'PHP'
                <?php
                // Server: phpn run server.php  ->  http://localhost:8080

                use App\Controllers\SalomController;
                use Phpn\Server;
                use Phpn\Web\Cors;

                $server = new Server(port: 8080, db: 'app.db');
                $server->middleware(Cors::class);

                $server->group('/api', function (Server $s) {
                    $s->get('/salom/{ism}', [SalomController::class, 'salom']);
                });

                $server->get('/', [SalomController::class, 'sahifa']);

                $server->run();

                PHP,
            'app/Stores/HisobStore.php' => <<<'PHP'
                <?php

                namespace App\Stores;

                use Phpn\Store;

                /** Ilova holati: sahifalarda {use HisobStore as $hisob} */
                class HisobStore extends Store
                {
                    public int $n = 0;

                    public function oshir(int $qadam = 1): void
                    {
                        $this->n += $qadam;
                    }

                    public function nol(): void
                    {
                        $this->n = 0;
                        toast(t('nollandi'));
                    }
                }

                PHP,
            'app/Controllers/SalomController.php' => <<<'PHP'
                <?php

                namespace App\Controllers;

                use Phpn\Http\Response;

                /** Parametrlar nomi bo'yicha keladi: {ism} — yo'ldan, qolganlari — query yoki JSON tanadan */
                class SalomController
                {
                    // GET /api/salom/Ali?til=en -> {"xabar": "Hello, Ali!"}
                    public function salom(string $ism, string $til = 'uz'): array
                    {
                        return ['xabar' => $til === 'en' ? "Hello, $ism!" : "Salom, $ism!"];
                    }

                    // GET / -> views/web/Bosh.tpl
                    public function sahifa(): Response
                    {
                        return view('web/Bosh', ['sarlavha' => 'phpn server', 'vaqt' => date('H:i')]);
                    }
                }

                PHP,
            'views/pages/Bosh.tpl' => <<<'TPL'
                {use HisobStore as $hisob}
                {state $ism = ''}

                {scaffold}
                    {appbar title=t('ilova')}
                    {body gap=12}
                        {Karta sarlavha=t('hisob')}
                            {row}
                                {title}{$hisob->n}{/title}
                                {spacer}
                                {button click={$hisob->nol()}}{'nol'|t}{/button}
                                {button primary click={$hisob->oshir()}}+1{/button}
                            {/row}
                        {/Karta}
                        {input bind=$ism hint=t('ism') enter=salomlash}
                        {button full icon=info click=salomlash}{'ochish'|t}{/button}
                    {/body}
                {/scaffold}

                {script}
                function salomlash(): void
                {
                    go('/haqida/' . rawurlencode($ism !== '' ? $ism : 'mehmon'));
                }
                {/script}

                TPL,
            'views/pages/Haqida.tpl' => <<<'TPL'
                {props string $nom}

                {scaffold}
                    {appbar title=t('haqida') back}
                    {body}
                        {center}
                            {title}{t('salom', ism: $nom)}{/title}
                        {/center}
                    {/body}
                {/scaffold}

                TPL,
            'views/components/Karta.tpl' => <<<'TPL'
                {props string $sarlavha}

                {card gap=8}
                    {text size=13 muted bold}{$sarlavha}{/text}
                    {slot}
                {/card}

                TPL,
            'views/web/Bosh.tpl' => <<<'TPL'
                <!doctype html>
                <html lang="uz">
                <head><meta charset="utf-8"><title>{$sarlavha}</title></head>
                <body>
                  <h1>{$sarlavha}</h1>
                  <p>Server vaqti: {$vaqt}. API: <a href="/api/salom/Ali">/api/salom/Ali</a></p>
                </body>
                </html>

                TPL,
            'lang/uz.json' => json_encode([
                'ilova' => $title, 'hisob' => 'Hisoblagich', 'nol' => 'Nol', 'nollandi' => 'Nolga tushirildi',
                'ism' => 'Ismingiz', 'ochish' => 'Ochish', 'haqida' => 'Haqida', 'salom' => 'Salom, {ism}!',
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) . "\n",
            'lang/en.json' => json_encode([
                'ilova' => $title, 'hisob' => 'Counter', 'nol' => 'Reset', 'nollandi' => 'Reset to zero',
                'ism' => 'Your name', 'ochish' => 'Open', 'haqida' => 'About', 'salom' => 'Hello, {ism}!',
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) . "\n",
            'README.md' => <<<MD
                # $title

                ```bash
                phpn run main.php      # ilova (desktop)
                phpn dev               # hot reload
                phpn apk main.php      # Android
                phpn run server.php    # server: http://localhost:8080
                ```

                | Papka | Nima |
                |---|---|
                | `main.php` | ilova: App, store'lar, marshrutlar |
                | `server.php` | server: marshrutlar -> kontrollerlar |
                | `app/` | PHP klasslar (`App\\` namespace): Models, Stores, Controllers |
                | `views/pages`, `views/components` | UI shablonlar (.tpl) |
                | `views/web` | HTML shablonlar (server) |
                | `lang/` | tarjimalar |

                MD,
        ];
        $out = [];
        foreach ($files as $rel => $content) {
            self::write("$dir/$rel", $content);
            $out[] = "$dir/$rel";
        }
        return $out;
    }

    /** make:* — loyiha ildizida (phpn.json) fayl yaratish */
    public static function make(string $kind, string $name, string $root): string
    {
        if (!preg_match('/^[A-Z][A-Za-z0-9_]*(\/[A-Z][A-Za-z0-9_]*)*$/', $name)) {
            throw new CompileError("nom PascalCase bo'lishi kerak: $name (masalan, VazifaKarta)");
        }
        $short = basename($name);
        $sub = str_contains($name, '/') ? '\\' . str_replace('/', '\\', dirname($name)) : '';
        [$rel, $content] = match ($kind) {
            'page' => ["views/pages/$name.tpl", <<<TPL
                {state \$n = 0}

                {scaffold}
                    {appbar title="$short" back}
                    {body}
                        {text}$short sahifasi: {\$n}{/text}
                        {button primary click=oshir}+1{/button}
                    {/body}
                {/scaffold}

                {script}
                function oshir(): void
                {
                    \$n++;
                }
                {/script}

                TPL],
            'component' => ["views/components/$name.tpl", <<<TPL
                {props string \$sarlavha = '$short'}

                {card}
                    {text bold}{\$sarlavha}{/text}
                    {slot}
                {/card}

                TPL],
            'view' => ["views/web/$name.tpl", <<<TPL
                <!doctype html>
                <html lang="uz">
                <head><meta charset="utf-8"><title>{\$sarlavha|default:'$short'}</title></head>
                <body>
                  <h1>{\$sarlavha|default:'$short'}</h1>
                </body>
                </html>

                TPL],
            'store' => ["app/Stores/$name.php", <<<PHP
                <?php

                namespace App\\Stores$sub;

                use Phpn\\Store;

                /** main.php: \$app->provide(new $short());  shablonda: {use $short as \$s} */
                class $short extends Store
                {
                    public array \$items = [];

                    public function qosh(string \$item): void
                    {
                        \$this->items[] = \$item;
                    }
                }

                PHP],
            'controller' => ["app/Controllers/$name.php", <<<PHP
                <?php

                namespace App\\Controllers$sub;

                use Phpn\\Http\\Request;

                /** server.php: \$server->get('/yol', [$short::class, 'index']); */
                class $short
                {
                    public function index(int \$sahifa = 1): array
                    {
                        return ['sahifa' => \$sahifa];
                    }

                    public function store(Request \$r): array
                    {
                        return \$r->validate(nom: 'required|max:100');
                    }
                }

                PHP],
            'model' => ["app/Models/$name.php", <<<PHP
                <?php

                namespace App\\Models$sub;

                class $short
                {
                    public function __construct(
                        public int \$id,
                        public string \$nom,
                    ) {
                    }

                    public static function from(array \$r): $short
                    {
                        return new $short(\$r['id'], \$r['nom']);
                    }
                }

                PHP],
            default => throw new CompileError("make:$kind — noma'lum (page, component, view, store, controller, model)"),
        };
        $path = "$root/$rel";
        if (file_exists($path)) {
            throw new CompileError("$rel allaqachon mavjud");
        }
        self::write($path, $content);
        return $rel;
    }

    private static function write(string $path, string $content): void
    {
        @mkdir(dirname($path), 0777, true);
        file_put_contents($path, $content);
    }
}
