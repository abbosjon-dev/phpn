# Offline navbat

`queue: true` bilan yozish so'rovi tarmoq bo'lmasa diskdagi navbatga tushadi va keyin yuboriladi.

```php
$api = http($server);
$api->post('/api/vazifalar', ['matn' => 'Non olish'], queue: true);
if ($api->queued) {
    toast("Navbatga qo'shildi — tarmoq qaytganda yuboriladi");
}

// keyinroq (masalan, ilova ochilganda yoki tugma bosilganda)
$n = $api->flush();   // yuborilganlar soni; -1 — tarmoq hali yo'q
```

| Xossa / metod | Ma'nosi |
|---|---|
| `queued` | oxirgi so'rov navbatga tushdimi |
| `pending()` | navbatdagi so'rovlar soni |
| `flush()` | navbatni tartib bilan yuborish |
| `failed` | `flush()` paytida server rad etganlar: `[[metod, yo'l, data, xato], ...]` |

Qoidalar:

- Tarmoq xatosi (`status 0`) — navbatga; server xatosi (4xx/5xx) — darhol `FetchError`.
- Navbatda so'rov bo'lsa, yangi `queue: true` so'rovi avval `flush()` qiladi — tartib buzilmaydi.
- Navbat fayli: `<cacheDir>/navbat-<md5(base)>.json`; ilova qayta ishga tushsa ham saqlanadi.
- `flush()` yuborganlarini navbatdan o'chiradi; rad etilganlarini `failed`ga ko'chiradi.
