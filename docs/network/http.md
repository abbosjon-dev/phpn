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
| `withToken($t)`, `header($k, $v)` | headers |
| `->timeout = 5.0` | seconds (default 10) |
| `->cacheDir` | cache directory (default `PHPN_CACHE_DIR` or `/tmp/phpn-cache`; in the browser `/data/.phpn-cache`) |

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
- While a request is in flight the app does not redraw (the same as on the desktop: `http()` is blocking).
- Under node (`PHPN_WEB_NODE=1` builds, used by `tests/run.php --target web`) node's global `fetch()` (node 18+)
  is used; there are no CORS rules, but URLs must be absolute.
