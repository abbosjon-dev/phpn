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
    if (l->kind != K_ATOMIC) push_range(ms, l->start, l->kind == K_ENTRIES ? l->size | ENTRIES_FLAG : l->size);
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
NO_ASAN static inline __attribute__((always_inline)) void drain_x(MStack *ms, bool par) {
    Range q[PREFETCH_Q];
    unsigned qh = 0, qn = 0, steps = 0;
    for (;;) {
        while (qn < PREFETCH_Q && ms->n) {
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
}

NO_ASAN static void drain_serial(void) { drain_x(&main_ms, false); }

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
        drain_x(ms, true);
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
static double gc_secs, gc_max_pause, gc_mark_secs;
static double *gc_pauses; /* every pause (PHPN_GC_STATS): for the percentiles printed at exit */
static size_t n_pauses, cap_pauses;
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
        mark_word((uintptr_t)o);
        drain();
        phpn_dtor_pending = 1;
    }
    n_final = j;

    double t_mark = gc_debug ? now_secs() : 0;
    phpn_gc_freed_last = sweep();
    phpn_gc_runs++;
    since_gc = 0;
    threshold = live_bytes > MIN_THRESHOLD ? live_bytes : MIN_THRESHOLD;
    if (gc_debug) {
        double pause = now_secs() - t0;
        gc_secs += pause;
        if (pause > gc_max_pause) gc_max_pause = pause;
        gc_mark_secs += t_mark - t0;
        if (n_pauses == cap_pauses) { cap_pauses = cap_pauses ? cap_pauses * 2 : 64; gc_pauses = xrealloc(gc_pauses, cap_pauses * sizeof(double)); }
        gc_pauses[n_pauses++] = pause;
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
                phpn_gc_runs, gc_secs * 1e3, gc_max_pause * 1e3, phpn_gc_runs ? gc_secs * 1e3 / (double)phpn_gc_runs : 0.0,
                live_bytes >> 10, peak_bytes >> 10, n_pages, n_large, p50 * 1e3, p99 * 1e3, gc_mark_secs * 1e3);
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
