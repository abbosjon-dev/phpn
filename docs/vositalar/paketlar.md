# Paketlar

```bash
phpn init mening-loyiham   # phpn.json
phpn install               # bog'liqliklar → vendor/, phpn.lock
```

```json
{
  "name": "men/loyiha",
  "autoload": { "psr-4": { "App\\": "src/" } },
  "require": {
    "men/matn": { "path": "../matn-kutubxona" },
    "men/util": { "git": "https://github.com/men/util", "ref": "v1.2" }
  }
}
```

- `phpn.json` yoki `composer.json` dagi PSR-4 xaritasi va composer `autoload.files` o'qiladi.
- Ishlatilgan klasslar kompilyatsiya paytida avtomatik qo'shiladi — natija bitta binary.
- Manbalar: `path` va `git`.

Misollar: `examples/loyiha`, `examples/matn-kutubxona`.
