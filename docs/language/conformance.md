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

php-src 8.6 test files; *before* is the state when the runner was added, *first fixes* and *now* the states after the
first two rounds of fixes listed below (whole directories; the third round's sampled run follows). Each rate is pass / (pass + fail); skipped tests are not counted. The tests run
counts are those of the last run.

| Directory | Tests run | Before | First fixes | Now |
|---|---|---|---|---|
| `Zend/tests` (with subdirectories) | 5479 | 32.6% | 41.6% | 43.5% |
| `tests/lang` | 274 | 61.7% | 75.2% | 77.7% |
| `ext/standard/tests/array` | 816 | 66.3% | 81.9% | 83.1% |
| `ext/standard/tests/strings` | 681 | 55.8% | 61.2% | 61.7% |
| `ext/standard/tests/math` | 160 | 49.7% | 65.4% | 76.9% |
| total | 7410 | 39.9% | 49.6% | 51.5% |

In the first round two subdirectories of `Zend/tests` moved the most: `Zend/tests/fibers` from 0.8% to 37.2% and
`Zend/tests/attributes` from 25.5% to 41.7%. 366 tests are skipped now (SAPI sections, extensions phpn does not have,
ini settings it cannot honour); the tests that set `zend.assertions`, `zend.exception_ignore_args` or
`zend.exception_string_param_max_len` run since the second round, as the build takes these settings.

### Third round: a sample over more extensions

The third round measured a wider set of directories: every test of `tests/lang`, `ext/standard/tests/math`,
`ext/json`, `ext/pcre` and `ext/ctype`, and every fifth test (in sorted path order) of `Zend/tests`,
`ext/standard/tests` (the rest of it, `array` and `strings` included), `ext/spl`, `ext/date` and `ext/mbstring`
(3131 tests). *Before* is the state before the round, *after* the state with its fixes; both runs used the same
sample, `-O1`, and php-src 8.6.0. Rate = pass / (pass + fail).

| Directory | Tests | Skipped | Before | After |
|---|---|---|---|---|
| `Zend/tests` (1 in 5) | 1145 | 60 | 47.5% (515) | 48.7% (528) |
| `tests/lang` | 294 | 20 | 78.1% (214) | 78.8% (216) |
| `ext/standard/tests` (1 in 5, `math` all) | 950 | 154 | 54.4% (433) | 59.4% (473) |
| `ext/spl/tests` (1 in 5) | 165 | 6 | 33.3% (53) | 45.9% (73) |
| `ext/json/tests` | 111 | 3 | 82.4% (89) | 82.4% (89) |
| `ext/date/tests` (1 in 5) | 149 | 2 | 48.3% (71) | 48.3% (71) |
| `ext/pcre/tests` | 177 | 12 | 62.4% (103) | 64.2% (106) |
| `ext/mbstring/tests` (1 in 5) | 91 | 28 | 6.3% (4) | 7.9% (5) |
| `ext/ctype/tests` | 49 | 1 | 0.0% (0) | 100.0% (48) |
| total | 3131 | 286 | 52.1% (1482) | 56.6% (1609) |

Within `ext/standard/tests`: `strings` 59.0% to 67.9%, `file` 25.9% to 37.5%, `general_functions` 41.9% to
55.8%; `array` (86.7%) and `math` (76.2%) did not move. `ext/spl/tests/ArrayObject` (in the sample) went from 14.3%
to 76.2%. 128 tests went from fail to pass and none from pass to fail (`ext/pcre/tests/cache_limit.phpt` ran past
the 10 s timeout on a loaded machine; it passes with `--timeout 30`).

The failures by kind (the same 3131 tests):

| Kind | Before | After |
|---|---|---|
| output: different values | 458 | 428 |
| missing diagnostic (a warning, deprecation or exception PHP raises) | 262 | 250 |
| undefined function or method at run time | 216 | 141 |
| different diagnostic or exception message | 129 | 126 |
| unexpected diagnostic or exception | 120 | 124 |
| compile error: a declaration or signature check | 89 | 88 |
| class not found at run time | 25 | 19 |
| compile error: syntax | 18 | 18 |
| compile error: class or interface not found | 12 | 11 |
| timeout / output limit / crash | 28 | 24 |
| output: object ids only | 6 | 7 |

### Fourth round: processes, streams, mbstring, CSV

The fourth round worked on four groups: processes and streams (`proc_open` with pipes, `cwd`, `env` and the array
command form, `proc_get_status`, `proc_close`, `proc_terminate`, `stream_socket_pair`, user stream wrappers through
`stream_wrapper_register`, `stream_get_wrappers`, `php://memory` and `php://temp`); mbstring; `fgetcsv`, `fputcsv`,
`str_getcsv` and the CSV methods of `SplFileObject` / `SplTempFileObject` with the PHP 8.6 `$escape` deprecation; and
`ArrayObject` over an object with private or protected properties. On Windows `proc_open` uses `CreateProcess`
(through `cmd.exe` unless `bypass_shell` or the array form is used) with anonymous pipes, and `stream_socket_pair`
is a loopback TCP connection; on the web target `proc_open` and `stream_socket_pair` warn that processes or sockets
are not supported on the web target and return false.

The mbstring engine was rebuilt: its conversion tables are generated from the reference PHP by
`tools/gen-mbstring.php` into `runtime/mbdata.h` (libmbfl is not vendored), and the search functions (`mb_strpos`
and its family, `mb_strstr`, `mb_substr_count`), `mb_strcut`, `mb_str_split`, case mapping (final sigma) and
`mb_detect_encoding` follow libmbfl's byte-level rules. The `mb_ereg*` family, `mb_split`, the MIME header
functions, `mb_convert_kana`, `mb_convert_variables`, `mb_parse_str`, `mb_get_info` and `mb_language` live in a new
`mbstring` module (`lib/mbstring.php`); `mb_ereg*` maps Oniguruma's Ruby syntax onto PCRE. `array_pop` now removes
the last element in place in O(1), which several encoding tests needed to finish within the timeout.

The same sample as the third round (3130 tests; *before* is the state at the start of this round, which already had
other work merged after the third round):

| Directory | Tests | Skipped | Before | After |
|---|---|---|---|---|
| `Zend/tests` (1 in 5) | 1145 | 60 | 50.8% (551) | 50.8% (551) |
| `tests/lang` | 294 | 20 | 78.8% (216) | 78.8% (216) |
| `ext/standard/tests` (1 in 5, `math` all) | 949 | 151 | 60.4% (482) | 61.9% (494) |
| `ext/spl/tests` (1 in 5) | 165 | 6 | 45.9% (73) | 47.8% (76) |
| `ext/json/tests` | 111 | 3 | 82.4% (89) | 82.4% (89) |
| `ext/date/tests` (1 in 5) | 149 | 2 | 48.3% (71) | 48.3% (71) |
| `ext/pcre/tests` | 177 | 12 | 65.5% (108) | 64.2% (106) |
| `ext/mbstring/tests` (1 in 5) | 91 | 28 | 7.9% (5) | 71.4% (45) |
| `ext/ctype/tests` | 49 | 1 | 100.0% (48) | 100.0% (48) |
| total | 3130 | 283 | 57.7% (1643) | 59.5% (1695) |

55 tests went from fail to pass (40 in mbstring, 5 in `ext/standard/tests/file`, 5 in `streams`, 3 in
`SplFileObject`, 2 in `general_functions`). The two `ext/pcre` tests that read as pass to fail are load effects:
`cache_limit.phpt` ran past the 10 s timeout and `bug72685.phpt` passes when run alone. (`tests/lang/foreachLoop.009.phpt`
also failed in the sample run; the in-place `array_pop` cleared the slot a by-reference `foreach` still read, which
is fixed, so the table counts it as passing.)

The whole `ext/mbstring/tests` directory (453 tests, 131 skipped): 10.6% (34 pass, 288 fail) before, 69.6% (224
pass, 98 fail) after.

A follow-up on mbstring made the stateful encodings (the ISO-2022-JP family with CP50220/1/2 and ISO-2022-JP-KDDI,
ISO-2022-KR, HZ, UTF-7, UTF7-IMAP), the mobile emoji encodings and SJIS-mac's multi-code-point characters decode,
encode and check as PHP does; `mb_strcut` on a stateful encoding re-encodes the cut as PHP does;
`mb_encode_mimeheader` folds lines as PHP does; `mb_detect_encoding` weighs code points as PHP does (with an
approximation of PHP's table of rare code points); and `mb_convert_encoding` / `mb_convert_variables` warn about
objects and other types. The whole directory went from 69.6% (224 pass, 98 fail) to 77.6% (250 pass, 72 fail).

A third mbstring round added the last encodings: GB18030 (four-byte codes, the 2022 mapping of GB18030-2022),
EUC-TW (CNS 11643 planes 1, 2 and 14) and JIS X 0213 (EUC-JP-2004, SJIS-2004, ISO-2022-JP-2004, with the code
points that combine into one character). Their tables are generated from php-src's libmbfl headers
(`tools/gen-mbstring.php --cjk`) into `runtime/mbdata_gb18030.h`, `mbdata_cns.h` and `mbdata_jis2004.h`; each is a
module of its own, linked only when the program names the encoding (or lists the encodings), and the encoders invert
the decode tables at run time instead of storing a second table. An exhaustive comparison with PHP 8.6 (every code
point up to U+2FFFF, every two-byte input, the four-byte GB18030 ranges and the ISO-2022-JP-2004 escapes) gives
identical output. The same round ported `mb_convert_kana`, `mb_decode_mimeheader` and the numeric entity functions
from PHP, used PHP's exact table of rare code points in `mb_detect_encoding`, let UCS-4 and UCS-2 pass any value as
PHP does, and fixed SJIS-win, UUENCODE, Turkish case mapping, the ArmSCII-8 encoder, `mb_ereg` duplicate group names
and POSIX basic syntax, and the messages of type errors in `mb_*` functions (now reported as from a built-in
function). The whole directory went from 77.6% (250 pass, 72 fail) to 88.8% (286 pass, 36 fail).

Program size: hello world is unchanged (350,344 bytes); a program that calls `mb_convert_encoding` shrank from
1,071,272 to 1,058,984 bytes (EUC-TW's table left the core tables; the rare code point table, about 5 KB, joined
them). Naming an encoding adds about 16 KB for GB18030, 49 KB for EUC-TW and 25 KB for the JIS X 0213 family.

A fourth mbstring round added `memory_limit` and the mbstring ini settings. `ini_set('memory_limit', ...)` sets a
limit the collector checks where the heap takes new memory (the allocation slow path, a large block that grows, and
mbstring's scratch buffers); past it a full collection runs first, and what is still over the limit ends the
program with PHP's "Allowed memory size of N bytes exhausted (tried to allocate M bytes)". A program without a limit
pays one comparison on the slow path. `internal_encoding`, `input_encoding`, `output_encoding`,
`mbstring.internal_encoding`, `mbstring.language` (with its default detect order), `mbstring.substitute_character`,
`mbstring.detect_order` and `mbstring.strict_detection` follow PHP's handlers (warnings, deprecations, refusals), and
`tools/phpt.php` now applies them and `memory_limit` from a test's `--INI--`. `mb_ereg_replace` / `mb_split` match in
one pass when no match is empty (the subject's UTF-8 was checked again for every match). The whole directory went
from 88.5% (285 pass, 37 fail, 131 skipped) to 96.1% (369 pass, 15 fail, 69 skipped). Outside mbstring, of the 177
tests in `Zend/tests`, `ext/standard`, `ext/json`, `ext/pcre`, `ext/spl`, `ext/date` and `tests` that set
`memory_limit`, 85 went from fail to pass (the `oom_*` tests, `wordwrap_memory_limit_*`, fibers out of memory) and
one passing test now fails (`ext/standard/tests/streams/bug78902.phpt`: a read filter takes the rest of the stream in
one piece, which is over its 2 MB limit). Hello world got 9 KB smaller: the ini table keeps its values on the heap.

The remaining mbstring failures are mostly:

- references: `mb_convert_variables` / `mb_convert_encoding` on arrays that hold references or contain themselves
  (`bug26639`, `bug81011`, `gh16261`, `mb_check_encoding_array`, `mb_convert_encoding_array2`, `gh20836`);
- Oniguruma: the stack and retry limits (`mbregex_stack_limit*`, `retry_limit`), error messages and patterns PCRE
  rejects (`bug72710`, `bug78559`);
- `oom_buf_growth` (it sizes its padding from `memory_get_usage()`, which counts garbage phpn has not collected yet),
  `bug54494` (`header()`);
- `mb_strcut` on invalid input in a stateful encoding where PHP keeps a stray escape or NUL.

`iso8859_encodings.phpt` ran past the 10 s timeout on the loaded machine of the full run; it passes when run alone.

### Fifth round: compile-time checks of the Zend engine

The fifth round ran the whole of `Zend/tests` (5723 tests, 244 skipped) and grouped the failures by cause. The
largest groups at the start of the round:

| Cause | Tests |
|---|---|
| output differs for another reason (each cause small) | 719 |
| a compile-time `Fatal error` PHP raises and phpn does not | 621 |
| the text of an uncaught exception differs | 260 |
| a different or unexpected exception | 103 |
| a missing `Warning` | 72 |
| a diagnostic with different text | 71 |
| `var_dump()` / `print_r()` of a closure | 67 |
| a missing `Deprecated` | 64 |

The round worked on the compile-time checks: the signatures of magic methods (argument counts, by-reference
arguments, `static`, visibility, parameter and return types, `#[\NoDiscard]` on `void`), the magic methods and
properties an enum may not have, `Throwable` / `UnitEnum` / `BackedEnum` implemented by the wrong kind of class, an
interface implemented twice, final class constants and constants inherited ambiguously or with a weaker visibility,
the PHP 8.4 and 8.6 deprecations of `_`, `let`, `is` and `readonly` as names, keywords as labels, constant and function
names, and `$this` as a `foreach` variable. It also added PHP's dump of closures and compound assignments to magic
properties (`$o->p .= 'x'` and `$o->p++` through `__get` and `__set`).

Whole `Zend/tests`: 53.6% (2935 pass, 2544 fail) before, 57.1% (3128 pass, 2351 fail) after; 193 tests went from
fail to pass and none from pass to fail. By directory: `magic_methods` 68 to 110 of 161, `enum` 85 to 115 of 149,
`deprecated_identifiers` 2 to 26 of 26, `return_types` 39 to 55 of 86, `first_class_callable` 22 to 37 of 71, `exit`
5 to 17 of 24, `closures` 55 to 71 of 138, `errmsg` 28 to 36 of 52, `constants` 52 to 59 of 93. The missing
compile-time errors went from 621 to 518 and the closure dumps from 67 to 29.

The `Zend/tests` part of the sample of the third round (the other directories were not run again):

| Directory | Tests | Skipped | Before | After |
|---|---|---|---|---|
| `Zend/tests` (1 in 5) | 1145 | 60 | 50.8% (551) | 54.4% (590) |

### Sixth round: syntax, constant expressions and runtime errors

The sixth round started from the fifth round's 57.1% of `Zend/tests` and grouped the remaining failures again. It
worked on these groups:

- **Syntax**: dynamic class constant fetch `Foo::{expr}`; heredoc and nowdoc with `\r` / `\r\n` line ends and PHP's
  errors for an unterminated heredoc, mixed tabs and spaces and a body indented less than its closing marker;
  `declare` blocks in both forms; `__halt_compiler()` with `__COMPILER_HALT_OFFSET__`; PHP's parse errors for
  group `use` with a stray comma and for `"$a['x']"`.
- **Compile-time checks**: constant expressions that may not hold `new` (class constants, property defaults), a
  dynamic class name, `static`, an `(object)` cast, an empty array element or a dynamic first-class callable;
  writing to a function or method return value; `case` outside an enum; enum backing union types; `catch (self)`;
  reserved class names; `final abstract`; `Iterator` with `IteratorAggregate`; closures that `use` an auto-global or
  one variable twice.
- **Run-time errors**: string offsets used as arrays, objects or references; `new Closure`, `new Generator` and
  other internal-only classes; throwing a non-`Throwable`; `Generator::getReturn()` before the generator ran; a
  by-reference parameter given a value by `call_user_func_array()` or `array_reduce()`; TypeErrors of calls an
  internal function makes (without "called in"); `[internal function]` frames of fibers in stack traces.
- **Library**: `highlight_string()`, `highlight_file()`, `php_strip_whitespace()`, `get_declared_classes()` /
  `_interfaces()` / `_traits()`, the `$offset` and `$length` of `file_get_contents()`, `getAttributes()` on every
  reflection target, and the error classes of `eval()` of a literal string.
- **ext/standard**: `feof()` before the first read and after a seek, `copy()` of a file onto itself, the PHP 8.3
  warnings of `unserialize()` (bad data, extra data), the deprecation of `Serializable` without `__serialize()`, and
  dynamic includes through a variable assigned once (`$file_path = __DIR__; require $file_path . "/file.inc";`, the
  form most `ext/standard` tests use).

The runner had a bug: when it applied a test's INI settings it put them on the first line of the test and removed
the line break after `<?php`, which moved every later line up by one, so each diagnostic of such a test named the
wrong line. It now keeps the line break; some of the round's gain comes from that fix.

Whole `Zend/tests` (5723 tests, 244 skipped): 57.1% (3128 pass, 2351 fail) before, 62.3% (3413 pass, 2066 fail)
after, 285 more passing tests; of the 2806 tests also run at the start of the round, none went from pass to fail.
The machine was too loaded for one run of the whole directory, so it was run in parts: every test on the tree as it
stood before the last `ext/standard` fixes, then again the 529 tests those fixes can touch (includes, streams,
`unserialize()`, `Serializable`, `array_walk()`). By directory (the files directly in it), after the round:
`heredoc_nowdoc` 55 of 61 (42 before), `constants` 51 of 67, `constexpr` 24 of 39, `fibers` 70 of 121,
`generators` 123 of 166, `closures` 70 of 119, `attributes` 25 of 38.

Whole `ext/standard/tests` (4055 tests, 678 skipped), measured the same way before and after the round: 58.3%
(1969 pass, 1408 fail) before, 61.1% (2064 pass, 1313 fail) after. Most of the gain is in `file` (dynamic includes
of `file.inc` through `$file_path`, `feof()`), `math` (`allowed_rounding_error.inc`), `serialize` and `strings`.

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

The second round (each has a differential test in `tests/cases/83_*.php`):

- **Return by reference**: `function &f()`, methods and closures that return by reference, `$x = &f()`, `return f()`
  passing a reference on, `&__get` (`$obj->magic[] = 1` and `$x = &$obj->magic` reach the storage `__get` returns;
  a `__get` that returns by value gives PHP's "Indirect modification" notice) and `foreach (f() as &$v)`, with PHP's
  notices for values assigned or returned by reference.
- **Stack traces**: the `args` of each frame and their rendering in `getTraceAsString()` (`zend.exception_ignore_args`,
  `zend.exception_string_param_max_len`), `[internal function]` frames for callbacks that builtins call, the builtin's
  own frame (`#0 [internal function]: {closure}(1)`, `#1 file(3): array_map(Object(Closure), Array)`).
- **assert()**: `zend.assertions` (taken at build time, `-1` compiles assertions out, `0`/`1` switch at run time with
  PHP's `ini_set()` rules), `AssertionError` with the description or the expression's text, custom exception objects,
  `assert.exception`/`assert.warning`, assert in `eval()`.
- **precision / serialize_precision**: `ini_set()` / `ini_get()` / `ini_restore()` of both change `echo`, string
  conversion, `var_dump`, `var_export`, `json_encode` and `serialize` as in PHP.
- **Recursion**: `var_dump`, `print_r`, `var_export`, `json_encode` and `count(..., COUNT_RECURSIVE)` of recursive
  arrays and objects print `*RECURSION*` or give PHP's warning or error.
- **Arrays that contain themselves** (`$a[] = &$a`): the sort functions keep the reference, `serialize()` writes
  `R:` back-references (and `unserialize()` rebuilds references from `R:`), `array_walk_recursive()` throws "Recursion
  detected", comparisons (`==`, `===`, `<=>`) throw "Nesting level too deep - recursive dependency?".
- **By-reference functions called by name**: `$f = 'sort'; $f($a)` and `$g($x)` for a user function `g(&$x)` pass the
  variable by reference.
- **Typed properties**: `++`/`--` and compound assignments (`+=`, `*=`, ...) check the property's type (`TypeError`
  "Cannot increment property A::$i of type int past its maximal value", "Cannot assign float to property ..."), also
  on static properties; an int default of a `float` property is a float; a typed static property without a default is
  uninitialized until assigned ("Typed static property A::$s must not be accessed before initialization", `isset()` /
  `??` see it as unset, `$r = &A::$s` gives "Cannot access uninitialized non-nullable property ... by reference").
- **Property reads with magic methods**: operands such as `$a->x + $b->y` and `[$a->k => $b->v]` are read left to
  right (their `__get` calls run in that order); `isset()`, `empty()` and `??` on a missing property call `__isset`
  first and `__get` only when it returns true; the `__get` / `__set` recursion guards of a lazy proxy and its real
  instance are shared, and a proxy whose real instance has no such property runs its own magic method.
- **Static variables with any initializer** (PHP 8.3): `static $x = f();` runs the initializer when the statement is
  first reached.
- **Generators with by-reference parameters**: `function g(&$x) { ... yield ... }` changes the caller's variable,
  array element or property as it runs, also after the function that called it returned.
- **`ReflectionProperty::__toString()`**, `array_walk()` over an object (PHP's deprecation, by reference),
  `array_splice()` with an object as the replacement, `foreach` by reference over a lazy object.
- **`__destruct` timing**: destructors run when the last reference goes away (unset, reassignment, return, array
  element or property removal, temporaries), in PHP's order; `gc_collect_cycles()` destructs garbage cycles and
  returns PHP's count; at the end globals are released last to first, then the rest in creation order.
- **Builtins called by name**: a builtin called through a string, `call_user_func()` or as a callback with too few
  arguments throws `ArgumentCountError` ("strlen() expects exactly 1 argument, 0 given").
- **Yield by reference**: `function &gen()` (functions, methods, closures, `getIterator()`) yields references to
  variables, array elements, properties, static properties and what a function returning by reference returned;
  `foreach (gen() as &$v)` writes through them, with PHP's notice for values and its exception for a generator that
  yields by value; by-reference parameters of generator methods and closures, and `static` variables passed to them,
  stay shared with the caller (`Zend/tests/generators`: 101 to 110 of 187).
- **Property declarations**: PHP's compile-time fatal errors for a default value that does not match the type, a
  `void` / `never` / `callable` property, an incompatible redeclaration in a subclass (static, readonly, type) and
  incompatible properties of traits (`typed_properties_*`: 72 to 89 of 119).
- **Reflection of properties**: `getProperties()` in declaration order (static and instance mixed),
  `getStaticProperties()`, `get/setStaticPropertyValue()`, `getDefaultProperties()`, `ReflectionProperty::isInitialized()`,
  `getType()`, `hasDefaultValue()`, `getDefaultValue()`, `isReadOnly()`, `isDefault()`, dynamic properties of
  `ReflectionObject` (the 52 tests of `ext/reflection/tests` that use these: 2 to 24).

The third round (each has a differential test in `tests/cases/92_*.php`):

- **ctype**: `ctype_*()` take integers as PHP does (-128..255 as a character, other integers as their digits, with
  PHP 8.1's deprecation) under the C locale; `setlocale()` / `localeconv()`.
- **Files and streams**: stream contexts are resources with PHP's ids and options/params functions;
  `error_get_last()` / `error_clear_last()`; `include_path`; `fscanf()`; `dir()` and `Directory`; `chmod()`
  warnings; `ini_parse_quantity()`; `memory_reset_peak_usage()`.
- **parse_ini_string() / parse_ini_file()**: a port of the Zend INI scanner and parser (sections, `a[] =` and
  `a[k] =` entries, `${VAR}` and `${VAR:-fallback}`, constants, `| & ^ ~ !` expressions, the three scanner modes,
  PHP's syntax error messages).
- **Strings**: `strip_tags()` ported from PHP's state machine (comments, quotes in tags, `<?php` blocks, allowed tags
  as a string or an array), `similar_text()`, `strrchr()`, `substr_count()` offset and length, `count_chars()`,
  `str_shuffle()`, `convert_uuencode()` / `convert_uudecode()`, `get_html_translation_table()`, `parse_str()` key
  mangling, `preg_filter()`.
- **Deprecations of functions and constants** PHP 8.6 raises (`E_STRICT`, `DATE_RFC7231`, `SUNFUNCS_*`,
  `assert_options()` and its constants, the `mb_ereg*` family, ...).
- **Names**: a library class or function spelled in another case (`new Datetime`) loads its module; `Foo::class`
  keeps the spelling as written; `namespace\Foo` resolves against the current namespace.
- **Traces**: `debug_print_backtrace()`; `#[\SensitiveParameter]` (the argument is a `SensitiveParameterValue` in
  `getTrace()`); generator frames carry their arguments and the line the generator is suspended on, also through
  `yield from`; the attribute classes (`Attribute` with its flags, `AllowDynamicProperties`, `Deprecated`,
  `NoDiscard`, ...) exist at run time.
- **ArrayObject / ArrayIterator**: PHP's deprecation for an object as backing storage, offset type errors and
  conversions, "Modification of ArrayObject during sorting is prohibited", iterator class checks, sort callback and
  argument count errors, `ARRAY_AS_PROPS`, both serialization formats, and the `storage` member in `var_dump()`,
  `print_r()`, `var_export()`, `(array)` and `json_encode()`.
- **Unset properties**: reading a declared, untyped property after `unset()` calls `__get` / `__isset` or warns
  "Undefined property" (it threw the typed-property "must not be accessed before initialization" error).

The fifth round (each has a differential test in `tests/cases/95_zend_*.php`):

- **Magic methods**: PHP's compile-time checks of their signatures ("cannot take arguments", "must take exactly 1
  argument", "cannot take arguments by reference", static and non-static, the visibility warning, "Parameter #1 ($name)
  must be of type string when declared", "Return type must be bool when declared", no return type on `__construct` /
  `__destruct`, `#[\NoDiscard]` on a `void` magic method, the nullable `__debugInfo` deprecation). `$o->p .= 'x'`,
  `$o->p++` and the other compound assignments on a magic property call `__get` then `__set`.
- **Enums and interfaces**: "Enum X cannot include magic method", properties from a trait, `cases` / `from` /
  `tryFrom` declared by the enum, `Throwable` implemented by a class that does not extend `Exception` or `Error`,
  `UnitEnum` / `BackedEnum` implemented by the wrong kind of class, an interface implemented twice.
- **Class constants**: `final` constants (override, private final), constants inherited from two interfaces,
  the visibility a redeclared constant must keep.
- **Names**: the deprecations of `_`, `let`, `is` and `readonly` as class, class alias, function and constant names
  (PHP 8.4 and 8.6), at compile time and in `define()` / `class_alias()`; keywords as labels, `goto` targets, constant
  and function names give PHP's parse errors; `$this` as a `foreach` key or value.
- **Closures**: `var_dump()` and `print_r()` of a closure show its name, file, line, static variables, bound `$this`
  and parameters, and closures take object ids as other objects do; reading a property of a closure warns and
  writing one throws.

## Known gaps

The largest groups of the remaining failures:

- lazy objects (`ReflectionClass::newLazyGhost()` / `newLazyProxy()`: 195 of 228 tests pass; the rest test
  `debug_zval_dump()` or destructor details), `spl_autoload_register()`, `class_alias()` and `debug_print_backtrace()`;
- references inside arrays returned by array functions; references to properties in property hooks;
- errors PHP raises when a class is linked at run time (a class that uses traits with incompatible properties is
  rejected at compile time, so output before the class declaration is not printed); the type checks of property
  defaults that only constants defined at run time give;
- object ids that differ from PHP's numbering (PHP reuses the id of a freed object);
- the stack frame of a builtin whose own argument check fails before it calls a callback;
- tests that inspect the engine itself (opcache, GC counts, memory limits, stack limits);
- the file name of code run by `eval()` (`file(N) : eval()'d code`), `global ${expr}`, `declare(ticks)` with
  `register_tick_function()`, `ReflectionEnum`, and the checks of attribute arguments as constant expressions.
