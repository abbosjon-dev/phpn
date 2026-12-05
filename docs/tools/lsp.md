# Language server

`phpn lsp` is a language server (LSP 3.17, JSON-RPC over stdin/stdout) for phpn projects. It is written in PHP
and reuses the compiler: the lexer and parser report syntax errors, type inference supplies hover types, and a
full `phpn check` runs in the background. It handles `.php` files and `.tpl` templates.

| Feature | `.php` | `.tpl` |
|---|---|---|
| Diagnostics | syntax errors while typing; the full compiler error (with its hint) after a pause; warnings for unsupported features | template compile errors, PHP errors in `{script}` |
| Hover | inferred types, signatures, docblocks; whether a local is kept in a native register (`int`/`float`) | variables (`{props}`, `{state}`, `{use}`, loop variables), widgets and their attributes, components |
| Go to definition | functions, classes, methods, properties, constants, route targets (`'pages/Home'`, `[Ctrl::class, 'show']`) | components (`{TaskCard}`), stores (`{use TaskStore as $s}`), members, `{script}` functions |
| Completion | members after `->` / `::`, functions (builtins with signatures), classes, variables, keywords | tags, attributes of the widget under the cursor, components, variables, members |
| Signature help | user functions, methods, constructors, builtins | calls in expressions |
| Symbols | document outline (classes, members, functions, routes), workspace search | workspace search finds templates |
| References, rename | functions, classes, methods, properties, variables | references from templates are listed |

The unsupported-feature warnings cover `eval`, variable variables (`$$x`), `goto`, `include` with a computed path,
`compact`/`extract` (a performance hint), and PHP functions phpn does not provide.

Settings: `PHPN_LSP_DEBOUNCE=0.5` sets the pause, in seconds, before the full check runs (default 1). The
server finds the project root the same way `phpn build` does. For a template, the full check compiles the
project entry (`main.php`, or `server.php` for `views/web/`), so it also covers the classes the template uses.

## VS Code

The extension in `editors/vscode` starts `phpn lsp` on its own. Set `phpn.path` if `phpn` is not in `PATH`:

```json
{ "phpn.path": "/home/me/phpn/bin/phpn" }
```

Build and install: `cd editors/vscode && npx @vscode/vsce package && code --install-extension phpn-0.2.0.vsix`.
The extension also adds `.tpl` highlighting, the [debugger](debugging.md#vs-code), run/build/test tasks and the
`$phpn` problem matcher (see [Editor and CI](editor.md)).

## Neovim

Neovim 0.11+ (`vim.lsp.config`):

```lua
vim.filetype.add({ extension = { tpl = 'phpntpl' } })

vim.lsp.config('phpn', {
  cmd = { 'phpn', 'lsp' },            -- or { 'php', '/path/to/phpn/bin/phpn', 'lsp' }
  filetypes = { 'php', 'phpntpl' },
  root_markers = { 'phpn.json', 'main.php', 'server.php', '.git' },
})
vim.lsp.enable('phpn')
```

On older Neovim versions, with nvim-lspconfig:

```lua
local configs = require('lspconfig.configs')
configs.phpn = configs.phpn or { default_config = {
  cmd = { 'phpn', 'lsp' },
  filetypes = { 'php', 'phpntpl' },
  root_dir = require('lspconfig.util').root_pattern('phpn.json', 'main.php', '.git'),
} }
require('lspconfig').phpn.setup({})
```

Disable other PHP servers (intelephense, phpactor) for phpn projects if you do not want duplicate results.

## Helix

`~/.config/helix/languages.toml`:

```toml
[language-server.phpn]
command = "phpn"
args = ["lsp"]

[[language]]
name = "php"
language-servers = ["phpn"]
roots = ["phpn.json", "main.php", "composer.json"]

[[language]]
name = "phpn-tpl"
scope = "text.phpn-tpl"
file-types = ["tpl"]
roots = ["phpn.json"]
language-servers = ["phpn"]
block-comment-tokens = { start = "{*", end = "*}" }
```

## Other editors

Any LSP client works: run `phpn lsp` over stdio with the language ids `php` and `phpn-tpl` (`tpl` also works).
The server uses full document sync (it also accepts incremental changes), `textDocument/{hover, definition, completion, signatureHelp,
documentSymbol, references, prepareRename, rename}` and `workspace/symbol`, and publishes diagnostics.

## Limits

- Rename edits `.php` files only. Template references are found, but they are not renamed.
- The full check reports the first compiler error of the program, the same one `phpn check` reports.
- Type inference is local: it follows assignments, parameter and return types, `@var`/`@return` docblocks and
  `new`. It does not infer types across untyped function boundaries.
