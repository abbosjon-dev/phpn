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
