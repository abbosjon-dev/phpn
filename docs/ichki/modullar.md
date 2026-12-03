# Modullar

Modul manbada ishlatilganiga qarab avtomatik ulanadi (`Driver::MODULES`): ishlatilmagan kutubxona binary'ga kirmaydi.

| Modul | Aniqlanadi | Beradi | C / kutubxona |
|---|---|---|---|
| `ui` | `Phpn\Ui` | vidjetlar, backend'lar | `ui_*.c` |
| `view` | `.tpl`, `extends Store` | deklarativ UI | — |
| `tpl` | shablon modifikatorlari | `ago`, `money`, … | — |
| `i18n` | `t('…')`, `\|t`, `\|date` | tarjima, formatlar | — |
| `kit` | `filter()`, `group_by()` | yordamchilar, `PhpnLoop` | — |
| `net` | `stream_socket_*`, `fsockopen` | socketlar | `net.c` |
| `url` | `parse_url`, `parse_str` | URL | — |
| `http` | `Phpn\Http` | HTTP + WebSocket server | net, url |
| `web` | `db()`, `abort()` | `db()`, `Site`, `Cors`, `Log` | pdo |
| `fetch` | `http('…')`, `ws('…')` | HTTP/WS klient, kesh, navbat | net + curl yoki tls |
| `tls` | (fetch tanlaydi) | `https://` | `mod_tls.c`, mbedTLS |
| `curl` | `curl_*()` | curl API | `mod_curl.c`, libcurl |
| `pdo` | `PDO` | PDO | — |
| `pdo_sqlite` | `'sqlite:'` | SQLite | `mod_sqlite.c`, libsqlite3 |
| `pdo_pgsql` | `'pgsql:'` | PostgreSQL | `mod_pgsql.c`, libpq |
| `pdo_mysql` | `'mysql:'` | MySQL/MariaDB | `mod_mysql.c`, libmariadb |

Cross-target'larda (Android, Windows) C kutubxonalari `~/.cache/phpn/<target>/` dagi oldindan yig'ilgan nusxadan
olinadi; yo'q bo'lsa — modul o'sha target'da mavjud emas.

`phpn build -v` C kompilyator buyrug'ini (ulangan fayl va kutubxonalarni) ko'rsatadi.
