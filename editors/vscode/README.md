# phpn — VS Code extension

Plain JavaScript, no dependencies: a small LSP client (`lsp-client.js`) for `phpn lsp`, a debug adapter
registration for `phpn dap`, a task provider, a problem matcher and a TextMate grammar for `.tpl` templates.

## Language server (`phpn lsp`)

Works in `.php` and `.tpl` files:

- **Diagnostics**: syntax errors as you type; the full `phpn check` error (with its "did you mean ...?" hint) after
  a short pause; warnings for PHP features phpn does not compile (`eval`, `$$name`, `goto`, dynamic `include`, ...)
  and for PHP functions phpn lacks.
- **Hover**: inferred types (including whether phpn keeps a local in a native `int`/`float` register), signatures,
  docblocks, builtins with their PHP signatures.
- **Go to definition**: functions, classes, methods, properties, constants, `.tpl` components, stores,
  `{use}` / `{props}` classes, route targets (`'pages/Home'`, `[Controller::class, 'show']`).
- **Completion**: members after `->` / `::`, functions (builtins with signatures), classes, variables;
  in templates, tags, attributes, components and template variables.
- **Signature help**, **document and workspace symbols** (routes included), **find references**, **rename**.

Turn it off with `"phpn.languageServer": false`; then `phpn check` runs on save instead (`phpn.checkOnSave`).

## Debugging

Press F5 in a PHP file, or use **phpn: Debug** (the button next to Run). The extension starts `phpn dap`. That
builds the program with `-g` and `#line` mapping, then drives gdb. You get breakpoints in `.php` files, step
over/in/out, a call stack of PHP frames, and locals and globals that you can expand: arrays, objects and strings
are shown PHP-style. You need gdb (`apt install gdb`).

`launch.json`:

```json
{
  "type": "phpn",
  "request": "launch",
  "name": "phpn: debug",
  "program": "${workspaceFolder}/main.php",
  "args": [],
  "cwd": "${workspaceFolder}",
  "stopOnEntry": false
}
```

## Tasks and commands

- **phpn: Run** (`Ctrl+F5`, or the ▶ button at the top of the editor): `phpn run` on the current file
- **phpn: Build native program**, **phpn: Build Android APK**, **phpn: Run tests**, **phpn: Profile (flame graph)**,
  **phpn: Doctor**
- Task type `phpn` (`"command": "run" | "build" | "test" | "check" | "profile" | "apk" | "doctor"`, `"file"`, `"args"`)
  with the `$phpn` problem matcher:

```json
{ "version": "2.0.0", "tasks": [
  { "type": "phpn", "command": "build", "file": "${workspaceFolder}/main.php", "group": "build", "problemMatcher": ["$phpn"] },
  { "type": "phpn", "command": "test", "group": "test", "problemMatcher": ["$phpn"] }
] }
```

## Install

`npx @vscode/vsce package`, then `code --install-extension phpn-0.2.0.vsix`. Or copy the folder to
`~/.vscode/extensions/phpn`.

Settings: `phpn.path` (e.g. `/home/me/phpn/bin/phpn`), `phpn.languageServer`, `phpn.checkOnSave`, `phpn.buildArgs`.
