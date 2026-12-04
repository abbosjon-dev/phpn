# HTTP client

```php
$api = http('https://api.example.com')->withToken($token);

$list = $api->get('/tasks', ['page' => 2]);              // GET ?page=2 → array (JSON)
$t    = $api->post('/tasks', ['title' => 'Buy bread']);   // JSON body
$api->patch("/tasks/$id", ['done' => true]);
$api->delete("/tasks/$id");
```

`http($base)` returns one shared client per base URL. A JSON response is decoded into an array; anything else is returned as a string.

## API

| Method | Purpose |
|---|---|
| `get(path, query = [], cache: false)` | GET |
| `post/put/patch(path, data, queue: false)` | write; `queue` → [Offline queue](queue.md) |
| `delete(path, queue: false)` | DELETE |
| `request(method, path, data)` | raw `Reply` (`status`, `headers`, `body`, `data()`); does not throw on error statuses |
| `async()` | the same calls without blocking, returning a `Pending` → [Async requests](#async-requests) |
| `withToken($t)`, `header($k, $v)` | headers |
| `->timeout = 5.0` | seconds (default 10) |
| `->cacheDir` | cache directory (default `PHPN_CACHE_DIR` or `/tmp/phpn-cache`; in the browser `/data/.phpn-cache`) |

## Async requests

`get()`, `post()` … block until the response arrives, so a UI app does not redraw meanwhile (spinners stop).
`async()` gives the same calls without blocking: they return a `Pending` at once, and its callbacks run later from
the event loop.

```php
class TaskStore extends Store
{
    public array $tasks = [];
    public bool $loading = false;
    public string $error = '';

    public function load(): void
    {
        $this->loading = true;
        http('https://api.example.com')->async()->get('/tasks')
            ->then(function (array $data) {
                $this->tasks = $data;
            })
            ->catch(function (FetchError $e) {
                $this->error = $e->offline() ? 'No network' : $e->getMessage();
            })
            ->finally(function () {
                $this->loading = false;
            });
    }
}
```

```smarty
{if $store->loading}{spinner}{/if}
{foreach $store->tasks as $t}{text}{$t.title}{/text}{/foreach}
```

In a UI app the callbacks run between frames (like a tap handler), so whatever they change in a store is drawn right
away; `notify()` is not needed. While requests are in flight the loop polls every ~16 ms.

| `async()->…` | Resolves with |
|---|---|
| `get(path, query = [], cache: false)` | the data (like `get()`); with `cache: true` and no network — the cached data, `$p->offline === true` |
| `post/put/patch(path, data, queue: false)`, `delete(path, queue: false)` | the data; with `queue: true` and no network the request is queued and the result is `null`, `$p->queued === true` |
| `request(method, path, data)` | a `Reply` (error statuses included) |

`Pending` (namespace `Phpn\Net`):

| Member | Meaning |
|---|---|
| `then(fn ($value) => …)` | on success; several are called in order |
| `catch(fn (FetchError $e) => …)` | on failure (HTTP error status or no network) |
| `finally(fn () => …)` | always, after `then`/`catch` — also after `cancel()` |
| `done()` | settled (succeeded, failed or cancelled) |
| `cancel()` | abort: `then`/`catch` will not run, `finally` does |
| `wait(timeout = 0)` | block until settled, return the value or throw the error (console programs, tests) |
| `value`, `error`, `cancelled`, `queued`, `offline` | the outcome |
| `Pending::all([$a, $b])` | settles when all of them succeed (`[key => value]`) or rejects with the first error |
| `Pending::inFlight()` | number of operations in flight |

Each method returns the same `Pending`; callbacks added after it has settled run immediately. A failure without a
`catch()` (and without `wait()`) is reported on stderr. An exception thrown inside a callback propagates like one
thrown by a click handler.

Console programs have no UI loop: wait for one request with `wait()`, or run the loop until nothing is in flight with
`PhpnLoop::wait()` (`PhpnLoop::run()` makes one pass):

```php
$api = http('https://api.example.com');
$a = $api->async()->get('/users');
$b = $api->async()->get('/orders');                    // both run at the same time
[$users, $orders] = Pending::all([$a, $b])->wait();    // ~ the time of the slower one

$api->async()->get('/stats')->then(fn ($s) => print_r($s));
PhpnLoop::wait();                                      // runs the callbacks
```

Notes:

- The client's `offline` property tells about the last request that *finished*; with several requests in flight
  read `$pending->offline` instead.
- The offline queue works as for blocking writes, except that a non-empty queue is not flushed first: the new request
  joins the end of the queue to keep the order. `flush()` stays blocking.
- `cancel()` drops the result at once; on the socket/TLS transports the worker thread still runs until its next
  network wait (at most ~100 ms) or the timeout.

| Target | How async requests run |
|---|---|
| Linux, macOS (libcurl) | `curl_multi`, advanced from the event loop (no threads), `http://` and `https://` |
| Android, Windows, iOS, `PHPN_TLS=mbedtls` | one worker thread per request (plain sockets, mbedTLS for `https://`); the thread only fills C buffers, the event loop turns the result into PHP values |
| Web | the browser's `fetch()` without waiting for it: the event loop polls the result each frame |

## Errors

A non-2xx response or a network error throws `FetchError`:

| Property | Meaning |
|---|---|
| `$e->status` | HTTP status; `0` means no network |
| `$e->offline()` | `status === 0` |
| `$e->data` | response body (JSON) |
| `$e->fields()` | per-field errors from a 422 (`errors` key) → `$form->serverErrors()` |
| `$e->getMessage()` | the server's `error`/`message` field, or `HTTP 500` |

## Offline cache

```php
$list = $api->get('/tasks', cache: true);
if ($api->offline) {
    toast('No network — showing saved data');
}
$api->cachedAt('/tasks');   // time cached (timestamp) or null
```

A successful response is written to disk; without a network the last one is returned and `$api->offline === true`.

## Transport

| Target | `http://` | `https://` |
|---|---|---|
| Linux, macOS | socket | libcurl (or `PHPN_TLS=mbedtls`) |
| Android, Windows | socket | mbedTLS → [TLS](tls.md) |
| Web (`--target web`) | the browser's `fetch()` | the browser's `fetch()` |

On Android the `INTERNET` permission is added automatically when the network is used.

## In the browser (`--target web`)

The same code works in a WebAssembly build: requests go through the browser's
[`fetch()`](https://developer.mozilla.org/en-US/docs/Web/API/Fetch_API). The PHP code still blocks until the response
arrives (ASYNCIFY unwinds the wasm stack while JavaScript awaits `fetch()`, the page keeps running), so JSON, errors,
`request()`, binary bodies, the [offline cache](#offline-cache) and the [offline queue](queue.md) behave as on the
other targets. A network failure (no connection, DNS error, refused connection, CORS rejection, `timeout` exceeded)
is a `FetchError` with status `0`, so cached reads and queued writes work offline in the browser too.

```php
// the page's own server: no base URL — paths are relative to the page's origin
$books = http()->get('/api/books', cache: true);
http()->post('/api/books', ['title' => 'Dune'], queue: true);
```

![http() in the browser: JSON from the page's server, a POST and a toast](../screenshots/web-http.png)

Differences:

- **CORS.** A request to another origin is allowed only if that server sends CORS headers
  (`Access-Control-Allow-Origin`, and for JSON bodies or `Authorization` also an answer to the `OPTIONS`
  preflight: `Access-Control-Allow-Methods`, `Access-Control-Allow-Headers`). Otherwise the browser blocks it and
  phpn sees a network error (status 0). Serving the API from the same origin as the page avoids CORS entirely.
- **Mixed content.** A page served over `https://` cannot call `http://` URLs.
- The browser sets `User-Agent`, `Host`, `Content-Length`, cookies (same origin) itself; redirects are followed.
- The cache and the queue are stored in `/data/.phpn-cache` (IndexedDB), so they survive page reloads.
- While a blocking request is in flight the app does not redraw (the same as on the desktop); use
  [`async()`](#async-requests) to keep the page drawing.
- Under node (`PHPN_WEB_NODE=1` builds, used by `tests/run.php --target web`) node's global `fetch()` (node 18+)
  is used; there are no CORS rules, but URLs must be absolute.
