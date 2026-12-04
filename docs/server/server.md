# Server (server.php)

Server — oddiy PHP: `server.php` marshrutlarni kontrollerlarga ulaydi, kontrollerlar `app/Controllers` da.

```php
<?php

use App\Controllers\SahifaController;
use App\Controllers\VazifaController;
use App\Http\Auth;
use Phpn\Server;
use Phpn\Web\Cors;
use Phpn\Web\Log;

$server = new Server(port: 8080, db: 'vazifalar.db', workers: 4);
$server->middleware(Cors::class, Log::class);

$server->group('/api', function (Server $s) {
    $s->get('/vazifalar', [VazifaController::class, 'index']);
    $s->post('/vazifalar', [VazifaController::class, 'store']);
    $s->get('/vazifalar/{id}', [VazifaController::class, 'show']);
    $s->patch('/vazifalar/{id}', [VazifaController::class, 'toggle']);
    $s->delete('/vazifalar/{id}', [VazifaController::class, 'destroy']);
}, middleware: [Auth::class]);

$server->ws('/jonli');                                     // broadcast() uchun
$server->every(60, fn () => db()->vazifa->where('tayyor', true)->delete());
$server->get('/', [SahifaController::class, 'bosh']);      // HTML

$server->run();
```

```bash
phpn run server.php          # PORT muhit o'zgaruvchisi port'ni almashtiradi
phpn build server.php        # -> loyiha-server (UI kodi va X11 kirmaydi)
```

## `new Server(...)`

| Parametr | Standart | Ma'nosi |
|---|---|---|
| `port` | 8080 | `PORT` muhit o'zgaruvchisi ustun |
| `host` | `0.0.0.0` | |
| `db` | — | `db()` uchun SQLite fayli yoki DSN (`pgsql:…`, `mysql:…`) |
| `workers` | 1 | jarayonlar soni (`SO_REUSEPORT`, yiqilgani qayta ishga tushadi) |
| `max` | — | shuncha so'rovdan keyin to'xtash |
| `log` | true | so'rovlar logi |

## Metodlar

| Metod | Ma'nosi |
|---|---|
| `get\|post\|put\|patch\|delete('/yol/{id}', $handler)` | marshrut; `$handler` — `[Klass::class, 'metod']` yoki closure |
| `group('/prefiks', fn (Server $s) => …, middleware: [...])` | guruh |
| `middleware(Cors::class, Auth::class)` | global oraliq qatlam |
| `ws('/yol', $onMessage, $onOpen, $onClose)` | WebSocket; handler'siz ham bo'ladi (faqat `broadcast` uchun) |
| `every(60, fn () => …)` | taymer (soniya) |
| `run()` | tinglash (testda `Site::$testing = true` bo'lsa — yo'q) |

## Kontroller

Parametrlar **nomi bo'yicha** keladi: `{id}` — yo'ldan, qolgani query yoki JSON tanadan, `array $data` — butun tana,
`Request $r` — so'rovning o'zi. Turlar (`int`, `float`, `bool`) avtomatik o'giriladi.

```php
<?php

namespace App\Controllers;

use Phpn\Http\Request;

class VazifaController
{
    // GET /api/vazifalar?sahifa=2&q=non
    public function index(int $sahifa = 1, string $q = ''): array
    {
        return db()->vazifa->search('matn', $q)->page($sahifa)->all();
    }

    // POST /api/vazifalar {"matn": "..."} -> 201
    public function store(Request $r): array
    {
        return db()->vazifa->create($r->validate(matn: 'required|max:200'));
    }

    public function show(int $id): ?array
    {
        return db()->vazifa->find($id);       // null -> 404
    }

    public function destroy(int $id): bool
    {
        db()->vazifa->delete($id) || abort(404);
        return true;                          // -> 204
    }
}
```

| Qaytgan qiymat | Javob |
|---|---|
| massiv / obyekt | 200 JSON (`POST` → 201) |
| `null` | 404 |
| `true` | 204 |
| satr | 200 HTML/matn |
| `view('web/Bosh', [...])`, `Response` | o'zi |
| `validate` xatosi | 422 `{"xato": …, "maydonlar": {…}}` |
| `abort(403, 'matn')` | 403 |

Kontroller klassi va parametrlari kompilyatsiya vaqtida tekshiriladi: metod topilmasa — yig'ishda xato.

## Middleware

```php
<?php

namespace App\Http;

use Phpn\Http\Request;

class Auth
{
    public static function handle(Request $r, callable $next): mixed
    {
        if (bearer($r) !== getenv('API_TOKEN')) {
            abort(401);
        }
        return $next($r);
    }
}
```

Tayyorlari: `Phpn\Web\Cors`, `Phpn\Web\Log`. `bearer($r)` — `Authorization: Bearer` qiymati.

## HTML shablonlar

Kontroller `view()` qaytaradi:

```php
public function bosh(): Response
{
    return view('web/Bosh', ['vazifalar' => db()->vazifa->latest()->all()]);
}
```

```smarty
{* views/web/Layout.tpl *}
<html><body><main>{block content}{/block}</main></body></html>

{* views/web/Bosh.tpl *}
{extends "web/Layout"}
{block content}
  {foreach $vazifalar as $v}
    <li>{$v@iteration}. {$v.matn|truncate:60} — {$v.yaratilgan|ago}</li>
  {foreachelse}
    <li>Bo'sh</li>
  {/foreach}
{/block}
```

Chiqish avtomatik escape qilinadi; xom HTML: `{$html nofilter}`. `{include "web/x" a=1}`, `{literal}…{/literal}`.

![Server](../screenshots/vazifalar-server.png)

## Tarmoqsiz test

```php
<?php
// tests/ApiTest.php — phpn run tests/ApiTest.php
use Phpn\Web\Site;

Site::$testing = true;
require __DIR__ . '/../server.php';

$r = Site::request('POST', '/api/vazifalar', ['matn' => 'Non olish']);
echo $r->status, ' ', $r->body, "\n";
```

Quyi darajadagi API (marshrutlar closure bilan, `Request`/`Response`): [HTTP server](http-server.md).
