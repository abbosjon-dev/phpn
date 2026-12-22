/*
 * phpn eval() interpreter: runs PHP code that exists only at run time (module 'interp', src/Driver.php;
 * docs/language/eval-include.md). Linked only into programs that need it.
 *
 * The code is parsed by phpn's own lexer, parser and name resolver, which are PHP compiled into the program
 * (lib/interp.php: __phpn_interp_parse()). This file walks the resulting AST — objects of the Phpn\Ast\* classes,
 * read through their property slots — and evaluates it with the same runtime functions the compiled code uses, so
 * the two behave alike and share everything:
 *
 *  - eval() runs in the scope of the call: the compiled function's variables are the interpreter's variables
 *    (PhpnScope pointers), $this and the class scope included;
 *  - interpreted code calls compiled functions, methods and closures directly (phpn_func_table, PMethodInfo),
 *    including by-reference parameters (tables generated for interpreter builds, src/Compiler/CodeGen.php);
 *  - functions declared by interpreted code are found by name from compiled code (phpn_func_hook), and its closures
 *    are ordinary Closure values;
 *  - classes declared by interpreted code are real PClass structures: compiled code instantiates them, calls their
 *    methods through the usual dispatch (each method gets one of a fixed pool of C trampolines), reads their
 *    properties by slot, and they may extend compiled classes and implement compiled interfaces.
 *
 * Variables are boxes (Value *), like the compiled code's by-reference variables. Control flow (break / continue /
 * return) is a status in the frame; exceptions use the runtime's setjmp/longjmp (PTry); generators run the
 * interpreter on the generator's own stack (runtime/gen.c), so `yield` works at any depth of the walk.
 */
#include "phpn.h"

#include <math.h>
#include <stdarg.h>
#include <stddef.h>
#include <stdio.h>
#include <stdlib.h>
#include <string.h>
#include <strings.h>
#include <limits.h>
#include <sys/stat.h>

/* ===================== AST access ===================== */

#define KINDS(X)                                                                                                       \
    X(IntLit) X(FloatLit) X(StrLit) X(BoolLit) X(NullLit) X(Interp) X(Variable) X(VarVar) X(Index) X(ArrayItem)        \
    X(ArrayLit) X(Assign) X(Binary) X(Unary) X(Cast) X(IncDec) X(Ternary) X(Arg) X(DefaultArg) X(AssignRef)            \
    X(FirstClassCallable) X(Call) X(CallValue) X(ConstFetch) X(Isset_) X(Empty_) X(Exit_) X(Print_) X(Param)           \
    X(ClosureUse) X(Closure) X(MatchArm) X(Match_) X(Echo_) X(ExprStmt) X(InlineHtml) X(Block) X(Nop) X(If_) X(While_) \
    X(DoWhile) X(For_) X(Foreach_) X(SwitchCase) X(Switch_) X(Goto_) X(Label) X(Break_) X(Continue_) X(Return_)        \
    X(FunctionDecl) X(Unset_) X(Global_) X(StaticVar) X(ConstDecl) X(ClassConst) X(PropDecl) X(MethodDecl)             \
    X(ClassDecl) X(New_) X(PropFetch) X(MethodCall) X(StaticCall) X(StaticPropFetch) X(ClassConstFetch) X(DynClassConstFetch) X(Instanceof_) \
    X(Silence) X(Clone_) X(Throw_) X(MagicConst) X(CatchClause) X(Try_) X(Namespace_) X(Use_) X(Include_) X(Yield_)     \
    X(YieldFrom)

enum {
    K_NONE,
#define X(k) K_##k,
    KINDS(X)
#undef X
    K_COUNT
};

static const char *const kind_names[] = {
    "",
#define X(k) #k,
    KINDS(X)
#undef X
};

#define FIELDS(X)                                                                                                      \
    X(IntLit, value) X(FloatLit, value) X(StrLit, value) X(BoolLit, value) X(Interp, parts) X(Variable, name)           \
    X(VarVar, name) X(Index, base) X(Index, key) X(ArrayItem, key) X(ArrayItem, value) X(ArrayItem, unpack)             \
    X(ArrayItem, byRef)                                                                                                \
    X(ArrayLit, items) X(Assign, target) X(Assign, value) X(Assign, op) X(Binary, op) X(Binary, left)                  \
    X(Binary, right) X(Unary, op) X(Unary, expr) X(Cast, type) X(Cast, expr) X(IncDec, target) X(IncDec, inc)           \
    X(IncDec, prefix) X(Ternary, cond) X(Ternary, then) X(Ternary, else) X(Arg, value) X(Arg, unpack) X(Arg, name)      \
    X(AssignRef, target) X(AssignRef, source) X(FirstClassCallable, call) X(Call, name) X(Call, args)                  \
    X(Call, fallback) X(CallValue, callee) X(CallValue, args) X(ConstFetch, name) X(ConstFetch, fallback)              \
    X(Isset_, vars) X(Empty_, expr) X(Exit_, expr) X(Print_, expr) X(Param, name) X(Param, default) X(Param, byRef)     \
    X(Param, variadic) X(Param, type) X(Param, promote) X(Param, promoteReadonly) X(Param, promoteSetVis)               \
    X(Param, virtual) X(ClosureUse, name)                                                                              \
    X(ClosureUse, byRef) X(Closure, params) X(Closure, uses) X(Closure, body) X(Closure, arrowExpr)                    \
    X(Closure, isArrow) X(Closure, isStatic) X(MatchArm, conds) X(MatchArm, body) X(Match_, subject)                   \
    X(Match_, arms) X(Echo_, exprs) X(ExprStmt, expr) X(InlineHtml, text) X(Block, stmts) X(If_, cond) X(If_, then)    \
    X(If_, elseifs) X(If_, else) X(While_, cond) X(While_, body) X(DoWhile, body) X(DoWhile, cond) X(For_, init)       \
    X(For_, cond) X(For_, step) X(For_, body) X(Foreach_, subject) X(Foreach_, keyVar) X(Foreach_, valueVar)           \
    X(Foreach_, byRef) X(Foreach_, body) X(SwitchCase, cond) X(SwitchCase, body) X(Switch_, subject)                  \
    X(Switch_, cases) X(Break_, levels) X(Continue_, levels) X(Return_, expr) X(FunctionDecl, name)                   \
    X(FunctionDecl, params) X(FunctionDecl, body) X(Unset_, targets) X(Global_, names) X(StaticVar, vars)              \
    X(ConstDecl, consts) X(ClassConst, name) X(ClassConst, value) X(ClassConst, vis) X(PropDecl, name)                \
    X(PropDecl, default) X(PropDecl, vis) X(PropDecl, static) X(PropDecl, readonly) X(PropDecl, type)                  \
    X(PropDecl, setVis) X(PropDecl, virtual) X(PropDecl, hooks)                                                        \
    X(MethodDecl, byRefReturn) X(FunctionDecl, byRefReturn) X(Closure, byRefReturn) X(MethodDecl, name) X(MethodDecl, params) X(MethodDecl, body) X(MethodDecl, vis) X(MethodDecl, static)             \
    X(MethodDecl, abstract) X(MethodDecl, returnType) X(ClassDecl, traits) X(ClassDecl, name) X(ClassDecl, parent)    \
    X(ClassDecl, interfaces) X(ClassDecl, flags) X(ClassDecl, consts) X(ClassDecl, props) X(ClassDecl, methods)        \
    X(New_, anonClass) X(New_, class) X(New_, args) X(PropFetch, obj) X(PropFetch, name) X(PropFetch, nullsafe)       \
    X(MethodCall, obj) X(MethodCall, name) X(MethodCall, args) X(MethodCall, nullsafe) X(StaticCall, class)           \
    X(StaticCall, name) X(StaticCall, args) X(StaticPropFetch, class) X(StaticPropFetch, name)                        \
    X(ClassConstFetch, class) X(ClassConstFetch, name) X(DynClassConstFetch, class) X(DynClassConstFetch, name) X(Instanceof_, expr) X(Instanceof_, class) X(Silence, expr)     \
    X(Clone_, expr) X(Clone_, with) X(Throw_, expr) X(MagicConst, name) X(MagicConst, resolved) X(CatchClause, types)                 \
    X(CatchClause, var) X(CatchClause, body) X(Try_, body) X(Try_, catches) X(Try_, finally) X(Include_, path)        \
    X(Include_, kind) X(Yield_, key) X(Yield_, value) X(YieldFrom, expr)

#define X(c, f) static int F_##c##_##f;
FIELDS(X)
#undef X
static int F_line;

/* a slot may hold a reference (compiled code that passed the property to a by-reference parameter) */
#define FLD(n, c, f) (*phpn_pslot(&(n).o->props[F_##c##_##f]))
#define KIND_SHIFT 20
static PClass *kind_cls[K_COUNT];

static inline int kind(Value v) { return v.t == T_OBJECT ? (v.o->cls->flags >> KIND_SHIFT) & 0xff : K_NONE; }
static inline int line_of(Value n) { return n.t == T_OBJECT ? (int)phpn_pval(n.o->props[F_line]).i : 0; }
static inline bool isnull(Value v) { return v.t == T_NULL; }
static inline bool flag(Value v) { return v.t == T_BOOL ? v.i != 0 : phpn_truthy(v); }

/* elements of a PHP list (AST arrays are lists) */
#define EACH(arr, x)                                                                                                   \
    for (uint32_t i_##x = 0, n_##x = (arr).t == T_ARRAY ? (arr).a->used : 0; i_##x < n_##x; i_##x++)                   \
        for (Value x = (arr).a->e[i_##x].val, *once_##x = (Value *)1; once_##x && (arr).a->e[i_##x].key.t != T_UNDEF;  \
             once_##x = NULL)

static inline uint32_t count_of(Value arr) { return arr.t == T_ARRAY ? arr.a->count : 0; }
static inline Value item(Value arr, uint32_t i) {
    Value *p = arr.t == T_ARRAY ? phpn_arr_lookup(arr.a, phpn_int(i)) : NULL;
    return p ? *p : PHPN_NULL;
}

static bool seq(Value s, const char *c) { size_t n = strlen(c); return s.t == T_STRING && s.len == n && memcmp(s.s->data, c, n) == 0; }
static bool seqi(Value s, const char *c) { size_t n = strlen(c); return s.t == T_STRING && s.len == n && strncasecmp(s.s->data, c, n) == 0; }

/* a NUL-terminated copy of a string value (string values may share a longer buffer) */
static const char *cstr(Value s) {
    if (s.t != T_STRING) s = phpn_to_str(s);
    if (s.s->data[s.len] == 0) return s.s->data;
    char *d = phpn_alloc_atomic(s.len + 1);
    memcpy(d, s.s->data, s.len);
    d[s.len] = 0;
    return d;
}
static char *cdup(const char *s, size_t n) {
    char *d = phpn_alloc_atomic(n + 1);
    memcpy(d, s, n);
    d[n] = 0;
    return d;
}

static Value lower(Value s) {
    char *d;
    Value r = phpn_str_alloc(s.len, &d);
    for (uint32_t i = 0; i < s.len; i++) d[i] = (char)((s.s->data[i] >= 'A' && s.s->data[i] <= 'Z') ? s.s->data[i] + 32 : s.s->data[i]);
    return r;
}

/* ===================== keep-alive list and side tables ===================== */

/* everything the interpreter allocates that only C pointers refer to (classes, functions) */
static void **keep;
static size_t n_keep, cap_keep;
static void keep_alive(void *p) {
    if (n_keep == cap_keep) {
        size_t nc = cap_keep ? cap_keep * 2 : 64;
        void **k = phpn_alloc(sizeof(void *) * nc);
        if (n_keep) memcpy(k, keep, sizeof(void *) * n_keep);
        keep = k;
        cap_keep = nc;
    }
    keep[n_keep++] = p;
}

/* per-node data (caches, static variables, closures' function records): pointer-keyed open hash table */
typedef struct { uintptr_t k; void *v; } SideEnt;
static SideEnt *side;
static size_t side_cap, side_n;
enum { TAG_FN = 1, TAG_CALL, TAG_STATIC, TAG_ANON, TAG_MCACHE, TAG_PCACHE, TAG_DECLARED, TAG_FREE, TAG_PTYPE, TAG_OP, TAG_CODE };

static inline size_t side_hash(uintptr_t k) { return (size_t)((k >> 4) * 0x9E3779B97F4A7C15ull >> 20); }
static void *side_get(Value node, int tag) {
    if (!side_cap) return NULL;
    uintptr_t k = (uintptr_t)node.o | (uintptr_t)tag;
    for (size_t i = side_hash(k) & (side_cap - 1);; i = (i + 1) & (side_cap - 1)) {
        if (side[i].k == k) return side[i].v;
        if (!side[i].k) return NULL;
    }
}
static void side_put(Value node, int tag, void *v) {
    if ((side_n + 1) * 2 > side_cap) {
        size_t oc = side_cap, nc = oc ? oc * 2 : 1024;
        SideEnt *old = side, *t = phpn_alloc(sizeof(SideEnt) * nc);
        for (size_t j = 0; j < oc; j++) {
            if (!old[j].k) continue;
            size_t i = side_hash(old[j].k) & (nc - 1);
            while (t[i].k) i = (i + 1) & (nc - 1);
            t[i] = old[j];
        }
        side = t;
        side_cap = nc;
    }
    uintptr_t k = (uintptr_t)node.o | (uintptr_t)tag;
    size_t i = side_hash(k) & (side_cap - 1);
    while (side[i].k && side[i].k != k) i = (i + 1) & (side_cap - 1);
    if (!side[i].k) side_n++;
    side[i].k = k;
    side[i].v = v;
}

/* ===================== functions, classes, frames ===================== */

typedef struct IFunc {
    Value decl;          /* FunctionDecl, MethodDecl or Closure node */
    Value params, body;  /* Param[], Stmt[] (null: abstract) */
    Value arrow;         /* arrow function: its expression */
    Value uses;          /* closure: ClosureUse[] */
    Value free;          /* arrow function: names of the outer variables it uses */
    const char *name;    /* for messages: "f", "C::m", "{closure}" */
    PClass *cls;         /* declaring class (methods) */
    PClass *lex;         /* the class the code is written in (__CLASS__) */
    bool is_gen, is_static, is_closure;
    int nparams, required;
    PClosure *callable;  /* functions: the value the function's name resolves to */
    PFnInfo fi;
    PParamInfo *pinfo;
    const PType **ptypes; /* parameter types, built on first use */
    struct Code *code;   /* bytecode, compiled on the first call */
} IFunc;

typedef struct IClass {
    PClass cls;          /* first: an IClass * is a PClass * */
    Value decl;          /* ClassDecl node */
    Value consts;        /* own constants: name => value (evaluated on first use) */
    Value const_nodes;   /* name => ClassConst node */
    int n_own;
    int *own_slots;      /* instance properties this class declares (or redeclares): their slots and default nodes */
    Value *own_defaults;
    bool *own_typed;
    bool defaults_ready;
    Value *default_vals;
} IClass;


enum { CTL_NONE = 0, CTL_BREAK, CTL_CONTINUE, CTL_RETURN };

/* Bytecode (see "bytecode compiler" and "virtual machine" below): a function body, a closure body or the top level
 * of eval()'d code is compiled, on first use, into a Code: instructions over a register file R. R holds the
 * function's variables (compiled variables, "CVs": every $name written in the code, at fixed indices 0..ncv-1),
 * then temporaries, then the constants of the code (copied in when the frame starts). A CV holds its value directly;
 * one that is shared (a reference: `global`, `static`, `&$x`, by-reference arguments and closure captures) holds a
 * T_REF to a heap box instead, and an unset or not yet assigned one holds T_UNDEF. */
typedef struct Ins {
    uint16_t op;
    uint16_t n;          /* small operand: argument count, flags, operator */
    int32_t line;
    int32_t a, b, c, d;  /* registers, jump targets (instruction indices, resolved to pointers in `p` or kept) */
    void *p;             /* per-instruction data: inline caches, call sites, AST node for fallbacks */
} Ins;

typedef struct VParam {
    int cv;
    bool byref, variadic, has_default, const_default;
    Value def;           /* constant default, or the default's AST node */
    Value promote;       /* constructor promotion */
    Value type;          /* declared type (string) or null */
    Value name;
    const char *cname;   /* the name as a C string (messages) */
} VParam;

typedef struct Code {
    Ins *ins;
    int nins;
    int ncv, ntmp, nconst, nregs, kbase;
    Value *names;        /* CV names (interned) */
    Value *consts;
    int niter;
    int nparams;
    VParam *params;
    bool plain_params;   /* no by-reference, variadic or promoted parameter: vm_invoke() binds the arguments itself */
    int ncap;
    int *capcv;          /* closures: the CVs of the captured variables, in the order of the closure's captures */
    bool top;            /* top-level code (runs in the eval() caller's scope) */
    bool stackless;      /* a generator whose yields all run in its outermost vm_exec(): see vm_gen_step() */
} Code;

typedef struct VIter {
    PIter it;
    Value *ref;          /* foreach by reference: the array being iterated */
    uint32_t pos;
    int kind;            /* 0 none, 1 by value, 2 by reference, 3 an object by reference */
    Value obj;           /* kind 3: the object */
    PObjRefIter *oi;     /* kind 3: its property walk */
} VIter;

typedef struct Frame {
    int nv, cv;
    Value *vn;           /* variable names (names that are not CVs of the frame's code) */
    Value **vb;          /* their boxes */
    Value this_;
    PClass *cls, *called;
    IFunc *fn;
    PClosure *clo;
    PGen *gen;
    PhpnScope *ext;      /* eval(): the compiled scope's variables */
    int argc;
    Value *argv;
    int ctl, lv;
    Value ret;
    Code *code;          /* bytecode frames: the code and its registers */
    Value *R;
    VIter *its;
    int leave_n, leave_to;
    uint8_t *pending;    /* top-level code: CVs to hand to the caller's scope when the code ends */
    struct Frame *main_prev; /* top-level code running in the main script's scope: the list global_box() searches */
} Frame;

static void frame_init(Frame *f) {
    memset(f, 0, sizeof *f); /* the table of named variables is allocated when one is first bound */
    f->this_ = PHPN_NULL;
    f->ret = PHPN_NULL;
}

/* the CV of a frame's code named `name` (an interned string), or -1 */
static inline int cv_of(Frame *f, Value name) {
    Code *c = f->code;
    if (!c) return -1;
    for (int i = 0; i < c->ncv; i++)
        if (c->names[i].s == name.s) return i;
    return -1;
}

/* a CV's storage, made a heap box (a reference) so that a pointer to it may outlive the instruction */
static Value *cv_box(Frame *f, int i) {
    Value *r = &f->R[i];
    if (r->t == T_REF) return r->p;
    Value *b = phpn_box();
    if (r->t != T_UNDEF) *b = *r;
    *r = phpn_mkref(b);
    return b;
}

static Value g_funcs;       /* lowercase name => Closure (functions declared by interpreted code) */
static Value g_globals;     /* name => box address (int): globals the compiled program does not have */
static Value *g_main_dyn;   /* the main script's table of variables it does not declare (NULL when it has none) */
static Frame *g_main_frames; /* top-level code running in the main script's scope, innermost first */
static Value g_code_cache;  /* eval code => parsed statements */
static PCallFn parse_fn;
static IFunc *mslots[4096];
static int n_mslots;

static Value ev(Frame *f, Value n);
static Value ev_quiet(Frame *f, Value n);
static Value *lval(Frame *f, Value n);
static void assign_to(Frame *f, Value target, Value v);
static void exec_list(Frame *f, Value stmts);
static void exec(Frame *f, Value s);
static PClass *declare_class(Frame *f, Value decl);
static IFunc *declare_function(Value decl);
static Value call_ifunc(IFunc *fn, Value this_, PClass *cls, PClass *called, PClosure *clo, int argc, Value *argv);

__attribute__((noreturn)) static void err(PClass *c, const char *fmt, ...) {
    char buf[1024];
    va_list ap;
    va_start(ap, fmt);
    vsnprintf(buf, sizeof buf, fmt, ap);
    va_end(ap);
    phpn_throwf(c, "%s", buf);
}

static inline void set_line(Value n) {
    int l = line_of(n);
    if (l) phpn_line = (int)((unsigned)phpn_interp_file << PHPN_LOC_SHIFT | (unsigned)l);
}

/* ---- variables ----
 * Variable names are interned: the names in the AST when it is parsed (intern_tree), names computed at run time
 * ($$name, compact(), extract(), ...) when they are used, so frames compare names by pointer. */

static Value g_names;  /* name => the same name */

static Value intern(Value s) {
    Value *v = phpn_arr_lookup(g_names.a, s);
    if (v) return *v;
    phpn_arr_set(g_names.a, s, s);
    return *phpn_arr_lookup(g_names.a, s);
}

static Value g_this;   /* the interned "this" */
static inline bool is_this(Value name) { return name.s == g_this.s; }

static void intern_field(Value *slot) {
    if (slot->t == T_STRING) *slot = intern(*slot);
}

static void intern_tree(Value node);

/* a variable bound to a reference (a box) counts in the box's PBox::rc, so that a copy of an array keeps sharing an
 * element the variable references; unset() gives the count back (never the last one: bindings made elsewhere, such as
 * by-reference arguments, are not counted) */
static inline void ref_unbind(Value *box) {
    PBox *b = phpn_box_of(box);
    if (b && b->rc > 1) b->rc--;
}

static void var_bind(Frame *f, Value name, Value *box) {
    phpn_ref_hold(box);
    int ci = cv_of(f, name);
    if (ci >= 0) {
        f->R[ci] = phpn_mkref(box);
        return;
    }
    for (int i = f->nv - 1; i >= 0; i--)
        if (f->vn[i].s == name.s) { f->vb[i] = box; return; }
    if (f->nv == f->cv) {
        int nc = f->cv ? f->cv * 2 : 8;
        Value *vn = phpn_alloc(sizeof(Value) * (size_t)nc);
        Value **vb = phpn_alloc(sizeof(Value *) * (size_t)nc);
        if (f->nv) {
            memcpy(vn, f->vn, sizeof(Value) * (size_t)f->nv);
            memcpy(vb, f->vb, sizeof(Value *) * (size_t)f->nv);
        }
        f->vn = vn;
        f->vb = vb;
        f->cv = nc;
    }
    f->vn[f->nv] = name;
    f->vb[f->nv] = box;
    f->nv++;
}

/* variables a compiled scope does not declare: runtime/stdlib.c phpn_scope_dynvar() */
#define dynvar phpn_scope_dynvar

/* makes `box` the variable `name` of a compiled scope (its table of variables it does not declare); false when the
 * scope cannot hold it */
static bool dynvar_put(PhpnScope *sc, Value name, Value *box) {
    if (!sc || name.len == 0) return false;
    for (int i = 0; i < sc->n; i++) {
        if (sc->names[i][0]) continue;
        Value *tab = sc->ptrs[i];
        if (tab->t != T_ARRAY) *tab = phpn_arr(4);
        phpn_arr_set(tab->a, name, phpn_mkref(box));
        return true;
    }
    return false;
}

static Value *var_find(Frame *f, Value name) {
    int ci = cv_of(f, name);
    if (ci >= 0) {
        Value *r = &f->R[ci];
        if (r->t == T_REF) return r->p;
        return r->t == T_UNDEF ? NULL : r;
    }
    for (int i = f->nv - 1; i >= 0; i--)
        if (f->vn[i].s == name.s) return f->vb[i];
    if (f->ext) {
        for (int i = 0; i < f->ext->n; i++) {
            const char *s = f->ext->names[i];
            if (strlen(s) == name.len && memcmp(s, name.s->data, name.len) == 0) {
                var_bind(f, name, f->ext->ptrs[i]);
                return f->ext->ptrs[i];
            }
        }
        Value *d = dynvar(f->ext, name.s->data, name.len, false);
        if (d) {
            var_bind(f, name, d);
            return d;
        }
    }
    return NULL;
}

static Value *var_lval(Frame *f, Value name) {
    int ci = cv_of(f, name);
    if (ci >= 0) {
        Value *b = cv_box(f, ci);
        if (b->t == T_UNDEF) *b = PHPN_NULL;
        return b;
    }
    Value *b = var_find(f, name);
    if (b) return b;
    /* a new variable of eval()'d or included code lives on in the compiled caller's scope when it can hold it */
    b = f->ext ? dynvar(f->ext, name.s->data, name.len, true) : NULL;
    if (!b) b = phpn_box();
    var_bind(f, name, b);
    return b;
}

static void var_unset(Frame *f, Value name) {
    int ci = cv_of(f, name);
    if (ci >= 0) {
        Value *r = &f->R[ci];
        if (r->t == T_ARRAY && r->a->rc > 1) r->a->rc--;
        if (r->t == T_REF) ref_unbind(r->p);
        r->t = T_UNDEF;
    }
    for (int i = f->nv - 1; i >= 0; i--) {
        if (f->vn[i].s == name.s) {
            ref_unbind(f->vb[i]);
            f->vn[i] = f->vn[f->nv - 1];
            f->vb[i] = f->vb[f->nv - 1];
            f->nv--;
            break;
        }
    }
    if (f->ext)  /* a variable of the compiled scope cannot disappear: it becomes null */
        for (int i = 0; i < f->ext->n; i++)
            if (strlen(f->ext->names[i]) == name.len && memcmp(f->ext->names[i], name.s->data, name.len) == 0) *f->ext->ptrs[i] = PHPN_NULL;
}

static Value this_of(Frame *f) {
    if (f->this_.t != T_OBJECT) err(&cls_Error, "Using $this when not in object context");
    return f->this_;
}

static Value var_get(Frame *f, Value name, bool quiet) {
    if (is_this(name)) {
        if (quiet && f->this_.t != T_OBJECT) return PHPN_NULL;
        return this_of(f);
    }
    Value *b = var_find(f, name);
    if (b) return phpn_deref(*b);
    if (!quiet) phpn_warn("Undefined variable $%.*s", (int)name.len, name.s->data);
    return PHPN_NULL;
}

/* the variables of a frame as a PhpnScope (include, nested eval()) */
static PhpnScope *frame_scope(Frame *f) {
    for (int i = 0; f->ext && i < f->ext->n; i++) var_find(f, intern(phpn_str_cstr(f->ext->names[i])));
    int ncv = f->code ? f->code->ncv : 0;
    PhpnScope *sc = phpn_alloc(sizeof(PhpnScope));
    const char **names = phpn_alloc(sizeof(char *) * (size_t)(f->nv + ncv + 2));
    Value **ptrs = phpn_alloc(sizeof(Value *) * (size_t)(f->nv + ncv + 2));
    int n = 0;
    for (int i = 0; i < ncv; i++) {
        if (f->R[i].t == T_UNDEF) continue;
        names[n] = cstr(f->code->names[i]);
        ptrs[n++] = cv_box(f, i);
    }
    for (int i = 0; i < f->nv; i++) {
        names[n] = cstr(f->vn[i]);
        ptrs[n++] = f->vb[i];
    }
    /* the variables the code creates (dynvar()): bound in the frame afterwards (frame_scope_done) */
    names[n] = "";
    ptrs[n] = phpn_box();
    n++;
    sc->n = n;
    sc->names = names;
    sc->ptrs = ptrs;
    sc->self = f->this_.t == T_OBJECT ? f->this_ : (Value){.t = T_UNDEF};
    sc->cls = f->cls;
    return sc;
}

static void frame_scope_done(Frame *f, PhpnScope *sc) {
    Value tab = *sc->ptrs[sc->n - 1];
    if (tab.t != T_ARRAY) return;
    for (uint32_t i = 0; i < tab.a->used; i++) {
        PEntry *e = &tab.a->e[i];
        if (e->key.t != T_STRING || e->val.t != T_REF) continue;
        Value name = intern(e->key);
        if (cv_of(f, name) >= 0 || !dynvar_put(f->ext, name, e->val.p)) var_bind(f, name, e->val.p);
    }
}

/* ===================== types ===================== */

/* a PType for a declared type (parameters): classes that do not exist (yet) do not restrict the value */
static const PType *build_type(Value type, PClass *self, bool null_default) {
    if (type.t != T_STRING) return NULL;
    const char *s = cstr(type);
    bool nullable = s[0] == '?';
    if (nullable) s++;
    uint32_t mask = nullable || null_default ? TY_NULL : 0;
    PClass **cls = phpn_alloc(sizeof(PClass *) * 8);
    int ncls = 0;
    while (*s) {
        const char *e = strchr(s, '|');
        size_t n = e ? (size_t)(e - s) : strlen(s);
        char part[256];
        if (n >= sizeof part) n = sizeof part - 1;
        memcpy(part, s, n);
        part[n] = 0;
        const char *p = part[0] == '\\' ? part + 1 : part;
        if (!strcasecmp(p, "int")) mask |= TY_INT;
        else if (!strcasecmp(p, "float")) mask |= TY_FLOAT;
        else if (!strcasecmp(p, "string")) mask |= TY_STRING;
        else if (!strcasecmp(p, "bool")) mask |= TY_BOOL;
        else if (!strcasecmp(p, "false")) mask |= TY_FALSE;
        else if (!strcasecmp(p, "true")) mask |= TY_TRUE;
        else if (!strcasecmp(p, "array")) mask |= TY_ARRAY;
        else if (!strcasecmp(p, "null") || !strcasecmp(p, "void")) mask |= TY_NULL;
        else if (!strcasecmp(p, "mixed")) mask |= TY_MIXED | TY_NULL;
        else if (!strcasecmp(p, "callable")) mask |= TY_CALLABLE;
        else if (!strcasecmp(p, "object")) mask |= TY_OBJECT | TY_CLOSURE;
        else if (!strcasecmp(p, "iterable")) {
            mask |= TY_ARRAY;
            if (ncls < 8) cls[ncls++] = phpn_class_find("Traversable", 11);
        } else if (!strcasecmp(p, "closure")) mask |= TY_CLOSURE;
        else if (!strcasecmp(p, "self") || !strcasecmp(p, "static")) {
            if (!self) return NULL;
            if (ncls < 8) cls[ncls++] = self;
        } else if (!strcasecmp(p, "parent")) {
            if (!self || !self->parent) return NULL;
            if (ncls < 8) cls[ncls++] = self->parent;
        } else if (!strcasecmp(p, "never")) {
            mask |= TY_MIXED;
        } else {
            PClass *c = phpn_class_find(p, strlen(p));
            if (!c) return NULL; /* unknown class: not checked */
            if (ncls < 8) cls[ncls++] = c;
        }
        if (!e) break;
        s = e + 1;
    }
    PType *t = phpn_alloc(sizeof(PType));
    t->mask = mask;
    t->ncls = ncls;
    t->cls = cls;
    t->name = cstr(type);
    if (t->name[0] == '?') {
        /* PHP spells ?T as ?T */
    }
    return t;
}

/* ===================== constants and classes by name ===================== */

static Value g_magic_empty;

static PClass *class_named(Frame *f, Value name) {
    if (seqi(name, "self")) {
        if (!f->cls) err(&cls_Error, "Cannot use \"self\" when no class scope is active");
        return f->cls;
    }
    if (seqi(name, "static")) {
        if (!f->called && !f->cls) err(&cls_Error, "Cannot use \"static\" when no class scope is active");
        return f->called ? f->called : f->cls;
    }
    if (seqi(name, "parent")) {
        if (!f->cls) err(&cls_Error, "Cannot use \"parent\" when no class scope is active");
        if (!f->cls->parent) err(&cls_Error, "Cannot use \"parent\" when current class scope has no parent");
        return f->cls->parent;
    }
    return phpn_class_lookup(name.s->data, name.len, true);
}

/* the class of `new X`, `X::`, `instanceof X`: a name or an expression (object or class name) */
static PClass *class_ref(Frame *f, Value ref) {
    if (ref.t == T_STRING) return class_named(f, ref);
    Value v = ev(f, ref);
    return phpn_class_of_value(v);
}

/* ===================== calls ===================== */

/* what a callee does with its arguments */
typedef struct {
    IFunc *ifn;                /* interpreted function */
    const PParamInfo *params;  /* compiled function or method (may be NULL: unknown) */
    int n;
    const char *const *defaults; /* builtins: default values (CodeGen::interpBuiltinTable()) */
    const char *name;
} Sig;

static bool writable(Value e) {
    int k = kind(e);
    return k == K_Variable || k == K_Index || (k == K_PropFetch && !flag(FLD(e, PropFetch, nullsafe))) || k == K_StaticPropFetch
        || k == K_VarVar;
}

static bool sig_byref(const Sig *s, int i) {
    if (s->ifn) {
        int np = s->ifn->nparams;
        if (np == 0) return false;
        Value p = item(s->ifn->params, (uint32_t)(i < np ? i : np - 1));
        if (i >= np && !flag(FLD(p, Param, variadic))) return false;
        return flag(FLD(p, Param, byRef));
    }
    if (s->params) {
        if (s->n == 0) return false;
        const PParamInfo *p = &s->params[i < s->n ? i : s->n - 1];
        if (i >= s->n && !(p->flags & PARAM_VARIADIC)) return false;
        return (p->flags & PARAM_BYREF) != 0;
    }
    return false;
}

static int sig_param_index(const Sig *s, Value name, bool *variadic) {
    *variadic = false;
    if (s->ifn) {
        int i = 0;
        EACH(s->ifn->params, p) {
            if (flag(FLD(p, Param, variadic))) { *variadic = true; return -1; }
            Value pn = FLD(p, Param, name);
            if (pn.len == name.len && memcmp(pn.s->data, name.s->data, name.len) == 0) return i;
            i++;
        }
        return -1;
    }
    if (s->params) {
        for (int i = 0; i < s->n; i++) {
            if (s->params[i].flags & PARAM_VARIADIC) { *variadic = true; return -1; }
            if (strlen(s->params[i].name) == name.len && memcmp(s->params[i].name, name.s->data, name.len) == 0) return i;
        }
        return -1;
    }
    err(&cls_Error, "Named arguments are not supported in interpreted calls to %s()", s->name ? s->name : "this function");
}

typedef struct { int argc; Value *argv; } Args;
static void fill_defaults(const Sig *s, Args *a);

static void args_push(Value **argv, int *argc, int *cap, Value v) {
    if (*argc == *cap) {
        int nc = *cap ? *cap * 2 : 8;
        Value *na = phpn_alloc(sizeof(Value) * (size_t)nc);
        if (*argc) memcpy(na, *argv, sizeof(Value) * (size_t)*argc);
        *argv = na;
        *cap = nc;
    }
    (*argv)[(*argc)++] = v;
}

/* evaluates the arguments of a call: by-reference parameters get T_REF to the argument's storage, named arguments
 * go to their parameter's position (skipped optional ones are T_UNDEF), unknown names to a variadic parameter */
static Args build_args(Frame *f, Value args, const Sig *sig) {
    Args a = {0, NULL};
    int cap = 0;
    Value bag = PHPN_NULL;
    int named_max = -1;
    Value named_vals[64];
    int named_idx[64];
    int nn = 0;
    EACH(args, arg) {
        Value e = FLD(arg, Arg, value);
        Value nm = FLD(arg, Arg, name);
        if (flag(FLD(arg, Arg, unpack))) {
            Value src = ev(f, e);
            Value tmp = phpn_arr(8);
            phpn_args_spread(&tmp, src);
            for (uint32_t i = 0; i < tmp.a->used; i++) {
                PEntry *en = &tmp.a->e[i];
                if (en->key.t == T_UNDEF) continue;
                if (en->key.t == T_STRING) { /* string keys are named arguments */
                    bool var;
                    int idx = sig_param_index(sig, en->key, &var);
                    if (idx < 0) {
                        if (bag.t == T_NULL) bag = phpn_arr(4);
                        phpn_arr_set(bag.a, en->key, en->val);
                    } else if (nn < 64) {
                        named_idx[nn] = idx;
                        named_vals[nn++] = en->val;
                        if (idx > named_max) named_max = idx;
                    }
                    continue;
                }
                args_push(&a.argv, &a.argc, &cap, en->val);
            }
            continue;
        }
        if (nm.t == T_STRING) {
            bool var;
            int idx = sig_param_index(sig, nm, &var);
            Value v;
            if (idx >= 0 && sig_byref(sig, idx) && writable(e)) v = phpn_mkref(lval(f, e));
            else v = ev(f, e);
            if (idx < 0) {
                if (!var) err(&cls_Error, "Unknown named parameter $%.*s", (int)nm.len, nm.s->data);
                if (bag.t == T_NULL) bag = phpn_arr(4);
                phpn_arr_set(bag.a, nm, phpn_copy(phpn_deref(v)));
            } else {
                if (nn >= 64) err(&cls_Error, "Too many named arguments");
                named_idx[nn] = idx;
                named_vals[nn++] = v;
                if (idx > named_max) named_max = idx;
            }
            continue;
        }
        if (nn > 0 || bag.t != T_NULL) err(&cls_Error, "Cannot use positional argument after named argument");
        int i = a.argc;
        if (sig_byref(sig, i) && writable(e)) {
            Value *p = lval(f, e);
            args_push(&a.argv, &a.argc, &cap, phpn_mkref(p));
        } else {
            args_push(&a.argv, &a.argc, &cap, ev(f, e));
        }
    }
    if (nn > 0) {
        int pos = a.argc;
        for (int k = 0; k < nn; k++) {
            if (named_idx[k] < pos) err(&cls_Error, "Named parameter overwrites previous argument");
        }
        while (a.argc <= named_max) args_push(&a.argv, &a.argc, &cap, (Value){.t = T_UNDEF});
        for (int k = 0; k < nn; k++) a.argv[named_idx[k]] = named_vals[k];
    }
    if (bag.t != T_NULL) {
        int fixed = 0;
        if (sig->ifn) fixed = sig->ifn->nparams - 1;
        else if (sig->params) fixed = sig->n - 1;
        while (a.argc < fixed) args_push(&a.argv, &a.argc, &cap, (Value){.t = T_UNDEF});
        bag.len = PHPN_NAMED_BAG;
        args_push(&a.argv, &a.argc, &cap, bag);
    }
    if (!a.argv) a.argv = phpn_alloc(sizeof(Value));
    fill_defaults(sig, &a);
    return a;
}

/* signature of a compiled function or method */
static const PUserFnInfo *fn_info_of(PCallFn fn) {
    for (int i = 0; i < phpn_fn_infos_len; i++)
        if (phpn_fn_infos[i].fn == fn) return &phpn_fn_infos[i];
    return NULL;
}

/* the signature of a builtin, from the table generated for interpreter builds */
static void builtin_sig(Sig *s, const char *name, size_t len) {
    if (len && name[0] == '\\') { name++; len--; }
    for (int i = 0; i < phpn_interp_builtins_len; i++) {
        const PInterpBuiltin *b = &phpn_interp_builtins[i];
        if (strlen(b->name) == len && strncasecmp(b->name, name, len) == 0) {
            s->params = b->params;
            s->n = b->n_params;
            s->defaults = b->defaults;
            return;
        }
    }
}

static Value decode_default(const char *d) {
    switch (d[0]) {
    case 'b': return phpn_bool(d[1] == '1');
    case 'i': return phpn_int(strtoll(d + 1, NULL, 10));
    case 'f': return phpn_float(strtod(d + 1, NULL));
    case 's': return phpn_str(d + 1, strlen(d + 1));
    case 'a': return phpn_arr(0);
    }
    return PHPN_NULL;
}

/* builtins take no skipped arguments: named arguments that leave a gap get the parameter's default value */
static void fill_defaults(const Sig *s, Args *a) {
    if (!s->defaults) return;
    for (int i = 0; i < a->argc && i < s->n; i++) {
        if (a->argv[i].t != T_UNDEF) continue;
        if (!s->defaults[i]) err(&cls_ArgumentCountError, "%s(): Argument #%d ($%s) not passed", s->name ? s->name : "", i + 1, s->params[i].name);
        a->argv[i] = decode_default(s->defaults[i]);
    }
}

static Value interp_func_entry(PClosure *self, int argc, Value *argv);
static Value interp_closure_entry(PClosure *self, int argc, Value *argv);

static IFunc *ifunc_of_closure(PClosure *c) {
    if (c->fn == interp_func_entry || c->fn == interp_closure_entry) return (IFunc *)(intptr_t)c->cap[0].i;
    return NULL;
}

static Sig sig_of_callable(PCallable c, Value callee) {
    Sig s = {NULL, NULL, 0, NULL, NULL};
    if (c.m) {
        s.params = c.m->params;
        s.n = c.m->params ? c.m->n_params : 0;
        s.name = c.m->name;
        if (!c.m->params) s.params = (const PParamInfo *)"", s.n = 0;
        return s;
    }
    if (c.self) {
        IFunc *ifn = ifunc_of_closure(c.self);
        if (ifn) { s.ifn = ifn; s.name = ifn->name; return s; }
    }
    const PUserFnInfo *fi = fn_info_of(c.fn);
    if (fi) {
        s.params = fi->params ? fi->params : (const PParamInfo *)"";
        s.n = fi->n_params;
        s.name = fi->name;
        return s;
    }
    if (callee.t == T_STRING) {
        s.name = cstr(callee);
        builtin_sig(&s, callee.s->data, callee.len);
    }
    return s;
}

/* a function by name: declared by interpreted code, or compiled (the program's and the builtins) */
static PClosure *func_lookup_interp(const char *s, size_t n) {
    if (n && s[0] == '\\') { s++; n--; }
    if (g_funcs.t != T_ARRAY) return NULL;
    char buf[256];
    if (n >= sizeof buf) return NULL;
    for (size_t i = 0; i < n; i++) buf[i] = (char)((s[i] >= 'A' && s[i] <= 'Z') ? s[i] + 32 : s[i]);
    Value *v = phpn_arr_lookup(g_funcs.a, phpn_str(buf, n));
    return v && v->t == T_CLOSURE ? v->c : NULL;
}

static int func_lookup_compiled(const char *s, size_t n) {
    if (n && s[0] == '\\') { s++; n--; }
    for (int i = 0; i < phpn_func_table_len; i++) {
        const char *name = phpn_func_table[i].name;
        if (strlen(name) == n && strncasecmp(name, s, n) == 0) return i;
    }
    return -1;
}

static Value call_callable(Frame *f, Value callee, Value args) {
    PCallable c = phpn_resolve_callable(callee);
    Sig s = sig_of_callable(c, callee);
    Args a = build_args(f, args, &s);
    return phpn_invoke(c, a.argc, a.argv);
}

/* ---- intrinsics: functions the compiler implements itself (they depend on the calling scope) ---- */

static Value compact_into(Frame *f, Value out, Value v) {
    if (v.t == T_ARRAY) {
        for (uint32_t i = 0; i < v.a->used; i++)
            if (v.a->e[i].key.t != T_UNDEF) compact_into(f, out, v.a->e[i].val);
        return out;
    }
    Value name = intern(phpn_to_str(v));
    Value *b = var_find(f, name);
    if (is_this(name) && f->this_.t == T_OBJECT) phpn_arr_set(out.a, name, f->this_);
    else if (b) phpn_arr_set(out.a, name, phpn_copy(phpn_deref(*b)));
    else phpn_warn("compact(): Undefined variable $%.*s", (int)name.len, name.s->data);
    return out;
}

static Value interp_eval_in(Frame *f, Value code);

static bool intrinsic(Frame *f, Value lc, Value args, Value *out) {
    uint32_t na = count_of(args);
    Value a0 = na ? FLD(item(args, 0), Arg, value) : PHPN_NULL;
    if (seq(lc, "compact")) {
        Value r = phpn_arr(8);
        EACH(args, a) compact_into(f, r, ev(f, FLD(a, Arg, value)));
        *out = r;
        return true;
    }
    if (seq(lc, "extract") && na >= 1) {
        Value arr = ev(f, a0);
        if (arr.t != T_ARRAY) err(&cls_TypeError, "extract(): Argument #1 ($array) must be of type array, %s given", phpn_value_name(arr));
        int64_t flags = na > 1 ? phpn_to_int(ev(f, FLD(item(args, 1), Arg, value))) : 0;
        Value prefix = na > 2 ? phpn_to_str(ev(f, FLD(item(args, 2), Arg, value))) : phpn_str("", 0);
        int64_t n = 0;
        for (uint32_t i = 0; i < arr.a->used; i++) {
            PEntry *e = &arr.a->e[i];
            if (e->key.t != T_STRING) continue;
            Value name = intern(e->key);
            if (is_this(name)) continue;
            Value *b = var_find(f, name);
            if (flags == 1 && b) continue;                 /* EXTR_SKIP */
            if (flags == 2 && b) name = intern(phpn_concat(phpn_concat(prefix, phpn_str("_", 1)), name)); /* EXTR_PREFIX_SAME */
            if (flags == 3) name = intern(phpn_concat(phpn_concat(prefix, phpn_str("_", 1)), name));      /* EXTR_PREFIX_ALL */
            phpn_assign(var_lval(f, name), phpn_copy(e->val));
            n++;
        }
        *out = phpn_int(n);
        return true;
    }
    if (seq(lc, "get_defined_vars")) {
        Value r = phpn_arr(8);
        for (int i = 0; f->ext && i < f->ext->n; i++) {
            if (!f->ext->names[i][0]) continue;
            Value nm = intern(phpn_str_cstr(f->ext->names[i]));
            Value *b = var_find(f, nm);
            if (b) phpn_arr_set(r.a, nm, phpn_copy(phpn_deref(*b)));
        }
        for (int i = 0; f->code && i < f->code->ncv; i++) {
            Value v = f->R[i];
            if (v.t == T_REF) v = *v.p;
            if (v.t != T_UNDEF) phpn_arr_set(r.a, f->code->names[i], phpn_copy(v));
        }
        for (int i = 0; i < f->nv; i++) phpn_arr_set(r.a, f->vn[i], phpn_copy(phpn_deref(*f->vb[i])));
        *out = r;
        return true;
    }
    if (seq(lc, "func_get_args") || seq(lc, "func_num_args") || seq(lc, "func_get_arg")) {
        if (!f->fn) err(&cls_Error, "%.*s() cannot be called from the global scope", (int)lc.len, lc.s->data);
        if (seq(lc, "func_num_args")) { *out = phpn_int(f->argc); return true; }
        Value r = phpn_arr((uint32_t)(f->argc + 1));
        for (int i = 0; i < f->argc; i++) phpn_arr_push(r.a, phpn_copy(phpn_deref(f->argv[i])));
        *out = seq(lc, "func_get_args") ? r : phpn_func_get_arg(r, ev(f, a0));
        return true;
    }
    if (seq(lc, "get_class") && na == 0) {
        if (!f->cls) err(&cls_Error, "get_class() without arguments must be called from within a class");
        *out = phpn_str_cstr(f->cls->name);
        return true;
    }
    if (seq(lc, "get_called_class")) {
        if (!f->called) err(&cls_Error, "get_called_class() must be called from within a class");
        *out = phpn_str_cstr(f->called->name);
        return true;
    }
    if (seq(lc, "get_parent_class") && na == 0) {
        *out = f->cls && f->cls->parent ? phpn_str_cstr(f->cls->parent->name) : phpn_bool(false);
        return true;
    }
    if (seq(lc, "get_object_vars") && na == 1) {
        *out = phpn_get_object_vars(ev(f, a0), f->cls);
        return true;
    }
    if (seq(lc, "define") && na >= 2) {
        Value name = ev(f, a0);
        *out = phpn_const_dyn_define(name, phpn_copy(ev(f, FLD(item(args, 1), Arg, value))), true);
        return true;
    }
    if (seq(lc, "defined") && na == 1) {
        *out = phpn_bool(phpn_const_dyn_defined(ev(f, a0)));
        return true;
    }
    if (seq(lc, "constant") && na == 1) {
        *out = phpn_const_dyn_get(ev(f, a0));
        return true;
    }
    if (seq(lc, "eval") && na == 1) {
        *out = interp_eval_in(f, ev(f, a0));
        return true;
    }
    if (seq(lc, "assert")) {
        /* compiled out (zend.assertions -1 when the program starts, as production PHP) or switched off */
        if (phpn_assertions <= 0) { *out = phpn_bool(true); return true; }
        if (na == 0 || na > 2) phpn_builtin_argc_error("assert", (int)na, 1, 2);
        Value cond = ev(f, a0), desc;
        if (na > 1) desc = ev(f, FLD(item(args, 1), Arg, value));
        else {
            /* the message: the assertion as PHP prints it back (lib/interp.php, src/Compiler/AstExport.php) */
            static PCallFn text_fn;
            if (!text_fn) {
                int ti = func_lookup_compiled("__phpn_interp_assert_text", 25);
                if (ti < 0) phpn_fatal("eval() interpreter: __phpn_interp_assert_text is missing");
                text_fn = phpn_func_table[ti].fn;
            }
            desc = text_fn(NULL, 1, &a0);
        }
        *out = phpn_assert(cond, desc);
        return true;
    }
    return false;
}

static const char *const INTRINSICS[] = {"compact", "extract", "get_defined_vars", "func_get_args", "func_num_args",
    "func_get_arg", "get_class", "get_called_class", "get_parent_class", "get_object_vars", "define", "defined", "constant",
    "eval", "assert", NULL};
static bool is_intrinsic(Value lc) {
    for (int i = 0; INTRINSICS[i]; i++) if (seq(lc, INTRINSICS[i])) return true;
    return false;
}

/* call by name, f(...): the resolved target is cached on the node */
typedef struct { int kind; PClosure *ifn; PCallFn fn; Sig sig; Value lc; } CallSite;
enum { CS_INTERP = 1, CS_COMPILED, CS_INTRINSIC };

static CallSite *resolve_call(Value n) {
    Value names[2] = {FLD(n, Call, name), FLD(n, Call, fallback)};
    for (int k = 0; k < 2; k++) {
        Value nm = names[k];
        if (nm.t != T_STRING) continue;
        const char *s = nm.s->data;
        size_t len = nm.len;
        if (len && s[0] == '\\') { s++; len--; }
        PClosure *ic = func_lookup_interp(s, len);
        CallSite *cs;
        if (ic) {
            cs = phpn_alloc(sizeof(CallSite));
            cs->kind = CS_INTERP;
            cs->ifn = ic;
            cs->sig.ifn = ifunc_of_closure(ic);
            side_put(n, TAG_CALL, cs);
            return cs;
        }
        Value lc = lower(phpn_str(s, len));
        if (is_intrinsic(lc)) {
            cs = phpn_alloc(sizeof(CallSite));
            cs->kind = CS_INTRINSIC;
            cs->lc = lc;
            side_put(n, TAG_CALL, cs);
            return cs;
        }
        int i = func_lookup_compiled(s, len);
        if (i >= 0) {
            cs = phpn_alloc(sizeof(CallSite));
            cs->kind = CS_COMPILED;
            cs->fn = phpn_func_table[i].fn;
            cs->sig.name = phpn_func_table[i].name;
            const PUserFnInfo *fi = fn_info_of(cs->fn);
            if (fi) {
                cs->sig.params = fi->params ? fi->params : (const PParamInfo *)"";
                cs->sig.n = fi->n_params;
            } else {
                builtin_sig(&cs->sig, s, len);
            }
            side_put(n, TAG_CALL, cs);
            return cs;
        }
    }
    Value nm = names[1].t == T_STRING ? names[1] : names[0];
    err(&cls_Error, "Call to undefined function %.*s()", (int)nm.len, nm.s->data);
}

static Value ev_call(Frame *f, Value n) {
    CallSite *cs = side_get(n, TAG_CALL);
    if (!cs) cs = resolve_call(n);
    Value args = FLD(n, Call, args);
    Value r;
    switch (cs->kind) {
    case CS_INTRINSIC:
        if (intrinsic(f, cs->lc, args, &r)) return r;
        break; /* e.g. get_class($x): the builtin */
    case CS_INTERP: {
        Args a = build_args(f, args, &cs->sig);
        return cs->ifn->fn(cs->ifn, a.argc, a.argv);
    }
    case CS_COMPILED: {
        Args a = build_args(f, args, &cs->sig);
        return cs->fn(NULL, a.argc, a.argv);
    }
    }
    /* an intrinsic name used as an ordinary builtin */
    Value nm = FLD(n, Call, fallback).t == T_STRING ? FLD(n, Call, fallback) : FLD(n, Call, name);
    int i = func_lookup_compiled(nm.s->data, nm.len);
    if (i < 0) err(&cls_Error, "Call to undefined function %.*s()", (int)nm.len, nm.s->data);
    Sig s = {NULL, NULL, 0, NULL, phpn_func_table[i].name};
    builtin_sig(&s, nm.s->data, nm.len);
    Args a = build_args(f, args, &s);
    return phpn_func_table[i].fn(NULL, a.argc, a.argv);
}

/* ---- methods ---- */

static PMethodCache *mcache(Value n) {
    PMethodCache *c = side_get(n, TAG_MCACHE);
    if (!c) {
        c = phpn_alloc(sizeof(PMethodCache));
        side_put(n, TAG_MCACHE, c);
    }
    return c;
}
static PPropCache *pcache(Value n) {
    PPropCache *c = side_get(n, TAG_PCACHE);
    if (!c) {
        c = phpn_alloc(sizeof(PPropCache));
        side_put(n, TAG_PCACHE, c);
    }
    return c;
}

static Sig method_sig(PClass *cls, Value name) {
    Sig s = {NULL, NULL, 0, NULL, NULL};
    const PMethodInfo *m = cls ? phpn_find_method(cls, name.s->data, name.len) : NULL;
    if (m) {
        s.params = m->params ? m->params : (const PParamInfo *)"";
        s.n = m->params ? m->n_params : 0;
        s.name = m->name;
    } else {
        s.params = (const PParamInfo *)"";
    }
    return s;
}

static Value member_name(Frame *f, Value nm) {
    if (nm.t == T_STRING) return nm;
    return phpn_to_str(ev(f, nm));
}

static Value ev_method_call_with(Frame *f, Value n, Value obj);
static Value ev_method_call(Frame *f, Value n) {
    Value obj = ev(f, FLD(n, MethodCall, obj));
    if (obj.t == T_NULL && flag(FLD(n, MethodCall, nullsafe))) return PHPN_NULL;
    return ev_method_call_with(f, n, obj);
}

/* the method call `n` on an object already evaluated */
static Value ev_method_call_with(Frame *f, Value n, Value obj) {
    Value nmv = FLD(n, MethodCall, name);
    Value name = member_name(f, nmv);
    Value args = FLD(n, MethodCall, args);
    if (obj.t == T_CLOSURE) {
        IFunc *ifn = ifunc_of_closure(obj.c);
        if (ifn && (seqi(name, "__invoke") || seqi(name, "call"))) {
            Sig s = {ifn, NULL, 0, NULL, ifn->name};
            if (seqi(name, "call")) {
                Value nt = ev(f, FLD(item(args, 0), Arg, value));
                Value args2 = phpn_arr(4);
                for (uint32_t i = 1; i < count_of(args); i++) phpn_arr_push(args2.a, item(args, i));
                Args a = build_args(f, args2, &s);
                Value b = phpn_closure_rebind(obj, nt, nt, true);
                return b.c->fn(b.c, a.argc, a.argv);
            }
            Args a = build_args(f, args, &s);
            return obj.c->fn(obj.c, a.argc, a.argv);
        }
        if (seqi(name, "bindTo")) {
            Sig s0 = {NULL, (const PParamInfo *)"", 0, NULL, NULL};
            Args a = build_args(f, args, &s0);
            return phpn_closure_rebind(obj, a.argc > 0 ? a.argv[0] : PHPN_NULL, a.argc > 1 ? a.argv[1] : PHPN_NULL, a.argc > 1);
        }
    }
    Sig s = method_sig(obj.t == T_OBJECT ? obj.o->cls : NULL, name);
    Args a = build_args(f, args, &s);
    PMethodCache *c = nmv.t == T_STRING ? mcache(n) : NULL;
    return phpn_method_call(obj, name.s->data, name.len, c, f->cls, a.argc, a.argv);
}

/* Closure::bind() / Closure::fromCallable(): the Closure class has no method table */
static bool is_closure_class(Value cref) {
    if (cref.t != T_STRING) return false;
    const char *p = cref.s->data;
    uint32_t l = cref.len;
    if (l && p[0] == '\\') p++, l--;
    return l == 7 && !strncasecmp(p, "Closure", 7);
}
static Value closure_static(Frame *f, Value name, Value args) {
    Sig s = {NULL, (const PParamInfo *)"", 0, NULL, NULL};
    Args a = build_args(f, args, &s);
    if (seqi(name, "fromCallable") && a.argc >= 1) return phpn_closure_from_callable(a.argv[0]);
    if (seqi(name, "bind") && a.argc >= 2) return phpn_closure_rebind(a.argv[0], a.argv[1], a.argc > 2 ? a.argv[2] : PHPN_NULL, a.argc > 2);
    err(&cls_Error, "Call to undefined method Closure::%s()", cstr(name));
}

static Value ev_static_call(Frame *f, Value n) {
    Value cref = FLD(n, StaticCall, class);
    Value name = FLD(n, StaticCall, name);
    Value args = FLD(n, StaticCall, args);
    if (is_closure_class(cref) && name.t == T_STRING) return closure_static(f, name, args);
    PClass *cls = class_ref(f, cref);
    bool forward = cref.t == T_STRING && (seqi(cref, "self") || seqi(cref, "parent") || seqi(cref, "static"));
    const PMethodInfo *m = phpn_find_method(cls, name.s->data, name.len);
    if (!m) {
        /* __callStatic, or __call when there is a compatible $this */
        Sig s = {NULL, (const PParamInfo *)"", 0, NULL, NULL};
        Args a = build_args(f, args, &s);
        if (f->this_.t == T_OBJECT && phpn_instanceof_cls(f->this_.o->cls, cls) && phpn_find_method(cls, "__call", 6))
            return phpn_method_call(f->this_, name.s->data, name.len, NULL, f->cls, a.argc, a.argv);
        return phpn_static_call(cls, name.s->data, name.len, f->cls, f->this_, a.argc, a.argv);
    }
    Sig s = {NULL, m->params ? m->params : (const PParamInfo *)"", m->params ? m->n_params : 0, NULL, m->name};
    Args a = build_args(f, args, &s);
    if (m->is_abstract) err(&cls_Error, "Cannot call abstract method %s::%s()", m->decl->name, m->name);
    if (m->is_static) return m->fn(PHPN_NULL, forward && f->called ? f->called : cls, a.argc, a.argv);
    if (f->this_.t == T_OBJECT && phpn_instanceof_cls(f->this_.o->cls, m->decl)) return m->fn(f->this_, f->this_.o->cls, a.argc, a.argv);
    err(&cls_Error, "Non-static method %s::%s() cannot be called statically", m->decl->name, m->name);
}

static Value ev_new(Frame *f, Value n) {
    Value cref = FLD(n, New_, class);
    Value anon = FLD(n, New_, anonClass);
    PClass *cls;
    if (anon.t == T_OBJECT) {
        cls = side_get(n, TAG_ANON);
        if (!cls) {
            cls = declare_class(f, anon);
            side_put(n, TAG_ANON, cls);
        }
    } else {
        cls = class_ref(f, cref);
    }
    set_line(n);
    Value o = phpn_new(cls);
    Value args = FLD(n, New_, args);
    if (cls->ctor) {
        Sig s = method_sig(cls, phpn_str("__construct", 11));
        Args a = build_args(f, args, &s);
        cls->ctor(o, cls, a.argc, a.argv);
    }
    return o;
}

static Value ev_call_value(Frame *f, Value n) {
    Value callee = ev(f, FLD(n, CallValue, callee));
    Value args = FLD(n, CallValue, args);
    if (callee.t == T_STRING && func_lookup_compiled(callee.s->data, callee.len) < 0 && !func_lookup_interp(callee.s->data, callee.len)
        && !memmem(callee.s->data, callee.len, "::", 2)) {
        Value lc = lower(callee);
        Value r;
        if (is_intrinsic(lc) && intrinsic(f, lc, args, &r)) return r;
    }
    return call_callable(f, callee, args);
}

/* ===================== closures ===================== */

/* names of the variables an arrow function uses from the enclosing scope */
static void collect_free(Value node, Value out, Value params) {
    int k = kind(node);
    if (k == K_Variable) {
        Value nm = FLD(node, Variable, name);
        if (is_this(nm)) return;
        EACH(params, p) if (seq(FLD(p, Param, name), cstr(nm))) return;
        phpn_arr_set(out.a, nm, phpn_bool(true));
        return;
    }
    if (k == K_Closure && !flag(FLD(node, Closure, isArrow))) {
        EACH(FLD(node, Closure, uses), u) phpn_arr_set(out.a, FLD(u, ClosureUse, name), phpn_bool(true));
        return;
    }
    if (k == K_ClassDecl || k == K_FunctionDecl) return;
    if (node.t == T_ARRAY) {
        for (uint32_t i = 0; i < node.a->used; i++)
            if (node.a->e[i].key.t != T_UNDEF) collect_free(node.a->e[i].val, out, params);
        return;
    }
    if (node.t != T_OBJECT || k == K_NONE) return;
    PClass *c = node.o->cls;
    for (int i = 0; i < c->n_props; i++) {
        Value v = phpn_pval(node.o->props[i]);
        if (v.t == T_OBJECT || v.t == T_ARRAY) collect_free(v, out, params);
    }
}

static bool has_yield(Value node) {
    int k = kind(node);
    if (k == K_Yield_ || k == K_YieldFrom) return true;
    if (k == K_Closure || k == K_ClassDecl || k == K_FunctionDecl) return false;
    if (k == K_New_) return has_yield(FLD(node, New_, args));
    if (node.t == T_ARRAY) {
        for (uint32_t i = 0; i < node.a->used; i++)
            if (node.a->e[i].key.t != T_UNDEF && has_yield(node.a->e[i].val)) return true;
        return false;
    }
    if (node.t != T_OBJECT || k == K_NONE) return false;
    PClass *c = node.o->cls;
    for (int i = 0; i < c->n_props; i++) {
        Value v = phpn_pval(node.o->props[i]);
        if ((v.t == T_OBJECT || v.t == T_ARRAY) && has_yield(v)) return true;
    }
    return false;
}

static IFunc *new_ifunc(Value decl, Value params, Value body, const char *name, PClass *cls) {
    IFunc *fn = phpn_alloc(sizeof(IFunc));
    keep_alive(fn);
    fn->decl = decl;
    fn->params = params;
    fn->body = body;
    fn->arrow = PHPN_NULL;
    fn->uses = PHPN_NULL;
    fn->free = PHPN_NULL;
    fn->name = name;
    fn->cls = cls;
    fn->lex = cls;
    fn->nparams = (int)count_of(params);
    EACH(params, p0) {
        if (FLD(p0, Param, default).t == T_NULL && !flag(FLD(p0, Param, variadic))) fn->required = (int)i_p0 + 1;
    }
    fn->is_gen = body.t == T_ARRAY && has_yield(body);
    fn->fi.fn = name;
    fn->fi.cls = cls ? cls->name : NULL;
    fn->fi.type = NULL;
    fn->ptypes = fn->nparams ? phpn_alloc(sizeof(PType *) * (size_t)fn->nparams) : NULL;
    return fn;
}

static IFunc *closure_func(Frame *f, Value n) {
    IFunc *fn = side_get(n, TAG_FN);
    if (fn) return fn;
    bool arrow = flag(FLD(n, Closure, isArrow));
    Value body = FLD(n, Closure, body);
    fn = new_ifunc(n, FLD(n, Closure, params), arrow ? PHPN_NULL : body, "{closure}", f->cls);
    fn->is_closure = true;
    fn->lex = f->fn ? f->fn->lex : NULL;
    fn->is_static = flag(FLD(n, Closure, isStatic));
    if (arrow) {
        fn->arrow = FLD(n, Closure, arrowExpr);
        fn->is_gen = has_yield(fn->arrow);
        Value fv = phpn_arr(8);
        collect_free(fn->arrow, fv, fn->params);
        fn->free = fv;
    } else {
        fn->uses = FLD(n, Closure, uses);
    }
    side_put(n, TAG_FN, fn);
    return fn;
}

/* a closure value: cap[0] the function record, then the captured variables (T_REF for `use (&$x)`), in the order of
 * `use` (arrow functions: the free variables; T_UNDEF for one that was not defined) */
static Value ev_closure(Frame *f, Value n) {
    IFunc *fn = closure_func(f, n);
    int nc = 1;
    Value caps[1 + 64];
    caps[0] = phpn_int((int64_t)(intptr_t)fn);
    if (fn->arrow.t != T_NULL) {
        Value fv = fn->free;
        for (uint32_t i = 0; i < fv.a->used && nc < 65; i++) {
            if (fv.a->e[i].key.t == T_UNDEF) continue;
            Value *b = var_find(f, intern(fv.a->e[i].key));
            caps[nc++] = b ? phpn_copy(phpn_deref(*b)) : (Value){.t = T_UNDEF};
        }
    } else {
        EACH(fn->uses, u) {
            if (nc >= 65) err(&cls_Error, "Too many variables captured by a closure");
            Value name = FLD(u, ClosureUse, name);
            if (flag(FLD(u, ClosureUse, byRef))) caps[nc++] = phpn_mkref(var_lval(f, name));
            else {
                Value *b = var_find(f, name);
                if (!b) phpn_warn("Undefined variable $%.*s", (int)name.len, name.s->data);
                caps[nc++] = b ? phpn_copy(phpn_deref(*b)) : PHPN_NULL;
            }
        }
    }
    bool bind_this = f->this_.t == T_OBJECT && !fn->is_static;
    if (f->cls || bind_this) return phpn_closure_bound(interp_closure_entry, bind_this ? f->this_ : PHPN_NULL, f->cls, f->called, nc, caps);
    return phpn_closure_new(interp_closure_entry, "{closure}", nc, caps);
}

static Value interp_closure_entry(PClosure *self, int argc, Value *argv) {
    IFunc *fn = (IFunc *)(intptr_t)self->cap[0].i;
    return call_ifunc(fn, self->this_, self->scope, self->called, self, argc, argv);
}

static Value interp_func_entry(PClosure *self, int argc, Value *argv) {
    IFunc *fn = (IFunc *)(intptr_t)self->cap[0].i;
    return call_ifunc(fn, PHPN_NULL, NULL, NULL, NULL, argc, argv);
}

/* ===================== running a function ===================== */

static Value vm_invoke(IFunc *fn, Value this_, PClass *cls, PClass *called, PClosure *clo, int argc, Value *argv, PGen *gen);
static Code *compile_top(Value stmts);
static Value vm_run_top(Code *c, Frame *fr, PhpnScope *sc);
static Code *compile_func(IFunc *fn);
static bool vm_gen_step(PGen *g);

static Value gen_body(PGen *g) {
    PClosure *c = g->closure;
    IFunc *fn = (IFunc *)(intptr_t)c->cap[0].i;
    return vm_invoke(fn, g->this_, c->scope, g->called ? g->called : c->scope, fn->is_closure ? c : NULL, g->argc, g->argv, g);
}

static bool needs_copy(Value e) {
    switch (kind(e)) {
    case K_Variable: case K_VarVar: case K_Index: case K_PropFetch: case K_StaticPropFetch: case K_ClassConstFetch:
    case K_ConstFetch: case K_Assign: case K_Ternary: case K_Match_: case K_Binary: case K_AssignRef: case K_Silence:
        return true;
    default:
        return false;
    }
}
static inline Value ev_copy(Frame *f, Value e) {
    Value v = ev(f, e);
    return needs_copy(e) ? phpn_copy(v) : v;
}

static Value call_ifunc(IFunc *fn, Value this_, PClass *cls, PClass *called, PClosure *clo, int argc, Value *argv) {
    if (fn->is_gen) {
        PClosure *ctx = clo;
        if (!ctx) {
            Value cap = phpn_int((int64_t)(intptr_t)fn);
            Value cv = phpn_closure_bound(interp_func_entry, this_, cls, called, 1, &cap);
            ctx = cv.c;
        }
        Code *c = fn->code ? fn->code : compile_func(fn);
        Value g = c->stackless ? phpn_gen_new_step(vm_gen_step, argc, argv, this_, called, ctx)
                               : phpn_gen_new(gen_body, argc, argv, this_, called, ctx);
        /* function &gen(): foreach by reference over it is allowed (its values are yielded as copies here) */
        int k = kind(fn->decl);
        Value br = k == K_FunctionDecl ? FLD(fn->decl, FunctionDecl, byRefReturn)
                 : k == K_MethodDecl ? FLD(fn->decl, MethodDecl, byRefReturn)
                 : k == K_Closure ? FLD(fn->decl, Closure, byRefReturn) : PHPN_NULL;
        return flag(br) ? phpn_gen_by_ref(g) : g;
    }
    return vm_invoke(fn, this_, cls, called, clo, argc, argv, NULL);
}

/* ---- method trampolines: one C function per interpreted method (compiled code calls methods through a plain
 * function pointer, PMethodInfo.fn) ---- */

/* k comes last: a trampoline then only loads one register before its jump (16 bytes each on x86-64) */
__attribute__((noinline)) static Value method_entry(Value self, PClass *called, int argc, Value *argv, int k) {
    IFunc *fn = mslots[k];
    if (!fn->body.t || fn->body.t == T_NULL) err(&cls_Error, "Cannot call abstract method %s()", fn->name);
    return call_ifunc(fn, fn->is_static ? PHPN_NULL : self, fn->cls, called, NULL, argc, argv);
}

#define MT1(p) static Value mt_##p(Value s, PClass *c, int argc, Value *argv) { return method_entry(s, c, argc, argv, 0##p); }
#define MT8(p) MT1(p##0) MT1(p##1) MT1(p##2) MT1(p##3) MT1(p##4) MT1(p##5) MT1(p##6) MT1(p##7)
#define MT64(p) MT8(p##0) MT8(p##1) MT8(p##2) MT8(p##3) MT8(p##4) MT8(p##5) MT8(p##6) MT8(p##7)
#define MT512(p) MT64(p##0) MT64(p##1) MT64(p##2) MT64(p##3) MT64(p##4) MT64(p##5) MT64(p##6) MT64(p##7)
MT512(0) MT512(1) MT512(2) MT512(3) MT512(4) MT512(5) MT512(6) MT512(7)
#define MR1(p) mt_##p,
#define MR8(p) MR1(p##0) MR1(p##1) MR1(p##2) MR1(p##3) MR1(p##4) MR1(p##5) MR1(p##6) MR1(p##7)
#define MR64(p) MR8(p##0) MR8(p##1) MR8(p##2) MR8(p##3) MR8(p##4) MR8(p##5) MR8(p##6) MR8(p##7)
#define MR512(p) MR64(p##0) MR64(p##1) MR64(p##2) MR64(p##3) MR64(p##4) MR64(p##5) MR64(p##6) MR64(p##7)
static const PMethodFn mtramp[4096] = {MR512(0) MR512(1) MR512(2) MR512(3) MR512(4) MR512(5) MR512(6) MR512(7)};

/* trampoline => method, for calls from bytecode that skip the trampoline */
#define TRAMP_HASH 8192
static struct { PMethodFn fn; IFunc *ifn; } tramp_map[TRAMP_HASH];
static inline unsigned tramp_hash(PMethodFn fn) { return (unsigned)(((uintptr_t)fn >> 4) * 2654435761u) & (TRAMP_HASH - 1); }

static PMethodFn method_slot(IFunc *fn) {
    if (n_mslots >= 4096) err(&cls_Error, "eval(): too many methods declared by interpreted code (the limit is 4096)");
    mslots[n_mslots] = fn;
    PMethodFn t = mtramp[n_mslots++];
    unsigned h = tramp_hash(t);
    while (tramp_map[h].fn) h = (h + 1) & (TRAMP_HASH - 1);
    tramp_map[h].fn = t;
    tramp_map[h].ifn = fn;
    return t;
}

static IFunc *tramp_ifunc(PMethodFn t) {
    for (unsigned h = tramp_hash(t); tramp_map[h].fn; h = (h + 1) & (TRAMP_HASH - 1))
        if (tramp_map[h].fn == t) return tramp_map[h].ifn;
    return NULL;
}

/* ===================== expressions ===================== */

static Value const_fetch(Frame *f, Value n) {
    Value name = FLD(n, ConstFetch, name);
    Value fb = FLD(n, ConstFetch, fallback);
    (void)f;
    if (name.len && name.s->data[0] == '\\') name = phpn_str(name.s->data + 1, name.len - 1);
    if (fb.t == T_STRING && !phpn_const_dyn_defined(name)) return phpn_const_dyn_get(fb);
    return phpn_const_dyn_get(name);
}

static Value class_const_fetch(Frame *f, Value n) {
    Value cref = FLD(n, ClassConstFetch, class);
    Value name = FLD(n, ClassConstFetch, name);
    if (seqi(name, "class")) {
        if (cref.t == T_STRING && !seqi(cref, "self") && !seqi(cref, "static") && !seqi(cref, "parent")) {
            if (cref.len && cref.s->data[0] == '\\') return phpn_str(cref.s->data + 1, cref.len - 1);
            return cref;
        }
        if (cref.t != T_STRING) {
            Value v = ev(f, cref);
            if (v.t == T_CLOSURE) return phpn_str("Closure", 7);
            if (v.t != T_OBJECT) err(&cls_TypeError, "Cannot use \"::class\" on %s", phpn_value_name(v));
            return phpn_str_cstr(v.o->cls->name);
        }
        return phpn_str_cstr(class_named(f, cref)->name);
    }
    PClass *cls = class_ref(f, cref);
    return phpn_class_const(cls, cstr(name));
}

static Value magic_const(Frame *f, Value n) {
    Value name = FLD(n, MagicConst, name);
    if (seq(name, "__namespace__")) {
        Value r = FLD(n, MagicConst, resolved);
        return r.t == T_STRING ? r : phpn_str("", 0);
    }
    PClass *lex = f->fn ? f->fn->lex : NULL; /* the class the code is written in (not the scope eval() runs in) */
    if (seq(name, "__class__")) return lex ? phpn_str_cstr(lex->name) : phpn_str("", 0);
    if (seq(name, "__function__")) return f->fn ? phpn_str_cstr(f->fn->fi.fn) : phpn_str("", 0);
    if (seq(name, "__method__")) {
        if (!f->fn) return phpn_str("", 0);
        if (lex && !f->fn->is_closure) return phpn_concat(phpn_str_cstr(lex->name), phpn_concat(phpn_str("::", 2), phpn_str_cstr(f->fn->fi.fn)));
        return phpn_str_cstr(f->fn->fi.fn);
    }
    return phpn_str("", 0);
}

static bool instance_of(Frame *f, Value v, Value cref) {
    if (cref.t == T_STRING) {
        PClass *c;
        if (seqi(cref, "self") || seqi(cref, "static") || seqi(cref, "parent")) c = class_named(f, cref);
        else c = phpn_class_find(cref.s->data, cref.len);
        if (!c) return false;
        if (v.t == T_CLOSURE) return strcasecmp(c->name, "Closure") == 0;
        return phpn_instanceof(v, c);
    }
    Value cv = ev(f, cref);
    PClass *c;
    if (cv.t == T_OBJECT) c = cv.o->cls;
    else if (cv.t == T_STRING) c = phpn_class_find(cv.s->data, cv.len);
    else err(&cls_Error, "Class name must be a valid object or a string");
    return c && phpn_instanceof(v, c);
}

enum { OP_ADD = 1, OP_SUB, OP_MUL, OP_DIV, OP_MOD, OP_POW, OP_BAND, OP_BOR, OP_BXOR, OP_SHL, OP_SHR, OP_CONCAT,
       OP_EQ, OP_NE, OP_ID, OP_NID, OP_LT, OP_LE, OP_GT, OP_GE, OP_CMP, OP_AND, OP_OR, OP_XOR, OP_COALESCE };

static int op_code(Value op) {
    const char *s = op.s->data;
    switch (op.len) {
    case 1:
        switch (s[0]) {
        case '+': return OP_ADD; case '-': return OP_SUB; case '*': return OP_MUL; case '/': return OP_DIV;
        case '%': return OP_MOD; case '&': return OP_BAND; case '|': return OP_BOR; case '^': return OP_BXOR;
        case '.': return OP_CONCAT; case '<': return OP_LT; case '>': return OP_GT;
        }
        break;
    case 2:
        if (s[0] == '*' && s[1] == '*') return OP_POW;
        if (s[0] == '<' && s[1] == '<') return OP_SHL;
        if (s[0] == '>' && s[1] == '>') return OP_SHR;
        if (s[0] == '=' && s[1] == '=') return OP_EQ;
        if (s[0] == '!' && s[1] == '=') return OP_NE;
        if (s[0] == '<' && s[1] == '>') return OP_NE;
        if (s[0] == '<' && s[1] == '=') return OP_LE;
        if (s[0] == '>' && s[1] == '=') return OP_GE;
        if (s[0] == '&' && s[1] == '&') return OP_AND;
        if (s[0] == '|' && s[1] == '|') return OP_OR;
        if (s[0] == '?' && s[1] == '?') return OP_COALESCE;
        if ((s[0] | 32) == 'o' && (s[1] | 32) == 'r') return OP_OR;
        break;
    case 3:
        if (!memcmp(s, "===", 3)) return OP_ID;
        if (!memcmp(s, "!==", 3)) return OP_NID;
        if (!memcmp(s, "<=>", 3)) return OP_CMP;
        if (!strncasecmp(s, "and", 3)) return OP_AND;
        if (!strncasecmp(s, "xor", 3)) return OP_XOR;
        break;
    }
    err(&cls_Error, "Unsupported operator %.*s", (int)op.len, s);
}

static Value arith(int op, Value l, Value r) {
    switch (op) {
    case OP_ADD: return phpn_add(l, r);
    case OP_SUB: return phpn_sub(l, r);
    case OP_MUL: return phpn_mul(l, r);
    case OP_DIV: return phpn_div(l, r);
    case OP_MOD: return phpn_mod(l, r);
    case OP_POW: return phpn_pow(l, r);
    case OP_BAND: return phpn_band(l, r);
    case OP_BOR: return phpn_bor(l, r);
    case OP_BXOR: return phpn_bxor(l, r);
    case OP_SHL: return phpn_shl(l, r);
    case OP_SHR: return phpn_shr(l, r);
    case OP_CONCAT: return phpn_concat(l, r);
    case OP_EQ: return phpn_bool(phpn_loose_eq(l, r));
    case OP_NE: return phpn_bool(!phpn_loose_eq(l, r));
    case OP_ID: return phpn_bool(phpn_strict_eq(l, r));
    case OP_NID: return phpn_bool(!phpn_strict_eq(l, r));
    case OP_LT: return phpn_bool(phpn_cmp(l, r) < 0);
    case OP_LE: return phpn_bool(phpn_cmp(l, r) <= 0);
    case OP_GT: return phpn_bool(phpn_cmp(r, l) < 0);
    case OP_GE: return phpn_bool(phpn_cmp(r, l) <= 0);
    case OP_CMP: return phpn_int(phpn_cmp(l, r));
    }
    err(&cls_Error, "Unsupported operator");
}

static inline int node_op(Value n, Value op) {
    (void)n;
    return op_code(op);
}

static Value ev_binary(Frame *f, Value n) {
    int op = node_op(n, FLD(n, Binary, op));
    Value le = FLD(n, Binary, left), re = FLD(n, Binary, right);
    switch (op) {
    case OP_AND: return phpn_bool(phpn_truthy(ev(f, le)) && phpn_truthy(ev(f, re)));
    case OP_OR: return phpn_bool(phpn_truthy(ev(f, le)) || phpn_truthy(ev(f, re)));
    case OP_XOR: {
        bool a = phpn_truthy(ev(f, le));
        return phpn_bool(a != phpn_truthy(ev(f, re)));
    }
    case OP_COALESCE: {
        Value l = ev_quiet(f, le);
        return l.t != T_NULL ? l : ev(f, re);
    }
    case OP_CONCAT: {
        /* a . b . c ...: one concatenation of all the parts */
        Value parts[16];
        int np = 0;
        Value stack[16];
        int ns = 0;
        Value cur = n;
        while (kind(cur) == K_Binary && node_op(cur, FLD(cur, Binary, op)) == OP_CONCAT && ns < 15) {
            stack[ns++] = FLD(cur, Binary, right);
            cur = FLD(cur, Binary, left);
        }
        parts[np++] = ev(f, cur);
        while (ns > 0 && np < 16) parts[np++] = ev(f, stack[--ns]);
        return phpn_concat_n(np, parts);
    }
    }
    Value l = ev(f, le);
    Value r = ev(f, re);
    return arith(op, l, r);
}

static Value ev_array(Frame *f, Value n) {
    Value items = FLD(n, ArrayLit, items);
    Value arr = phpn_arr(count_of(items) ? count_of(items) : 1);
    EACH(items, it) {
        if (it.t == T_NULL) err(&cls_Error, "Cannot use empty array elements in arrays");
        Value v = FLD(it, ArrayItem, value);
        if (flag(FLD(it, ArrayItem, unpack))) {
            phpn_lit_spread(&arr, ev(f, v));
            continue;
        }
        Value k = FLD(it, ArrayItem, key);
        if (k.t != T_NULL) {
            Value kv = ev(f, k);
            phpn_lit_set(&arr, kv, ev_copy(f, v));
        } else {
            phpn_lit_push(&arr, ev_copy(f, v));
        }
    }
    return arr;
}

static Value prop_name(Frame *f, Value nm) { return member_name(f, nm); }

static Value ev_prop(Frame *f, Value n, bool quiet) {
    Value obj = quiet ? ev_quiet(f, FLD(n, PropFetch, obj)) : ev(f, FLD(n, PropFetch, obj));
    if (obj.t == T_NULL && flag(FLD(n, PropFetch, nullsafe))) return PHPN_NULL;
    Value nmv = FLD(n, PropFetch, name);
    Value name = prop_name(f, nmv);
    PPropCache *c = nmv.t == T_STRING ? pcache(n) : NULL;
    return quiet ? phpn_prop_get_quiet(obj, name.s->data, name.len, c, f->cls) : phpn_prop_get(obj, name.s->data, name.len, c, f->cls);
}

static Value *static_prop_ptr(Frame *f, Value n) {
    PClass *cls = class_ref(f, FLD(n, StaticPropFetch, class));
    Value name = FLD(n, StaticPropFetch, name);
    return phpn_static_prop(cls, cstr(name), f->cls);
}

static Value *varvar_ptr(Frame *f, Value n, bool write) {
    Value name = intern(phpn_to_str(ev(f, FLD(n, VarVar, name))));
    if (write) return var_lval(f, name);
    Value *b = var_find(f, name);
    if (!b) {
        phpn_warn("Undefined variable $%.*s", (int)name.len, name.s->data);
        b = phpn_box();
    }
    return b;
}

static Value ev_quiet(Frame *f, Value n) {
    switch (kind(n)) {
    case K_Variable: return var_get(f, FLD(n, Variable, name), true);
    case K_Index: {
        Value key = FLD(n, Index, key);
        if (key.t == T_NULL) err(&cls_Error, "Cannot use [] for reading");
        Value base = ev_quiet(f, FLD(n, Index, base));
        return phpn_dim_get_quiet(base, ev(f, key));
    }
    case K_PropFetch: return ev_prop(f, n, true);
    case K_VarVar: {
        Value name = intern(phpn_to_str(ev(f, FLD(n, VarVar, name))));
        Value *b = var_find(f, name);
        return b ? phpn_deref(*b) : PHPN_NULL;
    }
    case K_StaticPropFetch: {
        PClass *cls = class_ref(f, FLD(n, StaticPropFetch, class));
        Value name = FLD(n, StaticPropFetch, name);
        for (int i = 0; i < cls->n_statics; i++)
            if (seq(name, cls->statics[i].name)) return phpn_pval(*cls->statics[i].slot);
        return PHPN_NULL;
    }
    default: return ev(f, n);
    }
}

static bool ev_isset1(Frame *f, Value v) {
    switch (kind(v)) {
    case K_Variable: {
        Value name = FLD(v, Variable, name);
        if (is_this(name)) return f->this_.t == T_OBJECT;
        Value *b = var_find(f, name);
        return b && phpn_deref(*b).t != T_NULL;
    }
    case K_Index: {
        Value key = FLD(v, Index, key);
        if (key.t == T_NULL) err(&cls_Error, "Cannot use [] for reading");
        return phpn_isset_dim(ev_quiet(f, FLD(v, Index, base)), ev(f, key));
    }
    case K_PropFetch: {
        Value obj = ev_quiet(f, FLD(v, PropFetch, obj));
        if (obj.t == T_NULL) return false;
        Value name = prop_name(f, FLD(v, PropFetch, name));
        return phpn_prop_isset(obj, name.s->data, name.len, NULL, f->cls);
    }
    default: return ev_quiet(f, v).t != T_NULL;
    }
}

static Value ev_incdec(Frame *f, Value n) {
    Value t = FLD(n, IncDec, target);
    bool inc = flag(FLD(n, IncDec, inc)), prefix = flag(FLD(n, IncDec, prefix));
    if (kind(t) == K_PropFetch) {
        Value obj = ev(f, FLD(t, PropFetch, obj));
        Value name = prop_name(f, FLD(t, PropFetch, name));
        Value old = phpn_prop_get(obj, name.s->data, name.len, NULL, f->cls);
        Value nv = inc ? phpn_inc(old) : phpn_dec(old);
        phpn_prop_assign(obj, name.s->data, name.len, NULL, f->cls, nv);
        return prefix ? nv : old;
    }
    Value *p = lval(f, t);
    Value old = *p;
    if (old.t == T_NULL && kind(t) == K_Variable && !inc) { /* --null stays null */
        return PHPN_NULL;
    }
    Value nv = inc ? phpn_inc(old) : phpn_dec(old);
    *p = nv;
    return prefix ? nv : old;
}

static bool list_has_ref(Value list);
static void destructure_ref(Frame *f, Value target, Value *src);

static Value ev_assign(Frame *f, Value n) {
    Value t = FLD(n, Assign, target);
    Value opv = FLD(n, Assign, op);
    Value ve = FLD(n, Assign, value);
    if (opv.t == T_NULL) {
        if (kind(t) == K_ArrayLit && list_has_ref(t)) {
            int ks = kind(ve);
            Value *src;
            if (ks == K_Variable || ks == K_Index || ks == K_PropFetch || ks == K_StaticPropFetch || ks == K_VarVar) src = lval(f, ve);
            else {
                src = phpn_box();
                *src = ev_copy(f, ve);
            }
            destructure_ref(f, t, src);
            return *src;
        }
        if (kind(t) == K_ArrayLit) {
            Value v = ev(f, ve);
            assign_to(f, t, v);
            return v;
        }
        Value v = ev_copy(f, ve);
        assign_to(f, t, v);
        return v;
    }
    if (seq(opv, "??")) {
        Value cur = ev_quiet(f, t);
        if (cur.t != T_NULL) return cur;
        Value v = ev_copy(f, ve);
        assign_to(f, t, v);
        return v;
    }
    int op = node_op(n, opv);
    if (kind(t) == K_PropFetch) { /* read, compute, write back (__get / __set) */
        Value obj = ev(f, FLD(t, PropFetch, obj));
        Value name = prop_name(f, FLD(t, PropFetch, name));
        Value cur = phpn_prop_get(obj, name.s->data, name.len, NULL, f->cls);
        Value r = arith(op, cur, ev(f, ve));
        return phpn_prop_assign(obj, name.s->data, name.len, NULL, f->cls, r);
    }
    if (kind(t) == K_Index && kind(FLD(t, Index, base)) != K_NONE) {
        /* an ArrayAccess object: offsetGet / offsetSet */
        Value base = ev_quiet(f, FLD(t, Index, base));
        if (base.t == T_OBJECT) {
            Value key = ev(f, FLD(t, Index, key));
            Value cur = phpn_dim_get(base, key);
            Value r = arith(op, cur, ev(f, ve));
            phpn_dim_assign(&base, key, r);
            return r;
        }
    }
    Value rhs = ev(f, ve);
    Value *p = lval(f, t);
    if (op == OP_CONCAT) return phpn_concat_assign(p, rhs);
    Value r = arith(op, *p, rhs);
    phpn_assign(p, r);
    return r;
}

static void destructure(Frame *f, Value target, Value v) {
    int64_t idx = 0;
    EACH(FLD(target, ArrayLit, items), it) {
        if (it.t == T_NULL) { idx++; continue; }
        Value k = FLD(it, ArrayItem, key);
        Value key = k.t != T_NULL ? ev(f, k) : phpn_int(idx);
        idx++;
        Value el = v.t == T_ARRAY || v.t == T_OBJECT || v.t == T_STRING ? phpn_dim_get(v, key) : PHPN_NULL;
        assign_to(f, FLD(it, ArrayItem, value), phpn_copy(el));
    }
}

static void assign_to(Frame *f, Value t, Value v) {
    switch (kind(t)) {
    case K_Variable: {
        Value name = FLD(t, Variable, name);
        if (is_this(name)) err(&cls_Error, "Cannot re-assign $this");
        Value *d = var_lval(f, name);
        phpn_assign(d, phpn_rchk(d, v, PHPN_STRICT_CUR)); /* a reference bound to a typed property */
        return;
    }
    case K_Index: {
        Value base = FLD(t, Index, base);
        Value key = FLD(t, Index, key);
        if (kind(base) == K_Variable && is_this(FLD(base, Variable, name))) {
            Value th = this_of(f);
            if (key.t == T_NULL) phpn_dim_append_assign(&th, v);
            else phpn_dim_assign(&th, ev(f, key), v);
            return;
        }
        if (kind(base) == K_PropFetch || kind(base) == K_Index) {
            /* $obj[...][k] = v / $obj->a[k] = v where the base is an ArrayAccess object: through the handle */
            Value peek = kind(base) == K_PropFetch ? PHPN_NULL : PHPN_NULL;
            (void)peek;
        }
        Value kv = key.t == T_NULL ? PHPN_NULL : ev(f, key);
        Value *bp = lval(f, base);
        if (key.t == T_NULL) phpn_dim_append_assign(bp, v);
        else phpn_dim_assign(bp, kv, v);
        return;
    }
    case K_PropFetch: {
        if (flag(FLD(t, PropFetch, nullsafe))) err(&cls_Error, "Can't use nullsafe operator in write context");
        Value obj = ev(f, FLD(t, PropFetch, obj));
        Value nmv = FLD(t, PropFetch, name);
        Value name = prop_name(f, nmv);
        phpn_prop_assign(obj, name.s->data, name.len, nmv.t == T_STRING ? pcache(t) : NULL, f->cls, v);
        return;
    }
    case K_StaticPropFetch: phpn_assign(static_prop_ptr(f, t), v); return;
    case K_VarVar: phpn_assign(varvar_ptr(f, t, true), v); return;
    case K_ArrayLit: destructure(f, t, v); return;
    }
    err(&cls_Error, "Assignments can only happen to writable values");
}

static Value *lval(Frame *f, Value n) {
    switch (kind(n)) {
    case K_Variable: {
        Value name = FLD(n, Variable, name);
        if (is_this(name)) {
            Value *b = phpn_alloc(sizeof(Value));
            *b = this_of(f);
            return b;
        }
        return var_lval(f, name);
    }
    case K_Index: {
        Value key = FLD(n, Index, key);
        Value kv = key.t == T_NULL ? PHPN_NULL : ev(f, key);
        Value *base = lval(f, FLD(n, Index, base));
        if (base->t == T_OBJECT) {
            /* ArrayAccess: writes go to the value offsetGet() returns (objects are handles) */
            Value *b = phpn_alloc(sizeof(Value));
            *b = key.t == T_NULL ? PHPN_NULL : phpn_dim_get(*base, kv);
            return b;
        }
        return key.t == T_NULL ? phpn_dim_append_w(base) : phpn_dim_w(base, kv);
    }
    case K_PropFetch: {
        if (flag(FLD(n, PropFetch, nullsafe))) err(&cls_Error, "Can't use nullsafe operator in write context");
        Value obj = ev(f, FLD(n, PropFetch, obj));
        Value nmv = FLD(n, PropFetch, name);
        Value name = prop_name(f, nmv);
        return phpn_prop_w(obj, name.s->data, name.len, nmv.t == T_STRING ? pcache(n) : NULL, f->cls);
    }
    case K_StaticPropFetch: return static_prop_ptr(f, n);
    case K_VarVar: return varvar_ptr(f, n, true);
    }
    /* a temporary: writes go nowhere */
    Value *b = phpn_alloc(sizeof(Value));
    *b = ev(f, n);
    return b;
}

/* the storage `&expr` names: a property or a static property becomes a reference (a box) */
static Value *ref_lval(Frame *f, Value n) {
    if (kind(n) == K_PropFetch) {
        if (flag(FLD(n, PropFetch, nullsafe))) err(&cls_Error, "Cannot take reference of a nullsafe chain");
        Value obj = ev(f, FLD(n, PropFetch, obj));
        Value nmv = FLD(n, PropFetch, name);
        Value name = prop_name(f, nmv);
        return phpn_prop_ref(obj, name.s->data, name.len, nmv.t == T_STRING ? pcache(n) : NULL, f->cls);
    }
    if (kind(n) == K_StaticPropFetch) {
        PClass *cls = class_ref(f, FLD(n, StaticPropFetch, class));
        return phpn_slot_ref(phpn_static_prop_raw(cls, cstr(FLD(n, StaticPropFetch, name)), f->cls, true), NULL);
    }
    return lval(f, n); /* an array element: bound directly (docs/language/limitations.md) */
}

static Value bind_to(Frame *f, Value t, Value *src);

static Value ev_assign_ref(Frame *f, Value n) {
    Value t = FLD(n, AssignRef, target), s = FLD(n, AssignRef, source);
    int ks = kind(s);
    if (ks == K_New_ || ks == K_Call || ks == K_MethodCall || ks == K_StaticCall || ks == K_CallValue) {
        Value v = ev(f, s);
        assign_to(f, t, v);
        return v;
    }
    return bind_to(f, t, ref_lval(f, s));
}

static bool list_has_ref(Value list) {
    EACH(FLD(list, ArrayLit, items), it) {
        if (it.t == T_NULL) continue;
        if (flag(FLD(it, ArrayItem, byRef))) return true;
        Value v = FLD(it, ArrayItem, value);
        if (kind(v) == K_ArrayLit && list_has_ref(v)) return true;
    }
    return false;
}

/* `[&$a, 'k' => &$obj->p] = $src`: the elements named by reference become references (boxes) bound to the targets */
static void destructure_ref(Frame *f, Value target, Value *src) {
    int64_t idx = 0;
    EACH(FLD(target, ArrayLit, items), it) {
        if (it.t == T_NULL) { idx++; continue; }
        Value k = FLD(it, ArrayItem, key);
        Value key = k.t != T_NULL ? ev(f, k) : phpn_int(idx);
        idx++;
        Value v = FLD(it, ArrayItem, value);
        if (flag(FLD(it, ArrayItem, byRef))) bind_to(f, v, phpn_dim_ref(src, key));
        else if (kind(v) == K_ArrayLit && list_has_ref(v)) destructure_ref(f, v, phpn_dim_w(src, key));
        else {
            Value el = src->t == T_ARRAY || src->t == T_OBJECT || src->t == T_STRING ? phpn_dim_get(*src, key) : PHPN_NULL;
            assign_to(f, v, phpn_copy(el));
        }
    }
}

/* binds the target `t` (a variable, property, static property, array element or a list) to the storage `src` */
static Value bind_to(Frame *f, Value t, Value *src) {
    if (kind(t) == K_Variable) {
        var_bind(f, FLD(t, Variable, name), src);
        return *src;
    }
    if (kind(t) == K_ArrayLit) {
        destructure_ref(f, t, src);
        return *src;
    }
    if (kind(t) == K_PropFetch) {
        if (flag(FLD(t, PropFetch, nullsafe))) err(&cls_Error, "Can't use nullsafe operator in write context");
        Value obj = ev(f, FLD(t, PropFetch, obj));
        Value name = prop_name(f, FLD(t, PropFetch, name));
        return phpn_prop_bind(obj, name.s->data, name.len, f->cls, src, false);
    }
    if (kind(t) == K_StaticPropFetch) {
        PClass *cls = class_ref(f, FLD(t, StaticPropFetch, class));
        phpn_slot_bind(phpn_static_prop_raw(cls, cstr(FLD(t, StaticPropFetch, name)), f->cls, true), src, NULL, false);
        return *src;
    }
    if (kind(t) == K_Index) {
        Value key = FLD(t, Index, key);
        Value kv = key.t == T_NULL ? PHPN_NULL : ev(f, key);
        Value *bp = lval(f, FLD(t, Index, base));
        return phpn_dim_bind(bp, kv, key.t != T_NULL, src);
    }
    err(&cls_Error, "Cannot assign by reference to this expression");
}

static Value ev_match(Frame *f, Value n) {
    Value s = ev(f, FLD(n, Match_, subject));
    Value def = PHPN_NULL;
    EACH(FLD(n, Match_, arms), arm) {
        Value conds = FLD(arm, MatchArm, conds);
        if (conds.t == T_NULL) { def = arm; continue; }
        EACH(conds, c) if (phpn_strict_eq(s, ev(f, c))) return ev(f, FLD(arm, MatchArm, body));
    }
    if (def.t != T_NULL) return ev(f, FLD(def, MatchArm, body));
    phpn_match_error(s);
}

static Value fcc(Frame *f, Value n) {
    Value call = FLD(n, FirstClassCallable, call);
    switch (kind(call)) {
    case K_Call: {
        CallSite *cs = side_get(call, TAG_CALL);
        if (!cs) cs = resolve_call(call);
        if (cs->kind == CS_INTERP) return (Value){.t = T_CLOSURE, .c = cs->ifn};
        Value nm = FLD(call, Call, fallback).t == T_STRING && func_lookup_compiled(FLD(call, Call, name).s->data, FLD(call, Call, name).len) < 0
            ? FLD(call, Call, fallback) : FLD(call, Call, name);
        return phpn_closure_from_callable(nm);
    }
    case K_MethodCall: {
        Value obj = ev(f, FLD(call, MethodCall, obj));
        Value arr = phpn_arr(2);
        phpn_arr_push(arr.a, obj);
        phpn_arr_push(arr.a, member_name(f, FLD(call, MethodCall, name)));
        return phpn_closure_from_callable(arr);
    }
    case K_StaticCall: {
        PClass *c = class_ref(f, FLD(call, StaticCall, class));
        Value arr = phpn_arr(2);
        phpn_arr_push(arr.a, phpn_str_cstr(c->name));
        phpn_arr_push(arr.a, FLD(call, StaticCall, name));
        return phpn_closure_from_callable(arr);
    }
    case K_CallValue: return phpn_closure_from_callable(ev(f, FLD(call, CallValue, callee)));
    }
    err(&cls_Error, "Cannot create a closure from this expression");
}

static Value cast(Value v, Value type) {
    const char *t = cstr(type);
    int ty = !strcmp(t, "int") ? T_INT : !strcmp(t, "float") ? T_FLOAT : !strcmp(t, "string") ? T_STRING
        : !strcmp(t, "bool") ? T_BOOL : !strcmp(t, "array") ? T_ARRAY : T_OBJECT;
    return phpn_cast(v, ty);
}

static Value ev(Frame *f, Value n) {
    switch (kind(n)) {
    case K_IntLit: return FLD(n, IntLit, value);
    case K_FloatLit: return FLD(n, FloatLit, value);
    case K_StrLit: return FLD(n, StrLit, value);
    case K_BoolLit: return FLD(n, BoolLit, value);
    case K_NullLit: return PHPN_NULL;
    case K_Interp: {
        Value parts = FLD(n, Interp, parts);
        uint32_t np = count_of(parts);
        Value *pv = phpn_alloc(sizeof(Value) * (np ? np : 1));
        uint32_t i = 0;
        EACH(parts, p) pv[i++] = ev(f, p);
        return phpn_concat_n((int)i, pv);
    }
    case K_Variable: return var_get(f, FLD(n, Variable, name), false);
    case K_VarVar: return phpn_deref(*varvar_ptr(f, n, false));
    case K_Index: {
        Value key = FLD(n, Index, key);
        if (key.t == T_NULL) err(&cls_Error, "Cannot use [] for reading");
        Value base = ev(f, FLD(n, Index, base));
        return phpn_dim_get(base, ev(f, key));
    }
    case K_ArrayLit: return ev_array(f, n);
    case K_Assign: return ev_assign(f, n);
    case K_Binary: return ev_binary(f, n);
    case K_Unary: {
        Value op = FLD(n, Unary, op);
        Value v = ev(f, FLD(n, Unary, expr));
        switch (op.s->data[0]) {
        case '!': return phpn_bool(!phpn_truthy(v));
        case '-': return phpn_neg(v);
        case '+': return phpn_plus(v);
        case '~': return phpn_bnot(v);
        }
        err(&cls_Error, "Unsupported unary operator");
    }
    case K_Cast: return cast(ev(f, FLD(n, Cast, expr)), FLD(n, Cast, type));
    case K_IncDec: return ev_incdec(f, n);
    case K_Ternary: {
        Value then = FLD(n, Ternary, then);
        if (then.t == T_NULL) {
            Value c = ev(f, FLD(n, Ternary, cond));
            return phpn_truthy(c) ? c : ev(f, FLD(n, Ternary, else));
        }
        return phpn_truthy(ev(f, FLD(n, Ternary, cond))) ? ev(f, then) : ev(f, FLD(n, Ternary, else));
    }
    case K_Call: set_line(n); return ev_call(f, n);
    case K_CallValue: set_line(n); return ev_call_value(f, n);
    case K_ConstFetch: return const_fetch(f, n);
    case K_Isset_: {
        EACH(FLD(n, Isset_, vars), v) if (!ev_isset1(f, v)) return phpn_bool(false);
        return phpn_bool(true);
    }
    case K_Empty_: return phpn_bool(!phpn_truthy(ev_quiet(f, FLD(n, Empty_, expr))));
    case K_Exit_: {
        Value e = FLD(n, Exit_, expr);
        phpn_exit(e.t == T_NULL ? PHPN_NULL : ev(f, e));
    }
    case K_Print_: phpn_echo(ev(f, FLD(n, Print_, expr))); return phpn_int(1);
    case K_Closure: return ev_closure(f, n);
    case K_Match_: return ev_match(f, n);
    case K_New_: return ev_new(f, n);
    case K_PropFetch: return ev_prop(f, n, false);
    case K_MethodCall: set_line(n); return ev_method_call(f, n);
    case K_StaticCall: set_line(n); return ev_static_call(f, n);
    case K_StaticPropFetch: return *static_prop_ptr(f, n);
    case K_ClassConstFetch: return class_const_fetch(f, n);
    case K_DynClassConstFetch: {
        PClass *cls = class_ref(f, FLD(n, DynClassConstFetch, class));
        return phpn_class_const_dyn(cls, ev(f, FLD(n, DynClassConstFetch, name)));
    }
    case K_Instanceof_: return phpn_bool(instance_of(f, ev(f, FLD(n, Instanceof_, expr)), FLD(n, Instanceof_, class)));
    case K_Clone_: {
        Value obj = ev(f, FLD(n, Clone_, expr));
        if (FLD(n, Clone_, with).t == T_NULL) return phpn_clone(obj);
        return phpn_clone_with(obj, ev(f, FLD(n, Clone_, with)), f->cls); /* clone($o, [...]) (PHP 8.5) */
    }
    case K_Silence: {
        int sv = phpn_silence++;
        Value r = ev(f, FLD(n, Silence, expr));
        phpn_silence = sv;
        return r;
    }
    case K_Throw_: set_line(n); phpn_throw(ev(f, FLD(n, Throw_, expr)));
    case K_MagicConst: return magic_const(f, n);
    case K_AssignRef: return ev_assign_ref(f, n);
    case K_FirstClassCallable: return fcc(f, n);
    case K_DefaultArg: return (Value){.t = T_UNDEF};
    case K_Include_: {
        Value k = FLD(n, Include_, kind);
        int kk = seq(k, "include_once") ? 1 : seq(k, "require") ? 2 : seq(k, "require_once") ? 3 : 0;
        PhpnScope *sc = frame_scope(f);
        Value r = phpn_include_dyn(ev(f, FLD(n, Include_, path)), kk, phpn_files[phpn_interp_file], sc);
        frame_scope_done(f, sc);
        return r;
    }
    case K_Yield_: {
        if (!f->gen) err(&cls_Error, "The \"yield\" expression can only be used inside a function");
        Value ve = FLD(n, Yield_, value), ke = FLD(n, Yield_, key);
        Value v = ve.t == T_NULL ? PHPN_NULL : ev_copy(f, ve);
        if (ke.t != T_NULL) return phpn_gen_yield(f->gen, ev(f, ke), v);
        return phpn_gen_yield_auto(f->gen, v);
    }
    case K_YieldFrom:
        if (!f->gen) err(&cls_Error, "The \"yield\" expression can only be used inside a function");
        return phpn_gen_yield_from(f->gen, ev(f, FLD(n, YieldFrom, expr)));
    }
    err(&cls_Error, "eval(): this expression is not supported by the interpreter (%s)",
        n.t == T_OBJECT ? n.o->cls->name : phpn_type_name(n));
}

/* ===================== statements ===================== */

static void exec_list(Frame *f, Value stmts) {
    if (stmts.t != T_ARRAY) return;
    PArr *a = stmts.a;
    for (uint32_t i = 0; i < a->used; i++) {
        if (a->e[i].key.t == T_UNDEF) continue;
        exec(f, a->e[i].val);
        if (f->ctl) return;
    }
}

/* after a loop body: true when the loop must stop (break, return, or a break/continue for an outer loop) */
static bool loop_done(Frame *f) {
    if (!f->ctl) return false;
    if (f->ctl == CTL_RETURN) return true;
    if (f->lv > 1) { f->lv--; return true; }
    if (f->ctl == CTL_BREAK) { f->ctl = CTL_NONE; return true; }
    f->ctl = CTL_NONE; /* continue */
    return false;
}

static void exec_foreach(Frame *f, Value s) {
    Value subj = FLD(s, Foreach_, subject);
    Value kv = FLD(s, Foreach_, keyVar), vv = FLD(s, Foreach_, valueVar);
    Value body = FLD(s, Foreach_, body);
    bool by_ref = flag(FLD(s, Foreach_, byRef)) || (kind(vv) == K_ArrayLit && list_has_ref(vv));
    if (by_ref) {
        Value *arr = lval(f, subj);
        if (arr->t == T_OBJECT) { /* the properties become references */
            Value obj = *arr, k;
            PObjRefIter st;
            phpn_obj_ref_begin(obj, f->cls, &st);
            Value *r;
            while ((r = phpn_obj_ref_next(obj, &st, f->cls, &k))) {
                bind_to(f, vv, r);
                if (kv.t != T_NULL) assign_to(f, kv, k);
                exec_list(f, body);
                if (loop_done(f)) break;
            }
            return;
        }
        if (arr->t != T_ARRAY) {
            phpn_warn("foreach() argument must be of type array|object, %s given", phpn_value_name(*arr));
            return;
        }
        Value vname = kind(vv) == K_Variable ? FLD(vv, Variable, name) : PHPN_NULL;
        for (uint32_t i = 0; arr->t == T_ARRAY && i < arr->a->used; i++) {
            phpn_sep(arr);
            if (arr->a->e[i].key.t == T_UNDEF) continue;
            if (kind(vv) != K_Variable) {
                Value key = arr->a->e[i].key;
                bind_to(f, vv, phpn_dim_ref(arr, key));
                if (kv.t != T_NULL) assign_to(f, kv, key);
                exec_list(f, body);
                if (loop_done(f)) break;
                continue;
            }
            if (kv.t != T_NULL) assign_to(f, kv, arr->a->e[i].key);
            var_bind(f, vname, &arr->a->e[i].val);
            exec_list(f, body);
            if (loop_done(f)) break;
        }
        Value *last = vname.t == T_NULL ? NULL : var_find(f, vname);
        if (last) { /* after the loop the variable is an independent copy */
            Value *nb = phpn_box();
            *nb = phpn_copy(*last);
            var_bind(f, vname, nb);
        }
        return;
    }
    Value sv = ev(f, subj);
    PIter it;
    Value k, v;
    phpn_iter_begin(&it, sv, f->cls);
    while (phpn_iter_next(&it, &k, &v)) {
        if (kv.t != T_NULL) assign_to(f, kv, k);
        assign_to(f, vv, phpn_copy(v));
        exec_list(f, body);
        if (loop_done(f)) break;
    }
    phpn_iter_end(&it);
}

static void exec_switch(Frame *f, Value s) {
    Value subj = ev(f, FLD(s, Switch_, subject));
    Value cases = FLD(s, Switch_, cases);
    int start = -1, def = -1, i = 0;
    EACH(cases, c) {
        Value cond = FLD(c, SwitchCase, cond);
        if (cond.t == T_NULL) {
            if (def < 0) def = i;
        } else if (start < 0 && phpn_loose_eq(subj, ev(f, cond))) {
            start = i;
            break;
        }
        i++;
    }
    if (start < 0) start = def;
    if (start < 0) return;
    i = 0;
    EACH(cases, c2) {
        if (i++ < start) continue;
        exec_list(f, FLD(c2, SwitchCase, body));
        if (f->ctl) {
            if (f->ctl == CTL_RETURN) return;
            if (f->lv > 1) { f->lv--; return; }
            f->ctl = CTL_NONE; /* break, or continue (which acts like break in a switch) */
            return;
        }
    }
}

static void run_finally(Frame *f, Value fin) {
    int ctl = f->ctl, lv = f->lv;
    Value ret = f->ret;
    f->ctl = CTL_NONE;
    exec_list(f, fin);
    if (f->ctl == CTL_NONE) {
        f->ctl = ctl;
        f->lv = lv;
        f->ret = ret;
    }
}

static bool catch_matches(Value types, Value ex) {
    EACH(types, t) {
        PClass *c = phpn_class_find(t.s->data, t.len);
        if (c && phpn_instanceof(ex, c)) return true;
    }
    return false;
}

static void exec_try(Frame *f, Value s) {
    Value body = FLD(s, Try_, body), catches = FLD(s, Try_, catches), fin = FLD(s, Try_, finally);
    PTry tr;
    PHPN_TRY(tr);
    if (PHPN_SETJMP(tr.jb) == 0) {
        exec_list(f, body);
        phpn_try_top = tr.prev;
    } else {
        phpn_try_top = tr.prev;
        Value ex = phpn_exception;
        Value cc = PHPN_NULL;
        EACH(catches, c) {
            if (catch_matches(FLD(c, CatchClause, types), ex)) { cc = c; break; }
        }
        if (cc.t == T_NULL) {
            if (fin.t != T_NULL) run_finally(f, fin);
            phpn_throw(ex);
        }
        Value var = FLD(cc, CatchClause, var);
        if (var.t == T_STRING) phpn_assign(var_lval(f, var), ex);
        if (fin.t != T_NULL) {
            PTry tr2;
            PHPN_TRY(tr2);
            if (PHPN_SETJMP(tr2.jb) == 0) {
                exec_list(f, FLD(cc, CatchClause, body));
                phpn_try_top = tr2.prev;
            } else {
                phpn_try_top = tr2.prev;
                Value ex2 = phpn_exception;
                run_finally(f, fin);
                phpn_throw(ex2);
            }
        } else {
            exec_list(f, FLD(cc, CatchClause, body));
        }
    }
    if (fin.t != T_NULL) run_finally(f, fin);
}

static Value *compiled_global(Value name) {
    for (int i = 0; i < phpn_interp_globals_len; i++) {
        const PInterpGlobal *g = &phpn_interp_globals[i];
        if (g->name[0] && strlen(g->name) == name.len && memcmp(g->name, name.s->data, name.len) == 0) return g->boxed ? *g->boxed : g->slot;
    }
    return NULL;
}

static Value *global_box(Value name) {
    Value *cg = compiled_global(name);
    if (cg) return cg;
    /* a variable that top-level code running in the main scope created: handed to the scope now */
    for (Frame *mf = g_main_frames; mf; mf = mf->main_prev) {
        Code *c = mf->code;
        for (int i = 0; i < c->ncv; i++) {
            if (!mf->pending[i] || c->names[i].len != name.len || memcmp(c->names[i].s->data, name.s->data, name.len)) continue;
            Value *b = cv_box(mf, i);
            mf->pending[i] = 0;
            if (g_main_dyn->t != T_ARRAY) *g_main_dyn = phpn_arr(4);
            phpn_arr_set(g_main_dyn->a, c->names[i], phpn_mkref(b));
            return b;
        }
    }
    if (g_main_dyn) {
        if (g_main_dyn->t != T_ARRAY) *g_main_dyn = phpn_arr(4);
        Value *hit = phpn_arr_lookup(g_main_dyn->a, name);
        if (hit) return hit; /* a reference: phpn_arr_lookup() gives its box */
        Value *b = phpn_box();
        phpn_arr_set(g_main_dyn->a, name, phpn_mkref(b));
        return b;
    }
    Value *e = phpn_arr_lookup(g_globals.a, name);
    if (e) return (Value *)(intptr_t)e->i;
    Value *b = phpn_box();
    keep_alive(b);
    phpn_arr_set(g_globals.a, name, phpn_int((int64_t)(intptr_t)b));
    return b;
}

static void exec_static(Frame *f, Value s) {
    Value vars = FLD(s, StaticVar, vars);
    Value **boxes = side_get(s, TAG_STATIC);
    if (!boxes) {
        boxes = phpn_alloc(sizeof(Value *) * (count_of(vars) + 1));
        uint32_t i = 0;
        EACH(vars, pair) {
            Value *b = phpn_box();
            Value init = item(pair, 1);
            if (init.t != T_NULL) *b = phpn_copy(ev(f, init));
            boxes[i++] = b;
        }
        side_put(s, TAG_STATIC, boxes);
    }
    uint32_t i = 0;
    EACH(vars, pair2) var_bind(f, item(pair2, 0), boxes[i++]);
}

static void exec_unset(Frame *f, Value s) {
    EACH(FLD(s, Unset_, targets), t) {
        switch (kind(t)) {
        case K_Variable: var_unset(f, FLD(t, Variable, name)); break;
        case K_Index: {
            Value base = FLD(t, Index, base);
            Value key = ev(f, FLD(t, Index, key));
            if (kind(base) == K_Variable && !var_find(f, FLD(base, Variable, name)) && !is_this(FLD(base, Variable, name))) break;
            Value *bp = lval(f, base);
            phpn_unset_dim(bp, key);
            break;
        }
        case K_PropFetch: {
            Value obj = ev(f, FLD(t, PropFetch, obj));
            Value name = prop_name(f, FLD(t, PropFetch, name));
            phpn_prop_unset(obj, name.s->data, name.len, f->cls);
            break;
        }
        case K_VarVar: var_unset(f, intern(phpn_to_str(ev(f, FLD(t, VarVar, name))))); break;
        default: err(&cls_Error, "Cannot unset this expression");
        }
    }
}

static void exec(Frame *f, Value s) {
    int k = kind(s);
    if (k != K_Nop && k != K_Block) {
        set_line(s);
        if (__builtin_expect(phpn_dtor_pending, 0)) phpn_run_dtors();
    }
    switch (k) {
    case K_ExprStmt: ev(f, FLD(s, ExprStmt, expr)); return;
    case K_Echo_: EACH(FLD(s, Echo_, exprs), e) phpn_echo(ev(f, e)); return;
    case K_InlineHtml: phpn_echo(FLD(s, InlineHtml, text)); return;
    case K_Block: exec_list(f, FLD(s, Block, stmts)); return;
    case K_Nop: return;
    case K_If_: {
        if (phpn_truthy(ev(f, FLD(s, If_, cond)))) { exec_list(f, FLD(s, If_, then)); return; }
        EACH(FLD(s, If_, elseifs), ei) {
            if (phpn_truthy(ev(f, item(ei, 0)))) { exec_list(f, item(ei, 1)); return; }
        }
        exec_list(f, FLD(s, If_, else));
        return;
    }
    case K_While_: {
        Value cond = FLD(s, While_, cond), body = FLD(s, While_, body);
        while (phpn_truthy(ev(f, cond))) {
            exec_list(f, body);
            if (loop_done(f)) break;
        }
        return;
    }
    case K_DoWhile: {
        Value cond = FLD(s, DoWhile, cond), body = FLD(s, DoWhile, body);
        do {
            exec_list(f, body);
            if (loop_done(f)) break;
        } while (phpn_truthy(ev(f, cond)));
        return;
    }
    case K_For_: {
        Value cond = FLD(s, For_, cond), step = FLD(s, For_, step), body = FLD(s, For_, body);
        EACH(FLD(s, For_, init), e) ev(f, e);
        for (;;) {
            bool ok = true;
            EACH(cond, c) ok = phpn_truthy(ev(f, c)); /* the last condition decides */
            if (!ok) break;
            exec_list(f, body);
            if (loop_done(f)) break;
            EACH(step, st) ev(f, st);
        }
        return;
    }
    case K_Foreach_: exec_foreach(f, s); return;
    case K_Switch_: exec_switch(f, s); return;
    case K_Break_: f->ctl = CTL_BREAK; f->lv = (int)FLD(s, Break_, levels).i; return;
    case K_Continue_: f->ctl = CTL_CONTINUE; f->lv = (int)FLD(s, Continue_, levels).i; return;
    case K_Return_: {
        Value e = FLD(s, Return_, expr);
        f->ret = e.t == T_NULL ? PHPN_NULL : ev_copy(f, e);
        f->ctl = CTL_RETURN;
        return;
    }
    case K_Try_: exec_try(f, s); return;
    case K_FunctionDecl:
        if (!side_get(s, TAG_DECLARED)) declare_function(s);
        return;
    case K_ClassDecl:
        if (!side_get(s, TAG_DECLARED)) declare_class(f, s);
        return;
    case K_Unset_: exec_unset(f, s); return;
    case K_Global_:
        EACH(FLD(s, Global_, names), name) var_bind(f, name, global_box(name));
        return;
    case K_StaticVar: exec_static(f, s); return;
    case K_ConstDecl:
        EACH(FLD(s, ConstDecl, consts), pair) phpn_const_dyn_define(item(pair, 0), phpn_copy(ev(f, item(pair, 1))), true);
        return;
    case K_Goto_: case K_Label: err(&cls_Error, "eval(): goto is not supported by the interpreter");
    }
    err(&cls_Error, "eval(): this statement is not supported by the interpreter (%s)", s.t == T_OBJECT ? s.o->cls->name : "?");
}

/* ===================== bytecode compiler ===================== */

/* Opcodes, with the operands (a = 1, b = 2, c = 4, d = 8) that are registers (renumbered when the code is finished:
 * while compiling, temporaries and constants are tagged, see TTAG/KTAG). Conventions: `a` is the destination,
 * `d` a jump target (an instruction index). */
#define OPS(X)                                                                                                         \
    X(NOP, 0) X(MOV, 3) X(MOVS, 0) X(QGET, 3) X(ASSIGN, 3) X(UNSET, 1) X(UNSET_DIM, 3) X(ISSETV, 3) X(THIS, 1)         \
    X(ERR, 0)                                                                                                          \
    X(ADD, 7) X(SUB, 7) X(MUL, 7) X(DIV, 7) X(MOD, 7) X(POW, 7) X(BAND, 7) X(BOR, 7) X(BXOR, 7) X(SHL, 7) X(SHR, 7)    \
    X(CONCAT, 7) X(EQ, 7) X(NE, 7) X(ID, 7) X(NID, 7) X(LT, 7) X(LE, 7) X(GT, 7) X(GE, 7) X(CMP, 7)                    \
    X(NOT, 3) X(NEG, 3) X(PLUS, 3) X(BNOT, 3) X(BOOL, 3) X(CAST, 3) X(CONCATN, 3)                                      \
    X(ASSIGNOP, 3) X(CONCAT_ASSIGN_N, 3) X(DIMOP, 15) X(PREINC, 1) X(PREDEC, 1) X(POSTINC, 3) X(POSTDEC, 3)            \
    X(INCADDR, 3) X(INCPROP, 3)                                                                                        \
    X(JMP, 0) X(JMPZ, 2) X(JMPNZ, 2) X(JNULL, 2) X(JNNULL, 2)                                                          \
    X(JLT, 6) X(JNLT, 6) X(JLE, 6) X(JNLE, 6) X(JGT, 6) X(JNGT, 6) X(JGE, 6) X(JNGE, 6) X(JEQ, 6) X(JNEQ, 6)            \
    X(JID, 6) X(JNID, 6)                                                                                               \
    X(NEWARR, 1) X(APUSH, 3) X(ASET, 7) X(ASPREAD, 3) X(FDIM, 7) X(FDIMK, 7) X(FDIMQ, 7) X(FDIML, 7) X(ISSETDIM, 7)    \
    X(ADDR_CV, 3) X(ADDR_TMP, 3) X(ADDR_DIM, 7) X(ADDR_APPEND, 3) X(ADDR_PROP, 3) X(ADDR_AST, 1)                       \
    X(STORE, 3) X(STORE_DIM, 7) X(STORE_APPEND, 3) X(ASSIGN_DIM, 7) X(APPEND, 3)                                       \
    X(FPROP, 3) X(FPROPT, 1) X(FPROPQ, 3) X(SETPROP, 3) X(SETPROPD, 7) X(ISSETPROP, 3)                                 \
    X(CALL, 3) X(CALLM, 7) X(CALLS, 3) X(NEWOBJ, 1) X(CTOR, 3) X(CALLV, 7) X(PREP, 5)                                  \
    X(RET, 2) X(AST, 1) X(ASTQ, 1) X(ASTS, 0) X(ECHO, 2)                                                               \
    X(FE_RESET, 2) X(FE_NEXT, 6) X(FE_FREE, 0) X(FE_RESET_REF, 2) X(FE_NEXT_REF, 6) X(FE_UNREF, 1)                     \
    X(TRY, 0) X(TRY_END, 0) X(LEAVE, 0) X(THROW, 2) X(CLOSURE, 1) X(YIELD, 7) X(YIELDFROM, 3)                          \
    X(SILENCE, 1) X(UNSILENCE, 2) X(GLOBAL, 1) X(CONST, 1) X(CCONST, 1) X(SPROP, 1) X(INSTANCEOF, 3) X(CLONE, 3)       \
    X(MATCH_ERR, 2)

enum {
#define X(o, m) I_##o,
    OPS(X)
#undef X
    I__COUNT
};
static const uint8_t op_regs[] = {
#define X(o, m) m,
    OPS(X)
#undef X
};

#define TTAG 0x20000000
#define KTAG 0x40000000
#define NOREG (-1)

/* per-instruction data */
typedef struct PropSite { const char *name; uint32_t len; PPropCache pc; } PropSite;
typedef struct VSite {
    Value node;           /* the call / new / static call node (fallbacks) */
    const char *name;     /* method name */
    uint32_t len;
    uint32_t wmask;       /* arguments that are writable expressions (by-reference parameters need them as references) */
    PMethodCache mc;
    Value cref;           /* static call / new: the class (a name or an expression node) */
    PClass *cls;          /* the class when its name is fixed */
    bool forward;         /* self:: / parent:: / static:: (static calls forward the called class) */
    /* function calls */
    int kind;
    PClosure *ifn;
    PCallFn fn;
    /* method calls: the last interpreted method the site called, entered without its trampoline */
    const PMethodInfo *dm;
    IFunc *difn;
    /* static calls: class => the method named `name`; new: class => its constructor */
    PMethodCache smc;
    /* PREP: the last method found to take none of the writable arguments by reference */
    const PMethodInfo *noref;
    /* PREP of a call of a closure value: the function of the last closure found to take none by reference */
    const void *noref_fn;
    /* new: the constructor last entered directly (difn is its method) */
    PMethodFn ctor;
} VSite;
typedef struct KSite { Value node; Value val; PClass *scope; bool ok; } KSite;
typedef struct TryInfo { int body, fin, end, ncatch; Value *types; int *cvar, *cstart; } TryInfo;
enum { PK_METHOD = 1, PK_STATIC, PK_NEW, PK_CALLV, PK_FUNC };

typedef struct LoopC { int brk, cont, try_depth, iter, kind, cv; } LoopC;
enum { LK_LOOP, LK_FE, LK_FE_REF, LK_SWITCH };

typedef struct Comp {
    Ins *ins;
    int n, cap;
    Value cvmap;
    Value *names;
    int ncv, capcv;
    Value *consts;
    int nconst, capk;
    Value kmap;
    int tmp, maxtmp, iter, maxiter;
    LoopC loops[128];
    int nloops;
    int try_depth;
    int line;
    int *ns_in;          /* the patch list of the enclosing nullsafe chain, for the base of a fetch or call */
    bool yield_in_try;   /* a yield inside a try statement (its body runs in a nested vm_exec()) */
    int label_max;       /* the last instruction index a forward jump was patched to */
} Comp;

static int emit(Comp *c, int op, int a, int b, int cc, int d) {
    if (c->n == c->cap) {
        int nc = c->cap ? c->cap * 2 : 64;
        Ins *ni = phpn_alloc(sizeof(Ins) * (size_t)nc);
        if (c->n) memcpy(ni, c->ins, sizeof(Ins) * (size_t)c->n);
        c->ins = ni;
        c->cap = nc;
    }
    Ins *i = &c->ins[c->n];
    i->op = (uint16_t)op;
    i->n = 0;
    i->line = c->line;
    i->a = a;
    i->b = b;
    i->c = cc;
    i->d = d;
    i->p = NULL;
    return c->n++;
}
#define HERE(c) ((c)->n)
/* forward jumps wait in a list threaded through their `d` operand */
static int emit_j(Comp *c, int op, int b, int cc, int *list) {
    int i = emit(c, op, 0, b, cc, *list);
    *list = i;
    return i;
}
static void patch(Comp *c, int list, int target) {
    if (list >= 0 && target > c->label_max) c->label_max = target;
    while (list >= 0) {
        int nx = c->ins[list].d;
        c->ins[list].d = target;
        list = nx;
    }
}

static int tmp_n(Comp *c, int n) {
    int t = c->tmp;
    c->tmp += n;
    if (c->tmp > c->maxtmp) c->maxtmp = c->tmp;
    return TTAG | t;
}
static inline int tmp(Comp *c) { return tmp_n(c, 1); }
static inline bool is_cvreg(int r) { return r >= 0 && !(r & (TTAG | KTAG)); }
static inline bool is_kreg(int r) { return r >= 0 && (r & KTAG); }

static int cvi(Comp *c, Value name) {
    Value *hit = phpn_arr_lookup(c->cvmap.a, name);
    if (hit) return (int)hit->i;
    if (c->ncv == c->capcv) {
        int nc = c->capcv ? c->capcv * 2 : 16;
        Value *nn = phpn_alloc(sizeof(Value) * (size_t)nc);
        if (c->ncv) memcpy(nn, c->names, sizeof(Value) * (size_t)c->ncv);
        c->names = nn;
        c->capcv = nc;
    }
    c->names[c->ncv] = intern(name);
    phpn_arr_set(c->cvmap.a, name, phpn_int(c->ncv));
    return c->ncv++;
}

static int kreg(Comp *c, Value v) {
    Value key;
    char buf[48];
    switch (v.t) {
    case T_STRING: key = phpn_concat(phpn_str("s", 1), v); break;
    case T_INT: key = phpn_str(buf, (size_t)snprintf(buf, sizeof buf, "i%lld", (long long)v.i)); break;
    case T_FLOAT: { uint64_t bits; memcpy(&bits, &v.f, 8); key = phpn_str(buf, (size_t)snprintf(buf, sizeof buf, "f%llx", (unsigned long long)bits)); break; }
    case T_BOOL: key = phpn_str(v.i ? "b1" : "b0", 2); break;
    case T_NULL: key = phpn_str("n", 1); break;
    default: key = PHPN_NULL;
    }
    if (key.t == T_STRING) {
        Value *hit = phpn_arr_lookup(c->kmap.a, key);
        if (hit) return KTAG | (int)hit->i;
    }
    if (c->nconst == c->capk) {
        int nc = c->capk ? c->capk * 2 : 16;
        Value *nk = phpn_alloc(sizeof(Value) * (size_t)nc);
        if (c->nconst) memcpy(nk, c->consts, sizeof(Value) * (size_t)c->nconst);
        c->consts = nk;
        c->capk = nc;
    }
    c->consts[c->nconst] = v;
    if (key.t == T_STRING) phpn_arr_set(c->kmap.a, key, phpn_int(c->nconst));
    return KTAG | c->nconst++;
}
static inline Value kval(Comp *c, int r) { return c->consts[r & ~KTAG]; }
#define KNULL(c) kreg(c, PHPN_NULL)

static void *node_p(Value n) { return n.o; }
static inline Value p_node(void *p) { return phpn_obj_value((PObj *)p); }

static int cx(Comp *c, Value n, int dst);
static int cxq(Comp *c, Value n);
static void cjump(Comp *c, Value n, bool when, int *list);
static void cstore(Comp *c, Value t, int v, bool copy);
static void caddr(Comp *c, Value n, int dst, bool stable);
static void cs_list(Comp *c, Value stmts);

static int cx_ast(Comp *c, Value n, bool quiet) {
    int o = tmp(c);
    int i = emit(c, quiet ? I_ASTQ : I_AST, o, 0, 0, 0);
    c->ins[i].p = node_p(n);
    return o;
}
static void cx_into(Comp *c, Value n, int t) {
    int r = cx(c, n, t);
    if (r != t) emit(c, I_MOV, t, r, 0, 0);
}
static void emit_err(Comp *c, const char *msg) {
    int i = emit(c, I_ERR, 0, 0, 0, 0);
    c->ins[i].p = (void *)msg;
}

static PropSite *prop_site(Value name) {
    PropSite *s = phpn_alloc(sizeof(PropSite));
    s->name = cstr(name);
    s->len = name.len;
    return s;
}

/* expressions whose single instruction reads all its operands before it writes its result: an assignment to a
 * variable may target the variable directly */
static bool direct_dst(Value e) {
    switch (kind(e)) {
    case K_Binary: {
        int op = op_code(FLD(e, Binary, op));
        return op != OP_AND && op != OP_OR && op != OP_XOR && op != OP_COALESCE;
    }
    case K_Unary: case K_Cast: case K_Call: case K_MethodCall: case K_StaticCall: case K_CallValue: case K_Interp:
        return true;
    default:
        return false;
    }
}

static const int binop_ins[] = {
    [OP_ADD] = I_ADD, [OP_SUB] = I_SUB, [OP_MUL] = I_MUL, [OP_DIV] = I_DIV, [OP_MOD] = I_MOD, [OP_POW] = I_POW,
    [OP_BAND] = I_BAND, [OP_BOR] = I_BOR, [OP_BXOR] = I_BXOR, [OP_SHL] = I_SHL, [OP_SHR] = I_SHR, [OP_CONCAT] = I_CONCAT,
    [OP_EQ] = I_EQ, [OP_NE] = I_NE, [OP_ID] = I_ID, [OP_NID] = I_NID, [OP_LT] = I_LT, [OP_LE] = I_LE, [OP_GT] = I_GT,
    [OP_GE] = I_GE, [OP_CMP] = I_CMP,
};

/* constant folding: operators on literals that cannot warn or throw */
static bool fold_ok(int op, Value l, Value r) {
    bool num = (l.t == T_INT || l.t == T_FLOAT) && (r.t == T_INT || r.t == T_FLOAT);
    bool str = (l.t == T_STRING || l.t == T_INT) && (r.t == T_STRING || r.t == T_INT);
    switch (op) {
    case OP_ADD: case OP_SUB: case OP_MUL: case OP_LT: case OP_LE: case OP_GT: case OP_GE: case OP_CMP: return num;
    case OP_EQ: case OP_NE: case OP_ID: case OP_NID: return num || (l.t == T_STRING && r.t == T_STRING);
    case OP_BAND: case OP_BOR: case OP_BXOR: return l.t == T_INT && r.t == T_INT;
    case OP_SHL: case OP_SHR: return l.t == T_INT && r.t == T_INT && r.i >= 0 && r.i < 64;
    case OP_CONCAT: return str;
    }
    return false;
}

/* the parts of a chain a . b . c (left-associative) */
static int concat_parts(Value n, Value *parts, int max) {
    Value stack[64];
    int ns = 0, np = 0;
    Value cur = n;
    while (kind(cur) == K_Binary && op_code(FLD(cur, Binary, op)) == OP_CONCAT && ns < 63) {
        stack[ns++] = FLD(cur, Binary, right);
        cur = FLD(cur, Binary, left);
    }
    parts[np++] = cur;
    while (ns > 0 && np < max) parts[np++] = stack[--ns];
    return ns > 0 ? -1 : np;
}

static int cx_binary(Comp *c, Value n, int dst) {
    int op = op_code(FLD(n, Binary, op));
    Value le = FLD(n, Binary, left), re = FLD(n, Binary, right);
    switch (op) {
    case OP_AND: case OP_OR: {
        int o = tmp(c), L = -1, end = -1;
        cjump(c, le, op == OP_OR, &L);
        cjump(c, re, op == OP_OR, &L);
        emit(c, I_MOV, o, kreg(c, phpn_bool(op != OP_OR)), 0, 0);
        emit_j(c, I_JMP, 0, 0, &end);
        patch(c, L, HERE(c));
        emit(c, I_MOV, o, kreg(c, phpn_bool(op == OP_OR)), 0, 0);
        patch(c, end, HERE(c));
        return o;
    }
    case OP_XOR: return cx_ast(c, n, false);
    case OP_COALESCE: {
        int o = tmp(c), L = -1;
        int l = cxq(c, le);
        emit(c, I_MOV, o, l, 0, 0);
        emit_j(c, I_JNNULL, o, 0, &L);
        int r = cx(c, re, -1);
        emit(c, I_MOV, o, r, 0, 0);
        patch(c, L, HERE(c));
        return o;
    }
    case OP_CONCAT: {
        Value parts[64];
        int np = concat_parts(n, parts, 64);
        if (np > 2) {
            int b = tmp_n(c, np);
            for (int i = 0; i < np; i++) cx_into(c, parts[i], b + i);
            int o = dst >= 0 ? dst : tmp(c);
            int i = emit(c, I_CONCATN, o, b, 0, 0);
            c->ins[i].n = (uint16_t)np;
            return o;
        }
        break;
    }
    }
    int l = cx(c, le, -1);
    int r = cx(c, re, -1);
    if (is_kreg(l) && is_kreg(r) && fold_ok(op, kval(c, l), kval(c, r))) return kreg(c, arith(op, kval(c, l), kval(c, r)));
    int o = dst >= 0 ? dst : tmp(c);
    emit(c, binop_ins[op], o, l, r, 0);
    return o;
}

/* arguments of a call: in consecutive temporaries; the by-reference ones (known signature) as references */
static bool plain_args(Value args, int max) {
    if (count_of(args) > (uint32_t)max) return false;
    EACH(args, a) {
        if (flag(FLD(a, Arg, unpack)) || FLD(a, Arg, name).t == T_STRING || kind(FLD(a, Arg, value)) == K_DefaultArg) return false;
    }
    return true;
}
/* MOVS: the moves of consecutive arguments in one instruction (p: n pairs of registers, destination first) */
typedef struct MovPairs { int n, cap; int r[]; } MovPairs;

/* an argument into its slot: the instruction that computed it into a temporary writes the slot instead, and the moves
 * of variables and constants into consecutive slots become one MOVS */
static void arg_move(Comp *c, int slot, int r, int start, int *movs) {
    int last = c->n - 1;
    if ((r & TTAG) && last >= start && c->label_max < c->n && c->ins[last].a == r) {
        switch (c->ins[last].op) {
        case I_FPROP: case I_FPROPT: case I_FPROPQ: case I_FDIM: case I_FDIMK: case I_FDIMQ: case I_FDIML: case I_THIS:
        case I_QGET: case I_CAST:
            c->ins[last].a = slot;
            return;
        }
    }
    if (*movs >= 0 && *movs == last && c->label_max < c->n) {
        Ins *in = &c->ins[last];
        MovPairs *mp = in->p;
        if (in->op == I_MOV) {
            mp = phpn_alloc_atomic(sizeof(MovPairs) + sizeof(int) * 16);
            mp->n = 1;
            mp->cap = 8;
            mp->r[0] = in->a;
            mp->r[1] = in->b;
            in->op = I_MOVS;
            in->a = in->b = 0;
            in->p = mp;
        }
        if (mp->n == mp->cap) {
            MovPairs *nm = phpn_alloc_atomic(sizeof(MovPairs) + sizeof(int) * 4 * (size_t)mp->cap);
            memcpy(nm, mp, sizeof(MovPairs) + sizeof(int) * 2 * (size_t)mp->n);
            nm->cap = mp->cap * 2;
            mp = nm;
            in->p = mp;
        }
        mp->r[2 * mp->n] = slot;
        mp->r[2 * mp->n + 1] = r;
        mp->n++;
        in->n = (uint16_t)mp->n;
        return;
    }
    *movs = emit(c, I_MOV, slot, r, 0, 0);
}

static int c_args(Comp *c, Value args, const Sig *sig) {
    int argc = (int)count_of(args);
    int b = tmp_n(c, argc ? argc : 1);
    int i = 0, movs = -1;
    EACH(args, a) {
        Value e = FLD(a, Arg, value);
        if (sig && sig_byref(sig, i) && writable(e)) {
            caddr(c, e, b + i, true);
        } else {
            int start = HERE(c);
            int r = cx(c, e, b + i);
            if (r != b + i) arg_move(c, b + i, r, start, &movs);
        }
        i++;
    }
    return b;
}
static uint32_t writable_mask(Value args) {
    uint32_t m = 0;
    int i = 0;
    EACH(args, a) {
        if (writable(FLD(a, Arg, value))) m |= 1u << i;
        i++;
    }
    return m;
}

static CallSite *resolve_call_soft(Value n);

/* a call of a function not declared yet when the code is compiled (declared by a statement that runs before the
 * call: inside an if, in a function, by another eval()): resolved when it first runs (PREP, PK_FUNC), then called
 * like a resolved one; when the function takes a writable argument by reference, or is an intrinsic, or does not
 * exist, the call runs in the AST walker */
static int cx_call_late(Comp *c, Value n, int dst) {
    Value args = FLD(n, Call, args);
    VSite *s = phpn_alloc(sizeof(VSite));
    s->node = n;
    s->wmask = writable_mask(args);
    int o = dst >= 0 ? dst : tmp(c), after = -1;
    int i = emit_j(c, I_PREP, 0, 0, &after);
    c->ins[i].a = o;
    c->ins[i].n = PK_FUNC;
    c->ins[i].p = s;
    int b = c_args(c, args, NULL);
    c->line = line_of(n) ? line_of(n) : c->line;
    i = emit(c, I_CALL, o, b, 0, 0);
    c->ins[i].n = (uint16_t)count_of(args);
    c->ins[i].p = s;
    patch(c, after, HERE(c));
    return o;
}

static int cx_call(Comp *c, Value n, int dst) {
    Value args = FLD(n, Call, args);
    if (!plain_args(args, 250)) return cx_ast(c, n, false);
    CallSite *cs = resolve_call_soft(n);
    if (!cs && plain_args(args, 32)) return cx_call_late(c, n, dst);
    if (!cs || cs->kind == CS_INTRINSIC) return cx_ast(c, n, false);
    VSite *s = phpn_alloc(sizeof(VSite));
    s->node = n;
    s->kind = cs->kind;
    s->ifn = cs->ifn;
    s->fn = cs->fn;
    int b = c_args(c, args, &cs->sig);
    c->line = line_of(n) ? line_of(n) : c->line;
    int o = dst >= 0 ? dst : tmp(c);
    int i = emit(c, I_CALL, o, b, 0, 0);
    c->ins[i].n = (uint16_t)count_of(args);
    c->ins[i].p = s;
    return o;
}

/* $a?->b->c(): a nullsafe operator that meets null ends the whole chain (the fetches and calls built on it) */
static Value chain_base(Value e) {
    switch (kind(e)) {
    case K_PropFetch: return FLD(e, PropFetch, obj);
    case K_MethodCall: return FLD(e, MethodCall, obj);
    case K_Index: return FLD(e, Index, base);
    default: return PHPN_NULL;
    }
}
static bool inner_nullsafe(Value n) {
    for (Value b = chain_base(n); b.t == T_OBJECT; b = chain_base(b)) {
        if (kind(b) == K_PropFetch && flag(FLD(b, PropFetch, nullsafe))) return true;
        if (kind(b) == K_MethodCall && flag(FLD(b, MethodCall, nullsafe))) return true;
    }
    return false;
}
/* the start of a chain element: *top is set when this element ends the chain (it owns the jump list) */
static int *chain_begin(Comp *c, Value n, bool ns, int *local, bool *top) {
    int *L = c->ns_in;
    c->ns_in = NULL;
    *top = !L && (ns || inner_nullsafe(n));
    if (*top) {
        *local = -1;
        L = local;
    }
    return L;
}
static void chain_end(Comp *c, int o, int *local) {
    int end = -1;
    emit_j(c, I_JMP, 0, 0, &end);
    patch(c, *local, HERE(c));
    emit(c, I_MOV, o, KNULL(c), 0, 0);
    patch(c, end, HERE(c));
}

static int cx_mcall(Comp *c, Value n, int dst) {
    Value args = FLD(n, MethodCall, args), nm = FLD(n, MethodCall, name);
    if (nm.t != T_STRING || !plain_args(args, 32)) return cx_ast(c, n, false);
    bool ns = flag(FLD(n, MethodCall, nullsafe)), top;
    int local, after = -1;
    int *L = chain_begin(c, n, ns, &local, &top);
    c->ns_in = L;
    int ob = cx(c, FLD(n, MethodCall, obj), -1);
    c->ns_in = NULL;
    if (ns) emit_j(c, I_JNULL, ob, 0, L);
    VSite *s = phpn_alloc(sizeof(VSite));
    s->node = n;
    s->name = cstr(nm);
    s->len = nm.len;
    s->wmask = writable_mask(args);
    int o = dst >= 0 && !L ? dst : tmp(c);
    if (s->wmask) {
        int i = emit_j(c, I_PREP, 0, ob, &after);
        c->ins[i].a = o;
        c->ins[i].n = PK_METHOD;
        c->ins[i].p = s;
    }
    int b = c_args(c, args, NULL);
    c->line = line_of(n) ? line_of(n) : c->line;
    int i = emit(c, I_CALLM, o, b, ob, 0);
    c->ins[i].n = (uint16_t)count_of(args);
    c->ins[i].p = s;
    patch(c, after, HERE(c));
    if (top) chain_end(c, o, &local);
    return o;
}

static bool special_class(Value cref) {
    return cref.t == T_STRING && (seqi(cref, "self") || seqi(cref, "parent") || seqi(cref, "static"));
}

static int cx_scall(Comp *c, Value n, int dst) {
    Value args = FLD(n, StaticCall, args), nm = FLD(n, StaticCall, name);
    if (nm.t != T_STRING || !plain_args(args, 32) || is_closure_class(FLD(n, StaticCall, class))) return cx_ast(c, n, false);
    VSite *s = phpn_alloc(sizeof(VSite));
    s->node = n;
    s->name = cstr(nm);
    s->len = nm.len;
    s->cref = FLD(n, StaticCall, class);
    s->forward = special_class(s->cref);
    s->wmask = writable_mask(args);
    int o = dst >= 0 ? dst : tmp(c), after = -1;
    if (s->wmask) {
        int i = emit_j(c, I_PREP, 0, 0, &after);
        c->ins[i].a = o;
        c->ins[i].n = PK_STATIC;
        c->ins[i].p = s;
    }
    int b = c_args(c, args, NULL);
    c->line = line_of(n) ? line_of(n) : c->line;
    int i = emit(c, I_CALLS, o, b, 0, 0);
    c->ins[i].n = (uint16_t)count_of(args);
    c->ins[i].p = s;
    patch(c, after, HERE(c));
    return o;
}

static int cx_new(Comp *c, Value n) {
    Value args = FLD(n, New_, args);
    if (FLD(n, New_, anonClass).t == T_OBJECT || !plain_args(args, 32)) return cx_ast(c, n, false);
    VSite *s = phpn_alloc(sizeof(VSite));
    s->node = n;
    s->cref = FLD(n, New_, class);
    s->forward = special_class(s->cref);
    s->wmask = writable_mask(args);
    int o = tmp(c), after = -1;
    if (s->wmask) {
        int i = emit_j(c, I_PREP, 0, 0, &after);
        c->ins[i].a = o;
        c->ins[i].n = PK_NEW;
        c->ins[i].p = s;
    }
    c->line = line_of(n) ? line_of(n) : c->line;
    int i = emit(c, I_NEWOBJ, o, 0, 0, 0);
    c->ins[i].p = s;
    int b = c_args(c, args, NULL);
    i = emit(c, I_CTOR, o, b, 0, 0);
    c->ins[i].n = (uint16_t)count_of(args);
    c->ins[i].p = s;
    patch(c, after, HERE(c));
    return o;
}

static int cx_callv(Comp *c, Value n, int dst) {
    Value args = FLD(n, CallValue, args);
    if (!plain_args(args, 32)) return cx_ast(c, n, false);
    int cal = cx(c, FLD(n, CallValue, callee), -1);
    VSite *s = phpn_alloc(sizeof(VSite));
    s->node = n;
    s->wmask = writable_mask(args);
    int o = dst >= 0 ? dst : tmp(c), after = -1;
    if (s->wmask) {
        int i = emit_j(c, I_PREP, 0, cal, &after);
        c->ins[i].a = o;
        c->ins[i].n = PK_CALLV;
        c->ins[i].p = s;
    }
    int b = c_args(c, args, NULL);
    c->line = line_of(n) ? line_of(n) : c->line;
    int i = emit(c, I_CALLV, o, b, cal, 0);
    c->ins[i].n = (uint16_t)count_of(args);
    c->ins[i].p = s;
    patch(c, after, HERE(c));
    return o;
}

static int cx_prop(Comp *c, Value n, bool quiet) {
    Value nm = FLD(n, PropFetch, name);
    if (nm.t != T_STRING) return cx_ast(c, n, quiet);
    bool ns = flag(FLD(n, PropFetch, nullsafe)), top;
    Value obj = FLD(n, PropFetch, obj);
    if (!quiet && !ns && kind(obj) == K_Variable && FLD(obj, Variable, name).t == T_STRING && is_this(FLD(obj, Variable, name))) {
        /* $this->name: one instruction */
        c->ns_in = NULL;
        int o = tmp(c);
        int i = emit(c, I_FPROPT, o, 0, 0, 0);
        c->ins[i].p = prop_site(nm);
        return o;
    }
    int local;
    int *L = chain_begin(c, n, ns, &local, &top);
    c->ns_in = L;
    int ob = quiet ? cxq(c, FLD(n, PropFetch, obj)) : cx(c, FLD(n, PropFetch, obj), -1);
    c->ns_in = NULL;
    int o = tmp(c);
    if (ns) emit_j(c, I_JNULL, ob, 0, L);
    int i = emit(c, quiet ? I_FPROPQ : I_FPROP, o, ob, 0, 0);
    c->ins[i].p = prop_site(nm);
    if (top) chain_end(c, o, &local);
    return o;
}

/* a constant string key that PHP would not turn into an integer: its hash is computed once */
static bool plain_str_key(Value k) {
    if (k.t != T_STRING || k.len == 0) return false;
    int64_t iv;
    double dv;
    bool trailing;
    const char *s = k.s->data;
    if ((s[0] >= '0' && s[0] <= '9') || s[0] == '-') {
        (void)iv; (void)dv; (void)trailing;
        return false;
    }
    return true;
}

static int cx_index(Comp *c, Value n, bool quiet) {
    Value key = FLD(n, Index, key);
    if (key.t == T_NULL) return cx_ast(c, n, quiet);
    bool top;
    int local;
    int *L = chain_begin(c, n, false, &local, &top);
    c->ns_in = L;
    int b = quiet ? cxq(c, FLD(n, Index, base)) : cx(c, FLD(n, Index, base), -1);
    c->ns_in = NULL;
    int k = cx(c, key, -1);
    int o = tmp(c);
    if (!quiet && is_kreg(k) && plain_str_key(kval(c, k))) {
        int i = emit(c, I_FDIMK, o, b, k, 0);
        uint64_t *h = phpn_alloc_atomic(sizeof(uint64_t));
        *h = phpn_hash_str(kval(c, k).s->data, kval(c, k).len);
        c->ins[i].p = h;
    } else {
        emit(c, quiet ? I_FDIMQ : I_FDIM, o, b, k, 0);
    }
    if (top) chain_end(c, o, &local);
    return o;
}

static int cx_isset1(Comp *c, Value v, int o) {
    switch (kind(v)) {
    case K_Variable: {
        Value nm = FLD(v, Variable, name);
        if (is_this(nm)) return -1;
        emit(c, I_ISSETV, o, cvi(c, nm), 0, 0);
        return o;
    }
    case K_Index: {
        Value key = FLD(v, Index, key);
        if (key.t == T_NULL) return -1;
        int b = cxq(c, FLD(v, Index, base));
        int k = cx(c, key, -1);
        emit(c, I_ISSETDIM, o, b, k, 0);
        return o;
    }
    case K_PropFetch: {
        Value nm = FLD(v, PropFetch, name);
        if (nm.t != T_STRING) return -1;
        int ob = cxq(c, FLD(v, PropFetch, obj));
        int i = emit(c, I_ISSETPROP, o, ob, 0, 0);
        c->ins[i].p = prop_site(nm);
        return o;
    }
    }
    return -1;
}

static bool isset_ok(Value vars) {
    EACH(vars, v) {
        int k = kind(v);
        if (k == K_Variable && is_this(FLD(v, Variable, name))) return false;
        if (k == K_Index && FLD(v, Index, key).t == T_NULL) return false;
        if (k == K_PropFetch && FLD(v, PropFetch, name).t != T_STRING) return false;
        if (k != K_Variable && k != K_Index && k != K_PropFetch) return false;
    }
    return true;
}

static int cx_match(Comp *c, Value n) {
    int s = cx(c, FLD(n, Match_, subject), -1);
    if (!is_kreg(s) && !(s & TTAG)) {
        int t = tmp(c);
        emit(c, I_MOV, t, s, 0, 0);
        s = t;
    }
    int o = tmp(c), end = -1;
    Value def = PHPN_NULL;
    EACH(FLD(n, Match_, arms), arm) {
        Value conds = FLD(arm, MatchArm, conds);
        if (conds.t == T_NULL) { def = arm; continue; }
        int body = -1, next = -1;
        EACH(conds, cnd) {
            int k = cx(c, cnd, -1);
            emit_j(c, I_JID, s, k, &body);
        }
        emit_j(c, I_JMP, 0, 0, &next);
        patch(c, body, HERE(c));
        int v = cx(c, FLD(arm, MatchArm, body), -1);
        emit(c, I_MOV, o, v, 0, 0);
        emit_j(c, I_JMP, 0, 0, &end);
        patch(c, next, HERE(c));
    }
    if (def.t != T_NULL) {
        int v = cx(c, FLD(def, MatchArm, body), -1);
        emit(c, I_MOV, o, v, 0, 0);
    } else {
        emit(c, I_MATCH_ERR, 0, s, 0, 0);
    }
    patch(c, end, HERE(c));
    return o;
}

static int cast_type(Value type) {
    const char *t = cstr(type);
    return !strcmp(t, "int") ? T_INT : !strcmp(t, "float") ? T_FLOAT : !strcmp(t, "string") ? T_STRING
        : !strcmp(t, "bool") ? T_BOOL : !strcmp(t, "array") ? T_ARRAY : T_OBJECT;
}

static int cx_assign(Comp *c, Value n, int dst);
static int cx_incdec(Comp *c, Value n, bool discard);

static bool literal_default(Value d, Value *out);
/* an array literal of literals (nested ones too), built at compile time */
static bool const_array(Value n, Value *out, int depth) {
    Value items = FLD(n, ArrayLit, items);
    uint32_t cnt = count_of(items);
    if (depth > 8 || cnt > 256) return false;
    EACH(items, it) {
        if (it.t == T_NULL || flag(FLD(it, ArrayItem, unpack))) return false;
        Value ve = FLD(it, ArrayItem, value), k = FLD(it, ArrayItem, key), kv, v;
        if (kind(ve) != K_ArrayLit && !literal_default(ve, &v)) return false;
        if (k.t != T_NULL) {
            if (!literal_default(k, &kv)) return false;
            if (kv.t != T_STRING && !(kv.t == T_INT && kv.i > -(1ll << 40) && kv.i < (1ll << 40))) return false;
        }
    }
    Value arr = phpn_arr(cnt ? cnt : 1);
    EACH(items, it) {
        Value ve = FLD(it, ArrayItem, value), k = FLD(it, ArrayItem, key), v;
        if (kind(ve) == K_ArrayLit) {
            if (!const_array(ve, &v, depth + 1)) return false;
        } else {
            literal_default(ve, &v);
        }
        if (k.t == T_NULL) {
            phpn_lit_push(&arr, v);
        } else {
            Value kv;
            literal_default(k, &kv);
            phpn_lit_set(&arr, kv, v);
        }
    }
    *out = arr;
    return true;
}

static int cx(Comp *c, Value n, int dst) {
    int ln = line_of(n);
    if (ln) c->line = ln;
    int *nsl = c->ns_in;
    c->ns_in = NULL;
    switch (kind(n)) {
    case K_IntLit: return kreg(c, FLD(n, IntLit, value));
    case K_FloatLit: return kreg(c, FLD(n, FloatLit, value));
    case K_StrLit: return kreg(c, FLD(n, StrLit, value));
    case K_BoolLit: return kreg(c, phpn_bool(flag(FLD(n, BoolLit, value))));
    case K_NullLit: return KNULL(c);
    case K_Interp: {
        Value parts = FLD(n, Interp, parts);
        uint32_t np = count_of(parts);
        if (np == 0) return kreg(c, phpn_str("", 0));
        if (np > 60000) return cx_ast(c, n, false);
        int b = tmp_n(c, (int)np), i = 0;
        EACH(parts, p) cx_into(c, p, b + i++);
        int o = dst >= 0 ? dst : tmp(c);
        int k = emit(c, I_CONCATN, o, b, 0, 0);
        c->ins[k].n = (uint16_t)np;
        return o;
    }
    case K_Variable: {
        Value nm = FLD(n, Variable, name);
        if (nm.t != T_STRING) return cx_ast(c, n, false);
        if (is_this(nm)) {
            int o = tmp(c);
            emit(c, I_THIS, o, 0, 0, 0);
            return o;
        }
        return cvi(c, nm);
    }
    case K_Index: c->ns_in = nsl; return cx_index(c, n, false);
    case K_ArrayLit: {
        Value items = FLD(n, ArrayLit, items);
        EACH(items, it0) if (it0.t == T_NULL) return cx_ast(c, n, false);
        Value ca;
        if (const_array(n, &ca, 0)) {
            /* built once, shared by every evaluation: its reference count is pinned, a write separates a copy */
            Value slot;
            return kreg(c, phpn_const_arr(&slot, ca));
        }
        int o = tmp(c);
        int i = emit(c, I_NEWARR, o, 0, 0, 0);
        uint32_t cnt = count_of(items);
        c->ins[i].n = (uint16_t)(cnt ? (cnt < 60000 ? cnt : 60000) : 1);
        EACH(items, it) {
            Value v = FLD(it, ArrayItem, value);
            if (flag(FLD(it, ArrayItem, unpack))) {
                emit(c, I_ASPREAD, o, cx(c, v, -1), 0, 0);
                continue;
            }
            Value k = FLD(it, ArrayItem, key);
            if (k.t != T_NULL) {
                int kr = cx(c, k, -1);
                int vr = cx(c, v, -1);
                int j = emit(c, I_ASET, o, kr, vr, 0);
                c->ins[j].n = needs_copy(v);
            } else {
                int vr = cx(c, v, -1);
                int j = emit(c, I_APUSH, o, vr, 0, 0);
                c->ins[j].n = needs_copy(v);
            }
        }
        return o;
    }
    case K_Assign: return cx_assign(c, n, dst);
    case K_Binary: return cx_binary(c, n, dst);
    case K_Unary: {
        Value op = FLD(n, Unary, op);
        int v = cx(c, FLD(n, Unary, expr), -1);
        int ins;
        switch (op.s->data[0]) {
        case '!': ins = I_NOT; break;
        case '-': ins = I_NEG; break;
        case '+': ins = I_PLUS; break;
        case '~': ins = I_BNOT; break;
        default: return cx_ast(c, n, false);
        }
        if (is_kreg(v)) {
            Value k = kval(c, v);
            if (ins == I_NOT && (k.t == T_BOOL || k.t == T_INT || k.t == T_NULL)) return kreg(c, phpn_bool(!phpn_truthy(k)));
            if (ins == I_NEG && k.t == T_INT && k.i != INT64_MIN) return kreg(c, phpn_int(-k.i));
            if (ins == I_NEG && k.t == T_FLOAT) return kreg(c, phpn_float(-k.f));
        }
        int o = dst >= 0 ? dst : tmp(c);
        emit(c, ins, o, v, 0, 0);
        return o;
    }
    case K_Cast: {
        int v = cx(c, FLD(n, Cast, expr), -1);
        int o = dst >= 0 ? dst : tmp(c);
        int i = emit(c, I_CAST, o, v, 0, 0);
        c->ins[i].n = (uint16_t)cast_type(FLD(n, Cast, type));
        return o;
    }
    case K_IncDec: return cx_incdec(c, n, false);
    case K_Ternary: {
        Value then = FLD(n, Ternary, then);
        int o = tmp(c);
        if (then.t == T_NULL) {
            int l = cx(c, FLD(n, Ternary, cond), -1), L = -1;
            emit(c, I_MOV, o, l, 0, 0);
            emit_j(c, I_JMPNZ, o, 0, &L);
            int r = cx(c, FLD(n, Ternary, else), -1);
            emit(c, I_MOV, o, r, 0, 0);
            patch(c, L, HERE(c));
            return o;
        }
        int Lf = -1, end = -1;
        cjump(c, FLD(n, Ternary, cond), false, &Lf);
        int t = cx(c, then, -1);
        emit(c, I_MOV, o, t, 0, 0);
        emit_j(c, I_JMP, 0, 0, &end);
        patch(c, Lf, HERE(c));
        int e = cx(c, FLD(n, Ternary, else), -1);
        emit(c, I_MOV, o, e, 0, 0);
        patch(c, end, HERE(c));
        return o;
    }
    case K_Call: return cx_call(c, n, dst);
    case K_CallValue: return cx_callv(c, n, dst);
    case K_ConstFetch: {
        Value nm = FLD(n, ConstFetch, name);
        const char *s = nm.t == T_STRING ? cstr(nm) : "";
        if (s[0] == '\\') s++;
        if (!strcasecmp(s, "true")) return kreg(c, phpn_bool(true));
        if (!strcasecmp(s, "false")) return kreg(c, phpn_bool(false));
        if (!strcasecmp(s, "null")) return KNULL(c);
        int o = tmp(c);
        int i = emit(c, I_CONST, o, 0, 0, 0);
        KSite *k = phpn_alloc(sizeof(KSite));
        k->node = n;
        c->ins[i].p = k;
        return o;
    }
    case K_Isset_: {
        Value vars = FLD(n, Isset_, vars);
        if (!isset_ok(vars) || count_of(vars) == 0) return cx_ast(c, n, false);
        int o = tmp(c), end = -1;
        uint32_t k = 0, nv = count_of(vars);
        EACH(vars, v) {
            cx_isset1(c, v, o);
            if (++k < nv) emit_j(c, I_JMPZ, o, 0, &end);
        }
        patch(c, end, HERE(c));
        return o;
    }
    case K_Empty_: {
        int v = cxq(c, FLD(n, Empty_, expr));
        int o = tmp(c);
        emit(c, I_NOT, o, v, 0, 0);
        return o;
    }
    case K_Print_: {
        emit(c, I_ECHO, 0, cx(c, FLD(n, Print_, expr), -1), 0, 0);
        return kreg(c, phpn_int(1));
    }
    case K_Closure: {
        int o = tmp(c);
        int i = emit(c, I_CLOSURE, o, 0, 0, 0);
        c->ins[i].p = node_p(n);
        return o;
    }
    case K_Match_: return cx_match(c, n);
    case K_New_: return cx_new(c, n);
    case K_PropFetch: c->ns_in = nsl; return cx_prop(c, n, false);
    case K_MethodCall: c->ns_in = nsl; return cx_mcall(c, n, dst);
    case K_StaticCall: return cx_scall(c, n, dst);
    case K_StaticPropFetch: {
        int o = tmp(c);
        int i = emit(c, I_SPROP, o, 0, 0, 0);
        c->ins[i].p = node_p(n);
        return o;
    }
    case K_ClassConstFetch: {
        int o = tmp(c);
        int i = emit(c, I_CCONST, o, 0, 0, 0);
        KSite *k = phpn_alloc(sizeof(KSite));
        k->node = n;
        c->ins[i].p = k;
        return o;
    }
    case K_Instanceof_: {
        int v = cx(c, FLD(n, Instanceof_, expr), -1);
        int o = tmp(c);
        int i = emit(c, I_INSTANCEOF, o, v, 0, 0);
        c->ins[i].p = node_p(n);
        return o;
    }
    case K_Clone_: {
        if (FLD(n, Clone_, with).t != T_NULL) return cx_ast(c, n, false); /* clone($o, [...]): AST path handles scope */
        int v = cx(c, FLD(n, Clone_, expr), -1);
        int o = tmp(c);
        emit(c, I_CLONE, o, v, 0, 0);
        return o;
    }
    case K_Silence: {
        int s = tmp(c);
        emit(c, I_SILENCE, s, 0, 0, 0);
        int v = cx(c, FLD(n, Silence, expr), -1);
        int o = tmp(c);
        emit(c, I_MOV, o, v, 0, 0);
        emit(c, I_UNSILENCE, 0, s, 0, 0);
        return o;
    }
    case K_Throw_: {
        int v = cx(c, FLD(n, Throw_, expr), -1);
        c->line = ln ? ln : c->line;
        emit(c, I_THROW, 0, v, 0, 0);
        return KNULL(c);
    }
    case K_Yield_: {
        Value ve = FLD(n, Yield_, value), ke = FLD(n, Yield_, key);
        int v = ve.t == T_NULL ? KNULL(c) : cx(c, ve, -1);
        int k = ke.t == T_NULL ? NOREG : cx(c, ke, -1);
        int o = tmp(c);
        if (c->try_depth) c->yield_in_try = true;
        int i = emit(c, I_YIELD, o, k, v, 0);
        c->ins[i].n = ve.t != T_NULL && needs_copy(ve);
        return o;
    }
    case K_YieldFrom: {
        int v = cx(c, FLD(n, YieldFrom, expr), -1);
        int o = tmp(c);
        emit(c, I_YIELDFROM, o, v, 0, 0);
        return o;
    }
    default:
        return cx_ast(c, n, false);
    }
}

/* an expression read without "undefined" warnings (isset, ??, empty) */
static int cxq(Comp *c, Value n) {
    int *nsl = c->ns_in;
    c->ns_in = NULL;
    switch (kind(n)) {
    case K_Variable: {
        Value nm = FLD(n, Variable, name);
        if (nm.t != T_STRING || is_this(nm)) return cx_ast(c, n, true);
        int o = tmp(c);
        emit(c, I_QGET, o, cvi(c, nm), 0, 0);
        return o;
    }
    case K_Index: c->ns_in = nsl; return cx_index(c, n, true);
    case K_PropFetch: c->ns_in = nsl; return cx_prop(c, n, true);
    case K_VarVar: case K_StaticPropFetch: return cx_ast(c, n, true);
    default: c->ns_in = nsl; return cx(c, n, -1);
    }
}

/* jumps (added to *list) when the condition's truth equals `when` */
static void cjump(Comp *c, Value n, bool when, int *list) {
    int k = kind(n);
    if (k == K_Unary && FLD(n, Unary, op).s->data[0] == '!') {
        cjump(c, FLD(n, Unary, expr), !when, list);
        return;
    }
    if (k == K_Binary) {
        int op = op_code(FLD(n, Binary, op));
        Value le = FLD(n, Binary, left), re = FLD(n, Binary, right);
        if (op == OP_AND || op == OP_OR) {
            bool is_and = op == OP_AND;
            if (when != is_and) { /* AND jumping on false, OR jumping on true: either side decides */
                cjump(c, le, when, list);
                cjump(c, re, when, list);
            } else {
                int skip = -1;
                cjump(c, le, !when, &skip);
                cjump(c, re, when, list);
                patch(c, skip, HERE(c));
            }
            return;
        }
        int jt = -1, jf = -1;
        switch (op) {
        case OP_LT: jt = I_JLT; jf = I_JNLT; break;
        case OP_LE: jt = I_JLE; jf = I_JNLE; break;
        case OP_GT: jt = I_JGT; jf = I_JNGT; break;
        case OP_GE: jt = I_JGE; jf = I_JNGE; break;
        case OP_EQ: jt = I_JEQ; jf = I_JNEQ; break;
        case OP_NE: jt = I_JNEQ; jf = I_JEQ; break;
        case OP_ID: jt = I_JID; jf = I_JNID; break;
        case OP_NID: jt = I_JNID; jf = I_JID; break;
        }
        if (jt >= 0) {
            int l = cx(c, le, -1);
            int r = cx(c, re, -1);
            emit_j(c, when ? jt : jf, l, r, list);
            return;
        }
    }
    if (k == K_BoolLit) {
        if (flag(FLD(n, BoolLit, value)) == when) emit_j(c, I_JMP, 0, 0, list);
        return;
    }
    int v = cx(c, n, -1);
    emit_j(c, when ? I_JMPNZ : I_JMPZ, v, 0, list);
}

/* the address of a writable expression (lval()): a T_REF in register dst */
static void caddr(Comp *c, Value n, int dst, bool stable) {
    switch (kind(n)) {
    case K_Variable: {
        Value nm = FLD(n, Variable, name);
        if (nm.t != T_STRING) break;
        if (is_this(nm)) {
            int t = tmp(c);
            emit(c, I_THIS, t, 0, 0, 0);
            emit(c, I_ADDR_TMP, dst, t, 0, 0);
            return;
        }
        int i = emit(c, I_ADDR_CV, dst, cvi(c, nm), 0, 0);
        c->ins[i].n = stable;
        return;
    }
    case K_Index: {
        Value key = FLD(n, Index, key);
        if (key.t == T_NULL) {
            int b = tmp(c);
            caddr(c, FLD(n, Index, base), b, false);
            emit(c, I_ADDR_APPEND, dst, b, 0, 0);
            return;
        }
        int k = cx(c, key, -1);
        int b = tmp(c);
        caddr(c, FLD(n, Index, base), b, false);
        emit(c, I_ADDR_DIM, dst, b, k, 0);
        return;
    }
    case K_PropFetch: {
        if (flag(FLD(n, PropFetch, nullsafe))) {
            emit_err(c, "Can't use nullsafe operator in write context");
            return;
        }
        Value nm = FLD(n, PropFetch, name);
        if (nm.t != T_STRING) break;
        int ob = cx(c, FLD(n, PropFetch, obj), -1);
        int i = emit(c, I_ADDR_PROP, dst, ob, 0, 0);
        c->ins[i].p = prop_site(nm);
        return;
    }
    case K_StaticPropFetch: case K_VarVar: break;
    default: {
        int v = cx(c, n, -1);
        emit(c, I_ADDR_TMP, dst, v, 0, 0);
        return;
    }
    }
    int i = emit(c, I_ADDR_AST, dst, 0, 0, 0);
    c->ins[i].p = node_p(n);
}

static void cdestructure(Comp *c, Value t, int v) {
    int64_t idx = 0;
    EACH(FLD(t, ArrayLit, items), it) {
        if (it.t == T_NULL) { idx++; continue; }
        Value k = FLD(it, ArrayItem, key);
        int kr = k.t != T_NULL ? cx(c, k, -1) : kreg(c, phpn_int(idx));
        idx++;
        int e = tmp(c);
        emit(c, I_FDIML, e, v, kr, 0);
        cstore(c, FLD(it, ArrayItem, value), e, true);
    }
}

/* assign_to(): stores register v into a writable expression */
static void cstore(Comp *c, Value t, int v, bool copy) {
    int i;
    switch (kind(t)) {
    case K_Variable: {
        Value nm = FLD(t, Variable, name);
        if (nm.t != T_STRING) break;
        if (is_this(nm)) {
            emit_err(c, "Cannot re-assign $this");
            return;
        }
        i = emit(c, I_ASSIGN, cvi(c, nm), v, 0, 0);
        c->ins[i].n = copy;
        return;
    }
    case K_Index: {
        Value key = FLD(t, Index, key), base = FLD(t, Index, base);
        if (kind(base) == K_Variable && FLD(base, Variable, name).t == T_STRING && !is_this(FLD(base, Variable, name))) {
            int cv = cvi(c, FLD(base, Variable, name));
            if (key.t == T_NULL) i = emit(c, I_APPEND, cv, v, 0, 0);
            else i = emit(c, I_ASSIGN_DIM, cv, cx(c, key, -1), v, 0);
            c->ins[i].n = copy;
            return;
        }
        int k = key.t == T_NULL ? NOREG : cx(c, key, -1);
        int a = tmp(c);
        caddr(c, base, a, false);
        if (key.t == T_NULL) i = emit(c, I_STORE_APPEND, a, v, 0, 0);
        else i = emit(c, I_STORE_DIM, a, k, v, 0);
        c->ins[i].n = copy;
        return;
    }
    case K_PropFetch: {
        if (flag(FLD(t, PropFetch, nullsafe))) {
            emit_err(c, "Can't use nullsafe operator in write context");
            return;
        }
        int ob = cx(c, FLD(t, PropFetch, obj), -1);
        Value nm = FLD(t, PropFetch, name);
        if (nm.t == T_STRING) {
            i = emit(c, I_SETPROP, ob, v, 0, 0);
            c->ins[i].p = prop_site(nm);
        } else {
            i = emit(c, I_SETPROPD, ob, cx(c, nm, -1), v, 0);
        }
        c->ins[i].n = copy;
        return;
    }
    case K_StaticPropFetch: case K_VarVar: {
        int a = tmp(c);
        i = emit(c, I_ADDR_AST, a, 0, 0, 0);
        c->ins[i].p = node_p(t);
        i = emit(c, I_STORE, a, v, 0, 0);
        c->ins[i].n = copy;
        return;
    }
    case K_ArrayLit: {
        if (v >= 0 && !(v & TTAG)) { /* a variable that the destructuring may change */
            int tv = tmp(c);
            emit(c, I_MOV, tv, v, 0, 0);
            v = tv;
        }
        cdestructure(c, t, v);
        return;
    }
    }
    emit_err(c, "Assignments can only happen to writable values");
}

static int cx_assign(Comp *c, Value n, int dst) {
    (void)dst;
    Value t = FLD(n, Assign, target), opv = FLD(n, Assign, op), ve = FLD(n, Assign, value);
    int tk = kind(t);
    bool tvar = tk == K_Variable && FLD(t, Variable, name).t == T_STRING && !is_this(FLD(t, Variable, name));
    if (opv.t == T_NULL) {
        if (tvar) {
            int cv = cvi(c, FLD(t, Variable, name));
            int r = cx(c, ve, direct_dst(ve) ? cv : -1);
            if (r != cv) {
                int i = emit(c, I_ASSIGN, cv, r, 0, 0);
                c->ins[i].n = needs_copy(ve);
            }
            return cv;
        }
        if (tk == K_Variable || !(tk == K_Index || tk == K_PropFetch || tk == K_StaticPropFetch || tk == K_VarVar || tk == K_ArrayLit))
            return cx_ast(c, n, false);
        if (tk == K_PropFetch && flag(FLD(t, PropFetch, nullsafe))) return cx_ast(c, n, false);
        if (tk == K_ArrayLit && list_has_ref(t)) return cx_ast(c, n, false);
        int v = cx(c, ve, -1);
        if (tk == K_ArrayLit) {
            cstore(c, t, v, false);
            return v;
        }
        if (is_cvreg(v)) { /* the value of the assignment is the value stored, not the variable later */
            int tv = tmp(c);
            emit(c, I_MOV, tv, v, 0, 0);
            v = tv;
        }
        cstore(c, t, v, needs_copy(ve));
        return v;
    }
    if (seq(opv, "??")) {
        if (!(tvar || tk == K_Index || tk == K_PropFetch)) return cx_ast(c, n, false);
        int o = tmp(c), L = -1;
        int cur = cxq(c, t);
        emit(c, I_MOV, o, cur, 0, 0);
        emit_j(c, I_JNNULL, o, 0, &L);
        int v = cx(c, ve, -1);
        emit(c, I_MOV, o, v, 0, 0);
        cstore(c, t, o, needs_copy(ve));
        patch(c, L, HERE(c));
        return o;
    }
    int op = op_code(opv);
    if (op >= (int)(sizeof binop_ins / sizeof binop_ins[0]) || op == OP_CMP || op >= OP_EQ) return cx_ast(c, n, false);
    if (tvar) {
        int cv = cvi(c, FLD(t, Variable, name));
        if (op == OP_CONCAT) {
            Value parts[64];
            int np = kind(ve) == K_Binary ? concat_parts(ve, parts, 64) : 1;
            if (kind(ve) == K_Interp && count_of(FLD(ve, Interp, parts)) <= 64) {
                np = 0;
                EACH(FLD(ve, Interp, parts), p) parts[np++] = p;
            }
            if (np > 1) {
                int b = tmp_n(c, np);
                for (int i = 0; i < np; i++) cx_into(c, parts[i], b + i);
                int i = emit(c, I_CONCAT_ASSIGN_N, cv, b, 0, 0);
                c->ins[i].n = (uint16_t)np;
                return cv;
            }
        }
        int r = cx(c, ve, -1);
        int i = emit(c, I_ASSIGNOP, cv, r, 0, 0);
        c->ins[i].n = (uint16_t)op;
        return cv;
    }
    if (tk == K_PropFetch && FLD(t, PropFetch, name).t == T_STRING && !flag(FLD(t, PropFetch, nullsafe))) {
        int ob = cx(c, FLD(t, PropFetch, obj), -1);
        PropSite *ps = prop_site(FLD(t, PropFetch, name));
        int cur = tmp(c);
        int i = emit(c, I_FPROP, cur, ob, 0, 0);
        c->ins[i].p = ps;
        int r = cx(c, ve, -1);
        int res = tmp(c);
        emit(c, binop_ins[op], res, cur, r, 0);
        i = emit(c, I_SETPROP, ob, res, 0, 0);
        c->ins[i].p = ps;
        return res;
    }
    if (tk == K_Index && FLD(t, Index, key).t != T_NULL) {
        Value base = FLD(t, Index, base);
        if (kind(base) == K_Variable && FLD(base, Variable, name).t == T_STRING && !is_this(FLD(base, Variable, name))) {
            int cv = cvi(c, FLD(base, Variable, name));
            int k = cx(c, FLD(t, Index, key), -1);
            int r = cx(c, ve, -1);
            int o = tmp(c);
            int i = emit(c, I_DIMOP, o, cv, k, r);
            c->ins[i].n = (uint16_t)op;
            return o;
        }
    }
    return cx_ast(c, n, false);
}

static int cx_incdec(Comp *c, Value n, bool discard) {
    Value t = FLD(n, IncDec, target);
    bool inc = flag(FLD(n, IncDec, inc)), prefix = flag(FLD(n, IncDec, prefix));
    int k = kind(t);
    if (k == K_Variable && FLD(t, Variable, name).t == T_STRING && !is_this(FLD(t, Variable, name))) {
        int cv = cvi(c, FLD(t, Variable, name));
        if (prefix || discard) {
            emit(c, inc ? I_PREINC : I_PREDEC, cv, 0, 0, 0);
            return cv;
        }
        int o = tmp(c);
        emit(c, inc ? I_POSTINC : I_POSTDEC, o, cv, 0, 0);
        return o;
    }
    int flags = (inc ? 1 : 0) | (prefix ? 2 : 0);
    if (k == K_PropFetch && FLD(t, PropFetch, name).t == T_STRING && !flag(FLD(t, PropFetch, nullsafe))) {
        int ob = cx(c, FLD(t, PropFetch, obj), -1);
        int o = discard ? NOREG : tmp(c);
        int i = emit(c, I_INCPROP, o, ob, 0, 0);
        c->ins[i].n = (uint16_t)flags;
        c->ins[i].p = prop_site(FLD(t, PropFetch, name));
        return o == NOREG ? KNULL(c) : o;
    }
    if (k == K_Index || k == K_StaticPropFetch || k == K_VarVar) {
        int a = tmp(c);
        caddr(c, t, a, false);
        int o = discard ? NOREG : tmp(c);
        int i = emit(c, I_INCADDR, o, a, 0, 0);
        c->ins[i].n = (uint16_t)flags;
        return o == NOREG ? KNULL(c) : o;
    }
    return cx_ast(c, n, false);
}

/* ---- statements ---- */

static void c_free_loops(Comp *c, int from) {
    for (int j = c->nloops - 1; j >= from; j--) {
        LoopC *l = &c->loops[j];
        if (l->kind == LK_FE_REF) emit(c, I_FE_UNREF, l->cv, 0, 0, 0);
        if (l->kind == LK_FE || l->kind == LK_FE_REF) emit(c, I_FE_FREE, l->iter, 0, 0, 0);
    }
}

static void c_breakcont(Comp *c, Value s, bool brk) {
    int lv = (int)(brk ? FLD(s, Break_, levels) : FLD(s, Continue_, levels)).i;
    if (lv < 1) lv = 1;
    if (lv > c->nloops) {
        emit_err(c, brk ? "'break' not in the 'loop' or 'switch' context" : "'continue' not in the 'loop' or 'switch' context");
        return;
    }
    LoopC *l = &c->loops[c->nloops - lv];
    c_free_loops(c, c->nloops - lv + 1);
    int *list = brk ? &l->brk : &l->cont;
    if (l->try_depth < c->try_depth) {
        int i = emit_j(c, I_LEAVE, 0, 0, list);
        c->ins[i].n = (uint16_t)(c->try_depth - l->try_depth);
    } else {
        emit_j(c, I_JMP, 0, 0, list);
    }
}

static LoopC *push_loop(Comp *c, int kind) {
    if (c->nloops >= 128) err(&cls_Error, "eval(): loops nested too deeply");
    LoopC *l = &c->loops[c->nloops++];
    l->brk = l->cont = -1;
    l->try_depth = c->try_depth;
    l->kind = kind;
    l->iter = -1;
    l->cv = -1;
    return l;
}

static void c_foreach(Comp *c, Value s) {
    Value subj = FLD(s, Foreach_, subject), kv = FLD(s, Foreach_, keyVar), vv = FLD(s, Foreach_, valueVar);
    Value body = FLD(s, Foreach_, body);
    bool kvar = kind(kv) == K_Variable && FLD(kv, Variable, name).t == T_STRING && !is_this(FLD(kv, Variable, name));
    bool vvar = kind(vv) == K_Variable && FLD(vv, Variable, name).t == T_STRING && !is_this(FLD(vv, Variable, name));
    int it = c->iter++;
    if (c->iter > c->maxiter) c->maxiter = c->iter;
    int end = -1;
    if (flag(FLD(s, Foreach_, byRef))) {
        int a = tmp(c);
        caddr(c, subj, a, true);
        emit_j(c, I_FE_RESET_REF, a, 0, &end);
        c->ins[c->n - 1].a = it;
        int next = HERE(c);
        int kd = kv.t == T_NULL ? NOREG : kvar ? cvi(c, FLD(kv, Variable, name)) : tmp(c);
        int vcv = cvi(c, FLD(vv, Variable, name));
        int i = emit_j(c, I_FE_NEXT_REF, kd, vcv, &end);
        c->ins[i].a = it;
        if (kv.t != T_NULL && !kvar) cstore(c, kv, kd, false);
        LoopC *l = push_loop(c, LK_FE_REF);
        l->iter = it;
        l->cv = vcv;
        cs_list(c, body);
        l = &c->loops[c->nloops - 1];
        patch(c, l->cont, next);
        emit(c, I_JMP, 0, 0, 0, next);
        patch(c, l->brk, HERE(c));
        c->nloops--;
        patch(c, end, HERE(c));
        emit(c, I_FE_UNREF, vcv, 0, 0, 0);
        emit(c, I_FE_FREE, it, 0, 0, 0);
        c->iter--;
        return;
    }
    int sv = cx(c, subj, -1);
    emit(c, I_FE_RESET, it, sv, 0, 0);
    int next = HERE(c);
    int kd = kv.t == T_NULL ? NOREG : kvar ? cvi(c, FLD(kv, Variable, name)) : tmp(c);
    int vd = vvar ? cvi(c, FLD(vv, Variable, name)) : tmp(c);
    int i = emit_j(c, I_FE_NEXT, kd, vd, &end);
    c->ins[i].a = it;
    if (kv.t != T_NULL && !kvar) cstore(c, kv, kd, false);
    if (!vvar) cstore(c, vv, vd, false);
    LoopC *l = push_loop(c, LK_FE);
    l->iter = it;
    cs_list(c, body);
    l = &c->loops[c->nloops - 1];
    patch(c, l->cont, next);
    emit(c, I_JMP, 0, 0, 0, next);
    patch(c, l->brk, HERE(c));
    c->nloops--;
    patch(c, end, HERE(c));
    emit(c, I_FE_FREE, it, 0, 0, 0);
    c->iter--;
}

static void c_switch(Comp *c, Value s) {
    int sv = cx(c, FLD(s, Switch_, subject), -1);
    if (!is_kreg(sv)) {
        int t = tmp(c);
        emit(c, I_MOV, t, sv, 0, 0);
        sv = t;
    }
    Value cases = FLD(s, Switch_, cases);
    uint32_t nc = count_of(cases);
    int *lists = phpn_alloc(sizeof(int) * (nc + 1));
    int def = -1, k = 0;
    EACH(cases, cs0) {
        lists[k] = -1;
        Value cond = FLD(cs0, SwitchCase, cond);
        if (cond.t == T_NULL) {
            if (def < 0) def = k;
        } else {
            int r = cx(c, cond, -1);
            emit_j(c, I_JEQ, sv, r, &lists[k]);
        }
        k++;
    }
    LoopC *l = push_loop(c, LK_SWITCH);
    if (def >= 0) emit_j(c, I_JMP, 0, 0, &lists[def]);
    else emit_j(c, I_JMP, 0, 0, &l->brk);
    k = 0;
    EACH(cases, cs1) {
        patch(c, lists[k], HERE(c));
        cs_list(c, FLD(cs1, SwitchCase, body));
        k++;
    }
    l = &c->loops[c->nloops - 1];
    patch(c, l->brk, HERE(c));
    patch(c, l->cont, HERE(c));
    c->nloops--;
}

static void c_try(Comp *c, Value s) {
    Value catches = FLD(s, Try_, catches), fin = FLD(s, Try_, finally);
    TryInfo *ti = phpn_alloc(sizeof(TryInfo));
    uint32_t nc = count_of(catches);
    ti->ncatch = (int)nc;
    ti->types = phpn_alloc(sizeof(Value) * (nc + 1));
    ti->cvar = phpn_alloc(sizeof(int) * (nc + 1));
    ti->cstart = phpn_alloc(sizeof(int) * (nc + 1));
    int i = emit(c, I_TRY, 0, 0, 0, 0);
    c->ins[i].p = ti;
    c->try_depth++;
    ti->body = HERE(c);
    cs_list(c, FLD(s, Try_, body));
    emit(c, I_TRY_END, 0, 0, 0, 0);
    int k = 0;
    EACH(catches, cc) {
        ti->types[k] = FLD(cc, CatchClause, types);
        Value var = FLD(cc, CatchClause, var);
        ti->cvar[k] = var.t == T_STRING ? cvi(c, var) : -1;
        ti->cstart[k] = HERE(c);
        cs_list(c, FLD(cc, CatchClause, body));
        emit(c, I_TRY_END, 0, 0, 0, 0);
        k++;
    }
    ti->fin = -1;
    if (fin.t != T_NULL) {
        ti->fin = HERE(c);
        cs_list(c, fin);
        emit(c, I_TRY_END, 0, 0, 0, 0);
    }
    c->try_depth--;
    ti->end = HERE(c);
}

static void cs(Comp *c, Value s) {
    int ln = line_of(s);
    if (ln) c->line = ln;
    int saved = c->tmp;
    switch (kind(s)) {
    case K_ExprStmt: {
        Value e = FLD(s, ExprStmt, expr);
        if (kind(e) == K_IncDec) cx_incdec(c, e, true);
        else cx(c, e, -1);
        break;
    }
    case K_Echo_: EACH(FLD(s, Echo_, exprs), e) emit(c, I_ECHO, 0, cx(c, e, -1), 0, 0); break;
    case K_InlineHtml: emit(c, I_ECHO, 0, kreg(c, FLD(s, InlineHtml, text)), 0, 0); break;
    case K_Block: cs_list(c, FLD(s, Block, stmts)); break;
    case K_Nop: break;
    case K_If_: {
        int end = -1, next = -1;
        cjump(c, FLD(s, If_, cond), false, &next);
        cs_list(c, FLD(s, If_, then));
        Value eifs = FLD(s, If_, elseifs), els = FLD(s, If_, else);
        if (count_of(eifs) || count_of(els)) emit_j(c, I_JMP, 0, 0, &end);
        patch(c, next, HERE(c));
        EACH(eifs, ei) {
            next = -1;
            cjump(c, item(ei, 0), false, &next);
            cs_list(c, item(ei, 1));
            emit_j(c, I_JMP, 0, 0, &end);
            patch(c, next, HERE(c));
        }
        cs_list(c, els);
        patch(c, end, HERE(c));
        break;
    }
    case K_While_: {
        int cond = -1;
        emit_j(c, I_JMP, 0, 0, &cond);
        int top = HERE(c);
        push_loop(c, LK_LOOP);
        cs_list(c, FLD(s, While_, body));
        LoopC *l = &c->loops[c->nloops - 1];
        patch(c, l->cont, HERE(c));
        patch(c, cond, HERE(c));
        int back = -1;
        c->line = ln ? ln : c->line;
        cjump(c, FLD(s, While_, cond), true, &back);
        patch(c, back, top);
        patch(c, l->brk, HERE(c));
        c->nloops--;
        break;
    }
    case K_DoWhile: {
        int top = HERE(c);
        push_loop(c, LK_LOOP);
        cs_list(c, FLD(s, DoWhile, body));
        LoopC *l = &c->loops[c->nloops - 1];
        patch(c, l->cont, HERE(c));
        int back = -1;
        cjump(c, FLD(s, DoWhile, cond), true, &back);
        patch(c, back, top);
        patch(c, l->brk, HERE(c));
        c->nloops--;
        break;
    }
    case K_For_: {
        EACH(FLD(s, For_, init), e) {
            int sv = c->tmp;
            if (kind(e) == K_IncDec) cx_incdec(c, e, true);
            else cx(c, e, -1);
            c->tmp = sv;
        }
        int cond = -1;
        emit_j(c, I_JMP, 0, 0, &cond);
        int top = HERE(c);
        push_loop(c, LK_LOOP);
        cs_list(c, FLD(s, For_, body));
        LoopC *l = &c->loops[c->nloops - 1];
        patch(c, l->cont, HERE(c));
        EACH(FLD(s, For_, step), st) {
            int sv = c->tmp;
            if (kind(st) == K_IncDec) cx_incdec(c, st, true);
            else cx(c, st, -1);
            c->tmp = sv;
        }
        patch(c, cond, HERE(c));
        Value conds = FLD(s, For_, cond);
        uint32_t ncnd = count_of(conds), k = 0;
        if (ncnd == 0) emit(c, I_JMP, 0, 0, 0, top);
        EACH(conds, cd) {
            int sv = c->tmp;
            if (++k < ncnd) cx(c, cd, -1);
            else {
                int back = -1;
                cjump(c, cd, true, &back);
                patch(c, back, top);
            }
            c->tmp = sv;
        }
        patch(c, l->brk, HERE(c));
        c->nloops--;
        break;
    }
    case K_Foreach_: {
        Value vv = FLD(s, Foreach_, valueVar);
        if (flag(FLD(s, Foreach_, byRef)) && !(kind(vv) == K_Variable && FLD(vv, Variable, name).t == T_STRING && !is_this(FLD(vv, Variable, name))))
            goto fallback;
        if (kind(vv) == K_ArrayLit && list_has_ref(vv)) goto fallback;
        c_foreach(c, s);
        break;
    }
    case K_Switch_: c_switch(c, s); break;
    case K_Break_: c_breakcont(c, s, true); break;
    case K_Continue_: c_breakcont(c, s, false); break;
    case K_Return_: {
        Value e = FLD(s, Return_, expr);
        int v = e.t == T_NULL ? KNULL(c) : cx(c, e, -1);
        c_free_loops(c, 0);
        int i = emit(c, I_RET, 0, v, 0, 0);
        c->ins[i].n = e.t != T_NULL && needs_copy(e);
        break;
    }
    case K_Try_: c_try(c, s); break;
    case K_Unset_: {
        Value targets = FLD(s, Unset_, targets);
        EACH(targets, t0) {
            int k = kind(t0);
            Value base = k == K_Index ? FLD(t0, Index, base) : t0;
            if (k == K_Index && FLD(t0, Index, key).t == T_NULL) goto fallback;
            if ((k != K_Variable && k != K_Index) || kind(base) != K_Variable || FLD(base, Variable, name).t != T_STRING
                || is_this(FLD(base, Variable, name)))
                goto fallback;
        }
        EACH(targets, t) {
            if (kind(t) == K_Variable) emit(c, I_UNSET, cvi(c, FLD(t, Variable, name)), 0, 0, 0);
            else {
                int k = cx(c, FLD(t, Index, key), -1);
                emit(c, I_UNSET_DIM, cvi(c, FLD(FLD(t, Index, base), Variable, name)), k, 0, 0);
            }
        }
        break;
    }
    case K_Global_:
        EACH(FLD(s, Global_, names), name) {
            if (name.t == T_STRING) emit(c, I_GLOBAL, cvi(c, name), 0, 0, 0);
        }
        break;
    default:
    fallback: {
        int i = emit(c, I_ASTS, 0, 0, 0, 0);
        c->ins[i].p = node_p(s);
        break;
    }
    }
    c->tmp = saved;
}

static void cs_list(Comp *c, Value stmts) {
    EACH(stmts, s) cs(c, s);
}

/* the variables of a body (CVs): every name written in it, outside nested functions, classes and closures (whose
 * `use` names are variables of this body) */
static void collect_cvs(Comp *c, Value node) {
    if (node.t == T_ARRAY) {
        for (uint32_t i = 0; i < node.a->used; i++)
            if (node.a->e[i].key.t != T_UNDEF) collect_cvs(c, node.a->e[i].val);
        return;
    }
    int k = kind(node);
    if (k == K_NONE) return;
    switch (k) {
    case K_Variable: {
        Value nm = FLD(node, Variable, name);
        if (nm.t == T_STRING && !is_this(nm)) cvi(c, nm);
        else collect_cvs(c, nm);
        return;
    }
    case K_Closure:
        if (!flag(FLD(node, Closure, isArrow))) EACH(FLD(node, Closure, uses), u) cvi(c, FLD(u, ClosureUse, name));
        return;
    case K_FunctionDecl: case K_ClassDecl: return;
    case K_New_:
        collect_cvs(c, FLD(node, New_, args));
        if (FLD(node, New_, class).t == T_OBJECT) collect_cvs(c, FLD(node, New_, class));
        return;
    case K_CatchClause: {
        Value var = FLD(node, CatchClause, var);
        if (var.t == T_STRING) cvi(c, var);
        break;
    }
    case K_Global_:
        EACH(FLD(node, Global_, names), name) if (name.t == T_STRING) cvi(c, name);
        return;
    case K_StaticVar:
        EACH(FLD(node, StaticVar, vars), pair) {
            Value nm = item(pair, 0);
            if (nm.t == T_STRING) cvi(c, nm);
            collect_cvs(c, item(pair, 1));
        }
        return;
    }
    PClass *cl = node.o->cls;
    for (int i = 0; i < cl->n_props; i++) {
        Value v = phpn_pval(node.o->props[i]);
        if (v.t == T_OBJECT || v.t == T_ARRAY) collect_cvs(c, v);
    }
}

static void comp_init(Comp *c) {
    memset(c, 0, sizeof *c);
    c->cvmap = phpn_arr(16);
    c->kmap = phpn_arr(16);
    c->line = 0;
}

static inline int reloc(const Comp *c, int r) {
    if (r < 0) return r;
    if (r & KTAG) return c->ncv + c->maxtmp + (r & ~KTAG);
    if (r & TTAG) return c->ncv + (r & ~TTAG);
    return r;
}

static Code *comp_finish(Comp *c) {
    Code *code = phpn_alloc(sizeof(Code));
    for (int i = 0; i < c->n; i++) {
        Ins *in = &c->ins[i];
        uint8_t m = op_regs[in->op];
        if (m & 1) in->a = reloc(c, in->a);
        if (m & 2) in->b = reloc(c, in->b);
        if (m & 4) in->c = reloc(c, in->c);
        if (m & 8) in->d = reloc(c, in->d);
        if (in->op == I_MOVS) {
            MovPairs *mp = in->p;
            for (int k = 0; k < 2 * mp->n; k++) mp->r[k] = reloc(c, mp->r[k]);
        }
    }
    code->ins = c->ins;
    code->nins = c->n;
    code->ncv = c->ncv;
    code->ntmp = c->maxtmp;
    code->nconst = c->nconst;
    code->kbase = c->ncv + c->maxtmp;
    code->nregs = code->kbase + c->nconst;
    if (code->nregs == 0) code->nregs = 1;
    code->names = c->names;
    code->consts = c->consts;
    code->niter = c->maxiter;
    return code;
}

static bool literal_default(Value d, Value *out) {
    switch (kind(d)) {
    case K_IntLit: *out = FLD(d, IntLit, value); return true;
    case K_FloatLit: *out = FLD(d, FloatLit, value); return true;
    case K_StrLit: *out = FLD(d, StrLit, value); return true;
    case K_BoolLit: *out = phpn_bool(flag(FLD(d, BoolLit, value))); return true;
    case K_NullLit: *out = PHPN_NULL; return true;
    }
    return false;
}

__attribute__((noinline)) static Code *compile_func(IFunc *fn) {
    Comp cc, *c = &cc;
    comp_init(c);
    c->line = line_of(fn->decl);
    EACH(fn->params, p) cvi(c, FLD(p, Param, name));
    int ncap = 0;
    int caps[64];
    if (fn->arrow.t != T_NULL) {
        Value fv = fn->free;
        for (uint32_t i = 0; i < fv.a->used; i++) {
            if (fv.a->e[i].key.t == T_UNDEF) continue;
            if (ncap < 64) caps[ncap++] = cvi(c, intern(fv.a->e[i].key));
        }
        collect_cvs(c, fn->arrow);
        int v = cx(c, fn->arrow, -1);
        int i = emit(c, I_RET, 0, v, 0, 0);
        c->ins[i].n = needs_copy(fn->arrow);
    } else {
        EACH(fn->uses, u) if (ncap < 64) caps[ncap++] = cvi(c, FLD(u, ClosureUse, name));
        collect_cvs(c, fn->body);
        cs_list(c, fn->body);
        emit(c, I_RET, 0, KNULL(c), 0, 0);
    }
    Code *code = comp_finish(c);
    code->nparams = fn->nparams;
    code->params = fn->nparams ? phpn_alloc(sizeof(VParam) * (size_t)fn->nparams) : NULL;
    int i = 0;
    EACH(fn->params, p) {
        VParam *vp = &code->params[i];
        vp->cv = i;
        vp->name = FLD(p, Param, name);
        vp->byref = flag(FLD(p, Param, byRef));
        vp->variadic = flag(FLD(p, Param, variadic));
        Value d = FLD(p, Param, default);
        vp->has_default = d.t != T_NULL;
        vp->const_default = vp->has_default && literal_default(d, &vp->def);
        if (vp->has_default && !vp->const_default) vp->def = d;
        vp->promote = FLD(p, Param, promote);
        vp->type = FLD(p, Param, type);
        vp->cname = cstr(vp->name);
        i++;
    }
    code->plain_params = true;
    for (int k = 0; k < code->nparams; k++) {
        VParam *vp = &code->params[k];
        if (vp->byref || vp->variadic || (vp->promote.t == T_INT && vp->promote.i != 0)) code->plain_params = false;
    }
    code->ncap = ncap;
    if (fn->is_gen && !c->yield_in_try) {
        code->stackless = true;
        for (int k = 0; k < code->nins && code->stackless; k++) {
            const Ins *in = &code->ins[k];
            if (in->op == I_YIELDFROM || ((in->op == I_AST || in->op == I_ASTQ || in->op == I_ASTS) && has_yield(p_node(in->p))))
                code->stackless = false;
        }
    }
    code->capcv = ncap ? phpn_alloc(sizeof(int) * (size_t)ncap) : NULL;
    for (int k = 0; k < ncap; k++) code->capcv[k] = caps[k];
    fn->code = code;
    return code;
}

static Code *compile_top(Value stmts) {
    Code *code = side_get(stmts, TAG_CODE);
    if (code) return code;
    Comp cc, *c = &cc;
    comp_init(c);
    collect_cvs(c, stmts);
    cs_list(c, stmts);
    emit(c, I_RET, 0, KNULL(c), 0, 0);
    code = comp_finish(c);
    code->top = true;
    side_put(stmts, TAG_CODE, code);
    return code;
}

/* ===================== virtual machine ===================== */

/* The two functions every interpreted call goes through (vm_invoke() sets up the frame, vm_exec() runs it) take no
 * stack protector: with -fstack-protector-strong (the default of many distributions' compilers) their alloca()'d
 * registers and local arrays get a canary check on every call, ~10% of a call. Their stack buffers are sized from
 * the compiled code (registers, iterators), not from data. */
#if defined(__has_attribute)
#if __has_attribute(no_stack_protector)
#define VM_HOT __attribute__((no_stack_protector))
#endif
#endif
#ifndef VM_HOT
#define VM_HOT
#endif

enum { ST_END = 0, ST_RET, ST_LEAVE, ST_YIELD };

/* A stackless generator (Code.stackless): its frame, registers and iterators live in one block (PGen sp..stack_top,
 * which the GC scans), and a yield returns from vm_exec() (ST_YIELD) instead of switching stacks: resuming it runs
 * vm_exec() again from the next instruction, on the consumer's stack. */
typedef struct VGen { Frame fr; int pc, dst; } VGen;

static int g_lnbase;  /* phpn_line = file << PHPN_LOC_SHIFT | line */
#define LN() (phpn_line = g_lnbase | pc->line)

__attribute__((noinline)) static Value v_undef(Frame *f, int x, const Ins *pc) {
    Value v = f->R[x];
    if (v.t == T_REF) return *v.p;
    LN();
    Value nm = x < f->code->ncv ? f->code->names[x] : phpn_str("", 0);
    phpn_warn("Undefined variable $%.*s", (int)nm.len, nm.s->data);
    return PHPN_NULL;
}

static inline void cv_put(Value *R, int x, Value v) {
    Value *d = &R[x];
    if (d->t == T_REF) { d = d->p; v = phpn_rchk(d, v, PHPN_STRICT_CUR); } /* a reference bound to a typed property */
    if (d->t == T_ARRAY && d->a->rc > 1) d->a->rc--;
    *d = v;
}

/* a CV's storage for an update in place (an undefined one becomes null) */
static inline Value *cv_ptr(Value *R, int x) {
    Value *d = &R[x];
    if (d->t == T_REF) return d->p;
    if (d->t == T_UNDEF) *d = PHPN_NULL;
    return d;
}

static Value vm_invoke(IFunc *fn, Value this_, PClass *cls, PClass *called, PClosure *clo, int argc, Value *argv, PGen *gen);
static int vm_exec(Frame *f, int start);

static PClass *site_class(Frame *f, VSite *s) {
    if (s->cls) return s->cls;
    PClass *cls = class_ref(f, s->cref);
    if (s->cref.t == T_STRING && !s->forward) s->cls = cls;
    return cls;
}

/* the method of a static call site (or the constructor of a `new` site) in class `cls`, through the site's cache */
static inline const PMethodInfo *site_method(VSite *s, PClass *cls, const char *name, size_t len) {
    const PMethodInfo *m;
    if (phpn_mc_get(&s->smc, cls, &m)) return m;
    m = phpn_find_method(cls, name, len);
    if (m) phpn_mc_set(&s->smc, cls, m);
    return m;
}

static bool params_need_ref(const PParamInfo *ps, int np, uint32_t mask) {
    for (int i = 0; i < 32 && mask >> i; i++) {
        if (!(mask & (1u << i))) continue;
        if (np == 0) return false;
        const PParamInfo *p = &ps[i < np ? i : np - 1];
        if (i >= np && !(p->flags & PARAM_VARIADIC)) continue;
        if (p->flags & PARAM_BYREF) return true;
    }
    return false;
}
static bool sig_need_ref(const Sig *s, uint32_t mask) {
    for (int i = 0; i < 32 && mask >> i; i++)
        if ((mask & (1u << i)) && sig_byref(s, i)) return true;
    return false;
}

/* PREP: before the arguments of a call whose callee is known only at run time are evaluated: when the callee takes
 * one of the writable arguments by reference, the call runs in the AST walker (which passes references) */
__attribute__((noinline)) static bool vm_prep(Frame *f, const Ins *pc, Value *out) {
    VSite *s = pc->p;
    Value *R = f->R;
    switch (pc->n) {
    case PK_METHOD: {
        Value obj = R[pc->c];
        if (obj.t == T_REF) obj = *obj.p;
        if (obj.t == T_OBJECT) {
            const PMethodInfo *m;
            if (!phpn_mc_get(&s->mc, obj.o->cls, &m)) m = phpn_find_method(obj.o->cls, s->name, s->len);
            if (!m || m == s->noref) return false;
            if (!m->params || !params_need_ref(m->params, m->n_params, s->wmask)) {
                s->noref = m;
                return false;
            }
        } else if (obj.t == T_CLOSURE) {
            IFunc *ifn = ifunc_of_closure(obj.c);
            Sig sg = {ifn, NULL, 0, NULL, NULL};
            if (!ifn || !sig_need_ref(&sg, s->wmask)) return false;
        } else {
            return false;
        }
        LN();
        *out = ev_method_call_with(f, s->node, obj);
        return true;
    }
    case PK_STATIC: {
        PClass *cls = site_class(f, s);
        const PMethodInfo *m = site_method(s, cls, s->name, s->len);
        if (!m || m == s->noref) return false;
        if (!m->params || !params_need_ref(m->params, m->n_params, s->wmask)) {
            s->noref = m;
            return false;
        }
        LN();
        *out = ev_static_call(f, s->node);
        return true;
    }
    case PK_NEW: {
        PClass *cls = site_class(f, s);
        const PMethodInfo *m = cls->ctor ? site_method(s, cls, "__construct", 11) : NULL;
        if (!m || m == s->noref) return false;
        if (!m->params || !params_need_ref(m->params, m->n_params, s->wmask)) {
            s->noref = m;
            return false;
        }
        LN();
        *out = ev_new(f, s->node);
        return true;
    }
    case PK_FUNC: {
        if (s->kind == 0) {
            /* first run: resolve (for good: PHP caches the function of a call site the same way) */
            CallSite *cs = resolve_call_soft(s->node);
            if (cs && cs->kind != CS_INTRINSIC) {
                s->ifn = cs->ifn;
                s->fn = cs->fn;
                s->kind = sig_need_ref(&cs->sig, s->wmask) ? -1 : cs->kind;
            } else if (cs) {
                s->kind = -1;
            }
        }
        if (s->kind > 0) return false;
        LN();
        *out = ev(f, s->node);
        return true;
    }
    case PK_CALLV: {
        Value callee = R[pc->c];
        if (callee.t == T_REF) callee = *callee.p;
        const void *key = NULL;
        if (callee.t == T_CLOSURE) {
            key = ifunc_of_closure(callee.c); /* interpreted closures only: a compiled one may be a generic wrapper */
            if (key && key == s->noref_fn) return false;
        }
        PCallable cl = phpn_resolve_callable(callee);
        Sig sg = sig_of_callable(cl, callee);
        if (!sig_need_ref(&sg, s->wmask)) {
            s->noref_fn = key;
            return false;
        }
        LN();
        Args a = build_args(f, FLD(s->node, CallValue, args), &sg);
        *out = phpn_invoke(cl, a.argc, a.argv);
        return true;
    }
    }
    return false;
}

__attribute__((noinline)) static Value vm_static_call(Frame *f, VSite *s, int argc, Value *argv) {
    PClass *cls = site_class(f, s);
    const PMethodInfo *m = site_method(s, cls, s->name, s->len);
    if (!m) {
        if (f->this_.t == T_OBJECT && phpn_instanceof_cls(f->this_.o->cls, cls) && phpn_find_method(cls, "__call", 6))
            return phpn_method_call(f->this_, s->name, s->len, NULL, f->cls, argc, argv);
        return phpn_static_call(cls, s->name, s->len, f->cls, f->this_, argc, argv);
    }
    if (m->is_abstract) err(&cls_Error, "Cannot call abstract method %s::%s()", m->decl->name, m->name);
    if (m->is_static) return m->fn(PHPN_NULL, s->forward && f->called ? f->called : cls, argc, argv);
    if (f->this_.t == T_OBJECT && phpn_instanceof_cls(f->this_.o->cls, m->decl)) return m->fn(f->this_, f->this_.o->cls, argc, argv);
    err(&cls_Error, "Non-static method %s::%s() cannot be called statically", m->decl->name, m->name);
}

__attribute__((noinline)) static Value vm_closure_call(Frame *f, Value obj, VSite *s, int argc, Value *argv) {
    IFunc *ifn = ifunc_of_closure(obj.c);
    if (ifn && s->len == 4 && !strncasecmp(s->name, "call", 4)) {
        if (argc < 1) err(&cls_ArgumentCountError, "Closure::call() expects at least 1 argument, 0 given");
        Value nt = phpn_deref(argv[0]);
        Value b = phpn_closure_rebind(obj, nt, nt, true);
        return b.c->fn(b.c, argc - 1, argv + 1);
    }
    if (ifn && s->len == 8 && !strncasecmp(s->name, "__invoke", 8)) return obj.c->fn(obj.c, argc, argv);
    if (s->len == 6 && !strncasecmp(s->name, "bindTo", 6))
        return phpn_closure_rebind(obj, argc > 0 ? phpn_deref(argv[0]) : PHPN_NULL, argc > 1 ? phpn_deref(argv[1]) : PHPN_NULL, argc > 1);
    return phpn_method_call(obj, s->name, s->len, &s->mc, f->cls, argc, argv);
}

static Value cconst_fetch(Frame *f, KSite *k) {
    Value cref = FLD(k->node, ClassConstFetch, class);
    if (k->ok && (!special_class(cref) || (!seqi(cref, "static") && k->scope == f->cls))) return k->val;
    Value v = class_const_fetch(f, k->node);
    if (cref.t == T_STRING && !seqi(cref, "static")) {
        k->val = v;
        k->scope = f->cls;
        k->ok = true;
    }
    return v;
}

static Value const_site(Frame *f, KSite *k) {
    if (k->ok) return k->val;
    Value v = const_fetch(f, k->node);
    Value fb = FLD(k->node, ConstFetch, fallback);
    if (fb.t != T_STRING) {
        k->val = v;
        k->ok = true;
    }
    return v;
}

/* a try statement: its body, catch and finally blocks run in nested vm_exec() calls */
static int vm_finally(Frame *f, TryInfo *ti, int st) {
    Value ret = f->ret;
    int ln = f->leave_n, lt = f->leave_to;
    int r = vm_exec(f, ti->fin);
    if (r != ST_END) return r; /* return / break out of the finally block: replaces what was pending */
    f->ret = ret;
    f->leave_n = ln;
    f->leave_to = lt;
    return st;
}

static int vm_try(Frame *f, TryInfo *ti) {
    PTry tr;
    volatile int st = ST_END;
    PHPN_TRY(tr);
    if (PHPN_SETJMP(tr.jb) == 0) {
        st = vm_exec(f, ti->body);
        phpn_try_top = tr.prev;
    } else {
        phpn_try_top = tr.prev;
        Value ex = phpn_exception;
        int k = -1;
        for (int i = 0; i < ti->ncatch; i++)
            if (catch_matches(ti->types[i], ex)) { k = i; break; }
        if (k < 0) {
            if (ti->fin >= 0) {
                int r = vm_finally(f, ti, ST_END);
                if (r != ST_END) return r;
            }
            phpn_throw(ex);
        }
        if (ti->cvar[k] >= 0) cv_put(f->R, ti->cvar[k], ex);
        if (ti->fin >= 0) {
            PTry tr2;
            PHPN_TRY(tr2);
            if (PHPN_SETJMP(tr2.jb) == 0) {
                st = vm_exec(f, ti->cstart[k]);
                phpn_try_top = tr2.prev;
            } else {
                phpn_try_top = tr2.prev;
                Value ex2 = phpn_exception;
                int r = vm_finally(f, ti, ST_END);
                if (r != ST_END) return r;
                phpn_throw(ex2);
            }
        } else {
            st = vm_exec(f, ti->cstart[k]);
        }
    }
    if (ti->fin >= 0) return vm_finally(f, ti, st);
    return st;
}

__attribute__((noinline)) static Value vm_ast(Frame *f, const Ins *pc, bool quiet) {
    LN();
    Value n = p_node(pc->p);
    return quiet ? ev_quiet(f, n) : ev(f, n);
}

/* a statement run by the AST walker; true when it returned from the function */
__attribute__((noinline)) static bool vm_asts(Frame *f, const Ins *pc) {
    LN();
    exec(f, p_node(pc->p));
    if (!f->ctl) return false;
    if (f->ctl == CTL_RETURN) {
        f->ctl = CTL_NONE;
        return true;
    }
    f->ctl = CTL_NONE;
    err(&cls_Error, "eval(): 'break' / 'continue' out of this statement is not supported by the interpreter");
}

__attribute__((noinline)) static Value vm_arith(int op, Value l, Value r, const Ins *pc) {
    LN();
    return arith(op, l, r);
}

/* binary operator codes of the instructions (arith()) */
static const uint8_t ins_binop[I__COUNT] = {
    [I_ADD] = OP_ADD, [I_SUB] = OP_SUB, [I_MUL] = OP_MUL, [I_DIV] = OP_DIV, [I_MOD] = OP_MOD, [I_POW] = OP_POW,
    [I_BAND] = OP_BAND, [I_BOR] = OP_BOR, [I_BXOR] = OP_BXOR, [I_SHL] = OP_SHL, [I_SHR] = OP_SHR, [I_CONCAT] = OP_CONCAT,
    [I_EQ] = OP_EQ, [I_NE] = OP_NE, [I_ID] = OP_ID, [I_NID] = OP_NID, [I_LT] = OP_LT, [I_LE] = OP_LE, [I_GT] = OP_GT,
    [I_GE] = OP_GE, [I_CMP] = OP_CMP,
};

__attribute__((noinline)) static void vm_fe_reset(Frame *f, const Ins *pc, Value v) {
    LN();
    VIter *vi = &f->its[pc->a];
    vi->kind = 1;
    phpn_iter_begin(&vi->it, v, f->cls);
}

/* foreach by reference: false when there is nothing to iterate */
__attribute__((noinline)) static bool vm_fe_reset_ref(Frame *f, const Ins *pc) {
    LN();
    VIter *vi = &f->its[pc->a];
    Value *arr = f->R[pc->b].p;
    if (arr->t == T_OBJECT) {
        vi->kind = 3;
        vi->obj = *arr;
        vi->oi = phpn_alloc(sizeof(PObjRefIter));
        phpn_obj_ref_begin(*arr, f->cls, vi->oi);
        return true;
    }
    vi->kind = 0;
    if (arr->t != T_ARRAY) {
        phpn_warn("foreach() argument must be of type array|object, %s given", phpn_value_name(*arr));
        return false;
    }
    vi->kind = 2;
    vi->ref = arr;
    vi->pos = 0;
    return true;
}

__attribute__((noinline)) static bool vm_fe_next_ref(Frame *f, const Ins *pc) {
    VIter *vi = &f->its[pc->a];
    Value *R = f->R;
    int ncv = f->code->ncv;
    if (vi->kind == 3) {
        Value k;
        LN();
        Value *r = phpn_obj_ref_next(vi->obj, vi->oi, f->cls, &k);
        if (!r) return false;
        Value *d = &R[pc->c];
        if (d->t == T_ARRAY && d->a->rc > 1) d->a->rc--;
        if (d->t == T_REF) ref_unbind(d->p); /* the previous property */
        *d = phpn_mkref(phpn_ref_hold(r));
        if (pc->b >= 0) {
            if (pc->b < ncv) cv_put(R, pc->b, k);
            else R[pc->b] = k;
        }
        return true;
    }
    if (vi->kind != 2) return false;
    Value *arr = vi->ref;
    while (arr->t == T_ARRAY && vi->pos < arr->a->used) {
        phpn_sep(arr);
        uint32_t i = vi->pos++;
        PEntry *e = &arr->a->e[i];
        if (e->key.t == T_UNDEF) continue;
        if (pc->b >= 0) {
            if (pc->b < ncv) cv_put(R, pc->b, e->key);
            else R[pc->b] = e->key;
        }
        Value *d = &R[pc->c];
        if (d->t == T_ARRAY && d->a->rc > 1) d->a->rc--;
        if (d->t == T_REF) ref_unbind(d->p); /* the previous element */
        *d = e->val.t == T_REF ? phpn_mkref(phpn_ref_hold(e->val.p)) : phpn_mkref(&e->val); /* an element that is a reference: share its box */
        return true;
    }
    return false;
}

static inline void vm_fe_free(Frame *f, int it) {
    VIter *vi = &f->its[it];
    if (vi->kind == 1) phpn_iter_end(&vi->it);
    if (vi->kind == 3 && vi->oi->iter) phpn_iter_end(&vi->oi->it);
    vi->kind = 0;
}

__attribute__((noinline)) static Value vm_call_site(Frame *f, const Ins *pc, Value *argv) {
    VSite *s = pc->p;
    LN();
    if (s->kind == CS_INTERP) {
        IFunc *ifn = ifunc_of_closure(s->ifn);
        if (ifn && !ifn->is_gen) return vm_invoke(ifn, PHPN_NULL, NULL, NULL, NULL, pc->n, argv, NULL);
        return s->ifn->fn(s->ifn, pc->n, argv);
    }
    return s->fn(NULL, pc->n, argv);
}

__attribute__((noinline)) VM_HOT static int vm_exec(Frame *f, int start) {
    Code *code = f->code;
    Ins *base = code->ins;
    const Ins *pc = base + start;
    Value *R = f->R;
    const int ncv = code->ncv;

#define G(x) (__builtin_expect(R[x].t < T_UNDEF, 1) ? R[x] : v_undef(f, (x), pc))
#define PUT(x, v)                                                                                                      \
    do {                                                                                                               \
        int x_ = (x);                                                                                                  \
        Value v_ = (v);                                                                                                \
        if (x_ < ncv) cv_put(R, x_, v_);                                                                               \
        else R[x_] = v_;                                                                                               \
    } while (0)

#if defined(__GNUC__) && !defined(PHPN_VM_SWITCH)
    static void *const labels[] = {
#define X(o, m) &&L_##o,
        OPS(X)
#undef X
    };
#define CASE(o) L_##o:
#define DISPATCH() goto *labels[pc->op]
#else
#define CASE(o) case I_##o:
#define DISPATCH() goto dispatch
#endif
#define NEXT() do { pc++; DISPATCH(); } while (0)
#define JUMP(t)                                                                                                        \
    do {                                                                                                               \
        pc = base + (t);                                                                                               \
        if (__builtin_expect(phpn_dtor_pending, 0)) phpn_run_dtors();                                                  \
        DISPATCH();                                                                                                    \
    } while (0)

#if defined(__GNUC__) && !defined(PHPN_VM_SWITCH)
    DISPATCH();
#else
dispatch:
    switch (pc->op) {
#endif

    CASE(NOP) NEXT();
    CASE(MOV) { R[pc->a] = G(pc->b); NEXT(); }
    CASE(MOVS) {
        const int *r = ((const MovPairs *)pc->p)->r;
        for (int k = 0, n = pc->n; k < n; k++, r += 2) R[r[0]] = G(r[1]);
        NEXT();
    }
    CASE(QGET) {
        Value v = R[pc->b];
        if (v.t == T_REF) v = *v.p;
        else if (v.t == T_UNDEF) v = PHPN_NULL;
        R[pc->a] = v;
        NEXT();
    }
    CASE(ASSIGN) {
        Value v = G(pc->b);
        if (pc->n && v.t == T_ARRAY) v.a->rc++;
        cv_put(R, pc->a, v);
        NEXT();
    }
    CASE(UNSET) {
        if (f->ext) var_unset(f, code->names[pc->a]);
        else {
            Value *r = &R[pc->a];
            if (r->t == T_ARRAY && r->a->rc > 1) r->a->rc--;
            if (r->t == T_REF) ref_unbind(r->p);
            r->t = T_UNDEF;
        }
        NEXT();
    }
    CASE(UNSET_DIM) {
        Value k = G(pc->b);
        Value *r = &R[pc->a];
        if (r->t == T_REF) r = r->p;
        if (r->t != T_UNDEF) {
            LN();
            phpn_unset_dim(r, k);
        }
        NEXT();
    }
    CASE(ISSETV) {
        Value v = R[pc->b];
        if (v.t == T_REF) v = *v.p;
        R[pc->a] = phpn_bool(v.t != T_UNDEF && v.t != T_NULL);
        NEXT();
    }
    CASE(THIS) {
        if (f->this_.t != T_OBJECT) {
            LN();
            err(&cls_Error, "Using $this when not in object context");
        }
        R[pc->a] = f->this_;
        NEXT();
    }
    CASE(ERR) {
        LN();
        err(&cls_Error, "%s", (const char *)pc->p);
    }
    CASE(ADD) {
        Value l = G(pc->b), r = G(pc->c);
        int64_t x;
        if (__builtin_expect(l.t == T_INT && r.t == T_INT && !__builtin_add_overflow(l.i, r.i, &x), 1)) PUT(pc->a, phpn_int(x));
        else if (l.t == T_FLOAT && r.t == T_FLOAT) PUT(pc->a, phpn_float(l.f + r.f));
        else PUT(pc->a, vm_arith(OP_ADD, l, r, pc));
        NEXT();
    }
    CASE(SUB) {
        Value l = G(pc->b), r = G(pc->c);
        int64_t x;
        if (__builtin_expect(l.t == T_INT && r.t == T_INT && !__builtin_sub_overflow(l.i, r.i, &x), 1)) PUT(pc->a, phpn_int(x));
        else if (l.t == T_FLOAT && r.t == T_FLOAT) PUT(pc->a, phpn_float(l.f - r.f));
        else PUT(pc->a, vm_arith(OP_SUB, l, r, pc));
        NEXT();
    }
    CASE(MUL) {
        Value l = G(pc->b), r = G(pc->c);
        int64_t x;
        if (__builtin_expect(l.t == T_INT && r.t == T_INT && !__builtin_mul_overflow(l.i, r.i, &x), 1)) PUT(pc->a, phpn_int(x));
        else if (l.t == T_FLOAT && r.t == T_FLOAT) PUT(pc->a, phpn_float(l.f * r.f));
        else PUT(pc->a, vm_arith(OP_MUL, l, r, pc));
        NEXT();
    }
    CASE(MOD) {
        Value l = G(pc->b), r = G(pc->c);
        if (l.t == T_INT && r.t == T_INT && r.i > 0) PUT(pc->a, phpn_int(l.i % r.i));
        else PUT(pc->a, vm_arith(OP_MOD, l, r, pc));
        NEXT();
    }
    CASE(DIV) CASE(POW) CASE(SHL) CASE(SHR) CASE(CONCAT) CASE(NE) CASE(CMP) CASE(LE) CASE(GE) {
        Value l = G(pc->b), r = G(pc->c);
        PUT(pc->a, vm_arith(ins_binop[pc->op], l, r, pc));
        NEXT();
    }
    CASE(BAND) {
        Value l = G(pc->b), r = G(pc->c);
        PUT(pc->a, l.t == T_INT && r.t == T_INT ? phpn_int(l.i & r.i) : vm_arith(OP_BAND, l, r, pc));
        NEXT();
    }
    CASE(BOR) {
        Value l = G(pc->b), r = G(pc->c);
        PUT(pc->a, l.t == T_INT && r.t == T_INT ? phpn_int(l.i | r.i) : vm_arith(OP_BOR, l, r, pc));
        NEXT();
    }
    CASE(BXOR) {
        Value l = G(pc->b), r = G(pc->c);
        PUT(pc->a, l.t == T_INT && r.t == T_INT ? phpn_int(l.i ^ r.i) : vm_arith(OP_BXOR, l, r, pc));
        NEXT();
    }
    CASE(EQ) {
        Value l = G(pc->b), r = G(pc->c);
        PUT(pc->a, l.t == T_INT && r.t == T_INT ? phpn_bool(l.i == r.i) : vm_arith(OP_EQ, l, r, pc));
        NEXT();
    }
    CASE(ID) {
        Value l = G(pc->b), r = G(pc->c);
        PUT(pc->a, phpn_bool(phpn_strict_eq(l, r)));
        NEXT();
    }
    CASE(NID) {
        Value l = G(pc->b), r = G(pc->c);
        PUT(pc->a, phpn_bool(!phpn_strict_eq(l, r)));
        NEXT();
    }
    CASE(LT) {
        Value l = G(pc->b), r = G(pc->c);
        PUT(pc->a, l.t == T_INT && r.t == T_INT ? phpn_bool(l.i < r.i) : vm_arith(OP_LT, l, r, pc));
        NEXT();
    }
    CASE(GT) {
        Value l = G(pc->b), r = G(pc->c);
        PUT(pc->a, l.t == T_INT && r.t == T_INT ? phpn_bool(l.i > r.i) : vm_arith(OP_GT, l, r, pc));
        NEXT();
    }
    CASE(NOT) { PUT(pc->a, phpn_bool(!phpn_truthy(G(pc->b)))); NEXT(); }
    CASE(BOOL) { PUT(pc->a, phpn_bool(phpn_truthy(G(pc->b)))); NEXT(); }
    CASE(NEG) {
        Value v = G(pc->b);
        if (v.t == T_INT && v.i != INT64_MIN) PUT(pc->a, phpn_int(-v.i));
        else { LN(); PUT(pc->a, phpn_neg(v)); }
        NEXT();
    }
    CASE(PLUS) { Value v = G(pc->b); LN(); PUT(pc->a, phpn_plus(v)); NEXT(); }
    CASE(BNOT) { Value v = G(pc->b); LN(); PUT(pc->a, phpn_bnot(v)); NEXT(); }
    CASE(CAST) { Value v = G(pc->b); LN(); PUT(pc->a, phpn_cast(v, pc->n)); NEXT(); }
    CASE(CONCATN) { LN(); PUT(pc->a, phpn_concat_n(pc->n, &R[pc->b])); NEXT(); }
    CASE(ASSIGNOP) {
        Value r = G(pc->b);
        Value *d = cv_ptr(R, pc->a);
        int op = pc->n;
        int64_t x;
        if (op == OP_ADD && d->t == T_INT && r.t == T_INT && !__builtin_add_overflow(d->i, r.i, &x)) d->i = x;
        else if (op == OP_SUB && d->t == T_INT && r.t == T_INT && !__builtin_sub_overflow(d->i, r.i, &x)) d->i = x;
        else if (op == OP_ADD && d->t == T_FLOAT && r.t == T_FLOAT) d->f += r.f;
        else if (op == OP_CONCAT) { LN(); phpn_concat_assign(d, r); }
        else {
            Value res = vm_arith(op, *d, r, pc);
            d = cv_ptr(R, pc->a);
            phpn_assign(d, res);
        }
        NEXT();
    }
    CASE(CONCAT_ASSIGN_N) {
        LN();
        phpn_concat_assign_n(cv_ptr(R, pc->a), pc->n, &R[pc->b]);
        NEXT();
    }
    CASE(DIMOP) {
        Value k = G(pc->c), r = G(pc->d);
        LN();
        Value *b = cv_ptr(R, pc->b);
        Value res;
        if (b->t == T_OBJECT) {
            Value obj = *b;
            res = arith(pc->n, phpn_dim_get(obj, k), r);
            phpn_dim_assign(&obj, k, res);
        } else {
            Value *p = phpn_dim_w(b, k);
            if (pc->n == OP_CONCAT) res = phpn_concat_assign(p, r);
            else {
                res = arith(pc->n, *p, r);
                phpn_assign(phpn_dim_w(cv_ptr(R, pc->b), k), res);
            }
        }
        R[pc->a] = res;
        NEXT();
    }
    CASE(PREINC) {
        Value *d = cv_ptr(R, pc->a);
        if (d->t == T_INT && d->i != INT64_MAX) d->i++;
        else { LN(); *d = phpn_inc(*d); }
        NEXT();
    }
    CASE(PREDEC) {
        Value *d = cv_ptr(R, pc->a);
        if (d->t == T_INT && d->i != INT64_MIN) d->i--;
        else if (d->t != T_NULL) { LN(); *d = phpn_dec(*d); }
        NEXT();
    }
    CASE(POSTINC) {
        Value *d = cv_ptr(R, pc->b);
        Value old = *d;
        if (d->t == T_INT && d->i != INT64_MAX) d->i++;
        else { LN(); *d = phpn_inc(old); }
        R[pc->a] = old;
        NEXT();
    }
    CASE(POSTDEC) {
        Value *d = cv_ptr(R, pc->b);
        Value old = *d;
        if (d->t == T_INT && d->i != INT64_MIN) d->i--;
        else if (d->t != T_NULL) { LN(); *d = phpn_dec(old); }
        R[pc->a] = old;
        NEXT();
    }
    CASE(INCADDR) {
        LN();
        Value *p = R[pc->b].p;
        Value old = *p;
        Value nv = (pc->n & 1) ? phpn_inc(old) : phpn_dec(old);
        *p = nv;
        if (pc->a >= 0) PUT(pc->a, (pc->n & 2) ? nv : old);
        NEXT();
    }
    CASE(INCPROP) {
        LN();
        PropSite *s = pc->p;
        Value obj = G(pc->b);
        int slot;
        /* an int in an untyped declared property the cache knows (as SETPROP: no hooks, no __set): in place */
        if (obj.t == T_OBJECT && phpn_pc_get(&s->pc, obj.o->cls, &slot) && !obj.o->cls->props[slot].readonly
            && !obj.o->cls->props[slot].ty) {
            Value *d = &obj.o->props[slot];
            if (d->t == T_INT && d->i != ((pc->n & 1) ? INT64_MAX : INT64_MIN)) { /* (a reference: T_REF, the slow path) */
                Value old = *d;
                d->i += (pc->n & 1) ? 1 : -1;
                if (pc->a >= 0) PUT(pc->a, (pc->n & 2) ? *d : old);
                NEXT();
            }
        }
        Value old = phpn_prop_get(obj, s->name, s->len, &s->pc, f->cls);
        Value nv = (pc->n & 1) ? phpn_inc(old) : phpn_dec(old);
        phpn_prop_assign(obj, s->name, s->len, &s->pc, f->cls, nv);
        if (pc->a >= 0) PUT(pc->a, (pc->n & 2) ? nv : old);
        NEXT();
    }
    CASE(JMP) JUMP(pc->d);
    CASE(JMPZ) { if (!phpn_truthy(G(pc->b))) JUMP(pc->d); NEXT(); }
    CASE(JMPNZ) { if (phpn_truthy(G(pc->b))) JUMP(pc->d); NEXT(); }
    CASE(JNULL) { if (G(pc->b).t == T_NULL) JUMP(pc->d); NEXT(); }
    CASE(JNNULL) { if (G(pc->b).t != T_NULL) JUMP(pc->d); NEXT(); }
#define JCMP(NAME, INTCOND, SLOWCOND)                                                                                  \
    CASE(NAME) {                                                                                                       \
        Value l = G(pc->b), r = G(pc->c);                                                                              \
        bool t_;                                                                                                       \
        if (__builtin_expect(l.t == T_INT && r.t == T_INT, 1)) t_ = (INTCOND);                                         \
        else { LN(); t_ = (SLOWCOND); }                                                                                \
        if (t_) JUMP(pc->d);                                                                                           \
        NEXT();                                                                                                        \
    }
    JCMP(JLT, l.i < r.i, phpn_cmp(l, r) < 0)
    JCMP(JNLT, !(l.i < r.i), !(phpn_cmp(l, r) < 0))
    JCMP(JLE, l.i <= r.i, phpn_cmp(l, r) <= 0)
    JCMP(JNLE, !(l.i <= r.i), !(phpn_cmp(l, r) <= 0))
    JCMP(JGT, l.i > r.i, phpn_cmp(r, l) < 0)
    JCMP(JNGT, !(l.i > r.i), !(phpn_cmp(r, l) < 0))
    JCMP(JGE, l.i >= r.i, phpn_cmp(r, l) <= 0)
    JCMP(JNGE, !(l.i >= r.i), !(phpn_cmp(r, l) <= 0))
    JCMP(JEQ, l.i == r.i, phpn_loose_eq(l, r))
    JCMP(JNEQ, l.i != r.i, !phpn_loose_eq(l, r))
    JCMP(JID, l.i == r.i, phpn_strict_eq(l, r))
    JCMP(JNID, l.i != r.i, !phpn_strict_eq(l, r))
#undef JCMP
    CASE(NEWARR) { R[pc->a] = phpn_arr(pc->n); NEXT(); }
    CASE(APUSH) {
        Value v = G(pc->b);
        if (pc->n && v.t == T_ARRAY) v.a->rc++;
        phpn_lit_push(&R[pc->a], v);
        NEXT();
    }
    CASE(ASET) {
        Value k = G(pc->b), v = G(pc->c);
        if (pc->n && v.t == T_ARRAY) v.a->rc++;
        LN();
        phpn_lit_set(&R[pc->a], k, v);
        NEXT();
    }
    CASE(ASPREAD) { LN(); phpn_lit_spread(&R[pc->a], G(pc->b)); NEXT(); }
    CASE(FDIM) {
        Value b = G(pc->b), k = G(pc->c);
        if (b.t == T_ARRAY && k.t == T_INT && b.a->packed && (uint64_t)k.i < b.a->used) {
            PHPN_PREFETCH_E(b.a, k.i, b.a->used, 0);
            R[pc->a] = phpn_deref(b.a->e[k.i].val);
        }
        else { LN(); R[pc->a] = phpn_dim_get_slow(b, k); }
        NEXT();
    }
    CASE(FDIMK) {
        Value b = G(pc->b), k = R[pc->c];
        Value *hit = b.t == T_ARRAY ? phpn_arr_lookup_k(b.a, k, *(uint64_t *)pc->p) : NULL;
        if (hit) R[pc->a] = *hit;
        else { LN(); R[pc->a] = phpn_dim_get_slow(b, k); }
        NEXT();
    }
    CASE(FDIMQ) {
        Value b = G(pc->b), k = G(pc->c);
        if (b.t == T_ARRAY && k.t == T_INT && b.a->packed && (uint64_t)k.i < b.a->used) R[pc->a] = phpn_deref(b.a->e[k.i].val);
        else { LN(); R[pc->a] = phpn_dim_get_quiet(b, k); }
        NEXT();
    }
    CASE(FDIML) {
        Value b = G(pc->b), k = G(pc->c);
        LN();
        R[pc->a] = b.t == T_ARRAY || b.t == T_OBJECT || b.t == T_STRING ? phpn_dim_get(b, k) : PHPN_NULL;
        NEXT();
    }
    CASE(ISSETDIM) {
        Value b = G(pc->b), k = G(pc->c);
        LN();
        R[pc->a] = phpn_bool(phpn_isset_dim(b, k));
        NEXT();
    }
    CASE(ADDR_CV) {
        Value *box = pc->n ? cv_box(f, pc->b) : cv_ptr(R, pc->b);
        if (box->t == T_UNDEF) *box = PHPN_NULL;
        R[pc->a] = phpn_mkref(box);
        NEXT();
    }
    CASE(ADDR_TMP) {
        Value *box = phpn_box();
        *box = G(pc->b);
        R[pc->a] = phpn_mkref(box);
        NEXT();
    }
    CASE(ADDR_DIM) {
        Value k = G(pc->c);
        Value *base = R[pc->b].p;
        Value *box;
        LN();
        if (base->t == T_OBJECT) {
            box = phpn_box();
            *box = phpn_dim_get(*base, k);
        } else {
            box = phpn_dim_w(base, k);
        }
        R[pc->a] = phpn_mkref(box);
        NEXT();
    }
    CASE(ADDR_APPEND) {
        Value *base = R[pc->b].p;
        LN();
        R[pc->a] = phpn_mkref(base->t == T_OBJECT ? phpn_box() : phpn_dim_append_w(base));
        NEXT();
    }
    CASE(ADDR_PROP) {
        PropSite *s = pc->p;
        Value obj = G(pc->b);
        LN();
        R[pc->a] = phpn_mkref(phpn_prop_w(obj, s->name, s->len, &s->pc, f->cls));
        NEXT();
    }
    CASE(ADDR_AST) {
        LN();
        R[pc->a] = phpn_mkref(lval(f, p_node(pc->p)));
        NEXT();
    }
    CASE(STORE) {
        Value v = G(pc->b);
        if (pc->n && v.t == T_ARRAY) v.a->rc++;
        phpn_assign(R[pc->a].p, v);
        NEXT();
    }
    CASE(STORE_DIM) {
        Value k = G(pc->b), v = G(pc->c);
        if (pc->n && v.t == T_ARRAY) v.a->rc++;
        LN();
        phpn_dim_assign(R[pc->a].p, k, v);
        NEXT();
    }
    CASE(STORE_APPEND) {
        Value v = G(pc->b);
        if (pc->n && v.t == T_ARRAY) v.a->rc++;
        LN();
        phpn_dim_append_assign(R[pc->a].p, v);
        NEXT();
    }
    CASE(ASSIGN_DIM) {
        Value k = G(pc->b), v = G(pc->c);
        if (pc->n && v.t == T_ARRAY) v.a->rc++;
        Value *d = cv_ptr(R, pc->a);
        if (d->t == T_ARRAY && k.t == T_INT && d->a->packed && d->a->rc == 1 && (uint64_t)k.i < d->a->used
            && d->a->e[k.i].val.t != T_REF) {
            Value *e = &d->a->e[k.i].val;
            if (e->t == T_ARRAY && e->a->rc > 1) e->a->rc--;
            *e = v;
        } else {
            LN();
            phpn_dim_assign(d, k, v);
        }
        NEXT();
    }
    CASE(APPEND) {
        Value v = G(pc->b);
        if (pc->n && v.t == T_ARRAY) v.a->rc++;
        Value *d = cv_ptr(R, pc->a);
        if (d->t == T_ARRAY) {
            PArr *a = d->a;
            if (a->packed && a->rc == 1 && a->used < a->cap && (int64_t)a->used == (a->next_index == INT64_MIN ? 0 : a->next_index)) {
                PHPN_PREFETCH_E(a, a->used, a->cap, 1);
                PEntry *e = &a->e[a->used];
                e->key = phpn_int(a->used);
                e->val = v;
                e->h = 0;
                a->used++;
                a->count++;
                a->next_index = a->used;
                NEXT();
            }
        }
        LN();
        phpn_dim_append_assign(d, v);
        NEXT();
    }
    CASE(FPROP) {
        PropSite *s = pc->p;
        Value obj = G(pc->b);
        int slot;
        if (obj.t == T_OBJECT && phpn_pc_get(&s->pc, obj.o->cls, &slot) && obj.o->props[slot].t != T_UNDEF) R[pc->a] = phpn_pval(obj.o->props[slot]);
        else { LN(); R[pc->a] = phpn_prop_get_slow(obj, s->name, s->len, &s->pc, f->cls); }
        NEXT();
    }
    CASE(FPROPT) {
        PropSite *s = pc->p;
        Value obj = f->this_;
        int slot;
        if (obj.t == T_OBJECT && phpn_pc_get(&s->pc, obj.o->cls, &slot) && obj.o->props[slot].t != T_UNDEF) R[pc->a] = phpn_pval(obj.o->props[slot]);
        else {
            LN();
            if (obj.t != T_OBJECT) err(&cls_Error, "Using $this when not in object context");
            R[pc->a] = phpn_prop_get_slow(obj, s->name, s->len, &s->pc, f->cls);
        }
        NEXT();
    }
    CASE(FPROPQ) {
        PropSite *s = pc->p;
        Value obj = G(pc->b);
        LN();
        R[pc->a] = phpn_prop_get_quiet(obj, s->name, s->len, &s->pc, f->cls);
        NEXT();
    }
    CASE(SETPROP) {
        PropSite *s = pc->p;
        Value obj = G(pc->a), v = G(pc->b);
        if (pc->n && v.t == T_ARRAY) v.a->rc++;
        LN();
        int slot;
        /* a declared property the cache knows (visibility was checked when it was cached): no __set, no readonly */
        if (obj.t == T_OBJECT && phpn_pc_get(&s->pc, obj.o->cls, &slot) && !obj.o->cls->props[slot].readonly) {
            const PPropInfo *pi = &obj.o->cls->props[slot];
            if (pi->ty) v = phpn_prop_check(v, pi->ty, pi->strict, pi->decl->name, pi->name);
            Value *d = &obj.o->props[slot];
            if (d->t == T_UNDEF) *d = PHPN_NULL;
            d = phpn_pslot(d);
            phpn_assign(d, phpn_rchk(d, v, false));
        } else {
            phpn_prop_assign(obj, s->name, s->len, &s->pc, f->cls, v);
        }
        NEXT();
    }
    CASE(SETPROPD) {
        Value obj = G(pc->a), nm = phpn_to_str(G(pc->b)), v = G(pc->c);
        if (pc->n && v.t == T_ARRAY) v.a->rc++;
        LN();
        phpn_prop_assign(obj, nm.s->data, nm.len, NULL, f->cls, v);
        NEXT();
    }
    CASE(ISSETPROP) {
        PropSite *s = pc->p;
        Value obj = G(pc->b);
        LN();
        R[pc->a] = phpn_bool(obj.t == T_OBJECT && phpn_prop_isset(obj, s->name, s->len, NULL, f->cls));
        NEXT();
    }
    CASE(CALL) {
        Value r = vm_call_site(f, pc, &R[pc->b]);
        PUT(pc->a, r);
        NEXT();
    }
    CASE(CALLM) {
        VSite *s = pc->p;
        Value obj = G(pc->c);
        LN();
        Value r;
        const PMethodInfo *m;
        if (obj.t == T_OBJECT && phpn_mc_get(&s->mc, obj.o->cls, &m) && !m->is_static && !m->is_abstract) {
            if (m != s->dm) {
                IFunc *ifn = tramp_ifunc(m->fn);
                s->dm = m;
                s->difn = ifn && !ifn->is_gen && !ifn->is_static && ifn->body.t == T_ARRAY ? ifn : NULL;
            }
            if (s->difn) r = vm_invoke(s->difn, obj, s->difn->cls, obj.o->cls, NULL, pc->n, &R[pc->b], NULL);
            else r = m->fn(obj, obj.o->cls, pc->n, &R[pc->b]);
        }
        else if (obj.t == T_CLOSURE)
            r = vm_closure_call(f, obj, s, pc->n, &R[pc->b]);
        else
            r = phpn_method_call_slow(obj, s->name, s->len, &s->mc, f->cls, pc->n, &R[pc->b]);
        PUT(pc->a, r);
        NEXT();
    }
    CASE(CALLS) {
        LN();
        Value r = vm_static_call(f, pc->p, pc->n, &R[pc->b]);
        PUT(pc->a, r);
        NEXT();
    }
    CASE(NEWOBJ) {
        LN();
        R[pc->a] = phpn_new(site_class(f, pc->p));
        NEXT();
    }
    CASE(CTOR) {
        Value o = R[pc->a];
        PClass *cls = o.o->cls;
        if (cls->ctor) {
            LN();
            VSite *s = pc->p;
            /* an interpreted constructor is entered directly (not through its trampoline) */
            if (cls->ctor != s->ctor) {
                IFunc *ifn = tramp_ifunc(cls->ctor);
                s->ctor = cls->ctor;
                s->difn = ifn && !ifn->is_gen && !ifn->is_static && ifn->body.t == T_ARRAY ? ifn : NULL;
            }
            if (s->difn) vm_invoke(s->difn, o, s->difn->cls, cls, NULL, pc->n, &R[pc->b], NULL);
            else cls->ctor(o, cls, pc->n, &R[pc->b]);
        }
        NEXT();
    }
    CASE(CALLV) {
        Value cal = G(pc->c);
        LN();
        Value r;
        if (cal.t == T_CLOSURE) r = cal.c->fn(cal.c, pc->n, &R[pc->b]);
        else r = phpn_invoke(phpn_resolve_callable(cal), pc->n, &R[pc->b]);
        PUT(pc->a, r);
        NEXT();
    }
    CASE(PREP) {
        Value r;
        if (vm_prep(f, pc, &r)) {
            PUT(pc->a, r);
            JUMP(pc->d);
        }
        NEXT();
    }
    CASE(RET) {
        Value v = G(pc->b);
        if (pc->n && v.t == T_ARRAY) v.a->rc++;
        f->ret = v;
        return ST_RET;
    }
    CASE(AST) { Value v = vm_ast(f, pc, false); PUT(pc->a, v); NEXT(); }
    CASE(ASTQ) { Value v = vm_ast(f, pc, true); PUT(pc->a, v); NEXT(); }
    CASE(ASTS) {
        if (vm_asts(f, pc)) return ST_RET;
        NEXT();
    }
    CASE(ECHO) { phpn_echo(G(pc->b)); NEXT(); }
    CASE(FE_RESET) { vm_fe_reset(f, pc, G(pc->b)); NEXT(); }
    CASE(FE_NEXT) {
        VIter *vi = &f->its[pc->a];
        Value k, v;
        if (vi->it.kind == 1) {
            PArr *a = vi->it.a;
            PHPN_PREFETCH_E(a, vi->it.i, a->used, 0);
            for (;;) {
                if (vi->it.i >= a->used) JUMP(pc->d);
                PEntry *e = &a->e[vi->it.i++];
                if (e->key.t != T_UNDEF) {
                    k = e->key;
                    v = e->val;
                    break;
                }
            }
        } else {
            LN();
            if (!phpn_iter_next(&vi->it, &k, &v)) JUMP(pc->d);
        }
        if (pc->b >= 0) PUT(pc->b, k);
        if (v.t == T_REF) v = *v.p; /* an element that is a reference: its value */
        if (v.t == T_ARRAY) v.a->rc++;
        PUT(pc->c, v);
        NEXT();
    }
    CASE(FE_FREE) { vm_fe_free(f, pc->a); NEXT(); }
    CASE(FE_RESET_REF) {
        if (!vm_fe_reset_ref(f, pc)) JUMP(pc->d);
        NEXT();
    }
    CASE(FE_NEXT_REF) {
        if (!vm_fe_next_ref(f, pc)) JUMP(pc->d);
        NEXT();
    }
    CASE(FE_UNREF) {
        Value *r = &R[pc->a];
        if (r->t == T_REF) {
            Value v = *r->p;
            if (v.t == T_ARRAY) v.a->rc++;
            ref_unbind(r->p);
            *r = v;
        }
        NEXT();
    }
    CASE(TRY) {
        TryInfo *ti = pc->p;
        int st = vm_try(f, ti);
        if (st == ST_RET) return ST_RET;
        if (st == ST_LEAVE) {
            if (--f->leave_n > 0) return ST_LEAVE;
            JUMP(f->leave_to);
        }
        JUMP(ti->end);
    }
    CASE(TRY_END) return ST_END;
    CASE(LEAVE) {
        f->leave_n = pc->n;
        f->leave_to = pc->d;
        return ST_LEAVE;
    }
    CASE(THROW) {
        Value v = G(pc->b);
        LN();
        phpn_throw(v);
    }
    CASE(CLOSURE) {
        LN();
        Value v = ev_closure(f, p_node(pc->p));
        PUT(pc->a, v);
        NEXT();
    }
    CASE(YIELD) {
        if (!f->gen) {
            LN();
            err(&cls_Error, "The \"yield\" expression can only be used inside a function");
        }
        Value v = G(pc->c);
        if (pc->n && v.t == T_ARRAY) v.a->rc++;
        LN();
        PGen *g = f->gen;
        if (g->step) {
            if (pc->b >= 0) {
                Value k = G(pc->b);
                if (k.t == T_INT && k.i > g->largest_key) g->largest_key = k.i;
                g->cur_key = k;
            } else {
                g->cur_key = phpn_int(++g->largest_key);
            }
            g->cur_val = v;
            g->sent = PHPN_NULL;
            VGen *vg = (VGen *)f;
            vg->pc = (int)(pc - base) + 1;
            vg->dst = pc->a;
            return ST_YIELD;
        }
        Value r = pc->b >= 0 ? phpn_gen_yield(g, G(pc->b), v) : phpn_gen_yield_auto(g, v);
        PUT(pc->a, r);
        NEXT();
    }
    CASE(YIELDFROM) {
        if (!f->gen) {
            LN();
            err(&cls_Error, "The \"yield\" expression can only be used inside a function");
        }
        Value v = G(pc->b);
        LN();
        Value r = phpn_gen_yield_from(f->gen, v);
        PUT(pc->a, r);
        NEXT();
    }
    CASE(SILENCE) { R[pc->a] = phpn_int(phpn_silence++); NEXT(); }
    CASE(UNSILENCE) { phpn_silence = (int)R[pc->b].i; NEXT(); }
    CASE(GLOBAL) {
        Value *r = &R[pc->a];
        if (r->t == T_ARRAY && r->a->rc > 1) r->a->rc--;
        *r = phpn_mkref(global_box(code->names[pc->a]));
        NEXT();
    }
    CASE(CONST) {
        KSite *k = pc->p;
        if (k->ok) R[pc->a] = k->val;
        else { LN(); R[pc->a] = const_site(f, k); }
        NEXT();
    }
    CASE(CCONST) { LN(); R[pc->a] = cconst_fetch(f, pc->p); NEXT(); }
    CASE(SPROP) { LN(); R[pc->a] = *static_prop_ptr(f, p_node(pc->p)); NEXT(); }
    CASE(INSTANCEOF) {
        Value v = G(pc->b);
        LN();
        PUT(pc->a, phpn_bool(instance_of(f, v, FLD(p_node(pc->p), Instanceof_, class))));
        NEXT();
    }
    CASE(CLONE) { Value v = G(pc->b); LN(); R[pc->a] = phpn_clone(v); NEXT(); }
    CASE(MATCH_ERR) { Value v = G(pc->b); LN(); phpn_match_error(v); }

#if !(defined(__GNUC__) && !defined(PHPN_VM_SWITCH))
    }
    return ST_END;
#endif
#undef G
#undef PUT
#undef CASE
#undef DISPATCH
#undef NEXT
#undef JUMP
}

/* ---- frames ---- */

__attribute__((noinline)) static void vm_params(Frame *fr, IFunc *fn, Code *c, int argc, Value *argv) {
    Value *R = fr->R;
    if (argc < fn->required) {
        int passed = 0;
        for (int k = 0; k < argc; k++) if (argv[k].t != T_UNDEF) passed++;
        err(&cls_ArgumentCountError, "Too few arguments to function %s(), %d passed and %s %d expected", fn->name, passed,
            fn->required == fn->nparams ? "exactly" : "at least", fn->required);
    }
    for (int i = 0; i < c->nparams; i++) {
        VParam *p = &c->params[i];
        if (p->variadic) {
            Value rest = phpn_arr(8);
            for (int k = i; k < argc; k++) {
                Value v = argv[k];
                if (v.t == T_ARRAY && v.len == PHPN_NAMED_BAG) {
                    for (uint32_t j = 0; j < v.a->used; j++)
                        if (v.a->e[j].key.t != T_UNDEF) phpn_arr_set(rest.a, v.a->e[j].key, v.a->e[j].val);
                    continue;
                }
                if (v.t == T_UNDEF) continue;
                if (p->byref && v.t == T_REF) phpn_arr_push(rest.a, v); /* the element shares the caller's variable */
                else phpn_arr_push(rest.a, phpn_copy(phpn_deref(v)));
            }
            R[p->cv] = rest;
            break;
        }
        if (i < argc && argv[i].t != T_UNDEF) {
            if (p->byref && argv[i].t == T_REF) R[p->cv] = argv[i];
            else {
                Value v = argv[i];
                if (v.t == T_REF) v = *v.p;
                if (v.t == T_ARRAY) v.a->rc++;
                if (p->type.t == T_STRING) {
                    const PType *t = fn->ptypes[i];
                    if (!t) {
                        Value d = p->has_default ? (p->const_default ? PHPN_NULL : p->def) : PHPN_NULL;
                        bool null_default = p->has_default && ((p->const_default && p->def.t == T_NULL) || (!p->const_default && kind(d) == K_NullLit));
                        t = build_type(p->type, fn->cls, null_default);
                        if (!t) t = (const PType *)(intptr_t)1;
                        fn->ptypes[i] = t;
                    }
                    if (t != (const PType *)(intptr_t)1) v = phpn_param(v, t, false, fn->name, i + 1, p->cname, 0);
                }
                R[p->cv] = v;
            }
        } else {
            if (!p->has_default)
                err(&cls_ArgumentCountError, "Too few arguments to function %s(), %d passed and exactly %d expected", fn->name, argc, fn->nparams);
            R[p->cv] = p->const_default ? p->def : phpn_copy(ev(fr, p->def));
        }
        if (p->promote.t == T_INT && p->promote.i != 0 && fr->this_.t == T_OBJECT) {
            Value v = R[p->cv];
            if (v.t == T_REF) v = *v.p;
            phpn_prop_assign(fr->this_, p->name.s->data, p->name.len, NULL, fr->cls, phpn_copy(v));
        }
    }
}

/* the usual call: as many arguments as parameters, none skipped (named arguments), no by-reference, variadic or
 * promoted parameter, the types of the typed ones already built: bound here; otherwise (false) by vm_params() */
static inline bool vm_params_fast(IFunc *fn, Code *c, Value *R, int argc, Value *argv) {
    if (!c->plain_params || argc != c->nparams) return false;
    for (int i = 0; i < argc; i++) {
        if (argv[i].t == T_UNDEF) return false;
        if (c->params[i].type.t == T_STRING && !fn->ptypes[i]) return false;
    }
    for (int i = 0; i < argc; i++) {
        Value v = argv[i];
        if (v.t == T_REF) v = *v.p;
        if (v.t == T_ARRAY) v.a->rc++;
        const PType *t = c->params[i].type.t == T_STRING ? fn->ptypes[i] : NULL;
        if (t && t != (const PType *)(intptr_t)1) v = phpn_param(v, t, false, fn->name, i + 1, c->params[i].cname, 0);
        R[c->params[i].cv] = v;
    }
    return true;
}

__attribute__((noinline)) static void vm_captures(Frame *fr, IFunc *fn, Code *c, PClosure *clo) {
    Value *R = fr->R;
    for (int k = 0; k < c->ncap && k + 1 < clo->n; k++) {
        Value v = clo->cap[k + 1];
        if (v.t == T_UNDEF) continue;
        if (v.t == T_REF && fn->arrow.t == T_NULL) R[c->capcv[k]] = v;
        else {
            if (v.t == T_REF) v = *v.p;
            if (v.t == T_ARRAY) v.a->rc++;
            R[c->capcv[k]] = v;
        }
    }
}

VM_HOT static Value vm_invoke(IFunc *fn, Value this_, PClass *cls, PClass *called, PClosure *clo, int argc, Value *argv, PGen *gen) {
    Code *c = fn->code ? fn->code : compile_func(fn);
    Value *R = __builtin_alloca(sizeof(Value) * (size_t)c->nregs);
    for (int i = 0; i < c->ncv; i++) R[i].t = T_UNDEF;
    /* a few constants: a plain loop (memcpy() into alloca()'d memory is a call to __memcpy_chk with _FORTIFY_SOURCE) */
    for (int i = 0, k = c->kbase; i < c->nconst; i++) R[k + i] = c->consts[i];
    /* every field set one by one: a memset of the frame (rep stos) was a quarter of the cost of a call */
    Frame fr;
    fr.nv = fr.cv = 0;
    fr.vn = NULL;
    fr.vb = NULL;
    fr.this_ = this_.t == T_OBJECT ? this_ : PHPN_NULL;
    fr.cls = cls;
    fr.called = called ? called : cls;
    fr.fn = fn;
    fr.clo = clo;
    fr.gen = gen;
    fr.ext = NULL;
    fr.argc = argc;
    fr.argv = argv;
    fr.ctl = fr.lv = 0;
    fr.ret = PHPN_NULL;
    fr.code = c;
    fr.R = R;
    fr.leave_n = fr.leave_to = 0;
    fr.pending = NULL;
    fr.main_prev = NULL;
    fr.its = c->niter ? __builtin_alloca(sizeof(VIter) * (size_t)c->niter) : NULL;
    if (fr.its) memset(fr.its, 0, sizeof(VIter) * (size_t)c->niter);
    int depth = gen ? -1 : phpn_frame_push(&fn->fi, phpn_line);
    if (clo) vm_captures(&fr, fn, c, clo);
    if (!vm_params_fast(fn, c, R, argc, argv)) vm_params(&fr, fn, c, argc, argv);
    vm_exec(&fr, 0);
    if (depth >= 0) phpn_frame_pop(&depth);
    return fr.ret;
}

static bool vm_gen_step(PGen *g) {
    VGen *vg = g->vm;
    int start = 0;
    if (!vg) {
        PClosure *clo = g->closure;
        IFunc *fn = (IFunc *)(intptr_t)clo->cap[0].i;
        Code *c = fn->code ? fn->code : compile_func(fn);
        size_t sz = sizeof(VGen) + sizeof(Value) * (size_t)c->nregs + sizeof(VIter) * (size_t)c->niter;
        char *blk = phpn_alloc_atomic(sz);
        memset(blk, 0, sz);
        vg = (VGen *)blk;
        Value *R = (Value *)(blk + sizeof(VGen));
        for (int i = 0; i < c->ncv; i++) R[i].t = T_UNDEF;
        for (int i = 0, k = c->kbase; i < c->nconst; i++) R[k + i] = c->consts[i];
        Frame *fr = &vg->fr;
        fr->this_ = g->this_.t == T_OBJECT ? g->this_ : PHPN_NULL;
        fr->cls = clo->scope;
        fr->called = g->called ? g->called : clo->scope;
        if (!fr->called) fr->called = fr->cls;
        fr->fn = fn;
        fr->clo = fn->is_closure ? clo : NULL;
        fr->gen = g;
        fr->argc = g->argc;
        fr->argv = g->argv;
        fr->ret = PHPN_NULL;
        fr->code = c;
        fr->R = R;
        fr->its = c->niter ? (VIter *)(R + c->nregs) : NULL;
        g->vm = vg;
        g->sp = blk;
        g->stack_top = blk + sz;
        if (fr->clo) vm_captures(fr, fn, c, fr->clo);
        vm_params(fr, fn, c, g->argc, g->argv); /* once per generator: vm_params_fast() stays inlined in vm_invoke() */
    } else {
        Value sent = g->sent;
        g->sent = PHPN_NULL;
        if (vg->dst >= 0) {
            if (vg->dst < vg->fr.code->ncv) cv_put(vg->fr.R, vg->dst, sent);
            else vg->fr.R[vg->dst] = sent;
        }
        if (g->throw_in) {
            g->throw_in = false;
            Value e = g->pending_throw;
            g->pending_throw = PHPN_NULL;
            phpn_throw(e);
        }
        start = vg->pc;
    }
    if (vm_exec(&vg->fr, start) == ST_YIELD) return true;
    g->retval = vg->fr.ret;
    g->vm = NULL;
    g->sp = g->stack_top = NULL;
    return false;
}

/* top-level code (eval(), included files) in the scope `sc`: its variables are the scope's; the ones it creates are
 * handed to the scope when it ends */
static void vm_export(Frame *fr, PhpnScope *sc) {
    Code *c = fr->code;
    for (int i = 0; i < c->ncv; i++) {
        if (!fr->pending[i] || fr->R[i].t == T_UNDEF) continue;
        Value *box;
        if (fr->R[i].t == T_REF) box = fr->R[i].p;
        else {
            box = phpn_box();
            *box = fr->R[i];
        }
        dynvar_put(sc, c->names[i], box);
    }
}

static Value vm_run_top(Code *c, Frame *fr, PhpnScope *sc) {
    Value *R = __builtin_alloca(sizeof(Value) * (size_t)c->nregs);
    uint8_t *pending = __builtin_alloca((size_t)c->ncv + 1);
    bool main = false;
    for (int j = 0; g_main_dyn && sc && j < sc->n; j++)
        if (!sc->names[j][0] && sc->ptrs[j] == g_main_dyn) main = true;
    for (int i = 0; i < c->ncv; i++) {
        R[i].t = T_UNDEF;
        pending[i] = 0;
        Value nm = c->names[i];
        Value *b = NULL;
        for (int j = 0; sc && j < sc->n; j++) {
            const char *s = sc->names[j];
            if (s[0] && strlen(s) == nm.len && memcmp(s, nm.s->data, nm.len) == 0) { b = sc->ptrs[j]; break; }
        }
        if (!b && sc) b = dynvar(sc, nm.s->data, nm.len, false);
        if (!b && main) b = compiled_global(nm); /* a global only the program's functions use */
        if (b) R[i] = phpn_mkref(b);
        else pending[i] = 1;
    }
    memcpy(R + c->kbase, c->consts, sizeof(Value) * (size_t)c->nconst);
    fr->code = c;
    fr->R = R;
    fr->pending = pending;
    fr->its = c->niter ? __builtin_alloca(sizeof(VIter) * (size_t)c->niter) : NULL;
    if (fr->its) memset(fr->its, 0, sizeof(VIter) * (size_t)c->niter);
    if (!sc) {
        vm_exec(fr, 0);
        return fr->ret;
    }
    if (main) {
        fr->main_prev = g_main_frames;
        g_main_frames = fr;
    }
    PTry tr;
    PHPN_TRY(tr);
    if (PHPN_SETJMP(tr.jb) != 0) {
        phpn_try_top = tr.prev;
        Value ex = phpn_exception;
        if (main) g_main_frames = fr->main_prev;
        vm_export(fr, sc);
        phpn_throw(ex);
    }
    vm_exec(fr, 0);
    phpn_try_top = tr.prev;
    if (main) g_main_frames = fr->main_prev;
    vm_export(fr, sc);
    return fr->ret;
}

static CallSite *resolve_call_soft(Value n) {
    CallSite *cs = side_get(n, TAG_CALL);
    if (cs) return cs;
    Value names[2] = {FLD(n, Call, name), FLD(n, Call, fallback)};
    for (int k = 0; k < 2; k++) {
        Value nm = names[k];
        if (nm.t != T_STRING) continue;
        const char *s = nm.s->data;
        size_t len = nm.len;
        if (len && s[0] == '\\') { s++; len--; }
        if (func_lookup_interp(s, len)) return resolve_call(n);
        if (is_intrinsic(lower(phpn_str(s, len)))) return resolve_call(n);
        if (func_lookup_compiled(s, len) >= 0) return resolve_call(n);
    }
    return NULL;
}

/* ===================== declarations ===================== */

static IFunc *declare_function(Value decl) {
    Value name = FLD(decl, FunctionDecl, name);
    Value lc = lower(name);
    if (func_lookup_interp(lc.s->data, lc.len) || func_lookup_compiled(lc.s->data, lc.len) >= 0)
        err(&cls_Error, "Cannot redeclare function %.*s()", (int)name.len, name.s->data);
    IFunc *fn = new_ifunc(decl, FLD(decl, FunctionDecl, params), FLD(decl, FunctionDecl, body), cstr(name), NULL);
    Value cap = phpn_int((int64_t)(intptr_t)fn);
    Value cl = phpn_closure_new(interp_func_entry, fn->name, 1, &cap);
    fn->callable = cl.c;
    phpn_arr_set(g_funcs.a, lc, cl);
    side_put(decl, TAG_DECLARED, (void *)1);
    return fn;
}

static PParamInfo *param_infos(Value params) {
    uint32_t n = count_of(params);
    if (!n) return NULL;
    PParamInfo *pi = phpn_alloc(sizeof(PParamInfo) * n);
    uint32_t i = 0;
    EACH(params, p) {
        pi[i].name = cstr(FLD(p, Param, name));
        pi[i].flags = (FLD(p, Param, default).t != T_NULL ? PARAM_OPTIONAL : 0) | (flag(FLD(p, Param, variadic)) ? PARAM_VARIADIC : 0)
            | (flag(FLD(p, Param, byRef)) ? PARAM_BYREF : 0);
        /* a default is an expression here: recorded as "u" (Reflection reports null) after the type */
        Value ty = FLD(p, Param, type);
        bool def = FLD(p, Param, default).t != T_NULL;
        if (def) {
            pi[i].flags |= PARAM_DEFAULT;
            pi[i].type = cstr(phpn_concat(ty.t == T_STRING ? ty : phpn_str("", 0), phpn_str("\0u", 2)));
        } else pi[i].type = ty.t == T_STRING ? cstr(ty) : NULL;
        i++;
    }
    return pi;
}

/* constants a class declares (looked up by phpn_class_const when its compiled table has no entry) */
static bool class_const_hook(PClass *cls, const char *name, Value *out) {
    for (PClass *c = cls; c; c = c->parent) {
        PClass *cands[1 + 64];
        int nc = 0;
        cands[nc++] = c;
        for (int i = 0; i < c->n_ifaces && nc < 65; i++) cands[nc++] = c->ifaces[i];
        for (int k = 0; k < nc; k++) {
            PClass *x = cands[k];
            if (!(x->flags & CLS_INTERP)) continue;
            IClass *ic = (IClass *)x;
            Value key = phpn_str_cstr(name);
            Value *v = phpn_arr_lookup(ic->consts.a, key);
            if (v) { *out = *v; return true; }
            Value *nd = phpn_arr_lookup(ic->const_nodes.a, key);
            if (nd) {
                Frame fr;
                frame_init(&fr);
                fr.cls = x;
                fr.called = x;
                Value val = ev(&fr, FLD(*nd, ClassConst, value));
                phpn_arr_set(ic->consts.a, key, val);
                *out = val;
                return true;
            }
        }
    }
    return false;
}

/* default property values of an interpreted class (constant expressions, evaluated once) */
static void ensure_defaults(IClass *ic) {
    if (ic->defaults_ready) return;
    Frame fr;
    frame_init(&fr);
    fr.cls = &ic->cls;
    fr.called = &ic->cls;
    ic->default_vals = phpn_alloc(sizeof(Value) * (size_t)(ic->n_own + 1));
    for (int i = 0; i < ic->n_own; i++) {
        Value d = ic->own_defaults[i];
        if (d.t != T_NULL) ic->default_vals[i] = ev(&fr, d);
        else if (ic->own_typed[i]) ic->default_vals[i] = (Value){.t = T_UNDEF};
        else ic->default_vals[i] = PHPN_NULL;
    }
    ic->defaults_ready = true;
}

static void init_for(PClass *c, Value *p) {
    if (!(c->flags & CLS_INTERP)) {
        if (c->init_props) c->init_props(p);
        return;
    }
    IClass *ic = (IClass *)c;
    if (c->parent) init_for(c->parent, p);
    ensure_defaults(ic);
    for (int i = 0; i < ic->n_own; i++) p[ic->own_slots[i]] = phpn_copy(ic->default_vals[i]);
}

/* PClass.init_props of every interpreted class: the object (and so its class) is found from the property array */
static void interp_init_props(Value *p) {
    PObj *o = (PObj *)((char *)p - offsetof(PObj, props));
    init_for(o->cls, p);
}

static Value abstract_tramp(Value self, PClass *called, int argc, Value *argv) {
    (void)self; (void)argc; (void)argv;
    phpn_throwf(&cls_Error, "Cannot call abstract method %s", called ? called->name : "");
}

static void add_iface(PClass ***list, int *n, int *cap, PClass *i) {
    for (int k = 0; k < *n; k++) if ((*list)[k] == i) return;
    if (*n == *cap) {
        int nc = *cap ? *cap * 2 : 8;
        PClass **l = phpn_alloc(sizeof(PClass *) * (size_t)nc);
        if (*n) memcpy(l, *list, sizeof(PClass *) * (size_t)*n);
        *list = l;
        *cap = nc;
    }
    (*list)[(*n)++] = i;
}

/* the members a class takes from the traits it uses (only traits declared by interpreted code: compiled traits have
 * no run-time form) */
static void trait_members(Value decl, Value *props, Value *methods, Value *consts) {
    EACH(FLD(decl, ClassDecl, traits), tn) {
        PClass *t = phpn_class_lookup(tn.s->data, tn.len, true);
        if (!(t->flags & CLS_INTERP) || !(t->flags & CLS_TRAIT))
            err(&cls_Error, "eval(): class %s uses the compiled trait %s, which interpreted code cannot use",
                cstr(FLD(decl, ClassDecl, name)), t->name);
        Value td = ((IClass *)t)->decl;
        Value p2 = phpn_arr(4), m2 = phpn_arr(4), c2 = phpn_arr(4);
        trait_members(td, &p2, &m2, &c2);
        EACH(FLD(td, ClassDecl, props), x) phpn_arr_push(p2.a, x);
        EACH(FLD(td, ClassDecl, methods), x) phpn_arr_push(m2.a, x);
        EACH(FLD(td, ClassDecl, consts), x) phpn_arr_push(c2.a, x);
        EACH(p2, x) phpn_arr_push(props->a, x);
        EACH(m2, x) phpn_arr_push(methods->a, x);
        EACH(c2, x) phpn_arr_push(consts->a, x);
    }
}

static PClass *declare_class(Frame *f, Value decl) {
    (void)f;
    Value name = FLD(decl, ClassDecl, name);
    int dflags = (int)FLD(decl, ClassDecl, flags).i;
    if (dflags & 32) err(&cls_Error, "eval(): enums are not supported by the interpreter (%s)", cstr(name));
    const char *cname = name.len > 0 && memchr(name.s->data, 0, name.len) ? cdup(name.s->data, strlen(name.s->data)) : cstr(name);
    size_t cnlen = strlen(cname);
    if (phpn_class_find(cname, cnlen)) err(&cls_Error, "Cannot declare class %s, because the name is already in use", cname);
    IClass *ic = phpn_alloc(sizeof(IClass));
    keep_alive(ic);
    PClass *c = &ic->cls;
    ic->decl = decl;
    ic->consts = phpn_arr(4);
    ic->const_nodes = phpn_arr(4);
    c->name = cname;
    c->flags = CLS_INTERP | ((dflags & 1) ? CLS_ABSTRACT : 0) | ((dflags & 2) ? CLS_INTERFACE | CLS_ABSTRACT : 0) | ((dflags & 4) ? CLS_FINAL : 0)
        | ((dflags & 16) ? CLS_TRAIT | CLS_ABSTRACT : 0);
    Value parent = FLD(decl, ClassDecl, parent);
    PClass *pc = NULL;
    if (parent.t == T_STRING) {
        pc = phpn_class_lookup(parent.s->data, parent.len, false);
        if (!pc) err(&cls_Error, "Class \"%.*s\" not found", (int)parent.len, parent.s->data);
        if (pc->flags & CLS_INTERFACE) err(&cls_Error, "Class %s cannot extend interface %s", cname, pc->name);
        if (pc->flags & CLS_FINAL) err(&cls_Error, "Class %s cannot extend final class %s", cname, pc->name);
        if (pc->flags & CLS_TRAIT) err(&cls_Error, "Class %s cannot extend trait %s", cname, pc->name);
        c->parent = pc;
    }
    /* interfaces: the parent's, the declared ones and theirs */
    PClass **ifs = NULL;
    int nif = 0, cif = 0;
    if (pc) for (int i = 0; i < pc->n_ifaces; i++) add_iface(&ifs, &nif, &cif, pc->ifaces[i]);
    EACH(FLD(decl, ClassDecl, interfaces), in) {
        PClass *i = phpn_class_lookup(in.s->data, in.len, false);
        if (!i) err(&cls_Error, "Interface \"%.*s\" not found", (int)in.len, in.s->data);
        add_iface(&ifs, &nif, &cif, i);
        for (int k = 0; k < i->n_ifaces; k++) add_iface(&ifs, &nif, &cif, i->ifaces[k]);
    }
    c->ifaces = ifs;
    c->n_ifaces = nif;

    Value own_props = phpn_arr(8), own_methods = phpn_arr(8), own_consts = phpn_arr(4);
    trait_members(decl, &own_props, &own_methods, &own_consts);
    EACH(FLD(decl, ClassDecl, props), x) phpn_arr_push(own_props.a, x);
    EACH(FLD(decl, ClassDecl, methods), x) phpn_arr_push(own_methods.a, x);
    EACH(FLD(decl, ClassDecl, consts), x) phpn_arr_push(own_consts.a, x);

    /* instance properties: the parent's slots first, then the new ones */
    int np = pc ? pc->n_props : 0;
    int capp = np + (int)count_of(own_props) + 16;
    PPropInfo *props = phpn_alloc(sizeof(PPropInfo) * (size_t)capp);
    if (np) memcpy(props, pc->props, sizeof(PPropInfo) * (size_t)np);
    ic->own_slots = phpn_alloc(sizeof(int) * (size_t)capp);
    ic->own_defaults = phpn_alloc(sizeof(Value) * (size_t)capp);
    ic->own_typed = phpn_alloc((size_t)capp);
    PStaticInfo *statics = phpn_alloc(sizeof(PStaticInfo) * (size_t)((pc ? pc->n_statics : 0) + (int)count_of(own_props) + 1));
    int ns = 0;
    if (pc) for (int i = 0; i < pc->n_statics; i++) statics[ns++] = pc->statics[i];
    Value static_inits = phpn_arr(4);
    /* constructor property promotion */
    Value promoted = phpn_arr(4);
    EACH(own_methods, m) {
        if (seqi(FLD(m, MethodDecl, name), "__construct")) {
            EACH(FLD(m, MethodDecl, params), p) {
                Value pr = FLD(p, Param, promote);
                if (pr.t == T_INT && pr.i) phpn_arr_push(promoted.a, p);
            }
        }
    }
    for (int pass = 0; pass < 2; pass++) {
        Value list = pass == 0 ? own_props : promoted;
        EACH(list, pd) {
            Value pname = pass == 0 ? FLD(pd, PropDecl, name) : FLD(pd, Param, name);
            int vis = pass == 0 ? (int)FLD(pd, PropDecl, vis).i : (int)FLD(pd, Param, promote).i;
            Value type = pass == 0 ? FLD(pd, PropDecl, type) : FLD(pd, Param, type);
            bool ro = pass == 0 ? flag(FLD(pd, PropDecl, readonly)) : flag(FLD(pd, Param, promoteReadonly));
            if (pass == 0 && flag(FLD(pd, PropDecl, static))) {
                Value *slot = phpn_box();
                keep_alive(slot);
                int at = -1;
                for (int i = 0; i < ns; i++) if (seq(pname, statics[i].name)) at = i;
                if (at < 0) at = ns++;
                statics[at].name = cstr(pname);
                statics[at].slot = slot;
                statics[at].vis = vis ? vis : VIS_PUBLIC;
                statics[at].decl = c;
                statics[at].def = NULL;
                statics[at].ord = 0;
                Value d = FLD(pd, PropDecl, default);
                if (d.t != T_NULL) {
                    Value pair = phpn_arr(2);
                    phpn_arr_push(pair.a, phpn_int((int64_t)(intptr_t)slot));
                    phpn_arr_push(pair.a, d);
                    phpn_arr_push(static_inits.a, pair);
                }
                continue;
            }
            int slot = -1;
            for (int i = 0; i < np; i++)
                if (props[i].len == pname.len && memcmp(props[i].name, pname.s->data, pname.len) == 0 && props[i].vis != VIS_PRIVATE) slot = i;
            if (slot < 0) slot = np++;
            props[slot].name = cstr(pname);
            props[slot].len = pname.len;
            props[slot].vis = vis ? vis : VIS_PUBLIC;
            props[slot].decl = c;
            props[slot].readonly = ro;
            props[slot].type = type.t == T_STRING ? cstr(type) : NULL;
            props[slot].ty = NULL;
            props[slot].strict = false;
            /* PHP 8.4: set visibility (a public readonly property is protected(set)); hooks are wired below */
            Value sv = pass == 0 ? FLD(pd, PropDecl, setVis) : FLD(pd, Param, promoteSetVis);
            int set_vis = sv.t == T_INT && sv.i ? (int)sv.i : (ro && props[slot].vis == VIS_PUBLIC ? VIS_PROTECTED : 0);
            props[slot].set_vis = set_vis != props[slot].vis ? set_vis : 0;
            bool virt = flag(pass == 0 ? FLD(pd, PropDecl, virtual) : FLD(pd, Param, virtual));
            props[slot].pflags = virt ? PF_VIRTUAL : 0;
            props[slot].get = props[slot].set = NULL;
            int k = ic->n_own++;
            ic->own_slots[k] = slot;
            ic->own_defaults[k] = pass == 0 ? FLD(pd, PropDecl, default) : PHPN_NULL;
            ic->own_typed[k] = type.t == T_STRING || virt;
            if (pass == 1) ic->own_typed[k] = true; /* set by the constructor */
        }
    }
    c->props = props;
    c->n_props = np;
    c->init_props = interp_init_props;
    c->statics = statics;
    c->n_statics = ns;

    /* methods: the parent's, overridden or extended by the class's own */
    int nm = pc ? pc->n_methods : 0;
    PMethodInfo *methods = phpn_alloc(sizeof(PMethodInfo) * (size_t)(nm + (int)count_of(own_methods) + 1));
    if (nm) memcpy(methods, pc->methods, sizeof(PMethodInfo) * (size_t)nm);
    EACH(own_methods, md) {
        Value mname = FLD(md, MethodDecl, name);
        Value body = FLD(md, MethodDecl, body);
        bool is_static = flag(FLD(md, MethodDecl, static));
        bool is_abstract = flag(FLD(md, MethodDecl, abstract)) || body.t == T_NULL;
        int at = -1;
        for (int i = 0; i < nm; i++)
            if (strlen(methods[i].name) == mname.len && strncasecmp(methods[i].name, mname.s->data, mname.len) == 0) at = i;
        if (at < 0) at = nm++;
        size_t fl = strlen(cname) + mname.len + 3;
        char *full = phpn_alloc_atomic(fl);
        snprintf(full, fl, "%s::%.*s", cname, (int)mname.len, mname.s->data);
        IFunc *fn = new_ifunc(md, FLD(md, MethodDecl, params), body, full, c);
        fn->fi.fn = cstr(mname);
        fn->fi.type = is_static ? "::" : "->";
        fn->is_static = is_static;
        fn->pinfo = param_infos(fn->params);
        methods[at].name = cstr(mname);
        methods[at].fn = is_abstract ? abstract_tramp : method_slot(fn);
        methods[at].vis = (int)FLD(md, MethodDecl, vis).i;
        methods[at].decl = c;
        methods[at].is_static = is_static;
        methods[at].is_abstract = is_abstract;
        methods[at].params = fn->pinfo;
        methods[at].n_params = fn->nparams;
        methods[at].ret_type = FLD(md, MethodDecl, returnType).t == T_STRING ? cstr(FLD(md, MethodDecl, returnType)) : NULL;
    }
    c->methods = methods;
    c->n_methods = nm;
    /* property hooks: the methods "$name::get" / "$name::set" of the class that declares the property */
    for (int i = 0; i < np; i++) {
        PPropInfo *pp = &props[i];
        if (pp->decl != c) continue;
        char hn[256];
        for (int g = 0; g < 2; g++) {
            int hl = snprintf(hn, sizeof hn, "$%s::%s", pp->name, g ? "set" : "get");
            const PMethodInfo *hm = hl < (int)sizeof hn ? phpn_find_method(c, hn, (size_t)hl) : NULL;
            if (!hm || hm->is_abstract) continue;
            if (g) { pp->set = hm->fn; pp->pflags |= PF_SET; }
            else { pp->get = hm->fn; pp->pflags |= PF_GET; }
        }
    }
    const PMethodInfo *m;
    c->ctor = (m = phpn_find_method(c, "__construct", 11)) && !m->is_abstract ? m->fn : NULL;
    c->tostring = (m = phpn_find_method(c, "__tostring", 10)) && !m->is_abstract ? m->fn : NULL;
    c->clone_hook = (m = phpn_find_method(c, "__clone", 7)) && !m->is_abstract ? m->fn : NULL;
    c->dtor = (m = phpn_find_method(c, "__destruct", 10)) && !m->is_abstract ? m->fn : NULL;
    if (c->dtor) c->flags |= CLS_EAGER_DTOR;

    /* constants: the parent's and the interfaces' compiled tables; the class's own through class_const_hook */
    int ncst = (pc ? pc->n_consts : 0);
    for (int i = 0; i < nif; i++) ncst += ifs[i]->n_consts;
    PConstInfo *consts = phpn_alloc(sizeof(PConstInfo) * (size_t)(ncst + 1));
    int k2 = 0;
    if (pc) for (int i = 0; i < pc->n_consts; i++) consts[k2++] = pc->consts[i];
    for (int i = 0; i < nif; i++) for (int j = 0; j < ifs[i]->n_consts; j++) consts[k2++] = ifs[i]->consts[j];
    c->consts = consts;
    c->n_consts = k2;
    EACH(own_consts, cd) phpn_arr_set(ic->const_nodes.a, FLD(cd, ClassConst, name), cd);

    phpn_class_alias_add(cname, cnlen, c);
    side_put(decl, TAG_DECLARED, c);

    /* static properties get their values now (they may use the class's constants) */
    if (count_of(static_inits)) {
        Frame fr;
        frame_init(&fr);
        fr.cls = c;
        fr.called = c;
        EACH(static_inits, pair) {
            Value *slot = (Value *)(intptr_t)item(pair, 0).i;
            *slot = ev(&fr, item(pair, 1));
        }
    }
    return c;
}

/* functions and classes of the top level are declared before the code runs (classes whose parent and interfaces
 * exist already), as PHP does */
static void hoist(Frame *f, Value stmts) {
    EACH(stmts, s) {
        if (kind(s) == K_FunctionDecl && !side_get(s, TAG_DECLARED)) declare_function(s);
    }
    EACH(stmts, s2) {
        if (kind(s2) != K_ClassDecl || side_get(s2, TAG_DECLARED)) continue;
        bool ready = true;
        Value parent = FLD(s2, ClassDecl, parent);
        if (parent.t == T_STRING && !phpn_class_find(parent.s->data, parent.len)) ready = false;
        EACH(FLD(s2, ClassDecl, interfaces), in) if (!phpn_class_find(in.s->data, in.len)) ready = false;
        EACH(FLD(s2, ClassDecl, traits), tn) if (!phpn_class_find(tn.s->data, tn.len)) ready = false;
        Value name = FLD(s2, ClassDecl, name);
        if (ready && !phpn_class_find(name.s->data, name.len)) declare_class(f, s2);
    }
}

/* ===================== entry points ===================== */

static void intern_tree(Value node) {
    if (node.t == T_ARRAY) {
        for (uint32_t i = 0; i < node.a->used; i++)
            if (node.a->e[i].key.t != T_UNDEF) intern_tree(node.a->e[i].val);
        return;
    }
    int k = kind(node);
    if (k == K_NONE) return;
    switch (k) {
    case K_Variable: intern_field(&FLD(node, Variable, name)); return;
    case K_Param: intern_field(&FLD(node, Param, name)); break;
    case K_ClosureUse: intern_field(&FLD(node, ClosureUse, name)); return;
    case K_CatchClause: intern_field(&FLD(node, CatchClause, var)); break;
    case K_Global_: {
        Value names = FLD(node, Global_, names);
        for (uint32_t i = 0; names.t == T_ARRAY && i < names.a->used; i++) intern_field(&names.a->e[i].val);
        return;
    }
    case K_StaticVar: {
        Value vars = FLD(node, StaticVar, vars);
        for (uint32_t i = 0; vars.t == T_ARRAY && i < vars.a->used; i++) {
            Value pair = vars.a->e[i].val;
            if (pair.t == T_ARRAY && pair.a->used > 0) intern_field(&pair.a->e[0].val);
            if (pair.t == T_ARRAY && pair.a->used > 1) intern_tree(pair.a->e[1].val);
        }
        return;
    }
    }
    PClass *c = node.o->cls;
    for (int i = 0; i < c->n_props; i++) {
        Value v = phpn_pval(node.o->props[i]);
        if (v.t == T_OBJECT || v.t == T_ARRAY) intern_tree(v);
    }
}

static Value parse(Value code) {
    Value *hit = phpn_arr_lookup(g_code_cache.a, code);
    if (hit) return *hit;
    Value arg = code;
    Value stmts = parse_fn(NULL, 1, &arg);
    intern_tree(stmts);
    phpn_arr_set(g_code_cache.a, code, stmts);
    return stmts;
}

static Value interp_eval(Value code, PhpnScope *sc) {
    Value c = phpn_to_str(code);
    int saved_line = phpn_line;
    Value stmts = parse(c);
    Frame fr;
    frame_init(&fr);
    fr.ext = sc;
    if (sc && sc->self.t == T_OBJECT) fr.this_ = sc->self;
    fr.cls = sc ? sc->cls : NULL;
    if (!fr.cls && fr.this_.t == T_OBJECT) fr.cls = fr.this_.o->cls;
    fr.called = fr.this_.t == T_OBJECT ? fr.this_.o->cls : fr.cls;
    hoist(&fr, stmts);
    Value r = vm_run_top(compile_top(stmts), &fr, sc);
    phpn_line = saved_line;
    return r;
}

static Value interp_eval_in(Frame *f, Value code) {
    PhpnScope *sc = frame_scope(f);
    Value r = interp_eval(code, sc);
    frame_scope_done(f, sc);
    return r;
}

static PClosure *func_hook(const char *name, size_t len) { return func_lookup_interp(name, len); }

/* include of a file that was not compiled into the program (a template cache written at run time): interpreted */
static Value include_file(Value p, int kind, PhpnScope *sc) {
    struct stat st;
    if (stat(p.s->data, &st) != 0) return phpn_bool(false);
    static Value seen;  /* include_once: real paths already loaded */
    if (seen.t != T_ARRAY) { seen = phpn_arr(0); phpn_gc_add_root(&seen, sizeof seen); }
    char real[PATH_MAX];
    Value key = realpath(p.s->data, real) ? phpn_str_cstr(real) : p;
    if ((kind & 1) && phpn_arr_lookup(seen.a, key)) return phpn_bool(true);
    phpn_arr_set(seen.a, key, phpn_bool(true));
    FILE *f = fopen(p.s->data, "rb");
    if (f) {
        char *d;
        Value code = phpn_str_alloc((size_t)st.st_size + 2, &d);
        memcpy(d, "?>", 2);
        size_t n = fread(d + 2, 1, (size_t)st.st_size, f);
        fclose(f);
        code.len = (uint32_t)(n + 2);
        Value r = interp_eval(code, sc);
        return r.t == T_NULL ? phpn_int(1) : r;
    }
    return phpn_bool(false);
}


void phpn_interp_init(void) {
    for (int k = 1; k < K_COUNT; k++) {
        char nm[64];
        snprintf(nm, sizeof nm, "Phpn\\Ast\\%s", kind_names[k]);
        PClass *c = phpn_class_find(nm, strlen(nm));
        if (!c) phpn_fatal("eval() interpreter: class %s is missing", nm);
        kind_cls[k] = c;
        c->flags |= k << KIND_SHIFT;
    }
    PClass *node = phpn_class_find("Phpn\\Ast\\Node", 13);
    F_line = -1;
    for (int i = 0; node && i < node->n_props; i++) if (!strcmp(node->props[i].name, "line")) F_line = i;
#define X(c, f)                                                                                                        \
    F_##c##_##f = -1;                                                                                                  \
    for (int i = 0; i < kind_cls[K_##c]->n_props; i++)                                                                 \
        if (!strcmp(kind_cls[K_##c]->props[i].name, #f)) F_##c##_##f = i;                                              \
    if (F_##c##_##f < 0) phpn_fatal("eval() interpreter: %s::$%s is missing", #c, #f);
    FIELDS(X)
#undef X
    int pi = func_lookup_compiled("__phpn_interp_parse", 19);
    if (pi < 0 || F_line < 0) phpn_fatal("eval() interpreter: the parser is missing");
    parse_fn = phpn_func_table[pi].fn;
    /* register the roots before allocating: a collection during the allocations below must see them */
    g_funcs = g_names = g_this = g_globals = g_code_cache = PHPN_NULL;
    phpn_gc_add_root(&g_this, sizeof(Value));
    phpn_gc_add_root(&g_names, sizeof(Value));
    phpn_gc_add_root(&g_funcs, sizeof(Value));
    phpn_gc_add_root(&g_globals, sizeof(Value));
    phpn_gc_add_root(&g_code_cache, sizeof(Value));
    g_funcs = phpn_arr(16);
    g_names = phpn_arr(64);
    g_this = intern(phpn_str("this", 4));
    g_globals = phpn_arr(16);
    for (int i = 0; i < phpn_interp_globals_len; i++)
        if (!phpn_interp_globals[i].name[0])
            g_main_dyn = phpn_interp_globals[i].slot ? phpn_interp_globals[i].slot : *phpn_interp_globals[i].boxed;
    g_code_cache = phpn_arr(16);
    g_magic_empty = PHPN_NULL;
    phpn_gc_add_root(&keep, sizeof keep);
    phpn_gc_add_root(&side, sizeof side);
    phpn_gc_add_root(mslots, sizeof mslots);
    g_lnbase = (int)((unsigned)phpn_interp_file << PHPN_LOC_SHIFT);
    phpn_eval_hook = interp_eval;
    phpn_include_file_hook = include_file;
    phpn_func_hook = func_hook;
    phpn_class_const_hook = class_const_hook;
}
