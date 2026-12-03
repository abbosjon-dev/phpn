# Muharrir va CI

## VS Code

`editors/vscode` — kengaytma: saqlashda diagnostika (`phpn check --format=json`), run/build/apk buyruqlari.

```bash
cd editors/vscode && npx @vscode/vsce package   # .vsix
```

## CI

`.github/workflows/ci.yml`:

| Job | Nima |
|---|---|
| native | testlar (PostgreSQL/MariaDB servislari bilan) + GC stress |
| android | NDK + qemu-aarch64 |
| windows | mingw-w64 + wine |
| macos | `macos-latest` |
