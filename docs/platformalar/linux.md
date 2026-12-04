# Linux

Standart target. Natija — ELF binary; UI — X11 + cairo oyna.

```bash
bin/phpn build app.php -o app
bin/phpn build main.php -o ilova --ui headless   # oynasiz (sinov, server)
```

| Kutubxona | Nima uchun |
|---|---|
| libpcre2-8 | `preg_*` |
| libsqlite3 | PDO SQLite, `db()` |
| libcurl | `curl_*`, `https://` |
| libpq, libmariadb | PostgreSQL, MySQL |
| libX11, libcairo | UI |

Faqat ishlatilgan modullar ulanadi → [Modullar](../ichki/modullar.md).

Shrift: DejaVu Sans (`PHPN_UI_FONT` bilan almashtiriladi). Masshtab: `PHPN_UI_SCALE=2`.
