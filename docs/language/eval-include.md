# eval() and dynamic include

phpn compiles a program ahead of time: there is no PHP interpreter in the binary. Code that PHP loads at run time
(`include $path`, `eval($code)`) therefore has to be found **at build time** and compiled in. This page describes how
phpn finds it and what happens when a program asks for code that was not compiled in.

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
and its `return` value is the value of the `include`. `include_once` / `require_once` remember a file by its real path,
shared with the static includes of the same file.

At run time the path is resolved as PHP does (absolute, or relative to the working directory, then to the including
file's directory) and normalized (`..`, `.`, symlinks). `file_exists()`, `is_file()` and `is_readable()` are true for a
compiled-in file even when it is not on disk, so a program can be moved without its sources.

When the path names no compiled file:

| Situation | `include` | `require` |
|---|---|---|
| no such file | PHP's warnings (`Failed to open stream`, `Failed opening ... for inclusion`), returns `false` | the same warning, then `Error: Failed opening required '...'` |
| the file exists on disk but was not compiled in | warning that names `extra.phpn.include`, returns `false` | `Error` with the same explanation |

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
| anything else | `Error: eval(): this code was not compiled into the program ...` |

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

Not supported: templates created at run time from a string (`$twig->createTemplate($source)`) and templates that exist
only at run time (a database loader). Rendering them throws the `eval()` error above.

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

## Limits

- Variables that the type inference would keep as native `int` / `float` cannot be shared with included code, so a
  function that contains a dynamic `include` or a non-constant `eval` keeps all its locals as generic values (as with
  `$$name`).
- An included file is compiled once for all the places that include it. A file whose code depends on the including
  scope in a way that does not compile (for example it uses `$this` and is included outside a class) becomes a function
  that throws `Error` when it runs.
- `extract()` assigns the variables that the function uses; with `EXTR_SKIP` a variable holding `null` counts as
  unset. `EXTR_REFS` is not supported.
- Every compiled-in file adds to the build time and the binary: restrict broad patterns with `extra.phpn.include`.
