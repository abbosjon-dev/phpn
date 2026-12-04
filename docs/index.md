# phpn

**phpn** — PHP kodini C orqali native binary'ga aylantiruvchi kompilyator. Interpretator kerak emas.
Bitta loyihadan desktop (Linux, Windows, macOS), Android ilovasi va server yig'iladi.

```
main.php / server.php + app/*.php + views/*.tpl ──► PHP AST ──► C ──► cc ──► native binary
                                                                   + runtime (GC, massivlar, obyektlar)
```

## Qanday yoziladi

| Qism | Fayl | Til |
|---|---|---|
| Kirish | `main.php` (ilova), `server.php` (server) | oddiy PHP |
| Mantiq | `app/Models`, `app/Stores`, `app/Controllers` | oddiy PHP, `App\` namespace (PSR-4) |
| UI | `views/pages/*.tpl`, `views/components/*.tpl` | shablon: vidjetlar daraxti + `{script}` ichida PHP |
| Veb sahifa | `views/web/*.tpl` | HTML shablon |
| Tarjima | `lang/*.json` | JSON |

Backend va butun mantiq — PHP. `.tpl` faqat ekran tuzilishini belgilaydi. Batafsil: [Loyiha tuzilishi](loyiha.md).

## Imkoniyatlar

| Soha | Nima bor |
|---|---|
| Til | PHP 8: klasslar, trait, enum, generator, closure, namespace, exception, tur tekshiruvi → [PHP](til/php.md) |
| UI | Deklarativ vidjetlar, store, formalar, overlay, animatsiya, imo-ishoralar, i18n → [Vidjetlar](ui/vidjetlar.md) |
| Tarmoq | `http()` klient, offline kesh va navbat, WebSocket, HTTPS (curl / mbedTLS) → [HTTP](tarmoq/http.md) |
| Server | Marshrutlar → kontrollerlar, middleware, WebSocket, ko'p jarayon, SQLite/PostgreSQL/MySQL → [Server](server/server.md) |
| Platformalar | Linux x86_64, Android ARM64 (APK/AAB), Windows x64, macOS → [Platformalar](platformalar/linux.md) |
| Vositalar | `phpn new`, `make:*`, `phpn dev` (hot reload), testlar, aniq xato xabarlari, PSR-4, VS Code → [Buyruqlar](cli.md) |

## 30 soniyada

```bash
git clone https://github.com/abbosjon-dev/phpn && cd phpn
bin/phpn new mening-ilovam && cd mening-ilovam
../bin/phpn run                 # ilova (main.php)
../bin/phpn run server.php      # server: http://localhost:8080
../bin/phpn apk main.php        # Android APK
```

![Vazifalar ilovasi](screenshots/vazifalar-v2.png)

Keyingi qadam: [O'rnatish va birinchi dastur](boshlash.md).
