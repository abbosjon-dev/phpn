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
| `->cacheDir` | cache directory (default `PHPN_CACHE_DIR` or `/tmp/phpn-cache`) |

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

On Android the `INTERNET` permission is added automatically when the network is used.
