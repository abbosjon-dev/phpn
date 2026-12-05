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

Font: DejaVu Sans (override with `PHPN_UI_FONT`). Scale: `Xft.dpi` (what desktop environments set for HiDPI
screens), or `PHPN_UI_SCALE=2`.

Desktop integration: the `CLIPBOARD` selection (copy/paste with other apps, UTF-8 — what the app copied is
available while it runs, unless a clipboard manager keeps it), I-beam / hand cursors, wheel buttons 4–7 (vertical
and horizontal), a minimum window size, F11 toggles fullscreen (`_NET_WM_STATE`), Tab focus and text selection
([Desktop behaviour](../ui/phpn-ui.md#desktop-behaviour)). `PHPN_UI_SCRIPT` drives a real window (tests, demos);
under Xvfb: `xvfb-run -a env PHPN_UI_SCRIPT=s.txt ./app`.
