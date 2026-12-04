# Performance

How fast is a phpn binary compared with running the same file with `php`? The suite in
[`bench/`](https://github.com/abbosjon-dev/phpn/tree/main/bench) answers this with eight small programs.
Short version: phpn is **4–5× faster on function calls and numeric loops**, about **1.5–2× faster on
arrays and objects**, and **slower than PHP (0.7–0.9×) on code that is mostly string, regex and JSON
work done by builtins**. The WebAssembly build is slower than native PHP.

![Benchmark chart](../screenshots/bench.png)

## Running it

```bash
php bench/run.php                    # all programs, all engines found, 5 runs each
php bench/run.php --runs 9 --chart   # + docs/screenshots/bench.png (needs php-gd)
php bench/run.php --only fib,json --engines php,phpn-O2
php bench/run.php --no-wasm          # skip WebAssembly (each wasm build takes 10–20 s)
php bench/run.php --chart-only       # redraw the chart from bench/results.json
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
| `regex` | `preg_match`, `preg_match_all`, `preg_replace`, `preg_split`, `preg_replace_callback` over a 120k-line log |
| `json` | `json_encode` / `json_decode` (arrays and objects) of 20k records, five rounds |
| `sqlite` | PDO + SQLite in memory: 100k prepared inserts in a transaction, aggregates, 50k lookups |

## Engines

| Engine | Command |
|---|---|
| PHP | `php program.php` (CLI, opcache off — the CLI default) |
| PHP + JIT | `php -d opcache.enable_cli=1 -d opcache.jit=tracing -d opcache.jit_buffer_size=64M program.php` |
| phpn -O2 | `phpn build program.php -O2` (the default level), then `./program` |
| phpn -O3 | `phpn build program.php -O3` |
| phpn wasm | `phpn build program.php --target web` (`-Oz`, the web default), run with `node` (`PHPN_WEB_NODE=1`) |

## Method

- Wall time is the **median** of N runs (N = 9 below). Runs are interleaved round-robin across engines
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
| CPU | Intel Xeon @ 2.30 GHz, 4 vCPUs (KVM virtual machine) |
| Memory | 15 GB |
| OS | Linux 6.18 x86_64 (Ubuntu 24.04 userland) |
| PHP | 8.3.6 NTS CLI, Zend OPcache 8.3.6 |
| C compiler | GCC 13.3.0 |
| node / emscripten | node 22.23, emcc 7.0.1 |

## Results

Wall time, median of 9 runs (ratio vs PHP without JIT; >1 is faster than PHP):

| Program | PHP 8.3.6 | PHP + JIT | phpn -O2 | phpn -O3 | phpn wasm (node) |
|---|---:|---:|---:|---:|---:|
| fib | 483 ms | 181 ms (2.7×) | 104 ms (**4.6×**) | 100 ms (4.8×) | 823 ms (0.59×) |
| mandelbrot | 313 ms | 162 ms (1.9×) | 68 ms (**4.6×**) | 68 ms (4.6×) | 317 ms (0.99×) |
| binary_trees | 700 ms | 593 ms (1.2×) | 348 ms (**2.0×**) | 348 ms (2.0×) | 1488 ms (0.47×) |
| arrays | 485 ms | 401 ms (1.2×) | 310 ms (**1.6×**) | 309 ms (1.6×) | 993 ms (0.49×) |
| sqlite | 314 ms | 312 ms (1.0×) | 346 ms (**0.91×**) | 326 ms (0.96×) | 1568 ms (0.20×) |
| strings | 226 ms | 210 ms (1.1×) | 258 ms (**0.87×**) | 279 ms (0.81×) | 532 ms (0.42×) |
| regex | 285 ms | 278 ms (1.0×) | 412 ms (**0.69×**) | 404 ms (0.71×) | 1801 ms (0.16×) |
| json | 375 ms | 387 ms (0.97×) | 555 ms (**0.68×**) | 560 ms (0.67×) | 1476 ms (0.25×) |
| **geometric mean** | 1.0× | **1.29×** | **1.49×** | **1.50×** | **0.38×** |

Peak RSS:

| Program | PHP 8.3.6 | PHP + JIT | phpn -O2 | phpn -O3 | phpn wasm (node) |
|---|---:|---:|---:|---:|---:|
| fib | 31.4 MB | 34.8 MB | 2.6 MB | 2.7 MB | 45.9 MB |
| mandelbrot | 31.5 MB | 34.8 MB | 2.6 MB | 2.7 MB | 47.2 MB |
| binary_trees | 43.4 MB | 46.7 MB | 44.5 MB | 44.6 MB | 105.8 MB |
| arrays | 67.5 MB | 71.0 MB | 85.1 MB | 85.1 MB | 201.1 MB |
| sqlite | 35.3 MB | 38.9 MB | 59.7 MB | 59.8 MB | 269.4 MB |
| strings | 148.5 MB | 151.9 MB | 180.8 MB | 180.9 MB | 212.2 MB |
| regex | 167.7 MB | 171.0 MB | 300.8 MB | 300.8 MB | 466.5 MB |
| json | 147.4 MB | 150.8 MB | 329.7 MB | 329.7 MB | 410.3 MB |

Binary size: about 400 KB (-O2) / 445 KB (-O3) per program, 590 KB with SQLite; wasm about 840 KB
(+ JS glue), 3 MB with SQLite.

## Reading the numbers

- **Where phpn wins.** Code that stays in user functions and local `int`/`float` variables compiles to
  plain C (see [type inference](runtime.md#type-inference)): `fib` and `mandelbrot` are 4–5× faster than
  PHP and about 2× faster than PHP's tracing JIT. Object and array code (`binary_trees`, `arrays`) still
  goes through the generic `Value` type but avoids the interpreter: 1.5–2×.
- **Where PHP wins.** `strings`, `regex` and `json` spend most of their time inside builtins, which in
  PHP are mature C too, so compiling the PHP around them gains little. What is left is the memory
  manager: these programs allocate millions of short strings and array entries. PHP frees them
  immediately by reference counting into a fast free list; phpn allocates from a mark & sweep heap
  (zeroing non-string blocks, tracing the live heap on every collection). This is also why peak RSS is
  up to 2× PHP's for allocation-heavy programs: the GC lets the heap grow to about twice the live data
  before collecting. Small programs, on the other hand, use 2.6 MB instead of PHP's 31 MB baseline.
- **`-O3` vs `-O2`**: no consistent difference; the default `-O2` is the right choice.
- **The JIT** helps PHP only on `fib` and `mandelbrot`; on builtin-heavy programs it is neutral.
- **WebAssembly** is 2–6× slower than native phpn. Reasons: the web build is linked with `ASYNCIFY`
  (the blocking event loop and the GC's stack scan need it), which instruments functions that may
  unwind; it is optimized for size (`-Oz`); and V8's wasm code is slower than GCC's native code.
  On `fib`, building with `-Os` or `-O3` instead of `-Oz` made the wasm about 2× faster for a 3–8%
  bigger `.wasm`; on the allocation-heavy programs the difference was within noise. `phpn build
  --target web -O3` keeps the level you pass.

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
