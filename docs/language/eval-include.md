# eval() and dynamic include

phpn compiles a program ahead of time: by default there is no PHP interpreter in the binary. Code that PHP loads at
run time (`include $path`, `eval($code)`) therefore has to be found **at build time** and compiled in. This page
describes how phpn finds it, what happens when a program asks for code that was not compiled in, and the
[eval() interpreter](#the-eval-interpreter) a program can link in for code that exists only at run time.

## Dynamic include

An `include` / `require` (`_once` too) whose path is known at compile time (`__DIR__ . '/x.php'`) is inlined, as
before. When the path is computed at run time, phpn compiles in every file the path can name, and at run time maps
the path to the compiled file.

The candidate files come from two sources:

1. **The path expression.** phpn turns the expression into a pattern: the known parts stay, the unknown parts
   (variables, calls) become wildcards.

    ```php
    include __DIR__ . "/lang/$locale.php";          // lang/*.php
    require sprintf('%s/views/%s.php', __DIR__, $v); // views/*.php
    include dirname(__DIR__) . '/' . $name;          // ../* with .php/.inc/.phtml
    ```

    The literal prefix gives the directory that is searched (recursively, at most 5000 files; hidden directories,
    `vendor/` and `node_modules/` are skipped unless the prefix points into them). A pattern without an extension
    matches `.php`, `.inc` and `.phtml` files.

2. **The configuration**, for paths with no usable pattern (a path that comes entirely from a variable):

    ```json
    { "extra": { "phpn": { "include": ["config/*.php", "src/Lang/**/*.php", "views/{admin,site}/*.php"] } } }
    ```

    Globs are relative to the project root and support `*`, `?`, `**/` and `{a,b}`. A package can list globs in its
    own `composer.json` the same way. phpn also has built-in hints for known packages: for `nesbot/carbon` it compiles
    in `src/Carbon/Lang/*.php` (all locales). To keep the build smaller, list only the locales you use, and the hint is
    no longer applied:

    ```json
    { "extra": { "phpn": { "include": ["vendor/nesbot/carbon/src/Carbon/Lang/{en,de,ru,uz}.php"] } } }
    ```

A compiled file runs in the scope of the `include` (its variables, `$this` and the class scope are the includer's)
and its `return` value is the value of the `include`. Variables that `extract()` creates and the including function
never names itself are kept for the included file, so the plain PHP view pattern
`extract($data); include __DIR__ . "/templates/$name.php";` works (see the [blog example](../examples/blog.md)); closures
in the included file are bound to the includer's `$this`. `include_once` / `require_once` remember a file by its real path,
shared with the static includes of the same file.

At run time the path is resolved as PHP does (absolute, or relative to the working directory, then to the including
file's directory) and normalized (`..`, `.`, symlinks). `file_exists()`, `is_file()` and `is_readable()` are true for a
compiled-in file even when it is not on disk, so a program can be moved without its sources.

When the path names no compiled file:

| Situation | `include` | `require` |
|---|---|---|
| no such file | PHP's warnings (`Failed to open stream`, `Failed opening ... for inclusion`), returns `false` | the same warning, then `Error: Failed opening required '...'` |
| the file exists on disk but was not compiled in | warning that names `extra.phpn.include`, returns `false` | `Error` with the same explanation |
| the same, with the [interpreter](#the-eval-interpreter) linked in | the file is interpreted | the file is interpreted |

A file that only returns data (`return ['key' => 'value', ...];`, the usual locale or config file) is cheap: a large
array literal whose keys and most values are constants is compiled to its serialized form, a single string the C
compiler handles quickly, and is rebuilt from it when the code runs; the few values that are not constant (closures,
calls) are set afterwards, in source order. This applies to literals with at least 256 constant values, or 16 in
package code.

## eval()

| Code | How it runs |
|---|---|
| a constant string: `eval('return 1 + 2;')` | parsed and compiled in place, at build time, in the scope of the call; a syntax error becomes a `ParseError` thrown where `eval` is called |
| code produced at build time by a hook (twig templates, `extra.phpn.eval`) | compiled in as an eval unit; `eval()` finds the unit by its code |
| anything else, with the [interpreter](#the-eval-interpreter) linked in | interpreted, in the scope of the call |
| anything else, without it | `Error: eval(): this code was not compiled into the program ...` |

Eval units run in the scope of the `eval` call, like a dynamic include. When the code a program builds at run time
differs from a compiled unit **only in the names of the classes, interfaces and traits it declares** (twig names a
template class after a hash of the template name and the environment options), the unit runs and the names the code
declares become aliases of the compiled classes.

### Twig

When `twig/twig` is installed, `phpn build` runs a build hook under the PHP that runs phpn: it loads the project's
`vendor/autoload.php`, compiles every template with Twig's own compiler (the copy in `vendor/`, so the generated code is
exactly what Twig produces at run time) and phpn compiles the template classes in. At run time Twig finds the template
class already declared and does not call `eval()` at all.

Templates are found without configuration in `templates/` (a `FilesystemLoader` with the project root as its root
path). Otherwise configure the loader paths and environment options:

```json
{ "extra": { "phpn": { "twig": { "paths": ["templates"], "options": { "autoescape": "html" } } } } }
```

(`"paths": {"admin": ["admin/templates"]}` adds a namespace, `@admin/...`.)

or point to a PHP file that returns the `Twig\Environment` the program uses (its loader, extensions and options),
which is needed when the program registers its own filters, functions, tests or extensions:

```json
{ "extra": { "phpn": { "twig": { "environment": "config/twig.php" } } } }
```

Twig needs every filter, function, test and tag a template uses when it compiles the template. With the default
loader, templates that use only Twig's built-in ones compile; a template that uses a filter the program adds
(`$twig->addFilter(new TwigFilter(...))`) is skipped with a warning at build time, so the program must build its
environment in a file that the build hook can load too:

```php
<?php // twig.php: used by the program (`$twig = require __DIR__ . '/twig.php';`) and by the build hook
require_once __DIR__ . '/vendor/autoload.php';
$twig = new Twig\Environment(new Twig\Loader\FilesystemLoader(__DIR__ . '/templates'), ['autoescape' => 'html']);
$twig->addFilter(new Twig\TwigFilter('shout', fn (string $s) => strtoupper($s) . '!'));
return $twig;
```

Template names can be listed with `"templates": [...]`; by default
every file of the loader's paths is compiled. `"twig": false` turns the hook off.

Templates created at run time from a string (`$twig->createTemplate($source)`) and templates that exist only at run
time (a database loader) are compiled by Twig when the program runs; the PHP code Twig generates for them runs in the
[eval() interpreter](#the-eval-interpreter), which `createTemplate()` in the program's code links in automatically.
Without the interpreter (`"eval": "off"`) rendering them throws the `eval()` error above.

### Other eval code

A project can produce eval code at build time itself: `extra.phpn.eval` names a PHP file that returns a list of code
strings (run with the project's `vendor/autoload.php` when there is one). Each string is compiled in as an eval unit.

```json
{ "extra": { "phpn": { "eval": "build/eval-codes.php" } } }
```

```php
<?php // build/eval-codes.php
return [
    'return strtoupper($name);',
    'class Generated' . md5('x') . ' { public function hi() { return "hi"; } }',
];
```

## The eval() interpreter

For code that exists only at run time (built from input, read from a database, a template compiled by Twig at run
time), phpn can link an interpreter into the program. phpn's own lexer, parser and name resolver (PHP, compiled into
the program by phpn) turn the code into phpn's AST, which `runtime/mod_interp.c` compiles to register bytecode and runs
with the same runtime functions the compiled code uses (see [How it runs](#how-it-runs)). Constant code and build-time
eval units are still compiled; only the rest is interpreted.

It is linked in when:

- `phpn.json` says so: `{ "eval": "interpreter" }` (`"eval": "off"` never links it);
- or, by default, when the program's own code (not a package's) calls `eval()` with code that is not known at build
  time, or calls `->createTemplate(` (Twig). The build prints a warning naming the call; set `"eval"` to silence it.

Package code alone does not link it (package `eval()`s usually have a build-time form, such as the Twig hook), nor does
a project that lists its eval code for the build (`extra.phpn.eval`). A program without the interpreter is exactly as
before: none of it is in the binary.

Interpreted code and compiled code work together both ways:

```php
function compiled_twice(int $v): int { return $v * 2; }
abstract class Base { abstract public function area(): float; public function describe() { return static::class . ' ' . $this->area(); } }

$n = (int)$argv[1];
eval("function add$n(int \$a, int \$b = 10): int { return \$a + compiled_twice(\$b); }");
echo ("add$n")(1), "\n";                    // compiled code calls an interpreted function by name

eval("class Square$n extends Base {
    public function __construct(private float \$side) {}
    public function area(): float { return \$this->side ** 2; }
}");
$cls = "Square$n";
echo (new $cls(3))->describe(), "\n";       // an interpreted class extends a compiled one; compiled code calls it

$total = 0;
$list = [3, 1, 2];
eval('foreach ([1, 2, 3] as $v) { $total += $v; } sort($list);');  // the caller's variables, by-reference builtins
```

- **Scope.** The code runs in the scope of the `eval()` call: it reads and writes the caller's variables (and creates
  new ones the caller sees after the call), `$this`, `self::`/`static::` and private members of the class it runs in.
  `global`, `static` variables, `compact()`, `extract()`, `get_defined_vars()` and `$$name` work.
- **Functions.** Interpreted code calls compiled functions, builtins and methods directly, with named arguments,
  spreads, by-reference parameters (`sort($a)`, `preg_match(..., $m)`, compiled `function f(&$x)`) and defaults.
  Functions it declares are found by name from compiled code (`$name()`, `call_user_func()`, `array_map('f', ...)`,
  `function_exists()`, `is_callable()`). With `"eval": "interpreter"` in `phpn.json`, a direct call in compiled code
  to a function the program does not declare (`ev_fn()`) is looked up when it runs; when the interpreter is linked in
  automatically, such a call stays a build error (it is most likely a typo), and code calls the function by name.
  Its closures are ordinary `Closure` values.
- **Classes.** Classes, interfaces and traits it declares are real runtime classes: compiled code instantiates them,
  calls their methods (each interpreted method gets one of a pool of 4096 C entry points), reads their properties,
  constants and static properties, and `instanceof` works. They may extend compiled classes and implement compiled
  interfaces. `new $name`, `$name::m()` and `instanceof $name` reach them from compiled code; with
  `"eval": "interpreter"` in `phpn.json`, `new X`, `X::m()`, `X::C` and `instanceof X` for a class the program does not
  declare are also looked up when they run.
- **Statements and expressions:** everything the compiler supports except `goto`, enums, `declare`, references stored
  in arrays or properties (`$a[0] = &$x` stores a copy) and return by reference. Generators (`yield`, `yield from`,
  `send()`, `getReturn()`), exceptions with `finally`, `match`, closures with `use (&$x)`, arrow functions, first-class
  callables, nullsafe calls, list destructuring and nested `eval()` work. A syntax error is a `ParseError`.
- **Files made at run time.** With the interpreter linked in, an `include` / `require` of a file that was not compiled
  in (a template cache written at run time, such as a compiled Blade view) reads the file and interprets it in the
  including scope, instead of failing. `include_once` remembers the files by real path. Variables that `extract()`
  creates in a compiled function that the function does not name itself are kept for the included code, so the usual
  `extract($data); include $view;` pattern works. `__FILE__` and `__DIR__` in such a file are those of
  `eval()'d code`.
- **Parsing** happens once per distinct code string; the parsed code is kept for the life of the program.

Cost: about 1.7 MB more binary (a hello world grows from 0.22 MB to 1.9 MB on x86-64 Linux; most of it is the
compiled parser, and every builtin function stays linked in because interpreted code can call any of them), and a few more seconds of build time. On the web target the interpreter makes the program an
ASYNCIFY build (interpreted generators run on emscripten fibers), which is larger and somewhat slower than a build
without it.

### How it runs

Each function, method, closure and top-level code string is compiled, the first time it runs, from the AST to compact
register bytecode, which is kept for the life of the program:

- **Registers.** A frame is one array of 16-byte values: the local variables (each a fixed slot, found at compile
  time), then temporaries, then the code's constants. A variable that becomes a reference (`&`, `global`, `static`,
  a by-reference parameter, a `use (&$x)` capture) holds a pointer to a shared box; `$$name`, `extract()` and
  `get_defined_vars()` still find variables by name.
- **Dispatch.** Computed `goto` with GCC and Clang; a `switch` elsewhere (MSVC, or `-DPHPN_VM_SWITCH`).
- **Compile-time work.** Constant expressions are folded; comparisons feed conditional jumps directly; a chain of
  `.` builds one string; calls to functions are resolved once (compiled functions and builtins are called through
  their C entry points, interpreted ones directly).
- **Fast paths.** Integer and float arithmetic and comparisons, packed-array reads, appends and `foreach`,
  string-keyed reads with a precomputed hash, `.=` on a string the variable owns (appended in place), array
  literals of constants built once, and call arguments computed straight into their slots.
- **Generators.** A generator with no `yield` inside a `try` and no `yield from` runs on its consumer's stack (its
  frame is a heap block; a `yield` returns from the VM loop and resuming re-enters it), with no stack switch; the
  others run on a stack of their own, as compiled generators do.
- **Inline caches.** Each property access, method call and static call keeps the slot / method it found for the last
  classes it saw; a method call to an interpreted method skips the C entry point.
- **Fallback.** The few constructs the bytecode does not cover run in the original AST interpreter, on the same frame.

Measured with `bench/interp` (each program builds its workload as a string and `eval()`s it, so all of it runs in the
interpreter; CPU time of the whole process, startup included, median of 5 runs, x86-64 Linux; PHP without JIT; "before"
is the AST interpreter this replaced):

| program | what it does | PHP 8.3 | PHP 8.6 | phpn before | phpn |
|---|---|---:|---:|---:|---:|
| fib | recursive `fib(27)` | 48 ms | 40 ms | 180 ms | **34 ms** |
| loops | nested integer and float loops, `%`, `&`, `if` | 61 ms | 52 ms | 309 ms | **45 ms** |
| strings | `.=` and interpolation, `explode()`, `strtoupper()`, `ord()`, `md5()` | 72 ms | 67 ms | 117 ms | **36 ms** |
| arrays | appends, indexed reads, `foreach`, string-keyed counters, `rsort()`, nested appends | 110 ms | 101 ms | 382 ms | **105 ms** |
| objects | `new`, properties, method chains, an interpreted class extending a compiled one | 104 ms | 145 ms | 736 ms | **135 ms** |
| twig | a `createTemplate()` template (loop, filters, arrow functions, a macro) rendered 3000 times | 292 ms | 286 ms | 1027 ms | **452 ms** |

![eval() interpreter speed relative to PHP 8.3](../screenshots/interp-speed.png)

Code that is mostly arithmetic, loops, strings and arrays runs as fast as PHP 8.3 or faster. Since this table was
made, calls, generators and call arguments got faster: object-heavy code and the Twig template now run about as fast
as PHP 8.6 (see the [performance notes](../internals/performance.md#interpreter-round-generators-and-call-arguments-december-2026)).
Code compiled ahead of time is several times faster than either: use the build-time forms (`extra.phpn.eval`, the
Twig hook) where they apply.
`php bench/interp/run.php` reruns the table; `php bench/interp/chart.php` redraws the chart.

Not supported in interpreted code: compiled traits (a class declared by `eval()` can use traits declared by `eval()`
only), typed property checks (types of interpreted properties are not enforced), `declare(strict_types=1)`, and the
by-reference parameters of the few builtins phpn compiles specially (the `$count` of `str_replace()` /
`preg_replace()`).

## Limits

- Variables that the type inference would keep as native `int` / `float` cannot be shared with included code, so a
  function that contains a dynamic `include` or a non-constant `eval` keeps all its locals as generic values (as with
  `$$name`).
- An included file is compiled once for all the places that include it. A file whose code depends on the including
  scope in a way that does not compile (for example it uses `$this` and is included outside a class) becomes a function
  that throws `Error` when it runs.
- `extract()` assigns the variables that the function uses (and, in a function with a dynamic include or `eval()`,
  every other one, for the included code); with `EXTR_SKIP` a variable holding `null` counts as unset. `EXTR_REFS` is not supported.
- Every compiled-in file adds to the build time and the binary: restrict broad patterns with `extra.phpn.include`.
