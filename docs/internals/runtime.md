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
- Marking is parallel on native targets: when the heap is 8 MB or more, the collecting thread shares the
  transitive marking with helper threads (one per idle CPU, keeping one CPU spare, at most 7 helpers). On Linux
  and Android the idle CPUs are counted at each collection from `/proc/loadavg` (the runnable threads, and the
  one-minute load): on a machine that is already busy (other programs, the other workers of a server) the
  collection stays on one thread, because a helper that loses its CPU in the middle of the marking holds up the
  whole round; the helper threads are only started once a collection can use them. Each thread has its own mark stack;
  a thread with spare work moves half of it to a shared pool while another thread is idle, mark bits are set
  with atomic operations, and big arrays are marked in 40 KB pieces so they spread over the threads. In the
  default (stop-the-world) mode the program is stopped during the whole collection, so no write barrier is
  needed; the incremental mode below spreads the marking over many short steps. A helper that only gets a CPU
  after the marking is over simply waits for the next collection: the collecting thread never waits for it.
  `PHPN_GC_THREADS=N` sets the number of marking threads (1: none); given explicitly, it also applies to
  small heaps and under `PHPN_GC_STRESS` (for testing). WebAssembly marks with one thread.
- Reference cycles are collected.
- `PHPN_GC_STRESS=N` — GC on every Nth allocation; `PHPN_GC_DEBUG=1` / `PHPN_GC_STATS=1` — statistics
  at exit (collections, total time, pause max/average/p50/p99, marking time, live and peak heap; in
  incremental mode also the number of steps, the longest step and final pause, and the barrier traps);
  `PHPN_GC_STATS=2` also prints every pause as it happens (`[gc] pause full|step|final`).
- String builders that own their buffer (`.=` in a loop, `implode`, `str_replace`, `sprintf`,
  `json_encode`, `preg_replace`, `json_decode` strings) grow it in place and free the old copy at once
  instead of leaving it for the GC; the result is trimmed to an exact-size copy when that saves memory.
- `__destruct` runs at the start of the next statement after GC finds the object; the rest run at program exit (in reverse order).
- Built with `-fsanitize=address`, freed blocks and the unused tail of each block are poisoned, so
  AddressSanitizer reports use-after-free of GC memory (its use-after-return mode is turned off: the
  conservative stack scan cannot see ASan's heap-allocated frames).

### Incremental mode

`PHPN_GC=incremental` (at run time) or `"gc": "incremental"` in `phpn.json` (the default of the built program;
`PHPN_GC` still overrides it) replaces the one long stop-the-world collection by an incremental one: the marking
runs in short budgeted steps between allocations, and only a short final pause remains. It is opt-in: the
default stays `stw`, because the incremental mode trades shorter pauses for more total GC work, a higher peak
heap and some kernel time (see the trade-offs below and [performance](performance.md)).

- **Write barrier by page protection.** The collector is conservative: any word in a scanned block may be a
  pointer, and compiled code stores into the heap everywhere (arrays, objects, closures, generator stacks,
  C helpers), so instrumenting every store is not practical — and would cost every program a check on every
  store. Instead, heap memory that the marking has already scanned is write-protected (`mprotect`; on Windows
  `VirtualProtect`) in 16 KB grains. The first store into such a grain faults; the handler (a `SIGSEGV`/`SIGBUS`
  handler, a vectored exception handler on Windows) makes the grain writable again, which records it as dirty.
  The fast path of a store costs nothing: no flag check, no card marking. Faults the collector does not own
  are passed on to the previous handler, so crashes are still reported normally.
- **Cycle.** A collection starts with a short pause (roots: globals, the C stack and registers, generator
  stacks) and write-protects the scanned heap. Then each allocation of about `PHPN_GC_STEP` bytes (256 KB) runs a
  marking step of about 4× that much work (the steps keep ahead of the program's allocation). When the mark
  stack is empty, the dirty grains are re-protected and their marked blocks pushed again (up to 4 passes, until
  what is left to rescan is small). The final pause rescans the roots, the stack, the grains still dirty,
  large blocks, generators and finalizer queues, then sweeps. Blocks allocated during the cycle start
  unmarked ("allocated white"): a pointer to one is either on the stack (rescanned in the final pause) or was
  stored into the heap, which made its grain writable (rescanned too). Protection is not lifted after the
  cycle: a grain becomes writable at its next store, and grains still protected cost nothing at the next start.
- **Large blocks** (over 2 KB) that may hold pointers are page-aligned in incremental mode and protected per
  grain, so a store into a big array only makes its 16 KB grain dirty, not the whole array. Scanned large
  blocks freed during a cycle are released after it. Pages of pointer-free (string) data come from separate
  chunks and are never protected.
- **Pacing.** A cycle starts a little before the heap reaches the collection threshold (at 3/4 of the
  allocation budget) and is finished at once if the program allocates more than twice the threshold before
  the marking is done. Each cycle measures the collector's speed; when a full collection of the live heap is
  predicted to take less than `PHPN_GC_PAUSE` ms (default 4), the next one is simply stop-the-world (small
  heaps do not pay the incremental overhead). `gc_collect_cycles()` always finishes a running cycle and then
  collects fully.
- **Bounded mappings.** Every protected range is a separate kernel mapping (VMA); the number of protected
  ranges is kept well under Linux's `vm.max_map_count` (65530) by coalescing neighbours and leaving the
  rest writable (they are then rescanned in the final pause).

Knobs (all read at start-up and at each `gc_collect_cycles()`):

| Variable | Meaning |
|---|---|
| `PHPN_GC=incremental` / `stw` | the collector mode (default `stw`, or phpn.json `"gc"`) |
| `PHPN_GC_STEP=bytes` | allocation between two marking steps (256 KB) |
| `PHPN_GC_PAUSE=ms` | target pause: heaps whose full collection is predicted below it are collected stop-the-world (4) |
| `PHPN_GC_THRESHOLD=bytes` | the minimum allocation between two collections (default 32 MB) |
| `PHPN_GC_EARLY=N` | start a cycle when `threshold / N` is left (4; 0 = start at the threshold) |
| `PHPN_GC_GRAIN=bytes` | protection grain, a power of two ≥ the OS page (16 KB) |

Trade-offs and limits:

- Pauses: on the ORM benchmark the longest pause goes from tens of milliseconds to a few. The total GC work
  grows (several passes, faults: ~2–5 µs each in the kernel) and the peak heap grows by 5–25 % (up to 65 % for `arrays`, which allocates a few huge arrays; the cycle runs
  while the program keeps allocating). Programs that allocate one huge block at a time can still see a
  pause near the stop-the-world one (the cycle must finish before the block is handed out).
- WebAssembly has no page protection: the `web` target is always stop-the-world (`PHPN_GC` is ignored).
- System calls that write into a protected heap block (e.g. `read()` straight into a string buffer that also
  holds pointers) would fail with `EFAULT` instead of faulting; the runtime's I/O buffers are string (atomic) memory,
  which is never protected, so this only matters for C code added to the runtime.
- Debugging an incremental program: tell gdb to ignore the barrier faults with
  `handle SIGSEGV nostop noprint` (lldb: `process handle SIGSEGV -s false -n false`).

## Exceptions and generators

- Exceptions: `setjmp`/`longjmp`; runtime errors can be caught too.
- Generators: each runs on its own stack, with assembly context switching (x86_64 SysV, Win64, ARM64).
- Call stack: the `PHPN_FRAME` shadow stack → stack traces.
