# phpn

**phpn** — PHP sintaksisidagi kodni C orqali native binary'ga aylantiruvchi kompilyator. Interpretator kerak emas.
Bitta manbadan desktop (Linux, Windows, macOS), Android ilovasi va server yig'iladi.

```
fayl.php / .phpn / .tpl ──► Lexer ──► Parser ──► AST ──► CodeGen ──► C ──► cc ──► native binary
                                                                          + runtime (GC, massivlar, obyektlar)
```

## Imkoniyatlar

| Soha | Nima bor |
|---|---|
| Til | PHP 8: klasslar, trait, enum, generator, closure, namespace, exception, tur tekshiruvi → [PHP](til/php.md) |
| Qisqa uslub | `.phpn` dialekti (`;`siz, `fn`, `state`) va Smarty uslubidagi `.tpl` shablonlar → [.phpn](til/phpn.md), [.tpl](ui/tpl.md) |
| UI | Deklarativ vidjetlar, store, formalar, overlay, animatsiya, imo-ishoralar, i18n → [Vidjetlar](ui/vidjetlar.md) |
| Tarmoq | `http()` klient, offline kesh va navbat, WebSocket, HTTPS (curl / mbedTLS) → [HTTP](tarmoq/http.md) |
| Server | HTTP + WebSocket server, middleware, ko'p jarayon, SQLite/PostgreSQL/MySQL → [Server](server/server-tpl.md) |
| Platformalar | Linux x86_64, Android ARM64 (APK/AAB), Windows x64, macOS → [Platformalar](platformalar/linux.md) |
| Vositalar | `phpn dev` (hot reload), testlar, rustc uslubidagi xatolar, PSR-4 paketlar, VS Code → [Vositalar](vositalar/hot-reload.md) |

## 30 soniyada

```bash
git clone https://github.com/abbosjon-dev/phpn && cd phpn
bin/phpn run examples/salom.php            # konsol dastur
bin/phpn run examples/vazifalar/main.tpl   # UI ilova
bin/phpn apk examples/vazifalar/main.tpl   # Android APK
```

![Vazifalar ilovasi](screenshots/vazifalar-v2.png)

Keyingi qadam: [O'rnatish va birinchi dastur](boshlash.md).
