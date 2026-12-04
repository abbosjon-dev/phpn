# Hot reload

```bash
bin/phpn dev            # main.php
```

When a project file (`.php`, `.tpl`, `lang/*.json`) changes, the app is rebuilt and restarted with its state preserved.

| Preserved | |
|---|---|
| Page stack | open routes |
| Dark mode, locale | `$app->dark`, `$app->locale` |
| Stores | `public` properties |
| Components | `{state}` values |
| Forms | entered values |

Rebuilds are fast: the program's C is compiled with `-O0` (the runtime is compiled once with `-O2` and cached).
`phpn dev -O2` gives an optimized build, e.g. to check performance.

A compile error is printed in the terminal; once the file is fixed, the app reopens with the last saved state.

State is passed through the `PHPN_DEV_STATE` file. The process restarts (the window reopens) — code is not
swapped in memory.

## Browser: `phpn serve-web`

```bash
cd my-app
phpn serve-web                 # http://localhost:8000
phpn serve-web --port 3000 -o dist
```

The app is built for the WebAssembly target (`-O1` by default, `-O0`…`-O3` to change) and served
with `php -S`. When a `.php`, `.tpl` or `.json` file changes, it is rebuilt and the open page
reloads itself. The database lives in IndexedDB, so data survives the reload. If the build fails,
the error is shown at the bottom of the page and the last good build keeps running.

While developing, the service worker is disabled so a cached build is never served.

![serve-web: start, live reload, build error](../screenshots/serve-web.png)
