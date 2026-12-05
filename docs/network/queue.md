# Offline queue

With `queue: true`, a write request made without a network goes into an on-disk queue and is sent later.
For model data edited on several devices, use [offline-first sync](sync.md), which also merges conflicting edits.

```php
$api = http($server);
$api->post('/api/tasks', ['title' => 'Buy bread'], queue: true);
if ($api->queued) {
    toast('Queued — will be sent when the network is back');
}

// later (for example, on app start or a button press)
$n = $api->flush();   // number of requests sent; -1 means still offline
```

| Property / method | Meaning |
|---|---|
| `queued` | whether the last request was queued |
| `pending()` | number of queued requests |
| `flush()` | send the queue in order |
| `failed` | requests the server rejected during `flush()`: `[[method, path, data, error], ...]` |

Rules:

- A network error (`status 0`) queues the request; a server error (4xx/5xx) throws `FetchError` immediately.
- If the queue is not empty, a new `queue: true` request runs `flush()` first, so order is preserved.
- The queue is a JSON file in `cacheDir` (one per base URL); it survives app restarts (in the browser it lives in
  IndexedDB and survives page reloads).
- `flush()` removes sent requests from the queue and moves rejected ones to `failed`.
- `http()->async()->post(..., queue: true)` queues the same way: offline the `Pending` resolves with `null` and
  `$pending->queued === true`; if the queue is not empty the request joins its end (it is not flushed first) →
  [Async requests](http.md#async-requests).
