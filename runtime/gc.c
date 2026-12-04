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

#define PAGE_SIZE ((uintptr_t)65536)
#define MAX_SMALL 2048
#define SLACK 8 /* so "one past the end" pointers still land inside the block */

static const uint32_t size_classes[] = {16, 32, 48, 64, 80, 96, 128, 160, 192, 256, 320, 384, 512, 768, 1024, 1536, 2048};
#define N_CLASSES ((int)(sizeof size_classes / sizeof size_classes[0]))

typedef struct Page {
    char *base;
    uint32_t size, nblocks, nfree;
    bool atomic;
    uint32_t cursor;   /* word (64 bits) where the free-block search starts */
    uint32_t nwords;
    struct Page *next_avail; /* list of pages with free space */
    bool in_avail;
    uint64_t alloc_bits[PAGE_SIZE / 16 / 64];
    uint64_t mark_bits[PAGE_SIZE / 16 / 64];
} Page;

typedef struct { char *start; size_t size; bool atomic, marked; } Large;

/* page address -> Page (open addressing) */
static Page **page_tab;
static size_t page_tab_cap, n_pages;
static Page *avail[N_CLASSES][2];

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

static inline size_t page_hash(uintptr_t base) { return (size_t)((base >> 16) * 0x9E3779B97F4A7C15ULL); }

static void page_tab_insert(Page *pg) {
    if ((n_pages + 1) * 2 > page_tab_cap) {
        size_t nc = page_tab_cap ? page_tab_cap * 2 : 256;
        Page **nt = calloc(nc, sizeof(Page *));
        if (!nt) oom(nc * sizeof(Page *));
        for (size_t i = 0; i < page_tab_cap; i++) {
            Page *p = page_tab[i];
            if (!p) continue;
            size_t h = page_hash((uintptr_t)p->base) & (nc - 1);
            while (nt[h]) h = (h + 1) & (nc - 1);
            nt[h] = p;
        }
        free(page_tab);
        page_tab = nt;
        page_tab_cap = nc;
    }
    size_t h = page_hash((uintptr_t)pg->base) & (page_tab_cap - 1);
    while (page_tab[h]) h = (h + 1) & (page_tab_cap - 1);
    page_tab[h] = pg;
    n_pages++;
}

static inline Page *page_find(uintptr_t base) {
    if (!page_tab_cap) return NULL;
    size_t h = page_hash(base) & (page_tab_cap - 1);
    for (;;) {
        Page *p = page_tab[h];
        if (!p) return NULL;
        if ((uintptr_t)p->base == base) return p;
        h = (h + 1) & (page_tab_cap - 1);
    }
}

static Page *new_page(int cls, bool atomic) {
    void *mem = NULL;
    if (posix_memalign(&mem, PAGE_SIZE, PAGE_SIZE) != 0) oom(PAGE_SIZE);
    char *base = mem;
    Page *pg = xmalloc(sizeof(Page));
    memset(pg, 0, sizeof *pg);
    pg->base = base;
    pg->size = size_classes[cls];
    pg->nblocks = (uint32_t)(PAGE_SIZE / pg->size);
    pg->atomic = atomic;
    pg->nwords = (pg->nblocks + 63) / 64;
    /* mark the nonexistent blocks at the end of the page as "used" */
    if (pg->nblocks % 64) pg->alloc_bits[pg->nwords - 1] = ~0ULL << (pg->nblocks % 64);
    pg->nfree = pg->nblocks;
    page_tab_insert(pg);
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

static void *large_alloc(size_t n, bool atomic) {
    char *p = atomic ? malloc(n) : calloc(1, n);
    if (!p) oom(n);
    if (n_large == cap_large) {
        cap_large = cap_large ? cap_large * 2 : 64;
        larges = xrealloc(larges, cap_large * sizeof(Large));
    }
    size_t i = large_search((uintptr_t)p);
    memmove(&larges[i + 1], &larges[i], (n_large - i) * sizeof(Large));
    larges[i] = (Large){p, n, atomic, false};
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

static void maybe_collect(size_t n) {
    since_gc += n;
    if (gc_disabled || gc_running || !stack_bottom) return;
    if (stress_every && ++alloc_counter % stress_every == 0) { phpn_gc_collect(); return; }
    if (since_gc > threshold) phpn_gc_collect();
}

static void *gc_alloc(size_t n, bool atomic) {
    size_t need = n + SLACK;
    if (__builtin_expect(!lut_ready, 0)) init_class_lut();
    maybe_collect(need);
    int cls = class_of(need);
    void *p;
    if (cls < 0) {
        p = large_alloc(need, atomic);
        live_bytes += need;
    } else {
        Page *pg = avail[cls][atomic];
        while (pg && pg->nfree == 0) { pg->in_avail = false; pg = pg->next_avail; }
        if (!pg) { pg = new_page(cls, atomic); pg->in_avail = true; pg->next_avail = NULL; }
        avail[cls][atomic] = pg;
        uint32_t w = pg->cursor;
        while (pg->alloc_bits[w] == ~0ULL) w++;
        pg->cursor = w;
        uint32_t bit = (uint32_t)__builtin_ctzll(~pg->alloc_bits[w]);
        pg->alloc_bits[w] |= 1ULL << bit;
        pg->nfree--;
        size_t idx = (size_t)w * 64 + bit;
        p = pg->base + idx * pg->size;
        if (!atomic) memset(p, 0, pg->size); /* so stale pointers don't look "live" */
        live_bytes += pg->size;
    }
    if (live_bytes > peak_bytes) peak_bytes = live_bytes;
    return p;
}

void *phpn_alloc(size_t n) { return gc_alloc(n, false); }
void *phpn_alloc_atomic(size_t n) { return gc_alloc(n, true); }

static size_t block_size(void *p, bool *atomic) {
    uintptr_t a = (uintptr_t)p;
    Page *pg = page_find(a & ~(PAGE_SIZE - 1));
    if (pg) { *atomic = pg->atomic; return pg->size; }
    Large *l = large_find(a);
    if (l) { *atomic = l->atomic; return l->size; }
    return 0;
}

void phpn_free(void *p) {
    if (!p) return;
    uintptr_t a = (uintptr_t)p;
    Page *pg = page_find(a & ~(PAGE_SIZE - 1));
    if (pg) {
        size_t idx = (a - (uintptr_t)pg->base) / pg->size;
        uint64_t bit = 1ULL << (idx & 63);
        if (!(pg->alloc_bits[idx >> 6] & bit)) return;
        pg->alloc_bits[idx >> 6] &= ~bit;
        if ((idx >> 6) < pg->cursor) pg->cursor = (uint32_t)(idx >> 6);
        pg->nfree++;
        live_bytes -= pg->size;
        int cls = class_of(pg->size);
        if (!pg->in_avail) { pg->in_avail = true; pg->next_avail = avail[cls][pg->atomic]; avail[cls][pg->atomic] = pg; }
        return;
    }
    size_t i = large_search(a);
    if (i == 0) return;
    Large *l = &larges[i - 1];
    if ((uintptr_t)l->start != a) return;
    live_bytes -= l->size;
    free(l->start);
    memmove(l, l + 1, (n_large - i) * sizeof(Large));
    n_large--;
}

void *phpn_realloc(void *p, size_t n) {
    if (!p) return phpn_alloc(n);
    bool atomic = false;
    size_t old = block_size(p, &atomic);
    if (old && n + SLACK <= old) return p;
    /* large block -> large block: libc realloc (often mremap, no copy) */
    Large *l = large_find((uintptr_t)p);
    if (l && (uintptr_t)l->start == (uintptr_t)p && class_of(n + SLACK) < 0) {
        size_t need = n + SLACK;
        maybe_collect(need > l->size ? need - l->size : 0);
        l = large_find((uintptr_t)p); /* the GC may have changed the table */
        bool at = l->atomic;
        size_t oldsz = l->size;
        size_t i = (size_t)(l - larges);
        memmove(&larges[i], &larges[i + 1], (n_large - i - 1) * sizeof(Large));
        n_large--;
        char *q = realloc(p, need);
        if (!q) oom(need);
        if (!at && need > oldsz) memset(q + oldsz, 0, need - oldsz);
        size_t k = large_search((uintptr_t)q);
        memmove(&larges[k + 1], &larges[k], (n_large - k) * sizeof(Large));
        larges[k] = (Large){q, need, at, false};
        n_large++;
        live_bytes += need - oldsz;
        if ((uintptr_t)q < heap_lo) heap_lo = (uintptr_t)q;
        if ((uintptr_t)q + need > heap_hi) heap_hi = (uintptr_t)q + need;
        return q;
    }
    void *q = gc_alloc(n, atomic);
    memcpy(q, p, old ? (old - SLACK < n ? old - SLACK : n) : n);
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

typedef struct { char *p; size_t n; } Range;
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
static inline void mark_word(uintptr_t w) {
    if (w < heap_lo || w >= heap_hi) return;
    Page *pg = page_find(w & ~(PAGE_SIZE - 1));
    if (pg) {
        size_t idx = (w - (uintptr_t)pg->base) / pg->size;
        if (idx >= pg->nblocks) return;
        uint64_t bit = 1ULL << (idx & 63);
        if (!(pg->alloc_bits[idx >> 6] & bit) || (pg->mark_bits[idx >> 6] & bit)) return;
        pg->mark_bits[idx >> 6] |= bit;
        if (!pg->atomic) push_range(pg->base + idx * pg->size, pg->size);
        return;
    }
    Large *l = large_find(w);
    if (l && !l->marked) {
        l->marked = true;
        if (!l->atomic) push_range(l->start, l->size);
    }
}

static void scan_range(char *p, size_t n) {
    uintptr_t a = ((uintptr_t)p + 7) & ~(uintptr_t)7;
    uintptr_t end = (uintptr_t)p + n;
    for (; a + sizeof(uintptr_t) <= end; a += sizeof(uintptr_t)) mark_word(*(uintptr_t *)a);
}

static void drain(void) {
    while (n_mstack) {
        Range r = mstack[--n_mstack];
        scan_range(r.p, r.n);
    }
}

static bool is_marked(void *p) {
    uintptr_t a = (uintptr_t)p;
    Page *pg = page_find(a & ~(PAGE_SIZE - 1));
    if (pg) {
        size_t idx = (a - (uintptr_t)pg->base) / pg->size;
        return (pg->mark_bits[idx >> 6] >> (idx & 63)) & 1;
    }
    Large *l = large_find(a);
    return l && l->marked;
}

static bool is_marked(void *p);

static void scan_between(char *lo, char *hi) {
    if (lo > hi) { char *t = lo; lo = hi; hi = t; }
    scan_range(lo, (size_t)(hi - lo));
}

/* current stack + the chain of callers that resumed generators */
__attribute__((noinline)) static void scan_stack(void) {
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
#ifdef __EMSCRIPTEN__
        else { free(g->fiber); free(g->caller_fiber); }
#endif
    }
    phpn_n_gens = j;
}

/* ---------------- sweep ---------------- */

static size_t sweep(void) {
    size_t freed = 0;
    for (int c = 0; c < N_CLASSES; c++) avail[c][0] = avail[c][1] = NULL;
    for (size_t t = 0; t < page_tab_cap; t++) {
        Page *pg = page_tab[t];
        if (!pg) continue;
        uint32_t nfree = 0;
        uint64_t tail = pg->nblocks % 64 ? ~0ULL << (pg->nblocks % 64) : 0;
        for (uint32_t w = 0; w < pg->nwords; w++) {
            uint64_t pad = (w == pg->nwords - 1) ? tail : 0;
            uint64_t alive = pg->mark_bits[w] | pad;
            uint64_t dead = pg->alloc_bits[w] & ~alive;
            if (dead) {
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
        if (pg->in_avail) { pg->next_avail = avail[cls][pg->atomic]; avail[cls][pg->atomic] = pg; }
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
/* WebAssembly: pointers can live in wasm locals, invisible in linear memory. emscripten_scan_registers (ASYNCIFY)
 * unwinds the stack, which writes every live local into an asyncify buffer, and hands us that buffer to scan.
 * Suspended generators (fibers) and the callers of running generators keep their locals in their own buffers. */
static void scan_asyncify_cb(void *begin, void *end) { scan_between((char *)begin, (char *)end); }

static void scan_fiber_buffer(void *fiber) {
    emscripten_fiber_t *f = (emscripten_fiber_t *)fiber;
    if (!f) return;
    char *start = (char *)fiber + sizeof(emscripten_fiber_t);
    char *used = (char *)f->asyncify_data.stack_ptr;
    if (used > start && used <= start + 64 * 1024) scan_between(start, used);
}

static void scan_wasm_locals(void) {
    emscripten_scan_registers(scan_asyncify_cb);
    for (size_t i = 0; i < phpn_n_gens; i++) {
        PGen *g = phpn_gens[i];
        if (g->state == 1 /* SUSPENDED */) scan_fiber_buffer(g->fiber);
        if (g->state == 2 /* RUNNING */) scan_fiber_buffer(g->caller_fiber);
    }
}
#endif

void phpn_gc_collect(void) {
    if (gc_running || !stack_bottom) return;
    gc_running = true;
#ifdef __EMSCRIPTEN__
    scan_wasm_locals();
#endif
    jmp_buf regs; /* pointers held in registers get spilled to the stack */
    __builtin_unwind_init();
    setjmp(regs);
    for (size_t i = 0; i < n_roots; i++) scan_range(roots[i].p, roots[i].n);
    for (size_t i = 0; i < n_pending; i++) mark_word((uintptr_t)pending[i]);
    scan_stack();
    scan_range((char *)regs, sizeof regs);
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
    if (getenv("PHPN_GC_DEBUG"))
        fprintf(stderr, "[gc] runs=%zu live=%zuKB peak=%zuKB pages=%zu large=%zu\n", phpn_gc_runs, live_bytes >> 10,
                peak_bytes >> 10, n_pages, n_large);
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
