/*
 * phpn memory manager: conservative mark & sweep GC.
 *
 *  - Small blocks (<= 2048 bytes) live in 64 KB pages, by size class.
 *  - Large blocks are separate (malloc; on Linux, from 256 KB a mapping of their own: see MAP_LARGE), in a list sorted
 *    by address.
 *  - Roots: registered global variables, the C stack and registers.
 *  - "Atomic" blocks (string bytes, index tables) are not scanned.
 *  - Interior pointers (into the middle of a block) also keep the block alive.
 *  - __destruct: garbage objects found by the GC run at the start of the next statement, the rest at program exit.
 *  - Incremental mode (PHPN_GC=incremental, native targets): marking is spread over small steps taken while the
 *    program allocates. Stores into the heap are tracked with page protection (a virtual-memory write barrier, see
 *    "incremental marking" below), and a short final pause rescans the roots and the pages written meanwhile.
 */
#ifndef _GNU_SOURCE
#define _GNU_SOURCE /* mremap */
#endif
#include "phpn.h"

#include <setjmp.h>
#ifdef __EMSCRIPTEN__
#include <emscripten.h>
#include <emscripten/fiber.h>
#include <emscripten/stack.h>
#endif
#include <stdio.h>
#include <stdlib.h>
#include <time.h>
#if defined(_WIN32)
#include <windows.h>
#elif !defined(__EMSCRIPTEN__)
#include <errno.h>
#include <signal.h>
#include <sys/mman.h>
#include <unistd.h>
#endif
/* the default collector mode (PHPN_GC unset): 1 incremental, 0 stop-the-world */
#ifndef PHPN_GC_INC_DEFAULT
#define PHPN_GC_INC_DEFAULT 0
#endif
/* 1: generational by default */
#ifndef PHPN_GC_GEN_DEFAULT
#define PHPN_GC_GEN_DEFAULT 0
#endif

/* AddressSanitizer builds (-fsanitize=address, for testing the runtime): free small blocks are poisoned, so a use
 * after phpn_free or after the GC freed a block is reported; the GC's own scanning reads raw memory unchecked */
#if defined(__SANITIZE_ADDRESS__)
#include <sanitizer/asan_interface.h>
#define POISON(p, n) ASAN_POISON_MEMORY_REGION((p), (n))
#define UNPOISON(p, n) ASAN_UNPOISON_MEMORY_REGION((p), (n))
#define NO_ASAN __attribute__((no_sanitize_address))
/* ASan's use-after-return mode moves locals to heap "fake stack" frames that the
   conservative stack scan cannot see, so live values would be swept: keep it off */
const char *__asan_default_options(void) { return "detect_stack_use_after_return=0"; }
#else
#define POISON(p, n) ((void)0)
#define UNPOISON(p, n) ((void)0)
#define NO_ASAN
#endif

#define PAGE_SIZE ((uintptr_t)65536)
#define MAX_SMALL 2048
#define SLACK 8 /* so "one past the end" pointers still land inside the block */

/* multiples of 16; 176/336/656/1296 fit array entry tables of 4/8/16/32 entries (40 bytes each + SLACK) exactly */
static const uint32_t size_classes[] = {16,  32,  48,  64,  80,  96,  112, 128, 144,  160,  176,  192,  224,  256, 288,
                                        336, 384, 448, 512, 576, 656, 768, 896, 1024, 1296, 1536, 1792, 2048};
#define N_CLASSES ((int)(sizeof size_classes / sizeof size_classes[0]))

typedef struct Page {
    char *base;
    uint32_t size, nblocks, nfree;
    uint8_t kind;      /* K_SCAN, K_ATOMIC, K_ENTRIES or K_SARR */
    uint32_t inv;      /* ceil(2^32 / size): offset / size as a multiply (exact for offsets < 64 KB) */
    uint32_t cursor;   /* word (64 bits) where the free-block search starts */
    uint32_t nwords;
    struct Page *next_avail; /* list of pages with free space */
    bool in_avail;
    uint16_t prot;     /* incremental marking: the grains (PAGE_SIZE / grain_size each) that are write-protected */
    bool in_young;     /* in young_pages: blocks were allocated here since the last collection */
    uint16_t hot;      /* generational mode: grains protected at the last minor collection because they were written */
    /* generational mode: retired — mostly old after a minor collection, not allocated from until the next major one;
     * rotation == the number of the minor collection that found it allocated from and mostly free: in the
     * allocation rotation, left writable for the next cycle */
    bool retired;
    size_t rotation;
    uint32_t gbase;    /* __destruct classification: the index of its first garbage block */
    uint64_t alloc_bits[PAGE_SIZE / 16 / 64];
    uint64_t mark_bits[PAGE_SIZE / 16 / 64];
} Page;

/* aligned: the block has whole OS pages to itself (it can be write-protected); prot: it is write-protected */
/* aligned: the block has whole OS pages to itself, so it can be write-protected (incremental marking), grain by
 * grain; gprot: a bit per grain of the block, set while the grain is protected (NULL: none ever was) */
/* mapped: the block is a mapping of its own (MAP_LARGE), released with munmap and grown with mremap */
typedef struct { char *start; size_t size; uint8_t kind; bool marked, aligned; uint64_t *gprot; bool mapped; } Large;

/* Linux: big blocks are mappings of their own. A new mapping and the part mremap() adds when it grows are zero pages
 * the kernel supplies on first touch, so growing an array's entry table (a scanned block, which must stay zeroed
 * past its used part) neither copies it nor writes the new capacity; and the mappings of 2 MB and more ask for
 * transparent huge pages, one page fault per 2 MB instead of per 4 KB (filling a 1M-element array: 10k faults less;
 * a page fault costs ~1 us in a VM). Not on Android: there the incremental and generational collectors crashed on
 * these mappings (arm64, 79_gc_incremental_* / 80_gc_gen_*), so it keeps malloc. */
#if defined(__linux__) && !defined(__EMSCRIPTEN__) && !defined(__ANDROID__) && !defined(PHPN_GC_NO_MMAP)
#define MAP_LARGE ((size_t)256 << 10)
#define MAP_HUGE_MIN ((size_t)2 << 20)
static void map_advise(char *p, size_t n) {
#ifdef MADV_HUGEPAGE
    if (n >= MAP_HUGE_MIN) madvise(p, n, MADV_HUGEPAGE);
#else
    (void)p; (void)n;
#endif
}
#endif

/* page address -> Page: two-level radix map over address bits 16..47 (direct indexing, no hashing) */
#define L2_BITS 16
#if UINTPTR_MAX > 0xFFFFFFFFu
#define L1_SIZE ((size_t)1 << 16)
#else
#define L1_SIZE ((size_t)1) /* 32-bit (WebAssembly): one level is enough */
#endif
static Page **page_l1[L1_SIZE];
/* address bits only: Android's allocator tags heap pointers in the top byte (arm64 TBI) */
#if UINTPTR_MAX > 0xFFFFFFFFu
#define ADDR(a) ((uint64_t)(uintptr_t)(a) & 0x00FFFFFFFFFFFFFFull)
#else
#define ADDR(a) ((uint64_t)(uintptr_t)(a))
#endif
static Page **all_pages; /* every page, for sweep */
static size_t n_pages, cap_pages;
/* block contents: scanned word by word / no pointers / PEntry[] / a small array (phpn_arr_new(): the header, scanned
 * word by word, then PHPN_ARR_SMALL entries, scanned as such, then the index, not scanned). The marking is the only
 * place where K_SARR differs from K_SCAN: elsewhere scanning the block word by word is merely conservative. */
enum { K_SCAN, K_ATOMIC, K_ENTRIES, K_SARR, N_KINDS };
static Page *avail[N_CLASSES][N_KINDS];
/* generational mode: the pages that blocks were allocated from since the last collection (only they can hold young
 * blocks, so a minor collection sweeps only them) */
static Page **young_pages;
static size_t n_young, cap_young;

static Large *larges;
static size_t n_large, cap_large;

static uintptr_t heap_lo = UINTPTR_MAX, heap_hi = 0;

typedef struct { void *p; size_t n; bool konst; /* literal constants: never an object */ } Root;
static Root *roots;
static size_t n_roots, cap_roots;

static void *stack_bottom;
#define MIN_THRESHOLD ((size_t)32 << 20)
static size_t live_bytes, peak_bytes, since_gc, threshold = MIN_THRESHOLD;
static size_t min_threshold = MIN_THRESHOLD; /* PHPN_GC_THRESHOLD */
static int gc_disabled;
static bool gc_running;
static long stress_every; /* PHPN_GC_STRESS=N: GC on every N allocations (for testing) */
static long alloc_counter;
size_t phpn_gc_runs, phpn_gc_freed_last;

/* for __destruct */
static PObj **finalizable;
static size_t n_final, cap_final;
static PObj **pending;
static size_t n_pending, cap_pending;
volatile int phpn_dtor_pending;

void *phpn_gc_stack_bottom_hint;

static void oom(size_t n) {
    fprintf(stderr, "PHP Fatal error:  Allowed memory exhausted (tried to allocate %zu bytes)\n", n);
    exit(255);
}

static void *xmalloc(size_t n) { void *p = malloc(n ? n : 1); if (!p) oom(n); return p; }
static void *xrealloc(void *p, size_t n) { p = realloc(p, n ? n : 1); if (!p) oom(n); return p; }

/* ---------------- page table ---------------- */

static void page_map_insert(Page *pg) {
    uint64_t k = ADDR(pg->base) >> 16;
    size_t hi = (size_t)(k >> L2_BITS);
    if (hi >= L1_SIZE) { fprintf(stderr, "phpn: heap address out of range\n"); exit(255); }
    if (!page_l1[hi]) {
        page_l1[hi] = calloc((size_t)1 << L2_BITS, sizeof(Page *));
        if (!page_l1[hi]) oom(((size_t)1 << L2_BITS) * sizeof(Page *));
    }
    page_l1[hi][k & (((uint64_t)1 << L2_BITS) - 1)] = pg;
    if (n_pages == cap_pages) {
        cap_pages = cap_pages ? cap_pages * 2 : 256;
        all_pages = xrealloc(all_pages, cap_pages * sizeof(Page *));
    }
    all_pages[n_pages++] = pg;
}

/* index of the block that contains address a (a inside the page) */
static inline size_t block_index(const Page *pg, uintptr_t a) {
    return (size_t)(((ADDR(a) - ADDR(pg->base)) * pg->inv) >> 32);
}

/* the page that contains address a (any address, not only page starts), or NULL */
static inline Page *page_find(uintptr_t a) {
    uint64_t k = ADDR(a) >> 16;
    size_t hi = (size_t)(k >> L2_BITS);
    if (hi >= L1_SIZE) return NULL;
    Page **l2 = page_l1[hi];
    return l2 ? l2[k & (((uint64_t)1 << L2_BITS) - 1)] : NULL;
}

/* pages are carved from 2 MB chunks (fewer, larger system allocations; less per-allocation overhead). Atomic pages
 * (string data) and scanned pages come from different chunks, so the scanned pages that incremental marking
 * write-protects are contiguous and a whole run of them is protected with one system call.
 * Linux, stop-the-world mode: the chunks are aligned to 2 MB and asked to be transparent huge pages. A big heap is then
 * one TLB entry per 2 MB instead of per 4 KB: marking walks the whole live heap and programs read it at random
 * (orm, service: ~9% less time; one page fault per chunk instead of 512). Not with incremental or generational
 * marking, which write-protects the heap in 16 KB grains (that would split the huge pages again): there only the
 * atomic chunks, which are never protected, are huge pages. */
#define CHUNK_PAGES 32
static char *chunk_next[2], *chunk_end[2];
static bool chunk_huge;      /* PHPN_GC_HUGE is not 0 (and the OS has them): atomic chunks are huge pages */
/* ... and the scanned ones too, except in the incremental modes. The generational ones write-protect them as well,
 * which splits a huge page into small ones (the kernel keeps them mapped), but the program first touches each 2 MB
 * in one page fault instead of 512 (json.php: 3700 page faults instead of 11000) */
static bool chunk_huge_scan;

static char *page_memory(int atomic) {
    if (chunk_next[atomic] == chunk_end[atomic]) {
        void *mem = NULL;
        size_t n = PAGE_SIZE * CHUNK_PAGES;
        bool huge = atomic ? chunk_huge : chunk_huge_scan;
        if (posix_memalign(&mem, huge ? n : PAGE_SIZE, n) != 0) oom(n);
#if defined(MAP_LARGE) && defined(MADV_HUGEPAGE)
        if (huge) madvise(mem, n, MADV_HUGEPAGE);
#endif
        chunk_next[atomic] = mem;
        chunk_end[atomic] = chunk_next[atomic] + n;
    }
    char *p = chunk_next[atomic];
    chunk_next[atomic] += PAGE_SIZE;
    return p;
}

static Page *new_page(int cls, int kind) {
    char *base = page_memory(kind == K_ATOMIC);
    POISON(base, PAGE_SIZE);
    Page *pg = xmalloc(sizeof(Page));
    memset(pg, 0, sizeof *pg);
    pg->base = base;
    pg->size = size_classes[cls];
    pg->nblocks = (uint32_t)(PAGE_SIZE / pg->size);
    pg->inv = (uint32_t)((((uint64_t)1 << 32) + pg->size - 1) / pg->size);
    pg->kind = (uint8_t)kind;
    pg->nwords = (pg->nblocks + 63) / 64;
    /* mark the nonexistent blocks at the end of the page as "used" */
    if (pg->nblocks % 64) pg->alloc_bits[pg->nwords - 1] = ~0ULL << (pg->nblocks % 64);
    pg->nfree = pg->nblocks;
    page_map_insert(pg);
    if ((uintptr_t)base < heap_lo) heap_lo = (uintptr_t)base;
    if ((uintptr_t)base + PAGE_SIZE > heap_hi) heap_hi = (uintptr_t)base + PAGE_SIZE;
    return pg;
}

/* ---------------- large blocks ---------------- */

static size_t large_search(uintptr_t p) {
    /* index of the last element with start <= p, + 1 */
    size_t lo = 0, hi = n_large;
    while (lo < hi) {
        size_t mid = (lo + hi) / 2;
        if ((uintptr_t)larges[mid].start <= p) lo = mid + 1; else hi = mid;
    }
    return lo;
}

/* ---- write protection (incremental marking), see "incremental marking" below ---- */
#if !defined(__EMSCRIPTEN__) && !defined(PHPN_GC_NO_INCREMENTAL)
#define INC_GC 1
#endif
/* the default mode switches to generational collection by itself where page protection is known to be cheap and
 * reliable (Linux); elsewhere the default stays stop-the-world */
#if defined(INC_GC) && defined(__linux__) && !defined(__ANDROID__)
#define GEN_AUTO 1
#endif
static size_t os_page = 4096;  /* the OS page size (protection unit) */
static bool large_align;       /* scanned large blocks get whole OS pages, so they can be write-protected */
static long prot_segments;     /* runs of write-protected memory (each may cost the kernel up to two mappings) */
static bool inc_active; /* an incremental collection is in progress */
#define GC_UNUSED __attribute__((unused)) /* used by the incremental mode only (not built for WebAssembly) */
static GC_UNUSED bool inc_mode;   /* PHPN_GC=incremental */
static GC_UNUSED bool inc_ok = true; /* page protection works here */
static GC_UNUSED size_t inc_early = 4; /* PHPN_GC_EARLY */
/* generational mode (PHPN_GC=generational, see "generational collection" below): minor collections of the blocks
 * allocated since the last collection, major ones (stop-the-world or incremental) of the whole heap */
static GC_UNUSED bool gen_mode;
#ifdef INC_GC
static inline bool gen_on(void) { return gen_mode && inc_ok; }
#else
static inline bool gen_on(void) { return false; }
#endif
static GC_UNUSED size_t nursery_bytes = (size_t)4 << 20; /* PHPN_GC_NURSERY: allocation between two minor collections */
static GC_UNUSED size_t major_base, major_at; /* the heap after the last major collection; the heap that starts the next */
static GC_UNUSED size_t n_minor, n_major, promoted_bytes;
static GC_UNUSED bool minors_off; /* the minor collections did not pay off: none until the next major collection */
static GC_UNUSED int slow_minors;  /* minor collections in a row that cost more per byte freed than a major one */
static GC_UNUSED bool gen_adapt = true; /* PHPN_GC_ADAPT=0: minor collections even when they do not pay off */
/* the default mode ("auto"): stop-the-world, generational while minor collections pay off (see gen_auto_enter()) */
static GC_UNUSED bool gen_auto;
static GC_UNUSED bool auto_blocked; /* the minor collections did not pay off: see gen_auto_enter() */
static GC_UNUSED unsigned auto_wait, auto_strikes, auto_majors; /* see gen_auto_leave() */
static GC_UNUSED size_t n_auto_promo;
static GC_UNUSED size_t n_auto_on, n_auto_off, auto_fulls;
/* see promote_young(): the nurseries promoted whole before the next minor collection, how many to promote after the
 * next one that keeps most of its nursery, and how many were */
static GC_UNUSED unsigned bulk_left, bulk_k;
static GC_UNUSED size_t n_bulk;
static void protect_pass(bool reset);
/* phpn.json "gc": "incremental" | "stw" — set by the generated program before main(); PHPN_GC overrides it */
const char *phpn_gc_default_mode;
static bool sparse_first; /* incremental mode: emptier pages are allocated from first, and left writable */
/* scanned large blocks freed during an incremental collection: the mark stack may still hold ranges inside them,
 * so they are only released when the collection ends */
static Large *deferred;
static size_t n_deferred, cap_deferred;

static bool os_protect(void *p, size_t n, bool ro) {
#if defined(_WIN32)
    DWORD old;
    return VirtualProtect(p, n, ro ? PAGE_READONLY : PAGE_READWRITE, &old) != 0;
#elif defined(INC_GC)
    /* without the pointer tag (Android arm64 heap pointers): system calls take plain addresses */
    return mprotect((void *)(uintptr_t)ADDR(p), n, ro ? PROT_READ : PROT_READ | PROT_WRITE) == 0;
#else
    (void)p; (void)n; (void)ro;
    return false;
#endif
}

static size_t grain_size = 16384;   /* the unit of write protection: PAGE_SIZE / grain_size grains per page */
static unsigned grain_shift = 14;

static inline size_t lg_count(const Large *l) { return (l->size + grain_size - 1) >> grain_shift; }
static inline bool lg_ro(const Large *l, size_t g) {
    return l->gprot && g < lg_count(l) && ((l->gprot[g >> 6] >> (g & 63)) & 1);
}

static void large_release(Large *l) {
    if (l->gprot) {
        size_t n = lg_count(l);
        long runs = 0;
        for (size_t g = 0; g < n; g++) runs += lg_ro(l, g) && !(g && lg_ro(l, g - 1));
        if (runs) { os_protect(l->start, l->size, false); prot_segments -= runs; }
        free(l->gprot);
        l->gprot = NULL;
    }
#ifdef _WIN32
    if (l->aligned) { _aligned_free(l->start); return; }
#endif
#ifdef MAP_LARGE
    if (l->mapped) { munmap(l->start, l->size); return; }
#endif
    free(l->start);
}

static void *large_alloc(size_t n, int kind) {
    char *p;
    bool aligned = false, mapped = false;
#ifdef MAP_LARGE
    if (n >= MAP_LARGE) {
        /* whole OS pages of its own: it can be write-protected as well (incremental and generational marking) */
        n = (n + os_page - 1) & ~(os_page - 1);
        void *m = mmap(NULL, n, PROT_READ | PROT_WRITE, MAP_PRIVATE | MAP_ANONYMOUS, -1, 0);
        if (m == MAP_FAILED) oom(n);
        p = m;
        map_advise(p, n);
        mapped = true;
        aligned = kind != K_ATOMIC;
    } else
#endif
    if (large_align && kind != K_ATOMIC) {
        n = (n + os_page - 1) & ~(os_page - 1);
        void *mem = NULL;
        if (posix_memalign(&mem, os_page, n) != 0) oom(n);
        p = mem;
        memset(p, 0, n);
        aligned = true;
    } else {
        p = kind == K_ATOMIC ? malloc(n) : calloc(1, n);
    }
    if (!p) oom(n);
    if (n_large == cap_large) {
        cap_large = cap_large ? cap_large * 2 : 64;
        larges = xrealloc(larges, cap_large * sizeof(Large));
    }
    size_t i = large_search((uintptr_t)p);
    memmove(&larges[i + 1], &larges[i], (n_large - i) * sizeof(Large));
    larges[i] = (Large){p, n, (uint8_t)kind, false, aligned, NULL, mapped};
    n_large++;
    if ((uintptr_t)p < heap_lo) heap_lo = (uintptr_t)p;
    if ((uintptr_t)p + n > heap_hi) heap_hi = (uintptr_t)p + n;
    return p;
}

static Large *large_find(uintptr_t p) {
    size_t i = large_search(p);
    if (i == 0) return NULL;
    Large *l = &larges[i - 1];
    return p < (uintptr_t)l->start + l->size ? l : NULL;
}

/* ---------------- allocation ---------------- */

static int8_t class_lut[MAX_SMALL / 16 + 1];
static bool lut_ready;

static void init_class_lut(void) {
    for (size_t k = 0; k <= MAX_SMALL / 16; k++) {
        size_t n = k * 16;
        int c = 0;
        while (c < N_CLASSES && size_classes[c] < n) c++;
        class_lut[k] = (int8_t)c;
    }
    lut_ready = true;
}

static inline int class_of(size_t n) {
    return n > MAX_SMALL ? -1 : class_lut[(n + 15) >> 4];
}

/* since_gc passing next_poll calls collect_slow(): the threshold, or during an incremental collection the next step */
static size_t next_poll = MIN_THRESHOLD;
static void collect_slow(void);

static inline void maybe_collect(size_t n) {
    since_gc += n;
    if (__builtin_expect(since_gc > next_poll || stress_every, 0)) collect_slow();
}

/* A run of consecutive free blocks taken from one bitmap word at once (their bits set together); later
 * allocations of that class and kind are handed out from it with a pointer bump. Blocks of a run not handed
 * out yet when the GC runs are unmarked, so the sweep frees them; the runs are dropped there. */
typedef struct { char *next, *end; } Run;
static Run runs[N_CLASSES][N_KINDS];

static inline void *hand_out(void *p, size_t size, size_t need, int kind) {
    UNPOISON(p, size);
    if (kind != K_ATOMIC) memset(p, 0, size); /* so stale pointers don't look "live" */
    POISON((char *)p + need, size - need);    /* ASan: writing past the requested size is reported */
    return p;
}

/* memory_limit (ini_set('memory_limit', ...)): SIZE_MAX when there is none. Checked only where the heap takes new
 * memory (the slow path below and the growth of a large block), so a program without a limit pays one compare
 * there. Past the limit a full collection runs first: what is left over the limit is PHP's fatal error. */
size_t phpn_mem_limit = SIZE_MAX;

static __attribute__((noinline, cold)) void mem_limit_hit(size_t need) {
    if (gc_running) return;
    if (need > phpn_mem_limit) goto fatal; /* no collection makes room for it */
    phpn_gc_collect();
    if (live_bytes + need <= phpn_mem_limit) return;
fatal:;
    size_t lim = phpn_mem_limit;
    phpn_mem_limit = SIZE_MAX; /* as PHP's heap overflow state: the shutdown code may allocate */
    phpn_fatal_oom = true;
    phpn_fatal("Allowed memory size of %zu bytes exhausted (tried to allocate %zu bytes)", lim, need);
}

/* memory the runtime takes outside the GC heap (malloc'd scratch buffers): counted against memory_limit as well */
void phpn_mem_check(size_t extra) {
    if (live_bytes + extra > phpn_mem_limit) mem_limit_hit(extra);
}

/* ini_set('memory_limit'): false (the limit stays) if the program uses more already */
bool phpn_gc_set_limit(size_t lim) {
    if (lim < live_bytes) phpn_gc_collect();
    if (lim < live_bytes) return false;
    phpn_mem_limit = lim;
    return true;
}

static __attribute__((noinline)) void *gc_alloc_slow(size_t need, int kind, int cls) {
    void *p;
    if (__builtin_expect(live_bytes + need > phpn_mem_limit, 0)) mem_limit_hit(need);
    if (cls < 0) {
        p = large_alloc(need, kind);
        live_bytes += large_find((uintptr_t)p)->size;
    } else {
        Page *pg = avail[cls][kind];
        while (pg && (pg->nfree == 0 || pg->retired)) { pg->in_avail = false; pg = pg->next_avail; }
        if (!pg) { pg = new_page(cls, kind); pg->in_avail = true; pg->next_avail = NULL; }
        avail[cls][kind] = pg;
        if (!pg->in_young) {
            if (n_young == cap_young) { cap_young = cap_young ? cap_young * 2 : 256; young_pages = xrealloc(young_pages, cap_young * sizeof(Page *)); }
            young_pages[n_young++] = pg;
            pg->in_young = true;
        }
        uint32_t w = pg->cursor;
        while (pg->alloc_bits[w] == ~0ULL) w++;
        pg->cursor = w;
        uint64_t free_bits = ~pg->alloc_bits[w];
        uint32_t bit = (uint32_t)__builtin_ctzll(free_bits);
        uint64_t above = free_bits >> bit; /* bit 0 set */
        uint32_t len = ~above ? (uint32_t)__builtin_ctzll(~above) : 64 - bit; /* free blocks in a row from bit */
        uint64_t mask = len == 64 ? ~0ULL : ((1ULL << len) - 1) << bit;
        pg->alloc_bits[w] |= mask;
        pg->nfree -= len;
        live_bytes += (size_t)len * pg->size;
        p = pg->base + ((size_t)w * 64 + bit) * pg->size;
        Run *r = &runs[cls][kind];
        r->next = (char *)p + pg->size;
        r->end = (char *)p + (size_t)len * pg->size;
        p = hand_out(p, pg->size, need, kind);
    }
    if (live_bytes > peak_bytes) peak_bytes = live_bytes;
    return p;
}

static inline void *gc_alloc_x(size_t need, int kind) {
    if (__builtin_expect(!lut_ready, 0)) init_class_lut();
    maybe_collect(need);
    int cls = class_of(need);
    if (cls >= 0) {
        Run *r = &runs[cls][kind];
        if (r->next < r->end) {
            void *p = r->next;
            r->next += size_classes[cls];
            return hand_out(p, size_classes[cls], need, kind);
        }
    }
    return gc_alloc_slow(need, kind, cls);
}

static inline void *gc_alloc(size_t n, int kind) { return gc_alloc_x(n + SLACK, kind); }

void *phpn_alloc(size_t n) { return gc_alloc(n, K_SCAN); }
void *phpn_alloc_atomic(size_t n) { return gc_alloc(n, K_ATOMIC); }
/* PEntry tables: the GC reads only the key/value payloads whose type can hold a pointer */
void *phpn_alloc_entries(size_t n) { return gc_alloc(n, K_ENTRIES); }
void *phpn_alloc_small_arr(size_t n) { return gc_alloc(n, K_SARR); }
/* strings end with a NUL byte that is not part of the data, so a pointer just past the data is still inside the
 * block: no SLACK needed */
void *phpn_alloc_string(size_t n) { return gc_alloc_x(n, K_ATOMIC); }

static size_t block_size(void *p, int *kind) {
    uintptr_t a = (uintptr_t)p;
    Page *pg = page_find(a);
    if (pg) { *kind = pg->kind; return pg->size; }
    Large *l = large_find(a);
    if (l) { *kind = l->kind; return l->size; }
    return 0;
}

void phpn_free(void *p) {
    if (!p) return;
    uintptr_t a = (uintptr_t)p;
    Page *pg = page_find(a);
    if (pg) {
        size_t idx = block_index(pg, a);
        uint64_t bit = 1ULL << (idx & 63);
        if (!(pg->alloc_bits[idx >> 6] & bit)) return;
        pg->alloc_bits[idx >> 6] &= ~bit;
        pg->mark_bits[idx >> 6] &= ~bit; /* generational mode: an old block's slot, reused, starts young */
        if ((idx >> 6) < pg->cursor) pg->cursor = (uint32_t)(idx >> 6);
        pg->nfree++;
        live_bytes -= pg->size;
        since_gc = since_gc > pg->size ? since_gc - pg->size : 0; /* freed at once: not garbage for the next collection */
        POISON(pg->base + idx * pg->size, pg->size);
        int cls = class_of(pg->size);
        if (!pg->in_avail) { pg->in_avail = true; pg->next_avail = avail[cls][pg->kind]; avail[cls][pg->kind] = pg; }
        return;
    }
    size_t i = large_search(a);
    if (i == 0) return;
    Large *l = &larges[i - 1];
    if ((uintptr_t)l->start != a) return;
    live_bytes -= l->size;
    since_gc = since_gc > l->size ? since_gc - l->size : 0;
    if (inc_active && l->kind != K_ATOMIC) {
        if (n_deferred == cap_deferred) { cap_deferred = cap_deferred ? cap_deferred * 2 : 16; deferred = xrealloc(deferred, cap_deferred * sizeof(Large)); }
        deferred[n_deferred++] = *l;
    } else {
        large_release(l);
    }
    memmove(l, l + 1, (n_large - i) * sizeof(Large));
    n_large--;
}

void *phpn_realloc(void *p, size_t n) {
    if (!p) return phpn_alloc(n);
    int kind = K_SCAN;
    size_t old = block_size(p, &kind);
    if (old && n + SLACK <= old) return p;
    /* large block -> large block: libc realloc (often mremap, no copy) */
    Large *l = large_find((uintptr_t)p);
    /* not for blocks with whole OS pages (libc realloc keeps no alignment; mremap does), nor for scanned blocks
     * during an incremental collection (the old block must stay until it ends): those take the copying path below */
    if (l && (uintptr_t)l->start == (uintptr_t)p && class_of(n + SLACK) < 0 && (!l->aligned || l->mapped) &&
        !(inc_active && l->kind != K_ATOMIC)) {
        size_t need = n + SLACK;
        if (__builtin_expect(need > l->size && live_bytes + (need - l->size) > phpn_mem_limit, 0)) mem_limit_hit(need - l->size);
        maybe_collect(need > l->size ? need - l->size : 0);
        l = large_find((uintptr_t)p); /* the GC may have changed the table */
        if (inc_active && l->kind != K_ATOMIC) goto copy; /* an incremental collection has just started */
        int at = l->kind;
        bool was_marked = l->marked; /* generational mode: an old block stays old (its holders may not be written) */
        size_t oldsz = l->size;
        bool mapped = l->mapped;
#ifdef MAP_LARGE
        if (!mapped && need >= MAP_LARGE) goto copy; /* becomes a mapping of its own */
#endif
        if (l->gprot) {
            /* generational mode: the block moves writable (an old one is rescanned whole at the next minor
             * collection, as a block never protected) */
            size_t ng = lg_count(l);
            long runs = 0;
            for (size_t g = 0; g < ng; g++) runs += lg_ro(l, g) && !(g && lg_ro(l, g - 1));
            if (runs) { os_protect(l->start, l->size, false); prot_segments -= runs; }
            free(l->gprot);
            l->gprot = NULL;
        }
        size_t i = (size_t)(l - larges);
        memmove(&larges[i], &larges[i + 1], (n_large - i - 1) * sizeof(Large));
        n_large--;
        char *q;
#ifdef MAP_LARGE
        if (mapped) {
            need = (need + os_page - 1) & ~(os_page - 1);
            void *m = mremap(p, oldsz, need, MREMAP_MAYMOVE); /* the added pages are zero pages */
            if (m == MAP_FAILED) oom(need);
            q = m;
            if (need >= MAP_HUGE_MIN && oldsz < MAP_HUGE_MIN) map_advise(q, need);
        } else
#endif
        {
            q = realloc(p, need);
            if (!q) oom(need);
            if (at != K_ATOMIC && need > oldsz) memset(q + oldsz, 0, need - oldsz);
        }
        size_t k = large_search((uintptr_t)q);
        memmove(&larges[k + 1], &larges[k], (n_large - k) * sizeof(Large));
        larges[k] = (Large){q, need, (uint8_t)at, was_marked, mapped && at != K_ATOMIC, NULL, mapped};
        n_large++;
        live_bytes += need - oldsz;
        if ((uintptr_t)q < heap_lo) heap_lo = (uintptr_t)q;
        if ((uintptr_t)q + need > heap_hi) heap_hi = (uintptr_t)q + need;
        return q;
    }
copy:;
    void *q = gc_alloc(n, kind);
    UNPOISON(p, old);
    memcpy(q, p, old ? (old < n ? old : n) : n); /* the whole old block: string blocks have no SLACK */
    phpn_free(p);
    return q;
}

/* ---------------- roots ---------------- */

void phpn_gc_add_root(void *p, size_t n) {
    if (n_roots == cap_roots) {
        cap_roots = cap_roots ? cap_roots * 2 : 256;
        roots = xrealloc(roots, cap_roots * sizeof(Root));
    }
    roots[n_roots++] = (Root){p, n, false};
}

void phpn_gc_add_const_root(void *p, size_t n) {
    phpn_gc_add_root(p, n);
    roots[n_roots - 1].konst = true;
}


/* ---------------- mark ---------------- */

typedef struct { char *p; size_t n; } Range; /* n | ENTRIES_FLAG: a PEntry table */
/* an incremental step is marking: a large block it marks is write-protected before it is scanned, so it is not
 * scanned whole again in the final pause */
static bool inc_stepping;
static void protect_large(Large *l);
#define ENTRIES_FLAG ((size_t)1 << (sizeof(size_t) * 8 - 1))
/* a mark stack: the collecting thread's, and one per marking helper thread */
typedef struct { Range *s; size_t n, cap; } MStack;
static MStack main_ms;

static __attribute__((noinline)) void grow_ms(MStack *ms) {
    ms->cap = ms->cap ? ms->cap * 2 : 4096;
    ms->s = xrealloc(ms->s, ms->cap * sizeof(Range));
}

static inline void push_range(MStack *ms, char *p, size_t n) {
    if (__builtin_expect(ms->n == ms->cap, 0)) grow_ms(ms);
    ms->s[ms->n++] = (Range){p, n};
}

/* a small block of a page of this kind, to be scanned. A small array's entries are scanned as entries (only typed
 * payloads: the type words, hashes and integers in them are no pointers to look up; json.php spent 3% of its time
 * in large_find() on such words), its index not at all; its header word by word (e and idx point to blocks of their own once it outgrew its block) */
static inline void push_block(MStack *ms, char *p, size_t size, int kind) {
    if (kind == K_SARR) {
        push_range(ms, p, sizeof(PArr));
        push_range(ms, p + sizeof(PArr), (PHPN_ARR_SMALL * sizeof(PEntry)) | ENTRIES_FLAG);
        return;
    }
    push_range(ms, p, kind == K_ENTRIES ? size | ENTRIES_FLAG : size);
}

/* w — a possible pointer: mark it if it is one of our blocks. par: other threads mark at the same time, so the
 * mark bit is set with an atomic read-modify-write and only the thread that set it scans the block */
NO_ASAN static inline __attribute__((always_inline)) void mark_word_x(MStack *ms, uintptr_t w, bool par) {
    if (w < heap_lo || w >= heap_hi) return;
    Page *pg = page_find(w);
    if (pg) {
        size_t idx = block_index(pg, w);
        if (idx >= pg->nblocks) return;
        uint64_t bit = 1ULL << (idx & 63);
        uint64_t *mw = &pg->mark_bits[idx >> 6];
        if (!(pg->alloc_bits[idx >> 6] & bit)) return;
        if (par) {
            if (__atomic_load_n(mw, __ATOMIC_RELAXED) & bit) return;
            if (__atomic_fetch_or(mw, bit, __ATOMIC_RELAXED) & bit) return;
        } else {
            if (*mw & bit) return;
            *mw |= bit;
        }
        if (pg->kind != K_ATOMIC) push_block(ms, pg->base + idx * pg->size, pg->size, pg->kind);
        return;
    }
    Large *l = large_find(w);
    if (!l) return;
    if (par) {
        if (__atomic_load_n(&l->marked, __ATOMIC_RELAXED) || __atomic_exchange_n(&l->marked, true, __ATOMIC_RELAXED)) return;
    } else {
        if (l->marked) return;
        l->marked = true;
    }
    if (l->kind != K_ATOMIC) {
        if (__builtin_expect(inc_stepping, 0) && l->aligned) protect_large(l); /* see "incremental marking" */
        push_range(ms, l->start, l->kind == K_ENTRIES ? l->size | ENTRIES_FLAG : l->size);
    }
}

NO_ASAN static inline __attribute__((always_inline)) void scan_range_x(MStack *ms, char *p, size_t n, bool par) {
    uintptr_t a = ((uintptr_t)p + 7) & ~(uintptr_t)7;
    uintptr_t end = (uintptr_t)p + n;
    for (; a + sizeof(uintptr_t) <= end; a += sizeof(uintptr_t)) mark_word_x(ms, *(uintptr_t *)a, par);
}

/* a PEntry table: only payloads of keys/values whose type holds a pointer (not the type words or the hashes) */
NO_ASAN static inline __attribute__((always_inline)) void scan_entries_x(MStack *ms, char *p, size_t n, bool par) {
    PEntry *e = (PEntry *)p, *end = e + n / sizeof(PEntry);
    for (; e < end; e++) {
        if (e->key.t == T_STRING) mark_word_x(ms, (uintptr_t)e->key.s, par);
        if (e->val.t >= T_STRING) mark_word_x(ms, (uintptr_t)e->val.p, par);
    }
}

NO_ASAN static void mark_word(uintptr_t w) { mark_word_x(&main_ms, w, false); }
NO_ASAN static void scan_range(char *p, size_t n) { scan_range_x(&main_ms, p, n, false); }

/* big blocks (large arrays) are scanned in pieces, so the rest can go to another marking thread meanwhile;
 * the pieces of an entry table are whole entries */
#define SPLIT_WORDS ((size_t)32768)
#define SPLIT_ENTRIES ((size_t)sizeof(PEntry) * 1024)

static inline void maybe_share(MStack *ms);

/* Blocks taken off the mark stack wait in a small FIFO, prefetched, before they are scanned: by the time a block
 * is scanned its first cache line is usually loaded (marking is bound by memory latency, not by instructions). */
#ifndef PREFETCH_Q
#define PREFETCH_Q 8
#endif
NO_ASAN static inline __attribute__((always_inline)) size_t drain_x(MStack *ms, bool par, size_t budget) {
    Range q[PREFETCH_Q];
    unsigned qh = 0, qn = 0, steps = 0;
    size_t work = 0; /* bytes scanned: an incremental step stops taking blocks once it has done its budget */
    for (;;) {
        while (qn < PREFETCH_Q && ms->n && work < budget) {
            Range r = ms->s[--ms->n];
            size_t len = r.n & ~ENTRIES_FLAG, piece = (r.n & ENTRIES_FLAG) ? SPLIT_ENTRIES : SPLIT_WORDS;
            if (len > piece) { /* up to 64 pieces go on the stack (where other threads can take them), the rest too */
                size_t fl = r.n & ENTRIES_FLAG;
                char *p = r.p + piece; /* pieces start at multiples of the piece size: whole entries */
                size_t rest = len - piece;
                for (int k = 0; rest > piece && k < 63; k++) { push_range(ms, p, piece | fl); p += piece; rest -= piece; }
                push_range(ms, p, rest | fl);
                r.n = piece | fl;
            }
            __builtin_prefetch(r.p);
            work += r.n & ~ENTRIES_FLAG;
            q[(qh + qn++) % PREFETCH_Q] = r;
        }
        if (!qn) break;
        Range r = q[qh];
        qh = (qh + 1) % PREFETCH_Q;
        qn--;
        if (r.n & ENTRIES_FLAG) scan_entries_x(ms, r.p, r.n & ~ENTRIES_FLAG, par);
        else scan_range_x(ms, r.p, r.n, par);
        if (par && (++steps & 15) == 0) maybe_share(ms);
    }
    return work;
}

NO_ASAN static void drain_serial(void) { drain_x(&main_ms, false, SIZE_MAX); }
NO_ASAN static GC_UNUSED size_t drain_budget(size_t budget) { return drain_x(&main_ms, false, budget); }

/* ---------------- parallel marking ----------------
 * Native builds: when the heap is big, the transitive marking from the roots (the bulk of a pause) is shared with
 * helper threads. Each thread has its own mark stack; a thread with spare work moves half of it to a shared pool
 * when another thread is idle, idle threads take work from the pool, and marking ends when every thread is idle
 * with the pool empty. Mark bits are then set atomically. Nothing else runs meanwhile (the program is stopped in
 * the collection); the page map, the large-block table and the allocation bits are only read.
 * PHPN_GC_THREADS=N: N marking threads in all (1: no helpers). WebAssembly marks with one thread. */
#if !defined(__EMSCRIPTEN__) && !defined(PHPN_GC_SERIAL)
#define PAR_MARK 1
#include <pthread.h>
#ifndef _WIN32
#include <unistd.h>
#endif
#define MAX_HELPERS 7
#define PAR_MIN_HEAP ((size_t)8 << 20) /* smaller heaps: one thread (waking the helpers would cost more than it saves) */
static pthread_mutex_t pool_mu = PTHREAD_MUTEX_INITIALIZER;
static pthread_cond_t pool_cv = PTHREAD_COND_INITIALIZER;  /* work in the pool, or the round is done */
static pthread_cond_t start_cv = PTHREAD_COND_INITIALIZER; /* a new marking round for the helpers */
static MStack pool;
static size_t pool_avail; /* pool.n, for reading without the lock */
static int n_helpers = -1, n_workers, n_idle; /* n_workers: the threads in the current round */
static int round_cap; /* helpers allowed to join the current round (the CPUs not busy elsewhere) */
static unsigned round_no;
static bool round_done, par_this_gc;

static void take_from_pool(MStack *ms) {
    size_t k = pool.n / (size_t)n_workers;
    if (k < 1) k = 1;
    if (k > 256) k = 256;
    while (ms->cap < ms->n + k) grow_ms(ms);
    memcpy(ms->s + ms->n, pool.s + pool.n - k, k * sizeof(Range));
    ms->n += k;
    pool.n -= k;
    __atomic_store_n(&pool_avail, pool.n, __ATOMIC_RELAXED);
}

/* one thread's part of marking round r: returns when every thread is idle and the pool is empty (a thread that
 * wakes up only after that, even during a later round, leaves) */
NO_ASAN static void par_work(MStack *ms, unsigned r) {
    for (;;) {
        drain_x(ms, true, SIZE_MAX);
        pthread_mutex_lock(&pool_mu);
        for (;;) {
            if (pool.n) { take_from_pool(ms); break; }
            if (++n_idle == n_workers) {
                round_done = true;
                pthread_cond_broadcast(&pool_cv);
                pthread_mutex_unlock(&pool_mu);
                return;
            }
            do pthread_cond_wait(&pool_cv, &pool_mu); while (round_no == r && !round_done && !pool.n);
            if (round_no != r || round_done) { pthread_mutex_unlock(&pool_mu); return; }
            n_idle--;
        }
        pthread_mutex_unlock(&pool_mu);
    }
}

/* a thread with more than a little work moves half of it (the oldest entries, usually the biggest subgraphs) to
 * the pool while some thread waits for work */
static inline void maybe_share(MStack *ms) {
    if (ms->n < 2 || __atomic_load_n(&n_idle, __ATOMIC_RELAXED) == 0 || __atomic_load_n(&pool_avail, __ATOMIC_RELAXED) != 0) return;
    pthread_mutex_lock(&pool_mu);
    size_t k = ms->n / 2;
    while (pool.cap < pool.n + k) grow_ms(&pool);
    memcpy(pool.s + pool.n, ms->s, k * sizeof(Range));
    memmove(ms->s, ms->s + k, (ms->n - k) * sizeof(Range));
    ms->n -= k;
    pool.n += k;
    __atomic_store_n(&pool_avail, pool.n, __ATOMIC_RELAXED);
    pthread_cond_broadcast(&pool_cv);
    pthread_mutex_unlock(&pool_mu);
}

/* A helper joins the current round when it gets to run; one that comes too late (the round is over) waits for the
 * next one. The collecting thread never waits for a helper: on a busy machine a woken thread may only get a CPU
 * milliseconds later. */
static void *helper_main(void *arg) {
    (void)arg;
    MStack ms = {0};
    unsigned seen = 0;
    pthread_mutex_lock(&pool_mu);
    for (;;) {
        while (round_no == seen) pthread_cond_wait(&start_cv, &pool_mu);
        seen = round_no;
        if (round_done || n_workers > round_cap) continue;
        n_workers++;
        pthread_mutex_unlock(&pool_mu);
        par_work(&ms, seen);
        pthread_mutex_lock(&pool_mu);
    }
    return NULL;
}

#ifndef _WIN32
/* fork(): the child has no helper threads; it starts its own when it needs them */
static void after_fork_child(void) {
    pthread_mutex_init(&pool_mu, NULL);
    pthread_cond_init(&pool_cv, NULL);
    pthread_cond_init(&start_cv, NULL);
    n_helpers = -1;
}
#endif

static int cpu_count(void) {
#ifdef _WIN32
    const char *e = getenv("NUMBER_OF_PROCESSORS"); /* set by Windows itself; no <windows.h> here */
    int n = e ? atoi(e) : 1;
    return n > 0 ? n : 1;
#else
    long n = sysconf(_SC_NPROCESSORS_ONLN);
    return n > 0 ? (int)n : 1;
#endif
}

static void start_helpers(void) {
    n_helpers = 0;
    const char *e = getenv("PHPN_GC_THREADS");
    int want = (e && *e ? atoi(e) : cpu_count()) - 1;
    if (want > MAX_HELPERS) want = MAX_HELPERS;
    if (want <= 0) return;
#ifndef _WIN32
    static bool atfork_set;
    if (!atfork_set) { atfork_set = true; pthread_atfork(NULL, NULL, after_fork_child); }
#endif
    pthread_attr_t attr;
    pthread_attr_init(&attr);
    pthread_attr_setstacksize(&attr, 256 * 1024);
    pthread_attr_setdetachstate(&attr, PTHREAD_CREATE_DETACHED);
    for (int i = 0; i < want; i++) {
        pthread_t t;
        if (pthread_create(&t, &attr, helper_main, NULL) != 0) break;
        n_helpers++;
    }
    pthread_attr_destroy(&attr);
}

static int par_cap; /* from par_decide() */

static void drain(void) {
    if (!par_this_gc || main_ms.n == 0) { drain_serial(); return; }
    pthread_mutex_lock(&pool_mu);
    round_cap = par_cap;
    n_workers = 1;
    n_idle = 0;
    round_done = false;
    unsigned r = ++round_no;
    pthread_cond_broadcast(&start_cv);
    pthread_mutex_unlock(&pool_mu);
    par_work(&main_ms, r);
}

/* The CPUs that are idle (Linux, Android: the runnable threads in /proc/loadavg, this one included), or -1
 * when unknown. On a machine that is already busy (other programs, the other workers of a phpn server) helpers only
 * slow the collection down: a helper that loses its CPU in the middle of the marking holds up the whole round
 * (measured with every CPU busy: the json benchmark spent 1.3x as long collecting with 4 threads as with one). */
static int idle_cpus(void) {
#if defined(__linux__)
    FILE *f = fopen("/proc/loadavg", "r");
    if (!f) return -1;
    double a, b, c;
    int running = 0, total = 0;
    int n = fscanf(f, "%lf %lf %lf %d/%d", &a, &b, &c, &running, &total);
    fclose(f);
    if (n != 5 || running < 1) return -1;
    /* one CPU is left spare, and a machine busy over the last minute (load >= CPUs - 1) counts as having none:
     * the runnable count is a snapshot, and with 4-6 runnable threads on 4 CPUs the helpers still made the pauses
     * of orm and json longer */
    int ncpu = cpu_count();
    if (a >= ncpu - 1 || running + 1 >= ncpu) return 0;
    return ncpu - running - 1;
#else
    return -1;
#endif
}

/* PHPN_GC_THREADS given explicitly (N >= 2): helpers for every collection, even small heaps, busy machines and
 * PHPN_GC_STRESS (for testing the parallel marking) */
static void par_decide(void) {
    const char *e = getenv("PHPN_GC_THREADS"); /* read each time: a program (a test) may set it with putenv() */
    bool forced = e && atoi(e) >= 2;
    par_this_gc = false;
    if (!forced && (live_bytes < PAR_MIN_HEAP || stress_every)) return;
    int idle = forced ? -1 : idle_cpus();
    /* no idle CPU: one thread. The helpers are started only once they can help: a program with threads pays for
     * them elsewhere too (malloc and stdio take locks) */
    if (idle == 0) return;
    if (n_helpers < 0) start_helpers();
    par_cap = idle >= 0 && idle < n_helpers ? idle : n_helpers;
    par_this_gc = par_cap > 0;
}
#else
static inline void maybe_share(MStack *ms) { (void)ms; }
static void drain(void) { drain_serial(); }
#endif

static bool is_marked(void *p) {
    uintptr_t a = (uintptr_t)p;
    Page *pg = page_find(a);
    if (pg) {
        size_t idx = block_index(pg, a);
        return (pg->mark_bits[idx >> 6] >> (idx & 63)) & 1;
    }
    Large *l = large_find(a);
    return l && l->marked;
}

static bool is_marked(void *p);

NO_ASAN static void scan_between(char *lo, char *hi) {
    if (lo > hi) { char *t = lo; lo = hi; hi = t; }
    scan_range(lo, (size_t)(hi - lo));
}

/* scan_stack(): where the stack scan starts (NULL: here); a __destruct check from generated code starts at the
 * frame of that code, and then the registers hold nothing of it (see clean_top) */
static char *scan_from;

/* objects kept out of the stack scan's sight (a candidate of a __destruct check must not look referenced because the
 * checker holds it): the address with its bits flipped */
#define HIDE(p) ((uintptr_t)(p) ^ (uintptr_t)0x5A5A5A5A5A5A5A5Aull)
#define UNHIDE(h) ((PObj *)((h) ^ (uintptr_t)0x5A5A5A5A5A5A5A5Aull))

/* A __destruct check at a statement boundary (scan_from set): the generated code holds no pointer into an array's
 * entry table across statements, but its frame keeps stale ones that inlined array operations spilled (a slot an
 * assignment wrote). Such words do not keep the objects of the table alive for the decision what to destruct;
 * they are marked after it (deferred_entries), so the memory stays whatever they are. */
enum { FIN_REGULAR, FIN_EAGER, FIN_CYCLES };
static int fin_mode;          /* the kind of the collection that is running (see queue_finalizers) */
static bool defer_entries;
static uintptr_t *dent;
static size_t n_dent, cap_dent;

/* the objects destructed by the running __destruct pass (hidden): the frames above it do not reference them (the
 * classification found no reference there), so a word there is a stale copy, which the check after a destructor
 * (that finds what the object released) does not count either */
#define MAX_DONE 256
static uintptr_t done_h[MAX_DONE];
static size_t n_done;

/* A check from generated code that tells what its frame holds alive (phpn_run_dtors_live()): the part of the stack
 * [amb_lo, amb_hi) is that function's frame (and the runtime's frames between it and its PHP caller, when the
 * runtime called it). Its other words are stale copies: Values are passed by reference to a copy and returned through
 * memory on Windows x64 and WebAssembly (the caller's frame keeps them), WebAssembly's -O0 code keeps its
 * temporaries in the frame, and the spill slots of --spill-pointers keep a pointer after it died. There a word
 * that points to a candidate or to a block the program dropped (ign_*) is not counted for the decision; what the
 * frame holds alive comes from the live words (live_w) the generated code passed. As above, such words are marked
 * after the decision. */
static char *amb_lo, *amb_hi;
static bool amb_exact; /* [amb_lo, amb_hi) is exactly the frame of the function (or of the main scope): only the
                        * live words count */
/* Windows x64, System V x86-64 and AArch64 (ELF and Mach-O): the words of [amb_lo, amb_hi) where the function saved
 * its caller's callee-saved registers (live for the caller, see frame_top_above()) */
#define MAX_KEEP 32
static uintptr_t keep_a[MAX_KEEP], keep_new[MAX_KEEP]; /* keep_new: what frame_top_above() found */
static int n_keep, n_keep_new;
static inline bool amb_at(uintptr_t a) {
    if (a < (uintptr_t)amb_lo || a >= (uintptr_t)amb_hi) return false;
    for (int i = 0; i < n_keep; i++)
        if (keep_a[i] == a) return false;
    return true;
}
static const uintptr_t *live_w;
static size_t live_n;
#define MAX_DROPPED 256
static uintptr_t drop_h[MAX_DROPPED]; /* the arrays, objects and closures dropped values led to (hidden) */
static size_t n_drop;
/* the objects with __destruct a collection found garbage held by a cycle (hidden): garbage stays garbage, so a stale
 * copy of one does not count either (until gc_collect_cycles() destructs it) */
#define MAX_HELD 256
static uintptr_t held_h[MAX_HELD];
static size_t n_held;
static void held_add(PObj *o) {
    uintptr_t h = HIDE(o);
    for (size_t i = 0; i < n_held; i++)
        if (held_h[i] == h) return;
    if (n_held == MAX_HELD) memmove(held_h, held_h + 1, (--n_held) * sizeof(uintptr_t));
    held_h[n_held++] = h;
}
#define IGN_CAP 1024
static uintptr_t ign_tab[IGN_CAP]; /* hidden block starts: candidates and drop_h */
static bool ign_on;
static inline size_t ign_slot(uintptr_t h) { return (size_t)((h >> 4) * 0x9E3779B97F4A7C15ull >> 32) & (IGN_CAP - 1); }
static void ign_put(uintptr_t h) {
    size_t i = ign_slot(h);
    while (ign_tab[i]) {
        if (ign_tab[i] == h) return;
        i = (i + 1) & (IGN_CAP - 1);
    }
    ign_tab[i] = h;
}
static bool ign_has(uintptr_t h) {
    for (size_t i = ign_slot(h); ign_tab[i]; i = (i + 1) & (IGN_CAP - 1))
        if (ign_tab[i] == h) return true;
    return false;
}

/* a stack word that a __destruct check does not count (see above); amb: it is in [amb_lo, amb_hi) */
static bool stale_word(uintptr_t w, bool amb) {
    if (w < heap_lo || w >= heap_hi) return false;
    if (amb && amb_exact) return true;
    uintptr_t start;
    Page *pg = page_find(w);
    if (pg) {
        if (pg->kind == K_ENTRIES) return true;
        size_t idx = block_index(pg, w);
        if (idx >= pg->nblocks) return false;
        start = (uintptr_t)(pg->base + idx * pg->size);
    } else {
        Large *l = large_find(w);
        if (!l) return false;
        if (l->kind == K_ENTRIES) return true;
        start = (uintptr_t)l->start;
    }
    for (size_t i = 0; i < n_done; i++)
        if (done_h[i] == HIDE(start)) return true;
    return amb && ign_on && ign_has(HIDE(start));
}

NO_ASAN static void scan_stack_between(char *lo, char *hi) {
    if (!defer_entries) { scan_between(lo, hi); return; }
    if (lo > hi) { char *t = lo; lo = hi; hi = t; }
    uintptr_t a = ((uintptr_t)lo + 7) & ~(uintptr_t)7;
    for (; a + sizeof(uintptr_t) <= (uintptr_t)hi; a += sizeof(uintptr_t)) {
        uintptr_t w = *(uintptr_t *)a;
        if (!stale_word(w, amb_at(a))) { mark_word(w); continue; }
        if (n_dent == cap_dent) { cap_dent = cap_dent ? cap_dent * 2 : 64; dent = xrealloc(dent, cap_dent * sizeof(uintptr_t)); }
        dent[n_dent++] = w;
    }
}

static void mark_deferred_entries(void) {
    for (size_t i = 0; i < n_dent; i++) mark_word(dent[i]);
    n_dent = 0;
    drain();
}

/* current stack + the chain of callers that resumed generators */
extern char *phpn_main_sp, *phpn_main_top;
/* where the scan of the main stack ends: a __destruct check (lo: where it starts) does not scan main()'s frame and
 * its callers' (the program's startup: no PHP value lives there, only stale words of what ran before main()) */
static char *main_stack_end(char *lo) {
    char *b = (char *)stack_bottom;
    return lo && phpn_main_top && phpn_main_top > lo && phpn_main_top < b ? phpn_main_top : b;
}

NO_ASAN __attribute__((noinline)) static void scan_stack(void) {
    volatile char here;
    char *lo = scan_from ? scan_from : (char *)&here;
    defer_entries = scan_from && (fin_mode == FIN_EAGER || amb_lo);
    if (scan_from)
        for (size_t i = 0; i < live_n; i++) mark_word(live_w[i]);
    PGen *g = phpn_cur_gen;
    char *end = main_stack_end(scan_from && fin_mode == FIN_EAGER ? lo : NULL);
    if (!g) scan_stack_between(lo, end);
    else {
        scan_stack_between(lo, g->stack_top);
        for (; g; g = g->caller_gen)
            scan_stack_between((char *)g->caller_sp, g->caller_gen ? g->caller_gen->stack_top : end);
    }
    defer_entries = false;
}

#if defined(__EMSCRIPTEN__) && !defined(PHPN_WEB_JSPI)
/* ASYNCIFY: the wasm locals a stopped side of a generator or fiber switch keeps in its own buffer */
static void scan_saved_locals(void *ctx) {
    extern const int phpn_web_spilled __attribute__((weak));
    char *lo, *hi;
    if (!&phpn_web_spilled && phpn_web_ctx_saved(ctx, &lo, &hi)) scan_between(lo, hi);
}
#endif

/* the memory a suspended generator or fiber keeps its frames in: f(lo, hi) for each region */
static void gen_regions(PGen *g, void (*f)(char *lo, char *hi)) {
    if (g->susp_gen) {
        /* a Fiber suspended inside a generator that runs in it: from that generator's stack down the chain of the
           generators that resumed each other, to the fiber's own stack */
        PGen *x = g->susp_gen;
        f((char *)g->sp, x->stack_top);
        for (; x && x != g; x = x->caller_gen)
            f((char *)x->caller_sp, x->caller_gen ? x->caller_gen->stack_top : g->stack_top);
    } else
        f((char *)g->sp, g->stack_top);
#if defined(__EMSCRIPTEN__) && !defined(PHPN_WEB_JSPI)
    /* its wasm locals (ASYNCIFY), as its stack: only while it is reachable */
    extern const int phpn_web_spilled __attribute__((weak));
    char *lo, *hi;
    if (!&phpn_web_spilled && phpn_web_ctx_saved(g->fiber, &lo, &hi)) f(lo, hi);
#endif
}

static void scan_region(char *lo, char *hi) { scan_between(lo, hi); }

/* the stacks of live suspended generators that are marked and not scanned yet — until a fixed point */
static void scan_marked_gens(void) {
    bool changed = true;
    while (changed) {
        changed = false;
        for (size_t i = 0; i < phpn_n_gens; i++) {
            PGen *g = phpn_gens[i];
            /* a stackless generator's frame (sp..stack_top) is scanned while it runs too: it is not on a stack */
            bool live = g->state == 1 /* SUSPENDED */ || (g->state == 2 /* RUNNING */ && g->step);
            if (g->scanned || !live || !is_marked(g)) continue;
            g->scanned = true;
            gen_regions(g, scan_region);
            drain();
            changed = true;
        }
    }
}

/* scan the stacks of live suspended generators (sitting at a yield) */
static void scan_suspended_gens(void) {
    for (size_t i = 0; i < phpn_n_gens; i++) phpn_gens[i]->scanned = false;
    scan_marked_gens();
}

/* after queue_finalizers(): the stacks of the finalizable generators and fibers it kept (they run their finally
 * blocks now) are scanned as well, then the garbage generators leave the list */
static void prune_gens(void) {
    scan_marked_gens();
    /* drop garbage generators from the list (they are freed in sweep) */
    size_t j = 0;
    for (size_t i = 0; i < phpn_n_gens; i++) {
        PGen *g = phpn_gens[i];
        if (is_marked(g) || g == phpn_cur_gen) phpn_gens[j++] = g;
        else {
#if defined(__EMSCRIPTEN__) && defined(PHPN_WEB_JSPI)
            void phpn_jspi_gen_free(void *);
            if (g->state == 1 /* SUSPENDED */) phpn_jspi_gen_free(g);
#endif
            phpn_gen_release(g); /* a fiber's stack; with ASYNCIFY, the buffers of its wasm locals */
        }
    }
    phpn_n_gens = j;
}

/* ---------------- sweep ---------------- */

/* generational mode: the mark bits survive the sweep (a marked block is old) */
static bool sticky_marks;

/* keep: generational mode, the marks stay (the survivors are old) */
static size_t sweep(bool keep) {
    size_t freed = 0;
    for (size_t i = 0; i < n_young; i++) young_pages[i]->in_young = false;
    n_young = 0;
    memset(runs, 0, sizeof runs); /* blocks of the runs not handed out are unmarked: freed below */
    memset(avail, 0, sizeof avail);
    /* incremental mode: allocation goes to the emptier pages first, which incremental marking leaves writable (they
     * would trap at nearly every allocation), so the fuller ones, protected, are written less */
    Page *fuller[N_CLASSES][N_KINDS], *last[N_CLASSES][N_KINDS];
    memset(fuller, 0, sizeof fuller);
    for (size_t t = 0; t < n_pages; t++) {
        Page *pg = all_pages[t];
        uint32_t nfree = 0;
        uint64_t tail = pg->nblocks % 64 ? ~0ULL << (pg->nblocks % 64) : 0;
        for (uint32_t w = 0; w < pg->nwords; w++) {
            uint64_t pad = (w == pg->nwords - 1) ? tail : 0;
            uint64_t alive = pg->mark_bits[w] | pad;
            uint64_t dead = pg->alloc_bits[w] & ~alive;
            if (dead) {
#if defined(__SANITIZE_ADDRESS__)
                for (uint64_t d = dead; d; d &= d - 1) POISON(pg->base + ((size_t)w * 64 + (size_t)__builtin_ctzll(d)) * pg->size, pg->size);
#endif
                int k = __builtin_popcountll(dead);
                freed += (size_t)k;
                live_bytes -= (size_t)k * pg->size;
            }
            pg->alloc_bits[w] &= alive;
            if (!keep) pg->mark_bits[w] = 0;
            nfree += (uint32_t)__builtin_popcountll(~pg->alloc_bits[w]);
        }
        pg->nfree = nfree;
        pg->cursor = 0;
        pg->retired = false;
        int cls = class_of(pg->size);
        pg->in_avail = pg->nfree > 0;
        if (!pg->in_avail) continue;
        if (sparse_first && pg->nfree * 2 < pg->nblocks) { /* more than half used: after the emptier pages */
            pg->next_avail = fuller[cls][pg->kind];
            fuller[cls][pg->kind] = pg;
            continue;
        }
        if (!avail[cls][pg->kind]) last[cls][pg->kind] = pg;
        pg->next_avail = avail[cls][pg->kind];
        avail[cls][pg->kind] = pg;
    }
    if (sparse_first)
        for (int c = 0; c < N_CLASSES; c++)
            for (int k = 0; k < N_KINDS; k++) {
                if (!fuller[c][k]) continue;
                if (avail[c][k]) last[c][k]->next_avail = fuller[c][k]; else avail[c][k] = fuller[c][k];
            }
    size_t j = 0;
    for (size_t i = 0; i < n_large; i++) {
        if (larges[i].marked) {
            larges[i].marked = keep;
            larges[j++] = larges[i];
        } else {
            live_bytes -= larges[i].size;
            large_release(&larges[i]);
            freed++;
        }
    }
    n_large = j;
    sticky_marks = keep;
    return freed;
}

/* the large blocks not marked are freed (generational mode: the marked ones stay marked) */
static size_t sweep_large_keep(void) {
    size_t freed = 0, j = 0;
    for (size_t i = 0; i < n_large; i++) {
        if (larges[i].marked) { larges[j++] = larges[i]; continue; }
        live_bytes -= larges[i].size;
        large_release(&larges[i]);
        freed++;
    }
    n_large = j;
    return freed;
}

#define GEN_RETIRE 4 /* a page more than 1/GEN_RETIRE old after a minor collection is retired */

/* a minor collection's sweep: only the pages allocated from since the last collection can hold young (unmarked)
 * blocks; the marks stay */
static GC_UNUSED size_t sweep_young(void) {
    size_t freed = 0;
    memset(runs, 0, sizeof runs);
    for (size_t i = 0; i < n_young; i++) {
        Page *pg = young_pages[i];
        pg->in_young = false;
        uint32_t nfree = 0;
        uint64_t tail = pg->nblocks % 64 ? ~0ULL << (pg->nblocks % 64) : 0;
        for (uint32_t w = 0; w < pg->nwords; w++) {
            uint64_t alive = pg->mark_bits[w] | ((w == pg->nwords - 1) ? tail : 0);
            uint64_t dead = pg->alloc_bits[w] & ~alive;
            if (dead) {
#if defined(__SANITIZE_ADDRESS__)
                for (uint64_t d = dead; d; d &= d - 1) POISON(pg->base + ((size_t)w * 64 + (size_t)__builtin_ctzll(d)) * pg->size, pg->size);
#endif
                int k = __builtin_popcountll(dead);
                freed += (size_t)k;
                live_bytes -= (size_t)k * pg->size;
                pg->alloc_bits[w] &= alive;
            }
            nfree += (uint32_t)__builtin_popcountll(~pg->alloc_bits[w]);
        }
        pg->nfree = nfree;
        pg->cursor = 0;
        /* a scanned page that is mostly old now leaves the allocation until the next major collection: it can stay
         * write-protected, so its old blocks are not rescanned at every minor collection. A mostly free one stays
         * in the rotation (the next blocks are allocated there), writable */
        if (pg->kind != K_ATOMIC) {
            pg->retired = (size_t)(pg->nblocks - nfree) * GEN_RETIRE > pg->nblocks;
            if (!pg->retired && nfree) pg->rotation = n_minor + 1;
        }
        if (nfree && !pg->in_avail && !pg->retired) {
            int cls = class_of(pg->size);
            pg->in_avail = true;
            pg->next_avail = avail[cls][pg->kind];
            avail[cls][pg->kind] = pg;
        }
    }
    n_young = 0;
    return freed + sweep_large_keep();
}

/* the marks left by generational collections are cleared before a full marking */
static void clear_marks(void) {
    if (!sticky_marks) return;
    for (size_t t = 0; t < n_pages; t++) memset(all_pages[t]->mark_bits, 0, all_pages[t]->nwords * sizeof(uint64_t));
    for (size_t i = 0; i < n_large; i++) larges[i].marked = false;
    sticky_marks = false;
}

#ifdef __EMSCRIPTEN__
/* WebAssembly: pointers can live in wasm locals, invisible in linear memory. With ASYNCIFY, emscripten_scan_registers
 * unwinds the stack, which writes every live local into an asyncify buffer, and hands us that buffer to scan.
 * Suspended generators (fibers) and the callers of running generators keep their locals in their own buffers.
 * Builds without ASYNCIFY (programs that never block, and --jspi) spill the locals to the C stack instead. */
static void scan_asyncify_cb(void *begin, void *end) { scan_between((char *)begin, (char *)end); }

/* Defined (by the build) when the .wasm was linked without ASYNCIFY: the build then runs Binaryen's --spill-pointers
 * (after src/WasmSpill.php), which stores every local that may hold a pointer and is live across a call into the
 * C stack before the call, so the ordinary stack scan sees them and there is nothing to unwind. */
extern const int phpn_web_spilled __attribute__((weak));

static void scan_wasm_locals(void) {
#ifdef PHPN_WEB_JSPI
    return; /* always --spill-pointers */
#endif
#ifndef PHPN_WEB_JSPI
    if (&phpn_web_spilled) return;
    phpn_web_scan_registers(scan_asyncify_cb);
    /* the callers of the running generators and fibers (a suspended one's own locals are scanned with its stack,
     * in scan_suspended_gens(), once it is found reachable: as roots they would keep every suspended fiber alive) */
    for (size_t i = 0; i < phpn_n_gens; i++) {
        PGen *g = phpn_gens[i];
        if (g->state == 2 /* RUNNING */) scan_saved_locals(g->caller_fiber);
    }
#endif
}
#endif

static int gc_debug = -1; /* PHPN_GC_DEBUG / PHPN_GC_STATS: statistics at exit (collections, heap, pause times) */
static double gc_secs, gc_max_pause, gc_mark_secs;
static double *gc_pauses; /* every pause (PHPN_GC_STATS): for the percentiles printed at exit */
static size_t n_pauses, cap_pauses;
static int gc_stats_on(void) {
    const char *e = getenv("PHPN_GC_STATS");
    return e && strcmp(e, "2") == 0 ? 2 : getenv("PHPN_GC_DEBUG") != NULL || e != NULL;
}

static double now_secs(void) {
    struct timespec ts;
    clock_gettime(CLOCK_MONOTONIC, &ts);
    return (double)ts.tv_sec + (double)ts.tv_nsec * 1e-9;
}

static double gc_max_remark, gc_max_step;
static GC_UNUSED size_t n_steps;
#define P_FULL 0
#define P_STEP 1
#define P_REMARK 2
#define P_MINOR 3
static double gc_max_minor;
/* the marking time of the collection in progress (all its pauses), and from the last ones the marking time per MB
 * that survives: predicts how long a stop-the-world collection would pause (incremental mode uses it only above
 * PHPN_GC_PAUSE) */
static double cycle_secs, ms_per_mb = -1;
static size_t last_live; /* the heap that survived the last collection */
static void record_pause(double t0, double t_mark, int kind) {
    double t1 = now_secs(), pause = t1 - t0;
    cycle_secs += (t_mark ? t_mark : t1) - t0;
    if (!gc_debug) return;
    gc_secs += pause;
    if (pause > gc_max_pause) gc_max_pause = pause;
    if (kind == P_STEP && pause > gc_max_step) gc_max_step = pause;
    if (kind == P_REMARK && pause > gc_max_remark) gc_max_remark = pause;
    if (kind == P_MINOR && pause > gc_max_minor) gc_max_minor = pause;
    gc_mark_secs += (t_mark ? t_mark : t1) - t0;
    if (n_pauses == cap_pauses) { cap_pauses = cap_pauses ? cap_pauses * 2 : 64; gc_pauses = xrealloc(gc_pauses, cap_pauses * sizeof(double)); }
    gc_pauses[n_pauses++] = pause;
    if (gc_debug == 2) /* PHPN_GC_STATS=2: every pause */
        fprintf(stderr, "[gc] pause %s %.3fms heap=%zuKB\n", kind == P_FULL ? "full" : kind == P_STEP ? "step" : kind == P_MINOR ? "minor" : "final", pause * 1e3, live_bytes >> 10);
}

/* the roots besides the registers: registered globals, objects queued for __destruct, the stack(s) */
NO_ASAN static void mark_roots(void) {
    for (size_t i = 0; i < n_roots; i++) scan_range(roots[i].p, roots[i].n);
    for (size_t i = 0; i < n_pending; i++) mark_word((uintptr_t)pending[i]);
    scan_stack();
}

static void release_deferred(void) {
    for (size_t i = 0; i < n_deferred; i++) large_release(&deferred[i]);
    n_deferred = 0;
}

/* lazy objects (lazy.c): the record of a live lazy object is marked (an ephemeron: the table does not keep the
 * object alive) */
static bool lazy_marked(void *p) { return is_marked(p); }
static void lazy_mark_one(void *p) { mark_word((uintptr_t)p); drain_serial(); }
static void lazy_mark(void) { phpn_lazy_gc_mark(lazy_marked, lazy_mark_one); }

/* ---------------- __destruct: which garbage objects are destructed now ----------------
 * PHP destructs an object the moment its reference count drops to zero; objects in garbage cycles (and what only they
 * reference) wait for the cycle collector. phpn has no reference counts, so after the marking it simulates them on
 * the garbage: every garbage block is a node, a pointer from one garbage block to another an edge, and the garbage
 * is peeled from the blocks nothing points to (Kahn's algorithm). A garbage object with __destruct that the peeling
 * reaches had its last reference dropped ("free": destructed now); the peeling stops there, as PHP releases an
 * object's properties only after its destructor (a check after the destructor finds what that released). A garbage
 * object with __destruct that the peeling never reaches is held by a garbage cycle ("held"): a __destruct check
 * keeps it until gc_collect_cycles(), the end of the program, or until 10000 of them pile up (PHP's automatic cycle
 * collection: GC_THRESHOLD_DEFAULT roots) at a collection. */
static size_t cycles_found;   /* FIN_CYCLES: objects and arrays freed as part of garbage cycles (gc_collect_cycles()) */
static size_t queued_last;    /* objects the last classification queued for __destruct */
/* the end of the program: the object a global variable held (hidden), and what became of it (0 referenced, 1 held
 * by a garbage cycle, 2 released) */
static uintptr_t probe_h;
static int probe_state;
#define HELD_LIMIT 10000

/* __destruct checks (see "eager __destruct" below): candidates, in the order they were dropped or created */
typedef struct { uintptr_t h; int cdepth; bool checked, dropped; } Cand; /* dropped: by a return (see phpn_dtor_scope_exit()) */
#define MAX_CAND 128
static Cand cand[MAX_CAND];
static size_t n_cand;
static bool cand_overflow; /* candidates were lost: the next check is a full collection */
static bool check_req;     /* a check runs at the next statement */
static bool cascade_req;   /* a check runs after the next destructor (what it released) */
static bool cascade_top;   /* the check runs right after a destructor: what it finds runs next (depth first) */
static size_t pend_floor;  /* phpn_run_dtors(): the pending objects below this belong to an outer run */
/* a check from generated code (phpn_run_dtors_clean()): the top of the runtime's frames below the PHP code's; the
 * check scans neither them nor the registers (PHPN_CLOBBER_SAVED() left nothing of the PHP code there) */
static char *clean_top;
static int pend_owner = -1; /* ... started at this frame depth */

static size_t cand_pos(PObj *o) {
    uintptr_t h = HIDE(o);
    for (size_t i = 0; i < n_cand; i++)
        if (cand[i].h == h) return i;
    return SIZE_MAX;
}

/* the dense index of a garbage block: pages get a base (Page.gbase), large blocks one each */
static uint32_t *large_gbase;
static size_t gtotal;

static inline uint64_t page_dead(const Page *pg, uint32_t w) {
    uint64_t pad = (w == pg->nwords - 1 && pg->nblocks % 64) ? ~0ULL << (pg->nblocks % 64) : 0;
    return pg->alloc_bits[w] & ~(pg->mark_bits[w] | pad);
}

/* the garbage node a word points into, or -1 */
NO_ASAN static inline int64_t gnode(uintptr_t w) {
    if (w < heap_lo || w >= heap_hi) return -1;
    Page *pg = page_find(w);
    if (pg) {
        if (pg->kind == K_ATOMIC) return -1;
        size_t idx = block_index(pg, w);
        if (idx >= pg->nblocks) return -1;
        uint32_t wi = (uint32_t)(idx >> 6);
        uint64_t bit = 1ULL << (idx & 63);
        uint64_t d = page_dead(pg, wi);
        if (!(d & bit)) return -1;
        size_t n = pg->gbase;
        for (uint32_t k = 0; k < wi; k++) n += (size_t)__builtin_popcountll(page_dead(pg, k));
        return (int64_t)(n + (size_t)__builtin_popcountll(d & (bit - 1)));
    }
    Large *l = large_find(w);
    if (!l || l->marked || l->kind == K_ATOMIC) return -1;
    return large_gbase[l - larges];
}

/* the blocks of the garbage, in index order: f(index, start, size, kind) */
#define FOR_GARBAGE(...) do { \
        size_t gi_ = 0; \
        for (size_t t_ = 0; t_ < n_pages; t_++) { \
            Page *pg_ = all_pages[t_]; \
            if (pg_->kind == K_ATOMIC) continue; \
            for (uint32_t w_ = 0; w_ < pg_->nwords; w_++) \
                for (uint64_t d_ = page_dead(pg_, w_); d_; d_ &= d_ - 1, gi_++) { \
                    size_t g = gi_; \
                    char *gp = pg_->base + ((size_t)w_ * 64 + (size_t)__builtin_ctzll(d_)) * pg_->size; \
                    size_t gn = pg_->size; int gk = pg_->kind; (void)g; (void)gp; (void)gn; (void)gk; \
                    __VA_ARGS__ \
                } \
        } \
        for (size_t l_ = 0; l_ < n_large; l_++) { \
            Large *lg_ = &larges[l_]; \
            if (lg_->marked || lg_->kind == K_ATOMIC) continue; \
            size_t g = gi_++; char *gp = lg_->start; size_t gn = lg_->size; int gk = lg_->kind; \
            (void)g; (void)gp; (void)gn; (void)gk; \
            __VA_ARGS__ \
        } \
    } while (0)

/* the garbage nodes a block points to: f(child index) for each pointer */
#define FOR_CHILDREN(P_, N_, K_, ...) do { \
        if ((K_) == K_ENTRIES) { \
            PEntry *e_ = (PEntry *)(P_), *ee_ = e_ + (N_) / sizeof(PEntry); \
            for (; e_ < ee_; e_++) { \
                int64_t c; \
                if (e_->key.t == T_STRING && (c = gnode((uintptr_t)e_->key.s)) >= 0) { __VA_ARGS__ } \
                if (e_->val.t >= T_STRING && (c = gnode((uintptr_t)e_->val.p)) >= 0) { __VA_ARGS__ } \
            } \
        } else { \
            uintptr_t a_ = ((uintptr_t)(P_) + 7) & ~(uintptr_t)7, end_ = (uintptr_t)(P_) + (N_); \
            for (; a_ + sizeof(uintptr_t) <= end_; a_ += sizeof(uintptr_t)) { \
                int64_t c = gnode(*(uintptr_t *)a_); \
                if (c >= 0) { __VA_ARGS__ } \
            } \
        } \
    } while (0)

/* gc_collect_cycles() counted these blocks (hidden): freed in PHP, but a stale copy in the frame of the check keeps
 * the memory (see amb_lo): a later count does not count them again. Forgotten when they are freed (sweep). */
#define MAX_ZOMBIE 4096
static uintptr_t zombie_h[MAX_ZOMBIE];
static size_t n_zombie;
static bool zombie_has(void *p) {
    for (size_t i = 0; i < n_zombie; i++)
        if (zombie_h[i] == HIDE(p)) return true;
    return false;
}
static void zombie_add(void *p) {
    if (n_zombie < MAX_ZOMBIE) zombie_h[n_zombie++] = HIDE(p);
}
static void zombie_prune(void) {
    size_t j = 0;
    for (size_t i = 0; i < n_zombie; i++) {
        uintptr_t a = (uintptr_t)UNHIDE(zombie_h[i]);
        Page *pg = page_find(a);
        bool alive;
        if (pg) {
            size_t idx = block_index(pg, a);
            alive = (pg->alloc_bits[idx >> 6] >> (idx & 63)) & 1;
        } else {
            alive = large_find(a) != NULL;
        }
        if (alive) zombie_h[j++] = zombie_h[i];
    }
    n_zombie = j;
}

/* the program's classes, sorted (a garbage block whose first word is one of them is an object, for the count of
 * gc_collect_cycles()) */
static PClass **cls_sorted;
static size_t n_cls_sorted;
static int cmp_ptr(const void *a, const void *b) {
    uintptr_t x = *(const uintptr_t *)a, y = *(const uintptr_t *)b;
    return x < y ? -1 : x > y;
}
static bool known_class(PClass *c) {
    if (!cls_sorted) {
        cls_sorted = xmalloc(sizeof(PClass *) * (size_t)(phpn_class_table_len + 1));
        for (int i = 0; i < phpn_class_table_len; i++) cls_sorted[n_cls_sorted++] = phpn_class_table[i].cls;
        qsort(cls_sorted, n_cls_sorted, sizeof(PClass *), cmp_ptr);
    }
    size_t lo = 0, hi = n_cls_sorted;
    while (lo < hi) {
        size_t mid = (lo + hi) / 2;
        if ((uintptr_t)cls_sorted[mid] < (uintptr_t)c) lo = mid + 1; else hi = mid;
    }
    return lo < n_cls_sorted && cls_sorted[lo] == c;
}
/* what PHP's cycle collector counts: objects and arrays (not an object's table of dynamic properties) */
NO_ASAN static int gc_node_type(char *p, size_t n, int kind) {
    if ((kind != K_SCAN && kind != K_SARR) || n < sizeof(PObj)) return 0;
    if (known_class(*(PClass **)p)) return 1;
    if (n >= sizeof(PArr)) {
        PArr *a = (PArr *)p;
        /* (an empty array is PHP's immutable empty array, not a value of the cycle) */
        if (a->rc >= 0 && a->count > 0 && a->count <= a->used && a->used <= a->cap && a->cap > 0 && a->e) {
            /* a small array's entries in its own block */
            if (a->small && a->e == phpn_arr_small_e(a) && a->cap == PHPN_ARR_SMALL &&
                n >= sizeof(PArr) + PHPN_ARR_SMALL * sizeof(PEntry))
                return 2;
            int k;
            size_t bs = block_size(a->e, &k);
            if (bs && k == K_ENTRIES && bs >= (size_t)a->cap * sizeof(PEntry)) return 2;
        }
    }
    return 0;
}

static void pending_push(PObj *o, bool top) {
    if (n_pending == cap_pending) { cap_pending = cap_pending ? cap_pending * 2 : 64; pending = xrealloc(pending, cap_pending * sizeof(PObj *)); }
    if (top || n_pending == 0) { pending[n_pending++] = o; return; }
    /* below the others (they were queued first), but above an outer run's floor */
    size_t at = pend_floor < n_pending ? pend_floor : n_pending;
    memmove(&pending[at + 1], &pending[at], (n_pending - at) * sizeof(PObj *));
    pending[at] = o;
    n_pending++;
}

static void fin_set_rebuild(void);
static void fin_compact(void);
static void cand_add(PObj *o, int cdepth);

typedef struct { PObj *o; size_t key; } FinOrd;
static int cmp_finord(const void *a, const void *b) {
    size_t x = ((const FinOrd *)a)->key, y = ((const FinOrd *)b)->key;
    return x < y ? -1 : x > y;
}

/* the words of a region as edges into the garbage (queue_finalizers()) */
static uint32_t *fin_indeg;
static int64_t fin_self; /* the generator's own object: its frames' copies of it do not keep it */
NO_ASAN static void fin_edges(char *lo, char *hi) {
    const uintptr_t al = sizeof(uintptr_t) - 1;
    for (uintptr_t a = ((uintptr_t)lo + al) & ~al; a + sizeof(uintptr_t) <= (uintptr_t)hi; a += sizeof(uintptr_t)) {
        int64_t c = gnode(*(uintptr_t *)a);
        if (c >= 0 && c != fin_self) fin_indeg[c]++;
    }
}

/* queue the garbage objects that have __destruct (see above); they and what they reference survive this collection */
static void queue_finalizers(void) {
    fin_compact();
    queued_last = 0;
    size_t ng = 0;
    for (size_t i = 0; i < n_final; i++) ng += !is_marked(finalizable[i]);
    if (probe_h && !is_marked(UNHIDE(probe_h)) && !ng) probe_state = 2; /* garbage that releases no destructor */
    if (!ng && fin_mode != FIN_CYCLES) return;
    /* the blocks of the current allocation runs that were not handed out yet are free (sweep() would free them):
     * their stale contents must not look like references */
    for (int c = 0; c < N_CLASSES; c++)
        for (int k = 0; k < N_KINDS; k++) {
            Run *r = &runs[c][k];
            for (char *p = r->next; p && p < r->end; p += size_classes[c]) {
                Page *pg = page_find((uintptr_t)p);
                size_t idx = block_index(pg, (uintptr_t)p);
                pg->alloc_bits[idx >> 6] &= ~(1ULL << (idx & 63));
                pg->nfree++;
                live_bytes -= pg->size;
            }
            r->next = r->end = NULL;
        }
    /* index the garbage */
    gtotal = 0;
    for (size_t t = 0; t < n_pages; t++) {
        Page *pg = all_pages[t];
        pg->gbase = (uint32_t)gtotal;
        if (pg->kind == K_ATOMIC) continue;
        for (uint32_t w = 0; w < pg->nwords; w++) gtotal += (size_t)__builtin_popcountll(page_dead(pg, w));
    }
    large_gbase = xrealloc(large_gbase, (n_large + 1) * sizeof(uint32_t));
    for (size_t i = 0; i < n_large; i++) {
        large_gbase[i] = (uint32_t)gtotal;
        if (!larges[i].marked && larges[i].kind != K_ATOMIC) gtotal++;
    }
    uint32_t *indeg = calloc(gtotal + 1, sizeof(uint32_t));
    uint8_t *st = calloc(gtotal + 1, 1); /* 1: has __destruct (finalizable), 2: freed (peeled) */
    size_t *stack = xmalloc((gtotal + 1) * sizeof(size_t));
    if (!indeg || !st) oom(gtotal * 5);
    FOR_GARBAGE({ FOR_CHILDREN(gp, gn, gk, { indeg[c]++; }); });
    for (size_t i = 0; i < n_final; i++) {
        PObj *o = finalizable[i];
        if (is_marked(o)) continue;
        int64_t g = gnode((uintptr_t)o);
        if (g >= 0) st[g] |= 1;
        /* a generator or fiber suspended in a finally block it is to run: what its frames hold is released only after
         * that (an edge the peel never takes away: they are kept as held, and its frames are scanned after this) */
        if (g >= 0 && (o->cls == &cls_Generator || (o->cls == phpn_cls_fiber && phpn_cls_fiber))) {
            PGen *x = (PGen *)(intptr_t)o->props[0].i;
            if (x && x->fin && gnode((uintptr_t)x) >= 0) {
                /* (its PGen points back to it: not a reference of the program's) */
                int kind;
                size_t n = block_size(x, &kind);
                FOR_CHILDREN(x, n, kind, { if (c == g) indeg[g]--; });
                if (x->state == 1 /* SUSPENDED */ && !x->step) {
                    fin_indeg = indeg;
                    fin_self = g;
                    gen_regions(x, fin_edges);
                    fin_indeg = NULL;
                }
            }
        }
    }
    uint32_t *indeg2 = fin_mode == FIN_CYCLES ? xmalloc((gtotal + 1) * sizeof(uint32_t)) : NULL;
    if (indeg2) memcpy(indeg2, indeg, gtotal * sizeof(uint32_t));
    /* peel: a node nothing points to is freed, which releases what it points to (but not through an object with
     * __destruct: its destructor runs first) */
    size_t sp = 0;
    for (size_t g = 0; g < gtotal; g++)
        if (!indeg[g]) stack[sp++] = g;
    /* the children of a node by index: find its block again (the garbage is walked in index order) */
    char **gstart = xmalloc((gtotal + 1) * sizeof(char *));
    FOR_GARBAGE({ gstart[g] = gp; });
    while (sp) {
        size_t g = stack[--sp];
        st[g] |= 2;
        if (st[g] & 1) continue;
        int kind;
        size_t n = block_size(gstart[g], &kind);
        FOR_CHILDREN(gstart[g], n, kind, { if (!--indeg[c]) stack[sp++] = (size_t)c; });
    }
    if (indeg2) {
        /* gc_collect_cycles(): what stays after peeling through the destructors as well is what PHP's collector
         * frees (cycles and what only they reference) */
        uint8_t *fr = calloc(gtotal + 1, 1);
        sp = 0;
        for (size_t g = 0; g < gtotal; g++)
            if (!indeg2[g]) stack[sp++] = g;
        while (sp) {
            size_t g = stack[--sp];
            fr[g] = 1;
            int kind;
            size_t n = block_size(gstart[g], &kind);
            FOR_CHILDREN(gstart[g], n, kind, { if (!--indeg2[c]) stack[sp++] = (size_t)c; });
        }
        /* an object's dynamic properties table is not counted */
        for (size_t g = 0; g < gtotal; g++)
            if (!fr[g]) {
                int kind;
                size_t n = block_size(gstart[g], &kind);
                if (gc_node_type(gstart[g], n, kind) == 1 && ((PObj *)gstart[g])->dyn) {
                    int64_t d = gnode((uintptr_t)((PObj *)gstart[g])->dyn);
                    if (d >= 0) fr[d] = 2;
                }
            }
        for (size_t g = 0; g < gtotal; g++)
            if (!fr[g]) {
                int kind;
                size_t n = block_size(gstart[g], &kind);
                if (!gc_node_type(gstart[g], n, kind) || zombie_has(gstart[g])) continue;
                cycles_found++;
                zombie_add(gstart[g]);
            }
        free(fr);
        free(indeg2);
    }
    if (probe_h && !is_marked(UNHIDE(probe_h))) {
        int64_t g = gnode((uintptr_t)UNHIDE(probe_h));
        probe_state = g >= 0 && (st[g] & 2) ? 2 : 1;
    }
    /* free ones: in the order the program dropped them (the check's candidates), then by creation */
    FinOrd *fr = xmalloc((ng + 1) * sizeof(FinOrd)), *held = xmalloc((ng + 1) * sizeof(FinOrd));
    size_t nfr = 0, nheld = 0, j = 0;
    for (size_t i = 0; i < n_final; i++) {
        PObj *o = finalizable[i];
        if (is_marked(o)) { finalizable[j++] = o; continue; }
        int64_t g = gnode((uintptr_t)o);
        if (g >= 0 && (st[g] & 2)) {
            size_t p = cand_pos(o);
            fr[nfr++] = (FinOrd){o, p != SIZE_MAX ? p : MAX_CAND + (size_t)o->id};
        } else {
            held[nheld++] = (FinOrd){o, (size_t)o->id};
        }
    }
    qsort(fr, nfr, sizeof(FinOrd), cmp_finord);
    qsort(held, nheld, sizeof(FinOrd), cmp_finord);
    bool take_held = fin_mode == FIN_CYCLES || (fin_mode == FIN_REGULAR && nheld >= HELD_LIMIT);
    size_t nq = nfr + (take_held ? nheld : 0);
    FinOrd *q = xmalloc((nq + 1) * sizeof(FinOrd));
    memcpy(q, fr, nfr * sizeof(FinOrd));
    if (take_held) memcpy(q + nfr, held, nheld * sizeof(FinOrd));
    /* queued last to first: the first is on top of the stack */
    if (cascade_top) {
        for (size_t i = nq; i-- > 0;) pending_push(q[i].o, true);
    } else {
        for (size_t i = 0; i < nq; i++) pending_push(q[i].o, false);
    }
    for (size_t i = 0; i < nq; i++) {
        if (q[i].o->cls->flags & CLS_EAGER_DTOR) phpn_eager_live--;
        mark_word((uintptr_t)q[i].o);
        drain();
    }
    if (!take_held) {
        for (size_t i = 0; i < nheld; i++) {
            finalizable[j++] = held[i].o;
            held_add(held[i].o);
            mark_word((uintptr_t)held[i].o);
            drain();
            /* those under a destructed object: a check after its destructor finds them */
            if (nfr) cand_add(held[i].o, 1);
        }
        if (nfr && nheld) cascade_req = true;
    }
    n_final = j;
    queued_last = nq;
    if (probe_state == 1) { mark_word((uintptr_t)UNHIDE(probe_h)); drain(); } /* the variable gets it back */
    if (nq) phpn_dtor_pending = 1;
    fin_set_rebuild();
    free(q);
    free(fr);
    free(held);
    free(gstart);
    free(stack);
    free(st);
    free(indeg);
}

/* the end of every collection (stop-the-world, or the final pause of an incremental one): marking from what is on
 * the mark stack, generators, objects with __destruct, then the sweep */
/* Heap growth: the next collection starts once the program has allocated growth x the heap that survived this one
 * (at least PHPN_GC_THRESHOLD). The marking work of a collection grows with that heap, so the growth sets the share
 * of time spent in the collector. It adapts: 1x while collecting takes a small share of the run, up to GROWTH_MAX
 * when it takes more (a big live heap and much allocation: orm-like and server-like programs), and back down when
 * the share drops; the extra headroom beyond 1x is capped at GROWTH_CAP bytes, so a huge heap does not double.
 * PHPN_GC_GROWTH=N: a fixed growth of N percent (100: the heap at most doubles between collections). */
#define GROWTH_MAX 1.5 /* 2.0 cut the collector time more, but raised the peak memory of bench/programs/service.php
                        * from 250 to 380 MB without making it faster (more memory touched for the first time) */
#define GROWTH_HI 0.10 /* share of time in the collector above which the growth goes up */
#define GROWTH_LO 0.04 /* ... below which it goes down */
#define GROWTH_CAP ((size_t)256 << 20)
static double growth = 1.0, growth_fixed = -1, mut_from;
static size_t next_threshold(double t0) {
    double t1 = now_secs();
    if (growth_fixed < 0) {
        const char *e = getenv("PHPN_GC_GROWTH");
        growth_fixed = e && *e && atoi(e) > 0 ? atoi(e) / 100.0 : 0;
    }
    if (growth_fixed > 0) {
        growth = growth_fixed;
    } else if (mut_from > 0) {
        double gc = cycle_secs + (t1 - t0), all = t1 - mut_from; /* (cycle_secs: the earlier incremental steps) */
        double share = all > 0 ? gc / all : 0;
        if (share > GROWTH_HI) growth = growth * 1.5 < GROWTH_MAX ? growth * 1.5 : GROWTH_MAX;
        else if (share < GROWTH_LO) growth = growth / 1.25 > 1.0 ? growth / 1.25 : 1.0;
    }
    mut_from = t1;
    size_t extra = growth > 1.0 ? (size_t)((double)live_bytes * (growth - 1.0)) : 0;
    if (growth_fixed <= 0 && extra > GROWTH_CAP) extra = GROWTH_CAP;
    size_t want = growth >= 1.0 ? live_bytes + extra : (size_t)((double)live_bytes * growth);
    return want > min_threshold ? want : min_threshold;
}

#ifdef INC_GC
/* The default mode starts stop-the-world (with huge pages) and becomes generational at the end of a full collection
 * when the heap that survived is big enough for full collections to cost (AUTO_MIN_LIVE): a server-like program
 * that keeps a large heap while it allocates and drops short-lived data then needs only minor collections, and its
 * heap stays near what is live instead of growing by the threshold (live x 1-1.5) between full collections. When the
 * minor collections do not pay off (the program writes all over the old heap, so the remembered set that each one
 * rescans is several nurseries big), the heap is unprotected and the mode goes back to stop-the-world, and it is
 * tried again only after a full collection that finds that most of what was allocated since the last one died
 * (AUTO_RETRY_SURVIVAL). */
#define AUTO_MIN_LIVE ((size_t)64 << 20)
static size_t auto_min_live = AUTO_MIN_LIVE; /* PHPN_GC_AUTO_MIN */
#define AUTO_RETRY_SURVIVAL 0.5
#define AUTO_RS_MAX 2 /* see collect_minor() */
static void protect_pass(bool reset);
static void gen_switch(bool on);
static bool ensure_handler(void);
static bool gen_auto_enter(size_t window) {
    /* PHPN_GC_STRESS: every other full collection, to test both ways (the fault handler is needed all the same) */
    if (stress_every) return ++auto_fulls % 2 == 0 && ensure_handler() && inc_ok;
    if (live_bytes < auto_min_live) return false;
    if (auto_blocked) {
        double survived = live_bytes > last_live && window ? (double)(live_bytes - last_live) / (double)window : 0;
        if (survived > AUTO_RETRY_SURVIVAL) return false;
        auto_blocked = false;
    }
    if (auto_wait) { auto_wait--; return false; }
    return ensure_handler() && inc_ok;
}
/* at a major collection in the default mode: most of what the old generation grew by since the last major one died
 * (the program's data lives longer than a nursery but not for good: the minor collections promote it, and only the
 * major ones free it). The minor collections and the write protection then cost without paying off: back to
 * stop-the-world, and generational again only after 4, 16, then 64 full collections (each try costs about as much as
 * the full collections it replaces). json_decode() of a big document in a loop: each decoded tree outlives the
 * nursery and dies at the next round */
#define AUTO_WAIT_MAX 3
static bool gen_auto_leave(size_t heap_before) {
    if (stress_every) return ++auto_majors % 3 == 0; /* PHPN_GC_STRESS: this way back too */
    if (heap_before <= major_base) return false;
    size_t grown = heap_before - major_base, freed = heap_before > live_bytes ? heap_before - live_bytes : 0;
    if (freed * 2 <= grown) return false;
    auto_strikes = auto_strikes < AUTO_WAIT_MAX ? auto_strikes + 1 : AUTO_WAIT_MAX;
    auto_wait = 1u << (2 * auto_strikes);
    n_auto_promo++;
    return true;
}
#endif

static void finish_collection(double t0, int kind) {
#ifdef PAR_MARK
    par_decide();
    drain();
    par_this_gc = false; /* what is left (generators, finalizers) is small: one thread */
#else
    drain();
#endif
    scan_suspended_gens();
    lazy_mark();
    queue_finalizers();
    prune_gens();
    mark_deferred_entries();
    lazy_mark();
    phpn_lazy_gc_sweep(lazy_marked);

    double t_mark = now_secs();
    size_t window = since_gc; /* allocated since the last collection */
    /* the default mode keeps the marks in case the old generation starts here */
    bool may_enter = gen_auto && !gen_mode && inc_ok;
    GC_UNUSED bool auto_major = gen_auto && gen_on() && kind == P_FULL;
    GC_UNUSED size_t heap_before = live_bytes;
    phpn_gc_freed_last = sweep(gen_on() || may_enter);
    if (n_zombie) zombie_prune();
    inc_active = false;
    release_deferred();
    phpn_gc_runs++;
    since_gc = 0;
    threshold = next_threshold(t0);
    next_poll = threshold;
#ifdef INC_GC
    if (may_enter) {
        if (gen_auto_enter(window)) gen_switch(true);
        else clear_marks();
    } else if (auto_major && gen_auto_leave(heap_before)) {
        gen_switch(false);
    }
    /* an incremental collection starts earlier, so that with what is allocated while it runs the heap peaks about
     * where a stop-the-world collection would have been */
    if (inc_mode && inc_ok) next_poll = threshold - threshold / inc_early;
    if (gen_on()) {
        /* generational: every survivor is old now. A stop-the-world collection protects the heap, so that the next
         * minor collection only rescans what the program writes from now on (an incremental one protected it
         * while marking; the grains written since are the remembered set) */
        n_major++;
        if (kind == P_FULL) protect_pass(true);
        major_base = live_bytes;
        major_at = live_bytes + threshold;
        next_poll = nursery_bytes;
        bulk_left = bulk_k = 0;
        minors_off = false;
        slow_minors = 0;
    }
#endif
    record_pause(t0, t_mark, kind);
    if (live_bytes >= ((size_t)1 << 20)) {
        double m = cycle_secs * 1e3 / ((double)live_bytes / 1048576.0);
        ms_per_mb = ms_per_mb < 0 ? m : (ms_per_mb + m) / 2;
    }
    last_live = live_bytes;
    cycle_secs = 0;
}

/* a stop-the-world collection */
static void collect_stw(void) {
    gc_running = true;
    double t0 = now_secs();
#ifdef __EMSCRIPTEN__
    /* no setjmp here: wasm has no registers to spill (scan_wasm_locals covers the locals), and a function that
     * calls setjmp gets every call in its body routed through a JavaScript invoke_* trampoline — with drain()
     * inlined (-O2) that made marking, and so allocation-heavy programs, about 2x slower */
    scan_wasm_locals(); /* (ASYNCIFY: every frame's locals, also from a clean point: no registers to clear) */
#else
    jmp_buf regs; /* pointers held in registers get spilled to the stack */
    __builtin_unwind_init();
    setjmp(regs);
#endif
    clear_marks();
    mark_roots();
#ifndef __EMSCRIPTEN__
    if (!scan_from) scan_range((char *)regs, sizeof regs);
#endif
    finish_collection(t0, P_FULL);
    gc_running = false;
}

/* ---------------- incremental marking ----------------
 * PHPN_GC=incremental (native targets). A collection starts a little before the stop-the-world one would
 * (PHPN_GC_EARLY), by marking from the roots; then each time the program has allocated another PHPN_GC_STEP bytes (256 KB) the collector does a step of
 * marking work proportional to that (INC_RATIO bytes scanned per byte allocated), and the program goes on.
 *
 * Write barrier: the program changes the heap while it is being marked, and with a conservative collector the
 * stores cannot all be instrumented (they are everywhere in the runtime's C code, through Value pointers, memcpy,
 * qsort...). So the barrier is the MMU's: the scanned (non-atomic) heap is write-protected in grains of 16 KB,
 * the first store into a protected grain traps (SIGSEGV/SIGBUS, or an access violation on Windows), and the
 * handler makes the grain writable again, which records it as written. Allocation and stores cost nothing extra;
 * a trap costs a few microseconds, once per grain between two protections.
 *
 * Invariant: every marked block that lies (partly) in a writable grain is scanned again in the final pause. So
 * marking is correct whatever the program writes meanwhile, as long as the grains of a block are protected
 * before the block is (re)scanned: a block written after that is in a writable grain again.
 * Blocks allocated during the collection are not marked ("allocated white"): a pointer to one is either on the
 * stack (scanned in the final pause) or was stored into the heap (its grain is writable).
 *
 * Passes: the collector walks the heap pages and protects the grains that are writable, pushing the marked blocks
 * in them so they are scanned again (pass 0, at the start, mostly just protects). When the mark stack is empty
 * another pass follows, until a pass finds little left to rescan (or after INC_MAX_PASSES); then the final pause:
 * registers, roots and stack again, the marked blocks in writable grains, the scanned large blocks that are not
 * protected, generators, __destruct, the sweep. Protection is not lifted after the collection: a grain becomes
 * writable at its next store, and grains still protected need no work when the next collection starts.
 *
 * Large blocks (> 2 KB) that may hold pointers get whole OS pages in incremental mode, so each can be protected as a
 * unit; those freed during a collection are released only when it ends (the mark stack may point into them).
 * The kernel keeps a mapping per protected run: their number is bounded (SEG_SOFT/SEG_HARD), and past that grains
 * are left writable (rescanned in the final pause) instead of failing. */
#ifdef INC_GC
#define INC_RATIO 4                      /* bytes scanned per byte allocated */
#define INC_MAX_PASSES 4
#define INC_STRESS_BUDGET ((size_t)2048) /* PHPN_GC_STRESS: tiny steps, so collections span many program actions */
#define SEG_SOFT 12000                   /* no new protected runs beyond this */
#define SEG_HARD 16000                   /* a trap unprotects a whole run instead of splitting it */
static bool handler_on;
static size_t step_bytes = (size_t)256 << 10;
static double inc_pause_ms = 4; /* PHPN_GC_PAUSE */
static unsigned grain_all;
static int inc_pass;
static size_t inc_cursor, inc_lcursor, pass_rescan, last_step_at;
static size_t n_faults, n_inc;

static inline bool grain_ro(uintptr_t a) {
    Page *pg = page_find(a);
    return pg && pg->kind != K_ATOMIC && ((pg->prot >> ((ADDR(a) - ADDR(pg->base)) >> grain_shift)) & 1);
}

static inline void clear_grain(uintptr_t a) {
    Page *pg = page_find(a);
    pg->prot &= (uint16_t)~(1u << ((ADDR(a) - ADDR(pg->base)) >> grain_shift));
}

/* a store into a protected block: make it writable again (and so "written" for the collector) */
static bool inc_fault(uintptr_t a) {
#if UINTPTR_MAX > 0xFFFFFFFFu
    a = (uintptr_t)ADDR(a) | ((uintptr_t)heap_lo & ~(uintptr_t)0x00FFFFFFFFFFFFFFull); /* the heap's pointer tag, if any */
#endif
    if (a < heap_lo || a >= heap_hi) return false;
    Page *pg = page_find(a);
    if (pg) {
        if (pg->kind == K_ATOMIC) return false;
        unsigned g = (unsigned)((ADDR(a) - ADDR(pg->base)) >> grain_shift);
        char *lo = pg->base + ((size_t)g << grain_shift);
        if (!(pg->prot & (1u << g))) return os_protect(lo, grain_size, false); /* already writable (another thread) */
        bool left = grain_ro((uintptr_t)lo - grain_size), right = grain_ro((uintptr_t)lo + grain_size);
        if (left && right && prot_segments >= SEG_HARD) {
            /* splitting the run would add a mapping: the whole run becomes writable instead */
            char *a0 = lo, *a1 = lo + grain_size;
            while (grain_ro((uintptr_t)a0 - grain_size)) a0 -= grain_size;
            while (grain_ro((uintptr_t)a1)) a1 += grain_size;
            if (!os_protect(a0, (size_t)(a1 - a0), false)) return false;
            for (char *x = a0; x < a1; x += grain_size) clear_grain((uintptr_t)x);
            prot_segments--;
        } else {
            if (!os_protect(lo, grain_size, false)) return false;
            pg->prot &= (uint16_t)~(1u << g);
            prot_segments += -1 + left + right;
        }
        n_faults++;
        return true;
    }
    Large *l = large_find(a);
    if (!l) {
        /* a block freed during this collection (its release waits for the end): writable again, as before */
        for (size_t i = 0; i < n_deferred && !l; i++)
            if (a >= (uintptr_t)deferred[i].start && a < (uintptr_t)deferred[i].start + deferred[i].size) l = &deferred[i];
        if (!l) return false;
    }
    if (!l->gprot) return false;
    size_t g = (a - (uintptr_t)l->start) >> grain_shift, n = lg_count(l);
    if (!lg_ro(l, g)) {
        size_t lo = g << grain_shift;
        return os_protect(l->start + lo, (l->size - lo < grain_size ? l->size - lo : grain_size), false);
    }
    bool left = g && lg_ro(l, g - 1), right = lg_ro(l, g + 1);
    size_t g0 = g, g1 = g + 1;
    if (left && right && prot_segments >= SEG_HARD) {
        while (g0 && lg_ro(l, g0 - 1)) g0--;
        while (g1 < n && lg_ro(l, g1)) g1++;
    }
    size_t lo = g0 << grain_shift, hi = g1 << grain_shift;
    if (hi > l->size) hi = l->size;
    if (!os_protect(l->start + lo, hi - lo, false)) return false;
    for (size_t k = g0; k < g1; k++) l->gprot[k >> 6] &= ~(1ULL << (k & 63));
    prot_segments += g1 - g0 > 1 ? -1 : -1 + left + right;
    n_faults++;
    return true;
}

#ifdef _WIN32
static LONG CALLBACK on_fault(PEXCEPTION_POINTERS e) {
    PEXCEPTION_RECORD r = e->ExceptionRecord;
    if (r->ExceptionCode == EXCEPTION_ACCESS_VIOLATION && r->NumberParameters >= 2 && r->ExceptionInformation[0] == 1 &&
        inc_fault((uintptr_t)r->ExceptionInformation[1]))
        return EXCEPTION_CONTINUE_EXECUTION;
    return EXCEPTION_CONTINUE_SEARCH;
}
static bool install_handler(void) { return AddVectoredExceptionHandler(1, on_fault) != NULL; }
#else
static struct sigaction old_segv, old_bus;
static void on_fault(int sig, siginfo_t *si, void *uc) {
    int saved = errno;
    bool ours = inc_fault((uintptr_t)si->si_addr);
    errno = saved;
    if (ours) return;
    /* not a store into the protected heap: what would have happened without this handler */
    struct sigaction *old = sig == SIGBUS ? &old_bus : &old_segv;
    if ((old->sa_flags & SA_SIGINFO) && old->sa_sigaction) { old->sa_sigaction(sig, si, uc); return; }
    if (!(old->sa_flags & SA_SIGINFO) && old->sa_handler != SIG_DFL && old->sa_handler != SIG_IGN) { old->sa_handler(sig); return; }
    sigaction(sig, old, NULL); /* the access is retried and gets the default action */
}
static bool install_handler(void) {
    struct sigaction sa;
    memset(&sa, 0, sizeof sa);
    sa.sa_sigaction = on_fault;
    sa.sa_flags = SA_SIGINFO | SA_NODEFER;
    sigemptyset(&sa.sa_mask);
    if (sigaction(SIGSEGV, &sa, &old_segv) != 0) return false;
    if (sigaction(SIGBUS, &sa, &old_bus) != 0) { sigaction(SIGSEGV, &old_segv, NULL); return false; }
    return true;
}
#endif

/* pushes the marked blocks that overlap the grains in mask (to be scanned again); returns their bytes */
NO_ASAN static size_t push_marked(Page *pg, unsigned mask) {
    size_t bytes = 0;
    size_t next = 0; /* the blocks before this one were pushed already (a block can span two grains) */
    for (unsigned g = 0; mask >> g; g++) {
        if (!((mask >> g) & 1)) continue;
        uintptr_t lo = (uintptr_t)pg->base + ((size_t)g << grain_shift);
        size_t i0 = block_index(pg, lo), i1 = block_index(pg, lo + grain_size - 1) + 1;
        if (i0 < next) i0 = next;
        if (i1 > pg->nblocks) i1 = pg->nblocks;
        for (size_t i = i0; i < i1;) {
            size_t w = i >> 6, wend = (w + 1) << 6;
            uint64_t bits = pg->mark_bits[w] & pg->alloc_bits[w] & (~0ULL << (i & 63));
            if (i1 < wend) bits &= ~(~0ULL << (i1 & 63));
            for (; bits; bits &= bits - 1) {
                size_t k = (w << 6) + (size_t)__builtin_ctzll(bits);
                push_block(&main_ms, pg->base + k * pg->size, pg->size, pg->kind);
                bytes += pg->size;
            }
            i = wend;
        }
        if (i1 > next) next = i1;
    }
    return bytes;
}

/* pushes bytes [lo, hi) of a large block to be scanned (whole entries of an entry table) */
static void push_large_part(Large *l, size_t lo, size_t hi) {
    if (l->kind == K_ENTRIES) {
        lo -= lo % sizeof(PEntry);
        hi += (sizeof(PEntry) - hi % sizeof(PEntry)) % sizeof(PEntry);
        if (hi > l->size) hi = l->size;
        push_range(&main_ms, l->start + lo, (hi - lo) | ENTRIES_FLAG);
    } else {
        push_range(&main_ms, l->start + lo, hi - lo);
    }
}

/* the writable grains of a large block: protected (protect) and pushed to be scanned (push); returns the bytes */
static size_t large_rescan(Large *l, bool protect, bool push) {
    if (!l->aligned) {
        if (push) push_large_part(l, 0, l->size);
        return push ? l->size : 0;
    }
    size_t n = lg_count(l), bytes = 0;
    if (protect && !l->gprot) {
        l->gprot = calloc((n + 63) / 64, sizeof(uint64_t));
        if (!l->gprot) protect = false;
    }
    for (size_t g = 0; g < n;) {
        if (lg_ro(l, g)) { g++; continue; }
        size_t g1 = g + 1;
        while (g1 < n && !lg_ro(l, g1)) g1++;
        size_t lo = g << grain_shift, hi = g1 << grain_shift;
        if (hi > l->size) hi = l->size;
        if (protect && prot_segments < SEG_SOFT && os_protect(l->start + lo, hi - lo, true)) {
            for (size_t k = g; k < g1; k++) l->gprot[k >> 6] |= 1ULL << (k & 63);
            prot_segments += 1 - (g > 0) - (g1 < n); /* the grains around the run were protected already */
        }
        if (push) push_large_part(l, lo, hi);
        bytes += push ? hi - lo : 0;
        g = g1;
    }
    return bytes;
}

static void protect_large(Large *l) { large_rescan(l, true, false); }

/* the protection of adjacent grains is gathered into one system call */
#define ACC_MAX 64
static char *acc_lo, *acc_hi;
static Page *acc_pg[ACC_MAX];
static unsigned acc_mask[ACC_MAX];
static int acc_n;
static bool acc_push = true; /* acc_flush pushes the marked blocks of what it protects */

static size_t acc_flush(void) {
    if (!acc_n) return 0;
    size_t bytes = 0;
    bool left = grain_ro((uintptr_t)acc_lo - grain_size), right = grain_ro((uintptr_t)acc_hi);
    bool ok = os_protect(acc_lo, (size_t)(acc_hi - acc_lo), true);
    if (ok) prot_segments += 1 - left - right;
    for (int i = 0; i < acc_n; i++) {
        if (ok) acc_pg[i]->prot |= (uint16_t)acc_mask[i];
        if (acc_push) bytes += push_marked(acc_pg[i], acc_mask[i]); /* after the protection: a store from now on is seen */
    }
    acc_n = 0;
    return bytes;
}

static size_t acc_add(Page *pg, unsigned mask) {
    size_t bytes = 0;
    for (unsigned g = 0; mask >> g;) {
        if (!((mask >> g) & 1)) { g++; continue; }
        unsigned g1 = g;
        while ((mask >> g1) & 1) g1++;
        char *lo = pg->base + ((size_t)g << grain_shift), *hi = pg->base + ((size_t)g1 << grain_shift);
        unsigned run = ((1u << g1) - 1) & ~((1u << g) - 1);
        if (acc_n && (lo != acc_hi || acc_n == ACC_MAX)) bytes += acc_flush();
        if (!acc_n) acc_lo = lo;
        acc_hi = hi;
        if (acc_n && acc_pg[acc_n - 1] == pg) acc_mask[acc_n - 1] |= run;
        else { acc_pg[acc_n] = pg; acc_mask[acc_n++] = run; }
        g = g1;
    }
    return bytes;
}

/* part of a pass: protects the writable grains and large blocks, pushing their marked blocks; returns the work done */
static size_t inc_pass_part(size_t budget) {
    size_t work = 0, bytes = 0;
    while (work < budget && inc_cursor < n_pages) {
        Page *pg = all_pages[inc_cursor++];
        work += 256;
        if (pg->kind == K_ATOMIC) continue;
        unsigned m = grain_all & ~(unsigned)pg->prot;
        if (!m) continue;
        if (sparse_first && pg->nfree * 2 > pg->nblocks) continue; /* mostly free: allocation would trap here */
        work += (size_t)__builtin_popcount(m) << (grain_shift - 4); /* protecting costs about 1/16 of scanning */
        size_t b = prot_segments < SEG_SOFT ? acc_add(pg, m) : push_marked(pg, m);
        bytes += b;
        work += b;
    }
    size_t b = acc_flush();
    bytes += b;
    work += b;
    while (work < budget && inc_lcursor < n_large) {
        Large *l = &larges[inc_lcursor++];
        work += 64 + (l->size >> 12);
        if (l->kind == K_ATOMIC) continue;
        size_t b = large_rescan(l, true, l->marked); /* unmarked: protected now, so its marking will be valid */
        bytes += b;
        work += b;
    }
    pass_rescan += bytes;
    return work;
}

/* the fault handler is installed before anything is protected; false: page protection cannot be used here */
static bool ensure_handler(void) {
    if (!handler_on) {
        handler_on = true;
        if (!install_handler()) inc_ok = false;
    }
    return inc_ok;
}

static void inc_begin(void) {
    double t0 = now_secs();
    if (!ensure_handler()) { collect_stw(); return; }
    gc_running = true;
    inc_active = true;
    n_inc++;
    inc_pass = 0;
    inc_cursor = inc_lcursor = 0;
    pass_rescan = 0;
    clear_marks(); /* generational mode: the old blocks are marked again from the roots */
    inc_stepping = true;
    mark_roots(); /* the registers are scanned in the final pause */
    inc_stepping = false;
    last_step_at = since_gc;
    next_poll = since_gc + step_bytes;
    gc_running = false;
    record_pause(t0, 0, P_STEP);
}

/* the final pause */
static void inc_finish(void) {
    double t0 = now_secs();
    jmp_buf regs; /* pointers held in registers get spilled to the stack */
    __builtin_unwind_init();
    setjmp(regs);
    acc_n = 0;
    mark_roots();
    if (!scan_from) scan_range((char *)regs, sizeof regs);
    for (size_t t = 0; t < n_pages; t++) {
        Page *pg = all_pages[t];
        unsigned m = grain_all & ~(unsigned)pg->prot;
        if (pg->kind != K_ATOMIC && m) push_marked(pg, m);
    }
    for (size_t i = 0; i < n_large; i++) {
        Large *l = &larges[i];
        if (l->kind != K_ATOMIC && l->marked) large_rescan(l, false, true);
    }
    finish_collection(t0, P_REMARK);
}

/* an incremental step: about budget bytes of work */
static void inc_step(size_t budget) {
    double t0 = now_secs();
    n_steps++;
    inc_stepping = true;
    size_t work = 0;
    while (work < budget) {
        if (inc_pass == 0 && (inc_cursor < n_pages || inc_lcursor < n_large)) work += inc_pass_part(budget - work);
        else if (main_ms.n) work += drain_budget(budget - work);
        else if (inc_cursor < n_pages || inc_lcursor < n_large) work += inc_pass_part(budget - work);
        else {
            /* a pass is over and everything reachable is marked */
            size_t target = live_bytes / 64 > ((size_t)1 << 20) ? live_bytes / 64 : (size_t)1 << 20;
            if (inc_pass >= 1 && (pass_rescan <= target || inc_pass >= INC_MAX_PASSES)) {
                inc_stepping = false;
                inc_finish();
                return;
            }
            inc_pass++;
            inc_cursor = inc_lcursor = 0;
            pass_rescan = 0;
            /* what the roots and the suspended generators point to now: rescanned in the final pause anyway, but
             * then mostly marked already */
            mark_roots();
            for (size_t i = 0; i < phpn_n_gens; i++) {
                PGen *g = phpn_gens[i];
                if (g->state == 1 /* SUSPENDED */ && is_marked(g)) scan_between((char *)g->sp, g->stack_top);
            }
            work += 4096;
        }
    }
    inc_stepping = false;
    record_pause(t0, 0, P_STEP);
}
#endif

/* ---------------- generational collection ----------------
 * PHPN_GC=generational (native targets; "generational+incremental" makes the major collections incremental).
 * The collector does not move blocks, so the generations are told apart by the mark bits ("sticky mark bits"):
 * after a collection the mark bits of the survivors stay set, and a marked block is old. A block allocated since
 * (alloc bit set, mark bit clear) is young. A minor collection marks from the roots; marking stops at the old
 * blocks (they are marked already), so it only traces the young blocks that are reachable, and the sweep frees the
 * young blocks left unmarked: the survivors are promoted at their first collection. Only the pages allocated from
 * since the last collection can hold young blocks, so the sweep visits only them.
 *
 * Remembered set: an old block that points to a young one must be scanned in the minor collection. Such a pointer
 * can only come from a store into the old block after the last collection, and the barrier of the incremental mode
 * records those stores: after each collection the scanned heap is write-protected (pages less than half full stay
 * writable: they are allocated from first and would trap at once), and a store into a protected grain makes it
 * writable. A minor collection scans the old blocks in the writable grains (and in the writable grains of old large
 * blocks), then protects them again. Suspended generators' stacks, the registered roots and the C stack are always
 * scanned.
 *
 * Major collections clear the mark bits and mark the whole heap, stop-the-world or incrementally; they start when
 * the old generation has grown by the usual threshold (max(heap after the last major, PHPN_GC_THRESHOLD)) since the
 * last one. While an incremental major collection runs there are no minor ones (its steps take their place).
 * __destruct: a young object found unreachable by a minor collection is queued as usual; an old one only by a major
 * collection (or gc_collect_cycles(), which is always a full collection). */
#ifdef INC_GC
#define GEN_HOT_RESET 8 /* every GEN_HOT_RESET minor collections the grains left writable as "hot" are protected again */
static unsigned gen_pass_no;

/* whether grain g of a page holds old (marked) blocks */
static bool grain_has_old(const Page *pg, unsigned g) {
    uintptr_t lo = (uintptr_t)pg->base + ((size_t)g << grain_shift);
    size_t i0 = block_index(pg, lo), i1 = block_index(pg, lo + grain_size - 1) + 1;
    if (i1 > pg->nblocks) i1 = pg->nblocks;
    for (size_t i = i0; i < i1;) {
        size_t w = i >> 6, wend = (w + 1) << 6;
        uint64_t bits = pg->mark_bits[w] & (~0ULL << (i & 63));
        if (i1 < wend) bits &= ~(~0ULL << (i1 & 63));
        if (bits) return true;
        i = wend;
    }
    return false;
}

/* After a collection in generational mode: write-protects the writable grains that hold old blocks, so that the next
 * minor collection only rescans the grains written meanwhile. Left writable (and so rescanned at every minor
 * collection): the pages in the allocation rotation (mostly free; protecting them would only trap at the next
 * allocations), and grains written again right after they were protected ("hot": they would trap at every minor
 * collection), until every GEN_HOT_RESET-th pass. reset: after a major collection (all but the empty grains). */
static void protect_pass(bool reset) {
    bool all = reset || ++gen_pass_no % GEN_HOT_RESET == 0;
    acc_n = 0;
    acc_push = false;
    for (size_t t = 0; t < n_pages; t++) {
        Page *pg = all_pages[t];
        if (pg->kind == K_ATOMIC) continue;
        unsigned m = grain_all & ~(unsigned)pg->prot, want = 0, hot = 0;
        if (pg->rotation == n_minor + 1 && !reset) { pg->hot = 0; continue; }
        for (unsigned g = 0; m >> g && prot_segments < SEG_SOFT; g++) {
            unsigned bit = 1u << g;
            if (!(m & bit) || !grain_has_old(pg, g)) continue;
            hot |= bit;
            if (!all && (pg->hot & bit)) continue;
            want |= bit;
        }
        pg->hot = (uint16_t)hot;
        if (want) acc_add(pg, want);
    }
    acc_flush();
    acc_push = true;
    for (size_t i = 0; i < n_large; i++) {
        Large *l = &larges[i];
        if (l->kind != K_ATOMIC && l->marked) large_rescan(l, true, false);
    }
}

/* the default mode: generational collection starts (after a full collection, whose marks stay as the old
 * generation; finish_collection() then protects the heap) or stops (the heap is made writable again, the marks are
 * cleared and the next collection is a full one where the next major one would have been) */
static void gen_switch(bool on) {
    const char *e = getenv("PHPN_GC_SPARSE");
    gen_mode = on;
    sparse_first = on && !(e && *e == '0');
    large_align = on;
    minors_off = false;
    slow_minors = 0;
    bulk_left = bulk_k = 0;
    if (on) { n_auto_on++; return; }
    n_auto_off++;
    char *lo = NULL, *hi = NULL; /* adjacent pages: one system call */
    for (size_t t = 0; t < n_pages; t++) {
        Page *pg = all_pages[t];
        pg->hot = 0;
        if (!pg->prot) continue;
        pg->prot = 0;
        if (pg->base != hi) {
            if (lo) os_protect(lo, (size_t)(hi - lo), false);
            lo = pg->base;
        }
        hi = pg->base + PAGE_SIZE;
    }
    if (lo) os_protect(lo, (size_t)(hi - lo), false);
    for (size_t i = 0; i < n_large; i++) {
        Large *l = &larges[i];
        if (!l->gprot) continue;
        os_protect(l->start, l->size, false);
        free(l->gprot);
        l->gprot = NULL;
    }
    prot_segments = 0;
    clear_marks();
    size_t left = major_at > live_bytes ? major_at - live_bytes : 0;
    threshold = next_poll = left > min_threshold / 8 ? left : min_threshold / 8;
}

/* The default mode in a program that keeps nearly all it allocates (building its data): a minor collection would
 * mark every byte once more than the major collections do, for nothing. After a minor collection that keeps more
 * than half of its nursery, the next nurseries (2, then up to AUTO_BULK_MAX in a row) are promoted whole, without
 * marking: every block allocated since the last collection becomes old, the dead ones too (they wait for the next
 * major collection, as they would for a full one without generations). Then a minor collection looks again; one
 * that frees most of its nursery (a server that has loaded its data and now drops what each request allocates)
 * brings the minor collections back, so at most AUTO_BULK_MAX nurseries of garbage go old at such a change.
 * The old generation's invariant holds: the blocks promoted can point only to each other and to old blocks, and
 * what is stored into them after the protection that follows is the remembered set as usual. */
#define AUTO_BULK_MAX 4
static void promote_young(void) {
    /* everything allocated in the young pages is marked, except the blocks of the allocation runs not handed out
     * yet: those are free again (the sweep frees them, as after a minor collection) */
    for (size_t i = 0; i < n_young; i++) {
        Page *pg = young_pages[i];
        for (uint32_t w = 0; w < pg->nwords; w++) pg->mark_bits[w] |= pg->alloc_bits[w];
    }
    for (int c = 0; c < N_CLASSES; c++)
        for (int k = 0; k < N_KINDS; k++) {
            Run *r = &runs[c][k];
            for (char *p = r->next; p < r->end; p += size_classes[c]) {
                Page *pg = page_find((uintptr_t)p);
                size_t i = block_index(pg, (uintptr_t)p);
                pg->mark_bits[i >> 6] &= ~(1ULL << (i & 63));
            }
        }
    for (size_t i = 0; i < n_large; i++) larges[i].marked = true;
    size_t before = last_live;
    sweep_young(); /* (frees only the run blocks) */
    protect_pass(false);
    n_bulk++;
    since_gc = 0;
    next_poll = nursery_bytes;
    last_live = live_bytes;
    if (live_bytes > before) promoted_bytes += live_bytes - before;
}

static void collect_minor(void) {
    if (bulk_left && gen_auto) {
        gc_running = true;
        bulk_left--;
        promote_young();
        gc_running = false;
        return;
    }
    gc_running = true;
    double t0 = now_secs();
    size_t window = since_gc;
    jmp_buf regs; /* pointers held in registers get spilled to the stack */
    __builtin_unwind_init();
    setjmp(regs);
    size_t before = last_live, heap = live_bytes, rs_bytes = 0;
    mark_roots();
    if (!scan_from) scan_range((char *)regs, sizeof regs);
    /* the remembered set: the old blocks in writable grains */
    for (size_t t = 0; t < n_pages; t++) {
        Page *pg = all_pages[t];
        unsigned m = grain_all & ~(unsigned)pg->prot;
        if (pg->kind != K_ATOMIC && m) rs_bytes += push_marked(pg, m);
    }
    for (size_t i = 0; i < n_large; i++) {
        Large *l = &larges[i];
        if (l->kind != K_ATOMIC && l->marked) rs_bytes += large_rescan(l, false, true);
    }
    drain_serial();
    scan_suspended_gens();
    lazy_mark();
    queue_finalizers();
    prune_gens();
    mark_deferred_entries();
    lazy_mark();
    phpn_lazy_gc_sweep(lazy_marked);
    double t_mark = now_secs();
    sweep_young();
    if (n_zombie) zombie_prune();
    protect_pass(false); /* after the sweep: what it freed does not count as old */
    n_minor++;
    since_gc = 0;
    next_poll = nursery_bytes;
    last_live = live_bytes;
    if (live_bytes > before) promoted_bytes += live_bytes - before;
    if (gen_auto) { /* see promote_young() */
        bool keeps = live_bytes > before && (live_bytes - before) * 2 > window;
        if (stress_every) keeps = n_minor % 4 == 0; /* PHPN_GC_STRESS: both ways */
        bulk_k = keeps ? (bulk_k ? (bulk_k * 2 < AUTO_BULK_MAX ? bulk_k * 2 : AUTO_BULK_MAX) : 2) : 0;
        bulk_left = bulk_k;
    }
    /* Minor collections pay off when most young blocks die and the old ones are seldom written. When this one cost
     * more per byte freed than a major collection does (its marking time per surviving MB, over the threshold's
     * worth of garbage it frees), the minor collections stop until the next major one: the program keeps most of
     * what it allocates (the minor collections promote nearly everything) or writes all over the old heap (the
     * remembered set is most of it), and the heap is left to the major collections, as without generations. */
    double freed_mb = (double)(heap > live_bytes ? heap - live_bytes : 0) / 1048576.0;
    double cost = (now_secs() - t0) * 1e3, major_cost = ms_per_mb * ((double)major_base / 1048576.0) / ((double)threshold / 1048576.0);
    bool slow = cost > major_cost * freed_mb;
    /* The default mode does not time its minor collections (on a busy machine the same one can take twice as long):
     * what it cannot fix by promoting whole nurseries is a remembered set much bigger than the nursery (the program
     * writes all over its old heap, so each minor collection rescans most of it), and that is counted in bytes */
    if (gen_auto) slow = rs_bytes > AUTO_RS_MAX * window;
    bool leave = false;
    /* two in a row: a single slow one may just have lost its CPU for a while (the default mode counts bytes: one) */
    if (gen_adapt && ms_per_mb >= 0 && !stress_every && slow) {
        if (gen_auto) leave = true;
        else if (++slow_minors >= 2) minors_off = true;
    } else {
        slow_minors = 0;
    }
    if (gen_auto && stress_every && n_minor % 5 == 0) leave = true; /* PHPN_GC_STRESS: test the way back too */
    record_pause(t0, t_mark, P_MINOR);
    cycle_secs = 0;
    if (leave) {
        auto_blocked = true;
        gen_switch(false);
    }
    gc_running = false;
}

/* a collection in generational mode: minor, or major when the old generation has grown enough (an incremental major
 * one starts a little earlier, and only when a stop-the-world one is predicted to pause longer than PHPN_GC_PAUSE) */
static void gen_collect(void) {
    bool inc = inc_mode && (ms_per_mb < 0 || ms_per_mb * (double)live_bytes / 1048576.0 >= inc_pause_ms); /* at most what is marked */
    size_t early = inc && major_at > major_base ? (major_at - major_base) / inc_early : 0;
    /* !sticky_marks: no old generation yet (the first collection, or after a change of mode) */
    if (!sticky_marks || live_bytes + early >= major_at) {
        if (inc) inc_begin(); else collect_stw();
        return;
    }
    if (minors_off) { /* no minor collections until the major one */
        size_t left = major_at - early - live_bytes;
        next_poll = since_gc + (left > ((size_t)64 << 10) ? left : (size_t)64 << 10);
        return;
    }
    collect_minor();
}
#else
static void protect_large(Large *l) { (void)l; }
static GC_UNUSED void protect_pass(bool reset) { (void)reset; }
#endif

static void gc_config(void) {
    const char *e = getenv("PHPN_GC_THRESHOLD");
    min_threshold = e && *e ? (size_t)atoll(e) : MIN_THRESHOLD;
    if (min_threshold < ((size_t)64 << 10)) min_threshold = (size_t)64 << 10;
#ifdef INC_GC
    e = getenv("PHPN_GC");
    if (!(e && *e)) e = phpn_gc_default_mode;
    /* "stw", "incremental", "generational", "generational+incremental" (also "inc", "gen", "gen+inc") */
    inc_mode = e && *e ? strstr(e, "inc") != NULL : PHPN_GC_INC_DEFAULT;
#ifdef GEN_AUTO
    gen_auto = !(e && *e) ? !PHPN_GC_INC_DEFAULT && !PHPN_GC_GEN_DEFAULT : strcmp(e, "auto") == 0;
#endif
    if (!gen_auto) gen_mode = e && *e ? strstr(e, "gen") != NULL : PHPN_GC_GEN_DEFAULT; /* auto: as it switched */
    if (gen_mode && !ensure_handler()) gen_mode = false;
#ifdef GEN_AUTO
    e = getenv("PHPN_GC_AUTO_MIN");
    auto_min_live = e && *e ? (size_t)atoll(e) : AUTO_MIN_LIVE;
#endif
    e = getenv("PHPN_GC_NURSERY");
    nursery_bytes = e && *e ? (size_t)atoll(e) : (size_t)4 << 20;
    if (nursery_bytes < ((size_t)64 << 10)) nursery_bytes = (size_t)64 << 10;
    e = getenv("PHPN_GC_ADAPT");
    gen_adapt = !(e && *e == '0');
    if (!gen_adapt) minors_off = false;
    e = getenv("PHPN_GC_STEP");
    step_bytes = e && *e ? (size_t)atoll(e) : (size_t)256 << 10;
    if (step_bytes < 1024) step_bytes = 1024;
    e = getenv("PHPN_GC_SPARSE");
    sparse_first = (inc_mode || gen_mode) && !(e && *e == '0');
    large_align = inc_ok && (inc_mode || gen_mode);
    e = getenv("PHPN_GC_EARLY");
    inc_early = e && *e ? (size_t)atoll(e) : 4;
    if (inc_early < 1) inc_early = 1000000;
    e = getenv("PHPN_GC_PAUSE");
    inc_pause_ms = e && *e ? atof(e) : 4;
#if defined(MAP_LARGE) && defined(MADV_HUGEPAGE)
    e = getenv("PHPN_GC_HUGE"); /* 0: no huge pages for the heap chunks */
    chunk_huge = !(e && *e == '0');
    chunk_huge_scan = chunk_huge && !inc_mode;
#endif
#endif
}

static __attribute__((noinline)) void collect_slow(void) {
    if (gc_disabled || gc_running || !stack_bottom) return;
    if (gc_debug < 0) gc_debug = gc_stats_on();
    if (stress_every) {
        if (++alloc_counter % stress_every) return;
#ifdef INC_GC
        if (inc_active) {
            gc_running = true;
            if (since_gc > 2 * threshold) inc_finish();
            else inc_step(INC_STRESS_BUDGET);
            gc_running = false;
            return;
        }
        gc_config();
        if (gen_on()) {
            /* every 8th a major collection, so that both kinds run often */
            static unsigned stress_n;
            if (sticky_marks && ++stress_n % 8) collect_minor();
            else if (inc_mode) inc_begin();
            else collect_stw();
            return;
        }
        if (inc_mode && inc_ok) { inc_begin(); return; }
#endif
        collect_stw();
        return;
    }
#ifdef INC_GC
    if (inc_active) {
        gc_running = true;
        if (since_gc > 2 * threshold) { /* the program allocates faster than the steps mark: finish now */
            inc_finish();
        } else {
            /* proportional to what was allocated since the last step, but bounded (a big array allocated at once
             * would make a long step): the rest is owed, and the next steps come sooner until it is paid. A
             * program that allocates in big pieces gets at least as much work as it allocated, or it would outrun
             * the marking and the collection would end in one long pause at a bigger heap */
            size_t owed = since_gc - last_step_at, budget = owed * INC_RATIO;
            size_t cap = 2 * step_bytes * INC_RATIO > owed ? 2 * step_bytes * INC_RATIO : owed;
            if (budget < step_bytes * INC_RATIO) budget = step_bytes * INC_RATIO;
            if (budget > cap) budget = cap;
            inc_step(budget);
            if (inc_active) {
                last_step_at += budget / INC_RATIO;
                if (last_step_at > since_gc) last_step_at = since_gc;
                next_poll = since_gc + (last_step_at < since_gc ? step_bytes / 4 : step_bytes);
            }
        }
        gc_running = false;
        return;
    }
    gc_config();
    if (gen_on()) { gen_collect(); return; }
    /* incremental unless a stop-the-world collection would pause less than PHPN_GC_PAUSE ms: the collection time per
     * MB that survived, measured on the last collections, times what survived the last one (the marking work grows
     * with the live heap, not with the garbage; the first collection is incremental) */
    if (inc_mode && inc_ok && (ms_per_mb < 0 || ms_per_mb * (double)last_live / 1048576.0 >= inc_pause_ms)) { inc_begin(); return; }
    if (since_gc <= threshold) { next_poll = threshold; return; } /* stop-the-world: at the usual point */
#endif
    collect_stw();
}

/* a full collection (gc_collect_cycles(), or before giving up on an unlink on Windows): an incremental one in
 * progress is finished first */
void phpn_gc_collect(void) {
    if (gc_running || !stack_bottom) return;
    if (gc_debug < 0) gc_debug = gc_stats_on();
#ifdef INC_GC
    if (inc_active) {
        gc_running = true;
        inc_finish();
        gc_running = false;
    }
#endif
    gc_config();
    collect_stw();
}

void phpn_gc_init(void) {
    init_class_lut();
    stack_bottom = phpn_gc_stack_bottom_hint;
#ifdef __EMSCRIPTEN__
    stack_bottom = (void *)emscripten_stack_get_base();
#endif
    const char *s = getenv("PHPN_GC_STRESS");
    if (s) stress_every = atol(s);
#ifdef INC_GC
#ifdef _WIN32
    SYSTEM_INFO si;
    GetSystemInfo(&si);
    os_page = si.dwPageSize;
#else
    long ps = sysconf(_SC_PAGESIZE);
    if (ps > 0) os_page = (size_t)ps;
#endif
    const char *g = getenv("PHPN_GC_GRAIN");
    size_t want = g && *g ? (size_t)atoll(g) : 16384;
    if (want < os_page) want = os_page;
    for (grain_shift = 12; ((size_t)1 << grain_shift) < want && grain_shift < 16; grain_shift++) {}
    grain_size = (size_t)1 << grain_shift;
    grain_all = (1u << (PAGE_SIZE >> grain_shift)) - 1;
    /* protection needs OS pages that divide the 64 KB heap pages */
    if (os_page > PAGE_SIZE || (os_page & (os_page - 1)) || grain_size < os_page) inc_ok = false;
#endif
    gc_config();
    threshold = next_poll = min_threshold;
#ifdef INC_GC
    if (gen_on()) next_poll = nursery_bytes; /* the first (major) collection is small: the old generation starts early */
#endif
    phpn_gc_add_root(&phpn_exception, sizeof(Value));
    phpn_gc_add_root(&phpn_cur_gen, sizeof(void *));
    phpn_gc_add_root(&phpn_retref, sizeof(void *));
}

static int cmp_double(const void *a, const void *b) {
    double x = *(const double *)a, y = *(const double *)b;
    return x < y ? -1 : x > y;
}

/* ---------------- eager __destruct ----------------
 * PHP calls __destruct when the last reference to an object goes away. phpn has no reference counts, so the program
 * reports the moments a last reference may have gone (only while objects of a class with a destructor declared by
 * the program exist, phpn_eager_live): a variable, property or element that held an object or array is overwritten
 * or unset (phpn_dtor_drop()), a function returns below the depth where such an object was made or dropped
 * (phpn_frame_pop() against phpn_dtor_watch), an exception unwinds past it, a call result or `new` is discarded.
 * The objects concerned are the candidates; at the start of the next statement (or before the next output) a check
 * decides: a quick search from the stack and the globals that finds every candidate shows they are all still
 * referenced; otherwise a full collection tells, and queue_finalizers() picks what PHP would destruct now.
 * A candidate's cdepth: the returns of frames below it can still drop it (where it was made, or where the check last
 * found it alive). Checks that keep finding nothing back off (futile_work), except for an unset or a null
 * assignment, `new X;` and a dropped call result. */
size_t phpn_eager_live;
int phpn_dtor_watch;
static size_t futile_work, futile_skip, futile_level;
#define FUTILE_LIMIT ((size_t)4 << 20) /* words of futile checking before the checks back off */
#define SEARCH_BUDGET ((size_t)1 << 20) /* words a quick search may scan */

/* the finalizable objects as a set (is this object's destructor still to run?) */
static PObj **fin_set;
static size_t fin_set_cap;
static bool fin_has(PObj *o);
static inline size_t fin_slot(PObj *o) { return (size_t)(((uint64_t)(uintptr_t)o >> 4) * 0x9E3779B97F4A7C15ull >> 32) & (fin_set_cap - 1); }
static void fin_set_put(PObj *o) {
    size_t i = fin_slot(o);
    while (fin_set[i]) i = (i + 1) & (fin_set_cap - 1);
    fin_set[i] = o;
}
/* phpn_own_release(): finalizable entries whose object is no longer in fin_set (removed lazily) */
static size_t n_final_stale;
static void fin_compact(void) {
    if (!n_final_stale) return;
    n_final_stale = 0;
    size_t j = 0;
    for (size_t i = 0; i < n_final; i++)
        if (fin_has(finalizable[i])) finalizable[j++] = finalizable[i];
    n_final = j;
}
static void fin_set_rebuild(void) {
    fin_compact();
    size_t cap = 64;
    while (cap < n_final * 2 + 16) cap *= 2;
    if (cap != fin_set_cap) { free(fin_set); fin_set = xmalloc(cap * sizeof(PObj *)); fin_set_cap = cap; }
    memset(fin_set, 0, cap * sizeof(PObj *));
    for (size_t i = 0; i < n_final; i++) fin_set_put(finalizable[i]);
}
static bool fin_has(PObj *o) {
    if (!fin_set_cap) return false;
    for (size_t i = fin_slot(o); fin_set[i]; i = (i + 1) & (fin_set_cap - 1))
        if (fin_set[i] == o) return true;
    return false;
}

static void watch_update(void) {
    int w = 0;
    for (size_t i = 0; i < n_cand; i++)
        if (cand[i].cdepth > w) w = cand[i].cdepth;
    phpn_dtor_watch = w;
}

static void cand_add(PObj *o, int cdepth) {
    uintptr_t h = HIDE(o);
    for (size_t i = 0; i < n_cand; i++)
        if (cand[i].h == h) {
            if (cdepth > cand[i].cdepth) cand[i].cdepth = cdepth;
            cand[i].checked = false;
            goto watch;
        }
    if (n_cand == MAX_CAND) {
        /* full: the oldest candidate a check found alive goes (most likely held by the heap) */
        size_t k = 0;
        while (k < n_cand && !cand[k].checked) k++;
        if (k == n_cand) { cand_overflow = true; return; }
        memmove(&cand[k], &cand[k + 1], (n_cand - k - 1) * sizeof(Cand));
        n_cand--;
    }
    cand[n_cand++] = (Cand){h, cdepth, false, false};
watch:
    if (cdepth > phpn_dtor_watch) phpn_dtor_watch = cdepth;
}

static void request_check(bool strong) {
    if (!strong && futile_skip) { futile_skip--; return; }
    check_req = true;
    phpn_dtor_pending = 1;
}

/* a fatal error: the objects that exist are marked destructed (no destructor, finally block of a dropped generator
 * or fiber runs for them; PHP's zend_objects_store_mark_destructed()) */
void phpn_gc_mark_destructed(void) {
    n_final = 0;
    fin_set_rebuild();
    n_pending = 0;
    n_cand = 0;
    cand_overflow = false;
    check_req = cascade_req = false;
    phpn_eager_live = 0;
    phpn_dtor_pending = 0;
    phpn_dtor_watch = 0;
}

/* the script's last statement ran (before the shutdown functions): a full check finds what it dropped that no
 * candidate named (a temporary passed to a native function, ...), destructed while the script still runs, as PHP
 * destructed it right away */
void phpn_dtor_end_of_script(void) {
    if (!phpn_eager_live || gc_running) return;
    cand_overflow = true;
    request_check(true);
}

/* phpn_new_own(): the object goes to an owning variable (its constructor keeps no $this): the return of the
 * constructor cannot drop it */
static bool new_owned;
Value phpn_new_own(PClass *c) {
    new_owned = true;
    Value v = phpn_new(c);
    new_owned = false;
    return v;
}

void phpn_gc_register_finalizer(PObj *o) {
    if (n_final == cap_final) { cap_final = cap_final ? cap_final * 2 : 64; finalizable = xrealloc(finalizable, cap_final * sizeof(PObj *)); }
    finalizable[n_final++] = o;
    if (n_final * 2 + 16 > fin_set_cap) {
        n_final--; /* (fin_compact() keeps what fin_set has: o is not in it yet) */
        fin_set_rebuild();
        finalizable[n_final++] = o;
        if (n_final * 2 + 16 > fin_set_cap) fin_set_rebuild(); else fin_set_put(o);
    } else {
        fin_set_put(o);
    }
    if (o->cls->flags & CLS_EAGER_DTOR) {
        phpn_eager_live++;
        cand_add(o, new_owned ? phpn_depth : phpn_depth + 1); /* passed to a call, the callee's return may drop it */
    }
}

/* the objects with __destruct a dropped value may have held the last reference to: a bounded walk (arrays,
 * properties, closures); false when it did not see everything */
#define WALK_MAX 64
NO_ASAN static bool walk_drop(Value v, int cdepth, void **seen, int *nseen, bool *found) {
    void *p;
    switch (v.t) {
    case T_ARRAY: p = v.a; break;
    case T_OBJECT: p = v.o; break;
    case T_CLOSURE: p = v.c; break;
    case T_REF: return walk_drop(*v.p, cdepth, seen, nseen, found);
    default: return true;
    }
    if (!p) return true;
    for (int i = 0; i < *nseen; i++)
        if (seen[i] == p) return true;
    if (*nseen == WALK_MAX) return false;
    seen[(*nseen)++] = p;
    if (v.t == T_OBJECT) {
        PObj *o = v.o;
        if (o->cls->flags & CLS_EAGER_DTOR && fin_has(o)) { cand_add(o, cdepth); *found = true; return true; }
        if (o->cls == &cls_Generator || o->lazy) return false; /* holds what its own stack or record holds */
        for (int i = 0; i < o->cls->n_props; i++)
            if (o->props[i].t >= T_ARRAY && !walk_drop(o->props[i], cdepth, seen, nseen, found)) return false;
        return !o->dyn || walk_drop(phpn_arr_value(o->dyn), cdepth, seen, nseen, found);
    }
    if (v.t == T_CLOSURE) {
        PClosure *c = v.c;
        if (c->this_.t >= T_ARRAY && !walk_drop(c->this_, cdepth, seen, nseen, found)) return false;
        for (int i = 0; i < c->n; i++)
            if (c->cap[i].t >= T_ARRAY && !walk_drop(c->cap[i], cdepth, seen, nseen, found)) return false;
        return true;
    }
    PArr *a = v.a;
    if (a->rc >= PHPN_RC_PINNED) return true; /* a constant array: no objects */
    if (a->count > 256) return false;
    for (uint32_t i = 0; i < a->used; i++) {
        PEntry *e = &a->e[i];
        if (e->key.t == T_UNDEF || e->val.t < T_ARRAY) continue;
        if (!walk_drop(e->val, cdepth, seen, nseen, found)) return false;
    }
    return true;
}

/* the blocks a dropped value led to: stale copies of them in the frame of a check do not count (see amb_lo) */
static size_t drop_pos; /* drop_h is a ring: the latest MAX_DROPPED */
static void note_dropped(void **seen, int nseen) {
    for (int i = 0; i < nseen; i++) {
        drop_h[drop_pos++ % MAX_DROPPED] = HIDE(seen[i]);
        if (n_drop < MAX_DROPPED) n_drop++;
    }
}

void phpn_dtor_drop_slow(Value old, bool strong) {
    if (gc_running) return;
    void *seen[WALK_MAX];
    int nseen = 0;
    bool found = false;
    if (!walk_drop(old, phpn_depth, seen, &nseen, &found)) cand_overflow = found = true;
    note_dropped(seen, nseen); /* (also without a destructor: gc_collect_cycles() counts what is garbage) */
    if (found) request_check(strong);
}

/* inner_first: an exception unwound several frames at once; PHP destroyed the innermost frame's locals first */
static void scope_exit(int depth, bool inner_first) {
    if (depth >= phpn_dtor_watch) return;
    phpn_dtor_watch = depth;
    /* the candidates the returning frames may have held are dropped now: after those dropped before (the order a
     * check destructs them in, see queue_finalizers()) */
    Cand moved[MAX_CAND];
    size_t j = 0, k = 0;
    for (size_t i = 0; i < n_cand; i++) {
        if (cand[i].cdepth > depth && !cand[i].dropped) {
            cand[i].dropped = true;
            size_t at = k++;
            if (inner_first) /* (by depth, deepest first; in drop order within a depth) */
                for (; at > 0 && moved[at - 1].cdepth < cand[i].cdepth; at--) moved[at] = moved[at - 1];
            moved[at] = cand[i];
        } else {
            cand[j++] = cand[i];
        }
    }
    memcpy(&cand[j], moved, k * sizeof(Cand));
    if (n_cand || cand_overflow) request_check(false);
}

void phpn_dtor_scope_exit(int depth) { scope_exit(depth, false); }

void phpn_dtor_unwind_exit(int depth) { scope_exit(depth, true); }

/* ---- the quick search: are all candidates still referenced? A breadth-first walk from the stack, then the
 * globals, over the heap (conservatively, as the marking), with its own visited set; it gives up past
 * SEARCH_BUDGET words. It can only prove that a candidate is referenced, never that it is not. */
static uintptr_t *vis;
static uint32_t *vis_stamp;
static size_t vis_cap;
static uint32_t vis_gen;
static size_t vis_n; /* entries of the current generation */
static Range *sq;
static size_t sq_head, sq_n, sq_cap;
static uintptr_t cand_tab[2 * MAX_CAND * 2]; /* open addressing: block start -> candidate index + 1 (packed) */
static size_t srch_left, srch_work;
static bool srch_found[MAX_CAND];
static bool srch_skip_entries;
#define CTAB_SIZE (sizeof cand_tab / sizeof cand_tab[0] / 2)

static inline size_t ptr_hash(uintptr_t p) { return (size_t)(((uint64_t)p >> 4) * 0x9E3779B97F4A7C15ull >> 32); }

static bool vis_insert(uintptr_t p) {
    if (!vis_cap || (vis_n + 1) * 2 > vis_cap) {
        /* grow (rehash the current generation) */
        size_t cap = vis_cap ? vis_cap * 2 : 4096;
        uintptr_t *nv = xmalloc(cap * sizeof(uintptr_t));
        uint32_t *ns = calloc(cap, sizeof(uint32_t));
        if (!ns) oom(cap * 4);
        for (size_t i = 0; i < vis_cap; i++)
            if (vis_stamp[i] == vis_gen) {
                size_t k = ptr_hash(vis[i]) & (cap - 1);
                while (ns[k]) k = (k + 1) & (cap - 1);
                nv[k] = vis[i];
                ns[k] = vis_gen;
            }
        free(vis);
        free(vis_stamp);
        vis = nv;
        vis_stamp = ns;
        vis_cap = cap;
    }
    size_t k = ptr_hash(p) & (vis_cap - 1);
    while (vis_stamp[k] == vis_gen) {
        if (vis[k] == p) return false;
        k = (k + 1) & (vis_cap - 1);
    }
    vis[k] = p;
    vis_stamp[k] = vis_gen;
    vis_n++;
    return true;
}

static bool vis_has(uintptr_t p) {
    if (!vis_cap) return false;
    for (size_t k = ptr_hash(p) & (vis_cap - 1); vis_stamp[k] == vis_gen; k = (k + 1) & (vis_cap - 1))
        if (vis[k] == p) return true;
    return false;
}

static bool srch_amb; /* srch_range(): the words are in [amb_lo, amb_hi) */
/* the object of the suspended generator or fiber whose own stack is searched: a copy of it there does not count (its
 * stack keeps it as the PGen keeps it: a dropped generator would stay alive by itself) */
static char *srch_self;
NO_ASAN static void srch_word(uintptr_t w) {
    if (w < heap_lo || w >= heap_hi) return;
    if (srch_skip_entries && stale_word(w, srch_amb)) return; /* (see defer_entries) */
    char *start;
    size_t size;
    int kind;
    Page *pg = page_find(w);
    if (pg) {
        size_t idx = block_index(pg, w);
        if (idx >= pg->nblocks || !((pg->alloc_bits[idx >> 6] >> (idx & 63)) & 1)) return;
        start = pg->base + idx * pg->size;
        size = pg->size;
        kind = pg->kind;
    } else {
        Large *l = large_find(w);
        if (!l) return;
        start = l->start;
        size = l->size;
        kind = l->kind;
    }
    if (kind == K_ATOMIC || start == srch_self) return;
    size_t k = ptr_hash((uintptr_t)start) % CTAB_SIZE;
    for (; cand_tab[2 * k]; k = (k + 1) % CTAB_SIZE)
        if (cand_tab[2 * k] == (uintptr_t)start) {
            size_t ci = cand_tab[2 * k + 1] - 1;
            if (!srch_found[ci]) { srch_found[ci] = true; srch_left--; }
            break;
        }
    if (!vis_insert((uintptr_t)start)) return;
    if (sq_head + sq_n == sq_cap) {
        if (sq_head) { memmove(sq, sq + sq_head, sq_n * sizeof(Range)); sq_head = 0; }
        else { sq_cap = sq_cap ? sq_cap * 2 : 1024; sq = xrealloc(sq, sq_cap * sizeof(Range)); }
    }
    sq[sq_head + sq_n++] = (Range){start, kind == K_ENTRIES ? size | ENTRIES_FLAG : size};
}

NO_ASAN static void srch_range(char *lo, char *hi) {
    if (lo > hi) { char *t = lo; lo = hi; hi = t; }
    uintptr_t a = ((uintptr_t)lo + 7) & ~(uintptr_t)7;
    if (srch_amb && n_keep) {
        for (; a + sizeof(uintptr_t) <= (uintptr_t)hi && srch_left; a += sizeof(uintptr_t)) {
            srch_amb = amb_at(a);
            srch_word(*(uintptr_t *)a);
        }
        srch_amb = true;
    }
    for (; a + sizeof(uintptr_t) <= (uintptr_t)hi && srch_left; a += sizeof(uintptr_t)) srch_word(*(uintptr_t *)a);
    srch_work += (size_t)(hi - lo) / 8;
}

/* a range of the stack: the part in [amb_lo, amb_hi) as such */
NO_ASAN static void srch_stack(char *lo, char *hi) {
    if (lo > hi) { char *t = lo; lo = hi; hi = t; }
    if (!srch_skip_entries || !amb_lo || hi <= amb_lo || lo >= amb_hi) { srch_range(lo, hi); return; }
    char *a = lo > amb_lo ? lo : amb_lo, *b = hi < amb_hi ? hi : amb_hi;
    if (lo < a) srch_range(lo, a);
    if (amb_exact) {
        /* only the words where the frame saved its caller's registers count there (stale_word() drops the rest) */
        for (int i = 0; i < n_keep; i++)
            if (keep_a[i] >= (uintptr_t)a && keep_a[i] + sizeof(uintptr_t) <= (uintptr_t)b)
                srch_range((char *)keep_a[i], (char *)keep_a[i] + sizeof(uintptr_t));
    } else {
        srch_amb = true;
        srch_range(a, b);
    }
    srch_amb = false;
    if (b < hi) srch_range(b, hi);
}

NO_ASAN static void srch_drain(void) {
    while (sq_n && srch_left && srch_work < SEARCH_BUDGET) {
        Range r = sq[sq_head++];
        sq_n--;
        size_t n = r.n & ~ENTRIES_FLAG;
        if (r.n & ENTRIES_FLAG) {
            PEntry *e = (PEntry *)r.p, *end = e + n / sizeof(PEntry);
            for (; e < end && srch_left; e++) {
                if (e->val.t >= T_ARRAY && e->val.t <= T_REF) srch_word((uintptr_t)e->val.p);
            }
            srch_work += n / 16;
        } else {
            srch_range(r.p, r.p + n);
        }
    }
}

#if defined(__EMSCRIPTEN__) && !defined(PHPN_WEB_JSPI)
static void srch_cb(void *begin, void *end) { srch_range((char *)begin, (char *)end); }
#endif

/* true: every candidate was found referenced */
NO_ASAN static __attribute__((noinline)) bool quick_search(void) {
    vis_gen++;
    if (!vis_gen) { vis_gen = 1; if (vis_stamp) memset(vis_stamp, 0, vis_cap * sizeof(uint32_t)); }
    vis_n = 0;
    sq_head = sq_n = 0;
    srch_work = 0;
    memset(cand_tab, 0, sizeof cand_tab);
    for (size_t i = 0; i < n_cand; i++) {
        srch_found[i] = false;
        uintptr_t s = (uintptr_t)UNHIDE(cand[i].h);
        size_t k = ptr_hash(s) % CTAB_SIZE;
        while (cand_tab[2 * k]) k = (k + 1) % CTAB_SIZE;
        cand_tab[2 * k] = s;
        cand_tab[2 * k + 1] = i + 1;
    }
    srch_left = n_cand;
#ifdef __EMSCRIPTEN__
#ifndef PHPN_WEB_JSPI
    extern const int phpn_web_spilled __attribute__((weak));
    if (!&phpn_web_spilled) phpn_web_scan_registers(srch_cb);
#endif
#else
    jmp_buf regs;
    if (!clean_top) {
        __builtin_unwind_init();
        setjmp(regs);
        srch_range((char *)regs, (char *)regs + sizeof regs);
    }
#endif
    volatile char here;
    char *lo = clean_top ? clean_top : (char *)&here;
    PGen *g = phpn_cur_gen;
    if (clean_top)
        for (size_t i = 0; i < live_n && srch_left; i++) srch_word(live_w[i]);
    srch_skip_entries = clean_top != NULL;
    char *end = main_stack_end(clean_top);
    if (!g) srch_stack(lo, end);
    else {
        srch_stack(lo, g->stack_top);
        for (; g; g = g->caller_gen)
            srch_stack((char *)g->caller_sp, g->caller_gen ? g->caller_gen->stack_top : end);
    }
    srch_skip_entries = false;
    srch_drain();
    for (size_t i = 0; i < n_pending && srch_left; i++) srch_word((uintptr_t)pending[i]);
    for (size_t i = 0; i < n_roots && srch_left; i++)
        if (!roots[i].konst) srch_range(roots[i].p, (char *)roots[i].p + roots[i].n);
    srch_drain();
    /* the stacks of the suspended generators the search reached (as scan_suspended_gens()) */
    if (srch_left && phpn_n_gens) {
        bool *done = calloc(phpn_n_gens, 1);
        size_t ng = phpn_n_gens;
        for (bool changed = true; changed && srch_left && done && srch_work < SEARCH_BUDGET;) {
            changed = false;
            for (size_t i = 0; i < ng && i < phpn_n_gens && srch_left; i++) {
                PGen *x = phpn_gens[i];
                bool live = x->state == 1 || (x->state == 2 && x->step);
                if (done[i] || !live || x->susp_gen || !vis_has((uintptr_t)x)) continue;
                done[i] = true;
                srch_self = x->fin && x->obj.t == T_OBJECT ? (char *)x->obj.o : NULL;
                srch_range((char *)x->sp, x->stack_top);
                srch_self = NULL;
                srch_drain();
                changed = true;
            }
        }
        free(done);
    }
    return srch_left == 0;
}

/* zero the dead stack below the caller, where the frames of the calls that made and dropped the objects were: the
 * conservative stack scan must not find stale copies of their addresses there */
static __attribute__((noinline)) void clear_dead_stack(void) {
    volatile char pad[32768];
    memset((char *)pad, 0, sizeof pad);
    __asm__ volatile("" ::"r"(pad) : "memory");
}

static void futile(size_t work) {
    futile_work += work;
    if (futile_work > FUTILE_LIMIT) {
        futile_work = 0;
        if (futile_level < 20) futile_level++;
        futile_skip = (size_t)1 << futile_level;
    }
}

static __attribute__((noinline)) void dtor_debug(const char *what) {
    static int on = -1;
    if (on < 0) on = getenv("PHPN_DTOR_DEBUG") != NULL;
    if (!on) return;
    volatile char here;
    char *lo = clean_top ? clean_top : (char *)&here;
    for (size_t i = 0; i < n_cand; i++) {
        PObj *o = UNHIDE(cand[i].h);
        if (!fin_has(o)) continue;
        int k;
        size_t bs = block_size(o, &k);
        fprintf(stderr, "[dtor] %s alive #%u depth=%d sp=%p bottom=%p top=%p amb=%p..%p live=%zu\n", what, o->id, phpn_depth, (void *)&here, stack_bottom, (void *)clean_top, (void *)amb_lo, (void *)amb_hi, live_n);
        for (uintptr_t a = ((uintptr_t)lo + 3) & ~(uintptr_t)3; a + sizeof(void *) <= (uintptr_t)stack_bottom; a += 4) {
            uintptr_t w = *(uintptr_t *)a;
            if (w >= (uintptr_t)o && w < (uintptr_t)o + bs)
                fprintf(stderr, "[dtor]   stack %p (bottom-%ld)\n", (void *)a, (long)((char *)stack_bottom - (char *)a));
        }
    }
}

/* the blocks whose stale copies in [amb_lo, amb_hi) a check does not count: the candidates and the dropped blocks */
static void ign_begin(void) {
    ign_on = amb_lo != NULL && !amb_exact; /* (an exact region counts none of its stale words: no table needed) */
    if (!ign_on) return;
    memset(ign_tab, 0, sizeof ign_tab);
    for (size_t i = 0; i < n_cand; i++) ign_put(cand[i].h);
    for (size_t i = 0; i < n_drop; i++) ign_put(drop_h[i]);
    size_t j = 0;
    for (size_t i = 0; i < n_held; i++)
        if (fin_has(UNHIDE(held_h[i]))) ign_put(held_h[j++] = held_h[i]);
    n_held = j;
}

static void dtor_check_inner(void);
static __attribute__((noinline)) void dtor_check(void) {
    ign_on = false;
    dtor_check_inner();
    ign_on = false;
    /* (what the program dropped is not forgotten: the latest MAX_DROPPED blocks. Only a fuzzy region (the web) uses
     * it, which then still does not count a stale copy of a garbage cycle's block without a destructor (held_h names
     * only those with one) at a later gc_collect_cycles(); an exact region counts no stale word at all, and what a
     * frame holds alive comes from its live words either way) */
}

static __attribute__((noinline)) void dtor_check_inner(void) {
    check_req = false;
    cascade_req = false;
    if (gc_running || !stack_bottom) return;
    if (!n_cand && !cand_overflow) return;
    int depth = phpn_depth;
    bool full = cand_overflow;
    if (!full) {
        size_t j = 0;
        for (size_t i = 0; i < n_cand; i++)
            if (fin_has(UNHIDE(cand[i].h))) cand[j++] = cand[i];
        n_cand = j;
        if (!n_cand) { watch_update(); return; }
        ign_begin();
        clear_dead_stack();
        if (quick_search()) {
            dtor_debug("quick");
            /* all referenced: the returns below this depth may still drop them */
            j = 0;
            for (size_t i = 0; i < n_cand; i++) {
                if (cand[i].cdepth > depth) cand[i].cdepth = depth;
                cand[i].checked = true;
                cand[i].dropped = false;
                if (cand[i].cdepth > 0) cand[j++] = cand[i];
            }
            n_cand = j;
            watch_update();
            futile(srch_work);
            return;
        }
    }
    if (full) ign_begin();
    clear_dead_stack();
    fin_mode = FIN_EAGER;
    scan_from = clean_top;
    phpn_gc_collect();
    scan_from = NULL;
    fin_mode = FIN_REGULAR;
    cand_overflow = false;
    dtor_debug("full");
    size_t j = 0;
    for (size_t i = 0; i < n_cand; i++) {
        if (!fin_has(UNHIDE(cand[i].h))) continue;
        if (cand[i].cdepth > depth) cand[i].cdepth = depth;
        cand[i].checked = true;
        cand[i].dropped = false;
        if (cand[i].cdepth > 0 || cascade_req) cand[j++] = cand[i];
    }
    n_cand = j;
    watch_update();
    if (queued_last) { futile_work = 0; futile_skip = 0; futile_level = 0; }
    else futile(live_bytes / 8 + 4096);
}

/* `new X(...);`: the object is made and dropped */
static __attribute__((noinline)) PObj *new_obj(PClass *c, int argc, Value *argv) {
    Value o = phpn_new(c);
    if (c->ctor) c->ctor(o, c, argc, argv);
    return o.o;
}

void phpn_new_discard(PClass *c, int argc, Value *argv) {
    PObj *o = new_obj(c, argc, argv);
    if (phpn_eager_live) phpn_discard_slow(phpn_obj_value(o));
}

void phpn_discard_slow(Value v) {
    if (gc_running) return;
    void *seen[WALK_MAX];
    int nseen = 0;
    bool found = false;
    if (!walk_drop(v, phpn_depth, seen, &nseen, &found)) cand_overflow = found = true;
    note_dropped(seen, nseen);
    if (found) request_check(true);
}

static void call_dtor(PObj *o) {
    if (o->cls == &cls_Generator || (o->cls == phpn_cls_fiber && phpn_cls_fiber)) { phpn_gen_finalize(o); return; }
    if (o->lazy) return; /* an uninitialized lazy object, or a proxy (the real instance has its own destructor) */
    const PMethodInfo *m = phpn_find_method(o->cls, "__destruct", 10);
    if (m && m->fn) m->fn(phpn_obj_value(o), o->cls, 0, NULL);
}

/* ---- owning variables (src/Compiler/OwnVars.php): a variable the compiler proved to hold the only reference to the
 * object a `new` made (no copy of it is ever made: the variable is only used as $x->prop and $x->method() of methods
 * that do not let $this go) releases it when overwritten, unset or at the function's return: its destructor runs
 * at once, without a check. The memory is left to the collector (the destructor may have stored $this somewhere). */
static bool fin_set_del(PObj *o) {
    if (!fin_set_cap) return false;
    size_t m = fin_set_cap - 1, i = fin_slot(o);
    while (fin_set[i] != o) {
        if (!fin_set[i]) return false;
        i = (i + 1) & m;
    }
    /* backward-shift deletion (linear probing) */
    for (size_t j = i;;) {
        j = (j + 1) & m;
        if (!fin_set[j]) break;
        size_t k = fin_slot(fin_set[j]);
        bool stays = i <= j ? (i < k && k <= j) : (i < k || k <= j);
        if (!stays) { fin_set[i] = fin_set[j]; i = j; }
    }
    fin_set[i] = NULL;
    return true;
}

static void own_forget(PObj *o) {
    /* finalizable: usually one of the latest (else it goes at the next fin_compact()) */
    size_t lim = n_final > 64 ? n_final - 64 : 0, i = n_final;
    while (i > lim && finalizable[i - 1] != o) i--;
    if (i > lim) {
        memmove(&finalizable[i - 1], &finalizable[i], (n_final - i) * sizeof(PObj *));
        n_final--;
    } else {
        n_final_stale++;
    }
    /* the candidate it was made as */
    uintptr_t h = HIDE(o);
    for (size_t k = n_cand; k > 0; k--)
        if (cand[k - 1].h == h) {
            memmove(&cand[k - 1], &cand[k], (n_cand - k) * sizeof(Cand));
            n_cand--;
            break;
        }
}

void phpn_gc_forget_finalizer(PObj *o) {
    if (gc_running || !fin_set_del(o)) return;
    own_forget(o);
    if (o->cls->flags & CLS_EAGER_DTOR) phpn_eager_live--;
}

void phpn_own_release(Value v) {
    if (v.t != T_OBJECT || gc_running || !fin_set_del(v.o)) {
        phpn_dtor_drop(v, true);
        return;
    }
    PObj *o = v.o;
    own_forget(o);
    if (o->cls->flags & CLS_EAGER_DTOR) phpn_eager_live--;
    /* as run_dtors(): a run inside the destructor only runs what was queued since it started */
    if (pend_owner >= phpn_depth) { pend_floor = 0; pend_owner = -1; }
    size_t saved = pend_floor;
    int saved_owner = pend_owner;
    pend_floor = n_pending;
    pend_owner = phpn_depth;
    call_dtor(o);
    pend_floor = saved;
    pend_owner = saved_owner;
    /* what it referenced (its properties) may have been held only by it */
    if (phpn_eager_live) phpn_dtor_drop_slow(v, true);
}

/* `new X(...);` of a class whose constructor does not let $this go: destructed at once */
void phpn_new_release(PClass *c, int argc, Value *argv) {
    Value o = phpn_new_own(c);
    if (c->ctor) c->ctor(o, c, argc, argv);
    phpn_own_release(o);
}

static void run_dtors(char *top) {
    size_t entry_done = n_done; /* a run inside a destructor keeps the outer run's */
    bool entry_cascade = cascade_req; /* (the destructor that runs it is not done yet) */
    cascade_req = false;
    clean_top = top;
    phpn_dtor_pending = 0;
    /* a run inside a destructor only runs what was queued since that destructor started; a run at a depth an
     * earlier run had (it was left by an exception) owns everything */
    if (pend_owner >= phpn_depth) { pend_floor = 0; pend_owner = -1; }
    size_t floor = pend_floor < n_pending ? pend_floor : n_pending;
    if (check_req) dtor_check();
    while (n_pending > floor) {
        PObj *o = pending[--n_pending];
        size_t saved = pend_floor;
        int saved_owner = pend_owner;
        pend_floor = n_pending;
        pend_owner = phpn_depth;
        call_dtor(o);
        if (n_done < MAX_DONE) done_h[n_done++] = HIDE(o);
        pend_floor = saved;
        pend_owner = saved_owner;
        clean_top = top;
        if (check_req || cascade_req) {
            cascade_top = true;
            dtor_check();
            cascade_top = false;
        }
    }
    clean_top = NULL;
    n_done = entry_done;
    cascade_req |= entry_cascade;
}

/* an exception: a run it leaves does not end normally (what it destructed is forgotten) */
void phpn_dtor_unwind(void) {
    n_done = 0;
    amb_lo = amb_hi = NULL;
    amb_exact = false;
    live_w = NULL;
    live_n = 0;
}

char *phpn_main_sp;

char *phpn_main_top;

/* System V x86-64 and AArch64 (Linux, Android, macOS, iOS): where the frame of a PHP function ends and where its
 * prologue saved its caller's callee-saved registers, from the unwind information of the instruction that called the
 * check, as Windows reads its own.
 * - ELF (Linux, Android): _Unwind_Find_FDE() (libgcc, LLVM libunwind) finds the function's FDE in .eh_frame.
 * - Mach-O (macOS, iOS): _dyld_find_unwind_sections() gives the image's __TEXT,__unwind_info (compact unwind) and
 *   __TEXT,__eh_frame. The function's compact encoding either describes a frame-pointer frame, decoded directly
 *   (cfi_compact(): what clang emits for most functions, with no FDE at all), or gives the offset of its FDE in
 *   __eh_frame (DWARF mode); a function that the compact table does not cover is searched for in __eh_frame.
 * An FDE's CIE and its instructions are run up to that instruction (a small interpreter of the rules that compilers
 * emit: a CFA of the stack or frame pointer plus an offset, registers saved at an offset of it). Anything else (an
 * expression, a register saved in another register, a frameless compact encoding, no unwind information: code built
 * without unwind tables) gives up: the frame is then scanned as it is (conservative). The result depends only on the
 * instruction, so it is cached by its address. */
#if !defined(_WIN32) && !defined(__EMSCRIPTEN__) && (defined(__x86_64__) || defined(__aarch64__)) \
    && !defined(PHPN_NO_CFI_FRAMES)
#define PHPN_CFI_FRAMES 1
#if defined(__APPLE__)
/* _dyld_find_unwind_sections() of <mach-o/dyld.h> (libSystem, macOS 10.6, iOS 3), declared under another name so that
 * no SDK header (nor a conflict with one) is involved */
struct phpn_unwind_sections {
    const void *mh; /* the image's mach_header: compact unwind function offsets are relative to it */
    const void *dwarf_section;
    uintptr_t dwarf_section_length;
    const void *compact_unwind_section;
    uintptr_t compact_unwind_section_length;
};
extern bool phpn_dyld_find_unwind_sections(void *addr, struct phpn_unwind_sections *info)
    __asm__("__dyld_find_unwind_sections");
#else
struct dwarf_eh_bases { void *tbase, *dbase, *func; };
extern const void *_Unwind_Find_FDE(const void *pc, struct dwarf_eh_bases *bases);
#endif
#if defined(__x86_64__)
#define CFI_SP 7  /* DWARF register numbers: rsp, rbp */
#define CFI_FP 6
#define CFI_NREG 17
#else
#define CFI_SP 31 /* sp, x29 */
#define CFI_FP 29
#define CFI_NREG 96 /* x0-x30, sp, v0-v31 (64-95) */
#endif
#define CFI_MAX_SAVED 24
typedef struct {
    uintptr_t ip;      /* the return address into the function (0: empty entry) */
    int8_t base;       /* the CFA is: 0 the stack pointer, 1 the frame pointer, plus off; -1: unknown */
    uint8_t n;         /* registers saved at CFA + saved[i] */
    int32_t off;
    int32_t fp_slot;   /* where the frame pointer is saved (CFA + fp_slot), INT32_MIN: not saved */
    int32_t saved[CFI_MAX_SAVED];
} CfiEntry;
#define CFI_CACHE 256
static CfiEntry cfi_cache[CFI_CACHE];

static uint64_t cfi_uleb(const uint8_t **p, const uint8_t *end) {
    uint64_t r = 0;
    unsigned s = 0;
    while (*p < end) {
        uint8_t b = *(*p)++;
        if (s < 64) r |= (uint64_t)(b & 0x7f) << s;
        s += 7;
        if (!(b & 0x80)) break;
    }
    return r;
}
static int64_t cfi_sleb(const uint8_t **p, const uint8_t *end) {
    int64_t r = 0;
    unsigned s = 0;
    uint8_t b = 0;
    while (*p < end) {
        b = *(*p)++;
        if (s < 64) r |= (int64_t)((uint64_t)(b & 0x7f) << s);
        s += 7;
        if (!(b & 0x80)) break;
    }
    if (s < 64 && (b & 0x40)) r |= -((int64_t)1 << s);
    return r;
}
/* skip a pointer of encoding enc (DW_EH_PE_*); false: an encoding this does not know */
static bool cfi_skip_ptr(const uint8_t **p, const uint8_t *end, uint8_t enc) {
    if (enc == 0xff) return true; /* omit */
    switch (enc & 0x0f) {
    case 0x00: *p += sizeof(void *); break;
    case 0x01: cfi_uleb(p, end); break;
    case 0x09: cfi_sleb(p, end); break;
    case 0x02: case 0x0a: *p += 2; break;
    case 0x03: case 0x0b: *p += 4; break;
    case 0x04: case 0x0c: *p += 8; break;
    default: return false;
    }
    return *p <= end;
}

typedef struct { int8_t kind; int32_t off; } CfiRule; /* kind: 0 not saved, 1 at CFA + off, 2 elsewhere (unknown) */
typedef struct { int cfa_reg; int64_t cfa_off; bool cfa_bad; CfiRule r[CFI_NREG]; } CfiRow;

/* run the instructions [p, end) up to the address target (loc: the address they start at; init: the CIE's rules,
 * NULL while running the CIE's); false: an instruction this does not know */
static bool cfi_run(const uint8_t *p, const uint8_t *end, uintptr_t loc, uintptr_t target, uint64_t code_al,
                    int64_t data_al, CfiRow *row, const CfiRow *init) {
    CfiRow stack[8];
    int depth = 0;
#define CFI_REG_OK(x) ((x) < CFI_NREG)
    while (p < end) {
        uint8_t op = *p++, lo = op & 0x3f;
        uint64_t reg, delta = 0;
        bool adv = false;
        switch (op >> 6) {
        case 1: delta = lo * code_al; adv = true; break; /* DW_CFA_advance_loc */
        case 2: /* DW_CFA_offset */
            reg = lo;
            {
                int64_t o = (int64_t)cfi_uleb(&p, end) * data_al;
                if (CFI_REG_OK(reg)) row->r[reg] = (CfiRule){1, (int32_t)o};
            }
            continue;
        case 3: /* DW_CFA_restore */
            if (CFI_REG_OK(lo)) row->r[lo] = init ? init->r[lo] : (CfiRule){0, 0};
            continue;
        default: break;
        }
        if (!adv) {
            switch (op) {
            case 0x00: break; /* nop */
            case 0x02: if (p + 1 > end) return false; delta = p[0] * code_al; p += 1; adv = true; break;
            case 0x03: { if (p + 2 > end) return false; uint16_t v; memcpy(&v, p, 2); p += 2; delta = v * code_al; adv = true; break; }
            case 0x04: { if (p + 4 > end) return false; uint32_t v; memcpy(&v, p, 4); p += 4; delta = v * code_al; adv = true; break; }
            case 0x05: { /* DW_CFA_offset_extended */
                reg = cfi_uleb(&p, end);
                int64_t o = (int64_t)cfi_uleb(&p, end) * data_al;
                if (CFI_REG_OK(reg)) row->r[reg] = (CfiRule){1, (int32_t)o};
                break;
            }
            case 0x11: { /* DW_CFA_offset_extended_sf */
                reg = cfi_uleb(&p, end);
                int64_t o = cfi_sleb(&p, end) * data_al;
                if (CFI_REG_OK(reg)) row->r[reg] = (CfiRule){1, (int32_t)o};
                break;
            }
            case 0x2f: { /* DW_CFA_GNU_negative_offset_extended */
                reg = cfi_uleb(&p, end);
                int64_t o = -(int64_t)cfi_uleb(&p, end) * data_al;
                if (CFI_REG_OK(reg)) row->r[reg] = (CfiRule){1, (int32_t)o};
                break;
            }
            case 0x06: /* DW_CFA_restore_extended */
                reg = cfi_uleb(&p, end);
                if (CFI_REG_OK(reg)) row->r[reg] = init ? init->r[reg] : (CfiRule){0, 0};
                break;
            case 0x07: case 0x08: /* DW_CFA_undefined, DW_CFA_same_value */
                reg = cfi_uleb(&p, end);
                if (CFI_REG_OK(reg)) row->r[reg] = (CfiRule){0, 0};
                break;
            case 0x09: /* DW_CFA_register */
                reg = cfi_uleb(&p, end);
                cfi_uleb(&p, end);
                if (CFI_REG_OK(reg)) row->r[reg] = (CfiRule){2, 0};
                break;
            case 0x14: case 0x15: /* DW_CFA_val_offset(_sf): the value is an address (CFA + n), not saved */
                reg = cfi_uleb(&p, end);
                if (op == 0x14) cfi_uleb(&p, end); else cfi_sleb(&p, end);
                if (CFI_REG_OK(reg)) row->r[reg] = (CfiRule){2, 0};
                break;
            case 0x10: case 0x16: { /* DW_CFA_expression, DW_CFA_val_expression */
                reg = cfi_uleb(&p, end);
                uint64_t n = cfi_uleb(&p, end);
                p += n;
                if (CFI_REG_OK(reg)) row->r[reg] = (CfiRule){2, 0};
                break;
            }
            case 0x0a: /* DW_CFA_remember_state */
                if (depth == 8) return false;
                stack[depth++] = *row;
                break;
            case 0x0b: /* DW_CFA_restore_state (the CFA rule too, as GCC's and LLVM's unwinders do) */
                if (depth == 0) return false;
                *row = stack[--depth];
                break;
            case 0x0c: /* DW_CFA_def_cfa */
                row->cfa_reg = (int)cfi_uleb(&p, end);
                row->cfa_off = (int64_t)cfi_uleb(&p, end);
                row->cfa_bad = false;
                break;
            case 0x12: /* DW_CFA_def_cfa_sf */
                row->cfa_reg = (int)cfi_uleb(&p, end);
                row->cfa_off = cfi_sleb(&p, end) * data_al;
                row->cfa_bad = false;
                break;
            case 0x0d: row->cfa_reg = (int)cfi_uleb(&p, end); break;     /* DW_CFA_def_cfa_register */
            case 0x0e: row->cfa_off = (int64_t)cfi_uleb(&p, end); break; /* DW_CFA_def_cfa_offset */
            case 0x13: row->cfa_off = cfi_sleb(&p, end) * data_al; break; /* DW_CFA_def_cfa_offset_sf */
            case 0x0f: { uint64_t n = cfi_uleb(&p, end); p += n; row->cfa_bad = true; break; } /* DW_CFA_def_cfa_expression */
            case 0x2e: cfi_uleb(&p, end); break; /* DW_CFA_GNU_args_size */
#if defined(__aarch64__)
            case 0x2d: break; /* DW_CFA_AARCH64_negate_ra_state (pointer authentication of the return address) */
#endif
            default: return false; /* (DW_CFA_set_loc and the vendor ones) */
            }
        }
        if (adv) {
            if (loc + delta > target) return true;
            loc += delta;
        }
    }
#undef CFI_REG_OK
    return p <= end;
}

/* read a pointer of encoding enc (DW_EH_PE_*: absolute or relative to its own address); false: an encoding this
 * does not know */
static bool cfi_read_ptr(const uint8_t **p, const uint8_t *end, uint8_t enc, uintptr_t *v) {
    const uint8_t *at = *p;
    uint64_t u;
    if (enc & 0x80) return false; /* (indirect, or omit) */
    switch (enc & 0x0f) {
    case 0x00: case 0x04: case 0x0c: if (end - at < 8) return false; memcpy(&u, at, 8); *p += 8; break;
    case 0x03: { if (end - at < 4) return false; uint32_t x; memcpy(&x, at, 4); u = x; *p += 4; break; }
    case 0x0b: { if (end - at < 4) return false; int32_t x; memcpy(&x, at, 4); u = (uint64_t)(int64_t)x; *p += 4; break; }
    case 0x02: { if (end - at < 2) return false; uint16_t x; memcpy(&x, at, 2); u = x; *p += 2; break; }
    case 0x0a: { if (end - at < 2) return false; int16_t x; memcpy(&x, at, 2); u = (uint64_t)(int64_t)x; *p += 2; break; }
    case 0x01: u = cfi_uleb(p, end); break;
    case 0x09: u = (uint64_t)cfi_sleb(p, end); break;
    default: return false;
    }
    switch (enc & 0x70) {
    case 0x00: break;
    case 0x10: u += (uintptr_t)at; break; /* DW_EH_PE_pcrel */
    default: return false;
    }
    *v = (uintptr_t)u;
    return *p <= end;
}

/* a CIE: its alignment factors, the encoding of its FDEs' addresses and its initial instructions [ins, end) */
typedef struct { const uint8_t *ins, *end; uint64_t code_al; int64_t data_al; uint8_t fde_enc; bool z; } CfiCie;
static bool cfi_cie(const uint8_t *cie, CfiCie *ci) {
    uint32_t clen;
    memcpy(&clen, cie, 4);
    if (clen == 0 || clen == 0xffffffffu) return false;
    const uint8_t *cend = cie + 4 + clen, *c = cie + 8;
    uint8_t ver = *c++;
    if (ver != 1 && ver != 3 && ver != 4) return false;
    const char *aug = (const char *)c;
    size_t alen = strnlen(aug, (size_t)(cend - c));
    c += alen + 1;
    if (ver == 4) c += 2; /* address size, segment selector size */
    ci->code_al = cfi_uleb(&c, cend);
    ci->data_al = cfi_sleb(&c, cend);
    if (ver == 1) c++; else cfi_uleb(&c, cend); /* the return address register */
    ci->fde_enc = 0; /* DW_EH_PE_absptr */
    ci->z = aug[0] == 'z';
    if (ci->z) {
        uint64_t n = cfi_uleb(&c, cend);
        const uint8_t *a = c, *aend = c + n;
        for (size_t i = 1; i < alen && a < aend; i++) {
            switch (aug[i]) {
            case 'R': ci->fde_enc = *a++; break;
            case 'L': a++; break;
            case 'P': { uint8_t enc = *a++; if (!cfi_skip_ptr(&a, aend, enc & 0x7f)) return false; break; }
            case 'S': case 'B': case 'G': break;
            default: i = alen; break; /* (the length tells where the data ends) */
            }
        }
        c = aend;
    } else if (alen) {
        return false;
    }
    ci->ins = c;
    ci->end = cend;
    return c <= cend;
}

/* fill e from the FDE at fde for the instruction pc; start: its function's first instruction (0: the FDE's own, which
 * must cover pc) */
static void cfi_fde(CfiEntry *e, const uint8_t *fde, uintptr_t start, uintptr_t pc) {
    uint32_t len32;
    memcpy(&len32, fde, 4);
    if (len32 == 0 || len32 == 0xffffffffu) return; /* (64-bit DWARF: not emitted for .eh_frame) */
    const uint8_t *fend = fde + 4 + len32, *p = fde + 4;
    int32_t cie_off;
    memcpy(&cie_off, p, 4);
    if (cie_off == 0) return; /* (a CIE) */
    const uint8_t *cie = p - cie_off;
    p += 4;
    CfiCie ci;
    if (!cfi_cie(cie, &ci)) return;
    /* the FDE: its start, its length, the augmentation data, the instructions */
    if (start) {
        if (!cfi_skip_ptr(&p, fend, ci.fde_enc) || !cfi_skip_ptr(&p, fend, ci.fde_enc & 0x0f)) return;
    } else {
        uintptr_t range;
        if (!cfi_read_ptr(&p, fend, ci.fde_enc, &start) || !cfi_read_ptr(&p, fend, ci.fde_enc & 0x0f, &range)) return;
        if (pc < start || pc - start >= range) return;
    }
    if (ci.z) { uint64_t n = cfi_uleb(&p, fend); p += n; }
    if (p > fend) return;
    static CfiRow init, row; /* (~1 KB on AArch64: not on the stack of the check) */
    memset(&init, 0, sizeof init);
    init.cfa_reg = -1;
    if (!cfi_run(ci.ins, ci.end, start, (uintptr_t)-1, ci.code_al, ci.data_al, &init, NULL)) return;
    row = init;
    if (!cfi_run(p, fend, start, pc, ci.code_al, ci.data_al, &row, &init)) return;
    if (row.cfa_bad || (row.cfa_reg != CFI_SP && row.cfa_reg != CFI_FP) || row.cfa_off <= 0 || row.cfa_off > (1 << 30)) return;
    int n = 0;
    for (int r = 0; r < CFI_NREG; r++) {
        if (row.r[r].kind == 2) return;
        if (row.r[r].kind == 1) {
            if (n == CFI_MAX_SAVED) return;
            if (r == CFI_FP) e->fp_slot = row.r[r].off;
            e->saved[n++] = row.r[r].off;
        }
    }
    e->n = (uint8_t)n;
    e->off = (int32_t)row.cfa_off;
    e->base = row.cfa_reg == CFI_SP ? 0 : 1;
}

#if defined(__APPLE__)
/* the FDE of the instruction pc in an __eh_frame section [s, s + n) (a linear search: its result is cached), NULL if
 * none */
static const uint8_t *cfi_scan(const uint8_t *s, size_t n, uintptr_t pc) {
    const uint8_t *p = s, *end = s + n;
    while (end - p >= 8) {
        uint32_t len;
        memcpy(&len, p, 4);
        if (len == 0 || len == 0xffffffffu || (size_t)(end - p) - 4 < len) return NULL; /* (the end, 64-bit DWARF) */
        const uint8_t *next = p + 4 + len;
        int32_t id;
        memcpy(&id, p + 4, 4);
        if (id > 0 && id <= p + 4 - s) { /* an FDE (0: a CIE), whose CIE comes before it */
            CfiCie ci;
            const uint8_t *q = p + 8;
            uintptr_t begin, range;
            if (cfi_cie(p + 4 - id, &ci) && cfi_read_ptr(&q, next, ci.fde_enc, &begin)
                && cfi_read_ptr(&q, next, ci.fde_enc & 0x0f, &range) && pc >= begin && pc - begin < range)
                return p;
        }
        p = next;
    }
    return NULL;
}

static bool cu_u32(const uint8_t *s, size_t n, size_t at, uint32_t *v) {
    if (at > n || n - at < 4) return false;
    memcpy(v, s + at, 4);
    return true;
}
static bool cu_u16(const uint8_t *s, size_t n, size_t at, uint16_t *v) {
    if (at > n || n - at < 2) return false;
    memcpy(v, s + at, 2);
    return true;
}

/* the compact unwind encoding of the function that holds the image offset off, from an __unwind_info section [s,
 * s + n) (<mach-o/compact_unwind_encoding.h>: a sorted first-level index of second-level pages, regular or
 * compressed); 0: none */
static uint32_t cu_find(const uint8_t *s, size_t n, uint32_t off) {
    uint32_t ver, common_at, common_n, index_at, index_n, f;
    if (!cu_u32(s, n, 0, &ver) || ver != 1 || !cu_u32(s, n, 4, &common_at) || !cu_u32(s, n, 8, &common_n)
        || !cu_u32(s, n, 20, &index_at) || !cu_u32(s, n, 24, &index_n) || index_n < 2)
        return 0;
    /* the first level: the last entry at or before off (the last entry only marks where the code ends) */
    size_t lo = 0, hi = index_n - 1;
    if (!cu_u32(s, n, index_at, &f) || off < f) return 0;
    if (!cu_u32(s, n, index_at + (size_t)hi * 12, &f) || off >= f) return 0;
    while (hi - lo > 1) {
        size_t mid = lo + (hi - lo) / 2;
        if (!cu_u32(s, n, index_at + mid * 12, &f)) return 0;
        if (f <= off) lo = mid; else hi = mid;
    }
    uint32_t first, page, kind;
    uint16_t ent_at, ent_n;
    if (!cu_u32(s, n, index_at + lo * 12, &first) || !cu_u32(s, n, index_at + lo * 12 + 4, &page) || page == 0
        || !cu_u32(s, n, page, &kind) || !cu_u16(s, n, (size_t)page + 4, &ent_at) || !cu_u16(s, n, (size_t)page + 6, &ent_n)
        || ent_n == 0)
        return 0;
    size_t base = (size_t)page + ent_at;
    if (kind == 2) { /* UNWIND_SECOND_LEVEL_REGULAR: {function offset, encoding} */
        lo = 0, hi = ent_n;
        while (hi - lo > 1) {
            size_t mid = lo + (hi - lo) / 2;
            if (!cu_u32(s, n, base + mid * 8, &f)) return 0;
            if (f <= off) lo = mid; else hi = mid;
        }
        uint32_t enc;
        if (!cu_u32(s, n, base + lo * 8, &f) || f > off || !cu_u32(s, n, base + lo * 8 + 4, &enc)) return 0;
        return enc;
    }
    if (kind == 3) { /* UNWIND_SECOND_LEVEL_COMPRESSED: an encoding index (8 bits) and a function offset (24 bits) */
        uint16_t enc_at, enc_n;
        if (!cu_u16(s, n, (size_t)page + 8, &enc_at) || !cu_u16(s, n, (size_t)page + 10, &enc_n)) return 0;
        lo = 0, hi = ent_n;
        while (hi - lo > 1) {
            size_t mid = lo + (hi - lo) / 2;
            if (!cu_u32(s, n, base + mid * 4, &f)) return 0;
            if (first + (f & 0xffffff) <= off) lo = mid; else hi = mid;
        }
        uint32_t enc;
        if (!cu_u32(s, n, base + lo * 4, &f) || first + (f & 0xffffff) > off) return 0;
        uint32_t idx = f >> 24;
        if (idx < common_n) return cu_u32(s, n, common_at + (size_t)idx * 4, &enc) ? enc : 0;
        idx -= common_n;
        if (idx >= enc_n) return 0;
        return cu_u32(s, n, (size_t)page + enc_at + (size_t)idx * 4, &enc) ? enc : 0;
    }
    return 0;
}

#if defined(__x86_64__)
#define CU_MODE_DWARF 0x04000000u /* UNWIND_X86_64_MODE_DWARF */
#else
#define CU_MODE_DWARF 0x03000000u /* UNWIND_ARM64_MODE_DWARF */
#endif
/* fill e from a compact unwind encoding that describes a frame-pointer frame; false: another kind (frameless, DWARF,
 * unknown bits: e is left as it was) */
static bool cfi_compact(CfiEntry *e, uint32_t enc) {
#if defined(__x86_64__)
    /* UNWIND_X86_64_MODE_RBP_FRAME: push rbp; mov rbp, rsp; the CFA is rbp + 16. Up to five callee-saved registers
     * (3 bits each, 0: none) are saved in consecutive slots from rbp - 8 * offset (UNWIND_X86_64_RBP_FRAME_OFFSET) */
    if ((enc & 0x0f000000u) != 0x01000000u || (enc & 0x00008000u)) return false;
    int n = 0;
    e->saved[n++] = -8;  /* the return address */
    e->saved[n++] = -16; /* the caller's rbp */
    int off = (int)(enc >> 16 & 0xff);
    uint32_t regs = enc & 0x7fff;
    for (int i = 0; i < 5; i++, regs >>= 3)
        if (regs & 7) e->saved[n++] = -16 - 8 * off + 8 * i;
#else
    /* UNWIND_ARM64_MODE_FRAME: x29 points to the frame record {x29, x30}; the CFA is x29 + 16. The register pairs
     * that the bits name (x19/x20 ... x27/x28, then d8/d9 ... d14/d15, 8 bytes each) are saved right below it */
    if ((enc & 0x0f000000u) != 0x04000000u || (enc & 0x00fff0e0u)) return false;
    int n = 0, at = -16;
    e->saved[n++] = -8;  /* x30 */
    e->saved[n++] = -16; /* the caller's x29 */
    for (int b = 0; b < 12; b++) {
        if (!(enc & (1u << b))) continue;
        e->saved[n++] = at -= 8;
        e->saved[n++] = at -= 8;
    }
#endif
    e->fp_slot = -16;
    e->n = (uint8_t)n;
    e->off = 16;
    e->base = 1;
    return true;
}

/* fill e for the instruction pc from the unwind sections of a Mach-O image (mh: its header) */
static void cfi_macho(CfiEntry *e, uintptr_t pc, const void *mh, const uint8_t *eh, size_t eh_n, const uint8_t *cu,
                      size_t cu_n) {
    uint32_t enc = cu && pc >= (uintptr_t)mh && pc - (uintptr_t)mh < 0xffffffffu
                       ? cu_find(cu, cu_n, (uint32_t)(pc - (uintptr_t)mh)) : 0;
    if ((enc & 0x0f000000u) == CU_MODE_DWARF) {
        uint32_t at = enc & 0xffffff;
        if (eh && at < eh_n && eh_n - at >= 8) cfi_fde(e, eh + at, 0, pc);
        return;
    }
    if (enc & 0x0f000000u) {
        cfi_compact(e, enc);
        return;
    }
    const uint8_t *fde = eh ? cfi_scan(eh, eh_n, pc) : NULL;
    if (fde) cfi_fde(e, fde, 0, pc);
}
#endif

/* fill e for the call that returns to ip (the cached entry of ip) */
static void cfi_lookup(CfiEntry *e, uintptr_t ip) {
    e->ip = ip;
    e->base = -1;
    e->n = 0;
    e->fp_slot = INT32_MIN;
    uintptr_t pc = ip - 1; /* (in the call instruction: the return address may start another function's code) */
#if defined(__APPLE__)
    struct phpn_unwind_sections us;
    if (!phpn_dyld_find_unwind_sections((void *)pc, &us)) return;
    cfi_macho(e, pc, us.mh, us.dwarf_section, us.dwarf_section_length, us.compact_unwind_section,
              us.compact_unwind_section_length);
#else
    struct dwarf_eh_bases bases;
    const uint8_t *fde = _Unwind_Find_FDE((const void *)pc, &bases);
    if (fde) cfi_fde(e, fde, (uintptr_t)bases.func, pc);
#endif
}

/* the PHP function that called the check: the return address into it, its stack pointer and its frame pointer at the
 * call (taken by the check's entry point, noinline, from its own frame) */
typedef struct { uintptr_t ip; char *sp, *fp; } CallSite;
#define CALL_SITE() ((CallSite){(uintptr_t)__builtin_return_address(0), (char *)__builtin_dwarf_cfa(), \
                                *(char **)__builtin_frame_address(0)})

/* [sp, returned) is the frame of the function at cs; keep_new: where it saved its caller's registers; NULL: unknown */
static char *cfi_frame(const CallSite *cs, char *sp, char *top) {
    CfiEntry *e = &cfi_cache[(cs->ip >> 2) * 0x9E3779B97F4A7C15ull >> 56 & (CFI_CACHE - 1)];
    if (e->ip != cs->ip) cfi_lookup(e, cs->ip);
    if (e->base < 0) return NULL;
    char *cfa;
    if (e->base == 1) {
        cfa = cs->fp + e->off;
    } else {
        /* the stack pointer at the call: the one the function passed (read just before it), when the CFA of the
         * check's entry point says the same (x86-64), or when the frame pointer is where the function saved its
         * caller's (AArch64: x29 points to the frame record) */
        cfa = sp + e->off;
#if defined(__x86_64__)
        if (cs->sp != sp) return NULL;
#else
        if (e->fp_slot == INT32_MIN || cfa + e->fp_slot != cs->fp) return NULL;
#endif
    }
    if (cfa <= sp || cfa > top) return NULL;
    for (int i = 0; i < e->n; i++) {
        char *a = cfa + e->saved[i];
        if (a < sp || a >= cfa) continue; /* (not in the region: scanned anyway) */
        if (n_keep_new == MAX_KEEP) return NULL;
        keep_new[n_keep_new++] = (uintptr_t)a;
    }
    return cfa;
}
#else
typedef struct { char dummy; } CallSite;
#define CALL_SITE() ((CallSite){0})
#endif

/* The part of the stack whose stale words a check from the PHP function whose stack pointer is sp does not count
 * (see amb_lo), NULL if none; *exact: only the live words count there (else only the stale words pointing to
 * candidates and dropped blocks do not).
 * - The main scope (depth 0, phpn_main() itself): exactly its frame, up to where main() called it (phpn_main_top);
 *   nothing else runs there.
 * - A function on Windows x64: exactly its frame, found with the unwind information, except the words where its
 *   prologue saved the caller's callee-saved registers (live values of the caller; PHPN_CLOBBER_SAVED() before
 *   the check makes it save all of them): keep_new.
 * - A function on WebAssembly: up to its caller's frame (when that is on the same stack, else the top of the
 *   stack), which may include the runtime's frames when the runtime called it: fuzzy.
 * - A function on System V x86-64 or AArch64 (Linux, Android, macOS, iOS): exactly its frame, found with the DWARF
 *   call frame information or, on Mach-O, the compact unwind encoding (cfi_frame()), except the words where its
 *   prologue saved the caller's callee-saved registers (all of them, as on Windows): keep_new. cs: where the check
 *   was called from.
 * - Other native code (32-bit, code without unwind tables, a frame cfi_frame() cannot place): none, the frame is
 *   scanned as it is. */
#if defined(_WIN32) && defined(__x86_64__)
/* One frame up from ctx (at a call in the body of the function fe describes), from its unwind codes: the caller's
 * rip and rsp, the callee-saved registers restored and where the prologue saved them (cp). Not RtlVirtualUnwind():
 * GCC may set the frame pointer early in a prologue (push rbp; mov rsp, rbp; then the pushes and the allocation, as
 * in a function that calls setjmp) with the offsets of the saved registers from the final stack pointer, while the
 * unwinder takes them from the frame pointer (a frame offset of 0): it reads past the frame (beyond the top of a
 * fiber's stack: a crash) and places the caller's frame wrong. Here the prologue is replayed in order from the
 * function's entry, which places every operation whatever the order. False: not sure (chained unwind information,
 * a machine frame, inside the prologue, a slot outside [ctx->Rsp, top)). */
static bool win_unwind(DWORD64 base, PRUNTIME_FUNCTION fe, CONTEXT *ctx, KNONVOLATILE_CONTEXT_POINTERS *cp, char *top) {
    const uint8_t *ui = (const uint8_t *)(uintptr_t)(base + fe->UnwindData);
    unsigned flags = ui[0] >> 3, prolog = ui[1], ncodes = ui[2], freg = ui[3] & 15, foff = ui[3] >> 4;
    if (flags & 4 /* UNW_FLAG_CHAININFO */ || ctx->Rip - (base + fe->BeginAddress) < prolog) return false;
    const uint16_t *codes = (const uint16_t *)(ui + 4);
    /* the operations, latest first; then replayed from the entry (offsets from the stack pointer at entry, where
     * the return address is) */
    struct { unsigned op, info; uint32_t arg; } ops[64];
    int n = 0;
    for (unsigned i = 0; i < ncodes && n < 64;) {
        unsigned op = (codes[i] >> 8) & 15, info = codes[i] >> 12;
        uint32_t arg = 0;
        switch (op) {
        case 0: case 2: case 3: i += 1; break;                              /* PUSH_NONVOL, ALLOC_SMALL, SET_FPREG */
        case 1: if (info) { arg = codes[i + 1] | (uint32_t)codes[i + 2] << 16; i += 3; } /* ALLOC_LARGE */
                else { arg = (uint32_t)codes[i + 1] * 8; i += 2; } break;
        case 4: arg = (uint32_t)codes[i + 1] * 8; i += 2; break;            /* SAVE_NONVOL */
        case 5: arg = codes[i + 1] | (uint32_t)codes[i + 2] << 16; i += 3; break; /* SAVE_NONVOL_FAR */
        case 8: arg = (uint32_t)codes[i + 1] * 16; i += 2; break;           /* SAVE_XMM128 */
        case 9: arg = codes[i + 1] | (uint32_t)codes[i + 2] << 16; i += 3; break; /* SAVE_XMM128_FAR */
        default: return false;                                              /* PUSH_MACHFRAME, ... */
        }
        ops[n].op = op;
        ops[n].info = info;
        ops[n++].arg = arg;
    }
    long long rsp = 0, fp = 0, reg[16], xmm[16];
    bool has_fp = false;
    for (int r = 0; r < 16; r++) reg[r] = xmm[r] = 1; /* (1: not saved) */
    for (int k = n - 1; k >= 0; k--) {
        switch (ops[k].op) {
        case 0: rsp -= 8; reg[ops[k].info] = rsp; break;
        case 1: rsp -= ops[k].arg; break;
        case 2: rsp -= ops[k].info * 8 + 8; break;
        case 3: fp = rsp + foff * 16; has_fp = true; break;
        case 4: case 5: reg[ops[k].info] = rsp + ops[k].arg; break;
        case 8: case 9: xmm[ops[k].info] = rsp + ops[k].arg; break;
        }
    }
    DWORD64 *gpr = &ctx->Rax; /* Rax, Rcx, Rdx, Rbx, Rsp, Rbp, Rsi, Rdi, R8 ... R15: the unwind codes' numbering */
    if (has_fp != (freg != 0)) return false;
    DWORD64 entry = has_fp ? gpr[freg] - (DWORD64)fp : ctx->Rsp - (DWORD64)rsp;
    if (entry < ctx->Rsp || entry + 8 > (DWORD64)(uintptr_t)top) return false;
    for (int r = 0; r < 16; r++) {
        if (reg[r] != 1 && (entry + reg[r] < ctx->Rsp || entry + reg[r] + 8 > entry)) return false;
        if (xmm[r] != 1 && (entry + xmm[r] < ctx->Rsp || entry + xmm[r] + 16 > entry)) return false;
    }
    memset(cp, 0, sizeof *cp);
    for (int r = 0; r < 16; r++) {
        if (reg[r] != 1 && r != 4) {
            cp->IntegerContext[r] = (PDWORD64)(uintptr_t)(entry + reg[r]);
            gpr[r] = *cp->IntegerContext[r];
        }
        if (xmm[r] != 1) {
            cp->FloatingContext[r] = (PM128A)(uintptr_t)(entry + xmm[r]);
            memcpy(&(&ctx->Xmm0)[r], cp->FloatingContext[r], 16);
        }
    }
    ctx->Rip = *(DWORD64 *)(uintptr_t)entry;
    ctx->Rsp = entry + 8;
    return true;
}
#endif

static char *frame_top_above(char *sp, bool *exact, const CallSite *cs) {
    (void)cs;
    n_keep_new = 0;
    char *top = phpn_cur_gen ? phpn_cur_gen->stack_top : (char *)stack_bottom;
    if (phpn_depth == 0 && sp == phpn_main_sp) {
        /* (not code of the main scope in a function of its own: an include or eval() compiled apart) */
        *exact = true;
        return phpn_main_top && phpn_main_top > sp && phpn_main_top <= top ? phpn_main_top : NULL;
    }
    *exact = false;
#if defined(_WIN32) && defined(__x86_64__)
    /* the unwind information tells where its frame ends and where its prologue saved the caller's registers (all
     * of them: PHPN_CLOBBER_SAVED() before the check); the rest of the frame is its own: only the live words count */
    CONTEXT ctx;
    RtlCaptureContext(&ctx);
    for (int depth = 0; depth < 64 && (char *)ctx.Rsp <= sp; depth++) {
        DWORD64 base = 0, est = 0;
        PRUNTIME_FUNCTION fe = RtlLookupFunctionEntry(ctx.Rip, &base, NULL);
        if (!fe) return NULL;
        bool here = (char *)ctx.Rsp == sp;
        KNONVOLATILE_CONTEXT_POINTERS cp;
        (void)est;
        if (!win_unwind(base, fe, &ctx, &cp, top)) return NULL;
        if (!here) continue;
        char *hi = (char *)ctx.Rsp; /* the caller's stack pointer (the return address is below it) */
        if (hi <= sp || hi > top) return NULL;
        for (int r = 0; r < 16; r++) {
            uintptr_t a = (uintptr_t)cp.IntegerContext[r];
            if (a && a >= (uintptr_t)sp && a < (uintptr_t)hi && n_keep_new < MAX_KEEP) keep_new[n_keep_new++] = a;
        }
        for (int r = 0; r < 16; r++) {
            uintptr_t a = (uintptr_t)cp.FloatingContext[r];
            if (a && a >= (uintptr_t)sp && a < (uintptr_t)hi && n_keep_new + 2 <= MAX_KEEP) {
                keep_new[n_keep_new++] = a;
                keep_new[n_keep_new++] = a + 8;
            }
        }
        *exact = true;
        return hi;
    }
    return NULL;
#elif defined(__EMSCRIPTEN__)
    int i = phpn_depth - 2;
    char *c = i >= 0 ? phpn_frames[i].sp : phpn_main_sp;
    if (c && c > sp && c < top) return c;
    return top;
#elif defined(PHPN_CFI_FRAMES)
    char *hi = cfi_frame(cs, sp, top);
    if (!hi) {
        n_keep_new = 0;
        return NULL;
    }
    *exact = true;
    return hi;
#else
    return NULL;
#endif
}

/* run_dtors() with what [amb_lo, amb_hi) and live_w say (NULL: nothing, the frames are scanned as they are) */
#define WITH_AMB(lo_, hi_, ex_, lw_, ln_, ...) do { \
        char *slo_ = amb_lo, *shi_ = amb_hi; bool sex_ = amb_exact; const uintptr_t *slw_ = live_w; size_t sln_ = live_n; \
        uintptr_t skeep_[MAX_KEEP]; int snkeep_ = n_keep; memcpy(skeep_, keep_a, sizeof skeep_); \
        amb_hi = (hi_); amb_lo = amb_hi ? (lo_) : NULL; amb_exact = (ex_); live_w = (lw_); live_n = (ln_); \
        n_keep = amb_lo ? n_keep_new : 0; memcpy(keep_a, keep_new, (size_t)n_keep * sizeof(uintptr_t)); n_keep_new = 0; \
        __VA_ARGS__; \
        amb_lo = slo_; amb_hi = shi_; amb_exact = sex_; live_w = slw_; live_n = sln_; \
        n_keep = snkeep_; memcpy(keep_a, skeep_, sizeof skeep_); \
    } while (0)

void phpn_run_dtors(void) { WITH_AMB(NULL, NULL, false, NULL, 0, run_dtors(NULL)); }

/* from generated code (PHPN_LIVE_CHECK()): sp is its stack pointer, live what its frame holds alive */
__attribute__((noinline)) void phpn_run_dtors_live(char *sp, const uintptr_t *live, size_t n) {
#if defined(__EMSCRIPTEN__) || defined(__x86_64__) || defined(__aarch64__)
    bool ex;
    CallSite cs = CALL_SITE();
    char *hi = frame_top_above(sp, &ex, &cs);
    WITH_AMB(sp, hi, ex, live, n, run_dtors(sp));
#else
    (void)sp; (void)live; (void)n;
    phpn_run_dtors();
#endif
}

/* from generated code after PHPN_CLOBBER_SAVED(): the caller's frame ends where this one's begins (its CFA) */
__attribute__((noinline)) void phpn_run_dtors_clean(void) {
#if defined(__EMSCRIPTEN__) || !(defined(__x86_64__) || defined(__aarch64__))
    WITH_AMB(NULL, NULL, false, NULL, 0, run_dtors(NULL));
#else
    WITH_AMB(NULL, NULL, false, NULL, 0, run_dtors((char *)__builtin_dwarf_cfa()));
#endif
}

/* gc_collect_cycles(): a full collection that also destructs and frees garbage cycles; their objects and arrays.
 * top: the frame of the generated code that called it (phpn_gc_collect_cycles_clean()), or NULL */
static size_t collect_cycles(char *top) {
    if (phpn_dtor_pending) run_dtors(top);
    cycles_found = 0;
    clear_dead_stack();
    fin_mode = FIN_CYCLES;
    scan_from = top;
    ign_begin();
    phpn_gc_collect();
    ign_on = false;
    scan_from = NULL;
    fin_mode = FIN_REGULAR;
    size_t n = cycles_found;
    if (n_pending) {
        /* PHP frees the cycles after their destructors, in the same run: a collection that is not counted, so
         * that the next gc_collect_cycles() does not count them again (their stale copies do not count either) */
        uintptr_t q[MAX_DROPPED];
        size_t nq = 0;
        for (size_t i = n_pending; i-- > 0 && nq < MAX_DROPPED;) q[nq++] = HIDE(pending[i]);
        run_dtors(top);
        for (size_t i = 0; i < nq; i++) {
            drop_h[drop_pos++ % MAX_DROPPED] = q[i];
            if (n_drop < MAX_DROPPED) n_drop++;
        }
        clear_dead_stack();
        scan_from = top;
        ign_begin();
        phpn_gc_collect();
        ign_on = false;
        scan_from = NULL;
    }
    run_dtors(top);
    return n;
}

size_t phpn_gc_collect_cycles(void) {
    size_t n;
    WITH_AMB(NULL, NULL, false, NULL, 0, n = collect_cycles(NULL));
    return n;
}

/* a direct call from generated code after PHPN_CLOBBER_SAVED() (see phpn_run_dtors_clean()) */
__attribute__((noinline)) size_t phpn_gc_collect_cycles_clean(void) {
    size_t n;
#if defined(__EMSCRIPTEN__) || !(defined(__x86_64__) || defined(__aarch64__))
    WITH_AMB(NULL, NULL, false, NULL, 0, n = collect_cycles(NULL));
#else
    WITH_AMB(NULL, NULL, false, NULL, 0, n = collect_cycles((char *)__builtin_dwarf_cfa()));
#endif
    return n;
}

/* the same with what the caller's frame holds alive (PHPN_GC_CYCLES_L(), see phpn_run_dtors_live()) */
__attribute__((noinline)) size_t phpn_gc_collect_cycles_live(char *sp, const uintptr_t *live, size_t n) {
    size_t r;
#if defined(__EMSCRIPTEN__) || defined(__x86_64__) || defined(__aarch64__)
    bool ex;
    CallSite cs = CALL_SITE();
    char *hi = frame_top_above(sp, &ex, &cs);
    WITH_AMB(sp, hi, ex, live, n, r = collect_cycles(sp));
#else
    (void)sp; (void)live; (void)n;
    r = phpn_gc_collect_cycles();
#endif
    return r;
}

/* the program's global variables, in the order of PHP's symbol table: at the end, the objects they hold alone are
 * destructed first, from the last variable to the first */
static Value **globals;
static size_t n_globals, cap_globals;
void phpn_gc_add_global(Value *slot) {
    phpn_gc_add_root(slot, sizeof(Value));
    if (n_globals == cap_globals) { cap_globals = cap_globals ? cap_globals * 2 : 64; globals = xrealloc(globals, cap_globals * sizeof(Value *)); }
    globals[n_globals++] = slot;
}

/* does the value reach an object whose destructor is still to run (or may it: false only when the walk saw all) */
static bool reaches_dtor(Value v) {
    void *seen[WALK_MAX];
    int nseen = 0;
    bool found = false;
    size_t saved_n = n_cand;
    bool saved_over = cand_overflow;
    bool all = walk_drop(v, 0, seen, &nseen, &found);
    n_cand = saved_n; /* (walk_drop adds candidates) */
    cand_overflow = saved_over;
    return found || !all;
}

/* PHP's shutdown_destructors(): a global variable holding an object no one else references releases it (its
 * destructor, then what it referenced), from the last variable to the first, until a pass releases nothing */
static __attribute__((noinline)) bool release_global(Value *slot, char *top) {
    Value v = *slot;
    if (v.t != T_OBJECT && v.t != T_CLOSURE) return false;
    if (!reaches_dtor(v)) return false;
    uintptr_t h = HIDE(v.p);
    uint32_t t = v.t;
    v = PHPN_NULL;
    *slot = PHPN_NULL;
    n_cand = 0;
    cand_overflow = false;
    /* released when the collection found it free: queued (it has a destructor) or peeled (it has none) */
    probe_h = h;
    probe_state = 0;
    clear_dead_stack();
    fin_mode = FIN_EAGER;
    scan_from = top;
    phpn_gc_collect();
    scan_from = NULL;
    fin_mode = FIN_REGULAR;
    int state = probe_state;
    probe_h = 0;
    if (state == 2) { phpn_run_dtors(); return true; }
    Value r;
    r.t = t;
    r.len = 0;
    r.p = (Value *)(void *)UNHIDE(h);
    *slot = r;
    return false;
}

static int cmp_obj_id_desc(const void *a, const void *b) {
    uint32_t x = (*(PObj *const *)a)->id, y = (*(PObj *const *)b)->id;
    return x > y ? -1 : x < y;
}

static void shutdown_dtors(char *top);

/* ex gets prev as the end of its chain of previous exceptions (unless prev is in it already) */
void phpn_exception_chain(Value ex, Value prev) {
    if (ex.t != T_OBJECT || prev.t != T_OBJECT || ex.o == prev.o || phpn_is_unwind_exit(ex) || phpn_is_unwind_exit(prev)) return;
    for (Value a = prev; a.t == T_OBJECT;) { /* ex is in prev's chain already: nothing to add */
        if (a.o == ex.o) return;
        PClass *b = phpn_instanceof_cls(a.o->cls, &cls_Exception) ? &cls_Exception : &cls_Error;
        a = phpn_prop_get_quiet(a, "previous", 8, NULL, b);
    }
    Value e = ex;
    for (int n = 0; n < 10000; n++) {
        PClass *b = phpn_instanceof_cls(e.o->cls, &cls_Exception) ? &cls_Exception : &cls_Error;
        Value p = phpn_prop_get_quiet(e, "previous", 8, NULL, b);
        if (p.t != T_OBJECT) {
            *phpn_prop_w(e, "previous", 8, NULL, b) = prev;
            return;
        }
        if (p.o == prev.o) return;
        e = p;
    }
}

__attribute__((noinline)) void phpn_gc_shutdown(void) {
    static bool done;
    if (done) return;
    done = true;
    /* the script ended (phpn_main() returned: main() cleared phpn_main_sp): the frames below main()'s are runtime
     * frames over the dead ones of the script (stale words) */
    char *main_top = !phpn_main_sp ? phpn_main_top : NULL;
    (void)main_top;
    phpn_main_sp = phpn_main_top = NULL;
    /* the frames below this one's are dead script code (or, after exit(), the frames calling it): a variable is
     * released when nothing above this frame and no root holds it (the callers' registers are saved below it) */
#ifdef __EMSCRIPTEN__
    /* the web: no frame address to start from, and the wasm locals are scanned conservatively; the script has
     * ended (or exit() ends it), so the probes look at the roots and the heap only */
    char *top = (char *)stack_bottom;
#elif !(defined(__x86_64__) || defined(__aarch64__))
    char *top = NULL;
#else
    char *top = (char *)__builtin_dwarf_cfa();
    if (main_top && main_top > top && main_top <= (char *)stack_bottom) top = main_top;
#endif
    if (gc_stats_on()) {
        if (n_pauses) qsort(gc_pauses, n_pauses, sizeof(double), cmp_double);
        /* nearest rank: the smallest pause that at least p% of the pauses do not exceed */
        double p50 = n_pauses ? gc_pauses[(n_pauses + 1) / 2 - 1] : 0, p99 = n_pauses ? gc_pauses[(n_pauses * 99 + 99) / 100 - 1] : 0;
        fprintf(stderr, "[gc] runs=%zu time=%.1fms max_pause=%.2fms avg_pause=%.2fms live=%zuKB peak=%zuKB pages=%zu large=%zu"
                " p50=%.2fms p99=%.2fms mark=%.1fms\n",
                phpn_gc_runs, gc_secs * 1e3, gc_max_pause * 1e3, n_pauses ? gc_secs * 1e3 / (double)n_pauses : 0.0,
                live_bytes >> 10, peak_bytes >> 10, n_pages, n_large, p50 * 1e3, p99 * 1e3, gc_mark_secs * 1e3);
#ifdef INC_GC
        if (n_inc)
            fprintf(stderr, "[gc] incremental: collections=%zu steps=%zu max_step=%.2fms max_final=%.2fms traps=%zu\n", n_inc,
                    n_steps, gc_max_step * 1e3, gc_max_remark * 1e3, n_faults);
        if (n_minor)
            fprintf(stderr, "[gc] generational: minor=%zu major=%zu max_minor=%.2fms promoted=%zuKB traps=%zu\n", n_minor,
                    n_major, gc_max_minor * 1e3, promoted_bytes >> 10, n_faults);
        if (n_auto_on)
            fprintf(stderr, "[gc] auto: generational from %zu full collection(s), back to stop-the-world %zu time(s) "
                    "(%zu at a major collection that freed what was promoted), %zu nurseries promoted whole\n", n_auto_on,
                    n_auto_off, n_auto_promo, n_bulk);
#endif
    }
    phpn_run_dtors();
    /* the script is over: what runs from here is called by the engine ("[internal function]" in a stack trace) */
    phpn_line = 0;
    /* an exception out of a destructor does not stop the others (PHP's zend_objects_destroy_object()): a later one
     * gets it as its previous exception, and the last is reported as uncaught when they are done */
    static Value pending_ex; /* (a root: the collections of the destructors that follow must keep it) */
    phpn_gc_add_root(&pending_ex, sizeof pending_ex);
    for (;;) {
        PTry tr;
        PHPN_TRY(tr);
        if (PHPN_SETJMP(tr.jb) == 0) {
            shutdown_dtors(top);
            phpn_try_top = tr.prev;
            break;
        }
        phpn_try_top = tr.prev;
        Value e = phpn_exception;
        if (pending_ex.t == T_OBJECT) phpn_exception_chain(e, pending_ex);
        pending_ex = e;
    }
    if (pending_ex.t == T_OBJECT) { /* uncaught: reported, the program ends */
        phpn_try_top = NULL;
        phpn_throw(pending_ex);
    }
}

static __attribute__((noinline)) void shutdown_dtors(char *top) {
    /* the global variables, last to first, while a pass releases something */
    if (phpn_eager_live && stack_bottom && !gc_running) {
        bool again = true;
        while (again && phpn_eager_live) {
            again = false;
            for (size_t i = n_globals; i-- > 0;)
                if (release_global(globals[i], top)) again = true;
        }
    }
    phpn_run_dtors();
    /* then every object whose destructor has not run, in creation order (PHP's zend_objects_store_call_destructors) */
    n_cand = 0;
    cand_overflow = false;
    phpn_dtor_watch = 0;
    fin_compact();
    while (n_final) {
        /* queued together, the oldest on top (the pending stack keeps them from being collected) */
        qsort(finalizable, n_final, sizeof(PObj *), cmp_obj_id_desc);
        for (size_t i = 0; i < n_final; i++) {
            if (finalizable[i]->cls->flags & CLS_EAGER_DTOR) phpn_eager_live--;
            pending_push(finalizable[i], true);
        }
        n_final = 0;
        fin_set_rebuild();
        phpn_run_dtors();
    }
}

/* ---------------- statistics ---------------- */

size_t phpn_gc_live(void) { return live_bytes; }
size_t phpn_gc_peak(void) { return peak_bytes; }
void phpn_gc_reset_peak(void) { peak_bytes = live_bytes; }
void phpn_gc_enable(bool on) { gc_disabled = on ? 0 : 1; }
bool phpn_gc_enabled(void) { return !gc_disabled; }

/* whether p points into a block of the collected heap (not the C stack or static data) */
bool phpn_gc_contains(const void *p) {
    uintptr_t w = (uintptr_t)p;
    if (w < heap_lo || w >= heap_hi) return false;
    return page_find(w) != NULL || large_find(w) != NULL;
}
