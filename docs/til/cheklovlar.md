# Cheklovlar

## PHP'dan farqlar

| Holat | Izoh |
|---|---|
| `__destruct` | darhol emas: GC paytida yoki dastur oxirida chaqiriladi |
| obyekt `#id` | `var_dump` dagi raqamlar PHP'dan farq qilishi mumkin |
| `eval`, `$$x` | yo'q |
| dinamik `include` | yo'l kompilyatsiya paytida ma'lum bo'lishi kerak (`__DIR__ . '/x.php'`) |
| stack trace | builtin callback ichidan chaqiruvlarda `[internal function]` qatori yo'q |
| tur chiqarish | faqat lokal `int`/`float`; qolganlari umumiy `Value` |

## Platforma va kutubxona

| Holat | Izoh |
|---|---|
| iOS | backend yo'q |
| matn kiritish | IME (kompozitsiya) va matnni belgilash yo'q |
| WebSocket klient | faqat `ws://`; `wss://` yo'q |
| curl | Android/Windows'da yo'q (HTTPS u yerda mbedTLS orqali); `CURLOPT_POSTFIELDS` massivi multipart emas |
| PostgreSQL/MySQL | faqat native; Android/Windows'da SQLite |
| server `broadcast()` | faqat o'sha worker jarayonidagi mijozlarga |
| Windows server | `fork` yo'q — bitta jarayon |
| macOS | faqat CI'da tekshirilgan |
| Android | qemu va APK tahlili bilan tekshirilgan; qemu'dagi statik binary DNS'ni hal qila olmaydi (IP ishlating) |
| hot reload | jarayon qayta ishga tushadi (oyna qayta ochiladi) |
