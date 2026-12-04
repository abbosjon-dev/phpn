# Editor and CI

## VS Code

`editors/vscode` is an extension: diagnostics on save (`phpn check --format=json`) and run/build/apk commands.

```bash
cd editors/vscode && npx @vscode/vsce package   # .vsix
```

## CI

`.github/workflows/ci.yml`:

| Job | What |
|---|---|
| native | tests (with PostgreSQL/MariaDB services) + GC stress |
| android | NDK + qemu-aarch64 |
| windows | mingw-w64 + wine |
| macos | `macos-latest` |
