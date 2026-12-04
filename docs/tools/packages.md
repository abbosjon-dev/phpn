# Packages

```bash
phpn init my-project   # phpn.json
phpn install           # dependencies → vendor/, phpn.lock
```

```json
{
  "name": "me/project",
  "autoload": { "psr-4": { "App\\": "app/" } },
  "require": {
    "me/text": { "path": "../text-lib" },
    "me/util": { "git": "https://github.com/me/util", "ref": "v1.2" }
  }
}
```

- The PSR-4 map from `phpn.json` or `composer.json` and composer `autoload.files` are read.
- Used classes are added automatically at compile time — the result is a single binary.
- Sources: `path` and `git`.

Examples: `examples/project`, `examples/text-lib`.
