/* phpn: generators (yield). Each generator runs on its own stack;
 * the context switch is written in assembly (x86_64 and aarch64 — Linux, Android, macOS/iOS). */
#include "phpn.h"

#include <stdio.h>
#include <stdlib.h>
#include <string.h>

/* ---------- context switch: void phpn_ctx_switch(void **save_sp, void *new_sp) ---------- */
#if defined(__APPLE__)
#define SYM(x) "_" #x
#else
#define SYM(x) #x
#endif

#if defined(__x86_64__) && defined(_WIN32)
/* Windows x64 ABI: rcx, rdx are arguments; rdi, rsi and xmm6-xmm15 are also callee-saved */
__asm__(".text\n"
        ".globl phpn_ctx_switch\n"
        "phpn_ctx_switch:\n"
        "  pushq %rbp\n  pushq %rbx\n  pushq %rdi\n  pushq %rsi\n  pushq %r12\n  pushq %r13\n  pushq %r14\n  pushq %r15\n"
        "  subq $168, %rsp\n"
        "  movdqu %xmm6, 0(%rsp)\n  movdqu %xmm7, 16(%rsp)\n  movdqu %xmm8, 32(%rsp)\n  movdqu %xmm9, 48(%rsp)\n"
        "  movdqu %xmm10, 64(%rsp)\n  movdqu %xmm11, 80(%rsp)\n  movdqu %xmm12, 96(%rsp)\n  movdqu %xmm13, 112(%rsp)\n"
        "  movdqu %xmm14, 128(%rsp)\n  movdqu %xmm15, 144(%rsp)\n"
        "  movq %rsp, (%rcx)\n"
        "  movq %rdx, %rsp\n"
        "  movdqu 0(%rsp), %xmm6\n  movdqu 16(%rsp), %xmm7\n  movdqu 32(%rsp), %xmm8\n  movdqu 48(%rsp), %xmm9\n"
        "  movdqu 64(%rsp), %xmm10\n  movdqu 80(%rsp), %xmm11\n  movdqu 96(%rsp), %xmm12\n  movdqu 112(%rsp), %xmm13\n"
        "  movdqu 128(%rsp), %xmm14\n  movdqu 144(%rsp), %xmm15\n"
        "  addq $168, %rsp\n"
        "  popq %r15\n  popq %r14\n  popq %r13\n  popq %r12\n  popq %rsi\n  popq %rdi\n  popq %rbx\n  popq %rbp\n"
        "  ret\n");
#elif defined(__x86_64__)
__asm__(".text\n"
        ".globl " SYM(phpn_ctx_switch) "\n"
        SYM(phpn_ctx_switch) ":\n"
        "  pushq %rbp\n  pushq %rbx\n  pushq %r12\n  pushq %r13\n  pushq %r14\n  pushq %r15\n"
        "  movq %rsp, (%rdi)\n"
        "  movq %rsi, %rsp\n"
        "  popq %r15\n  popq %r14\n  popq %r13\n  popq %r12\n  popq %rbx\n  popq %rbp\n"
        "  ret\n");
#define CTX_FRAME 7 /* 6 registers + return address (in words) */
#elif defined(__aarch64__)
__asm__(".text\n"
        ".globl " SYM(phpn_ctx_switch) "\n"
        ".p2align 2\n"
        SYM(phpn_ctx_switch) ":\n"
        "  sub sp, sp, #160\n"
        "  stp x19, x20, [sp, #0]\n  stp x21, x22, [sp, #16]\n  stp x23, x24, [sp, #32]\n"
        "  stp x25, x26, [sp, #48]\n  stp x27, x28, [sp, #64]\n  stp x29, x30, [sp, #80]\n"
        "  stp d8, d9, [sp, #96]\n  stp d10, d11, [sp, #112]\n  stp d12, d13, [sp, #128]\n  stp d14, d15, [sp, #144]\n"
        "  mov x2, sp\n  str x2, [x0]\n"
        "  mov sp, x1\n"
        "  ldp x19, x20, [sp, #0]\n  ldp x21, x22, [sp, #16]\n  ldp x23, x24, [sp, #32]\n"
        "  ldp x25, x26, [sp, #48]\n  ldp x27, x28, [sp, #64]\n  ldp x29, x30, [sp, #80]\n"
        "  ldp d8, d9, [sp, #96]\n  ldp d10, d11, [sp, #112]\n  ldp d12, d13, [sp, #128]\n  ldp d14, d15, [sp, #144]\n"
        "  add sp, sp, #160\n"
        "  ret\n");
#elif defined(__EMSCRIPTEN__) && defined(PHPN_WEB_JSPI)
/* WebAssembly with JSPI (phpn build --target web --jspi): each generator body runs in its own JSPI-suspendable
 * call (phpn_gen_jspi_start, a "promising" export), on its own C stack (g->stack, as on native targets).
 * gen_switch_in/out call suspending imports; Module.phpnGens keeps per generator the function that wakes the
 * suspended side. After a switch the wasm stack pointer is set to the stack of the side that runs. */
#include <emscripten.h>
#include <emscripten/stack.h>
void _emscripten_stack_restore(uintptr_t sp);

/* 1: the engine's stack ran out in the generator (a RangeError ended its JSPI call): it is over, and the side that
 * resumed it, on a stack of its own, goes on (runtime/web/stack.js: phpnStackOverflow) */
EM_ASYNC_JS(int, phpn_jspi_resume, (void *g, int first), {
    const gens = Module.phpnGens || (Module.phpnGens = new Map());
    let s = gens.get(g);
    if (first || !s) { s = {}; gens.set(g, s); }
    await new Promise((resolve) => {
        s.back = resolve;
        if (first) {
            _phpn_gen_jspi_start(g).catch((e) => { s.err = e; s.back && s.back(); });
        } else {
            const go = s.go;
            s.go = null;
            go();
        }
    });
    if (s.err) {
        const e = s.err;
        s.err = null;
        gens.delete(g);
        if (Module['phpnStackOverflow'] && Module['phpnStackOverflow'](e)) return 1;
        throw e;
    }
    return 0;
});

EM_ASYNC_JS(void, phpn_jspi_yield, (void *g, int done), {
    const s = Module.phpnGens.get(g);
    const back = s.back;
    s.back = null;
    if (done) { Module.phpnGens.delete(g); back(); return new Promise(() => {}); }
    await new Promise((resolve) => { s.go = resolve; back(); });
});

/* a garbage generator suspended at a yield: drop its JSPI continuation */
EM_JS(void, phpn_jspi_gen_free, (void *g), { if (Module.phpnGens) Module.phpnGens.delete(g); });

/* first resume: the generator body starts on its own stack */
EMSCRIPTEN_KEEPALIVE void phpn_gen_jspi_start(PGen *g) {
    _emscripten_stack_restore((uintptr_t)g->stack_top);
    extern void phpn_gen_entry_jspi(void);
    phpn_gen_entry_jspi();
}
#elif defined(__EMSCRIPTEN__)
/* WebAssembly: emscripten fibers (needs -sASYNCIFY); sp/caller_sp only keep stack addresses for the GC.
 * A switch unwinds every wasm frame of the side that stops (its locals) into an ASYNCIFY buffer, and the side
 * that runs next is rewound from its own. The unwinding writes into one shared scratch buffer, made large enough
 * for the stack being unwound beforehand (an overflow traps in the middle of the unwinding, which nothing can
 * recover from); the side that runs next then copies those locals into the stopped side's own buffer, which is
 * just as large as they are. So a fiber can be suspended at any depth the engine's own stack allows, and a
 * suspended generator keeps a few hundred bytes of locals instead of two fixed 64 KB buffers. */
#include <emscripten/fiber.h>
#include <emscripten/stack.h>
typedef struct { emscripten_fiber_t f; char *buf; size_t cap; } PCtx;
#endif

#if defined(__EMSCRIPTEN__) && !defined(PHPN_WEB_JSPI)
static char *scratch;
static size_t scratch_cap;
static PCtx *unwound;  /* the side whose locals are in scratch, until the side that runs next saves them */
static size_t frame_bytes = 512; /* unwound bytes per PHP call: the largest seen, at least this */

/* scratch large enough to unwind the current stack: its PHP calls (an upper bound: the frames of the sides
 * stopped below it count too) at the largest size per call seen so far, twice its C stack (the -O0 builds keep
 * most locals there as well) and a margin for the frames that are not PHP calls */
static void scratch_reserve(void) {
    uintptr_t base = emscripten_stack_get_base(), sp = emscripten_stack_get_current();
    size_t c = base > sp ? (size_t)(base - sp) : 0;
    size_t need = (size_t)(phpn_depth + 16) * frame_bytes * 2 + 2 * c + 256 * 1024;
    if (need <= scratch_cap) return;
    need += need / 2;
    free(scratch);
    scratch = malloc(need);
    if (!scratch) {
        fputs("phpn: out of memory for the wasm stack of a fiber switch\n", stderr);
        abort();
    }
    scratch_cap = need;
}

/* the side that runs now saves the locals of the side that stopped (in scratch) into that side's own buffer */
static void ctx_land(void) {
    PCtx *c = unwound;
    if (!c) return;
    unwound = NULL;
    size_t used = (size_t)((char *)c->f.asyncify_data.stack_ptr - scratch);
    if (used > c->cap) {
        free(c->buf);
        c->cap = used + used / 4 + 256;
        c->buf = malloc(c->cap);
        if (!c->buf) {
            fputs("phpn: out of memory for the wasm locals of a stopped fiber\n", stderr);
            abort();
        }
    }
    memcpy(c->buf, scratch, used);
    c->f.asyncify_data.stack_ptr = c->buf + used;
    c->f.asyncify_data.stack_limit = c->buf + c->cap;
    if (phpn_depth >= 32 && used / (size_t)phpn_depth > frame_bytes) frame_bytes = used / (size_t)phpn_depth;
}

static void ctx_swap(PCtx *from, PCtx *to) {
    scratch_reserve();
    /* the stack it runs on (a fiber suspended inside a generator that runs in it stops on that generator's stack):
     * set again when it is resumed */
    from->f.stack_base = (void *)emscripten_stack_get_base();
    from->f.stack_limit = (void *)emscripten_stack_get_end();
    from->f.asyncify_data.stack_ptr = scratch;
    from->f.asyncify_data.stack_limit = scratch + scratch_cap;
    unwound = from;
    emscripten_fiber_swap(&from->f, &to->f);
    ctx_land();
}

static PCtx *ctx_new(void) {
    PCtx *c = calloc(1, sizeof(PCtx));
    if (!c) {
        fputs("phpn: out of memory for a fiber\n", stderr);
        abort();
    }
    return c;
}

static void ctx_free(void *p) {
    PCtx *c = p;
    if (!c) return;
    free(c->buf);
    free(c);
}

bool phpn_web_ctx_saved(void *p, char **lo, char **hi) {
    PCtx *c = p;
    if (!c || !c->buf) return false;
    char *used = (char *)c->f.asyncify_data.stack_ptr;
    if (used <= c->buf || used > c->buf + c->cap) return false;
    *lo = c->buf;
    *hi = used;
    return true;
}

/* The GC's register scan: the current side switches to a small scanner fiber, which scans the locals unwound into
 * scratch and switches back (the current side is then rewound from scratch, so nothing is copied). */
static PCtx scan_self, scan_ctx;
static void (*scan_fn)(void *, void *);
#define SCAN_STACK (64 * 1024)
#define SCAN_ASYNC 4096
static void scan_entry(void *arg) {
    (void)arg;
    for (;;) {
        scan_fn(scratch, scan_self.f.asyncify_data.stack_ptr);
        scan_ctx.f.asyncify_data.stack_ptr = scan_ctx.buf;
        scan_ctx.f.asyncify_data.stack_limit = scan_ctx.buf + SCAN_ASYNC;
        emscripten_fiber_swap(&scan_ctx.f, &scan_self.f);
    }
}
void phpn_web_scan_registers(void (*scan)(void *begin, void *end)) {
    if (!scan_ctx.buf) {
        char *cstack = malloc(SCAN_STACK);
        scan_ctx.buf = malloc(SCAN_ASYNC);
        if (!cstack || !scan_ctx.buf) abort();
        emscripten_fiber_init(&scan_ctx.f, scan_entry, NULL, cstack, SCAN_STACK, scan_ctx.buf, SCAN_ASYNC);
    }
    scan_fn = scan;
    scratch_reserve();
    emscripten_fiber_init_from_current_context(&scan_self.f, scratch, scratch_cap);
    emscripten_fiber_swap(&scan_self.f, &scan_ctx.f);
}

/* runtime/web/stack.js: the engine's stack ran out (a RangeError unwound the wasm frames up to the fiber
 * trampoline) while a generator or fiber ran: it is over, and the side that resumed it goes on (returned: the
 * fiber to rewind; NULL on the main stack, which cannot go on). The locals of that side can still be in scratch
 * when the stack ran out while the generator was rewound. */
EMSCRIPTEN_KEEPALIVE emscripten_fiber_t *phpn_web_stack_overflow(void) {
    PGen *g = phpn_cur_gen;
    if (!g || g->step || !g->caller_fiber) return NULL;
    ctx_land();
    g->overflow = true;
    return &((PCtx *)g->caller_fiber)->f;
}
#elif !defined(__EMSCRIPTEN__) && !defined(__x86_64__) && !defined(__aarch64__)
#error "phpn generators are not supported on this architecture yet"
#endif

#if defined(__EMSCRIPTEN__) && defined(PHPN_WEB_JSPI)
static __attribute__((noinline)) void gen_switch_in(PGen *g) {
    g->caller_sp = (void *)emscripten_stack_get_current();
    if (phpn_jspi_resume(g, g->sp == g->stack_top /* not started yet */)) g->overflow = true;
    _emscripten_stack_restore((uintptr_t)g->caller_sp);
}
static __attribute__((noinline)) void gen_switch_out(PGen *g) {
    g->sp = (void *)emscripten_stack_get_current();
    phpn_jspi_yield(g, g->state == 3 /* GEN_DONE */);
    _emscripten_stack_restore((uintptr_t)g->sp);
}
#elif defined(__EMSCRIPTEN__)
/* to the generator (from = caller) or back to the caller (from = generator) */
static void gen_switch_in(PGen *g) {
    g->caller_sp = (void *)emscripten_stack_get_current();
    PCtx *c = g->caller_fiber;
    emscripten_fiber_init_from_current_context(&c->f, c->buf, c->cap);
    ctx_swap(c, g->fiber);
}
static void gen_switch_out(PGen *g) {
    g->sp = (void *)emscripten_stack_get_current();
    ctx_swap(g->fiber, g->caller_fiber);
}
#else
void phpn_ctx_switch(void **save_sp, void *new_sp);
#define gen_switch_in(g) phpn_ctx_switch(&(g)->caller_sp, (g)->sp)
#define gen_switch_out(g) phpn_ctx_switch(&(g)->sp, (g)->caller_sp)
#endif

#define GEN_STACK_SIZE (256 * 1024)
/* the reserve below the stack overflow check's floor (see phpn_stack_mark): room for the builtins a PHP function
 * calls, and for making the Error */
static size_t stack_reserve(size_t size) {
    size_t r = size / 16;
    return r < 16 * 1024 ? 16 * 1024 : r > 256 * 1024 ? 256 * 1024 : r;
}
enum { GEN_NEW = 0, GEN_SUSPENDED, GEN_RUNNING, GEN_DONE };
#define MARK_STEP (4 * 1024)

#if defined(__EMSCRIPTEN__)
/* WebAssembly: the main C stack (-sSTACK_SIZE) has the check too. Natively it is the thread's stack, which the
 * system grows up to its limit (PHPN_MAX_DEPTH applies there); in wasm the memory below it is not the stack's, and
 * a deep recursion of frames with a large C part (try blocks keep a jmp_buf there) would run past its end. */
static char *main_top, *main_floor, *main_mark;
#endif

/* a PHP call below phpn_stack_mark (phpn_frame_push()): the mark goes MARK_STEP lower, or the stack is used up */
void phpn_stack_deeper(void) {
    PGen *g = phpn_cur_gen;
    char **markp, *floor, *top;
    if (g && !g->step && g->stack && g->mark == phpn_stack_mark) {
        markp = &g->mark;
        floor = g->floor;
        top = g->stack_top;
#if defined(__EMSCRIPTEN__)
    } else if (!g && main_mark && main_mark == phpn_stack_mark) {
        markp = &main_mark;
        floor = main_floor;
        top = main_top;
#endif
    } else {
        return; /* not on a stack of its own */
    }
#if defined(__EMSCRIPTEN__)
    char *sp = (char *)emscripten_stack_get_current();
#else
    char *sp = (char *)__builtin_frame_address(0);
#endif
    if (sp >= floor) {
        char *m = sp - MARK_STEP;
        *markp = phpn_stack_mark = m > floor ? m : floor;
        return;
    }
    /* used up: the Error is made in the reserve below the floor, with the check off meanwhile */
    phpn_stack_mark = NULL;
    char buf[160];
    snprintf(buf, sizeof buf, "Maximum call stack size of %zu bytes reached. Infinite recursion?", (size_t)(top - floor));
    Value msg = phpn_str_cstr(buf);
    Value ex = phpn_new(&cls_Error);
    if (cls_Error.ctor) cls_Error.ctor(ex, &cls_Error, 1, &msg);
    phpn_stack_mark = *markp;
    phpn_throw(ex);
}

#if defined(__EMSCRIPTEN__)
#include <limits.h>
/* The engine's stack (see phpn_js_low). Checked from some depth on (shallower calls cannot use it up): the engine
 * is asked whether it has room for 512 KB more (Module.phpnStackRoom, runtime/web/stack.js, pushes that much on
 * it): enough for the next 384 KB of calls with 128 KB to spare; near the end of the stack, whether it has 128 KB
 * more: enough for the next 64 KB of calls and, after them, the builtins they call and making the Error. How many
 * calls that is comes from the program (phpn_web_call_bytes, more than the most a PHP call was measured to take:
 * ~700 bytes at -O1 and above, a function with a try block and closures in V8's optimizing compiler, ~4 KB at -O0
 * in its baseline compiler).
 * The question costs a few microseconds per 128 KB when the answer is yes (none when it is no), about as much as
 * the calls it covers take, so a path down asks it only below the deepest depth an earlier path was asked at (the
 * high water mark, js_hw). A later path whose calls take more stack each could use the stack up above that mark
 * (runtime/web/stack.js says what then): every 16th time the calls come back up to 384 KB of calls above the first
 * question, and after an overflow Error, the mark is forgotten and the next path down is asked all the way. */
__attribute__((weak)) const int phpn_web_call_bytes = 6144;
/* calls a stack makes before the first question: as many as fit in the room it has at its bottom less 256 KB (for
 * the frames below the PHP calls, and the room the question asks for), at least PHPN_JS_START */
#define PHPN_JS_START 128
#define JS_NEVER_LOW (INT_MIN / 2)
static int js_start = PHPN_JS_START;
static bool js_on; /* off under JSPI and without Module.phpnStackRoom */
/* the window [phpn_js_low, js_high), the depth of the first check of the current stack and its high water mark */
int phpn_js_low = 0;
unsigned phpn_js_span = UINT_MAX;
static int js_high = INT_MAX, js_first = INT_MAX, js_hw = INT_MAX;
static unsigned js_ups;

EM_JS(int, phpn_js_stack_room, (int big), {
    const room = Module['phpnStackRoom'];
    return room ? room(big) : 1;
});

/* the room at the bottom of the stack in bytes, measured at startup; -1: no check (runtime/web/stack.js) */
EM_JS(int, phpn_js_stack_bottom, (void), {
    return Module['phpnStackRoom'] ? Module['phpnStackBottom'] : -1;
});

static inline int js_calls(int bytes) {
    return bytes / (phpn_web_call_bytes > 0 ? phpn_web_call_bytes : 6144);
}

static void js_set(int low, int high) {
    phpn_js_low = low;
    js_high = high;
    long long span = (long long)high - low;
    phpn_js_span = span > UINT_MAX ? UINT_MAX : (unsigned)span;
}

static inline int js_add(int depth, long long by) {
    long long c = depth + by;
    return c > INT_MAX ? INT_MAX : c < JS_NEVER_LOW ? JS_NEVER_LOW : (int)c;
}

/* a stack starts at depth: no check before its first one */
static void js_begin(int depth) {
    if (!js_on) return;
    js_hw = js_first = js_add(depth, js_start);
    js_set(JS_NEVER_LOW, js_first);
}

/* a stack stops (js_save()) at depth, and runs again (js_load()) at the depth it then has */
static inline int js_rel(int v, int depth) {
    return v == INT_MAX || v == JS_NEVER_LOW ? v : v - depth;
}

static inline int js_abs(int v, int depth) {
    return v == INT_MAX || v == JS_NEVER_LOW ? v : js_add(depth, v);
}

static void js_save(int w[4], int depth) {
    if (!js_on) return;
    w[0] = js_rel(phpn_js_low, depth);
    w[1] = js_rel(js_high, depth);
    w[2] = js_rel(js_first, depth);
    w[3] = js_rel(js_hw, depth);
}

static void js_load(const int w[4], int depth) {
    if (!js_on) return;
    js_first = js_abs(w[2], depth);
    js_hw = js_abs(w[3], depth);
    js_set(js_abs(w[0], depth), js_abs(w[1], depth));
}

/* the main stack's checks (phpn_init()) */
void phpn_web_main_stack(void) {
    main_top = (char *)emscripten_stack_get_base();
    char *end = (char *)emscripten_stack_get_end();
    main_floor = end + stack_reserve((size_t)(main_top - end));
    main_mark = phpn_stack_mark = (char *)emscripten_stack_get_current() - MARK_STEP;
#if !defined(PHPN_WEB_JSPI)
    /* JSPI: PHP code runs on the engine's secondary stacks (main and each generator or fiber body is a JSPI call),
     * and JavaScript called from there runs on the main stack, so the question would be asked of the wrong stack:
     * no check. A generator or fiber that uses up its stack ends with the Error in its resumer
     * (phpn_jspi_resume()), the main stack as with an uncaught Error (runtime/web/stack.js). */
    int bottom = phpn_js_stack_bottom();
    if (bottom < 0) return; /* no check: the engine's RangeError is handled where it ends up (stack.js) */
    if (js_calls(bottom - 256 * 1024) > js_start) js_start = js_calls(bottom - 256 * 1024);
    js_on = true;
    js_begin(phpn_depth);
#endif
}

static Value stack_overflow_error(void) {
    Value msg = phpn_str_cstr("Maximum call stack size of the JavaScript engine reached. Infinite recursion?");
    Value ex = phpn_new(&cls_Error);
    if (cls_Error.ctor) cls_Error.ctor(ex, &cls_Error, 1, &msg);
    return ex;
}

void phpn_js_stack_check(void) {
    int d = phpn_depth, again = js_calls(384 * 1024);
    if (d < phpn_js_low) {
        /* back up: the next path down is checked from the first check on (below the high water mark only every
         * 16th time) */
        if (!(++js_ups & 15)) js_hw = js_first;
        js_set(JS_NEVER_LOW, js_first);
        return;
    }
    if (d < js_hw) {
        js_set(js_add(js_first, -again), js_hw);
        return;
    }
    int next;
    if (phpn_js_stack_room(1)) next = js_add(d, again);
    else if (phpn_js_stack_room(0)) next = js_add(d, js_calls(64 * 1024));
    else next = -1;
    if (next >= 0) {
        js_hw = next;
        js_set(js_add(js_first, -again), next);
        return;
    }
    /* no room: the Error is made in what is left, with the check off meanwhile; the calls from where it is caught
     * are checked again, all the way down */
    js_set(0, INT_MAX);
    Value ex = stack_overflow_error();
    int t = phpn_try_top ? phpn_try_top->depth + 1 : 0;
    if (t < js_first) {
        js_hw = js_first;
        js_set(JS_NEVER_LOW, js_first);
    } else {
        js_hw = t;
        js_set(js_add(js_first, -again), t);
    }
    phpn_throw(ex);
}

/* The engine's stack ran out all the same (deep recursion in a builtin, such as var_dump() of deeply nested
 * arrays, or with the check off: Module.phpnStackRoom missing). Its RangeError unwinds every wasm frame up to
 * the JavaScript that called into wasm (runtime/web/stack.js). On the main stack the program ends as with an
 * uncaught Error. */
EMSCRIPTEN_KEEPALIVE void phpn_web_stack_fatal(void) {
    js_on = false;
    js_set(0, INT_MAX);
    phpn_stack_mark = NULL;
    phpn_try_top = NULL; /* the frames of every try are gone */
    phpn_throw(stack_overflow_error());
}
#endif

PGen *phpn_cur_gen = NULL;

/* list of all generators for the GC (weak references) */
PGen **phpn_gens = NULL;
size_t phpn_n_gens = 0;
static size_t cap_gens = 0;

static void gen_release_args(PGen *g);
#if defined(__EMSCRIPTEN__) && defined(PHPN_WEB_JSPI)
void phpn_gen_entry_jspi(void);
#define gen_entry phpn_gen_entry_jspi
__attribute__((noinline)) void gen_entry(void) {
#elif defined(__EMSCRIPTEN__)
static void gen_entry(void *arg) {
    (void)arg;
    ctx_land(); /* the side that started it stopped just now */
#else
static void gen_entry(void) {
#endif
    PGen *g = phpn_cur_gen;
#if defined(__EMSCRIPTEN__)
    js_begin(phpn_depth); /* it runs alone on the stack (it is rewound there) */
#endif
    PTry tr;
    tr.prev = NULL;
    tr.depth = phpn_depth;
    tr.silence = phpn_silence;
    tr.guards = phpn_magic_guards_n;
    PHPN_TRY_SP(tr);
    tr.iters = phpn_ht_iter_serial;
    phpn_try_top = &tr;
    if (PHPN_SETJMP(tr.jb) == 0) {
        g->retval = g->body(g);
    } else {
        g->exception = phpn_exception;
        g->has_exc = true;
    }
    phpn_try_top = NULL;
    g->state = GEN_DONE;
    g->cur_key = g->cur_val = PHPN_NULL;
    gen_release_args(g);
    gen_switch_out(g);
    abort(); /* never returns here */
}

/* The stacks of finished generators are kept for the next ones (a template engine makes a few generators per
 * render): a 256 KB block from the GC heap for every generator made collections frequent. The pool is a GC root;
 * a stack is only taken back once its generator has finished and switched off it. Not on WebAssembly, where the
 * fibers keep their own state about the stack. */
#ifndef __EMSCRIPTEN__
#define STACK_POOL 16
static char *stack_pool[STACK_POOL];
static int n_stack_pool;
static bool stack_pool_rooted;

static void stack_put(PGen *g) {
    if (!g->stack || n_stack_pool == STACK_POOL) return;
    if (!stack_pool_rooted) {
        phpn_gc_add_root(stack_pool, sizeof stack_pool);
        stack_pool_rooted = true;
    }
    stack_pool[n_stack_pool++] = g->stack;
    g->stack = g->stack_top = NULL;
    g->sp = NULL;
}
#endif

static char *stack_get(void) {
#ifndef __EMSCRIPTEN__
    if (n_stack_pool) {
        char *s = stack_pool[--n_stack_pool];
        stack_pool[n_stack_pool] = NULL;
        return s;
    }
#endif
    return phpn_alloc_atomic(GEN_STACK_SIZE);
}

/* a finished generator lets go of its by-reference arguments (their references count one holder less, as in PHP) */
static void gen_release_args(PGen *g) {
    for (int i = 0; i < g->argc; i++)
        if (g->argv[i].t == T_REF) {
            PBox *b = phpn_box_of(g->argv[i].p);
            if (b && b->rc > 0) b->rc--;
            g->argv[i] = PHPN_NULL;
        }
}

/* the generator function's stack frame while it runs: its arguments and $this as a stack trace shows them */
static void gen_frame_push(PGen *g, int line) {
    int d = phpn_frame_push(g->fi, line);
    phpn_frames[d].argv = g->argv;
    phpn_frames[d].argc = g->argc;
    if (g->this_.t == T_OBJECT) phpn_frames[d].obj = g->this_.o;
}

static PGen *gen_alloc(int argc, Value *argv, Value this_, PClass *called, PClosure *closure) {
    PGen *g = phpn_alloc(sizeof(PGen));
    g->argc = argc;
    g->argv = argc ? phpn_alloc(sizeof(Value) * (size_t)argc) : NULL;
    for (int i = 0; i < argc; i++) g->argv[i] = phpn_copy(argv[i]);
    g->this_ = this_;
    g->called = called;
    g->closure = closure;
    g->state = GEN_NEW;
    g->largest_key = -1;
    g->fi = phpn_depth > 0 ? phpn_frames[phpn_depth - 1].fi : NULL;
    return g;
}

/* the generator joins the GC's list and gets its Generator object */
static Value gen_object(PGen *g) {
    if (phpn_n_gens == cap_gens) {
        cap_gens = cap_gens ? cap_gens * 2 : 64;
        phpn_gens = realloc(phpn_gens, cap_gens * sizeof(PGen *));
    }
    phpn_gens[phpn_n_gens++] = g;
    Value obj = phpn_new(&cls_Generator);
    obj.o->props[0] = phpn_int((int64_t)(intptr_t)g); /* the conservative GC sees this as a pointer */
    g->obj = obj;
    return obj;
}

static size_t stack_guard_size(void);

/* g->stack (size bytes) set up to start gen_entry() on the first switch to it. The floor is above the guard page of
 * a fiber's own stack (stack_map()): a page is 16 KB on macOS and iOS on arm64, as large as the reserve of a small
 * stack, which would leave no room for making the Error */
static void stack_init(PGen *g, size_t size) {
    g->stack_size = size;
    g->stack_top = (char *)(((uintptr_t)(g->stack + size)) & ~(uintptr_t)15);
    g->floor = g->stack + (g->own_stack ? stack_guard_size() : 0) + stack_reserve(size);
    g->mark = g->stack_top - MARK_STEP;
#if defined(__EMSCRIPTEN__) && defined(PHPN_WEB_JSPI)
    g->sp = g->stack_top; /* its body starts in its own JSPI-suspendable call */
#elif defined(__EMSCRIPTEN__)
    /* the two sides' fiber structs (their locals' buffers grow as needed, see ctx_land()) */
    g->fiber = ctx_new();
    g->caller_fiber = ctx_new();
    emscripten_fiber_init(&((PCtx *)g->fiber)->f, gen_entry, NULL, g->stack, (size_t)(g->stack_top - g->stack), NULL, 0);
    g->sp = g->stack_top;
#elif defined(__x86_64__) && defined(_WIN32)
    void **sp = (void **)g->stack_top;
    for (int i = 0; i < 5; i++) *--sp = NULL; /* "shadow space" (32 bytes) + fake return address: rsp = 8 (mod 16) on entry */
    *--sp = (void *)gen_entry;  /* ret jumps here */
    for (int i = 0; i < 8; i++) *--sp = NULL;   /* 8 general-purpose registers */
    sp -= 21;                                    /* xmm6-xmm15 (160) + 8 bytes alignment */
    memset(sp, 0, 21 * sizeof(void *));
    g->sp = sp;
#elif defined(__x86_64__)
    void **sp = (void **)g->stack_top;
    *--sp = NULL;               /* fake return address for alignment */
    *--sp = (void *)gen_entry;  /* ret jumps here */
    for (int i = 0; i < 6; i++) *--sp = NULL;
    g->sp = sp;
#else
    char *sp = g->stack_top - 160;
    memset(sp, 0, 160);
    ((void **)sp)[11] = (void *)gen_entry; /* x30 (lr) */
    g->sp = sp;
#endif
}

Value phpn_gen_new(Value (*body)(PGen *), int argc, Value *argv, Value this_, PClass *called, PClosure *closure) {
    PGen *g = gen_alloc(argc, argv, this_, called, closure);
    g->body = body;
    g->stack = stack_get();
    stack_init(g, GEN_STACK_SIZE);
    return gen_object(g);
}

/* a stackless generator (PGen.step): no stack of its own, its step function runs on the consumer's */
Value phpn_gen_new_step(bool (*step)(PGen *), int argc, Value *argv, Value this_, PClass *called, PClosure *closure) {
    PGen *g = gen_alloc(argc, argv, this_, called, closure);
    g->step = step;
    return gen_object(g);
}

/* a stackless generator runs its step on this stack, inside its own try (an exception ends it, as in gen_entry()) */
static void resume_step(PGen *g) {
    g->state = GEN_RUNNING;
    PTry *caller_try = phpn_try_top;
    int caller_depth = phpn_depth, caller_line = phpn_line;
    if (g->fi) gen_frame_push(g, phpn_line);
    PTry tr;
    tr.prev = caller_try;
    tr.depth = phpn_depth;
    tr.silence = phpn_silence;
    tr.guards = phpn_magic_guards_n;
    PHPN_TRY_SP(tr);
    tr.iters = phpn_ht_iter_serial;
    phpn_try_top = &tr;
    if (PHPN_SETJMP(tr.jb) == 0) {
        if (g->step(g)) {
            g->state = GEN_SUSPENDED;
        } else {
            g->state = GEN_DONE;
            g->cur_key = g->cur_val = PHPN_NULL;
            gen_release_args(g);
        }
    } else {
        g->exception = phpn_exception;
        g->has_exc = true;
        g->state = GEN_DONE;
        g->cur_key = g->cur_val = PHPN_NULL;
        gen_release_args(g);
    }
    phpn_try_top = caller_try;
    phpn_depth = caller_depth;
    phpn_line = caller_line;
}

/* Runs g to its next yield. A generator inside `yield from $inner` (g->deleg) is not switched to: its delegate is
 * resumed in its place, and only when that one finishes or throws does g run again (its loop in
 * phpn_gen_yield_from() takes the return value or rethrows). A chain of n delegating generators (a template that
 * extends another, each block a generator) costs two stack switches per value instead of 2n. An exception of g is
 * left in g->exception (has_exc) for the caller. */
static void resume_in(PGen *g) {
    if (g->state == GEN_RUNNING || g->in_deleg) phpn_throwf(&cls_Error, "Cannot resume an already running generator");
    if (g->state == GEN_DONE) return;
    PGen *in = g->deleg;
    if (in && (g->throw_in || in->state == GEN_RUNNING || in->in_deleg))
        g->deleg = NULL; /* thrown into g at its yield (it leaves the yield from), or in cannot run now */
    else if (in) {
        int caller_depth = phpn_depth, caller_line = phpn_line;
        if (g->fi) gen_frame_push(g, phpn_line);
        phpn_line = g->susp_line; /* the delegate is called from g's yield from */
        in->sent = g->sent;
        in->moved = true;
        g->sent = PHPN_NULL;
        g->in_deleg = true;
        resume_in(in);
        g->in_deleg = false;
        phpn_depth = caller_depth;
        phpn_line = caller_line;
        if (in->state != GEN_DONE && !in->has_exc) {
            g->cur_key = in->cur_key;
            g->cur_val = phpn_deref(in->cur_val);
            return;
        }
        /* the delegate finished or threw: g goes on after its yield from */
    }
    if (g->step) {
        resume_step(g);
        return;
    }
    g->state = GEN_RUNNING;
    g->caller_gen = phpn_cur_gen;
    PTry *caller_try = phpn_try_top;
    int caller_depth = phpn_depth, caller_line = phpn_line;
    phpn_try_top = g->try_top;
    phpn_cur_gen = g;
    if (g->fi) gen_frame_push(g, phpn_line);
    /* resumed from another depth than before: the depths its try blocks recorded move with it (a fiber suspended
     * inside a generator that runs in it keeps its depths) */
    if (!g->susp_gen) {
        if (phpn_depth != g->base_depth)
            for (PTry *t = g->try_top; t; t = t->prev) t->depth += phpn_depth - g->base_depth;
        g->base_depth = phpn_depth;
    }
    char *caller_mark = phpn_stack_mark;
    phpn_stack_mark = g->mark;
#if defined(__EMSCRIPTEN__)
    int caller_js[4], caller_silence = phpn_silence, caller_guards = phpn_magic_guards_n;
    js_save(caller_js, caller_depth);
#endif
    gen_switch_in(g);
    /* the generator yielded or finished */
    phpn_stack_mark = caller_mark;
    phpn_cur_gen = g->caller_gen;
    g->try_top = phpn_try_top;
    phpn_try_top = caller_try;
    phpn_depth = caller_depth;
    g->susp_line = phpn_line;
    phpn_line = caller_line;
#if defined(__EMSCRIPTEN__)
    js_load(caller_js, caller_depth);
    if (g->overflow) {
        /* the engine's stack ran out in it (phpn_web_stack_overflow(), phpn_jspi_resume()): it ends with the Error, as if its
         * outermost call had thrown it (its finally blocks do not run) */
        g->overflow = false;
        phpn_silence = caller_silence;
        phpn_magic_guards_n = caller_guards;
        g->state = GEN_DONE;
        g->cur_key = g->cur_val = PHPN_NULL;
        g->exception = stack_overflow_error();
        g->has_exc = true;
    }
#endif
    if (g->state == GEN_DONE) {
#ifndef __EMSCRIPTEN__
        if (!g->own_stack) stack_put(g);
#endif
        phpn_gen_release(g);
        if (g->fin) {
            g->fin = false;
            if (g->obj.t == T_OBJECT) phpn_gc_forget_finalizer(g->obj.o); /* nothing left to finalize */
        }
    }
}

static void resume(PGen *g) {
    resume_in(g);
    if (g->has_exc) {
        g->has_exc = false;
        phpn_throw(g->exception);
    }
}

static Value do_yield(PGen *g) {
    if (__builtin_expect(g->forced, 0)) phpn_throwf(&cls_Error, "Cannot yield from finally in a force-closed generator");
    g->state = GEN_SUSPENDED;
    g->sent = PHPN_NULL;
#if defined(__EMSCRIPTEN__)
    js_save(g->js_win, phpn_depth);
#endif
    gen_switch_out(g);
    /* resumed */
#if defined(__EMSCRIPTEN__)
    js_load(g->js_win, phpn_depth);
#endif
    if (g->throw_in) {
        g->throw_in = false;
        Value e = g->pending_throw;
        g->pending_throw = PHPN_NULL;
        phpn_throw(e);
    }
    return g->sent;
}

Value phpn_gen_yield(PGen *g, Value key, Value val) {
    if (key.t == T_INT && key.i > g->largest_key) g->largest_key = key.i;
    g->cur_key = key;
    g->cur_val = val;
    return do_yield(g);
}

Value phpn_gen_yield_auto(PGen *g, Value val) {
    g->cur_key = phpn_int(++g->largest_key);
    g->cur_val = val;
    return do_yield(g);
}

static PGen *gen_of(Value obj) {
    if (obj.t != T_OBJECT || obj.o->cls != &cls_Generator) phpn_throwf(&cls_Error, "Not a generator");
    return (PGen *)(intptr_t)obj.o->props[0].i;
}

static void ensure_started(PGen *g) {
    if (g->state == GEN_NEW) resume(g);
}

Value phpn_gen_yield_from(PGen *g, Value src) {
    if (src.t == T_ARRAY) {
        PArr *a = src.a;
        a->rc++;
        for (uint32_t i = 0; i < a->used; i++) {
            if ((a->e[i].key.t == T_UNDEF)) continue;
            g->cur_key = a->e[i].key;
            g->cur_val = phpn_copy(phpn_deref(a->e[i].val));
            do_yield(g);
        }
        a->rc--;
        return PHPN_NULL;
    }
    if (__builtin_expect(g->forced, 0)) phpn_throwf(&cls_Error, "Cannot use \"yield from\" in a force-closed generator");
    if (src.t == T_OBJECT && src.o->cls == &cls_Generator) {
        PGen *in = gen_of(src);
        ensure_started(in);
        g->deleg = in;
        while (in->state != GEN_DONE) {
            g->cur_key = in->cur_key;
            g->cur_val = in->cur_val;
            Value s = do_yield(g); /* resume_in(g) has usually run `in` to its next yield (or end) already */
            if (!g->deleg) { /* it could not (in is running): resumed from here */
                in->sent = s;
                in->moved = true;
                resume(in);
                g->deleg = in;
                continue;
            }
            if (in->has_exc) {
                g->deleg = NULL;
                in->has_exc = false;
                phpn_throw(in->exception);
            }
        }
        g->deleg = NULL;
        return in->retval;
    }
    if (src.t == T_OBJECT) {
        PIter it;
        Value k, v;
        phpn_iter_begin(&it, src, NULL);
        while (phpn_iter_next(&it, &k, &v)) {
            g->cur_key = k;
            g->cur_val = v;
            do_yield(g);
        }
        phpn_iter_end(&it);
        return PHPN_NULL;
    }
    phpn_throwf(&cls_Error, "Can use \"yield from\" only with arrays and Traversables");
}

/* Methods of the Generator class (prelude) call this function */
PHPN_BUILTIN(__phpn_gen) {
    (void)self_;
    int op = (int)argv[0].i;
    PGen *g = (PGen *)(intptr_t)argv[1].i;
    Value arg = argc > 2 ? argv[2] : PHPN_NULL;
    switch (op) {
    case 0: /* current */
        ensure_started(g);
        return g->state == GEN_DONE ? PHPN_NULL : phpn_copy(phpn_deref(g->cur_val));
    case 1: /* key */
        ensure_started(g);
        return g->state == GEN_DONE ? PHPN_NULL : g->cur_key;
    case 2: /* next */
        ensure_started(g);
        g->moved = true;
        resume(g);
        return PHPN_NULL;
    case 3: /* valid */
        ensure_started(g);
        return phpn_bool(g->state != GEN_DONE);
    case 4: /* rewind */
        if (g->moved && g->state == GEN_DONE) phpn_throwf(&cls_Exception, "Cannot traverse an already closed generator");
        if (g->moved) phpn_throwf(&cls_Exception, "Cannot rewind a generator that was already run");
        ensure_started(g);
        return PHPN_NULL;
    case 5: /* send: runs to the first yield, resumes with the value as the yield result */
        ensure_started(g);
        if (g->state == GEN_DONE) return PHPN_NULL;
        g->moved = true;
        g->sent = arg;
        resume(g);
        return g->state == GEN_DONE ? PHPN_NULL : phpn_copy(phpn_deref(g->cur_val));
    case 6: /* getReturn: an unstarted generator runs to its first yield first (it may return before) */
        ensure_started(g);
        if (g->state != GEN_DONE || g->exception.t != T_NULL)
            phpn_throwf(&cls_Exception, "Cannot get return value of a generator that hasn't returned");
        return g->retval;
    case 7: /* throw */
        ensure_started(g);
        if (g->state == GEN_DONE) phpn_throw(arg);
        g->throw_in = true;
        g->pending_throw = arg;
        g->moved = true;
        resume(g);
        return g->state == GEN_DONE ? PHPN_NULL : phpn_copy(phpn_deref(g->cur_val));
    }
    return PHPN_NULL;
}

/* fast path for foreach ($gen as $k => $v) */
bool phpn_gen_iter_next(PIter *it, Value *k, Value *v) {
    PGen *g = gen_of(it->obj);
    if (!it->started) {
        it->started = true;
        if (g->moved && g->state == GEN_DONE) phpn_throwf(&cls_Exception, "Cannot traverse an already closed generator");
        if (g->moved) phpn_throwf(&cls_Exception, "Cannot rewind a generator that was already run");
        ensure_started(g);
    } else {
        g->moved = true;
        resume(g);
    }
    if (g->state == GEN_DONE) return false;
    *k = g->cur_key;
    *v = phpn_deref(g->cur_val);
    return true;
}

Value phpn_gen_by_ref(Value gen) {
    gen_of(gen)->by_ref = true;
    return gen;
}

Value *phpn_gen_cur_ref(Value gen) {
    PGen *g = gen_of(gen);
    return g->state != GEN_DONE && g->cur_val.t == T_REF ? g->cur_val.p : NULL;
}

/* ---------- finalization: a generator or fiber dropped while suspended ----------
 * PHP's destructor of a Generator runs the finally blocks it is suspended in (not its catch blocks), and a yield
 * there throws; a Fiber's destructor resumes it with a GracefulExit that no catch block catches, so its finally
 * blocks run, and Fiber::suspend() there throws. Both are done here by resuming it with the unwind exit thrown at
 * its yield (or suspend): the generated catch blocks test the classes they name, which it is not an instance of,
 * and finally blocks run on every exception. An exception a finally block throws propagates from where the object
 * was destroyed. runtime/gc.c decides when (the __destruct machinery: the object is finalizable while PGen.fin). */
static PClass cls_unwind_exit = {.name = "UnwindExit"};
Value phpn_unwind_exit;
PClass *phpn_cls_fiber;
bool phpn_fiber_fin; /* set by a program that uses Fiber and has finally blocks (CodeGen::assemble()) */

static Value unwind_exit(void) {
    if (phpn_unwind_exit.t != T_OBJECT) {
        PObj *o = phpn_alloc(sizeof(PObj));
        o->cls = &cls_unwind_exit;
        phpn_unwind_exit = phpn_obj_value(o);
        phpn_gc_add_root(&phpn_unwind_exit, sizeof(Value));
    }
    return phpn_unwind_exit;
}

static void fin_register(PGen *g, PObj *o) {
    g->fin = true;
    o->cls->flags |= CLS_EAGER_DTOR; /* (only programs that have such generators or fibers come here) */
    phpn_gc_register_finalizer(o);
}

Value phpn_gen_fin(Value gen) {
    fin_register(gen_of(gen), gen.o);
    return gen;
}

static Value fiber_run(PGen *f);

void phpn_gen_finalize(PObj *o) {
    PGen *g = (PGen *)(intptr_t)o->props[0].i; /* (Generator: its PGen; Fiber: its handle $h) */
    if (!g || !g->fin) return;
    g->fin = false;
    /* (in_deleg: it runs its delegate, which a fiber suspended inside: part of that fiber's stack) */
    if (g->state != GEN_SUSPENDED || g->step || g->in_deleg) return;
    g->forced = true;
    g->deleg = NULL; /* it leaves its yield from */
    g->throw_in = true;
    g->pending_throw = unwind_exit();
    if (o->cls == &cls_Generator) {
        resume_in(g);
        if (g->has_exc) {
            g->has_exc = false;
            Value e = g->exception;
            if (!phpn_is_unwind_exit(e)) phpn_throw(e);
            g->exception = PHPN_NULL;
        }
        return;
    }
    PTry tr;
    PHPN_TRY(tr);
    if (PHPN_SETJMP(tr.jb) == 0) {
        fiber_run(g);
        phpn_try_top = tr.prev;
    } else {
        phpn_try_top = tr.prev;
        if (!phpn_is_unwind_exit(phpn_exception)) phpn_throw(phpn_exception);
        g->threw = false;
    }
}

/* ---------- Fiber (lib/fiber.php) ----------
 * A fiber is a PGen whose body calls the fiber's callable: it runs on its own stack like a generator, and
 * Fiber::suspend() switches back to whoever started or resumed it from any depth (also from inside a generator
 * that runs in the fiber: susp_gen then records that generator, for the GC's scan of the suspended stacks). */
/* fiber.stack_size (ini, as in PHP): a fiber's stack; 0 = the default. Native targets reserve it as address space
 * (pages are only used as the stack grows into them), so the default is as large as a main thread's stack: PHP
 * calls run on it. WebAssembly has no such reservation: the whole stack is allocated, and a fiber with ASYNCIFY
 * also keeps the wasm locals of its suspended calls in a buffer of their size (see ctx_land()). */
size_t phpn_fiber_stack_size = 0;
#if defined(__EMSCRIPTEN__)
#define FIBER_STACK_DEFAULT (1024 * 1024)
#else
#define FIBER_STACK_DEFAULT (8 * 1024 * 1024)
#endif
#define FIBER_STACK_MIN (64 * 1024)
static PGen *cur_fiber;

#if !defined(__EMSCRIPTEN__) && !defined(_WIN32)
#include <sys/mman.h>
#include <unistd.h>
#endif
#if defined(_WIN32)
#include <windows.h>
#endif

/* the guard page at the bottom of a fiber's stack (none on WebAssembly) */
static size_t stack_guard_size(void) {
#if defined(__EMSCRIPTEN__)
    return 0;
#elif defined(_WIN32)
    return 4096;
#else
    static size_t page;
    if (!page) {
        long ps = sysconf(_SC_PAGESIZE);
        page = ps > 0 ? (size_t)ps : 4096;
    }
    return page;
#endif
}

/* a fiber's stack, outside the GC heap (its used part is scanned from sp, as a generator's); the lowest page is a
 * guard page on native targets */
static char *stack_map(size_t size) {
#if defined(__EMSCRIPTEN__)
    return malloc(size);
#elif defined(_WIN32)
    char *p = VirtualAlloc(NULL, size, MEM_RESERVE | MEM_COMMIT, PAGE_READWRITE);
    DWORD old;
    if (p) VirtualProtect(p, stack_guard_size(), PAGE_NOACCESS, &old);
    return p;
#else
#ifndef MAP_NORESERVE
#define MAP_NORESERVE 0
#endif
    void *p = mmap(NULL, size, PROT_READ | PROT_WRITE, MAP_PRIVATE | MAP_ANONYMOUS | MAP_NORESERVE, -1, 0);
    if (p == MAP_FAILED) return NULL;
    mprotect(p, stack_guard_size(), PROT_NONE);
    return p;
#endif
}

static void stack_unmap(char *p, size_t size) {
#if defined(__EMSCRIPTEN__)
    (void)size;
    free(p);
#elif defined(_WIN32)
    (void)size;
    VirtualFree(p, 0, MEM_RELEASE);
#else
    munmap(p, size);
#endif
}

#ifndef __EMSCRIPTEN__
/* the stacks of finished or collected fibers, kept for the next ones (a fiber per task makes many) */
#define FIBER_POOL 8
static struct { char *p; size_t size; } fiber_pool[FIBER_POOL];
static int n_fiber_pool;
#endif

static char *fiber_stack_get(size_t size) {
#ifndef __EMSCRIPTEN__
    for (int i = n_fiber_pool - 1; i >= 0; i--)
        if (fiber_pool[i].size == size) {
            char *p = fiber_pool[i].p;
            fiber_pool[i] = fiber_pool[--n_fiber_pool];
            return p;
        }
#endif
    return stack_map(size);
}

void phpn_gen_release(PGen *g) {
    if (phpn_ht_iters_used) phpn_ht_iters_drop_owner(g); /* a by-reference foreach it was suspended in */
    free(g->frames);
    g->frames = NULL;
    g->cap_frames = 0;
    /* The part of the stack that was used is cleared before the memory is used again (malloc() does not clear it,
     * and a pooled stack is not mapped afresh), or the GC's scan of the next stack made there could find this one's
     * stale pointers in the slots its frames leave unset and keep its garbage alive (a dropped suspended fiber its
     * suspended successor, and so on). Native generator stacks are already back in their pool (stack_put()). */
    if (g->stack && g->mark) {
        memset(g->mark, 0, (size_t)(g->stack_top - g->mark)); /* where its PHP calls went */
        g->mark = NULL;
    }
    if (g->own_stack && g->stack) {
#ifndef __EMSCRIPTEN__
        if (n_fiber_pool < FIBER_POOL) {
            fiber_pool[n_fiber_pool].p = g->stack;
            fiber_pool[n_fiber_pool++].size = g->stack_size;
        } else
#endif
            stack_unmap(g->stack, g->stack_size);
        g->stack = g->stack_top = NULL;
        g->floor = NULL;
        g->own_stack = false;
    }
#if defined(__EMSCRIPTEN__) && !defined(PHPN_WEB_JSPI)
    ctx_free(g->fiber);
    ctx_free(g->caller_fiber);
    g->fiber = g->caller_fiber = NULL;
#endif
}

static Value fiber_body(PGen *g) {
    phpn_line = 0; /* its frame's line: called by the Fiber, "[internal function]" in a stack trace */
    return phpn_call_value(g->this_, g->argc, g->argv);
}

static Value fiber_run(PGen *f) {
    PGen *prev = cur_fiber;
    cur_fiber = f;
    resume_in(f);
    cur_fiber = prev;
    if (f->has_exc) {
        f->has_exc = false;
        f->threw = true;
        phpn_throw(f->exception);
    }
    return f->state == GEN_DONE ? PHPN_NULL : f->cur_val;
}

static PGen *fiber_of(Value h) { return (PGen *)(intptr_t)h.i; }

__attribute__((noreturn)) static void fiber_error(const char *msg) {
    PClass *c = phpn_class_find("FiberError", 10); /* declared by lib/fiber.php */
    phpn_throwf(c ? c : &cls_Error, "%s", msg);
}

PHPN_BUILTIN(__phpn_fiber) {
    (void)self_;
    int op = (int)argv[0].i;
    Value a1 = argc > 1 ? argv[1] : PHPN_NULL, a2 = argc > 2 ? argv[2] : PHPN_NULL;
    switch (op) {
    case 0: { /* new: (fiber object, callable) -> handle; its stack is made by start() */
        if (a1.t == T_OBJECT) phpn_cls_fiber = a1.o->cls;
        PGen *g = phpn_alloc(sizeof(PGen));
        g->body = fiber_body;
        g->this_ = a2;
        g->obj = a1;
        g->state = GEN_NEW;
        if (phpn_n_gens == cap_gens) {
            cap_gens = cap_gens ? cap_gens * 2 : 64;
            phpn_gens = realloc(phpn_gens, cap_gens * sizeof(PGen *));
        }
        phpn_gens[phpn_n_gens++] = g;
        return phpn_int((int64_t)(intptr_t)g); /* the conservative GC sees this as a pointer */
    }
    case 1: { /* start(h, args) */
        PGen *f = fiber_of(a1);
        if (f->state != GEN_NEW) fiber_error("Cannot start a fiber that has already been started");
        if (a2.t == T_ARRAY && a2.a->count) {
            f->argc = (int)a2.a->count;
            f->argv = phpn_alloc(sizeof(Value) * (size_t)f->argc);
            int i = 0;
            for (uint32_t k = 0; k < a2.a->used; k++)
                if (a2.a->e[k].key.t != T_UNDEF) f->argv[i++] = phpn_copy(phpn_deref(a2.a->e[k].val));
        }
        size_t size = phpn_fiber_stack_size ? phpn_fiber_stack_size : FIBER_STACK_DEFAULT;
        if (size < FIBER_STACK_MIN) size = FIBER_STACK_MIN;
        f->stack = fiber_stack_get(size);
        if (!f->stack) fiber_error("Fiber stack allocate failed: out of memory");
        f->own_stack = true;
        stack_init(f, size);
        if (phpn_fiber_fin && f->obj.t == T_OBJECT) fin_register(f, f->obj.o);
        return fiber_run(f);
    }
    case 2: case 3: { /* resume(h, value), throw(h, exception) */
        PGen *f = fiber_of(a1);
        if (f->state != GEN_SUSPENDED) fiber_error("Cannot resume a fiber that is not suspended");
        if (op == 2) f->sent = a2;
        else {
            f->throw_in = true;
            f->pending_throw = a2;
        }
        return fiber_run(f);
    }
    case 4: { /* getReturn(h) */
        PGen *f = fiber_of(a1);
        if (f->state == GEN_DONE) {
            if (!f->threw) return f->retval;
            fiber_error("Cannot get fiber return value: The fiber threw an exception");
        }
        fiber_error(f->state == GEN_NEW ? "Cannot get fiber return value: The fiber has not been started"
                                        : "Cannot get fiber return value: The fiber has not returned");
    }
    case 5: /* status(h): 0 new, 1 suspended, 2 running, 3 terminated */
        return phpn_int(fiber_of(a1)->state);
    case 6: { /* suspend(value) */
        PGen *f = cur_fiber;
        if (!f) fiber_error("Cannot suspend outside of a fiber");
        if (f->forced) fiber_error("Cannot suspend in a force-closed fiber");
        f->cur_val = a1;
        f->sent = PHPN_NULL;
        f->state = GEN_SUSPENDED;
        PGen *in = phpn_cur_gen;
        PTry *try_top = phpn_try_top;
        int depth = phpn_depth;
        f->susp_gen = in != f ? in : NULL;
        /* its frames (from where its function was called) are kept: it may be resumed from another depth, where
         * they are put back (resume_in() moved the depths of its try blocks) */
        int base = f->base_depth, nfr = depth - base;
        bool rebase = !f->susp_gen && nfr >= 0;
        PFrame kept[8], *saved = kept; /* (on its own stack while it is suspended: no allocation, scanned with it) */
        if (rebase && nfr > 8) {
            saved = f->frames;
            if (nfr > f->cap_frames) {
                free(f->frames);
                f->cap_frames = nfr + 8;
                f->frames = malloc(sizeof(PFrame) * (size_t)f->cap_frames);
                if (!f->frames) {
                    fputs("phpn: out of memory for the frames of a fiber\n", stderr);
                    abort();
                }
                saved = f->frames;
            }
        }
        if (rebase) memcpy(saved, &phpn_frames[base], sizeof(PFrame) * (size_t)nfr);
        char *mark = phpn_stack_mark;
#if defined(__EMSCRIPTEN__)
        int js_win[4];
        js_save(js_win, depth);
#endif
        gen_switch_out(f);
        /* resumed (resume_in() made it the current generator: the code that runs is that of `in`) */
        phpn_stack_mark = mark;
        f->susp_gen = NULL;
        phpn_cur_gen = in;
        phpn_try_top = try_top;
        if (rebase && f->base_depth != base) {
            if (f->base_depth + nfr >= PHPN_MAX_DEPTH) phpn_depth_overflow();
            depth = f->base_depth + nfr;
        }
        if (rebase) memcpy(&phpn_frames[f->base_depth], saved, sizeof(PFrame) * (size_t)nfr);
        phpn_depth = depth;
#if defined(__EMSCRIPTEN__)
        js_load(js_win, depth);
#endif
        if (f->throw_in) {
            f->throw_in = false;
            Value e = f->pending_throw;
            f->pending_throw = PHPN_NULL;
            phpn_throw(e);
        }
        return f->sent;
    }
    case 7: /* getCurrent() */
        return cur_fiber ? cur_fiber->obj : PHPN_NULL;
    }
    return PHPN_NULL;
}
