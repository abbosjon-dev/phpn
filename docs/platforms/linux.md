# Linux

The default target. Output is an ELF binary; the UI is an X11 + cairo window.

```bash
bin/phpn build app.php -o app
bin/phpn build main.php -o my-app --ui headless   # no window (tests, server)
```

| Library | Used for |
|---|---|
| libpcre2-8 | `preg_*` |
| libsqlite3 | PDO SQLite, `db()` |
| libcurl | `curl_*`, `https://` |
| libpq, libmariadb | PostgreSQL, MySQL |
| libX11, libcairo | UI |

Only the modules that are used get linked → [Modules](../internals/modules.md).

Font: DejaVu Sans (override with `PHPN_UI_FONT`). Scale: `PHPN_UI_SCALE=2`.
