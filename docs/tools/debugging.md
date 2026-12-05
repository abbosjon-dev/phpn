# Debugging

phpn compiles PHP to C, so a program is debugged with a native debugger (gdb, or lldb on macOS). With
`phpn debug`, the debugger works in terms of the PHP source:

- The program is built with `-g` at `-O0`. Every PHP statement is preceded by a `#line N "file.php"` directive,
  so breakpoints, stepping and backtraces refer to `.php` lines.
- `tools/gdb/phpn.py` adds pretty-printers that show values PHP-style: `"world"`, `array(4) = {[0] = 1, ["k"] = "v"}`,
  `Point#1 = {[x] = 3, [y] = 4}`, `Closure(name)`, `true`, `null`. It also adds three commands: `phpn-bt`,
  `phpn-step` and `phpn-finish`.
- Stepping skips the runtime (`skip -gfi runtime/*`): `step` and `next` stay in PHP code.

A normal build is not affected. Without `phpn debug`, the C code is byte-for-byte what it was before (no `#line`,
no `-g`).

## `phpn debug`

```bash
phpn debug main.php                  # build into a temp dir and start gdb with phpn.py loaded
phpn debug main.php -- arg1 arg2     # program arguments
phpn debug main.php -o app --build-only   # just build ./app (and keep app.c with the #line mapping)
phpn debug main.php --lldb           # lldb instead of gdb (no pretty-printers)
```

A session:

```text
(gdb) break prog.php:14
Breakpoint 1 at 0x3b3b7: file tests/dap/prog.php, line 14.
(gdb) run
Breakpoint 1, m_Point_len (this_=Point#1 = {...}, ...) at tests/dap/prog.php:14
14	        $sq = $this->x * $this->x + $this->y * $this->y;
(gdb) next
15	        return sqrt($sq);
(gdb) phpn-bt
#0   Point->len() at tests/dap/prog.php:15
#1   {main}() at tests/dap/prog.php:24
(gdb) info locals
v_sq = 25
(gdb) p this_
$1 = Point#1 = {[x] = 3, [y] = 4}
(gdb) p g_list
$2 = array(4) = {[0] = 1, [1] = 2, [2] = 3, ["k"] = "v"}
(gdb) phpn-finish
Value returned is $3 = 5
```

C names of PHP symbols:

| PHP | C |
|---|---|
| local `$sum` | `v_sum` (typed parameters: `pv_a`; a native `int`/`float` copy may also exist as `v_a`) |
| global `$list` | `g_list` |
| `$this` | `this_` |
| function `add()` | `f_add` |
| method `Point::len()` | `m_Point_len` |
| `_` in a name | `__` (`$my_var` → `v_my__var`) |

Commands:

| Command | What it does |
|---|---|
| `phpn-bt` | PHP call stack (function, file, line). It also works on binaries built without `-g`: it then reads the runtime's frame stack |
| `phpn-step` | Steps into the PHP function called on this line, including methods dispatched through the runtime, where plain `step` cannot go |
| `phpn-finish` | Runs until the current PHP function returns to its PHP caller |

To get pretty-printers in any gdb session, add `source /path/to/phpn/tools/gdb/phpn.py` to `~/.gdbinit`.

## VS Code

The extension (`editors/vscode`) registers the debug type `phpn`. It starts `phpn dap`, a Debug Adapter Protocol
server that builds the program like `phpn debug` and drives gdb through its MI interface. Press F5 in a PHP file,
or add this to `launch.json`:

```json
{
  "type": "phpn",
  "request": "launch",
  "name": "phpn: debug",
  "program": "${workspaceFolder}/main.php",
  "args": [],
  "cwd": "${workspaceFolder}",
  "env": {},
  "stopOnEntry": false
}
```

Supported:

- breakpoints in `.php` files; you can add and remove them whenever the program is stopped
- continue, pause, step over / into / out (step into also enters methods)
- the PHP call stack
- Locals and Globals scopes, with arrays and objects you can expand
- hover and watch on `$name`
- program output in the Debug Console

`PHPN_DAP_LOG=/tmp/dap.log` logs the DAP and MI traffic.

### Neovim (nvim-dap)

```lua
local dap = require('dap')
dap.adapters.phpn = { type = 'executable', command = 'phpn', args = { 'dap' } }
dap.configurations.php = { {
  type = 'phpn', request = 'launch', name = 'phpn: debug file',
  program = '${file}', cwd = '${fileDirname}', stopOnEntry = false,
} }
```

### Helix

```toml
[[language]]
name = "php"
debugger = { name = "phpn", transport = "stdio", command = "phpn", args = ["dap"], templates = [
  { name = "launch", request = "launch", completion = [{ name = "entry", completion = "filename", default = "main.php" }],
    args = { program = "{0}" } },
] }
```

## Limits

- Line mapping in `.tpl` templates is approximate: a template compiles to PHP first, so a breakpoint lands on the
  generated statement nearest to the template line.
- Step into does not enter callbacks that a builtin calls, such as `array_map` or `usort`. Put a breakpoint inside
  the callback instead.
- Conditional breakpoints, hit counts and logpoints are not supported. Data breakpoints (watchpoints) are only
  available from the gdb command line.
- Locals are those of the C function: a variable can show `<uninitialized>` before its first assignment, and
  compiler temporaries are hidden.
- On Windows targets, debug the native (Linux or macOS) build of the same code.
