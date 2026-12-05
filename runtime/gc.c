/*
 * phpn memory manager: conservative mark & sweep GC.
 *
 *  - Small blocks (<= 2048 bytes) live in 64 KB pages, by size class.
 *  - Large blocks are separate (malloc), in a list sorted by address.
 *  - Roots: registered global variables, the C stack and registers.
 *  - "Atomic" blocks (string bytes, index tables) are not scanned.
 *  - Interior pointers (into the middle of a block) also keep the block alive.
 *  - __destruct: garbage objects found by the GC run at the start of the next statement, the rest at program exit.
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
    uint64_t alloc_bits[PAGE_SIZE / 16 / 64];
    uint64_t mark_bits[PAGE_SIZE / 16 / 64];
} Page;

typedef struct { char *start; size_t size; uint8_t kind; bool marked; } Large;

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

/* pages are carved from 2 MB chunks (fewer, larger system allocations; less per-allocation overhead) */
#define CHUNK_PAGES 32
static char *chunk_next, *chunk_end;

static char *page_memory(void) {
    if (chunk_next == chunk_end) {
        void *mem = NULL;
        if (posix_memalign(&mem, PAGE_SIZE, PAGE_SIZE * CHUNK_PAGES) != 0) oom(PAGE_SIZE * CHUNK_PAGES);
        chunk_next = mem;
        chunk_end = chunk_next + PAGE_SIZE * CHUNK_PAGES;
    }
    char *p = chunk_next;
    chunk_next += PAGE_SIZE;
    return p;
}

static Page *new_page(int cls, int kind) {
    char *base = page_memory();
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

static void *large_alloc(size_t n, int kind) {
    char *p = kind == K_ATOMIC ? malloc(n) : calloc(1, n);
    if (!p) oom(n);
    if (n_large == cap_large) {
        cap_large = cap_large ? cap_large * 2 : 64;
        larges = xrealloc(larges, cap_large * sizeof(Large));
    }
    size_t i = large_search((uintptr_t)p);
    memmove(&larges[i + 1], &larges[i], (n_large - i) * sizeof(Large));
    larges[i] = (Large){p, n, (uint8_t)kind, false};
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

static __attribute__((noinline)) void collect_slow(void) {
    if (gc_disabled || gc_running || !stack_bottom) return;
    if (stress_every) { if (++alloc_counter % stress_every == 0) phpn_gc_collect(); return; }
    phpn_gc_collect();
}

static inline void maybe_collect(size_t n) {
    since_gc += n;
    if (__builtin_expect(since_gc > threshold || stress_every, 0)) collect_slow();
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
        live_bytes += need;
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
    free(l->start);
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
    if (l && (uintptr_t)l->start == (uintptr_t)p && class_of(n + SLACK) < 0) {
        size_t need = n + SLACK;
        maybe_collect(need > l->size ? need - l->size : 0);
        l = large_find((uintptr_t)p); /* the GC may have changed the table */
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
        larges[k] = (Large){q, need, (uint8_t)at, false};
        n_large++;
        live_bytes += need - oldsz;
        if ((uintptr_t)q < heap_lo) heap_lo = (uintptr_t)q;
        if ((uintptr_t)q + need > heap_hi) heap_hi = (uintptr_t)q + need;
        return q;
    }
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

void phpn_gc_init(void) {
    init_class_lut();
    stack_bottom = phpn_gc_stack_bottom_hint;
#ifdef __EMSCRIPTEN__
    stack_bottom = (void *)emscripten_stack_get_base();
#endif
    const char *s = getenv("PHPN_GC_STRESS");
    if (s) stress_every = atol(s);
    phpn_gc_add_root(&phpn_exception, sizeof(Value));
    phpn_gc_add_root(&phpn_cur_gen, sizeof(void *));
}

/* ---------------- mark ---------------- */

typedef struct { char *p; size_t n; } Range; /* n | ENTRIES_FLAG: a PEntry table */
#define ENTRIES_FLAG ((size_t)1 << (sizeof(size_t) * 8 - 1))
static Range *mstack;
static size_t n_mstack, cap_mstack;

static inline void push_range(char *p, size_t n) {
    if (n_mstack == cap_mstack) {
        cap_mstack = cap_mstack ? cap_mstack * 2 : 4096;
        mstack = xrealloc(mstack, cap_mstack * sizeof(Range));
    }
    mstack[n_mstack++] = (Range){p, n};
}

/* w — a possible pointer: mark it if it is one of our blocks */
NO_ASAN static inline void mark_word(uintptr_t w) {
    if (w < heap_lo || w >= heap_hi) return;
    Page *pg = page_find(w);
    if (pg) {
        size_t idx = block_index(pg, w);
        if (idx >= pg->nblocks) return;
        uint64_t bit = 1ULL << (idx & 63);
        if (!(pg->alloc_bits[idx >> 6] & bit) || (pg->mark_bits[idx >> 6] & bit)) return;
        pg->mark_bits[idx >> 6] |= bit;
        if (pg->kind != K_ATOMIC) push_range(pg->base + idx * pg->size, pg->kind == K_ENTRIES ? pg->size | ENTRIES_FLAG : pg->size);
        return;
    }
    Large *l = large_find(w);
    if (l && !l->marked) {
        l->marked = true;
        if (l->kind != K_ATOMIC) push_range(l->start, l->kind == K_ENTRIES ? l->size | ENTRIES_FLAG : l->size);
    }
}

NO_ASAN static void scan_range(char *p, size_t n) {
    uintptr_t a = ((uintptr_t)p + 7) & ~(uintptr_t)7;
    uintptr_t end = (uintptr_t)p + n;
    for (; a + sizeof(uintptr_t) <= end; a += sizeof(uintptr_t)) mark_word(*(uintptr_t *)a);
}

/* a PEntry table: only payloads of keys/values whose type holds a pointer (not the type words or the hashes) */
NO_ASAN static void scan_entries(char *p, size_t n) {
    PEntry *e = (PEntry *)p, *end = e + n / sizeof(PEntry);
    for (; e < end; e++) {
        if (e->key.t == T_STRING) mark_word((uintptr_t)e->key.s);
        if (e->val.t >= T_STRING) mark_word((uintptr_t)e->val.p);
    }
}

/* Blocks taken off the mark stack wait in a small FIFO, prefetched, before they are scanned: by the time a block
 * is scanned its first cache line is usually loaded (marking is bound by memory latency, not by instructions). */
#define PREFETCH_Q 8
NO_ASAN static void drain(void) {
    Range q[PREFETCH_Q];
    unsigned qh = 0, qn = 0;
    for (;;) {
        while (qn < PREFETCH_Q && n_mstack) {
            Range r = mstack[--n_mstack];
            __builtin_prefetch(r.p);
            q[(qh + qn++) % PREFETCH_Q] = r;
        }
        if (!qn) break;
        Range r = q[qh];
        qh = (qh + 1) % PREFETCH_Q;
        qn--;
        if (r.n & ENTRIES_FLAG) scan_entries(r.p, r.n & ~ENTRIES_FLAG);
        else scan_range(r.p, r.n);
    }
}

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
        if (pg->in_avail) { pg->next_avail = avail[cls][pg->kind]; avail[cls][pg->kind] = pg; }
    }
    size_t j = 0;
    for (size_t i = 0; i < n_large; i++) {
        if (larges[i].marked) {
            larges[i].marked = false;
            larges[j++] = larges[i];
        } else {
            live_bytes -= larges[i].size;
            free(larges[i].start);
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
static double gc_secs, gc_max_pause;
static int gc_stats_on(void) { return getenv("PHPN_GC_DEBUG") != NULL || getenv("PHPN_GC_STATS") != NULL; }

static double now_secs(void) {
    struct timespec ts;
    clock_gettime(CLOCK_MONOTONIC, &ts);
    return (double)ts.tv_sec + (double)ts.tv_nsec * 1e-9;
}

void phpn_gc_collect(void) {
    if (gc_running || !stack_bottom) return;
    gc_running = true;
    if (gc_debug < 0) gc_debug = gc_stats_on();
    double t0 = gc_debug ? now_secs() : 0;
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
    for (size_t i = 0; i < n_roots; i++) scan_range(roots[i].p, roots[i].n);
    for (size_t i = 0; i < n_pending; i++) mark_word((uintptr_t)pending[i]);
    scan_stack();
#ifndef __EMSCRIPTEN__
    scan_range((char *)regs, sizeof regs);
#endif
    drain();
    scan_suspended_gens();

    /* "resurrect" garbage objects that have __destruct and queue them */
    size_t j = 0;
    for (size_t i = 0; i < n_final; i++) {
        PObj *o = finalizable[i];
        if (is_marked(o)) { finalizable[j++] = o; continue; }
        if (n_pending == cap_pending) { cap_pending = cap_pending ? cap_pending * 2 : 64; pending = xrealloc(pending, cap_pending * sizeof(PObj *)); }
        pending[n_pending++] = o;
        mark_word((uintptr_t)o);
        drain();
        phpn_dtor_pending = 1;
    }
    n_final = j;

    phpn_gc_freed_last = sweep();
    phpn_gc_runs++;
    since_gc = 0;
    threshold = live_bytes > MIN_THRESHOLD ? live_bytes : MIN_THRESHOLD;
    if (gc_debug) {
        double pause = now_secs() - t0;
        gc_secs += pause;
        if (pause > gc_max_pause) gc_max_pause = pause;
    }
    gc_running = false;
}

/* ---------------- __destruct ---------------- */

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

void phpn_gc_shutdown(void) {
    if (gc_stats_on())
        fprintf(stderr, "[gc] runs=%zu time=%.1fms max_pause=%.2fms avg_pause=%.2fms live=%zuKB peak=%zuKB pages=%zu large=%zu\n",
                phpn_gc_runs, gc_secs * 1e3, gc_max_pause * 1e3, phpn_gc_runs ? gc_secs * 1e3 / (double)phpn_gc_runs : 0.0,
                live_bytes >> 10, peak_bytes >> 10, n_pages, n_large);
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
