# Editor and CI

## VS Code

`editors/vscode` is an extension in plain JavaScript, with no dependencies. It provides:

- the [language server](lsp.md) (`phpn lsp`) for `.php` and `.tpl`: diagnostics while you type, hover, go to
  definition, completion, signature help, symbols, references and rename
- syntax highlighting for `.tpl` templates (tags, attributes, `{script}` blocks as PHP, HTML in `views/web/`)
- the [debugger](debugging.md#vs-code) (F5, debug type `phpn`, `phpn dap` with gdb)
- the commands run, build, test, profile, apk and doctor; task type `phpn`; the `$phpn` problem matcher

```bash
cd editors/vscode && npx @vscode/vsce package   # .vsix
code --install-extension phpn-0.2.0.vsix
```

`tasks.json`:

```json
{ "version": "2.0.0", "tasks": [
  { "type": "phpn", "command": "build", "file": "${workspaceFolder}/main.php", "group": "build", "problemMatcher": ["$phpn"] },
  { "type": "phpn", "command": "test", "group": "test", "problemMatcher": ["$phpn"] },
  { "type": "phpn", "command": "run", "file": "${file}", "problemMatcher": ["$phpn"] }
] }
```

For Neovim and Helix, see [Language server](lsp.md#neovim) and [Debugging](debugging.md#neovim-nvim-dap).

## CI

`.github/workflows/ci.yml`:

| Job | What |
|---|---|
| native | tests (with PostgreSQL/MariaDB services) + GC stress; language server, debugger (gdb), profiler and doctor tests |
| android | NDK + qemu-aarch64 |
| windows | mingw-w64 + wine |
| macos | `macos-latest` |
