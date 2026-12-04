# HTTP server (PHP API)

`Phpn\Server` ([server.php](server.md)) shu API ustiga qurilgan. Kontrollersiz, closure'lar bilan to'g'ridan-to'g'ri ham ishlatsa bo'ladi.

```php
use Phpn\Http\{Server, Request, WebSocket};

$app = new Server();
$app->get('/api/salom/{ism}', fn (Request $r) => ['salom' => $r->params['ism']]);
$app->ws('/chat', onMessage: fn (WebSocket $ws, string $m) => $app->broadcast('/chat', $m));
$app->every(30, fn () => $app->broadcast('/chat', 'ping'));
$app->listen('0.0.0.0', 8080, workers: 4);
```

| Imkoniyat | Izoh |
|---|---|
| Event loop | `stream_select`: keep-alive, ko'p ulanish bir vaqtda |
| Marshrutlar | `get/post/put/patch/delete`, `{param}`, `use()` middleware |
| WebSocket | RFC 6455, `broadcast()`, `open/message/close` |
| Taymerlar | `every(sec, fn)` |
| Ko'p jarayon | `workers: N` — `SO_REUSEPORT`, yiqilgan worker qayta ishga tushadi |
| `Request` | `method`, `path`, `params`, `query`, `headers`, `body`, `json()`, `validate()` |

`broadcast()` faqat o'sha worker jarayonidagi mijozlarga yetadi. Windows'da `fork` yo'q — bitta jarayon.

Misollar: `examples/vazifa_api.php` (REST + SQLite + HTML), `examples/chat.php` (WebSocket chat).
