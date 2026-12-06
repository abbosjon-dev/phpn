# HTTP server (PHP API)

`Phpn\Server` ([server.php](server.md)) is built on this API. It can also be used directly, with closures instead of controllers.

```php
use Phpn\Http\{Server, Request, WebSocket};

$app = new Server();
$app->get('/api/hello/{name}', fn (Request $r) => ['hello' => $r->params['name']]);
$app->ws('/chat', onMessage: fn (WebSocket $ws, string $m) => $app->broadcast('/chat', $m));
$app->every(30, fn () => $app->broadcast('/chat', 'ping'));
$app->listen('0.0.0.0', 8080, workers: 4);
```

| Feature | Note |
|---|---|
| Event loop | `stream_select`: keep-alive, many concurrent connections |
| Routes | `get/post/put/patch/delete`, `{param}`, `use()` middleware |
| WebSocket | RFC 6455, `broadcast()`, `open/message/close` |
| Timers | `every(sec, fn)` |
| Multi-process | `workers: N` — `SO_REUSEPORT`; a crashed worker is restarted |
| `Request` | `method`, `path`, `params`, `query`, `headers`, `body`, `json()`, `validate()` |

`broadcast()` reaches only clients of the same worker process ([Broadcasting](broadcasting.md) events reach every worker). Windows has no `fork` — single process.

Examples: `examples/task_api.php` (REST + SQLite + HTML), `examples/chat.php` (WebSocket chat).
