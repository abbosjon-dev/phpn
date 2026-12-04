# Performance

How fast is a phpn binary compared with running the same file with `php`? The suite in
[`bench/`](https://github.com/abbosjon-dev/phpn/tree/main/bench) answers this with eight small programs.
Short version: phpn is **4–5× faster on function calls and numeric loops**, about **1.8–2.5× faster on
arrays and objects**, and **about as fast as PHP (1.0–1.3×) on code that is mostly string, regex and
JSON work done by builtins**. The WebAssembly build is slower than native PHP.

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
| phpn wasm | `phpn build program.php --target web` (`-O3`, the web default), run with `node` (`PHPN_WEB_NODE=1`) |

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
| fib | 530 ms | 201 ms (2.6×) | 113 ms (**4.7×**) | 136 ms (3.9×) | 358 ms (1.4×) |
| mandelbrot | 366 ms | 166 ms (2.2×) | 79 ms (**4.6×**) | 78 ms (4.7×) | 198 ms (1.7×) |
| binary_trees | 865 ms | 587 ms (1.5×) | 344 ms (**2.5×**) | 387 ms (2.2×) | 1246 ms (0.62×) |
| arrays | 606 ms | 537 ms (1.1×) | 339 ms (**1.8×**) | 377 ms (1.6×) | 665 ms (0.68×) |
| sqlite | 367 ms | 324 ms (1.1×) | 296 ms (**1.2×**) | 336 ms (1.1×) | 1416 ms (0.22×) |
| strings | 237 ms | 197 ms (1.2×) | 215 ms (**1.1×**) | 213 ms (1.1×) | 318 ms (0.64×) |
| regex | 274 ms | 284 ms (0.96×) | 282 ms (**0.97×**) | 253 ms (1.1×) | 1366 ms (0.20×) |
| json | 481 ms | 471 ms (1.0×) | 358 ms (**1.3×**) | 314 ms (1.5×) | 667 ms (0.54×) |
| **geometric mean** | 1.0× | **1.38×** | **1.90×** | **1.84×** | **0.59×** |

The wasm column comes from a separate run (`php bench/run.php --engines php,wasm --runs 9`, after the web
default changed from `-Oz` to `-O3`); its ratios are against PHP in that run (PHP `fib` 502 ms, `json` 362 ms…).
The same column was 0.44× with `-Oz` in the full run above.

Peak RSS:

| Program | PHP 8.3.6 | PHP + JIT | phpn -O2 | phpn -O3 | phpn wasm (node) |
|---|---:|---:|---:|---:|---:|
| fib | 31.9 MB | 35.2 MB | 2.7 MB | 2.6 MB | 46.0 MB |
| mandelbrot | 31.8 MB | 35.1 MB | 2.6 MB | 2.7 MB | 47.6 MB |
| binary_trees | 43.7 MB | 47.1 MB | 40.2 MB | 40.2 MB | 100.6 MB |
| arrays | 67.8 MB | 71.4 MB | 83.6 MB | 83.7 MB | 163.9 MB |
| sqlite | 35.6 MB | 39.1 MB | 50.0 MB | 49.9 MB | 267.9 MB |
| strings | 148.8 MB | 152.3 MB | 129.8 MB | 129.9 MB | 179.5 MB |
| regex | 168.0 MB | 171.4 MB | 210.4 MB | 210.5 MB | 316.4 MB |
| json | 147.5 MB | 151.2 MB | 194.9 MB | 194.9 MB | 214.5 MB |

PHP itself ran 5–20% slower in this run than in the previous one (e.g. `fib` 483 → 530 ms with the
same PHP), which lifts every ratio a little; compare the milliseconds of the same column across runs
with care. In repeated 5-run measurements of the three builtin-heavy programs, phpn -O2 came out at
1.2–1.4× (`json`), 0.97–1.3× (`regex`) and 1.0–1.1× (`strings`) of PHP.

### String, regex and JSON work (December 2026)

Before → after for phpn -O2, from the previous `results.json` and this one (CPU-time ratios are less
noisy than wall time on this VM):

| Program | phpn wall | ratio vs PHP (wall) | ratio vs PHP (CPU) | phpn peak RSS |
|---|---:|---:|---:|---:|
| strings | 258 → 215 ms | 0.87× → 1.1× | 0.87× → 1.09× | 181 → 130 MB |
| regex | 412 → 282 ms | 0.69× → 0.97× | 0.69× → 0.96× | 301 → 210 MB |
| json | 555 → 358 ms | 0.68× → 1.3× | 0.69× → 1.41× | 330 → 195 MB |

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
ASYNCIFY because `PDOStatement` iteration was a generator). Apps that block can use `--jspi`: 1.07–1.58× (about
1.28× in geometric mean) over ASYNCIFY on the same programs (node 24, CPU time).

Binary size: about 400 KB (-O2) / 445 KB (-O3) per program, 590 KB with SQLite; wasm about 780 KB
with `-O3` (715 KB with `-Oz`; + JS glue), 2.9 MB with SQLite.

## Reading the numbers

- **Where phpn wins.** Code that stays in user functions and local `int`/`float` variables compiles to
  plain C (see [type inference](runtime.md#type-inference)): `fib` and `mandelbrot` are 4–5× faster than
  PHP and about 2× faster than PHP's tracing JIT. Object and array code (`binary_trees`, `arrays`) still
  goes through the generic `Value` type but avoids the interpreter: 1.5–2×.
- **Builtin-heavy code.** `strings`, `regex` and `json` spend most of their time inside builtins,
  which in PHP are mature C too, so compiling the PHP around them gains little; they are now roughly
  at parity with PHP (`json` ahead). What decides them is the memory manager: these programs allocate
  millions of short strings and array entries. PHP frees them at once by reference counting; phpn
  uses a mark & sweep heap. The work described under *String, regex and JSON work* below cut the GC
  share (finer size classes, precise scanning of array tables, string builders that free their old
  buffers, bump allocation) and the per-call overhead of the builtins. Peak RSS is still about
  1.25–1.3× PHP's for `json` and `regex` (the GC lets the heap grow to about twice the live data
  before collecting) and below PHP's for `strings`. Small programs use 2.6 MB instead of PHP's 31 MB
  baseline.
- **`-O3` vs `-O2`**: no consistent difference; the default `-O2` is the right choice.
- **The JIT** helps PHP only on `fib` and `mandelbrot`; on builtin-heavy programs it is neutral.
- **WebAssembly** is 1.6–3.5× slower than native phpn (without ASYNCIFY; 2–6× with it). Reasons: V8's wasm code is slower than GCC's native code,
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
