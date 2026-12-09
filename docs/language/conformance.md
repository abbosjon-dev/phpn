# Conformance with PHP's own tests

PHP's source tree ships thousands of `.phpt` tests: a PHP script and the output PHP must produce. `tools/phpt.php`
compiles each of them with phpn, runs the binary and compares its output the way PHP's `run-tests.php` does. The
pass rate per directory shows how close phpn is to PHP 8.6 on the language and the standard library, and the list of
failures is where conformance work starts.

## Running the tests

The runner needs a php-src checkout (any directory with PHP 8.6's test files) and the reference PHP that
`tests/run.php` uses:

```bash
php tools/phpt.php --src ~/php-src Zend/tests tests/lang ext/standard/tests/array
php tools/phpt.php --src ~/php-src -j 8 --json out.json Zend/tests      # 8 tests at a time, results as JSON
php tools/phpt.php --src ~/php-src --filter '^Zend/tests/closures/' Zend/tests
php tools/phpt.php --src ~/php-src -v Zend/tests/foo.phpt               # the diff of each failure
php tools/phpt.php --report out.json --group                            # a saved run again, failures grouped
```

Paths are relative to `--src` (or `$PHPN_PHP_SRC`); a directory includes its subdirectories. The output is a table
with one row per directory (pass, fail, skip, the pass rate, and the same rate counted only over the tests the
reference PHP passes itself), followed by the failures with the first line that differs.

!!! warning
    The test files are PHP code that both phpn's binaries and the reference PHP execute. Only run the tests of a
    php-src checkout you trust, and never run its build scripts for this.

How a test is run:

- `--SKIPIF--` runs with the reference PHP; a `skip` result skips the test. Tests that need something phpn has no
  counterpart for are skipped too: a SAPI section (`--GET--`, `--POST--`, `--CGI--`, ...), an extension phpn does not
  have, or an ini setting phpn cannot honour.
- `--FILE--` is written next to the `.phpt` (as `run-tests.php` does, so relative includes work), compiled with
  `-O1` and run with a 10 second timeout.
- The output is compared with `--EXPECT--`, `--EXPECTF--` or `--EXPECTREGEX--` with `run-tests.php`'s rules.

Two environment variables make a phpn binary report errors the way the tests expect:

| Variable | Effect |
|---|---|
| `PHPN_DISPLAY_ERRORS=1` | warnings, notices, deprecations and fatal errors are printed on stdout as PHP's `display_errors=1` prints them (`\nWarning: msg in file on line N\n`) |
| `PHPN_LATE_ERRORS=1` | errors PHP raises only when the code runs (an undefined function, class or constant, a wrong argument count, ...) are thrown at that point instead of failing the build |

A compile error of phpn is shown the way PHP shows a compile-time fatal error (`Fatal error: msg in file on line N`).

## Results

php-src 8.6 test files; *before* is the state when the runner was added, *after* the state after the fixes listed
below. Each rate is pass / (pass + fail); skipped tests are not counted.

| Directory | Tests run | Before | After |
|---|---|---|---|
| `Zend/tests` (with subdirectories) | 5458 | 32.6% | 41.6% |
| `tests/lang` | 274 | 61.7% | 75.2% |
| `ext/standard/tests/array` | 816 | 66.3% | 81.9% |
| `ext/standard/tests/strings` | 681 | 55.8% | 61.2% |
| `ext/standard/tests/math` | 159 | 49.7% | 65.4% |
| total | 7388 | 39.9% | 49.6% |

Two subdirectories of `Zend/tests` moved the most: `Zend/tests/fibers` from 0.8% to 37.2% and
`Zend/tests/attributes` from 25.5% to 41.7%. 388 tests were skipped in both runs (SAPI sections, extensions phpn does
not have, ini settings it cannot honour).

## What was fixed

The most common causes of failure, fixed together with the runner (each has a differential test in
`tests/cases/82_*.php`):

- **Diagnostics PHP raises at run time**: undefined variables, array keys and properties in compound assignments
  (`$a['k'] .= 'x'`, `$o->p++`), `null` as an array offset (8.5 deprecation), constant redefinition, "next element is
  already occupied", objects compared with numbers, implicit float to int conversions that lose precision (`%`, `|`,
  `<<`, `~`), resources as array keys, `"${var}"` interpolation, implicitly nullable parameters, `return` in
  `finally`, duplicate static variables, invalid default values for typed parameters.
- **Builtin argument checks**: the arguments of builtin functions are checked against their declared types, as PHP's
  parameter parsing does (`TypeError` "must be of type int, string given", the "Passing null to parameter" deprecation
  and weak-mode coercion); callable parameters reject what cannot be called ("must be a valid callback, function "x"
  not found or invalid function name"); a function result passed to a by-reference parameter gives PHP's notice, a
  literal PHP's `Error`.
- **Callbacks**: the deprecated `"self::m"`, `["parent", "m"]` and `[$obj, "Parent::m"]` forms resolve as in PHP;
  a user callback called by a builtin with too few arguments names no call site ("1 passed and exactly 2 expected").
- **Fibers**: `Fiber` runs on its own stack (start, suspend, resume, throw, getReturn, `Fiber::getCurrent()`), on every
  target: the web target switches fibers as it switches generators (emscripten fibers with ASYNCIFY, or JSPI).
  `tests/cases/83_fiber_web.php` covers nested fibers, exceptions across a suspend, fibers inside generators and
  generators inside fibers, and collections while fibers are suspended (also under `PHPN_GC_STRESS=5`).
- **Attributes**: `#[\Override]` on properties, on methods that implement an abstract trait method, and `#[\Deprecated]`
  on traits.
- **Array functions**: `array_diff_uassoc`, `array_intersect_uassoc`, `array_udiff_assoc`, `array_uintersect_assoc`,
  `array_udiff_uassoc`, `array_uintersect_uassoc`; one-array calls of the callback forms; `array_sum` /
  `array_product` skip what cannot be added with PHP's warning; `range()` follows PHP 8.3's rules (single-byte strings,
  numeric strings, float steps and their errors); `array_column` reads object rows; `array_multisort` flag errors;
  `array_fill` size limit; `array_combine` key conversion; `strnatcmp` / `natsort` use PHP's algorithm (leading zeros,
  whitespace).
- **Syntax**: the `b"..."` binary string prefix; heredoc bodies that end in blank lines.

## Known gaps

The largest groups of the remaining failures:

- return by reference (`function &f()`), and references inside arrays returned by array functions;
- stack traces: the arguments of each frame and the `[internal function]` frames of callbacks;
- `var_dump` of closures and object ids that differ from PHP's numbering;
- the `precision` and `serialize_precision` ini settings (phpn always prints floats with PHP's defaults);
- `assert()` (compiled out, as in production PHP) and tests that inspect the engine itself (opcache, GC counts,
  memory limits, stack limits).
