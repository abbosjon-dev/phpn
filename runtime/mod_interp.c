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
    X(ClassDecl) X(New_) X(PropFetch) X(MethodCall) X(StaticCall) X(StaticPropFetch) X(ClassConstFetch) X(Instanceof_) \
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
    X(MethodDecl, name) X(MethodDecl, params) X(MethodDecl, body) X(MethodDecl, vis) X(MethodDecl, static)             \
    X(MethodDecl, abstract) X(MethodDecl, returnType) X(ClassDecl, traits) X(ClassDecl, name) X(ClassDecl, parent)    \
    X(ClassDecl, interfaces) X(ClassDecl, flags) X(ClassDecl, consts) X(ClassDecl, props) X(ClassDecl, methods)        \
    X(New_, anonClass) X(New_, class) X(New_, args) X(PropFetch, obj) X(PropFetch, name) X(PropFetch, nullsafe)       \
    X(MethodCall, obj) X(MethodCall, name) X(MethodCall, args) X(MethodCall, nullsafe) X(StaticCall, class)           \
    X(StaticCall, name) X(StaticCall, args) X(StaticPropFetch, class) X(StaticPropFetch, name)                        \
    X(ClassConstFetch, class) X(ClassConstFetch, name) X(Instanceof_, expr) X(Instanceof_, class) X(Silence, expr)     \
    X(Clone_, expr) X(Clone_, with) X(Throw_, expr) X(MagicConst, name) X(MagicConst, resolved) X(CatchClause, types)                 \
    X(CatchClause, var) X(CatchClause, body) X(Try_, body) X(Try_, catches) X(Try_, finally) X(Include_, path)        \
    X(Include_, kind) X(Yield_, key) X(Yield_, value) X(YieldFrom, expr)

#define X(c, f) static int F_##c##_##f;
FIELDS(X)
#undef X
static int F_line;

#define FLD(n, c, f) ((n).o->props[F_##c##_##f])
#define KIND_SHIFT 20
static PClass *kind_cls[K_COUNT];

static inline int kind(Value v) { return v.t == T_OBJECT ? (v.o->cls->flags >> KIND_SHIFT) & 0xff : K_NONE; }
static inline int line_of(Value n) { return n.t == T_OBJECT ? (int)n.o->props[F_line].i : 0; }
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
enum { TAG_FN = 1, TAG_CALL, TAG_STATIC, TAG_ANON, TAG_MCACHE, TAG_PCACHE, TAG_DECLARED, TAG_FREE, TAG_PTYPE, TAG_OP };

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

#define CLS_INTERP (1 << 13)

enum { CTL_NONE = 0, CTL_BREAK, CTL_CONTINUE, CTL_RETURN };

#define FRAME_VARS 8
typedef struct Frame {
    int nv, cv;
    Value *vn;           /* variable names */
    Value **vb;          /* their boxes */
    Value vn_in[FRAME_VARS];
    Value *vb_in[FRAME_VARS];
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
} Frame;

static void frame_init(Frame *f) {
    memset(f, 0, offsetof(Frame, vn_in));
    memset((char *)f + offsetof(Frame, vb_in) + sizeof f->vb_in, 0, sizeof *f - offsetof(Frame, vb_in) - sizeof f->vb_in);
    f->vn = f->vn_in;
    f->vb = f->vb_in;
    f->cv = FRAME_VARS;
    f->this_ = PHPN_NULL;
    f->ret = PHPN_NULL;
}

static Value g_funcs;       /* lowercase name => Closure (functions declared by interpreted code) */
static Value g_globals;     /* name => box address (int): globals the compiled program does not have */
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
    if (l) phpn_line = (phpn_interp_file << 24) | l;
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

static void var_bind(Frame *f, Value name, Value *box) {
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

/* variables a compiled scope does not declare (made by extract(), or by interpreted code): the scope's variable
 * named "" holds them (name => reference) — CodeGen::collectScope() declares it in interpreter builds */
static Value *dynvar(PhpnScope *sc, const char *name, size_t len, bool create) {
    if (!sc || len == 0) return NULL;
    for (int i = 0; i < sc->n; i++) {
        if (sc->names[i][0]) continue;
        Value *tab = sc->ptrs[i];
        if (tab->t != T_ARRAY) {
            if (!create) return NULL;
            *tab = phpn_arr(4);
        }
        Value key = phpn_str(name, len);
        Value *hit = phpn_arr_lookup(tab->a, key);
        if (hit && hit->t == T_REF) return hit->p;
        if (!create) return NULL;
        Value *box = phpn_box();
        phpn_arr_set(tab->a, key, phpn_mkref(box));
        return box;
    }
    return NULL;
}

static Value *var_find(Frame *f, Value name) {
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
    Value *b = var_find(f, name);
    if (b) return b;
    /* a new variable of eval()'d or included code lives on in the compiled caller's scope when it can hold it */
    b = f->ext ? dynvar(f->ext, name.s->data, name.len, true) : NULL;
    if (!b) b = phpn_box();
    var_bind(f, name, b);
    return b;
}

static void var_unset(Frame *f, Value name) {
    for (int i = f->nv - 1; i >= 0; i--) {
        if (f->vn[i].s == name.s) {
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
    PhpnScope *sc = phpn_alloc(sizeof(PhpnScope));
    const char **names = phpn_alloc(sizeof(char *) * (size_t)(f->nv + 1));
    Value **ptrs = phpn_alloc(sizeof(Value *) * (size_t)(f->nv + 1));
    for (int i = 0; i < f->nv; i++) {
        names[i] = cstr(f->vn[i]);
        ptrs[i] = f->vb[i];
    }
    sc->n = f->nv;
    sc->names = names;
    sc->ptrs = ptrs;
    sc->self = f->this_.t == T_OBJECT ? f->this_ : (Value){.t = T_UNDEF};
    sc->cls = f->cls;
    return sc;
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
            if (ncls < 8) cls[ncls++] = phpn_class_lookup("Traversable", 11, false);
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
            PClass *c = phpn_class_lookup(p, strlen(p), false);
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
        if (arr.t != T_ARRAY) err(&cls_TypeError, "extract(): Argument #1 ($array) must be of type array, %s given", phpn_type_name(arr));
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
        for (int i = 0; f->ext && i < f->ext->n; i++) var_find(f, intern(phpn_str_cstr(f->ext->names[i])));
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
        *out = phpn_bool(true);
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

static Value ev_method_call(Frame *f, Value n) {
    Value obj = ev(f, FLD(n, MethodCall, obj));
    if (obj.t == T_NULL && flag(FLD(n, MethodCall, nullsafe))) return PHPN_NULL;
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
    }
    Sig s = method_sig(obj.t == T_OBJECT ? obj.o->cls : NULL, name);
    Args a = build_args(f, args, &s);
    PMethodCache *c = nmv.t == T_STRING ? mcache(n) : NULL;
    return phpn_method_call(obj, name.s->data, name.len, c, f->cls, a.argc, a.argv);
}

static Value ev_static_call(Frame *f, Value n) {
    Value cref = FLD(n, StaticCall, class);
    Value name = FLD(n, StaticCall, name);
    Value args = FLD(n, StaticCall, args);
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
        Value v = node.o->props[i];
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
        Value v = node.o->props[i];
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

static void bind_captures(Frame *fr, IFunc *fn, PClosure *c) {
    int i = 1;
    if (fn->arrow.t != T_NULL) {
        Value fv = fn->free;
        for (uint32_t k = 0; k < fv.a->used && i < c->n; k++) {
            if (fv.a->e[k].key.t == T_UNDEF) continue;
            Value v = c->cap[i++];
            if (v.t == T_UNDEF) continue;
            Value *b = phpn_box();
            *b = phpn_copy(v);
            var_bind(fr, intern(fv.a->e[k].key), b);
        }
        return;
    }
    EACH(fn->uses, u) {
        if (i >= c->n) break;
        Value v = c->cap[i++];
        Value *b;
        if (v.t == T_REF) b = v.p;
        else {
            b = phpn_box();
            *b = phpn_copy(v);
        }
        var_bind(fr, FLD(u, ClosureUse, name), b);
    }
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

static void bind_params(Frame *fr, IFunc *fn, int argc, Value *argv) {
    int i = 0;
    int required = fn->required;
    if (argc < required) {
        int passed = 0;
        for (int k = 0; k < argc; k++) if (argv[k].t != T_UNDEF) passed++;
        err(&cls_ArgumentCountError, "Too few arguments to function %s(), %d passed and %s %d expected", fn->name, passed,
            required == fn->nparams ? "exactly" : "at least", required);
    }
    EACH(fn->params, p) {
        Value name = FLD(p, Param, name);
        bool byref = flag(FLD(p, Param, byRef));
        if (flag(FLD(p, Param, variadic))) {
            Value rest = phpn_arr(8);
            for (int k = i; k < argc; k++) {
                Value v = argv[k];
                if (v.t == T_ARRAY && v.len == PHPN_NAMED_BAG) {
                    for (uint32_t j = 0; j < v.a->used; j++)
                        if (v.a->e[j].key.t != T_UNDEF) phpn_arr_set(rest.a, v.a->e[j].key, v.a->e[j].val);
                    continue;
                }
                if (v.t == T_UNDEF) continue;
                phpn_arr_push(rest.a, phpn_copy(phpn_deref(v)));
            }
            Value *b = phpn_box();
            *b = rest;
            var_bind(fr, name, b);
            break;
        }
        Value *b;
        if (i < argc && argv[i].t != T_UNDEF) {
            if (byref && argv[i].t == T_REF) b = argv[i].p;
            else {
                b = phpn_box();
                Value v = phpn_copy(phpn_deref(argv[i]));
                Value type = FLD(p, Param, type);
                if (type.t == T_STRING) {
                    const PType *t = fn->ptypes[i];
                    if (!t) {
                        t = build_type(type, fn->cls, FLD(p, Param, default).t == T_OBJECT && kind(FLD(p, Param, default)) == K_NullLit);
                        if (!t) t = (const PType *)(intptr_t)1;
                        fn->ptypes[i] = t;
                    }
                    if (t != (const PType *)(intptr_t)1) v = phpn_param(v, t, false, fn->name, i + 1, cstr(name));
                }
                *b = v;
            }
        } else {
            b = phpn_box();
            Value d = FLD(p, Param, default);
            if (d.t == T_NULL) {
                err(&cls_ArgumentCountError, "Too few arguments to function %s(), %d passed and exactly %d expected", fn->name, argc, fn->nparams);
            }
            *b = phpn_copy(ev(fr, d));
        }
        var_bind(fr, name, b);
        Value promote = FLD(p, Param, promote);
        if (promote.t == T_INT && promote.i != 0 && fr->this_.t == T_OBJECT)
            phpn_prop_assign(fr->this_, name.s->data, name.len, NULL, fr->cls, phpn_copy(*b));
        i++;
    }
}

static Value gen_body(PGen *g) {
    PClosure *c = g->closure;
    IFunc *fn = (IFunc *)(intptr_t)c->cap[0].i;
    Frame fr;
    frame_init(&fr);
    fr.this_ = g->this_.t == T_OBJECT ? g->this_ : PHPN_NULL;
    fr.cls = c->scope;
    fr.called = g->called ? g->called : c->scope;
    fr.fn = fn;
    fr.gen = g;
    fr.argc = g->argc;
    fr.argv = g->argv;
    if (fn->is_closure) {
        fr.clo = c;
        bind_captures(&fr, fn, c);
    }
    bind_params(&fr, fn, g->argc, g->argv);
    if (fn->arrow.t != T_NULL) return ev(&fr, fn->arrow);
    exec_list(&fr, fn->body);
    return fr.ctl == CTL_RETURN ? fr.ret : PHPN_NULL;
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
        return phpn_gen_new(gen_body, argc, argv, this_, called, ctx);
    }
    Frame fr;
    frame_init(&fr);
    fr.this_ = this_.t == T_OBJECT ? this_ : PHPN_NULL;
    fr.cls = cls;
    fr.called = called ? called : cls;
    fr.fn = fn;
    fr.clo = clo;
    fr.argc = argc;
    fr.argv = argv;
    PHPN_FRAME(&fn->fi);
    if (clo) bind_captures(&fr, fn, clo);
    bind_params(&fr, fn, argc, argv);
    if (fn->arrow.t != T_NULL) return ev_copy(&fr, fn->arrow);
    exec_list(&fr, fn->body);
    return fr.ctl == CTL_RETURN ? fr.ret : PHPN_NULL;
}

/* ---- method trampolines: one C function per interpreted method (compiled code calls methods through a plain
 * function pointer, PMethodInfo.fn) ---- */

static Value method_entry(int k, Value self, PClass *called, int argc, Value *argv) {
    IFunc *fn = mslots[k];
    if (!fn->body.t || fn->body.t == T_NULL) err(&cls_Error, "Cannot call abstract method %s()", fn->name);
    return call_ifunc(fn, fn->is_static ? PHPN_NULL : self, fn->cls, called, NULL, argc, argv);
}

#define MT1(p) static Value mt_##p(Value s, PClass *c, int argc, Value *argv) { return method_entry(0##p, s, c, argc, argv); }
#define MT8(p) MT1(p##0) MT1(p##1) MT1(p##2) MT1(p##3) MT1(p##4) MT1(p##5) MT1(p##6) MT1(p##7)
#define MT64(p) MT8(p##0) MT8(p##1) MT8(p##2) MT8(p##3) MT8(p##4) MT8(p##5) MT8(p##6) MT8(p##7)
#define MT512(p) MT64(p##0) MT64(p##1) MT64(p##2) MT64(p##3) MT64(p##4) MT64(p##5) MT64(p##6) MT64(p##7)
MT512(0) MT512(1) MT512(2) MT512(3) MT512(4) MT512(5) MT512(6) MT512(7)
#define MR1(p) mt_##p,
#define MR8(p) MR1(p##0) MR1(p##1) MR1(p##2) MR1(p##3) MR1(p##4) MR1(p##5) MR1(p##6) MR1(p##7)
#define MR64(p) MR8(p##0) MR8(p##1) MR8(p##2) MR8(p##3) MR8(p##4) MR8(p##5) MR8(p##6) MR8(p##7)
#define MR512(p) MR64(p##0) MR64(p##1) MR64(p##2) MR64(p##3) MR64(p##4) MR64(p##5) MR64(p##6) MR64(p##7)
static const PMethodFn mtramp[4096] = {MR512(0) MR512(1) MR512(2) MR512(3) MR512(4) MR512(5) MR512(6) MR512(7)};

static PMethodFn method_slot(IFunc *fn) {
    if (n_mslots >= 4096) err(&cls_Error, "eval(): too many methods declared by interpreted code (the limit is 4096)");
    mslots[n_mslots] = fn;
    return mtramp[n_mslots++];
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
            if (v.t != T_OBJECT) err(&cls_TypeError, "Cannot use \"::class\" on %s", phpn_type_name(v));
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
        else c = phpn_class_lookup(cref.s->data, cref.len, false);
        if (!c) return false;
        if (v.t == T_CLOSURE) return strcasecmp(c->name, "Closure") == 0;
        return phpn_instanceof(v, c);
    }
    Value cv = ev(f, cref);
    PClass *c;
    if (cv.t == T_OBJECT) c = cv.o->cls;
    else if (cv.t == T_STRING) c = phpn_class_lookup(cv.s->data, cv.len, false);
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
            if (seq(name, cls->statics[i].name)) return *cls->statics[i].slot;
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

static Value ev_assign(Frame *f, Value n) {
    Value t = FLD(n, Assign, target);
    Value opv = FLD(n, Assign, op);
    Value ve = FLD(n, Assign, value);
    if (opv.t == T_NULL) {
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
        phpn_assign(var_lval(f, name), v);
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

static Value ev_assign_ref(Frame *f, Value n) {
    Value t = FLD(n, AssignRef, target), s = FLD(n, AssignRef, source);
    int ks = kind(s);
    if (ks == K_New_ || ks == K_Call || ks == K_MethodCall || ks == K_StaticCall || ks == K_CallValue) {
        Value v = ev(f, s);
        assign_to(f, t, v);
        return v;
    }
    Value *src = lval(f, s);
    if (kind(t) == K_Variable) {
        var_bind(f, FLD(t, Variable, name), src);
        return *src;
    }
    if (kind(t) == K_StaticPropFetch || kind(t) == K_PropFetch || kind(t) == K_Index) {
        /* references stored in properties / array elements: a copy (the two do not stay linked) */
        assign_to(f, t, phpn_copy(*src));
        return *src;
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
        return phpn_include_dyn(ev(f, FLD(n, Include_, path)), kk, phpn_files[phpn_interp_file], frame_scope(f));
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
    if (flag(FLD(s, Foreach_, byRef))) {
        if (kind(vv) != K_Variable) err(&cls_Error, "foreach by reference supports only a simple variable as value");
        Value *arr = lval(f, subj);
        if (arr->t == T_OBJECT) goto by_value;
        if (arr->t != T_ARRAY) {
            phpn_warn("foreach() argument must be of type array|object, %s given", phpn_type_name(*arr));
            return;
        }
        Value vname = FLD(vv, Variable, name);
        for (uint32_t i = 0; arr->t == T_ARRAY && i < arr->a->used; i++) {
            phpn_sep(arr);
            if (arr->a->e[i].key.t == T_UNDEF) continue;
            if (kv.t != T_NULL) assign_to(f, kv, arr->a->e[i].key);
            var_bind(f, vname, &arr->a->e[i].val);
            exec_list(f, body);
            if (loop_done(f)) break;
        }
        Value *last = var_find(f, vname);
        if (last) { /* after the loop the variable is an independent copy */
            Value *nb = phpn_box();
            *nb = phpn_copy(*last);
            var_bind(f, vname, nb);
        }
        return;
    }
by_value:;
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
        PClass *c = phpn_class_lookup(t.s->data, t.len, false);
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

static Value *global_box(Value name) {
    for (int i = 0; i < phpn_interp_globals_len; i++) {
        const PInterpGlobal *g = &phpn_interp_globals[i];
        if (strlen(g->name) == name.len && memcmp(g->name, name.s->data, name.len) == 0) return g->boxed ? *g->boxed : g->slot;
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
    if (phpn_class_lookup(cname, cnlen, false)) err(&cls_Error, "Cannot declare class %s, because the name is already in use", cname);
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
        if (parent.t == T_STRING && !phpn_class_lookup(parent.s->data, parent.len, false)) ready = false;
        EACH(FLD(s2, ClassDecl, interfaces), in) if (!phpn_class_lookup(in.s->data, in.len, false)) ready = false;
        EACH(FLD(s2, ClassDecl, traits), tn) if (!phpn_class_lookup(tn.s->data, tn.len, false)) ready = false;
        Value name = FLD(s2, ClassDecl, name);
        if (ready && !phpn_class_lookup(name.s->data, name.len, false)) declare_class(f, s2);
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
        Value v = node.o->props[i];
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
    exec_list(&fr, stmts);
    phpn_line = saved_line;
    return fr.ctl == CTL_RETURN ? fr.ret : PHPN_NULL;
}

static Value interp_eval_in(Frame *f, Value code) {
    PhpnScope *sc = frame_scope(f);
    return interp_eval(code, sc);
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
        PClass *c = phpn_class_lookup(nm, strlen(nm), false);
        if (!c) phpn_fatal("eval() interpreter: class %s is missing", nm);
        kind_cls[k] = c;
        c->flags |= k << KIND_SHIFT;
    }
    PClass *node = phpn_class_lookup("Phpn\\Ast\\Node", 13, false);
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
    g_funcs = phpn_arr(16);
    g_names = phpn_arr(64);
    g_this = intern(phpn_str("this", 4));
    phpn_gc_add_root(&g_this, sizeof(Value));
    phpn_gc_add_root(&g_names, sizeof(Value));
    g_globals = phpn_arr(16);
    g_code_cache = phpn_arr(16);
    g_magic_empty = PHPN_NULL;
    phpn_gc_add_root(&g_funcs, sizeof(Value));
    phpn_gc_add_root(&g_globals, sizeof(Value));
    phpn_gc_add_root(&g_code_cache, sizeof(Value));
    phpn_gc_add_root(&keep, sizeof keep);
    phpn_gc_add_root(&side, sizeof side);
    phpn_gc_add_root(mslots, sizeof mslots);
    phpn_eval_hook = interp_eval;
    phpn_include_file_hook = include_file;
    phpn_dynvar_hook = dynvar;
    phpn_func_hook = func_hook;
    phpn_class_const_hook = class_const_hook;
}
