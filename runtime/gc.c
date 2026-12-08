/*
 * phpn memory manager: conservative mark & sweep GC.
 *
 *  - Small blocks (<= 2048 bytes) live in 64 KB pages, by size class.
 *  - Large blocks are separate (malloc), in a list sorted by address.
 *  - Roots: registered global variables, the C stack and registers.
 *  - "Atomic" blocks (string bytes, index tables) are not scanned.
 *  - Interior pointers (into the middle of a block) also keep the block alive.
 *  - __destruct: garbage objects found by the GC run at the start of the next statement, the rest at program exit.
 *  - Incremental mode (PHPN_GC=incremental, native targets): marking is spread over small steps taken while the
 *    program allocates. Stores into the heap are tracked with page protection (a virtual-memory write barrier, see
 *    "incremental marking" below), and a short final pause rescans the roots and the pages written meanwhile.
 */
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
    uint8_t kind;      /* K_SCAN, K_ATOMIC or K_ENTRIES */
    uint32_t inv;      /* ceil(2^32 / size): offset / size as a multiply (exact for offsets < 64 KB) */
    uint32_t cursor;   /* word (64 bits) where the free-block search starts */
    uint32_t nwords;
    struct Page *next_avail; /* list of pages with free space */
    bool in_avail;
    uint16_t prot;     /* incremental marking: the grains (PAGE_SIZE / grain_size each) that are write-protected */
    uint64_t alloc_bits[PAGE_SIZE / 16 / 64];
    uint64_t mark_bits[PAGE_SIZE / 16 / 64];
} Page;

/* aligned: the block has whole OS pages to itself (it can be write-protected); prot: it is write-protected */
/* aligned: the block has whole OS pages to itself, so it can be write-protected (incremental marking), grain by
 * grain; gprot: a bit per grain of the block, set while the grain is protected (NULL: none ever was) */
typedef struct { char *start; size_t size; uint8_t kind; bool marked, aligned; uint64_t *gprot; } Large;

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
enum { K_SCAN, K_ATOMIC, K_ENTRIES, N_KINDS }; /* block contents: scanned word by word / no pointers / PEntry[] */
static Page *avail[N_CLASSES][N_KINDS];

static Large *larges;
static size_t n_large, cap_large;

static uintptr_t heap_lo = UINTPTR_MAX, heap_hi = 0;

typedef struct { void *p; size_t n; } Root;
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
 * write-protects are contiguous and a whole run of them is protected with one system call. */
#define CHUNK_PAGES 32
static char *chunk_next[2], *chunk_end[2];

static char *page_memory(int atomic) {
    if (chunk_next[atomic] == chunk_end[atomic]) {
        void *mem = NULL;
        if (posix_memalign(&mem, PAGE_SIZE, PAGE_SIZE * CHUNK_PAGES) != 0) oom(PAGE_SIZE * CHUNK_PAGES);
        chunk_next[atomic] = mem;
        chunk_end[atomic] = chunk_next[atomic] + PAGE_SIZE * CHUNK_PAGES;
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
static size_t os_page = 4096;  /* the OS page size (protection unit) */
static bool large_align;       /* scanned large blocks get whole OS pages, so they can be write-protected */
static long prot_segments;     /* runs of write-protected memory (each may cost the kernel up to two mappings) */
static bool inc_active; /* an incremental collection is in progress */
#define GC_UNUSED __attribute__((unused)) /* used by the incremental mode only (not built for WebAssembly) */
static GC_UNUSED bool inc_mode;   /* PHPN_GC=incremental */
static GC_UNUSED bool inc_ok = true; /* page protection works here */
static GC_UNUSED size_t inc_early = 4; /* PHPN_GC_EARLY */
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
    free(l->start);
}

static void *large_alloc(size_t n, int kind) {
    char *p;
    bool aligned = false;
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
    larges[i] = (Large){p, n, (uint8_t)kind, false, aligned, NULL};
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

static __attribute__((noinline)) void *gc_alloc_slow(size_t need, int kind, int cls) {
    void *p;
    if (cls < 0) {
        p = large_alloc(need, kind);
        live_bytes += large_find((uintptr_t)p)->size;
    } else {
        Page *pg = avail[cls][kind];
        while (pg && pg->nfree == 0) { pg->in_avail = false; pg = pg->next_avail; }
        if (!pg) { pg = new_page(cls, kind); pg->in_avail = true; pg->next_avail = NULL; }
        avail[cls][kind] = pg;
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
    /* not for blocks with whole OS pages (libc realloc keeps no alignment), nor for scanned blocks during an
     * incremental collection (the old block must stay until it ends): those take the copying path below */
    if (l && (uintptr_t)l->start == (uintptr_t)p && class_of(n + SLACK) < 0 && !l->aligned && !(inc_active && l->kind != K_ATOMIC)) {
        size_t need = n + SLACK;
        maybe_collect(need > l->size ? need - l->size : 0);
        l = large_find((uintptr_t)p); /* the GC may have changed the table */
        if (inc_active && l->kind != K_ATOMIC) goto copy; /* an incremental collection has just started */
        int at = l->kind;
        size_t oldsz = l->size;
        size_t i = (size_t)(l - larges);
        memmove(&larges[i], &larges[i + 1], (n_large - i - 1) * sizeof(Large));
        n_large--;
        char *q = realloc(p, need);
        if (!q) oom(need);
        if (at != K_ATOMIC && need > oldsz) memset(q + oldsz, 0, need - oldsz);
        size_t k = large_search((uintptr_t)q);
        memmove(&larges[k + 1], &larges[k], (n_large - k) * sizeof(Large));
        larges[k] = (Large){q, need, (uint8_t)at, false, false, NULL};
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
    roots[n_roots++] = (Root){p, n};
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
        if (pg->kind != K_ATOMIC) push_range(ms, pg->base + idx * pg->size, pg->kind == K_ENTRIES ? pg->size | ENTRIES_FLAG : pg->size);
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
#define PREFETCH_Q 8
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

/* current stack + the chain of callers that resumed generators */
NO_ASAN __attribute__((noinline)) static void scan_stack(void) {
    volatile char here;
    PGen *g = phpn_cur_gen;
    if (!g) { scan_between((char *)&here, (char *)stack_bottom); return; }
    scan_between((char *)&here, g->stack_top);
    for (; g; g = g->caller_gen)
        scan_between((char *)g->caller_sp, g->caller_gen ? g->caller_gen->stack_top : (char *)stack_bottom);
}

/* scan the stacks of live suspended generators (sitting at a yield) — until a fixed point */
static void scan_suspended_gens(void) {
    for (size_t i = 0; i < phpn_n_gens; i++) phpn_gens[i]->scanned = false;
    bool changed = true;
    while (changed) {
        changed = false;
        for (size_t i = 0; i < phpn_n_gens; i++) {
            PGen *g = phpn_gens[i];
            if (g->scanned || g->state != 1 /* SUSPENDED */ || !is_marked(g)) continue;
            g->scanned = true;
            scan_between((char *)g->sp, g->stack_top);
            drain();
            changed = true;
        }
    }
    /* drop garbage generators from the list (they are freed in sweep) */
    size_t j = 0;
    for (size_t i = 0; i < phpn_n_gens; i++) {
        PGen *g = phpn_gens[i];
        if (is_marked(g) || g == phpn_cur_gen) phpn_gens[j++] = g;
#if defined(__EMSCRIPTEN__) && defined(PHPN_WEB_JSPI)
        else { void phpn_jspi_gen_free(void *); if (g->state == 1 /* SUSPENDED */) phpn_jspi_gen_free(g); }
#elif defined(__EMSCRIPTEN__)
        else { free(g->fiber); free(g->caller_fiber); }
#endif
    }
    phpn_n_gens = j;
}

/* ---------------- sweep ---------------- */

static size_t sweep(void) {
    size_t freed = 0;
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
            pg->mark_bits[w] = 0;
            nfree += (uint32_t)__builtin_popcountll(~pg->alloc_bits[w]);
        }
        pg->nfree = nfree;
        pg->cursor = 0;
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
            larges[i].marked = false;
            larges[j++] = larges[i];
        } else {
            live_bytes -= larges[i].size;
            large_release(&larges[i]);
            freed++;
        }
    }
    n_large = j;
    return freed;
}

#ifdef __EMSCRIPTEN__
/* WebAssembly: pointers can live in wasm locals, invisible in linear memory. With ASYNCIFY, emscripten_scan_registers
 * unwinds the stack, which writes every live local into an asyncify buffer, and hands us that buffer to scan.
 * Suspended generators (fibers) and the callers of running generators keep their locals in their own buffers.
 * Builds without ASYNCIFY (programs that never block, and --jspi) spill the locals to the C stack instead. */
static void scan_asyncify_cb(void *begin, void *end) { scan_between((char *)begin, (char *)end); }

static void scan_fiber_buffer(void *fiber) {
    emscripten_fiber_t *f = (emscripten_fiber_t *)fiber;
    if (!f) return;
    char *start = (char *)fiber + sizeof(emscripten_fiber_t);
    char *used = (char *)f->asyncify_data.stack_ptr;
    if (used > start && used <= start + 64 * 1024) scan_between(start, used);
}

/* Defined (by the build) when the .wasm was linked without ASYNCIFY: the build then runs Binaryen's --spill-pointers
 * (after src/WasmSpill.php), which stores every local that may hold a pointer and is live across a call into the
 * C stack before the call, so the ordinary stack scan sees them and there is nothing to unwind. */
extern const int phpn_web_spilled __attribute__((weak));

static void scan_wasm_locals(void) {
#ifdef PHPN_WEB_JSPI
    return; /* always --spill-pointers */
#endif
    if (&phpn_web_spilled) return;
    emscripten_scan_registers(scan_asyncify_cb);
    for (size_t i = 0; i < phpn_n_gens; i++) {
        PGen *g = phpn_gens[i];
        if (g->state == 1 /* SUSPENDED */) scan_fiber_buffer(g->fiber);
        if (g->state == 2 /* RUNNING */) scan_fiber_buffer(g->caller_fiber);
    }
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
    gc_mark_secs += (t_mark ? t_mark : t1) - t0;
    if (n_pauses == cap_pauses) { cap_pauses = cap_pauses ? cap_pauses * 2 : 64; gc_pauses = xrealloc(gc_pauses, cap_pauses * sizeof(double)); }
    gc_pauses[n_pauses++] = pause;
    if (gc_debug == 2) /* PHPN_GC_STATS=2: every pause */
        fprintf(stderr, "[gc] pause %s %.3fms heap=%zuKB\n", kind == P_FULL ? "full" : kind == P_STEP ? "step" : "final", pause * 1e3, live_bytes >> 10);
}

/* phpn_discard(): objects with __destruct that a check found still referenced, kept hidden (not as pointers, so the
 * stack scan does not see them): a fluent method returning $this does not cost a collection each time */
#define HIDE(p) ((uintptr_t)(p) ^ (uintptr_t)0x5A5A5A5A5A5A5A5Aull)
static uintptr_t recent_alive[8];
static unsigned recent_next;
static void forget_alive(PObj *o) {
    for (int k = 0; k < 8; k++)
        if (recent_alive[k] == HIDE(o)) recent_alive[k] = 0;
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

/* the end of every collection (stop-the-world, or the final pause of an incremental one): marking from what is on
 * the mark stack, generators, objects with __destruct, then the sweep */
static void finish_collection(double t0, int kind) {
#ifdef PAR_MARK
    par_decide();
    drain();
    par_this_gc = false; /* what is left (generators, finalizers) is small: one thread */
#else
    drain();
#endif
    scan_suspended_gens();

    /* "resurrect" garbage objects that have __destruct and queue them */
    size_t j = 0;
    for (size_t i = 0; i < n_final; i++) {
        PObj *o = finalizable[i];
        if (is_marked(o)) { finalizable[j++] = o; continue; }
        if (n_pending == cap_pending) { cap_pending = cap_pending ? cap_pending * 2 : 64; pending = xrealloc(pending, cap_pending * sizeof(PObj *)); }
        pending[n_pending++] = o;
        forget_alive(o);
        mark_word((uintptr_t)o);
        drain();
        phpn_dtor_pending = 1;
    }
    n_final = j;

    double t_mark = now_secs();
    phpn_gc_freed_last = sweep();
    inc_active = false;
    release_deferred();
    phpn_gc_runs++;
    since_gc = 0;
    threshold = live_bytes > min_threshold ? live_bytes : min_threshold;
    next_poll = threshold;
#ifdef INC_GC
    /* an incremental collection starts earlier, so that with what is allocated while it runs the heap peaks about
     * where a stop-the-world collection would have been */
    if (inc_mode && inc_ok) next_poll = threshold - threshold / inc_early;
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
    scan_wasm_locals();
#else
    jmp_buf regs; /* pointers held in registers get spilled to the stack */
    __builtin_unwind_init();
    setjmp(regs);
#endif
    mark_roots();
#ifndef __EMSCRIPTEN__
    scan_range((char *)regs, sizeof regs);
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
                push_range(&main_ms, pg->base + k * pg->size, pg->kind == K_ENTRIES ? pg->size | ENTRIES_FLAG : pg->size);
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

static size_t acc_flush(void) {
    if (!acc_n) return 0;
    size_t bytes = 0;
    bool left = grain_ro((uintptr_t)acc_lo - grain_size), right = grain_ro((uintptr_t)acc_hi);
    bool ok = os_protect(acc_lo, (size_t)(acc_hi - acc_lo), true);
    if (ok) prot_segments += 1 - left - right;
    for (int i = 0; i < acc_n; i++) {
        if (ok) acc_pg[i]->prot |= (uint16_t)acc_mask[i];
        bytes += push_marked(acc_pg[i], acc_mask[i]); /* after the protection: a store from now on is seen */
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

static void inc_begin(void) {
    double t0 = now_secs();
    if (!handler_on) {
        handler_on = true;
        if (!install_handler()) inc_ok = false;
    }
    if (!inc_ok) { collect_stw(); return; }
    gc_running = true;
    inc_active = true;
    n_inc++;
    inc_pass = 0;
    inc_cursor = inc_lcursor = 0;
    pass_rescan = 0;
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
    scan_range((char *)regs, sizeof regs);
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

#ifndef INC_GC
static void protect_large(Large *l) { (void)l; }
#endif

static void gc_config(void) {
    const char *e = getenv("PHPN_GC_THRESHOLD");
    min_threshold = e && *e ? (size_t)atoll(e) : MIN_THRESHOLD;
    if (min_threshold < ((size_t)64 << 10)) min_threshold = (size_t)64 << 10;
#ifdef INC_GC
    e = getenv("PHPN_GC");
    if (!(e && *e)) e = phpn_gc_default_mode;
    inc_mode = e && *e ? (strcmp(e, "incremental") == 0 || strcmp(e, "inc") == 0) : PHPN_GC_INC_DEFAULT;
    e = getenv("PHPN_GC_STEP");
    step_bytes = e && *e ? (size_t)atoll(e) : (size_t)256 << 10;
    if (step_bytes < 1024) step_bytes = 1024;
    e = getenv("PHPN_GC_SPARSE");
    sparse_first = inc_mode && !(e && *e == '0');
    large_align = inc_ok && inc_mode;
    e = getenv("PHPN_GC_EARLY");
    inc_early = e && *e ? (size_t)atoll(e) : 4;
    if (inc_early < 1) inc_early = 1000000;
    e = getenv("PHPN_GC_PAUSE");
    inc_pause_ms = e && *e ? atof(e) : 4;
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
    phpn_gc_add_root(&phpn_exception, sizeof(Value));
    phpn_gc_add_root(&phpn_cur_gen, sizeof(void *));
}

/* ---------------- __destruct ---------------- */

/* zero the dead stack below the caller, where the frames of the calls that made and returned the object were: the
 * conservative stack scan must not find a stale copy of its address there */
static __attribute__((noinline)) void clear_dead_stack(void) {
    volatile char pad[32768];
    memset((char *)pad, 0, sizeof pad);
    __asm__ volatile("" ::"r"(pad) : "memory");
}

/* is the object (hidden) garbage now? A full collection queues it for __destruct when nothing references it */
static __attribute__((noinline)) bool discard_check(uintptr_t h) {
    size_t i;
    for (i = 0; i < n_final && HIDE(finalizable[i]) != h; i++) {}
    if (i == n_final) return false; /* already destructed */
    for (int k = 0; k < 8; k++)
        if (recent_alive[k] == h) return false;
    clear_dead_stack();
    phpn_gc_collect();
    for (i = 0; i < n_pending; i++)
        if (HIDE(pending[i]) == h) return true;
    recent_alive[recent_next++ & 7] = h;
    return false;
}

static __attribute__((noinline)) uintptr_t new_hidden(PClass *c, int argc, Value *argv) {
    Value o = phpn_new(c);
    if (c->ctor) c->ctor(o, c, argc, argv);
    return HIDE(o.o);
}

void phpn_new_discard(PClass *c, int argc, Value *argv) {
    uintptr_t h = new_hidden(c, argc, argv);
    if (!(c->flags & CLS_EAGER_DTOR) || gc_disabled || gc_running || !stack_bottom) return;
    if (discard_check(h)) phpn_run_dtors();
}

void phpn_discard_slow(PObj *o) {
    if (gc_disabled || gc_running || !stack_bottom) return;
    uintptr_t h = HIDE(o);
    o = NULL;
    if (discard_check(h)) phpn_run_dtors();
}

void phpn_gc_register_finalizer(PObj *o) {
    if (n_final == cap_final) { cap_final = cap_final ? cap_final * 2 : 64; finalizable = xrealloc(finalizable, cap_final * sizeof(PObj *)); }
    finalizable[n_final++] = o;
}

static void call_dtor(PObj *o) {
    const PMethodInfo *m = phpn_find_method(o->cls, "__destruct", 10);
    if (m && m->fn) m->fn(phpn_obj_value(o), o->cls, 0, NULL);
}

void phpn_run_dtors(void) {
    phpn_dtor_pending = 0;
    while (n_pending) {
        /* call in creation order (by id) */
        size_t best = 0;
        for (size_t i = 1; i < n_pending; i++) if (pending[i]->id < pending[best]->id) best = i;
        PObj *o = pending[best];
        pending[best] = pending[--n_pending];
        call_dtor(o);
    }
}

static int cmp_double(const void *a, const void *b) {
    double x = *(const double *)a, y = *(const double *)b;
    return x < y ? -1 : x > y;
}

void phpn_gc_shutdown(void) {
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
#endif
    }
    phpn_run_dtors();
    /* objects still alive at program exit — in reverse order like PHP (last created first) */
    while (n_final) {
        size_t best = 0;
        for (size_t i = 1; i < n_final; i++) if (finalizable[i]->id > finalizable[best]->id) best = i;
        PObj *o = finalizable[best];
        finalizable[best] = finalizable[--n_final];
        call_dtor(o);
        phpn_run_dtors();
    }
}

/* ---------------- statistics ---------------- */

size_t phpn_gc_live(void) { return live_bytes; }
size_t phpn_gc_peak(void) { return peak_bytes; }
void phpn_gc_enable(bool on) { gc_disabled = on ? 0 : 1; }
bool phpn_gc_enabled(void) { return !gc_disabled; }
