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
  traced, not zeroed), *entries* (array hash tables: traced precisely, only the key string and the
  value pointer of each entry) and *small array* (below: the header traced conservatively, the entries
  precisely, the index not at all).
- Arrays of up to 4 elements (`PHPN_ARR_SMALL`, the capacity of a new array) are one block: the header, the 4
  entries and the 8-slot hash index follow each other (256 bytes), instead of three blocks (header, entries,
  index). Building a row such as `['id' => $id, 'label' => $l]` is one allocation, and reading a key of a cold
  array is one cache miss instead of three. An array that outgrows the block moves its entries (and index) to
  blocks of their own, and the slots left behind are cleared so the collector does not keep their old values.
  These blocks have a kind of their own, so the marking reads only the pointer payloads of the entries, as for
  an entries block, and skips the index: traced word by word, the integers, hashes and type words of the
  entries cost a lookup each.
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
- Heap growth: the next collection starts once the program has allocated as much as the heap that survived the
  last one (at least `PHPN_GC_THRESHOLD`, 32 MB), so the heap at most doubles. When collecting takes more than 10%
  of the time since the previous collection (a big live heap and much allocation), the allowance goes up to 1.5×
  the surviving heap (at most 256 MB more); below 4% it goes back down. `PHPN_GC_GROWTH=N` fixes it at N percent
  of the surviving heap (100: the default doubling).
- On Linux the 2 MB chunks are aligned to 2 MB and marked `MADV_HUGEPAGE`, so where transparent huge pages are
  enabled (`madvise` or `always`) the heap uses fewer TLB entries (marking and the program's random accesses to a
  big heap miss the TLB less). `PHPN_GC_HUGE=0` turns this off. In incremental collection, which write-protects
  the heap in 16 KB grains, only the chunks of string data, which are never protected, are huge pages. In
  generational collection every chunk is: the protection splits a huge page into small ones, but the first touch
  of each chunk is still one page fault instead of 512. Blocks of 256 KB and more are mappings of their own, page-aligned, so a scanned one can be protected grain
  by grain and still grows with `mremap` (its protection is lifted first).
- `PHPN_GC_STRESS=N` — GC on every Nth allocation; `PHPN_GC_DEBUG=1` / `PHPN_GC_STATS=1` — statistics
  at exit (collections, total time, pause max/average/p50/p99, marking time, live and peak heap; in
  incremental mode also the number of steps, the longest step and final pause, and the barrier traps);
  `PHPN_GC_STATS=2` also prints every pause as it happens (`[gc] pause full|step|final`).
- String builders that own their buffer (`.=` in a loop, `implode`, `str_replace`, `sprintf`,
  `json_encode`, `preg_replace`, `json_decode` strings) grow it in place and free the old copy at once
  instead of leaving it for the GC; the result is trimmed to an exact-size copy when that saves memory.
- `__destruct` (gc.c, "__destruct"): no reference counts. While objects of a class with a program-declared
  destructor exist (`phpn_eager_live`), the places where a last reference may go (an assignment over an array,
  closure or object; `unset()` of an element or property; a discarded statement result; a return below the depth
  of a candidate; an exception unwinding) walk the dropped value (bounded) for such objects, the candidates. At the
  next statement or echo a check runs from a clean point (callee-saved registers cleared, the runtime's own frames
  skipped): a quick breadth-first search from the stack and roots that only proves candidates referenced, else a
  full collection that classifies the garbage (Kahn peel: a finalizable object the peel reaches is free, one under
  it or in a cycle is held). Free ones are destructed in drop order, then a check after each destructor finds what
  it released (depth first). Stale words the check does not count: pointers into array entry tables and to the
  objects the running pass destructed (marked after the classification, so memory stays safe). `gc_collect_cycles()`
  destructs held cycles and counts their objects and non-empty arrays, then collects them. At exit: the globals,
  last to first (a probe collection per variable), then every remaining object in creation order.
- `__destruct` stale words: a check must not count the copies of a pointer that C code left in dead stack slots
  (spill slots, argument copies, sret slots). The frame of the PHP function that runs the check is scanned as a
  region (`frame_top_above`): in the region only the words the generated code passes as live (`PHPN_STMT_L`,
  `PHPN_LIVE_CHECK`: the variables and live temporaries of the statement) count (exact), or, on the web, any word
  except one that points to a candidate, one of the latest 256 dropped blocks (kept across checks, so a garbage
  cycle's object without a destructor stays ignored until `gc_collect_cycles()`) or a held one (fuzzy). Regions: at
  the top level (`sp == phpn_main_sp`, `phpn_main` is `noinline`) exact up to `phpn_main_top`; in a function on
  Windows x64 exact from the function's unwind codes (`win_unwind()`, after `RtlLookupFunctionEntry`) to the caller's
  frame, minus the slots where the frame saved the caller's callee-saved registers (they hold the caller's values,
  scanned normally). Not `RtlVirtualUnwind`: GCC sets rbp early in some prologues (a function that calls `setjmp`)
  while the save offsets are from the final rsp, and the unwinder then reads past the frame (beyond a fiber stack's
  top: a crash); `win_unwind()` replays the prologue from the entry instead; in a function on
  System V x86-64 and AArch64 ELF (Linux, Android) the same from the DWARF call frame information (`cfi_frame()`):
  the check's entry point (`noinline`) takes the return address into the function, its stack pointer
  (`__builtin_dwarf_cfa()`) and its frame pointer (from its own frame record); `_Unwind_Find_FDE()` (libgcc, LLVM
  libunwind) finds the function's FDE, and a small interpreter runs the CIE's and the FDE's instructions up to the
  call: the CFA (stack or frame pointer plus an offset) ends the frame, and the registers saved at an offset of the CFA
  are the caller's (kept). The result depends only on the return address and is cached by it (256 entries), so a check
  costs no more than before. The stack pointer is checked against the call's (x86-64: the entry point's CFA; AArch64:
  x29 must point where the frame saved its caller's x29); a CFA rule or a saved register it cannot place (an
  expression, a register saved in another register, no unwind tables) leaves the frame conservative. On Mach-O
  (macOS, iOS; x86-64 and arm64) `_dyld_find_unwind_sections()` gives the image's `__TEXT,__unwind_info` and
  `__TEXT,__eh_frame`: the function's compact unwind encoding is looked up in `__unwind_info` (`cu_find()`: the
  first-level index, then a regular or compressed second-level page). clang emits no FDE for most functions there,
  only a compact encoding, so a frame-pointer encoding is decoded directly (`cfi_compact()`: x86-64
  `UNWIND_X86_64_MODE_RBP_FRAME`, the CFA is rbp + 16 and up to five registers sit from rbp - 8 * offset; arm64
  `UNWIND_ARM64_MODE_FRAME`, the CFA is x29 + 16 and the x19/x20 ... d14/d15 pairs the bits name sit right below the
  frame record); a DWARF-mode encoding gives the FDE's offset in `__eh_frame`, run by the same interpreter as on ELF;
  a function the compact table does not cover is searched for in `__eh_frame` (`cfi_scan()`); a frameless encoding
  leaves the frame conservative (Darwin keeps frame pointers, so a PHP function that calls the check has one). No
  compiler flag is needed (`-femit-dwarf-unwind=always` would add FDEs, but is not required). The decoder was checked
  off-target against the prologues of generated code linked as Mach-O with `ld64.lld` (x86-64 and arm64, `-O0` to
  `-O3`); the macOS CI job runs the destructor tests (`93_destruct_frames`, `95_destruct_native_frames`) on hardware.
  `PHPN_NO_CFI_FRAMES` turns the exact frames off on ELF and Mach-O. In a function on
  the web fuzzy up to the caller's frame (`PFrame.sp`, the wasm shadow stack pointer at the call). Other native code
  (32-bit, no unwind information) scans function frames conservatively (callee-saved registers of callers are saved
  inside them, unlocated). Win64
  passes a `Value` argument by reference to a caller copy and returns it through an sret slot, wasm32 does the same and
  keeps `-O0`-style allocas and ASYNCIFY spill slots: these were the stale copies that made destructors late there.
  A check scans the main stack only up to `phpn_main_top` (`main_stack_end`): main()'s and the startup frames hold
  no PHP value. Callee-saved registers are cleared before a check (`PHPN_CLOBBER_SAVED`: also xmm6-15 on Windows,
  d8-d15 on aarch64). Candidates dropped by a return move to the end of the candidate list (`phpn_dtor_scope_exit`),
  so a function's locals are destructed after what was dropped before the call, as in PHP; when an exception unwinds
  several frames at once (`phpn_dtor_unwind_exit`), the deepest frame's go first, as PHP destroys them.
- `__destruct` owning variables (src/Compiler/OwnVars.php): a local (or the top level's variables, when no include
  or `$GLOBALS` can reach them) whose every assignment is `new C(...)` of a program class with a destructor and no
  magic accessors, whose constructor does not leak `$this` (a "this-safe" scan of the constructor and the methods it
  calls), and that is only read by `->`, method calls and comparisons, gets a flag `ow_x`. Overwrite, `unset()`, a
  return or the end of the function call `phpn_own_release` while the flag says the variable still owns the object:
  the object leaves the finalizer set and candidate list, its destructor runs, then what it referenced is dropped as
  usual. No search, no collection. An array variable `$a = []` whose elements are only written from such `new` and
  read by `count`/`array_key_*`/element access gets the same through `phpn_own_dim_set`, `phpn_own_dim_append`,
  `phpn_own_unset_dim` and `phpn_own_release_arr` (elements in order). Any other use (a copy, a by-reference, a
  closure, `compact`) clears the flag or rejects the variable, so the slow path stays correct; in a function with a
  `try` the flag is `volatile` (it must survive a longjmp). `new C;` as a statement uses `phpn_new_release`.
- Built with `-fsanitize=address`, freed blocks and the unused tail of each block are poisoned, so
  AddressSanitizer reports use-after-free of GC memory (its use-after-return mode is turned off: the
  conservative stack scan cannot see ASan's heap-allocated frames).

### Default mode: generational when it pays off

The default mode (`PHPN_GC` unset, `PHPN_GC=auto` or phpn.json `"gc": "auto"`) starts stop-the-world and becomes
[generational](#generational-mode) by itself, on Linux (elsewhere it stays stop-the-world):

- **When.** At the end of a full collection after which at least `PHPN_GC_AUTO_MIN` bytes (64 MB) are live: the
  marks of that collection stay as the old generation, the heap is write-protected and the next collections are
  minor ones every `PHPN_GC_NURSERY` bytes. Programs with a smaller heap never get there and pay nothing (their
  full collections are short, and the headroom between them is small in absolute terms).
- **Why.** A program that keeps a big heap while it allocates and drops short-lived data (a server with a catalog
  or a cache, request after request) needs a full collection only when the old heap has grown by the threshold:
  the heap stays near what is live (`bench/programs/service.php`: peak RSS 300 → 137 MB, below PHP's 159 MB),
  where a stop-the-world collector lets it grow by the whole threshold (1–1.5× the live heap) between collections.
- **Programs that keep what they allocate.** While a program builds its data (loading a catalog, decoding a big
  document) a minor collection finds most of its nursery alive and would mark it once more than the full
  collections do. After a minor collection that keeps more than half of its nursery, the next nurseries (2, then
  up to 4 in a row) are *promoted whole*: every block allocated since the last collection becomes old without
  marking, the dead ones too (they wait for the next major collection, as they would without generations). Then
  a minor collection looks again; one that frees most of its nursery brings the minor collections back, so at most
  4 nurseries (16 MB) of garbage go old when a program switches from loading to serving.
- **When not.** A program that writes all over its old heap (`bench/programs/orm.php`) makes each minor
  collection rescan most of it: when the remembered set of a minor collection (the old blocks in written grains)
  is more than twice the nursery, the heap is unprotected and the mode goes back to stop-the-world, with the next
  full collection where the next major one would have been. It is tried again only after a full collection that
  finds that more than half of what was allocated since the previous one died. The decision counts bytes, not
  time, so it is the same on a busy machine.
- **Data that outlives a nursery but not the program.** `json_decode()` of a big document in a loop
  (`bench/programs/json.php`): each decoded tree survives the minor collections (it is still being built), so it
  is promoted, and it dies at the next round, so only a major collection frees it. Such a program gains nothing
  from the generations and pays for the write protection. At a major collection that frees more than half of what
  the old generation grew by since the previous major one, the mode goes back to stop-the-world, and it is tried
  again only after 4, then 16, then 64 full collections.
- **Cost.** The heap chunks are transparent huge pages in this mode too: write protection splits them into small
  pages (the kernel keeps them mapped), but each 2 MB is first touched with one page fault instead of 512. What a
  program that builds a big heap still pays is the barrier traps and the minor collections that check whether it
  still does: `json.php`, whose live heap passes 64 MB while it decodes, runs generational until its first major
  collection, and is about 6% slower than in the pure stop-the-world mode (see
  [performance](performance.md#json-and-the-default-collector-december-2026)).
- `PHPN_GC=stw` keeps the pure stop-the-world collector. `PHPN_GC_STATS=1` prints how often the mode switched
  (`[gc] auto: ...`). `PHPN_GC_STRESS=N` switches at every other full collection and back after every fifth minor
  one, so the test suite runs both ways and the switches.

### Incremental mode

`PHPN_GC=incremental` (at run time) or `"gc": "incremental"` in `phpn.json` (the default of the built program;
`PHPN_GC` still overrides it) replaces the one long stop-the-world collection by an incremental one: the marking
runs in short budgeted steps between allocations, and only a short final pause remains. It is opt-in: the
default stays `auto` (stop-the-world, generational for big heaps), because the incremental mode trades shorter pauses for more total GC work, a higher peak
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
| `PHPN_GC=incremental` / `stw` / `auto` | the collector mode (default `auto`, or phpn.json `"gc"`; see also the generational modes below) |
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

### Generational mode

`PHPN_GC=generational` (or `"gc": "generational"` in `phpn.json`) adds a young generation: frequent *minor*
collections free the blocks allocated since the last collection that are already garbage, and only occasional
*major* collections mark the whole heap. `PHPN_GC=generational+incremental` makes the major collections incremental
(as above), so a large heap is neither marked often nor in one long pause. Both are opt-in (see the measurements in
[performance](performance.md#generational-gc-december-2026)); the [default mode](#default-mode-generational-when-it-pays-off)
switches to the plain generational mode by itself when it pays off.

- **Generations without moving.** The collector never moves a block (pointers are found conservatively), so the
  generation of a block is its mark bit, kept after the sweep ("sticky mark bits"): a marked block is *old*, a
  block allocated since the last collection (allocation bit set, mark bit clear) is *young*. A minor collection
  marks from the roots, and the marking stops at every old block (it is marked already), so it only traces the
  young blocks that are reachable; the sweep then frees the young blocks left unmarked and the survivors are old
  (promoted at their first collection: a promotion age above one would need age bits and a remembered set for the
  old blocks pointing at not-yet-promoted ones; in `service` a minor collection promotes ~5% of the nursery, so
  an age above one would save little there, while programs that build big structures (`orm`, `arrays`) keep nearly
  all of it whatever the age). Only the pages that were allocated from since the last collection can hold young blocks, so
  the minor sweep visits only those.
- **Nursery.** A minor collection runs each time the program has allocated `PHPN_GC_NURSERY` bytes (4 MB). Its pause
  depends on what survives and on the remembered set, not on the size of the heap.
- **Remembered set: the incremental mode's barrier.** An old block that points to a young one must be scanned by
  the minor collection. Such a pointer can only appear through a store into the old block after the last
  collection, and the page-protection barrier records those stores: after every collection the grains that hold
  old blocks are write-protected, a store traps once and makes its grain writable, and the minor collection scans
  the old blocks in the writable grains (and the writable grains of old large blocks) before it protects them
  again. The roots, the C stack and registers and the stacks of suspended generators are always scanned.
- **Allocation rotation.** Allocation reuses the free blocks between old ones, so a protected grain would trap at
  the next allocation in it. After a minor collection, a page that is more than 1/4 old is *retired*: it leaves the
  allocation until the next major collection and stays protected; a mostly free page stays in the rotation (the
  next young blocks are allocated there) and writable (its few old blocks are rescanned at each minor collection).
  Grains that the program writes again right after they were protected ("hot" grains, e.g. a counter in an old
  object) are left writable for 8 minor collections instead of trapping at each.
- **Major collections** clear the mark bits and mark everything: stop-the-world, or incrementally with
  `generational+incremental` (then with no minor collections while the cycle runs: its steps take their place; a
  heap whose full collection is predicted under `PHPN_GC_PAUSE` is collected stop-the-world). A major collection
  starts when the heap has grown by the usual threshold (max(heap after the last major collection,
  `PHPN_GC_THRESHOLD`)), and the first collection of the program, at the first nursery, is a (small) major one.
- **When generations do not pay.** A program that keeps most of what it allocates (building a big data structure)
  or writes all over its old heap gains nothing from minor collections: they promote nearly everything or rescan
  most of the heap. Each minor collection compares its cost per MB freed with that of a major collection (its
  marking time per surviving MB over the garbage a major collection frees); after two that cost more, the minor
  collections stop until the next major collection, and the program is collected as without generations.
  `PHPN_GC_ADAPT=0` turns this off (tests).
- `__destruct`: a young object found unreachable by a minor collection is queued as in a full one; an old one only by a
  major collection or `gc_collect_cycles()`, which is always a full collection. `PHPN_GC_STRESS=N` makes every
  8th forced collection a major one and the others minor.
- `PHPN_GC_STATS=1` adds a line with the minor and major collections, the longest minor pause, the bytes promoted
  and the barrier traps; `PHPN_GC_STATS=2` prints each pause, minor ones as `[gc] pause minor`.
- Targets: Linux, macOS, Android and Windows use the same barrier as the incremental mode (`mprotect` and a
  `SIGSEGV`/`SIGBUS` handler; `VirtualProtect` and a vectored exception handler). WebAssembly has no page
  protection and no fault handler: the `web` target ignores the setting and stays stop-the-world (a software
  card-marking barrier would need every store in the generated code and the runtime instrumented).

| Variable | Meaning |
|---|---|
| `PHPN_GC=generational` / `generational+incremental` | the generational modes (phpn.json `"gc"` takes the same values) |
| `PHPN_GC_NURSERY=bytes` | allocation between two minor collections (4 MB; at least 64 KB) |
| `PHPN_GC_ADAPT=0` | keep the minor collections even when they cost more than they free |
| `PHPN_GC_AUTO_MIN=bytes` | default mode: the live heap from which it becomes generational (64 MB) |

## Exceptions and generators

- Exceptions: `setjmp`/`longjmp`; runtime errors can be caught too.
- Generators: each runs on its own stack, with assembly context switching (x86_64 SysV, Win64, ARM64). An
  interpreted generator with no `yield` inside a `try` and no `yield from` is stackless instead (`PGen.step`): its
  frame is a heap block the GC scans, and it runs on its consumer's stack.
- Dropped suspended generators and fibers (gen.c `phpn_gen_finalize`): a generator whose body has a `yield` inside a
  `try` with `finally` (the compiler's `scanFinally()`: `phpn_gen_fin()` around its `phpn_gen_new()`), and every
  started fiber of a program with a `finally` (`phpn_fiber_fin`), is registered as finalizable, as an object with a
  `__destruct` (such a program counts as one with destructors: nothing changes for the others). When the
  `__destruct` machinery finds it garbage while it is suspended (unset, overwrite, end of scope, or shutdown: the
  globals last to first, then creation order), it is resumed with a throw of an internal non-`Throwable` object: no
  `catch` matches it, so only the `finally` blocks run. A `yield`, `yield from` or `Fiber::suspend()` there throws
  PHP's "force-closed" Error; an exception from a `finally` block comes out where the generator was dropped (at
  shutdown they are chained, the last reported as uncaught). The Kahn peel does not count the `PGen`'s back
  reference to its object nor the object's copies on its own stack (a dropped generator does not keep itself
  alive). A generator resumed from another call depth rebases its `try` chain, and a fiber saves the frames of its
  shadow call stack while suspended and puts them back on top of the resumer's, so stack traces stay right. Web
  ASYNCIFY builds of programs that suspend scan every wasm local, dead ones included, so there a dropped generator's
  `finally` blocks may run later (at shutdown at the latest); JSPI builds are exact. A generator that is running
  its delegate when the fiber inside it is suspended is left to that fiber. After a fatal error (`E_USER_ERROR`)
  nothing is finalized (`phpn_gc_mark_destructed()`, as PHP marks every object destructed). In a program with
  destructors, the end of the script runs one full check (`phpn_dtor_end_of_script()`), so what its last statements
  dropped without a candidate (a temporary passed to a native function) is destructed before the shutdown functions.
- Call stack: the `PHPN_FRAME` shadow stack → stack traces.
