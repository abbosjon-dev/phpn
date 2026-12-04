# HTTP klient

```php
$api = http('https://api.misol.uz')->withToken($token);

$list = $api->get('/vazifalar', ['sahifa' => 2]);          // GET ?sahifa=2 → massiv (JSON)
$v    = $api->post('/vazifalar', ['matn' => 'Non olish']);  // body JSON
$api->patch("/vazifalar/$id", ['tayyor' => true]);
$api->delete("/vazifalar/$id");
```

`http($base)` bir xil manzil uchun bitta klientni qaytaradi. Javob JSON bo'lsa massivga, aks holda satrga aylanadi.

## API

| Metod | Vazifasi |
|---|---|
| `get(path, query = [], cache: false)` | GET |
| `post/put/patch(path, data, queue: false)` | yozish; `queue` → [Offline navbat](navbat.md) |
| `delete(path, queue: false)` | DELETE |
| `request(method, path, data)` | xom `Reply` (`status`, `headers`, `body`, `data()`); xato statusda otmaydi |
| `withToken($t)`, `header($k, $v)` | sarlavhalar |
| `->timeout = 5.0` | soniya (standart 10) |
| `->cacheDir` | kesh papkasi (standart `PHPN_CACHE_DIR` yoki `/tmp/phpn-cache`) |

## Xatolar

2xx bo'lmagan javob yoki tarmoq xatosi `FetchError` otadi:

| Xossa | Ma'nosi |
|---|---|
| `$e->status` | HTTP status; `0` — tarmoq yo'q |
| `$e->offline()` | `status === 0` |
| `$e->data` | javob tanasi (JSON) |
| `$e->fields()` | 422 dagi maydon xatolari → `$form->serverErrors()` |
| `$e->getMessage()` | server `xato`/`error`/`message` maydoni yoki `HTTP 500` |

## Offline kesh

```php
$list = $api->get('/vazifalar', cache: true);
if ($api->offline) {
    toast("Tarmoq yo'q — saqlangan ma'lumot");
}
$api->cachedAt('/vazifalar');   // keshlangan vaqt (timestamp) yoki null
```

Muvaffaqiyatli javob diskka yoziladi; tarmoq yo'q bo'lsa oxirgisi qaytadi va `$api->offline === true`.

## Transport

| Target | `http://` | `https://` |
|---|---|---|
| Linux, macOS | socket | libcurl (yoki `PHPN_TLS=mbedtls`) |
| Android, Windows | socket | mbedTLS → [TLS](tls.md) |

Android'da tarmoq ishlatilsa `INTERNET` ruxsati avtomatik qo'shiladi.
