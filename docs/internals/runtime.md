# Runtime

## Values

Every PHP value is a 16-byte `Value` in C (tagged union): null, bool, int, float, string, array, object, closure.

| Type | Model |
|---|---|
| Array | ordered hash table + packed mode; **copy-on-write** (copied on write when `rc > 1`) |
| String | immutable; `.=` is amortized O(1) |
| Object | handle; properties in slots; `$this->x` → slot index, other accesses use an inline cache at the call site |
| Arithmetic | PHP 8: int overflow to float, `"5" + 5`, `"abc" + 1` → TypeError, the `==` table |

## Type inference

Local variables that are only ever `int` or only ever `float` inside a function become `int64_t`/`double` in C.
References, `global`, closure `use`, `compact/extract` and operations that may overflow fall back to `Value`.

## Memory

Custom allocator + conservative **mark & sweep GC**:

- 64 KB pages per size class (28 classes from 16 B to 2 KB, alloc/mark bitmaps), carved from 2 MB
  chunks and found through a two-level radix map; larger blocks are allocated separately.
- Allocation hands out runs of free blocks taken from one bitmap word (a pointer bump in the common
  case). Blocks have a kind: *scanned* (zeroed, traced conservatively), *atomic* (string data: never
  traced, not zeroed) and *entries* (array hash tables: traced precisely, only the key string and the
  value pointer of each entry).
- Roots: global variables, the C stack and registers, generator stacks.
- Reference cycles are collected.
- String builders that own their buffer (`.=` in a loop, `implode`, `str_replace`, `sprintf`,
  `json_encode`, `preg_replace`, `json_decode` strings) grow it in place and free the old copy at once
  instead of leaving it for the GC; the result is trimmed to an exact-size copy when that saves memory.
- `__destruct` runs at the start of the next statement after GC finds the object; the rest run at program exit (in reverse order).
- `PHPN_GC_STRESS=N` — GC on every Nth allocation; `PHPN_GC_DEBUG=1` — statistics (collections,
  live/freed blocks, time spent).
- Built with `-fsanitize=address`, freed blocks and the unused tail of each block are poisoned, so
  AddressSanitizer reports use-after-free of GC memory (its use-after-return mode is turned off: the
  conservative stack scan cannot see ASan's heap-allocated frames).

## Exceptions and generators

- Exceptions: `setjmp`/`longjmp`; runtime errors can be caught too.
- Generators: each runs on its own stack, with assembly context switching (x86_64 SysV, Win64, ARM64).
- Call stack: the `PHPN_FRAME` shadow stack → stack traces.
