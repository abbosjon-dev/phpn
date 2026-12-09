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

EM_ASYNC_JS(void, phpn_jspi_resume, (void *g, int first), {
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
    if (s.err) { const e = s.err; s.err = null; gens.delete(g); throw e; }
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
/* WebAssembly: emscripten fibers (needs -sASYNCIFY); sp/caller_sp only keep stack addresses for the GC */
#include <emscripten/fiber.h>
#include <emscripten/stack.h>
#define ASYNC_STACK_SIZE (64 * 1024)
/* a Fiber's: the locals of every wasm frame between the fiber's entry and its Fiber::suspend() are unwound into it,
 * and fibers suspend from deeper in a call chain than generators yield (a garbage collection then unwinds into
 * emscripten's own -sASYNCIFY_STACK_SIZE buffer, which keeps the depth to about 1500 PHP calls) */
#define FIBER_ASYNC_SIZE (256 * 1024)
#else
#error "phpn generators are not supported on this architecture yet"
#endif

#if defined(__EMSCRIPTEN__) && defined(PHPN_WEB_JSPI)
static __attribute__((noinline)) void gen_switch_in(PGen *g) {
    g->caller_sp = (void *)emscripten_stack_get_current();
    phpn_jspi_resume(g, g->sp == g->stack_top /* not started yet */);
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
    emscripten_fiber_init_from_current_context((emscripten_fiber_t *)g->caller_fiber,
        (char *)g->caller_fiber + sizeof(emscripten_fiber_t), g->async_size);
    emscripten_fiber_swap((emscripten_fiber_t *)g->caller_fiber, (emscripten_fiber_t *)g->fiber);
}
static void gen_switch_out(PGen *g) {
    g->sp = (void *)emscripten_stack_get_current();
    emscripten_fiber_swap((emscripten_fiber_t *)g->fiber, (emscripten_fiber_t *)g->caller_fiber);
}
#else
void phpn_ctx_switch(void **save_sp, void *new_sp);
#define gen_switch_in(g) phpn_ctx_switch(&(g)->caller_sp, (g)->sp)
#define gen_switch_out(g) phpn_ctx_switch(&(g)->sp, (g)->caller_sp)
#endif

#define GEN_STACK_SIZE (256 * 1024)
enum { GEN_NEW = 0, GEN_SUSPENDED, GEN_RUNNING, GEN_DONE };

PGen *phpn_cur_gen = NULL;

/* list of all generators for the GC (weak references) */
PGen **phpn_gens = NULL;
size_t phpn_n_gens = 0;
static size_t cap_gens = 0;

#if defined(__EMSCRIPTEN__) && defined(PHPN_WEB_JSPI)
void phpn_gen_entry_jspi(void);
#define gen_entry phpn_gen_entry_jspi
__attribute__((noinline)) void gen_entry(void) {
#elif defined(__EMSCRIPTEN__)
static void gen_entry(void *arg) {
    (void)arg;
#else
static void gen_entry(void) {
#endif
    PGen *g = phpn_cur_gen;
    PTry tr;
    tr.prev = NULL;
    tr.depth = phpn_depth;
    tr.silence = phpn_silence;
    tr.guards = phpn_magic_guards_n;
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

Value phpn_gen_new(Value (*body)(PGen *), int argc, Value *argv, Value this_, PClass *called, PClosure *closure) {
    PGen *g = gen_alloc(argc, argv, this_, called, closure);
    g->body = body;
    g->stack = stack_get();
    g->stack_top = (char *)(((uintptr_t)(g->stack + GEN_STACK_SIZE)) & ~(uintptr_t)15);
#if defined(__EMSCRIPTEN__) && defined(PHPN_WEB_JSPI)
    g->sp = g->stack_top;
#elif defined(__EMSCRIPTEN__)
    /* fiber struct + asyncify buffer in one malloc block (not scanned: the spilled pointers live on the C stack) */
    g->async_size = ASYNC_STACK_SIZE;
    g->fiber = malloc(sizeof(emscripten_fiber_t) + ASYNC_STACK_SIZE);
    g->caller_fiber = malloc(sizeof(emscripten_fiber_t) + ASYNC_STACK_SIZE);
    emscripten_fiber_init((emscripten_fiber_t *)g->fiber, gen_entry, NULL, g->stack, GEN_STACK_SIZE,
        (char *)g->fiber + sizeof(emscripten_fiber_t), ASYNC_STACK_SIZE);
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
    if (g->fi) phpn_frame_push(g->fi, phpn_line);
    PTry tr;
    tr.prev = caller_try;
    tr.depth = phpn_depth;
    tr.silence = phpn_silence;
    tr.guards = phpn_magic_guards_n;
    phpn_try_top = &tr;
    if (PHPN_SETJMP(tr.jb) == 0) {
        if (g->step(g)) {
            g->state = GEN_SUSPENDED;
        } else {
            g->state = GEN_DONE;
            g->cur_key = g->cur_val = PHPN_NULL;
        }
    } else {
        g->exception = phpn_exception;
        g->has_exc = true;
        g->state = GEN_DONE;
        g->cur_key = g->cur_val = PHPN_NULL;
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
        int caller_depth = phpn_depth;
        if (g->fi) phpn_frame_push(g->fi, phpn_line);
        in->sent = g->sent;
        in->moved = true;
        g->sent = PHPN_NULL;
        g->in_deleg = true;
        resume_in(in);
        g->in_deleg = false;
        phpn_depth = caller_depth;
        if (in->state != GEN_DONE && !in->has_exc) {
            g->cur_key = in->cur_key;
            g->cur_val = in->cur_val;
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
    if (g->fi) phpn_frame_push(g->fi, phpn_line);
    gen_switch_in(g);
    /* the generator yielded or finished */
    phpn_cur_gen = g->caller_gen;
    g->try_top = phpn_try_top;
    phpn_try_top = caller_try;
    phpn_depth = caller_depth;
    phpn_line = caller_line;
#ifndef __EMSCRIPTEN__
    if (g->state == GEN_DONE) stack_put(g);
#endif
}

static void resume(PGen *g) {
    resume_in(g);
    if (g->has_exc) {
        g->has_exc = false;
        phpn_throw(g->exception);
    }
}

static Value do_yield(PGen *g) {
    g->state = GEN_SUSPENDED;
    g->sent = PHPN_NULL;
    gen_switch_out(g);
    /* resumed */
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
        return g->state == GEN_DONE ? PHPN_NULL : g->cur_val;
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
        return g->state == GEN_DONE ? PHPN_NULL : g->cur_val;
    case 6: /* getReturn */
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
        return g->state == GEN_DONE ? PHPN_NULL : g->cur_val;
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
    *v = g->cur_val;
    return true;
}

/* ---------- Fiber (lib/fiber.php) ----------
 * A fiber is a PGen whose body calls the fiber's callable: it runs on its own stack like a generator, and
 * Fiber::suspend() switches back to whoever started or resumed it from any depth (also from inside a generator
 * that runs in the fiber: susp_gen then records that generator, for the GC's scan of the suspended stacks). */
#define FIBER_STACK_SIZE (1024 * 1024)
static PGen *cur_fiber;

static Value fiber_body(PGen *g) {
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
    PClass *c = phpn_class_lookup("FiberError", 10, false); /* declared by lib/fiber.php */
    phpn_throwf(c ? c : &cls_Error, "%s", msg);
}

PHPN_BUILTIN(__phpn_fiber) {
    (void)self_;
    int op = (int)argv[0].i;
    Value a1 = argc > 1 ? argv[1] : PHPN_NULL, a2 = argc > 2 ? argv[2] : PHPN_NULL;
    switch (op) {
    case 0: { /* new: (fiber object, callable) -> handle */
        PGen *g = phpn_alloc(sizeof(PGen));
        g->body = fiber_body;
        g->this_ = a2;
        g->obj = a1;
        g->state = GEN_NEW;
        g->stack = phpn_alloc_atomic(FIBER_STACK_SIZE);
        g->stack_top = (char *)(((uintptr_t)(g->stack + FIBER_STACK_SIZE)) & ~(uintptr_t)15);
#if defined(__EMSCRIPTEN__) && defined(PHPN_WEB_JSPI)
        g->sp = g->stack_top; /* its body starts in its own JSPI-suspendable call, as a generator's */
#elif defined(__EMSCRIPTEN__)
        /* an emscripten fiber, as a generator (phpn_gen_new()): freed with the PGen by the GC (scan_suspended_gens()) */
        g->async_size = FIBER_ASYNC_SIZE;
        g->fiber = malloc(sizeof(emscripten_fiber_t) + FIBER_ASYNC_SIZE);
        g->caller_fiber = malloc(sizeof(emscripten_fiber_t) + FIBER_ASYNC_SIZE);
        emscripten_fiber_init((emscripten_fiber_t *)g->fiber, gen_entry, NULL, g->stack, FIBER_STACK_SIZE,
            (char *)g->fiber + sizeof(emscripten_fiber_t), FIBER_ASYNC_SIZE);
        g->sp = g->stack_top;
#elif defined(__x86_64__) && defined(_WIN32)
        void **sp = (void **)g->stack_top;
        for (int i = 0; i < 5; i++) *--sp = NULL;
        *--sp = (void *)gen_entry;
        for (int i = 0; i < 8; i++) *--sp = NULL;
        sp -= 21;
        memset(sp, 0, 21 * sizeof(void *));
        g->sp = sp;
#elif defined(__x86_64__)
        void **sp = (void **)g->stack_top;
        *--sp = NULL;
        *--sp = (void *)gen_entry;
        for (int i = 0; i < 6; i++) *--sp = NULL;
        g->sp = sp;
#else
        char *sp = g->stack_top - 160;
        memset(sp, 0, 160);
        ((void **)sp)[11] = (void *)gen_entry;
        g->sp = sp;
#endif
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
        f->cur_val = a1;
        f->sent = PHPN_NULL;
        f->state = GEN_SUSPENDED;
        PGen *in = phpn_cur_gen;
        PTry *try_top = phpn_try_top;
        int depth = phpn_depth;
        f->susp_gen = in != f ? in : NULL;
        gen_switch_out(f);
        /* resumed (resume_in() made it the current generator: the code that runs is that of `in`) */
        f->susp_gen = NULL;
        phpn_cur_gen = in;
        phpn_try_top = try_top;
        phpn_depth = depth;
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
