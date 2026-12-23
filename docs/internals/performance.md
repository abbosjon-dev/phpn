# Performance

How fast is a phpn binary compared with running the same file with `php`? The suite in
[`bench/`](https://github.com/abbosjon-dev/phpn/tree/main/bench) answers this with sixteen small programs.
Short version: phpn is **4.5–5× faster on function calls and numeric loops**, **about 3× faster on objects and
method calls**, about **1.4–2× faster on arrays, formatting, JSON and an ORM-like workload**, and **about as fast as
PHP (0.8–1.4×) on code that is mostly string, regex and SQLite work done by builtins and libraries**. Overall
(geometric mean) phpn -O2 is **2.0× faster than PHP 8.6** and 1.6× faster than PHP 8.6 with the tracing JIT. The
WebAssembly build is slower than native PHP.

![Benchmark chart](../screenshots/bench.png)

## Running it

```bash
php bench/run.php                    # all programs, all engines found, 5 runs each
php bench/run.php --runs 9 --chart   # + docs/screenshots/bench.png (needs php-gd)
php bench/run.php --only fib,json --engines php,phpn-O2
php bench/run.php --no-wasm          # skip WebAssembly (each wasm build takes 10–20 s)
php bench/run.php --chart-only       # redraw the chart from bench/results.json
php bench/regress.php                # the CI regression check (see below)
```

The runner writes a markdown table to stdout and the raw numbers (every run, build time, binary size)
to `bench/results.json`.

## Programs

Each program ends by printing a checksum line. The runner first runs every engine once and compares
its stdout with `php program.php`; a mismatch is reported and marked in the table. All results below
produced identical output on all engines.

| Program | What it exercises |
|---|---|
| `fib` | recursive function calls: `fib(32)` five times |
| `mandelbrot` | nested loops, float arithmetic (600×400, 200 iterations) |
| `strings` | `.=` in a loop, `explode`, `strtoupper`, `str_replace`, `sprintf`, `md5`, `implode`, `crc32` |
| `arrays` | 300k ints: `sort`, assoc counting, `ksort`/`arsort`, `array_map`/`filter`/`unique`, `usort` with a closure |
| `binary_trees` | object allocation and method calls (classic binary-trees, depth 15) |
| `oop` | interface dispatch over two classes, getters, property updates, typed parameters, static properties |
| `format` | `number_format`, `sprintf('%10.3f…')`, `str_pad`, `htmlspecialchars`, interpolation, `$row['key']` reads, `implode` of floats |
| `regex` | `preg_match`, `preg_match_all`, `preg_replace`, `preg_split`, `preg_replace_callback` over a 120k-line log |
| `json` | `json_encode` / `json_decode` (arrays and objects) of 20k records, five rounds |
| `sqlite` | PDO + SQLite in memory: 100k prepared inserts in a transaction, aggregates, 50k lookups |
| `orm` | ORM-like workload with a large live heap (~200 MB): 20k customer and 80k order objects with line arrays in identity maps, queries with closures (`array_filter`, `usort`, `array_map`), updates over 6 rounds |
| `service` | a server-like run: a 150k-product catalog and 30k sessions stay live while 50k short requests build arrays, objects and strings that die at the end of each request (the garbage collector benchmark for the generational mode) |
| `props` | typed and untyped property reads and writes from inside and outside the class, `+=` and `++` on properties, nullable typed properties, `private(set)`, static properties |
| `calls` | method calls: instance, static, `static::`, private, final, through an interface, through `$this`, typed scalar parameters |
| `newobj` | `new` in a loop with constructor promotion, value objects (`withX()` copies), `stdClass` with dynamic properties, arrays of small objects |
| `dynamic` | closures bound to objects (`Closure::bind`, `fn` using `$this`), `instanceof`, `__get`/`__set`/`__isset`, `$obj->$name` |

## Engines

| Engine | Command |
|---|---|
| PHP | `php program.php` (CLI, opcache off — the CLI default) |
| PHP + JIT | `php -d opcache.enable_cli=1 -d opcache.jit=tracing -d opcache.jit_buffer_size=64M program.php` |
| phpn -O2 | `phpn build program.php -O2` (the default level), then `./program` |
| phpn -O3 | `phpn build program.php -O3` |
| phpn wasm | `phpn build program.php --target web` (`-O3`, the web default), run with `node` (`PHPN_WEB_NODE=1`) |

## Method

- Wall time is the **median** of N runs (N = 7 below). Runs are interleaved round-robin across engines
  (php, jit, O2, O3, wasm, php, jit, …), so background load hits every engine alike.
- Wall time, user+sys CPU time and **peak RSS** are measured per process by
  [`bench/tools/measure.c`](https://github.com/abbosjon-dev/phpn/tree/main/bench/tools/measure.c)
  (`fork` + `exec` + `wait4` rusage). Startup is included: about 15 ms for `php`, under 1 ms for a phpn
  binary, about 20 ms for `node`.
- Build time is not included in the run time (it is stored in `results.json`: about 0.5 s per program
  natively with the runtime objects cached, 2.5 s for the SQLite one, 10–20 s for wasm).
- One warm-up run per engine (the correctness check) is not counted.

## Machine

| | |
|---|---|
| CPU | Intel Xeon @ 2.10 GHz, 4 vCPUs (KVM virtual machine, shared with other builds) |
| Memory | 15 GB |
| OS | Linux 6.18 x86_64 (Ubuntu 24.04 userland) |
| PHP | 8.6.0 NTS CLI built from source (`-O2`, default flags), OPcache with the tracing JIT |
| C compiler | GCC 13.3.0 |
| node / emscripten | node 22.23, emcc 7.0.1 |

## Results

`php bench/run.php --runs 7 --chart` with PHP 8.6.0 as the reference (December 2026). Wall time, median of 7 runs
(ratio vs PHP without JIT; >1 is faster than PHP). The VM was shared with other builds during this run, so the
milliseconds are higher than in the PHP 8.3 run below; the ratios come from interleaved runs and are what to
compare:

| Program | PHP 8.6.0 | PHP + JIT | phpn -O2 | phpn -O3 | phpn wasm (node) |
|---|---:|---:|---:|---:|---:|
| fib | 716 ms | 272 ms (2.6×) | 154 ms (**4.6×**) | 133 ms (5.4×) | 502 ms (1.4×) |
| mandelbrot | 489 ms | 344 ms (1.4×) | 99 ms (**4.9×**) | 108 ms (4.5×) | 205 ms (2.4×) |
| oop | 528 ms | 247 ms (2.1×) | 170 ms (**3.1×**) | 160 ms (3.3×) | 657 ms (0.80×) |
| binary_trees | 989 ms | 721 ms (1.4×) | 324 ms (**3.1×**) | 335 ms (3.0×) | 730 ms (1.4×) |
| orm | 1758 ms | 1726 ms (1.0×) | 892 ms (**2.0×**) | 924 ms (1.9×) | 1715 ms (1.0×) |
| arrays | 575 ms | 528 ms (1.1×) | 344 ms (**1.7×**) | 329 ms (1.7×) | 759 ms (0.76×) |
| json | 583 ms | 580 ms (1.0×) | 351 ms (**1.7×**) | 300 ms (1.9×) | 600 ms (0.97×) |
| format | 374 ms | 356 ms (1.1×) | 262 ms (**1.4×**) | 266 ms (1.4×) | 485 ms (0.77×) |
| strings | 324 ms | 268 ms (1.2×) | 238 ms (**1.4×**) | 246 ms (1.3×) | 400 ms (0.81×) |
| regex | 358 ms | 322 ms (1.1×) | 317 ms (**1.1×**) | 302 ms (1.2×) | 1291 ms (0.28×) |
| sqlite | 458 ms | 500 ms (0.92×) | 555 ms (**0.83×**) | 476 ms (0.96×) | 1164 ms (0.39×) |
| **geometric mean** | 1.0× | **1.29×** | **2.01×** | **2.09×** | **0.86×** |

Peak RSS:

| Program | PHP 8.6.0 | PHP + JIT | phpn -O2 | phpn -O3 | phpn wasm (node) |
|---|---:|---:|---:|---:|---:|
| fib | 31.4 MB | 35.0 MB | 3.1 MB | 3.1 MB | 46.3 MB |
| mandelbrot | 31.1 MB | 35.0 MB | 3.1 MB | 3.2 MB | 47.5 MB |
| binary_trees | 42.2 MB | 46.7 MB | 42.8 MB | 42.9 MB | 101.6 MB |
| oop | 31.3 MB | 35.7 MB | 3.6 MB | 3.6 MB | 50.6 MB |
| orm | 194.5 MB | 198.9 MB | 213.1 MB | 211.1 MB | 285.3 MB |
| arrays | 67.0 MB | 71.3 MB | 83.9 MB | 84.2 MB | 172.9 MB |
| format | 70.6 MB | 74.8 MB | 77.2 MB | 77.4 MB | 141.0 MB |
| json | 146.6 MB | 150.8 MB | 197.7 MB | 197.1 MB | 215.7 MB |
| strings | 148.0 MB | 152.1 MB | 102.6 MB | 102.8 MB | 151.5 MB |
| regex | 167.2 MB | 171.4 MB | 216.8 MB | 216.9 MB | 335.8 MB |
| sqlite | 34.8 MB | 39.0 MB | 50.2 MB | 50.4 MB | 180.1 MB |

`sqlite` is the one program near or below 1× in this run; it was 1.3× in the PHP 8.3 run below and moves the most
between runs (most of its time is in SQLite itself, the same C code for every engine).

### Previous run: PHP 8.3.6

`php bench/run.php --runs 7 --chart` with PHP 8.3.6 (December 2026, after the second performance round). Wall time, median of 7
runs (ratio vs PHP without JIT; >1 is faster than PHP):

| Program | PHP 8.3.6 | PHP + JIT | phpn -O2 | phpn -O3 | phpn wasm (node) |
|---|---:|---:|---:|---:|---:|
| fib | 664 ms | 180 ms (3.7×) | 98 ms (**6.8×**) | 88 ms (7.6×) | 365 ms (1.8×) |
| mandelbrot | 312 ms | 159 ms (2.0×) | 67 ms (**4.6×**) | 69 ms (4.5×) | 148 ms (2.1×) |
| oop | 459 ms | 200 ms (2.3×) | 118 ms (**3.9×**) | 109 ms (4.2×) | 501 ms (0.92×) |
| binary_trees | 649 ms | 556 ms (1.2×) | 209 ms (**3.1×**) | 208 ms (3.1×) | 661 ms (0.98×) |
| arrays | 457 ms | 402 ms (1.1×) | 248 ms (**1.8×**) | 236 ms (1.9×) | 607 ms (0.75×) |
| json | 393 ms | 379 ms (1.0×) | 261 ms (**1.5×**) | 249 ms (1.6×) | 444 ms (0.89×) |
| format | 268 ms | 243 ms (1.1×) | 191 ms (**1.4×**) | 181 ms (1.5×) | 337 ms (0.80×) |
| sqlite | 379 ms | 337 ms (1.1×) | 301 ms (**1.3×**) | 290 ms (1.3×) | 1093 ms (0.35×) |
| regex | 291 ms | 253 ms (1.1×) | 247 ms (**1.2×**) | 248 ms (1.2×) | 1135 ms (0.26×) |
| strings | 214 ms | 210 ms (1.0×) | 181 ms (**1.2×**) | 170 ms (1.3×) | 341 ms (0.63×) |
| **geometric mean** | 1.0× | **1.42×** | **2.19×** | **2.29×** | **0.79×** |

Peak RSS:

| Program | PHP 8.3.6 | PHP + JIT | phpn -O2 | phpn -O3 | phpn wasm (node) |
|---|---:|---:|---:|---:|---:|
| fib | 31.8 MB | 35.2 MB | 3.1 MB | 3.2 MB | 46.2 MB |
| mandelbrot | 31.7 MB | 35.1 MB | 3.0 MB | 3.1 MB | 47.1 MB |
| binary_trees | 43.7 MB | 47.2 MB | 42.5 MB | 42.7 MB | 99.9 MB |
| oop | 32.1 MB | 35.6 MB | 3.6 MB | 3.7 MB | 50.7 MB |
| arrays | 67.8 MB | 71.4 MB | 83.6 MB | 84.1 MB | 176.3 MB |
| format | 72.1 MB | 75.6 MB | 78.6 MB | 78.7 MB | 140.3 MB |
| json | 147.7 MB | 151.3 MB | 196.2 MB | 196.2 MB | 215.5 MB |
| strings | 148.8 MB | 152.3 MB | 102.1 MB | 102.1 MB | 149.7 MB |
| regex | 168.1 MB | 171.4 MB | 216.4 MB | 216.4 MB | 357.8 MB |
| sqlite | 35.9 MB | 39.1 MB | 50.2 MB | 50.3 MB | 194.4 MB |

The previous run (first profiling round) had phpn -O2 at 2.00× and wasm at 0.79× in geometric mean. Several
programs that were not touched in this round (`fib`, `oop`, `regex`) moved by 10–35% between the two runs: the VM
was shared with other heavy jobs, so the before → after numbers of [the second round](#second-performance-round-december-2026)
come from interleaved A/B runs and instruction counts, not from comparing these tables.

Single numbers move by ±5–10% between runs on this shared VM (PHP's own `strings` time went 173 → 197 ms between
two runs an hour apart); compare ratios measured in the same run rather than milliseconds across runs.

### Profiling round (December 2026)

The slowest programs relative to PHP were profiled (`phpn profile` for the PHP-level picture, callgrind on the
`-O2` binaries for the runtime). Two programs were added to the suite because the eight existing ones did not cover
what real code spends its time on: `oop` (method calls through an interface, property access, typed parameters) and
`format` (number formatting and keyed row arrays, as in any report or HTML page). `format` was 1.7× **slower**
than PHP.

Before → after for phpn -O2, both measured in back-to-back runs of the same suite (`--runs 7`; the "before" run
used the previous commit with the two new programs copied in):

| Program | phpn -O2 before | after | vs PHP before | vs PHP after |
|---|---:|---:|---:|---:|
| format | 382 ms | 168 ms | 0.61× | **1.39×** |
| oop | 205 ms | 106 ms | 1.64× | **3.16×** |
| binary_trees | 267 ms | 164 ms | 2.39× | **3.85×** |
| arrays | 261 ms | 210 ms | 1.50× | **1.82×** |
| fib | 100 ms | 92 ms | 4.56× | 4.99× |
| json | 245 ms | 261 ms | 1.39× | 1.32× |
| strings | 157 ms | 170 ms | 1.10× | 1.16× |
| mandelbrot | 65 ms | 67 ms | 4.54× | 4.49× |
| regex | 226 ms | 227 ms | 1.00× | 1.01× |
| sqlite | 277 ms | 273 ms | 0.99× | 0.98× |
| **geometric mean** | | | **1.60×** | **2.00×** |

`json`, `strings`, `mandelbrot`, `regex` and `sqlite` did not change: an interleaved A/B of the old and new binaries
(7 runs each, CPU time) gave `json` 242 → 239 ms, `strings` 154 → 155 ms, `mandelbrot` 64 → 65 ms; the differences
in the table are machine noise.

What the profiles showed and what changed:

| Hot spot (callgrind share) | Change | Where |
|---|---|---|
| `format`: 51% in glibc `printf_fp`/`strtod` multi-precision code, called by `number_format`, `round()`, `sprintf('%.3f')` and float-to-string | **Exact decimal formatting with 128-bit integers.** A double is m·2^q, so x·10^s = m·5^s·2^(q+s) is an exact integer product and shift; rounding it (ties to even) gives exactly the digits of `printf("%.*f")` / `"%.*e"`, and n/10^k for n ≤ 2^53, k ≤ 22 is exactly what `strtod` returns. Used by `sprintf` `%f`/`%F`, `number_format`, `round()` and the shortest round-trip float conversion; out-of-range values fall back to `snprintf`/`strtod`. Checked identical to glibc on 5M random doubles × 25 precisions (random bits, prices, ties such as `x.125`/`x.005`, values next to powers of ten). | `runtime/phpn.c` |
| `round()` / `number_format()` pre-rounded with two `snprintf("%.15e")` + `strtod`, and disagreed with PHP on values like `round(9.995, 2)` (PHP: 10, phpn: 9.99) | **PHP's own `_php_math_round` algorithm** (pre-rounding to 15 significant digits only when the value has more digits than a double guarantees), with no string conversion. Compared with PHP's `round()` on 400k random values and places −4…6: identical. `number_format` builds its result in one buffer instead of one string per digit. | `runtime/builtins.c` |
| `format`, `oop`: `$row['price']` normalized the key (is it `"123"`?) and hashed it on every access | **Constant string keys**: the compiler hashes each literal key once at startup (`KH[]` next to the string constants `K[]`) and emits `phpn_dim_get_k` / `phpn_dim_w_k` / `phpn_isset_dim_k` / `phpn_lit_set_k`, which probe the hash table directly and compare the key by pointer first. Integer-like literals (`'12'`) keep the generic path. | `src/Compiler/CodeGen.php`, `runtime/phpn.h` |
| all hash arrays: FNV-1a (one multiply per byte) | String keys hashed 8 bytes per step with a final avalanche. Iteration order is the insertion order and never depended on the hash. | `runtime/phpn.c` |
| `oop`: 33% in `strncasecmp`, `resolve_method`, `phpn_method_call` — the call site `$s->area()` alternates between `Circle` and `Rect`, and the one-entry inline cache missed every time | **Polymorphic inline caches** (4 classes per call site, for methods and properties) and an inline fast path in the generated code: a cached instance method is called directly, a cached property slot is read directly. Method lookup compares the first letter before `strlen` + `strncasecmp`. | `runtime/phpn.h`, `runtime/object.c` |
| `oop`, `binary_trees`: every object parameter/return type (`Shape $s`, `?Node`, `static`) went through the generic type check (class and interface walk) | An object of exactly the declared class passes inline; other positive object checks are remembered in a small cache keyed by (type, class) — the answer depends only on the class. `phpn_argc_check` and `===` got inline fast paths; `$x === null` is one compare. | `runtime/phpn.h`, `runtime/types.c` |
| `binary_trees`: `new` checked enum/trait/interface/abstract and walked the parents for `Throwable` on every allocation | Checked once per class (flags `CLS_NEW_CHECKED`, `CLS_THROWABLE`). | `runtime/object.c` |
| `arrays`: `sort()` of 300k ints called the generic comparator through a pointer for each of the ~5M comparisons | The merge sort has an int-only variant with the comparison inlined (same algorithm and tie rule, so the same order; also skips the merge when two halves are already in order). `usort` reads an int callback result without `phpn_to_int`; `array_unique` uses an int value as its key without the string round trip. | `runtime/builtins.c` |
| `format`: `htmlspecialchars` appended byte by byte; `sprintf('%x')` called `snprintf` | Runs of plain ASCII are copied at once (a string with nothing to escape is returned as is); `%x`/`%X`/`%o`/`%u` are formatted directly. | `runtime/stdlib.c`, `runtime/builtins.c` |

Two differences from PHP found on the way were fixed: `round()`/`number_format()` on values such as 9.995 or 8.325
(pre-rounding, above) and `sprintf('%f', -0.0)`, which PHP prints without the sign. New tests
`72_float_formatting` (formatting and rounding across ties, carries, signs and the fallback limits) and
`73_fast_paths` (constant keys incl. `'12'`, copy-on-write, `ArrayAccess`; polymorphic call sites with more classes
than cache entries, `__call`, private method precedence; object type errors; `===` on every type pair; int and
mixed sorts; `array_unique`) cover the new paths.

What did not change: `regex`, `json`, `strings` and `sqlite` spend their time in PCRE2, SQLite, the allocator and
the GC (callgrind: `sqlite3VdbeExec` 37% of `sqlite`, `pcre2_jit_match` and JIT code ~35% of `regex`, GC marking
9–17% of the others), so compiling the PHP around them better gains little there.

### String, regex and JSON work (December 2026)

Before → after for phpn -O2, from the previous `results.json` and this one (CPU-time ratios are less
noisy than wall time on this VM):

| Program | phpn wall | ratio vs PHP (wall) | ratio vs PHP (CPU) | phpn peak RSS |
|---|---:|---:|---:|---:|
| strings | 258 → 215 ms | 0.87× → 1.1× | 0.87× → 1.09× | 181 → 130 MB |
| regex | 412 → 282 ms | 0.69× → 0.97× | 0.69× → 0.96× | 301 → 210 MB |
| json | 555 → 358 ms | 0.68× → 1.3× | 0.69× → 1.41× | 330 → 195 MB |

### Second performance round (December 2026)

Targets: the programs that barely beat PHP (`json` 1.32×, `strings` 1.16×, `regex` 1.01×, `sqlite` 0.98×) and the
wasm build. Because single runs on this shared VM moved by ±20% (see above), each change was checked with
**instruction counts** (callgrind, deterministic) and **interleaved A/B runs** of the old and new binaries
(11 runs each, median CPU time, PHP in the same loop):

| Program | Ir before | Ir after | phpn CPU before → after | PHP CPU (same run) | ratio vs PHP before → after |
|---|---:|---:|---:|---:|---:|
| json | 2.69 G | 1.83 G (−32%) | 295 → 258 ms | 434 ms | 1.47× → **1.68×** |
| strings | 1.44 G | 1.25 G (−13%) | 187 → 160 ms | 209 ms | 1.12× → **1.31×** |
| sqlite | 3.84 G | 3.72 G (−3%) | 299 → 304 ms | 291 ms | 0.97× → 0.96× (noise) |
| regex | 2.34 G | 2.33 G (0%) | 253 → 278 ms | 283 ms | 1.12× → 1.02× (noise) |

`bench/regress.php` (CPU-time speed-up over PHP, median of 5): json 1.29× → 1.58×, strings 1.13× → 1.16–1.26×,
regex 1.01×, the other programs unchanged within noise.

What changed:

| Area | Change | Where |
|---|---|---|
| `json_encode` | Rewritten around one growable output buffer (no intermediate strings, no per-token append calls). Strings are scanned 8 bytes at a time (SWAR test for `"`, `\`, `/`, control bytes and bytes ≥ 0x80) and plain runs are copied at once; object keys of the same layout hit a 64-entry cache of their escaped form (with the `":"`). Floats are written by the shortest round-trip formatter straight into the buffer; short results are trimmed to an exact-size copy. | `runtime/json.c` |
| `json_decode` | One-pass recursive-descent parser over the input (no token copies): strings without escapes are validated with a SWAR pass and copied once; object keys are predicted (the next key of the previous object with the same shape) or interned in a 128-slot table with their hash precomputed, and members are inserted straight into a hash table created with the final size; arrays are created packed with their final size; integers up to 18 digits and simple decimals are parsed without `strtod`. | `runtime/json.c` |
| JSON semantics | The rewrite follows PHP's ext/json exactly (it replaced code that handled a subset): every `JSON_*` flag of PHP 8.3 (`HEX_*`, `NUMERIC_CHECK`, `PARTIAL_OUTPUT_ON_ERROR`, `PRESERVE_ZERO_FRACTION`, `UNESCAPED_LINE_TERMINATORS`, `INVALID_UTF8_IGNORE/SUBSTITUTE`, `BIGINT_AS_STRING`, `OBJECT_AS_ARRAY`, `THROW_ON_ERROR`), all error codes 1–11 in PHP's precedence (scanner errors before syntax errors, depth errors, recursion, INF/NAN, unsupported types, invalid property names, lone surrogates), `JsonSerializable`, enums, `json_validate`. | `runtime/json.c`, `src/Compiler/Builtins.php` |
| `.=` chains | `$s .= a . b . c` reserves the room for all parts once (integers formatted on the stack) instead of one append per part. | `runtime/phpn.c` |
| `str_replace` | Match positions are collected first, then the result is allocated with its exact size and filled in one pass (no doubling buffer). One-byte needles go straight to `memchr`. | `runtime/builtins.c` |
| `explode` | One-byte separators: the pieces are counted with `memchr` and the array is created with its final size. | `runtime/builtins.c` |
| `implode` | Arrays of strings and ints: exact length first, then one allocation and one copy (ints formatted in place). | `runtime/builtins.c` |
| `strtoupper` / `strtolower` | 8 bytes per step (SWAR range test); a string with nothing to change is returned as is (strings are immutable; PHP 8 does the same). | `runtime/builtins.c` |
| PCRE2 | Already in place: JIT (`pcre2_jit_match` for non-UTF patterns), a 512-entry compiled-pattern cache plus a last-pattern shortcut, a shared JIT stack. New: `preg_replace` reuses the pattern's match data instead of creating and freeing one per call; `preg_replace_callback` keeps a spare one per pattern (a callback that re-enters with the same pattern gets its own); named-group keys are created once per pattern; `preg_match_all` (PATTERN_ORDER) appends to the group arrays directly instead of looking each one up per match. Subjects were already matched in place (no copy). | `runtime/regex.c` |
| SQLite | Connections are opened with `SQLITE_OPEN_NOMUTEX` (a connection is only used by the thread that opened it), which removes a mutex lock/unlock pair around every API call (~3% of `sqlite`'s instructions). | `runtime/mod_sqlite.c` |

Micro-benchmark of the changed builtins (instruction counts, same program built by the previous commit and by this
one): `explode` −29%, `preg_match_all` with named groups −25%, `str_replace` −21%, `implode` −18%,
`preg_replace` in a loop −11%; the whole program −20%.

Where the rest of the time goes, and why `regex` and `sqlite` did not move: `regex` spends 35% in PCRE2's JIT code,
18% in the `sprintf` calls that build its input, 14% in array inserts (1.3M `preg_split` pieces) and 6% in the GC;
`sqlite` spends 37% in `sqlite3VdbeExec` (the `WHERE cat = ?` queries scan the table) and most of the rest in
SQLite's b-tree code. The GC was left as it is: its 32 MB minimum threshold already keeps collections to 1–4 per
program, and raising it trades directly against peak RSS, which is already above PHP's for `json` and `regex`.

WebAssembly: the build already uses `-O3` (clang and wasm-opt) and emscripten's default dlmalloc (the GC takes
2 MB chunks from it and does its own small-object allocation, so the libc allocator is off the hot path).
`-sMALLOC=mimalloc` made the `.wasm` 8% bigger with no consistent speed-up on `json`/`strings` (A/B under node,
5 runs: json 518 → 664 ms CPU, strings 418 → 342 ms), so it was not adopted. `regex` stays at about 0.26× PHP in
wasm because PCRE2 has no JIT there (its interpreter is ~4× slower than the JIT code) and `sqlite` at about 0.35×
because SQLite itself runs about 3× slower as wasm; the JSON and string changes carry over (wasm `json` CPU 583 →
489 ms).

Tests: `74_json_flags` (every flag on strings with all bytes and the Unicode edge cases, numbers, errors and their
precedence, partial output, depth limits, big ints, `JsonSerializable`/enums/recursion, invalid UTF-8 with
IGNORE/SUBSTITUTE, round trips of large documents and long strings) and `75_string_regex_fastpaths` (case mapping
of every byte and around the 8-byte steps, `str_replace`/`explode`/`implode` edge cases and big inputs, named
groups in both match orders, re-entrant `preg_replace_callback`, empty matches, UTF-8 patterns). Two differences
from PHP found on the way were fixed: `var_export` of `PHP_INT_MIN`, of strings with NUL bytes and of integer-like
property names; `int ** int` overflow now follows PHP's algorithm (the float result could differ in the last bit).
On Windows (mingw), `10 ** -n` goes through mingw's `pow()`, whose result can differ from glibc's in the last bit;
that is a property of the C library, not of phpn's formatting.

### WebAssembly without ASYNCIFY (December 2026)

None of the benchmark programs can block, so they are now linked without ASYNCIFY (with `--spill-pointers` for
the GC and WebAssembly exception handling for `setjmp`). `php bench/run.php --engines php,wasm --runs 5`, once with
`PHPN_WEB_ASYNC=asyncify` (the former build) and once with the default, wall time (median of 5, node 22):

| Program | ASYNCIFY | no ASYNCIFY | speed-up |
|---|---:|---:|---:|
| fib | 438 ms | 318 ms | 1.38× |
| mandelbrot | 202 ms | 130 ms | 1.55× |
| binary_trees | 998 ms | 962 ms | 1.04× |
| arrays | 708 ms | 619 ms | 1.14× |
| sqlite | 1214 ms | 749 ms | 1.62× |
| strings | 339 ms | 289 ms | 1.17× |
| regex | 1380 ms | 955 ms | 1.44× |
| json | 657 ms | 550 ms | 1.19× |
| **vs PHP (geometric mean)** | **0.56×** | **0.74×** | **1.33×** |

`binary_trees` gains least: it is dominated by allocation and collection, and the spilled pointers add stores
before every call. An unsafe build without ASYNCIFY and without spilling is about 1.8× faster than ASYNCIFY, so the
spilling gives back part of the gain. Sizes: −3% for the programs, +3% with SQLite (`sqlite` used to need
ASYNCIFY because `PDOStatement` iteration was a generator). Apps that block run the JSPI build where the engine
has JSPI (Chrome/Edge 137+, node 24+): 1.07–1.58× (about 1.28× in geometric mean) over ASYNCIFY on the same
programs (node 24, CPU time).

Binary size: about 400 KB (-O2) / 445 KB (-O3) per program, 590 KB with SQLite; wasm about 780 KB
with `-O3` (715 KB with `-Oz`; + JS glue), 2.9 MB with SQLite.

### Third performance round: GC pauses, regex, WebAssembly (December 2026)

![Before and after: GC pauses, regex, WebAssembly](../screenshots/perf-round3.png)

Throughput of the benchmark suite is unchanged: speed-up over PHP in CPU time, geometric mean of the 11 programs,
2.14× before and 2.08× after (interleaved runs, best of 11, on a busy VM where single programs moved by up to
±20% between rounds; `binary_trees` and `orm`, the two that looked slower, measured the same in longer A/B runs:
21 runs 227 vs 227 ms and 15 runs 773 vs 823 ms median CPU, and callgrind counts the same instructions).

**GC pauses.** `PHPN_GC_STATS=1` now also prints the median and 99th percentile pause and the marking time. A new
program, `orm`, keeps a large live heap (about 200 MB of objects and arrays) so the pauses are long enough to
matter. Changes in `runtime/gc.c`:

- *Parallel marking* (native targets): helper threads mark with their own mark stacks and share work through a
  pool; big arrays are split into pieces so they spread over the threads (see [Runtime](runtime.md#memory)). Heaps
  under 8 MB and busy machines stay on one thread.
- A prefetch queue in the marking loop.

Tried and dropped: transparent huge pages for the 2 MB heap chunks (`madvise(MADV_HUGEPAGE)`). Page faults went
down 2–5× (`orm` 56.7k → 11.7k), but the run time did not improve, and some runs of `orm` spent 0.2–0.5 s more in
the kernel zeroing huge pages (`clear_page_erms` under `do_huge_pmd_anonymous_page` in `perf`), so the slow runs
got slower.

Pause times on the 4-CPU VM while it was otherwise lightly loaded (interleaved runs of the old and new binaries
with `PHPN_GC_STATS=1`; the ranges cover several rounds of runs):

| Program | max pause before → after | p50 pause before → after |
|---|---:|---:|
| orm | 72–100 → **30–41 ms** | 17–27 → **8–11 ms** |
| json | 13–19 → **6–7 ms** | 12 → **5 ms** |
| regex | 11–16 → **7 ms** | |
| arrays | 4–5.5 → **2.7 ms** | |
| binary_trees | 1.7–3.6 → **1.3–1.5 ms** | |
| format | 4.5–9 → about the same | |

The CPU time spent in the collector is the same with 1 or 4 threads (±10%, the noise of this VM), and the
single-threaded marking executes 1.3% fewer instructions than before (callgrind, `orm`).

The gain depends on idle CPUs. With the VM busy (load 4–6 on 4 CPUs from other jobs, median of 7 interleaved runs,
`PHPN_GC_THREADS=4` forcing the helpers):

| Program | max pause: before / after (default) / after, 4 threads | p50 pause: before / after (default) / after, 4 threads |
|---|---:|---:|
| orm | 79.6 / 81.0 / 83.1 ms | 14.7 / 23.4 / 19.7 ms |
| json | 16.3 / 18.5 / 21.1 ms | 12.8 / 13.8 / 17.2 ms |
| regex | 15.6 / 11.9 / 18.7 ms | 2.4 / 2.4 / 3.0 ms |
| binary_trees | 1.7 / 1.7 / 4.2 ms | 1.0 / 1.0 / 1.1 ms |

(the default then still started helpers at that load; it no longer does), and with load 10–15 the helpers made
the `json` pauses 1.7× longer: a helper that loses its CPU in the middle of
the marking holds up the whole round. So the collector only uses helpers when the machine is idle enough: it reads
`/proc/loadavg` at each collection, keeps one CPU spare, and stays on one thread when the one-minute load is at
least the number of CPUs minus one. On a busy machine the pauses are those of the single-threaded collector.
Incremental or generational collection would cut the pauses further but needs a write barrier; the incremental
mode below gets one from the MMU instead of the generated code.

**Regex.**

- Patterns without capture groups that are a literal or one character class (`/GET/`, `/\d+/`, `/[a-z_]+/i`,
  `/\s/u` ...) are matched without PCRE2 (`memchr`/`memcmp`, a 256-bit class table).
- With `/u` the subject is checked for valid UTF-8 once per call and PCRE2 then runs with `PCRE2_NO_UTF_CHECK`.
  Before, PCRE2 re-checked the subject from the current offset at every match, so `preg_match_all('/\w+/u')`
  and `preg_replace` over a 400 KB subject were quadratic: 13 s → 6.6 ms (PHP: 4 ms) and 4.0 s → 1.7 ms.
- PCRE2's JIT was already on for every native target (Linux, macOS, Windows, Android); WebAssembly and iOS have
  none.
- The compiled-pattern cache is 4-way set-associative with 1024 entries and LRU replacement (was 512 entries,
  one per hash value, so two patterns used in turn whose hashes collided were compiled again on every call).
- `preg_match('/GET/', $line)` in a loop (3M calls): 0.20 → 0.145 s CPU, the same as PHP. A call without
  `$matches` no longer builds the match array.
- Fixed on the way (differences from PHP): `preg_match` with invalid UTF-8 now sets `$matches` to `[]`,
  `preg_match_all` returns `false` on a matching error, `preg_split` returns `false` and `preg_replace` `null`.

**WebAssembly.**

- ASYNCIFY builds now also use WebAssembly exception handling for `setjmp`/`longjmp` (`-sSUPPORT_LONGJMP=wasm`;
  the ASYNCIFY pass of the emscripten in use, 7.0, handles it): a generator with `try`/`yield` in a loop runs
  22% faster (0.206 → 0.160 s CPU), the bench programs built with ASYNCIFY are within noise, and the JS glue
  loses the `invoke_*` trampolines. `examples/tasks`: `index.wasm` 14,300,528 → 14,243,747 bytes,
  `index.js` 71,045 → 69,012 bytes (gzip: 4,399,535 → 4,392,728 and 26,610 → 26,045); `WebAssembly.compile`
  time the same within noise. The app was checked in Chrome (load, add a task).
- Tried and not adopted: `-flto` (+9% `.wasm`, no measurable speed-up); `-sASYNCIFY_REMOVE=["sqlite3*"]`
  (ASYNCIFY build of `sqlite` 1.5× faster and 15% smaller, but `examples/tasks`, with its database in a file,
  then traps at startup). Closure Compiler already minifies the JS of page builds.
- Size: the programs without ASYNCIFY are unchanged (+0.7%, the new regex code). Most of a large app's `.wasm` is
  its own compiled PHP: in `examples/tasks`, 9.6 of the 13.1 MB of code are compiled library methods, SQLite is
  0.9 MB and the runtime builtins 0.44 MB. Dropping methods whose name is never called anywhere would save only
  ~0.4 MB (a rough estimate), and the builtins are all reachable through the function table used by dynamic
  calls (`$f()`, `call_user_func`), so neither was done.

### Incremental GC (December 2026)

`PHPN_GC=incremental` (or phpn.json `"gc": "incremental"`) marks the heap in short steps between allocations,
with a write barrier made of page protection: the scanned heap is write-protected in 16 KB grains and the first
store into a grain traps and marks it dirty, so stores cost nothing in the generated code and the conservative
scanning stays as it is. The design, the knobs and the limits are in [Runtime: incremental mode](runtime.md#incremental-mode).

![Before and after: incremental GC](../screenshots/gc-incremental.png)

Median of 7 interleaved runs of each program and mode (4-CPU VM, load 1–4 from other jobs; `PHPN_GC_STATS=1`;
"before" is the runtime before this change, which is also what `PHPN_GC=stw`, the default, still is):

| Program | max pause: before / stw / incremental | p99 pause | total GC time | CPU time | peak RSS |
|---|---:|---:|---:|---:|---:|
| orm | 35.1 / 36.4 / **3.0 ms** | 35.1 → **0.94 ms** | 71 → 130 ms | 0.76 → 0.83 s | 211 → 260 MB |
| json | 7.6 / 7.8 / **1.4 ms** | 7.6 → **0.59 ms** | 23 → 51 ms | 0.27 → 0.28 s | 196 → 220 MB |
| strings | 4.8 / 4.7 / **0.9 ms** | 4.8 → **0.90 ms** | 5.7 → 10.7 ms | 0.18 → 0.19 s | 102 → 115 MB |
| regex | 6.1 / 6.7 / 5.8 ms | 6.1 → 5.8 ms | 11 → 12 ms | 0.27 → 0.32 s | 217 → 234 MB |
| format | 3.2 / 3.0 / 3.1 ms | 3.2 → 3.1 ms | 8.2 → 14.6 ms | 0.21 → 0.23 s | 78 → 82 MB |
| arrays | 2.7 / 2.5 / 3.8 ms | 2.7 → 3.8 ms | 6.8 → 12.4 ms | 0.26 → 0.30 s | 84 → 139 MB |
| binary_trees | 1.4 / 1.5 / 1.3 ms | 1.4 → 1.3 ms | 12.6 → 14.1 ms | 0.24 → 0.25 s | 43 → 42 MB |

On the run before (load 5–8, so the stop-the-world collector marked on one thread) the same binaries gave
`orm` 82 → 3.8 ms, `json` 18.6 → 1.9 ms, `strings` 7.2 → 0.7 ms max pause: the incremental pauses do not depend on
idle CPUs. In `orm` (200 MB live) a cycle is ~360 steps of at most ~1 ms and a final pause of ~1–3 ms, with ~16k
barrier traps; the total GC time is higher than with parallel marking but lower than single-threaded marking.

Where it does not help: programs that allocate a few very large arrays (`arrays`, `regex`) must finish the cycle
before the big block is handed out, so their longest pause stays about the same, and the peak heap grows
(the cycle runs while the program keeps allocating, and starts early to make up for it). Heaps whose whole
collection takes less than `PHPN_GC_PAUSE` (4 ms) are collected stop-the-world after the first cycle, so small
programs (`binary_trees`) pay almost nothing. Because the trade-off (pauses vs. 5–25% more peak memory (65% in `arrays`) and
up to 2× the GC CPU time) depends on the program, the default stays stop-the-world; servers and UI apps with a
large live heap are the programs that should turn it on.

Tried along the way: rescanning whole large arrays in the final pause (10–14 ms finals in `arrays`/`regex`:
replaced by per-grain protection of large blocks); an unbounded step budget after big allocations (12–14 ms
steps: now capped, with the debt carried to the next steps); deciding incremental vs stop-the-world from the heap
size (did not predict the pause: replaced by the measured collection time per surviving MB).

### Generational GC (December 2026)

`PHPN_GC=generational` adds minor collections of the blocks allocated since the last collection (sticky mark bits,
no moving; the incremental mode's page-protection barrier is the remembered set), and
`PHPN_GC=generational+incremental` makes the major collections incremental as well. The design and the knobs are in
[Runtime: generational mode](runtime.md#generational-mode). `php bench/gc_modes.php` builds the programs once and
runs each mode interleaved; `tools/gc-modes-chart.py` draws the chart from its JSON (`bench/gc_modes.json`).

![The four collector modes](../screenshots/gc-generational.png)

Median of 5 interleaved runs (4-CPU VM shared with other jobs, load 6–7 during the whole run, so the stop-the-world
collector marked on fewer threads than it has and every wall-clock pause includes some preemption: the absolute
numbers are higher than in the incremental section above, the comparison between modes is what holds). Each cell
is stw / incremental / generational / generational+incremental:

| Program | max pause (ms) | total GC time (ms) | CPU time (s) | peak RSS (MB) | minor / major (gen+inc) |
|---|---:|---:|---:|---:|---:|
| service | 43.1 / 8.4 / 32.0 / **5.5** | 181 / 270 / 162 / 167 | 1.64 / 2.09 / 1.61 / 1.61 | 295 / 297 / **164** / 208 | 125 / 4 |
| orm | 199.1 / **11.8** / 197.9 / 68.0 | 349 / 320 / 579 / 451 | 0.91 / 1.05 / 1.36 / 1.27 | 211 / 260 / 253 / 263 | 6 / 3 |
| json | 38.6 / 8.4 / 43.9 / 8.4 | 122 / 141 / 152 / 146 | 0.32 / 0.37 / 0.33 / 0.35 | 196 / 225 / 176 / 202 | 8 / 4 |
| strings | 14.4 / **4.5** / 15.5 / 12.0 | 15 / 24 / 20 / 33 | 0.24 / 0.25 / 0.20 / 0.22 | 103 / 115 / 89 / 99 | 6 / 3 |
| regex | 23.6 / 40.6 / 47.2 / 39.9 | 32 / 57 / 100 / 81 | 0.31 / 0.39 / 0.42 / 0.37 | 217 / 234 / 192 / 193 | 24 / 3 |
| format | 13.1 / 6.8 / 12.4 / **5.3** | 31 / 47 / 51 / 32 | 0.24 / 0.26 / 0.25 / 0.29 | 77 / 82 / 76 / 77 | 11 / 3 |
| arrays | 6.8 / 16.8 / 11.8 / **6.3** | 17 / 31 / 24 / 27 | 0.34 / 0.40 / 0.35 / 0.35 | 84 / 139 / 118 / 138 | 4 / 2 |
| binary_trees | 2.2 / 2.4 / 3.2 / 3.0 | 22 / 22 / 33 / 55 | 0.32 / 0.32 / 0.29 / 0.38 | 43 / 42 / 43 / 44 | 64 / 7 |

What it shows:

- **Where generations pay: `service`.** A big heap that stays and a stream of short-lived request data is the case
  generations are made for: 125 minor collections of 4 MB promote ~5% of what they see, the old heap is marked in 4
  major collections, and generational+incremental is the only mode that is better than stop-the-world on
  every column (longest pause 43 → 5.5 ms, GC time 181 → 167 ms, CPU 1.64 → 1.61 s, peak RSS 295 → 208 MB; plain
  generational has the smallest heap, 164 MB, but its major collections are still stop-the-world pauses). The
  incremental mode alone gets the pause down too but at 1.5× the GC time and 1.3× the CPU.
- **Where they do not: `orm`, `json`, `regex`.** These build their data and keep it (they promote nearly everything a
  minor collection sees) and `orm` then updates objects all over its old heap, so the remembered set is a large part
  of the heap. The adaptive switch stops the minor collections after two that cost more than they free (`orm`: 6
  minor collections in the run), but the ones before it are paid: `orm` costs 1.3–1.7× the GC time of stop-the-world,
  and its longest pause in generational+incremental is a minor collection rescanning the remembered set (12–100 ms
  from run to run under this load), where the incremental mode alone stays at 12 ms. `regex` allocates a few very
  large arrays: its pause is the marking of a big young block (no mode splits a single block's marking yet).
- **`arrays`** (the incremental mode's regression, 2.5 → 3.8 ms on the quiet machine, 6.8 → 16.8 ms here):
  generational+incremental brings it back to the stop-the-world level (6.3 vs 6.8 ms) because the large sorted
  arrays are promoted by a minor collection instead of being marked again by every incremental cycle, but not below
  it: each minor collection marks the newly built large arrays (~9 MB promoted per minor collection) in one pause.
  The peak RSS stays at the incremental level (138 vs 84 MB).
- **Small heaps** (`binary_trees`, `format`, `strings`): the generational modes add 64 or so minor collections and
  barrier traps to a heap whose full collection already takes 2–15 ms; the total GC time goes up (binary_trees 22 →
  55 ms in generational+incremental) for no pause gain worth having.
- **Size.** The generational code adds 4,992 bytes to a native hello world (2,585,840 → 2,590,832, +0.19%).

The default therefore stays `stw`: generational+incremental is a clear win for the server-like program it was built
for and keeps pauses low on most others, but it costs GC time and CPU on programs that keep what they allocate
(`orm` +29%, `binary_trees` 2.5× the GC time) and memory on `arrays`. Long-running servers with a big, stable heap and
short-lived requests should set `"gc": "generational+incremental"`; batch programs that build one big structure
are better off with `stw` (throughput) or `incremental` (pauses).

Tried along the way: a remembered set made of whole pages (every minor collection rescanned 12–100 MB in `orm`:
replaced by 16 KB grains holding old blocks, then by retiring pages more than 1/4 old from allocation, so the next
young blocks do not land between protected old ones); a single slow minor collection as the signal to stop the minor
ones (one preempted pause turned them off for good: now two in a row); predicting a minor collection's pause from
the size of the remembered set and starting an incremental major collection instead (it added major collections
in `orm` without a measurable pause gain under this load, and did nothing for `arrays`, whose long minor
collections mark young data, not the remembered set).

### Size and interpreter speed round (December 2026)

![Binary size and eval() interpreter speed, before and after](../screenshots/size-speed.png)

The size half is described in [Binary size](#binary-size) below (hello world 1,000 KB → 222 KB). The speed half
targeted the two eval() interpreter benchmarks that were behind PHP 8.6, `objects` and `twig`
(`bench/interp`, [eval() interpreter](../language/eval-include.md#the-eval-interpreter)). CPU time in ms, min of 15
interleaved runs on a quiet 4-CPU VM (`bench/size_speed.json`; `php tools/size-speed-chart.php` draws the chart):

| Program | phpn before | phpn after | PHP 8.6 (no JIT) |
|---|---:|---:|---:|
| objects | 122.9 | **90.2** | 88.8 |
| twig | 354.2 | **256.6** | 216.3 |
| fib | 30.1 | **21.4** | 27.8 |
| arrays | 103.4 | 102.4 | 92.9 |
| loops | 28.8 | 29.1 | 46.1 |
| strings | 29.9 | 31.0 | 60.5 |

What changed (perf profiles of the two programs):

- **Interpreted calls** (`runtime/mod_interp.c`): a frame is set up field by field instead of cleared with `memset`
  first; parameters of a function without by-reference, variadic or promoted parameters, called with exactly its
  parameter count, are bound by an inline fast path (`vm_params_fast()`); parameter names are C strings made at
  compile time. `vm_exec()` and `vm_invoke()` are built without the stack protector (Ubuntu's gcc turns it on by
  default and it cost ~20% on call-heavy interpreted code).
- **Inline caches for static calls and `new`**: the method a `Foo::bar()` or `new Foo` site resolves is cached in the
  site, as instance method calls already were; whether the callee takes arguments by reference is cached too, so the
  argument preparation is skipped. An interpreted constructor is entered directly instead of through its C trampoline.
- **Calls to functions declared later** (`foo()` before `function foo` is compiled, the usual case in an eval()'d
  file) went through the AST walker on every call: they now compile to a late-bound call site resolved on its first
  run (`PK_FUNC`). This is the `fib` gain.
- **`$this->n++`** on an untyped int property with a cached slot is incremented in place.
- **Generators** (`runtime/gen.c`): Twig renders by yielding (`yield from` chains through parent templates and
  blocks). The stacks of finished generators are kept in a pool of 16 instead of a new 256 KB block per generator
  (the GC ran 77 times during the twig run, now 6), and a consumer resuming a generator that is inside `yield from`
  resumes the innermost delegate directly: two stack switches per value instead of two per level.
- **Constant array literals** (`src/Compiler/CodeGen.php`, compiled code): `['html', 'js', 'css']` in a function is
  built the first time it is evaluated and shared after that (its reference count is pinned, so any write
  separates a copy, nested arrays included). Twig's escaper ran `in_array($strategy, [...])` on every escaped value.
- **Array copy**: copying a hash array with no deleted entries copies its index table instead of rehashing every key.
- `key_eq()` compares string pointers before their bytes (interned keys are usually the same pointer).

`objects` is now level with PHP 8.6 (90 vs 89 ms; PHP 8.3 takes 94). `twig` is 1.19× PHP 8.6 (it was 1.64×): what is
left is the interpreter's dispatch on Twig's compiled template code (~22% in `vm_exec`), array lookups in
`CoreExtension::getAttribute()` and the template context (~10%), and generator switching (~11%). The native
benchmarks (`bench/programs`) and the other interpreter programs are unchanged within noise; `php bench/regress.php`
passes.

### Interpreter round: generators and call arguments (December 2026)

A second round on `twig`, the last interpreter benchmark behind PHP 8.6. CPU time in ms, min of 15 interleaved runs
(the same VM as above, but a less loaded day: every engine is faster than in the table above):

| Program | phpn before | phpn after | PHP 8.6 (no JIT) |
|---|---:|---:|---:|
| twig | 191.1 | **155.0** | 163.4 |
| objects | 74.5 | **69.0** | 69.1 |
| fib | 15.7 | 15.7 | 23.8 |
| arrays | 95.1 | 98.8 | 77.8 |
| loops | 22.9 | 22.9 | 37.1 |
| strings | 24.6 | 24.4 | 47.2 |

`twig` is now 1.05× faster than PHP 8.6 (it was 1.17× slower). `arrays` runs the same instructions as before
(callgrind: 862.3 M vs 862.5 M); its min moved within the noise of that program (the medians were 107.8 → 104.5).
What changed (`runtime/mod_interp.c`, `runtime/gen.c`):

- **Generators without a stack of their own.** Twig renders by yielding: ~200 `yield`s per render. A generator runs
  on its own C stack, and every resume and every yield was a stack switch whose `ret` the CPU's return predictor
  cannot follow, which then mispredicts the returns that come after it (a loop over a compiled phpn generator: 65 ns
  per value, PHP 33). An interpreted generator with no `yield` inside a `try` (whose body runs in a nested
  `vm_exec()`), no `yield from` and no `yield` in an AST fallback now runs *stackless*: its frame, registers and
  iterators live in one heap block (scanned by the GC like a suspended generator's stack, also while it runs), a
  `yield` returns from `vm_exec()` with the position to resume at, and resuming it calls `vm_exec()` again on the
  consumer's stack (`PGen.step`, `phpn_gen_new_step()`). The others keep their stack. This was ~20 ms of `twig`.
- **Constant array literals** in interpreted code are built once at compile time and shared (reference count
  pinned, as in compiled code): Twig passes `[]` to `CoreExtension::getAttribute()` on every attribute access, and
  each was a new array (allocation and clearing of its entries).
- **Calls of closure values** (`$f($x)`, `array_map`'s callbacks call back the same way): the check whether the
  callee takes one of the writable arguments by reference built the callee's signature on every call; the site now
  remembers the last interpreted closure function found to take none by reference.
- **Call arguments**: an argument computed by a property or array read (or a cast, `$this`, ...) is written into its
  argument slot directly instead of through a temporary and a `MOV`, and the moves of consecutive variable and
  constant arguments are one `MOVS` instruction. `$this->prop` is one instruction (`FPROPT`) instead of `THIS` +
  `FPROP`. The arguments of Twig's 10-argument `getAttribute()` call took 16 instructions, now 4.

What is left in `twig` is mostly outside the interpreter: `CoreExtension::getAttribute()` (compiled, ~24% with what
it calls), the array copies PHP makes too (a closure's `use ($context)` copy written to, `$context['_parent'] =
$context`) and first-touch page faults of the growing GC heap (~7%). Test: `82_interp_fast_paths` (stackless
generators: keys, `send()`, `throw()`, exceptions, nested and delegating generators, by-reference captures and
parameters, generators left suspended across collections; constant literals written to; argument order and side
effects; per-site closure caching).

### Interpreter round: arrays (December 2026)

A round on `arrays`, the last interpreter benchmark behind PHP 8.6. CPU time in ms, min of 15 interleaved runs (a
shared machine with other builds running: compare within a row):

| Program | phpn before | phpn after | PHP 8.6 (no JIT) |
|---|---:|---:|---:|
| arrays | 103.3 | **66.5** | 81.3 |
| twig | 158.5 | 158.9 | 165.1 |
| objects | 69.5 | 69.5 | 70.5 |
| fib | 15.5 | 15.3 | 24.4 |
| loops | 23.0 | 22.9 | 36.9 |
| strings | 24.6 | 23.8 | 46.3 |

`arrays` is now 1.22× faster than PHP 8.6 (it was 1.27× slower). The interpreter's bytecode for it was already
tight (4 instructions per iteration of the append and read loops); timing its parts separately showed that the
time went to memory, not to instructions (ms, one run each, typical):

| Part of `arrays` | phpn before | phpn after | PHP 8.6 |
|---|---:|---:|---:|
| `$a[] = $i * 2` (1M appends) | 27.5 | 20.5 | 18.7 |
| `$sum += $a[$i]` (1M reads) | 20.3 | 7.9 | 8.4 |
| `foreach ($a as $k => $v)` (1M) | 20.0 | 10.6 | 11.4 |
| `array_slice($a, 0, 100000)` | 5.5 | 2.1 | 0.8 |

What changed (`runtime/gc.c`, `runtime/phpn.h`, `runtime/mod_interp.c`, `runtime/builtins.c`):

- **Prefetching on sequential walks.** An array entry is 40 bytes (key, value and hash; PHP's packed arrays hold
  16-byte values only), and between two reads the interpreter runs enough instructions that the hardware prefetcher
  falls behind: reading a 1M-element array took 24 ns per element against 6.4 ns for a 1,000-element one (the same
  loop in compiled code: 5.4 vs 3.1 ns). The packed read (`FDIM`), `foreach` by value (`FE_NEXT`, and
  `phpn_iter_next()` used by compiled `foreach`) and the append fast path now prefetch the entry 32 slots ahead
  (`PHPN_PREFETCH_E`, only while that is inside the table): 24 → 7.5 ns per element.
- **Big blocks are mappings of their own (Linux).** A block of 256 KB or more is `mmap`ed instead of `malloc`ed and
  grows with `mremap`. Growing an entry table used to `memset` the new capacity (a scanned block must stay zeroed
  past its used part, and libc `realloc` does not zero), which touched twice the memory the array uses; a mapping's
  new pages are zero pages the kernel supplies on first touch, so the growth neither copies nor writes. Mappings of
  2 MB and more ask for transparent huge pages (`MADV_HUGEPAGE`): filling a 1M-element array took 10.6k page faults,
  now 2.5k (a page fault costs about 1 µs on this VM, with memory cgroup accounting). Blocks that must be
  write-protectable (incremental and generational modes) keep their aligned `malloc` path; other targets keep
  `malloc`/`realloc`.
- **`array_slice()` of a list without holes** starts at the offset's entry instead of walking the entries before it.

The remaining difference to PHP is in the `$h[$key] = ($h[$key] ?? 0) + 1` loop with a new key string per iteration
(14 vs 10 ms): each new string is fresh GC memory, where PHP's reference counting reuses the block it just freed, so
the hash table's lines are evicted more often. `bench/regress.php` (compiled code): no regression. Test:
`83_interp_arrays_fast_paths` (appends and reads around the prefetch distance and across table growth, big arrays
copied, separated, freed and collected, holes and string keys, nested writes, `foreach` mutating its array, element
references with copies, `array_slice` on lists, lists with holes and hashes).

### Object-oriented code (December 2026)

A round on objects. Four micro-benchmarks were added because `oop` and `binary_trees` cover only part of what
object-oriented PHP does: `props` (property reads and writes), `calls` (every kind of method call), `newobj`
(allocation, constructor promotion, `stdClass`) and `dynamic` (bound closures, `instanceof`, magic `__get`). Each has
a `programs/<name>.expected` file with PHP 8.6's output, which `bench/run.php` checks every engine against (the
reference PHP too).

**Profile before** (perf on `-O2` binaries built with `PHPN_STRIP=0`, callgrind for instruction counts):

- `props`: about 40% of the time in the write path: `phpn_prop_assign` → `prop_w` → `check_write` →
  `phpn_prop_check` → `check` → `matches`. Reads from inside the class already had a direct slot access, but writes
  from outside (and every typed write) went through the full lookup and type check even on an inline cache hit.
- `calls`: `static::` calls looked the method up by name each time (`phpn_find_method`, `strncasecmp`); instance
  calls on `$this` and on typed parameters went through the polymorphic cache and `m->fn` pointer, and the callee's
  prologue spent about 100 instructions per call copying and checking scalar parameters.
- `newobj`: allocation and zeroing (the garbage collector, not touched here); `[]` allocated an 8-entry array each
  time; a `stdClass` dynamic property built a key string per access and looked the property up twice.
- `dynamic`: `$f()` on a closure went through `phpn_resolve_callable`; each `__get` call looked `__get` up by name and
  built the name string again; `instanceof` was an out-of-line call.
- `orm` and `service` are dominated by garbage collector marking (`drain_serial`) and array lookups, so they move
  only a little.

**What changed** (`runtime/phpn.h`, `runtime/object.c`, `runtime/types.c`, `runtime/phpn.c`,
`src/Compiler/ClassGen.php`, `src/Compiler/CodeGen.php`):

- **Inline property writes.** `phpn_prop_assign()` and `phpn_prop_rw()` (compound assignment, `++`) are inline: on an
  inline cache hit, for an object that is not lazy, a slot that is set and not a reference, a property that is not
  readonly and has no `private(set)`/`protected(set)`, and a value whose type matches without coercion, the write is
  a store. Everything else (coercion, `TypeError`, readonly, hooks, references with type sources, `__set`) takes the
  previous code path.
- **Cheaper type tests.** A shared cache of (type, class) results (`phpn_obj_type_ok`) and an inline
  `phpn_type_fast()` (scalar: a mask test; object: the exact class, then the cache) answer parameter, return and
  property checks without a call; `instanceof` tests the exact class inline.
- **Calls bound at compile time.** A call on `$this` in a method, on a parameter with a class type that the function
  never reassigns (no `$$name`, `extract()`, `eval`, `include`), or on a property with a class type, calls the
  compiled method directly when every compiled class that can be the receiver uses the same method. The calling
  class's private method wins, as in PHP. Unless the method or the class is `final`, the call checks at run time that
  the object's class was not declared by `eval()` (`CLS_INTERP`), and falls back to the dynamic call otherwise.
  Reading `$param->prop` on such a parameter uses the slot directly too.
- **`static::method()` and `$class::method()`** calls of static methods have an inline cache keyed by the class
  (`self::` and `parent::` calls were already bound at compile time).
- **Scalar parameters.** An argument whose type is exactly the declared `int`/`float`/`string`/`bool` is taken as is,
  without the copy, dereference and type check.
- **`[]` is a shared, copy-on-write empty array** (`phpn_arr_empty()`) instead of an 8-entry allocation.
- **Magic methods.** `__get`/`__set`/`__isset`/`__unset` are looked up once per class (`PClass.magic_m`), and the
  property-name strings passed to them come from a small cache. Dynamic properties are looked up with the name bytes
  (`phpn_arr_lookup_cstr()`), without building a key string. Method lookup compares names without `strncasecmp`.
- **Closure calls** (`$f()`, `call_user_func` with a closure) call the closure's function directly.

Fixed on the way: a closure created in a method and rebound to another class (`Closure::bind($fn, $obj, Other::class)`)
read `$this->prop` at the slot of the original class; writing to an untyped declared property after `unset()` did not
call `__set`; an arrow function at the top level of a file could not use `$this` once bound (`Closure::bind`). In a
program with destructors, top-level property writes call the out-of-line function, so the inline fast path leaves no
object pointer in the statement's frame for the conservative `__destruct` check to see.

**Results.** CPU time in ms, median of 7 interleaved runs (`measure`), `-O2`. The machine was shared and heavily
loaded (load average 17–20 on the VM during the run), so compare within a row. "phpn before" is the commit before
this round with the four new programs copied in.

| Program | PHP 8.6 | PHP 8.6 + JIT | phpn before | phpn after | after vs PHP |
|---|---:|---:|---:|---:|---:|
| props | 356 | 206 | 272 | **130** | 2.7× |
| calls | 534 | 229 | 160 | **130** | 4.1× |
| newobj | 487 | 359 | 421 | **282** | 1.7× |
| dynamic | 385 | 260 | 389 | **254** | 1.5× |
| oop | 377 | 196 | 191 | **142** | 2.7× |
| binary_trees | 736 | 531 | 234 | **220** | 3.3× |
| orm | 1408 | 1276 | 860 | **838** | 1.7× |
| service | 1514 | 1419 | 1432 | **1394** | 1.1× |

Instructions (callgrind, millions), which the load does not affect:

| Program | phpn before | phpn after | change |
|---|---:|---:|---:|
| props | 5,440 | 2,572 | −53% |
| calls | 2,912 | 2,373 | −19% |
| newobj | 5,099 | 3,667 | −28% |
| dynamic | 5,629 | 4,240 | −25% |
| oop | 3,407 | 2,817 | −17% |
| binary_trees | 2,851 | 2,739 | −4% |

`dynamic` was slower than PHP before (0.99×) and `newobj` barely faster (1.16×); both now beat PHP, and every program
of the round is at least as fast as PHP with the JIT (`dynamic` and `service` only just). What remains: in `newobj` the time is allocation and zeroing in the collector; in
`dynamic`, `__get` calls (a frame and an argument array per call) and `Closure::bind` (a new closure object each
time); in `orm` and `service`, marking the large live heap. Test: `93_oop_fast_paths` (writes of every value kind
with coercion and `TypeError` through a warm cache, readonly and `private(set)` errors, references to typed
properties, the shared empty array written to, `__set` after `unset()`, `stdClass` properties, compile-time bound
calls with private precedence, `final`, overrides, `null` receivers and a subclass declared by `eval()`, `static::`,
a parameter reassigned through `$$name`, closures rebound to other classes, arrow functions, `__get` mutating its
name argument).

### orm and service: collector heap policy and array lookups (December 2026)

A round on the two programs with a big live heap. Before it, `orm` was 1.7× and `service` 1.1× faster than PHP.

**Profile before** (callgrind, `-O2`): `service` 5,815 M instructions: `drain_serial` (GC marking) 19.5%,
`parse_str` 14% (a PHP-level loop over every character of every name), `usort` with a closure about 12%,
`number_format` 11% (two separator strings allocated per call, then the result built by concatenation). `orm` 2,919 M:
marking 18.6%, then constant-key array reads and building small arrays such as `['id' => $id, 'name' => $n]`. GCC
also left `static inline` helpers out of line in the big generated file (`phpn_frame_push`, `phpn_param`,
`phpn_dim_get_k`, ...), so every closure call and constant-key read paid a call. Timing shows the programs are bound
by memory more than by instructions: with the cache simulator `service` has 20.6 M last-level data misses against
PHP's 10.9 M (PHP executes 6,505 M instructions, phpn 4,367 M after this round). Most of phpn's are write misses
when fresh blocks are zeroed (`memset` in the allocator: 62% of them): a collected heap hands out memory that has
left the cache, where PHP's reference counting reuses a block that was just freed.

**What changed:**

- **Heap growth** (`runtime/gc.c`, `next_threshold()`): the next collection still starts after allocating as much as
  the surviving heap, but when collecting takes more than 10% of the time since the last collection the allowance
  rises to 1.5× (at most 256 MB more), and it falls back below 4%. `orm` (a growing heap) collects 3 times instead of
  4. A 2× limit cut the collector time further but raised `service`'s peak memory from 250 to 380 MB without making
  it faster, so the limit is 1.5×. `PHPN_GC_GROWTH=N` fixes it.
- **Transparent huge pages** for the heap chunks in the stop-the-world mode (2 MB aligned, `MADV_HUGEPAGE`):
  about 9% less CPU time for both programs in a 15-run comparison (marking and random reads of the catalog miss
  the TLB less). `PHPN_GC_HUGE=0` turns it off. (The generational round had tried huge pages with the
  write-protected grains, which split them; here the modes that protect memory do not use them.)
- **Array literals with constant string keys** (`phpn_arr_shape()`): `['id' => $x, 'label' => $y]` with distinct
  constant, non-integer-like keys is built from a template. The hash index is computed once per literal and
  copied, and the entries are filled with the precomputed key hashes, with no lookups or inserts. The result is
  the same array as before (same capacity, index and order).
- **Constant-key reads** (`$row['id']`, `isset($row['id'])`): an always-inline probe of the hash index that
  compares the key pointer and then the hash, with the old lookup out of line for everything else (packed arrays,
  references, a missing key). The small hot helpers are `always_inline` (`PHPN_INLINE`). The binary grows by
  4–5% for these two programs and the hello world is unchanged.
- **Closures with class-typed parameters** get the property slots and compile-time bound calls that methods have,
  guarded by a check that the closure still has the class scope it was compiled in (`Closure::bind()` can change
  it).
- **`parse_str()`**: a pair splits at `=` with `strpos`, and a plain name (no space, `.`, `[` or NUL) is stored
  directly. The name rewriting for the rest uses `strtr`/`strpos` and no longer loops over characters. A string with a
  NUL byte throws `ValueError`, as in PHP 8.6.
- **`number_format()`** writes into one buffer of the final length. Fixed-point formatting (`%.2f`,
  `number_format`) of values below 2^40 / 10^precision rounds with exact integer arithmetic when the scaled value is
  not near a tie, and uses the decimal path otherwise.

**Results.** CPU time in ms, median of interleaved runs (`measure`), `-O2`, on a shared VM (load 8–11 on 4 CPUs).
Compare within a row. `orm` and `service`: 7 runs, peak RSS in MB. Other programs: 5 runs.

| Program | PHP 8.6 | PHP 8.6 + JIT | phpn before | phpn after | after vs PHP | RSS PHP / before / after |
|---|---:|---:|---:|---:|---:|---:|
| orm | 1398 | 1330 | 869 | **737** | 1.90× | 193 / 207 / 228 |
| service | 1531 | 1338 | 1361 | **1166** | 1.31× | 159 / 245 / 310 |

| Program | PHP 8.6 | PHP 8.6 + JIT | phpn before | phpn after |
|---|---:|---:|---:|---:|
| arrays | 362 | 334 | 209 | 215 |
| binary_trees | 623 | 451 | 205 | 191 |
| calls | 440 | 184 | 110 | 111 |
| dynamic | 321 | 218 | 213 | 206 |
| fib | 449 | 175 | 117 | 117 |
| format | 230 | 229 | 173 | **129** |
| json | 341 | 342 | 226 | **178** |
| mandelbrot | 292 | 235 | 67 | 67 |
| newobj | 403 | 301 | 230 | 216 |
| oop | 324 | 168 | 120 | 121 |
| props | 296 | 169 | 109 | 110 |
| regex | 229 | 221 | 195 | 185 |
| sqlite | 267 | 268 | 260 | 254 |
| strings | 169 | 160 | 123 | 111 |

(`arrays` 209 → 215 is within the noise of this machine: its instruction count did not go up.)

Instructions (callgrind, millions):

| Program | PHP 8.6 | phpn before | phpn after | change |
|---|---:|---:|---:|---:|
| orm | | 2,919 | 2,386 | −18% |
| service | 6,505 | 5,815 | 4,367 | −25% |

The targets of the round (`orm` 2×, `service` 1.5×) were not reached: `orm` is at 1.9× and `service` at 1.3×
(they were 1.6× and 1.1× in the same runs before). In `service`, what is left is memory traffic, not
instructions. Marking a 117 MB live heap is still about 20% of the instructions, and allocation touches about
twice as much cold memory as PHP. A `usort` comparison through a closure costs about 280 instructions (frame,
argument copies and checks), and 2.1 M of them run. The next steps are a cheaper per-call closure prologue for
callbacks, reusing freed blocks while they are still in the cache, and marking only the young part of the heap
without page protection. Test: `95_shape_lookup_fast_paths` (shape literals with duplicate, integer-like and
more than 64 keys, references, copies written to, lookups on packed arrays and references, `parse_str` corner cases
including `%00` and raw NUL, `number_format` and `%.Nf` rounding near ties, closures with class-typed parameters
rebound to another class).

### service memory: generational default and small arrays (December 2026)

A round on `service`'s memory: phpn peaked at 310 MB against PHP's 159 MB, with a live heap of about 117 MB
(PHP's is 134 MB). The difference was headroom: a stop-the-world collector lets the heap grow by the threshold
(1–1.5× the surviving heap) between two collections. Time goals: `service` 1.5× PHP, `orm` at least 1.9×.

**What changed:**

- **Generational by default when it pays off** (`runtime/gc.c`, `PHPN_GC=auto`, the new default on Linux; see
  [runtime](runtime.md#default-mode-generational-when-it-pays-off)). The collector starts stop-the-world and, after
  a full collection that leaves at least 64 MB live, keeps that collection's marks as the old generation and
  continues with minor collections every 4 MB. `service` then needs a single full collection: its heap stays at
  what is live plus a nursery. A nursery that mostly survives (a program loading its data) makes the next 2, then
  4 nurseries be promoted whole without marking, so building a big heap is not marked twice. A program that writes
  all over its old heap (`orm`: the remembered set of its first minor collection is about 4 times the nursery)
  goes back to stop-the-world after that one minor collection. The decision counts bytes, not time: an earlier
  version that compared CPU times left the generational mode in about one `service` run out of three on this busy
  machine (peak 184 or 305 MB instead of 137).
- **Big blocks** (256 KB and more) are always mappings of their own, page-aligned, so they can be write-protected
  when the mode changes, and they still grow with `mremap` (a protected one is unprotected first).
- **Huge pages** stay on for the string chunks in the modes that protect memory (they are never protected).
- **Small arrays in one block** (`runtime/phpn.c`): an array created with capacity 4 holds its header, 4 entries
  and its 8-slot hash index in one 256-byte block instead of three, so building `['id' => $id, 'name' => $n]` is
  one allocation and reading a key of a cold row one cache miss instead of three. About 10% less CPU time for both
  programs before the collector change, and 10 MB less peak memory.

**Results.** CPU time in ms, median of 9 interleaved runs (`orm`, `service`) or 7 (others), `-O2`, peak RSS in MB,
on a shared VM with 4 CPUs at load 25–30 (wall times are about twice the CPU times, so CPU time is what to compare).
"before" is the build of the previous round.

| Program | PHP 8.6 | phpn before | phpn after | after vs PHP | RSS PHP / before / after |
|---|---:|---:|---:|---:|---:|
| orm | 1679 | 802 | **825** | 2.03× | 194 / 229 / 223 |
| service | 1770 | 1286 | **1159** | 1.53× | 159 / 311 / **137** |
| json | 383 | 205 | 252 | 1.52× | 146 / 178 / 172 |
| arrays | 416 | 254 | 234 | 1.78× | 67 / 89 / 88 |
| regex | 250 | 201 | 212 | 1.18× | 167 / 181 / 174 |
| strings | 228 | 142 | 144 | 1.58× | 148 / 104 / 104 |
| format | 250 | 148 | 144 | 1.74× | 70 / 80 / 79 |
| binary_trees | 670 | 214 | 223 | 3.00× | 42 / 46 / 46 |
| newobj | 436 | 249 | 237 | 1.84× | 31 / 38 / 38 |
| sqlite | 283 | 266 | 267 | 1.06× | 34 / 49 / 45 |

`service` now peaks below PHP and is 1.5× faster (wall time 1.65×); `orm` is at 2.0× (it was 1.9×, and 2.2× in a
second set of runs; it tries one minor collection, about 50 ms, before it goes back to stop-the-world). The cost is
`json`: its live heap passes 64 MB while it decodes, so it runs generational, and 23% more CPU time goes to page
faults without huge pages, barrier traps and the minor collections that look whether the heap still grows.
`PHPN_GC=stw` (or `"gc": "stw"` in phpn.json) gives the previous behaviour. Test: `96_small_arrays_gc_auto` (small
arrays that grow, are copied, sorted, referenced, serialized, and nested, with the collector switching modes, bulk
promotion and the way back, on a 1 MB threshold).

## json and the default collector (December 2026)

The `auto` collector mode of the previous round cost `json` about 23% more CPU time (`PHPN_GC=stw` gave the old
speed back). Goal: `json` at least as fast as before, without losing what `service` and `orm` gained. Outcome: most of it,
about 6% from the old speed in the default mode (the old speed with `PHPN_GC=stw`).

**Where the time went.** `perf` (user and system time separately, many interleaved runs on a busy 4-CPU VM): the
user time of `json` was the same in both modes, the difference was system time, page faults (16000 against 3200),
and the marking of the minor collections. `json`'s live heap passes 64 MB while it decodes, so the mode turns
generational; every decoded tree survives the minor collections (it is still being built) and is promoted, and it
dies at the next round, so the major collection frees half the heap. After it, the whole heap was write-protected
again, and the next round wrote all over it (4700 barrier traps instead of 270). Without huge pages for the scanned
chunks in generational mode, the first touch of every 4 KB was a page fault of its own.

**What changed** (`runtime/gc.c`, `runtime/phpn.c`):

- **Back to stop-the-world when the old generation is promoted garbage.** At a major collection of the default
  mode that frees more than half of what the old generation grew by since the previous major one, the minor
  collections are not paying off (the data lives longer than a nursery, but not for good): the heap is unprotected
  and the mode goes back to stop-the-world, to be tried again only after 4, 16, then 64 full collections.
  `service` never gets there (its major collections free little), `orm` leaves the generational mode earlier, after
  its first minor collection, as before. `PHPN_GC_STATS=1` counts these switches.
- **Huge pages in the generational modes.** The scanned heap chunks are transparent huge pages there too. Write
  protection splits a huge page into small ones (the kernel keeps them mapped), but the first touch of each 2 MB
  chunk is one page fault instead of 512: `json` 3700 page faults instead of 11000, `service` 5000 instead of 8800,
  for about 2 MB more peak memory.
- **A block kind for small arrays.** The one-block arrays of the previous round (header, 4 entries, 8-slot index)
  were scanned word by word: every type word, hash and integer of their entries in the heap's address range cost a
  lookup (`large_find()`, 3% of `json`). They now have a kind of their own: the header is scanned word by word, the
  entries as entries (only typed pointer payloads), the index not at all. Elsewhere (the cycle counting of
  `gc_collect_cycles()`, the destructor searches) such a block is still scanned word by word, which is merely
  conservative.
- The default mode entered the generational mode under `PHPN_GC_STRESS` without installing the write-barrier fault
  handler (`96_small_arrays_gc_auto` crashed under `PHPN_GC_STRESS=100`); it installs it first now.

**Results.** CPU time in ms (wall time in parentheses), median of 5 interleaved runs, `-O2`, peak RSS in MB, on a
shared VM with 4 CPUs at load 20–25 (wall times are about twice the CPU times; differences under 10% are within
the noise here). "before" is the build of the previous round.

| Program | PHP 8.6 | phpn before | phpn after | after vs PHP | RSS PHP / before / after |
|---|---:|---:|---:|---:|---:|
| json | 563 (1262) | 395 (871) | **326** (738) | 1.73× | 146 / 173 / 176 |
| service | 1913 (3863) | 1162 (2439) | 1258 (2607) | 1.52× | 160 / 138 / 139 |
| orm | 1582 (3544) | 813 (1743) | 816 (1691) | 1.94× | 194 / 227 / 226 |
| arrays | 413 (900) | 253 (567) | 253 (564) | 1.63× | 67 / 89 / 89 |
| binary_trees | 818 (1826) | 312 (647) | 269 (554) | 3.04× | 42 / 46 / 46 |
| calls | 772 (1619) | 245 (486) | 241 (479) | 3.20× | 30 / 7 / 7 |
| dynamic | 642 (1336) | 292 (672) | 340 (747) | 1.89× | 30 / 11 / 11 |
| fib | 543 (1112) | 137 (288) | 138 (275) | 3.93× | 30 / 7 / 7 |
| format | 275 (587) | 169 (347) | 156 (374) | 1.76× | 70 / 81 / 81 |
| mandelbrot | 410 (771) | 113 (247) | 84 (235) | 4.88× | 30 / 7 / 7 |
| newobj | 767 (1590) | 427 (863) | 461 (917) | 1.66× | 30 / 38 / 38 |
| oop | 618 (1249) | 256 (535) | 252 (523) | 2.45× | 30 / 7 / 7 |
| props | 383 (783) | 219 (425) | 134 (338) | 2.86× | 30 / 7 / 7 |
| regex | 229 (478) | 213 (419) | 216 (435) | 1.06× | 166 / 198 / 197 |
| sqlite | 328 (746) | 303 (611) | 311 (631) | 1.05× | 34 / 45 / 44 |
| strings | 184 (366) | 149 (290) | 151 (285) | 1.22× | 147 / 106 / 106 |

More runs where it matters (median CPU time of 25 interleaved runs for `json`, 11 for `service`): `json` 272 ms
before the `auto` mode, 347 ms with it, **289 ms** now (272 ms with `PHPN_GC=stw`); `service` 1357 ms before and
1356 ms now. `dynamic`, `newobj` and the small programs do not collect enough to change mode; 15 more runs of
`dynamic` and `newobj` gave equal medians before and after. Test: `96_small_arrays_gc_auto` has a phase that
decodes a document in a loop with 2 MB nurseries, so the switch back at a major collection runs too.

## Binary size

A native hello world is **222 KB** on x86-64 Linux (it was 1,000 KB before the December 2026 size work). The
binary holds the runtime the program uses, its compiled code and nothing else:

- **Modules** (`src/Driver.php` `MODULES`): the runtime parts a program may not need (the eval() interpreter, intl
  and its data, the database drivers, curl and TLS, the network stack, UI) are separate object files and libraries,
  linked only when the program's code uses them. The collector's modes stay in every binary: `PHPN_GC` picks one
  at run time.
- **Unused functions are dropped at link time.** The runtime is compiled with `-ffunction-sections
  -fdata-sections` and linked with `--gc-sections` (`-dead_strip` on macOS), so a builtin function the program
  never calls is not in the binary.
- **The table of builtins by name is pruned.** `phpn_func_table` lets code call a builtin by a name it has at run
  time (`$f = 'trim'; $f($s)`, `array_map('strtoupper', ...)`, `call_user_func`, `function_exists`). It used to
  list every builtin, which kept all of them alive for the linker. Now it lists only the names that appear in the
  program as identifiers not followed by `(` or at the start of a string literal: a callable string or a
  first-class callable is still found, a name glued together at run time is not, and calling one throws
  `Error: Call to undefined function strlen(): the program calls it by a name made at run time, so it was not linked
  in; set "functions": "all" in phpn.json`. `"functions": "all"` (or `PHPN_ALL_FUNCTIONS=1` at build time) keeps
  the full table; a program with the eval() interpreter always has it, since interpreted code may call anything.
- **No position-independent executable, and stripped.** Native Linux builds are linked with `-no-pie`: a PIE needs a
  dynamic relocation for every pointer in the runtime's static tables (classes, method tables, the builtin table),
  about 200 KB of `.rela.dyn` for a hello world (`DT_RELR` would pack them, but needs glibc 2.36). The symbol table
  is stripped (`-s`) unless the build is `--debug` or `PHPN_STRIP=0` is set; stack traces of PHP code do not use it.

| Program | before | after |
|---|---:|---:|
| hello world | 1,024,584 | 227,096 |
| `tests/cases/01_basics.php` | 1,041,592 | 247,576 |
| `tests/cases/04_arrays.php` | 1,059,168 | 313,112 |
| `tests/cases/05_strings.php` | 1,045,496 | 300,824 |
| `tests/cases/11_classes.php` | 1,109,824 | 339,800 |
| `tests/cases/74_json_flags.php` | 1,091,320 | 351,136 |
| hello world with `"eval": "interpreter"` | 2,734,000 | 1,899,448 |
| `tests/cases/79_eval_runtime.php` (eval() interpreter) | 2,807,792 | 1,969,560 |

Bytes, `phpn build -O2`, x86-64 Linux, gcc 13. What is left in the hello world: 113 KB of code (the value model,
arrays, strings, the collector, output buffering, error handling and the classes every program has), 45 KB of
read-only tables (class and method tables of the built-in classes) and the dynamic loader's sections for libc,
libm and libpcre2. The eval() interpreter is most of the size of a program that has it: it is phpn's own parser and
compiler compiled into the binary.

## Performance regression check in CI

The `perf` job in `.github/workflows/ci.yml` runs

```bash
php bench/regress.php --runs 5
```

It builds and runs nine programs (all but `sqlite`, which needs PDO) with `php` and `phpn -O2`, interleaved, and
computes each program's **speed-up over PHP measured on the same runner** (PHP CPU time / phpn CPU time). Absolute
times on shared CI runners vary too much to compare across runs, but both engines slow down together, so the ratio
is stable. The job fails when a program's output differs from PHP's, or when its speed-up falls below the committed
baseline in [`bench/baseline.json`](https://github.com/abbosjon-dev/phpn/tree/main/bench/baseline.json) by more than
35% (`--tolerance 0.35`; a different CPU model can move the ratios by 10–20%). After an intended change — a new
optimization, or a slower but correct fix — regenerate the baseline with `php bench/regress.php --update` and
commit it.

```text
Speed-up over PHP (CPU time), tolerance 35%:

  program         baseline       now   minimum
  arrays             1.77x     1.74x     1.15x  ok
  binary_trees       3.51x     3.34x     2.28x  ok
  fib                4.89x     4.87x     3.18x  ok
  format             1.28x     1.37x     0.83x  ok
  json               1.29x     1.34x     0.84x  ok
  mandelbrot         4.72x     4.63x     3.07x  ok
  oop                3.15x     3.19x     2.04x  ok
  regex              1.01x     1.01x     0.66x  ok
  strings            1.13x     1.10x     0.74x  ok

no regression
```

## Reading the numbers

- **Where phpn wins.** Code that stays in user functions and local `int`/`float` variables compiles to
  plain C (see [type inference](runtime.md#type-inference)): `fib` and `mandelbrot` are 4–5× faster than
  PHP and about 2× faster than PHP's tracing JIT. Object code (`binary_trees`, `oop`) is 3–4× faster: method
  calls and property reads go through per-call-site inline caches, and object type checks are mostly one
  compare. Array code (`arrays`, `format`) still goes through the generic `Value` type but avoids the
  interpreter: 1.4–1.8×.
- **Builtin-heavy code.** `strings`, `regex` and `json` spend most of their time inside builtins,
  which in PHP are mature C too, so compiling the PHP around them gains little; they are now roughly
  at parity with PHP (`json` ahead). What decides them is the memory manager: these programs allocate
  millions of short strings and array entries. PHP frees them at once by reference counting; phpn
  uses a mark & sweep heap. The work described under *String, regex and JSON work* below cut the GC
  share (finer size classes, precise scanning of array tables, string builders that free their old
  buffers, bump allocation) and the per-call overhead of the builtins. Peak RSS is still about
  1.25–1.3× PHP's for `json` and `regex` (the GC lets the heap grow to about twice the live data
  before collecting) and below PHP's for `strings`. Small programs use about 3 MB instead of PHP's 31 MB
  baseline.
- **`-O3` vs `-O2`**: no consistent difference; the default `-O2` is the right choice.
- **The JIT** helps PHP only on `fib` and `mandelbrot`; on builtin-heavy programs it is neutral.
- **WebAssembly** is 2–4× slower than native phpn (without ASYNCIFY; 2–6× with it). Reasons: V8's wasm code is slower than GCC's native code,
  and programs that can block (UI loop, `http()`, generators) are linked with `ASYNCIFY`, which instruments most
  functions. Programs that cannot block are linked without it since December 2026 (the GC then finds pointers in
  wasm locals through Binaryen's `--spill-pointers` instead of `emscripten_scan_registers`), and `--jspi` replaces
  ASYNCIFY by JSPI for the others — see
  [Web: ASYNCIFY, no ASYNCIFY, JSPI](../platforms/web.md#asyncify-no-asyncify-jspi). The web default is `-O3`:
  1.3× faster than the former `-Oz` in geometric mean (`fib` 2.3×, `mandelbrot` 1.45×) for a 10–13% bigger
  `.wasm`; `-Oz` after `--target web` still gives the smallest download. On the allocation-heavy programs, the GC
  used to call `setjmp` in wasm too: emscripten then routes every call in that function through a JavaScript
  `invoke_*` trampoline, which made `-O2` builds (where the mark loop is inlined there) 2× slower; the web build no
  longer does that.

## Caveats

- These are micro-benchmarks. A real app (UI, network, database) is usually bound by I/O or rendering,
  not by these loops.
- The machine is a shared 4-vCPU VM; other builds were running during the measurements, so single
  numbers move by ±10–20% between runs. Medians and interleaving reduce but do not remove this;
  differences under ~15% (e.g. `-O2` vs `-O3`, `sqlite`) should be treated as noise. CPU time is also
  recorded in `results.json`.
- PHP is measured without opcache (CLI default) except in the JIT column. Enabling opcache without
  the JIT made no difference beyond noise on `fib` and `json` in a spot check.
- Only programs that phpn compiles are measured, so this says nothing about PHP features phpn does not
  support (see [Limitations](../language/limitations.md)).

## Fixes made while building the suite

Profiling the slow programs (valgrind/callgrind) found a few cheap wins in the runtime, now included in
the numbers above:

| Fix | Effect |
|---|---|
| `json_encode` copies runs of plain characters at once instead of byte by byte, and writes tokens without temporary strings | `json` 0.83–0.96 s → 0.56 s |
| shortest round-trip float formatting (`json_encode`, `var_export`, `var_dump`) tries 15, 16, 17 significant digits instead of 1…17 (subnormals still try all) | fewer `snprintf` + `strtod` per float |
| `json_decode` returns a string without escapes with a single exact-size copy | less allocation |
| `md5()` / `sha1()` hex output without `sprintf` per byte; `str_replace` and `sprintf` append without temporary strings; `%d` uses the integer formatter; substring search uses `memchr` | `strings` 0.50 s → 0.26 s |
| `json_encode` of floats in exponent form used `1.0E+25`; PHP prints `1.0e+25` | correctness |
| `mt_srand($seed)` + `mt_rand()` / `rand()` / `shuffle()` now use PHP's Mersenne Twister and range reduction, so seeded sequences match PHP; `srand()` is an alias of `mt_srand()` | correctness (the `arrays` benchmark checksum differed) |

### String, regex and JSON work

A second round targeted the three builtin-heavy programs (before → after numbers are in
[Results](#results)). Profiles showed 25–40% of their time in the GC, with most of the rest in
allocation, `pcre2_match` setup and number formatting/parsing.

| Change | Effect |
|---|---|
| GC: 28 size classes (16 B – 2 KB) instead of powers of two; pages carved from 2 MB chunks; page lookup through a two-level radix map instead of a hash; block index by multiplying with a reciprocal | less internal waste (peak RSS −30–40%), cheaper marking |
| GC: array hash tables are a separate block kind scanned precisely (only each entry's string key and value pointer); string data is never scanned and carries no 8-byte slack | fewer words traced and fewer false roots |
| GC: allocation takes a run of free blocks from one bitmap word and bumps a pointer; the collection check is inlined; marking prefetches the next blocks | allocation fast path of a few instructions; GC time on `json` ~140 → ~65 ms |
| String builders that own their buffer (`.=` chains, `implode`, `str_replace`, `sprintf`, `json_encode`, `preg_replace(_callback)`, `json_decode` strings) grow it in place with `realloc` and free the old copy immediately; short results are trimmed to an exact-size copy | less garbage, fewer collections |
| `$s .= a . b . c` compiles to one append of all parts (`phpn_concat_assign_n`) instead of building a temporary string | one copy instead of two |
| PCRE2: compiled pattern, match data and a JIT stack are cached and reused; `pcre2_jit_match` is called directly for non-UTF patterns | less per-call setup in every `preg_*` call |
| `json_decode`: short object keys are interned per call; members are collected first so arrays and objects are created with their exact size; integers up to 18 digits parsed without `strtod` | fewer allocations and hash lookups in `json_decode` |
| Number formatting: integers via a two-digit table; shortest round-trip floats try the exact `d·10^k` cases first (checked identical to the previous output on 90M random doubles) | `json_encode` / string conversion of numbers faster |
| `crc32()` slicing-by-8, `md5()` with unrolled rounds | `md5` was 20% of `strings` (callgrind); about 3× fewer instructions per block |
| `json_decode` creates a `stdClass` after its first member's value, as PHP does | object ids (`#N` in `var_dump`) now match PHP in more cases |

All changes were checked against PHP's output (test suite, `tests/fuzz.sh`, differential tests of
`md5`/`crc32`/float formatting/`json_*`), under AddressSanitizer with `PHPN_GC_STRESS`, and on the web
(wasm) and Windows targets. The new test `51_string_builders` covers builder growth across size
classes.

## UI rendering

The software renderer (`runtime/ui_soft.c`) draws every UI that is not X11/cairo: the web (WebAssembly +
`<canvas>`), Android, iOS, Windows, macOS and the headless test backend. Measured on the widget gallery
(`examples/gallery`, 400×760 logical pixels) in December 2026.

### The problem

In headless Chromium at `deviceScaleFactor: 3` the gallery showed about one frame every 4–12 s, while
2× ran at ~60 fps and the Tasks app was fine at 3×. Two things combined:

- **Redrawing when nothing changed.** `App::render()` repaints the whole window, and the Basics page
  has a `{spinner}`, whose 50 ms timer asks for a redraw forever — even when it is scrolled out of
  view (it is still drawn, only clipped). So the app rasterized and presented the full screen about
  20 times a second with nothing visibly changing (1200×2280 = 2.7 Mpx per frame at 3×).
- **Slow primitives.** `fill_rrect` / `stroke_rrect` computed a signed distance (`sqrt`) for every pixel
  of a shape's bounding box — including the empty inside of an outline — and ignored the clip while
  looping (a card scrolled 2000 px off-screen still walked all its pixels). callgrind at scale 3: 95%
  of all instructions in `__ui_rect` + `sd_rrect`. Images did a bilinear sample in `double` and three
  `lround()` calls per pixel.

At 3× one frame cost ~65 ms of CPU natively and more in wasm; together with the JavaScript BGRA→RGBA
loop over 2.7 Mpx and `putImageData` of the whole canvas, the browser's main thread never got a gap
for its own frames: `requestAnimationFrame` ran 0.2 times a second while the app presented 15 frames
a second that nobody saw, and input took ~4 s to show up. At 2× the same work just fit.

### What changed

| Change | Where |
|---|---|
| **Display list + damage tracking.** The `__ui_*` drawing calls of a frame are recorded (with their physical-pixel bounding box, already clipped; calls that are clipped away or off-screen are dropped). `__ui_present` matches the list against the previous frame's (hash + exact compare, in order) and rasterizes only the boxes of operations that appeared, disappeared or changed order — every pixel outside them is provably the same as before. Up to 16 damaged rectangles (overlapping ones merged; more than 70% of the screen → the whole screen). A frame where nothing changed is neither rasterized nor presented. | `ui_soft.c` |
| Damaged rectangles are passed to the platform (`ui_damage`, `ui_damage_n` in `ui_platform.h`); a backend may copy only them. `expose`/`resize` events and a new buffer force a full frame; a frame that does not start with a full-screen `__ui_clear` is always drawn whole. `PHPN_UI_FULL_REDRAW=1` turns damage tracking off (for comparisons). | `ui_soft.c`, `ui_platform.h` |
| **Web present copies only the damaged rectangles**: the BGRA→RGBA swizzle runs in C into a staging buffer that is wrapped as `ImageData` without a copy, then `putImageData(img, x, y)` per rectangle (was: a JavaScript loop over the whole canvas every frame). | `ui_web.c` |
| **Desktop and Android present only the damage too.** Win32: one `StretchDIBits` per damaged rectangle (the DIB is just the rectangle's rows, so the top-down source origin, where GDI and wine disagree, does not matter); `WM_PAINT` copies everything. Cocoa: `setNeedsDisplayInRect:` per rectangle (`drawRect:` draws the whole image, AppKit clips it); a live resize or a buffer/view size mismatch marks the whole view. Android: `ANativeWindow_lock` with the bounding box of the damage (reaching the window edge where the system bars repeat the UI's edge pixels), and exactly the box the lock returns is filled — it widens it to the whole buffer when the previous frame cannot be copied back (new window or size, first frame); a new window or UI offset sends everything. iOS keeps the full copy: `layer.contents` takes a whole immutable `CGImage`, handed to the main thread, so a partial update would need another drawing model. | `ui_win32.c`, `ui_cocoa.m`, `ui_android.c` |
| **Web frame pacing**: the poll timeout counts from the previous return (the start of the app's frame), not from the moment it starts waiting, so a 20 ms frame of an animation is followed by a short yield, not 16 ms more (was ~27 fps instead of ~50). It still yields to the browser at least once per poll. | `ui_web.c` |
| **Span-based rounded rectangles**: in each row, the run away from the corners and the left/right edges needs no per-pixel distance — near the top/bottom edge the distance depends only on the row, deeper inside the coverage is exactly 1 (fill) or 0 (outline interior). The run is filled with one weight (a plain store when opaque); only ~r pixels at each end of a row get `sd_rrect`. Rows above/below the shape are skipped. Bit-identical to the per-pixel version (the run is kept one pixel inside its exact bounds). | `ui_soft.c` |
| Every primitive loops only over its box ∩ clip ∩ damaged rectangle. | `ui_soft.c` |
| **Images**: source columns and weights computed once per column, rounded-corner runs as for rectangles, bilinear interpolation in 8.8 fixed point (at most 1 level per channel off the former `double` result). | `ui_soft.c` |
| Text metrics cache (string, size, weight → advance and glyph box): layout measures the same strings every frame; the display list needs each text's box. | `ui_soft.c` |

### Results

Native, headless backend (`--ui headless`, `-O2`), CPU time per frame on the 4-vCPU VM above (scripted:
the Basics page scrolled to the spinner; *idle* = 3 s with the spinner visible, *scroll* = four 400 ms
swipes, every frame is a full repaint):

| | before 2× | before 3× | after 2× | after 3× |
|---|---:|---:|---:|---:|
| idle frame (spinner tick) | 32 ms | 65 ms | 1.9 ms | 1.3 ms¹ |
| scroll frame (whole screen) | 38 ms | 80 ms | 5.6 ms | 12.3 ms |
| frames presented in the 3 s idle | 59 | 59 | 30 (only the 24×24 spinner) | 30 |

¹ Within noise of 2×: the PHP side (rebuild + layout + display list) dominates; the raster is a few
thousand pixels.

Web (`--target web`, headless Chromium 400×760 CSS px, synthetic input dispatched in the page);
*presents* = frames the app drew and copied to the canvas, *rAF* = frames the browser could show:

| | before 2× | before 3× | after 2× | after 3× |
|---|---:|---:|---:|---:|
| idle at the top (spinner off-screen): presents / rAF per s | 19.6 / 58 | 15 / **0.2** | 0 / 60 | 0 / 60 |
| spinner visible: presents / rAF / Mpx copied per s | 19.3 / 59 / 23.5 | — ² | 10 / 60 / 0.02 | 10 / 60 / 0.05 |
| wheel scrolling: presents / rAF per s | 21 / 60 | — ² | 50 / 59 | 34 / 60 |
| drag scrolling: presents / rAF per s | 23 / 42 | — ² | 48 / 60 | 32 / 55 |

² The page did not answer: scripted input and even `page.evaluate()` timed out after 300–900 s.

The Tasks app (`examples/tasks`) presents nothing while idle at 2× and 3× (rAF 60).

### Checking the pixels

`examples/gallery/screenshots.txt` and a 23-shot stress script (wheel and swipe scrolling, flings, hover
moves, typing, sheet/dialog/page transitions and the dark-mode switch caught mid-animation, the spinner)
were rendered with the old and the new renderer at scales 2 and 3 and compared pixel by pixel. With the
`double` image path the result was identical (0 different pixels in all 33 images, and identical to
`PHPN_UI_FULL_REDRAW=1`), so damage tracking and the span fills change nothing. The fixed-point image
interpolation changes at most 1 level of one channel on a few image pixels (10 pixels in the 3× gallery
screenshots, ~2800 of 2.7 M in frames that show a whole photo).

The Win32 partial present was checked under wine + Xvfb: `tools/desktop-gallery-demo.txt` with a settle wait
before each mark, the window's client area cut out of each screen capture and compared with the app's own frame
(`shot`) — 0 different pixels in all 7 (a source-origin bug of the first version showed up as wrong strips).
